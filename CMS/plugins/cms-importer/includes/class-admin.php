<?php
/**
 * CMS WordPress Importer – Admin-Klasse
 *
 * Registriert die Admin-Seite und verarbeitet Upload + AJAX-Import.
 * Unterstützt:
 * - Direkten Datei-Upload (AJAX + Sync-Fallback)
 * - Auswahl vorhandener Dateien aus uploads/import/, wp_import_files/ und wp_import/
 * - Bilddownload per Inhalts-Slug mit URL-Umschreibung
 *
 * @package CMS_Importer
 * @since   1.2.0
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (defined('CMS_IMPORTER_ADMIN_CLASS_LOADED') || class_exists('CMS_Importer_Admin', false)) {
    return;
}

define('CMS_IMPORTER_ADMIN_CLASS_LOADED', true);

require_once __DIR__ . '/trait-admin-cleanup.php';

class CMS_Importer_Admin
{
    use CMS_Importer_Admin_Cleanup_Trait;

    private static ?self $instance = null;

    /** Unterseite mit Upload und Ordner-Import (bis 3.0.3 die Hauptseite). */
    public const PAGE_IMPORT = 'cms-importer-import';

    /** Maximale Upload-Größe (50 MB) */
    private const MAX_UPLOAD_MB = 50;

    /** Erlaubte MIME-Typen für XML-/JSON-Uploads */
    private const ALLOWED_MIMES = ['text/xml', 'application/xml', 'application/rss+xml', 'application/json', 'text/json', 'text/plain'];

    /** Erlaubte Import-Dateiendungen */
    private const ALLOWED_EXTENSIONS = ['xml', 'json'];

    /** Maximaler Header-Sample für Heuristikprüfungen */
    private const MAX_IMPORT_INSPECTION_BYTES = 262144;

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {}

    // ── Hook-Registrierung ────────────────────────────────────────────────────

    public function register_pages(): void
    {
        if (!class_exists('CMS\Hooks')) {
            return;
        }

        // Hauptmenü registrieren (Ziel: Übersicht nach dem Plugin-Layout-Vertrag 4.0.0)
        add_menu_page(
            'WordPress Importer',
            '365CMS | WP Importer',
            'admin',
            'cms-importer',
            [$this, 'render_overview_page'],
            'ti ti-file-import',
            80
        );

        // Untermenü: Übersicht (erster Menüpunkt)
        add_submenu_page(
            'cms-importer',
            'WordPress Importer – Übersicht',
            'Übersicht',
            'admin',
            'cms-importer',
            [$this, 'render_overview_page']
        );

        // Untermenü: Import
        add_submenu_page(
            'cms-importer',
            'WordPress Importer – Import',
            'Import',
            'admin',
            self::PAGE_IMPORT,
            [$this, 'render_import_page']
        );

        // Untermenü: Protokoll
        add_submenu_page(
            'cms-importer',
            'Import-Protokoll',
            'Protokoll',
            'admin',
            'cms-importer-log',
            [$this, 'render_log_page']
        );

        // AJAX-Anfragen und Bericht-Downloads verarbeitet render_import_page() selbst (POST `cms_action`, GET
        // `action=download_report`); der Kern kennt keine `admin_ajax_*`-Hooks (Audit 4.2.0, AP-13).

        // Import-Ordner sicherstellen
        $this->ensure_import_dir();
    }

    // ── Seiten-Renderer ───────────────────────────────────────────────────────

    /**
     * Übersicht (Hauptseite): Schnellaktionen, System-Check und letzte Importe.
     * Formulare und Bericht-Downloads, die noch auf die alte Hauptseite zielen, verarbeitet weiter die Import-Seite.
     */
    public function render_overview_page(): void
    {
        $isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        if ($isPost || (string) ($_GET['action'] ?? '') === 'download_report') {
            $this->render_import_page();
            return;
        }

        $this->render_in_workspace('cms-importer', function (): void {
            $data = $this->overview_data();
            echo function_exists('cms_plugin_dashboard')
                ? cms_plugin_dashboard($data)
                : '<p><a class="btn btn-primary" href="/admin/plugins/cms-importer/' . self::PAGE_IMPORT . '">Import starten</a></p>';
        });
    }

    /**
     * Rahmen des einheitlichen Plugin-Layouts (Kopfzeile, Plugin-Menü, Inhalt) um eine Seite legen.
     * Ohne Core-Partial (ältere Cores) erscheint die Seite unverändert.
     */
    private function render_in_workspace(string $active, callable $render): void
    {
        if (!function_exists('cms_plugin_workspace_open')) {
            $render();
            return;
        }

        echo cms_plugin_workspace_open($this->workspace_args($active));
        $render();
        echo cms_plugin_workspace_close();
    }

    /**
     * @return array<string, mixed>
     */
    private function workspace_args(string $active): array
    {
        $logs = $this->get_recent_logs(1);
        $last = $logs[0] ?? null;
        $files = $this->scan_import_folder();
        $lastErrors = $last !== null ? (int) ($last->errors ?? 0) : 0;
        $lastStarted = $last !== null ? strtotime((string) ($last->started_at ?? '')) : false;

        return [
            'plugin' => 'cms-importer',
            'title' => '365CMS | WP Importer',
            'icon' => 'ti ti-file-import',
            'version' => CMS_IMPORTER_VERSION,
            'description' => 'WordPress-Exporte (WXR/JSON) mit Bildern, SEO-Daten, Tabellen und Weiterleitungen nach 365CMS übernehmen.',
            'stats' => [
                ['label' => 'Importe', 'value' => $this->count_logs(), 'icon' => 'ti ti-history', 'url' => '/admin/plugins/cms-importer/cms-importer-log'],
                ['label' => 'Dateien bereit', 'value' => count($files), 'icon' => 'ti ti-files', 'url' => '/admin/plugins/cms-importer/' . self::PAGE_IMPORT],
                ['label' => 'Letzter Import', 'value' => $lastStarted !== false ? date('d.m.Y', $lastStarted) : '–', 'icon' => 'ti ti-clock'],
                ['label' => 'Fehler (letzter Import)', 'value' => $lastErrors, 'icon' => 'ti ti-alert-triangle', 'tone' => $lastErrors > 0 ? 'danger' : ''],
            ],
            'nav' => [
                ['slug' => 'cms-importer', 'label' => 'Übersicht', 'url' => '/admin/plugins/cms-importer/cms-importer', 'icon' => 'ti ti-layout-dashboard', 'active' => $active === 'cms-importer'],
                ['slug' => self::PAGE_IMPORT, 'label' => 'Import', 'url' => '/admin/plugins/cms-importer/' . self::PAGE_IMPORT, 'icon' => 'ti ti-file-import', 'badge' => count($files), 'active' => $active === self::PAGE_IMPORT],
                ['slug' => 'cms-importer-log', 'label' => 'Protokoll', 'url' => '/admin/plugins/cms-importer/cms-importer-log', 'icon' => 'ti ti-list-details', 'active' => $active === 'cms-importer-log'],
            ],
            'nav_explicit' => true,
        ];
    }

    /**
     * Daten der Übersicht für cms_plugin_dashboard().
     *
     * @return array<string, mixed>
     */
    private function overview_data(): array
    {
        $importUrl = '/admin/plugins/cms-importer/' . self::PAGE_IMPORT;
        $logUrl = '/admin/plugins/cms-importer/cms-importer-log';
        $files = $this->scan_import_folder();

        $actions = [
            ['label' => 'Datei hochladen und importieren', 'url' => $importUrl, 'icon' => 'ti ti-upload', 'primary' => true, 'description' => 'WXR- oder JSON-Export hochladen, Vorschau prüfen, importieren.'],
            ['label' => 'Aus Import-Ordner', 'url' => $importUrl, 'icon' => 'ti ti-folder-open', 'description' => count($files) . ' Datei(en) in uploads/import/ und den WordPress-Exportordnern.'],
            ['label' => 'Import-Protokoll', 'url' => $logUrl, 'icon' => 'ti ti-list-details', 'description' => 'Ergebnisse, Laufzeiten und Meta-Berichte aller Importe.'],
            ['label' => 'Bereinigung', 'url' => $importUrl, 'icon' => 'ti ti-eraser', 'description' => 'Importierte Beiträge, Seiten, SEO-Daten oder Tabellen gezielt entfernen.'],
        ];

        $checks = [];
        $tableOk = $this->import_table_exists();
        $checks[] = $tableOk
            ? ['label' => 'Protokoll-Tabelle', 'status' => 'ok', 'value' => 'import_log vorhanden']
            : ['label' => 'Protokoll-Tabelle', 'status' => 'warning', 'value' => 'fehlt', 'hint' => 'Wird beim ersten Import angelegt.'];

        $importDir = rtrim($this->get_import_dir(), '/\\');
        if ($importDir === '') {
            $checks[] = ['label' => 'Import-Ordner', 'status' => 'info', 'value' => 'UPLOAD_PATH nicht gesetzt'];
        } elseif (!is_dir($importDir)) {
            $checks[] = ['label' => 'Import-Ordner', 'status' => 'warning', 'value' => 'fehlt', 'hint' => 'Wird beim nächsten Aufruf einer Importer-Seite angelegt; sonst Schreibrechte für uploads/ prüfen.'];
        } else {
            $checks[] = is_writable($importDir)
                ? ['label' => 'Import-Ordner', 'status' => 'ok', 'value' => 'beschreibbar']
                : ['label' => 'Import-Ordner', 'status' => 'error', 'value' => 'nicht beschreibbar', 'hint' => 'Schreibrechte für uploads/import/ setzen.'];
        }

        $checks[] = class_exists('XMLReader') && function_exists('simplexml_load_string')
            ? ['label' => 'XML-Unterstützung', 'status' => 'ok', 'value' => 'XMLReader, SimpleXML']
            : ['label' => 'XML-Unterstützung', 'status' => 'error', 'value' => 'PHP-Erweiterung fehlt', 'hint' => 'xmlreader und simplexml werden für WXR-Dateien benötigt.'];

        $uploadLimit = $this->ini_bytes((string) ini_get('upload_max_filesize'));
        $postLimit = $this->ini_bytes((string) ini_get('post_max_size'));
        $effective = min($uploadLimit > 0 ? $uploadLimit : PHP_INT_MAX, $postLimit > 0 ? $postLimit : PHP_INT_MAX);
        $limitMb = $effective === PHP_INT_MAX ? self::MAX_UPLOAD_MB : (int) floor($effective / 1048576);
        $checks[] = $limitMb >= self::MAX_UPLOAD_MB
            ? ['label' => 'Upload-Grenze', 'status' => 'ok', 'value' => $limitMb . ' MB']
            : ['label' => 'Upload-Grenze', 'status' => 'warning', 'value' => $limitMb . ' MB', 'hint' => 'Größere Exporte über den Import-Ordner einlesen (Plugin-Grenze ' . self::MAX_UPLOAD_MB . ' MB).'];

        $checks[] = function_exists('curl_init') || ini_get('allow_url_fopen')
            ? ['label' => 'Bilddownload', 'status' => 'ok', 'value' => function_exists('curl_init') ? 'cURL' : 'allow_url_fopen']
            : ['label' => 'Bilddownload', 'status' => 'warning', 'value' => 'nicht möglich', 'hint' => 'cURL oder allow_url_fopen aktivieren, damit Bilder übernommen werden.'];

        $items = [];
        foreach ($this->get_recent_logs(6) as $log) {
            $errors = (int) ($log->errors ?? 0);
            $started = strtotime((string) ($log->started_at ?? ''));
            $items[] = [
                'title' => (string) ($log->filename ?? 'Import'),
                'url' => $logUrl,
                'meta' => ($started !== false ? date('d.m.Y, H:i', $started) . ' · ' : '')
                    . (int) ($log->imported ?? 0) . ' von ' . (int) ($log->total ?? 0) . ' importiert',
                'badge' => $errors > 0 ? $errors . ' Fehler' : (!empty($log->aborted) ? 'abgebrochen' : (empty($log->finished_at) ? 'läuft/abgebrochen' : 'OK')),
                'tone' => $errors > 0 ? 'danger' : (empty($log->finished_at) ? 'warning' : 'success'),
            ];
        }

        return [
            'actions' => $actions,
            'checks' => $checks,
            'activity' => [
                'heading' => 'Letzte Importe',
                'items' => $items,
                'empty' => 'Noch keine Importe durchgeführt.',
                'more_url' => $logUrl,
                'more_label' => 'Zum Protokoll',
            ],
        ];
    }

    private function count_logs(): int
    {
        if (!class_exists('CMS\Database')) {
            return 0;
        }
        try {
            $db = CMS\Database::instance();
            $p = $db->getPrefix();

            return (int) ($db->get_var("SELECT COUNT(*) FROM {$p}import_log") ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function import_table_exists(): bool
    {
        if (!class_exists('CMS\Database')) {
            return false;
        }
        try {
            $db = CMS\Database::instance();
            $p = $db->getPrefix();
            $db->get_var("SELECT 1 FROM {$p}import_log LIMIT 1");

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function ini_bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return 0;
        }
        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /** Wirksame Grenze für einen Upload: die kleinste aus Plugin, upload_max_filesize und post_max_size. */
    private function max_upload_bytes(): int
    {
        return min(array_filter([
            self::MAX_UPLOAD_MB * 1048576,
            $this->ini_bytes((string) ini_get('upload_max_filesize')),
            $this->ini_bytes((string) ini_get('post_max_size')),
        ], static fn (int $limit): bool => $limit > 0));
    }

    /**
     * Über post_max_size verwirft PHP Felder und Dateien, die Anfrage kommt leer an. Ohne diese Prüfung hieß es
     * „Unbekannte Aktion“ (4.4.6). null = Anfrage vollständig.
     */
    private function oversized_request_message(): ?string
    {
        $limit = $this->ini_bytes((string) ini_get('post_max_size'));
        if ($limit <= 0 || $_POST !== [] || $_FILES !== [] || (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) <= $limit) {
            return null;
        }

        return 'Die Datei ist zu groß für einen Upload: Der Server nimmt höchstens ' . $this->format_bytes($limit) . ' je Anfrage an (post_max_size). '
            . 'Lege die Datei per FTP in den Import-Ordner und starte den Import dort.';
    }

    public function render_import_page(): void
    {
        // ── AJAX-Dispatch: vor jedem HTML-Output abhandeln ────────────────────
        // Der CMS-Router gibt renderAdminLayoutStart() aus, bevor dieser Callback
        // aufgerufen wird. Deshalb müssen wir den Output-Buffer leeren und dann
        // direkt JSON senden.
        $is_ajax = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

        // Bericht-Download-Links (page.php/log.php) zeigen per GET auf diese Seite.
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && (string) ($_GET['action'] ?? '') === 'download_report') {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $this->handle_download_report();
            exit;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $is_ajax) {
            // Bereits gepufferten Admin-Layout-HTML verwerfen
            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            $tooLarge = $this->oversized_request_message();
            if ($tooLarge !== null) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code(413);
                echo json_encode(['success' => false, 'error' => $tooLarge]);
                exit;
            }

            $action = $_POST['cms_action'] ?? '';
            switch ($action) {
                case 'cms_importer_upload':
                    $this->handle_ajax_upload();
                    exit;
                case 'cms_importer_upload_only':
                    $this->handle_ajax_upload_only();
                    exit;
                case 'cms_importer_preview':
                    $this->handle_ajax_preview();
                    exit;
                case 'cms_importer_folder_import':
                    $this->handle_ajax_folder_import();
                    exit;
                case 'cms_importer_import_step':
                    $this->handle_ajax_import_step();
                    exit;
                case 'cms_importer_scan_folder':
                    $this->handle_ajax_scan_folder();
                    exit;
                default:
                    header('Content-Type: application/json; charset=utf-8');
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'Unbekannte Aktion: ' . htmlspecialchars($action)]);
                    exit;
            }
        }

        // ── Synchrones POST (normales Formular ohne AJAX) ─────────────────────
        $message  = null;
        $msg_type = 'success';
        $result   = null;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $adminAction = (string) ($_POST['cms_admin_action'] ?? '');
            $tooLarge = $this->oversized_request_message();
            if ($tooLarge !== null) {
                [$message, $msg_type] = [$tooLarge, 'error'];
            } elseif ($adminAction !== '') {
                [$message, $msg_type, $result] = $this->process_admin_request($adminAction);
            } elseif (isset($_POST['continue_log_id'])) {
                [$message, $msg_type, $result] = $this->is_valid_request_token((string) ($_POST['_nonce'] ?? ''), 'cms-importer-upload')
                    ? $this->continue_import((int) $_POST['continue_log_id'])
                    : ['Sicherheitscheck fehlgeschlagen. Bitte Seite neu laden.', 'error', null];
            } else {
                [$message, $msg_type, $result] = $this->process_upload_request();
            }
        }

        // WICHTIG: createNonce() ist die korrekte Security-Methode (nicht generateNonce!)
        $security      = class_exists('CMS\Security') ? CMS\Security::instance() : null;
        $nonce         = $security ? $security->createNonce('cms-importer-upload') : '';
        $nonce_download = $security ? $security->createNonce('cms-importer-download') : '';
        $nonce_cleanup = $security ? $security->createNonce('cms-importer-cleanup') : '';

        $log_entries     = $this->get_recent_logs(5);
        $import_files    = $this->scan_import_folder();
        $import_dir_url  = defined('UPLOAD_URL') ? rtrim(UPLOAD_URL, '/') . '/import/' : '';
        $cleanup_stats   = $this->get_cleanup_stats();
        $available_authors = $this->get_available_authors();
        $selected_author_id = max(0, (int) ($_POST['assigned_author_id'] ?? 0));
        $selected_author_display_name = trim((string) ($_POST['author_display_name'] ?? ''));
        $max_upload_bytes = $this->max_upload_bytes();

        $this->render_in_workspace(self::PAGE_IMPORT, static function () use (
            $message, $msg_type, $result, $nonce, $nonce_download, $nonce_cleanup, $log_entries, $import_files,
            $import_dir_url, $cleanup_stats, $available_authors, $selected_author_id, $selected_author_display_name, $max_upload_bytes
        ): void {
            include CMS_IMPORTER_PLUGIN_DIR . 'admin/page.php';
        });
    }

    public function render_log_page(): void
    {
        $message  = null;
        $msg_type = 'success';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $adminAction = (string) ($_POST['cms_admin_action'] ?? '');
            if ($adminAction !== '') {
                [$message, $msg_type] = $this->process_admin_request($adminAction);
            }
        }

        $log_entries = $this->get_recent_logs(50);
        $security    = class_exists('CMS\Security') ? CMS\Security::instance() : null;
        $nonce_download = $security ? $security->createNonce('cms-importer-download') : '';
        $nonce_cleanup = $security ? $security->createNonce('cms-importer-cleanup') : '';
        $nonce_continue = $security ? $security->createNonce('cms-importer-upload') : '';
        $cleanup_stats = $this->get_cleanup_stats();
        $this->render_in_workspace('cms-importer-log', static function () use (
            $message, $msg_type, $log_entries, $nonce_download, $nonce_cleanup, $nonce_continue, $cleanup_stats
        ): void {
            include CMS_IMPORTER_PLUGIN_DIR . 'admin/log.php';
        });
    }

    // ── AJAX: Datei-Upload ────────────────────────────────────────────────────

    public function handle_ajax_upload(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $nonce = (string) ($_POST['_nonce'] ?? '');

        if (!$this->is_valid_request_token($nonce, 'cms-importer-upload')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Sicherheitscheck fehlgeschlagen.']);
            exit;
        }

        [$message, $type, $result] = $this->process_upload_request();

        echo json_encode($type === 'error'
            ? ['success' => false, 'error' => $message]
            : ['success' => true, 'message' => $message, 'result' => $result]);
        exit;
    }

    // ── AJAX: Import aus Ordner ────────────────────────────────────────────────

    public function handle_ajax_folder_import(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $nonce = (string) ($_POST['_nonce'] ?? '');

        if (!$this->is_valid_request_token($nonce, 'cms-importer-upload')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Sicherheitscheck fehlgeschlagen.']);
            exit;
        }

        [$file_path, $filename, $error] = $this->resolve_requested_import_file($_POST);
        if ($error !== null) {
            // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON-Antwort mit Content-Type application/json
            echo json_encode(['success' => false, 'error' => $error]);
            exit;
        }

        [$message, $type, $result] = $this->process_xml_file($file_path, $filename, 'import');

        // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON-Antwort mit Content-Type application/json
        echo json_encode($type === 'error'
            ? ['success' => false, 'error' => $message]
            : ['success' => true, 'message' => $message, 'result' => $result]);
        exit;
    }

    /**
     * AJAX: nächster Schritt eines laufenden Imports (4.3.0, W4.1). Liest die Importdatei erneut und importiert ab der
     * gespeicherten Position, bis das Zeitbudget verbraucht ist. Belegt (Schritt läuft schon): `busy`, die Oberfläche wartet.
     */
    public function handle_ajax_import_step(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $nonce = (string) ($_POST['_nonce'] ?? '');
        if (!$this->is_valid_request_token($nonce, 'cms-importer-upload')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Sicherheitscheck fehlgeschlagen.']);
            exit;
        }

        [$message, $type, $result] = $this->continue_import((int) ($_POST['log_id'] ?? 0));

        // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON-Antwort mit Content-Type application/json
        echo json_encode($type === 'error'
            ? ['success' => false, 'error' => $message, 'busy' => !empty($result['busy'])]
            : ['success' => true, 'message' => $message, 'result' => $result]);
        exit;
    }

    /**
     * Nächster Schritt des Imports `$logId` (AJAX und Formular ohne JavaScript).
     *
     * Seit Audit 4.3.6 AIHUB-07 prüft und liest der Schritt die Importdatei erst, wenn er die Sperre des Imports hält und
     * der Import noch offen ist: Ein zweiter Schritt (Doppelklick, zweiter Tab) antwortet sofort mit `busy`, ohne die bis
     * zu 50 MB große Datei zu lesen. Die gelesenen Einträge liegen ab dem ersten Schritt als JSON im Zwischenspeicher
     * (`uploads/import/.step-cache/`, je Import und Dateistand); die folgenden Schritte lesen nur noch diese Datei.
     *
     * @return array{0: string, 1: string, 2: array|null}
     */
    private function continue_import(int $logId): array
    {
        if ($logId <= 0) {
            return ['Kein Import angegeben.', 'error', null];
        }
        if (class_exists('CMS_Importer_DB')) {
            CMS_Importer_DB::ensure_schema();
        }
        $service = $this->new_import_service();
        $info = $service->step_info($logId);
        if ($info === null) {
            return ['Import ' . $logId . ' gibt es nicht oder er wurde nicht schrittweise gestartet.', 'error', null];
        }

        $loader = function () use ($info, $logId): array {
            $this->step_load_count++;
            // Die Datei muss weiter im Import-Ordner liegen und gültig sein (der Pfad stammt aus dem Import-Log).
            $file = $this->validate_step_file($info['file']);
            if ($file === null) {
                return ['error' => 'Die Importdatei von Import ' . $logId . ' ist nicht mehr vorhanden.'];
            }
            $validation = $this->validate_import_payload_file($file);
            if ($validation !== null) {
                return ['error' => $validation];
            }

            return $this->load_step_items($file, $logId);
        };

        $result = $service->step($loader, $logId);
        if (!empty($result['error'])) {
            if (!empty($result['aborted'])) {
                $this->clear_step_cache($logId);
            }
            return [(string) $result['error'], 'error', $result];
        }
        if (!empty($result['done'])) {
            $this->clear_step_cache($logId);
        }

        return $this->import_step_response($result);
    }

    /** Zahl der vollständigen Lesevorgänge (Parser) von Importdateien in dieser Anfrage; zur Diagnose (Audit 4.3.6 AIHUB-07). */
    private int $step_parse_count = 0;

    /** Zahl der Lesevorgänge eines Folgeschritts (Prüfung der Datei, Zwischenspeicher oder Parser); zur Diagnose (AIHUB-07). */
    private int $step_load_count = 0;

    /** Uhr für die Import-Dienste dieser Admin-Instanz (Tests, wie CMS_Importer_Service::set_clock()); null = echte Uhr. */
    private ?\Closure $import_clock = null;

    private function new_import_service(): CMS_Importer_Service
    {
        $service = new CMS_Importer_Service();
        if ($this->import_clock !== null) {
            $service->set_clock($this->import_clock);
        }

        return $service;
    }

    /**
     * Einträge eines schrittweisen Imports: aus dem Zwischenspeicher, sonst geparst und dort abgelegt.
     *
     * @return array<string, mixed> Ergebnis von CMS_Importer_XML_Parser::parse()
     */
    private function load_step_items(string $file, int $logId): array
    {
        $cacheFile = $this->step_cache_file($file, $logId);
        if ($cacheFile !== null && is_file($cacheFile)) {
            $raw = @file_get_contents($cacheFile);
            $cached = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($cached) && isset($cached['posts'], $cached['pages']) && empty($cached['errors'])) {
                return $cached;
            }
            @unlink($cacheFile);
        }

        $this->step_parse_count++;
        $parsed = (new CMS_Importer_XML_Parser())->parse($file);
        if (empty($parsed['errors'])) {
            $this->write_step_cache($file, $logId, $parsed);
        }

        return $parsed;
    }

    /** Verzeichnis des Zwischenspeichers (im gesperrten Import-Ordner); '' ohne UPLOAD_PATH. */
    private function step_cache_dir(): string
    {
        $dir = $this->get_import_dir();

        return $dir === '' ? '' : $dir . '.step-cache/';
    }

    /**
     * Datei des Zwischenspeichers für Import `$logId` und den aktuellen Stand der Importdatei (Pfad, Größe, Änderungszeit,
     * Parser): Ändert sich die Datei, passt der Name nicht mehr, und der Schritt liest sie neu (und erkennt dann eine andere
     * Anzahl von Einträgen).
     */
    private function step_cache_file(string $file, int $logId): ?string
    {
        $dir = $this->step_cache_dir();
        $real = realpath($file);
        if ($dir === '' || $logId <= 0 || $real === false) {
            return null;
        }
        clearstatcache(true, $real);
        $parserFile = __DIR__ . '/class-xml-parser.php';
        $key = sha1(implode('|', [
            $real,
            (string) @filesize($real),
            (string) @filemtime($real),
            defined('CMS_IMPORTER_VERSION') ? (string) CMS_IMPORTER_VERSION : '',
            (string) @filemtime($parserFile),
        ]));

        return $dir . 'import-' . $logId . '-' . $key . '.json';
    }

    /** @param array<string, mixed> $parsed */
    private function write_step_cache(string $file, int $logId, array $parsed): void
    {
        $cacheFile = $this->step_cache_file($file, $logId);
        if ($cacheFile === null) {
            return;
        }
        $json = json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if (!is_string($json)) {
            return; // nicht als JSON darstellbar (etwa ungültiges UTF-8): jeder Schritt liest die Datei wie bis 365CMS 4.3.5
        }

        $dir = dirname($cacheFile) . '/';
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return;
        }
        $this->ensure_import_directory_protection($dir);
        $this->clear_step_cache($logId);
        $this->prune_step_cache(7 * 86400);

        $tmp = $cacheFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            @unlink($tmp);
            return;
        }
        @chmod($tmp, 0640);
        if (!@rename($tmp, $cacheFile)) {
            @unlink($tmp);
        }
    }

    /** Entfernt den Zwischenspeicher eines Imports bzw. (null) aller Imports. */
    private function clear_step_cache(?int $logId = null): int
    {
        $dir = $this->step_cache_dir();
        if ($dir === '' || !is_dir($dir)) {
            return 0;
        }
        $removed = 0;
        foreach (glob($dir . ($logId !== null ? 'import-' . $logId . '-*' : 'import-*')) ?: [] as $path) {
            if (is_file($path) && @unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    /** Zwischenspeicher abgebrochener Imports nach `$maxAge` Sekunden entfernen (beim Fortsetzen wird neu gelesen). */
    private function prune_step_cache(int $maxAge): void
    {
        $dir = $this->step_cache_dir();
        foreach (glob($dir . 'import-*') ?: [] as $path) {
            $mtime = @filemtime($path);
            if ($mtime !== false && $mtime < time() - $maxAge) {
                @unlink($path);
            }
        }
    }

    /** Pfad aus dem Import-Log nur, wenn er in einer der Import-Quellen liegt. */
    private function validate_step_file(string $path): ?string
    {
        if ($path === '') {
            return null;
        }
        foreach ($this->get_import_sources() as $source) {
            $valid = $this->validate_import_file_path($path, (string) ($source['path'] ?? ''));
            if ($valid !== null) {
                return $valid;
            }
        }

        return null;
    }

    public function handle_ajax_preview(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $nonce = (string) ($_POST['_nonce'] ?? '');

        if (!$this->is_valid_request_token($nonce, 'cms-importer-upload')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Sicherheitscheck fehlgeschlagen.']);
            exit;
        }

        [$file_path, $filename, $error] = $this->resolve_requested_import_file($_POST);
        if ($error !== null) {
            // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON-Antwort mit Content-Type application/json
            echo json_encode(['success' => false, 'error' => $error]);
            exit;
        }

        [$message, $type, $result] = $this->process_xml_file($file_path, $filename, 'preview');

        // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON-Antwort mit Content-Type application/json
        echo json_encode($type === 'error'
            ? ['success' => false, 'error' => $message]
            : ['success' => true, 'message' => $message, 'result' => $result]);
        exit;
    }

    // ── AJAX: Nur Upload (ohne Import) ────────────────────────────────────────

    public function handle_ajax_upload_only(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $nonce = (string) ($_POST['_nonce'] ?? '');

        if (!$this->is_valid_request_token($nonce, 'cms-importer-upload')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Sicherheitscheck fehlgeschlagen.']);
            exit;
        }

        if (empty($_FILES['wxr_file'])) {
            echo json_encode(['success' => false, 'error' => 'Keine Datei hochgeladen.']);
            exit;
        }

        $file = $_FILES['wxr_file'];

        if ($file['error'] !== UPLOAD_ERR_OK) {
            echo json_encode(['success' => false, 'error' => $this->upload_error_message($file['error'])]);
            exit;
        }

        $max_bytes = self::MAX_UPLOAD_MB * 1048576;
        if ($file['size'] > $max_bytes) {
            echo json_encode(['success' => false, 'error' => 'Datei zu groß. Maximum: ' . self::MAX_UPLOAD_MB . ' MB']);
            exit;
        }

        $finfo    = finfo_open(FILEINFO_MIME_TYPE);
        $detected = $finfo !== false ? finfo_file($finfo, $file['tmp_name']) : false;
        if ($finfo !== false) {
            unset($finfo);
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_EXTENSIONS, true) || !$this->is_allowed_import_mime($file['tmp_name'], $ext, $detected)) {
            echo json_encode(['success' => false, 'error' => 'Ungültiger Dateityp. Nur WordPress-WXR (.xml) oder Rank-Math-JSON (.json) sind erlaubt.']);
            exit;
        }

        $import_dir = $this->get_import_dir();
        if ($import_dir === '') {
            echo json_encode(['success' => false, 'error' => 'Import-Verzeichnis nicht konfiguriert (UPLOAD_PATH fehlt).']);
            exit;
        }

        $this->ensure_import_dir();

        $filename = $this->sanitize_import_filename((string) $file['name']);
        if ($filename === '') {
            echo json_encode(['success' => false, 'error' => 'Ungültiger Dateiname.']);
            exit;
        }

        $jobId = $this->build_import_job_id();
        $filename = $this->prefix_import_job_filename($filename, $jobId);

        $saved_path = $this->build_unique_import_path($import_dir, $filename);

        if (!move_uploaded_file($file['tmp_name'], $saved_path)) {
            echo json_encode(['success' => false, 'error' => 'Datei konnte nicht in den Import-Ordner gespeichert werden.']);
            exit;
        }

        $this->secure_saved_import_file($saved_path);
        $postMoveValidationError = $this->validate_import_payload_file($saved_path, $ext);
        if ($postMoveValidationError !== null) {
            @unlink($saved_path);
            echo json_encode(['success' => false, 'error' => $postMoveValidationError]);
            exit;
        }

        echo json_encode([
            'success'  => true,
            'job_id'   => $jobId,
            'filename' => basename($saved_path),
            'size'     => $this->format_bytes($file['size']),
        ]);
        exit;
    }

    // ── AJAX: Ordner-Scan ──────────────────────────────────────────────────────

    public function handle_ajax_scan_folder(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $nonce = (string) ($_GET['_nonce'] ?? $_POST['_nonce'] ?? '');

        if (!$this->is_valid_request_token($nonce, 'cms-importer-upload')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Sicherheitscheck fehlgeschlagen.']);
            exit;
        }

        echo json_encode(['success' => true, 'files' => $this->scan_import_folder()]);
        exit;
    }

    // ── AJAX: Berichts-Download ────────────────────────────────────────────────

    public function handle_download_report(): void
    {
        $nonce = (string) ($_GET['_nonce'] ?? '');

        if (!$this->is_valid_request_token($nonce, 'cms-importer-download')) {
            http_response_code(403);
            echo 'Sicherheitscheck fehlgeschlagen.';
            exit;
        }

        $log_id = (int) ($_GET['log_id'] ?? 0);
        if ($log_id <= 0) {
            http_response_code(400);
            exit;
        }

        $format = strtolower((string) ($_GET['format'] ?? 'html'));
        $path = $this->get_report_path($log_id, $format);
        // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- Pfad aus get_report_path() mit validate_report_path() (Berichtsverzeichnis, feste Endung)
        if (!$path || !file_exists($path)) {
            http_response_code(404);
            echo 'Bericht nicht gefunden.';
            exit;
        }

        $filename = basename($path);
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        if ($extension === 'md') {
            header('Content-Type: text/markdown; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
        } else {
            header('Content-Type: text/html; charset=utf-8');
            header('Content-Disposition: inline; filename="' . $filename . '"');
            // Importierte Inhalte im Bericht dürfen kein Skript im Admin-Origin ausführen.
            header('Content-Security-Policy: sandbox; default-src \'none\'; style-src \'unsafe-inline\'; img-src data:');
        }
        header('X-Content-Type-Options: nosniff');
        // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- Pfad aus get_report_path() mit validate_report_path() (Berichtsverzeichnis, feste Endung)
        header('Content-Length: ' . filesize($path));
        // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- Pfad aus get_report_path() mit validate_report_path() (Berichtsverzeichnis, feste Endung)
        readfile($path);
        exit;
    }

    // ── Upload-Verarbeitung ────────────────────────────────────────────────────

    /**
     * Verarbeitet einen $_FILES-Upload und startet den Import.
     *
     * @return array{0: string, 1: string, 2: array|null}  [message, type, result]
     */
    private function process_upload_request(): array
    {
        // Auch der synchrone Formular-POST braucht das Token – vor dem Speichern der Datei.
        if (!$this->is_valid_request_token((string) ($_POST['_nonce'] ?? ''), 'cms-importer-upload')) {
            return ['Sicherheitscheck fehlgeschlagen. Bitte Seite neu laden.', 'error', null];
        }

        if (empty($_FILES['wxr_file'])) {
            return ['Keine Datei hochgeladen.', 'error', null];
        }

        $file = $_FILES['wxr_file'];

        if ($file['error'] !== UPLOAD_ERR_OK) {
            return [$this->upload_error_message($file['error']), 'error', null];
        }

        $max_bytes = self::MAX_UPLOAD_MB * 1048576;
        if ($file['size'] > $max_bytes) {
            return ['Datei zu groß. Maximum: ' . self::MAX_UPLOAD_MB . ' MB', 'error', null];
        }

        $finfo    = finfo_open(FILEINFO_MIME_TYPE);
        $detected = $finfo !== false ? finfo_file($finfo, $file['tmp_name']) : false;
        if ($finfo !== false) {
            unset($finfo);
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_EXTENSIONS, true) || !$this->is_allowed_import_mime($file['tmp_name'], $ext, $detected)) {
            return ['Ungültiger Dateityp. Nur WordPress-WXR (.xml) oder Rank-Math-JSON (.json) sind erlaubt. (Erkannt: ' . $detected . ')', 'error', null];
        }

        $import_dir = $this->get_import_dir();
        if ($import_dir === '') {
            return ['Import-Verzeichnis nicht konfiguriert (UPLOAD_PATH fehlt).', 'error', null];
        }

        $this->ensure_import_dir();

        $filename = $this->sanitize_import_filename((string) $file['name']);
        if ($filename === '') {
            return ['Ungültiger Dateiname.', 'error', null];
        }

        $jobId = $this->build_import_job_id();
        $filename = $this->prefix_import_job_filename($filename, $jobId);

        $saved_path = $this->build_unique_import_path($import_dir, $filename);
        if (!move_uploaded_file($file['tmp_name'], $saved_path)) {
            return ['Datei konnte nicht in den Import-Ordner gespeichert werden.', 'error', null];
        }

        $this->secure_saved_import_file($saved_path);
        $postMoveValidationError = $this->validate_import_payload_file($saved_path, strtolower((string) pathinfo($filename, PATHINFO_EXTENSION)));
        if ($postMoveValidationError !== null) {
            @unlink($saved_path);
            return [$postMoveValidationError, 'error', null];
        }

        return $this->process_xml_file($saved_path, basename($saved_path));
    }

    /**
     * @return array{0:string,1:string,2:array|null}
     */
    private function process_admin_request(string $action): array
    {
        $nonce = (string) ($_POST['_cleanup_nonce'] ?? '');
        if (!$this->is_valid_request_token($nonce, 'cms-importer-cleanup')) {
            return ['Sicherheitscheck fehlgeschlagen.', 'error', null];
        }

        $resetSequences = !empty($_POST['reset_cleanup_sequences']);
        if (!in_array($action, ['cleanup_posts', 'cleanup_pages', 'cleanup_seo', 'cleanup_tables', 'cleanup_content', 'cleanup_history'], true)) {
            return ['Unbekannte Admin-Aktion.', 'error', null];
        }

        // Audit 4.3.6 AIHUB-06: nicht neben einem laufenden Importschritt; während der Bereinigung warten neue Schritte.
        $locks = $this->acquire_cleanup_lock();
        if (is_string($locks)) {
            return [$locks, 'error', null];
        }

        try {
            $response = match ($action) {
                'cleanup_posts' => $this->cleanup_posts_entries($resetSequences),
                'cleanup_pages' => $this->cleanup_pages_entries($resetSequences),
                'cleanup_seo' => $this->cleanup_seo_entries($resetSequences),
                'cleanup_tables' => $this->cleanup_tables_entries($resetSequences),
                'cleanup_content' => $this->cleanup_content_entries($resetSequences),
                'cleanup_history' => $this->cleanup_import_history($resetSequences),
            };

            // Audit 4.3.6 AIHUB-06: Offene Imports (zwischen zwei Schritten, pausiert oder unterbrochen) würden mit ihrem
            // gespeicherten Stand weiterlaufen, etwa mit Verweisen auf gelöschte Tabellen. Nach einer Bereinigung, die etwas
            // gelöscht hat, werden sie noch unter der Sperre beendet und müssen neu gestartet werden.
            if (($response[1] ?? '') === 'success') {
                $aborted = $this->new_import_service()->abort_open_imports();
                foreach ($aborted as $logId) {
                    $this->clear_step_cache($logId);
                }
                if ($aborted !== []) {
                    $response[0] = rtrim((string) $response[0]) . (count($aborted) === 1
                        ? ' Offener Import ' . $aborted[0] . ' beendet; er muss neu gestartet werden.'
                        : ' Offene Imports ' . implode(', ', $aborted) . ' beendet; sie müssen neu gestartet werden.');
                }
            }

            return $response;
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * Sperre der Bereinigung (CMS_Importer_Service::CLEANUP_LOCK). Läuft gerade ein Schritt eines offenen Imports (seine
     * Sperre `cms-importer-<id>` ist gehalten), wird die Bereinigung abgelehnt. Die Reihenfolge schließt Überschneidungen
     * aus: Die Bereinigung nimmt zuerst ihre Sperre und prüft dann die Imports; ein Schritt nimmt zuerst seine Sperre und
     * prüft dann die der Bereinigung.
     *
     * @return list<\CMS\Ops\JobLock>|string gehaltene Sperren oder die Meldung für die Ablehnung
     */
    private function acquire_cleanup_lock(): array|string
    {
        if (!class_exists('CMS\\Ops\\JobLock')) {
            return [];
        }

        try {
            $lock = \CMS\Ops\JobLock::acquire(CMS_Importer_Service::CLEANUP_LOCK, 600, 'cms-importer');
        } catch (\CMS\Ops\JobLockException $e) {
            return trim('Sperrdatei für die Bereinigung nicht anlegbar. ' . (method_exists($e, 'advice') ? $e->advice() : ''));
        }
        if ($lock === null) {
            return 'Eine andere Bereinigung im Importer läuft bereits. Bitte warten und die Seite neu laden.';
        }

        foreach ($this->open_import_ids() as $logId) {
            if (\CMS\Ops\JobLock::isHeld('cms-importer-' . $logId)) {
                $lock->release();

                return 'Import ' . $logId . ' läuft gerade (ein Importschritt wird ausgeführt). Die Bereinigung wurde nicht gestartet; '
                    . 'bitte warten, bis der Import fertig oder unterbrochen ist.';
            }
        }

        return [$lock];
    }

    /** @return list<int> IDs offener Imports (ohne Abschluss), neueste zuerst */
    private function open_import_ids(): array
    {
        if (!class_exists('CMS\\Database')) {
            return [];
        }
        try {
            $db = CMS\Database::instance();
            $table = $db->getPrefix() . 'import_log';
            if (!$db->tableExists($table)) {
                return [];
            }

            return array_map('intval', $db->get_col("SELECT id FROM {$table} WHERE finished_at IS NULL ORDER BY id DESC LIMIT 1000") ?: []);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Gemeinsame Import-Logik für Upload und Ordner-Import.
     *
     * @return array{0: string, 1: string, 2: array|null}  [message, type, result]
     */
    private function process_xml_file(string $file_path, string $display_name, string $mode = 'import'): array
    {
        $importValidationError = $this->validate_import_payload_file($file_path);
        if ($importValidationError !== null) {
            return [$importValidationError, 'error', null];
        }

        if (class_exists('CMS_Importer_DB')) {
            CMS_Importer_DB::ensure_schema();
        }

        $parser = new CMS_Importer_XML_Parser();
        $this->step_parse_count++;
        $parsed = $parser->parse($file_path);

        if (!empty($parsed['errors'])) {
            return ['Import-Dateifehler: ' . implode('; ', $parsed['errors']), 'error', null];
        }

        if (!$this->looks_like_supported_import($file_path, $parsed)) {
            return ['Keine unterstützte Importdatei erkannt. Erlaubt sind WordPress-WXR (.xml) oder Rank-Math-Settings (.json).', 'error', null];
        }

        $settings_items = !empty($parsed['seo_settings']['settings']) && is_array($parsed['seo_settings']['settings']) ? 1 : 0;
        $total_items = $settings_items + count($parsed['posts']) + count($parsed['pages']) + count($parsed['tables']) + count($parsed['redirects'] ?? []) + count($parsed['others']);
        if ($total_items === 0) {
            $excluded = (array) ($parsed['excluded_types'] ?? []);
            if ($excluded !== []) {
                return ['Die Datei enthält nur interne WordPress-Einträge, die nicht übernommen werden: ' . implode(', ', array_keys($excluded)) . '.', 'warning', null];
            }

            return ['Keine importierbaren Inhalte (SEO-Settings, Beiträge, Seiten, Tabellen, Weiterleitungen oder weitere Post-Types) gefunden.', 'warning', null];
        }

        // Import-Optionen aus POST lesen
        $options = [
            'skip_duplicates'     => isset($_POST['skip_duplicates']),
            'import_drafts'       => isset($_POST['import_drafts']),
            'import_trashed'      => isset($_POST['import_trashed']),
            'import_custom_types' => isset($_POST['import_custom_types']),
            'import_only_en'      => isset($_POST['import_only_en']),
            'generate_report'     => isset($_POST['generate_report']),
            'download_images'     => isset($_POST['download_images']),
            'convert_table_shortcodes' => isset($_POST['convert_table_shortcodes']),
            'assigned_author_id'  => max(0, (int) ($_POST['assigned_author_id'] ?? 0)),
            'author_display_name' => trim((string) ($_POST['author_display_name'] ?? '')),
        ];

        // WICHTIG: CMS\Auth::getCurrentUser() ist eine statische Methode
        $user    = class_exists('CMS\Auth') ? CMS\Auth::getCurrentUser() : null;
        $user_id = $user ? (int) ($user->id ?? 0) : 0;

        $service = $this->new_import_service();
        if ($mode === 'preview') {
            $result = $service->preview($parsed, $display_name, $options);
        } else {
            // Seit 4.3.0 (W4.1, PERF-410-49) in zeitbegrenzten Schritten: diese Anfrage legt den Import an und läuft den
            // ersten Schritt; die Oberfläche sendet mit `cms_importer_import_step` weiter, bis `done` gesetzt ist.
            $started = $service->start($parsed, $file_path, $display_name, $user_id, $options);
            $result = !empty($started['error']) ? $started : $service->step($parsed, (int) $started['log_id']);
            // Audit 4.3.6 AIHUB-07: Die folgenden Schritte lesen die Einträge aus dem Zwischenspeicher statt der Datei.
            if (empty($result['error']) && empty($result['done']) && !empty($started['log_id'])) {
                $this->write_step_cache($file_path, (int) $started['log_id'], $parsed);
            }
        }

        if (!empty($result['error'])) {
            return [(string) $result['error'], 'error', $result];
        }

        if ($mode === 'preview') {
            $msg = sprintf(
                'Vorschau erstellt: %d von %d Elementen würden importiert, %d würden übersprungen.',
                (int) ($result['would_import'] ?? 0),
                (int) ($result['total'] ?? 0),
                (int) ($result['would_skip'] ?? 0)
            );

            $details = [];
            if (($result['preview_counts']['posts'] ?? 0) > 0) {
                $details[] = (int) $result['preview_counts']['posts'] . ' Beiträge';
            }
            if (($result['preview_counts']['settings'] ?? 0) > 0) {
                $details[] = (int) $result['preview_counts']['settings'] . ' SEO-Settings-Bundle';
            }
            if (($result['preview_counts']['pages'] ?? 0) > 0) {
                $details[] = (int) $result['preview_counts']['pages'] . ' Seiten';
            }
            if (($result['preview_counts']['tables'] ?? 0) > 0) {
                $details[] = (int) $result['preview_counts']['tables'] . ' Tabellen';
            }
            if (($result['preview_counts']['redirects'] ?? 0) > 0) {
                $details[] = (int) ($result['preview_counts']['redirects'] ?? 0) . ' Weiterleitungen';
            }
            if (($result['preview_counts']['others'] ?? 0) > 0) {
                $details[] = (int) $result['preview_counts']['others'] . ' weitere Typen';
            }
            if ($details !== []) {
                $msg .= ' | ' . implode(', ', $details) . '.';
            }

            if (($result['comments_detected'] ?? 0) > 0) {
                $msg .= sprintf(
                    ' | Kommentare: %d erkannt, %d würden importiert, %d würden übersprungen.',
                    (int) ($result['comments_detected'] ?? 0),
                    (int) ($result['comments_would_import'] ?? 0),
                    (int) ($result['comments_would_skip'] ?? 0)
                );
            }

            if (($result['table_shortcodes_found'] ?? 0) > 0) {
                $msg .= sprintf(
                    ' | %d Tabellen-Shortcodes gefunden, %d davon auflösbar.',
                    (int) ($result['table_shortcodes_found'] ?? 0),
                    (int) ($result['table_shortcodes_resolved'] ?? 0)
                );
            }

            if (($result['meta_keys'] ?? 0) > 0) {
                $msg .= sprintf(' | %d unbekannte Meta-Keys würden protokolliert.', (int) $result['meta_keys']);
            }

            if (($result['source_counts']['settings'] ?? 0) > 0) {
                $msg .= ' | Rank-Math-SEO-Defaults würden in die globalen 365CMS-SEO-Einstellungen übernommen.';
            }

            return [$msg . $this->notices_message($result), 'success', $result];
        }

        return $this->import_step_response($result);
    }

    /** Hinweise (Passwortschutz, unbekannte und interne Typen, SEO-Platzhalter) als Anhang der Meldung. */
    private function notices_message(array $result): string
    {
        $parts = [];
        foreach ((array) ($result['notices'] ?? []) as $notice => $count) {
            $parts[] = $notice . ': ' . (int) $count;
        }

        return $parts === [] ? '' : ' | Hinweise: ' . implode('; ', $parts) . '.';
    }

    /**
     * Antwort eines Importschritts: Fortschritt oder, nach dem letzten Schritt, die Zusammenfassung.
     *
     * @param array<string, mixed> $result
     * @return array{0: string, 1: string, 2: array|null}
     */
    private function import_step_response(array $result): array
    {
        if (empty($result['done'])) {
            $msg = sprintf(
                'Import läuft: %d von %d Einträgen verarbeitet (%d importiert, %d übersprungen, %d Fehler). Der nächste Schritt startet automatisch.',
                (int) ($result['position'] ?? 0),
                (int) ($result['total'] ?? 0),
                (int) ($result['imported'] ?? 0),
                (int) ($result['skipped'] ?? 0),
                (int) ($result['errors'] ?? 0)
            );

            return [$msg, 'info', $result];
        }

        $security = class_exists('CMS\Security') ? CMS\Security::instance() : null;
        $downloadNonce = $security ? $security->createNonce('cms-importer-download') : '';
        if (!empty($result['meta_report'])) {
            $baseUrl = '/admin/plugins/cms-importer/cms-importer?action=download_report&log_id=' . (int) ($result['log_id'] ?? 0) . '&_nonce=' . rawurlencode($downloadNonce);
            $result['meta_report_download_url'] = $baseUrl . '&format=html';
            $result['meta_report_markdown_url'] = $baseUrl . '&format=md';
        }

        $msg = sprintf(
            'Import abgeschlossen: %d importiert, %d übersprungen, %d Fehler%s.',
            $result['imported'],
            $result['skipped'],
            $result['errors'],
            ($result['images_downloaded'] > 0
                ? ', ' . $result['images_downloaded'] . ' Bilder heruntergeladen'
                : '')
            . (($result['images_deferred'] ?? 0) > 0
                ? ', ' . (int) $result['images_deferred'] . ' Bilder bleiben extern verlinkt (Zeitbudget oder nicht erreichbarer Host)'
                : '')
        );

        $details = [];
        if (($result['settings_imported'] ?? 0) > 0) {
            $settingsLabel = (int) ($result['settings_keys_imported'] ?? 0) > 0
                ? (int) ($result['settings_keys_imported'] ?? 0) . ' SEO-Settings'
                : '1 SEO-Settings-Bundle';
            $details[] = $settingsLabel;
        }
        if (($result['posts_imported'] ?? 0) > 0) {
            $details[] = (int) $result['posts_imported'] . ' Beiträge';
        }
        if (($result['pages_imported'] ?? 0) > 0) {
            $details[] = (int) $result['pages_imported'] . ' Seiten';
        }
        if (($result['tables_imported'] ?? 0) > 0) {
            $details[] = (int) $result['tables_imported'] . ' Tabellen';
        }
        if (($result['redirects_imported'] ?? 0) > 0) {
            $details[] = (int) $result['redirects_imported'] . ' Weiterleitungen';
        }
        if (($result['others_imported'] ?? 0) > 0) {
            $details[] = (int) $result['others_imported'] . ' weitere Typen';
        }
        if ($details !== []) {
            $msg .= ' | ' . implode(', ', $details) . '.';
        }

        if (($result['comments_total'] ?? 0) > 0) {
            $msg .= sprintf(
                ' | Kommentare: %d importiert, %d übersprungen.',
                (int) ($result['comments_imported'] ?? 0),
                (int) ($result['comments_skipped'] ?? 0)
            );
        }

        if (!empty($result['skip_reasons']) && is_array($result['skip_reasons'])) {
            $normalizedSkipReasons = [];
            foreach ($result['skip_reasons'] as $reason => $count) {
                $normalizedReason = trim((string) $reason);
                if ($normalizedReason === '') {
                    $normalizedReason = 'Unbekannter Überspring-Grund';
                }
                $normalizedSkipReasons[$normalizedReason] = (int) ($normalizedSkipReasons[$normalizedReason] ?? 0) + (int) $count;
            }

            $result['skip_reasons'] = $normalizedSkipReasons;
            arsort($result['skip_reasons']);
            $skipSummary = [];
            foreach (array_slice($result['skip_reasons'], 0, 3, true) as $reason => $count) {
                $skipSummary[] = (int) $count . '× ' . (string) $reason;
            }
            if ($skipSummary !== []) {
                $msg .= ' | Übersprungen wegen: ' . implode(', ', $skipSummary) . '.';
            }
        }

        if ($result['meta_keys'] > 0) {
            $msg .= sprintf(' | %d unbekannte Meta-Keys → Bericht gespeichert.', $result['meta_keys']);
        }
        $msg .= $this->notices_message($result);

        return [$msg, $result['errors'] > 0 ? 'warning' : 'success', $result];
    }

    /**
     * @param array<string, mixed> $request
     * @return array{0:string,1:string,2:?string}
     */
    private function resolve_requested_import_file(array $request): array
    {
        $raw_name = (string) ($request['import_file'] ?? '');
        if ($raw_name === '') {
            return ['', '', 'Kein Dateiname angegeben.'];
        }

        $sourceKey = (string) ($request['import_source'] ?? 'uploads');
        $source = $this->get_import_source($sourceKey);
        if ($source === null) {
            return ['', '', 'Ungültige Import-Quelle.'];
        }

        $filename = $this->sanitize_import_filename($raw_name);
        if ($filename === '') {
            return ['', '', 'Ungültiger Dateiname.'];
        }

        $sourcePath = (string) $source['path'];
        $filePath = rtrim($sourcePath, DIRECTORY_SEPARATOR . '/') . '/' . $filename;
        $validatedPath = $this->validate_import_file_path($filePath, $sourcePath);
        if ($validatedPath === null) {
            return ['', '', 'Datei nicht gefunden: ' . htmlspecialchars($filename)];
        }

        return [$validatedPath, $filename, null];
    }

    // ── Import-Ordner ─────────────────────────────────────────────────────────

    /**
     * Gibt den absoluten Pfad zum Import-Ordner zurück.
     */
    private function get_import_dir(): string
    {
        if (!defined('UPLOAD_PATH')) {
            return '';
        }
        return rtrim(UPLOAD_PATH, '/') . '/import/';
    }

    /**
     * Stellt sicher dass der Import-Ordner existiert.
     */
    private function ensure_import_dir(): void
    {
        $dir = $this->get_import_dir();
        if ($dir === '') {
            return;
        }

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        if (is_dir($dir)) {
            $this->ensure_import_directory_protection($dir);
        }
    }

    private function ensure_import_directory_protection(string $dir): void
    {
        $normalizedDir = rtrim($dir, DIRECTORY_SEPARATOR . '/\\') . DIRECTORY_SEPARATOR;

        $indexFile = $normalizedDir . 'index.html';
        if (!is_file($indexFile)) {
            file_put_contents($indexFile, '');
        }

        // Import-Dateien (WXR/XML/JSON mit Autor-E-Mails, Entwürfen usw.) werden nur
        // serverseitig gelesen und dürfen nie direkt per URL abrufbar sein.
        $htaccessFile = $normalizedDir . '.htaccess';
        $rules = "Options -Indexes\n"
            . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order Allow,Deny\n    Deny from all\n</IfModule>\n";
        $existing = is_file($htaccessFile) ? (string) file_get_contents($htaccessFile) : '';
        if ($existing !== $rules) {
            file_put_contents($htaccessFile, $rules);
        }
    }

    private function secure_saved_import_file(string $path): void
    {
        if (is_file($path)) {
            chmod($path, 0640);
        }
    }

    private function validate_import_payload_file(string $filePath, ?string $knownExtension = null): ?string
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return 'Import-Datei konnte nicht gelesen werden.';
        }

        $size = filesize($filePath);
        if ($size === false || $size < 1) {
            return 'Import-Datei ist leer oder beschädigt.';
        }

        $maxBytes = self::MAX_UPLOAD_MB * 1048576;
        if ($size > $maxBytes) {
            return 'Datei zu groß. Maximum: ' . self::MAX_UPLOAD_MB . ' MB';
        }

        $extension = strtolower((string) ($knownExtension ?? pathinfo($filePath, PATHINFO_EXTENSION)));
        if (!in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            return 'Ungültiger Dateityp. Nur .xml oder .json sind erlaubt.';
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo !== false ? finfo_file($finfo, $filePath) : false;
        if ($finfo !== false) {
            unset($finfo);
        }

        if (!$this->is_allowed_import_mime($filePath, $extension, $detectedMime)) {
            return 'Ungültiger Dateityp. Erkannt wurde: ' . htmlspecialchars((string) $detectedMime);
        }

        $sample = file_get_contents($filePath, false, null, 0, self::MAX_IMPORT_INSPECTION_BYTES);
        if (!is_string($sample) || $sample === '') {
            return 'Import-Datei konnte nicht geprüft werden.';
        }

        if (preg_match('/<\?(?:php|=)/i', $sample) === 1) {
            return 'Import-Datei wurde blockiert: eingebetteter Script-Code erkannt.';
        }

        if ($extension === 'xml') {
            // Audit 4.3 REST-09: DOCTYPE strukturell im Prolog suchen statt per Textsuche in den ersten 256 KiB. So greift die
            // Sperre auch hinter langem Prolog, und „<!DOCTYPE“ als Text im Inhalt (CDATA) sperrt nicht mehr fälschlich.
            // Nicht feststellbar (Prolog nicht wohlgeformt, JSON-Inhalt in .xml): Textsuche wie bisher; der Parser lehnt
            // kaputtes XML ohnehin mit eigener Meldung ab.
            $hasDoctype = $this->xml_file_has_doctype($filePath);
            if ($hasDoctype === true || ($hasDoctype === null && stripos($sample, '<!DOCTYPE') !== false)) {
                return 'Import-Datei wurde blockiert: XML-DOCTYPE ist aus Sicherheitsgründen nicht erlaubt.';
            }
        }

        if ($extension === 'json') {
            $trimmed = ltrim($sample, "\xEF\xBB\xBF\x00\x09\x0A\x0D ");
            if ($trimmed !== '' && !str_starts_with($trimmed, '{') && !str_starts_with($trimmed, '[')) {
                return 'Ungültiges JSON-Format in der Import-Datei.';
            }
        }

        return null;
    }

    /**
     * Erkannter MIME-Typ zulässig? Neben ALLOWED_MIMES gilt für .xml auch `image/svg+xml`, wenn das Wurzelelement ein
     * WordPress-Export ist (Audit 4.3.6 AIHUB-04): libmagic hält eine WXR-Datei mit Inline-SVG im ersten Beitrag für eine
     * SVG-Grafik. Eine echte SVG-Datei mit Endung .xml (Wurzel `<svg>`) bleibt abgewiesen.
     */
    private function is_allowed_import_mime(string $filePath, string $extension, mixed $detectedMime): bool
    {
        if (!is_string($detectedMime)) {
            return false;
        }
        if (in_array($detectedMime, self::ALLOWED_MIMES, true)) {
            return true;
        }

        return $extension === 'xml' && $detectedMime === 'image/svg+xml' && $this->xml_root_is_wxr($filePath);
    }

    /**
     * Wurzelelement `<rss>` mit WordPress-Export-Namensraum (`http://wordpress.org/export/…`)? XMLReader liest nur bis zum
     * ersten Element, ohne DTD, Entitäten oder Netzwerkzugriff.
     */
    private function xml_root_is_wxr(string $filePath): bool
    {
        if (!class_exists(\XMLReader::class) || !is_file($filePath)) {
            return false;
        }

        $reader = new \XMLReader();
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$reader->open($filePath, null, LIBXML_NONET)) {
                return false;
            }
            while ($reader->read()) {
                if ($reader->nodeType === \XMLReader::DOC_TYPE) {
                    return false;
                }
                if ($reader->nodeType !== \XMLReader::ELEMENT) {
                    continue;
                }
                if ($reader->localName !== 'rss' || $reader->namespaceURI !== '') {
                    return false;
                }
                while ($reader->moveToNextAttribute()) {
                    if ($reader->prefix === 'xmlns' && str_starts_with($reader->value, 'http://wordpress.org/export/')) {
                        return true;
                    }
                }

                return false;
            }

            return false;
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Prüft strukturell, ob eine XML-Datei eine Dokumenttyp-Deklaration enthält (Audit 4.3 REST-09). XMLReader liest nur bis
     * zum ersten Element, denn eine DOCTYPE darf nur im Prolog davor stehen. Entitäten werden dabei weder geladen noch ersetzt.
     *
     * @return bool|null true = DOCTYPE vorhanden, false = keine, null = nicht feststellbar (Prolog nicht lesbar)
     */
    private function xml_file_has_doctype(string $filePath): ?bool
    {
        if (!class_exists(\XMLReader::class)) {
            return null;
        }

        $reader = new \XMLReader();
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$reader->open($filePath, null, LIBXML_NONET)) {
                return null;
            }
            while ($reader->read()) {
                if ($reader->nodeType === \XMLReader::DOC_TYPE) {
                    return true;
                }
                if ($reader->nodeType === \XMLReader::ELEMENT) {
                    return false;
                }
            }

            return null;
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Listet alle XML-/JSON-Dateien im Import-Ordner auf.
     *
     * @return array  Array von ['name' => string, 'size' => int, 'date' => string, 'size_human' => string]
     */
    public function scan_import_folder(): array
    {
        $files = [];

        foreach ($this->get_import_sources() as $sourceKey => $source) {
            $dir = (string) ($source['path'] ?? '');
            if ($dir === '' || !is_dir($dir)) {
                continue;
            }

            foreach (['*.xml', '*.json'] as $pattern) {
                foreach (glob(rtrim($dir, DIRECTORY_SEPARATOR . '/') . DIRECTORY_SEPARATOR . $pattern) ?: [] as $path) {
                    $size = (int) filesize($path);
                    $mtime = (int) filemtime($path);
                    $files[] = [
                        'name'         => basename($path),
                        'size'         => $size,
                        'size_human'   => $this->format_bytes($size),
                        'date'         => date('d.m.Y H:i', $mtime),
                        'timestamp'    => $mtime,
                        'source_key'   => $sourceKey,
                        'source_label' => (string) ($source['label'] ?? $sourceKey),
                        'source_hint'  => (string) ($source['hint'] ?? ''),
                    ];
                }
            }
        }

        // Neueste zuerst
        usort($files, static fn ($a, $b) => ((int) ($b['timestamp'] ?? 0)) <=> ((int) ($a['timestamp'] ?? 0)));

        return $files;
    }

    /**
     * @return array<string, array{path:string,label:string,hint:string}>
     */
    private function get_import_sources(): array
    {
        $sources = [];

        $uploadDir = $this->get_import_dir();
        if ($uploadDir !== '') {
            $sources['uploads'] = [
                'path' => $uploadDir,
                'label' => 'Uploads / import',
                'hint' => 'Standard-Importordner im Upload-Verzeichnis',
            ];
        }

        $bundledDir = CMS_IMPORTER_PLUGIN_DIR . 'wp_import_files/';
        if (is_dir($bundledDir)) {
            $sources['bundled'] = [
                'path' => $bundledDir,
                'label' => 'Plugin / wp_import_files',
                'hint' => 'Mitgelieferter XML-/JSON-Ordner im Plugin',
            ];
        }

        $legacyBundledDir = CMS_IMPORTER_PLUGIN_DIR . 'wp_import/';
        if (is_dir($legacyBundledDir)) {
            $sources['wp_import'] = [
                'path' => $legacyBundledDir,
                'label' => 'Plugin / wp_import',
                'hint' => 'Bestehender Import-Ordner für XML-/JSON-Dateien im Plugin',
            ];
        }

        return $sources;
    }

    private function get_import_source(string $sourceKey): ?array
    {
        $sources = $this->get_import_sources();
        return $sources[$sourceKey] ?? null;
    }

    // ── DB-Hilfsmethoden ──────────────────────────────────────────────────────

    private function get_report_path(int $log_id, string $format = 'html'): ?string
    {
        if (!class_exists('CMS\Database')) {
            return null;
        }
        $db = CMS\Database::instance();
        $p  = $db->getPrefix();
        $path = $db->get_var(
            "SELECT meta_report_path FROM {$p}import_log WHERE id = ?",
            [$log_id]
        ) ?: null;

        if (!$path) {
            return null;
        }

        $format = strtolower($format) === 'md' ? 'md' : 'html';
        $candidate = $format === 'md'
            ? (string) $path
            : (preg_replace('/\.md$/i', '.html', (string) $path) ?? (string) $path);

        if ($format === 'html' && !file_exists($candidate)) {
            $candidate = (string) $path;
        }

        return $this->validate_report_path($candidate);
    }

    private function get_recent_logs(int $limit = 10): array
    {
        if (!class_exists('CMS\Database')) {
            return [];
        }
        $db = CMS\Database::instance();
        $p  = $db->getPrefix();
        try {
            $logs = $db->get_results(
                "SELECT * FROM {$p}import_log ORDER BY started_at DESC LIMIT ?",
                [$limit]
            ) ?? [];
            // Audit 4.3.6 AIHUB-06: nach einer Bereinigung beendete Imports (kein „Fortsetzen“ mehr).
            foreach ($logs as $log) {
                $log->aborted = class_exists('CMS_Importer_Service') && CMS_Importer_Service::is_aborted_log($log);
            }

            return $logs;
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function get_available_authors(): array
    {
        if (!class_exists('CMS\Database')) {
            return [];
        }

        $db = CMS\Database::instance();
        $p = $db->getPrefix();

        try {
            $rows = $db->get_results(
                "SELECT id, username, display_name, email, role, status
                 FROM {$p}users
                 WHERE status = 'active'
                 ORDER BY display_name ASC, username ASC"
            ) ?: [];

            return array_map(static function (object $row): array {
                return [
                    'id' => (int) ($row->id ?? 0),
                    'username' => (string) ($row->username ?? ''),
                    'display_name' => (string) ($row->display_name ?? ''),
                    'email' => (string) ($row->email ?? ''),
                    'role' => (string) ($row->role ?? ''),
                ];
            }, $rows);
        } catch (\Throwable) {
            return [];
        }
    }

    // ── Hilfsmethoden ──────────────────────────────────────────────────────────

    private function upload_error_message(int $code): string
    {
        $messages = [
            UPLOAD_ERR_INI_SIZE   => 'Datei überschreitet php.ini upload_max_filesize (' . (string) ini_get('upload_max_filesize') . '). Lege sie per FTP in den Import-Ordner und starte den Import dort.',
            UPLOAD_ERR_FORM_SIZE  => 'Datei überschreitet MAX_FILE_SIZE des Formulars.',
            UPLOAD_ERR_PARTIAL    => 'Datei wurde nur teilweise hochgeladen.',
            UPLOAD_ERR_NO_FILE    => 'Keine Datei wurde hochgeladen.',
            UPLOAD_ERR_NO_TMP_DIR => 'Temporäres Verzeichnis fehlt.',
            UPLOAD_ERR_CANT_WRITE => 'Datei konnte nicht auf die Festplatte geschrieben werden.',
            UPLOAD_ERR_EXTENSION  => 'Upload durch PHP-Extension abgebrochen.',
        ];
        return $messages[$code] ?? 'Unbekannter Upload-Fehler (Code: ' . $code . ')';
    }

    private function format_bytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' KB';
        }
        return round($bytes / 1048576, 1) . ' MB';
    }

    private function is_valid_request_token(string $token, string $action): bool
    {
        if (!class_exists('CMS\Security')) {
            return false;
        }

        $security = CMS\Security::instance();
        if ($token === '') {
            return false;
        }

        if (method_exists($security, 'verifyPersistentToken')) {
            return $security->verifyPersistentToken($token, $action);
        }

        return $security->verifyNonce($token, $action);
    }

    private function looks_like_supported_import(string $file_path, array $parsed): bool
    {
        if (($parsed['source_format'] ?? '') === 'rank_math_json') {
            return (isset($parsed['redirects']) && is_array($parsed['redirects']))
                || (!empty($parsed['seo_settings']['settings']) && is_array($parsed['seo_settings']['settings']));
        }

        $wxrVersion = trim((string) ($parsed['site']['wxr_version'] ?? ''));
        if ($wxrVersion !== '') {
            return true;
        }

        $structuredCounts = [
            count($parsed['authors'] ?? []),
            count($parsed['attachments'] ?? []),
            count($parsed['posts'] ?? []),
            count($parsed['pages'] ?? []),
            count($parsed['tables'] ?? []),
            count($parsed['redirects'] ?? []),
            count($parsed['others'] ?? []),
        ];

        foreach ($structuredCounts as $count) {
            if ($count > 0) {
                return true;
            }
        }

        $contents = @file_get_contents($file_path, false, null, 0, 262144);
        if ($contents === false) {
            return false;
        }

        $contents = ltrim($contents, "\xEF\xBB\xBF\x00\x09\x0A\x0D ");
        if ($contents === '') {
            return false;
        }

        if (str_contains($contents, '"redirections"')) {
            return true;
        }
        return str_contains($contents, 'wordpress.org/export/')
            || str_contains($contents, '<wp:wxr_version>')
            || str_contains($contents, 'xmlns:wp="http://wordpress.org/export/')
            || str_contains($contents, "xmlns:wp='http://wordpress.org/export/");
    }

    private function sanitize_import_filename(string $filename): string
    {
        $filename = basename(str_replace('\\', '/', $filename));
        $filename = preg_replace('/[^A-Za-z0-9._-]/', '-', $filename) ?? '';
        $filename = trim($filename, '.-_');
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

        if ($filename === '' || !in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            return '';
        }

        $name = (string) pathinfo($filename, PATHINFO_FILENAME);
        $name = trim(preg_replace('/-+/', '-', $name) ?? '', '-_');
        if ($name === '') {
            $name = 'import';
        }

        return mb_substr($name, 0, 120) . '.' . $extension;
    }

    private function build_import_job_id(): string
    {
        return 'import-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4));
    }

    private function prefix_import_job_filename(string $filename, string $jobId): string
    {
        $safeJobId = preg_replace('/[^a-zA-Z0-9_-]+/', '-', strtolower(trim($jobId))) ?? '';
        $safeJobId = trim($safeJobId, '-_');
        if ($safeJobId === '') {
            return $filename;
        }

        $base = (string) pathinfo($filename, PATHINFO_FILENAME);
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        $base = trim($base, '-_');
        if ($base === '') {
            $base = 'import';
        }

        $maxBaseLength = max(20, 180 - strlen($safeJobId) - strlen($extension) - 2);
        $base = function_exists('mb_substr') ? mb_substr($base, 0, $maxBaseLength) : substr($base, 0, $maxBaseLength);

        return $safeJobId . '-' . $base . '.' . $extension;
    }

    private function build_unique_import_path(string $directory, string $filename): string
    {
        $directory = rtrim($directory, DIRECTORY_SEPARATOR . '/') . '/';
        $base = (string) pathinfo($filename, PATHINFO_FILENAME);
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        $candidate = $directory . $filename;

        if (!file_exists($candidate)) {
            return $candidate;
        }

        $suffix = date('Ymd-His') . '-' . bin2hex(random_bytes(4));
        return $directory . mb_substr($base, 0, 96) . '-' . $suffix . '.' . $extension;
    }

    private function validate_import_file_path(string $filePath, string $sourceDirectory): ?string
    {
        $realDirectory = realpath($sourceDirectory);
        $realFile = realpath($filePath);

        if ($realDirectory === false || $realFile === false || !is_file($realFile) || !is_readable($realFile)) {
            return null;
        }

        $directory = rtrim(str_replace('\\', '/', $realDirectory), '/') . '/';
        $file = str_replace('\\', '/', $realFile);
        if (!str_starts_with($file, $directory)) {
            return null;
        }

        $extension = strtolower((string) pathinfo($file, PATHINFO_EXTENSION));
        return in_array($extension, self::ALLOWED_EXTENSIONS, true) ? $realFile : null;
    }

    private function validate_report_path(string $path): ?string
    {
        $reportDir = realpath(CMS_IMPORTER_PLUGIN_DIR . 'reports/');
        $realPath = realpath($path);

        if ($reportDir === false || $realPath === false || !is_file($realPath) || !is_readable($realPath)) {
            return null;
        }

        $directory = rtrim(str_replace('\\', '/', $reportDir), '/') . '/';
        $file = str_replace('\\', '/', $realPath);
        if (!str_starts_with($file, $directory)) {
            return null;
        }

        $extension = strtolower((string) pathinfo($file, PATHINFO_EXTENSION));
        return in_array($extension, ['md', 'html'], true) ? $realPath : null;
    }
}
