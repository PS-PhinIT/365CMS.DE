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
 * Ein Inhalt mit Regel kann eine Zeitangabe tragen ({@see AccessSchedule}, 4.6.2): frei ab Tag X der Mitgliedschaft, für Y Tage. Davor und
 * danach ist er auf allen Wegen gesperrt wie ohne erfüllte Bedingung; das Urteil nennt das Datum. Blockregeln kennen keine Zeitangabe.
 *
 * Ohne Zugriffsregel auf der Website ({@see RuleFlags}) antwortet alles sofort wie in 4.6.0: keine Abfrage, keine geänderte Zeile. Mit
 * Regeln kosten Gäste höchstens drei Abfragen je Anfrage, Angemeldete fünf. Dazu kommt eine je Aufruf von redactRows(), wenn den Zeilen
 * `access_rule_id`, `category_id`, `content_type_id`, `author_id` oder für Angemeldete die Zeitangabe fehlen. Im Zweifel wird gesperrt.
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

    /**
     * Felder zur Zeitangabe (4.6.2), nur wo sie wirkt und nie an verborgenen Inhalten: Grund `scheduled` oder `expired`, Tag der Freigabe
     * und erster Tag danach als `Y-m-d`. An einem offenen Inhalt steht nur das Ende.
     */
    public const KEY_REASON = 'access_reason';
    public const KEY_OPENS = 'access_opens_at';
    public const KEY_CLOSES = 'access_closes_at';

    /** Was ein Lesedienst ohne Urteil nicht weitergibt: die Felder oben und die Spalten für das Urteil. */
    public const INTERNAL_KEYS = [self::KEY_STATE, self::KEY_RULE, self::KEY_REASON, self::KEY_OPENS, self::KEY_CLOSES, 'access_rule_id', AccessSchedule::AFTER, AccessSchedule::FOR];

    /** Verborgene Inhalte, die listSql() höchstens dazunimmt, die neuesten zuerst. */
    public const MAX_HIDDEN = 500;

    /** Aus dem Text abgeleitete Angaben, die beim Schwärzen mit entfallen. */
    private const DERIVED = ['content_json', 'content_html', 'content_text', 'content_plain', 'rendered_content', 'body', 'search_text', 'snippet', 'reading_time', 'word_count', 'toc', 'headings'];

    /** Was ein verborgener Inhalt ohne Recht zusätzlich verliert. */
    private const HIDDEN = ['title', 'slug', 'excerpt', 'meta_title', 'meta_description', 'featured_image'];

    private static int $guest = 0;

    /** Konto, für das asUser() gerade entscheidet */
    private static ?RightsActor $user = null;

    /** asMember() läuft: Jede gültige Regel gilt als erfüllt. */
    private static int $member = 0;

    /** @var array{type: string, id: int}|null Inhalt, den asPreview() gerade ganz zeigt */
    private static ?array $preview = null;

    /** @var array<string, string> gemerkte Bedingungen dieser Anfrage */
    private static array $sql = [];

    /** @var array<string, array<string, mixed>> Angaben zu Inhalten, die diese Anfrage der Website schon ganz gelesen hat: `typ|nummer` => Zeile */
    private static array $facts = [];

    private function __construct()
    {
    }

    /** Gemerkte Bedingungen und Angaben verwerfen. */
    public static function flush(): void
    {
        self::$sql = self::$facts = [];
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
            if (AccessRuleRepository::getInstance()->hasSchedule($type)) {
                array_push($needed, AccessSchedule::AFTER, AccessSchedule::FOR);
            }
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
            $decisions[$key] = self::$preview !== null && self::$preview === ['type' => $type, 'id' => (int) (((array) $rows[$key])['id'] ?? 0)]
                ? new AccessDecision(AccessDecision::FULL, AccessDecision::PREVIEW, $decision->ruleId)
                : self::filtered($decision, $rows[$key], $type);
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
     * @param AccessSchedule|null $fromSchedule Zeitangabe vorher (4.6.2), null = keine
     * @param AccessSchedule|null $toSchedule Zeitangabe nachher. Früher, länger oder ohne Zeitangabe lockert, auch bei derselben Regel
     */
    public static function isLoosening(?int $fromRule, ?int $toRule, ?AccessSchedule $fromSchedule = null, ?AccessSchedule $toSchedule = null): bool
    {
        if ((int) $fromRule <= 0) {
            return false;
        }
        if ((int) $toRule <= 0) {
            return true;
        }
        $repository = AccessRuleRepository::getInstance();
        $from = $repository->find((int) $fromRule);
        $to = $repository->find((int) $toRule);
        if ($to === null || !$to->valid) {
            return false;
        }
        if ($from === null || !$from->valid) {
            return true;
        }
        $fromSchedule ??= new AccessSchedule();

        return ($from->id !== $to->id && self::admitsMore($from->conditions, $to->conditions, $fromSchedule->isSet()))
            || ($to->hasBegin() && ($toSchedule ?? new AccessSchedule())->isLooserThan($fromSchedule));
    }

    /**
     * Lassen die neuen Bedingungen jemanden zu, den die alten nicht zulassen?
     *
     * @param list<array{kind: string, value: string}> $from
     * @param list<array{kind: string, value: string}> $to
     * @param bool $scheduled für Inhalte mit Zeitangabe (4.6.2): Dort ersetzt „angemeldet“ die anderen Bedingungen nicht, denn Rollen
     *     lesen sofort und jede Mitgliedschaft hat ihren eigenen Beginn
     */
    public static function admitsMore(array $from, array $to, bool $scheduled = false): bool
    {
        $has = static fn (string $kind, string $value): bool => array_any($from, static fn (array $old): bool => $old['kind'] === $kind && strcasecmp($old['value'], $value) === 0);
        if (!$scheduled && $has(AccessRule::LOGGED_IN, '')) {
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
        if (!self::meets($actor, $rule)) {
            return $locked(AccessDecision::UNMET, $ruleId);
        }
        $schedule = AccessSchedule::ofRow($fact);
        $since = $schedule->isSet() ? self::metSince($actor, $rule) : true;
        if ($since === true) {
            return new AccessDecision(AccessDecision::FULL, AccessDecision::CONDITION, $ruleId);
        }
        $state = $schedule->state($since);

        return match (true) {
            $state['open'] => new AccessDecision(AccessDecision::FULL, AccessDecision::CONDITION, $ruleId, closesAt: $state['closes']),
            $state['closes'] !== '' => new AccessDecision(AccessDecision::TEASER, AccessDecision::EXPIRED, $ruleId, closesAt: $state['closes']),
            default => new AccessDecision(AccessDecision::TEASER, AccessDecision::SCHEDULED, $ruleId, $state['opens']),
        };
    }

    private static function meets(RightsActor $actor, AccessRule $rule): bool
    {
        if (self::$member > 0) {
            return $rule->valid;
        }

        return $rule->isMetBy($actor->userId, $actor->role(), static fn (): array => Membership::plans($actor->userId), static fn (): array => Membership::groups($actor->userId));
    }

    /**
     * Mitgliedschaften, mit denen die Person die Regel erfüllt; true = sofort, ohne Blick auf die Zeitangabe.
     *
     * @return true|list<MembershipTerm>
     */
    private static function metSince(RightsActor $actor, AccessRule $rule): true|array
    {
        if (self::$member > 0) {
            return $rule->valid ? true : [];
        }

        return $rule->metSince($actor->userId, $actor->role(), static fn (): ?MembershipTerm => Membership::account($actor->userId), static fn (): array => Membership::forUser($actor->userId));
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

        if ($ids === '') {
            return $published;
        }
        $column = $alias === '' ? '' : $alias . '.';

        // CASE statt ODER: Sonst liest MariaDB für die Nummern alle Beiträge und sortiert sie, statt dem Index nach Datum zu folgen
        // (20.000 Beiträge, 500 Nummern, die neuesten fünf: 50 statt 0,5 ms).
        return "({$column}status IN ('published', 'private') AND CASE WHEN {$column}status = 'private' THEN {$column}id IN ({$ids}) ELSE {$published} END)";
    }

    /**
     * Die Nummern, die listSql() dazunimmt: verborgene Inhalte mit Regel, die diese Person lesen darf, die neuesten zuerst. Für Listen, die
     * sie mit `UNION ALL` anfügen statt mit ODER. Leer ohne Zugriffsregeln und für Gäste.
     *
     * @param string $condition weitere Bedingung für den Alias `h`, ohne Platzhalter; sie kommt in dieselbe Abfrage, `count()` ersetzt dann
     *     eine eigene Zählung
     * @return list<int>
     */
    public static function readableHidden(string $type, string $condition = ''): array
    {
        if (!RuleFlags::hasAccessRules() || ($actor = self::actor())->userId <= 0) {
            return [];
        }
        $key = self::key('list', $actor, $type);
        if ($condition !== '' && !isset(self::$sql[$key])) {
            $matching = [];
            self::$sql[$key] = self::hiddenIds($actor, $type, $condition, $matching);

            return $matching;
        }
        $ids = self::$sql[$key] ??= self::hiddenIds($actor, $type);
        if ($ids === '') {
            return [];
        }
        $db = Database::instance();

        return array_map(intval(...), $condition === '' ? explode(', ', $ids) : ($db->get_col(
            "SELECT h.id FROM {$db->getPrefix()}" . AccessRuleRepository::table($type) . " h WHERE h.id IN ({$ids}) AND {$condition} ORDER BY h.published_at DESC, h.id DESC"
        ) ?: []));
    }

    /**
     * Welche dieser Inhalte darf die Person ganz lesen? Für Treffer aus einem Suchindex, der auch gesperrten Text kennt. Ohne
     * Zugriffsregeln alle, ohne Abfrage.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public static function readableIds(array $ids, string $type): array
    {
        $readable = self::fullTextSql('a', $type);
        if ($readable === '1 = 1' || $ids === []) {
            return $ids;
        }
        $db = Database::instance();

        return array_map(intval(...), $db->get_col("SELECT a.id FROM {$db->getPrefix()}" . AccessRuleRepository::table($type) . " a WHERE {$readable} AND a.id IN (" . implode(', ', array_map(intval(...), $ids)) . ')') ?: []);
    }

    /**
     * Spalten für das Urteil als Ergänzung einer eigenen Spaltenliste, mit führendem Komma: `"SELECT p.id, p.title" . columnsSql('p', 'post')`.
     * Damit entfällt das Nachlesen. Leer ohne Zugriffsregeln und solange die Spalte `access_rule_id` fehlt.
     *
     * @param string $alias Alias der Tabelle; '' = ohne
     */
    public static function columnsSql(string $alias, string $type): string
    {
        if (!RuleFlags::hasAccessRules() || !AccessRuleRepository::getInstance()->hasColumn($type)) {
            return '';
        }
        $prefix = ', ' . ($alias === '' ? '' : $alias . '.');

        return $prefix . implode($prefix, [
            'access_rule_id', RightsSubject::hasCategories($type) ? 'category_id' : 'content_type_id', 'author_id', 'status',
            ...(AccessRuleRepository::getInstance()->hasSchedule($type) ? [AccessSchedule::AFTER, AccessSchedule::FOR] : []),
        ]);
    }

    // ── Suchmaschinen ───────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Zeilen, die Sitemap und Meldedienste nennen dürfen, im Gaststand: öffentliche Inhalte und Teaser, außer die Regel nimmt Teaser aus
     * Suchmaschinen heraus. Ohne Zugriffsregeln dieselben Zeilen.
     *
     * @template T of array<string, mixed>|object
     * @param array<array-key, T> $rows
     * @return array<array-key, T>
     */
    public static function indexedRows(array $rows, string $type): array
    {
        if ($rows === [] || !RuleFlags::hasAccessRules()) {
            return $rows;
        }
        $decisions = self::asGuest(static fn (): array => self::decideRows($rows, $type));
        $kept = array_filter($rows, static fn (int|string $key): bool => self::isIndexed($decisions[$key]), ARRAY_FILTER_USE_KEY);

        return array_is_list($rows) ? array_values($kept) : $kept;
    }

    /** Dürfen Suchmaschinen die Seite zu diesem Urteil aufnehmen? Teaser nur, solange die Regel es erlaubt; Verborgenes nie. */
    public static function isIndexed(AccessDecision $decision): bool
    {
        return $decision->isFull()
            || (!$decision->isHidden() && AccessRuleRepository::getInstance()->find((int) $decision->ruleId)?->indexTeaser === true);
    }

    /**
     * Dürfen Suchmaschinen die Seite zu dieser Zeile aus redact() aufnehmen? Nein bei einem Teaser, dessen Regel es ausschließt, und bei
     * verborgenen Inhalten mit Regel. Ohne Zugriffsregel immer ja; Status und Termin prüft der Aufrufer.
     *
     * @param array<string, mixed>|object $row
     */
    public static function isIndexedRow(array|object $row): bool
    {
        $row = is_object($row) ? get_object_vars($row) : $row;
        $ruleId = isset($row[self::KEY_RULE]) ? (int) $row[self::KEY_RULE] : null;
        $state = (string) ($row[self::KEY_STATE] ?? AccessDecision::FULL);

        return self::isIndexed(new AccessDecision($state, ruleId: $ruleId)) && ($ruleId === null || ($row['status'] ?? '') !== 'private');
    }

    /** @param array<string, mixed>|object $row Zeile aus redact(): steht statt des Textes der Hinweis zum Zugang? */
    public static function isTeaserRow(array|object $row): bool
    {
        return (is_object($row) ? ($row->{self::KEY_STATE} ?? null) : ($row[self::KEY_STATE] ?? null)) === AccessDecision::TEASER;
    }

    /**
     * indexedRows() als Bedingung, für Listen mit Seitenzahl. Ein strengeres Urteil des Filters kennt sie nicht: Zeilen danach noch durch
     * redactRows() geben. Ohne Zugriffsregeln `1 = 1`.
     */
    public static function indexedSql(string $alias, string $type): string
    {
        if (!RuleFlags::hasAccessRules()) {
            return '1 = 1';
        }
        $repository = AccessRuleRepository::getInstance();
        $rules = array_filter($repository->all(), static fn (AccessRule $rule): bool => $rule->indexTeaser);

        return $repository->effectiveSql($alias, $type, array_values(array_map(static fn (AccessRule $rule): int => $rule->id, $rules)), true);
    }

    /**
     * Inhalte mit Regel, deren Bedingung die angemeldete Person erfüllt, für „Deine Inhalte“ (4.6.2): jetzt freie oder solche, die für sie
     * später aufgehen. Was sie nur als Autor, Redaktion oder Administration liest, zählt nicht. Status und Termin prüft der Aufrufer,
     * ein strengeres Urteil des Filters kennt die Bedingung nicht.
     *
     * @return array{where: string, days: string}|null `days`: Ausdruck für die Tage bis zur Freigabe, bei freien '0'; null = nichts
     */
    public static function memberSql(string $alias, string $type, bool $upcoming): ?array
    {
        $actor = self::actor();
        if ($actor->userId <= 0 || !RuleFlags::hasAccessRules()) {
            return null;
        }
        $repository = AccessRuleRepository::getInstance();
        $column = $alias === '' ? '' : $alias . '.';
        [$rules, $dated] = self::metRules($actor, $type);
        $open = $rules === [] ? [] : [$repository->effectiveSql($alias, $type, $rules, false)];
        $later = [];
        foreach ($dated as ['days' => $days, 'rules' => $ids]) {
            $effective = $repository->effectiveSql($alias, $type, $ids, false);
            if ($effective === '1 = 0') {
                continue;
            }
            $schedule = AccessSchedule::sql($column, $days);
            $open[] = "({$effective} AND {$schedule})";
            if ($days !== []) {
                $later["({$effective} AND NOT {$schedule} AND " . AccessSchedule::laterSql($column, $days) . ')'] = AccessSchedule::waitSql($column, $days);
            }
        }
        $parts = array_diff($upcoming ? array_keys($later) : $open, ['1 = 0']);
        if ($parts === []) {
            return null;
        }
        $cases = '';
        foreach ($upcoming ? $later : [] as $where => $wait) {
            $cases .= " WHEN {$where} THEN {$wait}";
        }

        return ['where' => '(' . implode(' OR ', $parts) . ')', 'days' => $cases === '' ? '0' : "CASE{$cases} ELSE 0 END"];
    }

    private static function key(string $kind, RightsActor $actor, string $rest): string
    {
        // Mit dem Datum: Ein Lauf über Mitternacht rechnet neu.
        return implode('|', [$kind, $actor->userId, $actor->role(), (int) self::hasFilter(), date('Y-m-d'), $rest]);
    }

    private static function readable(RightsActor $actor, string $alias, string $type, bool $public): string
    {
        $repository = AccessRuleRepository::getInstance();
        $column = $alias === '' ? '' : $alias . '.';
        // Gäste erfüllen keine Bedingung; die Regeln zu lesen lohnt nicht.
        [$rules, $dated] = $actor->userId <= 0 || self::hasFilter() ? [[], []] : self::metRules($actor, $type);
        $parts = [$repository->effectiveSql($alias, $type, $rules, $public)];
        foreach ($dated as ['days' => $days, 'rules' => $ids]) {
            $effective = $repository->effectiveSql($alias, $type, $ids, false);
            $parts[] = $effective === '1 = 0' ? $effective : "({$effective} AND " . AccessSchedule::sql($column, $days) . ')';
        }
        if ($actor->userId > 0) {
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

    /**
     * Regeln, die die Person erfüllt: sofort wirksame und solche, bei denen eine Zeitangabe zählt, mit den Tagen ihrer Mitgliedschaften.
     *
     * @return array{0: list<int>, 1: array<string, array{days: list<int>, rules: list<int>}>} gleiche Tage teilen sich einen Eintrag;
     *     negative Tage gehören zu einem künftigen Beginn
     */
    private static function metRules(RightsActor $actor, string $type): array
    {
        $repository = AccessRuleRepository::getInstance();
        $schedules = $repository->hasSchedule($type);
        // Ohne Merker ist der Beginn der Mitgliedschaft nicht nötig. Trägt ein Inhalt trotzdem eine Zeitangabe, fehlt er.
        $ask = $schedules && RuleFlags::hasSchedules();
        $rules = $dated = [];
        foreach ($repository->all() as $rule) {
            if (!self::meets($actor, $rule)) {
                continue;
            }
            $since = $ask ? self::metSince($actor, $rule) : ($schedules ? [] : true);
            if ($since === true) {
                $rules[] = $rule->id;
                continue;
            }
            $days = array_values(array_unique(array_filter(array_map(static fn (MembershipTerm $term): ?int => $term->day(), $since), is_int(...))));
            sort($days);
            $key = implode(',', $days);
            $dated[$key] = ['days' => $days, 'rules' => [...($dated[$key]['rules'] ?? []), $rule->id]];
        }

        return [$rules, $dated];
    }

    /**
     * Nummern der verborgenen Inhalte mit Regel, die die Person lesen darf, mit Komma getrennt.
     *
     * @param list<int> $matching davon die, für die `$condition` gilt
     */
    private static function hiddenIds(RightsActor $actor, string $type, string $condition = '1 = 1', array &$matching = []): string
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

        $ids = [];
        foreach ($db->get_results(
            "SELECT h.id, ({$condition}) AS matches FROM {$db->getPrefix()}" . AccessRuleRepository::table($type) . " h WHERE h.status = 'private' AND (h.published_at IS NULL OR h.published_at <= '{$now}')"
            . ($definition !== null ? ' AND h.content_type_id = ' . $definition->id : '') . " AND COALESCE({$ruled}, 0) = 0 AND {$readable} ORDER BY h.published_at DESC, h.id DESC LIMIT " . self::MAX_HIDDEN
        ) ?: [] as $row) {
            $ids[] = (int) $row->id;
            if ((int) $row->matches === 1) {
                $matching[] = (int) $row->id;
            }
        }

        return implode(', ', $ids);
    }

    // ── Schwärzen ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Zeile für die Ausgabe: Ohne Leserecht sind Text, Sprachfassungen, Feldwerte und daraus abgeleitete Angaben leer; `access_state` nennt
     * den Zustand, `access_rule` die Regel, dazu kommen die Felder zur Zeitangabe ({@see KEY_REASON}). `excerpt` und `meta_description` bleiben, sie schreibt die Redaktion. Ein verborgener Inhalt
     * verliert auch Titel, Auszug und Bild. Aus lesbarem Text entfallen die Blöcke, die die Person nicht sehen darf. Objekte kommen als
     * Kopie zurück. Ohne Zugriffsregeln ist es dieselbe Zeile.
     *
     * Nach dem Einsetzen der Sprachfassung aufrufen (`localizePost()`, `hydrate()`), vor SEO, Auszug und Vorlage.
     *
     * @template T of array<string, mixed>|object
     * @param T $row
     * @return T
     */
    public static function redact(array|object $row, string $type): array|object
    {
        return RuleFlags::hasAccessRules() ? self::apply($row, self::decide($row, $type), $type) : self::withoutForeignBlocks($row, $type);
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
        if ($rows === []) {
            return $rows;
        }
        if (!RuleFlags::hasAccessRules()) {
            return array_map(static fn (array|object $row): array|object => self::withoutForeignBlocks($row, $type), $rows);
        }
        $result = [];
        foreach (self::decideRows($rows, $type) as $key => $decision) {
            if (!$decision->isHidden()) {
                $result[$key] = self::apply($rows[$key], $decision, $type);
            }
        }

        return array_is_list($rows) ? array_values($result) : $result;
    }

    /**
     * Zeile, die ein Lesedienst des Kerns an Themes und Plugins gibt (`PageManager::getPage()` und ähnliche): wie redact(). In der Verwaltung
     * bekommt ein Konto mit Leserecht alle Blöcke, sonst fehlten sie nach dem Speichern.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function delivered(array $row, string $type): array
    {
        return defined('CMS_MODE') && CMS_MODE === 'admin' && self::decide($row, $type)->isFull() ? $row : self::redact($row, $type);
    }

    /**
     * Werte für ein Schreiben durch Themes und Plugins ohne die Felder, die nur leer zurückkommen, weil delivered() sie geschwärzt hat: Der
     * gespeicherte Text bleibt. Ohne Regeln dieselben Werte.
     *
     * @param array<string, mixed> $stored gespeicherte Zeile mit dem ganzen Text
     * @param array<string, mixed> $values Spalte => neuer Wert
     * @return array<string, mixed>|null null = der neue Text verlöre Blöcke, die das Konto nicht sehen darf
     */
    public static function withoutBlanks(array $stored, array $values, string $type): ?array
    {
        $shown = self::delivered($stored, $type);
        foreach ($values as $name => $value) {
            if (!array_key_exists($name, $stored) || $shown[$name] === $stored[$name]) {
                continue;
            }
            if ((string) $value === (string) $shown[$name]) {
                unset($values[$name]);
            } elseif (self::isText($name) && BlockRules::count((string) $value) < BlockRules::count((string) $stored[$name])) {
                return null;
            }
        }

        return $values;
    }

    /**
     * @template T of array<string, mixed>|object
     * @param T $row
     * @return T
     */
    private static function apply(array|object $row, AccessDecision $decision, string $type): array|object
    {
        if ($decision->isFull()) {
            $row = self::withoutForeignBlocks($row, $type);
        }
        $values = is_object($row) ? get_object_vars($row) : $row;
        $changes = [self::KEY_STATE => $decision->state, self::KEY_RULE => $decision->ruleId] + self::datesOf($decision);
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

        return self::with($row, $changes);
    }

    /**
     * Felder zur Zeitangabe; leer ohne sie, bei verborgenen Inhalten und wenn der Filter aus einem anderen Grund gesperrt hat.
     *
     * @return array<string, string>
     */
    private static function datesOf(AccessDecision $decision): array
    {
        return match (true) {
            $decision->isHidden() => [],
            $decision->isFull() => $decision->closesAt === '' ? [] : [self::KEY_CLOSES => $decision->closesAt],
            in_array($decision->reason, [AccessDecision::SCHEDULED, AccessDecision::EXPIRED], true) => [self::KEY_REASON => $decision->reason, self::KEY_OPENS => $decision->opensAt, self::KEY_CLOSES => $decision->closesAt],
            default => [],
        };
    }

    /**
     * Blockregeln auf die Textspalten der Zeile anwenden. Auch ohne Merker, siehe filterBlocks(); ohne Blockregel dieselbe Zeile.
     *
     * @template T of array<string, mixed>|object
     * @param T $row
     * @return T
     */
    private static function withoutForeignBlocks(array|object $row, string $type): array|object
    {
        $changes = [];
        foreach (is_object($row) ? get_object_vars($row) : $row as $name => $value) {
            if (is_string($value) && str_contains($value, 'cmsAccess') && self::isText((string) $name) && ($filtered = self::filterBlocks($value, $row, $type)) !== $value) {
                $changes[$name] = $filtered;
            }
        }

        return $changes === [] ? $row : self::with($row, $changes);
    }

    /**
     * @param array<string, mixed>|object $row
     * @param array<string, mixed> $changes
     */
    private static function with(array|object $row, array $changes): array|object
    {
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

    /** Feldwerte eines gesperrten Inhalts als JSON: nur Felder mit der Einstellung „Im Teaser zeigen“; null = keine. */
    public static function teaserFields(mixed $json): ?string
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
        if (!str_contains($json, 'cmsAccess') || self::$preview !== null) {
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
     * Text ohne jeden Block mit Regel, gleich wer fragt: für Suchindex und andere Auszüge, die alle Personen teilen.
     */
    public static function withoutRuledBlocks(string $json): string
    {
        if (!str_contains($json, 'cmsAccess')) {
            return $json;
        }
        $document = json_decode($json, true);
        if (!is_array($document)) {
            return in_array(ltrim($json)[0] ?? '', ['{', '['], true) ? '' : $json;
        }
        $changed = false;
        $document = self::filterDocument($document, static fn (): bool => false, $changed);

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
     * Jeden Block mit den Blockregeln besuchen, die für ihn gelten: seine eigene und die der Spalten und Akkordeons, in denen er steht.
     *
     * @param list<mixed> $blocks
     * @param \Closure(array<array-key, mixed>, list<mixed>): void $visit Block und Angaben `tunes.cmsAccess`, die äußerste zuerst
     * @param list<mixed> $outer
     */
    public static function walkBlocks(array $blocks, \Closure $visit, array $outer = []): void
    {
        $left = 0;
        $around = [];
        foreach ($blocks as $block) {
            if (!is_array($block) || !isset($block['data'])) {
                continue;
            }
            $accordion = EditorJsContentNormalizer::blockType($block) === 'accordion';
            $tunes = [...$outer, ...($left > 0 && !$accordion ? $around : [])];
            if (is_array($block['tunes'] ?? null) && array_key_exists('cmsAccess', $block['tunes'])) {
                $tunes[] = $block['tunes']['cmsAccess'];
            }
            $visit($block, $tunes);
            // Wie filterList(): Ein Akkordeon nimmt die folgenden Blöcke bis zum nächsten auf.
            [$left, $around] = $accordion ? [max(1, (int) ($block['data']['settings']['blockCount'] ?? 3)), $tunes] : [$left - 1, $around];
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            foreach ([...(is_array($data['cols'] ?? null) ? $data['cols'] : []), $data['content'] ?? null, $data['blocks'] ?? null] as $inside) {
                $inside = is_array($inside) ? $inside['blocks'] ?? $inside : null;
                if (is_array($inside) && array_is_list($inside)) {
                    self::walkBlocks($inside, $visit, $tunes);
                }
            }
        }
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

    /**
     * Blöcke zeigen wie einer Person, die jede gültige Regel erfüllt, solange `$work` läuft: „nur für“ erscheint, „nicht für“ fehlt. Nur für
     * die Vorschau der Redaktion ({@see AccessPreview}), deren Recht vorher geprüft ist.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function asMember(\Closure $work): mixed
    {
        self::$member++;
        try {
            return $work();
        } finally {
            self::$member--;
        }
    }

    /**
     * Diesen einen Inhalt samt allen Blöcken zeigen, solange `$work` läuft: nur für Vorschau-Links und Vorschauen der Redaktion, deren Recht
     * vorher geprüft ist. Nur um die Aufbereitung des Textes legen, nicht um die ganze Seite. Andere Inhalte bleiben geprüft.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function asPreview(string $type, int $id, \Closure $work): mixed
    {
        $before = self::$preview;
        self::$preview = ['type' => $type, 'id' => $id];
        try {
            return $work();
        } finally {
            self::$preview = $before;
        }
    }

    /**
     * Für dieses Konto statt für das angemeldete entscheiden, solange `$work` läuft (4.6.2): nur für Läufe des Kerns ohne Anmeldung wie
     * {@see MemberDigest}. Ein asGuest() darin geht vor. Die Rechte sind die der Rolle.
     *
     * @internal
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function asUser(int $userId, string $role, \Closure $work): mixed
    {
        $before = self::$user;
        self::$user = RightsActor::forRole($role, $userId);
        try {
            return $work();
        } finally {
            self::$user = $before;
        }
    }

    public static function isGuest(): bool
    {
        return self::actor()->userId <= 0;
    }

    private static function actor(): RightsActor
    {
        return self::$guest > 0 ? RightsActor::forRole('', 0, static fn (): bool => false) : self::$user ?? RightsActor::current();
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
        $columns = ['id', 'author_id', 'status', 'slug', RightsSubject::hasCategories($type) ? 'category_id' : 'content_type_id'];
        // Nur, wo sie gefragt sind: Für Gäste spielt die Zeitangabe keine Rolle.
        array_push($columns, ...array_intersect([AccessSchedule::AFTER, AccessSchedule::FOR], $needed), ...['access_rule_id']);
        $has = static fn (array $row, array $names): bool => array_all($names, static fn (string $name): bool => array_key_exists($name, $row));
        // Nur Aufrufe der Website: Wartung und Verwaltung ändern Inhalte und fragen danach erneut.
        $remember = defined('CMS_MODE') && CMS_MODE === 'web';
        foreach ($rows as $key => $row) {
            $id = (int) ($row['id'] ?? 0);
            if (!$has($row, $needed)) {
                // Auch das Gemerkte muss alles Gefragte nennen: Ohne Zeitangabe gälte der Inhalt als sofort frei.
                if (isset(self::$facts[$type . '|' . $id]) && $has(self::$facts[$type . '|' . $id] + $row, $needed)) {
                    $rows[$key] = self::$facts[$type . '|' . $id] + $row;
                } else {
                    $missing[$key] = $id;
                }
            } elseif ($remember && $id > 0 && $has($row, $columns)) {
                self::$facts[$type . '|' . $id] = array_intersect_key($row, array_flip([...$columns, AccessSchedule::AFTER, AccessSchedule::FOR]));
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
                if (!AccessRuleRepository::getInstance()->hasColumn($type)) {
                    array_pop($columns);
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
