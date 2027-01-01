<?php
declare(strict_types=1);

/**
 * Downloads → GitHub (4.5.3): Verbindungen anlegen und einstellen, Ordner und Dateien wählen, Vorschau, Anlegen in Etappen, Abgleich mit
 * Bericht, Antworten auf Rückfragen, Zugangsschlüssel, dazu Herkunft und Bildvorschläge im Editor.
 *
 * Das Modul ordnet Formularfelder zu. Prüfungen und Abrufe liegen in `CMS\Services\Downloads\Github`; `manage_downloads` und CSRF prüft vorher
 * {@see DownloadsModule::handlePost()} samt Seitenhülle. Alle Schritte gehen ohne JavaScript.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\Http\BulkAction;
use CMS\Services\BatchJobService;
use CMS\Services\Downloads\DownloadImageService;
use CMS\Services\Downloads\DownloadService;
use CMS\Services\Downloads\DownloadSettings;
use CMS\Services\Downloads\Github\EntryPlanner;
use CMS\Services\Downloads\Github\GithubException;
use CMS\Services\Downloads\Github\GithubRateLimit;
use CMS\Services\Downloads\Github\GithubToken;
use CMS\Services\Downloads\Github\GithubTree;
use CMS\Services\Downloads\Github\ImageSuggestions;
use CMS\Services\Downloads\Github\SourceAlerts;
use CMS\Services\Downloads\Github\SourceException;
use CMS\Services\Downloads\Github\SourceItems;
use CMS\Services\Downloads\Github\SourceRepository;
use CMS\Services\Downloads\Github\SourceService;
use CMS\Services\Downloads\Github\SourceSettings;
use CMS\Services\Downloads\Github\SourceSync;
use CMS\Services\Downloads\Github\TargetReader;

final class DownloadSourcesModule
{
    public const TAB = 'connections';
    /** Aktion des Tokens für die Etappen per JavaScript (`/admin/downloads?source_job=1`) */
    public const JOB_TOKEN = 'admin_downloads_source_job';
    public const BROWSE_ROWS = 100;
    /** Jede Zeile hat mehrere Felder; PHP nimmt je Formular meist 1 000 an. */
    public const PREVIEW_ROWS = 25;
    public const ITEM_ROWS = 50;
    public const STATES = ['open', 'missing', 'new', 'linked', 'archived', 'detached', 'ignored', 'removed', 'seen'];

    private const FORM_SESSION = 'admin_download_source_form';
    /** Treffer der Suche nach vorhandenen Downloads */
    private const LINK_ROWS = 20;

    private readonly SourceService $service;
    private readonly SourceRepository $sources;
    private readonly DownloadService $downloads;

    public function __construct(?SourceService $service = null)
    {
        $this->service = $service ?? new SourceService();
        $this->sources = $this->service->repository();
        $this->downloads = DownloadService::getInstance();
    }

    public function isAvailable(): bool
    {
        return $this->downloads->isAvailable() && $this->sources->isAvailable();
    }

    /**
     * Anders als DownloadsModule::url() lässt sie keinen Wert weg: Ein Ordner darf auch `all` oder `0` heißen.
     *
     * @param array<string, mixed> $query
     */
    public static function url(array $query = []): string
    {
        return '/admin/downloads?' . http_build_query(['tab' => self::TAB] + array_filter($query, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== 0));
    }

    // ── Daten für die Ansichten ──────────────────────────────────────────────

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function getData(array $query): array
    {
        $base = ['tab' => self::TAB, 'view' => self::TAB, 'sources_available' => $this->isAvailable()];
        if (!$base['sources_available']) {
            return ['step' => 'list'] + $base;
        }
        $id = self::number($query['source'] ?? 0);
        try {
            return match (true) {
                $id === 0 && ($query['action'] ?? '') === 'connect' => $this->connectData(self::number($query['category'] ?? 0)),
                $id === 0 => $this->listData(self::number($query['category'] ?? 0)),
                default => $this->sourceData($this->service->find($id), $query),
            } + $base;
        } catch (SourceException $e) {
            return ['step' => 'list', 'problem' => $e->getMessage()] + $this->listData(0) + $base;
        }
    }

    /** @return array<string, mixed> */
    private function listData(int $categoryId): array
    {
        $counts = $this->sources->counts();
        $rows = [];
        foreach ($this->sources->all($categoryId > 0 ? $categoryId : null) as $source) {
            $rows[] = $source + ['counts' => $counts[$source['id']] ?? []];
        }

        return ['step' => 'list', 'rows' => $rows, 'category' => $categoryId, 'categories' => $this->categories(), 'token_state' => GithubToken::state()];
    }

    /** @return array<string, mixed> */
    private function connectData(int $categoryId): array
    {
        $stored = $_SESSION[self::FORM_SESSION] ?? null;
        unset($_SESSION[self::FORM_SESSION]);

        return ['step' => 'connect', 'form' => is_array($stored) ? $stored : ['category_id' => $categoryId], 'rejected' => is_array($stored), 'token_state' => GithubToken::state()] + $this->formContext();
    }

    /** @return array<string, mixed> */
    private function formContext(): array
    {
        return ['categories' => $this->categories(), 'roles' => $this->downloads->availableRoles(), 'plans' => $this->downloads->availablePlans(),
            'default_access' => $this->downloads->settings()->string('default_access')];
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function sourceData(array $source, array $query): array
    {
        $base = ['source' => $source, 'categories' => $this->categories()];
        $page = max(1, self::number($query['page'] ?? 1));
        $step = is_string($query['step'] ?? null) ? $query['step'] : '';
        try {
            return match ($step) {
                'select' => ['step' => 'select'] + $this->browseData($source, $query, $page),
                'preview' => ['step' => 'preview'] + $this->previewData($source, $page),
                'create' => ['step' => 'create'] + $this->jobData($source, self::number($query['job'] ?? 0)),
                'link' => ['step' => 'link'] + $this->linkData($source, self::number($query['item'] ?? 0), self::text($query['q'] ?? '', 100)),
                default => self::number($query['run'] ?? 0) > 0
                    ? ['step' => 'run'] + $this->runData($source, self::number($query['run']))
                    : ['step' => 'detail'] + $this->detailData($source, is_string($query['state'] ?? null) ? $query['state'] : '', $page),
            } + $base;
        } catch (GithubException|SourceException $e) {
            return ['step' => 'detail', 'problem' => $e->getMessage()] + $this->detailData($source, '', 1) + $base;
        }
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function browseData(array $source, array $query, int $page): array
    {
        if ($source['kind'] === SourceSettings::PROJECT) {
            throw new SourceException('not_found');
        }
        $filter = ['folder' => is_string($query['folder'] ?? null) ? $query['folder'] : '', 'q' => self::text($query['q'] ?? '', 100), 'ext' => self::text($query['ext'] ?? '', 20)];
        $planner = new EntryPlanner($this->service);
        $browse = $planner->browse($source['id'], $filter['folder'], $filter['q'], $filter['ext'], ($page - 1) * self::BROWSE_ROWS, self::BROWSE_ROWS);

        return ['browse' => $browse, 'filter' => $filter, 'page' => $page, 'pages' => max(1, (int) ceil($browse['total'] / self::BROWSE_ROWS))];
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function previewData(array $source, int $page): array
    {
        $preview = (new EntryPlanner($this->service))->preview($source['id'], ($page - 1) * self::PREVIEW_ROWS, self::PREVIEW_ROWS);
        foreach ($preview['rows'] as &$row) {
            if ($row['existing'] !== null) {
                // Ein Eintrag, den eine andere Verbindung abgleicht, bleibt dort.
                $owner = $this->sources->itemByDownload((int) $row['existing']['download_id'])['source_id'] ?? null;
                $row['existing']['taken'] = $owner !== null && $owner !== $source['id'];
            }
        }
        unset($row);

        return ['preview' => $preview, 'page' => $page, 'pages' => max(1, (int) ceil($preview['total'] / self::PREVIEW_ROWS)),
            'job' => BatchJobService::getInstance()->findActive(EntryPlanner::JOB, (string) $source['id'])] + $this->formContext();
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function jobData(array $source, int $jobId): array
    {
        $jobs = BatchJobService::getInstance();
        $job = $jobs->find($jobId);
        if ($job === null || $job['type'] !== EntryPlanner::JOB || (int) ($job['state']['source_id'] ?? 0) !== $source['id']) {
            throw new SourceException('job_missing');
        }
        $created = array_map('intval', (array) ($job['state']['created'] ?? []));
        $connected = array_map('intval', (array) ($job['state']['connected'] ?? []));

        return ['job' => $jobs->toPublic($job), 'created' => $this->names($created), 'connected' => $this->names($connected), 'skipped' => (int) ($job['state']['skipped'] ?? 0), 'status' => (string) ($job['state']['status'] ?? '')];
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function linkData(array $source, int $itemId, string $search): array
    {
        $target = $this->target($source, $itemId);
        $found = [];
        if ($search !== '') {
            foreach ($this->downloads->list(['search' => $search], 1, self::LINK_ROWS, 'updated')['items'] as $item) {
                $found[(int) $item['id']] = ['id' => (int) $item['id'], 'title' => (string) $item['title'], 'status' => (string) $item['status']];
            }
        }

        return ['target' => $target + ['item' => $itemId], 'q' => $search, 'found' => array_values($found)];
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function runData(array $source, int $runId): array
    {
        $run = $this->sources->run($runId);
        if ($run === null || $run['source_id'] !== $source['id']) {
            throw new SourceException('not_found');
        }
        $groups = [];
        foreach ($run['details'] as $detail) {
            $groups[(string) ($detail['type'] ?? '')][] = $detail;
        }

        return ['run' => $run, 'groups' => $groups, 'downloads' => $this->names(array_map('intval', array_column($run['details'], 'download')))];
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function detailData(array $source, string $state, int $page): array
    {
        $items = $this->sources->items($source['id']);
        $groups = array_fill_keys(self::STATES, []);
        $open = [];
        foreach ($items as $item) {
            $group = self::group($item);
            $groups[$group][] = $item;
            if ($item['state'] === SourceRepository::LINKED && !empty($item['written']['open']['token'])) {
                $open[] = $item;
            }
        }
        $groups['open'] = $open;
        $state = in_array($state, self::STATES, true) ? $state : '';
        // Bestand ohne Eintrag ist nur auf Wunsch zu sehen, er wäre sonst oft die ganze Liste.
        $shown = $state !== '' ? $groups[$state] : array_values(array_filter($items, static fn (array $item): bool => $item['state'] !== SourceRepository::SEEN));
        $pages = max(1, (int) ceil(count($shown) / self::ITEM_ROWS));
        $page = min($page, $pages);
        $rows = array_slice($shown, ($page - 1) * self::ITEM_ROWS, self::ITEM_ROWS);
        $jobs = BatchJobService::getInstance();
        $active = $jobs->findActive(EntryPlanner::JOB, (string) $source['id']);

        return ['items' => $rows, 'state' => $state, 'state_counts' => array_map('count', $groups), 'item_total' => count($shown), 'page' => $page, 'pages' => $pages, 'open' => array_slice($open, 0, self::ITEM_ROWS),
            'downloads' => $this->names([...array_map(static fn (array $item): int => (int) $item['download_id'], $rows), ...array_map(static fn (array $item): int => (int) $item['download_id'], $open)]),
            'has_entry' => array_filter($items, static fn (array $item): bool => $item['download_id'] !== null) !== [],
            'runs' => $this->sources->runs($source['id'], 10), 'job' => $active !== null ? $jobs->toPublic($active) : null, 'bulk' => self::itemBulkAction(),
            'selected' => count((new EntryPlanner($this->service))->selection($source['id'])), 'may_publish' => (new SourceSync($this->sources))->mayPublish($source['publish_confirmed_by'])] + $this->formContext();
    }

    /** Gruppe einer Zuordnung in der Liste */
    public static function group(array $item): string
    {
        return match (true) {
            $item['state'] === SourceRepository::LINKED && $item['missing_since'] !== '' => 'missing',
            default => (string) $item['state'],
        };
    }

    /** @return array<int, string> Nummer => Name */
    private function categories(): array
    {
        return array_column($this->downloads->categories(), 'name', 'id');
    }

    /**
     * @param list<int> $ids
     * @return array<int, array{id: int, title: string, status: string}>
     */
    private function names(array $ids): array
    {
        $names = [];
        foreach ($this->downloads->repository()->findItemsByIds(array_values(array_unique(array_filter($ids)))) as $id => $item) {
            $names[(int) $id] = ['id' => (int) $id, 'title' => (string) $item['title'], 'status' => (string) $item['status']];
        }

        return $names;
    }

    /**
     * Ziel aus einer Zuordnung dieser Verbindung; ohne Nummer das Repository eines Projekts
     *
     * @param array<string, mixed> $source
     * @return array{kind: string, path: string}
     */
    private function target(array $source, int $itemId): array
    {
        if ($itemId === 0 && $source['kind'] === SourceSettings::PROJECT) {
            return ['kind' => TargetReader::REPOSITORY, 'path' => ''];
        }
        $item = $this->sources->item($itemId);
        if ($item === null || $item['source_id'] !== $source['id']) {
            throw new SourceException('target_missing');
        }

        return ['kind' => $item['kind'], 'path' => $item['path']];
    }

    // ── Kategorien und Editor ────────────────────────────────────────────────

    /** @return array<int, int> Kategorie => Zahl der Verbindungen; leer ohne Tabellen */
    public function countsByCategory(): array
    {
        return $this->isAvailable() && SourceRepository::isUsed() ? array_count_values(array_filter(array_column($this->sources->all(), 'category_id'))) : [];
    }

    /**
     * Herkunft und Feldzustand eines Downloads für den Editor; null = nicht verbunden
     *
     * @param array<string, mixed> $item aus DownloadService::getFull()
     * @return array<string, mixed>|null
     */
    public function editorData(array $item, bool $suggest): ?array
    {
        if (!SourceRepository::isUsed() || !$this->isAvailable()) {
            return null;
        }
        $entry = (new SourceItems($this->service))->entry($item);
        if ($entry === null) {
            return null;
        }
        $data = ['entry' => $entry, 'opened' => $this->downloads->syncState($item), 'suggestions' => null, 'suggest_error' => ''];
        if ($suggest && $entry['source'] !== null && DownloadImageService::mayUpload()) {
            try {
                $data['suggestions'] = (new ImageSuggestions($this->service))->find((int) $item['id']);
            } catch (GithubException|SourceException $e) {
                $data['suggest_error'] = $e->getMessage();
            }
        }

        return $data;
    }

    // ── Aktionen ─────────────────────────────────────────────────────────────

    public static function handles(string $action): bool
    {
        return str_starts_with($action, 'source_');
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function handlePost(string $action, array $post, int $userId): array
    {
        $id = self::number($post['source'] ?? 0);
        $back = $id > 0 ? self::url(['source' => $id]) : self::url();
        try {
            if (!$this->isAvailable()) {
                throw new SourceException('unavailable');
            }
            if (function_exists('set_time_limit')) {
                // Ein Lauf wartet bis zu 30 Sekunden auf GitHub und schreibt danach noch.
                set_time_limit(120);
            }

            return match ($action) {
                'source_token' => $this->saveToken($post),
                'source_token_delete' => $this->deleteToken(),
                'source_connect' => $this->connect($post, $userId),
                'source_items' => $this->bulkItems($post, $userId),
                'source_settings' => $this->saveSettings($id, $post, $userId),
                'source_answer' => $this->answer($id, $post, $userId),
                'source_pause' => $this->pause($id, $userId),
                'source_resume' => $this->resume($id, $userId),
                'source_delete' => $this->delete($id, $post, $userId),
                'source_sync' => $this->sync($id, $post, $userId),
                'source_select' => $this->select($id, $post),
                'source_preview' => $this->preview($id, $post, $userId),
                'source_step' => $this->step($id, $post, $userId),
                'source_cancel' => $this->cancel($id, $post),
                'source_link' => $this->link($id, $post, $userId),
                'source_follow', 'source_detach', 'source_attach' => $this->editor($action, $post, $userId),
                'source_images' => $this->images($post, $userId),
                default => self::failure(__('downloads.admin.error_unknown_action'), $back),
            };
        } catch (GithubException|SourceException $e) {
            return self::failure($e->getMessage(), $this->returnTo($post, $back));
        }
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function saveToken(array $post): array
    {
        $token = trim(is_string($post['github_token'] ?? null) ? $post['github_token'] : '');
        if (!GithubToken::isValid($token)) {
            return self::failure(__('downloads.connections.token_invalid'), self::url());
        }
        if (!GithubToken::save($token)) {
            return self::failure(__('downloads.connections.token_failed'), self::url());
        }
        $this->tokenChanged('downloads.source.token.save', 'Zugangsschlüssel für GitHub gespeichert');

        return self::done(__('downloads.connections.token_saved'), self::url());
    }

    /** @return array<string, mixed> */
    private function deleteToken(): array
    {
        if (!GithubToken::delete()) {
            return self::failure(__('downloads.connections.token_failed'), self::url());
        }
        $this->tokenChanged('downloads.source.token.delete', 'Zugangsschlüssel für GitHub entfernt');

        return self::done(__('downloads.connections.token_deleted'), self::url());
    }

    /** Sperre und Alarm galten dem alten Schlüssel. Der Schlüssel selbst steht in keinem Protokoll. */
    private function tokenChanged(string $action, string $message): void
    {
        (new GithubRateLimit())->clear();
        CMS\Services\Alerts\AlertService::instance()->resolve(SourceAlerts::TOKEN);
        AuditLogger::instance()->log(AuditLogger::CAT_SETTING, $action, $message, 'downloads');
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function connect(array $post, int $userId): array
    {
        $categoryId = self::number($post['category_id'] ?? 0);
        $input = $this->settingsInput($post);
        $form = ['category_id' => $categoryId, 'address' => self::text($post['address'] ?? '', 2000), 'kind' => ($post['kind'] ?? '') === SourceSettings::PROJECT ? SourceSettings::PROJECT : SourceSettings::COLLECTION] + $input;
        $again = self::url(['action' => 'connect', 'category' => $categoryId]);
        try {
            $this->assertAccess($input);
            $connected = $this->service->connect($categoryId, $form['address'], $form, $userId);
        } catch (GithubException|SourceException $e) {
            $_SESSION[self::FORM_SESSION] = $form;

            return self::failure($e->getMessage(), $again);
        }

        $planner = new EntryPlanner($this->service);
        $planner->clear($connected['id']);
        $details = [];
        $step = 'select';
        try {
            if ($form['kind'] === SourceSettings::PROJECT) {
                $planner->select($connected['id'], ['']);
                $step = 'preview';
            } elseif ($connected['file'] !== '' && $planner->select($connected['id'], [$connected['file']]) === 0) {
                $details[] = (string) __('downloads.connections.file_not_selectable');
            }
        } catch (GithubException|SourceException $e) {
            $details[] = $e->getMessage();
        }

        return ['success' => true, 'message' => __('downloads.connections.connected'), 'details' => $details, '__redirect' => self::url(['source' => $connected['id'], 'step' => $step])];
    }

    /**
     * Einstellungen aus dem Formular. Kästchen und Listen ohne Auswahl fehlen im POST, deshalb stehen sie immer in der Eingabe.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function settingsInput(array $post): array
    {
        $input = [];
        foreach (['new_entries', 'updates', 'file_link', 'target', 'project_link', 'extensions', 'pattern', 'access_level', 'sync_interval'] as $field) {
            if (is_string($post[$field] ?? null)) {
                $input[$field] = mb_substr($post[$field], 0, 1000);
            }
        }
        if (isset($post['access_level'])) {
            $input['access_roles'] = array_values(array_filter((array) ($post['access_roles'] ?? []), 'is_string'));
            $input['access_plans'] = array_values(array_filter((array) ($post['access_plans'] ?? []), 'is_string'));
        }
        if (isset($post['project_link'])) {
            $input['prereleases'] = !empty($post['prereleases']);
        }

        return $input + ['confirmed' => !empty($post['confirmed'])];
    }

    /** @param array<string, mixed> $input */
    private function assertAccess(array $input): void
    {
        if (($input['access_level'] ?? '') === 'roles' && array_intersect($input['access_roles'] ?? [], array_map('strval', array_keys($this->downloads->availableRoles()))) === []) {
            throw new SourceException('roles_missing');
        }
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function saveSettings(int $id, array $post, int $userId): array
    {
        $source = $this->service->find($id);
        $input = $this->settingsInput($post);
        $this->assertAccess($input);
        if (isset($post['category_id']) && self::number($post['category_id']) !== (int) $source['category_id']) {
            $input['category_id'] = self::number($post['category_id']);
        }
        // Nur was sich ändert: Ein Wechsel von Branch oder Ordner fragt GitHub ab, das Speichern anderer Felder soll ohne gehen.
        foreach (['branch' => $source['follow_default'] ? '' : $source['branch'], 'sub_path' => $source['sub_path']] as $field => $stored) {
            if (is_string($post[$field] ?? null) && trim($post[$field], "/ \t") !== $stored) {
                $input[$field] = mb_substr($post[$field], 0, 500);
            }
        }
        $this->service->update($id, $input, $userId);

        return self::done(__('downloads.connections.settings_saved'), self::url(['source' => $id]));
    }

    /**
     * Antwort auf eine Rückfrage der Verbindung
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function answer(int $id, array $post, int $userId): array
    {
        $back = self::url(['source' => $id]);
        $items = new SourceItems($this->service);
        switch ($post['answer'] ?? '') {
            case 'archive':
                $count = $items->archiveMissing($id, null, $userId);

                return self::done(self::count('downloads.connections.archived', $count), $back);
            case 'detach':
                $ids = array_column(array_filter($this->sources->items($id), static fn (array $item): bool => self::group($item) === 'missing'), 'id');
                $count = $items->detach($id, $ids, $userId);

                return self::done(self::count('downloads.connections.detached', $count), $back);
            case 'branch':
            case 'sub_path':
                $field = (string) $post['answer'];
                $this->service->update($id, [$field => mb_substr(is_string($post[$field] ?? null) ? $post[$field] : '', 0, 500)], $userId);

                return self::done(__('downloads.connections.moved'), $back);
            default:
                return self::failure(__('downloads.admin.error_unknown_action'), $back);
        }
    }

    /** @return array<string, mixed> */
    private function pause(int $id, int $userId): array
    {
        $this->service->pause($id, $userId);

        return self::done(__('downloads.connections.paused'), self::url(['source' => $id]));
    }

    /** @return array<string, mixed> */
    private function resume(int $id, int $userId): array
    {
        $this->service->resume($id, $userId);

        return self::done(__('downloads.connections.resumed'), self::url(['source' => $id]));
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function delete(int $id, array $post, int $userId): array
    {
        if (empty($post['confirmed'])) {
            return self::failure(__('downloads.connections.delete_confirm_missing'), self::url(['source' => $id]));
        }
        $this->service->delete($id, $userId);
        (new EntryPlanner($this->service))->clear($id);

        return self::done(__('downloads.connections.deleted'), self::url());
    }

    /**
     * „Jetzt abgleichen“, auf Wunsch mit gemeldeten Änderungen, die übernommen werden
     *
     * @param array<string, mixed> $post `accept[<Zuordnung>]` => Kennung der Änderung
     * @return array<string, mixed>
     */
    private function sync(int $id, array $post, int $userId): array
    {
        $accept = [];
        foreach ((array) ($post['accept'] ?? []) as $itemId => $token) {
            if (is_string($token) && preg_match('/^[0-9a-f]{1,64}\z/', $token) === 1) {
                $accept[(int) $itemId] = $token;
            }
        }
        if (isset($post['accepting']) && $accept === []) {
            return self::failure(__('downloads.connections.accept_empty'), self::url(['source' => $id]));
        }
        $report = (new SourceSync($this->sources))->run($id, SourceSync::MANUAL, $userId, $accept);
        $back = self::url(['source' => $id, 'run' => $report['run_id'] > 0 ? $report['run_id'] : null]);
        if ($report['result'] === SourceSync::BUSY) {
            return self::failure($report['message'], $back);
        }
        if (in_array($report['result'], [SourceSync::SUCCESS, SourceSync::PARTIAL, SourceSync::QUESTION], true)) {
            $calm = $report['result'] === SourceSync::SUCCESS && empty($report['counts']['errors']);

            return ['success' => true, 'type' => $calm ? 'success' : 'warning', 'message' => $report['result'] === SourceSync::SUCCESS ? __($calm ? 'downloads.connections.synced' : 'downloads.connections.synced_errors') : $report['message'], '__redirect' => $back];
        }

        return self::failure($report['message'], $back);
    }

    /**
     * Auswahl eines Ordners merken und weiterblättern. Knöpfe statt Links, damit auch ohne JavaScript kein Haken verloren geht.
     *
     * @param array<string, mixed> $post `shown[]` angezeigte Pfade, `paths[]` angekreuzte, `go` Ordner, `page` Seite, `next` weiter zur Vorschau, `clear` Auswahl leeren
     * @return array<string, mixed>
     */
    private function select(int $id, array $post): array
    {
        $source = $this->service->find($id);
        $planner = new EntryPlanner($this->service);
        $strings = static fn (mixed $list): array => array_slice(array_values(array_filter(is_array($list) ? $list : [], 'is_string')), 0, self::BROWSE_ROWS);
        $folder = is_string($post['go'] ?? null) ? $post['go'] : (is_string($post['folder'] ?? null) ? $post['folder'] : '');
        $moved = is_string($post['go'] ?? null);
        $filter = $moved ? [] : ['q' => self::text($post['q'] ?? '', 100), 'ext' => self::text($post['ext'] ?? '', 20)];
        // Ordner mit leerem Namen gibt es nicht: `go` ist beim obersten Ordner des Repositorys leer.
        $view = ['source' => $id, 'step' => 'select', 'folder' => $folder] + $filter;
        if (isset($post['clear'])) {
            $planner->clear($id);

            return self::done(__('downloads.connections.selection_cleared'), self::url($view));
        }
        $chosen = $strings($post['paths'] ?? []);
        try {
            $before = array_map('strval', array_keys($planner->selection($id)));
            $count = $planner->select($id, array_values(array_diff($chosen, $before)), array_values(array_diff($strings($post['shown'] ?? []), $chosen)));
        } catch (SourceException $e) {
            return self::failure($e->getMessage(), self::url(['folder' => is_string($post['folder'] ?? null) ? $post['folder'] : ''] + $view + ['q' => $post['q'] ?? '', 'ext' => $post['ext'] ?? '']));
        }
        if (isset($post['next'])) {
            return $count > 0
                ? ['success' => true, 'message' => '', '__redirect' => self::url(['source' => $source['id'], 'step' => 'preview'])]
                : self::failure((new SourceException('nothing_selected'))->getMessage(), self::url($view));
        }
        $page = isset($post['filter']) || $moved ? 0 : self::number($post['page'] ?? 0);

        return ['success' => true, 'message' => '', '__redirect' => self::url($view + ['page' => $page > 1 ? $page : null])];
    }

    /**
     * Eingaben der Vorschau merken, dann blättern, neu prüfen oder anlegen
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function preview(int $id, array $post, int $userId): array
    {
        $source = $this->service->find($id);
        $planner = new EntryPlanner($this->service);
        $current = max(1, self::number($post['current'] ?? 1));
        $here = self::url(['source' => $id, 'step' => 'preview', 'page' => $current > 1 ? $current : null]);

        $access = ['access_roles' => array_values(array_filter((array) ($post['access_roles'] ?? []), 'is_string')), 'access_plans' => array_values(array_filter((array) ($post['access_plans'] ?? []), 'is_string'))];
        $rows = [];
        foreach ((array) ($post['rows'] ?? []) as $row) {
            if (!is_array($row) || !is_string($row['path'] ?? null)) {
                continue;
            }
            $rows[$row['path']] = array_diff_key($row, ['path' => 1]) + $access;
            if (($row['access_level'] ?? '') === 'roles') {
                $this->assertAccess(['access_level' => 'roles'] + $access);
            }
        }
        $planner->change($id, $rows, is_string($post['status'] ?? null) ? $post['status'] : null);
        // Beim Projekt lassen sich Ziel und Namensmuster hier noch ändern.
        if ($source['kind'] === SourceSettings::PROJECT && isset($post['target'])) {
            $settings = array_intersect_key($this->settingsInput($post), ['target' => 1, 'project_link' => 1, 'pattern' => 1, 'prereleases' => 1]);
            if (array_intersect_key(SourceSettings::normalize($settings + $source['settings']), $settings) !== array_intersect_key($source['settings'], $settings)) {
                $this->service->update($id, $settings, $userId);
                if (!isset($post['refresh'])) {
                    return ['success' => true, 'type' => 'info', 'message' => __('downloads.connections.preview_changed'), '__redirect' => $here];
                }
            }
        }

        if (is_string($post['drop'] ?? null)) {
            $planner->select($id, [], [$post['drop']]);

            return self::done(__('downloads.connections.preview_dropped'), $here);
        }
        if (!isset($post['create'])) {
            $page = self::number($post['page'] ?? $current);

            return ['success' => true, 'message' => '', '__redirect' => self::url(['source' => $id, 'step' => 'preview', 'page' => $page > 1 ? $page : null])];
        }

        $job = $planner->start($id, $userId);
        if (!empty($job['resumed'])) {
            return ['success' => true, 'type' => 'info', 'message' => __('downloads.connections.job_resumed'), '__redirect' => self::url(['source' => $id, 'step' => 'create', 'job' => $job['id']])];
        }

        return $this->step($id, ['job' => (string) $job['id']], $userId);
    }

    /**
     * Nächste Etappe
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function step(int $id, array $post, int $userId): array
    {
        $jobId = self::number($post['job'] ?? 0);
        $back = self::url(['source' => $id, 'step' => 'create', 'job' => $jobId]);
        try {
            $job = (new EntryPlanner($this->service))->step($id, $jobId, $userId);
        } catch (GithubException|SourceException $e) {
            return self::failure($e->getMessage(), $e instanceof SourceException && $e->reason === 'job_missing' ? self::url(['source' => $id]) : $back);
        }
        if ($job['wait'] !== '') {
            return ['success' => true, 'type' => 'warning', 'message' => $job['wait'], '__redirect' => $back];
        }

        return ['success' => true, 'type' => $job['failed'] > 0 ? 'warning' : 'success', 'message' => $job['status'] === BatchJobService::STATUS_DONE ? __('downloads.connections.job_done') : '', '__redirect' => $back];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function cancel(int $id, array $post): array
    {
        $jobId = self::number($post['job'] ?? 0);
        $this->jobData($this->service->find($id), $jobId);
        BatchJobService::getInstance()->cancel($jobId);

        return self::done(__('downloads.connections.job_cancelled'), self::url(['source' => $id, 'step' => 'create', 'job' => $jobId]));
    }

    /**
     * Antwort für admin-batch-runner.js; `/admin/downloads?source_job=1` prüft vorher Recht und Token.
     *
     * @param array<string, mixed> $post `action` `source_step` oder `source_cancel`, `job_id`, `source`
     * @return array<string, mixed>
     */
    public function jobResponse(array $post, int $userId): array
    {
        $id = self::number($post['source'] ?? 0);
        $jobId = self::number($post['job_id'] ?? 0);
        try {
            if (($post['action'] ?? '') === 'source_cancel') {
                $this->cancel($id, ['job' => (string) $jobId]);

                return ['success' => true, 'job' => $this->jobData($this->service->find($id), $jobId)['job']];
            }
            $job = (new EntryPlanner($this->service))->step($id, $jobId, $userId);
            if ($job['wait'] !== '' && $job['wait'] !== (new SourceException('busy'))->getMessage()) {
                return ['success' => false, 'error' => $job['wait']];
            }

            return ['success' => true, 'job' => ['busy' => $job['busy'] || $job['wait'] !== ''] + array_diff_key($job, ['created' => 1, 'connected' => 1, 'skipped' => 1, 'wait' => 1])];
        } catch (GithubException|SourceException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * „Mit vorhandenem Eintrag verbinden“
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function link(int $id, array $post, int $userId): array
    {
        $target = $this->target($this->service->find($id), self::number($post['item'] ?? 0));
        (new SourceItems($this->service))->connect($id, $target['kind'], $target['path'], self::number($post['download'] ?? 0), $userId);

        return self::done(__('downloads.connections.linked'), self::url(['source' => $id]));
    }

    public static function itemBulkAction(): BulkAction
    {
        $action = static fn (string $key, array $more = []): array => $more + [
            'label' => (string) __('downloads.connections.bulk_' . $key),
            'done' => [(string) __('downloads.connections.bulk_' . $key . '_one'), (string) __('downloads.connections.bulk_' . $key . '_many')],
        ];

        return new BulkAction('downloadSourceItems', [
            'select' => $action('select'),
            'ignore' => $action('ignore'),
            'offer' => $action('offer'),
            'archive' => $action('archive', ['question' => [(string) __('downloads.connections.bulk_archive_question_one'), (string) __('downloads.connections.bulk_archive_question_many')], 'warning' => (string) __('downloads.connections.bulk_archive_warning')]),
            'republish' => $action('republish'),
            'detach' => $action('detach'),
            'attach' => $action('attach'),
        ]);
    }

    /**
     * Mehrfachauswahl der Zuordnungen einer Verbindung; die Nummer der Verbindung steht in jeder Zuordnung.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function bulkItems(array $post, int $userId): array
    {
        $ids = array_values(array_filter((array) ($post['ids'] ?? []), static fn (mixed $id): bool => is_string($id) && preg_match(BulkAction::IDS, $id) === 1));
        $first = $ids !== [] ? $this->sources->item((int) $ids[0]) : null;
        $sourceId = (int) ($first['source_id'] ?? 0);
        $back = $sourceId > 0 ? self::url(['source' => $sourceId]) : self::url();
        $items = new SourceItems($this->service);
        $selected = [];
        if (($post['bulk_action'] ?? '') === 'select' && $sourceId > 0 && count($ids) <= BulkAction::MAX) {
            // Gemeinsam statt einzeln: Jede Auswahl liest den Inhalt des Repositorys.
            $paths = [];
            foreach ($ids as $itemId) {
                $item = $this->sources->item((int) $itemId);
                if ($item !== null && $item['source_id'] === $sourceId && $item['download_id'] === null) {
                    $paths[$itemId] = $item['path'];
                }
            }
            $planner = new EntryPlanner($this->service);
            try {
                $planner->select($sourceId, array_values($paths));
            } catch (GithubException|SourceException $e) {
                return self::failure($e->getMessage(), $back);
            }
            $known = $planner->selection($sourceId);
            $selected = array_filter($paths, static fn (string $path): bool => isset($known[$path]));
            // Die Seite steht dabei, damit die der Liste nicht mitkommt.
            $back = $selected !== [] ? self::url(['source' => $sourceId, 'step' => 'preview', 'page' => 1]) : $back;
        }

        return self::itemBulkAction()->handle($post, function (string $id, string $action) use ($items, $sourceId, $selected, $userId): array {
            $one = [(int) $id];
            try {
                $changed = match ($action) {
                    'select' => isset($selected[$id]) ? 1 : 0,
                    'ignore' => $items->ignore($sourceId, $one),
                    'offer' => $items->offerAgain($sourceId, $one),
                    'archive' => $items->archiveMissing($sourceId, $one, $userId),
                    'republish' => $items->republish($sourceId, $one, $userId),
                    'detach' => $items->detach($sourceId, $one, $userId),
                    'attach' => $items->attach($sourceId, $one, $userId),
                    default => 0,
                };
            } catch (SourceException $e) {
                return ['success' => false, 'error' => $e->getMessage()];
            }

            return $changed > 0 ? ['success' => true] : ['success' => false, 'error' => (string) __('downloads.connections.bulk_' . $action . '_not')];
        }, [
            'name' => function (string $id): string {
                $item = $this->sources->item((int) $id);

                return $item === null ? '' : ($item['path'] !== '' ? $item['path'] : $item['repo_name']);
            },
            'back' => $back,
        ]);
    }

    /**
     * Herkunft im Editor: Feld wieder folgen lassen, Abgleich dieses Eintrags beenden oder fortsetzen
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function editor(string $action, array $post, int $userId): array
    {
        $downloadId = self::number($post['id'] ?? 0);
        $back = $this->returnTo($post, self::url());
        $items = new SourceItems($this->service);
        if ($action === 'source_follow') {
            return $items->follow($downloadId, is_string($post['field'] ?? null) ? $post['field'] : '', self::number($post['version_id'] ?? 0))
                ? self::done(__('downloads.connections.following'), $back)
                : self::failure(__('downloads.connections.following_failed'), $back);
        }
        $item = $this->sources->itemByDownload($downloadId);
        if ($item === null || $item['source_id'] === null) {
            throw new SourceException('not_found');
        }
        $detach = $action === 'source_detach';
        $changed = $detach ? $items->detach($item['source_id'], [$item['id']], $userId) : $items->attach($item['source_id'], [$item['id']], $userId);

        return $changed > 0
            ? self::done(self::count($detach ? 'downloads.connections.detached' : 'downloads.connections.attached', 1), $back)
            : self::failure(__('downloads.connections.bulk_' . ($detach ? 'detach' : 'attach') . '_not'), $back);
    }

    /**
     * Gewählte Bildvorschläge übernehmen
     *
     * @param array<string, mixed> $post `cover` Pfad, `shots[]` Pfade
     * @return array<string, mixed>
     */
    private function images(array $post, int $userId): array
    {
        $downloadId = self::number($post['id'] ?? 0);
        $back = DownloadsModule::url(['action' => 'edit', 'id' => $downloadId, 'section' => 'images']);
        $cover = is_string($post['cover'] ?? null) ? $post['cover'] : '';
        $shots = array_values(array_filter((array) ($post['shots'] ?? []), 'is_string'));
        if (!DownloadImageService::mayUpload()) {
            return self::failure(__('downloads.images.error.no_upload_right'), $back);
        }
        if ($cover === '' && $shots === []) {
            return self::failure(__('downloads.connections.images_empty'), $back . '&suggest=1');
        }
        $result = (new ImageSuggestions($this->service))->adopt($downloadId, $cover, $shots, $userId);
        if ($result['added'] === 0) {
            return ['success' => false, 'error' => __('downloads.connections.images_none'), 'details' => $result['errors'], '__redirect' => $back . '&suggest=1'];
        }

        return ['success' => true, 'type' => $result['errors'] !== [] ? 'warning' : 'success', 'message' => self::count('downloads.connections.images_added', $result['added']), 'details' => $result['errors'], '__redirect' => $back];
    }

    /** Vorschaubild eines Vorschlags ausliefern; GitHub erfährt vom Browser nichts (S454-12). */
    public static function sendImagePreview(bool $canManage, int $downloadId, string $path): never
    {
        $image = null;
        if ($canManage && DownloadImageService::mayUpload()) {
            // Zwölf Bilder laden zugleich; die Sitzung soll sie nicht nacheinander aufreihen.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            try {
                $image = (new ImageSuggestions())->preview($downloadId, $path);
            } catch (GithubException|SourceException) {
                $image = null;
            }
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($image !== null ? 200 : ($canManage ? 404 : 403));
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: ' . ($image['mime'] ?? 'text/plain; charset=UTF-8'));
        header('Cache-Control: private, ' . ($image !== null ? 'max-age=600' : 'no-store'));
        echo $image['contents'] ?? '';
        exit;
    }

    // ── Hilfen ───────────────────────────────────────────────────────────────

    /**
     * Rücksprung in den Schritt, aus dem das Formular kam; nur eigene Adressen
     *
     * @param array<string, mixed> $post
     */
    private function returnTo(array $post, string $default): string
    {
        $downloadId = self::number($post['id'] ?? 0);
        if ($downloadId > 0) {
            $section = in_array($post['section'] ?? '', DownloadsModule::SECTIONS, true) ? (string) $post['section'] : 'general';

            return DownloadsModule::url(['action' => 'edit', 'id' => $downloadId, 'section' => $section === 'general' ? null : $section]);
        }
        $id = self::number($post['source'] ?? 0);

        return match ($post['action'] ?? '') {
            'source_preview' => self::url(['source' => $id, 'step' => 'preview']),
            'source_link' => self::url(['source' => $id, 'step' => 'link', 'item' => self::number($post['item'] ?? 0), 'q' => self::text($post['q'] ?? '', 100)]),
            default => $default,
        };
    }

    private static function count(string $key, int $count): string
    {
        return $count === 1 ? (string) __($key . '_one') : sprintf((string) __($key . '_many'), $count);
    }

    /** @return array<string, mixed> */
    private static function done(string $message, string $back): array
    {
        return ['success' => true, 'message' => $message, '__redirect' => $back];
    }

    /** @return array<string, mixed> */
    private static function failure(string $message, string $back): array
    {
        return ['success' => false, 'error' => $message, '__redirect' => $back];
    }

    private static function number(mixed $value): int
    {
        return is_int($value) || (is_string($value) && preg_match('/^\d{1,18}\z/', $value) === 1) ? (int) $value : 0;
    }

    private static function text(mixed $value, int $max): string
    {
        return DownloadService::plainText(is_string($value) ? $value : '', $max);
    }
}
