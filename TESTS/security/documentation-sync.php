<?php
declare(strict_types=1);

/**
 * Dokumentation von GitHub laden (4.3.11): Umfang, Prüfsummen, Übernahme unveränderter Dateien, Fehlerfälle. Ohne Netz.
 */

require_once ABSPATH . 'admin/modules/system/DocumentationSyncFilesystem.php';
require_once ABSPATH . 'admin/modules/system/DocumentationGithubSync.php';

T::run('4.3.11: Doku-Sync lädt nur DOC/ und prüft jede Datei; eigene Dateien bleiben (4.5.1)', static function (): void {
    $url = 'https://codeload.github.com/PS-PhinIT/365CMS.DE/zip/refs/heads/main';
    $root = (string) realpath(sys_get_temp_dir()) . '/cms-docs-sync-' . bin2hex(random_bytes(4));
    mkdir($root);
    $blob = static fn (string $text): string => sha1('blob ' . strlen($text) . "\0" . $text);
    $remote = ['README.md' => '# Start', 'admin/Über uns.md' => 'Umlaut', 'liste.csv' => 'a;b', 'tool.php' => '<?php echo 1;', 'bild.svg' => '<svg/>'];
    $commit = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $requests = [];
    $override = null;
    $get = static function (string $url, array $options) use (&$requests, &$remote, &$override, $commit, $tree, $blob): array {
        $requests[] = $url;
        $ok = static fn (string $body): array => ['success' => true, 'status' => 200, 'body' => $body];
        if ($override !== null && ($answer = $override($url)) !== null) {
            return $answer;
        }
        $api = 'https://api.github.com/repos/PS-PhinIT/365CMS.DE/git/';
        if ($url === $api . 'ref/heads/main') {
            return $ok((string) json_encode(['object' => ['sha' => $commit]]));
        }
        if ($url === $api . 'trees/' . $commit) {
            return $ok((string) json_encode(['tree' => [['path' => 'CMS', 'type' => 'tree', 'sha' => str_repeat('c', 40)], ['path' => 'DOC', 'type' => 'tree', 'sha' => $tree]]]));
        }
        if ($url === $api . 'trees/' . $tree . '?recursive=1') {
            $entries = [['path' => 'admin', 'type' => 'tree', 'mode' => '040000', 'sha' => $tree], ['path' => 'link.md', 'type' => 'blob', 'mode' => '120000', 'size' => 4, 'sha' => $tree]];
            foreach ($remote as $path => $text) {
                $entries[] = ['path' => $path, 'type' => 'blob', 'mode' => '100644', 'size' => strlen($text), 'sha' => $blob($text)];
            }

            return $ok((string) json_encode(['tree' => $entries, 'truncated' => false]));
        }
        $prefix = 'https://raw.githubusercontent.com/PS-PhinIT/365CMS.DE/' . $commit . '/DOC/';

        return str_starts_with($url, $prefix) ? $ok($remote[rawurldecode(substr($url, strlen($prefix)))]) : ['success' => false, 'status' => 404];
    };
    $sync = static fn (): array => (new DocumentationGithubSync($root, $root . '/DOC', $url, new DocumentationSyncFilesystem($root, $root . '/DOC', sys_get_temp_dir()), $get, $root . '/CMS'))->sync();
    $files = static function () use ($root): array {
        $list = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $item) {
            $list[] = substr($item->getPathname(), strlen($root) + 1);
        }
        sort($list);

        return $list;
    };

    $complete = ['DOC/.sync.json', 'DOC/README.md', 'DOC/admin/Über uns.md', 'DOC/liste.csv'];
    $result = $sync();
    T::check($result['success'] && str_contains((string) $result['message'], '3 Dokumente (Stand aaaaaaa), davon 3 neu oder geändert'), 'erster Lauf', (string) json_encode($result, JSON_UNESCAPED_UNICODE));
    T::same($complete, $files(), 'nur Markdown und CSV, kein PHP, SVG oder Symlink, keine Arbeitsordner');
    T::same($commit, DocumentationGithubSync::readState($root . '/DOC')['commit'] ?? null, 'Stand gemerkt');

    $requests = [];
    T::check(str_contains((string) $sync()['message'], 'ist aktuell') && count($requests) === 3, 'unverändert: nur drei Abfragen, keine Datei', implode(' ', $requests));

    $remote['README.md'] = '# Neu';
    unset($remote['liste.csv']);
    file_put_contents($root . '/DOC/' . 'eigen.md', 'mein Text');
    $requests = [];
    $result = $sync();
    T::check(str_contains((string) $result['message'], 'davon 1 neu oder geändert, 1 entfernt') && count($requests) === 4, 'nur die geänderte Datei geladen', (string) $result['message']);
    T::same('# Neu', file_get_contents($root . '/DOC/README.md'), 'neuer Inhalt aktiv');
    $complete = ['DOC/.sync.json', 'DOC/README.md', 'DOC/admin/Über uns.md', 'DOC/' . 'eigen.md'];
    T::same($complete, $files(), 'auf GitHub entfernte Datei weg, eigene Datei bleibt, keine Arbeitsordner');
    T::check(str_contains((string) $result['message'], 'Eine eigene Datei im Ordner ist geblieben.'), 'Meldung nennt die eigene Datei', (string) $result['message']);

    $remote['README.md'] = '# Dritte Fassung';
    $failures = [
        'manipulierte Datei' => [static fn (string $url): ?array => str_contains($url, '/raw.') ? ['success' => true, 'status' => 200, 'body' => '# Falsche Fassun'] : null, 'Prüfsumme'],
        'Abfragegrenze' => [static fn (string $url): array => ['success' => false, 'status' => 403], '60 je Stunde'],
        'kein Netz' => [static fn (string $url): array => ['success' => false, 'status' => 0], 'nicht erreichbar'],
        'Pfad nach außen' => [static fn (string $url): ?array => str_contains($url, 'recursive') ? ['success' => true, 'status' => 200, 'body' => (string) json_encode(['tree' => [['path' => 'a/../../x.md', 'type' => 'blob', 'mode' => '100644', 'size' => 1, 'sha' => $commit]]])] : null, 'unzulässigen Eintrag'],
        'unvollständige Liste' => [static fn (string $url): ?array => str_contains($url, 'recursive') ? ['success' => true, 'status' => 200, 'body' => '{"tree":[],"truncated":true}'] : null, 'vollständige Dateiliste'],
    ];
    foreach ($failures as $label => [$override, $reason]) {
        $result = $sync();
        T::check(!$result['success'] && str_contains((string) $result['error'], $reason), $label . ': Meldung nennt den Grund', (string) ($result['error'] ?? 'Erfolg'));
        T::check($files() === $complete && file_get_contents($root . '/DOC/README.md') === '# Neu', $label . ': vorhandene Dokumentation bleibt');
    }

    exec('rm -rf ' . escapeshellarg($root));
});

T::run('4.5.1: Doku-Sync ersetzt und löscht nur, was aus einem früheren Abruf stammt', static function (): void {
    $url = 'https://codeload.github.com/a/b/zip/refs/heads/main';
    $root = (string) realpath(sys_get_temp_dir()) . '/cms-docs-own-' . bin2hex(random_bytes(4));
    $docs = $root . '/DOC';
    mkdir($docs . '/eigen', 0755, true);
    $blob = static fn (string $text): string => sha1('blob ' . strlen($text) . "\0" . $text);
    $commit = str_repeat('1', 40);
    $trees = [$commit => ['a.md' => 'A1', 'b.md' => 'B1', 'c/d.md' => 'D1', 'c/e.md' => 'E1']];
    $gone = [];
    $get = static function (string $url) use (&$trees, &$commit, &$gone, $blob): array {
        $ok = static fn (array|string $body): array => ['success' => true, 'status' => 200, 'body' => is_string($body) ? $body : (string) json_encode($body)];
        if (str_ends_with($url, '/git/ref/heads/main')) {
            return $ok(['object' => ['sha' => $commit]]);
        }
        if (preg_match('~/git/trees/([0-9a-f]{40})(\?recursive=1)?$~', $url, $match) === 1 && !in_array($match[1], $gone, true)) {
            // Der Ordner DOC trägt in dieser Attrappe dieselbe Kennung wie sein Commit.
            return $ok(isset($match[2])
                ? ['truncated' => false, 'tree' => array_map(static fn (string $path, string $text): array => ['path' => $path, 'type' => 'blob', 'mode' => '100644', 'size' => strlen($text), 'sha' => $blob($text)], array_keys($trees[$match[1]]), $trees[$match[1]])]
                : ['tree' => [['path' => 'DOC', 'type' => 'tree', 'sha' => $match[1]]]]);
        }
        if (preg_match('~^https://raw\.githubusercontent\.com/a/b/([0-9a-f]{40})/DOC/(.+)$~', $url, $match) === 1) {
            return $ok($trees[$match[1]][rawurldecode($match[2])]);
        }

        return ['success' => false, 'status' => 404];
    };
    $sync = static fn (): array => (new DocumentationGithubSync($root, $docs, $url, new DocumentationSyncFilesystem($root, $docs, sys_get_temp_dir()), $get, $root . '/CMS'))->sync();
    $read = static function (string $base): array {
        $files = [];
        foreach (is_dir($base) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) : [] as $item) {
            $files[substr($item->getPathname(), strlen($base) + 1)] = (string) file_get_contents($item->getPathname());
        }
        unset($files['.sync.json']);
        ksort($files);

        return $files;
    };
    $saved = static fn (): array => array_map(static fn (array $folder): array => $folder['changed'], \CMS\Services\Update\OwnFileKeeper::folders($root . '/CMS'));

    // Erster Abruf in einen Ordner, den der Betreiber selbst angelegt hat.
    file_put_contents($docs . '/a.md', 'mein A');
    file_put_contents($docs . '/b.md', 'B1');
    file_put_contents($docs . '/eigen/notiz.txt', 'Notiz');
    $result = $sync();
    T::check($result['success'], 'erster Abruf', (string) ($result['error'] ?? ''));
    T::same(['a.md' => 'A1', 'b.md' => 'B1', 'c/d.md' => 'D1', 'c/e.md' => 'E1', 'eigen/notiz.txt' => 'Notiz'], $read($docs), 'ohne Liste: Eigenes bleibt, Dokumente sind da');
    T::same([['DOC/' . 'a.md']], $saved(), 'gleichnamige eigene Datei gesichert, gleiche Datei nicht');
    $folder = \CMS\Services\Update\OwnFileKeeper::folders($root . '/CMS')[0]['path'] ?? '';
    T::same('mein A', @file_get_contents($root . '/CMS/' . $folder . '/geaendert/DOC/' . 'a.md'), 'Inhalt der eigenen Fassung erhalten');
    T::check(str_contains((string) ($result['message'] ?? ''), $folder) && $folder !== '', 'Meldung nennt die Ablage', (string) ($result['message'] ?? ''));

    // Zweiter Stand: a.md geändert, c/ entfernt. d.md ist unverändert, e.md hat der Betreiber angepasst.
    $commit = str_repeat('2', 40);
    $trees[$commit] = ['a.md' => 'A2', 'b.md' => 'B1'];
    file_put_contents($docs . '/c/e.md', 'mein E');
    $sync();
    T::same(['a.md' => 'A2', 'b.md' => 'B1', 'c/e.md' => 'mein E', 'eigen/notiz.txt' => 'Notiz'], $read($docs), 'entfernt wird nur das unveränderte Dokument');
    T::same(1, count($saved()), 'unveränderte alte Fassung wird ohne Sicherung ersetzt');
    unlink($docs . '/c/e.md');
    rmdir($docs . '/c');

    // Stand eines Abrufs bis 4.5.0: Commit ja, Dateiliste nein. Die Liste wird zum alten Commit nachgeholt.
    $commit = str_repeat('3', 40);
    $trees[$commit] = ['a.md' => 'A3'];
    $old = (string) json_encode(['commit' => str_repeat('2', 40), 'synced_at' => time(), 'open' => 0]);
    file_put_contents($docs . '/.sync.json', $old);
    $sync();
    T::same(['a.md' => 'A3', 'eigen/notiz.txt' => 'Notiz'], $read($docs), 'alter Stand ohne Liste: entferntes Dokument weg, Eigenes bleibt');
    T::same(1, count($saved()), 'alter Stand ohne Liste: nichts unnötig gesichert');

    // Alter Commit nicht mehr abrufbar: nichts raten, also sichern und stehen lassen.
    $gone[] = $commit;
    file_put_contents($docs . '/b.md', 'B1');
    file_put_contents($docs . '/.sync.json', str_replace('2222', '3333', $old));
    $commit = str_repeat('4', 40);
    $trees[$commit] = ['a.md' => 'A4'];
    $sync();
    T::same(['a.md' => 'A4', 'b.md' => 'B1', 'eigen/notiz.txt' => 'Notiz'], $read($docs), 'Herkunft unbekannt: nichts gelöscht');
    T::same(2, count($saved()), 'Herkunft unbekannt: alte Fassung gesichert');

    // Eigener Ordner heißt wie ein neues Dokument.
    $commit = str_repeat('5', 40);
    $trees[$commit] = ['a.md' => 'A5', 'eigen' . '.md' => 'x'];
    mkdir($docs . '/eigen.md');
    $before = $read($docs);
    $result = $sync();
    T::check(!$result['success'] && str_contains((string) $result['error'], 'eigen.md'), 'gleichnamiger Ordner: Abbruch mit Hinweis', (string) ($result['error'] ?? 'Erfolg'));
    T::same($before, $read($docs), 'gleichnamiger Ordner: nichts geändert');

    exec('rm -rf ' . escapeshellarg($root));
});

T::run('4.3.11: Doku-Sync nimmt nur GitHub-Archivadressen', static function () : void {
    $parse = static function (string $url): ?string {
        try {
            return implode('|', DocumentationGithubSync::parseRepository($url));
        } catch (RuntimeException) {
            return null;
        }
    };
    T::same('a|b|main', $parse('https://codeload.github.com/a/b/zip/refs/heads/main'), 'codeload');
    T::same('a|b|feature/x', $parse('https://codeload.github.com/a/b/zip/refs/heads/feature/x'), 'Branch mit Schrägstrich');
    T::same('a|b|main', $parse('https://github.com/a/b/zipball/main'), 'zipball');
    foreach (['http://codeload.github.com/a/b/zip/refs/heads/main', 'https://example.org/a/b/zip/refs/heads/main', 'https://codeload.github.com/a/b/zip/refs/heads/../x',
        'https://codeload.github.com/a/../zip/refs/heads/main', 'https://u:p@codeload.github.com/a/b/zip/refs/heads/main', 'https://codeload.github.com/a/b/zip/refs/heads/main?x=1',
        'https://codeload.github.com/a/b/zip/refs/heads/', ''] as $url) {
        T::same(null, $parse($url), 'abgelehnt: ' . $url);
    }
});
