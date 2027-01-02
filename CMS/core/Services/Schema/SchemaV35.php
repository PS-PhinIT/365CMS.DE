<?php
declare(strict_types=1);

namespace CMS\Services\Schema;

use CMS\Database;
use CMS\SchemaManager;
use CMS\Services\Links\LinkSources;
use CMS\Services\UserDataEraser;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Schema v35 (4.5.4): Listenansichten, Prüfer für Barrierefreiheit und Protokoll der fremden Ansicht (SchemaManager::FEATURE_TABLES_V35).
 *
 * Die Tabellen entstehen über ihre Definition in SchemaManager::getSchemaQueries(); migrate() ergänzt nur Spalten, die einer vorhandenen
 * Tabelle fehlen. Solange eine Tabelle fehlt, bleibt ihre Funktion ausgeblendet.
 */
final class SchemaV35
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
        $result = SchemaV32::addMissingColumns($db, SchemaManager::FEATURE_TABLES_V35, $explicit);
        self::clearOrphans($db);

        return $result;
    }

    /**
     * Eine Sicherung von vor v35 ersetzt Konten und Inhalte, kennt die Tabellen dieser Stufe aber nicht; sie bleiben stehen. Die Nummern
     * vergibt die Datenbank neu: Ein neues Konto bekäme fremde Ansichten in Liste und Auskunft, ein neuer Inhalt fremde Funde samt
     * „Ausgeblendet“. Nach dem Einspielen läuft diese Stufe wieder und räumt auf. Ohne verwaiste Zeilen ändert sie nichts.
     */
    private static function clearOrphans(Database $db): void
    {
        $p = $db->getPrefix();
        if ($db->tableExists($p . 'users')) {
            UserDataEraser::eraseViews($db->getPdo(), $p, null);
        }
        if (!$db->tableExists($p . 'accessibility_checks') || !$db->tableExists($p . 'accessibility_findings')) {
            return;
        }
        if ($db->tableExists($p . 'users')) {
            $db->execute("UPDATE {$p}accessibility_findings SET ignored_by = NULL WHERE ignored_by IS NOT NULL AND NOT EXISTS (SELECT 1 FROM {$p}users u WHERE u.id = {$p}accessibility_findings.ignored_by)");
        }
        foreach ($db->get_col("SELECT DISTINCT source_type FROM {$p}accessibility_checks") ?: [] as $type) {
            $table = LinkSources::TYPES[(string) $type][1] ?? '';
            if ($table !== '' && $db->tableExists($p . $table)) {
                $db->execute("DELETE FROM {$p}accessibility_checks WHERE source_type = ? AND NOT EXISTS (SELECT 1 FROM {$p}{$table} c WHERE c.id = {$p}accessibility_checks.source_id)", [$type]);
            }
        }
    }
}
