<?php
declare(strict_types=1);

/**
 * Deutsche Editor-Inhalte mit dem Übersetzungsdienst nach Englisch übersetzen (4.4.0, V44-11.4), JSON. Gespeichert wird nichts: Der
 * Editor zeigt das Ergebnis als Vorschau. Antwortform wie `ai-translate-editorjs.php`, beide nutzt derselbe Editor-Code.
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Json;
use CMS\Security;
use CMS\Services\Content\Translation\EditorJsTextMap;
use CMS\Services\Content\Translation\MachineTranslationService;
use CMS\Services\Content\Translation\Provider\TranslationProviderException;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Slug;

\CMS\CacheManager::instance()->sendResponseHeaders('private');
header('Content-Type: application/json; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow, noarchive');

$answer = static function (int $status, array $data): never {
    http_response_code($status);
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON-Antwort mit Content-Type application/json
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};
$text = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';

if (!Auth::instance()->isAdmin() || !in_array($text('content_type'), ['post', 'page'], true) || !TranslationEditorService::canEdit($text('content_type'))) {
    $answer(403, ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.']);
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    $answer(405, ['success' => false, 'error' => 'Nur POST ist erlaubt.']);
}
if (!Security::instance()->verifyPersistentToken($text('csrf_token'), 'admin_translation_service')) {
    $answer(403, ['success' => false, 'error' => 'Das Formular ist abgelaufen. Bitte die Seite neu laden.']);
}
if (strlen($text('editor_data')) > 2_000_000 || mb_strlen($text('title')) > 255 || mb_strlen($text('excerpt')) > 5000) {
    $answer(422, ['success' => false, 'error' => 'Der Text ist zu lang.', 'error_code' => 'not_retryable']);
}

$document = Json::decodeArray($text('editor_data'), []);
$document = is_array($document['blocks'] ?? null) ? $document : ['blocks' => []];
try {
    $translated = MachineTranslationService::getInstance()->translateContent([
        'title' => $text('title'),
        'excerpt' => $text('excerpt'),
        'content' => $document['blocks'] !== [] ? (string) json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '',
    ], 'en');
} catch (TranslationProviderException $e) {
    $answer(422, ['success' => false, 'error' => $e->getMessage(), 'error_code' => 'not_retryable']);
}
$content = Json::decodeArray($translated['content'], ['blocks' => []]);
$segments = 0;
EditorJsTextMap::map($document, static function (string $text) use (&$segments): string {
    $segments++;

    return $text;
});

$answer(200, [
    'success' => true,
    'message' => 'Übersetzt.',
    'provider' => ['label' => MachineTranslationService::getInstance()->status()['label']],
    'preview_required' => true,
    'result_mode' => 'preview',
    'warnings' => [],
    'translation' => [
        'title' => $translated['title'],
        'excerpt' => $translated['excerpt'],
        'slug' => $translated['title'] !== '' ? Slug::fromText($translated['title']) : '',
        'content_data' => $content,
    ],
    'stats' => ['translated_blocks' => count($content['blocks'] ?? []), 'translated_segments' => $segments],
]);
