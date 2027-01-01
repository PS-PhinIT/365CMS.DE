<?php
declare(strict_types=1);

namespace CMS\Services\Schema;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Schema v31 (4.5.0): Spalten für die Quelle einer Version und für Vorschau-Links auf Arbeitsfassungen.
 *
 * Die Revisionstabellen können sehr groß sein. Im Web-Request entsteht eine Spalte deshalb nur bei höchstens
 * SchemaV29::REQUEST_ROW_LIMIT Zeilen, sonst holt sie das Datenbank-Update nach (`$explicit`). Bis dahin schreiben die Dienste
 * ohne Quelle weiter (ChangeSource::values()), und die Integritätsprüfung meldet die Spalte über SchemaManager::REQUIRED_COLUMNS.
 */
final class SchemaV31
{
    /** @var array<string, array<string, string>> Tabelle => Spalte => Definition wie im CREATE, immer am Tabellenende */
    public const COLUMNS = [
        'post_revisions' => ['source' => 'VARCHAR(20) DEFAULT NULL'],
        'page_revisions' => ['source' => 'VARCHAR(20) DEFAULT NULL'],
        'content_entry_revisions' => ['source' => 'VARCHAR(20) DEFAULT NULL'],
        'content_translation_revisions' => ['source' => 'VARCHAR(20) DEFAULT NULL'],
        'content_preview_links' => ['draft' => 'TINYINT(1) NOT NULL DEFAULT 0', 'locale' => "VARCHAR(10) NOT NULL DEFAULT ''"],
    ];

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
        return self::addColumns($db, self::COLUMNS, $explicit);
    }

    /**
     * Auch für spätere Stufen, die vorhandenen Tabellen Spalten anhängen (SchemaV34).
     *
     * @param array<string, array<string, string>> $tables Tabelle => Spalte => Definition
     * @return array<string, string> wie migrate()
     */
    public static function addColumns(Database $db, array $tables, bool $explicit): array
    {
        $prefix = $db->getPrefix();
        // Direkt aus information_schema: Der Existenz-Cache kann kurz nach einem Update noch Fehlanzeigen enthalten.
        $existing = [];
        foreach ($db->get_results(
            'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('
            . implode(', ', array_fill(0, count($tables), '?')) . ')',
            array_map(static fn (string $table): string => $prefix . $table, array_keys($tables))
        ) as $row) {
            $existing[strtolower((string) $row->table_name)][strtolower((string) $row->column_name)] = true;
        }
        if ($explicit && function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $result = [];
        foreach ($tables as $table => $columns) {
            $known = $existing[strtolower($prefix . $table)] ?? null;
            $missing = $known === null ? [] : array_diff_key($columns, $known);
            if ($missing === []) {
                continue;
            }
            $outcome = 'deferred';
            if ($explicit || SchemaV29::fitsInRequest($db, $table)) {
                $add = [];
                foreach ($missing as $column => $definition) {
                    $add[] = "ADD COLUMN {$column} {$definition}";
                }
                try {
                    // Eine Anweisung je Tabelle: höchstens ein Umbau auf Servern ohne sofortiges ADD COLUMN.
                    $db->getPdo()->exec("ALTER TABLE {$prefix}{$table} " . implode(', ', $add));
                    $outcome = 'done';
                } catch (\Throwable $e) {
                    // 1060: Ein gleichzeitiger Aufruf war schneller.
                    $outcome = $e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1060
                        ? 'done'
                        : 'failed: ' . mb_substr(trim((string) preg_replace('/\s+/', ' ', $e->getMessage())), 0, 300);
                }
            }
            foreach (array_keys($missing) as $column) {
                $result[$table . '.' . $column] = $outcome;
            }
        }

        return $result;
    }
}
