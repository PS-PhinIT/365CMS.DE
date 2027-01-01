<?php
/** Teil von content-drafts-review, läuft in der Testinstallation: Was sich öffentlich auswirkt, steht im Vergleich, je Blockart und Angabe. */

declare(strict_types=1);

use CMS\Database;
use CMS\Services\EditorJs\EditorJsSanitizer;
use CMS\Services\EditorJsRenderer;
use CMS\Services\FeatureHooks\ReusableBlockHooks;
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

// Der Editor schreibt an jeden Block „linksbündig“. Ohne Folge für die Website ist das keine Änderung, sonst steht es im Vergleich.
Fassung::teil('Ausrichtung je Blockart', static function () use ($muster, $saeubern, $html, $gezeigt): void {
    foreach ($muster as $art => $daten) {
        $ohne = array_diff_key($daten, ['alignment' => 1]);
        $gespeichert = static fn (array $data, string $wo = ''): string => $saeubern(['type' => $art, 'data' => $data] + ($wo === '' ? [] : ['tunes' => ['alignmentTune' => ['alignment' => $wo]]]));
        foreach ([[$daten, '', 'left'], [$ohne, '', 'left'], [$ohne, '', 'center'], [$ohne, 'left', 'right'], [$ohne, 'center', 'left']] as [$data, $vorher, $nachher]) {
            [$alt, $neu] = [$gespeichert($data, $vorher), $gespeichert($data, $nachher)];
            // Kennungen in der Ausgabe zählen über die Seite weiter.
            $wirkt = preg_replace('/\d+/', '#', $html($alt)) !== preg_replace('/\d+/', '#', $html($neu));
            Fassung::pruefe(!$wirkt || $gezeigt($alt, $neu) !== '', "{$art}: Ausrichtung „{$vorher}“ zu „{$nachher}“ wirkt sich aus und steht im Vergleich");
            if ($nachher === 'left' && $vorher === '' && !$wirkt) {
                Fassung::gleich('', $gezeigt($alt, $neu), "{$art}: ergänztes „linksbündig“ ist keine Änderung");
            }
        }
    }
});

Fassung::teil('Vorfallsanzeige', static function () use ($saeubern, $gezeigt): void {
    $vorfall = static fn (array $anders = []): string => $saeubern(['type' => 'incidents', 'data' => ['heading' => 'Störungen', 'items' => [$anders + [
        'title' => 'Mail', 'start' => '2026-12-01T08:00', 'end' => '', 'status' => 'identified', 'type' => 'outage', 'severity' => 'high', 'environment' => 'cloud', 'exploited' => false, 'impact' => 'Langsam',
    ]]]]);
    foreach (['Beginn' => [['start' => '2026-12-02T09:30'], '2026-12-02'], 'Art' => [['type' => 'dataBreach'], 'Datenschutzvorfall'], 'Ausnutzung' => [['exploited' => true], 'Aktiv ausgenutzt'],
        'Status' => [['status' => 'resolved'], 'Behoben'], 'Schwere' => [['severity' => 'critical'], 'Kritisch'], 'Betrieb' => [['environment' => 'onprem'], 'On-Premises']] as $name => [$anders, $erwartet]) {
        Fassung::pruefe(str_contains($gezeigt($vorfall(), $vorfall($anders)), $erwartet), "{$name} steht im Vergleich", $gezeigt($vorfall(), $vorfall($anders)));
    }
    Fassung::gleich('', $gezeigt($vorfall(), $vorfall()), 'ohne Änderung nichts');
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

Fassung::teil('Vorlagen in alter Schreibweise', static function () use ($absatz, $html, $gezeigt): void {
    $db = Database::instance();
    $dienst = ReusableBlockService::getInstance();
    $text = static fn (string $satz): string => (string) json_encode(['blocks' => [$absatz($satz)]]);
    $schalter = static fn (string $name, string $wert): mixed => $db->execute('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)', [$name, $wert]);
    $akkordeon = static fn (array $daten): array => ['id' => 'akkordeon1', 'type' => 'accordion', 'data' => ['title' => 'Mehr', 'settings' => ['blockCount' => 1, 'defaultExpanded' => true]] + $daten];
    $schreibweisen = [
        'type' => static fn (int $id): array => ['type' => 'reusableBlock', 'data' => ['id' => $id]],
        'name' => static fn (int $id): array => ['name' => 'reusableBlock', 'data' => ['id' => $id]],
        'Leerzeichen' => static fn (int $id): array => ['type' => ' reusableBlock ', 'data' => ['id' => $id]],
    ];
    $stellen = [
        'oberste Ebene' => static fn (array $block): array => $block,
        'Akkordeon, blocks' => static fn (array $block): array => $akkordeon(['blocks' => [$block]]),
        'Akkordeon, content als Liste' => static fn (array $block): array => $akkordeon(['content' => [$block]]),
        'Akkordeon, content als Dokument' => static fn (array $block): array => $akkordeon(['content' => ['blocks' => [$block]]]),
        'Spalte' => static fn (array $block): array => ['id' => 'spalten001', 'type' => 'columns', 'data' => ['cols' => [['blocks' => [$block]], ['blocks' => []]]]],
    ];
    $schalter('setting_content_draft_required', '1');
    foreach ($schreibweisen as $schreibweise => $block) {
        foreach ($stellen as $stelle => $huelle) {
            Fassung::als('admin');
            [$eins, $zwei] = array_map(static fn (string $name): int => (int) ($dienst->save(0, $name, $text("Aus {$name}"), null, 1)['id'] ?? 0), ['Erste', 'Zweite']);
            $stand = static fn (int $id): string => (string) json_encode(['blocks' => [$huelle($block($id))]]);
            $fall = "{$schreibweise}, {$stelle}";
            Fassung::pruefe(str_contains($html($stand($eins)), 'Aus Erste'), "{$fall}: die Website zeigt die Vorlage", $html($stand($eins)));
            $vergleich = $gezeigt($stand($eins), $stand($zwei));
            Fassung::pruefe(str_contains($vergleich, "Nr. {$eins} „Erste“") && str_contains($vergleich, "Nr. {$zwei} „Zweite“"), "{$fall}: der Vergleich nennt beide Vorlagen", $vergleich);
            Fassung::pruefe(str_contains($gezeigt($text('ohne'), $stand($eins)), "Nr. {$eins} „Erste“"), "{$fall}: der Vergleich nennt eine neue Vorlage");
            $sauber = (new EditorJsSanitizer())->sanitize($stand($eins));
            Fassung::pruefe(str_contains($sauber, '"type":"reusableBlock"') && !str_contains($sauber, '"name"') && str_contains($html($sauber), 'Aus Erste'), "{$fall}: gespeichert in heutiger Schreibweise", $sauber);
            $profil = EditorJsSanitizer::withoutRegisteredBlocks($stand($eins));
            Fassung::pruefe(!str_contains($html($profil), 'Aus Erste'), "{$fall}: im Mitgliederprofil entfernt", $profil);
            $dienst->syncUsage('post', Fassung::inhalt('post', ['slug' => "schreibweise-{$eins}"])->id, [$stand($eins)]);
            Fassung::pruefe(!$dienst->save($eins, 'Erste', $text('Untergeschoben'), null, Fassung::als('autor'))['success'], "{$fall}: ändern braucht Freigaberecht");
        }
    }
    // Ein unbekannter Block zählt nur, wo die Website Blöcke liest, nicht in irgendeinem Datenfeld.
    foreach ([['type' => 'code', 'data' => ['code' => 'x', 'zusatz' => ['type' => 'pluginblock', 'data' => ['n' => 7]]]], ['type' => 'columns', 'data' => ['cols' => [], 'zusatz' => [['blocks' => [['type' => 'pluginblock', 'data' => ['n' => 7]]]]]]],
        ['type' => 'paragraph', 'data' => ['text' => 'x'], 'tunes' => ['t' => ['type' => 'pluginblock', 'data' => ['n' => 7]]]]] as $versteck) {
        $vorhanden = (string) json_encode(['blocks' => [$versteck]]);
        $neuer = (string) json_encode(['blocks' => [['type' => 'pluginblock', 'data' => ['n' => 7]]]]);
        Fassung::gleich([], EditorJsSanitizer::foreignIn([$vorhanden]), "{$versteck['type']}: ein Block in einem fremden Feld ist nicht bekannt");
        Fassung::pruefe(!str_contains((new EditorJsSanitizer())->sanitizeKeeping($neuer, [$vorhanden]), '"pluginblock"'), "{$versteck['type']}: und lässt sich nicht hereinholen");
    }
    foreach (['cols' => 'Spalte', 'blocks' => 'Akkordeon, blocks', 'content' => 'Akkordeon, content als Liste'] as $feld => $stelle) {
        $fremd = (string) json_encode(['blocks' => [$stellen[$stelle](['type' => 'pluginblock', 'data' => ['n' => 7]])]]);
        Fassung::pruefe(str_contains((new EditorJsSanitizer())->sanitizeKeeping($fremd, [$fremd]), '"pluginblock"'), "{$feld}: ein vorhandener Block eines fehlenden Plugins bleibt auch innen");
        Fassung::pruefe(!str_contains((new EditorJsSanitizer())->sanitizeKeeping($fremd, [$text('ohne')]), '"pluginblock"'), "{$feld}: ein neuer kommt nicht hinein");
    }

    // Vor dem Update gespeicherte Inhalte: Der Nutzungsindex kennt ihre Vorlagen noch nicht.
    foreach (['post', 'page', 'content_entry', 'post/fr', 'Vorlage'] as $art) {
        Fassung::als('admin');
        $innen = (int) ($dienst->save(0, "Bestand {$art}", $text('Geprüft'), null, 1)['id'] ?? 0);
        $dokument = (string) json_encode(['blocks' => [$akkordeon(['blocks' => [$schreibweisen['name']($innen)]])]]);
        if ($art === 'Vorlage') {
            $aussen = (int) ($dienst->save(0, 'Außen', $text('leer'), null, 1)['id'] ?? 0);
            $db->execute('UPDATE cms_reusable_blocks SET content = ? WHERE id = ?', [$dokument, $aussen]);
            $dokument = (string) json_encode(['blocks' => [$schreibweisen['type']($aussen)]]);
        }
        $key = Fassung::inhalt($art === 'Vorlage' ? 'post' : $art, ['slug' => "bestand-{$innen}"]);
        $db->execute(match ($art) {
            'post/fr' => "UPDATE cms_content_translations SET content_json = ? WHERE entity_type = 'post' AND entity_id = ?",
            'page' => 'UPDATE cms_pages SET content = ? WHERE id = ?',
            'content_entry' => 'UPDATE cms_content_entries SET content = ? WHERE id = ?',
            default => 'UPDATE cms_posts SET content = ? WHERE id = ?',
        }, [$dokument, $key->id]);
        $db->execute('DELETE FROM cms_reusable_block_usage');
        update_option('reusable_block_usage_rebuilt', '');
        Fassung::pruefe(!$dienst->save($innen, "Bestand {$art}", $text('Untergeschoben'), null, Fassung::als('autor'))['success'], "{$art}: auch im Bestand braucht ändern Freigaberecht");
        Fassung::gleich('4.5.1', get_option('reusable_block_usage_rebuilt', ''), "{$art}: der Index ist einmal neu aufgebaut");
    }
    Fassung::als('admin');
    $schalter('setting_content_draft_required', '0');
});

Fassung::teil('Der Vergleich nennt, was die Website zeigt', static function () use ($saeubern, $html, $gezeigt, $absatz, $datei): void {
    $huellen = [
        'oben' => static fn (array $block): array => $block,
        'Spalte' => static fn (array $block): array => ['type' => 'columns', 'data' => ['cols' => [['blocks' => [$block]], ['blocks' => []]]]],
        'Akkordeon' => static fn (array $block): array => ['type' => 'accordion', 'data' => ['title' => 'T', 'settings' => ['blockCount' => 1], 'blocks' => [$block]]],
    ];
    $bild = static fn (array $tunes): array => ['type' => 'image', 'data' => ['file' => $datei, 'caption' => 'C', 'alt' => 'Alt'], 'tunes' => $tunes];
    $ohne = $saeubern($absatz('Davor'));
    foreach ($huellen as $stelle => $huelle) {
        foreach (EditorJsRenderer::CROP_TUNES as $name) {
            $vorher = $saeubern($absatz('Davor'), $huelle($bild([])));
            $nachher = $saeubern($absatz('Davor'), $huelle($bild([$name => ['croppedImage' => '/uploads/geheim.jpg']])));
            Fassung::pruefe(str_contains($html($nachher), '/uploads/geheim.jpg'), "{$name}, {$stelle}: die Website zeigt den Zuschnitt");
            Fassung::pruefe(str_contains($gezeigt($vorher, $nachher), '/uploads/geheim.jpg'), "{$name}, {$stelle}: der Vergleich auch", $gezeigt($vorher, $nachher));
            Fassung::pruefe(str_contains($gezeigt($ohne, $nachher), '/uploads/geheim.jpg'), "{$name}, {$stelle}: auch beim neuen Block", $gezeigt($ohne, $nachher));
        }
        foreach (['Hinweistext eines Links' => ['type' => 'paragraph', 'data' => ['text' => 'Ein <a href="https://a.example/" title="geheimwort">Link</a>']],
            'Sprungmarke' => ['type' => 'header', 'data' => ['text' => 'Kopf', 'level' => 2], 'tunes' => ['anchor' => 'geheimwort']]] as $was => $block) {
            $nachher = $saeubern($absatz('Davor'), $huelle($block));
            Fassung::pruefe(str_contains($html($nachher), 'geheimwort'), "{$was}, {$stelle}: auf der Website");
            Fassung::pruefe(str_contains($gezeigt($ohne, $nachher), 'geheimwort'), "{$was}, {$stelle}: im Vergleich", $gezeigt($ohne, $nachher));
            $vorher = str_replace('geheimwort', 'anders', $nachher);
            Fassung::pruefe(str_contains($gezeigt($vorher, $nachher), 'geheimwort'), "{$was}, {$stelle}: auch wenn sich nur das ändert", $gezeigt($vorher, $nachher));
        }
        // Text eines Akkordeons, wie ihn der Editor nicht schreibt: gespeichert wird, was erscheint, und Bestand liest der Vergleich wie die Website.
        foreach (['content', 'text', 'description'] as $feld) {
            foreach (['GEHEIMTEXT' => 'Harmlos<!--> GEHEIMTEXT -->', 'https://boese.example/' => 'Harmlos <a/href="https://boese.example/">hier</a>'] as $gesucht => $wert) {
                $roh = $huelle(['type' => 'accordion', 'data' => ['title' => 'T', 'settings' => ['blockCount' => 1], $feld => $wert]]);
                $sauber = $saeubern($absatz('Davor'), $roh);
                Fassung::pruefe(!str_contains($sauber, '<!--') && !str_contains($sauber, '<a\/href') && !str_contains($sauber, '<a/href'), "{$feld}, {$stelle}: bereinigt gespeichert", $sauber);
                foreach (['gespeichert' => $sauber, 'im Bestand' => (string) json_encode(['blocks' => [$absatz('Davor'), $roh]])] as $wie => $stand) {
                    Fassung::pruefe(!str_contains($html($stand), $gesucht) || str_contains($gezeigt($ohne, $stand), $gesucht), "{$feld}, {$stelle}, {$wie}: {$gesucht} steht im Vergleich", $gezeigt($ohne, $stand));
                }
            }
        }
    }
});

Fassung::teil('Nutzungsindex nach dem Update in Portionen', static function () use ($absatz): void {
    [$db, $dienst] = [Database::instance(), ReusableBlockService::getInstance()];
    Fassung::als('admin');
    $vorlage = (int) ($dienst->save(0, 'Portionen', (string) json_encode(['blocks' => [$absatz('Text')]]), null, 1)['id'] ?? 0);
    $dokument = (string) json_encode(['blocks' => [['type' => 'reusableBlock', 'data' => ['id' => $vorlage]]]]);
    $anzahl = 230;
    $ids = [];
    for ($i = 0; $i < $anzahl; $i++) {
        $db->execute("INSERT INTO cms_posts (title, slug, content, status, author_id, created_at, updated_at) VALUES ('P', ?, ?, 'draft', 1, NOW(), NOW())", ["portion-{$i}", $dokument]);
        $ids[] = (int) $db->lastInsertId();
    }
    $indiziert = static fn (): array => array_map(intval(...), $db->get_col("SELECT content_id FROM cms_reusable_block_usage WHERE content_type = 'post' AND block_id = ? ORDER BY content_id", [$vorlage]));
    $fragen = static fn (): int => (int) $db->get_row("SHOW SESSION STATUS LIKE 'Questions'")->Value;
    $db->execute('DELETE FROM cms_reusable_block_usage');
    update_option('reusable_block_usage_rebuilt', '');
    $vorher = $fragen();
    ReusableBlockHooks::ensureIndexed();
    $gebraucht = $fragen() - $vorher;
    Fassung::gleich($ids, $indiziert(), 'alle Inhalte stehen im Index');
    Fassung::gleich('4.5.1', get_option('reusable_block_usage_rebuilt', ''), 'und der Aufbau gilt als fertig');
    Fassung::pruefe($gebraucht < $anzahl / 2, 'mit weit weniger Abfragen als Inhalten', (string) $gebraucht);

    // Ein abgebrochener Lauf: Was davor liegt, ist schon erledigt.
    $db->execute('DELETE FROM cms_reusable_block_usage');
    update_option('reusable_block_usage_rebuilt', 'post:' . $ids[149]);
    ReusableBlockHooks::ensureIndexed();
    Fassung::gleich(array_slice($ids, 150), $indiziert(), 'der nächste Lauf macht dort weiter');
    Fassung::gleich('4.5.1', get_option('reusable_block_usage_rebuilt', ''), 'und wird fertig');
    // Der Stand wird während des Laufs gemerkt, nicht erst am Ende.
    $db->execute('DELETE FROM cms_reusable_block_usage');
    update_option('reusable_block_usage_rebuilt', '');
    $db->execute('ALTER TABLE cms_pages RENAME COLUMN content_en TO content_en_weg');
    try {
        ReusableBlockHooks::ensureIndexed();
    } catch (\Throwable) {
    }
    $db->execute('ALTER TABLE cms_pages RENAME COLUMN content_en_weg TO content_en');
    Fassung::pruefe(str_starts_with((string) get_option('reusable_block_usage_rebuilt', ''), 'post:'), 'nach einem Abbruch ist der Stand gemerkt', (string) get_option('reusable_block_usage_rebuilt', ''));
    ReusableBlockHooks::ensureIndexed();
    Fassung::gleich('4.5.1', get_option('reusable_block_usage_rebuilt', ''), 'danach geht es weiter bis zum Ende');
    $db->execute("DELETE FROM cms_posts WHERE slug LIKE 'portion-%'");
});

Fassung::teil('Vorlagen eines Texts werden gemeinsam geladen', static function () use ($absatz): void {
    [$db, $dienst] = [Database::instance(), ReusableBlockService::getInstance()];
    Fassung::als('admin');
    $text = static fn (string $wort): string => (string) json_encode(['blocks' => [$absatz($wort)]]);
    $einbinden = static fn (array $nummern): string => (string) json_encode(['blocks' => array_map(static fn (int $id): array => ['type' => 'reusableBlock', 'data' => ['id' => $id]], $nummern)]);
    $innen = $aussen = [];
    for ($i = 0; $i < 12; $i++) {
        $innen[] = (int) ($dienst->save(0, "Innen {$i}", $text("Innentext-{$i}-"), null, 1)['id'] ?? 0);
        $aussen[] = (int) ($dienst->save(0, "Außen {$i}", $einbinden([end($innen)]), null, 1)['id'] ?? 0);
    }
    $fragen = static fn (): int => (int) $db->get_row("SHOW SESSION STATUS LIKE 'Questions'")->Value;
    EditorJsRenderer::getInstance()->render($einbinden([$aussen[0]]));
    $kosten = [];
    foreach ([1, 12] as $menge) {
        $vorher = $fragen();
        $ausgabe = (string) EditorJsRenderer::getInstance()->render($einbinden(array_slice($aussen, 0, $menge)));
        $kosten[$menge] = $fragen() - $vorher;
        Fassung::pruefe(str_contains($ausgabe, 'Innentext-' . ($menge - 1) . '-'), "{$menge} Vorlagen: auch die eingebundenen erscheinen");
    }
    Fassung::gleich($kosten[1], $kosten[12], 'gleich viele Abfragen für eine und zwölf Vorlagen');
    $dienst->save($innen[0], 'Innen 0', $text('Geändert'), null, 1);
    Fassung::pruefe(str_contains((string) EditorJsRenderer::getInstance()->render($einbinden([$aussen[0]])), 'Geändert'), 'die nächste Ausgabe zeigt den gespeicherten Stand');
});

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . '@@';
