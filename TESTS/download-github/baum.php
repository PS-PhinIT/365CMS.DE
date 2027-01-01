<?php
/** Teil von download-github: Inhalt, Zwischenspeicher, READMEs und Bilder (T453-24, T453-26, T453-32, T453-35; S454-14). */

declare(strict_types=1);

use CMS\Services\Downloads\Github\GithubClient;
use CMS\Services\Downloads\Github\GithubText;
use CMS\Services\Downloads\Github\GithubTree;
use CMS\Services\Downloads\Github\GithubTreeCache;

function pixel(string $farbe = ''): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==') . str_pad($farbe, 600);
}

T::run('Inhalt eines Repositorys', static function (): void {
    $hub = werkstatt();
    $stand = $hub->commit('anna/werkzeuge', 'main', [
        'README.md' => '# Werkzeuge', 'readme.txt' => 'alt', 'b10.zip' => '10', 'B2.zip' => '2', '123' => 'Zahl', 'ordner/LIESMICH' => 'x', 'ordner/tief/a.zip' => 'A',
        'verweis' => ['link' => 'README.md'], 'fremd' => ['submodul' => str_repeat('c', 40)], "zei\\le" => 'x',
    ]);
    $client = new GithubClient(fetch: $hub->abruf());
    $baum = $client->tree('anna/werkzeuge', $stand['tree']);
    T::same([['ordner', 'folder'], ['123', 'file'], ['B2.zip', 'file'], ['b10.zip', 'file'], ['fremd', 'submodule'], ['README.md', 'file'], ['readme.txt', 'file'], ['verweis', 'link']],
        array_map(static fn (array $eintrag): array => [$eintrag['path'], $eintrag['kind']], $baum->children('')), 'Ordner zuerst, natürliche Reihenfolge, Submodul und Verweis erkennbar');
    T::same(['path' => 'ordner/tief/a.zip', 'name' => 'a.zip', 'kind' => 'file', 'size' => 1, 'sha' => NachgestelltesGithub::blob('A')], $baum->entry('ordner/tief/a.zip'), 'ein Eintrag');
    T::same([true, true, false, false], [$baum->hasFolder(''), $baum->hasFolder('ordner/tief'), $baum->hasFolder('README.md'), $baum->hasFolder('ordner/../ordner')], 'Ordner');
    T::same([null, null, '123'], [$baum->entry('fehlt'), $baum->entry("zei\\le"), $baum->entry('123')['path'] ?? null], 'nur Pfade aus dem Baum');
    T::same(['README.md', null], [$baum->readme('')['path'] ?? null, $baum->readme('ordner')], 'README: Markdown vor Text');
    T::same($baum->rootSha, $baum->treeSha, 'Prüfsumme des Ganzen');
    $teil = $client->tree('anna/werkzeuge', $stand['tree'], 'ordner');
    T::same([['ordner/tief', 'ordner/LIESMICH'], $baum->entry('ordner')['sha'], 3], [array_column($teil->children('ordner'), 'path'), $teil->rootSha, $teil->count()], 'Unterordner: Pfade ab der Wurzel, eigene Prüfsumme');
    foreach (['fehlt', 'README.md', 'fremd', '../x'] as $pfad) {
        T::same('path_missing', grund(static fn () => $client->tree('anna/werkzeuge', $stand['tree'], $pfad)), 'kein Ordner: ' . $pfad);
    }
    $hub->antworte('~recursive~', ['body' => '{"sha":"' . $stand['tree'] . '","tree":[{"path":"a","type":"blob","mode":"100644","sha":"falsch"}],"truncated":false}'], 1);
    T::same('invalid_response', grund(static fn () => $client->tree('anna/werkzeuge', $stand['tree'])), 'unbrauchbarer Eintrag: nichts übernommen');
    foreach (['fremder Baum' => str_repeat('a', 40), 'leerer Baum' => $stand['tree']] as $art => $sha) {
        $hub->antworte('~recursive~', ['body' => json_encode(['sha' => $sha, 'tree' => $art === 'leerer Baum' ? [] : [['path' => 'a', 'type' => 'blob', 'mode' => '100644', 'sha' => str_repeat('b', 40)]], 'truncated' => false])], 1);
        T::same('invalid_response', grund(static fn () => $client->tree('anna/werkzeuge', $stand['tree'])), "S454-02: {$art} gilt nicht als Inhalt");
    }
    $hub->antworte('~recursive~', ['body' => '{"tree":[]}'], 1);
    T::same('invalid_response', grund(static fn () => $client->tree('anna/werkzeuge', $stand['tree'])), 'ohne Angabe zur Vollständigkeit');
});

T::run('T453-24: Unvollständiger und zu großer Baum', static function (): void {
    $hub = werkstatt();
    $dateien = ['tools/eins/a.zip' => 'A', 'tools/eins/b.zip' => 'B'];
    for ($i = 0; $i < 30; $i++) {
        $dateien['viel/' . $i . '.txt'] = (string) $i;
    }
    $stand = $hub->commit('anna/werkzeuge', 'main', $dateien);
    $hub->baumgrenze = 20;
    $client = new GithubClient(fetch: $hub->abruf());
    T::same('tree_incomplete', grund(static fn () => $client->tree('anna/werkzeuge', $stand['tree'])), 'ohne Unterordner: Meldung');
    $hub->adressen();
    $baum = $client->tree('anna/werkzeuge', $stand['tree'], 'tools/eins');
    T::same([['tools/eins/a.zip', 'tools/eins/b.zip'], $stand['tree'], 4], [array_column($baum->children('tools/eins'), 'path'), $baum->treeSha, count($hub->adressen())], 'nur der Unterordner, Stand ist der ganze Baum');
    T::same('path_missing', grund(static fn () => $client->tree('anna/werkzeuge', $stand['tree'], 'tools/zwei')), 'Unterordner fehlt');
    T::same('tree_incomplete', grund(static fn () => $client->tree('anna/werkzeuge', $stand['tree'], 'viel')), 'auch der Unterordner ist zu groß');
    $hub->baumgrenze = 100000;
    $hub->antworte('~/' . $stand['tree'] . '\?recursive~', ['body' => str_repeat(' ', 8388609)]);
    T::same('tree_incomplete', grund(static fn () => $client->tree('anna/werkzeuge', $stand['tree'])), 'über 8 MB: Meldung');
    T::same(2, $client->tree('anna/werkzeuge', $stand['tree'], 'tools/eins')->count(), 'über 8 MB mit Unterordner: geladen');
    T::same(8388608, $hub->anfragen[0]['maxBytes'], 'Grenze je Antwort');
});

T::run('T453-26: Zwischenspeicher', static function (): void {
    $hub = werkstatt();
    $stand = $hub->commit('anna/werkzeuge', 'main', ['Über uns/a.zip' => 'A', '42' => 'x', 'v' => ['link' => 'x']]);
    $baum = (new GithubClient(fetch: $hub->abruf()))->tree('anna/werkzeuge', $stand['tree']);
    $ablage = new GithubTreeCache();
    $datei = CMS_PRIVATE_PATH . '/download-sources/7.json.gz';
    T::check($ablage->save(7, 42, $baum) && is_file($datei), 'gespeichert');
    T::same(0640, fileperms($datei) & 0777, 'nicht für alle lesbar');
    $gelesen = $ablage->load(7, 42, $stand['tree'], '');
    T::same([$baum->raw(), $baum->rootSha], [$gelesen?->raw(), $gelesen?->rootSha], 'gleicher Inhalt');
    T::check($ablage->load(7, 42) !== null, 'ohne Vorgabe der letzte Stand');
    T::same([null, null, null, null], [$ablage->load(7, 43), $ablage->load(7, 42, str_repeat('0', 40)), $ablage->load(7, 42, null, 'tools'), $ablage->load(8, 42)], 'fremdes Repository, anderer Baum, anderer Ordner, keine Datei');
    $inhalt = json_decode((string) gzdecode((string) file_get_contents($datei)), true);
    T::same(['version', 'repo_id', 'tree_sha', 'sub_path', 'root_sha', 'entries'], array_keys($inhalt), 'nur Pfad, Art, Größe und Prüfsumme');
    foreach (['abgeschnitten' => substr((string) file_get_contents($datei), 0, 60), 'kein gzip' => 'x', 'leer' => '', 'Pfad nach außen' => gzencode(json_encode(['entries' => [['../x', 'file', 1, str_repeat('a', 40)]]] + $inhalt)), 'andere Fassung' => gzencode(json_encode(['version' => 9] + $inhalt))] as $fall => $bytes) {
        file_put_contents($datei, $bytes);
        T::same(null, $ablage->load(7, 42), 'beschädigt: ' . $fall);
    }
    $ablage->save(7, 42, $baum);
    $ablage->save(9, 42, $baum);
    touch($datei, time() - 31 * 86400);
    touch(CMS_PRIVATE_PATH . '/download-sources/9.json.gz', time() - 29 * 86400);
    T::same(1, $ablage->prune(), 'nach 30 Tagen ohne Nutzung entfernt');
    T::same([false, true], [is_file($datei), $ablage->load(9, 42) !== null], 'der andere bleibt');
    T::check(filemtime(CMS_PRIVATE_PATH . '/download-sources/9.json.gz') > time() - 60, 'Lesen zählt als Nutzung');
    $ablage->delete(9);
    $ablage->delete(9);
    T::same([], glob(CMS_PRIVATE_PATH . '/download-sources/*.{gz,tmp}', GLOB_BRACE), 'gelöscht, keine Reste');
    T::same([], array_intersect(['download-sources'], CMS\Services\Backup\PrivateBackupAreas::filter(['download-sources', 'downloads'])), 'steht in keiner Sicherung');
});

T::run('T453-35: READMEs und Bilder mit Prüfsumme, Git LFS', static function (): void {
    $hub = werkstatt();
    $lfs = "version https://git-lfs.github.com/spec/v1\noid sha256:" . str_repeat('a', 64) . "\nsize 12345\n";
    $readme = "# Bilder\n![Eins](img/eins.png) ![Zwei](./img/zwei.png \"T\") <img width=3 src='/oben.png'>\n![Ab](https://img.shields.io/x.png)\n![Eigen](https://github.com/anna/werkzeuge/raw/main/tool/img/drei.png?raw=true)\n![Weg](../../../x.png) ![Daten](data:image/png;base64,xx) ![Ref][r]\n\n[r]: img/vier%20a.png\n";
    $stand = $hub->commit('anna/werkzeuge', 'main', ['tool/README.md' => $readme, 'tool/img/eins.png' => pixel('1'), 'tool/img/zwei.png' => pixel('2'), 'oben.png' => pixel('o'), 'tool/img/drei.png' => pixel('3'), 'tool/img/vier a.png' => pixel('4'),
        'tool/kopie.png' => pixel('1'), 'tool/aa.jpg' => pixel('5'), 'tool/klein.png' => 'x', 'tool/vektor.svg' => str_repeat('<svg/>', 200), 'tool/falsch.png' => str_repeat('<html>', 200), 'tool/daten.zip' => $lfs, 'tool/echt.zip' => str_repeat('z', 300), 'tool/gross.zip' => str_repeat('z', 5000)]);
    $client = new GithubClient(fetch: $hub->abruf());
    $baum = $client->tree('anna/werkzeuge', $stand['tree']);
    $eintrag = $baum->readme('tool');
    $text = $client->readme('anna/werkzeuge', $stand['commit'], $eintrag);
    T::same($readme, $text, 'README gelesen');
    $aus = GithubText::images($text, $eintrag['path'], 'anna/werkzeuge');
    T::same(['tool/img/eins.png', 'tool/img/zwei.png', 'oben.png', 'tool/img/drei.png', 'tool/img/vier a.png'], $aus, 'Bilder der README, keine fremden Server');
    T::same([...$aus, 'tool/aa.jpg', 'tool/falsch.png'], array_column($baum->images('tool', $aus), 'path'), 'Vorschläge: README zuerst, kein SVG, nichts Winziges, nichts doppelt');
    T::same(3, count($baum->images('tool', $aus, 3)), 'Höchstzahl');
    T::same('image/png', $client->image('anna/werkzeuge', $stand['commit'], $baum->entry('tool/img/eins.png'))['mime'], 'Bild geladen');
    T::same('image_type', grund(static fn () => $client->image('anna/werkzeuge', $stand['commit'], $baum->entry('tool/falsch.png'))), 'Art aus dem Inhalt');
    T::same('image_type', grund(static fn () => $client->image('anna/werkzeuge', $stand['commit'], $baum->entry('tool/vektor.svg'))), 'SVG abgelehnt');
    T::same('lfs', grund(static fn () => $client->image('anna/werkzeuge', $stand['commit'], $baum->entry('tool/daten.zip'))), 'Zeigerdatei ist kein Bild');
    $hub->antworte('~eins\.png~', ['body' => pixel('böse')], 1);
    T::same('checksum', grund(static fn () => $client->image('anna/werkzeuge', $stand['commit'], $baum->entry('tool/img/eins.png'))), 'falsche Prüfsumme');
    $hub->antworte('~README~', ['body' => substr($readme, 0, -1)], 1);
    T::same('checksum', grund(static fn () => $client->readme('anna/werkzeuge', $stand['commit'], $eintrag)), 'README mit falscher Prüfsumme');
    $hub->adressen();
    T::same([true, false, false], [$client->isLfs('anna/werkzeuge', $stand['commit'], $baum->entry('tool/daten.zip')), $client->isLfs('anna/werkzeuge', $stand['commit'], $baum->entry('tool/echt.zip')), $client->isLfs('anna/werkzeuge', $stand['commit'], $baum->entry('tool/gross.zip'))], 'Git LFS erkannt');
    T::same(2, count($hub->adressen()), 'große Dateien werden dafür nicht geladen');
    T::same('file_too_large', grund(static fn () => $client->image('anna/werkzeuge', $stand['commit'], ['size' => 10485761] + $baum->entry('tool/aa.jpg'))), 'Bild über 10 MB');
    T::same('file_missing', grund(static fn () => $client->readme('anna/werkzeuge', str_repeat('1', 40), $eintrag)), 'Datei fehlt');
    T::same(1, count($hub->adressen()), 'zu Großes wird gar nicht abgerufen');
    T::same(1, $client->requests(), 'Dateien zählen nicht als Abfragen der API');
});

T::run('Sehr großer Baum bleibt im Speicher', static function (): void {
    $eintraege = [];
    for ($i = 0; $i < 30000; $i++) {
        $eintraege[] = ['path' => 'ordner-' . ($i % 200) . '/unterordner/datei-mit-langem-namen-' . $i . '.zip', 'mode' => '100644', 'type' => 'blob', 'sha' => sha1((string) $i), 'size' => $i, 'url' => 'https://api.github.com/repos/anna/werkzeuge/git/blobs/' . sha1((string) $i)];
    }
    $json = (string) json_encode(['sha' => str_repeat('a', 40), 'tree' => $eintraege, 'truncated' => false], JSON_UNESCAPED_SLASHES);
    unset($eintraege);
    memory_reset_peak_usage();
    $davor = memory_get_usage();
    $client = new GithubClient(fetch: static fn (): array => ['success' => true, 'status' => 200, 'body' => $json, 'headers' => []]);
    $baum = $client->tree('anna/werkzeuge', str_repeat('a', 40));
    $ablage = new GithubTreeCache();
    $ablage->save(5, 42, $baum);
    $anzahl = $baum->count();
    unset($baum);
    T::same(30000, $ablage->load(5, 42)?->count(), $anzahl . ' Einträge gespeichert und gelesen');
    $ablage->delete(5);
    $mb = (memory_get_peak_usage() - $davor) / 1048576;
    T::info(sprintf('%d KB Antwort, %.0f MB Arbeitsspeicher', strlen($json) / 1024, $mb));
    T::check($mb < 80, 'unter 80 MB', (string) $mb);
});
