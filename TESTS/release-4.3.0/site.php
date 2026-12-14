<?php
/**
 * Hilfsprozess der Suite `release-4.3.0` (4.3.0, W5.2). Lädt die Testinstallation `<site>` wie `cli.php` (Konfiguration,
 * Autoloader, Bootstrap) und führt einen Schritt aus, den es als Konsolenbefehl nicht gibt. Ausgabe: eine JSON-Zeile.
 *
 *   php site.php install <site> <db>             Installer der Installation (Code-Stand der Installation, wie install.php Schritt 5)
 *   php site.php webhook-endpoint <site>         Empfänger https://hooks.example.com/365cms für alert.raised anlegen
 *   php site.php webhook-deliver <site> <addr>   fällige Zustellungen senden; hooks.example.com zeigt auf <addr> (lokaler Empfänger)
 *
 * Die SSRF-Prüfung lässt lokale Ziele nicht zu: Beim Anlegen löst hooks.example.com auf eine öffentliche Adresse auf, bei der
 * Zustellung lenkt der Transport die Anfrage auf den lokalen Empfänger um. Verschlüsselung des Geheimnisses, Signatur,
 * Warteschlange und Datenbank sind die der Installation.
 */

declare(strict_types=1);

[$mode, $site] = [(string) ($argv[1] ?? ''), rtrim((string) ($argv[2] ?? ''), '/')];
require __DIR__ . '/prepend.php';

if ($mode === 'install') {
    define('ABSPATH', $site . '/');
    define('CMS_INSTALLER_RUNNING', true);
    require $site . '/install/InstallerService.php';
    $dbName = (string) ($argv[3] ?? '');
    $installer = new \CMS\Install\InstallerService($site);
    $db = ['db_host' => (string) getenv('CMS_TEST_DB_HOST'), 'db_name' => $dbName, 'db_user' => (string) getenv('CMS_TEST_DB_USER'), 'db_pass' => (string) getenv('CMS_TEST_DB_PASS'), 'db_prefix' => 'cms_'];
    $settings = ['site_name' => 'Release-Test', 'site_url' => 'http://127.0.0.1', 'admin_email' => 'admin@example.test'];
    $keys = ['auth_key' => $installer->generateSecurityKey(), 'secure_auth_key' => $installer->generateSecurityKey(), 'nonce_key' => $installer->generateSecurityKey()];
    $ok = $installer->createConfigFile(['created_at' => date('Y-m-d H:i:s'), 'debug_mode' => false] + $db + $keys + $settings) === true;
    $pdo = new PDO('mysql:host=' . $db['db_host'] . ';dbname=' . $dbName . ';charset=utf8mb4', $db['db_user'], $db['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $installer->createDatabaseTables($pdo, 'cms_');
    $ok = $ok && $installer->createAdminUser($pdo, 'admin', 'admin@example.test', (string) getenv('CMS_RELEASE_TEST_ADMIN_PASS'), 'cms_') === true;
    $ok = $ok && $installer->createDefaultSettings($pdo, $settings['site_name'], $settings['admin_email'], 'cms_', $installer->getDefaultInstallableCoreModuleStates(), 'classic');
    $installer->initializeLandingPageData($pdo, 'cms_');
    $installer->clearSchemaManagerFlagFile();
    $installer->writeInstallerLockFile(['site_url' => $settings['site_url']]);
    echo json_encode(['success' => $ok]), "\n";
    exit($ok ? 0 : 1);
}

define('CMS_CLI_RUNNING', true);
require $site . '/config.php';
spl_autoload_register(static function (string $class) use ($site): void {
    if (str_starts_with($class, 'CMS\\')) {
        $file = $site . '/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
\CMS\Bootstrap::instance();

if ($mode === 'webhook-endpoint') {
    $service = new \CMS\Services\Webhooks\WebhookService(null, null, null, null, null, null, static fn (string $host): array => ['93.184.215.14']);
    $endpoint = $service->createEndpoint('Leitstand', 'https://hooks.example.com/365cms', ['alert.raised'], 1);
    echo json_encode($endpoint, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit(empty($endpoint['success']) ? 1 : 0);
}

if ($mode === 'webhook-deliver') {
    $address = (string) ($argv[3] ?? '');
    $service = new \CMS\Services\Webhooks\WebhookService(null, null, null, static function (string $url, array $headers, string $body) use ($address): array {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $ch = curl_init(str_replace('https://hooks.example.com', 'http://' . $address, $url));
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $lines, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return ['success' => $status >= 200 && $status < 300, 'status' => $status, 'error' => $status === 0 ? 'keine Antwort' : ''];
    }, null, null, static fn (string $host): array => ['93.184.215.14']);
    echo json_encode($service->deliverDue(), JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

fwrite(STDERR, "unbekannter Modus\n");
exit(2);
