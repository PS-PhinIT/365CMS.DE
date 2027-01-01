<?php
/** Sammlung verbinden, anlegen und abgleichen (T453-25, -26, -33, -40, -41, -42, -49, -60). */

declare(strict_types=1);

use CMS\Services\Downloads\DownloadService;
use CMS\Services\Downloads\Github\GithubTreeCache;

$basis = [
    'README.md' => "# Werkzeuge\n\nAlles für den Alltag.",
    'alpha/README.md' => "# Alpha\n\nAlpha räumt alte Dateien auf.", 'alpha/a.ps1' => 'a',
    'beta/README.md' => "# Beta\n\nBeta prüft Zertifikate.", 'beta/b.ps1' => 'b',
    'gamma/g.ps1' => 'g', 'paket.zip' => 'zipinhalt', 'notiz.txt' => 'n', 'verweis' => ['link' => 'alpha'],
];

// ── Verbinden und anlegen ──
$lauf = new Lauf();
$lauf->commit($basis, '2027-02-28T23:30:00Z');
$verbunden = [];
Lauf::hoere('cms_download_source_connected', $verbunden);
$kategorie = $lauf->kategorie();
$quelle = $lauf->verbinden('', ['extensions' => 'zip, .ZIP'], $kategorie);
Lauf::gleich($quelle, $verbunden[0][0] ?? 0, 'Hook cms_download_source_connected');
Lauf::gleich(['alpha' => 'seen', 'beta' => 'seen', 'gamma' => 'seen', 'paket.zip' => 'seen'], $lauf->zustaende($quelle), 'Bestand beim Verbinden vermerkt, Dateien nur mit gewählter Endung');
Lauf::gleich('duplicate', Lauf::grund(fn () => $lauf->verbinden('', [], $kategorie)), 'T453-46: dieselbe Adresse nur einmal je Kategorie');

$inhalt = $lauf->planer->browse($quelle);
Lauf::gleich(['alpha', 'beta', 'gamma', 'notiz.txt', 'paket.zip', 'README.md', 'verweis'], array_column($inhalt['entries'], 'name'), 'Inhalt: Ordner zuerst');
Lauf::gleich('link', array_column($inhalt['entries'], 'reason', 'name')['verweis'], 'Symbolischer Link nicht wählbar, mit Grund');
Lauf::gleich(['README.md', 'README.md', 'README.md'], array_column($lauf->planer->browse($quelle, '', 'readme')['entries'], 'name'), 'Suche im ganzen Ordner');
Lauf::gleich(0, $lauf->planer->select($quelle, ['../etc', 'gibtsnicht', 'verweis']), 'S454-13: fremde und nicht wählbare Pfade zählen nicht');
Lauf::gleich('path_missing', Lauf::grund(fn () => $lauf->planer->browse($quelle, 'alpha/../..')), 'S454-13: fremder Ordner');

$lauf->planer->select($quelle, ['alpha', 'beta', 'gamma']);
$lauf->planer->select($quelle, ['paket.zip']);
$vorschau = $lauf->planer->preview($quelle);
Lauf::gleich([4, 'draft', 'MIT'], [$vorschau['total'], $vorschau['status'], $vorschau['license']], 'Vorschau: Auswahl bleibt über mehrere Aufrufe');
Lauf::gleich('https://github.com/anna/werkzeuge/tree/main/alpha', $vorschau['rows'][0]['url'], 'Vorschau nennt den Link');
Lauf::gleich('2027-03-01', $vorschau['rows'][0]['version'], 'Version ist der Stand in der Zeitzone der Website');
$lauf->planer->change($quelle, ['alpha' => ['title' => 'Mein Alpha', 'slug' => 'mein-alpha'], 'fremd' => ['title' => 'x']]);

$gespeichert = [];
$angelegt = [];
Lauf::hoere('cms_after_download_save', $gespeichert);
Lauf::hoere('cms_download_source_entry_created', $angelegt);
$eintraege = $lauf->anlegen($quelle, []);
Lauf::gleich(['alpha', 'beta', 'gamma', 'paket.zip'], array_keys($eintraege), 'vier Einträge angelegt');
Lauf::gleich(4, count($angelegt), 'Hook cms_download_source_entry_created je Eintrag');
Lauf::wahr($gespeichert !== [] && !in_array('', array_map(static fn (array $aufruf): string => (string) (DownloadService::getInstance()->repository()->currentVersion((int) $aufruf[0])['external_url'] ?? ''), $gespeichert), true), 'T453-33: Speicher-Hooks erst, wenn die Version steht');
$alpha = $lauf->voll($eintraege['alpha']);
Lauf::gleich(['Mein Alpha', 'mein-alpha', 'published', 'Alpha räumt alte Dateien auf.', 'MIT', $kategorie], [$alpha['title'], $alpha['slug'], $alpha['status'], $alpha['summary'], $alpha['license'], (int) $alpha['category_id']], 'Felder des Eintrags');
Lauf::gleich(['windows'], array_column($alpha['tags'], 'slug'), 'Themen als Schlagwörter');
Lauf::gleich('', $lauf->voll($eintraege['paket.zip'])['summary'], 'Datei ohne Kurztext');
Lauf::gleich('https://github.com/anna/werkzeuge/blob/main/paket.zip', $lauf->versionen($eintraege['paket.zip'])['2027-03-01']['external_url'], 'Datei: Ansicht auf GitHub');

// ── T453-25: zweiter Lauf ohne Änderung ──
$spalten = fn (): array => $lauf->db->get_results("SELECT id, updated_at, summary FROM {$lauf->db->getPrefix()}downloads_items ORDER BY id");
$lauf->db->execute("UPDATE {$lauf->db->getPrefix()}downloads_items SET updated_at = '2020-01-01 00:00:00'");
$vorher = $spalten();
$lauf->hub->adressen();
$gespeichert = [];
$bericht = $lauf->lauf($quelle);
Lauf::gleich('success', $bericht['result'], 'Lauf ohne Änderung');
Lauf::gleich([], array_values(array_filter($lauf->hub->adressen(), static fn (string $adresse): bool => str_contains($adresse, 'git/trees') || str_contains($adresse, 'raw.'))), 'T453-25: kein Baum, keine README geladen');
Lauf::gleich(2, $bericht['requests'], 'zwei Abfragen: Repository und Branch');
Lauf::wahr($vorher == $spalten() && $gespeichert === [] && $bericht['details'] === [], 'T453-25: updated_at unverändert, kein Hook, leerer Bericht');

// ── T453-49 und fortgeschriebener Stand ──
$neu = ['alpha/README.md' => "# Alpha\n\nAlpha räumt jetzt gründlich auf."] + $basis;
$lauf->commit($neu, '2027-03-02T10:00:00Z');
$lauf->stunden(48);
$bericht = $lauf->lauf($quelle);
Lauf::gleich(['updated'], Lauf::arten($bericht), 'nur der geänderte Ordner wird geschrieben');
Lauf::gleich(['2027-03-02'], array_keys($lauf->versionen($eintraege['alpha'])), 'dieselbe Version trägt den neuen Stand');
Lauf::gleich('Alpha räumt jetzt gründlich auf.', $lauf->voll($eintraege['alpha'])['summary'], 'Kurztext folgt der README');
$alt = $lauf->downloads->resolveVersion($lauf->voll($eintraege['alpha']), '2027-03-01');
Lauf::gleich('2027-03-02', $alt['version'] ?? null, 'T453-49: alter Stand führt zum heutigen');
Lauf::gleich(null, $lauf->downloads->resolveVersion($lauf->voll($eintraege['alpha']), '9.9'), 'andere unbekannte Nummern bleiben unbekannt');
Lauf::gleich(1, count($lauf->quellen->movingVersions([$eintraege['alpha']])), 'Version als fortgeschrieben gemeldet');
Lauf::gleich(['2020-01-01 00:00:00'], array_values(array_unique(array_map(static fn (object $zeile): string => $zeile->updated_at, array_filter($spalten(), static fn (object $zeile): bool => (int) $zeile->id !== $eintraege['alpha'])))), 'andere Einträge nicht angefasst');
foreach (['1970-01-01T00:00:00Z' => '1970', '2099-01-01T00:00:00Z' => '2099'] as $datum => $jahr) {
    $lauf->stunden(24);
    $lauf->commit(['gamma/g.ps1' => 'g' . $jahr] + $neu, $datum);
    $lauf->lauf($quelle);
    Lauf::gleich(date('Y-m-d', (int) $lauf->zeit), $lauf->aktuell($eintraege['gamma']), 'T453-49: Commit-Datum ' . $jahr . ' zählt nicht, der Lauf gilt');
}
$neu = ['gamma/g.ps1' => 'g2099'] + $neu;

// ── T453-40: eigene Änderungen ──
$id = $eintraege['beta'];
$beta = $lauf->voll($id);
$version = (int) $beta['versions'][0]['id'];
Lauf::wahr($lauf->downloads->save(['summary' => '', 'license' => 'Eigene Lizenz', 'tags' => ['Eigenes']], $id, 1)['success'], 'eigene Werte gespeichert');
Lauf::wahr($lauf->downloads->updateVersion($version, ['version' => 'Mai', 'changelog' => 'Von mir'], 1)['success'], 'eigene Nummer gespeichert');
$lauf->hub->repo($lauf->repo, ['license' => 'GPL-3.0', 'topics' => ['linux']]);
$neu = ['beta/README.md' => "# Beta\n\nBeta kann mehr.", 'beta/b.ps1' => 'b2'] + $neu;
$lauf->stunden(24);
$lauf->commit($neu, '2027-03-05T10:00:00Z');
$bericht = $lauf->lauf($quelle);
$beta = $lauf->voll($id);
Lauf::gleich(['', 'Eigene Lizenz', ['eigenes'], 'Mai', 'Von mir'], [$beta['summary'], $beta['license'], array_column($beta['tags'], 'slug'), $beta['versions'][0]['version'], $beta['versions'][0]['changelog']], 'T453-40: geändert und geleert bleibt');
Lauf::gleich('2027-03-05', $beta['versions'][0]['release_date'], 'nicht geänderte Felder folgen trotzdem');
Lauf::gleich(['GPL-3.0', ['linux']], [$lauf->voll($eintraege['alpha'])['license'], array_column($lauf->voll($eintraege['alpha'])['tags'], 'slug')], 'Lizenz und Themen der übrigen Einträge folgen');
Lauf::gleich(['summary' => true, 'license' => true, 'tags' => true], $lauf->ziele->entry($beta)['own'], 'Editor: von dir geändert');
foreach (['summary', 'license', 'tags'] as $feld) {
    Lauf::wahr($lauf->ziele->follow($id, $feld), 'wieder von GitHub übernehmen: ' . $feld);
}
$lauf->ziele->follow($id, 'version', $version);
$lauf->lauf($quelle);
$beta = $lauf->voll($id);
Lauf::gleich(['Beta kann mehr.', 'GPL-3.0', ['linux'], '2027-03-05'], [$beta['summary'], $beta['license'], array_column($beta['tags'], 'slug'), $beta['versions'][0]['version']], 'T453-40: danach folgt alles wieder GitHub');
Lauf::gleich('Mein Alpha', $lauf->voll($eintraege['alpha'])['title'], 'Titel nie angefasst');

// Eigene Version mit der Nummer des Stands
$lauf->downloads->addVersion($eintraege['alpha'], ['version' => '2027-03-06', 'external_url' => 'https://github.com/anna/eigenes', 'make_current' => 0], null, 1);
$neu = ['alpha/a.ps1' => 'a3'] + $neu;
$lauf->stunden(24);
$lauf->commit($neu, '2027-03-06T10:00:00Z');
$lauf->lauf($quelle);
Lauf::gleich(['2027-03-06-2', '2027-03-06'], array_keys($lauf->versionen($eintraege['alpha'])), 'Stand gleich einer eigenen Version: -2');

// ── T453-41: Umbenennen ──
$umbenannt = $neu;
unset($umbenannt['gamma/g.ps1'], $umbenannt['alpha/README.md'], $umbenannt['alpha/a.ps1']);
$umbenannt += ['delta/g.ps1' => 'g2099', 'alpha2/README.md' => $neu['alpha/README.md'], 'alpha2/a.ps1' => 'geändert'];
$lauf->stunden(24);
$lauf->commit($umbenannt, '2027-03-07T10:00:00Z');
$bericht = $lauf->lauf($quelle);
Lauf::gleich(['moved', 'updated'], Lauf::arten($bericht, 'delta'), 'T453-41: gleicher Inhalt zieht um');
Lauf::gleich('https://github.com/anna/werkzeuge/tree/main/delta', array_values($lauf->versionen($eintraege['gamma']))[0]['external_url'], 'Link zieht mit um');
Lauf::gleich('2027-03-05', $lauf->aktuell($eintraege['gamma']), 'Stand bleibt beim Umzug');
Lauf::gleich(['new'], Lauf::arten($bericht, 'alpha2'), 'umbenannt und geändert: nur gemeldet');
Lauf::gleich(['missing'], Lauf::arten($bericht, 'alpha'), 'der alte Ordner fehlt');
$lauf->ziele->connect($quelle, 'folder', 'alpha2', $eintraege['alpha'], 1);
$lauf->lauf($quelle);
Lauf::gleich(['https://github.com/anna/werkzeuge/tree/main/alpha2', 'linked'], [array_values($lauf->versionen($eintraege['alpha']))[0]['external_url'], $lauf->zustaende($quelle)['alpha2']], 'T453-41: später von Hand verbunden');
Lauf::wahr(!isset($lauf->zustaende($quelle)['alpha']), 'altes Ziel vergessen');

// Zwei gleiche Inhalte: mehrdeutig
$lauf2 = new Lauf('anna/zwillinge');
$lauf2->commit(['a/x' => 'gleich', 'b/x' => 'gleich', 'c/x' => 'anders']);
$q2 = $lauf2->verbinden('', ['new_entries' => 'draft']);
$e2 = $lauf2->anlegen($q2, ['a', 'b', 'c']);
$lauf2->commit(['a1/x' => 'gleich', 'b1/x' => 'gleich', 'c/x' => 'anders'], '2027-03-02T10:00:00Z');
$bericht = $lauf2->lauf($q2);
Lauf::gleich([0, 2, 2, 0], [$bericht['counts']['moved'] ?? 0, $bericht['counts']['missing'] ?? 0, $bericht['counts']['new'] ?? 0, $bericht['counts']['created'] ?? 0], 'T453-41: mehrdeutig zieht nichts um, und solange etwas fehlt, entsteht nichts');

// Automatisch angelegter Eintrag kommt beim Verbinden in den Papierkorb
$lauf3 = new Lauf('anna/spaet');
$lauf3->commit(['a/x' => '1', 'b/x' => '2', 'c/x' => '3']);
$q3 = $lauf3->verbinden('', ['new_entries' => 'draft']);
$e3 = $lauf3->anlegen($q3, ['a', 'b', 'c']);
$lauf3->commit(['a/x' => '1', 'b/x' => '2', 'c/x' => '3', 'd/x' => '4'], '2027-03-02T10:00:00Z');
$bericht = $lauf3->lauf($q3);
$e3neu = $lauf3->eintraege($q3);
Lauf::gleich(['created', 'draft'], [Lauf::arten($bericht, 'd')[0] ?? '', $lauf3->status($e3neu['d'])], 'neuer Ordner als Entwurf');
$lauf3->commit(['b/x' => '2', 'c/x' => '3', 'd/x' => '4'], '2027-03-03T10:00:00Z');
$lauf3->lauf($q3);
$lauf3->ziele->connect($q3, 'folder', 'd', $e3['a'], 1);
Lauf::gleich(['trash', $e3['a']], [$lauf3->status($e3neu['d']), $lauf3->eintraege($q3)['d']], 'T453-41: automatischer Eintrag im Papierkorb, der alte übernimmt das Ziel');
Lauf::gleich('download_taken', Lauf::grund(fn () => $lauf3->ziele->connect($q3, 'folder', 'b', $e3['a'], 1)), 'ein Eintrag mit vorhandenem Ziel wechselt nicht');
$eigen = $lauf3->downloads->save(['title' => 'Eigener'], 0, 1)['id'];
Lauf::gleich('target_taken', Lauf::grund(fn () => $lauf3->ziele->connect($q3, 'folder', 'b', $eigen, 1)), 'ein von dir angelegter Eintrag gibt sein Ziel nicht ab');

// ── T453-42: Branch und Endungen ──
$lauf->hub->commit($lauf->repo, 'stabil', ['beta/b.ps1' => 'anders', 'neu1/x' => '1', 'neu2/x' => '2'] + $umbenannt, '2027-03-08T10:00:00Z');
$lauf->quellen->insertTargets($quelle, $lauf->quellen->find($quelle)['repo_id'], $lauf->repo, 'main', [['kind' => 'folder', 'path' => 'neu1', 'sha' => str_repeat('a', 40)]], 'new');
$lauf->ziele->ignore($quelle, [$lauf->quellen->itemByTarget($quelle, $lauf->quellen::targetHash($lauf->quellen->find($quelle)['repo_id'], 'main', 'folder', 'neu1'))['id']]);
$lauf->downloads->trash($eintraege['paket.zip'], 1);
$lauf->downloads->deletePermanently($eintraege['paket.zip'], 1);
$lauf->dienst->update($quelle, ['new_entries' => 'draft'], 1);
$lauf->hub->repo($lauf->repo, ['default_branch' => 'stabil']);
$lauf->stunden(24);
$bericht = $lauf->lauf($quelle);
Lauf::gleich('success', $bericht['result'], 'Hauptbranch gewechselt');
Lauf::gleich(['branch', 'seen'], [Lauf::arten($bericht)[0], Lauf::arten($bericht, 'neu2')[0] ?? ''], 'T453-42: Bestand nur gemeldet, nichts angelegt');
Lauf::gleich('https://github.com/anna/werkzeuge/tree/stabil/beta', array_values($lauf->versionen($eintraege['beta']))[0]['external_url'], 'Links folgen dem Branch');
Lauf::gleich(['ignored', 'removed'], [$lauf->zustaende($quelle)['neu1'], $lauf->zustaende($quelle)['paket.zip']], '„nicht mehr melden“ und „von dir entfernt“ gelten weiter');
$lauf->dienst->update($quelle, ['extensions' => ['txt', 'zip']], 1);
$bericht = $lauf->lauf($quelle);
Lauf::gleich(['seen'], Lauf::arten($bericht, 'notiz.txt'), 'neue Endung: Bestand gemeldet');
Lauf::gleich([], Lauf::arten($bericht, 'paket.zip'), 'gelöschter Eintrag kehrt nicht zurück');
Lauf::gleich(1, $lauf->ziele->offerAgain($quelle, [array_column($lauf->quellen->items($quelle), 'id', 'path')['paket.zip']]), 'wieder anbieten');
Lauf::gleich('new', $lauf->zustaende($quelle)['paket.zip'], 'danach gilt das Ziel als neu');

$lauf->hub->commit($lauf->repo, 'zweig', $umbenannt, '2027-03-09T10:00:00Z');
$lauf->dienst->update($quelle, ['branch' => 'zweig'], 1);
Lauf::gleich('success', $lauf->lauf($quelle)['result'], 'eigener Branch gewählt');
$lauf->hub->branchLoeschen($lauf->repo, 'zweig');
$vorher = $spalten();
$bericht = $lauf->lauf($quelle);
Lauf::gleich(['question', 'question', 'branch_missing'], [$bericht['result'], $lauf->quellen->find($quelle)['status'], $lauf->quellen->find($quelle)['status_reason']], 'T453-42: gewählter Branch gelöscht, Verbindung fragt');
Lauf::wahr($vorher == $spalten(), 'Einträge unverändert');
$lauf->dienst->update($quelle, ['branch' => ''], 1);
Lauf::gleich(['active', 'success'], [$lauf->quellen->find($quelle)['status'], $lauf->lauf($quelle)['result']], 'mit neuem Branch geht es weiter');

// ── T453-26: Abbruch nach dem Baum, Zwischenspeicher ──
$lauf4 = new Lauf('anna/abbruch');
$dateien = ['a/README.md' => 'A eins', 'b/README.md' => 'B eins'];
$lauf4->commit($dateien);
$q4 = $lauf4->verbinden();
$e4 = $lauf4->anlegen($q4, ['a', 'b']);
$lauf4->commit(['a/README.md' => 'A zwei', 'b/README.md' => 'B zwei'], '2027-03-02T10:00:00Z');
$lauf4->hub->antworte('~/b/README~', ['status' => 500], 1);
$bericht = $lauf4->lauf($q4);
Lauf::gleich('success', $bericht['result'], 'README nicht ladbar: Lauf geht weiter');
Lauf::gleich(['updated', 'error'], [Lauf::arten($bericht, 'a')[0] ?? '', Lauf::arten($bericht, 'b')[0] ?? ''], 'Fehler steht im Bericht');
$lauf4->hub->normal();
$lauf4->lauf($q4);
Lauf::gleich('B zwei', $lauf4->voll($e4['b'])['summary'], 'der nächste Lauf holt die README nach');
$lauf4->commit(['a/README.md' => 'A drei', 'b/README.md' => 'B drei'], '2027-03-03T10:00:00Z');
$stand = $lauf4->quellen->find($q4)['tree_sha'];
$lauf4->hub->antworte('~/a/README~', function () use ($lauf4): ?array {
    $lauf4->zeit += 29;

    return null;
}, 1);
$bericht = $lauf4->lauf($q4);
Lauf::gleich(['partial', $stand], [$bericht['result'], $lauf4->quellen->find($q4)['tree_sha']], 'T453-26: Zeit um, der alte Stand gilt weiter');
$lauf4->hub->normal();
$bericht = $lauf4->lauf($q4);
Lauf::gleich(['success', 'A drei', 'B drei'], [$bericht['result'], $lauf4->voll($e4['a'])['summary'], $lauf4->voll($e4['b'])['summary']], 'T453-26: Rest nachgeholt');
$datei = CMS\Services\PrivateStorageService::getInstance()->path(GithubTreeCache::AREA) . $q4 . '.json.gz';
foreach (['beschädigt' => static fn () => file_put_contents($datei, 'kaputt'), 'fehlt' => static fn () => unlink($datei)] as $fall => $stoeren) {
    $stoeren();
    $lauf4->hub->adressen();
    $bericht = $lauf4->lauf($q4);
    Lauf::gleich([1, [], true], [count(array_filter($lauf4->hub->adressen(), static fn (string $adresse): bool => str_contains($adresse, 'git/trees'))), $bericht['details'], is_file($datei)], 'T453-26: Zwischenspeicher ' . $fall . ', Baum neu geladen');
}
Lauf::fertig();
