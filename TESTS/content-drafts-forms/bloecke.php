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

T::run('Unbekannter Block im Browser', static function () use ($mitBlock, $neu, $fremderBlock, $site, $zeile, $fassung, $fremde, $erwartet, $textVon): void {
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
    // Andere Schreibweisen, die die Website liest: Bearbeiten darf keinen dieser Blöcke verlieren.
    $alt = (string) json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Davor']], $fremderBlock, ['name' => 'reusableBlock', 'data' => ['id' => 1]], ['name' => 'quote', 'data' => ['text' => 'ZITAT', 'caption' => 'Wer']],
        ['type' => ' quote ', 'data' => ['text' => 'ZWEITES', 'caption' => '']], ['data' => ['html' => '<p>ROH</p>']], 'NUR TEXT']], JSON_UNESCAPED_SLASHES);
    $alteSchreibweise = [];
    foreach ($inhalte as [$art, , $adresse]) {
        $id = $neu($art, [str_contains($art, '/') ? 'content_json' : 'content' => $alt]);
        $alteSchreibweise[$art] = $id;
        $inhalte[] = [$art, $id, (string) preg_replace('/\d+$/', (string) $id, $adresse)];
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
            if ($id === $alteSchreibweise[$art]) {
                $arten = implode(' ', array_column(json_decode($text, true)['blocks'] ?? [], 'type'));
                T::same('paragraph pluginblock reusableBlock quote quote raw paragraph', $arten, "{$art}: {$name}, jeder Block behält seine Art", $text);
                T::check(str_contains($text, 'ZITAT') && str_contains($text, 'ZWEITES') && str_contains($text, 'ROH') && str_contains($text, 'NUR TEXT'), "{$art}: {$name}, und seinen Text", $text);
            }
        }
    }
});

$dreiGleiche = static fn (string $davor): string => (string) json_encode(['time' => 1, 'blocks' => [
    ['id' => 'absatz0001', 'type' => 'paragraph', 'data' => ['text' => $davor]], ['id' => 'kopf000001', 'type' => 'header', 'data' => ['text' => 'Eins', 'level' => 2]],
    ['id' => 'fremd00001', 'type' => 'pluginblock', 'data' => ['n' => 7], 'tunes' => ['pluginTune' => ['farbe' => 'rot']]], ['id' => 'fremd00002', 'type' => 'pluginblock', 'data' => ['n' => 7], 'tunes' => ['pluginTune' => ['farbe' => 'blau']]],
    ['id' => 'fremd00003', 'type' => 'pluginblock', 'data' => ['n' => 7]], ['id' => 'absatz0002', 'type' => 'paragraph', 'data' => ['text' => 'Danach']],
], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$farben = static fn (string $text): array => array_map(static fn (array $block): string => (string) ($block['tunes']['pluginTune']['farbe'] ?? ''), array_values(array_filter(json_decode($text, true)['blocks'] ?? [], static fn (array $block): bool => $block['type'] === 'pluginblock')));

$je('Gleiche unbekannte Blöcke behalten ihre Zusatzangaben', ['post', 'page', 'content_entry', 'kb_entry', 'post/fr'], static function (string $art) use ($neu, $dreiGleiche, $farben, $anna, $oeffne, $zeile, $textVon): void {
    $id = $neu($art, [str_contains($art, '/') ? 'content_json' : 'content' => $dreiGleiche('Davor')]);
    $oeffne($art, $id, $anna)->druecke('Aktualisieren', ['content' => $dreiGleiche('Ergänzt')]);
    T::same(['rot', 'blau', ''], $farben($textVon($art, $zeile($art, $id))), 'jeder seine');
});

T::run('Verlauf, Zwischenablage und schmale Bildschirme', static function () use ($neu, $dreiGleiche, $farben, $site, $fassung, $textVon, $pdo): void {
    $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
    if ($node === '' || trim((string) @shell_exec(escapeshellarg($node) . ' -e "try{require(\'playwright\');console.log(\'ok\')}catch(e){console.log(\'no\')}" 2>/dev/null')) !== 'ok') {
        T::info('Browserteil übersprungen: node mit playwright nicht verfügbar');

        return;
    }
    $adressen = ['post' => '/admin/posts?action=edit&id=%d', 'page' => '/admin/pages?action=edit&id=%d', 'content_entry' => '/admin/content-entries?type=notiz&action=edit&id=%d', 'post/fr' => '/admin/translations?action=edit&type=post&locale=fr&id=%d'];
    $inhalte = [];
    foreach ([['post', 'loeschen'], ['post', 'ausschneiden'], ['content_entry', 'loeschen'], ['content_entry', 'ausschneiden'], ['page', 'loeschen'], ['post/fr', 'ausschneiden'],
        ['post', 'verschieben'], ['page', 'verschieben'], ['content_entry', 'verschieben'], ['post/fr', 'verschieben'],
        ['post', 'ausgetauscht'], ['content_entry', 'ausgetauscht'], ['post/fr', 'ausgetauscht'], ['page', 'anderswo'], ['content_entry', 'anderswo'],
        ['content_entry', 'zwischengespeichert'], ['post/fr', 'zwischengespeichert']] as [$art, $ablauf]) {
        $id = $neu($art, [str_contains($art, '/') ? 'content_json' : 'content' => $dreiGleiche('Davor')]);
        $ziel = $ablauf === 'anderswo' ? $neu($art) : $id;
        $inhalte[] = [$art, $ziel, sprintf($adressen[$art], $id), $ablauf, sprintf($adressen[$art], $ziel)];
    }
    $adressen['kb_entry'] = '/admin/knowledgebase?section=edit&id=%d';
    $spalten = (string) json_encode(['blocks' => [['id' => 'absatz0001', 'type' => 'paragraph', 'data' => ['text' => 'Davor']], ['id' => 'spalten001', 'type' => 'columns', 'data' => ['cols' => [['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'InSpalte']]]], ['blocks' => []]]]],
        ['id' => 'konsole001', 'type' => 'terminal', 'data' => ['shell' => 'bash', 'title' => 'T', 'command' => 'ls', 'output' => 'o']], ['id' => 'absatz0002', 'type' => 'paragraph', 'data' => ['text' => 'Danach']]]]);
    foreach (['post', 'page', 'content_entry', 'kb_entry', 'post/fr'] as $art) {
        $id = $neu($art, [str_contains($art, '/') ? 'content_json' : 'content' => $spalten]);
        $inhalte[] = [$art, $id, sprintf($adressen[$art], $id), 'spalten', sprintf($adressen[$art], $id)];
    }
    unset($adressen['kb_entry']);
    $site->runPhp('\CMS\Bootstrap::instance(); update_option("content_additional_locales", json_encode(["fr", "it", "es", "nl"]));');
    $schmal = array_map(static fn (string $art): array => [$art, sprintf($adressen[$art], $neu($art))], array_keys($adressen));
    $zeilen = [];
    exec(implode(' ', array_map(escapeshellarg(...), [$node, __DIR__ . '/verlauf.cjs', $site->base, LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD, (string) json_encode($inhalte), (string) json_encode($schmal)])) . ' 2>&1', $zeilen, $code);
    foreach ($zeilen as $ausgabe) {
        $ergebnis = json_decode($ausgabe, true);
        if (isset($ergebnis['label'])) {
            T::check($ergebnis['ok'] === true, $ergebnis['label'], (string) $ergebnis['detail']);
        }
    }
    T::check($code === 0 && in_array('fertig', $zeilen, true), 'Ablauf vollständig', implode("\n", array_slice($zeilen, -8)));
    foreach ($inhalte as [$art, $id, , $ablauf]) {
        if ($ablauf === 'spalten') {
            $text = $textVon($art, $fassung($art, $id) ?? []);
            T::check(str_contains($text, '"columns"') && str_contains($text, 'InSpalte') && str_contains($text, '"terminal"'), "{$art}: Blöcke ohne Werkzeug sind nach Ausschneiden, Speichern und Einfügen da", $text);
            continue;
        }
        $text = $textVon($art, $fassung($art, $id) ?? []);
        T::check(str_contains($text, 'Davor x') && str_contains($text, '"header"'), "{$art}, {$ablauf}: gespeichert, die Überschrift bleibt eine", $text);
        // Einträge und Sprachfassungen nehmen keine neuen Blöcke eines fehlenden Plugins an; die Meldung beim Einfügen sagt es.
        $neue = in_array($ablauf, ['ausgetauscht', 'anderswo'], true) && !in_array($art, ['post', 'page'], true);
        T::same($neue ? [] : ['rot', 'blau', ''], $farben($text), "{$art}, {$ablauf}: unbekannte Blöcke " . ($neue ? 'fehlen, wie gemeldet' : 'gespeichert'));
    }
    $site->runPhp('\CMS\Bootstrap::instance(); update_option("content_additional_locales", json_encode(["fr", "it"]));');
});
