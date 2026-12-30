<?php
/**
 * Befehlspalette der Verwaltung (4.5.0, V50-11): T450-70 Rechte, T450-71 Suche, T450-72 Vorrang des Linkfelds, T450-73 Bedienung.
 *
 * Läuft gegen eine Wegwerf-Installation (`CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`). T450-72 und -73 brauchen node und Playwright mit Chromium;
 * liegt axe-core in `node_modules` oder nennt `CMS_TEST_AXE` die Datei `axe.min.js`, prüft der Browserteil auch damit.
 *
 *   php TESTS/command-palette/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('palette');
$pdo = $site->pdo();
$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare('INSERT INTO cms_' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$get = static fn (string $action, ?string $jar, array $query = [], array $headers = []): array => $site->request('/admin/admin-ui?' . http_build_query(['action' => $action] + $query), $jar, null, $headers);
$json = static fn (array $response): array => (array) json_decode($response['body'], true);
$search = static fn (?string $jar, string $query): array => $json($get('command_search', $jar, ['q' => $query]))['results'] ?? ['keine Antwort'];
$ids = static fn (array $entries): array => array_column($entries, 'id');
$php = static fn (string $code): string => trim($site->runPhp('require_once ABSPATH . "assets/autoload.php"; require_once ABSPATH . "includes/functions.php"; ' . $code));
/** Dasselbe als angemeldetes Konto (der Dienst liest das Konto aus Auth). */
$as = static fn (int $userId, string $code): string => $php('$auth = \CMS\Auth::instance(); (new ReflectionProperty($auth, "currentUser"))->setValue($auth, (object) ["id" => ' . $userId
    . ', "role" => \CMS\Database::instance()->get_var("SELECT role FROM cms_users WHERE id = ' . $userId . '")]); ' . $code);

$type = $insert('content_types', ['slug' => 'referenz', 'label' => 'Referenzen', 'route_prefix' => 'referenzen', 'is_active' => 1,
    'settings_json' => '{"singular":"Referenz","label_en":"References","singular_en":"Reference","icon":"star"}']);
$users = [];
foreach (['pw-lesen' => 'member', 'pw-kasse' => 'kasse', 'pw-redaktion' => 'editor', 'pw-autorin' => 'autorin'] as $name => $role) {
    $users[$name] = $site->createUser($name, 'Palette-Test-2026!', $role);
}
$site->grant('kasse', 'invoices.view');
$site->grant('autorin', 'edit_content_referenz');
$site->grant('autorin', 'edit_own_posts');
$posts = ['alpha' => $insert('posts', ['title' => 'Palettenprobe Alpha', 'slug' => 'palettenprobe-alpha', 'status' => 'published', 'author_id' => 1])];
$posts['autorin'] = $insert('posts', ['title' => 'Palettenprobe der Autorin', 'slug' => 'eigener-beitrag', 'status' => 'draft', 'author_id' => $users['pw-autorin']]);
$posts['trash'] = $insert('posts', ['title' => 'Palettenprobe Papierkorb', 'slug' => 'weg', 'status' => 'trash', 'author_id' => 1, 'trashed_at' => '2026-01-01 00:00:00']);
$posts['prozent'] = $insert('posts', ['title' => 'Rabatt 50% auf_alles <b>fett</b>', 'slug' => 'rabatt', 'status' => 'published', 'author_id' => 1]);
$page = $insert('pages', ['title' => 'Palettenprobe Seite', 'slug' => 'palettenprobe-seite', 'status' => 'private', 'author_id' => 1]);
$kb = $insert('kb_entries', ['title' => 'Palettenprobe Glossar', 'keyword' => 'Glossar', 'slug' => 'palettenprobe-glossar']);
$entries = [
    'admin' => $insert('content_entries', ['content_type_id' => $type, 'title' => 'Palettenprobe Kunde', 'slug' => 'kunde', 'status' => 'published', 'author_id' => 1]),
    'autorin' => $insert('content_entries', ['content_type_id' => $type, 'title' => 'Palettenprobe eigener Kunde', 'slug' => 'eigener-kunde', 'status' => 'draft', 'author_id' => $users['pw-autorin']]),
];
$insert('content_translations', ['entity_type' => 'page', 'entity_id' => $page, 'locale' => 'en', 'slug' => 'swatch-sample', 'title' => 'Swatch sample', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);

$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$jars = array_map(static fn (string $name): string => (string) $site->login($name, 'Palette-Test-2026!'), array_combine(array_keys($users), array_keys($users)));

T::run('T450-70: Seiten und Aktionen je Rolle', static function () use ($site, $get, $json, $ids, $admin, $jars): void {
    $response = $get('commands', $admin);
    $all = $json($response);
    T::same([200, true], [$response['status'], $all['success'] ?? null], 'Admin: Antwort', substr($response['body'], 0, 300));
    T::check(str_contains(implode(' ', $response['headers']['cache-control'] ?? []), 'private') || str_contains(implode(' ', $response['headers']['cache-control'] ?? []), 'no-store'), 'Antwort ist privat', json_encode($response['headers']['cache-control'] ?? null));
    T::check(str_starts_with($response['headers']['content-type'][0] ?? '', 'application/json') && ($response['headers']['x-content-type-options'][0] ?? '') === 'nosniff', 'JSON, nicht als Skript nutzbar');
    foreach (['page:content.posts', 'page:content.pages', 'page:content.knowledgebase', 'page:content.type-referenz', 'page:people.users'] as $id) {
        T::check(in_array($id, $ids($all['pages']), true), 'Admin sieht ' . $id);
    }
    T::same([], array_diff(['action:new_post', 'action:new_page', 'action:new_kb', 'action:upload', 'action:new_user', 'action:new_entry.referenz', 'action:view_site'], $ids($all['actions'])), 'Admin: Aktionen');
    T::same(count($all['pages']), count(array_unique($ids($all['pages']))), 'keine doppelten Einträge');
    T::same([], array_values(array_filter(array_column([...$all['pages'], ...$all['actions']], 'url'), static fn (string $url): bool => !str_starts_with($url, $site->base . '/'))), 'alle Adressen auf der eigenen Website');

    $cashier = $json($get('commands', $jars['pw-kasse']));
    T::same(['page:subscriptions.invoices', 'page:people.profile'], array_values(array_intersect(['page:subscriptions.invoices', 'page:people.profile'], $ids($cashier['pages'] ?? []))), 'delegierte Rolle: Rechnungen und Profil', json_encode($cashier));
    T::same(['action:view_site'], $ids($cashier['actions'] ?? []), 'delegierte Rolle: keine Aktion außer der Website');
    $author = $json($get('commands', $jars['pw-autorin']));
    T::same(['action:new_entry.referenz', 'action:view_site'], $ids($author['actions'] ?? []), 'Rolle mit eigenem Inhaltstyp: neuer Eintrag');
    // Die Rolle „editor“ hat Rechte an Beiträgen und Seiten, der Router lässt sie aber nur an die delegierten Seiten.
    $editor = $json($get('commands', $jars['pw-redaktion']));
    T::check(in_array('page:content.reusable-blocks', $ids($editor['pages'] ?? []), true) && !in_array('page:content.posts', $ids($editor['pages'] ?? []), true), 'Redaktion: nur, was der Router öffnet', json_encode($ids($editor['pages'] ?? [])));
    foreach (['pw-kasse' => $cashier, 'pw-autorin' => $author, 'pw-redaktion' => $editor] as $name => $data) {
        foreach ([...($data['pages'] ?? []), ...($data['actions'] ?? [])] as $entry) {
            $status = $site->request(substr($entry['url'], strlen($site->base)) ?: '/', $jars[$name])['status'];
            T::same(200, $status, $name . ' darf öffnen: ' . $entry['url']);
        }
    }

    foreach (['commands', 'command_search'] as $action) {
        T::same([302, '/cms-login'], [($guest = $get($action, null, ['q' => 'Palettenprobe']))['status'], (string) parse_url($guest['location'], PHP_URL_PATH)], 'abgemeldet: Anmeldung (' . $action . ')');
        $denied = $get($action, $jars['pw-lesen'], ['q' => 'Palettenprobe']);
        T::check(in_array($denied['status'], [302, 403], true) && !str_contains($denied['body'], 'Palettenprobe'), 'Mitglied ohne Seite der Verwaltung: nichts (' . $action . ')', $denied['status'] . ' ' . substr($denied['body'], 0, 200));
        T::same(403, $get($action, $admin, ['q' => 'Palettenprobe'], ['Sec-Fetch-Site: cross-site'])['status'], 'fremde Website abgewiesen (' . $action . ')');
        T::same(403, $get($action, $admin, ['q' => 'Palettenprobe'], ['Sec-Fetch-Site: same-site'])['status'], 'Nachbardomain abgewiesen (' . $action . ')');
        T::same(200, $get($action, $admin, ['q' => 'Palettenprobe'], ['Sec-Fetch-Site: same-origin'])['status'], 'eigene Website erlaubt (' . $action . ')');
        T::same(405, $site->request('/admin/admin-ui', $admin, ['action' => $action])['status'], 'nur GET (' . $action . ')');
    }
    T::check(in_array($get('notices', $jars['pw-kasse'])['status'], [302, 403], true), 'übrige Aktionen bleiben Admins vorbehalten');
});

T::run('T450-70: Inhalte nur, wo das Konto sie bearbeiten darf', static function () use ($search, $ids, $admin, $jars, $as, $users, $posts, $page, $kb, $entries, $get, $json): void {
    $expected = ['post:' . $posts['alpha'], 'post:' . $posts['autorin'], 'page:' . $page, 'entry.referenz:' . $entries['admin'], 'entry.referenz:' . $entries['autorin'], 'kb:' . $kb];
    $found = $ids($search($admin, 'Palettenprobe'));
    T::same([], [...array_diff($expected, $found), ...array_diff($found, $expected)], 'Admin: alle vier Arten, ohne Papierkorb', json_encode($found));
    T::same(['entry.referenz:' . $entries['autorin']], $ids($search($jars['pw-autorin'], 'Palettenprobe')), 'Autorin: nur der eigene Eintrag, keine Beiträge ohne Zugang zur Seite');
    T::same([[], []], [$search($jars['pw-kasse'], 'Palettenprobe'), $search($jars['pw-redaktion'], 'Palettenprobe')], 'Kasse und Redaktion: keine Inhalte, deren Editor sie nicht öffnen dürfen');
    // Heute öffnet nur die Rolle admin die Beiträge; die Regel für eigene Beiträge gilt, sobald andere Rollen sie öffnen dürfen.
    $own = $as($users['pw-autorin'], '$s = new \CMS\Services\AdminMenu\CommandSearchService(static fn (string $c): bool => $c === "edit_own_posts", static fn (string $r): bool => true); echo json_encode([$s->search("Palettenprobe"), $s->search("#' . $posts['alpha'] . '"), $s->recent("post:' . $posts['alpha'] . ',post:' . $posts['autorin'] . '")]);');
    $lists = (array) json_decode($own, true);
    T::same([['post:' . $posts['autorin']], [], ['post:' . $posts['autorin']]], array_map($ids, $lists), 'ohne edit_all_posts nur eigene Beiträge, auch über Nummer und „Zuletzt genutzt“', $own);

    $recent = static fn (?string $jar) => $json($get('commands', $jar, ['recent' => 'post:' . $posts['alpha'] . ',entry.referenz:' . $entries['admin'] . ',entry.referenz:' . $entries['autorin'] . ',post:' . $posts['trash'] . ',quatsch:1,post:x']))['recent'] ?? null;
    T::same(['post:' . $posts['alpha'], 'entry.referenz:' . $entries['admin'], 'entry.referenz:' . $entries['autorin']], $ids((array) $recent($admin)), 'Zuletzt genutzt: aktuelle Titel aus Kennungen');
    T::same(['entry.referenz:' . $entries['autorin']], $ids((array) $recent($jars['pw-autorin'])), 'Zuletzt genutzt: fremde Titel nicht einmal mit bekannter Kennung');
});

T::run('T450-70: Einträge aus Plugins', static function () use ($as, $users, $site): void {
    $filter = '\CMS\Hooks::addFilter("cms_admin_commands", static function (array $commands, array $context): array {
        foreach (["/admin/invoices", SITE_URL . "/admin/plugins/shop?x=1", "https://evil.example/", "//evil.example/", "/\\\\evil.example", "javascript:alert(1)", SITE_URL . ".evil.example/", "/x/../admin/users", "/x/%2e%2E/admin/users", "", ["/a"], "/shop"] as $i => $url) {
            $commands[] = ["id" => "shop." . $i, "label" => " <b>Shop</b>  " . $i, "url" => $url, "icon" => "x\" onload=", "group" => $i === 1 ? "pages" : "sonstwas"];
        }
        $commands[] = "kaputt"; $commands[] = ["id" => "shop.0", "label" => "doppelt", "url" => "/"]; $commands[] = ["label" => "ohne id", "url" => "/"];
        return $commands;
    }); $c = (new \CMS\Services\AdminMenu\CommandCatalog())->commands(); $own = static fn (array $l): array => array_values(array_filter($l, static fn (array $e): bool => str_starts_with($e["id"], "plugin:")));
    echo json_encode([$own($c["actions"]), $own($c["pages"]), count($c["pages"])]);';
    $list = (array) json_decode($raw = $as(1, $filter), true);
    T::same(['plugin:shop.0', 'plugin:shop.11'], array_column($list[0] ?? [], 'id'), 'nur Adressen der eigenen Website, je Kennung einmal', $raw);
    T::same([['plugin:shop.1'], $site->base . '/admin/plugins/shop?x=1'], [array_column($list[1] ?? [], 'id'), $list[1][0]['url'] ?? ''], 'Gruppe „Seiten“ wählbar');
    T::same(['Shop 0', 'puzzle'], [$list[0][0]['label'] ?? '', $list[0][0]['icon'] ?? ''], 'Beschriftung als Text, unbekanntes Symbol ersetzt');
    $cashier = (array) json_decode($raw = $as($users['pw-kasse'], $filter), true);
    T::same([['plugin:shop.0', 'plugin:shop.11'], []], [array_column($cashier[0] ?? [], 'id'), $cashier[1] ?? null], 'delegierte Rolle: Plugin-Eintrag nur, wenn sie die Seite öffnen darf', $raw);
    $broken = (array) json_decode($raw = $as(1, '\CMS\Hooks::addFilter("cms_admin_commands", static function (): array { throw new RuntimeException("defekt"); }); echo json_encode(count((new \CMS\Services\AdminMenu\CommandCatalog())->commands()["pages"]));'), true);
    T::check(($broken[0] ?? 0) > 20, 'Fehler im Plugin lässt die Seiten stehen', $raw);
});

T::run('T450-71: Suche mit Sonderzeichen, Nummer, Grenzen', static function () use ($search, $ids, $admin, $posts, $page, $get, $json, $insert, $pdo, $site): void {
    T::same([['post:' . $posts['prozent']], ['post:' . $posts['prozent']]], [$ids($search($admin, '0%')), $ids($search($admin, 'f_a'))], '% und _ sind normale Zeichen');
    T::same('Rabatt 50% auf_alles <b>fett</b>', $search($admin, 'rabatt')[0]['label'] ?? '', 'Titel unverändert als Text');
    foreach (['%%', '__', '\\\\', "' OR 1=1 --", '"><script>', '# 1x', "\u{202E}\u{202E}"] as $query) {
        $response = $get('command_search', $admin, ['q' => $query]);
        T::same([200, []], [$response['status'], $json($response)['results'] ?? null], 'ohne Fehler und ohne Treffer: ' . $query);
    }
    T::same(['post:' . $posts['alpha']], array_values(array_filter($ids($search($admin, '#' . $posts['alpha'])), static fn (string $id): bool => str_starts_with($id, 'post:'))), '#Nummer findet genau diesen Beitrag');
    T::same([], array_filter($ids($search($admin, '#' . $posts['trash'])), static fn (string $id): bool => str_starts_with($id, 'post:')), '#Nummer: nichts aus dem Papierkorb');
    T::same([[], []], [$search($admin, 'P'), $search($admin, ' ')], 'ein Zeichen: leer, kein Fehler');
    T::same(200, $get('command_search', $admin, ['q' => ['a', 'b']])['status'], 'Liste statt Text: kein Fehler');
    T::same(200, $site->request('/admin/admin-ui?action=command_search&q=%ff%fe%c0', $admin)['status'], 'kaputtes UTF-8: kein Fehler');
    T::same(['page:' . $page], $ids($search($admin, 'swatch')), 'übersetzter Titel findet den Inhalt');
    T::same(['page:' . $page], $ids($search($admin, 'palettenprobe-seite')), 'Adresse findet den Inhalt');
    $long = str_repeat('ä', 80);
    $longId = $insert('posts', ['title' => $long, 'slug' => 'lang', 'status' => 'published', 'author_id' => 1]);
    T::same(['post:' . $longId], $ids($search($admin, $long . str_repeat('x', 500))), 'höchstens 80 Zeichen zählen');
    for ($i = 1; $i <= 7; $i++) {
        $insert('posts', ['title' => ($i === 1 ? '' : 'Der ') . 'Reihentitel ' . $i, 'slug' => 'reihe-' . $i, 'status' => 'published', 'author_id' => 1, 'updated_at' => '2026-01-0' . $i . ' 00:00:00']);
    }
    $series = array_column($search($admin, 'reihentitel'), 'label');
    T::same(['Reihentitel 1', 'Der Reihentitel 7', 'Der Reihentitel 6', 'Der Reihentitel 5', 'Der Reihentitel 4'], $series, 'fünf Treffer je Typ, Titelanfang zuerst, dann zuletzt geändert');

    $pdo->exec("DELETE FROM cms_login_attempts WHERE action = 'command_search'");
    $get('command_search', $admin, ['q' => 'x']);
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE action = 'command_search'")->fetchColumn(), 'zu kurze Eingaben zählen nicht');
    $statement = $pdo->prepare("INSERT INTO cms_login_attempts (ip_address, username, action, attempted_at) VALUES ('127.0.0.1', 'user:1', 'command_search', ?)");
    for ($i = 0; $i < 59; $i++) {
        $statement->execute([date('Y-m-d H:i:s')]);
    }
    T::same(200, $get('command_search', $admin, ['q' => 'reihe'])['status'], '60. Anfrage in einer Minute: erlaubt');
    $limited = $get('command_search', $admin, ['q' => 'reihe']);
    T::same([429, '60', false], [$limited['status'], $limited['headers']['retry-after'][0] ?? '', $json($limited)['success'] ?? null], '61. Anfrage: 429 mit Wartezeit');
    T::same(200, $get('commands', $admin)['status'], 'Seiten bleiben erreichbar');
    $pdo->exec("DELETE FROM cms_login_attempts WHERE action = 'command_search'");

    $pdo->exec('RENAME TABLE cms_content_translations TO cms_content_translations_weg');
    T::same(['page:' . $page], $ids($search($admin, 'palettenprobe seite')), 'ohne Tabelle der Sprachfassungen sucht die Palette in den Ausgangstexten');
    $pdo->exec('RENAME TABLE cms_content_translations_weg TO cms_content_translations');
    $pdo->exec('RENAME TABLE cms_kb_entries TO cms_kb_entries_weg');
    T::same(['post:' . $posts['alpha']], $ids($search($admin, 'Palettenprobe Alpha')), 'fehlt die Tabelle einer Art, bleiben die übrigen Treffer');
    $catalog = $json($get('commands', $admin, ['recent' => 'kb:1,post:' . $posts['alpha']]));
    T::same([true, ['post:' . $posts['alpha']]], [count($catalog['pages'] ?? []) > 20, $ids($catalog['recent'] ?? [])], 'und die Seiten samt „Zuletzt genutzt“');
    $pdo->exec('RENAME TABLE cms_kb_entries_weg TO cms_kb_entries');
});

T::run('Texte auf Englisch', static function () use ($pdo, $get, $json, $admin, $site, $search): void {
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('language', 'en', 1) ON DUPLICATE KEY UPDATE option_value = 'en'");
    foreach (glob($site->dir . '/cache/*.cache') ?: [] as $file) {
        unlink($file);
    }
    T::check(in_array('New post', array_column($json($get('commands', $admin))['actions'], 'label'), true), 'Aktionen');
    T::check(str_contains($search($admin, 'Palettenprobe Seite')[0]['hint'] ?? '', 'Page · #'), 'Art des Inhalts');
    T::check(str_contains($site->request('/admin/posts', $admin)['body'], 'placeholder="Search for a page, content or action"'), 'Suchfeld');
    T::check(str_contains($site->request('/admin/media', $admin)['body'], '>Ctrl+K</kbd>'), 'Taste am Knopf');
    $pdo->exec("UPDATE cms_settings SET option_value = 'de' WHERE option_name = 'language'");
    foreach (glob($site->dir . '/cache/*.cache') ?: [] as $file) {
        unlink($file);
    }
});

T::run('T450-72 und T450-73: Tastatur, Linkfeld, Ausfall des Servers, Darstellung (Browser)', static function () use ($site, $posts, $page, $insert, $pdo): void {
    $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
    $probe = $node !== '' ? trim((string) @shell_exec(escapeshellarg($node) . ' -e "try{require(\'playwright\');console.log(\'ok\')}catch(e){console.log(\'no\')}" 2>/dev/null')) : '';
    if ($probe !== 'ok') {
        T::info('Browserteil übersprungen: node mit playwright nicht verfügbar');

        return;
    }
    $content = json_encode(['time' => 1, 'version' => '2.31.0', 'blocks' => [['id' => 'absatz0001', 'type' => 'paragraph', 'data' => ['text' => 'Ein Absatz mit <a href="/ziel">Verweis</a> und Wörtern']]]], JSON_UNESCAPED_UNICODE);
    $editor = $insert('posts', ['title' => 'Editorprobe', 'slug' => 'editorprobe', 'status' => 'draft', 'author_id' => 1, 'content' => $content]);
    $pdo->exec("DELETE FROM cms_login_attempts WHERE action = 'command_search'");
    exec(implode(' ', array_map('escapeshellarg', [$node, __DIR__ . '/browser.cjs', $site->base, LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD, (string) $editor, (string) $posts['alpha'], (string) $page, (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $lines, $code);
    $done = false;
    foreach ($lines as $line) {
        $result = json_decode($line, true);
        if (is_array($result) && isset($result['label'])) {
            T::check($result['ok'] === true, $result['label'], (string) ($result['detail'] ?? ''));
        } elseif (is_array($result) && isset($result['info'])) {
            T::info($result['info']);
        } else {
            $done = $done || $line === 'fertig';
        }
    }
    T::check($code === 0 && $done, 'Ablauf vollständig', implode("\n", array_slice($lines, -8)));
});

T::run('Protokolle', static function () use ($site): void {
    $errors = preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|\[ERROR\]/', explode("\n", $site->logs())) ?: [];
    T::same('', trim(implode("\n", $errors)), 'ohne Fehler');
});

T::finish();
