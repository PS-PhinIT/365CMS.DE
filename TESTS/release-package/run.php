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
release340Assert(is_file($root . 'RELEASE/tools/sign-update.php'), 'Werkzeug RELEASE/tools/sign-update.php fehlt.');

// Die Paketprüfung gilt dem aktuellen Release (Version::CURRENT), nicht fest 3.4.0: ältere Pakete liegen nicht mehr in RELEASE/.
$versionSource = file_get_contents($cms . 'core/Version.php');
release340Assert(is_string($versionSource) && preg_match("/const CURRENT = '(\\d+\\.\\d+\\.\\d+)'/", $versionSource, $versionMatch) === 1, 'Version::CURRENT ist nicht lesbar.');
$release = $versionMatch[1];


$updateZip = $root . 'RELEASE' . DIRECTORY_SEPARATOR . '365CMS-' . $release . '-update.zip';
$fullZip = $root . 'RELEASE' . DIRECTORY_SEPARATOR . '365CMS-' . $release . '-full.zip';
foreach ([$updateZip, $fullZip] as $package) {
    release340Assert(is_file($package), 'Release-Paket fehlt: ' . basename($package));
}

if (class_exists(ZipArchive::class)) {
    $packageZip = new ZipArchive();
    release340Assert($packageZip->open($updateZip) === true, 'Update-Paket kann nicht geöffnet werden: ' . basename($updateZip));
    $packagedSchema = (string) $packageZip->getFromName('CMS/core/SchemaManager.php');
    $packageZip->close();
    release340Assert(preg_match($schemaVersionPattern, $packagedSchema, $packagedMatch) === 1, 'Das Update-Paket enthält keinen SchemaManager mit SCHEMA_VERSION.');
}

$updateHash = hash_file('sha256', $updateZip);
$checksumFile = $root . 'RELEASE' . DIRECTORY_SEPARATOR . '365CMS-' . $release . '-SHA256SUMS.txt';
$checksums = is_file($checksumFile) ? (string) file_get_contents($checksumFile) : '';
release340Assert($checksums !== '', 'Die veröffentlichte SHA-256-Datei fehlt oder ist leer.');
release340Assert(str_contains($checksums, $updateHash . '  365CMS-' . $release . '-update.zip'), 'Die SHA-256-Datei enthält nicht die aktuelle Update-Prüfsumme.');
$fullHash = hash_file('sha256', $fullZip);
release340Assert(is_string($fullHash) && str_contains($checksums, $fullHash . '  365CMS-' . $release . '-full.zip'), 'Die SHA-256-Datei enthält nicht die aktuelle Full-Paket-Prüfsumme.');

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
    $manifestFile = $root . 'RELEASE' . DIRECTORY_SEPARATOR . '365CMS-' . $release . '-update.json';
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

echo "365CMS release package tests passed (" . $release . ", " . $signatureNote . ").\n";
