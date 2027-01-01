<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Services\Downloads\Github\GithubRateLimit;
use CMS\Services\Update\OwnFileKeeper;

final class DocumentationGithubWorkspace
{
    public function __construct(
        public readonly string $stagingDir,
        /** Seit 4.5.1 ohne Funktion: Der Ordner DOC wird nicht mehr als Ganzes getauscht. */
        public readonly string $backupDir = ''
    ) {
    }
}

/**
 * Lädt den Ordner DOC/ eines GitHub-Repositorys (4.3.11; vorher das Archiv des ganzen Repositorys).
 *
 * Ablauf: Commit des Branches → Dateiliste von DOC/ (GitHub-API) → einzelne Dateien dieses Commits. Jede Datei muss zu
 * der Blob-Prüfsumme aus der Dateiliste passen; unveränderte lokale Dateien werden übernommen statt neu geladen. Geladen
 * werden nur Markdown und CSV: DOC/ kann im Webroot liegen, andere Dateitypen öffnet die Ansicht auf GitHub.
 *
 * Seit 4.5.1 bleiben eigene Dateien in DOC/ stehen (vorher tauschte der Sync den ganzen Ordner aus). STATE_FILE führt dafür
 * die geladenen Dateien mit ihrer Prüfsumme. Gelöscht wird nur, was darin steht und unverändert ist. Eine gleichnamige Datei mit
 * anderem Inhalt wandert vor dem Ersetzen nach OwnFileKeeper::DIRECTORY. Stände bis 4.5.0 kennen die Liste nicht, wohl aber den
 * Commit; seine Dateiliste holt der Sync dann einmal nach.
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
        private readonly ?Closure $httpGet = null,
        /** CMS-Verzeichnis, unter dem geänderte Dateien gesichert werden; Standard ABSPATH */
        private readonly ?string $cmsRoot = null,
        /** Sperrzeit, die auch der Abgleich der Downloads nutzt (4.5.3); Standard: gemeinsamer Stand im privaten Speicher */
        private readonly GithubRateLimit $limit = new GithubRateLimit()
    ) {
    }

    /**
     * @return array{success: bool, message?: string, error?: string}
     */
    public function sync(): array
    {
        $workspace = new DocumentationGithubWorkspace(
            $this->repoRoot . DIRECTORY_SEPARATOR . 'DOC.__sync_' . bin2hex(random_bytes(4))
        );

        try {
            $this->assertDocsRootLocation();
            $this->assertWorkingPaths($workspace);
            $this->openConnections();

            $source = self::parseRepository($this->githubZipUrl);
            $commit = $this->fetchCommitSha($source);
            $entries = $this->fetchDocEntries($source, $commit);
            $known = $this->knownFiles($source);
            $result = $this->buildSnapshot($workspace, $source, $commit, $entries);
            [$files, $changes] = $this->activateDocsSnapshot($workspace, $entries, $known);
            $result = array_replace($result, $changes);
            $this->writeState($this->docsRoot, $commit, $result['open'], $files);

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
        }
    }

    /**
     * Stand des letzten Syncs.
     *
     * @return array{commit: string, synced_at: int, open: int}|null
     */
    public static function readState(string $docsRoot): ?array
    {
        $state = self::readStateFile($docsRoot);
        if ($state === null) {
            return null;
        }

        return [
            'commit' => (string) $state['commit'],
            'synced_at' => max(0, (int) ($state['synced_at'] ?? 0)),
            'open' => max(0, (int) ($state['open'] ?? 0)),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function readStateFile(string $docsRoot): ?array
    {
        $file = $docsRoot . DIRECTORY_SEPARATOR . self::STATE_FILE;
        $state = is_file($file) ? json_decode((string) @file_get_contents($file, false, null, 0, self::MAX_API_RESPONSE_BYTES), true) : null;

        return is_array($state) && preg_match('/^[0-9a-f]{40}$/', (string) ($state['commit'] ?? '')) === 1 ? $state : null;
    }

    /**
     * Dateien aus früheren Abrufen: Pfad → Blob-Prüfsumme. Leer, wenn die Herkunft unbekannt ist; dann gilt alles als eigen.
     *
     * @param array{owner: string, repo: string, ref: string} $source
     * @return array<string, string>
     */
    private function knownFiles(array $source): array
    {
        $state = self::readStateFile($this->docsRoot);
        if ($state === null) {
            return [];
        }
        if (is_array($state['files'] ?? null)) {
            return array_filter($state['files'], static fn (mixed $sha, int|string $path): bool => is_string($sha) && self::isSafePath((string) $path), ARRAY_FILTER_USE_BOTH);
        }
        try {
            return array_map(static fn (array $entry): string => $entry['sha'], $this->fetchDocEntries($source, (string) $state['commit']));
        } catch (RuntimeException) {
            return [];
        }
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
     * @return array{loaded: int, unchanged: int, open: int}
     */
    private function buildSnapshot(DocumentationGithubWorkspace $workspace, array $source, string $commit, array $entries): array
    {
        if (!$this->filesystem->ensureDirectory($workspace->stagingDir)) {
            throw new RuntimeException('Das Arbeitsverzeichnis für den Doku-Sync konnte nicht angelegt werden.');
        }

        @set_time_limit((int) self::DOWNLOAD_SECONDS + 60);
        $deadline = microtime(true) + self::DOWNLOAD_SECONDS;
        $result = ['loaded' => 0, 'unchanged' => 0, 'open' => 0];

        foreach ($entries as $path => $entry) {
            $contents = $this->readLocalDocument($path);
            if ($contents !== null && self::blobSha($contents) === $entry['sha']) {
                $result['unchanged']++;
                continue;
            }
            if (microtime(true) >= $deadline) {
                $result['open']++;
                continue;
            }
            $contents = $this->downloadDocument($source, $commit, $path, $entry);
            $result['loaded']++;

            $target = $workspace->stagingDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
            if (!$this->filesystem->writeFile($target, $contents)) {
                throw new RuntimeException('Eine Datei der Dokumentation konnte nicht geschrieben werden.');
            }
        }

        if ($result['loaded'] === 0 && $result['open'] > 0) {
            throw new RuntimeException('GitHub antwortet zu langsam. Bitte später erneut versuchen.');
        }

        return $result;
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

    /** @param array<string, string> $files geladene Dateien: Pfad → Blob-Prüfsumme */
    private function writeState(string $directory, string $commit, int $open, array $files): void
    {
        $this->filesystem->writeFile(
            $directory . DIRECTORY_SEPARATOR . self::STATE_FILE,
            (string) json_encode(['commit' => $commit, 'synced_at' => time(), 'open' => $open, 'files' => (object) $files], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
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
            if (!self::isSafePath($path)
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

    /** Relativer Pfad ohne versteckte Teile, `..` und unzulässige Zeichen */
    private static function isSafePath(string $path): bool
    {
        return preg_match('~[\x00-\x1F\x7F\\\\:*?"<>|]~', $path) !== 1 && preg_match('~(?:^|/)(?:\.|/|$)~', $path) !== 1;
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
        $blocked = $this->limit->blockedUntil();
        if ($blocked > 0) {
            throw new RuntimeException('GitHub nimmt gerade keine Abfragen mehr an. Weiter geht es ab ' . date('H:i', $blocked) . '.');
        }
        $options = [
            'userAgent' => '365CMS-DocumentationSync/1.0',
            'timeout' => 20,
            'connectTimeout' => 10,
            'maxBytes' => $maxBytes,
            'headers' => $headers,
            'share' => $this->connections,
        ];

        $response = $this->httpGet !== null ? ($this->httpGet)($url, $options) : \CMS\Http\Client::getInstance()->get($url, $options);
        $this->limit->observe($response);

        return $response;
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

    /** @param array{loaded: int, unchanged: int, removed: int, open: int, own: int, saved: int, folder: string} $result */
    private function successMessage(array $result, int $total, string $commit): string
    {
        $message = $this->loadedMessage($result, $total, $commit);
        if ($result['own'] > 0) {
            $message .= ' ' . ($result['own'] === 1 ? 'Eine eigene Datei im Ordner ist geblieben.' : $result['own'] . ' eigene Dateien im Ordner sind geblieben.');
        }
        if ($result['saved'] > 0) {
            $message .= ' ' . ($result['saved'] === 1 ? 'Eine geänderte Datei wurde ersetzt; Deine Fassung liegt' : $result['saved'] . ' geänderte Dateien wurden ersetzt; Deine Fassungen liegen')
                . ' in ' . $result['folder'] . '.';
        }

        return $message;
    }

    /** @param array{loaded: int, unchanged: int, removed: int, open: int, own: int, saved: int, folder: string} $result */
    private function loadedMessage(array $result, int $total, string $commit): string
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
        if ($repoRoot === '' || !$this->isPathInsideRoot($workspace->stagingDir, $repoRoot) || is_link($workspace->stagingDir)) {
            throw new RuntimeException('Arbeitsverzeichnis für den Doku-Sync konnte nicht sicher aufgelöst werden.');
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

    /**
     * Setzt die geladenen Dateien einzeln in DOC/ ein. Alle Dateien liegen dann schon geprüft im Staging; bricht der Lauf
     * dazwischen ab, holt der nächste Abruf den Rest.
     *
     * @param array<string, array{size: int, sha: string}> $entries Dateien auf GitHub
     * @param array<string, string> $known Dateien aus früheren Abrufen
     * @return array{0: array<string, string>, 1: array{removed: int, own: int, saved: int, folder: string}} geladene Dateien und Ergebnis
     */
    private function activateDocsSnapshot(DocumentationGithubWorkspace $workspace, array $entries, array $known): array
    {
        if (!$this->filesystem->ensureDirectory($this->docsRoot)) {
            throw new RuntimeException('Der Ordner DOC konnte nicht angelegt werden.');
        }
        $local = $this->localFiles($this->docsRoot);
        $staged = array_diff_key($this->localFiles($workspace->stagingDir), [self::STATE_FILE => true]);
        $sameFile = fn (string $path, string $sha): bool => ($contents = $this->readLocalDocument($path)) !== null && self::blobSha($contents) === $sha;

        // Eigene Fassungen zuerst sichern; scheitert das, ist noch nichts ersetzt.
        $own = [];
        foreach (array_keys($staged) as $path) {
            $target = $this->docsRoot . DIRECTORY_SEPARATOR . $path;
            if (is_dir($target) && !is_link($target)) {
                throw new RuntimeException('Im Ordner DOC heißt ein eigener Ordner wie ein Dokument: ' . $path . '. Bitte umbenennen und erneut laden.');
            }
            if (isset($local[$path]) && !(isset($known[$path]) && $sameFile($path, $known[$path]))) {
                $own[] = $path;
            }
        }
        $folder = OwnFileKeeper::store($this->cmsRoot ?? (string) ABSPATH, $this->docsRoot, ['own' => [], 'changed' => $own], 'DOC/', ['label' => 'Dokumentation', 'list' => true]);

        foreach (array_keys($staged) as $path) {
            if (!$this->filesystem->replaceFile($workspace->stagingDir . DIRECTORY_SEPARATOR . $path, $this->docsRoot . DIRECTORY_SEPARATOR . $path)) {
                throw new RuntimeException('Ein Dokument konnte nicht eingesetzt werden: ' . $path
                    . ($folder !== null ? '. Deine geänderten Fassungen liegen in ' . $folder['path'] . '.' : '.'));
            }
        }

        // Auf GitHub entfernte Dokumente: nur löschen, was aus einem früheren Abruf stammt und unverändert ist.
        $removed = 0;
        foreach (array_diff_key($known, $entries) as $path => $sha) {
            $path = (string) $path;
            if (isset($local[$path]) && $sameFile($path, $sha) && $this->filesystem->deleteFile($this->docsRoot . DIRECTORY_SEPARATOR . $path)) {
                $removed++;
                unset($local[$path]);
                for ($directory = dirname($path); $directory !== '.' && @rmdir($this->docsRoot . DIRECTORY_SEPARATOR . $directory); $directory = dirname($directory));
            }
        }

        $files = [];
        foreach ($entries as $path => $entry) {
            if (isset($staged[$path]) || (isset($local[$path]) && $sameFile($path, $entry['sha']))) {
                $files[$path] = $entry['sha'];
            } elseif (isset($known[$path])) {
                $files[$path] = $known[$path];
            }
        }

        return [$files, [
            'removed' => $removed,
            'own' => count(array_diff_key($local, $entries, [self::STATE_FILE => true])),
            'saved' => count($own),
            'folder' => (string) ($folder['path'] ?? ''),
        ]];
    }

    /** @return array<string, true> Dateien und Verknüpfungen unter `$root`, relativ mit `/` */
    private function localFiles(string $root): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $item) {
            $files[str_replace('\\', '/', substr($item->getPathname(), strlen(rtrim($root, '\\/')) + 1))] = true;
        }

        return $files;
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

    private function sanitizeLogString(string $value, int $maxLength): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', trim($value)) ?? '';

        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength) : substr($value, 0, $maxLength);
    }
}
