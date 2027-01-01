<?php
/**
 * public-upload: Annahme von Dateien auf der öffentlichen Upload-Seite (4.5.2; T452-20 bis T452-23, T452-30 bis T452-34, T452-42) in einer frischen Installation.
 *
 * `arten.php` prüft Dateiarten und Inhalt, `zugang.php` Zugänge, Einladungen und Passwort, `annahme.php` Teilstücke, Grenzen und Ablage,
 * `bestand.php` Ablehnen, Aufbewahrung, Auskunft und Löschung, `eingang.php` Übernehmen in Medien und Downloads, `anfrage.php` echte Anfragen mit Dateien und zwei Abschlüsse zugleich.
 * `eingang-seite.php` und `eingang-browser.cjs` prüfen „Eingegangene Dateien“ in der Verwaltung (T452-40, T452-41). `seite.php` prüft die öffentliche Seite
 * ohne JavaScript, `unterordner.php` eine Website im Unterordner, `verwaltung.php` Einstellungen und Einladungen, `meldung.php` die Mails, `browser.php` mit `browser.cjs` beides im Browser (CMS_TEST_AXE nennt axe). Für MySQL: CMS_TEST_DB_HOST="127.0.0.1;port=3308".
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once dirname(__DIR__) . '/content-drafts/teile.php';

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('Texte in beiden Sprachen', static function (): void {
    $wurzel = dirname(__DIR__, 2) . '/CMS';
    $texte = [];
    foreach (['de', 'en'] as $sprache) {
        preg_match_all('/^  "public_upload\.([a-z_.]+)": "(.+)"$/m', (string) file_get_contents("{$wurzel}/lang/{$sprache}.yaml"), $treffer);
        $texte[$sprache] = array_combine($treffer[1], array_map(static function (string $text): array {
            preg_match_all('/\{[a-z]+\}/', $text, $platz);

            return $platz[0];
        }, $treffer[2]));
    }
    T::same($texte['de'], $texte['en'], 'gleiche Namen und Platzhalter');
    $benutzt = [];
    foreach (glob($wurzel . '/core/Services/PublicUpload/*.php') as $datei) {
        $code = (string) file_get_contents($datei);
        preg_match_all('/\'public_upload\.([a-z_.]+[a-z])\'/', $code, $treffer);
        array_push($benutzt, ...$treffer[1]);
        preg_match_all('/(?:->failure|->fileFailure|self::error)\(\'([a-z_]+)\'/', $code, $treffer);
        array_push($benutzt, ...array_map(static fn (string $name): string => 'error.' . $name, $treffer[1]));
    }
    // Verwaltung: Der Eingang setzt den Anfang des Schlüssels selbst davor.
    foreach ([...glob($wurzel . '/admin/modules/uploads/UploadInbox*.php'), ...glob($wurzel . '/admin/views/uploads/inbox*.php')] as $datei) {
        preg_match_all('/(?:self::text|UploadInboxModule::text|\$u[id]T)\(\'([a-z_.]+[a-z])\'/', (string) file_get_contents($datei), $treffer);
        array_push($benutzt, ...array_map(static fn (string $name): string => 'inbox.' . $name, $treffer[1]));
    }
    foreach (glob($wurzel . '/views/upload/*.php') as $datei) {
        preg_match_all('/\$t\(\'([a-z_.]+[a-z])\'/', (string) file_get_contents($datei), $treffer);
        array_push($benutzt, ...array_map(static fn (string $name): string => 'page.' . $name, $treffer[1]));
    }
    foreach ([...glob($wurzel . '/admin/views/uploads/page-*.php'), $wurzel . '/admin/modules/uploads/UploadPageModule.php'] as $datei) {
        preg_match_all('/(?:upT|self::text)\(\'([a-z_.]+[a-z])\'/', (string) file_get_contents($datei), $treffer);
        array_push($benutzt, ...array_map(static fn (string $name): string => 'admin.' . $name, $treffer[1]));
    }
    // Im Skript stehen die Namen von `page.js.` und einige Fehler.
    preg_match_all('/[^.\w]text\(\'([a-z_]+)\'/', (string) file_get_contents($wurzel . '/assets/js/upload-page.js'), $treffer);
    $fehler = ['no_files', 'too_many_files', 'file_too_large', 'submission_too_large', 'empty'];
    array_push($benutzt, ...array_map(static fn (string $name): string => (in_array($name, $fehler, true) ? 'error.' : 'page.js.') . $name, $treffer[1]));
    $benutzt = array_unique([...$benutzt, ...array_map(static fn (string $name): string => 'error.' . $name, ['type', 'no_extension', 'double_extension', 'empty', 'content', 'macro', 'too_many_files', 'file_too_large', 'submission_too_large',
        'inbox_full', 'disk_full', 'unknown', 'offset', 'write', 'chunk', 'name_required', 'email_required', 'message_required']), ...array_map(static fn (string $name): string => 'blocked.' . $name, ['php', 'script', 'program', 'html', 'svg', 'xml', 'macro', 'server'])]);
    T::check(count($benutzt) > 45, 'Suche findet die Aufrufe', (string) count($benutzt));
    T::same([], array_values(array_diff($benutzt, array_keys($texte['de']))), 'jeder benutzte Text ist da');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('hochladen');
foreach (['mona' => 'member', 'emil' => 'editor'] as $name => $rolle) {
    $site->createUser($name, 'Hochladen-Kennwort-7!' . $name, $rolle);
}
T::info('Datenbank ' . $site->pdo()->query('SELECT VERSION()')->fetchColumn());

foreach (['arten', 'zugang', 'annahme', 'bestand', 'eingang', 'meldung'] as $teil) {
    Teile::dienst($site, __DIR__ . "/{$teil}.php");
}
require __DIR__ . '/anfrage.php';
require __DIR__ . '/eingang-seite.php';
require __DIR__ . '/oeffentlich.php';

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE).*$/mi', $site->logs(), $zeilen);
T::same([], $zeilen[0], 'keine Fehler im Protokoll');
$site->stop();
T::finish('public-upload');
