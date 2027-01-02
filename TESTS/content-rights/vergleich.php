<?php
/**
 * T461-38: Für dieselben Inhalte sagen ContentRights::decide() und RightsScope dasselbe. Zufällige Regeln (auch beschädigte), Rechte,
 * Aktionen, Sprachen und Felder mit festem Startwert. Läuft in der Installation und gibt Zahl der Paare und Abweichungen aus.
 */

declare(strict_types=1);

require __DIR__ . '/helfer.php';

use CMS\Database;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsScope;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Types\ContentTypeRepository;

$zufall = new Random\Randomizer(new Random\Engine\Mt19937(20270461));
$eins = static fn (array $liste): mixed => $liste[$zufall->getInt(0, count($liste) - 1)];
$teil = static fn (array $liste): array => array_values(array_filter($liste, static fn (): bool => $zufall->getInt(0, 2) > 0));
$db = Database::instance();

// Ein Baum mit vier Ebenen, eine Kategorie, deren Eltern fehlen, und zwei, die sich gegenseitig enthalten.
$kategorien = [];
foreach (range(1, 12) as $n) {
    $kategorien[] = Bereich::kategorie('K' . $n, $n > 3 ? $kategorien[$zufall->getInt(0, count($kategorien) - 1)] : 0);
}
$db->execute('UPDATE cms_post_categories SET parent_id = 999999 WHERE id = ?', [$kategorien[2]]);
$db->execute('UPDATE cms_post_categories SET parent_id = ? WHERE id = ?', [$kategorien[11], $kategorien[10]]);
$db->execute('UPDATE cms_post_categories SET parent_id = ? WHERE id = ?', [$kategorien[10], $kategorien[11]]);
Bereich::frisch();

$typ = ContentTypeRepository::getInstance()->byKey('vergleich') ?? throw new LogicException('Inhaltstyp fehlt');
$tabellen = ['post' => 'posts', 'page' => 'pages', 'vergleich' => 'content_entries'];
$eigene = [...$kategorien, null, null, 0, 888888];
foreach (range(1, 40) as $n) {
    Bereich::beitrag($eins($eigene), $zufall->getInt(1, 3));
    Bereich::beitrag($eins($eigene), $zufall->getInt(1, 3), 'pages');
    Bereich::beitrag(null, $zufall->getInt(1, 3), 'content_entries', ['content_type_id' => $typ->id]);
}
// Ein Eintrag eines anderen Typs darf nie dazugehören.
Bereich::beitrag(null, 1, 'content_entries', ['content_type_id' => $typ->id + 1000]);

$rechte = ['post' => ['edit_all_posts', 'edit_own_posts', 'posts.publish'], 'page' => ['manage_pages', 'pages.publish'], 'vergleich' => [$typ->manageCapability(), $typ->editCapability()]];
$felder = [null, 'title', 'text', 'custom', 'custom:presse', 'unbekannt'];
$sprachen = [null, 'de', 'en', 'fr', '', '*'];
$paare = $erlaubt = 0;
$gruende = $abweichung = $teilweise = [];
for ($runde = 0; $runde < 300; $runde++) {
    Bereich::leeren();
    $rolle = $eins(['editor', 'author', 'redaktion']);
    $vor = $eins(array_keys($tabellen));
    for ($anzahl = $zufall->getInt(0, 4); $anzahl > 0; $anzahl--) {
        Bereich::regel([
            'role' => $zufall->getInt(0, 5) === 0 ? 'andere' : $rolle,
            'content_type' => $eins([$vor, $vor, ...array_keys($tabellen)]),
            'category_mode' => $eins(['all', 'selected', 'selected', 'selected', 'selected', 'kaputt']),
            'include_children' => $zufall->getInt(0, 1),
            'include_uncategorized' => $zufall->getInt(0, 1),
            'own_only' => $eins([0, 0, 1, 2]),
            'actions' => $eins([...array_fill(0, 8, implode(',', $teil(Bereich::ALLE))), 'edit', 'create', 'view', '', 'quatsch', 'view, edit ,publish']),
            'locales_json' => $eins([...array_fill(0, 12, null), '[]', '["de"]', '["de","fr"]', '["en"]', '{"de":1}', '[1]', '"de"', '{']),
            'fields_json' => $eins([...array_fill(0, 12, null), '[]', '["title"]', '["title","text"]', '["custom"]', '["custom:presse"]', 'kaputt', 'null']),
        ], array_filter($teil($kategorien), static fn (): bool => $zufall->getInt(0, 2) === 0));
    }
    foreach ($tabellen as $art => $tabelle) {
        $haben = $teil($rechte[$art]);
        $konto = $zufall->getInt(0, 3);
        $wer = $zufall->getInt(0, 40) === 0 ? RightsActor::system() : RightsActor::forRole($zufall->getInt(0, 30) === 0 ? 'admin' : $rolle, $konto, static fn (string $recht): bool => in_array($recht, $haben, true));
        [$aktion, $sprache, $feld] = [$eins([...Bereich::ALLE, 'unbekannt']), $eins($sprachen), $eins($felder)];
        $umfang = RightsScope::forType($wer, $aktion, $art, 'x', $sprache, $feld);
        $drin = array_map(intval(...), $db->get_col("SELECT x.id FROM cms_{$tabelle} x WHERE {$umfang->sql}", $umfang->params));
        $zeilen = $db->get_results("SELECT * FROM cms_{$tabelle}" . ($art === 'vergleich' ? ' WHERE content_type_id = ' . $typ->id : ''));
        $hier = 0;
        foreach ($zeilen as $zeile) {
            $antwort = ContentRights::decide($wer, $aktion, RightsSubject::ofRow($art, $zeile), $sprache, $feld);
            $paare++;
            $hier += (int) $antwort->allowed;
            $gruende[$antwort->reason] = ($gruende[$antwort->reason] ?? 0) + 1;
            if ($antwort->allowed !== in_array((int) $zeile->id, $drin, true)) {
                $abweichung[] = [$runde, $art, $aktion, $sprache, $feld, (int) $zeile->id, $zeile->category_id ?? null, $antwort->reason, $umfang->sql];
            }
        }
        if (count($drin) !== $hier || ($umfang->isEmpty() && $drin !== []) || ($umfang->isUnrestricted() && count($drin) !== count($zeilen))) {
            $abweichung[] = [$runde, $art, 'Anzahl', count($drin), $hier, $umfang->sql];
        }
        if ($umfang->isEmpty() === ContentRights::allowsAny($wer, $aktion, $art, $sprache, $feld)) {
            $abweichung[] = [$runde, $art, 'allowsAny'];
        }
        $erlaubt += $hier;
        if ($hier > 0 && $hier < count($zeilen)) {
            $teilweise[$art] = ($teilweise[$art] ?? 0) + 1;
        }
    }
}
Bereich::leeren();
Bereich::antworte(['paare' => $paare, 'erlaubt' => $erlaubt, 'gruende' => $gruende, 'teilweise' => $teilweise, 'abweichung' => array_slice($abweichung, 0, 5)]);
