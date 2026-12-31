<?php
declare(strict_types=1);

// Teil von release-4.4.6: WordPress-Importer und Feed-Aggregator. Alle Exporte und Feeds sind hier selbst geschrieben.

T::run('Browser: Upload-Meldungen und SEO-Vorschau', static function (): void {
    $probe = trim((string) @shell_exec('node -e "try{require(\'playwright\');console.log(\'ok\')}catch(e){console.log(\'no\')}" 2>/dev/null'));
    if ($probe !== 'ok') {
        T::info('Browserteil übersprungen: node mit playwright nicht verfügbar');

        return;
    }
    $cms = dirname(__DIR__, 3) . '/CMS/';
    $out = json_decode((string) shell_exec(implode(' ', array_map('escapeshellarg', ['node', dirname(__DIR__) . '/importer-ui.cjs', $cms . 'plugins/cms-importer/assets/js/importer.js', $cms . 'assets/js/admin-seo-meta.js']))), true);
    if (!is_array($out) || isset($out['exception'])) {
        T::check(false, 'Browserlauf: ' . (string) ($out['exception'] ?? 'keine Ausgabe'));

        return;
    }
    T::same('Grenze <b>8 MB</b>', $out['json'], 'Fehlertext des Servers erscheint, als Text');
    T::check(str_contains($out['html'], 'zu groß') && str_contains($out['html'], 'Import-Ordner'), '413 des Webservers verständlich: ' . $out['html']);
    T::check(str_contains($out['local'], 'höchstens') && $out['sent'] === 0, 'zu große Datei wird nicht erst gesendet: ' . $out['local']);
    T::same(['Firma | Ende', '100 % Firma'], [$out['title'], $out['description']], 'SEO-Vorschau löst Platzhalter wie die Ausgabe auf');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());

    return;
}

$cdata = static fn (string $text): string => '<![CDATA[' . $text . ']]>';

/** Ein WXR-Eintrag; nicht genannte Felder haben unauffällige Vorgaben. */
$item = static function (array $o) use ($cdata): string {
    $o += ['type' => 'post', 'status' => 'publish', 'title' => 'T' . $o['id'], 'content' => '<p>x</p>', 'date' => '2024-03-05 10:11:12', 'name' => '', 'link' => null, 'guid' => null, 'parent' => 0, 'pw' => '', 'cats' => [], 'meta' => [], 'comments' => []];
    $link = $o['link'] ?? 'https://alt.example.test/2024/03/' . $o['name'] . '/';
    $xml = '<item><title>' . $cdata($o['title']) . '</title><link>' . htmlspecialchars($link) . '</link><dc:creator>redaktion</dc:creator>'
        . '<guid isPermaLink="false">' . htmlspecialchars($o['guid'] ?? 'https://alt.example.test/?p=' . $o['id']) . '</guid><content:encoded>' . $cdata($o['content']) . '</content:encoded>'
        . '<wp:post_id>' . $o['id'] . '</wp:post_id><wp:post_date>' . $o['date'] . '</wp:post_date><wp:post_date_gmt>' . $o['date'] . '</wp:post_date_gmt>'
        . '<wp:post_name>' . $cdata($o['name']) . '</wp:post_name><wp:status>' . $o['status'] . '</wp:status><wp:post_parent>' . $o['parent'] . '</wp:post_parent>'
        . '<wp:post_type>' . $o['type'] . '</wp:post_type><wp:post_password>' . $cdata($o['pw']) . '</wp:post_password>';
    foreach ($o['cats'] as [$domain, $nicename, $name]) {
        $xml .= '<category domain="' . $domain . '" nicename="' . $nicename . '">' . $cdata($name) . '</category>';
    }
    foreach ($o['meta'] as $key => $value) {
        $xml .= '<wp:postmeta><wp:meta_key>' . $cdata((string) $key) . '</wp:meta_key><wp:meta_value>' . $cdata($value) . '</wp:meta_value></wp:postmeta>';
    }
    foreach ($o['comments'] as $id => $text) {
        $xml .= '<wp:comment><wp:comment_id>' . $id . '</wp:comment_id><wp:comment_author>Gast</wp:comment_author><wp:comment_author_email>gast@example.test</wp:comment_author_email>'
            . '<wp:comment_date>2024-03-06 08:00:00</wp:comment_date><wp:comment_content>' . $cdata($text) . '</wp:comment_content><wp:comment_approved>1</wp:comment_approved><wp:comment_parent>0</wp:comment_parent></wp:comment>';
    }

    return $xml . "</item>\n";
};
/** @param list<array<string, mixed>> $items */
$wxr = static fn (array $items, string $base = 'https://alt.example.test'): string => str_replace(
    'https://alt.example.test',
    $base,
    '<?xml version="1.0" encoding="UTF-8" ?><rss version="2.0" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/"'
    . ' xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:wp="http://wordpress.org/export/1.2/"><channel><title>Altseite</title><link>https://alt.example.test</link><language>de-DE</language>'
    . '<wp:wxr_version>1.2</wp:wxr_version><wp:base_site_url>https://netz.example.test</wp:base_site_url><wp:base_blog_url>https://alt.example.test</wp:base_blog_url>'
    . implode('', array_map($item, $items)) . '</channel></rss>'
);

$site = LiveSite::start('audit446importer');
$pdo = $site->pdo();
$pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('active_plugins', '[\"cms-importer\"]', 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)");
$site->runPhp('\CMS\CacheManager::instance()->clear();');
$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$route = '/admin/plugins/cms-importer/cms-importer-import';
$reports = dirname(__DIR__, 3) . '/CMS/plugins/cms-importer/reports/';
$reportsBefore = glob($reports . '*') ?: [];

$nonce = static function (string $name = '_nonce') use ($site, $jar, $route): string {
    preg_match('/name="' . $name . '"\s+value="([^"]+)"/', $site->request($route, $jar)['body'], $m);

    return html_entity_decode($m[1] ?? '');
};
$ajax = static function (array $post) use ($site, $jar, $route, $nonce): array {
    $response = $site->request($route, $jar, ['_nonce' => $nonce()] + $post, ['X-Requested-With: XMLHttpRequest']);

    return ['http' => $response['status']] + (json_decode($response['body'], true) ?? ['raw' => substr($response['body'], 0, 400)]);
};
$options = ['skip_duplicates' => '1', 'import_drafts' => '1', 'import_custom_types' => '1', 'generate_report' => '1', 'convert_table_shortcodes' => '1'];
/** Vorschau und Import derselben Datei. @return array{0: array, 1: array} */
$import = static function (string $data, array $without = [], string $extension = 'xml') use ($ajax, $options): array {
    $file = (string) tempnam(sys_get_temp_dir(), 'wxr');
    file_put_contents($file, $data);
    $upload = $ajax(['cms_action' => 'cms_importer_upload_only', 'wxr_file' => new CURLFile($file, 'text/xml', 'export.' . $extension)]);
    unlink($file);
    if (empty($upload['success'])) {
        throw new RuntimeException('Upload: ' . json_encode($upload, JSON_UNESCAPED_UNICODE));
    }
    $common = ['import_file' => $upload['filename'], 'import_source' => 'uploads'] + array_diff_key($options, array_flip($without));
    $preview = $ajax(['cms_action' => 'cms_importer_preview'] + $common);
    $result = $ajax(['cms_action' => 'cms_importer_folder_import'] + $common);
    while (!empty($result['success']) && empty($result['result']['done'])) {
        $result = $ajax(['cms_action' => 'cms_importer_import_step', 'log_id' => (string) $result['result']['log_id']]);
    }

    return [$preview, $result];
};
$value = static function (string $sql, array $params = []) use ($pdo): mixed {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
};
$get = static fn (string $path): array => $site->request($path);
$content = static fn (string $slug): string => (string) $value('SELECT content FROM cms_posts WHERE slug = ?', [$slug]);
/** @return list<array<string, mixed>> */
$blocks = static fn (string $slug): array => json_decode($content($slug), true)['blocks'] ?? [];
$cleanup = static fn (string $action): string => $site->request($route, $jar, ['cms_admin_action' => $action, '_cleanup_nonce' => $nonce('_cleanup_nonce')])['body'];
$json = static fn (mixed $data): string => (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$image = 'https://bilder.example.test/';

T::run('Importer: Passwort, interne Typen und unbekannte Typen werden nie öffentlich', static function () use ($import, $wxr, $value, $get, $json): void {
    $items = [
        ['id' => 1, 'name' => 'geschuetzt', 'pw' => 'geheimwort', 'content' => '<p>PWINHALT</p>'],
        ['id' => 2, 'type' => 'page', 'name' => 'intern', 'link' => 'https://alt.example.test/intern/', 'pw' => 'geheimwort'],
        ['id' => 3, 'type' => 'flamingo_inbound', 'name' => 'anfrage', 'content' => 'erika@example.test Diagnose'],
        ['id' => 4, 'type' => 'wpcf7_contact_form', 'name' => 'kontakt'],
        ['id' => 5, 'type' => 'wp_template', 'name' => 'vorlage'],
        ['id' => 6, 'type' => 'portfolio', 'name' => 'arbeit'],
        ['id' => 7, 'type' => 'portfolio', 'name' => 'weg', 'status' => 'trash'],
        ['id' => 8, 'name' => 'offen'],
    ];
    [$preview, $result] = $import($wxr($items));
    T::same('draft', $value("SELECT status FROM cms_posts WHERE slug = 'geschuetzt'"), 'geschützter Beitrag ist Entwurf');
    T::same('draft', $value("SELECT status FROM cms_pages WHERE slug = 'intern'"), 'geschützte Seite ist Entwurf');
    T::same(404, $get('/blog/geschuetzt')['status'], 'Gast sieht ihn nicht');
    T::same('published', $value("SELECT status FROM cms_posts WHERE slug = 'offen'"), 'normaler Beitrag veröffentlicht');
    T::same(0, (int) $value("SELECT COUNT(*) FROM cms_posts WHERE slug IN ('anfrage', 'kontakt', 'vorlage', 'weg')"), 'Formulareingang, Formular, Vorlage und Papierkorb fehlen');
    T::same('draft', $value("SELECT status FROM cms_posts WHERE slug = 'arbeit'"), 'unbekannter Typ ist Entwurf');
    foreach (['Vorschau' => $preview, 'Import' => $result] as $label => $answer) {
        $notices = $answer['result']['notices'] ?? [];
        T::same(2, array_sum(array_filter($notices, static fn (string $key): bool => stripos($key, 'passwort') !== false, ARRAY_FILTER_USE_KEY)), $label . ': zwei passwortgeschützte Einträge genannt');
        T::check(str_contains($json($notices), 'flamingo_inbound') && str_contains($json($notices), 'portfolio'), $label . ': Typen genannt');
        T::check(stripos((string) ($answer['message'] ?? ''), 'passwort') !== false, $label . ': Meldung nennt es');
        T::check(!str_contains($json($answer), 'geheimwort'), $label . ': Passwort selbst nie genannt');
    }
    $report = (string) ($result['result']['meta_report'] ?? '');
    T::check($report !== '' && stripos((string) @file_get_contents($report), 'passwort') !== false, 'Bericht nennt es, auch ohne unbekannte Meta-Felder');

    [, $result] = $import($wxr([['id' => 11, 'name' => 'geschuetzt2', 'pw' => 'x'], ['id' => 12, 'type' => 'portfolio', 'name' => 'arbeit2'], ['id' => 13, 'name' => 'entwurf2', 'status' => 'draft']]), ['import_drafts']);
    T::same(3, count($result['result']['skip_reasons'] ?? []), 'ohne Entwürfe: drei verschiedene Gründe');
    T::check(stripos($json($result['result']['skip_reasons'] ?? []), 'passwort') !== false, 'eigener Grund für das Passwort');
});

T::run('Importer: Text neben Bildern, Dateilinks und iframes bleibt erhalten', static function () use ($import, $wxr, $content, $blocks, $image): void {
    $two = '<img src="' . $image . 'a.jpg"> <img src="' . $image . 'b.jpg">';
    $import($wxr([
        ['id' => 21, 'name' => 'spalten', 'content' => '<div class="wp-block-columns"><div class="wp-block-column"><p>SPALTEEINS</p><img src="' . $image . 'a.jpg"></div><div class="wp-block-column"><h3>SPALTEZWEI</h3><img src="' . $image . 'b.jpg"></div></div>'],
        ['id' => 22, 'name' => 'pdf', 'content' => '<p>FRISTENDET, Antrag <a href="https://alt.example.test/f.pdf">hier</a>, danke.</p>'],
        ['id' => 23, 'name' => 'zweibilder', 'content' => '<p>VORTEXT ' . $two . ' NACHTEXT</p>'],
        ['id' => 24, 'name' => 'rahmen', 'content' => '<p>VORRAHMEN <iframe src="https://video.example.test/e/1"></iframe> NACHRAHMEN</p><div><p>IMDIV</p><iframe src="https://video.example.test/e/2"></iframe></div>'],
        ['id' => 25, 'name' => 'galerie', 'content' => '<figure class="wp-block-gallery"><figure><img src="' . $image . 'a.jpg"><figcaption>UNTEREINS</figcaption></figure><figure><img src="' . $image . 'b.jpg"><figcaption>UNTERZWEI</figcaption></figure></figure>'],
        ['id' => 26, 'name' => 'reingalerie', 'content' => '<p>' . $two . '</p>'],
        ['id' => 27, 'name' => 'nurpdf', 'content' => '<p><a href="https://alt.example.test/f.pdf">Antrag</a></p>'],
        ['id' => 28, 'name' => 'einbild', 'content' => '<p>NEBENBILD <img src="' . $image . 'a.jpg"></p><figure><p>IMFIGURE</p><img src="' . $image . 'b.jpg"><figcaption>UNTERBILD</figcaption></figure>'],
    ]));
    foreach (['spalten' => ['SPALTEEINS', 'SPALTEZWEI', 'a.jpg', 'b.jpg'], 'pdf' => ['FRISTENDET', 'danke', 'f.pdf'], 'zweibilder' => ['VORTEXT', 'NACHTEXT', 'a.jpg', 'b.jpg'],
        'rahmen' => ['VORRAHMEN', 'NACHRAHMEN', 'IMDIV', 'e/1', 'e/2'], 'galerie' => ['UNTEREINS', 'UNTERZWEI', 'a.jpg', 'b.jpg'], 'einbild' => ['NEBENBILD', 'a.jpg', 'IMFIGURE', 'b.jpg', 'UNTERBILD']] as $slug => $needles) {
        foreach ($needles as $needle) {
            T::check(str_contains($content($slug), $needle), "{$slug}: {$needle}");
        }
    }
    T::same(['imageGallery'], array_column($blocks('reingalerie'), 'type'), 'reine Bilderfolge bleibt Galerie');
    T::same(['attaches'], array_column($blocks('nurpdf'), 'type'), 'reiner Dateilink bleibt Datei-Block');
});

T::run('Importer: klassischer Editor ergibt ganze Absätze', static function () use ($import, $wxr, $blocks, $content): void {
    $import($wxr([
        ['id' => 31, 'name' => 'klassisch', 'content' => "Das ist <strong>fett</strong> und <a href=\"https://example.test/\">verlinkt</a> hier.\nNeue Zeile.\n\nZweiter <em>Absatz</em>.\n\n<h2>Titel</h2>\nDanach.\n\n<pre>a\n\nb</pre>\n\n<ul>\n<li>eins</li>\n\n<li>zwei</li>\n</ul>"],
        ['id' => 32, 'name' => 'bloecke', 'content' => "<!-- wp:paragraph -->\n<p>Eins</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Zwei</p>\n<!-- /wp:paragraph -->"],
        ['id' => 33, 'name' => 'gemischt', 'content' => "<p>Mit p-Tag.</p>\nLoser <b>Text</b> danach.\n\nNoch einer."],
        ['id' => 34, 'name' => 'kommentar', 'content' => "Ein <!-- Notiz -->ganzer Satz.<!--more-->\n\nWeiter."],
        ['id' => 35, 'name' => 'leerraum', 'content' => 'ANFANG' . str_repeat(' ', 60000) . 'ENDE' . str_repeat("<br> \n", 40000)],
    ]));
    $list = $blocks('klassisch');
    T::same(['paragraph', 'paragraph', 'header', 'paragraph', 'code', 'list'], array_column($list, 'type'), 'Blockfolge');
    T::check(preg_match('/^Das ist <strong>fett<\/strong> und <a href="[^"]+">verlinkt<\/a> hier\.<br ?\/?>\s*Neue Zeile\.$/', (string) ($list[0]['data']['text'] ?? '')) === 1, 'ein Absatz mit Umbruch: ' . ($list[0]['data']['text'] ?? ''));
    T::same("a\n\nb", $list[4]['data']['code'] ?? null, 'Code unverändert');
    T::same(2, count($list[5]['data']['items'] ?? []), 'Liste ganz');
    T::same(['paragraph', 'paragraph'], array_column($blocks('bloecke'), 'type'), 'Block-Editor unverändert');
    T::same(['Ein ganzer Satz.', 'Weiter.'], array_map(static fn (array $block): string => (string) $block['data']['text'], $blocks('kommentar')), 'HTML-Kommentar trennt keinen Satz');
    T::check(preg_match('/ANFANG.*ENDE/s', $content('leerraum')) === 1, 'sehr viel Leerraum verschluckt keinen Text');
    T::same(['Mit p-Tag.', 'Loser <b>Text</b> danach.', 'Noch einer.'], array_map(static fn (array $block): string => (string) $block['data']['text'], $blocks('gemischt')), 'gemischter Text');
});

T::run('Importer: vorhandene englische Fassungen bleiben, private werden nicht öffentlich', static function () use ($import, $wxr, $pdo, $value, $get, $json): void {
    $en = static fn (int $id, string $slug, array $more = []): array => $more + ['id' => $id, 'name' => $slug, 'title' => 'EN ' . $slug, 'link' => 'https://alt.example.test/en/2024/03/' . $slug . '/', 'content' => '<p>AUSWP</p>'];
    $pdo->exec("INSERT INTO cms_posts (title, slug, content, status, author_id, published_at, title_en, slug_en, content_en) VALUES ('Eigener', 'eigener', '<p>E</p>', 'published', 1, NOW(), 'Mine', 'mine', '<p>MEINE</p>'), ('Leer', 'leer', '<p>L</p>', 'published', 1, NOW(), NULL, NULL, NULL)");
    $pdo->exec("INSERT INTO cms_pages (title, slug, content, status, author_id, published_at, title_en, content_en) VALUES ('Eigene', 'eigene-seite', '<p>E</p>', 'published', 1, NOW(), 'Mine', '<p>MEINE</p>')");
    $data = $wxr([
        ['id' => 41, 'name' => 'bericht'], $en(42, 'bericht-en', ['comments' => [801 => 'KOMMENTAREN']]), $en(43, 'eigener'), $en(44, 'leer'),
        $en(45, 'eigene-seite', ['type' => 'page', 'link' => 'https://alt.example.test/en/eigene-seite/']),
        ['id' => 46, 'name' => 'zubericht'], $en(47, 'zubericht-en', ['status' => 'private']),
        ['id' => 48, 'type' => 'page', 'name' => 'seite', 'link' => 'https://alt.example.test/seite/'], $en(49, 'seite', ['type' => 'page', 'status' => 'draft', 'link' => 'https://alt.example.test/en/seite/']),
        ['id' => 50, 'name' => 'mitpw'], $en(51, 'mitpw-en', ['pw' => 'x']),
    ]);
    [$preview, $result] = $import($data);
    T::check(str_contains((string) $value("SELECT content_en FROM cms_posts WHERE slug = 'eigener'"), 'MEINE'), 'eigene Übersetzung (Beitrag) bleibt');
    T::check(str_contains((string) $value("SELECT content_en FROM cms_pages WHERE slug = 'eigene-seite'"), 'MEINE'), 'eigene Übersetzung (Seite) bleibt');
    T::check(str_contains((string) $value("SELECT content_en FROM cms_posts WHERE slug = 'leer'"), 'AUSWP'), 'leere Fassung wird gefüllt');
    T::check(str_contains((string) $value("SELECT content_en FROM cms_posts WHERE slug = 'bericht'"), 'AUSWP'), 'Übersetzung aus dem Export übernommen');
    T::same('', (string) $value("SELECT CONCAT(IFNULL(MAX(p.content_en), ''), (SELECT IFNULL(MAX(content_en), '') FROM cms_pages WHERE slug = 'seite')) FROM cms_posts p WHERE slug IN ('zubericht', 'mitpw')"), 'private, geschützte und Entwurfsfassung nicht übernommen');
    T::check(!str_contains($get('/en/blog/zubericht-en')['body'] . $get('/en/seite')['body'], 'AUSWP'), 'nicht öffentlich lesbar');
    T::same($preview['result']['would_import'], $result['result']['imported'], 'Vorschau zählt wie der Import');
    $reasons = [$preview['result']['skip_reasons'], $result['result']['skip_reasons']];
    ksort($reasons[0]);
    ksort($reasons[1]);
    T::same($reasons[0], $reasons[1], 'Vorschau nennt dieselben Gründe');

    $pdo->exec("UPDATE cms_posts SET content_en = '<p>NACHBEARBEITET</p>' WHERE slug = 'bericht'");
    [$preview, $result] = $import($data);
    T::same([0, 0], [$preview['result']['would_import'], $result['result']['imported']], 'zweiter Lauf importiert nichts: ' . $json($result['result']['skip_reasons'] ?? []));
    T::same('<p>NACHBEARBEITET</p>', $value("SELECT content_en FROM cms_posts WHERE slug = 'bericht'"), 'Nachbearbeitung bleibt');
    T::same(1, (int) $value("SELECT COUNT(*) FROM cms_comments WHERE content LIKE '%KOMMENTAREN%'"), 'Kommentar genau einmal');

    $pdo->exec("INSERT INTO cms_content_drafts (entity_type, entity_id, locale, status, fields_json, base_json, version, format, editors_json, created_at, updated_at) SELECT 'post', id, '', 'draft', '{\"title\":\"Wartet\"}', '{\"title\":\"Eigener\"}', 'v1', 1, '[1]', NOW(), NOW() FROM cms_posts WHERE slug = 'eigener'");
    [, $result] = $import($wxr([$en(43, 'eigener'), $en(45, 'eigene-seite', ['type' => 'page', 'link' => 'https://alt.example.test/en/eigene-seite/'])]), ['skip_duplicates']);
    T::same([1], array_values(array_filter((array) $result['result']['notices'], static fn (string $notice): bool => str_contains($notice, 'Arbeitsfassung'), ARRAY_FILTER_USE_KEY)), 'Bericht nennt den überschriebenen Inhalt mit Arbeitsfassung (4.5.0)');
    T::same('{"title":"Wartet"}', $value("SELECT fields_json FROM cms_content_drafts WHERE entity_type = 'post' AND version = 'v1'"), 'die Arbeitsfassung bleibt');
    T::check(str_contains((string) $value("SELECT content_en FROM cms_posts WHERE slug = 'eigener'"), 'AUSWP'), 'ohne „Duplikate überspringen“ ersetzt');
    T::same(1, (int) $value("SELECT COUNT(*) FROM cms_post_revisions WHERE content_en LIKE '%MEINE%'"), 'vorher Revision (Beitrag)');
    T::same(1, (int) $value("SELECT COUNT(*) FROM cms_page_revisions WHERE content_en LIKE '%MEINE%'"), 'vorher Revision (Seite)');
    T::same(['import', 'import'], [$value("SELECT source FROM cms_post_revisions WHERE content_en LIKE '%MEINE%'"), $value("SELECT source FROM cms_page_revisions WHERE content_en LIKE '%MEINE%'")], 'Quelle der Revisionen: Import (4.5.0)');
});

T::run('Importer: zweite WordPress-Website wird nicht mit der ersten verwechselt', static function () use ($import, $wxr, $value, $get, $content, $json): void {
    $table = static fn (int $id, string $name, string $cell): array => ['id' => $id, 'type' => 'tablepress_table', 'name' => $name, 'title' => $name, 'content' => (string) json_encode([['Kopf'], [$cell]]),
        'meta' => ['_tablepress_export_table_id' => '1', '_tablepress_table_options' => '{"table_head":true}']];
    $first = [$table(100, 'preise', 'TABELLEA'), ['id' => 101, 'name' => 'post-a', 'content' => '<p>[table id=1 /]</p>', 'comments' => [1 => 'KOMMENTARA']]];
    $import($wxr($first));
    $second = [$table(200, 'gehalt', 'TABELLEB'), ['id' => 101, 'name' => 'ganz-anders', 'comments' => [9 => 'KOMMENTARB9']],
        ['id' => 202, 'name' => 'post-b', 'content' => '<p>[table id=1 /]</p>', 'comments' => [1 => 'KOMMENTARB1']], ['id' => 203, 'name' => 'post-a', 'comments' => [2 => 'KOMMENTARB2']]];
    [$preview, $result] = $import($wxr($second, 'https://zweite.example.test'));
    T::same(200, $get('/blog/ganz-anders')['status'], 'Beitrag mit gleicher WordPress-ID angelegt');
    T::same('ganz-anders', $value("SELECT p.slug FROM cms_comments c JOIN cms_posts p ON p.id = c.post_id WHERE c.content LIKE '%KOMMENTARB9%'"), 'Kommentar am richtigen Beitrag');
    T::same('post-b', $value("SELECT p.slug FROM cms_comments c JOIN cms_posts p ON p.id = c.post_id WHERE c.content LIKE '%KOMMENTARB1%'"), 'Kommentar mit gleicher ID angelegt');
    T::same(0, (int) $value("SELECT COUNT(*) FROM cms_comments WHERE content LIKE '%KOMMENTARB2%'"), 'kein Kommentar unter fremdem Beitrag mit gleichem Slug');
    $tableOf = static function (string $slug) use ($content, $value): string {
        preg_match('/site-table id=\W*(\d+)/', $content($slug), $m);

        return (string) $value('SELECT rows_json FROM cms_site_tables WHERE id = ?', [(int) ($m[1] ?? 0)]);
    };
    T::check(str_contains($tableOf('post-b'), 'TABELLEB') && str_contains($tableOf('post-a'), 'TABELLEA'), 'jeder Beitrag zeigt die Tabelle seiner Website');
    T::same($preview['result']['would_import'], $result['result']['imported'], 'Vorschau zählt wie der Import');

    foreach (['https://alt.example.test' => $first, 'http://www.zweite.example.test' => $second] as $base => $items) {
        [$preview, $result] = $import($wxr($items, $base));
        T::same([0, 0], [$preview['result']['would_import'], $result['result']['imported']], $base . ': zweiter Lauf legt nichts an ' . $json($result['result']['skip_reasons'] ?? []));
    }
});

T::run('Importer: eigene Domain je Sprache ist dieselbe Website', static function () use ($import, $wxr, $value, $json): void {
    $items = [
        ['id' => 251, 'name' => 'domain', 'title' => 'Domain', 'link' => 'https://deutsch.example.test/domain/'],
        ['id' => 252, 'name' => 'domain', 'title' => 'Domain EN', 'link' => 'https://alt.example.test/en/domain/', 'content' => '<p>AUSWPDOMAIN</p>'],
    ];
    [, $result] = $import($wxr($items));
    T::check(str_contains((string) $value("SELECT content_en FROM cms_posts WHERE slug = 'domain'"), 'AUSWPDOMAIN'), 'englische Fassung zugeordnet ' . $json($result['result']['skip_reasons'] ?? []));
    [, $result] = $import($wxr($items));
    T::same(['Bereits per Import-Mapping vorhanden' => 2], $result['result']['skip_reasons'] ?? null, 'zweiter Lauf erkennt beide');
});

T::run('Importer: Unterseiten mit gleichem Slug, eigene Typen, Taxonomien', static function () use ($import, $wxr, $value, $json): void {
    $page = static fn (int $id, string $path, array $more = []): array => $more + ['id' => $id, 'type' => 'page', 'name' => basename($path), 'title' => 'Seite ' . $path, 'link' => 'https://alt.example.test/' . $path . '/'];
    $data = $wxr([
        $page(61, 'firma'), $page(62, 'firma/team', ['parent' => 61]), $page(63, 'jobs'), $page(64, 'jobs/team', ['parent' => 63]),
        $page(65, 'jobs/team', ['parent' => 63, 'status' => 'draft', 'title' => 'Entwurf Team', 'link' => 'https://alt.example.test/?page_id=65']),
        ['id' => 66, 'name' => 'berlin'], ['id' => 67, 'type' => 'standort', 'name' => 'berlin', 'title' => 'Standort Berlin', 'cats' => [['region', 'ost', 'Ost']]],
        ['id' => 68, 'name' => 'sprache', 'cats' => [['language', 'de', 'Deutsch'], ['serie', 'a', 'Serie A'], ['category', 'news', 'News']]],
    ]);
    [$preview, $result] = $import($data);
    T::same(['team', 'jobs-team'], [$value("SELECT slug FROM cms_pages WHERE title = 'Seite firma/team'"), $value("SELECT slug FROM cms_pages WHERE title = 'Seite jobs/team'")], 'beide Unterseiten angelegt');
    T::check($value("SELECT slug FROM cms_pages WHERE title = 'Entwurf Team'") !== false, 'dritte Seite (Entwurf) angelegt');
    T::same('standort-berlin', $value("SELECT slug FROM cms_posts WHERE title = 'Standort Berlin'"), 'eigener Typ neben Beitrag');
    T::same('News', $value("SELECT c.name FROM cms_posts p JOIN cms_post_categories c ON c.id = p.category_id WHERE p.slug = 'sprache'"), 'echte Kategorie');
    T::same(0, (int) $value("SELECT COUNT(*) FROM cms_post_categories WHERE name IN ('Deutsch', 'Serie A')"), 'keine Kategorie aus fremder Taxonomie');
    T::check(str_contains((string) @file_get_contents((string) ($result['result']['meta_report'] ?? '')), 'Serie A'), 'andere Taxonomie im Bericht');
    T::same('Ost', $value("SELECT c.name FROM cms_posts p JOIN cms_post_categories c ON c.id = p.category_id WHERE p.title = 'Standort Berlin'"), 'eigener Typ behält seine Taxonomie');
    T::same([$preview['result']['would_import'], 'jobs-team'], [$result['result']['imported'], array_column($preview['result']['items'], 'target_slug', 'source_wp_id')[64] ?? null], 'Vorschau zeigt dasselbe');
    [, $result] = $import($data);
    T::same(0, $result['result']['imported'], 'zweiter Lauf legt nichts an ' . $json($result['result']['skip_reasons'] ?? []));
});

T::run('Importer: neu aufgesetztes WordPress (andere IDs, gleiche Adressen) ergibt keine Dubletten', static function () use ($import, $wxr, $value, $json): void {
    $items = static fn (int $offset): array => array_map(static fn (array $o): array => ['id' => $o['id'] + $offset] + $o, [
        ['id' => 601, 'name' => 'umzug', 'title' => 'Umzug', 'comments' => [900 + $offset => 'UMZUGKOMMENTAR' . $offset]],
        ['id' => 602, 'type' => 'page', 'name' => 'kontaktwege', 'title' => 'Wege', 'link' => 'https://alt.example.test/a/kontaktwege/'],
        ['id' => 603, 'type' => 'page', 'name' => 'kontaktwege', 'title' => 'Wege', 'link' => 'https://alt.example.test/b/kontaktwege/'],
        ['id' => 604, 'type' => 'standort', 'name' => 'umzug', 'title' => 'Umzug', 'link' => 'https://alt.example.test/standort/umzug/'],
    ]);
    $count = static fn (): array => [(int) $value("SELECT COUNT(*) FROM cms_posts WHERE title = 'Umzug'"), (int) $value("SELECT COUNT(*) FROM cms_pages WHERE title = 'Wege'")];
    $import($wxr($items(0)));
    T::same([2, 2], $count(), 'erster Import');
    foreach ([1 => 'neue IDs', 2 => 'noch einmal'] as $run => $label) {
        [$preview, $result] = $import($wxr($items(5000)));
        T::same([0, 0], [$preview['result']['would_import'], $result['result']['imported']], $label . ': nichts angelegt ' . $json($result['result']['skip_reasons'] ?? []));
        T::same([2, 2], $count(), $label . ': keine Dublette');
    }
    T::same('umzug', $value("SELECT p.slug FROM cms_comments c JOIN cms_posts p ON p.id = c.post_id WHERE c.content LIKE '%UMZUGKOMMENTAR5000%'"), 'neuer Kommentar am vorhandenen Beitrag');
});

T::run('Importer: Canonical zeigt nicht auf die alte Adresse, Bestand wird einmalig bereinigt', static function () use ($import, $wxr, $value, $get, $pdo): void {
    $import($wxr([
        ['id' => 71, 'name' => 'ohne'], ['id' => 72, 'name' => 'selbst', 'meta' => ['_yoast_wpseo_canonical' => 'https://alt.example.test/2024/03/selbst']],
        ['id' => 73, 'name' => 'fremd', 'meta' => ['rank_math_canonical_url' => 'https://original.example.test/x/']],
    ]));
    $canonical = static fn (string $slug): string => (string) $value("SELECT m.canonical_url FROM cms_seo_meta m JOIN cms_posts p ON p.id = m.content_id WHERE m.content_type = 'post' AND p.slug = ?", [$slug]);
    T::same(['', '', 'https://original.example.test/x/'], [$canonical('ohne'), $canonical('selbst'), $canonical('fremd')], 'nur der fremde Canonical bleibt');
    T::check(str_contains($get('/posts.xml')['body'], '/blog/ohne<'), 'steht in der Sitemap');

    $pdo->exec("UPDATE cms_seo_meta m JOIN cms_posts p ON p.id = m.content_id SET m.canonical_url = 'https://alt.example.test/2024/03/ohne/' WHERE m.content_type = 'post' AND p.slug = 'ohne'");
    $pdo->exec("UPDATE cms_settings SET option_value = '1' WHERE option_name = 'cms_importer_db_version'");
    // Bestand mit anderer Sortierfolge (etwa nach einem Umzug von MySQL 8): Der Vergleich darf daran nicht scheitern.
    $pdo->exec('ALTER TABLE cms_seo_meta CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
    $get('/');
    T::same('2', (string) $value("SELECT option_value FROM cms_settings WHERE option_name = 'cms_importer_db_version'"), 'Schemastand gespeichert, läuft nicht bei jedem Aufruf erneut');
    T::same(['', 'https://original.example.test/x/'], [$canonical('ohne'), $canonical('fremd')], 'Plugin-Update leert nur den selbst gesetzten Rückfall');
});

T::run('Importer: zu lange Adressen in SEO-Angaben halten den Inhalt nicht auf', static function () use ($import, $wxr, $value, $json): void {
    $long = 'https://cdn.example.test/' . str_repeat('a', 640);
    [, $result] = $import($wxr([
        ['id' => 91, 'name' => 'lang-bild', 'meta' => ['_yoast_wpseo_opengraph-image' => $long, '_yoast_wpseo_metadesc' => 'Bleibt']],
        ['id' => 92, 'type' => 'page', 'name' => 'lang-canonical', 'link' => 'https://alt.example.test/lang-canonical/', 'meta' => ['_yoast_wpseo_canonical' => $long]],
    ]));
    T::same([2, 0], [(int) ($result['result']['imported'] ?? -1), (int) ($result['result']['errors'] ?? -1)], 'beide importiert: ' . $json($result));
    T::check(str_contains($json($result), 'mehr als 500 Zeichen'), 'mit Hinweis');
    T::same('', (string) $value("SELECT COALESCE(s.og_image, '') FROM cms_seo_meta s JOIN cms_posts p ON p.id = s.content_id AND s.content_type = 'post' WHERE p.slug = 'lang-bild'"), 'Adresse bleibt leer statt gekürzt');
});

T::run('Importer: englische Seitenfassung direkt nach einem Update', static function () use ($import, $wxr, $pdo, $value, $site, $json): void {
    $pdo->exec("INSERT INTO cms_pages (title, slug, content, status, author_id, title_en, slug_en, content_en, created_at) VALUES ('Nach Update', 'nach-update', 'x', 'published', 1, 'Alt', 'nach-update', '<p>ALT</p>', NOW())");
    // Nach einem Update gilt die Marke der alten PageManager.php nicht mehr.
    $flags = glob($site->dir . '/cache/db_runtime_page_manager_*') ?: [];
    T::check($flags !== [], 'Marke der Schemaprüfung vorhanden');
    array_map('unlink', $flags);
    [, $result] = $import($wxr([['id' => 95, 'type' => 'page', 'name' => 'nach-update', 'link' => 'https://alt.example.test/en/nach-update/', 'content' => '<p>NEU</p>']]), ['skip_duplicates']);
    T::same(0, (int) ($result['result']['errors'] ?? -1), 'kein Fehler: ' . $json($result));
    T::check(str_contains((string) $value("SELECT content_en FROM cms_pages WHERE slug = 'nach-update'"), 'NEU'), 'neue Fassung gespeichert');
});

T::run('Rank Math: Platzhalter werden aufgelöst; Bereinigung setzt nur Importiertes zurück', static function () use ($import, $value, $get, $pdo, $cleanup, $site, $json): void {
    $set = $pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)');
    $option = static fn (string $name): mixed => $value('SELECT option_value FROM cms_settings WHERE option_name = ?', [$name]);
    $manual = ['seo_robots_txt_content' => "User-agent: *\nDisallow: /intern-manuell", 'seo_verification_google' => 'abc123', 'seo_analytics_matomo_code' => '<!-- M -->'];
    foreach ($manual as $name => $text) {
        $set->execute([$name, $text]);
    }
    $cleanup('cleanup_seo');
    T::same(array_values($manual), array_map($option, array_keys($manual)), 'ohne Import bleibt alles');

    $set->execute(['seo_title_separator', '~']);
    $set->execute(['seo_homepage_title', '%sitename% %page% %sep% %sitedesc%']);
    $set->execute(['seo_homepage_description', '%sitedesc% lang']);
    $site->runPhp('\CMS\CacheManager::instance()->clear();');
    $home = $get('/')['body'];
    preg_match('/<title>(.*?)<\/title>/s', $home, $title);
    T::check(!str_contains($home, '%site') && !str_contains($home, '%page%') && trim($title[1] ?? '') !== '' && !str_contains($title[1] ?? '', '~'), 'Startseite ohne Platzhalter und ohne losen Trenner: ' . ($title[1] ?? ''));

    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'seo_homepage_description'");
    [$preview, $result] = $import((string) json_encode(['general' => ['breadcrumbs' => 'on'], 'titles' => ['title_separator' => '|', 'homepage_title' => 'Neu %sitename%', 'homepage_description' => 'Beschreibung', 'knowledgegraph_name' => '%sitename%']]), [], 'json');
    T::same(true, $result['success'] ?? null, 'JSON importiert ' . $json($result['errors'] ?? ''));
    T::check(!str_contains((string) $option('seo_schema_org_name'), '%'), 'Markenname ohne Platzhalter');
    T::same(['|', 'Beschreibung'], [$option('seo_title_separator'), $option('seo_homepage_description')], 'Werte übernommen');
    $set->execute(['seo_homepage_title', 'Von Hand geändert']);
    $body = $cleanup('cleanup_seo');
    T::same(['~', false, 'Von Hand geändert'], [$option('seo_title_separator'), $option('seo_homepage_description'), $option('seo_homepage_title')], 'alter Wert zurück, Neues gelöscht, Geändertes bleibt');
    T::same(array_values($manual), array_map($option, array_keys($manual)), 'von Hand gesetzte Einstellungen bleiben');
});

T::run('Bereinigung: Sitemap und Hook auch bei „Nur Beiträge“ und „Nur Seiten“', static function () use ($get, $pdo, $cleanup, $site): void {
    array_map('unlink', glob($site->dir . '/uploads/import/*.xml') ?: []);
    $pdo->exec("INSERT INTO cms_posts (title, slug, content, status, author_id, published_at) VALUES ('H', 'handpost', 'x', 'published', 1, NOW())");
    $pdo->exec("INSERT INTO cms_pages (title, slug, content, status, author_id, published_at) VALUES ('H', 'handseite', 'x', 'published', 1, NOW())");
    $site->runPhp('\CMS\Services\SEOService::getInstance()->invalidateSavedSitemaps();');
    T::check(str_contains($get('/posts.xml')['body'], 'handpost') && str_contains($get('/pages.xml')['body'], 'handseite'), 'vorher enthalten');
    $cleanup('cleanup_posts');
    T::check(!str_contains($get('/posts.xml')['body'], 'handpost'), 'Beitrag verschwunden');
    T::check(str_contains($get('/pages.xml')['body'], 'handseite'), 'Seite noch da');
    $cleanup('cleanup_pages');
    T::check(!str_contains($get('/pages.xml')['body'], 'handseite'), 'Seite verschwunden');

    $scopes = $site->runPhp(<<<'CODE'
require_once ABSPATH . 'plugins/cms-importer/includes/class-admin.php';
\CMS\Hooks::addAction('cms_importer_content_reset', static function (string $scope = ''): void { echo '<', $scope, '>'; });
$admin = (new ReflectionClass('CMS_Importer_Admin'))->newInstanceWithoutConstructor();
foreach (['content', 'posts', 'pages', 'seo', 'tables'] as $scope) { (new ReflectionMethod($admin, 'finish_content_reset'))->invoke($admin, $scope); }
CODE);
    T::same('<content><posts><pages>', trim($scopes), 'Hook nennt den Umfang und meldet sich nur, wenn Inhalte gelöscht wurden');
});

T::run('Upload über post_max_size nennt die Grenze', static function () use ($site, $jar, $route): void {
    $limit = static fn (string $name): int => (int) ini_parse_quantity((string) ini_get($name));
    if ($limit('post_max_size') <= 0 || $limit('post_max_size') > 16 * 1048576) {
        T::info('post_max_size zu groß für diese Probe');

        return;
    }
    $file = (string) tempnam(sys_get_temp_dir(), 'gross');
    file_put_contents($file, str_repeat('x', $limit('post_max_size') + 1048576));
    $post = ['_nonce' => 'x', 'cms_action' => 'cms_importer_upload_only', 'wxr_file' => new CURLFile($file, 'text/xml', 'gross.xml')];
    $answer = $site->request($route, $jar, $post, ['X-Requested-With: XMLHttpRequest']);
    $plain = $site->request($route, $jar, $post);
    unlink($file);
    // PHP selbst meldet die beiden zu großen Anfragen beim Start; nur diese Zeilen sind erwartet.
    foreach (glob($site->dir . '/logs/*.log') ?: [] as $log) {
        file_put_contents($log, implode("\n", preg_grep('/PHP Request Startup: POST Content-Length of \d+ bytes exceeds the limit/', explode("\n", (string) file_get_contents($log)), PREG_GREP_INVERT) ?: []));
    }
    T::same(413, $answer['status'], 'Status 413');
    $error = (string) (json_decode($answer['body'], true)['error'] ?? '');
    T::check(str_contains($error, 'post_max_size') && str_contains($error, 'Import-Ordner'), 'Meldung mit Grenze und Ausweg: ' . $error);
    T::check(str_contains($plain['body'], 'post_max_size'), 'auch ohne JavaScript');
    preg_match('/data-max-upload-bytes="(\d+)"/', $site->request($route, $jar)['body'], $m);
    T::same(min(52428800, $limit('post_max_size'), $limit('upload_max_filesize')), (int) ($m[1] ?? 0), 'wirksame Grenze an der Seite');
});

T::run('Feeds: GUIDs, Artikel ohne Datum, Digest und Abo', static function () use ($site): void {
    $out = $site->runPhp(<<<'CODE'
use CMS\Services\Feed\{AggregatorRepository, AggregatorSettings, SourceFetcher, DigestMailer};
$pdo = \CMS\Database::instance()->getPdo();
AggregatorSettings::save(['aggregator_enabled' => true, 'require_consent' => false]);
$repo = AggregatorRepository::getInstance(); $feeds = \CMS\Services\FeedService::getInstance(); $fetcher = new SourceFetcher($repo); $mailer = new DigestMailer($repo);
$category = $repo->saveCategory(['name' => 'News', 'slug' => 'news', 'is_public' => true]);
$source = fn (string $n) => $repo->source($repo->saveSource(['category_id' => $category, 'name' => $n, 'feed_url' => 'https://93.184.216.34/' . $n, 'is_active' => true]));
$fetch = fn (array $s, string $items) => $fetcher->import($s, $feeds->parseFeedString('<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>F</title>' . $items . '</channel></rss>', 'https://feed.example.org/f') ?? []);
$item = fn (string $title, string $guid, ?int $date = null) => '<item><title>' . $title . '</title><guid>' . htmlspecialchars($guid) . '</guid><link>https://x.example/' . md5($guid) . '</link>' . ($date ? '<pubDate>' . date(DATE_RFC2822, $date) . '</pubDate>' : '') . '</item>';
$count = fn (array $s) => (int) $pdo->query('SELECT COUNT(*) FROM cms_feeds_items WHERE source_id = ' . (int) $s['id'])->fetchColumn();
$now = time(); $r = [];

$long = 'https://firma.example.org/' . str_repeat('a', 600);
$s = $source('lang'); $items = $item('1', $long . '1', $now - 60) . $item('2', $long . '2', $now - 50) . $item('3', 'https://k.example/dQw4', $now - 40) . $item('4', 'https://k.example/DqW4', $now - 30) . $item('5', 'müller', $now - 20) . $item('6', 'muller', $now - 10);
$fetch($s, $items); $r['guid'] = $count($s); $r['guid_wieder'] = $fetch($s, $items)['new_items'];
// Bestand aus älteren Versionen: GUID auf 255 Zeichen gekürzt gespeichert
$s = $source('bestand'); $pdo->prepare('INSERT INTO cms_feeds_items (source_id, category_id, guid, title, link, pub_date, created_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())')->execute([$s['id'], $category, substr($long, 0, 255), 'Alt', 'https://x.example/' . md5($long . '1')]);
$r['bestand_neu'] = $fetch($s, $item('Alt', $long . '1', $now - 60))['new_items'];

$s = $source('ohnedatum'); $feed = $item('Dauer', 'g1'); $fetch($s, $feed);
$pdo->exec('UPDATE cms_feeds_items SET pub_date = DATE_SUB(pub_date, INTERVAL 20 DAY), created_at = DATE_SUB(created_at, INTERVAL 20 DAY) WHERE source_id = ' . (int) $s['id']);
$r['entfernt'] = $repo->pruneItems(7); $r['ohnedatum_neu'] = $fetch($s, $feed . $item('Frisch', 'g2'))['new_items'];
$r['ohnedatum_wieder'] = $fetch($s, $item('Frisch', 'g2'))['new_items'];

// Aufbewahrung: vor Tagen erschienen, eben erst abgerufen
$pdo->exec('DELETE FROM cms_feeds_items'); $s = $source('woche'); $at = fn (int $t) => date('Y-m-d H:i:s', $t);
$add = fn (array $s, string $guid, int $pub, int $created) => $repo->insertItem(['source_id' => $s['id'], 'category_id' => (int) $s['category_id'], 'guid' => $guid, 'title' => 'T-' . $guid, 'link' => 'https://x.example/' . $guid, 'pub_date' => $at($pub), 'created_at' => $at($created)]);
$add($s, 'spaet', $now - 9 * 86400, $now - 2 * 86400); $add($s, 'alt', $now - 20 * 86400, $now - 20 * 86400);
$repo->pruneItems(7); $r['spaet'] = $pdo->query('SELECT GROUP_CONCAT(guid) FROM cms_feeds_items')->fetchColumn();

$pdo->exec('DELETE FROM cms_feeds_items'); $day = mktime(9, 0, 3, 1, 10, 2027);
$digest = $repo->saveDigest(['name' => 'D', 'email' => 'chef@example.test', 'category_ids' => [$category], 'frequency' => 1, 'is_active' => true]);
$sent = []; for ($h = 0; $h < 24 * 6; $h++) { $t = $day + $h * 3600 + [3, 0, 2, 1, 0][$h % 5] - 3; $q = $mailer->sendDue($t); if ($q['digests_sent'] + $q['digests_skipped']) { $sent[] = date('H', $t); } }
$r['uhrzeiten'] = implode(',', $sent);
$pdo->exec("UPDATE cms_feeds_digests SET last_sent_at = '" . $at($day) . "'");
for ($i = 0; $i < 25; $i++) { $add($s, 'k' . $i, $day + 3600 + $i, $day + 7200); }
$mailer->sendDue($day + 86400); $mail = fn () => (string) $pdo->query('SELECT body FROM cms_mail_queue ORDER BY id DESC LIMIT 1')->fetchColumn();
$r['mail'] = strip_tags($mail()); $r['mail_link'] = str_contains($mail(), SITE_URL . '/' . AggregatorSettings::archiveSlug() . '"');

$pdo->exec('DELETE FROM cms_feeds_digests'); $pdo->exec("INSERT INTO cms_users (username, email, password, display_name, role, status) VALUES ('abo1', 'abo1@example.test', 'x', 'A', 'member', 'active')"); $user = (int) $pdo->lastInsertId();
$slot = mktime(9, 5, 0, 1, 20, 2027); $repo->saveSubscription($user, ['source_ids' => [$s['id']], 'is_active' => true, 'last_sent_at' => $at($slot - 86400)]);
$add($s, 'abo', $slot - 200, $slot - 100); $pdo->exec('UPDATE cms_feeds_categories SET is_public = 0'); $r['abo_intern'] = $mailer->sendDue($slot)['subscriptions_sent'];
$add($s, 'abo2', $slot + 86000, $slot + 86100); $pdo->exec('UPDATE cms_feeds_categories SET is_public = 1'); $r['abo_offen'] = $mailer->sendDue($slot + 86400)['subscriptions_sent'];
echo 'ERGEBNIS', json_encode($r, JSON_UNESCAPED_UNICODE);
CODE);
    $r = json_decode(explode('ERGEBNIS', $out, 2)[1] ?? '', true);
    if (!is_array($r)) {
        T::check(false, 'Ausgabe: ' . substr($out, 0, 600));

        return;
    }
    T::same([6, 0], [$r['guid'], $r['guid_wieder']], 'lange und ähnliche GUIDs: alle gespeichert, keine doppelt');
    T::same(0, $r['bestand_neu'], 'Artikel aus älteren Versionen erscheint nicht erneut');
    T::same([1, 1, 0], [$r['entfernt'], $r['ohnedatum_neu'], $r['ohnedatum_wieder']], 'Artikel ohne Datum kommt nach der Aufbewahrung nicht als neu zurück');
    T::same('spaet', $r['spaet'], 'spät abgerufener Artikel bleibt, alter geht');
    T::same('09,09,09,09,09,09', $r['uhrzeiten'], 'täglicher Digest bleibt bei 9 Uhr');
    T::check(str_contains($r['mail'], '20 von 25'), 'gekappte E-Mail nennt beide Zahlen');
    T::same(true, $r['mail_link'], 'Verweis auf die Übersicht');
    T::same([0, 1], [$r['abo_intern'], $r['abo_offen']], 'Abo nur aus öffentlichen Bereichen');
});

array_map('unlink', array_diff(glob($reports . '*') ?: [], $reportsBefore));
$assertCleanLogs($site);
