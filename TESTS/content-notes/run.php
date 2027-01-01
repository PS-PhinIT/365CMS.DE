<?php
/**
 * content-notes: Notizen und Aufgaben an Inhalten (4.5.1; T451-13 bis T451-17, S451-01 bis S451-05 und S451-21) in einer frischen Installation.
 *
 * `dienst.php` prüft den Dienst im Prozess: Anlegen bis Löschen, jede Zeile der Zuordnungstabelle, Rechte, Mitteilungen, Mails,
 * Erinnerungen, Grenzen, Personensuche, die Listen der Arbeitsseite und die Zahl der Abfragen. `editor.php` bedient die Karte in allen vier
 * Editoren ohne JavaScript und den Endpunkt, `browser.cjs` mit Playwright das Blockmenü, den Rand und die Formulare.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
require_once dirname(__DIR__) . '/content-drafts/teile.php';

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('Sprachdateien', static function (): void {
    $keys = static fn (string $locale): array => preg_match_all('/^\s+"(content_notes\.[a-z_]+)":/m', (string) file_get_contents(dirname(__DIR__, 2) . "/CMS/lang/{$locale}.yaml"), $matches) ? $matches[1] : [];
    T::same($keys('de'), $keys('en'), 'dieselben Texte auf Deutsch und Englisch');
    $used = [];
    foreach (['core/Services/Content/Notes/*.php', 'admin/content-notes-api.php', 'admin/views/partials/content-notes.php'] as $pattern) {
        foreach (glob(dirname(__DIR__, 2) . '/CMS/' . $pattern) ?: [] as $file) {
            preg_match_all("/(?:self::text|ContentNoteService::text|cnT|refuse\\([0-9]+, |fail)\\(?'([a-z_]+)'/", (string) file_get_contents($file), $matches);
            array_push($used, ...$matches[1]);
        }
    }
    T::same([], array_values(array_diff(array_map(static fn (string $name): string => 'content_notes.' . $name, array_unique($used)), $keys('de'))), 'jeder benutzte Text steht darin');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());
    T::finish();
}

require dirname(__DIR__) . '/content-drafts-editor/fenster.php';

$site = Fenster::$site = LiveSite::start('notizen');
$pdo = $site->pdo();
$pdo->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute(['content_additional_locales', '["fr"]']);
$site->createUser('redakteur', 'Redakteur-Live-2026!x', 'editor', 'redakteur@example.test');
$site->createUser('autor', 'Autor-Live-2026!x', 'author', 'autor@example.test');
$site->createUser('bernd', 'Pruef-Kennwort-2!', 'admin', 'bernd@example.test');
$site->createUser('mitglied', 'Mitglied-Live-2026!x', 'member', 'mitglied@example.test');
foreach ([['editor', 'edit_all_posts', true], ['editor', 'manage_pages', true], ['editor', 'manage_translations', false], ['editor', 'manage_content_notiz', true], ['author', 'edit_all_posts', false], ['author', 'edit_own_posts', true], ['author', 'manage_pages', false],
    ['author', 'edit_content_notiz', true], ['author', 'manage_content_notiz', false]] as [$rolle, $recht, $erteilt]) {
    $site->grant($rolle, $recht, $erteilt);
}

Teile::dienst($site, __DIR__ . '/dienst.php');

require __DIR__ . '/editor.php';

T::run('Bedienung im Browser', static function () use ($site, $pdo): void {
    $node = trim((string) shell_exec('command -v node'));
    exec(escapeshellarg($node ?: 'node') . ' -e ' . escapeshellarg('require("playwright")') . ' 2>&1', $ausgabe, $fehlt);
    if ($node === '' || $fehlt !== 0) {
        T::info('übersprungen: node oder Playwright fehlt (NODE_PATH setzen)');

        return;
    }
    $inhalte = json_decode((string) $site->runPhp('require ' . var_export(__DIR__ . '/inhalte.php', true) . ';'), true);
    if (!T::check(is_array($inhalte), 'Inhalte für den Browser angelegt')) {
        return;
    }
    $pdo->exec("DELETE FROM cms_login_attempts WHERE action = 'content_note'");
    putenv('CMS_NOTES_PASSWORD=' . LiveSite::ADMIN_PASSWORD);
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, (string) json_encode($inhalte), (string) getenv('CMS_TEST_SHOTS')])) . ' 2>&1', $zeilen, $code);
    $fertig = false;
    foreach ($zeilen as $zeile) {
        $ergebnis = json_decode($zeile, true);
        if (is_array($ergebnis) && isset($ergebnis['label'])) {
            T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) ($ergebnis['detail'] ?? ''));
        } else {
            $fertig = $fertig || $zeile === 'fertig';
        }
    }
    T::check($code === 0 && $fertig, 'Ablauf vollständig', implode("\n", array_slice($zeilen, -30)));
});

T::run('Protokolle', static function () use ($site): void {
    $fehler = preg_grep('/PHP (Warning|Fatal|Deprecated|Notice)|\[ERROR\]/', explode("\n", $site->logs())) ?: [];
    T::same('', trim(implode("\n", $fehler)), 'ohne Fehler');
});

T::finish();
