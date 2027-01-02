<?php
/**
 * Gepufferter Aufrufzähler für Beiträge (Audit 4.3.6, PERF-06)
 *
 * Bis 4.3.5 schrieb jeder gezählte Aufruf einer Beitragsseite `UPDATE posts SET views = views + 1` (Schreiblast und
 * Zeilensperre auf der meistgelesenen Tabelle). Jetzt hängt ein Aufruf nur die Beitrags-ID an eine Pufferdatei im
 * Cache-Ordner an (ohne Datenbank). Höchstens einmal je FLUSH_INTERVAL Sekunden übernimmt der Aufruf, der die Sperre
 * bekommt, den Puffer und schreibt alle Zähler mit einer Sammelanweisung (`views = views + CASE id … END`, bis zu
 * BATCH_SIZE Beiträge je Anweisung). `updated_at` bleibt dabei unverändert.
 *
 * Folge: „Aufrufe“ in Admin-Listen und „Beliebt“ hinken bis zu FLUSH_INTERVAL Sekunden (bzw. bis zum nächsten Aufruf
 * danach) hinterher. Mehrere Webserver haben je einen eigenen Puffer; jeder schreibt seine Zähler selbst.
 *
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

final class PostViewCounter
{
    /** Sekunden zwischen zwei Sammel-Schreibvorgängen. */
    public const FLUSH_INTERVAL = 60;

    /** Beiträge je Sammelanweisung. */
    public const BATCH_SIZE = 500;

    private const BUFFER_FILE = 'post-views.buffer';
    private const MARKER_FILE = 'post-views.flushed';

    private static ?string $directoryOverride = null;

    /** Nur für Tests: anderer Ordner für Puffer und Marker. */
    public static function useDirectory(?string $directory): void
    {
        self::$directoryOverride = $directory !== null ? rtrim($directory, '/') . '/' : null;
    }

    /**
     * Merkt einen Aufruf vor und schreibt den Puffer, wenn der letzte Sammel-Schreibvorgang lange genug her ist.
     */
    public static function record(int $postId): void
    {
        // „Als Benutzer ansehen“ (4.5.4) zählt nicht.
        if (\CMS\Http\ReadOnlyMode::active()) {
            return;
        }
        if ($postId <= 0) {
            return;
        }

        $directory = self::directory();
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            return;
        }

        if (file_put_contents($directory . self::BUFFER_FILE, $postId . "\n", FILE_APPEND | LOCK_EX) === false) {
            return;
        }

        self::flushIfDue();
    }

    /**
     * Schreibt den Puffer, wenn seit dem letzten Mal FLUSH_INTERVAL Sekunden vergangen sind. Beim ersten Aufruf ohne
     * Marker beginnt die Frist erst.
     *
     * @return int geschriebene Beiträge (0 = nichts zu tun oder nicht fällig)
     */
    public static function flushIfDue(): int
    {
        if (\CMS\Http\ReadOnlyMode::active()) {
            return 0;
        }
        $marker = self::directory() . self::MARKER_FILE;
        clearstatcache(true, $marker);
        if (!is_file($marker)) {
            touch($marker);

            return 0;
        }

        $last = (int) filemtime($marker);
        if ($last > 0 && time() - $last < self::FLUSH_INTERVAL) {
            return 0;
        }

        return self::flush(false);
    }

    /**
     * Schreibt alle vorgemerkten Aufrufe sofort (auch für Wartung und Tests). Nur ein Prozess gleichzeitig.
     *
     * @param bool $force false = nach dem Sperren erneut prüfen, ob die Frist abgelaufen ist (paralleler Lauf)
     * @return int geschriebene Beiträge
     */
    public static function flush(bool $force = true): int
    {
        if (\CMS\Http\ReadOnlyMode::active()) {
            return 0;
        }
        $directory = self::directory();
        $marker = $directory . self::MARKER_FILE;
        $handle = fopen($marker, 'c');
        if ($handle === false) {
            return 0;
        }

        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return 0;
            }
            clearstatcache(true, $marker);
            if (!$force && time() - (int) filemtime($marker) < self::FLUSH_INTERVAL) {
                return 0;
            }
            // Frist neu beginnen, bevor geschrieben wird: parallele Aufrufe sehen sofort „nicht fällig“.
            touch($marker);

            $buffer = $directory . self::BUFFER_FILE;
            if (!is_file($buffer)) {
                return 0;
            }

            $claimed = $buffer . '.' . bin2hex(random_bytes(4));
            if (!rename($buffer, $claimed)) {
                return 0;
            }

            $counts = self::readCounts($claimed);
            try {
                self::writeCounts($counts);
            } catch (\Throwable $e) {
                // Zähler nicht verlieren: zurück in den Puffer, der nächste Lauf versucht es erneut.
                $lines = '';
                foreach ($counts as $postId => $count) {
                    $lines .= str_repeat($postId . "\n", min($count, 100000));
                }
                file_put_contents($buffer, $lines, FILE_APPEND | LOCK_EX);
                error_log('PostViewCounter: Schreiben fehlgeschlagen: ' . substr($e->getMessage(), 0, 200));
                $counts = [];
            } finally {
                if (is_file($claimed)) {
                    unlink($claimed);
                }
            }

            return count($counts);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @return array<int,int> Beitrags-ID => Anzahl
     */
    private static function readCounts(string $file): array
    {
        $handle = fopen($file, 'r');
        if ($handle === false) {
            return [];
        }

        // Schreiber, die die Datei vor dem Umbenennen geöffnet haben, sind fertig, sobald die Sperre frei ist.
        flock($handle, LOCK_SH);
        $counts = [];
        while (($line = fgets($handle)) !== false) {
            $postId = (int) trim($line);
            if ($postId > 0) {
                $counts[$postId] = ($counts[$postId] ?? 0) + 1;
            }
        }
        flock($handle, LOCK_UN);
        fclose($handle);
        ksort($counts);

        return $counts;
    }

    /**
     * @param array<int,int> $counts
     */
    private static function writeCounts(array $counts): void
    {
        if ($counts === []) {
            return;
        }

        $db = Database::instance();
        $table = $db->getPrefix() . 'posts';
        foreach (array_chunk($counts, self::BATCH_SIZE, true) as $chunk) {
            $cases = [];
            $params = [];
            foreach ($chunk as $postId => $count) {
                $cases[] = 'WHEN ? THEN ?';
                $params[] = (int) $postId;
                $params[] = (int) $count;
            }
            $ids = array_map('intval', array_keys($chunk));
            $params = array_merge($params, $ids);
            // `updated_at = updated_at` verhindert, dass ON UPDATE CURRENT_TIMESTAMP Aufrufe als Änderung stempelt.
            $db->execute(
                "UPDATE {$table} SET views = views + CASE id " . implode(' ', $cases) . ' ELSE 0 END, updated_at = updated_at'
                . ' WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
                $params
            );
        }
    }

    private static function directory(): string
    {
        return self::$directoryOverride ?? (ABSPATH . 'cache/');
    }
}
