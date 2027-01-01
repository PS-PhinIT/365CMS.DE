<?php
/**
 * draft-remains: Reste aus dem Audit zu 4.5.0 (A45-0-Z2-05, Z3-01, Z3-02, Z5-01, Z5-06) in einer frischen Installation.
 *
 * `loeschen.php` löscht Einträge endgültig, während ihr Fenster offen ist. `dienst.php` prüft den Nutzungsnachweis der Blockvorlagen in
 * Downloads und die Suche nach Bildern vor dem ersten Aufbau des Verwendungsindex. `medien.php` verschiebt verwendete Dateien über die
 * Mediathek. `abfragen.php` zählt die Datenbankabfragen beim Öffnen und Speichern.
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

$site = Fenster::$site = LiveSite::start('fassungsreste');
$pdo = $site->pdo();
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
$pdo->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute(['content_additional_locales', '["fr"]']);
$site->createUser('autor', 'Autor-Live-2026!x', 'author');
foreach ([['edit_content_notiz', true], ['manage_content_notiz', false]] as [$recht, $erteilt]) {
    $site->grant('author', $recht, $erteilt);
}
$pdo->exec("INSERT INTO cms_custom_field_groups (id, name, slug, target_types_json) VALUES (1000, 'Angaben', 'angaben', '[\"notiz\",\"kb_entry\"]')");
$pdo->exec("INSERT INTO cms_custom_fields (group_id, name, field_key, type) VALUES (1000, 'Hinweis', 'hinweis', 'text')");

Teile::dienst($site, __DIR__ . '/dienst.php');

$site->request('/');
$anna = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$notiz = (int) $pdo->query("SELECT id FROM cms_content_types WHERE slug = 'notiz'")->fetchColumn();
$json = static fn (string $text): string => (string) json_encode(['time' => 1, 'blocks' => [['id' => 'b' . substr(md5($text), 0, 9), 'type' => 'paragraph', 'data' => ['text' => $text]]], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$tabellen = ['content_entry' => 'cms_content_entries', 'kb_entry' => 'cms_kb_entries'];
$neu = static function (string $art, array $anders = []) use ($pdo, $json, $notiz, $tabellen): int {
    static $nummer = 0;
    $n = ++$nummer;
    $werte = $anders + ['title' => "Rest {$n}", 'slug' => "rest-{$n}", 'excerpt' => 'Alter Auszug', 'content' => $json("Alter Text {$n}"), 'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05'] + ($art === 'kb_entry'
        ? ['keyword' => "Restwort{$n}", 'is_active' => 1]
        : ['content_type_id' => $notiz, 'status' => 'published', 'author_id' => 1, 'published_at' => '2024-02-03 04:05:06']);
    $pdo->prepare("INSERT INTO {$tabellen[$art]} (" . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

    return (int) $pdo->lastInsertId();
};
$oeffne = static fn (string $art, int $id, string $jar): Fenster => new Fenster($id, $jar, 'de', $art);

foreach (['loeschen', 'medien', 'abfragen'] as $teil) {
    require __DIR__ . '/' . $teil . '.php';
}

T::finish();
