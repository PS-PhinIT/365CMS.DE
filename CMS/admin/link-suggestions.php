<?php
declare(strict_types=1);

/**
 * Passende interne Links für den Text im Editor (4.4.2, V50-39), JSON. Der Text kommt aus dem Browser und muss nicht gespeichert sein;
 * geändert wird nichts. Die Antwort nennt nur öffentlich sichtbare Inhalte.
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Security;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\CoreModuleService;
use CMS\Services\Links\InternalLinkAdvisor;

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

$auth = Auth::instance();
$type = $text('content_type');
// Ohne Administratorrolle öffnet `content.editors` die Vorschläge für Beiträge und Seiten; vorgeschlagen werden nur veröffentlichte Inhalte.
$allowed = match ($type) {
    'post' => ($auth->isAdmin() && ($auth->hasCapability('edit_all_posts') || $auth->hasCapability('edit_own_posts'))) || DelegatedAdminAccess::opensEditor('posts'),
    'page' => ($auth->isAdmin() && $auth->hasCapability('manage_pages')) || DelegatedAdminAccess::opensEditor('pages'),
    'content_entry' => $auth->isAdmin() && array_any(ContentTypeRepository::getInstance()->all(), ContentEntryService::canCreate(...)),
    default => false,
};
if (!$allowed || !CoreModuleService::getInstance()->isModuleEnabled('seo')) {
    $answer(403, ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.']);
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    $answer(405, ['success' => false, 'error' => 'Nur POST ist erlaubt.']);
}
if (!Security::instance()->verifyPersistentToken($text('csrf_token'), 'admin_link_suggestions')) {
    $answer(403, ['success' => false, 'error' => 'Das Formular ist abgelaufen. Bitte die Seite neu laden.']);
}
$locale = $text('locale');
$segments = json_decode($text('segments'), true, 3);
$links = json_decode($text('links'), true, 3);
if (!in_array($locale, InternalLinkAdvisor::locales(), true) || !is_array($segments) || !is_array($links) || strlen($text('segments')) > 1_000_000 || count($segments) > 5000 || count($links) > 2000) {
    $answer(422, ['success' => false, 'error' => 'Der Text ist zu lang oder unvollständig.']);
}

$answer(200, ['success' => true, 'suggestions' => (new InternalLinkAdvisor())->suggest(
    $type,
    (int) $text('content_id'),
    $locale,
    array_values(array_filter($segments, 'is_string')),
    array_values(array_filter($links, 'is_string'))
)]);
