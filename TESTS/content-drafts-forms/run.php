<?php
/**
 * content-drafts-forms: Regeln, die in allen Editoren mit Arbeitsfassung gleich gelten (4.5.0), in einer frischen Installation.
 *
 * `formular.php` bedient Beiträge, Seiten, Einträge, Wissensdatenbank und Sprachfassungen über echte Anfragen mit zwei Konten und ohne
 * JavaScript: Eingabetaste, aufeinanderfolgende Rückfragen, geleerte Felder, gelöschte und wiederhergestellte Sprachfassungen, englische
 * SEO-Angaben. `abfragen.php` zählt die Datenbankabfragen beim Öffnen und Speichern. `bloecke.php` bearbeitet mit
 * `browser.cjs` und `verlauf.cjs` Texte, die einen Block eines fehlenden Plugins enthalten.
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

$site = Fenster::$site = LiveSite::start('fassungsformular');
$pdo = $site->pdo();
$pdo->exec("DELETE FROM cms_settings WHERE option_name = 'setting_content_draft_required'");
$pdo->prepare('REPLACE INTO cms_settings (option_name, option_value) VALUES (?, ?)')->execute(['content_additional_locales', '["fr","it"]']);
T::same('', trim($site->runPhp('require ' . var_export(dirname(__DIR__) . '/content-drafts/helfer.php', true) . '; Fassung::typ();')), 'Inhaltstyp angelegt');

$site->request('/');
$anna = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$site->createUser('bernd', 'Pruef-Kennwort-2!', 'admin');
$bernd = (string) $site->login('bernd', 'Pruef-Kennwort-2!');
$notiz = (int) $pdo->query("SELECT id FROM cms_content_types WHERE slug = 'notiz'")->fetchColumn();
$json = static fn (string $text): string => (string) json_encode(['time' => 1, 'blocks' => [['id' => 'b' . substr(md5($text), 0, 9), 'type' => 'paragraph', 'data' => ['text' => $text]]], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$tabellen = ['post' => 'posts', 'page' => 'pages', 'content_entry' => 'content_entries', 'kb_entry' => 'kb_entries', 'download' => 'downloads_items'];
$einfuegen = static function (string $tabelle, array $werte) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$tabelle} (" . implode(', ', array_keys($werte)) . ') VALUES (' . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));

    return (int) $pdo->lastInsertId();
};
/** Veröffentlichter Inhalt; mit „post/fr“ und ähnlichen Arten samt veröffentlichter Sprachfassung, für die dann `$anders` gilt. */
$neu = static function (string $art, array $anders = []) use ($einfuegen, $json, $tabellen, $notiz): int {
    static $nummer = 0;
    $n = ++$nummer;
    [$typ, $sprache] = explode('/', $art . '/');
    $id = $einfuegen($tabellen[$typ], ($sprache === '' ? $anders : []) + ['title' => "Netz {$n}", 'slug' => "netz-{$n}"] + match ($typ) {
        'kb_entry' => ['keyword' => "Netzwort{$n}", 'excerpt' => 'Alter Auszug', 'content' => $json("Alter Text {$n}"), 'is_active' => 1],
        'download' => ['summary' => 'Kurz', 'description' => $json("Lang {$n}"), 'status' => 'published', 'created_by' => 1],
        default => ['title_en' => "Net {$n}", 'slug_en' => "net-{$n}", 'content' => $json("Alter Text {$n}"), 'content_en' => $json("Old text {$n}"), 'status' => 'published', 'author_id' => 1]
            + ($typ === 'content_entry' ? ['content_type_id' => $notiz, 'excerpt' => 'Alter Auszug'] : []) + ($typ !== 'page' ? ['published_at' => '2024-02-03 04:05:06'] : []),
    });
    if ($sprache !== '') {
        $einfuegen('content_translations', $anders + ['site_id' => 1, 'scope_id' => $typ === 'content_entry' ? $notiz : 0, 'entity_type' => $typ, 'entity_id' => $id, 'locale' => $sprache, 'slug' => "reseau-{$n}", 'title' => "Reseau {$n}", 'content_json' => $json("Ancien texte {$n}"), 'excerpt' => 'Ancien extrait', 'status' => 'published', 'meta_json' => '', 'method' => 'edit', 'created_at' => '2024-01-02 03:04:05', 'updated_at' => '2024-01-02 03:04:05']);
    }

    return $id;
};
$wo = static function (string $art, int $id): string {
    [$typ, $sprache] = explode('/', $art . '/');

    return $sprache !== '' ? "entity_type = '{$typ}' AND locale = '{$sprache}' AND entity_id = {$id}" : "id = {$id}";
};
$zeile = static fn (string $art, int $id): array => $pdo->query('SELECT * FROM cms_' . (str_contains($art, '/') ? 'content_translations' : $tabellen[$art]) . ' WHERE ' . $wo($art, $id))->fetch(PDO::FETCH_ASSOC) ?: [];
$fassung = static function (string $art, int $id) use ($pdo): ?array {
    [$typ, $sprache] = explode('/', $art . '/');
    $wert = $pdo->query("SELECT fields_json FROM cms_content_drafts WHERE entity_type = '{$typ}' AND locale = '{$sprache}' AND entity_id = {$id}")->fetchColumn();

    return $wert !== false ? json_decode((string) $wert, true) : null;
};
$frei = static fn () => $pdo->exec('UPDATE cms_content_edit_locks SET user_id = 0');
$oeffne = static fn (string $art, int $id, string $jar): Fenster => new Fenster($id, $jar, 'de', $art);
/** Die Prüfung je Art einmal */
$je = static function (string $titel, array $arten, Closure $pruefung) use ($frei): void {
    foreach ($arten as $art) {
        T::run("{$titel}: {$art}", static function () use ($pruefung, $art, $frei): void {
            $frei();
            $pruefung($art);
        });
    }
};
$editoren = ['post', 'page', 'content_entry', 'kb_entry', 'post/fr', 'download/fr', 'kb_entry/en'];
$knopfOhne = static fn (Fenster $f): string => array_values(array_filter($f->kopf(), static fn (string $text): bool => !str_contains($text, 'Arbeitsfassung')))[0] ?? '';

require __DIR__ . '/formular.php';
require __DIR__ . '/abfragen.php';
require __DIR__ . '/bloecke.php';

T::finish();
