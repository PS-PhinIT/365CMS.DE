<?php
/** Teil von content-drafts-forms: Blöcke, die kein Werkzeug des Editors kennt, etwa die eines abgeschalteten Plugins. */

declare(strict_types=1);

$fremderBlock = ['id' => 'fremd00001', 'type' => 'pluginblock', 'data' => ['text' => 'Aus dem <b>Plugin</b>', 'tief' => ['liste' => [1, 'zwei', ['drei' => true]]], 'html' => '<script>alert(1)</script>'], 'tunes' => ['pluginTune' => ['farbe' => 'rot']]];
$mitFremdem = static fn (string $text): string => (string) json_encode(['time' => 1, 'blocks' => [
    ['id' => 'absatz0001', 'type' => 'paragraph', 'data' => ['text' => $text]], $fremderBlock, ['id' => 'absatz0002', 'type' => 'paragraph', 'data' => ['text' => 'Danach']],
], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
/** Unbekannte Blöcke eines Texts samt Stelle, ohne Kennung: Die vergibt nicht jeder Editor. */
$fremde = static fn (?string $text): array => array_map(
    static fn (array $block): array => array_diff_key($block, ['id' => 1]),
    array_filter(json_decode((string) $text, true)['blocks'] ?? [], static fn (array $block): bool => $block['type'] === 'pluginblock')
);
$erwartet = [1 => array_diff_key($fremderBlock, ['id' => 1])];
$textVon = static fn (string $art, array $werte): string => (string) ($werte[match (true) {
    str_starts_with($art, 'kb_entry/') && isset($werte['section_content']) => 'section_content',
    str_contains($art, '/') && isset($werte['content_json']) => 'content_json',
    default => 'content',
}] ?? '');
$mitBlock = static fn (string $art, string $text): int => $neu($art, [str_contains($art, '/') ? 'content_json' : 'content' => $mitFremdem($text)]);

// Beiträge und Seiten nehmen jeden Block an und bereinigen bei der Ausgabe.
$je('Unbekannter Block beim direkten Speichern', ['content_entry', 'kb_entry', 'post/fr', 'download/fr'], static function (string $art) use ($mitBlock, $mitFremdem, $anna, $oeffne, $zeile, $fremde, $erwartet, $textVon): void {
    $id = $mitBlock($art, 'Davor');
    $f = $oeffne($art, $id, $anna)->druecke('Aktualisieren', ['content' => $mitFremdem('Davor ergänzt')]);
    $text = $textVon($art, $zeile($art, $id));
    T::check(str_contains($text, 'Davor ergänzt'), 'gespeichert', $text);
    T::same($erwartet, $fremde($text), 'der Block bleibt an seiner Stelle');
    $f->druecke('Aktualisieren', ['content' => str_replace(['pluginblock', 'Davor'], ['unterschieben', 'Neu'], $mitFremdem('Davor'))]);
    T::check(str_contains($textVon($art, $zeile($art, $id)), 'Neu') && !str_contains($textVon($art, $zeile($art, $id)), 'unterschieben'), 'ein neuer unbekannter Block wird nicht angenommen');
});

T::run('Unbekannter Block im Browser', static function () use ($mitBlock, $site, $zeile, $fassung, $fremde, $erwartet, $textVon): void {
    $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
    if ($node === '' || trim((string) @shell_exec(escapeshellarg($node) . ' -e "try{require(\'playwright\');console.log(\'ok\')}catch(e){console.log(\'no\')}" 2>/dev/null')) !== 'ok') {
        T::info('Browserteil übersprungen: node mit playwright nicht verfügbar');

        return;
    }
    $inhalte = [];
    foreach (['post' => '/admin/posts?action=edit&id=%d', 'page' => '/admin/pages?action=edit&id=%d', 'content_entry' => '/admin/content-entries?type=notiz&action=edit&id=%d', 'kb_entry' => '/admin/knowledgebase?section=edit&id=%d',
        'post/fr' => '/admin/translations?action=edit&type=post&locale=fr&id=%d', 'kb_entry/fr' => '/admin/translations?action=edit&type=kb_entry&locale=fr&id=%d'] as $art => $adresse) {
        $inhalte[] = [$art, $id = $mitBlock($art, 'Davor'), sprintf($adresse, $id)];
    }
    foreach (['draft' => 'als Arbeitsfassung gespeichert', 'publish' => 'veröffentlicht'] as $ziel => $name) {
        $zeilen = [];
        exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/browser.cjs', $site->base, LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD, $ziel, (string) json_encode($inhalte)])) . ' 2>&1', $zeilen, $code);
        foreach ($zeilen as $ausgabe) {
            $ergebnis = json_decode($ausgabe, true);
            if (isset($ergebnis['label'])) {
                T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) $ergebnis['detail']);
            }
        }
        T::check($code === 0 && in_array('fertig', $zeilen, true), 'Ablauf vollständig', implode("\n", array_slice($zeilen, -8)));
        foreach ($inhalte as [$art, $id]) {
            $text = $textVon($art, ($ziel === 'draft' ? $fassung($art, $id) : $zeile($art, $id)) ?? []);
            T::check(str_contains($text, "bearbeitet-{$ziel}"), "{$art}: {$name}", $text);
            T::same($erwartet, $fremde($text), "{$art}: {$name}, der Block ist unverändert");
        }
    }
});
