<?php
/**
 * Öffentliche Download-Seite schaltbar (4.5.2, V45-DL; T452-10 bis T452-12, S453-15): Vorgabe wie bisher, ausgeschaltet ohne jede Adresse
 * unter `/downloads`, „Nur Angemeldete“ mit Anmeldung und Rückkehr. Braucht MySQL (siehe LiveSite).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/download-page/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    echo LiveSite::skipNotice() . PHP_EOL;
    exit(0);
}

$site = LiveSite::start('download-page');
$pdo = $site->pdo();
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$site->createUser('mia', 'Mitglied-Passwort-123!');
$member = (string) $site->login('mia', 'Mitglied-Passwort-123!');

$insert = static function (string $table, array $values) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));

    return (int) $pdo->lastInsertId();
};
$php = static function (string $code) use ($site): array {
    $parts = explode('#JSON#', $site->runPhp("require_once ABSPATH . 'includes/functions.php';\nuse CMS\\Services\\Downloads\\{DownloadPage, DownloadRenderer, DownloadSettings};\n\$out = [];\n" . $code . "\necho '#JSON#', json_encode(\$out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);"));
    T::same('', trim($parts[0]), 'keine Ausgaben oder Warnungen');

    return (array) json_decode($parts[1] ?? '[]', true);
};
/** Einstellungen über die Verwaltung speichern, wie es der Betreiber tut. */
$save = static function (array $settings) use ($site, $admin): array {
    $form = $site->request('/admin/downloads?tab=settings', $admin)['body'];

    return $site->request('/admin/downloads?tab=settings', $admin, http_build_query_flat([
        'csrf_token' => LiveSite::csrfToken($form, 'action="/admin/downloads?tab=settings"'), 'action' => 'save_settings',
        'settings' => $settings + ['page_visibility' => 'public', 'show_external_notice' => '1', 'show_nav_link' => '1', 'show_search' => '1', 'show_category_overview' => '1', 'nav_label' => 'Downloads', 'allowed_types' => ['zip', 'pdf']],
    ]));
};
/** @return array<string, string> cURL nimmt nur flache Felder */
function http_build_query_flat(array $post): array
{
    $flat = [];
    foreach (explode('&', http_build_query($post)) as $pair) {
        [$name, $value] = explode('=', $pair, 2);
        $flat[urldecode($name)] = urldecode($value);
    }

    return $flat;
}
/** @return list<string> Adressen unter /downloads im Text (Dateiadressen `/download/…` zählen nicht) */
$named = static function (string $body): array {
    preg_match_all('~(?:/|%2F|\\\\/)downloads(?=["\'/?#\\\\<&\s%]|$)[^"\'<>\s]*~i', $body, $found);

    // Stylesheet und Symbole heißen ebenfalls so.
    return array_values(array_unique($found[0]));
};
$cookie = static fn (array $response): string => strtolower(implode(', ', $response['headers']['cache-control'] ?? []));

$term = $insert('downloads_terms', ['term_type' => 'category', 'name' => 'Werkzeuge', 'slug' => 'werkzeuge']);
$download = static function (string $title, string $slug, string $access, array $more = []) use ($insert, $term): int {
    $id = $insert('downloads_items', $more + ['title' => $title, 'slug' => $slug, 'summary' => 'Kurztext ' . $title, 'description' => '<p>Text</p>', 'category_id' => $term, 'status' => 'published', 'access_level' => $access, 'published_at' => '2026-03-01 08:00:00']);
    $insert('downloads_versions', ['download_id' => $id, 'version' => '1.0', 'status' => 'current', 'current_flag' => 1, 'external_url' => 'https://example.com/' . $slug . '.zip', 'file_name' => $slug . '.zip']);

    return $id;
};
$open = $download('Prüfskript', 'pruefskript', 'public');
$strict = $download('Interna', 'interna', 'roles', ['access_roles' => '["redaktion"]']);
$login = $download('Handbuch', 'handbuch', 'logged_in');
$insert('content_translations', ['entity_type' => 'download', 'entity_id' => $open, 'locale' => 'en', 'title' => 'Check script', 'slug' => 'check-script', 'status' => 'published', 'created_at' => '2026-03-01 08:00:00', 'updated_at' => '2026-03-01 08:00:00']);
$blocks = [];
foreach ([['card', $open], ['featured', $open], ['button', $open], ['compact', $open], ['card', $login], ['featured', $strict]] as $i => [$template, $id]) {
    $blocks[] = ['id' => 'dl' . $i, 'type' => 'download', 'data' => ['downloadIds' => [$id], 'template' => $template, 'version' => 'latest']];
}
$content = json_encode(['time' => 1, 'version' => '2.0', 'blocks' => $blocks], JSON_THROW_ON_ERROR);
$insert('posts', ['title' => 'Bericht', 'slug' => 'bericht', 'content' => $content, 'title_en' => 'Report', 'slug_en' => 'report', 'content_en' => $content, 'status' => 'published', 'author_id' => 1, 'published_at' => '2026-03-01 08:00:00']);
$insert('pages', ['title' => 'Material', 'slug' => 'material', 'content' => $content, 'status' => 'published', 'author_id' => 1]);
$path = (string) (preg_match('~href="(?:https?://[^/"]+)?(/[^"/][^"]*bericht)"~', $site->request('/blog')['body'], $match) === 1 ? $match[1] : '');
T::check($path !== '', 'Beitrag steht im Blog');
$base = $site->base;
$menu = [
    ['label' => 'Downloads', 'url' => '/downloads', 'i18n' => ['en' => ['label' => 'Files', 'url' => '/en/downloads']]],
    ['label' => 'Material', 'url' => '/material'],
    ['label' => 'Absolut', 'url' => $base . '/downloads/pruefskript?x=1'],
    ['label' => 'Hilfe', 'url' => '#', 'children' => [['label' => 'Werkzeugliste', 'url' => '/downloads/category/werkzeuge'], ['label' => 'Blog', 'url' => '/blog']]],
    ['label' => 'Direkt', 'url' => '/download/pruefskript'],
    ['label' => 'Alte Datei', 'url' => '/downloads/file/pruefskript'],
    ['label' => 'Fremd', 'url' => 'https://example.com/downloads'],
];
$stored = json_encode($menu, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$pdo->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute(['menu_primary', $stored]);
$insert('redirect_rules', ['source_path' => '/en/downloads/old-script', 'target_url' => '/en/downloads/check-script', 'redirect_type' => 301, 'is_active' => 1]);
$insert('redirect_rules', ['source_path' => '/dateien', 'target_url' => '/downloads', 'redirect_type' => 301, 'is_active' => 1]);

$public = ['/', '/blog', $path, '/material', '/en', '/en/blog', '/search?q=Pr%C3%BCfskript', '/sitemap', '/feed', '/rss', '/robots.txt', '/llms.txt'];
$sitemap = static function () use ($site): string {
    $index = $site->request('/sitemap.xml')['body'];
    preg_match_all('~<loc>[^<]*(/[^/<]+\.xml)</loc>~', $index, $files);

    return implode('', array_map(static fn (string $file): string => $site->request($file)['body'], $files[1]));
};
$pages = ['/downloads', '/downloads?q=skript', '/en/downloads', '/downloads/category/werkzeuge', '/downloads/pruefskript', '/en/downloads/check-script', '/downloads/handbuch'];

T::run('T452-10 Vorgabe: wie bisher', static function () use ($site, $php, $pages, $path, $named, $sitemap, $admin): void {
    $out = $php('$s = DownloadSettings::getInstance(); $out = [$s->bool("page_enabled"), $s->string("page_visibility"), DownloadPage::isPublic(),
        DownloadSettings::normalize(["page_visibility" => "x"])["page_visibility"], DownloadSettings::normalize([])["page_enabled"], DownloadSettings::normalize(["page_enabled" => "0"])["page_enabled"]];');
    T::same([true, 'public', true, 'members', true, false], $out, 'Vorgabe an und für alle, unbekannte Sichtbarkeit schränkt ein');
    foreach ($pages as $page) {
        T::same(200, $site->request($page)['status'], $page);
    }
    T::same(404, $site->request('/downloads/gibt-es-nicht')['status'], 'fehlender Eintrag');
    $post = $site->request($path)['body'];
    T::check(str_contains($post, '/downloads/pruefskript#versions') && str_contains($post, '/downloads/pruefskript#changelog'), 'Block verweist auf die Einzelseite');
    $home = $site->request('/')['body'];
    T::check(str_contains($home, '/downloads/category/werkzeuge') && str_contains($home, 'Absolut'), 'Menü unverändert');
    $map = $sitemap();
    T::check(str_contains($map, '/downloads</loc>') && str_contains($map, '/downloads/pruefskript</loc>') && !str_contains($map, '/downloads/interna'), 'Sitemap');
    T::same([301, '/en/downloads/check-script'], [($r = $site->request('/en/downloads/old-script'))['status'], parse_url($r['location'], PHP_URL_PATH)], 'Weiterleitung nach Slug-Änderung');
    $form = $site->request('/admin/downloads?tab=settings', $admin)['body'];
    T::check(preg_match('/name="settings\[page_enabled\]" value="1" checked/', $form) === 1 && preg_match('/<option value="public" selected>/', $form) === 1, 'Felder in den Einstellungen');
});

T::run('Formular aus der Zeit vor dem Update schaltet nichts aus', static function () use ($site, $admin, $php): void {
    $form = $site->request('/admin/downloads?tab=settings', $admin)['body'];
    $site->request('/admin/downloads?tab=settings', $admin, ['csrf_token' => LiveSite::csrfToken($form, 'action="/admin/downloads?tab=settings"'), 'action' => 'save_settings', 'settings[per_page]' => '30', 'settings[show_nav_link]' => '1']);
    T::same([true, 30, true], $php('$s = DownloadSettings::getInstance(); $out = [$s->bool("page_enabled"), $s->int("per_page"), $s->bool("show_nav_link")];'), 'Seite bleibt an, der Rest ist gespeichert');
});

T::run('Ohne Recht und ohne Token bleibt die Seite an', static function () use ($site, $admin, $member): void {
    $fields = ['action' => 'save_settings', 'settings[page_visibility]' => 'members'];
    $site->request('/admin/downloads?tab=settings', $member, $fields + ['csrf_token' => LiveSite::csrfToken($site->request('/member/dashboard', $member)['body'])]);
    $site->request('/admin/downloads?tab=settings', $admin, $fields + ['csrf_token' => 'falsch']);
    T::same(200, $site->request('/downloads')['status'], 'unverändert');
});

T::run('T452-11 ausgeschaltet: gleiche 404, nirgends ein Verweis', static function () use ($site, $pdo, $save, $pages, $public, $path, $named, $sitemap, $php, $admin, $member, $stored, $cookie): void {
    // Zwischenspeicher füllen, damit das Leeren geprüft wird.
    $site->request('/feed');
    $sitemap();
    $cache = $site->dir . '/cache/feed';
    T::check(glob($cache . '/*.xml') !== [], 'Feed liegt im Zwischenspeicher');
    $version = (int) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'site_content_version'")->fetchColumn();
    sleep(1);
    $save([]);
    T::same([], glob($cache . '/*.xml') ?: [], 'Feed-Speicher geleert');
    T::check((int) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'site_content_version'")->fetchColumn() > $version, 'Seiten bekommen neue Prüfwerte');

    $plain = static fn (string $body): string => (string) preg_replace(['~/downloads[^"\'<>\s]*~', '~(?:nonce|content|value|data-[a-z-]+)="[A-Za-z0-9+/=_.:-]{16,}"~', '~"nonce":"[^"]*"|nonce-[^\'"]+~', '~\d+(?:[.,]\d+)?\s?ms~'], '', $body);
    $missing = ['single' => $site->request('/downloads/gibt-es-nicht'), 'category' => $site->request('/downloads/category/gibt-es-nicht')];
    foreach ([...$pages, '/downloads/interna', '/downloads/category/gibt-es-nicht', '/en/downloads/old-script'] as $page) {
        foreach (['Gast' => null, 'Mitglied' => $member, 'Administrator' => $admin] as $who => $jar) {
            $response = $site->request($page, $jar);
            T::same(404, $response['status'], "{$page} als {$who}");
            T::check(!str_contains($response['body'], 'Prüfskript') && !str_contains($response['body'], 'Check script'), "{$page} nennt keinen Titel");
        }
        $response = $site->request($page);
        // Die Übersicht hat kein fehlendes Gegenstück.
        if (preg_match('~^/downloads/~', $page) === 1) {
            T::check($plain($missing[str_contains($page, '/category/') ? 'category' : 'single']['body']) === $plain($response['body']), $page . ': gleiche Seite wie bei einem fehlenden Eintrag');
        }
        T::check(str_contains($cookie($response), 'no-store'), $page . ' nicht zwischengespeichert');
    }
    foreach ($public as $page) {
        $body = $site->request($page)['body'];
        $left = array_values(array_diff($named($body), ['/downloads/file/pruefskript', '/downloads']));
        T::same([], $left, $page . ' nennt keine Download-Seite');
        T::check(!str_contains($body, 'href="/downloads"') && !str_contains($body, $site->base . '/downloads"') && !str_contains($body, '/en/downloads"'), $page . ' verweist nicht auf die Übersicht');
    }
    T::same([], $named($sitemap()), 'Sitemap ohne Einträge');
    $home = $site->request('/')['body'];
    T::check(!str_contains($home, 'Absolut') && !str_contains($home, 'Werkzeugliste') && str_contains($home, 'Direkt') && str_contains($home, 'Fremd') && str_contains($home, 'Alte Datei'), 'andere Menüpunkte bleiben');
    T::same($stored, $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'menu_primary'")->fetchColumn(), 'gespeichertes Menü unverändert');
    T::same(1, $php('$out = [count(array_filter(\CMS\ThemeManager::instance()->getMenu("primary"), static fn (array $i): bool => $i["url"] === "/downloads"))];')[0], 'Verwaltung liest das ganze Menü');
    T::same(404, $site->request('/dateien')['status'], 'Weiterleitung auf die Seite ruht');

    $alias = $site->request('/', null, null, ['Host: alias.example.test']);
    T::check($alias['status'] === 200 && !str_contains($alias['body'], 'Absolut') && array_diff($named($alias['body']), ['/downloads/file/pruefskript', '/downloads']) === [], 'Aliasdomain ohne Verweis', (string) $alias['status']);
    T::same(404, $site->request('/downloads/pruefskript', null, null, ['Host: alias.example.test'])['status'], 'Aliasdomain: 404');

    $post = $site->request($path)['body'];
    T::check(substr_count($post, 'href="' . $site->base . '/download/pruefskript?src=') === 4, 'alle vier Vorlagen laden direkt', (string) substr_count($post, '/download/pruefskript'));
    T::check(str_contains($post, 'cms-dl__lock') && !str_contains($post, '/download/interna') && !str_contains($post, '/download/handbuch'), 'gesperrte Downloads nennen keine Datei');
    T::check(!str_contains($post, 'href=""') && !str_contains($post, 'href="#versions"') && !str_contains($post, 'href="#changelog"'), 'keine toten Verweise');
});

T::run('Ausgeschaltet: die Datei folgt ihrer eigenen Regel', static function () use ($site, $pdo, $member): void {
    $external = $site->request('/download/pruefskript');
    T::same(200, $external['status'], 'Hinweisseite vor dem externen Ziel');
    T::check(str_contains($external['body'], 'example.com') && preg_match('~class="cms-dl__link" href="' . preg_quote($site->base, '~') . '/"~', $external['body']) === 1, '„Zurück“ führt zur Startseite');
    T::same([301, '/download/pruefskript'], [($r = $site->request('/downloads/file/pruefskript'))['status'], parse_url($r['location'], PHP_URL_PATH)], 'alte Plugin-Adresse führt zur Datei');
    $guest = $site->request('/download/handbuch/1.0');
    T::check($guest['status'] === 302 && str_ends_with($guest['location'], '/login?redirect=' . rawurlencode('/download/handbuch/1.0')), 'Anmeldung führt zurück zur Datei', $guest['location']);
    T::same(200, $site->request('/download/handbuch/1.0', $member)['status'], 'Mitglied lädt');
    T::same(403, $site->request('/download/interna', $member)['status'], 'fremde Rolle nicht');
});

T::run('Ausgeschaltet: Broken Link Checker und Verwaltung', static function () use ($php, $site, $admin, $open): void {
    $out = $php('\CMS\Bootstrap::instance(); $r = new \CMS\Services\Links\InternalLinkResolver();
        foreach (["/downloads", "/en/downloads", "/downloads/pruefskript", "/downloads/pruefskrip", "/downloads/gibt-es-nicht", "/downloads/category/werkzeuge", "/dateien", "/download/pruefskript", "/downloads/file/pruefskript"] as $u) {
            $f = $r->check(\CMS\Services\Links\LinkTarget::parse($u)); $out[$u] = [$f["status"], $f["final"], str_contains($f["reason"], "ausgeschaltet")];
        }');
    T::same([
        '/downloads' => ['broken', '', true], '/en/downloads' => ['broken', '', true], '/downloads/pruefskript' => ['broken', '/download/pruefskript', true], '/downloads/pruefskrip' => ['broken', '', true],
        '/downloads/gibt-es-nicht' => ['broken', '', true], '/downloads/category/werkzeuge' => ['broken', '', true], '/dateien' => ['broken', '', true],
        '/download/pruefskript' => ['ok', '', false], '/downloads/file/pruefskript' => ['redirect', '/download/pruefskript', false],
    ], $out, 'Befunde');
    foreach (['/admin/downloads?action=edit&id=' . $open, '/admin/translations?action=edit&type=download&id=' . $open . '&locale=en'] as $url) {
        $page = $site->request($url, $admin);
        T::check($page['status'] === 200 && preg_match('~href="[^"]*(?<!admin)/downloads/(?:pruefskript|check-script)~', $page['body']) !== 1, $url . ' ohne Verweis auf die Einzelseite');
    }
});

T::run('T452-12 nur Angemeldete', static function () use ($site, $save, $pages, $member, $admin, $named, $sitemap, $cookie, $path): void {
    $save(['page_enabled' => '1', 'page_visibility' => 'members']);
    foreach ([...$pages, '/downloads/interna', '/downloads/gibt-es-nicht', '/downloads/category/gibt-es-nicht', '/en/downloads/old-script'] as $page) {
        $response = $site->request($page);
        T::check($response['status'] === 302 && str_ends_with($response['location'], '?redirect=' . urlencode($page)), $page . ': Anmeldung mit Rückkehr', $response['status'] . ' ' . $response['location']);
        T::check(str_contains($cookie($response), 'no-store') && !str_contains($cookie($response), 'public') && trim($response['body']) === '', $page . ': nicht zwischengespeichert, ohne Inhalt');
    }
    $response = $site->request('/en/downloads');
    T::check(str_starts_with((string) parse_url($response['location'], PHP_URL_PATH), '/en/'), 'englische Anmeldung', $response['location']);
    // Rückkehr nach der Anmeldung
    $jar = $site->newJar();
    $target = (string) $site->request('/downloads?q=skript&page=1')['location'];
    $form = $site->request((string) preg_replace('~^https?://[^/]+~', '', $target), $jar);
    T::check($form['status'] === 200 && preg_match('~name="redirect[a-z_]*" value="([^"]*)"~', $form['body'], $hidden) === 1 && str_contains(html_entity_decode($hidden[1]), '/downloads?q=skript'), 'Anmeldeseite merkt sich die Adresse', $hidden[1] ?? (string) $form['status']);
    $done = $site->request('/cms-login', $jar, ['csrf_token' => LiveSite::csrfToken($form['body']), 'redirect' => html_entity_decode($hidden[1] ?? ''), 'username' => 'mia', 'password' => 'Mitglied-Passwort-123!']);
    T::check($done['status'] === 302 && str_ends_with($done['location'], '/downloads?q=skript&page=1'), 'nach der Anmeldung zurück zur Seite', $done['location']);
    T::same(200, $site->request('/downloads?q=skript&page=1', $jar)['status'], 'dort angemeldet');
    // Eine Aliasdomain hat eine eigene Sitzung: Die Anmeldung muss auf ihr bleiben.
    $alias = $site->request('/downloads/pruefskript', null, null, ['Host: alias.example.test']);
    T::check($alias['status'] === 302 && in_array(parse_url($alias['location'], PHP_URL_HOST), [null, 'alias.example.test'], true), 'Aliasdomain behält die Anmeldung', $alias['status'] . ' ' . $alias['location']);

    foreach ($pages as $page) {
        $response = $site->request($page, $member);
        T::same(200, $response['status'], $page . ' als Mitglied');
        T::check(str_contains($cookie($response), 'private') && !str_contains($cookie($response), 'public'), $page . ': kein gemeinsamer Cache', $cookie($response));
    }
    T::same(404, $site->request('/downloads/gibt-es-nicht', $member)['status'], 'fehlender Eintrag als Mitglied');
    $strict = $site->request('/downloads/interna', $member)['body'];
    T::check(str_contains($strict, 'cms-dl__lock') && !str_contains($strict, '/download/interna'), 'strengere Regel gilt weiter');
    T::same(403, $site->request('/download/interna', $member)['status'], 'auch für die Datei');
    T::same(200, $site->request('/download/pruefskript')['status'], 'Datei eines öffentlichen Downloads in Beiträgen lädt für Gäste');
    T::same([], $named($sitemap()), 'Sitemap ohne Einträge');
    T::same([], preg_grep('~pruefskript(?!\?x=1)~', array_diff($named($site->request('/search?q=Pr%C3%BCfskript')['body']), ['/downloads/file/pruefskript'])) ?: [], 'Suche ohne Einträge');
    T::check(str_contains($site->request($path)['body'], '/downloads/pruefskript#versions'), 'Block verweist weiter auf die Einzelseite');
});

T::run('Kopf und Fuß ohne render(): eigene Themes lesen das Menü ohne die Seite', static function () use ($php, $save): void {
    // So geben Knowledgebase, Community, Newsletter und Inhaltstypen ihre Seiten aus.
    $save([]);
    foreach (['Header', 'Footer'] as $part) {
        $out = $php('\CMS\Bootstrap::instance(); $theme = \CMS\ThemeManager::instance(); $urls = static fn (): array => array_column($theme->getMenu("primary"), "url"); $out["vorher"] = in_array("/downloads", $urls(), true);
            \CMS\Hooks::addAction("before_' . strtolower($part) . '", static function () use (&$out, $urls): void { $out["waehrend"] = $urls(); }); ob_start(); $theme->get' . $part . '(); ob_end_clean();');
        T::same([true, ['/material', '#', '/download/pruefskript', '/downloads/file/pruefskript', 'https://example.com/downloads']], [$out['vorher'] ?? null, $out['waehrend'] ?? null], "get{$part}()");
    }
});

T::run('Wieder eingeschaltet', static function () use ($site, $save, $sitemap, $path): void {
    $save(['page_enabled' => '1']);
    T::same(200, $site->request('/downloads/pruefskript')['status'], 'Einzelseite');
    T::check(str_contains($sitemap(), '/downloads/pruefskript</loc>'), 'Sitemap');
    T::check(str_contains($site->request('/')['body'], 'Absolut') && str_contains($site->request($path)['body'], '/downloads/pruefskript#versions'), 'Menü und Block');
});

T::run('Umschalten meldet sich einmal, gleiches Speichern nicht', static function () use ($php): void {
    $out = $php('$calls = []; \CMS\Hooks::addAction(DownloadPage::CHANGED_ACTION, static function (...$a) use (&$calls): void { $calls[] = $a; });
        $s = DownloadSettings::getInstance(); $s->save(["page_enabled" => true]); $s->save(["per_page" => 20]); $s->save(["page_visibility" => "members"]); $s->save(["page_enabled" => false]); $s->save(["page_enabled" => true, "page_visibility" => "public"]); $out = $calls;');
    T::same([[true, 'members'], [false, 'members'], [true, 'public']], $out, 'Aufrufe von cms_download_page_changed');
});

T::run('Hub-Domain und verschachtelte Menüs', static function () use ($php): void {
    $out = $php('foreach (["/downloads", "/downloads/", "/en/downloads/x", "/DOWNLOADS", SITE_URL . "/downloads?a=1", "/%64ownloads", "/downloads/file/x", "/download/x", "/downloads-archiv", "https://example.com/downloads", "#", ""] as $u) { $out["owns"][$u] = DownloadPage::owns($u); }
        DownloadSettings::getInstance()->save(["page_enabled" => false]);
        $out["menu"] = DownloadPage::filterMenu([["url" => "/downloads", "children" => [["url" => "/a"], ["url" => "/downloads/x"]]], ["url" => "/b"]]);
        $same = [3 => ["url" => "/a"], 5 => ["url" => "/b"]]; $out["same"] = DownloadPage::filterMenu($same) === $same;
        DownloadSettings::getInstance()->save(["page_enabled" => true]);');
    T::same(['/downloads', '/downloads/', '/en/downloads/x', '/DOWNLOADS', '/%64ownloads'], array_values(array_filter(array_keys(array_filter($out['owns'])), static fn (string $url): bool => !str_starts_with($url, 'http'))), 'zugehörige Adressen');
    T::same([5, false], [count(array_filter($out['owns'])) - 1, $out['owns']['https://example.com/downloads']], 'dazu die absolute eigene, keine fremde');
    T::same([['url' => '/a'], ['url' => '/b']], $out['menu'], 'Unterpunkte rücken nach');
    T::same(true, $out['same'], 'unbeteiligtes Menü bleibt gleich');
});

T::run('Texte in beiden Sprachen', static function (): void {
    foreach (['de', 'en'] as $locale) {
        $texts = (string) file_get_contents(dirname(__DIR__, 2) . "/CMS/lang/{$locale}.yaml");
        foreach (['', '_enabled', '_enabled_hint', '_visibility', '_visibility_public', '_visibility_members', '_visibility_hint'] as $key) {
            T::same(1, substr_count($texts, '"downloads.admin.set_page' . $key . '":'), $locale . ': set_page' . $key);
        }
    }
});

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE|nicht gerendert).*$/mi', $site->logs(), $lines);
T::same([], $lines[0], 'keine Fehler im Protokoll');
$site->stop();
T::finish('download-page');
