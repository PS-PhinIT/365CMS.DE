<?php
/**
 * Broken Link Checker, Erfassung (4.5.1, V45-LINK): welche Links der Prüfer sieht und was „Ersetzen“ unberührt lässt.
 *
 * Teil 1 ohne Datenbank: HTML und Blöcke. Maßstab ist die Ausgabe der Website; Ersetzen ändert nur die Adresse selbst.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation mit Kategorien, Schlagwörtern, Profilen, Formularen,
 * Theme-Einstellungen, Hub-Vorlagen und kaputten Daten.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/link-checker-sources/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('SITE_URL', 'https://www.example.test');
define('SITE_URL_PATH', '/');
T::$verbose = in_array('-v', $argv ?? [], true);

spl_autoload_register(static function (string $class): void {
    $file = str_starts_with($class, 'CMS\\') ? ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
    if ($file !== '' && is_file($file)) {
        require $file;
    }
});

use CMS\Services\Links\LinkReplacer;
use CMS\Services\Links\LinkSources;
use CMS\Services\Links\LinkWalker;

/** @return list<string> */
function found(string $value, string $mode = LinkWalker::CONTENT): array
{
    $urls = [];
    LinkSources::walk($value, $mode, static function (string $url) use (&$urls): ?string {
        $urls[] = $url;

        return null;
    });

    return $urls;
}

/** Alles, was `/alt` heißt, durch `$new` ersetzen. */
function swap(string $value, string $new = '/neu', string $old = '/alt', string $mode = LinkWalker::CONTENT): string
{
    return LinkSources::walk($value, $mode, static fn (string $url): ?string => $url === $old ? $new : null);
}

/** @param array<string, mixed> $data */
function block(string $type, array $data, string $key = 'type'): string
{
    return (string) json_encode(['time' => 1, 'blocks' => [[$key => $type, 'data' => $data]]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

T::run('HTML: jede Schreibweise, die der Browser versteht', static function (): void {
    foreach ([
        '<a href=/x>a</a>' => ['/x'],
        '<a class=k href=/x/ target=_blank>a</a>' => ['/x/'],
        '<a class="a"href="/x">a</a>' => ['/x'],
        '<a/href="/x">a</a>' => ['/x'],
        "<a\nHREF = '/x'\n>a</a>" => ['/x'],
        '<a title="5" Monitor" href="/x">a</a>' => ['/x'],
        '<a href="/x" href="/y">a</a>' => ['/x'],
        '<a href=>a</a><a href>b</a><a href="/x">c</a>' => ['/x'],
        '<img src=/uploads/a.jpg><img alt=x src="/uploads/b.jpg"/>' => ['/uploads/a.jpg', '/uploads/b.jpg'],
        // Kein echtes href:
        '<a title="mit href=/falsch drin" href="/x">a</a>' => ['/x'],
        '<a title="mit href=\'/falsch\' drin" href="/x">a</a>' => ['/x'],
        '<a data-href="/falsch" href="/x">a</a>' => ['/x'],
        '<div title="<a href=\'/falsch\'>">x</div><a href="/x">a</a>' => ['/x'],
        '<!-- <a href="/falsch">a</a> --><a href="/x">a</a>' => ['/x'],
        '<!--><a href="/x">a</a>' => ['/x'],
        '<script>var s = \'<a href="/falsch">a</a>\';</script><a href="/x">a</a>' => ['/x'],
        '<abbr href="/falsch">a</abbr><a href="/x">a</a>' => ['/x'],
        '1 < 2 <b class="offen <a href=/x>a</a>' => ['/x'],
        '{kaputt "text":"<a href=\"/falsch\">a</a>"' => [],
    ] as $html => $expected) {
        T::same($expected, found($html), str_replace("\n", ' ', $html));
    }
    $texts = [];
    LinkWalker::walk('<a href=/x><b>Mein</b> Text</a>', static function (string $url, string $text) use (&$texts): ?string {
        $texts[] = $text;

        return null;
    });
    T::same(['Mein Text'], $texts, 'Linktext ohne Anführungszeichen am href');
});

T::run('HTML ersetzen: nur die Adresse ändert sich', static function (): void {
    foreach ([
        '<p>Ä <A Class=k HREF=/alt target=_blank>x</A>&nbsp;/alt</p>' => '<p>Ä <A Class=k HREF="/neu" target=_blank>x</A>&nbsp;/alt</p>',
        '<a class="a"href="/alt">x</a>' => '<a class="a"href="/neu">x</a>',
        "<a  href = '/alt'  >x</a>" => "<a  href = '/neu'  >x</a>",
        '<a title="mit href=/alt drin" href="/b">x</a>' => null,
        '<a title="mit href=\'/alt\' drin" href="/b">x</a>' => null,
        '<!-- <a href="/alt">x</a> --> <a href="/b">x</a>' => null,
        '<!-- <a href="/alt">x</a> --> <a href="/alt">x</a>' => '<!-- <a href="/alt">x</a> --> <a href="/neu">x</a>',
        '<script>"<a href=\"/alt\">"</script><a href="/alt">x</a>' => '<script>"<a href=\"/alt\">"</script><a href="/neu">x</a>',
        '<a title="ab" Zoll" href="/alt">x</a>' => '<a title="ab" Zoll" href="/neu">x</a>',
    ] as $html => $expected) {
        T::same($expected ?? $html, swap($html), $html);
    }
    T::same('<a href="/neu?a=1&amp;b=2&quot;">x</a>', swap('<a href=/alt>x</a>', '/neu?a=1&b=2"'), 'Sonderzeichen maskiert');

    $image = '<p><img alt="Bild" src="data:image/png;base64,' . str_repeat('QUJD', 750_000) . '"> <a href="/alt">x</a></p>';
    T::check(swap($image) === str_replace('/alt', '/neu', $image), 'eingebettetes Bild mit 3 MB bleibt erhalten');
    T::check(swap(block('paragraph', ['text' => $image])) === str_replace('/alt', '/neu', block('paragraph', ['text' => $image])), 'auch im Absatzblock');
    $long = '<a data-x=' . str_repeat('x', 2_000_000) . ' href="/alt">x</a><a href=/alt>y</a>';
    T::same(2, count(found($long)), 'sehr langes Attribut verschluckt keine Links');
});

T::run('Viele Tags ohne Ende halten das Speichern nicht auf', static function (): void {
    $started = microtime(true);
    foreach (['<a ', '<a x ', '<a href="x'] as $piece) {
        found('<a href="/vorher">x</a>' . str_repeat($piece, 20000));
    }
    T::check(microtime(true) - $started < 5.0, 'kein quadratischer Aufwand', sprintf('%.1f s', microtime(true) - $started));
    T::same(['/vorher', '/nachher'], found('<a href="/vorher">x</a> <a title="offen <a href=/nachher>x</a>'), 'ein einzelnes offenes Tag verdeckt spätere Links nicht');
});

T::run('JSON ersetzen: der Rest bleibt Byte für Byte', static function (): void {
    $raw = "{ \"time\": 1.50, \"gross\": 12345678901234567890, \"leer\": {}, \"blocks\" : [\n"
        . '  {"id":"a","type":"paragraph","data":{"text":"\u00c4 <a href=\"\/b\">x<\/a>"}},' . "\n"
        . '  {"type" :"paragraph","data":{"text":"\u00dc <a href=\"\/alt\">x<\/a>"}},' . "\n"
        . '  {"type":"button","data":{"text":"\u2028","url":"/alt"}} ] }';
    $expected = str_replace(['\"\/alt\"', '"/alt"'], ['\"\/neu\"', '"/neu"'], $raw);
    T::same($expected, swap($raw), 'Zahlen, Leerzeichen und Maskierungen bleiben stehen');
    T::same($raw, swap($raw, '/neu', '/kommt-nicht-vor'), 'ohne Treffer unverändert');
    $nested = (string) json_encode(['karten_json' => '[{"url":"/alt","n":1.0}]', 'n' => 1.0], JSON_PRESERVE_ZERO_FRACTION);
    T::same(str_replace('alt', 'neu', $nested), swap($nested, mode: LinkWalker::SETTINGS), 'JSON im JSON');
    T::same('{"0":{"href":"/neu"},"":{"href":"/neu"},"a":"x"}', swap('{"0":{"href":"/alt"},"":{"href":"/alt"},"a":"x"}'), 'Zahlen und leere Namen als Schlüssel');
});

T::run('Blöcke: Links wie in der Ausgabe', static function (): void {
    foreach ([
        'Schaltfläche mit name statt type' => [block('button', ['url' => '/x', 'text' => 'a'], 'name'), ['/x']],
        'Schaltfläche mit Leerzeichen im Typ' => [block(' button ', ['url' => '/x']), ['/x']],
        'Bildquelle sourceUrl' => [block('image', ['url' => 'https://b.example/b.jpg', 'sourceUrl' => 'https://q.example/x']), ['https://q.example/x']],
        'Bildquelle source_url' => [block('image', ['source_url' => 'https://q.example/x']), ['https://q.example/x']],
        'Bildquelle imageSource' => [block('image', ['imageSource' => 'https://q.example/x']), ['https://q.example/x']],
        'Bildquelle source' => [block('wp:image', ['source' => 'https://q.example/x']), ['https://q.example/x']],
        'nur die erste Bildquelle' => [block('image', ['source' => 'https://falsch.example/', 'sourceUrl' => 'https://q.example/x']), ['https://q.example/x']],
        'Bildquelle als Text ist kein Link' => [block('image', ['source' => 'Archiv']), []],
        'source in anderen Blöcken' => [block('quote', ['text' => 'a', 'source' => 'https://falsch.example/']), []],
        'Versionsliste' => [block('changelog', ['title' => '<a href="/t">T</a>', 'version' => '1', 'items' => ['Neu: [Text](https://a.example/x) und <a href="/falsch">a</a>', '[Weg](/falsch)']]), ['https://a.example/x', '/t']],
        'fremde Einbettung wird ein Link' => [block('embed', ['service' => 'codepen', 'source' => 'https://codepen.example/x', 'embed' => 'https://codepen.example/embed/x']), ['https://codepen.example/x']],
        'fremde Einbettung nur mit embed' => [block('embed', ['embed' => 'https://codepen.example/embed/x']), ['https://codepen.example/embed/x']],
        'Video eines bekannten Anbieters' => [block('embed', ['source' => 'https://www.youtube.com/watch?v=abcdefghijk', 'embed' => 'https://www.youtube.com/embed/abcdefghijk']), []],
        'Galerie mit urls' => [block('imageGallery', ['urls' => ['/uploads/a.jpg', 'https://b.example/b.jpg']]), ['/uploads/a.jpg']],
        'Galerie: Wiederholung in urls zählt einmal' => [block('gallery', ['images' => [['file' => ['url' => '/uploads/a.jpg'], 'caption' => '<a href="/c">c</a>'], '/uploads/s.jpg'], 'urls' => ['/uploads/a.jpg', '/uploads/s.jpg', '/uploads/b.jpg']]), ['/uploads/a.jpg', '/c', '/uploads/s.jpg', '/uploads/b.jpg']],
    ] as $label => [$json, $expected]) {
        T::same($expected, found($json), $label);
    }
    T::same([], found('{"name":"button","url":"/x"}'), '`name` ohne `data` ist kein Block');
    T::same(['/x'], found('{"name":"code","url":"/x"}', LinkWalker::SETTINGS), 'Einstellung mit dem Namen „code“ wird gelesen');
    T::same(['/s', '/k'], found('{"sections":[{"title":"A","actionLabel":"B","actionUrl":"/s"}],"cards":[{"url":"/k","imageUrl":"/falsch"}]}', LinkWalker::SETTINGS), 'actionUrl ja, imageUrl nein');
});

T::run('Quelltext bleibt unangetastet', static function (): void {
    $code = '<a href="/alt">x</a>';
    foreach ([
        block('code', ['code' => $code]),
        block('terminal', ['command' => $code, 'output' => $code]),
        block('codeTabs', ['tabs' => [['label' => $code, 'code' => $code]]]),
        block('mermaid', ['code' => $code]),
        block('apiEndpoint', ['path' => '/alt', 'requestExample' => $code, 'responseExample' => $code]),
        block(' code ', ['code' => $code]),
    ] as $json) {
        T::same([[], $json], [found($json), swap($json)], substr($json, 22, 40));
    }
    $terminal = block('terminal', ['title' => $code, 'command' => $code]);
    T::same(['/alt'], found($terminal), 'der Titel daneben zählt');
    T::same(block('terminal', ['title' => '<a href="/neu">x</a>', 'command' => $code]), swap($terminal), 'und nur er wird ersetzt');
});

T::run('Ersetzen in Blöcken, die nur vollständige Adressen ausgeben', static function (): void {
    $old = 'https://alt.example/x';
    T::same(block('changelog', ['version' => '1', 'items' => ['**Neu** [a](https://www.example.test/neu%29) `[b](/c)`']]), swap(block('changelog', ['version' => '1', 'items' => ['**Neu** [a](https://alt.example/x) `[b](/c)`']]), '/neu)', $old), 'Versionsliste');
    foreach (['image' => 'sourceUrl', 'embed' => 'source', 'linkTool' => 'link'] as $type => $key) {
        T::same(block($type, [$key => 'https://www.example.test/neu#teil']), swap(block($type, [$key => $old]), '/neu#teil', $old), $type);
    }
    T::same(block('button', ['url' => '/neu']), swap(block('button', ['url' => $old]), '/neu', $old), 'Schaltflächen nehmen auch Pfade');
    T::same(block('gallery', ['images' => [['file' => ['url' => '/uploads/n.jpg']]], 'urls' => ['/uploads/n.jpg', '/uploads/b.jpg']]),
        swap(block('gallery', ['images' => [['file' => ['url' => '/uploads/a.jpg']]], 'urls' => ['/uploads/a.jpg', '/uploads/b.jpg']]), '/uploads/n.jpg', '/uploads/a.jpg'), 'Galerie: die Wiederholung zieht mit');
});

T::run('Einfacher Text, Formulartext, neue Adresse', static function (): void {
    T::same(['https://a.example/x', 'http://b.example/y'], found('Mehr unter https://a.example/x. Oder (http://b.example/y), nicht /pfad', LinkSources::TEXT), 'ausgeschriebene Adressen');
    T::same(['/x'], found('Import <a href="/x">a</a>', LinkSources::TEXT), 'HTML aus einem Import');
    T::same(['/x', 'https://a.example/'], found('Siehe [Text](/x) und [Text](https://a.example/), nicht <a href="/falsch">a</a>', LinkSources::MARKDOWN), 'Formulartext');
    foreach (['mailto:post@example.test' => 'mailto:post@example.test', 'mailto:kaputt' => '', '/seite' => '/seite', 'www.example.test' => '', 'relativ.html' => '', 'javascript:alert(1)' => ''] as $input => $expected) {
        T::same($expected, LinkReplacer::cleanUrl($input), 'neue Adresse: ' . $input);
    }
});

if (!LiveSite::configured()) {
    echo LiveSite::skipNotice();
    T::finish('link-checker-sources');
}

$site = LiveSite::start('linksources');
$pdo = $site->pdo();
$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$json = static fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
/** Ein Durchgang ohne Zeitlimit. @return string Ausgabe bei einem Abbruch */
$round = static fn (): string => $site->runPhp("\\CMS\\Bootstrap::instance(); echo '@@', \\CMS\\Services\\Links\\LinkCheckService::getInstance()->continueRound(60.0) ? 'fertig' : 'offen';");
/** Fundstellen als „Ziel => Art Sprache“, nur Adressen mit dem Vorsatz. @return array<string, string> */
$usages = static function (string $prefix) use ($pdo): array {
    $rows = $pdo->query("SELECT SUBSTRING(t.url, " . (strlen($prefix) + 1) . "), GROUP_CONCAT(CONCAT(u.source_type, ' ', u.locale) ORDER BY u.source_type, u.locale) FROM cms_link_targets t JOIN cms_link_usages u ON u.target_id = t.id WHERE t.url LIKE '{$prefix}%' GROUP BY t.url")->fetchAll(\PDO::FETCH_KEY_PAIR);
    ksort($rows);

    return $rows;
};
$usage = static fn (string $path): array => $pdo->query("SELECT u.* FROM cms_link_usages u JOIN cms_link_targets t ON t.id = u.target_id WHERE t.url = " . $pdo->quote($path))->fetch(\PDO::FETCH_ASSOC) ?: [];
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$author = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'admin'")->fetchColumn();
$site->request('/admin/menu-editor', $admin);
$pdo->exec("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('active_theme', 'cms-default', 1)");

T::run('Kaputte Daten halten den Durchgang nicht auf', static function () use ($insert, $round, $usages, $pdo, $json): void {
    foreach (['', '{kaputt', 'a:1:{s:1:"x";i:1;}'] as $index => $settings) {
        $insert('site_tables', ['table_name' => 'Kaputt ' . $index, 'table_slug' => 'kaputt-' . $index, 'columns_json' => '[{"label":"L","type":"link"}]', 'rows_json' => $json([['L' => '/kaputt-' . $index]]), 'settings_json' => $settings]);
    }
    $insert('menu_items', ['menu_id' => 1, 'title' => 'M', 'url' => '/kaputt-menue', 'i18n_json' => $json(['viel-zu-lang-fuer-die-spalte' => ['url' => '/kaputt-kuerzel'], 'en' => ['url' => '/kaputt-en']])]);
    $output = $round();
    T::check(str_contains($output, '@@fertig'), 'Durchgang abgeschlossen', $output);
    T::same(['0' => 'site_table ', '1' => 'site_table ', '2' => 'site_table ', 'en' => 'menu_item en', 'menue' => 'menu_item '], $usages('/kaputt-'), 'kaputte Einstellungen zählen als Tabelle, ein unbekanntes Sprachkürzel fällt weg');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_link_targets WHERE kind <> 'external' AND checked_at IS NULL")->fetchColumn(), 'alle eigenen Ziele bewertet');
});

$category = $insert('post_categories', ['name' => 'Technik', 'slug' => 'technik', 'description' => 'Mehr: https://127.0.0.1/quelle-kategorie']);
$tag = $insert('post_tags', ['name' => 'PHP', 'slug' => 'php', 'description' => '<a href="/quelle-tag">x</a>']);
foreach ([['category', $category, 'en', '/quelle-kategorie-en'], ['category', $category, 'fr', '/quelle-kategorie-fr'], ['tag', $tag, 'en', '/quelle-tag-en']] as [$type, $id, $locale, $path]) {
    $insert('content_translations', ['site_id' => 1, 'entity_type' => $type, 'entity_id' => $id, 'scope_id' => 0, 'locale' => $locale, 'title' => 'T', 'excerpt' => '<a href="' . $path . '">x</a>', 'status' => 'published', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
}
$meta = static fn (int $user, string $key, string $value) => $insert('user_meta', ['user_id' => $user, 'meta_key' => $key, 'meta_value' => $value]);
$profiles = [];
foreach (['offen' => ['public', ['bio', 'website']], 'mitglieder' => ['members', ['bio', 'website']], 'ohnebio' => ['public', ['website']]] as $name => [$visibility, $fields]) {
    $profiles[$name] = $site->createUser('profil' . $name, 'Leser-Passwort-123!');
    $pdo->exec("DELETE FROM cms_user_meta WHERE user_id = {$profiles[$name]} AND meta_key IN ('privacy_settings', 'bio', 'website')");
    $meta($profiles[$name], 'privacy_settings', $json(['profile_visibility' => $visibility, 'public_profile_fields' => $fields]));
    $meta($profiles[$name], 'bio', '<p><a href="/quelle-bio-' . $name . '">x</a></p>');
    $meta($profiles[$name], 'website', 'https://127.0.0.1/quelle-web-' . $name);
}
$form = $insert('form_forms', ['form_key' => 'quelle', 'title' => 'Quelle', 'status' => 'active',
    'fields_json' => $json([['type' => 'consent', 'name' => 'c', 'privacy_url' => '/quelle-datenschutz'], ['type' => 'paragraph', 'name' => 'p', 'content' => ['de' => '[a](/quelle-absatz)', 'en' => '[a](/quelle-absatz-en)']]]),
    'settings_json' => $json(['intro' => ['de' => 'Siehe [a](/quelle-einleitung), <a href="/quelle-falsch">a</a>'], 'redirect_url' => '/quelle-danke'])]);
$insert('form_forms', ['form_key' => 'quelle-aus', 'title' => 'Aus', 'status' => 'inactive', 'settings_json' => $json(['redirect_url' => '/quelle-falsch'])]);
$theme = static fn (string $slug, string $section, string $key, string $value): int => $insert('theme_customizations', ['theme_slug' => $slug, 'setting_category' => $section, 'setting_key' => $key, 'setting_value' => $value]);
$social = $theme('cms-default', 'footer', 'social_twitter', 'https://127.0.0.1/quelle-social');
$theme('cms-default', 'advanced', 'custom_footer_code', '<p><a href="/quelle-fuss">x</a></p>');
$theme('cms-default', 'homepage', 'homepage_cta_url', '/quelle-cta');
$theme('cms-default', 'header', 'logo_url', '/assets/quelle-falsch.png');
$theme('cms-default', 'footer', 'copyright_text', '© 2026 / Text');
$theme('anderes-theme', 'footer', 'social_twitter', 'https://127.0.0.1/quelle-falsch');
$hub = static fn (string $slug, array $settings): int => $insert('site_tables', ['table_name' => $slug, 'table_slug' => $slug, 'columns_json' => '[]', 'rows_json' => '[]', 'settings_json' => $json(['content_mode' => 'hub', 'hub_slug' => $slug] + $settings)]);
$firstHub = $hub('hub-a', ['hub_template' => 'eigene', 'hub_cta_url' => '/quelle-hub', 'hub_links_json' => '[{"label":"L","url":"/quelle-falsch"}]', 'hub_sections_json' => '[{"title":"L","actionLabel":"a","actionUrl":"/quelle-falsch"}]']);
$hub('hub-b', ['hub_template' => 'eigene']);
$profile = static fn (string $name): array => ['label' => 'Vorlage ' . $name, 'base_template' => 'general-it',
    'links' => [['label' => 'L', 'url' => '/quelle-vlink-' . $name]], 'sections' => [['title' => 'A', 'text' => 'b', 'actionLabel' => 'Mehr', 'actionUrl' => '/quelle-vteil-' . $name], ['title' => 'C', 'text' => 'd', 'actionLabel' => '', 'actionUrl' => '/quelle-falsch']]];
$pdo->prepare("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('hub_site_templates', ?, 1)")->execute([$json(['eigene' => $profile('eigene'), 'ungenutzt' => $profile('ungenutzt')])]);
$post = $insert('posts', ['title' => 'Gesponsert', 'slug' => 'gesponsert', 'content' => '{"blocks":[]}', 'status' => 'published', 'author_id' => $author, 'published_at' => '2026-01-02 10:00:00',
    'post_meta_json' => $json(['_cms' => ['sponsored' => ['v' => 1, 'enabled' => true, 'label' => 'anzeige', 'sponsor_name' => 'S', 'sponsor_url' => 'https://127.0.0.1/quelle-sponsor']]])]);

T::run('Neue Quellen', static function () use ($round, $usages, $usage, $category, $tag, $form, $profiles, $firstHub, $pdo): void {
    // Die Website läuft auf einem eigenen Port, 127.0.0.1 ohne Port ist deshalb eine fremde Adresse.
    $output = $round();
    T::check(str_contains($output, '@@fertig'), 'Durchgang abgeschlossen', $output);
    T::same([
        'absatz' => 'form de', 'absatz-en' => 'form en', 'bio-offen' => 'user_profile ', 'cta' => 'theme_setting ', 'danke' => 'form ', 'datenschutz' => 'form ', 'einleitung' => 'form de', 'fuss' => 'theme_setting ',
        'hub' => 'hub_site ', 'kategorie-en' => 'category en', 'kategorie-fr' => 'category fr', 'tag' => 'tag de', 'tag-en' => 'tag en', 'vlink-eigene' => 'hub_template de', 'vteil-eigene' => 'hub_template de',
    ], $usages('/quelle-'), 'eigene Ziele: jede Quelle einmal, nichts Unsichtbares');
    T::same(['kategorie' => 'category de', 'social' => 'theme_setting ', 'sponsor' => 'post de', 'web-offen' => 'user_profile ', 'web-ohnebio' => 'user_profile '], $usages('https://127.0.0.1/quelle-'), 'fremde Ziele');
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_link_targets WHERE url LIKE '%quelle-falsch%'")->fetchColumn(), 'nichts gemeldet, was die Website nicht zeigt');
    foreach ([
        '/quelle-tag' => ['PHP', '/admin/post-tags?edit=' . $tag],
        '/quelle-kategorie-en' => ['Technik', '/admin/post-categories?edit=' . $category],
        '/quelle-danke' => ['Quelle', '/admin/forms?action=edit&id=' . $form],
        '/quelle-bio-offen' => [null, '/admin/users?action=edit&id=' . $profiles['offen']],
        'https://127.0.0.1/quelle-social' => ['Twitter / X URL', '/admin/theme-editor'],
        '/quelle-vlink-eigene' => ['Vorlage eigene', '/admin/hub-sites?action=template-edit&key=eigene'],
    ] as $path => [$title, $edit]) {
        $row = $usage($path);
        T::same([$title ?? ($row['source_title'] ?? ''), $edit], [$row['source_title'] ?? '', $row['edit_url'] ?? ''], $path . ': Titel und Bearbeiten-Link');
    }
    T::same($firstHub, (int) ($usage('/quelle-vlink-eigene')['source_id'] ?? 0), 'Vorlage zählt einmal, auch bei zwei Hub-Sites');
});

T::run('Bearbeiten-Links öffnen sich', static function () use ($pdo, $site, $admin): void {
    foreach ($pdo->query("SELECT DISTINCT edit_url FROM cms_link_usages WHERE source_type IN ('category', 'tag', 'form', 'theme_setting', 'hub_template', 'user_profile')")->fetchAll(\PDO::FETCH_COLUMN) as $edit) {
        T::same(200, $site->request($edit, $admin)['status'], $edit);
    }
});

T::run('Erfasst wird, was die Website als Link zeigt', static function () use ($insert, $author, $site, $json): void {
    $base = rtrim($site->base, '/');
    $blocks = [
        ['name' => 'button', 'data' => ['url' => '/zeigt-name', 'text' => 'a']],
        ['type' => ' button ', 'data' => ['url' => '/zeigt-leer', 'text' => 'a']],
        ['type' => 'image', 'data' => ['url' => 'https://b.example/b.jpg', 'source_url' => $base . '/zeigt-bildquelle', 'source' => $base . '/versteckt-bildquelle']],
        ['type' => 'changelog', 'data' => ['version' => '1', 'items' => ['[a](' . $base . '/zeigt-liste) <a href="/versteckt-liste">a</a>']]],
        ['type' => 'embed', 'data' => ['service' => 'x', 'source' => $base . '/zeigt-einbettung', 'embed' => $base . '/versteckt-einbettung']],
        ['type' => 'gallery', 'data' => ['images' => [['url' => '/uploads/zeigt-1.jpg']], 'urls' => ['/uploads/zeigt-1.jpg', '/uploads/zeigt-2.jpg']]],
        ['type' => 'code', 'data' => ['code' => '<a href="/versteckt-code">a</a>']],
        ['type' => 'terminal', 'data' => ['title' => '<a href="/zeigt-titel">a</a>', 'command' => '<a href="/versteckt-befehl">a</a>']],
        ['type' => 'raw', 'data' => ['html' => '<!-- <a href="/versteckt-kommentar">a</a> --><p><a class="a"href=/zeigt-ohne title="mit href=/versteckt-titel">a</a> <a title="5" Zoll" href="/zeigt-zoll">a</a></p>']],
        ['type' => 'paragraph', 'data' => ['text' => '<a href=/zeigt-absatz>a</a>']],
    ];
    $content = $json(['time' => 1, 'blocks' => $blocks]);
    $insert('posts', ['title' => 'Alle Blöcke', 'slug' => 'alle-bloecke', 'content' => $content, 'status' => 'published', 'author_id' => $author, 'published_at' => '2026-01-02 10:00:00']);
    $body = $site->request('/blog/alle-bloecke')['body'];
    preg_match_all('~<(?:a|img)\b[^>]*?\s(?:href|src)="(?:' . preg_quote($base, '~') . ')?((?:/uploads)?/(?:zeigt|versteckt)-[^"]*)"~', $body, $shown);
    $shown = array_values(array_unique($shown[1]));
    $found = array_map(static fn (string $url): string => str_replace($base, '', $url), found($content));
    sort($shown);
    sort($found);
    T::same(11, count($shown), 'alle Links stehen auf der Seite');
    T::same($shown, $found, 'Bestand und Seite stimmen überein');
});

T::run('Ersetzen im Bestand', static function () use ($insert, $author, $site, $pdo, $json): void {
    $url = $site->base . '/ersetzen-alt';
    $html = '<p>Ä <a class="a"href=/ersetzen-alt#teil>x</a> <!-- <a href="/ersetzen-alt">x</a> --> <img src="data:image/png;base64,' . str_repeat('QUJD', 400_000) . '"></p>';
    $blocks = '{"time": 1.50, "blocks": [{"type":"code","data":{"code":"<a href=\"\/ersetzen-alt\">x<\/a>"}}, {"type":"changelog","data":{"version":"1","items":["[a](' . $url . ')"]}}, {"type":"paragraph","data":{"text":"<a href=\"/ersetzen-alt\">x</a>"}}]}';
    $post = static fn (string $slug, string $content): int => $insert('posts', ['title' => $slug, 'slug' => $slug, 'content' => $content, 'status' => 'published', 'author_id' => $author, 'published_at' => '2026-01-02 10:00:00']);
    $ids = [$post('ersetzen-html', $html), $post('ersetzen-json', $blocks)];
    $output = $site->runPhp("\\CMS\\Bootstrap::instance(); \$s = \\CMS\\Services\\Links\\LinkCheckService::getInstance(); \$s->indexSource('post', {$ids[0]}); \$s->indexSource('post', {$ids[1]});
        \$id = (int) \\CMS\\Database::instance()->get_var(\"SELECT id FROM cms_link_targets WHERE url = '/ersetzen-alt'\"); \$r = new \\CMS\\Services\\Links\\LinkReplacer(\$s);
        echo '@@', json_encode([\$r->preview(\$id, '/seite-neu')['total'], \$r->apply(\$id, '/seite-neu', {$author})]);");
    $result = json_decode(explode('@@', $output)[1] ?? '', true);
    T::same([3, true], [$result[0] ?? null, $result[1]['success'] ?? null], 'drei Links in zwei Beiträgen');
    $stored = $pdo->query('SELECT content FROM cms_posts WHERE id IN (' . implode(',', $ids) . ') ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
    T::check($stored[0] === str_replace('href=/ersetzen-alt#teil', 'href="/seite-neu#teil"', $html), 'HTML: Kommentar und eingebettetes Bild bleiben, der Anker auch', substr($stored[0], 0, 200));
    T::same(str_replace([$url, 'href=\"/ersetzen-alt\"'], [$site->base . '/seite-neu', 'href=\"/seite-neu\"'], $blocks), $stored[1], 'Blöcke: Quelltext und Schreibweise bleiben');
});

T::run('Verschwundene Quellen', static function () use ($pdo, $site, $usages, $category, $profiles, $form, $social, $json): void {
    $pdo->exec("DELETE FROM cms_post_categories WHERE id = {$category}");
    $pdo->exec("UPDATE cms_form_forms SET status = 'inactive' WHERE id = {$form}");
    $pdo->exec("UPDATE cms_users SET status = 'banned' WHERE id = {$profiles['offen']}");
    $pdo->prepare("UPDATE cms_user_meta SET meta_value = ? WHERE user_id = ? AND meta_key = 'privacy_settings'")->execute([$json(['profile_visibility' => 'private']), $profiles['ohnebio']]);
    $pdo->exec("DELETE FROM cms_theme_customizations WHERE id = {$social}");
    $pdo->exec("UPDATE cms_site_tables SET trashed_at = '2026-01-01' WHERE table_slug IN ('hub-a', 'hub-b')");
    $output = $site->runPhp("\\CMS\\Bootstrap::instance(); \$s = new \\CMS\\Services\\Links\\LinkSources(); foreach (array_keys(\\CMS\\Services\\Links\\LinkSources::TYPES) as \$type) { \$s->removeVanished(\$type); } echo '@@ok';");
    T::check(str_contains($output, '@@ok'), 'läuft für jede Art', $output);
    T::same(['cta', 'fuss', 'tag', 'tag-en'], array_map('strval', array_keys($usages('/quelle-'))), 'nur sichtbare Quellen bleiben');
    T::same(['sponsor'], array_keys($usages('https://127.0.0.1/quelle-')), 'auch bei fremden Zielen');
});

$log = array_filter(explode("\n", $site->logs()), static fn (string $line): bool => preg_match('/Link-Prüfung übersprungen|Fatal|Uncaught|Services.Links/', $line) === 1);
T::same([], array_values($log), 'keine Fehler im Protokoll');
$site->stop();
T::finish('link-checker-sources');
