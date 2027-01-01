<?php
/** Teil von download-images: Galerie und Verwaltung im Browser bei 390 und 1280 Pixeln, mit Maus, Tastatur, ohne JavaScript und mit axe (T453-14). */

declare(strict_types=1);

T::run('T453-14 Galerie und Verwaltung im Browser', static function () use ($site, $bilder): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $ordner = $site->dir . '/private/browser-bilder';
    mkdir($ordner);
    file_put_contents($ordner . '/eins.png', Bilder::bild('png', 300, 200));
    file_put_contents($ordner . '/zwei.jpg', Bilder::bild('jpg', 200, 300));
    $galerie = $bilder->download('Galerie', 'galerie', ['description' => '{"blocks":[{"type":"paragraph","data":{"text":"Beschreibung"}}]}']);
    $gross = $bilder->medium('browser/gross.jpg', 1400, 900);
    $hoch = $bilder->medium('browser/hoch.png', 500, 900);
    $karte = $bilder->medium('browser/karte.png', 600, 400);
    $bilder->speichere($galerie, ['new_paths' => "{$gross}\n{$hoch}\n{$karte}"]);
    [$a, $b] = $bilder->nummern($galerie);
    $bilder->speichere($galerie, ["shots[{$a}][alt_de]" => 'Liste der Regeln', "shots[{$a}][caption_de]" => 'Alle Regeln auf einen Blick', "shots[{$b}][caption_de]" => 'Hohes Bild ohne Alternativtext', "shots[{$b}][decorative]" => '1']);
    $bilder->einstellung('show_card_images', '1');
    $nur = $bilder->download('Mit Titel', 'mit-titel', ['cover_media' => $karte]);
    $bilder->speichere($nur, ['cover_media' => $karte, 'cover_alt[de]' => 'Karte', 'new_paths' => $gross]);
    $leer = $bilder->download('Leer', 'leer');
    $laufe = static function (string $abschnitt, array $angaben) use ($node, $site, $ordner): void {
        putenv('CMS_IMAGES_ADMIN=' . LiveSite::ADMIN_USER . "\n" . LiveSite::ADMIN_PASSWORD);
        $zeilen = [];
        exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, $abschnitt, $ordner, (string) json_encode($angaben)])) . ' 2>&1', $zeilen, $code);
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
        T::check($code === 0 && $fertig, "{$abschnitt}: Ablauf vollständig", implode("\n", array_slice($zeilen, -25)));
    };
    $laufe('galerie', ['bilder' => [$gross, $hoch, $karte]]);
    $laufe('verwaltung', ['leer' => $leer, 'galerie' => $galerie]);
    $pfade = $bilder->screenshots($leer);
    T::same([3, '/uploads/browser/gross.jpg'], [count($pfade), $pfade[0] ?? ''], 'verwaltung: gespeicherte Reihenfolge nach dem Verschieben');
    $bilder->einstellung('show_card_images', '0');
});
