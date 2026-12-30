<?php
/**
 * Sprachfassungen (4.4.0, V44-02, V44-06 Nr. 4, V44-11): Tabellen `content_translations`, Spiegel der deutschen und englischen
 * Spalten, weitere Sprachen am Beispiel Französisch und Italienisch von der Einstellung bis zur Sitemap.
 *
 * Teil 1 (immer): Sprachliste und Kennungen.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation (`lib/LiveSite`), Bedienung per HTTP.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/translations/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\SitemapService;

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('Sprachliste', static function (): void {
    T::same(['fr', 'it', 'pt-br'], LocaleRegistry::clean(['IT', 'fr', 'de', 'en', 'xx', '../etc', 'pt-br', 'fr', 5]), 'nur bekannte weitere Sprachen, ohne Deutsch und Englisch');
    T::same(['fr', 'pt-BR'], [LocaleRegistry::languageTag('fr'), LocaleRegistry::languageTag('pt-br')], 'hreflang-Kennung');
    T::same(['de_DE', 'en_US', 'fr_FR', 'pt_BR'], array_map(LocaleRegistry::ogLocale(...), ['de', 'en', 'fr', 'pt-br']), 'og:locale');
    $sections = SitemapService::sections(['fr', 'it']);
    T::same(['pages', 'posts', 'en-pages', 'en-posts', 'fr-pages', 'fr-posts', 'it-pages', 'it-posts', 'plugins', 'images'], $sections, 'Sitemap-Abschnitte');
    T::same([true, true, false, false], array_map(SitemapService::isBundleFileName(...), ['fr-posts.xml', 'it-pages-2.xml', 'xx-posts.xml', '../fr-posts.xml']), 'Dateien des Bundles, auch abgeschalteter Sprachen');
});

if (!LiveSite::configured()) {
    echo LiveSite::skipNotice();
    T::finish('translations');
}

$site = LiveSite::start('translations');
$pdo = $site->pdo();
$site->createUser('chef', 'Chef-Passwort-123!', 'admin');
$chef = (string) $site->login('chef', 'Chef-Passwort-123!');
$text = static fn (string $text): string => (string) json_encode(['blocks' => [['id' => 'b1', 'type' => 'paragraph', 'data' => ['text' => $text]]], 'version' => '2.30'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$action = static function (array $post, ?string $jar = null) use ($site, $chef): array {
    $jar ??= $chef;
    $token = LiveSite::csrfToken($site->request('/admin/translations', $jar)['body'], 'action="/admin/translations"');

    return $site->request('/admin/translations', $jar, ['csrf_token' => $token] + $post);
};
$message = static function () use ($site, $chef): string {
    return preg_match('/<div class="alert [^>]*alert-(?:danger|success)[^>]*>(.*?)<\/main>/s', $site->request('/admin/translations', $chef)['body'] . '</main>', $match) === 1
        ? trim(substr((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($match[1]))), 0, 400)) : '';
};
$row = static function (string $type, int $id, string $locale) use ($pdo): array {
    $statement = $pdo->prepare('SELECT * FROM cms_content_translations WHERE entity_type = ? AND entity_id = ? AND locale = ?');
    $statement->execute([$type, $id, $locale]);

    return $statement->fetch(PDO::FETCH_ASSOC) ?: [];
};
$head = static function (string $path) use ($site): array {
    $response = $site->request($path);
    $find = static function (string $pattern) use ($response): string {
        return preg_match($pattern, $response['body'], $match) === 1 ? html_entity_decode($match[1]) : '';
    };
    preg_match_all('/<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"/', $response['body'], $alternates);

    return [
        'status' => $response['status'],
        'lang' => $find('/<html lang="([^"]*)"/'),
        'title' => trim($find('/<title>([^<]*)<\/title>/')),
        'description' => $find('/<meta name="description" content="([^"]*)"/'),
        'canonical' => $find('/<link rel="canonical" href="([^"]*)"/'),
        'og_title' => $find('/<meta property="og:title" content="([^"]*)"/'),
        'og_locale' => $find('/<meta property="og:locale" content="([^"]*)"/'),
        'alternates' => array_combine($alternates[1], $alternates[2]),
        'body' => $response['body'],
    ];
};

$insert = static function (string $table, array $values) use ($pdo): int {
    $values += ['status' => 'published', 'author_id' => 1, 'published_at' => '2026-03-01 08:00:00', 'created_at' => '2026-03-01 08:00:00', 'updated_at' => '2026-03-01 08:00:00'];
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));

    return (int) $pdo->lastInsertId();
};
$post = $insert('posts', ['title' => 'Kaffee kochen', 'slug' => 'kaffee-kochen', 'content' => $text('Deutscher Kaffeetext'), 'excerpt' => 'Deutscher Kurztext',
    'title_en' => 'Making coffee', 'slug_en' => 'making-coffee', 'content_en' => $text('English coffee text'), 'meta_title' => 'Deutscher Metatitel', 'meta_description' => 'Deutsche Metabeschreibung']);
$pdo->prepare("INSERT INTO cms_seo_meta (content_type, content_id, canonical_url, og_title) VALUES ('post', ?, 'https://partner.example/kaffee', 'Deutscher OG-Titel')")->execute([$post]);
$onlyGerman = $insert('posts', ['title' => 'Nur auf Deutsch', 'slug' => 'nur-deutsch', 'content' => $text('Kein anderer Text')]);
$page = $insert('pages', ['title' => 'Über die Firma', 'slug' => 'firma', 'content' => $text('Deutscher Firmentext')]);

T::run('Sprachen einschalten', static function () use ($site, $chef, $action, $message, $insert, $pdo): void {
    $blocked = $insert('pages', ['title' => 'Belegt', 'slug' => 'fr', 'content' => '']);
    $action(['action' => 'save_locales', 'locales' => ['fr', 'it']]);
    $shown = $message();
    T::check(str_contains($shown, 'liegt schon die Seite „Belegt“'), 'Seite unter /fr verhindert die Sprache: ' . $shown);
    $pdo->exec("DELETE FROM cms_pages WHERE id = {$blocked}");
    T::same(404, $site->request('/fr/blog')['status'], '/fr vorher unbekannt');
    $action(['action' => 'save_locales', 'locales' => ['fr', 'it', 'xx', 'en'], 'fallback' => ['post' => 'quatsch']]);
    T::same('["fr","it"]', $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'content_additional_locales'")->fetchColumn(), 'nur bekannte Sprachen gespeichert');
    $list = $site->request('/admin/translations', $chef)['body'];
    T::check(str_contains($list, '<th>FR</th>') && str_contains($list, '<th>IT</th>'), 'Spalten FR und IT in der Übersicht');
    $home = $site->request('/fr');
    T::same(200, $home['status'], 'Startseite unter /fr');
    T::check(str_contains($home['body'], '<html lang="fr">'), 'lang="fr"');
});

T::run('Fehlende Fassung: 404, auf Wunsch Weiterleitung', static function () use ($site, $action): void {
    T::same([404, 404], [$site->request('/fr/kaffee-kochen')['status'], $site->request('/fr/firma')['status']], 'ohne Übersetzung 404');
    T::same(404, $site->request('/fr/blog/kaffee-kochen')['status'], 'Beitrag ohne Übersetzung 404');
    $action(['action' => 'save_locales', 'locales' => ['fr', 'it'], 'fallback' => ['post' => 'redirect', 'page' => 'redirect']]);
    $response = $site->request('/fr/firma');
    T::same([302, '/firma'], [$response['status'], (string) parse_url($response['location'], PHP_URL_PATH)], 'Seite: vorübergehend zur deutschen Fassung');
    $response = $site->request('/fr/blog/kaffee-kochen');
    T::same(302, $response['status'], 'Beitrag: vorübergehend zur deutschen Fassung');
    T::same(404, $site->request('/fr/gibt-es-nicht')['status'], 'Unbekanntes bleibt 404');
    $action(['action' => 'save_locales', 'locales' => ['fr', 'it'], 'fallback' => ['post' => 'not_found', 'page' => 'not_found']]);
});

T::run('Übersetzung anlegen, bearbeiten, veröffentlichen', static function () use ($site, $chef, $action, $message, $row, $text, $post, $page): void {
    $action(['action' => 'create', 'type' => 'post', 'id' => $post, 'locale' => 'fr']);
    $draft = $row('post', $post, 'fr');
    T::same(['Kaffee kochen', 'draft', 'copy'], [$draft['title'] ?? '', $draft['status'] ?? '', $draft['method'] ?? ''], 'Entwurf mit deutschem Text');
    T::check(!str_contains((string) ($draft['content_json'] ?? ''), '"b1"'), 'Kopie ohne Block-Kennungen');
    T::same(404, $site->request('/fr/blog/kaffee-kochen')['status'], 'Entwurf ist nicht öffentlich');
    $form = $site->request("/admin/translations?action=edit&type=post&id={$post}&locale=fr", $chef);
    T::check($form['status'] === 200 && str_contains($form['body'], 'id="translationForm"') && str_contains($form['body'], 'Deutscher Kaffeetext'), 'Editor mit deutscher Vorlage');

    $rejected = $action(['action' => 'save', 'type' => 'post', 'id' => $post, 'locale' => 'fr', 'title' => 'Préparer', 'content' => '', 'status' => 'published']);
    T::check(str_contains($rejected['body'], 'fehlt der übersetzte Inhalt') && str_contains($rejected['body'], 'Préparer'), 'ohne Inhalt nicht veröffentlichbar, Eingaben bleiben');
    $action(['action' => 'save', 'type' => 'post', 'id' => $post, 'locale' => 'fr', 'title' => 'Préparer le café <script>', 'slug' => '', 'excerpt' => '',
        'content' => $text('Texte français <script>alert(1)</script>sur le café'), 'status' => 'published', 'meta' => ['meta_title' => 'Métatitre français', 'og_title' => 'Titre OG']]);
    $saved = $row('post', $post, 'fr');
    T::same(['published', 'preparer-le-cafe'], [$saved['status'] ?? '', $saved['slug'] ?? ''], 'veröffentlicht mit Slug aus dem Titel');
    T::check(!str_contains((string) $saved['content_json'], '<script>') && !str_contains((string) $saved['title'], '<script>'), 'Inhalt bereinigt');
    $action(['action' => 'save', 'type' => 'post', 'id' => $post, 'locale' => 'it', 'title' => 'Preparare il caffè', 'excerpt' => 'Riassunto italiano', 'content' => $text('Testo italiano sul caffè'), 'status' => 'published']);
    $action(['action' => 'save', 'type' => 'page', 'id' => $page, 'locale' => 'fr', 'title' => 'À propos de la société', 'slug' => 'societe', 'content' => $text('Texte de la société'), 'status' => 'published']);
    T::same(['published', 'published'], [$row('post', $post, 'it')['status'] ?? '', $row('page', $page, 'fr')['status'] ?? ''], 'Italienisch und Seite gespeichert');
});

$urls = [];
T::run('Ausgabe je Sprache, SEO und hreflang', static function () use ($head, $site, $pdo, &$urls): void {
    $de = $head('/blog/kaffee-kochen');
    $en = $head('/en/blog/making-coffee');
    $fr = $head('/fr/blog/preparer-le-cafe');
    $it = $head('/it/blog/preparare-il-caffe');
    T::same([200, 200, 200, 200], [$de['status'], $en['status'], $fr['status'], $it['status']], 'vier Sprachfassungen erreichbar');
    T::check(str_contains($fr['body'], 'Texte français') && !str_contains($fr['body'], 'Deutscher Kaffeetext'), 'französischer Text');
    T::check(str_contains($it['body'], 'Testo italiano') && $it['lang'] === 'it', 'italienischer Text');
    T::check(!str_contains($fr['body'], 'Deutscher Kurztext'), 'kein deutscher Kurztext auf der französischen Seite');
    T::check(str_contains($de['title'], 'Deutscher Metatitel') && str_contains($fr['title'], 'Métatitre français'), 'Titel je Sprache');
    T::check(!str_contains($en['title'], 'Deutscher') && str_contains($en['title'], 'Making coffee'), 'englischer Titel nicht aus deutschen Metadaten: ' . $en['title']);
    T::same('Deutsche Metabeschreibung', $de['description'], 'deutsche Beschreibung unverändert');
    T::check($en['description'] !== '' && !str_contains($en['description'], 'Deutsche') && !str_contains($fr['description'], 'Deutsch'), 'Beschreibungen aus dem übersetzten Text: ' . $en['description'] . ' | ' . $fr['description']);
    T::same(['Deutscher OG-Titel', 'Titre OG'], [$de['og_title'], $fr['og_title']], 'og:title je Sprache');
    T::same('https://partner.example/kaffee', $de['canonical'], 'manueller Canonical der deutschen Fassung');
    T::check(str_ends_with($en['canonical'], '/en/blog/making-coffee') && str_ends_with($fr['canonical'], '/fr/blog/preparer-le-cafe'), 'er gilt nicht für andere Sprachen');
    T::same(['de_DE', 'en_US', 'fr_FR', 'it_IT'], [$de['og_locale'], $en['og_locale'], $fr['og_locale'], $it['og_locale']], 'og:locale');
    $expected = ['de', 'en', 'fr', 'it', 'x-default'];
    foreach ([$de, $en, $fr, $it] as $variant) {
        T::same($expected, array_keys($variant['alternates']), 'hreflang vollständig unter ' . $variant['lang']);
        T::same($de['alternates'], $variant['alternates'], 'hreflang gegenseitig gleich');
    }
    foreach ($de['alternates'] as $locale => $url) {
        T::same(200, $site->request((string) parse_url($url, PHP_URL_PATH))['status'], "hreflang-Ziel {$locale} erreichbar");
    }
    $urls = $de['alternates'];
    $page = $head('/fr/societe');
    T::same([200, ['de', 'fr', 'x-default']], [$page['status'], array_keys($page['alternates'])], 'Seite: nur vorhandene Sprachen');
    T::check(str_contains($page['body'], 'Texte de la société'), 'Seitentext');
});

T::run('Listen, Suche, Feed', static function () use ($site): void {
    $blog = $site->request('/fr/blog')['body'];
    T::check(str_contains($blog, 'Préparer le café') && str_contains($blog, '/fr/blog/preparer-le-cafe') && !str_contains($blog, 'Nur auf Deutsch'), '/fr/blog zeigt nur Übersetztes');
    T::check(str_contains($site->request('/')['body'], 'Kaffee kochen') || str_contains($site->request('/blog')['body'], 'Kaffee kochen'), 'deutsche Liste unverändert');
    $search = $site->request('/fr/search?q=' . rawurlencode('français'))['body'];
    T::check(str_contains($search, '/fr/blog/preparer-le-cafe'), 'Suche findet den französischen Text');
    T::check(!str_contains($site->request('/it/search?q=' . rawurlencode('français'))['body'], 'Préparer'), 'nicht in der italienischen Suche');
    T::check(str_contains($site->request('/fr/search?q=' . rawurlencode('société'))['body'], '/fr/societe'), 'Suche findet die Seite');
    $feed = $site->request('/feed?lang=fr')['body'];
    T::check(str_contains($feed, 'Préparer le café') && !str_contains($feed, 'Nur auf Deutsch'), 'Feed ?lang=fr');
});

T::run('Sitemap: dieselbe Bedingung wie hreflang', static function () use ($site, &$urls, $post, $pdo): void {
    $index = $site->request('/sitemap.xml')['body'];
    T::check(str_contains($index, 'fr-posts.xml') && str_contains($index, 'it-posts.xml') && str_contains($index, 'fr-pages.xml'), 'Index nennt die Sprachen');
    T::check(str_contains($site->request('/fr-posts.xml')['body'], $urls['fr'] ?? '?') && str_contains($site->request('/it-posts.xml')['body'], $urls['it'] ?? '?'), 'Beiträge je Sprache');
    T::check(str_contains($site->request('/fr-pages.xml')['body'], '/fr/societe'), 'Seite');
    T::check(str_contains($site->request('/en-posts.xml')['body'], $urls['en'] ?? '?'), 'Englisch trotz deutschem Fremd-Canonical');
    T::check(!str_contains($site->request('/posts.xml')['body'], '/blog/kaffee-kochen<'), 'Deutsch mit Fremd-Canonical bleibt draußen');
});

T::run('Status: Quelle geändert, als aktuell markieren', static function () use ($site, $chef, $action, $row, $pdo, $post, $text): void {
    $status = static function () use ($site, $chef): string {
        preg_match_all('/<td>\s*<span class="badge [^"]*">([^<]+)<\/span>/', $site->request('/admin/translations?q=Kaffee', $chef)['body'], $match);

        return implode(',', array_map('trim', $match[1]));
    };
    T::same('Quelle,Aktuell,Aktuell,Aktuell', $status(), 'alle aktuell');
    $before = [$row('post', $post, 'fr'), $row('post', $post, 'it')];
    $pdo->prepare('UPDATE cms_posts SET content = ?, updated_at = NOW() WHERE id = ?')->execute([$text('Neuer deutscher Text'), $post]);
    T::same('Quelle,Veraltet,Veraltet,Veraltet', $status(), 'nach Änderung veraltet');
    T::same($before, [$row('post', $post, 'fr'), $row('post', $post, 'it')], 'Übersetzungen unverändert');
    $action(['action' => 'mark_current', 'type' => 'post', 'id' => $post, 'locale' => 'fr']);
    T::same('Quelle,Veraltet,Aktuell,Veraltet', $status(), 'nur Französisch als aktuell markiert');
});

T::run('Adressen: Kollision, Umbenennen, Spiegel', static function () use ($site, $chef, $action, $row, $text, $post, $onlyGerman): void {
    $taken = $action(['action' => 'save', 'type' => 'post', 'id' => $onlyGerman, 'locale' => 'fr', 'title' => 'Autre', 'slug' => 'preparer-le-cafe', 'content' => $text('x'), 'status' => 'draft']);
    T::check(str_contains($taken['body'], 'verwendet auf Französisch schon ein anderer Inhalt'), 'Slug einer anderen Übersetzung');
    $taken = $action(['action' => 'save', 'type' => 'post', 'id' => $onlyGerman, 'locale' => 'fr', 'title' => 'Autre', 'slug' => 'kaffee-kochen', 'content' => $text('x'), 'status' => 'draft']);
    T::check(str_contains($taken['body'], 'schon ein anderer Inhalt'), 'deutscher Slug eines anderen Inhalts');
    $action(['action' => 'save', 'type' => 'post', 'id' => $onlyGerman, 'locale' => 'fr', 'title' => 'Préparer le café', 'slug' => '', 'content' => $text('x'), 'status' => 'draft']);
    T::same('preparer-le-cafe-2', $row('post', $onlyGerman, 'fr')['slug'] ?? '', 'abgeleiteter Slug weicht aus');
    $action(['action' => 'save', 'type' => 'post', 'id' => $post, 'locale' => 'fr', 'title' => 'Préparer le café', 'slug' => 'bon-cafe', 'content' => $text('Texte français nouveau'), 'status' => 'published']);
    $old = $site->request('/fr/blog/preparer-le-cafe');
    T::same([301, '/fr/blog/bon-cafe'], [$old['status'], (string) parse_url($old['location'], PHP_URL_PATH)], 'alte Adresse leitet weiter');
    T::same(200, $site->request('/fr/blog/bon-cafe')['status'], 'neue Adresse');
});

T::run('Versionen und Löschen', static function () use ($site, $action, $row, $pdo, $post): void {
    $revision = (int) $pdo->query("SELECT id FROM cms_content_translation_revisions WHERE entity_id = {$post} AND locale = 'fr' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $action(['action' => 'restore', 'type' => 'post', 'id' => $post, 'locale' => 'fr', 'revision_id' => $revision]);
    T::same(['preparer-le-cafe', 'published'], [$row('post', $post, 'fr')['slug'] ?? '', $row('post', $post, 'fr')['status'] ?? ''], 'Version mit alter Adresse zurück');
    T::same(200, $site->request('/fr/blog/preparer-le-cafe')['status'], 'alte Adresse gewinnt gegen ihre Weiterleitung');
    $action(['action' => 'delete', 'type' => 'post', 'id' => $post, 'locale' => 'it']);
    T::same([], $row('post', $post, 'it'), 'Italienisch gelöscht');
    T::same(404, $site->request('/it/blog/preparare-il-caffe')['status'], 'nicht mehr öffentlich');
});

T::run('Spiegel der deutschen und englischen Spalten', static function () use ($site, $pdo, $row, $post, $page): void {
    $out = $site->runPhp("echo CMS\\Services\\Content\\Translation\\TranslationMirror::getInstance()->catchUp(), '|', CMS\\Services\\Content\\Translation\\TranslationMirror::getInstance()->catchUp();");
    T::check(preg_match('/^[1-9]\d*\|0$/', trim($out)) === 1, 'einmal nachgeholt, danach nichts mehr offen: ' . $out);
    $source = $pdo->query("SELECT title, content, title_en, slug_en FROM cms_posts WHERE id = {$post}")->fetch(PDO::FETCH_ASSOC);
    $de = $row('post', $post, 'de');
    $en = $row('post', $post, 'en');
    T::same([$source['title'], $source['content'], $source['title_en'], $source['slug_en']], [$de['title'] ?? '', $de['content_json'] ?? '', $en['title'] ?? '', $en['slug'] ?? ''], 'Spiegel gleicht den Spalten');
    T::same([], $row('page', $page, 'en'), 'kein Spiegel ohne englische Fassung');
});

T::run('Englische SEO-Angaben', static function () use ($site, $chef, $action, $head, $post): void {
    $form = $site->request("/admin/translations?action=edit&type=post&id={$post}&locale=en", $chef)['body'];
    T::check(str_contains($form, 'name="meta[meta_title]"') && !str_contains($form, 'name="title"'), 'nur SEO-Felder');
    $action(['action' => 'save', 'type' => 'post', 'id' => $post, 'locale' => 'en', 'meta' => ['meta_title' => 'English meta title', 'canonical_url' => 'javascript:alert(1)']]);
    T::check(!str_contains($head('/en/blog/making-coffee')['title'], 'English meta title'), 'ungültiger Canonical abgelehnt');
    $action(['action' => 'save', 'type' => 'post', 'id' => $post, 'locale' => 'en', 'meta' => ['meta_title' => 'English meta title', 'meta_description' => 'English description']]);
    $en = $head('/en/blog/making-coffee');
    T::same([true, 'English description'], [str_contains($en['title'], 'English meta title'), $en['description']], 'gepflegte englische Angaben');
});

T::run('Rechte', static function () use ($site, $row, $text, $post, $onlyGerman): void {
    $site->createUser('redaktion', 'Redaktion-Passwort-123!', 'editor');
    $site->grant('editor', 'manage_translations', false);
    $jar = (string) $site->login('redaktion', 'Redaktion-Passwort-123!');
    $token = LiveSite::csrfToken($site->request('/member', $jar)['body']);
    $before = $row('post', $post, 'fr');
    $site->request('/admin/translations', $jar, ['csrf_token' => $token, 'action' => 'save', 'type' => 'post', 'id' => $post, 'locale' => 'fr', 'title' => 'Piraté', 'content' => $text('y'), 'status' => 'published']);
    T::same($before, $row('post', $post, 'fr'), 'ohne Zugang zur Übersetzungsverwaltung unverändert');
    // Dienst ohne Freigaberecht (niemand angemeldet): Veröffentlichtes bleibt, Neues wird Entwurf.
    $input = var_export(['title' => 'Bozza', 'slug' => '', 'excerpt' => '', 'content' => $text('z'), 'status' => 'published', 'meta' => []], true);
    $save = static fn (int $id, string $locale): array => (array) json_decode($site->runPhp("echo json_encode(CMS\\Services\\Content\\Translation\\TranslationEditorService::getInstance()->save('post', {$id}, '{$locale}', {$input}, 99999));"), true);
    T::same(false, $save($post, 'fr')['success'] ?? null, 'veröffentlichte Fassung ohne Freigaberecht unveränderbar');
    T::check(str_contains((string) ($save($post, 'en')['error'] ?? ''), 'Freigaberecht'), 'englische SEO-Angaben eines veröffentlichten Beitrags ebenso');
    T::same($before, $row('post', $post, 'fr'), 'Fassung unverändert');
    T::same([true, 'draft'], [$save($onlyGerman, 'it')['success'] ?? null, $row('post', $onlyGerman, 'it')['status'] ?? ''], 'Veröffentlichen ohne Recht bleibt Entwurf');
});

T::run('Austausch, Medien, Papierkorb, Abschalten', static function () use ($site, $pdo, $row, $action, $post, $text): void {
    $out = $site->runPhp(<<<'PHP'
        require_once ABSPATH . 'includes/functions.php';
        $provider = new CMS\Services\Exchange\ContentRowExchangeProvider('post');
        $records = $provider->exportBatch(new CMS\Services\ContentTypes\ExchangeFilter(), 0, 50)->records;
        $record = array_values(array_filter($records, static fn ($r) => $r['slug'] === 'kaffee-kochen'))[0];
        $context = new CMS\Services\ContentTypes\ImportContext('rename', 1);
        $result = $provider->import($record, $context);
        echo json_encode([count($record['translations'] ?? []), $result->status, $result->newId ?? 0, array_keys($record)]);
        PHP);
    $decoded = json_decode($out, true);
    T::check(is_array($decoded) && $decoded[0] === 2, 'Export nennt Englisch (SEO) und Französisch: ' . substr($out, 0, 300));
    $copy = (int) ($decoded[2] ?? 0);
    T::check($copy > 0 && ($row('post', $copy, 'fr')['slug'] ?? '') !== $row('post', $post, 'fr')['slug'], 'belegte Adresse wird nicht doppelt vergeben');
    T::check(($row('post', $copy, 'fr')['title'] ?? '') === ($row('post', $post, 'fr')['title'] ?? '?'), 'Fassung importiert');

    $site->runPhp("CMS\\Services\\FeatureHooks\\TranslationHooks::register(); CMS\\Hooks::doAction('post_deleted', {$copy});");
    T::same([], $row('post', $copy, 'fr'), 'endgültig gelöscht: Fassungen weg');
    $action(['action' => 'save_locales', 'locales' => ['it']]);
    T::same(404, $site->request('/fr/blog/preparer-le-cafe')['status'], 'abgeschaltete Sprache nicht mehr erreichbar');
    T::check($row('post', $post, 'fr') !== [], 'Übersetzung bleibt gespeichert');
    T::check(!str_contains($site->request('/sitemap.xml')['body'], 'fr-posts.xml'), 'nicht mehr in der Sitemap');
});

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE|\[ERROR\]).*$/mi', $site->logs(), $lines);
T::same([], $lines[0], 'keine Fehler im Protokoll');
$site->stop();
T::finish('translations');
