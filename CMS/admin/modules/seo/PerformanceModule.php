<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\Hooks;
use CMS\Http\PublicPageOptimizer;
use CMS\MigrationManager;
use CMS\Ops\JobLock;
use CMS\Services\BatchJobService;
use CMS\Services\EditorJs\EmbedProviders;
use CMS\Services\Media\AvifDerivativeService;
use CMS\Services\Media\MediaReferenceRepairService;
use CMS\Services\Media\WebpConversionService;
use CMS\Services\MediaService;
use CMS\Services\OpcacheWarmupService;
use CMS\Services\Performance\CriticalCssService;
use CMS\Services\PerformanceSafetyNetService;
use CMS\Services\RevisionMaintenanceService;

if (!class_exists('PerformanceModule', false)) {

final class PerformanceModule
{
    // Audit 4.3.6 FILES-10: statt der Sonderregel für alte elFinder-Vorschaubilder überspringt shouldExcludeMediaPath()
    // alle versteckten Ordner und Dateien unter uploads/.
    private const MEDIA_EXCLUDED_PATH_PARTS = [
        '/cache/performance-webp-backups/',
        '\\cache\\performance-webp-backups\\',
    ];

    private const CAPACITY_WARNING_FREE_BYTES = 1073741824;
    private const CAPACITY_CRITICAL_FREE_BYTES = 536870912;
    /** Ab dieser freien Menge ist eine hohe prozentuale Belegung kein Engpass (große Platten gemeinsamer Server). */
    private const CAPACITY_RELAXED_FREE_BYTES = 21474836480;
    /** InnoDB hält in größeren Tabellen 4 bis 7 MB frei; OPTIMIZE lohnt sich erst darüber. */
    private const OPTIMIZE_MIN_FREE_BYTES = 8388608;
    private const OPTIMIZE_MIN_FREE_SHARE = 0.1;
    private const ACTIVE_QUEUE_LOCK_WINDOW_MINUTES = 15;
    private const MEDIA_JOB_STATUS_MAX_FILE_BYTES = 1048576;
    private const BROWSER_CACHE_TTL_OPTIONS = ['259200', '604800', '2678400'];

    private const DEFAULT_SETTINGS = [
        'perf_lazy_loading' => '1',
        'perf_lazy_loading_eager_images' => '1',
        'perf_minify_css' => '0',
        'perf_minify_js' => '0',
        'perf_browser_cache' => '1',
        'perf_page_cache' => '1',
        'perf_browser_cache_ttl' => '604800',
        'perf_html_cache_ttl' => '300',
        'perf_webp_uploads' => '1',
        'perf_strip_exif' => '1',
        'perf_auto_clear_content_cache' => '1',
        'perf_session_timeout_admin' => '28800',
        'perf_session_timeout_member' => '2592000',
        'perf_critical_css' => '0',
        'perf_critical_css_themes' => '',
        'perf_critical_css_keep' => '',
        'perf_delay_js' => '',
        'perf_delay_js_timeout' => '5',
        'perf_embeds_mode' => 'click',
        'perf_embeds_link_only' => '',
        'embed_peertube_hosts' => '',
        'embed_sharepoint_hosts' => '',
        'perf_prefetch' => '0',
        'perf_retention_revisions' => '0',
        'perf_retention_cache' => '0',
    ];

    private const BOOLEAN_SETTING_KEYS = [
        'perf_lazy_loading',
        'perf_minify_css',
        'perf_minify_js',
        'perf_browser_cache',
        'perf_page_cache',
        'perf_webp_uploads',
        'perf_strip_exif',
        'perf_auto_clear_content_cache',
        'perf_critical_css',
        'perf_prefetch',
        'perf_retention_cache',
    ];

    private const SETTING_KEYS_BY_ACTION = [
        'save_settings' => [
            'perf_lazy_loading',
            'perf_lazy_loading_eager_images',
            'perf_minify_css',
            'perf_minify_js',
            'perf_browser_cache',
            'perf_page_cache',
            'perf_browser_cache_ttl',
            'perf_html_cache_ttl',
            'perf_auto_clear_content_cache',
            'perf_session_timeout_admin',
            'perf_session_timeout_member',
        ],
        'save_cache_settings' => [
            'perf_page_cache',
            'perf_browser_cache',
            'perf_browser_cache_ttl',
            'perf_html_cache_ttl',
            'perf_auto_clear_content_cache',
        ],
        'save_media_settings' => [
            'perf_lazy_loading',
            'perf_lazy_loading_eager_images',
            'perf_browser_cache',
            'perf_browser_cache_ttl',
            'perf_webp_uploads',
            'perf_strip_exif',
        ],
        'save_session_settings' => [
            'perf_session_timeout_admin',
            'perf_session_timeout_member',
        ],
        'save_loading_settings' => [
            'perf_critical_css',
            'perf_critical_css_themes',
            'perf_critical_css_keep',
            'perf_delay_js',
            'perf_delay_js_timeout',
            'perf_embeds_mode',
            'perf_embeds_link_only',
            'embed_peertube_hosts',
            'embed_sharepoint_hosts',
            'perf_prefetch',
        ],
        'save_retention_settings' => [
            'perf_retention_revisions',
            'perf_retention_cache',
        ],
    ];

    private const MAX_MISSING_IMAGES = 50;
    private const MAX_AUDIT_STRING_LENGTH = 240;
    private const MAX_HISTORY_EVENTS = 30;

    private readonly \CMS\Database $db;
    private readonly \CMS\CacheManager $cacheManager;
    private readonly \CMS\Services\SystemService $systemService;
    private readonly PerformanceSafetyNetService $safetyNetService;
    private readonly string $prefix;
    /** @var array<string, bool> */
    private array $tableExistsCache = [];

    public function __construct()
    {
        $this->db = \CMS\Database::instance();
        $this->cacheManager = \CMS\CacheManager::instance();
        $this->systemService = \CMS\Services\SystemService::instance();
        $this->safetyNetService = PerformanceSafetyNetService::getInstance();
        $this->prefix = $this->db->getPrefix();
    }

    public function getData(): array
    {
        $settings = $this->getSettings();
        $cache = $this->getCacheMetrics();
        $media = $this->getMediaMetrics();
        $database = $this->getDatabaseMetrics();
        $sessions = $this->getSessionMetrics();
        $phpInfo = $this->getPhpInfo();
        $history = $this->getPerformanceHistoryState();

        return [
            'cache_size' => (int)($cache['file_cache']['size_bytes'] ?? 0),
            'cache_files' => (int)($cache['file_cache']['files'] ?? 0),
            'session_size' => (int)($sessions['session_dir_size'] ?? 0),
            'session_files' => (int)($sessions['session_dir_files'] ?? 0),
            'upload_size' => (int)($media['upload_size'] ?? 0),
            'db_size' => (int)($database['total_size_bytes'] ?? 0),
            'php_info' => $phpInfo,
            'settings' => $settings,
            'overview' => [
                'cache_score' => $cache['health_score'],
                'media_score' => $media['health_score'],
                'database_score' => $database['health_score'],
                'session_score' => $sessions['health_score'],
            ],
            'cache' => $cache,
            'media' => $media,
            'database' => $database,
            'sessions' => $sessions,
            'history' => $history,
        ];
    }

    public function getSectionData(string $section): array
    {
        return match ($section) {
            'cache' => (function (): array {
                $cache = $this->getCacheMetrics();

                return [
                    'cache' => $cache,
                    'safety' => [
                        'cache' => $this->safetyNetService->getLatestCacheSnapshot(),
                    ],
                    'capacity' => $this->getCapacityPrecheck('cache', ['cache' => $cache]),
                ];
            })(),
            'database' => (function (): array {
                $database = $this->getDatabaseMetrics();

                return [
                    'database' => $database,
                    'settings' => $this->getSettings(),
                    'safety' => [
                        'database' => $this->safetyNetService->getLatestDatabaseSnapshot(),
                    ],
                    'capacity' => $this->getCapacityPrecheck('database', ['database' => $database]),
                ];
            })(),
            'media' => (function (): array {
                $media = $this->getMediaMetrics();

                $webp = WebpConversionService::getInstance();
                $jobs = BatchJobService::getInstance();
                $activeJob = $webp->activeJob();
                $latestJob = $webp->latestJob();

                return [
                    'media' => $media,
                    'webp_job' => [
                        'active' => $activeJob !== null ? $jobs->toPublic($activeJob) : null,
                        'latest' => $latestJob !== null ? $jobs->toPublic($latestJob) : null,
                        'is_rollback' => ($latestJob['state']['mode'] ?? '') === 'rollback',
                        'rollback_count' => $webp->rollbackCount(),
                    ],
                    'settings' => $this->getSettings(),
                    'capacity' => $this->getCapacityPrecheck('media', ['media' => $media]),
                ];
            })(),
            'sessions' => [
                'sessions' => $this->getSessionMetrics(),
                'settings' => $this->getSettings(),
            ],
            'settings' => [
                'settings' => $this->getSettings(),
                'php_info' => $this->getPhpInfo(),
            ],
            'overview' => $this->getData(),
            default => $this->getData(),
        };
    }

    public function handleAction(string $section, string $action, array $post): array
    {
        $startedAt = microtime(true);

        $result = match ($action) {
            'clear_all_cache' => $this->clearAllCacheLayers(),
            'clear_file_cache' => $this->clearFileCache(),
            'rollback_cache_cleanup' => $this->rollbackCacheCleanup(),
            'clear_opcache' => $this->clearOpcache(),
            'warmup_opcache' => $this->warmupOpcache(),
            'optimize_database' => $this->optimizeDatabase(),
            'repair_tables' => $this->repairDatabase(),
            'prune_revisions' => $this->pruneRevisions($post),
            'rollback_database_maintenance' => $this->rollbackDatabaseMaintenance(),
            'clear_expired_sessions' => $this->clearExpiredSessions(),
            'convert_media_to_webp' => $this->convertMediaLibraryToWebp($post),
            'rollback_webp_conversion' => $this->rollbackLastWebpConversion(),
            'repair_media_references' => $this->repairMediaReferences($post),
            'generate_critical_css' => $this->generateCriticalCss(),
            'clear_critical_css' => $this->clearCriticalCss(),
            'save_settings', 'save_cache_settings', 'save_media_settings', 'save_session_settings', 'save_loading_settings', 'save_retention_settings' => $this->saveSettings($post, $action),
            default => ['success' => false, 'error' => 'Unbekannte Aktion.'],
        };

        $this->recordPerformanceHistory($section, $action, $post, $result, $startedAt);

        return $result;
    }

    /** @return array<string, mixed> */
    private function getPerformanceHistoryState(): array
    {
        try {
            $rows = $this->loadPerformanceHistoryRows(true);
            $sourceMode = 'standardized';

            if ($rows === []) {
                $rows = $this->loadPerformanceHistoryRows(false);
                $sourceMode = 'legacy';
            }

            $entries = [];
            foreach ($rows as $row) {
                $entry = $this->normalizePerformanceHistoryEntry($row);
                if ($entry !== null) {
                    $entries[] = $entry;
                }
            }

            $successCount = 0;
            $partialCount = 0;
            $errorCount = 0;
            $durationTotal = 0;
            $durationCount = 0;

            foreach ($entries as $entry) {
                $result = (string) ($entry['result'] ?? 'success');
                if ($result === 'error') {
                    ++$errorCount;
                } elseif ($result === 'partial') {
                    ++$partialCount;
                } else {
                    ++$successCount;
                }

                if (($entry['duration_ms'] ?? null) !== null) {
                    $durationTotal += (int) $entry['duration_ms'];
                    ++$durationCount;
                }
            }

            $note = $sourceMode === 'standardized'
                ? 'Die Historie wird read-only aus standardisierten Performance-Audit-Einträgen gespeist.'
                : 'Die Historie fällt fail-soft auf bereits vorhandene Performance-Audits zurück; Trigger- und Laufzeitdaten erscheinen dabei nur, wenn sie zuvor schon in den Metadaten protokolliert wurden.';

            return [
                'entries' => $entries,
                'summary' => [
                    'total' => count($entries),
                    'success_count' => $successCount,
                    'partial_count' => $partialCount,
                    'error_count' => $errorCount,
                    'avg_duration_ms' => $durationCount > 0 ? (int) round($durationTotal / $durationCount) : null,
                ],
                'source_mode' => $sourceMode,
                'note' => $note,
                'unavailable' => false,
            ];
        } catch (\Throwable $e) {
            AuditLogger::instance()->log(
                AuditLogger::CAT_SYSTEM,
                'performance.history.load_failed',
                'Performance-Historie konnte nicht geladen werden',
                'performance',
                null,
                ['exception' => $this->sanitizeAuditString($e::class, 120)],
                'error'
            );

            return [
                'entries' => [],
                'summary' => [
                    'total' => 0,
                    'success_count' => 0,
                    'partial_count' => 0,
                    'error_count' => 0,
                    'avg_duration_ms' => null,
                ],
                'source_mode' => 'unavailable',
                'note' => 'Die Performance-Historie ist derzeit nicht verfügbar.',
                'unavailable' => true,
            ];
        }
    }

    /** @return list<object> */
    private function loadPerformanceHistoryRows(bool $standardizedOnly): array
    {
        $where = $standardizedOnly
            ? "action LIKE 'performance.history.%'"
            : "(action LIKE 'performance.cache.%' OR action LIKE 'performance.database.%' OR action LIKE 'performance.sessions.%' OR action LIKE 'performance.media.%' OR action LIKE 'performance.settings.%')";

        return $this->db->get_results(
            "SELECT id, user_id, category, action, description, severity, metadata, created_at
             FROM {$this->prefix}audit_log
             WHERE {$where}
             ORDER BY created_at DESC, id DESC
             LIMIT " . self::MAX_HISTORY_EVENTS
        ) ?: [];
    }

    /** @param object $row @return array<string, mixed>|null */
    private function normalizePerformanceHistoryEntry(object $row): ?array
    {
        $metadata = $this->decodeAuditMetadata($row->metadata ?? null);
        $actionPayload = $this->normalizePerformanceHistoryActionPayload((string) ($row->action ?? ''));
        if ($actionPayload === null) {
            return null;
        }

        $section = (string) ($actionPayload['section'] ?? 'overview');
        $action = (string) ($actionPayload['action'] ?? '');
        $trigger = $this->normalizePerformanceHistoryTrigger((string) ($metadata['trigger'] ?? 'admin'));
        $result = $this->normalizePerformanceHistoryResult(
            (string) ($metadata['result'] ?? ''),
            (string) ($row->severity ?? 'info'),
            $action
        );
        $message = $this->sanitizeAuditString(
            (string) ($metadata['message'] ?? ($row->description ?? '')),
            180
        );
        $userId = (int) ($row->user_id ?? 0);

        return [
            'created_at' => (string) ($row->created_at ?? ''),
            'section' => $section,
            'section_label' => $this->mapPerformanceHistorySectionLabel($section),
            'action' => $action,
            'action_label' => $this->mapPerformanceHistoryActionLabel($section, $action),
            'trigger' => $trigger,
            'trigger_label' => $this->mapPerformanceHistoryTriggerLabel($trigger),
            'result' => $result,
            'result_label' => $this->mapPerformanceHistoryResultLabel($result),
            'result_badge' => $this->mapPerformanceHistoryResultBadge($result),
            'duration_ms' => $this->normalizePositiveNullable($metadata['duration_ms'] ?? null),
            'user_label' => $userId > 0 ? 'User #' . $userId : 'System',
            'message' => $message,
        ];
    }

    /** @return array<string, mixed> */
    private function decodeAuditMetadata(mixed $rawMetadata): array
    {
        if (!is_string($rawMetadata) || trim($rawMetadata) === '') {
            return [];
        }

        $decoded = json_decode($rawMetadata, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @return array{section:string,action:string}|null */
    private function normalizePerformanceHistoryActionPayload(string $action): ?array
    {
        $action = trim($action);
        if ($action === '') {
            return null;
        }

        if (str_starts_with($action, 'performance.history.')) {
            $normalized = substr($action, strlen('performance.history.'));
            $parts = explode('.', $normalized, 2);
            if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
                return ['section' => $parts[0], 'action' => $parts[1]];
            }
        }

        return match ($action) {
            'performance.cache.clear_all' => ['section' => 'cache', 'action' => 'clear_all_cache'],
            'performance.cache.clear_file' => ['section' => 'cache', 'action' => 'clear_file_cache'],
            'performance.cache.rollback' => ['section' => 'cache', 'action' => 'rollback_cache_cleanup'],
            'performance.cache.clear_opcache' => ['section' => 'cache', 'action' => 'clear_opcache'],
            'performance.cache.warmup_opcache' => ['section' => 'cache', 'action' => 'warmup_opcache'],
            'performance.database.optimize' => ['section' => 'database', 'action' => 'optimize_database'],
            'performance.database.repair' => ['section' => 'database', 'action' => 'repair_tables'],
            'performance.database.prune_revisions' => ['section' => 'database', 'action' => 'prune_revisions'],
            'performance.database.rollback' => ['section' => 'database', 'action' => 'rollback_database_maintenance'],
            'performance.sessions.clear_expired' => ['section' => 'sessions', 'action' => 'clear_expired_sessions'],
            'performance.media.convert_webp' => ['section' => 'media', 'action' => 'convert_media_to_webp'],
            'performance.media.rollback_webp' => ['section' => 'media', 'action' => 'rollback_webp_conversion'],
            'performance.media.repair_references' => ['section' => 'media', 'action' => 'repair_media_references'],
            'performance.settings.save', 'performance.settings.save_failed' => ['section' => 'settings', 'action' => 'save_settings'],
            default => null,
        };
    }

    private function normalizePerformanceHistoryTrigger(string $trigger): string
    {
        $trigger = strtolower(trim($trigger));

        return match ($trigger) {
            'admin', 'manual', 'cron', 'system', 'rollback' => $trigger,
            default => 'admin',
        };
    }

    private function normalizePerformanceHistoryResult(string $result, string $severity, string $action): string
    {
        $result = strtolower(trim($result));
        if (in_array($result, ['success', 'partial', 'error'], true)) {
            return $result;
        }

        if ($action === 'save_settings' && str_contains(strtolower($severity), 'error')) {
            return 'error';
        }

        return in_array(strtolower(trim($severity)), ['error', 'critical'], true) ? 'error' : 'success';
    }

    private function mapPerformanceHistorySectionLabel(string $section): string
    {
        return match ($section) {
            'cache' => 'Cache',
            'database' => 'Datenbank',
            'media' => 'Medien',
            'sessions' => 'Sessions',
            'settings' => 'Einstellungen',
            default => 'Performance',
        };
    }

    private function mapPerformanceHistoryActionLabel(string $section, string $action): string
    {
        return match ($action) {
            'clear_all_cache' => 'Alle Cache-Layer leeren',
            'clear_file_cache' => 'Nur Datei-Cache leeren',
            'rollback_cache_cleanup' => 'Cache-Bereinigung zurückrollen',
            'clear_opcache' => 'OPcache zurücksetzen',
            'warmup_opcache' => 'OPcache-Warmup',
            'optimize_database' => 'Tabellen optimieren',
            'repair_tables' => 'Tabellen prüfen & reparieren',
            'prune_revisions' => 'Alte Revisionen bereinigen',
            'rollback_database_maintenance' => 'DB-Wartung zurückrollen',
            'clear_expired_sessions' => 'Abgelaufene Sessions bereinigen',
            'convert_media_to_webp' => 'Medien zu WebP konvertieren',
            'rollback_webp_conversion' => 'WebP-Konvertierung zurückrollen',
            'repair_media_references' => 'Bildverweise reparieren',
            'save_cache_settings' => 'Cache-Einstellungen speichern',
            'save_media_settings' => 'Medien-Performance speichern',
            'save_session_settings' => 'Session-Einstellungen speichern',
            'save_loading_settings' => 'Ladeverhalten speichern',
            'save_retention_settings' => 'Regelmäßige Bereinigung speichern',
            'generate_critical_css' => 'Kritisches CSS erzeugen',
            'clear_critical_css' => 'Kritisches CSS verwerfen',
            'save_settings' => $section === 'settings' ? 'Performance-Einstellungen speichern' : 'Performance-Einstellungen speichern',
            default => $action !== '' ? $action : 'Performance-Maßnahme',
        };
    }

    private function mapPerformanceHistoryTriggerLabel(string $trigger): string
    {
        return match ($trigger) {
            'admin' => 'Admin-Aktion',
            'manual' => 'Manuell',
            'cron' => 'Cron',
            'system' => 'System',
            'rollback' => 'Rollback',
            default => 'Admin-Aktion',
        };
    }

    private function mapPerformanceHistoryResultLabel(string $result): string
    {
        return match ($result) {
            'partial' => 'teilweise',
            'error' => 'fehlgeschlagen',
            default => 'erfolgreich',
        };
    }

    private function mapPerformanceHistoryResultBadge(string $result): string
    {
        return match ($result) {
            'partial' => 'warning',
            'error' => 'danger',
            default => 'success',
        };
    }

    /** @return int|null */
    private function normalizePositiveNullable(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $normalized = (int) $value;

        return $normalized >= 0 ? $normalized : null;
    }

    private function recordPerformanceHistory(string $section, string $action, array $post, array $result, float $startedAt): void
    {
        $section = trim($section);
        $action = trim($action);

        if ($section === '' || $action === '') {
            return;
        }

        $resultState = $this->determinePerformanceHistoryOutcome($result);
        $severity = match ($resultState) {
            'error' => 'error',
            'partial' => 'warning',
            default => 'info',
        };

        $message = (string) ($result['message'] ?? $result['error'] ?? '');
        $metadata = [
            'section' => $section,
            'trigger' => 'admin',
            'result' => $resultState,
            'duration_ms' => max(0, (int) round((microtime(true) - $startedAt) * 1000)),
            'message' => $this->sanitizeAuditString($message, 180),
        ];

        foreach ($this->buildPerformanceHistoryContext($section, $action, $post) as $key => $value) {
            $metadata[$key] = $value;
        }

        AuditLogger::instance()->log(
            AuditLogger::CAT_SYSTEM,
            'performance.history.' . $section . '.' . $action,
            'Performance-Historie: ' . $this->mapPerformanceHistoryActionLabel($section, $action),
            'performance',
            null,
            $metadata,
            $severity
        );
    }

    private function determinePerformanceHistoryOutcome(array $result): string
    {
        if (empty($result['success'])) {
            return 'error';
        }

        $message = strtolower((string) ($result['message'] ?? ''));
        if ($message !== '' && preg_match('/\b[1-9]\d*\s+fehlgeschlagen\b/u', $message) === 1) {
            return 'partial';
        }

        return 'success';
    }

    /** @return array<string, scalar|null> */
    private function buildPerformanceHistoryContext(string $section, string $action, array $post): array
    {
        if ($action === 'convert_media_to_webp') {
            return [
                'mode' => (string) (($post['webp_mode'] ?? '') === 'dry_run' ? 'dry_run' : 'live'),
                'batch_limit' => WebpConversionService::normalizeBatchSize($post['webp_batch_limit'] ?? null),
                'replace_originals' => !empty($post['webp_replace_originals']),
            ];
        }

        return match ($action) {
            'repair_media_references' => ['mode' => (string) (($post['repair_mode'] ?? '') === 'apply' ? 'live' : 'dry_run')],
            'prune_revisions' => ['revision_keep' => (int) ($post['revision_keep'] ?? 0)],
            'save_cache_settings' => ['settings_scope' => 'cache'],
            'save_media_settings' => ['settings_scope' => 'media'],
            'save_session_settings' => ['settings_scope' => 'sessions'],
            'save_loading_settings' => ['settings_scope' => 'loading'],
            'save_retention_settings' => ['settings_scope' => 'retention'],
            'save_settings' => ['settings_scope' => $section],
            default => [],
        };
    }

    private function getSettings(): array
    {
        $keys = array_keys(self::DEFAULT_SETTINGS);
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $rows = $this->db->get_results(
            "SELECT option_name, option_value FROM {$this->prefix}settings WHERE option_name IN ({$placeholders})",
            $keys
        );

        $settings = self::DEFAULT_SETTINGS;
        foreach ($rows as $row) {
            $name = (string)($row->option_name ?? '');
            if ($name !== '' && array_key_exists($name, $settings)) {
                $settings[$name] = (string)($row->option_value ?? '');
            }
        }

        try {
            $settings = self::applyMediaUploadFlags($settings, MediaService::getInstance()->getSettings());
        } catch (\Throwable) {
            // Gespeicherte Werte bzw. Defaults bleiben, wenn die Medienkonfiguration nicht lesbar ist.
        }

        return $settings;
    }

    /**
     * Audit 4.2.0 (AP-13, 13.3): WebP beim Upload und EXIF-Entfernung wirken nur über die Medien-Einstellungen
     * (`config/media-settings.json`, `auto_webp`/`strip_exif`); `perf_webp_uploads`/`perf_strip_exif` sind deren Spiegel.
     * Bisher galt der Spiegel, sobald er einmal gespeichert war: Nach einer Änderung unter Medien → Einstellungen zeigte
     * diese Seite den alten Stand, und das nächste Speichern hier schrieb ihn in die Medien-Einstellungen zurück.
     *
     * @param array<string, string> $settings
     * @param array<string, mixed>  $mediaSettings
     * @return array<string, string>
     */
    private static function applyMediaUploadFlags(array $settings, array $mediaSettings): array
    {
        if (array_key_exists('auto_webp', $mediaSettings)) {
            $settings['perf_webp_uploads'] = !empty($mediaSettings['auto_webp']) ? '1' : '0';
        }
        if (array_key_exists('strip_exif', $mediaSettings)) {
            $settings['perf_strip_exif'] = !empty($mediaSettings['strip_exif']) ? '1' : '0';
        }

        return $settings;
    }

    private function getPhpInfo(): array
    {
        $opcacheStatus = $this->getOpcacheStatus();

        return [
            'version' => PHP_VERSION,
            'memory_limit' => (string)ini_get('memory_limit'),
            'max_execution' => (string)ini_get('max_execution_time'),
            'upload_max' => (string)ini_get('upload_max_filesize'),
            'post_max' => (string)ini_get('post_max_size'),
            'opcache_enabled' => $opcacheStatus !== false,
            'gzip_enabled' => extension_loaded('zlib'),
            'brotli_configured' => $this->isHtaccessModuleConfigured('mod_brotli'),
            'deflate_configured' => $this->isHtaccessModuleConfigured('mod_deflate'),
            'opcache_memory_used' => isset($opcacheStatus['memory_usage']['used_memory']) ? (int)$opcacheStatus['memory_usage']['used_memory'] : 0,
            'opcache_memory_free' => isset($opcacheStatus['memory_usage']['free_memory']) ? (int)$opcacheStatus['memory_usage']['free_memory'] : 0,
        ];
    }

    private function getCacheMetrics(): array
    {
        $status = $this->cacheManager->getStatus();
        $warmupStatus = OpcacheWarmupService::getInstance()->getStatus(30);
        $cacheDir = ABSPATH . 'cache/';
        $oldestAge = null;
        $newestAge = null;

        if (is_dir($cacheDir)) {
            $files = glob($cacheDir . '*') ?: [];
            foreach ($files as $file) {
                if (!is_file($file)) {
                    continue;
                }

                $age = time() - (int)filemtime($file);
                $oldestAge = $oldestAge === null ? $age : max($oldestAge, $age);
                $newestAge = $newestAge === null ? $age : min($newestAge, $age);
            }
        }

        $activeDbCache = (int)($this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}cache WHERE expires_at IS NULL OR expires_at > NOW()") ?? 0);
        $expiredDbCache = (int)($this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}cache WHERE expires_at IS NOT NULL AND expires_at <= NOW()") ?? 0);

        $apcuInfo = $status['apcu']['info'] ?? null;
        $apcuHits = is_array($apcuInfo) ? (int)($apcuInfo['num_hits'] ?? 0) : 0;
        $apcuMisses = is_array($apcuInfo) ? (int)($apcuInfo['num_misses'] ?? 0) : 0;
        $hitRatio = ($apcuHits + $apcuMisses) > 0 ? round(($apcuHits / ($apcuHits + $apcuMisses)) * 100, 1) : null;

        $fileCacheFiles = (int)($status['file_cache']['files'] ?? 0);
        $fileCacheSizeText = (string)($status['file_cache']['size'] ?? '0 B');
        $fileCacheSizeBytes = $this->getDirSize($cacheDir);

        $healthScore = 100;
        if ($expiredDbCache > 100) {
            $healthScore -= 15;
        }
        if ($oldestAge !== null && $oldestAge > 86400) {
            $healthScore -= 10;
        }
        if ($hitRatio !== null && $hitRatio < 70.0) {
            $healthScore -= 10;
        }

        return [
            'health_score' => max(0, $healthScore),
            'file_cache' => [
                'files' => $fileCacheFiles,
                'size' => $fileCacheSizeText,
                'size_bytes' => $fileCacheSizeBytes,
                'writable' => (bool)($status['file_cache']['writable'] ?? false),
                'directory' => '/cache/',
                'oldest_age' => $oldestAge,
                'newest_age' => $newestAge,
            ],
            'apcu' => [
                'enabled' => (bool)($status['apcu']['enabled'] ?? false),
                'hits' => $apcuHits,
                'misses' => $apcuMisses,
                'hit_ratio' => $hitRatio,
            ],
            'opcache' => [
                'enabled' => (bool)($status['opcache']['enabled'] ?? false),
                'used_memory' => (int)($status['opcache']['status']['memory_usage']['used_memory'] ?? 0),
                'free_memory' => (int)($status['opcache']['status']['memory_usage']['free_memory'] ?? 0),
                'cached_scripts' => (int)($status['opcache']['status']['opcache_statistics']['num_cached_scripts'] ?? 0),
                'hits' => (int)($status['opcache']['status']['opcache_statistics']['hits'] ?? 0),
                'misses' => (int)($status['opcache']['status']['opcache_statistics']['misses'] ?? 0),
                'warmup' => $warmupStatus,
            ],
            'db_cache' => [
                'active_entries' => $activeDbCache,
                'expired_entries' => $expiredDbCache,
            ],
            'purge_preview' => [
                'file_count' => $fileCacheFiles,
                'file_size_bytes' => $fileCacheSizeBytes,
                'apcu_reset' => (bool)($status['apcu']['enabled'] ?? false),
                'opcache_reset' => (bool)($status['opcache']['enabled'] ?? false),
                'restores_runtime_caches' => false,
                'rollback_window_seconds' => $this->safetyNetService->getRollbackWindowSeconds(),
            ],
        ];
    }

    private function getMediaMetrics(): array
    {
        $uploadDir = ABSPATH . 'uploads/';
        $uploadSize = is_dir($uploadDir) ? $this->getDirSize($uploadDir, [$this, 'shouldExcludeMediaPath']) : 0;

        $mediaTotals = [
            'total_files' => 0,
            'total_size' => 0,
            'missing_alt' => 0,
            'webp_files' => 0,
        ];

        // 4.3.7: Dateien zählen, nicht Datensätze. Einen Datensatz bekommt ein Bild erst, wenn Metadaten gespeichert werden.
        $withAltText = [];
        try {
            foreach ($this->db->get_results("SELECT filepath FROM {$this->prefix}media WHERE COALESCE(alt_text, '') <> ''") as $row) {
                $withAltText[(string) preg_replace('#^/?uploads/#', '', (string) $row->filepath)] = true;
            }
        } catch (\Throwable) {
        }
        $imagePaths = [];

        $largestImages = [];
        if (is_dir($uploadDir)) {
            foreach ($this->createMediaIterator($uploadDir) as $file) {
                if (!$file->isFile()) {
                    continue;
                }

                $mediaTotals['total_files']++;
                $mediaTotals['total_size'] += (int)$file->getSize();
                $extension = strtolower((string)$file->getExtension());
                if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                    continue;
                }
                $mediaTotals['webp_files'] += $extension === 'webp' ? 1 : 0;
                $imagePaths[str_replace('\\', '/', substr($file->getPathname(), strlen($uploadDir)))] = true;

                $largestImages[] = ['file' => $file->getPathname(), 'size' => (int)$file->getSize(), 'is_webp' => $extension === 'webp'];
            }
        }

        $mediaTotals['missing_alt'] = $this->countImagesWithoutAltText($imagePaths, $withAltText);

        usort($largestImages, static fn(array $a, array $b): int => $b['size'] <=> $a['size']);
        // 4.3.7: Maße nur für die zehn angezeigten Bilder lesen, nicht für jede Datei der Bibliothek.
        $largestImages = array_map(function (array $image): array {
            $dimensions = $this->getImageSize($image['file']) ?: [0, 0];

            return [
                'path' => $this->toRelativeRuntimePath($image['file']),
                'size' => $image['size'],
                'width' => (int)($dimensions[0] ?? 0),
                'height' => (int)($dimensions[1] ?? 0),
                'is_webp' => $image['is_webp'],
            ];
        }, array_slice($largestImages, 0, 10));

        $webp = WebpConversionService::getInstance();
        $webpInventory = $webp->inventory();

        $oversizedCount = 0;
        foreach ($largestImages as $image) {
            if ($image['size'] > 500 * 1024 || $image['width'] > 2560) {
                $oversizedCount++;
            }
        }

        $healthScore = 100;
        if ($mediaTotals['missing_alt'] > 0) {
            $healthScore -= min(25, $mediaTotals['missing_alt']);
        }
        if ($oversizedCount > 0) {
            $healthScore -= min(20, $oversizedCount * 5);
        }

        return [
            'health_score' => max(0, $healthScore),
            'upload_size' => $uploadSize,
            'library' => $mediaTotals,
            'largest_images' => $largestImages,
            'oversized_images' => $oversizedCount,
            'conversion' => [
                'supported' => $webp->isSupported(),
                'convertible_files' => count($webpInventory['open']),
                'convertible_bytes' => $webpInventory['open_bytes'],
                'converted_files' => count($webpInventory['done']),
                'skipped' => $webpInventory['skipped'],
                'candidates' => $webpInventory['candidates'],
            ],
        ];
    }

    /**
     * 4.3.7: Dry-Run oder Start des Auftrags; die Verarbeitung läuft in Batches über WebpConversionService.
     */
    /**
     * Bilder ohne Alt-Text; erzeugte Größen (`bild-small.jpg`) und WebP-Fassungen neben einem Original zählen nicht.
     *
     * @param array<string, true> $images Pfade in uploads/
     * @param array<string, true> $withAltText
     */
    private function countImagesWithoutAltText(array $images, array $withAltText): int
    {
        $originals = [];
        foreach ($images as $path => $_) {
            $extension = strtolower((string) pathinfo((string) $path, PATHINFO_EXTENSION));
            if ($extension !== 'webp') {
                $originals[(string) preg_replace('/\.[A-Za-z0-9]+$/', '', (string) $path)] = true;
            }
        }
        $missing = 0;
        foreach ($images as $path => $_) {
            $path = (string) $path;
            $stem = (string) preg_replace('/\.[A-Za-z0-9]+$/', '', $path);
            $base = AvifDerivativeService::isSizeVariant($path) ? (string) preg_replace('/-[a-z]+$/', '', $stem) : '';
            if (isset($withAltText[$path])
                || ($base !== '' && (isset($originals[$base]) || isset($images[$base . '.webp'])))
                || (str_ends_with(strtolower($path), '.webp') && isset($originals[$stem]))) {
                continue;
            }
            $missing++;
        }

        return $missing;
    }

    private function convertMediaLibraryToWebp(array $post = []): array
    {
        $service = WebpConversionService::getInstance();
        if (!$service->isSupported()) {
            return ['success' => false, 'error' => 'WebP-Konvertierung ist auf diesem Server nicht verfügbar.'];
        }

        $batchSize = WebpConversionService::normalizeBatchSize($post['webp_batch_limit'] ?? null);
        $replaceOriginals = !empty($post['webp_replace_originals']);
        if ((string)($post['webp_mode'] ?? '') === 'dry_run') {
            $inventory = $service->inventory();
            $total = count($inventory['open']) + ($replaceOriginals ? count($inventory['done']) : 0);

            return [
                'success' => true,
                'message' => sprintf(
                    'Dry-Run: %d Bild%s würde%s in %d Batch%s à %d verarbeitet, %d ha%s bereits eine WebP-Fassung, %d werden übersprungen. Es wurden keine Dateien geändert.',
                    $total,
                    $total === 1 ? '' : 'er',
                    $total === 1 ? '' : 'n',
                    (int)ceil($total / $batchSize),
                    (int)ceil($total / $batchSize) === 1 ? '' : 'es',
                    $batchSize,
                    count($inventory['done']),
                    count($inventory['done']) === 1 ? 't' : 'ben',
                    array_sum($inventory['skipped'])
                ),
            ];
        }

        $started = $service->start($batchSize, $replaceOriginals, !empty($post['webp_retry_skipped']), $this->currentUserId());
        if ($started['job'] === null) {
            return ['success' => true, 'message' => 'Alle geeigneten Bilder haben bereits eine WebP-Fassung.'];
        }
        if ($started['resumed']) {
            return ['success' => true, 'message' => 'Es läuft bereits ein Auftrag; er wird fortgesetzt.', 'webp_job' => true];
        }

        return ['success' => true, 'message' => sprintf('WebP-Konvertierung gestartet: %d Bild(er) in Batches zu je %d.', (int)$started['job']['total'], $batchSize), 'webp_job' => true];
    }

    private function rollbackLastWebpConversion(): array
    {
        $started = WebpConversionService::getInstance()->startRollback($this->currentUserId());
        if ($started['job'] === null) {
            return ['success' => false, 'error' => 'Kein WebP-Rollback-Manifest gefunden.'];
        }
        if ($started['resumed']) {
            return ['success' => false, 'error' => 'Es läuft noch ein WebP-Auftrag. Bitte erst abschließen oder abbrechen.'];
        }

        return ['success' => true, 'message' => sprintf('Zurückrollen gestartet: %d Bild(er).', (int)$started['job']['total']), 'webp_job' => true];
    }

    /** 4.3.11: Verweise auf fehlende Bilder prüfen oder auf die vorhandene Fassung umstellen. */
    private function repairMediaReferences(array $post): array
    {
        if (WebpConversionService::getInstance()->activeJob() !== null) {
            return ['success' => false, 'error' => 'Es läuft noch ein WebP-Auftrag. Bitte erst abschließen oder abbrechen.'];
        }
        $report = (new MediaReferenceRepairService($this->db))->run(($post['repair_mode'] ?? '') !== 'apply', MediaReferenceRepairService::WEB_SECONDS);
        $details = [];
        foreach (array_slice($report['missing'], 0, self::MAX_MISSING_IMAGES) as $entry) {
            $details[] = 'Fehlt: uploads/' . $entry['path'] . ' (' . implode('; ', $entry['used_in']) . ')';
        }
        if (count($report['missing']) > self::MAX_MISSING_IMAGES) {
            $details[] = sprintf('… und %d weitere. Vollständige Liste: php cli.php media:repair-references --dry-run', count($report['missing']) - self::MAX_MISSING_IMAGES);
        }

        return ['success' => true, 'message' => MediaReferenceRepairService::summary($report), 'details' => $details];
    }

    private function currentUserId(): ?int
    {
        $userId = (int)(\CMS\Auth::instance()->getCurrentUser()->id ?? 0);

        return $userId > 0 ? $userId : null;
    }

    private function getDatabaseMetrics(): array
    {
        $tables = [];
        $totalSize = 0;
        $totalOverhead = 0;

        $this->refreshTableStatistics();
        try {
            // 4.3.6 (INJECT-02): `_` im Präfix maskiert (ESCAPE '!') und jede Zeile exakt nachgeprüft; `cms_%` zählte bis 4.3.5
            // auch Tabellen anderer Installationen (`cms2_posts`) mit, und die Wartungsvorschau listete sie. Spalten mit Alias:
            // MySQL 8 liefert die Spaltennamen von information_schema sonst großgeschrieben.
            $tables = array_values(array_filter(
                $this->db->get_results(
                    "SELECT TABLE_NAME AS table_name,
                            ENGINE AS engine,
                            TABLE_ROWS AS table_rows,
                            DATA_LENGTH AS data_length,
                            INDEX_LENGTH AS index_length,
                            DATA_FREE AS data_free
                     FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA = DATABASE()
                     AND TABLE_NAME LIKE ? ESCAPE '!'
                     ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC",
                    [\CMS\Database::prefixLikePattern($this->prefix)]
                ),
                fn (object $table): bool => \CMS\Database::hasTablePrefix((string) ($table->table_name ?? ''), $this->prefix)
            ));
        } catch (\Throwable) {
            $tables = [];
        }

        $tableMetrics = [];
        $optimizeSupportedEngines = ['INNODB', 'MYISAM', 'ARCHIVE'];
        $repairSupportedEngines = ['MYISAM', 'ARCHIVE', 'CSV'];
        $repairSupportedCount = 0;
        $optimizeTables = [];
        $recoverableBytes = 0;
        $revisionBytes = 0;
        $revisionTables = array_map(fn (string $table): string => $this->prefix . $table, array_keys(RevisionMaintenanceService::TABLES));
        foreach ($tables as $table) {
            $size = (int)($table->data_length ?? 0) + (int)($table->index_length ?? 0);
            $overhead = (int)($table->data_free ?? 0);
            $engine = strtoupper((string)($table->engine ?? ''));
            $optimizeSupported = in_array($engine, $optimizeSupportedEngines, true);
            $repairSupported = in_array($engine, $repairSupportedEngines, true);
            $totalSize += $size;
            $totalOverhead += $overhead;

            if ($repairSupported) {
                $repairSupportedCount++;
            }
            $name = (string)($table->table_name ?? '');
            $optimizeRecommended = $optimizeSupported && self::isOptimizeWorthwhile($engine, $size, $overhead);
            if ($optimizeRecommended) {
                $optimizeTables[] = $name;
                $recoverableBytes += $overhead;
            }
            if (in_array($name, $revisionTables, true)) {
                $revisionBytes += $size;
            }

            $tableMetrics[] = [
                'name' => $name,
                'engine' => $engine !== '' ? $engine : 'UNKNOWN',
                'rows' => (int)($table->table_rows ?? 0),
                'size' => $size,
                'overhead' => $overhead,
                'optimize_recommended' => $optimizeRecommended,
                'repair_supported' => $repairSupported,
            ];
        }

        // 4.3.9: Beiträge und Seiten; bis 4.3.8 zählten nur die Revisionen der Seiten.
        $revisions = (new RevisionMaintenanceService($this->db))->counts();
        $expiredSessions = (int)($this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}sessions WHERE expires_at IS NOT NULL AND expires_at <= NOW()") ?? 0);
        $expiredCache = (int)($this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}cache WHERE expires_at IS NOT NULL AND expires_at <= NOW()") ?? 0);
        $failedLoginActions = \CMS\Security::FAILED_LOGIN_ACTIONS;
        $failedLogins24h = (int)($this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}login_attempts WHERE attempted_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)"
            . " AND action IN (" . implode(', ', array_fill(0, count($failedLoginActions), '?')) . ")",
            $failedLoginActions
        ) ?? 0);

        $healthScore = 100;
        if ($recoverableBytes > 20 * 1024 * 1024) {
            $healthScore -= 20;
        }
        if ($revisionBytes > 50 * 1024 * 1024 && $revisionBytes > $totalSize / 3 && $revisions['removable'][10] > 0) {
            $healthScore -= 10;
        }
        // Sitzungen löscht der tägliche Löschlauf einen Tag nach Ablauf; einzelne abgelaufene Einträge sind normal.
        if ($expiredSessions > 1000 || $expiredCache > 100) {
            $healthScore -= 10;
        }

        return [
            'health_score' => max(0, $healthScore),
            'total_size_bytes' => $totalSize,
            'total_overhead_bytes' => $totalOverhead,
            'table_count' => count($tableMetrics),
            'top_tables' => array_slice($tableMetrics, 0, 15),
            'recoverable_bytes' => $recoverableBytes,
            'maintenance_preview' => [
                'repair_supported_count' => $repairSupportedCount,
                'optimize_tables' => $optimizeTables,
                'rollback_window_seconds' => $this->safetyNetService->getRollbackWindowSeconds(),
            ],
            'revisions' => $revisions + ['size_bytes' => $revisionBytes],
            'expired_sessions' => $expiredSessions,
            'expired_cache_entries' => $expiredCache,
            'failed_logins_last_24h' => $failedLogins24h,
        ];
    }

    /** Lohnt sich OPTIMIZE TABLE? Der freie Platz einer InnoDB-Tabelle bis etwa 7 MB ist Reserve und kommt sofort wieder. */
    public static function isOptimizeWorthwhile(string $engine, int $size, int $free): bool
    {
        if ($engine !== 'INNODB') {
            return $free > 0;
        }

        return $free >= self::OPTIMIZE_MIN_FREE_BYTES && $free >= $size * self::OPTIMIZE_MIN_FREE_SHARE;
    }

    /** MySQL 8 puffert Tabellengrößen bis zu 24 Stunden; nach einer Wartung stünden sonst die alten Werte da. */
    private function refreshTableStatistics(): void
    {
        try {
            $pdo = $this->db->getPdo();
            if (stripos((string) $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION), 'mariadb') === false) {
                $pdo->exec('SET SESSION information_schema_stats_expiry = 0');
            }
        } catch (\Throwable) {
            // MySQL 5.7 kennt die Variable nicht und puffert auch nicht.
        }
    }

    private function getSessionMetrics(): array
    {
        $sessionDir = ABSPATH . 'sessions/';
        $sessionDirFiles = is_dir($sessionDir) ? count(glob($sessionDir . '*') ?: []) : 0;
        $sessionDirSize = is_dir($sessionDir) ? $this->getDirSize($sessionDir) : 0;

        $activeSessions = (int)($this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}sessions WHERE expires_at IS NULL OR expires_at > NOW()") ?? 0);
        $expiredSessions = (int)($this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}sessions WHERE expires_at IS NOT NULL AND expires_at <= NOW()") ?? 0);
        $recentSessions = [];

        try {
            $recentSessions = $this->db->get_results(
                "SELECT id, user_id, ip_address, user_agent, last_activity, expires_at
                 FROM {$this->prefix}sessions
                 ORDER BY last_activity DESC
                 LIMIT 10"
            );
        } catch (\Throwable) {
            $recentSessions = [];
        }

        $settings = $this->getSettings();
        $healthScore = 100;
        if ($expiredSessions > 50) {
            $healthScore -= 20;
        }
        if ($activeSessions > 200) {
            $healthScore -= 10;
        }

        return [
            'health_score' => max(0, $healthScore),
            'active_sessions' => $activeSessions,
            'expired_sessions' => $expiredSessions,
            'session_dir_files' => $sessionDirFiles,
            'session_dir_size' => $sessionDirSize,
            'recent_sessions' => array_map(function (object $session): array {
                return [
                    'id' => (string)($session->id ?? ''),
                    'user_id' => (int)($session->user_id ?? 0),
                    'ip_address' => $this->maskIpAddress((string)($session->ip_address ?? '')),
                    'user_agent' => $this->sanitizeUserAgent((string)($session->user_agent ?? '')),
                    'last_activity' => (string)($session->last_activity ?? ''),
                    'expires_at' => (string)($session->expires_at ?? ''),
                ];
            }, $recentSessions),
            'timeouts' => [
                'admin' => (int)$settings['perf_session_timeout_admin'],
                'member' => (int)$settings['perf_session_timeout_member'],
            ],
        ];
    }

    /** @param array<string, mixed> $sectionData @return array<string, mixed> */
    private function getCapacityPrecheck(string $section, array $sectionData = []): array
    {
        $diskTotal = @disk_total_space(ABSPATH);
        $diskFree = @disk_free_space(ABSPATH);
        $diskUsed = ($diskTotal !== false && $diskFree !== false) ? max(0, (int) $diskTotal - (int) $diskFree) : 0;
        $diskUsedPercent = ($diskTotal !== false && (int) $diskTotal > 0)
            ? round(($diskUsed / (int) $diskTotal) * 100, 1)
            : null;

        $recommendedFreeBytes = $this->getRecommendedCapacityReserveBytes($section, $sectionData);
        $loadAverage = $this->getLoadAverageSnapshot();
        $activeJobs = $this->getActiveBackgroundCapacityJobs();
        $warnings = [];

        if ($diskFree === false || $diskTotal === false) {
            $warnings[] = [
                'level' => 'warning',
                'title' => 'Freien Speicher derzeit nicht messbar',
                'detail' => 'Der Server liefert aktuell keine belastbaren Disk-Werte. Optimierungsjobs sollten nur mit zusätzlicher Vorsicht gestartet werden.',
            ];
        } else {
            if ((int) $diskFree < max(self::CAPACITY_CRITICAL_FREE_BYTES, (int) round($recommendedFreeBytes * 0.5))) {
                $warnings[] = [
                    'level' => 'danger',
                    'title' => 'Kritisch wenig freier Speicher',
                    'detail' => 'Nur ' . $this->formatBytes((int) $diskFree) . ' frei; empfohlener Puffer für diesen Job: ' . $this->formatBytes($recommendedFreeBytes) . '.',
                ];
            } elseif ((int) $diskFree < max(self::CAPACITY_WARNING_FREE_BYTES, $recommendedFreeBytes)) {
                $warnings[] = [
                    'level' => 'warning',
                    'title' => 'Freier Speicher knapp',
                    'detail' => 'Aktuell frei: ' . $this->formatBytes((int) $diskFree) . '; empfohlener Puffer: ' . $this->formatBytes($recommendedFreeBytes) . '.',
                ];
            }

            if ($diskUsedPercent !== null && $diskUsedPercent >= 90.0 && (int) $diskFree < self::CAPACITY_RELAXED_FREE_BYTES) {
                $warnings[] = [
                    'level' => $diskUsedPercent >= 95.0 ? 'danger' : 'warning',
                    'title' => 'Hohe Disk-Auslastung',
                    'detail' => 'Die Partition unter ABSPATH ist bereits zu ' . number_format((float) $diskUsedPercent, 1, ',', '.') . ' % belegt.',
                ];
            }
        }

        // 4.3.9: Die Last gilt für den ganzen Server. Auf gemeinsam genutzten Systemen ist sie dauerhaft hoch und sagt nichts
        // über diese Website aus; sie wird nur angezeigt und nicht bewertet (bis 4.3.8 feste Grenzen 4 und 8).

        if ($activeJobs !== []) {
            $warnings[] = [
                'level' => 'warning',
                'title' => 'Parallele Hintergrundjobs erkannt',
                'detail' => implode(' · ', array_map(static fn(array $job): string => (string) ($job['detail'] ?? $job['label'] ?? ''), $activeJobs)),
            ];
        }

        $status = 'success';
        foreach ($warnings as $warning) {
            if (($warning['level'] ?? '') === 'danger') {
                $status = 'danger';
                break;
            }

            if (($warning['level'] ?? '') === 'warning') {
                $status = 'warning';
            }
        }

        return [
            'status' => $status,
            'status_label' => $status === 'danger' ? 'Engpass' : ($status === 'warning' ? 'Beobachten' : 'Bereit'),
            'disk_total_bytes' => $diskTotal !== false ? (int) $diskTotal : 0,
            'disk_free_bytes' => $diskFree !== false ? (int) $diskFree : 0,
            'disk_used_percent' => $diskUsedPercent,
            'recommended_free_bytes' => $recommendedFreeBytes,
            'load_1m' => $loadAverage['one_minute'],
            'load_5m' => $loadAverage['five_minutes'],
            'load_15m' => $loadAverage['fifteen_minutes'],
            'active_jobs' => $activeJobs,
            'active_job_count' => count($activeJobs),
            'warnings' => $warnings,
            // Hinweis im Bestätigungsdialog, nur bei Warnungen.
            'confirm_suffix' => $warnings !== [] ? ' Achtung: ' . implode(', ', array_column($warnings, 'title')) . '.' : '',
        ];
    }

    /** @param array<string, mixed> $sectionData */
    private function getRecommendedCapacityReserveBytes(string $section, array $sectionData): int
    {
        return match ($section) {
            'cache' => max(
                268435456,
                min(2147483648, (int) (($sectionData['cache']['purge_preview']['file_size_bytes'] ?? 0)))
            ),
            'database' => max(
                1073741824,
                min(4294967296, (int) round(((int) ($sectionData['database']['total_size_bytes'] ?? 0)) * 0.10))
            ),
            'media' => max(
                536870912,
                min(2147483648, $this->estimateMediaBatchReserveBytes((array) ($sectionData['media']['conversion']['candidates'] ?? [])))
            ),
            default => self::CAPACITY_WARNING_FREE_BYTES,
        };
    }

    /** @param array<int, array<string, mixed>> $candidates */
    private function estimateMediaBatchReserveBytes(array $candidates): int
    {
        $bytes = 0;
        $count = 0;

        foreach ($candidates as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }

            $bytes += max(0, (int) ($candidate['size'] ?? 0));
            ++$count;

            if ($count >= WebpConversionService::DEFAULT_BATCH_SIZE) {
                break;
            }
        }

        return $bytes > 0 ? $bytes * 2 : 536870912;
    }

    /** @return array{one_minute:?float,five_minutes:?float,fifteen_minutes:?float} */
    private function getLoadAverageSnapshot(): array
    {
        $load = false;
        if (function_exists('sys_getloadavg')) {
            $load = @sys_getloadavg();
        } elseif (function_exists('getloadavg')) {
            $load = @getloadavg();
        }

        if (!is_array($load)) {
            return [
                'one_minute' => null,
                'five_minutes' => null,
                'fifteen_minutes' => null,
            ];
        }

        $normalize = static function (mixed $value): ?float {
            return is_numeric($value) ? round((float) $value, 2) : null;
        };

        return [
            'one_minute' => $normalize($load[0] ?? null),
            'five_minutes' => $normalize($load[1] ?? null),
            'fifteen_minutes' => $normalize($load[2] ?? null),
        ];
    }

    /** @return list<array<string, string>> */
    private function getActiveBackgroundCapacityJobs(): array
    {
        $jobs = [];

        $mailQueueJobs = $this->countActiveMailQueueLocks();
        if ($mailQueueJobs > 0) {
            $jobs[] = [
                'label' => 'Mail-Queue',
                'detail' => $mailQueueJobs . ' Mail-Queue-Job(s) aktuell gesperrt oder in Verarbeitung.',
            ];
        }

        $mediaJob = $this->getActiveMediaDerivativeJobSignal();
        if ($mediaJob !== null) {
            $jobs[] = $mediaJob;
        }

        return $jobs;
    }

    private function countActiveMailQueueLocks(): int
    {
        $tableName = $this->prefix . 'mail_queue';
        if (!$this->tableExistsByFullName($tableName)) {
            return 0;
        }

        try {
            return (int) ($this->db->get_var(
                "SELECT COUNT(*) FROM {$tableName} WHERE status = 'processing' AND locked_at IS NOT NULL AND locked_at >= DATE_SUB(NOW(), INTERVAL " . self::ACTIVE_QUEUE_LOCK_WINDOW_MINUTES . " MINUTE)"
            ) ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @return array<string, string>|null */
    private function getActiveMediaDerivativeJobSignal(): ?array
    {
        $path = ABSPATH . 'config/media-processing-job.json';
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $fileSize = @filesize($path);
        if ($fileSize === false || $fileSize <= 0 || $fileSize > self::MEDIA_JOB_STATUS_MAX_FILE_BYTES) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            return null;
        }

        $status = strtolower(trim((string) ($decoded['status'] ?? 'queued')));
        $total = max(0, (int) ($decoded['total'] ?? 0));
        $processed = max(0, min($total, (int) ($decoded['processed'] ?? $decoded['cursor'] ?? 0)));
        if (!in_array($status, ['queued', 'running'], true) || $processed >= $total) {
            return null;
        }

        return [
            'label' => 'Medien-Derivat-Job',
            'detail' => 'Medien-Derivat-Job aktiv: ' . $processed . ' / ' . $total . ' Datei(en), Status ' . $status . '.',
        ];
    }

    private function tableExistsByFullName(string $tableName): bool
    {
        if (array_key_exists($tableName, $this->tableExistsCache)) {
            return $this->tableExistsCache[$tableName];
        }

        try {
            // 4.3.6 (INJECT-02): exakter Vergleich statt `SHOW TABLES LIKE` (dort ist `_` ein Platzhalter).
            $this->tableExistsCache[$tableName] = $this->db->tableExists($tableName);
        } catch (\Throwable) {
            $this->tableExistsCache[$tableName] = false;
        }

        return $this->tableExistsCache[$tableName];
    }

    private function clearAllCacheLayers(): array
    {
        $snapshot = $this->safetyNetService->createCacheSnapshot('clear_all_cache');
        if (empty($snapshot['success'])) {
            return ['success' => false, 'error' => (string)($snapshot['error'] ?? 'Vor der Cache-Bereinigung konnte kein Snapshot erstellt werden.')];
        }

        $snapshotInfo = is_array($snapshot['snapshot'] ?? null) ? $snapshot['snapshot'] : [];
        $report = $this->cacheManager->clearAll();
        $warmup = (!empty($report['opcache']))
            ? OpcacheWarmupService::getInstance()->warmTopFiles(30, true)
            : ['success' => false, 'message' => 'Warmup übersprungen, weil OPcache nicht geleert wurde.'];
        $details = [];
        foreach (($report['details'] ?? []) as $label => $message) {
            $details[] = $label . ': ' . $message;
        }
        if (!empty($report['opcache'])) {
            $details[] = 'warmup: ' . ($warmup['message'] ?? 'nicht ausgeführt');
        }

        // ADDED: Vollständige Cache-Bereinigung im Audit-Log erfassen.
        AuditLogger::instance()->log(
            AuditLogger::CAT_SYSTEM,
            'performance.cache.clear_all',
            'Alle Cache-Layer bereinigt',
            'cache',
            null,
            [
                'details' => $this->sanitizeAuditArray((array)($report['details'] ?? [])),
                'warmup' => $this->summarizeWarmupResult($warmup),
                'snapshot_id' => $this->sanitizeAuditString((string)($snapshotInfo['snapshot_id'] ?? ''), 64),
            ],
            'warning'
        );

        Hooks::doAction('performance_cache_purged', 'all', $report);
        Hooks::doAction('performance_cdn_purge_requested', [
            'scope' => 'all',
            'source' => 'performance.cache.clear_all',
            'purged_at' => date('c'),
        ]);

        return [
            'success' => true,
            'message' => 'Alle Cache-Layer bereinigt. ' . implode(' | ', $details) . $this->buildCacheRollbackHint($snapshotInfo),
        ];
    }

    private function clearFileCache(): array
    {
        $snapshot = $this->safetyNetService->createCacheSnapshot('clear_file_cache');
        if (empty($snapshot['success'])) {
            return ['success' => false, 'error' => (string)($snapshot['error'] ?? 'Vor der Cache-Bereinigung konnte kein Snapshot erstellt werden.')];
        }

        $snapshotInfo = is_array($snapshot['snapshot'] ?? null) ? $snapshot['snapshot'] : [];
        $cacheDir = ABSPATH . 'cache/';
        if (!is_dir($cacheDir)) {
            return ['success' => false, 'error' => 'Cache-Verzeichnis nicht gefunden.'];
        }

        $count = 0;
        foreach (glob($cacheDir . '*') ?: [] as $file) {
            // Release-Prüfung 4.1.0 (PERF, cache:0): nur eigene Cache-Einträge, nie Schema-/Plattform-Flags oder die Update-Sperre.
            if (is_link($file) || !\CMS\CacheManager::isOwnCacheFileName(basename($file))) {
                continue;
            }

            if (is_file($file) && unlink($file)) {
                $count++;
            }
        }

        AuditLogger::instance()->log(
            AuditLogger::CAT_SYSTEM,
            'performance.cache.clear_file',
            'Datei-Cache geleert',
            'cache',
            null,
            [
                'deleted_files' => $count,
                'snapshot_id' => $this->sanitizeAuditString((string)($snapshotInfo['snapshot_id'] ?? ''), 64),
            ],
            'warning'
        );

        Hooks::doAction('performance_cache_purged', 'file', ['deleted_files' => $count]);
        Hooks::doAction('performance_cdn_purge_requested', [
            'scope' => 'file',
            'source' => 'performance.cache.clear_file',
            'purged_at' => date('c'),
        ]);

        return ['success' => true, 'message' => $count . ' Datei-Cache(s) gelöscht.' . $this->buildCacheRollbackHint($snapshotInfo)];
    }

    private function rollbackCacheCleanup(): array
    {
        $rollback = $this->safetyNetService->rollbackLatestCacheSnapshot();
        $snapshotInfo = is_array($rollback['snapshot'] ?? null) ? $rollback['snapshot'] : [];

        AuditLogger::instance()->log(
            AuditLogger::CAT_SYSTEM,
            'performance.cache.rollback',
            'Cache-Bereinigung zurückgerollt',
            'cache',
            null,
            [
                'snapshot_id' => $this->sanitizeAuditString((string)($snapshotInfo['snapshot_id'] ?? ''), 64),
                'restored_files' => isset($rollback['restored_files']) ? (int)$rollback['restored_files'] : null,
            ],
            !empty($rollback['success']) ? 'warning' : 'error'
        );

        if (empty($rollback['success'])) {
            return ['success' => false, 'error' => (string)($rollback['error'] ?? $rollback['message'] ?? 'Das Cache-Rollback ist fehlgeschlagen.')];
        }

        return ['success' => true, 'message' => (string)($rollback['message'] ?? 'Das Cache-Rollback wurde ausgeführt.')];
    }

    private function clearOpcache(): array
    {
        if (!function_exists('opcache_reset')) {
            return ['success' => false, 'error' => 'OPcache ist nicht verfügbar.'];
        }

        opcache_reset();
        $warmup = OpcacheWarmupService::getInstance()->warmTopFiles(30, true);
        AuditLogger::instance()->log(
            AuditLogger::CAT_SYSTEM,
            'performance.cache.clear_opcache',
            'OPcache zurückgesetzt',
            'cache',
            null,
            ['warmup' => $this->summarizeWarmupResult($warmup)],
            'warning'
        );

        $message = 'OPcache wurde geleert. ' . ($warmup['message'] ?? 'Warmup nicht ausgeführt.');

        return [
            'success' => true,
            'message' => $message,
        ];
    }

    private function warmupOpcache(): array
    {
        $warmup = OpcacheWarmupService::getInstance()->warmTopFiles(30, true);

        AuditLogger::instance()->log(
            AuditLogger::CAT_SYSTEM,
            'performance.cache.warmup_opcache',
            'OPcache-Warmup ausgeführt',
            'cache',
            null,
            $this->summarizeWarmupResult($warmup),
            $warmup['success'] ?? false ? 'info' : 'warning'
        );

        return [
            'success' => (bool)($warmup['success'] ?? false),
            'message' => (string)($warmup['message'] ?? 'OPcache-Warmup wurde ausgeführt.'),
            'error' => empty($warmup['success']) ? (string)($warmup['message'] ?? 'OPcache-Warmup fehlgeschlagen.') : null,
        ];
    }

    private function optimizeDatabase(): array
    {
        // Audit 4.3 Rest (4.3.4): Sperre schema vor Vorschau und Snapshot, damit OPTIMIZE TABLE nicht neben einem
        // Datenbank-Update oder einer Wiederherstellung läuft. Belegt: sofort melden, kein unnötiges Snapshot-Backup.
        $lock = MigrationManager::acquireSchemaLockForAction('admin:performance-optimize');
        if (!$lock instanceof JobLock) {
            return $lock;
        }
        try {
            $metrics = $this->getDatabaseMetrics();
            $preview = $metrics['maintenance_preview'] ?? [];
            // 4.3.9: nur Tabellen mit rückgewinnbarem Platz; bis 4.3.8 baute der Lauf jede Tabelle neu auf.
            $tables = (array)($preview['optimize_tables'] ?? []);
            if ($tables === []) {
                return ['success' => true, 'message' => 'Nichts zu optimieren: Keine Tabelle hat nennenswert freien Platz. Es wurde kein Backup angelegt.'];
            }

            $snapshot = $this->safetyNetService->createDatabaseSnapshot('optimize_database');
            if (empty($snapshot['success'])) {
                return ['success' => false, 'error' => (string)($snapshot['error'] ?? 'Vor der Datenbank-Wartung konnte kein Backup erstellt werden.')];
            }

            $snapshotInfo = is_array($snapshot['snapshot'] ?? null) ? $snapshot['snapshot'] : [];
            $result = $this->systemService->optimizeTables($tables);
            $success = 0;
            $skipped = 0;
            $failed = 0;
            foreach ($result as $row) {
                if (!empty($row['success'])) {
                    $success++;
                } elseif (!empty($row['skipped'])) {
                    $skipped++;
                } else {
                    $failed++;
                }
            }

            AuditLogger::instance()->log(
                AuditLogger::CAT_SYSTEM,
                'performance.database.optimize',
                'Datenbanktabellen optimiert',
                'database',
                null,
                [
                    'success_count' => $success,
                    'skipped_count' => $skipped,
                    'failed_count' => $failed,
                    'snapshot_id' => $this->sanitizeAuditString((string)($snapshotInfo['snapshot_id'] ?? ''), 64),
                    'backup_name' => $this->sanitizeAuditString((string)($snapshotInfo['backup_name'] ?? ''), 120),
                ],
                $failed > 0 ? 'error' : 'warning'
            );

            return [
                'success' => $failed === 0 || $success > 0 || $skipped > 0,
                'message' => sprintf('%d Tabelle(n) optimiert, %d übersprungen, %d fehlgeschlagen.', $success, $skipped, $failed) . $this->buildDatabaseRollbackHint($snapshotInfo),
            ];
        } finally {
            $lock->release();
        }
    }

    /** @param array<string, mixed> $post */
    private function pruneRevisions(array $post): array
    {
        $keep = (int)($post['revision_keep'] ?? 0);
        if (!in_array($keep, RevisionMaintenanceService::KEEP_OPTIONS, true)) {
            return ['success' => false, 'error' => 'Bitte wählen, wie viele Revisionen bleiben sollen.'];
        }

        $lock = MigrationManager::acquireSchemaLockForAction('admin:performance-revisions');
        if (!$lock instanceof JobLock) {
            return $lock;
        }
        try {
            $service = new RevisionMaintenanceService($this->db);
            if ($service->counts()['removable'][$keep] === 0) {
                return ['success' => true, 'message' => sprintf('Nichts zu bereinigen: Kein Beitrag und keine Seite hat mehr als %d Revisionen.', $keep)];
            }

            $snapshot = $this->safetyNetService->createDatabaseSnapshot('prune_revisions');
            if (empty($snapshot['success'])) {
                return ['success' => false, 'error' => (string)($snapshot['error'] ?? 'Vor der Datenbank-Wartung konnte kein Backup erstellt werden.')];
            }
            $snapshotInfo = is_array($snapshot['snapshot'] ?? null) ? $snapshot['snapshot'] : [];

            $deleted = $service->prune($keep);
            // InnoDB gibt den Platz gelöschter Zeilen erst beim Neuaufbau an das Dateisystem zurück.
            $optimized = $this->systemService->optimizeTables(array_map(fn (string $table): string => $this->prefix . $table, array_keys(RevisionMaintenanceService::TABLES)));
            $failed = count(array_filter($optimized, static fn (array $row): bool => empty($row['success']) && empty($row['skipped'])));

            AuditLogger::instance()->log(
                AuditLogger::CAT_SYSTEM,
                'performance.database.prune_revisions',
                'Alte Revisionen bereinigt',
                'database',
                null,
                [
                    'keep' => $keep,
                    'deleted_count' => $deleted,
                    'optimize_failed_count' => $failed,
                    'backup_name' => $this->sanitizeAuditString((string)($snapshotInfo['backup_name'] ?? ''), 120),
                ],
                'warning'
            );

            return [
                'success' => true,
                'message' => sprintf('%s Revisionen gelöscht, je Inhalt bleiben die neuesten %d.', number_format($deleted, 0, ',', '.'), $keep)
                    . ($failed > 0 ? ' Der freie Platz konnte nicht vollständig zurückgegeben werden.' : '')
                    . $this->buildDatabaseRollbackHint($snapshotInfo),
            ];
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('performance')->error('Revisionen konnten nicht bereinigt werden.', ['exception' => $e]);

            return ['success' => false, 'error' => 'Die Revisionen konnten nicht vollständig bereinigt werden. Details stehen im Protokoll.'];
        } finally {
            $lock->release();
        }
    }

    private function repairDatabase(): array
    {
        // Audit 4.3 Rest (4.3.4): Sperre schema vor Vorschau und Snapshot, damit REPAIR TABLE nicht neben einem
        // Datenbank-Update oder einer Wiederherstellung läuft. Belegt: sofort melden, kein unnötiges Snapshot-Backup.
        $lock = MigrationManager::acquireSchemaLockForAction('admin:performance-repair');
        if (!$lock instanceof JobLock) {
            return $lock;
        }
        try {
            $metrics = $this->getDatabaseMetrics();
            $preview = $metrics['maintenance_preview'] ?? [];
            if ((int)($preview['repair_supported_count'] ?? 0) <= 0) {
                // InnoDB repariert sich beim Start selbst; das ist der Normalfall und kein Fehler.
                return ['success' => true, 'message' => 'Keine Reparatur nötig: Keine Tabelle verwendet eine Engine, für die REPAIR TABLE gilt (InnoDB repariert sich selbst).'];
            }

            $snapshot = $this->safetyNetService->createDatabaseSnapshot('repair_tables');
            if (empty($snapshot['success'])) {
                return ['success' => false, 'error' => (string)($snapshot['error'] ?? 'Vor der Datenbank-Wartung konnte kein Backup erstellt werden.')];
            }

            $snapshotInfo = is_array($snapshot['snapshot'] ?? null) ? $snapshot['snapshot'] : [];
            $result = $this->systemService->repairTables();
            $success = 0;
            $skipped = 0;
            $failed = 0;
            foreach ($result as $row) {
                if (!empty($row['success'])) {
                    $success++;
                } elseif (!empty($row['skipped'])) {
                    $skipped++;
                } else {
                    $failed++;
                }
            }

            AuditLogger::instance()->log(
                AuditLogger::CAT_SYSTEM,
                'performance.database.repair',
                'Datenbanktabellen geprüft oder repariert',
                'database',
                null,
                [
                    'success_count' => $success,
                    'skipped_count' => $skipped,
                    'failed_count' => $failed,
                    'snapshot_id' => $this->sanitizeAuditString((string)($snapshotInfo['snapshot_id'] ?? ''), 64),
                    'backup_name' => $this->sanitizeAuditString((string)($snapshotInfo['backup_name'] ?? ''), 120),
                ],
                $failed > 0 ? 'error' : 'warning'
            );

            return [
                'success' => $failed === 0 || $success > 0 || $skipped > 0,
                'message' => sprintf('%d Tabelle(n) repariert bzw. geprüft, %d übersprungen, %d fehlgeschlagen.', $success, $skipped, $failed) . $this->buildDatabaseRollbackHint($snapshotInfo),
            ];
        } finally {
            $lock->release();
        }
    }

    private function rollbackDatabaseMaintenance(): array
    {
        $rollback = $this->safetyNetService->rollbackLatestDatabaseSnapshot();
        $snapshotInfo = is_array($rollback['snapshot'] ?? null) ? $rollback['snapshot'] : [];

        AuditLogger::instance()->log(
            AuditLogger::CAT_SYSTEM,
            'performance.database.rollback',
            'Datenbank-Wartung zurückgerollt',
            'database',
            null,
            [
                'snapshot_id' => $this->sanitizeAuditString((string)($snapshotInfo['snapshot_id'] ?? ''), 64),
                'rollback_backup' => $this->sanitizeAuditString((string)($rollback['rollback_backup'] ?? ''), 120),
            ],
            !empty($rollback['success']) ? 'warning' : 'error'
        );

        if (empty($rollback['success'])) {
            return ['success' => false, 'error' => (string)($rollback['error'] ?? $rollback['message'] ?? 'Das Datenbank-Rollback ist fehlgeschlagen.')];
        }

        return ['success' => true, 'message' => (string)($rollback['message'] ?? 'Das Datenbank-Rollback wurde ausgeführt.')];
    }

    private function clearExpiredSessions(): array
    {
        $dbDeleted = false;
        try {
            $this->db->execute("DELETE FROM {$this->prefix}sessions WHERE expires_at IS NOT NULL AND expires_at <= NOW()");
            $dbDeleted = true;
        } catch (\Throwable) {
        }

        $sessionDir = ABSPATH . 'sessions/';
        $fileCount = 0;
        if (is_dir($sessionDir)) {
            $settings = $this->getSettings();
            $sessionLifetime = max(
                300,
                (int)($settings['perf_session_timeout_admin'] ?? self::DEFAULT_SETTINGS['perf_session_timeout_admin']),
                (int)($settings['perf_session_timeout_member'] ?? self::DEFAULT_SETTINGS['perf_session_timeout_member'])
            );
            $threshold = time() - $sessionLifetime;
            foreach (glob($sessionDir . '*') ?: [] as $file) {
                if (is_link($file)) {
                    continue;
                }

                if (is_file($file) && filemtime($file) < $threshold && unlink($file)) {
                    $fileCount++;
                }
            }
        }

        AuditLogger::instance()->log(
            AuditLogger::CAT_SYSTEM,
            'performance.sessions.clear_expired',
            'Abgelaufene Sessions bereinigt',
            'session',
            null,
            ['db_deleted' => $dbDeleted, 'file_deleted' => $fileCount, 'file_lifetime_seconds' => $sessionLifetime ?? null],
            'warning'
        );

        return [
            'success' => true,
            'message' => 'Abgelaufene Sessions bereinigt' . ($dbDeleted ? ' (DB)' : '') . '; Dateisessions gelöscht: ' . $fileCount . '.',
        ];
    }

    private function saveSettings(array $post, string $action = 'save_settings'): array
    {
        $settings = $this->getSettings();
        $settingKeys = self::SETTING_KEYS_BY_ACTION[$action] ?? self::SETTING_KEYS_BY_ACTION['save_settings'];
        $settingsToSave = [];
        if ($action === 'save_loading_settings') {
            $error = self::validateLoadingInput($post);
            if ($error !== '') {
                return ['success' => false, 'error' => $error];
            }
        }

        foreach ($settingKeys as $key) {
            $default = $settings[$key] ?? self::DEFAULT_SETTINGS[$key] ?? '0';
            if (in_array($key, self::BOOLEAN_SETTING_KEYS, true)) {
                $settingsToSave[$key] = !empty($post[$key]) ? '1' : '0';
                continue;
            }

            $settingsToSave[$key] = match ($key) {
                'perf_browser_cache_ttl' => $this->normalizeBrowserCacheTtl($post[$key] ?? $default),
                'perf_html_cache_ttl' => (string)max(0, min(86400, (int)($post[$key] ?? $default))),
                'perf_lazy_loading_eager_images' => (string)max(0, min(5, (int)($post[$key] ?? $default))),
                'perf_session_timeout_admin' => (string)max(300, min(604800, (int)($post[$key] ?? $default))),
                'perf_session_timeout_member' => (string)max(300, min(31536000, (int)($post[$key] ?? $default))),
                'perf_critical_css_themes' => $this->toggleReleasedTheme((string)$default, !empty($post['perf_critical_css_release'])),
                'perf_critical_css_keep', 'perf_delay_js' => implode("\n", PublicPageOptimizer::lines(is_string($post[$key] ?? null) ? $post[$key] : '')),
                'perf_delay_js_timeout' => (string)max(1, min(30, (int)($post[$key] ?? $default))),
                'perf_embeds_mode' => ($post[$key] ?? '') === 'link' ? 'link' : 'click',
                'perf_embeds_link_only' => implode(',', array_values(array_intersect(array_keys(EmbedProviders::CATALOG), array_map('strval', array_filter((array)($post[$key] ?? []), 'is_scalar'))))),
                'embed_peertube_hosts', 'embed_sharepoint_hosts' => implode("\n", EmbedProviders::parseHosts($key === 'embed_sharepoint_hosts' ? 'sharepoint' : 'peertube', is_string($post[$key] ?? null) ? $post[$key] : '')['hosts']),
                'perf_retention_revisions' => in_array((int)($post[$key] ?? 0), RevisionMaintenanceService::KEEP_OPTIONS, true) ? (string)(int)$post[$key] : '0',
                default => (string)max(0, (int)($post[$key] ?? $default)),
            };
        }

        try {
            $existing = $this->loadExistingSettingNames(array_keys($settingsToSave));

            foreach ($settingsToSave as $key => $value) {
                if (isset($existing[$key])) {
                    $this->db->update('settings', ['option_value' => $value], ['option_name' => $key]);
                } else {
                    $this->db->insert('settings', ['option_name' => $key, 'option_value' => $value]);
                }
            }

            if (array_key_exists('perf_session_timeout_admin', $settingsToSave) || array_key_exists('perf_session_timeout_member', $settingsToSave)) {
                // index.php hält die Session-GC-Lebensdauer 10 Minuten im Cache.
                @unlink(ABSPATH . 'cache/session_gc_lifetime.cache');
            }

            if ($action === 'save_media_settings' || array_key_exists('perf_webp_uploads', $settingsToSave) || array_key_exists('perf_strip_exif', $settingsToSave)) {
                $mediaService = MediaService::getInstance();
                $mediaSettings = $mediaService->getSettings();
                if (array_key_exists('perf_webp_uploads', $settingsToSave)) {
                    $mediaSettings['auto_webp'] = $settingsToSave['perf_webp_uploads'] === '1';
                }
                if (array_key_exists('perf_strip_exif', $settingsToSave)) {
                    $mediaSettings['strip_exif'] = $settingsToSave['perf_strip_exif'] === '1';
                }
                $mediaResult = $mediaService->saveSettings($mediaSettings);
                if ($mediaResult instanceof \CMS\WP_Error) {
                    throw new \RuntimeException($mediaResult->get_error_message());
                }
            }

            if (array_key_exists('perf_browser_cache', $settingsToSave) || array_key_exists('perf_browser_cache_ttl', $settingsToSave)) {
                $policyResult = MediaService::getInstance()->syncUploadDirectoryPolicy();
                if ($policyResult instanceof \CMS\WP_Error) {
                    throw new \RuntimeException($policyResult->get_error_message());
                }
            }
        } catch (\Throwable $e) {
            AuditLogger::instance()->log(
                AuditLogger::CAT_SETTING,
                'performance.settings.save_failed',
                'Performance-Einstellungen konnten nicht gespeichert werden',
                'setting',
                null,
                ['exception' => $this->sanitizeAuditString($e->getMessage())],
                'error'
            );

            return ['success' => false, 'error' => 'Performance-Einstellungen konnten nicht gespeichert werden. Bitte Logs prüfen.'];
        }

        AuditLogger::instance()->log(
            AuditLogger::CAT_SETTING,
            'performance.settings.save',
            'Performance-Einstellungen gespeichert',
            'setting',
            null,
            $settingsToSave,
            'warning'
        );

        // Eine geänderte Ausnahmeliste gilt sofort, nicht erst nach dem nächsten Besuch jeder Vorlage.
        if ($action === 'save_loading_settings' && $settingsToSave['perf_critical_css'] === '1' && $settingsToSave['perf_critical_css_keep'] !== $settings['perf_critical_css_keep']) {
            $this->runCriticalCss(true);
        }

        return ['success' => true, 'message' => 'Performance-Einstellungen gespeichert.'];
    }

    /** Leer = in Ordnung, sonst die Meldung für das Formular. */
    private static function validateLoadingInput(array $post): string
    {
        foreach ([
            'perf_critical_css_keep' => ['Ausnahmen für kritisches CSS', '/^[.#]?[A-Za-z0-9_*-]{1,100}$/D', 'Erlaubt sind Klassen (.name), IDs (#name) und Elementnamen, mit * als Platzhalter.'],
            'perf_delay_js' => ['Verzögerte Skripte', '~^[A-Za-z0-9._/-]{3,200}$~D', 'Bitte je Zeile einen Teil der Skriptadresse ohne Leerzeichen angeben, mindestens drei Zeichen.'],
        ] as $key => [$label, $pattern, $hint]) {
            $lines = PublicPageOptimizer::lines(is_string($post[$key] ?? null) ? $post[$key] : '');
            if (count($lines) > 100) {
                return $label . ': höchstens 100 Zeilen.';
            }
            foreach ($lines as $line) {
                if (preg_match($pattern, $line) !== 1) {
                    return sprintf('%s: „%s“ ist ungültig. %s', $label, mb_substr($line, 0, 60), $hint);
                }
            }
        }

        foreach (['peertube' => 'PeerTube-Server', 'sharepoint' => 'SharePoint'] as $provider => $label) {
            $key = EmbedProviders::HOST_OPTIONS[$provider];
            $parsed = EmbedProviders::parseHosts($provider, is_string($post[$key] ?? null) ? $post[$key] : '');
            if ($parsed['invalid'] !== []) {
                return sprintf('%s: „%s“ ist kein gültiger Server. Bitte nur den Namen angeben, zum Beispiel %s.', $label, mb_substr($parsed['invalid'][0], 0, 60), $provider === 'sharepoint' ? 'firma.sharepoint.com' : 'video.example.org');
            }
            if (count($parsed['hosts']) > EmbedProviders::MAX_OWN_HOSTS) {
                return $label . ': höchstens ' . EmbedProviders::MAX_OWN_HOSTS . ' Einträge.';
            }
        }

        return '';
    }

    private function toggleReleasedTheme(string $stored, bool $released): string
    {
        $theme = \CMS\ThemeManager::instance()->getActiveThemeSlug();
        $themes = array_diff(PublicPageOptimizer::lines($stored), [$theme]);

        return implode("\n", $released && $theme !== PublicPageOptimizer::RELEASED_THEME ? [...$themes, $theme] : $themes);
    }

    /** @return array{busy: bool, templates: int, sheets: int, skipped: int} */
    private function runCriticalCss(bool $all): array
    {
        return CriticalCssService::getInstance()->generate(PublicPageOptimizer::lines($this->getSettings()['perf_critical_css_keep']), $all);
    }

    private function generateCriticalCss(): array
    {
        if ($this->getSettings()['perf_critical_css'] !== '1') {
            return ['success' => false, 'error' => 'Kritisches CSS ist ausgeschaltet. Bitte zuerst einschalten und speichern.'];
        }
        try {
            $result = $this->runCriticalCss(true);
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('performance')->error('Kritisches CSS konnte nicht erzeugt werden.', ['exception' => $e]);

            return ['success' => false, 'error' => 'Kritisches CSS konnte nicht erzeugt werden. Details stehen im Log-Kanal „performance“.'];
        }
        if ($result['busy']) {
            return ['success' => false, 'error' => 'Die Erzeugung läuft gerade. Bitte in einer Minute noch einmal versuchen.'];
        }
        if ($result['templates'] === 0) {
            return ['success' => false, 'error' => 'Noch keine Seite erfasst. Bitte die Website abgemeldet aufrufen (Startseite, einen Beitrag, eine Seite) und danach erneut erzeugen.'];
        }

        return ['success' => true, 'message' => sprintf('Kritisches CSS für %d Vorlagen erzeugt: %d Stylesheets gekürzt, %d laden vollständig.', $result['templates'], $result['sheets'], $result['skipped'])];
    }

    private function clearCriticalCss(): array
    {
        CriticalCssService::getInstance()->clear();

        return ['success' => true, 'message' => 'Kritisches CSS verworfen. Die Stylesheets laden vollständig, bis neue Kurzfassungen erzeugt sind.'];
    }

    private function normalizeBrowserCacheTtl(mixed $value): string
    {
        $ttl = (string) max(0, (int) $value);

        return in_array($ttl, self::BROWSER_CACHE_TTL_OPTIONS, true)
            ? $ttl
            : self::DEFAULT_SETTINGS['perf_browser_cache_ttl'];
    }

    /** @param list<string> $keys @return array<string, true> */
    private function loadExistingSettingNames(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $rows = $this->db->get_results(
            "SELECT option_name FROM {$this->prefix}settings WHERE option_name IN ({$placeholders})",
            $keys
        ) ?: [];

        $existing = [];
        foreach ($rows as $row) {
            $name = (string)($row->option_name ?? '');
            if ($name !== '') {
                $existing[$name] = true;
            }
        }

        return $existing;
    }

    private function getDirSize(string $dir, ?callable $excludePath = null): int
    {
        if (!is_dir($dir)) {
            return 0;
        }

        $size = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isLink()) {
                continue;
            }

            if ($excludePath !== null && $excludePath($file->getPathname())) {
                continue;
            }

            $size += $file->getSize();
        }

        return $size;
    }

    private function createMediaIterator(string $uploadDir): \RecursiveIteratorIterator
    {
        $directoryIterator = new \RecursiveDirectoryIterator($uploadDir, \FilesystemIterator::SKIP_DOTS);
        $filter = new \RecursiveCallbackFilterIterator(
            $directoryIterator,
            function (\SplFileInfo $current): bool {
                if ($current->isLink()) {
                    return false;
                }

                return !$this->shouldExcludeMediaPath($current->getPathname());
            }
        );

        return new \RecursiveIteratorIterator($filter);
    }

    private function shouldExcludeMediaPath(string $path): bool
    {
        $normalizedPath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        // Versteckte Ordner und Dateien unter dem Upload-Verzeichnis: der gescannte Ordner ABSPATH/uploads und, falls
        // abweichend konfiguriert, UPLOAD_PATH.
        $uploadRoots = [ABSPATH . 'uploads'];
        if (defined('UPLOAD_PATH') && is_string(UPLOAD_PATH) && UPLOAD_PATH !== '') {
            $uploadRoots[] = UPLOAD_PATH;
        }
        foreach (array_unique(array_map(static fn (string $root): string => rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $root), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR, $uploadRoots)) as $uploadRoot) {
            if (str_starts_with($normalizedPath, $uploadRoot)
                && str_contains(DIRECTORY_SEPARATOR . substr($normalizedPath, strlen($uploadRoot)), DIRECTORY_SEPARATOR . '.')) {
                return true;
            }
        }

        foreach (self::MEDIA_EXCLUDED_PATH_PARTS as $excludedPart) {
            $normalizedExcludedPart = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $excludedPart);
            if (str_contains($normalizedPath, $normalizedExcludedPart)) {
                return true;
            }
        }

        return false;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2, ',', '.') . ' GB';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2, ',', '.') . ' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 2, ',', '.') . ' KB';
        }

        return $bytes . ' B';
    }

    private function getOpcacheStatus(): array|false
    {
        if (!function_exists('opcache_get_status')) {
            return false;
        }

        return $this->runSuppressedOperation(static fn() => opcache_get_status(false));
    }

    private function getImageSize(string $path): array|false
    {
        return $this->runSuppressedOperation(static fn() => getimagesize($path));
    }

    private function isHtaccessModuleConfigured(string $moduleName): bool
    {
        $path = ABSPATH . '.htaccess';
        if (!is_file($path)) {
            return false;
        }

        $content = (string)file_get_contents($path);
        return str_contains($content, '<IfModule ' . $moduleName . '.c>');
    }

    private function deleteFileIfExists(string $path): bool
    {
        if (is_link($path)) {
            return false;
        }

        if (!is_file($path)) {
            return true;
        }

        return unlink($path);
    }

    private function toRelativeRuntimePath(string $path): string
    {
        $normalizedBase = str_replace('\\', '/', rtrim(ABSPATH, '\\/')) . '/';
        $normalizedPath = str_replace('\\', '/', $path);

        if (str_starts_with($normalizedPath, $normalizedBase)) {
            return ltrim(substr($normalizedPath, strlen($normalizedBase)), '/');
        }

        return basename($normalizedPath);
    }

    /**
     * Audit 4.2.0 (AP-15, 15.4): zentrale Kürzung (TrackingService) statt eigener Kopie; die Kopie zeigte IPv6 in
     * verkürzter Schreibweise (`2001:db8::1`) vollständig an.
     */
    private function maskIpAddress(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '') {
            return '';
        }

        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return \CMS\Services\TrackingService::anonymizeIp($ip);
        }

        return $this->sanitizeAuditString($ip, 64);
    }

    private function sanitizeUserAgent(string $userAgent): string
    {
        return $this->sanitizeAuditString($userAgent, 160);
    }

    /** @param array<string, mixed> $values @return array<string, string> */
    private function sanitizeAuditArray(array $values): array
    {
        $sanitized = [];
        foreach ($values as $key => $value) {
            $encodedValue = is_scalar($value)
                ? (string)$value
                : ((json_encode($value, JSON_UNESCAPED_UNICODE) ?: ''));
            $sanitized[(string)$key] = $this->sanitizeAuditString($encodedValue, 160);
        }

        return $sanitized;
    }

    /** @param array<string, mixed> $warmup */
    private function summarizeWarmupResult(array $warmup): array
    {
        return [
            'success' => !empty($warmup['success']),
            'message' => $this->sanitizeAuditString((string)($warmup['message'] ?? ''), 160),
            'processed' => isset($warmup['processed']) ? (int)$warmup['processed'] : null,
            'warmed' => isset($warmup['warmed']) ? (int)$warmup['warmed'] : null,
            'failed' => isset($warmup['failed']) ? (int)$warmup['failed'] : null,
        ];
    }

    private function sanitizeAuditString(string $value, int $maxLength = self::MAX_AUDIT_STRING_LENGTH): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', trim($value)) ?? '';

        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength) : substr($value, 0, $maxLength);
    }

    /** @param array<string, mixed> $snapshotInfo */
    private function buildCacheRollbackHint(array $snapshotInfo): string
    {
        $expiresAt = trim((string)($snapshotInfo['expires_at'] ?? ''));
        if ($expiresAt === '') {
            return '';
        }

        return ' Rollback des Datei-Cache-Snapshots bis ' . $expiresAt . ' über die Cache-Seite verfügbar; APCu und OPcache werden dabei nicht konserviert, sondern danach regulär neu aufgebaut.';
    }

    /** @param array<string, mixed> $snapshotInfo */
    private function buildDatabaseRollbackHint(array $snapshotInfo): string
    {
        $expiresAt = trim((string)($snapshotInfo['expires_at'] ?? ''));
        $backupName = trim((string)($snapshotInfo['backup_name'] ?? ''));
        if ($expiresAt === '' || $backupName === '') {
            return '';
        }

        return ' Rollback bis ' . $expiresAt . ' über das vorab erstellte DB-Backup ' . $backupName . ' verfügbar.';
    }

    private function runSuppressedOperation(callable $operation): mixed
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}

}
