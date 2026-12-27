<?php
/**
 * Einmaliger Hinweis „Community-Zähler neu berechnen“ nach einem Update von einer Version vor 4.3.0 (Audit 4.3 F7-8).
 *
 * Bis 4.2 wurden einzelne Community-Zähler doppelt oder falsch gebucht; `community:recount` (4.3.0) korrigiert sie. Ob die
 * Installation schon vor 4.3 Beiträge hatte, steht nicht in `installed_cms_version` (jedes Update überschreibt den Wert).
 * Erkannt wird es deshalb am Marker `capabilities_v28` (`AlertSchema::MARKER`): Er hält in UTC fest, wann diese Datenbank zum
 * ersten Mal Code aus 4.3 ausgeführt hat. Gibt es Beiträge, die älter sind, stammen sie aus einer Version vor 4.3.0.
 *
 * Der Hinweis endet nach einem vollständigen schreibenden Lauf (`community_recount.last_run`), nach dem Ausblenden im Admin
 * (`community_recount.hint_dismissed`) oder mit `define('CMS_COMMUNITY_RECOUNT_HINT', false);`. Ein vollständiger Lauf unter
 * 4.3.0 bis 4.3.2 (damals nicht festgehalten) wird aus dem Audit-Protokoll erkannt (`cli.community:recount`).
 *
 * Nur Hinweis: jeder Fehler ergibt „kein Hinweis“. Zeiten in UTC (`gmdate`), geschrieben nur in die Core-Tabelle `settings`.
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

namespace CMS\Services\Community\Support;

use CMS\Database;
use CMS\Services\Alerts\AlertSchema;

if (!defined('ABSPATH')) {
    exit;
}

final class RecountHint
{
    /** UTC-Zeitpunkt (`Y-m-d H:i:s`) des letzten vollständigen schreibenden Laufs von `community:recount`. */
    public const LAST_RUN = 'community_recount.last_run';
    /** JSON `{"at": "<UTC>", "user_id": n}`: Hinweis im Admin ausgeblendet. */
    public const DISMISSED = 'community_recount.hint_dismissed';
    /** Kennung des Systemhinweises in der Admin-Seitenleiste. */
    public const NOTICE_ID = 'community-recount';
    /** Audit-Aktion der Konsole (`Application::recordAudit`). */
    public const AUDIT_ACTION = 'cli.community:recount';
    /** Warnung in `php cli.php status`. */
    public const TEXT = 'Community-Zähler neu berechnen: Die Community enthält Beiträge aus einer Version vor 4.3.0, in der Zähler teils doppelt oder falsch gebucht wurden. „php cli.php community:recount“ korrigiert sie (vorher mit --dry-run ansehen); unter Community → Übersicht lässt sich der Hinweis ausblenden.';

    /** Steht der Hinweis an? Fehler, fehlende Tabellen oder ein fehlender Marker ergeben false. Ohne `$db` die Verbindung des CMS. */
    public static function pending(?Database $db = null): bool
    {
        // Ausweg für die Überwachung (`status --exit-on=warning`): Hinweis ganz abschalten.
        if (defined('CMS_COMMUNITY_RECOUNT_HINT') && constant('CMS_COMMUNITY_RECOUNT_HINT') === false) {
            return false;
        }
        try {
            $db = $db ?? Database::instance();
            $prefix = $db->getPrefix();
            if (!$db->tableExists($prefix . 'settings') || !$db->tableExists($prefix . 'community_posts')) {
                return false;
            }
            if (self::read($db, self::LAST_RUN) !== '' || self::read($db, self::DISMISSED) !== '') {
                return false;
            }
            $since = self::read($db, AlertSchema::MARKER);
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $since) !== 1) {
                return false;
            }
            if ((int) $db->get_var("SELECT EXISTS(SELECT 1 FROM {$prefix}community_posts WHERE created_at < ?)", [$since]) !== 1) {
                return false;
            }

            return !self::auditedCompleteRun($db, $prefix);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Vollständigen schreibenden Lauf festhalten (`CounterRecount::run()` ohne `--dry-run` und ohne `--forum`). */
    public static function recordRun(Database $db, int $now): void
    {
        self::write($db, self::LAST_RUN, gmdate('Y-m-d H:i:s', $now));
    }

    /** Hinweis im Admin ausblenden (Recht `community.manage`). */
    public static function dismiss(Database $db, int $userId, int $now): void
    {
        self::write($db, self::DISMISSED, (string) json_encode(['at' => gmdate('Y-m-d H:i:s', $now), 'user_id' => $userId]));
    }

    /** UTC-Zeitpunkt des letzten vollständigen Laufs oder null. */
    public static function lastRun(Database $db): ?string
    {
        try {
            $value = self::read($db, self::LAST_RUN);
        } catch (\Throwable) {
            return null;
        }

        return $value !== '' ? $value : null;
    }

    /** Vollständiger Lauf unter 4.3.0 bis 4.3.2 im Audit-Protokoll: Status ok, weder --dry-run noch --forum. */
    private static function auditedCompleteRun(Database $db, string $prefix): bool
    {
        if (!$db->tableExists($prefix . 'audit_log')) {
            return false;
        }
        $rows = $db->get_col("SELECT metadata FROM {$prefix}audit_log WHERE action = ? ORDER BY id DESC LIMIT 50", [self::AUDIT_ACTION]);
        foreach ($rows as $metadata) {
            $data = json_decode((string) $metadata, true);
            if (!is_array($data) || ($data['status'] ?? '') !== 'ok') {
                continue;
            }
            $options = $data['options'] ?? null;
            if (is_array($options) && !array_key_exists('dry-run', $options) && !array_key_exists('forum', $options)) {
                return true;
            }
        }

        return false;
    }

    private static function read(Database $db, string $option): string
    {
        return trim((string) ($db->get_var("SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name = ? LIMIT 1", [$option]) ?? ''));
    }

    private static function write(Database $db, string $option, string $value): void
    {
        $settings = $db->getPrefix() . 'settings';
        $db->execute("INSERT IGNORE INTO {$settings} (option_name, option_value, autoload) VALUES (?, ?, 0)", [$option, $value]);
        $db->execute("UPDATE {$settings} SET option_value = ? WHERE option_name = ?", [$value, $option]);
    }
}
