<?php
/**
 * Schreibt verbundene Downloads (4.5.3): anlegen, veröffentlichen, abgleichen, archivieren, zurückholen.
 *
 * Jede Methode arbeitet in einer Transaktion mit gesperrter Zeile; die Hooks laufen danach ({@see DownloadService::transactional()}). Beim Abgleich
 * schreibt sie nur einzelne Spalten und nur, was niemand geändert hat ({@see SourceFields::diff()}). Titel, Adresse, Beschreibung, Kategorie,
 * Zugriff und Sprachfassungen ändert sie nie.
 *
 * `written` einer Zuordnung:
 * - `fields`   Feld => Prüfsumme, auch `status` (nur solange archiviert) und `current`
 * - `stand`    Datum des Stands
 * - `basis`    {@see TargetReader::basis()} des verarbeiteten Stands, fehlt = beim nächsten Lauf prüfen
 * - `open`     gemeldete, nicht übernommene Änderung: `basis`, `token`, `fields`, `sha`
 * - `publish`  Konto, das die Veröffentlichung wollte, solange sie aussteht
 * - `drafted`  Änderungszeit des Entwurfs beim Anlegen, nur neben `publish`
 * - `auto`     vom Abgleich angelegt, nicht vom Betreiber
 * - `adopt`    mit vorhandenem Eintrag verbunden, Felder noch nicht verglichen
 * - `keep`     trotz fehlendem Ziel wieder veröffentlicht, nicht noch einmal archivieren
 * - `back`     Prüfsumme des wieder aufgetauchten Ziels, für das der Betreiber entscheidet
 *
 * @package CMSv2\Core\Services\Downloads\Github
 *
 * @phpstan-import-type Source from SourceRepository
 * @phpstan-import-type Item from SourceRepository
 * @phpstan-import-type Release from GithubClient
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\Hooks;
use CMS\Services\Downloads\DownloadRepository;
use CMS\Services\Downloads\DownloadService;

if (!defined('ABSPATH')) {
    exit;
}

final class EntryWriter
{
    public const UPDATED = 'updated';
    public const SAME = 'same';
    public const OPEN = 'open';
    public const SKIPPED = 'skipped';

    private readonly DownloadService $downloads;
    private readonly DownloadRepository $repo;

    public function __construct(private readonly SourceRepository $sources, ?DownloadService $downloads = null)
    {
        $this->downloads = $downloads ?? DownloadService::getInstance();
        $this->repo = $this->downloads->repository();
    }

    // ── Anlegen ────────────────────────────────────────────────────────────

    /**
     * Legt Zuordnung, Entwurf und Version in einer Transaktion an. Gibt es den Eintrag schon, geschieht nichts.
     *
     * @param Source $source
     * @param array{kind: string, path: string, sha: string, readme_sha: string, basis: string, title: string, slug: string, summary: string, license: string, tags: list<string>, access_level?: string, access_roles?: list<string>, access_plans?: list<int>, version: string, release_date: string, changelog: string, url: string, release?: Release|null} $entry `tags`: Namen; `version` leer = nach dem Stand
     * @param bool $publish veröffentlichen, sobald alles steht ({@see publish()})
     * @param bool $auto vom Abgleich angelegt
     * @return array{id: int, item_id: int, created: bool}
     * @throws SourceException
     */
    public function create(array $source, array $entry, int $userId, bool $publish = false, bool $auto = false): array
    {
        TargetReader::assertLink($entry['url']);
        $hash = SourceRepository::targetHash($source['repo_id'], $source['branch'], $entry['kind'], $entry['path']);
        $release = $entry['release'] ?? null;
        $input = [
            'title' => $entry['title'], 'slug' => $entry['slug'], 'summary' => $entry['summary'], 'license' => $entry['license'], 'tags' => $entry['tags'],
            'category_id' => (int) $source['category_id'],
        ];
        if (($entry['access_level'] ?? '') !== '') {
            $input += ['access_level' => $entry['access_level'], 'access_roles' => $entry['access_roles'] ?? [], 'access_plans' => $entry['access_plans'] ?? []];
        }
        $offered = $input;
        $context = ['source_id' => $source['id'], 'repository' => $source['name'], 'branch' => $source['branch'], 'kind' => $entry['kind'], 'path' => $entry['path'], 'url' => $entry['url'], 'version' => $entry['version']];
        $filtered = Hooks::applyFilters('cms_download_source_entry_input', $input, $context);
        // Status und Kategorie legt die Verbindung fest; alles andere läuft durch die Feldprüfung von save().
        $input = ['status' => 'draft', 'category_id' => $input['category_id']] + (is_array($filtered) ? array_diff_key($filtered, [DownloadService::OPENED => 1]) : $input);

        $result = $this->downloads->transactional(function () use ($source, $entry, $hash, $input, $offered, $release, $userId, $publish, $auto): array {
            $known = $this->sources->itemByTarget($source['id'], $hash);
            if ($known !== null && $known['download_id'] !== null) {
                return ['id' => $known['download_id'], 'item_id' => $known['id'], 'created' => false];
            }
            $id = self::succeeded($this->downloads->save($input, 0, $userId));
            $tags = array_column($this->repo->tagsForItems([$id])[$id] ?? [], 'slug');
            if (is_array($input['tags'] ?? null) && count($tags) !== count($this->downloads->resolveTagIds($input['tags']))) {
                throw new SourceException('save_failed');
            }
            $version = self::succeeded($this->downloads->addVersion($id, [
                'version' => $entry['version'] !== '' ? $entry['version'] : $entry['release_date'], 'release_date' => $entry['release_date'], 'changelog' => $entry['changelog'], 'external_url' => $entry['url'],
            ], null, $userId));
            // Nach einem Deadlock hat die Datenbank alles zurückgenommen, ohne dass save() es merkt.
            if (!$this->sources->db()->getPdo()->inTransaction()) {
                throw new SourceException('save_failed');
            }

            $row = (array) $this->repo->findItem($id);
            $values = SourceFields::ofItem($row, $tags);
            unset($values[SourceFields::STATUS]);
            if (!TargetReader::hasSummary($entry['kind'])) {
                unset($values['summary']);
            }
            $fields = SourceFields::hashes($values);
            foreach (array_keys($fields) as $field) {
                if (($input[$field] ?? null) !== $offered[$field]) {
                    $fields[$field] = SourceFields::OWN;
                }
            }
            $versionFields = SourceFields::hashes(SourceFields::ofVersion((array) $this->repo->findVersion($version)));
            $data = [
                'source_id' => $source['id'], 'download_id' => $id, 'version_id' => $release === null ? $version : null, 'repo_id' => $source['repo_id'], 'repo_name' => $source['name'],
                'kind' => $entry['kind'], 'path' => $entry['path'], 'target_hash' => $hash, 'object_sha' => $entry['sha'], 'readme_sha' => $entry['readme_sha'],
                'state' => SourceRepository::LINKED, 'previous_status' => null, 'missing_since' => null,
                'written' => array_filter([
                    'fields' => $fields + ($release === null ? $versionFields : []) + [SourceFields::CURRENT => SourceFields::hash(SourceFields::CURRENT, $version)],
                    'stand' => $entry['release_date'], 'basis' => $entry['basis'], 'publish' => $publish ? $userId : 0, 'drafted' => $publish ? (string) $row['updated_at'] : '', 'auto' => $auto,
                ]),
            ];
            if ($known !== null) {
                $itemId = $known['id'];
                $this->sources->updateItem($itemId, $data);
            } else {
                $itemId = $this->sources->insertItem($data);
            }
            if ($release !== null) {
                $this->sources->saveRelease($itemId, $release['id'], ['tag' => $release['tag'], 'version_id' => $version, 'state' => ReleaseMapper::LINKED, 'fields' => $versionFields, 'published_at' => SourceRepository::now($release['published_at'])]);
            }

            return ['id' => $id, 'item_id' => $itemId, 'created' => true];
        });
        if ($result['created']) {
            Hooks::doAction('cms_download_source_entry_created', $result['id'], $source['id'], $context);
        }

        return $result;
    }

    /**
     * Zweiter Schritt des Anlegens: Entwurf veröffentlichen. Hat der Betreiber ihn inzwischen selbst bearbeitet, bleibt sein Status.
     *
     * @param bool $late nachgeholt nach einem Abbruch: nur, wenn der Entwurf seit dem Anlegen unverändert ist
     * @return bool veröffentlicht
     */
    public function publish(int $downloadId, int $userId, bool $allowed = true, bool $late = false): bool
    {
        return $this->locked($downloadId, function (?array $item, ?array $row) use ($downloadId, $userId, $allowed, $late): bool {
            if ($item === null || $row === null || !isset($item['written']['publish'])) {
                return false;
            }
            $this->sources->updateItem($item['id'], ['written' => array_diff_key($item['written'], ['publish' => 1, 'drafted' => 1])]);
            if (!$allowed || $row['status'] !== 'draft' || ($late && (string) $row['updated_at'] !== ($item['written']['drafted'] ?? ''))) {
                return false;
            }
            $this->sources->writeDownload($downloadId, ['status' => 'published'] + (empty($row['published_at']) ? ['published_at' => SourceRepository::now()] : []));
            $this->downloads->changed($downloadId, 'status', $userId);

            return true;
        });
    }

    // ── Abgleichen ─────────────────────────────────────────────────────────

    /**
     * Übernimmt Werte von GitHub, soweit sie niemand geändert hat.
     *
     * @param array{fields: array<string, mixed>, tags: list<string>, version: array{external_url: string, stand?: string}|null, releases: array{name: string, settings: array<string, mixed>, list: array<string, mixed>, latest: array<string, mixed>|null}|null, row: array<string, mixed>, stand: string, basis: string} $wanted `fields`: Kurztext, Lizenz und Schlagwörter (Slugs), `tags`: ihre Namen, `row`: Spalten der Zuordnung, `basis` leer = noch nicht fertig
     * @param bool $report Änderungen an veröffentlichten Einträgen nur melden
     * @param string $accepted Kennung der gemeldeten Änderung, die der Betreiber übernimmt
     * @return array{result: string, changed: list<string>, kept: list<string>, token: string, releases: list<array{type: string, tag: string, matches?: int}>}
     */
    public function sync(int $downloadId, array $wanted, bool $report = false, string $accepted = '', int $userId = 0): array
    {
        return $this->locked($downloadId, function (?array $item, ?array $row) use ($downloadId, $wanted, $report, $accepted, $userId): array {
            $result = ['result' => self::SKIPPED, 'changed' => [], 'kept' => [], 'token' => '', 'releases' => []];
            if ($item === null || $row === null || $item['state'] !== SourceRepository::LINKED || $row['status'] === 'trash') {
                return $result;
            }
            $written = $item['written'];
            $hashes = $written['fields'];
            $versions = $this->repo->versionsFor($downloadId);
            $byId = array_column($versions, null, 'id');
            $currentId = 0;
            foreach ($versions as $version) {
                $currentId = (int) ($version['current_flag'] ?? 0) === 1 ? (int) $version['id'] : $currentId;
            }

            // 1. Was ist zu tun?
            $now = SourceFields::ofItem($row, array_column($this->repo->tagsForItems([$downloadId])[$downloadId] ?? [], 'slug'));
            $desired = $wanted['fields'];
            if (!empty($written['adopt'])) {
                $hashes = self::adopt($desired, $now) + $hashes;
            }
            $item1 = SourceFields::diff($hashes, $now, $desired);
            $hashes = self::settle($hashes, $now, $item1['settled']);

            $moving = $wanted['version'] !== null && $item['version_id'] !== null ? ($byId[$item['version_id']] ?? null) : null;
            $movingFields = [];
            $movingDiff = ['write' => [], 'kept' => [], 'settled' => []];
            if ($moving !== null) {
                $movingNow = SourceFields::ofVersion($moving);
                $movingFields = ['external_url' => $wanted['version']['external_url']];
                if (isset($wanted['version']['stand'])) {
                    $others = array_column(array_filter($versions, static fn (array $version): bool => (int) $version['id'] !== (int) $moving['id']), 'version');
                    $movingFields += ['version' => ReleaseMapper::standNumber($wanted['version']['stand'], $others), 'release_date' => $wanted['version']['stand']];
                }
                if (!empty($written['adopt'])) {
                    $hashes = self::adopt($movingFields, $movingNow) + $hashes;
                }
                $movingDiff = SourceFields::diff($hashes, $movingNow, $movingFields);
                $hashes = self::settle($hashes, $movingNow, $movingDiff['settled']);
            }

            $plan = null;
            $known = [];
            $releaseWrites = [];
            $makeCurrent = false;
            if ($wanted['releases'] !== null) {
                $known = $this->sources->releases($item['id']);
                if (!empty($written['adopt'])) {
                    $known += $this->adoptReleases($item['id'], $wanted['releases'], $known, $versions);
                    if (in_array($currentId, array_column($known, 'version_id'), true)) {
                        $hashes[SourceFields::CURRENT] = SourceFields::hash(SourceFields::CURRENT, $currentId);
                    }
                }
                $plan = ReleaseMapper::plan($wanted['releases']['name'], $wanted['releases']['settings'], $known, $versions, $wanted['releases']['list'], $wanted['releases']['latest']);
                foreach ($plan['update'] as $update) {
                    if (!isset($byId[$update['version_id']])) {
                        continue;
                    }
                    $versionNow = SourceFields::ofVersion($byId[$update['version_id']]);
                    $diff = SourceFields::diff($known[$update['release_id']]['fields'], $versionNow, $update['fields']);
                    $releaseWrites[$update['release_id']] = $update + ['diff' => $diff, 'now' => $versionNow];
                }
                $currentRelease = $plan['current'];
                $target = $currentRelease !== null ? ($known[$currentRelease]['version_id'] ?? null) : null;
                $makeCurrent = $currentRelease !== null && ($target === null || $target !== $currentId)
                    && ($currentId === 0 || !SourceFields::isOwn(SourceFields::CURRENT, $currentId, $hashes[SourceFields::CURRENT] ?? null));
                if ($currentRelease !== null && $target !== null && $target === $currentId) {
                    $hashes[SourceFields::CURRENT] = SourceFields::hash(SourceFields::CURRENT, $currentId);
                }
            }

            $changed = [...$item1['write'], ...$movingDiff['write']];
            $kept = [...$item1['kept'], ...$movingDiff['kept']];
            foreach ($releaseWrites as $write) {
                $changed = [...$changed, ...$write['diff']['write']];
                $kept = [...$kept, ...$write['diff']['kept']];
            }
            if (($plan['adopt'] ?? []) !== []) {
                $changed[] = 'releases';
            }
            if ($makeCurrent) {
                $changed[] = SourceFields::CURRENT;
            }
            $result['changed'] = array_values(array_unique($changed));
            $result['kept'] = array_values(array_unique($kept));
            foreach ($plan['waiting'] ?? [] as $waiting) {
                $result['releases'][] = ['type' => 'release_waiting', 'tag' => $waiting['release']['tag'], 'matches' => $waiting['matches']];
            }
            foreach ($plan['skipped'] ?? [] as $skipped) {
                if ($skipped['fresh']) {
                    $result['releases'][] = ['type' => 'release_skipped', 'tag' => $skipped['release']['tag']];
                }
            }

            // 2. Nur melden: Die Zuordnung behält ihren alten Stand, damit keine Änderung verloren geht.
            $result['token'] = $result['changed'] !== [] ? hash('sha256', (string) json_encode([
                array_intersect_key($desired, array_flip($item1['write'])), array_intersect_key($movingFields, array_flip($movingDiff['write'])),
                array_map(static fn (array $write): array => array_intersect_key($write['fields'], array_flip($write['diff']['write'])), $releaseWrites),
                array_map(static fn (array $adopt): array => [$adopt['release']['id'], $adopt['number'], $adopt['url'], $adopt['release']['notes']], $plan['adopt'] ?? []), $makeCurrent ? $plan['current'] : 0,
            ], JSON_INVALID_UTF8_SUBSTITUTE)) : '';
            if ($report && $row['status'] === 'published' && $result['token'] !== '' && !hash_equals($result['token'], $accepted)) {
                $open = ['basis' => $wanted['basis'], 'token' => $result['token'], 'fields' => $result['changed'], 'sha' => (string) ($wanted['row']['object_sha'] ?? '')];
                if (($written['open'] ?? null) !== $open || $hashes !== $written['fields'] || !empty($written['adopt'])) {
                    $this->sources->updateItem($item['id'], ['written' => ['fields' => $hashes, 'open' => $open] + array_diff_key($written, ['adopt' => 1, 'basis' => 1])]);
                }
                $result['result'] = self::OPEN;

                return $result;
            }

            // 3. Schreiben, nur einzelne Spalten
            $columns = array_intersect_key($desired, array_flip(array_diff($item1['write'], ['tags'])));
            if (in_array('tags', $item1['write'], true)) {
                $ids = $this->downloads->resolveTagIds($wanted['tags']);
                if (count($ids) !== count($desired['tags'])) {
                    throw new SourceException('save_failed');
                }
                $this->repo->setItemTags($downloadId, $ids);
            }
            if ($movingDiff['write'] !== [] && $moving !== null) {
                $this->sources->writeVersion((int) $moving['id'], array_intersect_key($movingFields, array_flip($movingDiff['write'])));
            }
            foreach ($releaseWrites as $releaseId => $write) {
                $fields = self::settle($known[$releaseId]['fields'], $write['now'], $write['diff']['settled']);
                if ($write['diff']['write'] !== []) {
                    $this->sources->writeVersion($write['version_id'], array_intersect_key($write['fields'], array_flip($write['diff']['write'])));
                    $stored = SourceFields::ofVersion((array) $this->repo->findVersion($write['version_id']));
                    $fields = self::settle($fields, $stored, $write['diff']['write']);
                }
                if ($fields !== $known[$releaseId]['fields'] || $write['tag'] !== $known[$releaseId]['tag'] || $write['state'] !== $known[$releaseId]['state']) {
                    $this->sources->saveRelease($item['id'], $releaseId, ['tag' => $write['tag'], 'state' => $write['state'], 'fields' => $fields]);
                }
            }
            foreach ($plan['adopt'] ?? [] as $adopt) {
                $release = $adopt['release'];
                TargetReader::assertLink($adopt['url']);
                $versionId = self::succeeded($this->downloads->addVersion($downloadId, ReleaseMapper::fields($release) + ['version' => $adopt['number'], 'external_url' => $adopt['url'], 'make_current' => 0], null, $userId));
                $this->sources->saveRelease($item['id'], $release['id'], ['tag' => $release['tag'], 'version_id' => $versionId, 'state' => ReleaseMapper::LINKED, 'published_at' => SourceRepository::now($release['published_at']),
                    'fields' => SourceFields::hashes(SourceFields::ofVersion((array) $this->repo->findVersion($versionId)))]);
                $known[$release['id']] = ['version_id' => $versionId];
                $result['releases'][] = ['type' => 'release_new', 'tag' => $release['tag']];
            }
            foreach ([[ReleaseMapper::WAITING, $plan['waiting'] ?? []], [ReleaseMapper::SKIPPED, $plan['skipped'] ?? []]] as [$state, $rows]) {
                foreach ($rows as ['release' => $release]) {
                    if (($known[$release['id']]['state'] ?? '') !== $state) {
                        $this->sources->saveRelease($item['id'], $release['id'], ['tag' => $release['tag'], 'state' => $state, 'published_at' => SourceRepository::now($release['published_at'])]);
                    }
                }
            }
            foreach ($plan['withdrawn'] ?? [] as $releaseId) {
                $result['releases'][] = ['type' => 'release_withdrawn', 'tag' => $known[$releaseId]['tag']];
            }
            $this->sources->deleteReleases($item['id'], $plan['forget'] ?? []);
            if ($makeCurrent && $plan !== null) {
                $versionId = (int) $known[$plan['current']]['version_id'];
                if (!$this->repo->makeCurrent($downloadId, $versionId)) {
                    throw new SourceException('save_failed');
                }
                $hashes[SourceFields::CURRENT] = SourceFields::hash(SourceFields::CURRENT, $versionId);
                $this->downloads->syncFileType($downloadId);
            }

            if ($result['changed'] !== []) {
                $this->sources->writeDownload($downloadId, $columns);
                // Gemerkt wird, was wirklich in der Datenbank steht.
                $stored = SourceFields::ofItem((array) $this->repo->findItem($downloadId), array_column($this->repo->tagsForItems([$downloadId])[$downloadId] ?? [], 'slug'));
                $hashes = self::settle($hashes, $stored, $item1['write']);
                if ($moving !== null) {
                    $hashes = self::settle($hashes, SourceFields::ofVersion((array) $this->repo->findVersion((int) $moving['id'])), $movingDiff['write']);
                }
            }
            $next = ['fields' => $hashes, 'stand' => $wanted['stand'] !== '' ? $wanted['stand'] : ($written['stand'] ?? '')] + array_diff_key($written, ['open' => 1, 'adopt' => 1, 'basis' => 1]);
            if ($wanted['basis'] !== '') {
                $next['basis'] = $wanted['basis'];
            }
            $this->sources->updateItem($item['id'], $wanted['row'] + ['written' => $next]);
            if ($result['changed'] !== []) {
                $this->downloads->changed($downloadId, 'sync', $userId);
            }
            $result['result'] = $result['changed'] !== [] ? self::UPDATED : self::SAME;

            return $result;
        });
    }

    // ── Archivieren und zurückholen ────────────────────────────────────────

    /** Fehlt das Ziel auf GitHub, kommt der Eintrag ins Archiv und merkt sich seinen Status. Gelöscht wird nie. */
    public function archive(int $downloadId, int $userId = 0): bool
    {
        $sourceId = 0;
        $archived = $this->locked($downloadId, function (?array $item, ?array $row) use ($downloadId, $userId, &$sourceId): bool {
            if ($item === null || $row === null || $item['state'] !== SourceRepository::LINKED || $row['status'] === 'trash') {
                return false;
            }
            $sourceId = (int) $item['source_id'];
            $written = ['fields' => [SourceFields::STATUS => SourceFields::hash(SourceFields::STATUS, 'archived')] + $item['written']['fields']] + array_diff_key($item['written'], ['publish' => 1, 'drafted' => 1, 'keep' => 1, 'back' => 1]);
            $this->sources->updateItem($item['id'], ['state' => SourceRepository::ARCHIVED, 'previous_status' => $row['status'], 'missing_since' => $item['missing_since'] !== '' ? $item['missing_since'] : SourceRepository::now(), 'written' => $written]);
            if ($row['status'] !== 'archived') {
                $this->sources->writeDownload($downloadId, ['status' => 'archived']);
                $this->downloads->changed($downloadId, 'status', $userId);
            }

            return true;
        });
        if ($archived) {
            Hooks::doAction('cms_download_source_entry_archived', $downloadId, $sourceId);
        }

        return $archived;
    }

    /**
     * Holt einen archivierten Eintrag mit seinem alten Status zurück. Hat der Betreiber den Status inzwischen geändert, bleibt seine Wahl.
     *
     * @param string|null $status anderer Status als der gemerkte
     * @param bool $present false = das Ziel fehlt weiter, der Eintrag bleibt trotzdem
     */
    public function restore(int $downloadId, ?string $status = null, bool $present = true, int $userId = 0): bool
    {
        return $this->locked($downloadId, function (?array $item, ?array $row) use ($downloadId, $status, $present, $userId): bool {
            if ($item === null || $row === null || $item['state'] !== SourceRepository::ARCHIVED || $row['status'] === 'trash') {
                return false;
            }
            $own = SourceFields::isOwn(SourceFields::STATUS, $row['status'], $item['written']['fields'][SourceFields::STATUS] ?? null);
            $written = ['fields' => array_diff_key($item['written']['fields'], [SourceFields::STATUS => 1])] + array_diff_key($item['written'], ['back' => 1, 'basis' => 1]);
            if (!$present) {
                $written['keep'] = true;
            }
            $this->sources->updateItem($item['id'], ['state' => SourceRepository::LINKED, 'previous_status' => null, 'written' => $written] + ($present ? ['missing_since' => null] : []));
            $status ??= in_array($item['previous_status'], ['draft', 'published', 'archived'], true) ? $item['previous_status'] : 'draft';
            if (!$own && $status !== $row['status']) {
                $this->sources->writeDownload($downloadId, ['status' => $status] + ($status === 'published' && empty($row['published_at']) ? ['published_at' => SourceRepository::now()] : []));
                $this->downloads->changed($downloadId, 'status', $userId);
            }

            return true;
        });
    }

    // ── Hilfen ─────────────────────────────────────────────────────────────

    /**
     * @template T
     * @param \Closure(Item|null, array<string, mixed>|null): T $work Zuordnung und Download nach der Sperre
     * @return T
     */
    public function locked(int $downloadId, \Closure $work): mixed
    {
        return $this->downloads->transactional(function () use ($downloadId, $work): mixed {
            $item = $this->sources->lockEntry($downloadId);

            return $work($item, $item !== null ? $this->repo->findItem($downloadId) : null);
        });
    }

    /** @param array<string, mixed> $result */
    private static function succeeded(array $result): int
    {
        if (empty($result['success']) || (int) ($result['id'] ?? 0) <= 0) {
            $errors = array_filter((array) ($result['errors'] ?? []), 'is_string');
            throw new SourceException('entry', ['{error}' => (string) (reset($errors) ?: $result['error'] ?? '')]);
        }

        return (int) $result['id'];
    }

    /**
     * Beim Verbinden mit einem vorhandenen Eintrag: Gleiche und leere Felder gehören zum Abgleich, gefüllte dem Betreiber.
     *
     * @param array<string, mixed> $desired
     * @param array<string, mixed> $now
     * @return array<string, string>
     */
    private static function adopt(array $desired, array $now): array
    {
        $hashes = [];
        foreach ($desired as $field => $value) {
            $current = $now[$field] ?? '';
            $hash = SourceFields::hash($field, $current);
            $hashes[$field] = $current === '' || $current === [] || $hash === SourceFields::hash($field, $value) ? $hash : SourceFields::OWN;
        }

        return $hashes;
    }

    /**
     * @param array<string, string> $hashes
     * @param array<string, mixed> $values
     * @param list<string> $fields
     * @return array<string, string>
     */
    private static function settle(array $hashes, array $values, array $fields): array
    {
        return SourceFields::hashes(array_intersect_key($values, array_flip($fields))) + $hashes;
    }

    /**
     * Vorhandene Versionen, deren Nummer zu einem Release passt, gehören danach zu ihm.
     *
     * @param array{name: string, settings: array<string, mixed>, list: array<string, mixed>, latest: array<string, mixed>|null} $releases
     * @param array<int, array<string, mixed>> $known
     * @param list<array<string, mixed>> $versions
     * @return array<int, array<string, mixed>>
     */
    private function adoptReleases(int $itemId, array $releases, array $known, array $versions): array
    {
        $numbers = [];
        foreach ($versions as $version) {
            $numbers[strtolower((string) $version['version'])] = $version;
        }
        $pool = array_column($releases['list']['releases'], null, 'id') + ($releases['latest'] !== null ? [$releases['latest']['id'] => $releases['latest']] : []);
        foreach ($pool as $id => $release) {
            $version = $numbers[strtolower(ReleaseMapper::number($release['tag']))] ?? null;
            if ($version === null || isset($known[$id])) {
                continue;
            }
            unset($numbers[strtolower((string) $version['version'])]);
            $now = SourceFields::ofVersion($version);
            $link = ReleaseMapper::link($release, $releases['settings']);
            $fields = self::adopt(['version' => $now['version']] + ReleaseMapper::fields($release) + ($link !== null ? ['external_url' => $link] : []), $now);
            $this->sources->saveRelease($itemId, $id, ['tag' => $release['tag'], 'version_id' => (int) $version['id'], 'state' => ReleaseMapper::LINKED, 'fields' => $fields, 'published_at' => SourceRepository::now($release['published_at'])]);
        }

        return $this->sources->releases($itemId);
    }
}
