<?php
/** Pakete mit veränderten Angaben zum Zugriff: Was nicht lesbar ist, sperrt oder bleibt Entwurf. */

declare(strict_types=1);

/** Einen Satz des Pakets durch seinen Anbieter schicken. @return list<mixed> Ergebnis, Meldung, Hinweis */
function dienst(Redaktion $r, string $anbieter, array $satz, string $strategie = 'skip', string $konto = 'admin'): array
{
    $ausgabe = $r->php('require_once ' . var_export(dirname(__DIR__) . '/content-access/helfer.php', true) . '; CMS\\Bootstrap::instance(); Zugriff::als(' . $r->id[$konto] . ');
        $c = new CMS\\Services\\ContentTypes\\ImportContext("' . $strategie . '", ' . $r->id[$konto] . ', authorMap: [1 => 1]);
        [$satz] = CMS\\Services\\Access\\AccessExchange::importBlocks(json_decode(' . var_export(json_encode($satz), true) . ', true), $c);
        $e = (' . $anbieter . ')->import($satz, $c);
        echo "@@", json_encode([$e->status, $e->message, $e->notice], JSON_UNESCAPED_UNICODE), "@@";');

    return json_decode(explode('@@', $ausgabe)[1] ?? '', true) ?? ['Fehler', $ausgabe, ''];
}

T::run('S461-43 S461-45 Import mit veränderten Regeln öffnet nichts', static function () use ($r, $p): void {
    $p->leeren();
    $regel = $p->anlegen('Nur Mitglieder');
    $fremd = $p->anlegen('Fremde Regel');
    $vorlage = $p->inhalt('post', 'admin');
    /** Satz einspielen, auf Grundlage eines vollständigen Beitrags; Ergebnis des Anbieters. */
    $einspielen = static function (array $satz, string $strategie = 'skip', string $konto = 'admin') use ($r, $vorlage): array {
        $satz += (array) $r->pdo->query("SELECT * FROM cms_posts WHERE id = {$vorlage}")->fetch(PDO::FETCH_ASSOC);

        return dienst($r, 'new CMS\\Services\\Exchange\\ContentRowExchangeProvider("post")', $satz, $strategie, $konto);
    };
    $zeile = static fn (string $slug): array => (array) $r->pdo->query("SELECT status, access_rule_id, content FROM cms_posts WHERE slug = '{$slug}'")->fetch(PDO::FETCH_ASSOC);
    $gast = static fn (string $slug): bool => str_contains($r->holen('', '/blog/' . $slug)['body'], 'Geheimwort');
    $nr = 0;
    foreach ([-5, 'abc', [1], true, 1.5, '7 OR 1=1', PHP_INT_MAX, '', ['a' => 1]] as $wert) {
        $slug = 'z-import-' . ++$nr;
        $ergebnis = $einspielen(['id' => 900 + $nr, 'title' => 'Import', 'slug' => $slug, 'content' => $r->dokument('Geheimwort'), 'status' => 'published', 'published_at' => '2026-01-01 10:00:00', 'access' => ['own' => $wert, 'effective' => 77, 'names' => [77 => 'Gibt es nicht', 'x' => ['y']]]]);
        T::same(false, $gast($slug), 'own = ' . json_encode($wert) . ': für Gäste nicht lesbar, ' . json_encode([$ergebnis, $zeile($slug)['status'] ?? null, $zeile($slug)['access_rule_id'] ?? null], JSON_UNESCAPED_UNICODE));
    }
    foreach (['abc', null, [], '', -1, PHP_INT_MAX] as $wert) {
        $slug = 'z-import-' . ++$nr;
        $ergebnis = $einspielen(['id' => 900 + $nr, 'title' => 'Import', 'slug' => $slug, 'content' => $r->dokument('Geheimwort'), 'status' => 'published', 'published_at' => '2026-01-01 10:00:00', 'access' => ['own' => null, 'effective' => $wert, 'names' => 'x']]);
        T::same(['draft', false], [$zeile($slug)['status'] ?? null, $gast($slug)], 'effective = ' . json_encode($wert) . ': Entwurf, ' . json_encode($ergebnis, JSON_UNESCAPED_UNICODE));
    }
    $block = static fn (string $tune): string => '{"blocks":[{"id":"absatz0001","type":"paragraph","data":{"text":"Freier Absatz"}},{"id":"absatz0002","type":"paragraph","data":{"text":"Geheimwort"},"tunes":{' . $tune . '}}]}';
    foreach ([
        'Nummer als Text' => '"cmsAccess":{"rule":"77","mode":"only"}', 'unbekannter Modus' => '"cmsAccess":{"rule":77,"mode":"alle"}', 'ohne Modus' => '"cmsAccess":{"rule":77}',
        'Liste' => '"cmsAccess":[77]', 'null' => '"cmsAccess":null', 'maskierter Name' => '"cms\\u0041ccess":{"rule":77,"mode":"only"}', 'negativ, außer' => '"cmsAccess":{"rule":-1,"mode":"except"}',
        'Kommazahl' => '"cmsAccess":{"rule":77.0,"mode":"only"}',
    ] as $name => $tune) {
        $slug = 'z-import-' . ++$nr;
        $ergebnis = $einspielen(['id' => 900 + $nr, 'title' => 'Import', 'slug' => $slug, 'content' => $block($tune), 'status' => 'published', 'published_at' => '2026-01-01 10:00:00', 'access' => ['own' => null, 'effective' => 0, 'names' => [77 => 'Nur Mitglieder']]]);
        $ziel = json_decode((string) ($zeile($slug)['content'] ?? ''), true)['blocks'][1]['tunes']['cmsAccess'] ?? null;
        T::same(true, in_array($ziel['rule'] ?? null, [0, $regel], true), "Block, {$name}: keine Nummer der Quelle bleibt stehen, " . json_encode($ziel));
        T::same([200, false], [$r->holen('', '/blog/' . $slug)['status'], $gast($slug)], "Block, {$name}: Gäste sehen ihn nicht, " . json_encode([$ergebnis, $zeile($slug)['content'] ?? null], JSON_UNESCAPED_UNICODE));
    }
    // simon darf nicht veröffentlichen: Ein veränderter Wert lockert nichts.
    foreach ([-5, 'abc', 0, '0', false] as $wert) {
        $id = $p->inhalt('post', 'admin', null, $regel, ['slug' => 'z-lockern-' . ++$nr]);
        $einspielen(['id' => 900 + $nr, 'title' => 'Import', 'slug' => 'z-lockern-' . $nr, 'content' => $r->dokument('Geheimwort'), 'status' => 'published', 'access' => ['own' => $wert, 'effective' => 0, 'names' => []]], 'overwrite', 'simon');
        T::same([$regel, false], [$p->regelVon('post', $id), $gast('z-lockern-' . $nr)], 'Überschreiben mit own = ' . json_encode($wert) . ' ohne Recht: Regel bleibt');
    }
});

T::run('Vorgabe einer Kategorie mit verändertem Wert', static function () use ($r, $p): void {
    $p->leeren();
    $regel = $p->anlegen('Nur Mitglieder');
    foreach ([-5, 'abc', [1], true] as $nr => $wert) {
        $slug = 'kategorie-' . $nr;
        $ergebnis = dienst($r, 'new CMS\\Services\\Exchange\\TaxonomyExchangeProvider("category")', ['id' => 7, 'name' => 'K' . $nr, 'slug' => $slug, 'parent_id' => 0, 'access' => ['own' => $wert, 'effective' => 5, 'names' => []]]);
        T::same([true, null], [$r->wert('SELECT COUNT(*) FROM cms_post_categories WHERE slug = ?', [$slug]) > 0, $r->wert('SELECT access_rule_id FROM cms_post_categories WHERE slug = ?', [$slug])], 'own = ' . json_encode($wert) . ': keine Vorgabe „öffentlich“, ' . json_encode($ergebnis, JSON_UNESCAPED_UNICODE));
    }
});

T::run('Regeln aus einem veränderten Paket', static function () use ($r, $p): void {
    $p->leeren();
    $boese = '<script>alert(2)</script>';
    foreach ([
        ['name' => 'A1', 'conditions' => [['kind' => 'role', 'value' => 'admin']]],
        ['name' => 'A2', 'conditions' => [['kind' => ['role'], 'value' => ['x']]]],
        ['name' => 'A3', 'conditions' => [['kind' => 'group', 'value' => '1 OR 1=1']]],
        ['name' => 'A4', 'conditions' => 'alle'],
        ['name' => 'A5', 'conditions' => []],
        ['name' => 'A6', 'conditions' => [['kind' => 'logged_in', 'value' => '']], 'button_url' => 'javascript:alert(1)'],
        ['name' => 'A7', 'conditions' => array_fill(0, 500, ['kind' => 'plan', 'value' => 'nirgends'])],
    ] as $satz) {
        $ergebnis = dienst($r, 'new CMS\\Services\\Exchange\\AccessRuleExchangeProvider()', ['id' => 5] + $satz);
        T::same(0, (int) $r->wert('SELECT COUNT(*) FROM cms_access_rules WHERE name = ?', [$satz['name']]), $satz['name'] . ' nicht angelegt: ' . json_encode($ergebnis, JSON_UNESCAPED_UNICODE));
    }
});
