<?php
/**
 * Was der Betreiber mit einzelnen Zielen und Einträgen einer Verbindung tut (4.5.3). Nummern gelten nur innerhalb der genannten Verbindung;
 * fremde übergeht der Dienst (S454-13). Rechte und CSRF prüft die Verwaltung.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 *
 * @phpstan-import-type Item from SourceRepository
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\AuditLogger;
use CMS\Ops\JobLock;
use CMS\Services\Downloads\DownloadService;

if (!defined('ABSPATH')) {
    exit;
}

final class SourceItems
{
    private readonly SourceService $service;
    private readonly SourceRepository $sources;
    private readonly EntryWriter $writer;
    private readonly DownloadService $downloads;

    public function __construct(?SourceService $service = null, ?EntryWriter $writer = null)
    {
        $this->service = $service ?? new SourceService();
        $this->sources = $this->service->repository();
        $this->writer = $writer ?? new EntryWriter($this->sources);
        $this->downloads = DownloadService::getInstance();
    }

    // ── Ziele ohne Eintrag ─────────────────────────────────────────────────

    /**
     * Nicht mehr melden
     *
     * @param list<int> $ids
     * @return int geänderte Ziele
     * @throws SourceException `busy`
     */
    public function ignore(int $sourceId, array $ids): int
    {
        return self::exclusive(fn (): int => $this->each($sourceId, $ids, fn (array $item): bool => $item['download_id'] === null && in_array($item['state'], [SourceRepository::FRESH, SourceRepository::SEEN], true)
            && $this->state($item, SourceRepository::IGNORED)));
    }

    /**
     * Ignorierte und endgültig gelöschte Ziele wieder anbieten
     *
     * @param list<int> $ids
     * @throws SourceException `busy`
     */
    public function offerAgain(int $sourceId, array $ids): int
    {
        return self::exclusive(fn (): int => $this->each($sourceId, $ids, fn (array $item): bool => in_array($item['state'], [SourceRepository::IGNORED, SourceRepository::REMOVED], true)
            && $this->state($item, SourceRepository::FRESH, ['written' => [], 'object_sha' => '', 'readme_sha' => '', 'missing_since' => null])));
    }

    // ── Einträge ───────────────────────────────────────────────────────────

    /**
     * Auf GitHub fehlende Einträge sofort archivieren, auch als Antwort auf die Rückfrage der Verbindung
     *
     * @param list<int>|null $ids null = alle fehlenden
     */
    public function archiveMissing(int $sourceId, ?array $ids, int $userId): int
    {
        $ids ??= array_column($this->sources->items($sourceId), 'id');
        $archived = $this->each($sourceId, $ids, fn (array $item): bool => $item['download_id'] !== null && $item['state'] === SourceRepository::LINKED && $item['missing_since'] !== '' && empty($item['written']['keep'])
            && $this->writer->archive($item['download_id'], $userId));
        $this->settleQuestion($sourceId);
        self::audit('downloads.source.archive', 'Auf GitHub fehlende Downloads archiviert', $sourceId, $userId, $archived);

        return $archived;
    }

    /**
     * „Wieder veröffentlichen“ nach dem Archivieren durch den Abgleich. Fehlt das Ziel weiter, archiviert er den Eintrag nicht noch einmal.
     *
     * @param list<int> $ids
     */
    public function republish(int $sourceId, array $ids, int $userId): int
    {
        $changed = $this->each($sourceId, $ids, fn (array $item): bool => $item['download_id'] !== null && $item['state'] === SourceRepository::ARCHIVED
            && $this->writer->restore($item['download_id'], 'published', isset($item['written']['back']), $userId));
        self::audit('downloads.source.republish', 'Archivierte Downloads wieder veröffentlicht', $sourceId, $userId, $changed);

        return $changed;
    }

    /**
     * Abgleich einzelner Einträge beenden. Der Eintrag bleibt, sein Ziel wird nicht neu angeboten.
     *
     * @param list<int> $ids
     */
    public function detach(int $sourceId, array $ids, int $userId): int
    {
        $changed = $this->each($sourceId, $ids, fn (array $item): bool => $this->turn($item, [SourceRepository::LINKED, SourceRepository::ARCHIVED], SourceRepository::DETACHED, ['publish', 'drafted', 'open', 'keep', 'back']));
        $this->settleQuestion($sourceId);
        self::audit('downloads.source.detach', 'Abgleich von Downloads beendet', $sourceId, $userId, $changed);

        return $changed;
    }

    /**
     * Abgleich eines Eintrags wieder aufnehmen
     *
     * @param list<int> $ids
     */
    public function attach(int $sourceId, array $ids, int $userId): int
    {
        $changed = $this->each($sourceId, $ids, fn (array $item): bool => $this->turn($item, [SourceRepository::DETACHED], SourceRepository::LINKED, ['basis']));
        self::audit('downloads.source.attach', 'Abgleich von Downloads fortgesetzt', $sourceId, $userId, $changed);

        return $changed;
    }

    /**
     * „Mit vorhandenem Eintrag verbinden“: Das Ziel gehört danach zu diesem Download. Gefüllte Felder gelten als eigene Änderung, leere füllt der
     * nächste Lauf. Fehlte das alte Ziel des Downloads, zieht er um; ein automatisch angelegter Eintrag für das neue Ziel kommt in den Papierkorb.
     *
     * @param string $kind `folder`, `file` oder `repository` (Pfad leer)
     * @throws SourceException `busy`, `target_missing`, `target_taken`, `download_missing`, `download_taken`
     */
    public function connect(int $sourceId, string $kind, string $path, int $downloadId, int $userId): void
    {
        self::exclusive(function () use ($sourceId, $kind, $path, $downloadId, $userId): void {
            $this->connectLocked($sourceId, $kind, $path, $downloadId, $userId);
        });
    }

    /** Wie connect(), wenn der Aufrufer die Sperre `download-sources` schon hält (EntryPlanner). */
    public function connectLocked(int $sourceId, string $kind, string $path, int $downloadId, int $userId): void
    {
        $source = $this->service->find($sourceId);
        $entry = null;
        if ($source['kind'] === SourceSettings::PROJECT ? $kind !== TargetReader::REPOSITORY || $path !== '' : !in_array($kind, [GithubTree::FOLDER, GithubTree::FILE], true)) {
            throw new SourceException('target_missing');
        }
        if ($source['kind'] === SourceSettings::COLLECTION) {
            $entry = $this->service->content($source)['tree']->entry($path);
            if ($entry === null || $entry['kind'] !== $kind) {
                throw new SourceException('target_missing');
            }
        }
        $hash = SourceRepository::targetHash($source['repo_id'], $source['branch'], $kind, $path);
        $repo = $this->downloads->repository();

        $trash = $this->downloads->transactional(function () use ($source, $kind, $path, $hash, $downloadId, $repo): int {
            $item = $this->sources->lockEntry($downloadId);
            $row = $repo->findItem($downloadId);
            if ($row === null || $row['status'] === 'trash') {
                throw new SourceException('download_missing');
            }
            if ($item !== null && $item['source_id'] !== null && $item['source_id'] !== $source['id']) {
                throw new SourceException('download_taken');
            }
            if ($item !== null && $item['target_hash'] === $hash && $item['source_id'] === $source['id'] && $item['state'] !== SourceRepository::DETACHED) {
                return 0;
            }
            // Ein Eintrag, dessen Ziel noch da ist, wechselt nicht.
            if ($item !== null && $item['source_id'] === $source['id'] && $item['target_hash'] !== $hash && $item['state'] === SourceRepository::LINKED && $item['missing_since'] === '') {
                throw new SourceException('download_taken');
            }

            $trash = 0;
            $holder = $this->sources->itemByTarget($source['id'], $hash);
            if ($holder !== null && $holder['id'] !== ($item['id'] ?? 0)) {
                if ($holder['download_id'] === null) {
                    $this->sources->deleteItems([$holder['id']]);
                } elseif (!empty($holder['written']['auto'])) {
                    $trash = $holder['download_id'];
                    $this->sources->updateItem($holder['id'], ['source_id' => null, 'state' => SourceRepository::DETACHED, 'missing_since' => null, 'previous_status' => null]);
                } else {
                    throw new SourceException('target_taken');
                }
            }

            $data = ['source_id' => $source['id'], 'repo_id' => $source['repo_id'], 'repo_name' => $source['name'], 'kind' => $kind, 'path' => $path, 'target_hash' => $hash, 'readme_sha' => '', 'missing_since' => null];
            $current = $repo->currentVersion($downloadId);
            $version = !TargetReader::followsReleases($source) && $current !== null && (string) $current['external_url'] !== '' ? (int) $current['id'] : null;
            if ($item === null) {
                $this->sources->insertItem($data + ['download_id' => $downloadId, 'version_id' => $version, 'state' => SourceRepository::LINKED, 'written' => ['fields' => [], 'adopt' => true]]);

                return $trash;
            }
            $written = array_diff_key($item['written'], ['basis' => 1, 'open' => 1, 'keep' => 1, 'back' => 1]);
            if ($item['version_id'] === null && $version !== null) {
                // Folgte der Eintrag bisher Releases, bleibt seine Version, wie sie ist, bis der Betreiber sie dem Abgleich überlässt.
                $data['version_id'] = $version;
                $written['fields'] = array_fill_keys(['external_url', 'version', 'release_date'], SourceFields::OWN) + $written['fields'];
            }
            $this->sources->updateItem($item['id'], $data + ['written' => $written]
                + ($item['state'] === SourceRepository::ARCHIVED ? [] : ['state' => SourceRepository::LINKED]));

            return $trash;
        });
        if (($this->sources->itemByDownload($downloadId)['state'] ?? '') === SourceRepository::ARCHIVED) {
            $this->writer->restore($downloadId, null, true, $userId);
        }
        if ($trash > 0) {
            $this->downloads->trash($trash, $userId);
        }
        $this->settleQuestion($sourceId);
        AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, 'downloads.source.link', 'Download mit GitHub-Ziel verbunden', 'download', $downloadId, ['source' => $sourceId, 'path' => $path, 'user_id' => $userId]);
    }

    // ── Editor ─────────────────────────────────────────────────────────────

    /**
     * Zustand eines verbundenen Downloads für den Editor
     *
     * @param array<string, mixed> $download aus DownloadService::getFull()
     * @return array{item: Item, source: array<string, mixed>|null, own: array<string, bool>, versions: array<int, array<string, bool>>, current: bool}|null null = nie verbunden. `own` und `versions` nennen nur Felder, die der Abgleich kennt; true = von dir geändert. `current`: aktuelle Version selbst gewählt
     */
    public function entry(array $download): ?array
    {
        $id = (int) ($download['id'] ?? 0);
        $item = $this->sources->isAvailable() ? $this->sources->itemByDownload($id) : null;
        if ($item === null) {
            return null;
        }
        $fields = $item['written']['fields'];
        $own = self::own(SourceFields::ITEM, $fields, SourceFields::ofItem($download, array_column($download['tags'] ?? [], 'slug')));
        $releases = [];
        foreach ($this->sources->releases($item['id']) as $release) {
            if ($release['version_id'] !== null) {
                $releases[$release['version_id']] = $release['fields'];
            }
        }
        $versions = [];
        $current = false;
        foreach ($download['versions'] ?? [] as $version) {
            $versionId = (int) $version['id'];
            $known = $versionId === $item['version_id'] ? $fields : ($releases[$versionId] ?? null);
            if ($known !== null) {
                $versions[$versionId] = self::own(SourceFields::VERSION, $known, SourceFields::ofVersion($version));
            }
            if ((int) ($version['current_flag'] ?? 0) === 1 && $releases !== []) {
                $current = SourceFields::isOwn(SourceFields::CURRENT, $versionId, $fields[SourceFields::CURRENT] ?? null);
            }
        }

        return ['item' => $item, 'source' => $item['source_id'] !== null ? $this->sources->find($item['source_id']) : null, 'own' => $own, 'versions' => $versions, 'current' => $current];
    }

    /**
     * „Wieder von GitHub übernehmen“: Das Feld folgt ab dem nächsten Lauf wieder GitHub.
     *
     * @param string $field aus SourceFields::ITEM oder SourceFields::VERSION, dazu `current`
     * @param int $versionId nötig bei Feldern einer Version
     */
    public function follow(int $downloadId, string $field, int $versionId = 0): bool
    {
        return $this->writer->locked($downloadId, function (?array $item, ?array $row) use ($downloadId, $field, $versionId): bool {
            if ($item === null || $row === null || $item['source_id'] === null || $item['state'] === SourceRepository::DETACHED) {
                return false;
            }
            $repo = $this->downloads->repository();
            $written = array_diff_key($item['written'], ['basis' => 1, 'open' => 1]);
            $data = [];
            if (in_array($field, SourceFields::ITEM, true)) {
                if ($field === 'summary' && !TargetReader::hasSummary($item['kind'])) {
                    return false;
                }
                $now = SourceFields::ofItem($row, array_column($repo->tagsForItems([$downloadId])[$downloadId] ?? [], 'slug'));
                $written['fields'][$field] = SourceFields::hash($field, $now[$field]);
                $data = $field === 'summary' ? ['readme_sha' => ''] : [];
            } elseif ($field === SourceFields::CURRENT) {
                $written['fields'][$field] = SourceFields::hash($field, (int) ($repo->currentVersion($downloadId)['id'] ?? 0));
            } elseif (in_array($field, SourceFields::VERSION, true)) {
                $version = $repo->findVersion($versionId);
                if ($version === null || (int) $version['download_id'] !== $downloadId) {
                    return false;
                }
                $hash = SourceFields::hash($field, SourceFields::ofVersion($version)[$field]);
                if ($versionId === $item['version_id']) {
                    $written['fields'][$field] = $hash;
                    // Nummer und Datum kommen nur mit einem neuen Stand.
                    $data = ['object_sha' => ''];
                } else {
                    $release = array_filter($this->sources->releases($item['id']), static fn (array $release): bool => $release['version_id'] === $versionId);
                    if ($release === []) {
                        return false;
                    }
                    $release = reset($release);
                    $this->sources->saveRelease($item['id'], $release['release_id'], ['fields' => [$field => $hash] + $release['fields']] + ($field === 'version' ? ['tag' => ''] : []));
                }
            } else {
                return false;
            }
            $this->sources->updateItem($item['id'], $data + ['written' => $written]);

            return true;
        });
    }

    // ── Hilfen ─────────────────────────────────────────────────────────────

    /**
     * Nicht neben einem Lauf: Er hat den Bestand schon gelesen und schriebe über die Änderung.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     * @throws SourceException `busy`
     */
    private static function exclusive(\Closure $work): mixed
    {
        $lock = JobLock::acquire(SourceSync::LOCK, ttlSeconds: 300, source: 'admin') ?? throw new SourceException('busy');
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    /**
     * @param list<string> $names
     * @param array<string, string> $known
     * @param array<string, mixed> $values
     * @return array<string, bool>
     */
    private static function own(array $names, array $known, array $values): array
    {
        $own = [];
        foreach ($names as $name) {
            if (isset($known[$name])) {
                $own[$name] = SourceFields::isOwn($name, $values[$name], $known[$name]);
            }
        }

        return $own;
    }

    /**
     * @param list<int> $ids
     * @param \Closure(Item): bool $work
     */
    private function each(int $sourceId, array $ids, \Closure $work): int
    {
        $this->service->find($sourceId);
        $ids = array_flip(array_map('intval', $ids));
        $changed = 0;
        foreach ($this->sources->items($sourceId) as $item) {
            if (isset($ids[$item['id']]) && $work($item)) {
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * @param Item $item
     * @param array<string, mixed> $data
     */
    private function state(array $item, string $state, array $data = []): bool
    {
        $this->sources->updateItem($item['id'], ['state' => $state] + $data);

        return true;
    }

    /**
     * Zustand eines verbundenen Eintrags wechseln, unter der Sperre des Abgleichs
     *
     * @param Item $item
     * @param list<string> $from
     * @param list<string> $drop Angaben aus `written`, die danach nicht mehr gelten
     */
    private function turn(array $item, array $from, string $state, array $drop): bool
    {
        return $item['download_id'] !== null && $this->writer->locked($item['download_id'], function (?array $locked) use ($from, $state, $drop): bool {
            return $locked !== null && in_array($locked['state'], $from, true)
                && $this->state($locked, $state, ['missing_since' => null, 'previous_status' => null, 'written' => array_diff_key($locked['written'], array_flip($drop))]);
        });
    }

    /** Fehlt kein Eintrag mehr, ist die Rückfrage beantwortet. */
    private function settleQuestion(int $sourceId): void
    {
        $source = $this->service->find($sourceId);
        if ($source['status'] !== 'question' || $source['status_reason'] !== 'missing') {
            return;
        }
        foreach ($this->sources->items($sourceId) as $item) {
            if ($item['state'] === SourceRepository::LINKED && $item['missing_since'] !== '' && empty($item['written']['keep'])) {
                return;
            }
        }
        $this->sources->finishSource($sourceId, 'active', '', []);
        SourceAlerts::clear($sourceId);
    }

    private static function audit(string $action, string $message, int $sourceId, int $userId, int $count): void
    {
        if ($count > 0) {
            AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, $action, $message, 'download_source', $sourceId, ['count' => $count, 'user_id' => $userId]);
        }
    }
}
