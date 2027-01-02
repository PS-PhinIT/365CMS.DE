<?php
declare(strict_types=1);

/**
 * Prüfhilfe für Barrierefreiheit im Editor (4.5.4, V50-13) – Route: /admin/accessibility-check, nur POST.
 *
 * ?type=post|page|<Schlüssel eines Inhaltstyps>&id=<Nummer, 0 = noch nicht gespeichert>&locale=de|en|de,en
 *
 * Ohne `accessibility_action` prüft die Seite den Text, wie er im Formular steht: Die Felder des Editor-Formulars kommen unverändert mit,
 * gespeichert wird nichts. Mit `ignore` (finding_id, reason) und `restore` (finding_id) blendet sie einen Fund aus oder zeigt ihn wieder.
 *
 * Mit `Accept: application/json` kommt JSON für js/admin-accessibility.js zurück, sonst eine Ergebnisseite. Inhalt unbekannt oder ohne
 * Recht: immer 404 ohne Grund.
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Database;
use CMS\Security;
use CMS\Services\Accessibility\AccessibilityReportService;
use CMS\Services\Accessibility\AccessibilityRules;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\CustomFields\CustomFieldValueBag;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\ContentEditPermission;

require_once __DIR__ . '/modules/content/AccessibilityModule.php';

\CMS\CacheManager::instance()->sendResponseHeaders('private');
header('X-Robots-Tag: noindex, nofollow, noarchive');

$text = static fn (array $from, string $key): string => is_string($from[$key] ?? null) ? $from[$key] : '';
$number = static fn (array $from, string $key): int => ctype_digit($text($from, $key)) && strlen($text($from, $key)) < 11 ? (int) $text($from, $key) : 0;
$wantsJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');

/** @param array<string, mixed> $data `success`, `message`, nach einer Prüfung `result` */
$answer = static function (int $status, array $data) use ($wantsJson, $text): never {
    http_response_code($status);
    if ($wantsJson) {
        header('Content-Type: application/json; charset=UTF-8');
        // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON-Antwort mit Content-Type application/json
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    $checkUrl = AccessibilityModule::checkUrl($text($_GET, 'type'), (int) $text($_GET, 'id'), $text($_GET, 'locale'));
    $checkToken = Auth::instance()->isLoggedIn() ? Security::instance()->generateToken(AccessibilityModule::CHECK_CSRF) : '';
    $pageTitle = AccessibilityModule::text('result_title');
    $activePage = 'accessibility-report';
    $pageAssets = [];
    require __DIR__ . '/partials/header.php';
    require __DIR__ . '/partials/sidebar.php';
    require __DIR__ . '/views/content/accessibility-result.php';
    require __DIR__ . '/partials/footer.php';
    exit;
};
$refuse = static fn (int $status, string $name): never => $answer($status, ['success' => false, 'message' => AccessibilityModule::text($name)]);

$auth = Auth::instance();
if (!$auth->isLoggedIn() || (!$auth->isAdmin() && !DelegatedAdminAccess::routerAllows(DelegatedAdminAccess::ACCESSIBILITY_CHECK_PAGE))) {
    $refuse(403, 'error_denied');
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    header('Allow: POST');
    $refuse(405, 'error_post_only');
}
if (!Security::instance()->verifyPersistentToken($text($_POST, 'accessibility_token'), AccessibilityModule::CHECK_CSRF)) {
    $refuse(403, 'error_expired');
}

$type = $text($_GET, 'type');
$id = $number($_GET, 'id');
$locales = array_values(array_unique(explode(',', $text($_GET, 'locale'))));
$entryType = in_array($type, [ContentEditPermission::TYPE_POST, ContentEditPermission::TYPE_PAGE], true) ? null : ContentTypeRepository::getInstance()->byKey($type);
$can = static fn (string $right): bool => $auth->hasCapability($right);
$row = [];
if ($entryType !== null) {
    $row = $id > 0 ? (ContentEntryRepository::getInstance()->find($entryType, $id) ?? null) : [];
    $allowed = $row !== null && ($id > 0 ? ContentEntryService::canEdit($entryType, $row, AccessibilityModule::userId()) : ContentEntryService::canCreate($entryType));
} elseif ($type === ContentEditPermission::TYPE_POST || $type === ContentEditPermission::TYPE_PAGE) {
    if ($id > 0) {
        $db = Database::instance();
        $row = $db->execute('SELECT * FROM ' . $db->getPrefix() . ($type === ContentEditPermission::TYPE_POST ? 'posts' : 'pages') . ' WHERE id = ?', [$id])->fetch(\PDO::FETCH_ASSOC) ?: null;
    }
    $allowed = $row !== null && ($id > 0 ? ContentEditPermission::currentUserCanEdit($type, (int) ($row['author_id'] ?? 0), RightsSubject::ofRow($type, $row)) : ContentEditPermission::canEditAnyOfType($type, $can));
} else {
    $allowed = false;
}
if (!$allowed || array_diff($locales, ['de', 'en']) !== []) {
    $refuse(404, 'error_not_found');
}

$action = $text($_POST, 'accessibility_action');
if ($action === 'ignore' || $action === 'restore') {
    $result = (new AccessibilityModule())->mark($number($_POST, 'finding_id'), $action === 'restore' ? $action : $text($_POST, 'reason'));
    $answer($result['success'] ? 200 : 404, ['success' => $result['success'], 'message' => $result['message'] ?? $result['error']]);
}

// Wie gespeichert geprüft würde: der Text der Sprache und im Deutschen die eigenen Felder mit formatiertem Text.
$service = AccessibilityReportService::getInstance();
$result = ['errors' => 0, 'hints' => 0, 'ignored' => 0, 'unchecked' => 0, 'truncated' => false, 'findings' => []];
foreach ($locales as $locale) {
    $fields = ['content' => $text($_POST, $locale === 'de' ? 'content' : 'content_' . $locale)];
    if ($locale === 'de') {
        $stored = is_string($row['custom_fields_json'] ?? null) ? $row['custom_fields_json'] : null;
        $values = CustomFieldValueBag::fromJson(CustomFieldService::getInstance()->applyInput($type, $_POST, $stored, false, true)['json'])->all();
        array_walk_recursive($values, static function (mixed $value) use (&$fields): void {
            if (is_string($value) && str_contains($value, '<')) {
                $fields['custom_fields'][] = $value;
            }
        });
    }
    $checked = $service->preview($entryType !== null ? 'content_entry' : $type, $id, $locale, $fields);
    foreach (['errors', 'hints', 'ignored', 'unchecked'] as $key) {
        $result[$key] += $checked[$key];
    }
    $result['truncated'] = $result['truncated'] || $checked['truncated'];
    foreach ($checked['findings'] as $finding) {
        $result['findings'][] = $finding + [
            'severity_label' => AccessibilityModule::severityLabel($finding['severity']),
            'severity_class' => AccessibilityModule::severityClass($finding['severity']),
            'place' => implode(' · ', array_filter([count($locales) > 1 ? LocaleRegistry::label($locale) : '', AccessibilityModule::place($finding)])),
            'reasons' => array_keys(AccessibilityRules::ignoreReasons($finding['rule'])),
            'reason_label' => AccessibilityRules::ignoreReasons()[$finding['ignore_reason']] ?? '',
        ];
    }
}

$answer(200, ['success' => true, 'message' => AccessibilityModule::resultText($result), 'result' => $result]);
