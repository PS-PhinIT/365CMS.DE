<?php
/**
 * MigrationManager – inkrementelle Spalten-Migrationen (H-10)
 *
 * Verantwortlich für:
 * - Hinzufügen fehlender Spalten / Indizes zu bestehenden Tabellen (ALTER TABLE)
 * - Öffentliche repairTables()-Methode (Website-Zustand → Diagnose (Datenbank))
 * - Audit 4.3 F7-2 (4.3.3): Migration und Reparatur nur unter der Betriebssperre `schema` ({@see runUnderSchemaLock()}),
 *   dieselbe wie Datenbank-Update und Wiederherstellung. Belegt: Die automatische Migration beim Start überspringt,
 *   die Reparatur meldet „läuft bereits“. `CMS_SCHEMA_BOOTSTRAP_LOCK` = false (config/app.php) schaltet die Sperre nur
 *   für die automatische Migration ab (Verhalten bis 4.3.2).
 * - 4.3.4 (Audit 4.3 Rest, NEW-UM-01): {@see acquireSchemaLockForAction()} für Admin-Aktionen und Dienste, die Tabellen
 *   ändern oder neu aufbauen (OPTIMIZE/REPAIR TABLE in Diagnose, Performance, SystemService und StatusService).
 *
 * Ausgelagert aus Database.php, um die God-Klasse aufzuteilen.
 *
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS;

use CMS\Ops\JobLock;
use CMS\Ops\JobLockException;
use PDOException;

if (!defined('ABSPATH')) {
    exit;
}

class MigrationManager
{
    private Database $db;
    private string $prefix;
    /** @var list<string> Unerwartete Fehler des letzten run() (gekürzt), siehe failures() */
    private array $failures = [];

    /**
     * Aktuelle Schema-Version – erhöhen wenn neue Migrations hinzukommen.
     * Wird in cms_settings (option_name = 'db_schema_version') gespeichert.
     */
    public const SCHEMA_VERSION = 'v38'; // Release 4.6.2, zeitversetzte Freigabe, Pause und Testphase (siehe SchemaManager::SCHEMA_VERSION)

    /** Option mit den Fehlern des letzten Migrationslaufs (JSON), siehe failures(). */
    public const FAILURES_OPTION = 'db_migration_failures';

    /** Audit 4.3 F7-2: Betriebssperre für Schemaänderungen (wie DatabaseUpdateRunner) und ihr Ablauf. */
    public const LOCK_NAME = 'schema';
    public const LOCK_TTL_SECONDS = 1800;
    /** Konstante, die mit false die Sperre der automatischen Migration abschaltet (Verhalten bis 4.3.2). */
    public const BOOTSTRAP_LOCK_CONSTANT = 'CMS_SCHEMA_BOOTSTRAP_LOCK';

    public function __construct(Database $db)
    {
        $this->db     = $db;
        $this->prefix = $db->getPrefix();
    }

    /**
     * Vollständige DB-Reparatur:
     * - Flag löschen → createTables() wird erneut ausgeführt
     * - Migrations laufen sowieso durch createTables → hier nur repairTables-Wrapper
     *
     * @return list<string> unerwartete Fehler der erzwungenen Migrationen (leer = alle Schritte ohne Fehler)
     */
    public function repairTables(): array
    {
        // Audit 4.3 F7-2 (4.3.3): unter der Sperre schema; hält sie dieser Prozess schon (Datenbank-Update, Diagnose),
        // läuft die Reparatur direkt. Belegt: Meldung statt paralleler Reparatur.
        $this->failures = [];
        $ran = self::runUnderSchemaLock(fn () => $this->repairTablesLocked(), 'repair:' . PHP_SAPI, false);
        if (!$ran) {
            return [JobLock::busyMessage(self::LOCK_NAME, 'Ein Datenbank-Update')];
        }

        return $this->failures;
    }

    /**
     * Führt `$work` unter der Sperre `schema` aus (Audit 4.3 F7-2). true = gelaufen, false = Sperre belegt (nichts
     * getan, kein Log). Hält dieser Prozess die Sperre schon ({@see JobLock::isHeldHere()}), läuft `$work` direkt. Ist die
     * Sperrdatei nicht anlegbar, läuft `$work` ohne Sperre wie bis 4.3.2 (Verfügbarkeit vor Ausschluss) und schreibt eine
     * Zeile ins PHP-Fehlerprotokoll. `$automatic` (Start-Migration): `CMS_SCHEMA_BOOTSTRAP_LOCK` = false lässt die Sperre
     * weg; Reparatur und Diagnose sperren immer.
     *
     * @param callable(): mixed $work
     */
    public static function runUnderSchemaLock(callable $work, string $source, bool $automatic = true): bool
    {
        if (JobLock::isHeldHere(self::LOCK_NAME)
            || ($automatic && defined(self::BOOTSTRAP_LOCK_CONSTANT) && constant(self::BOOTSTRAP_LOCK_CONSTANT) === false)) {
            $work();

            return true;
        }
        try {
            $lock = JobLock::acquire(self::LOCK_NAME, self::LOCK_TTL_SECONDS, $source);
        } catch (JobLockException $e) {
            error_log('MigrationManager: Sperre schema nicht anlegbar (' . $e->reason() . '), Migration ohne Sperre: ' . $e->path());
            $work();

            return true;
        }
        if ($lock === null) {
            return false;
        }
        try {
            $work();
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * Sperre `schema` für eine Admin-Aktion oder einen Dienst (4.3.4, aus SystemInfoModule::acquireSchemaLock() verlegt).
     * Nicht blockierend: belegt → `lock_active` mit „läuft bereits seit …“ (ohne Log), nicht anlegbar → `lock_unavailable`
     * mit Hinweis; `$onUnavailable` erhält dann die Ausnahme für das eigene Protokoll (sonst eine Zeile ins PHP-Fehlerprotokoll).
     * Der Aufrufer gibt die Sperre in `finally` frei. Hält dieser Prozess `schema` schon ({@see JobLock::isHeldHere()}),
     * meldet acquire() sie als belegt: Aufrufer unter einer gehaltenen Sperre fragen vorher isHeldHere().
     *
     * @param string $source   Quelle für die Anzeige („läuft bereits“), z. B. `admin:performance-optimize`
     * @param string $activity Was die Sperre üblicherweise hält, für die Meldung (z. B. „Ein Datenbank-Update“)
     * @param (callable(JobLockException): void)|null $onUnavailable
     * @return JobLock|array{success: false, error: string, error_code: string}
     */
    public static function acquireSchemaLockForAction(string $source, string $activity = 'Ein Datenbank-Update oder eine Tabellenwartung', ?callable $onUnavailable = null): JobLock|array
    {
        try {
            $lock = JobLock::acquire(self::LOCK_NAME, self::LOCK_TTL_SECONDS, $source);
        } catch (JobLockException $e) {
            if ($onUnavailable !== null) {
                $onUnavailable($e);
            } else {
                error_log('MigrationManager: Sperre schema nicht anlegbar (' . $e->reason() . ') für ' . $source . ': ' . $e->path());
            }

            return [
                'success' => false,
                'error' => 'Die Sperrdatei für Schemaänderungen konnte nicht angelegt werden. ' . $e->advice(),
                'error_code' => JobLockException::CODE,
            ];
        }

        return $lock ?? [
            'success' => false,
            'error' => JobLock::busyMessage(self::LOCK_NAME, $activity),
            'error_code' => 'lock_active',
        ];
    }

    /** Reparatur unter der Sperre schema: Flag löschen, Tabellen anlegen, Migrationen erzwingen. */
    private function repairTablesLocked(): void
    {
        $schemaManager = new SchemaManager($this->db);

        if (method_exists($schemaManager, 'clearFlag')) {
            $schemaManager->clearFlag();
        } elseif (method_exists($schemaManager, 'getFlagFile')) {
            $flagFile = $schemaManager->getFlagFile();
            if (is_string($flagFile) && $flagFile !== '' && file_exists($flagFile)) {
                @unlink($flagFile);
            }
        }

        $schemaManager->createTables();

        // DB-410-05: Die ausdrückliche Reparatur (Datenbank-Update, Diagnose) führt die idempotenten Migrationen auch
        // bei bereits gespeicherter Zielversion aus – sonst ergänzt sie Spalten, die nur hier angelegt werden
        // (z. B. login_attempts.action, mail_queue.locked_at), nie wieder.
        $this->run(true);
    }

    /**
     * Audit 4.2.0 (AP-09, TMP-AP09-4): Fehler des letzten run(), die nicht zu den erwarteten Meldungen idempotenter
     * Schritte gehören (Spalte/Index/Tabelle existiert bereits usw.). Sie werden zusätzlich in der Option
     * FAILURES_OPTION festgehalten, bis ein fehlerfreier Lauf sie löscht; DatabaseUpdateRunner meldet das Schema so lange
     * als unvollständig.
     *
     * @return list<string>
     */
    public function failures(): array
    {
        return $this->failures;
    }

    /**
     * Führt alle inkrementellen Migrations-SQLs aus.
     * Idempotent: PDOException für bereits vorhandene Spalten / Duplikat-Keys werden ignoriert.
     * Versionsprüfung: läuft nur einmal bis SCHEMA_VERSION erreicht ist (1 DB-Query auf
     * normalen Requests statt vieler ALTER TABLE Statements). `$force` (nur repairTables()) läuft auch bei
     * gespeicherter Zielversion.
     */
    public function run(bool $force = false): void
    {
        $this->failures = [];
        if (!$this->isPending($force)) {
            return;
        }
        // Audit 4.3 F7-2 (4.3.3): nur unter der Sperre schema; belegt (Datenbank-Update, Wiederherstellung, anderer
        // Request) überspringt die Start-Migration, eine erzwungene meldet es über failures(). Unter der Sperre erneut
        // prüfen: Der vorige Halter kann gerade fertig geworden sein.
        $ran = self::runUnderSchemaLock(function () use ($force): void {
            if ($this->isPending($force, false)) {
                $this->migrate($force);
            }
        }, ($force ? 'repair:' : 'bootstrap:') . PHP_SAPI, !$force);
        if (!$ran && $force) {
            $this->failures = [JobLock::busyMessage(self::LOCK_NAME, 'Ein Datenbank-Update')];
        }
    }

    /** Steht eine Migration an? Ein SELECT, ohne Sperre. */
    private function isPending(bool $force, bool $log = true): bool
    {
        $currentVersion = $this->getCurrentVersion();
        if ($currentVersion !== '' && preg_match('/^v\d+$/i', $currentVersion) !== 1) {
            if ($log) {
                error_log('MigrationManager: Unbekannte Schema-Version wird nicht automatisch überschrieben: ' . $currentVersion);
            }

            return false;
        }
        // Höhere bekannte Schema-Marker dürfen bei älterem Code niemals überschrieben werden; gleicher Stand nur bei
        // ausdrücklicher Reparatur ($force).
        $comparison = $this->compareSchemaVersions($currentVersion, self::SCHEMA_VERSION);
        if ($comparison > 0 || ($comparison === 0 && !$force)) {
            return false;
        }

        return true;
    }

    /**
     * Die Migrationsschritte selbst (unter der Sperre schema). `$explicit` (Datenbank-Update, Reparatur): auch Indexaufbau und
     * Datenübernahmen von v29 auf großen Tabellen, ohne Zeitlimit; sonst (erster Request nach dem Update) nur bei kleinen Tabellen.
     */
    private function migrate(bool $explicit = false): void
    {
        $p   = $this->prefix;
        $pdo = $this->db->getPdo();
        $charset = defined('DB_CHARSET') ? (string) DB_CHARSET : 'utf8mb4';

        $migrations = [
            "CREATE TABLE IF NOT EXISTS `{$p}passkey_credentials` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT UNSIGNED NOT NULL,
                `credential_id` VARCHAR(512) NOT NULL,
                `public_key` TEXT NOT NULL,
                `sign_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `aaguid` VARCHAR(64) DEFAULT NULL,
                `attestation_fmt` VARCHAR(32) DEFAULT NULL,
                `name` VARCHAR(128) DEFAULT '',
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `last_used_at` TIMESTAMP NULL DEFAULT NULL,
                INDEX `idx_user` (`user_id`),
                UNIQUE INDEX `idx_cred_id` (`credential_id`(255))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `{$p}mail_log` (
                `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `recipient` VARCHAR(255) NOT NULL,
                `subject` VARCHAR(255) NOT NULL,
                `status` ENUM('sent','failed') NOT NULL DEFAULT 'sent',
                `transport` VARCHAR(50) NOT NULL DEFAULT 'smtp',
                `provider` VARCHAR(50) NOT NULL DEFAULT 'default',
                `message_id` VARCHAR(255) DEFAULT NULL,
                `error_message` TEXT DEFAULT NULL,
                `meta` LONGTEXT,
                `source` VARCHAR(100) NOT NULL DEFAULT 'system',
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_status` (`status`),
                INDEX `idx_recipient` (`recipient`),
                INDEX `idx_created_at` (`created_at`),
                INDEX `idx_source` (`source`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `{$p}mail_queue` (
                `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `recipient` VARCHAR(255) NOT NULL,
                `subject` VARCHAR(255) NOT NULL,
                `body` LONGTEXT,
                `headers` LONGTEXT,
                `content_type` VARCHAR(20) NOT NULL DEFAULT 'html',
                `source` VARCHAR(100) NOT NULL DEFAULT 'system',
                `status` ENUM('pending','processing','sent','failed') NOT NULL DEFAULT 'pending',
                `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
                `max_attempts` INT UNSIGNED NOT NULL DEFAULT 5,
                `available_at` DATETIME DEFAULT NULL,
                `sent_at` DATETIME DEFAULT NULL,
                `locked_at` DATETIME DEFAULT NULL,
                `last_attempt_at` DATETIME DEFAULT NULL,
                `attachment_path` VARCHAR(500) DEFAULT NULL,
                `attachment_name` VARCHAR(255) DEFAULT NULL,
                `attachment_mime` VARCHAR(150) DEFAULT NULL,
                `error_category` VARCHAR(50) DEFAULT NULL,
                `last_error` TEXT DEFAULT NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX `idx_status` (`status`),
                INDEX `idx_status_available` (`status`, `available_at`),
                INDEX `idx_available_at` (`available_at`),
                INDEX `idx_locked_at` (`locked_at`),
                INDEX `idx_error_category` (`error_category`),
                INDEX `idx_created_at` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "ALTER TABLE `{$p}mail_queue` ADD COLUMN `content_type` VARCHAR(20) NOT NULL DEFAULT 'html' AFTER `headers`",
            "ALTER TABLE `{$p}mail_queue` ADD COLUMN `source` VARCHAR(100) NOT NULL DEFAULT 'system' AFTER `content_type`",
            "ALTER TABLE `{$p}mail_queue` ADD COLUMN `max_attempts` INT UNSIGNED NOT NULL DEFAULT 5 AFTER `attempts`",
            "ALTER TABLE `{$p}mail_queue` ADD COLUMN `locked_at` DATETIME DEFAULT NULL AFTER `sent_at`",
            "ALTER TABLE `{$p}mail_queue` ADD COLUMN `last_attempt_at` DATETIME DEFAULT NULL AFTER `locked_at`",
            "ALTER TABLE `{$p}mail_queue` ADD COLUMN `attachment_path` VARCHAR(500) DEFAULT NULL AFTER `last_attempt_at`",
            "ALTER TABLE `{$p}mail_queue` ADD COLUMN `attachment_name` VARCHAR(255) DEFAULT NULL AFTER `attachment_path`",
            "ALTER TABLE `{$p}mail_queue` ADD COLUMN `attachment_mime` VARCHAR(150) DEFAULT NULL AFTER `attachment_name`",
            "ALTER TABLE `{$p}mail_queue` ADD COLUMN `error_category` VARCHAR(50) DEFAULT NULL AFTER `attachment_mime`",
            "ALTER TABLE `{$p}mail_queue` ADD INDEX `idx_status_available` (`status`, `available_at`)",
            "ALTER TABLE `{$p}mail_queue` ADD INDEX `idx_locked_at` (`locked_at`)",
            "ALTER TABLE `{$p}mail_queue` ADD INDEX `idx_error_category` (`error_category`)",
            // RBAC: member_dashboard_access on roles
            "ALTER TABLE `{$p}roles` ADD COLUMN `member_dashboard_access` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Zugriff auf Member-Dashboard' AFTER `capabilities`",
            // RBAC: sort_order on roles
            "ALTER TABLE `{$p}roles` ADD COLUMN `sort_order` INT NOT NULL DEFAULT 0 AFTER `member_dashboard_access`",
            // Groups: role_id on user_groups
            "ALTER TABLE `{$p}user_groups` ADD COLUMN `role_id` INT UNSIGNED NULL COMMENT 'Verknüpfte RBAC-Rolle' AFTER `description`",
            // H-05: action-Feld für DB-basiertes Rate-Limiting (Schema v5)
            "ALTER TABLE `{$p}login_attempts` ADD COLUMN `action` VARCHAR(30) NOT NULL DEFAULT 'login' AFTER `ip_address`",
            "ALTER TABLE `{$p}login_attempts` ADD INDEX `idx_ip_action` (`ip_address`, `action`)",
            "ALTER TABLE `{$p}login_attempts` ADD INDEX `idx_action` (`action`)",
            // H-05: veraltete success-Spalte entfernen (falls aus alter Installation vorhanden)
            "ALTER TABLE `{$p}login_attempts` DROP COLUMN `success`",
            "ALTER TABLE `{$p}login_attempts` DROP INDEX `idx_success`",
            // H-02: UNIQUE-Key auf user_meta(user_id, meta_key) für ON DUPLICATE KEY UPDATE (Schema v6)
            "ALTER TABLE `{$p}user_meta` ADD UNIQUE KEY `uq_user_meta` (`user_id`, `meta_key`)",
            // H-02: User-Display-Name bei alten Tabellen (falls fehlend)
            "ALTER TABLE `{$p}users` ADD COLUMN `display_name` VARCHAR(100) NOT NULL AFTER `password`",
            // H-01: Audit-Log Action-Spalte (Fix für fehlende Spalte bei Update von alter Version)
            "ALTER TABLE `{$p}audit_log` ADD COLUMN `action` VARCHAR(100) NOT NULL DEFAULT 'unknown' AFTER `category`",
            "ALTER TABLE `{$p}audit_log` ADD INDEX `idx_action` (`action`)",
            // v12: published_at für Alt-Datensätze nachziehen – seit v29 (4.3.6) als Stapel-Schritt in Services\Schema\SchemaV29
            // (Marke schema_v29_published_at, `updated_at` bleibt, große Tabellen nur im Datenbank-Update).
            // v13: Notification-Center liest pro User chronologisch absteigend.
            "ALTER TABLE `{$p}notifications` ADD INDEX `idx_user_created` (`user_id`, `created_at`)",
            // v23: Sprachspalten wurden bisher nur von PostsModule::ensureColumns() (Admin) ergänzt –
            // Blog und API brachen auf frischen Installationen mit "Unknown column 'title_en'" ab.
            "ALTER TABLE `{$p}posts` ADD COLUMN `title_en` VARCHAR(255) DEFAULT NULL AFTER `title`",
            "ALTER TABLE `{$p}posts` ADD COLUMN `content_en` LONGTEXT DEFAULT NULL AFTER `content`",
            "ALTER TABLE `{$p}posts` ADD COLUMN `excerpt_en` TEXT DEFAULT NULL AFTER `excerpt`",
            // v23: Blog-, Archiv- und Feed-Listen filtern auf status und sortieren nach published_at.
            "ALTER TABLE `{$p}posts` ADD INDEX `idx_status_published` (`status`, `published_at`)",
            // v23: idx_key doppelte den UNIQUE-Index auf option_name und kostete nur Schreibzeit.
            "ALTER TABLE `{$p}settings` DROP INDEX `idx_key`",
            // v24: Revisionen im Beitragseditor (PostRevisionService). Erfasst werden zusätzlich
            // Revisionstyp (manual/autosave/restore/baseline; Bestandszeilen = legacy), der auslösende
            // Benutzer, Beitragsbild und Meta-Felder sowie ein Fingerabdruck gegen Duplikate.
            "ALTER TABLE `{$p}post_revisions` ADD COLUMN `revision_type` VARCHAR(20) NOT NULL DEFAULT 'legacy'",
            "ALTER TABLE `{$p}post_revisions` ADD COLUMN `created_by` INT UNSIGNED DEFAULT NULL",
            "ALTER TABLE `{$p}post_revisions` ADD COLUMN `featured_image` VARCHAR(500) DEFAULT NULL",
            "ALTER TABLE `{$p}post_revisions` ADD COLUMN `meta_title` VARCHAR(255) DEFAULT NULL",
            "ALTER TABLE `{$p}post_revisions` ADD COLUMN `meta_description` TEXT DEFAULT NULL",
            "ALTER TABLE `{$p}post_revisions` ADD COLUMN `fingerprint` CHAR(40) DEFAULT NULL",
            // v25: eigene Admin-Sidebar-Layouts (AdminMenu\LayoutRepository) und lange Admin-Aufgaben
            // (BatchJobService). Die Definitionen stammen aus SchemaManager, damit Neuinstallation, Update
            // und Laufzeitprüfung dieselben Tabellen anlegen.
            SchemaManager::getSchemaQueries($p, $charset)['admin_menu_layouts'],
            SchemaManager::getSchemaQueries($p, $charset)['batch_jobs'],
            // v25: Papierkorb (TrashProvider) für Seiten, Beiträge und Hub-Sites. Seiten und Beiträge
            // merken sich den vorherigen Status; Hub-Sites (site_tables) haben keinen, dort markiert
            // trashed_at den Papierkorb.
            "ALTER TABLE `{$p}posts` ADD COLUMN `previous_status` VARCHAR(20) DEFAULT NULL",
            "ALTER TABLE `{$p}posts` ADD COLUMN `trash_slug` VARCHAR(255) DEFAULT NULL",
            "ALTER TABLE `{$p}posts` ADD COLUMN `trash_slug_en` VARCHAR(255) DEFAULT NULL",
            "ALTER TABLE `{$p}posts` ADD COLUMN `trashed_at` DATETIME DEFAULT NULL",
            "ALTER TABLE `{$p}posts` ADD COLUMN `trashed_by` INT UNSIGNED DEFAULT NULL",
            "ALTER TABLE `{$p}posts` ADD INDEX `idx_trashed_at` (`trashed_at`)",
            "ALTER TABLE `{$p}pages` ADD COLUMN `previous_status` VARCHAR(20) DEFAULT NULL",
            "ALTER TABLE `{$p}pages` ADD COLUMN `trash_slug` VARCHAR(200) DEFAULT NULL",
            "ALTER TABLE `{$p}pages` ADD COLUMN `trash_slug_en` VARCHAR(200) DEFAULT NULL",
            "ALTER TABLE `{$p}pages` ADD COLUMN `trashed_at` DATETIME DEFAULT NULL",
            "ALTER TABLE `{$p}pages` ADD COLUMN `trashed_by` INT UNSIGNED DEFAULT NULL",
            "ALTER TABLE `{$p}pages` ADD INDEX `idx_trashed_at` (`trashed_at`)",
            "ALTER TABLE `{$p}site_tables` ADD COLUMN `trashed_at` DATETIME DEFAULT NULL",
            "ALTER TABLE `{$p}site_tables` ADD COLUMN `trashed_by` INT UNSIGNED DEFAULT NULL",
            "ALTER TABLE `{$p}site_tables` ADD INDEX `idx_trashed_at` (`trashed_at`)",
            // v25: Redaktionskalender – „Geplantes Datum“ für Entwürfe (rein redaktionell, veröffentlicht nichts).
            "ALTER TABLE `{$p}posts` ADD COLUMN `planned_at` DATETIME DEFAULT NULL",
            "ALTER TABLE `{$p}posts` ADD INDEX `idx_planned_at` (`planned_at`)",
            "ALTER TABLE `{$p}pages` ADD COLUMN `planned_at` DATETIME DEFAULT NULL",
            "ALTER TABLE `{$p}pages` ADD INDEX `idx_planned_at` (`planned_at`)",
            // v25: Auslöser einer Seitenrevision (Übersicht „Letzte Änderungen“).
            "ALTER TABLE `{$p}page_revisions` ADD COLUMN `created_by` INT UNSIGNED DEFAULT NULL",
            // v26 (4.1.0): Passwort-Alter für die konfigurierbare Richtlinie und das User-Verification-Flag
            // der Passkeys (zählt beim MFA-Zwang nur mit UV). Bestandswerte bleiben NULL.
            "ALTER TABLE `{$p}users` ADD COLUMN `password_changed_at` DATETIME NULL DEFAULT NULL",
            "ALTER TABLE `{$p}passkey_credentials` ADD COLUMN `user_verified` TINYINT(1) NULL DEFAULT NULL",
        ];

        // v26 (4.1.0, Bereich 3c): Ablauf- und Prüfdaten für Beiträge, Seiten und Wissensdatenbank.
        foreach (['posts' => ['status', 'idx_expires', 'idx_review_due'], 'pages' => ['status', 'idx_expires', 'idx_review_due'], 'kb_entries' => ['is_active', 'idx_kb_expires', 'idx_kb_review_due']] as $table => [$liveColumn, $expiresIndex, $reviewIndex]) {
            foreach (['expires_at', 'review_due_at', 'expiry_notified_at', 'review_notified_at'] as $column) {
                $migrations[] = "ALTER TABLE `{$p}{$table}` ADD COLUMN `{$column}` DATETIME DEFAULT NULL";
            }
            $migrations[] = "ALTER TABLE `{$p}{$table}` ADD INDEX `{$expiresIndex}` (`{$liveColumn}`, `expires_at`)";
            $migrations[] = "ALTER TABLE `{$p}{$table}` ADD INDEX `{$reviewIndex}` (`review_due_at`)";
        }
        // v26 (4.1.0, Bereich 5a): Zahlungsanbieter an Bestellungen und Abos.
        array_push(
            $migrations,
            "ALTER TABLE `{$p}orders` ADD COLUMN `provider` VARCHAR(20) DEFAULT NULL",
            "ALTER TABLE `{$p}orders` ADD COLUMN `provider_checkout_id` VARCHAR(255) DEFAULT NULL",
            "ALTER TABLE `{$p}orders` ADD COLUMN `paid_at` DATETIME DEFAULT NULL",
            "ALTER TABLE `{$p}orders` ADD INDEX `idx_provider_checkout` (`provider`, `provider_checkout_id`)",
            "ALTER TABLE `{$p}user_subscriptions` ADD COLUMN `provider` VARCHAR(20) DEFAULT NULL",
            "ALTER TABLE `{$p}user_subscriptions` ADD COLUMN `provider_subscription_id` VARCHAR(255) DEFAULT NULL",
            "ALTER TABLE `{$p}user_subscriptions` ADD COLUMN `current_period_end` DATETIME DEFAULT NULL",
            "ALTER TABLE `{$p}user_subscriptions` ADD INDEX `idx_provider_sub` (`provider`, `provider_subscription_id`)"
        );

        // v27 (4.2.0, Community): Bündelung von Benachrichtigungen („3 neue Antworten in …“) braucht einen Gruppenschlüssel
        // und einen Zähler an der Core-Tabelle notifications. Bestandszeilen: kein Schlüssel, Zähler 1. Definition wie im CREATE
        // (mit Kommentar) und in ensureFeatureSchema(); group_key mit ausdrücklicher Kollation, weil ADD COLUMN sonst die der
        // Tabelle erbt (aus 4.0.0 die Standardkollation des Servers, z. B. utf8mb4_general_ci). Ohne AFTER: die Spalten hängen an (wie die v26-Spalten von orders).
        array_push(
            $migrations,
            "ALTER TABLE `{$p}notifications` ADD COLUMN `group_key` VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Bündelung gleichartiger Hinweise, z. B. community:topic:12'",
            "ALTER TABLE `{$p}notifications` ADD COLUMN `event_count` INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Anzahl gebündelter Ereignisse'",
            "ALTER TABLE `{$p}notifications` ADD INDEX `idx_user_group` (`user_id`, `group_key`, `is_read`)"
        );

        // v29 (4.3.6, nur hinzufügend): Sortierspalte der Schlagwort-Zuordnungen, angehängt wie im CREATE (auf MySQL 8 und MariaDB
        // ab 10.3 ohne Tabellenumbau). `spam_blacklist` aus der Laufzeitanlage von AntispamModule kann ohne eindeutigen Schlüssel
        // bestehen (Altbestand mit Duplikaten): exakte Duplikate (gleicher Typ und Wert) entfernen, dann den Schlüssel anlegen.
        array_push(
            $migrations,
            "ALTER TABLE `{$p}post_tag_rel` ADD COLUMN `sort_at` DATETIME DEFAULT NULL",
            "DELETE b FROM `{$p}spam_blacklist` b INNER JOIN `{$p}spam_blacklist` a ON a.`type` = b.`type` AND a.`value` = b.`value` AND a.`id` < b.`id`",
            "ALTER TABLE `{$p}spam_blacklist` ADD UNIQUE KEY `uniq_type_value` (`type`, `value`)",
        );

        // v25: Tabellen der in den Core übernommenen Funktionen (Formulare, Downloads, Feed-Aggregator) –
        // dieselben Definitionen wie bei der Neuinstallation, in Abhängigkeitsreihenfolge. v26 ergänzt die Tabellen von
        // 4.1.0, v27 die 28 Tabellen des Community-Moduls (4.2.0), v28 die Tabelle `alert_state` (4.3.0), v29 `spam_blacklist`
        // und `monitoring_trends` (4.3.6).
        $schemaQueries = SchemaManager::getSchemaQueries($p, $charset);
        foreach (array_merge(SchemaManager::FEATURE_TABLES, SchemaManager::FEATURE_TABLES_V26, SchemaManager::FEATURE_TABLES_V27, SchemaManager::FEATURE_TABLES_V28, SchemaManager::FEATURE_TABLES_V29, SchemaManager::FEATURE_TABLES_V30, SchemaManager::FEATURE_TABLES_V31, SchemaManager::FEATURE_TABLES_V32, SchemaManager::FEATURE_TABLES_V33, SchemaManager::FEATURE_TABLES_V34, SchemaManager::FEATURE_TABLES_V35, SchemaManager::FEATURE_TABLES_V37, SchemaManager::FEATURE_TABLES_V38) as $featureTable) {
            if (isset($schemaQueries[$featureTable])) {
                $migrations[] = $schemaQueries[$featureTable];
            }
        }

        // v30 (4.4.0): Werte der eigenen Felder, am Tabellenende (kein Umbau großer Tabellen).
        foreach (SchemaManager::CUSTOM_FIELD_VALUE_TABLES as $valueTable) {
            $migrations[] = "ALTER TABLE `{$p}{$valueTable}` ADD COLUMN `custom_fields_json` LONGTEXT DEFAULT NULL";
        }

        foreach ($migrations as $sql) {
            try {
                $pdo->exec($sql);
            } catch (PDOException $e) {
                $msg = $e->getMessage();
                // Ignorierte Errors: Spalte/Key existiert bereits, Tabelle existiert noch nicht,
                // Spalte existiert nicht (DROP auf nicht vorhandene Spalte), Check constraint
                if (
                    !str_contains($msg, 'Duplicate column') &&
                    !str_contains($msg, 'Duplicate key name') &&
                    !str_contains($msg, 'already exists') &&
                    !str_contains($msg, "doesn't exist") &&
                    !str_contains($msg, 'Multiple definition') &&
                    !str_contains($msg, "Can't DROP") &&
                    !str_contains($msg, 'check that column/key exists')
                ) {
                    error_log('MigrationManager: ' . $msg);
                    $this->failures[] = mb_substr(trim((string) preg_replace('/\s+/', ' ', $msg)), 0, 300);
                }
            }
        }

        // v26 (capabilities_v26): posts.publish/pages.publish werden ab 4.1.0 geprüft – Rollen, die bisher
        // veröffentlichen durften, behalten das Recht. Die übrigen neuen Rechte (security.sso, backups.offsite,
        // webhooks.manage, payments.manage, invoices.view) hat nur „admin“ (alle Rechte); anderen Rollen werden sie
        // bewusst nicht automatisch erteilt. Ausnahme: `blocks.reusable` gehört zu den Standardrechten von „editor“
        // (`cms_get_default_role_definitions()`); die Standardrechte ergänzen die gespeicherte Matrix, ein Eintrag in
        // `role_permissions` ist dafür nicht nötig (ein ausdrücklicher Entzug mit granted = 0 bleibt wirksam).
        try {
            if (function_exists('cms_ensure_role_permissions_table')) {
                cms_ensure_role_permissions_table($this->db);
            } else {
                // update.php lädt includes/functions nicht: Tabelle selbst anlegen (sonst scheitert dieser Schritt leise).
                \CMS\Services\Community\Support\CommunityCapabilities::ensurePermissionsTable($this->db);
            }
            \CMS\Services\Content\ContentWorkflow::migrateCapabilities($this->db);
        } catch (\Throwable $e) {
            error_log('MigrationManager: capabilities_v26: ' . $e->getMessage());
        }

        // v27 (capabilities_v27): Rechte `community.*` für die Standardrollen und die neue Rolle „moderator“. Einmalig
        // (Marker `capabilities_v27` in settings), vorhandene Einträge in role_permissions werden nie überschrieben, ein
        // ausdrücklicher Entzug (granted = 0) bleibt also wirksam. Schlägt der Schritt fehl, fehlt der Marker: Das
        // Datenbank-Update meldet ihn (DatabaseUpdateRunner::missingSchemaElements) und wiederholt den Schritt über
        // run(true). Nur die übergebene Verbindung nutzen (DB-410-02).
        try {
            \CMS\Services\Community\Support\CommunityCapabilities::migrate($this->db);
        } catch (\Throwable $e) {
            error_log('MigrationManager: capabilities_v27: ' . $e->getMessage());
        }

        // v28 (capabilities_v28): Recht `manage_alerts` für „admin“ und Übernahme von `security_alerts.last_sent` in
        // `alert_state` (entwarnte Zeilen mit dem Zeitpunkt der letzten Sicherheitsmail, damit der Cooldown weiter gilt).
        // Einmalig und ohne Überschreiben wie capabilities_v27; ein fehlender Marker fällt im Datenbank-Update auf.
        try {
            \CMS\Services\Alerts\AlertSchema::migrate($this->db);
        } catch (\Throwable $e) {
            error_log('MigrationManager: capabilities_v28: ' . $e->getMessage());
        }

        // v29 (4.3.6): Indizes für Autorenarchiv, Kommentarliste und Tag-Archiv sowie die Datenübernahmen (published_at,
        // Legacy-Schlagwörter, sort_at, Besucherschlüssel statt Sitzungskennung). Beim ersten Request nach dem Update nur für
        // kleine Tabellen; sonst bleiben Index bzw. Marke offen, die Integritätsprüfung meldet sie, und das Datenbank-Update
        // ($explicit) holt sie nach. Ein Fehler zählt als gescheiterter Schritt (FAILURES_OPTION), ein Aufschub nicht.
        try {
            $v29 = \CMS\Services\Schema\SchemaV29::ensureIndexes($this->db, $explicit) + \CMS\Services\Schema\SchemaV29::migrate($this->db, $explicit);
            foreach ($v29 as $element => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log('MigrationManager: schema_v29 ' . $element . ': ' . substr($outcome, 8));
                    $this->failures[] = 'schema_v29 ' . $element . ': ' . substr($outcome, 8);
                }
            }
        } catch (\Throwable $e) {
            error_log('MigrationManager: schema_v29: ' . $e->getMessage());
            $this->failures[] = 'schema_v29: ' . mb_substr($e->getMessage(), 0, 300);
        }

        // v30 (4.4.0, V44-05): Veröffentlichungszeiten als DATETIME, mit denselben Regeln für große Tabellen und Fehler wie v29.
        try {
            foreach (\CMS\Services\Schema\SchemaV30::migrate($this->db, $explicit) as $column => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log('MigrationManager: schema_v30 ' . $column . ': ' . substr($outcome, 8));
                    $this->failures[] = 'schema_v30 ' . $column . ': ' . substr($outcome, 8);
                }
            }
        } catch (\Throwable $e) {
            error_log('MigrationManager: schema_v30: ' . $e->getMessage());
            $this->failures[] = 'schema_v30: ' . mb_substr($e->getMessage(), 0, 300);
        }

        // v31 (4.5.0): Quelle an den Revisionstabellen, Sprache und Arbeitsfassung an den Vorschau-Links; Regeln wie bei v29.
        try {
            foreach (\CMS\Services\Schema\SchemaV31::migrate($this->db, $explicit) as $column => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log('MigrationManager: schema_v31 ' . $column . ': ' . substr($outcome, 8));
                    $this->failures[] = 'schema_v31 ' . $column . ': ' . substr($outcome, 8);
                }
            }
        } catch (\Throwable $e) {
            error_log('MigrationManager: schema_v31: ' . $e->getMessage());
            $this->failures[] = 'schema_v31: ' . mb_substr($e->getMessage(), 0, 300);
        }

        // v32 (4.5.1): nur Spalten, die einer vorhandenen Tabelle fehlen; die Tabellen selbst legt die Liste oben an.
        try {
            foreach (\CMS\Services\Schema\SchemaV32::migrate($this->db, $explicit) as $column => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log('MigrationManager: schema_v32 ' . $column . ': ' . substr($outcome, 8));
                    $this->failures[] = 'schema_v32 ' . $column . ': ' . substr($outcome, 8);
                }
            }
        } catch (\Throwable $e) {
            error_log('MigrationManager: schema_v32: ' . $e->getMessage());
            $this->failures[] = 'schema_v32: ' . mb_substr($e->getMessage(), 0, 300);
        }

        // v33 (4.5.2): ebenso nur Spalten, die einer vorhandenen Tabelle fehlen.
        try {
            foreach (\CMS\Services\Schema\SchemaV33::migrate($this->db, $explicit) as $column => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log('MigrationManager: schema_v33 ' . $column . ': ' . substr($outcome, 8));
                    $this->failures[] = 'schema_v33 ' . $column . ': ' . substr($outcome, 8);
                }
            }
        } catch (\Throwable $e) {
            error_log('MigrationManager: schema_v33: ' . $e->getMessage());
            $this->failures[] = 'schema_v33: ' . mb_substr($e->getMessage(), 0, 300);
        }

        // v34 (4.5.3): Bildtexte und Bildquelle am Download, Bild einer Kategorie; dazu wie v33.
        try {
            foreach (\CMS\Services\Schema\SchemaV34::migrate($this->db, $explicit) as $column => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log('MigrationManager: schema_v34 ' . $column . ': ' . substr($outcome, 8));
                    $this->failures[] = 'schema_v34 ' . $column . ': ' . substr($outcome, 8);
                }
            }
        } catch (\Throwable $e) {
            error_log('MigrationManager: schema_v34: ' . $e->getMessage());
            $this->failures[] = 'schema_v34: ' . mb_substr($e->getMessage(), 0, 300);
        }

        // v35 (4.5.4): wie v33, dazu Reste gelöschter Konten und Inhalte nach dem Einspielen einer älteren Sicherung.
        try {
            foreach (\CMS\Services\Schema\SchemaV35::migrate($this->db, $explicit) as $column => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log('MigrationManager: schema_v35 ' . $column . ': ' . substr($outcome, 8));
                    $this->failures[] = 'schema_v35 ' . $column . ': ' . substr($outcome, 8);
                }
            }
        } catch (\Throwable $e) {
            error_log('MigrationManager: schema_v35: ' . $e->getMessage());
            $this->failures[] = 'schema_v35: ' . mb_substr($e->getMessage(), 0, 300);
        }

        // v36 (4.6.0): Format, Regelstand und XML-Datei der E-Rechnung an invoices, dazu der Index der Rechnungsliste.
        try {
            foreach (\CMS\Services\Schema\SchemaV36::migrate($this->db, $explicit) as $element => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log('MigrationManager: schema_v36 ' . $element . ': ' . substr($outcome, 8));
                    $this->failures[] = 'schema_v36 ' . $element . ': ' . substr($outcome, 8);
                }
            }
        } catch (\Throwable $e) {
            error_log('MigrationManager: schema_v36: ' . $e->getMessage());
            $this->failures[] = 'schema_v36: ' . mb_substr($e->getMessage(), 0, 300);
        }

        // 4.6.1 (B46-05): Seiten mit Termin in der Zukunft für die Vorprüfung merken, solange der alte Stand noch in den Einstellungen steht.
        try {
            \CMS\Ops\ScheduledPages::remember($this->db, $this->getCurrentVersion());
        } catch (\Throwable $e) {
            error_log('MigrationManager: scheduled_pages: ' . $e->getMessage());
        }

        // v37 (4.6.1): access_rule_id an den Inhalten, Reste nach dem Einspielen einer älteren Sicherung, Merker der Regeln.
        try {
            foreach (\CMS\Services\Schema\SchemaV37::migrate($this->db, $explicit) as $element => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log('MigrationManager: schema_v37 ' . $element . ': ' . substr($outcome, 8));
                    $this->failures[] = 'schema_v37 ' . $element . ': ' . substr($outcome, 8);
                }
            }
        } catch (\Throwable $e) {
            error_log('MigrationManager: schema_v37: ' . $e->getMessage());
            $this->failures[] = 'schema_v37: ' . mb_substr($e->getMessage(), 0, 300);
        }

        // v38 (4.6.2): Zeitangabe an den Inhalten, Beginn und Pause der Abos, Testtage; Testphasen ohne Konto nach einer älteren Sicherung.
        try {
            foreach (\CMS\Services\Schema\SchemaV38::migrate($this->db, $explicit) as $element => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log('MigrationManager: schema_v38 ' . $element . ': ' . substr($outcome, 8));
                    $this->failures[] = 'schema_v38 ' . $element . ': ' . substr($outcome, 8);
                }
            }
        } catch (\Throwable $e) {
            error_log('MigrationManager: schema_v38: ' . $e->getMessage());
            $this->failures[] = 'schema_v38: ' . mb_substr($e->getMessage(), 0, 300);
        }

        // Version persistieren. Sie wird auch nach einem gescheiterten Schritt geschrieben, sonst liefe der ganze Durchlauf
        // bei jedem Request erneut (Bootstrap ruft run() je Request auf). TMP-AP09-4: Bisher fiel ein gescheiterter Schritt
        // ohne Eintrag in den Integritätslisten (DatabaseUpdateRunner::missingSchemaElements) danach nicht mehr auf, und das
        // Datenbank-Update meldete Erfolg. Die Fehler stehen deshalb in FAILURES_OPTION, bis ein fehlerfreier Lauf sie löscht.
        $this->saveVersion(self::SCHEMA_VERSION);
        $this->saveFailures();
    }

    private function saveFailures(): void
    {
        try {
            $pdo = $this->db->getPdo();
            if ($this->failures === []) {
                $pdo->prepare("DELETE FROM `{$this->prefix}settings` WHERE option_name = ?")->execute([self::FAILURES_OPTION]);

                return;
            }
            $value = (string) json_encode([
                'schema' => self::SCHEMA_VERSION,
                'at' => date('Y-m-d H:i:s'),
                'failures' => array_slice(array_values(array_unique($this->failures)), 0, 20),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $pdo->prepare(
                "INSERT INTO `{$this->prefix}settings` (option_name, option_value, autoload) VALUES (?, ?, 0)
                 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)"
            )->execute([self::FAILURES_OPTION, $value]);
        } catch (\Throwable $e) {
            error_log('MigrationManager: Fehlerliste konnte nicht gespeichert werden: ' . $e->getMessage());
        }
    }

    /**
     * Liest die aktuelle Schema-Version aus der Settings-Tabelle.
     */
    private function getCurrentVersion(): string
    {
        try {
            $stmt = $this->db->getPdo()->prepare(
                "SELECT option_value FROM `{$this->prefix}settings` WHERE option_name = 'db_schema_version' LIMIT 1"
            );
            $stmt->execute();
            return (string)($stmt->fetchColumn() ?: '');
        } catch (\Throwable) {
            return ''; // Settings-Tabelle existiert noch nicht → Migration muss laufen
        }
    }

    /**
     * Speichert die Schema-Version in der Settings-Tabelle.
     */
    private function saveVersion(string $version): void
    {
        try {
            $this->db->getPdo()->exec(
                "INSERT INTO `{$this->prefix}settings` (option_name, option_value, autoload)
                 VALUES ('db_schema_version', " . $this->db->getPdo()->quote($version) . ", 0)
                 ON DUPLICATE KEY UPDATE option_value = " . $this->db->getPdo()->quote($version)
            );
        } catch (\Throwable) {
            // Nicht kritisch – beim nächsten Request wird erneut versucht
        }
    }

    private function compareSchemaVersions(string $left, string $right): int
    {
        $leftNumber = preg_match('/^v(\d+)$/i', trim($left), $leftMatches) === 1 ? (int) $leftMatches[1] : null;
        $rightNumber = preg_match('/^v(\d+)$/i', trim($right), $rightMatches) === 1 ? (int) $rightMatches[1] : null;

        if ($leftNumber !== null && $rightNumber !== null) {
            return $leftNumber <=> $rightNumber;
        }

        return $left === $right ? 0 : -1;
    }

}
