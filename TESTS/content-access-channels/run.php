<?php
/**
 * Zugriffsregeln auf den Wegen außerhalb der Website-Seiten (Release 4.6.1; T461-61, 72 bis 77, 79, 91, 93, 102): Feed, Sitemaps, llms.txt,
 * Meldedienste, öffentliche API, Newsletter, Tabellen und ihr Export, wiederverwendbare Blöcke, Wissensdatenbank, PDF, Vorschau-Links und
 * abgeleitete Angaben. Das Prüfwort steht nur im gesperrten Text, ein zweites nur in Blöcken mit Regel. Gemeinsame Antworten füllt zuerst
 * jemand mit Zugang.
 *
 * Aufruf: php TESTS/content-access-channels/run.php [-v]   (braucht CMS_TEST_DB_HOST/CMS_TEST_DB_USER)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

const WORT = 'Geheimwort';
const BLOCK = 'Blockwort';

T::$verbose = in_array('-v', $argv ?? [], true);
if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('accesschannels');
$pdo = $site->pdo();
$config = $site->dir . '/config/app.php';
file_put_contents($config, preg_replace("/define\('JWT_SECRET',\s*''\)/", "define('JWT_SECRET', '" . bin2hex(random_bytes(24)) . "')", (string) file_get_contents($config)));
$site->request('/');
$run = static function (string $code) use ($site): mixed {
    $output = $site->runPhp('require_once ' . var_export(dirname(__DIR__) . '/content-access/helfer.php', true) . ";\nrequire_once " . var_export(__DIR__ . '/daten.php', true) . ";\n"
        . "use CMS\\{Auth, Database, Hooks}; use CMS\\Services\\Access\\{AccessDecision, AccessNotice, AccessRuleRepository, ContentAccess}; use CMS\\Services\\Content\\Access\\RuleFlags;\n" . $code);
    $data = json_decode(explode('@@', $output)[1] ?? '', true);
    T::check($data !== null, 'Aufruf in der Installation', mb_substr($output, 0, 1500));

    return $data;
};
$clear = static function () use ($site): void {
    foreach ([...glob($site->dir . '/cache/*') ?: [], ...glob($site->dir . '/cache/{feed,pdf,sitemap-bundle,sitemap-last}/*', GLOB_BRACE) ?: [], ...glob($site->dir . '/*.xml') ?: []] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
};
$option = static function (string $name, string $value) use ($pdo, $clear): void {
    $pdo->prepare('DELETE FROM cms_settings WHERE option_name = ?')->execute([$name]);
    $pdo->prepare('INSERT INTO cms_settings (option_name, option_value) VALUES (?, ?)')->execute([$name, $value]);
    $clear();
};
/** Alle Prüfwörter, die in diesem Text stehen. */
$leaks = static fn (string $text): array => array_values(array_filter([WORT, BLOCK], static fn (string $word): bool => stripos($text, $word) !== false));

$pdo->exec('DELETE FROM cms_subscription_plans');
$pdo->exec("INSERT INTO cms_subscription_plans (id, name, slug, price_monthly, is_active) VALUES (42, 'Premium', 'premium', 9, 1)");
$pdo->exec("INSERT INTO cms_content_types (slug, label, settings_json, route_prefix) VALUES ('rezept', 'Rezepte', '{\"v\":1}', 'rezepte')");
$payer = $site->createUser('kanal-zahler', 'Passwort-123!');
$member = (string) $site->login('kanal-zahler', 'Passwort-123!');
T::check($member !== '', 'Mitglied mit Zugang angemeldet');
$option('content_additional_locales', '["fr"]');

// ── Stand ohne Regeln ────────────────────────────────────────────────────────────────────────────────────────
$client = $run('$c = CMS\Services\PublicApi\ApiClientService::getInstance()->create(["name" => "Test", "kind" => "key", "scopes" => ["content:read", "media:read", "search:read"], "rate_limit" => "600"], 1);
    \update_option(CMS\Services\PublicApi\ApiClientService::OPTION_ENABLED, "1"); Zugriff::antworte($c);');
$clear();
$api = static function (string $path) use ($site, $client): array {
    $response = $site->request('/api/v1/' . $path, null, null, ['Authorization: Bearer ' . $client['secret']]);

    return ['status' => $response['status'], 'body' => $response['body'], 'json' => json_decode($response['body'], true)];
};
$feedMode = static function (string $mode) use ($run, $clear): void {
    $run('CMS\Services\SettingsService::getInstance()->set("feeds", "content_mode", "' . $mode . '"); Zugriff::antworte(1);');
    $clear();
};
$ids = $run('Zugriff::leeren(); Zugriff::antworte(kanal_daten(false));');

T::run('T461-61 ohne Regel keine Angabe und kein fehlender Text', static function () use ($api, $ids, $site, $clear): void {
    $clear();
    $list = $api('content/posts');
    T::same(200, $list['status'], 'API antwortet');
    T::check(!str_contains($list['body'], '"access"'), 'Liste ohne Angabe access');
    $single = $api('content/posts/' . $ids['teaser']);
    T::check(str_contains($single['body'], WORT) && !array_key_exists('access', $single['json']['data'] ?? []), 'Text da, keine Angabe', mb_substr($single['body'], 0, 300));
    T::check(str_contains($site->request('/posts.xml')['body'], 'teaser-noindex'), 'Sitemap vollständig');
    T::check(str_contains($api('media?type=posts&content_id=' . $ids['teaser'])['body'], 'im-text.png'), 'Bild aus dem Text genannt');
});

T::run('T461-61 ohne Regel keine zusätzliche Abfrage', static function () use ($run, $ids): void {
    T::same([0, '', '', '1 = 1', true], $run('$zeile = Zugriff::zeile(' . $ids['offen'] . '); RuleFlags::hasAccessRules(); $gleich = false; $sql = [];
        $zahl = Zugriff::abfragen(static function () use ($zeile, &$gleich, &$sql): void { $gleich = ContentAccess::indexedRows([$zeile], "post") === [$zeile];
            $sql = [ContentAccess::columnsSql("p", "post"), ContentAccess::columnsSql("", "page"), ContentAccess::indexedSql("p", "post")]; });
        Zugriff::antworte([$zahl, ...$sql, $gleich]);'), 'Helfer antworten sofort');
});

// ── Mit Regeln ───────────────────────────────────────────────────────────────────────────────────────────────
$ids = $run('Zugriff::leeren(); Zugriff::abo(' . $payer . ', 42); Zugriff::antworte(kanal_daten(true));');
$clear();

T::run('T461-72, T461-102 Feed in beiden Arten, Mitglied füllt den Zwischenspeicher', static function () use ($site, $member, $feedMode, $leaks): void {
    foreach (['excerpt', 'full'] as $mode) {
        $feedMode($mode);
        foreach (['/feed', '/feed?lang=en', '/feed?lang=fr'] as $path) {
            $first = $site->request($path, $member)['body'];
            $guest = $site->request($path)['body'];
            T::same([], $leaks($first), "{$mode} {$path}: auch das Mitglied bekommt den Gaststand");
            T::same([], $leaks($guest), "{$mode} {$path}: kein gesperrter Text");
            T::check(!str_contains($guest, 'Privattitel') && substr_count($guest, '<item>') >= 1, "{$mode} {$path}: Verborgenes fehlt");
        }
        $guest = $site->request('/feed')['body'];
        T::same($mode === 'full', str_contains($guest, 'content:encoded'), "{$mode}: Art wirkt");
        T::check(str_contains($guest, 'Teasertitel') && str_contains($guest, 'Offenwort'), "{$mode}: Teaser genannt, freier Text da");
        T::check(str_contains($site->request('/feed?lang=fr')['body'], 'Titre'), "{$mode}: Teaser in der weiteren Sprache");
    }
});

T::run('T461-73 Sitemaps', static function () use ($site, $member, $option): void {
    $option('seo_sitemap_news_enabled', '1');
    $site->request('/sitemap.xml', $member);
    $posts = $site->request('/posts.xml')['body'];
    T::check(str_contains($posts, '/teaser') && str_contains($posts, '/offen'), 'Teaser und freier Beitrag', mb_substr($posts, 0, 600));
    T::check(!str_contains($posts, 'teaser-noindex') && !str_contains($posts, 'privat-regel'), 'Teaser ohne Aufnahme und Verborgenes fehlen');
    $pages = $site->request('/pages.xml')['body'];
    T::check(str_contains($pages, 'seite-frei') && str_contains($pages, 'seite-regel') && !str_contains($pages, 'seite-noindex'), 'Seiten', mb_substr($pages, 0, 600));
    $images = $site->request('/images.xml')['body'];
    T::check(str_contains($images, 'titel.png') && !str_contains($images, 'im-text.png') && !str_contains($images, 'block.png'), 'keine Bilder aus gesperrtem Text');
    $news = $site->request('/news.xml')['body'];
    T::check(str_contains($news, 'Teasertitel') && !str_contains($news, 'Ohne Aufnahme') && !str_contains($news, 'Privattitel'), 'News', mb_substr($news, 0, 600));
    $french = $site->request('/fr-posts.xml')['body'];
    T::check(str_contains($french, 'titre-fr') && !str_contains($french, 'noindex-fr'), 'weitere Sprache', mb_substr($french, 0, 400));
});

T::run('T461-73 Inhaltstypen, Meldedienste und llms.txt', static function () use ($run, $ids, $option, $site, $member, $leaks): void {
    $data = $run('$slugs = static function (CMS\Services\Content\Types\ContentTypeDefinition $typ): array { $alle = []; foreach (CMS\Services\Content\Types\ContentEntryRepository::getInstance()->publicRows($typ) as $zeile) { $alle[] = $zeile; }
            return array_column(ContentAccess::indexedRows($alle, $typ->key), "slug"); };
        $typ = CMS\Services\Content\Types\ContentTypeRepository::getInstance()->byKey("rezept");
        $melden = new ReflectionMethod(CMS\Services\IndexingService::class, "buildIndexNowUrlsFromRow"); $dienst = CMS\Services\IndexingService::getInstance();
        $zahl = static fn (int $id, string $tabelle, string $art): int => count($melden->invoke($dienst, $art, (object) (Zugriff::zeile($id, $tabelle) + ["has_en" => 1])));
        $i = json_decode(' . var_export(json_encode($ids), true) . ', true);
        $aus = ["typen" => $slugs($typ), "neu" => implode(" ", array_merge(...array_map(static fn ($z): array => is_array($z) ? array_map(strval(...), $z) : [(string) $z], array_values($dienst->getRecentContentUrls("all"))))) ];
        foreach ([0, ' . 1 . '] as $konto) { Zugriff::als($konto); $aus["melden" . $konto] = [$zahl($i["offen"], "posts", "post") > 0, $zahl($i["teaser"], "posts", "post") > 0, $zahl($i["noindex"], "posts", "post") > 0, $zahl($i["privat"], "posts", "post") > 0, $zahl($i["seite_noindex"], "pages", "page") > 0]; }
        Zugriff::antworte($aus);');
    T::same(['rezept-frei', 'rezept-regel'], $data['typen'] ?? null, 'Einträge');
    T::same([true, true, false, false, false], $data['melden0'] ?? null, 'gemeldet werden freier Beitrag und Teaser');
    T::same($data['melden0'] ?? null, $data['melden1'] ?? null, 'auch wenn die Administration speichert');
    $option('seo_llms_txt_enabled', '1');
    foreach ([$member, null] as $jar) {
        $text = $site->request('/llms.txt', $jar)['body'];
        T::check(str_contains($text, 'Offener Titel') && !str_contains($text, 'Teasertitel') && !str_contains($text, 'Privattitel') && $leaks($text) === [], 'llms.txt ohne gesperrte Inhalte', mb_substr($text, 0, 400));
    }
});

T::run('T461-74, T461-102 öffentliche API', static function () use ($api, $ids, $leaks, $site, $client): void {
    $list = $api('content/posts');
    $access = array_column($list['json']['data'] ?? [], 'access', 'id');
    T::same(['full', 'teaser', null], [$access[$ids['offen']] ?? null, $access[$ids['teaser']] ?? null, $access[$ids['privat']] ?? null], 'Liste nennt den Zustand, Verborgenes fehlt');
    T::same([], $leaks($list['body']), 'Liste ohne gesperrten Text');
    foreach (['', '?locale=en', '?locale=fr'] as $locale) {
        $single = $api('content/posts/' . $ids['teaser'] . $locale);
        T::same([200, 'teaser', '', []], [$single['status'], $single['json']['data']['access'] ?? null, $single['json']['data']['content'] ?? null, $single['json']['data']['fields'] ?? null], "Einzelabruf {$locale}");
        T::same([], $leaks($single['body']), "Einzelabruf {$locale} ohne gesperrten Text");
    }
    $open = $api('content/posts/' . $ids['offen']);
    T::check(($open['json']['data']['access'] ?? '') === 'full' && str_contains($open['body'], 'Offenwort') && !str_contains($open['body'], BLOCK), 'freier Beitrag ohne Block mit Regel');
    T::same(404, $api('content/posts/' . $ids['privat'])['status'], 'Verborgenes gibt es nicht');
    T::same(['teaser', ''], [$api('content/rezept/' . $ids['rezept_regel'])['json']['data']['access'] ?? null, $api('content/rezept/' . $ids['rezept_regel'])['json']['data']['content'] ?? null], 'eigener Eintrag');
    $addresses = json_encode(array_column($api('sitemap?type=posts')['json']['data'] ?? [], 'url'));
    T::check(str_contains((string) $addresses, 'teaser') && !str_contains((string) $addresses, 'noindex'), 'Adressen wie in der Sitemap', (string) $addresses);
    $cookie = $site->request('/api/v1/content/posts/' . $ids['teaser'], $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD), null, ['Authorization: Bearer ' . $client['secret']]);
    T::same([], $leaks($cookie['body']), 'auch mit Sitzung der Administration');
    $schema = $site->request('/api/v1/openapi.json')['body'];
    T::check(str_contains($schema, '"access"'), 'Beschreibung nennt die Angabe');
});

T::run('T461-74 Medien der API', static function () use ($api, $ids): void {
    $media = static fn (string $key): array => array_column($api('media?type=posts&content_id=' . $ids[$key])['json']['data'] ?? [], 'path');
    T::same(['2026/titel.png'], $media('teaser'), 'nur das Beitragsbild');
    T::same(['2026/offen.png'], $media('offen'), 'Text mit Blockregel: nur Bilder aus freien Blöcken');
    $all = $api('media')['body'];
    T::check(!str_contains($all, 'im-text.png') && !str_contains($all, 'block.png'), 'Gesamtliste');
});

T::run('T461-75, T461-102 Newsletter', static function () use ($run, $leaks): void {
    $data = (string) json_encode($run('CMS\Bootstrap::instance(); Zugriff::als(1); $auswahl = CMS\Services\Newsletter\NewsletterDigest::normalize(["template" => "days7", "max" => 20]);
        $alle = (new CMS\Services\Newsletter\NewsletterDigestPosts())->find($auswahl, ["from" => "2020-01-01 00:00:00", "to" => "2099-01-01 00:00:00"]); Zugriff::antworte($alle);'), JSON_UNESCAPED_UNICODE);
    T::same([], $leaks($data), 'Kampagne der Administration ohne gesperrten Text');
    T::check(str_contains($data, 'Teasertitel') && str_contains($data, 'Offenwort') && !str_contains($data, 'Privattitel'), 'Teaser mit Titel, freier Auszug', mb_substr($data, 0, 600));
});

T::run('T461-77 Tabellen aus Inhalten', static function () use ($run, $ids, $leaks): void {
    $data = (string) json_encode($run('CMS\Bootstrap::instance(); Zugriff::als(1); $db = Database::instance(); $bau = static fn (array $e): array => CMS\Services\SiteTable\SiteTableContentSource::buildRows($db, "cms_", $e);
        Zugriff::antworte([$bau(CMS\Services\SiteTable\SiteTableContentSource::normalizeSettings(true, "items", ["post:' . $ids['offen'] . '", "post:' . $ids['teaser'] . '", "post:' . $ids['privat'] . '", "page:' . $ids['seite'] . '"], 0))]);'), JSON_UNESCAPED_UNICODE);
    T::same([], $leaks($data), 'kein Text');
    T::check(str_contains($data, 'Teasertitel') && !str_contains($data, 'Privattitel'), 'Teaser bleibt, Verborgenes fehlt', $data);
    $kategorie = (string) json_encode($run('CMS\Bootstrap::instance(); Zugriff::als(1); $db = Database::instance(); $k = Zugriff::kategorie("Tabelle"); $db->execute("UPDATE cms_posts SET category_id = ?", [$k]); $db->execute("UPDATE cms_pages SET category_id = ?", [$k]);
        $zeilen = CMS\Services\SiteTable\SiteTableContentSource::buildRows($db, "cms_", CMS\Services\SiteTable\SiteTableContentSource::normalizeSettings(true, "category", [], $k));
        $db->execute("UPDATE cms_posts SET category_id = NULL"); $db->execute("UPDATE cms_pages SET category_id = NULL"); Zugriff::antworte($zeilen);'), JSON_UNESCAPED_UNICODE);
    T::same([], $leaks($kategorie), 'nach Kategorie: kein Text');
    T::check(str_contains($kategorie, 'Teasertitel') && str_contains($kategorie, 'Seite mit Regel') && !str_contains($kategorie, 'Privattitel'), 'nach Kategorie: Teaser bleibt, Verborgenes fehlt', $kategorie);
});

T::run('T461-77 Export einer Tabelle', static function () use ($site, $member, $ids): void {
    $status = static fn (string $key, ?string $jar): int => $site->request("/site-table/export/{$ids[$key]}/csv", $jar)['status'];
    T::same([404, 200], [$status('tabelle_gesperrt', null), $status('tabelle_gesperrt', $member)], 'Tabelle nur in gesperrtem Text');
    T::same([404, 200], [$status('tabelle_block', null), $status('tabelle_block', $member)], 'Tabelle nur in einem Block mit Regel');
    T::same(200, $status('tabelle_offen', null), 'Tabelle in freiem Text');
    T::check(str_contains($site->request("/site-table/export/{$ids['tabelle_gesperrt']}/csv", $member)['headers']['cache-control'][0] ?? '', 'no-store'), 'Antwort für Angemeldete bleibt privat');
});

T::run('T461-79 wiederverwendbarer Block', static function () use ($run, $ids, $payer, $leaks): void {
    $data = $run('CMS\Bootstrap::instance(); $dienst = CMS\Services\ReusableBlocks\ReusableBlockService::getInstance(); $aus = [];
        foreach ([0, ' . $payer . '] as $konto) { Zugriff::als($konto); $aus[] = $dienst->render(' . $ids['block'] . '); }
        $aus[] = $dienst->searchContent(["blockId" => ' . $ids['block'] . ', "id" => ' . $ids['block'] . ']); $aus[] = ContentAccess::asGuest(static fn (): string => $dienst->render(' . $ids['block'] . ')); Zugriff::antworte($aus);');
    T::check(str_contains($data[0], 'Vorlagenwort') && $leaks($data[0]) === [], 'Gast sieht nur freie Blöcke', $data[0]);
    T::check(str_contains($data[1], BLOCK), 'mit Zugang alles', $data[1]);
    T::same([], $leaks($data[2]), 'nie im Suchindex');
    T::same([], $leaks($data[3]), 'im Gaststand gesperrt');
});

T::run('Merkliste und eigene Kommentare', static function () use ($run, $ids, $payer): void {
    $data = $run('CMS\Bootstrap::instance(); $zahler = ' . $payer . '; $fremd = Zugriff::einfuegen("users", ["username" => "ohne-abo", "email" => "ohne@example.test", "password" => "x", "display_name" => "Ohne", "role" => "member", "status" => "active"]); $aus = [];
        foreach ([$zahler, $fremd] as $konto) { Zugriff::als($konto); foreach (["offen" => ' . $ids['offen'] . ', "teaser" => ' . $ids['teaser'] . ', "privat" => ' . $ids['privat'] . '] as $id) {
                Zugriff::einfuegen("favorites", ["user_id" => $konto, "post_id" => $id]); Zugriff::einfuegen("comments", ["user_id" => $konto, "post_id" => $id, "author" => "A", "author_email" => "a@example.test", "content" => "Hallo", "status" => "approved"]); }
            $dienst = CMS\Services\MemberContentService::getInstance(); $namen = static fn (array $zeilen, string $feld): array => (static function (array $n): array { sort($n); return $n; })(array_column($zeilen, $feld));
            $aus[] = [$namen($dienst->getFavoritePosts($konto), "title"), $namen($dienst->getRecentComments($konto), "post_title")]; }
        Database::instance()->execute("DELETE FROM cms_comments"); Zugriff::antworte($aus);');
    T::same([[['Offener Titel', 'Teasertitel'], ['Offener Titel', 'Privattitel', 'Teasertitel']], [['Offener Titel', 'Teasertitel'], ['Offener Titel', 'Teasertitel']]], $data, 'Teaser bleiben, Verborgenes ohne Recht fehlt');
});

T::run('Wissensdatenbank: verwandte Beiträge', static function () use ($run): void {
    $data = $run('CMS\Bootstrap::instance(); $lager = CMS\Services\Knowledgebase\Repository\EntryRepository::instance(); $suche = static fn (): array => $lager->getRelatedPosts(["title" => "Geheimwort", "keywords" => "Geheimwort"], "de", 10); $aus = [];
        foreach ([0, 1] as $konto) { Zugriff::als($konto); $aus[] = json_encode($suche()); } Zugriff::antworte($aus);');
    T::check(!str_contains($data[0], '"Geheimwort') && !str_contains($data[0], 'text\":\"' . WORT) && !str_contains($data[0], 'Privattitel'), 'kein Text aus gesperrten Beiträgen', mb_substr($data[0], 0, 800));
    $signals = static fn (string $json): array => array_column((array) json_decode($json, true), 'relevance_signals', 'slug')['teaser'] ?? [];
    T::same(['Aktuell im 365CMS'], $signals($data[0]), 'ein Wort aus dem gesperrten Text hebt den Beitrag nicht hervor');
    T::check($signals($data[1]) !== ['Aktuell im 365CMS'], 'mit Zugang schon', $data[1]);
});

// Blöcke lassen sich samt Regel aus einem Beitrag in andere Texte kopieren.
T::run('Kopierte Blöcke außerhalb von Inhalten', static function () use ($run, $ids, $payer, $leaks): void {
    $data = $run('CMS\Bootstrap::instance(); $text = (string) Database::instance()->get_var("SELECT content_en FROM cms_posts WHERE id = ?", [' . $ids['offen'] . ']);
        $privat = static fn (object $dienst, string $methode): Closure => static fn (): string => (string) (new ReflectionMethod($dienst, $methode))->invoke($dienst, ...($methode === "renderCardSummary" ? [$text, 0] : [$text]));
        $tabellen = (new ReflectionClass(CMS\Services\SiteTable\SiteTableHubRenderer::class))->newInstanceWithoutConstructor();
        require_once ABSPATH . "member/includes/class-member-controller.php";
        $wege = ["Wissensdatenbank" => static fn (): string => CMS\Services\Knowledgebase\Service\SectionContent::instance()->renderSection($text), "Formular" => static fn (): string => CMS\Services\Forms\FormRenderer::richText($text),
            "Karte im Hub" => $privat($tabellen, "renderCardSummary"), "Beschreibung des Hubs" => $privat($tabellen, "buildHubMetaDescription"),
            "Mitgliederprofil" => $privat((new ReflectionClass(CMS\MemberArea\MemberController::class))->newInstanceWithoutConstructor(), "sanitizeWysiwygProfileFieldValue")];
        $aus = []; foreach ([0, ' . $payer . '] as $konto) { Zugriff::als($konto); $aus[] = array_map(static fn (Closure $weg): string => $weg(), $wege); } Zugriff::antworte($aus);');
    foreach ($data[0] as $weg => $ausgabe) {
        T::check(str_contains($ausgabe, 'Offenwort') && $leaks($ausgabe) === [], "{$weg}: als Gast nur freie Blöcke", $ausgabe);
        T::same(in_array($weg, ['Beschreibung des Hubs', 'Mitgliederprofil'], true) ? [] : [BLOCK], $leaks($data[1][$weg]), "{$weg}: mit Zugang " . ($leaks($data[1][$weg]) === [] ? 'derselbe Text für alle' : 'auch der Block mit Regel'));
    }
});

T::run('Kopierter Block in der Beschreibung eines Downloads', static function () use ($run, $ids, $site, $member, $leaks): void {
    $run('$text = (string) Database::instance()->get_var("SELECT content_en FROM cms_posts WHERE id = ?", [' . $ids['offen'] . ']); $frisch = date("Y-m-d H:i:s", time() - 3600);
        $id = Zugriff::einfuegen("downloads_items", ["title" => "Werkzeug", "slug" => "werkzeug", "summary" => "Kurz", "description" => "<p>Deutsch</p>", "status" => "published", "access_level" => "public", "published_at" => $frisch]);
        Zugriff::einfuegen("downloads_versions", ["download_id" => $id, "version" => "1.0", "status" => "current", "current_flag" => 1, "external_url" => "https://example.com/werkzeug.zip", "file_name" => "werkzeug.zip"]);
        Zugriff::einfuegen("content_translations", ["entity_type" => "download", "entity_id" => $id, "locale" => "fr", "slug" => "outil", "title" => "Outil", "content_json" => $text, "excerpt" => "", "status" => "published", "meta_json" => "{}", "created_at" => $frisch, "updated_at" => $frisch, "published_at" => $frisch]);
        Zugriff::antworte($id);');
    foreach (['als Gast' => [null, []], 'mit Zugang' => [$member, [BLOCK]]] as $wer => [$sitzung, $erwartet]) {
        $antwort = $site->request('/fr/downloads/outil', $sitzung);
        T::check($antwort['status'] === 200 && str_contains($antwort['body'], 'Offenwort'), "{$wer}: Seite mit Beschreibung", $antwort['status'] . mb_substr($antwort['body'], 0, 300));
        T::same($erwartet, $leaks($antwort['body']), "{$wer}: " . ($erwartet === [] ? 'nur freie Blöcke' : 'auch der Block mit Regel'));
    }
});

T::run('T461-76 PDF', static function () use ($site, $member, $ids): void {
    $path = '/' . ltrim((string) parse_url($ids['url_teaser'], PHP_URL_PATH), '/') . '?pdf=1';
    $type = static fn (array $response): string => $response['headers']['content-type'][0] ?? '';
    $first = $site->request($path, $member);
    T::check(str_starts_with($type($first), 'application/pdf'), 'Mitglied erhält das PDF', $first['status'] . ' ' . $type($first));
    $guest = $site->request($path);
    T::check($guest['status'] === 200 && str_starts_with($type($guest), 'text/html') && !str_contains($guest['body'], WORT), 'Gast erhält die Teaser-Seite', $guest['status'] . ' ' . $type($guest));
});

T::run('Vorschau-Links zeigen alles und nennen die Regel', static function () use ($run, $ids, $site, $pdo): void {
    $pdo->exec("UPDATE cms_posts SET status = 'draft' WHERE id IN ({$ids['teaser']}, {$ids['offen']})");
    $pdo->exec("UPDATE cms_pages SET status = 'draft' WHERE id = {$ids['seite_frei']}");
    $pdo->exec("UPDATE cms_content_entries SET status = 'draft' WHERE id = {$ids['rezept_regel']}");
    $links = $run('CMS\Bootstrap::instance(); $w = CMS\Services\Content\ContentWorkflow::instance(); $l = static fn (string $art, int $id): string => (string) ($w->createPreviewLink($art, $id, 1)["token"] ?? "");
        Zugriff::antworte([$l("post", ' . $ids['teaser'] . '), $l("post", ' . $ids['offen'] . '), $l("page", ' . $ids['seite_frei'] . '), $l("rezept", ' . $ids['rezept_regel'] . ')]);');
    [$teaser, $open, $page, $entry] = array_map(static fn (string $token): string => $site->request('/preview/' . $token)['body'], $links);
    T::check(str_contains($teaser, WORT) && str_contains($teaser, 'cms-access-notice--preview'), 'Beitrag mit Regel');
    T::check(str_contains($open, BLOCK) && str_contains($open, 'Vorlagengeheim' . BLOCK) && str_contains($open, 'cms-access-notice--preview'), 'Blöcke mit Regel, auch in Vorlagen');
    T::check(str_contains($page, 'Offenwort') && !str_contains($page, 'cms-access-notice--preview'), 'öffentliche Seite ohne Hinweis');
    T::check(str_contains($entry, WORT) && str_contains($entry, 'cms-access-notice--preview'), 'eigener Eintrag');
    $pdo->exec("UPDATE cms_posts SET status = 'published' WHERE id IN ({$ids['teaser']}, {$ids['offen']})");
    $pdo->exec("UPDATE cms_pages SET status = 'published' WHERE id = {$ids['seite_frei']}");
    $pdo->exec("UPDATE cms_content_entries SET status = 'published' WHERE id = {$ids['rezept_regel']}");
});

T::run('Vorschau gibt andere Inhalte nicht frei', static function () use ($run, $ids): void {
    T::same(['full', 'teaser', 'teaser', 'teaser'], $run('$a = ' . $ids['teaser'] . '; $b = ' . $ids['noindex'] . '; Zugriff::als(0);
        $innen = ContentAccess::asPreview("post", $a, static fn (): array => [Zugriff::urteil($a), Zugriff::urteil($b)]);
        try { ContentAccess::asPreview("post", $a, static fn () => throw new RuntimeException("x")); } catch (RuntimeException) {}
        Zugriff::antworte([...$innen, Zugriff::urteil($a), Zugriff::urteil($b)]);'), 'nur der eine Inhalt, nur währenddessen');
});

T::run('T461-75, T461-93 Beschreibung und Stellenanzeige', static function () use ($site, $ids, $run, $leaks): void {
    $html = $site->request('/' . ltrim((string) parse_url($ids['url_teaser'], PHP_URL_PATH), '/'))['body'];
    preg_match_all('/<meta[^>]+(?:description)[^>]*>/i', $html, $meta);
    T::same([], $leaks($html), 'Quelltext der Teaser-Seite');
    T::check(!str_contains(implode('', $meta[0]), 'Anmelden') && !str_contains(implode('', $meta[0]), 'Paket'), 'der Hinweis ist keine Beschreibung', implode("\n", $meta[0]));
    $data = $run('CMS\Bootstrap::instance(); $typ = new ReflectionClass(CMS\Services\Content\Types\ContentTypeDefinition::class); $d = CMS\Services\Content\Types\ContentTypeRepository::getInstance()->byKey("rezept");
        $werte = []; foreach ($typ->getConstructor()->getParameters() as $p) { $werte[] = $p->getName() === "schema" ? CMS\Services\SEO\EntrySchema::normalize(["type" => "JobPosting", "fixed" => ["locality" => "Ort", "country" => "DE", "street" => "Weg 1", "postalCode" => "12345"]]) : $d->{$p->getName()}; }
        $stelle = $typ->newInstanceArgs($werte); $zeile = ["title" => "Stelle", "excerpt" => "Kurz", "published_at" => "2026-01-01 10:00:00", "custom_fields_json" => ""];
        $bau = static fn (array $mehr): bool => (CMS\Services\SEO\EntrySchema::forEntry($stelle, $mehr + $zeile, "https://example.test/x", "de", "<p>Text</p>")["data"] ?? null) !== null;
        Zugriff::antworte([$bau([]), $bau(["access_state" => "full"]), $bau(["access_state" => "teaser"])]);');
    T::same([true, true, false], $data, 'gesperrt keine Stellenanzeige');
});

T::run('Webhooks tragen keinen Text', static function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/FeatureHooks/WebhookHooks.php');
    T::check(!preg_match("/'(?:content|excerpt|title|body)'\s*=>/", $source), 'nur Typ, Nummer und Konto');
});

T::run('Der Filter zählt auch hier', static function () use ($run, $ids): void {
    $data = $run('Zugriff::als(0); Hooks::addFilter(ContentAccess::FILTER, static fn (AccessDecision $d): AccessDecision => $d->withState(AccessDecision::DENIED));
        Zugriff::antworte([count(ContentAccess::indexedRows([Zugriff::zeile(' . $ids['offen'] . '), Zugriff::zeile(' . $ids['teaser'] . ')], "post")), ContentAccess::hasFilter()]);');
    T::same([1, true], $data, 'verborgen durch den Filter heißt nicht in der Sitemap');
});

T::run('Geänderte Regeln verwerfen Sitemap und Dateiliste', static function () use ($site, $run): void {
    $site->request('/sitemap.xml');
    $found = static fn (): int => count([...glob($site->dir . '/sitemap.xml') ?: [], ...glob($site->dir . '/cache/sitemap-bundle/sitemap.xml') ?: []]);
    $before = $found();
    $result = $run('CMS\Bootstrap::instance(); $r = AccessRuleRepository::getInstance()->save(["name" => "Neue Regel", "conditions" => [["kind" => "logged_in", "value" => ""]]], 1); Zugriff::antworte($r["success"] ?? false);');
    T::check($before > 0 && $result === true && $found() === 0, 'gespeicherte Sitemap verworfen', "vorher {$before}, nachher {$found()}");
});

T::run('Nach dem Einspielen einer Sicherung zeigt der Feed keinen gesperrten Text', static function () use ($site, $run, $ids, $clear): void {
    $run('CMS\Bootstrap::instance(); CMS\Services\SettingsService::getInstance()->setMany("feeds", ["content_mode" => "full"]); Database::instance()->execute("UPDATE cms_posts SET published_at = ? WHERE id = ?", [date("Y-m-d H:i:s", time() - 60), ' . $ids['teaser'] . ']); Zugriff::antworte(true);');
    $clear();
    T::check(!str_contains($site->request('/feed')['body'], WORT), 'mit Regel: Text fehlt im Feed');
    $name = $run('CMS\Bootstrap::instance(); Zugriff::antworte(CMS\Services\BackupService::getInstance()->createStandaloneDatabaseBackup()["name"] ?? "");');
    $rule = $run('CMS\Bootstrap::instance(); $rule = (int) Zugriff::zeile(' . $ids['teaser'] . ')["access_rule_id"]; AccessRuleRepository::getInstance()->assign("post", [' . $ids['teaser'] . '], 0, 1); Zugriff::antworte($rule);');
    T::check(str_contains($site->request('/feed')['body'], WORT), 'gelockert: Text steht im Feed');
    $restored = $run('CMS\Bootstrap::instance(); $r = CMS\Services\BackupService::getInstance()->restoreBackup(' . var_export($name, true) . '); Zugriff::antworte([$r["success"], (int) Zugriff::zeile(' . $ids['teaser'] . ')["access_rule_id"]]);');
    T::same([true, $rule], $restored, 'Sicherung eingespielt, Regel gilt wieder');
    T::check(!str_contains($site->request('/feed')['body'], WORT), 'gesperrter Text steht nicht mehr im gespeicherten Feed');
});

T::run('Vor dem Datenbank-Update', static function () use ($site, $pdo, $clear, $option): void {
    foreach (['posts', 'pages', 'content_entries', 'post_categories'] as $table) {
        $pdo->exec("ALTER TABLE cms_{$table} DROP COLUMN access_rule_id");
    }
    $pdo->exec('DROP TABLE cms_access_rule_conditions, cms_access_rules');
    foreach (['1', '0'] as $flag) {
        $option('content_access_rules_used', $flag);
        $clear();
        foreach (['/feed', '/sitemap.xml', '/posts.xml', '/pages.xml', '/images.xml', '/news.xml', '/llms.txt'] as $path) {
            T::check($site->request($path)['status'] < 500, "Merker {$flag}: {$path}");
        }
    }
});

T::run('Protokoll ohne Fehler', static function () use ($site): void {
    preg_match_all('/PHP (?:Fatal|Warning|Notice|Deprecated)[^\n]*/', $site->logs(), $found);
    T::same([], array_values(array_unique($found[0])), 'keine PHP-Meldungen');
});

T::finish();
