<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class DocumentationGithubWorkspace
{
    public function __construct(
        public readonly string $stagingDir,
        public readonly string $backupDir
    ) {
    }
}

/**
 * Lädt den Ordner DOC/ eines GitHub-Repositorys (4.3.11; vorher das Archiv des ganzen Repositorys).
 *
 * Ablauf: Commit des Branches → Dateiliste von DOC/ (GitHub-API) → einzelne Dateien dieses Commits. Jede Datei muss zu
 * der Blob-Prüfsumme aus der Dateiliste passen; unveränderte lokale Dateien werden übernommen statt neu geladen. Geladen
 * werden nur Markdown und CSV: DOC/ kann im Webroot liegen, andere Dateitypen öffnet die Ansicht auf GitHub.
 */
final class DocumentationGithubSync
{
    public const STATE_FILE = '.sync.json';

    private const GITHUB_API_HOST = 'api.github.com';
    private const DOCUMENT_EXTENSIONS = ['md', 'csv'];
    private const MAX_DOC_FILES = 2500;
    private const MAX_API_RESPONSE_BYTES = 8 * 1024 * 1024;
    private const MAX_DOC_FILE_BYTES = 5 * 1024 * 1024;
    private const MAX_LOG_VALUE_LENGTH = 240;
    /** Danach wird der erreichte Stand übernommen; der nächste Aufruf lädt nur den Rest. */
    private const DOWNLOAD_SECONDS = 40.0;

    private ?\CurlShareHandle $connections = null;

    public function __construct(
        private readonly string $repoRoot,
        private readonly string $docsRoot,
        private readonly string $githubZipUrl,
        private readonly DocumentationSyncFilesystem $filesystem,
        /** Ersatz für den HTTP-Client in Tests: fn(string $url, array $options): array */
        private readonly ?Closure $httpGet = null
    ) {
    }

    /**
     * @return array{success: bool, message?: string, error?: string}
     */
    public function sync(): array
    {
        $workspace = new DocumentationGithubWorkspace(
            $this->repoRoot . DIRECTORY_SEPARATOR . 'DOC.__sync_' . bin2hex(random_bytes(4)),
            $this->repoRoot . DIRECTORY_SEPARATOR . 'DOC.__backup_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3))
        );

        try {
            $this->assertDocsRootLocation();
            $this->assertWorkingPaths($workspace);
            $this->openConnections();

            $source = self::parseRepository($this->githubZipUrl);
            $commit = $this->fetchCommitSha($source);
            $entries = $this->fetchDocEntries($source, $commit);
            $result = $this->buildSnapshot($workspace, $source, $commit, $entries);

            if ($result['loaded'] > 0 || $result['removed'] > 0) {
                $this->activateDocsSnapshot($workspace);
            } else {
                $this->writeState($this->docsRoot, $commit, 0);
            }

            $total = count($entries);
            $this->logSuccess('documentation.sync.github.completed', 'DOC-Sync von GitHub abgeschlossen.', [
                'source' => $this->sanitizeUrlForLog($this->githubZipUrl),
                'commit' => $commit,
                'documents' => $total,
                ...$result,
            ]);

            return ['success' => true, 'message' => $this->successMessage($result, $total, $commit)];
        } catch (Throwable $e) {
            return $this->failResult($e);
        } finally {
            $this->connections = null;
            if (is_dir($workspace->stagingDir)) {
                $this->filesystem->deleteDirectory($workspace->stagingDir);
            }
            if (is_dir($workspace->backupDir) && is_dir($this->docsRoot)) {
                $this->filesystem->deleteDirectory($workspace->backupDir);
            }
        }
    }

    /**
     * Stand des letzten Syncs.
     *
     * @return array{commit: string, synced_at: int, open: int}|null
     */
    public static function readState(string $docsRoot): ?array
    {
        $file = $docsRoot . DIRECTORY_SEPARATOR . self::STATE_FILE;
        $state = is_file($file) ? json_decode((string) @file_get_contents($file, false, null, 0, 4096), true) : null;
        if (!is_array($state) || preg_match('/^[0-9a-f]{40}$/', (string) ($state['commit'] ?? '')) !== 1) {
            return null;
        }

        return [
            'commit' => (string) $state['commit'],
            'synced_at' => max(0, (int) ($state['synced_at'] ?? 0)),
            'open' => max(0, (int) ($state['open'] ?? 0)),
        ];
    }

    /**
     * Repository und Branch aus der Archivadresse (CMS_DOCS_SYNC_ZIP_URL).
     *
     * @return array{owner: string, repo: string, ref: string}
     */
    public static function parseRepository(string $url): array
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $segments = explode('/', trim((string) ($parts['path'] ?? ''), '/'));
        $source = null;

        if (is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && !isset($parts['query']) && !isset($parts['fragment']) && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port'])
        ) {
            if ($host === 'codeload.github.com' && array_slice($segments, 2, 3) === ['zip', 'refs', 'heads']) {
                $source = ['owner' => $segments[0], 'repo' => $segments[1], 'ref' => implode('/', array_slice($segments, 5))];
            } elseif ($host === 'github.com' && ($segments[2] ?? '') === 'zipball') {
                $source = ['owner' => $segments[0], 'repo' => $segments[1], 'ref' => implode('/', array_slice($segments, 3))];
            }
        }

        if ($source === null
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $source['owner']) !== 1
            || preg_match('/^[A-Za-z0-9._-]+$/', $source['repo']) !== 1 || trim($source['repo'], '.') === ''
            || preg_match('~^[A-Za-z0-9_-][A-Za-z0-9._-]*(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$~', $source['ref']) !== 1
        ) {
            throw new RuntimeException('Die GitHub-Adresse für den Doku-Sync ist ungültig konfiguriert (CMS_DOCS_SYNC_ZIP_URL).');
        }

        return $source;
    }

    /**
     * @param array{owner: string, repo: string, ref: string} $source
     * @param array<string, array{size: int, sha: string}> $entries
     * @return array{loaded: int, unchanged: int, removed: int, open: int}
     */
    private function buildSnapshot(DocumentationGithubWorkspace $workspace, array $source, string $commit, array $entries): array
    {
        if (!$this->filesystem->ensureDirectory($workspace->stagingDir)) {
            throw new RuntimeException('Das Arbeitsverzeichnis für den Doku-Sync konnte nicht angelegt werden.');
        }

        @set_time_limit((int) self::DOWNLOAD_SECONDS + 60);
        $deadline = microtime(true) + self::DOWNLOAD_SECONDS;
        $result = ['loaded' => 0, 'unchanged' => 0, 'removed' => 0, 'open' => 0];

        foreach ($entries as $path => $entry) {
            $contents = $this->readLocalDocument($path);
            if ($contents !== null && self::blobSha($contents) === $entry['sha']) {
                $result['unchanged']++;
            } elseif (microtime(true) >= $deadline) {
                $result['open']++;
                if ($contents === null) {
                    continue;
                }
            } else {
                $contents = $this->downloadDocument($source, $commit, $path, $entry);
                $result['loaded']++;
            }

            $target = $workspace->stagingDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
            if (!$this->filesystem->writeFile($target, $contents)) {
                throw new RuntimeException('Eine Datei der Dokumentation konnte nicht geschrieben werden.');
            }
        }

        if ($result['loaded'] === 0 && $result['open'] > 0) {
            throw new RuntimeException('GitHub antwortet zu langsam. Bitte später erneut versuchen.');
        }

        $result['removed'] = count(array_diff($this->localFiles(), array_keys($entries)));
        $this->writeState($workspace->stagingDir, $commit, $result['open']);

        return $result;
    }

    /** @return list<string> Dateien im vorhandenen DOC/ (ohne den Stand des letzten Syncs) */
    private function localFiles(): array
    {
        if (!is_dir($this->docsRoot)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->docsRoot, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $item) {
            $path = str_replace('\\', '/', substr($item->getPathname(), strlen(rtrim($this->docsRoot, '\\/')) + 1));
            if ($path !== self::STATE_FILE) {
                $files[] = $path;
            }
        }

        return $files;
    }

    private function readLocalDocument(string $path): ?string
    {
        $file = $this->docsRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        if (!is_file($file) || is_link($file) || !is_readable($file) || (int) filesize($file) > self::MAX_DOC_FILE_BYTES) {
            return null;
        }

        $contents = file_get_contents($file);

        return is_string($contents) ? $contents : null;
    }

    private function writeState(string $directory, string $commit, int $open): void
    {
        $this->filesystem->writeFile(
            $directory . DIRECTORY_SEPARATOR . self::STATE_FILE,
            (string) json_encode(['commit' => $commit, 'synced_at' => time(), 'open' => $open])
        );
    }

    /** @param array{owner: string, repo: string, ref: string} $source */
    private function fetchCommitSha(array $source): string
    {
        $payload = $this->requestApi($source, 'git/ref/heads/' . self::encodePath($source['ref']));
        $sha = strtolower((string) ($payload['object']['sha'] ?? ''));
        if (!$this->isValidGithubTreeSha($sha)) {
            throw new RuntimeException('GitHub hat keinen gültigen Stand für den Branch geliefert.');
        }

        return $sha;
    }

    /**
     * @param array{owner: string, repo: string, ref: string} $source
     * @return array<string, array{size: int, sha: string}> Pfad unterhalb von DOC/ → Größe und Blob-Prüfsumme
     */
    private function fetchDocEntries(array $source, string $commit): array
    {
        $docTree = '';
        foreach ((array) ($this->requestApi($source, 'git/trees/' . $commit)['tree'] ?? []) as $entry) {
            if (is_array($entry) && ($entry['path'] ?? '') === 'DOC' && ($entry['type'] ?? '') === 'tree') {
                $docTree = strtolower((string) ($entry['sha'] ?? ''));
            }
        }
        if (!$this->isValidGithubTreeSha($docTree)) {
            throw new RuntimeException('Der Ordner DOC wurde im GitHub-Repository nicht gefunden.');
        }

        return self::documentEntries($this->requestApi($source, 'git/trees/' . $docTree . '?recursive=1'));
    }

    /**
     * Prüft die Dateiliste der GitHub-API; Unterordner, versteckte Dateien, Symlinks und andere Dateitypen entfallen.
     *
     * @param array<string, mixed> $payload
     * @return array<string, array{size: int, sha: string}>
     */
    private static function documentEntries(array $payload): array
    {
        if (!is_array($payload['tree'] ?? null) || ($payload['truncated'] ?? false) === true) {
            throw new RuntimeException('GitHub hat keine vollständige Dateiliste der Dokumentation geliefert.');
        }

        $entries = [];
        foreach ($payload['tree'] as $entry) {
            $path = is_array($entry) ? (string) ($entry['path'] ?? '') : '';
            if ($path === '' || ($entry['type'] ?? '') !== 'blob' || !in_array($entry['mode'] ?? '', ['100644', '100755'], true)
                || !in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::DOCUMENT_EXTENSIONS, true)
            ) {
                continue;
            }

            $size = (int) ($entry['size'] ?? -1);
            $sha = strtolower((string) ($entry['sha'] ?? ''));
            if (preg_match('~[\x00-\x1F\x7F\\\\:*?"<>|]~', $path) === 1 || preg_match('~(?:^|/)(?:\.|/|$)~', $path) === 1
                || $size < 0 || $size > self::MAX_DOC_FILE_BYTES || preg_match('/^[0-9a-f]{40}$/', $sha) !== 1
            ) {
                throw new RuntimeException('Die Dateiliste von GitHub enthält einen unzulässigen Eintrag.');
            }

            $entries[$path] = ['size' => $size, 'sha' => $sha];
        }

        if ($entries === [] || count($entries) > self::MAX_DOC_FILES) {
            throw new RuntimeException('GitHub hat keine verwertbare Dateiliste der Dokumentation geliefert.');
        }
        ksort($entries, SORT_STRING);

        return $entries;
    }

    /**
     * @param array{owner: string, repo: string, ref: string} $source
     * @param array{size: int, sha: string} $entry
     */
    private function downloadDocument(array $source, string $commit, string $path, array $entry): string
    {
        $url = 'https://raw.githubusercontent.com/' . rawurlencode($source['owner']) . '/' . rawurlencode($source['repo'])
            . '/' . $commit . '/DOC/' . self::encodePath($path);

        $response = [];
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $response = $this->request($url, self::MAX_DOC_FILE_BYTES);
            if (($response['success'] ?? false) === true) {
                break;
            }
        }
        if (($response['success'] ?? false) !== true) {
            throw new RuntimeException($this->describeFailure($response));
        }

        $contents = (string) ($response['body'] ?? '');
        if (strlen($contents) !== $entry['size'] || self::blobSha($contents) !== $entry['sha']) {
            throw new RuntimeException('Eine geladene Datei passt nicht zur Prüfsumme von GitHub.');
        }

        return $contents;
    }

    /**
     * @param array{owner: string, repo: string, ref: string} $source
     * @return array<string, mixed>
     */
    private function requestApi(array $source, string $path): array
    {
        $response = $this->request(
            'https://' . self::GITHUB_API_HOST . '/repos/' . rawurlencode($source['owner']) . '/' . rawurlencode($source['repo']) . '/' . $path,
            self::MAX_API_RESPONSE_BYTES,
            ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28']
        );
        if (($response['success'] ?? false) !== true) {
            throw new RuntimeException($this->describeFailure($response));
        }

        $payload = json_decode((string) ($response['body'] ?? ''), true);
        if (!is_array($payload)) {
            throw new RuntimeException('GitHub hat keine gültige Antwort geliefert.');
        }

        return $payload;
    }

    /**
     * @param list<string> $headers
     * @return array<string, mixed>
     */
    private function request(string $url, int $maxBytes, array $headers = []): array
    {
        $options = [
            'userAgent' => '365CMS-DocumentationSync/1.0',
            'timeout' => 20,
            'connectTimeout' => 10,
            'maxBytes' => $maxBytes,
            'headers' => $headers,
            'share' => $this->connections,
        ];

        return $this->httpGet !== null ? ($this->httpGet)($url, $options) : \CMS\Http\Client::getInstance()->get($url, $options);
    }

    /** Eine Verbindung für alle Dateien: ohne sie kostet jede Datei einen eigenen TLS-Aufbau. */
    private function openConnections(): void
    {
        if (function_exists('curl_share_init') && defined('CURL_LOCK_DATA_CONNECT')) {
            $this->connections = curl_share_init();
            curl_share_setopt($this->connections, CURLSHOPT_SHARE, CURL_LOCK_DATA_CONNECT);
        }
    }

    /** @param array<string, mixed> $response */
    private function describeFailure(array $response): string
    {
        $status = (int) ($response['status'] ?? 0);

        return match (true) {
            $status === 403, $status === 429 => 'GitHub nimmt gerade keine weiteren Abfragen von diesem Server an (höchstens 60 je Stunde). Bitte später erneut versuchen.',
            $status === 404 => 'Repository oder Branch wurde auf GitHub nicht gefunden.',
            $status === 0 => 'GitHub ist von diesem Server aus nicht erreichbar.',
            $status >= 200 && $status < 300 => 'Die Antwort von GitHub wurde verworfen: ' . $this->sanitizeLogString((string) ($response['error'] ?? 'unbekannter Grund'), 160),
            default => 'GitHub antwortete mit Status ' . $status . '.',
        };
    }

    /** @param array{loaded: int, unchanged: int, removed: int, open: int} $result */
    private function successMessage(array $result, int $total, string $commit): string
    {
        $revision = ' (Stand ' . substr($commit, 0, 7) . ')';
        if ($result['open'] > 0) {
            return ($total - $result['open']) . ' von ' . $total . ' Dokumenten geladen' . $revision . '. Bitte noch einmal laden, um die übrigen zu holen.';
        }
        if ($result['loaded'] === 0 && $result['removed'] === 0) {
            return 'Die Dokumentation ist aktuell: ' . $total . ' Dokumente' . $revision . '.';
        }

        return 'Dokumentation von GitHub geladen: ' . $total . ' Dokumente' . $revision . ', davon ' . $result['loaded'] . ' neu oder geändert'
            . ($result['removed'] > 0 ? ', ' . $result['removed'] . ' entfernt' : '') . '.';
    }

    private static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private static function blobSha(string $contents): string
    {
        return sha1('blob ' . strlen($contents) . "\0" . $contents);
    }

    private function assertWorkingPaths(DocumentationGithubWorkspace $workspace): void
    {
        $repoRoot = rtrim((string) realpath($this->repoRoot), '\\/');
        foreach ([$workspace->stagingDir, $workspace->backupDir] as $path) {
            if ($repoRoot === '' || !$this->isPathInsideRoot($path, $repoRoot) || is_link($path)) {
                throw new RuntimeException('Arbeitsverzeichnisse für den Doku-Sync konnten nicht sicher aufgelöst werden.');
            }
        }
    }

    /** @return array{success: bool, error: string} */
    private function failResult(Throwable $exception): array
    {
        $reason = $exception instanceof RuntimeException ? $exception->getMessage() : 'Bitte Logs prüfen.';
        $context = [
            'source' => $this->sanitizeUrlForLog($this->githubZipUrl),
            'exception' => $exception::class,
            'message' => $this->sanitizeLogString($exception->getMessage(), self::MAX_LOG_VALUE_LENGTH),
        ];

        \CMS\Logger::instance()->withChannel('admin.documentation')->error('DOC-Sync von GitHub fehlgeschlagen.', $context);
        \CMS\AuditLogger::instance()->log(
            \CMS\AuditLogger::CAT_SYSTEM,
            'documentation.sync.github.failed',
            'DOC-Sync von GitHub fehlgeschlagen.',
            'documentation',
            null,
            $context,
            'error'
        );

        return ['success' => false, 'error' => 'Die Dokumentation konnte nicht geladen werden. ' . $reason];
    }

    private function activateDocsSnapshot(DocumentationGithubWorkspace $workspace): void
    {
        $hadExistingDocs = is_dir($this->docsRoot);
        if ($hadExistingDocs && !$this->filesystem->renamePath($this->docsRoot, $workspace->backupDir, 'Der bestehende lokale /DOC-Ordner konnte nicht gesichert werden.')) {
            throw new RuntimeException('Der bestehende lokale /DOC-Ordner konnte nicht gesichert werden.');
        }

        if (!$this->filesystem->renamePath($workspace->stagingDir, $this->docsRoot, 'Der neue /DOC-Stand konnte nicht aktiviert werden.')) {
            if ($hadExistingDocs && is_dir($workspace->backupDir)) {
                $this->filesystem->renamePath($workspace->backupDir, $this->docsRoot, 'Der gesicherte /DOC-Ordner konnte nach fehlgeschlagener Aktivierung nicht wiederhergestellt werden.');
            }

            throw new RuntimeException('Der neue /DOC-Stand konnte nicht aktiviert werden.');
        }

        if ($hadExistingDocs && is_dir($workspace->backupDir)) {
            $this->filesystem->deleteDirectory($workspace->backupDir);
        }
    }

    private function isValidGithubTreeSha(string $sha): bool
    {
        return preg_match('/^[0-9a-f]{40}$/', $sha) === 1;
    }

    private function assertDocsRootLocation(): void
    {
        $expectedDocsRoot = rtrim($this->repoRoot, '\\/') . DIRECTORY_SEPARATOR . 'DOC';
        if (rtrim($this->docsRoot, '\\/') !== $expectedDocsRoot) {
            throw new RuntimeException('Der Doku-Sync darf /DOC nur direkt im Repository-Root neben /CMS verwalten.');
        }

        if (is_link($this->docsRoot)) {
            throw new RuntimeException('Der lokale /DOC-Ordner darf kein symbolischer Link sein.');
        }
    }

    private function isPathInsideRoot(string $path, string $root): bool
    {
        $normalizedPath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, rtrim($path, '\\/'));
        $normalizedRoot = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, rtrim($root, '\\/'));

        return $normalizedPath === $normalizedRoot
            || str_starts_with($normalizedPath, $normalizedRoot . DIRECTORY_SEPARATOR);
    }

    private function logSuccess(string $action, string $message, array $context = []): void
    {
        \CMS\Logger::instance()->withChannel('admin.documentation')->info($message, $context);
        \CMS\AuditLogger::instance()->log(
            \CMS\AuditLogger::CAT_SYSTEM,
            $action,
            $message,
            'documentation',
            null,
            $context,
            'info'
        );
    }

    private function sanitizeUrlForLog(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return $this->sanitizeLogString($url, self::MAX_LOG_VALUE_LENGTH);
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');

        return $this->sanitizeLogString(($host !== '' ? $host : 'invalid-host') . $path, self::MAX_LOG_VALUE_LENGTH);
    }

    private function sanitizePathForLog(string $path): string
    {
        $normalizedPath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        $normalizedRepoRoot = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $this->repoRoot), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        if (str_starts_with($normalizedPath, $normalizedRepoRoot)) {
            $normalizedPath = substr($normalizedPath, strlen($normalizedRepoRoot)) ?: 'repo-root';
        }

        return $this->sanitizeLogString($normalizedPath, self::MAX_LOG_VALUE_LENGTH);
    }

    private function sanitizeLogString(string $value, int $maxLength): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', trim($value)) ?? '';

        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength) : substr($value, 0, $maxLength);
    }
}
