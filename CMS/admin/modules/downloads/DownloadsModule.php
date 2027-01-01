<?php
declare(strict_types=1);

/**
 * Downloads (Medien → Downloads) – Admin-Logik für Liste, Anlegen, Bearbeiten in Abschnitten
 * (Allgemein, Bilder, Versionen, Eigenschaften, Zugriff, Statistik, Verwendung, SEO), Statistik, Kategorien
 * und Einstellungen.
 *
 * Alle Prüfungen und Normalisierungen liegen in den Services (`DownloadService`, `DownloadSettings`);
 * dieses Modul ordnet Formularfelder zu und prüft Aktionen und Rechte.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\Http\BulkAction;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\Translation\FeatureTranslation;
use CMS\Services\Downloads\DownloadImageService;
use CMS\Services\Downloads\DownloadPage;
use CMS\Services\Downloads\DownloadRenderer;
use CMS\Services\Downloads\DownloadSecurity;
use CMS\Services\Downloads\DownloadService;
use CMS\Services\Downloads\DownloadSettings;
use CMS\Services\Downloads\DownloadStatsService;
use CMS\Services\Downloads\DownloadUsageService;

require_once __DIR__ . '/DownloadSourcesModule.php';

class DownloadsModule
{
    public const TABS = ['list', 'stats', 'categories', DownloadSourcesModule::TAB, 'settings'];
    public const SECTIONS = ['general', 'images', 'versions', 'properties', 'access', 'stats', 'usage', 'seo'];
    public const STATUS_FILTERS = ['all', 'published', 'draft', 'archived', 'trash'];
    public const BULK_ACTIONS = ['publish', 'draft', 'archive', 'category', 'access', 'trash', 'restore', 'delete'];
    public const PER_PAGE = 25;
    public const MAX_BULK = 200;
    private const DRAFT_SESSION_KEY = 'admin_download_draft';
    /** Gleichzeitig geänderte Version (4.5.3) */
    private const VERSION_DRAFT_KEY = 'admin_download_version_draft';
    /** Eingaben im Abschnitt „Bilder“, der nicht gespeichert wurde (4.5.3) */
    private const IMAGES_DRAFT_KEY = 'admin_download_images_draft';
    private const DRAFT_FIELDS = ['title', 'slug', 'summary', 'description', 'category_id', 'cover_media', 'author_name', 'license', 'requirements', 'is_signed', 'signature_info', 'is_featured', 'sort_order'];

    private DownloadService $service;

    public function __construct(private readonly bool $canManage, private readonly bool $canViewStats)
    {
        $this->service = DownloadService::getInstance();

        // Nachlauf für Bestände: übernommene Dateien beschränkter oder unveröffentlichter Downloads liegen sonst
        // bis zum nächsten Speichern direkt abrufbar unter uploads/downloads. Nur bei Seitenaufrufen (GET) und
        // mit Zeitbudget; die Sitzung gilt erst als geprüft, wenn ein Lauf vollständig durchkam – sonst setzt
        // der nächste Aufruf fort.
        if ($canManage && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && session_status() === PHP_SESSION_ACTIVE
            && empty($_SESSION['downloads_legacy_files_checked'])) {
            if ($this->service->privatizeRestrictedLegacyFiles()['complete']) {
                $_SESSION['downloads_legacy_files_checked'] = 1;
            }
        }
    }

    public function isAvailable(): bool
    {
        return $this->service->isAvailable();
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function url(array $query = []): string
    {
        $query = array_filter($query, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== 0 && $value !== 'all');

        return '/admin/downloads' . ($query !== [] ? '?' . http_build_query($query) : '');
    }

    /**
     * @param array<string, mixed> $source
     * @return array{status: string, category: int, access: string, type: string, q: string, page: int}
     */
    public static function filters(array $source): array
    {
        $status = is_scalar($source['status'] ?? null) ? (string) $source['status'] : '';
        $access = is_scalar($source['access'] ?? null) ? (string) $source['access'] : '';
        $type = strtolower(is_scalar($source['type'] ?? null) ? (string) $source['type'] : '');

        return [
            'status' => in_array($status, self::STATUS_FILTERS, true) ? $status : 'all',
            'category' => max(0, (int) ($source['category'] ?? 0)),
            'access' => in_array($access, DownloadSettings::ACCESS_LEVELS, true) ? $access : '',
            'type' => preg_match('/^[a-z0-9]{1,20}$/', $type) === 1 ? $type : '',
            'q' => DownloadService::plainText(is_scalar($source['q'] ?? null) ? (string) $source['q'] : '', 100),
            'page' => max(1, (int) ($source['page'] ?? 1)),
        ];
    }

    // ── Daten für die Ansichten ──────────────────────────────────────────────

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function getListData(array $query): array
    {
        $filters = self::filters($query);
        $base = ['tab' => 'list', 'view' => 'list', 'filters' => $filters] + $this->common();
        if (!$base['available']) {
            return $base;
        }

        $serviceFilters = ['search' => $filters['q'], 'access_level' => $filters['access'], 'file_type' => $filters['type']];
        if ($filters['status'] !== 'all') {
            $serviceFilters['status'] = $filters['status'];
        }
        if ($filters['category'] > 0) {
            $serviceFilters['category_id'] = $filters['category'];
        }
        $result = $this->service->list($serviceFilters, $filters['page'], self::PER_PAGE, 'updated');
        $ids = array_map(static fn (array $item): int => (int) $item['id'], $result['items']);
        $recent = $this->recentHits($ids, 30);
        $usage = DownloadUsageService::getInstance()->usageCounts($ids);

        $rows = [];
        foreach ($result['items'] as $item) {
            $id = (int) $item['id'];
            $rows[] = $item + [
                'hits_30' => (int) ($recent[$id] ?? 0),
                'usage_count' => (int) ($usage[$id] ?? 0),
                'public_url' => DownloadPage::isEnabled() ? DownloadRenderer::singleUrl((string) $item['slug']) : '',
            ];
        }

        $counts = $this->service->repository()->statusCounts();
        $counts['all'] = (int) ($counts['published'] ?? 0) + (int) ($counts['draft'] ?? 0) + (int) ($counts['archived'] ?? 0);

        return [
            'items' => $rows,
            'total' => $result['total'],
            'pages' => $result['pages'],
            'counts' => $counts,
            'file_types' => $this->service->repository()->usedFileTypes(),
        ] + $base;
    }

    /**
     * @return array<string, mixed>
     */
    public function getNewData(): array
    {
        $settings = $this->service->settings();

        return [
            'tab' => 'list',
            'view' => 'new',
            'max_size' => DownloadSecurity::formatBytes($settings->maxSizeBytes()),
            'allowed_types' => $settings->allowedExtensions(),
            'default_access' => $settings->string('default_access'),
        ] + $this->common();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getEditData(int $id, string $section, int $period, bool $suggest = false): ?array
    {
        $item = $this->isAvailable() ? $this->service->getFull($id) : null;
        if ($item === null) {
            return null;
        }
        $section = in_array($section, self::SECTIONS, true) ? $section : 'general';
        if (!$this->canManage && $section !== 'stats') {
            $section = 'stats';
        }

        $isTrash = (string) $item['status'] === 'trash';
        $publicSlug = (string) $item['slug'];
        // Herkunft und „Von dir geändert“ gelten für die gespeicherten Werte, nicht für einen Entwurf.
        $connection = $this->canManage ? (new DownloadSourcesModule())->editorData($item, $suggest && $section === 'images') : null;
        $draft = $_SESSION[self::DRAFT_SESSION_KEY] ?? null;
        $versionDraft = $_SESSION[self::VERSION_DRAFT_KEY] ?? null;
        $imagesDraft = $_SESSION[self::IMAGES_DRAFT_KEY] ?? null;
        unset($_SESSION[self::DRAFT_SESSION_KEY], $_SESSION[self::VERSION_DRAFT_KEY], $_SESSION[self::IMAGES_DRAFT_KEY]);
        if ($section === 'general' && is_array($draft) && (int) ($draft['id'] ?? 0) === $id) {
            $item = array_replace($item, $draft);
        }

        $data = [
            'tab' => 'list',
            'view' => 'edit',
            'section' => $section,
            'item' => $item,
            'is_trash' => $isTrash,
            'public_url' => DownloadPage::isEnabled() ? DownloadRenderer::singleUrl($publicSlug) : '',
            'file_url' => DownloadRenderer::fileUrl($publicSlug),
            'usage_count' => count(DownloadUsageService::getInstance()->usagesFor($id)),
            'plans' => $this->service->planChoices((array) ($item['access_plans'] ?? [])),
            'connection' => $connection,
            'version_draft' => is_array($versionDraft) && (int) ($versionDraft['id'] ?? 0) === $id ? $versionDraft : null,
        ] + $this->imageContext() + $this->common();

        if ($section === 'images') {
            $data['screenshots'] = DownloadImageService::getInstance()->screenshots($id);
            $data['cover_texts'] = DownloadImageService::coverTexts($item);
            if (is_array($imagesDraft) && (int) ($imagesDraft['id'] ?? 0) === $id) {
                $data = self::withImagesDraft($data, $imagesDraft);
            }
        }

        if ($section === 'versions') {
            $settings = $this->service->settings();
            $data['max_size'] = DownloadSecurity::formatBytes($settings->maxSizeBytes());
            $data['allowed_types'] = $settings->allowedExtensions();
        }
        if ($section === 'properties') {
            $data['property_fields'] = $this->service->settings()->propertyFields();
        }
        if ($section === 'stats') {
            $stats = DownloadStatsService::getInstance();
            $period = DownloadStatsService::normalizePeriod($period);
            $data['period'] = $period;
            $data['summary'] = $stats->summary($period, $id);
            $data['series'] = $stats->dailySeries($period, $id);
            $data['by_version'] = $stats->versionBreakdown($id, $period);
            $data['sources'] = $stats->topSources($period, $id, 10);
        }
        if ($section === 'usage') {
            $data['usages'] = DownloadUsageService::getInstance()->usagesFor($id);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function getStatsData(int $period): array
    {
        $base = ['tab' => 'stats', 'view' => 'stats'] + $this->common();
        if (!$base['available']) {
            return $base;
        }
        $stats = DownloadStatsService::getInstance();
        $period = DownloadStatsService::normalizePeriod($period);

        return [
            'period' => $period,
            'summary' => $stats->summary($period),
            'series' => $stats->dailySeries($period),
            'top' => $stats->topDownloads($period, 10),
            'sources' => $stats->topSources($period, null, 10),
            'retention_days' => $stats->retentionDays(),
        ] + $base;
    }

    /**
     * @return array<string, mixed>
     */
    public function getCategoriesData(int $editId): array
    {
        $base = ['tab' => 'categories', 'view' => 'categories'] + $this->common();
        $categories = $base['available'] ? $this->service->categories() : [];
        $edit = null;
        foreach ($categories as $category) {
            if ((int) $category['id'] === $editId) {
                $edit = $category;
            }
        }

        $sources = new DownloadSourcesModule();

        return ['list' => $categories, 'edit' => $edit, 'bulk' => self::categoryBulkAction(), 'sources_available' => $sources->isAvailable(), 'source_counts' => $sources->countsByCategory()] + $this->imageContext() + $base;
    }

    /**
     * Reiter „GitHub“ (4.5.3)
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function getSourcesData(array $query): array
    {
        return (new DownloadSourcesModule())->getData($query) + ['available' => $this->isAvailable(), 'can_manage' => $this->canManage, 'can_view_stats' => $this->canViewStats];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettingsData(): array
    {
        $settings = $this->service->settings();

        return [
            'tab' => 'settings',
            'view' => 'settings',
            'settings' => $settings->all(),
            'file_type_groups' => DownloadSettings::FILE_TYPE_GROUPS,
            'server_limit' => DownloadSettings::serverUploadLimit() > 0 ? DownloadSecurity::formatBytes(DownloadSettings::serverUploadLimit()) : '',
            'property_lines' => self::propertyFieldsToText($settings->propertyFields()),
            'private_outside_webroot' => \CMS\Services\PrivateStorageService::getInstance()->isOutsideWebroot(),
        ] + $this->common();
    }

    /**
     * Was die Felder für Bilder brauchen: Tabellen vorhanden, Rechte der angemeldeten Person (4.5.3).
     *
     * @return array{images_available: bool, may_select: bool, may_upload: bool}
     */
    private function imageContext(): array
    {
        return [
            'images_available' => DownloadImageService::getInstance()->isAvailable(),
            'may_select' => DownloadImageService::maySelect(),
            'may_upload' => DownloadImageService::mayUpload(),
        ];
    }

    /** Bilder der Medienverwaltung für „Aus Medien wählen“; `/api/media` steht nur Administratoren offen. */
    public static function sendImageList(bool $canManage): never
    {
        $allowed = $canManage && DownloadImageService::maySelect();
        $items = [];
        if ($allowed) {
            $list = (new \CMS\Services\EditorJs\EditorJsImageLibraryService())->listImages();
            $items = array_values(array_filter((array) ($list['items'] ?? []), static fn (array $item): bool => in_array(strtolower(pathinfo((string) ($item['path'] ?? ''), PATHINFO_EXTENSION)), DownloadImageService::EXTENSIONS, true)));
        }
        http_response_code($allowed ? 200 : 403);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: private, no-store');
        echo json_encode($allowed ? ['success' => 1, 'items' => $items] : ['success' => 0, 'items' => [], 'message' => __('downloads.admin.error_forbidden')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /**
     * @return array<string, mixed>
     */
    private function common(): array
    {
        $available = $this->isAvailable();

        return [
            'available' => $available,
            'can_manage' => $this->canManage,
            'can_view_stats' => $this->canViewStats,
            'categories' => $available ? $this->service->categories() : [],
            'roles' => $available ? $this->service->availableRoles() : [],
            'plans' => $available ? $this->service->availablePlans() : [],
            'property_fields' => $this->service->settings()->propertyFields(),
        ];
    }

    /**
     * Abrufe der letzten Tage je Download (für die Liste).
     *
     * @param list<int> $ids
     * @return array<int, int>
     */
    private function recentHits(array $ids, int $days): array
    {
        if ($ids === []) {
            return [];
        }
        $repo = $this->service->repository();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $since = DownloadStatsService::dayBefore(time(), $days - 1);
        $hits = [];
        try {
            foreach ($repo->fetchAll(
                'SELECT download_id, SUM(hits) AS total FROM ' . $repo->table('downloads_stats_daily')
                . " WHERE stat_date >= ? AND download_id IN ({$placeholders}) GROUP BY download_id",
                array_merge([$since], $ids)
            ) as $row) {
                $hits[(int) $row['download_id']] = (int) $row['total'];
            }
            foreach ($repo->fetchAll(
                'SELECT download_id, COUNT(*) AS total FROM ' . $repo->table('downloads_events')
                . " WHERE aggregated = 0 AND created_at >= ? AND download_id IN ({$placeholders}) GROUP BY download_id",
                array_merge([$since . ' 00:00:00'], $ids)
            ) as $row) {
                $hits[(int) $row['download_id']] = ($hits[(int) $row['download_id']] ?? 0) + (int) $row['total'];
            }
        } catch (\Throwable) {
        }

        return $hits;
    }

    // ── Aktionen ─────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     * @return array<string, mixed>
     */
    public function handlePost(array $post, array $files, int $userId): array
    {
        $action = strtolower(trim(is_scalar($post['action'] ?? null) ? (string) $post['action'] : ''));
        if (!$this->canManage) {
            return ['success' => false, 'error' => __('downloads.admin.error_forbidden')];
        }
        if (!$this->isAvailable()) {
            return ['success' => false, 'error' => __('downloads.error.unavailable')];
        }

        if (DownloadSourcesModule::handles($action)) {
            return (new DownloadSourcesModule())->handlePost($action, $post, $userId);
        }

        return match ($action) {
            'create' => $this->create($post, $files, $userId),
            'save' => $this->save($post, $userId),
            'save_images' => $this->saveImages($post, $files, $userId),
            'add_version' => $this->addVersion($post, $files, $userId),
            'update_version' => $this->updateVersion($post, $userId),
            'set_current' => $this->setCurrent($post, $userId),
            'delete_version' => $this->deleteVersion($post, $userId),
            'trash', 'restore', 'delete' => $this->single($action, $post, $userId),
            'bulk' => $this->bulk($post, $userId),
            'save_category' => $this->saveCategory($post, $files, $userId),
            'delete_category' => $this->askCategory($post) ?? $this->deleteCategory($post),
            'bulk_categories' => $this->bulkCategories($post),
            'save_settings' => $this->saveSettings($post),
            'rebuild_usage' => $this->rebuildUsage(),
            default => ['success' => false, 'error' => __('downloads.admin.error_unknown_action')],
        };
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     * @return array<string, mixed>
     */
    private function create(array $post, array $files, int $userId): array
    {
        $input = $this->itemInput($post, ['title', 'summary', 'category_id', 'status', 'access_level', 'access_roles', 'access_plans']);
        $file = is_array($files['file'] ?? null) ? $files['file'] : null;
        $hasFile = $file !== null && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        $externalUrl = trim(is_scalar($post['external_url'] ?? null) ? (string) $post['external_url'] : '');
        $version = is_scalar($post['version'] ?? null) ? (string) $post['version'] : '';
        $back = self::url(['action' => 'new']);

        if ($hasFile) {
            $result = $this->service->createFromUpload($file, $input + ['version' => $version], $userId);
            if (!empty($result['success']) && isset($input['status']) && $input['status'] === 'archived') {
                $this->service->setStatus([(int) $result['id']], 'archived', $userId);
            }
        } else {
            if (trim((string) ($input['title'] ?? '')) === '') {
                return ['success' => false, 'error' => __('downloads.error.title_required'), '__redirect' => $back];
            }
            $result = $this->service->save($input, 0, $userId);
            if (!empty($result['success']) && $externalUrl !== '') {
                $versionResult = $this->service->addVersion((int) $result['id'], [
                    'version' => $version !== '' ? $version : '1.0',
                    'external_url' => $externalUrl,
                ], null, $userId);
                if (empty($versionResult['success'])) {
                    return [
                        'success' => true,
                        'type' => 'warning',
                        'message' => __('downloads.admin.created'),
                        'details' => [(string) ($versionResult['error'] ?? '')],
                        '__redirect' => self::url(['action' => 'edit', 'id' => (int) $result['id'], 'section' => 'versions']),
                    ];
                }
            }
        }

        if (empty($result['success'])) {
            return ['success' => false, 'error' => (string) ($result['error'] ?? __('downloads.error.save_failed')), '__redirect' => $back];
        }

        $id = (int) $result['id'];
        $hasVersion = $hasFile || $externalUrl !== '';

        return [
            'success' => true,
            'type' => $hasVersion ? 'success' : 'warning',
            'message' => __('downloads.admin.created'),
            'details' => $hasVersion ? [] : [__('downloads.admin.hint_no_version')],
            '__redirect' => self::url(['action' => 'edit', 'id' => $id, 'section' => $hasVersion ? 'general' : 'versions']),
        ];
    }

    /**
     * Speichert die Felder eines Abschnitts (nicht übermittelte Felder bleiben unverändert).
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function save(array $post, int $userId): array
    {
        $id = (int) ($post['id'] ?? 0);
        $section = in_array($post['section'] ?? '', self::SECTIONS, true) ? (string) $post['section'] : 'general';
        $back = self::url(['action' => 'edit', 'id' => $id, 'section' => $section]);
        $fields = match ($section) {
            'general' => ['title', 'slug', 'summary', 'description', 'category_id', 'tags', 'status', 'cover_media', 'author_name', 'license', 'requirements', 'external_links', 'is_signed', 'signature_info', 'is_featured', 'sort_order'],
            'properties' => ['properties'],
            'access' => ['access_level', 'access_roles', 'access_plans'],
            'seo' => ['seo_title', 'seo_description', 'seo_noindex'],
            default => [],
        };
        if ($fields === []) {
            return ['success' => false, 'error' => __('downloads.admin.error_unknown_action'), '__redirect' => $back];
        }

        $input = self::resolve($post, $this->itemInput($post, $fields));
        if ($section === 'general' && ($item = $this->service->get($id)) !== null) {
            // Ein anderes Bild nur mit dem Recht, die Medien zu sehen (4.5.3); der bisherige Wert bleibt immer erlaubt.
            if (isset($input['cover_media']) && trim($input['cover_media']) !== '' && trim($input['cover_media']) !== (string) $item['cover_media'] && !DownloadImageService::maySelect()) {
                return ['success' => false, 'error' => __('downloads.images.error.no_view_right'), '__redirect' => $back];
            }
            $stored = is_string($item[CustomFieldService::COLUMN] ?? null) ? $item[CustomFieldService::COLUMN] : null;
            $custom = CustomFieldService::getInstance()->applyInput(FeatureTranslation::DOWNLOAD, $post, $stored, ($input['status'] ?? '') === 'published');
            if ($custom['error'] !== null) {
                // Eingaben für das erneut angezeigte Formular aufbewahren.
                $_SESSION[self::DRAFT_SESSION_KEY] = ['id' => $id, 'opened_hashes' => $input[DownloadService::OPENED] ?? null, 'custom_fields_form' => $post[CustomFieldService::FIELD_VALUES] ?? null]
                    + ['external_links_text' => $input['external_links'] ?? '', 'tags_text' => $input['tags'] ?? '']
                    + array_intersect_key($input, array_flip(self::DRAFT_FIELDS));

                return ['success' => false, 'error' => $custom['error'], '__redirect' => $back];
            }
            if ($custom['json'] !== $stored) {
                $input[CustomFieldService::COLUMN] = $custom['json'];
            }
        }

        $result = $this->service->save($input, $id, $userId);
        if (empty($result['success'])) {
            if ($section === 'general' && isset($input[DownloadService::OPENED])) {
                // Die Prüfsummen vom Öffnen gelten weiter, sonst überschriebe der zweite Versuch, was der Abgleich inzwischen geschrieben hat.
                $_SESSION[self::DRAFT_SESSION_KEY] = ['id' => $id, 'opened_hashes' => $input[DownloadService::OPENED]];
                if (!empty($result['conflicts'])) {
                    $_SESSION[self::DRAFT_SESSION_KEY] += ['sync_conflicts' => $result['conflicts'], 'custom_fields_form' => $post[CustomFieldService::FIELD_VALUES] ?? null, 'external_links_text' => $input['external_links'] ?? '', 'tags_text' => $post['tags'] ?? '']
                        + array_filter(array_intersect_key($post, array_flip(['summary', 'license', 'status'])), 'is_string') + array_intersect_key($input, array_flip(self::DRAFT_FIELDS));
                }
            }

            return [
                'success' => false,
                'error' => (string) ($result['error'] ?? __('downloads.error.save_failed')),
                'details' => array_values(array_unique(array_map('strval', (array) ($result['errors'] ?? [])))),
                '__redirect' => $back,
            ];
        }

        return ['success' => true, 'message' => __('downloads.admin.saved'), '__redirect' => $back];
    }

    /**
     * Prüfsummen vom Öffnen des Editors und die Entscheidung nach einer gleichzeitigen Änderung (4.5.3): `mine` überschreibt den Stand, den die
     * Person gesehen hat, `github` lässt das Feld unverändert. Ohne Entscheidung fragt der Dienst wieder nach.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function resolve(array $post, array $input): array
    {
        if (!is_array($post[DownloadService::OPENED] ?? null)) {
            return $input;
        }
        $opened = array_filter($post[DownloadService::OPENED], 'is_string');
        foreach ((array) ($post['resolve'] ?? []) as $field => $choice) {
            if ($choice === 'github') {
                unset($input[$field]);
            } elseif ($choice === 'mine' && is_string($post['resolve_hash'][$field] ?? null)) {
                $opened[$field] = $post['resolve_hash'][$field];
            }
        }

        return $input + [DownloadService::OPENED => $opened];
    }

    /**
     * Abschnitt „Bilder“: Download-Bild und Screenshots (4.5.3). Rechte: `media.view` für die Auswahl, `media.upload` für neue Dateien.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     * @return array<string, mixed>
     */
    private function saveImages(array $post, array $files, int $userId): array
    {
        $id = (int) ($post['id'] ?? 0);
        $back = self::url(['action' => 'edit', 'id' => $id, 'section' => 'images']);
        $result = DownloadImageService::getInstance()->saveForm($id, $post, $files, $userId, DownloadImageService::maySelect(), DownloadImageService::mayUpload());
        if (!$result['success']) {
            // Texte und Reihenfolge bleiben im Formular; nur die gewählten Dateien kennt der Browser danach nicht mehr.
            $_SESSION[self::IMAGES_DRAFT_KEY] = ['id' => $id] + array_intersect_key($post, array_flip(['cover_media', 'cover_alt', 'cover_decorative', 'cover_remove', 'shots', 'new_paths']));

            return ['success' => false, 'error' => (string) ($result['error'] ?? __('downloads.error.save_failed')), '__redirect' => $back];
        }
        $added = (int) ($result['added'] ?? 0);

        return [
            'success' => true,
            'message' => $added === 0 ? __('downloads.admin.saved') : sprintf(__($added === 1 ? 'downloads.images.added_one' : 'downloads.images.added_many'), $added),
            'details' => isset($result['notice']) ? [$result['notice']] : [],
            '__redirect' => $back,
        ];
    }

    /**
     * Abgewiesene Eingaben über die gespeicherten Bilder legen. Gespeichertes Bild und gespeicherte Liste bleiben die Grundlage.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    private static function withImagesDraft(array $data, array $draft): array
    {
        $text = static fn (mixed $values, string $key): string => is_array($values) && is_scalar($values[$key] ?? null) ? (string) $values[$key] : '';
        if (is_string($draft['cover_media'] ?? null)) {
            $data['cover_input'] = $draft['cover_media'];
        }
        $data['cover_remove'] = !empty($draft['cover_remove']);
        $data['new_paths'] = $text($draft, 'new_paths');
        $data['cover_texts'] = ['alt' => ['de' => $text($draft['cover_alt'] ?? null, 'de'), 'en' => $text($draft['cover_alt'] ?? null, 'en')], 'decorative' => !empty($draft['cover_decorative'])];
        $order = [];
        foreach ($data['screenshots'] as $index => $shot) {
            $fields = is_array($draft['shots'] ?? null) ? ($draft['shots'][$shot['id']] ?? null) : null;
            $sort = max(0, (int) $text($fields, 'sort')) ?: $index + 1;
            if (is_array($fields)) {
                foreach (['alt', 'caption'] as $kind) {
                    foreach (DownloadImageService::LOCALES as $locale) {
                        $data['screenshots'][$index]['texts'][$kind][$locale] = $text($fields, $kind . '_' . $locale);
                    }
                }
                $data['screenshots'][$index] = ['is_decorative' => !empty($fields['decorative']), 'remove' => !empty($fields['remove']), 'sort' => $sort] + $data['screenshots'][$index];
            }
            // Dieselbe Regel wie beim Speichern: nach oben geschoben vor dem bisherigen Inhaber der Nummer.
            $order[$index] = [$sort, $sort <=> $index + 1, $index];
        }
        asort($order);
        $data['screenshots'] = array_map(static fn (int $index): array => $data['screenshots'][$index], array_keys($order));

        return $data;
    }

    /**
     * Formularwerte → Service-Eingabe (nur die angegebenen Felder; Kontrollkästchen ohne Wert = 0).
     *
     * @param array<string, mixed> $post
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private function itemInput(array $post, array $fields): array
    {
        $input = [];
        foreach ($fields as $field) {
            if (in_array($field, ['is_signed', 'is_featured', 'seo_noindex'], true)) {
                $input[$field] = !empty($post[$field]) ? 1 : 0;
                continue;
            }
            if (in_array($field, ['access_roles', 'access_plans'], true)) {
                $input[$field] = is_array($post[$field] ?? null) ? array_values(array_map('strval', $post[$field])) : [];
                continue;
            }
            if ($field === 'properties') {
                $input[$field] = is_array($post['properties'] ?? null) ? $post['properties'] : [];
                continue;
            }
            if (array_key_exists($field, $post) && is_scalar($post[$field])) {
                $input[$field] = (string) $post[$field];
            }
        }

        return $input;
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     * @return array<string, mixed>
     */
    private function addVersion(array $post, array $files, int $userId): array
    {
        $id = (int) ($post['id'] ?? 0);
        $back = self::url(['action' => 'edit', 'id' => $id, 'section' => 'versions']);
        $result = $this->service->addVersion($id, [
            'version' => is_scalar($post['version'] ?? null) ? (string) $post['version'] : '',
            'release_date' => is_scalar($post['release_date'] ?? null) ? (string) $post['release_date'] : '',
            'changelog' => is_scalar($post['changelog'] ?? null) ? (string) $post['changelog'] : '',
            'external_url' => is_scalar($post['external_url'] ?? null) ? (string) $post['external_url'] : '',
            'make_current' => !empty($post['make_current']),
        ], is_array($files['file'] ?? null) ? $files['file'] : null, $userId);

        return !empty($result['success'])
            ? ['success' => true, 'message' => __('downloads.admin.version_added'), '__redirect' => $back]
            : ['success' => false, 'error' => (string) ($result['error'] ?? __('downloads.error.save_failed')), '__redirect' => $back];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function updateVersion(array $post, int $userId): array
    {
        $id = (int) ($post['id'] ?? 0);
        $back = self::url(['action' => 'edit', 'id' => $id, 'section' => 'versions']);
        $version = $this->service->repository()->findVersion((int) ($post['version_id'] ?? 0));
        if ($version === null || (int) $version['download_id'] !== $id) {
            return ['success' => false, 'error' => __('downloads.error.version_not_found'), '__redirect' => $back];
        }
        $input = [];
        foreach (['version', 'release_date', 'changelog', 'external_url'] as $field) {
            if (array_key_exists($field, $post) && is_scalar($post[$field])) {
                $input[$field] = (string) $post[$field];
            }
        }
        $shown = $input;
        $input = self::resolve($post, $input);
        $result = $this->service->updateVersion((int) $version['id'], $input, $userId);
        if (empty($result['success']) && isset($input[DownloadService::OPENED])) {
            $_SESSION[self::VERSION_DRAFT_KEY] = ['id' => $id, 'version_id' => (int) $version['id'], 'opened_hashes' => $input[DownloadService::OPENED], 'input' => $shown, 'conflicts' => $result['conflicts'] ?? []];
        }

        return !empty($result['success'])
            ? ['success' => true, 'message' => __('downloads.admin.version_saved'), '__redirect' => $back]
            : ['success' => false, 'error' => (string) ($result['error'] ?? __('downloads.error.save_failed')), '__redirect' => $back];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function setCurrent(array $post, int $userId): array
    {
        $id = (int) ($post['id'] ?? 0);
        $back = self::url(['action' => 'edit', 'id' => $id, 'section' => 'versions']);
        $result = $this->service->setCurrentVersion($id, (int) ($post['version_id'] ?? 0), $userId);

        return !empty($result['success'])
            ? ['success' => true, 'message' => __('downloads.admin.version_current'), '__redirect' => $back]
            : ['success' => false, 'error' => (string) ($result['error'] ?? __('downloads.error.save_failed')), '__redirect' => $back];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function deleteVersion(array $post, int $userId): array
    {
        $id = (int) ($post['id'] ?? 0);
        $back = self::url(['action' => 'edit', 'id' => $id, 'section' => 'versions']);
        $version = $this->service->repository()->findVersion((int) ($post['version_id'] ?? 0));
        if ($version === null || (int) $version['download_id'] !== $id) {
            return ['success' => false, 'error' => __('downloads.error.version_not_found'), '__redirect' => $back];
        }
        $result = $this->service->deleteVersion((int) $version['id'], $userId);

        return !empty($result['success'])
            ? ['success' => true, 'message' => __('downloads.admin.version_deleted'), '__redirect' => $back]
            : ['success' => false, 'error' => (string) ($result['error'] ?? __('downloads.error.save_failed')), '__redirect' => $back];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function single(string $action, array $post, int $userId): array
    {
        $id = (int) ($post['id'] ?? 0);
        $item = $this->service->get($id);
        $listUrl = self::url(['status' => $action === 'trash' ? null : 'trash']);
        if ($item === null) {
            return ['success' => false, 'error' => __('downloads.error.not_found'), '__redirect' => self::url()];
        }

        if ($action === 'trash') {
            $usages = count(DownloadUsageService::getInstance()->usagesFor($id));
            if (!$this->service->trash($id, $userId)) {
                return ['success' => false, 'error' => __('downloads.error.save_failed'), '__redirect' => self::url(['action' => 'edit', 'id' => $id])];
            }

            return [
                'success' => true,
                'type' => $usages > 0 ? 'warning' : 'success',
                'message' => sprintf(__('downloads.admin.trashed'), (string) $item['title']),
                'details' => $usages > 0 ? [sprintf(__('downloads.admin.trashed_in_use'), $usages)] : [],
                '__redirect' => self::url(),
            ];
        }
        if ($action === 'restore') {
            return $this->service->restore($id, $userId)
                ? ['success' => true, 'message' => __('downloads.admin.restored'), '__redirect' => self::url(['action' => 'edit', 'id' => $id])]
                : ['success' => false, 'error' => __('downloads.error.save_failed'), '__redirect' => $listUrl];
        }

        if ((string) $item['status'] !== 'trash') {
            return ['success' => false, 'error' => __('downloads.admin.error_delete_requires_trash'), '__redirect' => $listUrl];
        }

        return $this->service->deletePermanently($id, $userId)
            ? ['success' => true, 'message' => __('downloads.admin.deleted'), '__redirect' => $listUrl]
            : ['success' => false, 'error' => __('downloads.error.save_failed'), '__redirect' => $listUrl];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function bulk(array $post, int $userId): array
    {
        $filters = self::filters(is_array($post['filter'] ?? null) ? $post['filter'] : []);
        $listUrl = self::url(['status' => $filters['status'], 'category' => $filters['category'], 'access' => $filters['access'], 'type' => $filters['type'], 'q' => $filters['q'], 'page' => $filters['page'] > 1 ? $filters['page'] : null]);
        $bulk = is_scalar($post['bulk_action'] ?? null) ? (string) $post['bulk_action'] : '';
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', is_array($post['ids'] ?? null) ? $post['ids'] : [])))), 0, self::MAX_BULK);
        if (!in_array($bulk, self::BULK_ACTIONS, true)) {
            return ['success' => false, 'error' => __('downloads.admin.error_bulk_action'), '__redirect' => $listUrl];
        }
        if ($ids === []) {
            return ['success' => false, 'error' => __('downloads.admin.error_bulk_empty'), '__redirect' => $listUrl];
        }

        $count = 0;
        switch ($bulk) {
            case 'publish':
            case 'draft':
            case 'archive':
                $count = $this->service->setStatus($ids, ['publish' => 'published', 'draft' => 'draft', 'archive' => 'archived'][$bulk], $userId);
                break;
            case 'category':
                $count = $this->service->setCategory($ids, (int) ($post['bulk_category'] ?? 0), $userId);
                break;
            case 'access':
                $access = is_scalar($post['bulk_access'] ?? null) ? (string) $post['bulk_access'] : '';
                if ($access === 'roles') {
                    return ['success' => false, 'error' => __('downloads.admin.error_bulk_roles'), '__redirect' => $listUrl];
                }
                $count = $this->service->setAccess($ids, $access, $userId);
                break;
            default:
                foreach ($ids as $id) {
                    $ok = match ($bulk) {
                        'trash' => $this->service->trash($id, $userId),
                        'restore' => $this->service->restore($id, $userId),
                        'delete' => ($this->service->get($id)['status'] ?? '') === 'trash' && $this->service->deletePermanently($id, $userId),
                        default => false,
                    };
                    $count += $ok ? 1 : 0;
                }
        }

        return ['success' => true, 'message' => sprintf(__('downloads.admin.bulk_done'), $count), '__redirect' => $listUrl];
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     * @return array<string, mixed>
     */
    private function saveCategory(array $post, array $files = [], int $userId = 0): array
    {
        $id = (int) ($post['category_id'] ?? 0);
        $result = $this->service->saveCategory([
            'name' => is_scalar($post['name'] ?? null) ? (string) $post['name'] : '',
            'slug' => is_scalar($post['slug'] ?? null) ? (string) $post['slug'] : '',
            'description' => is_scalar($post['description'] ?? null) ? (string) $post['description'] : '',
            'icon' => is_scalar($post['icon'] ?? null) ? (string) $post['icon'] : '',
            'status' => !empty($post['inactive']) ? 'inactive' : 'active',
            'sort_order' => (int) ($post['sort_order'] ?? 0),
        ], $id);
        $back = self::url(['tab' => 'categories', 'edit' => !empty($result['success']) ? null : ($id > 0 ? $id : null)]);
        if (!empty($result['success'])) {
            AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, 'downloads.category.save', 'Download-Kategorie gespeichert', 'download_category', (int) $result['id']);
            // Kategoriebild (4.5.3); ein Formular ohne das Feld lässt es unverändert.
            if (is_string($post['image_media'] ?? null) || is_array($files['image_file'] ?? null)) {
                $images = DownloadImageService::getInstance();
                $path = is_string($post['image_media'] ?? null) ? $post['image_media'] : (string) ($this->service->repository()->findTerm((int) $result['id'])['image_media'] ?? '');
                $image = $images->saveCategoryImage((int) $result['id'], $path, is_array($files['image_file'] ?? null) ? $files['image_file'] : null, !empty($post['image_remove']), $userId, DownloadImageService::maySelect(), DownloadImageService::mayUpload());
                if (!$image['success']) {
                    return [
                        'success' => true, 'type' => 'warning', 'message' => __('downloads.images.category_without_image'), 'details' => [(string) ($image['error'] ?? '')],
                        '__redirect' => self::url(['tab' => 'categories', 'edit' => (int) $result['id']]),
                    ];
                }
            }
        }

        return !empty($result['success'])
            ? ['success' => true, 'message' => __('downloads.admin.category_saved'), '__redirect' => $back]
            : ['success' => false, 'error' => (string) ($result['error'] ?? __('downloads.error.save_failed')), '__redirect' => $back];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function deleteCategory(array $post): array
    {
        $back = self::url(['tab' => 'categories']);

        return $this->service->deleteCategory((int) ($post['category_id'] ?? 0))
            ? ['success' => true, 'message' => __('downloads.admin.category_deleted'), '__redirect' => $back]
            : ['success' => false, 'error' => __('downloads.error.category_not_found'), '__redirect' => $back];
    }

    /**
     * Eine Kategorie mit Verbindungen zu GitHub löscht erst nach einer Rückfrage vom Server (4.5.3), auch ohne JavaScript.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>|null null = keine Verbindungen
     */
    private function askCategory(array $post): ?array
    {
        $id = (string) (int) ($post['category_id'] ?? 0);

        return isset((new DownloadSourcesModule())->countsByCategory()[(int) $id])
            ? $this->bulkCategories(['action' => 'bulk_categories', 'bulk_action' => 'delete', 'ids' => [$id], 'list_query' => 'tab=categories'])
            : null;
    }

    /** 4.5.1: Mehrfachauswahl der Kategorien. */
    public static function categoryBulkAction(): BulkAction
    {
        return new BulkAction('downloadCategoriesBulk', ['delete' => [
            'label' => (string) __('downloads.admin.action_delete'), 'danger' => true,
            'done' => [(string) __('downloads.admin.bulk_categories_deleted_one'), (string) __('downloads.admin.bulk_categories_deleted_many')],
            'question' => [(string) __('downloads.admin.bulk_categories_question_one'), (string) __('downloads.admin.bulk_categories_question_many')],
            'warning' => (string) __('downloads.admin.bulk_categories_warning'),
        ]]);
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function bulkCategories(array $post): array
    {
        $names = array_column($this->service->categories(), 'name', 'id');
        $name = static fn (string $id): string => (string) ($names[(int) $id] ?? '');
        $sources = (new DownloadSourcesModule())->countsByCategory();

        return self::categoryBulkAction()->handle($post, fn (string $id): array => $this->deleteCategory(['category_id' => $id]), [
            'name' => $name,
            'preview' => static fn (array $ids): array => ['columns' => [], 'rows' => array_map(static fn (string $id): array => ['id' => $id, 'cells' => [$name($id) !== '' ? $name($id) : $id],
                'notes' => match ($sources[(int) $id] ?? 0) {
                    0 => [],
                    1 => [(string) __('downloads.connections.category_note_one')],
                    default => [sprintf((string) __('downloads.connections.category_note_many'), $sources[(int) $id])],
                }], $ids)],
            'back' => self::url(['tab' => 'categories']),
        ]);
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function saveSettings(array $post): array
    {
        $raw = is_array($post['settings'] ?? null) ? $post['settings'] : [];
        $values = [];
        foreach (DownloadSettings::DEFAULTS as $key => $default) {
            if ($key === 'property_fields' || $key === 'allowed_types') {
                continue;
            }
            if (is_bool($default)) {
                $values[$key] = !empty($raw[$key]);
            } elseif (array_key_exists($key, $raw) && is_scalar($raw[$key])) {
                $values[$key] = (string) $raw[$key];
            }
        }
        // Formular aus der Zeit vor dem Update: Ohne das Feld „Sichtbar für“ kennt es den Schalter nicht und schaltet nichts aus.
        if (!array_key_exists('page_visibility', $raw)) {
            unset($values['page_enabled']);
        }
        $values['allowed_types'] = is_array($raw['allowed_types'] ?? null) ? array_values(array_map('strval', $raw['allowed_types'])) : [];
        $values['property_fields'] = self::textToPropertyFields(is_scalar($post['property_lines'] ?? null) ? (string) $post['property_lines'] : '');

        // 4.4.4: Eine leere Liste erlaubt alle externen Domains. Ein Tippfehler darf die Beschränkung deshalb nicht aufheben.
        $rejected = new \CMS\Http\RejectedInput();
        $values = $rejected->numbers($values, $this->service->settings()->all(), array_map(static fn (string $key): string => (string) __('downloads.admin.' . $key), [
            'per_page' => 'set_per_page',
            'max_size_mb' => 'set_max_size',
            'rate_limit_max' => 'set_rate_max',
            'rate_limit_window' => 'set_rate_window',
            'dedupe_window_minutes' => 'set_dedupe',
            'stats_retention_days' => 'set_retention',
            'source_run_retention_days' => 'set_source_runs',
        ]));
        $domains = (string) ($values['external_allowed_domains'] ?? '');
        $entries = array_filter(array_map(static fn (string $d): string => trim($d, " .\t\r\n"), preg_split('/[\s,;]+/', strtolower($domains)) ?: []), static fn (string $d): bool => $d !== '');
        if (array_diff($entries, DownloadSettings::parseDomainList($domains)) !== []) {
            $rejected->reject((string) __('downloads.admin.set_domains'));
            $values['external_allowed_domains'] = $this->service->settings()->string('external_allowed_domains');
        }

        $back = self::url(['tab' => 'settings']);
        if (!$this->service->settings()->save($values)) {
            return ['success' => false, 'error' => __('downloads.admin.settings_failed'), '__redirect' => $back];
        }
        AuditLogger::instance()->log(AuditLogger::CAT_SETTING, 'downloads.settings.save', 'Download-Einstellungen gespeichert', 'downloads', null, [
            'page' => DownloadPage::isEnabled() ? DownloadPage::visibility() : 'off',
            'default_access' => $this->service->settings()->string('default_access'),
            'allowed_types' => $this->service->settings()->allowedExtensions(),
        ]);

        return $rejected->result((string) __('downloads.admin.settings_saved')) + ['__redirect' => $back];
    }

    /**
     * @return array<string, mixed>
     */
    private function rebuildUsage(): array
    {
        $count = DownloadUsageService::getInstance()->rebuild();

        return ['success' => true, 'message' => sprintf(__('downloads.admin.usage_rebuilt'), $count), '__redirect' => self::url(['tab' => 'settings'])];
    }

    // ── Eigenschaftsfelder als Text („Schlüssel | Bezeichnung | Typ | Optionen“) ──

    /**
     * @param list<array{key:string,label:string,type:string,options:list<string>}> $fields
     */
    public static function propertyFieldsToText(array $fields): string
    {
        $lines = [];
        foreach ($fields as $field) {
            $line = $field['key'] . ' | ' . $field['label'] . ' | ' . $field['type'];
            if ($field['options'] !== []) {
                $line .= ' | ' . implode(', ', $field['options']);
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function textToPropertyFields(string $text): array
    {
        $fields = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $parts = array_map('trim', explode('|', $line, 4));
            if (($parts[0] ?? '') === '') {
                continue;
            }
            $fields[] = [
                'key' => $parts[0],
                'label' => $parts[1] ?? '',
                'type' => strtolower($parts[2] ?? 'text'),
                'options' => isset($parts[3]) ? array_map('trim', explode(',', $parts[3])) : [],
            ];
        }

        return DownloadSettings::normalizePropertyFields($fields);
    }

    // ── Exporte ──────────────────────────────────────────────────────────────

    public function streamStatsCsv(int $period, ?int $downloadId): never
    {
        $rows = DownloadStatsService::getInstance()->csvRows(DownloadStatsService::normalizePeriod($period), $downloadId);
        AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, 'downloads.stats.export', 'Download-Statistik als CSV exportiert', 'download', $downloadId, ['period' => $period]);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="download-statistik-' . date('Ymd') . '.csv"');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'wb');
        if ($out !== false) {
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                // SEC-410-21 / Audit 4.2.0 AP-20: Formel-Injection in Tabellenprogrammen verhindern, zentral wie alle CSV-Exporte.
                fputcsv($out, array_map(static fn (mixed $cell): string => \CMS\Services\CsvExchange::sanitizeCell($cell), $row), ';', '"', '');
            }
            fclose($out);
        }
        exit;
    }
}
