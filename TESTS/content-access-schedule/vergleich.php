<?php
/**
 * T462-23: Für dieselben Inhalte sagen ContentAccess::decideRows(), fullTextSql(), listSql() und „Deine Inhalte“ an jedem Tag von 0 bis 60
 * dasselbe. Zufällige Zeitangaben (auch leer), Regeln mit mehreren Bedingungen, geerbte Regeln, Mitgliedschaften mit bekanntem, künftigem
 * und fehlendem Beginn, fester Startwert. Der Merker ist auch einmal aus: Dann darf die Bedingung nur weniger liefern als das Urteil.
 *
 * Die Uhr bleibt stehen, der Beginn der Mitgliedschaften wandert. Die Datenbank sieht so dieselben Tage wie im Lauf der Zeit.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/content-access/helfer.php';

use CMS\Database;
use CMS\Services\Access\AccessDecision;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Publication;
use CMS\Services\Content\Types\ContentTypeRepository;

[$konten, $pakete, $gruppen] = $argumente;
$zufall = new Random\Randomizer(new Random\Engine\Mt19937(20270103));
$eins = static fn (array $liste): mixed => $liste[$zufall->getInt(0, count($liste) - 1)];
$db = Database::instance();
$typ = ContentTypeRepository::getInstance()->byKey('rezept') ?? throw new LogicException('Inhaltstyp fehlt');
$tabellen = ['post' => 'posts', 'page' => 'pages', 'rezept' => 'content_entries'];
$vor = static fn (int $tage): string => date('Y-m-d', strtotime(date('Y-m-d') . ' 12:00:00 -' . $tage . ' days'));
$paare = $offen = $gesperrt = 0;
$gruende = $abweichung = [];
for ($tag = 0; $tag <= 60; $tag++) {
    Zugriff::leeren();
    $regeln = [];
    foreach ([[['plan', $pakete[0]]], [['plan', $pakete[0]], ['group', $gruppen[0]]], [['group', $gruppen[0]], ['group', $gruppen[1]]], [['logged_in', '']], [['role', 'editor'], ['plan', $pakete[1]]], [['plan', '*']]] as $bedingungen) {
        $regeln[] = Zugriff::regel($bedingungen);
    }
    $ober = Zugriff::kategorie('Oben', 0, $eins($regeln));
    $unter = Zugriff::kategorie('Unten', $ober);
    foreach ($tabellen as $name => $tabelle) {
        for ($n = 0; $n < 14; $n++) {
            Zugriff::inhalt([
                'title' => $eins(['Titel', 'Titel', 'Titel', '']), 'status' => $eins(['published', 'published', 'published', 'private']), 'author_id' => $eins([1, 1, ...$konten]), 'access_rule_id' => $eins([null, null, 0, 777777, ...$regeln, ...$regeln]),
                'access_after_days' => $eins([null, null, 0, 1, 7, 30, 31, $tag, $tag + 1, max(0, $tag - 1), 3650]), 'access_for_days' => $eins([null, null, 1, 2, 7, 30, $tag + 1, max(1, $tag), 3650]),
            ] + ($tabelle === 'content_entries' ? ['content_type_id' => $typ->id] : ['category_id' => $eins([$ober, $unter, $unter, null])]), $tabelle);
        }
    }
    foreach ($konten as $nummer => $konto) {
        $db->execute('UPDATE cms_users SET created_at = ? WHERE id = ?', [$vor($tag + $eins([0, 0, 1, 5])) . ' ' . $eins(['00:00:00', '23:59:59', '12:30:00']), $konto]);
        foreach ($pakete as $paket) {
            if ($zufall->getInt(0, 2) > 0) {
                Zugriff::abo($konto, $paket, ['start_date' => '2020-01-01 10:00:00', 'access_since' => $vor($eins([$tag, $tag, $tag + 1, $tag - 1, $zufall->getInt(0, 60), -3])) . ' ' . $eins(['00:00:00', '23:59:59'])]);
            }
        }
        foreach ($gruppen as $gruppe) {
            if ($zufall->getInt(0, 2) > 0) {
                Zugriff::einfuegen('user_group_members', ['user_id' => $konto, 'group_id' => $gruppe, 'joined_at' => $eins([$vor($tag) . ' 23:59:59', $vor($zufall->getInt(0, 60)) . ' 00:00:00', null])]);
            }
        }
    }
    $mitMerker = $tag % 20 !== 19;
    Zugriff::merker();
    if (!$mitMerker) {
        $db->execute('DELETE FROM cms_settings WHERE option_name = ?', [RuleFlags::SCHEDULES]);
    }
    foreach ([0, ...$konten] as $konto) {
        Zugriff::frisch();
        Zugriff::als($konto);
        foreach ($tabellen as $name => $tabelle) {
            $zeilen = array_map(static fn (object $zeile): array => (array) $zeile, $db->get_results("SELECT * FROM cms_{$tabelle}"));
            $menge = static fn (string $bedingung): array => array_flip(array_map(intval(...), $db->get_col("SELECT x.id FROM cms_{$tabelle} x WHERE {$bedingung}")));
            $lesbar = $menge(ContentAccess::fullTextSql('x', $name));
            $liste = $menge(ContentAccess::listSql('x', $name));
            [$jetzt, $bald] = array_map(static fn (?array $wert): array => $wert === null ? [] : $menge($wert['where']), [ContentAccess::memberSql('x', $name, false), $spaeter = ContentAccess::memberSql('x', $name, true)]);
            $warten = $spaeter === null ? [] : array_column($db->get_results("SELECT x.id, {$spaeter['days']} AS tage FROM cms_{$tabelle} x WHERE {$spaeter['where']}"), 'tage', 'id');
            foreach (ContentAccess::decideRows($zeilen, $name) as $nummer => $urteil) {
                $id = (int) $zeilen[$nummer]['id'];
                $paare++;
                $urteil->isFull() ? $offen++ : $gesperrt++;
                $gruende[$urteil->reason] = true;
                $bedingung = $urteil->reason === AccessDecision::CONDITION;
                $fehler = match (true) {
                    !$mitMerker => isset($lesbar[$id]) && !$urteil->isFull() ? 'ohne Merker zu viel' : null,
                    isset($lesbar[$id]) !== $urteil->isFull() => 'text',
                    Publication::isPublic($zeilen[$nummer]) && !isset($liste[$id]) => 'Teaser fehlt in der Liste',
                    !Publication::isPublic($zeilen[$nummer]) && isset($liste[$id]) && !$urteil->isFull() => 'Verborgenes in der Liste',
                    isset($jetzt[$id]) && (!$urteil->isFull() || isset($bald[$id])) => 'Deine Inhalte: jetzt frei',
                    $bedingung && !isset($jetzt[$id]) => 'Deine Inhalte: fehlt',
                    $urteil->reason === AccessDecision::SCHEDULED && ($urteil->opensAt !== '') !== isset($bald[$id]) => 'Deine Inhalte: demnächst',
                    $urteil->reason === AccessDecision::SCHEDULED && isset($bald[$id]) && $vor(-(int) $warten[$id]) !== $urteil->opensAt => 'Datum der Freigabe',
                    default => null,
                };
                if ($fehler !== null && count($abweichung) < 5) {
                    $abweichung[] = [$fehler, $tag, $name, $konto, $urteil, array_diff_key($zeilen[$nummer], ['content' => 1, 'content_en' => 1]), $warten[$id] ?? null, ContentAccess::fullTextSql('x', $name)];
                }
            }
        }
    }
}
ksort($gruende);
Zugriff::antworte(['paare' => $paare, 'offen' => $offen, 'gesperrt' => $gesperrt, 'gruende' => array_keys($gruende), 'abweichung' => $abweichung]);
