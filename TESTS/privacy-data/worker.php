<?php
/**
 * Kindprozess der Suite `privacy-data`: lädt die Testinstallation `<site>` wie `cli.php` (config.php, Bootstrap) und führt
 * eine Aktion aus. Ausgabe: JSON in der letzten Zeile.
 *
 *   php TESTS/privacy-data/worker.php <site> <normal|weak> <aktion> [JSON-Argumente]
 *
 * `weak` lädt statt `config/app.php` eine Kopie mit Platzhaltern in AUTH_KEY/SECURE_AUTH_KEY und ohne CMS_ENCRYPTION_KEY
 * (Konfiguration aus einem Git-Stand ohne Installer, PRIV-06).
 */

declare(strict_types=1);

[$site, $mode, $action] = [rtrim((string) ($argv[1] ?? ''), '/'), (string) ($argv[2] ?? 'normal'), (string) ($argv[3] ?? '')];
$args = json_decode((string) ($argv[4] ?? '{}'), true) ?: [];

define('CMS_CLI_RUNNING', true);
define('ABSPATH', $site . '/');
chdir($site);
if ($mode === 'weak') {
    $config = (string) file_get_contents($site . '/config/app.php');
    $config = (string) preg_replace("/define\\('(AUTH_KEY|SECURE_AUTH_KEY)',\\s*'[^']*'\\);/", "define('$1', 'REPLACE_VIA_INSTALLER');", $config);
    $config = (string) preg_replace("/^.*CMS_ENCRYPTION_KEY'.*$/m", '', $config);
    $weakConfig = $site . '/config/app-weak.php';
    file_put_contents($weakConfig, $config);
    require $weakConfig;
    unlink($weakConfig);
} else {
    require $site . '/config.php';
}
spl_autoload_register(static function (string $class) use ($site): void {
    if (str_starts_with($class, 'CMS\\')) {
        $file = $site . '/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
\CMS\Bootstrap::instance();

$fires = [];
\CMS\Hooks::addAction('dsgvo_delete_data', static function (mixed $userId = null, mixed $email = null) use (&$fires): void {
    $fires[] = [is_numeric($userId) ? (int) $userId : null, is_string($email) ? $email : null];
}, 1);

$out = static function (array $data): never {
    echo PHP_EOL . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
};

switch ($action) {
    case 'export':
        $name = \CMS\Services\AccountPrivacyExport::handleExport((int) $args['user_id'], (string) $args['email']);
        $out(['name' => $name, 'path' => $name !== '' ? (string) \CMS\Services\AccountPrivacyExport::exportPath($name) : '']);

    case 'storage-path':
        $out(['path' => \CMS\Services\PrivateStorageService::getInstance()->path((string) $args['area'])]);

    case 'hard-delete':
        require_once $site . '/admin/modules/users/UsersModule.php';
        $result = (new \UsersModule())->deleteUser((int) $args['user_id']);
        $out(['result' => $result, 'fires' => $fires]);

    case 'execute-deletion':
        require_once $site . '/admin/modules/legal/DeletionRequestsModule.php';
        $result = (new \DeletionRequestsModule())->executeDeletion((int) $args['request_id']);
        $out(['result' => $result, 'fires' => $fires]);

    case 'deletion-table':
        require_once $site . '/admin/modules/legal/DeletionRequestsModule.php';
        new \DeletionRequestsModule();
        $out(['ok' => true]);

    case 'cron-daily':
        \CMS\Hooks::doAction('cms_cron_daily');
        $out(['ok' => true]);

    case 'retention-labels':
        $rules = \CMS\Services\DataRetentionService::getInstance()->getRules();
        $labels = [];
        foreach ($rules as $key => $rule) {
            $labels[$key] = [$rule->label, $rule->description];
        }
        $out(['labels' => $labels]);

    case 'sync-privacy':
        require_once $site . '/admin/modules/legal/LegalSitesModule.php';
        $module = new \LegalSitesModule();
        (new \ReflectionMethod($module, 'syncRelatedSettingsForType'))->invoke($module, 'privacy', (int) $args['page_id']);
        \CMS\Services\Forms\FormSettings::flush();
        $out(['forms_privacy_url' => \CMS\Services\Forms\FormSettings::privacyUrl()]);

    case 'privacy-url':
        $out([
            'forms' => \CMS\Services\Forms\FormSettings::privacyUrl(),
            'legal' => \CMS\Services\Legal\LegalPageLinks::privacyUrl((string) ($args['configured'] ?? '')),
        ]);

    case 'secrets':
        $crypto = \CMS\Services\CryptoService::getInstance();
        $stored = \CMS\Services\SettingsService::getInstance()->set('privacy_test', 'api_secret', 'geheim-' . $mode, true);
        $report = new \CMS\Services\Security\StoredSecretKeyReport();
        $out([
            'weak' => $crypto->hasWeakKey(),
            'stored' => $stored,
            'summary' => \CMS\Services\Security\StoredSecretKeyReport::summarize($report->collect()),
        ]);

    case 'feature-usage-table':
        \CMS\Services\FeatureUsageService::getInstance();
        $out(['ok' => true]);

    case 'webhook-create':
        // Auflösung des Ziels fest auf eine öffentliche Adresse (ohne DNS); verschlüsselt wird wie im Betrieb.
        $service = new \CMS\Services\Webhooks\WebhookService(null, null, null, null, null, null, static fn (string $host): array => ['93.184.216.34']);
        $events = array_keys(\CMS\Services\Webhooks\WebhookService::events());
        $out(['result' => $service->createEndpoint('Datenschutz-Test', 'https://hooks.example.com/privacy', [$events[0]], 1)]);

    case 'webhook-regenerate':
        $out(['result' => \CMS\Services\Webhooks\WebhookService::getInstance()->regenerateSecret((int) $args['id'])]);

    default:
        $out(['error' => 'unbekannte Aktion ' . $action]);
}
