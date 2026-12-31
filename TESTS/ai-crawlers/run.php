<?php
/**
 * KI-Crawler (4.4.0, V50-41): Sperren je Crawler in der `robots.txt`, eigene Zeilen, statische Datei und `llms.txt`.
 *
 * Nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER` (Wegwerf-Installation, `lib/LiveSite`).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/ai-crawlers/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
if (!LiveSite::configured()) {
    echo LiveSite::skipNotice();
    T::finish('ai-crawlers');
}

$site = LiveSite::start('aicrawlers');
$pdo = $site->pdo();
// Im Repository liegt eine statische Datei, die nicht zum Release gehört.
@unlink($site->dir . '/robots.txt');
$site->createUser('chef', 'Chef-Passwort-123!', 'admin');
$chef = (string) $site->login('chef', 'Chef-Passwort-123!');
$setOption = static fn (string $name, string $value) => $pdo->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute([$name, $value]);
$robots = static fn (): string => (string) preg_replace('/^# (robots|Generated).*\n/m', '', $site->request('/robots.txt')['body']);
$save = static function (array $post) use ($site, $chef): string {
    $token = LiveSite::csrfToken($site->request('/admin/seo-sitemap', $chef)['body'], 'id="ai-crawlers"');
    $response = $site->request('/admin/seo-sitemap', $chef, ['csrf_token' => $token, 'action' => 'save_ai_crawlers'] + $post);

    return $response['location'] !== '' ? $site->request((string) preg_replace('#^https?://[^/]+#', '', $response['location']), $chef)['body'] : $response['body'];
};
$default = $robots();

T::run('robots.txt', static function () use ($save, $robots, $default, $setOption): void {
    T::check(!str_contains($default, 'GPTBot') && str_contains($default, "Disallow: /member/\n\nSitemap: "), 'ab Werk keine Sperre');
    T::check(str_contains($save(['ai_blocked' => ['CCBot', 'GPTBot', "Böse\nAllow: /", '*']]), 'KI-Crawler gespeichert'), 'gespeichert');
    T::same(str_replace("\n\nSitemap:", "\n\n# KI-Crawler\nUser-agent: GPTBot\nUser-agent: CCBot\nDisallow: /\n\nSitemap:", $default), $robots(), 'genau die gewählten Regeln');
    $setOption('robots_txt', "User-agent: gptbot\nDisallow: /privat/\n\nUser-agent: *\nDisallow: /intern/");
    $text = $robots();
    T::check(str_starts_with($text, "User-agent: gptbot\nDisallow: /privat/\n\nUser-agent: *\nDisallow: /intern/\n\n# KI-Crawler\nUser-agent: CCBot\nDisallow: /\n\nSitemap: "), 'eigene Zeilen bleiben und haben Vorrang', $text);
    T::check(str_contains($save(['ai_blocked' => ['GPTBot']]), 'Es gilt Deine eigene Regel'), 'Hinweis im Formular');
    T::check(!str_contains($robots(), 'KI-Crawler'), 'nur eigene Regel: kein leerer Block');
    $setOption('robots_txt', '');
    $save([]);
    T::same($default, $robots(), 'alles abgewählt: wie ab Werk');
});

T::run('Statische robots.txt', static function () use ($site, $save): void {
    $file = $site->dir . '/robots.txt';
    file_put_contents($file, $site->request('/robots.txt')['body']);
    $save(['ai_blocked' => ['ClaudeBot']]);
    T::check(str_contains((string) file_get_contents($file), "User-agent: ClaudeBot\nDisallow: /"), 'vom CMS geschriebene Datei wird erneuert');
    file_put_contents($file, "User-agent: *\nDisallow: /eigen/\n");
    $page = $save(['ai_blocked' => []]);
    T::same("User-agent: *\nDisallow: /eigen/\n", file_get_contents($file), 'von Hand geänderte Datei bleibt');
    T::check(str_contains($page, 'die Vorrang hat'), 'Hinweis im Formular');
    unlink($file);
});

T::run('Design bleibt für Suchmaschinen lesbar', static function () use ($site, $chef, $robots, $setOption): void {
    $php = static fn (string $code): string => explode('@@', $site->runPhp('\CMS\Bootstrap::instance(); echo "@@", ' . $code . ', "@@";'))[1] ?? 'keine Ausgabe';
    $class = '\CMS\Services\SEO\RobotsTxt';
    $text = $robots();
    T::check(strpos($text, 'Allow: /cache/optimized-assets/') < strpos($text, 'Disallow: /cache/') && str_contains($text, "Disallow: /cache/\n"), 'nur der öffentliche Teil von cache/ ist erlaubt', $text);
    $old = "User-agent: *\nAllow: /\nDisallow: /admin/\nDisallow: /core/\nDisallow: /cache/\nDisallow: /logs/\nDisallow: /backups/\n";
    foreach ([
        'Standard' => [$text, false],
        'Standard bis 4.4.6' => [$old, true],
        'eigene Gruppe für Google ohne Sperre' => [$old . "\nUser-agent: Googlebot\nUser-agent: Bingbot\nDisallow: /admin/\n", false],
        'eigene Gruppe nur für Bing mit Sperre' => ["User-agent: *\nDisallow:\n\nUser-agent: bingbot\nDisallow: /*.css$\n", true],
        'Theme gesperrt' => ["User-agent: *\r\nDisallow: /themes # intern\r\n", true],
        'ganze Website gesperrt' => ["User-agent: *\nDisallow: /\n", false],
        'leer' => ['', false],
    ] as $case => [$rules, $blocked]) {
        T::same($blocked ? '1' : '0', $php('(int) ' . $class . '::blocksDesign(' . var_export($rules, true) . ')'), $case);
    }

    // Datenbank-Update mit Dateien im Webroot
    $file = $site->dir . '/robots.txt';
    $update = static fn (): string => $php('(int) (new \CMS\DatabaseUpdateRunner(\CMS\Database::instance()))->run()["success"]');
    $head = "# robots.txt for Andere Website\n# Generated: 2026-05-31 21:08:38\n\n";
    $new = str_replace("Disallow: /cache/\n", "Allow: /cache/optimized-assets/\nDisallow: /cache/\n", $old);
    $strip = static fn (): string => (string) preg_replace('/^# (robots|Generated).*\n/m', '', (string) file_get_contents($file));
    foreach (['alte Regeln' => $old, 'alte Regeln mit /member/' => $old . "Disallow: /member/\n", 'neue Regeln, fremde Sitemap' => $new] as $case => $rules) {
        file_put_contents($file, $head . $rules . "\nSitemap: https://andere.example/sitemap.xml\n");
        T::same('1', $update(), "{$case}: Update läuft");
        T::same($text, $strip(), "{$case}: neu geschrieben, mit eigener Sitemap");
    }
    foreach (['zusätzliche Zeile' => $old . "Disallow: /intern/\n", 'fehlende Zeile' => str_replace("Disallow: /logs/\n", '', $old), 'eigene Gruppe' => $old . "\nUser-agent: X\nDisallow: /y/\n"] as $case => $rules) {
        file_put_contents($file, $rules);
        $update();
        T::same($rules, file_get_contents($file), "{$case}: von Hand geändert, bleibt");
    }
    $page = $site->request('/admin/seo-sitemap', $chef)['body'];
    T::check(str_contains($page, 'sperrt Dateien, die Suchmaschinen zum Darstellen') && !str_contains($page, 'Sitemap einer anderen Website'), 'Verwaltung warnt vor der gesperrten Datei');
    file_put_contents($file, "User-agent: *\nDisallow: /intern/\nSitemap: https://andere.example/sitemap.xml\n");
    $page = $site->request('/admin/seo-sitemap', $chef)['body'];
    T::check(!str_contains($page, 'sperrt Dateien, die') && str_contains($page, 'Sitemap einer anderen Website'), 'Verwaltung warnt vor der fremden Sitemap');
    unlink($file);
    $update();
    T::check(!is_file($file), 'ohne Datei legt das Update keine an');
    $setOption('robots_txt', "User-agent: *\nDisallow: /cache/");
    T::check(str_contains($site->request('/admin/seo-sitemap', $chef)['body'], 'Einstellungen → Allgemein → robots.txt</em>.</div>'), 'eigene Zeilen: Hinweis nennt die Einstellung');
    $setOption('robots_txt', '');
    T::check(!str_contains($site->request('/admin/seo-sitemap', $chef)['body'], 'sperrt Dateien, die'), 'ab Werk keine Warnung');
});

T::run('llms.txt', static function () use ($site, $save, $pdo, $setOption): void {
    T::same(404, $site->request('/llms.txt')['status'], 'ab Werk aus');
    $setOption('site_name', 'Kaffee [Haus]');
    $setOption('site_description', "Rösterei\nin Berlin");
    $pdo->exec('DELETE FROM cms_posts');
    $pdo->exec('DELETE FROM cms_pages');
    $pdo->exec("INSERT INTO cms_pages (id, title, slug, content, status, meta_description) VALUES (901, 'Über [uns]', 'ueber', 'x', 'published', 'Wer wir sind'), (902, 'Entwurf', 'entwurf', 'x', 'draft', NULL), (903, 'Geheim', 'geheim', 'x', 'published', NULL), (904, 'Kopie', 'kopie', 'x', 'published', NULL)");
    $pdo->exec("INSERT INTO cms_seo_meta (content_type, content_id, robots_index, canonical_url) VALUES ('page', 903, 0, ''), ('page', 904, 1, 'https://example.org/original')");
    $pdo->exec("INSERT INTO cms_posts (title, slug, content, excerpt, status, author_id, published_at) VALUES ('Alt', 'alt', 'x', '', 'published', 1, '2025-01-01 10:00:00'), ('Neu', 'neu', 'x', '<b>Kurz</b>', 'published', 1, '2026-01-01 10:00:00'), ('Geplant', 'geplant', 'x', '', 'published', 1, '2099-01-01 10:00:00')");
    $save(['llms_enabled' => '1', 'llms_intro' => "# Wichtig\nBitte <b>zitieren</b>."]);
    $response = $site->request('/llms.txt');
    $base = (string) preg_replace('#/sitemap\.xml.*#s', '', substr($response['body'], (int) strpos($response['body'], '[Sitemap](') + 10));
    T::same("# Kaffee [Haus]\n\n> Rösterei in Berlin\n\n### Wichtig\nBitte zitieren.\n\n## Seiten\n\n- [Über \\[uns\\]]({$base}/ueber): Wer wir sind\n\n## Beiträge\n\n- [Neu]({$base}/blog/neu): Kurz\n- [Alt]({$base}/blog/alt)\n\n## Optional\n\n- [Sitemap]({$base}/sitemap.xml)\n", $response['body'], 'öffentliche Inhalte nach Vorgabe des Formats');
    T::same(200, $site->request((string) preg_replace('#^https?://[^/]+#', '', $base . '/blog/neu'))['status'], 'Link führt zum Beitrag');
});

T::run('Rechte', static function () use ($site, $pdo): void {
    $before = $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'seo_ai_crawlers_blocked'")->fetchColumn();
    $site->createUser('redaktion', 'Redaktion-Passwort-123!', 'editor');
    $jar = (string) $site->login('redaktion', 'Redaktion-Passwort-123!');
    $token = LiveSite::csrfToken($site->request('/member', $jar)['body']);
    $site->request('/admin/seo-sitemap', $jar, ['csrf_token' => $token, 'action' => 'save_ai_crawlers', 'ai_blocked' => ['GPTBot']]);
    T::same($before, $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'seo_ai_crawlers_blocked'")->fetchColumn(), 'ohne manage_settings keine Änderung');
});

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE).*$/mi', $site->logs(), $lines);
T::same([], $lines[0], 'keine Fehler im Protokoll');
$site->stop();
T::finish('ai-crawlers');
