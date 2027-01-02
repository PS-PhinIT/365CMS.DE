<?php
/**
 * content-editors: Beiträge und Seiten in der Verwaltung ohne Administratorrolle (Release 4.6.1, `content.editors`). Wegwerf-Installationen
 * über HTTP mit mehreren Rollen, auf MariaDB oder MySQL (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`).
 *
 * `zugang.php` Standardrollen wie in 4.6.0, geöffnete Seiten, Menü, Startseite, Links (T461-01, T461-02), `grenzen.php` was Administratoren
 * vorbehalten bleibt, per Aufruf abgelehnt, `bereich.php` fremde Nummern, Live-Vorschau, Notizen, Knöpfe mit Bereichsregel (T461-49, T461-52),
 * `hochladen.php` Hochladen im Editor, temporäre Dateien je Konto, Blöcke, Mediathek (T461-44), `browser.php` Editor in Chromium.
 *
 *   php TESTS/content-editors/run.php [-v]      einzelne Teile: CONTENT_EDITORS_TEILE=zugang,hochladen
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once __DIR__ . '/helfer.php';

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('Texte in beiden Sprachen, Recht nicht per Registrierung und nicht in der Ansicht', static function (): void {
    $wurzel = dirname(__DIR__, 2);
    $schluessel = static function (string $sprache) use ($wurzel): array {
        preg_match_all('/^  "(content_editors\.[a-z_]+)": ".+"$/m', (string) file_get_contents($wurzel . '/CMS/lang/' . $sprache . '.yaml'), $treffer);
        sort($treffer[1]);

        return $treffer[1];
    };
    T::check(count($schluessel('de')) >= 9, 'Texte vorhanden');
    T::same($schluessel('de'), $schluessel('en'), 'dieselben Schlüssel');
    $quelle = (string) file_get_contents($wurzel . '/CMS/core/Services/UserService.php');
    T::check(preg_match("/REGISTRATION_BLOCKED_CAPABILITIES = \[[^]]*'content\.editors'/s", $quelle) === 1, 'Registrierung vergibt content.editors nie');
    T::check(!str_contains((string) file_get_contents($wurzel . '/CMS/core/Services/ViewAs/ViewAsPolicy.php'), 'content.editors'), 'Ansicht als Benutzer lässt content.editors nicht durch');
});

if (!LiveSite::configured()) {
    echo '  ' . LiveSite::skipNotice() . PHP_EOL;
    T::info(LiveSite::skipNotice());
    T::finish();
}

$r = new Redaktion('contenteditors');
$news = $r->einfuegen('post_categories', ['name' => 'News', 'slug' => 'news']);
$technik = $r->einfuegen('post_categories', ['name' => 'Technik', 'slug' => 'technik']);
// Standardrollen ohne Zusatz, danach Rollen mit dem neuen Recht.
foreach (['mitglied' => 'member', 'autorin' => 'author', 'editorin' => 'editor'] as $name => $rolle) {
    $r->konto($name, $rolle);
}
$alles = ['content.editors', 'edit_all_posts', 'delete_all_posts', 'manage_pages', 'view_editorial_calendar', 'manage_translations', 'manage_trash', 'posts.publish', 'pages.publish'];
$r->konto('rita', 'redaktion', $alles);
$r->konto('robert', 'redaktion');
$r->konto('theo', 'texter', ['content.editors', 'edit_own_posts', 'delete_own_posts']);
$r->konto('nina', 'nachrichten', $alles);
$r->konto('olga', 'ohne_inhalt', ['content.editors', 'posts.view']);
$r->konto('mara', 'medien', ['content.editors', 'edit_all_posts', 'manage_media', 'upload_downloads']);
$beitrag = [
    'news' => $r->inhalt('posts', 'Meldung', 'rita', $news), 'technik' => $r->inhalt('posts', 'Anleitung', 'rita', $technik), 'theo' => $r->inhalt('posts', 'Eigener', 'theo', $technik),
];
$seite = ['news' => $r->inhalt('pages', 'Newsseite', 'rita', $news), 'technik' => $r->inhalt('pages', 'Technikseite', 'rita', $technik)];

foreach (array_filter(explode(',', (string) getenv('CONTENT_EDITORS_TEILE'))) ?: ['zugang', 'grenzen', 'bereich', 'hochladen', 'browser'] as $teil) {
    require __DIR__ . '/' . $teil . '.php';
}

T::run('Keine Fehler im Protokoll', static function () use ($r): void {
    T::same('', $r->fehler(), 'PHP-Meldungen und abgebrochene Aufrufe');
});

T::finish('content-editors');
