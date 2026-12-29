<?php
declare(strict_types=1);

/**
 * Dokumentation von GitHub laden (4.3.11): Umfang, Prüfsummen, Übernahme unveränderter Dateien, Fehlerfälle. Ohne Netz.
 */

require_once ABSPATH . 'admin/modules/system/DocumentationSyncFilesystem.php';
require_once ABSPATH . 'admin/modules/system/DocumentationGithubSync.php';

T::run('4.3.11: Doku-Sync lädt nur DOC/, prüft jede Datei und ersetzt den Ordner erst am Ende', static function (): void {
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
    $sync = static fn (): array => (new DocumentationGithubSync($root, $root . '/DOC', $url, new DocumentationSyncFilesystem($root, $root . '/DOC', sys_get_temp_dir()), $get))->sync();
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
    file_put_contents($root . '/DOC/' . 'alt.md', 'weg');
    $requests = [];
    $result = $sync();
    T::check(str_contains((string) $result['message'], 'davon 1 neu oder geändert, 1 entfernt') && count($requests) === 4, 'nur die geänderte Datei geladen', (string) $result['message']);
    T::same('# Neu', file_get_contents($root . '/DOC/README.md'), 'neuer Inhalt aktiv');
    T::same($complete, $files(), 'entfernte Datei weg, Sicherung aufgeräumt');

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
