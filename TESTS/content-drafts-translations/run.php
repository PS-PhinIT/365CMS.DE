<?php
/**
 * content-drafts-translations: Arbeitsfassung je weiterer Sprachfassung (4.5.0) in einer frischen Installation.
 *
 * `dienst.php` prüft den Provider im Prozess: Veröffentlichen gegen direktes Speichern, Rechte, Löschen, Medien, Fingerabdrücke und die
 * englischen SEO-Angaben. `editor.php` bedient die Seite „Übersetzungen“ über echte Anfragen mit zwei Konten und ohne JavaScript. Dazu
 * laufen die zufälligen Abläufe aus content-drafts für Seiten, Einträge, Wissensdatenbank und Downloads; Beiträge spielt content-drafts durch.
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

require dirname(__DIR__) . '/content-drafts-editor/fenster.php';

$site = Fenster::$site = LiveSite::start('sprachfassung');
$pdo = $site->pdo();
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
$pdo->prepare('REPLACE INTO cms_settings (option_name, option_value) VALUES (?, ?)')->execute(['content_additional_locales', '["fr","it"]']);
$site->createUser('redakteur', 'Redakteur-Live-2026!x', 'editor');
$site->createUser('autor', 'Autor-Live-2026!x', 'author');
foreach (['manage_translations', 'edit_all_posts', 'posts.publish', 'manage_pages', 'pages.publish', 'manage_downloads', 'manage_knowledgebase', 'manage_content_notiz'] as $recht) {
    $site->grant('editor', $recht);
}
// Darf übersetzen, aber nichts veröffentlichen.
foreach (['manage_translations' => true, 'edit_all_posts' => true, 'posts.publish' => false] as $recht => $erteilt) {
    $site->grant('author', $recht, $erteilt);
}

Teile::dienst($site, __DIR__ . '/dienst.php');

Teile::zufall($site, ['page/fr' => 'Seiten', 'content_entry/fr' => 'Einträge', 'kb_entry/en' => 'Wissensdatenbank', 'download/fr' => 'Downloads'], 40);

require __DIR__ . '/editor.php';

T::finish();
