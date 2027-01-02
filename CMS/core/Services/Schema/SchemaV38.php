<?php
declare(strict_types=1);

namespace CMS\Services\Schema;

use CMS\Database;
use CMS\SchemaManager;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Schema v38 (4.6.2): zeitversetzte Freigabe, Pause und Testphase. Neu ist die Tabelle `trial_uses` (SchemaManager::FEATURE_TABLES_V38),
 * dazu Spalten an Inhalten, Abos, Gruppen und Paketen.
 *
 * Nichts wird vorbelegt: Ohne Zeitangabe ist ein Inhalt sofort offen, ohne `access_since` rechnet `Membership` den Beginn aus den
 * früheren Abos, 0 Testtage heißt keine Testphase.
 *
 * `SubscriptionManager::createTables()` kennt die neuen Spalten nicht und ruft deshalb danach migrate() auf.
 */
final class SchemaV38
{
    /** @var array<string, array<string, string>> Tabelle => Spalte => Definition wie im CREATE, immer am Tabellenende */
    public const COLUMNS = [
        'posts' => ['access_after_days' => 'SMALLINT UNSIGNED NULL', 'access_for_days' => 'SMALLINT UNSIGNED NULL'],
        'pages' => ['access_after_days' => 'SMALLINT UNSIGNED NULL', 'access_for_days' => 'SMALLINT UNSIGNED NULL'],
        'content_entries' => ['access_after_days' => 'SMALLINT UNSIGNED NULL', 'access_for_days' => 'SMALLINT UNSIGNED NULL'],
        'user_subscriptions' => ['access_since' => 'DATETIME NULL', 'paused_at' => 'DATETIME NULL'],
        'user_groups' => ['plan_since' => 'DATETIME NULL'],
        'subscription_plans' => ['trial_days' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0'],
    ];

    /** @var array<string, array<string, list<string>>> Tabelle => Index => Spalten */
    public const INDEXES = [
        'user_subscriptions' => ['idx_plan_since' => ['plan_id', 'status', 'access_since']],
    ];

    private function __construct()
    {
    }

    /**
     * Fehlende Spalten und den Index ergänzen, Reste entfernen. Wiederholbar; eine fehlende Tabelle wird übersprungen.
     *
     * @return array<string, string> `tabelle.<Spalte oder Index>` => `done`, `deferred` oder `failed: …` (vorhandene fehlen)
     */
    public static function migrate(Database $db, bool $explicit): array
    {
        $result = SchemaV32::addMissingColumns($db, SchemaManager::FEATURE_TABLES_V38, $explicit)
            + SchemaV31::addColumns($db, self::COLUMNS, $explicit);
        $result += self::addIndexes($db, $explicit);
        self::clearOrphans($db);

        return $result;
    }

    /** @return array<string, string> */
    private static function addIndexes(Database $db, bool $explicit): array
    {
        $p = $db->getPrefix();
        $result = [];
        foreach (self::INDEXES as $table => $indexes) {
            // Direkt aus information_schema wie in SchemaV31::addColumns(), nicht über den Existenz-Cache.
            $columns = array_map(static fn (object $row): string => strtolower((string) $row->n), $db->get_results(
                'SELECT COLUMN_NAME AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$p . $table]
            ));
            $known = array_map(static fn (object $row): string => strtolower((string) $row->n), $db->get_results(
                'SELECT DISTINCT INDEX_NAME AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$p . $table]
            ));
            foreach ($indexes as $index => $fields) {
                if (in_array($index, $known, true) || array_diff($fields, $columns) !== []) {
                    continue;
                }
                if (!$explicit && !SchemaV29::fitsInRequest($db, $table)) {
                    $result[$table . '.' . $index] = 'deferred';
                    continue;
                }
                try {
                    $db->getPdo()->exec("ALTER TABLE {$p}{$table} ADD INDEX {$index} (" . implode(', ', $fields) . ')');
                    $result[$table . '.' . $index] = 'done';
                } catch (\Throwable $e) {
                    // 1061: Ein gleichzeitiger Aufruf war schneller.
                    $result[$table . '.' . $index] = $e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1061
                        ? 'done'
                        : 'failed: ' . mb_substr(trim((string) preg_replace('/\s+/', ' ', $e->getMessage())), 0, 300);
                }
            }
        }

        return $result;
    }

    /**
     * Eine Sicherung von vor v38 ersetzt Konten und Abos, kennt `trial_uses` aber nicht; die Zeilen bleiben stehen. Die Datenbank vergibt
     * deren Nummern neu, deshalb verlieren Zeilen ohne Konto oder Abo ihren Verweis. Der Prüfwert des Postfachs bleibt bis zur Löschfrist.
     */
    private static function clearOrphans(Database $db): void
    {
        $p = $db->getPrefix();
        foreach (['trial_uses', 'users', 'user_subscriptions'] as $table) {
            if (!$db->tableExists($p . $table)) {
                return;
            }
        }
        $now = date('Y-m-d H:i:s');
        // Wie Retention\PersonKeyRetention, das hier nicht läuft: Es braucht die Datenbank, die gerade erst entsteht.
        $db->execute(
            "UPDATE {$p}trial_uses SET user_id = NULL, subscription_id = NULL, closed_at = ?
              WHERE user_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM {$p}users u WHERE u.id = {$p}trial_uses.user_id)",
            [$now]
        );
        $db->execute(
            "UPDATE {$p}trial_uses SET subscription_id = NULL, closed_at = COALESCE(closed_at, ?)
              WHERE subscription_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM {$p}user_subscriptions s WHERE s.id = {$p}trial_uses.subscription_id AND s.user_id = {$p}trial_uses.user_id)",
            [$now]
        );
    }
}
