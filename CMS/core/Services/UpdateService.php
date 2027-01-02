<?php
/**
 * Update Service
 * 
 * Manages system, plugin and theme updates via GitHub API
 * Repository: https://github.com/PS-PhinIT/365CMS.DE
 * 
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Database;
use CMS\Http\Client as HttpClient;
use CMS\Json;
use CMS\Logger;
use CMS\Ops\JobLock;
use CMS\Ops\JobLockException;
use CMS\Ops\Preflight;
use CMS\PluginManager;
use CMS\Services\Security\UpdateSignatureVerifier;
use CMS\Services\Update\OwnFileKeeper;
use CMS\ThemeManager;
use CMS\Version;

if (!defined('ABSPATH')) {
    exit;
}

class UpdateService
{
    /**
     * Installationsspezifische Laufzeitpfade im CMS-Verzeichnis: bleiben beim Core-Update unangetastet und dürfen
     * nicht im Paket stehen. `private` ist der private Speicher (Formular-Anhänge, geschützte Downloads,
     * Medien-Papierkorb, Exporte), solange `CMS_PRIVATE_PATH` nicht auf einen Ort außerhalb zeigt.
     * `marketplace` enthält auf Marketplace-Hosts (365cms.de) die vom Plugin cms-marketplace geschriebenen Feeds
     * (`plugins/index.json`, `themes/index.json`, `core/365cms/update.json`) und alle veröffentlichten Pakete;
     * ohne diesen Eintrag schöbe ein Core-Update den Ordner ins Rollback-Verzeichnis und löschte ihn mit ihm.
     */
    private const RUNTIME_CORE_ENTRIES = ['backups', 'cache', 'config', 'config.php', 'logs', 'marketplace', 'private', 'uploads'];

    /**
     * Audit 4.3.6 UPD-07: Versionsformat der Core-Update-Quelle (Marktplatz-Feed bzw. GitHub-Tag ohne führendes v), streng
     * `x.y.z` wie die ausgelieferten Releases. Abweichende Angaben (`4.3.6-evil`, leer, Steuerzeichen) gelten als
     * „kein Update verfügbar“ und werden protokolliert.
     */
    public const CORE_VERSION_PATTERN = '/^\d{1,4}\.\d{1,4}\.\d{1,4}\z/';
    private const UPDATE_MAX_ARCHIVE_ENTRIES = 5000;
    private const UPDATE_MAX_ARCHIVE_FILE_BYTES = 268435456;
    private const UPDATE_MAX_ARCHIVE_UNCOMPRESSED_BYTES = 536870912;

    /** Sperrdatei, die index.php, cron.php und orders.php vor dem Bootstrap prüfen (503 während des Core-Tauschs). */
    private const UPDATE_MAINTENANCE_LOCK = 'cache/.update.lock';
    /** Gültigkeit der vom Updater gesetzten Sperre in Sekunden (die Einstiegsdateien deckeln zusätzlich auf 60 Minuten). */
    private const UPDATE_MAINTENANCE_LOCK_TTL = 300;
    private const INSTALL_LOCK_BUSY_MESSAGE = 'Ein anderes Update wird bereits installiert.';

    /**
     * 4.3.4 (Audit 4.2 AP-09.3 INFO-4): Tauschjournal des Core-Tauschs. Es entsteht vor dem ersten rename(), nennt
     * Rollback-, Staging- und Zielverzeichnis sowie den Plan (weggeschobene, kopierte und neu eingesetzte Einträge) und
     * wird erst nach Erfolg oder vollständigem Rückfall gelöscht. Solange es liegt, antworten index.php, cron.php,
     * orders.php, cli.php und update.php ohne Ablauf mit 503 bzw. Exit 75; `php CMS/update-recover.php` löst es auf.
     * `cache/` steht in RUNTIME_CORE_ENTRIES und wird nie verschoben.
     */
    public const UPDATE_SWAP_JOURNAL = 'cache/.update-swap.json';
    public const UPDATE_SWAP_JOURNAL_FORMAT = 1;
    /** Arbeitsverzeichnisse des Updaters (Staging und Rollback) neben dem Ziel; nur diese räumt cleanupUpdateWorkdirs() auf. */
    public const UPDATE_WORKDIR_PATTERN = '/^365cms_upd_(stage|backup)_[0-9a-f]{16}\z/';
    /** Ab diesem Alter melden Vorprüfung und Sicherheits-Audit liegen gebliebene Arbeitsverzeichnisse (6 Stunden). */
    public const UPDATE_WORKDIR_STALE_SECONDS = 21600;
    /**
     * Audit 4.3.6 UPD-01: Manifest der Einträge im CMS-Root, die vom Core stammen (relativ zum CMS-Root). Ein Core-Update
     * entfernt nur Einträge aus dem Manifest der installierten Version, aus dem Manifest des neuen Pakets, aus
     * CORE_ROOT_ENTRIES_FALLBACK und Einträge, die das neue Paket selbst mitbringt; früher ausgelieferte (`obsolete`) seit 4.5.1 nur mit Beleg. Alles andere im CMS-Root (`.well-known/`,
     * `.user.ini`, `robots.txt`, `favicon.ico`, Verifizierungsdateien, eigene Ordner) bleibt stehen.
     */
    public const CORE_ROOT_MANIFEST = 'core/core-root-entries.json';
    /**
     * Rückfall, wenn das Manifest der Installation fehlt (Installationen bis 4.3.5, Git-Checkouts): Einträge des
     * Update-Pakets und früher ausgelieferte Einträge (`entries` und `obsolete` des Manifests). DOC fehlt seit 4.3.11, seit
     * 4.5.1 auch `data`, `README.md`, `CHANGELOG.md` und weitere Namen: Kein Paket seit 4.2.0 enthielt sie, im CMS-Root
     * gehören sie dem Betreiber.
     */
    private const CORE_ROOT_ENTRIES_FALLBACK = [
        '.htaccess', 'LICENSE', 'THIRD-PARTY-NOTICES.md', 'admin', 'assets', 'cli.php', 'core', 'cron.php', 'includes', 'index.php',
        'install', 'install.php', 'lang', 'licenses', 'member', 'orders.php', 'plugins', 'themes', 'update-recover.php',
        'update.php', 'views',
        ...OwnFileKeeper::LEGACY_ENTRIES,
    ];
    /** Audit 4.3.6 UPD-01: Präfix der Sicherung einer angepassten .htaccess im CMS-Root (`.htaccess.bak-<Version>`). */
    public const HTACCESS_BACKUP_PREFIX = '.htaccess.bak-';
    private const WORKDIR_HTACCESS = 'Require all denied';
    /** Audit 4.3.6 FILES-08: Unterordner des Staging-Verzeichnisses, in den das Paket entpackt wird (neben der Sperrdatei). */
    private const UPDATE_STAGE_PACKAGE_DIR = 'package';
    /**
     * Audit 4.3.6 FILES-08: Unterordner des Rollback-Containers beim Inhaltstausch (Core-Update), in dem die alten Einträge
     * liegen. Der Container selbst trägt die Sperrdatei; die alte `.htaccess` des CMS-Root liegt unverändert in `root/`.
     * Im Tauschjournal steht `backup` = `<Container>/root`.
     */
    public const UPDATE_ROLLBACK_ROOT_DIR = 'root';
    private const SWAP_JOURNAL_PENDING_MESSAGE = 'Ein früheres Core-Update wurde mitten im Tausch abgebrochen. Zuerst auf der Konsole `php CMS/update-recover.php` ausführen (Status, dann --rollback oder --forward).';

    private const ALLOWED_UPDATE_HOSTS = [
        '365cms.de',
        'www.365cms.de',
        '365network.de',
        'www.365network.de',
        'api.github.com',
        'codeload.github.com',
        'github.com',
        'objects.githubusercontent.com',
        'raw.githubusercontent.com',
    ];

    private static ?self $instance = null;
    private Database $db;
    private HttpClient $httpClient;
    
    /** Fallback-Werte – werden von DB-Setting überschrieben, wenn vorhanden */
    private const DEFAULT_GITHUB_REPO = 'PS-PhinIT/365CMS.DE';
    private const LEGACY_GITHUB_REPO = 'PS-easyIT/365CMS.DE';
    private const DEFAULT_GITHUB_API = 'https://api.github.com';
    private const DEFAULT_CORE_UPDATE_URL = MarketplaceEndpoints::CORE_UPDATE_URL;
    private const CACHE_DURATION = 3600; // 1 hour
    /** Cache-Eintrag der Core-Update-Prüfung (auch vom Update-Badge im Admin-Menü gelesen). */
    public const CORE_UPDATE_CACHE_KEY = 'core_update_check';
    /**
     * Release-Prüfung 4.1.0 (PERF, blocking:1): Plugin- und Theme-Prüfungen liegen wie die Core-Prüfung in
     * cms_cache. Der Schlüssel enthält die installierten Versionen, ein Update oder eine Installation
     * invalidiert ihn damit von selbst. Fehlgeschlagene Abrufe werden nur kurz gemerkt.
     */
    public const PLUGIN_UPDATE_CACHE_PREFIX = 'plugin_updates_';
    public const THEME_UPDATE_CACHE_PREFIX = 'theme_updates_';
    private const REMOTE_CHECK_CACHE_DURATION = 21600; // 6 Stunden
    private const REMOTE_CHECK_FAILURE_CACHE_DURATION = 900; // 15 Minuten

    /** Aktive Konfiguration (aus DB oder Fallback) */
    private string $githubRepo;
    private string $githubApi;
    private string $coreUpdateUrl;
    /** Release-Prüfung 4.1.0 (PERF, blocking:1): true, sobald ein Remote-Abruf der laufenden Prüfung scheiterte. */
    private bool $remoteFetchFailed = false;
    /** @var array{from_version: string, to_version: string, stage: string}|null Angaben für das Tauschjournal des laufenden Core-Updates */
    private ?array $pendingSwapJournal = null;
    /** @var array{stays: list<string>, folder: array<string, mixed>|null, kept: string} Ergebnis von keepOwnFiles(): stehen gebliebene Root-Einträge, Ablage, behaltener Rollback-Container */
    private array $ownFiles = ['stays' => [], 'folder' => null, 'kept' => ''];
    
    /**
     * Singleton instance
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Private constructor
     */
    private function __construct()
    {
        $this->db = Database::instance();
        $this->httpClient = HttpClient::getInstance();
        $this->loadUpdateConfig();
    }

    /**
     * Load update repo configuration from DB settings (or use defaults)
     */
    private function loadUpdateConfig(): void
    {
        try {
            $row = $this->db->fetchOne(
                "SELECT option_value FROM {$this->db->getPrefix()}settings WHERE option_name = 'update_github_repo'"
            );
            $this->githubRepo = (!empty($row['option_value'])) ? $row['option_value'] : self::DEFAULT_GITHUB_REPO;
            // FUN-410-01: Das Projekt liegt unter PS-PhinIT; der alte Standard wird umgeleitet, und Http\Client folgt
            // keinen Weiterleitungen – gespeicherte Altwerte deshalb auf das aktuelle Repository abbilden.
            if (strcasecmp($this->githubRepo, self::LEGACY_GITHUB_REPO) === 0) {
                $this->githubRepo = self::DEFAULT_GITHUB_REPO;
            }

            $row2 = $this->db->fetchOne(
                "SELECT option_value FROM {$this->db->getPrefix()}settings WHERE option_name = 'update_github_api'"
            );
            $this->githubApi = (!empty($row2['option_value'])) ? rtrim($row2['option_value'], '/') : self::DEFAULT_GITHUB_API;

            $this->coreUpdateUrl = MarketplaceEndpoints::coreUpdateUrl();
        } catch (\Throwable $e) {
            $this->githubRepo = self::DEFAULT_GITHUB_REPO;
            $this->githubApi  = self::DEFAULT_GITHUB_API;
            $this->coreUpdateUrl = self::DEFAULT_CORE_UPDATE_URL;
        }
    }
    
    /**
     * Check for CMS core updates via GitHub
     */
    public function checkCoreUpdates(?bool $forceRefresh = null): array
    {
        $currentVersion = CMS_VERSION ?? Version::CURRENT;
        
        // Check cache first
        $cacheKey = self::CORE_UPDATE_CACHE_KEY;
        $cached = $this->shouldForceRemoteRefresh($forceRefresh) ? null : $this->getCache($cacheKey);
        
        if ($cached !== null) {
            return $cached;
        }

        $marketplaceRelease = $this->fetchMarketplaceJson($this->coreUpdateUrl, 512 * 1024);
        if (is_array($marketplaceRelease) && !empty($marketplaceRelease)) {
            $latestVersion = (string) ($marketplaceRelease['version'] ?? $marketplaceRelease['latest_version'] ?? '');

            if ($latestVersion !== '' && preg_match(self::CORE_VERSION_PATTERN, $latestVersion) !== 1) {
                return $this->rejectInvalidCoreVersion($currentVersion, $latestVersion, 'marketplace');
            }

            if ($latestVersion !== '') {
                $downloadUrl = $this->resolveAllowedUpdateUrl((string) ($marketplaceRelease['download_url'] ?? ''));
                $sha256 = $this->resolveIntegrityHashValue($marketplaceRelease);
                $result = [
                    'current_version' => $currentVersion,
                    'latest_version' => $latestVersion,
                    'update_available' => version_compare($latestVersion, $currentVersion, '>'),
                    'changelog' => $this->normalizeChangelogText($marketplaceRelease['changelog'] ?? $marketplaceRelease['notes'] ?? ''),
                    'changelog_items' => $this->normalizeChangelogList($marketplaceRelease['changelog'] ?? []),
                    'release_date' => (string) ($marketplaceRelease['released'] ?? $marketplaceRelease['published_at'] ?? ''),
                    'download_url' => $downloadUrl,
                    'sha256' => $sha256,
                    'install_supported' => $downloadUrl !== '' && $sha256 !== '',
                    'manual_reason' => $sha256 === '' ? 'Automatische Installation benötigt eine gültige SHA-256-Prüfsumme im Update-Manifest.' : '',
                    // 42X-06: Ed25519-Signaturen des Pakets; geprüft wird erst gegen die heruntergeladene Datei.
                    'signatures' => UpdateSignatureVerifier::extractSignatures($marketplaceRelease),
                    'release_notes' => (string) ($marketplaceRelease['notes'] ?? ''),
                    'purchase_url' => $this->resolveAllowedUpdateUrl((string) ($marketplaceRelease['purchase_url'] ?? '')),
                    'is_paid' => $this->normalizeBooleanValue($marketplaceRelease['is_paid'] ?? false),
                    'price_amount' => (string) ($marketplaceRelease['price_amount'] ?? $marketplaceRelease['price'] ?? ''),
                    'price_currency' => strtoupper((string) ($marketplaceRelease['price_currency'] ?? 'EUR')),
                    'requires_cms' => (string) ($marketplaceRelease['requires_cms'] ?? $marketplaceRelease['min_cms_version'] ?? ''),
                    'requires_php' => (string) ($marketplaceRelease['requires_php'] ?? $marketplaceRelease['min_php'] ?? ''),
                    'critical' => $this->normalizeBooleanValue($marketplaceRelease['critical'] ?? false),
                ];

                $this->setCache($cacheKey, $result);
                $this->notifyCoreChecked($result);

                return $result;
            }
        }
        
        // Fetch latest release from GitHub (konfigurierbar via DB)
        $url = $this->githubApi . '/repos/' . $this->githubRepo . '/releases/latest';
        $release = $this->fetchGitHubData($url);
        
        if (!$release) {
            // No release found, return current version
            $result = [
                'current_version' => $currentVersion,
                'latest_version' => $currentVersion,
                'update_available' => false,
                'changelog' => [],
                'release_date' => '',
                'download_url' => '',
                // 4.4.4: Ohne Antwort ist „kein Update“ keine Aussage; Update-Seite und `update:check` nennen den Ausfall.
                'check_failed' => true,
                'error' => 'Die Update-Quelle ist nicht erreichbar. Ob es eine neuere Version gibt, ist deshalb nicht bekannt.',
            ];
            // Release-Prüfung 4.1.0 (PERF, blocking:1): Ausfall beider Quellen kurz merken, statt bei jedem
            // Seitenaufruf erneut Marketplace und GitHub abzufragen.
            $this->setCache($cacheKey, $result, self::REMOTE_CHECK_FAILURE_CACHE_DURATION);

            return $result;
        }
        
        // Audit 4.3 OPS-03: Die Tags des Projekts beginnen mit einem großen V (V4.2.0); ohne das meldete der GitHub-Weg nie ein Update.
        $release['tag_name'] = is_scalar($release['tag_name'] ?? null) ? (string) $release['tag_name'] : $currentVersion;
        $latestVersion = ltrim($release['tag_name'] ?? $currentVersion, 'vV');
        if (preg_match(self::CORE_VERSION_PATTERN, $latestVersion) !== 1) {
            return $this->rejectInvalidCoreVersion($currentVersion, $latestVersion, 'github');
        }
        $updateAvailable = version_compare($latestVersion, $currentVersion, '>');
        
        $downloadUrl = $this->resolveAllowedUpdateUrl((string) ($release['zipball_url'] ?? ''));
        $sha256 = $this->resolveIntegrityHashValue($release);
        $result = [
            'current_version' => $currentVersion,
            'latest_version' => $latestVersion,
            'update_available' => $updateAvailable,
            'changelog' => trim((string) ($release['body'] ?? '')),
            'changelog_items' => $this->parseChangelog($release['body'] ?? ''),
            'release_date' => isset($release['published_at']) 
                ? date('Y-m-d', strtotime($release['published_at'])) 
                : '',
            'download_url' => $downloadUrl,
            'sha256' => $sha256,
            'install_supported' => $downloadUrl !== '' && $sha256 !== '',
            'manual_reason' => $sha256 === '' ? 'Automatische Installation benötigt eine gültige SHA-256-Prüfsumme im Release-Manifest.' : '',
            'release_notes' => $release['body'] ?? '',
            'critical' => false,
        ];
        
        // Cache result
        $this->setCache($cacheKey, $result);
        $this->notifyCoreChecked($result);
        
        return $result;
    }
    
    /**
     * Audit 4.3.6 UPD-07: Die Update-Quelle meldet keine gültige Versionsnummer. Ergebnis „kein Update“ mit Fehlertext
     * (Admin-Seite, Warnzentrale über den Cache, `update:check` → `update_version_invalid`), kurz zwischengespeichert wie
     * ein Ausfall der Quelle; der gemeldete Wert steht nur gekürzt und ohne Steuerzeichen im Log.
     *
     * @return array<string, mixed>
     */
    private function rejectInvalidCoreVersion(string $currentVersion, string $reportedVersion, string $source): array
    {
        Logger::instance()->withChannel('updates.service')->error('Core-Update-Quelle meldet eine ungültige Versionsnummer.', [
            'source' => $source,
            'reported_version' => mb_substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $reportedVersion) ?? '', 0, 40),
        ]);
        $result = [
            'current_version' => $currentVersion,
            'latest_version' => $currentVersion,
            'update_available' => false,
            'version_invalid' => true,
            'error' => 'Die Update-Quelle meldet keine gültige Versionsnummer (erwartet x.y.z); Update vorerst nicht verfügbar.',
            'changelog' => '',
            'changelog_items' => [],
            'release_date' => '',
            'download_url' => '',
            'sha256' => '',
            'install_supported' => false,
            'critical' => false,
        ];
        $this->setCache(self::CORE_UPDATE_CACHE_KEY, $result, self::REMOTE_CHECK_FAILURE_CACHE_DURATION);

        return $result;
    }

    /**
     * Check for plugin updates
     */
    public function checkPluginUpdates(?bool $forceRefresh = null): array
    {
        $pluginManager = PluginManager::instance();
        $plugins = $pluginManager->getAvailablePlugins();

        // Release-Prüfung 4.1.0 (PERF, blocking:1): Ergebnis je installiertem Versionsstand cachen.
        $cacheKey = self::buildPluginUpdateCacheKey($this->collectInstalledPluginVersions($plugins), MarketplaceEndpoints::pluginIndexUrl());
        if (!$this->shouldForceRemoteRefresh($forceRefresh)) {
            $cached = $this->getCache($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        $this->remoteFetchFailed = false;
        $catalog = $this->loadPluginMarketplaceCatalog();
        
        $updates = [];
        
        foreach ($plugins as $folder => $plugin) {
            if (IntegratedPluginService::isIntegrated((string) $folder)) {
                // Teil des Cores: Plugin bleibt deaktiviert, Updates entfallen.
                continue;
            }

            $currentVersion = $plugin['version'] ?? '1.0.0';

            $localUpdateData = [];
            $catalogEntry = $catalog[$folder] ?? [];

            $updateInfo = array_replace($plugin, $localUpdateData, $catalogEntry);
            $updateUrl = $this->resolveAllowedUpdateUrl((string) ($updateInfo['update_url'] ?? ''));
            if ($updateUrl !== '') {
                $remoteUpdate = $this->fetchPluginUpdate($updateUrl) ?? [];
                $updateInfo = array_replace($updateInfo, $remoteUpdate);
            }

            $latestVersion = (string) ($updateInfo['version'] ?? '');
            if ($latestVersion === '' || !version_compare($latestVersion, (string) $currentVersion, '>')) {
                continue;
            }

            $downloadUrl = $this->resolveAllowedUpdateUrl((string) ($updateInfo['download_url'] ?? ''));
            $sha256 = $this->resolveIntegrityHashValue($updateInfo);
            $purchaseUrl = $this->resolveAllowedUpdateUrl((string) ($updateInfo['purchase_url'] ?? ''));
            $isPaid = $this->normalizeBooleanValue($updateInfo['is_paid'] ?? false);

            $updates[$folder] = [
                'name' => (string) ($plugin['name'] ?? $catalogEntry['name'] ?? $folder),
                'current_version' => (string) $currentVersion,
                'new_version' => $latestVersion,
                'update_available' => true,
                'download_url' => $downloadUrl,
                'sha256' => $sha256,
                'changelog' => $this->normalizeChangelogText($updateInfo['changelog'] ?? $updateInfo['notes'] ?? ''),
                'purchase_url' => $purchaseUrl,
                'is_paid' => $isPaid,
                'price_amount' => (string) ($updateInfo['price_amount'] ?? $updateInfo['price'] ?? ''),
                'price_currency' => strtoupper((string) ($updateInfo['price_currency'] ?? 'EUR')),
                'requires_cms' => (string) ($updateInfo['requires_cms'] ?? $updateInfo['min_cms_version'] ?? ''),
                'requires_php' => (string) ($updateInfo['requires_php'] ?? $updateInfo['min_php'] ?? ''),
                'install_supported' => $downloadUrl !== '' && $sha256 !== '',
                'manual_reason' => $this->buildIntegrityAwareMarketplaceReason($downloadUrl, $sha256, $purchaseUrl, $isPaid, 'Plugin'),
            ];
        }

        $this->setCache(
            $cacheKey,
            $updates,
            $this->remoteFetchFailed ? self::REMOTE_CHECK_FAILURE_CACHE_DURATION : self::REMOTE_CHECK_CACHE_DURATION
        );
        
        return $updates;
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, blocking:1): Nur gecachte Ergebnisse lesen, ohne Remote-Abruf (Warnzentrale).
     * null, wenn für den aktuellen Versionsstand noch keine Prüfung im Cache liegt.
     */
    public function getCachedPluginUpdates(): ?array
    {
        $plugins = PluginManager::instance()->getAvailablePlugins();

        return $this->getCache(self::buildPluginUpdateCacheKey($this->collectInstalledPluginVersions($plugins), MarketplaceEndpoints::pluginIndexUrl()));
    }

    /** Release-Prüfung 4.1.0 (PERF, blocking:1): Nur gecachte Core-Prüfung lesen, ohne Remote-Abruf. */
    public function getCachedCoreUpdates(): ?array
    {
        return $this->getCache(self::CORE_UPDATE_CACHE_KEY);
    }

    /** Release-Prüfung 4.1.0 (PERF, blocking:1): Nur gecachte Theme-Prüfung lesen, ohne Remote-Abruf. */
    public function getCachedThemeUpdates(): ?array
    {
        $themeState = $this->readActiveThemeState();
        if ($themeState === null) {
            return [];
        }

        return $this->getCache(self::buildThemeUpdateCacheKey($themeState['slug'], (string) $themeState['version'], MarketplaceEndpoints::themeIndexUrl()));
    }

    /**
     * @param array<string, string> $installedVersions Ordner => installierte Version
     */
    public static function buildPluginUpdateCacheKey(array $installedVersions, string $registryUrl): string
    {
        ksort($installedVersions);

        return self::PLUGIN_UPDATE_CACHE_PREFIX . sha1((string) json_encode([
            defined('CMS_VERSION') ? (string) CMS_VERSION : Version::CURRENT,
            $registryUrl,
            $installedVersions,
        ]));
    }

    public static function buildThemeUpdateCacheKey(string $themeSlug, string $themeVersion, string $catalogUrl): string
    {
        return self::THEME_UPDATE_CACHE_PREFIX . sha1((string) json_encode([
            defined('CMS_VERSION') ? (string) CMS_VERSION : Version::CURRENT,
            $catalogUrl,
            $themeSlug,
            $themeVersion,
        ]));
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, blocking:1): Ohne ausdrückliche Vorgabe lesen schreibende Anfragen (POST:
     * „Jetzt prüfen“, Installationen) immer frisch, Seitenaufrufe nutzen den Cache.
     */
    private function shouldForceRemoteRefresh(?bool $forceRefresh): bool
    {
        if ($forceRefresh !== null) {
            return $forceRefresh;
        }

        return PHP_SAPI !== 'cli' && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
    }

    /**
     * @param array<string|int, mixed> $plugins
     * @return array<string, string>
     */
    private function collectInstalledPluginVersions(array $plugins): array
    {
        $versions = [];
        foreach ($plugins as $folder => $plugin) {
            if (IntegratedPluginService::isIntegrated((string) $folder)) {
                continue;
            }

            $versions[(string) $folder] = is_array($plugin) ? (string) ($plugin['version'] ?? '1.0.0') : '1.0.0';
        }

        return $versions;
    }

    /** @return array{slug:string,version:string,data:array<string,mixed>}|null */
    private function readActiveThemeState(): ?array
    {
        $themeSlug = ThemeManager::instance()->getActiveThemeSlug();
        $themeDir = rtrim((string) THEME_PATH, '/\\') . DIRECTORY_SEPARATOR . $themeSlug;
        $themeJsonFile = $themeDir . DIRECTORY_SEPARATOR . 'theme.json';

        if (!file_exists($themeJsonFile)) {
            return null;
        }

        $themeData = Json::decodeArray((string) file_get_contents($themeJsonFile), []);

        return [
            'slug' => $themeSlug,
            'version' => (string) ($themeData['version'] ?? '1.0.0'),
            'data' => $themeData,
        ];
    }
    
    /**
     * Check for theme updates
     */
    public function checkThemeUpdates(?bool $forceRefresh = null): array
    {
        $themeState = $this->readActiveThemeState();
        if ($themeState === null) {
            return [];
        }

        $themeSlug = $themeState['slug'];
        $themeData = $themeState['data'];
        $currentVersion = $themeData['version'] ?? '1.0.0';

        // Release-Prüfung 4.1.0 (PERF, blocking:1): Ergebnis je Theme-Version cachen.
        $cacheKey = self::buildThemeUpdateCacheKey($themeSlug, (string) $themeState['version'], MarketplaceEndpoints::themeIndexUrl());
        if (!$this->shouldForceRemoteRefresh($forceRefresh)) {
            $cached = $this->getCache($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        $this->remoteFetchFailed = false;
        $localUpdateData = [];
        $catalog = $this->loadThemeMarketplaceCatalog();
        $catalogEntry = $catalog[$themeSlug] ?? [];

        $updateInfo = array_replace($themeData, $localUpdateData, $catalogEntry);
        $updateUrl = $this->resolveAllowedUpdateUrl((string) ($updateInfo['update_url'] ?? ''));
        if ($updateUrl !== '') {
            $remoteUpdate = $this->fetchPluginUpdate($updateUrl) ?? [];
            $updateInfo = array_replace($updateInfo, $remoteUpdate);
        }

        $latestVersion = (string) ($updateInfo['version'] ?? $currentVersion);
        
        $updateAvailable = version_compare($latestVersion, $currentVersion, '>');
        $downloadUrl = $this->resolveAllowedUpdateUrl((string) ($updateInfo['download_url'] ?? ''));
        $sha256 = $this->resolveIntegrityHashValue($updateInfo);
        $purchaseUrl = $this->resolveAllowedUpdateUrl((string) ($updateInfo['purchase_url'] ?? ''));
        $isPaid = $this->normalizeBooleanValue($updateInfo['is_paid'] ?? false);
        
        $result = [
            'slug' => $themeSlug,
            'current_version' => $currentVersion,
            'latest_version' => $latestVersion,
            'update_available' => $updateAvailable,
            'changelog' => $this->normalizeChangelogText($updateInfo['changelog'] ?? $updateInfo['notes'] ?? ''),
            'download_url' => $downloadUrl,
            'purchase_url' => $purchaseUrl,
            'is_paid' => $isPaid,
            'price_amount' => (string) ($updateInfo['price_amount'] ?? $updateInfo['price'] ?? ''),
            'price_currency' => strtoupper((string) ($updateInfo['price_currency'] ?? 'EUR')),
            'sha256' => $sha256,
            'requires_cms' => (string) ($updateInfo['requires_cms'] ?? $updateInfo['min_cms_version'] ?? ''),
            'requires_php' => (string) ($updateInfo['requires_php'] ?? $updateInfo['min_php'] ?? ''),
            'install_supported' => $downloadUrl !== '' && $sha256 !== '',
            'manual_reason' => $this->buildIntegrityAwareMarketplaceReason($downloadUrl, $sha256, $purchaseUrl, $isPaid, 'Theme'),
        ];
        if ($this->remoteFetchFailed && !$updateAvailable) {
            $result['check_failed'] = true;
        }

        $this->setCache(
            $cacheKey,
            $result,
            $this->remoteFetchFailed ? self::REMOTE_CHECK_FAILURE_CACHE_DURATION : self::REMOTE_CHECK_CACHE_DURATION
        );

        return $result;
    }

    private function fetchMarketplaceJson(string $url, int $maxBytes = 1048576): ?array
    {
        if (!$this->isAllowedSensitiveRemoteUrl($url) || !$this->isSafeExternalUrl($url)) {
            $this->remoteFetchFailed = true;
            return null;
        }

        $response = $this->httpClient->get($url, [
            'timeout' => 10,
            'connectTimeout' => 5,
            'headers' => ['Accept: application/json'],
            'userAgent' => '365CMS-UpdateChecker/1.0',
            'allowedContentTypes' => ['application/json', 'text/plain'],
            'maxBytes' => $maxBytes,
        ]);

        if (!$response['success']) {
            $this->remoteFetchFailed = true;
            return null;
        }

        $data = Json::decode((string) ($response['body'] ?? ''), true, null);
        if (!is_array($data)) {
            $this->remoteFetchFailed = true;
        }

        return is_array($data) ? $data : null;
    }

    private function loadPluginMarketplaceCatalog(): array
    {
        $registryUrl = MarketplaceEndpoints::pluginIndexUrl();

        $data = $this->fetchMarketplaceJson($registryUrl);
        if (!is_array($data)) {
            return [];
        }

        $entries = is_array($data['plugins'] ?? null) ? $data['plugins'] : $data;
        if (!is_array($entries)) {
            return [];
        }

        return $this->normalizePluginCatalogEntries($entries, $this->resolveMarketplaceSourceBase(MarketplaceEndpoints::pluginBaseUrl(), $registryUrl));
    }

    private function normalizePluginCatalogEntries(array $entries, string $sourceBase): array
    {
        $catalog = [];

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $manifestData = $this->loadCatalogManifestData($entry, $sourceBase);
            $normalized = array_replace($entry, $manifestData);
            $slug = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($normalized['slug'] ?? '')));
            if ($slug === '') {
                continue;
            }

            $normalized['slug'] = $slug;
            $normalized['download_url'] = $this->resolveAllowedUpdateUrl((string) ($normalized['download_url'] ?? $normalized['package_url'] ?? $normalized['archive_url'] ?? ''), $sourceBase);
            $normalized['update_url'] = $this->resolveAllowedUpdateUrl((string) ($normalized['update_url'] ?? ''), $sourceBase);
            $normalized['purchase_url'] = $this->resolveAllowedUpdateUrl((string) ($normalized['purchase_url'] ?? $normalized['buy_url'] ?? $normalized['order_url'] ?? ''), $sourceBase);
            $catalog[$slug] = $normalized;
        }

        return $catalog;
    }

    private function loadThemeMarketplaceCatalog(): array
    {
        $catalogUrl = $this->resolveCatalogIndexUrl(MarketplaceEndpoints::themeIndexUrl());
        if ($catalogUrl === '') {
            return [];
        }

        $data = $this->fetchMarketplaceJson($catalogUrl);
        if (!is_array($data)) {
            return [];
        }

        return $this->normalizeThemeCatalogEntries($data, $this->resolveMarketplaceSourceBase(MarketplaceEndpoints::themeBaseUrl(), $catalogUrl));
    }

    private function normalizeThemeCatalogEntries(array $data, string $sourceBase): array
    {
        $entries = [];

        if (isset($data['themes']) && is_array($data['themes'])) {
            $entries = $data['themes'];
        } elseif (array_is_list($data)) {
            $entries = $data;
        }

        $catalog = [];

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $manifestData = $this->loadCatalogManifestData($entry, $sourceBase);
            $normalized = array_replace($entry, $manifestData);
            $slug = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($normalized['slug'] ?? '')));
            if ($slug === '') {
                continue;
            }

            $normalized['slug'] = $slug;
            $normalized['download_url'] = $this->resolveAllowedUpdateUrl((string) ($normalized['download_url'] ?? $normalized['package_url'] ?? $normalized['archive_url'] ?? ''), $sourceBase);
            $normalized['update_url'] = $this->resolveAllowedUpdateUrl((string) ($normalized['update_url'] ?? ''), $sourceBase);
            $normalized['purchase_url'] = $this->resolveAllowedUpdateUrl((string) ($normalized['purchase_url'] ?? $normalized['buy_url'] ?? $normalized['order_url'] ?? ''), $sourceBase);
            $catalog[$slug] = $normalized;
        }

        return $catalog;
    }

    private function loadCatalogManifestData(array $entry, string $sourceBase): array
    {
        $manifest = trim((string) ($entry['manifest'] ?? ''));
        if ($manifest === '') {
            return [];
        }

        $manifestUrl = $this->resolveAllowedUpdateUrl($manifest, $sourceBase);
        if ($manifestUrl !== '') {
            return $this->fetchMarketplaceJson($manifestUrl, 512 * 1024) ?? [];
        }

        return [];
    }

    private function resolveAllowedUpdateUrl(string $value, string $baseUrl = ''): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $normalizedAbsoluteUrl = $this->normalizeSensitiveRemoteUrl($value);
        if ($normalizedAbsoluteUrl !== '') {
            return $normalizedAbsoluteUrl;
        }

        if ($baseUrl !== '') {
            return $this->resolveAllowedRelativeUpdateUrl($baseUrl, $value);
        }

        return '';
    }

    private function resolveAllowedRelativeUpdateUrl(string $baseUrl, string $relativePath): string
    {
        $normalizedBaseUrl = $this->normalizeSensitiveRemoteUrl($baseUrl);
        $normalizedRelativePath = $this->normalizeRelativeUpdatePath($relativePath);

        if ($normalizedBaseUrl === '' || $normalizedRelativePath === '') {
            return '';
        }

        $resolved = rtrim($normalizedBaseUrl, '/') . '/' . $normalizedRelativePath;

        return $this->normalizeSensitiveRemoteUrl($resolved);
    }

    /**
     * Basis für relative Katalog-URLs: konfigurierte Marketplace-Basis,
     * sonst das Verzeichnis des Index-Feeds.
     */
    private function resolveMarketplaceSourceBase(string $configuredBaseUrl, string $indexUrl): string
    {
        $base = $this->normalizeSensitiveRemoteUrl(rtrim($configuredBaseUrl, '/'));

        return $base !== '' ? $base : $this->resolveBaseUrl($indexUrl);
    }

    private function resolveCatalogIndexUrl(string $baseUrl): string
    {
        $normalizedBaseUrl = $this->normalizeSensitiveRemoteUrl($baseUrl);
        if ($normalizedBaseUrl === '') {
            return '';
        }

        $path = (string) parse_url($normalizedBaseUrl, PHP_URL_PATH);
        if (str_ends_with(strtolower($path), '.json')) {
            return $normalizedBaseUrl;
        }

        return $this->normalizeSensitiveRemoteUrl(rtrim($normalizedBaseUrl, '/') . '/index.json');
    }

    private function resolveBaseUrl(string $url): string
    {
        $url = $this->normalizeSensitiveRemoteUrl($url);
        if ($url === '') {
            return '';
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return '';
        }

        $scheme = (string) ($parts['scheme'] ?? '');
        $host = (string) ($parts['host'] ?? '');
        if ($scheme === '' || $host === '') {
            return '';
        }

        $path = (string) ($parts['path'] ?? '');
        $directory = preg_replace('~/[^/]+$~', '', $path) ?? '';

        return $scheme . '://' . $host . $directory;
    }

    private function normalizeSensitiveRemoteUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return '';
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $path = (string) ($parts['path'] ?? '/');
        $query = (string) ($parts['query'] ?? '');

        if ($scheme !== 'https' || $host === '') {
            return '';
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return '';
        }

        if ($port !== null && $port !== 443) {
            return '';
        }

        if (!$this->isAllowedSensitiveRemoteHost($host)) {
            return '';
        }

        $path = $path === '' ? '/' : $path;
        if ($this->containsDisallowedUrlSegments($path) || preg_match('/[\x00-\x1F\x7F]/', $query) === 1) {
            return '';
        }

        $normalizedUrl = $scheme . '://' . $host . $path;
        if ($query !== '') {
            $normalizedUrl .= '?' . $query;
        }

        return $normalizedUrl;
    }

    private function normalizeRelativeUpdatePath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        $path = ltrim($path, '/');

        if ($path === '' || strlen($path) > 255 || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return '';
        }

        $segments = array_values(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== ''));
        if ($segments === []) {
            return '';
        }

        foreach ($segments as $segment) {
            if ($segment === '.' || $segment === '..') {
                return '';
            }
        }

        return implode('/', $segments);
    }

    private function containsDisallowedUrlSegments(string $path): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return true;
        }

        $segments = explode('/', str_replace('\\', '/', $path));
        foreach ($segments as $segment) {
            $decodedSegment = rawurldecode($segment);
            if ($decodedSegment === '.' || $decodedSegment === '..') {
                return true;
            }
        }

        return false;
    }

    private function resolveIntegrityHashValue(array $data): string
    {
        foreach (['sha256', 'checksum_sha256'] as $key) {
            $value = strtolower(trim((string) ($data[$key] ?? '')));
            if ($value !== '' && preg_match('/^[0-9a-f]{64}$/', $value) === 1) {
                return $value;
            }
        }

        return '';
    }

    private function normalizeBooleanValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (!is_scalar($value)) {
            return false;
        }

        $normalized = strtolower(trim((string) $value));

        return in_array($normalized, ['1', 'true', 'yes', 'ja', 'paid'], true);
    }

    private function normalizeChangelogText(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }

        if (is_array($value)) {
            $lines = [];

            foreach ($value as $key => $entry) {
                if (is_string($entry)) {
                    $lines[] = is_string($key) ? $key . ': ' . $entry : $entry;
                }
            }

            return implode("\n", $lines);
        }

        return '';
    }

    private function normalizeChangelogList(mixed $value): array
    {
        if (is_string($value)) {
            return $this->parseChangelog($value);
        }

        if (is_array($value)) {
            $items = [];

            foreach ($value as $key => $entry) {
                if (is_string($entry)) {
                    $items[] = is_string($key) ? $key . ': ' . $entry : $entry;
                }
            }

            return $items;
        }

        return [];
    }

    private function buildMarketplaceReason(string $downloadUrl, string $purchaseUrl, bool $isPaid, string $type): string
    {
        if ($isPaid && $purchaseUrl !== '') {
            return $type . ' ist kostenpflichtig und wird über den Marketplace angefragt oder gekauft.';
        }

        if ($downloadUrl === '') {
            return 'Keine direkte Download-URL im Marketplace hinterlegt.';
        }

        return '';
    }

    private function buildIntegrityAwareMarketplaceReason(string $downloadUrl, string $sha256, string $purchaseUrl, bool $isPaid, string $type): string
    {
        $reason = $this->buildMarketplaceReason($downloadUrl, $purchaseUrl, $isPaid, $type);
        if ($reason !== '') {
            return $reason;
        }

        return $sha256 === ''
            ? 'Automatische Installation benötigt eine gültige SHA-256-Prüfsumme im Update-Manifest.'
            : '';
    }
    
    /**
     * C-11: Fetch data from GitHub API via cURL (ersetzt @file_get_contents)
     *
     * Verwendet cURL mit:
     * - Timeout (Verbindung + Transfer)
     * - TLS-Verifikation (CURLOPT_SSL_VERIFYPEER)
     * - Kein SSRF: nur absolute HTTPS-URLs zu github.com erlaubt
     */
    private function fetchGitHubData(string $url): ?array
    {
        if (!$this->isAllowedGitHubApiUrl($url)) {
            Logger::instance()->withChannel('updates.service')->warning('Invalid GitHub API URL rejected.', [
                'url' => $url,
            ]);
            return null;
        }

        if (!$this->isSafeExternalUrl($url)) {
            Logger::instance()->withChannel('updates.service')->warning('GitHub API URL was blocked by SSRF guard.', [
                'url' => $url,
            ]);
            return null;
        }

        $response = $this->httpClient->get($url, [
            'timeout' => 10,
            'connectTimeout' => 5,
            'userAgent' => '365CMS-UpdateChecker/1.0',
            'headers' => ['Accept: application/vnd.github.v3+json'],
            'allowedContentTypes' => ['application/json'],
            'maxBytes' => 2097152,
        ]);

        if (!$response['success']) {
            Logger::instance()->withChannel('updates.service')->warning('GitHub API request failed.', [
                'url' => $url,
                'error' => (string) ($response['error'] ?? 'unbekannt'),
            ]);
            return null;
        }

        $data = Json::decode((string) ($response['body'] ?? ''), true, null);

        if (!is_array($data)) {
            Logger::instance()->withChannel('updates.service')->warning('GitHub API returned invalid JSON.', [
                'url' => $url,
            ]);
            return null;
        }

        return $data;
    }

    private function isAllowedGitHubApiUrl(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with($url, 'https://')) {
            return false;
        }

        $baseUrl = rtrim($this->githubApi, '/');
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL) || !str_starts_with($baseUrl, 'https://')) {
            $baseUrl = self::DEFAULT_GITHUB_API;
        }

        $targetParts = parse_url($url);
        $baseParts = parse_url($baseUrl);

        if (!is_array($targetParts) || !is_array($baseParts)) {
            return false;
        }

        $targetHost = strtolower((string)($targetParts['host'] ?? ''));
        $baseHost = strtolower((string)($baseParts['host'] ?? ''));
        if ($targetHost === '' || $baseHost === '' || $targetHost !== $baseHost) {
            return false;
        }

        $targetScheme = strtolower((string)($targetParts['scheme'] ?? ''));
        $baseScheme = strtolower((string)($baseParts['scheme'] ?? ''));
        if ($targetScheme !== 'https' || $baseScheme !== 'https') {
            return false;
        }

        $targetPort = (int)($targetParts['port'] ?? 443);
        $basePort = (int)($baseParts['port'] ?? 443);
        if ($targetPort !== $basePort) {
            return false;
        }

        $basePath = rtrim((string)($baseParts['path'] ?? ''), '/');
        $targetPath = (string)($targetParts['path'] ?? '');

        if ($basePath !== '' && !str_starts_with($targetPath, $basePath . '/')) {
            return $targetPath === $basePath;
        }

        return true;
    }

    /**
     * M-20: Prüft ob eine IP-Adresse zu privaten / reservierten Bereichen gehört.
     *
     * Abgedeckt:
     *  - Loopback        127.0.0.0/8, ::1
     *  - Link-Local      169.254.0.0/16, fe80::/10
     *  - Private (RFC1918) 10.x, 172.16-31.x, 192.168.x
     *  - Unique Local    fc00::/7
     *  - Site-Local      fec0::/10 (Audit 4.3 REST-08)
     *  - Multicast       224.0.0.0/4, ff00::/8
     *
     * @param  string $ip  V4 oder V6 Adresse
     * @return bool        true = privat/reserviert, false = öffentlich
     */
    private function isPrivateOrReservedIp(string $ip): bool
    {
        return HttpClient::isNonPublicIp($ip);
    }

    /**
     * M-20: SSRF-Guard – löst Hostname auf und prüft ob die IP privat/reserviert ist.
     *
     * @param  string $url  Vollständige HTTPS-URL
     * @return bool         true = URL ist sicher, false = URL blockiert
     */
    private function isSafeExternalUrl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (empty($host)) {
            return false;
        }

        $host = strtolower((string) $host);

        if (in_array($host, ['localhost', 'localhost.localdomain', 'ip6-localhost', 'ip6-loopback'], true)) {
            return false;
        }

        $resolvedIps = $this->resolveHostIps($host);
        if ($resolvedIps === []) {
            Logger::instance()->withChannel('updates.service')->warning('External update host could not be resolved and was blocked.', [
                'host' => $host,
            ]);
            return false;
        }

        foreach ($resolvedIps as $ip) {
            if ($ip !== '' && $this->isPrivateOrReservedIp($ip)) {
                Logger::instance()->withChannel('updates.service')->warning('External update host resolved to a private or reserved IP and was blocked.', [
                    'host' => $host,
                    'ip' => $ip,
                ]);
                return false;
            }
        }

        return true;
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, blocking:2): nutzt die gemerkte Auflösung des HTTP-Clients. Die Vorabprüfung
     * und das Pinning im Client lösen denselben Host damit nur noch einmal je Prozess und Minute auf.
     *
     * @return string[]
     */
    private function resolveHostIps(string $host): array
    {
        return HttpClient::resolveHostAddresses($host);
    }

    /**
     * C-11: Fetch plugin update information via cURL (ersetzt @file_get_contents)
     * M-20: SSRF-Guard mit Private-IP-Blockliste
     */
    private function fetchPluginUpdate(string $url): ?array
    {
        if (!$this->isAllowedSensitiveRemoteUrl($url)) {
            Logger::instance()->withChannel('updates.service')->warning('Plugin/theme update URL is outside the allowed hosts.', [
                'url' => $url,
            ]);
            return null;
        }

        // M-20: Prüfen ob der Hostname auf eine private/reservierte IP auflöst (SSRF-Schutz)
        if (!$this->isSafeExternalUrl($url)) {
            Logger::instance()->withChannel('updates.service')->warning('Plugin/theme update URL was blocked by SSRF guard.', [
                'url' => $url,
            ]);
            $this->remoteFetchFailed = true;
            return null;
        }

        $response = $this->httpClient->get($url, [
            'timeout' => 10,
            'connectTimeout' => 5,
            'headers' => ['Accept: application/json'],
            'userAgent' => '365CMS-UpdateChecker/1.0',
            'allowedContentTypes' => ['application/json'],
            'maxBytes' => 1048576,
        ]);

        if (!$response['success']) {
            Logger::instance()->withChannel('updates.service')->warning('Plugin/theme update request failed.', [
                'url' => $url,
                'error' => (string) ($response['error'] ?? 'unbekannt'),
            ]);
            $this->remoteFetchFailed = true;
            return null;
        }

        $data = Json::decode((string) ($response['body'] ?? ''), true, null);
        if (!is_array($data)) {
            // Release-Prüfung 4.1.0 (PERF, blocking:1): Fehlschlag nur kurz cachen.
            $this->remoteFetchFailed = true;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * C-10: SHA-256-Verifikation für heruntergeladene Dateien (Plugin/Theme)
     *
     * Wird beim Marketplace-Download aufgerufen, sobald eine Datei lokal gespeichert ist.
     * Der erwartete Hash steht im update.json des Anbieters (Feld: sha256).
     *
     * @param  string $filePath     Absoluter Pfad zur heruntergeladenen Datei
     * @param  string $expectedHash Erwarteter SHA-256-Hash (aus update.json/API-Response)
     * @return bool   true = Datei ist integer, false = Hash-Mismatch oder Datei fehlt
     */
    public function verifyDownloadIntegrity(string $filePath, string $expectedHash): bool
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            Logger::instance()->withChannel('updates.service')->warning('Downloaded update file is missing or unreadable.', [
                'file_path' => $filePath,
            ]);
            return false;
        }

        if (!preg_match('/^[0-9a-f]{64}$/i', $expectedHash)) {
            Logger::instance()->withChannel('updates.service')->warning('Expected update hash has an invalid format.', [
                'file_path' => $filePath,
            ]);
            return false;
        }

        $actualHash = hash_file('sha256', $filePath);

        if ($actualHash === false) {
            Logger::instance()->withChannel('updates.service')->warning('Downloaded update hash could not be calculated.', [
                'file_path' => $filePath,
            ]);
            return false;
        }

        $match = hash_equals(strtolower($expectedHash), $actualHash);

        if (!$match) {
            Logger::instance()->withChannel('updates.service')->warning('Downloaded update hash does not match the expected checksum.', [
                'file' => basename($filePath),
                'expected_hash' => $expectedHash,
                'actual_hash' => $actualHash,
            ]);
        }

        return $match;
    }
    
    /**
     * Parse changelog from release notes
     */
    private function parseChangelog(string $body): array
    {
        $lines = explode("\n", $body);
        $changelog = [];
        
        foreach ($lines as $line) {
            $line = trim($line);
            
            // Match lines starting with - or * (bullet points)
            if (preg_match('/^[-*]\s+(.+)/', $line, $matches)) {
                $changelog[] = trim($matches[1]);
            }
        }
        
        return $changelog;
    }
    
    /**
     * Get update history (REAL DATA)
     */
    public function getUpdateHistory(int $limit = 20): array
    {
        try {
            $limit = max(1, min(100, $limit));
            $stmt = $this->db->prepare("
                SELECT option_value FROM {$this->db->getPrefix()}settings
                WHERE option_name LIKE 'update_log_%'
                ORDER BY option_name DESC
                LIMIT ?
            ");
            
            if (!$stmt) {
                return [];
            }
            
            $stmt->bindValue(1, $limit, \PDO::PARAM_INT);
            $stmt->execute();
            
            $history = [];
            while ($row = $stmt->fetch(\PDO::FETCH_OBJ)) {
                $data = Json::decode($row->option_value ?? null, true, null);
                if (is_array($data)) {
                    $history[] = $data;
                }
            }

            return $this->enrichUpdateHistoryEntries($history);
        } catch (\Exception $e) {
            Logger::instance()->withChannel('updates.service')->warning('Update history could not be loaded.', [
                'limit' => $limit,
                'exception' => $e,
            ]);
            return [];
        }
    }

    public function clearUpdateHistory(): int
    {
        try {
            $statement = $this->db->execute(
                "DELETE FROM {$this->db->getPrefix()}settings WHERE option_name LIKE ?",
                ['update_log_%']
            );

            return $statement->rowCount();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('updates.service')->warning('Update history could not be cleared.', [
                'exception' => $e,
            ]);

            return 0;
        }
    }
    
    /**
     * H-19: Plugin/Theme/Core-Update herunterladen und staging-basiert installieren.
     *
     * Ablauf:
     *  1. Download der ZIP-Datei in einen temporären Pfad
     *  2. SHA-256-Prüfsumme verifizieren (Abbruch bei Mismatch); beim Core zusätzlich Version (kein Downgrade) und
     *     Ed25519-Signatur prüfen (42X-06) – beides vor dem Öffnen des Archivs
     *  3. ZIP in ein Staging-Verzeichnis extrahieren und Paketwurzel bestimmen
     *  4. Ziel per atomarem Directory-Swap oder per Rollback-fähigem Inhalts-Swap austauschen
     *  5. Temporäre Artefakte löschen
     *
     * @param  string $downloadUrl  HTTPS-URL zur ZIP-Datei
     * @param  string $sha256       Erwartete SHA-256-Prüfsumme (Pflicht: ohne gültigen Wert bricht die Installation ab)
     * @param  string $targetDir    Absoluter Ziel-Pfad (z. B. PLUGIN_PATH . 'my-plugin/')
     * @param  string $type         'plugin' | 'theme' | 'core' für Logging
     * @param  string $name         Name des Pakets für Logging
     * @param  string $version      Neue Versionsnummer (Core: Teil der signierten Nachricht)
     * @param  list<array{scheme?: string, key_id?: string, signature?: string}> $signatures Signaturen aus dem Core-Manifest
     *         (UpdateSignatureVerifier::extractSignatures()); nur für `core` ausgewertet
     * @return array{success: bool, message: string, sha256_verified: bool, signature_verified?: bool, own_files?: array<string, mixed>}
     */
    public function downloadAndInstallUpdate(
        string $downloadUrl,
        string $sha256,
        string $targetDir,
        string $type,
        string $name,
        string $version,
        array $signatures = []
    ): array {
        $sha256 = strtolower(trim($sha256));
        if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
            return $this->failInstallResult(
                'updates.install.integrity_hash_missing',
                'Automatische Updates benötigen eine gültige SHA-256-Prüfsumme.',
                ['type' => $type, 'name' => $name, 'version' => $version]
            );
        }

        if (!$this->isAllowedSensitiveRemoteUrl($downloadUrl)) {
            return $this->failInstallResult(
                'updates.install.invalid_download_host',
                'Download-Quelle für das Update ist nicht erlaubt.',
                ['type' => $type, 'name' => $name, 'download_url' => $downloadUrl]
            );
        }

        if (!$this->isSafeExternalUrl($downloadUrl)) {
            return $this->failInstallResult(
                'updates.install.unsafe_download_url',
                'Download-Quelle für das Update konnte nicht verifiziert werden.',
                ['type' => $type, 'name' => $name, 'download_url' => $downloadUrl]
            );
        }

        if (!extension_loaded('zip')) {
            return $this->failInstallResult(
                'updates.install.zip_extension_missing',
                'ZIP-Unterstützung ist auf diesem System nicht verfügbar.',
                ['type' => $type, 'name' => $name]
            );
        }

        $targetDir = rtrim($targetDir, '/\\');
        if ($targetDir === '') {
            return $this->failInstallResult(
                'updates.install.invalid_target',
                'Update-Zielverzeichnis ist ungültig.',
                ['type' => $type, 'name' => $name]
            );
        }

        if (!$this->isAllowedInstallTarget($targetDir, $type)) {
            return $this->failInstallResult(
                'updates.install.target_blocked',
                'Update-Ziel liegt außerhalb der erlaubten Installationspfade.',
                ['type' => $type, 'name' => $name, 'target_dir' => $targetDir]
            );
        }

        $targetParentDir = dirname($targetDir);
        if ($targetParentDir === '' || $targetParentDir === '.' || $targetParentDir === DIRECTORY_SEPARATOR) {
            return $this->failInstallResult(
                'updates.install.target_not_stageable',
                'Update-Ziel kann nicht sicher vorbereitet werden.',
                ['type' => $type, 'name' => $name, 'target_dir' => $targetDir]
            );
        }

        if (!is_dir($targetParentDir) && !mkdir($targetParentDir, 0755, true)) {
            return $this->failInstallResult(
                'updates.install.parent_create_failed',
                'Update-Arbeitsverzeichnis konnte nicht vorbereitet werden.',
                ['type' => $type, 'name' => $name, 'target_parent' => $targetParentDir]
            );
        }

        $lockHandle = null;
        $tmpFile = '';
        $stagingRoot = '';
        $backupPath = '';
        $installationCompleted = false;
        $maintenanceLockFile = '';
        $this->ownFiles = ['stays' => [], 'folder' => null, 'kept' => ''];

        try {
            $lockHandle = $this->acquireInstallLock();

            // 4.3.4 (INFO-4): Ein unterbrochener Core-Tausch muss erst aufgelöst werden; sonst mischte ein neuer Lauf zwei
            // halbe Stände. Danach Reste abgebrochener Läufe unter der Sperre aufräumen (NEW-UM-02).
            if ($type === 'core' && is_file(self::swapJournalPath())) {
                throw new \RuntimeException(self::SWAP_JOURNAL_PENDING_MESSAGE);
            }
            $this->cleanupUpdateWorkdirs();

            // Temporäre Datei erstellen (eigene .zip-Benennung, kein tempnam-Leak)
            $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR
                . '365cms_upd_' . bin2hex(random_bytes(8)) . '.zip';
            $stagingRoot = $this->createAdjacentTemporaryDirectory($targetParentDir, '365cms_upd_stage_');
            $backupPath = $this->buildAdjacentTemporaryPath($targetParentDir, '365cms_upd_backup_');

            $response = $this->httpClient->get($downloadUrl, [
                'timeout' => 120,
                'connectTimeout' => 10,
                'headers' => ['Accept: application/zip, application/octet-stream'],
                'userAgent' => '365CMS-Updater/1.0',
                'allowedContentTypes' => ['application/zip', 'application/octet-stream', 'application/x-zip-compressed'],
                'maxBytes' => 268435456,
            ]);

            if (!$response['success']) {
                throw new \RuntimeException('Download-Fehler: ' . (string) ($response['error'] ?? 'unbekannt'));
            }

            $responseBody = (string) ($response['body'] ?? '');
            if ($responseBody === '') {
                throw new \RuntimeException('Update-Download war leer.');
            }

            if (file_put_contents($tmpFile, $responseBody, LOCK_EX) === false) {
                throw new \RuntimeException('Temporäre Datei nicht beschreibbar: ' . $tmpFile);
            }

            // Prüfsumme, Version und Signatur vor dem ersten Zugriff auf das Archiv (42X-06).
            $packageCheck = $this->verifyPackageBeforeExtraction($tmpFile, $sha256, $type, $name, $version, $signatures);
            if ($packageCheck['rejected'] !== null) {
                if (file_exists($tmpFile)) { unlink($tmpFile); }
                return $packageCheck['rejected'];
            }
            $sha256Verified = true;

            // ZIP extrahieren. Das Zielverzeichnis entsteht erst beim Tausch (4.4.6): Vorher angelegt, blieb es nach einem
            // Fehlschlag leer liegen, und jeder weitere Versuch endete mit „ist bereits installiert“.
            $zip = new \ZipArchive();
            $zipResult = $zip->open($tmpFile);
            if ($zipResult !== true) {
                throw new \RuntimeException('ZIP konnte nicht geöffnet werden (Fehlercode: ' . $zipResult . ')');
            }

            if (!$this->validateZipEntries($zip)) {
                $zip->close();
                throw new \RuntimeException('Update-Paket enthält ungültige oder unsichere Pfade.');
            }

            $extractRoot = $stagingRoot . DIRECTORY_SEPARATOR . self::UPDATE_STAGE_PACKAGE_DIR;
            if (!mkdir($extractRoot, 0755) && !is_dir($extractRoot)) {
                $zip->close();
                throw new \RuntimeException('Update-Paket konnte nicht in das Staging-Verzeichnis entpackt werden.');
            }

            if (!$zip->extractTo($extractRoot)) {
                $zip->close();
                throw new \RuntimeException('Update-Paket konnte nicht in das Staging-Verzeichnis entpackt werden.');
            }

            try {
                $this->assertExtractedEntriesComplete($zip, $extractRoot);
            } finally {
                $zip->close();
            }
            $this->clampFutureTimes($extractRoot);

            $installSource = $this->resolveSafeStagedDirectory($stagingRoot, $this->detectExtractedInstallRoot($extractRoot));
            if ($installSource === '') {
                throw new \RuntimeException('Update-Paket enthält keine sichere Staging-Struktur.');
            }

            if (!$this->directoryHasContents($installSource)) {
                throw new \RuntimeException('Update-Paket enthält keine installierbaren Dateien.');
            }
            $this->assertInstallSourceSafe($installSource, $type);

            if ($type === 'core') {
                // Während des Tauschs keine Anfragen in die halb getauschte Installation laufen lassen.
                ignore_user_abort(true);
                if (function_exists('set_time_limit')) {
                    set_time_limit(300);
                }
                $maintenanceLockFile = $this->setMaintenanceLock();
                $this->pendingSwapJournal = [
                    'from_version' => defined('CMS_VERSION') ? (string) CMS_VERSION : Version::CURRENT,
                    'to_version' => $version,
                    'stage' => rtrim($stagingRoot, '/\\'),
                ];
            }

            if ($this->canUseAtomicDirectorySwap($type, $targetDir)) {
                $this->swapDirectoryAtomically($installSource, $targetDir, $backupPath, $type);
            } else {
                $this->swapDirectoryContentsWithRollback($installSource, $targetDir, $backupPath, $type);
            }
            $installationCompleted = true;

            // Alten Bytecode und Stat-/Realpath-Cache verwerfen, bevor die Sperre fällt.
            clearstatcache(true);
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }

            // Temporäre Datei löschen
            if (file_exists($tmpFile)) { unlink($tmpFile); } // M-03

            // Update protokollieren
            $this->logUpdate($type, $name, $version);
            if ($type === 'core') {
                $this->clearCacheEntry('core_update_check');
            }
            $this->notify('cms_update_installed', $type, $name, $version);
            $ownFilesMessage = $this->reportOwnFiles($type, $name, $version);

            return [
                'success' => true,
                'message' => "Update {$name} v{$version} erfolgreich installiert." . ($ownFilesMessage !== '' ? ' ' . $ownFilesMessage : ''),
                'sha256_verified' => $sha256Verified,
                'signature_verified' => $packageCheck['signature_verified'],
                'own_files' => $this->ownFiles,
            ];

        } catch (\Throwable $e) {
            if (file_exists($tmpFile)) { unlink($tmpFile); } // M-03
            $message = match (true) {
                str_contains($e->getMessage(), 'automatische Wiederherstellung ist unvollständig') => 'Update konnte nicht vollständig zurückgerollt werden. Das Recovery-Verzeichnis wurde erhalten; bitte die CMS-Logs prüfen.',
                $e->getMessage() === self::INSTALL_LOCK_BUSY_MESSAGE => self::INSTALL_LOCK_BUSY_MESSAGE,
                $e->getMessage() === self::SWAP_JOURNAL_PENDING_MESSAGE => self::SWAP_JOURNAL_PENDING_MESSAGE,
                default => 'Update konnte nicht installiert werden.',
            };

            return $this->failInstallResult(
                'updates.install.failed',
                $message,
                [
                    'type' => $type,
                    'name' => $name,
                    'version' => $version,
                    'target_dir' => $targetDir,
                    'download_url' => $downloadUrl,
                ],
                $e
            );
        } finally {
            if (is_file($tmpFile)) {
                unlink($tmpFile);
            }

            $this->pendingSwapJournal = null;
            // INFO-4: Bei unvollständigem Rückfall bleibt das Journal liegen; update-recover.php braucht dann das Staging.
            if ($stagingRoot !== '' && is_dir($stagingRoot) && !$this->swapJournalReferences($stagingRoot)) {
                $this->removeDirectory($stagingRoot);
            }

            if ($installationCompleted && $this->ownFiles['kept'] === '' && $backupPath !== '' && is_dir($backupPath)) {
                $this->removeDirectory($backupPath);
            }

            if ($maintenanceLockFile !== '' && is_file($maintenanceLockFile) && !@unlink($maintenanceLockFile)) {
                Logger::instance()->withChannel('updates.service')->error('Update maintenance lock could not be removed.', [
                    'path' => $maintenanceLockFile,
                ]);
            }
            clearstatcache(true);

            $this->releaseInstallLock($lockHandle);
        }
    }

    /**
     * Prüfungen der heruntergeladenen Datei, bevor das Archiv geöffnet oder entpackt wird.
     *
     * Alle Typen: SHA-256 gegen den Manifestwert. Core zusätzlich (42X-06): Die Version muss neuer als die installierte
     * sein (eine alte, echt signierte Version ist so kein Downgrade-Weg) und die Ed25519-Signatur muss im Modus
     * `enforce` zu Paket, Version und tatsächlicher Prüfsumme passen. Plugins und Themes werden (noch) nicht signiert.
     *
     * @param list<array{scheme?: string, key_id?: string, signature?: string}> $signatures
     * @return array{rejected: ?array{success: bool, message: string, sha256_verified: bool}, signature_verified: bool}
     */
    private function verifyPackageBeforeExtraction(string $packageFile, string $sha256, string $type, string $name, string $version, array $signatures): array
    {
        if (!$this->verifyDownloadIntegrity($packageFile, $sha256)) {
            // 4.3.0 (W3.3): auch diese Ablehnung läuft nicht über `failInstallResult()`, gehört aber zu `update.failed`.
            $this->notify('cms_update_install_failed', 'updates.install.integrity_mismatch', $type);
            return [
                'rejected' => ['success' => false, 'message' => 'SHA-256-Prüfsumme stimmt nicht überein! Update abgebrochen.', 'sha256_verified' => false],
                'signature_verified' => false,
            ];
        }

        if ($type !== 'core') {
            return ['rejected' => null, 'signature_verified' => false];
        }

        $installedVersion = defined('CMS_VERSION') ? (string) CMS_VERSION : Version::CURRENT;
        if (!version_compare($version, $installedVersion, '>')) {
            return [
                'rejected' => $this->failInstallResult(
                    'updates.install.core_not_newer',
                    'Update abgebrochen: Das Core-Paket ist nicht neuer als die installierte Version ' . $installedVersion . '.',
                    ['type' => $type, 'name' => $name, 'version' => $version, 'installed_version' => $installedVersion]
                ),
                'signature_verified' => false,
            ];
        }

        $actualSha256 = strtolower((string) hash_file('sha256', $packageFile));
        $verdict = UpdateSignatureVerifier::fromEnvironment()->evaluate(
            UpdateSignatureVerifier::CORE_PACKAGE,
            UpdateSignatureVerifier::TYPE_UPDATE,
            $version,
            $actualSha256,
            $signatures
        );
        $context = [
            'type' => $type,
            'name' => $name,
            'version' => $version,
            'signature_mode' => $verdict['mode'],
            'signature_status' => $verdict['status'],
            'key_id' => $verdict['key_id'],
            'package_sha256' => $actualSha256,
        ];

        if (!$verdict['accepted']) {
            return [
                'rejected' => $this->failInstallResult(
                    'updates.install.signature_rejected',
                    'Update abgebrochen: ' . $verdict['message'],
                    $context
                ),
                'signature_verified' => false,
            ];
        }

        if ($verdict['verified']) {
            \CMS\AuditLogger::instance()->log(
                \CMS\AuditLogger::CAT_SYSTEM,
                'updates.install.signature_verified',
                'Signatur des Core-Pakets ' . $version . ' geprüft (Schlüssel ' . $verdict['key_id'] . ').',
                'updates',
                null,
                $context,
                'info'
            );
        } else {
            Logger::instance()->withChannel('updates.service')->warning('Core update package installed without a verified signature.', $context);
            \CMS\AuditLogger::instance()->log(
                \CMS\AuditLogger::CAT_SYSTEM,
                'updates.install.signature_unverified',
                'Core-Paket ' . $version . ' ohne gültige Signatur installiert (Modus ' . $verdict['mode'] . '): ' . $verdict['message'],
                'updates',
                null,
                $context,
                'warning'
            );
        }

        return ['rejected' => null, 'signature_verified' => $verdict['verified']];
    }

    /** Setzt die Update-Sperre für die Einstiegsdateien und liefert ihren Pfad. */
    private function setMaintenanceLock(): string
    {
        $lockFile = rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::UPDATE_MAINTENANCE_LOCK);
        $lockDirectory = dirname($lockFile);
        if (!is_dir($lockDirectory) && !mkdir($lockDirectory, 0755, true) && !is_dir($lockDirectory)) {
            throw new \RuntimeException('Update-Sperrverzeichnis konnte nicht vorbereitet werden.');
        }

        if (file_put_contents($lockFile, (string) (time() + self::UPDATE_MAINTENANCE_LOCK_TTL), LOCK_EX) === false) {
            // Audit 4.2.0 (AP-09, TMP-AP09-1): Scheitert das Schreiben (Datenträger voll, Quota), bleibt sonst eine leere
            // Sperrdatei liegen. Die Einstiegsdateien werten eine leere Sperre als 60 Minuten gültig: Die Seite stand nach
            // dem abgebrochenen Update eine Stunde auf 503, obwohl nichts getauscht wurde.
            @unlink($lockFile);
            clearstatcache(true, $lockFile);
            throw new \RuntimeException('Update-Sperre konnte nicht gesetzt werden: ' . $lockFile);
        }

        return $lockFile;
    }

    /**
     * Log update
     */
    public function logUpdate(string $type, string $name, string $version): bool
    {
        $userId = isset($_SESSION['user_id']) ? max(0, (int) $_SESSION['user_id']) : 0;
        $userDisplayName = trim((string) ($_SESSION['user_display_name'] ?? ''));
        $username = trim((string) ($_SESSION['username'] ?? ''));
        $userRole = $this->normalizeUpdateHistoryRoleSlug((string) ($_SESSION['user_role'] ?? ''));

        $logEntry = [
            'type' => $type,
            'name' => $name,
            'version' => $version,
            'timestamp' => date('Y-m-d H:i:s'),
            'user' => $userId > 0 ? $userId : 'System',
            'user_id' => $userId > 0 ? $userId : null,
            'user_display_name' => $userDisplayName,
            'username' => $username,
            'user_role' => $userRole,
        ];
        
        $optionName = sprintf(
            'update_log_%s_%06d_%s',
            date('YmdHis'),
            (int) ((microtime(true) - floor(microtime(true))) * 1000000),
            bin2hex(random_bytes(2))
        );
        
        try {
            return $this->db->insert('settings', [
                'option_name' => $optionName,
                'option_value' => json_encode($logEntry),
                'autoload' => 0,
            ]) !== false;
        } catch (\Exception $e) {
            Logger::instance()->withChannel('updates.service')->warning('Update metadata could not be persisted.', [
                'type' => $type,
                'name' => $name,
                'version' => $version,
                'exception' => $e,
            ]);
            return false;
        }
    }

    /**
     * @param array<int, array<string, mixed>> $history
     * @return array<int, array<string, mixed>>
     */
    private function enrichUpdateHistoryEntries(array $history): array
    {
        if ($history === []) {
            return [];
        }

        $userMap = $this->loadUpdateHistoryUserMap($history);
        $normalized = [];

        foreach ($history as $entry) {
            $normalized[] = $this->normalizeUpdateHistoryEntry($entry, $userMap);
        }

        return $normalized;
    }

    /**
     * @param array<int, array<string, mixed>> $history
     * @return array<int, array<string, mixed>>
     */
    private function loadUpdateHistoryUserMap(array $history): array
    {
        $userIds = [];

        foreach ($history as $entry) {
            $userId = $this->normalizeUpdateHistoryUserId($entry['user_id'] ?? ($entry['user'] ?? null));
            if ($userId > 0) {
                $userIds[] = $userId;
            }
        }

        $userIds = array_values(array_unique($userIds));
        if ($userIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($userIds), '?'));
        $statement = $this->db->execute(
            "SELECT id, username, display_name, role FROM {$this->db->getPrefix()}users WHERE id IN ({$placeholders})",
            $userIds
        );

        $userMap = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $userId = isset($row['id']) ? (int) $row['id'] : 0;
            if ($userId <= 0) {
                continue;
            }

            $displayName = trim((string) ($row['display_name'] ?? ''));
            $username = trim((string) ($row['username'] ?? ''));
            $role = $this->normalizeUpdateHistoryRoleSlug((string) ($row['role'] ?? ''));

            $userMap[$userId] = [
                'user_id' => $userId,
                'user_display_name' => $displayName !== '' ? $displayName : ($username !== '' ? $username : 'User #' . $userId),
                'username' => $username,
                'user_role' => $role,
                'user_role_label' => $role !== '' ? $this->humanizeUpdateHistoryRoleSlug($role) : '',
                'user_exists' => true,
            ];
        }

        return $userMap;
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<int, array<string, mixed>> $userMap
     * @return array<string, mixed>
     */
    private function normalizeUpdateHistoryEntry(array $entry, array $userMap): array
    {
        $userId = $this->normalizeUpdateHistoryUserId($entry['user_id'] ?? ($entry['user'] ?? null));

        if ($userId <= 0) {
            $entry['user_id'] = null;
            $entry['user_display_name'] = 'System';
            $entry['user_role'] = '';
            $entry['user_role_label'] = '';
            $entry['user_exists'] = true;
            $entry['user_label'] = 'System';

            return $entry;
        }

        if (isset($userMap[$userId])) {
            $resolved = $userMap[$userId];
            $entry = array_merge($entry, $resolved);
            $entry['user_label'] = $this->buildResolvedUpdateHistoryUserLabel(
                (string) ($resolved['user_display_name'] ?? ''),
                (string) ($resolved['user_role_label'] ?? '')
            );

            return $entry;
        }

        $entry['user_id'] = $userId;
        $entry['user_display_name'] = 'User #' . $userId;
        $entry['user_role'] = $this->normalizeUpdateHistoryRoleSlug((string) ($entry['user_role'] ?? ''));
        $entry['user_role_label'] = $entry['user_role'] !== '' ? $this->humanizeUpdateHistoryRoleSlug((string) $entry['user_role']) : '';
        $entry['user_exists'] = false;
        $entry['user_label'] = 'User #' . $userId;

        return $entry;
    }

    private function normalizeUpdateHistoryUserId(mixed $value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            return max(0, (int) trim($value));
        }

        return 0;
    }

    private function buildResolvedUpdateHistoryUserLabel(string $displayName, string $roleLabel): string
    {
        $displayName = trim($displayName);
        $roleLabel = trim($roleLabel);

        if ($displayName === '') {
            $displayName = 'System';
        }

        if ($roleLabel === '') {
            return $displayName;
        }

        return $displayName . ' · ' . $roleLabel;
    }

    private function normalizeUpdateHistoryRoleSlug(string $role): string
    {
        if (function_exists('cms_normalize_role_slug')) {
            return (string) cms_normalize_role_slug($role);
        }

        $role = strtolower(trim($role));
        if ($role === 'administrator') {
            $role = 'admin';
        }

        $role = preg_replace('/[^a-z0-9_-]+/', '-', $role) ?? '';

        return trim($role, '-_');
    }

    private function humanizeUpdateHistoryRoleSlug(string $role): string
    {
        $role = $this->normalizeUpdateHistoryRoleSlug($role);
        if ($role === '') {
            return '';
        }

        if (function_exists('get_role')) {
            $roleObject = get_role($role);
            $displayName = trim((string) ($roleObject->display_name ?? ''));
            if ($displayName !== '') {
                return $displayName;
            }
        }

        if (function_exists('cms_humanize_role_slug')) {
            return (string) cms_humanize_role_slug($role);
        }

        return ucwords(str_replace(['_', '-', '.'], ' ', $role));
    }
    
    /**
     * Get system requirements (REAL DATA)
     */
    public function getSystemRequirements(): array
    {
        $requiredPhpVersion = \CMS\Version::minimumPhp();
        $mysqlVersion = $this->getMySQLVersion();
        $mysqlVersionDetected = preg_match('/^\d+\.\d+\.\d+/', $mysqlVersion) === 1;
        $extensionChecks = Preflight::extensionRequirements();
        $extensions = [];

        foreach ($extensionChecks as $key => $extension) {
            $extensions[$key] = !empty($extension['loaded']);
        }

        return [
            'php_version' => [
                'required' => $requiredPhpVersion,
                'current' => PHP_VERSION,
                'met' => version_compare(PHP_VERSION, $requiredPhpVersion, '>='),
                'instruction' => 'PHP auf mindestens ' . $requiredPhpVersion . ' anheben, bevor Updates installiert werden.',
            ],
            'mysql_version' => [
                'required' => '5.7.0',
                'current' => $mysqlVersion,
                'detected' => $mysqlVersionDetected,
                'met' => $mysqlVersionDetected ? version_compare($mysqlVersion, '5.7.0', '>=') : null,
                'instruction' => 'MySQL/MariaDB auf eine unterstützte Version aktualisieren oder die DB-Version im Diagnosepfad prüfen.',
            ],
            'extensions' => $extensions,
            'extension_checks' => $extensionChecks,
            'permissions' => [
                'uploads_writable' => is_writable(ABSPATH . 'uploads'),
                'cache_writable' => is_writable(ABSPATH . 'cache'),
                'logs_writable' => is_writable(ABSPATH . 'logs'),
                'backups_writable' => is_writable(rtrim(BackupService::resolveConfiguredBackupRoot(), '/\\')),
                'assets_writable' => is_writable(ABSPATH . 'assets'),
                'paths' => [
                    'runtime' => Preflight::runtimePathRequirements(),
                    'targets' => Preflight::installTargetRequirements(),
                ],
            ],
            'disk_space' => Preflight::diskRequirement((string) ABSPATH),
        ];
    }

    /**
     * Get MySQL version (REAL DATA)
     */
    private function getMySQLVersion(): string
    {
        try {
            $stmt = $this->db->prepare("SELECT VERSION() as version");
            
            if (!$stmt) {
                return 'Unknown';
            }
            
            $stmt->execute();
            $result = $stmt->fetch(\PDO::FETCH_OBJ);
            
            if ($result && $result->version) {
                // Extract version number (remove MariaDB suffix etc.)
                preg_match('/^\d+\.\d+\.\d+/', $result->version, $matches);
                return $matches[0] ?? $result->version;
            }
            
            return 'Unknown';
        } catch (\Exception $e) {
            Logger::instance()->withChannel('updates.service')->warning('MySQL version could not be determined for update diagnostics.', [
                'exception' => $e,
            ]);
            return 'Unknown';
        }
    }
    
    /**
     * Get cached data
     */
    private function getCache(string $key): ?array
    {
        try {
            $stmt = $this->db->prepare("
                SELECT cache_value 
                FROM {$this->db->getPrefix()}cache
                WHERE cache_key = ? 
                AND (expires_at IS NULL OR expires_at > NOW())
            ");
            
            if (!$stmt) {
                return null;
            }
            
            $stmt->execute([$key]);
            $result = $stmt->fetch(\PDO::FETCH_OBJ);
            
            if ($result) {
                $data = Json::decode($result->cache_value ?? null, true, null);
                return is_array($data) ? $data : null;
            }
            
            return null;
        } catch (\Exception $e) {
            Logger::instance()->withChannel('updates.service')->warning('Update cache entry could not be loaded.', [
                'cache_key' => $key,
                'exception' => $e,
            ]);
            return null;
        }
    }
    
    /**
     * Set cache data
     */
    private function setCache(string $key, array $data, ?int $ttl = null): bool
    {
        try {
            $expiresAt = date('Y-m-d H:i:s', time() + ($ttl ?? self::CACHE_DURATION));
            
            $table = $this->db->getPrefix() . 'cache';

            // 4.6.1 (A46-0-17): eine Anweisung. Löschen und Einfügen nacheinander legte bei gleichzeitigen Aufrufen denselben Schlüssel doppelt an.
            $stmt = $this->db->prepare(
                "INSERT INTO {$table} (cache_key, cache_value, expires_at) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE cache_value = VALUES(cache_value), expires_at = VALUES(expires_at), created_at = CURRENT_TIMESTAMP"
            );
            if (!$stmt) {
                return false;
            }
            for ($attempt = 1; ; $attempt++) {
                try {
                    $stmt->execute([$key, json_encode($data), $expiresAt]);
                    break;
                } catch (\PDOException $e) {
                    // 1213: Der Server hat eine von zwei Anweisungen abgebrochen, die aufeinander warteten.
                    if ((int) ($e->errorInfo[1] ?? 0) !== 1213 || $attempt >= 5) {
                        throw $e;
                    }
                    usleep(random_int(1_000, 20_000));
                }
            }
            $this->purgeExpiredCache($table);

            return true;
        } catch (\Exception $e) {
            Logger::instance()->withChannel('updates.service')->warning('Update cache entry could not be stored.', [
                'cache_key' => $key,
                'exception' => $e,
            ]);
            return false;
        }
    }

    /** Abgelaufene Einträge anderer Schlüssel, etwa entfernter Plugins, räumt sonst nichts weg (4.3.9). Scheitert das, räumt der nächste Aufruf auf. */
    private function purgeExpiredCache(string $table): void
    {
        try {
            // Über die Nummern: Ein DELETE über `expires_at` sperrte auch die Lücken, in die andere Aufrufe gerade einfügen.
            $ids = array_map(intval(...), $this->db->get_col("SELECT id FROM {$table} WHERE expires_at IS NOT NULL AND expires_at <= NOW() ORDER BY id LIMIT 500"));
            if ($ids !== []) {
                $this->db->execute("DELETE FROM {$table} WHERE id IN (" . implode(', ', $ids) . ') AND expires_at <= NOW()');
            }
        } catch (\PDOException $e) {
            Logger::instance()->withChannel('updates.service')->debug('Expired update cache entries could not be removed.', ['exception' => $e]);
        }
    }

    private function clearCacheEntry(string $key): void
    {
        try {
            $this->db->execute(
                "DELETE FROM {$this->db->getPrefix()}cache WHERE cache_key = ?",
                [$key]
            );
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('updates.service')->warning('Update cache entry could not be invalidated.', [
                'cache_key' => $key,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Installationssperre `update-install` (4.3.0: `cache/locks/update-install.lock` über `JobLock`; die 4.2-Datei
     * `cache/.update-install.lock` wird für den Übergang mitgeprüft und mitgehalten).
     */
    private function acquireInstallLock(): JobLock
    {
        try {
            $lock = JobLock::acquire('update-install', 3600, 'update:' . PHP_SAPI);
        } catch (JobLockException $e) {
            Logger::instance()->withChannel('updates.service')->error('Update install lock could not be opened.', [
                'path' => $e->path(),
                'reason' => $e->reason(),
            ]);
            // Audit 4.3 OPS-01 (4.3.3): Hinweis nennt die Ursache.
            throw new \RuntimeException('Update-Sperrdatei konnte nicht geöffnet werden. ' . $e->advice(), 0, $e);
        }

        if ($lock === null) {
            throw new \RuntimeException(self::INSTALL_LOCK_BUSY_MESSAGE);
        }

        return $lock;
    }

    private function releaseInstallLock(?JobLock $lock): void
    {
        $lock?->release();
    }

    private function assertInstallSourceSafe(string $sourceDir, string $type): void
    {
        if ($type !== 'core') {
            return;
        }

        $runtimeEntries = self::RUNTIME_CORE_ENTRIES;
        foreach ($this->listDirectoryEntries($sourceDir) as $entry) {
            if (in_array($entry, $runtimeEntries, true)) {
                throw new \RuntimeException('Core-Update-Paket enthält einen installationsspezifischen Laufzeitpfad: ' . $entry);
            }
        }
    }

    private function validateZipEntries(\ZipArchive $zip): bool
    {
        $hasEntries = false;
        $totalUncompressedSize = 0;
        $seenFiles = [];
        $seenFolders = [];

        if ($zip->numFiles <= 0 || $zip->numFiles > self::UPDATE_MAX_ARCHIVE_ENTRIES) {
            return false;
        }

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entryName = $zip->getNameIndex($index);
            if (!is_string($entryName) || $entryName === '') {
                return false;
            }

            $normalized = str_replace('\\', '/', $entryName);
            $normalized = ltrim($normalized, '/');
            $parts = array_values(array_filter(explode('/', $normalized), static fn (string $part): bool => $part !== ''));

            if ($normalized === ''
                || $normalized !== $entryName
                || str_contains($normalized, '../')
                || str_contains($normalized, '..\\')
                || in_array('..', $parts, true)
                || in_array('.', $parts, true)
                || preg_match('~^[A-Za-z]:/~', $normalized) === 1
                || preg_match('/[\x00-\x1F\x7F]/', $normalized) === 1
            ) {
                return false;
            }

            // 4.3.5: doppelte Einträge und Datei/Ordner-Kollisionen (in jeder Reihenfolge) ablehnen; welcher Eintrag gewinnt, hinge
            // sonst von der ZIP-Bibliothek ab, und extractTo() scheiterte mitten im Entpacken an einer Datei auf einem Ordnernamen.
            $entryPath = implode('/', $parts); // leere Segmente (a//b) zählen nicht: gleicher Schlüssel wie beim Entpacken
            $isFolderEntry = str_ends_with($normalized, '/');
            if (isset($seenFiles[$entryPath]) || (!$isFolderEntry && isset($seenFolders[$entryPath]))) {
                return false;
            }
            for ($folder = dirname($entryPath); $folder !== '.' && $folder !== '' && $folder !== '/'; $folder = dirname($folder)) {
                if (isset($seenFiles[$folder])) {
                    return false;
                }
                $seenFolders[$folder] = true;
            }
            if ($isFolderEntry) {
                $seenFolders[$entryPath] = true;
            } else {
                $seenFiles[$entryPath] = true;
            }

            $stat = $zip->statIndex($index);
            if (is_array($stat)) {
                $size = max(0, (int) ($stat['size'] ?? 0));
                if ($size > self::UPDATE_MAX_ARCHIVE_FILE_BYTES) {
                    return false;
                }

                $totalUncompressedSize += $size;
                if ($totalUncompressedSize > self::UPDATE_MAX_ARCHIVE_UNCOMPRESSED_BYTES) {
                    return false;
                }
            }

            $opsys = 0;
            $attributes = 0;
            if ($zip->getExternalAttributesIndex($index, $opsys, $attributes) && $opsys === \ZipArchive::OPSYS_UNIX) {
                $mode = ($attributes >> 16) & 0xF000;
                if ($mode === 0xA000) {
                    return false;
                }
            }

            $hasEntries = true;
        }

        return $hasEntries;
    }

    /**
     * Zeiten aus dem Archiv, die in der Zukunft liegen, auf jetzt setzen (4.5.4): Das Archiv nennt Ortszeit ohne Zone. OPcache übergeht
     * Dateien aus der Zukunft, und jeder Aufruf übersetzte den ganzen Core neu, bis ihre Zeit erreicht ist.
     */
    private function clampFutureTimes(string $root): void
    {
        $now = time();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && !$file->isLink() && $file->getMTime() > $now) {
                @touch($file->getPathname(), $now);
            }
        }
    }

    /**
     * Audit 4.2.0 (AP-09, TMP-AP09-2): ZipArchive::extractTo() meldet Erfolg, auch wenn ein Eintrag nicht vollständig
     * geschrieben wurde (Datenträger voll, Dateigrößen- oder Quota-Grenze) oder seine Daten beschädigt sind (CRC-Fehler);
     * die Datei bleibt dann leer oder gekürzt, und der Tausch installierte sie als „erfolgreiches“ Update. Deshalb vor dem
     * Tausch Größe und CRC32 jeder entpackten Datei mit dem Inhaltsverzeichnis des Archivs vergleichen.
     */
    private function assertExtractedEntriesComplete(\ZipArchive $zip, string $stagingRoot): void
    {
        $root = rtrim($stagingRoot, '/\\') . DIRECTORY_SEPARATOR;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if (!is_array($stat) || !is_string($stat['name'] ?? null) || $stat['name'] === '') {
                throw new \RuntimeException('Update-Paket wurde nicht vollständig entpackt (Eintrag ' . $index . ' nicht lesbar).');
            }

            $name = $stat['name'];
            $path = $root . str_replace('/', DIRECTORY_SEPARATOR, rtrim($name, '/'));
            clearstatcache(true, $path);
            if (str_ends_with($name, '/')) {
                if (!is_dir($path)) {
                    throw new \RuntimeException('Update-Paket wurde nicht vollständig entpackt: ' . $name);
                }
                continue;
            }

            if (!is_file($path) || is_link($path) || filesize($path) !== (int) ($stat['size'] ?? -1)) {
                throw new \RuntimeException('Update-Paket wurde nicht vollständig entpackt: ' . $name);
            }

            $expectedCrc = sprintf('%08x', ((int) ($stat['crc'] ?? 0)) & 0xFFFFFFFF);
            if (!hash_equals($expectedCrc, (string) hash_file('crc32b', $path))) {
                throw new \RuntimeException('Entpackte Datei weicht vom Update-Paket ab (CRC32): ' . $name);
            }
        }
    }

    private function createAdjacentTemporaryDirectory(string $parentDir, string $prefix): string
    {
        $path = $this->buildAdjacentTemporaryPath($parentDir, $prefix);

        if (!mkdir($path, 0755, true) && !is_dir($path)) {
            throw new \RuntimeException('Temporäres Update-Verzeichnis konnte nicht erstellt werden: ' . $path);
        }
        // Audit 4.3.6 FILES-08: Sperre ab dem Anlegen, nicht erst beim nächsten Lauf (cleanupUpdateWorkdirs). Das Paket
        // wird deshalb in einen Unterordner entpackt (UPDATE_STAGE_PACKAGE_DIR), damit die Sperre nie mit installiert wird.
        $this->writeWorkdirGuard($path);

        return $path;
    }

    /** Audit 4.3.6 FILES-08: `.htaccess` mit `Require all denied` im Arbeitsverzeichnis (Apache; nginx über die Regel in INSTALLATION.md). */
    private function writeWorkdirGuard(string $path): void
    {
        $htaccess = rtrim($path, '/\\') . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($htaccess) && @file_put_contents($htaccess, self::WORKDIR_HTACCESS . "\n", LOCK_EX) === false) {
            Logger::instance()->withChannel('updates.service')->warning('Sperrdatei im Update-Arbeitsverzeichnis konnte nicht angelegt werden.', [
                'directory' => basename($path),
            ]);
        }
    }

    /** Ist `$path` nur die Sperrdatei eines Arbeitsverzeichnisses (kein Inhalt des Pakets oder der Installation)? */
    private function isWorkdirGuard(string $path): bool
    {
        return is_file($path) && !is_link($path) && trim((string) @file_get_contents($path, false, null, 0, 64)) === self::WORKDIR_HTACCESS;
    }

    /** Enthält ein Arbeitsverzeichnis außer der eigenen Sperrdatei noch Dateien? */
    private function workdirContainsFiles(string $directory): bool
    {
        foreach ($this->listDirectoryEntries($directory) as $entry) {
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if ($entry === '.htaccess' && $this->isWorkdirGuard($path)) {
                continue;
            }
            if (!is_dir($path) || is_link($path) || $this->directoryContainsFiles($path)) {
                return true;
            }
        }

        return false;
    }

    private function buildAdjacentTemporaryPath(string $parentDir, string $prefix): string
    {
        $parentDir = rtrim($parentDir, '/\\');

        do {
            $path = $parentDir . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
        } while (file_exists($path));

        return $path;
    }

    private function detectExtractedInstallRoot(string $stagingRoot): string
    {
        $entries = $this->listDirectoryEntries($stagingRoot);

        if (count($entries) === 1) {
            $candidate = $stagingRoot . DIRECTORY_SEPARATOR . $entries[0];
            if (is_dir($candidate)) {
                return $candidate;
            }
        }

        return $stagingRoot;
    }

    private function resolveSafeStagedDirectory(string $stagingRoot, string $candidate): string
    {
        $realStagingRoot = realpath($stagingRoot);
        $realCandidate = realpath($candidate);

        if ($realStagingRoot === false || $realCandidate === false || !is_dir($realCandidate) || is_link($realCandidate)) {
            return '';
        }

        $normalizedRoot = rtrim(str_replace('\\', '/', $realStagingRoot), '/') . '/';
        $normalizedCandidate = rtrim(str_replace('\\', '/', $realCandidate), '/') . '/';
        if (!str_starts_with($normalizedCandidate, $normalizedRoot)) {
            return '';
        }

        return $this->isDirectoryTreeInsideRootAndLinkFree($realCandidate, $realStagingRoot) ? $realCandidate : '';
    }

    private function isDirectoryTreeInsideRootAndLinkFree(string $directory, string $root): bool
    {
        $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/') . '/';

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
        } catch (\UnexpectedValueException) {
            return false;
        }

        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                return false;
            }

            if ($item->isLink()) {
                return false;
            }

            $realPath = realpath($item->getPathname());
            if ($realPath === false) {
                return false;
            }

            $normalizedPath = str_replace('\\', '/', $realPath);
            if (!str_starts_with($normalizedPath, $normalizedRoot)) {
                return false;
            }
        }

        return true;
    }

    private function directoryHasContents(string $directory): bool
    {
        return $this->listDirectoryEntries($directory) !== [];
    }

    /**
     * @return string[]
     */
    private function listDirectoryEntries(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $entries = scandir($directory);
        if ($entries === false) {
            return [];
        }

        return array_values(array_filter($entries, static fn (string $entry): bool => $entry !== '.' && $entry !== '..'));
    }

    private function canUseAtomicDirectorySwap(string $type, string $targetDir): bool
    {
        if ($type === 'core') {
            return false;
        }

        $absoluteRoot = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) ABSPATH), DIRECTORY_SEPARATOR);
        $normalizedTarget = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $targetDir), DIRECTORY_SEPARATOR);

        return $normalizedTarget !== '' && $normalizedTarget !== $absoluteRoot;
    }

    /**
     * Plugin- und Theme-Tausch per rename(). NEW-UM-02 (4.3.4): Das alte Verzeichnis kommt als Unterordner in den
     * Rollback-Container (`365cms_upd_backup_<hex>/<slug>`), nicht als Container selbst. Ein Abbruch zwischen den beiden
     * rename() hinterlässt so einen Ordner, der nicht als Plugin oder Theme erscheint und dessen Unterordner den Slug
     * nennt; cleanupUpdateWorkdirs() schiebt ihn beim nächsten Update zurück.
     */
    private function swapDirectoryAtomically(string $sourceDir, string $targetDir, string $backupPath, string $type = 'plugin'): void
    {
        $targetExists = is_dir($targetDir);
        $backupCreated = false;
        $backupTarget = $backupPath . DIRECTORY_SEPARATOR . basename(rtrim($targetDir, '/\\'));

        if ($targetExists) {
            if (!is_dir($backupPath) && !mkdir($backupPath, 0755, true) && !is_dir($backupPath)) {
                throw new \RuntimeException('Rollback-Verzeichnis konnte nicht erstellt werden: ' . $backupPath);
            }
            // FILES-08: Das alte Plugin bzw. Theme liegt im Rollback-Container; restoreComponentFromBackup() übergeht die Sperre.
            $this->writeWorkdirGuard($backupPath);
            if (!rename($targetDir, $backupTarget)) {
                $this->removeDirectory($backupPath);
                throw new \RuntimeException('Bestehendes Zielverzeichnis konnte nicht in das Backup verschoben werden: ' . $targetDir);
            }

            $backupCreated = true;
        }

        if (!rename($sourceDir, $targetDir)) {
            if ($backupCreated && !is_dir($targetDir) && is_dir($backupTarget)) {
                if (!rename($backupTarget, $targetDir)) {
                    throw new \RuntimeException('Staging-Verzeichnis konnte nicht installiert werden und das Backup konnte nicht automatisch wiederhergestellt werden. Das Recovery-Verzeichnis bleibt erhalten: ' . $backupPath);
                }
                $this->removeDirectory($backupPath);
            }

            throw new \RuntimeException('Staging-Verzeichnis konnte nicht atomar in das Ziel verschoben werden: ' . $targetDir);
        }

        if ($backupCreated && is_dir($backupPath)) {
            $slug = basename($backupTarget);
            if ($this->keepOwnFiles($backupTarget, $targetDir, (string) ABSPATH, ($type === 'theme' ? 'themes/' : 'plugins/') . $slug . '/', $backupPath)) {
                $this->removeDirectory($backupPath);
            } else {
                // Der Name passt so nicht mehr auf restoreComponentFromBackup(): Der alte Stand soll nicht von selbst zurückkommen.
                @rename($backupTarget, $backupTarget . '.alt');
            }
        }
    }

    /**
     * 4.5.1: Vor dem Löschen des alten Stands eigene und geänderte Dateien daraus sichern (OwnFileKeeper). `false`, wenn das
     * nicht vollständig gelang; dann bleibt der Rollback-Container liegen.
     */
    private function keepOwnFiles(string $oldRoot, string $newRoot, string $cmsRoot, string $prefix, string $container): bool
    {
        try {
            $list = OwnFileKeeper::readList($prefix === '' ? $oldRoot : $cmsRoot);
            if ($prefix !== '') {
                $list = array_filter($list, static fn (string $path): bool => str_starts_with($path, $prefix), ARRAY_FILTER_USE_KEY);
            }
            $from = (string) ($this->pendingSwapJournal['from_version'] ?? '');
            $this->ownFiles['folder'] = OwnFileKeeper::store($cmsRoot, $oldRoot, OwnFileKeeper::collect($oldRoot, $newRoot, $list, $prefix), $prefix, [
                'label' => $prefix === '' ? '365CMS-' . $from : str_replace('/', '-', rtrim($prefix, '/')),
                'from_version' => $from,
                'to_version' => (string) ($this->pendingSwapJournal['to_version'] ?? ''),
                'list' => $list !== [],
            ]);

            return true;
        } catch (\Throwable $e) {
            $this->ownFiles['kept'] = basename($container);
            Logger::instance()->withChannel('updates.service')->error('Eigene Dateien konnten nicht gesichert werden; der alte Stand bleibt im Rollback-Verzeichnis.', [
                'directory' => basename($container),
                'exception' => $e,
            ]);

            return false;
        }
    }

    /** Meldung und Protokolleintrag: Was blieb stehen, was liegt wo? Leer, wenn es nichts zu melden gibt. */
    private function reportOwnFiles(string $type, string $name, string $version): string
    {
        ['stays' => $stays, 'folder' => $folder, 'kept' => $kept] = $this->ownFiles;
        $sentences = [];
        if ($stays !== []) {
            $sentences[] = 'Deine eigenen Einträge im CMS-Verzeichnis sind geblieben: ' . implode(', ', array_slice($stays, 0, 10)) . (count($stays) > 10 ? ' und ' . (count($stays) - 10) . ' weitere' : '') . '.';
        }
        if ($folder !== null) {
            $sentences[] = OwnFileKeeper::describe($folder);
        }
        if ($kept !== '') {
            $sentences[] = 'Eigene Dateien ließen sich nicht sichern. Der alte Stand liegt deshalb noch in ' . $kept . ($type === 'core' ? ' neben dem CMS-Verzeichnis.' : ' in ' . ($type === 'theme' ? 'themes/.' : 'plugins/.'));
        }
        if ($sentences === []) {
            return '';
        }
        $message = implode(' ', $sentences);
        \CMS\AuditLogger::instance()->log(
            \CMS\AuditLogger::CAT_SYSTEM,
            'updates.install.own_files',
            $message,
            'updates',
            null,
            [
                'type' => $type,
                'name' => $name,
                'version' => $version,
                'stays' => array_slice($stays, 0, 50),
                'folder' => (string) ($folder['path'] ?? ''),
                'own' => array_slice($folder['own'] ?? [], 0, 50),
                'changed' => array_slice($folder['changed'] ?? [], 0, 50),
                'kept' => $kept,
            ],
            $folder !== null || $kept !== '' ? 'warning' : 'info'
        );

        return $message;
    }

    private function swapDirectoryContentsWithRollback(string $sourceDir, string $targetDir, string $backupPath, string $type = ''): void
    {
        if (!is_dir($sourceDir)) {
            throw new \RuntimeException('Staging-Quelle für das Update fehlt: ' . $sourceDir);
        }

        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true)) {
            throw new \RuntimeException('Zielverzeichnis konnte nicht vorbereitet werden: ' . $targetDir);
        }

        // 4.3.4 (INFO-4): Plan vor dem ersten rename() aus den beiden Verzeichnislisten; er steht im Tauschjournal.
        $plan = $this->buildContentSwapPlan($sourceDir, $targetDir, $type);
        if ($type === 'core') {
            $this->ownFiles['stays'] = array_values(array_diff(self::findOwnRootEntries($targetDir), $plan['backup'], $plan['copied']));
            // Vor dem Tausch laden: Danach liegt an dieser Stelle schon die Klasse der neuen Version.
            class_exists(OwnFileKeeper::class);
        }

        // Audit 4.3.6 FILES-08: Der Container `$backupPath` bekommt immer die Sperre; die alten Einträge liegen eine Ebene
        // tiefer in `root/` (UPDATE_ROLLBACK_ROOT_DIR). So bleibt eine gesicherte `.htaccess` des CMS-Root unverändert, und
        // install.php, update.php oder admin/ der alten Fassung sind trotzdem nicht über das Web erreichbar. Bis 4.3.5
        // lagen die Einträge direkt im Container, und mit `.htaccess` im Plan entfiel die Sperre.
        if (!mkdir($backupPath, 0755, true) && !is_dir($backupPath)) {
            throw new \RuntimeException('Rollback-Verzeichnis konnte nicht erstellt werden: ' . $backupPath);
        }
        $this->writeWorkdirGuard($backupPath);
        $containerPath = $backupPath;
        $backupPath = $containerPath . DIRECTORY_SEPARATOR . self::UPDATE_ROLLBACK_ROOT_DIR;
        if (!mkdir($backupPath, 0755) && !is_dir($backupPath)) {
            $this->removeDirectory($containerPath);
            throw new \RuntimeException('Rollback-Verzeichnis konnte nicht erstellt werden: ' . $backupPath);
        }

        $journal = null;
        if ($type === 'core') {
            try {
                $journal = $this->writeSwapJournal($targetDir, $sourceDir, $backupPath, $plan);
            } catch (\Throwable $e) {
                $this->removeDirectory($containerPath);
                throw $e;
            }
        }

        // Audit 4.3.6 UPD-01: Eine vom Paket abweichende .htaccess (eigene RewriteBase, Weiterleitungen, PHP-Werte) bleibt als
        // `.htaccess.bak-<Version>` im CMS-Root liegen; die Vorabprüfung meldet sie in der Warnzentrale. Bei einem Rückfall
        // wird die Sicherung wieder entfernt (die alte .htaccess ist dann wieder in Kraft).
        $htaccessBackup = null;

        $backedUpEntries = [];
        /** @var array<string, true> $copiedEntries Dateien, die nur als Kopie gesichert sind (Original bleibt bis zum rename() im Ziel) */
        $copiedEntries = [];
        $movedEntries = [];

        try {
            if ($type === 'core' && in_array('.htaccess', $plan['copied'], true)) {
                $htaccessBackup = $this->backupCustomHtaccess($targetDir, $sourceDir);
            }

            foreach ($plan['backup'] as $relative) {
                if (!$this->moveUpdateEntry($targetDir, $backupPath, $relative)) {
                    throw new \RuntimeException('Bestehender Zielinhalt konnte nicht ins Rollback-Verzeichnis verschoben werden: ' . $relative);
                }
                $backedUpEntries[] = $relative;
            }

            foreach ($plan['movein'] as $relative) {
                // Dateien der obersten Ebene (index.php, cron.php, .htaccess …) werden beim Core-Update nicht
                // weggeschoben, sondern ins Backup kopiert und per rename() atomar überschrieben. So existieren
                // Einstiegsdateien durchgehend und beantworten Anfragen über die Update-Sperre mit 503.
                if (in_array($relative, $plan['copied'], true)) {
                    if (!copy($targetDir . DIRECTORY_SEPARATOR . $relative, $backupPath . DIRECTORY_SEPARATOR . $relative)) {
                        throw new \RuntimeException('Bestehende Datei konnte nicht ins Rollback-Verzeichnis kopiert werden: ' . $relative);
                    }
                    $backedUpEntries[] = $relative;
                    $copiedEntries[$relative] = true;
                }

                if (!$this->moveUpdateEntry($sourceDir, $targetDir, $relative)) {
                    throw new \RuntimeException('Staging-Inhalt konnte nicht in das Ziel verschoben werden: ' . $relative);
                }

                $movedEntries[] = $relative;
            }
        } catch (\Throwable $e) {
            $rollbackFailures = [];
            foreach (array_reverse($movedEntries) as $entry) {
                $current = $targetDir . DIRECTORY_SEPARATOR . $entry;

                if (file_exists($current) || is_link($current)) {
                    if (!$this->moveUpdateEntry($targetDir, $sourceDir, $entry)) {
                        $rollbackFailures[] = 'Neuer Eintrag konnte nicht ins Staging zurückverschoben werden: ' . $entry;
                    }
                }
            }

            foreach (array_reverse($backedUpEntries) as $entry) {
                $current = $backupPath . DIRECTORY_SEPARATOR . $entry;

                // Audit 4.2.0 (AP-09, TMP-AP09-3): Eine nur kopierte Einstiegsdatei, deren rename() gescheitert ist, liegt
                // unverändert im Ziel. Die Kopie zurückzuschieben ist unnötig und scheitert, wenn die Datei schreibgeschützt
                // ist; das meldete eine „unvollständige Wiederherstellung“ für eine unveränderte Installation.
                if (isset($copiedEntries[$entry]) && !in_array($entry, $movedEntries, true)) {
                    @unlink($current);
                    continue;
                }

                if (file_exists($current) || is_link($current)) {
                    if (!$this->moveUpdateEntry($backupPath, $targetDir, $entry)) {
                        $rollbackFailures[] = 'Backup-Eintrag konnte nicht wiederhergestellt werden: ' . $entry;
                    }
                }
            }

            if ($rollbackFailures !== []) {
                // INFO-4: Das Journal bleibt liegen; die Einstiegsdateien sperren, bis update-recover.php den Stand auflöst.
                throw new \RuntimeException(
                    'Update fehlgeschlagen und die automatische Wiederherstellung ist unvollständig. Das Recovery-Verzeichnis bleibt erhalten: '
                    . $containerPath . ' (alter Stand in ' . self::UPDATE_ROLLBACK_ROOT_DIR . '/). Details: ' . implode('; ', $rollbackFailures),
                    0,
                    $e
                );
            }

            // TMP-AP09-3: Nach vollständiger Wiederherstellung enthält das Rollback-Verzeichnis nur noch leere Ordner;
            // sonst blieb nach jedem gescheiterten Versuch ein `365cms_upd_backup_*` neben der Installation liegen.
            // FILES-08: Die eigene Sperrdatei zählt dabei nicht als Inhalt.
            if (!$this->workdirContainsFiles($containerPath)) {
                $this->removeDirectory($containerPath);
            }
            if ($htaccessBackup !== null && $htaccessBackup['created']) {
                @unlink($htaccessBackup['path']);
            }
            $this->clearSwapJournal($journal);

            throw $e;
        }

        // INFO-4: Tausch vollständig. Phase „swapped“ vor dem Löschen des Backups: Bricht das Löschen ab, darf eine
        // Wiederherstellung nicht auf ein halb gelöschtes Backup zurückfallen, nur noch vorwärts aufräumen.
        if ($journal !== null) {
            try {
                $this->writeSwapJournal($targetDir, $sourceDir, $backupPath, $plan, 'swapped');
            } catch (\Throwable) {
                // Der Tausch ist vollständig; ein Journal „swapping“ führte sonst zu einem Rückfall. Lieber ohne Journal
                // aufräumen: Ein Abbruch beim Löschen hinterlässt dann nur ein Rollback-Verzeichnis (Hinweis der Vorprüfung).
                $this->clearSwapJournal($journal);
            }
        }
        // 4.5.1: Bricht der Prozess beim Sichern ab, steht das Journal auf „swapped“ und update-recover.php --forward sichert weiter.
        if (is_dir($containerPath) && ($type !== 'core' || $this->keepOwnFiles($backupPath, $targetDir, $targetDir, '', $containerPath))) {
            // Umbenennen: Nach einem Abbruch beim Löschen soll --forward den halb gelöschten Rest nicht noch einmal als eigene Dateien sichern.
            @rename($backupPath, $containerPath . DIRECTORY_SEPARATOR . 'gesichert');
            $this->removeDirectory($containerPath);
        }
        $this->clearSwapJournal($journal);
        if ($htaccessBackup !== null) {
            Logger::instance()->withChannel('updates.service')->warning('Core-Update: angepasste .htaccess gesichert; eigene Anpassungen in die neue .htaccess übernehmen.', [
                'backup' => basename($htaccessBackup['path']),
            ]);
        }
    }

    /**
     * Audit 4.3.6 UPD-01: `.htaccess` des CMS-Root sichern, wenn sie von der Fassung im Paket abweicht. Liegt schon eine
     * inhaltsgleiche Sicherung vor (erneuter Versuch), wird sie wiederverwendet; sonst `-2`, `-3` … angehängt.
     *
     * @return array{path: string, created: bool}|null
     */
    private function backupCustomHtaccess(string $targetDir, string $sourceDir): ?array
    {
        $current = $targetDir . DIRECTORY_SEPARATOR . '.htaccess';
        $packaged = $sourceDir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($current) || is_link($current) || !is_file($packaged)) {
            return null;
        }
        $currentHash = (string) hash_file('sha256', $current);
        if (hash_equals((string) hash_file('sha256', $packaged), $currentHash)) {
            return null;
        }
        $version = (string) ($this->pendingSwapJournal['from_version'] ?? (defined('CMS_VERSION') ? (string) CMS_VERSION : Version::CURRENT));
        $version = preg_replace('/[^0-9A-Za-z.-]+/', '', $version) ?? '';
        $base = $targetDir . DIRECTORY_SEPARATOR . self::HTACCESS_BACKUP_PREFIX . ($version !== '' ? $version : date('Ymd-His'));
        for ($i = 1; $i <= 50; $i++) {
            $candidate = $base . ($i > 1 ? '-' . $i : '');
            if (is_file($candidate) && !is_link($candidate) && hash_equals($currentHash, (string) hash_file('sha256', $candidate))) {
                return ['path' => $candidate, 'created' => false];
            }
            if (file_exists($candidate) || is_link($candidate)) {
                continue;
            }
            if (!copy($current, $candidate)) {
                throw new \RuntimeException('Angepasste .htaccess konnte nicht gesichert werden: ' . basename($candidate));
            }
            @chmod($candidate, 0640);

            return ['path' => $candidate, 'created' => true];
        }

        throw new \RuntimeException('Angepasste .htaccess konnte nicht gesichert werden (zu viele Sicherungen im CMS-Root).');
    }

    /**
     * Audit 4.3.6 UPD-01: Sicherungen einer angepassten .htaccess im CMS-Root (`.htaccess.bak-*`), neueste zuerst. Für die
     * Vorabprüfung bzw. Warnzentrale.
     *
     * @return list<string> Dateinamen
     */
    public static function findHtaccessBackups(?string $root = null): array
    {
        $root = rtrim($root ?? (string) ABSPATH, '/\\');
        $found = [];
        foreach (is_dir($root) ? (scandir($root) ?: []) : [] as $entry) {
            if (str_starts_with($entry, self::HTACCESS_BACKUP_PREFIX) && is_file($root . DIRECTORY_SEPARATOR . $entry)) {
                $found[$entry] = (int) @filemtime($root . DIRECTORY_SEPARATOR . $entry);
            }
        }
        arsort($found);

        return array_keys($found);
    }

    /**
     * Audit 4.3.6 UPD-01: Einträge der obersten Ebene, die ein Core-Update entfernen bzw. ersetzen darf: Manifest der
     * installierten Version, eingebauter Rückfall, Einträge des Pakets. Laufzeitpfade nie. Seit 4.5.1 zählen früher
     * ausgelieferte Namen (`obsolete`) nur, wenn ihr Inhalt nachweislich vom Core stammt; sonst bleiben sie stehen.
     *
     * @return array<string, true>
     */
    private function coreOwnedRootEntries(string $sourceDir, string $targetDir): array
    {
        $owned = self::installedCoreEntries($targetDir);
        foreach (array_diff(self::readCoreRootManifest($sourceDir, ['obsolete']), array_keys($owned)) as $entry) {
            if (OwnFileKeeper::isLegacyEntry($targetDir . DIRECTORY_SEPARATOR . $entry)) {
                $owned[$entry] = true;
            }
        }
        foreach ($this->listDirectoryEntries($sourceDir) as $entry) {
            $owned[$entry] = true;
        }

        return array_diff_key($owned, array_flip(self::RUNTIME_CORE_ENTRIES));
    }

    /**
     * Einträge der obersten Ebene, die der Core der Installation unter `$root` mitgebracht hat.
     *
     * @return array<string, true>
     */
    private static function installedCoreEntries(string $root): array
    {
        $owned = array_fill_keys(array_merge(
            array_diff(self::CORE_ROOT_ENTRIES_FALLBACK, OwnFileKeeper::LEGACY_ENTRIES),
            self::readCoreRootManifest($root, ['entries'])
        ), true);
        foreach (array_merge(OwnFileKeeper::LEGACY_ENTRIES, self::readCoreRootManifest($root, ['obsolete'])) as $entry) {
            if (!isset($owned[$entry]) && OwnFileKeeper::isLegacyEntry(rtrim($root, '/\\') . DIRECTORY_SEPARATOR . $entry)) {
                $owned[$entry] = true;
            }
        }

        return $owned;
    }

    /**
     * 4.5.1: Eigene Einträge des Betreibers direkt im CMS-Verzeichnis. Ein Core-Update lässt sie stehen. Ohne Laufzeitordner,
     * Arbeitsverzeichnisse, die `.htaccess.bak-*` des Updaters und die Sitemaps, die das CMS dort selbst schreibt.
     *
     * @return list<string>
     */
    public static function findOwnRootEntries(?string $root = null): array
    {
        $root = rtrim($root ?? (string) ABSPATH, '/\\');
        $core = self::installedCoreEntries($root) + array_fill_keys(self::RUNTIME_CORE_ENTRIES, true);
        $own = [];
        foreach (is_dir($root) ? (scandir($root) ?: []) : [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && !isset($core[$entry]) && !str_starts_with($entry, self::HTACCESS_BACKUP_PREFIX)
                && preg_match('/^\.?365cms_(?:upd|restore)_/', $entry) !== 1 && $entry !== '.sitemap.lock' && !SitemapService::isBundleFileName($entry)) {
                $own[] = $entry;
            }
        }

        return $own;
    }

    /**
     * Liest `core/core-root-entries.json` unter `$root` (`entries` und `obsolete`). Ungültige Namen (Pfadtrenner, `..`)
     * werden übergangen; fehlt die Datei oder ist sie unlesbar, ist das Ergebnis leer.
     *
     * @param list<'entries'|'obsolete'> $keys
     * @return list<string>
     */
    public static function readCoreRootManifest(string $root, array $keys = ['entries', 'obsolete']): array
    {
        $file = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::CORE_ROOT_MANIFEST);
        if (!is_file($file) || is_link($file)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($file, false, null, 0, 65536), true);
        if (!is_array($data) || ($data['format'] ?? null) !== 1) {
            return [];
        }
        $entries = [];
        foreach ($keys as $key) {
            foreach (is_array($data[$key] ?? null) ? $data[$key] : [] as $entry) {
                if (is_string($entry) && $entry !== '.' && $entry !== '..' && preg_match('/^[A-Za-z0-9._-]{1,120}\z/', $entry) === 1) {
                    $entries[] = $entry;
                }
            }
        }

        return array_values(array_unique($entries));
    }

    /**
     * Plan des Inhaltstauschs (INFO-4), deterministisch aus Quelle und Ziel: `backup` = alte Einträge, die ins
     * Rollback-Verzeichnis wandern (in plugins/ und themes/ nur die mitgelieferten Unterordner, beim Core-Update seit
     * 4.3.6 nur Einträge vom Core laut coreOwnedRootEntries()), `copied` = Dateien der
     * obersten Ebene, die nur kopiert und dann per rename() überschrieben werden, `movein` = neue Einträge in
     * Einsetzreihenfolge (enthält auch `copied`). Relative Pfade mit DIRECTORY_SEPARATOR.
     *
     * @return array{backup: list<string>, copied: list<string>, movein: list<string>}
     */
    private function buildContentSwapPlan(string $sourceDir, string $targetDir, string $type): array
    {
        $preservedCoreEntries = $type === 'core' ? self::RUNTIME_CORE_ENTRIES : [];
        // Audit 4.3.6 UPD-01: Beim Core-Update nur Einträge entfernen, die vom Core stammen (Allowlist); unbekannte Einträge
        // im CMS-Root bleiben stehen. Bis 4.3.5 wanderte alles außer den Laufzeitpfaden ins Rollback und wurde gelöscht.
        $coreOwnedEntries = $type === 'core' ? $this->coreOwnedRootEntries($sourceDir, $targetDir) : null;
        // In plugins/ und themes/ ersetzt ein Core-Update nur die mitgelieferten Unterordner;
        // nachinstallierte Plugins und eigene Themes bleiben erhalten.
        $mergedCoreEntries = $type === 'core' ? ['plugins', 'themes'] : [];
        $isOverwritableFile = static fn (string $entry): bool => $type === 'core'
            && is_file($targetDir . DIRECTORY_SEPARATOR . $entry) && !is_link($targetDir . DIRECTORY_SEPARATOR . $entry)
            && is_file($sourceDir . DIRECTORY_SEPARATOR . $entry) && !is_link($sourceDir . DIRECTORY_SEPARATOR . $entry);

        $plan = ['backup' => [], 'copied' => [], 'movein' => []];
        foreach ($this->listDirectoryEntries($sourceDir) as $entry) {
            if (in_array($entry, $preservedCoreEntries, true)) {
                throw new \RuntimeException('Core-Update-Paket enthält einen installationsspezifischen Laufzeitpfad: ' . $entry);
            }
        }

        foreach ($this->listDirectoryEntries($targetDir) as $entry) {
            if (in_array($entry, $preservedCoreEntries, true) || $isOverwritableFile($entry)) {
                continue;
            }

            if (in_array($entry, $mergedCoreEntries, true) && is_dir($targetDir . DIRECTORY_SEPARATOR . $entry)) {
                $packagedDir = $sourceDir . DIRECTORY_SEPARATOR . $entry;
                foreach (is_dir($packagedDir) ? $this->listDirectoryEntries($packagedDir) : [] as $child) {
                    $relative = $entry . DIRECTORY_SEPARATOR . $child;
                    $existing = $targetDir . DIRECTORY_SEPARATOR . $relative;
                    if (file_exists($existing) || is_link($existing)) {
                        $plan['backup'][] = $relative;
                    }
                }
                continue;
            }

            if ($coreOwnedEntries !== null && !isset($coreOwnedEntries[$entry])) {
                continue;
            }

            $plan['backup'][] = $entry;
        }

        foreach ($this->listDirectoryEntries($sourceDir) as $entry) {
            if (in_array($entry, $mergedCoreEntries, true)
                && is_dir($sourceDir . DIRECTORY_SEPARATOR . $entry)
                && is_dir($targetDir . DIRECTORY_SEPARATOR . $entry)
            ) {
                foreach ($this->listDirectoryEntries($sourceDir . DIRECTORY_SEPARATOR . $entry) as $child) {
                    $plan['movein'][] = $entry . DIRECTORY_SEPARATOR . $child;
                }
                continue;
            }

            if ($isOverwritableFile($entry)) {
                $plan['copied'][] = $entry;
            }
            $plan['movein'][] = $entry;
        }

        return $plan;
    }

    /** Absoluter Pfad des Tauschjournals (INFO-4). */
    public static function swapJournalPath(): string
    {
        return rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::UPDATE_SWAP_JOURNAL);
    }

    /**
     * Tauschjournal lesen (INFO-4). `null`, wenn keins vorliegt oder es kein Objekt ist.
     *
     * @return array<string, mixed>|null
     */
    public static function readSwapJournal(): ?array
    {
        $file = self::swapJournalPath();
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file, false, null, 0, 1048576), true);

        return is_array($data) ? $data : [];
    }

    /**
     * Schreibt das Tauschjournal atomar (Temp-Datei, fsync, rename) nach cache/.update-swap.json.
     *
     * @param array{backup: list<string>, copied: list<string>, movein: list<string>} $plan
     */
    private function writeSwapJournal(string $targetDir, string $sourceDir, string $backupPath, array $plan, string $phase = 'swapping'): string
    {
        $file = self::swapJournalPath();
        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('Verzeichnis für das Tauschjournal konnte nicht angelegt werden: ' . $directory);
        }
        $normalize = static fn (array $entries): array => array_map(static fn (string $entry): string => str_replace(DIRECTORY_SEPARATOR, '/', $entry), $entries);
        // Das Staging ist das direkte Geschwister des Ziels (365cms_upd_stage_*); die Paketwurzel liegt darin oder darunter.
        $stage = (string) ($this->pendingSwapJournal['stage'] ?? '');
        if ($stage === '') {
            $stage = rtrim($sourceDir, '/\\');
            $parent = dirname(rtrim($targetDir, '/\\'));
            while (dirname($stage) !== $parent && dirname($stage) !== $stage) {
                $stage = dirname($stage);
            }
        }
        $lockFile = '';
        try {
            $lockFile = JobLock::path('update-install');
        } catch (\Throwable) {
        }
        $journal = [
            'format' => self::UPDATE_SWAP_JOURNAL_FORMAT,
            'phase' => $phase,
            'pid' => getmypid(),
            'host' => (string) (gethostname() ?: ''),
            'started_at' => date('c'),
            'from_version' => (string) ($this->pendingSwapJournal['from_version'] ?? ''),
            'to_version' => (string) ($this->pendingSwapJournal['to_version'] ?? ''),
            'target' => rtrim($targetDir, '/\\'),
            'source' => rtrim($sourceDir, '/\\'),
            'stage' => $stage,
            'backup' => rtrim($backupPath, '/\\'),
            'lock_file' => $lockFile,
            'plan' => [
                'backup' => $normalize($plan['backup']),
                'copied' => $normalize($plan['copied']),
                'movein' => $normalize($plan['movein']),
            ],
        ];
        $json = json_encode($journal, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $handle = @fopen($temporary, 'xb');
        $written = false;
        if (is_resource($handle)) {
            $written = fwrite($handle, $json . "\n") === strlen($json) + 1 && fflush($handle) && (!function_exists('fsync') || fsync($handle));
            fclose($handle);
        }
        if (!$written || !@rename($temporary, $file)) {
            @unlink($temporary);
            throw new \RuntimeException('Tauschjournal konnte nicht geschrieben werden: ' . $file);
        }
        @chmod($file, 0640);

        return $file;
    }

    private function clearSwapJournal(?string $journal): void
    {
        if ($journal !== null && is_file($journal) && !@unlink($journal)) {
            Logger::instance()->withChannel('updates.service')->error('Update swap journal could not be removed.', ['path' => $journal]);
        }
    }

    /** Gehört `$directory` zum Tauschjournal (Staging oder Rollback)? Solche Verzeichnisse bleiben liegen. */
    private function swapJournalReferences(string $directory): bool
    {
        $journal = self::readSwapJournal();
        if ($journal === null) {
            return false;
        }
        $directory = rtrim($directory, '/\\');

        return in_array($directory, self::swapJournalWorkdirs($journal), true);
    }

    /**
     * Arbeitsverzeichnisse eines Tauschjournals: Staging und Rollback-Container. FILES-08 (4.3.6): `backup` nennt
     * `<Container>/root`; bis 4.3.5 war es der Container selbst.
     *
     * @param array<string, mixed> $journal
     * @return list<string>
     */
    private static function swapJournalWorkdirs(array $journal): array
    {
        $backup = rtrim((string) ($journal['backup'] ?? ''), '/\\');
        if ($backup !== '' && basename($backup) === self::UPDATE_ROLLBACK_ROOT_DIR) {
            $backup = dirname($backup);
        }

        return array_values(array_filter([rtrim((string) ($journal['stage'] ?? ''), '/\\'), $backup]));
    }

    /**
     * Orte der Arbeitsverzeichnisse: `core` = Elternordner des CMS-Verzeichnisses (Core-Updates), `plugin`/`theme` =
     * plugins/ bzw. themes/ (Plugin- und Theme-Updates legen Staging und Rollback neben dem Ziel an).
     *
     * @return array<string, string>
     */
    private static function updateWorkdirRoots(): array
    {
        $abspath = rtrim((string) ABSPATH, '/\\');

        return [
            'core' => dirname($abspath),
            'plugin' => defined('PLUGIN_PATH') ? rtrim((string) constant('PLUGIN_PATH'), '/\\') : $abspath . DIRECTORY_SEPARATOR . 'plugins',
            'theme' => defined('THEME_PATH') ? rtrim((string) constant('THEME_PATH'), '/\\') : $abspath . DIRECTORY_SEPARATOR . 'themes',
        ];
    }

    /**
     * Arbeitsverzeichnisse abgebrochener Updates (`365cms_upd_stage_*`, `365cms_upd_backup_*`) neben dem CMS-Verzeichnis
     * sowie in plugins/ und themes/, die zu keinem Tauschjournal gehören. `$minAgeSeconds` = 0 liefert alle.
     *
     * @return list<array{path: string, kind: string, age: int, has_files: bool}>
     */
    public static function findUpdateWorkdirs(int $minAgeSeconds = self::UPDATE_WORKDIR_STALE_SECONDS): array
    {
        $referenced = self::swapJournalWorkdirs(self::readSwapJournal() ?? []);
        $found = [];
        foreach (array_unique(self::updateWorkdirRoots()) as $root) {
            foreach (is_dir($root) ? (scandir($root) ?: []) : [] as $entry) {
                if (preg_match(self::UPDATE_WORKDIR_PATTERN, $entry, $match) !== 1) {
                    continue;
                }
                $path = $root . DIRECTORY_SEPARATOR . $entry;
                if (!is_dir($path) || is_link($path) || in_array($path, $referenced, true)) {
                    continue;
                }
                $age = max(0, time() - (int) @filemtime($path));
                if ($age < $minAgeSeconds) {
                    continue;
                }
                $found[] = ['path' => $path, 'kind' => $match[1], 'age' => $age, 'has_files' => self::treeHasFiles($path)];
            }
        }

        return $found;
    }

    private static function treeHasFiles(string $directory): bool
    {
        try {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $item) {
                if (!$item instanceof \SplFileInfo || !$item->isDir() || $item->isLink()) {
                    return true;
                }
            }
        } catch (\UnexpectedValueException) {
            return true;
        }

        return false;
    }

    /**
     * NEW-UM-02 / INFO-4 (4.3.4): Reste abgebrochener Updates unter der Sperre update-install aufräumen. Staging-
     * Verzeichnisse sind dann verwaist und werden gelöscht (neben dem CMS-Verzeichnis erst nach 6 Stunden). Ein Rollback-Container in plugins/ bzw. themes/ mit genau einem
     * Unterordner `<slug>` (Layout seit 4.3.4) oder mit `<slug>.php` als Plugin-Datei (Layout bis 4.3.3) wird
     * zurückgeschoben, wenn `plugins/<slug>` bzw. `themes/<slug>` fehlt. Rollback-Verzeichnisse mit Inhalt, die nicht
     * zurückgeschoben werden können, bleiben liegen (nie blind löschen), werden protokolliert und per .htaccess gesperrt;
     * leere werden entfernt. Verzeichnisse aus einem Tauschjournal bleiben unberührt.
     *
     * @return array{removed: list<string>, restored: list<string>, kept: list<string>}
     */
    private function cleanupUpdateWorkdirs(): array
    {
        $result = ['removed' => [], 'restored' => [], 'kept' => []];
        $journalPending = is_file(self::swapJournalPath());
        foreach (self::updateWorkdirRoots() as $kind => $root) {
            if ($kind === 'core' && $journalPending) {
                continue;
            }
            foreach (is_dir($root) ? $this->listDirectoryEntries($root) : [] as $entry) {
                if (preg_match(self::UPDATE_WORKDIR_PATTERN, $entry, $match) !== 1) {
                    continue;
                }
                $path = $root . DIRECTORY_SEPARATOR . $entry;
                if (!is_dir($path) || is_link($path) || $this->swapJournalReferences($path)) {
                    continue;
                }
                // Den Elternordner des CMS-Verzeichnisses teilen sich ggf. mehrere Installationen, deren Sperre
                // update-install hier nicht gilt: dort nur Reste, die älter als 6 Stunden sind.
                if ($kind === 'core' && time() - (int) @filemtime($path) < self::UPDATE_WORKDIR_STALE_SECONDS) {
                    continue;
                }
                try {
                    if ($match[1] === 'backup' && $kind !== 'core') {
                        $restored = $this->restoreComponentFromBackup($root, $path, $kind);
                        if ($restored !== null) {
                            $result['restored'][] = $kind . ':' . $restored;
                            Logger::instance()->withChannel('updates.service')->warning('Abgebrochenes Update: fehlendes Verzeichnis aus dem Rollback zurückgeschoben.', [
                                'type' => $kind,
                                'slug' => $restored,
                                'backup' => $entry,
                            ]);
                        }
                    }
                    if ($match[1] === 'stage' || !$this->directoryContainsFiles($path)
                        || array_diff($this->listDirectoryEntries($path), ['.htaccess']) === []) {
                        $this->removeDirectory($path);
                        $result['removed'][] = $entry;
                        continue;
                    }
                    $this->protectUpdateWorkdir($path);
                    $result['kept'][] = $entry;
                    Logger::instance()->withChannel('updates.service')->warning('Rollback-Verzeichnis eines abgebrochenen Updates gefunden; Inhalt prüfen und danach löschen.', [
                        'type' => $kind,
                        'directory' => $entry,
                    ]);
                } catch (\Throwable $e) {
                    Logger::instance()->withChannel('updates.service')->warning('Arbeitsverzeichnis eines abgebrochenen Updates konnte nicht aufgeräumt werden.', [
                        'directory' => $entry,
                        'exception_class' => $e::class,
                    ]);
                }
            }
        }

        return $result;
    }

    /** NEW-UM-02: Slug aus einem Rollback-Container bestimmen und zurückschieben, wenn das Ziel fehlt. */
    private function restoreComponentFromBackup(string $root, string $backupPath, string $kind): ?string
    {
        // Die eigene Sperrdatei eines früher behaltenen Rests zählt nicht mit.
        $children = array_values(array_diff($this->listDirectoryEntries($backupPath), ['.htaccess']));
        $slugPattern = '/^[a-z0-9][a-z0-9_-]*\z/i';
        // Layout seit 4.3.4: genau ein Unterordner <slug>.
        if (count($children) === 1 && preg_match($slugPattern, $children[0]) === 1 && is_dir($backupPath . DIRECTORY_SEPARATOR . $children[0])
            && !is_link($backupPath . DIRECTORY_SEPARATOR . $children[0])) {
            $slug = $children[0];
            $target = $root . DIRECTORY_SEPARATOR . $slug;
            if (file_exists($target) || is_link($target)) {
                return null;
            }

            return rename($backupPath . DIRECTORY_SEPARATOR . $slug, $target) ? $slug : null;
        }
        // Layout bis 4.3.3 (nur Plugins): Der Container ist das alte Plugin-Verzeichnis; <slug>.php mit Kopf „Plugin Name:“.
        if ($kind !== 'plugin') {
            return null;
        }
        $candidates = [];
        foreach ($children as $child) {
            $file = $backupPath . DIRECTORY_SEPARATOR . $child;
            if (str_ends_with($child, '.php') && is_file($file) && !is_link($file) && preg_match($slugPattern, substr($child, 0, -4)) === 1
                && str_contains((string) @file_get_contents($file, false, null, 0, 8192), 'Plugin Name:')) {
                $candidates[] = substr($child, 0, -4);
            }
        }
        if (count($candidates) !== 1) {
            return null;
        }
        $slug = strtolower($candidates[0]);
        $target = $root . DIRECTORY_SEPARATOR . $slug;
        if (file_exists($target) || is_link($target)) {
            return null;
        }
        // Eine früher von protectUpdateWorkdir() angelegte Sperre gehört nicht ins Plugin.
        $htaccess = $backupPath . DIRECTORY_SEPARATOR . '.htaccess';
        if (is_file($htaccess) && trim((string) @file_get_contents($htaccess)) === self::WORKDIR_HTACCESS) {
            @unlink($htaccess);
        }
        @chmod($backupPath, 0755);

        return rename($backupPath, $target) ? $slug : null;
    }

    /** Liegen gebliebenes Rollback-Verzeichnis mit Inhalt: Webzugriff sperren (Apache) und Rechte einschränken. */
    private function protectUpdateWorkdir(string $path): void
    {
        $htaccess = $path . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, self::WORKDIR_HTACCESS . "\n");
        }
        @chmod($path, 0700);
    }

    private function directoryContainsFiles(string $directory): bool
    {
        if (!is_dir($directory)) {
            return false;
        }
        try {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $item) {
                if (!$item instanceof \SplFileInfo || !$item->isDir() || $item->isLink()) {
                    return true;
                }
            }
        } catch (\UnexpectedValueException) {
            return true;
        }

        return false;
    }

    /** Verschiebt `$relative` von `$fromRoot` nach `$toRoot` und legt fehlende Elternordner an. */
    private function moveUpdateEntry(string $fromRoot, string $toRoot, string $relative): bool
    {
        $to = $toRoot . DIRECTORY_SEPARATOR . $relative;
        $parent = dirname($to);
        if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
            return false;
        }

        return rename($fromRoot . DIRECTORY_SEPARATOR . $relative, $to);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;

            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
                continue;
            }

            if (file_exists($path) || is_link($path)) {
                unlink($path);
            }
        }

        rmdir($directory);
    }

    private function isAllowedInstallTarget(string $targetDir, string $type): bool
    {
        $targetDir = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $targetDir), DIRECTORY_SEPARATOR);
        if ($targetDir === '') {
            return false;
        }

        if ($type === 'core') {
            $root = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) ABSPATH), DIRECTORY_SEPARATOR);

            return $targetDir === $root && !is_link($targetDir);
        }

        $root = match ($type) {
            'plugin' => defined('PLUGIN_PATH') ? (string) PLUGIN_PATH : (string) ABSPATH . 'plugins' . DIRECTORY_SEPARATOR,
            'theme' => defined('THEME_PATH') ? (string) THEME_PATH : (string) ABSPATH . 'themes' . DIRECTORY_SEPARATOR,
            default => '',
        };

        if ($root === '') {
            return false;
        }

        $normalizedRoot = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $root), DIRECTORY_SEPARATOR);
        if ($normalizedRoot === '') {
            return false;
        }

        if ($targetDir === $normalizedRoot || !str_starts_with($targetDir, $normalizedRoot . DIRECTORY_SEPARATOR)) {
            return false;
        }

        $relativeTarget = substr($targetDir, strlen($normalizedRoot) + 1);
        if ($relativeTarget === ''
            || str_contains($relativeTarget, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/', $relativeTarget) !== 1
        ) {
            return false;
        }

        if (is_link($targetDir)) {
            return false;
        }

        $parentDir = dirname($targetDir);
        $realParentDir = realpath($parentDir);
        $realRoot = realpath($normalizedRoot);

        return $realParentDir !== false && $realRoot !== false && $realParentDir === $realRoot && !is_link($parentDir);
    }

    private function failInstallResult(string $action, string $message, array $context = [], ?\Throwable $exception = null): array
    {
        if ($exception !== null) {
            $context['exception_type'] = get_class($exception);
            $context['exception_message'] = $this->sanitizeInstallDiagnostic($exception->getMessage());
        }

        $context = $this->sanitizeInstallContext($context);

        \CMS\Logger::instance()->withChannel('updates.service')->error($message, $context);
        \CMS\AuditLogger::instance()->log(
            \CMS\AuditLogger::CAT_SYSTEM,
            $action,
            $message,
            'updates',
            null,
            $context,
            'error'
        );
        // 4.3.0 (W3.3): Alarm `update.failed`; eine belegte Installationssperre ist kein Fehler.
        if ($message !== self::INSTALL_LOCK_BUSY_MESSAGE) {
            $this->notify('cms_update_install_failed', $action, (string) ($context['type'] ?? ''));
        }

        return ['success' => false, 'message' => $message . ' Bitte Logs prüfen.', 'sha256_verified' => false];
    }

    /**
     * 4.3.0 (W3.3): Ergebnis einer frischen Core-Prüfung (nicht aus dem Cache) für den Alarm `update.critical`.
     *
     * @param array<string, mixed> $result
     */
    private function notifyCoreChecked(array $result): void
    {
        $this->notify('cms_update_core_checked', [
            'current_version' => (string) ($result['current_version'] ?? ''),
            'latest_version' => (string) ($result['latest_version'] ?? ''),
            'update_available' => !empty($result['update_available']),
            'critical' => !empty($result['critical']),
        ]);
    }

    /** Löst eine Anknüpfung aus; ein werfender Listener ändert das Ergebnis von Prüfung oder Installation nicht. */
    private function notify(string $action, mixed ...$args): void
    {
        try {
            \CMS\Hooks::doAction($action, ...$args);
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('updates.service')->warning('Update notification listener failed.', [
                'action' => $action,
                'exception_class' => $e::class,
            ]);
        }
    }

    private function isAllowedSensitiveRemoteUrl(string $url): bool
    {
        return $this->normalizeSensitiveRemoteUrl($url) !== '';
    }

    private function isAllowedSensitiveRemoteHost(string $host): bool
    {
        if (in_array($host, self::ALLOWED_UPDATE_HOSTS, true)) {
            return true;
        }

        return str_ends_with($host, '.githubusercontent.com');
    }

    private function sanitizeInstallDiagnostic(string $value): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', trim($value)) ?? '';
        $value = preg_replace('/(password|passwd|pwd|token|secret|apikey|api_key|access_token|refresh_token)=([^\s&]+)/i', '$1=[redacted]', $value) ?? $value;

        if (function_exists('mb_substr')) {
            return (string) mb_substr($value, 0, 500, 'UTF-8');
        }

        return substr($value, 0, 500);
    }

    private function sanitizeInstallContext(array $context): array
    {
        $sanitized = [];

        foreach ($context as $key => $value) {
            $normalizedKey = strtolower((string) $key);

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeInstallContext($value);
                continue;
            }

            if (str_contains($normalizedKey, 'password')
                || str_contains($normalizedKey, 'token')
                || str_contains($normalizedKey, 'secret')
                || str_contains($normalizedKey, 'api_key')
            ) {
                $sanitized[$key] = '[redacted]';
                continue;
            }

            $stringValue = $this->sanitizeInstallDiagnostic((string) $value);
            $sanitized[$key] = str_contains($normalizedKey, 'url') ? $this->sanitizeUrlForInstallLog($stringValue) : $stringValue;
        }

        return $sanitized;
    }

    private function sanitizeUrlForInstallLog(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return $url;
        }

        $scheme = (string) ($parts['scheme'] ?? '');
        $host = (string) ($parts['host'] ?? '');
        if ($scheme === '' || $host === '') {
            return $url;
        }

        $safeUrl = $scheme . '://' . $host . (string) ($parts['path'] ?? '');
        if (!empty($parts['query'])) {
            parse_str((string) $parts['query'], $queryParams);
            foreach ($queryParams as $queryKey => $queryValue) {
                $queryKeyString = strtolower((string) $queryKey);
                if (str_contains($queryKeyString, 'token')
                    || str_contains($queryKeyString, 'secret')
                    || str_contains($queryKeyString, 'signature')
                    || str_contains($queryKeyString, 'key')
                ) {
                    $queryParams[$queryKey] = '[redacted]';
                }
            }

            $safeQuery = http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);
            if ($safeQuery !== '') {
                $safeUrl .= '?' . $safeQuery;
            }
        }

        return $safeUrl;
    }
}

