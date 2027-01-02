<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
$cms = $root . 'CMS' . DIRECTORY_SEPARATOR;

/** @throws RuntimeException */
function release340Assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$schemaManager = file_get_contents($cms . 'core/SchemaManager.php');
$databaseRunner = file_get_contents($cms . 'core/DatabaseUpdateRunner.php');
$updateService = file_get_contents($cms . 'core/Services/UpdateService.php');
$installerService = file_get_contents($cms . 'install/InstallerService.php');
$updatesModule = file_get_contents($cms . 'admin/modules/system/UpdatesModule.php');
$updatesEntry = file_get_contents($cms . 'admin/updates.php');
$migrationManager = file_get_contents($cms . 'core/MigrationManager.php');

foreach ([$schemaManager, $databaseRunner, $updateService, $installerService, $updatesModule, $updatesEntry, $migrationManager] as $content) {
    release340Assert(is_string($content) && $content !== '', 'Eine erforderliche Install-/Update-Datei ist nicht lesbar.');
}

// Schema v22 kam mit 3.4.0; spätere Releases heben die Version an. Geprüft wird: mindestens v22, in beiden Managern gleich.
$schemaVersionPattern = "/SCHEMA_VERSION = 'v(\\d+)'/";
release340Assert(preg_match($schemaVersionPattern, $schemaManager, $schemaMatch) === 1, 'SchemaManager deklariert keine SCHEMA_VERSION.');
release340Assert(preg_match($schemaVersionPattern, $migrationManager, $migrationMatch) === 1, 'MigrationManager deklariert keine SCHEMA_VERSION.');
release340Assert((int) $schemaMatch[1] >= 22, 'SchemaManager verwendet ein älteres Schema als v22.');
release340Assert($schemaMatch[1] === $migrationMatch[1], 'SchemaManager und MigrationManager verwenden unterschiedliche Schema-Versionen.');
release340Assert(str_contains($schemaManager, "'ai_quota_usage' =>"), 'ai_quota_usage fehlt im zentralen Schema.');
release340Assert(str_contains($databaseRunner, 'DATABASE_SCHEMA_OPTION'), 'DatabaseUpdateRunner synchronisiert db_schema_version nicht.');
release340Assert(str_contains($databaseRunner, 'writeSetting(self::DATABASE_SCHEMA_OPTION'), 'DatabaseUpdateRunner schreibt db_schema_version nicht.');
release340Assert(str_contains($databaseRunner, 'schema_downgrade_detected'), 'DatabaseUpdateRunner blockiert kein Schema-Downgrade.');
release340Assert(str_contains($databaseRunner, 'resolveHighestSchemaVersion'), 'DatabaseUpdateRunner schützt bei abweichenden Schema-Markern nicht den höheren Wert.');
$schemaCheckPos = strpos($databaseRunner, '$missing = $this->missingSchemaElements();');
$markerWritePos = strpos($databaseRunner, 'writeSetting(self::DATABASE_SCHEMA_OPTION');
release340Assert($schemaCheckPos !== false && $markerWritePos !== false && $schemaCheckPos < $markerWritePos, 'DatabaseUpdateRunner prüft die Schemaobjekte nicht vor dem Marker-Write.');
release340Assert(str_contains($installerService, 'getInstalledDatabaseUpdateStatus'), 'Installer zeigt keinen Datenbank-Update-Status.');
release340Assert(str_contains($updatesModule, 'runDatabaseUpdate'), 'Admin-Updates-Modul kann kein Schema-Update ausführen.');
release340Assert(str_contains($updatesModule, "'database_status' => \$databaseStatus"), 'Updates-Modul berücksichtigt den Datenbankstatus nicht einheitlich.');
release340Assert(str_contains($updatesEntry, "'run_database_update' => true"), 'Admin-Update-Route erlaubt kein Schema-Update.');
// Die Liste darf wachsen (z. B. 'private' seit 4.0.0); die Pfade aus 3.4.0 müssen enthalten bleiben.
release340Assert(preg_match('/RUNTIME_CORE_ENTRIES = \[([^\]]*)\]/', $updateService, $runtimeEntriesMatch) === 1, 'UpdateService deklariert keine bewahrten Core-Pfade.');
// 'marketplace' seit 4.1.0: Feeds und Pakete eines Marketplace-Hosts (365cms.de) überstehen das Core-Update.
foreach (['backups', 'cache', 'config', 'config.php', 'logs', 'marketplace', 'uploads'] as $preservedEntry) {
    release340Assert(str_contains($runtimeEntriesMatch[1], "'" . $preservedEntry . "'"), 'Core-Update-Swap bewahrt ' . $preservedEntry . ' nicht.');
}
release340Assert(str_contains($updateService, 'acquireInstallLock'), 'UpdateService serialisiert parallele Installationen nicht.');
release340Assert(str_contains($updateService, 'integrity_hash_missing'), 'UpdateService akzeptiert Pakete ohne SHA-256-Prüfsumme.');
release340Assert(str_contains($updateService, 'installationCompleted'), 'UpdateService schützt Recovery-Backups nach fehlgeschlagenem Swap nicht.');
// 42X-06 (4.2.9): Signaturprüfung des Core-Pakets vor dem Entpacken, Werkzeug für den Release-Schnitt.
release340Assert(str_contains($updateService, 'verifyPackageBeforeExtraction') && str_contains($updateService, 'updates.install.signature_rejected'), 'UpdateService prüft die Paketsignatur nicht.');
// Release-Werkzeuge: build-release.php baut die Pakete unter RELEASE/, build-public.php übernimmt sie nach RELEASE/PUBLIC/,
// sign-update.php signiert sie (mit 47c15ed05 zwischenzeitlich entfernt, wiederhergestellt).
foreach (['build-release.php', 'build-public.php', 'sign-update.php'] as $releaseTool) {
    release340Assert(is_file($root . 'RELEASE/tools/' . $releaseTool), 'Werkzeug RELEASE/tools/' . $releaseTool . ' fehlt.');
}

// Die Paketprüfung gilt dem aktuellen Release (Version::CURRENT), nicht fest 3.4.0: ältere Pakete liegen nicht mehr in RELEASE/.
// Seit 4.3.4 liegen Update- und Vollpaket nur noch im Marketplace-Upload RELEASE/PUBLIC/core/365cms/, die Prüfsummen in
// RELEASE/PUBLIC/SHA256SUMS; RELEASE/ selbst hält README-<version>.md.
$versionSource = file_get_contents($cms . 'core/Version.php');
release340Assert(is_string($versionSource) && preg_match("/const CURRENT = '(\\d+\\.\\d+\\.\\d+)'/", $versionSource, $versionMatch) === 1, 'Version::CURRENT ist nicht lesbar.');
$release = $versionMatch[1];


$publicCore = $root . 'RELEASE/PUBLIC/core/365cms/';
$updateZip = $publicCore . '365CMS-' . $release . '-update.zip';
$fullZip = $publicCore . '365CMS-' . $release . '-full.zip';
foreach ([$updateZip, $fullZip] as $package) {
    release340Assert(is_file($package), 'Release-Paket fehlt: ' . basename($package));
}

if (class_exists(ZipArchive::class)) {
    $packageZip = new ZipArchive();
    release340Assert($packageZip->open($updateZip) === true, 'Update-Paket kann nicht geöffnet werden: ' . basename($updateZip));
    $packagedSchema = (string) $packageZip->getFromName('CMS/core/SchemaManager.php');
    $packagedVersion = (string) $packageZip->getFromName('CMS/core/Version.php');
    $packageZip->close();
    release340Assert(preg_match($schemaVersionPattern, $packagedSchema, $packagedMatch) === 1, 'Das Update-Paket enthält keinen SchemaManager mit SCHEMA_VERSION.');
    // Version des Pakets = Version::CURRENT. Das Schema vergleicht die Prüfung mit dem Manifest, nicht mit dem Code:
    // Während der Entwicklung der nächsten Version darf der Code schon ein neueres Schema tragen als das Paket.
    release340Assert(str_contains($packagedVersion, "const CURRENT = '" . $release . "'"), 'Das Update-Paket trägt nicht Version ' . $release . '.');
}

// Manifest: CMS/update.json und RELEASE/PUBLIC/core/365cms/update.json beschreiben dasselbe Paket. Der Marketplace-Feed
// nennt Slug und Typ anders (365cms/cms statt 365cms-core/core) und ergänzt Felder; alle übrigen Werte sind gleich.
$cmsManifest = json_decode((string) file_get_contents($cms . 'update.json'), true);
$releaseManifestFile = $publicCore . 'update.json';
$releaseManifestData = is_file($releaseManifestFile) ? json_decode((string) file_get_contents($releaseManifestFile), true) : null;
release340Assert(is_array($cmsManifest) && is_array($releaseManifestData), 'Manifest CMS/update.json oder RELEASE/PUBLIC/core/365cms/update.json fehlt oder ist kein JSON.');
foreach (array_diff_key($cmsManifest, ['slug' => true, 'type' => true]) as $manifestKey => $manifestValue) {
    release340Assert(($releaseManifestData[$manifestKey] ?? null) === $manifestValue, 'RELEASE/PUBLIC/core/365cms/update.json weicht bei ' . $manifestKey . ' von CMS/update.json ab.');
}
release340Assert(['365cms', 'cms'] === [$releaseManifestData['slug'] ?? '', $releaseManifestData['type'] ?? ''], 'RELEASE/PUBLIC/core/365cms/update.json ist kein Core-Feed (slug 365cms, type cms).');
release340Assert((string) file_get_contents($publicCore . 'manifest.json') === (string) file_get_contents($releaseManifestFile), 'RELEASE/PUBLIC/core/365cms/manifest.json weicht von update.json ab.');
release340Assert(($releaseManifestData['full_package_sha256'] ?? '') === hash_file('sha256', $fullZip), 'full_package_sha256 im Core-Feed passt nicht zum Vollpaket.');
release340Assert(str_ends_with((string) ($releaseManifestData['full_package_url'] ?? ''), '/365CMS-' . $release . '-full.zip'), 'full_package_url im Core-Feed zeigt nicht auf das Vollpaket ' . $release . '.');
release340Assert(($cmsManifest['version'] ?? '') === $release, 'CMS/update.json nennt nicht Version ' . $release . '.');
if (isset($packagedMatch[1])) {
    release340Assert(($cmsManifest['schema_version'] ?? '') === 'v' . $packagedMatch[1], 'CMS/update.json nennt nicht das Schema des Update-Pakets (v' . $packagedMatch[1] . ').');
}
release340Assert(str_ends_with((string) ($cmsManifest['download_url'] ?? ''), '/365CMS-' . $release . '-update.zip'), 'download_url in CMS/update.json zeigt nicht auf das Update-Paket ' . $release . '.');
release340Assert(($cmsManifest['checksum_sha256'] ?? '') === hash_file('sha256', $updateZip), 'checksum_sha256 in CMS/update.json passt nicht zum Update-Paket.');
release340Assert(is_file($root . 'RELEASE' . DIRECTORY_SEPARATOR . 'README-' . $release . '.md'), 'RELEASE/README-' . $release . '.md fehlt.');
$changelog = (string) file_get_contents($root . 'Changelog.md');
release340Assert(str_contains($changelog, "\n## [" . $release . '] - ' . (string) ($cmsManifest['released'] ?? '') . "\n"), 'Changelog.md hat keinen Abschnitt ' . $release . ' mit dem Datum aus CMS/update.json.');
// Audit 4.3.6 (REFS-04): DOC/DEVLIST.md schreibt genau das Überschriftenformat vor, das diese Prüfung erwartet (Keep a Changelog).
$devlist = (string) file_get_contents($root . 'DOC' . DIRECTORY_SEPARATOR . 'DEVLIST.md');
release340Assert(
    substr_count($devlist, '`## [X.Y.Z] - YYYY-MM-DD`') >= 2 && !str_contains($devlist, '### vX.Y.Z'),
    'DOC/DEVLIST.md schreibt ein anderes Changelog-Format vor als Changelog.md und diese Prüfung (## [X.Y.Z] - YYYY-MM-DD).'
);

// Seit 4.3.0: Die Konsole cli.php wird ausgeliefert, und .htaccess sperrt sie für das Web (Regel neben config.php).
$cliDenyPattern = '/^\s*RewriteRule \^\(\?:config\\\\\.php\|cli\\\\\.php\|[^\n]*\$ - \[F,L,NC\]\s*$/m';
if (version_compare($release, '4.3.0', '>=')) {
    release340Assert(is_file($cms . 'cli.php'), 'CMS/cli.php fehlt.');
    release340Assert(preg_match($cliDenyPattern, (string) file_get_contents($cms . '.htaccess')) === 1, 'CMS/.htaccess sperrt cli.php nicht.');
    if (class_exists(ZipArchive::class)) {
        foreach ([$updateZip => 'CMS/', $fullZip => '365CMS-' . $release . '/CMS/'] as $package => $prefix) {
            $zip = new ZipArchive();
            release340Assert($zip->open($package) === true, 'Release-Paket kann nicht geöffnet werden: ' . basename($package));
            $packagedCli = $zip->getFromName($prefix . 'cli.php');
            $packagedHtaccess = (string) $zip->getFromName($prefix . '.htaccess');
            $packagedRobots = $zip->locateName($prefix . 'robots.txt');
            $zip->close();
            release340Assert($packagedRobots === false, basename($package) . ' enthält robots.txt und würde die Datei der Installation überschreiben.');
            release340Assert(is_string($packagedCli) && str_contains($packagedCli, 'CMS\\Cli\\'), basename($package) . ' enthält die Konsole cli.php nicht.');
            release340Assert(preg_match($cliDenyPattern, $packagedHtaccess) === 1, basename($package) . ': .htaccess sperrt cli.php nicht.');
        }
    }
}

// Seit 4.3.4 (Audit 4.2 AP-09.3 INFO-4): update-recover.php liegt auf oberster Ebene im Paket, .htaccess sperrt sie im
// Web wie cli.php. Nur ab 4.3.4 geprüft; ältere Pakete enthalten die Datei nicht.
$recoverDenyPattern = '/^\s*RewriteRule \^\(\?:config\\\\\.php\|cli\\\\\.php\|update-recover\\\\\.php\|[^\n]*\$ - \[F,L,NC\]\s*$/m';
if (version_compare($release, '4.3.4', '>=')) {
    release340Assert(is_file($cms . 'update-recover.php'), 'CMS/update-recover.php fehlt.');
    release340Assert(preg_match($recoverDenyPattern, (string) file_get_contents($cms . '.htaccess')) === 1, 'CMS/.htaccess sperrt update-recover.php nicht.');
    if (class_exists(ZipArchive::class)) {
        foreach ([$updateZip => 'CMS/', $fullZip => '365CMS-' . $release . '/CMS/'] as $package => $prefix) {
            $zip = new ZipArchive();
            release340Assert($zip->open($package) === true, 'Release-Paket kann nicht geöffnet werden: ' . basename($package));
            $packagedRecover = $zip->getFromName($prefix . 'update-recover.php');
            $packagedHtaccess = (string) $zip->getFromName($prefix . '.htaccess');
            $zip->close();
            release340Assert(is_string($packagedRecover) && str_contains($packagedRecover, 'cache/.update-swap.json'), basename($package) . ' enthält update-recover.php nicht.');
            release340Assert(preg_match($recoverDenyPattern, $packagedHtaccess) === 1, basename($package) . ': .htaccess sperrt update-recover.php nicht.');
        }
    }
}

// S460-17: Die Prüfwerkzeuge der E-Rechnung (KoSIT, veraPDF, Mustang) und ihre Regeln gehören nicht ins Paket.
if (class_exists(ZipArchive::class)) {
    foreach ([$updateZip, $fullZip] as $package) {
        $zip = new ZipArchive();
        release340Assert($zip->open($package) === true, 'Release-Paket kann nicht geöffnet werden: ' . basename($package));
        $tools = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string) $zip->getNameIndex($i);
            if (preg_match('/\.(?:jar|whl|xslt|sch)$/i', $entry) === 1) {
                $tools[] = $entry;
            }
        }
        $zip->close();
        release340Assert($tools === [], basename($package) . ' enthält Prüfwerkzeuge: ' . implode(', ', array_slice($tools, 0, 5)));
    }
}

$updateHash = hash_file('sha256', $updateZip);
$checksumFile = $root . 'RELEASE/PUBLIC/SHA256SUMS';
$checksums = is_file($checksumFile) ? (string) file_get_contents($checksumFile) : '';
release340Assert($checksums !== '', 'Die veröffentlichte SHA-256-Datei RELEASE/PUBLIC/SHA256SUMS fehlt oder ist leer.');
release340Assert(str_contains($checksums, $updateHash . '  core/365cms/365CMS-' . $release . '-update.zip' . "\n"), 'RELEASE/PUBLIC/SHA256SUMS enthält nicht die aktuelle Update-Prüfsumme.');
$fullHash = hash_file('sha256', $fullZip);
release340Assert(is_string($fullHash) && str_contains($checksums, $fullHash . '  core/365cms/365CMS-' . $release . '-full.zip' . "\n"), 'RELEASE/PUBLIC/SHA256SUMS enthält nicht die aktuelle Full-Paket-Prüfsumme.');

if (class_exists(ZipArchive::class)) {
    foreach ([$updateZip, $fullZip] as $package) {
        $zip = new ZipArchive();
        release340Assert($zip->open($package) === true, 'Release-Paket kann nicht geöffnet werden: ' . basename($package));
        try {
            release340Assert($zip->numFiles > 0 && $zip->numFiles <= 5000, 'Release-Paket hat eine ungültige Eintragsanzahl: ' . basename($package));
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);
                release340Assert(!str_contains($name, '../') && !str_starts_with($name, '/'), 'Unsicherer ZIP-Pfad: ' . $name);
                // Das Update-Paket legt CMS/ in der Wurzel ab, das Full-Paket unter 365CMS-<version>/.
                // marketplace/ gehört dem Marketplace-Host: Das Update-Paket darf dessen Feeds und Pakete nicht ersetzen.
                release340Assert(
                    $package !== $updateZip || preg_match('#(^|/)CMS/marketplace/#', $name) !== 1,
                    'Update-Paket enthält marketplace/ und würde die Feeds eines Marketplace-Hosts ersetzen: ' . $name
                );
                if (preg_match('#(^|/)CMS/(config|uploads|cache|logs|backups|private)/#', $name) !== 1) {
                    continue;
                }
                // Das Full-Paket legt die Laufzeitordner für Neuinstallationen mit Schutzdateien an (Zugriffssperre,
                // Platzhalter). Installationsdaten dürfen in keinem Paket stehen; das Update-Paket lässt die Ordner ganz aus.
                release340Assert(
                    $package === $fullZip && in_array(basename($name), ['.htaccess', 'index.html', '.gitkeep', '.gitignore'], true),
                    'Installationsspezifischer Laufzeitpfad im Release-Paket: ' . $name
                );
            }
        } finally {
            $zip->close();
        }
    }
}

// 42X-06 (4.2.9): Signaturen des Release-Pakets. Pflicht, sobald der Code einen Vertrauensanker ausliefert; vorhandene
// Signaturen (Manifest `signatures`, `<paket>.zip.sig`) müssen in jedem Fall zum Paket passen.
$signatureNote = 'unsigniert, kein Vertrauensanker im Code';
if (function_exists('sodium_crypto_sign_verify_detached')) {
    if (!defined('ABSPATH')) {
        define('ABSPATH', $cms);
    }
    require_once $cms . 'core/Services/Security/UpdateTrustAnchors.php';
    require_once $cms . 'core/Services/Security/UpdateSignatureVerifier.php';
    $codeAnchors = \CMS\Services\Security\UpdateTrustAnchors::merge(\CMS\Services\Security\UpdateTrustAnchors::ANCHORS, []);
    $releaseVerifier = new \CMS\Services\Security\UpdateSignatureVerifier($codeAnchors, 'enforce');
    $manifestFile = $releaseManifestFile;
    $releaseManifest = is_file($manifestFile) ? json_decode((string) file_get_contents($manifestFile), true) : null;
    $signatureSources = [
        'update.json' => [$updateZip, 'update', is_array($releaseManifest) ? $releaseManifest : []],
    ];
    foreach (['update' => $updateZip, 'full' => $fullZip] as $packageType => $packageFile) {
        $sigData = is_file($packageFile . '.sig') ? json_decode((string) file_get_contents($packageFile . '.sig'), true) : null;
        if (is_array($sigData)) {
            release340Assert(($sigData['type'] ?? '') === $packageType && ($sigData['version'] ?? '') === $release, 'Signaturdatei passt nicht zu Typ/Version: ' . basename($packageFile) . '.sig');
            $signatureSources[basename($packageFile) . '.sig'] = [$packageFile, $packageType, $sigData];
        } elseif ($codeAnchors !== []) {
            release340Assert(false, 'Vertrauensanker vorhanden, aber Signaturdatei fehlt: ' . basename($packageFile) . '.sig');
        }
    }
    foreach ($signatureSources as $label => [$packageFile, $packageType, $source]) {
        $signatures = \CMS\Services\Security\UpdateSignatureVerifier::extractSignatures($source);
        if ($signatures === [] && $codeAnchors === []) {
            continue;
        }
        release340Assert($codeAnchors !== [], 'Signatur in ' . $label . ', aber kein Vertrauensanker im Code (UpdateTrustAnchors::ANCHORS).');
        $verdict = $releaseVerifier->verify(\CMS\Services\Security\UpdateSignatureVerifier::CORE_PACKAGE, $packageType, $release, (string) hash_file('sha256', $packageFile), $signatures);
        release340Assert($verdict['status'] === 'valid', 'Signatur ungültig (' . $label . '): ' . $verdict['message']);
        $signatureNote = 'Signaturen gültig';
    }
}

// Audit 4.3.6 UPD-08/UPD-09: Verhalten der Release-Werkzeuge (eigener Prozess, arbeitet mit Kopien in einem Temp-Ordner).
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/build-tools.php'), $buildToolsExit);
release340Assert($buildToolsExit === 0, 'Release-Werkzeuge: TESTS/release-package/build-tools.php meldet Fehler.');

echo "365CMS release package tests passed (" . $release . ", " . $signatureNote . ").\n";
