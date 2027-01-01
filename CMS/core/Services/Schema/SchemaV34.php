<?php
declare(strict_types=1);

namespace CMS\Services\Schema;

use CMS\Database;
use CMS\SchemaManager;
use CMS\Services\Downloads\DownloadImageService;
use CMS\Services\Downloads\Github\SourceRepository;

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
        $result = SchemaV31::addColumns($db, self::COLUMNS, $explicit) + SchemaV32::addMissingColumns($db, SchemaManager::FEATURE_TABLES_V34, $explicit);
        self::clearOrphans($db);

        return $result;
    }

    /**
     * Eine Sicherung von vor v34 ersetzt die Downloads, kennt die Tabellen dieser Stufe aber nicht; sie bleiben stehen und verweisen auf
     * Downloads, die es nicht mehr gibt. Deren Nummern vergibt die Datenbank neu, und neue Downloads bekämen fremde Bilder und Ziele bei GitHub.
     * Nach dem Einspielen läuft diese Stufe wieder und holt nach, was sonst die Fremdschlüssel tun. Ohne verwaiste Zeilen ändert sie nichts.
     */
    private static function clearOrphans(Database $db): void
    {
        $sources = new SourceRepository($db);
        $p = $db->getPrefix();
        foreach (['downloads_items', 'downloads_versions', 'downloads_terms', 'downloads_images', 'settings'] as $table) {
            if (!$db->tableExists($p . $table)) {
                return;
            }
        }
        $without = static fn (string $table, string $column, string $target): string => "{$column} IS NOT NULL AND NOT EXISTS (SELECT 1 FROM {$p}{$target} t WHERE t.id = {$p}{$table}.{$column})";
        $db->execute("DELETE FROM {$p}downloads_images WHERE " . $without('downloads_images', 'download_id', 'downloads_items'));
        $used = ['downloads_images' => DownloadImageService::USED_OPTION];
        if ($sources->isAvailable()) {
            $db->execute("UPDATE {$p}downloads_source_items SET download_id = NULL WHERE " . $without('downloads_source_items', 'download_id', 'downloads_items'));
            foreach (['downloads_source_items', 'downloads_source_releases'] as $table) {
                $db->execute("UPDATE {$p}{$table} SET version_id = NULL WHERE " . $without($table, 'version_id', 'downloads_versions'));
            }
            // Wie beim Löschen einer Kategorie: Die Verbindung bleibt und wartet auf eine neue.
            $db->execute("UPDATE {$p}downloads_sources SET category_id = NULL, status = 'paused', status_reason = 'category', next_run_at = NULL WHERE " . $without('downloads_sources', 'category_id', 'downloads_terms'));
            $sources->settleDeleted();
            $used['downloads_sources'] = SourceRepository::USED_OPTION;
        }
        // Auch die Merker stammen dann aus der Sicherung; ohne sie fragt die Website Bilder und Herkunft nicht ab.
        foreach ($used as $table => $option) {
            $db->execute("INSERT INTO {$p}settings (option_name, option_value, autoload) SELECT ?, '1', 1 FROM {$p}{$table} LIMIT 1 ON DUPLICATE KEY UPDATE option_value = '1'", [$option]);
        }
    }
}
