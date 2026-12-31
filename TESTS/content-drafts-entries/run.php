<?php
/**
 * content-drafts-entries: Arbeitsfassung für eigene Einträge und die Wissensdatenbank (4.5.0) in einer frischen Installation.
 *
 * `dienst.php` prüft die Provider im Prozess: Veröffentlichen gegen direktes Speichern, unbekannte Blöcke, Versionen, Rechte je Inhaltstyp,
 * Löschen und Medien. Danach laufen die zufälligen Abläufe aus content-drafts mit beiden Typen; CMS_TEST_SEED und CMS_TEST_RUNS wählen
 * andere und mehr davon. `editor.php` bedient beide Editoren über echte Anfragen mit mehreren Konten und ohne JavaScript.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

require dirname(__DIR__) . '/content-drafts-editor/fenster.php';

$site = Fenster::$site = LiveSite::start('eintragsfassung');
$pdo = $site->pdo();
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
$site->createUser('redakteur', 'Redakteur-Live-2026!x', 'editor');
$site->createUser('autor', 'Autor-Live-2026!x', 'author');
$site->createUser('bernd', 'Pruef-Kennwort-2!', 'admin');
foreach ([['editor', 'manage_content_notiz', true], ['author', 'edit_content_notiz', true], ['author', 'manage_content_notiz', false], ['author', 'notiz.publish', false]] as [$rolle, $recht, $erteilt]) {
    $site->grant($rolle, $recht, $erteilt);
}
$pdo->exec("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json) VALUES (1000, 'Angaben', 'angaben', '[\"notiz\",\"kb_entry\"]')");
$pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES (1000, 'Preis', 'preis', 'number'), (1000, 'Hinweis', 'hinweis', 'text')");

$ausgabe = $site->runPhp('require ' . var_export(__DIR__ . '/dienst.php', true) . ';');
$teile = explode('@@', $ausgabe);
$pruefungen = json_decode($teile[1] ?? '', true);
if (T::check(is_array($pruefungen), 'Alle Teile laufen durch', mb_substr($ausgabe, 0, 3000))) {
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
    T::check(trim($teile[0]) === '', 'Keine PHP-Meldung', mb_substr($teile[0], 0, 2000));
}

// Zwei Konten, die beide Bereiche bearbeiten dürfen.
$pdo->exec("UPDATE cms_users SET role = 'admin' WHERE username = 'redakteur'");
foreach (['content_entry' => 'eigene Einträge', 'kb_entry' => 'Wissensdatenbank'] as $art => $name) {
    T::run('Zufällige Abläufe mit mehreren Fenstern: ' . $name, static function () use ($site, $art): void {
        $start = (int) (getenv('CMS_TEST_SEED') ?: 1);
        $anzahl = (int) (getenv('CMS_TEST_RUNS') ?: 40);
        $ausgabe = $site->runPhp("\$art = '{$art}'; \$start = {$start}; \$anzahl = {$anzahl}; \$sekunden = " . max(15, $anzahl / 4) . '; require ' . var_export(dirname(__DIR__) . '/content-drafts/ablaeufe.php', true) . ';');
        $teile = explode('@@', $ausgabe);
        $ergebnis = json_decode($teile[1] ?? '', true);
        if (!T::check(is_array($ergebnis) && trim($teile[0]) === '', 'Abläufe laufen durch, keine PHP-Meldung', mb_substr($ausgabe, 0, 3000))) {
            return;
        }
        T::same([], $ergebnis['funde'], 'nichts ungefragt ersetzt, verworfen oder veröffentlicht, keine Schleife');
        T::check($ergebnis['funde'] !== [] || $ergebnis['laeufe'] >= min(20, $anzahl) && count($ergebnis['zaehler']) >= 10, 'genug Abläufe und Ausgänge', json_encode($ergebnis['zaehler']));
    });
}

require __DIR__ . '/editor.php';

T::finish();
