<?php
/**
 * Broken Link Checker: Befunde für eigene Ziele (4.5.1, V45-LINK Punkt 4 und 5).
 *
 * Teil 1 ohne Datenbank: Zerlegen der Adressen, Tippfehler, Seitenzahl, Vergleichsform der Slugs.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation. Jede Adresse bekommt den erwarteten Befund, und der
 * Befund wird mit der HTTP-Antwort für anonyme Besucher verglichen: `broken` heißt 404, eine vorgeschlagene Adresse muss mit 200 öffnen und
 * selbst als in Ordnung gelten. Das läuft für jede Adressstruktur.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/link-checker-targets/run.php [-v]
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

use CMS\Services\Links\InternalLinkResolver;
use CMS\Services\Links\LinkTarget;
use CMS\Services\Links\SlugSuggestions;

T::run('Adressen zerlegen', static function (): void {
    foreach ([
        // Seitenzahl bleibt, alles andere aus der Abfrage fällt weg.
        '/blog?page=2' => ['internal', '/blog?page=2'],
        '/blog/?utm_source=x&page=03#a' => ['internal', '/blog?page=3'],
        '/blog?p=4' => ['internal', '/blog?p=4'],
        '/blog?page=1' => ['internal', '/blog'],
        '/blog?page=0' => ['internal', '/blog'],
        '/blog?page=abc' => ['internal', '/blog'],
        '/blog?page=99999999999999999999' => ['internal', '/blog?page=999999999'],
        '/?page=2' => ['internal', '/'],
        'https://example.test/blog?page=2' => ['internal', '/blog?page=2'],
        // Klammern in der Abfrage sind keine Platzhalter.
        '/suche?filter[name]=x' => ['internal', '/suche'],
        'https://fremd.example/?f[name]=x' => ['external', 'https://fremd.example/?f[name]=x'],
        // Punkte im Pfad löst der Browser auf.
        '/a/../b/./c' => ['internal', '/b/c'],
        // Alte Kodierung und Sonderzeichen in Dateinamen.
        '/media-file?path=2019%2FB%E4r.pdf' => ['file', '/uploads/2019/B%E4r.pdf'],
        '/uploads/2019/B%E4r.pdf' => ['file', '/uploads/2019/B%E4r.pdf'],
        '/uploads/100%25%20C%23.pdf' => ['file', '/uploads/100%25 C%23.pdf'],
        // Unvollständig oder relativ.
        'www.example.test/a' => ['invalid', 'www.example.test/a'],
        'http:/example.test' => ['invalid', 'http:/example.test'],
        'https//example.test/a' => ['invalid', 'https//example.test/a'],
        'htp://example.test' => ['invalid', 'htp://example.test'],
        'htps://example.test' => ['invalid', 'htps://example.test'],
        'hhtps://example.test' => ['invalid', 'hhtps://example.test'],
        'name@example.test' => ['invalid', 'name@example.test'],
        'seite.html#teil' => ['invalid', 'seite.html'],
        './seite' => ['invalid', './seite'],
        '../seite' => ['invalid', '../seite'],
        '?p=12' => ['invalid', '?p=12'],
    ] as $raw => [$kind, $url]) {
        $target = LinkTarget::parse((string) $raw);
        T::same([$kind, $url], [$target?->kind, $target?->url], (string) $raw);
        T::same($target?->hash(), LinkTarget::parse((string) $target?->url)?->hash(), 'erneut zerlegt gleich: ' . $raw);
    }
    foreach (['ftp://example.test/a', 'msteams:/l/x', 'ms-word:ofe|u|https://x', 'sms:+49', 'whatsapp://send', 'tel:+49 1', 'mailto:a@example.test', '1', '42', 'true', '_blank', 'Zwei Worte', '{{url}}', '/x/[kontakt]', 'https:///'] as $raw) {
        T::same(null, LinkTarget::parse($raw), 'kein Ziel: ' . $raw);
    }
});

T::run('Tippfehler nennen Grund und Vorschlag', static function (): void {
    $resolver = new InternalLinkResolver();
    foreach ([
        'www.example.test/a' => ['broken', 'https://www.example.test/a'],
        'http:/example.test' => ['broken', 'http://example.test'],
        'https//example.test/a' => ['broken', 'https://example.test/a'],
        'htps://example.test' => ['broken', 'https://example.test'],
        'name@example.test' => ['broken', 'mailto:name@example.test'],
        'seite.html' => ['unverifiable', ''],
        '../seite' => ['unverifiable', ''],
    ] as $raw => [$status, $final]) {
        $finding = $resolver->check(LinkTarget::parse($raw));
        T::same([$status, $final], [$finding['status'], $finding['final']], $raw);
        T::check(str_starts_with($finding['reason'], $status === 'broken' ? 'Adresse unvollständig' : 'Adresse ohne / am Anfang'), 'Grund: ' . $raw, $finding['reason']);
    }
});

T::run('Vergleichsform der Slugs', static function (): void {
    foreach (['Über_uns.html' => 'ueber-uns', '%C3%9Cbersicht' => 'uebersicht', 'Mein--Text' => 'mein-text', 'a/b' => 'a/b', '%E4' => ''] as $slug => $expected) {
        T::same($expected, SlugSuggestions::normalize($slug), $slug);
    }
});

if (!LiveSite::configured()) {
    echo LiveSite::skipNotice() . PHP_EOL;
    exit(T::finish());
}

$site = LiveSite::start('linktargets');
$pdo = $site->pdo();
$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$setOption = static fn (string $name, string $value) => $pdo->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute([$name, $value]);
$text = (string) json_encode(['time' => 1, 'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Inhalt']]], 'version' => '2']);
$author = (int) $pdo->query("SELECT id FROM cms_users WHERE username = 'admin'")->fetchColumn();
$base = ['content' => $text, 'status' => 'published', 'author_id' => $author, 'published_at' => '2026-01-02 10:00:00'];
$post = static fn (string $slug, array $extra = []): int => $insert('posts', $extra + ['title' => 'Beitrag ' . $slug, 'slug' => $slug, 'created_at' => '2026-01-02 10:00:00'] + $base);
$page = static fn (string $slug, array $extra = []): int => $insert('pages', $extra + ['title' => 'Seite ' . $slug, 'slug' => $slug] + $base);
$translate = static fn (string $type, int $id, string $locale, string $slug, int $scope = 0): int => $insert('content_translations', ['site_id' => 1, 'entity_type' => $type, 'entity_id' => $id, 'scope_id' => $scope, 'locale' => $locale, 'slug' => $slug, 'title' => 'T', 'content_json' => $text, 'status' => 'published', 'published_at' => '2026-01-01 00:00:00', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
$english = static fn (string $slug): array => ['title_en' => 'English', 'slug_en' => $slug, 'content_en' => $text];

/**
 * Befunde des Prüfers in einem eigenen Prozess, wie im Cron.
 *
 * @param list<string> $urls
 * @return array<string, array{status: string, reason: string, final: string}>
 */
$check = static function (array $urls, string $before = '') use ($site): array {
    $list = var_export((string) json_encode($urls), true);
    $output = $site->runPhp("\\CMS\\Bootstrap::instance(); {$before} \$resolver = new \\CMS\\Services\\Links\\InternalLinkResolver(); \$found = [];
foreach (json_decode({$list}, true) as \$url) { \$target = \\CMS\\Services\\Links\\LinkTarget::parse(\$url); \$found[\$url] = \$target === null ? null : \$resolver->check(\$target) + ['problem' => \$resolver->problem(\$target)]; }
echo '@@', json_encode(\$found, JSON_THROW_ON_ERROR);");
    $found = json_decode(explode('@@', $output)[1] ?? '', true);
    if (!is_array($found)) {
        throw new \RuntimeException('Prüfer ohne Ergebnis: ' . substr($output, 0, 2000));
    }

    return $found;
};

/** Antwort am Ende aller Weiterleitungen: [Status der ersten Antwort, Status der letzten, letzter Pfad]. */
$visit = static function (string $url) use ($site): array {
    $first = 0;
    for ($i = 0; $i < 8; $i++) {
        $response = $site->request($url);
        $first = $first ?: $response['status'];
        if ($response['location'] === '') {
            return [$first, $response['status'], $url];
        }
        $url = str_starts_with($response['location'], $site->base) ? substr($response['location'], strlen($site->base)) : $response['location'];
        if (!str_starts_with($url, '/')) {
            return [$first, 200, $url];
        }
    }

    return [$first, 508, $url];
};

/**
 * Erwartete Befunde prüfen und mit der Website vergleichen.
 *
 * @param array<string, string|array{0: string, 1: string}> $expected Adresse => Status oder [Status, vorgeschlagene Adresse]
 */
$compare = static function (array $expected, string $label) use ($check, $visit): void {
    $found = $check(array_map(strval(...), array_keys($expected)));
    $finals = [];
    foreach ($expected as $url => $wanted) {
        [$status, $final] = (array) $wanted + [1 => ''];
        $finding = $found[$url] ?? ['status' => 'kein Ziel', 'reason' => '', 'final' => '', 'problem' => ''];
        [$first, $last, $end] = $visit($url);
        T::same([$status, $final], [$finding['status'], $finding['final']], "{$label}: {$url} (HTTP {$first})", $finding['reason']);
        T::same($last < 400 ? '' : $finding['reason'], $finding['problem'], "{$label}: problem() für {$url}");
        T::check(($finding['status'] === 'broken') === ($last >= 400), "{$label}: Befund passt zur Website: {$url}", (string) json_encode([$finding, $first, $last, $end]));
        T::check($finding['status'] !== 'ok' || $first !== 301, "{$label}: in Ordnung heißt ohne dauerhafte Weiterleitung: {$url}", (string) json_encode([$first, $end]));
        T::check($finding['status'] !== 'redirect' || $first === 301, "{$label}: veraltet heißt dauerhafte Weiterleitung: {$url}", (string) json_encode([$first, $end]));
        if ($finding['final'] !== '') {
            $finals[$finding['final']] = $url;
        }
    }
    foreach ($check(array_map(strval(...), array_keys($finals))) as $final => $finding) {
        T::same(['ok', 200], [$finding['status'], $visit($final)[0]], "{$label}: Vorschlag {$final} für {$finals[$final]} öffnet direkt", $finding['reason']);
    }
};

$setOption('content_additional_locales', '["fr"]');
$setOption('setting_posts_per_page', '10');
$category = $insert('post_categories', ['name' => 'Technik', 'slug' => 'technik', 'slug_en' => 'technology']);
$single = $insert('post_categories', ['name' => 'Netzwerk', 'slug' => 'netzwerk']);
$insert('post_categories', ['name' => 'Leer', 'slug' => 'leer']);
$tag = $insert('post_tags', ['name' => 'Werkzeug', 'slug' => 'werkzeug', 'slug_en' => 'tooling']);
for ($i = 1; $i <= 12; $i++) {
    $id = $post('nummer-' . $i . '-im-archiv', ['category_id' => $category]);
    $insert('post_tag_rel', ['post_id' => $id, 'tag_id' => $tag]);
}
$post('exchange-einrichten', ['category_id' => $single]);
$both = $post('zweisprachig', ['category_id' => $category] + $english('bilingual'));
$insert('post_tag_rel', ['post_id' => $both, 'tag_id' => $tag]);
$translate('post', $both, 'fr', 'bilingue');
$post('beitrag-entwurf', ['status' => 'draft']);
$post('beitrag-geplant', ['published_at' => '2036-01-02 10:00:00']);
$post('beitrag-privat', ['status' => 'private']);
$two = $page('ueber-uns', $english('about-us'));
$translate('page', $two, 'fr', 'a-propos');
$page('seite-zukunft', ['published_at' => '2036-01-02 10:00:00']);
$page('seite-entwurf', ['status' => 'draft']);
$page('seite-privat', ['status' => 'private']);
$page('seite-teil-1');
$page('seite-nur-deutsch');
$page('leistungen/beratung');
$post('doppelt', ['status' => 'draft']);
$page('doppelt');
$page('seite-da-doppelt');
$type = $insert('content_types', ['slug' => 'referenz', 'label' => 'Referenzen', 'route_prefix' => 'referenzen', 'is_active' => 1, 'settings_json' => '{"per_page":1}']);
$entry = $insert('content_entries', ['content_type_id' => $type, 'title' => 'Eintrag', 'slug' => 'eintrag-eins', 'slug_en' => 'entry-one', 'title_en' => 'Entry', 'content_en' => $text] + $base);
$insert('content_entries', ['content_type_id' => $type, 'title' => 'Zwei', 'slug' => 'eintrag-zwei'] + $base);
$word = $insert('kb_entries', ['title' => 'Verschlüsselung', 'keyword' => 'Verschlüsselung', 'slug' => 'verschluesselung', 'content' => '<p>Text</p>', 'is_active' => 1]);
$translate('kb_entry', $word, 'en', 'encryption');
$insert('downloads_terms', ['term_type' => 'category', 'name' => 'Skripte', 'slug' => 'skripte', 'status' => 'active']);
$insert('downloads_terms', ['term_type' => 'category', 'name' => 'Aus', 'slug' => 'aus', 'status' => 'inactive']);
$download = $insert('downloads_items', ['title' => 'Paket', 'slug' => 'paket', 'status' => 'published', 'access_level' => 'public', 'created_by' => $author]);
$insert('downloads_items', ['title' => 'Ohne Datei', 'slug' => 'ohne-datei', 'status' => 'published', 'access_level' => 'public', 'created_by' => $author]);
mkdir($site->dir . '/uploads/downloads', 0755, true);
file_put_contents($site->dir . '/uploads/downloads/paket.txt', 'Inhalt');
$insert('downloads_versions', ['download_id' => $download, 'version' => '1.2.0', 'status' => 'active', 'current_flag' => 1, 'file_area' => '@uploads', 'file_path' => 'paket.txt', 'file_name' => 'paket.txt', 'file_ext' => 'txt', 'mime_type' => 'text/plain', 'file_size' => 6, 'sha256' => hash('sha256', 'Inhalt')]);
$insert('form_forms', ['form_key' => 'anfrage', 'title' => 'Anfrage', 'status' => 'active']);
$insert('form_forms', ['form_key' => 'anfrage-aus', 'title' => 'Aus', 'status' => 'inactive']);
// Diese Tabelle entsteht erst beim ersten Aufruf der Website.
$site->runPhp('\\CMS\\Bootstrap::instance(); \\CMS\\Services\\RedirectService::getInstance();');
$rule = static fn (string $source, string $target, int $code = 301): int => $insert('redirect_rules', ['source_path' => $source, 'target_url' => $target, 'redirect_type' => $code, 'is_active' => 1]);
$rule('/umzug', '/ueber-uns');
$rule('/umzug-kette', '/umzug');
$rule('/umzug-tot', '/gibt-es-wirklich-nicht');
$rule('/umzug-kreis', '/umzug-kreis-2');
$rule('/umzug-kreis-2', '/umzug-kreis');
$rule('/umzug-kurz', '/ueber-uns', 302);
$rule('/umzug-anker', '/ueber-uns?a=1#team');
$rule('/umzug-fremd', 'https://fremd.example/x');
$rule('/umzug-sprache', '/en/ueber-uns');

$shared = [
    '/' => 'ok', '/en' => 'ok', '/fr' => 'ok', '/kontakt' => 'ok', '/contact' => 'ok', '/en/contact' => 'ok', '/autoren' => 'ok', '/sitemap.xml' => 'ok', '/cms-login' => 'ok', '/member' => 'ok', '/dashboard' => 'ok', '/index.php' => 'broken',
    // Weiterleitungen
    '/umzug' => ['redirect', '/ueber-uns'], '/umzug-kette' => ['redirect', '/ueber-uns'], '/umzug-tot' => 'broken', '/umzug-kreis' => 'broken', '/umzug-kurz' => 'ok',
    '/umzug-anker' => ['redirect', '/ueber-uns?a=1#team'], '/umzug-fremd' => 'skip', '/umzug-sprache' => ['redirect', '/en/about-us'],
    // Archive
    '/kategorie/technik' => 'ok', '/kategorie/technik?page=2' => 'ok', '/kategorie/technik?page=3' => ['broken', '/kategorie/technik'], '/kategorie/leer' => 'broken', '/category/technik' => ['mismatch', '/kategorie/technik'],
    '/category/technik?page=2' => ['mismatch', '/kategorie/technik?page=2'], '/kategorie/technology' => ['mismatch', '/kategorie/technik'], '/en/category/technology' => 'ok', '/en/category/technik' => ['mismatch', '/en/category/technology'],
    '/kategorie/Technik' => 'ok', '/kategorie/tecnik' => ['broken', '/kategorie/technik'], '/kategorie' => 'ok', '/en/category' => 'ok', '/kategorie?page=2' => ['broken', '/kategorie'],
    '/tag/werkzeug' => 'ok', '/tag/werkzeug?page=2' => 'ok', '/tag/werkzeug?page=9' => ['broken', '/tag/werkzeug'], '/en/tag/tooling' => 'ok', '/en/tag/werkzeug' => ['mismatch', '/en/tag/tooling'], '/tag/werkzeuge' => ['broken', '/tag/werkzeug'], '/tag' => 'ok',
    '/blog' => 'ok', '/blog?page=2' => 'ok', '/blog?p=2' => 'ok', '/blog?page=3' => ['broken', '/blog'], '/blog?page=abc' => 'ok', '/en/blog' => 'ok', '/en/blog?page=2' => ['broken', '/en/blog'],
    '/author/' . $author => 'ok', '/author/user-' . $author => 'ok', '/author/' . $author . '?page=2' => 'ok', '/author/' . $author . '?page=9' => ['broken', '/author/' . $author], '/author/999' => 'broken', '/author/admin' => 'broken',
    // Eigene Inhaltstypen
    '/referenzen' => 'ok', '/referenzen?page=2' => 'ok', '/referenzen?page=3' => ['broken', '/referenzen'], '/referenzen/eintrag-eins' => 'ok', '/en/referenzen/entry-one' => 'ok', '/en/referenzen/eintrag-eins' => ['mismatch', '/en/referenzen/entry-one'],
    '/referenzen/eintrag-ein' => ['broken', '/referenzen/eintrag-eins'], '/referenzen/Eintrag-Eins' => ['broken', '/referenzen/eintrag-eins'], '/referenzen/ganz-anders' => 'broken',
    // Glossar, Downloads, Formulare
    '/kb' => 'ok', '/glossar' => 'ok', '/kb/verschluesselung' => 'ok', '/en/kb/encryption' => 'ok', '/en/kb/verschluesselung' => ['mismatch', '/en/kb/encryption'], '/kb/verschlusselung' => ['broken', '/kb/verschluesselung'],
    '/downloads' => 'ok', '/downloads?page=99' => 'ok', '/downloads/paket' => 'ok', '/downloads/category/skripte' => 'ok', '/downloads/category/aus' => 'broken', '/downloads/category/fehlt' => 'broken', '/downloads/file/paket' => ['redirect', '/download/paket'],
    '/download/paket' => 'ok', '/download/paket/1.2.0' => 'ok', '/download/paket/9.9.9' => 'broken', '/download/ohne-datei' => 'broken',
    '/contact/anfrage' => 'ok', '/contact/anfrage-aus' => 'broken', '/contact/fehlt' => 'broken', '/kontakt/anfrage' => ['redirect', '/contact/anfrage'],
    // Seiten
    '/ueber-uns' => 'ok', '/en/about-us' => 'ok', '/fr/a-propos' => 'ok', '/en/ueber-uns' => ['mismatch', '/en/about-us'], '/fr/ueber-uns' => ['mismatch', '/fr/a-propos'], '/seite-zukunft' => 'broken', '/seite-entwurf' => 'broken', '/seite-privat' => 'ok',
    '/leistungen/beratung' => 'ok', '/uber-uns' => ['broken', '/ueber-uns'], '/%C3%BCber-uns' => ['broken', '/ueber-uns'], '/über-uns' => ['broken', '/ueber-uns'], '/ueber_uns' => ['broken', '/ueber-uns'],
    '/seite-teil-2' => 'broken', '/en/seite-nur-deutsch' => 'broken', '/B%E4r' => 'broken', '/gibt/es/nicht' => 'broken', '/%F0%9F%98%80' => 'broken',
];
unset($shared['/umzug-fremd']);

foreach ([
    '/blog/%postname%' => [
        '/blog/zweisprachig' => 'ok', '/en/blog/bilingual' => 'ok', '/fr/blog/bilingue' => 'ok', '/blog/bilingual' => ['mismatch', '/en/blog/bilingual'], '/en/blog/zweisprachig' => ['mismatch', '/en/blog/bilingual'], '/fr/blog/zweisprachig' => ['mismatch', '/fr/blog/bilingue'],
        '/blog/Zweisprachig' => ['redirect', '/blog/zweisprachig'], '/blog/exchange-einrichtn' => ['broken', '/blog/exchange-einrichten'], '/blog/Exchange_einrichten.html' => ['broken', '/blog/exchange-einrichten'],
        '/en/blog/exchange-einrichten' => 'broken', '/2026/01/02/exchange-einrichten' => ['broken', '/blog/exchange-einrichten'], '/exchange-einrichten' => ['broken', '/blog/exchange-einrichten'],
        '/blog/beitrag-entwurf' => 'broken', '/blog/beitrag-geplant' => 'broken', '/blog/beitrag-privat' => 'ok', '/blog/nummer-99-im-archiv' => 'broken', '/en/zweisprachig' => ['redirect', '/en/blog/bilingual'],
    ],
    '/%year%/%monthnum%/%day%/%postname%' => [
        '/2026/01/02/zweisprachig' => 'ok', '/en/2026/01/02/bilingual' => 'ok', '/2025/12/31/zweisprachig' => ['mismatch', '/2026/01/02/zweisprachig'], '/2026/1/2/zweisprachig' => ['mismatch', '/2026/01/02/zweisprachig'],
        '/blog/zweisprachig' => ['redirect', '/2026/01/02/zweisprachig'], '/2026/01/02/bilingual' => ['mismatch', '/en/2026/01/02/bilingual'], '/2026/01/02/exchange-einrichtn' => ['broken', '/2026/01/02/exchange-einrichten'], '/exchange-einrichten' => ['broken', '/2026/01/02/exchange-einrichten'],
    ],
    '/%year%/%postname%' => [
        '/2026/zweisprachig' => 'ok', '/2024/zweisprachig' => ['mismatch', '/2026/zweisprachig'], '/blog/zweisprachig' => ['redirect', '/2026/zweisprachig'], '/fr/2026/bilingue' => 'ok',
    ],
    '/%postname%' => [
        '/zweisprachig' => 'ok', '/en/bilingual' => 'ok', '/fr/bilingue' => 'ok', '/bilingual' => ['mismatch', '/en/bilingual'], '/blog/zweisprachig' => ['redirect', '/zweisprachig'], '/exchange-einrichtn' => ['broken', '/exchange-einrichten'],
        '/2026/01/02/exchange-einrichten' => ['broken', '/exchange-einrichten'], '/beitrag-entwurf' => 'broken', '/about-us' => 'broken',
        // Der Entwurf eines Beitrags verdeckt die gleichnamige Seite.
        '/doppelt' => 'broken', '/seite-da-doppelt' => 'ok',
    ],
] as $structure => $special) {
    $setOption('setting_post_permalink_structure', $structure);
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
    T::run('Befund und Website: ' . $structure, static function () use ($compare, $shared, $special, $structure): void {
        $compare($special + $shared, $structure);
    });
}

$structure = static function (string $value) use ($setOption, $site): void {
    $setOption('setting_post_permalink_structure', $value);
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
};

T::run('Plugins: Ausfall, Filter und Routen am laufenden Router', static function () use ($check, $structure): void {
    $structure('/blog/%postname%');
    $throws = "\\CMS\\Hooks::addAction('register_routes', static function (): void { throw new \\RuntimeException('Testfehler'); }, 1);";
    $found = $check(['/shop/alles', '/kb/fehlt', '/blog/fehlt', '/referenzen/eintrag-eins', '/ueber-uns'], $throws);
    T::same(['unverifiable', 'broken', 'broken', 'ok', 'ok'], array_column($found, 'status'), 'Plugin wirft: Unbekanntes ist nicht prüfbar, eigene Bereiche schon');
    T::check(str_contains($found['/shop/alles']['reason'], 'Plugin ist bei der Prüfung ausgefallen'), 'Grund nennt den Ausfall', $found['/shop/alles']['reason']);

    $filter = "\\CMS\\Hooks::addFilter('cms_link_is_reachable', static fn (mixed \$value, string \$path): mixed => match (\$path) { '/shop/a' => true, '/shop/b' => 'Produkt ausverkauft', '/ueber-uns' => 'Vom Plugin gesperrt', default => \$value });";
    $found = $check(['/shop/a', '/shop/b', '/shop/c', '/ueber-uns'], $filter);
    T::same(['ok', 'broken', 'broken', 'broken'], array_column($found, 'status'), 'Filter: ja, nein mit Grund, keine Aussage');
    T::same(['', 'Produkt ausverkauft', 'Seite nicht gefunden', 'Vom Plugin gesperrt'], array_column($found, 'reason'), 'Filter: Grund als Text');

    $structure('/%postname%');
    $live = "\\CMS\\Router::instance()->addRoute('GET', '/veranstaltungen', static function (): void {}); \\CMS\\Router::instance()->addRoute('GET', '/veranstaltungen/:slug', static function (): void {});";
    $found = $check(['/veranstaltungen', '/veranstaltungen/x', '/anderes'], $live);
    T::same(['ok', 'ok', 'broken'], array_column($found, 'status'), 'Struktur /%postname%: Plugin-Route geht dem Beitragsmuster vor');
    $structure('/blog/%postname%');
});

T::run('Ausgeschaltete Module und Adminbereich je Sprache', static function () use ($compare, $site, $structure): void {
    $modules = static fn (string $states): string => $site->runPhp("\\CMS\\Bootstrap::instance(); \$m = \\CMS\\Services\\CoreModuleService::getInstance(); \$m->updateModuleStates({$states});");
    $modules("['seo' => 1]");
    $structure('/blog/%postname%');
    $compare(['/cookies' => 'ok', '/cookie-einstellungen' => ['redirect', '/cookies'], '/order' => 'broken', '/admin' => 'ok', '/en/admin' => 'broken', '/en/member' => 'ok'], 'Module aus');
    $modules("array_fill_keys(\$m->getKnownModuleSlugs(), 1)");
    $structure('/blog/%postname%');
    $compare(['/cookies' => 'ok', '/en/cookies' => 'ok', '/cookie-einstellungen' => ['redirect', '/cookies'], '/en/cookie-einstellungen' => ['redirect', '/en/cookies'], '/en/cookie-settings' => ['redirect', '/en/cookies'], '/order' => 'ok'], 'Module an');
});

T::run('Weiterleitungstabelle nicht lesbar', static function () use ($check, $pdo): void {
    $pdo->exec('RENAME TABLE cms_redirect_rules TO cms_redirect_rules_weg');
    // Der Dienst legt die Tabelle beim Start an; danach fehlt sie.
    $found = $check(['/ueber-uns', '/umzug', '/gibt-es-nicht'], "\\CMS\\Services\\RedirectService::getInstance(); \\CMS\\Database::instance()->query('DROP TABLE IF EXISTS cms_redirect_rules');");
    $pdo->exec('DROP TABLE IF EXISTS cms_redirect_rules');
    $pdo->exec('RENAME TABLE cms_redirect_rules_weg TO cms_redirect_rules');
    T::same(['ok', 'broken', 'broken'], array_column($found, 'status'), 'Prüfung läuft weiter');
    T::check(str_contains($found['/umzug']['reason'], 'Weiterleitungen waren nicht lesbar'), 'Grund sagt es dazu', $found['/umzug']['reason']);
});

T::run('Fehlende Sprachfassung öffnet die deutsche', static function () use ($compare, $setOption, $structure): void {
    $setOption('content_locale_fallback', '{"post":"redirect","page":"redirect"}');
    foreach (['/blog/%postname%' => '/blog', '/%postname%' => ''] as $pattern => $prefix) {
        $structure($pattern);
        $compare([
            // Mit `/%postname%` landet die Adresse beim Beitragsmuster, das für Seiten nicht umleitet.
            '/en/seite-nur-deutsch' => $prefix === '' ? 'broken' : ['mismatch', '/seite-nur-deutsch'],
            '/en' . $prefix . '/exchange-einrichten' => ['mismatch', $prefix . '/exchange-einrichten'],
            '/fr' . $prefix . '/exchange-einrichten' => ['mismatch', $prefix . '/exchange-einrichten'],
        ], $pattern);
    }
    $setOption('content_locale_fallback', '{}');
    $structure('/blog/%postname%');
});

T::run('Vorschläge kosten je Art und Sprache eine Abfrage und nur bei klarem Treffer', static function () use ($site, $check, $page): void {
    $page('angebot-muster');
    $page('angebot-mustex');
    $found = $check(['/angebot-muste', '/angebot-muster', '/faq']);
    T::same('', $found['/angebot-muste']['final'], 'zwei ähnliche Seiten: kein Vorschlag');
    $output = $site->runPhp("\\CMS\\Bootstrap::instance(); \$s = new \\CMS\\Services\\Links\\SlugSuggestions(); \$s->nearest('page', 'ueber-un', 'de');
\$status = static fn (): int => (int) \\CMS\\Database::instance()->execute(\"SHOW SESSION STATUS LIKE 'Com_select'\")->fetch(\\PDO::FETCH_NUM)[1];
\$before = \$status(); for (\$i = 0; \$i < 50; \$i++) { \$s->nearest('page', 'unbekannt-' . \$i, 'de'); } echo '@@', \$status() - \$before;");
    T::same('0', explode('@@', $output)[1] ?? $output, 'fünfzig weitere Adressen ohne Abfrage');
});

T::run('Dateien: Ordner, alte Kodierung, Weiterleitung', static function () use ($site, $check, $rule): void {
    mkdir($site->dir . '/uploads/2026/ordner', 0755, true);
    file_put_contents($site->dir . '/uploads/2026/100% C#.txt', 'x');
    $rule('/uploads/2026/weg.txt', '/ueber-uns');
    $found = $check(['/uploads/2026/ordner', '/uploads/2026/100%25%20C%23.txt', '/uploads/2026/fehlt.txt', '/media-file?path=2019/B%E4r.pdf', '/media-file?path=2026/100%25%20C%23.txt']);
    T::same(['broken', 'ok', 'broken', 'broken', 'ok'], array_column($found, 'status'), 'Ordner und fehlende Dateien sind defekt, Sonderzeichen stören nicht');
});

T::run('Alte Tabellen in utf8mb3', static function () use ($check, $pdo, $structure): void {
    foreach (['posts', 'pages'] as $table) {
        $pdo->exec("ALTER TABLE cms_{$table} CONVERT TO CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci");
    }
    $urls = ['/%F0%9F%98%80-weg', '/😀-weg', '/%E4-seite', '/ueber-uns'];
    $found = $check([...$urls, '/blog/%F0%9F%98%80-x', '/blog/%E4-x']);
    T::same(['broken', 'broken', 'broken', 'ok', 'broken', 'broken'], array_column($found, 'status'), 'Emoji und ungültige Kodierung: nicht gefunden');
    $structure('/%postname%');
    T::same(['broken', 'broken', 'broken', 'ok'], array_column($check($urls), 'status'), 'ebenso bei /%postname%');
    $structure('/blog/%postname%');
});

T::run('Keine Fehler im Protokoll', static function () use ($site): void {
    T::same([], preg_grep('/PHP (?:Fatal|Warning|Notice|Deprecated)/', explode("\n", $site->logs())) ?: [], 'Server und Prüfer ohne Meldung');
});

exit(T::finish());
