<?php
/**
 * content-drafts-review: Freigabe und Vorschau der Arbeitsfassung (4.5.0) in einer frischen Installation.
 *
 * `dienst.php` prüft Rechte, Verlauf, Zähler und Hooks auf der Ebene der Dienste, je Inhaltstyp und Sprache. `editor.php` spielt Einreichen,
 * Freigeben, Zurückgeben, Zurückziehen und die Vorschau-Links über echte Anfragen mit mehreren Konten durch, ohne JavaScript.
 * `pruefung.php` prüft je Inhaltstyp, was die prüfende Person sieht und dass nur das veröffentlicht wird. `vergleich.php` geht jede Angabe
 * jeder Blockart durch: Was öffentlich anders aussieht, muss im Vergleich stehen. `randfaelle.php` prüft Beteiligte, Vorlagen und Meldungen.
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

$site = Fenster::$site = LiveSite::start('pruefung');
$pdo = $site->pdo();
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
$pdo->prepare('REPLACE INTO cms_settings (option_name, option_value) VALUES (?, ?)')->execute(['content_additional_locales', '["fr","it"]']);
$site->createUser('redakteur', 'Redakteur-Live-2026!x', 'editor');
$site->createUser('autor', 'Autor-Live-2026!x', 'author');
$site->createUser('bernd', 'Pruef-Kennwort-2!', 'admin');
$site->createUser('clara', 'Pruef-Kennwort-3!', 'admin');
// Die Redaktion prüft Beiträge, Seiten und Notizen, der Autor darf nichts davon freigeben.
foreach (['manage_translations', 'edit_all_posts', 'posts.publish', 'manage_pages', 'pages.publish', 'manage_content_notiz', 'manage_knowledgebase'] as $recht) {
    $site->grant('editor', $recht);
}
foreach (['manage_translations' => true, 'edit_own_posts' => true, 'manage_pages' => true, 'edit_content_notiz' => true, 'posts.publish' => false, 'pages.publish' => false, 'manage_content_notiz' => false, 'notiz.publish' => false] as $recht => $erteilt) {
    $site->grant('author', $recht, $erteilt);
}
$pdo->exec("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json) VALUES (1000, 'Angaben', 'angaben', '[\"post\",\"notiz\"]')");
$pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES (1000, 'Hinweis', 'hinweis', 'text')");

Teile::dienst($site, __DIR__ . '/dienst.php');
Teile::dienst($site, __DIR__ . '/vergleich.php');

require __DIR__ . '/editor.php';
require __DIR__ . '/pruefung.php';
require __DIR__ . '/randfaelle.php';

T::finish();
