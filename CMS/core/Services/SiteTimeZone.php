<?php
declare(strict_types=1);

namespace CMS\Services;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Zeitzone der Website (4.4.0, V44-05).
 *
 * Die Einstellung `timezone` gilt für PHP und damit für die Datenbanksitzung (Database gleicht sie vor jeder Anweisung an).
 * `DATETIME`-Spalten enthalten Ortszeit. `timezone_applied` nennt die Zone, in der sie gespeichert sind; ohne die Option ist es
 * die Zone aus `config/app.php`. Weicht die Einstellung davon ab (Update, Einstellungen, eingespielte Sicherung), rechnet
 * apply() die Spalten um, damit jeder Termin sein Zeitpunkt bleibt. `TIMESTAMP`-Spalten rechnet die Datenbank selbst um.
 */
final class SiteTimeZone
{
    public const OPTION = 'timezone';
    public const APPLIED_OPTION = 'timezone_applied';

    /** DATETIME-Spalten in Ortszeit. Neue Spalten gehören hierher oder nach OTHER_COLUMNS (Test `site-timezone`). */
    public const LOCAL_COLUMNS = [
        'access_rules' => ['created_at', 'updated_at'],
        'accessibility_checks' => ['checked_at', 'seen_at'],
        'accessibility_findings' => ['first_seen_at', 'ignored_at'],
        'admin_list_views' => ['created_at', 'updated_at'],
        'admin_menu_layouts' => ['created_at', 'updated_at'],
        'backup_offsite_uploads' => ['created_at', 'updated_at', 'uploaded_at'],
        'batch_jobs' => ['created_at', 'finished_at', 'locked_until', 'updated_at'],
        'blocked_ips' => ['expires_at'],
        'content_approval_runs' => ['finished_at', 'reminded_at', 'stage_since', 'submitted_at'],
        'content_approval_stages' => ['created_at', 'updated_at'],
        'content_approvals' => ['created_at'],
        'content_drafts' => ['created_at', 'submitted_at', 'updated_at'],
        'content_entries' => ['published_at', 'trashed_at'],
        'content_notes' => ['created_at', 'edited_at', 'notified_at', 'reminded_at', 'resolved_at', 'updated_at'],
        'content_preview_links' => ['created_at', 'expires_at'],
        'content_release_items' => ['announced_at'],
        'content_releases' => ['created_at', 'published_at', 'reverted_at', 'scheduled_at', 'updated_at'],
        'content_translation_revisions' => ['created_at'],
        'content_translations' => ['created_at', 'published_at', 'updated_at'],
        'content_workflow_events' => ['created_at'],
        'downloads_events' => ['created_at'],
        'downloads_images' => ['created_at'],
        'downloads_items' => ['created_at', 'published_at', 'trashed_at', 'updated_at'],
        'downloads_source_items' => ['created_at', 'missing_since', 'updated_at'],
        'downloads_source_releases' => ['created_at', 'published_at'],
        'downloads_source_runs' => ['finished_at', 'started_at'],
        'downloads_sources' => ['commit_date', 'created_at', 'last_run_at', 'last_success_at', 'next_run_at', 'updated_at'],
        'downloads_terms' => ['created_at'],
        'downloads_versions' => ['created_at'],
        'feeds_categories' => ['created_at', 'updated_at'],
        'feeds_digests' => ['created_at', 'last_sent_at', 'updated_at'],
        'feeds_fetch_queue' => ['created_at', 'processed_at', 'started_at'],
        'feeds_items' => ['created_at', 'pub_date'],
        'feeds_sources' => ['created_at', 'last_error_at', 'last_fetched_at', 'updated_at'],
        'feeds_subscriptions' => ['created_at', 'last_sent_at', 'updated_at'],
        'firewall_rules' => ['expires_at'],
        'form_forms' => ['created_at', 'trashed_at', 'updated_at'],
        'form_submission_files' => ['created_at'],
        'form_submissions' => ['consent_at', 'created_at', 'done_at', 'read_at', 'trashed_at', 'updated_at'],
        'kb_entries' => ['expires_at', 'expiry_notified_at', 'review_due_at', 'review_notified_at', 'trashed_at'],
        'link_targets' => ['checked_at', 'created_at', 'first_failed_at', 'ignored_at', 'next_check_at'],
        'link_usages' => ['seen_at'],
        'mail_queue' => ['available_at', 'last_attempt_at', 'locked_at', 'sent_at'],
        'media_usage' => ['updated_at'],
        'newsletter_campaigns' => ['scheduled_at', 'sent_at', 'started_at'],
        'newsletter_sends' => ['clicked_at', 'opened_at', 'sent_at'],
        'newsletter_subscribers' => ['confirmed_at', 'consent_at', 'last_sent_at', 'optin_sent_at', 'unsubscribed_at'],
        'not_found_logs' => ['first_seen_at', 'last_seen_at'],
        'orders' => ['paid_at'],
        'page_revisions' => ['content_updated_at'],
        'pages' => ['content_updated_at', 'expires_at', 'expiry_notified_at', 'planned_at', 'published_at', 'review_due_at', 'review_notified_at', 'trashed_at'],
        'password_resets' => ['expires_at'],
        'post_revisions' => ['content_updated_at', 'published_at'],
        'post_tag_rel' => ['sort_at'],
        'posts' => ['content_updated_at', 'expires_at', 'expiry_notified_at', 'planned_at', 'published_at', 'review_due_at', 'review_notified_at', 'trashed_at'],
        'redirect_rules' => ['last_hit_at'],
        'reusable_block_revisions' => ['created_at'],
        'reusable_blocks' => ['created_at', 'updated_at'],
        'role_content_rules' => ['created_at', 'updated_at'],
        'search_queries' => ['created_at'],
        'site_tables' => ['trashed_at'],
        'translation_sync' => ['synced_at'],
        'trash_media' => ['trashed_at'],
        'trial_uses' => ['closed_at', 'converted_at', 'ends_at', 'reminded_at', 'started_at'],
        'upload_invitations' => ['created_at', 'expires_at', 'revoked_at', 'updated_at'],
        'upload_submissions' => ['created_at', 'handled_at', 'updated_at'],
        'user_identities' => ['last_login_at', 'linked_at'],
        'user_groups' => ['plan_since'],
        'user_subscriptions' => ['access_since', 'cancelled_at', 'end_date', 'next_billing_date', 'paused_at', 'start_date'],
        'view_as_requests' => ['requested_at'],
        'view_as_sessions' => ['ended_at', 'expires_at', 'started_at'],
        'webhook_deliveries' => ['created_at', 'delivered_at', 'next_attempt_at'],
        'webhook_endpoints' => ['created_at', 'updated_at'],
    ];

    /**
     * DATETIME-Spalten, die bleiben, wie sie sind: UTC; Rechnungsdaten, weil sich ein ausgestelltes Belegdatum nicht ändern darf;
     * Messreihen, deren Stunde Teil des Schlüssels ist.
     */
    public const OTHER_COLUMNS = [
        'alert_state' => ['*'],
        'community_*' => ['*'],
        'invoice_sequences' => ['updated_at'],
        'invoices' => ['created_at', 'issued_at', 'restricted_at'],
        'monitoring_trends' => ['captured_at', 'captured_hour', 'cron_last_run_at'],
        'password_history' => ['created_at'],
        'payment_events' => ['processed_at', 'received_at'],
        'user_subscriptions' => ['current_period_end'],
        'users' => ['password_changed_at'],
    ];

    /** Zone aus `config/app.php`, bevor apply() sie ersetzt. */
    private static ?string $serverZone = null;

    private function __construct()
    {
    }

    /** Zu Beginn des Requests (Bootstrap): Zone der Website setzen, vorher bei Bedarf die gespeicherten Zeiten umrechnen. */
    public static function apply(Database $db): void
    {
        $server = self::serverZone();
        try {
            $options = OptionStore::getInstance();
            $configured = trim((string) $options->get(self::OPTION, ''));
            $stored = (string) $options->get(self::APPLIED_OPTION, '');
        } catch (\Throwable) {
            return;
        }
        $zone = self::isValid($configured) ? $configured : $server;
        $applied = self::isValid($stored) ? $stored : $server;
        if ($zone !== $applied) {
            if ($zone !== $configured && $configured !== '') {
                error_log('SiteTimeZone: Die gespeicherte Zeitzone ist unbekannt; es gilt ' . $server . ' aus config/app.php.');
            }
            try {
                self::convertStored($db, $zone);
            } catch (\Throwable $e) {
                // Ohne Umrechnung verschöben sich Termine: Bis sie gelingt, gilt die bisherige Zone.
                error_log('SiteTimeZone: Zeiten nicht auf ' . $zone . ' umgerechnet, es bleibt bei ' . $applied . ': ' . mb_substr($e->getMessage(), 0, 300));
                $zone = $applied;
            }
        }
        if ($zone !== date_default_timezone_get()) {
            date_default_timezone_set($zone);
        }
    }

    public static function isValid(string $zone): bool
    {
        return $zone !== '' && in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true);
    }

    /** Zone aus `config/app.php` (Rückfall). */
    public static function serverZone(): string
    {
        return self::$serverZone ??= date_default_timezone_get();
    }

    /** Zone, in der die DATETIME-Spalten gerade gespeichert sind (frisch gelesen). */
    public static function storedZone(Database $db, bool $lock = false): string
    {
        $stored = (string) $db->get_var(
            "SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name = ?" . ($lock ? ' FOR UPDATE' : ''),
            [self::APPLIED_OPTION]
        );

        return self::isValid($stored) ? $stored : self::serverZone();
    }

    /** Rechnet alle LOCAL_COLUMNS in einer Transaktion um; ein zweiter Request wartet nicht, sondern arbeitet mit der alten Zone. */
    private static function convertStored(Database $db, string $zone): void
    {
        $lock = substr('365cms_tz_' . hash('sha256', DB_NAME . $db->getPrefix()), 0, 60);
        if ((int) $db->get_var('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            throw new \RuntimeException('Umrechnung läuft bereits.');
        }
        $pdo = $db->getPdo();
        try {
            $columns = self::localColumnsInDatabase($db);
            $pdo->beginTransaction();
            $from = self::storedZone($db, true);
            if ($from !== $zone) {
                foreach ($columns as $table => $names) {
                    self::shiftTable($db, $table, $names, $from, $zone);
                }
                $db->execute(
                    "INSERT INTO {$db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 1)
                     ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 1",
                    [self::APPLIED_OPTION, $zone]
                );
            }
            $pdo->commit();
            OptionStore::getInstance()->flush();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            $db->get_var('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /**
     * Vorhandene LOCAL_COLUMNS vom Typ DATETIME. Spalten, die noch TIMESTAMP sind (SchemaV30 steht aus), rechnet die Datenbank um.
     *
     * @return array<string, list<string>>
     */
    private static function localColumnsInDatabase(Database $db): array
    {
        $prefix = $db->getPrefix();
        $found = [];
        foreach ($db->get_results("SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE = 'datetime'") as $row) {
            $found[(string) $row->t][(string) $row->c] = true;
        }
        $columns = [];
        foreach (self::LOCAL_COLUMNS as $table => $names) {
            $present = array_values(array_filter($names, static fn (string $name): bool => isset($found[$prefix . $table][$name])));
            if ($present !== []) {
                $columns[$table] = $present;
            }
        }

        return $columns;
    }

    /**
     * Rechnet Spalten einer Tabelle von einer Zone in die andere um, Sommer- und Winterzeit je Wert. Automatische Zeitstempel
     * (`ON UPDATE`) der Tabelle bleiben unverändert.
     *
     * @param list<string> $columns
     */
    public static function shiftTable(Database $db, string $table, array $columns, string $from, string $to): void
    {
        $name = $db->getPrefix() . $table;
        $select = [];
        foreach ($columns as $column) {
            $select[] = "MIN({$column})";
            $select[] = "MAX({$column})";
        }
        $limits = array_filter((array) $db->getPdo()->query('SELECT ' . implode(', ', $select) . " FROM {$name}")->fetch(\PDO::FETCH_NUM));
        if ($limits === []) {
            return;
        }
        $steps = self::steps($from, $to, (string) min($limits), (string) max($limits));
        if (array_unique(array_column($steps, 1)) === [0]) {
            return;
        }
        $set = [];
        foreach ($columns as $column) {
            $set[] = "{$column} = {$column} + INTERVAL " . self::caseSql($column, $steps) . ' SECOND';
        }
        foreach ($db->get_col("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND EXTRA LIKE '%on update%'", [$name]) as $auto) {
            if (!in_array($auto, $columns, true)) {
                $set[] = "{$auto} = {$auto}";
            }
        }
        $db->getPdo()->exec("UPDATE {$name} SET " . implode(', ', $set));
    }

    /**
     * Abschnitte mit gleicher Verschiebung: Ortszeit in `$from`, bis zu der (ausschließlich) die Sekunden gelten; der letzte
     * Abschnitt hat keine Grenze. Die doppelte Stunde beim Ende der Sommerzeit deutet PHP je nach Zone verschieden; hier gilt dieselbe Deutung.
     *
     * @return list<array{0: string, 1: int}>
     */
    public static function steps(string $from, string $to, string $min, string $max): array
    {
        $utc = new \DateTimeZone('UTC');
        $begin = max(0, (new \DateTimeImmutable($min, $utc))->getTimestamp() - 2 * 86400);
        $end = max($begin, (new \DateTimeImmutable($max, $utc))->getTimestamp() + 2 * 86400);
        $zones = [new \DateTimeZone($from), new \DateTimeZone($to)];
        $changes = [];
        foreach ($zones as $index => $zone) {
            foreach ($zone->getTransitions($begin, $end) ?: [] as $transition) {
                $changes[(int) $transition['ts']][$index] = (int) $transition['offset'];
            }
        }
        ksort($changes);
        $offsets = array_map(static fn (\DateTimeZone $zone): int => $zone->getOffset(new \DateTimeImmutable('@' . $begin)), $zones);
        $steps = [];
        $delta = $offsets[1] - $offsets[0];
        foreach ($changes as $timestamp => $new) {
            $before = $offsets[0];
            $offsets = $new + $offsets;
            $next = $offsets[1] - $offsets[0];
            if ($next !== $delta) {
                $middle = new \DateTimeImmutable(gmdate('Y-m-d H:i:s', $timestamp + intdiv($before + $offsets[0], 2)), $zones[0]);
                $boundary = $middle->getOffset() === $before ? max($before, $offsets[0]) : min($before, $offsets[0]);
                $steps[] = [gmdate('Y-m-d H:i:s', $timestamp + $boundary), $delta];
                $delta = $next;
            }
        }
        $steps[] = ['', $delta];

        return $steps;
    }

    /** @param list<array{0: string, 1: int}> $steps */
    private static function caseSql(string $column, array $steps): string
    {
        $last = array_pop($steps);
        if ($steps === []) {
            return (string) $last[1];
        }
        $sql = 'CASE';
        foreach ($steps as [$until, $seconds]) {
            $sql .= " WHEN {$column} < '{$until}' THEN {$seconds}";
        }

        return $sql . ' ELSE ' . $last[1] . ' END';
    }
}
