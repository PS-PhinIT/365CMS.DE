<?php
/**
 * content-releases: Release-Pakete prüfen, veröffentlichen und zurückziehen (4.5.1; T451-47 bis T451-55, T451-59 bis T451-64, T451-70) in einer frischen Installation.
 *
 * `dienst.php` veröffentlicht und stört dabei Anweisungen, Commit und Verbindung, `pruefung.php` geht jede Zeile der Prüftabelle und jeden
 * einzelnen Weg zum Veröffentlichen durch, `zeitplan.php` plant und lässt den Cron laufen, `ruecknahme.php` nimmt Pakete zurück,
 * `abbruch.php` beendet Prozesse und startet zwei zugleich, `cron.php` tut das mit Cron-Läufen und wechselt die Zeitzone, `seite.php`
 * bedient die Verwaltung ohne JavaScript, `browser.cjs` mit Playwright bei 390 und 1280 Pixeln. Für MySQL: CMS_TEST_DB_HOST auf dessen Adresse setzen, der Port steht dahinter
 * (`127.0.0.1;port=3308`).
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once dirname(__DIR__) . '/content-drafts/teile.php';

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('Texte in beiden Sprachen', static function (): void {
    $wurzel = dirname(__DIR__, 2) . '/CMS';
    $namen = [];
    foreach (['de', 'en'] as $sprache) {
        preg_match_all('/^  "content_releases\.([a-z_]+)": "(.+)"$/m', (string) file_get_contents("{$wurzel}/lang/{$sprache}.yaml"), $treffer);
        $namen[$sprache] = array_combine($treffer[1], array_map(static fn (string $text): string => implode(' ', preg_match_all('/%(?:\d\$)?[sd]/', $text, $platz) ? $platz[0] : []), $treffer[2]));
    }
    T::same($namen['de'], $namen['en'], 'gleiche Namen und Platzhalter');
    $benutzt = [];
    $dateien = [...glob($wurzel . '/core/Services/Content/Releases/*.php'), ...glob($wurzel . '/admin/views/content/release*.php'), $wurzel . '/admin/views/partials/content-release-hint.php', $wurzel . '/admin/modules/content/ContentReleasesModule.php', $wurzel . '/admin/content-releases.php'];
    foreach ($dateien as $datei) {
        preg_match_all('/(?:(?:ReleaseService|self)::(?:text|failure)|\$rlT)\((?:[^\'()]*\? )?\'([a-z_]+)\'/', (string) file_get_contents($datei), $treffer);
        array_push($benutzt, ...$treffer[1]);
    }
    T::check(count(array_unique($benutzt)) > 90, 'Suche findet die Aufrufe', (string) count(array_unique($benutzt)));
    T::same([], array_values(array_diff(array_unique($benutzt), array_keys($namen['de']), ['action_', 'status_'])), 'jeder benutzte Text ist da');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('pakete');
$site->pdo()->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute(['content_additional_locales', '["fr"]']);
foreach (['autor' => 'editor', 'chef' => 'freigabe', 'bernd' => 'admin', 'lena' => 'leitung', 'planer' => 'planung', 'fremd' => 'author'] as $name => $rolle) {
    $site->createUser($name, 'Pakete-Kennwort-7!' . $name, $rolle);
}
$alle = ['manage_translations' => true, 'edit_all_posts' => true, 'manage_pages' => true, 'edit_content_notiz' => true, 'manage_content_notiz' => false, 'posts.publish' => false, 'pages.publish' => false, 'content.releases' => false];
foreach (['editor' => $alle, 'freigabe' => ['posts.publish' => true, 'pages.publish' => true, 'manage_content_notiz' => true, 'content.review' => true] + $alle, 'planung' => ['content.releases' => true] + $alle,
    'leitung' => ['content.releases' => true, 'posts.publish' => true, 'pages.publish' => true, 'manage_content_notiz' => true] + $alle] as $rolle => $rechte) {
    foreach ($rechte as $recht => $erteilt) {
        $site->grant($rolle, $recht, $erteilt);
    }
}
T::info('Datenbank ' . $site->pdo()->query('SELECT VERSION()')->fetchColumn());

foreach (['dienst', 'pruefung', 'zeitplan', 'ruecknahme'] as $teil) {
    Teile::dienst($site, __DIR__ . "/{$teil}.php");
}
require __DIR__ . '/abbruch.php';
require __DIR__ . '/cron.php';
require __DIR__ . '/seite.php';
require __DIR__ . '/browser.php';

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE).*$/mi', $site->logs(), $zeilen);
// Die absichtlich herbeigeführten Fehler stehen auch dort.
$andere = array_values(array_filter($zeilen[0], static fn (string $zeile): bool => preg_match('/Platte voll|server has gone away|Commit gescheitert|content\.releases\].*1213|Redirect-Regel.*1213/', $zeile) !== 1));
T::same([], $andere, 'keine Fehler im Protokoll');
$site->stop();
T::finish('content-releases');
