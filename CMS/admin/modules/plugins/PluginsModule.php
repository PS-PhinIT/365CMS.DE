<?php
declare(strict_types=1);

/**
 * PluginsModule – Installierte Plugins verwalten
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\Http\BulkAction;
use CMS\Logger;

class PluginsModule
{
    private readonly \CMS\Database $db;
    private readonly string $prefix;
    private readonly Logger $logger;
    /** @var array<string, bool>|null */
    private ?array $activePluginsLookup = null;

    public function __construct()
    {
        $this->db     = \CMS\Database::instance();
        $this->prefix = $this->db->getPrefix();
        $this->logger = Logger::instance()->withChannel('admin.plugins');
    }

    public function getData(): array
    {
        $pluginsDir = $this->getPluginsDirectory();
        $plugins    = [];
        $active     = 0;
        $inactive   = 0;
        $activePluginsLookup = $this->getActivePluginsLookup();
        $paused = \CMS\PluginGuard::paused();
        $incidents = [];
        foreach (\CMS\PluginGuard::incidents() as $incident) {
            $incidents[(string) ($incident['slug'] ?? '')] ??= $incident;
        }

        if (is_dir($pluginsDir)) {
            foreach (new \DirectoryIterator($pluginsDir) as $item) {
                if ($item->isDot() || !$item->isDir()) continue;
                $directoryName = $item->getFilename();
                $slug = $this->normalizePluginSlug($directoryName);
                if ($slug === '') {
                    continue;
                }

                $mainFile = $this->resolvePluginMainFile($slug, $item->getPathname(), $directoryName);
                $info    = $this->parsePluginHeader($mainFile);

                if (empty($info['name'])) {
                    $info['name'] = $slug;
                }
                $info['slug']   = $slug;
                $info['path']   = $item->getPathname();
                $info['active'] = isset($activePluginsLookup[$slug]);
                $info['protected'] = $this->isProtectedPlugin($slug);
                $info['paused'] = $info['active'] ? ($paused[$slug] ?? null) : null;
                $info['incident'] = $incidents[$slug] ?? null;

                // update.json lesen
                $updateFile = $item->getPathname() . DIRECTORY_SEPARATOR . 'update.json';
                if (file_exists($updateFile)) {
                    $upd = \CMS\Json::decodeArray(file_get_contents($updateFile), []);
                    $info['version']     = $upd['version'] ?? $info['version'] ?? '-';
                    $info['last_update'] = $upd['date'] ?? '';
                }

                $plugins[] = $info;
                if ($info['active']) $active++; else $inactive++;
            }
        }

        usort($plugins, fn($a, $b) => strcasecmp($a['name'], $b['name']));

        return [
            'plugins' => $plugins,
            'bulk' => self::bulkAction(),
            'stats'   => [
                'total'    => count($plugins),
                'active'   => $active,
                'inactive' => $inactive,
                'paused'   => count(array_filter($plugins, static fn (array $plugin): bool => $plugin['paused'] !== null)),
            ],
        ];
    }

    public function activatePlugin(string $slug): array
    {
        $slug = $this->normalizePluginSlug($slug);
        if ($slug === '') return ['success' => false, 'error' => 'Ungültiger Plugin-Slug.'];

        if (class_exists('\CMS\PluginManager')) {
            try {
                $result = \CMS\PluginManager::instance()->activatePlugin($slug);
                if ($result !== true) {
                    return ['success' => false, 'error' => is_string($result) ? $result : 'Aktivierung fehlgeschlagen.'];
                }
                $this->resetActivePluginsLookup();
                return ['success' => true, 'message' => "Plugin \"{$slug}\" aktiviert."];
            } catch (\Throwable $e) {
                $this->logger->error('Plugin-Aktivierung fehlgeschlagen.', [
                    'slug' => $slug,
                    'exception' => $e,
                ]);

                return ['success' => false, 'error' => 'Plugin konnte nicht aktiviert werden.'];
            }
        }

        $mainFile = $this->resolvePluginMainFile($slug);
        if (!is_file($mainFile)) {
            return ['success' => false, 'error' => 'Plugin-Hauptdatei wurde nicht gefunden.'];
        }

        $list = array_keys($this->getActivePluginsLookup());
        if (!isset($this->getActivePluginsLookup()[$slug])) {
            $list[] = $slug;
        }
        $this->persistActivePlugins($list);
        AuditLogger::instance()->pluginAction('activate', $slug);
        return ['success' => true, 'message' => "Plugin \"{$slug}\" aktiviert."];
    }

    public function deactivatePlugin(string $slug): array
    {
        $slug = $this->normalizePluginSlug($slug);
        if ($slug === '') return ['success' => false, 'error' => 'Ungültiger Plugin-Slug.'];

        if (class_exists('\CMS\PluginManager')) {
            try {
                $result = \CMS\PluginManager::instance()->deactivatePlugin($slug);
                if ($result !== true) {
                    return ['success' => false, 'error' => is_string($result) ? $result : 'Deaktivierung fehlgeschlagen.'];
                }
                $this->resetActivePluginsLookup();
                return ['success' => true, 'message' => "Plugin \"{$slug}\" deaktiviert."];
            } catch (\Throwable $e) {
                $this->logger->error('Plugin-Deaktivierung fehlgeschlagen.', [
                    'slug' => $slug,
                    'exception' => $e,
                ]);

                return ['success' => false, 'error' => 'Plugin konnte nicht deaktiviert werden.'];
            }
        }

        $list = array_values(array_filter(
            array_keys($this->getActivePluginsLookup()),
            static fn(string $activeSlug): bool => $activeSlug !== $slug
        ));
        $this->persistActivePlugins($list);
        AuditLogger::instance()->pluginAction('deactivate', $slug);
        return ['success' => true, 'message' => "Plugin \"{$slug}\" deaktiviert."];
    }

    /** 4.4.3 (V50-56): Plugin eingeschaltet lassen, aber nicht mehr laden. */
    public function pausePlugin(string $slug): array
    {
        $slug = $this->normalizePluginSlug($slug);
        $result = $slug !== '' ? \CMS\PluginManager::instance()->pausePlugin($slug) : 'Ungültiger Plugin-Slug.';

        return $result === true
            ? ['success' => true, 'message' => "Plugin \"{$slug}\" pausiert."]
            : ['success' => false, 'error' => (string) $result];
    }

    public function resumePlugin(string $slug): array
    {
        $slug = $this->normalizePluginSlug($slug);
        $result = $slug !== '' ? \CMS\PluginManager::instance()->resumePlugin($slug) : 'Ungültiger Plugin-Slug.';

        return $result === true
            ? ['success' => true, 'message' => "Pause von \"{$slug}\" aufgehoben. Stürzt das Plugin wieder ab, pausiert es sich erneut."]
            : ['success' => false, 'error' => (string) $result];
    }

    public function deletePlugin(string $slug): array
    {
        $slug = $this->normalizePluginSlug($slug);
        if ($slug === '') return ['success' => false, 'error' => 'Ungültiger Plugin-Slug.'];
        if ($this->isProtectedPlugin($slug)) {
            return ['success' => false, 'error' => 'Das mitgelieferte Kern-Plugin „cms-importer“ kann nicht gelöscht werden.'];
        }
        if ($this->isActive($slug)) {
            return ['success' => false, 'error' => 'Plugin muss zuerst deaktiviert werden.'];
        }

        $realPluginPath = $this->resolvePluginDirectoryPath($slug);
        if ($realPluginPath === null || !is_dir($realPluginPath)) {
            return ['success' => false, 'error' => 'Plugin-Verzeichnis nicht gefunden.'];
        }

        try {
            if (class_exists('\CMS\PluginManager')) {
                $result = \CMS\PluginManager::instance()->deletePlugin($slug);
                if ($result !== true) {
                    return ['success' => false, 'error' => is_string($result) ? $result : 'Plugin konnte nicht gelöscht werden.'];
                }
                $this->resetActivePluginsLookup();
            } else {
                $this->deleteDir($realPluginPath);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Plugin-Löschung fehlgeschlagen.', [
                'slug' => $slug,
                'path' => $realPluginPath,
                'exception' => $e,
            ]);

            return ['success' => false, 'error' => 'Plugin konnte nicht gelöscht werden.'];
        }

        // ADDED: Löschaktionen im Audit-Log festhalten.
        AuditLogger::instance()->log(
            AuditLogger::CAT_PLUGIN,
            'plugin.delete',
            'Plugin gelöscht',
            'plugin',
            null,
            ['slug' => $slug, 'path' => $realPluginPath],
            'warning'
        );

        return ['success' => true, 'message' => "Plugin \"{$slug}\" gelöscht."];
    }

    /** 4.5.1: Mehrfachauswahl der Liste. Jedes Plugin läuft durch dieselbe Methode wie beim einzelnen Knopf. */
    public static function bulkAction(): BulkAction
    {
        return new BulkAction('pluginsBulk', [
            'activate' => ['label' => 'Aktivieren', 'done' => ['Ein Plugin aktiviert.', '%d Plugins aktiviert.'], 'max' => 50],
            'deactivate' => ['label' => 'Deaktivieren', 'done' => ['Ein Plugin deaktiviert.', '%d Plugins deaktiviert.'], 'max' => 50],
            'pause' => ['label' => 'Pausieren', 'done' => ['Ein Plugin pausiert.', '%d Plugins pausiert.'], 'max' => 50],
            'resume' => ['label' => 'Fortsetzen', 'done' => ['Die Pause eines Plugins aufgehoben.', 'Die Pause von %d Plugins aufgehoben.'], 'max' => 50],
            'delete' => [
                'label' => 'Löschen', 'done' => ['Ein Plugin gelöscht.', '%d Plugins gelöscht.'], 'max' => 10, 'danger' => true,
                'question' => ['Ein Plugin löschen?', '%d Plugins löschen?'],
                'warning' => 'Die Plugins und alle zugehörigen Daten werden entfernt. Das lässt sich nicht rückgängig machen.',
            ],
        ], BulkAction::SLUGS);
    }

    /** @param array<string, mixed> $post */
    public function bulk(array $post): array
    {
        $plugins = null;
        $load = function () use (&$plugins): array {
            return $plugins ??= array_column($this->getData()['plugins'], null, 'slug');
        };
        $manager = \CMS\PluginManager::instance();

        return self::bulkAction()->handle($post, fn (string $slug, string $action): array => match ($action) {
            'activate' => $this->activatePlugin($slug),
            'deactivate' => $this->deactivatePlugin($slug),
            'pause' => $this->pausePlugin($slug),
            'resume' => $this->resumePlugin($slug),
            'delete' => $this->deletePlugin($slug),
        }, [
            'name' => static fn (string $slug): string => (string) ($load()[$slug]['name'] ?? ''),
            // Was sich nicht löschen lässt, steht schon in der Rückfrage; beim Löschen prüft deletePlugin() selbst.
            'preview' => static fn (array $slugs): array => ['columns' => [], 'rows' => array_map(static fn (string $slug): array => [
                'id' => $slug,
                'cells' => [(string) ($load()[$slug]['name'] ?? $slug)],
                'skip' => match (true) {
                    !isset($load()[$slug]) => 'nicht mehr installiert.',
                    $load()[$slug]['protected'] => 'mitgeliefert und nicht löschbar.',
                    $load()[$slug]['active'] => 'noch aktiv, bitte zuerst deaktivieren.',
                    default => '',
                },
            ], $slugs)],
            // Basis-Plugins zuerst einschalten und zuletzt ausschalten, sonst lehnt die Abhängigkeitsprüfung ab.
            'order' => static fn (array $slugs, string $action): array => in_array($action, ['activate', 'resume'], true)
                ? $manager->sortByDependencies($slugs)
                : array_reverse($manager->sortByDependencies($slugs)),
            'resume' => 'admin_plugins',
        ]);
    }

    private function isActive(string $slug): bool
    {
        return isset($this->getActivePluginsLookup()[$slug]);
    }

    /** @return array<string, bool> */
    private function getActivePluginsLookup(): array
    {
        if ($this->activePluginsLookup !== null) {
            return $this->activePluginsLookup;
        }

        $activePlugins = [];

        if (class_exists('\CMS\PluginManager')) {
            $activePlugins = \CMS\PluginManager::instance()->getActivePlugins();
        } else {
            $row = $this->db->get_row(
                "SELECT option_value FROM {$this->prefix}settings WHERE option_name = 'active_plugins'"
            );
            $activePlugins = $row ? \CMS\Json::decodeArray($row->option_value ?? null, []) : [];
        }

        if (!is_array($activePlugins)) {
            $activePlugins = [];
        }

        $lookup = [];
        foreach ($activePlugins as $activePlugin) {
            $normalizedSlug = $this->normalizePluginSlug((string) $activePlugin);
            if ($normalizedSlug === '') {
                continue;
            }

            $lookup[$normalizedSlug] = true;
        }

        $this->activePluginsLookup = $lookup;

        return $this->activePluginsLookup;
    }

    private function resetActivePluginsLookup(): void
    {
        $this->activePluginsLookup = null;
    }

    /** @param string[] $plugins */
    private function persistActivePlugins(array $plugins): void
    {
        $normalizedPlugins = [];
        foreach ($plugins as $plugin) {
            $normalizedSlug = $this->normalizePluginSlug((string) $plugin);
            if ($normalizedSlug === '') {
                continue;
            }

            $normalizedPlugins[] = $normalizedSlug;
        }

        $normalizedPlugins = array_values(array_unique($normalizedPlugins));
        $row = $this->db->get_row("SELECT option_value FROM {$this->prefix}settings WHERE option_name = 'active_plugins'");
        $value = json_encode($normalizedPlugins);

        if ($row) {
            $this->db->update('settings', ['option_value' => $value], ['option_name' => 'active_plugins']);
        } else {
            $this->db->insert('settings', ['option_name' => 'active_plugins', 'option_value' => $value]);
        }

        $this->resetActivePluginsLookup();
    }

    private function parsePluginHeader(string $file): array
    {
        $info = ['name' => '', 'description' => '', 'version' => '-', 'author' => ''];
        if (!is_file($file) || !is_readable($file)) return $info;

        $content = file_get_contents($file, false, null, 0, 4096);
        if (!is_string($content) || $content === '') {
            return $info;
        }
        if (preg_match('/Plugin\s*Name:\s*(.+)/i', $content, $m)) $info['name'] = trim($m[1]);
        if (preg_match('/Description:\s*(.+)/i', $content, $m))   $info['description'] = trim($m[1]);
        if (preg_match('/Version:\s*([\d.]+)/i', $content, $m))   $info['version'] = trim($m[1]);
        if (preg_match('/Author:\s*(.+)/i', $content, $m))        $info['author'] = trim($m[1]);
        return $info;
    }

    private function deleteDir(string $dir): void
    {
        if (!is_dir($dir)) return;
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $item) {
            if ($item->isDir()) {
                if (!rmdir($item->getPathname())) {
                    throw new \RuntimeException('Ordner konnte nicht gelöscht werden: ' . $item->getPathname());
                }
            } else {
                if (!unlink($item->getPathname())) {
                    throw new \RuntimeException('Datei konnte nicht gelöscht werden: ' . $item->getPathname());
                }
            }
        }
        if (!rmdir($dir)) {
            throw new \RuntimeException('Plugin-Verzeichnis konnte nicht gelöscht werden: ' . $dir);
        }
    }

    private function isProtectedPlugin(string $slug): bool
    {
        if (!class_exists('\CMS\PluginManager')) {
            return $slug === 'cms-importer';
        }

        return \CMS\PluginManager::instance()->isProtectedPlugin($slug);
    }

    private function normalizePluginSlug(string $slug): string
    {
        return preg_replace('/[^a-z0-9_-]/', '', strtolower($slug)) ?? '';
    }

    private function getPluginsDirectory(): string
    {
        if (defined('PLUGIN_PATH')) {
            return (string) PLUGIN_PATH;
        }

        if (defined('PLUGINS_PATH')) {
            return (string) PLUGINS_PATH;
        }

        return defined('ABSPATH') ? ABSPATH . 'plugins/' : '';
    }

    private function getPluginMainFilePath(string $slug): string
    {
        $pluginsDir = rtrim($this->getPluginsDirectory(), '/\\');

        return $pluginsDir . DIRECTORY_SEPARATOR . $slug . DIRECTORY_SEPARATOR . $slug . '.php';
    }

    private function resolvePluginMainFile(string $slug, ?string $knownDirectory = null, string $rawDirectoryName = ''): string
    {
        $directory = $knownDirectory;
        if ($directory === null || !is_dir($directory)) {
            $directory = $this->resolvePluginDirectoryPath($slug);
        }

        if (!is_string($directory) || $directory === '' || !is_dir($directory)) {
            return $this->getPluginMainFilePath($slug);
        }

        $rawDirectoryName = trim($rawDirectoryName);
        if ($rawDirectoryName === '') {
            $rawDirectoryName = basename($directory);
        }

        $byRawName = $directory . DIRECTORY_SEPARATOR . $rawDirectoryName . '.php';
        if (is_file($byRawName)) {
            return $byRawName;
        }

        $bySlugName = $directory . DIRECTORY_SEPARATOR . $slug . '.php';
        if (is_file($bySlugName)) {
            return $bySlugName;
        }

        $phpFiles = glob($directory . DIRECTORY_SEPARATOR . '*.php') ?: [];

        foreach ($phpFiles as $candidate) {
            if (strtolower((string) basename($candidate)) === $slug . '.php') {
                return $candidate;
            }
        }

        $headerCandidates = [];
        foreach ($phpFiles as $candidate) {
            $content = is_readable($candidate)
                ? file_get_contents($candidate, false, null, 0, 4096)
                : false;

            if (!is_string($content) || $content === '') {
                continue;
            }

            if (preg_match('/Plugin\s*Name\s*:/i', $content) === 1) {
                $headerCandidates[] = $candidate;
            }
        }

        if (count($headerCandidates) === 1) {
            return $headerCandidates[0];
        }

        foreach ($headerCandidates as $candidate) {
            $basename = strtolower((string) basename($candidate));
            if (str_starts_with($basename, $slug)) {
                return $candidate;
            }
        }

        if (count($phpFiles) === 1) {
            return $phpFiles[0];
        }

        return $this->getPluginMainFilePath($slug);
    }

    private function resolvePluginDirectoryPath(string $slug): ?string
    {
        $pluginsDir = $this->getPluginsDirectory();
        if ($pluginsDir === '') {
            return null;
        }

        $realPluginsDir = realpath($pluginsDir);
        if ($realPluginsDir === false) {
            return null;
        }

        $realPluginPath = realpath(rtrim($pluginsDir, '/\\') . DIRECTORY_SEPARATOR . $slug);
        if ($realPluginPath === false) {
            $entries = scandir($realPluginsDir);
            if (is_array($entries)) {
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }

                    if (strtolower($entry) !== $slug) {
                        continue;
                    }

                    $candidate = realpath($realPluginsDir . DIRECTORY_SEPARATOR . $entry);
                    if ($candidate !== false && is_dir($candidate)) {
                        $realPluginPath = $candidate;
                        break;
                    }
                }
            }
        }

        if ($realPluginPath === false) {
            return null;
        }

        return $this->isPathWithin($realPluginPath, $realPluginsDir) ? $realPluginPath : null;
    }

    private function isPathWithin(string $path, string $basePath): bool
    {
        $normalizedPath = rtrim(str_replace('\\', '/', strtolower($path)), '/');
        $normalizedBasePath = rtrim(str_replace('\\', '/', strtolower($basePath)), '/');

        return $normalizedPath === $normalizedBasePath
            || str_starts_with($normalizedPath, $normalizedBasePath . '/');
    }
}
