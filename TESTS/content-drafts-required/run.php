<?php
/**
 * content-drafts-required: Freigabepflicht für veröffentlichte Inhalte (4.5.0; T450-50, T450-51, S450-03) in einer frischen Installation.
 *
 * `schreibwege.php` sucht im Quelltext nach allen Stellen, die Inhaltstabellen ändern, und verlangt für jede eine Behandlung.
 * `dienst.php` geht jeden Weg mit Pflicht ohne und mit Freigaberecht und ohne Pflicht durch, `editor.php` bedient die Oberfläche mit einem
 * Konto ohne Freigaberecht.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once dirname(__DIR__) . '/content-drafts/teile.php';

T::$verbose = in_array('-v', $argv ?? [], true);

require __DIR__ . '/schreibwege.php';

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

require dirname(__DIR__) . '/content-drafts-editor/fenster.php';

$site = Fenster::$site = LiveSite::start('pflicht');
$pdo = $site->pdo();
$pdo->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute(['content_additional_locales', '["fr"]']);
$site->createUser('autor', 'Autor-Live-2026!x', 'editor');
$site->createUser('bernd', 'Pruef-Kennwort-2!', 'admin');
$site->createUser('verwalter', 'Verwalter-Live-2026!x', 'author');
// Bearbeitet alles, gibt aber nichts frei.
foreach (['manage_translations' => true, 'edit_all_posts' => true, 'manage_pages' => true, 'delete_all_posts' => true, 'blocks.reusable' => true, 'edit_content_notiz' => true, 'manage_content_notiz' => false, 'posts.publish' => false, 'pages.publish' => false] as $recht => $erteilt) {
    $site->grant('editor', $recht, $erteilt);
}
// Verwaltet die Website, ohne Inhalte freizugeben.
foreach (['manage_settings' => true, 'edit_all_posts' => true, 'posts.publish' => false] as $recht => $erteilt) {
    $site->grant('author', $recht, $erteilt);
}

Teile::dienst($site, __DIR__ . '/dienst.php');

require __DIR__ . '/editor.php';

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE).*$/mi', $site->logs(), $zeilen);
T::same([], $zeilen[0], 'keine Fehler im Protokoll');
$site->stop();
T::finish('content-drafts-required');
