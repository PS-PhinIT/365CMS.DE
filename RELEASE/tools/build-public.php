<?php
/**
 * Baut RELEASE/PUBLIC: den Inhalt von https://365cms.de/marketplace/ für den Upload.
 *
 * Quellen:
 *   - Plugins und Themes: Seed-Katalog des cms-marketplace-Plugins (seed/catalog.json und die ZIPs darin).
 *     Die Pakete werden unverändert kopiert, die SHA-256 stimmt also mit dem Marketplace-Import überein.
 *   - Core: RELEASE/365CMS-<version>-update.json, -update.zip und -full.zip aus diesem Repository.
 *
 * Ergebnis (Format wie MarketplaceService::syncPublicCatalogs()):
 *   PUBLIC/index.json                                   Übersicht mit sections und latest
 *   PUBLIC/plugins/index.json                           Plugin-Feed
 *   PUBLIC/plugins/<slug>/<slug>-<version>.zip          Paket
 *   PUBLIC/plugins/<slug>/manifest.json, update.json    Metadaten je Plugin
 *   PUBLIC/themes/...                                   wie plugins
 *   PUBLIC/core/365cms/index.json                       CMS-Feed (Schlüssel packages)
 *   PUBLIC/core/365cms/manifest.json, update.json       vom Core über MarketplaceEndpoints::CORE_UPDATE_URL gelesen
 *   PUBLIC/core/365cms/365CMS-<version>-update.zip      Update-Paket
 *   PUBLIC/core/365cms/365CMS-<version>-full.zip        Vollpaket für Neuinstallationen
 *   PUBLIC/core/365cms/checksums/<version>.txt          SHA-256 der Prüfsummenliste im Paket (ab 4.4.3)
 *   PUBLIC/core/365cms/sbom/365CMS-<version>-sbom.cdx.json  Stückliste, CycloneDX 1.6 (ab 4.4.3)
 *   PUBLIC/SHA256SUMS                                   Prüfsummen aller Dateien unter PUBLIC
 *
 * Aufruf (nur CLI, aus dem Repository-Root):
 *   php RELEASE/tools/build-public.php --seed=<pfad zu cms-marketplace/seed> [--core-version=4.2.24]
 *       [--site=https://365cms.de] [--out=RELEASE/PUBLIC]
 *   php RELEASE/tools/build-public.php --keep-catalog [--core-version=…] [--site=…] [--out=…]
 *   weitere Optionen: --release-dir=<ordner mit 365CMS-<version>-*> (Standard RELEASE/), --no-full (ohne Vollpaket)
 *
 * Seit 4.3.6 (UPD-08) prüft das Werkzeug zuerst alle Eingaben (Seed-Katalog mit Paketen, Core-Manifest, Prüfsumme des
 * Update-Pakets, Vollpaket) und baut in `<out>.build-<zufall>`; der Ausgabeordner wird erst am Ende getauscht. Bei einem
 * Fehler bleibt er unverändert. Fehlt das Vollpaket, bricht es ab (außer mit --no-full).
 *
 * --keep-catalog (seit 4.3.0) übernimmt Plugins und Themes unverändert aus dem vorhandenen Ausgabeordner (Feeds
 * plugins/index.json und themes/index.json mit ihren Paketen, SHA-256 geprüft) statt aus dem Seed, etwa für ein
 * Core-Release ohne neue Plugins oder Themes. Mit derselben Core-Version ergibt das dieselben Dateien.
 *
 * Ohne --core-version gilt die Version aus CMS/update.json. generated_at und die Zeitstempel der Manifeste
 * folgen aus den Veröffentlichungsdaten, zwei Läufe mit denselben Quellen ergeben dieselben Dateien.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

const PUBLIC_AUTHOR = '365 Network';
const PUBLIC_CMS_SLUG = '365cms';
const PUBLIC_JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

/** Plugins, deren Funktion im Core steckt (MarketplaceService::INTEGRATED_IN_CORE). */
const PUBLIC_INTEGRATED_IN_CORE = [
    'cms-feed' => '4.0.0',
    'cms-downloads' => '4.0.0',
    'cms-newsletter' => '4.0.0',
    'cms-knowledgebase' => '4.0.0',
    'cms-contact' => '4.0.0',
    'cms-forum' => '4.2.0',
];

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function readJson(string $path): array
{
    if (!is_file($path)) {
        fail('Datei fehlt: ' . $path);
    }
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        fail('Kein gültiges JSON: ' . $path);
    }

    return $data;
}

function writeJson(string $path, array $payload): void
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        fail('Verzeichnis konnte nicht angelegt werden: ' . $dir);
    }
    $json = json_encode($payload, PUBLIC_JSON_FLAGS);
    if (!is_string($json) || file_put_contents($path, $json . PHP_EOL) === false) {
        fail('JSON konnte nicht geschrieben werden: ' . $path);
    }
}

function copyVerified(string $source, string $target, string $sha256): void
{
    $dir = dirname($target);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        fail('Verzeichnis konnte nicht angelegt werden: ' . $dir);
    }
    if (!is_file($source) || !hash_equals($sha256, (string) hash_file('sha256', $source))) {
        fail('SHA-256 passt nicht zur Quelle: ' . $source);
    }
    if (!copy($source, $target) || !hash_equals($sha256, (string) hash_file('sha256', $target))) {
        fail('Kopie fehlerhaft: ' . $target);
    }
}

function removeTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $name) {
        if ($name !== '.' && $name !== '..') {
            removeTree($path . DIRECTORY_SEPARATOR . $name);
        }
    }
    rmdir($path);
}

function timestamp(string $date): string
{
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date . 'T00:00:00+00:00' : '';
}

/** Eintrag wie MarketplaceService::buildPublicCatalogEntry(), ohne `manifest` (wie im Index seit 3.7.0). */
function catalogEntry(array $item, string $baseUrl): array
{
    $type = (string) $item['type'];
    $slug = (string) $item['slug'];
    $download = $baseUrl . '/' . rawurlencode((string) $item['package_file_name']);

    return [
        'slug' => $slug,
        'name' => (string) ($item['name'] ?? ''),
        'type' => $type,
        'version' => (string) $item['version'],
        'author' => (string) ($item['author'] ?? PUBLIC_AUTHOR),
        'description' => (string) ($item['description'] ?? ''),
        'category' => (string) ($item['category'] ?? ''),
        'download_url' => $download,
        'package_url' => $download,
        'update_url' => $baseUrl . '/update.json',
        'purchase_url' => '',
        'security_report_url' => '',
        'security_disclosure_url' => '',
        'is_paid' => false,
        'is_commercial' => false,
        'price_amount' => null,
        'price_currency' => '',
        'price' => '',
        'contact_form_slug' => '',
        'purchase_type' => 'download',
        'sha256' => (string) $item['package_sha256'],
        'checksum_sha256' => (string) $item['package_sha256'],
        'package_size' => (int) $item['package_size'],
        'homepage_url' => (string) ($item['homepage_url'] ?? ''),
        'docs_url' => (string) ($item['docs_url'] ?? ''),
        'changelog_url' => (string) ($item['changelog_url'] ?? ''),
        'icon_url' => (string) ($item['icon_url'] ?? ''),
        'screenshot' => (string) ($item['screenshot_url'] ?? ''),
        'requires_cms' => (string) ($item['requires_cms'] ?? ''),
        'min_cms_version' => (string) ($item['requires_cms'] ?? ''),
        'requires_php' => (string) ($item['requires_php'] ?? ''),
        'min_php' => (string) ($item['requires_php'] ?? ''),
        'tested_up_to' => (string) ($item['tested_up_to'] ?? ''),
        'integrated_in_core' => $type === 'plugin' ? (PUBLIC_INTEGRATED_IN_CORE[$slug] ?? '') : '',
        'released' => (string) ($item['released_on'] ?? ''),
        'notes' => (string) ($item['notes'] ?? ''),
        'submission_source' => 'admin',
    ];
}

/** manifest.json und update.json je Eintrag: Index-Felder plus id und Zeitstempel. */
function manifestEntry(array $entry): array
{
    $stamp = timestamp((string) $entry['released']);

    return array_merge($entry, [
        'id' => 0,
        'published_at' => $stamp,
        'created_at' => $stamp,
        'updated_at' => $stamp,
    ]);
}

/**
 * Seed-Katalog aus einem gebauten PUBLIC-Ordner (für --keep-catalog): je Eintrag der Feeds plugins/index.json und
 * themes/index.json ein Katalogeintrag mit denselben Feldern, die Pakete in ein temporäres Verzeichnis kopiert.
 */
function seedFromPublic(string $publicDir): string
{
    $seed = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cms-public-seed-' . bin2hex(random_bytes(6));
    $items = [];
    foreach (['plugin' => ['plugins', 'plugins'], 'theme' => ['themes', 'themes']] as $type => [$collection, $key]) {
        foreach ((array) (readJson($publicDir . '/' . $collection . '/index.json')[$key] ?? []) as $entry) {
            $slug = (string) ($entry['slug'] ?? '');
            $version = (string) ($entry['version'] ?? '');
            $package = $collection . '/' . $slug . '/' . $slug . '-' . $version . '.zip';
            if (basename(rawurldecode((string) parse_url((string) ($entry['download_url'] ?? ''), PHP_URL_PATH))) !== basename($package)) {
                fail('download_url passt nicht zum Paket ' . $package);
            }
            copyVerified($publicDir . '/' . $package, $seed . '/' . $package, (string) ($entry['sha256'] ?? ''));
            $items[] = [
                'type' => $type,
                'slug' => $slug,
                'name' => (string) ($entry['name'] ?? ''),
                'version' => $version,
                'author' => (string) ($entry['author'] ?? PUBLIC_AUTHOR),
                'description' => (string) ($entry['description'] ?? ''),
                'category' => (string) ($entry['category'] ?? ''),
                'package' => $package,
                'package_sha256' => (string) $entry['sha256'],
                'package_size' => (int) ($entry['package_size'] ?? 0),
                'homepage_url' => (string) ($entry['homepage_url'] ?? ''),
                'docs_url' => (string) ($entry['docs_url'] ?? ''),
                'changelog_url' => (string) ($entry['changelog_url'] ?? ''),
                'icon_url' => (string) ($entry['icon_url'] ?? ''),
                'screenshot_url' => (string) ($entry['screenshot'] ?? ''),
                'requires_cms' => (string) ($entry['requires_cms'] ?? ''),
                'requires_php' => (string) ($entry['requires_php'] ?? ''),
                'tested_up_to' => (string) ($entry['tested_up_to'] ?? ''),
                'released_on' => (string) ($entry['released'] ?? ''),
                'notes' => (string) ($entry['notes'] ?? ''),
                'is_published' => true,
                'is_paid' => false,
            ];
        }
    }
    writeJson($seed . '/catalog.json', ['items' => $items]);

    return $seed;
}

// ---------------------------------------------------------------------------------------------------------

$repoRoot = dirname(__DIR__, 2);
$options = getopt('', ['seed:', 'keep-catalog', 'core-version:', 'site:', 'out:', 'release-dir:', 'no-full']);

$site = rtrim((string) ($options['site'] ?? 'https://365cms.de'), '/');
$marketplaceUrl = $site . '/marketplace';
$finalOutDir = rtrim((string) ($options['out'] ?? $repoRoot . '/RELEASE/PUBLIC'), '/\\');
$releaseDir = rtrim((string) ($options['release-dir'] ?? $repoRoot . '/RELEASE'), '/\\');
$withFull = !isset($options['no-full']);

$keepCatalog = isset($options['keep-catalog']);
if ($keepCatalog && isset($options['seed'])) {
    fail('--seed und --keep-catalog schließen sich aus.');
}
$seedDir = $keepCatalog ? seedFromPublic($finalOutDir) : (isset($options['seed']) ? rtrim((string) $options['seed'], '/\\') : '');
if ($seedDir === '' || !is_file($seedDir . '/catalog.json')) {
    fail('--seed=<pfad zu cms-marketplace/seed> fehlt oder enthält keine catalog.json (oder --keep-catalog angeben).');
}
if ($keepCatalog) {
    register_shutdown_function(static fn () => removeTree($seedDir));
}
$coreVersion = (string) ($options['core-version'] ?? (readJson($repoRoot . '/CMS/update.json')['version'] ?? ''));
if (preg_match('/^\d+\.\d+\.\d+$/', $coreVersion) !== 1) {
    fail('Ungültige Core-Version: ' . $coreVersion);
}

// Audit 4.3.6 UPD-08: Erst alle Eingaben prüfen (Seed-Katalog und seine Pakete, Core-Manifest, Update- und Vollpaket),
// dann in ein temporäres Verzeichnis neben dem Ziel bauen und erst am Ende tauschen. Bis 4.3.5 löschte das Werkzeug
// PUBLIC/ vor der Prüfung; fehlte das Core-Manifest, blieb ein leerer Upload-Ordner zurück, ein fehlendes Vollpaket fiel
// gar nicht auf.
$catalog = readJson($seedDir . '/catalog.json');
foreach ((array) ($catalog['items'] ?? []) as $item) {
    if (!empty($item['is_published']) && empty($item['is_paid'])) {
        $package = $seedDir . '/' . (string) ($item['package'] ?? '');
        if (!is_file($package) || !hash_equals((string) ($item['package_sha256'] ?? ''), (string) hash_file('sha256', $package))) {
            fail('Paket aus dem Seed-Katalog fehlt oder SHA-256 passt nicht: ' . (string) ($item['package'] ?? ''));
        }
    }
}
$release = readJson($releaseDir . '/365CMS-' . $coreVersion . '-update.json');
// 4.4.3 (V50-54): core/365cms/checksums/<version>.txt nennt je Version die SHA-256 der Prüfsummenliste im Paket. Ältere Werte bleiben.
$checksumValues = [];
foreach (glob($finalOutDir . '/core/' . PUBLIC_CMS_SLUG . '/checksums/*.txt') ?: [] as $file) {
    $checksumValues[basename($file)] = (string) file_get_contents($file);
}
$sbomFiles = [];
foreach (glob($finalOutDir . '/core/' . PUBLIC_CMS_SLUG . '/sbom/*.json') ?: [] as $file) {
    $sbomFiles[basename($file)] = (string) file_get_contents($file);
}
defined('ABSPATH') || define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
require_once ABSPATH . 'core/Version.php';
require_once ABSPATH . 'core/AssetInventory.php';
require_once ABSPATH . 'core/Services/Security/SbomService.php';
if (CMS\Version::CURRENT === $coreVersion && version_compare($coreVersion, '4.4.3', '>=')) {
    $sbomFiles[CMS\Services\Security\SbomService::fileName()] = CMS\Services\Security\SbomService::json();
}
$updateSource = $releaseDir . '/365CMS-' . $coreVersion . '-update.zip';
$fullSource = $releaseDir . '/365CMS-' . $coreVersion . '-full.zip';
if (!is_file($updateSource)) {
    fail('Update-Paket fehlt: ' . $updateSource);
}
if (!hash_equals(strtolower((string) ($release['checksum_sha256'] ?? $release['sha256'] ?? '')), (string) hash_file('sha256', $updateSource))) {
    fail('checksum_sha256 in 365CMS-' . $coreVersion . '-update.json passt nicht zum Update-Paket.');
}
if ($withFull && !is_file($fullSource)) {
    fail('Vollpaket fehlt: ' . $fullSource . ' (ohne Vollpaket nur mit --no-full).');
}

$outDir = $finalOutDir . '.build-' . bin2hex(random_bytes(6));
if (!mkdir($outDir, 0775, true)) {
    fail('Arbeitsverzeichnis konnte nicht angelegt werden: ' . $outDir);
}
register_shutdown_function(static fn () => is_dir($outDir) ? removeTree($outDir) : null);
if (is_file($finalOutDir . '/README.md')) {
    copy($finalOutDir . '/README.md', $outDir . '/README.md');
}

$collections = ['plugin' => [], 'theme' => [], 'cms' => []];

// Plugins und Themes aus dem Seed-Katalog
foreach ((array) ($catalog['items'] ?? []) as $item) {
    $type = (string) ($item['type'] ?? '');
    $slug = (string) ($item['slug'] ?? '');
    $version = (string) ($item['version'] ?? '');
    if (!in_array($type, ['plugin', 'theme'], true) || preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) !== 1 || $version === '') {
        fail('Ungültiger Katalogeintrag: ' . json_encode($item));
    }
    if (empty($item['is_published']) || !empty($item['is_paid'])) {
        continue;
    }

    $collection = $type === 'theme' ? 'themes' : 'plugins';
    $fileName = $slug . '-' . $version . '.zip';
    if ((string) ($item['package'] ?? '') !== $collection . '/' . $slug . '/' . $fileName) {
        fail('Unerwarteter Paketpfad: ' . (string) ($item['package'] ?? ''));
    }
    $baseUrl = $marketplaceUrl . '/' . $collection . '/' . rawurlencode($slug);
    copyVerified($seedDir . '/' . $item['package'], $outDir . '/' . $collection . '/' . $slug . '/' . $fileName, (string) $item['package_sha256']);

    $item['package_file_name'] = $fileName;
    $previous = $collections[$type][$slug] ?? null;
    if ($previous === null || version_compare($version, (string) $previous['version'], '>')) {
        $collections[$type][$slug] = catalogEntry($item, $baseUrl);
    }
}

// Core-Paket aus RELEASE/ (bzw. --release-dir)
if ((string) ($release['version'] ?? '') !== $coreVersion) {
    fail('Version in 365CMS-' . $coreVersion . '-update.json passt nicht.');
}
$coreBaseUrl = $marketplaceUrl . '/core/' . PUBLIC_CMS_SLUG;
$updateFile = '365CMS-' . $coreVersion . '-update.zip';
$fullFile = '365CMS-' . $coreVersion . '-full.zip';
if ((string) ($release['download_url'] ?? '') !== $coreBaseUrl . '/' . $updateFile) {
    fail('download_url in 365CMS-' . $coreVersion . '-update.json zeigt nicht auf ' . $coreBaseUrl . '/' . $updateFile);
}
$updateSha = strtolower((string) ($release['checksum_sha256'] ?? $release['sha256'] ?? ''));
$fullSha = $withFull ? (string) hash_file('sha256', $fullSource) : '';
copyVerified($updateSource, $outDir . '/core/' . PUBLIC_CMS_SLUG . '/' . $updateFile, $updateSha);
if ($fullSha !== '') {
    copyVerified($fullSource, $outDir . '/core/' . PUBLIC_CMS_SLUG . '/' . $fullFile, $fullSha);
}

$coreEntry = catalogEntry([
    'type' => 'cms',
    'slug' => PUBLIC_CMS_SLUG,
    'name' => (string) ($release['name'] ?? '365CMS'),
    'version' => $coreVersion,
    'description' => 'Update-Paket für bestehende 365CMS-Installationen. Neuinstallationen nutzen das Vollpaket (full_package_url).',
    'category' => 'core',
    'package_file_name' => $updateFile,
    'package_sha256' => $updateSha,
    'package_size' => (int) filesize($updateSource),
    'homepage_url' => $site,
    'docs_url' => 'https://github.com/PS-PhinIT/365CMS.DE/tree/main/DOC',
    'changelog_url' => (string) ($release['changelog_url'] ?? ''),
    'requires_php' => (string) ($release['requires_php'] ?? $release['min_php'] ?? ''),
    'released_on' => (string) ($release['released'] ?? ''),
    'notes' => (string) ($release['notes'] ?? ''),
], $coreBaseUrl);
// Ohne submission_source gilt die Datei für den Marketplace-Sync als von Hand abgelegt: Steht im Marketplace keine
// CMS-Version, löscht writeCmsUpdateFeed() nur Dateien mit diesem Feld, update.json und manifest.json bleiben also.
unset($coreEntry['submission_source']);
// Felder, die nur der Core-Feed trägt: critical liest UpdateService::checkCoreUpdates(), die übrigen sind Zusatzangaben.
$coreEntry['critical'] = (bool) ($release['critical'] ?? false);
$coreEntry['schema_version'] = (string) ($release['schema_version'] ?? '');
$coreEntry['full_package_url'] = $fullSha !== '' ? $coreBaseUrl . '/' . $fullFile : '';
$coreEntry['full_package_sha256'] = $fullSha;
$coreEntry['full_package_size'] = $fullSha !== '' ? (int) filesize($fullSource) : 0;
if (!empty($release['signatures'])) {
    $coreEntry['signatures'] = $release['signatures'];
}
$collections['cms'][PUBLIC_CMS_SLUG] = $coreEntry;

// Zeitpunkt: jüngstes Veröffentlichungsdatum aller Einträge
$latestDate = '';
foreach ($collections as $entries) {
    foreach ($entries as $entry) {
        $latestDate = max($latestDate, (string) $entry['released']);
    }
}
$generatedAt = timestamp($latestDate);

// Feeds je Typ
$typeConfig = [
    'plugin' => ['dir' => 'plugins', 'key' => 'plugins', 'base' => $marketplaceUrl . '/plugins'],
    'theme' => ['dir' => 'themes', 'key' => 'themes', 'base' => $marketplaceUrl . '/themes'],
    'cms' => ['dir' => 'core/' . PUBLIC_CMS_SLUG, 'key' => 'packages', 'base' => $coreBaseUrl],
];
foreach ($typeConfig as $type => $config) {
    ksort($collections[$type]);
    $entries = array_values($collections[$type]);
    foreach ($entries as $entry) {
        $itemDir = $type === 'cms' ? $outDir . '/' . $config['dir'] : $outDir . '/' . $config['dir'] . '/' . $entry['slug'];
        writeJson($itemDir . '/manifest.json', manifestEntry($entry));
        writeJson($itemDir . '/update.json', manifestEntry($entry));
    }
    writeJson($outDir . '/' . $config['dir'] . '/index.json', [
        'generated_at' => $generatedAt,
        'site' => $site,
        'base_url' => $config['base'],
        $config['key'] => $entries,
    ]);
}

// Übersicht wie MarketplaceService::getPublicOverviewPayload()
$publicBase = $site . '/marketplace-public';
writeJson($outDir . '/index.json', [
    'generated_at' => $generatedAt,
    'site' => $site,
    'sections' => [
        [
            'key' => 'plugins',
            'label' => 'Plugins',
            'description' => 'Verfügbare 365CMS-Plugins mit Installations- und Update-Metadaten.',
            'count' => count($collections['plugin']),
            'url' => $publicBase . '/plugins',
            'feed_url' => $marketplaceUrl . '/plugins/index.json',
        ],
        [
            'key' => 'themes',
            'label' => 'Themes',
            'description' => 'Verfügbare 365CMS-Themes mit Installations- und Update-Metadaten.',
            'count' => count($collections['theme']),
            'url' => $publicBase . '/themes',
            'feed_url' => $marketplaceUrl . '/themes/index.json',
        ],
        [
            'key' => 'cms',
            'label' => 'CMS',
            'description' => '365CMS-Core-Pakete, Update-Kanäle und zentrale Update-Metadaten.',
            'count' => count($collections['cms']),
            'url' => $publicBase . '/cms',
            'feed_url' => $coreBaseUrl . '/update.json',
        ],
    ],
    'latest' => [
        'cms' => array_values($collections['cms']),
        'plugins' => array_values($collections['plugin']),
        'themes' => array_values($collections['theme']),
    ],
]);

$packageZip = new ZipArchive();
$checksumList = $packageZip->open($updateSource) === true ? $packageZip->getFromName('CMS/core/checksums.sha256') : false;
if (is_string($checksumList)) {
    $checksumValues[$coreVersion . '.txt'] = hash('sha256', $checksumList) . "\n";
}
// 4.4.3 (V50-61): core/365cms/sbom/365CMS-<version>-sbom.cdx.json, je Version eine Stückliste. Ältere bleiben.
foreach ($sbomFiles as $name => $content) {
    @mkdir($outDir . '/core/' . PUBLIC_CMS_SLUG . '/sbom', 0775, true);
    file_put_contents($outDir . '/core/' . PUBLIC_CMS_SLUG . '/sbom/' . $name, $content);
}
foreach ($checksumValues as $name => $value) {
    @mkdir($outDir . '/core/' . PUBLIC_CMS_SLUG . '/checksums', 0775, true);
    file_put_contents($outDir . '/core/' . PUBLIC_CMS_SLUG . '/checksums/' . $name, $value);
}

// Prüfsummen aller erzeugten Dateien
$files = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($outDir, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($outDir) + 1));
    if ($relative !== 'README.md' && $relative !== 'SHA256SUMS') {
        $files[$relative] = hash_file('sha256', $file->getPathname());
    }
}
ksort($files, SORT_STRING);
$sums = '';
foreach ($files as $relative => $hash) {
    $sums .= $hash . '  ' . $relative . "\n";
}
file_put_contents($outDir . '/SHA256SUMS', $sums);

// Tausch: alte Einträge beiseite, neue hinein, alte löschen. README.md und unbekannte Dateien im Ziel bleiben.
$previous = $finalOutDir . '.old-' . bin2hex(random_bytes(6));
if (!is_dir($finalOutDir) && !mkdir($finalOutDir, 0775, true) && !is_dir($finalOutDir)) {
    fail('Ausgabeordner konnte nicht angelegt werden: ' . $finalOutDir);
}
mkdir($previous, 0775, true);
$moved = [];
foreach (['index.json', 'SHA256SUMS', 'plugins', 'themes', 'core'] as $name) {
    if (file_exists($finalOutDir . '/' . $name) && !rename($finalOutDir . '/' . $name, $previous . '/' . $name)) {
        foreach ($moved as $back) {
            rename($previous . '/' . $back, $finalOutDir . '/' . $back);
        }
        removeTree($previous);
        fail('Vorheriger Stand konnte nicht beiseitegelegt werden: ' . $finalOutDir . '/' . $name);
    }
    $moved[] = $name;
}
foreach (['index.json', 'SHA256SUMS', 'plugins', 'themes', 'core'] as $name) {
    if (file_exists($outDir . '/' . $name) && !rename($outDir . '/' . $name, $finalOutDir . '/' . $name)) {
        fail('Neuer Stand konnte nicht übernommen werden: ' . $name . ' (vorheriger Stand liegt in ' . $previous . ').');
    }
}
removeTree($previous);
removeTree($outDir);

printf(
    "PUBLIC gebaut: %d Plugins, %d Themes, Core %s, %d Dateien, Stand %s\n",
    count($collections['plugin']),
    count($collections['theme']),
    $coreVersion,
    count($files),
    $generatedAt
);
