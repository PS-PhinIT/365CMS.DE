<?php
/** Teil von block-ids, läuft in der Testinstallation. */

declare(strict_types=1);

use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Translation\ContentTexts;
use CMS\Services\EditorJs\EditorJsBlockIdentity as Id;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\EditorJs\EditorJsSanitizer;
use CMS\Services\EditorJsRenderer;
use CMS\Services\Exchange\ExchangeSupport;
use CMS\Services\ReusableBlocks\ReusableBlockService;

require dirname(__DIR__) . '/content-drafts/helfer.php';

$_SERVER['REQUEST_METHOD'] = 'POST';
$db = Fassung::db();
$admin = Fassung::als('admin');
$absatz = static fn (string $text, ?string $id = null): array => ($id !== null ? ['id' => $id] : []) + ['type' => 'paragraph', 'data' => ['text' => $text]];
$dokument = static fn (array $bloecke): string => (string) json_encode(['time' => 1, 'blocks' => $bloecke, 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$kennungen = static fn (string $json): array => array_map(static fn (array $block): ?string => $block['id'] ?? null, json_decode($json, true)['blocks'] ?? []);
$spalten = static fn (?string $id, array ...$inhalte): array => ($id !== null ? ['id' => $id] : []) + ['type' => 'columns', 'data' => ['cols' => array_map(static fn (array $bloecke): array => ['blocks' => $bloecke], $inhalte)]];
$fremd = ['type' => 'wetterPlugin', 'data' => ['ort' => 'Köln', 'blocks' => [['id' => '7', 'type' => 'tag']]]];

Fassung::teil('T451-01 Aufbereiten und Bereinigen', static function () use ($absatz, $dokument, $kennungen, $spalten, $fremd): void {
    $sauber = static fn (string $json): string => (new EditorJsSanitizer())->sanitize($json);
    $quelle = [
        $absatz('eins', 'kennung_01'), ['id' => 'kennung-02', 'type' => 'checklist', 'data' => ['items' => [['text' => 'a', 'checked' => true]]]],
        ['id' => 'kennung-03', 'type' => 'header', 'data' => ['text' => 'T', 'level' => 2], 'tunes' => ['anchor' => 'ziel']], $spalten('kennung-04', [$absatz('links', 'kennung-05')], [$absatz('rechts')]),
        ['id' => 'kennung-06', 'type' => 'core/quote', 'data' => ['text' => 'Z']],
    ];
    $soll = ['kennung_01', 'kennung-02', 'kennung-03', 'kennung-04', 'kennung-06'];
    Fassung::gleich($soll, $kennungen((string) json_encode(EditorJsContentNormalizer::normalize($dokument($quelle)))), 'Aufbereiten behält Kennungen');
    Fassung::gleich($soll, $kennungen($sauber($dokument($quelle))), 'Bereinigen behält Kennungen');
    $innen = json_decode($sauber($dokument($quelle)), true)['blocks'][3]['data']['cols'];
    Fassung::gleich(['kennung-05', null], [$innen[0]['blocks'][0]['id'] ?? null, $innen[1]['blocks'][0]['id'] ?? null], 'auch in Spalten; ohne Kennung bleibt ohne');
    Fassung::gleich($sauber($dokument(Id::strip($quelle))), Id::stripJson($sauber($dokument($quelle))), 'sonst ändert die Kennung nichts');
    Fassung::gleich([null, null], $kennungen($sauber($dokument([$absatz('a'), $absatz('b')]))), 'Blöcke ohne Kennung bekommen beim Bereinigen keine');

    $kaputt = [$absatz('eins', 'doppelt1'), $absatz('zwei', 'doppelt1'), $absatz('drei', '"><script>'), $absatz('vier', ''), $spalten('spalte01', [$absatz('innen', 'doppelt1')]), $absatz('fünf', 'kurz')];
    foreach (['Bereinigen' => $sauber($dokument($kaputt)), 'Text des Editors' => Id::repairJson($dokument($kaputt))] as $weg => $json) {
        $ids = [...$kennungen($json), json_decode($json, true)['blocks'][4]['data']['cols'][0]['blocks'][0]['id']];
        $gesetzt = array_filter($ids, static fn (?string $id): bool => $id !== null);
        Fassung::pruefe($ids[0] === 'doppelt1' && count($gesetzt) === count(array_unique($gesetzt)) && array_filter($gesetzt, Id::isValid(...)) === $gesetzt, "{$weg}: doppelte und ungültige Kennungen ersetzt, die erste bleibt", $ids);
        Fassung::pruefe(!str_contains($json, 'script'), "{$weg}: nichts Eingeschleustes übrig");
        Fassung::gleich($json, $weg === 'Bereinigen' ? $sauber($json) : Id::repairJson($json), "{$weg}: ein zweiter Lauf ändert nichts");
    }
    Fassung::gleich($sauber($dokument($kaputt)), $sauber($dokument($kaputt)), 'dieselbe Eingabe ergibt dieselben Kennungen');
    $ganz = $dokument($quelle);
    Fassung::gleich([$ganz, '<p id="x">HTML</p>', ''], array_map(Id::repairJson(...), [$ganz, '<p id="x">HTML</p>', '']), 'gültiger Text bleibt Zeichen für Zeichen');

    // Eine abgeleitete Kennung darf keinem Block gehören, der erst danach kommt.
    $ohne = Id::ensureUnique([$absatz('hallo')])[0]['id'];
    $neu = array_column(Id::ensureUnique([$absatz('hallo'), $absatz('anders', $ohne)]), 'id');
    Fassung::pruefe($neu[1] === $ohne && $neu[0] !== $ohne, 'vorhandene Kennungen gehen vor', $neu);

    $bekannt = (new EditorJsSanitizer())->sanitizeKeeping($dokument([['id' => 'wetter-01'] + $fremd, $spalten('spalte-9', [['id' => 'wetter-02'] + $fremd])]), [$dokument([['id' => 'anders-01'] + $fremd])]);
    $bloecke = json_decode($bekannt, true)['blocks'];
    Fassung::gleich(['wetter-01', 'wetter-02'], [$bloecke[0]['id'] ?? null, $bloecke[1]['data']['cols'][0]['blocks'][0]['id'] ?? null], 'Block eines fehlenden Plugins behält die eingereichte Kennung');
    Fassung::gleich($fremd['data'], $bloecke[0]['data'], 'seine eigenen Daten bleiben, auch eine „id“ darin');
});

Fassung::teil('T451-01 Block wiederfinden', static function () use ($absatz): void {
    $bloecke = [$absatz('eins', 'kennung1'), $absatz('zwei', 'kennung2'), $absatz('zwei', 'kennung3'), $absatz('drei', 'kennung4')];
    $hash = static fn (string $text): string => Id::textHash(['type' => 'paragraph', 'data' => ['text' => $text]]);
    Fassung::gleich(1, Id::locate($bloecke, 'kennung2', $hash('geändert')), 'über die Kennung, auch bei geändertem Text');
    Fassung::gleich(3, Id::locate($bloecke, 'weg', $hash('drei')), 'sonst über den Text');
    Fassung::gleich(null, Id::locate($bloecke, 'weg', $hash('zwei')), 'mehrdeutiger Text: keine Stelle');
    Fassung::gleich(null, Id::locate($bloecke, 'weg'), 'ohne Text: keine Stelle');
    Fassung::gleich(0, Id::locate([$bloecke[0], ['id' => 'kennung1'] + $bloecke[1]], 'kennung1', $hash('eins')), 'doppelte Kennung: der Text entscheidet');
    Fassung::gleich(null, Id::locate([], 'kennung1', $hash('eins')), 'leerer Inhalt');
});

Fassung::teil('T451-02 Nur neue Kennungen speichern', static function () use ($db, $admin, $absatz, $dokument, $kennungen): void {
    $dienst = ContentDraftService::getInstance();
    $spalte = static fn (DraftKey $key): string => $key->locale !== '' ? 'content_json' : 'content';
    $tabelle = static fn (DraftKey $key): string => $key->locale !== '' ? 'content_translations' : ['page' => 'pages', 'content_entry' => 'content_entries', 'kb_entry' => 'kb_entries'][$key->type] ?? 'posts';
    $wo = static fn (DraftKey $key): string => $key->locale !== '' ? "entity_type = '{$key->type}' AND entity_id = {$key->id} AND locale = '{$key->locale}'" : "id = {$key->id}";
    $versionen = static fn (): int => array_sum(array_map(static fn (string $name): int => (int) $db->get_var("SELECT COUNT(*) FROM cms_{$name}"), ['post_revisions', 'page_revisions', 'content_entry_revisions', 'content_translation_revisions']));
    foreach (['post' => 'Beitrag', 'page' => 'Seite', 'content_entry' => 'Eintrag', 'kb_entry' => 'Wissensdatenbank', 'post/fr' => 'Sprachfassung'] as $art => $name) {
        // `null`: alter Bestand ganz ohne Kennungen.
        foreach (['mit anderen' => 'vorher', 'ohne' => null] as $fall => $vorher) {
            $text = static fn (string $inhalt, ?string $seed): string => (string) json_encode(['blocks' => array_map(static fn (array $block): array => ($seed !== null ? ['id' => "{$seed}-{$block['type']}"] : []) + $block, [
                ['type' => 'paragraph', 'data' => ['text' => $inhalt, 'alignment' => 'left', 'spacing' => 'normal']], ['type' => 'header', 'data' => ['text' => 'Zwischentitel', 'level' => 2, 'alignment' => 'left', 'spacing' => 'normal']],
            ])], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $key = Fassung::inhalt($art);
            $feld = $key->locale !== '' ? 'content' : $spalte($key);
            $db->execute("UPDATE cms_{$tabelle($key)} SET {$spalte($key)} = ?, updated_at = '2020-01-01 00:00:00' WHERE {$wo($key)}", [$text('Stand', $vorher)]);
            $zeile = static fn (): array => (array) $db->get_row("SELECT {$spalte($key)} AS inhalt, updated_at FROM cms_{$tabelle($key)} WHERE {$wo($key)}");
            $provider = $dienst->providerFor($key);

            // Arbeitsfassung: nichts zu speichern.
            $entwurf = $dienst->save($key, [$feld => $text('Stand', 'entwurf')], $admin, 'de', Fassung::version($key));
            Fassung::pruefe(!empty($entwurf['success']) && Fassung::fassung($key) === null, "{$name}, {$fall} Kennungen: keine Arbeitsfassung", $entwurf['error'] ?? '');
            // Arbeitsfassung mit echter Änderung, eingereicht: automatisches Speichern mit neuen Kennungen lässt sie, wie sie ist.
            $geaendert = $dienst->save($key, [$feld => $text('Entwurf', 'entwurf')], $admin, 'de', Fassung::version($key));
            $fassung = Fassung::fassung($key);
            Fassung::pruefe(str_contains((string) ($fassung['fields_json'] ?? ''), 'entwurf-paragraph'), "{$name}, {$fall} Kennungen: Arbeitsfassung enthält die Kennungen", $geaendert['error'] ?? $fassung);
            if ($key->type !== 'kb_entry') {
                $dienst->submit($key, $admin, (string) $geaendert['version']);
            }
            $fassung = Fassung::fassung($key);
            Fassung::gleich($key->type === 'kb_entry' ? 'draft' : 'pending', $fassung['status'] ?? null, "{$name}, {$fall} Kennungen: eingereicht");
            $wieder = $dienst->save($key, [$feld => $text('Entwurf', 'wieder')], $admin, 'de', Fassung::version($key), true);
            Fassung::gleich([$fassung['version'] ?? null, $fassung['status'] ?? null, $fassung['updated_at'] ?? null], [Fassung::fassung($key)['version'] ?? null, Fassung::fassung($key)['status'] ?? null, Fassung::fassung($key)['updated_at'] ?? null], "{$name}, {$fall} Kennungen: eingereichte Fassung unverändert");
            Fassung::gleich($geaendert['version'] ?? '', $wieder['version'] ?? '', "{$name}, {$fall} Kennungen: dieselbe Version, keine neue Einreichung nötig");
            $dienst->discard($key, $admin);

            // Veröffentlichen direkt: kein neues Datum, keine Version.
            $anzahl = $versionen();
            $direkt = $dienst->save($key, [$feld => $text('Stand', 'direkt')], $admin, 'de', Fassung::version($key));
            Fassung::gleich(['2020-01-01 00:00:00', $anzahl], [$zeile()['updated_at'], $versionen()], "{$name}, {$fall} Kennungen: Datum und Versionen bleiben");
            // Echte Änderung: Die Kennungen kommen an und bleiben beim nächsten Veröffentlichen dieselben.
            $neu = $dienst->save($key, [$feld => $text('Neu', 'direkt')], $admin, 'de', Fassung::version($key));
            $ergebnis = $dienst->publish($key, $admin, (string) ($neu['version'] ?? ''));
            Fassung::gleich(['direkt-paragraph', 'direkt-header'], $kennungen($zeile()['inhalt']), "{$name}, {$fall} Kennungen: gespeichert wie vom Editor geschickt" . (empty($ergebnis['success']) ? ' (' . ($ergebnis['error'] ?? '') . ')' : ''));
            Fassung::pruefe($zeile()['updated_at'] !== '2020-01-01 00:00:00', "{$name}, {$fall} Kennungen: geänderter Text hat ein neues Datum");
        }
    }
});

Fassung::teil('T451-01 Beitrag und Seite: eingeschleuste Kennungen', static function () use ($admin, $absatz, $dokument, $kennungen): void {
    foreach (['post' => 'Beitrag', 'page' => 'Seite'] as $art => $name) {
        $key = Fassung::inhalt($art);
        $zeile = Fassung::zeile($key);
        $antwort = Fassung::speichere($key, ['id' => (string) $key->id, 'title' => $zeile['title'], 'slug' => $zeile['slug'], 'status' => 'published', 'editor_locale' => 'de',
            'content' => $dokument([$absatz('eins', 'gleich01'), $absatz('zwei', 'gleich01'), $absatz('drei', '<img src=x>')])], $admin);
        $ids = $kennungen((string) Fassung::zeile($key)['content']);
        Fassung::pruefe(!empty($antwort['success']) && $ids[0] === 'gleich01' && count(array_unique($ids)) === 3 && array_filter($ids, Id::isValid(...)) === $ids, "{$name}: ersetzt", [$antwort['error'] ?? '', $ids]);
    }
});

Fassung::teil('T451-03 Ausgabe', static function () use ($absatz, $dokument, $spalten, $fremd): void {
    $alle = [$absatz('Text <b>fett</b>'), ['type' => 'header', 'data' => ['text' => 'Titel', 'level' => 2], 'tunes' => ['anchor' => 'ziel']], ['type' => 'list', 'data' => ['style' => 'ordered', 'items' => ['a', 'b']]],
        ['type' => 'checklist', 'data' => ['items' => [['text' => 'a', 'checked' => true]]]], $spalten(null, [$absatz('links')], [$absatz('rechts'), $spalten(null, [$absatz('tief')])]),
        ['type' => 'accordion', 'data' => ['title' => 'Auf', 'settings' => ['blockCount' => 1]]], $absatz('darin'), ['type' => 'accordion', 'data' => ['title' => 'Eigen', 'settings' => ['blockCount' => 1], 'content' => ['blocks' => [$absatz('innen')]]]], $absatz('danach'),
        ['type' => 'table', 'data' => ['withHeadings' => true, 'content' => [['a', 'b'], ['c', 'd']]]], ['type' => 'code', 'data' => ['code' => 'echo 1;']], ['type' => 'image', 'data' => ['file' => ['url' => '/uploads/a.jpg'], 'caption' => 'B']],
        ['type' => 'quote', 'data' => ['text' => 'Z', 'caption' => 'W']], ['type' => 'warning', 'data' => ['title' => 'H', 'message' => 'M']], ['type' => 'callout', 'data' => ['title' => 'H', 'text' => 'M']], ['type' => 'details', 'data' => ['summary' => 'S', 'content' => 'C']],
        ['type' => 'button', 'data' => ['url' => '/x', 'text' => 'K']], ['type' => 'delimiter', 'data' => []], ['type' => 'spacer', 'data' => ['height' => 40]], ['type' => 'raw', 'data' => ['html' => '<p>x</p>']], ['type' => 'wp:paragraph', 'data' => ['text' => 'alt']], $fremd];
    $nummer = 0;
    $mit = static function (array $bloecke) use (&$mit, &$nummer): array {
        foreach ($bloecke as $stelle => $block) {
            foreach ($block['type'] === 'columns' ? $block['data']['cols'] : [] as $spalte => $inhalt) {
                $block['data']['cols'][$spalte]['blocks'] = $mit($inhalt['blocks']);
            }
            if (is_array($block['data']['content']['blocks'] ?? null)) {
                $block['data']['content']['blocks'] = $mit($block['data']['content']['blocks']);
            }
            $bloecke[$stelle] = ['id' => sprintf('geheim%04d', ++$nummer)] + $block;
        }

        return $bloecke;
    };
    $ausgabe = EditorJsRenderer::getInstance();
    $ohne = $ausgabe->render($dokument($alle));
    $html = $ausgabe->render($dokument($mit($alle)));
    Fassung::pruefe(strlen($ohne) > 500 && $nummer > count($alle), 'Ausgabe vorhanden');
    Fassung::gleich($ohne, $html, 'byteweise gleich');
    Fassung::pruefe(!str_contains($html, 'geheim'), 'keine Kennung sichtbar');
    $gespeichert = (new EditorJsSanitizer())->sanitize($dokument($mit($alle)));
    Fassung::gleich($ausgabe->render((new EditorJsSanitizer())->sanitize($dokument($alle))), $ausgabe->render($gespeichert), 'auch nach dem Bereinigen');
});

Fassung::teil('Kopien ohne Kennungen', static function () use ($db, $admin, $absatz, $dokument, $spalten): void {
    $text = $dokument([$absatz('Text', 'original-1'), $spalten('original-2', [$absatz('innen', 'original-3')])]);
    foreach (['post' => [new PostsModule(), 'posts'], 'page' => [new PagesModule(), 'pages']] as $art => [$modul, $tabelle]) {
        $key = Fassung::inhalt($art, ['content' => $text, 'content_en' => '', 'status' => 'draft']);
        $antwort = $modul->copyGermanToEnglish($key->id, $admin);
        $zeile = Fassung::zeile($key);
        Fassung::pruefe(!empty($antwort['success']) && str_contains((string) $zeile['content_en'], 'innen') && !str_contains((string) $zeile['content_en'], 'original-') && str_contains((string) $zeile['content'], 'original-3'), "{$tabelle}: Englisch aus Deutsch", $antwort);
    }
    Fassung::pruefe(!str_contains(ExchangeSupport::editorJson($text), 'original-'), 'Austauschpaket');
    Fassung::pruefe(!str_contains(ContentTexts::fromSource(['title' => 'T', 'content' => $text])->build([])['content'], 'original-'), 'XLIFF und Übersetzungsdienst');
    $vorlagen = ReusableBlockService::getInstance();
    $nummer = (int) $vorlagen->save(0, 'Mit Kennungen', $text, null, $admin)['id'];
    Fassung::pruefe(!str_contains((string) $vorlagen->find($nummer)['content'], 'original-') && str_contains((string) $vorlagen->find($nummer)['content'], 'innen'), 'Blockvorlagen speichern keine Kennungen');
    $vorlagen->save($nummer, 'Mit Kennungen', str_replace('original-', 'erneut-', $text), null, $admin);
    Fassung::gleich([], $vorlagen->revisions($nummer), 'Blockvorlage: neue Kennungen ergeben keine Fassung');
});

Fassung::teil('A45-0-Z2-01 Blockvorlage mit Blöcken eines fehlenden Plugins', static function () use ($db, $admin, $absatz, $dokument, $spalten, $fremd): void {
    $vorlagen = ReusableBlockService::getInstance();
    $nummer = (int) $vorlagen->save(0, 'Wetter', $dokument([$absatz('Text')]), null, $admin)['id'];
    $alt = (string) json_encode(['blocks' => [$fremd, $spalten(null, [$fremd, $absatz('links')])]], JSON_UNESCAPED_UNICODE);
    $db->execute('UPDATE cms_reusable_blocks SET content = ? WHERE id = ?', [$alt, $nummer]);
    $vorlagen = new ReusableBlockService();
    $zahl = static fn (int $id): int => substr_count((string) (new ReusableBlockService())->find($id)['content'], 'wetterPlugin');
    $vorlagen->save($nummer, 'Wetter', $dokument([$absatz('Neuer Anfang'), $fremd, $spalten(null, [$fremd, $absatz('links neu')])]), null, $admin);
    Fassung::gleich(2, $zahl($nummer), 'bleiben beim Speichern, auch in Spalten');
    $kopie = (new ReusableBlockService())->duplicate($nummer, $admin);
    Fassung::gleich(2, $zahl((int) $kopie['id']), 'bleiben beim Duplizieren');
    (new ReusableBlockService())->save($nummer, 'Wetter', $dokument([$absatz('Leer')]), null, $admin);
    $fassungen = (new ReusableBlockService())->revisions($nummer);
    (new ReusableBlockService())->restoreRevision($nummer, (int) $fassungen[0]['id'], $admin);
    Fassung::gleich(2, $zahl($nummer), 'kommen mit einer früheren Fassung zurück');
    (new ReusableBlockService())->save($nummer, 'Wetter', $dokument([['data' => ['ort' => 'erfunden']] + $fremd]), null, $admin);
    Fassung::gleich(0, $zahl($nummer), 'ein neuer unbekannter Block entfällt weiterhin');
});

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
