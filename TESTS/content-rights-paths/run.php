<?php
/**
 * content-rights-paths: Bereichsregeln auf allen Wegen neben dem Editor (Release 4.6.1; T461-23 bis T461-33, T461-42, T461-48, T461-51 bis
 * T461-53, S461-06 bis S461-08, S461-12 bis S461-14) in einer frischen Installation, auf MariaDB oder MySQL.
 *
 * `lesewege.php` ordnet jede Abfrage im Quelltext einer Behandlung zu; die Schreibwege W1 bis W23 stehen in
 * `TESTS/content-drafts-required/schreibwege.php`. `dienst.php` prüft Listen, Zähler, Sammelaktionen, Papierkorb, Kalender, Übersetzungen,
 * XLIFF, Freigabe, Notizen, Pakete und die Werkzeuge der ganzen Website, `seiten.php` dieselben Mengen und die Schnittstellen über HTTP.
 *
 *   php TESTS/content-rights-paths/run.php [-v]      Datenbankteil nur mit CMS_TEST_DB_HOST/CMS_TEST_DB_USER
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once dirname(__DIR__) . '/content-drafts/teile.php';
require_once dirname(__DIR__) . '/content-editors/helfer.php';

T::$verbose = in_array('-v', $argv ?? [], true);

require __DIR__ . '/lesewege.php';

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$r = new Redaktion('rechtewege');
T::info('Datenbank ' . $r->pdo->query('SELECT VERSION()')->fetchColumn());
$r->pdo->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute(['content_additional_locales', '["fr","it"]']);
$rechte = ['content.editors', 'edit_all_posts', 'delete_all_posts', 'manage_pages', 'posts.publish', 'pages.publish', 'manage_translations', 'manage_trash', 'view_editorial_calendar', 'content.review', 'content.releases', 'manage_content_notiz', 'blocks.reusable'];
// Drei Rollen mit denselben Rechten: zwei bekommen Regeln, eine bleibt ohne.
foreach (['nina' => 'nachrichten', 'nils' => 'nachrichten', 'tina' => 'technikteam', 'rita' => 'redaktion', 'rudi' => 'redaktion'] as $name => $rolle) {
    $r->konto($name, $rolle, $rechte);
}
$news = $r->einfuegen('post_categories', ['name' => 'News', 'slug' => 'news']);
$technik = $r->einfuegen('post_categories', ['name' => 'Technik', 'slug' => 'technik']);

Teile::dienst($r->site, __DIR__ . '/dienst.php');
require __DIR__ . '/seiten.php';

T::run('Keine Fehler im Protokoll', static function () use ($r): void {
    T::same('', $r->fehler(), 'PHP-Meldungen und abgebrochene Aufrufe');
});

T::finish('content-rights-paths');
