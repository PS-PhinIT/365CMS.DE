<?php
declare(strict_types=1);

/**
 * Versionsgeführter Datenbank-Updater für bestehende 365CMS-Installationen.
 *
 * Führt ausschließlich den zentralen, idempotenten Schema-Reparaturpfad aus.
 * Inhalte, Benutzer und Einstellungen werden nicht gelöscht.
 *
 * @package CMSv2\Core
 */

namespace CMS;

use CMS\Ops\JobLock;
use CMS\Ops\JobLockException;

if (!defined('ABSPATH')) {
    exit;
}

final class DatabaseUpdateRunner
{
    private const INSTALLED_VERSION_OPTION = 'installed_cms_version';
    private const INSTALLED_AT_OPTION = 'installed_cms_updated_at';
    private const INSTALLED_SCHEMA_OPTION = 'installed_cms_schema_version';
    private const DATABASE_SCHEMA_OPTION = 'db_schema_version';

    /** Audit 4.3 CLI-06: Bewertung von {@see getStatus()} durch {@see updateState()}. */
    public const STATE_CURRENT = 'current';
    public const STATE_PENDING = 'pending';
    public const STATE_DOWNGRADE = 'downgrade';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array{
     *     installed_version:string,
     *     target_version:string,
     *     installed_schema_version:string,
     *     target_schema_version:string,
     *     version_update_required:bool,
     *     schema_update_required:bool,
    *     downgrade_detected:bool,
    *     schema_downgrade_detected:bool,
    *     schema_integrity_ok:bool,
    *     schema_missing:list<string>
     * }
     */
    public function getStatus(): array
    {
        $installedVersion = $this->readSetting(self::INSTALLED_VERSION_OPTION);
        $installedSchemaVersion = $this->resolveHighestSchemaVersion(
            $this->readSetting(self::DATABASE_SCHEMA_OPTION),
            $this->readSetting(self::INSTALLED_SCHEMA_OPTION)
        );
        $targetVersion = Version::CURRENT;
        $targetSchemaVersion = SchemaManager::SCHEMA_VERSION;
        $coreDowngradeDetected = $installedVersion !== ''
            && version_compare($installedVersion, $targetVersion, '>');
        $schemaDowngradeDetected = $installedSchemaVersion !== ''
            && $this->compareSchemaVersions($installedSchemaVersion, $targetSchemaVersion) > 0;
        $schemaMissing = $schemaDowngradeDetected ? [] : $this->missingSchemaElements();
        $schemaIntegrityOk = !$schemaDowngradeDetected && $schemaMissing === [];

        return [
            'installed_version' => $installedVersion,
            'target_version' => $targetVersion,
            'installed_schema_version' => $installedSchemaVersion,
            'target_schema_version' => $targetSchemaVersion,
            'version_update_required' => $installedVersion === ''
                || version_compare($targetVersion, $installedVersion, '>'),
            'schema_update_required' => !$schemaDowngradeDetected && (
                $installedSchemaVersion === ''
                || $this->compareSchemaVersions($targetSchemaVersion, $installedSchemaVersion) > 0
                || !$schemaIntegrityOk
            ),
            'downgrade_detected' => $coreDowngradeDetected || $schemaDowngradeDetected,
            'schema_downgrade_detected' => $schemaDowngradeDetected,
            'schema_integrity_ok' => $schemaIntegrityOk,
            'schema_missing' => $schemaMissing,
        ];
    }

    /**
     * Audit 4.3 CLI-06 (4.3.3): Bewertung eines Ergebnisses von {@see getStatus()} wie bei `status`, `schema:status`
     * und der Vorprüfung. Ein Downgrade geht vor; ausstehend ist ein Schema- oder Versionsstand hinter dem Code oder
     * ein unvollständiges Schema. Ohne Datenbankzugriff.
     *
     * @param array<string, mixed> $status
     * @return self::STATE_*
     */
    public static function updateState(array $status): string
    {
        if (!empty($status['downgrade_detected'])) {
            return self::STATE_DOWNGRADE;
        }

        return !empty($status['schema_update_required']) || !empty($status['version_update_required'])
            ? self::STATE_PENDING
            : self::STATE_CURRENT;
    }

    /**
     * Installierter Schema-Stand, wenn er hinter `SchemaManager::SCHEMA_VERSION` liegt, sonst null (4.3.0, W3.4).
     * Liest nur die Versions-Einstellungen, ohne die Integritätsprüfung von {@see getStatus()}. Seit 4.3.3 nicht mehr
     * vom Prüfer `schema.pending` genutzt (der liest getStatus(), Audit 4.3 CLI-06). Ohne gespeicherten Stand
     * (Neuinstallation ohne Eintrag) ebenfalls null.
     */
    public function pendingSchemaVersion(): ?string
    {
        $installed = $this->resolveHighestSchemaVersion(
            $this->readSetting(self::DATABASE_SCHEMA_OPTION),
            $this->readSetting(self::INSTALLED_SCHEMA_OPTION)
        );
        if ($installed === '') {
            return null;
        }

        return $this->compareSchemaVersions(SchemaManager::SCHEMA_VERSION, $installed) > 0 ? $installed : null;
    }

    /**
     * `error_code` (seit 4.3.0) nur bei belegter (`lock_active`) oder nicht anlegbarer Sperre (`lock_unavailable`).
     *
     * @return array{success:bool,message:string,before:array<string,mixed>,after:array<string,mixed>,error_code?:string}
     */
    public function run(): array
    {
        $before = $this->getStatus();

        if (!empty($before['downgrade_detected'])) {
            return [
                'success' => false,
                'message' => 'Ein Datenbank-Downgrade wird aus Sicherheitsgründen nicht automatisch ausgeführt.',
                'before' => $before,
                'after' => $before,
            ];
        }

        // 4.3.0: Sperre `schema`, damit Admin, `update.php` und Konsole die Migration nie gleichzeitig ausführen.
        try {
            $lock = JobLock::acquire('schema', 1800, 'schema:' . PHP_SAPI);
        } catch (JobLockException $e) {
            error_log('DatabaseUpdateRunner::run lock unavailable: ' . $this->sanitizeDiagnosticText($e->path()) . ' (' . $e->reason() . ')');

            return [
                'success' => false,
                'error_code' => 'lock_unavailable',
                // Audit 4.3 OPS-01 (4.3.3): Hinweis nennt die Ursache (auch „für alle beschreibbar“).
                'message' => 'Die Sperrdatei für das Datenbank-Update konnte nicht angelegt werden. ' . $e->advice(),
                'before' => $before,
                'after' => $before,
            ];
        }
        if ($lock === null) {
            // Audit 4.3 F7-1 (4.3.3): Die Wiederherstellung hält die Sperre `schema` für ihre ganze Dauer.
            $holder = JobLock::holder('schema');
            $what = str_starts_with((string) ($holder['source'] ?? ''), 'backup:restore') ? 'Eine Wiederherstellung' : 'Ein Datenbank-Update';

            return [
                'success' => false,
                'error_code' => 'lock_active',
                'message' => JobLock::busyMessage('schema', $what),
                'before' => $before,
                'after' => $before,
            ];
        }

        try {
            // repairTables() löscht nur die Schema-Flag-Datei und führt die zentralen,
            // idempotenten CREATE-/ALTER-Migrationen erneut aus. Es löscht keine Daten.
            $failures = $this->db->repairTables();
            if ($failures !== []) {
                // TMP-AP09-4: Ein gescheiterter Migrationsschritt ist ein gescheitertes Update, auch wenn die Integritätsprüfung
                // das betroffene Element nicht kennt. Die Installationsversion bleibt dann unverändert, das Update gilt als ausstehend.
                throw new \RuntimeException('Migrationsschritte fehlgeschlagen (' . count($failures) . '): ' . implode(' | ', array_slice($failures, 0, 5)));
            }
            $missing = $this->missingSchemaElements();
            if ($missing !== []) {
                throw new \RuntimeException('Das Zielschema ist nach der Migration nicht vollständig verfügbar: ' . implode(', ', array_slice($missing, 0, 20)));
            }

            $this->writeSetting(self::INSTALLED_VERSION_OPTION, Version::CURRENT);
            $this->writeSetting(self::INSTALLED_AT_OPTION, date(DATE_ATOM));
            $this->writeSetting(self::INSTALLED_SCHEMA_OPTION, SchemaManager::SCHEMA_VERSION);
            $this->writeSetting(self::DATABASE_SCHEMA_OPTION, SchemaManager::SCHEMA_VERSION);

            $after = $this->getStatus();

            try {
                \CMS\Services\UpdateService::getInstance()->logUpdate(
                    'schema',
                    '365CMS Datenbankschema',
                    Version::CURRENT
                );
            } catch (\Throwable) {
                // Das Schema-Update selbst bleibt erfolgreich, wenn die optionale Historie scheitert.
            }
            // 4.5.0: Standardregeln bis 4.4.6 sperrten auch die öffentlichen CSS- und JS-Dateien unter cache/.
            try {
                if (Services\SEO\RobotsTxt::repairFile()) {
                    $this->audit('seo.robots.repaired', 'robots.txt im Webroot mit den aktuellen Standardregeln neu geschrieben.', [], 'info');
                }
            } catch (\Throwable $e) {
                error_log('DatabaseUpdateRunner::run robots.txt: ' . $e::class);
            }
            // 4.5.1: unveränderte frühere Vorgaben der Landingpage entfernen, einmal je Website. Die Sicherung liegt unter Design → Landingpage.
            try {
                $removed = (int) (new Services\Landing\LandingContentReset(new Services\Landing\LandingRepository($this->db)))->removeLegacyDefaults();
                if ($removed > 0) {
                    $this->audit('landing.legacy.removed', $removed === 1 ? 'Eine alte Vorgabe der Landingpage entfernt.' : $removed . ' alte Vorgaben der Landingpage entfernt.', ['removed' => (string) $removed], 'info');
                }
            } catch (\Throwable $e) {
                // Ohne Marke versucht es das nächste Datenbank-Update erneut; geändert ist bis dahin nichts.
                error_log('DatabaseUpdateRunner::run landing: ' . $this->sanitizeDiagnosticText($e->getMessage()));
            }
            // 4.3.0 (W1.5): Audit für jeden Weg (Admin, update.php, Konsole).
            $this->audit('system.schema.updated', 'Datenbank-Update ausgeführt.', [
                'from_schema' => (string) ($before['installed_schema_version'] ?? ''),
                'to_schema' => SchemaManager::SCHEMA_VERSION,
            ], 'info');
            // 4.3.0 (W3.3): entwarnt den Alarm `schema.failed`.
            try {
                Hooks::doAction('cms_schema_updated', (string) ($before['installed_schema_version'] ?? ''), SchemaManager::SCHEMA_VERSION);
            } catch (\Throwable) {
                // Ein werfender Listener ändert das Ergebnis nicht.
            }

            return [
                'success' => true,
                'message' => 'Datenbankschema und Installationsversion wurden erfolgreich aktualisiert.',
                'before' => $before,
                'after' => $after,
            ];
        } catch (\Throwable $e) {
            error_log('DatabaseUpdateRunner::run failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
            // 4.3.0 (W1.5): Fehlerprotokoll, Audit und Anknüpfung für den Alarm `schema.failed` (nur Klassenname).
            try {
                Logger::instance()->withChannel('schema')->error('Database update failed.', [
                    'exception_class' => $e::class,
                    'detail' => $this->sanitizeDiagnosticText($e->getMessage()),
                ]);
            } catch (\Throwable) {
                // Protokollierung darf das Ergebnis des Datenbank-Updates nicht verändern.
            }
            $this->audit('system.schema.update_failed', 'Datenbank-Update fehlgeschlagen.', ['exception_class' => $e::class], 'critical');
            try {
                Hooks::doAction('cms_schema_update_failed', $e::class);
            } catch (\Throwable) {
                // Ein werfender Listener ändert das Ergebnis nicht.
            }

            return [
                'success' => false,
                'message' => 'Das Datenbank-Update konnte nicht abgeschlossen werden. Bitte die CMS-Logs prüfen.',
                'before' => $before,
                'after' => $this->getStatus(),
            ];
        } finally {
            $lock->release();
        }
    }

    /** @param array<string, string> $metadata */
    private function audit(string $action, string $description, array $metadata, string $severity): void
    {
        try {
            AuditLogger::instance()->log(AuditLogger::CAT_SYSTEM, $action, $description, 'schema', null, $metadata, $severity);
        } catch (\Throwable) {
            // Audit darf das Ergebnis des Datenbank-Updates nicht verändern.
        }
    }

    private function readSetting(string $optionName): string
    {
        if (!$this->db->tableExists($this->db->getPrefix() . 'settings')) {
            return '';
        }

        try {
            return trim((string) $this->db->get_var(
                "SELECT option_value FROM {$this->db->getPrefix()}settings WHERE option_name = ? LIMIT 1",
                [$optionName]
            ));
        } catch (\Throwable) {
            return '';
        }
    }

    private function writeSetting(string $optionName, string $value): void
    {
        $this->db->execute(
            "INSERT INTO {$this->db->getPrefix()}settings (option_name, option_value, autoload)
             VALUES (?, ?, 0)
             ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)",
            [$optionName, $value]
        );
    }

    private function compareSchemaVersions(string $left, string $right): int
    {
        $leftVersion = $this->extractSchemaVersionNumber($left);
        $rightVersion = $this->extractSchemaVersionNumber($right);

        if ($leftVersion !== null && $rightVersion !== null) {
            return $leftVersion <=> $rightVersion;
        }

        return version_compare($left, $right);
    }

    private function extractSchemaVersionNumber(string $version): ?int
    {
        return preg_match('/^v(\d+)$/i', trim($version), $matches) === 1
            ? (int) $matches[1]
            : null;
    }

    private function resolveHighestSchemaVersion(string $databaseSchemaVersion, string $installedSchemaVersion): string
    {
        if ($databaseSchemaVersion === '') {
            return $installedSchemaVersion;
        }
        if ($installedSchemaVersion === '') {
            return $databaseSchemaVersion;
        }

        return $this->compareSchemaVersions($databaseSchemaVersion, $installedSchemaVersion) >= 0
            ? $databaseSchemaVersion
            : $installedSchemaVersion;
    }

    /**
     * DB-410-04: Fehlende Teile des Zielschemas – alle Feature-Tabellen (v25 bis v29), die Pflichtspalten aus
     * SchemaManager::REQUIRED_COLUMNS und `posts.status` als VARCHAR. Bisher prüfte das Update nur `ai_quota_usage`
     * und meldete Erfolg, auch wenn v26-Tabellen fehlten. v27: dazu Kommentar und Kollation der Spalten aus
     * SchemaManager::REQUIRED_COLUMN_DEFINITIONS und die Indizes aus SchemaManager::REQUIRED_INDEXES (Name und Spalten), damit
     * ein gescheiterter Nachtrag der Laufzeitprüfung (die Flag wird trotzdem geschrieben) hier auffällt und das Update ihn nachholt.
     * Drei Abfragen auf information_schema.
     *
     * @return list<string> z. B. `table:webhook_deliveries`, `column:users.password_changed_at`, `index:community_topics.idx_community_topics_solved`
     */
    public function missingSchemaElements(): array
    {
        $prefix = $this->db->getPrefix();
        try {
            $tables = array_map('strval', $this->db->get_col(
                'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?',
                [str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $prefix) . '%']
            ));
            $columns = [];
            $attributes = [];
            foreach ($this->db->get_results(
                'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, COLLATION_NAME, COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('
                . implode(', ', array_fill(0, count(SchemaManager::REQUIRED_COLUMNS), '?')) . ')',
                array_map(static fn (string $table): string => $prefix . $table, array_keys(SchemaManager::REQUIRED_COLUMNS))
            ) as $row) {
                $columns[(string) $row->TABLE_NAME][(string) $row->COLUMN_NAME] = (string) $row->COLUMN_TYPE;
                $attributes[(string) $row->TABLE_NAME][(string) $row->COLUMN_NAME] = ['comment' => (string) $row->COLUMN_COMMENT, 'collation' => (string) $row->COLLATION_NAME];
            }
            $indexes = [];
            foreach ($this->db->get_results(
                'SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('
                . implode(', ', array_fill(0, count(SchemaManager::REQUIRED_INDEXES), '?')) . ') ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX',
                array_map(static fn (string $table): string => $prefix . $table, array_keys(SchemaManager::REQUIRED_INDEXES))
            ) as $row) {
                $indexes[(string) $row->TABLE_NAME][(string) $row->INDEX_NAME][] = strtolower((string) $row->COLUMN_NAME);
            }
        } catch (\Throwable) {
            return ['schema:unreadable'];
        }

        $known = array_flip($tables);
        $missing = [];
        foreach (array_merge(SchemaManager::FEATURE_TABLES, SchemaManager::FEATURE_TABLES_V26, SchemaManager::FEATURE_TABLES_V27, SchemaManager::FEATURE_TABLES_V28, SchemaManager::FEATURE_TABLES_V29, SchemaManager::FEATURE_TABLES_V30, SchemaManager::FEATURE_TABLES_V31, SchemaManager::FEATURE_TABLES_V32, SchemaManager::FEATURE_TABLES_V33, SchemaManager::FEATURE_TABLES_V34, SchemaManager::FEATURE_TABLES_V35, SchemaManager::FEATURE_TABLES_V37, SchemaManager::FEATURE_TABLES_V38, array_keys(SchemaManager::REQUIRED_COLUMNS)) as $table) {
            if (!isset($known[$prefix . $table])) {
                $missing[] = 'table:' . $table;
            }
        }
        foreach (SchemaManager::REQUIRED_COLUMNS as $table => $required) {
            if (!isset($known[$prefix . $table])) {
                continue;
            }
            foreach ($required as $column) {
                if (!isset($columns[$prefix . $table][$column])) {
                    $missing[] = 'column:' . $table . '.' . $column;
                }
            }
        }
        foreach (SchemaManager::REQUIRED_COLUMN_DEFINITIONS as $table => $definitions) {
            foreach ($definitions as $column => $definition) {
                $actual = $attributes[$prefix . $table][$column] ?? null;
                $expected = SchemaManager::columnDefinitionAttributes($definition);
                if ($actual !== null && ($actual['comment'] !== $expected['comment'] || ($expected['collation'] !== null && $actual['collation'] !== $expected['collation']))) {
                    $missing[] = 'column:' . $table . '.' . $column . ' (Kommentar/Kollation)';
                }
            }
        }
        foreach (SchemaManager::REQUIRED_INDEXES as $table => $required) {
            if (!isset($known[$prefix . $table])) {
                continue;
            }
            foreach ($required as $name => $indexColumns) {
                if (($indexes[$prefix . $table][$name] ?? null) !== $indexColumns) {
                    $missing[] = 'index:' . $table . '.' . $name;
                }
            }
        }
        // v29 (4.3.6, PERF-21): Indizes auf den generierten Spalten posts.has_locale_* (SchemaV29::LOCALE_INDEXES), sobald die Spalten
        // existieren (die Laufzeitprüfung legt sie an; im Web-Request entstehen die Indizes nur bei kleinen Tabellen).
        foreach (\CMS\Services\Schema\SchemaV29::LOCALE_INDEXES as $table => $required) {
            foreach ($required as $name => $indexColumns) {
                if (array_diff($indexColumns, array_keys($columns[$prefix . $table] ?? [])) !== []) {
                    continue;
                }
                if (($indexes[$prefix . $table][$name] ?? null) !== $indexColumns) {
                    $missing[] = 'index:' . $table . '.' . $name;
                }
            }
        }
        $statusType = $columns[$prefix . 'posts']['status'] ?? '';
        if ($statusType === '' || SchemaManager::postStatusColumnNeedsWidening($statusType)) {
            $missing[] = 'column:posts.status (VARCHAR(20))';
        }

        // TMP-AP09-4 (Audit 4.2.0, AP-09): Ein Migrationsschritt ist zuletzt gescheitert (MigrationManager::FAILURES_OPTION).
        // Ohne diesen Eintrag galt das Schema als vollständig, wenn das Element des Schritts in keiner Integritätsliste steht.
        if (isset($known[$prefix . 'settings'])) {
            try {
                $failed = json_decode((string) $this->db->get_var(
                    'SELECT option_value FROM ' . $prefix . 'settings WHERE option_name = ?',
                    [MigrationManager::FAILURES_OPTION]
                ), true);
                if (is_array($failed) && !empty($failed['failures'])) {
                    $missing[] = 'migration:' . count((array) $failed['failures']) . ' Schritt(e) fehlgeschlagen';
                }
            } catch (\Throwable) {
                $missing[] = 'schema:unreadable';
            }
        }

        // v27/v28: Die einmaligen Rechte-Schritte (capabilities_v27, capabilities_v28) setzen ihren Marker erst nach dem
        // Eintragen; fehlt er, wiederholt MigrationManager::run(true) den Schritt (INSERT IGNORE, überschreibt nichts). v29: ebenso
        // die Marken der Datenübernahmen (Services\Schema\SchemaV29::MARKERS).
        if (isset($known[$prefix . 'settings'])) {
            try {
                if ((int) $this->db->get_var(
                    'SELECT COUNT(*) FROM ' . $prefix . 'settings WHERE option_name = ?',
                    [\CMS\Services\Community\Support\CommunityCapabilities::MARKER]
                ) === 0) {
                    $missing[] = 'option:' . \CMS\Services\Community\Support\CommunityCapabilities::MARKER;
                }
                if ((int) $this->db->get_var(
                    'SELECT COUNT(*) FROM ' . $prefix . 'settings WHERE option_name = ?',
                    [\CMS\Services\Alerts\AlertSchema::MARKER]
                ) === 0) {
                    $missing[] = 'option:' . \CMS\Services\Alerts\AlertSchema::MARKER;
                }
                // v29 (4.3.6): Datenübernahmen, die der erste Request auf großen Tabellen dem Datenbank-Update überlässt.
                foreach (\CMS\Services\Schema\SchemaV29::pendingMarkers($this->db) as $marker) {
                    $missing[] = 'option:' . $marker;
                }
                // v30 (4.4.0): Veröffentlichungszeiten, die noch TIMESTAMP sind.
                foreach (\CMS\Services\Schema\SchemaV30::pending($this->db) as $column) {
                    $missing[] = 'datetime:' . $column;
                }
                // v37 (4.6.1): Merker der Bereichsregeln und Zugriffsregeln, die nicht zu den Tabellen passen.
                foreach (\CMS\Services\Content\Access\RuleFlags::mismatches($this->db) as $flag) {
                    $missing[] = 'option:' . $flag;
                }
            } catch (\Throwable) {
                $missing[] = 'schema:unreadable';
            }
        }

        return array_values(array_unique($missing));
    }

    private function sanitizeDiagnosticText(string $value): string
    {
        $value = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '');

        return function_exists('mb_substr') ? mb_substr($value, 0, 500, 'UTF-8') : substr($value, 0, 500);
    }
}
