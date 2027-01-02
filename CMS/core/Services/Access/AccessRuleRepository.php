<?php
/**
 * Zugriffsregeln lesen, schreiben und zuordnen (4.6.1, `access_rules`, `access_rule_conditions` und `access_rule_id` an Inhalten und
 * Kategorien; die Vorgabe eigener Inhaltstypen steht in `content_types.settings_json`, die für Beiträge und Seiten in zwei Einstellungen).
 *
 * Reihenfolge der Angaben: Inhalt, Hauptkategorie mit ihren Eltern, Inhaltstyp. Die erste gilt allein. null = erbt, 0 = öffentlich,
 * größer 0 = diese Regel. Zusatzkategorien zählen nicht.
 *
 * Lesen: zwei Abfragen je Anfrage (Regeln mit Bedingungen, Kategorien), beide erst bei Bedarf. Schreibzugriffe auf diese Tabellen
 * verwerfen den Stand (`Database::noteWrite()`).
 *
 * Schreiben: Änderung und Merker ({@see RuleFlags}) in einer Transaktion, danach Protokoll mit altem und neuem Stand und neue
 * Inhaltsversion. Ob das Konto darf, prüft der Aufrufer: `content_access.manage` für Regeln und Vorgaben, D46-50 für Zuordnungen.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\AuditLogger;
use CMS\CacheManager;
use CMS\Database;
use CMS\Logger;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Translation\EnglishTextReader;
use CMS\Services\Content\Types\ContentTypeDefinition;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\FeedService;
use CMS\Services\Links\LinkReplacer;
use CMS\Services\OptionStore;
use CMS\Services\PublicApi\ApiMediaReader;
use CMS\Services\SEOService;
use CMS\Services\Trash\PageTrashProvider;
use CMS\Services\UserService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type Usage array{posts: int, pages: int, entries: int, categories: list<string>, types: list<string>, blocks: int, revisions: int}
 */
final class AccessRuleRepository
{
    public const NAME_MAX = 120;
    public const NOTICE_MAX = 2000;
    public const MAX_CONDITIONS = 50;

    /** Vorgabe für Beiträge und Seiten; leer = keine. */
    public const DEFAULT_OPTIONS = [ContentWorkflow::TYPE_POST => 'content_access_default_post', ContentWorkflow::TYPE_PAGE => 'content_access_default_page'];

    /** Ziel von assign() neben `post`, `page` und eigenen Typen. */
    public const TYPE_CATEGORY = 'category';

    /** Kontaktseite (D46-48), wie `CMS\Ops\ScheduledPages`. */
    public const EXEMPT_SLUGS = ['contact', 'kontakt'];

    /** Nummer, die es als Regel nicht gibt: höchster Wert von `access_rule_id`. */
    public const UNREADABLE = 4294967295;

    private static ?self $instance = null;

    /** @var array<int, AccessRule>|null|false null = noch nicht gelesen, false = nicht lesbar */
    private array|null|false $rules = null;

    /** @var array<int, array{parent: int, rule: int|null, name: string}>|null|false */
    private array|null|false $tree = null;

    /** @var array<int, int|null> Kategorie => wirksame Angabe samt Eltern */
    private array $effective = [];

    public static function getInstance(): self
    {
        return self::$instance ??= new self(Database::instance());
    }

    public function __construct(private readonly Database $db)
    {
    }

    /** Gelesenen Stand verwerfen. */
    public static function flush(): void
    {
        if (self::$instance !== null) {
            self::$instance->rules = null;
            self::$instance->tree = null;
            self::$instance->effective = [];
        }
    }

    // ── Lesen ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<int, AccessRule> Nummer => Regel, nach Name; leer auch, wenn sie nicht lesbar sind */
    public function all(): array
    {
        return $this->load() ?: [];
    }

    public function find(int $id): ?AccessRule
    {
        return $this->all()[$id] ?? null;
    }

    /** @return array<int, array{parent: int, rule: int|null, name: string}> Kategorien mit ihrer eigenen Angabe, nach Name; leer auch, wenn sie nicht lesbar sind */
    public function categories(): array
    {
        return $this->tree() ?: [];
    }

    /** Vorgabe des Typs: null = keine, 0 = öffentlich, sonst die Regel. */
    public function typeDefault(string $type): ?int
    {
        if (isset(self::DEFAULT_OPTIONS[$type])) {
            return self::storedRule(OptionStore::getInstance()->get(self::DEFAULT_OPTIONS[$type]));
        }

        return ContentTypeRepository::getInstance()->byKey($type)?->accessRuleId;
    }

    /** Gespeicherte Vorgabe lesen. Ein beschädigter Wert gilt wie eine gelöschte Regel: Er sperrt. */
    public static function storedRule(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (is_int($value) && $value >= 0) || (is_string($value) && ctype_digit($value)) ? (int) $value : self::UNREADABLE;
    }

    /**
     * Angabe der Kategorie oder ihrer nächsten Elternkategorie mit einer Angabe. Eine fehlerhafte Verkettung endet.
     *
     * @return int|null|false null = keine Angabe, false = nicht lesbar
     */
    public function categoryRule(int $categoryId): int|null|false
    {
        $tree = $this->tree();
        if ($tree === false) {
            return false;
        }
        if (!array_key_exists($categoryId, $this->effective)) {
            $rule = null;
            $seen = [];
            for ($id = $categoryId; $rule === null && isset($tree[$id]) && !isset($seen[$id]); $id = $tree[$id]['parent']) {
                $seen[$id] = true;
                $rule = $tree[$id]['rule'];
            }
            $this->effective[$categoryId] = $rule;
        }

        return $this->effective[$categoryId];
    }

    /**
     * Woher die wirksame Angabe kommt, für die Anzeige im Editor.
     *
     * @return array{rule: int|null, source: 'content'|'category'|'type'|'none'|'exempt'|'unavailable', category: string} `rule`: 0 = öffentlich
     */
    public function origin(string $type, ?int $ruleId, ?int $categoryId, int $id = 0, string $slug = ''): array
    {
        $result = static fn (?int $rule, string $source, string $category = ''): array => ['rule' => $rule, 'source' => $source, 'category' => $category];
        if ($type === ContentWorkflow::TYPE_PAGE && $this->isExemptPage($id, $slug)) {
            return $result(null, 'exempt');
        }
        if ($ruleId !== null) {
            return $result($ruleId, 'content');
        }
        if (RightsSubject::hasCategories($type) && (int) $categoryId > 0) {
            $rule = $this->categoryRule((int) $categoryId);
            if ($rule === false) {
                return $result(null, 'unavailable');
            }
            if ($rule !== null) {
                $tree = $this->tree() ?: [];
                $seen = [];
                for ($node = (int) $categoryId; isset($tree[$node]) && $tree[$node]['rule'] === null && !isset($seen[$node]); $node = $tree[$node]['parent']) {
                    $seen[$node] = true;
                }

                return $result($rule, 'category', $tree[$node]['name'] ?? '');
            }
        }
        $default = $this->typeDefault($type);

        return $result($default, $default === null ? 'none' : 'type');
    }

    /** Rechtstexte, Seiten der Anmeldung und die Kontaktseite tragen keine Regel und erben keine (D46-48). */
    public function isExemptPage(int $id, string $slug): bool
    {
        return in_array(strtolower(trim($slug)), self::EXEMPT_SLUGS, true) || ($id > 0 && in_array($id, $this->exemptPageIds(), true));
    }

    /** @return list<int> */
    public function exemptPageIds(): array
    {
        $names = array_keys(PageTrashProvider::PAGE_ASSIGNMENT_OPTIONS);
        // Vor 4.1 speicherten die Anmeldeseiten ihre Auswahl mit eigenem Präfix.
        $values = OptionStore::getInstance()->getMany([...$names, ...array_map(static fn (string $name): string => 'cms_loginpage_' . $name, $names)]);

        return array_values(array_unique(array_filter(array_map(intval(...), $values), static fn (int $id): bool => $id > 0)));
    }

    /**
     * Bedingung „die wirksame Angabe ist eine dieser Regeln“, als SQL ohne JOIN und ohne Platzhalter.
     *
     * @param string $alias Alias von `posts`, `pages` oder `content_entries`
     * @param string $type `post`, `page`, Schlüssel eines Inhaltstyps oder `content_entry`
     * @param list<int> $ruleIds
     * @param bool $public auch Inhalte ohne wirksame Regel
     */
    public function effectiveSql(string $alias, string $type, array $ruleIds, bool $public): string
    {
        if ($alias !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias) !== 1) {
            throw new \InvalidArgumentException('Ungültiger Tabellenalias.');
        }
        $column = $alias === '' ? '' : $alias . '.';
        $ruleIds = array_values(array_unique(array_map(intval(...), $ruleIds)));
        $allowed = static fn (?int $rule): bool => (int) $rule > 0 ? in_array($rule, $ruleIds, true) : $public;
        $inherited = $this->inheritedSql($column, $type, $allowed);

        if ($this->hasColumn($type)) {
            $direct = [...($public ? [0] : []), ...$ruleIds];
            $parts = $direct === [] ? [] : ["{$column}access_rule_id IN (" . implode(', ', $direct) . ')'];
            if ($inherited !== '1 = 0') {
                $parts[] = $inherited === '1 = 1' ? "{$column}access_rule_id IS NULL" : "({$column}access_rule_id IS NULL AND {$inherited})";
            }
        } else {
            $parts = $inherited === '1 = 0' ? [] : [$inherited];
        }
        $sql = match (count($parts)) {
            0 => '1 = 0',
            1 => $parts[0],
            default => '(' . implode(' OR ', $parts) . ')',
        };
        if ($type === RightsSubject::TYPE_ENTRY && $sql !== '1 = 0') {
            // Ein Eintrag ohne bekannten Typ ist gesperrt, auch mit eigener Angabe.
            $ids = array_map(static fn (ContentTypeDefinition $definition): int => $definition->id, array_values(ContentTypeRepository::getInstance()->all()));
            $sql = $ids === [] ? '1 = 0' : "({$column}content_type_id IN (" . implode(', ', $ids) . ") AND {$sql})";
        }
        if ($type === ContentWorkflow::TYPE_PAGE) {
            $slugs = "{$column}slug IN ('" . implode("', '", self::EXEMPT_SLUGS) . "')";
            $ids = $this->exemptPageIds();
            $exempt = $ids === [] ? $slugs : "({$slugs} OR {$column}id IN (" . implode(', ', $ids) . '))';
            $sql = $public ? "({$sql} OR {$exempt})" : "({$sql} AND NOT {$exempt})";
        }

        return $sql;
    }

    /** Gibt es die Spalte schon? Auf großen Tabellen kann das Datenbank-Update sie verschieben; dann gilt nur die Vererbung. */
    public function hasColumn(string $type): bool
    {
        return $this->db->columnExists($this->db->getPrefix() . self::table($type), 'access_rule_id');
    }

    /** Gibt es die Spalten für die Zeitangabe schon (4.6.2)? Bis zum Datenbank-Update gelten nur die Regeln. Kategorien tragen keine. */
    public function hasSchedule(string $type): bool
    {
        $table = $this->db->getPrefix() . self::table($type);

        return $type !== self::TYPE_CATEGORY && $this->hasColumn($type) && $this->db->columnExists($table, AccessSchedule::AFTER) && $this->db->columnExists($table, AccessSchedule::FOR);
    }

    /** Tabelle zu einem Typ; alles außer Beitrag, Seite und Kategorie steht in `content_entries`. */
    public static function table(string $type): string
    {
        return [ContentWorkflow::TYPE_POST => 'posts', ContentWorkflow::TYPE_PAGE => 'pages', self::TYPE_CATEGORY => 'post_categories'][$type] ?? 'content_entries';
    }

    /**
     * Wo eine Regel gilt. Gezählt werden Inhalte, an denen sie wirkt, auch geerbt, ohne Papierkorb; dazu Inhalte mit einem Block, der
     * sie nennt, samt Arbeitsfassungen, und frühere Versionen mit so einem Block. Für die Verwaltung: liest alle Texte mit Blockregeln.
     *
     * @return Usage
     */
    public function usage(int $ruleId): array
    {
        return $this->usages([$ruleId])[$ruleId];
    }

    /**
     * Wie usage() für mehrere Regeln. Die Texte werden dafür nur einmal gelesen.
     *
     * @param list<int> $ruleIds
     * @return array<int, Usage>
     */
    public function usages(array $ruleIds): array
    {
        if ($ruleIds === []) {
            return [];
        }
        $blocks = $this->blocksWith($ruleIds);
        $revisions = $this->revisionsWith($ruleIds);
        $usages = [];
        foreach ($ruleIds as $ruleId) {
            $usages[$ruleId] = $this->usageOf($ruleId, count($blocks[$ruleId]), count($revisions[$ruleId]));
        }

        return $usages;
    }

    /** @return Usage */
    private function usageOf(int $ruleId, int $blocks, int $revisions): array
    {
        $usage = ['posts' => 0, 'pages' => 0, 'entries' => 0, 'categories' => [], 'types' => [], 'blocks' => $blocks, 'revisions' => $revisions];
        foreach (['posts' => ContentWorkflow::TYPE_POST, 'pages' => ContentWorkflow::TYPE_PAGE, 'entries' => RightsSubject::TYPE_ENTRY] as $name => $type) {
            $usage[$name] = $this->countEffective($type, [$ruleId]);
        }
        foreach ($this->tree() ?: [] as $node) {
            if ($node['rule'] === $ruleId) {
                $usage['categories'][] = $node['name'];
            }
        }
        foreach ($this->typesWith($ruleId) as $type) {
            $usage['types'][] = ContentTypeRepository::getInstance()->byKey($type)->label ?? ContentWorkflow::typeLabel($type);
        }

        return $usage;
    }

    /**
     * Zahl der Inhalte, an denen eine der Regeln wirkt, auch geerbt; ohne Papierkorb.
     *
     * @param list<int> $ruleIds
     */
    public function countEffective(string $type, array $ruleIds): int
    {
        if ($ruleIds === [] || !$this->db->tableExists($this->db->getPrefix() . self::table($type))) {
            return 0;
        }

        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->db->getPrefix()}" . self::table($type) . " c WHERE c.status <> 'trash' AND " . $this->effectiveSql('c', $type, $ruleIds, false));
    }

    /**
     * Regeln mit einer Bedingung für diese Rolle, Gruppe oder dieses Paket. `*` bei Paketen zählt nicht.
     *
     * @return array<int, AccessRule>
     */
    public function rulesWith(string $kind, string $value): array
    {
        return array_filter($this->all(), static fn (AccessRule $rule): bool => array_any(
            $rule->conditions,
            static fn (array $condition): bool => $condition['kind'] === $kind && strcasecmp($condition['value'], $value) === 0
        ));
    }

    /** Ohne Regeln auf der Website keine Abfrage. */
    public function groupRefusal(int $groupId): ?string
    {
        return $this->refusal(AccessRule::GROUP, $groupId);
    }

    /** Wie groupRefusal() für ein Paket, dazu Downloads und Verbindungen zu GitHub, die es verlangen. */
    public function planRefusal(int $planId): ?string
    {
        $downloads = $this->downloadsWithPlan($planId);
        if ($downloads !== []) {
            return AccessText::get('refusal.plan_downloads', ['count' => count($downloads), 'names' => AccessText::names($downloads)]);
        }

        return $this->refusal(AccessRule::PLAN, $planId);
    }

    // ── Schreiben ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Regel anlegen (`$id` null) oder ändern.
     *
     * @param array{name?: string, conditions?: array<mixed>, notice_de?: string, notice_en?: string, button_url?: string, index_teaser?: bool} $input
     *     `conditions`: Liste aus `['kind' => 'plan', 'value' => '3']`
     * @param int $version beim Ändern die Version, die das Formular geladen hat
     * @return array{success: bool, id?: int, version?: int, error?: string, conflict?: bool}
     */
    public function save(array $input, int $userId, ?int $id = null, int $version = 0): array
    {
        $clean = $this->clean($input);
        if (is_string($clean)) {
            return ['success' => false, 'error' => $clean];
        }
        $before = null;
        $result = $this->write(function () use ($clean, $id, $version, &$before): array {
            if ($id !== null) {
                $before = $this->locked($id);
                if ($before === null || $before->version !== $version) {
                    return $this->conflict($before);
                }
            }

            return ['success' => true] + $this->store($clean, $id, $version);
        });
        if ($result['success']) {
            $this->audit($id === null ? 'created' : 'changed', (int) $result['id'], $clean['name'], $userId, ['before' => $before === null ? null : self::describe($before), 'after' => $clean]);
        }

        return $result;
    }

    /**
     * Kopie mit eigenem Namen und ohne Verwendung.
     *
     * @return array{success: bool, id?: int, version?: int, error?: string}
     */
    public function copy(int $id, int $userId): array
    {
        $rule = $this->find($id);
        if ($rule === null) {
            return ['success' => false, 'error' => AccessText::get('error.gone')];
        }
        $taken = array_map(static fn (AccessRule $other): string => mb_strtolower($other->name), $this->all());
        $number = 1;
        do {
            $suffix = ' ' . AccessText::get($number === 1 ? 'copy' : 'copy_number', ['number' => $number]);
            $name = mb_substr($rule->name, 0, self::NAME_MAX - mb_strlen($suffix)) . $suffix;
            $number++;
        } while (in_array(mb_strtolower($name), $taken, true));

        return $this->save(['name' => $name] + self::describe($rule), $userId);
    }

    /**
     * Regel löschen. Ist sie in Gebrauch, braucht es eine Ersatzregel; sonst bleibt alles, wie es ist, und `usage` nennt die Stellen.
     * Nennt ein Block im Text die Regel, hilft keine Ersatzregel: Der Kern ändert dafür keine Texte.
     *
     * @return array{success: bool, error?: string, conflict?: bool, usage?: Usage, replaced?: int}
     */
    public function delete(int $id, int $version, int $userId, ?int $replacementId = null): array
    {
        $before = null;
        $usage = $this->usage($id);
        $result = $this->write(function () use ($id, $version, $replacementId, $usage, &$before): array {
            $before = $this->locked($id);
            if ($before === null || $before->version !== $version) {
                return $this->conflict($before);
            }
            if ($usage['blocks'] > 0) {
                return ['success' => false, 'error' => AccessText::get('error.used_in_blocks', ['count' => $usage['blocks']]), 'usage' => $usage];
            }
            if ($replacementId !== null && ($replacementId === $id || $this->locked($replacementId)?->valid !== true)) {
                return ['success' => false, 'error' => AccessText::get('error.replacement')];
            }
            $replaced = $this->replace($id, $replacementId);
            if ($replaced === null) {
                return ['success' => false, 'error' => AccessText::get('error.used', ['usage' => AccessText::usage($usage) ?: AccessText::get('usage.trash')]), 'usage' => $usage];
            }
            $p = $this->db->getPrefix();
            $this->db->execute("DELETE FROM {$p}access_rule_conditions WHERE rule_id = ?", [$id]);
            $this->db->execute("DELETE FROM {$p}access_rules WHERE id = ?", [$id]);

            return ['success' => true, 'replaced' => $replaced];
        });
        if ($result['success'] && $before !== null) {
            $this->audit('deleted', $id, $before->name, $userId, ['before' => self::describe($before), 'after' => null, 'replacement' => $replacementId, 'replaced' => $result['replaced']]);
        }

        return $result;
    }

    /**
     * Regel an Inhalten oder Kategorien setzen: null = erbt, 0 = öffentlich, false = Regel behalten (4.6.2). `updated_at` bleibt. Ob das Konto lockern oder verschärfen
     * darf, prüft der Aufrufer je Inhalt ({@see \CMS\Services\Access\ContentAccess::isLoosening()}).
     *
     * @param string $type `post`, `page`, `content_entry`, Schlüssel eines Inhaltstyps oder `category`
     * @param list<int> $ids
     * @param (\Closure(array<string, mixed>): ?array{success: false, error: string})|null $refusal prüft jede zu ändernde Zeile, während sie
     *     gesperrt ist; eine Ablehnung beendet die Zuordnung ohne Änderung. Nicht für `content_entry` und `category`.
     * @param AccessSchedule|null $schedule Zeitangabe in derselben Änderung (4.6.2); null = bleibt, wie sie ist. Nicht für `category`
     * @return array{success: bool, changed?: int, error?: string} `changed`: Zeilen, deren Angabe sich geändert hat
     */
    public function assign(string $type, array $ids, int|null|false $ruleId, int $userId, ?\Closure $refusal = null, ?AccessSchedule $schedule = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map(intval(...), $ids), static fn (int $id): bool => $id > 0)));
        $definition = null;
        if ($type !== self::TYPE_CATEGORY && $type !== RightsSubject::TYPE_ENTRY && !RightsSubject::hasCategories($type)) {
            $definition = ContentTypeRepository::getInstance()->byKey($type);
            if ($definition === null) {
                return ['success' => false, 'error' => AccessText::get('error.type')];
            }
        }
        if (!$this->hasColumn($type)) {
            return ['success' => false, 'error' => AccessText::get('error.column')];
        }
        $schedules = $this->hasSchedule($type);
        if ($schedule !== null && !$schedules) {
            if ($schedule->isSet() || $ruleId === false) {
                return ['success' => false, 'error' => AccessText::get('schedule.column')];
            }
            $schedule = null;
        }
        $changed = [];
        $result = $this->write(function () use ($type, $ids, $ruleId, $definition, $refusal, $schedule, $schedules, &$changed): array {
            $targets = [];
            if ((int) $ruleId > 0 && $this->locked((int) $ruleId) === null) {
                return ['success' => false, 'error' => AccessText::get('error.gone')];
            }
            $table = $this->db->getPrefix() . self::table($type);
            $exempt = $type === ContentWorkflow::TYPE_PAGE && $ruleId !== null ? $this->exemptPageIds() : [];
            // Mit Prüfung liest sie dieselbe, jetzt gesperrte Zeile (S461-14): Was jemand seit dem Öffnen geändert hat, zählt mit.
            $columns = 'id, access_rule_id' . ($type === self::TYPE_CATEGORY || $type === RightsSubject::TYPE_ENTRY ? '' : ', slug, author_id, status' . (RightsSubject::hasCategories($type) ? ', category_id' : ', content_type_id'))
                . ($schedules ? ', ' . AccessSchedule::AFTER . ', ' . AccessSchedule::FOR : '');
            foreach (array_chunk($ids, 500) as $chunk) {
                $rows = $this->db->get_results(
                    "SELECT {$columns} FROM {$table} WHERE id IN (" . implode(', ', $chunk) . ')'
                    . ($definition !== null ? ' AND content_type_id = ' . $definition->id : '') . ' ORDER BY id FOR UPDATE'
                ) ?: [];
                foreach ($rows as $row) {
                    if ($ruleId !== null && $type === ContentWorkflow::TYPE_PAGE && (in_array((int) $row->id, $exempt, true) || in_array(strtolower((string) $row->slug), self::EXEMPT_SLUGS, true))) {
                        return ['success' => false, 'error' => AccessText::get('error.exempt')];
                    }
                    $old = $row->access_rule_id === null ? null : (int) $row->access_rule_id;
                    $oldSchedule = AccessSchedule::ofRow((array) $row);
                    if (($ruleId === false || $old === $ruleId) && ($schedule === null || $schedule->equals($oldSchedule))) {
                        continue;
                    }
                    $refused = $refusal !== null ? $refusal((array) $row) : null;
                    if ($refused !== null) {
                        return $refused;
                    }
                    $targets[(int) $row->id] = ['rule' => $old, 'schedule' => $oldSchedule];
                }
            }
            $values = ($ruleId === false ? [] : ['access_rule_id' => $ruleId]) + ($schedule?->columns() ?? []);
            if ($targets !== [] && $schedule?->isSet()) {
                RuleFlags::markSchedules($this->db);
            }
            foreach (array_chunk(array_keys($targets), 500) as $chunk) {
                $this->db->execute(
                    "UPDATE {$table} SET " . implode(' = ?, ', array_keys($values)) . ' = ?' . ($type === self::TYPE_CATEGORY ? '' : ', updated_at = updated_at') . ' WHERE id IN (' . implode(', ', $chunk) . ')',
                    array_values($values)
                );
            }
            $changed = $targets;

            return ['success' => true, 'changed' => count($changed)];
        });
        if ($result['success'] && $changed !== []) {
            $before = array_slice($changed, 0, 200, true);
            $details = ['type' => $type, 'count' => count($changed)];
            if ($ruleId !== false) {
                $details += ['before' => array_map(static fn (array $old): ?int => $old['rule'], $before), 'after' => $ruleId];
            }
            if ($schedule !== null) {
                $details += ['schedule_before' => array_map(static fn (array $old): array => $old['schedule']->columns(), $before), 'schedule_after' => $schedule->columns()];
            }
            $this->audit(
                $ruleId === false ? 'scheduled' : 'assigned',
                count($changed) === 1 ? (int) array_key_first($changed) : null,
                $ruleId === false ? ((string) $schedule?->label('de') ?: 'keine') : $this->find((int) $ruleId)->name ?? '',
                $userId,
                $details,
                $type
            );
        }

        return $result;
    }

    /**
     * Vorgabe eines Typs setzen: null = keine.
     *
     * @return array{success: bool, error?: string}
     */
    public function setTypeDefault(string $type, ?int $ruleId, int $userId): array
    {
        $definition = isset(self::DEFAULT_OPTIONS[$type]) ? null : ContentTypeRepository::getInstance()->byKey($type);
        if ($definition === null && !isset(self::DEFAULT_OPTIONS[$type])) {
            return ['success' => false, 'error' => AccessText::get('error.type')];
        }
        $before = $this->typeDefault($type);
        $result = $this->write(function () use ($type, $ruleId, $definition): array {
            if ((int) $ruleId > 0 && $this->locked((int) $ruleId) === null) {
                return ['success' => false, 'error' => AccessText::get('error.gone')];
            }
            $definition === null ? $this->storeOption($type, $ruleId) : $this->storeTypeRule($definition->id, $ruleId);

            return ['success' => true];
        });
        if ($result['success'] && $before !== $ruleId) {
            $this->audit('default', null, $this->find((int) $ruleId)->name ?? '', $userId, ['type' => $type, 'before' => $before, 'after' => $ruleId], $type);
        }

        return $result;
    }

    // ── Folgen an anderer Stelle ────────────────────────────────────────────────────────────────────────────────

    /** Rolle umbenannt: Bedingungen ziehen mit. Reste einer früheren Rolle mit dem neuen Namen entfallen. */
    public function renameRole(string $from, string $to): int
    {
        return $this->changeConditions(AccessRule::ROLE, $from, function (string $p, array $ids) use ($from, $to): void {
            $list = implode(', ', $ids);
            if (strcasecmp($from, $to) !== 0) {
                $this->db->execute("DELETE FROM {$p}access_rule_conditions WHERE kind = ? AND value = ?", [AccessRule::ROLE, $to]);
            }
            $this->db->execute("UPDATE {$p}access_rule_conditions SET value = ? WHERE kind = ? AND value = ? AND rule_id IN ({$list})", [$to, AccessRule::ROLE, $from]);
        });
    }

    /** Rolle gelöscht: Ihre Bedingungen entfallen. Eine Regel ohne weitere Bedingung sperrt. */
    public function deleteRole(string $role): int
    {
        return $this->changeConditions(AccessRule::ROLE, $role, function (string $p) use ($role): void {
            $this->db->execute("DELETE FROM {$p}access_rule_conditions WHERE kind = ? AND value = ?", [AccessRule::ROLE, $role]);
        });
    }

    // ── Intern: lesen ───────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<int, AccessRule>|false */
    private function load(): array|false
    {
        if ($this->rules !== null) {
            return $this->rules;
        }
        $p = $this->db->getPrefix();
        try {
            $rows = $this->db->get_results(
                "SELECT r.id, r.name, r.notice_de, r.notice_en, r.button_url, r.settings_json, r.version, r.updated_at, c.kind, c.value
                 FROM {$p}access_rules r LEFT JOIN {$p}access_rule_conditions c ON c.rule_id = r.id ORDER BY r.name, r.id, c.id"
            ) ?: [];
        } catch (\Throwable $e) {
            // 1146: Die Tabelle fehlt, das Datenbank-Update steht aus. Ein Verweis auf eine Regel sperrt trotzdem.
            if (!self::isMissing($e, 1146)) {
                $this->unreadable($e);

                return $this->rules = false;
            }

            return $this->rules = [];
        }

        return $this->rules = self::fromRows($rows);
    }

    /**
     * @param list<object> $rows je Bedingung eine Zeile
     * @return array<int, AccessRule>
     */
    private static function fromRows(array $rows): array
    {
        $heads = $conditions = [];
        foreach ($rows as $row) {
            $heads[(int) $row->id] = $row;
            if ($row->kind !== null) {
                $conditions[(int) $row->id][] = ['kind' => (string) $row->kind, 'value' => (string) $row->value];
            }
        }
        $rules = [];
        foreach ($heads as $id => $row) {
            $rules[$id] = AccessRule::fromRow($row, $conditions[$id] ?? []);
        }

        return $rules;
    }

    /** @return array<int, array{parent: int, rule: int|null, name: string}>|false */
    private function tree(): array|false
    {
        if ($this->tree !== null) {
            return $this->tree;
        }
        try {
            $tree = [];
            foreach ($this->db->get_results("SELECT id, parent_id, access_rule_id, name FROM {$this->db->getPrefix()}post_categories ORDER BY name, id") ?: [] as $row) {
                $tree[(int) $row->id] = ['parent' => (int) $row->parent_id, 'rule' => $row->access_rule_id === null ? null : (int) $row->access_rule_id, 'name' => (string) $row->name];
            }

            return $this->tree = $tree;
        } catch (\Throwable $e) {
            // Tabelle oder Spalte fehlt noch: Keine Kategorie trägt eine Regel.
            if (self::isMissing($e, 1146, 1054)) {
                return $this->tree = [];
            }
            $this->unreadable($e);

            return $this->tree = false;
        }
    }

    private function unreadable(\Throwable $e): void
    {
        Logger::instance()->withChannel('access')->error('Zugriffsregeln nicht lesbar, Inhalte mit Regel bleiben gesperrt.', ['exception' => $e->getMessage()]);
    }

    /** @param \Closure(int|null): bool $allowed */
    private function inheritedSql(string $column, string $type, \Closure $allowed): string
    {
        if ($type === RightsSubject::TYPE_ENTRY) {
            $ids = [];
            $types = ContentTypeRepository::getInstance()->all();
            foreach ($types as $definition) {
                if ($allowed($definition->accessRuleId)) {
                    $ids[] = $definition->id;
                }
            }

            return $ids === [] ? '1 = 0' : "{$column}content_type_id IN (" . implode(', ', $ids) . ')';
        }
        $open = $allowed($this->typeDefault($type));
        if (!RightsSubject::hasCategories($type)) {
            return $open && ContentTypeRepository::getInstance()->byKey($type) !== null ? '1 = 1' : '1 = 0';
        }
        $tree = $this->tree();
        if ($tree === false) {
            return $open ? "({$column}category_id IS NULL OR {$column}category_id = 0)" : '1 = 0';
        }
        $differs = [];
        foreach (array_keys($tree) as $id) {
            $rule = $this->categoryRule($id);
            if ($rule !== null && $rule !== false && $allowed($rule) !== $open) {
                $differs[] = $id;
            }
        }
        if ($differs === []) {
            return $open ? '1 = 1' : '1 = 0';
        }
        $list = implode(', ', $differs);

        return $open ? "({$column}category_id IS NULL OR {$column}category_id NOT IN ({$list}))" : "{$column}category_id IN ({$list})";
    }

    /** @return list<string> */
    private function typesWith(int $ruleId): array
    {
        return array_values(array_filter(
            [...array_keys(self::DEFAULT_OPTIONS), ...array_keys(ContentTypeRepository::getInstance()->all())],
            fn (string $type): bool => $this->typeDefault($type) === $ruleId
        ));
    }

    /**
     * Texte, in denen ein Block die Regel nennt: `tabelle:nummer`. Arbeitsfassungen zählen wie Inhalte, denn sie werden noch veröffentlicht.
     *
     * @param list<int> $ruleIds
     * @return array<int, list<string>> je Regel
     */
    private function blocksWith(array $ruleIds): array
    {
        $both = explode(', ', EnglishTextReader::columns(ContentWorkflow::TYPE_POST, '', ['content']));

        return $this->mentions($ruleIds, ['posts' => $both, 'pages' => $both, 'content_entries' => $both, 'content_translations' => ['content_json'], 'reusable_blocks' => $both, 'content_drafts' => ['fields_json']]);
    }

    /**
     * Frühere Versionen mit einem Block für diese Regel. Sie lassen sich nicht ändern und halten das Löschen nicht auf: Nach dem
     * Wiederherstellen bliebe der Block verborgen.
     *
     * @param list<int> $ruleIds
     * @return array<int, list<string>> je Regel
     */
    private function revisionsWith(array $ruleIds): array
    {
        $both = explode(', ', EnglishTextReader::columns(ContentWorkflow::TYPE_POST, '', ['content']));

        return $this->mentions($ruleIds, ['post_revisions' => $both, 'page_revisions' => $both, 'content_entry_revisions' => $both, 'content_translation_revisions' => ['snapshot_json'], 'reusable_block_revisions' => $both]);
    }

    /**
     * @param list<int> $ruleIds
     * @param array<string, list<string>> $tables Tabelle => Spalten mit Texten
     * @return array<int, list<string>> Regel => `tabelle:nummer`
     */
    private function mentions(array $ruleIds, array $tables): array
    {
        $p = $this->db->getPrefix();
        $found = array_fill_keys($ruleIds, []);
        foreach ($tables as $table => $columns) {
            if (!$this->db->tableExists($p . $table)) {
                continue;
            }
            $where = implode(' OR ', array_map(static fn (string $column): string => "{$column} LIKE '%cmsAccess%'", $columns));
            $last = 0;
            do {
                $rows = $this->db->get_results('SELECT id, ' . implode(', ', $columns) . " FROM {$p}{$table} WHERE id > {$last} AND ({$where}) ORDER BY id LIMIT 50") ?: [];
                foreach ($rows as $row) {
                    $last = (int) $row->id;
                    $named = array_merge(...array_map(static fn (mixed $text): array => self::named((string) $text), array_values((array) $row)));
                    foreach (array_intersect($ruleIds, $named) as $ruleId) {
                        $found[$ruleId][] = $table . ':' . $last;
                    }
                }
            } while (count($rows) === 50);
        }

        return $found;
    }

    /**
     * Regeln, die Blöcke in diesem Text nennen. Arbeitsfassungen und Versionen von Übersetzungen führen den Text als Feld in JSON.
     *
     * @return list<int>
     */
    private static function named(string $json): array
    {
        if (!str_contains($json, 'cmsAccess')) {
            return [];
        }
        $rules = ContentAccess::blockRules($json);
        $fields = json_decode($json, true);
        foreach (is_array($fields) && !isset($fields['blocks']) ? $fields : [] as $value) {
            array_push($rules, ...match (true) {
                is_string($value) => self::named($value),
                is_array($value) => self::named((string) json_encode($value)),
                default => [],
            });
        }

        return $rules;
    }

    private function refusal(string $kind, int $id): ?string
    {
        $rules = RuleFlags::hasAccessRules() ? $this->rulesWith($kind, (string) $id) : [];
        if ($rules === []) {
            return null;
        }
        $ids = array_keys($rules);
        $contents = array_sum(array_map(fn (string $type): int => $this->countEffective($type, $ids), [ContentWorkflow::TYPE_POST, ContentWorkflow::TYPE_PAGE, RightsSubject::TYPE_ENTRY]));

        return AccessText::get('refusal.' . $kind, ['names' => AccessText::names(array_values(array_map(static fn (AccessRule $rule): string => $rule->name, $rules))), 'count' => $contents]);
    }

    /** @return list<string> Titel der Downloads und Namen der Verbindungen, die das Paket verlangen */
    private function downloadsWithPlan(int $planId): array
    {
        $p = $this->db->getPrefix();
        $names = [];
        $lists = static fn (mixed $list): bool => is_array($list) && in_array($planId, array_map(intval(...), array_filter($list, is_scalar(...))), true);
        if ($this->db->tableExists($p . 'downloads_items')) {
            foreach ($this->db->get_results("SELECT title, access_plans FROM {$p}downloads_items WHERE access_level = 'member' AND access_plans LIKE ? ORDER BY title, id", ['%' . $planId . '%']) ?: [] as $row) {
                if ($lists(json_decode((string) $row->access_plans, true))) {
                    $names[] = (string) $row->title;
                }
            }
        }
        if ($this->db->tableExists($p . 'downloads_sources')) {
            foreach ($this->db->get_results("SELECT owner, repo, settings_json FROM {$p}downloads_sources WHERE settings_json LIKE '%access_plans%' ORDER BY owner, repo, id") ?: [] as $row) {
                $settings = json_decode((string) $row->settings_json, true);
                if (is_array($settings) && ($settings['access_level'] ?? '') === 'member' && $lists($settings['access_plans'] ?? null)) {
                    $names[] = $row->owner . '/' . $row->repo;
                }
            }
        }

        return $names;
    }

    // ── Intern: schreiben ───────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param \Closure(): array{success: bool, ...} $work
     * @return array{success: bool, ...}
     */
    private function write(\Closure $work): array
    {
        try {
            $result = Transaction::run($this->db, function () use ($work): array {
                // Die Zeile des Merkers reiht alle Änderungen an Regeln hintereinander.
                RuleFlags::lock($this->db, RuleFlags::ACCESS_RULES);
                self::flush();
                $result = $work();
                if ($result['success']) {
                    RuleFlags::refresh($this->db, RuleFlags::ACCESS_RULES);
                }

                return $result;
            });
        } catch (\Throwable $e) {
            if ($e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
                return ['success' => false, 'error' => AccessText::get('error.name_taken')];
            }
            if (self::isMissing($e, 1146, 1054)) {
                return ['success' => false, 'error' => AccessText::get('error.update_first')];
            }
            throw $e;
        } finally {
            self::flushAll();
        }
        if ($result['success']) {
            self::announce();
        }

        return $result;
    }

    /**
     * Bedingungen für eine Rolle ändern, samt Merker und neuer Version der Regeln. Ohne passende Bedingung geschieht nichts.
     *
     * @param \Closure(string, list<int>): void $work
     */
    private function changeConditions(string $kind, string $value, \Closure $work): int
    {
        $p = $this->db->getPrefix();
        if (!$this->db->tableExists($p . 'access_rule_conditions')) {
            return 0;
        }
        try {
            if ($this->db->get_var("SELECT id FROM {$p}access_rule_conditions WHERE kind = ? AND value = ? LIMIT 1", [$kind, $value]) === null) {
                return 0;
            }
            $count = Transaction::run($this->db, function () use ($kind, $value, $work, $p): int {
                RuleFlags::lock($this->db, RuleFlags::ACCESS_RULES);
                $ids = array_map(intval(...), $this->db->get_col("SELECT rule_id FROM {$p}access_rule_conditions WHERE kind = ? AND value = ? ORDER BY rule_id FOR UPDATE", [$kind, $value]) ?: []);
                if ($ids === []) {
                    return 0;
                }
                $work($p, $ids);
                $this->db->execute("UPDATE {$p}access_rules SET version = version + 1, updated_at = ? WHERE id IN (" . implode(', ', $ids) . ')', [date('Y-m-d H:i:s')]);
                RuleFlags::refresh($this->db, RuleFlags::ACCESS_RULES);

                return count($ids);
            });
        } catch (\Throwable $e) {
            if (self::isMissing($e, 1146)) {
                return 0;
            }
            throw $e;
        } finally {
            self::flushAll();
        }
        self::announce();

        return $count;
    }

    private function locked(int $id): ?AccessRule
    {
        $p = $this->db->getPrefix();
        $row = $this->db->get_row("SELECT id, name, notice_de, notice_en, button_url, settings_json, version, updated_at FROM {$p}access_rules WHERE id = ? FOR UPDATE", [$id]);

        return $row ? AccessRule::fromRow($row, array_map(
            static fn (object $condition): array => ['kind' => (string) $condition->kind, 'value' => (string) $condition->value],
            $this->db->get_results("SELECT kind, value FROM {$p}access_rule_conditions WHERE rule_id = ? ORDER BY id", [$id]) ?: []
        )) : null;
    }

    /** @return array{success: false, conflict: true, error: string} */
    private function conflict(?AccessRule $found): array
    {
        return ['success' => false, 'conflict' => true, 'error' => AccessText::get($found === null ? 'error.gone' : 'error.conflict')];
    }

    /**
     * @param array<string, mixed> $clean Ergebnis von clean()
     * @return array{id: int, version: int}
     */
    private function store(array $clean, ?int $id, int $version): array
    {
        $p = $this->db->getPrefix();
        $now = date('Y-m-d H:i:s');
        $values = [
            'name' => $clean['name'],
            'notice_de' => $clean['notice_de'] !== '' ? $clean['notice_de'] : null,
            'notice_en' => $clean['notice_en'] !== '' ? $clean['notice_en'] : null,
            'button_url' => $clean['button_url'],
            'settings_json' => (string) json_encode(['index_teaser' => $clean['index_teaser']]),
            'updated_at' => $now,
        ];
        if ($id === null) {
            $values['created_at'] = $now;
            $this->db->execute("INSERT INTO {$p}access_rules (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')', array_values($values));
            $id = (int) $this->db->getPdo()->lastInsertId();
            $version = 0;
        } else {
            $this->db->execute(
                "UPDATE {$p}access_rules SET " . implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($values))) . ', version = version + 1 WHERE id = ?',
                [...array_values($values), $id]
            );
            $this->db->execute("DELETE FROM {$p}access_rule_conditions WHERE rule_id = ?", [$id]);
        }
        $params = [];
        foreach ($clean['conditions'] as $condition) {
            array_push($params, $id, $condition['kind'], $condition['value']);
        }
        $this->db->execute("INSERT INTO {$p}access_rule_conditions (rule_id, kind, value) VALUES " . implode(', ', array_fill(0, count($clean['conditions']), '(?, ?, ?)')), $params);

        return ['id' => $id, 'version' => $version + 1];
    }

    /**
     * Alle Verweise auf die Ersatzregel umstellen.
     *
     * @return int|null geänderte Stellen; null = es gibt welche, aber keine Ersatzregel
     */
    private function replace(int $id, ?int $replacementId): ?int
    {
        $p = $this->db->getPrefix();
        $count = 0;
        foreach ([ContentWorkflow::TYPE_POST, ContentWorkflow::TYPE_PAGE, RightsSubject::TYPE_ENTRY, self::TYPE_CATEGORY] as $type) {
            $table = $p . self::table($type);
            if (!$this->hasColumn($type)) {
                continue;
            }
            if ($replacementId === null) {
                if ($this->db->get_var("SELECT id FROM {$table} WHERE access_rule_id = ? LIMIT 1 FOR UPDATE", [$id]) !== null) {
                    return null;
                }
                continue;
            }
            $count += $this->db->execute("UPDATE {$table} SET access_rule_id = ?" . ($type === self::TYPE_CATEGORY ? '' : ', updated_at = updated_at') . ' WHERE access_rule_id = ?', [$replacementId, $id])->rowCount();
        }
        ContentTypeRepository::getInstance()->forget();
        foreach ($this->typesWith($id) as $type) {
            if ($replacementId === null) {
                return null;
            }
            $definition = ContentTypeRepository::getInstance()->byKey($type);
            isset(self::DEFAULT_OPTIONS[$type]) || $definition === null ? $this->storeOption($type, $replacementId) : $this->storeTypeRule($definition->id, $replacementId);
            $count++;
        }

        return $count;
    }

    private function storeOption(string $type, ?int $ruleId): void
    {
        $this->db->execute(
            "INSERT INTO {$this->db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 1",
            [self::DEFAULT_OPTIONS[$type], $ruleId === null ? '' : (string) $ruleId]
        );
    }

    private function storeTypeRule(int $typeId, ?int $ruleId): void
    {
        $p = $this->db->getPrefix();
        $settings = json_decode((string) $this->db->get_var("SELECT settings_json FROM {$p}content_types WHERE id = ? FOR UPDATE", [$typeId]), true);
        $settings = (is_array($settings) ? $settings : ['v' => ContentTypeDefinition::SETTINGS_VERSION]);
        unset($settings['access_rule_id']);
        if ($ruleId !== null) {
            $settings['access_rule_id'] = $ruleId;
        }
        $this->db->execute("UPDATE {$p}content_types SET settings_json = ? WHERE id = ?", [json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $typeId]);
        ContentTypeRepository::getInstance()->forget();
    }

    /**
     * Eingabe prüfen.
     *
     * @param array<string, mixed> $input
     * @return array{name: string, conditions: list<array{kind: string, value: string}>, notice_de: string, notice_en: string, button_url: string, index_teaser: bool}|string
     *     bereinigte Werte oder die Fehlermeldung
     */
    private function clean(array $input): array|string
    {
        $text = static fn (mixed $value): string => trim((string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/u', ' ', str_replace(["\r\n", "\r"], "\n", is_scalar($value) ? (string) $value : '')));
        $name = (string) preg_replace('/\s+/u', ' ', $text($input['name'] ?? ''));
        $notices = ['notice_de' => $text($input['notice_de'] ?? ''), 'notice_en' => $text($input['notice_en'] ?? '')];
        $address = $text($input['button_url'] ?? '');
        $url = $address === '' ? '' : LinkReplacer::cleanUrl($address);
        $conditions = [];
        foreach (is_array($input['conditions'] ?? null) ? $input['conditions'] : [] as $condition) {
            $kind = is_array($condition) && is_string($condition['kind'] ?? null) ? $condition['kind'] : '';
            $value = $kind === AccessRule::LOGGED_IN ? '' : (is_array($condition) && is_scalar($condition['value'] ?? null) ? trim((string) $condition['value']) : '');
            $conditions[$kind . ':' . strtolower($value)] = ['kind' => $kind, 'value' => $value];
        }
        $conditions = array_values($conditions);
        $error = match (true) {
            $name === '' || mb_strlen($name) > self::NAME_MAX => 'error.name',
            $conditions === [] => 'error.no_condition',
            count($conditions) > self::MAX_CONDITIONS => 'error.too_many_conditions',
            mb_strlen($notices['notice_de']) > self::NOTICE_MAX || mb_strlen($notices['notice_en']) > self::NOTICE_MAX => 'error.notice',
            $address !== '' && ($url === '' || strlen($url) > 500) => 'error.button_url',
            default => $this->conditionError($conditions),
        };
        if ($error !== null) {
            return AccessText::get($error, ['max' => ['error.name' => self::NAME_MAX, 'error.notice' => self::NOTICE_MAX][$error] ?? self::MAX_CONDITIONS]);
        }

        return ['name' => $name, 'conditions' => $conditions] + $notices + ['button_url' => $url, 'index_teaser' => (bool) ($input['index_teaser'] ?? true)];
    }

    /** @param list<array{kind: string, value: string}> $conditions */
    private function conditionError(array $conditions): ?string
    {
        $p = $this->db->getPrefix();
        foreach ($conditions as ['kind' => $kind, 'value' => $value]) {
            if (!AccessRule::isCondition($kind, $value)) {
                return in_array($kind, AccessRule::KINDS, true) && $value === '' ? 'error.' . $kind : 'error.condition';
            }
            $exists = match (true) {
                $kind === AccessRule::ROLE => $value !== RightsActor::ROLE_ADMIN && isset(UserService::getInstance()->getAvailableRoles()[$value]),
                $kind === AccessRule::GROUP => $this->db->get_var("SELECT id FROM {$p}user_groups WHERE id = ?", [(int) $value]) !== null,
                $kind === AccessRule::PLAN && $value !== AccessRule::ANY_PLAN => $this->db->get_var("SELECT id FROM {$p}subscription_plans WHERE id = ?", [(int) $value]) !== null,
                default => true,
            };
            if (!$exists) {
                return 'error.' . $kind;
            }
        }

        return null;
    }

    /** @return array{name: string, conditions: list<array{kind: string, value: string}>, notice_de: string, notice_en: string, button_url: string, index_teaser: bool} */
    private static function describe(AccessRule $rule): array
    {
        return [
            'name' => $rule->name,
            'conditions' => $rule->conditions,
            'notice_de' => $rule->noticeDe,
            'notice_en' => $rule->noticeEn,
            'button_url' => $rule->buttonUrl,
            'index_teaser' => $rule->indexTeaser,
        ];
    }

    /** @param array<string, mixed> $details */
    private function audit(string $event, ?int $id, string $name, int $userId, array $details, string $entity = 'access_rule'): void
    {
        $text = [
            'created' => 'Zugriffsregel angelegt: %s',
            'changed' => 'Zugriffsregel geändert: %s',
            'deleted' => 'Zugriffsregel gelöscht: %s',
            'assigned' => 'Zugriffsregel zugeordnet: %s',
            'scheduled' => 'Zeitangabe am Inhalt geändert: %s',
            'default' => 'Vorgabe für Zugriffsregel geändert: %s',
        ][$event];
        $name = $name !== '' ? $name : (($details['after'] ?? null) === 0 ? 'öffentlich' : 'keine');
        AuditLogger::instance()->log(AuditLogger::CAT_SECURITY, 'content.access_rule.' . $event, sprintf($text, $name), $entity, $id, ['user_id' => $userId] + $details, 'warning');
    }

    /** Gespeicherte Seiten und Feeds zeigten sonst weiter den alten Stand (S461-35). */
    private static function announce(): void
    {
        CacheManager::bumpSiteContentVersion();
        FeedService::invalidatePublicFeedCache();
        // Gespeicherte Sitemaps und die Dateiliste der API richten sich nach den Regeln.
        SEOService::getInstance()->invalidateSavedSitemaps();
        ApiMediaReader::forgetPaths();
    }

    private static function flushAll(): void
    {
        self::flush();
        ContentAccess::flush();
        ContentTypeRepository::getInstance()->forget();
        // Nach einem Rollback steht im Zwischenspeicher der Einstellungen sonst der verworfene Merker.
        OptionStore::getInstance()->flush();
    }

    private static function isMissing(\Throwable $e, int ...$codes): bool
    {
        // Database::prepare() verpackt den Fehler des Servers.
        $e = $e instanceof \PDOException ? $e : $e->getPrevious();

        return $e instanceof \PDOException && in_array((int) ($e->errorInfo[1] ?? 0), $codes, true);
    }
}
