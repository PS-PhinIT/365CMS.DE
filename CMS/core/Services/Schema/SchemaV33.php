<?php
declare(strict_types=1);

namespace CMS\Services\Schema;

use CMS\Database;
use CMS\SchemaManager;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Schema v33 (4.5.2): Einladungen, Einsendungen und Dateien der öffentlichen Upload-Seite (SchemaManager::FEATURE_TABLES_V33).
 *
 * Die Tabellen entstehen über ihre Definition in SchemaManager::getSchemaQueries(); migrate() ergänzt wie bei v32 nur Spalten, die einer
 * vorhandenen Tabelle fehlen (eingespielte Sicherung, abgebrochenes Update).
 */
final class SchemaV33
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
        return SchemaV32::addMissingColumns($db, SchemaManager::FEATURE_TABLES_V33, $explicit);
    }
}
