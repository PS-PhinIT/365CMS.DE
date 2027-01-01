<?php
/** Teil von content-releases: Pakete für den Browserteil anlegen und `browser.cjs` starten. Nutzt `$neu` aus `seite.php`. */

declare(strict_types=1);

T::run('Bedienung im Browser bei 390 und 1280 Pixeln', static function () use ($site, $pdo, $neu): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $nummern = $neu(<<<'PHP'
        $lang = 'Ein ausgesprochen langer Titel mit Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichen';
        $bereit = Pakete::paket([...Pakete::vier(), Fassung::inhalt('post', ['status' => 'draft', 'title' => $lang])], 'publish', $lang);
        $gesperrt = Pakete::paket([Fassung::inhalt('post')], 'publish', 'Gesperrt');
        $geplant = Pakete::paket([Fassung::inhalt('post', ['status' => 'draft'])], 'publish', 'Geplant');
        Pakete::dienst()->schedule($geplant, '2030-07-01', '08:00', Fassung::als('admin'));

        return compact('bereit', 'gesperrt', 'geplant') + ['neu' => Fassung::inhalt('post', ['status' => 'draft', 'title' => $lang])->id];
    PHP);
    // Genug für mehrere Seiten der Liste.
    $pdo->exec("INSERT INTO cms_content_releases (title, status, created_by, created_at, updated_at) VALUES " . implode(', ', array_fill(0, 130, "('Füllung', 'draft', 1, '2020-01-01 00:00:00', '2020-01-01 00:00:00')")));
    putenv('CMS_RELEASES_PASSWORD=Pakete-Kennwort-7!lena');
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, (string) json_encode($nummern)])) . ' 2>&1', $zeilen, $code);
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
    T::check($code === 0 && $fertig, 'Ablauf vollständig', implode("\n", array_slice($zeilen, -30)));
});
