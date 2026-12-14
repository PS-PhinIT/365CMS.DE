<?php
/**
 * HTTP-Frontend der Abnahme `http.php` (4.3.0, W4.1), läuft unter `php -S` hinter nginx. Führt die Admin-Pfade des Importers
 * aus, die auch die AJAX-Endpunkte nutzen: `action=start` → `CMS_Importer_Admin::process_xml_file()` (legt den Import an und
 * läuft den ersten Schritt), `action=step` → `continue_import()` (`cms_importer_import_step`), `action=whole` → der Import
 * in einem Stück wie vor 4.3.0 (`CMS_Importer_Service::import()`). Antwort JSON wie die AJAX-Endpunkte.
 *
 * Umgebung: `CMS_IMPORT_SITE_DIR`, `CMS_IMPORT_DB` (Name der Test-Datenbank), optional `CMS_IMPORT_STEP_SECONDS`.
 * Nonce und Anmeldung prüft das Frontend nicht (die Endpunkte prüfen sie vor diesen Aufrufen); `CMS\Auth` ist ein Ersatz
 * mit Benutzer 1, damit keine Sitzung startet.
 */

declare(strict_types=1);

namespace CMS {
    final class Auth
    {
        public static function getCurrentUser(): ?object
        {
            return (object) ['id' => 1];
        }
    }
}

namespace {
    require_once __DIR__ . '/lib.php';
    require_once ABSPATH . 'plugins/cms-importer/includes/class-admin.php';

    header('Content-Type: application/json; charset=utf-8');
    $db = new MariaDbTestDatabase(MariaDbTestDatabase::connect((string) getenv('CMS_IMPORT_DB')), (string) getenv('CMS_IMPORT_DB'));
    (new ReflectionProperty(\CMS\Database::class, 'instance'))->setValue(null, $db);
    $seconds = (float) (getenv('CMS_IMPORT_STEP_SECONDS') ?: 0);
    if ($seconds > 0) {
        \CMS\Hooks::addFilter('cms_importer_step_seconds', static fn (): float => $seconds);
    }

    $admin = CMS_Importer_Admin::instance();
    $call = static fn (string $method, mixed ...$args): array => (new ReflectionMethod($admin, $method))->invoke($admin, ...$args);
    $started = microtime(true);
    $action = (string) ($_GET['action'] ?? '');
    $file = UPLOAD_PATH . 'import/' . basename((string) ($_GET['file'] ?? ''));
    try {
        [$message, $type, $result] = match ($action) {
            'start' => $call('process_xml_file', $file, basename($file), 'import'),
            'step'  => $call('continue_import', (int) ($_GET['log_id'] ?? 0)),
            'whole' => (static function () use ($file): array {
                $parsed = (new CMS_Importer_XML_Parser())->parse($file);
                $r = (new CMS_Importer_Service())->import($parsed, basename($file), 1, ['download_images' => false]);

                return [empty($r['error']) ? 'fertig' : (string) $r['error'], empty($r['error']) ? 'success' : 'error', $r];
            })(),
            default => ['Unbekannte Aktion', 'error', null],
        };
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e::class . ': ' . $e->getMessage()]);
        exit;
    }
    echo json_encode($type === 'error'
        ? ['success' => false, 'error' => $message, 'busy' => !empty($result['busy'])]
        : ['success' => true, 'message' => $message, 'result' => $result, 'seconds' => round(microtime(true) - $started, 2)]);
}
