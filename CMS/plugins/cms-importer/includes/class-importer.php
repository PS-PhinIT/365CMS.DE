<?php
/**
 * CMS WordPress Importer – Kern-Logik & Datenbankzugriff
 *
 * Verantwortlich für:
 * - DB-Tabellen anlegen (create_tables)
 * - Posts importieren (import_as_post)
 * - Pages importieren (import_as_page)
 * - Bilder herunterladen (download_post_images)
 * - Import-Log schreiben
 * - Markdown-Bericht für unbekannte Meta-Felder erstellen
 *
 * @package CMS_Importer
 * @since   1.0.0
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

// CMS_Importer_DB wird von PHP beim Kompilieren dieser Datei vorab deklariert
// (Early Binding) und darf daher hier nicht geprüft werden – sonst würde
// CMS_Importer_Service nie geladen.
if (
    defined('CMS_IMPORTER_SERVICE_CLASSES_LOADED')
    || class_exists('CMS_Importer_Service', false)
) {
    return;
}

define('CMS_IMPORTER_SERVICE_CLASSES_LOADED', true);

require_once __DIR__ . '/trait-importer-reporting.php';
require_once __DIR__ . '/trait-importer-preview.php';
require_once __DIR__ . '/trait-importer-content.php';
require_once __DIR__ . '/trait-importer-targets.php';

// ── Datenbankschicht ──────────────────────────────────────────────────────────

/**
 * Kapselt die DB-Initialisierung des Importers.
 */
class CMS_Importer_DB
{
    /**
     * Schemastand der Plugin-Tabellen (Audit 4.3.6 AIHUB-03). Bei jeder Änderung an create_tables() oder den ensure_*-Schritten
     * erhöhen: ensure_schema() führt die DDL dann einmal aus und speichert den Stand in der Option SCHEMA_OPTION.
     */
    public const SCHEMA_VERSION = 2;

    /** Option (Tabelle `settings`, autoload) mit dem zuletzt angelegten Schemastand. */
    public const SCHEMA_OPTION = 'cms_importer_db_version';

    /**
     * Legt Tabellen und Spalten nur an, wenn der gespeicherte Schemastand nicht SCHEMA_VERSION ist (Audit 4.3.6 AIHUB-03).
     * Läuft bei cms_init in jeder Anfrage: Der Stand kommt aus dem Options-Cache (autoload), im Normalfall also ohne eigene
     * Abfrage und ohne CREATE TABLE oder SHOW COLUMNS. Ein Plugin-Update mit höherem SCHEMA_VERSION migriert beim nächsten Aufruf.
     */
    public static function ensure_schema(): void
    {
        if (!class_exists('CMS\Database')) {
            return;
        }
        if (self::stored_schema_version() === (string) self::SCHEMA_VERSION) {
            return;
        }

        self::create_tables();
    }

    /** Gespeicherter Schemastand oder null (noch nie angelegt, vor 365CMS 4.3.6). */
    public static function stored_schema_version(): ?string
    {
        try {
            if (class_exists('CMS\Services\OptionStore')) {
                return \CMS\Services\OptionStore::getInstance()->get(self::SCHEMA_OPTION);
            }
            $db = CMS\Database::instance();
            $value = $db->get_var('SELECT option_value FROM ' . $db->getPrefix() . 'settings WHERE option_name = ? LIMIT 1', [self::SCHEMA_OPTION]);

            return $value !== null && $value !== false ? (string) $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Erstellt die benötigten Tabellen, falls noch nicht vorhanden, ergänzt fehlende Spalten und speichert danach den
     * Schemastand (SCHEMA_OPTION). Aufruf bei Aktivierung und über ensure_schema(); legt außerdem uploads/import/ an.
     */
    public static function create_tables(): void
    {
        if (!class_exists('CMS\Database')) {
            return;
        }

        $db = CMS\Database::instance();
        $p  = $db->getPrefix();

        // Import-Log: eine Zeile pro Import-Run
        $db->query("
            CREATE TABLE IF NOT EXISTS {$p}import_log (
                id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                filename          VARCHAR(255) NOT NULL,
                import_type       ENUM('posts','pages','mixed','other') DEFAULT 'mixed',
                total             INT UNSIGNED DEFAULT 0,
                imported          INT UNSIGNED DEFAULT 0,
                skipped           INT UNSIGNED DEFAULT 0,
                errors            INT UNSIGNED DEFAULT 0,
                images_downloaded INT UNSIGNED DEFAULT 0,
                position          INT UNSIGNED NOT NULL DEFAULT 0,
                items             INT UNSIGNED NOT NULL DEFAULT 0,
                meta_report_path  VARCHAR(500),
                state_json        LONGTEXT NULL,
                started_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                finished_at       TIMESTAMP NULL,
                user_id           INT UNSIGNED NULL,
                INDEX idx_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Importierte Meta-Felder (nicht auf CMS-Felder gemappte Keys)
        $db->query("
            CREATE TABLE IF NOT EXISTS {$p}import_meta (
                id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                log_id      INT UNSIGNED NOT NULL,
                source_id   VARCHAR(50)  NOT NULL COMMENT 'wp_post_id aus WXR',
                post_title  VARCHAR(255),
                post_type   VARCHAR(50),
                meta_key    VARCHAR(255) NOT NULL,
                meta_value  LONGTEXT,
                INDEX idx_log (log_id),
                INDEX idx_key (meta_key(100))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->query("
            CREATE TABLE IF NOT EXISTS {$p}import_items (
                id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                log_id           INT UNSIGNED DEFAULT NULL,
                source_type      VARCHAR(50) NOT NULL,
                source_wp_id     BIGINT UNSIGNED DEFAULT NULL,
                source_reference VARCHAR(191) DEFAULT NULL,
                source_slug      VARCHAR(255) DEFAULT NULL,
                source_url       VARCHAR(500) DEFAULT NULL,
                target_type      VARCHAR(50) NOT NULL,
                target_id        BIGINT UNSIGNED DEFAULT NULL,
                target_created   TINYINT(1) NOT NULL DEFAULT 1,
                target_slug      VARCHAR(255) DEFAULT NULL,
                target_url       VARCHAR(500) DEFAULT NULL,
                created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_log (log_id),
                INDEX idx_source_wp (source_type, source_wp_id),
                INDEX idx_source_ref (source_type, source_reference),
                INDEX idx_target (target_type, target_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $complete = self::ensure_import_item_columns($db, $p);
        $complete = self::ensure_import_log_step_columns($db, $p) && $complete;
        $complete = self::ensure_post_author_display_name_column($db, $p) && $complete;
        $complete = self::clear_source_canonicals($db, $p) && $complete;
        if ($complete) {
            self::store_schema_version($db, $p);
        }

        // Upload-Ordner für Import-Dateien anlegen
        if (defined('UPLOAD_PATH')) {
            $import_dir = rtrim(UPLOAD_PATH, '/') . '/import/';
            if (!is_dir($import_dir)) {
                mkdir($import_dir, 0755, true);
            }
        }
    }

    private static function ensure_import_item_columns(\CMS\Database $db, string $p): bool
    {
        try {
            $targetCreated = $db->query("SHOW COLUMNS FROM {$p}import_items LIKE 'target_created'");
            if ($targetCreated instanceof \PDOStatement && !$targetCreated->fetch()) {
                $db->query("ALTER TABLE {$p}import_items ADD COLUMN target_created TINYINT(1) NOT NULL DEFAULT 1 AFTER target_id");
            }
        } catch (\Throwable $e) {
            error_log('CMS_Importer_DB::ensure_import_item_columns() warning: ' . $e->getMessage());

            return false;
        }

        return true;
    }

    /** Schrittweiser Import (4.3.0, W4.1): Position, Anzahl und Zustand im selben Import-Log. */
    private static function ensure_import_log_step_columns(\CMS\Database $db, string $p): bool
    {
        try {
            $state = $db->query("SHOW COLUMNS FROM {$p}import_log LIKE 'state_json'");
            if ($state instanceof \PDOStatement && !$state->fetch()) {
                $db->query("ALTER TABLE {$p}import_log ADD COLUMN position INT UNSIGNED NOT NULL DEFAULT 0 AFTER images_downloaded,"
                    . " ADD COLUMN items INT UNSIGNED NOT NULL DEFAULT 0 AFTER position, ADD COLUMN state_json LONGTEXT NULL AFTER meta_report_path");
            }
        } catch (\Throwable $e) {
            error_log('CMS_Importer_DB::ensure_import_log_step_columns() warning: ' . $e->getMessage());

            return false;
        }

        return true;
    }

    private static function ensure_post_author_display_name_column(\CMS\Database $db, string $p): bool
    {
        try {
            $authorDisplay = $db->query("SHOW COLUMNS FROM {$p}posts LIKE 'author_display_name'");
            if ($authorDisplay instanceof \PDOStatement && !$authorDisplay->fetch()) {
                $db->query("ALTER TABLE {$p}posts ADD COLUMN author_display_name VARCHAR(150) DEFAULT NULL AFTER author_id");
            }
        } catch (\Throwable $e) {
            error_log('CMS_Importer_DB::ensure_post_author_display_name_column() warning: ' . $e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Stand 2 (3.2.4): Bis 3.2.3 bekam jeder Eintrag ohne Canonical seine alte WordPress-Adresse als Canonical und fehlte damit
     * in der Sitemap. Geleert wird nur, was genau dieser Adresse entspricht; ausdrücklich gesetzte andere Canonicals bleiben.
     */
    private static function clear_source_canonicals(\CMS\Database $db, string $p): bool
    {
        if ((int) (self::stored_schema_version() ?? 0) >= 2 || !$db->tableExists($p . 'seo_meta')) {
            return true;
        }
        try {
            $cleared = (int) ($db->execute(
                "UPDATE {$p}seo_meta m
                 INNER JOIN {$p}import_items i ON i.target_type = " . self::comparable('m.content_type') . " AND i.target_id = m.content_id AND i.target_created = 1
                 SET m.canonical_url = NULL
                 WHERE i.target_type IN ('post', 'page') AND i.source_url <> '' AND " . self::comparable('m.canonical_url') . ' = i.source_url'
            )?->rowCount() ?? 0);
            if ($cleared > 0) {
                if (class_exists('CMS\\CacheManager')) {
                    \CMS\CacheManager::instance()->clear();
                }
                if (class_exists('CMS\\Services\\SEOService')) {
                    \CMS\Services\SEOService::getInstance()->invalidateSavedSitemaps();
                }
            }
        } catch (\Throwable $e) {
            error_log('CMS_Importer_DB::clear_source_canonicals() warning: ' . $e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Spalte einer Core-Tabelle zum Vergleich mit den Importtabellen (utf8mb4_unicode_ci). Nach einem Umzug zwischen MySQL 8 und
     * MariaDB können Core-Tabellen eine andere Sortierfolge haben; ohne Angabe bricht der Vergleich mit Fehler 1267 ab.
     */
    public static function comparable(string $column): string
    {
        return "CONVERT({$column} USING utf8mb4) COLLATE utf8mb4_unicode_ci";
    }

    private static function store_schema_version(\CMS\Database $db, string $p): void
    {
        try {
            $db->execute(
                "INSERT INTO {$p}settings (option_name, option_value, autoload) VALUES (?, ?, 1)
                 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 1",
                [self::SCHEMA_OPTION, (string) self::SCHEMA_VERSION]
            );
        } catch (\Throwable $e) {
            error_log('CMS_Importer_DB::store_schema_version() warning: ' . $e->getMessage());
        }
    }
}

// ── Haupt-Importer ────────────────────────────────────────────────────────────

/**
 * Führt den eigentlichen Import durch.
 */
class CMS_Importer_Service
{
    use CMS_Importer_Service_Reporting_Trait;
    use CMS_Importer_Service_Preview_Trait;
    use CMS_Importer_Service_Content_Trait;
    use CMS_Importer_Service_Targets_Trait;

    /** Adressen der bisher importierten WordPress-Websites (Tabelle `settings`). */
    public const SOURCES_OPTION = 'cms_importer_sources';

    /** Vom Import geschriebene SEO-Einstellungen: Name => ['old' => Wert davor oder null, 'new' => Hash des importierten Werts]. */
    public const SEO_BACKUP_OPTION = 'cms_importer_seo_backup';

    private const REASON_OTHER_SOURCE = 'Slug bereits durch eine andere WordPress-Website belegt';

    /** Status-Mapping WP → CMS */
    private const STATUS_MAP = [
        'publish'   => 'published',
        'published' => 'published',
        'draft'     => 'draft',
        'pending'   => 'draft',
        'future'    => 'draft',
        'private'   => 'draft',
        'trash'     => 'trash',
    ];

    private int    $log_id            = 0;
    private int    $total             = 0;
    private int    $imported          = 0;
    private int    $skipped           = 0;
    private int    $errors            = 0;
    private int    $images_downloaded = 0;
    /** Release-Prüfung 4.1.0 (PERF-410-47): Bilder, die wegen Zeitbudget oder gestörtem Host entfernt blieben. */
    private int    $images_deferred = 0;
    private float  $image_budget_started = 0.0;
    /** @var array<string, int> Fehlschläge je Host */
    private array  $image_host_failures = [];
    private int    $comments_total    = 0;
    private int    $comments_imported = 0;
    private int    $comments_skipped  = 0;
    private int    $settings_imported = 0;
    private array  $unknown_meta      = [];
    /** @var array<string, true> Meta-Keys aller Schritte (Zahl im Ergebnis, auch ohne Bericht) */
    private array  $meta_keys_seen    = [];
    private array  $skip_reasons      = [];
    private string $filename          = '';
    private array  $options           = [];
    private array  $attachment_lookup = [];
    private array  $attachment_by_url = [];
    private array  $table_reference_map = [];
    private array  $import_breakdown  = [
        'settings' => 0,
        'posts'  => 0,
        'pages'  => 0,
        'tables' => 0,
        'redirects' => 0,
        'comments' => 0,
        'others' => 0,
    ];
    private ?\CMS\Services\SEO\SeoMetaRepository $seoRepository = null;
    /** Standard-Zeitbudget eines Schritts (4.3.0, W4.1): deutlich unter den üblichen 60 s eines Proxys. */
    public const STEP_SECONDS = 20.0;
    private ?\Closure $clock = null;
    /** Weiche Grenze des laufenden Schritts (kein neuer Eintrag danach); 0 = keine. */
    private float $step_deadline = 0.0;
    /** Harte Grenze des laufenden Schritts (Bilder bleiben danach extern verlinkt); 0 = keine. */
    private float $hard_deadline = 0.0;

    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Importiert eine geparste WXR-Datei in einem Aufruf (alle Schritte nacheinander, ohne Zeitbudget).
     * Die Admin-Oberfläche nutzt seit 4.3.0 `start()` und `step()`, damit keine Anfrage hinter einem Proxy-Timeout endet.
     *
     * @param  array  $parsed    Ergebnis von CMS_Importer_XML_Parser::parse()
     * @param  string $filename  Originaler Dateiname (für Log)
     * @param  int    $user_id   Benutzer-ID die den Import auslöst
     * @param  array  $options   Import-Optionen (skip_duplicates, import_drafts, ...)
     * @return array  Zusammenfassung des Import-Runs
     */
    public function import(array $parsed, string $filename, int $user_id = 0, array $options = []): array
    {
        $started = $this->start($parsed, '', $filename, $user_id, $options);
        if (!empty($started['error'])) {
            return $started;
        }
        do {
            $result = $this->step($parsed, (int) $started['log_id'], 0.0);
        } while (empty($result['done']) && empty($result['error']));

        return $result;
    }

    /**
     * Legt den Import-Log mit Zustand an (Position 0) und importiert noch nichts (4.3.0, W4.1, PERF-410-49).
     *
     * @param string $file_path Pfad der Importdatei; jeder Schritt liest sie erneut
     * @return array{log_id: int, total: int, position: int, done: bool}|array{error: string}
     */
    public function start(array $parsed, string $file_path, string $filename, int $user_id = 0, array $options = []): array
    {
        if (!class_exists('CMS\Database')) {
            return ['error' => 'CMS\\Database nicht verfügbar'];
        }

        $this->filename = $filename;
        $this->options  = $this->normalize_import_options($options);
        $this->reset_counters();

        $db = CMS\Database::instance();
        $p  = $db->getPrefix();
        $this->log_id = $this->create_log_entry($db, $p, $filename, $user_id);
        if ($this->log_id === 0) {
            return ['error' => 'Import-Log konnte nicht angelegt werden.'];
        }

        $items = count($this->import_queue($parsed));
        $state = [
            'version'  => 1,
            'file'     => $file_path,
            'filename' => $filename,
            'user_id'  => $user_id,
            'options'  => $this->options,
            'items'    => $items,
            'position' => 0,
            'counters' => $this->export_counters(),
        ];
        $this->save_step_state($db, $p, $state);

        return ['log_id' => $this->log_id, 'total' => $items, 'position' => 0, 'done' => false];
    }

    /** Sperre einer Bereinigung im Importer (Audit 4.3.6 AIHUB-06); Schritte warten, solange sie gehalten wird. */
    public const CLEANUP_LOCK = 'cms-importer-cleanup';

    /**
     * Beendet offene Imports, die schon Einträge verarbeitet haben (Audit 4.3.6 AIHUB-06). Aufruf nur nach einer Bereinigung
     * und unter der Sperre CLEANUP_LOCK: Dann läuft kein Schritt (die Bereinigung wurde sonst abgelehnt), und neue Schritte
     * warten, bis die Markierung steht. Ein unterbrochener oder pausierter Import hätte sonst mit seinem gespeicherten Stand
     * weitergemacht, etwa mit Verweisen [site-table id=…] auf gelöschte Tabellen. Der Zustand erhält ein Ergebnis mit
     * Fehlermeldung (`aborted`), das jeder weitere Schritt zurückgibt; `finished_at` bleibt leer. Imports an Position 0
     * haben noch nichts importiert und laufen normal weiter.
     *
     * @return list<int> IDs der beendeten Imports
     */
    public function abort_open_imports(): array
    {
        if (!class_exists('CMS\Database')) {
            return [];
        }
        $db = CMS\Database::instance();
        $p  = $db->getPrefix();
        try {
            $rows = $db->get_results(
                "SELECT id, state_json FROM {$p}import_log WHERE finished_at IS NULL AND position > 0 AND state_json IS NOT NULL ORDER BY id"
            ) ?: [];
        } catch (\Throwable) {
            return []; // Tabelle oder Spalten fehlen: kein schrittweiser Import offen
        }

        $aborted = [];
        foreach ($rows as $row) {
            $id = (int) ($row->id ?? 0);
            $state = json_decode((string) ($row->state_json ?? ''), true);
            if ($id <= 0 || !is_array($state) || isset($state['result'])) {
                continue;
            }
            $state['result'] = [
                'error'   => self::aborted_message($id),
                'aborted' => 'cleanup',
                'log_id'  => $id,
            ];
            $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false) {
                continue;
            }
            $db->execute("UPDATE {$p}import_log SET state_json = ? WHERE id = ? AND finished_at IS NULL", [$json, $id]);
            $aborted[] = $id;
        }

        return $aborted;
    }

    /** Meldung für einen nach einer Bereinigung beendeten Import (Audit 4.3.6 AIHUB-06). */
    public static function aborted_message(int $log_id): string
    {
        return 'Import ' . $log_id . ' kann nach einer Bereinigung im Importer nicht fortgesetzt werden, weil bereits importierte '
            . 'Inhalte, Tabellen oder Zuordnungen gelöscht sein können. Bitte den Import neu starten.';
    }

    /** Wurde der Import (Zeile aus import_log mit state_json) nach einer Bereinigung beendet? */
    public static function is_aborted_log(object $log): bool
    {
        $raw = (string) ($log->state_json ?? '');
        if ($raw === '' || !str_contains($raw, '"aborted"')) {
            return false;
        }
        $state = json_decode($raw, true);

        return is_array($state) && is_array($state['result'] ?? null) && !empty($state['result']['aborted']);
    }

    /**
     * Ein Schritt: importiert ab der gespeicherten Position, bis `$seconds` verbraucht sind (mindestens einen Eintrag),
     * und speichert Position und Zähler nach jedem Eintrag im selben Import-Log. Nach dem letzten Eintrag folgen
     * Meta-Bericht und Abschluss; ein abgeschlossener Import liefert sein Ergebnis erneut.
     *
     * @param array|\Closure $parsed Ergebnis von CMS_Importer_XML_Parser::parse() oder ein Lader `fn(array $state): array`, den der
     *                              Schritt erst unter der Sperre und nur für einen offenen Import aufruft (Audit 4.3.6 AIHUB-07);
     *                              liefert er `['error' => …]` oder `['errors' => [...]]`, endet der Schritt mit dieser Meldung
     * @param float|null $seconds Zeitbudget; null = `step_seconds()`, 0 = ohne Grenze
     * @return array<string, mixed> Fortschritt (`done` false, `log_id`, `position`, `total`, Zähler) oder das Ergebnis (`done` true)
     */
    public function step(array|\Closure $parsed, int $log_id, ?float $seconds = null): array
    {
        if (!class_exists('CMS\Database')) {
            return ['error' => 'CMS\\Database nicht verfügbar'];
        }
        $db = CMS\Database::instance();
        $p  = $db->getPrefix();

        // Zwei Schritte desselben Imports (Doppelklick, zweiter Tab) dürfen nicht gleichzeitig laufen.
        $lock = null;
        if (class_exists('CMS\\Ops\\JobLock')) {
            try {
                $lock = \CMS\Ops\JobLock::acquire('cms-importer-' . $log_id, 600, 'cms-importer');
            } catch (\CMS\Ops\JobLockException $e) {
                // Audit 4.3 OPS-01 (365CMS 4.3.3): Sperrdatei nicht anlegbar (etwa für alle beschreibbares Sperrverzeichnis)
                // ergibt eine Fehlermeldung statt eines unbehandelten Fehlers im AJAX-Schritt.
                return ['error' => trim('Sperrdatei für den Import nicht anlegbar. ' . (method_exists($e, 'advice') ? $e->advice() : '')), 'log_id' => $log_id];
            }
            if ($lock === null) {
                return ['error' => 'Ein Schritt dieses Imports läuft bereits.', 'busy' => true, 'log_id' => $log_id];
            }
        }

        try {
            // Audit 4.3.6 AIHUB-06: Während einer Bereinigung im Importer (Sperre CLEANUP_LOCK) wartet der Schritt; die
            // Oberfläche sendet ihn nach „busy“ erneut.
            if ($lock !== null && \CMS\Ops\JobLock::isHeld(self::CLEANUP_LOCK)) {
                return ['error' => 'Eine Bereinigung im Importer läuft gerade; der Import wartet.', 'busy' => true, 'log_id' => $log_id];
            }

            $state = $this->load_step_state($db, $p, $log_id);
            if ($state === null) {
                return ['error' => 'Import ' . $log_id . ' gibt es nicht oder er wurde nicht schrittweise gestartet.'];
            }
            if (isset($state['result']) && is_array($state['result'])) {
                return $state['result'];
            }

            // Audit 4.3.6 AIHUB-07: Die Einträge erst lesen, wenn die Sperre gehalten wird und der Import noch offen ist.
            // Ein zweiter Schritt (busy) oder ein abgeschlossener Import liest die Datei damit nicht mehr.
            if ($parsed instanceof \Closure) {
                $loaded = $parsed($state);
                if (!is_array($loaded)) {
                    return ['error' => 'Die Importdatei konnte nicht gelesen werden.', 'log_id' => $log_id];
                }
                if (isset($loaded['error'])) {
                    return ['error' => (string) $loaded['error'], 'log_id' => $log_id];
                }
                if (!empty($loaded['errors'])) {
                    return ['error' => 'Import-Dateifehler: ' . implode('; ', array_map('strval', (array) $loaded['errors'])), 'log_id' => $log_id];
                }
                $parsed = $loaded;
            }

            $this->reset_counters();
            $this->log_id   = $log_id;
            $this->filename = (string) ($state['filename'] ?? '');
            $this->options  = $this->normalize_import_options((array) ($state['options'] ?? []));
            $this->import_counters((array) ($state['counters'] ?? []));
            $this->attachment_lookup = $parsed['attachments'] ?? [];
            $this->attachment_by_url = $this->index_attachments_by_url($this->attachment_lookup);
            $this->seoRepository = class_exists('CMS\\Services\\SEO\\SeoMetaRepository')
                ? new \CMS\Services\SEO\SeoMetaRepository($db, $p)
                : null;

            $this->set_import_source($db, $p, $parsed, true);

            $queue = $this->import_queue($parsed);
            if (count($queue) !== (int) ($state['items'] ?? -1)) {
                return ['error' => 'Die Importdatei hat sich seit dem Start geändert (' . count($queue) . ' statt ' . (int) ($state['items'] ?? 0) . ' Einträge).', 'log_id' => $log_id];
            }

            $budget = $seconds ?? $this->step_seconds();
            $started = $this->now();
            // Weiche Grenze: kein neuer Eintrag danach. Harte Grenze: Bilder des laufenden Eintrags bleiben extern verlinkt.
            $this->step_deadline = $budget > 0 ? $started + $budget : 0.0;
            $this->hard_deadline = $budget > 0 ? $started + 2 * $budget : 0.0;
            if ($budget > 0 && function_exists('set_time_limit')) {
                @set_time_limit((int) ceil(2 * $budget) + 30);
            }

            $position = (int) ($state['position'] ?? 0);
            $processed = 0;
            while ($position < count($queue)) {
                if ($processed > 0 && $this->step_deadline > 0.0 && $this->now() >= $this->step_deadline) {
                    break;
                }
                [$kind, $item] = $queue[$position];
                $this->total++;
                $this->import_queue_item($db, $p, $kind, $item);
                $position++;
                $processed++;
                foreach ($this->unknown_meta as $row) {
                    $this->meta_keys_seen[(string) $row['meta_key']] = true;
                }
                if ($this->options['generate_report']) {
                    $this->store_unknown_meta($db, $p);
                }
                $this->unknown_meta = [];
                $state['position'] = $position;
                $state['counters'] = $this->export_counters();
                $this->save_step_state($db, $p, $state);
            }
            $this->step_deadline = 0.0;
            $this->hard_deadline = 0.0;

            if ($position < count($queue)) {
                return [
                    'done'      => false,
                    'log_id'    => $log_id,
                    'position'  => $position,
                    'total'     => count($queue),
                    'processed' => $processed,
                    'imported'  => $this->imported,
                    'skipped'   => $this->skipped,
                    'errors'    => $this->errors,
                    'images_downloaded' => $this->images_downloaded,
                ];
            }

            $report_path = '';
            if ($this->options['generate_report']) {
                $this->unknown_meta = $this->load_unknown_meta($db, $p);
                $report_path = $this->generate_meta_report($parsed['site'] ?? [], $this->summarize_notices($parsed));
            }
            $this->finalize_log($db, $p, $report_path);

            $result = [
                'done'              => true,
                'log_id'            => $this->log_id,
                'total'             => $this->total,
                'imported'          => $this->imported,
                'skipped'           => $this->skipped,
                'skip_reasons'      => $this->skip_reasons,
                'notices'           => $this->summarize_notices($parsed),
                'errors'            => $this->errors,
                'images_downloaded' => $this->images_downloaded,
                'images_deferred'   => $this->images_deferred,
                'comments_total'    => $this->comments_total,
                'comments_imported' => $this->comments_imported,
                'comments_skipped'  => $this->comments_skipped,
                'meta_keys'         => count($this->meta_keys_seen),
                'meta_report'       => $report_path,
                'settings_imported' => $this->import_breakdown['settings'],
                'settings_keys_imported' => $this->settings_imported,
                'posts_imported'    => $this->import_breakdown['posts'],
                'pages_imported'    => $this->import_breakdown['pages'],
                'tables_imported'   => $this->import_breakdown['tables'],
                'redirects_imported' => $this->import_breakdown['redirects'],
                'comments_imported_breakdown' => $this->import_breakdown['comments'],
                'others_imported'   => $this->import_breakdown['others'],
            ];
            $this->unknown_meta = [];
            $state['result'] = $result;
            $this->save_step_state($db, $p, $state);

            return $result;
        } finally {
            $lock?->release();
        }
    }

    /**
     * Zustand eines schrittweisen Imports (Datei, Anzeigename, Position, Anzahl), ohne Zähler; null = unbekannt.
     *
     * @return array{file: string, filename: string, position: int, total: int, finished: bool}|null
     */
    public function step_info(int $log_id): ?array
    {
        if (!class_exists('CMS\Database')) {
            return null;
        }
        $db = CMS\Database::instance();
        $state = $this->load_step_state($db, $db->getPrefix(), $log_id);
        if ($state === null) {
            return null;
        }

        return [
            'file'     => (string) ($state['file'] ?? ''),
            'filename' => (string) ($state['filename'] ?? ''),
            'position' => (int) ($state['position'] ?? 0),
            'total'    => (int) ($state['items'] ?? 0),
            'finished' => isset($state['result']),
        ];
    }

    /** Zeitbudget eines Schritts in Sekunden (Standard 20, Filter `cms_importer_step_seconds`, mindestens 1). */
    public function step_seconds(): float
    {
        $seconds = self::STEP_SECONDS;
        if (class_exists('CMS\\Hooks')) {
            $seconds = (float) \CMS\Hooks::applyFilters('cms_importer_step_seconds', $seconds);
        }

        return max(1.0, $seconds);
    }

    /** Uhr für Tests (Sekunden als float); null = `microtime(true)`. */
    public function set_clock(?\Closure $clock): void
    {
        $this->clock = $clock;
    }

    /**
     * Simuliert einen Importlauf ohne Schreibzugriffe.
     *
     * @return array<string, mixed>
     */
    public function preview(array $parsed, string $filename, array $options = []): array
    {
        if (!class_exists('CMS\Database')) {
            return ['error' => 'CMS\\Database nicht verfügbar'];
        }

        $this->filename = $filename;
        $this->options  = $this->normalize_import_options($options);

        $this->reset_counters();

        $db = CMS\Database::instance();
        $p  = $db->getPrefix();
        $this->attachment_lookup = $parsed['attachments'] ?? [];
        $this->attachment_by_url = $this->index_attachments_by_url($this->attachment_lookup);
        $this->set_import_source($db, $p, $parsed, false);

        $context = [
            'reserved_slugs' => [
                'post' => [],
                'page' => [],
                'site_table' => [],
                'redirect' => [],
            ],
            'preview_items' => [],
            'preview_limit' => 25,
            'would_import' => 0,
            'would_skip' => 0,
            'images_detected' => 0,
            'table_shortcodes_found' => 0,
            'table_shortcodes_resolved' => 0,
            'breakdown' => [
                'settings' => 0,
                'posts' => 0,
                'pages' => 0,
                'tables' => 0,
                'redirects' => 0,
                'comments' => 0,
                'others' => 0,
            ],
            'skip_reasons' => [],
            'table_preview_map' => [],
            'items_total' => 0,
            'comments_total' => 0,
            'comments_would_import' => 0,
            'comments_would_skip' => 0,
        ];

        if (!empty($parsed['seo_settings']['settings']) && is_array($parsed['seo_settings']['settings'])) {
            $this->collect_preview_item($this->build_settings_preview($parsed['seo_settings']), $context);
        }

        foreach ($parsed['tables'] as $item) {
            $this->collect_preview_item($this->build_table_preview($db, $p, $item, $context), $context);
        }

        foreach (($parsed['redirects'] ?? []) as $item) {
            $this->collect_preview_item($this->build_redirect_preview($db, $p, $item, $context), $context);
        }

        foreach ($this->prioritize_items_by_locale($parsed['posts']) as $item) {
            $this->collect_preview_item($this->build_post_preview($db, $p, $item, false, $context), $context);
        }

        foreach ($this->prioritize_items_by_locale($parsed['pages']) as $item) {
            $this->collect_preview_item($this->build_page_preview($db, $p, $item, $context), $context);
        }

        foreach ($this->prioritize_items_by_locale($parsed['others']) as $item) {
            $this->collect_preview_item($this->build_post_preview($db, $p, $item, true, $context), $context);
        }

        return [
            'mode' => 'preview',
            'filename' => $filename,
            'total' => $context['items_total'],
            'would_import' => $context['would_import'],
            'would_skip' => $context['would_skip'],
            'images_detected' => $context['images_detected'],
            'table_shortcodes_found' => $context['table_shortcodes_found'],
            'table_shortcodes_resolved' => $context['table_shortcodes_resolved'],
            'meta_keys' => count(array_unique(array_column($this->unknown_meta, 'meta_key'))),
            'attachments' => count($parsed['attachments'] ?? []),
            'comments_detected' => $context['comments_total'],
            'comments_would_import' => $context['comments_would_import'],
            'comments_would_skip' => $context['comments_would_skip'],
            'source_counts' => [
                'settings' => !empty($parsed['seo_settings']['settings']) ? 1 : 0,
                'posts' => count($parsed['posts'] ?? []),
                'pages' => count($parsed['pages'] ?? []),
                'tables' => count($parsed['tables'] ?? []),
                'redirects' => count($parsed['redirects'] ?? []),
                'others' => count($parsed['others'] ?? []),
            ],
            'preview_counts' => $context['breakdown'],
            'skip_reasons' => $context['skip_reasons'],
            'notices' => $this->summarize_notices($parsed),
            'items' => $context['preview_items'],
            'items_total' => $context['items_total'],
            'items_shown' => count($context['preview_items']),
            'items_truncated' => $context['items_total'] > count($context['preview_items']),
        ];
    }

    // ── Private: Posts ────────────────────────────────────────────────────────

    private function import_as_post(\CMS\Database $db, string $p, array $item, bool $isCustomType): void
    {
        $sourceType = (string) ($item['post_type'] ?? 'post');
        $sourceReference = $this->resolve_content_source_reference($item);
        $plan = $this->plan_content_item($db, $p, $item, 'post', $isCustomType);
        ['status' => $status, 'slug' => $slug, 'locale' => $locale] = $plan;

        if ($plan['action'] === 'merge') {
            $this->import_into_localized_post($db, $p, $item, $sourceType, $sourceReference, $plan['target'], $plan['base_slug'], $locale, $isCustomType);
            return;
        }
        if ($plan['action'] === 'skip') {
            $this->skip_planned_item($db, $p, $item, $plan, 'post');
            return;
        }

        $author_id = $this->resolve_import_author_id($db, $p, $item);
        $authorDisplayName = $this->resolve_import_author_display_name();
        $categories = $this->normalize_tag_names($item['categories'] ?? []);
        $tagNames   = $this->normalize_tag_names($item['tags'] ?? []);
        $categoryId = $this->ensure_category_id($db, $p, (string) ($categories[0] ?? ''));
        $prepared   = $this->prepare_content_payload($db, $p, $item, 'post', $slug);
        $createdAt  = $this->resolve_original_created_at($item);
        $updatedAt  = $this->resolve_original_updated_at($item, $createdAt);
        $publishedAt = $status === 'published' ? $createdAt : null;

        $data = [
            'title'            => $locale === 'de' ? $this->sanitize_title($item['title']) : '',
            'title_en'         => $locale !== 'de' ? $this->sanitize_title((string) ($item['title'] ?? '')) : '',
            'slug'             => $slug,
            'slug_en'          => $locale !== 'de' ? $slug : null,
            'content'          => $locale === 'de' ? $prepared['content'] : '',
            'content_en'       => $locale !== 'de' ? $prepared['content'] : '',
            'excerpt'          => $locale === 'de' ? $prepared['excerpt'] : '',
            'excerpt_en'       => $locale !== 'de' ? $prepared['excerpt'] : '',
            'featured_image'   => $prepared['featured_image'],
            'status'           => $status,
            'author_id'        => $author_id,
            'author_display_name' => $authorDisplayName,
            'category_id'      => $categoryId,
            'tags'             => $this->safe_substr(implode(',', $tagNames), 0, 500),
            'meta_title'       => $this->safe_substr((string) ($item['meta_title'] ?? ''), 0, 255),
            'meta_description' => (string) ($item['meta_description'] ?? ''),
            'created_at'       => $createdAt,
            'updated_at'       => $updatedAt,
            'published_at'     => $publishedAt,
        ];

        try {
            // Schemaänderung vor der Transaktion (DDL beendet sie unter MySQL/MariaDB implizit).
            $this->ensure_localized_content_columns($db, $p, 'post');
            // Audit 4.3 REST-06 (B): Beitrag, Schlagwörter, SEO-Metadaten und Zuordnung ganz oder gar nicht.
            $post_id = $this->run_item_transaction($db, function () use ($db, $p, $data, $tagNames, $prepared, $sourceType, $sourceReference, $item, $slug, $locale): int {
                $post_id = $db->insert('posts', $data);
                if ($post_id === false) {
                    throw new \RuntimeException($db->last_error !== '' ? $db->last_error : 'Insert in posts fehlgeschlagen.');
                }
                $post_id = (int) $post_id;
                $this->sync_post_tags($db, $p, $post_id, $tagNames);
                $this->save_seo_meta('post', $post_id, $prepared['seo']);
                $this->store_import_item($db, $p, [
                    'log_id'           => $this->log_id,
                    'source_type'      => $sourceType,
                    'source_wp_id'     => (int) ($item['wp_id'] ?? 0),
                    'source_reference' => $sourceReference,
                    'source_slug'      => (string) ($item['slug'] ?? ''),
                    'source_url'       => $this->item_source_url($item),
                    'target_type'      => 'post',
                    'target_id'        => $post_id,
                    'target_created'   => 1,
                    'target_slug'      => $slug,
                    'target_url'       => $this->build_target_url('post', $slug, $post_id, (string) ($item['date'] ?? ''), $locale),
                ], true);

                return $post_id;
            });
            $this->imported++;
            $this->add_notices([...$this->item_notices($item, $isCustomType), ...$this->long_url_notices($prepared['seo'])]);
            $this->import_breakdown[$isCustomType ? 'others' : 'posts']++;
            $this->collect_taxonomy_fallback_meta($item, 'post');
            $this->collect_unknown_meta($item);
            $this->import_comments_for_post($db, $p, $item, $post_id, $slug, (string) ($item['date'] ?? ''), $locale);

        } catch (\Exception $e) {
            $this->errors++;
            error_log('CMS_Importer: Post-Import fehlgeschlagen: ' . $e->getMessage() . ' – Titel: ' . $item['title']);
        }
    }

    /** Übersprungener Beitrag oder Seite: Zuordnung zum vorhandenen Ziel merken und neue Kommentare dorthin übernehmen. */
    private function skip_planned_item(\CMS\Database $db, string $p, array $item, array $plan, string $targetType): void
    {
        $targetId = (int) ($plan['target']['target_id'] ?? 0);
        $targetSlug = (string) ($plan['target']['target_slug'] ?? '');
        if ($plan['map'] && $targetId > 0) {
            $this->store_import_item($db, $p, [
                'log_id'           => $this->log_id,
                'source_type'      => $this->content_source_type($item, $targetType),
                'source_wp_id'     => (int) ($item['wp_id'] ?? 0),
                'source_reference' => $this->resolve_content_source_reference($item),
                'source_slug'      => (string) ($item['slug'] ?? ''),
                'source_url'       => $this->item_source_url($item),
                'target_type'      => $targetType,
                'target_id'        => $targetId,
                'target_created'   => 0,
                'target_slug'      => $targetSlug,
                'target_url'       => $this->build_target_url($targetType, $targetSlug, $targetId, (string) ($item['date'] ?? ''), $plan['locale']),
            ]);
        }
        if ($plan['comments'] === 'target' && $targetType === 'post') {
            $this->import_comments_for_post($db, $p, $item, $targetId, $targetSlug, (string) ($item['date'] ?? ''), $plan['locale']);
        } elseif ($plan['comments'] !== 'none') {
            $this->skip_item_comments($item);
        }
        $this->skip_item($plan['reason']);
    }

    private function import_as_page(\CMS\Database $db, string $p, array $item): void
    {
        $sourceReference = $this->resolve_content_source_reference($item);
        $plan = $this->plan_content_item($db, $p, $item, 'page', false);
        ['status' => $status, 'slug' => $slug, 'locale' => $locale] = $plan;

        if ($plan['action'] === 'merge') {
            $this->import_into_localized_page($db, $p, $item, $sourceReference, $plan['target'], $plan['base_slug'], $locale);
            return;
        }
        if ($plan['action'] === 'skip') {
            $this->skip_planned_item($db, $p, $item, $plan, 'page');
            return;
        }

        $author_id = $this->resolve_import_author_id($db, $p, $item);
        $prepared  = $this->prepare_content_payload($db, $p, $item, 'page', $slug);
        $createdAt = $this->resolve_original_created_at($item);
        $updatedAt = $this->resolve_original_updated_at($item, $createdAt);
        $publishedAt = $status === 'published' ? $createdAt : null;

        $data = [
            'slug'         => $slug,
            'slug_en'      => $locale !== 'de' ? $slug : null,
            'title'        => $locale === 'de' ? $this->sanitize_title($item['title']) : '',
            'title_en'     => $locale !== 'de' ? $this->sanitize_title((string) ($item['title'] ?? '')) : '',
            'content'      => $locale === 'de' ? $prepared['content'] : '',
            'content_en'   => $locale !== 'de' ? $prepared['content'] : '',
            'excerpt'      => $locale === 'de' ? $prepared['excerpt'] : '',
            'status'       => $status,
            'hide_title'   => 0,
            'featured_image' => $prepared['featured_image'],
            'meta_title'     => $this->safe_substr((string) ($item['meta_title'] ?? ''), 0, 255),
            'meta_description' => (string) ($item['meta_description'] ?? ''),
            'author_id'    => $author_id,
            'created_at'   => $createdAt,
            'updated_at'   => $updatedAt,
            'published_at' => $publishedAt,
        ];

        try {
            $this->ensure_localized_content_columns($db, $p, 'page');
            // Audit 4.3 REST-06 (B): Seite, SEO-Metadaten und Zuordnung in einer Transaktion.
            $this->run_item_transaction($db, function () use ($db, $p, $data, $prepared, $sourceReference, $item, $slug, $locale): int {
                $page_id = $db->insert('pages', $data);
                if ($page_id === false) {
                    throw new \RuntimeException($db->last_error !== '' ? $db->last_error : 'Insert in pages fehlgeschlagen.');
                }
                $this->save_seo_meta('page', (int) $page_id, $prepared['seo']);
                $this->store_import_item($db, $p, [
                    'log_id'           => $this->log_id,
                    'source_type'      => 'page',
                    'source_wp_id'     => (int) ($item['wp_id'] ?? 0),
                    'source_reference' => $sourceReference,
                    'source_slug'      => (string) ($item['slug'] ?? ''),
                    'source_url'       => $this->item_source_url($item),
                    'target_type'      => 'page',
                    'target_id'        => (int) $page_id,
                    'target_created'   => 1,
                    'target_slug'      => $slug,
                    'target_url'       => $this->build_target_url('page', $slug, (int) $page_id, (string) ($item['date'] ?? ''), $locale),
                ], true);

                return (int) $page_id;
            });
            $this->imported++;
            $this->add_notices([...$this->item_notices($item, false), ...$this->long_url_notices($prepared['seo'])]);
            $this->import_breakdown['pages']++;
            $this->collect_taxonomy_fallback_meta($item, 'page');
            $this->collect_unknown_meta($item);
            $this->skip_item_comments($item);

        } catch (\Exception $e) {
            $this->errors++;
            error_log('CMS_Importer: Page-Import fehlgeschlagen: ' . $e->getMessage() . ' – Titel: ' . $item['title']);
        }
    }

    private function import_comments_for_post(\CMS\Database $db, string $p, array $item, int $targetPostId, string $targetSlug = '', string $targetDate = '', string $targetLocale = 'de'): void
    {
        $comments = $this->get_comment_candidates($item);
        if ($comments === []) {
            return;
        }

        $targetUrl = $targetSlug !== ''
            ? $this->build_target_url('post', $targetSlug, $targetPostId, $targetDate, $targetLocale)
            : null;

        foreach ($comments as $comment) {
            $this->comments_total++;

            if ($targetPostId <= 0) {
                $this->comments_skipped++;
                continue;
            }

            $sourceReference = $this->build_comment_source_reference($item, $comment);
            $existingComment = $this->find_existing_mapping(
                $db,
                $p,
                'wp_comment',
                (int) ($comment['comment_id'] ?? 0),
                $sourceReference,
                'comment',
                true
            );

            if ($existingComment !== null) {
                $this->comments_skipped++;
                continue;
            }

            $content = $this->sanitize_imported_comment_content((string) ($comment['content'] ?? ''));
            if ($content === '') {
                $this->comments_skipped++;
                continue;
            }

            $data = [
                'post_id' => $targetPostId,
                'user_id' => $this->resolve_comment_user_id($db, $p, $comment),
                'author' => $this->sanitize_imported_comment_author((string) ($comment['author'] ?? '')),
                'author_email' => $this->sanitize_imported_comment_email((string) ($comment['author_email'] ?? '')),
                'author_ip' => $this->safe_substr(trim((string) ($comment['author_ip'] ?? '')), 0, 45),
                'content' => $content,
                'status' => $this->normalize_imported_comment_status((string) ($comment['status'] ?? 'pending')),
            ];

            $commentDate = $this->safe_date((string) ($comment['date'] ?? ''));
            if ($commentDate !== null) {
                $data['post_date'] = $commentDate;
            }

            try {
                // Audit 4.3 REST-06 (B): Kommentar und Zuordnung in einer Transaktion; sonst legte das Fortsetzen ihn erneut an.
                $this->run_item_transaction($db, function () use ($db, $p, $data, $comment, $sourceReference, $item, $targetUrl): int {
                    $commentId = $db->insert('comments', $data);
                    if ($commentId === false) {
                        throw new \RuntimeException($db->last_error !== '' ? $db->last_error : 'Insert in comments fehlgeschlagen.');
                    }
                    $commentId = (int) $commentId;
                    $this->store_import_item($db, $p, [
                        'log_id' => $this->log_id,
                        'source_type' => 'wp_comment',
                        'source_wp_id' => (int) ($comment['comment_id'] ?? 0),
                        'source_reference' => $sourceReference,
                        'source_slug' => (string) ($item['slug'] ?? ''),
                        'source_url' => $this->item_source_url($item),
                        'target_type' => 'comment',
                        'target_id' => $commentId,
                        'target_created' => 1,
                        'target_slug' => null,
                        // ?comment=<id>: die Beitragsseite zeigt die Kommentarseite, auf der er steht (50 je Seite, Position
                        // erst beim Aufruf, weil spätere Importe und Freigaben sie verschieben); nur #comment-<id> traf Seite 1.
                        'target_url' => $targetUrl !== null
                            ? $targetUrl . (str_contains($targetUrl, '?') ? '&' : '?') . 'comment=' . $commentId . '#comment-' . $commentId
                            : null,
                    ], true);

                    return $commentId;
                });
                $this->comments_imported++;
                $this->import_breakdown['comments']++;
            } catch (\Throwable $e) {
                $this->comments_skipped++;
                $this->errors++;
                error_log('CMS_Importer: Kommentar-Import fehlgeschlagen: ' . $e->getMessage() . ' – Kommentar-ID: ' . (int) ($comment['comment_id'] ?? 0));
            }
        }
    }

    private function skip_item_comments(array $item): void
    {
        $count = count($this->get_comment_candidates($item));
        if ($count <= 0) {
            return;
        }

        $this->comments_total += $count;
        $this->comments_skipped += $count;
    }

    private function import_as_table(\CMS\Database $db, string $p, array $item): void
    {
        $table = $item['table'] ?? null;
        if (!is_array($table) || empty($table['columns']) || !isset($table['rows'])) {
            $this->skip_item('Keine gültige Tabellenstruktur erkannt');
            return;
        }

        $legacyTableId = trim((string) ($item['legacy_table_id'] ?? ''));

        if ($this->options['skip_duplicates']) {
            $existingByMapping = $this->find_existing_mapping($db, $p, 'tablepress_table', (int) ($item['wp_id'] ?? 0), $legacyTableId !== '' ? $legacyTableId : null, 'site_table', true);
            if ($existingByMapping !== null) {
                if ($legacyTableId !== '') {
                    $this->table_reference_map[$legacyTableId] = $existingByMapping['target_id'];
                }
                $this->skip_item('Bereits per Import-Mapping vorhanden');
                return;
            }
        } else {
            // Audit 4.3 REST-06: wie bei Beiträgen, keine Dublette nach Abbruch ohne „Duplikate überspringen“.
            $createdInThisImport = $this->find_mapping_created_in_this_import($db, $p, 'tablepress_table', (int) ($item['wp_id'] ?? 0), $legacyTableId !== '' ? $legacyTableId : null, 'site_table');
            if ($createdInThisImport !== null) {
                if ($legacyTableId !== '') {
                    $this->table_reference_map[$legacyTableId] = $createdInThisImport['target_id'];
                }
                $this->skip_item('Bereits in diesem Import angelegt');
                return;
            }
        }

        $tableName    = trim((string) ($table['name'] ?? 'Importierte Tabelle'));
        $description  = trim((string) ($table['description'] ?? ''));
        $columnsJson  = json_encode($table['columns'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rowsJson     = json_encode($table['rows'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tableSlug    = $this->build_unique_table_slug($db, $p, (string) ($table['slug'] ?? $tableName));
        // Herkunftsmarke (Audit 4.3.6 AIHUB-01): „Nur Tabellen löschen“ erkennt importierte Tabellen daran, auch wenn der
        // Import-Verlauf gelöscht wurde. Der Slug bindet die Marke an diese Zeile; eine kopierte Tabelle hat einen anderen.
        $tableSettings = is_array($table['settings'] ?? null) && !array_is_list($table['settings']) ? $table['settings'] : [];
        $tableSettings['import_source'] = ['plugin' => 'cms-importer', 'log_id' => $this->log_id, 'table_slug' => $tableSlug];
        $settingsJson = json_encode($tableSettings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $createdAt    = $this->resolve_original_created_at($item);
        $updatedAt    = $this->resolve_original_updated_at($item, $createdAt);

        if ($this->options['skip_duplicates']) {
            $existingId = $this->find_existing_table_id_by_slug($db, $p, $tableSlug);
            if ($existingId > 0) {
                if ($legacyTableId !== '') {
                    $this->table_reference_map[$legacyTableId] = $existingId;
                    $this->store_import_item($db, $p, [
                        'log_id'           => $this->log_id,
                        'source_type'      => 'tablepress_table',
                        'source_wp_id'     => (int) ($item['wp_id'] ?? 0),
                        'source_reference' => $legacyTableId,
                        'source_slug'      => (string) ($item['slug'] ?? ''),
                        'source_url'       => $this->item_source_url($item),
                        'target_type'      => 'site_table',
                        'target_id'        => $existingId,
                        'target_created'   => 0,
                        'target_slug'      => $tableSlug,
                        'target_url'       => '[site-table id="' . $existingId . '"]',
                    ]);
                }
                $this->skip_item('Tabellenslug bereits vorhanden');
                return;
            }
        }

        try {
            $params = [$tableName, $description, $columnsJson ?: '[]', $rowsJson ?: '[]', $settingsJson ?: '{}', $createdAt, $updatedAt];
            $columns = ['table_name', 'description', 'columns_json', 'rows_json', 'settings_json', 'created_at', 'updated_at'];
            $placeholders = ['?', '?', '?', '?', '?', '?', '?'];

            // SHOW COLUMNS vor der Transaktion.
            if ($this->has_table_slug_column($db, $p)) {
                $columns[] = 'table_slug';
                $placeholders[] = '?';
                $params[] = $tableSlug;
            }

            // Audit 4.3 REST-06 (B): Tabelle und Zuordnung in einer Transaktion; die Tabellen-ID kommt erst nach dem Commit in
            // die Verweisliste für [site-table], damit eine zurückgenommene ID keinen Verweis auflöst.
            $tableId = $this->run_item_transaction($db, function () use ($db, $p, $columns, $placeholders, $params, $item, $legacyTableId, $tableSlug): int {
                $db->execute(
                    'INSERT INTO ' . $p . 'site_tables (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')',
                    $params
                );
                $tableId = (int) $db->lastInsertId();
                if ($tableId <= 0) {
                    throw new \RuntimeException('Insert in site_tables fehlgeschlagen.');
                }
                $this->store_import_item($db, $p, [
                    'log_id'           => $this->log_id,
                    'source_type'      => 'tablepress_table',
                    'source_wp_id'     => (int) ($item['wp_id'] ?? 0),
                    'source_reference' => $legacyTableId !== '' ? $legacyTableId : null,
                    'source_slug'      => (string) ($item['slug'] ?? ''),
                    'source_url'       => $this->item_source_url($item),
                    'target_type'      => 'site_table',
                    'target_id'        => $tableId,
                    'target_created'   => 1,
                    'target_slug'      => $tableSlug,
                    'target_url'       => '[site-table id="' . $tableId . '"]',
                ], true);

                return $tableId;
            });
            $this->imported++;
            $this->import_breakdown['tables']++;
            if ($legacyTableId !== '') {
                $this->table_reference_map[$legacyTableId] = $tableId;
            }

            $this->collect_unknown_meta($item);
        } catch (\Throwable $e) {
            $this->errors++;
            error_log('CMS_Importer: Tabellen-Import fehlgeschlagen: ' . $e->getMessage() . ' – Titel: ' . $tableName);
        }
    }

    private function import_as_redirect(\CMS\Database $db, string $p, array $item): void
    {
        $sourceReference = trim((string) ($item['source_reference'] ?? ''));
        $sourcePath = $this->normalize_import_redirect_source_path((string) ($item['redirect_source'] ?? ''));
        $targetUrl = $this->normalize_import_redirect_target((string) ($item['redirect_target'] ?? ''));
        $comparison = strtolower(trim((string) ($item['redirect_comparison'] ?? 'exact')));
        $redirectType = $this->normalize_import_redirect_type((int) ($item['redirect_type'] ?? 301));
        $isActive = strtolower(trim((string) ($item['status'] ?? 'active'))) === 'active' ? 1 : 0;

        if ($comparison !== 'exact') {
            $this->skip_item('Rank-Math-Regeln mit Vergleich "' . $comparison . '" werden nicht unterstützt');
            return;
        }

        if ($sourcePath === '' || $sourcePath === '/') {
            $this->skip_item('Ungültiger Redirect-Quellpfad');
            return;
        }

        if ($targetUrl === '') {
            $this->skip_item('Ungültiges Redirect-Ziel');
            return;
        }

        $this->ensure_redirect_rule_tables($db, $p);

        $existingRule = $db->get_row(
            "SELECT id, hits FROM {$p}redirect_rules WHERE source_path = ? LIMIT 1",
            [$sourcePath]
        );

        $notes = trim((string) ($item['notes'] ?? 'Importiert aus Rank Math JSON'));
        $hits = max(0, (int) ($item['redirect_hits'] ?? 0));
        $lastHitAt = $this->safe_date((string) ($item['last_accessed'] ?? ''));
        $createdAt = $this->safe_date((string) ($item['date'] ?? ''));
        $updatedAt = $this->safe_date((string) ($item['modified'] ?? ''));

        try {
            // Audit 4.3 REST-06 (B): Regel und Zuordnung in einer Transaktion (Tabellen legt ensure_redirect_rule_tables() vorher an).
            $this->run_item_transaction($db, function () use ($db, $p, $existingRule, $targetUrl, $redirectType, $isActive, $notes, $hits, $lastHitAt, $createdAt, $updatedAt, $sourcePath, $sourceReference): int {
                if ($existingRule !== null) {
                    $db->execute(
                        "UPDATE {$p}redirect_rules
                         SET target_url = ?, redirect_type = ?, is_active = ?, notes = ?, hits = ?, last_hit_at = ?, updated_at = ?
                         WHERE id = ?",
                        [
                            $targetUrl,
                            $redirectType,
                            $isActive,
                            $notes,
                            $hits,
                            $lastHitAt,
                            $updatedAt ?? date('Y-m-d H:i:s'),
                            (int) ($existingRule->id ?? 0),
                        ]
                    );

                    $ruleId = (int) ($existingRule->id ?? 0);
                    $targetCreated = 0;
                } else {
                    $ruleId = (int) $db->insert('redirect_rules', [
                        'source_path' => $sourcePath,
                        'target_url' => $targetUrl,
                        'redirect_type' => $redirectType,
                        'is_active' => $isActive,
                        'notes' => $notes,
                        'hits' => $hits,
                        'last_hit_at' => $lastHitAt,
                        'created_at' => $createdAt,
                        'updated_at' => $updatedAt,
                    ]);
                    $targetCreated = 1;
                }

                if ($ruleId <= 0) {
                    throw new \RuntimeException('Redirect-Regel konnte nicht gespeichert werden.');
                }

                $this->store_import_item($db, $p, [
                    'log_id' => $this->log_id,
                    'source_type' => 'rank_math_redirection',
                    'source_wp_id' => null,
                    'source_reference' => $sourceReference !== '' ? $sourceReference : $sourcePath,
                    'source_slug' => $sourcePath,
                    'source_url' => $sourcePath,
                    'target_type' => 'redirect',
                    'target_id' => $ruleId,
                    'target_created' => $targetCreated,
                    'target_slug' => $sourcePath,
                    'target_url' => $targetUrl,
                ], true);

                return $ruleId;
            });
            $this->imported++;
            $this->import_breakdown['redirects']++;
        } catch (\Throwable $e) {
            $this->errors++;
            error_log('CMS_Importer: Redirect-Import fehlgeschlagen: ' . $e->getMessage() . ' – Quelle: ' . $sourcePath);
        }
    }

    /**
     * @param array<string, mixed> $settingsBundle
     */
    private function import_rank_math_seo_settings(\CMS\Database $db, string $p, array $settingsBundle): void
    {
        $settings = is_array($settingsBundle['settings'] ?? null) ? $settingsBundle['settings'] : [];
        if ($settings === []) {
            $this->skip_item('Keine importierbaren SEO-Settings erkannt');
            return;
        }

        $savedCount = 0;
        $backup = json_decode((string) ($db->get_var("SELECT option_value FROM {$p}settings WHERE option_name = ? LIMIT 1", [self::SEO_BACKUP_OPTION]) ?? ''), true);
        $backup = is_array($backup) ? $backup : [];
        foreach ($settings as $optionName => $value) {
            if (!is_string($optionName) || !str_starts_with($optionName, 'seo_')) {
                continue;
            }

            try {
                $existing = $db->get_var(
                    "SELECT option_value FROM {$p}settings WHERE option_name = ? LIMIT 1",
                    [$optionName]
                );

                if ($existing === null) {
                    $created = $db->insert('settings', [
                        'option_name' => $optionName,
                        'option_value' => (string) $value,
                        'autoload' => 1,
                    ]);

                    if ($created === false) {
                        throw new \RuntimeException($db->last_error !== '' ? $db->last_error : 'Insert in settings fehlgeschlagen.');
                    }
                } elseif ((string) $existing !== (string) $value) {
                    $updated = $db->update('settings', ['option_value' => (string) $value], ['option_name' => $optionName]);
                    if ($updated === false) {
                        throw new \RuntimeException($db->last_error !== '' ? $db->last_error : 'Update in settings fehlgeschlagen.');
                    }
                }

                // Für „Nur SEO bereinigen“ (4.4.6). Ein zweiter Import behält den Wert von vor dem ersten.
                if ($existing === null || (string) $existing !== (string) $value) {
                    $repeated = $existing !== null && hash('sha256', (string) $existing) === ($backup[$optionName]['new'] ?? null);
                    $backup[$optionName] = [
                        'old' => $repeated ? $backup[$optionName]['old'] : ($existing !== null ? (string) $existing : null),
                        'new' => hash('sha256', (string) $value),
                    ];
                }
                $savedCount++;
            } catch (\Throwable $e) {
                $this->errors++;
                error_log('CMS_Importer: SEO-Setting-Import fehlgeschlagen: ' . $e->getMessage() . ' – Option: ' . $optionName);
            }
        }

        if ($savedCount <= 0) {
            $this->skip_item('Rank-Math-SEO-Settings konnten nicht gespeichert werden');
            return;
        }

        $this->store_private_option($db, $p, self::SEO_BACKUP_OPTION, $backup);
        $this->settings_imported += $savedCount;
        $this->imported++;
        $this->add_notices($this->settings_notices($settingsBundle));
        $this->import_breakdown['settings']++;

        $this->store_import_item($db, $p, [
            'log_id' => $this->log_id,
            'source_type' => 'rank_math_settings',
            'source_wp_id' => null,
            'source_reference' => 'rank_math:seo_settings',
            'source_slug' => 'seo-settings',
            'source_url' => null,
            'target_type' => 'setting_bundle',
            'target_id' => null,
            'target_created' => 1,
            'target_slug' => 'seo-settings',
            'target_url' => null,
        ]);
    }

    // ── Private: Bild-Downloader ──────────────────────────────────────────────

    /**
     * Lädt alle Bilder eines Posts herunter und registriert sie in cms_media.
     * Zielverzeichnis: uploads/images/{slug}/
     *
     * @param  array<int, array{url: string, alt?: mixed, caption?: mixed, title?: mixed}> $candidates  Bild-Kandidaten mit absoluter URL und Metadaten (`collect_media_candidates()`)
     * @return array{url_map: array<string, string>, featured_local_url: string}
     */
    private function download_media_assets(\CMS\Database $db, string $p, string $contextType, string $slug, array $candidates, string $featuredUrl): array
    {
        if (empty($candidates) || !defined('UPLOAD_PATH') || !defined('UPLOAD_URL')) {
            return ['url_map' => [], 'featured_local_url' => ''];
        }

        $dir = rtrim(UPLOAD_PATH, '/') . '/images/importer/' . $contextType . '/' . $this->sanitize_slug($slug) . '/';
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            error_log('CMS_Importer: Konnte Verzeichnis nicht anlegen: ' . $dir);
            return ['url_map' => [], 'featured_local_url' => ''];
        }

        $relativeDir = 'images/importer/' . $contextType . '/' . $this->sanitize_slug($slug) . '/';
        $urlMap = [];
        $featuredLocalUrl = '';
        $usedNames = [];

        foreach ($candidates as $candidate) {
            $url = trim((string) ($candidate['url'] ?? ''));
            if ($url === '') {
                continue;
            }

            if (!$this->looks_like_image_url($url)) {
                continue;
            }

            $filename   = $this->ensure_unique_filename($this->url_to_filename($url), $url, $usedNames);
            $local_path = $dir . $filename;
            $public_url = rtrim(UPLOAD_URL, '/') . '/' . $relativeDir . $filename;

            if (file_exists($local_path)) {
                $urlMap[$url] = $public_url;
                if ($featuredLocalUrl === '' && $this->urls_match($featuredUrl, $url)) {
                    $featuredLocalUrl = $public_url;
                }
                $this->register_media($db, $p, $local_path, $relativeDir . $filename, $filename, $candidate);
                continue;
            }

            // Release-Prüfung 4.1.0 (PERF-410-47): Downloads laufen im Import-Request. Ein Zeitbudget je Lauf
            // (Filter cms_importer_image_budget_seconds, Standard 120 s) und das Überspringen gestörter Hosts
            // halten ihn begrenzt; übersprungene Bilder bleiben als entfernte Adresse im Inhalt.
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if ($this->image_budget_exhausted() || ($this->image_host_failures[$host] ?? 0) >= 2) {
                $this->images_deferred++;
                continue;
            }
            $content = $this->fetch_remote_file($url);
            if ($content === null) {
                $this->image_host_failures[$host] = ($this->image_host_failures[$host] ?? 0) + 1;
                continue;
            }

            if (file_put_contents($local_path, $content) === false) {
                continue;
            }

            $urlMap[$url] = $public_url;
            $this->images_downloaded++;
            if ($featuredLocalUrl === '' && $this->urls_match($featuredUrl, $url)) {
                $featuredLocalUrl = $public_url;
            }
            $this->register_media($db, $p, $local_path, $relativeDir . $filename, $filename, $candidate);
        }

        return [
            'url_map' => $urlMap,
            'featured_local_url' => $featuredLocalUrl,
        ];
    }

    private function image_budget_exhausted(): bool
    {
        // Schrittweiser Import (4.3.0, W4.1): nach der harten Grenze des Schritts bleiben Bilder extern verlinkt.
        if ($this->hard_deadline > 0.0 && $this->now() >= $this->hard_deadline) {
            return true;
        }
        if ($this->image_budget_started <= 0.0) {
            $this->image_budget_started = microtime(true);
            if (function_exists('set_time_limit')) {
                @set_time_limit(max(180, (int) ini_get('max_execution_time')));
            }
        }
        $budget = 120.0;
        if (class_exists('CMS\\Hooks')) {
            $budget = (float) \CMS\Hooks::applyFilters('cms_importer_image_budget_seconds', $budget);
        }

        return $budget > 0 && microtime(true) - $this->image_budget_started >= $budget;
    }

    /**
     * Lädt eine Remote-Bild-URL über den zentralen Core-HTTP-Client herunter.
     * Erzwingt TLS-Prüfung, SSRF-Schutz, Größenlimit und zulässige Bild-Content-Types.
     */
    private function fetch_remote_file(string $url): ?string
    {
        if (!class_exists('CMS\\Http\\Client')) {
            return null;
        }

        $response = \CMS\Http\Client::getInstance()->get($url, [
            'userAgent' => 'CMS-Importer/' . CMS_IMPORTER_VERSION,
            'timeout' => 10,
            'connectTimeout' => 4,
            'maxBytes' => 10 * 1024 * 1024,
            'allowedContentTypes' => ['image/'],
        ]);

        if (($response['success'] ?? false) !== true) {
            error_log('CMS_Importer: Remote-Dateidownload blockiert oder fehlgeschlagen: ' . (string) ($response['error'] ?? 'Unbekannter Fehler') . ' – URL: ' . $url);
            return null;
        }

        $body = (string) ($response['body'] ?? '');
        if ($body === '') {
            return null;
        }

        // Nur echte Rasterbilder übernehmen: SVG (Skript-fähig) und als Bild getarnte Inhalte verwerfen.
        $imageInfo = @getimagesizefromstring($body);
        $sniffedMime = is_array($imageInfo) ? strtolower((string) ($imageInfo['mime'] ?? '')) : '';
        if (!in_array($sniffedMime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/bmp', 'image/x-ms-bmp'], true)) {
            error_log('CMS_Importer: Remote-Datei ist kein zulässiges Rasterbild – URL: ' . $url);
            return null;
        }

        return $body;
    }

    /**
     * Leitet eine URL in einen sicheren Dateinamen um.
     */
    private function url_to_filename(string $url): string
    {
        $path     = parse_url($url, PHP_URL_PATH) ?? '';
        $filename = basename($path);
        $filename = preg_replace('/[^a-zA-Z0-9._-]/', '-', $filename) ?? 'image';
        $filename = trim($filename, '-');
        return $filename !== '' ? $filename : 'image-' . substr(hash('sha256', $url), 0, 12);
    }

    /**
     * Registriert eine heruntergeladene Datei in der cms_media-Tabelle.
     */
    private function register_media(\CMS\Database $db, string $p, string $local_path, string $relativePath, string $filename, array $candidate): void
    {
        try {
            $existingId = $db->get_var(
                "SELECT id FROM {$p}media WHERE filepath = ? LIMIT 1",
                [$relativePath]
            );
            if ($existingId !== null) {
                return;
            }

            $db->insert('media', [
                'filename'    => $filename,
                'filepath'    => $relativePath,
                'filetype'    => mime_content_type($local_path) ?: 'image/jpeg',
                'filesize'    => (int) (filesize($local_path) ?: 0),
                'title'       => $this->safe_substr((string) (($candidate['title'] ?? '') !== '' ? $candidate['title'] : pathinfo($filename, PATHINFO_FILENAME)), 0, 255),
                'alt_text'    => $this->safe_substr((string) ($candidate['alt'] ?? ''), 0, 255),
                'caption'     => (string) ($candidate['caption'] ?? ''),
                'uploaded_by' => 0,
            ]);
        } catch (\Exception $e) {
            error_log('CMS_Importer: Media-Registrierung fehlgeschlagen: ' . $e->getMessage());
        }
    }

    // ── Private: Meta-Handling ────────────────────────────────────────────────


    // ── Private: Log-Verwaltung ───────────────────────────────────────────────

    private function create_log_entry(\CMS\Database $db, string $p, string $filename, int $user_id): int
    {
        try {
            $db->insert('import_log', [
                'filename'    => $filename,
                'import_type' => 'mixed',
                'total'       => 0,
                'imported'    => 0,
                'skipped'     => 0,
                'errors'      => 0,
                'user_id'     => $user_id > 0 ? $user_id : null,
            ]);
            return $db->insert_id();
        } catch (\Exception $e) {
            error_log('CMS_Importer: Log-Eintrag konnte nicht erstellt werden: ' . $e->getMessage());
            return 0;
        }
    }

    private function finalize_log(\CMS\Database $db, string $p, string $report_path): void
    {
        if ($this->log_id === 0) {
            return;
        }
        try {
            $db->execute(
                "UPDATE {$p}import_log
                 SET total = ?, imported = ?, skipped = ?, errors = ?,
                     images_downloaded = ?, meta_report_path = ?, finished_at = NOW()
                 WHERE id = ?",
                [
                    $this->total,
                    $this->imported,
                    $this->skipped,
                    $this->errors,
                    $this->images_downloaded,
                    $report_path !== '' ? $report_path : null,
                    $this->log_id,
                ]
            );
        } catch (\Exception $e) {
            error_log('CMS_Importer: Log-Update fehlgeschlagen: ' . $e->getMessage());
        }
    }

    // ── Private: Schritte (4.3.0, W4.1, PERF-410-49) ─────────────────────────

    /** @return array<string, mixed> */
    private function normalize_import_options(array $options): array
    {
        return array_merge([
            'skip_duplicates'     => true,
            'import_drafts'       => true,
            'import_trashed'      => false,
            'import_custom_types' => true,
            'import_only_en'      => false,
            'generate_report'     => true,
            'download_images'     => true,
            'convert_table_shortcodes' => true,
            'assigned_author_id'  => 0,
            'author_display_name' => '',
        ], $options);
    }

    /**
     * Alle Einträge in fester Reihenfolge (SEO-Einstellungen, Tabellen, Weiterleitungen, Beiträge, Seiten, weitere Typen);
     * die Position eines Schritts zählt in dieser Liste. Dieselbe Datei ergibt dieselbe Liste.
     *
     * @return list<array{0: string, 1: array}>
     */
    private function import_queue(array $parsed): array
    {
        $queue = [];
        if (!empty($parsed['seo_settings']['settings']) && is_array($parsed['seo_settings']['settings'])) {
            $queue[] = ['settings', $parsed['seo_settings']];
        }
        foreach ($parsed['tables'] ?? [] as $item) {
            $queue[] = ['table', $item];
        }
        foreach ($parsed['redirects'] ?? [] as $item) {
            $queue[] = ['redirect', $item];
        }
        foreach ($this->prioritize_items_by_locale($parsed['posts'] ?? []) as $item) {
            $queue[] = ['post', $item];
        }
        foreach ($this->prioritize_items_by_locale($parsed['pages'] ?? []) as $item) {
            $queue[] = ['page', $item];
        }
        if ($this->options['import_custom_types']) {
            foreach ($this->prioritize_items_by_locale($parsed['others'] ?? []) as $item) {
                $queue[] = ['other', $item];
            }
        }

        return $queue;
    }

    private function import_queue_item(\CMS\Database $db, string $p, string $kind, array $item): void
    {
        $this->current_source_url = $this->item_source_url($item);
        match ($kind) {
            'settings' => $this->import_rank_math_seo_settings($db, $p, $item),
            'table'    => $this->import_as_table($db, $p, $item),
            'redirect' => $this->import_as_redirect($db, $p, $item),
            'post'     => $this->import_as_post($db, $p, $item, false),
            'page'     => $this->import_as_page($db, $p, $item),
            'other'    => $this->import_as_post($db, $p, $item, true),
        };
    }

    /** Zähler und Zuordnungen, die über Schritte hinweg gelten. */
    private function export_counters(): array
    {
        return [
            'total' => $this->total,
            'imported' => $this->imported,
            'skipped' => $this->skipped,
            'errors' => $this->errors,
            'images_downloaded' => $this->images_downloaded,
            'images_deferred' => $this->images_deferred,
            'image_host_failures' => $this->image_host_failures,
            'comments_total' => $this->comments_total,
            'comments_imported' => $this->comments_imported,
            'comments_skipped' => $this->comments_skipped,
            'settings_imported' => $this->settings_imported,
            'skip_reasons' => $this->skip_reasons,
            'notices' => $this->notices,
            'import_breakdown' => $this->import_breakdown,
            'table_reference_map' => $this->table_reference_map,
            'meta_keys_seen' => array_keys($this->meta_keys_seen),
        ];
    }

    private function import_counters(array $counters): void
    {
        foreach (['total', 'imported', 'skipped', 'errors', 'images_downloaded', 'images_deferred', 'comments_total', 'comments_imported', 'comments_skipped', 'settings_imported'] as $key) {
            $this->{$key} = (int) ($counters[$key] ?? 0);
        }
        $this->image_host_failures = array_map('intval', (array) ($counters['image_host_failures'] ?? []));
        $this->skip_reasons = array_map('intval', (array) ($counters['skip_reasons'] ?? []));
        $this->notices = array_map('intval', (array) ($counters['notices'] ?? []));
        $this->import_breakdown = array_map('intval', (array) ($counters['import_breakdown'] ?? [])) + $this->import_breakdown;
        $this->table_reference_map = array_map('intval', (array) ($counters['table_reference_map'] ?? []));
        $this->meta_keys_seen = array_fill_keys(array_map('strval', (array) ($counters['meta_keys_seen'] ?? [])), true);
    }

    /** Position, Zähler und Zustand in den Import-Log (die Übersicht zeigt so den Fortschritt). */
    private function save_step_state(\CMS\Database $db, string $p, array $state): void
    {
        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new \RuntimeException('CMS_Importer: Zustand nicht speicherbar: ' . json_last_error_msg());
        }
        $db->execute(
            "UPDATE {$p}import_log
             SET position = ?, items = ?, state_json = ?, total = ?, imported = ?, skipped = ?, errors = ?, images_downloaded = ?
             WHERE id = ?",
            [
                (int) $state['position'],
                (int) $state['items'],
                $json,
                $this->total,
                $this->imported,
                $this->skipped,
                $this->errors,
                $this->images_downloaded,
                $this->log_id,
            ]
        );
    }

    /** @return array<string, mixed>|null */
    private function load_step_state(\CMS\Database $db, string $p, int $log_id): ?array
    {
        if ($log_id <= 0) {
            return null;
        }
        try {
            $raw = $db->get_var("SELECT state_json FROM {$p}import_log WHERE id = ?", [$log_id]);
        } catch (\Throwable) {
            return null; // Spalte fehlt (Tabelle vor 4.3.0 und create_tables() noch nicht gelaufen)
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $state = json_decode($raw, true);

        return is_array($state) && isset($state['items'], $state['position']) ? $state : null;
    }

    /** Unbekannte Meta-Felder aller Schritte (für den Bericht am Ende). */
    private function load_unknown_meta(\CMS\Database $db, string $p): array
    {
        $rows = $db->get_results(
            "SELECT source_id, post_title, post_type, meta_key, meta_value FROM {$p}import_meta WHERE log_id = ? ORDER BY id",
            [$this->log_id]
        );

        return array_map(static fn (object $row): array => (array) $row, is_array($rows) ? $rows : []);
    }

    private function now(): float
    {
        return $this->clock !== null ? (float) ($this->clock)() : microtime(true);
    }

    // ── Private: Hilfsmethoden ────────────────────────────────────────────────

    private function reset_counters(): void
    {
        $this->total             = 0;
        $this->imported          = 0;
        $this->skipped           = 0;
        $this->errors            = 0;
        $this->images_downloaded = 0;
        $this->images_deferred   = 0;
        $this->image_budget_started = 0.0;
        $this->image_host_failures = [];
        $this->comments_total    = 0;
        $this->comments_imported = 0;
        $this->comments_skipped  = 0;
        $this->settings_imported = 0;
        $this->unknown_meta      = [];
        $this->meta_keys_seen    = [];
        $this->skip_reasons      = [];
        $this->notices           = [];
        $this->log_id            = 0;
        $this->table_reference_map = [];
        $this->import_breakdown = [
            'settings' => 0,
            'posts'  => 0,
            'pages'  => 0,
            'tables' => 0,
            'redirects' => 0,
            'comments' => 0,
            'others' => 0,
        ];
    }

    private function skip_item(string $reason): void
    {
        $reason = $this->normalize_skip_reason($reason);
        $this->skipped++;
        $this->skip_reasons[$reason] = (int) ($this->skip_reasons[$reason] ?? 0) + 1;
    }

    private function normalize_skip_reason(?string $reason): string
    {
        $reason = trim((string) $reason);
        return $reason !== '' ? $reason : 'Unbekannter Überspring-Grund';
    }

    /**
     * Galerie mit den Unterschriften ihrer Bilder; eine Unterschrift der ganzen Galerie folgt als Absatz (4.4.6).
     *
     * @return array<string, mixed>|list<array<string, mixed>>|null
     */
    private function build_gallery_block(\DOMElement $element): ?array
    {
        $images = [];
        $used = [];
        foreach ($element->getElementsByTagName('img') as $img) {
            $url = trim((string) $img->getAttribute('src'));
            if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
                continue;
            }
            $figcaption = $this->find_image_caption($img, $element);
            if ($figcaption !== null) {
                $used[spl_object_id($figcaption)] = $figcaption;
            }
            $caption = $figcaption !== null ? trim($this->get_inner_html($figcaption)) : '';
            $images[$url . "\n" . $caption] = ['file' => ['url' => $url], 'caption' => $caption];
        }
        if ($images === []) {
            return null;
        }

        $extra = [];
        foreach ($element->getElementsByTagName('figcaption') as $figcaption) {
            $text = trim($this->get_inner_html($figcaption));
            if (!isset($used[spl_object_id($figcaption)]) && $text !== '') {
                $extra[] = ['type' => 'paragraph', 'data' => ['text' => $text]];
            }
        }

        $urls = array_values($this->collect_image_urls_from_element($element));
        if (count($images) === 1) {
            $img = $this->find_first_descendant_tag($element, 'img');
            $block = $img instanceof \DOMElement ? $this->build_image_block($img, (string) reset($images)['caption']) : null;
        } else {
            $data = ['urls' => $urls];
            if (array_filter(array_column($images, 'caption')) !== []) {
                $data['images'] = array_values($images);
            }
            $block = ['type' => 'imageGallery', 'data' => $data];
        }

        return $extra === [] || $block === null ? $block : [$block, ...$extra];
    }

    /** Unterschrift der nächsten umschließenden figure, wenn sie nur dieses eine Bild enthält. */
    private function find_image_caption(\DOMElement $img, \DOMElement $root): ?\DOMElement
    {
        for ($node = $img->parentNode; $node instanceof \DOMElement; $node = $node->parentNode) {
            if (strtolower($node->tagName) === 'figure') {
                return $node->getElementsByTagName('img')->length === 1 ? $this->find_first_descendant_tag($node, 'figcaption') : null;
            }
            if ($node === $root) {
                break;
            }
        }

        return null;
    }

    /**
     * Bilder eines Elements, das nur aus Bildern besteht. Mit Text oder Unterschrift ist es kein Teil einer Bilderfolge.
     *
     * @return array<int, string>
     */
    private function extract_gallery_candidate_urls(\DOMElement $element): array
    {
        if (!in_array(strtolower($element->tagName), ['figure', 'div', 'p', 'ul', 'section'], true)
            || !$this->contains_only_images($element)
            || $this->get_text_outside_media($element, true) !== '') {
            return [];
        }
        if (in_array(strtolower($element->tagName), ['ul', 'section'], true) && !$this->is_gallery_element($element)) {
            return [];
        }

        return array_values($this->collect_image_urls_from_element($element));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function build_embed_block_from_url(string $url, string $caption = ''): ?array
    {
        $url = trim($url);
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        return [
            'type' => 'embed',
            'data' => [
                'service' => '',
                'source' => $url,
                'embed' => $url,
                'caption' => trim($caption),
                'width' => 640,
                'height' => 360,
            ],
        ];
    }

    /**
     * @return array<string, mixed>|list<array<string, mixed>>|null
     */
    private function build_container_block(\DOMElement $element): ?array
    {
        if ($this->is_gallery_element($element)) {
            return $this->build_gallery_block($element);
        }

        $iframes = $element->getElementsByTagName('iframe');
        if ($iframes->length > 0) {
            if ($iframes->length === 1 && $element->getElementsByTagName('img')->length === 0 && $this->get_text_outside_media($element) === '') {
                return $this->build_embed_block_from_url((string) $iframes->item(0)->getAttribute('src'), $this->extract_caption_from_element($element))
                    ?? $this->build_fallback_block($element);
            }

            // Rohes HTML verlöre den iframe bei der Ausgabe; daher die Blöcke im Container einzeln übernehmen.
            return $this->convert_dom_nodes_to_editorjs_blocks($element->childNodes);
        }

        if (strtolower($element->tagName) === 'section' && $element->getElementsByTagName('img')->length > 1 && $this->contains_only_images($element)) {
            return $this->build_gallery_block($element);
        }

        if ($this->has_meaningful_nested_blocks($element)) {
            $nested = $this->convert_dom_nodes_to_editorjs_blocks($element->childNodes);
            return count($nested) === 1 ? $nested[0] : $this->build_raw_block($this->get_outer_html($element));
        }

        return $this->build_fallback_block($element);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function build_fallback_block(\DOMElement $element): ?array
    {
        $html = trim($this->get_outer_html($element));
        if ($html === '') {
            return null;
        }

        return $this->build_raw_block($html);
    }

    /**
     * @return array<string, mixed>
     */
    private function build_raw_block(string $html): array
    {
        return [
            'type' => 'raw',
            'data' => [
                'html' => $html,
            ],
        ];
    }

    /** Galerie: nur Bilder (mit Unterschriften) und kein weiterer Text; sonst ginge er verloren (4.4.6). */
    private function is_gallery_element(\DOMElement $element): bool
    {
        if (!$this->contains_only_images($element)) {
            return false;
        }

        $class = ' ' . strtolower(trim((string) $element->getAttribute('class'))) . ' ';
        foreach (['wp-block-gallery', 'blocks-gallery-grid', 'gallery', 'gallery-grid', 'tiled-gallery'] as $name) {
            if (str_contains($class, ' ' . $name . ' ')) {
                return true;
            }
        }

        return in_array(strtolower($element->tagName), ['figure', 'div'], true) && count($this->collect_image_urls_from_element($element)) > 1;
    }

    /** Mindestens ein Bild, jedes mit übernehmbarer Adresse, und außer Unterschriften nichts anderes. */
    private function contains_only_images(\DOMElement $element): bool
    {
        $images = $element->getElementsByTagName('img');
        foreach ($images as $img) {
            if (!filter_var(trim((string) $img->getAttribute('src')), FILTER_VALIDATE_URL)) {
                return false;
            }
        }
        foreach (['iframe', 'video', 'audio', 'object', 'embed', 'form', 'table'] as $tag) {
            if ($element->getElementsByTagName($tag)->length > 0) {
                return false;
            }
        }

        return $images->length > 0 && $this->get_text_outside_media($element) === '';
    }

    /**
     * @return array<int, string>
     */
    private function collect_image_urls_from_element(\DOMElement $element): array
    {
        $urls = [];
        foreach ($element->getElementsByTagName('img') as $img) {
            if (!$img instanceof \DOMElement) {
                continue;
            }

            $url = trim((string) $img->getAttribute('src'));
            if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
                continue;
            }

            $urls[$url] = $url;
        }

        return array_values($urls);
    }

    private function extract_caption_from_element(\DOMElement $element): string
    {
        foreach ($element->getElementsByTagName('figcaption') as $caption) {
            if ($caption instanceof \DOMElement) {
                return trim($this->get_inner_html($caption));
            }
        }

        return '';
    }

    private function get_inner_html(\DOMElement $element): string
    {
        $html = '';
        foreach ($element->childNodes as $child) {
            $html .= $this->serialize_node_html($child);
        }

        return $html;
    }

    private function get_outer_html(\DOMNode $node): string
    {
        return $this->serialize_node_html($node);
    }

    private function serialize_node_html(?\DOMNode $node): string
    {
        if (!$node instanceof \DOMNode || !$node->ownerDocument instanceof \DOMDocument) {
            return '';
        }

        return $node->ownerDocument->saveHTML($node) ?: '';
    }

    /** Sichtbarer Text eines Elements ohne Medien; Bildunterschriften zählen nur mit `$withCaptions`. */
    private function get_text_outside_media(\DOMElement $element, bool $withCaptions = false): string
    {
        $clone = $element->cloneNode(true);
        if (!$clone instanceof \DOMElement) {
            return '';
        }

        foreach (['iframe', 'video', 'audio', 'script', 'style', ...($withCaptions ? [] : ['figcaption'])] as $tag) {
            foreach (iterator_to_array($clone->getElementsByTagName($tag)) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        return trim(str_replace("\u{00A0}", ' ', $clone->textContent));
    }

    private function find_first_descendant_tag(\DOMElement $element, string $tagName): ?\DOMElement
    {
        foreach ($element->getElementsByTagName($tagName) as $node) {
            if ($node instanceof \DOMElement) {
                return $node;
            }
        }

        return null;
    }

    private function has_meaningful_nested_blocks(\DOMElement $element): bool
    {
        foreach ($element->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }

            if (in_array(strtolower($child->tagName), ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'blockquote', 'pre', 'table', 'figure'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolve_single_file_link(\DOMElement $element): ?array
    {
        $anchors = $element->getElementsByTagName('a');
        if ($anchors->length !== 1) {
            return null;
        }

        $anchor = $anchors->item(0);
        if (!$anchor instanceof \DOMElement) {
            return null;
        }

        $href = trim((string) $anchor->getAttribute('href'));
        if ($href === '' || !filter_var($href, FILTER_VALIDATE_URL)) {
            return null;
        }

        // Steht noch etwas neben dem Link, bleibt der Absatz samt Link stehen (4.4.6).
        if ($this->get_text_outside_media($element, true) !== trim(str_replace("\u{00A0}", ' ', $anchor->textContent))) {
            return null;
        }
        foreach (['img', 'iframe', 'video', 'audio'] as $tag) {
            if ($element->getElementsByTagName($tag)->length > 0) {
                return null;
            }
        }

        $path = strtolower((string) parse_url($href, PHP_URL_PATH));
        if (!preg_match('/\.(pdf|docx?|xlsx?|pptx?|zip|rar|txt)$/i', $path)) {
            return null;
        }

        $name = trim($anchor->textContent ?? '') ?: basename($path);

        return [
            'type' => 'attaches',
            'data' => [
                'file' => [
                    'url' => $href,
                    'name' => $name,
                    'size' => 0,
                ],
                'title' => $name,
            ],
        ];
    }

    private function collect_media_candidates(array $item, string $featuredImage): array
    {
        $candidates = [];

        if ($featuredImage !== '') {
            $meta = $this->find_attachment_meta_for_url($featuredImage, (int) ($item['featured_image_wp_id'] ?? 0));
            $candidates[] = [
                'url' => $featuredImage,
                'alt' => $meta['alt_text'] ?? '',
                'caption' => $meta['caption'] ?? '',
                'title' => $meta['title'] ?? '',
            ];
        }

        foreach ($item['image_urls'] ?? [] as $url) {
            $meta = $this->find_attachment_meta_for_url((string) $url, 0);
            $candidates[] = [
                'url' => (string) $url,
                'alt' => $meta['alt_text'] ?? '',
                'caption' => $meta['caption'] ?? '',
                'title' => $meta['title'] ?? '',
            ];
        }

        $unique = [];
        foreach ($candidates as $candidate) {
            $key = $this->normalize_url_key((string) ($candidate['url'] ?? ''));
            if ($key === '' || isset($unique[$key])) {
                continue;
            }
            $unique[$key] = $candidate;
        }

        return array_values($unique);
    }

    private function find_attachment_meta_for_url(string $url, int $attachmentId): array
    {
        if ($attachmentId > 0 && isset($this->attachment_lookup[$attachmentId]) && is_array($this->attachment_lookup[$attachmentId])) {
            return $this->attachment_lookup[$attachmentId];
        }

        $key = $this->normalize_url_key($url);
        return $key !== '' && isset($this->attachment_by_url[$key]) && is_array($this->attachment_by_url[$key])
            ? $this->attachment_by_url[$key]
            : [];
    }

    private function index_attachments_by_url(array $attachments): array
    {
        $indexed = [];
        foreach ($attachments as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $key = $this->normalize_url_key((string) ($attachment['url'] ?? ''));
            if ($key === '') {
                continue;
            }
            $indexed[$key] = $attachment;
        }

        return $indexed;
    }

    private function normalize_url_key(string $url): string
    {
        return trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function rewrite_url_map(string $content, array $urlMap): string
    {
        if ($content === '' || $urlMap === []) {
            return $content;
        }

        foreach ($urlMap as $sourceUrl => $targetUrl) {
            $content = str_replace($sourceUrl, $targetUrl, $content);
        }

        return $content;
    }

    private function resolve_featured_image(string $featuredImage, array $urlMap, string $featuredLocalUrl): string
    {
        if ($featuredLocalUrl !== '') {
            return $featuredLocalUrl;
        }

        if ($featuredImage !== '' && isset($urlMap[$featuredImage])) {
            return (string) $urlMap[$featuredImage];
        }

        return $featuredImage;
    }

    private function rewrite_seo_image_urls(array $seo, array $urlMap, string $featuredImage): array
    {
        foreach (['og_image', 'twitter_image'] as $key) {
            $value = trim((string) ($seo[$key] ?? ''));
            if ($value !== '' && isset($urlMap[$value])) {
                $seo[$key] = $urlMap[$value];
            }
        }

        if (trim((string) ($seo['og_image'] ?? '')) === '' && $featuredImage !== '') {
            $seo['og_image'] = $featuredImage;
        }

        if (trim((string) ($seo['twitter_image'] ?? '')) === '' && $featuredImage !== '') {
            $seo['twitter_image'] = $featuredImage;
        }

        return $seo;
    }

    private function replace_table_shortcodes(\CMS\Database $db, string $p, string $content): string
    {
        if ($content === '' || !preg_match('/\[(?:table|tablepress)\s+id\s*=\s*["\']?(\d+)["\']?\s*\/?\]/i', $content)) {
            return $content;
        }

        return (string) preg_replace_callback(
            '/\[(?:table|tablepress)\s+id\s*=\s*["\']?(\d+)["\']?\s*\/?\]/i',
            function (array $matches) use ($db, $p): string {
                $legacyId = (string) ($matches[1] ?? '');
                if ($legacyId === '') {
                    return (string) ($matches[0] ?? '');
                }

                $tableId = $this->resolve_site_table_id($db, $p, $legacyId);
                return $tableId > 0 ? '[site-table id="' . $tableId . '"]' : (string) ($matches[0] ?? '');
            },
            $content
        );
    }

    private function resolve_site_table_id(\CMS\Database $db, string $p, string $legacyId): int
    {
        if (isset($this->table_reference_map[$legacyId])) {
            return (int) $this->table_reference_map[$legacyId];
        }

        $resolved = $this->find_mapped_table_id($db, $p, $legacyId);
        if ($resolved > 0) {
            $this->table_reference_map[$legacyId] = $resolved;
        }

        return $resolved;
    }

    /** Bereits importierte Tabelle zu einer TablePress-Nummer derselben WordPress-Website; 0 = keine. */
    private function find_mapped_table_id(\CMS\Database $db, string $p, string $legacyId): int
    {
        foreach (['source_reference' => $legacyId, 'source_wp_id' => (int) $legacyId] as $column => $value) {
            $rows = $db->get_results(
                "SELECT target_id, source_url
                 FROM {$p}import_items
                 WHERE source_type = ? AND {$column} = ? AND target_type = ?
                 ORDER BY id DESC",
                ['tablepress_table', $value, 'site_table']
            );
            foreach (is_array($rows) ? $rows : [] as $row) {
                if ((int) ($row->target_id ?? 0) > 0 && $this->mapping_belongs_to_source((string) ($row->source_url ?? ''))) {
                    return (int) $row->target_id;
                }
            }
        }

        return 0;
    }

    private function find_existing_mapping(\CMS\Database $db, string $p, string $sourceType, int $sourceWpId, ?string $sourceReference, string $targetType, bool $cleanupStale = false): ?array
    {
        if ($sourceWpId > 0) {
            $mapping = $this->find_existing_mapping_by_wp_id($db, $p, $sourceType, $sourceWpId, $targetType, $cleanupStale);
            if ($mapping !== null) {
                return $mapping;
            }
        }

        if ($sourceReference !== null && $sourceReference !== '') {
            $mapping = $this->find_existing_mapping_by_reference($db, $p, $sourceType, $sourceReference, $targetType, $cleanupStale);
            if ($mapping !== null) {
                return $mapping;
            }
        }

        return null;
    }

    private function find_existing_mapping_by_wp_id(\CMS\Database $db, string $p, string $sourceType, int $sourceWpId, string $targetType, bool $cleanupStale = false): ?array
    {
        if ($sourceWpId <= 0) {
            return null;
        }

        return $this->resolve_existing_mapping_rows($db, $p, $db->get_results(
            "SELECT id, target_id, target_slug, target_created, source_url
             FROM {$p}import_items
             WHERE source_type = ? AND source_wp_id = ? AND target_type = ?
             ORDER BY id DESC",
            [$sourceType, $sourceWpId, $targetType]
        ), $targetType, $cleanupStale);
    }

    private function find_existing_mapping_by_reference(\CMS\Database $db, string $p, string $sourceType, string $sourceReference, string $targetType, bool $cleanupStale = false): ?array
    {
        if ($sourceReference === '') {
            return null;
        }

        return $this->resolve_existing_mapping_rows($db, $p, $db->get_results(
            "SELECT id, target_id, target_slug, target_created, source_url
             FROM {$p}import_items
             WHERE source_type = ? AND source_reference = ? AND target_type = ?
             ORDER BY id DESC",
            [$sourceType, $sourceReference, $targetType]
        ), $targetType, $cleanupStale);
    }

    /**
     * Zuordnung, die dieser Import (log_id) selbst angelegt hat (Audit 4.3 REST-06). Nach einem Abbruch zwischen Eintrag und
     * gespeicherter Position steht sie schon, Position und Zähler aber nicht. Ein gelöschtes Ziel zählt als nicht vorhanden;
     * veraltete Zeilen werden hier nicht aufgeräumt.
     *
     * @return array{target_id:int,target_slug:string}|null null = in diesem Import noch nicht angelegt
     */
    private function find_mapping_created_in_this_import(\CMS\Database $db, string $p, string $sourceType, int $sourceWpId, ?string $sourceReference, string $targetType): ?array
    {
        if ($this->log_id <= 0) {
            return null;
        }

        if ($sourceWpId > 0) {
            $filter = 'source_wp_id = ?';
            $value = $sourceWpId;
        } elseif ($sourceReference !== null && $sourceReference !== '') {
            $filter = 'source_reference = ?';
            $value = $sourceReference;
        } else {
            return null;
        }

        return $this->resolve_existing_mapping_rows($db, $p, $db->get_results(
            "SELECT id, target_id, target_slug, target_created, source_url
             FROM {$p}import_items
             WHERE log_id = ? AND target_created = 1 AND source_type = ? AND target_type = ? AND {$filter}
             ORDER BY id DESC",
            [$this->log_id, $sourceType, $targetType, $value]
        ), $targetType, false);
    }

    /**
     * @param array<int, object> $rows Zeilen anderer WordPress-Websites zählen nicht (4.4.6)
     * @return array{target_id:int,target_slug:string,target_created:int}|null
     */
    private function resolve_existing_mapping_rows(\CMS\Database $db, string $p, array $rows, string $targetType, bool $cleanupStale): ?array
    {
        foreach ($rows as $row) {
            if (!$this->mapping_belongs_to_source((string) ($row->source_url ?? ''))) {
                continue;
            }
            $resolved = $this->resolve_mapping_target($db, $p, $targetType, (int) ($row->target_id ?? 0), (string) ($row->target_slug ?? ''));
            if ($resolved !== null) {
                if (
                    $cleanupStale
                    && ((int) ($row->target_id ?? 0) !== $resolved['target_id']
                    || (string) ($row->target_slug ?? '') !== $resolved['target_slug'])
                ) {
                    $update = [
                        'target_id' => $resolved['target_id'],
                        'target_slug' => $resolved['target_slug'],
                    ];
                    // Audit 4.3.6 AIHUB-01: Über den Slug auf ein anderes, schon vorhandenes Ziel umgebogen (das angelegte wurde
                    // gelöscht): dieses Ziel hat der Importer nicht angelegt.
                    if ((int) ($row->target_id ?? 0) !== $resolved['target_id']) {
                        $update['target_created'] = 0;
                    }
                    $db->update('import_items', $update, [
                        'id' => (int) ($row->id ?? 0),
                    ]);
                }

                $resolved['target_created'] = (int) ($row->target_created ?? 0) === 1 && (int) ($row->target_id ?? 0) === $resolved['target_id'] ? 1 : 0;

                return $resolved;
            }

            if ($cleanupStale && !empty($row->id)) {
                $db->delete('import_items', ['id' => (int) $row->id]);
            }
        }

        return null;
    }

    /**
     * @return array{target_id:int,target_slug:string}|null
     */
    private function resolve_mapping_target(\CMS\Database $db, string $p, string $targetType, int $targetId, string $targetSlug): ?array
    {
        return match ($targetType) {
            'post' => $this->resolve_content_target($db, $p . 'posts', 'slug', $targetId, $targetSlug, 'slug_en'),
            'page' => $this->resolve_content_target($db, $p . 'pages', 'slug', $targetId, $targetSlug, 'slug_en'),
            'comment' => $this->resolve_comment_target($db, $p, $targetId),
            'site_table' => $this->resolve_site_table_target($db, $p, $targetId, $targetSlug),
            'redirect' => $this->resolve_redirect_target($db, $p, $targetId, $targetSlug),
            default => null,
        };
    }

    /**
     * @return array{target_id:int,target_slug:string}|null
     */
    private function resolve_content_target(\CMS\Database $db, string $table, string $slugColumn, int $targetId, string $targetSlug, ?string $localizedSlugColumn = null): ?array
    {
        $localizedSlugColumn = $this->normalize_optional_slug_column($db, $table, $localizedSlugColumn);
        $slugSelect = $this->build_content_target_slug_select($slugColumn, $localizedSlugColumn);

        if ($targetId > 0) {
            $row = $db->get_row(
                "SELECT {$slugSelect} FROM {$table} WHERE id = ? LIMIT 1",
                [$targetId]
            );
            if ($row !== null) {
                $resolvedTargetSlug = $this->resolve_content_target_slug_from_row($row, $slugColumn, $localizedSlugColumn, $targetSlug);
                return [
                    'target_id' => (int) ($row->id ?? 0),
                    'target_slug' => $resolvedTargetSlug,
                ];
            }
        }

        if ($targetSlug !== '') {
            $query = "SELECT {$slugSelect} FROM {$table} WHERE {$slugColumn} = ?";
            $params = [$targetSlug];

            if ($localizedSlugColumn !== null) {
                $query .= " OR {$localizedSlugColumn} = ?";
                $params[] = $targetSlug;
            }

            $query .= ' LIMIT 1';

            $row = $db->get_row($query, $params);
            if ($row !== null) {
                $resolvedTargetSlug = $this->resolve_content_target_slug_from_row($row, $slugColumn, $localizedSlugColumn, $targetSlug);
                return [
                    'target_id' => (int) ($row->id ?? 0),
                    'target_slug' => $resolvedTargetSlug,
                ];
            }
        }

        return null;
    }

    private function normalize_optional_slug_column(\CMS\Database $db, string $table, ?string $localizedSlugColumn): ?string
    {
        $localizedSlugColumn = trim((string) $localizedSlugColumn);
        if ($localizedSlugColumn === '') {
            return null;
        }

        try {
            $stmt = $db->query("SHOW COLUMNS FROM {$table} LIKE '{$localizedSlugColumn}'");
            if ($stmt instanceof \PDOStatement && $stmt->fetch()) {
                return $localizedSlugColumn;
            }
        } catch (\Throwable) {
        }

        return null;
    }

    private function build_content_target_slug_select(string $slugColumn, ?string $localizedSlugColumn = null): string
    {
        $select = "id, {$slugColumn} AS target_slug";

        if ($localizedSlugColumn !== null) {
            $select .= ", {$localizedSlugColumn} AS target_localized_slug";
        }

        return $select;
    }

    private function resolve_content_target_slug_from_row(object $row, string $slugColumn, ?string $localizedSlugColumn, string $desiredSlug = ''): string
    {
        $primarySlug = trim((string) ($row->target_slug ?? $row->{$slugColumn} ?? ''));
        $localizedSlug = $localizedSlugColumn !== null
            ? trim((string) ($row->target_localized_slug ?? $row->{$localizedSlugColumn} ?? ''))
            : '';
        $desiredSlug = trim($desiredSlug);

        if ($desiredSlug !== '') {
            if ($localizedSlug !== '' && strcasecmp($localizedSlug, $desiredSlug) === 0) {
                return $localizedSlug;
            }

            if ($primarySlug !== '' && strcasecmp($primarySlug, $desiredSlug) === 0) {
                return $primarySlug;
            }
        }

        if ($primarySlug !== '') {
            return $primarySlug;
        }

        return $localizedSlug;
    }

    /**
     * @return array{target_id:int,target_slug:string}|null
     */
    private function resolve_site_table_target(\CMS\Database $db, string $p, int $targetId, string $targetSlug): ?array
    {
        if ($targetId > 0) {
            $row = $db->get_row(
                "SELECT id FROM {$p}site_tables WHERE id = ? LIMIT 1",
                [$targetId]
            );
            if ($row !== null) {
                return [
                    'target_id' => (int) ($row->id ?? 0),
                    'target_slug' => $targetSlug,
                ];
            }
        }

        if ($targetSlug !== '' && $this->has_table_slug_column($db, $p)) {
            $row = $db->get_row(
                "SELECT id, table_slug AS target_slug FROM {$p}site_tables WHERE table_slug = ? LIMIT 1",
                [$targetSlug]
            );
            if ($row !== null) {
                return [
                    'target_id' => (int) ($row->id ?? 0),
                    'target_slug' => (string) ($row->target_slug ?? ''),
                ];
            }
        }

        return null;
    }

    /**
     * @return array{target_id:int,target_slug:string}|null
     */
    private function resolve_redirect_target(\CMS\Database $db, string $p, int $targetId, string $targetSlug): ?array
    {
        if ($targetId > 0) {
            $row = $db->get_row(
                "SELECT id, source_path AS target_slug FROM {$p}redirect_rules WHERE id = ? LIMIT 1",
                [$targetId]
            );
            if ($row !== null) {
                return [
                    'target_id' => (int) ($row->id ?? 0),
                    'target_slug' => (string) ($row->target_slug ?? ''),
                ];
            }
        }

        if ($targetSlug !== '') {
            $row = $db->get_row(
                "SELECT id, source_path AS target_slug FROM {$p}redirect_rules WHERE source_path = ? LIMIT 1",
                [$targetSlug]
            );
            if ($row !== null) {
                return [
                    'target_id' => (int) ($row->id ?? 0),
                    'target_slug' => (string) ($row->target_slug ?? ''),
                ];
            }
        }

        return null;
    }

    /**
     * @return array{target_id:int,target_slug:string}|null
     */
    private function resolve_comment_target(\CMS\Database $db, string $p, int $targetId): ?array
    {
        if ($targetId <= 0) {
            return null;
        }

        $row = $db->get_row(
            "SELECT id FROM {$p}comments WHERE id = ? LIMIT 1",
            [$targetId]
        );

        if ($row === null) {
            return null;
        }

        return [
            'target_id' => (int) ($row->id ?? 0),
            'target_slug' => '',
        ];
    }

    /**
     * Import-Zuordnung anlegen oder aktualisieren. Audit 4.3 REST-06 (B): Mit `$required` (innerhalb von run_item_transaction())
     * wirft ein Fehler, damit der Eintrag zurückgenommen und vom Aufrufer als Fehler gezählt wird; sonst zählt er wie bisher.
     */
    private function store_import_item(\CMS\Database $db, string $p, array $payload, bool $required = false): void
    {
        $existing = null;
        $existingTargetCreated = null;
        $existingTargetId = null;
        if (!empty($payload['source_wp_id']) || !empty($payload['source_reference'])) {
            $byId = !empty($payload['source_wp_id']);
            $rows = $db->get_results(
                "SELECT id, target_id, target_created, source_url FROM {$p}import_items WHERE source_type = ? AND target_type = ? AND "
                    . ($byId ? 'source_wp_id = ?' : 'source_reference = ? AND target_id <=> ?') . ' ORDER BY id DESC',
                [(string) ($payload['source_type'] ?? ''), (string) ($payload['target_type'] ?? ''), ...($byId ? [(int) $payload['source_wp_id']] : [(string) $payload['source_reference'], $payload['target_id'] ?? null])]
            );
            foreach (is_array($rows) ? $rows : [] as $row) {
                // Dieselbe WordPress-ID auf einer anderen Website ist ein anderer Eintrag (4.4.6).
                if ($this->mapping_belongs_to_source((string) ($row->source_url ?? ''))) {
                    $existing = (int) ($row->id ?? 0);
                    $existingTargetCreated = isset($row->target_created) ? (int) $row->target_created : null;
                    $existingTargetId = (int) ($row->target_id ?? 0);
                    break;
                }
            }
        }

        // „Vom Importer angelegt“ bleibt nur für dasselbe Ziel erhalten (ein späterer Lauf findet es als vorhanden). Zeigt die
        // Zuordnung auf ein anderes, schon vorhandenes Ziel, gilt der angeforderte Wert; sonst löschte „Nur importierte
        // Tabellen löschen“ eine im CMS angelegte Tabelle (Audit 4.3.6 AIHUB-01).
        $requestedTargetCreated = isset($payload['target_created']) ? (int) $payload['target_created'] : 1;
        $sameTarget = $existingTargetId !== null && $existingTargetId === (int) ($payload['target_id'] ?? 0);
        $targetCreated = $existingTargetCreated === 1 && $sameTarget ? 1 : $requestedTargetCreated;

        $data = [
            'log_id' => $payload['log_id'] ?? null,
            'source_type' => (string) ($payload['source_type'] ?? ''),
            'source_wp_id' => !empty($payload['source_wp_id']) ? (int) $payload['source_wp_id'] : null,
            'source_reference' => $payload['source_reference'] ?? null,
            'source_slug' => $payload['source_slug'] ?? null,
            'source_url' => $payload['source_url'] ?? null,
            'target_type' => (string) ($payload['target_type'] ?? ''),
            'target_id' => !empty($payload['target_id']) ? (int) $payload['target_id'] : null,
            'target_created' => $targetCreated,
            'target_slug' => $payload['target_slug'] ?? null,
            'target_url' => $payload['target_url'] ?? null,
        ];

        if ($existing !== null) {
            $updated = $db->update('import_items', $data, ['id' => (int) $existing]);
            if ($updated === false && $required) {
                throw new \RuntimeException('Import-Zuordnung konnte nicht aktualisiert werden: ' . $db->last_error);
            }
            if ($updated === false) {
                $this->errors++;
                error_log('CMS_Importer: Import-Mapping konnte nicht aktualisiert werden: ' . $db->last_error);
            }
            return;
        }

        $insertedId = $db->insert('import_items', $data);
        if ($insertedId === false && $required) {
            throw new \RuntimeException('Import-Zuordnung konnte nicht gespeichert werden: ' . $db->last_error);
        }
        if ($insertedId === false) {
            $this->errors++;
            error_log('CMS_Importer: Import-Mapping konnte nicht gespeichert werden: ' . $db->last_error);
        }
    }

    /**
     * Audit 4.3 REST-06 (B): Inhalt, Schlagwörter, SEO-Metadaten und Import-Zuordnung eines Eintrags in einer Transaktion.
     * Bricht etwas dazwischen ab (Ausnahme, Fatal Error, Zeitlimit, getrennte Verbindung), bleibt nichts halb angelegt; das
     * Fortsetzen legt den Eintrag genau einmal an. Muster wie RedirectService::importCsv(): eine laufende Transaktion des
     * Aufrufers wird mitbenutzt (dann entscheidet der Aufrufer). Schemaänderungen (ALTER/CREATE, SHOW) und Bild-Downloads
     * gehören VOR den Aufruf: DDL beendet unter MySQL/MariaDB die Transaktion implizit.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function run_item_transaction(\CMS\Database $db, \Closure $work): mixed
    {
        // Über Database, damit eine nach langen Bild-Downloads getrennte Verbindung vor BEGIN geprüft und außerhalb der
        // Transaktion neu aufgebaut wird (ensureConnection; auch mit älteren Cores, deren getPdo() nicht prüft).
        $db->get_var('SELECT 1');
        $pdo = $db->getPdo();
        $owns = !$pdo->inTransaction() && $pdo->beginTransaction();
        try {
            $result = $work();
            if ($owns) {
                $pdo->commit();
            }

            return $result;
        } catch (\Throwable $e) {
            if ($owns) {
                try {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                } catch (\Throwable) {
                }
            }
            throw $e;
        }
    }

    private function save_seo_meta(string $contentType, int $contentId, array $seo): void
    {
        if ($contentId <= 0 || $this->seoRepository === null) {
            return;
        }

        // Zu lange Adressen lehnt der Core ab 4.4.6 ab. Der Inhalt soll trotzdem kommen; den Hinweis gibt long_url_notices().
        foreach ($this->long_seo_urls($seo) as $field) {
            $seo[$field] = '';
        }
        $this->seoRepository->saveContentMeta($contentType, $contentId, $seo);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function get_comment_candidates(array $item): array
    {
        $comments = $item['comments'] ?? [];
        if (!is_array($comments)) {
            return [];
        }

        return array_values(array_filter($comments, static fn(mixed $comment): bool => is_array($comment)));
    }

    private function build_comment_source_reference(array $item, array $comment): string
    {
        $commentId = (int) ($comment['comment_id'] ?? 0);
        if ($commentId > 0) {
            return 'wp-comment:' . (int) ($item['wp_id'] ?? 0) . ':' . $commentId;
        }

        return 'wp-comment:'
            . (int) ($item['wp_id'] ?? 0)
            . ':' . substr(hash('sha256',
                (string) ($comment['author_email'] ?? '')
                . '|'
                . (string) ($comment['author'] ?? '')
                . '|'
                . (string) ($comment['date'] ?? '')
                . '|'
                . (string) ($comment['content'] ?? '')
            ), 0, 32);
    }

    private function sanitize_imported_comment_author(string $author): string
    {
        $author = trim(\CMS\PlainText::stripTags($author));
        $author = $author !== '' ? $author : 'Gast';
        return $this->safe_substr($author, 0, 100);
    }

    private function sanitize_imported_comment_email(string $email): string
    {
        $email = trim($email);
        $validated = filter_var($email, FILTER_VALIDATE_EMAIL);

        if ($validated !== false) {
            return $this->safe_substr((string) $validated, 0, 150);
        }

        return $this->safe_substr($email, 0, 150);
    }

    private function sanitize_imported_comment_content(string $content): string
    {
        $originalContent = trim($content);
        if ($originalContent === '') {
            return '';
        }

        $cleanContent = $originalContent;
        if (class_exists('CMS\\Services\\PurifierService')) {
            try {
                $cleanContent = trim(\CMS\Services\PurifierService::getInstance()->purify($originalContent, 'strict'));
            } catch (\Throwable) {
                $cleanContent = $originalContent;
            }
        }

        if ($cleanContent === '') {
            $cleanContent = trim(strip_tags($originalContent));
        }

        return $cleanContent;
    }

    private function normalize_imported_comment_status(string $status): string
    {
        $status = strtolower(trim($status));

        return in_array($status, ['pending', 'approved', 'spam', 'trash'], true)
            ? $status
            : 'pending';
    }

    /**
     * Konto zu einem importierten Kommentar: nur über eine bestätigte E-Mail-Adresse. Anzeigenamen wählt jeder frei, und eine
     * unbestätigte Adresse gehört womöglich jemand anderem; der Kommentar stünde sonst in dessen Datenauskunft.
     */
    private function resolve_comment_user_id(\CMS\Database $db, string $p, array $comment): ?int
    {
        $email = trim((string) ($comment['author_email'] ?? ''));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $userId = (int) $db->get_var("SELECT id FROM {$p}users WHERE email = ? LIMIT 1", [$email]);

        return $userId > 0 && \CMS\Services\EmailVerificationService::getInstance()->matchableEmail($userId, $email) !== '' ? $userId : null;
    }

    private function ensure_category_id(\CMS\Database $db, string $p, string $name): ?int
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }

        $slug = $this->slugify($name);
        $existing = $db->get_var(
            "SELECT id FROM {$p}post_categories WHERE slug = ? LIMIT 1",
            [$slug]
        );

        if ($existing !== null) {
            return (int) $existing;
        }

        $created = $db->insert('post_categories', [
            'name' => $name,
            'slug' => $slug,
        ]);

        return $created !== false ? (int) $created : null;
    }

    private function normalize_tag_names(array $tags): array
    {
        $normalized = [];
        foreach ($tags as $tag) {
            $tag = trim(\CMS\PlainText::stripTags((string) $tag));
            if ($tag === '') {
                continue;
            }
            $normalized[$this->safe_lower($tag)] = $tag;
        }

        return array_values($normalized);
    }

    private function sync_post_tags(\CMS\Database $db, string $p, int $postId, array $tags): void
    {
        if ($postId <= 0 || $tags === []) {
            return;
        }

        foreach (array_unique(\CMS\Services\Content\PostTags::ensure($db, $tags)) as $tagId) {
            $relationExists = $db->get_var(
                "SELECT id FROM {$p}post_tag_rel WHERE post_id = ? AND tag_id = ? LIMIT 1",
                [$postId, (int) $tagId]
            );

            if ($relationExists === null) {
                $db->insert('post_tag_rel', [
                    'post_id' => $postId,
                    'tag_id' => (int) $tagId,
                ]);
            }

            $db->execute(
                "UPDATE {$p}post_tags
                 SET post_count = (
                     SELECT COUNT(*) FROM {$p}post_tag_rel WHERE tag_id = ?
                 )
                 WHERE id = ?",
                [(int) $tagId, (int) $tagId]
            );
        }
    }

    private function build_target_url(string $targetType, string $slug, int $targetId, string $date = '', string $locale = 'de'): ?string
    {
        if (!defined('SITE_URL')) {
            return null;
        }

        return match ($targetType) {
            'post' => class_exists('CMS\\Services\\PermalinkService')
                ? \CMS\Services\PermalinkService::getInstance()->buildPostUrlFromValues($slug, $date, $date, $locale)
                : rtrim(SITE_URL, '/') . '/blog/' . ltrim($slug, '/'),
            'page' => class_exists('CMS\\Services\\ContentLocalizationService')
                ? rtrim(SITE_URL, '/') . \CMS\Services\ContentLocalizationService::getInstance()->buildLocalizedPath('/' . ltrim($slug, '/'), $locale)
                : rtrim(SITE_URL, '/') . '/' . ltrim($slug, '/'),
            'site_table' => '[site-table id="' . $targetId . '"]',
            default => null,
        };
    }

    private function find_existing_table_id_by_slug(\CMS\Database $db, string $p, string $tableSlug): int
    {
        if (!$this->has_table_slug_column($db, $p)) {
            return 0;
        }

        return (int) ($db->get_var(
            "SELECT id FROM {$p}site_tables WHERE table_slug = ? LIMIT 1",
            [$tableSlug]
        ) ?? 0);
    }

    private function build_unique_table_slug(\CMS\Database $db, string $p, string $base): string
    {
        $baseSlug = $this->sanitize_slug($base !== '' ? $base : 'site-table');
        $slug = $baseSlug;
        $suffix = 2;

        while ($slug !== '' && $this->find_existing_table_id_by_slug($db, $p, $slug) > 0) {
            $slug = $baseSlug . '-' . $suffix;
            $suffix++;
        }

        return $slug !== '' ? $slug : 'site-table';
    }

    private function has_table_slug_column(\CMS\Database $db, string $p): bool
    {
        try {
            return $db->get_var("SHOW COLUMNS FROM {$p}site_tables LIKE 'table_slug'") !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    private function ensure_redirect_rule_tables(\CMS\Database $db, string $p): void
    {
        if (class_exists('CMS\\Services\\RedirectService')) {
            \CMS\Services\RedirectService::getInstance()->ensureTables();
            return;
        }

        $db->query(
            "CREATE TABLE IF NOT EXISTS {$p}redirect_rules (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                source_path VARCHAR(255) NOT NULL,
                target_url VARCHAR(500) NOT NULL,
                redirect_type SMALLINT NOT NULL DEFAULT 301,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                notes TEXT DEFAULT NULL,
                hits INT UNSIGNED NOT NULL DEFAULT 0,
                last_hit_at DATETIME DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY idx_source_path (source_path),
                INDEX idx_active (is_active)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    private function normalize_import_redirect_source_path(string $source): string
    {
        $source = trim(html_entity_decode($source, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($source === '') {
            return '';
        }

        if (($pos = strpos($source, '?')) !== false) {
            $source = substr($source, 0, $pos);
        }

        if (filter_var($source, FILTER_VALIDATE_URL) !== false) {
            $source = (string) parse_url($source, PHP_URL_PATH);
        }

        $source = '/' . ltrim($source, '/');
        if ($source !== '/') {
            $source = rtrim($source, '/');
        }

        return $source;
    }

    private function normalize_import_redirect_target(string $target): string
    {
        $target = trim(html_entity_decode($target, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($target === '') {
            return '';
        }

        if (filter_var($target, FILTER_VALIDATE_URL) !== false) {
            return $target;
        }

        return $this->normalize_import_redirect_source_path($target);
    }

    private function normalize_import_redirect_type(int $type): int
    {
        return in_array($type, [301, 302], true) ? $type : 301;
    }

    private function ensure_unique_filename(string $filename, string $url, array &$usedNames): string
    {
        $filename = $filename !== '' ? $filename : 'image-' . substr(hash('sha256', $url), 0, 12) . '.jpg';
        $name = pathinfo($filename, PATHINFO_FILENAME);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $candidate = $filename;
        $suffix = 2;

        while (isset($usedNames[$candidate])) {
            $candidate = $name . '-' . $suffix . ($ext !== '' ? '.' . $ext : '');
            $suffix++;
        }

        $usedNames[$candidate] = true;
        return $candidate;
    }

    private function urls_match(string $left, string $right): bool
    {
        return $left !== '' && $right !== '' && $this->normalize_url_key($left) === $this->normalize_url_key($right);
    }

    private function looks_like_image_url(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        return preg_match('/\.(jpe?g|png|gif|webp|bmp|avif)(?:$|\?)/i', $path) === 1;
    }

    private function default_seo_payload(): array
    {
        return [
            'canonical_url' => '',
            'robots_index' => true,
            'robots_follow' => true,
            'og_title' => '',
            'og_description' => '',
            'og_image' => '',
            'og_type' => 'article',
            'twitter_card' => 'summary_large_image',
            'twitter_title' => '',
            'twitter_description' => '',
            'twitter_image' => '',
            'focus_keyphrase' => '',
            'schema_type' => 'WebPage',
            'sitemap_priority' => '',
            'sitemap_changefreq' => '',
            'hreflang_group' => '',
        ];
    }

    private function should_ignore_existing_source_mapping(?array $mapping, string $desiredSlug, ?string $sourceReference = null): bool
    {
        if (!is_array($mapping)) {
            return false;
        }

        $mappedSlug = trim((string) ($mapping['target_slug'] ?? ''));
        $desiredSlug = trim($desiredSlug);

        if ($mappedSlug === '' || $desiredSlug === '' || strcasecmp($mappedSlug, $desiredSlug) === 0) {
            return false;
        }

        foreach ($this->build_localized_merge_slug_candidates((string) ($sourceReference ?? ''), $mappedSlug) as $candidate) {
            if (strcasecmp($candidate, $desiredSlug) === 0) {
                return true;
            }
        }

        foreach ($this->build_localized_merge_slug_candidates((string) ($sourceReference ?? ''), $desiredSlug) as $candidate) {
            if (strcasecmp($candidate, $mappedSlug) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{target_id:int,target_slug:string} $localizedTarget
     */
    private function import_into_localized_post(\CMS\Database $db, string $p, array $item, string $sourceType, ?string $sourceReference, array $localizedTarget, string $baseSlug, string $locale, bool $isCustomType): void
    {
        $targetId = (int) ($localizedTarget['target_id'] ?? 0);
        $targetSlug = trim((string) ($localizedTarget['target_slug'] ?? $baseSlug));
        if ($targetId <= 0 || $targetSlug === '') {
            return;
        }

        $prepared = $this->prepare_content_payload($db, $p, $item, 'post', $targetSlug);
        $updatedAt = $this->resolve_original_updated_at($item, $this->resolve_original_created_at($item));

        try {
            $this->ensure_localized_content_columns($db, $p, 'post');
            \CMS\Services\PostRevisionService::getInstance(); // wie bei Seiten: Schemaprüfung vor der Transaktion
            // Audit 4.3 REST-06 (B): Übersetzung und Zuordnung in einer Transaktion.
            $this->run_item_transaction($db, function () use ($db, $p, $item, $sourceType, $sourceReference, $targetId, $baseSlug, $locale, $prepared, $updatedAt): int {
                // Eine vorhandene englische Fassung bleibt als Revision erhalten, bevor sie überschrieben wird (4.4.6).
                if ($this->has_english_version($db, $p . 'posts', $targetId) && !\CMS\Services\PostRevisionService::getInstance()->captureBaseline($targetId, null, false)) {
                    throw new \RuntimeException('Revision der vorhandenen englischen Fassung nicht möglich.');
                }
                $updated = $db->update('posts', [
                    'slug_en' => $baseSlug,
                    'title_en' => $this->sanitize_title((string) ($item['title'] ?? '')),
                    'content_en' => $prepared['content'],
                    'excerpt_en' => $prepared['excerpt'],
                    'updated_at' => $updatedAt,
                ], [
                    'id' => $targetId,
                ]);

                if ($updated === false) {
                    throw new \RuntimeException($db->last_error !== '' ? $db->last_error : 'Update lokalisierter Post-Inhalte fehlgeschlagen.');
                }

                $this->store_import_item($db, $p, [
                    'log_id' => $this->log_id,
                    'source_type' => $sourceType,
                    'source_wp_id' => (int) ($item['wp_id'] ?? 0),
                    'source_reference' => $sourceReference,
                    'source_slug' => (string) ($item['slug'] ?? ''),
                    'source_url' => $this->item_source_url($item),
                    'target_type' => 'post',
                    'target_id' => $targetId,
                    'target_created' => 0,
                    'target_slug' => $baseSlug,
                    'target_url' => $this->build_target_url('post', $baseSlug, $targetId, (string) ($item['date'] ?? ''), $locale),
                ], true);

                return $targetId;
            });
            $this->imported++;
            $this->add_notices($this->item_notices($item, $isCustomType));
            $this->import_breakdown[$isCustomType ? 'others' : 'posts']++;
            $this->collect_taxonomy_fallback_meta($item, 'post');
            $this->collect_unknown_meta($item);
            $this->import_comments_for_post($db, $p, $item, $targetId, $baseSlug, (string) ($item['date'] ?? ''), $locale);
        } catch (\Throwable $e) {
            $this->errors++;
            error_log('CMS_Importer: Lokalisierter Post-Import fehlgeschlagen: ' . $e->getMessage() . ' – Titel: ' . (string) ($item['title'] ?? ''));
        }
    }

    /**
     * @param array{target_id:int,target_slug:string} $localizedTarget
     */
    private function import_into_localized_page(\CMS\Database $db, string $p, array $item, ?string $sourceReference, array $localizedTarget, string $baseSlug, string $locale): void
    {
        $targetId = (int) ($localizedTarget['target_id'] ?? 0);
        $targetSlug = trim((string) ($localizedTarget['target_slug'] ?? $baseSlug));
        if ($targetId <= 0 || $targetSlug === '') {
            return;
        }

        $prepared = $this->prepare_content_payload($db, $p, $item, 'page', $targetSlug);
        $updatedAt = $this->resolve_original_updated_at($item, $this->resolve_original_created_at($item));

        try {
            $this->ensure_localized_content_columns($db, $p, 'page');
            // Der erste Aufruf nach einem Update prüft das Schema; DDL in der Transaktion würde sie beenden.
            \CMS\PageManager::instance();
            // Audit 4.3 REST-06 (B): Übersetzung und Zuordnung in einer Transaktion.
            $this->run_item_transaction($db, function () use ($db, $p, $item, $sourceReference, $targetId, $baseSlug, $locale, $prepared, $updatedAt): int {
                // Eine vorhandene englische Fassung bleibt als Revision erhalten, bevor sie überschrieben wird (4.4.6).
                if ($this->has_english_version($db, $p . 'pages', $targetId) && !\CMS\PageManager::instance()->captureRevision($targetId)) {
                    throw new \RuntimeException('Revision der vorhandenen englischen Fassung nicht möglich.');
                }
                $updated = $db->update('pages', [
                    'slug_en' => $baseSlug,
                    'title_en' => $this->sanitize_title((string) ($item['title'] ?? '')),
                    'content_en' => $prepared['content'],
                    'updated_at' => $updatedAt,
                ], [
                    'id' => $targetId,
                ]);

                if ($updated === false) {
                    throw new \RuntimeException($db->last_error !== '' ? $db->last_error : 'Update lokalisierter Seiten-Inhalte fehlgeschlagen.');
                }

                $this->store_import_item($db, $p, [
                    'log_id' => $this->log_id,
                    'source_type' => 'page',
                    'source_wp_id' => (int) ($item['wp_id'] ?? 0),
                    'source_reference' => $sourceReference,
                    'source_slug' => (string) ($item['slug'] ?? ''),
                    'source_url' => $this->item_source_url($item),
                    'target_type' => 'page',
                    'target_id' => $targetId,
                    'target_created' => 0,
                    'target_slug' => $baseSlug,
                    'target_url' => $this->build_target_url('page', $baseSlug, $targetId, (string) ($item['date'] ?? ''), $locale),
                ], true);

                return $targetId;
            });
            $this->imported++;
            $this->add_notices($this->item_notices($item, false));
            $this->import_breakdown['pages']++;
            $this->collect_taxonomy_fallback_meta($item, 'page');
            $this->collect_unknown_meta($item);
            $this->skip_item_comments($item);
        } catch (\Throwable $e) {
            $this->errors++;
            error_log('CMS_Importer: Lokalisierter Seiten-Import fehlgeschlagen: ' . $e->getMessage() . ' – Titel: ' . (string) ($item['title'] ?? ''));
        }
    }

    private function has_english_version(\CMS\Database $db, string $table, int $id): bool
    {
        $row = $db->get_row("SELECT title_en, content_en FROM {$table} WHERE id = ? LIMIT 1", [$id]);

        return $row !== null && (trim((string) ($row->title_en ?? '')) !== '' || !$this->is_empty_content((string) ($row->content_en ?? '')));
    }

    private function build_locale_specific_slug(string $slug, string $locale): string
    {
        $slug = $this->preserve_source_slug($slug);
        $locale = strtolower(trim($locale));

        if ($slug === '' || $locale === '' || $locale === 'de') {
            return $slug;
        }

        if (preg_match('/(?:-|_)' . preg_quote($locale, '/') . '$/i', $slug) === 1) {
            return $slug;
        }

        return $this->preserve_source_slug($slug . '-' . $locale);
    }

    private function should_ignore_item_by_en_slug(array $item): bool
    {
        if ($this->resolve_item_locale($item) === 'en') {
            return true;
        }

        $translationPriority = strtolower(trim((string) ($item['translation_priority'] ?? '')));
        if ($translationPriority !== '' && str_ends_with($translationPriority, '-en')) {
            return true;
        }

        foreach ([(string) ($item['link'] ?? ''), (string) ($item['guid'] ?? ''), (string) ($item['slug'] ?? '')] as $candidate) {
            if ($this->contains_en_path_segment($candidate)) {
                return true;
            }
        }

        return false;
    }

    private function contains_en_path_segment(string $candidate): bool
    {
        $candidate = trim(html_entity_decode($candidate, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($candidate === '') {
            return false;
        }

        $path = filter_var($candidate, FILTER_VALIDATE_URL) !== false
            ? (string) parse_url($candidate, PHP_URL_PATH)
            : $candidate;

        $segments = array_values(array_filter(
            explode('/', trim($path, '/')),
            static fn(string $segment): bool => trim($segment) !== ''
        ));

        foreach ($segments as $segment) {
            if (strtolower(trim($segment)) === 'en') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function build_localized_merge_slug_candidates(string $sourceReference, string $fallbackSlug = ''): array
    {
        $candidates = [];

        $referenceSlug = $this->extract_reference_slug($sourceReference);
        foreach ([$referenceSlug, trim($fallbackSlug)] as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '') {
                continue;
            }

            $variants = [$candidate];

            if (preg_match('/^(.*?)[-_]en$/i', $candidate, $matches) === 1 && trim((string) ($matches[1] ?? '')) !== '') {
                $variants[] = trim((string) $matches[1]);
            }

            if (preg_match('/^en[-_](.+)$/i', $candidate, $matches) === 1 && trim((string) ($matches[1] ?? '')) !== '') {
                $variants[] = trim((string) $matches[1]);
            }

            foreach ($variants as $variant) {
                $normalized = $this->preserve_source_slug($variant);
                if ($normalized !== '') {
                    $candidates[$normalized] = $normalized;
                }
            }
        }

        return array_values($candidates);
    }

    private function extract_reference_slug(string $sourceReference): string
    {
        $sourceReference = trim($sourceReference, '/');
        if ($sourceReference === '') {
            return '';
        }

        $segments = array_values(array_filter(explode('/', $sourceReference), static fn(string $segment): bool => trim($segment) !== ''));
        if ($segments === []) {
            return '';
        }

        return (string) end($segments);
    }

    private function ensure_localized_content_columns(\CMS\Database $db, string $p, string $targetType): void
    {
        $definitions = $targetType === 'post'
            ? [
                'slug_en' => "ALTER TABLE {$p}posts ADD COLUMN slug_en VARCHAR(255) DEFAULT NULL AFTER slug",
                'title_en' => "ALTER TABLE {$p}posts ADD COLUMN title_en VARCHAR(255) DEFAULT NULL AFTER title",
                'content_en' => "ALTER TABLE {$p}posts ADD COLUMN content_en LONGTEXT DEFAULT NULL AFTER content",
                'excerpt_en' => "ALTER TABLE {$p}posts ADD COLUMN excerpt_en TEXT DEFAULT NULL AFTER excerpt",
            ]
            : [
                'slug_en' => "ALTER TABLE {$p}pages ADD COLUMN slug_en VARCHAR(200) DEFAULT NULL AFTER slug",
                'title_en' => "ALTER TABLE {$p}pages ADD COLUMN title_en VARCHAR(255) DEFAULT NULL AFTER title",
                'content_en' => "ALTER TABLE {$p}pages ADD COLUMN content_en LONGTEXT DEFAULT NULL AFTER content",
            ];

        $table = $targetType === 'post' ? $p . 'posts' : $p . 'pages';

        foreach ($definitions as $column => $sql) {
            try {
                $stmt = $db->query("SHOW COLUMNS FROM {$table} LIKE '{$column}'");
                if ($stmt instanceof \PDOStatement && !$stmt->fetch()) {
                    $db->query($sql);
                }
            } catch (\Throwable $e) {
                error_log(sprintf('CMS_Importer: ensure_localized_content_columns(%s.%s) warning: %s', $table, $column, $e->getMessage()));
            }
        }
    }

    private function safe_substr(string $value, int $start, int $length): string
    {
        if (function_exists('mb_substr')) {
            return (string) mb_substr($value, $start, $length);
        }

        return substr($value, $start, $length);
    }

    private function safe_lower(string $value): string
    {
        if (function_exists('mb_strtolower')) {
            return (string) mb_strtolower($value);
        }

        return strtolower($value);
    }
}