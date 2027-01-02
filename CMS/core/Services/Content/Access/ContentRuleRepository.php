<?php
/**
 * Bereichsregeln lesen und schreiben (4.6.1, `role_content_rules` und `role_content_rule_categories`).
 *
 * Lesen: höchstens drei Abfragen je Anfrage (Regeln, Kategorien der Regeln, Kategoriebaum), die zweite und dritte nur bei Bedarf.
 * Schreibzugriffe auf diese Tabellen und auf `post_categories` verwerfen den Stand (`Database::noteWrite()`).
 *
 * Schreiben: Regel und Merker ({@see RuleFlags}) in einer Transaktion. Jede Änderung zählt `version` hoch; wer mit einer alten Version
 * speichert, überschreibt nichts. Ob das Konto Regeln ändern darf, prüft der Aufrufer: nur Administratoren.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Logger;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\OptionStore;
use CMS\Services\UserService;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentRuleRepository
{
    private const COLUMNS = 'id, role, content_type, name, category_mode, include_children, include_uncategorized, own_only, actions, locales_json, fields_json, version, updated_at';

    public const MAX_RULES_PER_ROLE = 50;
    public const MAX_CATEGORIES = 200;
    public const NAME_MAX = 80;

    private static ?self $instance = null;

    /** @var array<int, ContentRule>|null|false null = noch nicht gelesen, false = nicht lesbar */
    private array|null|false $rules = null;

    /** @var array<int, array{parent: int, name: string}>|null */
    private ?array $tree = null;

    /** @var array<int, array<int, true>> Regel => abgedeckte Kategorien */
    private array $covered = [];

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
            self::$instance->covered = [];
        }
    }

    // ── Lesen ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Regeln einer Rolle für einen Typ, nach Nummer.
     *
     * @return list<ContentRule>|null null = nicht lesbar; dann gilt alles als gesperrt
     */
    public function rulesFor(string $role, string $type): ?array
    {
        $rules = $this->forRole($role);

        return $rules === null ? null : array_values(array_filter($rules, static fn (ContentRule $rule): bool => $rule->contentType === $type));
    }

    /** @return list<ContentRule>|null null = nicht lesbar */
    public function forRole(string $role): ?array
    {
        $rules = $this->load();

        return $rules === false ? null : array_values(array_filter($rules, static fn (ContentRule $rule): bool => strcasecmp($rule->role, $role) === 0));
    }

    /** @return array<int, ContentRule> Nummer => Regel; leer auch, wenn sie nicht lesbar sind */
    public function all(): array
    {
        return $this->load() ?: [];
    }

    public function find(int $id): ?ContentRule
    {
        return $this->all()[$id] ?? null;
    }

    /**
     * Kategorien, die eine Regel mit `selected` abdeckt, samt Unterkategorien. Auch eine fehlerhafte Verkettung im Baum endet.
     *
     * @return array<int, true>
     */
    public function coveredCategories(ContentRule $rule): array
    {
        if (isset($this->covered[$rule->id])) {
            return $this->covered[$rule->id];
        }
        $covered = array_fill_keys($rule->categoryIds, true);
        if ($rule->includeChildren && $covered !== []) {
            $children = [];
            foreach ($this->tree() as $id => $node) {
                $children[$node['parent']][] = $id;
            }
            $open = $rule->categoryIds;
            while ($open !== []) {
                foreach ($children[array_pop($open)] ?? [] as $child) {
                    if (!isset($covered[$child])) {
                        $covered[$child] = true;
                        $open[] = $child;
                    }
                }
            }
        }

        return $this->covered[$rule->id] = $covered;
    }

    public function categoryName(int $id): string
    {
        return $this->tree()[$id]['name'] ?? '';
    }

    /** @return array<int, array{parent: int, name: string}> alle Kategorien, für die Auswahl im Formular einer Regel */
    public function categories(): array
    {
        return $this->tree();
    }

    /**
     * Rollen, deren Bereich sich ändert, wenn eine Kategorie entfällt oder umzieht: je Kategorie die Rollen mit einer Regel, die sie
     * abdeckt. Ohne Regeln auf der Website keine Abfrage.
     *
     * @return array<int, list<string>> nur Kategorien mit Treffer
     */
    public function rolesByCategory(): array
    {
        $roles = [];
        foreach (RuleFlags::hasAreaRules() ? $this->all() : [] as $rule) {
            if ($rule->role === RightsActor::ROLE_ADMIN || $rule->categoryMode !== ContentRule::MODE_SELECTED) {
                continue;
            }
            foreach ($this->coveredCategories($rule) as $id => $_) {
                $roles[$id][$rule->role] = true;
            }
        }

        return array_map(static function (array $names): array {
            $names = array_map(strval(...), array_keys($names));
            sort($names);

            return $names;
        }, $roles);
    }

    /**
     * Rollen, deren Bereich die Kategorie gewinnt oder verliert, wenn sie unter `$parentId` zieht (0 = Hauptkategorie).
     *
     * @return list<string>
     */
    public function rolesChangedByMove(int $categoryId, int $parentId): array
    {
        $roles = [];
        foreach (RuleFlags::hasAreaRules() ? $this->all() : [] as $rule) {
            if ($rule->role === RightsActor::ROLE_ADMIN || $rule->categoryMode !== ContentRule::MODE_SELECTED || in_array($categoryId, $rule->categoryIds, true)) {
                continue;
            }
            $covered = $this->coveredCategories($rule);
            if (isset($covered[$categoryId]) !== ($rule->includeChildren && isset($covered[$parentId]))) {
                $roles[$rule->role] = true;
            }
        }
        $roles = array_map(strval(...), array_keys($roles));
        sort($roles);

        return $roles;
    }

    /** @return array<int, ContentRule>|false */
    private function load(): array|false
    {
        if ($this->rules !== null) {
            return $this->rules;
        }
        $p = $this->db->getPrefix();
        try {
            // Spalten beim Namen: Fehlt eine, ist die Regel nicht lesbar, statt halb zu gelten.
            $rows = $this->db->get_results("SELECT " . self::COLUMNS . " FROM {$p}role_content_rules ORDER BY id") ?: [];
        } catch (\Throwable $e) {
            // 1146: Die Tabelle fehlt, das Datenbank-Update steht aus. Regeln kann es dann nicht geben.
            return $this->rules = self::isMissingTable($e) ? [] : $this->unreadable($e);
        }
        try {
            $categories = [];
            $selected = array_filter($rows, static fn (object $row): bool => $row->category_mode !== ContentRule::MODE_ALL);
            foreach ($selected === [] ? [] : $this->db->get_results("SELECT rule_id, category_id FROM {$p}role_content_rule_categories ORDER BY category_id") as $row) {
                $categories[(int) $row->rule_id][] = (int) $row->category_id;
            }
            $rules = [];
            foreach ($rows as $row) {
                $rules[(int) $row->id] = ContentRule::fromRow($row, $categories[(int) $row->id] ?? []);
            }
            $this->rules = $rules;
            // Den Baum gleich mitlesen: Scheitert er, sind die Regeln nicht lesbar.
            foreach ($rules as $rule) {
                if ($rule->includeChildren && $rule->categoryIds !== []) {
                    $this->tree();
                    break;
                }
            }

            return $rules;
        } catch (\Throwable $e) {
            return $this->rules = $this->unreadable($e);
        }
    }

    private function unreadable(\Throwable $e): false
    {
        Logger::instance()->withChannel('content.rights')->error('Bereichsregeln nicht lesbar, Inhalte bleiben für Rollen ohne Administratorrecht gesperrt.', ['exception' => $e->getMessage()]);

        return false;
    }

    /** @return array<int, array{parent: int, name: string}> */
    private function tree(): array
    {
        if ($this->tree === null) {
            $tree = [];
            foreach ($this->db->get_results("SELECT id, parent_id, name FROM {$this->db->getPrefix()}post_categories") ?: [] as $row) {
                $tree[(int) $row->id] = ['parent' => (int) $row->parent_id, 'name' => (string) $row->name];
            }
            $this->tree = $tree;
        }

        return $this->tree;
    }

    // ── Schreiben ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Regel anlegen (`$id` null) oder ändern. Rolle und Typ einer bestehenden Regel bleiben.
     *
     * @param array{role?: string, content_type?: string, name?: string, category_mode?: string, category_ids?: array<mixed>, include_children?: bool,
     *     include_uncategorized?: bool, own_only?: bool, actions?: array<mixed>, locales?: array<mixed>|null, fields?: array<mixed>|null} $input
     *     `locales` und `fields`: null = alle
     * @param int $version beim Ändern die Version, die das Formular geladen hat
     * @return array{success: bool, id?: int, version?: int, error?: string, conflict?: bool}
     */
    public function save(array $input, int $userId, ?int $id = null, int $version = 0): array
    {
        $before = null;
        $clean = [];
        try {
            $result = Transaction::run($this->db, function () use ($input, $id, $version, &$before, &$clean): array {
                // Die Zeile des Merkers reiht alle Änderungen an Regeln hintereinander, auch die Prüfung der Obergrenze.
                RuleFlags::lock($this->db, RuleFlags::AREA_RULES);
                self::flush();
                if ($id !== null) {
                    $before = $this->locked($id);
                    if ($before === null || $before->version !== $version) {
                        return ['success' => false, 'conflict' => true, 'error' => RightsText::get($before === null ? 'error.gone' : 'error.conflict')];
                    }
                    $input = ['role' => $before->role, 'content_type' => $before->contentType] + $input;
                }
                $clean = $this->clean($input);
                if (is_string($clean)) {
                    return ['success' => false, 'error' => $clean];
                }
                $p = $this->db->getPrefix();
                if ($id === null && (int) $this->db->get_var("SELECT COUNT(*) FROM {$p}role_content_rules WHERE role = ?", [$clean['role']]) >= self::MAX_RULES_PER_ROLE) {
                    return ['success' => false, 'error' => RightsText::get('error.too_many_rules', ['max' => self::MAX_RULES_PER_ROLE])];
                }

                return ['success' => true] + $this->write($clean, $id, $version);
            });
        } catch (\Throwable $e) {
            if ($e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
                return ['success' => false, 'error' => RightsText::get('error.name_taken')];
            }
            if (self::isMissingTable($e)) {
                return ['success' => false, 'error' => RightsText::get('error.update_first')];
            }
            throw $e;
        } finally {
            self::flushAll();
        }
        if ($result['success']) {
            $this->audit($id === null ? 'created' : 'changed', (int) $result['id'], $userId, $before === null ? null : self::describe($before), $clean);
        }

        return $result;
    }

    /**
     * Regel löschen. `last` sagt, dass die Rolle danach keine Regel für diesen Typ mehr hat und wieder ihr volles Recht gilt.
     *
     * @return array{success: bool, last?: bool, error?: string, conflict?: bool}
     */
    public function delete(int $id, int $version, int $userId): array
    {
        $before = null;
        try {
            $result = Transaction::run($this->db, function () use ($id, $version, &$before): array {
                RuleFlags::lock($this->db, RuleFlags::AREA_RULES);
                $before = $this->locked($id);
                if ($before === null || $before->version !== $version) {
                    return ['success' => false, 'conflict' => true, 'error' => RightsText::get($before === null ? 'error.gone' : 'error.conflict')];
                }
                $this->remove([$id]);
                $left = (int) $this->db->get_var(
                    "SELECT COUNT(*) FROM {$this->db->getPrefix()}role_content_rules WHERE role = ? AND content_type = ?",
                    [$before->role, $before->contentType]
                );

                return ['success' => true, 'last' => $left === 0];
            });
        } catch (\Throwable $e) {
            if (self::isMissingTable($e)) {
                return ['success' => false, 'conflict' => true, 'error' => RightsText::get('error.gone')];
            }
            throw $e;
        } finally {
            self::flushAll();
        }
        if ($result['success'] && $before !== null) {
            $this->audit('deleted', $id, $userId, self::describe($before), null);
        }

        return $result;
    }

    // ── Folgen an anderer Stelle ────────────────────────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> Regeln einer Rolle für das Audit-Protokoll */
    public function describeRole(string $role): array
    {
        return array_map(self::describe(...), $this->forRole($role) ?? []);
    }

    /** Regeln einer Vorlage für eine neue Rolle kopieren. Reste einer früheren Rolle mit diesem Namen entfallen. */
    public function copyRole(string $from, string $to): int
    {
        return $this->change(function (string $p) use ($from, $to): int {
            $this->remove($this->ids('role = ?', [$to]));
            if ($from === RightsActor::ROLE_ADMIN || strcasecmp($from, $to) === 0) {
                return 0;
            }
            $now = date('Y-m-d H:i:s');
            $ids = $this->ids('role = ?', [$from]);
            foreach ($ids as $id) {
                $this->db->execute(
                    "INSERT INTO {$p}role_content_rules (site_id, role, content_type, name, category_mode, include_children, include_uncategorized, own_only, actions, locales_json, fields_json, version, created_at, updated_at)
                     SELECT site_id, ?, content_type, name, category_mode, include_children, include_uncategorized, own_only, actions, locales_json, fields_json, 1, ?, ? FROM {$p}role_content_rules WHERE id = ?",
                    [$to, $now, $now, $id]
                );
                $copy = (int) $this->db->getPdo()->lastInsertId();
                $this->db->execute("INSERT INTO {$p}role_content_rule_categories (rule_id, category_id) SELECT ?, category_id FROM {$p}role_content_rule_categories WHERE rule_id = ?", [$copy, $id]);
            }

            return count($ids);
        });
    }

    /** Rolle umbenannt. Reste einer früheren Rolle mit dem neuen Namen entfallen. */
    public function renameRole(string $from, string $to): int
    {
        return $this->change(function (string $p) use ($from, $to): int {
            if (strcasecmp($from, $to) !== 0) {
                $this->remove($this->ids('role = ?', [$to]));
            }

            return $this->db->execute("UPDATE {$p}role_content_rules SET role = ?, version = version + 1 WHERE role = ?", [$to, $from])->rowCount();
        });
    }

    public function deleteRole(string $role): int
    {
        return $this->change(fn (): int => $this->remove($this->ids('role = ?', [$role])));
    }

    /** Ein später angelegter Typ mit demselben Schlüssel erbt keine Regeln. */
    public function deleteType(string $type): int
    {
        return $this->change(fn (): int => $this->remove($this->ids('content_type = ?', [$type])));
    }

    /** Die Regeln bleiben. Ohne weitere Kategorie decken sie nichts mehr ab. */
    public function deleteCategory(int $categoryId): int
    {
        if (!$this->db->tableExists($this->db->getPrefix() . 'role_content_rule_categories')) {
            return 0;
        }
        try {
            return $this->db->execute("DELETE FROM {$this->db->getPrefix()}role_content_rule_categories WHERE category_id = ?", [$categoryId])->rowCount();
        } catch (\Throwable $e) {
            if (self::isMissingTable($e)) {
                return 0;
            }
            throw $e;
        } finally {
            self::flush();
        }
    }

    /**
     * Änderung samt Merker in einer Transaktion, auch innerhalb einer laufenden. Ohne Regeln auf der Website geschieht nichts.
     *
     * @param \Closure(string): int $work
     */
    private function change(\Closure $work): int
    {
        $p = $this->db->getPrefix();
        if (!$this->db->tableExists($p . 'role_content_rules')) {
            return 0;
        }
        try {
            if ($this->db->get_var("SELECT id FROM {$p}role_content_rules LIMIT 1") === null) {
                return 0;
            }

            return Transaction::run($this->db, function () use ($work, $p): int {
                RuleFlags::lock($this->db, RuleFlags::AREA_RULES);
                $count = $work($p);
                RuleFlags::refresh($this->db, RuleFlags::AREA_RULES);

                return $count;
            });
        } catch (\Throwable $e) {
            if (self::isMissingTable($e)) {
                return 0;
            }
            throw $e;
        } finally {
            self::flushAll();
        }
    }

    /**
     * @param list<string|int> $params
     * @return list<int>
     */
    private function ids(string $where, array $params): array
    {
        return array_map(intval(...), $this->db->get_col("SELECT id FROM {$this->db->getPrefix()}role_content_rules WHERE {$where} ORDER BY id FOR UPDATE", $params) ?: []);
    }

    /** @param list<int> $ids */
    private function remove(array $ids): int
    {
        if ($ids !== []) {
            $p = $this->db->getPrefix();
            $list = implode(', ', $ids);
            $this->db->execute("DELETE FROM {$p}role_content_rule_categories WHERE rule_id IN ({$list})");
            $this->db->execute("DELETE FROM {$p}role_content_rules WHERE id IN ({$list})");
        }
        RuleFlags::refresh($this->db, RuleFlags::AREA_RULES);

        return count($ids);
    }

    private function locked(int $id): ?ContentRule
    {
        $p = $this->db->getPrefix();
        $row = $this->db->get_row("SELECT " . self::COLUMNS . " FROM {$p}role_content_rules WHERE id = ? FOR UPDATE", [$id]);

        return $row ? ContentRule::fromRow($row, array_map(intval(...), $this->db->get_col("SELECT category_id FROM {$p}role_content_rule_categories WHERE rule_id = ? ORDER BY category_id", [$id]) ?: [])) : null;
    }

    /**
     * @param array<string, mixed> $clean Ergebnis von clean()
     * @return array{id: int, version: int}
     */
    private function write(array $clean, ?int $id, int $version): array
    {
        $p = $this->db->getPrefix();
        $now = date('Y-m-d H:i:s');
        $json = static fn (?array $names): ?string => $names === null ? null : (string) json_encode($names);
        $values = [
            'name' => $clean['name'],
            'category_mode' => $clean['category_mode'],
            'include_children' => (int) $clean['include_children'],
            'include_uncategorized' => (int) $clean['include_uncategorized'],
            'own_only' => (int) $clean['own_only'],
            'actions' => implode(',', $clean['actions']),
            'locales_json' => $json($clean['locales']),
            'fields_json' => $json($clean['fields']),
            'updated_at' => $now,
        ];
        if ($id === null) {
            $values += ['role' => $clean['role'], 'content_type' => $clean['content_type'], 'created_at' => $now];
            $this->db->execute(
                "INSERT INTO {$p}role_content_rules (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')',
                array_values($values)
            );
            $id = (int) $this->db->getPdo()->lastInsertId();
            $version = 0;
        } else {
            $this->db->execute(
                "UPDATE {$p}role_content_rules SET " . implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($values))) . ', version = version + 1 WHERE id = ?',
                [...array_values($values), $id]
            );
            $this->db->execute("DELETE FROM {$p}role_content_rule_categories WHERE rule_id = ?", [$id]);
        }
        if ($clean['category_ids'] !== []) {
            $this->db->execute(
                "INSERT INTO {$p}role_content_rule_categories (rule_id, category_id) VALUES " . implode(', ', array_map(static fn (int $category): string => "({$id}, {$category})", $clean['category_ids']))
            );
        }
        RuleFlags::refresh($this->db, RuleFlags::AREA_RULES);

        return ['id' => $id, 'version' => $version + 1];
    }

    /**
     * Eingabe prüfen.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|string bereinigte Werte oder die Fehlermeldung
     */
    private function clean(array $input): array|string
    {
        $strings = static fn (mixed $list): array => array_values(array_unique(array_filter(is_array($list) ? $list : [], static fn (mixed $value): bool => is_string($value) && $value !== '')));
        $type = (string) ($input['content_type'] ?? '');
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags((string) ($input['name'] ?? '')))));
        $role = (string) ($input['role'] ?? '');
        $chosen = $strings($input['actions'] ?? []);
        $actions = ContentRule::withView(array_values(array_intersect(ContentRights::ACTIONS, $chosen)));
        $locales = ($input['locales'] ?? null) === null ? null : $strings($input['locales']);
        $fields = ($input['fields'] ?? null) === null ? null : $strings($input['fields']);
        $writes = array_intersect($actions, ContentRights::WRITING) !== [];
        $categories = RightsSubject::hasCategories($type);
        $mode = $categories ? (string) ($input['category_mode'] ?? ContentRule::MODE_ALL) : ContentRule::MODE_ALL;
        $selected = $mode === ContentRule::MODE_SELECTED;
        $ids = $selected && is_array($input['category_ids'] ?? null) ? array_values(array_unique(array_filter(array_map(intval(...), $input['category_ids']), static fn (int $id): bool => $id > 0))) : [];
        $uncategorized = $selected && !empty($input['include_uncategorized']);

        $error = match (true) {
            $role === RightsActor::ROLE_ADMIN => 'error.admin',
            !isset(UserService::getInstance()->getAvailableRoles()[$role]) => 'error.role',
            !ContentWorkflow::isSupportedType($type) => 'error.type',
            $name === '' || mb_strlen($name) > self::NAME_MAX => 'error.name',
            $actions === [] || array_diff($chosen, ContentRights::ACTIONS) !== [] => 'error.actions',
            !in_array($mode, [ContentRule::MODE_ALL, ContentRule::MODE_SELECTED], true) => 'error.category_mode',
            $selected && $ids === [] && !$uncategorized => 'error.no_category',
            count($ids) > self::MAX_CATEGORIES => 'error.too_many_categories',
            array_diff($ids, array_keys($this->tree())) !== [] => 'error.category_gone',
            $locales !== null && array_diff($locales, [...LocaleRegistry::COLUMN_LOCALES, ...LocaleRegistry::additional()]) !== [] => 'error.locales',
            $writes && $locales === [] => 'error.no_locale',
            $fields !== null && array_filter($fields, static fn (string $field): bool => !self::isFieldGroup($field)) !== [] => 'error.fields',
            $writes && $fields === [] && array_intersect($actions, [ContentRights::CREATE, ContentRights::EDIT]) !== [] => 'error.no_field',
            in_array(ContentRights::CREATE, $actions, true) && $fields !== null && !in_array('title', $fields, true) => 'error.create_title',
            in_array(ContentRights::CREATE, $actions, true) && $locales !== null && !in_array(ContentRights::MAIN_LOCALE, $locales, true) => 'error.create_locale',
            default => null,
        };
        if ($error !== null) {
            return RightsText::get($error, ['max' => $error === 'error.name' ? self::NAME_MAX : self::MAX_CATEGORIES]);
        }
        sort($ids);

        return [
            'role' => $role,
            'content_type' => $type,
            'name' => $name,
            'category_mode' => $mode,
            'category_ids' => $ids,
            'include_children' => $selected && !empty($input['include_children']),
            'include_uncategorized' => $uncategorized,
            'own_only' => !empty($input['own_only']),
            'actions' => $actions,
            'locales' => $locales,
            'fields' => $fields,
        ];
    }

    private static function isFieldGroup(string $field): bool
    {
        return in_array($field, ContentRights::FIELD_GROUPS, true) || preg_match('/^' . ContentRights::FIELD_CUSTOM . ':[a-z0-9][a-z0-9_-]{0,98}$/D', $field) === 1;
    }

    /** @return array<string, mixed> Werte einer Regel für das Audit-Protokoll, in der Form von clean() */
    private static function describe(ContentRule $rule): array
    {
        return [
            'role' => $rule->role,
            'content_type' => $rule->contentType,
            'name' => $rule->name,
            'category_mode' => $rule->categoryMode,
            'category_ids' => $rule->categoryIds,
            'include_children' => $rule->includeChildren,
            'include_uncategorized' => $rule->includeUncategorized,
            'own_only' => $rule->ownOnly,
            'actions' => $rule->actions,
            'locales' => $rule->locales,
            'fields' => $rule->fields,
        ];
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    private function audit(string $event, int $id, int $userId, ?array $before, ?array $after): void
    {
        $rule = $after ?? $before ?? [];
        AuditLogger::instance()->log(
            AuditLogger::CAT_SECURITY,
            'users.role.area_rule_' . $event,
            sprintf(['created' => 'Bereichsregel angelegt: %s (%s)', 'changed' => 'Bereichsregel geändert: %s (%s)', 'deleted' => 'Bereichsregel gelöscht: %s (%s)'][$event], $rule['name'] ?? '', $rule['role'] ?? ''),
            'role_content_rule',
            $id,
            ['user_id' => $userId, 'before' => $before, 'after' => $after],
            'warning'
        );
    }

    private static function flushAll(): void
    {
        self::flush();
        // Nach einem Rollback steht im Zwischenspeicher der Einstellungen sonst der verworfene Merker.
        OptionStore::getInstance()->flush();
    }

    private static function isMissingTable(\Throwable $e): bool
    {
        // Database::prepare() verpackt den Fehler des Servers.
        $e = $e instanceof \PDOException ? $e : $e->getPrevious();

        return $e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1146;
    }
}
