<?php
/**
 * Zugriffsregeln auf der Website und in der Suche (Release 4.6.1; T461-62 bis 65, 68 bis 71, 76, 78, 84, 87, 90 bis 92, 97, 98, 100, 102):
 * Einzelansichten, Listen, Archive, Startseite, Suchseite mit und ohne Index, ältere Indizes und API, Kommentare und Kopfzeilen.
 * „Geheimwort“ steht nur im gesperrten Text, „Blockwort“ nur in Blöcken mit Regel, „Feldwort“ nur in einem gesperrten Feld.
 *
 * Aufruf: php TESTS/content-access-output/run.php [-v]   (braucht CMS_TEST_DB_HOST/CMS_TEST_DB_USER)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

const WOERTER = ['Geheimwort', 'Blockwort', 'Feldwort'];

T::$verbose = in_array('-v', $argv ?? [], true);
if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('accessoutput');
$pdo = $site->pdo();
$site->request('/');
$run = static function (string $code) use ($site): mixed {
    $output = $site->runPhp('require_once ' . var_export(dirname(__DIR__) . '/content-access/helfer.php', true) . ";\nrequire_once " . var_export(__DIR__ . '/daten.php', true) . ";\n"
        . "use CMS\\{Auth, Database, Hooks, Router}; use CMS\\Routing\\{ContentGate, RedirectGate}; use CMS\\Services\\{CommentService, SearchService}; use CMS\\Services\\Access\\{AccessDecision, AccessRuleRepository, ContentAccess};\nCMS\Bootstrap::instance();\n" . $code);
    $data = json_decode(explode('@@', $output)[1] ?? '', true);
    T::check($data !== null, 'Aufruf in der Installation', mb_substr($output, 0, 1500));

    return $data;
};
$clear = static function () use ($site): void {
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
};
$leaks = static fn (string $text): array => array_values(array_filter(WOERTER, static fn (string $word): bool => stripos($text, $word) !== false));

$pdo->exec('DELETE FROM cms_subscription_plans');
$pdo->exec("INSERT INTO cms_subscription_plans (id, name, slug, price_monthly, is_active) VALUES (42, 'Premium', 'premium', 9, 1)");
$pdo->exec("INSERT INTO cms_content_types (slug, label, settings_json, route_prefix) VALUES ('rezept', 'Rezepte', '{\"v\":1}', 'rezepte')");
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'content_additional_locales'");
$pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('content_additional_locales', '[\"fr\"]')");
$payer = $site->createUser('ausgabe-zahler', 'Passwort-123!');
$other = $site->createUser('ausgabe-leser', 'Passwort-123!');
$site->createUser('ausgabe-redaktion', 'Passwort-123!', 'editor');
$jars = ['gast' => null, 'ohne' => $site->login('ausgabe-leser', 'Passwort-123!'), 'mit' => $site->login('ausgabe-zahler', 'Passwort-123!'), 'redaktion' => $site->login('ausgabe-redaktion', 'Passwort-123!'),
    'admin' => $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD)];
T::check($jars['ohne'] !== null && $jars['mit'] !== null && $jars['redaktion'] !== null, 'zwei Mitglieder und eine Redakteurin angemeldet');
$get = static function (string $who, string $path) use ($site, $jars, $pdo): array {
    $pdo->exec('DELETE FROM cms_login_attempts'); // Begrenzung der Suche je Adresse

    return $site->request($path, $jars[$who]);
};
$control = static fn (array $response): string => strtolower(implode(', ', $response['headers']['cache-control'] ?? []));

/** Alle Listen der Website. */
$lists = ['Startseite' => '/', 'Blog' => '/blog', 'Kategorie' => '/kategorie/technik', 'Schlagwort' => '/tag/merkmal', 'Autor' => '/author/user-1', 'Typ' => '/rezepte', 'Fehlerseite' => '/gibt-es-nicht', 'Sitemap-Seite' => '/sitemap',
    'Blog englisch' => '/en/blog', 'Startseite französisch' => '/fr/blog'];

/** Anweisungen je Aufruf, am Server gezählt. Jede Seite wird vorher einmal aufgerufen, gemerkte Zahlen und Seiten stehen dann bereit. */
file_put_contents($site->dir . '/private/live-prepend.php', <<<'PHP'

register_shutdown_function(static function (): void {
    if (is_file(__DIR__ . '/zaehlen') && class_exists('CMS\Database', false)) {
        $row = CMS\Database::instance()->getPdo()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM);
        file_put_contents(__DIR__ . '/zaehlen', (string) $row[1]);
    }
});
PHP, FILE_APPEND);
// OPcache sieht die geänderte Datei erst nach einer Frist.
for ($wait = 0; $wait < 50 && (string) @file_get_contents($site->dir . '/private/zaehlen') === ''; $wait++) {
    usleep(200000);
    file_put_contents($site->dir . '/private/zaehlen', '');
    $site->request('/robots.txt');
}
$pages = ['Startseite' => '/', 'Blog' => '/blog', 'Kategorie' => '/kategorie/technik', 'Schlagwort' => '/tag/merkmal', 'Autor' => '/author/user-1', 'Beitrag' => 'url_teaser_de', 'Seite' => '/seite-regel', 'Typ' => '/rezepte',
    'Eintrag' => '/rezepte/rezept-regel', 'Blog englisch' => '/en/blog', 'Suche' => '/search?q=Geheimwort'];
$queries = static function (array $ids) use ($site, $get, $jars, $pages): array {
    $counts = [];
    $file = $site->dir . '/private/zaehlen';
    foreach ($pages as $name => $path) {
        foreach (array_keys($jars) as $who) {
            $get($who, $ids[$path] ?? $path);
            $numbers = [];
            foreach ([1, 2] as $_) {
                file_put_contents($file, '');
                $get($who, $ids[$path] ?? $path);
                $numbers[] = (int) file_get_contents($file);
            }
            unlink($file);
            $counts[$name][$who] = min($numbers);
        }
    }

    return $counts;
};

// ── Ohne Regel ───────────────────────────────────────────────────────────────────────────────────────────────
$ids = $run('Zugriff::leeren(); Zugriff::antworte(ausgabe_daten(false));');
$clear();

T::run('Ohne Regel bleibt alles öffentlich', static function () use ($get, $ids, $run): void {
    foreach ([$ids['url_teaser_de'], $ids['url_teaser_en'], '/seite-regel', '/rezepte/rezept-regel'] as $path) {
        $response = $get('gast', $path);
        T::check($response['status'] === 200 && str_contains($response['body'], 'Geheimwort'), "{$path}: voller Text", (string) $response['status']);
        T::check(!str_contains($response['body'], 'cms-access-notice'), "{$path}: kein Hinweis");
    }
    T::check(str_contains($get('gast', '/search?q=Geheimwort')['body'], 'Teasertitel'), 'Suche findet den Text');
    $counts = $run('Zugriff::als(0); $zeile = Zugriff::zeile(' . $ids['teaser'] . '); $zeilen = [$zeile]; $router = CMS\Router::instance(); $suche = SearchService::getInstance();
        Zugriff::antworte([
            "Urteil" => Zugriff::abfragen(static fn () => ContentGate::decide($zeile, "manage_posts", "post")),
            "Liste" => Zugriff::abfragen(static fn () => ContentAccess::redactRows($zeilen, "post")),
            "Treffer" => Zugriff::abfragen(static fn () => ContentAccess::readableIds([1, 2, 3], "post")),
            "verborgen" => Zugriff::abfragen(static fn () => ContentAccess::readableHidden("post")),
            "gleich" => ContentAccess::redactRows($zeilen, "post") === $zeilen ? 0 : 1,
            "Seite" => Zugriff::abfragen(static fn () => CMS\PageManager::instance()->getPageBySlug("seite-regel")) - 1,
            "Seite gleich" => CMS\PageManager::instance()->getPageBySlug("seite-regel") === CMS\PageManager::instance()->storedPageBySlug("seite-regel") ? 0 : 1,
        ]);');
    T::same(['Urteil' => 0, 'Liste' => 0, 'Treffer' => 0, 'verborgen' => 0, 'gleich' => 0, 'Seite' => 0, 'Seite gleich' => 0], $counts, 'keine Abfrage, dieselbe Zeile');
});

$bare = '$db = Database::instance(); foreach (["posts", "pages", "content_entries"] as $table) { $db->execute("UPDATE cms_{$table} SET custom_fields_json = NULL"); } $open = (string) json_encode(["blocks" => [["type" => "paragraph", "data" => ["text" => "Offenwort"]]]]); $db->execute("UPDATE cms_posts SET content = ?, content_en = ? WHERE slug = ?", [$open, $open, "offen"]); Zugriff::antworte($ids);';
$plain = $queries($ids);
$run('$ids = [1];' . $bare);
$clear();
$plainBare = $queries($ids);

// ── Mit Regel ────────────────────────────────────────────────────────────────────────────────────────────────
$ids = $run('Zugriff::leeren(); $ids = ausgabe_daten(true); Zugriff::abo(' . $payer . ', 42); Zugriff::merker(); Zugriff::antworte($ids);');
$clear();

T::run('T461-94 Zusätzliche Abfragen auf ganzen Seiten', static function () use ($queries, $plain, $plainBare, $ids, $run, $bare, $clear, $payer): void {
    $check = static function (string $label, array $before, array $ids, int $more) use ($queries): void {
        $differences = [];
        foreach ($queries($ids) as $name => $counts) {
            foreach ($counts as $who => $count) {
                // Administration: Kategorien und verborgene Inhalte. Suche: je weiterer Art die verborgenen Inhalte und die Treffer daraus.
                $limit = (['gast' => 3, 'admin' => 2][$who] ?? 5) + $more + ($name === 'Suche' ? 4 : 0);
                $differences[$name][$who] = $count - $before[$name][$who];
                T::check($before[$name][$who] > 0 && $differences[$name][$who] <= $limit, "{$label}, {$name}, {$who}: höchstens {$limit}", $before[$name][$who] . ' ohne Regeln, ' . $count . ' mit');
            }
        }
        T::info($label . ', zusätzlich: ' . json_encode($differences, JSON_UNESCAPED_UNICODE));
    };
    // Gesperrte Feldwerte brauchen die Feldgruppen und Felder, Blöcke mit „Nicht für“ auch beim Administrator Regeln und Pakete.
    $check('mit Feldern und Blockregeln', $plain, $ids, 2);
    $check('ohne Felder und Blockregeln', $plainBare, $run('Zugriff::leeren(); $ids = ausgabe_daten(true); Zugriff::abo(' . $payer . ', 42); Zugriff::merker(); ' . $bare), 0);
});
$ids = $run('Zugriff::leeren(); $ids = ausgabe_daten(true); Zugriff::abo(' . $payer . ', 42); Zugriff::merker(); Zugriff::antworte($ids);');
$clear();

T::run('T461-62, T461-63, T461-91 Einzelansichten', static function () use ($get, $ids, $leaks): void {
    foreach (['Beitrag' => [$ids['url_teaser_de'], 'Teasertitel'], 'Beitrag englisch' => [$ids['url_teaser_en'], 'Teasertitel english'], 'Beitrag französisch' => ['/fr/blog/titre-fr', 'Titre'],
        'Seite' => ['/seite-regel', 'Seitentitel'], 'Seite englisch' => ['/en/page-rule', 'Pagetitle'], 'Eintrag' => ['/rezepte/rezept-regel', 'Rezepttitel']] as $name => [$path, $title]) {
        foreach (['mit', 'gast', 'ohne'] as $who) {
            $response = $get($who, $path);
            T::same(200, $response['status'], "{$name}, {$who}: 200 unter {$path}");
            T::check(str_contains($response['body'], $title), "{$name}, {$who}: Titel");
            if ($who === 'mit') {
                T::check(str_contains($response['body'], 'Geheimwort') && !str_contains($response['body'], 'cms-access-notice'), "{$name}: voller Text mit Zugang");
            } else {
                T::same([], $leaks($response['body']), "{$name}, {$who}: kein Prüfwort im Quelltext");
                T::check(str_contains($response['body'], 'cms-access-notice') && str_contains($response['body'], 'Premium'), "{$name}, {$who}: Hinweis nennt das Paket");
            }
        }
    }
    T::check(!preg_match('/Min\. Lesezeit/', $get('gast', $ids['url_teaser_de'])['body']), 'keine Lesezeit bei gesperrtem Text');
});

T::run('T461-88 „Als Benutzer ansehen“ zeigt, was das Konto liest', static function () use ($site, $pdo, $ids, $leaks, $payer, $other): void {
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('view_as_enabled', '1', 1) ON DUPLICATE KEY UPDATE option_value = '1'");
    foreach (['mit Paket' => [$payer, true], 'ohne Paket' => [$other, false]] as $name => [$account, $reads]) {
        $jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
        T::check(str_contains($site->request($ids['url_teaser_de'], $jar)['body'], 'Geheimwort'), "{$name}: vorher liest die Administration alles");
        $path = '/admin/users?action=edit&id=' . $account;
        $token = LiveSite::csrfToken($site->request($path, $jar)['body'], 'name="username"');
        $start = $site->request($path, $jar, ['csrf_token' => $token, 'action' => 'view_as', 'id' => (string) $account, 'view_as_reason' => 'Prüfung der Ansicht', 'view_as_password' => LiveSite::ADMIN_PASSWORD]);
        T::same([303, '/'], [$start['status'], (string) parse_url($start['location'], PHP_URL_PATH)], "{$name}: Ansicht gestartet");
        foreach ([$ids['url_teaser_de'], '/seite-regel', '/rezepte/rezept-regel'] as $address) {
            $body = $site->request($address, $jar)['body'];
            T::same([$reads, !$reads], [str_contains($body, 'Geheimwort'), str_contains($body, 'cms-access-notice')], "{$name}: {$address}");
            T::check($reads || $leaks($body) === [], "{$name}: {$address} ohne Prüfwort");
        }
        T::same($reads ? 200 : 403, $site->request($ids['url_privat_de'], $jar)['status'], "{$name}: verborgener Beitrag");
    }
    $pdo->exec("UPDATE cms_settings SET option_value = '0' WHERE option_name = 'view_as_enabled'");
});

T::run('T461-76 kein PDF ohne Zugang', static function () use ($get, $ids, $leaks): void {
    foreach ([$ids['url_teaser_de'], '/seite-regel', '/rezepte/rezept-regel'] as $path) {
        $get('mit', $path . '?pdf=1');
        $response = $get('gast', $path . '?pdf=1');
        T::check(!str_contains(implode('', $response['headers']['content-type'] ?? []), 'pdf') && !str_starts_with($response['body'], '%PDF'), "{$path}: kein PDF für Gäste");
        T::same([], $leaks($response['body']), "{$path}: kein Prüfwort");
    }
});

T::run('T461-68, T461-100 Privat mit Regel', static function () use ($get, $ids, $control): void {
    foreach (['Beitrag' => [$ids['url_privat_de'], 'Privattitel'], 'Beitrag englisch' => [$ids['url_privat_en'], 'Privattitel'], 'Seite' => ['/seite-privat', 'Seiteprivat'],
        'Seite englisch' => ['/en/page-private', 'Pageprivate'], 'Eintrag' => ['/rezepte/rezept-privat', 'Rezeptprivat']] as $name => [$path, $title]) {
        $guest = $get('gast', $path);
        T::same(302, $guest['status'], "{$name}, Gast: zur Anmeldung");
        T::check(!str_contains($guest['location'] . $guest['body'], $title) && str_ends_with($guest['location'], rawurlencode($path)), "{$name}, Gast: kein Titel, zurück nur zur aufgerufenen Adresse", $guest['location']);
        $denied = $get('ohne', $path);
        T::same(403, $denied['status'], "{$name}, ohne Recht: 403");
        T::check(!str_contains($denied['body'], $title), "{$name}, ohne Recht: kein Titel");
        T::check(str_contains($control($denied), 'no-store') && str_contains($control($denied), 'private'), "{$name}, 403: nicht speichern", $control($denied));
        $full = $get('mit', $path);
        T::check($full['status'] === 200 && str_contains($full['body'], 'Geheimwort'), "{$name}, mit Recht: Inhalt", (string) $full['status']);
    }
    // Die deutsche Adresse unter /en und umgekehrt: Die Umleitung nennt den anderen Slug.
    foreach (['/en/seite-privat' => 'page-private', '/page-private' => 'seite-privat', str_replace('privat-regel-en', 'privat-regel', $ids['url_privat_en']) => 'privat-regel-en', '/privat-regel' => $ids['url_privat_de'], '/blog/privat-regel-en' => '/en/blog'] as $path => $target) {
        foreach (['gast', 'ohne'] as $who) {
            $response = $get($who, $path);
            T::check(in_array($response['status'], [302, 403, 404], true) && !str_contains(urldecode($response['location']), $target), "{$path}, {$who}: Umleitung verrät nichts", $response['status'] . ' ' . $response['location']);
        }
    }
    foreach (['gast', 'ohne', 'mit'] as $who) {
        $response = $get($who, $ids['url_privat_geplant_de']);
        T::check($response['status'] !== 200 && !str_contains($response['body'], 'Kommtnoch'), "vor dem Termin auch mit Recht nicht lesbar, {$who}", (string) $response['status']);
    }
});

T::run('T461-69 Privat ohne Regel wie bisher', static function () use ($get, $ids): void {
    T::same(302, $get('gast', $ids['url_privat_ohne_de'])['status'], 'Gast: Anmeldung');
    T::same(200, $get('ohne', $ids['url_privat_ohne_de'])['status'], 'jedes Mitglied liest ihn');
    T::check(!str_contains($get('mit', '/blog')['body'], 'Altprivat'), 'steht weiter in keiner Liste');
});

T::run('Listen, Archive, Startseite, Fehlerseite', static function () use ($get, $lists, $leaks, $clear): void {
    foreach (['mit', 'gast', 'ohne'] as $who) {
        foreach ($lists as $name => $path) {
            $response = $get($who, $path);
            T::check($response['status'] < 500, "{$name}, {$who}: kein Fehler", (string) $response['status']);
            T::same([], $who === 'mit' ? array_diff($leaks($response['body']), ['Geheimwort', 'Blockwort']) : $leaks($response['body']), "{$name}, {$who}: kein Prüfwort");
            T::check(!str_contains($response['body'], 'Kommtnoch') && !str_contains($response['body'], 'Altprivat'), "{$name}, {$who}: nichts Geplantes oder Privates ohne Regel");
        }
        foreach (['/', '/blog', '/kategorie/technik', '/tag/merkmal', '/author/user-1'] as $path) {
            $body = $get($who, $path)['body'];
            T::check(str_contains($body, 'Teasertitel'), "{$path}, {$who}: Teaser genannt");
            T::same($who === 'mit', str_contains($body, 'Privattitel'), "{$path}, {$who}: verborgener Beitrag nur für Berechtigte");
        }
        $types = $get($who, '/rezepte')['body'];
        T::check(str_contains($types, 'Rezepttitel') && str_contains($types, 'Rezeptprivat') === ($who === 'mit'), "eigener Typ, {$who}");
    }
    T::check(str_contains($get('gast', '/blog')['body'], 'meridian-access-badge') && !str_contains($get('mit', '/blog')['body'], 'meridian-access-badge'), 'Kennzeichen nur ohne Zugang');
});

T::run('Blättern zählt verborgene Beiträge mit', static function () use ($run, $ids, $pdo, $get, $payer): void {
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_posts_per_page' OR option_name = 'posts_per_page'");
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('posts_per_page', '1'), ('setting_posts_per_page', '1')");
    foreach (['gast' => 2, 'mit' => 3] as $who => $expected) {
        foreach (['/blog', '/kategorie/technik', '/tag/merkmal'] as $path) {
            $titles = [];
            for ($page = 1; $page <= 4; $page++) {
                $response = $get($who, $path . '?page=' . $page);
                preg_match('#<main.*?</main>#s', $response['body'], $main);
                $titles[] = $response['status'] === 200 ? implode('', array_filter(['Offentitel', 'Teasertitel', 'Privattitel'], static fn (string $title): bool => preg_match('/(?:class="(?:article-title|card-title|hero-title)[^>]*>|<h[123][^>]*>)\s*(?:<a[^>]*>)?\s*' . $title . '/', $main[0] ?? $response['body']) === 1)) : '';
            }
            T::same($expected, count(array_filter(array_unique($titles))), "{$path}, {$who}: {$expected} Beiträge auf einzelnen Seiten", implode(' | ', $titles));
        }
    }
    $pdo->exec("DELETE FROM cms_settings WHERE option_name IN ('posts_per_page', 'setting_posts_per_page')");
});

$search = static function (string $label) use ($get): void {
    foreach (['Geheimwort', 'Feldwort', 'Blockwort'] as $word) {
        foreach (['', '&type=posts', '&type=pages'] as $scope) {
            foreach (['gast', 'ohne'] as $who) {
                $response = $get($who, '/search?q=' . $word . $scope);
                T::check($response['status'] === 200 && !preg_match('/Teasertitel|Seitentitel|Rezepttitel|Privattitel|Seiteprivat|Rezeptprivat/', $response['body']), "{$label}: „{$word}“{$scope}, {$who}: kein Treffer", (string) $response['status']);
            }
        }
    }
    $page = $get('mit', '/search?q=Geheimwort')['body'];
    foreach (['Teasertitel', 'Seitentitel', 'Rezepttitel', 'Privattitel', 'Seiteprivat', 'Rezeptprivat'] as $title) {
        T::check(str_contains($page, $title), "{$label}: Zugang findet „{$title}“");
    }
    T::check(!str_contains($page, 'Kommtnoch'), "{$label}: vor dem Termin kein Treffer");
    T::check(str_contains($get('mit', '/search?q=Feldwort')['body'], 'Teasertitel'), "{$label}: Zugang findet das Feld");
    foreach (['Teaserfeld' => 'Teasertitel', 'Teasertitel' => 'Teasertitel', 'Seitentitel' => 'Seitentitel', 'Rezepttitel' => 'Rezepttitel'] as $word => $title) {
        $body = $get('gast', '/search?q=' . $word)['body'];
        T::check(preg_match('#<a[^>]*href="[^"]+"[^>]*>\s*(?:<mark[^>]*>)?' . $title . '#', $body) === 1, "{$label}: Gast findet „{$word}“ über Titel oder freies Feld");
        T::check(!str_contains($body, 'Geheimwort') && !str_contains($body, 'Feldwort'), "{$label}: Ausschnitt ohne Text");
    }
    T::check(!preg_match('#href="[^"]*(?:privat-regel|rezept-privat)#', $get('gast', '/search?q=Privattitel')['body'] . $get('ohne', '/search?q=Rezeptprivat')['body']), "{$label}: verborgener Titel nicht gefunden");
    T::check(!str_contains($get('gast', '/en/search?q=Geheimwort')['body'] . $get('gast', '/fr/search?q=Geheimwort')['body'], 'Teasertitel'), "{$label}: auch nicht in den Sprachfassungen");
    T::check(str_contains($get('mit', '/en/search?q=Geheimwort')['body'], 'Teasertitel english'), "{$label}: englisch mit Zugang");
};

T::run('T461-70, T461-71 Suche ohne Index', static function () use ($search, $run): void {
    $run('ausgabe_index_weg(); Zugriff::antworte(1);');
    // Eigene Typen sucht die Website nur über den Index; der Aufbau gehört deshalb zum Typ.
    $run('$s = SearchService::getInstance(); $p = CMS\Services\Search\SearchIndexService::getInstance()->providers()["rezept"]; foreach (["de", "en", "fr"] as $l) { $s->createDocumentIndex("rezept", $l); $s->writeDocuments("rezept", $l, $p->documents($l, 0, 50), true); $s->activateDocumentIndex("rezept", $l); } Zugriff::antworte(1);');
    $search('ohne Index');
});
T::run('T461-70, T461-71 Suche mit Index', static function () use ($search, $run): void {
    T::check($run('Zugriff::antworte(ausgabe_index());') > 3, 'Index gebaut');
    $search('Index');
});
T::run('Suche mit einem Index von vor 4.6.1', static function () use ($search, $run): void {
    $run('Zugriff::antworte(ausgabe_index(2));');
    $search('Index Format 2');
    T::same([true, true], $run('$s = SearchService::getInstance(); Zugriff::antworte([$s->documentIndexStats("post", "de")["outdated"], $s->documentCandidateIds("post", "de", ["geheimwort"]) !== null]);'), 'Neuaufbau empfohlen, Vorauswahl bleibt');
    $run('Zugriff::antworte(ausgabe_index());');
});

T::run('Index mit getrenntem Feld', static function () use ($run, $ids): void {
    $data = $run('$s = SearchService::getInstance(); $w = static fn (string $wort, ?Closure $lesbar = null): array => array_keys($s->searchDocumentIndex("post", "de", explode(" ", $wort), 50, $lesbar));
        $keine = static fn (array $ids): array => [];
        Zugriff::antworte([$w("geheimwort"), $w("geheimwort", $keine), $w("teasertitel", $keine), $w("teasertitel geheimwort", $keine), $w("teaserfeld", $keine), $w("blockwort"), $s->documentIndexStats("post", "de")["outdated"]]);');
    T::check(in_array($ids['teaser'], $data[0], true) && !in_array($ids['privat'], $data[0], true), 'Text im Index, Verborgenes nicht', json_encode($data[0]));
    T::same([[], [$ids['teaser']], [], [$ids['teaser']], [], false], array_slice($data, 1), 'Treffer im Text zählen nur mit Leserecht, Titel und freies Feld immer, Blöcke mit Regel nie');
    $removed = $run('$s = SearchService::getInstance(); $s->removeDocuments("post", "de", [' . $ids['teaser'] . ']); $r = $s->searchDocumentIndex("post", "de", ["teasertitel"]) + $s->searchDocumentIndex("post", "de", ["feldwort"]); ausgabe_index(); Zugriff::antworte(array_keys($r));');
    T::same([], $removed, 'Entfernen nimmt beide Felder heraus');
});

T::run('T461-84 Suche im Archiv', static function () use ($get): void {
    foreach (['/kategorie/technik', '/tag/merkmal'] as $path) {
        foreach (['Geheimwort', 'Blockwort', 'Feldwort'] as $word) {
            foreach (['gast', 'ohne'] as $who) {
                $body = $get($who, "{$path}?q={$word}")['body'];
                preg_match('#<main.*?</main>#s', $body, $main);
                T::check(!preg_match('#<h[123][^>]*>\s*(?:<a[^>]*>)?\s*(?:Teasertitel|Privattitel|Offentitel)#', explode('class="sidebar', $main[0] ?? $body)[0]), "{$path}, „{$word}“, {$who}: kein Treffer");
            }
        }
        T::check(str_contains(explode('class="sidebar', $get('mit', "{$path}?q=Geheimwort")['body'])[0], 'Privattitel'), "{$path}: Zugang findet auch Verborgenes");
    }
});

T::run('Ältere Indizes pages und posts', static function () use ($run, $ids, $payer): void {
    $data = $run('$s = SearchService::getInstance(); $s->buildIndex("posts"); $s->buildIndex("pages"); $r = [];
        foreach ([0, ' . $payer . '] as $konto) { Zugriff::als($konto);
            foreach (["Geheimwort", "Teasertitel", "Blockwort"] as $wort) { $t = $s->search($wort, "posts"); $r[] = [in_array(' . $ids['teaser'] . ', array_map("intval", $t["ids"]), true), count($t["ids"]) === $t["hits"]]; }
            $alle = $s->searchAll("Teasertitel"); $r[] = str_contains(json_encode($alle), "Geheimwort"); $r[] = count($s->search("Geheimwort", "pages")["ids"]);
        } Zugriff::antworte($r);');
    T::same([[false, true], [true, true], [false, true], false, 0], array_slice($data, 0, 5), 'Gast: nur der Titel, ehrliche Trefferzahl, kein Text');
    T::same([true, true], [$data[5][0], $data[6][0]], 'Zugang findet Text und Titel');
    T::same([true, 1], [$data[8], $data[9]], 'Zugang bekommt den Text');
});

T::run('T461-87 Kommentare', static function () use ($get, $site, $jars, $ids, $run, $pdo, $payer, $other): void {
    T::check(!str_contains($get('gast', $ids['url_teaser_de'])['body'] . $get('ohne', $ids['url_teaser_de'])['body'], 'Kommentarwort'), 'ohne Zugang nicht sichtbar');
    T::check(str_contains($get('mit', $ids['url_teaser_de'])['body'], 'Kommentarwort') && str_contains($get('gast', $ids['url_offen_de'])['body'], 'Kommentarwort'), 'mit Zugang und beim freien Beitrag sichtbar');
    $data = $run('$k = CommentService::getInstance(); $r = []; foreach ([0, ' . $other . ', ' . $payer . '] as $konto) { Zugriff::als($konto); foreach ([' . $ids['teaser'] . ', ' . $ids['privat'] . ', ' . $ids['offen'] . ', ' . $ids['privat_geplant'] . '] as $n => $id) {
        $r[$konto][] = [$k->countApprovedForPost($id), count($k->getApprovedForPost($id)), $k->pageForComment($id, [' . $ids['kommentar_teaser'] . ', ' . $ids['kommentar_privat'] . ', ' . $ids['kommentar_offen'] . ', 0][$n]), (new ReflectionMethod($k, "isCommentablePost"))->invoke($k, $id)];
    } } Zugriff::antworte($r);');
    foreach ([0, $other] as $account) {
        T::same([[0, 0, 0, false], [0, 0, 0, false], [1, 1, 1, true], [0, 0, 0, false]], $data[$account] ?? null, $account === 0 ? 'Gast' : 'ohne Recht');
    }
    T::same([[1, 1, 1, true], [1, 1, 1, true], [1, 1, 1, true], [0, 0, 0, false]], $data[$payer] ?? null, 'mit Recht, vor dem Termin nicht');
    $before = (int) $pdo->query('SELECT COUNT(*) FROM cms_comments')->fetchColumn();
    foreach (['gast', 'ohne'] as $who) {
        $response = $site->request('/comments/post', $jars[$who], ['post_id' => (string) $ids['privat'], 'comment' => 'Text', 'csrf_token' => 'x']);
        T::check(!str_contains($response['location'], 'privat'), "Umleitung nach dem Senden nennt die Adresse nicht, {$who}", $response['location']);
    }
    T::same($before, (int) $pdo->query('SELECT COUNT(*) FROM cms_comments')->fetchColumn(), 'nichts gespeichert');
});

T::run('T461-78 Blöcke', static function () use ($get, $ids): void {
    foreach (['gast' => [false, true], 'mit' => [true, false]] as $who => $expected) {
        $body = $get($who, $ids['url_offen_de'])['body'];
        T::same([true, ...$expected], [str_contains($body, 'Offenwort'), str_contains($body, 'Blockwort'), str_contains($body, 'Gegenwort')], "freier Text, „nur für“, „nicht für“: {$who}");
    }
});

T::run('T461-92 Kopfzeilen', static function () use ($get, $ids, $control): void {
    foreach ([$ids['url_teaser_de'], '/seite-regel', '/rezepte/rezept-regel'] as $path) {
        $guest = $get('gast', $path);
        T::check(str_contains($control($guest), 'public'), "{$path}: Teaser für Gäste öffentlich", $control($guest));
        $member = $get('mit', $path);
        T::check(str_contains($control($member), 'private') && str_contains($control($member), 'no-store') && !isset($member['headers']['etag']), "{$path}: Mitglied private, no-store", $control($member));
    }
});

T::run('T461-70, T461-98 Ältere API', static function () use ($get, $leaks): void {
    T::same(401, $get('gast', '/api/v1/pages/seite-regel')['status'], 'Gast wie bisher 401');
    foreach (['ohne', 'mit'] as $who) {
        $single = $get($who, '/api/v1/pages/seite-regel');
        T::same([], $leaks($single['body']), "Seite, {$who}: ohne Text");
        T::check(str_contains($single['body'], 'Seitentitel') && str_contains($single['body'], '"access_state":"teaser"'), "Seite, {$who}: Titel und Zustand", $single['status'] . ' ' . mb_substr($single['body'], 0, 300));
        T::check(!str_contains($get($who, '/api/v1/pages/seite-privat')['body'], 'Seiteprivat'), "verborgene Seite, {$who}");
        T::check(!str_contains($get($who, '/api/v1/pages?q=Geheimwort')['body'], 'Seitentitel'), "Suche nach dem Text, {$who}: kein Treffer");
        $found = $get($who, '/api/v1/pages?q=Seitentitel')['body'];
        T::check(str_contains($found, 'Seitentitel') && $leaks($found) === [] && !str_contains($found, 'access_rule'), "Suche nach dem Titel, {$who}: Treffer ohne Text", mb_substr($found, 0, 300));
    }
});

T::run('Zweite Sicherung: prepareRenderableContent()', static function () use ($run, $ids, $payer): void {
    $data = $run('$r = []; $router = Router::instance(); foreach ([0, ' . $payer . '] as $konto) { Zugriff::als($konto); foreach ([["post", ' . $ids['teaser'] . ', "posts"], ["page", ' . $ids['seite'] . ', "pages"], ["rezept", ' . $ids['rezept'] . ', "content_entries"], ["post", ' . $ids['offen'] . ', "posts"]] as [$typ, $id, $tabelle]) {
        $html = $router->prepareRenderableContent((string) Zugriff::zeile($id, $tabelle)["content"], $typ, $id); $r[$konto][] = [str_contains($html, "Geheimwort"), str_contains($html, "Blockwort")]; } } Zugriff::antworte($r);');
    T::same([[false, false], [false, false], [false, false], [false, false]], $data[0] ?? null, 'ein Aufrufer ohne eigene Prüfung zeigt Gästen nichts');
    T::same([[true, false], [true, false], [true, false], [false, true]], $data[$payer] ?? null, 'mit Recht der Text');
});

T::run('Umleitungen und Urteil', static function () use ($run, $ids, $payer, $other): void {
    $data = $run('$r = []; foreach ([0, ' . $other . ', ' . $payer . '] as $konto) { Zugriff::als($konto); foreach (["privat", "privat_geplant", "teaser"] as $name) { $id = ["privat" => ' . $ids['privat'] . ', "privat_geplant" => ' . $ids['privat_geplant'] . ', "teaser" => ' . $ids['teaser'] . '][$name];
        $voll = ContentGate::decide(Zugriff::zeile($id), "manage_posts", "post"); $knapp = ContentGate::decide(["id" => $id, "status" => Zugriff::zeile($id)["status"], "published_at" => Zugriff::zeile($id)["published_at"]], "manage_posts", "post"); $r[$konto][$name] = [$voll, $voll === $knapp]; } }
        Zugriff::antworte([$r, RedirectGate::DENIED]);');
    T::same([['privat' => ['login', true], 'privat_geplant' => ['login', true], 'teaser' => ['public', true]], ['forbidden', true], ['deny', true], ['member', true], ['deny', true], 'denied'],
        [$data[0][0] ?? null, $data[0][$other]['privat'] ?? null, $data[0][$other]['privat_geplant'] ?? null, $data[0][$payer]['privat'] ?? null, $data[0][$payer]['privat_geplant'] ?? null, $data[1]], 'Gast, ohne Recht, mit Recht; T461-97: fehlende Spalten nachgelesen');
});

T::run('T461-98 Rolle mit Bereich', static function () use ($run, $get, $ids, $leaks): void {
    $path = $run('$news = Zugriff::kategorie("News"); $id = Zugriff::inhalt(["title" => "Newstitel", "slug" => "news-regel", "excerpt" => "", "category_id" => $news, "access_rule_id" => ' . $ids['regel'] . ']);
        foreach (["post" => $news, "page" => 0] as $typ => $kategorie) {
            $bereich = Zugriff::einfuegen("role_content_rules", ["role" => "editor", "content_type" => $typ, "name" => "News", "category_mode" => "selected", "include_children" => 1, "actions" => "view,edit", "created_at" => "2027-01-01", "updated_at" => "2027-01-01"]);
            Zugriff::einfuegen("role_content_rule_categories", ["rule_id" => $bereich, "category_id" => $kategorie ?: 999]);
        }
        Zugriff::merker(); ausgabe_index(); Zugriff::antworte(parse_url(CMS\Services\PermalinkService::getInstance()->buildPostUrl(Zugriff::zeile($id), "de"), PHP_URL_PATH));');
    T::check(str_contains($get('redaktion', $path)['body'], 'Geheimwort'), 'im Bereich voller Text');
    T::same([], $leaks($get('redaktion', $ids['url_teaser_de'])['body']), 'außerhalb Teaser');
    T::same(403, $get('redaktion', $ids['url_privat_de'])['status'], 'verborgener Beitrag außerhalb: 403');
    $search = $get('redaktion', '/search?q=Geheimwort')['body'];
    T::same([true, false, false], [str_contains($search, 'Newstitel'), str_contains($search, 'Teasertitel'), str_contains($search, 'Privattitel')], 'Suche nur im Bereich');
    $api = $get('redaktion', '/api/v1/pages/seite-regel');
    T::check($api['status'] === 200 && $leaks($api['body']) === [], 'ältere API: Seite außerhalb ohne Text', $api['status'] . ' ' . mb_substr($api['body'], 0, 300));
});

T::run('T461-84 Filter verschärft überall', static function () use ($run, $ids, $payer): void {
    $data = $run('Hooks::addFilter(ContentAccess::FILTER, static fn (AccessDecision $d): AccessDecision => $d->withState(AccessDecision::TEASER)); Zugriff::als(' . $payer . ');
        $zeile = ContentAccess::redact(Zugriff::zeile(' . $ids['teaser'] . '), "post"); Zugriff::antworte([$zeile["access_state"], (string) $zeile["content"], CommentService::getInstance()->countApprovedForPost(' . $ids['teaser'] . ')]);');
    T::same(['teaser', '', 0], $data, 'Text und Kommentare gesperrt');
});

T::run('T461-84 Filter verbirgt ganz: Verweisfeld, Menü, Seitenübersicht', static function () use ($run, $ids): void {
    // Je Konto erst ohne, dann mit Filter. Die Ziele sind veröffentlicht, der Filter macht daraus „nichts zeigen“.
    $data = $run('if (!function_exists("meridian_html_sitemap_pages")) { require_once CMS\\ThemeManager::instance()->getThemePath() . "/functions.php"; }
        $lies = static function (): array {
            $fields = CMS\\Services\\Content\\CustomFields\\CustomFieldReferences::getInstance(); $fields->forget();
            (new ReflectionProperty(CMS\\Services\\Content\\Translation\\MenuLocalizer::class, "resolved"))->setValue(null, []);
            $links = array_column($fields->links(["post:' . $ids['teaser'] . '", "page:' . $ids['seite'] . '", "rezept:' . $ids['rezept'] . '"], "de"), "title");
            return [$links, CMS\\Services\\Content\\Translation\\MenuLocalizer::localize([["label" => "Seite", "url" => "/seite-regel"]], "en")[0]["url"], in_array("Seitentitel", array_column(meridian_html_sitemap_pages(), "title"), true)];
        };
        Zugriff::als(0); $ohne = $lies(); Hooks::addFilter(ContentAccess::FILTER, static fn (AccessDecision $d): AccessDecision => $d->withState(AccessDecision::DENIED)); Zugriff::antworte([$ohne, $lies()]);');
    T::same([['Teasertitel', 'Seitentitel', 'Rezepttitel'], '/en/page-rule', true], $data[0] ?? null, 'ohne Filter bleiben Titel und Adresse');
    T::same([[], '/seite-regel', false], $data[1] ?? null, 'mit Filter fehlen sie');
});

T::run('Lesedienste des Kerns für Themes und Plugins geben gesperrten Text nicht heraus', static function () use ($run, $ids, $payer, $other): void {
    $result = $run('$ids = ' . var_export($ids, true) . '; $pages = CMS\PageManager::instance(); $entries = CMS\Services\Content\Types\ContentEntryRepository::getInstance(); $reader = CMS\Services\Content\Translation\EnglishTextReader::class;
        $type = CMS\Services\Content\Types\ContentTypeRepository::getInstance()->byKey("rezept");
        $db = Database::instance(); $pages->captureRevision($ids["seite"]);
        $ways = [
            "Seite" => static fn () => $pages->getPage($ids["seite"]),
            "Seite nach Adresse" => static fn () => $pages->getPageBySlug("seite-regel"),
            "Seite englisch" => static fn () => $pages->getPageBySlug("page-rule", "en"),
            "private Seite" => static fn () => $pages->getPageBySlug("seite-privat"),
            "Revisionen" => static fn () => $pages->getRevisions($ids["seite"]),
            "Eintrag" => static fn () => $entries->find($type, $ids["rezept"]),
            "Eintrag nach Adresse" => static fn () => $entries->findBySlug($type, "rezept-regel", "de"),
            "Einträge" => static fn () => $entries->listPublic($type, "de", 0, 10),
            "Englisch" => static fn () => $reader::find("post", $ids["teaser"], ["title", "content"], ["status", "content"]),
            "Englisch gesucht" => static fn () => $reader::match("page", "slug", "page-rule", ["content", "custom_fields_json"]),
        ];
        $out = [];
        foreach ([0, ' . $other . ', ' . $payer . ', 1] as $who) {
            Zugriff::als($who);
            foreach ($ways as $name => $way) { $out[$who][$name] = preg_match("/Geheimwort|Feldwort/", (string) json_encode($way(), JSON_UNESCAPED_UNICODE)) === 1; }
        }
        Zugriff::als(0);
        $out["titel"] = [$pages->getPage($ids["seite"])["title"], $pages->getPage($ids["seite_privat"])["title"], $pages->getPage(999999)];
        $out["kern"] = str_contains((string) $pages->storedPageBySlug("seite-regel")["content"], "Geheimwort");
        Zugriff::antworte($out);');
    foreach ([0 => 'Gast', $other => 'ohne Zugang'] as $who => $label) {
        T::same([], array_keys(array_filter($result[$who] ?? ['fehlt' => true])), "{$label}: auf keinem Weg gesperrter Text");
    }
    foreach ([$payer => 'mit Zugang', 1 => 'Administration'] as $who => $label) {
        T::same([], array_keys(array_filter($result[$who] ?? ['fehlt' => false], static fn (bool $found): bool => !$found)), "{$label}: auf jedem Weg der ganze Text");
    }
    T::same(['Seitentitel', '', null], $result['titel'] ?? null, 'Titel bleibt beim Teaser, verborgen fehlt er, unbekannt ist null');
    T::same(true, $result['kern'] ?? null, 'der Kern liest auf eigenem Weg den ganzen Text');
});

T::run('Gelesen, geändert, gespeichert: geschwärzter Text überschreibt den gespeicherten nicht', static function () use ($run, $ids): void {
    $result = $run('$id = ' . $ids['seite'] . '; $post = ' . $ids['teaser'] . '; $pages = CMS\PageManager::instance(); $db = Database::instance(); $stored = static fn (): array => Zugriff::zeile($id, "pages");
        $before = $stored(); $english = Zugriff::zeile($post);
        Zugriff::als(0);
        $page = $pages->getPage($id);
        $ok = $pages->updatePage($id, ["title" => "Neuer Titel", "content" => $page["content"], "content_en" => $page["content_en"], "custom_fields_json" => $page["custom_fields_json"]]);
        $after = $stored();
        $text = CMS\Services\Content\Translation\EnglishTextReader::find("post", $post, ["title", "content"])["english"];
        $en = CMS\Services\Content\Translation\EnglishTextWriter::update("post", $post, ["title" => "New title"] + $text);
        $afterPost = Zugriff::zeile($post);
        $blocks = (string) json_encode(["blocks" => [["type" => "paragraph", "data" => ["text" => "Offen"]], ["type" => "paragraph", "data" => ["text" => "Blockwort"], "tunes" => ["cmsAccess" => ["rule" => ' . $ids['regel'] . ', "mode" => "only"]]]]]);
        $db->execute("UPDATE cms_pages SET access_rule_id = 0, content = ? WHERE id = ?", [$blocks, $id]);
        $seen = $pages->getPage($id)["content"];
        $lost = $pages->updatePage($id, ["content" => str_replace("Offen", "Anders", $seen)]);
        $kept = $stored()["content"] === $blocks;
        $db->execute("UPDATE cms_pages SET access_rule_id = ?, content = ?, title = ? WHERE id = ?", [' . $ids['regel'] . ', $before["content"], $before["title"], $id]);
        $db->execute("UPDATE cms_posts SET title_en = ? WHERE id = ?", [$english["title_en"], $post]);
        Zugriff::antworte([$ok, $after["title"], $after["content"] === $before["content"] && $after["content_en"] === $before["content_en"] && $after["custom_fields_json"] === $before["custom_fields_json"],
            $en, $afterPost["title_en"], $afterPost["content_en"] === $english["content_en"], str_contains($seen, "Blockwort"), $lost, $kept]);');
    T::same([true, 'Neuer Titel', true], array_slice($result, 0, 3), 'Seite: Titel geändert, Texte und Felder unberührt');
    T::same([true, 'New title', true], array_slice($result, 3, 3), 'englischer Text: Titel geändert, Text unberührt');
    T::same([false, false, true], array_slice($result, 6), 'unsichtbarer Block: nicht geliefert, Speichern ohne ihn abgelehnt, Text unverändert');
});

T::run('S461-35 Sperren in derselben Sekunde', static function () use ($run, $site, $ids, $pdo): void {
    // Erst ist die Seite öffentlich. Die Inhaltsversion steht schon auf der laufenden Sekunde.
    $version = static fn (): int => (int) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = 'site_content_version'")->fetchColumn();
    $run('Zugriff::antworte(AccessRuleRepository::getInstance()->assign("page", [' . $ids['seite'] . '], 0, 1));');
    $pdo->prepare("UPDATE cms_settings SET option_value = ? WHERE option_name = 'site_content_version'")->execute([(string) ($now = time() + 600)]);
    $open = $site->request('/seite-regel');
    T::check(str_contains($open['body'], 'Geheimwort') && isset($open['headers']['etag'][0], $open['headers']['last-modified'][0]), 'erst für alle lesbar', (string) $open['status']);
    $run('Zugriff::antworte(AccessRuleRepository::getInstance()->assign("page", [' . $ids['seite'] . '], ' . $ids['regel'] . ', 1));');
    T::check($version() > $now, 'die Inhaltsversion steigt auch ohne Abstand', (string) ($version() - $now));
    foreach (['If-None-Match' => 'etag', 'If-Modified-Since' => 'last-modified'] as $header => $source) {
        $answer = $site->request('/seite-regel', null, null, [$header . ': ' . $open['headers'][$source][0]]);
        T::check($answer['status'] === 200 && !str_contains($answer['body'], 'Geheimwort'), "{$header}: neuer Stand statt 304", (string) $answer['status']);
    }
});

T::run('Vor dem Datenbank-Update', static function () use ($site, $pdo, $lists, $ids, $run, $clear): void {
    foreach (['posts', 'pages', 'content_entries', 'post_categories'] as $table) {
        $pdo->exec("ALTER TABLE cms_{$table} DROP COLUMN access_rule_id");
    }
    $pdo->exec('DROP TABLE cms_access_rule_conditions, cms_access_rules');
    $clear();
    foreach ([...$lists, $ids['url_teaser_de'], '/seite-regel', '/rezepte/rezept-regel', '/search?q=Geheimwort', '/blog?q=Geheimwort'] as $path) {
        $status = $site->request($path)['status'];
        T::check($status < 500, "{$path}: kein Fehler 500", (string) $status);
    }
});

T::check(!preg_match('/PHP (?:Fatal|Warning|Deprecated|Notice)/', $site->logs()), 'keine Meldungen im Protokoll', mb_substr(implode("\n", preg_grep('/PHP (?:Fatal|Warning|Deprecated|Notice)/', explode("\n", $site->logs())) ?: []), 0, 2000));
$site->stop();
T::finish();
