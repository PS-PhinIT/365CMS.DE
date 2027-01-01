<?php
/**
 * Abgleich einer Verbindung mit GitHub (4.5.3, D45-69 bis D45-76), per Knopf oder stündlichem Cron.
 *
 * Ein Lauf überschreibt nie eine eigene Änderung, archiviert nichts nach einem fehlerhaften oder unvollständigen Abruf und löscht nie einen Download.
 * `tree_sha` und `commit_sha` der Verbindung bezeichnen den fertig verarbeiteten Stand und wechseln erst am Ende eines vollständigen Laufs; bis dahin
 * bleibt auch der alte Baum im Zwischenspeicher. Reicht die Zeit nicht, macht der nächste Lauf weiter.
 *
 * Grenzen je Lauf: 30 Sekunden, 40 Abfragen und eine Reserve von 10 ({@see GithubClient}), eine Sperre für alle Läufe und Anlagen.
 *
 * Bericht: `counts` nennt Zahlen je Art und `errors`, `details` bis zu 200 Zeilen mit `type` und je nach Art `item`, `download`, `path`, `from`, `fields`,
 * `token`, `tag`, `matches`, `text`. Arten: `new`, `seen`, `exists`, `created`, `updated`, `open`, `kept`, `moved`, `missing`, `archived`, `restored`, `back`,
 * `trashed`, `release_new`, `release_waiting`, `release_skipped`, `release_withdrawn`, `releases_short`, `lfs`, `repository`, `branch`, `error`.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 *
 * @phpstan-import-type Source from SourceRepository
 * @phpstan-import-type Item from SourceRepository
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\AuditLogger;
use CMS\Hooks;
use CMS\Logger;
use CMS\Ops\JobLock;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\ChangeSource;
use CMS\Services\CronRunnerService;
use CMS\Services\PublicUpload\UploadText;

if (!defined('ABSPATH')) {
    exit;
}

final class SourceSync
{
    public const LOCK = 'download-sources';
    public const MANUAL = 'manual';
    public const CRON = 'cron';

    public const SUCCESS = 'success';
    public const PARTIAL = 'partial';
    public const QUESTION = 'question';
    public const BUSY = 'busy';

    public const SECONDS = 30;
    public const MAX_NEW = 20;
    /** Abstand zwischen zwei Läufen, bevor ein fehlender Eintrag ins Archiv kommt */
    public const MISSING_SECONDS = 43200;
    /** Länger fehlte er: nur noch auf Wunsch zurück */
    public const RETURN_SECONDS = 2592000;
    private const MAX_DETAILS = 200;
    /** So viel Zeit braucht ein Eintrag noch zum Schreiben. */
    private const SPARE_SECONDS = 2.0;
    /** Gründe, aus denen die Verbindung auf eine Antwort wartet */
    private const QUESTIONS = ['branch_missing', 'path_missing'];
    /** Gründe, aus denen der ganze Lauf aufhört; alles andere betrifft nur einen Eintrag */
    private const STOP = ['limit', 'reserve', 'requests', 'time', 'token', 'token_unreadable', 'api_version'];

    /** Was der Betreiber ausgeschlossen hat: nicht mehr melden, endgültig gelöscht, Abgleich beendet */
    private const EXCLUDED = [SourceRepository::IGNORED, SourceRepository::REMOVED, SourceRepository::DETACHED];

    private readonly SourceRepository $sources;
    private readonly EntryWriter $writer;
    private readonly GithubTreeCache $cache;
    private readonly \Closure $client;
    private readonly \Closure $clock;

    /** @var array<string, int> */
    private array $counts = [];
    /** @var list<array<string, mixed>> */
    private array $details = [];
    private float $deadline = 0.0;

    /**
     * @param (\Closure(float): GithubClient)|null $client Abruf mit Ende des Laufs (Unixzeit)
     * @param (\Closure(): float)|null $clock Uhr für Tests
     */
    public function __construct(?SourceRepository $sources = null, ?\Closure $client = null, ?\Closure $clock = null, ?GithubTreeCache $cache = null, ?EntryWriter $writer = null)
    {
        $this->sources = $sources ?? new SourceRepository();
        $this->writer = $writer ?? new EntryWriter($this->sources);
        $this->cache = $cache ?? new GithubTreeCache();
        $this->client = $client ?? GithubClient::configured(...);
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    // ── Cron ───────────────────────────────────────────────────────────────

    /**
     * Fällige Verbindungen, die am längsten wartende zuerst. Hängt eine, kommen die anderen im nächsten Stundenlauf dran, denn ihr Lauf ist schon vermerkt.
     *
     * @return int Zahl der Läufe
     */
    public function cron(): int
    {
        if (!$this->sources->isAvailable()) {
            return 0;
        }
        $remaining = CronRunnerService::remainingSeconds();
        $end = $this->now() + min(self::SECONDS, $remaining !== null ? $remaining - 5 : self::SECONDS);
        $runs = 0;
        foreach ($this->sources->due($this->time()) as $id) {
            if ($end - $this->now() < 5) {
                break;
            }
            $result = ChangeSource::during(ChangeSource::SYSTEM, fn (): array => $this->run($id, self::CRON, 0, [], $end));
            if ($result['result'] === self::BUSY) {
                break;
            }
            $runs++;
            // An der gemeinsamen Grenze scheitert jede weitere Verbindung genauso.
            if (in_array($result['result'], ['limit', 'reserve', 'token_unreadable', 'token'], true)) {
                break;
            }
        }

        return $runs;
    }

    /** Alte Bäume entfernen, täglich. */
    public function prune(): int
    {
        return $this->cache->prune();
    }

    // ── Lauf ───────────────────────────────────────────────────────────────

    /**
     * Gleicht eine Verbindung ab. Fehler beim Abruf stehen im Ergebnis, nicht in einer Ausnahme.
     *
     * @param array<int, string> $accept Zuordnung => Kennung (`token`) einer gemeldeten Änderung, die der Betreiber übernimmt
     * @param float|null $deadline Ende (Unixzeit), null = 30 Sekunden
     * @return array{result: string, message: string, run_id: int, counts: array<string, int>, details: list<array<string, mixed>>, requests: int} `result`: `success`, `partial` (Rest im nächsten Lauf), `question` (wartet auf Antwort), `busy` oder der Grund einer GithubException
     * @throws SourceException `not_found`, `paused`
     */
    public function run(int $sourceId, string $mode = self::MANUAL, int $userId = 0, array $accept = [], ?float $deadline = null): array
    {
        $lock = JobLock::acquire(self::LOCK, ttlSeconds: 600, source: $mode);
        if ($lock === null) {
            return self::busy();
        }
        try {
            $source = $this->sources->find($sourceId) ?? throw new SourceException('not_found');
            if ($source['status'] === 'paused') {
                throw new SourceException('paused');
            }
            $this->counts = [];
            $this->details = [];
            $this->deadline = $deadline ?? $this->now() + self::SECONDS;

            return $this->execute($source, $mode, $userId, $accept);
        } finally {
            $lock->release();
        }
    }

    /** @return array{result: string, message: string, run_id: int, counts: array<string, int>, details: list<array<string, mixed>>, requests: int} */
    private static function busy(): array
    {
        return ['result' => self::BUSY, 'message' => (new SourceException('busy'))->getMessage(), 'run_id' => 0, 'counts' => [], 'details' => [], 'requests' => 0];
    }

    /**
     * @param Source $source
     * @param array<int, string> $accept
     * @return array{result: string, message: string, run_id: int, counts: array<string, int>, details: list<array<string, mixed>>, requests: int}
     */
    private function execute(array $source, string $mode, int $userId, array $accept): array
    {
        $started = $this->time();
        $runId = $this->sources->insertRun(['source_id' => $source['id'], 'mode' => $mode, 'user_id' => $userId > 0 ? $userId : null, 'started_at' => $started]);
        // Vor der ersten Abfrage: Hängt diese Verbindung, ist beim nächsten Mal eine andere zuerst dran.
        $this->sources->updateSource($source['id'], ['last_run_at' => $started]);

        $client = null;
        $commit = '';
        $message = '';
        $retryAt = 0;
        $error = null;
        try {
            $client = ($this->client)($this->deadline);
            [$result, $message, $commit] = $this->process($source, $client, $userId, $accept);
        } catch (GithubException $e) {
            $error = $e;
            $result = match (true) {
                in_array($e->reason, self::QUESTIONS, true) => self::QUESTION,
                in_array($e->reason, ['time', 'requests'], true) => self::PARTIAL,
                default => $e->reason,
            };
            $message = $e->getMessage();
            $retryAt = $e->retryAt;
        } catch (SourceException $e) {
            $error = $e;
            $result = $e->reason;
            $message = $e->getMessage();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('downloads')->error('Abgleich mit GitHub fehlgeschlagen.', ['source' => $source['id'], 'exception' => $e::class, 'message' => $e->getMessage()]);
            $error = $e;
            $result = 'internal';
            $message = (new SourceException('internal'))->getMessage();
        }

        $this->finish($source, $result, $message, $error, $retryAt);
        $report = ['result' => $result, 'message' => $message, 'run_id' => $runId, 'counts' => $this->counts, 'details' => $this->details, 'requests' => $client?->requests() ?? 0];
        $this->sources->finishRun($runId, ['result' => $result, 'commit_sha' => $commit, 'requests' => $report['requests'], 'finished_at' => $this->time()], $this->counts, $this->details);
        AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, 'downloads.source.sync', 'Downloads mit GitHub abgeglichen', 'download_source', $source['id'], ['result' => $result, 'mode' => $mode, 'counts' => $this->counts, 'user_id' => $userId]);
        Hooks::doAction('cms_download_source_synced', $source['id'], $report);

        return $report;
    }

    /** Status, nächster Lauf und Alarme nach dem Lauf */
    private function finish(array $source, string $result, string $message, ?\Throwable $error, int $retryAt): void
    {
        $now = (int) $this->now();
        $automatic = $source['sync_interval'] !== 'off';
        if ($error === null || $result === self::PARTIAL) {
            // Ein unfertiger Lauf beantwortet keine offene Frage.
            [$status, $open] = match (true) {
                $result === self::QUESTION => ['question', 'missing'],
                $result === self::PARTIAL && $source['status'] === 'question' => ['question', $source['status_reason']],
                default => ['active', ''],
            };
            $this->sources->finishSource($source['id'], $status, $open, [
                'error_count' => 0, 'next_run_at' => $automatic ? SourceRepository::now($result === self::PARTIAL ? $now : self::next($source['sync_interval'], $now)) : null,
            ] + ($result === self::PARTIAL ? [] : ['last_success_at' => $this->time()]));
            if ($result === self::QUESTION) {
                SourceAlerts::clear($source['id'], true);
                SourceAlerts::question($source['id'], $source['name'], $message);
            } elseif ($result === self::SUCCESS) {
                SourceAlerts::clear($source['id'], true);
            }

            return;
        }

        $reason = $error instanceof GithubException || $error instanceof SourceException ? $error->reason : 'internal';
        if (in_array($reason, ['not_found', 'not_public', 'foreign'], true)) {
            // S454-04: Was nicht mehr öffentlich ist, zeigt auch die Verwaltung nicht mehr.
            $this->cache->delete($source['id']);
        }
        if (in_array($reason, ['limit', 'reserve'], true)) {
            $this->sources->updateSource($source['id'], ['next_run_at' => $automatic ? SourceRepository::now(max($now + 60, $retryAt)) : null]);

            return;
        }
        $errors = $source['error_count'] + 1;
        $temporary = $error instanceof GithubException && $error->isTemporary();
        $status = $result === self::QUESTION ? 'question' : ($temporary ? $source['status'] : 'error');
        $this->sources->finishSource($source['id'], $status, substr($temporary && $status === $source['status'] ? $source['status_reason'] : $reason, 0, 60), [
            'error_count' => $errors, 'next_run_at' => $automatic ? SourceRepository::now($now + 3600 * min(24, 2 ** min(5, $errors - 1))) : null,
        ]);
        if ($result === self::QUESTION) {
            SourceAlerts::question($source['id'], $source['name'], $message);
        } elseif (in_array($reason, ['token', 'token_unreadable'], true)) {
            SourceAlerts::token($message);
        } elseif ($errors >= 3) {
            SourceAlerts::unreachable($source['id'], $source['name'], $message);
        }
    }

    /** Zeitpunkt des nächsten Laufs; etwas früher, damit ein stündlicher Cron nicht jedes Mal eine Stunde verliert. */
    public static function next(string $interval, int $now): int
    {
        return $now + ($interval === 'weekly' ? 7 : 1) * 86400 - 1800;
    }

    // ── Verarbeitung ───────────────────────────────────────────────────────

    /**
     * @param Source $source
     * @param array<int, string> $accept
     * @return array{0: string, 1: string, 2: string} Ergebnis, Meldung, Commit
     */
    private function process(array $source, GithubClient $client, int $userId, array $accept): array
    {
        $info = $source['info'];
        $repository = $client->repository($source['name'], $source['repo_id']);
        if ($repository['name'] !== $source['name']) {
            $this->note('repository', ['from' => $source['name'], 'text' => $repository['name']]);
            $this->sources->updateSource($source['id'], ['owner' => $repository['owner'], 'repo' => $repository['repo']]);
            $source['name'] = $repository['name'];
        }

        $branchName = $source['follow_default'] ? $repository['default_branch'] : $source['branch'];
        $switched = $branchName !== $source['branch'];
        $view = is_array($info['view'] ?? null) && GithubClient::isSha($info['view']['tree_sha'] ?? null) ? $info['view'] : null;
        $branch = $client->branch($source['name'], $branchName, $view === null || ($view['branch'] ?? '') !== $branchName ? '' : (string) ($info['branch_etag'] ?? ''));
        $commit = $branch ?? $view;
        if ($commit === null) {
            throw new GithubException('invalid_response');
        }
        if ($switched) {
            $this->note('branch', ['from' => $source['branch'], 'text' => $branchName]);
            $hash = SourceRepository::targetHash($source['repo_id'], $branchName, $source['kind'], $source['sub_path']);
            if ($this->sources->findByTarget($source['category_id'], $hash, $source['id']) !== null) {
                throw new SourceException('duplicate');
            }
            // Beides gemeinsam, sonst kennt die Verbindung nach einem Abbruch ihre eigenen Einträge nicht mehr.
            Transaction::run($this->sources->db(), function () use ($source, $branchName, $hash): void {
                $this->sources->rebranch($source['id'], $source['repo_id'], $branchName);
                $this->sources->updateSource($source['id'], ['ref_name' => $branchName, 'target_hash' => $hash, 'tree_sha' => '', 'commit_sha' => '']);
            });
            $source = ['branch' => $branchName, 'tree_sha' => ''] + $source;
        }

        $this->sources->settleDeleted();
        $items = $this->sources->items($source['id']);
        $this->publishPending($source, $items);

        $previous = null;
        $tree = null;
        $fresh = false;
        if ($source['kind'] === SourceSettings::COLLECTION) {
            $scope = self::scope($source['sub_path'], $items);
            $tree = $this->cache->load($source['id'], $source['repo_id'], $commit['tree_sha']);
            if ($tree === null || !self::covers($tree->subPath, $scope)) {
                $tree = null;
                $previous = $view !== null ? $this->cache->load($source['id'], $source['repo_id'], $view['tree_sha']) : null;
                try {
                    $tree = $client->tree($source['name'], $commit['tree_sha'], $scope);
                } catch (GithubException $e) {
                    if ($e->reason !== 'tree_incomplete' || $scope === $source['sub_path']) {
                        throw $e;
                    }
                    // Einträge außerhalb des Unterordners lassen sich dann nicht prüfen und bleiben, wie sie sind.
                    $tree = $client->tree($source['name'], $commit['tree_sha'], $source['sub_path']);
                }
                $fresh = true;
            }
            if (!$tree->hasFolder($source['sub_path'])) {
                throw new GithubException('path_missing');
            }
        } elseif (($view['tree_sha'] ?? '') !== $commit['tree_sha'] || $this->cache->load($source['id'], $source['repo_id'], $commit['tree_sha']) === null) {
            // Beim Projekt dient der Baum nur den Vorschlägen für Bilder.
            try {
                $tree = $client->tree($source['name'], $commit['tree_sha']);
                $fresh = true;
            } catch (GithubException) {
                $this->cache->delete($source['id']);
            }
        }

        $reader = new TargetReader($client, $source, $repository, $commit, $tree);
        $changes = ['info' => ['description' => $repository['description'], 'license' => $repository['license'], 'license_name' => $repository['license_name'], 'topics' => $repository['topics'],
            'archived' => $repository['archived'], 'default_branch' => $repository['default_branch'], 'branch_etag' => $branch['etag'] ?? (string) ($info['branch_etag'] ?? ''),
            'releases_etag' => (string) ($info['releases_etag'] ?? ''), 'latest_release' => (string) ($info['latest_release'] ?? ''), 'view' => ['branch' => $branchName, 'commit_sha' => $commit['commit_sha'], 'tree_sha' => $commit['tree_sha'], 'committed_at' => $commit['committed_at']]]];

        $question = '';
        if ($source['kind'] === SourceSettings::PROJECT) {
            [$complete, $changes['info']['releases_etag'], $changes['info']['latest_release']] = $this->project($source, $items, $client, $reader, $userId, $accept);
        } else {
            [$complete, $question] = $this->collection($source, $items, $client, $reader, $tree, $previous, $userId, $accept);
        }
        if (!$complete) {
            return [self::PARTIAL, (new GithubException('time'))->getMessage(), $commit['commit_sha']];
        }

        if ($fresh && $tree !== null) {
            $this->cache->save($source['id'], $source['repo_id'], $tree);
        }
        $this->sources->updateSource($source['id'], $changes + ['tree_sha' => $commit['tree_sha'], 'commit_sha' => $commit['commit_sha'], 'commit_date' => SourceRepository::now($commit['committed_at'])]);

        return [$question !== '' ? self::QUESTION : self::SUCCESS, $question, $commit['commit_sha']];
    }

    /**
     * @param Source $source
     * @param list<Item> $items
     * @param array<int, string> $accept
     * @return array{0: bool, 1: string, 2: string} fertig, ETag der Releases, Prüfsumme des neuesten Release
     */
    private function project(array $source, array $items, GithubClient $client, TargetReader $reader, int $userId, array $accept): array
    {
        $etag = (string) ($source['info']['releases_etag'] ?? '');
        $known = (string) ($source['info']['latest_release'] ?? '');
        $sum = static fn (?array $release): string => hash('sha256', (string) json_encode($release, JSON_INVALID_UTF8_SUBSTITUTE));
        foreach ($items as $item) {
            if ($item['download_id'] === null || $item['state'] !== SourceRepository::LINKED) {
                continue;
            }
            if (!TargetReader::followsReleases($source)) {
                return [$this->entry($source, $item, $reader, $userId, $accept), '', ''];
            }
            $basis = $reader->basis($item['kind'], $item['path']);
            $settled = ($item['written']['basis'] ?? '') === $basis;
            $waiting = array_filter($this->sources->releases($item['id']), static fn (array $release): bool => $release['state'] === ReleaseMapper::WAITING) !== [];
            $list = $client->releases($source['name'], $settled && !$waiting ? $etag : '');
            $latest = null;
            if ($list === null) {
                // Die Liste sagt nicht, welches Release das neueste ist. Mit Vorabversionen zählt ohnehin das Datum.
                if ($source['settings']['prereleases'] === true || $sum($latest = $client->latestRelease($source['name'])) === $known) {
                    return [true, $etag, $known];
                }
                $list = $client->releases($source['name']) ?? throw new GithubException('invalid_response');
            } else {
                $latest = $client->latestRelease($source['name']);
            }
            if ($list['size'] !== 30) {
                $this->note('releases_short', ['text' => (string) $list['size']]);
            }
            $releases = ['name' => $source['name'], 'settings' => $source['settings'], 'list' => $list, 'latest' => $latest];
            $result = $this->write($source, $item, $reader, $releases, $userId, $accept);

            return in_array($result, [EntryWriter::UPDATED, EntryWriter::SAME], true) ? [true, $list['etag'], $sum($latest)] : [true, '', ''];
        }

        return [true, $etag, $known];
    }

    /**
     * @param Source $source
     * @param list<Item> $items
     * @param array<int, string> $accept
     * @return array{0: bool, 1: string} fertig, offene Frage
     */
    private function collection(array $source, array $items, GithubClient $client, TargetReader $reader, GithubTree $tree, ?GithubTree $previous, int $userId, array $accept): array
    {
        // Ohne verarbeiteten Stand (Branch, Unterordner oder Endungen gewechselt) gilt alles Unbekannte als Bestand.
        $baseline = $source['tree_sha'] === '';
        $byHash = array_column($items, null, 'target_hash');
        $active = [];
        $missing = [];
        $excluded = [];
        foreach ($items as $item) {
            if (in_array($item['state'], self::EXCLUDED, true) && self::inside($tree->subPath, $item['path'])) {
                $gone = $reader->sha($item['kind'], $item['path']) === '';
                if ($gone && $item['missing_since'] === '') {
                    $excluded[$item['id']] = $item;
                } elseif (!$gone && $item['missing_since'] !== '') {
                    $this->sources->updateItem($item['id'], ['missing_since' => null]);
                }
                continue;
            }
            if ($item['download_id'] === null || !in_array($item['state'], [SourceRepository::LINKED, SourceRepository::ARCHIVED], true) || !self::inside($tree->subPath, $item['path'])) {
                continue;
            }
            $active[$item['id']] = $item;
            if ($reader->sha($item['kind'], $item['path']) === '') {
                $missing[$item['id']] = $item;
            }
        }
        $status = $this->sources->statuses(array_values(array_column($active, 'download_id')));

        // 1. Umbenannt: gleiche Art, gleicher Inhalt, auf beiden Seiten genau ein Treffer
        foreach ($missing + $excluded !== [] ? $this->moves($source, $missing, $excluded, $byHash, $tree, $previous) : [] as $itemId => $path) {
            $item = $missing[$itemId] ?? $excluded[$itemId];
            $hash = SourceRepository::targetHash($source['repo_id'], $source['branch'], $item['kind'], $path);
            if (isset($byHash[$hash])) {
                $this->sources->deleteItems([$byHash[$hash]['id']]);
            }
            // Was du ausgeschlossen hast, bleibt es unter dem neuen Namen. Ein beendeter Abgleich behält seinen letzten Stand.
            $this->sources->updateItem($itemId, ['path' => $path, 'target_hash' => $hash, 'missing_since' => null] + ($item['download_id'] === null ? ['object_sha' => $reader->sha($item['kind'], $path)] : []));
            $this->note('moved', ['item' => $itemId, 'download' => $item['download_id'], 'path' => $path, 'from' => $item['path']]);
            $moved = ['path' => $path, 'target_hash' => $hash, 'missing_since' => ''] + $item;
            if (isset($missing[$itemId])) {
                $active[$itemId] = $moved;
            }
            unset($byHash[$item['target_hash']], $missing[$itemId], $excluded[$itemId]);
            $byHash[$hash] = $moved;
        }

        // 2. Vorhandene Einträge
        foreach ($active as $id => $item) {
            if (isset($missing[$id])) {
                continue;
            }
            if (!$this->hasTime()) {
                return [false, ''];
            }
            $state = $status[$item['download_id']] ?? '';
            if ($state === 'trash') {
                $this->note('trashed', $this->ref($item));
                continue;
            }
            if ($item['state'] === SourceRepository::ARCHIVED && !$this->returned($item, $state, $reader, $userId)) {
                continue;
            }
            if ($item['missing_since'] !== '' && $item['state'] === SourceRepository::LINKED) {
                $this->sources->updateItem($id, ['missing_since' => null] + (isset($item['written']['keep']) ? ['written' => array_diff_key($item['written'], ['keep' => 1])] : []));
            }
            if (!$this->entry($source, $this->sources->item($id) ?? $item, $reader, $userId, $accept)) {
                return [false, ''];
            }
        }

        // 3. Neue Ordner und Dateien
        // Ein gerade verschwundener Ausschluss kann umbenannt und geändert sein: Neues dieser Art wird in diesem Lauf nur gemeldet.
        $lacking = array_fill_keys(array_column($excluded, 'kind'), true);
        foreach ($missing as $id => $item) {
            if (($status[$item['download_id']] ?? '') !== 'trash' && $item['state'] === SourceRepository::LINKED) {
                $lacking[$item['kind']] = true;
            }
        }
        if (!$this->discover($source, $byHash, $reader, $tree, $baseline, $lacking)) {
            return [false, ''];
        }
        foreach ($excluded as $id => $item) {
            $this->sources->updateItem($id, ['missing_since' => $this->time()]);
        }

        // 4. Was es bei GitHub nicht mehr gibt
        return [true, $this->retire($active, $missing, $status, $userId)];
    }

    /**
     * Ein vorhandenes Ziel prüfen und übernehmen
     *
     * @param Source $source
     * @param Item $item
     * @param array<int, string> $accept
     * @return bool false = die Zeit reicht nicht mehr
     */
    private function entry(array $source, array $item, TargetReader $reader, int $userId, array $accept): bool
    {
        $written = $item['written'];
        $basis = $reader->basis($item['kind'], $item['path']);
        if (($written['basis'] ?? '') === $basis) {
            return true;
        }
        $accepted = (string) ($accept[$item['id']] ?? '');
        if (($written['open']['basis'] ?? '') === $basis && $accepted === '') {
            $this->note('open', $this->ref($item) + ['fields' => $written['open']['fields'] ?? [], 'token' => (string) ($written['open']['token'] ?? '')]);

            return true;
        }
        if (!$this->hasTime()) {
            return false;
        }
        $this->write($source, $item, $reader, null, $userId, $accept);

        return true;
    }

    /**
     * @param Source $source
     * @param Item $item
     * @param array<string, mixed>|null $releases
     * @param array<int, string> $accept
     */
    private function write(array $source, array $item, TargetReader $reader, ?array $releases, int $userId, array $accept): string
    {
        $written = $item['written'];
        $kind = $item['kind'];
        $path = $item['path'];
        $sha = $reader->sha($kind, $path);
        $basis = $reader->basis($kind, $path);
        $license = (string) ($source['info']['license'] ?? '');
        $result = EntryWriter::SKIPPED;
        try {
            $fields = ['license' => $reader->license(), 'tags' => $reader->topicSlugs()];
            $readme = $reader->readme($kind, $path)['sha'] ?? '';
            // Die README kostet einen Abruf; nötig nur bei neuem Inhalt, neuer Lizenz oder auf Wunsch.
            if (TargetReader::hasSummary($kind) && ($kind === TargetReader::REPOSITORY || $readme !== $item['readme_sha'] || $license !== $reader->license() || !empty($written['adopt']) || isset($written['open']))) {
                try {
                    $fields['summary'] = $reader->summary($kind, $path);
                } catch (GithubException $e) {
                    if (in_array($e->reason, self::STOP, true)) {
                        throw $e;
                    }
                    // Der nächste Lauf holt sie nach.
                    $basis = $e->isTemporary() ? '' : $basis;
                    $readme = $item['readme_sha'];
                    $this->note('error', $this->ref($item) + ['text' => $e->getMessage()]);
                }
            }
            $version = null;
            $stand = '';
            if ($releases === null) {
                $link = $reader->checkedLink($kind, $path);
                if ($link['lfs']) {
                    $this->note('lfs', $this->ref($item));
                }
                TargetReader::assertLink($link['url']);
                $version = ['external_url' => $link['url']];
                if ($sha !== $item['object_sha']) {
                    $stand = $reader->stand();
                    $version['stand'] = $stand;
                }
            }
            $done = $this->writer->sync((int) $item['download_id'], [
                'fields' => $fields, 'tags' => $reader->topics(), 'version' => $version, 'releases' => $releases, 'stand' => $stand, 'basis' => $basis,
                'row' => ['object_sha' => $sha, 'readme_sha' => $readme, 'repo_name' => $source['name']],
            ], $source['settings']['updates'] === SourceSettings::UPDATES_REPORT, (string) ($accept[$item['id']] ?? ''), $userId);
            $result = $done['result'];
            if ($result === EntryWriter::UPDATED || $result === EntryWriter::OPEN) {
                $this->note($result, $this->ref($item) + ['fields' => $done['changed']] + ($result === EntryWriter::OPEN ? ['token' => $done['token']] : []));
            } elseif ($result === EntryWriter::SKIPPED) {
                $this->note('trashed', $this->ref($item));
            }
            if ($done['kept'] !== []) {
                $this->note('kept', $this->ref($item) + ['fields' => $done['kept']]);
            }
            foreach ($done['releases'] as $release) {
                $this->note($release['type'], $this->ref($item) + array_diff_key($release, ['type' => 1]));
            }
        } catch (GithubException $e) {
            if (in_array($e->reason, self::STOP, true)) {
                throw $e;
            }
            $this->note('error', $this->ref($item) + ['text' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->failed($e, $this->ref($item));
        }

        return $result;
    }

    /**
     * Ein archivierter Eintrag ist wieder da. Von selbst kommt nur gleicher Inhalt binnen 30 Tagen zurück.
     *
     * @param Item $item
     * @return bool jetzt wieder verbunden
     */
    private function returned(array $item, string $status, TargetReader $reader, int $userId): bool
    {
        $downloadId = (int) $item['download_id'];
        if ($status !== 'archived') {
            return $this->writer->restore($downloadId, null, true, $userId);
        }
        $sha = $reader->sha($item['kind'], $item['path']);
        $same = in_array($sha, [$item['object_sha'], $item['written']['open']['sha'] ?? ''], true);
        if ($same && $this->now() - (int) strtotime($item['missing_since']) <= self::RETURN_SECONDS) {
            $restored = $this->writer->restore($downloadId, null, true, $userId);
            if ($restored) {
                $this->note('restored', $this->ref($item));
            }

            return $restored;
        }
        if (($item['written']['back'] ?? '') !== $sha) {
            $this->sources->updateItem($item['id'], ['written' => ['back' => $sha] + $item['written']]);
        }
        $this->note('back', $this->ref($item));

        return false;
    }

    /**
     * @param Source $source
     * @param array<int, Item> $missing
     * @param array<int, Item> $excluded Ausschlüsse, die gerade verschwunden sind
     * @param array<string, Item> $byHash
     * @return array<int, string> Zuordnung => neuer Pfad
     */
    private function moves(array $source, array $missing, array $excluded, array $byHash, GithubTree $tree, ?GithubTree $previous): array
    {
        $lost = [];
        foreach ($missing as $item) {
            $lost[$item['kind'] . ' ' . ($item['written']['open']['sha'] ?? $item['object_sha'])][] = $item['id'];
        }
        foreach ($excluded as $item) {
            // Den Inhalt eines Ausschlusses schreibt kein Lauf fort; der alte Baum kennt ihn.
            $before = $previous?->entry($item['path']);
            $lost[$item['kind'] . ' ' . ($before !== null && $before['kind'] === $item['kind'] ? $before['sha'] : $item['object_sha'])][] = $item['id'];
        }
        $found = [];
        $direct = $previous === null ? array_flip(array_column($tree->children($source['sub_path']), 'path')) : [];
        foreach ($tree->raw() as $path => [$kind, , $sha]) {
            $path = (string) $path;
            if (!isset($lost[$kind . ' ' . $sha]) || !SourceRepository::fits($path) || ($previous !== null ? $previous->entry($path) !== null : !isset($direct[$path]))) {
                continue;
            }
            $known = $byHash[SourceRepository::targetHash($source['repo_id'], $source['branch'], $kind, $path)] ?? null;
            // Mit dem alten Baum ist das Ziel sicher neu. Ohne ihn zählt nur, was die Verbindung noch nicht kennt.
            if ($known !== null && ($known['download_id'] !== null || in_array($known['state'], self::EXCLUDED, true) || $previous === null)) {
                continue;
            }
            $found[$kind . ' ' . $sha][] = $path;
        }
        $moves = [];
        foreach ($found as $key => $paths) {
            if (count($paths) === 1 && count($lost[$key]) === 1) {
                $moves[$lost[$key][0]] = $paths[0];
            }
        }

        return $moves;
    }

    /**
     * Neue Ziele direkt unter dem verbundenen Ordner melden oder anlegen
     *
     * @param Source $source
     * @param array<string, Item> $byHash
     * @param array<string, bool> $lacking Arten, von denen gerade ein Eintrag fehlt
     * @return bool false = die Zeit reicht nicht mehr
     */
    private function discover(array $source, array $byHash, TargetReader $reader, GithubTree $tree, bool $baseline, array $lacking): bool
    {
        $unknown = [];
        foreach (SourceService::offered($tree, $source['sub_path'], $source['settings']) as $entry) {
            $hash = SourceRepository::targetHash($source['repo_id'], $source['branch'], $entry['kind'], $entry['path']);
            if (!isset($byHash[$hash])) {
                $unknown[$hash] = $entry;
            }
        }

        $mode = $source['settings']['new_entries'];
        $publisher = $mode === SourceSettings::NEW_PUBLISH && $this->mayPublish($source['publish_confirmed_by']) ? (int) $source['publish_confirmed_by'] : 0;
        $elsewhere = $this->sources->itemsByTargets(array_keys($unknown), $source['id']);
        $links = $this->sources->downloadsByUrl(array_map(static fn (array $entry): string => $reader->link($entry['kind'], $entry['path']), array_values($unknown)));
        $created = 0;
        $waiting = 0;
        $record = [SourceRepository::SEEN => [], SourceRepository::FRESH => []];
        foreach ($unknown as $hash => $entry) {
            $detail = ['path' => $entry['path'], 'kind' => $entry['kind']];
            $exists = $elsewhere[$hash]['download_id'] ?? $links[$reader->link($entry['kind'], $entry['path'])]['download_id'] ?? 0;
            if ($baseline) {
                $record[SourceRepository::SEEN][] = $entry;
                $this->note('seen', $detail);
            } elseif ($exists > 0) {
                $record[SourceRepository::FRESH][] = $entry;
                $this->note('exists', $detail + ['download' => $exists]);
            } elseif ($mode === SourceSettings::NEW_REPORT || isset($lacking[$entry['kind']])) {
                $record[SourceRepository::FRESH][] = $entry;
                $this->note('new', $detail);
            } elseif ($created >= self::MAX_NEW) {
                // Der Rest bleibt unbekannt und kommt im nächsten Lauf dran.
                $waiting++;
            } else {
                if (!$this->hasTime()) {
                    $this->record($source, $record);

                    return false;
                }
                try {
                    $done = $this->writer->create($source, $reader->describe($entry['kind'], $entry['path']), $source['created_by'] ?? 0, $publisher > 0, true);
                    $created++;
                    if ($publisher > 0) {
                        $this->writer->publish($done['id'], $publisher);
                    }
                    $this->note('created', $detail + ['item' => $done['item_id'], 'download' => $done['id'], 'text' => $publisher > 0 ? 'published' : 'draft']);
                } catch (GithubException $e) {
                    if (in_array($e->reason, self::STOP, true)) {
                        $this->record($source, $record);
                        throw $e;
                    }
                    if (!$e->isTemporary()) {
                        $record[SourceRepository::FRESH][] = $entry;
                    }
                    $this->note('error', $detail + ['text' => $e->getMessage()]);
                } catch (\Throwable $e) {
                    $record[SourceRepository::FRESH][] = $entry;
                    $this->failed($e, $detail);
                }
            }
        }
        $this->record($source, $record);
        if ($waiting > 0) {
            $this->counts['waiting'] = $waiting;
        }

        // Verschwundene Ziele ohne Eintrag vergessen; tauchen sie wieder auf, sind sie neu.
        $this->sources->deleteItems(array_values(array_map(static fn (array $item): int => $item['id'], array_filter($byHash, static fn (array $item): bool => $item['download_id'] === null
            && in_array($item['state'], [SourceRepository::SEEN, SourceRepository::FRESH], true) && $reader->sha($item['kind'], $item['path']) === '' && self::inside($tree->subPath, $item['path'])))));

        return true;
    }

    /**
     * @param Source $source
     * @param array<string, list<array{kind: string, path: string, sha: string}>> $record
     */
    private function record(array $source, array $record): void
    {
        foreach ($record as $state => $targets) {
            $this->sources->insertTargets($source['id'], $source['repo_id'], $source['name'], $source['branch'], $targets, $state);
        }
    }

    /**
     * Fehlende Einträge vermerken und nach zwei vollständigen Läufen archivieren
     *
     * @param array<int, Item> $active
     * @param array<int, Item> $missing
     * @param array<int, string> $status
     * @return string Frage an den Betreiber oder leer
     */
    private function retire(array $active, array $missing, array $status, int $userId): string
    {
        $counts = static fn (array $item): bool => $item['state'] === SourceRepository::LINKED && ($status[$item['download_id']] ?? 'trash') !== 'trash';
        $total = count(array_filter($active, $counts));
        $lost = [];
        foreach ($missing as $id => $item) {
            if ($item['state'] === SourceRepository::ARCHIVED && ($status[$item['download_id']] ?? '') !== 'archived') {
                // Der Betreiber hat ihn wieder veröffentlicht. Seine Wahl gilt, bis das Ziel zurück ist.
                $this->writer->restore((int) $item['download_id'], null, false, $userId);
            } elseif ($counts($item) && empty($item['written']['keep'])) {
                $lost[$id] = $item;
            }
        }
        $question = count($lost) >= 5 && count($lost) > $total * 0.2 || count($lost) >= 2 && count($lost) === $total;
        foreach ($lost as $id => $item) {
            if ($item['missing_since'] === '') {
                $this->sources->updateItem($id, ['missing_since' => $this->time()]);
                $this->note('missing', $this->ref($item));
            } elseif ($question || $this->now() - (int) strtotime($item['missing_since']) < self::MISSING_SECONDS) {
                $this->note('missing', $this->ref($item));
            } elseif ($this->writer->archive((int) $item['download_id'], $userId)) {
                $this->note('archived', $this->ref($item));
            }
        }

        return $question ? UploadText::t('downloads.source.question.missing', null, ['{count}' => (string) count($lost)]) : '';
    }

    /**
     * Ein Abbruch zwischen Anlegen und Veröffentlichen hinterlässt einen Entwurf; hier geht es weiter.
     *
     * @param Source $source
     * @param list<Item> $items
     */
    private function publishPending(array $source, array $items): void
    {
        foreach ($items as $item) {
            $account = (int) ($item['written']['publish'] ?? 0);
            if ($account > 0 && $item['download_id'] !== null && $item['state'] === SourceRepository::LINKED) {
                try {
                    $this->writer->publish($item['download_id'], $account, $this->mayPublish($account), true);
                } catch (\Throwable $e) {
                    $this->failed($e, $this->ref($item));
                }
            }
        }
    }

    // ── Hilfen ─────────────────────────────────────────────────────────────

    /** S454-09: Nur ein aktives Konto mit dem Recht `manage_downloads` lässt Neues von selbst erscheinen. */
    public function mayPublish(?int $userId): bool
    {
        $user = $userId !== null && $userId > 0 ? $this->sources->db()->get_row('SELECT role, status FROM ' . $this->sources->db()->getPrefix() . 'users WHERE id = ?', [$userId]) : null;

        return $user !== null && (string) $user->status === 'active' && ApprovalStages::roleCan((string) $user->role, 'manage_downloads');
    }

    /**
     * Kleinster gemeinsamer Ordner von Verbindung und Einträgen, damit Einträge nach einem Wechsel des Unterordners weiter abgeglichen werden
     *
     * @param list<Item> $items
     */
    private static function scope(string $subPath, array $items): string
    {
        foreach ($items as $item) {
            if ($item['download_id'] !== null && in_array($item['state'], [SourceRepository::LINKED, SourceRepository::ARCHIVED], true)) {
                while (!self::inside($subPath, $item['path'])) {
                    $subPath = str_contains($subPath, '/') ? dirname($subPath) : '';
                }
            }
        }

        return $subPath;
    }

    /** Liegt `$path` im Ordner `$folder`, oder ist er es selbst? */
    private static function covers(string $folder, string $path): bool
    {
        return $folder === '' || $path === $folder || str_starts_with($path, $folder . '/');
    }

    /** Liegt `$path` unter dem Ordner `$folder`? */
    private static function inside(string $folder, string $path): bool
    {
        return $path !== $folder && self::covers($folder, $path);
    }

    /** @param array<string, mixed> $detail */
    private function note(string $type, array $detail): void
    {
        $key = $type === 'error' ? 'errors' : $type;
        $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
        if (count($this->details) < self::MAX_DETAILS) {
            $this->details[] = ['type' => $type] + $detail;
        }
    }

    /** @param array<string, mixed> $detail */
    private function failed(\Throwable $e, array $detail): void
    {
        $known = $e instanceof SourceException;
        if (!$known) {
            Logger::instance()->withChannel('downloads')->error('Ein Eintrag ließ sich nicht abgleichen.', $detail + ['exception' => $e::class, 'message' => $e->getMessage()]);
        }
        $this->note('error', $detail + ['text' => $known ? $e->getMessage() : (new SourceException('internal'))->getMessage()]);
    }

    /**
     * @param Item $item
     * @return array{item: int, download: int|null, path: string}
     */
    private function ref(array $item): array
    {
        return ['item' => $item['id'], 'download' => $item['download_id'], 'path' => $item['path']];
    }

    private function hasTime(): bool
    {
        return $this->deadline - $this->now() > self::SPARE_SECONDS;
    }

    private function now(): float
    {
        return ($this->clock)();
    }

    private function time(): string
    {
        return SourceRepository::now((int) $this->now());
    }
}
