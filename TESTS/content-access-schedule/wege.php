<?php
/** T462-13: Website, Suche, Feed, Sitemaps, llms.txt, API, Newsletter, PDF, Tabellen, Vorschau-Link, Kopfzeilen und „Deine Inhalte“ über HTTP. */

declare(strict_types=1);

$pdo = $r->pdo;
$datei = $site->dir . '/config/app.php';
file_put_contents($datei, preg_replace("/define\('JWT_SECRET',\s*''\)/", "define('JWT_SECRET', '" . bin2hex(random_bytes(24)) . "')", (string) file_get_contents($datei)));
$tage = static fn (int $vor): string => date('Y-m-d', strtotime(date('Y-m-d') . ' 12:00:00 -' . $vor . ' days'));
$datum = static fn (int $in): string => date('d.m.Y', strtotime(date('Y-m-d') . ' 12:00:00 +' . $in . ' days'));
$leer = static function () use ($site): void {
    foreach ([...glob($site->dir . '/cache/*') ?: [], ...glob($site->dir . '/cache/{feed,pdf,sitemap-bundle,sitemap-last}/*', GLOB_BRACE) ?: [], ...glob($site->dir . '/*.xml') ?: []] as $alt) {
        if (is_file($alt) && !str_starts_with(basename($alt), 'platform_ok_')) {
            unlink($alt);
        }
    }
};
$uhr = static function (string $konto, int $tag) use ($pdo, $r, $tage): void {
    $pdo->prepare('UPDATE cms_user_subscriptions SET access_since = ? WHERE user_id = ?')->execute([$tage($tag) . ' 23:59:59', $r->id[$konto]]);
};

/** mona steht am Tag 3, nico am Tag 20; frei ab Tag 7 für 30 Tage. */
$daten = $lauf('CMS\Bootstrap::instance(); [$mona, $nico, $paket] = $argumente; $db = CMS\Database::instance(); Zugriff::leeren(); $r = Zugriff::regel(["plan" => $paket]); $offen = date("Y-m-d H:i:s", time() - 3600);
    $tabelle = Zugriff::einfuegen("site_tables", ["table_name" => "Kurs", "table_slug" => "t-kurs", "description" => "", "columns_json" => "[{\"label\":\"Spalte\"}]", "rows_json" => "[{\"Spalte\":\"Wert\"}]", "settings_json" => "{\"allow_export_csv\":true}"]);
    $text = json_encode(["blocks" => [["type" => "paragraph", "data" => ["text" => "Terminwort [site-table id=\"" . $tabelle . "\"]"]]]]); $zeit = ["access_rule_id" => $r, "access_after_days" => 7, "access_for_days" => 30, "published_at" => $offen, "excerpt" => "", "content" => $text, "content_en" => $text];
    $typ = (int) $db->get_var("SELECT id FROM cms_content_types WHERE slug = ?", ["rezept"]);
    $post = Zugriff::inhalt(["title" => "Lektion Zwei", "title_en" => "Lesson Two", "slug" => "lektion-zwei"] + $zeit); $seite = Zugriff::inhalt(["title" => "Kursseite", "slug" => "kursseite"] + $zeit, "pages"); $eintrag = Zugriff::inhalt(["title" => "Kursrezept", "slug" => "kursrezept", "content_type_id" => $typ] + $zeit, "content_entries");
    $privat = Zugriff::inhalt(["title" => "Geheimtitel", "slug" => "geheimtitel", "status" => "private"] + $zeit); Zugriff::inhalt(["title" => "Entwurfstitel", "slug" => "entwurf", "status" => "draft"] + $zeit);
    Zugriff::einfuegen("content_translations", ["entity_type" => "post", "entity_id" => $post, "locale" => "fr", "slug" => "lecon-deux", "title" => "Lecon deux", "content_json" => $text, "excerpt" => "", "status" => "published", "meta_json" => "{}", "created_at" => $offen, "updated_at" => $offen, "published_at" => $offen]);
    Zugriff::abo($mona, $paket); Zugriff::abo($nico, $paket); \update_option("content_additional_locales", "[\"fr\"]"); \update_option("seo_llms_txt_enabled", "1"); CMS\Services\SettingsService::getInstance()->set("feeds", "content_mode", "full");
    $c = CMS\Services\PublicApi\ApiClientService::getInstance()->create(["name" => "Test", "kind" => "key", "scopes" => ["content:read", "media:read", "search:read"], "rate_limit" => "600"], 1); \update_option(CMS\Services\PublicApi\ApiClientService::OPTION_ENABLED, "1"); Zugriff::merker();
    Zugriff::antworte(["post" => $post, "seite" => $seite, "eintrag" => $eintrag, "privat" => $privat, "tabelle" => $tabelle, "schluessel" => $c["secret"], "url" => parse_url(CMS\Services\PermalinkService::getInstance()->buildPostUrl(Zugriff::zeile($post), "de"), PHP_URL_PATH)]);', [$r->id['mona'], $r->id['nico'], $pakete[0]]);
$uhr('mona', 3);
$uhr('nico', 20);
$leer();
$wer = ['nico' => true, 'mona' => false, '' => false];
$einzeln = ['Beitrag' => $daten['url'], 'Beitrag englisch' => '/en' . $daten['url'], 'Seite' => '/kursseite', 'Eintrag' => '/rezepte/kursrezept'];

T::run('T462-13 Einzelansichten, Listen und Suche', static function () use ($r, $wer, $einzeln, $datum): void {
    foreach ($wer as $konto => $frei) {
        $name = $konto ?: 'Gast';
        foreach ($einzeln as $art => $weg) {
            $antwort = $r->holen($konto, $weg);
            T::same([200, $frei, !$frei], [$antwort['status'], str_contains($antwort['body'], 'Terminwort'), str_contains($antwort['body'], 'class="cms-access-notice"')], "{$name}, {$art}: Text und Hinweis");
            $kopf = $antwort['headers']['cache-control'][0] ?? '';
            T::check($konto === '' ? str_contains($kopf, 'public') : str_contains($kopf, 'private') && str_contains($kopf, 'no-store') && !isset($antwort['headers']['etag']), "{$name}, {$art}: Kopfzeile", $kopf);
            if ($konto === 'mona') {
                $stelle = explode('class="cms-access-notice"', $antwort['body'])[1] ?? '';
                T::check(str_contains($stelle, $art === 'Beitrag englisch' ? 'Available to you from ' . date('Y-m-d', strtotime(date('Y-m-d') . ' 12:00:00 +4 days')) : "Für dich ab {$datum(4)}."), "{$name}, {$art}: nennt den Tag", mb_substr(strip_tags('<' . $stelle), 0, 300));
            }
        }
        foreach (['/blog', '/rezepte', '/search?q=Lektion', '/'] as $weg) {
            $html = $r->holen($konto, $weg)['body'];
            T::same([$frei && str_contains($html, 'Terminwort'), false], [str_contains($html, 'Terminwort'), str_contains($html, 'Entwurfstitel')], "{$name}, {$weg}: kein gesperrter Text");
            T::same($frei && $weg === '/blog', str_contains($html, 'Geheimtitel') && $weg === '/blog', "{$name}, {$weg}: Verborgenes nur, wenn es frei ist");
        }
        $treffer = $r->holen($konto, '/search?q=Terminwort')['body'];
        T::same($frei, str_contains($treffer, 'Lektion Zwei') || str_contains($treffer, 'Kursseite'), "{$name}: die Suche findet nur freien Text");
        T::same($frei ? 200 : ($konto === '' ? 302 : 403), $r->holen($konto, str_replace('lektion-zwei', 'geheimtitel', $einzeln['Beitrag']))['status'], "{$name}: verborgener Beitrag");
    }
    T::check(str_contains($r->holen('mona', '/blog')['body'], "Ab {$datum(4)}"), 'Kennzeichen in der Liste nennt den Tag');
});

T::run('T462-13 der Tag wechselt, ohne dass etwas geleert wird', static function () use ($r, $uhr, $einzeln, $site, $daten): void {
    $stand = static fn (): array => array_map(static fn (string $weg): bool => str_contains($r->holen('mona', $weg)['body'], 'Terminwort'), array_values($einzeln));
    $export = static fn (): int => $r->holen('mona', "/site-table/export/{$daten['tabelle']}/csv")['status'];
    $pdf = static fn (): string => (string) strtok($r->holen('mona', $daten['url'] . '?pdf=1')['headers']['content-type'][0] ?? '', ';');
    foreach ([[6, false], [7, true], [36, true], [37, false]] as [$tag, $frei]) {
        $uhr('mona', $tag);
        T::same([array_fill(0, 4, $frei), $frei ? 200 : 404, $frei ? 'application/pdf' : 'text/html'], [$stand(), $export(), $pdf()], "Tag {$tag}: Seiten, Tabelle und PDF");
    }
    $uhr('mona', 3);
});

T::run('T462-13 gemeinsame Ausgaben gelten als gesperrt, auch wenn zuerst jemand mit Zugang liest', static function () use ($r, $site, $daten, $leer, $lauf): void {
    $leer();
    foreach (['/feed', '/feed?lang=en', '/feed?lang=fr', '/sitemap.xml', '/posts.xml', '/pages.xml', '/images.xml', '/llms.txt'] as $weg) {
        foreach (['nico', 'admin', ''] as $konto) {
            $text = $r->holen($konto, $weg)['body'];
            T::check(!str_contains($text, 'Terminwort') && !str_contains($text, 'eheimtitel'), "{$weg}, " . ($konto ?: 'Gast') . ': kein Text, nichts Verborgenes', mb_substr($text, 0, 300));
        }
    }
    T::check(str_contains($r->holen('', '/feed')['body'], 'Lektion Zwei') && str_contains($r->holen('', '/posts.xml')['body'], 'lektion-zwei'), 'Teaser bleibt in Feed und Sitemap');
    T::check(!str_contains($r->holen('', '/llms.txt')['body'], 'Lektion Zwei'), 'llms.txt ohne den gesperrten Beitrag');
    foreach (['content/posts', 'content/posts/' . $daten['post'], 'content/posts/' . $daten['post'] . '?locale=fr', 'content/pages/' . $daten['seite'], 'content/rezept/' . $daten['eintrag'], 'search?q=Terminwort'] as $weg) {
        foreach (['', 'nico'] as $konto) {
            $antwort = $r->holen($konto, '/api/v1/' . $weg, null, ['Authorization: Bearer ' . $daten['schluessel']]);
            T::check($antwort['status'] === 200 && !str_contains($antwort['body'], '"Terminwort') && !str_contains($antwort['body'], 'Terminwort [') && !str_contains($antwort['body'], 'access_after') && !str_contains($antwort['body'], 'access_opens'), "API {$weg}, " . ($konto ?: 'ohne Sitzung'), $antwort['status'] . ' ' . mb_substr($antwort['body'], 0, 400));
        }
    }
    foreach (['mona', 'nico'] as $konto) {
        $text = $r->holen($konto, '/api/v1/pages/kursseite')['body'];
        T::same([false, false, false], [str_contains($text, 'Terminwort'), str_contains($text, 'access_after_days'), str_contains($text, 'access_rule_id')], "ältere API, {$konto}: für alle der Gaststand", mb_substr($text, 0, 400));
    }
    $brief = (string) json_encode($lauf('CMS\Bootstrap::instance(); $aus = []; foreach ([1, $argumente[0]] as $konto) { Zugriff::als($konto); $aus[] = (new CMS\Services\Newsletter\NewsletterDigestPosts())->find(CMS\Services\Newsletter\NewsletterDigest::normalize(["template" => "days7", "max" => 20]), ["from" => "2020-01-01 00:00:00", "to" => "2099-01-01 00:00:00"]); } Zugriff::antworte($aus);', [$r->id['nico']]), JSON_UNESCAPED_UNICODE);
    T::check(str_contains($brief, 'Lektion Zwei') && !str_contains($brief, 'Terminwort') && !str_contains($brief, 'Geheimtitel'), 'Newsletter nennt den Teaser ohne Text', mb_substr($brief, 0, 500));
});

T::run('D46-62 Vorschau-Links zeigen den Inhalt und nennen die Zeitangabe', static function () use ($r, $daten, $lauf, $pdo): void {
    $pdo->exec("UPDATE cms_posts SET status = 'draft' WHERE id = {$daten['post']}");
    $marke = $lauf('CMS\Bootstrap::instance(); Zugriff::antworte((string) (CMS\Services\Content\ContentWorkflow::instance()->createPreviewLink("post", $argumente[0], 1)["token"] ?? ""));', [$daten['post']]);
    foreach (['', 'mona'] as $konto) {
        $html = $r->holen($konto, '/preview/' . $marke)['body'];
        T::check(str_contains($html, 'Terminwort') && str_contains($html, 'Zeitangabe: ab Tag 7, für 30 Tage.'), ($konto ?: 'Gast') . ': ganzer Text mit Angabe', mb_substr(strip_tags(explode('cms-access-notice--preview', $html)[1] ?? ''), 0, 300));
    }
    $pdo->exec("UPDATE cms_posts SET status = 'published' WHERE id = {$daten['post']}");
});

T::run('K462-19 „Deine Inhalte“', static function () use ($r, $uhr, $datum, $pdo, $lauf, $pakete): void {
    $zeilen = static function (string $konto, string $weg) use ($r): array {
        $antwort = $r->holen($konto, $weg);
        T::same(200, $antwort['status'], "{$konto}: {$weg}");

        return array_map(static fn (Dom\Element $zeile): string => trim((string) preg_replace('/\s+/u', ' ', $zeile->textContent)), iterator_to_array(Rollenpflege::dokument($antwort['body'])->querySelectorAll('#memberContentsList li')));
    };
    $sortiert = static function (array $liste): array {
        sort($liste);

        return $liste;
    };
    T::same([], $zeilen('mona', '/member/contents'), 'mona, Tag 3: noch nichts frei');
    T::same(["Kursrezept Rezepte Ab {$datum(4)}", "Kursseite Seite Ab {$datum(4)}", "Lektion Zwei Beitrag Ab {$datum(4)}"], $sortiert($zeilen('mona', '/member/contents?view=upcoming')), 'mona: demnächst, ohne den verborgenen Beitrag');
    T::same(["Kursrezept Rezepte Noch bis {$datum(16)}", "Kursseite Seite Noch bis {$datum(16)}", "Lektion Zwei Beitrag Noch bis {$datum(16)}"], $sortiert($zeilen('nico', '/member/contents')), 'nico, Tag 20: mit dem letzten offenen Tag');
    T::same([], $zeilen('nico', '/member/contents?view=upcoming'), 'nico: nichts mehr geplant');
    T::same([], $zeilen('admin', '/member/contents'), 'Administration: nur, was die Bedingung trifft');
    $uhr('nico', 37);
    T::same([[], []], [$zeilen('nico', '/member/contents'), $zeilen('nico', '/member/contents?view=upcoming')], 'abgelaufen: in keiner Liste');
    $uhr('nico', 20);
    $html = $r->holen('nico', '/member/contents')['body'];
    T::check(!str_contains($html, 'eheimtitel') && !str_contains($html, 'Entwurfstitel'), 'Verborgenes und Entwürfe fehlen ganz');
    T::check(str_contains($html, 'href="/member/contents"') && str_contains($html, 'Deine Inhalte'), 'Menüeintrag');
    T::same(['de' => true, 'en' => true], ['de' => $r->holen('', '/member/contents')['status'] >= 300, 'en' => str_contains($r->holen('nico', '/en/member/contents')['body'], 'Lesson Two')], 'Gäste melden sich an, englische Seite mit englischem Titel');
    T::check(str_contains($r->holen('nico', '/member/contents?page=999&view[]=x')['body'], 'Kursseite') && str_contains($r->holen('nico', '/member/contents?page=-3')['body'], 'Kursseite'), 'unsinnige Angaben enden auf einer gültigen Seite');

    $lauf('$r = (int) CMS\Database::instance()->get_var("SELECT MAX(id) FROM cms_access_rules"); foreach (range(1, 42) as $i) { Zugriff::inhalt(["title" => sprintf("Folge %02d", $i), "slug" => "folge-" . $i, "access_rule_id" => $r, "access_after_days" => 20 + $i, "published_at" => "2025-01-01 10:00:00"]); } Zugriff::merker(); Zugriff::antworte(1);');
    $seiten = array_map(static fn (int $seite): array => $zeilen('nico', '/member/contents?view=upcoming' . ($seite > 1 ? '&page=' . $seite : '')), [1, 2, 3]);
    T::same([20, 20, 2], array_map(count(...), $seiten), '20 je Seite');
    T::same(array_map(static fn (int $i): string => sprintf('Folge %02d Beitrag Ab %s', $i, $datum($i)), range(1, 42)), array_merge(...$seiten), 'nach dem Tag der Freigabe, nichts doppelt');
    T::check(str_contains($r->holen('nico', '/member/contents?view=upcoming&page=2')['body'], 'Seite 2 von 3'), 'Seitenangabe');
    $pdo->exec("DELETE FROM cms_posts WHERE slug LIKE 'folge-%'");
    $pdo->exec("UPDATE cms_settings SET option_value = '0' WHERE option_name = 'content_access_rules_used'");
    T::check(!str_contains($html = $r->holen('nico', '/member/dashboard')['body'], 'Deine Inhalte') && str_contains($html, 'Favoriten'), 'ohne Zugriffsregel kein Menüeintrag');
    $pdo->exec("UPDATE cms_settings SET option_value = '1' WHERE option_name = 'content_access_rules_used'");
});
