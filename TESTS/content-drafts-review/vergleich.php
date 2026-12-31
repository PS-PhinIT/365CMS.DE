<?php
/** Teil von content-drafts-review, läuft in der Testinstallation: Was sich öffentlich auswirkt, steht im Vergleich, je Blockart und Angabe. */

declare(strict_types=1);

use CMS\Database;
use CMS\Services\EditorJs\EditorJsSanitizer;
use CMS\Services\EditorJsRenderer;
use CMS\Services\PostRevisionService;
use CMS\Services\ReusableBlocks\ReusableBlockService;

require dirname(__DIR__) . '/content-drafts/helfer.php';

$datei = ['url' => '/uploads/a.jpg', 'name' => 'a.jpg', 'size' => 10, 'extension' => 'jpg'];
$absatz = static fn (string $text): array => ['type' => 'paragraph', 'data' => ['text' => $text]];
$muster = [
    'paragraph' => ['text' => 'Satz mit <a href="https://a.example/">Link</a>'],
    'header' => ['text' => 'Kopf', 'level' => 2],
    'list' => ['style' => 'unordered', 'meta' => [], 'items' => [['content' => 'eins', 'meta' => [], 'items' => [['content' => 'zwei', 'meta' => [], 'items' => []]]]]],
    'quote' => ['text' => 'Zitat', 'caption' => 'Wer', 'alignment' => 'left', 'design' => 'bar'],
    'warning' => ['title' => 'T', 'message' => 'M', 'variant' => 'info'],
    'code' => ['code' => 'echo 1;', 'language' => 'php'],
    'raw' => ['html' => '<p>Hallo <img src="/uploads/a.jpg" alt="Bild"></p>'],
    'table' => ['withHeadings' => true, 'content' => [['a', 'b'], ['c', 'd']]],
    'image' => ['file' => $datei, 'caption' => 'C', 'alt' => 'Alt', 'alignment' => 'center', 'withBackground' => true],
    'button' => ['url' => 'https://b.example/', 'text' => 'Los', 'align' => 'left', 'color' => 'primary', 'size' => 'medium'],
    'embed' => ['service' => 'youtube', 'source' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa', 'embed' => 'https://www.youtube.com/embed/aaaaaaaaaaa', 'width' => 580, 'height' => 320, 'caption' => 'c'],
    'mediaText' => ['file' => $datei, 'alt' => 'Alt', 'heading' => 'H', 'text' => '<p>Text</p>', 'imagePosition' => 'left', 'showBorder' => true],
    'columns' => ['cols' => [['blocks' => [$absatz('Spalte'), ['type' => 'code', 'data' => ['code' => 'x=1', 'language' => 'php']]]], ['blocks' => [$absatz('rechts')]]]],
    'terminal' => ['shell' => 'bash', 'title' => 'T', 'command' => 'ls', 'output' => 'o'],
    'codeTabs' => ['title' => 'T', 'tabs' => [['label' => 'A', 'language' => 'php', 'code' => 'echo 1;']]],
    'mermaid' => ['title' => 'T', 'code' => 'graph TD; A-->B', 'caption' => 'C'],
    'apiEndpoint' => ['method' => 'GET', 'path' => '/x', 'summary' => 'S', 'auth' => 'A', 'requestExample' => 'r', 'responseExample' => 's'],
    'prosCons' => ['title' => 'T', 'prosTitle' => 'P', 'consTitle' => 'C', 'pros' => ['p1'], 'cons' => ['c1']],
    'details' => ['summary' => 'S', 'content' => 'C'],
    'timeline' => ['title' => 'T', 'items' => [['date' => '2024-01-01', 'title' => 'E', 'text' => 'X', 'url' => 'https://t.example/', 'highlight' => true]]],
];
$saeubern = static fn (array ...$bloecke): string => (new EditorJsSanitizer())->sanitize((string) json_encode(['blocks' => array_map(static fn (array $block, int $i): array => ['id' => 'block0' . $i] + $block, $bloecke, array_keys($bloecke))]));
$html = static fn (string $json): string => (string) preg_replace('/[a-z-]*-?[0-9a-f]{8,}/', '#', (string) EditorJsRenderer::getInstance()->render($json));
/** Wie sich zwei Fassungen laut Vergleich unterscheiden: der Text geänderter Blöcke samt Hinweisen. */
$gezeigt = static function (string $alt, string $neu): string {
    $text = '';
    foreach (PostRevisionService::getInstance()->diffEditorContent($alt, $neu)['blocks'] as $block) {
        if ($block['status'] !== 'unchanged') {
            $text .= $block['status'] . ' ' . implode('', array_column($block['segments'] ?? [], 'text')) . "\n";
        }
    }

    return $text;
};
$blaetter = static function (array $werte, array $pfad = []) use (&$blaetter): array {
    $alle = [];
    foreach ($werte as $name => $wert) {
        array_push($alle, ...(is_array($wert) ? $blaetter($wert, [...$pfad, $name]) : [[[...$pfad, $name], $wert]]));
    }

    return $alle;
};
$ersetzt = static function (array $werte, array $pfad, mixed $wert) use (&$ersetzt): array {
    $name = array_shift($pfad);
    $werte[$name] = $pfad !== [] ? $ersetzt($werte[$name], $pfad, $wert) : $wert;

    return $werte;
};

Fassung::teil('Jede Angabe jeder Blockart', static function () use ($muster, $saeubern, $html, $gezeigt, $blaetter, $ersetzt): void {
    foreach ($muster as $art => $daten) {
        $alt = $saeubern(['type' => $art, 'data' => $daten]);
        $gespeichert = json_decode($alt, true)['blocks'][0]['data'] ?? null;
        Fassung::pruefe($gespeichert !== null, "{$art}: wird gespeichert", $alt);
        if ($gespeichert === null) {
            continue;
        }
        $daten = array_replace_recursive($daten, $gespeichert);
        $fehlt = $geprueft = [];
        foreach ($blaetter($daten) as [$pfad, $wert]) {
            foreach (is_string($wert) ? ['wq7z', "{$wert} wq7z", "{$wert}<?php wq7z(); ?>", "{$wert} <!-- wq7z -->", "{$wert}<= wq7z", 'https://wq7z.example/', '/uploads/wq7z.jpg'] : [is_bool($wert) ? !$wert : (int) $wert + 1] as $neu) {
                $nachher = $saeubern(['type' => $art, 'data' => $ersetzt($daten, $pfad, $neu)]);
                [$vorher, $jetzt] = [$html($alt), $html($nachher)];
                if ($nachher === $alt || $vorher === $jetzt) {
                    continue;
                }
                $stelle = implode('.', $pfad) . ' = ' . json_encode($neu, JSON_UNESCAPED_SLASHES);
                $geprueft[] = $stelle;
                $vergleich = $gezeigt($alt, $nachher);
                if ($vergleich === '' || (str_contains($jetzt, 'wq7z') && !str_contains($vergleich, 'wq7z'))) {
                    $fehlt[] = $stelle;
                }
            }
        }
        Fassung::pruefe($geprueft !== [], "{$art}: Angaben mit Wirkung geprüft");
        Fassung::gleich([], $fehlt, "{$art}: alles Sichtbare steht im Vergleich");
    }
});

Fassung::teil('Tief verschachtelt', static function () use ($absatz, $saeubern, $html, $gezeigt): void {
    foreach (['Spalten' => 'columns', 'Liste' => 'list'] as $name => $art) {
        foreach ([2, 4, 7] as $tiefe) {
            $bau = static function (string $text) use ($art, $tiefe, $absatz): array {
                $punkt = ['content' => $text, 'meta' => [], 'items' => []];
                $block = $absatz($text);
                for ($i = 0; $i < $tiefe; $i++) {
                    $punkt = ['content' => "Ebene {$i}", 'meta' => [], 'items' => [$punkt]];
                    $block = ['type' => 'columns', 'data' => ['cols' => [['blocks' => [$block]], ['blocks' => []]]]];
                }

                return $art === 'list' ? ['type' => 'list', 'data' => ['style' => 'unordered', 'meta' => [], 'items' => [$punkt]]] : $block;
            };
            [$alt, $neu] = [$saeubern($bau('Vorher')), $saeubern($bau('wq7z'))];
            if (str_contains($html($neu), 'wq7z')) {
                Fassung::pruefe(str_contains($gezeigt($alt, $neu), 'wq7z'), "{$name}, {$tiefe} Ebenen: der Text steht im Vergleich", $gezeigt($alt, $neu));
            } else {
                Fassung::pruefe($tiefe > 2, "{$name}, {$tiefe} Ebenen: erscheint auch öffentlich nicht");
            }
        }
    }
});

Fassung::teil('Schalter neben anderen Änderungen', static function () use ($saeubern, $gezeigt): void {
    $zeitleiste = static fn (string $text, bool $an): string => $saeubern(['type' => 'timeline', 'data' => ['title' => $text, 'items' => [['date' => '2024-01-01', 'title' => 'E', 'text' => 'X', 'highlight' => $an]]]]);
    $nurText = $gezeigt($zeitleiste('Alt', true), $zeitleiste('Neu', true));
    $beides = $gezeigt($zeitleiste('Alt', true), $zeitleiste('Neu', false));
    Fassung::pruefe(str_contains($nurText, 'Neu') && $beides !== $nurText, 'ein umgelegter Schalter fällt neben neuem Text auf', $beides);
});

Fassung::teil('Prüfstand der Vorlagen kostet je Ebene, nicht je Vorlage', static function (): void {
    $db = Database::instance();
    $dienst = ReusableBlockService::getInstance();
    $messen = static function (int $anzahl) use ($db, $dienst): int {
        $ids = [];
        for ($i = 0; $i < $anzahl; $i++) {
            $ids[] = (int) ($dienst->save(0, "Viele {$anzahl}-{$i}", (string) json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => "Text {$i}"]]]]), null, 1)['id'] ?? 0);
        }
        $dienst->syncUsage('post', 900000 + $anzahl, [(string) json_encode(['blocks' => array_map(static fn (int $id): array => ['type' => 'reusableBlock', 'data' => ['id' => $id]], $ids)])]);
        $zahl = static fn (): int => (int) $db->getPdo()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
        $vorher = $zahl();
        $stand = $dienst->reviewState('post', 900000 + $anzahl);
        $abfragen = $zahl() - $vorher - 1;
        Fassung::pruefe($stand !== '', "{$anzahl} Vorlagen: Stand ermittelt");

        return $abfragen;
    };
    $schalter = static fn (string $an): mixed => $db->execute("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('setting_content_draft_required', ?, 1)", [$an]);
    $schalter('1');
    [$wenige, $viele] = [$messen(2), $messen(40)];
    $schalter('0');
    Fassung::pruefe($viele <= $wenige + 1, 'zwei und vierzig Vorlagen brauchen gleich viele Abfragen', "{$wenige} / {$viele}");
});

Fassung::teil('Vorlagen in freigegebenen Inhalten', static function () use ($absatz): void {
    $db = Database::instance();
    $dienst = ReusableBlockService::getInstance();
    $text = static fn (string $satz): string => (string) json_encode(['blocks' => [$absatz($satz)]]);
    $pflicht = static fn (string $an): mixed => $db->execute("REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES ('setting_content_draft_required', ?, 1)", [$an]);
    Fassung::typ();
    $pflicht('1');
    foreach (['post' => 'posts', 'page' => 'pages', 'content_entry' => 'content_entries'] as $art => $tabelle) {
        foreach (['direkt', 'nach einer unmöglichen Nummer', 'in sieben Spalten', 'im Papierkorb', 'Entwurf im Papierkorb', 'nirgends'] as $fall) {
            Fassung::als('admin');
            $id = (int) ($dienst->save(0, "Vorlage {$art} {$fall}", $text('Geprüft'), null, 1)['id'] ?? 0);
            $block = ['type' => 'reusableBlock', 'data' => ['id' => $id]];
            for ($i = 0; $fall === 'in sieben Spalten' && $i < 7; $i++) {
                $block = ['type' => 'columns', 'data' => ['cols' => [['blocks' => [$block]], ['blocks' => []]]]];
            }
            $key = Fassung::inhalt($art, ['slug' => "vorlage-{$id}"]);
            $bloecke = match ($fall) {
                'nirgends' => [$absatz('ohne')],
                'nach einer unmöglichen Nummer' => [['type' => 'reusableBlock', 'data' => ['id' => 99999999999]], $block],
                default => [$block],
            };
            $dienst->syncUsage($art, $key->id, [(string) json_encode(['blocks' => $bloecke])]);
            if (str_contains($fall, 'Papierkorb')) {
                $db->execute("UPDATE cms_{$tabelle} SET status = 'trash', previous_status = ? WHERE id = ?", [$fall === 'im Papierkorb' ? 'published' : 'draft', $key->id]);
            }
            Fassung::als('autor');
            $frei = in_array($fall, ['nirgends', 'Entwurf im Papierkorb'], true);
            $antwort = $dienst->save($id, "Vorlage {$art} {$fall}", $text('Untergeschoben'), null, Fassung::als('autor'));
            Fassung::gleich($frei, $antwort['success'], "{$art}, {$fall}: " . ($frei ? 'ändern geht' : 'ändern braucht Freigaberecht'));
            Fassung::gleich($frei, str_contains((string) $db->get_var('SELECT content FROM cms_reusable_blocks WHERE id = ?', [$id]), 'Untergeschoben'), "{$art}, {$fall}: gespeicherter Stand");
            $frei || Fassung::pruefe(!$dienst->delete($id, true)['success'], "{$art}, {$fall}: löschen auch");
        }
    }
    Fassung::als('admin');
    $pflicht('0');
});

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . '@@';
