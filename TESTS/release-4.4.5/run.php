<?php
/**
 * Funde der Audit-Läufe zu 4.4.5: große Datenmengen im Adminbereich, Statistik, Datenschutz, Barrierefreiheit.
 *
 * Teil 1 ohne Datenbank, Teil 2 mit `CMS_TEST_DB_*` gegen eine installierte Website.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
$repo = dirname(__DIR__, 2);

T::run('Barrierefreiheit: beschriftete Tabellenspalten, lesbare Schaltflächen', static function () use ($repo): void {
    $empty = $patterns = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/CMS/admin/views', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && preg_match('/<th[^>]*>\s*<\/th>/', (string) file_get_contents($file->getPathname())) === 1) {
            $empty[] = $file->getFilename();
        }
        if ($file->getExtension() === 'php' && preg_match('/pattern="[^"]*\[[^\]\\\\]*[^\]\\\\]-\]/', (string) file_get_contents($file->getPathname())) === 1) {
            $patterns[] = $file->getFilename();
        }
    }
    T::same([], $empty, 'keine Spaltenüberschrift ohne Text');
    T::same([], $patterns, 'Eingabemuster maskieren den Bindestrich, sonst ignoriert der Browser sie');
    $css = (string) file_get_contents($repo . '/CMS/themes/cms-default/style.css');
    T::check(preg_match('/color: #fff;[^}]*background: var\(--accent\);|background: var\(--accent\);[^}]*color: #fff;/', $css) === 0, 'Theme: weiße Schrift nie auf dem hellen Akzent');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('audit445');
$pdo = $site->pdo();
$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$value = static function (string $sql, array $params = []) use ($pdo): mixed {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
};
/** Formular einer Adminseite absenden; liefert [Antwort, Folgeseite]. */
$act = static function (string $path, array $post) use ($site, $jar): array {
    // Ohne die Leiste „Ansichten“ über einer Liste (4.5.4): Sie hat ein eigenes Token.
    $html = (string) preg_replace('~<form method="post" action="/admin/list-views".*?</form>~s', '', $site->request($path, $jar)['body']);
    preg_match_all('/<input[^>]*name="csrf_token"[^>]*value="([^"]+)"/', $html, $tokens);
    $answer = $site->request($path, $jar, $post + ['csrf_token' => (string) end($tokens[1])]);
    $next = $answer['location'] !== '' ? $site->request((string) preg_replace('~^https?://[^/]+~', '', $answer['location']), $jar) : $answer;

    return [$answer, html_entity_decode($next['body'])];
};
$many = static function (string $sql, int $count, Closure $row) use ($pdo): void {
    foreach (array_chunk(range(1, $count), 500) as $chunk) {
        $rows = array_map($row, $chunk);
        $pdo->prepare($sql . ' VALUES ' . implode(', ', array_fill(0, count($rows), '(' . implode(', ', array_fill(0, count($rows[0]), '?')) . ')')))->execute(array_merge(...$rows));
    }
};

T::run('Benutzergruppen: viele Mitglieder bleiben beim Speichern erhalten', static function () use ($site, $jar, $act, $value, $many, $pdo): void {
    $many('INSERT INTO cms_users (username, display_name, email, password, role, status)', 1500, static fn (int $i): array => [sprintf('mg%04d', $i), sprintf('mg%04d', $i), "mg{$i}@example.test", 'x', 'member', 'active']);
    [, $body] = $act('/admin/groups', ['action' => 'save', 'id' => 0, 'name' => 'Viele', 'is_active' => 1, 'member_add' => implode(',', $pdo->query("SELECT id FROM cms_users WHERE username LIKE 'mg%'")->fetchAll(PDO::FETCH_COLUMN))]);
    $group = (int) $value("SELECT id FROM cms_user_groups WHERE name = 'Viele'");
    $members = static fn (): int => (int) $value('SELECT COUNT(*) FROM cms_user_group_members WHERE group_id = ?', [$group]);
    T::same(1500, $members(), 'mehr Mitglieder als max_input_vars');
    T::check(str_contains($body, '1500 Mitglieder') && str_contains($body, '+1496 weitere'), 'Kachel nennt die Anzahl');
    T::check(strlen($body) < 300_000 && !str_contains($body, 'mg0900'), 'Seite ohne Benutzerliste');

    $id = static fn (string $name): int => (int) $value('SELECT id FROM cms_users WHERE username = ?', [$name]);
    $save = static fn (array $change): array => $act('/admin/groups', ['action' => 'save', 'id' => $group, 'name' => 'Viele', 'is_active' => 1] + $change);
    $save([]);
    T::same(1500, $members(), 'Speichern ohne Änderung');
    $save(['member_add' => (string) $id(LiveSite::ADMIN_USER), 'member_remove' => $id('mg0001') . ',' . $id('mg0002')]);
    T::same(1499, $members(), 'einer dazu, zwei weg');
    $save(['member_add' => $id('mg0003') . ',999999,abc']);
    T::same(1499, $members(), 'doppelt, unbekannt und Text ändern nichts');

    $list = static fn (string $query, ?string $as = null): array => (array) json_decode($site->request('/admin/groups?members=' . $group . $query, $as ?? $jar)['body'], true);
    $first = $list('');
    T::same([true, 50, 1499, 30], [$first['success'], count($first['items']), $first['total'], $first['pages']], 'Dialog: erste Seite der Mitglieder');
    T::same([['mg0001', false]], array_map(static fn (array $item): array => [$item['label'], $item['member']], $list('&q=mg0001')['items']), 'Suche findet auch andere Benutzer');
    T::same(0, $list('&q=%25')['total'], 'Platzhalter der Suche sind Text');
    T::check(!isset($list('', $site->newJar())['items']), 'ohne Anmeldung keine Liste');
});

T::run('Tags und SEO-Audit seitenweise, mit Suche', static function () use ($site, $jar, $act, $value, $many): void {
    $many('INSERT INTO cms_post_tags (name, slug)', 130, static fn (int $i): array => [sprintf('Schlagwort %03d', $i), sprintf('schlagwort-%03d', $i)]);
    $body = $site->request('/admin/post-tags', $jar)['body'];
    T::same(50, substr_count($body, 'class="js-delete-tag-form"'), '50 Tags je Seite');
    T::same(1, preg_match_all('/<option value="\d+">\s*Schlagwort 077/', $body), 'Ersatztags stehen einmal in der Seite');
    $body = $site->request('/admin/post-tags?q=wort-07', $jar)['body'];
    T::same(10, substr_count($body, 'class="js-delete-tag-form"'), 'Suche nach dem Slug');
    [$answer] = $act('/admin/post-tags?q=wort-07&page=1', ['action' => 'delete_tag', 'tag_id' => (int) $value("SELECT id FROM cms_post_tags WHERE slug = 'schlagwort-077'")]);
    T::check(str_ends_with($answer['location'], '/admin/post-tags?q=wort-07'), 'Suche bleibt nach dem Löschen', $answer['location']);
    $edit = (int) $value("SELECT id FROM cms_post_tags WHERE slug = 'schlagwort-130'");
    T::check(str_contains($site->request('/admin/post-tags?edit=' . $edit, $jar)['body'], 'value="Schlagwort 130"'), 'Bearbeiten eines Tags von einer anderen Seite');

    $many('INSERT INTO cms_pages (title, slug, content, status, author_id)', 120, static fn (int $i): array => ["Auditseite {$i}", "auditseite-{$i}", '', 'published', 1]);
    $body = $site->request('/admin/seo-audit', $jar)['body'];
    T::same(50, substr_count($body, 'value="save_audit_item"'), 'SEO-Audit: 50 Inhalte je Seite');
    $body = $site->request('/admin/seo-audit?q=auditseite-11&rating=bad', $jar)['body'];
    T::same(11, substr_count($body, 'value="save_audit_item"'), 'Suche und Bewertung');
    T::same(0, substr_count($site->request('/admin/seo-audit?q=auditseite-11&rating=good', $jar)['body'], 'value="save_audit_item"'), 'keine gut bewerteten');
    [$answer] = $act('/admin/seo-audit?rating=bad&page=2', ['action' => 'save_audit_item', 'content_type' => 'page', 'content_id' => (int) $value("SELECT id FROM cms_pages WHERE slug = 'auditseite-5'"), 'meta_title' => 'Neu 445', 'robots_index' => 1, 'robots_follow' => 1]);
    T::check(str_ends_with($answer['location'], '/admin/seo-audit?rating=bad&page=2'), 'Filter und Seite bleiben nach dem Speichern', $answer['location']);
    T::same('Neu 445', $value("SELECT meta_title FROM cms_pages WHERE slug = 'auditseite-5'"), 'gespeichert');
});

T::run('Statistik: Absprungrate', static function () use ($site, $pdo): void {
    $pdo->exec('DELETE FROM cms_page_views');
    $pdo->exec("INSERT INTO cms_page_views (page_slug, session_id) VALUES ('a', 's1'), ('a', 's2'), ('a', 's3'), ('a', 's4'), ('b', 's4')");
    $stats = json_decode($site->runPhp('echo json_encode(CMS\Services\AnalyticsService::getInstance()->getVisitorStats(30));'), true);
    T::same([5, 4, 75.0], [$stats['total'] ?? null, $stats['unique'] ?? null, (float) ($stats['bounce_rate'] ?? -1)], 'drei von vier Besuchen mit nur einem Aufruf');
});

T::run('Datenschutz: Fehlerberichte laufen ab, Selbstauskunft nennt eigene Dateien', static function () use ($site, $pdo, $value): void {
    $site->runPhp('CMS\Services\ErrorReportService::getInstance()->getRecentReports(1);');
    $pdo->exec("INSERT INTO cms_error_reports (title, message, created_at) VALUES ('alt', 'x', NOW() - INTERVAL 91 DAY), ('neu', 'x', NOW() - INTERVAL 89 DAY)");
    $site->runPhp('CMS\Services\FeatureHooks\SystemFeatureHooks::registerRetentionRules(); CMS\Services\DataRetentionService::getInstance()->runRule("error_reports");');
    T::same('neu', $value('SELECT GROUP_CONCAT(title) FROM cms_error_reports'), 'nach 90 Tagen gelöscht');

    $user = $site->createUser('datei445', 'Konto-2026!xyz');
    mkdir($site->dir . '/uploads/member/user-' . $user . '/bilder', 0775, true);
    file_put_contents($site->dir . '/uploads/member/user-' . $user . '/bilder/foto.jpg', '12345');
    file_put_contents($site->dir . '/uploads/member/user-' . $user . '/.htaccess', 'x');
    $uploads = json_decode($site->runPhp("echo json_encode(CMS\\Services\\MemberService::getInstance()->exportCoreUserData({$user})['uploads']);"), true);
    T::same([["member/user-{$user}/bilder/foto.jpg", 5]], array_map(static fn (array $file): array => [$file['path'], $file['size']], (array) $uploads), 'eigene Datei mit Größe');
});

T::run('HTTP: keine PHP-Version in den Antworten', static function () use ($site): void {
    T::check(!isset($site->request('/')['headers']['x-powered-by']) && !str_contains(json_encode($site->request('/cms-login')['headers'] ?? []) ?: '', 'PHP/'), 'X-Powered-By fehlt');
});

T::same('', trim((string) preg_replace('/^\[[^\]]+\] \[\d+\].*$/m', '', implode("\n", preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|\[ERROR\]/', explode("\n", $site->logs())) ?: []))), 'Protokolle ohne Fehler');
T::finish();
