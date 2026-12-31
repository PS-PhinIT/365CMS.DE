<?php
/**
 * content-drafts-environment: Was um die Arbeitsfassung herum geschieht (4.5.0), in einer frischen Installation.
 *
 * `dienst.php` läuft im Prozess: Medien, Blockvorlagen, Papierkorb, Zeitzone, Links ersetzen, Mitgliedereditor, Rechtstexte, Export und
 * Import, Zähler, Datenauskunft und Kontolöschung. Danach folgen XLIFF und Links über echte Anfragen mit zwei Konten.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once dirname(__DIR__) . '/content-drafts/teile.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('umfeld');
$pdo = $site->pdo();
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
$pdo->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute(['content_additional_locales', '["fr","it"]']);
$site->createUser('redakteur', 'Redakteur-Live-2026!x', 'editor');
$site->createUser('autor', 'Autor-Live-2026!x', 'editor');
$site->createUser('bernd', 'Pruef-Kennwort-2!', 'admin');
$site->createUser('mitglied', 'Mitglied-Live-2026!x', 'member');
// Übersetzt und bearbeitet, gibt aber nichts frei.
foreach (['manage_translations' => true, 'edit_all_posts' => true, 'manage_pages' => true, 'posts.publish' => false, 'pages.publish' => false] as $recht => $erteilt) {
    $site->grant('editor', $recht, $erteilt);
}

Teile::dienst($site, __DIR__ . '/dienst.php');

require __DIR__ . '/anfragen.php';

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE).*$/mi', $site->logs(), $zeilen);
// Der nachgestellte Deadlock aus dienst.php gehört ins Protokoll.
T::same([], array_values(array_filter($zeilen[0], static fn (string $zeile): bool => !str_contains($zeile, 'Deadlock im Test'))), 'keine Fehler im Protokoll');
$site->stop();
T::finish('content-drafts-environment');
