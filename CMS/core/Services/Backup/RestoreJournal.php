<?php
declare(strict_types=1);

namespace CMS\Services\Backup;

use CMS\Json;
use CMS\Logger;
use CMS\Ops\JobLock;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Merker für den Datenbank-Import einer Wiederherstellung (4.4.6): `cache/.restore-journal.json` entsteht unmittelbar vor dem
 * ersten `DROP TABLE` und verschwindet, sobald die Datenbank vollständig eingespielt oder zurückgespielt ist. Endet der
 * Prozess dazwischen (Zeitlimit, Neustart), bleibt die Datei liegen: `index.php`, `orders.php`, `cron.php`, `cli.php` und
 * `update.php` sperren dann ohne Ablauf, bis `backup:restore` durchgelaufen ist. Notausgang: Datei von Hand löschen.
 */
final class RestoreJournal
{
    public const FILE = 'cache/.restore-journal.json';

    private function __construct()
    {
    }

    /** @return array{backup: string, rollback_backup: string, started_at: int}|null null = kein offener Import */
    public static function read(): ?array
    {
        $path = ABSPATH . self::FILE;
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return null;
        }
        // Auch ein unlesbarer Inhalt zählt: Die Datei selbst ist das Zeichen für den offenen Import.
        $data = Json::decodeArray((string) @file_get_contents($path, false, null, 0, 4096), []);

        return [
            'backup' => is_string($data['backup'] ?? null) ? $data['backup'] : '',
            'rollback_backup' => is_string($data['rollback_backup'] ?? null) ? $data['rollback_backup'] : '',
            'started_at' => is_int($data['started_at'] ?? null) ? $data['started_at'] : (int) @filemtime($path),
        ];
    }

    /** Offener Import, den kein laufender Prozess mehr bearbeitet. */
    public static function interrupted(): bool
    {
        return self::read() !== null && (JobLock::isHeldHere('backup') || !JobLock::isHeld('backup'));
    }

    /**
     * Ein vorhandener Merker bleibt stehen: Er nennt den Snapshot vom letzten vollständigen Stand; ein späterer Lauf hätte nur
     * noch den halben Bestand sichern können.
     */
    public static function begin(string $backup, string $rollbackBackup): void
    {
        if (self::read() !== null) {
            return;
        }
        $json = json_encode(['backup' => $backup, 'rollback_backup' => $rollbackBackup, 'started_at' => time()], JSON_UNESCAPED_SLASHES);
        if (!is_dir(dirname(ABSPATH . self::FILE)) || @file_put_contents(ABSPATH . self::FILE, (string) $json, LOCK_EX) === false) {
            Logger::instance()->withChannel('backup')->warning('Merker für den Datenbank-Import nicht anlegbar; ein Abbruch bliebe unerkannt.', ['path' => self::FILE]);
        }
    }

    public static function finish(): void
    {
        $path = ABSPATH . self::FILE;
        if (is_file($path) && !@unlink($path) && is_file($path)) {
            Logger::instance()->withChannel('backup')->critical('Merker für den Datenbank-Import nicht löschbar; die Website bleibt gesperrt, bis die Datei entfernt ist.', ['path' => self::FILE]);
        }
    }

    /** Klartext für Konsole und Adminbereich. */
    public static function describe(): string
    {
        $journal = self::read();
        if ($journal === null) {
            return '';
        }

        return 'Eine Wiederherstellung' . ($journal['backup'] !== '' ? ' (' . $journal['backup'] . ')' : '')
            . ' wurde am ' . date('d.m.Y H:i', $journal['started_at']) . ' mitten im Datenbank-Import abgebrochen; die Datenbank ist unvollständig und die Website gesperrt.'
            . ' Abhilfe: backup:restore erneut ausführen'
            . ($journal['rollback_backup'] !== '' ? ', für den Stand davor mit dem Rollback-Snapshot ' . $journal['rollback_backup'] : '') . '.';
    }
}
