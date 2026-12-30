<?php
declare(strict_types=1);

namespace CMS\Install;

use PDO;
use PDOException;

if (!defined('ABSPATH')) {
    exit;
}

final class InstallerController
{
    private const ALLOWED_REDIRECTS = ['?step=1', '?step=2', '?step=3', '?step=4', '?step=5', '?step=6'];

    private array|bool $existingConfig;
    private bool $isReinstall;
    /** @var list<string> */
    private array $errors = [];

    public function __construct(private readonly InstallerService $service)
    {
        $this->existingConfig = $this->service->parseExistingConfig();
        $this->isReinstall = $this->existingConfig !== false;
    }

    public function handle(): void
    {
        $step = (string) ($_POST['step'] ?? $_GET['step'] ?? '1');
        $this->guardInstalledInstaller($step);

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$this->verifyCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
            http_response_code(403);
            $this->render('blocked', [
                'blockedTitle' => 'Sicherheitscheck fehlgeschlagen',
                'blockedMessage' => 'Der Installer hat die Anfrage verworfen, weil der Formular-Token fehlt oder abgelaufen ist.',
                'blockedHint' => 'Bitte die Installationsseite neu laden und den Schritt erneut absenden.',
            ]);
        }

        match ($step) {
            '1' => $this->renderWelcome(),
            'update' => $this->handleUpdate(),
            '2' => $this->handleDatabaseStep(),
            '3' => $this->handleSiteStep(),
            '4' => $this->handleLayoutStep(),
            '5' => $this->handleAdminStep(),
            '6' => $this->renderSuccess(),
            default => $this->redirect('?step=1'),
        };
    }

    private function guardInstalledInstaller(string $step): void
    {
        // Als installiert gilt: lesbare Konfiguration, vorhandene Sperrdatei oder eine bereits
        // angepasste config/app.php (z. B. Zugangsdaten per Umgebungsvariable, die der Parser nicht erkennt).
        $hasLock = $this->service->hasInstallerLock();
        if ($this->existingConfig === false && !$hasLock && !$this->service->hasCustomizedConfig()) {
            return;
        }

        if (!$hasLock && is_array($this->existingConfig)) {
            $this->service->writeInstallerLockFile($this->existingConfig);
        }

        // install_retry: Neuinstallation nach dem Leeren der Datenbank gescheitert (rollbackInstallation()). Ein Admin-Konto gibt es
        // dann nicht mehr; nur diese Browsersitzung darf weitermachen.
        if (!isset($_SESSION['install_success']) && empty($_SESSION['install_retry']) && !$this->service->canAccessInstalledInstaller()) {
            http_response_code(403);
            $this->render('blocked', $this->existingConfig === false ? [
                'blockedHint' => 'Die Installation ist gesperrt (config/install.lock bzw. angepasste config/app.php). Für eine bewusste Neuinstallation die Sperrdatei per SFTP/SSH entfernen und eine unveränderte Konfigurationsvorlage verwenden.',
            ] : []);
        }

        $this->requireReauthForReinstall($step);
    }

    /**
     * Audit 4.3.6 UPD-02: Eine Neuinstallation über das Web (Schritte 2 bis 5, leert auf Wunsch die Datenbank) verlangt
     * das Passwort des angemeldeten Admins; die Bestätigung gilt 15 Minuten für dieses Konto.
     */
    private function requireReauthForReinstall(string $step): void
    {
        if (isset($_SESSION['install_success']) || !empty($_SESSION['install_retry'])) {
            return;
        }
        $userId = $this->service->currentAdminId();
        if (!InstallerService::reauthRequired($step, PHP_SAPI === 'cli', $_SESSION, $userId, time())) {
            return;
        }

        $reauthError = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['installer_reauth'])) {
            if (!$this->verifyCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
                $reauthError = 'Der Formular-Token fehlt oder ist abgelaufen. Bitte erneut versuchen.';
            } else {
                $verified = $this->service->verifyAdminPassword($userId, (string) ($_POST['reauth_password'] ?? ''));
                if ($verified === true) {
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        session_regenerate_id(true);
                    }
                    $_SESSION[InstallerService::REAUTH_SESSION_KEY] = ['user_id' => $userId, 'until' => time() + InstallerService::REAUTH_TTL_SECONDS];
                    if (($_POST['reinstall'] ?? '') === '1') {
                        $_SESSION['is_reinstall'] = true;
                    }
                    $this->redirect('?step=' . $step);
                }
                $reauthError = is_string($verified) ? $verified : 'Das Passwort ist nicht korrekt.';
            }
        }

        http_response_code(403);
        $this->render('reauth', [
            'reauthStep' => $step,
            'reauthError' => $reauthError,
            'reauthReinstall' => ($_POST['reinstall'] ?? '') === '1' || !empty($_SESSION['is_reinstall']),
        ]);
    }

    private function renderWelcome(): void
    {
        if (!defined('CMS_MIN_PHP_VERSION')) {
            define('CMS_MIN_PHP_VERSION', '8.4.1');
        }

        $this->render('welcome', [
            'autoUrl' => $this->service->autoDetectUrl(),
            'subfolder' => $this->service->installSubfolder(),
            'phpVersion' => PHP_VERSION,
            'requiredPhpVersion' => CMS_MIN_PHP_VERSION,
            'phpCompatible' => version_compare(PHP_VERSION, CMS_MIN_PHP_VERSION, '>='),
            'mysqlAvailable' => extension_loaded('pdo_mysql'),
            'writePermission' => is_writable(ABSPATH),
            'existingConfig' => $this->existingConfig,
            'isReinstall' => $this->isReinstall,
        ]);
    }

    private function handleUpdate(): void
    {
        if ($this->existingConfig === false) {
            $this->redirect('?step=1');
        }

        $updateErrors = [];
        $tableResults = [];
        $updateStatus = $this->service->getInstalledDatabaseUpdateStatus();

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['run_update'])) {
            $newSiteName = trim((string) ($_POST['site_name'] ?? $this->existingConfig['site_name'] ?? ''));
            $newSiteUrl = $this->normalizeSiteUrl((string) ($_POST['site_url'] ?? $this->existingConfig['site_url'] ?? ''));
            $newAdminEmail = trim((string) ($_POST['admin_email'] ?? $this->existingConfig['admin_email'] ?? ''));
            $newDebugMode = isset($_POST['debug_mode']) ? 'true' : 'false';

            if ($newSiteName === '') {
                $updateErrors[] = 'Site-Name darf nicht leer sein.';
            }

            if ($newSiteUrl === '') {
                $updateErrors[] = 'Site-URL muss eine gültige http(s)-URL ohne abschließenden Slash sein.';
            }

            if (!filter_var($newAdminEmail, FILTER_VALIDATE_EMAIL)) {
                $updateErrors[] = 'Admin E-Mail ist ungültig.';
            }

            $configResult = $updateErrors === [] ? $this->service->updateConfigFile($this->existingConfig, [
                'site_name' => $newSiteName,
                'site_url' => $newSiteUrl,
                'admin_email' => $newAdminEmail,
                'debug_mode' => $newDebugMode,
            ]) : 'validation_failed';

            if ($configResult !== true && $configResult !== 'validation_failed') {
                // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string -- Fehlermeldung, kein SQL
                $updateErrors[] = 'Config-Update fehlgeschlagen: ' . $configResult;
            } else {
                try {
                    if ($updateErrors !== []) {
                        throw new \RuntimeException('Validierung fehlgeschlagen');
                    }

                    $upgradeResult = $this->service->runInstalledDatabaseUpdate();
                    if (empty($upgradeResult['success'])) {
                        throw new \RuntimeException((string) ($upgradeResult['message'] ?? 'Datenbank-Update konnte nicht abgeschlossen werden.'));
                    }

                    $dsn = "mysql:host={$this->existingConfig['db_host']};dbname={$this->existingConfig['db_name']};charset=utf8mb4";
                    $pdo = new PDO($dsn, $this->existingConfig['db_user'], $this->existingConfig['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                    $tableResults = ['schema_update' => true];

                    $prefix = $this->existingConfig['db_prefix'] ?? 'cms_';
                    $settingStmt = $pdo->prepare(
                        "INSERT INTO {$prefix}settings (option_name, option_value, autoload)
                         VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)"
                    );
                    foreach ([
                        'site_name' => $newSiteName,
                        'admin_email' => $newAdminEmail,
                        'site_title' => $newSiteName,
                    ] as $key => $value) {
                        try {
                            $settingStmt->execute([$key, $value]);
                        } catch (PDOException) {
                        }
                    }

                    $newTables = ['schema_update'];
                    $this->service->writeInstallerLockFile($this->existingConfig + ['site_url' => $newSiteUrl]);
                    $_SESSION['install_success'] = [
                        'username' => '',
                        'site_url' => $newSiteUrl,
                        'is_update' => true,
                        'tables_created' => $newTables,
                    ];
                    $this->redirect('?step=6');
                } catch (PDOException $e) {
                    $updateErrors[] = 'Datenbankfehler: ' . $e->getMessage();
                } catch (\RuntimeException $e) {
                    $updateErrors[] = $e->getMessage();
                }
            }
        }

        $this->render('update', [
            'updateErrors' => $updateErrors,
            'tableResults' => $tableResults,
            'existingConfig' => $this->existingConfig,
            'fSiteName' => (string) ($_POST['site_name'] ?? $this->existingConfig['site_name'] ?? 'IT Expert Network'),
            'fSiteUrl' => (string) ($_POST['site_url'] ?? $this->existingConfig['site_url'] ?? $this->service->autoDetectUrl()),
            'fAdminEmail' => (string) ($_POST['admin_email'] ?? $this->existingConfig['admin_email'] ?? ''),
            'fDebugMode' => (($this->existingConfig['debug_mode'] ?? 'false') === 'true'),
            'updateStatus' => $updateStatus,
        ]);
    }

    private function handleDatabaseStep(): void
    {
        $isReinstall = ((isset($_POST['reinstall']) && $_POST['reinstall'] === '1') || (!empty($_SESSION['is_reinstall'])));
        $submitted = null;
        $tablesToDelete = [];

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['test_db'])) {
            $dbHost = trim((string) ($_POST['db_host'] ?? ''));
            $dbName = trim((string) ($_POST['db_name'] ?? ''));
            $dbUser = trim((string) ($_POST['db_user'] ?? ''));
            $dbPass = (string) ($_POST['db_pass'] ?? '');
            $reinstallFlag = isset($_POST['reinstall_flag']) && $_POST['reinstall_flag'] === '1';
            $testResult = $this->service->testDatabaseConnection($dbHost, $dbName, $dbUser, $dbPass);
            $dbPrefix = trim((string) ($_POST['db_prefix'] ?? 'cms_'));

            if (!preg_match('/^[a-z][a-z0-9_]*_$/i', $dbPrefix)) {
                $this->errors[] = 'Tabellen-Präfix darf nur Buchstaben, Zahlen und _ enthalten und muss mit _ enden (z.B. cms_)';
            } elseif (strlen($dbPrefix) > 20) {
                $this->errors[] = 'Tabellen-Präfix darf maximal 20 Zeichen lang sein';
            } else {
                $dbPrefix = strtolower($dbPrefix);
            }

            $submitted = ['db_host' => $dbHost, 'db_name' => $dbName, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_prefix' => $dbPrefix];
            if ($testResult === true && $this->errors === []) {
                $pdo = $this->service->connect($submitted);
                $testResult = $this->service->testDatabasePrivileges($pdo, $dbPrefix);
                $target = self::databaseTarget($submitted);
                $existingTables = $testResult === true ? $this->service->tablesWithPrefix($pdo, $dbPrefix) : [];
                if ($existingTables !== [] && ($_SESSION['db_confirmed'] ?? '') !== $target) {
                    // 4.4.6: Schritt 5 löscht diese Tabellen. Die Bestätigung zählt nur für genau die Datenbank, zu der die Warnung
                    // angezeigt wurde.
                    if (($_POST['confirm_delete'] ?? '') === '1' && ($_SESSION['db_warned'] ?? '') === $target) {
                        $_SESSION['db_confirmed'] = $target;
                    } else {
                        $_SESSION['db_warned'] = $target;
                        $tablesToDelete = $existingTables;
                    }
                }
            }

            if ($testResult === true && $this->errors === [] && $tablesToDelete === []) {
                $_SESSION['db_config'] = $submitted;
                $_SESSION['is_reinstall'] = $reinstallFlag;
                $this->redirect('?step=3');
            } elseif ($testResult !== true) {
                $this->errors[] = (string) $testResult;
            }
        }

        $defaultValues = $submitted ?? $_SESSION['db_config'] ?? ($this->existingConfig !== false ? [
            'db_host' => $this->existingConfig['db_host'] ?? 'localhost',
            'db_name' => $this->existingConfig['db_name'] ?? '',
            'db_user' => $this->existingConfig['db_user'] ?? '',
            'db_pass' => '',
            'db_prefix' => $this->existingConfig['db_prefix'] ?? 'cms_',
        ] : [
            'db_host' => 'localhost',
            'db_name' => '',
            'db_user' => '',
            'db_pass' => '',
            'db_prefix' => 'cms_',
        ]);

        $this->render('database', [
            'errors' => $this->errors,
            'isReinstall' => $isReinstall || (isset($_POST['reinstall_flag']) && $_POST['reinstall_flag'] === '1'),
            'tablesToDelete' => $tablesToDelete,
            'existingConfig' => $this->existingConfig,
            'defaultValues' => $defaultValues,
        ]);
    }

    private function handleSiteStep(): void
    {
        if (!isset($_SESSION['db_config'])) {
            $this->redirect('?step=2');
        }

        $defaultCoreModules = $_SESSION['site_config']['core_modules'] ?? $this->service->getDefaultInstallableCoreModuleStates();
        $availableCoreModules = $this->service->getInstallableCoreModules();

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['site_config'])) {
            $siteName = trim((string) ($_POST['site_name'] ?? ''));
            $siteUrl = $this->normalizeSiteUrl((string) ($_POST['site_url'] ?? ''));
            $adminEmail = trim((string) ($_POST['admin_email'] ?? ''));

            if ($siteName === '') {
                $this->errors[] = 'Website-Name darf nicht leer sein.';
            }

            if ($siteUrl === '') {
                $this->errors[] = 'Website-URL muss eine gültige http(s)-URL ohne abschließenden Slash sein.';
            } elseif (trim((string) parse_url($siteUrl, PHP_URL_PATH), '/') !== '') {
                // Nur bei der Installation: Bestandsinstallationen mit von Hand gesetztem SITE_URL_PATH dürfen weiter aktualisieren.
                $this->errors[] = 'Website-URL darf keinen Unterordner enthalten. 365CMS braucht eine eigene Domain oder Subdomain, die direkt auf den CMS-Ordner zeigt.';
            }

            if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                $this->errors[] = 'Administrator E-Mail ist ungültig.';
            }

            if ($this->errors === []) {
                $siteConfig = [
                    'site_name' => $siteName,
                    'site_url' => $siteUrl,
                    'admin_email' => $adminEmail,
                    'debug_mode' => isset($_POST['debug_mode']) ? 'true' : 'false',
                    'core_modules' => $this->service->normalizeInstallableCoreModuleStates($_POST['core_modules'] ?? []),
                ];
                // Beim Zurückblättern bleibt das schon gewählte Admin-Layout erhalten.
                if (isset($_SESSION['site_config']['admin_menu_profile'])) {
                    $siteConfig['admin_menu_profile'] = $_SESSION['site_config']['admin_menu_profile'];
                }
                $_SESSION['site_config'] = $siteConfig;
                $this->redirect('?step=4');
            }
        }

        $isReinstall = !empty($_SESSION['is_reinstall']);
        $defaultValues = $_SESSION['site_config'] ?? [
            'site_name' => ($isReinstall && $this->existingConfig !== false) ? ($this->existingConfig['site_name'] ?? 'IT Expert Network') : 'IT Expert Network',
            // Ohne Unterordner: Hinter einem Proxy weicht er von der öffentlichen Adresse ab.
            'site_url' => substr($this->service->autoDetectUrl(), 0, strlen($this->service->autoDetectUrl()) - strlen($this->service->installSubfolder())),
            'admin_email' => ($isReinstall && $this->existingConfig !== false) ? ($this->existingConfig['admin_email'] ?? '') : '',
            'debug_mode' => false,
            'core_modules' => $defaultCoreModules,
        ];

        $this->render('site', [
            'errors' => $this->errors,
            'defaultValues' => $defaultValues,
            'dbCleaned' => $_SESSION['db_cleaned'] ?? null,
            'availableCoreModules' => $availableCoreModules,
        ]);
    }

    private function handleLayoutStep(): void
    {
        if (!isset($_SESSION['db_config'])) {
            $this->redirect('?step=2');
        }
        if (!isset($_SESSION['site_config'])) {
            $this->redirect('?step=3');
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_layout'])) {
            $_SESSION['site_config']['admin_menu_profile'] = $this->service->normalizeAdminMenuProfile($_POST['admin_menu_profile'] ?? '');
            $this->redirect('?step=5');
        }

        $this->render('layout', [
            'selectedProfile' => $this->service->normalizeAdminMenuProfile($_SESSION['site_config']['admin_menu_profile'] ?? ''),
            'profiles' => $this->service->getAdminMenuProfilePreviews(
                is_array($_SESSION['site_config']['core_modules'] ?? null) ? $_SESSION['site_config']['core_modules'] : []
            ),
        ]);
    }

    private function handleAdminStep(): void
    {
        if (!isset($_SESSION['db_config'], $_SESSION['site_config'])) {
            $this->redirect('?step=2');
        }
        if (!isset($_SESSION['site_config']['admin_menu_profile'])) {
            $this->redirect('?step=4');
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['install'])) {
            $adminUsername = trim((string) ($_POST['admin_username'] ?? ''));
            $adminEmail = trim((string) ($_POST['admin_email'] ?? ''));
            $adminPassword = (string) ($_POST['admin_password'] ?? '');
            $adminPasswordConfirm = (string) ($_POST['admin_password_confirm'] ?? '');

            if ($adminUsername === '' || $adminEmail === '' || $adminPassword === '') {
                $this->errors[] = 'Alle Felder sind erforderlich';
            } elseif (!preg_match('/^[a-zA-Z0-9_.-]{3,60}$/', $adminUsername)) {
                $this->errors[] = 'Benutzername darf nur Buchstaben, Zahlen, Punkt, Unterstrich und Bindestrich enthalten und muss 3–60 Zeichen lang sein';
            } elseif (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                $this->errors[] = 'E-Mail-Adresse ist ungültig';
            } elseif ($adminPassword !== $adminPasswordConfirm) {
                $this->errors[] = 'Passwörter stimmen nicht überein';
            } elseif (mb_strlen($adminPassword) < 12) {
                $this->errors[] = 'Passwort muss mindestens 12 Zeichen lang sein';
            } elseif (preg_match('/\p{Lu}/u', $adminPassword) !== 1 || preg_match('/\p{Ll}/u', $adminPassword) !== 1
                || preg_match('/\p{Nd}/u', $adminPassword) !== 1 || preg_match('/[^\p{L}\p{N}]/u', $adminPassword) !== 1) {
                // SEC-410-23: Standard-Richtlinie (PasswordPolicyService) schon bei der Installation.
                $this->errors[] = 'Passwort braucht Groß- und Kleinbuchstaben, eine Ziffer und ein Sonderzeichen';
            } else {
                $dbConfig = $_SESSION['db_config'];
                $siteConfig = $_SESSION['site_config'];
                $prefix = $dbConfig['db_prefix'] ?? 'cms_';

                // NEW-UM-03 (4.3.4): Sperre schema vor config/app.php nehmen. Sobald die Konfiguration steht, bootet jeder
                // gleichzeitige Request den Core; unter belegter Sperre überspringt er Tabellenanlage, Migration und den
                // Standard-Admin (Audit 4.3 F7-2), statt neben dem Installer ein Konto „admin“ anzulegen.
                $schemaLock = $this->acquireInstallSchemaLock();
                if ($schemaLock === false) {
                    $this->errors[] = 'Die Installation läuft bereits (anderer Tab oder Prozess). Bitte warten und die Seite danach neu laden.';
                    $this->render('admin', [
                        'errors' => $this->errors,
                        'defaultEmail' => (string) ($_SESSION['site_config']['admin_email'] ?? ''),
                    ]);
                }
                $snapshot = null;
                $cleaned = false;
                $target = self::databaseTarget($dbConfig);
                try {
                    $pdo = $this->service->connect($dbConfig);
                    $existingTables = $this->service->tablesWithPrefix($pdo, $prefix);
                    if ($existingTables !== [] && ($_SESSION['db_confirmed'] ?? '') !== $target) {
                        throw new \RuntimeException('In der Datenbank liegen ' . count($existingTables) . ' Tabellen mit dem Präfix ' . $prefix . ', deren Löschung nicht bestätigt ist. Bitte zurück zu Schritt 2.');
                    }

                    $snapshot = $this->service->snapshotConfig();
                    $configResult = $this->service->createConfigFile([
                        'created_at' => date('Y-m-d H:i:s'),
                        'debug_mode' => $siteConfig['debug_mode'],
                        'db_host' => $dbConfig['db_host'],
                        'db_name' => $dbConfig['db_name'],
                        'db_user' => $dbConfig['db_user'],
                        'db_pass' => $dbConfig['db_pass'],
                        'db_prefix' => $prefix,
                        'auth_key' => $this->service->generateSecurityKey(),
                        'secure_auth_key' => $this->service->generateSecurityKey(),
                        'nonce_key' => $this->service->generateSecurityKey(),
                        'site_name' => $siteConfig['site_name'],
                        'site_url' => $siteConfig['site_url'],
                        'admin_email' => $siteConfig['admin_email'],
                    ]);
                    if ($configResult !== true) {
                        throw new \RuntimeException((string) $configResult);
                    }

                    // Ab hier sind alle Tabellen mit diesem Präfix eigene; ein zweiter Versuch darf sie wieder löschen.
                    $_SESSION['db_confirmed'] = $target;
                    $cleaned = true;
                    $_SESSION['db_cleaned'] = $this->service->cleanDatabase($pdo, $prefix);
                    $failedTables = array_filter($this->service->createDatabaseTables($pdo, $prefix), static fn (mixed $result): bool => $result !== true);
                    if ($failedTables !== []) {
                        throw new \RuntimeException(count($failedTables) . ' Tabelle(n) konnten nicht angelegt werden. ' . $prefix . array_key_first($failedTables) . ': ' . reset($failedTables));
                    }
                    $adminResult = $this->service->createAdminUser($pdo, $adminUsername, $adminEmail, $adminPassword, $prefix);
                    if ($adminResult !== true) {
                        throw new \RuntimeException((string) $adminResult);
                    }
                    $settingsSaved = $this->service->createDefaultSettings(
                        $pdo,
                        $siteConfig['site_name'],
                        $siteConfig['admin_email'],
                        $prefix,
                        is_array($siteConfig['core_modules'] ?? null) ? $siteConfig['core_modules'] : [],
                        (string) $siteConfig['admin_menu_profile']
                    );
                    if (!$settingsSaved) {
                        throw new \RuntimeException('Die Grundeinstellungen konnten nicht gespeichert werden.');
                    }
                    $this->service->initializeLandingPageData($pdo, $prefix);

                    $this->service->clearSchemaManagerFlagFile();
                    $schemaLock?->release();
                    $this->service->writeInstallerLockFile(['site_url' => $siteConfig['site_url']]);
                    $_SESSION['install_success'] = [
                        'username' => $adminUsername,
                        'site_url' => $siteConfig['site_url'],
                    ];
                    unset($_SESSION['is_reinstall'], $_SESSION['install_retry']);
                    $this->redirect('?step=6');
                } catch (\Throwable $e) {
                    $this->errors[] = ($e instanceof PDOException ? 'Datenbankfehler: ' : '') . $e->getMessage();
                    if ($snapshot !== null) {
                        $this->rollbackInstallation($snapshot, $cleaned);
                    }
                } finally {
                    $schemaLock?->release();
                }
            }
        }

        $this->render('admin', [
            'errors' => $this->errors,
            'defaultEmail' => (string) ($_SESSION['site_config']['admin_email'] ?? ''),
        ]);
    }

    /**
     * 4.4.6: Konfiguration nach einem Fehler in Schritt 5 zurücknehmen, noch unter der Sperre schema. Die bisherige Fassung kommt
     * zurück, solange ihre Installation noch Konten hat; sonst bleibt nur die Sicherungskopie.
     *
     * @param array{files: array<string, string|null>, backups: list<string>} $snapshot
     */
    private function rollbackInstallation(array $snapshot, bool $cleaned): void
    {
        $keepOld = !$cleaned || $this->existingConfig === false || $this->service->installationHasUsers($this->existingConfig);
        if (!$this->service->restoreConfigSnapshot($snapshot, $keepOld)) {
            $this->errors[] = 'Die Konfiguration ließ sich nicht zurücksetzen. Bitte config/app.php per SFTP entfernen und erneut beginnen.';
        }
        if ($keepOld) {
            $this->errors[] = 'Nach dem Beheben der Ursache kann dieser Schritt wiederholt werden.';

            return;
        }
        $_SESSION['install_retry'] = true;
        $this->errors[] = 'Die bisherigen Tabellen sind bereits gelöscht. Nach dem Beheben der Ursache diesen Schritt in diesem Browser wiederholen. Die vorige Konfiguration liegt als config/app.backup-*.php auf dem Server.';
    }

    /** Kennung der Datenbank samt Präfix, an die eine Lösch-Bestätigung gebunden ist. */
    private static function databaseTarget(array $config): string
    {
        return hash('sha256', implode("\0", [strtolower((string) ($config['db_host'] ?? '')), (string) ($config['db_name'] ?? ''), strtolower((string) ($config['db_prefix'] ?? ''))]));
    }

    private function renderSuccess(): void
    {
        if (!isset($_SESSION['install_success'])) {
            $this->redirect('?step=1');
        }

        $success = $_SESSION['install_success'];
        $this->expireInstallerSessionCookies((string) ($success['site_url'] ?? ''));
        $_SESSION = [];
        session_destroy();

        $this->render('success', ['success' => $success]);
    }

    private function expireInstallerSessionCookies(string $siteUrl): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
            || in_array(strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')), ['https', 'wss'], true)
            || in_array(strtolower((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')), ['on', '1', 'true'], true)
            || in_array(strtolower((string) ($_SERVER['HTTP_FRONT_END_HTTPS'] ?? '')), ['on', '1'], true);

        $baseOptions = [
            'expires' => time() - 42000,
            'path' => '/',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Strict',
        ];

        setcookie(session_name(), '', $baseOptions);
        setcookie('cms_device', '', $baseOptions);

        foreach ($this->resolveSessionCookieCleanupDomains($siteUrl) as $domain) {
            $domainOptions = $baseOptions;
            $domainOptions['domain'] = $domain;
            setcookie(session_name(), '', $domainOptions);
            setcookie('cms_device', '', $domainOptions);
        }

        unset($_COOKIE[session_name()], $_COOKIE['cms_device']);
    }

    /**
     * @return list<string>
     */
    private function resolveSessionCookieCleanupDomains(string $siteUrl): array
    {
        $hosts = [
            (string) ($_SERVER['HTTP_HOST'] ?? ''),
            (string) (parse_url($siteUrl, PHP_URL_HOST) ?? ''),
        ];
        $domains = [];

        foreach ($hosts as $host) {
            $host = strtolower(trim($host));
            if ($host === '') {
                continue;
            }

            if (str_contains($host, ':')) {
                $host = explode(':', $host, 2)[0];
            }

            $host = preg_replace('/^www\./i', '', $host) ?? '';
            if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) {
                continue;
            }

            $domains[] = $host;
        }

        return array_values(array_unique($domains));
    }

    /**
     * NEW-UM-03 (4.3.4): Betriebssperre `schema` für Schritt 5 (Konfiguration, Tabellen, Admin). JobLock = gehalten,
     * false = belegt (zweite Installation läuft), null = Sperrdatei nicht anlegbar (Installation ohne Sperre wie bis 4.3.3,
     * Warnung im PHP-Fehlerprotokoll). Sperrverzeichnis `cache/locks/`: Der Installer lädt config/app.php nicht, eine dort
     * bei einer Neuinstallation über eine bestehende Installation gesetzte `CMS_LOCK_PATH` gilt hier also nicht.
     */
    private function acquireInstallSchemaLock(): \CMS\Ops\JobLock|false|null
    {
        foreach (['JobLockException', 'OpsContext', 'JobLock'] as $class) {
            if (!class_exists('CMS\\Ops\\' . $class, false)) {
                $file = ABSPATH . 'core/Ops/' . $class . '.php';
                if (!is_file($file)) {
                    error_log('[365CMS Installer] Sperre schema nicht verfügbar (' . $class . '.php fehlt), Installation ohne Sperre.');

                    return null;
                }
                require_once $file;
            }
        }
        try {
            $lock = \CMS\Ops\JobLock::acquire('schema', 1800, 'installer');
        } catch (\Throwable $e) {
            error_log('[365CMS Installer] Sperre schema nicht anlegbar (' . $e->getMessage() . '), Installation ohne Sperre.');

            return null;
        }

        return $lock ?? false;
    }

    private function render(string $view, array $data): never
    {
        $viewPath = ABSPATH . 'install/views/' . $view . '.php';
        if (!is_file($viewPath)) {
            throw new \RuntimeException('Installer-View nicht gefunden: ' . $view);
        }

        $data['csrfToken'] = $this->getCsrfToken();
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        extract($data, EXTR_SKIP);
        require $viewPath;
        exit;
    }

    private function redirect(string $location): never
    {
        if (!in_array($location, self::ALLOWED_REDIRECTS, true)) {
            $location = '?step=1';
        }

        header('Location: ' . $location);
        exit;
    }

    private function getCsrfToken(): string
    {
        if (empty($_SESSION['installer_csrf_token']) || !is_string($_SESSION['installer_csrf_token'])) {
            $_SESSION['installer_csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['installer_csrf_token'];
    }

    private function verifyCsrfToken(string $token): bool
    {
        return isset($_SESSION['installer_csrf_token'])
            && is_string($_SESSION['installer_csrf_token'])
            && hash_equals($_SESSION['installer_csrf_token'], $token);
    }

    private function normalizeSiteUrl(string $url): string
    {
        $normalized = rtrim(trim($url), '/');
        if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_URL) === false) {
            return '';
        }

        $scheme = strtolower((string) parse_url($normalized, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return '';
        }

        return $normalized;
    }
}
