<?php
/** Editor, gleichzeitige Prozesse, Abbrüche, Veröffentlichen, Grenzen und Cron (T453-33, -48, -60, -61; S454-06, -09, -14 bis -16). */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Downloads\DownloadService;
use CMS\Services\Downloads\Github\{GithubException, SourceSync};

$p = CMS\Database::instance()->getPrefix();

// ── T453-48: Abgleich, während der Editor offen ist ──
$lauf = new Lauf('anna/editor');
$lauf->commit(['a/README.md' => 'Erster Text']);
$quelle = $lauf->verbinden();
$id = $lauf->anlegen($quelle, ['a'])['a'];
$offen = $lauf->voll($id);
$stand = $lauf->downloads->syncState($offen);
$formular = ['title' => $offen['title'], 'summary' => $offen['summary'], 'license' => $offen['license'], 'tags' => 'windows', 'status' => $offen['status'], DownloadService::OPENED => $stand['item']];
$lauf->stunden(48);
$lauf->hub->repo('anna/editor', ['topics' => ['linux']]);
$lauf->commit(['a/README.md' => 'Zweiter Text'], '2027-03-02T10:00:00Z');
$lauf->lauf($quelle);
Lauf::wahr($lauf->downloads->save(['title' => 'Neuer Titel'] + $formular, $id, 1)['success'], 'nur den Titel geändert');
$voll = $lauf->voll($id);
Lauf::gleich(['Neuer Titel', 'Zweiter Text', ['linux']], [$voll['title'], $voll['summary'], array_column($voll['tags'], 'slug')], 'T453-48: der Abgleich geht nicht verloren');
Lauf::gleich(['summary' => false, 'license' => false, 'tags' => false], $lauf->ziele->entry($voll)['own'], 'nur der Titel gilt als geändert');
$antwort = $lauf->downloads->save(['title' => 'Noch einer', 'summary' => 'Mein Text'] + $formular, $id, 1);
Lauf::gleich([false, ['summary'], 'Mein Text', 'Zweiter Text'], [$antwort['success'], array_keys($antwort['conflicts'] ?? []), $antwort['conflicts']['summary']['yours'] ?? '', $antwort['conflicts']['summary']['current'] ?? ''], 'T453-48: dasselbe Feld, beide Werte kommen zurück');
Lauf::gleich('Neuer Titel', $lauf->voll($id)['title'], 'und nichts ist gespeichert');
$antwort = $lauf->downloads->save(['summary' => 'Mein Text', DownloadService::OPENED => ['summary' => $antwort['conflicts']['summary']['current_hash']] + $stand['item']] + $formular, $id, 1);
Lauf::gleich([true, 'Mein Text'], [$antwort['success'], $lauf->voll($id)['summary']], 'mit der neuen Prüfsumme gilt deine Fassung');
$version = (int) $offen['versions'][0]['id'];
$antwort = $lauf->downloads->updateVersion($version, ['version' => '2027-03-01', 'release_date' => '2027-03-01', 'changelog' => 'Notiz', DownloadService::OPENED => $stand['versions'][$version]], 1);
Lauf::gleich([true, '2027-03-02', 'Notiz'], [$antwort['success'], $lauf->aktuell($id), $lauf->versionen($id)['2027-03-02']['changelog'] ?? ''], 'Version: unveränderte Nummer überschreibt den neuen Stand nicht');
$antwort = $lauf->downloads->updateVersion($version, ['version' => '1.0', DownloadService::OPENED => $stand['versions'][$version]], 1);
Lauf::gleich([false, ['version']], [$antwort['success'], array_keys($antwort['conflicts'] ?? [])], 'Version: dieselbe Nummer von beiden geändert');

// Archiviert bleibt archiviert
$lauf->commit(['b/x' => '1'], '2027-03-03T10:00:00Z');
$offen = $lauf->downloads->syncState($lauf->voll($id));
$lauf->lauf($quelle);
$lauf->stunden(13);
$lauf->lauf($quelle);
Lauf::wahr($lauf->downloads->save(['title' => 'Titel drei', 'status' => 'published', DownloadService::OPENED => $offen['item']], $id, 1)['success'], 'Titel gespeichert, während der Abgleich archiviert hat');
Lauf::gleich(['archived', 'Titel drei'], [$lauf->status($id), $lauf->voll($id)['title']], 'T453-48: archiviert bleibt archiviert');

// Nicht verbundene Downloads wie bisher
$frei = $lauf->downloads->save(['title' => 'Frei', 'summary' => 'eins'], 0, 1)['id'];
Lauf::gleich([true, 'zwei', null], [$lauf->downloads->save(['summary' => 'zwei', DownloadService::OPENED => ['summary' => hash('sha256', 'alt')]], $frei, 1)['success'], $lauf->voll($frei)['summary'], $lauf->downloads->syncState($lauf->voll($frei))], 'nicht verbunden: speichern wie bisher');

// ── Speichern zwischen Lesen und Schreiben des Abgleichs, mit zwei Prozessen ──
$lauf = new Lauf('anna/zugleich');
$lauf->commit(['a/README.md' => 'Alt']);
$quelle = $lauf->verbinden();
$id = $lauf->anlegen($quelle, ['a'])['a'];
$lauf->commit(['a/README.md' => 'Neu von GitHub'], '2027-03-01T06:00:00Z');
$neben = $lauf->downloads->transactional(function () use ($lauf, $quelle, $id): array {
    $lauf->quellen->lockEntry($id);
    $neben = $lauf->daneben("\$b = \$lauf->lauf({$quelle}); echo \$b['result'], ' ', implode(',', Lauf::arten(\$b));");
    usleep(900000);
    Lauf::wahr(proc_get_status($neben[0])['running'], 'der Abgleich wartet auf die Sperre');
    $lauf->downloads->save(['summary' => 'Von mir'], $id, 1);

    return $neben;
});
Lauf::gleich('success kept', Lauf::ende($neben), 'T453-48: zweiter Prozess sieht die eigene Änderung');
Lauf::gleich('Von mir', $lauf->voll($id)['summary'], 'und überschreibt sie nicht');

// Rolle des Eintrags gelöscht
$lauf->db->execute("UPDATE {$p}downloads_items SET access_level = 'roles', access_roles = '[\"gibtsnicht\"]' WHERE id = ?", [$id]);
$lauf->commit(['a/README.md' => 'Noch neuer'], '2027-03-01T06:30:00Z');
$lauf->hub->repo('anna/zugleich', ['license' => 'GPL-3.0']);
Lauf::gleich([['updated', 'kept'], 'GPL-3.0'], [Lauf::arten($lauf->lauf($quelle)), $lauf->voll($id)['license']], 'T453-48: Abgleich läuft trotz fehlender Rolle');

// ── T453-61: Knopf und Cron zugleich ──
$neben = $lauf->daneben("\$lauf->hub->antworte('~/branches/~', static function (): ?array { touch(ABSPATH . 'private/laeuft'); usleep(1500000); return null; }); echo \$lauf->lauf({$quelle})['result'];");
for ($i = 0; $i < 100 && !is_file(ABSPATH . 'private/laeuft'); $i++) {
    usleep(50000);
}
$bericht = $lauf->lauf($quelle);
Lauf::gleich(['busy', 0], [$bericht['result'], $bericht['run_id']], 'T453-61: nur ein Lauf zugleich');
Lauf::gleich('busy', Lauf::grund(fn () => $lauf->dienst->delete($quelle, 1)), 'während eines Laufs nicht löschbar');
Lauf::gleich('success', Lauf::ende($neben), 'der erste Lauf endet normal');

// ── T453-33 ──
$lauf = new Lauf('anna/abbruch2');
$lauf->commit(['a/README.md' => 'A', 'b/README.md' => 'B']);
$quelle = $lauf->verbinden();
$gespeichert = [];
Lauf::hoere('cms_after_download_save', $gespeichert);
$zahl = fn (): int => (int) $lauf->db->get_var("SELECT COUNT(*) FROM {$p}downloads_items");
$vorher = $zahl();
$eintrag = ['kind' => 'folder', 'path' => 'a', 'sha' => str_repeat('a', 40), 'readme_sha' => '', 'basis' => '', 'title' => 'A', 'slug' => '', 'summary' => '', 'license' => '', 'tags' => ['eins'], 'version' => '???', 'release_date' => '2027-03-01', 'changelog' => '', 'url' => 'https://github.com/anna/abbruch2/tree/main/a'];
Lauf::gleich('entry', Lauf::grund(fn () => $lauf->schreiber->create($lauf->quellen->find($quelle), $eintrag, 1)), 'T453-33: Version scheitert');
Lauf::gleich([$vorher, [], 'seen'], [$zahl(), $gespeichert, $lauf->zustaende($quelle)['a']], 'kein halber Eintrag, kein Hook');

$lauf->planer->select($quelle, ['a', 'b']);
$auftrag = $lauf->planer->start($quelle, 1);
$tag = $lauf->downloads->resolveTagIds(['windows'])[0];
$pdo = $lauf->db->getPdo();
$pdo->beginTransaction();
$pdo->query("SELECT id FROM {$p}downloads_terms WHERE id = {$tag} FOR UPDATE")->fetchAll();
$neben = $lauf->daneben("\$lauf->planer->step({$quelle}, {$auftrag['id']}, 1); echo 'fertig';");
usleep(1500000);
Lauf::wahr(proc_get_status($neben[0])['running'], 'Anlage hängt mitten in der Transaktion');
proc_terminate($neben[0], 9);
Lauf::gleich('', Lauf::ende($neben), 'Prozess abgebrochen');
$pdo->rollBack();
for ($i = 0; $i < 40 && $zahl() !== $vorher; $i++) {
    usleep(100000);
}
Lauf::gleich($vorher, $zahl(), 'T453-33: Abbruch hinterlässt nichts');
$lauf->db->execute("UPDATE {$p}batch_jobs SET locked_until = NULL WHERE id = ?", [$auftrag['id']]);
$auftrag = $lauf->planer->step($quelle, $auftrag['id'], 1);
Lauf::gleich(['done', 2, 2, $vorher + 2], [$auftrag['status'], $auftrag['processed'], count($auftrag['created']), $zahl()], 'danach weiter, nichts doppelt');
Lauf::gleich(2, count($gespeichert), 'je Eintrag ein Speicher-Hook');

// Abbruch vor dem Veröffentlichen
$lauf->commit(['a/README.md' => 'A', 'b/README.md' => 'B', 'c/x' => 'C'], '2027-03-01T06:00:00Z');
$neu = $lauf->schreiber->create($lauf->quellen->find($quelle), ['path' => 'c', 'title' => 'C', 'version' => '', 'url' => 'https://github.com/anna/abbruch2/tree/main/c'] + $eintrag, 1, true);
Lauf::gleich('draft', $lauf->status($neu['id']), 'angelegt, noch nicht veröffentlicht');
$lauf->lauf($quelle);
Lauf::gleich('published', $lauf->status($neu['id']), 'T453-33: der nächste Lauf veröffentlicht');

// Nach dem Abbruch bewusst als Entwurf gespeichert
$lauf->commit(['a/README.md' => 'A', 'b/README.md' => 'B', 'c/x' => 'C', 'f/x' => 'F'], '2027-03-01T06:10:00Z');
$eigen = $lauf->schreiber->create($lauf->quellen->find($quelle), ['path' => 'f', 'title' => 'F', 'version' => '', 'url' => 'https://github.com/anna/abbruch2/tree/main/f'] + $eintrag, 1, true)['id'];
sleep(1);
$lauf->downloads->save(['title' => 'Noch nicht fertig', 'status' => 'draft'], $eigen, 1);
$lauf->lauf($quelle);
$lauf->lauf($quelle);
Lauf::gleich('draft', $lauf->status($eigen), 'T453-33: ein inzwischen selbst gespeicherter Entwurf bleibt Entwurf');
Lauf::gleich(false, $lauf->schreiber->create($lauf->quellen->find($quelle), ['path' => 'c'] + $eintrag, 1)['created'], 'zweites Anlegen desselben Ziels ohne Wirkung');

// S454-16: Filter
$filter = static fn (array $eingabe, array $kontext): array => ['summary' => '<b>Aus</b> dem Plugin', 'status' => 'published', 'category_id' => 999999] + $eingabe;
Hooks::addFilter('cms_download_source_entry_input', $filter, 10, 2);
$lauf->commit(['a/README.md' => 'A', 'b/README.md' => 'B', 'c/x' => 'C', 'd/README.md' => 'D'], '2027-03-01T06:30:00Z');
$lauf->lauf($quelle);
$d = $lauf->anlegen($quelle, ['d'], 'draft')['d'];
Hooks::removeFilter('cms_download_source_entry_input', $filter, 10);
$voll = $lauf->voll($d);
Lauf::gleich(['Aus dem Plugin', 'draft', $lauf->quellen->find($quelle)['category_id'], true], [$voll['summary'], $voll['status'], (int) $voll['category_id'], $lauf->ziele->entry($voll)['own']['summary']], 'S454-16: Filter läuft durch die Feldprüfung und zählt als eigene Änderung');

// Zieldomain nicht erlaubt
Lauf::gleich(['', 'domain'], [CMS\Services\Downloads\Github\GithubAddress::linkProblem('https://github.com/a/b', 'github.com') ?? '', CMS\Services\Downloads\Github\GithubAddress::linkProblem('https://github.com/a/b', 'example.org')], 'S454-16: Zieldomain geprüft');

// ── T453-60 ──
$lauf = new Lauf('anna/neue');
$lauf->commit(['alt/x' => '0']);
Lauf::gleich('confirm', Lauf::grund(fn () => $lauf->verbinden('', ['new_entries' => 'publish'])), 'T453-60: veröffentlichen nur mit Bestätigung');
Lauf::gleich('confirm', Lauf::grund(fn () => $lauf->verbinden('', ['sync_interval' => 'daily'])), 'T453-60, D45-84: automatischer Abgleich nur mit Bestätigung');
$quelle = $lauf->verbinden('', ['new_entries' => 'publish', 'confirmed' => 1]);
$viele = ['alt/x' => '0'];
for ($i = 1; $i <= 25; $i++) {
    $viele["neu{$i}/x"] = (string) $i;
}
$lauf->commit($viele, '2027-03-01T06:00:00Z');
$bericht = $lauf->lauf($quelle);
Lauf::gleich([20, 5, ['published']], [$bericht['counts']['created'] ?? 0, $bericht['counts']['waiting'] ?? 0, array_values(array_unique(array_map($lauf->status(...), $lauf->eintraege($quelle))))], 'T453-60: höchstens 20 je Lauf, veröffentlicht');
$lauf->db->execute("INSERT INTO {$p}users (username, email, password, display_name, role, status) VALUES ('ohnerecht', 'ohne@example.test', 'x', 'Ohne', 'member', 'active')");
$ohne = (int) $lauf->db->getPdo()->lastInsertId();
$lauf->quellen->updateSource($quelle, ['publish_confirmed_by' => $ohne]);
$bericht = $lauf->lauf($quelle);
Lauf::gleich([5, 5], [$bericht['counts']['created'] ?? 0, count(array_filter(array_map($lauf->status(...), $lauf->eintraege($quelle)), static fn (string $status): bool => $status === 'draft'))], 'S454-09: Konto ohne Recht, der Rest entsteht als Entwurf');
$lauf->db->execute("UPDATE {$p}users SET role = 'admin', status = 'banned' WHERE id = ?", [$ohne]);
Lauf::gleich([false, true, false], [$lauf->abgleich()->mayPublish($ohne), $lauf->abgleich()->mayPublish(1), $lauf->abgleich()->mayPublish(null)], 'gesperrtes Konto zählt nicht');
$lauf->dienst->update($quelle, ['new_entries' => 'report'], 1);
$lauf->commit(['gemeldet/x' => '1'] + $viele, '2027-03-01T06:30:00Z');
Lauf::gleich([['new'], 'new'], [Lauf::arten($lauf->lauf($quelle)), $lauf->zustaende($quelle)['gemeldet']], 'nur melden legt nichts an');
Lauf::gleich([], Lauf::arten($lauf->lauf($quelle)), 'und meldet nur einmal');

// Änderungen nur melden
$lauf = new Lauf('anna/melden');
$lauf->commit(['a/README.md' => 'Alt', 'e/README.md' => 'Entwurf']);
$quelle = $lauf->verbinden('', ['updates' => 'report']);
$id = $lauf->anlegen($quelle, ['a'])['a'];
$entwurf = $lauf->anlegen($quelle, ['e'], 'draft')['e'];
$lauf->commit(['a/README.md' => 'Neu', 'e/README.md' => 'Entwurf neu'], '2027-03-01T06:00:00Z');
$lauf->lauf($quelle);
$lauf->hub->adressen();
$bericht = $lauf->lauf($quelle);
$zeile = array_values(array_filter($bericht['details'], static fn (array $zeile): bool => $zeile['type'] === 'open'))[0] ?? [];
Lauf::gleich(['Alt', ['summary'], 'Entwurf neu'], [$lauf->voll($id)['summary'], $zeile['fields'] ?? [], $lauf->voll($entwurf)['summary']], 'T453-60: Veröffentlichtes nur gemeldet, auch beim nächsten Lauf; Entwürfe folgen');
Lauf::gleich([], array_filter($lauf->hub->adressen(), static fn (string $adresse): bool => str_contains($adresse, 'raw.')), 'offene Änderung kostet keinen weiteren Abruf');
$lauf->commit(['a/README.md' => 'Noch neuer', 'e/README.md' => 'Entwurf neu'], '2027-03-01T06:30:00Z');
$bericht = $lauf->lauf($quelle, [$zeile['item'] => $zeile['token']]);
Lauf::gleich(['Alt', 'open'], [$lauf->voll($id)['summary'], Lauf::arten($bericht, 'a')[0] ?? ''], 'inzwischen wieder geändert: erst neu melden');
$zeile = $bericht['details'][0];
$lauf->lauf($quelle, [$zeile['item'] => $zeile['token']]);
Lauf::gleich('Noch neuer', $lauf->voll($id)['summary'], 'T453-60: übernommen');
Lauf::gleich([], $lauf->lauf($quelle)['details'], 'danach nichts mehr offen');

// ── Cron, Zeitgrenze und hängende Verbindung (T453-61) ──
$lauf->db->execute("UPDATE {$p}downloads_sources SET sync_interval = 'off', next_run_at = NULL");
$lauf = new Lauf('anna/erste');
$lauf->hub->repo('anna/zweite', ['id' => 880000001]);
$lauf->commit(['a/x' => '1']);
$lauf->hub->commit('anna/zweite', 'main', ['b/x' => '1'], '2027-03-01T05:00:00Z');
$q1 = $lauf->verbinden('', ['sync_interval' => 'daily', 'confirmed' => 1]);
$q2 = $lauf->dienst->connect($lauf->kategorie(), 'https://github.com/anna/zweite', ['sync_interval' => 'weekly', 'confirmed' => 1], 1)['id'];
$lauf->db->execute("UPDATE {$p}downloads_sources SET next_run_at = '2027-03-01 00:00:00', last_run_at = NULL WHERE id IN (?, ?)", [$q1, $q2]);
$lauf->hub->antworte('~anna/erste/branches~', function () use ($lauf): array {
    $lauf->zeit += 31;

    return ['status' => 0, 'success' => false];
});
Lauf::gleich(1, $lauf->abgleich()->cron(), 'erste Verbindung hängt, der Lauf endet an der Zeitgrenze');
Lauf::gleich(['', true], [$lauf->quellen->find($q2)['last_run_at'], $lauf->quellen->find($q1)['next_run_at'] > date('Y-m-d H:i:s', (int) $lauf->zeit)], 'die hängende kommt später wieder dran');
$lauf->stunden(1);
Lauf::wahr($lauf->abgleich()->cron() >= 1 && $lauf->quellen->find($q2)['last_success_at'] !== '' && $lauf->quellen->find($q2)['last_run_at'] !== '', 'T453-61: die zweite kommt trotzdem dran');
Lauf::gleich(date('Y-m-d', (int) $lauf->zeit + 6 * 86400 + 84600), substr($lauf->quellen->find($q2)['next_run_at'], 0, 10), 'wöchentlich');
$abstaende = [];
for ($i = 0; $i < 7; $i++) {
    $lauf->lauf($q1);
    $lauf->zeit -= 31;
    $abstaende[] = (int) round((strtotime($lauf->quellen->find($q1)['next_run_at']) - $lauf->zeit) / 3600);
}
$sortiert = $abstaende;
sort($sortiert);
Lauf::gleich([true, true, 24], [$abstaende === $sortiert, $abstaende[0] < 24, $abstaende[6]], 'S454-14: Abstand wächst bis auf einen Tag');
$lauf->hub->normal();
$lauf->hub->rest = 5;
$lauf->hub->zurueckAb = (int) $lauf->zeit + 1800;
$fehler = $lauf->quellen->find($q1)['error_count'];
$bericht = $lauf->lauf($q1);
Lauf::gleich(['reserve', $fehler, date('Y-m-d H:i:s', (int) $lauf->zeit + 1800)], [$bericht['result'], $lauf->quellen->find($q1)['error_count'], $lauf->quellen->find($q1)['next_run_at']], 'S454-15: Grenze zählt nicht als Fehler, weiter ab der genannten Zeit');

// S454-06: Zugangsschlüssel abgelehnt
$lauf->hub->rest = null;
$abgleich = new SourceSync($lauf->quellen, static fn (float $ende) => throw new GithubException('token_unreadable'), fn (): float => $lauf->zeit);
Lauf::gleich(['token_unreadable', ['downloads.github_token']], [$abgleich->run($q1)['result'], Lauf::alarme('downloads.github_token')], 'S454-06: Schlüssel nicht lesbar, Alarm sofort');
Lauf::gleich(['success', []], [$lauf->lauf($q1)['result'], Lauf::alarme('downloads.github_token')], 'der nächste gute Lauf entwarnt');

// Während des Laufs pausiert
$lauf->hub->antworte('~anna/erste/branches~', function () use ($lauf, $q1): ?array {
    $lauf->dienst->pause($q1, 1);

    return null;
}, 1);
$lauf->lauf($q1);
Lauf::gleich(['paused', ''], [$lauf->quellen->find($q1)['status'], $lauf->quellen->find($q1)['next_run_at']], 'während des Laufs angehalten bleibt angehalten');
$laeufe = $lauf->quellen->runs($q1, 3);
Lauf::gleich([3, 'success'], [count($laeufe), $laeufe[0]['result']], 'Berichte, neueste zuerst');
Lauf::fertig();
