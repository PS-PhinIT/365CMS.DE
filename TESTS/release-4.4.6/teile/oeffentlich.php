<?php
declare(strict_types=1);

// Teil von release-4.4.6: öffentliche Seiten (Formulare, Suche, Feeds, Kommentare, Forum, Sitemaps, Weiterleitungen).

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());

    return;
}

$site = LiveSite::start('audit446oeffentlich');
$pdo = $site->pdo();
unlink($site->dir . '/plugins'); // Verknüpfung auf das Repository; das Testplugin kommt in ein eigenes Verzeichnis
mkdir($site->dir . '/plugins/beispiel', 0755, true);
file_put_contents($site->dir . '/plugins/beispiel/beispiel.php', "<?php\n/* Plugin Name: Beispiel\n * Version: 1.0.0 */\n"
    . "\\CMS\\Hooks::addFilter('cms_sitemap_entries', static fn (array \$entries): array => [...\$entries, ['url' => '/beispielplugin-seite']]);\n");

$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$option = static function (string $name, string $value) use ($pdo): void {
    $pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)')->execute([$name, $value]);
};
$text = static fn (string $text): string => (string) json_encode(['time' => 1, 'version' => '2.30', 'blocks' => [['id' => 'p1', 'type' => 'paragraph', 'data' => ['text' => $text]]]]);
$core = static fn (string $code): string => trim($site->runPhp('CMS\Bootstrap::instance(); ' . $code));
$old = '2026-03-01 08:00:00';
$future = date('Y-m-d H:i:s', time() + 20 * 86400);

$option('content_additional_locales', '["fr"]');
$insert('posts', ['title' => 'Grundbeitrag', 'slug' => 'grundbeitrag', 'content' => $text('Text'), 'status' => 'published', 'author_id' => 1, 'published_at' => $old]);

// ── Formulare ────────────────────────────────────────────────────────────────────────────────────────────────────────

$cells = [json_encode([['label' => 'Spalte', 'type' => 'text']]), json_encode([['Spalte' => 'GEHEIMZELLE']])];
$table = $insert('site_tables', ['table_name' => 'Intern', 'table_slug' => 'intern', 'columns_json' => $cells[0], 'rows_json' => $cells[1], 'settings_json' => '{"content_mode":"table"}']);
$hub = $insert('site_tables', ['table_name' => 'GEHEIMZELLE Hub', 'table_slug' => 'hub', 'columns_json' => $cells[0], 'rows_json' => $cells[1], 'settings_json' => '{"content_mode":"hub","hub_slug":"hub-intern"}']);
foreach (['withdrawal' => 'widerruf', 'contact' => 'anfrage'] as $template => $slug) {
    $core('CMS\Services\Forms\FormService::getInstance()->create(["form_key" => "' . $slug . '-test", "status" => "active"] + CMS\Services\Forms\FormTemplates::definition("' . $template . '"), 1);');
    $key = (string) $pdo->query('SELECT form_key FROM cms_form_forms ORDER BY id DESC LIMIT 1')->fetchColumn();
    $insert('pages', ['title' => $slug, 'slug' => $slug, 'status' => 'published', 'author_id' => 1, 'published_at' => $old,
        'content' => json_encode(['time' => 1, 'version' => '2.30', 'blocks' => [['id' => 'f1', 'type' => 'form', 'data' => ['form' => $key]]]])]);
}
$pdo->exec("UPDATE cms_form_forms SET status = 'active'");

T::run('Formularblock: Eckige Klammern in Eingaben bleiben Text', static function () use ($site, $table, $hub): void {
    foreach (["[site-table id={$table}]", "[table id={$table}]", "[hub-site id={$hub}]"] as $code) {
        $page = $site->request('/widerruf?ref=' . rawurlencode($code));
        T::same([200, false], [$page['status'], str_contains($page['body'], 'GEHEIMZELLE')], $code . ': keine Tabelle über ?ref=');
        T::check(str_contains(html_entity_decode($page['body'], ENT_QUOTES | ENT_HTML5), 'value="' . $code . '"'), $code . ': steht unverändert im Feld');
        foreach (['/widerruf', '/anfrage'] as $path) {
            $jar = $site->newJar();
            $html = $site->request($path, $jar)['body'];
            preg_match('~<form class="cms-form__form".*?</form>~s', $html, $form);
            preg_match_all('~<(?:input type="(hidden|text|email|tel)"|(textarea))[^>]* name="([^"]+)"(?:[^>]* value="([^"]*)")?~', $form[0] ?? '', $fields, PREG_SET_ORDER);
            $post = [];
            foreach ($fields as $field) {
                $post[$field[3]] = str_starts_with($field[3], 'fields[') ? $code : html_entity_decode($field[4] ?? '', ENT_QUOTES);
            }
            $post['fields[email]'] = 'keine Adresse';
            preg_match('~action="([^"]+)"~', $form[0] ?? '', $action);
            $response = $site->request(html_entity_decode($action[1] ?? ''), $jar, $post);
            T::same(303, $response['status'], $path . ': Fehleingabe angenommen');
            $page = $site->request($path, $jar)['body'];
            T::check(str_contains($page, 'keine Adresse') && !str_contains($page, 'GEHEIMZELLE'), $path . ' ' . $code . ': keine Tabelle nach der Fehleingabe');
        }
    }
});

// ── Beiträge, Kategorien, Schlagwörter, Seiten ─────────────────────────────────────────────────────────────────────────

$states = ['offen' => ['published', $old], 'entwurf' => ['draft', null], 'pruefung' => ['pending', null], 'privat' => ['private', $old], 'papierkorb' => ['trash', $old], 'geplant' => ['published', $future]];
$posts = [];
$parent = $insert('post_categories', ['name' => 'Quarkbrot Oberthema', 'slug' => 'q-ober']);
foreach ($states + ['leer' => null, 'beide' => ['published', $old]] as $state => $data) {
    $category = $insert('post_categories', ['name' => "Quarkbrot Thema {$state}", 'slug' => "q-kat-{$state}", 'description' => 'Quarkbrot', 'parent_id' => $state === 'offen' ? $parent : null]);
    $tag = $insert('post_tags', ['name' => "Quarkbrot Wort {$state}", 'slug' => "q-wort-{$state}"]);
    if ($data === null) {
        continue;
    }
    $english = $state === 'beide' ? ['title_en' => 'Quarkbrot both', 'slug_en' => 'q-both', 'content_en' => $text('Quarkbrot')] : [];
    $posts[$state] = $insert('posts', ['title' => "Quarkbrot {$state}", 'slug' => "q-{$state}", 'content' => $text('Quarkbrot'), 'status' => $data[0], 'author_id' => 1,
        'category_id' => $category, 'published_at' => $data[1], 'allow_comments' => 1] + $english);
    $insert('post_tag_rel', ['post_id' => $posts[$state], 'tag_id' => $tag, 'sort_at' => $data[1] ?? $old]);
}
$insert('pages', ['title' => 'Quarkbrot Seite', 'slug' => 'q-seite', 'content' => $text('Quarkbrot'), 'status' => 'published', 'author_id' => 1, 'published_at' => $old]);
$insert('pages', ['title' => 'Quarkbrot Seite beide', 'slug' => 'q-seite-beide', 'title_en' => 'Quarkbrot page', 'slug_en' => 'q-page', 'content' => $text('Quarkbrot'), 'content_en' => $text('Quarkbrot'), 'status' => 'published', 'author_id' => 1, 'published_at' => $old]);

T::run('Suche: Jeder Treffer führt auf eine Seite', static function () use ($site): void {
    foreach (['/search' => ['q-seite', 'q-page', 'q-kat-offen', 'q-ober', 'q-wort-offen'], '/en/search' => ['q-page', 'q-kat-beide', 'q-wort-beide'], '/fr/search' => []] as $path => $expected) {
        foreach (['', '&type=categories', '&type=tags', '&type=pages'] as $scope) {
            $body = $site->request($path . '?q=quarkbrot' . $scope)['body'];
            preg_match_all('#<h2 class="art-title">\s*<a href="([^"]+)"#', $body, $links);
            foreach (array_unique($links[1]) as $link) {
                $target = (string) preg_replace('#^https?://[^/]+#', '', html_entity_decode($link));
                $response = $site->request($target);
                if (in_array($response['status'], [301, 302], true)) {
                    $response = $site->request((string) preg_replace('#^https?://[^/]+#', '', $response['location']));
                }
                T::same(200, $response['status'], "{$path}{$scope}: {$target}");
            }
            if ($scope === '') {
                $found = implode(' ', $links[1]);
                foreach ($expected as $slug) {
                    T::check(str_contains($found, $slug) || ($slug === 'q-page' && str_contains($found, 'q-seite-beide')), "{$path}: Treffer {$slug} bleibt");
                }
                T::check(!str_contains($body, 'Thema entwurf') && !str_contains($body, 'Thema leer'), $path . ': Themen ohne öffentlichen Beitrag bleiben verborgen');
            }
        }
    }
});

T::run('Feed und Blogfilter antworten wie das Archiv', static function () use ($site): void {
    foreach (['category' => ['kat', 'category'], 'tag' => ['wort', 'tag']] as $kind => [$slug, $route]) {
        foreach (['offen' => 200, 'beide' => 200, 'entwurf' => 404, 'privat' => 404, 'geplant' => 404, 'leer' => 404, 'unbekannt' => 404] as $state => $status) {
            T::same([$status, $status], [$site->request("/{$route}/q-{$slug}-{$state}")['status'], $site->request("/feed?{$kind}=q-{$slug}-{$state}")['status']], "{$kind} {$state}: Archiv und Feed");
            T::same($status === 200 ? 301 : 404, $site->request("/blog?{$kind}=q-{$slug}-{$state}")['status'], "{$kind} {$state}: /blog");
        }
        T::same([404, 200], [$site->request("/feed?lang=en&{$kind}=q-{$slug}-offen")['status'], $site->request("/feed?lang=en&{$kind}=q-{$slug}-beide")['status']], "{$kind}: englischer Feed nur mit englischem Beitrag");
    }
    T::same([200, 200], [$site->request('/category/q-ober')['status'], $site->request('/feed?category=q-ober')['status']], 'Oberkategorie mit Beitrag in einer Unterkategorie');
});

$shared = $insert('posts', ['title' => 'Geteilt', 'slug' => 'q-geteilt', 'content' => $text('Text'), 'title_en' => 'Shared', 'content_en' => $text('Text'), 'status' => 'published', 'author_id' => 1, 'published_at' => $old, 'allow_comments' => 1]);
$insert('content_translations', ['entity_type' => 'post', 'entity_id' => $shared, 'locale' => 'fr', 'slug' => 'q-partage', 'title' => 'Partage', 'content_json' => $text('Texte'), 'status' => 'published', 'created_at' => $old, 'updated_at' => $old]);

T::run('Kommentar: Umleitung nennt keine unveröffentlichten Beiträge und behält die Sprache', static function () use ($site, $posts, $shared): void {
    foreach ($posts as $state => $id) {
        $target = $site->request('/comments/post', null, ['post_id' => (string) $id])['location'];
        T::same(in_array($state, ['offen', 'beide'], true), str_contains($target, "q-{$state}"), $state . ': Location ' . $target);
    }
    $post = ['post_id' => (string) $posts['beide']];
    $page = $site->request('/en/blog/q-both')['body'];
    T::check(preg_match('~<input type="hidden" name="lang" value="en">~', $page) === 1, 'Formular nennt die Sprache');
    T::check(str_ends_with($site->request('/comments/post', null, $post + ['lang' => 'en'])['location'], '/en/blog/q-both#comments'), 'ohne Referer zurück zur englischen Fassung');
    foreach (['en' => '/en/blog/q-geteilt', 'fr' => '/fr/blog/q-partage', 'de' => '/blog/q-geteilt'] as $lang => $path) {
        T::same([200, $path . '#comments'], [$site->request($path)['status'], $site->request('/comments/post', null, ['post_id' => (string) $shared, 'lang' => $lang])['location']], $lang . ': Fassung ohne eigenen englischen Slug');
    }
    foreach (['de', 'xx', '//example.test'] as $lang) {
        T::check(str_ends_with($site->request('/comments/post', null, $post + ['lang' => $lang])['location'], '/blog/q-beide#comments'), $lang . ': deutsche Fassung');
    }
    T::check(str_ends_with($site->request('/comments/post', null, ['post_id' => (string) $posts['offen'], 'lang' => 'en'])['location'], '/blog/q-offen#comments'), 'ohne englische Fassung: deutsche Adresse');
});

T::run('Datenimport: Seite mit künftigem Datum kommt als Entwurf an', static function () use ($site, $core, $pdo, $old, $future): void {
    foreach (['spaeter' => $future, 'jetzt' => $old] as $slug => $date) {
        $record = var_export(['id' => 900, 'title' => 'Import ' . $slug, 'slug' => 'import-' . $slug, 'content' => '', 'status' => 'published', 'published_at' => $date], true);
        $result = $core('$p = new CMS\Services\Exchange\ContentRowExchangeProvider("page"); echo $p->import(' . $record . ', new CMS\Services\ContentTypes\ImportContext("skip", 1))->message;');
        $row = $pdo->query("SELECT status, published_at FROM cms_pages WHERE slug = 'import-{$slug}'")->fetch() ?: [];
        T::same($slug === 'spaeter' ? ['status' => 'draft', 'published_at' => null] : ['status' => 'published', 'published_at' => $old], $row, $slug);
        T::same($slug === 'spaeter', $result !== '', $slug . ': Hinweis im Ergebnis: ' . $result);
        T::same($slug === 'spaeter' ? 404 : 200, $site->request('/import-' . $slug)['status'], $slug . ': öffentlich');
    }
});

// ── Wissensdatenbank, Felder statt Text ────────────────────────────────────────────────────────────────────────────────

foreach (['offen' => [1, null], 'aus' => [0, null], 'geloescht' => [1, $old]] as $state => [$active, $trashed]) {
    $insert('kb_entries', ['title' => "Begriff {$state}", 'keyword' => "Begriff {$state}", 'slug' => "b-{$state}", 'content' => '<p>Text</p>', 'category' => "Fach{$state}", 'is_active' => $active, 'trashed_at' => $trashed]);
}
foreach (['offen', 'aus', 'geloescht', 'leer'] as $k => $state) {
    $pdo->prepare('INSERT INTO cms_kb_categories (name, slug, sort_order) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE slug = VALUES(slug)')->execute(["Fach{$state}", "fach-{$state}", $k]);
}

T::run('Wissensdatenbank: nur Kategorien mit sichtbarem Eintrag', static function () use ($site): void {
    foreach (['/kb', '/glossar', '/en/kb'] as $path) {
        $body = $site->request($path)['body'];
        T::same([true, false, false, false], array_map(static fn (string $state): bool => str_contains($body, 'Fach' . $state), ['offen', 'aus', 'geloescht', 'leer']), $path);
    }
});

T::run('Parameter als Liste: kein Suchwort „Array“, keine Warnung', static function () use ($site, $insert): void {
    foreach (['/kb?q[]=x&category[]=x&search_mode[]=x&page[]=2', '/glossar?q[]=x', '/cms-login?login_error[]=x&redirect[]=y', '/cms-password-forgot?step[]=x&token[]=y',
        '/media-file?path[]=x', '/media-file?path=x&disposition[]=y', '/search?q[]=x', '/downloads?q[]=x'] as $path) {
        $response = $site->request($path);
        T::check($response['status'] < 500 && preg_match('/["\s>]Array["\s<]/', $response['body']) !== 1, $path . ' → ' . $response['status']);
    }
    $admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    foreach (['/api/v1/admin/posts', '/api/v1/admin/pages', '/api/v1/admin/users', '/member/media'] as $path) {
        T::check($site->request($path . '?status[]=x&order[]=y&path[]=z&search[]=s', $admin)['status'] < 500, $path);
    }
    $insert('posts', ['title' => 'Mit Kategorie', 'slug' => 'liste-kategorie', 'content' => '', 'status' => 'draft', 'author_id' => 1, 'category_id' => 1]);
    $all = $site->request('/api/v1/admin/posts', $admin)['body'];
    T::same([true, $all], [str_contains($all, 'Grundbeitrag'), $site->request('/api/v1/admin/posts?category[]=x&limit[]=y&page[]=z', $admin)['body']], 'Admin-API: Listen zählen als nicht gesetzt');
    T::check(!str_contains($site->logs(), 'Array to string'), 'Protokoll ohne Warnung');
});

// ── Forum unter /en, Anmeldung ─────────────────────────────────────────────────────────────────────────────────────────

$core('$modules = CMS\Services\CoreModuleService::getInstance(); $states = []; foreach ($modules->getKnownModuleSlugs() as $slug) { $states[$slug] = $modules->isModuleEnabled($slug); } $states["community"] = true; $modules->updateModuleStates($states);');
$core('CMS\Services\Community\Support\Settings::getInstance()->save(["guests_can_read" => true]);');
$member = $site->createUser('mitglied', 'Beispiel-Passwort-1!');
$category = $insert('community_categories', ['title' => 'Austausch', 'slug' => 'austausch']);
$forum = $insert('community_forums', ['category_id' => $category, 'title' => 'Netzwerk', 'slug' => 'netzwerk']);
$pdo->exec("UPDATE cms_community_forums SET path = '/{$forum}/' WHERE id = {$forum}");
$topic = $insert('community_topics', ['forum_id' => $forum, 'user_id' => $member, 'title' => 'Frage', 'slug' => 'frage', 'created_at' => $old, 'last_post_at' => $old]);
$reply = $insert('community_posts', ['topic_id' => $topic, 'forum_id' => $forum, 'user_id' => $member, 'is_first_post' => 1, 'body' => 'Hallo', 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => $old]);
$insert('community_user_stats', ['user_id' => $member, 'topic_count' => 1, 'post_count' => 1]);
$pdo->exec("UPDATE cms_community_topics SET first_post_id = {$reply}, last_post_id = {$reply} WHERE id = {$topic}");
$pdo->exec("UPDATE cms_community_forums SET topic_count = 1, post_count = 1, last_post_id = {$reply}, last_topic_id = {$topic} WHERE id = {$forum}");

T::run('Forum: jede selbst erzeugte Adresse antwortet in beiden Sprachen', static function () use ($site, $core, $topic, $reply, $member): void {
    $jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $urls = json_decode($core('$u = CMS\Services\Community\Support\Urls::class; $all = []; foreach (["de", "en"] as $l) { $all[$l] = [$u::index($l), $u::forum("netzwerk", $l), $u::search($l) . "?q=frage", $u::listing("new", $l), $u::listing("active", $l),'
        . '$u::listing("unanswered", $l), $u::newTopic("netzwerk", $l), $u::topic(' . $topic . ', "frage", $l), $u::reply(' . $topic . ', $l), $u::topicUnread(' . $topic . ', $l), $u::post(' . $reply . ', $l), $u::edit(' . $reply . ', $l), $u::member(' . $member . ', $l)]; } echo json_encode($all);'), true) ?: [];
    T::same([13, 13], [count($urls['de'] ?? []), count($urls['en'] ?? [])], 'Adressen erzeugt');
    foreach ($urls as $locale => $list) {
        foreach ($list as $url) {
            $response = $site->request($url, $jar);
            // Dauerlinks leiten zum Thema derselben Sprache.
            T::check($response['status'] === 200 || ($response['status'] === 302 && str_contains($response['location'], $locale === 'en' ? '/en/forum/topic/' : '/forum/thema/')), "{$url} → {$response['status']} {$response['location']}");
        }
    }
    foreach (['/en/forum', '/en/forum/netzwerk', "/en/forum/topic/{$topic}-frage"] as $path) {
        preg_match_all('#href="(/en/forum[^"\#]*)#', $site->request($path, $jar)['body'], $links);
        foreach (array_unique($links[1]) as $link) {
            T::check($site->request(html_entity_decode($link), $jar)['status'] < 400, "{$path}: Link {$link}");
        }
    }
    foreach (['/forum/new' => '/forum/neu', '/en/forum/neu' => '/en/forum/new', "/forum/topic/{$topic}-frage" => "/forum/thema/{$topic}-frage", "/en/forum/thema/{$topic}-frage" => "/en/forum/topic/{$topic}-frage",
        '/forum/search?q=a%20b' => '/forum/suche?q=a%20b', "/forum/members/{$member}" => "/forum/mitglieder/{$member}"] as $from => $to) {
        $response = $site->request($from, $jar);
        T::same([301, $to], [$response['status'], $response['location']], $from . ' → Adresse der Sprache');
    }
    foreach (['/forum/members/abc', '/forum/members/0', '/forum/mitglieder/abc', '/forum/topic/x', '/en/forum/thema/x'] as $path) {
        T::same(404, $site->request($path, $jar)['status'], $path . ': ungültige Angabe');
    }
});

T::run('Anmeldung: Die Sprache bleibt im Mitgliederbereich erhalten', static function () use ($site): void {
    foreach (['' => 'de', '/en' => 'en'] as $prefix => $lang) {
        $jar = $site->newJar();
        $token = LiveSite::csrfToken($site->request($prefix . '/cms-login', $jar)['body']);
        $response = $site->request($prefix . '/cms-login', $jar, ['csrf_token' => $token, 'username' => 'mitglied', 'password' => 'Beispiel-Passwort-1!']);
        T::check(str_ends_with($response['location'], '//' . parse_url($site->base, PHP_URL_HOST) . ':' . parse_url($site->base, PHP_URL_PORT) . $prefix . '/member/dashboard') || $response['location'] === $prefix . '/member/dashboard', "{$lang}: {$response['location']}");
        T::check(str_contains($site->request($prefix . '/member/dashboard', $jar)['body'], '<html lang="' . $lang), $lang . ': Oberfläche');
        foreach (['/cms-login', '/cms-register', '/cms-password-forgot'] as $path) {
            T::same($prefix . '/member/dashboard', (string) parse_url($site->request('/cms-login/sso/entra/start' . ($prefix !== '' ? '?lang=en' : ''), $jar)['location'], PHP_URL_PATH), "{$lang}: Microsoft-Anmeldung, bereits angemeldet");
            T::check(str_ends_with($site->request($prefix . $path, $jar)['location'], $prefix . '/member/dashboard') && ($prefix !== '' || !str_contains($site->request($path, $jar)['location'], '/en/')), "{$lang}: angemeldet auf {$path}");
        }
    }
});

// ── Sitemaps ──────────────────────────────────────────────────────────────────────────────────────────────────────────

$download = static fn (string $slug, array $more = []): int => $insert('downloads_items', $more + ['title' => $slug, 'slug' => $slug, 'status' => 'published', 'access_level' => 'public', 'published_at' => $old, 'created_by' => 1]);
$open = $download('datei-offen');
$download('datei-entwurf', ['status' => 'draft']);
$download('datei-noindex', ['seo_noindex' => 1]);
$download('datei-mitglieder', ['access_level' => 'member']);
$download('datei-geplant', ['published_at' => $future]);
$insert('content_translations', ['entity_type' => 'download', 'entity_id' => $open, 'locale' => 'en', 'slug' => 'file-open', 'title' => 'File', 'content_json' => '', 'status' => 'published', 'created_at' => $old, 'updated_at' => $old, 'published_at' => $old]);
$sitemap = static function () use ($site): string {
    $site->request('/sitemap.xml');

    return $site->request('/plugins.xml')['body'];
};

T::run('Sitemap: Downloads, nur öffentliche', static function () use ($site, $sitemap, $core, $open): void {
    $core('CMS\Services\SEOService::getInstance()->invalidateSavedSitemaps();');
    $xml = $sitemap();
    foreach (['/downloads<' => true, '/downloads/datei-offen<' => true, '/en/downloads/file-open<' => true, 'datei-entwurf' => false, 'datei-noindex' => false, 'datei-mitglieder' => false, 'datei-geplant' => false] as $needle => $expected) {
        T::same($expected, str_contains($xml, $needle), $needle);
    }
    preg_match_all('#<loc>([^<]*/downloads[^<]*)</loc>#', $xml, $locations);
    foreach ($locations[1] as $location) {
        T::same(200, $site->request((string) preg_replace('#^https?://[^/]+#', '', $location))['status'], $location);
    }
    $core('CMS\Services\Downloads\DownloadService::getInstance()->trash(' . $open . ', 1);');
    T::check(!str_contains($sitemap(), 'downloads'), 'Papierkorb verwirft die Sitemap, Übersicht ohne Downloads entfällt');
    $core('CMS\Services\Downloads\DownloadService::getInstance()->restore(' . $open . ', 1);');
    T::check(str_contains($sitemap(), 'datei-offen'), 'nach dem Wiederherstellen wieder enthalten');
});

T::run('Sitemap: Plugins und Module wirken sofort', static function () use ($sitemap, $core): void {
    $listed = static fn (): bool => str_contains($sitemap(), 'beispielplugin-seite');
    T::same(false, $listed(), 'vor dem Aktivieren');
    foreach (['activatePlugin' => true, 'pausePlugin' => false, 'resumePlugin' => true, 'deactivatePlugin' => false] as $method => $expected) {
        T::same('true', $core('var_export(CMS\PluginManager::instance()->' . $method . '("beispiel"));'), $method);
        T::same($expected, $listed(), $method . ': Sitemap');
    }
    $switch = static fn (string $value): string => $core('$modules = CMS\Services\CoreModuleService::getInstance(); $states = []; foreach ($modules->getKnownModuleSlugs() as $slug) { $states[$slug] = $modules->isModuleEnabled($slug); } $states["community"] = ' . $value . '; $modules->updateModuleStates($states);');
    T::check(str_contains($sitemap(), '/forum'), 'Forum in der Sitemap');
    $switch('false');
    T::check(!str_contains($sitemap(), '/forum'), 'Modul abgeschaltet: Forum nicht mehr in der Sitemap');
});

$type = $insert('content_types', ['slug' => 'rezepte', 'label' => 'Rezepte', 'settings_json' => '{"in_sitemap":true,"has_archive":true}', 'route_prefix' => 'rezepte']);
$rows = $translated = [];
for ($i = 1; $i <= 1200; $i++) {
    $rows[] = "({$type}, 'Rezept {$i}', 'rezept-{$i}', '', 'published', 1, '{$old}', '{$old}', '{$old}')";
}
$pdo->exec('INSERT INTO cms_content_entries (content_type_id, title, slug, content, status, author_id, published_at, created_at, updated_at) VALUES ' . implode(',', $rows));
$pdo->exec("INSERT INTO cms_content_translations (entity_type, entity_id, scope_id, locale, slug, title, content_json, status, created_at, updated_at)
    SELECT 'content_entry', id, {$type}, 'fr', CONCAT(slug, '-fr'), title, '', IF(id % 3, 'published', 'draft'), '{$old}', '{$old}' FROM cms_content_entries WHERE content_type_id = {$type}");

T::run('Sitemap: Sprachfassungen eigener Inhaltstypen blockweise', static function () use ($core): void {
    $result = json_decode($core('$db = CMS\Database::instance(); $count = static fn (): int => (int) $db->get_row("SHOW SESSION STATUS LIKE \'Questions\'")->Value;'
        . '$provider = CMS\Services\ContentTypes\ContentTypeRegistry::getInstance()->sitemapProviders()["rezepte"]; iterator_to_array($provider->sitemapEntries(), false); $before = $count(); $urls = []; foreach ($provider->sitemapEntries() as $e) { $urls[] = $e["url"]; } $queries = $count() - $before;'
        . '$expected = ["/rezepte"]; $t = CMS\Services\Content\Translation\TranslationRepository::getInstance(); foreach ($urls as $url) { if (preg_match("#^/rezepte/(.+)$#", $url, $m)) { $id = (int) $db->get_var("SELECT id FROM cms_content_entries WHERE slug = ?", [$m[1]]); $expected[] = $url; foreach ($t->publishedSlugs("content_entry", $id) as $l => $s) { $expected[] = "/" . $l . "/rezepte/" . ($s !== "" ? $s : $m[1]); } } }'
        . 'echo json_encode([$queries, count($urls), $urls === $expected]);'), true);
    T::check(is_array($result) && $result[0] < 40, 'Abfragen: ' . json_encode($result));
    T::same([2001, true], [$result[1] ?? 0, $result[2] ?? false], 'Adressen und Reihenfolge');
});

// ── Weiterleitungen ───────────────────────────────────────────────────────────────────────────────────────────────────

T::run('Weiterleitung: gleiche Adresse in anderer Schreibweise sperrt das Ziel nicht', static function () use ($site, $core, $insert, $pdo, $old, $text): void {
    foreach (['wkontakt', 'wcafe', 'wstrasse', 'wketteb', 'wabsolut'] as $slug) {
        $insert('pages', ['title' => $slug, 'slug' => $slug, 'content' => $text('Seite'), 'status' => 'published', 'author_id' => 1, 'published_at' => $old]);
    }
    $save = static fn (string $source, string $target, string $method = 'saveRedirect'): bool => json_decode($core('$r = CMS\Services\RedirectService::getInstance(); echo json_encode(' . ($method === 'saveRedirect'
        ? '$r->saveRedirect(["source_path" => ' . var_export($source, true) . ', "target_url" => ' . var_export($target, true) . ', "redirect_type" => "301", "is_active" => "1"])'
        : '$r->createAutomaticRedirect(' . var_export($source, true) . ', ' . var_export($target, true) . ')') . '["success"] ?? false);'), true) === true;
    foreach (['/WKontakt' => '/wkontakt', '/wcafé' => '/wcafe', '/wstraße' => '/wstrasse', '/WAbsolut' => $site->base . '/wabsolut'] as $source => $target) {
        T::same(true, $save($source, $target), $source . ' angelegt');
        $path = (string) parse_url($target, PHP_URL_PATH);
        $response = $site->request(implode('/', array_map('rawurlencode', explode('/', $source))));
        T::same([301, true], [$response['status'], str_ends_with($response['location'], $path)], $source . ' leitet weiter');
        T::same(200, $site->request($path)['status'], $path . ' bleibt erreichbar');
    }
    T::same([true, true], [$save('/wbytes', '/w%FFziel'), $save('/w%FFziel', '/wweiter')], 'ungültige Kodierung im Ziel');
    T::same([301, 301], [$site->request('/wbytes')['status'], $site->request('/w%FFziel')['status']], 'ungültige Kodierung: Regeln greifen');
    T::same([true, false], [$save('/WKetteA', '/wketteb'), $save('/WKetteB', '/wkettea')], 'Kette in anderer Schreibweise abgelehnt');
    $save('/WKetteD', '/wkettec', 'createAutomaticRedirect');
    $save('/wkettec', '/wketted', 'createAutomaticRedirect');
    T::check($pdo->query("SELECT COUNT(*) FROM cms_redirect_rules WHERE is_active = 1 AND source_path IN ('/wkettec', '/wketted')")->fetchColumn() < 2, 'automatische Regeln ohne Kreis');
    foreach (['/wkettea', '/wketteb'] as $path) {
        $response = $site->request($path);
        T::check($response['status'] === ($path === '/wketteb' ? 200 : 301), $path . ' ohne Schleife');
    }
});

$assertCleanLogs($site);
