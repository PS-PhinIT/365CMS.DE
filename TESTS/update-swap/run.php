<?php
/**
 * Tests für den Verzeichnistausch beim Core-Update (UpdateService::swapDirectoryContentsWithRollback) ohne Datenbank.
 *
 * Seit 4.2.9 startet die Suite zusätzlich `signature.php` (42X-06, signierte Core-Update-Pakete) und `install-failures.php`
 * (Audit 4.2.0, AP-09.3: gescheiterte Updates hinterlassen eine unveränderte Installation), seit 4.3.6 `core-check.php`
 * (Audit 4.3.6 UPD-07: Versionsformat der Core-Update-Prüfung), seit 4.6.1 `cache-race.php` (A46-0-17, braucht eine Datenbank).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/update-swap/run.php [-v]
 */

declare(strict_types=1);

use CMS\Services\UpdateService;

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';

T::$verbose = in_array('-v', $argv ?? [], true);

/** @param array<string,string> $files relativer Pfad => Inhalt */
function swapTestTree(string $root, array $files): void
{
    foreach ($files as $path => $content) {
        $file = $root . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, $content);
    }
}

/** @return array<string,string> relativer Pfad => Inhalt */
function swapTestRead(string $root): array
{
    $result = [];
    if (!is_dir($root)) {
        return $result;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $result[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
    }
    ksort($result);

    return $result;
}

function swapTestRemove(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($path);
}

function swapTestRun(string $source, string $target, string $backup): ?Throwable
{
    $service = (new ReflectionClass(UpdateService::class))->newInstanceWithoutConstructor();
    try {
        (new ReflectionMethod($service, 'swapDirectoryContentsWithRollback'))->invoke($service, $source, $target, $backup, 'core');
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** Manifest der Root-Einträge vom Core (core/core-root-entries.json, Audit 4.3.6 UPD-01). */
function swapTestManifest(array $entries, array $obsolete = []): string
{
    return (string) json_encode(['format' => 1, 'entries' => $entries, 'obsolete' => $obsolete]);
}

$installed = [
    '.htaccess' => 'alt-htaccess',
    'index.php' => 'alt-index',
    'obsolete.php' => 'entfällt',
    'core/Version.php' => '3.5.6',
    // Seit 4.3.6 entfernt ein Core-Update nur Einträge vom Core: obsolete.php stand im Manifest der installierten Version.
    'core/core-root-entries.json' => swapTestManifest(['.htaccess', 'index.php', 'obsolete.php', 'core', 'plugins', 'themes']),
    'config.php' => 'stub',
    'config/app.php' => 'zugangsdaten',
    'uploads/downloads/handbuch.pdf' => 'pdf',
    'private/forms/uploads/anhang.png' => 'anhang',
    'plugins/cms-importer/cms-importer.php' => 'importer-alt',
    'plugins/cms-importer/alt-datei.php' => 'nur alt',
    'plugins/eigenes-plugin/eigenes-plugin.php' => 'drittanbieter',
    'themes/cms-default/style.css' => 'theme-alt',
    'themes/mein-theme/style.css' => 'eigenes theme',
];
$package = [
    '.htaccess' => 'neu-htaccess',
    'index.php' => 'neu-index',
    'core/Version.php' => '4.0.0',
    'plugins/cms-importer/cms-importer.php' => 'importer-neu',
    'themes/cms-default/style.css' => 'theme-neu',
    'themes/cms-default/neu.css' => 'neue datei',
];

T::run('Core-Update führt plugins/ und themes/ zusammen', static function () use ($installed, $package): void {
    $base = sys_get_temp_dir() . '/cms-update-swap-' . bin2hex(random_bytes(4));
    swapTestTree($base . '/target', $installed);
    swapTestTree($base . '/source', $package);

    $error = swapTestRun($base . '/source', $base . '/target', $base . '/rollback');
    T::check($error === null, 'Tausch ohne Fehler', $error?->getMessage() ?? '');

    $after = swapTestRead($base . '/target');
    T::same('4.0.0', $after['core/Version.php'] ?? null, 'Core-Dateien werden ersetzt');
    T::same('neu-htaccess', $after['.htaccess'] ?? null, 'Punktdateien werden ersetzt');
    T::check(!isset($after['obsolete.php']), 'nicht mehr ausgelieferte Core-Dateien werden entfernt');
    T::same('zugangsdaten', $after['config/app.php'] ?? null, 'config/ bleibt unangetastet');
    T::same('stub', $after['config.php'] ?? null, 'config.php bleibt unangetastet');
    T::same('pdf', $after['uploads/downloads/handbuch.pdf'] ?? null, 'uploads/ bleibt unangetastet');
    T::same('anhang', $after['private/forms/uploads/anhang.png'] ?? null, 'private/ (privater Speicher ohne CMS_PRIVATE_PATH) bleibt unangetastet');
    T::same('importer-neu', $after['plugins/cms-importer/cms-importer.php'] ?? null, 'mitgeliefertes Plugin wird ersetzt');
    T::check(!isset($after['plugins/cms-importer/alt-datei.php']), 'mitgeliefertes Plugin wird vollständig ersetzt (keine Altdateien)');
    T::same('drittanbieter', $after['plugins/eigenes-plugin/eigenes-plugin.php'] ?? null, 'nachinstalliertes Plugin bleibt erhalten');
    T::same('theme-neu', $after['themes/cms-default/style.css'] ?? null, 'mitgeliefertes Theme wird ersetzt');
    T::same('neue datei', $after['themes/cms-default/neu.css'] ?? null, 'neue Theme-Dateien kommen an');
    T::same('eigenes theme', $after['themes/mein-theme/style.css'] ?? null, 'eigenes Theme bleibt erhalten');
    T::check(!is_dir($base . '/rollback'), 'Rollback-Verzeichnis wird nach Erfolg entfernt');

    swapTestRemove($base);
});

T::run('Paket ohne plugins/ lässt installierte Plugins stehen', static function () use ($installed): void {
    $base = sys_get_temp_dir() . '/cms-update-swap-' . bin2hex(random_bytes(4));
    swapTestTree($base . '/target', $installed);
    swapTestTree($base . '/source', ['index.php' => 'neu-index', 'core/Version.php' => '4.0.0']);

    $error = swapTestRun($base . '/source', $base . '/target', $base . '/rollback');
    T::check($error === null, 'Tausch ohne Fehler', $error?->getMessage() ?? '');
    $after = swapTestRead($base . '/target');
    T::same('importer-alt', $after['plugins/cms-importer/cms-importer.php'] ?? null, 'Plugins bleiben vollständig erhalten');
    T::same('theme-alt', $after['themes/cms-default/style.css'] ?? null, 'Themes bleiben vollständig erhalten');

    swapTestRemove($base);
});

T::run('Installation ohne plugins/ übernimmt den Paketordner', static function () use ($package): void {
    $base = sys_get_temp_dir() . '/cms-update-swap-' . bin2hex(random_bytes(4));
    swapTestTree($base . '/target', ['index.php' => 'alt']);
    swapTestTree($base . '/source', $package);

    $error = swapTestRun($base . '/source', $base . '/target', $base . '/rollback');
    T::check($error === null, 'Tausch ohne Fehler', $error?->getMessage() ?? '');
    T::same('importer-neu', swapTestRead($base . '/target')['plugins/cms-importer/cms-importer.php'] ?? null, 'plugins/ aus dem Paket wird angelegt');

    swapTestRemove($base);
});

T::run('Core-Update auf einem Marketplace-Host lässt marketplace/ unangetastet', static function () use ($installed, $package): void {
    $base = sys_get_temp_dir() . '/cms-update-swap-' . bin2hex(random_bytes(4));
    $feed = '{"plugins":[{"slug":"cms-demo","version":"1.2.0","download_url":"https://365cms.de/marketplace/plugins/cms-demo/cms-demo-1.2.0.zip","sha256":"'
        . str_repeat('a', 64) . '"}]}';
    $marketplace = [
        'marketplace/plugins/index.json' => $feed,
        'marketplace/plugins/cms-demo/cms-demo-1.2.0.zip' => 'PK-plugin-paket',
        'marketplace/themes/index.json' => '{"themes":[{"slug":"mein-theme","download_url":"x","sha256":"y"}]}',
        'marketplace/themes/mein-theme/mein-theme-2.0.0.zip' => 'PK-theme-paket',
        'marketplace/core/365cms/update.json' => '{"version":"4.0.1"}',
        'marketplace/core/365cms/365CMS-4.0.1-update.zip' => 'PK-core-paket',
    ];
    swapTestTree($base . '/target', $installed + $marketplace);
    swapTestTree($base . '/source', $package);

    $error = swapTestRun($base . '/source', $base . '/target', $base . '/rollback');
    T::check($error === null, 'Tausch ohne Fehler', $error?->getMessage() ?? '');
    $after = swapTestRead($base . '/target');
    T::same('4.0.0', $after['core/Version.php'] ?? null, 'Core-Dateien werden ersetzt');
    foreach ($marketplace as $path => $content) {
        T::same($content, $after[$path] ?? null, $path . ' bleibt erhalten');
    }
    T::check(!is_dir($base . '/rollback'), 'Rollback-Verzeichnis wird nach Erfolg entfernt (ohne marketplace/ mitzunehmen)');

    swapTestRemove($base);
});

T::run('Paket mit marketplace/ wird abgelehnt und überschreibt keine Feeds', static function () use ($installed, $package): void {
    $base = sys_get_temp_dir() . '/cms-update-swap-' . bin2hex(random_bytes(4));
    swapTestTree($base . '/target', $installed + [
        'marketplace/plugins/index.json' => '{"plugins":[{"slug":"cms-demo","download_url":"d","sha256":"s"}]}',
        'marketplace/plugins/cms-demo/cms-demo-1.2.0.zip' => 'PK-plugin-paket',
    ]);
    // Platzhalter-Feed ohne download_url/sha256, wie ihn das Update-Paket 4.0.0 ursprünglich mitbrachte.
    swapTestTree($base . '/source', $package + ['marketplace/plugins/index.json' => '{"plugins":[{"slug":"cms-demo","install_supported":false}]}']);
    $before = swapTestRead($base . '/target');

    $service = (new ReflectionClass(UpdateService::class))->newInstanceWithoutConstructor();
    $preflight = null;
    try {
        (new ReflectionMethod($service, 'assertInstallSourceSafe'))->invoke($service, $base . '/source', 'core');
    } catch (Throwable $e) {
        $preflight = $e;
    }
    T::check($preflight instanceof RuntimeException && str_contains($preflight->getMessage(), 'marketplace'), 'Vorprüfung lehnt das Paket vor dem Tausch ab', $preflight?->getMessage() ?? 'kein Fehler');

    $error = swapTestRun($base . '/source', $base . '/target', $base . '/rollback');
    T::check($error instanceof RuntimeException && str_contains($error->getMessage(), 'marketplace'), 'Tausch lehnt das Paket ebenfalls ab', $error?->getMessage() ?? 'kein Fehler');
    T::same($before, swapTestRead($base . '/target'), 'Installation inkl. marketplace/ ist danach unverändert');

    swapTestRemove($base);
});

T::run('Fehler beim Tausch stellt den alten Stand vollständig wieder her', static function () use ($installed, $package): void {
    $base = sys_get_temp_dir() . '/cms-update-swap-' . bin2hex(random_bytes(4));
    swapTestTree($base . '/target', $installed);
    // „uploads“ im Paket ist ein Laufzeitpfad; der Fehler tritt erst nach plugins/ und themes/ auf.
    swapTestTree($base . '/source', $package + ['uploads/x.txt' => 'unzulässig']);
    $before = swapTestRead($base . '/target');
    $sourceBefore = swapTestRead($base . '/source');

    $error = swapTestRun($base . '/source', $base . '/target', $base . '/rollback');
    T::check($error instanceof RuntimeException && str_contains($error->getMessage(), 'Laufzeitpfad'), 'Paket mit Laufzeitpfad wird abgelehnt', $error?->getMessage() ?? 'kein Fehler');
    T::same($before, swapTestRead($base . '/target'), 'Installation ist danach unverändert (inkl. Plugins und Themes)');
    T::same($sourceBefore, swapTestRead($base . '/source'), 'Staging-Inhalt liegt wieder vollständig im Staging');

    swapTestRemove($base);
});

T::run('Audit 4.3.6 UPD-01: Core-Update lässt fremde Einträge im CMS-Root stehen und sichert eine angepasste .htaccess', static function (): void {
    $base = sys_get_temp_dir() . '/cms-update-swap-' . bin2hex(random_bytes(4));
    $foreign = [
        '.well-known/acme-challenge/tok' => 'acme',
        '.well-known/security.txt' => 'Contact: mailto:security@example.test',
        '.user.ini' => 'upload_max_filesize = 64M',
        'robots.txt' => 'User-agent: *',
        'favicon.ico' => 'ico',
        'google1234.html' => 'google-site-verification: google1234.html',
        'sitemap.xml' => '<urlset/>',
        'eigener-ordner/datei.txt' => 'eigen',
    ];
    $customHtaccess = "RewriteEngine On\nRewriteBase /sub/\n";
    swapTestTree($base . '/target', $foreign + [
        '.htaccess' => $customHtaccess,
        'index.php' => 'alt-index',
        'obsolete.php' => 'entfällt',
        'media-proxy.php' => 'eigenes Skript',
        'update.json' => '{"slug":"365cms-core","type":"core","version":"4.3.5"}',
        'core/Version.php' => '4.3.5',
        'core/core-root-entries.json' => swapTestManifest(['.htaccess', 'index.php', 'obsolete.php', 'core']),
        'uploads/2026/12/bild.jpg' => 'bild',
        'config/app.php' => 'zugangsdaten',
    ]);
    swapTestTree($base . '/source', [
        '.htaccess' => "RewriteEngine On\nRewriteBase /\n",
        'index.php' => 'neu-index',
        'core/Version.php' => '4.3.6',
        'core/core-root-entries.json' => swapTestManifest(['.htaccess', 'index.php', 'core']),
    ]);

    $error = swapTestRun($base . '/source', $base . '/target', $base . '/rollback');
    T::check($error === null, 'Tausch ohne Fehler', $error?->getMessage() ?? '');
    $after = swapTestRead($base . '/target');
    foreach ($foreign as $path => $content) {
        T::same($content, $after[$path] ?? null, $path . ' bleibt erhalten');
    }
    T::check(!isset($after['obsolete.php']), 'obsolete.php (im Manifest der installierten Version) wird weiterhin entfernt');
    T::check(!isset($after['update.json']), 'update.json des Cores (früher ausgeliefert, am Inhalt erkannt) wird entfernt');
    T::same('eigenes Skript', $after['media-proxy.php'] ?? null, '4.5.1: Datei ohne Beleg für die Herkunft bleibt stehen');
    T::same('4.3.6', $after['core/Version.php'] ?? null, 'Core ersetzt');
    T::same("RewriteEngine On\nRewriteBase /\n", $after['.htaccess'] ?? null, '.htaccess aus dem Paket ist aktiv');
    $backups = array_values(array_filter(array_keys($after), static fn (string $path): bool => str_starts_with($path, '.htaccess.bak-')));
    T::same(['.htaccess.bak-' . CMS\Version::CURRENT], $backups, 'abweichende .htaccess als .htaccess.bak-<Version> gesichert');
    T::same($customHtaccess, $after[$backups[0] ?? ''] ?? null, 'Sicherung enthält die angepasste Fassung (RewriteBase /sub/)');
    T::same($backups, UpdateService::findHtaccessBackups($base . '/target'), 'findHtaccessBackups() findet die Sicherung (Vorabprüfung, Warnzentrale)');
    T::same('bild', $after['uploads/2026/12/bild.jpg'] ?? null, 'uploads/ unangetastet');
    T::check(!is_dir($base . '/rollback'), 'Rollback-Verzeichnis wird nach Erfolg entfernt');

    // Zweites Update mit gleicher .htaccess: keine weitere Sicherung; die vorhandene Sicherung bleibt als fremder Eintrag stehen.
    swapTestRemove($base . '/source');
    swapTestTree($base . '/source', [
        '.htaccess' => "RewriteEngine On\nRewriteBase /\n",
        'index.php' => 'neu-index-2',
        'core/Version.php' => '4.3.7',
        'core/core-root-entries.json' => swapTestManifest(['.htaccess', 'index.php', 'core']),
    ]);
    $error = swapTestRun($base . '/source', $base . '/target', $base . '/rollback');
    T::check($error === null, 'zweiter Tausch ohne Fehler', $error?->getMessage() ?? '');
    $again = swapTestRead($base . '/target');
    T::same($backups, array_values(array_filter(array_keys($again), static fn (string $path): bool => str_starts_with($path, '.htaccess.bak-'))), 'unveränderte .htaccess: keine neue Sicherung, alte bleibt');
    T::same('acme', $again['.well-known/acme-challenge/tok'] ?? null, '.well-known bleibt auch beim zweiten Update');

    swapTestRemove($base);
});

T::run('Audit 4.3.6 UPD-01: gescheiterter Tausch entfernt die .htaccess-Sicherung wieder; fremde Einträge bleiben', static function (): void {
    $base = sys_get_temp_dir() . '/cms-update-swap-' . bin2hex(random_bytes(4));
    // Fehler beim Einsetzen von admin/: ohne root über ein schreibgeschütztes Ziel, als root (Container) über ein Paket auf
    // einem anderen Dateisystem (rename() eines Verzeichnisses scheitert dort mit EXDEV, Dateien kopiert PHP).
    $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
    $source = $base . '/source';
    if ($isRoot) {
        $shm = '/dev/shm';
        if (!is_dir($shm) || !is_writable($shm) || @stat($shm)['dev'] === @stat(sys_get_temp_dir())['dev']) {
            T::info('als root ohne zweites Dateisystem (/dev/shm): Fehlerfall übersprungen');

            return;
        }
        $source = $shm . '/cms-update-swap-src-' . bin2hex(random_bytes(4));
    }
    swapTestTree($base . '/target', [
        '.htaccess' => "RewriteBase /sub/\n",
        'index.php' => 'alt-index',
        'robots.txt' => 'User-agent: *',
        '.well-known/security.txt' => 'Contact: x',
        'core/Version.php' => '4.3.5',
        'admin/index.php' => 'alt-admin',
    ]);
    swapTestTree($source, ['.htaccess' => "RewriteBase /\n", 'index.php' => 'neu-index', 'core/Version.php' => '4.3.6', 'admin/index.php' => 'neu-admin']);
    $before = swapTestRead($base . '/target');
    if (!$isRoot) {
        chmod($base . '/target/admin', 0555);
        chmod($base . '/target', 0555);
    }
    set_error_handler(static fn (): bool => true);   // erwartete Warnungen von rename()
    $error = swapTestRun($source, $base . '/target', $base . '/rollback');
    restore_error_handler();
    if (!$isRoot) {
        chmod($base . '/target', 0755);
        chmod($base . '/target/admin', 0755);
    }
    T::check($error instanceof RuntimeException, 'Tausch scheitert', $error?->getMessage() ?? 'kein Fehler');
    T::same($before, swapTestRead($base . '/target'), 'Installation unverändert, keine .htaccess.bak-* übrig');
    T::check(!is_dir($base . '/rollback'), 'leeres Rollback-Verzeichnis entfernt');

    swapTestRemove($base);
    swapTestRemove($source);
});

T::run('Audit 4.3.6 UPD-01: Manifest der Root-Einträge entspricht dem Update-Paket und dem eingebauten Rückfall', static function (): void {
    $manifest = json_decode((string) file_get_contents(ABSPATH . UpdateService::CORE_ROOT_MANIFEST), true);
    T::check(is_array($manifest) && ($manifest['format'] ?? null) === 1, 'core/core-root-entries.json lesbar (format 1)');
    $runtime = ['backups', 'cache', 'config', 'config.php', 'logs', 'marketplace', 'private', 'uploads', 'update.json'];
    $runtime[] = 'robots.txt'; // seit 4.3.8 in keinem Paket (RELEASE_SITE_FILES in build-release.php)
    $tracked = [];
    // Versionierte Einträge laut Git; ohne Git (Container) die Einträge des Arbeitsverzeichnisses CMS/.
    exec('git -C ' . escapeshellarg(ABSPATH) . ' ls-files . 2>/dev/null', $files, $code);
    if ($code === 0 && $files !== []) {
        foreach ($files as $file) {
            $tracked[explode('/', $file, 2)[0]] = true;
        }
    } else {
        foreach (array_diff(scandir(ABSPATH) ?: [], ['.', '..']) as $entry) {
            $tracked[$entry] = true;
        }
    }
    $expected = array_values(array_diff(array_keys($tracked), $runtime));
    sort($expected);
    $entries = (array) ($manifest['entries'] ?? []);
    sort($entries);
    T::same($expected, $entries, 'entries = oberste Ebene des Update-Pakets (versionierte Einträge ohne Laufzeitpfade und update.json)');
    $fallback = (new ReflectionClassConstant(UpdateService::class, 'CORE_ROOT_ENTRIES_FALLBACK'))->getValue();
    $listed = array_merge((array) ($manifest['entries'] ?? []), (array) ($manifest['obsolete'] ?? []));
    sort($listed);
    sort($fallback);
    T::same($listed, $fallback, 'eingebauter Rückfall = entries + obsolete des Manifests');
    T::same([], array_values(array_intersect($listed, ['backups', 'cache', 'config', 'config.php', 'logs', 'marketplace', 'private', 'uploads'])), 'keine Laufzeitpfade im Manifest');
    T::same(UpdateService::readCoreRootManifest(ABSPATH), array_values(array_unique($listed === [] ? [] : array_merge((array) $manifest['entries'], (array) $manifest['obsolete']))), 'readCoreRootManifest() liest entries und obsolete');
});

T::run('Audit 4.3.6 FILES-08: Staging- und Rollback-Verzeichnisse sind ab dem Anlegen gesperrt', static function (): void {
    $base = sys_get_temp_dir() . '/cms-update-swap-' . bin2hex(random_bytes(4));
    mkdir($base, 0755, true);
    $service = (new ReflectionClass(UpdateService::class))->newInstanceWithoutConstructor();
    $stage = (new ReflectionMethod($service, 'createAdjacentTemporaryDirectory'))->invoke($service, $base, '365cms_upd_stage_');
    T::check(preg_match(UpdateService::UPDATE_WORKDIR_PATTERN, basename($stage)) === 1, 'Name nach UPDATE_WORKDIR_PATTERN');
    T::same("Require all denied\n", (string) @file_get_contents($stage . '/.htaccess'), 'Staging: .htaccess mit Require all denied direkt nach dem Anlegen');

    // Core-Tausch: Rollback ohne eigene .htaccess im Plan bekommt die Sperre; nach Erfolg wird es entfernt.
    swapTestTree($base . '/target', ['index.php' => 'alt', 'core/Version.php' => '4.3.5', 'admin/a.php' => 'alt']);
    swapTestTree($base . '/source', ['index.php' => 'neu', 'core/Version.php' => '4.3.6', 'admin/a.php' => 'neu']);
    $plan = (new ReflectionMethod($service, 'buildContentSwapPlan'))->invoke($service, $base . '/source', $base . '/target', 'core');
    T::check(!in_array('.htaccess', $plan['backup'], true) && !in_array('.htaccess', $plan['copied'], true), 'Plan ohne .htaccess');
    $error = swapTestRun($base . '/source', $base . '/target', $base . '/365cms_upd_backup_0123456789abcdef');
    T::check($error === null && !is_dir($base . '/365cms_upd_backup_0123456789abcdef'), 'Tausch erfolgreich, Rollback entfernt', $error?->getMessage() ?? '');

    $updateService = (string) file_get_contents(ABSPATH . 'core/Services/UpdateService.php');
    T::check(str_contains($updateService, '$this->writeWorkdirGuard($backupPath);') && substr_count($updateService, '$this->writeWorkdirGuard(') >= 3, 'Sperre in Staging, Plugin-/Theme-Rollback und Core-Rollback');
    T::check(str_contains($updateService, "self::UPDATE_STAGE_PACKAGE_DIR") && str_contains($updateService, '$zip->extractTo($extractRoot)'), 'Paket wird neben der Sperrdatei in einen Unterordner entpackt');

    swapTestRemove($base);
});

// 42X-06 (4.2.9): signierte Core-Update-Pakete. Eigener Prozess, weil die Prüfungen die Konstanten aus config/app.php je
// Szenario anders setzen und Mutanten über TESTS/lib/Mutant.php laden (eigenes Skript, damit die Suitenzahl gleich bleibt).
T::run('42X-06: Signaturprüfung der Core-Pakete (signature.php)', static function (): void {
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/signature.php') . (T::$verbose ? ' -v' : '');
    exec($command . ' 2>&1', $output, $exitCode);
    if ($exitCode !== 0 || T::$verbose) {
        echo implode(PHP_EOL, $output) . PHP_EOL;
    }
    $summary = (string) (preg_grep('/^Bestanden: /', $output) ? array_values(preg_grep('/^Bestanden: /', $output))[0] : '');
    T::check($exitCode === 0, 'signature.php grün', $summary !== '' ? $summary : 'Exit ' . $exitCode);
});

// Audit 4.2.0 (AP-09, 09.3): gescheiterte Updates (Update-Sperre, unvollständiges Entpacken, Wiederherstellung). Eigener
// Prozess je Szenario wie bei signature.php (ABSPATH und Dateigrößen-Grenze gelten je Prozess).
T::run('AP-09.3: gescheiterte Core-Updates (install-failures.php)', static function (): void {
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/install-failures.php') . (T::$verbose ? ' -v' : '');
    exec($command . ' 2>&1', $output, $exitCode);
    if ($exitCode !== 0 || T::$verbose) {
        echo implode(PHP_EOL, $output) . PHP_EOL;
    }
    $summary = (string) (preg_grep('/^Bestanden: /', $output) ? array_values(preg_grep('/^Bestanden: /', $output))[0] : '');
    T::check($exitCode === 0, 'install-failures.php grün', $summary !== '' ? $summary : 'Exit ' . $exitCode);
});

// Audit 4.3.6 UPD-07: Versionsformat der Core-Update-Prüfung (eigener Prozess: Transport-Attrappe vor dem Autoloader).
T::run('UPD-07: Core-Update-Prüfung übernimmt nur Versionen x.y.z (core-check.php)', static function (): void {
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/core-check.php') . (T::$verbose ? ' -v' : '');
    exec($command . ' 2>&1', $output, $exitCode);
    if ($exitCode !== 0 || T::$verbose) {
        echo implode(PHP_EOL, $output) . PHP_EOL;
    }
    $summary = (string) (preg_grep('/^Bestanden: /', $output) ? array_values(preg_grep('/^Bestanden: /', $output))[0] : '');
    T::check($exitCode === 0, 'core-check.php grün', $summary !== '' ? $summary : 'Exit ' . $exitCode);
});

T::run('A46-0-17: gleichzeitige Aufrufe teilen sich den Update-Cache (cache-race.php)', static function (): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/cache-race.php') . ' 2>&1', $output, $exitCode);
    if ($exitCode !== 0 || T::$verbose) {
        echo implode(PHP_EOL, $output) . PHP_EOL;
    }
    T::check($exitCode === 0, 'cache-race.php grün', 'Exit ' . $exitCode);
});

T::finish();
