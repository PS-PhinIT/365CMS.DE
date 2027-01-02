<?php
/**
 * Plugin Manager
 *
 * Handles plugin loading and management
 *
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS;

if (!defined('ABSPATH')) {
    exit;
}

class PluginManager
{
    private const PROTECTED_PLUGINS = ['cms-importer'];
    private const PLUGIN_SLUG_ALIASES = [
        'cms-companies' => 'cms-365netcompanies',
        'cms-events' => 'cms-365neteventsandspeaker',
        'cms-365netevents' => 'cms-365neteventsandspeaker',
        'cms-experts' => 'cms-365netexperts',
        'cms-speakers' => 'cms-365netspeakers',
        'cms-365netbooking' => 'cms-booking',
        'cms-365netcontact' => 'cms-contact',
        'cms-365netdownloads' => 'cms-downloads',
        'cms-365netfeed' => 'cms-feed',
        'cms-365netforum' => 'cms-forum',
        'cms-365netjobprofile-generator' => 'cms-jobprofile-generator',
        'cms-365netknowledgebase' => 'cms-knowledgebase',
        'cms-365netmarketplace' => 'cms-marketplace',
        'cms-365netnewsletter' => 'cms-newsletter',
        'cms-365netprojects' => 'cms-projects',
        'cms-365netpromos' => 'cms-promos',
        'cms-365netm365adminsites' => 'cms-m365adminsites',
        'cms-365netm365azure' => 'cms-m365azure',
        'cms-365netm365copilot' => 'cms-m365copilot',
        'cms-365netm365landing' => 'cms-m365landing',
        'cms-365netm365linkcollection' => 'cms-m365linkcollection',
        'cms-365netm365matrices' => 'cms-m365matrices',
        'cms-365netm365messagecenter' => 'cms-m365messagecenter',
        'cms-365netm365price-tracker' => 'cms-m365price-tracker',
        'cms-365netm365tools' => 'cms-m365tools',
        'cms-365netimporter' => 'cms-importer',
    ];

    private static ?self $instance = null;
    private array $plugins = [];
    private array $activePlugins = [];
    /** 4.4.3: abgesicherter Modus; die Liste der aktiven Plugins bleibt bekannt, geladen ist keines. */
    private bool $suspended = false;

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Prüft ob ein Plugin aktiv ist. Pausierte Plugins und der abgesicherte Modus zählen als nicht aktiv (4.4.3).
     *
     * @param string $slug Plugin-Slug (z. B. 'cms-companies')
     */
    public function isPluginActive(string $slug): bool
    {
        $slug = $this->canonicalPluginSlug($slug);
        return !$this->suspended && in_array($slug, $this->activePlugins, true) && !isset(PluginGuard::paused()[$slug]);
    }

    public function isProtectedPlugin(string $slug): bool
    {
        $slug = strtolower(trim($slug));

        return in_array($slug, self::PROTECTED_PLUGINS, true);
    }

    /**
     * Load all active plugins (C-07)
     */
    public function loadPlugins(): void
    {
        // 4.3 (W2.0): `php cli.php … --no-plugins` lädt keine Plugins, etwa wenn ein Plugin den Start verhindert.
        if (PHP_SAPI === 'cli' && defined('CMS_CLI_NO_PLUGINS') && CMS_CLI_NO_PLUGINS) {
            $this->activePlugins = [];

            return;
        }

        PluginGuard::watch();
        $this->activePlugins = $this->getActivePlugins();
        // 4.4.3 (V50-56): Notseite und abgesicherter Modus laden kein Plugin.
        if (Services\Security\EmergencyAccessService::pluginsSuspended()) {
            $this->suspended = true;
            Hooks::doAction('plugins_loaded');

            return;
        }
        $pausedPlugins = PluginGuard::paused();

        // In den Core integrierte Plugins (cms-feed, cms-downloads, cms-contact) nie mehr laden.
        $integratedPlugins = Services\IntegratedPluginService::getInstance();
        [$this->activePlugins, $retiredPlugins] = $integratedPlugins->filterActivePlugins($this->activePlugins);
        if ($retiredPlugins !== [] && !Http\ReadOnlyMode::active()) {
            $this->saveActivePlugins();
            $integratedPlugins->markRetired($retiredPlugins);
        }

        $availableBootstrapFiles = $this->getPluginBootstrapMap();
        $disabledPlugins = array_values(array_diff($this->activePlugins, array_keys($availableBootstrapFiles)));

        foreach ($disabledPlugins as $pluginSlug) {
            $context = [
                'plugin' => $pluginSlug,
                'expected_file' => (string) PLUGIN_PATH . $pluginSlug . '/' . $pluginSlug . '.php',
                'plugin_path' => defined('PLUGIN_PATH') ? (string) PLUGIN_PATH : null,
            ];
            Logger::instance()->withChannel('plugins')->critical('Active plugin file is missing and will be disabled.', $context);
            if (class_exists(AuditLogger::class)) {
                AuditLogger::instance()->log(
                    'plugin',
                    'plugin.missing_file',
                    sprintf('Aktives Plugin "%s" fehlt im Laufzeitordner und wurde automatisch deaktiviert.', $pluginSlug),
                    'plugin',
                    null,
                    $context,
                    'critical'
                );
            }
        }

        foreach ($availableBootstrapFiles as $pluginSlug => $pluginFile) {
            if (!in_array($pluginSlug, $this->activePlugins, true) || isset($pausedPlugins[$pluginSlug])) {
                continue;
            }

            PluginGuard::loading($pluginSlug);
            try {
                require_once $pluginFile;
                Hooks::doAction('plugin_loaded', $pluginSlug);
            } catch (\Throwable $e) {
                // Seit 4.4.3 pausiert statt deaktiviert: Es bleibt eingeschaltet, Grund und Fortsetzen stehen unter Plugins.
                $fault = PluginGuard::reportThrowable($e);
                if (!empty($fault['paused'])) {
                    Services\FeatureHooks\AlertHooks::resolvePlugin($pluginSlug, Services\FeatureHooks\AlertHooks::PLUGIN_PAUSED);
                }
            } finally {
                PluginGuard::loaded();
            }
        }

        if ($disabledPlugins !== [] && !Http\ReadOnlyMode::active()) {
            $this->activePlugins = array_values(array_diff($this->activePlugins, $disabledPlugins));
            $this->saveActivePlugins();
            PluginGuard::forgetSitemaps();
            // Audit 4.3 ALERT-05: Ein automatisch deaktiviertes Plugin meldet nichts mehr; seine offenen Alarme entwarnen.
            // Direkt statt über `plugin_deactivated`: AlertHooks hängt sich erst nach dem Laden der Plugins an (Bootstrap).
            foreach ($disabledPlugins as $pluginSlug) {
                Services\FeatureHooks\AlertHooks::resolvePlugin($pluginSlug, Services\FeatureHooks\AlertHooks::PLUGIN_AUTO_DISABLED);
            }
        }

        Hooks::doAction('plugins_loaded');
    }

    /**
     * Get all available plugins
     */
    public function getAvailablePlugins(): array
    {
        $plugins   = [];
        $pluginDir = PLUGIN_PATH;

        if (!is_dir($pluginDir)) {
            return $plugins;
        }

        $directories = scandir($pluginDir);
        foreach ($directories as $dir) {
            if ($dir === '.' || $dir === '..' || $dir === '.gitkeep') {
                continue;
            }
            $slug = strtolower(trim((string) $dir));
            if (!$this->isValidPluginSlug($slug)) {
                continue;
            }

            $pluginFile = $this->resolvePluginBootstrapFile($slug);
            if ($pluginFile !== '' && file_exists($pluginFile)) {
                $data = $this->getPluginData($pluginFile);
                if ($data) {
                    $data['folder'] = $dir;
                    $data['active'] = in_array($slug, $this->activePlugins, true);
                    $plugins[$slug] = $data;
                }
            }
        }

        return $plugins;
    }

    /**
     * Get plugin data from file headers
     */
    private function getPluginData(string $file): array|false
    {
        $content = file_get_contents($file);
        if (!$content) {
            return false;
        }

        $data    = [];
        $headers = [
            'name'        => 'Plugin Name',
            'description' => 'Description',
            'version'     => 'Version',
            'author'      => 'Author',
            'requires'    => 'Requires',
            'requires_plugins' => 'Requires Plugins',
            'requires_cms' => 'Requires CMS',
        ];

        foreach ($headers as $key => $header) {
            if (preg_match('/' . preg_quote($header, '/') . ':\s*(.+)/i', $content, $matches)) {
                $data[$key] = trim($matches[1]);
            }
        }

        return $data ?: false;
    }

    /**
     * Get active plugins from database
     */
    public function getActivePlugins(): array
    {
        try {
            $activePluginsJson = Services\OptionStore::getInstance()->get('active_plugins');
            $plugins = [];
            if ($activePluginsJson !== null && $activePluginsJson !== '') {
                $plugins = Json::decodeArray($activePluginsJson, []);
            }

            if (!is_array($plugins)) {
                $plugins = [];
            }

            $plugins = array_values(array_unique(array_filter(array_map(
                fn($plugin): string => $this->canonicalPluginSlug((string) $plugin),
                $plugins
            ))));

            return $plugins;
        } catch (\Exception $e) {
            Logger::instance()->withChannel('plugins')->warning('Active plugin list could not be loaded.', [
                'exception' => $e,
            ]);
            return [];
        }
    }

    /**
     * Activate plugin (C-08)
     */
    public function activatePlugin(string $plugin): bool|string
    {
        $plugin = $this->canonicalPluginSlug($plugin);
        if (Services\IntegratedPluginService::isIntegrated($plugin)) {
            return sprintf(
                'Dieses Plugin ist seit 365CMS %s Teil des Cores und kann nicht mehr aktiviert werden.',
                Services\IntegratedPluginService::SINCE_VERSION
            );
        }

        $pluginFile = $this->resolvePluginBootstrapFile($plugin);
        if ($pluginFile === '' || !file_exists($pluginFile)) {
            return 'Plugin-Datei nicht gefunden.';
        }

        if (in_array($plugin, $this->activePlugins)) {
            return 'Plugin ist bereits aktiviert.';
        }

        $depCheck = $this->checkDependencies($plugin);
        if ($depCheck !== true) {
            return $depCheck;
        }

        $scanResult = $this->securityScanPlugin($plugin);
        if ($scanResult !== true) {
            return $scanResult;
        }

        // 4.4.3: erst laden, dann speichern. Bricht die Datei ab, bleibt das Plugin ausgeschaltet.
        $this->activePlugins[] = $plugin;
        try {
            require_once $pluginFile;
        } catch (\Throwable $e) {
            $this->activePlugins = array_values(array_diff($this->activePlugins, [$plugin]));
            Logger::instance()->withChannel('plugins')->error('Plugin could not be loaded during activation.', ['plugin' => $plugin, 'exception' => $e]);

            return 'Das Plugin bricht beim Laden ab und bleibt ausgeschaltet: ' . PluginGuard::cleanMessage($e->getMessage());
        }
        $this->saveActivePlugins();
        PluginGuard::resume($plugin, 'activated');
        $this->runLifecycleCallback($plugin, 'activate');
        Hooks::doAction('plugin_activated', $plugin);
        AuditLogger::instance()->pluginAction('activate', $plugin);

        return true;
    }

    /**
     * Check plugin dependencies (H-18)
     */
    private function checkDependencies(string $plugin): bool|string
    {
        $pluginFile = $this->resolvePluginBootstrapFile($plugin);
        if ($pluginFile === '' || !file_exists($pluginFile)) {
            return true;
        }

        $data       = $this->getPluginData($pluginFile);
        $updateData = $this->getPluginUpdateData($plugin);

        $cmsRequirement = $this->resolveCmsRequirement($data ?: [], $updateData);
        if ($cmsRequirement !== null && defined('CMS_VERSION') && version_compare(CMS_VERSION, $cmsRequirement, '<')) {
            return sprintf(
                'Benötigt 365CMS %s oder höher. Aktuell installiert: %s.',
                $cmsRequirement,
                CMS_VERSION
            );
        }

        if (!$data) {
            return true;
        }

        $required = $this->resolvePluginDependencies($data);
        if ($required === []) {
            return true;
        }

        $missing  = [];

        foreach ($required as $dep) {
            // Ein pausiertes Plugin wird nicht geladen, hilft dem abhängigen also nicht.
            if (!in_array($dep, $this->activePlugins, true) || isset(PluginGuard::paused()[$dep])) {
                $missing[] = $dep;
            }
        }

        if (!empty($missing)) {
            $paused = array_diff($missing, $this->activePlugins) === [];

            return sprintf(
                $paused ? 'Pausierte Abhängigkeit(en): %s. Bitte zuerst fortsetzen.' : 'Fehlende Abhängigkeit(en): %s. Bitte zuerst aktivieren.',
                implode(', ', $missing)
            );
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function getPluginUpdateData(string $plugin): array
    {
        $pluginDir = $this->resolvePluginDirectory($plugin);
        if ($pluginDir === '') {
            return [];
        }

        $updateFile = $pluginDir . DIRECTORY_SEPARATOR . 'update.json';
        if (!file_exists($updateFile)) {
            return [];
        }

        $raw = file_get_contents($updateFile);
        if ($raw === false || $raw === '') {
            return [];
        }

        return Json::decodeArray($raw, []);
    }

    /**
     * @param array<string, mixed> $data
     * @return string[]
     */
    private function resolvePluginDependencies(array $data): array
    {
        $raw = (string) ($data['requires_plugins'] ?? $data['requires'] ?? '');
        if ($raw === '') {
            return [];
        }

        $required = [];
        foreach (array_filter(array_map('trim', explode(',', $raw))) as $token) {
            $slug = $this->normalizeDependencySlug($token);
            if ($slug === '') {
                continue;
            }
            $required[] = $slug;
        }

        return array_values(array_unique($required));
    }

    /**
     * @param array<string, mixed> $headerData
     * @param array<string, mixed> $updateData
     */
    private function resolveCmsRequirement(array $headerData, array $updateData): ?string
    {
        $candidates = [
            (string) ($headerData['requires_cms'] ?? ''),
            (string) ($updateData['requires_cms'] ?? ''),
            (string) ($updateData['min_cms_version'] ?? ''),
        ];

        if (!empty($headerData['requires']) && empty($headerData['requires_plugins']) && $this->looksLikeVersionConstraint((string) $headerData['requires'])) {
            $candidates[] = (string) $headerData['requires'];
        }

        foreach ($candidates as $candidate) {
            $version = $this->extractVersionNumber($candidate);
            if ($version !== null) {
                return $version;
            }
        }

        return null;
    }

    private function normalizeDependencySlug(string $dependency): string
    {
        $dependency = trim($dependency);
        if ($dependency === '' || $this->looksLikeVersionConstraint($dependency)) {
            return '';
        }

        if (preg_match('/^([a-z0-9][a-z0-9_-]*)/i', $dependency, $matches)) {
            return $this->canonicalPluginSlug((string) $matches[1]);
        }

        return '';
    }

    private function looksLikeVersionConstraint(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }

        return preg_match('/^(?:365cms\s*)?(?:[><=~^]+\s*)?v?\d+(?:\.\d+)*(?:\+)?$/i', $value) === 1;
    }

    private function extractVersionNumber(string $value): ?string
    {
        if (preg_match('/\d+(?:\.\d+)+/', $value, $matches) === 1) {
            return $matches[0];
        }

        return null;
    }

    /**
     * Security scan before activation (C-08).
     *
     * Wertet PHP-Tokens aus, siehe findDangerousCall().
     *
     * @return true|string  true = clean, string = error message
     */
    private function securityScanPlugin(string $plugin): bool|string
    {
        $pluginDir = $this->resolvePluginDirectory($plugin);
        if ($pluginDir === '' || !is_dir($pluginDir)) {
            return 'Plugin-Verzeichnis nicht gefunden.';
        }

        return $this->securityScanPluginDirectory($plugin, $pluginDir);
    }

    private function securityScanPluginDirectory(string $plugin, string $pluginDir): bool|string
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($pluginDir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $content = file_get_contents($file->getPathname());
            if ($content === false) {
                continue;
            }

            // 1. Syntax check
            try {
                $tokens = token_get_all($content, TOKEN_PARSE);
            } catch (\ParseError $e) {
                return sprintf(
                    'PHP-Syntaxfehler in %s: %s',
                    str_replace($pluginDir, '', $file->getPathname()),
                    $e->getMessage()
                );
            }

            // 2. Aufrufe gefährlicher Funktionen
            $funcName = self::findDangerousCall($tokens);
            if ($funcName !== null) {
                Logger::instance()->withChannel('plugins')->warning('Plugin activation was blocked because dangerous code was detected.', [
                    'plugin' => $plugin,
                    'function' => $funcName,
                    'file' => str_replace($pluginDir, '', $file->getPathname()),
                ]);
                return sprintf(
                    'Sicherheitswarnung: Plugin enthält potenziell gefährliche Funktion „%s" in %s. Aktivierung abgebrochen.',
                    $funcName,
                    str_replace($pluginDir, '', $file->getPathname())
                );
            }
        }

        return true;
    }

    /**
     * 4.4.6: Sucht in den PHP-Tokens statt im Text. Kommentare, Zeichenketten, eingebettetes JavaScript, Methodenaufrufe und
     * -definitionen sind keine Aufrufe. Ein Hinweis, keine Sicherheitsgrenze: `$f()` bleibt unerkannt.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function findDangerousCall(array $tokens): ?string
    {
        $tokens = array_values(array_filter($tokens, static fn (array|string $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        foreach ($tokens as $i => $token) {
            if ($token === '`') {
                return 'Backtick';
            }
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_EVAL) {
                return 'eval';
            }
            $name = strtolower(ltrim($token[1], '\\'));
            if (!in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) || ($tokens[$i + 1] ?? null) !== '('
                || !in_array($name, ['exec', 'shell_exec', 'system', 'passthru', 'popen', 'proc_open', 'pcntl_exec'], true)) {
                continue;
            }
            $previous = $tokens[$i - 1] ?? null;
            if (is_array($previous) && in_array($previous[0], [T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG], true)
                && is_array($tokens[$i - 2] ?? null) && $tokens[$i - 2][0] === T_FUNCTION) {
                continue; // function &exec()
            }
            if (!is_array($previous) || !in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Reihenfolge für mehrere Plugins auf einmal (4.5.1): Basis-Plugins vor denen, die sie unter „Requires Plugins“ nennen. Zum
     * Deaktivieren, Pausieren und Löschen umdrehen. Genannte Plugins außerhalb der Liste kommen nicht dazu.
     *
     * @param list<string> $plugins
     * @return list<string>
     */
    public function sortByDependencies(array $plugins): array
    {
        $sorted = [];
        $seen = [];
        $add = function (string $slug) use (&$add, &$sorted, &$seen, $plugins): void {
            if (isset($seen[$slug])) {
                return;
            }
            $seen[$slug] = true;
            $file = $this->resolvePluginBootstrapFile($slug);
            $data = $file !== '' && is_file($file) ? $this->getPluginData($file) : false;
            foreach ($data !== false ? $this->resolvePluginDependencies($data) : [] as $dependency) {
                $add($dependency);
            }
            if (in_array($slug, $plugins, true)) {
                $sorted[] = $slug;
            }
        };
        foreach ($plugins as $plugin) {
            $add($plugin);
        }

        return $sorted;
    }

    /**
     * Aktive, nicht pausierte Plugins, die `$plugin` unter „Requires Plugins“ nennen.
     *
     * @return list<string>
     */
    private function activeDependents(string $plugin): array
    {
        $dependents = [];
        foreach ($this->activePlugins as $slug) {
            $file = $slug === $plugin || isset(PluginGuard::paused()[$slug]) ? '' : $this->resolvePluginBootstrapFile($slug);
            $data = $file !== '' && is_file($file) ? $this->getPluginData($file) : false;
            if ($data !== false && in_array($plugin, $this->resolvePluginDependencies($data), true)) {
                $dependents[] = $slug;
            }
        }

        return $dependents;
    }

    /**
     * Deactivate plugin
     */
    public function deactivatePlugin(string $plugin): bool|string
    {
        $plugin = $this->canonicalPluginSlug($plugin);
        if (!in_array($plugin, $this->activePlugins)) {
            return 'Plugin ist nicht aktiviert.';
        }

        // 4.4.6: Ohne das Basis-Plugin bräche das abhängige beim Laden ab, und die Website antwortete mit 500.
        $dependents = $this->activeDependents($plugin);
        if ($dependents !== []) {
            return 'Wird benötigt von: ' . implode(', ', $dependents) . '. Bitte zuerst deaktivieren.';
        }

        $this->activePlugins = array_diff($this->activePlugins, [$plugin]);
        $this->saveActivePlugins();
        PluginGuard::resume($plugin, 'deactivated');
        $this->runLifecycleCallback($plugin, 'deactivate');
        Hooks::doAction('plugin_deactivated', $plugin);
        AuditLogger::instance()->pluginAction('deactivate', $plugin);

        return true;
    }

    /** 4.4.3 (V50-56): Plugin von Hand pausieren; es bleibt eingeschaltet, wird aber nicht mehr geladen. */
    public function pausePlugin(string $plugin): bool|string
    {
        $plugin = $this->canonicalPluginSlug($plugin);
        if (!in_array($plugin, $this->activePlugins, true)) {
            return 'Plugin ist nicht aktiviert.';
        }
        if (isset(PluginGuard::paused()[$plugin])) {
            return 'Plugin ist bereits pausiert.';
        }
        $dependents = $this->activeDependents($plugin);
        if ($dependents !== []) {
            return 'Wird benötigt von: ' . implode(', ', $dependents) . '. Bitte zuerst deaktivieren.';
        }

        return PluginGuard::pause($plugin) ? true : 'Die Pause konnte nicht gespeichert werden.';
    }

    /** 4.4.3 (V50-56): Pause aufheben. Stürzt das Plugin wieder ab, pausiert es der Fehlerschutz erneut. */
    public function resumePlugin(string $plugin): bool|string
    {
        $plugin = $this->canonicalPluginSlug($plugin);
        if (!isset(PluginGuard::paused()[$plugin])) {
            return 'Plugin ist nicht pausiert.';
        }
        $depCheck = $this->checkDependencies($plugin);
        if ($depCheck !== true) {
            return $depCheck;
        }
        $scanResult = $this->securityScanPlugin($plugin);
        if ($scanResult !== true) {
            return $scanResult;
        }

        return PluginGuard::resume($plugin) ? true : 'Die Pause konnte nicht aufgehoben werden.';
    }

    /**
     * Delete plugin
     */
    public function deletePlugin(string $plugin): bool|string
    {
        $plugin = $this->canonicalPluginSlug($plugin);
        if ($this->isProtectedPlugin($plugin)) {
            return 'Das mitgelieferte Kern-Plugin „cms-importer“ kann nicht gelöscht werden.';
        }

        if (in_array($plugin, $this->activePlugins)) {
            return 'Plugin muss zuerst deaktiviert werden.';
        }

        $pluginDir  = $this->resolvePluginDirectory($plugin);
        if ($pluginDir === '' || !is_dir($pluginDir)) {
            return 'Plugin-Verzeichnis nicht gefunden.';
        }

        $pluginFile = $pluginDir . '/' . $plugin . '.php';
        // Plugins, die zuletzt beim Laden abstürzten, nicht noch einmal laden; ihr Aufräumcode entfällt dann.
        if (PluginGuard::failsToLoad($plugin)) {
            AuditLogger::instance()->log(AuditLogger::CAT_PLUGIN, 'plugin.uninstall_skipped', 'Plugin ohne eigenen Aufräumcode gelöscht, weil es beim Laden abstürzt. Seine Daten können in der Datenbank verblieben sein.', 'plugin', null, ['plugin' => $plugin], 'warning');
        } elseif (file_exists($pluginFile)) {
            if (!in_array(realpath($pluginFile), get_included_files(), true)) {
                try {
                    include_once $pluginFile;
                } catch (\Throwable $e) {
                    Logger::instance()->withChannel('plugins')->warning('Plugin uninstall bootstrap could not be loaded.', [
                        'plugin' => $plugin,
                        'plugin_file' => $pluginFile,
                        'exception' => $e,
                    ]);
                }
            }
            $this->runLifecycleCallback($plugin, 'uninstall');
        }

        Hooks::doAction('plugin_before_delete', $plugin);

        if (!$this->deleteDirectory($pluginDir)) {
            return 'Plugin-Verzeichnis konnte nicht gelöscht werden.';
        }

        PluginGuard::forget($plugin);
        Hooks::doAction('plugin_deleted', $plugin);

        return true;
    }

    /**
     * Run plugin lifecycle callback (M-13)
     */
    private function runLifecycleCallback(string $plugin, string $lifecycle): void
    {
        $callbackName = str_replace(['-', ' '], '_', $plugin) . '_' . $lifecycle;

        if (!function_exists($callbackName)) {
            return;
        }

        try {
            $callbackName();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('plugins')->warning('Plugin lifecycle callback failed.', [
                'callback' => $callbackName,
                'plugin' => $plugin,
                'lifecycle' => $lifecycle,
                'exception' => $e,
            ]);
            if (class_exists(AuditLogger::class)) {
                AuditLogger::instance()->log(
                    'plugin', 'plugin.lifecycle_error',
                    sprintf('Lifecycle-Callback "%s" für Plugin "%s" fehlgeschlagen.', $lifecycle, $plugin),
                    'plugin', null,
                    ['plugin' => $plugin, 'lifecycle' => $lifecycle, 'error' => $e->getMessage()],
                    'warning'
                );
            }
        }
    }

    /**
     * Recursively delete directory
     */
    private function deleteDirectory(string $dir): bool
    {
        if (!is_dir($dir)) {
            return false;
        }

        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            if (is_dir($path)) {
                $this->deleteDirectory($path);
            } else {
                unlink($path);
            }
        }

        return rmdir($dir);
    }

    /**
     * Früher: Plugin aus einem hochgeladenen ZIP installieren.
     *
     * Audit 4.2 (06.5, 4.3.4): Der Weg hatte keinen Aufrufer mehr (kein Upload-Formular; der Marketplace installiert über
     * den UpdateService mit SHA-256 und Prüfung nach dem Entpacken) und prüfte gefälschte Größenangaben im Archiv nicht.
     * Die Methode bleibt nur, damit fremder Code keinen Fatal Error auslöst, und lehnt jeden Aufruf ab.
     *
     * @deprecated 4.3.4 Plugins über den Marketplace oder per Dateiablage in `CMS/plugins/<slug>/` installieren.
     */
    public function installPlugin(array $file): bool|string
    {
        Logger::instance()->withChannel('plugins')->warning('PluginManager::installPlugin() (ZIP-Upload) wurde entfernt und lehnt den Aufruf ab.');

        return 'Die Installation per ZIP-Upload wird nicht mehr unterstützt. Bitte den Plugin-Marketplace verwenden oder das Plugin nach CMS/plugins/<slug>/ kopieren.';
    }

    /**
     * Save active plugins to database
     */
    private function saveActivePlugins(): void
    {
        try {
            $db    = Database::instance();
            $value = json_encode(array_values($this->activePlugins));
            $stmt  = $db->prepare(
                "SELECT COUNT(*) as count FROM {$db->getPrefix()}settings WHERE option_name = 'active_plugins'"
            );
            if (!$stmt) {
                return;
            }
            $stmt->execute();
            $result = $stmt->fetch();

            if ($result && $result->count > 0) {
                $db->update('settings', ['option_value' => $value], ['option_name' => 'active_plugins']);
            } else {
                $db->insert('settings', ['option_name' => 'active_plugins', 'option_value' => $value]);
            }
        } catch (\Exception $e) {
            Logger::instance()->withChannel('plugins')->error('Active plugin list could not be saved.', [
                'exception' => $e,
            ]);
        }
    }

    private function isValidPluginSlug(string $plugin): bool
    {
        $plugin = strtolower(trim($plugin));

        // NEW-UM-02 (4.3.4): Arbeitsverzeichnisse des Updaters (365cms_upd_stage_*/365cms_upd_backup_*) sind nie Plugins.
        // Bis 4.3.3 erschien ein nach Abbruch liegen gebliebenes Rollback-Verzeichnis als zweites, aktivierbares Plugin.
        return preg_match('/^[a-z0-9][a-z0-9_-]*$/', $plugin) === 1 && !str_starts_with($plugin, '365cms_upd_');
    }

    private function resolvePluginDirectory(string $plugin): string
    {
        $plugin = $this->canonicalPluginSlug($plugin);
        if (!$this->isValidPluginSlug($plugin)) {
            return '';
        }

        $pluginRoot = realpath((string) PLUGIN_PATH);
        if ($pluginRoot === false || !is_dir($pluginRoot)) {
            return '';
        }

        $normalizedRoot = rtrim($pluginRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        $pluginDir = $pluginRoot . DIRECTORY_SEPARATOR . $plugin;
        $candidates = [$pluginDir];

        if (!is_dir($pluginDir)) {
            $entries = scandir($pluginRoot);
            if (is_array($entries)) {
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }

                    if (strtolower($entry) !== $plugin) {
                        continue;
                    }

                    $candidate = $pluginRoot . DIRECTORY_SEPARATOR . $entry;
                    if (is_dir($candidate)) {
                        $candidates[] = $candidate;
                        break;
                    }
                }
            }
        }

        foreach ($candidates as $candidateDir) {
            $realPluginDir = realpath($candidateDir);
            if ($realPluginDir === false || !is_dir($realPluginDir)) {
                continue;
            }

            if (!str_starts_with($realPluginDir . DIRECTORY_SEPARATOR, $normalizedRoot)) {
                continue;
            }

            return $realPluginDir;
        }

        return '';
    }

    private function resolvePluginBootstrapFile(string $plugin): string
    {
        $plugin = $this->canonicalPluginSlug($plugin);
        if (!$this->isValidPluginSlug($plugin)) {
            return '';
        }

        $pluginDir = $this->resolvePluginDirectory($plugin);
        if ($pluginDir === '') {
            return '';
        }

        $pluginFile = $pluginDir . DIRECTORY_SEPARATOR . $plugin . '.php';
        $pluginRoot = realpath((string) PLUGIN_PATH);
        if ($pluginRoot === false) {
            return '';
        }

        $normalizedRoot = rtrim($pluginRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        // 1) Exakter Treffer <slug>.php
        $realPluginFile = realpath($pluginFile);
        if ($realPluginFile !== false && is_file($realPluginFile) && str_starts_with($realPluginFile, $normalizedRoot)) {
            return $realPluginFile;
        }

        // 2) Case-insensitive Treffer für <slug>.php
        $phpFiles = glob($pluginDir . DIRECTORY_SEPARATOR . '*.php') ?: [];
        foreach ($phpFiles as $candidate) {
            $basename = strtolower((string) basename($candidate));
            if ($basename !== $plugin . '.php') {
                continue;
            }

            $realCandidate = realpath($candidate);
            if ($realCandidate !== false && is_file($realCandidate) && str_starts_with($realCandidate, $normalizedRoot)) {
                return $realCandidate;
            }
        }

        // 3) Header-basierte Erkennung (Plugin Name: ...)
        $headerCandidates = [];
        foreach ($phpFiles as $candidate) {
            if (!is_file($candidate) || !is_readable($candidate)) {
                continue;
            }

            $content = file_get_contents($candidate, false, null, 0, 4096);
            if (!is_string($content) || $content === '') {
                continue;
            }

            if (preg_match('/Plugin\s*Name\s*:/i', $content) === 1) {
                $headerCandidates[] = $candidate;
            }
        }

        if (count($headerCandidates) === 1) {
            $realCandidate = realpath($headerCandidates[0]);
            if ($realCandidate !== false && is_file($realCandidate) && str_starts_with($realCandidate, $normalizedRoot)) {
                return $realCandidate;
            }
        }

        foreach ($headerCandidates as $candidate) {
            $basename = strtolower((string) basename($candidate));
            if (!str_starts_with($basename, $plugin)) {
                continue;
            }

            $realCandidate = realpath($candidate);
            if ($realCandidate !== false && is_file($realCandidate) && str_starts_with($realCandidate, $normalizedRoot)) {
                return $realCandidate;
            }
        }

        // 4) Wenn nur eine PHP-Datei im Root liegt, diese als Bootstrap nutzen
        if (count($phpFiles) === 1) {
            $realCandidate = realpath($phpFiles[0]);
            if ($realCandidate !== false && is_file($realCandidate) && str_starts_with($realCandidate, $normalizedRoot)) {
                return $realCandidate;
            }
        }

        return $pluginFile;
    }

    /**
     * @return array<string, string>
     */
    private function getPluginBootstrapMap(): array
    {
        $pluginRoot = realpath((string) PLUGIN_PATH);
        if ($pluginRoot === false || !is_dir($pluginRoot)) {
            return [];
        }

        $map = [];
        $entries = scandir($pluginRoot);
        if (!is_array($entries)) {
            return [];
        }

        foreach ($entries as $entry) {
            $slug = strtolower(trim((string) $entry));
            if ($slug === '.' || $slug === '..' || $slug === '.gitkeep' || !$this->isValidPluginSlug($slug)) {
                continue;
            }

            $bootstrap = $this->resolvePluginBootstrapFile($slug);
            if ($bootstrap !== '' && is_file($bootstrap)) {
                $map[$slug] = $bootstrap;
            }
        }

        return $map;
    }

    private function canonicalPluginSlug(string $plugin): string
    {
        $plugin = strtolower(trim($plugin));
        if ($plugin === '') {
            return '';
        }

        return self::PLUGIN_SLUG_ALIASES[$plugin] ?? $plugin;
    }
}