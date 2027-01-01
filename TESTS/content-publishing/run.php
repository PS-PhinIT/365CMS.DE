<?php
/**
 * Veröffentlichen im Zusammenspiel (HTTP, echte Installation): Inhalte unter früher umbenannten Adressen, Weiterleitungen,
 * Datum beim Veröffentlichen, Kommentare, Profiltexte von Mitgliedern, Startseite und Formulare der Verwaltung.
 *
 * Braucht `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER` (LiveSite).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/content-publishing/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

if (!LiveSite::configured()) {
    T::info(LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('publish');
$pdo = $site->pdo();
$admin = (string) $site->login('admin', LiveSite::ADMIN_PASSWORD);

// Vorlage für die Pflichtangaben der Veröffentlichungs-Checkliste
$pdo->exec("INSERT INTO cms_post_categories (id, name, slug) VALUES (77, 'Test', 'test')");
$complete = ['category_id' => '77', 'featured_image' => '/assets/images/365CMS.DE-LOGO.png', 'meta_description' => str_repeat('Beschreibung mit genug Text. ', 5)];

$save = static function (string $jar, string $kind, array $fields) use ($site): array {
    $url = '/admin/' . $kind . 's?action=edit' . (isset($fields['id']) ? '&id=' . $fields['id'] : '');
    $token = LiveSite::csrfToken($site->request($url, $jar)['body'], 'id="' . $kind . 'Form"');

    return $site->request($url, $jar, ['csrf_token' => $token, 'action' => 'save', 'editor_locale' => 'de', 'content' => '', 'seo_form_complete' => '1'] + $fields);
};

T::run('Neuer Inhalt unter einer früher umbenannten Adresse ist erreichbar', static function () use ($site, $pdo, $admin, $save, $complete): void {
    $rule = static fn (string $path): array => $pdo->query("SELECT is_active FROM cms_redirect_rules WHERE source_path = '{$path}'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['page' => ['alt-seite', ''], 'post' => ['alt-beitrag', '/blog']] as $kind => [$slug, $base]) {
        $save($admin, $kind, ['title' => 'Alt', 'slug' => $slug, 'status' => 'published'] + $complete);
        $id = (string) $pdo->query("SELECT id FROM cms_{$kind}s WHERE slug = '{$slug}'")->fetchColumn();
        $before = $site->request($base . '/' . $slug);
        $save($admin, $kind, ['id' => $id, 'title' => 'Alt', 'slug' => $slug . '-neu', 'status' => 'published'] + $complete);
        $moved = $site->request($base . '/' . $slug);
        T::check($before['status'] === 200 && $moved['status'] === 301, $kind . ': nach dem Umbenennen leitet die alte Adresse um', $before['status'] . '/' . $moved['status']);

        $save($admin, $kind, ['title' => 'Entwurf', 'slug' => $slug, 'status' => 'draft']);
        T::same(301, $site->request($base . '/' . $slug)['status'], $kind . ': ein Entwurf ändert daran nichts');
        $id = (string) $pdo->query("SELECT id FROM cms_{$kind}s WHERE slug = '{$slug}'")->fetchColumn();
        $save($admin, $kind, ['id' => $id, 'title' => 'Wieder da', 'slug' => $slug, 'status' => 'published'] + $complete);
        $now = $site->request($base . '/' . $slug);
        T::check($now['status'] === 200 && str_contains($now['body'], 'Wieder da'), $kind . ': der veröffentlichte Inhalt erscheint', (string) $now['status']);
        T::same(200, $site->request($base . '/' . $slug . '-neu')['status'], $kind . ': der umbenannte bleibt erreichbar');
    }
    $pdo->exec("INSERT INTO cms_redirect_rules (source_path, site_scope, target_url, redirect_type, is_active, notes) VALUES ('/von-hand', '', '/ziel', 301, 1, 'Kampagne')");
    $save($admin, 'page', ['title' => 'Von Hand', 'slug' => 'von-hand', 'status' => 'published']);
    T::same(['1'], array_map('strval', $rule('/von-hand')), 'eine von Hand eingerichtete Weiterleitung bleibt aktiv');
});

T::run('Profil: interne Block-Vorlagen bleiben verborgen, Fehler speichert nichts', static function () use ($site, $pdo): void {
    $pdo->exec("INSERT INTO cms_reusable_blocks (id, title, content, content_en, created_at, updated_at) VALUES (1, 'Intern', '{\"blocks\":[{\"type\":\"paragraph\",\"data\":{\"text\":\"INTERNER-TEXT\"}}]}', '', NOW(), NOW())");
    $id = $site->createUser('mitglied', 'Mitglied-Passwort-1!');
    $jar = (string) $site->login('mitglied', 'Mitglied-Passwort-1!');
    $bio = '{"blocks":[{"type":"paragraph","data":{"text":"Über mich"}},{"type":"reusableBlock","data":{"id":1}}]}';
    $send = static function (array $fields) use ($site, $jar, $id): string {
        $html = $site->request('/member/profile', $jar)['body'];
        preg_match('/value="profile_save"/', $html, $match, PREG_OFFSET_CAPTURE);
        $form = substr($html, (int) strrpos(substr($html, 0, $match[0][1] ?? 0), '<form'));
        $site->request('/member/profile', $jar, $fields + ['csrf_token' => LiveSite::csrfToken($form), 'action' => 'profile_save', 'username' => 'mitglied', 'email' => 'mitglied@example.test']);

        return $site->request('/author/user-' . $id, $jar)['body'];
    };
    $meta = static fn (string $key): string => (string) $pdo->query("SELECT meta_value FROM cms_user_meta WHERE user_id = {$id} AND meta_key = '{$key}'")->fetchColumn();
    $page = $send(['bio' => $bio, 'location' => 'Ulm']);
    T::check(str_contains($page, 'Über mich') && !str_contains($page, 'INTERNER-TEXT'), 'eigener Text erscheint, die Vorlage nicht');
    T::check(!str_contains($meta('bio'), 'reusableBlock'), 'der Block wird nicht gespeichert', $meta('bio'));
    $pdo->prepare("UPDATE cms_user_meta SET meta_value = ? WHERE user_id = ? AND meta_key = 'bio'")->execute([$bio, $id]);
    T::check(!str_contains($site->request('/author/user-' . $id, $jar)['body'], 'INTERNER-TEXT'), 'auch früher gespeicherte Blöcke bleiben ohne Wirkung');
    $send(['username' => 'admin', 'location' => 'Bonn']);
    T::same('Ulm', $meta('location'), 'vergebener Benutzername: auch der Ort bleibt unverändert');
    // V44-06 Nr. 16: Die Eingaben stehen nach der Ablehnung wieder im Formular, aber nur einmal und ohne Passwort.
    $send(['username' => 'admin', 'display_name' => 'Bonn <3', 'current_password' => 'Geheim-Wort-9', 'bio' => '<p>Neu</p><script>alert(1)</script>']);
    $form = $site->request('/member/profile', $jar)['body'];
    T::check(str_contains($form, 'value="Bonn &lt;3"') && str_contains($form, 'value="admin"'), 'abgewiesene Eingaben stehen wieder im Formular');
    T::check(!str_contains($form, 'Geheim-Wort-9') && !str_contains($form, 'alert(1)'), 'weder Passwort noch Skript kommen zurück');
    $form = $site->request('/member/profile', $jar)['body'];
    T::check(str_contains($form, 'value="mitglied"') && !str_contains($form, 'Bonn'), 'beim nächsten Aufruf gelten wieder die gespeicherten Werte');
});

T::run('Kategorie- und Schlagwortarchiv: große Listen vollständig, ohne Doppelte und in Reihenfolge', static function () use ($site, $pdo): void {
    // Hauptkategorie, Unterkategorie und Zusatzkategorie; je drei Beiträge teilen sich ein Datum. Jeder zehnte ist Entwurf, geplant
    // oder ein Altbeitrag nur mit englischer Adresse und darf nirgends erscheinen.
    $pdo->exec("INSERT INTO cms_post_categories (id, name, slug, parent_id) VALUES (9080, 'Archiv', 'archiv', NULL), (9081, 'Unter', 'archiv-unter', 9080), (9082, 'Fremd', 'archiv-fremd', NULL)");
    $pdo->exec("INSERT INTO cms_post_tags (id, name, slug) VALUES (9080, 'Archiv', 'archiv')");
    $visible = [];
    for ($n = 1; $n <= 330; $n++) {
        $id = 5000 + $n;
        $kind = $n % 10 === 0 ? ['draft', 'planned', 'english'][intdiv($n, 10) % 3] : 'visible';
        $date = $kind === 'planned' ? 'NOW() + INTERVAL 9 DAY' : "'2025-01-01' + INTERVAL " . intdiv($n, 3) . ' HOUR';
        $category = [9080, 9081, 9082][$n % 3];
        $pdo->exec("INSERT INTO cms_posts (id, title, slug, slug_en, content, author_id, category_id, status, published_at, created_at) VALUES ({$id}, 'Archivbeitrag {$n}', 'archivbeitrag-{$n}', '"
            . ($kind === 'english' ? 'archive-post-' . $n : '') . "', '<p>Text</p>', 1, {$category}, '" . ($kind === 'draft' ? 'draft' : 'published') . "', {$date}, NOW())");
        $pdo->exec("INSERT INTO cms_post_tag_rel (post_id, tag_id, sort_at) SELECT id, 9080, published_at FROM cms_posts WHERE id = {$id}");
        if ($category === 9082) {
            $pdo->exec("INSERT INTO cms_post_category_rel (post_id, category_id) VALUES ({$id}, 9080), ({$id}, 9081)");
        }
        if ($kind === 'visible') {
            $visible[$id] = intdiv($n, 3);
        }
    }
    uksort($visible, static fn (int $a, int $b): int => [$visible[$b], $b] <=> [$visible[$a], $a]);
    $expected = array_map(static fn (int $id): string => (string) ($id - 5000), array_keys($visible));

    $read = static function (string $path) use ($site): array {
        $found = [];
        for ($page = 1; $page <= 60; $page++) {
            $response = $site->request($path . '?page=' . $page);
            if ($response['status'] !== 200) {
                break;
            }
            // nur die Liste, nicht „Neueste Beiträge“ in der Seitenleiste
            preg_match('~class="content-main".*?class="pagination"~s', $response['body'], $main);
            preg_match_all('~/archivbeitrag-(\d+)["/?]~', $main[0] ?? '', $hits);
            $found = array_merge($found, array_values(array_unique($hits[1])));
        }

        return $found;
    };
    foreach (['/category/archiv', '/tag/archiv'] as $path) {
        T::same($expected, $read($path), $path . ': alle ' . count($expected) . ' sichtbaren Beiträge genau einmal, neueste zuerst');
    }
    T::check(count($expected) > 200, 'die Liste ist groß genug für den Weg über den Index');
});

T::run('SEO-Weiterleitungen führen auf ihr Ziel', static function () use ($site, $pdo): void {
    foreach ([
        ['/ziel-ext', 'https://example.com/neu?a=1&b=2', 301, 'https://example.com/neu?a=1&b=2'],
        ['/ziel-idn', 'https://bücher.example/größe', 302, 'https://xn--bcher-kva.example/gr%C3%B6%C3%9Fe'],
        ['/ziel-intern', '/größe-neu', 301, '/gr%C3%B6%C3%9Fe-neu'],
        ['/ziel-anker', '/preise?x=1#ab', 308, '/preise?x=1#ab'],
    ] as [$from, $to, $type, $expected]) {
        $pdo->prepare("INSERT INTO cms_redirect_rules (source_path, site_scope, target_url, redirect_type, is_active) VALUES (?, '', ?, ?, 1)")->execute([$from, $to, $type]);
        $response = $site->request($from);
        $location = (string) preg_replace('#^http://127\.0\.0\.1:\d+#', '', (string) ($response['headers']['location'][0] ?? ''));
        T::same([$type, $expected], [$response['status'], $location], $from . ' → ' . $to);
    }
    foreach (['javascript:alert(1)', '//evil.example/x', 'ftp://example.com/x'] as $n => $to) {
        $pdo->prepare("INSERT INTO cms_redirect_rules (source_path, site_scope, target_url, redirect_type, is_active) VALUES (?, '', ?, 301, 1)")->execute(['/boese-' . $n, $to]);
        T::same(404, $site->request('/boese-' . $n)['status'], 'kein Sprung nach ' . $to);
    }
});

T::run('Entwurf: ohne eigenes Datum zählt der Tag der Veröffentlichung', static function () use ($site, $pdo, $admin, $save, $complete): void {
    preg_match('/<input[^>]*id="publishDate"[^>]*>/', $site->request('/admin/posts?action=edit', $admin)['body'], $field);
    T::check(str_contains($field[0] ?? '', 'value=""'), 'das Datum ist nicht vorbelegt', $field[0] ?? 'Feld fehlt');
    $save($admin, 'post', ['title' => 'TLS <1.2 deaktivieren', 'slug' => 'tls-alt', 'excerpt' => 'Werte <5 prüfen', 'status' => 'draft', 'publish_date' => '', 'publish_time' => '']);
    $row = $pdo->query("SELECT id, title, excerpt, published_at FROM cms_posts WHERE slug = 'tls-alt'")->fetch();
    T::same(['TLS <1.2 deaktivieren', 'Werte <5 prüfen', null], [$row['title'], $row['excerpt'], $row['published_at']], 'Titel und Auszug bleiben vollständig, das Datum offen');
    $pdo->exec("UPDATE cms_posts SET created_at = NOW() - INTERVAL 20 DAY WHERE id = {$row['id']}");
    $save($admin, 'post', ['id' => (string) $row['id'], 'title' => $row['title'], 'slug' => 'tls-alt', 'status' => 'published', 'publish_date' => '', 'publish_time' => ''] + $complete);
    T::same('1', (string) $pdo->query("SELECT status = 'published' AND published_at > NOW() - INTERVAL 1 HOUR FROM cms_posts WHERE id = {$row['id']}")->fetchColumn(), 'veröffentlicht mit dem heutigen Datum');
    T::check(str_contains($site->request('/blog/tls-alt')['body'], 'TLS &lt;1.2 deaktivieren'), 'die Seite zeigt den Titel escapt');
    $save($admin, 'post', ['title' => str_repeat('Ä', 200), 'slug' => '', 'status' => 'draft']);
    T::same('255', (string) $pdo->query("SELECT MAX(CHAR_LENGTH(slug)) FROM cms_posts WHERE slug LIKE 'aeaeae%'")->fetchColumn(), 'ein überlanger Slug wird gekürzt');
});

T::run('Kommentar mit „&“ und „<3“ erscheint wie geschrieben', static function () use ($site, $pdo, $admin): void {
    $id = (int) $pdo->query("SELECT id FROM cms_posts WHERE slug = 'tls-alt'")->fetchColumn();
    $output = $site->runPhp('$r = new ReflectionClass(CMS\Routing\PublicRouter::class); $m = $r->getMethod("requestMultilineString");'
        . '$text = $m->invoke($r->newInstanceWithoutConstructor(), "A & B <3 <b>fett</b>", 5000);'
        . '$service = CMS\Services\CommentService::getInstance(); $c = new ReflectionClass($service);'
        . 'echo json_encode([$c->getMethod("sanitizeAuthorName")->invoke($service, "Kim <3"), $c->getMethod("sanitizeCommentContent")->invoke($service, $text)]);');
    [$author, $content] = (array) json_decode($output, true) + ['', ''];
    T::same('Kim <3', $author, 'Name bleibt vollständig');
    $pdo->prepare("INSERT INTO cms_comments (post_id, author, author_email, author_ip, content, status) VALUES (?, ?, 'kim@example.test', '', ?, 'approved')")->execute([$id, $author, $content]);
    $body = $site->request('/blog/tls-alt')['body'];
    T::check(str_contains($body, 'A &amp; B &lt;3 fett') && !str_contains($body, '&amp;amp;'), 'im Beitrag', $output);
    T::check(!str_contains($site->request('/admin/comments', $admin)['body'], '&amp;amp;'), 'in der Verwaltung');
});

T::run('Verwaltung: gelöschte Kacheln, CTA-Button, Adressen und Slugs', static function () use ($site, $pdo, $admin): void {
    $post = static function (string $url, array $fields) use ($site, $admin): array {
        return $site->request($url, $admin, ['csrf_token' => LiveSite::csrfToken($site->request($url, $admin)['body'], '<form method="post"')] + $fields);
    };
    $count = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_landing_sections WHERE type = 'feature'")->fetchColumn();
    T::same(0, $count(), 'neu installiert ohne Kacheln');
    foreach (['Eins', 'Zwei'] as $title) {
        $post('/admin/landing-page?tab=content', ['action' => 'save_feature', 'title' => $title]);
    }
    $before = $count();
    $first = (int) $pdo->query("SELECT MIN(id) FROM cms_landing_sections WHERE type = 'feature'")->fetchColumn();
    $post('/admin/landing-page?tab=content', ['action' => 'delete_feature', 'feature_id' => (string) $first]);
    $site->request('/admin/landing-page?tab=content', $admin);
    T::same([true, $before - 1], [$before > 1, $count()], 'eine gelöschte Kachel kommt nicht zurück');
    $pdo->exec("DELETE FROM cms_landing_sections WHERE type = 'feature'");
    $site->request('/admin/landing-page?tab=content', $admin);
    T::same(0, $count(), 'auch nicht, wenn alle gelöscht sind');

    $post('/admin/landing-page', ['action' => 'save_header', 'title' => 'Start', 'buttons' => [['text' => 'Jetzt lesen', 'url' => '/blog']]]);
    $html = $site->request('/admin/landing-page', $admin)['body'];
    T::check(str_contains($html, 'value="Jetzt lesen"') && str_contains($html, 'value="/blog"'), 'Text und Adresse der Schaltfläche bleiben gespeichert');
    $button = $site->runPhp('echo json_encode(CMS\Services\LandingPageService::getInstance()->getHeader()["header_buttons"]);');
    T::check(str_contains($button, 'Jetzt lesen'), 'und erscheinen an erster Stelle', $button);

    $out = $site->runPhp('require ABSPATH . "includes/functions.php"; foreach (["https://example.test/größe", "https://bücher.example/a b"] as $u) { echo esc_url($u), "|", esc_url_raw($u), "\n"; }'
        . 'foreach (["hub/HubSitesModule", "tables/TablesModule", "subscriptions/PackagesModule"] as $f) { require_once ABSPATH . "admin/modules/" . $f . ".php"; $c = basename($f); $r = new ReflectionClass($c); echo $r->getMethod("sanitizeSlug")->invoke($r->newInstanceWithoutConstructor(), "ÜBER Größe"), "\n"; }');
    T::same("https://example.test/gr%C3%B6%C3%9Fe|https://example.test/gr%C3%B6%C3%9Fe\nhttps://xn--bcher-kva.example/a%20b|https://xn--bcher-kva.example/a%20b\nueber-groesse\nueber-groesse\nueber-groesse\n", $out, 'Umlaute in Adressen und Slugs');
});

T::run('Verwaltung: ausgeblendete Widgets, Cookie-Banner, Eingaben nach einem Fehler', static function () use ($site, $pdo, $admin): void {
    $post = static function (string $url, array $fields, string $after = '<form method="post"') use ($site, $admin): array {
        return $site->request($url, $admin, ['csrf_token' => LiveSite::csrfToken($site->request($url, $admin)['body'], $after)] + $fields);
    };
    $widgets = static function () use ($site, $admin): array {
        preg_match_all('/data-sort-key="([^"]+)"/', $site->request('/admin/member-dashboard-plugin-widgets', $admin)['body'], $m);
        sort($m[1]);

        return $m[1];
    };
    $all = $widgets();
    $post('/admin/member-dashboard-plugin-widgets', ['action' => 'save', 'settings_section' => 'plugin-widgets', 'plugin_widget_order' => implode(',', $all)], 'id="pluginWidgetForm"');
    if ($all === []) {
        T::info('keine Plugin-Widgets registriert');
    }
    T::same($all, $widgets(), 'ausgeblendete Plugin-Widgets bleiben in der Liste');

    $post('/admin/cookie-manager', ['action' => 'save_settings', 'cookie_banner_enabled' => '1', 'cookie_banner_theme' => 'dark', 'cookie_lifetime_days' => '90']);
    preg_match('/CMS_COOKIECONSENT_CONFIG=(\{.*?\});<\/script>/', $site->request('/')['body'], $m);
    $config = json_decode($m[1] ?? '', true);
    T::same(['dark', 90], [$config['theme'] ?? null, $config['lifetimeDays'] ?? null], 'Stil und Laufzeit erreichen den Banner');

    $url = '/admin/newsletter?section=campaign';
    $form = 'id="nlCampaignForm"';
    $response = $post($url, ['action' => 'save_campaign', 'id' => '0', 'name' => 'Januar', 'subject' => '', 'content_html' => '<p>Langer </script> Text</p>', 'api_key' => 'GEHEIM-1', 'smtp[password]' => 'GEHEIM-2'], $form);
    $page = $site->request($response['location'], $admin)['body'];
    preg_match('/id="cms-rejected-input">(.*?)<\/script>/s', $page, $m);
    $fields = array_column((array) json_decode($m[1] ?? '', true), 1, 0);
    T::same(['Januar', '<p>Langer </script> Text</p>'], [$fields['name'] ?? null, $fields['content_html'] ?? null], 'Kampagne ohne Betreff: die Eingaben kommen zurück');
    T::check(!str_contains($page, 'GEHEIM-') && !isset($fields['csrf_token']), 'Schlüssel, Passwörter und Tokens nicht');
    T::check(!str_contains($site->request($response['location'], $admin)['body'], 'cms-rejected-input'), 'nur einmal');
});

T::finish();
