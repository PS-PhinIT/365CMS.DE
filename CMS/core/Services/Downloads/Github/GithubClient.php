<?php
/**
 * Lesender Abruf öffentlicher Repositorys von GitHub (4.5.3).
 *
 * - Abgerufen werden nur fest gebaute Adressen auf `api.github.com` und `raw.githubusercontent.com` (S454-01). Nur das Repository selbst
 *   folgt einer Umleitung, höchstens zweimal und nur innerhalb von `api.github.com` (S454-02).
 * - Das Repository muss die erwartete Kennung haben und `private = false` und `visibility = public` melden, auch mit Schlüssel (S454-03, S454-04).
 * - Der Zugangsschlüssel geht nur an `api.github.com`. Lehnt GitHub ihn ab oder ist er nicht lesbar, endet der Abruf; ohne Schlüssel geht
 *   es nie still weiter (S454-05, S454-06).
 * - Ein Objekt gilt für einen Lauf: höchstens 40 Abfragen über die API, Zeitlimit aus der Restzeit, Schluss bei weniger als 10
 *   verbleibenden Abfragen (S454-14, S454-15).
 *
 * Jeder Fehler ist eine GithubException mit festem Grund. Seitenaufrufe der Website nutzen diese Klasse nie.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 *
 * @phpstan-type Repository array{id: int, name: string, owner: string, repo: string, default_branch: string, description: string, license: string, license_name: string, topics: list<string>, archived: bool, moved: bool}
 * @phpstan-type Branch array{name: string, commit_sha: string, tree_sha: string, committed_at: int, etag: string}
 * @phpstan-type Asset array{id: int, name: string, size: int, url: string}
 * @phpstan-type Release array{id: int, tag: string, name: string, notes: string, prerelease: bool, published_at: int, url: string, zip_url: string, assets: list<Asset>}
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\Http\Client;

if (!defined('ABSPATH')) {
    exit;
}

final class GithubClient
{
    public const MAX_REQUESTS = 40;
    public const RESERVE = 10;
    private const API = 'https://api.github.com/';
    private const RAW = 'https://raw.githubusercontent.com/';
    private const API_VERSION = '2022-11-28';
    /** Allgemeine Kennung: weder Name noch Adresse der Website */
    private const USER_AGENT = '365CMS-Downloads/1.0';
    private const MAX_API_BYTES = 8388608;
    /** Prüfsumme des leeren Baums, in jedem Repository gleich */
    private const EMPTY_TREE = '4b825dc642cb6eb9a060e54bf8d69288fbee4904';
    private const MAX_README_BYTES = 1048576;
    private const MAX_REDIRECTS = 2;
    private const TIMEOUT = 20;
    private const CONNECT_TIMEOUT = 10;
    private const LFS = 'version https://git-lfs.github.com/spec/v1';
    private const LFS_BYTES = 1024;
    /** Frühere Daten stammen aus falsch gestellten Uhren (V45-GH, „Stand“). */
    private const OLDEST_COMMIT = 1104537600;

    private static ?\Closure $sharedFetch = null;

    private readonly GithubRateLimit $limit;
    private ?\CurlShareHandle $connections = null;
    private int $requests = 0;
    private ?int $remaining = null;
    private int $resetAt = 0;

    /**
     * @param string|null $token Zugangsschlüssel oder null
     * @param float|null $deadline Ende des Laufs (Unixzeit mit Bruchteil), null = ohne Ende
     * @param (\Closure(string, array<string, mixed>): array<string, mixed>)|null $fetch Ersatz für Http\Client::get() in Tests
     * @param (\Closure(): float)|null $clock Uhr für Tests
     */
    public function __construct(
        #[\SensitiveParameter] private readonly ?string $token = null,
        private readonly ?float $deadline = null,
        private readonly ?\Closure $fetch = null,
        ?GithubRateLimit $limit = null,
        private readonly int $maxRequests = self::MAX_REQUESTS,
        private readonly ?\Closure $clock = null
    ) {
        $this->limit = $limit ?? new GithubRateLimit(null, $clock);
    }

    /**
     * Mit dem Zugangsschlüssel aus den Einstellungen.
     *
     * @throws GithubException `token_unreadable`: gespeichert, aber nicht lesbar
     */
    public static function configured(?float $deadline = null): self
    {
        return match (GithubToken::state()) {
            GithubToken::NONE => new self(null, $deadline),
            GithubToken::READY => new self(GithubToken::get(), $deadline),
            default => throw new GithubException('token_unreadable'),
        };
    }

    /** Abruf für alle Objekte dieses Prozesses ersetzen, die keinen eigenen haben. Nur für Tests. */
    public static function useFetch(?\Closure $fetch): void
    {
        self::$sharedFetch = $fetch;
    }

    public static function isSha(mixed $sha): bool
    {
        return is_string($sha) && preg_match('/^[0-9a-f]{40}\z/', $sha) === 1;
    }

    /** Prüfsumme, die Git einer Datei mit diesem Inhalt gibt */
    public static function blobSha(string $contents): string
    {
        return sha1('blob ' . strlen($contents) . "\0" . $contents);
    }

    /** Steht im Repository nur ein Verweis auf Git LFS statt der Datei? */
    public static function isLfsPointer(string $contents): bool
    {
        return strlen($contents) <= self::LFS_BYTES && str_starts_with($contents, self::LFS);
    }

    /** Abfragen über die API in diesem Lauf, für den Bericht */
    public function requests(): int
    {
        return $this->requests;
    }

    /** Verbleibende Abfragen bis zur Grenze, null = noch nicht bekannt */
    public function remaining(): ?int
    {
        return $this->remaining;
    }

    // ── Repository, Branch, Adresse ────────────────────────────────────────

    /**
     * Repository lesen und prüfen. Jeder Lauf beginnt damit.
     *
     * @param int $expectedId gespeicherte Kennung, 0 = neue Verbindung
     * @return Repository `name` ist der heutige Name, `moved` heißt: anders als angefragt
     * @throws GithubException `not_found`, `not_public`, `foreign`, `redirect` und alle Gründe eines Abrufs
     */
    public function repository(string $name, int $expectedId = 0): array
    {
        $url = self::API . 'repos/' . self::pathOf($name);
        for ($hop = 0; ; $hop++) {
            $response = $this->request($url, self::MAX_API_BYTES, true);
            $status = (int) ($response['status'] ?? 0);
            if (!in_array($status, [301, 302, 307, 308], true)) {
                break;
            }
            $url = (string) ($response['headers']['location'] ?? '');
            if ($hop >= self::MAX_REDIRECTS || preg_match('~^https://api\.github\.com/(?:repositories/\d+|repos/[A-Za-z0-9_-]+/[A-Za-z0-9._-]+)\z~', $url) !== 1) {
                throw new GithubException('redirect', status: $status);
            }
        }
        $data = $this->decode($response, 'not_found');

        $id = is_int($data['id'] ?? null) ? $data['id'] : 0;
        $current = is_string($data['full_name'] ?? null) ? $data['full_name'] : '';
        $branch = is_string($data['default_branch'] ?? null) ? $data['default_branch'] : '';
        // Zuerst die Sichtbarkeit: Von einem privaten Repository erfährt niemand mehr als das.
        if (($data['private'] ?? null) !== false || ($data['visibility'] ?? null) !== 'public') {
            throw new GithubException('not_public');
        }
        if ($id < 1 || !GithubAddress::isName($current) || !GithubAddress::isPath($branch)) {
            throw new GithubException('invalid_response');
        }
        if (($expectedId > 0 && $id !== $expectedId) || (preg_match('~/repositories/(\d+)\z~', $url, $match) === 1 && (int) $match[1] !== $id)) {
            throw new GithubException('foreign');
        }
        [$owner, $repo] = explode('/', $current);
        $license = is_array($data['license'] ?? null) ? $data['license'] : [];

        return [
            'id' => $id,
            'name' => $current,
            'owner' => $owner,
            'repo' => $repo,
            'default_branch' => $branch,
            'description' => GithubText::line(is_string($data['description'] ?? null) ? $data['description'] : ''),
            'license' => GithubText::license($license),
            'license_name' => GithubText::line(is_string($license['name'] ?? null) ? $license['name'] : '', 100),
            'topics' => GithubText::topics($data['topics'] ?? []),
            'archived' => ($data['archived'] ?? false) === true,
            'moved' => strcasecmp($current, $name) !== 0,
        ];
    }

    /**
     * Eingegebene Adresse auflösen: Repository lesen, Branch und Pfad trennen. Ob es den Pfad gibt, zeigt erst der Baum.
     *
     * @return array{repository: Repository, branch: string, follow_default: bool, folder: string, file: string} `file` nur bei einer Datei, `folder` ist dann ihr Ordner
     * @throws GithubException `address_tag`, `branch_missing` und alle Gründe von repository()
     */
    public function resolve(GithubAddress $address): array
    {
        $repository = $this->repository($address->name());
        if ($address->type === GithubAddress::REPOSITORY) {
            return ['repository' => $repository, 'branch' => $repository['default_branch'], 'follow_default' => true, 'folder' => '', 'file' => ''];
        }
        $name = $repository['name'];
        $first = explode('/', $address->refPath)[0];
        $ref = GithubAddress::splitRef($address->refPath, $this->refs($name, 'heads', $first));
        if ($ref === null) {
            $isTag = GithubAddress::splitRef($address->refPath, $this->refs($name, 'tags', $first)) !== null;
            throw new GithubException($isTag ? 'address_tag' : 'branch_missing', ['{url}' => GithubAddress::repositoryUrl($name), '{branch}' => GithubText::line($first, 100)]);
        }
        $file = $address->type === GithubAddress::FILE ? $ref['path'] : '';
        $folder = $file === '' ? $ref['path'] : (str_contains($file, '/') ? dirname($file) : '');

        return ['repository' => $repository, 'branch' => $ref['branch'], 'follow_default' => false, 'folder' => $folder, 'file' => $file];
    }

    /**
     * @param string $etag gespeicherte Kennung der letzten Antwort
     * @return Branch|null null = unverändert seit `$etag`; `committed_at` ist der Zeitpunkt des Laufs, wenn das Datum nicht stimmen kann
     */
    public function branch(string $name, string $branch, string $etag = ''): ?array
    {
        $response = $this->request(self::API . 'repos/' . self::pathOf($name) . '/branches/' . rawurlencode($branch), self::MAX_API_BYTES, true, $etag);
        if (($response['status'] ?? 0) === 304 && $etag !== '') {
            return null;
        }
        $missing = ['{branch}' => GithubText::line($branch, 100)];
        // Für umbenannte Branches antwortet GitHub mit einer Umleitung. Den neuen Namen wählt der Betreiber.
        if (($response['status'] ?? 0) === 301) {
            throw new GithubException('branch_missing', $missing, 0, 301);
        }
        $data = $this->decode($response, 'branch_missing', $missing);
        if (($data['name'] ?? null) !== $branch) {
            throw new GithubException('branch_missing', $missing);
        }
        $commit = $data['commit'] ?? null;
        $sha = is_array($commit) ? ($commit['sha'] ?? null) : null;
        $tree = is_array($commit) ? ($commit['commit']['tree']['sha'] ?? null) : null;
        if (!self::isSha($sha) || !self::isSha($tree)) {
            throw new GithubException('invalid_response');
        }

        return ['name' => $branch, 'commit_sha' => $sha, 'tree_sha' => $tree, 'committed_at' => $this->commitTime($commit['commit']['committer']['date'] ?? null), 'etag' => self::etag($response)];
    }

    // ── Baum und Dateien ───────────────────────────────────────────────────

    /**
     * Inhalt des Unterordners, sonst des ganzen Repositorys. Ist der ganze Baum zu groß, liest der Abruf nur den Unterordner.
     *
     * @throws GithubException `tree_incomplete`, `path_missing`
     */
    public function tree(string $name, string $treeSha, string $subPath = ''): GithubTree
    {
        if (!self::isSha($treeSha) || ($subPath !== '' && !GithubAddress::isPath($subPath))) {
            throw new GithubException('path_missing');
        }
        $entries = $this->treeEntries($name, $treeSha, true);
        if ($entries !== null) {
            return self::part($treeSha, $subPath, $entries);
        }
        if ($subPath === '') {
            throw new GithubException('tree_incomplete');
        }

        $sha = $treeSha;
        foreach (explode('/', $subPath) as $part) {
            $level = $this->treeEntries($name, $sha, false) ?? throw new GithubException('tree_incomplete');
            if (($level[$part][0] ?? '') !== GithubTree::FOLDER) {
                throw new GithubException('path_missing');
            }
            $sha = $level[$part][2];
        }
        $entries = $this->treeEntries($name, $sha, true) ?? throw new GithubException('tree_incomplete');
        $full = [];
        foreach ($entries as $path => $entry) {
            $full[$subPath . '/' . $path] = $entry;
        }

        return new GithubTree($treeSha, $subPath, $sha, $full);
    }

    /**
     * README zum gelesenen Commit
     *
     * @param array{path: string, size: int, sha: string, kind: string} $entry aus GithubTree::readme()
     */
    public function readme(string $name, string $commitSha, array $entry): string
    {
        return $this->file($name, $commitSha, $entry, self::MAX_README_BYTES);
    }

    /**
     * Bild zum gelesenen Commit, Art aus dem Inhalt. Pixelgrenze und Ablage prüft der Weg in die Medienverwaltung.
     *
     * @param array{path: string, size: int, sha: string, kind: string} $entry aus dem gespeicherten Baum
     * @return array{contents: string, mime: string}
     * @throws GithubException `lfs`, `image_type`, `too_large`, `checksum`
     */
    public function image(string $name, string $commitSha, array $entry): array
    {
        $contents = $this->file($name, $commitSha, $entry, GithubTree::MAX_IMAGE_BYTES);
        if (self::isLfsPointer($contents)) {
            throw new GithubException('lfs');
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/avif'], true)) {
            throw new GithubException('image_type');
        }

        return ['contents' => $contents, 'mime' => $mime];
    }

    /**
     * Liegt die Datei in Git LFS? Dann führt ein direkter Download nur zur Zeigerdatei. Größere Dateien kosten keinen Abruf.
     *
     * @param array{path: string, size: int, sha: string, kind: string} $entry
     */
    public function isLfs(string $name, string $commitSha, array $entry): bool
    {
        return $entry['size'] > strlen(self::LFS) && $entry['size'] <= self::LFS_BYTES && self::isLfsPointer($this->file($name, $commitSha, $entry, self::LFS_BYTES));
    }

    /**
     * Datei zum gelesenen Commit; ihr Inhalt muss zur Prüfsumme aus dem Baum passen.
     *
     * @param array{path: string, size: int, sha: string, kind: string} $entry
     */
    public function file(string $name, string $commitSha, array $entry, int $maxBytes): string
    {
        if ($entry['kind'] !== GithubTree::FILE || !self::isSha($commitSha) || !GithubAddress::isPath($entry['path'])) {
            throw new GithubException('file_missing');
        }
        if ($entry['size'] > $maxBytes) {
            throw new GithubException('file_too_large');
        }
        $response = $this->request(self::RAW . self::pathOf($name) . '/' . $commitSha . '/' . GithubAddress::encodePath($entry['path']), $maxBytes, false);
        $this->assertSuccess($response, 'file_missing', [], 'file_too_large');
        $contents = (string) ($response['body'] ?? '');
        if (!hash_equals($entry['sha'], self::blobSha($contents))) {
            throw new GithubException('checksum');
        }

        return $contents;
    }

    // ── Releases ───────────────────────────────────────────────────────────

    /**
     * Veröffentlichte Releases, neueste zuerst. Unveröffentlichte kommen nie zurück (S454-17).
     *
     * `size` ist die Länge der gelesenen Seite: 30, bei zu großer Antwort 10, sonst 0 (keine Liste). Kürzer als 30 nennt der Bericht.
     * `complete` heißt: Die Seite enthält alle Releases. `oldest` ist das früheste Datum der Seite, für die Frage, was fehlt.
     *
     * @return array{releases: list<Release>, size: int, complete: bool, oldest: int, etag: string}|null null = unverändert seit `$etag`
     */
    public function releases(string $name, string $etag = ''): ?array
    {
        foreach ([30, 10] as $size) {
            try {
                $response = $this->request(self::API . 'repos/' . self::pathOf($name) . '/releases?per_page=' . $size, self::MAX_API_BYTES, true, $size === 30 ? $etag : '');
                if (($response['status'] ?? 0) === 304 && $etag !== '') {
                    return null;
                }
                $data = $this->decode($response, 'not_found');
            } catch (GithubException $e) {
                if ($e->reason === 'too_large') {
                    continue;
                }
                throw $e;
            }
            if (!array_is_list($data)) {
                throw new GithubException('invalid_response');
            }
            $releases = array_values(array_filter(array_map(static fn (mixed $release): ?array => self::release($name, $release), $data)));
            usort($releases, static fn (array $a, array $b): int => $b['published_at'] <=> $a['published_at'] ?: $b['id'] <=> $a['id']);

            return ['releases' => $releases, 'size' => $size, 'complete' => count($data) < $size, 'oldest' => $releases === [] ? 0 : min(array_column($releases, 'published_at')), 'etag' => $size === 30 ? self::etag($response) : ''];
        }

        return ['releases' => [], 'size' => 0, 'complete' => false, 'oldest' => 0, 'etag' => ''];
    }

    /**
     * Release, das GitHub als neuestes nennt; Vorabversionen zählen dort nie.
     *
     * @return Release|null null = kein Release
     */
    public function latestRelease(string $name): ?array
    {
        $response = $this->request(self::API . 'repos/' . self::pathOf($name) . '/releases/latest', self::MAX_API_BYTES, true);

        return ($response['status'] ?? 0) === 404 ? null : self::release($name, $this->decode($response, 'not_found'));
    }

    /** @return Release|null */
    private static function release(string $name, mixed $data): ?array
    {
        $published = is_array($data) && is_string($data['published_at'] ?? null) ? (int) strtotime($data['published_at']) : 0;
        if ($published <= 0 || ($data['draft'] ?? null) !== false || !is_int($data['id'] ?? null) || $data['id'] < 1
            || !is_string($data['tag_name'] ?? null) || !GithubAddress::isPath($data['tag_name']) || mb_strlen($data['tag_name']) > 255
        ) {
            return null;
        }
        $tag = $data['tag_name'];
        $base = '~^https://github\.com/' . preg_quote($name, '~') . '/releases/';
        $page = is_string($data['html_url'] ?? null) && preg_match($base . 'tag/[^?#\s\\\\<>"]+\z~i', $data['html_url']) === 1 ? $data['html_url'] : GithubAddress::releasesUrl($name) . '/tag/' . GithubAddress::encodePath($tag);
        $assets = [];
        foreach (array_slice(is_array($data['assets'] ?? null) ? $data['assets'] : [], 0, 200) as $asset) {
            if (is_array($asset) && is_int($asset['id'] ?? null) && is_string($asset['name'] ?? null) && ($asset['state'] ?? 'uploaded') === 'uploaded'
                && is_string($asset['browser_download_url'] ?? null) && preg_match($base . 'download/[^?#\s\\\\<>"]+\z~i', $asset['browser_download_url']) === 1
            ) {
                $assets[] = ['id' => $asset['id'], 'name' => GithubText::line($asset['name'], 255), 'size' => max(0, (int) ($asset['size'] ?? 0)), 'url' => $asset['browser_download_url']];
            }
        }

        return [
            'id' => $data['id'],
            'tag' => $tag,
            'name' => GithubText::line(is_string($data['name'] ?? null) ? $data['name'] : '', 200),
            'notes' => GithubText::notes(is_string($data['body'] ?? null) ? $data['body'] : ''),
            'prerelease' => ($data['prerelease'] ?? false) === true,
            'published_at' => $published,
            'url' => $page,
            'zip_url' => GithubAddress::tagZipUrl($name, $tag),
            'assets' => $assets,
        ];
    }

    // ── Abruf ──────────────────────────────────────────────────────────────

    /**
     * @param bool $api true: api.github.com mit Schlüssel und Zählung, false: Datei ohne Schlüssel
     * @return array<string, mixed> Antwort von Http\Client; Umleitungen und Fehlerstatus bewertet der Aufrufer
     */
    private function request(string $url, int $maxBytes, bool $api, string $etag = ''): array
    {
        $blocked = $this->limit->blockedUntil();
        if ($blocked > 0) {
            throw new GithubException('limit', [], $blocked);
        }
        if ($api && $this->remaining !== null && $this->remaining < self::RESERVE && $this->resetAt > $this->now()) {
            throw new GithubException('reserve', [], $this->resetAt);
        }
        if ($api && $this->requests >= $this->maxRequests) {
            throw new GithubException('requests');
        }
        $timeout = self::TIMEOUT;
        if ($this->deadline !== null) {
            $timeout = min($timeout, (int) floor($this->deadline - $this->now()));
            if ($timeout < 1) {
                throw new GithubException('time');
            }
        }

        $headers = [];
        if ($api) {
            $this->requests++;
            $headers = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: ' . self::API_VERSION];
            if ($this->token !== null) {
                $headers[] = 'Authorization: Bearer ' . $this->token;
            }
            if (preg_match('~^(?:W/)?"[\x21\x23-\x7E]{1,200}"\z~', $etag) === 1) {
                $headers[] = 'If-None-Match: ' . $etag;
            }
        }
        $options = [
            'userAgent' => self::USER_AGENT,
            'timeout' => $timeout,
            'connectTimeout' => min(self::CONNECT_TIMEOUT, $timeout),
            'maxBytes' => $maxBytes,
            'headers' => $headers,
            'share' => $this->connections(),
        ];
        $fetch = $this->fetch ?? self::$sharedFetch;
        $response = $fetch !== null ? $fetch($url, $options) : Client::getInstance()->get($url, $options);
        $response['headers'] = array_change_key_case((array) ($response['headers'] ?? []));

        $remaining = (string) ($response['headers']['x-ratelimit-remaining'] ?? '');
        if ($api && ctype_digit($remaining)) {
            $this->remaining = (int) $remaining;
            $this->resetAt = (int) ($response['headers']['x-ratelimit-reset'] ?? 0);
        }
        $blocked = $this->limit->observe($response);
        if ($blocked > 0) {
            throw new GithubException('limit', [], $blocked, (int) $response['status']);
        }
        if ($api && ($response['status'] ?? 0) === 401) {
            throw new GithubException($this->token !== null ? 'token' : 'forbidden', [], 0, 401);
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $response
     * @param array<string, string> $replace
     * @return array<mixed>
     */
    private function decode(array $response, string $missing, array $replace = []): array
    {
        $this->assertSuccess($response, $missing, $replace);
        $data = json_decode((string) ($response['body'] ?? ''), true, 64);
        if (!is_array($data)) {
            throw new GithubException('invalid_response');
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $response
     * @param string $missing Grund bei 404
     * @param array<string, string> $replace
     */
    private function assertSuccess(array $response, string $missing, array $replace = [], string $tooLarge = 'too_large'): void
    {
        $status = (int) ($response['status'] ?? 0);
        $body = substr((string) ($response['body'] ?? ''), 0, 4000);
        $reason = match (true) {
            $status === 404 => $missing,
            $status === 403 => 'forbidden',
            $status === 451 => 'blocked',
            $status === 409 => 'empty_repository',
            $status === 410, $status === 400 && preg_match('/api[ -]?version/i', $body) === 1 => 'api_version',
            $status >= 500 => 'server',
            $status >= 300, $status > 0 && $status < 200 => 'unexpected',
            $status > 0 && ($response['tooLarge'] ?? false) === true => $tooLarge,
            $status === 0 || ($response['success'] ?? false) !== true => 'network',
            default => '',
        };
        if ($reason !== '') {
            throw new GithubException($reason, $replace, 0, $status);
        }
    }

    /**
     * @return list<string> Namen von Branches oder Tags, die mit `$prefix` anfangen
     */
    private function refs(string $name, string $type, string $prefix): array
    {
        $data = $this->decode($this->request(self::API . 'repos/' . self::pathOf($name) . '/git/matching-refs/' . $type . '/' . rawurlencode($prefix), self::MAX_API_BYTES, true), 'not_found');
        $names = [];
        foreach ($data as $ref) {
            if (is_array($ref) && is_string($ref['ref'] ?? null) && str_starts_with($ref['ref'], 'refs/' . $type . '/')) {
                $names[] = substr($ref['ref'], strlen('refs/' . $type . '/'));
            }
        }

        return $names;
    }

    /** @return array<int|string, array{0: string, 1: int, 2: string}>|null null = unvollständig oder zu groß */
    private function treeEntries(string $name, string $sha, bool $recursive): ?array
    {
        try {
            $data = $this->decode($this->request(self::API . 'repos/' . self::pathOf($name) . '/git/trees/' . $sha . ($recursive ? '?recursive=1' : ''), self::MAX_API_BYTES, true), 'invalid_response');
        } catch (GithubException $e) {
            if ($e->reason === 'too_large') {
                return null;
            }
            throw $e;
        }
        if (!is_array($data['tree'] ?? null) || !is_bool($data['truncated'] ?? null)) {
            throw new GithubException('invalid_response');
        }
        // S454-02: Ein fremder oder grundlos leerer Baum sähe aus, als wäre auf GitHub alles gelöscht.
        if (($data['sha'] ?? null) !== $sha || ($data['tree'] === [] && !$data['truncated'] && $sha !== self::EMPTY_TREE)) {
            throw new GithubException('invalid_response');
        }
        if ($data['truncated']) {
            return null;
        }
        $entries = [];
        foreach ($data['tree'] as $entry) {
            $kind = is_array($entry) ? GithubTree::kind((string) ($entry['mode'] ?? ''), (string) ($entry['type'] ?? '')) : null;
            if ($kind === null || !is_string($entry['path'] ?? null) || !self::isSha($entry['sha'] ?? null)) {
                throw new GithubException('invalid_response');
            }
            // Namen mit Rückstrich oder Steuerzeichen sind in Git möglich, als Link aber nicht zuverlässig.
            if (GithubAddress::isPath($entry['path'])) {
                $entries[$entry['path']] = [$kind, max(0, (int) ($entry['size'] ?? 0)), $entry['sha']];
            }
        }

        return $entries;
    }

    /** @param array<int|string, array{0: string, 1: int, 2: string}> $entries */
    private static function part(string $treeSha, string $subPath, array $entries): GithubTree
    {
        if ($subPath === '') {
            return new GithubTree($treeSha, '', $treeSha, $entries);
        }
        if (($entries[$subPath][0] ?? '') !== GithubTree::FOLDER) {
            throw new GithubException('path_missing');
        }

        return new GithubTree($treeSha, $subPath, $entries[$subPath][2], array_filter($entries, static fn (int|string $path): bool => str_starts_with((string) $path, $subPath . '/'), ARRAY_FILTER_USE_KEY));
    }

    private function commitTime(mixed $date): int
    {
        $time = is_string($date) ? (int) strtotime($date) : 0;
        $now = (int) $this->now();

        return $time >= self::OLDEST_COMMIT && $time <= $now ? $time : $now;
    }

    /** @param array<string, mixed> $response */
    private static function etag(array $response): string
    {
        $etag = (string) ($response['headers']['etag'] ?? '');

        return strlen($etag) <= 200 ? $etag : '';
    }

    private static function pathOf(string $name): string
    {
        return GithubAddress::isName($name) ? GithubAddress::encodePath($name) : throw new GithubException('not_found');
    }

    /** Eine Verbindung je Server für den ganzen Lauf */
    private function connections(): ?\CurlShareHandle
    {
        if ($this->connections === null && function_exists('curl_share_init') && defined('CURL_LOCK_DATA_CONNECT')) {
            $this->connections = curl_share_init();
            curl_share_setopt($this->connections, CURLSHOPT_SHARE, CURL_LOCK_DATA_CONNECT);
        }

        return $this->connections;
    }

    /** @return array<string, mixed> ohne Zugangsschlüssel */
    public function __debugInfo(): array
    {
        return ['token' => $this->token !== null, 'requests' => $this->requests, 'remaining' => $this->remaining];
    }

    private function now(): float
    {
        return $this->clock !== null ? ($this->clock)() : microtime(true);
    }
}
