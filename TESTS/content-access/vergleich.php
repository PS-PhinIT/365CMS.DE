<?php
/**
 * T461-67: Für dieselben Inhalte sagen ContentAccess::decide() und fullTextSql() dasselbe, und listSql() nimmt genau die verborgenen Inhalte
 * mit Regel dazu, die decide() öffnet. Zufällige Regeln (auch ohne Bedingung, unbekannte, fehlende), Bäume, Vorgaben, Bereiche und
 * Personen mit festem Startwert.
 */

declare(strict_types=1);

require_once __DIR__ . '/helfer.php';

use CMS\Database;
use CMS\Services\Access\AccessDecision;
use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Content\Publication;
use CMS\Services\Content\Types\ContentTypeRepository;

[$konten, $pakete, $gruppen] = $argumente;
$zufall = new Random\Randomizer(new Random\Engine\Mt19937(20270102));
$eins = static fn (array $liste): mixed => $liste[$zufall->getInt(0, count($liste) - 1)];
$db = Database::instance();
$typ = ContentTypeRepository::getInstance()->byKey('rezept') ?? throw new LogicException('Inhaltstyp fehlt');
$tabellen = ['post' => 'posts', 'page' => 'pages', 'rezept' => 'content_entries', 'content_entry' => 'content_entries'];
$arten = [['logged_in', ''], ['role', 'editor'], ['role', 'member'], ['role', 'author'], ['group', $gruppen[0]], ['group', $gruppen[1]], ['plan', $pakete[0]], ['plan', $pakete[1]], ['plan', '*'], ['mond', 'x'], ['plan', 'abc']];
$paare = $offen = $gesperrt = $verborgen = 0;
$abweichung = [];
$zustaende = [];
for ($runde = 0; $runde < 60; $runde++) {
    Zugriff::leeren();
    $regeln = [];
    for ($n = $zufall->getInt(1, 5); $n > 0; $n--) {
        $bedingungen = [];
        for ($m = $zufall->getInt(0, 2); $m > 0; $m--) {
            [$art, $wert] = $eins($arten);
            $bedingungen[$art . $wert] = [$art, $wert];
        }
        $regeln[] = Zugriff::regel(array_values($bedingungen));
    }
    $angaben = [null, null, 0, 777777, ...$regeln];
    $kategorien = [];
    for ($n = 0; $n < 8; $n++) {
        $kategorien[] = Zugriff::kategorie('K' . $n, $n > 1 && $zufall->getInt(0, 2) > 0 ? $eins($kategorien) : 0, $eins($angaben));
    }
    $db->execute('UPDATE cms_post_categories SET parent_id = ? WHERE id = ?', [$kategorien[7], $kategorien[6]]);
    $db->execute('UPDATE cms_post_categories SET parent_id = ? WHERE id = ?', [$kategorien[6], $kategorien[7]]);
    foreach ([...array_keys(AccessRuleRepository::DEFAULT_OPTIONS), 'rezept'] as $name) {
        AccessRuleRepository::getInstance()->setTypeDefault($name, $eins([null, 0, ...$regeln]), 1);
    }
    foreach ($tabellen as $name => $tabelle) {
        for ($n = 0; $name !== 'content_entry' && $n < 10; $n++) {
            Zugriff::inhalt([
                'status' => $eins(['published', 'published', 'private', 'draft']),
                'author_id' => $eins([1, ...$konten]),
                'access_rule_id' => $eins($angaben),
                'published_at' => $eins(['2026-01-01 10:00:00', null, '2099-01-01 10:00:00']),
            ] + ($tabelle === 'content_entries' ? ['content_type_id' => $eins([$typ->id, $typ->id, 888888])] : ['category_id' => $eins([...$kategorien, null, 0, 999999])])
              + ($tabelle === 'pages' && $n === 0 ? ['slug' => 'kontakt'] : []), $tabelle);
        }
    }
    $db->execute("UPDATE cms_settings SET option_value = ? WHERE option_name = 'imprint_page_id'", [(string) ($db->get_var('SELECT MAX(id) FROM cms_pages') ?? 0)]);
    if ($zufall->getInt(0, 1) === 1) {
        $bereich = Zugriff::einfuegen('role_content_rules', ['role' => 'editor', 'content_type' => $eins(['post', 'page']), 'name' => 'B', 'category_mode' => 'selected', 'include_children' => 1, 'own_only' => $zufall->getInt(0, 1),
            'actions' => 'view,edit', 'created_at' => '2027-01-01 10:00:00', 'updated_at' => '2027-01-01 10:00:00']);
        Zugriff::einfuegen('role_content_rule_categories', ['rule_id' => $bereich, 'category_id' => $eins($kategorien)]);
    }
    Zugriff::merker();
    foreach ([0, 1, ...$konten] as $konto) {
        Zugriff::als($konto);
        foreach ($tabellen as $name => $tabelle) {
            $zeilen = array_map(static fn (object $zeile): array => (array) $zeile, $db->get_results("SELECT * FROM cms_{$tabelle}" . ($name === 'rezept' ? " WHERE content_type_id = {$typ->id}" : '')));
            $nur = $name === 'rezept' ? " AND x.content_type_id = {$typ->id}" : '';
            $lesbar = array_flip(array_map(intval(...), $db->get_col("SELECT x.id FROM cms_{$tabelle} x WHERE " . ContentAccess::fullTextSql('x', $name) . $nur)));
            $liste = array_flip(array_map(intval(...), $db->get_col("SELECT x.id FROM cms_{$tabelle} x WHERE " . ContentAccess::listSql('x', $name) . $nur)));
            $schmal = array_map(static fn (array $zeile): array => ['id' => $zeile['id'], 'title' => $zeile['title']], $zeilen);
            $nachgelesen = ContentAccess::decideRows($schmal, $name);
            foreach (ContentAccess::decideRows($zeilen, $name) as $nummer => $urteil) {
                $zeile = $zeilen[$nummer];
                $paare++;
                $urteil->isFull() ? $offen++ : $gesperrt++;
                $zustaende[$urteil->state] = ($zustaende[$urteil->state] ?? 0) + 1;
                $soll = Publication::isPublic($zeile) || ($konto > 0 && $zeile['status'] === 'private' && Publication::isReached($zeile['published_at']) && $urteil->isFull() && $urteil->reason !== AccessDecision::NO_RULE
                    && $db->get_var("SELECT id FROM cms_{$tabelle} x WHERE id = ? AND COALESCE(" . AccessRuleRepository::getInstance()->effectiveSql('x', $name, [], true) . ', 0) = 0', [$zeile['id']]) !== null);
                $verborgen += $soll && $zeile['status'] === 'private' ? 1 : 0;
                $fehler = match (true) {
                    isset($lesbar[(int) $zeile['id']]) !== $urteil->isFull() => 'text',
                    isset($liste[(int) $zeile['id']]) !== $soll => 'liste',
                    $nachgelesen[$nummer]->state !== $urteil->state => 'nachgelesen',
                    default => null,
                };
                if ($fehler !== null && count($abweichung) < 5) {
                    $abweichung[] = [$fehler, $name, $konto, $urteil, array_diff_key($zeile, ['content' => 1, 'content_en' => 1]), ContentAccess::fullTextSql('x', $name)];
                }
            }
        }
    }
}
ksort($zustaende);
Zugriff::antworte(['paare' => $paare, 'offen' => $offen, 'gesperrt' => $gesperrt, 'verborgen' => $verborgen, 'zustaende' => array_keys($zustaende), 'abweichung' => $abweichung]);
