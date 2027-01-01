<?php
declare(strict_types=1);

/**
 * Updates-Modul – CMS-, Plugin- und Theme-Updates
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\Database;
use CMS\DatabaseUpdateRunner;
use CMS\Http\BulkAction;
use CMS\Logger;
use CMS\Ops\Preflight;
use CMS\Services\Update\OwnFileKeeper;
use CMS\Services\UpdateService;

class UpdatesModule
{
    private UpdateService $service;
    private ?array $coreData = null;
    private ?array $pluginData = null;
    private ?array $themeData = null;
    private ?array $historyData = null;
    private ?array $requirementsData = null;
    private ?array $preflightData = null;
    private ?array $databaseStatusData = null;

    public function __construct()
    {
        $this->service = UpdateService::getInstance();
    }

    /**
     * Alle Update-Informationen laden
     */
    public function getData(): array
    {
        $core    = $this->getCoreData();
        $plugins = $this->getPluginData();
        $theme   = $this->getThemeData();
        $databaseStatus = $this->getDatabaseStatus();

        return [
            'core'     => $core,
            'plugins'  => $plugins,
            'theme'    => $theme,
            'history'  => $this->getHistoryData(),
            'requirements' => $this->getRequirementsData(),
            'preflight' => $this->getPreflightData(),
            'database_status' => $databaseStatus,
            'own_entries' => UpdateService::findOwnRootEntries(),
            'own_folders' => OwnFileKeeper::folders((string) ABSPATH),
            'has_updates'  => ($core['update_available'] ?? false)
                || !empty(array_filter($plugins, fn($p) => !empty($p['new_version'])))
                || ($theme['update_available'] ?? false)
                || !empty($databaseStatus['schema_update_required'])
                || !empty($databaseStatus['version_update_required'])
                || !empty($databaseStatus['downgrade_detected']),
        ];
    }

    /**
     * Alle Update-Checks durchführen
     */
    public function checkAllUpdates(): array
    {
        $this->refreshUpdateSnapshot();

        return $this->exportUpdateSnapshot();
    }

    public function hydrateUpdateSnapshot(array $snapshot): void
    {
        if (isset($snapshot['core']) && is_array($snapshot['core'])) {
            $this->coreData = $snapshot['core'];
        }

        if (isset($snapshot['plugins']) && is_array($snapshot['plugins'])) {
            $this->pluginData = $snapshot['plugins'];
        }

        if (isset($snapshot['theme']) && is_array($snapshot['theme'])) {
            $this->themeData = $snapshot['theme'];
        }
    }

    public function exportUpdateSnapshot(): array
    {
        return [
            'core' => $this->getCoreData(),
            'plugins' => $this->getPluginData(),
            'theme' => $this->getThemeData(),
        ];
    }

    /**
     * Core-Update installieren
     */
    public function installCoreUpdate(): array
    {
        try {
            $check = $this->getCoreData();
            if (empty($check['update_available'])) {
                return ['success' => false, 'error' => 'Kein Core-Update verfügbar.'];
            }

            if (empty($check['install_supported'])) {
                return ['success' => false, 'error' => (string) ($check['manual_reason'] ?? 'Für dieses Core-Update fehlt eine gültige SHA-256-Prüfsumme.')];
            }

            $preflightError = $this->getPreflightBlockMessage('core');
            if ($preflightError !== null) {
                return ['success' => false, 'error' => $preflightError];
            }

            $downloadUrl = $check['download_url'] ?? '';
            $sha256      = $check['sha256'] ?? '';
            $version     = $check['latest_version'] ?? '';

            if (empty($downloadUrl)) {
                return ['success' => false, 'error' => 'Download-URL nicht verfügbar.'];
            }

            $result = $this->service->downloadAndInstallUpdate(
                $downloadUrl,
                $sha256,
                ABSPATH,
                'core',
                '365CMS',
                $version,
                array_values(array_filter((array) ($check['signatures'] ?? []), 'is_array'))
            );

            if (!empty($result['success'])) {
                $result['message'] = (string) ($result['message'] ?? 'Core-Update erfolgreich installiert.')
                    . ' Bitte die Seite neu laden und anschließend den Datenbankschema-Status prüfen.';
            }

            return $result;
        } catch (\Throwable $e) {
            return $this->failResult(
                'updates.core.install_failed',
                'Core-Update konnte nicht installiert werden.',
                $e,
                ['component' => 'core']
            );
        }
    }

    /** @return array<string, mixed> */
    public function runDatabaseUpdate(): array
    {
        try {
            $result = (new DatabaseUpdateRunner(Database::instance()))->run();
            $this->databaseStatusData = is_array($result['after'] ?? null) ? $result['after'] : null;

            return $result;
        } catch (\Throwable $e) {
            return $this->failResult(
                'updates.database.run_failed',
                'Datenbankschema-Update konnte nicht ausgeführt werden.',
                $e,
                ['component' => 'database']
            );
        }
    }

    /**
     * Plugin-Update installieren
     */
    public function installPluginUpdate(string $slug): array
    {
        $slug = $this->normalizePluginSlug($slug);

        if (empty($slug)) {
            return ['success' => false, 'error' => 'Kein Plugin angegeben.'];
        }

        try {
            $plugins = $this->getPluginData();
            if (!isset($plugins[$slug]) || empty($plugins[$slug]['new_version'])) {
                return ['success' => false, 'error' => 'Kein Update für dieses Plugin verfügbar.'];
            }

            $preflightError = $this->getPreflightBlockMessage('plugin', $slug);
            if ($preflightError !== null) {
                return ['success' => false, 'error' => $preflightError];
            }

            $plugin = $plugins[$slug];
            if (empty($plugin['install_supported'])) {
                return ['success' => false, 'error' => 'Für dieses Plugin ist nur ein manueller Update-Prozess verfügbar.'];
            }

            $downloadUrl = $plugin['download_url'] ?? '';
            $sha256      = $plugin['sha256'] ?? '';

            if (empty($downloadUrl)) {
                return ['success' => false, 'error' => 'Download-URL nicht verfügbar.'];
            }

            $pluginDir = defined('PLUGIN_PATH') ? PLUGIN_PATH : ABSPATH . 'plugins/';

            return $this->service->downloadAndInstallUpdate(
                $downloadUrl,
                $sha256,
                $pluginDir . $slug . '/',
                'plugin',
                $slug,
                $plugin['new_version']
            );
        } catch (\Throwable $e) {
            return $this->failResult(
                'updates.plugin.install_failed',
                'Plugin-Update konnte nicht installiert werden.',
                $e,
                ['component' => 'plugin', 'slug' => $slug]
            );
        }
    }

    /** 4.5.1: Mehrfachauswahl der Plugin-Updates. */
    public static function pluginBulk(): BulkAction
    {
        return new BulkAction('updatesPluginsBulk', [
            'install' => [
                'label' => 'Aktualisieren', 'done' => ['Ein Plugin aktualisiert.', '%d Plugins aktualisiert.'], 'max' => 10, 'seconds' => 30.0,
                'question' => ['Ein Plugin aktualisieren?', '%d Plugins aktualisieren?'],
                'warning' => 'Die Updates laufen nacheinander. Lass die Seite offen, bis die Meldung erscheint. Für alle Fälle sollte ein Backup bereitliegen.',
            ],
        ], BulkAction::SLUGS);
    }

    /**
     * Plugins streng nacheinander über installPluginUpdate(): dieselbe Vorabprüfung, Sperre, Sicherung und dasselbe Protokoll.
     *
     * @param array<string, mixed> $post
     */
    public function bulkPluginUpdates(array $post): array
    {
        $plugin = fn (string $slug): array => is_array($this->getPluginData()[$slug] ?? null) ? $this->getPluginData()[$slug] : [];

        return self::pluginBulk()->handle($post, function (string $slug, string $action): array {
            // Das vorige Update hat Platz belegt; die Vorabprüfung gilt deshalb für jedes neu.
            $this->preflightData = null;

            return $this->installPluginUpdate($slug);
        }, [
            'name' => static fn (string $slug): string => (string) ($plugin($slug)['name'] ?? ''),
            'preview' => fn (array $slugs): array => [
                'columns' => ['Plugin', 'Installiert', 'Neu'],
                'rows' => array_map(fn (string $slug): array => [
                    'id' => $slug,
                    'cells' => [(string) ($plugin($slug)['name'] ?? $slug), (string) ($plugin($slug)['current_version'] ?? '–'), (string) ($plugin($slug)['new_version'] ?? '–')],
                    'skip' => $this->pluginUpdateLock($slug, $plugin($slug)),
                ], $slugs),
            ],
        ]);
    }

    /**
     * Warum sich ein Plugin hier nicht aktualisieren lässt.
     *
     * @param array<string, mixed> $plugin Zeile aus der Updateprüfung
     */
    public function pluginUpdateLock(string $slug, array $plugin): string
    {
        return match (true) {
            empty($plugin['new_version']) => 'Kein Update für dieses Plugin verfügbar.',
            empty($plugin['install_supported']) => 'Für dieses Plugin ist nur ein manueller Update-Prozess verfügbar.',
            default => (string) $this->getPreflightBlockMessage('plugin', $slug),
        };
    }

    /**
     * Theme-Update installieren
     */
    public function installThemeUpdate(): array
    {
        try {
            $theme = $this->getThemeData();
            if (empty($theme['update_available'])) {
                return ['success' => false, 'error' => 'Kein Theme-Update verfügbar.'];
            }

            $preflightError = $this->getPreflightBlockMessage('theme');
            if ($preflightError !== null) {
                return ['success' => false, 'error' => $preflightError];
            }

            if (empty($theme['install_supported'])) {
                return ['success' => false, 'error' => 'Für dieses Theme ist nur ein manueller Update-Prozess verfügbar.'];
            }

            $downloadUrl = (string) ($theme['download_url'] ?? '');
            $sha256 = (string) ($theme['sha256'] ?? '');
            $slug = $this->normalizeThemeSlug((string) ($theme['slug'] ?? ''));
            $version = (string) ($theme['latest_version'] ?? '');

            if ($slug === '') {
                return ['success' => false, 'error' => 'Aktives Theme konnte nicht bestimmt werden.'];
            }

            if ($downloadUrl === '') {
                return ['success' => false, 'error' => 'Download-URL nicht verfügbar.'];
            }

            $themeDir = defined('THEME_PATH') ? THEME_PATH : ABSPATH . 'themes/';

            return $this->service->downloadAndInstallUpdate(
                $downloadUrl,
                $sha256,
                rtrim((string) $themeDir, '/\\') . DIRECTORY_SEPARATOR . $slug . DIRECTORY_SEPARATOR,
                'theme',
                $slug,
                $version
            );
        } catch (\Throwable $e) {
            return $this->failResult(
                'updates.theme.install_failed',
                'Theme-Update konnte nicht installiert werden.',
                $e,
                ['component' => 'theme']
            );
        }
    }

    private function getCoreSafe(): array
    {
        try {
            return $this->service->checkCoreUpdates();
        } catch (\Throwable $e) {
            $this->logFailure('updates.core.check_failed', 'Core-Update-Prüfung fehlgeschlagen.', $e);

            return [
                'current_version' => defined('CMS_VERSION') ? CMS_VERSION : '?.?.?',
                'update_available' => false,
                'error' => 'Core-Update-Prüfung derzeit nicht verfügbar.',
            ];
        }
    }

    private function getCoreData(): array
    {
        return $this->coreData ??= $this->getCoreSafe();
    }

    private function getPluginsSafe(): array
    {
        try {
            return $this->service->checkPluginUpdates();
        } catch (\Throwable $e) {
            $this->logFailure('updates.plugins.check_failed', 'Plugin-Update-Prüfung fehlgeschlagen.', $e);
            return [];
        }
    }

    private function getPluginData(): array
    {
        return $this->pluginData ??= $this->getPluginsSafe();
    }

    private function getThemeSafe(): array
    {
        try {
            return $this->service->checkThemeUpdates();
        } catch (\Throwable $e) {
            $this->logFailure('updates.theme.check_failed', 'Theme-Update-Prüfung fehlgeschlagen.', $e);

            return ['update_available' => false, 'error' => 'Theme-Update-Prüfung derzeit nicht verfügbar.'];
        }
    }

    private function getThemeData(): array
    {
        return $this->themeData ??= $this->getThemeSafe();
    }

    private function getHistorySafe(): array
    {
        try {
            return $this->service->getUpdateHistory(10);
        } catch (\Throwable $e) {
            $this->logFailure('updates.history.load_failed', 'Update-Historie konnte nicht geladen werden.', $e);
            return [];
        }
    }

    private function getHistoryData(): array
    {
        return $this->historyData ??= $this->getHistorySafe();
    }

    private function getRequirementsSafe(): array
    {
        try {
            return $this->service->getSystemRequirements();
        } catch (\Throwable $e) {
            $this->logFailure('updates.requirements.load_failed', 'Systemanforderungen konnten nicht geladen werden.', $e);
            return [];
        }
    }

    private function getRequirementsData(): array
    {
        return $this->requirementsData ??= $this->getRequirementsSafe();
    }

    private function getPreflightData(): array
    {
        if ($this->preflightData !== null) {
            return $this->preflightData;
        }

        // 4.3.0 (W1.3): Die Prüfungen liegen in CMS\Ops\Preflight, damit Admin-Seite und Konsole dasselbe Ergebnis zeigen.
        $global = Preflight::run('update');
        $blockingMessages = $global->blockingMessages();

        $pluginPreflight = [];
        foreach ($this->getPluginData() as $slug => $plugin) {
            $pluginPreflight[$slug] = Preflight::component('plugin', (array) $plugin, $blockingMessages);
        }

        return $this->preflightData = [
            'global' => $global->toArray(),
            'core' => Preflight::component('core', $this->getCoreData(), $blockingMessages),
            'theme' => Preflight::component('theme', $this->getThemeData(), $blockingMessages),
            'plugins' => $pluginPreflight,
        ];
    }

    /** @return array<string, mixed> */
    private function getDatabaseStatus(): array
    {
        if ($this->databaseStatusData !== null) {
            return $this->databaseStatusData;
        }

        try {
            return $this->databaseStatusData = (new DatabaseUpdateRunner(Database::instance()))->getStatus();
        } catch (\Throwable $e) {
            $this->logFailure('updates.database.status_failed', 'Datenbankschema-Status konnte nicht geladen werden.', $e);

            return $this->databaseStatusData = [
                'installed_version' => '',
                'target_version' => defined('CMS_VERSION') ? CMS_VERSION : '?.?.?',
                'installed_schema_version' => '',
                'target_schema_version' => '',
                'version_update_required' => false,
                'schema_update_required' => false,
                'downgrade_detected' => false,
                'error' => 'Datenbankschema-Status konnte nicht geladen werden.',
            ];
        }
    }

    private function getPreflightBlockMessage(string $component, ?string $slug = null): ?string
    {
        $preflight = $this->getPreflightData();

        $entry = match ($component) {
            'core' => is_array($preflight['core'] ?? null) ? $preflight['core'] : [],
            'theme' => is_array($preflight['theme'] ?? null) ? $preflight['theme'] : [],
            'plugin' => ($slug !== null && is_array($preflight['plugins'][$slug] ?? null)) ? $preflight['plugins'][$slug] : [],
            default => [],
        };

        if (!empty($entry['ready'])) {
            return null;
        }

        $messages = array_values(array_filter((array) ($entry['blocking_messages'] ?? []), static fn ($message): bool => is_string($message) && trim($message) !== ''));

        if ($messages === []) {
            return 'Die Update-Vorabprüfung blockiert diese Installation. Bitte die Systemhinweise prüfen.';
        }

        return 'Die Update-Vorabprüfung blockiert diese Installation: ' . implode(' | ', $messages);
    }

    private function refreshUpdateSnapshot(): void
    {
        $this->coreData = $this->getCoreSafe();
        $this->pluginData = $this->getPluginsSafe();
        $this->themeData = $this->getThemeSafe();
        $this->preflightData = null;
    }

    private function normalizePluginSlug(string $slug): string
    {
        return (string) preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($slug)));
    }

    private function normalizeThemeSlug(string $slug): string
    {
        return (string) preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($slug)));
    }

    private function failResult(string $action, string $message, ?\Throwable $exception = null, array $context = []): array
    {
        $this->logFailure($action, $message, $exception, $context);

        return ['success' => false, 'error' => $message . ' Bitte Logs prüfen.'];
    }

    private function logFailure(string $action, string $message, ?\Throwable $exception = null, array $context = []): void
    {
        if ($exception !== null) {
            $context['exception'] = $exception->getMessage();
        }

        Logger::instance()->withChannel('admin.updates')->error($message, $context);
        AuditLogger::instance()->log(
            AuditLogger::CAT_SYSTEM,
            $action,
            $message,
            'updates',
            null,
            $context,
            'error'
        );
    }
}
