<?php
/** `browser.cjs` mit Playwright: Karte, Sammelaktion, gesperrte Seite und „Deine Inhalte“ bei 1280 und 390 px mit axe, Tastatur und ohne Skript. */

declare(strict_types=1);

T::run('Bedienung im Browser', static function () use ($r, $lauf, $pakete): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $ids = $lauf('CMS\Bootstrap::instance(); [$mona, $paket] = $argumente; CMS\Database::instance()->execute("DELETE FROM cms_pages WHERE access_rule_id IS NOT NULL"); Zugriff::leeren(); $r = Zugriff::regel(["plan" => $paket], "Nur Premium"); $typ = (int) CMS\Database::instance()->get_var("SELECT id FROM cms_content_types WHERE slug = ?", ["rezept"]);
        $seit = date("Y-m-d", strtotime(date("Y-m-d") . " 12:00:00 -5 days")) . " 10:00:00"; Zugriff::abo($mona, $paket, ["start_date" => $seit, "access_since" => $seit]); $ids = ["post" => Zugriff::inhalt(["title" => "Ein Beitrag mit einem ziemlich langen Titel, der auf einem schmalen Gerät umbrechen muss", "slug" => "lang", "access_rule_id" => $r, "access_after_days" => 30]),
            "page" => Zugriff::inhalt(["title" => "Kursseite", "slug" => "kursseite", "access_rule_id" => $r, "access_for_days" => 30], "pages"), "rezept" => Zugriff::inhalt(["title" => "Kursrezept", "slug" => "kursrezept", "content_type_id" => $typ, "access_rule_id" => $r], "content_entries")];
        foreach (range(1, 25) as $i) { Zugriff::inhalt(["title" => "Lektion " . $i, "slug" => "lektion-" . $i, "access_rule_id" => $r, "access_after_days" => 30 + $i]); } Zugriff::merker();
        $ids["url"] = parse_url(CMS\Services\PermalinkService::getInstance()->buildPostUrl(Zugriff::zeile($ids["post"]), "de"), PHP_URL_PATH); Zugriff::antworte($ids);', [$r->id['mona'], $pakete[0]]);
    $r->pdo->exec('DELETE FROM cms_content_edit_locks');
    putenv('CMS_RIGHTS_ADMIN=' . json_encode([LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD]));
    putenv('CMS_RIGHTS_MEMBER=' . json_encode(['mona', Redaktion::PASSWORT]));
    $teil = static function (string $name) use ($node, $r, $ids): void {
        $zeilen = [];
        exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $r->site->base, $name, (string) json_encode($ids), (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $zeilen, $code);
        $fertig = false;
        foreach ($zeilen as $zeile) {
            $ergebnis = json_decode($zeile, true);
            if (is_array($ergebnis) && isset($ergebnis['label'])) {
                T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) ($ergebnis['detail'] ?? ''));
            } else {
                $fertig = $fertig || $zeile === 'fertig';
                if (str_starts_with($zeile, 'axe-core fehlt')) {
                    T::info($zeile);
                }
            }
        }
        T::check($code === 0 && $fertig, 'Ablauf „' . $name . '“ vollständig', implode("\n", array_slice($zeilen, -30)));
    };
    $teil('verwaltung');
    T::same('7', (string) $r->wert("SELECT access_after_days FROM cms_posts WHERE id = {$ids['post']}"), 'Zeitangabe mit der Tastatur gespeichert');
    $r->pdo->exec("UPDATE cms_posts SET access_after_days = 30 WHERE id = {$ids['post']}");
    $teil('mitglied');
});
