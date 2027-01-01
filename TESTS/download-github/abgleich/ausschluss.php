<?php
/** Von dir ausgeschlossene Ziele beim Umbenennen, zu lange Pfade und Aktionen während eines Laufs (T453-41, -46, -61). */

declare(strict_types=1);

// ── Umbenannt: Der Ausschluss zieht mit um ──
$l = new Lauf('anna/ausschluss');
$dateien = ['a/x' => '1', 'b/x' => '2', 'c/x' => '3', 'rest/x' => 'bleibt', 'd.zip' => 'vier'];
$l->commit($dateien);
$q = $l->verbinden('', ['new_entries' => 'draft', 'extensions' => 'zip']);
$e = $l->anlegen($q, ['a', 'c', 'rest', 'd.zip']);
foreach (['a', 'd.zip'] as $pfad) {
    $l->downloads->trash($e[$pfad], 1);
    $l->downloads->deletePermanently($e[$pfad], 1);
}
$nummern = array_column($l->quellen->items($q), 'id', 'path');
$l->ziele->ignore($q, [$nummern['b']]);
$l->ziele->detach($q, [$nummern['c']], 1);
$l->lauf($q);
// Inhalt ändert sich vor dem Umbenennen: Es zählt der Stand des letzten Laufs, nicht der beim Löschen.
$l->commit(['a/x' => '1 neu'] + $dateien, '2027-03-01T06:00:00Z');
Lauf::gleich([], Lauf::arten($l->lauf($q)), 'geänderter Inhalt eines Ausschlusses: nichts zu melden');
$l->commit(['a2/x' => '1 neu', 'b2/x' => '2', 'c2/x' => '3', 'rest/x' => 'bleibt', 'd2.zip' => 'vier'], '2027-03-02T10:00:00Z');
$bericht = $l->lauf($q);
$zustaende = $l->zustaende($q);
ksort($zustaende);
Lauf::gleich(['a2' => 'removed', 'b2' => 'ignored', 'c2' => 'detached', 'd2.zip' => 'removed', 'rest' => 'linked'], $zustaende, 'umbenannt: „von dir entfernt“, „nicht mehr melden“ und „Abgleich beendet“ ziehen mit um');
Lauf::gleich([4, 0, 0], [$bericht['counts']['moved'] ?? 0, $bericht['counts']['created'] ?? 0, $bericht['counts']['new'] ?? 0], 'nichts entsteht neu');
Lauf::gleich('https://github.com/anna/ausschluss/tree/main/c', $l->voll($e['c'])['versions'][0]['external_url'], 'beendeter Abgleich: Der Download selbst bleibt unverändert');
Lauf::gleich([], Lauf::arten($l->lauf($q)), 'der nächste Lauf meldet nichts');
$l->commit(['a3/x' => '1 neu', 'b2/x' => '2', 'c2/x' => '3', 'rest/x' => 'bleibt', 'd2.zip' => 'vier'], '2027-03-02T11:00:00Z');
$l->lauf($q);
Lauf::gleich('removed', $l->zustaende($q)['a3'] ?? '', 'auch beim zweiten Umbenennen');

// ── Im Zweifel melden ──
$l->commit(['a4/x' => 'ganz anders', 'b2/x' => '2', 'c2/x' => '3', 'rest/x' => 'bleibt', 'd2.zip' => 'vier', 'e.zip' => 'fünf'], '2027-03-03T10:00:00Z');
$bericht = $l->lauf($q);
Lauf::gleich([['new'], ['created'], 'new'], [Lauf::arten($bericht, 'a4'), Lauf::arten($bericht, 'e.zip'), $l->zustaende($q)['a4'] ?? ''], 'umbenannt und geändert: nur gemeldet; eine andere Art entsteht wie gewohnt');
$l->commit(['a4/x' => 'ganz anders', 'b2/x' => '2', 'c2/x' => '3', 'rest/x' => 'bleibt', 'd2.zip' => 'vier', 'e.zip' => 'fünf', 'f/x' => '6'], '2027-03-04T10:00:00Z');
Lauf::gleich(['created'], Lauf::arten($l->lauf($q), 'f'), 'ein verschwundener Ausschluss hält spätere neue Ordner nicht auf');
$l->commit(['a3/x' => 'zurück', 'a4/x' => 'ganz anders', 'b2/x' => '2', 'c2/x' => '3', 'rest/x' => 'bleibt', 'd2.zip' => 'vier', 'e.zip' => 'fünf', 'f/x' => '6'], '2027-03-05T10:00:00Z');
Lauf::gleich([[], 'removed', ''], [Lauf::arten($l->lauf($q), 'a3'), $l->zustaende($q)['a3'], array_column($l->quellen->items($q), 'missing_since', 'path')['a3']], 'taucht der alte Name wieder auf, gilt der Ausschluss weiter');

$l = new Lauf('anna/zwilling');
$l->commit(['a/x' => '1', 'rest/x' => 'bleibt']);
$q = $l->verbinden('', ['new_entries' => 'draft']);
$e = $l->anlegen($q, ['a', 'rest']);
$l->downloads->trash($e['a'], 1);
$l->downloads->deletePermanently($e['a'], 1);
$l->commit(['a1/x' => '1', 'a2/x' => '1', 'rest/x' => 'bleibt'], '2027-03-02T10:00:00Z');
$bericht = $l->lauf($q);
Lauf::gleich([['new'], ['new'], 0], [Lauf::arten($bericht, 'a1'), Lauf::arten($bericht, 'a2'), $bericht['counts']['created'] ?? 0], 'zwei gleiche Ordner statt eines gelöschten: nur gemeldet');

// ── Pfade über 1000 Zeichen ──
$tief = implode('/', array_fill(0, 3, str_repeat('t', 250)));
$lang = $tief . '/' . str_repeat('l', 255);
$kurz = $tief . '/kurz';
$l = new Lauf('anna/tief');
$l->commit([$lang . '/x' => '1', $kurz . '/x' => '2']);
$q = $l->verbinden('/tree/main/' . $tief, ['new_entries' => 'draft']);
Lauf::gleich([$kurz => 'seen'], $l->zustaende($q), 'zu langer Pfad wird nicht gekürzt gemerkt');
Lauf::gleich([[false, 'too_long'], 0], [array_values(array_intersect_key(array_column($l->planer->browse($q)['entries'], null, 'path')[$lang], ['selectable' => 1, 'reason' => 1])), $l->planer->select($q, [$lang])], 'in der Auswahl nicht wählbar, mit Grund');
$l->commit([$lang . '/x' => '1', $kurz . '/x' => '2', $lang . '2/x' => '3'] , '2027-03-02T10:00:00Z');
Lauf::gleich(['success', []], array_values(array_intersect_key($l->lauf($q), ['result' => 1, 'details' => 1])), 'und im Bericht kein Fehler und keine Meldung bei jedem Lauf');
$zu = $tief . '/' . str_repeat('u', 251);
$l->commit([$zu . '/x' => '1'], '2027-03-02T11:00:00Z');
Lauf::gleich(['link_too_long', 'link_too_long'], [Lauf::grund(fn () => $l->verbinden('/tree/main/' . $zu)), Lauf::grund(fn () => $l->dienst->update($q, ['sub_path' => $zu], 1))], 'als verbundener Ordner abgelehnt');

// ── „Nicht mehr melden“ und „Wieder anbieten“ während eines Laufs ──
$l = new Lauf('anna/waehrend');
$l->commit(['a/x' => '1', 'b/x' => '2']);
$q = $l->verbinden();
$nummern = array_column($l->quellen->items($q), 'id', 'path');
$l->ziele->ignore($q, [$nummern['b']]);
$l->commit(['neu/x' => '3', 'b/x' => '2'], '2027-03-02T10:00:00Z');
$marke = ABSPATH . 'private/laeuft-ausschluss';
$neben = $l->daneben("\$lauf->hub->antworte('~/git/trees/~', static function (): ?array { touch(" . var_export($marke, true) . "); usleep(1500000); return null; }); echo \$lauf->lauf({$q})['result'];");
for ($i = 0; $i < 100 && !is_file($marke); $i++) {
    usleep(50000);
}
$vorher = $l->zustaende($q);
Lauf::gleich(['busy', 'busy'], [Lauf::grund(fn () => $l->ziele->ignore($q, [$nummern['a']])), Lauf::grund(fn () => $l->ziele->offerAgain($q, [$nummern['b']]))], 'während eines Laufs: erst danach möglich');
Lauf::gleich($vorher, $l->zustaende($q), 'und nichts geändert');
Lauf::gleich('success', Lauf::ende($neben), 'der Lauf endet normal');
Lauf::gleich([1, 'new'], [$l->ziele->offerAgain($q, [$nummern['b']]), $l->zustaende($q)['b']], 'danach klappt es');
Lauf::fertig();
