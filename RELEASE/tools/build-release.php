<?php
/**
 * Baut die Release-Pakete des Core unter RELEASE/ aus einem Git-Stand (seit 4.3.0; die Pakete bis 4.2.24 wurden von Hand
 * nach denselben Regeln gebaut, siehe Prüfung mit --check).
 *
 *   365CMS-<version>-update.zip      Code unter CMS/ (versionierte Dateien) ohne Laufzeitdaten: ohne config/, config.php,
 *                                    logs/, uploads/, backups/, cache/, private/, marketplace/ und update.json;
 *                                    seit 4.3.8 auch ohne robots.txt (gehört zur einzelnen Website)
 *   365CMS-<version>-update.json     Manifest = CMS/update.json des Stands, checksum_sha256 = Prüfsumme des Update-Pakets
 *   365CMS-<version>-full.zip        unter 365CMS-<version>/: dieselben Dateien, dazu die Schutzdateien der Laufzeitordner
 *                                    (.htaccess, index.html, .gitkeep, .gitignore), das Manifest, README-<version>.md aus
 *                                    RELEASE/, README.md, Changelog.md, LICENSE und CODE_OF_CONDUCT.md
 *   365CMS-<version>-SHA256SUMS.txt  Prüfsummen von Update-Paket, Vollpaket und Manifest
 *
 * Alle Einträge tragen das Veröffentlichungsdatum (`released` im Manifest, kurz nach 00:00 Uhr) und keine Verzeichniseinträge; zwei
 * Läufe mit demselben Stand ergeben dieselben Inhalte. Vor dem Schreiben prüft das Werkzeug den Stand: Version in
 * `Version::CURRENT`, `CMS/update.json` und Changelog gleich, Schema in SchemaManager, MigrationManager und Manifest gleich,
 * `cli.php` im Paket und von `CMS/.htaccess` gesperrt, `RELEASE/README-<version>.md` vorhanden, seit 4.3.6
 * `CMS/core/core-root-entries.json` = oberste Ebene des Update-Pakets. CMS/update.json bekommt
 * danach die Prüfsumme (die Datei ist nicht Teil des Update-Pakets).
 *
 * Aufruf (nur CLI, aus dem Repository-Root):
 *   php RELEASE/tools/build-release.php [--ref=HEAD] [--out=RELEASE]
 *   php RELEASE/tools/build-release.php --check=<version> [--ref=<commit>]   vorhandene Pakete gegen den Stand prüfen
 *
 * Seit 4.3.4 werden nur die Kopien in RELEASE/PUBLIC/core/365cms/ (build-public.php) und RELEASE/README-<version>.md
 * committet, die Dateien 365CMS-<version>-* unter RELEASE/ nicht (.gitignore). Fehlen sie, prüft --check die Pakete in
 * RELEASE/PUBLIC/core/365cms/ und liest das Manifest aus dem Vollpaket. Seit 4.3.6 vergleicht --check immer die
 * SHA-256 des Update-Pakets mit `checksum_sha256` aller vorhandenen Manifeste der Version (RELEASE/, Vollpaket,
 * RELEASE/PUBLIC/core/365cms/update.json und manifest.json, CMS/update.json).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

const RELEASE_RUNTIME_DIRS = ['config', 'logs', 'uploads', 'backups', 'cache', 'private', 'marketplace'];
const RELEASE_GUARD_FILES = ['.htaccess', 'index.html', '.gitkeep', '.gitignore'];
/** Dateien einer einzelnen Website: im Repository erlaubt, in keinem Paket (würden die Datei der Installation überschreiben). */
const RELEASE_SITE_FILES = ['CMS/robots.txt'];
/** Nur in den Paketen, nicht im Repository (4.4.3, V50-54). */
const RELEASE_CHECKSUMS = 'CMS/core/checksums.sha256';
const RELEASE_ROOT_FILES = ['README.md', 'Changelog.md', 'LICENSE', 'CODE_OF_CONDUCT.md'];

$options = getopt('', ['ref:', 'out:', 'check:']);
$root = getcwd() ?: '.';
$ref = (string) ($options['ref'] ?? 'HEAD');
$out = rtrim((string) ($options['out'] ?? $root . '/RELEASE'), '/');

try {
    if (isset($options['check'])) {
        $report = releaseCheck($root, $ref, (string) $options['check'], $out);
        echo $report, PHP_EOL;
        exit(0);
    }
    echo releaseBuild($root, $ref, $out), PHP_EOL;
    exit(0);
} catch (RuntimeException $e) {
    fwrite(STDERR, 'build-release: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

/**
 * Dateien des Stands: Pfad → Inhalt (nur CMS/ und die Root-Dateien).
 *
 * @return array<string, string>
 */
function releaseTree(string $root, string $ref): array
{
    $tmp = sys_get_temp_dir() . '/cms-build-release-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($tmp, 0700, true);
    try {
        $command = 'git -C ' . escapeshellarg($root) . ' archive --format=tar ' . escapeshellarg($ref) . ' CMS ' . implode(' ', array_map('escapeshellarg', RELEASE_ROOT_FILES))
            . ' | tar -x -C ' . escapeshellarg($tmp);
        exec($command . ' 2>&1', $output, $code);
        if ($code !== 0 || !is_dir($tmp . '/CMS')) {
            throw new RuntimeException('git archive ' . $ref . ' fehlgeschlagen: ' . implode(' ', $output));
        }
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $item) {
            if ($item->isFile() && !$item->isLink()) {
                $files[substr($item->getPathname(), strlen($tmp) + 1)] = (string) file_get_contents($item->getPathname());
            }
        }
        $files = array_diff_key($files, array_flip(RELEASE_SITE_FILES));
        ksort($files, SORT_STRING);

        return $files;
    } finally {
        exec('rm -rf ' . escapeshellarg($tmp));
    }
}

/** Gehört die Datei ins Update-Paket? */
function releaseInUpdate(string $path): bool
{
    if (!str_starts_with($path, 'CMS/') || in_array($path, ['CMS/config.php', 'CMS/update.json'], true)) {
        return false;
    }
    $top = explode('/', substr($path, 4), 2)[0];

    return !in_array($top, RELEASE_RUNTIME_DIRS, true);
}

/** Schutzdatei eines Laufzeitordners (nur im Vollpaket)? */
function releaseIsGuard(string $path): bool
{
    $parts = explode('/', $path);

    return count($parts) === 3 && $parts[0] === 'CMS' && in_array($parts[1], RELEASE_RUNTIME_DIRS, true) && in_array($parts[2], RELEASE_GUARD_FILES, true);
}

/**
 * Prüft den Stand vor dem Bau.
 *
 * @param array<string, string> $files
 * @return array{version: string, schema: string, manifest: array<string, mixed>, released: string}
 */
function releaseValidate(array $files, string $root, string $out): array
{
    $need = static function (string $path) use ($files): string {
        if (!isset($files[$path])) {
            throw new RuntimeException($path . ' fehlt im Stand.');
        }

        return $files[$path];
    };
    if (preg_match("/public const CURRENT = '(\\d+\\.\\d+\\.\\d+)';/", $need('CMS/core/Version.php'), $m) !== 1) {
        throw new RuntimeException('Version::CURRENT ist nicht lesbar.');
    }
    $version = $m[1];
    $manifest = json_decode($need('CMS/update.json'), true);
    if (!is_array($manifest) || ($manifest['version'] ?? '') !== $version) {
        throw new RuntimeException('CMS/update.json nennt nicht die Version ' . $version . '.');
    }
    $released = (string) ($manifest['released'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $released) !== 1) {
        throw new RuntimeException('CMS/update.json: released fehlt oder ist kein Datum.');
    }
    if (!str_contains($need('Changelog.md'), '## [' . $version . '] - ' . $released)) {
        throw new RuntimeException('Changelog.md hat keinen Abschnitt „## [' . $version . '] - ' . $released . '“.');
    }
    $schema = null;
    foreach (['CMS/core/SchemaManager.php', 'CMS/core/MigrationManager.php'] as $path) {
        if (preg_match("/SCHEMA_VERSION = '(v\\d+)'/", $need($path), $s) !== 1 || ($schema !== null && $schema !== $s[1])) {
            throw new RuntimeException('SCHEMA_VERSION in ' . $path . ' fehlt oder weicht ab.');
        }
        $schema = $s[1];
    }
    if (($manifest['schema_version'] ?? '') !== $schema) {
        throw new RuntimeException('CMS/update.json nennt nicht das Schema ' . $schema . '.');
    }
    if (!isset($files['CMS/cli.php']) || preg_match('/RewriteRule \^\(\?:config\\\\\.php\|cli\\\\\.php\|/', $need('CMS/.htaccess')) !== 1) {
        throw new RuntimeException('cli.php fehlt im Stand oder CMS/.htaccess sperrt sie nicht.');
    }
    if (!is_file($out . '/README-' . $version . '.md')) {
        throw new RuntimeException('RELEASE/README-' . $version . '.md fehlt.');
    }
    // Audit 4.3.6 UPD-01: core/core-root-entries.json nennt genau die oberste Ebene des Update-Pakets; nur diese Einträge
    // (und die unter `obsolete`) entfernt der Updater im CMS-Root.
    $rootManifest = json_decode($need('CMS/core/core-root-entries.json'), true);
    $packaged = [];
    foreach (array_keys($files) as $path) {
        if (releaseInUpdate($path)) {
            $packaged[explode('/', substr($path, 4), 2)[0]] = true;
        }
    }
    $listed = is_array($rootManifest) && is_array($rootManifest['entries'] ?? null) ? array_map('strval', $rootManifest['entries']) : [];
    $packaged = array_keys($packaged);
    sort($packaged);
    sort($listed);
    if ($listed !== $packaged) {
        throw new RuntimeException('CMS/core/core-root-entries.json (entries) passt nicht zum Update-Paket: fehlt '
            . (implode(', ', array_diff($packaged, $listed)) ?: '–') . ', zusätzlich ' . (implode(', ', array_diff($listed, $packaged)) ?: '–') . '.');
    }

    return ['version' => $version, 'schema' => $schema, 'manifest' => $manifest, 'released' => $released];
}

/** @param array<string, string> $entries */
function releaseZip(string $file, array $entries, int $mtime): void
{
    @unlink($file);
    $zip = new ZipArchive();
    if ($zip->open($file, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Paket nicht anlegbar: ' . $file);
    }
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
        $zip->setCompressionName($name, ZipArchive::CM_DEFLATE, 9);
        $zip->setMtimeName($name, $mtime);
    }
    if (!$zip->close()) {
        throw new RuntimeException('Paket nicht schreibbar: ' . $file);
    }
}

/** @return array{update: array<string, string>, full: array<string, string>} */
function releaseEntries(array $files, string $version, string $manifestJson, string $readme): array
{
    $update = [];
    $full = [];
    $prefix = '365CMS-' . $version . '/';
    // 4.4.3 (V50-54): Prüfsummen aller Dateien des Update-Pakets für die Dateiprüfung im Admin. Ältere Versionen haben keine.
    if (version_compare($version, '4.4.3', '>=')) {
        $files[RELEASE_CHECKSUMS] = releaseChecksumList($files, $version);
        ksort($files, SORT_STRING);
    }
    foreach ($files as $path => $content) {
        if (releaseInUpdate($path)) {
            $update[$path] = $content;
            $full[$prefix . $path] = $content;
        } elseif (releaseIsGuard($path)) {
            $full[$prefix . $path] = $content;
        } elseif (in_array($path, RELEASE_ROOT_FILES, true)) {
            $full[$prefix . $path] = $content;
        }
    }
    $full[$prefix . '365CMS-' . $version . '-update.json'] = $manifestJson;
    $full[$prefix . 'README-' . $version . '.md'] = $readme;
    ksort($full, SORT_STRING);

    return ['update' => $update, 'full' => $full];
}

/**
 * Liste im Format von `sha256sum`, Pfade ab dem CMS-Verzeichnis, letzte Zeile mit der Version. Gelesen von
 * `CMS\Services\Security\FileIntegrityService`.
 *
 * @param array<string, string> $files
 */
function releaseChecksumList(array $files, string $version): string
{
    unset($files[RELEASE_CHECKSUMS]);
    ksort($files, SORT_STRING);
    $lines = '';
    foreach ($files as $path => $content) {
        if (releaseInUpdate($path)) {
            $lines .= hash('sha256', $content) . '  ' . substr($path, 4) . "\n";
        }
    }

    // Versionen der mitgelieferten Plugins und Themes: Nur eine wirklich andere Fassung bleibt bei der Prüfung außen vor.
    foreach ($files as $path => $content) {
        if (releaseInUpdate($path) && preg_match('#^CMS/((?:plugins|themes)/[a-z0-9_-]+)/update\.json$#', $path, $match) === 1) {
            $lines .= '# ' . $match[1] . ' ' . (string) (json_decode($content, true)['version'] ?? '-') . "\n";
        }
    }

    return $lines . '# 365CMS ' . $version . "\n";
}

function releaseBuild(string $root, string $ref, string $out): string
{
    $files = releaseTree($root, $ref);
    $state = releaseValidate($files, $root, $out);
    $version = $state['version'];
    // Uhrzeit aus der Version (4.5.4 = 00:09:08): Zwei Releases am selben Tag hätten sonst gleiche Zeiten, und `rsync` oder FTP
    // („nur neuere“) überspringen gleich große Dateien wie core/Version.php. Kurz nach Mitternacht, weil OPcache Dateien aus der Zukunft
    // übergeht; zwei Sekunden Abstand, weil ZIP-Archive nicht feiner zählen.
    [, $minor, $patch] = array_map(intval(...), explode('.', $version));
    $mtime = (int) strtotime($state['released'] . ' 00:00:00') + ($minor * 60 + $patch) * 2;
    $base = $out . '/365CMS-' . $version;

    $entries = releaseEntries($files, $version, '', '');
    releaseZip($base . '-update.zip', $entries['update'], $mtime);
    $updateHash = hash_file('sha256', $base . '-update.zip');

    $manifest = $state['manifest'];
    $manifest['checksum_sha256'] = $updateHash;
    $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    file_put_contents($base . '-update.json', $manifestJson);

    $entries = releaseEntries($files, $version, $manifestJson, (string) file_get_contents($out . '/README-' . $version . '.md'));
    releaseZip($base . '-full.zip', $entries['full'], $mtime);

    $sums = '';
    foreach (['-update.zip', '-full.zip', '-update.json'] as $suffix) {
        $sums .= hash_file('sha256', $base . $suffix) . '  365CMS-' . $version . $suffix . "\n";
    }
    file_put_contents($base . '-SHA256SUMS.txt', $sums);

    // Arbeitskopie: Prüfsumme in CMS/update.json (nicht Teil des Update-Pakets, daher ohne Zirkelbezug).
    $working = $root . '/CMS/update.json';
    $current = json_decode((string) file_get_contents($working), true);
    if (is_array($current) && ($current['version'] ?? '') === $version) {
        $current['checksum_sha256'] = $updateHash;
        file_put_contents($working, json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    return sprintf('365CMS %s (Schema %s, %s): update.zip %d Dateien, full.zip %d Dateien, SHA-256 update %s', $version, $state['schema'], $state['released'], count($entries['update']), count($entries['full']), $updateHash);
}

/**
 * Audit 4.3.6 UPD-09: `checksum_sha256` jedes vorhandenen Manifests der Version muss die SHA-256 des Update-Pakets sein.
 * Geprüft werden das Manifest, gegen das das Vollpaket verglichen wird, `RELEASE/365CMS-<version>-update.json`,
 * `RELEASE/PUBLIC/core/365cms/update.json` und `manifest.json` sowie `CMS/update.json` (jeweils nur, wenn sie diese
 * Version nennen).
 *
 * @return list<string>
 */
function releaseChecksumProblems(string $root, string $out, string $version, string $updateHash, string $manifestJson): array
{
    $sources = ['Manifest des Vollpakets' => $manifestJson];
    foreach ([
        basename($out) . '/365CMS-' . $version . '-update.json' => $out . '/365CMS-' . $version . '-update.json',
        'PUBLIC/core/365cms/update.json' => $out . '/PUBLIC/core/365cms/update.json',
        'PUBLIC/core/365cms/manifest.json' => $out . '/PUBLIC/core/365cms/manifest.json',
        'CMS/update.json' => $root . '/CMS/update.json',
    ] as $label => $file) {
        if (is_file($file)) {
            $sources[$label] = (string) file_get_contents($file);
        }
    }
    $problems = [];
    foreach ($sources as $label => $json) {
        $manifest = json_decode($json, true);
        if (!is_array($manifest)) {
            $problems[] = $label . ': kein gültiges JSON';
            continue;
        }
        if (($manifest['version'] ?? null) !== $version) {
            if ($label === 'Manifest des Vollpakets') {
                $problems[] = $label . ': nennt nicht die Version ' . $version;
            }
            continue;
        }
        if (!hash_equals($updateHash, strtolower((string) ($manifest['checksum_sha256'] ?? '')))) {
            $problems[] = $label . ': checksum_sha256 passt nicht zu 365CMS-' . $version . '-update.zip';
        }
    }

    return $problems;
}

/** Vergleicht vorhandene Pakete mit dem Stand: gleiche Dateiliste, gleiche Inhalte (README.md und Changelog.md ausgenommen). */
function releaseCheck(string $root, string $ref, string $version, string $out): string
{
    $files = releaseTree($root, $ref);
    $base = $out . '/365CMS-' . $version;
    if (!is_file($base . '-update.zip') && is_file($out . '/PUBLIC/core/365cms/365CMS-' . $version . '-update.zip')) {
        // Seit 4.3.4 sind nur die Kopien im Marketplace-Upload committet; das Manifest steckt dort im Vollpaket.
        $base = $out . '/PUBLIC/core/365cms/365CMS-' . $version;
    }
    if (is_file($base . '-update.json')) {
        $manifestJson = (string) file_get_contents($base . '-update.json');
    } else {
        $full = new ZipArchive();
        if ($full->open($base . '-full.zip') !== true) {
            throw new RuntimeException('Paket nicht lesbar: ' . $base . '-full.zip');
        }
        $manifestJson = (string) $full->getFromName('365CMS-' . $version . '/365CMS-' . $version . '-update.json');
        $full->close();
        // Das Manifest stammt hier aus dem geprüften Paket selbst: Version und Prüfsumme des Update-Pakets müssen stimmen.
        $manifest = json_decode($manifestJson, true);
        if (!is_array($manifest) || ($manifest['version'] ?? null) !== $version) {
            throw new RuntimeException('Manifest im Vollpaket nennt nicht die Version ' . $version . '.');
        }
        if (($manifest['checksum_sha256'] ?? null) !== hash_file('sha256', $base . '-update.zip')) {
            throw new RuntimeException('Manifest im Vollpaket: checksum_sha256 passt nicht zu ' . basename($base) . '-update.zip.');
        }
    }
    $entries = releaseEntries($files, $version, $manifestJson, (string) @file_get_contents($out . '/README-' . $version . '.md'));
    // Audit 4.3.6 UPD-09: Prüfsumme des Update-Pakets immer gegen alle Manifeste dieser Version prüfen (lokales
    // RELEASE-Manifest, Manifest im Vollpaket, Marketplace-Feed RELEASE/PUBLIC, CMS/update.json). Bis 4.3.5 entfiel der
    // Vergleich, sobald das lokale Manifest vorlag.
    $problems = releaseChecksumProblems($root, $out, $version, (string) hash_file('sha256', $base . '-update.zip'), $manifestJson);
    foreach (['update' => $base . '-update.zip', 'full' => $base . '-full.zip'] as $type => $file) {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            throw new RuntimeException('Paket nicht lesbar: ' . $file);
        }
        $actual = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (!str_ends_with($name, '/')) {
                $actual[$name] = (string) $zip->getFromIndex($i);
            }
        }
        $zip->close();
        $expected = $entries[$type];
        foreach (array_diff_key($expected, $actual) as $name => $_) {
            $problems[] = $type . ': fehlt ' . $name;
        }
        foreach (array_diff_key($actual, $expected) as $name => $_) {
            $problems[] = $type . ': zusätzlich ' . $name;
        }
        foreach (array_intersect_key($actual, $expected) as $name => $content) {
            if ($content !== $expected[$name] && !preg_match('#(^|/)(README\.md|Changelog\.md)$#', $name)) {
                $problems[] = $type . ': Inhalt weicht ab ' . $name;
            }
        }
    }
    if ($problems !== []) {
        throw new RuntimeException(count($problems) . ' Abweichung(en): ' . implode('; ', array_slice($problems, 0, 20)));
    }

    return '365CMS ' . $version . ': Pakete entsprechen dem Stand ' . $ref . ' (' . count($entries['update']) . ' bzw. ' . count($entries['full']) . ' Dateien).';
}
