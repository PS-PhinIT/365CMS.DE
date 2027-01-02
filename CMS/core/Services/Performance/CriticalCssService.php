<?php
declare(strict_types=1);

namespace CMS\Services\Performance;

use CMS\Json;
use CMS\Logger;
use CMS\Ops\JobLock;
use CMS\Services\AdminAssetMinifier;
use CMS\Services\AssetOptimizerService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Kritisches CSS je Theme und Vorlage (4.4.0, V44-08).
 *
 * - Ein Seitenaufruf ohne Anmeldung merkt sich nur, welche Elemente, Klassen und IDs die Seite enthält ({@see record()}).
 * - Der stündliche Cron oder der Knopf in den Performance-Einstellungen erzeugt daraus je Stylesheet eine Kurzfassung
 *   ({@see generate()}), nie der Aufruf eines Besuchers.
 * - Die Auslieferung nutzt eine Kurzfassung nur, wenn sie für die konkrete Seite vollständig ist ({@see cssFor()}). Sonst lädt das
 *   Stylesheet wie gewohnt, und die fehlenden Merkmale fließen in den nächsten Lauf ein.
 *
 * Alle Dateien liegen unter `cache/critical-css/` und lassen sich jederzeit löschen.
 */
final class CriticalCssService
{
    public const LOCK = 'critical-css';
    /** Ab diesem Anteil am Original lohnt sich die Kurzfassung nicht mehr, kleine Dateien ausgenommen. */
    private const MAX_SHARE = 0.7;
    private const SMALL_BYTES = 8192;
    /** So viele Seiten je Stylesheet liefern beim ersten Mal ihre Merkmale. */
    private const FIRST_SAMPLES = 8;
    private const MAX_TOKENS = 6000;
    private const MAX_FILES = 60;

    private static ?self $instance = null;
    private readonly string $dir;
    /** @var array<string, array<string, array<string, mixed>>> */
    private array $loaded = [];

    public function __construct(?string $dir = null)
    {
        $this->dir = rtrim($dir ?? rtrim((string) ABSPATH, '/\\') . '/cache/critical-css', '/\\') . '/';
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public static function key(string $theme, string $template): string
    {
        $clean = static fn (string $value): string => substr((string) preg_replace('~[^a-z0-9_-]+~', '-', strtolower($value)), 0, 80);

        return $clean($theme) . '--' . $clean($template);
    }

    /** Stand einer Datei; ändert er sich, verfällt ihre Kurzfassung. */
    public static function stamp(string $file): string
    {
        return (int) @filemtime($file) . '-' . (int) @filesize($file);
    }

    /**
     * Kurzfassung für ein Stylesheet dieser Seite.
     *
     * @param array<string, true> $tokens Merkmale der Seite
     * @return array{css: string, record: array<string, true>|null} css leer = normal laden; record = Merkmale für {@see record()}
     */
    public function cssFor(string $key, string $sheet, string $file, array $tokens): array
    {
        $entry = $this->load($key)[$sheet] ?? null;
        if (!is_array($entry) || ($entry['stamp'] ?? '') !== self::stamp($file)) {
            return ['css' => '', 'record' => $tokens];
        }
        if (!empty($entry['skip'])) {
            return ['css' => '', 'record' => null];
        }
        $uncovered = array_intersect_key($tokens, (array) ($entry['missing'] ?? []));
        if ($uncovered !== []) {
            return ['css' => '', 'record' => $uncovered];
        }

        return ['css' => (string) ($entry['css'] ?? ''), 'record' => null];
    }

    /**
     * Merkmale einer Seite für den nächsten Lauf merken.
     *
     * @param array<string, array{file: string, url: string, tokens: array<string, true>}> $sheets
     */
    public function record(string $key, array $sheets): void
    {
        $file = $this->dir . 'pending/' . $key . '.json';
        $pending = $this->read($file);
        if ($pending === [] && !is_file($file) && count(glob($this->dir . 'pending/*.json') ?: []) >= self::MAX_FILES) {
            return;
        }
        $changed = false;
        foreach ($sheets as $sheet => $data) {
            $stamp = self::stamp($data['file']);
            $entry = $pending[$sheet] ?? null;
            if (!is_array($entry) || ($entry['stamp'] ?? '') !== $stamp) {
                $entry = ['stamp' => $stamp, 'file' => $data['file'], 'url' => $data['url'], 'samples' => 0, 'tokens' => []];
            }
            $known = (array) $entry['tokens'];
            $new = array_diff_key($data['tokens'], $known);
            if ($new === [] || $entry['samples'] >= self::FIRST_SAMPLES || count($known) + count($new) > self::MAX_TOKENS) {
                continue;
            }
            $entry['samples']++;
            $entry['tokens'] = $known + array_fill_keys(array_keys($new), 1);
            $pending[$sheet] = $entry;
            $changed = true;
        }
        if ($changed) {
            $this->write($file, $pending);
        }
    }

    public function hasPending(): bool
    {
        return (glob($this->dir . 'pending/*.json') ?: []) !== [];
    }

    /**
     * Kurzfassungen aus den gemerkten Merkmalen neu erzeugen. `$all` rechnet auch Vorlagen ohne neue Merkmale neu (nach einer
     * Änderung der Ausnahmeliste).
     *
     * @param list<string> $keep Ausnahmen, siehe {@see CriticalCssReducer}
     * @return array{busy: bool, templates: int, sheets: int, skipped: int}
     */
    public function generate(array $keep = [], bool $all = false): array
    {
        $result = ['busy' => false, 'templates' => 0, 'sheets' => 0, 'skipped' => 0];
        $lock = JobLock::acquire(self::LOCK, 600, 'critical-css');
        if ($lock === null) {
            return ['busy' => true] + $result;
        }
        try {
            $keys = [];
            foreach (array_merge(glob($this->dir . 'pending/*.json') ?: [], $all ? (glob($this->dir . '*.json') ?: []) : []) as $file) {
                $keys[basename($file, '.json')] = true;
            }
            foreach (array_keys($keys) as $key) {
                $pendingFile = $this->dir . 'pending/' . $key . '.json';
                $pending = $this->read($pendingFile);
                $entries = [];
                foreach ($pending + $this->load((string) $key) as $sheet => $source) {
                    $entry = $this->build((array) $source, (array) ($this->load((string) $key)[$sheet] ?? []), $keep);
                    if ($entry !== null) {
                        $entries[$sheet] = $entry;
                        $result[empty($entry['skip']) ? 'sheets' : 'skipped']++;
                    }
                }
                $this->write($this->dir . $key . '.json', $entries);
                $this->loaded[(string) $key] = $entries;
                if (is_file($pendingFile)) {
                    unlink($pendingFile);
                }
                $result['templates']++;
            }
        } finally {
            $lock->release();
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $source gemerkte Seite oder bisherige Kurzfassung
     * @param array<string, mixed> $previous
     * @param list<string> $keep
     * @return array<string, mixed>|null null = Datei gibt es so nicht mehr
     */
    private function build(array $source, array $previous, array $keep): ?array
    {
        $file = (string) ($source['file'] ?? '');
        if (!is_file($file) || self::stamp($file) !== ($source['stamp'] ?? '')) {
            return null;
        }
        $tokens = (array) ($source['tokens'] ?? []);
        if (($previous['stamp'] ?? '') === $source['stamp']) {
            $tokens += (array) ($previous['tokens'] ?? []);
        }
        $url = (string) ($source['url'] ?? '');
        $full = AdminAssetMinifier::minifyCss(AssetOptimizerService::rebaseCssUrls((string) file_get_contents($file), $url));
        $entry = ['stamp' => $source['stamp'], 'file' => $file, 'url' => $url, 'full' => strlen($full)];
        $reduced = CriticalCssReducer::reduce($full, $tokens, $keep);
        if ($reduced === null) {
            Logger::instance()->withChannel('performance')->info('Stylesheet eignet sich nicht für kritisches CSS.', ['sheet' => $url]);

            return $entry + ['skip' => true, 'tokens' => []];
        }
        $size = strlen($reduced['css']);
        $entry['tokens'] = array_fill_keys($reduced['used'], 1);
        if ($size > self::SMALL_BYTES && $size > strlen($full) * self::MAX_SHARE) {
            return $entry + ['skip' => true];
        }

        return $entry + ['css' => $reduced['css'], 'missing' => array_fill_keys($reduced['missing'], 1)];
    }

    /** Alle Kurzfassungen und gemerkten Seiten löschen; liefert die Anzahl der Dateien. */
    public function clear(): int
    {
        $count = 0;
        foreach (array_merge(glob($this->dir . '*.json') ?: [], glob($this->dir . 'pending/*.json') ?: []) as $file) {
            $count += unlink($file) ? 1 : 0;
        }
        $this->loaded = [];

        return $count;
    }

    /** @return list<array{key: string, sheets: int, critical: int, full: int, updated_at: int}> Übersicht für den Admin */
    public function overview(): array
    {
        $rows = [];
        foreach (glob($this->dir . '*.json') ?: [] as $file) {
            $row = ['key' => basename($file, '.json'), 'sheets' => 0, 'critical' => 0, 'full' => 0, 'updated_at' => (int) filemtime($file)];
            foreach ($this->read($file) as $entry) {
                if (is_array($entry) && empty($entry['skip'])) {
                    $row['sheets']++;
                    $row['critical'] += strlen((string) ($entry['css'] ?? ''));
                    $row['full'] += (int) ($entry['full'] ?? 0);
                }
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return array<string, array<string, mixed>> */
    private function load(string $key): array
    {
        return $this->loaded[$key] ??= $this->read($this->dir . $key . '.json');
    }

    /** @return array<string, array<string, mixed>> */
    private function read(string $file): array
    {
        $raw = is_file($file) ? @file_get_contents($file) : false;

        return is_string($raw) ? array_filter(Json::decodeArray($raw, []), 'is_array') : [];
    }

    /** @param array<string, mixed> $data */
    private function write(string $file, array $data): void
    {
        if (\CMS\Http\ReadOnlyMode::active()) {
            return;
        }
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if ($json === false || @file_put_contents($temp, $json) !== strlen($json) || !@rename($temp, $file)) {
            @unlink($temp);
        }
    }
}
