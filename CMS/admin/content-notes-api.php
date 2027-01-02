<?php
declare(strict_types=1);

/**
 * Notizen und Aufgaben an Inhalten (4.5.1, V50-08) – Route: /admin/content-notes-api, nur POST.
 *
 * Felder: content_type (post, page oder Schlüssel eines Inhaltstyps), content_id, locale, action:
 * - create, reply (parent_id), update (note_id): body, notify, mentions[], bei Notizen auch block, block_json, assignee, due_on
 * - resolve, reopen, delete: note_id
 * - people: people_q; Personen, die den Inhalt öffnen dürfen, ohne Mailadressen
 *
 * Mit `Accept: application/json` kommt JSON mit allen Notizen dieser Sprache zurück. Ein Formular ohne JavaScript führt zurück in den
 * Editor, mit `return=reviews` auf die Seite „Freigaben und Aufgaben“; die Meldung und abgelehnte Eingaben zeigt partials/content-notes.php.
 *
 * Inhalt, Sprachfassung oder Notiz unbekannt oder ohne Recht: immer 404 ohne Grund.
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Database;
use CMS\Security;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\Approval\ContentReviews;
use CMS\Services\Content\Notes\ContentNoteBlocks;
use CMS\Services\Content\Notes\ContentNoteService;

\CMS\CacheManager::instance()->sendResponseHeaders('private');
header('X-Robots-Tag: noindex, nofollow, noarchive');

$text = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$number = static fn (string $key): int => ctype_digit($text($key)) && strlen($text($key)) < 11 ? (int) $text($key) : 0;
$wantsJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
$returnTo = '/admin';

/** @param array<string, mixed> $form Eingaben, die der Editor wieder zeigen soll */
$answer = static function (int $status, array $data, array $form = []) use ($wantsJson, &$returnTo): never {
    if (!$wantsJson && $returnTo !== '/admin') {
        $_SESSION['content_notes_flash'] = ['success' => $data['success'], 'message' => (string) ($data['message'] ?? ''), 'people' => $data['people'] ?? null] + $form;
        header('Location: ' . $returnTo, true, 303);
        exit;
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON-Antwort mit Content-Type application/json
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$refuse = static fn (int $status, string $name): never => $answer($status, ['success' => false, 'message' => ContentNoteService::text($name)]);

$auth = Auth::instance();
if (!$auth->isLoggedIn() || (!$auth->isAdmin() && !DelegatedAdminAccess::routerAllows(DelegatedAdminAccess::NOTES_API_PAGE))) {
    $refuse(403, 'error_denied');
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    header('Allow: POST');
    $refuse(405, 'error_post_only');
}
if (!Security::instance()->verifyPersistentToken($text('csrf_token'), 'admin_content_notes')) {
    $refuse(403, 'error_expired');
}

$user = $auth->currentUser();
$userId = (int) ($user->id ?? 0);
$role = (string) ($user->role ?? '');
$service = ContentNoteService::getInstance();
$content = $service->available() ? $service->access->content($text('content_type'), $number('content_id'), $text('locale')) : null;
if ($content === null || !$service->access->canOpen($role, $userId, $content['type'], $content['locale'], $content['author_id'], $content['subject'])) {
    $refuse(404, 'error_not_found');
}
$pageOf = static fn (int $note = 0): string => $text('return') === 'reviews' && ContentReviews::canAccess()
    ? ContentReviews::url($content['type'], $content['id'], $content['locale']) . ($note > 0 ? '#contentNote-' . $note : '#contentNotes-' . $content['locale'])
    : ContentNoteService::editorUrl($content['type'], $content['id'], $content['locale'], $note);
$returnTo = $pageOf();

$noteId = $number('note_id');
$action = $text('action');
$input = [
    'body' => $text('body'),
    'notify' => $text('notify') === '1',
    'mentions' => array_slice(array_map(intval(...), array_filter((array) ($_POST['mentions'] ?? []), static fn (mixed $id): bool => is_string($id) && ctype_digit($id) && strlen($id) < 11)), 0, 100),
    'assignee' => $text('assignee') === 'me' ? $userId : $number('assignee'),
    'due_on' => $text('due_on'),
] + (isset($_POST['block']) ? ['block' => $text('block'), 'block_json' => $text('block_json')] : []);
$form = ['key' => $content['type'] . ':' . $content['id'] . ':' . $content['locale'], 'form' => $input + ['mode' => $text('mode'), 'note_id' => $noteId ?: $number('parent_id'), 'people_q' => mb_substr($text('people_q'), 0, 100)]];

if ($action === 'people') {
    $people = $service->access->search($text('people_q'), $content);
    $answer(200, ['success' => true, 'people' => $people, 'message' => $people === [] ? ContentNoteService::text('people_none') : ''], $form);
}
$result = match ($action) {
    'create' => $service->create($content, $input, $userId),
    'reply' => $service->create($content, ['parent_id' => $number('parent_id') ?: -1] + $input, $userId),
    'update' => $service->update($content, $noteId, $input, $userId, $role),
    'resolve', 'reopen' => $service->setDone($content, $noteId, $action === 'resolve', $userId),
    'delete' => $service->delete($content, $noteId, $userId, $role),
    default => ['success' => false, 'message' => ContentNoteService::text('error_action'), 'code' => 'invalid'],
};
if (!$result['success']) {
    $status = ['not_found' => 404, 'forbidden' => 403, 'rate_limit' => 429][$result['code'] ?? ''] ?? 422;
    $answer($status, ['success' => false, 'message' => $result['message']], $form);
}
if (($result['note_id'] ?? 0) > 0) {
    $returnTo = $pageOf($result['note_id']);
}
if (($result['notified'] ?? 0) > 0) {
    $result['message'] .= ' ' . ContentNoteService::text($result['notified'] === 1 ? 'notified_one' : 'notified_many', $result['notified']);
}
$notes = [];
if ($wantsJson) {
    $blocks = [$content['locale'] => ContentNoteBlocks::stored(Database::instance(), $content['type'], $content['id'], $content['locale'])];
    $notes = $service->notesOf($content['type'], $content['id'], $blocks, $userId, $role)[$content['locale']];
}
$answer(200, ['success' => true, 'message' => $result['message'], 'note_id' => $result['note_id'] ?? 0, 'notes' => $notes], ['key' => $form['key']]);
