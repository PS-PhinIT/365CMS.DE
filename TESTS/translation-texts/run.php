<?php
/**
 * Menüs, Kategorien, Schlagwörter, Hub-Sites und Einträge eigener Inhaltstypen in weiteren Sprachen (4.4.0, V44-11).
 *
 * Nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`: Wegwerf-Installation (`lib/LiveSite`), Bedienung per HTTP.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/translation-texts/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
if (!LiveSite::configured()) {
    echo LiveSite::skipNotice();
    T::finish('translation-texts');
}

$site = LiveSite::start('translationtexts');
$pdo = $site->pdo();
$site->createUser('chef', 'Chef-Passwort-123!', 'admin');
$chef = (string) $site->login('chef', 'Chef-Passwort-123!');
$json = static fn (string $text): string => (string) json_encode(['blocks' => [['id' => 'b1', 'type' => 'paragraph', 'data' => ['text' => $text]]], 'version' => '2.30'], JSON_UNESCAPED_UNICODE);
$action = static function (array $post) use ($site, $chef): array {
    $token = LiveSite::csrfToken($site->request('/admin/translations', $chef)['body'], 'action="/admin/translations"');

    return $site->request('/admin/translations', $chef, ['csrf_token' => $token] + $post);
};
$insert = static function (string $table, array $values) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));

    return (int) $pdo->lastInsertId();
};
$term = static function (string $type, int $id, string $locale) use ($pdo): array {
    $statement = $pdo->prepare('SELECT title, slug, excerpt FROM cms_content_translations WHERE entity_type = ? AND entity_id = ? AND locale = ?');
    $statement->execute([$type, $id, $locale]);

    return array_map('strval', $statement->fetch(PDO::FETCH_ASSOC) ?: []);
};
$canonical = static fn (string $body): string => preg_match('/<link rel="canonical" href="([^"]+)"/', $body, $match) === 1 ? (string) parse_url($match[1], PHP_URL_PATH) : '';
/** @return array<string, string> Linktext => Ziel */
$links = static function (string $body): array {
    preg_match_all('/<a\b[^>]*href="([^"]*)"[^>]*>(.*?)<\/a>/s', $body, $match, PREG_SET_ORDER);
    $links = [];
    foreach ($match as [, $href, $text]) {
        $links[trim(html_entity_decode(strip_tags($text)))] ??= (string) preg_replace('#^https?://[^/]+#', '', html_entity_decode($href));
    }

    return $links;
};

$action(['action' => 'save_locales', 'locales' => ['fr', 'it']]);
$kitchen = $insert('post_categories', ['name' => 'Küche', 'slug' => 'kueche', 'slug_en' => 'kitchen', 'description' => 'Alles rund ums Kochen']);
$garden = $insert('post_categories', ['name' => 'Garten', 'slug' => 'garten']);
$tag = $insert('post_tags', ['name' => 'Heißgetränke', 'slug' => 'heissgetraenke']);
$post = $insert('posts', ['title' => 'Kaffee kochen', 'title_en' => 'Making coffee', 'slug' => 'kaffee-kochen', 'slug_en' => 'making-coffee', 'content' => $json('Kaffee'), 'content_en' => $json('Coffee'), 'status' => 'published', 'author_id' => 1, 'category_id' => $kitchen, 'published_at' => '2026-01-02 10:00:00']);
$insert('posts', ['title' => 'Beet anlegen', 'slug' => 'beet-anlegen', 'content' => $json('Beet'), 'status' => 'published', 'author_id' => 1, 'category_id' => $garden, 'published_at' => '2026-01-03 10:00:00']);
$pdo->exec("INSERT INTO cms_post_tag_rel (post_id, tag_id, sort_at) VALUES ({$post}, {$tag}, '2026-01-02 10:00:00')");
$page = $insert('pages', ['title' => 'Über uns', 'title_en' => 'About us', 'slug' => 'ueber-uns', 'slug_en' => 'about-us', 'content' => $json('Wir'), 'content_en' => $json('We'), 'status' => 'published', 'author_id' => 1]);
$insert('pages', ['title' => 'Nur deutsch', 'slug' => 'nur-deutsch', 'content' => $json('Text'), 'status' => 'published', 'author_id' => 1]);
$action(['action' => 'save', 'type' => 'post', 'id' => $post, 'locale' => 'fr', 'title' => 'Préparer le café', 'slug' => 'preparer-le-cafe', 'content' => $json('Le café'), 'status' => 'published']);
$action(['action' => 'save', 'type' => 'page', 'id' => $page, 'locale' => 'fr', 'title' => 'À propos', 'slug' => 'a-propos', 'content' => $json('Nous'), 'status' => 'published']);

T::run('Begriffe speichern', static function () use ($site, $chef, $action, $term, $kitchen, $garden, $tag): void {
    $overview = $site->request('/admin/translations', $chef)['body'];
    T::check(str_contains($overview, 'Französisch: 0 von 2') && str_contains($overview, 'Englisch: 0 von 2'), 'Übersicht nennt den Stand');
    $form = $site->request('/admin/translations?action=terms&type=category&locale=fr', $chef)['body'];
    T::check(str_contains($form, 'name="terms[' . $kitchen . '][name]"') && str_contains($form, 'Alles rund ums Kochen'), 'Formular mit deutschem Text');
    $action(['action' => 'save_terms', 'type' => 'category', 'locale' => 'fr', 'terms' => [
        $kitchen => ['name' => 'Cuisine <b>x</b>', 'slug' => '', 'description' => 'Tout sur la cuisine'],
        $garden => ['name' => '', 'slug' => 'jardin', 'description' => 'ohne Namen'],
    ]]);
    T::same(['title' => 'Cuisine x', 'slug' => 'cuisine-x', 'excerpt' => 'Tout sur la cuisine'], $term('category', $kitchen, 'fr'), 'Name ohne HTML, Slug abgeleitet');
    T::same([], $term('category', $garden, 'fr'), 'ohne Namen keine Übersetzung');
    $taken = $action(['action' => 'save_terms', 'type' => 'category', 'locale' => 'fr', 'terms' => [$kitchen => ['name' => 'Cuisine', 'slug' => 'garten', 'description' => '']]]);
    T::check(str_contains($taken['body'], 'verwendet schon ein anderer Begriff') && str_contains($taken['body'], 'value="Cuisine"'), 'belegter Slug abgelehnt, Eingaben bleiben');
    $action(['action' => 'save_terms', 'type' => 'category', 'locale' => 'fr', 'terms' => [$kitchen => ['name' => 'Cuisine', 'slug' => 'cuisine', 'description' => 'Tout sur la cuisine']]]);
    $action(['action' => 'save_terms', 'type' => 'category', 'locale' => 'en', 'terms' => [$kitchen => ['name' => 'Kitchen', 'slug' => 'ignored', 'description' => 'All about cooking']]]);
    T::same(['title' => 'Kitchen', 'slug' => '', 'excerpt' => 'All about cooking'], $term('category', $kitchen, 'en'), 'englischer Slug bleibt in der Kategorie');
    $action(['action' => 'save_terms', 'type' => 'tag', 'locale' => 'fr', 'terms' => [$tag => ['name' => 'Boissons chaudes', 'slug' => '', 'description' => '']]]);
    T::same('boissons-chaudes', $term('tag', $tag, 'fr')['slug'] ?? '', 'Schlagwort');
    T::same([], $term('category', $kitchen, 'es'), 'nicht eingeschaltete Sprache');
});

T::run('Archive in der Sprache', static function () use ($site, $canonical): void {
    $fr = $site->request('/fr/category/cuisine');
    T::same([200, '/fr/category/cuisine'], [$fr['status'], $canonical($fr['body'])], 'französisches Archiv');
    T::check(str_contains($fr['body'], 'Cuisine') && str_contains($fr['body'], 'Tout sur la cuisine') && str_contains($fr['body'], 'Préparer le café'), 'Name, Beschreibung, Beitrag');
    T::check(preg_match('#hreflang="de" href="[^"]*/kategorie/kueche"#', $fr['body']) === 1 && preg_match('#hreflang="en" href="[^"]*/en/category/kitchen"#', $fr['body']) === 1 && preg_match('#hreflang="fr" href="[^"]*/fr/category/cuisine"#', $fr['body']) === 1, 'hreflang mit eigenen Slugs');
    T::check(!str_contains($fr['body'], 'hreflang="it" href='), 'Italienisch ohne Beiträge fehlt');
    $german = $site->request('/fr/category/kueche');
    T::same([301, '/fr/category/cuisine'], [$german['status'], (string) parse_url($german['location'], PHP_URL_PATH)], 'deutscher Slug leitet zur französischen Adresse');
    $old = $site->request('/fr/category/cuisine-x');
    T::same([301, '/fr/category/cuisine'], [$old['status'], (string) parse_url($old['location'], PHP_URL_PATH)], 'alter Slug leitet weiter');
    T::same(404, $site->request('/fr/category/garten')['status'], 'Archiv ohne französische Beiträge');
    T::same(404, $site->request('/category/cuisine')['status'], 'französischer Slug gilt nur auf Französisch');
    $en = $site->request('/en/category/kitchen')['body'];
    T::check(str_contains($en, 'Kitchen') && str_contains($en, 'All about cooking'), 'englischer Name');
    $de = $site->request('/category/kueche')['body'];
    T::check(str_contains($de, 'Küche') && !str_contains($de, 'Tout sur'), 'Deutsch unverändert');
    $tag = $site->request('/fr/tag/boissons-chaudes');
    T::check($tag['status'] === 200 && str_contains($tag['body'], 'Boissons chaudes'), 'Schlagwortarchiv');
    $single = $site->request('/fr/blog/preparer-le-cafe')['body'];
    T::check(str_contains($single, 'Cuisine') && str_contains($single, '/fr/category/cuisine') && str_contains($single, '/fr/tag/boissons-chaudes'), 'Beitrag nennt übersetzte Begriffe');
    T::check(str_contains($site->request('/fr/category')['body'], 'Cuisine') && str_contains($site->request('/fr/tag')['body'], 'Boissons chaudes'), 'Übersichten');
    $filter = $site->request('/fr/blog?category=kueche');
    T::same([301, '/fr/category/cuisine'], [$filter['status'], (string) parse_url($filter['location'], PHP_URL_PATH)], 'Filteradresse führt ins Archiv');
    T::check(str_contains($site->request('/fr/search?q=Cuisine')['body'], '/fr/category/cuisine'), 'Suche findet den übersetzten Namen');
    $feed = $site->request('/feed?lang=fr&category=cuisine')['body'];
    T::check(str_contains($feed, 'Préparer le café') && str_contains($feed, '– Cuisine') && str_contains($feed, 'Cuisine</category>'), 'Feed der Kategorie: ' . substr($feed, 0, 200));
});

T::run('Menüs je Sprache', static function () use ($site, $chef, $links, $pdo): void {
    $editor = $site->request('/admin/menu-editor', $chef)['body'];
    $menu = (int) $pdo->query("SELECT id FROM cms_menus WHERE location = 'primary'")->fetchColumn();
    T::check($menu > 0 && str_contains($editor, 'menu'), 'Hauptmenü im Editor');
    $form = $site->request('/admin/menu-editor?menu=' . $menu, $chef)['body'];
    T::check(str_contains($form, '"locale":"fr"') && str_contains($form, '"locale":"en"'), 'Editor kennt die Sprachen');
    $save = static fn (array $items): array => $site->request('/admin/menu-editor?menu=' . $menu, $chef, ['csrf_token' => LiveSite::csrfToken($form, 'saveItemsForm'), 'action' => 'save_items', 'menu_id' => $menu, 'items' => json_encode($items)]);
    $items = [
        ['id' => 'a', 'title' => 'Wir', 'url' => '/ueber-uns', 'i18n' => ['fr' => ['label' => 'Qui sommes-nous'], 'en' => ['label' => 'About', 'url' => ''], 'xx' => ['label' => 'x']]],
        ['id' => 'b', 'title' => 'Magazin', 'url' => '/blog'],
        ['id' => 'c', 'title' => 'Kochen', 'url' => '/category/kueche?x=1#oben'],
        ['id' => 'd', 'title' => 'Garten', 'url' => '/category/garten'],
        ['id' => 'e', 'title' => 'Rezept', 'url' => '/blog/kaffee-kochen'],
        ['id' => 'f', 'title' => 'Nur hier', 'url' => '/nur-deutsch'],
        ['id' => 'g', 'title' => 'Laden', 'url' => 'https://example.org/laden', 'i18n' => ['fr' => ['label' => 'Boutique', 'url' => 'https://example.org/fr/boutique']]],
        ['id' => 'h', 'title' => 'Plugin', 'url' => '/plugin-seite'],
        ['id' => 'i', 'title' => 'English', 'url' => '/en/about-us'],
    ];
    $save($items);
    $stored = json_decode((string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'menu_primary'")->fetchColumn(), true);
    T::same(['en' => ['label' => 'About'], 'fr' => ['label' => 'Qui sommes-nous']], $stored[0]['i18n'] ?? null, 'Texte je Sprache, unbekannte Sprache verworfen');
    $before = $pdo->query('SELECT GROUP_CONCAT(id ORDER BY id) FROM cms_menu_items')->fetchColumn();
    $form = $site->request('/admin/menu-editor?menu=' . $menu, $chef)['body'];
    T::check(str_contains($form, 'Qui sommes-nous') && $before === $pdo->query('SELECT GROUP_CONCAT(id ORDER BY id) FROM cms_menu_items')->fetchColumn(), 'Editor zeigt die Texte und schreibt den Spiegel nicht neu');
    $pick = static fn (array $all, array $names): array => array_intersect_key($all, array_flip($names));
    $de = $links($site->request('/')['body']);
    T::same(['Wir' => '/ueber-uns', 'Magazin' => '/blog', 'Kochen' => '/category/kueche?x=1#oben'], $pick($de, ['Wir', 'Magazin', 'Kochen']), 'Deutsch unverändert');
    $fr = $links($site->request('/fr')['body']);
    $wanted = ['Qui sommes-nous' => '/fr/a-propos', 'Magazin' => '/fr/blog', 'Kochen' => '/fr/category/cuisine?x=1#oben', 'Garten' => '/category/garten', 'Rezept' => '/fr/blog/preparer-le-cafe',
        'Nur hier' => '/nur-deutsch', 'Boutique' => '/fr/boutique', 'Plugin' => '/plugin-seite', 'English' => '/en/about-us'];
    T::same($wanted, array_replace($wanted, $pick($fr, array_keys($wanted)), array_fill_keys(array_diff(array_keys($wanted), array_keys($fr)), 'fehlt')), 'französische Ziele, sonst deutsches Ziel');
    $en = $links($site->request('/en')['body']);
    T::same(['/en/about-us', '/en/category/kitchen?x=1#oben', '/en/blog/making-coffee', '/nur-deutsch'], [$en['About'] ?? '', $en['Kochen'] ?? '', $en['Rezept'] ?? '', $en['Nur hier'] ?? ''], 'Englisch');
    $bad = $save([['id' => 'a', 'title' => 'Wir', 'url' => '/ueber-uns', 'i18n' => ['fr' => ['url' => 'javascript:alert(1)']]]]);
    T::check(!str_contains((string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'menu_primary'")->fetchColumn(), 'alert'), 'ungültiges Ziel abgelehnt: ' . $bad['status']);
});

T::run('Hub-Site', static function () use ($site, $chef, $action, $insert, $pdo, $canonical): void {
    $hub = $insert('site_tables', ['table_name' => 'Portal', 'table_slug' => 'portal', 'columns_json' => '[]',
        'rows_json' => json_encode([['title' => 'Erste Kachel', 'title_en' => 'First card', 'summary' => 'Kurzer Text', 'url' => '/blog'], ['title' => 'Zweite Kachel', 'summary' => 'Noch ein Text', 'url' => '/blog']]),
        'settings_json' => json_encode(['content_mode' => 'hub', 'hub_slug' => 'portal', 'hub_hero_title' => 'Unser Portal', 'hub_template' => 'general-it',
            'hub_feature_cards_json' => json_encode([['insert_after' => 1, 'title' => 'Besonders', 'text' => 'Wichtig']])], JSON_UNESCAPED_UNICODE)]);
    $before = $site->request('/fr/portal');
    T::same([200, '/portal', '/en/portal'], [$before['status'], $canonical($before['body']), $canonical($site->request('/en/portal')['body'])], 'ohne Übersetzung deutscher Canonical');
    $form = $site->request("/admin/translations?action=hub&id={$hub}&locale=fr", $chef)['body'];
    T::check(str_contains($form, 'Unser Portal') && str_contains($form, 'Zweite Kachel') && str_contains($form, 'Besonders') && str_contains($form, 'noch nicht übersetzt'), 'alle Texte im Formular');
    $action(['action' => 'save_hub', 'id' => $hub, 'locale' => 'fr', 'texts' => [sha1('Unser Portal') => 'Notre portail', sha1('Erste Kachel') => 'Première carte', sha1('Kurzer Text') => "Texte court\n\n<script>alert(1)</script>Suite", sha1('Besonders') => 'Spécial', 'fremd' => 'x']]);
    $fr = $site->request('/fr/portal')['body'];
    T::check(str_contains($fr, 'Notre portail') && str_contains($fr, 'Première carte') && str_contains($fr, 'Texte court') && str_contains($fr, 'Spécial'), 'übersetzte Texte');
    T::check(str_contains($fr, 'Zweite Kachel') && !str_contains($fr, 'alert(1)</script>Suite') && !str_contains($fr, 'First card'), 'Fehlendes auf Deutsch, kein Skript');
    T::same('/fr/portal', $canonical($fr), 'mit Übersetzung eigener Canonical');
    $pdo->exec("UPDATE cms_site_tables SET rows_json = REPLACE(rows_json, 'Erste Kachel', 'Neue Kachel') WHERE id = {$hub}");
    T::check(str_contains($site->request('/fr/portal')['body'], 'Neue Kachel'), 'geänderter Text erscheint auf Deutsch');
    T::check(str_contains($site->request('/portal')['body'], 'Unser Portal'), 'Deutsch unverändert');
});

T::run('Einträge eigener Inhaltstypen in der Übersicht', static function () use ($site, $chef, $action, $insert, $json, $pdo): void {
    $token = LiveSite::csrfToken($site->request('/admin/content-types?action=type', $chef)['body'], 'admin-content-types-page');
    $columns = array_column($pdo->query('SHOW COLUMNS FROM cms_content_types')->fetchAll(PDO::FETCH_ASSOC), 'Field');
    T::check($token !== '' && in_array('slug', $columns, true), 'Inhaltstypen vorhanden');
    $site->runPhp("require_once ABSPATH . 'includes/functions.php'; print_r(CMS\\Services\\Content\\Types\\ContentTypeRepository::getInstance()->save(0, ['key' => 'referenz', 'label' => 'Referenzen', 'singular' => 'Referenz', 'route_prefix' => 'referenzen', 'per_page' => '10', 'icon' => 'star', 'content' => '1', 'excerpt' => '1', 'archive' => '1', 'search' => '1', 'sitemap' => '1', 'is_active' => '1']));");
    $type = (int) $pdo->query("SELECT id FROM cms_content_types WHERE slug = 'referenz'")->fetchColumn();
    T::check($type > 0, 'Typ angelegt');
    $entry = $insert('content_entries', ['content_type_id' => $type, 'title' => 'Hausbau', 'slug' => 'hausbau', 'content' => $json('Haus'), 'status' => 'published', 'author_id' => 1, 'published_at' => '2026-01-02 10:00:00']);
    $list = $site->request('/admin/translations?type=content_entry', $chef)['body'];
    T::check(str_contains($list, 'Hausbau') && str_contains($list, '/admin/content-entries?action=edit&amp;id=' . $entry) && !str_contains($list, 'Kaffee kochen'), 'Eintrag in der Übersicht');
    $action(['action' => 'create', 'type' => 'content_entry', 'id' => $entry, 'locale' => 'fr']);
    $action(['action' => 'save', 'type' => 'content_entry', 'id' => $entry, 'locale' => 'fr', 'title' => 'Construction', 'slug' => 'construction', 'content' => $json('Maison'), 'status' => 'published']);
    T::check(str_contains($site->request('/fr/referenzen/construction')['body'], 'Construction'), 'öffentlich unter eigener Adresse');
    $pdo->prepare('UPDATE cms_content_entries SET content = ? WHERE id = ?')->execute([$json('Neu'), $entry]);
    T::check(str_contains($site->request('/admin/translations?type=content_entry&status=outdated', $chef)['body'], 'Hausbau'), 'veraltet nach Änderung');
    $action(['action' => 'mark_current', 'type' => 'content_entry', 'id' => $entry, 'locale' => 'fr']);
    T::check(!str_contains($site->request('/admin/translations?type=content_entry&status=outdated', $chef)['body'], 'Hausbau'), 'als aktuell markiert');
});

T::run('Austausch und Löschen', static function () use ($site, $term, $kitchen, $tag, $pdo): void {
    $out = json_decode($site->runPhp(<<<'PHP'
        require_once ABSPATH . 'includes/functions.php';
        $provider = new CMS\Services\Exchange\TaxonomyExchangeProvider('category');
        $record = $provider->exportBatch(new CMS\Services\ContentTypes\ExchangeFilter(), 0, 50)->records;
        $record = array_values(array_filter($record, static fn ($r) => $r['slug'] === 'kueche'))[0];
        $result = $provider->import($record, new CMS\Services\ContentTypes\ImportContext('rename', 1));
        echo json_encode([count($record['translations'] ?? []), $result->newId ?? 0]);
        PHP), true);
    T::same(2, $out[0] ?? null, 'Export nennt Englisch und Französisch');
    $copy = $term('category', (int) ($out[1] ?? 0), 'fr');
    T::check(($copy['title'] ?? '') === 'Cuisine' && ($copy['slug'] ?? '') !== 'cuisine', 'importiert, belegter Slug nicht doppelt');
    $pdo->exec("DELETE FROM cms_post_tag_rel WHERE tag_id = {$tag}");
    $site->runPhp("require_once ABSPATH . 'includes/functions.php'; require_once ABSPATH . 'admin/modules/posts/PostsModule.php'; (new PostsModule())->deleteTag({$tag});");
    T::same([0, []], [(int) $pdo->query("SELECT COUNT(*) FROM cms_post_tags WHERE id = {$tag}")->fetchColumn(), $term('tag', $tag, 'fr')], 'mit dem Schlagwort gelöscht');
});

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE|\[ERROR\]).*$/mi', $site->logs(), $lines);
T::same([], $lines[0], 'keine Fehler im Protokoll');
$site->stop();
T::finish('translation-texts');
