<?php
/**
 * SQL-Ausdrücke für die JSON-Spalten von `site_tables` (4.5.1).
 *
 * MySQL bricht eine Abfrage mit Fehler 3141 ab, sobald `JSON_EXTRACT()` auf leeren oder ungültigen Text trifft. MariaDB liefert dort NULL.
 * Diese Ausdrücke liefern auf beiden NULL: Eine Zeile mit kaputten Einstellungen zählt als gewöhnliche Tabelle.
 *
 * @package CMSv2\Core\Services\SiteTable
 */

declare(strict_types=1);

namespace CMS\Services\SiteTable;

if (!defined('ABSPATH')) {
    exit;
}

final class SiteTableSql
{
    private const MODE = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(settings_json) THEN settings_json END, '$.content_mode')), 'table')";

    /** Bedingung: Die Zeile ist eine Hub-Site. */
    public const IS_HUB = self::MODE . " = 'hub'";

    /** Bedingung: Die Zeile ist eine Tabelle. */
    public const IS_TABLE = self::MODE . " <> 'hub'";

    /**
     * Ein Wert aus `settings_json`.
     *
     * @param string $key fester Schlüssel aus dem Quelltext, z. B. `hub_slug`
     * @param string $alias Kurzname der Tabelle in der Abfrage
     */
    public static function setting(string $key, string $alias = ''): string
    {
        if (preg_match('/^[a-z0-9_]+$/', $key) !== 1) {
            throw new \InvalidArgumentException('Ungültiger Schlüssel.');
        }

        return 'JSON_UNQUOTE(JSON_EXTRACT(' . self::valid('settings_json', $alias) . ", '$." . $key . "'))";
    }

    /** Anzahl der Einträge einer JSON-Spalte, NULL bei ungültigem Inhalt. */
    public static function length(string $column): string
    {
        return 'JSON_LENGTH(' . self::valid($column) . ')';
    }

    private static function valid(string $column, string $alias = ''): string
    {
        $name = ($alias !== '' ? $alias . '.' : '') . $column;
        if (preg_match('/^(?:[a-z]+\.)?[a-z_]+$/', $name) !== 1) {
            throw new \InvalidArgumentException('Ungültige Spalte.');
        }

        return "CASE WHEN JSON_VALID({$name}) THEN {$name} END";
    }
}
