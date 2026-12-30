<?php
/**
 * Bearbeitungssperre und Konfliktprüfung (Release 4.4.0, V50-07). Mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER: zwei Administratoren
 * bearbeiten denselben Beitrag und dieselbe Seite über HTTP; kein Text geht verloren.
 *
 * Aufruf: php TESTS/edit-lock/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

$repo = dirname(__DIR__, 2);
define('ABSPATH', $repo . '/CMS/');
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Content\EditLockService;

T::$verbose = in_array('-v', $argv ?? [], true);
$source = static fn (string $file): string => (string) file_get_contents(ABSPATH . $file);

T::run('Version: Sprachen getrennt', static function (): void {
    T::check(!EditLockService::differs('a.b.c', 'a.b.c', 'de'), 'gleicher Stand');
    T::check(!EditLockService::differs('a.b.c', 'a.X.c', 'de'), 'DE-Editor: Änderung nur an EN stört nicht');
    T::check(EditLockService::differs('a.b.c', 'a.X.c', 'en'), 'EN-Editor: dieselbe Änderung ist ein Konflikt');
    T::check(EditLockService::differs('a.b.c', 'X.b.c', 'de') && !EditLockService::differs('a.b.c', 'X.b.c', 'en'), 'Änderung an DE');
    T::check(EditLockService::differs('a.b.c', 'a.b.X', 'de') && EditLockService::differs('a.b.c', 'a.b.X', 'en'), 'gemeinsame Felder zählen in beiden Sprachen');
    T::check(EditLockService::differs('kaputt', 'a.b.c', 'de'), 'unlesbare Version ist ein Konflikt, kein Freibrief');
});

T::run('Verträge', static function () use ($source): void {
    T::check(EditLockService::LOCK_TTL >= 2 * 60 && EditLockService::LOCK_TTL > 3 * EditLockService::PING_SECONDS, 'Ablauf übersteht gedrosselte Hintergrundfenster');
    foreach (['admin/views/posts/edit.php', 'admin/views/pages/edit.php'] as $view) {
        $code = $source($view);
        T::check(strpos($code, "partials/edit-guard.php'") > strpos($code, '<form') && strpos($code, "partials/edit-guard.php'") < strpos($code, '</form>'), "{$view}: Hinweis steht im Formular");
    }
    T::check(str_contains($source('assets/js/post-editor/autosave.js'), '!guard.canAutosave()'), 'Autosave pausiert bei fremder Sperre');
    T::check(!str_contains($source('assets/js/post-editor/edit-guard.js'), 'innerHTML'), 'Namen werden als Text gesetzt');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('editlock');
$pdo = $site->pdo();
$site->request('/');
$anna = $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$berndId = $site->createUser('bernd', 'Pruef-Kennwort-2!', 'admin');
$pdo->prepare("UPDATE cms_users SET display_name = ? WHERE id = ?")->execute(['Bernd <b>B</b>', $berndId]);
$bernd = $site->login('bernd', 'Pruef-Kennwort-2!');
T::check($anna !== null && $bernd !== null, 'zwei Administratoren angemeldet');

$json = static fn (string ...$texts): string => (string) json_encode(['time' => 1, 'version' => '2.30', 'blocks' => array_map(
    static fn (string $text): array => ['type' => 'paragraph', 'data' => ['text' => $text]],
    $texts
)]);

/** Formularfelder aus der Editorseite, wie sie der Browser absenden würde (ausgeblendete Felder reichen). */
$open = static function (string $kind, int $id, string $jar, string $lang = 'de') use ($site): array {
    $response = $site->request("/admin/{$kind}?action=edit&id={$id}" . ($lang === 'en' ? '&lang=en' : ''), $jar);
    $form = (string) (explode('</form>', explode('id="' . ($kind === 'posts' ? 'postForm' : 'pageForm') . '"', $response['body'], 2)[1] ?? '', 2)[0]);
    $fields = [];
    foreach (['csrf_token', 'editor_locale', 'edit_base_version', 'edit_session', 'seo_form_complete'] as $name) {
        preg_match('/name="' . $name . '" value="([^"]*)"/', $form, $match);
        $fields[$name] = html_entity_decode($match[1] ?? '', ENT_QUOTES);
    }
    preg_match('/data-api-token="([^"]+)"/', $response['body'], $match);

    return ['status' => $response['status'], 'html' => $response['body'], 'form' => $form, 'fields' => $fields + ['_action' => 'save', 'id' => (string) $id], 'api' => $match[1] ?? ''];
};
// Das Formular-Token gilt einmal; ein zweites Absenden desselben Stands holt ein neues, wie die erneut gezeigte Seite.
$save = static function (string $kind, array $opened, string $jar, array $input) use ($site, $open): array {
    static $used = [];
    $token = $opened['fields']['csrf_token'];
    if (isset($used[$token])) {
        $token = $open($kind, (int) $opened['fields']['id'], $jar)['fields']['csrf_token'];
    }
    $used[$token] = true;

    return $site->request("/admin/{$kind}", $jar, $input + ['csrf_token' => $token] + $opened['fields']);
};
$api = static function (string $action, array $opened, string $jar, array $input = []) use ($site): array {
    $response = $site->request('/admin/post-editor-api', $jar, $input + ['action' => $action, 'csrf_token' => $opened['api'], 'post_id' => $opened['fields']['id'], 'content_id' => $opened['fields']['id']] + $opened['fields']);

    return ['status' => $response['status'], 'data' => json_decode($response['body'], true) ?: []];
};
$row = static function (string $table, int $id) use ($pdo): array {
    $stmt = $pdo->prepare("SELECT * FROM cms_{$table} WHERE id = ?");
    $stmt->execute([$id]);

    return $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
};
$adminId = (int) $pdo->query("SELECT id FROM cms_users WHERE username = '" . LiveSite::ADMIN_USER . "'")->fetchColumn();
$pdo->prepare("INSERT INTO cms_posts (title, slug, content, excerpt, status, author_id) VALUES ('Start', 'start', ?, '', 'draft', ?)")->execute([$json('Ausgangstext'), $adminId]);
$postId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO cms_pages (title, slug, content, status, author_id) VALUES ('Startseite A', 'start-a', ?, 'draft', ?)")->execute([$json('Ausgangstext'), $adminId]);
$pageId = (int) $pdo->lastInsertId();

foreach (['posts' => $postId, 'pages' => $pageId] as $kind => $id) {
    T::run("{$kind}: zwei Bearbeiter, kein Textverlust", static function () use ($kind, $id, $open, $save, $row, $anna, $bernd, $json, $pdo): void {
        $type = $kind === 'posts' ? 'post' : 'page';
        $a = $open($kind, $id, $anna);
        T::same(200, $a['status'], 'Editor lädt');
        T::check(preg_match('/^[a-f0-9]{16}(\.[a-f0-9]{16}){2}$/', $a['fields']['edit_base_version']) === 1 && strlen($a['fields']['edit_session']) === 32, 'Formular trägt Version und Sitzung');
        T::check(str_contains($a['form'], 'data-lock-state="own"'), 'erstes Konto hält die Sperre');
        $b = $open($kind, $id, $bernd);
        T::check(str_contains($b['form'], 'data-lock-state="foreign"') && str_contains($b['form'], 'bearbeitet ' . ($type === 'page' ? 'diese Seite' : 'diesen Beitrag') . ' seit'), 'zweites Konto sieht, wer bearbeitet');

        $blocked = $save($kind, $b, $bernd, ['title' => 'Von Bernd', 'slug' => 'x-' . $kind, 'content' => $json('Text von Bernd'), 'status' => 'draft']);
        T::check($blocked['status'] === 200 && str_contains($blocked['body'], 'data-edit-conflict') && str_contains($blocked['body'], 'Übernehmen und meine Fassung speichern'), 'Speichern ohne Übernahme wird angehalten');
        T::same($json('Ausgangstext'), $row($kind, $id)['content'], 'nichts überschrieben');
        T::check(str_contains($blocked['body'], 'Text von Bernd') && str_contains($blocked['body'], 'Von Bernd'), 'Eingaben stehen weiter im Editor');

        $first = $save($kind, $a, $anna, ['title' => 'Von Anna', 'slug' => 'x-' . $kind, 'content' => $json('Ausgangstext', 'Absatz von Anna'), 'status' => 'draft', 'meta_description' => 'Beschreibung von Anna']);
        T::same(303, $first['status'] === 302 ? 303 : $first['status'], 'Inhaber speichert');
        T::check(str_contains($row($kind, $id)['content'], 'Absatz von Anna'), 'Text von Anna gespeichert');

        // Bernd hat noch den alten Stand geladen: jetzt auch ein Versionskonflikt.
        $conflict = $save($kind, $b, $bernd, ['title' => 'Von Bernd', 'slug' => 'x-' . $kind, 'content' => $json('Ausgangstext', 'Absatz von Bernd'), 'status' => 'draft']);
        T::check(str_contains($conflict['body'], 'Meine Fassung speichern') && str_contains($conflict['body'], 'hat um'), 'Konflikt nennt, wer gespeichert hat');
        T::check(str_contains($conflict['body'], '<del class="cms-diff-del"') && str_contains($conflict['body'], 'Beschreibung von Anna'), 'Unterschiede werden gezeigt');
        T::check(str_contains($row($kind, $id)['content'], 'Absatz von Anna'), 'Text von Anna steht noch');
        $sessionKept = str_contains($conflict['body'], 'name="edit_session" value="' . $b['fields']['edit_session'] . '"');
        T::check($sessionKept && str_contains($conflict['body'], 'name="edit_base_version" value="' . $b['fields']['edit_base_version'] . '"'), 'Version und Sitzung bleiben die des geladenen Stands');
        preg_match('/name="edit_conflict_confirm" value="([^"]+)"/', $conflict['body'], $confirm);
        $again = $save($kind, $b, $bernd, ['title' => 'Von Bernd', 'slug' => 'x-' . $kind, 'content' => $json('Ausgangstext', 'Absatz von Bernd'), 'status' => 'draft', 'edit_conflict_confirm' => 'f.f.f']);
        T::check(str_contains($again['body'], 'data-edit-conflict'), 'Bestätigung gilt nur für den gezeigten Stand');

        $confirmed = $save($kind, $b, $bernd, ['title' => 'Von Bernd', 'slug' => 'x-' . $kind, 'content' => $json('Ausgangstext', 'Absatz von Bernd'), 'status' => 'draft', 'edit_conflict_confirm' => $confirm[1] ?? '']);
        T::check(in_array($confirmed['status'], [302, 303], true) && str_contains($row($kind, $id)['content'], 'Absatz von Bernd'), 'bestätigte Fassung gespeichert');
        $revisions = (string) json_encode($pdo->query("SELECT content FROM cms_{$type}_revisions WHERE {$type}_id = {$id}")->fetchAll(\PDO::FETCH_COLUMN));
        T::check(str_contains($revisions, 'Absatz von Anna'), 'überschriebener Text liegt in den Revisionen');
        if ($type === 'post') {
            T::check(str_contains($revisions, 'Text von Bernd'), 'abgelehnte Eingaben liegen als Revision vor');
            T::check((int) $pdo->query("SELECT COUNT(*) FROM cms_post_revisions WHERE revision_type = 'conflict'")->fetchColumn() >= 1, 'eigene Revisionsart');
        }
    });
}

T::run('Meldung, Übernahme und Freigabe', static function () use ($postId, $pageId, $open, $api, $anna, $bernd, $pdo, $row, $json): void {
    foreach (['posts' => ['post', $postId], 'pages' => ['page', $pageId]] as $kind => [$type, $id]) {
        $pdo->exec('UPDATE cms_content_edit_locks SET user_id = 0');
        $a = $open($kind, $id, $anna);
        $b = $open($kind, $id, $bernd);
        T::same(['foreign', false], [$api('lock_ping', $b, $bernd, ['content_type' => $type])['data']['lock']['state'] ?? null, $api('lock_ping', $b, $bernd, ['content_type' => $type])['data']['changed'] ?? null], "{$type}: Meldung nimmt die Sperre nicht weg");
        T::same('own', $api('lock_takeover', $b, $bernd, ['content_type' => $type])['data']['lock']['state'] ?? null, "{$type}: Übernahme");
        $ping = $api('lock_ping', $a, $anna, ['content_type' => $type])['data'];
        T::same(['foreign', 'Bernd <b>B</b>'], [$ping['lock']['state'] ?? null, $ping['lock']['name'] ?? null], "{$type}: das andere Konto erfährt es");
        $api('lock_release', $a, $anna, ['content_type' => $type]);
        T::same('own', $api('lock_ping', $b, $bernd, ['content_type' => $type])['data']['lock']['state'] ?? null, "{$type}: fremde Sperre lässt sich nicht freigeben");
        $api('lock_release', $b, $bernd, ['content_type' => $type]);
        T::same('own', $api('lock_ping', $a, $anna, ['content_type' => $type])['data']['lock']['state'] ?? null, "{$type}: nach der Freigabe frei");
        $pdo->exec('UPDATE cms_content_edit_locks SET heartbeat_at = heartbeat_at - 200');
        T::same('own', $api('lock_ping', $b, $bernd, ['content_type' => $type])['data']['lock']['state'] ?? null, "{$type}: Sperre ohne Meldung läuft ab");
    }
    T::same(404, $api('lock_ping', $open('posts', $postId, $anna), $anna, ['content_type' => 'post', 'content_id' => '99999'])['status'], 'unbekannter Inhalt');
    T::same(404, $api('lock_ping', $open('posts', $postId, $anna), $anna, ['content_type' => 'users'])['status'], 'unbekannte Art');
    T::same(403, $api('lock_ping', $open('posts', $postId, $anna), $anna, ['content_type' => 'post', 'csrf_token' => 'falsch'])['status'], 'ohne gültiges Token');
});

T::run('Autosave', static function () use ($postId, $open, $api, $anna, $bernd, $pdo, $row, $json): void {
    $pdo->exec('UPDATE cms_content_edit_locks SET user_id = 0');
    $input = static fn (string $text): array => ['title' => 'Autosave', 'slug' => 'x-posts', 'content' => $json($text), 'status' => 'draft'];
    $a = $open('posts', $postId, $anna);
    $one = $api('autosave', $a, $anna, $input('Autosave eins'));
    T::check($one['status'] === 200 && ($one['data']['edit_version'] ?? '') !== '' && $one['data']['edit_version'] !== $a['fields']['edit_base_version'], 'Antwort nennt die neue Version');
    $two = $api('autosave', $a, $anna, $input('Autosave zwei'));
    T::same(200, $two['status'], 'dasselbe Fenster mit alter Version (abgebrochene Antwort) ist kein Konflikt');

    // Bernd übernimmt und speichert; Annas nächster Autosave darf nichts überschreiben.
    $b = $open('posts', $postId, $bernd);
    $api('lock_takeover', $b, $bernd, ['content_type' => 'post']);
    T::same(200, $api('autosave', $b, $bernd, $input('Text von Bernd nach Übernahme'))['status'], 'neuer Inhaber speichert');
    $late = $api('autosave', $a, $anna, $input('Später Autosave von Anna'));
    T::same([409, 'edit_conflict', 'changed'], [$late['status'], $late['data']['code'] ?? null, $late['data']['edit_conflict']['reason'] ?? null], 'Autosave gegen fremden Stand abgelehnt');
    T::check(!isset($late['data']['edit_conflict']['comparison']), 'Autosave-Antwort ohne Vergleich');
    T::check(str_contains($row('posts', $postId)['content'], 'Text von Bernd nach'), 'Text von Bernd steht');
    T::check(str_contains((string) json_encode($pdo->query("SELECT content FROM cms_post_revisions WHERE post_id = {$postId}")->fetchAll(\PDO::FETCH_COLUMN), JSON_UNESCAPED_UNICODE), 'Autosave von Anna'), 'abgelehnter Autosave liegt als Revision vor');
    $ping = $api('lock_ping', $a, $anna, ['content_type' => 'post'])['data'];
    T::same([true, 'Bernd <b>B</b>'], [$ping['changed'] ?? null, $ping['changed_by'] ?? null], 'Meldung nennt das Konto');
});

T::run('Deutsch und Englisch nebeneinander, Änderungen außerhalb des Editors', static function () use ($postId, $open, $save, $row, $anna, $pdo, $json): void {
    $pdo->exec('UPDATE cms_content_edit_locks SET user_id = 0');
    $de = $open('posts', $postId, $anna);
    $en = $open('posts', $postId, $anna, 'en');
    $base = ['slug' => 'x-posts', 'status' => 'draft'];
    T::check(in_array($save('posts', $de, $anna, $base + ['title' => 'Nur DE', 'content' => $json('Nur DE')])['status'], [302, 303], true), 'DE gespeichert');
    $response = $save('posts', $en, $anna, $base + ['title_en' => 'Only EN', 'content_en' => $json('Only EN')]);
    T::check(in_array($response['status'], [302, 303], true), 'EN mit älterem Stand gespeichert: kein Konflikt');
    $stored = $row('posts', $postId);
    T::check(str_contains($stored['content'], 'Nur DE') && str_contains($stored['content_en'], 'Only EN'), 'beide Sprachen erhalten');

    $de = $open('posts', $postId, $anna);
    $pdo->exec("UPDATE cms_posts SET views = views + 5, updated_at = NOW() WHERE id = {$postId}");
    T::check(in_array($save('posts', $de, $anna, $base + ['title' => 'Nur DE 2', 'content' => $json('Nur DE 2')])['status'], [302, 303], true), 'Aufrufzähler und Zeitstempel sind keine Änderung');
    $de = $open('posts', $postId, $anna);
    $pdo->exec("UPDATE cms_posts SET category_id = 1 WHERE id = {$postId}");
    $external = $save('posts', $de, $anna, $base + ['title' => 'Nur DE 3', 'content' => $json('Nur DE 3')]);
    T::check(str_contains($external['body'], 'Der gespeicherte Stand hat sich geändert'), 'Sammelaktion: Konflikt ohne Namen');
    unset($de['fields']['edit_base_version']);
    T::check(in_array($save('posts', $de, $anna, $base + ['title' => 'Alt', 'content' => $json('Alt')])['status'], [302, 303], true), 'Formular ohne Version speichert wie bisher');
});

T::run('Ohne Tabelle (Datenbank-Update steht aus)', static function () use ($postId, $open, $save, $anna, $pdo, $json): void {
    $pdo->exec('RENAME TABLE cms_content_edit_locks TO cms_weg');
    $a = $open('posts', $postId, $anna);
    T::check($a['status'] === 200 && str_contains($a['form'], 'data-lock-state="off"'), 'Editor lädt');
    T::check(in_array($save('posts', $a, $anna, ['title' => 'Ohne', 'slug' => 'x-posts', 'content' => $json('Ohne'), 'status' => 'draft'])['status'], [302, 303], true), 'Speichern geht');
    $stale = $save('posts', $a, $anna, ['title' => 'Veraltet', 'slug' => 'x-posts', 'content' => $json('Veraltet'), 'status' => 'draft']);
    T::check(str_contains($stale['body'], 'data-edit-conflict'), 'Versionsprüfung wirkt auch ohne Tabelle');
    $pdo->exec('RENAME TABLE cms_weg TO cms_content_edit_locks');
});

T::run('Listen', static function () use ($site, $postId, $pageId, $open, $anna, $bernd, $pdo): void {
    $pdo->exec('UPDATE cms_content_edit_locks SET user_id = 0');
    foreach (['posts' => $postId, 'pages' => $pageId] as $kind => $id) {
        $open($kind, $id, $bernd);
        T::check(str_contains($site->request("/admin/{$kind}", $anna)['body'], 'Bernd &lt;b&gt;B&lt;/b&gt; bearbeitet gerade'), "{$kind}: Liste zeigt, wer bearbeitet");
        T::check(!str_contains($site->request("/admin/{$kind}", $bernd)['body'], 'bearbeitet gerade'), "{$kind}: nicht beim eigenen Konto");
    }
});

$logs = implode("\n", array_filter(explode("\n", $site->logs()), static fn (string $line): bool => preg_match('/PHP (Warning|Fatal|Deprecated|Notice)|Uncaught/', $line) === 1));
T::same('', $logs, 'keine PHP-Meldungen');
$site->stop();
T::finish();
