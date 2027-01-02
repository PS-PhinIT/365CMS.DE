<?php
/**
 * Zugriffsregeln in Import und Export (4.6.1).
 *
 * Jeder Datensatz nennt unter `access`, was für ihn gilt:
 *
 *   {"own": 3, "effective": 3, "after": 7, "for": null, "names": {"3": "Nur Premium", "5": "Intern"}}
 *
 * `own` ist die eigene Angabe (null = erbt, 0 = öffentlich), `effective` die wirksame Regel der Quelle (0 = öffentlich, -1 = nicht lesbar).
 * `names` nennt jede Regel, auch die der Blöcke im Text. Nummern gelten nur in der Quelle; hier zählt die mit demselben Paket eingespielte
 * Regel, sonst die mit demselben Namen. `after` und `for` sind die Zeitangabe eines Inhalts (4.6.2), beide null = keine; fehlen sie wie in
 * Paketen aus 4.6.1, bleibt die gespeicherte.
 *
 * Fehlt die Regel hier, wird der Inhalt Entwurf und der Bericht nennt sie. Ein Block mit fehlender Regel bleibt für alle verborgen. Erbte der
 * Inhalt in der Quelle eine Regel und hier keine, bekommt er sie selbst. Ohne Zugriffsregeln bleibt ein Paket wie in 4.6.0.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Database;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\ContentTypes\ImportContext;

if (!defined('ABSPATH')) {
    exit;
}

final class AccessExchange
{
    /** Feld am Datensatz */
    public const KEY = 'access';

    /** Namensraum im ImportContext und Kennung des Inhaltstyps „Zugriffsregeln“ */
    public const TYPE = 'access_rule';

    private const ENTRY = RightsSubject::TYPE_ENTRY;
    private const CONTENT_TYPE = 'content_type';

    private function __construct()
    {
    }

    // ── Export ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Angaben zum Zugriff ergänzen. Ohne Zugriffsregel kommen dieselben Datensätze ohne Abfrage zurück.
     *
     * @param string $type Kennung im Paket, etwa `post`, `page`, `content_entry`, `category`, `content_type`
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    public static function export(string $type, array $records): array
    {
        if ($records === [] || $type === self::TYPE || !RuleFlags::hasAccessRules()) {
            return $records;
        }
        $repository = AccessRuleRepository::getInstance();
        $rows = self::rows($type, array_map(intval(...), array_column($records, 'id')));
        foreach ($records as &$record) {
            $access = [];
            $row = $rows[(int) ($record['id'] ?? 0)] ?? null;
            if ($type === self::CONTENT_TYPE) {
                $own = $repository->typeDefault((string) ($record['key'] ?? ''));
                $access = ['own' => $own, 'effective' => (int) $own];
            } elseif ($row !== null) {
                $own = $row['access_rule_id'] === null ? null : (int) $row['access_rule_id'];
                $origin = $type === AccessRuleRepository::TYPE_CATEGORY ? ['rule' => $own, 'source' => ''] : AccessChange::origin($type === self::ENTRY ? (string) ($record['content_type'] ?? '') : $type, $row);
                $access = ['own' => $own, 'effective' => $origin['source'] === 'unavailable' ? -1 : (int) $origin['rule']];
                if (array_key_exists(AccessSchedule::AFTER, $row)) {
                    $schedule = AccessSchedule::ofRow($row)->columns();
                    $access += ['after' => $schedule[AccessSchedule::AFTER], 'for' => $schedule[AccessSchedule::FOR]];
                }
            }
            $used = array_filter([(int) ($access['own'] ?? 0), (int) ($access['effective'] ?? 0)], static fn (int $id): bool => $id > 0);
            array_walk_recursive($record, static function (mixed $value) use (&$used): void {
                if (is_string($value) && self::mayRule($value)) {
                    self::mapBlocks($value, static function (int $rule) use (&$used): int {
                        $used[] = $rule;

                        return $rule;
                    });
                }
            });
            $names = [];
            foreach (array_unique($used) as $id) {
                $name = $repository->find($id)?->name;
                if ($name !== null) {
                    $names[$id] = $name;
                }
            }
            if ($access !== [] || $names !== []) {
                $record[self::KEY] = $access + ['names' => $names];
            }
        }
        unset($record);

        return $records;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private static function rows(string $type, array $ids): array
    {
        $columns = match ($type) {
            ContentWorkflow::TYPE_POST, ContentWorkflow::TYPE_PAGE => 'id, slug, category_id, access_rule_id',
            self::ENTRY => 'id, slug, content_type_id, access_rule_id',
            AccessRuleRepository::TYPE_CATEGORY => 'id, access_rule_id',
            default => '',
        };
        if ($columns === '' || !AccessRuleRepository::getInstance()->hasColumn($type)) {
            return [];
        }
        $columns .= AccessRuleRepository::getInstance()->hasSchedule($type) ? ', ' . AccessSchedule::AFTER . ', ' . AccessSchedule::FOR : '';
        $db = Database::instance();
        $rows = [];
        foreach ($db->get_results("SELECT {$columns} FROM {$db->getPrefix()}" . AccessRuleRepository::table($type) . ' WHERE id IN (' . implode(', ', $ids) . ')') ?: [] as $row) {
            $rows[(int) $row->id] = (array) $row;
        }

        return $rows;
    }

    // ── Import ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Blockregeln auf die Regeln dieser Website umstellen, in allen Texten des Datensatzes.
     *
     * @param array<string, mixed> $record
     * @return array{0: array<string, mixed>, 1: string} Datensatz und Hinweis auf fehlende Regeln
     */
    public static function importBlocks(array $record, ImportContext $context): array
    {
        $missing = [];
        $blocks = 0;
        array_walk_recursive($record, static function (mixed &$value) use ($record, $context, &$missing, &$blocks): void {
            if (is_string($value) && self::mayRule($value)) {
                $value = self::mapBlocks($value, static function (int $rule) use ($record, $context, &$missing, &$blocks): int {
                    $target = self::target($rule, $record, $context);
                    if ($target === null) {
                        $missing[$rule] = self::name($rule, $record);
                        $blocks++;
                    }

                    return $target ?? 0;
                });
            }
        });

        return [$record, $blocks === 0 ? '' : AccessText::get('exchange.blocks', ['rules' => AccessText::names(array_values($missing))])];
    }

    /**
     * Angabe zum Zugriff für einen importierten Inhalt.
     *
     * @param string $type `post`, `page` oder Schlüssel des Inhaltstyps
     * @param array<string, mixed> $record
     * @param array<string, mixed> $row künftiger Stand ohne neue Angabe: `author_id`, `category_id`, `slug`, beim Überschreiben auch `id` und
     *     die gespeicherte `access_rule_id` samt Zeitangabe
     * @return array{values: array{access_rule_id?: int|null, access_after_days?: int|null, access_for_days?: int|null}, draft: bool, notice: string} `values` für die Zeile; `draft`: darf nicht erscheinen
     */
    public static function forContent(string $type, array $record, ImportContext $context, array $row): array
    {
        $access = $record[self::KEY] ?? null;
        if (!is_array($access) || !array_key_exists('effective', $access)) {
            return ['values' => [], 'draft' => false, 'notice' => ''];
        }
        // Ein unlesbarer Wert gilt wie eine fehlende Regel, nicht wie „öffentlich“.
        $own = AccessRuleRepository::storedRule($access['own'] ?? null);
        $effective = AccessRuleRepository::storedRule($access['effective']) ?? AccessRuleRepository::UNREADABLE;
        $stored = ($row['access_rule_id'] ?? null) === null ? null : (int) $row['access_rule_id'];
        $repository = AccessRuleRepository::getInstance();
        $missing = ['values' => [], 'draft' => true, 'notice' => AccessText::get('exchange.missing', ['rule' => self::name($own > 0 ? $own : $effective, $record)])];
        if (!$repository->hasColumn($type) || ($type === ContentWorkflow::TYPE_PAGE && $repository->isExemptPage((int) ($row['id'] ?? 0), (string) ($row['slug'] ?? '')))) {
            // Hier trägt der Inhalt keine Regel. Galt in der Quelle eine, wäre er offen.
            return $effective === 0 ? ['values' => [], 'draft' => false, 'notice' => ''] : $missing;
        }
        // Regel der Quelle, die hier gebraucht wird: die eigene, oder die geerbte, wenn der Inhalt hier keine erbt.
        $needed = match (true) {
            $own > 0 => $own,
            $own === null && $effective !== 0 && (int) AccessChange::origin($type, ['access_rule_id' => null] + $row)['rule'] <= 0 => $effective,
            default => 0,
        };
        $wanted = $needed === 0 ? $own : self::target($needed, $record, $context);
        if ($needed !== 0 && $wanted === null) {
            return $missing;
        }
        $schedule = null;
        $notice = '';
        if (array_key_exists('after', $access) && array_key_exists('for', $access)) {
            $schedule = AccessSchedule::parse($access['after'], $access['for']);
            $notice = match (true) {
                $schedule === null => AccessText::get('schedule.invalid', ['max' => AccessSchedule::MAX_DAYS]),
                $schedule->isSet() && !$repository->hasSchedule($type) => AccessText::get('exchange.schedule_missing'),
                default => '',
            };
            // Nicht gespeichert heißt hier früher offen als in der Quelle, deshalb Entwurf.
            $schedule = $notice !== '' || !$repository->hasSchedule($type) || $schedule?->equals(AccessSchedule::ofRow($row)) ? null : $schedule;
        }
        $values = ($wanted === $stored ? [] : ['access_rule_id' => $wanted]) + ($schedule?->columns() ?? []);
        if ($values !== [] && AccessChange::assignRefusal($context->userId, $type, ['access_rule_id' => $stored] + $row, $wanted, $schedule) !== null) {
            return ['values' => [], 'draft' => $notice !== '', 'notice' => trim(AccessText::get('exchange.refused') . ' ' . $notice)];
        }
        if ($schedule?->isSet()) {
            RuleFlags::markSchedules(Database::instance());
        }

        return ['values' => $values, 'draft' => $notice !== '', 'notice' => $notice];
    }

    /**
     * Ablehnung, wenn der Text des Pakets im überschriebenen Inhalt gesperrte Blöcke öffnet: wie in den Editoren (D46-50, {@see BlockRules::refusal()}).
     *
     * @param string $type `post`, `page` oder Schlüssel des Inhaltstyps
     * @param array<string, mixed> $stored gespeicherter Inhalt mit `id`, `author_id`, `status`, `content` und `content_en`
     * @param array<string, mixed> $values neue Werte; fehlende Texte bleiben
     */
    public static function blockRefusal(string $type, array $stored, array $values, ImportContext $context): ?string
    {
        if (!BlockRules::inUse((string) ($stored['content'] ?? ''), (string) ($stored['content_en'] ?? ''))) {
            return null;
        }
        $texts = array_map(static fn (mixed $text): string => (string) $text, array_intersect_key($values, ['content' => 1, 'content_en' => 1]));

        return BlockRules::refusal(RightsSubject::ofRow($type, $stored), ContentStatus::isPublishing((string) ($stored['status'] ?? '')), $stored, $texts, $context->userId)['error'] ?? null;
    }

    /**
     * Vorgabe einer Kategorie oder eines Inhaltstyps übernehmen, nach dem Speichern aufrufen. Eine Vorgabe setzt nur, wer Regeln verwaltet.
     * Würden vorhandene Inhalte dadurch für mehr Personen lesbar, bleibt es beim alten Stand: Die Rückfrage dazu stellt nur die Verwaltung.
     *
     * @param string $kind `category` oder `content_type`
     * @param int|string $target Nummer der Kategorie oder Schlüssel des Inhaltstyps
     * @param array<string, mixed> $record
     * @return string Hinweis für den Bericht
     */
    public static function applyDefault(string $kind, int|string $target, array $record, ImportContext $context): string
    {
        $own = is_array($record[self::KEY] ?? null) ? AccessRuleRepository::storedRule($record[self::KEY]['own'] ?? null) : null;
        if ($own === null) {
            return '';
        }
        $rule = $own === 0 ? 0 : self::target($own, $record, $context);
        if ($rule === null) {
            return AccessText::get('exchange.default_missing', ['rule' => self::name($own, $record)]);
        }
        $repository = AccessRuleRepository::getInstance();
        $isCategory = $kind === AccessRuleRepository::TYPE_CATEGORY;
        $stored = $isCategory ? ($repository->categories()[(int) $target]['rule'] ?? null) : $repository->typeDefault((string) $target);
        if ($stored === $rule) {
            return '';
        }
        $impact = $isCategory ? AccessImpact::ofCategoryRule((int) $target, $rule) : AccessImpact::ofTypeDefault((string) $target, $rule);
        if ($impact->opened > 0 || !self::may($context->userId)) {
            return AccessText::get('exchange.default_refused');
        }
        $result = $isCategory ? $repository->assign($kind, [(int) $target], $rule, $context->userId) : $repository->setTypeDefault((string) $target, $rule, $context->userId);

        return $result['success'] ? '' : (string) ($result['error'] ?? '');
    }

    /** Würde die Kategorie unter dieser Oberkategorie Inhalte für mehr Personen öffnen? Ohne Zugriffsregeln nein, ohne Abfrage. */
    public static function parentOpens(int $categoryId, int $parentId): bool
    {
        return RuleFlags::hasAccessRules() && AccessImpact::ofCategoryParent($categoryId, $parentId)->opened > 0;
    }

    /** Darf das Konto Regeln verwalten? 0: Das CMS handelt selbst. */
    public static function may(int $userId): bool
    {
        if ($userId <= 0) {
            return true;
        }
        $current = RightsActor::current();

        return ($current->userId === $userId ? $current : RightsActor::forUser($userId))->can(AccessChange::CAPABILITY);
    }

    // ── Hilfen ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Regel dieser Website zu einer Nummer der Quelle.
     *
     * @param array<string, mixed> $record
     */
    private static function target(int $rule, array $record, ImportContext $context): ?int
    {
        $repository = AccessRuleRepository::getInstance();
        $mapped = $rule > 0 ? (int) $context->resolve(self::TYPE, $rule) : 0;
        if ($mapped > 0) {
            return $repository->find($mapped)?->id;
        }
        $name = self::names($record)[$rule] ?? null;
        if (!is_string($name) || $name === '') {
            return null;
        }

        return self::byName($name)?->id;
    }

    /** Namen sind ohne Groß und Klein eindeutig. */
    public static function byName(string $name): ?AccessRule
    {
        return array_find(AccessRuleRepository::getInstance()->all(), static fn (AccessRule $rule): bool => mb_strtolower($rule->name) === mb_strtolower(trim($name)));
    }

    /** @param array<string, mixed> $record @return array<array-key, mixed> */
    private static function names(array $record): array
    {
        $access = $record[self::KEY] ?? null;

        return is_array($access) && is_array($access['names'] ?? null) ? $access['names'] : [];
    }

    /** @param array<string, mixed> $record */
    private static function name(int $rule, array $record): string
    {
        $name = self::names($record)[$rule] ?? null;

        return is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, AccessRuleRepository::NAME_MAX) : '#' . ($rule === AccessRuleRepository::UNREADABLE ? '?' : max(0, $rule));
    }

    /** Kann der Text eine Blockregel enthalten? JSON darf jeden Buchstaben auch als `\uXXXX` schreiben; der Sanitizer liest beides. */
    private static function mayRule(string $json): bool
    {
        return str_contains($json, 'cmsAccess') || (str_contains($json, '\\u00') && str_contains((string) json_encode(json_decode($json), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), 'cmsAccess'));
    }

    /**
     * Jede Blockregel eines Textes ersetzen, auch in Spalten, Akkordeons und Textfeldern. 0 = fehlt, der Block bleibt verborgen.
     *
     * @param \Closure(int): int $map
     */
    private static function mapBlocks(string $json, \Closure $map): string
    {
        $document = json_decode($json);
        if (!is_object($document) && !is_array($document)) {
            return $json;
        }
        $changed = false;
        $visit = static function (mixed &$node) use (&$visit, &$changed, $map): void {
            if (is_string($node) && self::mayRule($node)) {
                $inside = self::mapBlocks($node, $map);
                $changed = $changed || $inside !== $node;
                $node = $inside;

                return;
            }
            if (!is_array($node) && !is_object($node)) {
                return;
            }
            $tune = is_object($node) && is_object($node->tunes ?? null) ? $node->tunes->cmsAccess ?? null : null;
            if (is_object($tune) && is_int($tune->rule ?? null) && $tune->rule > 0) {
                $target = $map($tune->rule);
                if ($target !== $tune->rule) {
                    $tune->rule = $target;
                    if ($target <= 0) {
                        $tune->mode = ContentAccess::MODE_ONLY;
                    }
                    $changed = true;
                }
            }
            foreach ($node as &$child) {
                $visit($child);
            }
        };
        $visit($document);

        return $changed ? (string) json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION) : $json;
    }
}
