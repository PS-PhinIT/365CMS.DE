<?php
/**
 * Verbindungen zwischen Download-Kategorien und GitHub (4.5.3): prüfen, anlegen, ändern, anhalten, löschen.
 *
 * Die Dienste prüfen keine Rechte und kein CSRF-Token; das ist Aufgabe der Verwaltung (`manage_downloads`). Fehler kommen als
 * {@see SourceException} oder {@see GithubException}; beide nennen in getMessage() den Text für die Oberfläche.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 *
 * @phpstan-import-type Source from SourceRepository
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\AuditLogger;
use CMS\Hooks;
use CMS\Logger;
use CMS\Ops\JobLock;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Downloads\DownloadRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class SourceService
{
    /** Zeit für die Abfragen einer Aktion in der Verwaltung */
    private const SECONDS = 25;

    private readonly SourceRepository $sources;
    private readonly GithubTreeCache $cache;
    private readonly \Closure $client;

    /** @param (\Closure(float): GithubClient)|null $client Abruf mit Ende (Unixzeit), für Tests */
    public function __construct(?SourceRepository $sources = null, ?\Closure $client = null, ?GithubTreeCache $cache = null)
    {
        $this->sources = $sources ?? new SourceRepository();
        $this->client = $client ?? GithubClient::configured(...);
        $this->cache = $cache ?? new GithubTreeCache();
    }

    public function repository(): SourceRepository
    {
        return $this->sources;
    }

    // ── Prüfen ─────────────────────────────────────────────────────────────

    /**
     * Adresse auflösen, ohne etwas zu speichern.
     *
     * @return array{repository: array<string, mixed>, branch: string, follow_default: bool, folder: string, file: string}
     * @throws GithubException
     */
    public function inspect(string $address): array
    {
        $parsed = GithubAddress::parse($address);

        return $this->open()->resolve($parsed);
    }

    /**
     * Ist das Repository noch da, öffentlich und dasselbe? Ändert nichts.
     *
     * @return array{repository: array<string, mixed>, branch: string, changed: bool} `changed`: Es gibt einen neueren Stand
     * @throws SourceException|GithubException
     */
    public function check(int $id): array
    {
        $source = $this->find($id);
        $client = $this->open();
        $repository = $this->verify($source, $client);
        $name = $source['follow_default'] ? $repository['default_branch'] : $source['branch'];
        $branch = $client->branch($repository['name'], $name);

        return ['repository' => $repository, 'branch' => $name, 'changed' => ($branch['tree_sha'] ?? '') !== $source['tree_sha']];
    }

    // ── Anlegen ────────────────────────────────────────────────────────────

    /**
     * Verbindet eine Kategorie mit einer Adresse und merkt sich den Inhalt als Bestand. Downloads entstehen erst über EntryPlanner.
     *
     * @param array<string, mixed> $input `kind` (`collection`, `project`), `sync_interval` (`off`, `daily`, `weekly`), `confirmed` und die Einstellungen aus {@see SourceSettings}
     * @return array{id: int, file: string} `file`: Pfad der verlinkten Datei zum Vorauswählen, sonst leer
     * @throws SourceException|GithubException
     */
    public function connect(int $categoryId, string $address, array $input, int $userId): array
    {
        $this->assertAvailable();
        $this->assertCategory($categoryId);
        $kind = ($input['kind'] ?? '') === SourceSettings::PROJECT ? SourceSettings::PROJECT : SourceSettings::COLLECTION;
        $settings = SourceSettings::normalize($input);
        $interval = self::interval($input['sync_interval'] ?? 'off');
        $risky = $interval !== 'off' || $settings['new_entries'] === SourceSettings::NEW_PUBLISH;
        self::assertConfirmed($risky, $input);

        $parsed = GithubAddress::parse($address);
        $client = $this->open();
        $target = $client->resolve($parsed);
        $repository = $target['repository'];
        $folder = $kind === SourceSettings::COLLECTION ? $target['folder'] : '';
        self::assertPath($folder);
        $hash = SourceRepository::targetHash($repository['id'], $target['branch'], $kind, $folder);
        if ($this->sources->findByTarget($categoryId, $hash) !== null) {
            throw new SourceException('duplicate');
        }
        $branch = $client->branch($repository['name'], $target['branch']) ?? throw new GithubException('invalid_response');
        $tree = $this->readTree($client, $repository['name'], $branch['tree_sha'], $folder, $kind);
        if ($target['file'] !== '' && $kind === SourceSettings::COLLECTION && $tree?->entry($target['file']) === null) {
            throw new GithubException('file_missing');
        }

        // Vor der Transaktion, damit ein Abbruch den Vermerk nicht wieder entfernt.
        SourceRepository::markUsed();
        $now = time();
        try {
            $id = Transaction::run($this->sources->db(), function () use ($categoryId, $repository, $target, $kind, $folder, $hash, $settings, $interval, $branch, $tree, $userId, $now): int {
                $id = $this->sources->insertSource([
                    'category_id' => $categoryId, 'repo_id' => $repository['id'], 'owner' => $repository['owner'], 'repo' => $repository['repo'], 'ref_name' => $target['branch'],
                    'follow_default' => $target['follow_default'] ? 1 : 0, 'sub_path' => $folder, 'target_hash' => $hash, 'kind' => $kind, 'settings' => $settings, 'sync_interval' => $interval,
                    'status' => 'active', 'commit_sha' => $branch['commit_sha'], 'tree_sha' => $branch['tree_sha'], 'commit_date' => SourceRepository::now($branch['committed_at']), 'info' => self::info($repository, $branch),
                    'next_run_at' => $interval !== 'off' ? SourceRepository::now(SourceSync::next($interval, $now)) : null, 'last_success_at' => SourceRepository::now($now),
                    'created_by' => $userId > 0 ? $userId : null, 'publish_confirmed_by' => $settings['new_entries'] === SourceSettings::NEW_PUBLISH && $userId > 0 ? $userId : null,
                    'created_at' => SourceRepository::now($now), 'updated_at' => SourceRepository::now($now),
                ]);
                if ($kind === SourceSettings::COLLECTION && $tree !== null) {
                    $this->sources->insertTargets($id, $repository['id'], $repository['name'], $target['branch'], self::offered($tree, $folder, $settings), SourceRepository::SEEN);
                }

                return $id;
            });
        } catch (\PDOException $e) {
            throw $e->getCode() === '23000' ? new SourceException('duplicate', [], $e) : $e;
        }
        if ($tree !== null) {
            $this->cache->save($id, $repository['id'], $tree);
        }
        self::audit('downloads.source.connect', 'Kategorie mit GitHub verbunden', $id, $userId, ['repository' => $repository['name'], 'branch' => $target['branch'], 'path' => $folder]);
        Hooks::doAction('cms_download_source_connected', $id, $this->find($id));

        return ['id' => $id, 'file' => $kind === SourceSettings::COLLECTION ? $target['file'] : ''];
    }

    // ── Ändern ─────────────────────────────────────────────────────────────

    /**
     * Ändert nur, was in `$input` steht: Einstellungen, `sync_interval`, `category_id`, `branch` (leer = Hauptbranch) und `sub_path`.
     * Nach einem Wechsel von Branch, Unterordner oder Endungen meldet der nächste Lauf den Inhalt als Bestand und legt nichts an.
     *
     * @param array<string, mixed> $input
     * @throws SourceException|GithubException
     */
    public function update(int $id, array $input, int $userId): void
    {
        $this->exclusive(function () use ($id, $input, $userId): void {
            $source = $this->find($id);
            $settings = SourceSettings::normalize($input + $source['settings']);
            $interval = array_key_exists('sync_interval', $input) ? self::interval($input['sync_interval']) : $source['sync_interval'];
            $publishes = $settings['new_entries'] === SourceSettings::NEW_PUBLISH;
            $newlyPublishes = $publishes && $source['settings']['new_entries'] !== SourceSettings::NEW_PUBLISH;
            self::assertConfirmed($newlyPublishes || ($interval !== 'off' && $source['sync_interval'] === 'off'), $input);
            if ($settings['target'] !== $source['settings']['target'] && array_filter($this->sources->items($id), static fn (array $item): bool => $item['download_id'] !== null) !== []) {
                throw new SourceException('target_fixed');
            }

            $data = ['settings' => $settings, 'sync_interval' => $interval];
            if ($publishes && ($newlyPublishes || !empty($input['confirmed']))) {
                $data['publish_confirmed_by'] = $userId > 0 ? $userId : null;
            } elseif (!$publishes) {
                $data['publish_confirmed_by'] = null;
            }
            $categoryId = $source['category_id'];
            if (array_key_exists('category_id', $input)) {
                $categoryId = (int) $input['category_id'];
                $this->assertCategory($categoryId);
                $data['category_id'] = $categoryId;
            }

            $client = null;
            $branchName = $source['branch'];
            $subPath = $source['sub_path'];
            if (array_key_exists('branch', $input)) {
                $branchName = trim((string) $input['branch']);
                $data['follow_default'] = $branchName === '' ? 1 : 0;
            }
            if (array_key_exists('sub_path', $input) && $source['kind'] === SourceSettings::COLLECTION) {
                $subPath = trim((string) $input['sub_path'], "/ \t");
            }
            self::assertPath($subPath);
            $moved = $branchName !== $source['branch'] || $subPath !== $source['sub_path'];
            if ($moved) {
                $client = $this->open();
                $repository = $this->verify($source, $client);
                $branchName = $branchName !== '' ? $branchName : $repository['default_branch'];
                if (!GithubAddress::isPath($branchName) || ($subPath !== '' && !GithubAddress::isPath($subPath))) {
                    throw new GithubException('path_missing');
                }
                $branch = $client->branch($repository['name'], $branchName) ?? throw new GithubException('invalid_response');
                $moved = $branchName !== $source['branch'] || $subPath !== $source['sub_path'];
                // Der alte Baum bleibt liegen: Der nächste Lauf erkennt damit Umbenennungen und lädt den neuen.
                $this->readTree($client, $repository['name'], $branch['tree_sha'], $subPath, $source['kind']);
                $data += ['ref_name' => $branchName, 'sub_path' => $subPath];
            }
            $hash = SourceRepository::targetHash($source['repo_id'], $branchName, $source['kind'], $subPath);
            if ($this->sources->findByTarget($categoryId, $hash, $id) !== null) {
                throw new SourceException('duplicate');
            }
            $data['target_hash'] = $hash;
            if ($moved || $settings['extensions'] !== $source['settings']['extensions']) {
                $data += ['tree_sha' => '', 'commit_sha' => ''];
            }
            if ($moved && $source['status'] !== 'paused') {
                $data += ['status' => 'active', 'status_reason' => '', 'error_count' => 0];
            }
            if ($interval !== $source['sync_interval'] || $moved) {
                $data['next_run_at'] = $interval === 'off' || $source['status'] === 'paused' ? null : SourceRepository::now($moved ? null : SourceSync::next($interval, time()));
            }

            Transaction::run($this->sources->db(), function () use ($id, $source, $branchName, $data): void {
                if ($branchName !== $source['branch']) {
                    $this->sources->rebranch($id, $source['repo_id'], $branchName);
                }
                $this->sources->updateSource($id, $data);
            });
            if ($moved) {
                SourceAlerts::clear($id);
            }
            self::audit('downloads.source.update', 'GitHub-Verbindung geändert', $id, $userId, ['branch' => $branchName, 'path' => $subPath, 'interval' => $interval]);
        });
    }

    /** Kein Abgleich mehr, bis resume() kommt. Ein laufender Abgleich endet noch. */
    public function pause(int $id, int $userId): void
    {
        $this->find($id);
        $this->sources->updateSource($id, ['status' => 'paused', 'status_reason' => '', 'next_run_at' => null]);
        SourceAlerts::clear($id);
        self::audit('downloads.source.pause', 'GitHub-Verbindung angehalten', $id, $userId);
    }

    /** @throws SourceException `category_missing`: erst eine Kategorie wählen */
    public function resume(int $id, int $userId): void
    {
        $source = $this->find($id);
        $this->assertCategory((int) $source['category_id']);
        $this->sources->updateSource($id, ['status' => 'active', 'status_reason' => '', 'error_count' => 0, 'next_run_at' => $source['sync_interval'] !== 'off' ? SourceRepository::now() : null]);
        self::audit('downloads.source.resume', 'GitHub-Verbindung fortgesetzt', $id, $userId);
    }

    /** Die Downloads bleiben und werden nicht mehr abgeglichen; eine neue Verbindung kann sie übernehmen. */
    public function delete(int $id, int $userId): void
    {
        $this->exclusive(function () use ($id, $userId): void {
            $source = $this->find($id);
            Transaction::run($this->sources->db(), function () use ($id): void {
                $this->sources->detachAll($id);
                $this->sources->deleteSource($id);
            });
            $this->cache->delete($id);
            SourceAlerts::clear($id);
            self::audit('downloads.source.delete', 'GitHub-Verbindung gelöscht', $id, $userId, ['repository' => $source['name']]);
        });
    }

    /** Vor dem Löschen einer Kategorie: Ihre Verbindungen pausieren, Downloads und Zuordnungen bleiben. */
    public static function categoryDeleting(int $categoryId): void
    {
        try {
            $sources = new SourceRepository();
            if (!$sources->isAvailable()) {
                return;
            }
            foreach ($sources->all($categoryId) as $source) {
                $sources->updateSource($source['id'], ['status' => 'paused', 'status_reason' => 'category', 'next_run_at' => null]);
                SourceAlerts::clear($source['id']);
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('downloads')->warning('GitHub-Verbindungen ließen sich nicht anhalten.', ['category' => $categoryId, 'exception' => $e::class]);
        }
    }

    // ── Inhalt ─────────────────────────────────────────────────────────────

    /**
     * Baum und Commit, die Auswahl und Vorschau zeigen. Fehlt der Zwischenspeicher, prüft der Dienst das Repository und lädt ihn neu (S454-04).
     *
     * @param Source $source
     * @return array{tree: GithubTree, commit: array{commit_sha: string, tree_sha: string, committed_at: int}}
     * @throws SourceException|GithubException
     */
    public function content(array $source, ?GithubClient $client = null): array
    {
        $view = $source['info']['view'] ?? null;
        if (is_array($view) && ($view['branch'] ?? '') === $source['branch'] && GithubClient::isSha($view['tree_sha'] ?? null) && GithubClient::isSha($view['commit_sha'] ?? null)) {
            $tree = $this->cache->load($source['id'], $source['repo_id'], $view['tree_sha']);
            if ($tree !== null && $tree->hasFolder($source['sub_path'])) {
                return ['tree' => $tree, 'commit' => ['commit_sha' => $view['commit_sha'], 'tree_sha' => $view['tree_sha'], 'committed_at' => (int) ($view['committed_at'] ?? 0)]];
            }
        }
        $client ??= $this->open();
        $repository = $this->verify($source, $client);
        $branch = $client->branch($repository['name'], $source['branch']) ?? throw new GithubException('invalid_response');
        $tree = $client->tree($repository['name'], $branch['tree_sha'], $source['sub_path']);
        // `tree_sha` der Verbindung bleibt: Was seit dem letzten Lauf neu ist, meldet der nächste Lauf.
        $this->cache->save($source['id'], $source['repo_id'], $tree);
        $this->sources->updateSource($source['id'], ['info' => self::info($repository, $branch) + $source['info']]);

        return ['tree' => $tree, 'commit' => $branch];
    }

    /**
     * Repository einer Verbindung bei GitHub prüfen. Ist es nicht mehr öffentlich oder ein anderes, verschwindet der gemerkte Inhalt sofort (S454-04).
     *
     * @param Source $source
     * @return array<string, mixed> wie {@see GithubClient::repository()}
     * @throws GithubException
     */
    public function verify(array $source, GithubClient $client): array
    {
        try {
            return $client->repository($source['name'], $source['repo_id']);
        } catch (GithubException $e) {
            if (in_array($e->reason, ['not_found', 'not_public', 'foreign'], true)) {
                $this->cache->delete($source['id']);
            }
            throw $e;
        }
    }

    /** Neuer Abruf mit 25 Sekunden Zeit */
    public function open(): GithubClient
    {
        return ($this->client)(microtime(true) + self::SECONDS);
    }

    // ── Hilfen ─────────────────────────────────────────────────────────────

    /**
     * @return Source
     * @throws SourceException `not_found`
     */
    public function find(int $id): array
    {
        $this->assertAvailable();

        return $this->sources->find($id) ?? throw new SourceException('not_found');
    }

    /**
     * Ziele direkt unter dem Ordner, die der Abgleich beachtet: Ordner und Dateien mit gewählten Endungen, ohne zu lange Pfade
     *
     * @param array<string, mixed> $settings
     * @return list<array{path: string, name: string, kind: string, size: int, sha: string}>
     */
    public static function offered(GithubTree $tree, string $folder, array $settings): array
    {
        return array_values(array_filter($tree->children($folder), static fn (array $entry): bool => SourceRepository::fits($entry['path']) && ($entry['kind'] === GithubTree::FOLDER
            || ($entry['kind'] === GithubTree::FILE && in_array(SourceSettings::extension($entry['name']), $settings['extensions'], true)))));
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     * @throws SourceException `busy`
     */
    private function exclusive(\Closure $work): mixed
    {
        $lock = JobLock::acquire(SourceSync::LOCK, ttlSeconds: 300, source: 'admin') ?? throw new SourceException('busy');
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    private function readTree(GithubClient $client, string $name, string $treeSha, string $folder, string $kind): ?GithubTree
    {
        try {
            $tree = $client->tree($name, $treeSha, $folder);
        } catch (GithubException $e) {
            if ($kind === SourceSettings::PROJECT) {
                // Ein Projekt braucht den Baum nur für Vorschläge von Bildern.
                return null;
            }
            throw $e;
        }
        if (!$tree->hasFolder($folder)) {
            throw new GithubException('path_missing');
        }

        return $tree;
    }

    /**
     * @param array<string, mixed> $repository
     * @param array{name: string, commit_sha: string, tree_sha: string, committed_at: int, etag: string} $branch
     * @return array<string, mixed>
     */
    private static function info(array $repository, array $branch): array
    {
        return array_intersect_key($repository, array_flip(['description', 'license', 'license_name', 'topics', 'archived', 'default_branch']))
            + ['branch_etag' => $branch['etag'], 'view' => ['branch' => $branch['name'], 'commit_sha' => $branch['commit_sha'], 'tree_sha' => $branch['tree_sha'], 'committed_at' => $branch['committed_at']]];
    }

    private static function interval(mixed $interval): string
    {
        return in_array($interval, SourceSettings::INTERVALS, true) ? $interval : 'off';
    }

    /** D45-84: Ab hier erscheint Fremdes ohne Prüfung auf der Website. Die Oberfläche warnt und schickt `confirmed` mit. */
    private static function assertConfirmed(bool $needed, array $input): void
    {
        if ($needed && empty($input['confirmed'])) {
            throw new SourceException('confirm');
        }
    }

    private static function assertPath(string $folder): void
    {
        if (!SourceRepository::fits($folder)) {
            throw new SourceException('link_too_long');
        }
    }

    private function assertCategory(int $categoryId): void
    {
        if (DownloadRepository::getInstance()->findTerm($categoryId) === null) {
            throw new SourceException('category_missing');
        }
    }

    private function assertAvailable(): void
    {
        if (!$this->sources->isAvailable()) {
            throw new SourceException('unavailable');
        }
    }

    /** @param array<string, mixed> $context */
    private static function audit(string $action, string $message, int $id, int $userId, array $context = []): void
    {
        AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, $action, $message, 'download_source', $id, $context + ['user_id' => $userId]);
    }
}
