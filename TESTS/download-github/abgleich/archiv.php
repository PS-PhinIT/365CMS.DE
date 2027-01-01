<?php
/** Fehlende Einträge, Papierkorb, Überschneidungen, gelöschte Verbindungen und Kategorien (T453-21, -43 bis -47). */

declare(strict_types=1);

/** @return array<string, string> Ordner n1 bis n<Zahl> mit eigenem Inhalt */
$ordner = static function (int $zahl): array {
    $dateien = [];
    for ($i = 1; $i <= $zahl; $i++) {
        $dateien['n' . $i . '/x'] = 'Inhalt ' . $i;
    }

    return $dateien;
};
$namen = static fn (int $zahl): array => array_map(static fn (int $i): string => 'n' . $i, range(1, $zahl));
$ohne = static fn (array $dateien, array $weg): array => array_diff_key($dateien, array_flip(array_map(static fn (string $name): string => $name . '/x', $weg)));

// ── T453-43 ──
$lauf = new Lauf('anna/fehlt');
$alle = $ordner(4);
$lauf->commit($alle);
$quelle = $lauf->verbinden();
$eintraege = $lauf->anlegen($quelle, $namen(4));
$archiviert = [];
Lauf::hoere('cms_download_source_entry_archived', $archiviert);
$lauf->commit($ohne($alle, ['n1']), '2027-03-02T10:00:00Z');
Lauf::gleich(['missing'], Lauf::arten($lauf->lauf($quelle), 'n1'), 'T453-43: fehlt zum ersten Mal');
$lauf->stunden(11);
$lauf->lauf($quelle);
Lauf::gleich('published', $lauf->status($eintraege['n1']), 'nach 11 Stunden noch da');
$lauf->stunden(2);
$bericht = $lauf->lauf($quelle);
Lauf::gleich(['archived', ['archived'], 1], [$lauf->status($eintraege['n1']), Lauf::arten($bericht, 'n1'), count($archiviert)], 'nach 13 Stunden archiviert, mit Hook');
$lauf->lauf($quelle);
Lauf::gleich([$eintraege['n1'], $quelle], $archiviert[0], 'Hook nennt Eintrag und Verbindung, nur einmal');
$lauf->commit($alle, '2027-03-03T10:00:00Z');
Lauf::gleich(['restored', 'published'], [Lauf::arten($lauf->lauf($quelle), 'n1')[0], $lauf->status($eintraege['n1'])], 'gleicher Inhalt: alter Status zurück');

foreach (['geändert' => [20, 'neuer Inhalt'], 'nach 31 Tagen' => [31 * 24, 'Inhalt 1']] as $fall => [$stunden, $inhalt]) {
    $lauf->commit($ohne($alle, ['n1']), '2027-03-04T10:00:00Z');
    $lauf->lauf($quelle);
    $lauf->stunden(13);
    $lauf->lauf($quelle);
    $lauf->stunden($stunden);
    $lauf->commit(['n1/x' => $inhalt] + $alle, '2027-03-05T10:00:00Z');
    $bericht = $lauf->lauf($quelle);
    Lauf::gleich([['back'], 'archived'], [Lauf::arten($bericht, 'n1'), $lauf->status($eintraege['n1'])], 'T453-43: ' . $fall . ' wieder da, nur gemeldet');
    $item = $lauf->quellen->itemByDownload($eintraege['n1']);
    Lauf::gleich(1, $lauf->ziele->republish($quelle, [$item['id']], 1), 'wieder veröffentlichen');
    Lauf::gleich(['published', 'linked'], [$lauf->status($eintraege['n1']), $lauf->zustaende($quelle)['n1']], 'von Hand zurück');
    $alle = ['n1/x' => $inhalt] + $alle;
    $lauf->lauf($quelle);
    Lauf::gleich('linked', $lauf->zustaende($quelle)['n1'], 'und wieder im Abgleich');
}

// Nach einem fehlerhaften Abruf wird nichts archiviert
$lauf->commit($ohne($alle, ['n2']), '2027-03-06T10:00:00Z');
$lauf->lauf($quelle);
$lauf->stunden(13);
$lauf->commit($ohne($alle, ['n2', 'n3']), '2027-03-07T10:00:00Z');
$lauf->hub->antworte('~git/trees~', ['status' => 502]);
Lauf::gleich(['server', 'published'], [$lauf->lauf($quelle)['result'], $lauf->status($eintraege['n2'])], 'S454-10: gestörter Baum archiviert nichts');
$lauf->hub->normal();
$lauf->hub->baumgrenze = 2;
Lauf::gleich(['tree_incomplete', 'published', 'error'], [$lauf->lauf($quelle)['result'], $lauf->status($eintraege['n2']), $lauf->quellen->find($quelle)['status']], 'S454-10: unvollständiger Baum archiviert nichts');
$lauf->hub->baumgrenze = 100000;
$lauf->lauf($quelle);
Lauf::gleich(['archived', 'published'], [$lauf->status($eintraege['n2']), $lauf->status($eintraege['n3'])], 'jeder Eintrag zählt für sich');

// ── T453-45 ──
$item = $lauf->quellen->itemByDownload($eintraege['n2']);
$lauf->ziele->republish($quelle, [$item['id']], 1);
$lauf->stunden(48);
$lauf->lauf($quelle);
Lauf::gleich('published', $lauf->status($eintraege['n2']), 'T453-45: trotz fehlendem Ziel wieder veröffentlicht, bleibt');
$lauf->downloads->setStatus([$eintraege['n3']], 'published', 1);
$lauf->lauf($quelle);
$lauf->stunden(24);
$lauf->lauf($quelle);
Lauf::gleich('published', $lauf->status($eintraege['n3']), 'auch wenn du den Status über die Liste änderst');
$lauf->commit($alle, '2027-03-09T10:00:00Z');
$lauf->lauf($quelle);
$lauf->downloads->setStatus([$eintraege['n4']], 'archived', 1);
$lauf->downloads->trash($eintraege['n3'], 1);
$lauf->commit(['n4/x' => 'neu', 'n3/x' => 'neu3'] + $alle, '2027-03-10T10:00:00Z');
$lauf->lauf($quelle);
Lauf::gleich(['archived', 'trash', 'n3'], [$lauf->status($eintraege['n4']), $lauf->status($eintraege['n3']), array_search($eintraege['n3'], $lauf->eintraege($quelle), true)], 'selbst archiviert und im Papierkorb: bleibt so');
$lauf->downloads->restore($eintraege['n3'], 1);
$lauf->lauf($quelle);
Lauf::gleich('2027-03-10', $lauf->aktuell($eintraege['n3']), 'nach dem Wiederherstellen läuft der Abgleich weiter');
$lauf->downloads->trash($eintraege['n3'], 1);
$lauf->downloads->deletePermanently($eintraege['n3'], 1);
$lauf->dienst->update($quelle, ['new_entries' => 'draft'], 1);
$bericht = $lauf->lauf($quelle);
Lauf::gleich(['removed', []], [$lauf->zustaende($quelle)['n3'], Lauf::arten($bericht, 'n3')], 'endgültig gelöscht kehrt nicht zurück');

// ── T453-44 ──
foreach ([[20, 4, 'success'], [20, 5, 'question'], [30, 5, 'success'], [30, 7, 'question'], [1, 1, 'success'], [2, 2, 'question']] as [$zahl, $fehlend, $soll]) {
    $l = new Lauf('anna/schwelle' . $zahl . '-' . $fehlend);
    $inhalt = $ordner($zahl) + ['rest/x' => 'bleibt'];
    $l->commit($inhalt);
    $q = $l->verbinden();
    $l->anlegen($q, $namen($zahl));
    $l->commit($ohne($inhalt, $namen($fehlend)), '2027-03-02T10:00:00Z');
    $l->lauf($q);
    $l->stunden(13);
    $bericht = $l->lauf($q);
    Lauf::gleich([$soll, $soll === 'success' ? $fehlend : 0], [$bericht['result'], $bericht['counts']['archived'] ?? 0], "T453-44: {$fehlend} von {$zahl} fehlen");
}
Lauf::gleich('2 Einträge fehlen auf GitHub. Bitte prüfe die Adresse, bevor du sie archivierst.', $bericht['message'], 'Meldung zur Rückfrage');
Lauf::gleich(['downloads.source_question:' . $q], Lauf::alarme('downloads.source_question:' . $q), 'Alarm: wartet auf Antwort');
Lauf::gleich([2, 'active', []], [$l->ziele->archiveMissing($q, null, 1), $l->quellen->find($q)['status'], Lauf::alarme('downloads.source_question:' . $q)], '„Jetzt archivieren“ beantwortet die Rückfrage und hebt den Alarm auf');

$l = new Lauf('anna/unterordner');
$l->commit(['tools/a/x' => '1', 'tools/b/x' => '2', 'rest/x' => '3']);
$q = $l->verbinden('/tree/main/tools');
$e = $l->anlegen($q, ['tools/a', 'tools/b']);
$l->commit(['werkzeug/a/x' => '1', 'werkzeug/b/x' => '2', 'rest/x' => '3'], '2027-03-02T10:00:00Z');
$l->lauf($q);
$l->stunden(13);
$bericht = $l->lauf($q);
Lauf::gleich(['question', 'path_missing', 'published'], [$bericht['result'], $l->quellen->find($q)['status_reason'], $l->status($e['tools/a'])], 'T453-44: Unterordner weg, nichts still archiviert');
$l->dienst->update($q, ['sub_path' => 'werkzeug'], 1);
$bericht = $l->lauf($q);
Lauf::gleich(['success', 2, ['werkzeug/a' => $e['tools/a'], 'werkzeug/b' => $e['tools/b']]], [$bericht['result'], $bericht['counts']['moved'] ?? 0, $l->eintraege($q)], 'nach dem neuen Unterordner ziehen die Einträge um');
$l->dienst->update($q, ['sub_path' => 'rest'], 1);
$l->stunden(72);
$l->commit(['werkzeug/a/x' => '9', 'werkzeug/b/x' => '2', 'rest/x' => '3'], '2027-03-03T10:00:00Z');
$l->lauf($q);
Lauf::gleich('2027-03-03', $l->aktuell($e['tools/a']), 'Einträge außerhalb des neuen Unterordners folgen weiter');

// ── T453-46 ──
$l = new Lauf('anna/doppelt');
$l->commit(['a/x' => '1', 'b/x' => '2']);
$vorhanden = $l->downloads->save(['title' => 'Von früher', 'status' => 'published', 'license' => 'Eigene'], 0, 1)['id'];
$l->downloads->addVersion($vorhanden, ['version' => '1.0', 'external_url' => 'https://github.com/anna/doppelt/tree/main/b'], null, 1);
$q1 = $l->verbinden();
$e1 = $l->anlegen($q1, ['a']);
$q2 = $l->verbinden('', ['new_entries' => 'draft']);
$l->planer->select($q2, ['a', 'b']);
$zeilen = array_column($l->planer->preview($q2)['rows'], null, 'path');
Lauf::gleich(['skip', $e1['a'], true], [$zeilen['a']['action'], $zeilen['a']['existing']['download_id'], $zeilen['a']['existing']['force']], 'T453-46: Ziel einer anderen Verbindung, Vorgabe überspringen');
Lauf::gleich(['skip', $vorhanden], [$zeilen['b']['action'], $zeilen['b']['existing']['download_id']], 'T453-46: vorhandener Eintrag mit gleichem Link');
$l->planer->change($q2, ['b' => ['action' => 'connect']]);
Lauf::gleich(['b' => $vorhanden], $l->anlegen($q2, []), 'verbunden statt doppelt angelegt');
$l->lauf($q2);
$voll = $l->voll($vorhanden);
Lauf::gleich(['Von früher', 'Eigene', '1.0', ['windows']], [$voll['title'], $voll['license'], $voll['versions'][0]['version'], array_column($voll['tags'], 'slug')], 'gefüllte Felder bleiben, leere kommen von GitHub');
$l->commit(['a/x' => '1', 'b/x' => '2', 'c/x' => '3'], '2027-03-02T10:00:00Z');
$l->dienst->update($q1, ['new_entries' => 'draft'], 1);
Lauf::gleich(['created'], Lauf::arten($l->lauf($q1), 'c'), 'erste Verbindung legt an');
Lauf::gleich(['exists'], Lauf::arten($l->lauf($q2), 'c'), 'T453-46: die zweite legt keinen zweiten Eintrag an');
Lauf::gleich('download_taken', Lauf::grund(fn () => $l->ziele->connect($q2, 'folder', 'c', $l->eintraege($q1)['c'], 1)), 'Eintrag einer anderen Verbindung bleibt dort');
Lauf::gleich(0, $l->ziele->detach($q2, [$l->quellen->itemByDownload($e1['a'])['id']], 1), 'S454-13: fremde Nummer ohne Wirkung');

// ── T453-47 ──
$kategorie = (int) $l->quellen->find($q1)['category_id'];
$geloescht = [];
Lauf::hoere('cms_download_category_deleted', $geloescht);
$l->downloads->deleteCategory($kategorie);
$stand = $l->quellen->find($q1);
Lauf::gleich([1, 'paused', 'category', null], [count($geloescht), $stand['status'], $stand['status_reason'], $stand['category_id']], 'T453-47: Kategorie gelöscht, Verbindung pausiert');
Lauf::gleich(['published', 'paused', 'category_missing'], [$l->status($e1['a']), Lauf::grund(fn () => $l->lauf($q1)), Lauf::grund(fn () => $l->dienst->resume($q1, 1))], 'Einträge bleiben, kein Lauf ohne Kategorie');
$neue = $l->kategorie();
$l->dienst->update($q1, ['category_id' => $neue], 1);
$l->dienst->resume($q1, 1);
Lauf::gleich('success', $l->lauf($q1)['result'], 'mit neuer Kategorie geht es weiter');
$l->downloads->save(['summary' => 'Meine Worte'], $e1['a'], 1);
$l->dienst->delete($q1, 1);
Lauf::gleich(['published', 'detached', null], [$l->status($e1['a']), $l->quellen->itemByDownload($e1['a'])['state'], $l->quellen->itemByDownload($e1['a'])['source_id']], 'Verbindung gelöscht, Eintrag bleibt');
$q3 = $l->verbinden('', [], $neue);
$l->planer->select($q3, ['a', 'c']);
$l->planer->change($q3, ['a' => ['action' => 'connect'], 'c' => ['action' => 'connect']]);
$e3 = $l->anlegen($q3, []);
Lauf::gleich($e1['a'], $e3['a'] ?? 0, 'T453-47: neue Verbindung übernimmt ohne Doppel');
$l->stunden(96);
$l->commit(['a/x' => '11', 'b/x' => '2', 'c/x' => '3'], '2027-03-04T10:00:00Z');
$l->lauf($q3);
Lauf::gleich(['2027-03-04', 'Meine Worte'], [$l->aktuell($e1['a']), $l->voll($e1['a'])['summary']], 'Abgleich läuft weiter, eigene Änderung gemerkt');

// ── T453-21 ──
$datei = CMS\Services\PrivateStorageService::getInstance()->path(CMS\Services\Downloads\Github\GithubTreeCache::AREA) . $q3 . '.json.gz';
$l->hub->repo($l->repo, ['private' => true, 'visibility' => 'private']);
$bericht = $l->lauf($q3);
Lauf::gleich(['not_found', 'error', 'published', false], [$bericht['result'], $l->quellen->find($q3)['status'], $l->status($e1['a']), is_file($datei)], 'T453-21, S454-04: privat gestellt, Verbindung hält an, Zwischenspeicher weg');
Lauf::gleich('not_found', Lauf::grund(fn () => $l->planer->browse($q3)), 'kein Inhalt mehr zu sehen');
$l->lauf($q3);
Lauf::gleich([], Lauf::alarme('downloads.source_unreachable:' . $q3), 'zwei Fehler: noch kein Alarm');
$l->lauf($q3);
Lauf::gleich(['downloads.source_unreachable:' . $q3], Lauf::alarme('downloads.source_unreachable:' . $q3), 'drei Fehler: Alarm');
$l->hub->repo($l->repo, ['private' => false, 'visibility' => 'public']);
Lauf::gleich(['success', [], 0], [$l->lauf($q3)['result'], Lauf::alarme('downloads.source_unreachable:' . $q3), $l->quellen->find($q3)['error_count']], 'der nächste gute Lauf entwarnt');
// S454-03: alter Name gehört jetzt einem fremden Repository
$l->hub->loeschen($l->repo);
$l->hub->repo($l->repo, ['id' => 999999999]);
$l->commit(['a/x' => 'fremd']);
Lauf::gleich(['foreign', '2027-03-04'], [$l->lauf($q3)['result'], $l->aktuell($e1['a'])], 'S454-03: fremdes Repository unter dem alten Namen ändert nichts');

// Repository umbenannt
$l = new Lauf('anna/alt');
$l->commit(['a/x' => '1']);
$q = $l->verbinden();
$e = $l->anlegen($q, ['a']);
$l->hub->umbenennen('anna/alt', 'berta/neu');
Lauf::gleich(['success', 'berta/neu', 'https://github.com/berta/neu/tree/main/a'], [$l->lauf($q)['result'], $l->quellen->find($q)['name'], $l->voll($e['a'])['versions'][0]['external_url']], 'Repository umbenannt: Name und Links ziehen um');
Lauf::gleich(['name' => 'berta/neu', 'kind' => 'folder', 'path' => 'a', 'stand' => '2027-03-01'], array_intersect_key($l->quellen->origins([$e['a']])[$e['a']], ['name' => 1, 'kind' => 1, 'path' => 1, 'stand' => 1]), 'Herkunft für die Website');
// ── Antworten, denen der Abgleich nicht glauben darf ──
$l = new Lauf('anna/baumfehler');
$l->commit(['a/x' => '1', 'b/x' => '2']);
$q = $l->verbinden();
$e = $l->anlegen($q, ['a', 'b']);
$l->commit(['a/x' => '1', 'b/x' => '2', 'c/x' => '3'], '2027-03-01T06:00:00Z');
foreach (['leer' => static fn (string $adresse): string => basename((string) parse_url($adresse, PHP_URL_PATH)), 'fremd' => static fn (string $adresse): string => str_repeat('a', 40)] as $art => $sha) {
    $l->hub->antworte('~/git/trees/~', static fn (string $adresse): array => ['body' => json_encode(['sha' => $sha($adresse), 'tree' => $art === 'leer' ? [] : [['path' => 'z', 'mode' => '040000', 'type' => 'tree', 'sha' => str_repeat('b', 40)]], 'truncated' => false])]);
    $ergebnis = [$l->lauf($q)['result']];
    $l->stunden(13);
    $ergebnis[] = $l->lauf($q)['result'];
    Lauf::gleich(['invalid_response', 'invalid_response', ['published', 'published'], ''], [...$ergebnis, array_values(array_map($l->status(...), $e)), $l->quellen->itemByDownload($e['a'])['missing_since']], "S454-02: Baum {$art}: nichts fehlt, nichts wird archiviert");
    $l->hub->normal();
}
Lauf::gleich('success', $l->lauf($q)['result'], 'danach läuft der Abgleich wieder');

// Abbruch mitten im Wechsel des Hauptbranches, danach ist der alte wieder Hauptbranch
$l = new Lauf('anna/branchabbruch');
$dateien = ['a/x' => '1', 'b/x' => '2'];
$l->commit($dateien);
$q = $l->verbinden();
$e = $l->anlegen($q, ['a', 'b']);
$l->hub->commit('anna/branchabbruch', 'neu', $dateien + ['c/x' => '3'], '2027-03-01T06:00:00Z');
$l->hub->repo('anna/branchabbruch', ['default_branch' => 'neu']);
$neben = $l->daneben(<<<PHP
    final class AbbruchBeimWechsel extends PDOStatement
    {
        protected function __construct() {}

        public function execute(?array \$params = null): bool
        {
            if (str_contains(\$this->queryString, 'ref_name = ?')) {
                posix_kill(getmypid(), 9);
            }

            return parent::execute(\$params);
        }
    }
    \$lauf->db->getPdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AbbruchBeimWechsel::class, []]);
    \$lauf->lauf({$q});
    echo 'nicht abgebrochen';
    PHP);
Lauf::gleich('', Lauf::ende($neben), 'Prozess im Branchwechsel abgebrochen');
$l->hub->repo('anna/branchabbruch', ['default_branch' => 'main']);
$bericht = $l->lauf($q);
Lauf::gleich(['success', [], $e], [$bericht['result'], Lauf::arten($bericht), $l->eintraege($q)], 'Zuordnungen und Branch der Verbindung wechseln nur gemeinsam');

// Privat gestellt, bemerkt beim Anlegen statt im Lauf
foreach (['Anlage' => static function (Lauf $l, int $q): void {
    $l->planer->step($q, $l->planer->start($q, 1)['id'], 1);
}, 'Prüfen' => static fn (Lauf $l, int $q): string => Lauf::grund(static fn () => $l->dienst->check($q)), 'Ändern' => static fn (Lauf $l, int $q): string => Lauf::grund(static fn () => $l->dienst->update($q, ['branch' => 'anders'], 1))] as $weg => $bemerkt) {
    $l = new Lauf('anna/geheim' . strlen($weg));
    $l->commit(['geheim/x' => '1']);
    $q = $l->verbinden();
    $l->planer->select($q, ['geheim']);
    $l->hub->repo($l->repo, ['private' => true, 'visibility' => 'private']);
    $bemerkt($l, $q);
    Lauf::gleich('not_found', Lauf::grund(fn () => $l->planer->browse($q)), "S454-04: privat, bemerkt beim Weg {$weg}: Auswahl zeigt den Inhalt nicht mehr");
}

// Erst Releases, nach dem Löschen der Verbindung als Repository verbunden
$l = new Lauf('anna/artwechsel');
$l->commit(['x' => '1']);
$l->hub->release('anna/artwechsel', 'v1.0');
$q = $l->verbinden('', ['kind' => 'project', 'target' => 'release']);
$id = $l->anlegen($q, [''])[''];
$l->dienst->delete($q, 1);
$q = $l->verbinden('', ['kind' => 'project']);
$l->ziele->connect($q, 'repository', '', $id, 1);
$bericht = $l->lauf($q);
Lauf::gleich([true, ['kept'], 'https://github.com/anna/artwechsel/releases/tag/v1.0'], [$l->ziele->entry($l->voll($id))['versions'][(int) $l->versionen($id)['1.0']['id']]['external_url'] ?? null, Lauf::arten($bericht), $l->versionen($id)['1.0']['external_url']], 'Art gewechselt: Link bleibt und gilt sichtbar als eigener');
$l->ziele->follow($id, 'external_url', (int) $l->versionen($id)['1.0']['id']);
$l->lauf($q);
Lauf::gleich('https://github.com/anna/artwechsel', $l->versionen($id)['1.0']['external_url'], 'auf Wunsch folgt der Link wieder GitHub');
Lauf::fertig();
