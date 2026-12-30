<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bild bearbeiten und Datei ersetzen (JSON) – Route: /admin/media-edit-api (4.4.1)
 *
 * POST action=save         path, alt_text, focus_x, focus_y
 * POST action=crop         path, x, y, w, h (Prozent), target=copy|replace
 * POST action=replace      path und `file` oder `upload_id` (Teilstücke über /api/upload mit purpose=replace)
 * POST action=suggest_alt  path; liefert nur einen Vorschlag
 *
 * Capability manage_media, CSRF-Aktion admin_media_edit (wiederverwendbar), Audit-Log je Änderung.
 */

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Logger;
use CMS\Security;
use CMS\Services\Media\AltTextSuggestionService;
use CMS\Services\Media\ChunkedUploadService;
use CMS\Services\Media\LocalUploadSource;
use CMS\WP_Error;

\CMS\CacheManager::instance()->sendResponseHeaders('private');
header('Content-Type: application/json; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow, noarchive');

$cmsMediaEditRespond = static function (int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$auth = Auth::instance();
if (!$auth->isLoggedIn() || !$auth->isAdmin() || !$auth->hasCapability('manage_media')) {
    $cmsMediaEditRespond(403, ['success' => false, 'error' => __('media_license.error.forbidden')]);
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    $cmsMediaEditRespond(405, ['success' => false, 'error' => __('media_license.error.post_only')]);
}
if (!Security::instance()->verifyPersistentToken((string) (is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : ''), 'admin_media_edit')) {
    $cmsMediaEditRespond(403, ['success' => false, 'code' => 'csrf', 'error' => __('media_license.error.csrf')]);
}

require_once __DIR__ . '/modules/media/MediaModule.php';

$text = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$number = static fn (string $key): float => is_numeric($_POST[$key] ?? null) ? (float) $_POST[$key] : NAN;
$action = $text('action');
$path = $text('path');
$userId = (int) ($auth->getCurrentUser()->id ?? 0);
$module = new MediaModule();
if ($action !== 'save' && function_exists('set_time_limit')) {
    set_time_limit(300);
}

try {
    switch ($action) {
        case 'save':
            $result = $module->savePresentation($path, $text('alt_text'), ['x' => $text('focus_x'), 'y' => $text('focus_y')]);
            $audit = ['media.presentation_updated', 'Alternativtext oder Fokuspunkt eines Bildes geändert'];
            break;

        case 'crop':
            $replace = $text('target') === 'replace';
            $result = $module->cropLibraryItem($path, ['x' => $number('x'), 'y' => $number('y'), 'w' => $number('w'), 'h' => $number('h')], $replace);
            $audit = ['media.cropped', $replace ? 'Bild zugeschnitten und ersetzt' : 'Zuschnitt eines Bildes angelegt'];
            break;

        case 'replace':
            $file = is_array($_FILES['file'] ?? null) && is_string($_FILES['file']['tmp_name'] ?? null) ? $_FILES['file'] : null;
            $assembled = null;
            if ($text('upload_id') !== '') {
                $finished = ChunkedUploadService::getInstance()->finish($userId, $text('upload_id'), 'replace');
                if ($finished instanceof WP_Error) {
                    $cmsMediaEditRespond(422, ['success' => false, 'error' => $finished->get_error_message()]);
                }
                $file = $finished['file'];
                $assembled = $file['tmp_name'];
            }
            if ($file === null) {
                $cmsMediaEditRespond(422, ['success' => false, 'error' => __('media_edit.no_file')]);
            }
            try {
                $result = $module->replaceLibraryItem($path, $file);
            } finally {
                if ($assembled !== null) {
                    LocalUploadSource::discard($assembled);
                }
            }
            $audit = ['media.replaced', 'Datei der Mediathek ersetzt'];
            break;

        case 'suggest_alt':
            // Der Aufruf eines KI-Dienstes kann dauern; die Sitzung blockiert so lange keine anderen Anfragen.
            session_write_close();
            $suggestion = AltTextSuggestionService::suggest($path, $userId);
            if ($suggestion instanceof WP_Error) {
                $cmsMediaEditRespond(422, ['success' => false, 'error' => $suggestion->get_error_message()]);
            }
            $cmsMediaEditRespond(200, ['success' => true, 'text' => $suggestion]);

        default:
            $cmsMediaEditRespond(400, ['success' => false, 'error' => __('media_license.error.unknown_action')]);
    }

    if (empty($result['success'])) {
        $cmsMediaEditRespond(422, $result);
    }
    AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, $audit[0], $audit[1], 'media', null, ['path' => $path, 'result_path' => (string) $result['path']], 'info');
    $cmsMediaEditRespond(200, $result);
} catch (\Throwable $e) {
    Logger::instance()->withChannel('admin.media')->error('Bild konnte nicht bearbeitet werden.', ['action' => $action, 'exception' => $e]);
    $cmsMediaEditRespond(500, ['success' => false, 'error' => __('media_edit.error')]);
}
