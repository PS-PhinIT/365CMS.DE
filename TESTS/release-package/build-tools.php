<?php
/**
 * Release-Werkzeuge (Audit 4.3.6 UPD-08, UPD-09): build-public.php prüft alle Eingaben, bevor es den Ausgabeordner
 * anfasst, und tauscht ihn erst am Ende; build-release.php --check vergleicht die Prüfsumme des Update-Pakets mit allen
 * Manifesten. Arbeitet mit Kopien des veröffentlichten Stands (RELEASE/PUBLIC) in einem temporären Verzeichnis. Die
 * UPD-09-Prüfung läuft zusätzlich an einem erzeugten Release mit einer git-Attrappe, also auch ohne git (Docker cms-php).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/release-package/build-tools.php [-v]
 * (von TESTS/release-package/run.php mit aufgerufen)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
T::$verbose = in_array('-v', $argv ?? [], true);

$repo = dirname(__DIR__, 2);
$work = sys_get_temp_dir() . '/cms-release-tools-' . getmypid() . '-' . bin2hex(random_bytes(3));
mkdir($work, 0775, true);
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($work)));

preg_match("/const CURRENT = '(\\d+\\.\\d+\\.\\d+)'/", (string) file_get_contents($repo . '/CMS/core/Version.php'), $m);
$version = $m[1] ?? '';
$publicCore = $repo . '/RELEASE/PUBLIC/core/365cms/';

/** Inhalt eines Ordners als Pfad → SHA-256. */
function toolsTree(string $dir): array
{
    $tree = [];
    if (!is_dir($dir)) {
        return $tree;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        $tree[substr($file->getPathname(), strlen($dir) + 1)] = hash_file('sha256', $file->getPathname());
    }
    ksort($tree);

    return $tree;
}

/** @return array{code: int, output: string} */
function toolsRun(string $script, array $args, string $cwd): array
{
    $command = 'cd ' . escapeshellarg($cwd) . ' && ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
    exec($command, $output, $code);

    return ['code' => $code, 'output' => implode("\n", $output)];
}

/** Release-Verzeichnis wie nach build-release.php: Manifest aus dem Vollpaket, Update- und Vollpaket. */
function toolsReleaseDir(string $dir, string $publicCore, string $version, bool $full = true, bool $manifest = true): string
{
    @mkdir($dir, 0775, true);
    copy($publicCore . '365CMS-' . $version . '-update.zip', $dir . '/365CMS-' . $version . '-update.zip');
    if ($full) {
        copy($publicCore . '365CMS-' . $version . '-full.zip', $dir . '/365CMS-' . $version . '-full.zip');
    }
    if ($manifest) {
        $zip = new ZipArchive();
        $zip->open($publicCore . '365CMS-' . $version . '-full.zip');
        file_put_contents($dir . '/365CMS-' . $version . '-update.json', (string) $zip->getFromName('365CMS-' . $version . '/365CMS-' . $version . '-update.json'));
        $zip->close();
    }

    return $dir;
}

T::run('Audit 4.3.6 UPD-09 (ohne Git): build-release.php --check an einem erzeugten Release prüft alle Manifeste', static function () use ($work, $repo): void {
    // Unabhängig vom Git-Stand und vom git-Programm (im Docker-Image cms-php fehlt es): ein kleines Release wird aus einem
    // erzeugten Stand gebaut. `git archive` übernimmt eine Attrappe im PATH, die den Arbeitsstand als tar liefert.
    $root = $work . '/synthetic';
    $out = $root . '/RELEASE';
    $bin = $work . '/fake-bin';
    @mkdir($bin, 0775, true);
    file_put_contents($bin . '/git', "#!/bin/sh\n# Attrappe: git -C <dir> archive --format=tar <ref> <pfade>\n"
        . "[ \"\$1\" = \"-C\" ] && [ \"\$3\" = \"archive\" ] && [ \"\$4\" = \"--format=tar\" ] || { echo \"git-Attrappe: nicht unterstützt: \$*\" >&2; exit 2; }\n"
        . "dir=\$2; shift 5\ncd \"\$dir\" || exit 2\nexec tar -cf - \"\$@\"\n");
    chmod($bin . '/git', 0755);
    $v = '9.8.7';
    $files = [
        'CMS/core/Version.php' => "<?php\nfinal class Version\n{\n    public const CURRENT = '" . $v . "';\n}\n",
        'CMS/core/SchemaManager.php' => "<?php\nconst SCHEMA_VERSION = 'v99';\n",
        'CMS/core/MigrationManager.php' => "<?php\nconst SCHEMA_VERSION = 'v99';\n",
        'CMS/core/core-root-entries.json' => json_encode(['format' => 1, 'entries' => ['.htaccess', 'cli.php', 'core', 'index.php'], 'obsolete' => []]),
        'CMS/update.json' => json_encode(['version' => $v, 'released' => '2026-12-28', 'schema_version' => 'v99'], JSON_PRETTY_PRINT) . "\n",
        'CMS/.htaccess' => "RewriteRule ^(?:config\\.php|cli\\.php|update-recover\\.php)$ - [F,L]\n",
        'CMS/cli.php' => "<?php\n",
        'CMS/index.php' => "<?php\necho 'x';\n",
        'CMS/config/.htaccess' => "Require all denied\n",
        'README.md' => "# Test\n",
        'Changelog.md' => "## [" . $v . "] - 2026-12-28\n\n- Test\n",
        'LICENSE' => "MIT\n",
        'CODE_OF_CONDUCT.md' => "-\n",
        'RELEASE/README-' . $v . '.md' => "# " . $v . "\n",
    ];
    foreach ($files as $path => $content) {
        @mkdir(dirname($root . '/' . $path), 0775, true);
        file_put_contents($root . '/' . $path, $content);
    }
    $tool = static function (array $args) use ($repo, $root, $bin): array {
        exec('cd ' . escapeshellarg($root) . ' && PATH=' . escapeshellarg($bin) . ':"$PATH" ' . escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg($repo . '/RELEASE/tools/build-release.php') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $output, $code);

        return ['code' => $code, 'output' => implode("\n", $output)];
    };
    $build = $tool(['--ref=v' . $v, '--out=' . $out]);
    T::check($build['code'] === 0 && is_file($out . '/365CMS-' . $v . '-update.zip') && is_file($out . '/365CMS-' . $v . '-full.zip'), 'Release aus dem erzeugten Stand gebaut', $build['output']);
    // Zeit aus Datum und Version, kurz nach Mitternacht: Dateien aus der Zukunft übergeht OPcache.
    $zip = new ZipArchive();
    $zip->open($out . '/365CMS-' . $v . '-update.zip');
    T::same('2026-12-28 00:16:14', date('Y-m-d H:i:s', (int) ($zip->statName('CMS/index.php')['mtime'] ?? 0)), 'Zeit der Einträge kurz nach Mitternacht');
    $zip->close();
    // 4.4.3 (V50-54): Prüfsummenliste in beiden Paketen, vollständig, ohne sich selbst.
    $lists = [];
    foreach (['update' => 'CMS/', 'full' => '365CMS-' . $v . '/CMS/'] as $kind => $prefix) {
        $zip = new ZipArchive();
        $zip->open($out . '/365CMS-' . $v . '-' . $kind . '.zip');
        $lists[$kind] = (string) $zip->getFromName($prefix . 'core/checksums.sha256');
        if ($kind === 'update') {
            $expected = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_starts_with($name, 'CMS/') && !str_ends_with($name, '/') && $name !== 'CMS/core/checksums.sha256') {
                    $expected[] = hash('sha256', (string) $zip->getFromIndex($i)) . '  ' . substr($name, 4);
                }
            }
        }
        $zip->close();
    }
    $listed = array_filter(explode("\n", $lists['update']), static fn (string $line): bool => $line !== '' && $line[0] !== '#');
    sort($expected);
    sort($listed);
    T::check($expected !== [] && $expected === $listed && str_ends_with($lists['update'], '# 365CMS ' . $v . "\n"), 'Prüfsummenliste nennt jede Datei des Update-Pakets', $lists['update']);
    T::check($lists['full'] === $lists['update'], 'Vollpaket enthält dieselbe Liste');
    $updateHash = (string) @hash_file('sha256', $out . '/365CMS-' . $v . '-update.zip');
    $localManifest = $out . '/365CMS-' . $v . '-update.json';
    $feed = $out . '/PUBLIC/core/365cms/update.json';
    @mkdir(dirname($feed), 0775, true);
    file_put_contents($feed, json_encode(['version' => $v, 'checksum_sha256' => $updateHash, 'package_url' => 'https://example.test/365CMS-' . $v . '-update.zip'], JSON_PRETTY_PRINT) . "\n");
    $check = static fn (): array => $tool(['--check=' . $v, '--ref=v' . $v, '--out=' . $out]);
    $wrong = static function (string $file, string $hash): string {
        $original = (string) file_get_contents($file);
        $data = json_decode($original, true);
        $data['checksum_sha256'] = $hash;
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        return $original;
    };

    $run = $check();
    T::check($run['code'] === 0 && str_contains($run['output'], 'Pakete entsprechen dem Stand'), 'stimmige Manifeste: --check besteht', $run['output']);

    $original = $wrong($feed, str_repeat('f', 64));
    $run = $check();
    T::check($run['code'] === 1 && str_contains($run['output'], 'PUBLIC/core/365cms/update.json: checksum_sha256 passt nicht'), 'lokales Manifest vorhanden, Marketplace-Feed mit falscher Prüfsumme: --check schlägt fehl (bis 4.3.5 bestanden)', $run['output']);
    file_put_contents($feed, $original);

    $original = $wrong($root . '/CMS/update.json', str_repeat('d', 64));
    $run = $check();
    T::check($run['code'] === 1 && str_contains($run['output'], 'CMS/update.json: checksum_sha256 passt nicht'), 'CMS/update.json mit falscher Prüfsumme: --check schlägt fehl', $run['output']);
    file_put_contents($root . '/CMS/update.json', $original);

    $original = $wrong($localManifest, str_repeat('e', 64));
    $run = $check();
    T::check($run['code'] === 1 && str_contains($run['output'], 'RELEASE/365CMS-' . $v . '-update.json: checksum_sha256 passt nicht'), 'lokales Manifest mit falscher Prüfsumme: eigene Meldung', $run['output']);
    file_put_contents($localManifest, $original);

    // Ohne lokales Manifest: Manifest aus dem Vollpaket, der Feed wird trotzdem geprüft.
    unlink($localManifest);
    $run = $check();
    T::check($run['code'] === 0, 'ohne lokales Manifest: --check besteht', $run['output']);
    $wrong($feed, str_repeat('f', 64));
    $run = $check();
    T::check($run['code'] === 1 && str_contains($run['output'], 'PUBLIC/core/365cms/update.json: checksum_sha256 passt nicht'), 'ohne lokales Manifest: falscher Feed fällt auf', $run['output']);
});

if ($version === '' || !is_file($publicCore . '365CMS-' . $version . '-full.zip') || !class_exists(ZipArchive::class)) {
    T::info('übersprungen: Pakete ' . $version . ' unter RELEASE/PUBLIC/core/365cms/ oder ZipArchive fehlen');
    T::finish();
}

$buildPublic = $repo . '/RELEASE/tools/build-public.php';
$published = toolsTree($repo . '/RELEASE/PUBLIC');

T::run('Audit 4.3.6 UPD-08: build-public.php lässt PUBLIC bei fehlenden Eingaben unverändert', static function () use ($work, $buildPublic, $repo, $publicCore, $version, $published): void {
    $out = $work . '/out-missing';
    exec('cp -r ' . escapeshellarg($repo . '/RELEASE/PUBLIC') . ' ' . escapeshellarg($out));
    @mkdir($work . '/rel-empty', 0775, true);

    $run = toolsRun($buildPublic, ['--keep-catalog', '--core-version=' . $version, '--release-dir=' . $work . '/rel-empty', '--out=' . $out], $repo);
    T::check($run['code'] === 1 && str_contains($run['output'], 'Datei fehlt: ' . $work . '/rel-empty/365CMS-' . $version . '-update.json'), 'ohne Core-Manifest: Exit 1 mit Meldung', $run['output']);
    T::same($published, toolsTree($out), 'ohne Core-Manifest: PUBLIC unverändert (bis 4.3.5 gelöscht bis auf README.md)');

    $noFull = toolsReleaseDir($work . '/rel-nofull', $publicCore, $version, false);
    $run = toolsRun($buildPublic, ['--keep-catalog', '--core-version=' . $version, '--release-dir=' . $noFull, '--out=' . $out], $repo);
    T::check($run['code'] === 1 && str_contains($run['output'], 'Vollpaket fehlt'), 'ohne Vollpaket: Exit 1 (bis 4.3.5 still ohne full.zip gebaut)', $run['output']);
    T::same($published, toolsTree($out), 'ohne Vollpaket: PUBLIC unverändert');

    $bad = toolsReleaseDir($work . '/rel-badsum', $publicCore, $version);
    $manifest = json_decode((string) file_get_contents($bad . '/365CMS-' . $version . '-update.json'), true);
    $manifest['checksum_sha256'] = str_repeat('0', 64);
    file_put_contents($bad . '/365CMS-' . $version . '-update.json', json_encode($manifest));
    $run = toolsRun($buildPublic, ['--keep-catalog', '--core-version=' . $version, '--release-dir=' . $bad, '--out=' . $out], $repo);
    T::check($run['code'] === 1 && str_contains($run['output'], 'checksum_sha256'), 'falsche Prüfsumme im Manifest: Exit 1', $run['output']);
    T::same($published, toolsTree($out), 'falsche Prüfsumme: PUBLIC unverändert');

    $seed = $work . '/seed-broken';
    @mkdir($seed, 0775, true);
    file_put_contents($seed . '/catalog.json', json_encode(['items' => [['type' => 'plugin', 'slug' => 'demo', 'version' => '1.0.0', 'package' => 'plugins/demo/demo-1.0.0.zip', 'package_sha256' => str_repeat('a', 64), 'is_published' => true]]]));
    $run = toolsRun($buildPublic, ['--seed=' . $seed, '--core-version=' . $version, '--release-dir=' . toolsReleaseDir($work . '/rel-ok1', $publicCore, $version), '--out=' . $out], $repo);
    T::check($run['code'] === 1 && str_contains($run['output'], 'Paket aus dem Seed-Katalog fehlt'), 'Seed mit fehlendem Paket: Exit 1 vor dem Löschen', $run['output']);
    T::same($published, toolsTree($out), 'Seed mit fehlendem Paket: PUBLIC unverändert');
    T::same([], glob($work . '/out-missing.*') ?: [], 'kein Arbeitsverzeichnis übrig');
});

T::run('Audit 4.3.6 UPD-08: build-public.php baut denselben Stand neu (Tausch am Ende), --no-full ohne Vollpaket', static function () use ($work, $buildPublic, $repo, $publicCore, $version, $published): void {
    $out = $work . '/out-rebuild';
    exec('cp -r ' . escapeshellarg($repo . '/RELEASE/PUBLIC') . ' ' . escapeshellarg($out));
    $run = toolsRun($buildPublic, ['--keep-catalog', '--core-version=' . $version, '--release-dir=' . toolsReleaseDir($work . '/rel-ok2', $publicCore, $version), '--out=' . $out], $repo);
    T::check($run['code'] === 0, 'Neubau mit allen Eingaben', $run['output']);
    T::same($published, toolsTree($out), 'gleiches Ergebnis wie der veröffentlichte Stand');
    T::same([], array_merge(glob($work . '/out-rebuild.build-*') ?: [], glob($work . '/out-rebuild.old-*') ?: []), 'Arbeits- und Altverzeichnis entfernt');

    $run = toolsRun($buildPublic, ['--keep-catalog', '--no-full', '--core-version=' . $version, '--release-dir=' . toolsReleaseDir($work . '/rel-nofull2', $publicCore, $version, false), '--out=' . $out], $repo);
    $feed = json_decode((string) @file_get_contents($out . '/core/365cms/update.json'), true);
    T::check($run['code'] === 0 && ($feed['full_package_url'] ?? null) === '' && !is_file($out . '/core/365cms/365CMS-' . $version . '-full.zip'), '--no-full: Feed ohne Vollpaket', $run['output']);
    T::same(true, is_file($out . '/README.md'), 'README.md bleibt');
});

T::run('Audit 4.3.6 UPD-09: build-release.php --check vergleicht die Prüfsumme mit allen Manifesten', static function () use ($work, $repo, $publicCore, $version): void {
    $ref = trim((string) shell_exec('git -C ' . escapeshellarg($repo) . ' log -1 --format=%H -- ' . escapeshellarg('RELEASE/PUBLIC/core/365cms/365CMS-' . $version . '-update.zip') . ' 2>/dev/null'));
    $readme = $ref !== '' ? shell_exec('git -C ' . escapeshellarg($repo) . ' show ' . escapeshellarg($ref . ':RELEASE/README-' . $version . '.md') . ' 2>/dev/null') : null;
    if ($ref === '' || !is_string($readme)) {
        // Das Verhalten prüft „UPD-09 (ohne Git)“ immer; hier zusätzlich am echten Release, wenn git verfügbar ist.
        T::info('übersprungen: kein Git-Stand des Release ' . $version . ' (Prüfung am erzeugten Release lief)');

        return;
    }
    $out = $work . '/check-out';
    @mkdir($out . '/PUBLIC/core/365cms', 0775, true);
    file_put_contents($out . '/README-' . $version . '.md', $readme);
    foreach (['-update.zip', '-full.zip'] as $suffix) {
        copy($publicCore . '365CMS-' . $version . $suffix, $out . '/PUBLIC/core/365cms/365CMS-' . $version . $suffix);
    }
    copy($publicCore . 'update.json', $out . '/PUBLIC/core/365cms/update.json');
    $check = static fn (): array => toolsRun($repo . '/RELEASE/tools/build-release.php', ['--check=' . $version, '--ref=' . $ref, '--out=' . $out], $repo);

    $run = $check();
    T::check($run['code'] === 0 && str_contains($run['output'], 'Pakete entsprechen dem Stand'), 'stimmige Manifeste: --check besteht', $run['output']);

    $feed = json_decode((string) file_get_contents($out . '/PUBLIC/core/365cms/update.json'), true);
    $feed['checksum_sha256'] = str_repeat('f', 64);
    file_put_contents($out . '/PUBLIC/core/365cms/update.json', json_encode($feed));
    $run = $check();
    T::check($run['code'] === 1 && str_contains($run['output'], 'PUBLIC/core/365cms/update.json: checksum_sha256 passt nicht'), 'Marketplace-Feed mit falscher Prüfsumme: --check schlägt fehl (bis 4.3.5 bestanden)', $run['output']);
    copy($publicCore . 'update.json', $out . '/PUBLIC/core/365cms/update.json');

    // Lokales Manifest unter RELEASE/ mit falscher Prüfsumme (Vollpaket und Update-Paket ebenfalls lokal).
    $local = toolsReleaseDir($out, $publicCore, $version);
    $manifest = json_decode((string) file_get_contents($local . '/365CMS-' . $version . '-update.json'), true);
    $manifest['checksum_sha256'] = str_repeat('e', 64);
    file_put_contents($local . '/365CMS-' . $version . '-update.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    $run = $check();
    T::check($run['code'] === 1 && str_contains($run['output'], '365CMS-' . $version . '-update.json: checksum_sha256 passt nicht'), 'lokales Manifest mit falscher Prüfsumme: eigene Meldung', $run['output']);

    $source = (string) file_get_contents($repo . '/RELEASE/tools/build-release.php');
    T::check(str_contains($source, "'CMS/update.json' => \$root . '/CMS/update.json'"), 'CMS/update.json gehört zu den geprüften Manifesten');
});

T::run('Audit 4.3.6 UPD-01: build-release.php prüft core/core-root-entries.json gegen das Update-Paket', static function () use ($repo): void {
    $source = (string) file_get_contents($repo . '/RELEASE/tools/build-release.php');
    T::check(str_contains($source, "\$need('CMS/core/core-root-entries.json')") && str_contains($source, 'passt nicht zum Update-Paket: fehlt'), 'releaseValidate() vergleicht das Manifest mit der obersten Ebene des Pakets');
});

T::finish();
