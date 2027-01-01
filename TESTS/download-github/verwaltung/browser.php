<?php
/** Teil von download-github: Verwaltung im Browser bei 390 und 1280 Pixeln, mit Tastatur, ohne JavaScript und mit axe (T453-30, T453-35, T453-48). */

declare(strict_types=1);

T::run('Verwaltung im Browser', static function () use ($verwaltung): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $site = $verwaltung->site;
    $dateien = ['a/README.md' => "# A\n\n![Bild](eins.png)\n\nErster Text.", 'a/eins.png' => Bilder::bild('png', 900, 600), 'viele/x' => '1', 'sehr-langer-ordnername-ohne-leerzeichen-der-auf-schmalen-anzeigen-umbrechen-muss-und-nicht-ueber-den-rand-laeuft/x' => '1', 'modul' => ['submodul' => str_repeat('c', 40)]];
    for ($i = 1; $i <= 30; $i++) {
        $dateien[sprintf('viele/datei%02d.ps1', $i)] = (string) $i;
    }
    $verwaltung->github('anna/browser', $dateien);
    $kategorie = $verwaltung->kategorie('Im Browser');
    $verwaltung->github('anna/stand', ['a/README.md' => "# A\n\n![Bild](eins.png)\n\nErster Text.", 'a/eins.png' => Bilder::bild('png', 900, 600), 'b/x' => '1', 'c/x' => '1']);
    $quelle = $verwaltung->verbinden($verwaltung->kategorie('Stand'), 'https://github.com/anna/stand', ['updates' => 'report']);
    $ids = $verwaltung->anlegen($quelle, ['a', 'b']);
    $verwaltung->github('anna/stand', ['a/README.md' => "# A\n\nZweiter Text.", 'a/eins.png' => Bilder::bild('png', 900, 600), 'c/x' => '1', 'd/x' => '1'], '2027-01-01T08:00:00Z');
    $verwaltung->abgleich($quelle);
    $lauf = (int) $verwaltung->wert('SELECT MAX(id) FROM cms_downloads_source_runs');

    putenv('CMS_GITHUB_ADMIN=' . LiveSite::ADMIN_USER . "\n" . LiveSite::ADMIN_PASSWORD);
    $angaben = ['kategorie' => $kategorie, 'quelle' => $quelle, 'lauf' => $lauf, 'download' => (int) $ids['a']];
    $zeilen = [];
    exec(implode(' ', array_map(escapeshellarg(...), [$node, dirname(__DIR__) . '/verwaltung.cjs', $site->base, (string) json_encode($angaben)])) . ' 2>&1', $zeilen, $code);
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
    T::check($code === 0 && $fertig, 'Ablauf vollständig', implode("\n", array_slice($zeilen, -25)));
    $neu = (int) $verwaltung->wert("SELECT MAX(id) FROM cms_downloads_sources WHERE category_id = {$kategorie}");
    T::same(31, count($verwaltung->eintraege($neu)), 'im Browser ausgewählte Einträge angelegt');
});
