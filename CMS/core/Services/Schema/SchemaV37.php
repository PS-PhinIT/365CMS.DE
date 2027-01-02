<?php
declare(strict_types=1);

namespace CMS\Services\Schema;

use CMS\Database;
use CMS\SchemaManager;
use CMS\Services\Content\Access\RuleFlags;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Schema v37 (4.6.1): Bereiche der Rollen und Zugriffsregeln (SchemaManager::FEATURE_TABLES_V37), dazu `access_rule_id` an Beiträgen,
 * Seiten, Einträgen und Kategorien.
 *
 * `access_rule_id`: NULL = erbt, 0 = öffentlich, sonst die Nummer der Regel. Ab Werk gibt es keine Regeln; solange eine Tabelle fehlt,
 * gelten die Rechte wie in 4.6.0.
 */
final class SchemaV37
{
    /** @var array<string, array<string, string>> Tabelle => Spalte => Definition wie im CREATE, immer am Tabellenende */
    public const COLUMNS = [
        'posts' => ['access_rule_id' => 'INT UNSIGNED NULL'],
        'pages' => ['access_rule_id' => 'INT UNSIGNED NULL'],
        'content_entries' => ['access_rule_id' => 'INT UNSIGNED NULL'],
        'post_categories' => ['access_rule_id' => 'INT UNSIGNED NULL'],
    ];

    /** @var array<string, string> Tabelle => Index auf `access_rule_id` */
    public const INDEXES = [
        'posts' => 'idx_posts_access_rule',
        'pages' => 'idx_pages_access_rule',
        'content_entries' => 'idx_content_entries_access_rule',
        'post_categories' => 'idx_post_categories_access_rule',
    ];

    /** Rollen ab Werk; sie brauchen keine Zeile in `role_permissions`. */
    private const DEFAULT_ROLES = ['admin', 'editor', 'author', 'member', 'moderator', 'subscriber', 'contributor'];

    private function __construct()
    {
    }

    /**
     * Fehlende Spalten und Indizes ergänzen, Reste entfernen, Merker neu setzen. Wiederholbar; eine fehlende Tabelle wird übersprungen.
     *
     * @return array<string, string> `tabelle.<Spalte oder Index>` => `done`, `deferred` oder `failed: …` (vorhandene fehlen)
     */
    public static function migrate(Database $db, bool $explicit): array
    {
        $result = SchemaV32::addMissingColumns($db, SchemaManager::FEATURE_TABLES_V37, $explicit)
            + SchemaV31::addColumns($db, self::COLUMNS, $explicit);
        $result += self::addIndexes($db, $explicit);
        self::clearOrphans($db);
        RuleFlags::recount($db);

        return $result;
    }

    /**
     * Eigener Schritt nach den Spalten: Mit ihnen in einer Anweisung müsste der Server die ganze Tabelle umbauen.
     *
     * @return array<string, string>
     */
    private static function addIndexes(Database $db, bool $explicit): array
    {
        $p = $db->getPrefix();
        $tables = array_map(static fn (string $table): string => $p . $table, array_keys(self::INDEXES));
        $holders = implode(', ', array_fill(0, count($tables), '?'));
        // Direkt aus information_schema wie in SchemaV31::addColumns(), nicht über den Existenz-Cache.
        $found = static fn (string $view, string $name): array => array_map(static fn (object $row): string => strtolower($row->t . '.' . $row->n), $db->get_results(
            "SELECT TABLE_NAME AS t, {$name} AS n FROM information_schema.{$view} WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$holders})",
            $tables
        ));
        $columns = $found('COLUMNS', 'COLUMN_NAME');
        $indexes = $found('STATISTICS', 'INDEX_NAME');

        $result = [];
        foreach (self::INDEXES as $table => $index) {
            if (!in_array(strtolower($p . $table) . '.access_rule_id', $columns, true) || in_array(strtolower($p . $table . '.' . $index), $indexes, true)) {
                continue;
            }
            if (!$explicit && !SchemaV29::fitsInRequest($db, $table)) {
                $result[$table . '.' . $index] = 'deferred';
                continue;
            }
            try {
                $db->getPdo()->exec("ALTER TABLE {$p}{$table} ADD INDEX {$index} (access_rule_id)");
                $result[$table . '.' . $index] = 'done';
            } catch (\Throwable $e) {
                // 1061: Ein gleichzeitiger Aufruf war schneller.
                $result[$table . '.' . $index] = $e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1061
                    ? 'done'
                    : 'failed: ' . mb_substr(trim((string) preg_replace('/\s+/', ' ', $e->getMessage())), 0, 300);
            }
        }

        return $result;
    }

    /**
     * Eine Sicherung von vor v37 ersetzt Rollen, Inhaltstypen und Kategorien, kennt die Regeln aber nicht; sie bleiben stehen. Regeln für
     * unbekannte Rollen und Typen entfallen, ebenso Zuordnungen zu fehlenden Kategorien, weil die Datenbank deren Nummern neu vergibt.
     * Verweise auf fehlende Zugriffsregeln bleiben: Sie sperren den Inhalt, bis jemand sie ersetzt.
     */
    private static function clearOrphans(Database $db): void
    {
        $p = $db->getPrefix();
        if (!$db->tableExists($p . 'role_content_rules') || !$db->tableExists($p . 'role_content_rule_categories')) {
            return;
        }
        $rules = $db->get_results("SELECT id, role, content_type FROM {$p}role_content_rules") ?: [];
        if ($rules !== []) {
            // Vergleich in PHP: Die Tabellen können verschiedene Kollationen haben.
            $roles = self::DEFAULT_ROLES;
            foreach (['role_permissions', 'users'] as $table) {
                if (!$db->tableExists($p . $table)) {
                    $roles = null;
                    break;
                }
                array_push($roles, ...array_map(strval(...), $db->get_col("SELECT DISTINCT role FROM {$p}{$table}") ?: []));
            }
            $registry = json_decode((string) $db->get_var("SELECT option_value FROM {$p}settings WHERE option_name = 'wp_compat_role_registry'"), true);
            if ($roles !== null && is_array($registry)) {
                array_push($roles, ...array_map(strval(...), array_keys($registry)));
            }
            $types = $db->tableExists($p . 'content_types')
                ? array_merge(['post', 'page'], array_map(strval(...), $db->get_col("SELECT slug FROM {$p}content_types") ?: []))
                : null;
            foreach ($rules as $rule) {
                if (($roles !== null && !in_array((string) $rule->role, $roles, true)) || ($types !== null && !in_array((string) $rule->content_type, $types, true))) {
                    $db->execute("DELETE FROM {$p}role_content_rules WHERE id = ?", [(int) $rule->id]);
                }
            }
        }
        $db->execute("DELETE FROM {$p}role_content_rule_categories WHERE NOT EXISTS (SELECT 1 FROM {$p}role_content_rules r WHERE r.id = {$p}role_content_rule_categories.rule_id)");
        if ($db->tableExists($p . 'post_categories')) {
            $db->execute("DELETE FROM {$p}role_content_rule_categories WHERE NOT EXISTS (SELECT 1 FROM {$p}post_categories c WHERE c.id = {$p}role_content_rule_categories.category_id)");
        }
        if ($db->tableExists($p . 'access_rules') && $db->tableExists($p . 'access_rule_conditions')) {
            $db->execute("DELETE FROM {$p}access_rule_conditions WHERE NOT EXISTS (SELECT 1 FROM {$p}access_rules r WHERE r.id = {$p}access_rule_conditions.rule_id)");
        }
    }
}
