<?php
/**
 * Merker „es gibt Bereichsregeln“ und „es gibt Zugriffsregeln“ (4.6.1). Zwei Einstellungen mit Autoload: Ohne Regeln kostet die Frage
 * keine Abfrage, und alles bleibt wie in 4.6.0.
 *
 * Ein falsches „aus“ gäbe Inhalte frei. Wer Regeln schreibt, ruft deshalb in derselben Transaktion zuerst lock() und am Ende refresh()
 * auf. Das Datenbank-Update setzt beide Merker neu, der Systemstatus vergleicht sie mit den Tabellen.
 *
 * Der dritte Merker „es gibt Zeitangaben“ (4.6.2) spart Websites ohne Zeitangabe die Frage nach dem Beginn der Mitgliedschaft. Er geht
 * nur an, nie von selbst aus; ein falsches „aus“ lässt Inhalte mit Zeitangabe in Listen und Suche fehlen, öffnet aber nichts.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\Database;
use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\OptionStore;

if (!defined('ABSPATH')) {
    exit;
}

final class RuleFlags
{
    /** Option: Es gibt mindestens eine Bereichsregel (`role_content_rules`). */
    public const AREA_RULES = 'content_area_rules_used';

    /** Option: Es gibt eine Zugriffsregel (`access_rules`) oder einen Inhalt, der auf eine verweist. */
    public const ACCESS_RULES = 'content_access_rules_used';

    /** Option: Mindestens ein Inhalt trug schon eine Zeitangabe ({@see \CMS\Services\Access\AccessSchedule}). */
    public const SCHEDULES = 'content_access_schedules_used';

    private function __construct()
    {
    }

    /** Ohne Datenbank und ohne Einstellung: nein. */
    public static function hasAreaRules(): bool
    {
        return OptionStore::getInstance()->get(self::AREA_RULES) === '1';
    }

    public static function hasAccessRules(): bool
    {
        return OptionStore::getInstance()->get(self::ACCESS_RULES) === '1';
    }

    public static function hasSchedules(): bool
    {
        return OptionStore::getInstance()->get(self::SCHEDULES) === '1';
    }

    /** Merker für Zeitangaben einschalten, in der Transaktion, die die erste schreibt. */
    public static function markSchedules(Database $db): void
    {
        if (!self::hasSchedules()) {
            $db->execute(
                "INSERT INTO {$db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, '1', 1) ON DUPLICATE KEY UPDATE option_value = '1', autoload = 1",
                [self::SCHEDULES]
            );
        }
    }

    /** Zeile des Merkers sperren; zu Beginn jeder Transaktion, die Regeln ändert. */
    public static function lock(Database $db, string $option): void
    {
        $db->execute(
            "INSERT INTO {$db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, '0', 1) ON DUPLICATE KEY UPDATE option_value = option_value",
            [$option]
        );
    }

    /** Merker nach dem Stand der Tabellen setzen, nach lock() und den Änderungen. */
    public static function refresh(Database $db, string $option): void
    {
        $db->execute(
            "UPDATE {$db->getPrefix()}settings SET option_value = ?, autoload = 1 WHERE option_name = ?",
            [self::exists($db, $option, true) ? '1' : '0', $option]
        );
    }

    /** Die Merker neu bestimmen (Datenbank-Update). Stimmen sie, wird nichts geschrieben. */
    public static function recount(Database $db): void
    {
        foreach (self::mismatches($db) as $option) {
            Transaction::run($db, static function () use ($db, $option): void {
                self::lock($db, $option);
                self::refresh($db, $option);
            });
        }
    }

    /**
     * Merker, die nicht zu den Tabellen passen (Systemstatus, Datenbank-Update). Liest an den Zwischenspeichern vorbei.
     *
     * @return list<string>
     */
    public static function mismatches(Database $db): array
    {
        $stored = [];
        foreach ($db->get_results(
            "SELECT option_name, option_value, autoload FROM {$db->getPrefix()}settings WHERE option_name IN (?, ?, ?)",
            [self::AREA_RULES, self::ACCESS_RULES, self::SCHEDULES]
        ) ?: [] as $row) {
            $stored[(string) $row->option_name] = (int) $row->autoload === 1 ? (string) $row->option_value : '';
        }

        $wrong = array_values(array_filter(
            [self::AREA_RULES, self::ACCESS_RULES],
            static fn (string $option): bool => ($stored[$option] ?? '0') !== (self::exists($db, $option) ? '1' : '0')
        ));

        return ($stored[self::SCHEDULES] ?? '') !== '1' && self::exists($db, self::SCHEDULES) ? [...$wrong, self::SCHEDULES] : $wrong;
    }

    /** `$locking` liest den letzten bestätigten Stand statt des Stands zu Beginn der Transaktion. */
    private static function exists(Database $db, string $option, bool $locking = false): bool
    {
        $p = $db->getPrefix();
        // Ein Verweis auf eine fehlende Regel sperrt den Inhalt. Der Merker muss dafür an bleiben.
        $sources = match ($option) {
            self::AREA_RULES => [$p . 'role_content_rules' => 'id'],
            self::SCHEDULES => array_fill_keys([$p . 'posts', $p . 'pages', $p . 'content_entries'], 'access_for_days'),
            default => [$p . 'access_rules' => 'id'] + array_fill_keys([$p . 'posts', $p . 'pages', $p . 'content_entries', $p . 'post_categories'], 'access_rule_id'),
        };
        // Tabelle oder Spalte fehlt noch (Website vor dem Datenbank-Update): dort gibt es keine Regel. Direkt gefragt statt über den Existenz-Cache.
        $present = array_map(static fn (object $row): string => strtolower($row->t . '.' . $row->c), $db->get_results(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode(', ', array_fill(0, count($sources), '?')) . ") AND COLUMN_NAME IN ('id', 'access_rule_id', 'access_for_days')",
            array_keys($sources)
        ));
        foreach ($sources as $table => $column) {
            $where = $option === self::SCHEDULES ? 'access_after_days > 0 OR access_for_days IS NOT NULL' : "{$column} > 0";
            if (in_array(strtolower($table . '.' . $column), $present, true)
                && $db->get_var("SELECT id FROM {$table} WHERE {$where} LIMIT 1" . ($locking && $column === 'id' ? ' FOR UPDATE' : '')) !== null) {
                return true;
            }
        }

        return $option === self::ACCESS_RULES && self::hasAccessDefault($db, $p);
    }

    /** Vorgaben je Typ stehen in Einstellungen; auch sie können auf eine fehlende Regel zeigen. */
    private static function hasAccessDefault(Database $db, string $p): bool
    {
        $names = array_values(AccessRuleRepository::DEFAULT_OPTIONS);
        if ((int) $db->get_var("SELECT 1 FROM {$p}settings WHERE option_name IN (?, ?) AND CAST(option_value AS UNSIGNED) > 0 LIMIT 1", $names) === 1) {
            return true;
        }
        try {
            $rows = $db->get_col("SELECT settings_json FROM {$p}content_types WHERE settings_json LIKE '%\"access_rule_id\"%'") ?: [];
        } catch (\Throwable) {
            // Tabelle fehlt noch: keine eigenen Typen.
            return false;
        }

        return array_any($rows, static fn (?string $json): bool => (int) (((array) json_decode((string) $json, true))['access_rule_id'] ?? 0) > 0);
    }
}
