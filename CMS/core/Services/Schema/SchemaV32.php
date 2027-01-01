<?php
declare(strict_types=1);

namespace CMS\Services\Schema;

use CMS\Database;
use CMS\SchemaManager;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Schema v32 (4.5.1): Notizen, Freigabestufen und Release-Pakete (SchemaManager::FEATURE_TABLES_V32).
 *
 * Die Tabellen entstehen wie alle über ihre Definition in SchemaManager::getSchemaQueries(). `CREATE TABLE IF NOT EXISTS` ergänzt aber
 * keine Spalten; fehlt einer vorhandenen Tabelle eine (Entwicklungsstand, eingespielte Sicherung), trägt migrate() sie nach. Sonst
 * meldete das Datenbank-Update sie nur als fehlend.
 */
final class SchemaV32
{
    private function __construct()
    {
    }

    /**
     * Fehlende Spalten ergänzen. Wiederholbar; eine fehlende Tabelle wird übersprungen.
     *
     * @return array<string, string> `tabelle.spalte` => `done`, `deferred` oder `failed: …` (vorhandene fehlen)
     */
    public static function migrate(Database $db, bool $explicit): array
    {
        return self::addMissingColumns($db, SchemaManager::FEATURE_TABLES_V32, $explicit);
    }

    /**
     * Auch für spätere Stufen, die nur Tabellen hinzufügen (SchemaV33).
     *
     * @param list<string> $tables
     * @return array<string, string> wie migrate()
     */
    public static function addMissingColumns(Database $db, array $tables, bool $explicit): array
    {
        $prefix = $db->getPrefix();
        $queries = SchemaManager::getSchemaQueries($prefix, defined('DB_CHARSET') ? (string) DB_CHARSET : 'utf8mb4');
        $existing = [];
        foreach ($db->get_results(
            'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('
            . implode(', ', array_fill(0, count($tables), '?')) . ')',
            array_map(static fn (string $table): string => $prefix . $table, $tables)
        ) as $row) {
            $existing[strtolower((string) $row->table_name)][strtolower((string) $row->column_name)] = true;
        }

        $result = [];
        foreach ($tables as $table) {
            $known = $existing[strtolower($prefix . $table)] ?? null;
            $previous = '';
            foreach ($known === null ? [] : self::columns($queries[$table]) as $column => $definition) {
                if (!isset($known[$column])) {
                    $result[$table . '.' . $column] = $explicit || SchemaV29::fitsInRequest($db, $table)
                        ? self::add($db, $prefix . $table, $column, $definition . ($previous !== '' ? ' AFTER ' . $previous : ' FIRST'))
                        : 'deferred';
                }
                $previous = $column;
            }
        }

        return $result;
    }

    private static function add(Database $db, string $table, string $column, string $definition): string
    {
        try {
            $db->getPdo()->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");

            return 'done';
        } catch (\Throwable $e) {
            // 1060: Ein gleichzeitiger Aufruf war schneller.
            return $e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1060
                ? 'done'
                : 'failed: ' . mb_substr(trim((string) preg_replace('/\s+/', ' ', $e->getMessage())), 0, 300);
        }
    }

    /** @return array<string, string> Spalte => Definition aus der CREATE-Anweisung, in deren Reihenfolge */
    private static function columns(string $query): array
    {
        preg_match_all('/^\s+([a-z][a-z0-9_]*) ([A-Z].*?),?$/m', $query, $matches, PREG_SET_ORDER);

        return array_column($matches, 2, 1);
    }
}
