<?php
/**
 * Vom CMS selbst erzeugte Quelldateien für die Upload-Prüfung (4.4.1).
 *
 * Uploads müssen aus einem HTTP-Upload stammen (`is_uploaded_file()`). Zusammengesetzte Teilstücke und Zuschnitte liegen
 * dagegen schon auf dem Server. Der erzeugende Dienst meldet genau diese Datei hier an; angenommen werden nur echte Dateien
 * im privaten Speicher, nur für die laufende Anfrage und nur aus dem Code. Ein Pfad aus einer Anfrage kommt nie hierher.
 *
 * @package CMSv2\Core\Services\Media
 */

declare(strict_types=1);

namespace CMS\Services\Media;

use CMS\Services\PrivateStorageService;

if (!defined('ABSPATH')) {
    exit;
}

final class LocalUploadSource
{
    /** @var array<string, true> */
    private static array $trusted = [];

    public static function trust(string $path): bool
    {
        $real = is_link($path) ? false : realpath($path);
        $root = realpath(PrivateStorageService::getInstance()->root());
        if ($real === false || $root === false || !is_file($real) || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            return false;
        }
        self::$trusted[$real] = true;

        return true;
    }

    public static function isTrusted(string $path): bool
    {
        if (self::$trusted === [] || $path === '') {
            return false;
        }
        $real = realpath($path);

        return $real !== false && isset(self::$trusted[$real]);
    }

    /**
     * Datei an ihren Platz verschieben. Zwischen zwei Dateisystemen wird kopiert und die Quelle danach entfernt.
     */
    public static function move(string $source, string $target): bool
    {
        if (!self::isTrusted($source)) {
            return false;
        }
        $real = (string) realpath($source);
        unset(self::$trusted[$real]);
        if (@rename($real, $target)) {
            return true;
        }
        if (!@copy($real, $target)) {
            @unlink($target);

            return false;
        }
        @unlink($real);

        return true;
    }

    /** Angemeldete Datei verwerfen (abgelehnter Upload). */
    public static function discard(string $path): void
    {
        $real = realpath($path);
        if ($real !== false && isset(self::$trusted[$real])) {
            unset(self::$trusted[$real]);
            @unlink($real);
        }
    }
}
