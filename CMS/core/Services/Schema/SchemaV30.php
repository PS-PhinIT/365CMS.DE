<?php
declare(strict_types=1);

namespace CMS\Services\Schema;

use CMS\Database;
use CMS\Services\SiteTimeZone;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Schema v30 (4.4.0, V44-05): Veröffentlichungszeiten als `DATETIME` in Ortszeit statt `TIMESTAMP`.
 *
 * Die Datenbanksitzung nutzt einen festen Versatz. Ein `TIMESTAMP` aus dem Sommer erschien deshalb im Winter eine Stunde früher,
 * ein im Winter für den Sommer geplanter Beitrag eine Stunde später als eingegeben. Die Umstellung erhält die Zeitpunkte.
 *
 * Ablauf je Spalte: Marke setzen, Typ in einer UTC-Sitzung ändern (Werte sind danach UTC), Werte umrechnen und die Marke in derselben
 * Transaktion löschen. Bricht der Lauf ab, setzt der nächste an der offenen Stelle fort.
 */
final class SchemaV30
{
    /** Tabelle => Spalte */
    public const COLUMNS = ['posts' => 'published_at', 'pages' => 'published_at', 'post_revisions' => 'published_at', 'post_tag_rel' => 'sort_at'];

    private const MARKER_PREFIX = 'schema_v30_utc_';

    /** Einmalig: Das bisher wirkungslose Datumsformat ab Werk wird „ausgeschrieben“, damit das Theme aussieht wie zuvor. */
    public const DATE_FORMAT_MARKER = 'schema_v30_date_format';

    private function __construct()
    {
    }

    /**
     * @return array<string, string> `tabelle.spalte` => `done`, `already`, `skipped` (Tabelle fehlt), `deferred` (zu groß für den
     *         Web-Request, das Datenbank-Update holt es nach) oder `failed: …`
     */
    public static function migrate(Database $db, bool $explicit): array
    {
        $result = [];
        foreach (self::COLUMNS as $table => $column) {
            $key = $table . '.' . $column;
            try {
                $type = self::columnType($db, $table, $column);
                $open = $type === 'datetime' && self::hasMarker($db, self::MARKER_PREFIX . $table);
                if ($type === '' || ($type === 'datetime' && !$open)) {
                    $result[$key] = $type === '' ? 'skipped' : 'already';
                    continue;
                }
                if (!$explicit && !$open && !SchemaV29::fitsInRequest($db, $table)) {
                    $result[$key] = 'deferred';
                    continue;
                }
                self::convert($db, $table, $column, $type);
                $result[$key] = 'done';
            } catch (\Throwable $e) {
                $result[$key] = 'failed: ' . mb_substr(trim((string) preg_replace('/\s+/', ' ', $e->getMessage())), 0, 300);
            }
        }
        // Wurden die Beiträge später umgestellt als ihre Schlagwörter, passen die Sortierschlüssel nicht mehr genau.
        if (($result['posts.published_at'] ?? '') === 'done' && ($explicit || SchemaV29::fitsInRequest($db, 'post_tag_rel'))) {
            SchemaV29::fillTagSortAt($db);
        }
        self::keepDateFormat($db);

        return $result;
    }

    /** @return list<string> Spalten, deren Umstellung aussteht oder abgebrochen ist (Integritätsprüfung) */
    public static function pending(Database $db): array
    {
        $pending = [];
        foreach (self::COLUMNS as $table => $column) {
            $type = self::columnType($db, $table, $column);
            if ($type === 'timestamp' || ($type === 'datetime' && self::hasMarker($db, self::MARKER_PREFIX . $table))) {
                $pending[] = $table . '.' . $column;
            }
        }

        return $pending;
    }

    private static function convert(Database $db, string $table, string $column, string $type): void
    {
        $name = $db->getPrefix() . $table;
        $marker = self::MARKER_PREFIX . $table;
        $pdo = $db->getPdo();
        if ($type === 'timestamp') {
            self::setMarker($db, $marker);
            $session = (string) $pdo->query('SELECT @@session.time_zone')->fetchColumn();
            $pdo->exec("SET time_zone = '+00:00'");
            try {
                $pdo->exec("ALTER TABLE {$name} MODIFY COLUMN {$column} DATETIME NULL DEFAULT NULL");
            } finally {
                $pdo->exec('SET time_zone = ' . $pdo->quote($session));
            }
        }
        $pdo->beginTransaction();
        try {
            SiteTimeZone::shiftTable($db, $table, [$column], 'UTC', SiteTimeZone::storedZone($db, true));
            $db->execute("DELETE FROM {$db->getPrefix()}settings WHERE option_name = ?", [$marker]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function keepDateFormat(Database $db): void
    {
        if (self::columnType($db, 'settings', 'option_name') === '' || self::hasMarker($db, self::DATE_FORMAT_MARKER)) {
            return;
        }
        $db->execute("UPDATE {$db->getPrefix()}settings SET option_value = 'long' WHERE option_name = 'date_format' AND option_value = 'd.m.Y'");
        self::setMarker($db, self::DATE_FORMAT_MARKER);
        \CMS\Services\OptionStore::getInstance()->flush();
    }

    /** Datentyp der Spalte; '' wenn sie fehlt oder das Schema nicht lesbar ist (dann gibt es nichts umzustellen). */
    private static function columnType(Database $db, string $table, string $column): string
    {
        try {
            return strtolower((string) $db->get_var(
                'SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$db->getPrefix() . $table, $column]
            ));
        } catch (\PDOException) {
            return '';
        }
    }

    private static function hasMarker(Database $db, string $marker): bool
    {
        return $db->get_var("SELECT option_name FROM {$db->getPrefix()}settings WHERE option_name = ?", [$marker]) !== null;
    }

    private static function setMarker(Database $db, string $marker): void
    {
        $db->execute(
            "INSERT INTO {$db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 0)
             ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
            [$marker, gmdate('Y-m-d H:i:s')]
        );
    }
}
