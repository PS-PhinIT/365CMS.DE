<?php
/** Gemeinsame Schritte der Suiten für Arbeitsfassungen: Prüfungen aus dem Prozess der Testinstallation und zufällige Abläufe. */

declare(strict_types=1);

final class Teile
{
    /** Prüfungen einer Datei, die `helfer.php` lädt und mit `@@`, JSON, `@@` antwortet. */
    public static function dienst(LiveSite $site, string $datei): bool
    {
        $ausgabe = $site->runPhp('require ' . var_export($datei, true) . ';');
        [$davor, $json] = explode('@@', $ausgabe) + ['', ''];
        $pruefungen = json_decode($json, true);
        if (!T::check(is_array($pruefungen), 'Alle Teile laufen durch', mb_substr($ausgabe, 0, 3000))) {
            return false;
        }
        $abschnitte = [];
        foreach ($pruefungen as [$abschnitt, $ok, $text, $detail]) {
            $abschnitte[$abschnitt][] = [$ok, $text, $detail];
        }
        foreach ($abschnitte as $abschnitt => $eintraege) {
            T::run($abschnitt, static function () use ($eintraege): void {
                foreach ($eintraege as [$ok, $text, $detail]) {
                    T::check($ok, $text, $detail);
                }
            });
        }

        return T::check(trim($davor) === '', 'Keine PHP-Meldung', mb_substr($davor, 0, 2000));
    }

    /**
     * Zufällige Abläufe mit mehreren Fenstern; CMS_TEST_SEED und CMS_TEST_RUNS wählen andere und mehr davon.
     *
     * @param array<string, string> $arten Schlüssel aus `Ablauf::ARTEN` => Name
     */
    public static function zufall(LiveSite $site, array $arten, int $vorgabe): void
    {
        $start = (int) (getenv('CMS_TEST_SEED') ?: 1);
        $anzahl = (int) (getenv('CMS_TEST_RUNS') ?: $vorgabe);
        foreach ($arten as $art => $name) {
            T::run('Zufällige Abläufe mit mehreren Fenstern: ' . $name, static function () use ($site, $art, $start, $anzahl, $vorgabe): void {
                $ausgabe = $site->runPhp("\$art = '{$art}'; \$start = {$start}; \$anzahl = {$anzahl}; \$sekunden = " . max(20, $anzahl / 4) . '; require ' . var_export(__DIR__ . '/ablaeufe.php', true) . ';');
                [$davor, $json] = explode('@@', $ausgabe) + ['', ''];
                $ergebnis = json_decode($json, true);
                if (!T::check(is_array($ergebnis) && trim($davor) === '', 'Abläufe laufen durch, keine PHP-Meldung', mb_substr($ausgabe, 0, 3000))) {
                    return;
                }
                T::info($ergebnis['laeufe'] . ' Abläufe in ' . $ergebnis['sekunden'] . ' s: ' . json_encode($ergebnis['zaehler'], JSON_UNESCAPED_UNICODE));
                T::same([], $ergebnis['funde'], 'nichts ungefragt ersetzt, verworfen oder veröffentlicht, keine Schleife');
                T::check($ergebnis['funde'] !== [] || $ergebnis['laeufe'] >= min($vorgabe >= 100 ? 30 : 20, $anzahl) && count($ergebnis['zaehler']) >= 10, 'genug Abläufe und Ausgänge', json_encode($ergebnis['zaehler']));
            });
        }
    }
}
