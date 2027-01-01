<?php
/**
 * cookie-page: Seite „Cookies und Dienste“ unter `/cookies` und `/en/cookies` (4.5.2; T452-81 bis T452-91) in einer frischen Installation.
 *
 * `quellen.php` vergleicht die Liste der eigenen Cookies mit dem Quelltext, `browser.cjs` bedient Banner, Widerruf und Seite mit
 * Playwright bei 390 und 1280 Pixeln, mit und ohne JavaScript. Aufruf: php TESTS/cookie-page/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

require __DIR__ . '/quellen.php';

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('cookiepage');
$pdo = $site->pdo();
// Vor der ersten Anfrage: eigenes Theme-Verzeichnis, damit die Vorlage für T452-82 nicht im Repository landet.
if (!is_link($site->dir . '/themes') || !unlink($site->dir . '/themes') || !mkdir($site->dir . '/themes/cms-default', 0755, true)) {
    throw new RuntimeException('Themes der Testinstallation sind keine Verknüpfung.');
}
$theme = $site->dir . '/themes/cms-default/';
foreach (new DirectoryIterator(dirname(__DIR__, 2) . '/CMS/themes/cms-default') as $entry) {
    if (!$entry->isDot() && $entry->getFilename() !== 'page.php') {
        symlink($entry->getPathname(), $theme . $entry->getFilename());
    }
}

// Der Server merkt sich aufgelöste Pfade; deshalb entscheidet eine Datei, welche Vorlage gilt.
$original = var_export(dirname(__DIR__, 2) . '/CMS/themes/cms-default/page.php', true);
file_put_contents($theme . 'page.php', "<?php require is_file(__DIR__ . '/eigene.php') ? __DIR__ . '/eigene.php' : {$original};\n");

$option = static function (string $name, ?string $value) use ($pdo): void {
    $pdo->prepare('DELETE FROM cms_settings WHERE option_name = ?')->execute([$name]);
    if ($value !== null) {
        $pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute([$name, $value]);
    }
};
$modules = static fn (string $states): string => $site->runPhp("\\CMS\\Bootstrap::instance(); \$m = \\CMS\\Services\\CoreModuleService::getInstance(); \$m->updateModuleStates({$states});");
$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$service = static fn (array $row): int => $insert('cookie_services', $row + ['provider' => '', 'category_slug' => 'analytics', 'description' => '', 'cookie_names' => '', 'is_essential' => 0, 'is_active' => 1]);
/** Seite ohne Skripte; die Texte des Banners stehen dort als JSON. */
$page = static fn (string $path, ?string $jar = null): string => (string) preg_replace('~<(script|style)\b.*?</\1>~s', '', $site->request($path, $jar)['body']);
$text = static fn (string $html): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES, 'UTF-8')));
$main = static fn (string $html): string => substr($html, (int) strpos($html, '<div class="cms-cookie-page"'), (int) strrpos(substr($html, 0, (int) strpos($html, '</footer>')), '</table>') - (int) strpos($html, '<div class="cms-cookie-page"'));

const CP_NO_BANNER = 'Diese Website fragt keine Einwilligung ab. Es gibt deshalb nichts auszuwählen.';
const CP_LOADING = '~wird geladen|Bitte einen Moment~u';

T::run('T452-81: Cookie-Verwaltung nie geöffnet', static function () use ($site, $page, $text): void {
    $de = $site->request('/cookies');
    $en = $site->request('/en/cookies');
    T::same([200, 200], [$de['status'], $en['status']], 'beide Adressen');
    T::same([], $de['headers']['set-cookie'] ?? [], 'die Seite selbst setzt kein Cookie');
    $german = $text($page('/cookies'));
    T::check(str_contains($german, CP_NO_BANNER) && str_contains($german, 'Diese Cookies setzt die Website selbst.'), 'Sätze', substr($german, 0, 400));
    T::check(str_contains($german, 'PHPSESSID') && str_contains($german, 'cms_device') && str_contains($german, 'cms_known_device'), 'eigene Cookies');
    T::check(!str_contains($german, 'cc_cookie') && !str_contains($german, 'cc-draft'), 'ohne Banner keine gespeicherte Auswahl, ohne Forum kein Entwurf');
    T::check(!str_contains($german, 'Dienste nach Kategorie') && !str_contains($page('/cookies'), 'data-cms-consent-action'), 'keine Dienste, keine Knöpfe');
    $english = $text($page('/en/cookies'));
    T::check(str_contains($english, 'there is nothing to choose') && !str_contains($english, 'Diese Website'), 'englische Seite ist englisch', substr($english, 0, 400));
});

$admin = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);

T::run('T452-90: Warnungen und Vorschau nur in der Verwaltung', static function () use ($site, $admin, $option, $service, $page, $pdo): void {
    T::same(200, $site->request('/admin/cookie-manager', $admin)['status'], 'Cookie-Verwaltung legt die Tabellen an');
    $service(['name' => 'Zählwerk', 'slug' => 'zaehlwerk', 'provider' => 'Muster AG', 'description' => 'Zählt Besuche.', 'cookie_names' => 'zw_id, zw_*']);
    $service(['name' => 'Kartendienst', 'slug' => 'kartendienst', 'category_slug' => 'external_media', 'description' => 'Zeigt Karten.']);
    $option('seo_analytics_ga4_id', 'G-ABCDE12345');
    $option('cookie_scan_last_run', date('Y-m-d H:i:s', time() - 120 * 86400));
    $keys = static function () use ($site, $admin): array {
        preg_match_all('/data-cookie-warning="([a-z_]+)">([^<]*)</', $site->request('/admin/cookie-manager', $admin)['body'], $m);

        return array_combine($m[1], array_map(html_entity_decode(...), $m[2]));
    };
    $warnings = $keys();
    T::same(['no_banner', 'no_cookies', 'undocumented', 'scan'], array_keys($warnings), 'alle vier Warnungen');
    T::check(str_contains($warnings['no_banner'] ?? '', 'Zählwerk') && str_contains($warnings['no_cookies'] ?? '', 'Betroffen: Kartendienst.'), 'mit Namen der Dienste', implode(' | ', $warnings));
    T::check(str_contains($warnings['scan'] ?? '', '120 Tage') && str_contains($warnings['undocumented'] ?? '', 'Google Analytics'), 'Alter der Suche und fehlender Dienst');
    foreach (['/cookies', '/en/cookies'] as $path) {
        $html = $page($path);
        T::check(!str_contains($html, 'data-cookie-warning') && !str_contains($html, 'Betroffen') && !str_contains($html, 'Zuletzt geprüft'), "{$path} zeigt keine Warnung");
    }

    // Vorschau: nur mit dem Recht, ohne Zwischenspeicher und Suchmaschinen.
    foreach (['banner' => 'eingeschaltetem Cookie-Banner', 'info' => 'ohne Cookie-Banner', 'basic' => 'nie geöffnet'] as $state => $words) {
        $response = $site->request('/cookies?cookie_preview=' . $state, $admin);
        T::check(str_contains($response['body'], $words) && str_contains($response['body'], '(Vorschau)'), "Vorschau {$state}");
        T::check(str_contains(implode(',', $response['headers']['cache-control'] ?? []), 'no-store') && str_contains(implode(',', $response['headers']['x-robots-tag'] ?? []), 'noindex'), "Vorschau {$state}: privat und ohne Suchmaschinen", json_encode($response['headers']));
    }
    T::same(2, preg_match_all('/data-cms-consent-action="(?:preferences|revoke)" disabled/', $site->request('/cookies?cookie_preview=banner', $admin)['body']), 'Knöpfe der Vorschau sind gesperrt');
    T::check(!str_contains($site->request('/cookies?cookie_preview=banner')['body'], 'Vorschau'), 'Gäste bekommen die echte Seite');
    $site->createUser('mitglied', 'Mitglied-Kennwort-7!');
    $member = (string) $site->login('mitglied', 'Mitglied-Kennwort-7!');
    T::check(!str_contains($site->request('/cookies?cookie_preview=banner', $member)['body'], 'Vorschau'), 'Mitglieder auch');

    $option('seo_analytics_ga4_id', null);
    $option('cookie_scan_last_run', date('Y-m-d H:i:s'));
    $option('cookie_consent_enabled', '1');
    T::same(['no_cookies'], array_keys($keys()), 'behoben: nur noch der Dienst ohne Angaben');
    $option('cookie_consent_enabled', '0');
});

T::run('Dienste pflegen: Dauer, englische Texte, „Setzt keine Cookies“', static function () use ($site, $admin, $pdo, $page, $text, $main, $option): void {
    $send = static function (array $fields) use ($site, $admin): void {
        $form = $site->request('/admin/cookie-manager', $admin)['body'];
        T::same(303, $site->request('/admin/cookie-manager', $admin, ['csrf_token' => LiveSite::csrfToken($form, 'name="action" value="save_settings"') ?: LiveSite::csrfToken($form, 'id="serviceModal"')] + $fields)['status'], (string) $fields['action']);
    };
    $id = static fn (string $slug): string => (string) $pdo->query("SELECT id FROM cms_cookie_services WHERE slug = '{$slug}'")->fetchColumn();
    $count = ['action' => 'save_service', 'service_id' => $id('zaehlwerk'), 'service_name' => 'Zählwerk', 'service_slug' => 'zaehlwerk', 'service_provider' => 'Muster AG', 'category_slug' => 'analytics',
        'service_description' => 'Zählt Besuche.', 'cookie_names' => 'zw_id, zw_*', 'is_active' => '1', 'service_name_en' => 'Counter', 'service_description_en' => 'Counts visits <script>alert(1)</script>.', 'service_duration' => '2 Jahre', 'service_duration_en' => '2 years'];
    $send($count);
    $send(['action' => 'save_service', 'service_id' => $id('kartendienst'), 'service_name' => 'Kartendienst', 'service_slug' => 'kartendienst', 'category_slug' => 'external_media', 'service_description' => 'Zeigt Karten.', 'is_active' => '1', 'service_no_cookies' => '1']);
    $german = $text($main($page('/cookies')));
    T::check(str_contains($german, 'Zählwerk zw_id , zw_* Zählt Besuche. Muster AG 2 Jahre Freiwillig'), 'deutsche Zeile', $german);
    T::check(str_contains($german, 'Kartendienst Setzt keine Cookies Zeigt Karten. Keine Angabe – Freiwillig'), 'ohne Cookies', $german);
    T::check(!str_contains($german, 'zaehlwerk') && !str_contains($german, 'Marketing') && !str_contains($german, 'Funktional'), 'keine Kürzel, keine leeren Kategorien');
    $english = $main($page('/en/cookies'));
    T::check(str_contains($text($english), 'Counter zw_id , zw_* Counts visits') && str_contains($text($english), '2 years Optional'), 'englische Fassung', $text($english));
    T::check(!str_contains($english, '<script') && str_contains($english, '<span lang="de">Zeigt Karten.</span>'), 'Text ohne Übersetzung nennt seine Sprache');
    T::check(!str_contains($site->request('/admin/cookie-manager', $admin)['body'], 'data-cookie-warning="no_cookies"'), 'die Warnung ist weg');

    $send(['service_slug' => 'zaehlwerk-neu'] + $count);
    T::check(str_contains($text($page('/en/cookies')), 'Counter') && array_keys(json_decode((string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'cookie_texts'")->fetchColumn(), true)['service']) === ['kartendienst', 'zaehlwerk-neu'], 'neues Kürzel nimmt die Texte mit');
    $send($count);

    // Matomo: ohne interne Nummer und Bewertung, auf /en englisch.
    $option('cookie_matomo_self_hosted_url', 'https://statistik.example.test/');
    $option('cookie_matomo_site_id', '4711');
    $option('cookie_matomo_hosting_region', 'Deutschland / EU');
    $option('cookie_matomo_dsgvo_note', 'Eigener Hinweis');
    $option('cookie_matomo_dsgvo_note_en', 'Own note');
    $pdo->exec("INSERT INTO cms_cookie_services (name, slug, provider, category_slug, description, cookie_names, is_essential, is_active) VALUES ('Matomo (Self-Hosted)', 'matomo', 'Matomo Self-Hosted', 'necessary', 'Self-hosted Matomo-Instanz. Kann bei berechtigtem Interesse bzw. DSGVO-konformer Eigenhosting-Konfiguration als essenzieller Dienst behandelt werden.', '', 1, 1)");
    $german = $text($page('/cookies'));
    $english = $text($page('/en/cookies'));
    T::check(str_contains($german, 'Angaben zu Matomo') && str_contains($german, 'Eigener Hinweis') && str_contains($german, '_pk_*'), 'Matomo auf Deutsch');
    T::check(!str_contains($german . $english, '4711') && !str_contains($german, 'berechtigtem Interesse') && !str_contains($german, 'Bewertung'), 'ohne Site-ID und Bewertung');
    T::check(str_contains($english, 'Germany / EU') && str_contains($english, 'Own note') && !str_contains($english, 'Eigener Hinweis') && str_contains($english, 'Self-hosted Matomo for the statistics'), 'Matomo auf Englisch');
});

T::run('T452-81: Banner an, Banner aus, Modul „Recht“ aus', static function () use ($site, $page, $text, $option, $modules, $insert, $pdo): void {
    $option('cookie_consent_enabled', '1');
    foreach (['/cookies' => ['Auswahl ändern', 'Einwilligung widerrufen', 'Die Auswahl braucht JavaScript'], '/en/cookies' => ['Change choice', 'Withdraw consent', 'Making a choice needs JavaScript']] as $path => $words) {
        $html = $page($path);
        $plain = $text($html);
        foreach ([...$words, 'cc_cookie', 'Dienst' => $path === '/cookies' ? 'Zählwerk' : 'Counter'] as $word) {
            T::check(str_contains($plain, $word), "Banner an, {$path}: {$word}");
        }
        T::same(2, substr_count($html, 'data-cms-consent-action='), "Banner an, {$path}: zwei Knöpfe");
        T::check(preg_match(CP_LOADING, $html) !== 1, "Banner an, {$path}: kein „wird geladen“");
    }
    $option('cookie_consent_enabled', '0');
    foreach (['/cookies' => CP_NO_BANNER, '/en/cookies' => 'so there is nothing to choose'] as $path => $words) {
        $html = $page($path);
        T::check(str_contains($text($html), $words) && !str_contains($html, 'data-cms-consent-action') && !str_contains($html, 'cc_cookie') && preg_match(CP_LOADING, $html) !== 1, "Banner aus, {$path}");
    }
    T::check(str_contains($text($page('/cookies')), 'Zählwerk'), 'Banner aus: Dienste stehen da');

    $privacy = $insert('pages', ['title' => 'Datenschutz', 'slug' => 'datenschutz-seite', 'content' => '<p>Text</p>', 'status' => 'published', 'author_id' => 1]);
    $option('privacy_page_id', (string) $privacy);
    $modules("['seo' => 1]");
    foreach (['/cookies', '/en/cookies'] as $path) {
        T::same(200, $site->request($path)['status'], "Modul aus, {$path}");
    }
    $plain = $text($page('/cookies'));
    T::check(str_contains($plain, 'PHPSESSID') && !str_contains($plain, 'Zählwerk') && !str_contains($plain, 'Matomo'), 'Modul aus: nur eigene Cookies');
    T::check(str_contains($page('/cookies'), 'href="/datenschutz-seite"'), 'mit Link zur Datenschutzerklärung');
    $pdo->exec("UPDATE cms_pages SET status = 'draft' WHERE id = {$privacy}");
    T::check(!str_contains($page('/cookies'), 'datenschutz-seite'), 'Entwurf wird nicht verlinkt');
    // Der einfache Banner des Themes legt einen eigenen Eintrag an und meldet ihn.
    $option('cookie_consent_enabled', '1');
    T::check(str_contains($page('/cookies'), 'cms_cookie_consent'), 'Banner des Themes: Eintrag steht in der Liste');
    T::check(str_contains($page('/cookies'), 'schaltet keine Dienste ein oder aus') && !str_contains($page('/cookies'), 'fragt keine Einwilligung ab'), 'Banner des Themes: Die Seite widerspricht ihm nicht');
    $option('cookie_consent_enabled', '0');
    $modules('array_fill_keys($m->getKnownModuleSlugs(), 1)');
    T::check(str_contains($page('/cookies'), 'cc-draft:*') && str_contains($page('/cookies'), 'Speicher des Browsers'), 'Forum an: Entwürfe im Speicher des Browsers');
});

T::run('T452-82: Vorlage eines Themes mit festen Knöpfen', static function () use ($theme, $option, $page, $text, $site): void {
    file_put_contents($theme . 'eigene.php', <<<'VORLAGE'
        <?php $o = $page['consent_overview'] ?? []; if (($page['content_type'] ?? '') !== 'cookie_consent' || ($page['slug'] ?? '') !== 'cookie-einstellungen') { echo $page['content'] ?? ''; return; } ?>
        <section class="eigene" data-cms-consent-page data-cms-consent-state="loading">
            <h1><?= htmlspecialchars($page['title']) ?></h1>
            <button type="button" class="a" title="a > b" data-cms-consent-action="preferences">Auswahl anpassen</button>
            <button type="button" data-cms-consent-action="accept-all"><span>Alle akzeptieren</span></button>
            <a href="#" data-cms-consent-action="reject">Ablehnen</a>
            <strong data-cms-consent-status-text>Consent wird geladen …</strong>
            <p data-cms-consent-status-detail>Bitte einen Moment.</p>
            <p>Zuletzt geprüft: <?= htmlspecialchars($o['updated_at'] !== '' ? $o['updated_at'] : 'unbekannt') ?></p>
            <?php foreach ($o['categories'] as $c): ?><article data-cms-consent-category="<?= htmlspecialchars($c['slug']) ?>"><h3><?= htmlspecialchars($c['name']) ?></h3>
                <span data-cms-consent-category-status="<?= htmlspecialchars($c['slug']) ?>">Noch nicht gewählt</span>
                <?php foreach ($c['services'] as $s): ?><p><?= htmlspecialchars($s['name'] . ': ' . $s['cookie_names']) ?></p><?php endforeach; ?></article><?php endforeach; ?>
            <p><?= (int) $o['service_count'] ?> Dienste, <?= htmlspecialchars($o['state']) ?>, Nummer „<?= htmlspecialchars($o['matomo']['site_id'] ?? '') ?>“</p>
        </section>
        VORLAGE);
    foreach (['/cookies', '/en/cookies'] as $path) {
        $html = $page($path);
        $plain = $text($html);
        T::check(str_contains($html, 'class="eigene"') && !str_contains($html, 'data-cms-consent-action') && !str_contains($plain, 'Alle akzeptieren'), "{$path} ohne Banner: keine Knöpfe");
        T::check(preg_match(CP_LOADING, $plain) !== 1 && !str_contains($plain, 'Noch nicht gewählt') && str_contains($html, 'data-cms-consent-state="disabled"'), "{$path} ohne Banner: kein „wird geladen“", $plain);
    }
    $plain = $text($page('/cookies'));
    T::check(str_contains($plain, CP_NO_BANNER) && str_contains($plain, 'Essenziell Immer aktiv') && str_contains($plain, 'PHPSESSID, cms_device'), 'fertige Daten', $plain);
    T::check(str_contains($plain, 'info, Nummer „“') && !str_contains($plain, 'Marketing'), 'Zustand, keine Site-ID, keine leere Kategorie', $plain);
    $option('cookie_scan_last_run', '2020-01-01 00:00:00');
    T::check(str_contains($text($page('/cookies')), 'Zuletzt geprüft: unbekannt'), 'alte Suche zählt nicht als Prüfung');
    $option('cookie_consent_enabled', '1');
    $raw = $site->request('/cookies')['body'];
    T::same(3, substr_count((string) preg_replace('~<(script|style)\b.*?</\1>~s', '', $raw), 'data-cms-consent-action='), 'mit Banner bleiben die Knöpfe');
    T::check(preg_match(CP_LOADING, $raw) !== 1 && str_contains($raw, '[data-cms-consent-action]{display:none!important}') && str_contains($raw, 'Die Auswahl braucht JavaScript'), 'mit Banner: Hinweis für Besucher ohne JavaScript');
    T::check(preg_match('~category-status="necessary">Immer aktiv<~', $raw) === 1 && str_contains($raw, 'Noch nicht gewählt'), 'mit Banner: Nötiges gilt auch ohne JavaScript als aktiv');

    // Elemente derselben Art ineinander und Knöpfe, die keine Schaltflächen oder Links sind.
    file_put_contents($theme . 'eigene.php', '<section data-cms-consent-page data-cms-consent-state="loading"><span data-cms-consent-status-text><span class="punkt"><span></span></span> Consent wird geladen</span>'
        . '<div data-cms-consent-status-detail><div>Bitte einen Moment</div></div><p>Zwischentext</p><div role="button" tabindex="0" data-cms-consent-action="accept-all"><div>Alles</div> erlauben</div>'
        . '<input type="button" value="Nein > ja" data-cms-consent-action="reject"><p>Schlusstext</p></section>');
    $section = static fn (): string => (string) (preg_match('~<section data-cms-consent-page.*?</section>~s', $site->request('/cookies')['body'], $m) === 1 ? $m[0] : '');
    $html = $section();
    T::check(preg_match(CP_LOADING, $html) !== 1 && substr_count($html, '<div') === substr_count($html, '</div>') && substr_count($html, '<span') === substr_count($html, '</span>'), 'mit Banner: verschachtelte Elemente ganz ersetzt', $html);
    $option('cookie_consent_enabled', '0');
    T::same('<section data-cms-consent-page data-cms-consent-state="disabled"><span data-cms-consent-status-text>Nichts auszuwählen</span><div data-cms-consent-status-detail>' . CP_NO_BANNER . '</div><p>Zwischentext</p><p>Schlusstext</p></section>', $section(), 'ohne Banner: verschachtelte Elemente und Knöpfe jeder Art');
    unlink($theme . 'eigene.php');
});

T::run('T452-83: Dauer der Sitzung mit „Angemeldet bleiben“ gilt für jedes Konto', static function () use ($site, $option, $page, $text): void {
    $option('perf_session_timeout_member', '3600');
    $option('perf_session_timeout_admin', '172800');
    $jar = $site->newJar();
    $form = $site->request('/cms-login', $jar)['body'];
    $remember = preg_match('~name="([^"]*remember[^"]*)"~', $form, $m) === 1 ? $m[1] : 'remember';
    $cookies = implode("\n", $site->request('/cms-login', $jar, ['csrf_token' => LiveSite::csrfToken($form), 'username' => LiveSite::ADMIN_USER, 'password' => LiveSite::ADMIN_PASSWORD, $remember => '1'])['headers']['set-cookie'] ?? []);
    T::check(str_contains($cookies, 'Max-Age=172800'), 'Administrator: Sitzungscookie gilt zwei Tage', (string) preg_replace('~=[^;]{12,}?;~', '=…;', $cookies));
    T::check(str_contains($text($page('/cookies')), 'bis zu 2 Tage'), 'die Seite nennt die längste Dauer');
    $option('perf_session_timeout_member', null);
    $option('perf_session_timeout_admin', null);
    T::check(str_contains($text($page('/cookies')), 'bis zu 30 Tage'), 'Vorgabe wie bisher');
});

T::run('T452-85: Frühere Adressen', static function () use ($site): void {
    foreach (['/cookie-einstellungen' => '/cookies', '/en/cookie-einstellungen' => '/en/cookies', '/en/cookie-settings' => '/en/cookies', '/cookie-settings' => '/cookies', '/cookie-einstellungen?a=1' => '/cookies?a=1'] as $old => $new) {
        $response = $site->request($old);
        T::same([301, $new], [$response['status'], $response['location']], $old);
    }
});

T::run('T452-87: Kopfdaten, Sitemap, Menüs, Seitenfuß', static function () use ($site, $option, $page): void {
    foreach (['/cookies' => ['Cookies und Dienste', 'Welche Cookies und Dienste diese Website nutzt'], '/en/cookies' => ['Cookies and services', 'Which cookies and services this website uses']] as $path => [$title, $description]) {
        $html = $site->request($path)['body'];
        T::check(str_contains($html, "<title>{$title}") && str_contains($html, '<meta name="description" content="' . $description), "{$path}: Titel und Beschreibung");
        T::same(1, substr_count($html, 'rel="canonical"'), "{$path}: eine feste Adresse");
        foreach (['rel="canonical" href="' . $site->base . $path . '"', 'hreflang="de" href="' . $site->base . '/cookies"', 'hreflang="en" href="' . $site->base . '/en/cookies"'] as $needle) {
            T::check(str_contains($html, $needle), "{$path}: {$needle}");
        }
        T::check(!str_contains($html, '--cms-consent'), "{$path}: Stylesheet nicht im Text");
    }
    $maps = implode('', array_map(static fn (string $map): string => $site->request($map)['body'], ['/sitemap.xml', '/plugins.xml']));
    T::check(str_contains($maps, $site->base . '/cookies<') && str_contains($maps, $site->base . '/en/cookies<'), 'Sitemap nennt beide Sprachen', substr($maps, 0, 300));
    T::check(!str_contains($maps, 'cookie-einstellungen'), 'und nicht die frühere Adresse');

    foreach (['/' => ['/cookies', 'Cookies und Dienste'], '/en' => ['/en/cookies', 'Cookies and services']] as $path => [$target, $label]) {
        T::check(str_contains($page($path), 'href="' . $site->base . $target . '">' . $label . '</a>'), "Seitenfuß auf {$path}");
    }
    $option('menu_footer_legal', json_encode([['label' => 'Cookies', 'url' => '/cookie-einstellungen'], ['label' => 'Cookies absolut', 'url' => $site->base . '/cookie-einstellungen#auswahl']]));
    foreach (['/' => '/cookies', '/en' => '/en/cookies'] as $path => $target) {
        $html = $page($path);
        $footer = substr($html, (int) strpos($html, 'class="footer-legal"'), 900);
        T::check(!str_contains($footer, 'cookie-einstellungen') && substr_count($footer, $target) === 2, "Menü auf {$path}: gültige Adresse, kein doppelter Link", $footer);
    }
    T::check(str_contains((string) $site->pdo()->query("SELECT option_value FROM cms_settings WHERE option_name = 'menu_footer_legal'")->fetchColumn(), 'cookie-einstellungen'), 'das gespeicherte Menü bleibt unverändert');
    $option('menu_footer_legal', null);
    $option('perf_prefetch', '1');
    T::same(503, $site->request('/cookies', null, null, ['Sec-Purpose: prefetch'])['status'], 'kein Vorladen');
    $option('perf_prefetch', null);
});

T::run('T452-86: Eigene Inhalte unter /cookies', static function () use ($site, $insert, $pdo, $page, $admin, $option): void {
    $states = static function (string $label, string $type) use ($site, $page, $admin): void {
        T::same([200, 200], [$site->request('/cookie-einstellungen')['status'], $site->request('/en/cookie-einstellungen')['status']], "{$label}: frühere Adresse zeigt die Seite");
        T::check(str_contains($page('/cookie-einstellungen'), 'class="cms-cookie-page"'), "{$label}: mit Inhalt");
        T::check(str_contains($page('/'), 'href="' . $site->base . '/cookie-einstellungen"'), "{$label}: Seitenfuß nennt sie");
        $response = $site->request('/en/cookie-settings');
        T::same([301, '/en/cookie-einstellungen'], [$response['status'], $response['location']], "{$label}: /en/cookie-settings führt dorthin");
        $manager = $site->request('/admin/cookie-manager', $admin)['body'];
        T::check(str_contains($manager, 'data-cookie-conflict="' . $type . '"') && str_contains($manager, 'href="/cookie-einstellungen?cookie_preview=info"'), "{$label}: die Verwaltung meldet es");
    };
    $free = static function (string $label) use ($site, $page, $admin): void {
        T::same([301, '/cookies'], [$site->request('/cookie-einstellungen')['status'], $site->request('/cookie-einstellungen')['location']], "{$label} weg: wieder umgeleitet");
        T::check(str_contains($page('/cookies'), 'class="cms-cookie-page"') && str_contains($page('/'), 'href="' . $site->base . '/cookies"'), "{$label} weg: wieder unter /cookies");
        T::check(!str_contains($site->request('/admin/cookie-manager', $admin)['body'], 'data-cookie-conflict'), "{$label} weg: keine Meldung");
    };

    $own = ['title' => 'Kekse backen', 'slug' => 'cookies', 'content' => '<p>Eigenes Rezept</p>', 'status' => 'draft', 'author_id' => 1];
    $id = $insert('pages', $own);
    T::check(str_contains($page('/cookies'), 'class="cms-cookie-page"'), 'Entwurf belegt nichts');
    T::check(str_contains($page('/cookies', $admin), 'Eigenes Rezept'), 'die Vorschau des Entwurfs bleibt erreichbar');
    $pdo->exec("UPDATE cms_pages SET status = 'published' WHERE id = {$id}");
    T::check(str_contains($page('/cookies'), 'Eigenes Rezept'), 'Seite: bleibt unter /cookies');
    $states('Seite', 'page');
    $maps = implode('', array_map(static fn (string $map): string => $site->request($map)['body'], ['/sitemap.xml', '/plugins.xml']));
    T::check(str_contains($maps, $site->base . '/cookie-einstellungen<'), 'Seite: Sitemap nennt die gültige Adresse');
    $pdo->exec("DELETE FROM cms_pages WHERE id = {$id}");
    $free('Seite');

    $settings = json_encode(['content_mode' => 'hub', 'hub_slug' => 'cookies']);
    $id = $insert('site_tables', ['table_name' => 'Keks-Hub', 'table_slug' => 'cookies', 'description' => 'Hub über Kekse', 'columns_json' => '[]', 'rows_json' => '[]', 'settings_json' => $settings]);
    T::check(!str_contains($page('/cookies'), 'class="cms-cookie-page"') && $site->request('/cookies')['status'] === 200, 'Hub-Site: bleibt unter /cookies');
    $states('Hub-Site', 'hub');
    $pdo->exec("DELETE FROM cms_site_tables WHERE id = {$id}");
    $free('Hub-Site');

    foreach (['/kontakt' => 'auf eine andere Seite', '/cookie-einstellungen' => 'auf die frühere Adresse'] as $target => $label) {
        $id = $insert('redirect_rules', ['source_path' => '/cookies', 'target_url' => $target, 'redirect_type' => 301, 'is_active' => 1]);
        T::same([301, $target], [$site->request('/cookies')['status'], parse_url($site->request('/cookies')['location'], PHP_URL_PATH)], "Weiterleitung {$label}: gilt weiter");
        $states("Weiterleitung {$label}", 'redirect');
        $pdo->exec("DELETE FROM cms_redirect_rules WHERE id = {$id}");
        $free("Weiterleitung {$label}");
    }

    $option('landing_slug', 'cookies');
    T::check(!str_contains($page('/cookies'), 'class="cms-cookie-page"'), 'Startseite unter /cookies bleibt');
    $states('Startseite', 'landing');
    $option('landing_slug', null);
    $free('Startseite');

    $id = $insert('pages', ['title' => 'Alias', 'slug' => 'cookie-settings', 'content' => '<p>Eigene Seite</p>', 'status' => 'published', 'author_id' => 1]);
    T::check(str_contains($page('/cookie-settings'), 'Eigene Seite'), 'eigene Seite unter /cookie-settings bleibt ebenso');
    $pdo->exec("DELETE FROM cms_pages WHERE id = {$id}");
});

T::run('T452-86: Später angelegt, in der Verwaltung gespeichert; Inhaltstyp; Beitrag ohne Ordner', static function () use ($site, $pdo, $page, $insert, $option): void {
    $result = $site->runPhp(<<<'PHP'
        \CMS\Bootstrap::instance();
        $r = \CMS\Router::forLookup();
        $page = \CMS\Services\Cookies\CookiePage::class;
        $out = [$r->isYieldingRoute('/cookies'), $r->hasRouteSegment('cookies'), $r->hasRouteSegment('cookie-einstellungen')];
        \CMS\Database::instance()->execute("INSERT INTO cms_pages (title, slug, content, status, author_id) VALUES ('Später', 'cookies', '<p>x</p>', 'published', 1)");
        \CMS\Hooks::doAction('cms_after_page_save', 1);
        $out[] = $page::conflict()['type'] ?? '';
        \CMS\Database::instance()->execute("DELETE FROM cms_pages WHERE slug = 'cookies'");
        \CMS\Hooks::doAction('page_deleted', 1);
        $out[] = $page::conflict();
        \CMS\Hooks::addAction('register_routes', static function ($router): void { $router->addRoute('GET', '/cookies', static function (): void {}); });
        \CMS\Hooks::doAction('plugin_activated', 'x');
        $out[] = $page::conflict()['type'] ?? '';
        $out[] = $page::basePath();
        echo '#', json_encode($out);
        PHP);
    T::same('[true,false,true,"page",null,"route","\/cookie-einstellungen"]', explode('#', $result)[1] ?? $result, 'Hooks halten die Adresse aktuell; eine Plugin-Route ersetzt die Seite');
    $site->runPhp("\\CMS\\Bootstrap::instance(); \\CMS\\Hooks::doAction('plugin_deactivated', 'x');");
    T::same(301, $site->request('/cookie-einstellungen')['status'], 'ohne das Plugin gilt wieder /cookies');
    T::check(str_contains($page('/'), 'href="' . $site->base . '/cookies"'), 'auch im Seitenfuß');

    // Sammelaktion in der Verwaltung: geprüft wird einmal am Ende, nicht je Inhalt.
    $bulk = static fn (string $change, string $hook): string => explode('#', $site->runPhp(<<<PHP
        \$_SERVER['REQUEST_METHOD'] = 'POST';
        define('CMS_MODE', 'admin');
        \CMS\Bootstrap::instance();
        \$db = \CMS\Database::instance();
        \$db->execute("{$change}");
        \CMS\Services\OptionStore::getInstance()->get('x');
        \$questions = static fn (): int => (int) \$db->get_row("SHOW SESSION STATUS LIKE 'Questions'")->Value;
        \$hooks = new ReflectionProperty(\CMS\Hooks::class, 'actions');
        \$own = array_values(array_filter(\$hooks->getValue()['{$hook}'][88] ?? [], static fn (mixed \$call): bool => \$call instanceof Closure && str_ends_with((string) (new ReflectionFunction(\$call))->getFileName(), 'CookieHooks.php')));
        \$before = \$questions();
        for (\$i = 1; \$i <= 20; \$i++) {
            \$own[0](\$i);
        }
        echo '#', \$questions() - \$before - 1;
        PHP))[1] ?? 'keine Ausgabe';
    T::same('0', $bulk("INSERT INTO cms_pages (title, slug, content, status, author_id) VALUES ('Spät', 'cookies', '<p>x</p>', 'published', 1)", 'cms_after_page_save'), '20 Inhalte auf einmal: keine Abfrage je Inhalt');
    T::same(200, $site->request('/cookie-einstellungen')['status'], 'am Ende der Anfrage ist die Belegung gespeichert');
    T::same('0', $bulk("DELETE FROM cms_pages WHERE slug = 'cookies'", 'page_deleted'), 'Löschen ebenso');
    T::same(301, $site->request('/cookie-einstellungen')['status'], 'danach ist die Adresse wieder frei');

    $option('setting_post_permalink_structure', '/%postname%');
    $id = $insert('posts', ['title' => 'Beitrag über Kekse', 'slug' => 'cookies', 'content' => '<p>Beitragstext</p>', 'status' => 'published', 'author_id' => 1, 'published_at' => date('Y-m-d H:i:s', time() - 86400)]);
    T::check(str_contains($page('/cookies'), 'Beitragstext'), 'Beitrag direkt unter /cookies bleibt');
    T::same(200, $site->request('/cookie-einstellungen')['status'], 'die Seite steht unter der früheren Adresse');
    $pdo->exec("UPDATE cms_posts SET published_at = '2099-01-01 00:00:00' WHERE id = {$id}");
    T::check(str_contains($page('/cookies'), 'class="cms-cookie-page"'), 'geplanter Beitrag belegt noch nichts');
    $pdo->exec("DELETE FROM cms_posts WHERE id = {$id}");
    $option('setting_post_permalink_structure', null);
});

T::run('T452-89: Filter cms_cookie_entries', static function () use ($site): void {
    $result = $site->runPhp(<<<'PHP'
        \CMS\Bootstrap::instance();
        $inventory = new \CMS\Services\Cookies\CookieInventory();
        $add = static function (mixed $more): void { \CMS\Hooks::addFilter('cms_cookie_entries', static fn (mixed $entries): mixed => is_array($more) && is_array($entries) ? [...$entries, ...$more] : $more, 5); };
        $add([
            ['name' => 'shop_cart', 'purpose' => 'Warenkorb <script>alert(1)</script><b>fett</b>', 'provider' => "Shop\n& Co", 'duration' => '1 Tag'],
            ['name' => 'shop_ads', 'required' => false, 'category' => 'analytics', 'purpose' => '"><img src=x onerror=alert(2)>', 'storage' => 'local'],
            ['name' => 'PHPSESSID', 'purpose' => 'umgedeutet'], ['name' => ['x']], ['name' => 'a', 'required' => 'ja'], ['name' => 'b', 'storage' => 'flash'], ['name' => '<b></b>'], ['purpose' => 'ohne Namen'],
            'text', 7, null, ['name' => "kaputt\xff"], ['name' => 'c', 'duration' => 3], ['name' => str_repeat('n', 500)],
        ]);
        $overview = $inventory->overview('info');
        $html = \CMS\Services\Cookies\CookiePageView::render($overview);
        $names = array_column($overview['cookies'], 'name');
        $analytics = array_column(array_column($overview['categories'], null, 'slug')['analytics']['cookies'], 'name');
        $patterns = $inventory->deletable([(object) ['slug' => 'x', 'category_slug' => 'analytics', 'is_essential' => 0, 'cookie_names' => 'zw_id, _ga_<ID>, *, a, b;c']]);
        $add('kaputt');
        $broken = count((new \CMS\Services\Cookies\CookieInventory())->entries('info'));
        \CMS\Hooks::addFilter('cms_cookie_entries', static function (): array { throw new \RuntimeException('Testfehler Filter'); }, 9);
        echo '#', json_encode([array_slice($names, 0, 3), array_map(strlen(...), array_slice($names, -1)), in_array('shop_cart', $names, true), $analytics, $patterns, $broken, count((new \CMS\Services\Cookies\CookieInventory())->entries('info')), $html]);
        PHP);
    [$core, $length, $cart, $analytics, $patterns, $broken, $thrown, $html] = json_decode(explode('#', $result, 2)[1] ?? '[]', true) ?: array_fill(0, 8, null);
    T::same([['PHPSESSID', 'cms_device', 'cms_known_device'], [120], true, ['shop_ads']], [$core, $length, $cart, $analytics], 'eigene Cookies bleiben vorn, brauchbare Einträge kommen dazu');
    T::same(['analytics' => ['zw_id', '_ga_*', 'shop_ads'], 'necessary' => ['shop_cart', str_repeat('n', 120)]], $patterns, 'Muster zum Löschen ohne unsichere Namen');
    T::check(!str_contains((string) $html, '<script') && !str_contains((string) $html, '<img') && !str_contains((string) $html, '<b>') && str_contains((string) $html, 'Shop &amp; Co'), 'maskiert', (string) $html);
    T::check(!str_contains((string) $html, 'umgedeutet'), 'eigene Cookies lassen sich nicht umdeuten');
    T::same([4, 4], [$broken, $thrown], 'falscher Typ und Ausnahme: nur die eigenen Cookies');
});

T::run('T452-91: Zusatzdomain und Hub-Domain', static function () use ($site, $insert, $pdo, $option): void {
    $option('cookie_consent_enabled', '1');
    $insert('site_tables', ['table_name' => 'Hub', 'table_slug' => 'mein-hub', 'description' => '', 'columns_json' => '[]', 'rows_json' => '[]', 'settings_json' => json_encode(['content_mode' => 'hub', 'hub_slug' => 'mein-hub', 'hub_domains' => ['hub.example.test']])]);
    foreach (['zusatz.example.test', 'hub.example.test'] as $host) {
        $response = $site->request('/cookies', null, null, ['Host: ' . $host]);
        T::same(200, $response['status'], $host);
        // Hub-Domains schreibt der Router vollständig um, andere Domains bekommen Pfade.
        $own = '(?:http://' . preg_quote($host, '~') . '(?::\d+)?)?';
        T::check(preg_match('~<link rel="stylesheet" href="' . $own . '/assets/css/cms-cookie-page\.css~', $response['body']) === 1 && preg_match('~src="' . $own . '/assets/js/cookieconsent-init\.js~', $response['body']) === 1 && !str_contains($response['body'], 'src="' . $site->base), "{$host}: Styles und Skript von der aufgerufenen Domain");
        T::check(str_contains($response['body'], 'für die Domain, die du gerade aufrufst'), "{$host}: die Seite sagt es");
        T::check(str_contains($response['body'], 'href="/cookies">Cookies und Dienste</a>'), "{$host}: der Link im Seitenfuß bleibt auf der Domain");
        T::check(str_contains($response['body'], 'rel="canonical" href="' . $site->base . '/cookies"'), "{$host}: feste Adresse ist die Hauptdomain");
        $old = $site->request('/cookie-einstellungen', null, null, ['Host: ' . $host]);
        T::same([301, '/cookies'], [$old['status'], $old['location']], "{$host}: Weiterleitung bleibt auf der Domain");
    }
    $pdo->exec("DELETE FROM cms_site_tables WHERE table_slug = 'mein-hub'");
    $option('cookie_consent_enabled', '0');
});

T::run('Website vor dem ersten Speichern der Adresse: Die Zahl der Abfragen wächst nicht', static function () use ($option, $site, $pdo): void {
    $option('cookie_page_conflict', null);
    T::same(200, $site->request('/')['status'], 'erster Aufruf ohne gespeicherte Adresse');
    T::same('-', $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'cookie_page_conflict'")->fetchColumn(), 'danach gespeichert');
    $count = $site->runPhp(<<<'PHP'
        \CMS\Bootstrap::instance();
        \CMS\Services\OptionStore::getInstance()->get('site_name');
        $db = \CMS\Database::instance();
        $questions = static fn (): int => (int) $db->get_row("SHOW SESSION STATUS LIKE 'Questions'")->Value;
        $before = $questions();
        \CMS\Services\CookieConsentService::getInstance()->pageUrl();
        \CMS\Services\Cookies\CookiePage::updateMenu([['url' => '/cookie-einstellungen']]);
        \CMS\Services\Cookies\CookieTexts::entry('service', 'x', 'name', 'X');
        echo '#', $questions() - $before - 1;
        PHP);
    T::same('0', explode('#', $count)[1] ?? $count, 'Seitenfuß und Menü kosten keine Abfrage');
});

require __DIR__ . '/browser.php';

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE|Uncaught).*$/mi', $site->logs(), $lines);
T::same([], array_values(array_filter($lines[0], static fn (string $line): bool => !str_contains($line, 'Testfehler Filter'))), 'keine Fehler im Protokoll');
// Zuletzt, denn die fehlenden Tabellen stehen danach zu Recht im Protokoll.
T::run('Unvollständige Datenbank: kein Fehler 500', static function () use ($site, $pdo, $option): void {
    $option('cookie_page_conflict', null);
    foreach (['site_tables', 'cookie_services', 'cookie_categories'] as $table) {
        $pdo->exec("DROP TABLE IF EXISTS cms_{$table}");
    }
    T::same([200, 200, 200, 301], array_map(static fn (string $path): int => $site->request($path)['status'], ['/', '/cookies', '/en/cookies', '/cookie-einstellungen']), 'Startseite, beide Sprachen, frühere Adresse');
});
$site->stop();
T::finish('cookie-page');
