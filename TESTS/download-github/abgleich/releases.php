<?php
/** Ein Projekt mit Repository oder Releases (T453-50 bis -54). */

declare(strict_types=1);

// ── Repository ──
$lauf = new Lauf('anna/projekt', ['license' => 'MIT', 'topics' => ['cli'], 'description' => 'Ein kleines Werkzeug.']);
$lauf->commit(['README.md' => 'Lies mich']);
$quelle = $lauf->verbinden('', ['kind' => 'project']);
$id = $lauf->anlegen($quelle, [''])[''];
$voll = $lauf->voll($id);
Lauf::gleich(['projekt', 'Ein kleines Werkzeug.', 'https://github.com/anna/projekt', '2027-03-01'], [$voll['title'], $voll['summary'], $voll['versions'][0]['external_url'], $voll['versions'][0]['version']], 'Projekt: Titel, Beschreibung, Link, Stand');
$lauf->hub->repo('anna/projekt', ['description' => 'Ein großes Werkzeug.']);
$lauf->lauf($quelle);
Lauf::gleich(['Ein großes Werkzeug.', '2027-03-01'], [$lauf->voll($id)['summary'], $lauf->aktuell($id)], 'neue Beschreibung ohne neuen Stand');
$lauf->dienst->update($quelle, ['project_link' => 'zip'], 1);
$lauf->lauf($quelle);
Lauf::gleich('https://github.com/anna/projekt/archive/refs/heads/main.zip', $lauf->voll($id)['versions'][0]['external_url'], 'ZIP des Branches');
Lauf::gleich('target_fixed', Lauf::grund(fn () => $lauf->dienst->update($quelle, ['target' => 'release'], 1)), 'kein Wechsel zu Releases mit vorhandenem Eintrag');

// ── Kein Release ──
$lauf = new Lauf('anna/releases');
$lauf->commit(['README.md' => 'x']);
$quelle = $lauf->verbinden('', ['kind' => 'project', 'target' => 'release']);
$lauf->planer->select($quelle, ['']);
Lauf::gleich('no_release', $lauf->planer->preview($quelle)['problem'], 'T453-52: kein Release, Vorschau nennt es');

// ── Anlegen und neue Releases ──
$repo = 'anna/releases';
$lauf->hub->release($repo, 'v0.9', ['published_at' => '2026-01-01T10:00:00Z']);
$lauf->hub->release($repo, 'v1.0', ['published_at' => '2026-02-01T10:00:00Z', 'body' => "* Neu\n* **Besser**"]);
$id = $lauf->anlegen($quelle, [''])[''];
$v = $lauf->versionen($id);
Lauf::gleich([['1.0'], '2026-02-01', "- Neu\n- Besser", 'https://github.com/anna/releases/releases/tag/v1.0'], [array_keys($v), $v['1.0']['release_date'], $v['1.0']['changelog'], $v['1.0']['external_url']], 'nur das neueste Release, mit Datum, Änderungen und Link');

$lauf->hub->release($repo, 'v1.2', ['published_at' => '2026-04-01T10:00:00Z', 'make_latest' => true]);
$lauf->hub->release($repo, 'v1.1', ['published_at' => '2026-03-01T10:00:00Z']);
$lauf->hub->release($repo, 'v0.9.1', ['published_at' => '2026-05-01T10:00:00Z']);
$lauf->hub->release($repo, 'v2.0-rc1', ['published_at' => '2026-05-02T10:00:00Z', 'prerelease' => true]);
$lauf->hub->release($repo, 'geheim', ['draft' => true, 'published_at' => null]);
$bericht = $lauf->lauf($quelle);
Lauf::gleich([['1.2', '0.9.1', '1.1', '1.0'], '1.2'], [array_keys($lauf->versionen($id)), $lauf->aktuell($id)], 'T453-51: Pflege-Release kommt dazu, aktuell bleibt das neueste von GitHub; ohne Vorabversion');
Lauf::gleich(3, $bericht['counts']['release_new'] ?? 0, 'Bericht nennt drei neue Releases');
Lauf::gleich([], array_filter($lauf->db->get_col("SELECT tag FROM {$lauf->db->getPrefix()}downloads_source_releases"), static fn (string $tag): bool => $tag === 'geheim'), 'T453-53, S454-17: unveröffentlichtes Release nirgends gespeichert');

$lauf->hub->release($repo, 'v2.0-rc1', ['prerelease' => false, 'make_latest' => true]);
$lauf->hub->release($repo, 'v1.2', ['make_latest' => false]);
$lauf->lauf($quelle);
Lauf::gleich('2.0-rc1', $lauf->aktuell($id), 'T453-51: Vorabversion wird regulär und aktuell');
$lauf->hub->release($repo, 'geheim', ['draft' => false, 'published_at' => '2026-06-01T10:00:00Z', 'make_latest' => true]);
$lauf->hub->release($repo, 'v2.0-rc1', ['make_latest' => false]);
$lauf->lauf($quelle);
Lauf::gleich('geheim', $lauf->aktuell($id), 'T453-53: nach der Veröffentlichung übernommen');

// ── Eigene Wahl ──
$lauf->downloads->setCurrentVersion($id, (int) $lauf->versionen($id)['1.1']['id'], 1);
$lauf->hub->release($repo, 'geheim', ['make_latest' => false]);
$lauf->hub->release($repo, 'v3.0', ['published_at' => '2026-07-01T10:00:00Z', 'make_latest' => true]);
$lauf->lauf($quelle);
Lauf::gleich(['1.1', true, true], [$lauf->aktuell($id), isset($lauf->versionen($id)['3.0']), $lauf->ziele->entry($lauf->voll($id))['current']], 'T453-51: eigene Wahl bleibt, das neue Release kommt trotzdem dazu');
$lauf->ziele->follow($id, 'current');
$lauf->lauf($quelle);
Lauf::gleich('3.0', $lauf->aktuell($id), 'danach wieder nach GitHub');

// ── T453-52: geänderter Text, gelöschte Version, gelöschtes Release ──
$lauf->hub->release($repo, 'v1.2', ['body' => 'Nachgetragen']);
$lauf->downloads->updateVersion((int) $lauf->versionen($id)['1.1']['id'], ['changelog' => 'Meine Worte'], 1);
$lauf->hub->release($repo, 'v1.1', ['body' => 'Anders']);
$lauf->downloads->deleteVersion((int) $lauf->versionen($id)['0.9.1']['id'], 1);
$lauf->hub->releaseLoeschen($repo, 'v3.0');
$lauf->hub->release($repo, 'geheim', ['make_latest' => true]);
$bericht = $lauf->lauf($quelle);
$v = $lauf->versionen($id);
Lauf::gleich(['Nachgetragen', 'Meine Worte', false], [$v['1.2']['changelog'], $v['1.1']['changelog'], isset($v['0.9.1'])], 'Text folgt GitHub, eigener bleibt, gelöschte Version kehrt nicht zurück');
Lauf::gleich(['https://github.com/anna/releases/releases', 'geheim', 1], [$v['3.0']['external_url'] ?? '', $lauf->aktuell($id), $bericht['counts']['release_withdrawn'] ?? 0], 'T453-52: Release gelöscht, Version bleibt mit Link zur Übersicht');
$lauf->db->execute("UPDATE {$lauf->db->getPrefix()}downloads_items SET updated_at = '2020-01-01 00:00:00' WHERE id = ?", [$id]);
$lauf->hub->adressen();
$bericht = $lauf->lauf($quelle);
Lauf::gleich([[], '2020-01-01 00:00:00'], [$bericht['details'], $lauf->voll($id)['updated_at']], 'nächster Lauf ohne Änderung schreibt nichts');

// ── Anderes Release als neuestes markiert: Die Liste ändert sich dabei nicht ──
$wahl = new Lauf('anna/neuestes');
$wahl->commit(['README.md' => 'x']);
foreach (['v1.0' => '2026-01-01', 'v2.0' => '2026-02-01'] as $tag => $datum) {
    $wahl->hub->release('anna/neuestes', $tag, ['published_at' => $datum . 'T10:00:00Z']);
}
$wahlQuelle = $wahl->verbinden('', ['kind' => 'project', 'target' => 'release']);
$wahlId = $wahl->anlegen($wahlQuelle, [''])[''];
$wahl->downloads->addVersion($wahlId, ['version' => '0.1', 'external_url' => 'https://github.com/anna/neuestes', 'make_current' => 0], null, 1);
$wahl->lauf($wahlQuelle);
$wahl->hub->release('anna/neuestes', 'v2.1', ['published_at' => '2026-03-01T10:00:00Z', 'make_latest' => true]);
$wahl->lauf($wahlQuelle);
$wahl->hub->adressen();
$wahl->db->execute("UPDATE {$wahl->db->getPrefix()}downloads_items SET updated_at = '2020-01-01 00:00:00' WHERE id = ?", [$wahlId]);
$bericht = $wahl->lauf($wahlQuelle);
Lauf::gleich(['2.1', [], 4, '2020-01-01 00:00:00'], [$wahl->aktuell($wahlId), $bericht['details'], $bericht['requests'], $wahl->voll($wahlId)['updated_at']], 'unverändert: eine Abfrage für das neueste, nichts geschrieben');
// GitHub nennt in der Liste nicht, welches Release das neueste ist.
$neuestes = static function (string $tag) use ($wahl): void {
    $wahl->hub->normal();
    $wahl->hub->antworte('~/releases/latest~', ['body' => json_encode(['id' => array_column($wahl->quellen->releases($wahl->quellen->itemByDownload($GLOBALS['wahlId'])['id']), 'release_id', 'tag')[$tag], 'tag_name' => $tag, 'name' => $tag, 'body' => '', 'draft' => false, 'prerelease' => false, 'published_at' => '2026-02-01T10:00:00Z', 'html_url' => 'https://github.com/anna/neuestes/releases/tag/' . $tag, 'assets' => []])]);
};
$GLOBALS['wahlId'] = $wahlId;
$neuestes('v2.0');
$bericht = $wahl->lauf($wahlQuelle);
Lauf::gleich(['2.0', ['updated']], [$wahl->aktuell($wahlId), Lauf::arten($bericht)], 'anderes Release als neuestes markiert: wird zur aktuellen Version');
$wahl->db->execute("UPDATE {$wahl->db->getPrefix()}downloads_items SET updated_at = '2020-01-01 00:00:00' WHERE id = ?", [$wahlId]);
$bericht = $wahl->lauf($wahlQuelle);
Lauf::gleich([[], 4, '2020-01-01 00:00:00'], [$bericht['details'], $bericht['requests'], $wahl->voll($wahlId)['updated_at']], 'danach wieder ruhig');
$wahl->downloads->setCurrentVersion($wahlId, (int) $wahl->versionen($wahlId)['0.1']['id'], 1);
$neuestes('v2.1');
$wahl->lauf($wahlQuelle);
Lauf::gleich('0.1', $wahl->aktuell($wahlId), 'eine selbst gewählte aktuelle Version bleibt');
$wahl->dienst->update($wahlQuelle, ['prereleases' => true], 1);
$wahl->lauf($wahlQuelle);
Lauf::gleich(3, $wahl->lauf($wahlQuelle)['requests'], 'mit Vorabversionen zählt das Datum, die weitere Abfrage entfällt');

// ── T453-50: Versionsnummern ──
$lauf->downloads->addVersion($id, ['version' => '5.0', 'external_url' => 'https://github.com/anna/releases', 'make_current' => 0], null, 1);
$eigene = $lauf->versionen($id)['5.0'];
$lang = 'v' . str_repeat('1234567.', 10);
foreach (['v4.0', '4.0', '4.0-RC1', '4.0-rc1', $lang, '🚀', 'v5.0'] as $nr => $tag) {
    $lauf->hub->release($repo, $tag, ['id' => 90000 + $nr, 'published_at' => '2026-08-0' . ($nr + 1) . 'T10:00:00Z']);
}
$bericht = $lauf->lauf($quelle);
$probe = static fn (string $tag): string => substr(hash('sha256', $tag), 0, 8);
$nummern = array_map('strval', array_keys($lauf->versionen($id)));
foreach (['4.0', '4.0-' . $probe('4.0'), '4.0-RC1', '4.0-rc1-' . $probe('4.0-rc1'), substr(substr($lang, 1), 0, 41) . '-' . $probe($lang), 'release-' . $probe('🚀')] as $soll) {
    Lauf::wahr(in_array($soll, $nummern, true), 'T453-50: Nummer ' . $soll);
}
Lauf::gleich([1, $eigene], [$bericht['counts']['release_skipped'] ?? 0, $lauf->versionen($id)['5.0']], 'T453-50: gleich einer eigenen Version, übersprungen und gemeldet');
Lauf::gleich(0, $lauf->lauf($quelle)['counts']['release_skipped'] ?? 0, 'nur einmal gemeldet');

// ── T453-54: Namensmuster ──
$lauf = new Lauf('anna/muster');
$repo = 'anna/muster';
$lauf->commit(['README.md' => 'x']);
$lauf->hub->release($repo, 'v1', ['published_at' => '2026-01-01T10:00:00Z', 'assets' => ['a.zip', 'b.zip', 'c.exe']]);
$quelle = $lauf->verbinden('', ['kind' => 'project', 'target' => 'release', 'project_link' => 'asset', 'pattern' => '*.zip']);
$lauf->planer->select($quelle, ['']);
$vorschau = $lauf->planer->preview($quelle);
Lauf::gleich(['asset_matches', 2, ['a.zip', 'b.zip', 'c.exe']], [$vorschau['problem'], $vorschau['release']['matches'], $vorschau['release']['assets']], 'Vorschau verlangt ein anderes Muster');
$lauf->dienst->update($quelle, ['pattern' => 'A*.zip'], 1);
$id = $lauf->anlegen($quelle, [''])[''];
Lauf::gleich('https://github.com/anna/muster/releases/download/v1/a.zip', $lauf->versionen($id)['1']['external_url'], 'genau ein Treffer');
$lauf->hub->release($repo, 'v2', ['published_at' => '2026-02-01T10:00:00Z', 'assets' => []]);
$bericht = $lauf->lauf($quelle);
Lauf::gleich(['1', 1], [$lauf->aktuell($id), $bericht['counts']['release_waiting'] ?? 0], 'T453-54: keine Datei, bisherige Version bleibt aktuell');
$lauf->hub->release($repo, 'v2', ['assets' => ['a1.zip', 'a2.zip', 'a3.zip']]);
Lauf::gleich(3, array_column($lauf->lauf($quelle)['details'], 'matches')[0] ?? 0, 'T453-54: drei Treffer, weiter offen');
$lauf->hub->release($repo, 'v2', ['assets' => ['a-2.zip']]);
$lauf->lauf($quelle);
Lauf::gleich(['2', 'https://github.com/anna/muster/releases/download/v2/a-2.zip'], [$lauf->aktuell($id), $lauf->versionen($id)['2']['external_url']], 'T453-54: Datei folgt später');
$lauf->hub->antworte('~releases\?per_page=30~', ['status' => 200, 'body' => str_repeat(' ', 8388609)]);
$lauf->hub->release($repo, 'v3', ['published_at' => '2026-03-01T10:00:00Z', 'assets' => ['a-3.zip']]);
$bericht = $lauf->lauf($quelle);
Lauf::gleich(['3', '10'], [$lauf->aktuell($id), array_column($bericht['details'], 'text', 'type')['releases_short'] ?? ''], 'T453-54: zu große Liste gekürzt und genannt');
$lauf->hub->antworte('~releases\?per_page=10~', ['status' => 200, 'body' => str_repeat(' ', 8388609)]);
$lauf->hub->release($repo, 'v4', ['published_at' => '2026-04-01T10:00:00Z', 'assets' => ['a-4.zip']]);
$lauf->lauf($quelle);
Lauf::gleich(['4', 4], [$lauf->aktuell($id), count($lauf->versionen($id))], 'ganz ohne Liste zählt das neueste, nichts gilt als gelöscht');

// ── Vorabversionen eingeschaltet, Verbinden mit vorhandenem Eintrag ──
$lauf = new Lauf('anna/vorab');
$repo = 'anna/vorab';
$lauf->commit(['README.md' => 'x']);
$lauf->hub->release($repo, 'v1.0', ['published_at' => '2026-01-01T10:00:00Z', 'body' => 'Erste']);
$alt = $lauf->downloads->save(['title' => 'Vorhanden', 'status' => 'published'], 0, 1)['id'];
$lauf->downloads->addVersion($alt, ['version' => '1.0', 'external_url' => 'https://github.com/anna/vorab/releases/tag/v1.0'], null, 1);
$quelle = $lauf->verbinden('', ['kind' => 'project', 'target' => 'release', 'prereleases' => true]);
$lauf->ziele->connect($quelle, 'repository', '', $alt, 1);
$lauf->hub->release($repo, 'v2.0-beta', ['published_at' => '2026-02-01T10:00:00Z', 'prerelease' => true]);
$lauf->lauf($quelle);
$v = $lauf->versionen($alt);
Lauf::gleich([['2.0-beta', '1.0'], 'Erste', '2.0-beta'], [array_keys($v), $v['1.0']['changelog'], $lauf->aktuell($alt)], 'vorhandene Version übernommen, Vorabversion wird aktuell');
Lauf::fertig();
