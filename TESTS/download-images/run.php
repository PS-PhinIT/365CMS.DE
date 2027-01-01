<?php
/**
 * download-images: Bilder der Downloads (4.5.3; T453-10 bis T453-16, T453-64) in einer frischen Installation.
 *
 * `anzeige.php` prüft Rangfolge und Ausgabe auf der Website, `verwaltung.php` Formulare, Rechte und Dateien, `dienst.php` Übernahme
 * aus lokalen Dateien und Verweise der Medienverwaltung (im Prozess der Installation), `browser.php` mit `browser.cjs` Galerie und
 * Verwaltung bei 390 und 1280 Pixeln (CMS_TEST_AXE nennt axe). Für MySQL: CMS_TEST_DB_HOST="127.0.0.1;port=3308".
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once dirname(__DIR__) . '/content-drafts/teile.php';
require_once __DIR__ . '/helfer.php';

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('Texte in beiden Sprachen', static function (): void {
    $wurzel = dirname(__DIR__, 2) . '/CMS';
    $texte = [];
    foreach (['de', 'en'] as $sprache) {
        preg_match_all('/^  "downloads\.((?:images|gallery)\.[a-z_.]+)": "(.+)"$/m', (string) file_get_contents("{$wurzel}/lang/{$sprache}.yaml"), $treffer);
        $texte[$sprache] = array_combine($treffer[1], array_map(static function (string $text): array {
            preg_match_all('/%[sd]|\{[a-z]+\}/', $text, $platz);

            return $platz[0];
        }, $treffer[2]));
    }
    T::same($texte['de'], $texte['en'], 'gleiche Namen und Platzhalter');
    $benutzt = [];
    foreach (['admin/views/downloads/edit-images.php', 'admin/views/downloads/edit.php', 'admin/views/downloads/categories.php', 'admin/modules/downloads/DownloadsModule.php'] as $datei) {
        preg_match_all("/'downloads\.(images\.[a-z_.]+[a-z])'/", (string) file_get_contents("{$wurzel}/{$datei}"), $treffer);
        array_push($benutzt, ...$treffer[1]);
    }
    preg_match_all("/(?:self::failure\(|return )'([a-z_]+)'/", (string) file_get_contents($wurzel . '/core/Services/Downloads/DownloadImageService.php'), $treffer);
    $allgemein = ['unavailable', 'download_not_found', 'category_not_found', 'in_trash', 'save_failed', 'upload_failed'];
    array_push($benutzt, ...array_map(static fn (string $name): string => 'images.error.' . $name, array_diff($treffer[1], $allgemein)));
    T::check(count(array_unique($benutzt)) > 40, 'Suche findet die Aufrufe', (string) count(array_unique($benutzt)));
    T::same([], array_values(array_diff($benutzt, array_keys($texte['de']))), 'jeder benutzte Text ist da');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('download-images');
T::info('Datenbank ' . $site->pdo()->query('SELECT VERSION()')->fetchColumn());
$bilder = new Bilder($site);

require __DIR__ . '/anzeige.php';
require __DIR__ . '/verwaltung.php';
Teile::dienst($site, __DIR__ . '/dienst.php');
require __DIR__ . '/browser.php';

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE).*$/mi', $site->logs(), $zeilen);
// Die Prüfung mit zu vielen Dateien löst diese Meldung von PHP absichtlich aus.
T::same([], array_values(array_filter($zeilen[0], static fn (string $zeile): bool => !str_contains($zeile, 'Maximum number of allowable file uploads'))), 'keine Fehler im Protokoll');
$site->stop();
T::finish('download-images');
