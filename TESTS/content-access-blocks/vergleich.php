<?php
/** Teil von content-access-blocks, läuft in der Testinstallation: BlockRules erkennt gelockerte, verlorene und abweichende Blockregeln. */

declare(strict_types=1);

use CMS\Services\Access\BlockRules;
use CMS\Services\EditorJs\EditorJsSanitizer;

require_once dirname(__DIR__) . '/content-drafts/helfer.php';

$block = static fn (string $text, ?array $regel = null, string $id = '', string $art = 'paragraph', array $daten = []): array => ($id !== '' ? ['id' => str_pad($id, 10, '0')] : []) + ['type' => $art, 'data' => $daten ?: ['text' => $text]] + ($regel !== null ? ['tunes' => ['cmsAccess' => $regel]] : []);
$text = static fn (array ...$bloecke): string => (string) json_encode(['time' => 1, 'version' => '2.31.7', 'blocks' => $bloecke], JSON_UNESCAPED_UNICODE);
$regel = static function (string $rolle): array {
    Fassung::db()->execute('INSERT INTO cms_access_rules (name, created_at, updated_at) VALUES (?, NOW(), NOW())', ['Regel ' . $rolle]);
    $id = (int) Fassung::db()->lastInsertId();
    Fassung::db()->execute("INSERT INTO cms_access_rule_conditions (rule_id, kind, value) VALUES (?, 'role', ?)", [$id, $rolle]);

    return ['rule' => $id, 'mode' => 'only'];
};
$drei = $regel('editor');
$vier = $regel('author');
CMS\Services\Content\Access\RuleFlags::recount(Fassung::db());
$geheim = 'Der geheime Absatz mit Zahlen';
$alt = $text($block('Offen', null, 'a1'), $block($geheim, $drei, 'a2'));

Fassung::teil('Lockern', static function () use ($block, $text, $drei, $vier, $geheim, $alt): void {
    $akkordeon = static fn (?array $regel): array => $block('', $regel, 'k1', 'accordion', ['title' => 'Mehr', 'settings' => ['blockCount' => 1]]);
    $spalten = static fn (?array $aussen, ?array $innen): array => $block('', $aussen, 's1', 'columns', ['cols' => [['blocks' => [$block($geheim, $innen, 'i1')]]]]);
    $faelle = [
        'unverändert' => [$alt, $alt, false],
        'Regel entfernt' => [$alt, $text($block('Offen', null, 'a1'), $block($geheim, null, 'a2')), true],
        'andere Regel' => [$alt, $text($block('Offen', null, 'a1'), $block($geheim, $vier, 'a2')), true],
        'nur für wird nicht für' => [$alt, $text($block($geheim, ['mode' => 'except'] + $drei, 'a2')), true],
        'neue Kennung, offener Text' => [$alt, $text($block('Offen', null, 'n1'), $block($geheim, null, 'n2')), true],
        'neue Kennung, mit Regel' => [$alt, $text($block('Offen', null, 'n1'), $block($geheim, $drei, 'n2')), false],
        'Block gelöscht' => [$alt, $text($block('Offen', null, 'a1')), false],
        'Text umgeschrieben' => [$alt, $text($block('Offen', null, 'a1'), $block('Etwas ganz anderes', $drei, 'a2')), false],
        'an offenen Block gehängt' => [$alt, $text($block('Offen ' . $geheim, null, 'a1')), true],
        'halber Text im offenen Block' => [$alt, $text($block('Offen', null, 'a1'), $block('Der geheime Absatz', $drei, 'a2'), $block('mit Zahlen und mehr, der geheime Absatz', null, 'a3')), false],
        'offener Block bekommt Regel' => [$text($block('Offen', null, 'a1')), $alt, false],
        'Text war schon offen' => [$text($block($geheim, $drei, 'a2'), $block($geheim, null, 'a3')), $text($block($geheim, null, 'a3')), false],
        'Akkordeon ohne Regel' => [$text($akkordeon($drei), $block($geheim, null, 'a2')), $text($akkordeon(null), $block($geheim, null, 'a2')), true],
        'aus dem Akkordeon gezogen' => [$text($akkordeon($drei), $block($geheim, null, 'a2')), $text($block($geheim, null, 'a2'), $akkordeon($drei)), true],
        'Regel vom Akkordeon auf den Block' => [$text($akkordeon($drei), $block($geheim, null, 'a2')), $text($akkordeon($drei), $block($geheim, $vier, 'a2')), false],
        'Spalten ohne Regel' => [$text($spalten($drei, null)), $text($spalten(null, null)), true],
        'Regel innen entfernt' => [$text($spalten($drei, $vier)), $text($spalten($drei, null)), true],
        'Regel von außen nach innen' => [$text($spalten($drei, null)), $text($spalten(null, $drei)), false],
        'unlesbare Angabe entfernt' => [$text($block($geheim, ['rule' => 'x'], 'a2')), $text($block($geheim, null, 'a2')), true],
        'leerer Text' => [$alt, '', false],
        'HTML mit dem Text' => [$alt, '<p>Offen</p><p>' . $geheim . '</p>', true],
    ];
    foreach ($faelle as $name => [$vorher, $nachher, $soll]) {
        Fassung::gleich($soll, BlockRules::isLoosened($vorher, $nachher), $name);
    }
});

Fassung::teil('Prüfung auf dem Server', static function () use ($block, $text, $drei): void {
    $tune = static fn (mixed $wert): mixed => json_decode((new EditorJsSanitizer())->sanitize((string) json_encode(['blocks' => [['id' => 'abcdefghij', 'type' => 'paragraph', 'data' => ['text' => 'x'], 'tunes' => ['cmsAccess' => $wert]]]])), true)['blocks'][0]['tunes']['cmsAccess'] ?? null;
    Fassung::gleich($drei, $tune($drei + ['fremd' => '<script>']), 'gültige Angabe bleibt, Fremdes fällt weg');
    foreach (['Text' => 'x', 'Zahl als Text' => ['rule' => '3', 'mode' => 'only'], 'Art unbekannt' => ['rule' => 3, 'mode' => 'alle'], 'leer' => [], 'null' => null] as $name => $wert) {
        Fassung::gleich(['rule' => 0, 'mode' => 'only'], $tune($wert), "{$name}: bleibt gesperrt");
    }
    $spalte = (new EditorJsSanitizer())->sanitize($text($block('', $drei, 'spalten001', 'columns', ['cols' => [['blocks' => [$block('innen', $drei, 'innen00001')]]]])));
    Fassung::gleich(2, BlockRules::count($spalte), 'Spalten behalten die eigene und die innere Regel');
});

Fassung::teil('Abweichende Fassungen', static function () use ($block, $text, $drei, $vier, $alt): void {
    Fassung::gleich(0, BlockRules::differences($alt, $text($block('Open', null, 'a1'), $block('Secret', $drei, 'a2'))), 'gleiche Regeln');
    Fassung::gleich(1, BlockRules::differences($alt, $text($block('Open', null, 'a1'), $block('Secret', $vier, 'a2'))), 'andere Regel am selben Block');
    Fassung::gleich(0, BlockRules::differences($alt, $text($block('Open', null, 'x1'), $block('Secret', $drei, 'x2'))), 'andere Kennungen, gleiche Regeln');
    Fassung::gleich(1, BlockRules::differences($alt, $text($block('Open', null, 'x1'), $block('Secret', null, 'x2'))), 'andere Kennungen, Regel fehlt');
    Fassung::gleich(1, BlockRules::differences($alt, '<p>Secret</p>'), 'HTML-Fassung zeigt alles');
    Fassung::gleich(0, BlockRules::differences($alt, ''), 'keine Übersetzung, kein Hinweis');
    Fassung::gleich(true, str_starts_with(BlockRules::restoreNotice(['content' => $alt], ['content' => $text($block('Offen', null, 'a1'))]), 'Die Version hat weniger B'), 'Hinweis bei weniger Blockregeln');
    Fassung::gleich('', BlockRules::restoreNotice(['content' => $alt], ['content' => $alt]), 'sonst keiner');
});

echo '@@' . json_encode(Fassung::$pruefungen, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . '@@';
