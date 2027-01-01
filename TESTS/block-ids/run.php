<?php
/**
 * block-ids: Kennungen der Editor-Blöcke bleiben erhalten (4.5.1), in einer frischen Installation.
 *
 * `dienst.php` prüft im Prozess: Aufbereiten und Bereinigen (T451-01), Speichern nur mit neuen Kennungen je Typ, direkt und als
 * Arbeitsfassung (T451-02), Ausgabe mit und ohne Kennungen (T451-03), Suche eines Blocks, Kopien ohne Kennungen und Blockvorlagen mit
 * Blöcken eines fehlenden Plugins. Der Vergleich der Versionen steht in `editor-block-identity`, der Editor selbst in
 * `editorjs-blocks/browser/run.js`.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/block-ids/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once dirname(__DIR__) . '/content-drafts/teile.php';

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('Editor und Speichern kennen dieselben Arten', static function (): void {
    $script = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/assets/js/editor-init.js');
    $sanitizer = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/Services/EditorJs/EditorJsSanitizer.php');
    $list = static function (string $source, string $pattern): array {
        preg_match($pattern, $source, $match);
        preg_match_all("/'([A-Za-z]+)'/", $match[1] ?? '', $names);

        return $names[1];
    };
    $tools = $list($script, '/var BLOCK_TOOL_NAMES = \[(.*?)\];/s');
    $without = $list($script, '/var SAVED_TYPES_WITHOUT_TOOL = \[(.*?)\];/s');
    $allowed = $list($sanitizer, '/const ALLOWED_TYPES = \[(.*?)\];/s');
    // „checklist“ ist ein Altname der Liste.
    $expected = array_values(array_diff($allowed, $tools, ['checklist']));
    sort($expected);
    sort($without);
    T::same($expected, $without, 'Liste im Editor entspricht dem, was das Speichern annimmt');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('blockids');
$site->pdo()->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
$site->pdo()->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('content_additional_locales', '[\"fr\"]') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)");
Teile::dienst($site, __DIR__ . '/dienst.php');
T::run('A45-0-Z2-01 Formular der Blockvorlagen', static function () use ($site): void {
    $foreign = ['type' => 'wetterPlugin', 'data' => ['ort' => 'Bonn']];
    $site->pdo()->prepare('INSERT INTO cms_reusable_blocks (title, content, created_at, updated_at) VALUES (?, ?, NOW(), NOW())')->execute(['Formular', json_encode(['blocks' => [$foreign, ['type' => 'columns', 'data' => ['cols' => [['blocks' => [$foreign]]]]]]])]);
    $url = '/admin/reusable-blocks?action=edit&id=' . $site->pdo()->lastInsertId();
    $page = $site->request($url, $site->login('admin', LiveSite::ADMIN_PASSWORD));
    T::same(200, $page['status'], 'Formular geöffnet');
    $document = Dom\HTMLDocument::createFromString($page['body'], LIBXML_NOERROR);
    T::same(2, substr_count((string) $document->querySelector('[name="content"]')?->getAttribute('value'), 'wetterPlugin'), 'Blöcke eines fehlenden Plugins stehen im Formular');
    T::check(str_contains($page['body'], 'var keepUnknown = true'), 'der Editor behält sie');
});
T::check(preg_match('/PHP (Warning|Notice|Deprecated|Fatal|Parse)[^\n]*/', $site->logs(), $warning) !== 1, 'keine Warnungen in den Protokollen', $warning[0] ?? '');
$site->stop();
T::finish();
