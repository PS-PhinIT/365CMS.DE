<?php
/**
 * Speicherkontingent für Mitglieder-Uploads (Audit 4.2.0, AP-06.6).
 *
 * Mitglieder laden über `/api/upload` in ihren eigenen Ordner `member/user-<id>`. Ohne Kontingent konnte ein Mitglied dort
 * beliebig viele Dateien ablegen, sobald Mitglieder-Uploads eingeschaltet sind. Das Kontingent zählt alle Dateien des
 * Ordners (auch Vorschaubilder) und gilt je Mitglied. Prüfung und Ablage laufen unter einer Dateisperre je Mitglied,
 * damit gleichzeitige Uploads das Kontingent nicht gemeinsam überschreiten.
 *
 * Standard: 200 MB. Mit der Konstante `CMS_MEMBER_UPLOAD_QUOTA_MB` in `config/app.php` änderbar, `0` hebt die Grenze auf.
 *
 * @package CMSv2\Core\Services\Media
 */

declare(strict_types=1);

namespace CMS\Services\Media;

if (!defined('ABSPATH')) {
    exit;
}

final class MemberUploadQuota
{
    public const DEFAULT_MB = 200;

    /** Grenze in Byte; 0 = ohne Grenze. */
    public static function limitBytes(): int
    {
        $megabytes = defined('CMS_MEMBER_UPLOAD_QUOTA_MB') ? max(0, (int) CMS_MEMBER_UPLOAD_QUOTA_MB) : self::DEFAULT_MB;

        return $megabytes * 1024 * 1024;
    }

    public static function allows(int $usedBytes, int $incomingBytes, int $limitBytes): bool
    {
        return $limitBytes <= 0 || max(0, $usedBytes) + max(0, $incomingBytes) <= $limitBytes;
    }

    /** Summe der Dateigrößen unterhalb eines Ordners (ohne symbolische Links); 0, wenn es ihn nicht gibt. */
    public static function directoryBytes(string $absoluteDirectory): int
    {
        if (!is_dir($absoluteDirectory)) {
            return 0;
        }
        $bytes = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($absoluteDirectory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && !$file->isLink()) {
                $bytes += (int) $file->getSize();
            }
        }

        return $bytes;
    }

    /**
     * Sperre je Mitglied (blockierend). Liefert den Dateizeiger oder null, wenn die Sperrdatei nicht angelegt werden kann;
     * dann prüft der Aufrufer ohne Sperre (das Kontingent gilt weiter, nur nicht exakt bei gleichzeitigen Uploads).
     *
     * @return resource|null
     */
    public static function lock(int $userId)
    {
        $directory = rtrim((string) ABSPATH, '/\\') . '/cache/locks';
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            return null;
        }
        $handle = @fopen($directory . '/member-upload-' . max(0, $userId) . '.lock', 'c');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /** @param resource|null $handle */
    public static function release($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
