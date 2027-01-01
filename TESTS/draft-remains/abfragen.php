<?php
/** Teil von draft-remains: Datenbankabfragen beim Öffnen, Speichern und Veröffentlichen von Einträgen (A45-0-Z5-01, A45-0-Z5-06). */

declare(strict_types=1);

$zaehler = $site->dir . '/private/abfragen.log';
file_put_contents($site->dir . '/private/live-prepend.php', "register_shutdown_function(static function (): void {\n    if (class_exists('CMS\\\\Database', false)) {\n"
    . "        \$row = \\CMS\\Database::instance()->get_row(\"SHOW SESSION STATUS LIKE 'Questions'\");\n        file_put_contents(" . var_export($zaehler, true) . ", ((int) \$row->Value) . \"\\n\", FILE_APPEND);\n    }\n});\n", FILE_APPEND);
// Der Server prüft eingebundene Dateien nur alle zwei Sekunden auf Änderungen.
sleep(3);
$miss = static function (Closure $anfrage) use ($zaehler): int {
    file_put_contents($zaehler, '');
    $anfrage();
    usleep(50000);

    // Die erste Zeile ist die Anfrage selbst, die zweite die Seite danach.
    return (int) (file($zaehler)[0] ?? 0);
};

// Höchstwert und der Wert der Version 4.5.0. Nur das direkte Speichern in der Wissensdatenbank las nichts doppelt.
$grenzen = [
    'content_entry' => ['oeffnen' => [32, 33], 'direkt' => [63, 64], 'fassung' => [38, 42], 'veroeffentlichen' => [113, 123]],
    'kb_entry' => ['oeffnen' => [22, 23], 'direkt' => [31, 31], 'fassung' => [31, 33], 'veroeffentlichen' => [67, 71]],
];
foreach ($grenzen as $art => $vorgaenge) {
    T::run("Abfragen: {$art}", static function () use ($neu, $anna, $oeffne, $miss, $art, $vorgaenge): void {
        $pruefe = static function (string $vorgang, int $anzahl) use ($art, $vorgaenge): void {
            [$hoechstens, $vorher] = $vorgaenge[$vorgang];
            T::check($anzahl > 0 && $anzahl <= $hoechstens, "{$vorgang}: höchstens {$hoechstens} (4.5.0: {$vorher})", (string) $anzahl);
        };
        $id = $neu($art);
        $oeffne($art, $id, $anna);
        $pruefe('oeffnen', $miss(static fn () => $oeffne($art, $id, $anna)));
        $f = $oeffne($art, $id, $anna);
        $pruefe('direkt', $miss(static fn () => $f->druecke('Aktualisieren', ['title' => 'Direkt geändert'])));
        $f->druecke('Als Arbeitsfassung speichern', ['title' => 'Erste Fassung']);
        $pruefe('fassung', $miss(static fn () => $f->druecke('Arbeitsfassung speichern', ['title' => 'Zweite Fassung'])));
        $pruefe('veroeffentlichen', $miss(static fn () => $f->druecke('Änderungen veröffentlichen', ['title' => 'Dritte Fassung'])));
        T::check($f->erledigt && $f->wert('title') === 'Dritte Fassung', 'veröffentlicht', $f->html === '' ? 'leer' : '');
    });
}
