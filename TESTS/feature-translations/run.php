<?php
/**
 * Eigene Felder und Sprachfassungen für Downloads und Wissensdatenbank (4.4.0, V44-01, V44-02, Welle W6).
 *
 * Teil 1 (immer): Bereiche der Wissensdatenbank verbinden und trennen.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation (`lib/LiveSite`), Bedienung per HTTP.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/feature-translations/run.php [-v]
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

use CMS\Services\Content\Translation\FeatureTranslation;

T::$verbose = in_array('-v', $argv ?? [], true);
$text = static fn (string $text): string => (string) json_encode(['blocks' => [['id' => 'b1', 'type' => 'paragraph', 'data' => ['text' => $text]]], 'version' => '2.30'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

T::run('Bereiche verbinden und trennen', static function () use ($text): void {
    $joined = FeatureTranslation::join(['content' => $text('eins'), 'content_details' => $text('zwei'), 'content_links' => '']);
    $document = json_decode($joined, true);
    T::same([2, ['content' => 1, 'content_details' => 1]], [count($document['blocks']), $document['sections']], 'ein Dokument mit Zahl der Blöcke');
    $sections = FeatureTranslation::split($joined);
    T::check(str_contains($sections['content'], 'eins') && str_contains($sections['content_details'], 'zwei') && $sections['content_links'] === '', 'Bereiche getrennt');
    $extra = json_encode(['blocks' => [...$document['blocks'], ['type' => 'paragraph', 'data' => ['text' => 'drei']]], 'sections' => $document['sections']]);
    T::check(str_contains(FeatureTranslation::split((string) $extra)['content_details'], 'drei'), 'Block ohne Zuordnung geht nicht verloren');
    T::same('', FeatureTranslation::join([]), 'ohne Text leer');
    $odd = FeatureTranslation::split('{"blocks":[{"type":"paragraph","data":{"text":"x"}}],"sections":{"content":"9","content_details":-3,"fremd":1}}');
    T::check(str_contains($odd['content'], '"x"') && !isset($odd['fremd']), 'ungültige Einteilung');
    T::same([false, true, true], [FeatureTranslation::slugAllowed('download', 'kategorie'), FeatureTranslation::slugAllowed('download', 'mein-skript'), FeatureTranslation::slugAllowed('kb_entry', 'kategorie')], 'vergebene Pfade unter /downloads');
});

if (!LiveSite::configured()) {
    echo LiveSite::skipNotice();
    T::finish('feature-translations');
}

$site = LiveSite::start('feature-translations');
$pdo = $site->pdo();
$site->createUser('chef', 'Chef-Passwort-123!', 'admin');
$chef = (string) $site->login('chef', 'Chef-Passwort-123!');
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
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));

    return (int) $pdo->lastInsertId();
};
$one = static function (string $sql, array $params = []) use ($pdo): mixed {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
};
$downloadForm = static function (int $id, array $post) use ($site, $chef): array {
    $url = '/admin/downloads?action=edit&id=' . $id;
    $token = LiveSite::csrfToken($site->request($url, $chef)['body'], 'name="section" value="general"') ?: LiveSite::csrfToken($site->request($url, $chef)['body']);

    return $site->request($url, $chef, ['csrf_token' => $token, 'action' => 'save', 'section' => 'general', 'id' => $id] + $post);
};
$kbForm = static function (int $id, array $post) use ($site, $chef): array {
    $url = '/admin/knowledgebase?section=edit&id=' . $id;

    return $site->request($url, $chef, ['csrf_token' => LiveSite::csrfToken($site->request($url, $chef)['body'], 'name="keyword"') ?: LiveSite::csrfToken($site->request($url, $chef)['body']),
        'action' => 'save_entry', 'entry_id' => $id] + $post);
};

$term = $insert('downloads_terms', ['term_type' => 'category', 'name' => 'Werkzeuge', 'slug' => 'werkzeuge']);
$download = $insert('downloads_items', ['title' => 'Prüfskript', 'slug' => 'pruefskript', 'summary' => 'Deutsche Kurzfassung', 'description' => '<p>Deutsche Beschreibung</p>', 'category_id' => $term,
    'status' => 'published', 'access_level' => 'public', 'published_at' => '2026-03-01 08:00:00', 'seo_title' => 'Deutscher SEO-Titel']);
$insert('downloads_versions', ['download_id' => $download, 'version' => '1.0', 'status' => 'current', 'current_flag' => 1, 'external_url' => 'https://example.com/pruef.zip', 'file_name' => 'pruef.zip']);
$other = $insert('downloads_items', ['title' => 'Nur auf Deutsch', 'slug' => 'nur-deutsch', 'summary' => 'Bleibt deutsch', 'status' => 'published', 'access_level' => 'public', 'published_at' => '2026-03-01 08:00:00']);
$insert('downloads_versions', ['download_id' => $other, 'version' => '1.0', 'status' => 'current', 'current_flag' => 1, 'external_url' => 'https://example.com/x.zip', 'file_name' => 'x.zip']);
$entry = $insert('kb_entries', ['title' => 'Kaffeemühle', 'keyword' => 'Kaffeemühle', 'slug' => 'kaffeemuehle', 'excerpt' => 'Deutscher Kurztext', 'tooltip_text' => 'Deutscher Tooltip',
    'content' => $text('Mahlt Bohnen'), 'content_details' => $text('Deutsche Einzelheiten'), 'is_active' => 1]);
$plain = $insert('kb_entries', ['title' => 'Wasserkocher', 'keyword' => 'Wasserkocher', 'slug' => 'wasserkocher', 'excerpt' => 'Macht Wasser heiß', 'content' => $text('Kocht'), 'is_active' => 1]);
$article = $insert('posts', ['title' => 'Frühstück', 'slug' => 'fruehstueck', 'content' => $text('Die Kaffeemühle steht bereit'), 'title_en' => 'Breakfast', 'slug_en' => 'breakfast',
    'content_en' => $text('The Kaffeemühle is ready'), 'status' => 'published', 'author_id' => 1, 'published_at' => '2026-03-01 08:00:00']);
$action(['action' => 'save_locales', 'locales' => ['fr']]);
$pdo->exec("INSERT INTO cms_kb_settings (setting_key, setting_value) VALUES ('enable_autolink', '1') ON DUPLICATE KEY UPDATE setting_value = '1'");

T::run('Eigene Felder', static function () use ($site, $chef, $one, $downloadForm, $kbForm, $download, $entry, $text): void {
    $admin = static function (array $post) use ($site, $chef): array {
        $form = $site->request('/admin/custom-fields?action=group', $chef)['body'];

        return $site->request('/admin/custom-fields', $chef, ['csrf_token' => LiveSite::csrfToken($form, 'name="name"') ?: LiveSite::csrfToken($form, 'admin-custom-fields-page')] + $post);
    };
    $admin(['action' => 'save_group', 'id' => '0', 'name' => 'Pflege', 'targets' => ['download', 'kb_entry', 'user'], 'display' => 'after_content', 'is_active' => '1']);
    T::same('["download","kb_entry"]', $one("SELECT target_types_json FROM cms_custom_field_groups WHERE name = 'Pflege'"), 'Downloads und Wissensdatenbank wählbar');
    $group = (string) $one("SELECT id FROM cms_custom_field_groups WHERE name = 'Pflege'");
    $common = ['action' => 'save_field', 'id' => '0', 'group_id' => $group, 'is_public' => '1', 'is_exportable' => '1', 'is_active' => '1', 'is_searchable' => '1', 'type' => 'text'];
    $admin(['name' => 'Ansprechpartner', 'key' => 'ansprechpartner', 'required' => '1'] + $common);
    $admin(['name' => 'Bild der Verpackung', 'key' => 'verpackung', 'type' => 'image'] + $common);

    foreach (["/admin/downloads?action=edit&id={$download}", "/admin/knowledgebase?section=edit&id={$entry}"] as $url) {
        T::check(str_contains($site->request($url, $chef)['body'], 'name="custom_fields[ansprechpartner]"'), 'Feld im Formular: ' . strtok($url, '?'));
    }
    $general = ['title' => 'Prüfskript', 'slug' => 'pruefskript', 'summary' => 'Deutsche Kurzfassung', 'description' => '<p>Deutsche Beschreibung</p>', 'status' => 'published', 'category_id' => (string) $one('SELECT category_id FROM cms_downloads_items WHERE id = ?', [$download]), 'custom_fields_present' => '1'];
    $downloadForm($download, ['custom_fields' => ['ansprechpartner' => ''], 'summary' => 'Noch nicht gespeichert'] + $general);
    $form = $site->request("/admin/downloads?action=edit&id={$download}", $chef)['body'];
    T::check(str_contains($form, 'Ansprechpartner') && str_contains($form, 'Noch nicht gespeichert'), 'Pflichtfeld fehlt: Eingaben bleiben im Formular');
    T::same('Deutsche Kurzfassung', $one('SELECT summary FROM cms_downloads_items WHERE id = ?', [$download]), 'nicht gespeichert');
    $downloadForm($download, ['custom_fields' => ['ansprechpartner' => 'Team <Bohne>', 'verpackung' => '/uploads/tuete.jpg']] + $general);
    T::check(str_contains((string) $one('SELECT custom_fields_json FROM cms_downloads_items WHERE id = ?', [$download]), 'Team <Bohne>'), 'Download gespeichert');
    $page = $site->request('/downloads/pruefskript')['body'];
    T::check(str_contains($page, 'Team &lt;Bohne&gt;') && !str_contains($page, 'Team <Bohne>'), 'Ausgabe auf der Download-Seite');
    $site->pdo()->exec("UPDATE cms_downloads_items SET access_level = 'logged_in' WHERE id = {$download}");
    $page = $site->request('/downloads/pruefskript')['body'];
    T::check(str_contains($page, 'Deutsche Beschreibung') && !str_contains($page, 'Team &lt;Bohne&gt;') && !str_contains($page, 'tuete.jpg'), 'gesperrter Download: keine eigenen Felder');
    $site->pdo()->exec("UPDATE cms_downloads_items SET access_level = 'public' WHERE id = {$download}");

    $values = ['title' => 'Kaffeemühle', 'keyword' => 'Kaffeemühle', 'slug' => 'kaffeemuehle', 'excerpt' => 'Deutscher Kurztext', 'tooltip_text' => 'Deutscher Tooltip', 'content' => $text('Mahlt Bohnen'),
        'content_details' => $text('Deutsche Einzelheiten'), 'is_active' => '1', 'is_whole_word' => '1', 'priority' => '100', 'max_links_per_page' => '1', 'custom_fields_present' => '1'];
    $kbForm($entry, ['custom_fields' => ['ansprechpartner' => '']] + $values);
    T::check(str_contains($site->request("/admin/knowledgebase?section=edit&id={$entry}", $chef)['body'], 'Ansprechpartner') && $one('SELECT custom_fields_json FROM cms_kb_entries WHERE id = ?', [$entry]) === null, 'Pflichtfeld auch in der Wissensdatenbank');
    $kbForm($entry, ['custom_fields_json' => '{"version":1,"values":{"ansprechpartner":"Eingeschleust"}}'] + array_diff_key($values, ['custom_fields_present' => 1]));
    T::same(null, $one('SELECT custom_fields_json FROM cms_kb_entries WHERE id = ?', [$entry]), 'JSON aus der Anfrage wird nicht übernommen');
    $kbForm($entry, ['custom_fields' => ['ansprechpartner' => 'Röstmeisterei', 'verpackung' => '/uploads/tuete.jpg']] + $values);
    T::check(str_contains($site->request('/kb/kaffeemuehle')['body'], 'Röstmeisterei'), 'Ausgabe auf der Seite des Eintrags');
    $documents = $site->runPhp("require_once ABSPATH . 'includes/functions.php'; echo json_encode((new CMS\\Services\\Knowledgebase\\KnowledgebaseContentProvider())->documents('de', 0, 50), JSON_UNESCAPED_UNICODE);");
    T::check(str_contains($documents, 'Röstmeisterei'), 'Feldwert im Suchindex: ' . substr($documents, 0, 300));
});

T::run('Fassungen anlegen und veröffentlichen', static function () use ($site, $chef, $action, $row, $text, $download, $entry, $plain): void {
    $list = $site->request('/admin/translations', $chef)['body'];
    T::check(str_contains($list, 'Prüfskript') && str_contains($list, 'Kaffeemühle') && str_contains($list, "/admin/knowledgebase?section=edit&amp;id={$entry}"), 'beide Bereiche in der Übersicht');
    foreach (['type=download', 'type=kb_entry&search=mühle', 'type=kb_entry&locale=en&status=missing'] as $query) {
        T::same(200, $site->request('/admin/translations?' . str_replace('ü', '%C3%BC', $query), $chef)['status'], 'Filter ' . $query);
    }
    $action(['action' => 'create', 'type' => 'download', 'id' => $download, 'locale' => 'en']);
    $draft = $row('download', $download, 'en');
    T::same(['Prüfskript', 'draft', 'Deutscher SEO-Titel'], [$draft['title'] ?? '', $draft['status'] ?? '', json_decode((string) ($draft['meta_json'] ?? ''), true)['meta_title'] ?? ''], 'englischer Entwurf mit deutschem Text');
    $form = $site->request("/admin/translations?action=edit&type=download&id={$download}&locale=en", $chef);
    T::check($form['status'] === 200 && str_contains($form['body'], 'name="content"') && str_contains($form['body'], 'Deutsche Beschreibung') && !str_contains($form['body'], 'meta[canonical_url]'), 'Editor für Downloads');
    $refused = $action(['action' => 'save', 'type' => 'download', 'id' => $download, 'locale' => 'en', 'title' => 'Check script', 'slug' => 'kategorie', 'content' => $text('x'), 'status' => 'published']);
    T::check(str_contains($refused['body'], 'braucht das CMS selbst'), 'vergebener Slug abgelehnt');
    $action(['action' => 'save', 'type' => 'download', 'id' => $download, 'locale' => 'en', 'title' => 'Check script', 'slug' => '', 'excerpt' => 'English summary', 'content' => $text('English description <script>alert(1)</script>'),
        'status' => 'published', 'meta' => ['meta_title' => 'English SEO title', 'canonical_url' => 'https://evil.example/']]);
    $saved = $row('download', $download, 'en');
    T::same(['published', 'check-script'], [$saved['status'] ?? '', $saved['slug'] ?? ''], 'Download auf Englisch veröffentlicht');
    T::check(!str_contains((string) $saved['content_json'], '<script>') && !str_contains((string) $saved['meta_json'], 'evil'), 'Inhalt und Angaben bereinigt');

    $form = $site->request("/admin/translations?action=edit&type=kb_entry&id={$entry}&locale=en", $chef);
    T::check(str_contains($form['body'], 'name="section_content_details"') && str_contains($form['body'], 'name="meta[tooltip_text]"') && str_contains($form['body'], 'Deutsche Einzelheiten'), 'Editor je Bereich');
    foreach (['en' => ['Coffee grinder', 'Grinds beans', 'English details', 'English tooltip'], 'fr' => ['Moulin à café', 'Moud les grains', 'Détails français', 'Infobulle']] as $locale => [$title, $content, $details, $tooltip]) {
        $action(['action' => 'save', 'type' => 'kb_entry', 'id' => $entry, 'locale' => $locale, 'title' => $title, 'slug' => '', 'excerpt' => $title . ' excerpt', 'section_content' => $text($content), 'section_content_details' => $text($details),
            'status' => 'published', 'meta' => ['tooltip_text' => $tooltip . ' <b>x</b>']]);
    }
    $saved = $row('kb_entry', $entry, 'fr');
    T::same(['published', 'moulin-a-cafe', ['content' => 1, 'content_details' => 1]], [$saved['status'] ?? '', $saved['slug'] ?? '', json_decode((string) $saved['content_json'], true)['sections'] ?? []], 'Eintrag auf Französisch mit Bereichen');
    $form = $site->request("/admin/translations?action=edit&type=kb_entry&id={$entry}&locale=fr", $chef)['body'];
    T::check(str_contains($form, 'Moud les grains') && str_contains($form, 'Détails français'), 'Bereiche wieder im Editor');
    $empty = $action(['action' => 'save', 'type' => 'kb_entry', 'id' => $plain, 'locale' => 'fr', 'title' => 'Bouilloire', 'section_content' => '', 'status' => 'published']);
    T::check(str_contains($empty['body'], 'fehlt der übersetzte Inhalt') && str_contains($empty['body'], 'Bouilloire'), 'ohne Inhalt nicht veröffentlichbar');
});

T::run('Downloads je Sprache', static function () use ($site, $head): void {
    $english = $head('/en/downloads/check-script');
    T::same([200, 'en'], [$english['status'], $english['lang']], 'englische Seite');
    T::check(str_starts_with($english['title'], 'English SEO title') && str_ends_with($english['canonical'], '/en/downloads/check-script'), 'Titel und Canonical: ' . $english['title'] . ' ' . $english['canonical']);
    T::same(['de', 'en', 'x-default'], array_keys($english['alternates']), 'hreflang');
    T::check(str_contains($english['body'], 'English description') && !str_contains($english['body'], 'Deutsche Beschreibung') && str_contains($english['body'], 'Check script') && str_contains($english['body'], 'Team &lt;Bohne&gt;'), 'Texte');
    T::check(preg_match('~/download/pruefskript\b~', $english['body']) === 1, 'Datei behält die deutsche Kennung');
    $follow = static fn (string $path): array => [($r = $site->request($path))['status'], (string) parse_url((string) $r['location'], PHP_URL_PATH)];
    T::same([301, '/en/downloads/check-script'], $follow('/en/downloads/pruefskript'), 'deutscher Slug leitet weiter');
    T::same([301, '/downloads/pruefskript'], $follow('/downloads/check-script'), 'englischer Slug im Deutschen leitet weiter');
    $french = $head('/fr/downloads/pruefskript');
    T::check($french['status'] === 200 && str_contains($french['body'], 'Deutsche Beschreibung') && str_ends_with($french['canonical'], $french['canonical'] !== '' ? '/downloads/pruefskript' : '') && !str_contains($french['canonical'], '/fr/'), 'ohne Fassung deutscher Text mit deutschem Canonical: ' . $french['canonical']);
    $list = $site->request('/en/downloads')['body'];
    T::check(str_contains($list, '/en/downloads/check-script') && str_contains($list, 'English summary') && str_contains($list, '/en/downloads/nur-deutsch'), 'Übersicht');
    T::check(str_contains($site->request('/en/downloads?q=Check')['body'], 'check-script'), 'Suche in der Übersicht');
    T::same(200, $site->request('/en/downloads/nur-deutsch')['status'], 'Download ohne Fassung erreichbar');
    T::same(404, $site->request('/en/downloads/gibt-es-nicht')['status'], 'unbekannter Download');
    $german = $head('/downloads/pruefskript');
    T::check(str_contains($german['body'], 'Deutsche Beschreibung') && isset($german['alternates']['en']) && str_starts_with($german['title'], 'Deutscher SEO-Titel'), 'Deutsch unverändert mit hreflang');
});

T::run('Wissensdatenbank je Sprache', static function () use ($site, $head): void {
    $french = $head('/fr/kb/moulin-a-cafe');
    T::same([200, 'fr', ['de', 'en', 'fr', 'x-default']], [$french['status'], $french['lang'], array_keys($french['alternates'])], 'französische Seite');
    T::check(str_contains($french['body'], 'Moud les grains') && str_contains($french['body'], 'Détails français') && !str_contains($french['body'], 'Mahlt Bohnen') && str_contains($french['body'], 'Röstmeisterei'), 'Bereiche und eigene Felder');
    T::check(str_ends_with($french['canonical'], '/fr/kb/moulin-a-cafe') && str_contains($french['title'], 'Moulin à café'), 'Kopfdaten');
    $follow = static fn (string $path): array => [($r = $site->request($path))['status'], (string) parse_url((string) $r['location'], PHP_URL_PATH)];
    T::same([301, '/fr/kb/moulin-a-cafe'], $follow('/fr/kb/kaffeemuehle'), 'deutscher Slug leitet weiter');
    T::same([301, '/en/kb/coffee-grinder'], $follow('/en/kb/moulin-a-cafe'), 'Slug einer anderen Sprache leitet weiter');
    T::same([301, '/kb/kaffeemuehle'], $follow('/kb/coffee-grinder'), 'englischer Slug im Deutschen leitet weiter');
    T::same(200, $site->request('/en/kb/wasserkocher')['status'], 'ohne Fassung deutscher Text');
    $list = $site->request('/fr/kb')['body'];
    T::check(str_contains($list, '/fr/kb/moulin-a-cafe') && str_contains($list, 'Moulin à café') && str_contains($list, '/fr/kb/wasserkocher'), 'Übersicht');
    T::check(str_contains($site->request('/fr/kb?q=Moulin')['body'], 'moulin-a-cafe'), 'Suche in der Übersicht');
    $links = $site->request('/en/blog/breakfast')['body'];
    T::check(str_contains($links, '/en/kb/coffee-grinder') && str_contains($links, 'data-kb-tooltip-body="English tooltip') && str_contains($links, 'knowledgebase-tooltip.js'), 'automatischer Link führt zur englischen Fassung, mit Erklärung');
    $links = $site->request('/blog/fruehstueck')['body'];
    T::check(str_contains($links, '/kb/kaffeemuehle"') && str_contains($links, 'data-kb-tooltip-body="Deutscher Tooltip'), 'im Deutschen unverändert');
    T::check(!str_contains($site->request('/')['body'], 'knowledgebase-tooltip'), 'ohne Glossar-Links weder Skript noch Stylesheet');
});

T::run('Suche, Medien, Links, Austausch', static function () use ($site, $pdo, $row, $one, $entry, $download, $plain): void {
    $index = $site->runPhp("require_once ABSPATH . 'includes/functions.php'; \$p = new CMS\\Services\\Knowledgebase\\KnowledgebaseContentProvider(); foreach (['de', 'en', 'fr'] as \$l) { foreach (\$p->documents(\$l, 0, 50) as \$d) { echo json_encode((array) \$d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), \"\\n\"; } }");
    T::check(str_contains($index, '/fr/kb/moulin-a-cafe') && str_contains($index, 'Moud les grains') && str_contains($index, '/en/kb/coffee-grinder'), 'Suchdokumente je Sprache: ' . substr($index, 0, 400));
    $usage = $site->runPhp("\$db = CMS\\Database::instance(); foreach ([['Download', {$download}], ['Knowledgebase', {$entry}]] as [\$n, \$id]) { \$c = \"CMS\\\\Services\\\\Media\\\\Usage\\\\{\$n}ReferenceExtractor\"; echo json_encode((new \$c())->load(\$id), JSON_UNESCAPED_SLASHES); }");
    T::check(substr_count($usage, 'tuete.jpg') >= 2, 'Medien aus eigenen Feldern: ' . substr($usage, 0, 300));
    $out = $site->runPhp(<<<'PHP'
        require_once ABSPATH . 'includes/functions.php';
        $provider = new CMS\Services\Knowledgebase\KnowledgebaseContentProvider();
        $record = array_values(array_filter($provider->exportBatch(new CMS\Services\ContentTypes\ExchangeFilter(), 0, 50)->records, static fn ($r) => $r['slug'] === 'kaffeemuehle'))[0];
        $record['translations'][0]['content'] = str_replace('Grinds', 'Grinds<script>x</script>', $record['translations'][0]['content'] ?? '');
        foreach ($record['translations'] as &$version) {
            $version['slug'] = $version['locale'] === 'en' ? 'kaffeemuehle' : $version['slug'];
        }
        unset($version);
        $result = $provider->import($record, new CMS\Services\ContentTypes\ImportContext('rename', 1));
        echo json_encode([count($record['translations'] ?? []), $result->status, $result->newId ?? 0]);
        PHP);
    $decoded = json_decode($out, true);
    T::same(2, $decoded[0] ?? null, 'Export nennt beide Fassungen: ' . substr($out, 0, 300));
    $copy = (int) ($decoded[2] ?? 0);
    $imported = $row('kb_entry', $copy, 'fr');
    T::check($copy > 0 && ($imported['title'] ?? '') === 'Moulin à café' && ($imported['slug'] ?? '') !== 'moulin-a-cafe', 'importiert, Adresse nicht doppelt');
    T::check(($row('kb_entry', $copy, 'en')['slug'] ?? 'x') !== 'kaffeemuehle', 'Import übernimmt keine deutsche Adresse eines anderen Eintrags');
    T::check(isset(json_decode((string) ($imported['content_json'] ?? ''), true)['sections']['content_details']) && !str_contains((string) ($row('kb_entry', $copy, 'en')['content_json'] ?? ''), '<script>'), 'Bereiche erhalten, Inhalt bereinigt');
    T::check(str_contains((string) $one('SELECT custom_fields_json FROM cms_kb_entries WHERE id = ?', [$copy]), 'Röstmeisterei'), 'eigene Felder importiert');
    $site->runPhp("require_once ABSPATH . 'includes/functions.php'; CMS\\Services\\FeatureHooks\\TranslationHooks::register(); CMS\\Hooks::doAction('cms_knowledgebase_entry_deleted', {$copy}); CMS\\Hooks::doAction('download_deleted', {$download});");
    T::same([[], []], [$row('kb_entry', $copy, 'fr'), $row('download', $download, 'en')], 'endgültig gelöscht: Fassungen weg');
});

T::run('Veraltet und Rechte', static function () use ($site, $chef, $pdo, $entry, $text, $row, $download): void {
    $status = static fn (): string => $site->request('/admin/translations?type=kb_entry&status=outdated', $chef)['body'];
    T::check(!str_contains($status(), "id={$entry}&amp;locale=fr"), 'zunächst aktuell');
    $pdo->prepare('UPDATE cms_kb_entries SET content = ? WHERE id = ?')->execute([$text('Mahlt jetzt feiner'), $entry]);
    T::check(str_contains($status(), 'Kaffeemühle'), 'nach Änderung veraltet');
    $site->createUser('redaktion', 'Redaktion-Passwort-123!', 'editor');
    $site->grant('editor', 'manage_translations', true);
    $input = var_export(['title' => 'x', 'slug' => '', 'excerpt' => '', 'content' => $text('z'), 'status' => 'published', 'meta' => []], true);
    $before = $row('kb_entry', $entry, 'fr');
    $result = (array) json_decode($site->runPhp("echo json_encode(CMS\\Services\\Content\\Translation\\TranslationEditorService::getInstance()->save('kb_entry', {$entry}, 'fr', {$input}, 99999));"), true);
    T::same([false, $before], [$result['success'] ?? null, $row('kb_entry', $entry, 'fr')], 'ohne Recht des Bereichs unverändert');
    $jar = (string) $site->login('redaktion', 'Redaktion-Passwort-123!');
    $list = $site->request('/admin/translations?type=kb_entry', $jar);
    T::check(!str_contains($list['body'], 'Kaffeemühle'), 'Bereich ohne Recht nicht in der Übersicht');
});

T::run('Ungültige Eingaben werden genannt (V44-06 Nr. 17)', static function () use ($site, $pdo, $one): void {
    $out = $site->runPhp(<<<'PHP'
        require_once ABSPATH . 'includes/functions.php';
        require_once ABSPATH . 'admin/modules/seo/SeoSuiteModule.php';
        $seo = new SeoSuiteModule();
        $seo->saveAnalyticsSettings(['matomo_url' => 'https://stats.example.org/']);
        $second = $seo->saveAnalyticsSettings(['matomo_url' => 'kein link', 'ga4_id' => 'UA-1']);
        $audit = $seo->saveAuditItem(['content_type' => 'post', 'content_id' => 1, 'canonical_url' => 'quatsch', 'meta_title' => 'Überschrieben']);
        $rule = CMS\Services\RedirectService::getInstance()->saveRedirect(['source_path' => '/alt?id=5', 'target_url_manual' => '/neu', 'is_active' => '1']);
        echo json_encode([$second, $audit, $rule], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        PHP);
    [$analytics, $audit, $rule] = (array) json_decode($out, true) + [[], [], []];
    T::check(str_contains((string) ($analytics['message'] ?? ''), 'Nicht übernommen, weil ungültig: GA4-Mess-ID, Matomo-Adresse'), 'Meldung nennt die Felder: ' . substr($out, 0, 300));
    T::same('https://stats.example.org/', $one("SELECT option_value FROM cms_settings WHERE option_name = 'seo_analytics_matomo_url'"), 'bisherige Adresse bleibt');
    T::check(($audit['success'] ?? null) === false && str_contains((string) $audit['error'], 'Canonical-URL') && $one('SELECT meta_title FROM cms_posts WHERE id = 1') !== 'Überschrieben', 'SEO-Audit lehnt ab, ohne zu speichern');
    T::check(($rule['success'] ?? null) === true && str_contains((string) $rule['message'], 'Teil ab „?“') && str_contains((string) $rule['message'], '/alt.'), 'Weiterleitung nennt den entfallenen Teil');
});

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE|\[ERROR\]).*$/mi', $site->logs(), $lines);
T::same([], $lines[0], 'keine Fehler im Protokoll');
$site->stop();
T::finish('feature-translations');
