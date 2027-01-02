<?php
/** `browser.cjs` mit Playwright starten: Seite, Karte, Rückfrage und Sammelaktion mit Tastatur, axe, zwei Breiten, mit und ohne Skript (T461-95, T461-96). */

declare(strict_types=1);

T::run('Bedienung im Browser', static function () use ($r, $p, $paket): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $p->leeren();
    $ids = ['regel' => $p->anlegen('Nur Premium', ['plans' => [(string) $paket], 'notice_de' => 'Werde Mitglied.']), 'offen' => $p->anlegen('Angemeldete')];
    $ids['kategorie'] = $r->einfuegen('post_categories', ['name' => 'Intern', 'slug' => 'intern', 'access_rule_id' => $ids['regel']]);
    foreach (['post', 'page', 'projekt'] as $art) {
        $ids[$art] = $p->inhalt($art, 'admin', $ids['kategorie'], $ids['regel'], ['title' => 'Inhalt mit Regel']);
    }
    $r->pdo->exec('DELETE FROM cms_content_edit_locks');
    putenv('CMS_RIGHTS_PASSWORD=' . Redaktion::PASSWORT);
    putenv('CMS_RIGHTS_ADMIN=' . json_encode([LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD]));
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
    $teil('seiten');
    $teil('tastatur');
    T::same(1, (int) $r->wert("SELECT COUNT(*) FROM cms_access_rules WHERE name = 'Mit der Tastatur'"), 'Regel aus dem Browser gespeichert');
    T::same($ids['offen'], $p->regelVon('post', $ids['post']), 'Karte des Beitrags mit der Tastatur geändert');
    T::same(0, $p->regelVon('page', $ids['page']), 'Sammelaktion im Browser ausgeführt');
    $r->pdo->exec("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('language', 'en', 1) ON DUPLICATE KEY UPDATE option_value = 'en'");
    $teil('englisch');
    $r->pdo->exec("UPDATE cms_settings SET option_value = 'de' WHERE option_name = 'language'");
});
