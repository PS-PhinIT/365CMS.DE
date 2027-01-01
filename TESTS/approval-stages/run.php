<?php
/**
 * approval-stages: mehrstufige Freigabe (4.5.1; T451-27 bis T451-38, T451-43, S451-06, S451-08 bis S451-12, S451-20) in einer frischen
 * Installation.
 *
 * `dienst.php` prüft Durchläufe, Entscheidungen und Ausnahmen, `wege.php` geht jeden Schreibweg mit offenen Stufen durch, auch als Admin,
 * `gleichzeitig.php` entscheidet in zwei Prozessen zugleich, `editor.php` bedient Einstellungen und Editoren. Dass ohne Stufen alles
 * bleibt (T451-27) und wer `canPublishWith()` aufruft (T451-37), prüfen content-workflow und content-drafts-required unverändert.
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
        preg_match_all('/^  "content_approvals\.([a-z_]+)": "(.+)"$/m', (string) file_get_contents("{$wurzel}/lang/{$sprache}.yaml"), $treffer);
        $namen[$sprache] = array_combine($treffer[1], array_map(static fn (string $text): string => implode(' ', preg_match_all('/%(?:\d\$)?[sd]/', $text, $platz) ? $platz[0] : []), $treffer[2]));
    }
    T::same($namen['de'], $namen['en'], 'gleiche Namen und Platzhalter');
    $benutzt = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($wurzel . '/core/Services/Content', FilesystemIterator::SKIP_DOTS)) as $datei) {
        preg_match_all('/ApprovalStages::text\(\'([a-z_]+)\'/', (string) file_get_contents((string) $datei), $treffer);
        array_push($benutzt, ...$treffer[1]);
    }
    foreach (['ApprovalRunService', 'ApprovalStages'] as $klasse) {
        preg_match_all('/self::(?:text\(|failure\([^,]+, )\'([a-z_]+)\'/', (string) file_get_contents("{$wurzel}/core/Services/Content/Approval/{$klasse}.php"), $treffer);
        array_push($benutzt, ...$treffer[1]);
    }
    foreach (['partials/content-approval-progress', 'partials/content-workflow-panel', 'settings/approval-stages', 'content/translation-edit'] as $ansicht) {
        preg_match_all('/ApprovalStages::text\((?:[^\'()]*\? )?\'([a-z_]+)\'/', (string) file_get_contents("{$wurzel}/admin/views/{$ansicht}.php"), $treffer);
        array_push($benutzt, ...$treffer[1]);
    }
    T::check(count($benutzt) > 50, 'Suche findet die Aufrufe', (string) count($benutzt));
    T::same([], array_values(array_diff(array_unique($benutzt), array_keys($namen['de']), ['progress_', 'action_'])), 'jeder benutzte Text ist da');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

require dirname(__DIR__) . '/content-drafts-editor/fenster.php';

$site = Fenster::$site = LiveSite::start('stufen');
$site->pdo()->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute(['content_additional_locales', '["fr"]']);
foreach (['autor' => 'editor', 'autorin' => 'editor', 'fach' => 'fachpruefung', 'fachzwei' => 'fachpruefung', 'recht' => 'rechtspruefung', 'chef' => 'freigabe', 'chefzwei' => 'freigabe', 'bernd' => 'admin', 'verwalter' => 'author'] as $name => $rolle) {
    $site->createUser($name, 'Stufen-Kennwort-7!' . $name, $rolle);
}
$alle = ['manage_translations' => true, 'edit_all_posts' => true, 'manage_pages' => true, 'delete_all_posts' => true, 'blocks.reusable' => true, 'edit_content_notiz' => true, 'manage_content_notiz' => false, 'posts.publish' => false, 'pages.publish' => false];
$pruefer = ['manage_content_notiz' => true] + $alle;
foreach (['editor' => $alle, 'fachpruefung' => $pruefer, 'rechtspruefung' => $pruefer, 'freigabe' => ['posts.publish' => true, 'pages.publish' => true] + $pruefer, 'author' => ['manage_settings' => true, 'edit_all_posts' => true, 'posts.publish' => false]] as $rolle => $rechte) {
    foreach ($rechte as $recht => $erteilt) {
        $site->grant($rolle, $recht, $erteilt);
    }
}

Teile::dienst($site, __DIR__ . '/dienst.php');
Teile::dienst($site, __DIR__ . '/wege.php');
require __DIR__ . '/gleichzeitig.php';
require __DIR__ . '/editor.php';

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE).*$/mi', $site->logs(), $zeilen);
T::same([], $zeilen[0], 'keine Fehler im Protokoll');
$site->stop();
T::finish('approval-stages');
