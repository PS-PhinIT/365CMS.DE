<?php
declare(strict_types=1);

/**
 * KI-Hilfe im Editor eigener Inhaltstypen (4.4.3, F8-8), JSON: Kurztext vorschlagen (`summary`), Kurztext überarbeiten (`rewrite`),
 * Deutsch nach Englisch übersetzen (`translate`). Gespeichert wird nichts.
 *
 * Auch für Rollen ohne Admin-Status, sofern sie Einträge dieses Typs bearbeiten dürfen, das Recht `use_ai_*` besitzen und ein
 * Kontingent haben ({@see \CMS\Services\AI\AiRoleAccess}).
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Security;
use CMS\Services\AI\AiRoleAccess;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeRepository;

\CMS\CacheManager::instance()->sendResponseHeaders('private');
header('Content-Type: application/json; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow, noarchive');

$answer = static function (int $status, array $data): never {
    http_response_code($status);
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON-Antwort mit Content-Type application/json
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$text = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';

$task = $text('task');
$type = ContentTypeRepository::getInstance()->byKey($text('type'));
if ($type === null || !ContentEntryService::canCreate($type) || !AiRoleAccess::allows($task)) {
    $answer(403, ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.']);
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    $answer(405, ['success' => false, 'error' => 'Nur POST ist erlaubt.']);
}
if (!Security::instance()->verifyPersistentToken($text('csrf_token'), 'admin_ai_assist')) {
    $answer(403, ['success' => false, 'error' => 'Das Formular ist abgelaufen. Bitte die Seite neu laden.']);
}
if (function_exists('set_time_limit')) {
    set_time_limit(300);
}

$auth = Auth::instance();
$userId = (int) ($auth->getCurrentUser()->id ?? 0);
if ($task === 'translate') {
    require_once __DIR__ . '/modules/system/AiEditorJsTranslationModule.php';
    // Andere Rollen: je 40 Blöcke eine Anfrage, sonst wäre das Kontingent mit langen Texten zu umgehen.
    $result = (new AiEditorJsTranslationModule($auth->isAdmin() ? 0 : 40))->handleRequest(['content_type' => 'editorjs', 'source_locale' => 'de', 'target_locale' => 'en'] + $_POST, $userId);
} else {
    require_once __DIR__ . '/modules/system/AiAssistModule.php';
    $result = (new AiAssistModule())->draft($task, $text('locale') === 'en' ? 'en' : 'de', $text('title'), $text('excerpt'), $text('editor_data'), $userId);
}
$answer(!empty($result['success']) ? 200 : 422, $result);
