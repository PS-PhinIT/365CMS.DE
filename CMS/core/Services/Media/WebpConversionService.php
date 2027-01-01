<?php
/**
 * WebP-Massenkonvertierung (4.3.7) unter Einstellungen → Performance → Medien-Optimierung, als `BatchJobService`-Auftrag (`media_webp`).
 *
 * Bis 4.3.6 verarbeitete „Batch konvertieren“ immer die ersten N Dateien des Upload-Ordners. Bereits konvertierte zählten
 * ins Limit, deshalb kam ab dem zweiten Aufruf kein Bild mehr dazu, und „Konvertierbare Bilder“ zählte jede JPG-, PNG- und
 * GIF-Datei, auch mit vorhandener WebP-Fassung. Jetzt:
 *
 * - `inventory()` trennt offene Bilder, Bilder mit aktueller WebP-Fassung und Bilder ohne mögliche oder lohnende Fassung.
 * - `start()` nimmt alle offenen Bilder auf; `step()` arbeitet sie in Batches ab. Fortschritt und Abbruch liefert
 *   `admin-batch-runner.js`; ohne geöffnete Seite setzt der stündliche Cron den Auftrag fort.
 * - Bilder ohne Ergebnis (WebP nicht kleiner, animiertes GIF, defekt …) stehen mit Größe und Änderungszeit in einer
 *   Merkliste. Sie zählen nicht mehr als offen, bis sich die Datei ändert oder „erneut versuchen“ gewählt wird.
 * - Ohne Ersetzen entstehen nur Begleitdateien (`bild.webp` neben `bild.jpg`), die das CMS über `<picture>` ausliefert.
 *   Mit Ersetzen: Sicherung, Verweise und Mediathek-Daten umstellen (`MediaReferenceRewriter`), Original entfernen. Bleibt
 *   ein Verweis stehen, der nicht umgestellt werden kann, bleibt auch das Original.
 * - Ein Lauf schreibt ein Rollback-Manifest: Kopf als JSON, je Bild eine Zeile im Journal (vor der Änderung, damit auch ein
 *   abgebrochener Schritt rückgängig gemacht werden kann). Das Zurückrollen ist selbst ein Auftrag in Batches.
 *
 * @package CMSv2\Core\Services\Media
 */

declare(strict_types=1);

namespace CMS\Services\Media;

use CMS\AuditLogger;
use CMS\CacheManager;
use CMS\Database;
use CMS\Logger;
use CMS\Services\BatchJobService;
use CMS\Services\MediaService;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

final class WebpConversionService
{
    public const JOB_TYPE = 'media_webp';
    public const JOB_SCOPE = '';
    public const SOURCE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif'];
    public const MAX_IMAGES = ThumbnailRegenerationService::MAX_IMAGES;
    public const DEFAULT_BATCH_SIZE = 25;
    public const MAX_BATCH_SIZE = 200;
    public const STEP_SECONDS = 8.0;
    public const CRON_SECONDS = 45.0;

    public const SKIP_REASONS = [
        'larger' => 'WebP wäre nicht kleiner',
        'animated' => 'animiertes GIF (WebP verlöre die Animation)',
        'conflict' => 'gleichnamiges Bild mit anderer Endung im selben Ordner',
        'failed' => 'nicht lesbar oder zu groß',
    ];

    /** Alter des Verweis-Index, ab dem er während eines Auftrags neu aufgebaut wird (neue Inhalte). */
    private const INDEX_TTL = 300;

    private static ?self $instance = null;

    private string $uploadPath;
    private string $cachePath;
    private ?MediaReferenceRewriter $rewriter = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->uploadPath = rtrim(defined('UPLOAD_PATH') ? (string) UPLOAD_PATH : ABSPATH . 'uploads/', '/\\') . '/';
        $this->cachePath = ABSPATH . 'cache/';
    }

    public function isSupported(): bool
    {
        return extension_loaded('gd') && function_exists('imagewebp');
    }

    public static function normalizeBatchSize(mixed $value): int
    {
        $size = is_scalar($value) ? (int) $value : 0;

        return $size > 0 ? min(self::MAX_BATCH_SIZE, $size) : self::DEFAULT_BATCH_SIZE;
    }

    // ── Bestand ─────────────────────────────────────────────────────────────

    /**
     * Bestandsaufnahme ohne Bilder zu dekodieren.
     *
     * @return array{open: list<string>, open_bytes: int, done: list<string>, skipped: array<string, int>, candidates: list<array{path:string, size:int, extension:string}>}
     */
    public function inventory(): array
    {
        $files = $this->sourceFiles();
        $stems = [];
        foreach ($files as $relative => $info) {
            $stems[self::stem($relative)] = ($stems[self::stem($relative)] ?? 0) + 1;
        }
        $memo = $this->readSkipMemo();
        $open = [];
        $done = [];
        $skipped = [];
        foreach ($files as $relative => [$size, $mtime]) {
            if ($stems[self::stem($relative)] > 1) {
                $skipped['conflict'] = ($skipped['conflict'] ?? 0) + 1;
            } elseif ($this->hasCurrentWebp($relative, $mtime)) {
                $done[] = $relative;
            } elseif (isset($memo[$relative]) && (int) $memo[$relative][0] === $size && (int) $memo[$relative][1] === $mtime) {
                $reason = (string) $memo[$relative][2];
                $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
            } else {
                $open[$relative] = $size;
            }
        }
        arsort($open);
        $candidates = [];
        foreach (array_slice($open, 0, 15, true) as $relative => $size) {
            $candidates[] = ['path' => 'uploads/' . $relative, 'size' => $size, 'extension' => strtolower((string) pathinfo((string) $relative, PATHINFO_EXTENSION))];
        }
        $openPaths = array_map('strval', array_keys($open));
        sort($openPaths, SORT_NATURAL);
        sort($done, SORT_NATURAL);

        return ['open' => $openPaths, 'open_bytes' => (int) array_sum($open), 'done' => $done, 'skipped' => $skipped, 'candidates' => $candidates];
    }

    // ── Auftrag ─────────────────────────────────────────────────────────────

    /**
     * Konvertierung starten. Ohne passende Bilder: `job` = null.
     *
     * @return array{job: array<string, mixed>|null, resumed: bool}
     */
    public function start(int $batchSize, bool $replaceOriginals, bool $retrySkipped, ?int $userId): array
    {
        $jobs = BatchJobService::getInstance();
        $active = $this->activeJob();
        if ($active !== null) {
            return ['job' => $active, 'resumed' => true];
        }
        if ($retrySkipped) {
            $this->writeSkipMemo([]);
        }
        $inventory = $this->inventory();
        // Beim Ersetzen gehören auch Originale dazu, deren WebP-Fassung schon vorhanden ist.
        $paths = $replaceOriginals ? array_merge($inventory['open'], $inventory['done']) : $inventory['open'];
        $paths = array_slice($paths, 0, self::MAX_IMAGES);
        if ($paths === []) {
            return ['job' => null, 'resumed' => false];
        }
        // Mit Mikrosekunden: latestManifestPath() sortiert nach dem Namen.
        $runId = (new \DateTimeImmutable())->format('Ymd_His_u') . '_' . bin2hex(random_bytes(2));

        return $jobs->start(self::JOB_TYPE, self::JOB_SCOPE, count($paths), [
            'mode' => 'convert',
            'run_id' => $runId,
            'paths' => $paths,
            'cursor' => 0,
            'batch_size' => self::normalizeBatchSize($batchSize),
            'replace' => $replaceOriginals,
            'counts' => ['converted' => 0, 'replaced' => 0, 'skipped' => 0, 'kept' => 0, 'failed' => 0, 'references' => 0],
            'saved_bytes' => 0,
        ], $userId);
    }

    /**
     * Letzte Konvertierung zurückrollen (Auftrag in Batches). Ohne Manifest: `job` = null.
     *
     * @return array{job: array<string, mixed>|null, resumed: bool}
     */
    public function startRollback(?int $userId): array
    {
        $active = $this->activeJob();
        if ($active !== null) {
            return ['job' => $active, 'resumed' => true];
        }
        $manifest = $this->latestManifestPath();
        $entries = $manifest !== null ? $this->manifestEntries($manifest) : [];
        if ($manifest === null || $entries === []) {
            return ['job' => null, 'resumed' => false];
        }

        // Der Index eines abgebrochenen Laufs kennt die umgestellten Verweise noch nicht.
        self::deleteFile($this->indexFile(basename($manifest, '.json')));

        return BatchJobService::getInstance()->start(self::JOB_TYPE, self::JOB_SCOPE, count($entries), [
            'mode' => 'rollback',
            'run_id' => basename($manifest, '.json'),
            'cursor' => 0,
            'batch_size' => self::MAX_BATCH_SIZE,
            'counts' => ['restored' => 0, 'removed' => 0, 'references' => 0, 'failed' => 0],
        ], $userId);
    }

    /** @return array<string, mixed> */
    public function step(int $jobId, float $seconds = self::STEP_SECONDS): array
    {
        $jobs = BatchJobService::getInstance();
        $job = $jobs->find($jobId);
        if ($job === null || $job['type'] !== self::JOB_TYPE) {
            throw new \InvalidArgumentException('Unbekannter Auftrag.');
        }

        return $jobs->step($jobId, fn (array $job): array => ($job['state']['mode'] ?? '') === 'rollback'
            ? $this->runRollbackStep($job, $seconds)
            : $this->runConvertStep($job, $seconds));
    }

    /** @return array<string, mixed>|null */
    public function cancel(int $jobId): ?array
    {
        $jobs = BatchJobService::getInstance();
        $job = $jobs->find($jobId);
        if ($job === null || $job['type'] !== self::JOB_TYPE) {
            return null;
        }
        $jobs->cancel($jobId);
        self::clearContentCache();

        return $jobs->find($jobId);
    }

    /** @return array<string, mixed>|null */
    public function activeJob(): ?array
    {
        return BatchJobService::getInstance()->findActive(self::JOB_TYPE, self::JOB_SCOPE);
    }

    /** @return array<string, mixed>|null */
    public function latestJob(): ?array
    {
        return BatchJobService::getInstance()->latest(self::JOB_TYPE, self::JOB_SCOPE);
    }

    /** @return int verarbeitete Bilder */
    public function continueInCron(float $budget = self::CRON_SECONDS): int
    {
        $job = $this->activeJob();
        if ($job === null) {
            return 0;
        }
        $deadline = microtime(true) + $budget;
        $before = (int) $job['processed'];
        while (microtime(true) < $deadline) {
            $job = $this->step((int) $job['id'], min(self::STEP_SECONDS, max(1.0, $deadline - microtime(true))));
            if (!empty($job['busy']) || !in_array($job['status'], [BatchJobService::STATUS_PENDING, BatchJobService::STATUS_RUNNING], true)) {
                break;
            }
        }

        return max(0, (int) $job['processed'] - $before);
    }

    /**
     * Ein Schritt: höchstens bis zum Ende des laufenden Batches, mindestens ein Bild.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function runConvertStep(array $job, float $seconds): array
    {
        $jobId = (int) $job['id'];
        $state = $job['state'];
        $paths = array_values(array_map('strval', (array) ($state['paths'] ?? [])));
        $total = count($paths);
        $cursor = max(0, (int) ($state['cursor'] ?? 0));
        $batchSize = self::normalizeBatchSize($state['batch_size'] ?? 0);
        $replace = !empty($state['replace']);
        $runId = (string) ($state['run_id'] ?? '');
        $counts = array_merge(['converted' => 0, 'replaced' => 0, 'skipped' => 0, 'kept' => 0, 'failed' => 0, 'references' => 0], (array) ($state['counts'] ?? []));
        $savedBytes = (int) ($state['saved_bytes'] ?? 0);

        $started = microtime(true);
        $batchEnd = min($total, (intdiv($cursor, $batchSize) + 1) * $batchSize);
        $processed = 0;
        $failed = 0;
        $errors = [];
        $memo = [];
        $index = null;
        $replacedInStep = false;

        // Brach der letzte Schritt mit einem Fatal Error ab (Speicher, Zeitlimit), nennt die Marke das Bild in Arbeit.
        if ($cursor < $total && $this->readCrashMarker($jobId) === $cursor) {
            $counts['failed']++;
            $failed++;
            $processed++;
            $errors[] = $paths[$cursor] . ': Die Verarbeitung wurde abgebrochen (Speicher oder Zeitlimit).';
            $memo[$paths[$cursor]] = 'failed';
            $cursor++;
        }

        while ($cursor < $batchEnd && ($processed === 0 || microtime(true) - $started < $seconds)) {
            $path = $paths[$cursor];
            $this->writeCrashMarker($jobId, $cursor);
            try {
                if ($replace && $index === null) {
                    $index = $this->referenceIndex($runId);
                }
                $result = $this->convertOne($path, $replace, $runId, $index);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('media')->error('WebP-Konvertierung eines Bildes fehlgeschlagen.', ['path' => $path, 'exception' => $e->getMessage()]);
                $result = ['status' => 'failed', 'detail' => 'Interner Fehler – Details im Systemprotokoll.'];
            }
            $cursor++;
            $processed++;
            $status = $result['status'];
            $counts['references'] += (int) ($result['references'] ?? 0);
            $savedBytes += (int) ($result['saved'] ?? 0);
            if (!empty($result['converted'])) {
                $counts['converted']++;
            }
            if ($status === 'replaced') {
                $counts['replaced']++;
                $replacedInStep = true;
            } elseif ($status === 'kept' || $status === 'skipped' || $status === 'failed') {
                $counts[$status]++;
            }
            if ($status === 'failed') {
                $failed++;
            }
            if ($status === 'failed' || $status === 'kept') {
                $errors[] = $path . ': ' . mb_substr((string) ($result['detail'] ?? ''), 0, 200);
            }
            if (!empty($result['reason'])) {
                $memo[$path] = (string) $result['reason'];
            }
        }

        $this->clearCrashMarker();
        $this->rememberSkipped($memo);
        $done = $cursor >= $total;
        if ($replacedInStep || $done) {
            // Zwischengespeicherte Seiten nennen sonst weiter das entfernte Original.
            self::clearContentCache();
        }
        $state['cursor'] = $cursor;
        $state['counts'] = $counts;
        $state['saved_bytes'] = $savedBytes;
        if ($done) {
            $state['paths'] = [];
            self::deleteFile($this->indexFile($runId));
            AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, 'performance.media.convert_webp', 'Medienbibliothek in WebP konvertiert', 'media', null, $counts + [
                'total' => $total, 'saved_bytes' => $savedBytes, 'batch_size' => $batchSize, 'delete_originals' => $replace, 'run_id' => $runId,
            ], $counts['failed'] > 0 ? 'warning' : 'info');
        }

        return [
            'processed' => $processed,
            'failed' => $failed,
            'errors' => $errors,
            'state' => $state,
            'done' => $done,
            'message' => $done
                ? self::summary($state)
                : sprintf('Batch %d von %d', intdiv($cursor, $batchSize) + 1, (int) ceil($total / $batchSize)),
        ];
    }

    /** @param array<string, mixed> $state */
    private static function summary(array $state): string
    {
        $counts = $state['counts'];
        $parts = [sprintf('%d WebP-Datei(en) erzeugt', $counts['converted'])];
        if (!empty($state['replace'])) {
            $parts[] = sprintf('%d Original(e) ersetzt, %d Verweis(e) umgestellt', $counts['replaced'], $counts['references']);
            if ($counts['kept'] > 0) {
                $parts[] = sprintf('%d Original(e) behalten', $counts['kept']);
            }
        }
        $parts[] = sprintf('%s kleiner', MediaService::getInstance()->formatSize((int) $state['saved_bytes']));
        $parts[] = sprintf('%d übersprungen', $counts['skipped']);
        $parts[] = sprintf('%d fehlgeschlagen', $counts['failed']);

        return implode(', ', $parts) . '.';
    }

    // ── Ein Bild ────────────────────────────────────────────────────────────

    /**
     * @param array{rows: array<string, list<array{0:string, 1:int}>>, protected: array<string, string>}|null $index
     * @return array{status:string, detail?:string, reason?:string, converted?:bool, saved?:int, references?:int}
     *   status: converted, replaced, kept (WebP vorhanden, Original muss bleiben), skipped, failed
     */
    private function convertOne(string $relative, bool $replace, string $runId, ?array $index): array
    {
        $source = $this->uploadPath . $relative;
        if (!self::isSafeRelative($relative) || !is_file($source) || is_link($source)) {
            return ['status' => 'skipped'];
        }
        clearstatcache();
        $size = (int) filesize($source);
        $mtime = (int) filemtime($source);
        $target = AvifDerivativeService::derivativePath($source, 'webp');
        if ($this->hasStemSibling($relative)) {
            return ['status' => 'skipped'];
        }

        $converted = false;
        $hadWebp = is_file($target) && (int) filesize($target) > 0;
        if (!$this->hasCurrentWebp($relative, $mtime)) {
            // Eine ältere, anders bemessene WebP-Datei ist ein eigenes Bild und wird nicht überschrieben (Größen wie
            // `-small` dürfen sich mit den Einstellungen ändern).
            if ($hadWebp && !AvifDerivativeService::isGeneratedSize($source) && !self::sameImageSize($source, $target)) {
                return ['status' => 'skipped', 'reason' => 'conflict'];
            }
            if (strtolower((string) pathinfo($relative, PATHINFO_EXTENSION)) === 'gif' && AvifDerivativeService::isAnimatedGif($source)) {
                return ['status' => 'skipped', 'reason' => 'animated'];
            }
            $tooLarge = AvifRegenerationService::exceedsMemoryBudget($source);
            if ($tooLarge !== null) {
                return ['status' => 'failed', 'reason' => 'failed', 'detail' => $tooLarge];
            }
            $quality = max(60, min(100, (int) (MediaService::getInstance()->getSettings()['jpeg_quality'] ?? 85)));
            $result = (new ImageProcessor())->convertToWebP($source, $quality);
            if ($result instanceof WP_Error) {
                return ['status' => 'failed', 'reason' => 'failed', 'detail' => $result->get_error_message()];
            }
            clearstatcache(true, $target);
            if ((int) filesize($target) >= $size) {
                @unlink($target);

                return ['status' => 'skipped', 'reason' => 'larger'];
            }
            MediaService::getInstance()->applyImageFileModes($relative);
            $converted = true;
        }
        $webpSize = (int) filesize($target);
        $entry = [
            'source_path' => $source,
            'webp_path' => $target,
            'backup_path' => null,
            'original_size' => $size,
            'original_mtime' => $mtime,
            'webp_size' => $webpSize,
            'had_existing_webp' => $hadWebp,
            'updated_references' => 0,
        ];
        if (!$replace) {
            $this->appendManifest($runId, false, $entry);

            return ['status' => 'converted', 'converted' => $converted, 'saved' => $size - $webpSize];
        }

        // Nicht ersetzbar: Das Original bleibt neben der WebP-Fassung stehen.
        $keep = function (string $detail) use ($runId, $entry, $converted, $size, $webpSize): array {
            if ($converted) {
                $this->appendManifest($runId, true, $entry);
            }

            return ['status' => 'kept', 'detail' => $detail, 'converted' => $converted, 'saved' => $converted ? $size - $webpSize : 0];
        };
        $newRelative = AvifDerivativeService::derivativePath($relative, 'webp');
        $name = strtolower(basename($relative));
        if (isset($index['protected'][$name])) {
            return $keep('Original bleibt, wird verwendet in „' . $index['protected'][$name] . '“.');
        }
        if ($webpSize >= $size) {
            return $keep('Original bleibt, die vorhandene WebP-Datei ist nicht kleiner.');
        }
        if (!self::sameImageSize($source, $target) || !$this->canMoveMediaRow($relative, $newRelative)) {
            return $keep('Original bleibt, die gleichnamige WebP-Datei ist ein eigenes Bild.');
        }

        $backup = $this->cachePath . 'performance-webp-backups/' . $runId . '/uploads/' . $relative;
        if ((!is_dir(dirname($backup)) && !@mkdir(dirname($backup), 0775, true) && !is_dir(dirname($backup)))
            || !@copy($source, $backup) || (int) filesize($backup) !== $size) {
            @unlink($backup);

            return $keep('Original bleibt, die Sicherung konnte nicht geschrieben werden.');
        }
        $entry['backup_path'] = $backup;
        $this->appendManifest($runId, true, $entry);

        $rewritten = $this->rewriter()->rewrite($relative, $newRelative, $index['rows'][$name] ?? []);
        if ($rewritten['leftover'] !== '') {
            $this->reindexUsage($rewritten['changed']);

            return ['status' => 'kept', 'detail' => 'Original bleibt, ein Verweis in „' . $rewritten['leftover'] . '“ lässt sich nicht umstellen.',
                'converted' => $converted, 'references' => $rewritten['updated'], 'saved' => $converted ? $size - $webpSize : 0];
        }
        $this->moveMediaRow($relative, $newRelative, 'image/webp', $webpSize);
        // Zeitstempel des Originals: AVIF- und Größenfassungen gelten weiter als aktuell.
        @touch($target, $mtime);
        $removed = @unlink($source);
        // Erst jetzt: Solange das Original da ist, gilt die WebP-Datei als dessen Fassung und stünde unter dem alten Namen im Index (4.5.3).
        $this->reindexUsage($rewritten['changed']);
        if (!$removed) {
            return ['status' => 'failed', 'detail' => 'Das Original konnte nicht entfernt werden.', 'converted' => $converted, 'references' => $rewritten['updated']];
        }

        return ['status' => 'replaced', 'converted' => $converted, 'references' => $rewritten['updated'], 'saved' => $size - $webpSize];
    }

    // ── Zurückrollen ────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function runRollbackStep(array $job, float $seconds): array
    {
        $state = $job['state'];
        $runId = (string) ($state['run_id'] ?? '');
        $manifest = $this->cachePath . 'performance-webp-manifests/' . $runId . '.json';
        if (preg_match('/^[A-Za-z0-9_]+$/', $runId) !== 1 || !is_file($manifest)) {
            throw new \RuntimeException('Rollback-Manifest nicht gefunden.');
        }
        $entries = $this->manifestEntries($manifest);
        $cursor = max(0, (int) ($state['cursor'] ?? 0));
        $counts = array_merge(['restored' => 0, 'removed' => 0, 'references' => 0, 'failed' => 0], (array) ($state['counts'] ?? []));
        $started = microtime(true);
        $processed = 0;
        $failed = 0;
        $errors = [];
        $index = null;
        while ($cursor < count($entries) && $processed < self::MAX_BATCH_SIZE && ($processed === 0 || microtime(true) - $started < $seconds)) {
            $entry = $entries[$cursor];
            $cursor++;
            $processed++;
            try {
                $error = $this->rollbackOne($entry, $runId, $index, $counts);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('media')->error('WebP-Rollback eines Bildes fehlgeschlagen.', ['entry' => $entry, 'exception' => $e->getMessage()]);
                $error = 'Interner Fehler – Details im Systemprotokoll.';
            }
            if ($error !== '') {
                $failed++;
                $counts['failed']++;
                $errors[] = basename((string) ($entry['source_path'] ?? '?')) . ': ' . $error;
            }
        }
        $done = $cursor >= count($entries);
        self::clearContentCache();
        if ($done) {
            self::deleteFile($this->indexFile($runId));
            @rename($manifest, $manifest . '.rolled-back');
            AuditLogger::instance()->log(AuditLogger::CAT_MEDIA, 'performance.media.rollback_webp', 'Letzte WebP-Konvertierung zurückgerollt', 'media', null,
                $counts + ['manifest' => basename($manifest)], $counts['failed'] > 0 ? 'warning' : 'info');
        }
        $state['cursor'] = $cursor;
        $state['counts'] = $counts;

        return [
            'processed' => $processed,
            'failed' => $failed,
            'errors' => $errors,
            'state' => $state,
            'done' => $done,
            'message' => $done
                ? sprintf('%d Original(e) wiederhergestellt, %d WebP-Datei(en) entfernt, %d Verweis(e) zurückgesetzt, %d fehlgeschlagen.', $counts['restored'], $counts['removed'], $counts['references'], $counts['failed'])
                : 'Konvertierung wird zurückgerollt',
        ];
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, mixed>|null $index
     * @param array<string, int> $counts
     * @return string Fehlertext oder ''
     */
    private function rollbackOne(array $entry, string $runId, ?array &$index, array &$counts): string
    {
        $source = str_replace('\\', '/', (string) ($entry['source_path'] ?? ''));
        $webp = str_replace('\\', '/', (string) ($entry['webp_path'] ?? ''));
        $backup = (string) ($entry['backup_path'] ?? '');
        $root = str_replace('\\', '/', $this->uploadPath);
        if (!str_starts_with($source, $root) || $webp !== AvifDerivativeService::derivativePath($source, 'webp')) {
            return 'Ungültiger Manifest-Eintrag.';
        }
        $relative = substr($source, strlen($root));
        if (str_contains($relative, '..')) {
            return 'Ungültiger Manifest-Eintrag.';
        }
        clearstatcache();
        if (!is_file($source)) {
            $backupRoot = str_replace('\\', '/', $this->cachePath) . 'performance-webp-backups/';
            if ($backup === '' || !str_starts_with(str_replace('\\', '/', $backup), $backupRoot) || str_contains($backup, '..') || !is_file($backup)) {
                // Original nach der Konvertierung gelöscht: Die WebP-Datei bleibt als einzige Fassung.
                return 'Keine Sicherung des Originals vorhanden, die WebP-Datei bleibt.';
            }
            if (!is_dir(dirname($source)) && !@mkdir(dirname($source), 0755, true) && !is_dir(dirname($source))) {
                return 'Zielordner nicht beschreibbar.';
            }
            if (!@copy($backup, $source) || (int) filesize($source) !== (int) filesize($backup)) {
                return 'Original konnte nicht wiederhergestellt werden.';
            }
            @touch($source, (int) ($entry['original_mtime'] ?? 0) ?: (int) filemtime($backup));
            MediaService::getInstance()->applyImageFileModes($relative);
            $counts['restored']++;
        }
        // Verweise wurden nur beim Ersetzen umgestellt (bis 4.3.6 auch ohne; dann steht die Anzahl im Manifest).
        if ($backup !== '' || (int) ($entry['updated_references'] ?? 0) > 0) {
            $newRelative = AvifDerivativeService::derivativePath($relative, 'webp');
            $index ??= $this->referenceIndex($runId);
            $rewritten = $this->rewriter()->rewrite($newRelative, $relative, $index['rows'][strtolower(basename($newRelative))] ?? []);
            $counts['references'] += $rewritten['updated'];
            $this->moveMediaRow($newRelative, $relative, self::mimeType($relative), (int) filesize($source));
            $this->reindexUsage($rewritten['changed']);
            if (isset($index['protected'][strtolower(basename($newRelative))])) {
                return 'Die WebP-Datei wird inzwischen an anderer Stelle verwendet und bleibt.';
            }
        }
        if ($backup !== '' && is_file($backup)) {
            @unlink($backup);
        }
        if (empty($entry['had_existing_webp']) && is_file($webp) && !is_link($webp)
            && (int) filesize($webp) === (int) ($entry['webp_size'] ?? 0) && @unlink($webp)) {
            $counts['removed']++;
        }

        return '';
    }

    // ── Manifest ────────────────────────────────────────────────────────────

    /** Zahl der Bilder im letzten Manifest (0 = nichts zum Zurückrollen). */
    public function rollbackCount(): int
    {
        $manifest = $this->latestManifestPath();

        return $manifest !== null ? count($this->manifestEntries($manifest)) : 0;
    }

    private function latestManifestPath(): ?string
    {
        // Der Name beginnt mit Datum und Uhrzeit des Laufs.
        $files = glob($this->cachePath . 'performance-webp-manifests/*.json') ?: [];
        rsort($files, SORT_STRING);

        return $files[0] ?? null;
    }

    /** @param array<string, mixed> $entry */
    private function appendManifest(string $runId, bool $replace, array $entry): void
    {
        $dir = $this->cachePath . 'performance-webp-manifests/';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $head = $dir . $runId . '.json';
        if (!is_file($head)) {
            $json = json_encode(['run_id' => $runId, 'created_at' => date('c'), 'delete_originals' => $replace, 'entries' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if (@file_put_contents($head, $json, LOCK_EX) === false) {
                throw new \RuntimeException('Rollback-Manifest nicht beschreibbar.');
            }
        }
        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if (@file_put_contents($dir . $runId . '.jsonl', $line, FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException('Rollback-Manifest nicht beschreibbar.');
        }
    }

    /**
     * Einträge aus dem Kopf (Manifeste bis 4.3.6) und aus dem Journal.
     *
     * @return list<array<string, mixed>>
     */
    private function manifestEntries(string $manifest): array
    {
        $head = json_decode((string) @file_get_contents($manifest), true);
        $entries = is_array($head) && is_array($head['entries'] ?? null) ? array_values(array_filter($head['entries'], 'is_array')) : [];
        foreach (@file($manifest . 'l', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $entry = json_decode($line, true);
            if (is_array($entry)) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    // ── Verweise und Mediathek ──────────────────────────────────────────────

    private function rewriter(): MediaReferenceRewriter
    {
        return $this->rewriter ??= new MediaReferenceRewriter(Database::instance());
    }

    private function indexFile(string $runId): string
    {
        return $this->cachePath . 'performance-webp-manifests/' . $runId . '.index';
    }

    /**
     * Verweis-Index des Laufs, höchstens INDEX_TTL Sekunden alt.
     *
     * @return array{rows: array<string, list<array{0:string, 1:int}>>, protected: array<string, string>}
     */
    private function referenceIndex(string $runId): array
    {
        $file = $this->indexFile($runId);
        clearstatcache(true, $file);
        if (is_file($file) && time() - (int) filemtime($file) < self::INDEX_TTL) {
            $index = json_decode((string) @file_get_contents($file), true);
            if (is_array($index) && is_array($index['rows'] ?? null) && is_array($index['protected'] ?? null)) {
                return $index;
            }
        }
        $index = $this->rewriter()->buildIndex();
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        @file_put_contents($file, (string) json_encode($index), LOCK_EX);

        return $index;
    }

    /** @param list<array{0:string, 1:int}> $changed */
    private function reindexUsage(array $changed): void
    {
        if ($changed === []) {
            return;
        }
        try {
            $index = MediaUsageIndex::getInstance();
            if (!$index->isBuilt()) {
                return;
            }
            foreach ($changed as [$type, $id]) {
                $index->reindexContent($type, $id);
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('media')->warning('Verwendungsindex nach der WebP-Konvertierung nicht aktualisiert.', ['exception' => $e->getMessage()]);
        }
    }

    /** @return list<object> Datensätze zu genau diesem Pfad (auch in der Schreibweise bis 4.3.6 mit `uploads/`) */
    private function mediaRows(string $relative): array
    {
        $db = Database::instance();

        return $db->get_results("SELECT id FROM {$db->getPrefix()}media WHERE filepath IN (?, ?, ?)", [$relative, 'uploads/' . $relative, '/uploads/' . $relative]);
    }

    /** Hat die WebP-Datei neben dem Original einen eigenen Datensatz, ist sie ein eigenes Medium. */
    private function canMoveMediaRow(string $from, string $to): bool
    {
        return $this->mediaRows($to) === [] || $this->mediaRows($from) === [];
    }

    private function moveMediaRow(string $from, string $to, string $mimeType, int $size): void
    {
        $db = Database::instance();
        foreach ($this->mediaRows($from) as $row) {
            $db->update('media', ['filename' => basename($to), 'filepath' => $to, 'filetype' => $mimeType, 'filesize' => $size], ['id' => (int) $row->id]);
        }
        MediaService::getInstance()->moveFileMeta($from, $to);
    }

    private static function clearContentCache(): void
    {
        try {
            CacheManager::instance()->clear();
        } catch (\Throwable) {
            // Ohne Cache gibt es nichts zu leeren.
        }
    }

    // ── Dateien ─────────────────────────────────────────────────────────────

    /** @return array<string, array{0:int, 1:int}> relativer Pfad → Größe, Änderungszeit */
    private function sourceFiles(): array
    {
        if (!is_dir($this->uploadPath) || !is_readable($this->uploadPath)) {
            return [];
        }
        $media = MediaService::getInstance();
        $rootLength = strlen($this->uploadPath);
        $filter = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($this->uploadPath, \FilesystemIterator::SKIP_DOTS),
            // Systemordner (Mitglieder, Formulare, Downloads, Themes …) verwalten ihre Dateien selbst.
            static fn (\SplFileInfo $item): bool => !$item->isLink() && !str_starts_with($item->getFilename(), '.')
                && !($item->isDir() && $media->isInSystemFolder(substr($item->getPathname(), $rootLength)))
        );
        $files = [];
        foreach (new \RecursiveIteratorIterator($filter, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD) as $item) {
            if (!$item->isFile() || !in_array(strtolower($item->getExtension()), self::SOURCE_EXTENSIONS, true)) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($item->getPathname(), $rootLength));
            if (self::isSafeRelative($relative)) {
                $files[$relative] = [(int) $item->getSize(), (int) $item->getMTime()];
            }
        }

        return $files;
    }

    /** Wie MediaService: Andere Namen (Leerzeichen, Umlaute) verwaltet die Mediathek nicht. */
    private static function isSafeRelative(string $relative): bool
    {
        return preg_match('#^[A-Za-z0-9._\-/]+$#', $relative) === 1 && !str_contains($relative, '..');
    }

    private static function stem(string $relative): string
    {
        return (string) preg_replace('/\.[A-Za-z0-9]+$/', '', $relative);
    }

    /** `bild.jpg` neben `bild.png`: Beide teilten sich `bild.webp`. */
    private function hasStemSibling(string $relative): bool
    {
        $directory = dirname($this->uploadPath . $relative);
        $own = basename($relative);
        $stem = self::stem($own);
        foreach (glob($directory . '/' . $stem . '.*') ?: [] as $file) {
            $name = basename($file);
            if ($name !== $own && self::stem($name) === $stem && in_array(strtolower((string) pathinfo($name, PATHINFO_EXTENSION)), self::SOURCE_EXTENSIONS, true)) {
                return true;
            }
        }

        return false;
    }

    /** Vorhanden, nicht leer und nicht älter als das Original (gleiche Regel wie bei der Auslieferung). */
    private function hasCurrentWebp(string $relative, int $sourceTime): bool
    {
        $webp = AvifDerivativeService::derivativePath($this->uploadPath . $relative, 'webp');

        return $webp !== '' && is_file($webp) && (int) filesize($webp) > 0 && (int) filemtime($webp) >= $sourceTime;
    }

    private static function sameImageSize(string $source, string $webp): bool
    {
        $a = @getimagesize($source);
        $b = @getimagesize($webp);
        if (!is_array($a) || !is_array($b)) {
            return false;
        }
        if (ImageOrientation::swapsDimensions(ImageOrientation::read($source))) {
            [$a[0], $a[1]] = [$a[1], $a[0]];
        }

        return $a[0] === $b[0] && $a[1] === $b[1];
    }

    private static function deleteFile(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private static function mimeType(string $path): string
    {
        return match (strtolower((string) pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'gif' => 'image/gif',
            default => 'image/jpeg',
        };
    }

    // ── Merkliste und Absturzmarke ──────────────────────────────────────────

    private function skipMemoFile(): string
    {
        return $this->cachePath . 'performance-webp-skipped.json';
    }

    /** @return array<string, array{0:int, 1:int, 2:string}> Pfad → Größe, Änderungszeit, Grund */
    private function readSkipMemo(): array
    {
        $file = $this->skipMemoFile();
        $memo = is_file($file) ? json_decode((string) @file_get_contents($file), true) : [];

        return is_array($memo) ? array_filter($memo, static fn (mixed $entry): bool => is_array($entry) && isset($entry[0], $entry[1], $entry[2])) : [];
    }

    /** @param array<string, array{0:int, 1:int, 2:string}> $memo */
    private function writeSkipMemo(array $memo): void
    {
        @file_put_contents($this->skipMemoFile(), (string) json_encode($memo, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** @param array<string, string> $reasons Pfad → Grund */
    private function rememberSkipped(array $reasons): void
    {
        if ($reasons === []) {
            return;
        }
        $memo = $this->readSkipMemo();
        clearstatcache();
        foreach ($reasons as $relative => $reason) {
            $file = $this->uploadPath . $relative;
            if (is_file($file)) {
                $memo[$relative] = [(int) filesize($file), (int) filemtime($file), $reason];
            }
        }
        $this->writeSkipMemo($memo);
    }

    private function crashMarkerFile(): string
    {
        return $this->cachePath . 'webp-conversion.current';
    }

    private function writeCrashMarker(int $jobId, int $index): void
    {
        @file_put_contents($this->crashMarkerFile(), $jobId . ':' . $index, LOCK_EX);
    }

    private function readCrashMarker(int $jobId): ?int
    {
        $raw = is_file($this->crashMarkerFile()) ? (string) @file_get_contents($this->crashMarkerFile()) : '';

        return preg_match('/^(\d+):(\d+)$/', trim($raw), $m) === 1 && (int) $m[1] === $jobId ? (int) $m[2] : null;
    }

    private function clearCrashMarker(): void
    {
        if (is_file($this->crashMarkerFile())) {
            @unlink($this->crashMarkerFile());
        }
    }
}
