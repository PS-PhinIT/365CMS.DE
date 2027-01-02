<?php
/**
 * Zugriffsregeln im Standard-Theme, in fremden Themes und für Suchmaschinen (Release 4.6.1; T461-62, 63, 65, 68, 93): Hinweis und Knöpfe je
 * Bedingung, Rücksprung nach der Anmeldung, Seite 403, strukturierte Daten, `noindex` je Regel, Kennzeichen in Karten und Listen, Texte in
 * Deutsch, Englisch und einer weiteren Sprache. Der letzte Teil bedient die Seiten bei 390 und 1280 Pixeln mit axe (`browser.cjs`).
 *
 * Aufruf: php TESTS/content-access-theme/run.php [-v]   (braucht CMS_TEST_DB_HOST/CMS_TEST_DB_USER; Browser: NODE_PATH mit playwright,
 * CMS_TEST_AXE = Pfad zu axe.min.js, CMS_TEST_SHOTS = Ordner für Bilder)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
const KENNWORT = 'Passwort-123!';
const STIL = 'assets/css/content-access.css';

T::run('Theme und Kern passen zusammen', static function (): void {
    $root = dirname(__DIR__, 2) . '/CMS/';
    $core = (string) file_get_contents($root . STIL);
    $theme = (string) file_get_contents($root . 'themes/cms-default/style.css');
    preg_match_all('/var\((--cms-access-[a-z-]+)/', $core, $used);
    preg_match_all('/(--cms-access-[a-z-]+):/', $theme, $set);
    T::same([], array_values(array_diff($set[1], $used[1])), 'das Theme setzt nur Variablen, die das Stylesheet kennt');
    T::check(!preg_match('/#[0-9a-f]{3,8}\b|rgba?\(/i', $core), 'der Kern gibt keine Farbe vor, damit dunkle Themes lesbar bleiben');
    foreach (['blog.php', 'blog-single.php', 'home.php', 'search.php', '404.php', 'partials/blog-list-cards.php', 'partials/blog-grid-cards.php', 'partials/home-landing.php', 'partials/sidebar.php'] as $file) {
        T::check(str_contains((string) file_get_contents($root . 'themes/cms-default/' . $file), 'meridian_access_badge('), "{$file} zeigt das Kennzeichen");
    }
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('accesstheme');
// `themes` ist in der Installation eine Verknüpfung ins Projekt. Ein eigener Ordner hält das fremde Theme aus dem Projekt heraus. Der Tausch
// steht vor dem ersten Aufruf, weil sich PHP aufgelöste Pfade merkt.
if (!is_link($site->dir . '/themes') || !unlink($site->dir . '/themes') || !mkdir($site->dir . '/themes/cms-default', 0755, true)) {
    T::check(false, 'Ordner für Themes vorbereitet');
    T::finish();
}
foreach (new DirectoryIterator(dirname(__DIR__, 2) . '/CMS/themes/cms-default') as $entry) {
    if (!$entry->isDot()) {
        symlink($entry->getPathname(), $site->dir . '/themes/cms-default/' . $entry->getFilename());
    }
}
$pdo = $site->pdo();
$site->request('/');
$run = static function (string $code) use ($site): mixed {
    $output = $site->runPhp('require_once ' . var_export(dirname(__DIR__) . '/content-access/helfer.php', true) . ";\nrequire_once " . var_export(__DIR__ . '/daten.php', true) . ";\nCMS\\Bootstrap::instance();\n" . $code);
    $data = json_decode(explode('@@', $output)[1] ?? '', true);
    T::check($data !== null, 'Aufruf in der Installation', mb_substr($output, 0, 1500));

    return $data;
};
$option = static function (string $name, string $value) use ($pdo, $site): void {
    $pdo->prepare('DELETE FROM cms_settings WHERE option_name = ?')->execute([$name]);
    $pdo->prepare('INSERT INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute([$name, $value]);
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
};
$pdo->exec('DELETE FROM cms_subscription_plans');
$pdo->exec("INSERT INTO cms_subscription_plans (id, name, slug, price_monthly, is_active) VALUES (42, 'Premium <b>', 'premium', 9, 1)");
$option('content_additional_locales', '["fr"]');
$payer = $site->createUser('thema-zahler', KENNWORT);
$site->createUser('thema-leser', KENNWORT);
$jars = ['gast' => null, 'ohne' => $site->login('thema-leser', KENNWORT), 'mit' => $site->login('thema-zahler', KENNWORT)];
T::check($jars['ohne'] !== null && $jars['mit'] !== null, 'zwei Mitglieder angemeldet');
$get = static function (string $who, string $path) use ($site, $jars, $pdo): array {
    $pdo->exec('DELETE FROM cms_login_attempts');

    return $site->request($path, $jars[$who]);
};

/** Der Hinweis einer Seite: Text ohne Tags und Knöpfe als [Beschriftung, Ziel]. */
$notice = static function (string $html): ?array {
    if (preg_match('~<div class="cms-access-notice" role="note">(.*?)</div>~s', $html, $box) !== 1) {
        return null;
    }
    preg_match_all('~<a class="(cms-access-notice__button[^"]*)" href="([^"]*)">([^<]*)</a>~', $box[1], $links, PREG_SET_ORDER);

    return [
        'text' => trim(html_entity_decode(strip_tags((string) preg_replace('~<p class="cms-access-notice__actions">.*~s', '', $box[1])))),
        'links' => array_map(static fn (array $link): array => [$link[3], html_entity_decode($link[2])], $links),
        'classes' => array_column($links, 1),
    ];
};
/** Strukturierte Daten der Seite, je Angabe ein Eintrag. */
$graph = static function (string $html): array {
    preg_match_all('~<script type="application/ld\+json"[^>]*>(.*?)</script>~s', $html, $found);
    $things = [];
    foreach ($found[1] as $json) {
        $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        array_push($things, ...($data['@graph'] ?? (array_is_list($data) ? $data : [$data])));
    }

    return $things;
};
$marked = static fn (array $things): array => array_values(array_map(static fn (array $thing): array => [$thing['@type'], $thing['isAccessibleForFree'], $thing['hasPart']['@type'] ?? '', $thing['hasPart']['isAccessibleForFree'] ?? null, $thing['hasPart']['cssSelector'] ?? ''],
    array_filter($things, static fn (array $thing): bool => array_key_exists('isAccessibleForFree', $thing))));
$robots = static fn (string $html): string => preg_match('~<meta name="robots" content="([^"]*)"~', $html, $found) === 1 ? $found[1] : '';

// ── Ohne Regel ───────────────────────────────────────────────────────────────────────────────────────────────
$ids = $run('Zugriff::leeren(); Zugriff::antworte(thema_daten(false));');

T::run('Ohne Zugriffsregel bleibt die Ausgabe wie vorher', static function () use ($get, $ids, $robots, $graph): void {
    foreach (['/', '/blog', '/search?q=Thema', '/termine', '/gibt-es-nicht', $ids['url_paket'], '/seite', '/termine/termin', '/stellen/stelle'] as $path) {
        $html = $get('gast', $path)['body'];
        T::check(!str_contains($html, 'cms-access') && !str_contains($html, 'content-access.css') && !str_contains($html, 'isAccessibleForFree'), "{$path}: kein Hinweis, kein Stylesheet, keine Angabe");
    }
    T::same('index,follow', $robots($get('gast', $ids['url_paket'])['body']), 'Beitrag im Index');
    T::check(in_array('JobPosting', array_column($graph($get('gast', '/stellen/stelle')['body']), '@type'), true), 'freie Stelle: JobPosting');
});

// ── Mit Regeln ───────────────────────────────────────────────────────────────────────────────────────────────
$ids = $run('Zugriff::leeren(); $ids = thema_daten(true); Zugriff::abo(' . $payer . ', 42); Zugriff::merker(); Zugriff::antworte($ids);');
$option('thema_stand', '2');

T::run('T461-62 Hinweis und Knopf je Bedingung', static function () use ($get, $ids, $notice): void {
    $login = static fn (string $path, string $prefix = ''): string => $prefix . '/cms-login?redirect=' . rawurlencode($path);
    $plans = ['Pakete ansehen', '/member/subscription'];
    foreach ([
        // Beitrag => [Text, Knöpfe für Gäste nach „Anmelden“, Knöpfe für Angemeldete]
        'angemeldet' => ['Diesen Inhalt können angemeldete Mitglieder lesen.', [], null],
        'paket' => ['Dieser Inhalt gehört zum Paket Premium <b>.', [], [$plans]],
        'jedes_paket' => ['Diesen Inhalt können nur bestimmte Mitglieder lesen.', [], [$plans]],
        'paket_ziel' => ['Mit Paket <i>Premium</i> liest du weiter.Zweiter Absatz & mehr', [['Pakete ansehen', '/pakete?a=1&b=2']], [['Pakete ansehen', '/pakete?a=1&b=2']]],
        'gruppe' => ['Diesen Inhalt können nur bestimmte Mitglieder lesen.', [], []],
        'gruppe_ziel' => ['Diesen Inhalt können nur bestimmte Mitglieder lesen.', [['Mehr erfahren', 'https://example.test/verein']], [['Mehr erfahren', 'https://example.test/verein']]],
        'weg' => ['Diesen Inhalt können nur bestimmte Mitglieder lesen.', [], []],
    ] as $name => [$text, $guest, $member]) {
        $path = $ids["url_{$name}"];
        $box = $notice($get('gast', $path)['body']);
        T::same([$text, [['Anmelden', $login($path)], ...$guest]], [$box['text'] ?? null, $box['links'] ?? null], "{$name}, Gast");
        $box = $notice($get('ohne', $path)['body']);
        $member === null
            ? T::same(null, $box, "{$name}, angemeldet: ganzer Inhalt")
            : T::same([$text, $member], [$box['text'] ?? null, $box['links'] ?? null], "{$name}, angemeldet ohne Zugang");
    }
    $box = $notice($get('gast', $ids['url_paket_ziel'])['body']);
    T::same(['cms-access-notice__button', 'cms-access-notice__button cms-access-notice__button--secondary'], $box['classes'] ?? null, 'nur der erste Knopf ist hervorgehoben');
    T::same(null, $notice($get('mit', $ids['url_paket'])['body']), 'mit Paket kein Hinweis');
    T::check(!str_contains($get('ohne', $ids['url_paket'])['body'], 'id="comments"') && str_contains($get('mit', $ids['url_paket'])['body'], 'id="comments"'), 'Kommentare und Formular nur mit Zugang');
    foreach (['Seite' => '/seite', 'Eintrag' => '/termine/termin'] as $kind => $path) {
        T::same([['Anmelden', $login($path)]], $notice($get('gast', $path)['body'])['links'] ?? null, $kind);
    }
});

T::run('Ohne Abo-Bereich fehlt der Knopf', static function () use ($run, $ids, $notice, $get, $option): void {
    $option('subscription_member_area_enabled', '0');
    T::same([], $notice($get('ohne', $ids['url_paket'])['body'])['links'] ?? null, 'Modul „Abos im Mitgliederbereich“ aus');
    $option('subscription_member_area_enabled', '1');
});

T::run('Website im Unterverzeichnis', static function () use ($run): void {
    $links = $run('$link = new ReflectionMethod(CMS\Services\Access\AccessNotice::class, "link"); $pfad = rtrim((string) parse_url(SITE_URL, PHP_URL_PATH), "/");
        Zugriff::antworte([$pfad, $link->invoke(null, "/x", "L"), $link->invoke(null, "//fremd.test/x", "L")]);');
    T::same(['', '<a class="cms-access-notice__button" href="/x">L</a>', '<a class="cms-access-notice__button" href="//fremd.test/x">L</a>'], $links, 'ohne Unterverzeichnis unverändert');
    $code = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/Access/AccessNotice.php');
    preg_match('/private static function link\(.*?\n    \}\n/s', $code, $body);
    eval('const SITE_URL = "https://example.test/cms"; final class Unterordner { const CSS_CLASS = "n"; static function escape($t) { return $t; } ' . str_replace('private', 'public', $body[0] ?? '') . '}');
    foreach (['/pakete' => '/cms/pakete', '/cms/pakete' => '/cms/pakete', '/cmsfoo' => '/cms/cmsfoo', 'https://example.test/y' => 'https://example.test/y', '//fremd.test/x' => '//fremd.test/x'] as $url => $expected) {
        T::check(str_contains(Unterordner::link($url, 'L'), 'href="' . $expected . '"'), "{$url} → {$expected}");
    }
});

T::run('T461-65 Texte in jeder Sprache', static function () use ($get, $ids, $notice): void {
    foreach (['en' => $ids['url_paket_en'], 'fr' => '/fr/blog/paquet'] as $locale => $path) {
        $guest = $get('gast', $path)['body'];
        $box = $notice($guest);
        T::same('This content is part of the Premium <b> package.', $box['text'] ?? null, "{$locale}: Hinweis");
        T::same('Sign in', $box['links'][0][0] ?? null, "{$locale}: Knopf");
        T::check(str_ends_with($box['links'][0][1] ?? '', 'redirect=' . rawurlencode($path)), "{$locale}: zurück zur selben Adresse", (string) ($box['links'][0][1] ?? ''));
        T::same('View packages', $notice($get('ohne', $path)['body'])['links'][0][0] ?? null, "{$locale}: Pakete");
    }
    T::same('With Premium you can read on.', $notice($get('gast', $ids['url_paket_ziel_en'])['body'])['text'] ?? null, 'eigener englischer Hinweis');
    T::check(str_contains($get('gast', '/en/blog')['body'], 'For members</span>') && str_contains($get('gast', '/fr/blog')['body'], 'For members</span>'), 'Kennzeichen auf Englisch und Französisch');
});

T::run('Nach der Anmeldung zurück zum Inhalt', static function () use ($site, $ids, $notice, $pdo): void {
    foreach (['Teaser' => $ids['url_paket'] . '?quelle=brief&x=1', 'englischer Teaser' => $ids['url_paket_en'], 'verborgen' => '/verborgen'] as $name => $path) {
        $pdo->exec('DELETE FROM cms_login_attempts');
        $jar = $site->newJar();
        $first = $site->request($path, $jar);
        $target = $first['status'] === 302 ? (string) preg_replace('~^https?://[^/]+~', '', $first['location']) : ($notice($first['body'])['links'][0][1] ?? '');
        $form = $site->request($target, $jar);
        preg_match('/name="redirect" value="([^"]*)"/', $form['body'], $field);
        $redirect = html_entity_decode($field[1] ?? '');
        T::same($path, $redirect, "{$name}: das Formular kennt die Adresse");
        $done = $site->request($target, $jar, ['csrf_token' => LiveSite::csrfToken($form['body']), 'redirect' => $redirect, 'username' => 'thema-zahler', 'password' => KENNWORT]);
        T::check($done['status'] === 302 && str_ends_with($done['location'], $path), "{$name}: zurück", $done['status'] . ' ' . $done['location']);
        $read = $site->request($path, $jar);
        T::check($read['status'] === 200 && str_contains($read['body'], 'Geheimwort') && $notice($read['body']) === null, "{$name}: ganzer Text");
    }
});

T::run('T461-68 Seite 403', static function () use ($get): void {
    foreach (['/verborgen' => ['Kein Zugriff', 'Mit deinem Konto kannst du diese Seite nicht lesen.'], '/en/hidden' => ['No access', 'Your account cannot read this page.']] as $path => [$title, $text]) {
        $response = $get('ohne', $path);
        T::same(403, $response['status'], "{$path}: Status");
        T::check(str_contains($response['body'], '<h1 class="error-title">' . $title . '</h1>') && str_contains($response['body'], $text), "{$path}: Überschrift und Satz");
        T::check(!preg_match('/Geheimseite|Secretpage|Geheimwort|Geheimauszug/', $response['body']), "{$path}: weder Titel noch Auszug");
        T::check(!str_contains($response['body'], 'application/ld+json') && !str_contains($response['body'], 'rel="canonical"'), "{$path}: keine strukturierten Daten, kein Canonical");
        T::check(str_contains(implode('', $response['headers']['x-robots-tag'] ?? []), 'noindex') && str_contains(implode('', $response['headers']['cache-control'] ?? []), 'no-store'), "{$path}: noindex, no-store");
        preg_match('~<title>(.*?)</title>~s', $response['body'], $found);
        T::check(!str_contains(strtolower($found[1] ?? ''), ltrim($path, '/')) && !str_contains($response['body'], 'rel="alternate" hreflang'), "{$path}: Seitentitel und Verweise verraten nichts", $found[1] ?? '');
    }
});

T::run('T461-93 Strukturierte Daten', static function () use ($get, $ids, $graph, $marked): void {
    $expected = static fn (string $type): array => [[$type, false, 'WebPageElement', false, '.cms-access-notice']];
    foreach (['Beitrag' => [$ids['url_paket'], 'Article'], 'Beitrag nur für Angemeldete' => [$ids['url_angemeldet'], 'Article'], 'englisch' => [$ids['url_paket_en'], 'Article'], 'französisch' => ['/fr/blog/paquet', 'Article'],
        'Nachricht' => [$ids['url_nachricht'], 'NewsArticle'], 'Seite' => ['/seite', 'WebPage'], 'Seite als Organisation' => ['/firma', 'WebPage'], 'Termin' => ['/termine/termin', 'WebPage'], 'Stelle' => ['/stellen/stelle', 'WebPage']] as $name => [$path, $type]) {
        $html = $get('gast', $path)['body'];
        $things = $graph($html);
        T::same($expected($type), $marked($things), "{$name}: {$type} trägt die Angabe");
        T::check(str_contains($html, 'class="cms-access-notice"'), "{$name}: der genannte Bereich steht auf der Seite");
        T::check(!str_contains((string) json_encode($things), 'Geheimwort'), "{$name}: kein gesperrter Text");
        T::check(!str_contains((string) json_encode($things, JSON_UNESCAPED_UNICODE), 'Anmelden'), "{$name}: der Hinweis ist keine Beschreibung");
    }
    T::check(in_array('Event', array_column($graph($get('gast', '/termine/termin')['body']), '@type'), true), 'der Termin bleibt daneben stehen');
    T::check(!in_array('JobPosting', array_column($graph($get('gast', '/stellen/stelle')['body']), '@type'), true), 'gesperrte Stelle: kein JobPosting');
    foreach (['freier Beitrag' => ['gast', $ids['url_offen']], 'mit Zugang' => ['mit', $ids['url_paket']], 'Übersicht' => ['gast', '/blog'], 'Startseite' => ['gast', '/']] as $name => [$who, $path]) {
        T::same([], $marked($graph($get($who, $path)['body'])), "{$name}: keine Angabe");
    }
});

T::run('Suchmaschinen je Regel', static function () use ($get, $ids, $robots): void {
    foreach (['Beitrag' => $ids['url_noindex'], 'Seite' => '/seite-noindex', 'Eintrag' => '/termine/termin-noindex'] as $name => $path) {
        $html = $get('gast', $path)['body'];
        T::check(str_starts_with($robots($html), 'noindex'), "{$name}: Teaser ausgeschlossen", $robots($html));
        T::check(!preg_match('/rel="alternate" hreflang=/', $html), "{$name}: kein Verweis auf andere Sprachen");
    }
    foreach (['Beitrag' => $ids['url_paket'], 'Seite' => '/seite', 'Eintrag' => '/termine/termin', 'freier Beitrag' => $ids['url_offen']] as $name => $path) {
        T::same('index,follow', $robots($get('gast', $path)['body']), "{$name}: im Index");
    }
    T::check(str_starts_with($robots($get('gast', $ids['url_weg'])['body']), 'noindex'), 'gelöschte Regel: im Zweifel nicht im Index');
    T::check(str_starts_with($robots($get('mit', '/verborgen')['body']), 'noindex') && str_starts_with($robots($get('mit', '/termine/termin-privat')['body']), 'noindex'), 'verborgene Inhalte nie im Index');
});

T::run('Kennzeichen in Karten und Listen', static function () use ($get, $ids, $run, $option): void {
    $badge = '<span class="meridian-access-badge cms-access-badge"><svg class="cms-access-badge__icon"';
    foreach (['Blog' => '/blog', 'Kategorie' => '/kategorie/technik', 'Autor' => '/author/user-1', 'Suche' => '/search?q=Themapaket', 'Fehlerseite' => '/gibt-es-nicht', 'Startseite' => '/', 'verwandte Beiträge' => $ids['url_offen']] as $name => $path) {
        foreach (['gast', 'ohne'] as $who) {
            $html = $get($who, $path)['body'];
            T::check(str_contains($html, $badge) && str_contains($html, 'Für Mitglieder</span>'), "{$name}, {$who}: Schloss mit Text");
        }
    }
    T::check(!str_contains($get('mit', '/search?q=Themapaket')['body'], 'cms-access-badge'), 'mit Zugang kein Kennzeichen');
    T::check(str_contains($get('gast', '/termine')['body'], '<span class="cms-access-badge">'), 'Übersicht eines eigenen Typs');
    // Je Karte genau ein Kennzeichen, freie Beiträge keines.
    $html = $get('gast', '/search?q=Themaoffen')['body'];
    T::check(str_contains($html, 'Themaoffen') && !str_contains($html, 'cms-access-badge'), 'freier Beitrag ohne Kennzeichen');
    T::same(1, substr_count($get('gast', '/search?q=Themapaket')['body'], 'cms-access-badge"'), 'ein Kennzeichen je Treffer');
    T::same(['', '', '<span class="cms-access-badge">', ''], $run('$kurz = static fn (string $html): string => (string) preg_replace("/<svg.*/s", "", $html);
        Zugriff::antworte([cms_content_access_badge(["id" => 1]), cms_content_access_badge((object) ["access_state" => "full"]), $kurz(cms_content_access_badge((object) ["access_state" => "teaser"])), cms_content_access_notice(["access_state" => "full"])]);'), 'Helfer für andere Themes');
});

T::run('Stylesheet nur mit Regeln und erreichbar', static function () use ($get, $ids, $site): void {
    $html = $get('gast', $ids['url_paket'])['body'];
    T::same(1, preg_match_all('~<link rel="stylesheet" href="([^"]*content-access\.css[^"]*)">~', $html, $found), 'einmal im Kopf');
    $css = $site->request((string) preg_replace('~^https?://[^/]+~', '', html_entity_decode($found[1][0] ?? '/x')));
    T::check($css['status'] === 200 && str_contains($css['body'], '.cms-access-notice'), 'Datei kommt an', (string) $css['status']);
    T::check(!preg_match('~cms-access[^>]*\sstyle=~', $html), 'kein Style-Attribut');
});

// ── Fremdes Theme ────────────────────────────────────────────────────────────────────────────────────────────
T::run('Fremdes Theme ohne eigene Vorlage für den Hinweis', static function () use ($site, $option, $get, $ids, $notice, $graph, $marked): void {
    $dir = $site->dir . '/themes/fremd';
    mkdir($dir);
    foreach (['style.css' => "/*\nTheme Name: Fremd\nVersion: 1.0\n*/\n:root { color-scheme: dark; } body { background: #111; color: #eee; font: 1rem/1.5 sans-serif; margin: 0; } main { padding: 1rem; } a { color: #9cf; }\n",
        'theme.json' => '{"name":"Fremd","slug":"fremd","version":"1.0"}',
        'functions.php' => '<?php if (!defined("ABSPATH")) { exit; } CMS\Hooks::addAction("head", static function (): void { echo "<link rel=\"stylesheet\" href=\"" . SITE_URL . "/themes/fremd/style.css\">", CMS\Services\SEOService::getInstance()->renderCurrentHeadTags(); }, 5);',
        'header.php' => '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Fremd</title><?php CMS\Hooks::doAction("head"); ?></head><body><main>',
        'footer.php' => '</main><?php CMS\Hooks::doAction("body_end"); ?></body></html>',
        'index.php' => '<?php $db = CMS\Database::instance(); echo "<h1>Liste</h1>"; foreach (cms_content_access_rows($db->get_results("SELECT * FROM {$db->getPrefix()}posts WHERE " . cms_content_access_list_sql("") . " ORDER BY id")) as $row) { echo "<article>", cms_content_access_badge($row), "<h2>", htmlspecialchars($row->title), "</h2><p>", htmlspecialchars((string) $row->excerpt), "</p></article>"; }',
        'blog-single.php' => '<h1><?php echo htmlspecialchars($post->title); ?></h1><?php echo $post->content; ?>',
    ] as $file => $code) {
        file_put_contents($dir . '/' . $file, $code);
    }
    $option('active_theme', 'fremd');
    $html = $get('gast', $ids['url_paket'])['body'];
    T::check(!file_exists(dirname(__DIR__, 2) . '/CMS/themes/fremd'), 'das Projekt bleibt unberührt');
    T::check(str_contains($html, '<title>Fremd</title>'), 'fremdes Theme aktiv');
    T::same(['Anmelden'], array_column($notice($html)['links'] ?? [], 0), 'der Hinweis steht an der Stelle des Textes');
    T::check(str_contains($html, 'content-access.css') && !str_contains($html, 'Geheimwort'), 'Gestaltung vom Kern, kein gesperrter Text');
    T::same('Article', $marked($graph($html))[0][0] ?? null, 'strukturierte Daten vom Kern');
    $list = $get('gast', '/blog')['body'];
    T::check(str_contains($list, 'cms-access-badge') && !str_contains($list, 'Geheimwort'), 'Kennzeichen über den Helfer');
});

// ── Browser ──────────────────────────────────────────────────────────────────────────────────────────────────
T::run('Browser bei 390 und 1280 Pixeln', static function () use ($site, $ids, $option): void {
    $node = trim((string) shell_exec('command -v node 2>/dev/null'));
    if ($node === '' || trim((string) shell_exec(escapeshellarg($node) . " -e \"require('playwright');console.log('ja')\" 2>/dev/null")) !== 'ja') {
        T::info('Browserteil übersprungen: node oder playwright fehlt');

        return;
    }
    foreach (['fremd', 'cms-default'] as $theme) {
        $option('active_theme', $theme);
        $lines = [];
        exec(implode(' ', array_map('escapeshellarg', [$node, __DIR__ . '/browser.cjs', $site->base, $theme, 'thema-leser', KENNWORT, (string) json_encode($ids), (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $lines, $code);
        $done = false;
        foreach ($lines as $line) {
            $result = json_decode($line, true);
            if (is_array($result) && isset($result['label'])) {
                T::check($result['ok'] === true, $result['label'], (string) ($result['detail'] ?? ''));
            } elseif (is_array($result) && isset($result['info'])) {
                T::info($result['info']);
            } else {
                $done = $done || $line === 'fertig';
            }
        }
        T::check($code === 0 && $done, "{$theme}: Ablauf vollständig", implode("\n", array_slice($lines, -8)));
    }
});

T::run('Protokoll', static function () use ($site): void {
    T::check(!preg_match('/PHP (?:Warning|Fatal|Deprecated|Notice)[^\n]*(?:access|Access|cms-default|SEO)[^\n]*/', $site->logs(), $found), 'keine Meldung aus den geänderten Dateien', $found[0] ?? '');
});

T::finish();
