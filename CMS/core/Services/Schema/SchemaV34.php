<?php
declare(strict_types=1);

namespace CMS\Services\Schema;

use CMS\Database;
use CMS\SchemaManager;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Schema v34 (4.5.3): Bilder der Downloads und Verbindungen zu GitHub (SchemaManager::FEATURE_TABLES_V34), dazu Spalten für Bildtexte und
 * Bildquelle am Download und für das Bild einer Kategorie.
 *
 * Die Tabellen entstehen über ihre Definition in SchemaManager::getSchemaQueries(); migrate() ergänzt Spalten, die einer vorhandenen Tabelle
 * fehlen. Solange eine davon fehlt, arbeiten die Downloads wie in 4.5.2.
 */
final class SchemaV34
{
    /** @var array<string, array<string, string>> Tabelle => Spalte => Definition wie im CREATE, immer am Tabellenende */
    public const COLUMNS = [
        'downloads_items' => ['cover_texts_json' => 'TEXT DEFAULT NULL', 'cover_source_url' => "VARCHAR(500) NOT NULL DEFAULT ''"],
        'downloads_terms' => ['image_media' => "VARCHAR(500) NOT NULL DEFAULT ''"],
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
        return SchemaV31::addColumns($db, self::COLUMNS, $explicit) + SchemaV32::addMissingColumns($db, SchemaManager::FEATURE_TABLES_V34, $explicit);
    }
}
