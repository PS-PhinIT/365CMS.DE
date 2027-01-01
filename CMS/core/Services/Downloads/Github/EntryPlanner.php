<?php
/**
 * Auswahl, Vorschau und Anlegen von Downloads aus einer GitHub-Verbindung (4.5.3).
 *
 * Auswahl und Vorschau merkt sich der Server in der Sitzung, damit beides auch ohne JavaScript über mehrere Ordner und Seiten geht. Angelegt wird in
 * Etappen über BatchJobService: Jeder Aufruf von step() legt einige Einträge an, je Eintrag eine Transaktion. Nach einem Abbruch geht es an
 * derselben Stelle weiter; was es schon gibt, entsteht nicht doppelt.
 *
 * Pfade aus Formularen gelten nur, wenn sie im gespeicherten Baum der Verbindung stehen (S454-13).
 *
 * @package CMSv2\Core\Services\Downloads\Github
 *
 * @phpstan-import-type Source from SourceRepository
 * @phpstan-type Row array{kind: string, path: string, title: string, slug: string, action: string, access_level: string, access_roles: list<string>, access_plans: list<int>}
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\AuditLogger;
use CMS\Logger;
use CMS\Ops\JobLock;
use CMS\Services\BatchJobService;
use CMS\Services\Downloads\DownloadRepository;
use CMS\Services\Downloads\DownloadService;
use CMS\Services\Downloads\DownloadSettings;

if (!defined('ABSPATH')) {
    exit;
}

final class EntryPlanner
{
    public const JOB = 'download-source-create';
    /** Einträge je Anlage */
    public const MAX_SELECTION = 200;

    public const CREATE = 'create';
    public const SKIP = 'skip';
    public const CONNECT = 'connect';
    /** Trotzdem anlegen, obwohl es schon einen Eintrag mit diesem Ziel gibt */
    public const FORCE = 'force';

    private const SESSION = 'download_source_plans';
    /** Je Etappe höchstens so viele Einträge und Sekunden */
    private const STEP_ROWS = 20;
    private const STEP_SECONDS = 12.0;

    private readonly SourceService $service;
    private readonly SourceRepository $sources;
    private readonly EntryWriter $writer;
    private readonly DownloadRepository $repo;

    public function __construct(?SourceService $service = null, ?EntryWriter $writer = null)
    {
        $this->service = $service ?? new SourceService();
        $this->sources = $this->service->repository();
        $this->writer = $writer ?? new EntryWriter($this->sources);
        $this->repo = DownloadRepository::getInstance();
    }

    // ── Ansehen und auswählen ──────────────────────────────────────────────

    /**
     * Inhalt eines Ordners
     *
     * @param string $search Teil des Namens; sucht dann im ganzen verbundenen Ordner
     * @param string $extension nur Dateien mit dieser Endung (Ordner bleiben)
     * @return array{folder: string, breadcrumbs: list<array{name: string, path: string}>, entries: list<array{path: string, name: string, kind: string, size: int, selectable: bool, reason: string, selected: bool, download_id: int}>, total: int, selected: int, extensions: list<string>, license: string, stand: string} `reason`: `too_long`, `domain`, `link`, `submodule`, `ignored`, `removed` oder leer; `download_id`: vorhandener Eintrag zu diesem Ziel
     * @throws SourceException|GithubException
     */
    public function browse(int $sourceId, string $folder = '', string $search = '', string $extension = '', int $offset = 0, int $limit = 200): array
    {
        $source = $this->service->find($sourceId);
        ['tree' => $tree, 'commit' => $commit] = $this->service->content($source);
        $root = $source['sub_path'];
        $folder = $folder !== '' ? trim($folder, '/') : $root;
        if (!$tree->hasFolder($folder) || !self::within($root, $folder)) {
            throw new GithubException('path_missing');
        }

        $children = $tree->children($folder);
        $extensions = [];
        foreach ($children as $entry) {
            if ($entry['kind'] === GithubTree::FILE && SourceSettings::extension($entry['name']) !== '') {
                $extensions[SourceSettings::extension($entry['name'])] = true;
            }
        }
        $search = trim($search);
        if ($search !== '') {
            $children = [];
            foreach ($tree->raw() as $path => $_) {
                $path = (string) $path;
                if (self::within($folder, $path) && $path !== $folder && mb_stripos(basename($path), $search) !== false) {
                    $children[] = (array) $tree->entry($path);
                }
            }
        }
        $extension = ltrim(strtolower(trim($extension)), '.');
        if ($extension !== '') {
            $children = array_values(array_filter($children, static fn (array $entry): bool => $entry['kind'] !== GithubTree::FILE || SourceSettings::extension($entry['name']) === $extension));
        }

        $total = count($children);
        $children = array_slice($children, max(0, $offset), max(1, $limit));
        $selection = $this->selection($sourceId);
        $reader = $this->reader($source, $commit, $tree);
        $hashes = [];
        foreach ($children as $entry) {
            $hashes[$entry['path']] = SourceRepository::targetHash($source['repo_id'], $source['branch'], $entry['kind'], $entry['path']);
        }
        $states = array_column($this->sources->items($sourceId), 'state', 'target_hash');
        $linked = $this->sources->itemsByTargets(array_values($hashes), $sourceId);
        $entries = [];
        foreach ($children as $entry) {
            $hash = $hashes[$entry['path']];
            $state = $states[$hash] ?? '';
            $hint = match (true) {
                in_array($entry['kind'], [GithubTree::LINK, GithubTree::SUBMODULE], true) => $entry['kind'],
                in_array($state, [SourceRepository::IGNORED, SourceRepository::REMOVED], true) => $state,
                default => TargetReader::linkProblem($reader->link($entry['kind'], $entry['path'])) ?? '',
            };
            // „Nicht mehr melden“ hindert niemanden daran, das Ziel selbst zu wählen.
            $entries[] = array_diff_key($entry, ['sha' => 1]) + ['selectable' => in_array($hint, ['', SourceRepository::IGNORED, SourceRepository::REMOVED], true), 'reason' => $hint,
                'selected' => isset($selection[$entry['path']]), 'download_id' => $linked[$hash]['download_id'] ?? 0];
        }

        $breadcrumbs = [['name' => $root !== '' ? basename($root) : explode('/', $source['name'])[1], 'path' => $root]];
        $path = $root;
        foreach ($folder === $root ? [] : explode('/', ltrim(substr($folder, strlen($root)), '/')) as $part) {
            $path = $path === '' ? $part : $path . '/' . $part;
            $breadcrumbs[] = ['name' => $part, 'path' => $path];
        }
        $extensions = array_map('strval', array_keys($extensions));
        sort($extensions);

        return ['folder' => $folder, 'breadcrumbs' => $breadcrumbs, 'entries' => $entries, 'total' => $total, 'selected' => count($selection), 'extensions' => $extensions,
            'license' => (string) ($source['info']['license'] ?? ''), 'stand' => $reader->stand()];
    }

    /**
     * Auswahl ändern. Unbekannte und nicht wählbare Pfade übergeht der Dienst.
     *
     * @param list<string> $add
     * @param list<string> $remove
     * @return int Zahl der gewählten Ziele
     * @throws SourceException `too_many`: mehr als 200
     */
    public function select(int $sourceId, array $add, array $remove = []): int
    {
        $source = $this->service->find($sourceId);
        $plan = $this->stored($sourceId);
        foreach ($remove as $path) {
            unset($plan['rows'][(string) $path]);
        }
        if ($add !== [] && $source['kind'] === SourceSettings::PROJECT) {
            $plan['rows'] = ['' => self::row(TargetReader::REPOSITORY, '')];
        } elseif ($add !== []) {
            ['tree' => $tree, 'commit' => $commit] = $this->service->content($source);
            $reader = $this->reader($source, $commit, $tree);
            foreach ($add as $path) {
                $entry = is_string($path) && self::within($source['sub_path'], $path) && $path !== $source['sub_path'] ? $tree->entry($path) : null;
                if ($entry !== null && in_array($entry['kind'], [GithubTree::FOLDER, GithubTree::FILE], true) && TargetReader::linkProblem($reader->link($entry['kind'], $path)) === null) {
                    $plan['rows'][$path] ??= self::row($entry['kind'], $path);
                }
            }
        }
        if (count($plan['rows']) > self::MAX_SELECTION) {
            throw new SourceException('too_many', ['{max}' => (string) self::MAX_SELECTION]);
        }
        $this->store($sourceId, $plan);

        return count($plan['rows']);
    }

    /** @return array<int|string, Row> Pfad => gemerkte Zeile */
    public function selection(int $sourceId): array
    {
        return $this->stored($sourceId)['rows'];
    }

    public function clear(int $sourceId): void
    {
        unset($_SESSION[self::SESSION][$sourceId]);
    }

    // ── Vorschau ───────────────────────────────────────────────────────────

    /**
     * Vorschau der gewählten Einträge. Beim Projekt mit Releases fragt sie GitHub nach dem neuesten.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, status: string, license: string, access_level: string, release: array{tag: string, matches: int, assets: list<string>}|null, problem: string} je Zeile `kind`, `path`, `title`, `slug`, `url`, `version`, `action`, `access_level`, `access_roles`, `access_plans`, `existing` (`download_id`, `title`, `force`: „Trotzdem anlegen“ möglich) oder null, `problem` (`too_long`, `domain`, `missing`, `no_release`, `asset_matches` oder leer); `problem` gilt für die ganze Anlage
     * @throws SourceException|GithubException
     */
    public function preview(int $sourceId, int $offset = 0, int $limit = 50): array
    {
        $source = $this->service->find($sourceId);
        $plan = $this->stored($sourceId);
        ['reader' => $reader, 'release' => $release, 'problem' => $problem] = $this->prepare($source, TargetReader::followsReleases($source) ? $this->service->open() : null, false);
        $rows = $this->complete($source, $plan['rows'], $reader);
        foreach ($rows as &$row) {
            if ($release !== null) {
                $row = ['url' => $release['url'], 'version' => $release['number']] + $row;
            }
            $row['problem'] = $problem !== '' ? $problem : $row['problem'];
        }
        unset($row);

        return ['rows' => array_slice($rows, max(0, $offset), max(1, $limit)), 'total' => count($rows), 'status' => $plan['status'], 'license' => $reader->license(),
            'access_level' => $source['settings']['access_level'] !== '' ? $source['settings']['access_level'] : DownloadSettings::getInstance()->string('default_access'),
            'release' => $release !== null ? ['tag' => $release['release']['tag'], 'matches' => $release['matches'], 'assets' => array_column($release['release']['assets'], 'name')] : null, 'problem' => $problem];
    }

    /**
     * Eingaben der Vorschau merken; nur gewählte Pfade und nur die mitgeschickten Felder.
     *
     * @param array<int|string, array<string, mixed>> $rows Pfad => `title`, `slug`, `action`, `access_level`, `access_roles`, `access_plans`
     * @param string|null $status `draft` oder `published` für die ganze Anlage
     */
    public function change(int $sourceId, array $rows, ?string $status = null): void
    {
        $this->service->find($sourceId);
        $plan = $this->stored($sourceId);
        foreach ($rows as $path => $input) {
            if (!isset($plan['rows'][$path]) || !is_array($input)) {
                continue;
            }
            $row = $plan['rows'][$path];
            foreach (['title' => 255, 'slug' => 190] as $field => $max) {
                if (is_scalar($input[$field] ?? null)) {
                    $row[$field] = DownloadService::plainText((string) $input[$field], $max);
                }
            }
            if (in_array($input['action'] ?? null, [self::CREATE, self::SKIP, self::CONNECT, self::FORCE], true)) {
                $row['action'] = $input['action'];
            }
            if (in_array($input['access_level'] ?? null, ['', ...DownloadSettings::ACCESS_LEVELS], true)) {
                $row['access_level'] = $input['access_level'];
                $row['access_roles'] = array_values(array_filter((array) ($input['access_roles'] ?? []), 'is_string'));
                $row['access_plans'] = DownloadRepository::intList((array) ($input['access_plans'] ?? []));
            }
            $plan['rows'][$path] = $row;
        }
        if ($status === 'draft' || $status === 'published') {
            $plan['status'] = $status;
        }
        $this->store($sourceId, $plan);
    }

    // ── Anlegen ────────────────────────────────────────────────────────────

    /**
     * Beginnt das Anlegen der Auswahl. Läuft für diese Verbindung schon eine Anlage, geht diese weiter und die Auswahl bleibt.
     *
     * @return array<string, mixed> Auftrag wie BatchJobService::toPublic(), dazu `resumed`
     * @throws SourceException `nothing_selected`, `paused`
     * @throws GithubException
     */
    public function start(int $sourceId, int $userId): array
    {
        $source = $this->service->find($sourceId);
        if ($source['status'] === 'paused') {
            throw new SourceException('paused');
        }
        $plan = $this->stored($sourceId);
        if ($plan['rows'] === []) {
            throw new SourceException('nothing_selected');
        }
        // Der Zusatz bei gleichen Titeln hängt von der ganzen Auswahl ab und steht deshalb jetzt fest.
        $titles = array_column($this->complete($source, $plan['rows'], $this->prepare($source, null, false)['reader']), 'title', 'path');
        foreach ($plan['rows'] as $path => $row) {
            $plan['rows'][$path]['title'] = $titles[$path];
        }
        $jobs = BatchJobService::getInstance();
        $started = $jobs->start(self::JOB, (string) $sourceId, count($plan['rows']), ['source_id' => $sourceId, 'rows' => array_values($plan['rows']), 'status' => $plan['status'], 'next' => 0, 'created' => [], 'connected' => [], 'skipped' => 0], $userId > 0 ? $userId : null);
        if (!$started['resumed']) {
            $this->clear($sourceId);
            AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, 'downloads.source.create', 'Downloads aus GitHub werden angelegt', 'download_source', $sourceId, ['count' => count($plan['rows']), 'status' => $plan['status'], 'user_id' => $userId]);
        }

        return $jobs->toPublic($started['job']) + ['resumed' => $started['resumed']];
    }

    /**
     * Nächste Etappe. Ohne JavaScript ruft „Weiter“ sie auf.
     *
     * @return array<string, mixed> Auftrag wie BatchJobService::toPublic(), dazu `created` (Nummern), `connected`, `skipped`, `wait` (Sätze, warum es gerade nicht weitergeht)
     * @throws SourceException `job_missing`, `paused`, `not_found`
     */
    public function step(int $sourceId, int $jobId, int $userId): array
    {
        $source = $this->service->find($sourceId);
        $jobs = BatchJobService::getInstance();
        $job = $jobs->find($jobId);
        if ($job === null || $job['type'] !== self::JOB || (int) ($job['state']['source_id'] ?? 0) !== $sourceId) {
            throw new SourceException('job_missing');
        }
        if ($source['status'] === 'paused') {
            throw new SourceException('paused');
        }
        $wait = '';
        $lock = JobLock::acquire(SourceSync::LOCK, ttlSeconds: 300, source: 'admin');
        if ($lock === null) {
            $wait = (new SourceException('busy'))->getMessage();
        } else {
            try {
                $job = $jobs->step($jobId, function (array $job) use ($source, $userId, &$wait): array {
                    return $this->work($source, $job['state'], $userId, $wait);
                });
            } finally {
                $lock->release();
            }
        }

        return $jobs->toPublic($job) + ['created' => $job['state']['created'] ?? [], 'connected' => $job['state']['connected'] ?? [], 'skipped' => (int) ($job['state']['skipped'] ?? 0), 'wait' => $wait];
    }

    /**
     * @param Source $source
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function work(array $source, array $state, int $userId, string &$wait): array
    {
        $result = ['processed' => 0, 'failed' => 0, 'errors' => [], 'state' => $state, 'done' => false];
        $started = microtime(true);
        try {
            $ready = $this->prepare($source, $this->service->open(), true);
            $source = $ready['source'];
        } catch (GithubException $e) {
            if ($e->isTemporary()) {
                $wait = $e->getMessage();

                return $result;
            }

            return $this->abandon($result, $e);
        }

        for ($count = 0; $state['next'] < count($state['rows']) && $count < self::STEP_ROWS && microtime(true) - $started < self::STEP_SECONDS; $count++) {
            $row = $state['rows'][$state['next']];
            try {
                $this->one($source, $row, $ready, $state, $userId);
            } catch (GithubException $e) {
                if (in_array($e->reason, ['limit', 'reserve', 'requests', 'time'], true)) {
                    $wait = $e->getMessage();
                    break;
                }
                $result['failed']++;
                $result['errors'][] = $this->name($source, $row) . ': ' . $e->getMessage();
            } catch (SourceException $e) {
                $result['failed']++;
                $result['errors'][] = $this->name($source, $row) . ': ' . $e->getMessage();
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('downloads')->error('Download aus GitHub konnte nicht angelegt werden.', ['source' => $source['id'], 'path' => $row['path'], 'exception' => $e::class, 'message' => $e->getMessage()]);
                $result['failed']++;
                $result['errors'][] = $this->name($source, $row) . ': ' . (new SourceException('internal'))->getMessage();
            }
            $state['next']++;
            $result['processed']++;
        }
        $result['state'] = $state;
        $result['done'] = $state['next'] >= count($state['rows']);

        return $result;
    }

    /**
     * @param Source $source
     * @param Row $row
     * @param array{reader: TargetReader, release: array<string, mixed>|null, problem: string} $ready
     * @param array<string, mixed> $state
     */
    private function one(array $source, array $row, array $ready, array &$state, int $userId): void
    {
        $row = $this->complete($source, [$row['path'] => $row], $ready['reader'])[0];
        if ($row['action'] === self::SKIP) {
            $state['skipped']++;

            return;
        }
        if ($row['action'] === self::CONNECT && $row['existing'] !== null) {
            (new SourceItems($this->service, $this->writer))->connectLocked($source['id'], $row['kind'], $row['path'], $row['existing']['download_id'], $userId);
            $state['connected'][] = $row['existing']['download_id'];

            return;
        }
        if ($row['problem'] !== '' || $ready['problem'] !== '') {
            $problem = $ready['problem'] !== '' ? $ready['problem'] : $row['problem'];
            throw new SourceException(match ($problem) {
                'too_long', 'domain' => 'link_' . $problem,
                'missing' => 'target_missing',
                default => $problem,
            });
        }
        $entry = ['title' => $row['title'], 'slug' => $row['slug'], 'access_level' => $row['access_level'], 'access_roles' => $row['access_roles'], 'access_plans' => $row['access_plans']]
            + $ready['reader']->describe($row['kind'], $row['path']);
        if ($ready['release'] !== null) {
            $release = $ready['release']['release'];
            $entry = ['version' => $ready['release']['number'], 'url' => $ready['release']['url'], 'release' => $release] + ReleaseMapper::fields($release) + $entry;
        }
        $publish = ($state['status'] ?? '') === 'published';
        $done = $this->writer->create($source, $entry, $userId, $publish);
        if ($publish && $done['created']) {
            $this->writer->publish($done['id'], $userId);
        }
        $state['created'][] = $done['id'];
    }

    // ── Hilfen ─────────────────────────────────────────────────────────────

    /**
     * Zeilen mit Link, Version, vorhandenem Eintrag und gültiger Aktion ergänzen
     *
     * @param Source $source
     * @param array<int|string, Row> $rows
     * @return list<array<string, mixed>>
     */
    private function complete(array $source, array $rows, TargetReader $reader): array
    {
        $hashes = [];
        $links = [];
        foreach ($rows as $path => $row) {
            $hashes[$path] = SourceRepository::targetHash($source['repo_id'], $source['branch'], $row['kind'], $row['path']);
            $links[$path] = $reader->link($row['kind'], $row['path']);
        }
        $linked = $this->sources->itemsByTargets(array_values($hashes), $source['id']);
        $byUrl = $this->sources->downloadsByUrl(array_values($links));
        $existing = [];
        foreach ($rows as $path => $row) {
            $item = $linked[$hashes[$path]] ?? null;
            $id = $item['download_id'] ?? $byUrl[$links[$path]]['download_id'] ?? 0;
            if ($id > 0) {
                $existing[$path] = ['download_id' => $id, 'force' => ($item['source_id'] ?? 0) !== $source['id']];
            }
        }
        $items = $this->repo->findItemsByIds(array_column($existing, 'download_id'));

        // Gleiche Titel bekommen den Ordner darüber davor.
        $titles = array_count_values(array_map(static fn (array $row): string => mb_strtolower($reader->title($row['kind'], $row['path'])), $rows));
        $result = [];
        foreach ($rows as $path => $row) {
            $title = $reader->title($row['kind'], $row['path']);
            if ($titles[mb_strtolower($title)] > 1) {
                $title = (str_contains($row['path'], '/') ? basename(dirname($row['path'])) : explode('/', $source['name'])[1]) . ' / ' . $title;
            }
            $row['title'] = $row['title'] !== '' ? $row['title'] : $title;
            $found = $existing[$path] ?? null;
            $row['existing'] = $found !== null ? $found + ['title' => (string) ($items[$found['download_id']]['title'] ?? ''), 'status' => (string) ($items[$found['download_id']]['status'] ?? '')] : null;
            $row['action'] = match (true) {
                $found === null => $row['action'] === self::SKIP ? self::SKIP : self::CREATE,
                $row['action'] === self::CONNECT => self::CONNECT,
                $row['action'] === self::FORCE && $found['force'] => self::FORCE,
                default => self::SKIP,
            };
            if ($row['access_level'] === '') {
                $row = ['access_level' => $source['settings']['access_level'], 'access_roles' => $source['settings']['access_roles'], 'access_plans' => $source['settings']['access_plans']] + $row;
            }
            $row['url'] = $links[$path];
            $row['version'] = $reader->stand();
            $row['problem'] = $reader->sha($row['kind'], $row['path']) === '' ? 'missing' : (TargetReader::linkProblem($row['url']) ?? '');
            $result[] = $row;
        }

        return $result;
    }

    /**
     * Repository prüfen, Baum und bei Bedarf das neueste Release lesen
     *
     * @param Source $source
     * @param bool $verify Repository vor dem Schreiben noch einmal prüfen (S454-04)
     * @return array{source: Source, reader: TargetReader, release: array{release: array<string, mixed>, number: string, url: string, matches: int}|null, problem: string}
     */
    private function prepare(array $source, ?GithubClient $client, bool $verify): array
    {
        $releases = TargetReader::followsReleases($source);
        $repository = $client !== null && ($verify || $releases) ? $this->service->verify($source, $client) : null;
        if ($repository !== null && $repository['name'] !== $source['name']) {
            $source['name'] = $repository['name'];
        }
        $tree = null;
        if ($source['kind'] === SourceSettings::COLLECTION) {
            ['tree' => $tree, 'commit' => $commit] = $this->service->content($source, $client);
        } else {
            $view = $source['info']['view'] ?? [];
            $commit = ['commit_sha' => (string) ($view['commit_sha'] ?? ''), 'tree_sha' => (string) ($view['tree_sha'] ?? ''), 'committed_at' => (int) ($view['committed_at'] ?? 0)];
        }
        $reader = $this->reader($source, $commit, $tree, $client, $repository);
        $release = null;
        $problem = '';
        if ($releases && $client !== null) {
            $list = $client->releases($source['name']) ?? ['releases' => [], 'size' => 0, 'complete' => false, 'oldest' => 0];
            $plan = ReleaseMapper::plan($source['name'], $source['settings'], [], [], $list, $client->latestRelease($source['name']));
            $found = $plan['adopt'][0]['release'] ?? $plan['waiting'][0]['release'] ?? null;
            $matches = $found !== null ? count(ReleaseMapper::assets($found, (string) $source['settings']['pattern'])) : 0;
            $problem = $found === null ? 'no_release' : ($plan['adopt'] === [] ? 'asset_matches' : '');
            if ($found !== null) {
                $release = ['release' => $found, 'number' => $plan['adopt'][0]['number'] ?? ReleaseMapper::number($found['tag']), 'url' => $plan['adopt'][0]['url'] ?? '', 'matches' => $matches];
            }
        }

        return ['source' => $source, 'reader' => $reader, 'release' => $release, 'problem' => $problem];
    }

    /**
     * @param Source $source
     * @param array{commit_sha: string, tree_sha: string, committed_at: int} $commit
     * @param array<string, mixed>|null $repository null = gespeicherter Stand
     */
    private function reader(array $source, array $commit, ?GithubTree $tree, ?GithubClient $client = null, ?array $repository = null): TargetReader
    {
        $info = $source['info'];
        $repository ??= ['description' => (string) ($info['description'] ?? ''), 'license' => (string) ($info['license'] ?? ''), 'topics' => array_values((array) ($info['topics'] ?? []))];

        return new TargetReader($client, $source, ['name' => $source['name'], 'repo' => explode('/', $source['name'])[1]] + $repository, $commit, $tree);
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function abandon(array $result, GithubException $e): array
    {
        $open = count($result['state']['rows']) - $result['state']['next'];
        $result['state']['next'] += $open;

        return ['processed' => $open, 'failed' => $open, 'errors' => [$e->getMessage()], 'done' => true, 'message' => $e->getMessage()] + $result;
    }

    /** @param Row $row */
    private function name(array $source, array $row): string
    {
        return $row['title'] !== '' ? $row['title'] : ($row['path'] !== '' ? $row['path'] : $source['name']);
    }

    private static function within(string $root, string $path): bool
    {
        return $root === '' || $path === $root || str_starts_with($path, $root . '/');
    }

    /** @return Row */
    private static function row(string $kind, string $path): array
    {
        return ['kind' => $kind, 'path' => $path, 'title' => '', 'slug' => '', 'action' => '', 'access_level' => '', 'access_roles' => [], 'access_plans' => []];
    }

    /** @return array{rows: array<int|string, Row>, status: string} */
    private function stored(int $sourceId): array
    {
        $plan = $_SESSION[self::SESSION][$sourceId] ?? null;

        return is_array($plan) && is_array($plan['rows'] ?? null) ? $plan : ['rows' => [], 'status' => 'draft'];
    }

    /** @param array{rows: array<int|string, Row>, status: string} $plan */
    private function store(int $sourceId, array $plan): void
    {
        $_SESSION[self::SESSION][$sourceId] = $plan;
    }
}
