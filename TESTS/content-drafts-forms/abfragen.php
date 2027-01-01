<?php
/** Teil von content-drafts-forms: Datenbankabfragen beim Öffnen, Speichern und nach einer Ablehnung. */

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

    return (int) (file($zaehler)[0] ?? 0);
};

// Stand bei der Auslieferung. Wer mehr braucht, hat wahrscheinlich eine schon gelesene Zeile noch einmal gelesen.
$grenzen = [
    // Seit 4.5.1 liest jede Ansicht eines Editors mit Notizkarte einmal die Notizen des Inhalts.
    'post' => [47, 105, 66], 'page' => [40, 88, 56], 'content_entry' => [32, 68, 42], 'kb_entry' => [22, 29, 30],
    'post/fr' => [24, 44, 38], 'content_entry/fr' => [30, 51, 48],
];
foreach ($grenzen as $art => [$offen, $gespeichert, $abgelehnt]) {
    T::run("Abfragen: {$art}", static function () use ($neu, $anna, $oeffne, $miss, $art, $offen, $gespeichert, $abgelehnt, $knopfOhne, $frei, $zeile): void {
        $frei();
        $belegt = $zeile($art, $neu($art))['slug'];
        $id = $neu($art);
        $oeffne($art, $id, $anna);
        $f = null;
        $anzahl = $miss(static function () use (&$f, $oeffne, $art, $id, $anna): void {
            $f = $oeffne($art, $id, $anna);
        });
        T::check($anzahl > 0 && $anzahl <= $offen, "Öffnen: höchstens {$offen}", (string) $anzahl);
        $anzahl = $miss(static fn () => $f->druecke($knopfOhne($f), $art === 'kb_entry' ? ['title' => '', 'keyword' => ''] : ['title' => 'Abgelehnt', 'slug' => $belegt]));
        T::check(!$f->erledigt, 'abgelehnt');
        T::check($anzahl > 0 && $anzahl <= $abgelehnt, "Ablehnung: höchstens {$abgelehnt}", (string) $anzahl);
        $f = $oeffne($art, $id, $anna);
        $anzahl = $miss(static fn () => $f->druecke($knopfOhne($f), ['title' => 'Neuer Titel']));
        T::check($anzahl > 0 && $anzahl <= $gespeichert, "Direktes Speichern: höchstens {$gespeichert}", (string) $anzahl);
    });
}
