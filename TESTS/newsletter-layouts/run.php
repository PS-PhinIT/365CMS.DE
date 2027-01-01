<?php
/**
 * Layouts des Newsletters (4.5.1): fünf Layouts auf allen öffentlichen Seiten und in den Mails, Rückfall bei unbekannten Werten,
 * eigene Layouts über `cms_newsletter_layouts`, Kontraste, Maskierung, Pflichtlinks und Größe der Mails, eigene Vorlagen des Themes,
 * eingefrorenes Aussehen versendeter Ausgaben, Reiter „Aussehen“ und Layout je Kampagne. Braucht MySQL (siehe LiveSite); es gehen
 * keine Mails hinaus.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/newsletter-layouts/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    echo LiveSite::skipNotice() . PHP_EOL;
    exit(0);
}

const NLL_LAYOUTS = ['klar', 'magazin', 'kompakt', 'brief', 'kontrast'];

$site = LiveSite::start('newsletter-layouts');
$pdo = $site->pdo();
// Vor der ersten Anfrage: eigenes Theme-Verzeichnis mit Verknüpfungen, damit eine eigene Vorlage nicht im Repository landet.
if (!is_link($site->dir . '/themes') || !unlink($site->dir . '/themes') || !mkdir($site->dir . '/themes/cms-default', 0755, true)) {
    throw new RuntimeException('Themes der Testinstallation sind keine Verknüpfung.');
}
foreach (new DirectoryIterator(dirname(__DIR__, 2) . '/CMS/themes/cms-default') as $entry) {
    if (!$entry->isDot() && $entry->getFilename() !== 'newsletter') {
        symlink($entry->getPathname(), $site->dir . '/themes/cms-default/' . $entry->getFilename());
    }
}
$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$site->request('/admin/newsletter', $admin);
$site->request('/newsletter');

/** PHP in der Installation; `$code` belegt `$out`, zurück kommt es als Feld. */
$php = static function (string $code) use ($site): array {
    $output = $site->runPhp("require_once ABSPATH . 'includes/functions.php';\nuse CMS\\Hooks;\nuse CMS\\Services\\Newsletter\\{NewsletterColors, NewsletterDispatcher, NewsletterFrontendController, NewsletterInstaller, NewsletterLayouts, NewsletterMailLayout, NewsletterMailer, NewsletterRepository, NewsletterSettings};\n\$out = [];\n"
        . $code . "\necho '#JSON#', json_encode(\$out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);");
    $parts = explode('#JSON#', $output);
    T::same('', trim($parts[0]), 'keine Ausgaben oder Warnungen');

    return (array) json_decode($parts[1] ?? '[]', true);
};
$setting = static function (string $key, string $value) use ($pdo): void {
    $pdo->prepare('INSERT INTO cms_newsletter_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
};
$column = static function (string $sql, array $values = []) use ($pdo): string {
    $statement = $pdo->prepare($sql);
    $statement->execute($values);

    return (string) $statement->fetchColumn();
};
$campaign = static function (array $values) use ($pdo): int {
    $values += ['name' => 'Ausgabe', 'subject' => 'Ausgabe', 'content_html' => '<p>Text</p>', 'content_text' => '', 'status' => 'sent', 'is_public' => 1, 'locale' => '', 'sent_at' => '2026-03-02 09:00:00', 'created_at' => '2026-03-01 08:00:00'];
    $pdo->prepare('INSERT INTO cms_newsletter_campaigns (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));

    return (int) $pdo->lastInsertId();
};
$post = static function (array $fields) use ($site, $admin): array {
    $page = $site->request('/admin/newsletter?section=settings&tab=appearance', $admin);

    return $site->request('/admin/newsletter', $admin, ['csrf_token' => LiveSite::csrfToken($page['body'], 'action="/admin/newsletter')] + $fields);
};

T::run('Farben: Kontrast und Rückfall', static function () use ($php): void {
    $out = $php(<<<'PHP'
        foreach (['#ffee00', '#ffffff', '#000000', '#c0862a', '#7a7a7a', '#ff3b30', '#1f5f8b', '#00e5ff'] as $accent) {
            $m = NewsletterColors::mail($accent);
            preg_match_all('/--nl-accent-([a-z-]+):(#[0-9a-f]{6});/', NewsletterColors::css($accent), $v);
            $w = array_combine($v[1], $v[2]);
            $c = NewsletterColors::contrast(...);
            $out[$accent] = [
                'link' => min($c($m['link'], $m['surface']), $c($m['link'], $m['ground']), $c($m['link'], $m['tint'])), 'knopf' => $c($m['fill'], $m['on_fill']),
                'text' => $c($m['ink'], $m['surface']), 'leise' => $c($m['muted'], $m['ground']), 'dunkel link' => $c($m['dark_link'], $m['dark_surface']),
                'dunkel leise' => $c($m['dark_muted'], $m['dark_surface']), 'seite link' => $c($w['text'], '#ffffff'), 'seite knopf' => $c($w['fill'], $w['on-fill']),
                'seite dunkel link' => $c($w['text-dark'], '#1d1f22'), 'seite dunkel knopf' => $c($w['fill-dark'], $w['on-fill-dark']), 'band' => $c($w['band'], '#15171a'), 'band knopf' => $c($w['band'], $w['on-band']),
            ];
        }
        PHP);
    foreach ($out as $accent => $pairs) {
        foreach ($pairs as $name => $ratio) {
            T::check($ratio >= 4.5, "{$accent}: {$name} mindestens 4,5:1", 'ist ' . round((float) $ratio, 2));
        }
    }
    T::same(8, count($out), 'alle Farben geprüft');
    $edges = $php(<<<'PHP'
        foreach (['#ffffff', '#ffff00', '#1f5f8b'] as $accent) {
            $p = NewsletterColors::palette();
            preg_match_all('/--nl-accent-([a-z-]+):(#[0-9a-f]{6});/', NewsletterColors::css($accent), $v);
            $w = array_combine($v[1], $v[2]);
            $mail = NewsletterMailLayout::button('/x', 'Knopf', ['key' => 'klar', 'structure' => 'klar', 'accent' => $accent, 'mail' => []]);
            preg_match('/border:1px solid (#[0-9a-f]{6})/', $mail, $m);
            $c = NewsletterColors::contrast(...);
            $out[$accent] = [$c($w['edge'], $p['ground']), $c($w['edge'], $p['surface']), $c($w['edge-dark'], NewsletterColors::DARK_SURFACE), $c($m[1] ?? '#ffffff', $p['surface'])];
        }
        PHP);
    foreach ($edges as $accent => $ratios) {
        T::check(min($ratios) >= 3.0, "{$accent}: Knopf hebt sich vom Grund ab (3:1)", implode(', ', array_map(static fn ($r): string => (string) round((float) $r, 2), $ratios)));
    }
    T::same(3, count($edges), 'Ränder geprüft');
    T::same(['#aabbcc', '', '', ''], $php('$out = array_map(NewsletterColors::hex(...), ["ABC", "rot", "#12345", "#12345g"]);'), 'Hex-Werte');
});

T::run('Registry: Rückfall und eigene Layouts', static function () use ($php): void {
    $out = $php(<<<'PHP'
        $out['keys'] = array_keys(NewsletterLayouts::all());
        $out['texts'] = array_filter(array_merge(array_column(NewsletterLayouts::all(), 'label'), array_column(NewsletterLayouts::all(), 'description')), static fn ($t) => $t === '' || str_contains($t, 'newsletter.'));
        $out['unknown'] = [NewsletterLayouts::valid('gibtsnicht'), NewsletterLayouts::valid(['klar']), NewsletterLayouts::design(['layout' => 'gibtsnicht'])['key'], NewsletterLayouts::classes('"><script>')];
        Hooks::addFilter('cms_newsletter_layouts', static fn (array $l): array => $l + [
            'eigen' => ['label' => 'Eigen <b>', 'structure' => 'brief', 'css' => 'https://fremd.example/x.css', 'mail' => ['width' => 2000, 'surface' => 'red;}', 'ink' => '#111', 'font' => 'Verdana"; x', 'heading_font' => 'Verdana, sans-serif', 'fremd' => 1]],
            'lokal' => ['structure' => 'quatsch', 'css' => '/themes/eigen/newsletter.css'],
            'Böse Taste' => ['label' => 'x'], 'kaputt' => 'x',
        ]);
        $all = NewsletterLayouts::all();
        $out['own'] = [array_values(array_diff(array_keys($all), NewsletterLayouts::BUILT_IN)), $all['eigen']['css'], $all['eigen']['mail'], $all['lokal']['structure'], $all['lokal']['css'], $all['lokal']['label'], NewsletterLayouts::classes('eigen')];
        Hooks::addFilter('cms_newsletter_layouts', static fn (): array => [], 99);
        $out['empty'] = array_keys(NewsletterLayouts::all());
        PHP);
    T::same(NLL_LAYOUTS, $out['keys'] ?? null, 'fünf Layouts, Klar zuerst');
    T::same([], $out['texts'] ?? null, 'Namen und Beschreibungen übersetzt');
    T::same(['', '', 'klar', 'cms-newsletter--layout-klar'], $out['unknown'] ?? null, 'unbekannte Werte erscheinen wie Klar');
    T::same([['eigen', 'lokal'], '', ['ink' => '#111111', 'heading_font' => 'Verdana, sans-serif', 'width' => 640], 'klar', '/themes/eigen/newsletter.css', 'lokal', 'cms-newsletter--layout-brief cms-newsletter--layout-eigen'], $out['own'] ?? null, 'eigene Layouts geprüft übernommen');
    T::same(['klar'], $out['empty'] ?? null, 'Klar bleibt auch bei leerem Filter');
});

T::run('Mails: Aufbau, Pflichtlinks, Größe, Maskierung', static function () use ($php): void {
    $out = $php(<<<'PHP'
        $person = ['email' => 'a@example.test', 'first_name' => '<img src=x>', 'locale' => 'de', 'optin_token' => str_repeat('a', 48)];
        $list = '';
        for ($i = 1; $i <= 60; $i++) {
            $list .= '<h2><a href="/blog/beitrag-' . $i . '">Beitrag ' . $i . '</a></h2><p><a href="/blog"><img src="/uploads/x.jpg" alt="Bild" width="1200" height="600"></a></p><p><em>1.3.2026 · Netz</em><br>' . str_repeat('Text ', 40) . '<a href="/blog/beitrag-' . $i . '">Weiterlesen</a></p>';
        }
        foreach (NewsletterLayouts::BUILT_IN as $key) {
            $mail = NewsletterMailer::renderCampaign(['id' => 7, 'subject' => 'Betreff <script>', 'preview_text' => 'Vorschau "x"', 'layout' => $key, 'content_html' => '<p class="fremd nl-lead">Hallo {{first_name}}</p>' . $list . '<p><a class="nl-button" href="/blog">Knopf</a></p>'], $person);
            $out[$key] = ['html' => $mail['html'], 'sample' => NewsletterMailer::renderSample($key), 'en' => NewsletterMailer::renderSample($key, 'en')];
        }
        PHP);
    T::same(NLL_LAYOUTS, array_keys($out), 'alle Layouts gerendert');
    $looks = [];
    foreach ($out as $key => $mail) {
        $html = (string) $mail['html'];
        $looks[] = preg_replace('/\s+/', '', (string) preg_replace('/>[^<]+</', '><', $mail['sample']));
        T::check(strlen($html) < 102400, "{$key}: 60 Beiträge mit Bild bleiben unter 102 KB", (string) strlen($html));
        T::check(strlen($mail['sample']) < 15000, "{$key}: Beispielmail klein", (string) strlen($mail['sample']));
        T::check(str_contains($html, '/newsletter/unsubscribe/' . str_repeat('a', 48)) && str_contains($html, '/newsletter/issue/7'), "{$key}: Abmelde- und Browserlink");
        T::check(!str_contains($html, '<img src=x>') && !str_contains($html, 'Betreff <script>') && str_contains($html, 'Betreff &lt;script&gt;'), "{$key}: Name und Betreff maskiert");
        T::check(!str_contains($html, 'fremd') && str_contains($html, 'nl-lead'), "{$key}: nur Klassen der Bausteine");
        T::check(!str_contains($html, '{{') && !str_contains($html, 'newsletter.sample.') && !str_contains($mail['sample'] . $mail['en'], 'newsletter.'  . 'sample.'), "{$key}: keine offenen Platzhalter");
        T::same(0, preg_match('~(?:href|src)="/(?!/)~', $html), "{$key}: nur absolute Adressen");
        T::same(0, preg_match('~@import|@font-face|url\(|<script|<link~i', $html), "{$key}: nichts von außen, keine Skripte");
        preg_match_all('/<table\b[^>]*>/', $html, $tables);
        T::same([], array_values(array_filter($tables[0], static fn (string $t): bool => !str_contains($t, 'role="presentation"'))), "{$key}: Tabellen nur für den Aufbau");
        preg_match_all('/\bwidth="(\d+)"/', $html, $widths);
        T::check($widths[1] !== [] && max(array_map(intval(...), $widths[1])) <= 640, "{$key}: höchstens 640 Pixel", implode(',', array_unique($widths[1])));
        T::check(str_contains($html, 'prefers-color-scheme:dark') && str_contains($html, '[data-ogsc]'), "{$key}: dunkle Postfächer");
        T::check(str_contains($html, '<html lang="de"') && str_contains($mail['en'], '<html lang="en"'), "{$key}: Sprache der Mail");
        T::same(1, preg_match_all('/<h1\b/', $mail['sample']), "{$key}: eine Hauptüberschrift");
        T::same(0, preg_match('/<img\b(?![^>]*\balt=)/', $html), "{$key}: Bilder mit Alternativtext");
    }
    T::same(5, count(array_unique($looks)), 'fünf verschiedene Aufbauten');
});

T::run('Mails: lange Wörter und Betreffzeilen', static function () use ($php): void {
    $out = $php(<<<'PHP'
        $long = str_repeat('Datensicherungswiederherstellungsübung ', 4);
        foreach (NewsletterLayouts::BUILT_IN as $key) {
            $out[$key] = [NewsletterMailer::renderCampaign(['id' => 7, 'subject' => $long, 'layout' => $key, 'content_html' => '<p>x</p>'], [])['html'], NewsletterMailer::renderCampaign(['id' => 7, 'subject' => 'Kurz', 'layout' => $key, 'content_html' => '<p>x</p>'], [])['html']];
        }
        PHP);
    foreach ($out as $key => [$long, $short]) {
        preg_match_all('/<td class="nl-pad[^"]*"[^>]*style="([^"]*)"/', $long, $cells);
        T::check($cells[1] !== [] && array_filter($cells[1], static fn (string $style): bool => !str_contains($style, 'word-break:break-word') && !str_contains($style, 'padding:0 ')) === [], "{$key}: lange Wörter brechen um");
        $size = static fn (string $html): int => preg_match('/<h1[^>]*font-size:(\d+)px/', $html, $m) === 1 ? (int) $m[1] : 0;
        T::check($size($long) > 0 && $size($long) <= 24 && $size($short) >= $size($long), "{$key}: langer Betreff kleiner", $size($long) . '/' . $size($short));
    }
});

T::run('Logo: Alternativtext, sonst der Name', static function () use ($php, $pdo, $site): void {
    T::check(str_contains((string) ($php('$out[] = NewsletterMailer::renderSample("klar");')[0] ?? ''), 'Live-Test'), 'ohne Logo steht der Name');
    if (!function_exists('imagecreatetruecolor')) {
        return;
    }
    imagepng(imagecreatetruecolor(400, 100), $site->dir . '/uploads/logo.png');
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('site_logo', '/uploads/logo.png') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)");
    foreach ($php('foreach (NewsletterLayouts::BUILT_IN as $k) { $out[$k] = NewsletterMailer::renderSample($k); }') as $key => $html) {
        T::check(preg_match('~<img[^>]+src="http[^"]+/uploads/logo\.png"[^>]*>~', $html, $m) === 1 && str_contains($m[0], 'alt="Live-Test"'), "{$key}: Logo mit Namen", $m[0] ?? 'fehlt');
    }
    $pdo->exec("UPDATE cms_settings SET option_value = '' WHERE option_name = 'site_logo'");
});

$first = $campaign(['subject' => 'Erste <b>Ausgabe</b> {{first_name}}', 'preview_text' => 'Vorschau & mehr', 'content_html' => '<p>Hallo {{first_name}}</p><p><img src="/uploads/a.jpg" alt=""></p>', 'sent_at' => '2026-03-05 09:00:00']);
$wide = $campaign(['subject' => str_repeat('Datensicherungswiederherstellungsübung ', 4), 'sent_at' => '2025-01-01 09:00:00']);
$second = $campaign(['subject' => 'Zweite Ausgabe', 'layout' => 'brief', 'accent' => '#0a7d3c']);
$pdo->exec("INSERT INTO cms_newsletter_subscribers (email, status, source, locale, optin_token, consent_at, created_at) VALUES ('a@example.test', 'pending', 'form', 'de', '" . str_repeat('ab', 24) . "', NOW(), NOW())");

T::run('Öffentliche Seiten in allen Layouts', static function () use ($site, $setting, $first, $second, $wide): void {
    $token = str_repeat('ab', 24);
    foreach (NLL_LAYOUTS as $key) {
        $setting('layout', $key);
        $pages = ['/newsletter', '/en/newsletter', '/newsletter?notice=consent', "/newsletter/confirm/{$token}", "/newsletter/unsubscribe/{$token}", '/newsletter/confirm/falsch', "/newsletter/issue/{$first}"];
        foreach ($pages as $path) {
            $response = $site->request($path);
            preg_match('~<main\b.*?</main>~s', $response['body'], $main);
            $html = $main[0] ?? '';
            T::check($response['status'] < 500 && str_contains($html, 'cms-newsletter--layout-' . $key), "{$key} {$path}", (string) $response['status']);
            T::same(1, preg_match_all('/<h1\b/', $html), "{$key} {$path}: eine Hauptüberschrift");
            T::same(0, preg_match('/\sstyle="/', $html), "{$key} {$path}: keine Style-Attribute");
            T::check(!str_contains($html, '{{') && !str_contains($html, 'newsletter.public.'), "{$key} {$path}: keine Platzhalter");
            T::check(preg_match('/<style nonce="[^"]+">:root\{--nl-accent-text:#/', $response['body']) === 1, "{$key} {$path}: Akzentfarbe mit Nonce");
        }
        $body = $site->request('/newsletter')['body'];
        T::check(str_contains($body, 'Erste &lt;b&gt;Ausgabe&lt;/b&gt;') && str_contains($body, 'Vorschau &amp; mehr'), "{$key}: Archiv maskiert");
        T::check(str_contains($body, 'datetime="2026-03-05') && str_contains($body, 'Zweite Ausgabe'), "{$key}: Archiv mit Datum");
        T::same($key === 'magazin', str_contains($body, 'src="/uploads/a.jpg"'), "{$key}: Bild nur im Magazin");
        $invalid = $site->request('/newsletter?notice=consent')['body'];
        T::check(preg_match('/aria-describedby="(nl-[a-z0-9]+-err)"/', $invalid, $m) === 1 && str_contains($invalid, 'id="' . $m[1] . '"') && str_contains($invalid, 'role="alert"'), "{$key}: Fehler am Feld und als Meldung");
    }
    T::check(str_contains($site->request('/newsletter')['body'], 'auf dem Laufenden.</p> <p'), 'Leerzeichen zwischen den Einleitungen');
    $setting('layout', 'gibtsnicht');
    T::check(str_contains($site->request('/newsletter')['body'], 'cms-newsletter--layout-klar'), 'unbekannter Wert in den Einstellungen: Klar');
    $setting('layout', 'kontrast');
    $issue = $site->request("/newsletter/issue/{$second}")['body'];
    T::check(str_contains($issue, 'cms-newsletter--layout-brief') && str_contains($issue, '--nl-accent-fill:#0a7d3c'), 'versendete Ausgabe behält Layout und Farbe');
    T::check(str_contains($site->request("/newsletter/issue/{$wide}")['body'], 'cms-newsletter__title--long') && !str_contains($issue, 'cms-newsletter__title--long'), 'nur lange Betreffzeilen kleiner');
    T::check(!str_contains($site->request('/newsletter?layout=magazin')['body'], 'layout-magazin'), 'Vorschau über die Adresse nicht für Gäste');
});

T::run('Leeres Archiv', static function () use ($site, $setting, $pdo): void {
    $pdo->exec('UPDATE cms_newsletter_campaigns SET is_public = 0');
    foreach (NLL_LAYOUTS as $key) {
        $setting('layout', $key);
        T::check(str_contains($site->request('/newsletter')['body'], 'Noch ist keine Ausgabe erschienen.'), "{$key}: Hinweis statt Lücke");
    }
    $setting('public_archive', '0');
    T::check(!str_contains($site->request('/newsletter')['body'], 'cms-newsletter__archive'), 'abgeschaltetes Archiv bleibt weg');
    $setting('public_archive', '1');
    $pdo->exec('UPDATE cms_newsletter_campaigns SET is_public = 1');
});

T::run('Eingebettetes Formular', static function () use ($php): void {
    $out = $php('NewsletterLayouts::reset(); $out = [NewsletterFrontendController::form("de", "block", "/kontakt"), NewsletterFrontendController::form("de", "block", "/kontakt")];');
    T::check(str_contains($out[0] ?? '', 'newsletter-public.css') && str_contains($out[0], '<style nonce=') && str_contains($out[0], 'cms-newsletter-form--embedded'), 'bringt Stylesheet und Farben mit');
    T::check(!str_contains($out[1] ?? 'newsletter-public.css', 'newsletter-public.css'), 'Stylesheet nur einmal je Seite');
    preg_match_all('/\sid="(nl-[^"]+)"/', implode('', $out), $ids);
    T::same(count($ids[1]), count(array_unique($ids[1])), 'Kennungen mehrerer Formulare verschieden');
});

T::run('Aussehen beim Versandstart festhalten', static function () use ($php, $setting, $campaign, $column, $site, $pdo): void {
    $setting('layout', 'magazin');
    $setting('accent_color', '#0055aa');
    $pdo->exec("INSERT INTO cms_newsletter_subscribers (email, status, source, locale, optin_token, consent_at, confirmed_at, created_at) VALUES ('b@example.test', 'active', 'form', 'de', '" . str_repeat('cd', 24) . "', NOW(), NOW(), NOW())");
    $plain = $campaign(['status' => 'draft', 'sent_at' => null, 'content_html' => '<p><a href="/blog">Link</a></p>']);
    $own = $campaign(['status' => 'draft', 'sent_at' => null, 'layout' => 'kompakt']);
    $out = $php("CMS\\Services\\FeatureHooks\\NewsletterHooks::register(); \$out = [NewsletterDispatcher::start({$plain})['success'], NewsletterDispatcher::start({$own})['success']];");
    T::same([true, true], $out, 'Versand gestartet');
    $setting('layout', 'kontrast');
    $setting('accent_color', '');
    T::same('magazin #0055aa', $column('SELECT CONCAT(layout, " ", accent) FROM cms_newsletter_campaigns WHERE id = ?', [$plain]), 'Layout und Farbe der Einstellungen festgehalten');
    T::same('kompakt', $column('SELECT layout FROM cms_newsletter_campaigns WHERE id = ?', [$own]), 'eigenes Layout bleibt');
    $out = $php("\$r = NewsletterRepository::instance(); \$out = [\$r->setCampaignLayout({$plain}, 'brief')]; \$out[] = str_contains(NewsletterMailer::renderCampaign(\$r->campaign({$plain}), [])['html'], '#0055aa');");
    T::same([false, true], $out, 'nach dem Start nicht mehr änderbar, Mail in der festgehaltenen Farbe');
});

T::run('Update: ältere Ausgaben werden Klar', static function () use ($php, $pdo, $column, $setting, $second): void {
    $pdo->exec('ALTER TABLE cms_newsletter_campaigns DROP COLUMN layout, DROP COLUMN accent');
    $pdo->exec("DELETE FROM cms_newsletter_settings WHERE setting_key IN ('layout', 'accent_color')");
    $pdo->exec("DELETE FROM cms_settings WHERE option_name LIKE 'newsletter%version%' OR option_name LIKE 'newsletter%schema%'");
    $out = $php('NewsletterInstaller::install(); $out = [NewsletterLayouts::current()];');
    T::same(['klar'], $out, 'Klar gilt nach dem Update');
    T::same('klar', $column('SELECT layout FROM cms_newsletter_campaigns WHERE id = ?', [$second]), 'versendete Ausgaben auf Klar festgehalten');
});

T::run('Einstellungen: Reiter „Aussehen“', static function () use ($site, $admin, $post, $column): void {
    $page = $site->request('/admin/newsletter?section=settings&tab=appearance', $admin);
    T::same(200, $page['status'], 'Reiter erreichbar');
    T::same(5, preg_match_all('/<input[^>]+type="radio"[^>]+name="layout"/', $page['body']), 'fünf Radiofelder');
    T::same(10, preg_match_all('/<iframe[^>]+sandbox=""/', $page['body']), 'Vorschauen ohne Skripte');
    T::check(preg_match('/<input[^>]+name="accent_color"[^>]*>/', $page['body'], $m) === 1 && str_contains($m[0], 'value=""') && !str_contains($m[0], 'placeholder'), 'Farbfeld nicht vorausgefüllt', $m[0] ?? '');
    $post(['action' => 'save_settings', 'settings_tab' => 'appearance', 'layout' => 'brief', 'accent_color' => 'rot']);
    T::check(str_contains($site->request('/admin/newsletter?section=settings&tab=appearance', $admin)['body'], 'Hex-Wert wie #1f5f8b'), 'ungültige Farbe mit Meldung abgelehnt');
    T::check($column("SELECT setting_value FROM cms_newsletter_settings WHERE setting_key = 'layout'") !== 'brief', 'dabei nichts gespeichert');
    $post(['action' => 'save_settings', 'settings_tab' => 'appearance', 'layout' => 'brief', 'accent_color' => 'FFEE00']);
    T::same('brief', $column("SELECT setting_value FROM cms_newsletter_settings WHERE setting_key = 'layout'"), 'Layout gespeichert');
    T::same('#ffee00', $column("SELECT setting_value FROM cms_newsletter_settings WHERE setting_key = 'accent_color'"), 'Farbe vereinheitlicht');
    T::check(str_contains($site->request('/admin/newsletter?section=settings&tab=appearance', $admin)['body'], 'schlecht lesbar'), 'Anpassung wird genannt');
    $post(['action' => 'save_settings', 'settings_tab' => 'appearance', 'layout' => 'gibtsnicht', 'accent_color' => '']);
    T::same('klar', $column("SELECT setting_value FROM cms_newsletter_settings WHERE setting_key = 'layout'"), 'unbekanntes Layout wird Klar');
    $sample = $site->request('/admin/newsletter?sample=magazin', $admin);
    T::check(str_contains($sample['body'], 'Im Browser ansehen') && str_contains($sample['body'], 'Abmelden'), 'Beispielmail mit Pflichtlinks');
    T::check(str_contains($site->request('/newsletter?layout=magazin', $admin)['body'], 'cms-newsletter--layout-magazin'), 'Seitenvorschau für Admins');
    T::check(!str_contains($site->request('/admin/newsletter?sample=magazin')['body'], 'Im Browser ansehen'), 'Beispielmail nicht für Gäste');
});

T::run('Layout je Kampagne', static function () use ($site, $admin, $post, $column, $campaign): void {
    $draft = $campaign(['status' => 'draft', 'sent_at' => null]);
    $page = $site->request("/admin/newsletter?section=campaign&id={$draft}", $admin)['body'];
    T::check(str_contains($page, 'name="layout"') && str_contains($page, 'Wie in den Einstellungen (Klar)') && str_contains($page, 'Größe der Mail'), 'Auswahl und Größe auf der Seite');
    $post(['action' => 'save_campaign_layout', 'id' => (string) $draft, 'layout' => 'kontrast']);
    T::same('kontrast', $column('SELECT layout FROM cms_newsletter_campaigns WHERE id = ?', [$draft]), 'gespeichert');
    $post(['action' => 'duplicate_campaign', 'id' => (string) $draft]);
    T::same('kontrast', $column('SELECT layout FROM cms_newsletter_campaigns ORDER BY id DESC LIMIT 1'), 'Kopie übernimmt das Layout');
    $post(['action' => 'save_campaign_layout', 'id' => (string) $draft, 'layout' => '"><script>']);
    T::same('', $column('SELECT layout FROM cms_newsletter_campaigns WHERE id = ?', [$draft]), 'unbekannter Wert: wie in den Einstellungen');
});

T::run('Eigene Vorlagen des Themes gewinnen', static function () use ($site, $admin): void {
    mkdir($site->dir . '/themes/cms-default/newsletter');
    // Vorlage im Stil von 4.5.0: nur die alten Variablen und Klassen.
    file_put_contents($site->dir . '/themes/cms-default/newsletter/page.php', "<?php\n?><div class=\"cms-newsletter\" id=\"newsletter\"><p>Theme-Vorlage</p><?= \$newsletter['form'] ?><?php foreach (\$newsletter['archive'] as \$i): ?><p><?= htmlspecialchars((string) \$i['subject']) ?></p><?php endforeach; ?></div>\n");
    $body = $site->request('/newsletter')['body'];
    T::check(str_contains($body, 'Theme-Vorlage') && str_contains($body, 'cms-newsletter-form__submit') && str_contains($body, 'Zweite Ausgabe'), 'Theme-Vorlage mit Formular und Archiv');
    T::check(str_contains($site->request('/admin/newsletter?section=settings&tab=appearance', $admin)['body'], 'newsletter/page.php'), 'Hinweis in den Einstellungen');
});

T::run('Stylesheet', static function (): void {
    $css = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/assets/css/newsletter-public.css');
    foreach (NLL_LAYOUTS as $key) {
        T::check(str_contains($css, '.cms-newsletter--layout-' . $key), "Regeln für {$key}");
    }
    T::same(0, preg_match('~@import|@font-face|url\(~', $css), 'keine fremden Schriften oder Bilder');
    foreach (['cms-newsletter__signup', 'cms-newsletter__issues', 'cms-newsletter__notice', 'cms-newsletter-form__field', 'cms-newsletter-form__consent', 'cms-newsletter-form__submit', 'cms-newsletter-form__note', 'cms-newsletter__content'] as $class) {
        T::check(str_contains($css, '.' . $class), "Klasse {$class} bleibt");
    }
    T::check(preg_match('/\.cms-newsletter__issues a \{[^}]*overflow-wrap: anywhere/', $css) === 1, 'lange Betreffzeilen schieben die Seite nicht auf');
    T::check(preg_match('/\.cms-newsletter-form__consent label \{[^}]*color: inherit/', $css) === 1, 'Einwilligung folgt der Textfarbe, nicht der des Themes');
    T::same(0, preg_match('/outline:\s*(?:0|none)/', $css), 'Fokus bleibt sichtbar');
    T::same(0, preg_match('/\b(?:transition|animation)\s*:/', $css), 'keine Bewegung');
});

T::run('Protokoll', static function () use ($site): void {
    T::same(0, preg_match('/PHP (?:Warning|Notice|Deprecated|Fatal)[^\n]*/', $site->logs(), $m), 'keine PHP-Meldungen: ' . ($m[0] ?? ''));
});

T::finish();
