<?php
/**
 * content-drafts-pages: Arbeitsfassung für Seiten (4.5.0) in einer frischen Installation.
 *
 * `dienst.php` prüft den Provider im Prozess: Veröffentlichen gegen direktes Speichern, Vorlagenfelder, Versionen, Rechte, Löschen und
 * Medien. `editor.php` bedient den Seiteneditor über echte Anfragen mit zwei Konten und ohne JavaScript. Zufällige Abläufe mit mehreren
 * Fenstern spielt content-drafts für jeden Typ durch.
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

$site = Fenster::$site = LiveSite::start('seitenfassung');
$pdo = $site->pdo();
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");

// Eigenes Theme-Verzeichnis: das mitgelieferte Theme kennt keine Vorlagen mit Zusatzfeldern.
$original = (string) realpath($site->dir . '/themes');
unlink($site->dir . '/themes');
mkdir($site->dir . '/themes/cms-default', 0755, true);
foreach (array_diff(scandir($original . '/cms-default') ?: [], ['.', '..', 'theme.json']) as $eintrag) {
    symlink($original . '/cms-default/' . $eintrag, $site->dir . '/themes/cms-default/' . $eintrag);
}
$felder = ['untertitel' => ['label' => 'Untertitel', 'type' => 'text'], 'punkte' => ['label' => 'Punkte', 'type' => 'array-of-objects', 'fields' => ['name']], 'quelle' => ['label' => 'Quelle', 'type' => 'url'], 'tag' => ['label' => 'Tag', 'type' => 'date'], 'art' => ['label' => 'Art', 'type' => 'select', 'options' => ['eins', 'zwei']]];
$manifest = (array) json_decode((string) file_get_contents($original . '/cms-default/theme.json'), true);
file_put_contents($site->dir . '/themes/cms-default/theme.json', json_encode(['page_templates' => [['id' => 'default', 'label' => 'Standard', 'file' => 'page.php'], ['id' => 'test', 'label' => 'Test', 'file' => 'page.php', 'meta_fields' => $felder]]] + $manifest, JSON_UNESCAPED_UNICODE));

$site->createUser('redakteur', 'Redakteur-Live-2026!x', 'editor');
$site->createUser('autor', 'Autor-Live-2026!x', 'author');
foreach ([['editor', 'manage_pages', true], ['editor', 'pages.publish', true], ['author', 'edit_own_posts', true], ['author', 'manage_pages', false]] as [$rolle, $recht, $erteilt]) {
    $site->grant($rolle, $recht, $erteilt);
}
$pdo->exec("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json) VALUES (1000, 'Angaben', 'angaben', '[\"post\",\"page\"]')");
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

require __DIR__ . '/editor.php';

T::finish();
