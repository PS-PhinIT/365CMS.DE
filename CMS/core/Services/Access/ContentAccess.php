<?php
/**
 * Wer liest welchen Inhalt (4.6.1, D46-35)? Die einzige Stelle, die Zugriffsregeln auswertet. Jeder Weg, der Text von Beiträgen, Seiten oder
 * eigenen Einträgen nach außen gibt, geht hier durch:
 *
 *   // Einzelansicht, nach ContentVisibility::decide() und vor jeder Umleitung, SEO-Angabe und Vorlage
 *   $access = ContentAccess::decide($post, 'post');
 *   if ($access->isHidden()) { … }                         // LOGIN: zur Anmeldung, DENIED: 403 ohne Titel
 *   $post = ContentAccess::redact($post, 'post');          // nach dem Einsetzen der Sprachfassung
 *
 *   // Liste: dieselbe Abfrage wie bisher, danach
 *   $posts = ContentAccess::redactRows($posts, 'post');
 *
 *   // Textsuche: Gesperrter Text darf keinen Treffer liefern
 *   "… AND (p.title LIKE ? OR (" . ContentAccess::fullTextSql('p', 'post') . " AND p.content LIKE ?))"
 *
 *   // Gemeinsame Zwischenspeicher, Feed, Sitemap, Newsletter, öffentliche API
 *   ContentAccess::asGuest(static fn () => …);
 *
 * Das Urteil ersetzt `ContentVisibility` und `Publication` nicht: Status und Termin prüft der Aufrufer wie bisher. Gefragt wird immer das
 * angemeldete Konto aus `Auth`, also auch das angesehene bei „Als Benutzer ansehen“.
 *
 * Ohne Zugriffsregel auf der Website ({@see RuleFlags}) antwortet alles sofort wie in 4.6.0: keine Abfrage, keine geänderte Zeile. Mit
 * Regeln kosten Gäste höchstens drei Abfragen je Anfrage, Angemeldete fünf. Dazu kommt eine je Aufruf von redactRows(), wenn den Zeilen
 * `access_rule_id`, `category_id`, `content_type_id` oder `author_id` fehlen. Im Zweifel wird gesperrt.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsScope;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;
use CMS\Services\Content\CustomFields\CustomFieldValueBag;
use CMS\Services\Content\Publication;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\EditorJs\EditorJsContentNormalizer;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentAccess
{
    /** Filter mit dem Urteil; nur ein strengeres Ergebnis zählt. */
    public const FILTER = 'cms_content_access_decision';

    public const MODE_ONLY = 'only';
    public const MODE_EXCEPT = 'except';

    /** Felder, die redact() an der Zeile ergänzt: Zustand, Grund und Nummer der wirksamen Regel. */
    public const KEY_STATE = 'access_state';
    public const KEY_RULE = 'access_rule';

    /** Verborgene Inhalte, die listSql() höchstens dazunimmt, die neuesten zuerst. */
    public const MAX_HIDDEN = 500;

    /** Aus dem Text abgeleitete Angaben, die beim Schwärzen mit entfallen. */
    private const DERIVED = ['content_json', 'content_html', 'content_text', 'content_plain', 'rendered_content', 'body', 'search_text', 'snippet', 'reading_time', 'word_count', 'toc', 'headings'];

    /** Was ein verborgener Inhalt ohne Recht zusätzlich verliert. */
    private const HIDDEN = ['title', 'slug', 'excerpt', 'meta_title', 'meta_description', 'featured_image'];

    private static int $guest = 0;

    /** @var array<string, string> gemerkte Bedingungen dieser Anfrage */
    private static array $sql = [];

    private function __construct()
    {
    }

    /** Gemerkte Bedingungen verwerfen. */
    public static function flush(): void
    {
        self::$sql = [];
    }

    // ── Urteil ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Darf die Person den ganzen Inhalt lesen?
     *
     * @param array<string, mixed>|object $row Zeile aus `posts`, `pages` oder `content_entries`. Fehlen Angaben, liest der Dienst sie über
     *     `id` nach; fehlt auch die Nummer, ist der Inhalt gesperrt.
     * @param string $type `post`, `page`, Schlüssel eines Inhaltstyps oder `content_entry`
     */
    public static function decide(array|object $row, string $type): AccessDecision
    {
        return self::decideRows([$row], $type)[0];
    }

    /**
     * Wie decide() für viele Zeilen mit höchstens einer Abfrage zum Nachlesen; die Schlüssel bleiben.
     *
     * @param array<array-key, array<string, mixed>|object> $rows
     * @return array<array-key, AccessDecision>
     */
    public static function decideRows(array $rows, string $type): array
    {
        if (!RuleFlags::hasAccessRules()) {
            return array_map(static fn (): AccessDecision => new AccessDecision(AccessDecision::FULL, AccessDecision::NO_RULES), $rows);
        }
        $actor = self::actor();
        if ($actor->isAdmin()) {
            return array_map(static fn (): AccessDecision => new AccessDecision(AccessDecision::FULL, AccessDecision::ADMIN), $rows);
        }
        $facts = array_map(static fn (array|object $row): array => is_object($row) ? get_object_vars($row) : $row, $rows);
        $needed = ['access_rule_id'];
        if (RightsSubject::hasCategories($type)) {
            $needed[] = 'category_id';
        } elseif ($type === RightsSubject::TYPE_ENTRY) {
            $needed[] = 'content_type_id';
        }
        if ($type === ContentWorkflow::TYPE_PAGE) {
            array_push($needed, 'id', 'slug');
        }
        if ($actor->userId > 0) {
            $needed[] = 'author_id';
        }
        $facts = self::complete($facts, $type, $needed);
        $decisions = array_map(static fn (?array $fact): AccessDecision => self::judge($actor, $fact, $type), $facts);

        // Der Status zählt erst, wenn der Text gesperrt ist.
        $locked = array_intersect_key($facts, array_filter($decisions, static fn (AccessDecision $decision): bool => !$decision->isFull()));
        foreach ($locked === [] ? [] : self::complete(array_filter($locked), $type, ['status']) as $key => $fact) {
            $locked[$key] = $fact;
        }
        foreach ($locked as $key => $fact) {
            // Ohne Status könnte der Inhalt verborgen sein.
            $status = (string) (((array) ($fact ?? $rows[$key]))['status'] ?? 'private');
            $decisions[$key] = $decisions[$key]->withState(match (true) {
                $status !== 'private' => AccessDecision::TEASER,
                $actor->userId > 0 => AccessDecision::DENIED,
                default => AccessDecision::LOGIN,
            }, $decisions[$key]->reason);
        }
        foreach ($decisions as $key => $decision) {
            $decisions[$key] = self::filtered($decision, $rows[$key], $type);
        }

        return $decisions;
    }

    /**
     * Hat der Filter Empfänger? Dann lassen fullTextSql() und listSql() alle Inhalte mit Regel weg, denn der Filter lässt sich nicht in
     * SQL abbilden und die Trefferzahl verriete den Text (D46-52).
     */
    public static function hasFilter(): bool
    {
        return Hooks::getCallbacks(self::FILTER) !== [];
    }

    /**
     * Wird der Inhalt durch eine andere Angabe für mehr Personen lesbar (D46-50)? Auch ein Wechsel der Hauptkategorie zählt. Mehr Bedingungen
     * öffnen, weniger schließen; verschiedene Bedingungen gelten als Lockern.
     *
     * @param int|null $fromRule wirksame Angabe vorher: null oder 0 = öffentlich ({@see AccessRuleRepository::origin()})
     * @param int|null $toRule wirksame Angabe nachher
     */
    public static function isLoosening(?int $fromRule, ?int $toRule): bool
    {
        if ((int) $fromRule <= 0 || (int) $fromRule === (int) $toRule) {
            return false;
        }
        if ((int) $toRule <= 0) {
            return true;
        }
        $repository = AccessRuleRepository::getInstance();
        $from = $repository->find((int) $fromRule);
        $to = $repository->find((int) $toRule);

        return $to !== null && $to->valid && ($from === null || !$from->valid || self::admitsMore($from->conditions, $to->conditions));
    }

    /**
     * Lassen die neuen Bedingungen jemanden zu, den die alten nicht zulassen?
     *
     * @param list<array{kind: string, value: string}> $from
     * @param list<array{kind: string, value: string}> $to
     */
    public static function admitsMore(array $from, array $to): bool
    {
        $has = static fn (string $kind, string $value): bool => array_any($from, static fn (array $old): bool => $old['kind'] === $kind && strcasecmp($old['value'], $value) === 0);
        if ($has(AccessRule::LOGGED_IN, '')) {
            return false;
        }

        return array_any($to, static fn (array $new): bool => !$has($new['kind'], $new['value']) && !($new['kind'] === AccessRule::PLAN && $has(AccessRule::PLAN, AccessRule::ANY_PLAN)));
    }

    /** @param array<string, mixed>|null $fact vervollständigte Zeile oder null */
    private static function judge(RightsActor $actor, ?array $fact, string $type): AccessDecision
    {
        $locked = static fn (string $reason, ?int $rule = null): AccessDecision => new AccessDecision(AccessDecision::TEASER, $reason, $rule);
        if ($fact === null) {
            return $locked(AccessDecision::UNAVAILABLE);
        }
        if ($actor->userId > 0 && $actor->owns((int) $fact['author_id'])) {
            return new AccessDecision(AccessDecision::FULL, AccessDecision::AUTHOR);
        }
        if ($type === RightsSubject::TYPE_ENTRY) {
            $type = (string) ContentTypeRepository::getInstance()->find((int) $fact['content_type_id'])?->key;
        }
        if (!RightsSubject::hasCategories($type) && ($type === '' || ContentTypeRepository::getInstance()->byKey($type) === null)) {
            return $locked(AccessDecision::UNAVAILABLE);
        }
        $repository = AccessRuleRepository::getInstance();
        $origin = $repository->origin(
            $type,
            $fact['access_rule_id'] === null ? null : (int) $fact['access_rule_id'],
            (int) ($fact['category_id'] ?? 0),
            (int) ($fact['id'] ?? 0),
            (string) ($fact['slug'] ?? '')
        );
        $ruleId = (int) $origin['rule'];
        if ($origin['source'] !== 'unavailable' && $ruleId <= 0) {
            return new AccessDecision(AccessDecision::FULL, AccessDecision::NO_RULE);
        }
        if ($actor->userId > 0 && ContentRights::decide($actor, ContentRights::VIEW, RightsSubject::ofRow($type, $fact))->allowed) {
            return new AccessDecision(AccessDecision::FULL, AccessDecision::EDITOR, $ruleId ?: null);
        }
        if ($origin['source'] === 'unavailable') {
            return $locked(AccessDecision::UNAVAILABLE);
        }
        $rule = $repository->find($ruleId);
        if ($rule === null || !$rule->valid) {
            self::logInvalid($ruleId);

            return $locked(AccessDecision::INVALID_RULE, $ruleId);
        }

        return self::meets($actor, $rule) ? new AccessDecision(AccessDecision::FULL, AccessDecision::CONDITION, $ruleId) : $locked(AccessDecision::UNMET, $ruleId);
    }

    private static function meets(RightsActor $actor, AccessRule $rule): bool
    {
        return $rule->isMetBy($actor->userId, $actor->role(), static fn (): array => Membership::plans($actor->userId), static fn (): array => Membership::groups($actor->userId));
    }

    /** @param array<string, mixed>|object $row */
    private static function filtered(AccessDecision $decision, array|object $row, string $type): AccessDecision
    {
        // Redaktion und Inhalte ohne Regel stehen nicht zur Wahl.
        if (in_array($decision->reason, [AccessDecision::AUTHOR, AccessDecision::EDITOR, AccessDecision::NO_RULE], true) || !self::hasFilter()) {
            return $decision;
        }
        try {
            $result = Hooks::applyFilters(self::FILTER, $decision, $row, $type);
        } catch (\Throwable $e) {
            self::log('Filter cms_content_access_decision ist gescheitert, der Inhalt bleibt gesperrt.', ['type' => $type, 'exception' => $e->getMessage()]);

            return $decision->isFull() ? $decision->withState(AccessDecision::TEASER) : $decision;
        }
        if (is_string($result)) {
            $result = in_array($result, AccessDecision::STATES, true) ? $decision->withState($result) : null;
        }
        if (!$result instanceof AccessDecision || $result->severity() < $decision->severity()) {
            self::log('Filter cms_content_access_decision wollte einen Inhalt freigeben oder lieferte kein Urteil. Die Antwort zählt nicht.', ['type' => $type, 'id' => (int) (((array) $row)['id'] ?? 0)]);

            return $decision;
        }

        return $result->state === $decision->state ? $decision : $decision->withState(in_array($result->state, AccessDecision::STATES, true) ? $result->state : AccessDecision::DENIED);
    }

    // ── SQL ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Bedingung „der Text ist für die Person lesbar“, dieselbe Menge wie decide(). Ohne Platzhalter, ohne JOIN, nur Ganzzahlen; gehört mit
     * UND neben die Bedingung für Status und Termin. Ohne Zugriffsregeln `1 = 1`.
     *
     * Hat der Filter Empfänger, zählen nur Inhalte ohne Regel und die der Redaktion.
     *
     * @param string $alias Alias von `posts`, `pages` oder `content_entries`; '' = ohne
     */
    public static function fullTextSql(string $alias, string $type): string
    {
        if (!RuleFlags::hasAccessRules()) {
            return '1 = 1';
        }
        $actor = self::actor();
        if ($actor->isAdmin()) {
            return '1 = 1';
        }

        return self::$sql[self::key('text', $actor, $type . '|' . $alias)] ??= self::readable($actor, $alias, $type, true);
    }

    /**
     * Bedingung für Listen: veröffentlicht, Termin erreicht, dazu verborgene Inhalte mit Regel, die diese Person lesen darf. Ohne
     * Zugriffsregeln und für Gäste genau `Publication::sql()`. Die Zeilen danach durch redactRows() geben.
     */
    public static function listSql(string $alias, string $type): string
    {
        $published = Publication::sql($alias);
        if (!RuleFlags::hasAccessRules() || ($actor = self::actor())->userId <= 0) {
            return $published;
        }
        $ids = self::$sql[self::key('list', $actor, $type)] ??= self::hiddenIds($actor, $type);

        return $ids === '' ? $published : "({$published} OR " . ($alias === '' ? '' : $alias . '.') . "id IN ({$ids}))";
    }

    private static function key(string $kind, RightsActor $actor, string $rest): string
    {
        return implode('|', [$kind, $actor->userId, $actor->role(), (int) self::hasFilter(), $rest]);
    }

    private static function readable(RightsActor $actor, string $alias, string $type, bool $public): string
    {
        $repository = AccessRuleRepository::getInstance();
        $rules = [];
        // Gäste erfüllen keine Bedingung; die Regeln zu lesen lohnt nicht.
        foreach ($actor->userId <= 0 || self::hasFilter() ? [] : $repository->all() as $rule) {
            if (self::meets($actor, $rule)) {
                $rules[] = $rule->id;
            }
        }
        $parts = [$repository->effectiveSql($alias, $type, $rules, $public)];
        if ($actor->userId > 0) {
            $column = $alias === '' ? '' : $alias . '.';
            $parts[] = "{$column}author_id = {$actor->userId}";
            $scope = $type === RightsSubject::TYPE_ENTRY ? RightsScope::forEntries($actor, ContentRights::VIEW, $alias) : RightsScope::forType($actor, ContentRights::VIEW, $type, $alias);
            if (!$scope->isEmpty()) {
                $params = $scope->params;
                $parts[] = (string) preg_replace_callback('/\?/', static function () use (&$params): string {
                    return (string) (int) array_shift($params);
                }, $scope->sql);
            }
        }
        $parts = array_values(array_unique(array_filter($parts, static fn (string $part): bool => $part !== '1 = 0')));

        return match (true) {
            $parts === [] => '1 = 0',
            in_array('1 = 1', $parts, true) => '1 = 1',
            count($parts) === 1 => $parts[0],
            default => '(' . implode(' OR ', $parts) . ')',
        };
    }

    /** Nummern der verborgenen Inhalte mit Regel, die die Person lesen darf, mit Komma getrennt. */
    private static function hiddenIds(RightsActor $actor, string $type): string
    {
        $repository = AccessRuleRepository::getInstance();
        $db = Database::instance();
        // Verborgen ohne Regel bleibt wie bisher: lesbar über die Adresse, nicht in Listen. Ein geerbtes NULL zählt nicht als „ohne Regel“.
        $ruled = $repository->effectiveSql('h', $type, [], true);
        $readable = $actor->isAdmin() ? '1 = 1' : self::readable($actor, 'h', $type, false);
        if ($ruled === '1 = 1' || $readable === '1 = 0') {
            return '';
        }
        $definition = $type === RightsSubject::TYPE_ENTRY || RightsSubject::hasCategories($type) ? null : ContentTypeRepository::getInstance()->byKey($type);
        $now = date('Y-m-d H:i:s');

        return implode(', ', array_map(intval(...), $db->get_col(
            "SELECT h.id FROM {$db->getPrefix()}" . AccessRuleRepository::table($type) . " h WHERE h.status = 'private' AND (h.published_at IS NULL OR h.published_at <= '{$now}')"
            . ($definition !== null ? ' AND h.content_type_id = ' . $definition->id : '') . " AND COALESCE({$ruled}, 0) = 0 AND {$readable} ORDER BY h.published_at DESC, h.id DESC LIMIT " . self::MAX_HIDDEN
        ) ?: []));
    }

    // ── Schwärzen ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Zeile für die Ausgabe: Ohne Leserecht sind Text, Sprachfassungen, Feldwerte und daraus abgeleitete Angaben leer; `access_state` nennt
     * den Zustand, `access_rule` die Regel. `excerpt` und `meta_description` bleiben, sie schreibt die Redaktion. Ein verborgener Inhalt
     * verliert auch Titel, Auszug und Bild. Objekte kommen als Kopie zurück. Ohne Zugriffsregeln ist es dieselbe Zeile.
     *
     * Nach dem Einsetzen der Sprachfassung aufrufen (`localizePost()`, `hydrate()`), vor SEO, Auszug und Vorlage.
     *
     * @template T of array<string, mixed>|object
     * @param T $row
     * @return T
     */
    public static function redact(array|object $row, string $type): array|object
    {
        return RuleFlags::hasAccessRules() ? self::apply($row, self::decide($row, $type)) : $row;
    }

    /**
     * Wie redact() für eine Liste. Verborgene Inhalte ohne Leserecht entfallen, auch ihr Titel; eine Liste bleibt eine Liste, andere
     * Schlüssel bleiben.
     *
     * @template T of array<string, mixed>|object
     * @param array<array-key, T> $rows
     * @return array<array-key, T>
     */
    public static function redactRows(array $rows, string $type): array
    {
        if ($rows === [] || !RuleFlags::hasAccessRules()) {
            return $rows;
        }
        $result = [];
        foreach (self::decideRows($rows, $type) as $key => $decision) {
            if (!$decision->isHidden()) {
                $result[$key] = self::apply($rows[$key], $decision);
            }
        }

        return array_is_list($rows) ? array_values($result) : $result;
    }

    /**
     * @template T of array<string, mixed>|object
     * @param T $row
     * @return T
     */
    private static function apply(array|object $row, AccessDecision $decision): array|object
    {
        $values = is_object($row) ? get_object_vars($row) : $row;
        $changes = [self::KEY_STATE => $decision->state, self::KEY_RULE => $decision->ruleId];
        foreach ($decision->isFull() ? [] : $values as $name => $value) {
            $name = (string) $name;
            if ($name === 'custom_fields_json') {
                $changes[$name] = $decision->isHidden() ? null : self::teaserFields($value);
            } elseif (self::isText($name) || ($decision->isHidden() && self::isHiddenField($name))) {
                $changes[$name] = match (true) {
                    is_array($value) => [],
                    is_int($value) => 0,
                    $value === null => null,
                    default => '',
                };
            }
        }
        if (is_array($row)) {
            return $changes + $row;
        }
        $copy = clone $row;
        foreach ($changes as $name => $value) {
            $copy->{$name} = $value;
        }

        return $copy;
    }

    private static function isText(string $name): bool
    {
        return $name === 'content' || in_array($name, self::DERIVED, true)
            || (str_starts_with($name, 'content_') && self::isLocale(substr($name, 8)));
    }

    private static function isHiddenField(string $name): bool
    {
        if (in_array($name, self::HIDDEN, true)) {
            return true;
        }
        foreach (self::HIDDEN as $field) {
            if (str_starts_with($name, $field . '_') && self::isLocale(substr($name, strlen($field) + 1))) {
                return true;
            }
        }

        return false;
    }

    private static function isLocale(string $suffix): bool
    {
        return isset(LocaleRegistry::KNOWN[str_replace('_', '-', strtolower($suffix))]);
    }

    /** Nur Felder mit der Einstellung „Im Teaser zeigen“. */
    private static function teaserFields(mixed $json): ?string
    {
        $bag = CustomFieldValueBag::fromJson(is_string($json) ? $json : null);
        if ($bag->all() === []) {
            return null;
        }
        try {
            $fields = CustomFieldDefinitionRepository::getInstance()->fields();
            foreach (array_keys($bag->all()) as $key) {
                if (!isset($fields[$key]) || empty($fields[$key]->settings['teaser'])) {
                    $bag->set($key, null);
                }
            }

            return $bag->toJson();
        } catch (\Throwable) {
            return null;
        }
    }

    // ── Blöcke ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Blöcke entfernen, die die Person nicht sehen darf (`tunes.cmsAccess = {"rule": 3, "mode": "only"|"except"}`), auch in Spalten und
     * Akkordeons. Ein gesperrter Behälter nimmt seinen Inhalt mit. Fehlt die Regel oder ist der Modus unbekannt, entfällt der Block. Gerufen
     * wird vor Inhaltsverzeichnis, Auszug, Suche, PDF, Feed und API. Text ohne Blockregel kommt unverändert und ohne Abfrage zurück.
     *
     * „Nicht für“ richtet sich nur nach den Bedingungen der Regel. „Nur für“ sieht auch die Administration und, wenn `$row` mitkommt, wer
     * den Inhalt als Autor oder in der Redaktion lesen darf.
     *
     * @param string $json Editor.js-Text; anderes kommt unverändert zurück
     * @param array<string, mixed>|object|null $row Inhalt, zu dem der Text gehört
     */
    public static function filterBlocks(string $json, array|object|null $row = null, string $type = ''): string
    {
        // Auch bei ausgeschaltetem Merker: Eine Blockregel kann auf eine Regel zeigen, die es nicht mehr gibt.
        if (!str_contains($json, 'cmsAccess')) {
            return $json;
        }
        $document = json_decode($json, true);
        if (!is_array($document)) {
            // Beschädigtes JSON gäbe die Ausgabe sonst als Text aus.
            return in_array(ltrim($json)[0] ?? '', ['{', '['], true) ? '' : $json;
        }
        $actor = self::actor();
        $staff = $actor->isAdmin();
        if (!$staff && $row !== null && $type !== '' && $actor->userId > 0) {
            $fact = is_object($row) ? get_object_vars($row) : $row;
            $fact = self::complete([$fact], $type, ['author_id', ...(RightsSubject::hasCategories($type) ? ['category_id'] : [])])[0];
            $staff = $fact !== null && ($actor->owns((int) $fact['author_id']) || ContentRights::decide($actor, ContentRights::VIEW, RightsSubject::ofRow($type, $fact))->allowed);
        }
        $changed = false;
        $visible = static function (mixed $tune) use ($actor, $staff): bool {
            $rule = is_array($tune) && is_int($tune['rule'] ?? null) ? AccessRuleRepository::getInstance()->find($tune['rule']) : null;
            if ($rule === null || !$rule->valid) {
                return false;
            }

            return match ($tune['mode'] ?? null) {
                self::MODE_ONLY => $staff || self::meets($actor, $rule),
                self::MODE_EXCEPT => !self::meets($actor, $rule),
                default => false,
            };
        };
        $document = self::filterDocument($document, $visible, $changed);

        return $changed ? (string) json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : $json;
    }

    /**
     * Regeln, die Blöcke eines Textes nennen, auch in Spalten und Akkordeons.
     *
     * @return list<int>
     */
    public static function blockRules(string $json): array
    {
        $document = str_contains($json, 'cmsAccess') ? json_decode($json, true) : null;
        $rules = [];
        if (is_array($document)) {
            $changed = false;
            self::filterDocument($document, static function (mixed $tune) use (&$rules): bool {
                $rule = is_array($tune) ? (int) ($tune['rule'] ?? 0) : 0;
                if ($rule > 0) {
                    $rules[$rule] = $rule;
                }

                return true;
            }, $changed);
        }

        return array_values($rules);
    }

    /**
     * @param array<array-key, mixed> $document `{"blocks": […]}` oder die Liste der Blöcke
     * @param \Closure(mixed): bool $visible
     * @return array<array-key, mixed>
     */
    private static function filterDocument(array $document, \Closure $visible, bool &$changed): array
    {
        if (isset($document['blocks']) && is_array($document['blocks'])) {
            $document['blocks'] = self::filterList(array_values($document['blocks']), $visible, $changed);
        } elseif (array_is_list($document)) {
            $document = self::filterList($document, $visible, $changed);
        }

        return $document;
    }

    /**
     * @param list<mixed> $blocks
     * @param \Closure(mixed): bool $visible
     * @return list<mixed>
     */
    private static function filterList(array $blocks, \Closure $visible, bool &$changed): array
    {
        $result = [];
        for ($index = 0, $count = count($blocks); $index < $count; $index++) {
            $block = $blocks[$index];
            if (!is_array($block)) {
                $result[] = $block;
                continue;
            }
            $accordion = EditorJsContentNormalizer::blockType($block) === 'accordion';
            // Ein Akkordeon nimmt wie in EditorJsRenderer::renderBlocks() die folgenden Blöcke bis zum nächsten Akkordeon auf.
            $inner = [];
            for ($limit = max(1, (int) ($block['data']['settings']['blockCount'] ?? 3)); $accordion && count($inner) < $limit; ) {
                $next = $blocks[$index + count($inner) + 1] ?? null;
                if (!is_array($next) || EditorJsContentNormalizer::blockType($next) === 'accordion') {
                    break;
                }
                $inner[] = $next;
            }
            $index += count($inner);
            if (is_array($block['tunes'] ?? null) && array_key_exists('cmsAccess', $block['tunes']) && !$visible($block['tunes']['cmsAccess'])) {
                $changed = true;
                continue;
            }
            $block = self::filterInside($block, $visible, $changed);
            $kept = self::filterList($inner, $visible, $changed);
            if ($accordion) {
                // Nach dem Filtern folgt vielleicht ein anderer Block: Anzahl festhalten, eigenen Inhalt als Folgeblock führen. Ohne beides
                // zeigte das Akkordeon nichts oder nähme den nächsten Block auf.
                $kept = $inner === [] ? self::ownBlocks($block['data'] ?? null) : $kept;
                if ($kept === []) {
                    continue;
                }
                $block['data']['settings'] = ['blockCount' => count($kept)] + (is_array($block['data']['settings'] ?? null) ? $block['data']['settings'] : []);
            }
            array_push($result, $block, ...$kept);
        }

        return $result;
    }

    /**
     * Eigener Inhalt eines Akkordeons ohne Folgeblöcke, wie `EditorJsRenderer::renderAccordionDataContent()` ihn liest.
     *
     * @return list<mixed>
     */
    private static function ownBlocks(mixed $data): array
    {
        $data = is_array($data) ? $data : [];
        foreach ([$data['content']['blocks'] ?? null, $data['content'] ?? null, $data['blocks'] ?? null] as $blocks) {
            if (is_array($blocks) && array_is_list($blocks)) {
                return $blocks;
            }
        }
        $text = $data['content'] ?? $data['text'] ?? $data['description'] ?? '';

        return is_scalar($text) && trim((string) $text) !== '' ? [['type' => 'paragraph', 'data' => ['text' => (string) $text]]] : [];
    }

    /**
     * Blöcke in Spalten und im eigenen Inhalt eines Akkordeons.
     *
     * @param array<array-key, mixed> $block
     * @param \Closure(mixed): bool $visible
     * @return array<array-key, mixed>
     */
    private static function filterInside(array $block, \Closure $visible, bool &$changed): array
    {
        $data = $block['data'] ?? null;
        if (!is_array($data)) {
            return $block;
        }
        foreach (is_array($data['cols'] ?? null) ? $data['cols'] : [] as $key => $column) {
            if (is_array($column)) {
                $block['data']['cols'][$key] = self::filterDocument($column, $visible, $changed);
            }
        }
        if (is_array($data['content'] ?? null)) {
            $block['data']['content'] = self::filterDocument($data['content'], $visible, $changed);
        }
        if (is_array($data['blocks'] ?? null)) {
            $block['data']['blocks'] = self::filterList(array_values($data['blocks']), $visible, $changed);
        }

        return $block;
    }

    // ── Person ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Wie ein Gast entscheiden, solange `$work` läuft: für gemeinsame Zwischenspeicher, Feed, Sitemap, Newsletter und die öffentliche API.
     * Verschachtelt erlaubt, endet auch bei einem Fehler. `ContentVisibility` und `cms_custom_field*()` fragen weiter das angemeldete Konto.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function asGuest(\Closure $work): mixed
    {
        self::$guest++;
        try {
            return $work();
        } finally {
            self::$guest--;
        }
    }

    public static function isGuest(): bool
    {
        return self::actor()->userId <= 0;
    }

    private static function actor(): RightsActor
    {
        return self::$guest > 0 ? RightsActor::forRole('', 0, static fn (): bool => false) : RightsActor::current();
    }

    // ── Hilfen ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Fehlende Angaben nachlesen, für alle Zeilen in einer Abfrage.
     *
     * @param array<array-key, array<string, mixed>> $rows
     * @param list<string> $needed
     * @return array<array-key, array<string, mixed>|null> null = nicht zu ermitteln
     */
    private static function complete(array $rows, string $type, array $needed): array
    {
        $missing = [];
        foreach ($rows as $key => $row) {
            foreach ($needed as $name) {
                if (!array_key_exists($name, $row)) {
                    $missing[$key] = (int) ($row['id'] ?? 0);
                    break;
                }
            }
        }
        if ($missing === []) {
            return $rows;
        }
        $found = [];
        $ids = array_values(array_unique(array_filter($missing, static fn (int $id): bool => $id > 0)));
        if ($ids !== []) {
            try {
                $db = Database::instance();
                $columns = ['id', 'author_id', 'status', 'slug', RightsSubject::hasCategories($type) ? 'category_id' : 'content_type_id'];
                if (AccessRuleRepository::getInstance()->hasColumn($type)) {
                    $columns[] = 'access_rule_id';
                }
                foreach ($db->get_results('SELECT ' . implode(', ', $columns) . " FROM {$db->getPrefix()}" . AccessRuleRepository::table($type) . ' WHERE id IN (' . implode(', ', $ids) . ')') ?: [] as $row) {
                    // Ohne die Spalte trägt kein Inhalt eine eigene Regel.
                    $found[(int) $row->id] = (array) $row + ['access_rule_id' => null];
                }
            } catch (\Throwable $e) {
                self::log('Angaben zum Inhalt nicht lesbar, er bleibt gesperrt.', ['type' => $type, 'exception' => $e->getMessage()]);
            }
        }
        foreach ($missing as $key => $id) {
            // Was der Aufrufer mitbringt, kann älter oder umbenannt sein; es gilt der Stand der Tabelle.
            $rows[$key] = isset($found[$id]) ? $found[$id] + $rows[$key] : null;
        }

        return $rows;
    }

    private static function logInvalid(int $ruleId): void
    {
        static $logged = [];
        if (!isset($logged[$ruleId])) {
            $logged[$ruleId] = true;
            self::log('Zugriffsregel fehlt oder hat keine gültige Bedingung. Inhalte damit bleiben gesperrt.', ['rule' => $ruleId]);
        }
    }

    /** @param array<string, mixed> $context */
    private static function log(string $message, array $context): void
    {
        Logger::instance()->withChannel('access')->warning($message, $context);
    }
}
