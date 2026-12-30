<?php
/**
 * Pfade unter `uploads/` (4.4.6). Neue Namen bestehen nur aus A–Z, 0–9, Punkt, Strich und Unterstrich. Ordner mit Umlaut oder
 * Leerzeichen, die frühere Versionen anlegen ließen oder die per FTP entstanden sind, bleiben trotzdem bedienbar.
 *
 * @package CMSv2\Core\Services\Media
 */

declare(strict_types=1);

namespace CMS\Services\Media;

if (!defined('ABSPATH')) {
    exit;
}

final class ManagedPath
{
    private const UMLAUTS = ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ẞ' => 'SS'];

    /** Bereinigter relativer Pfad oder ''. Mit `$root` gelten andere Zeichen als die neuer Namen nur für Vorhandenes. */
    public static function normalize(string $path, ?string $root = null): string
    {
        $path = trim(str_replace('\\', '/', $path));
        $path = trim(preg_replace('#/+#', '/', $path) ?? '', '/');
        if ($path === '' || str_contains($path, '..') || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return '';
        }
        if (preg_match('#^[A-Za-z0-9._\-/]+$#', $path) === 1) {
            return $path;
        }
        if (preg_match('#^[^:*?"<>|]+$#u', $path) !== 1 || preg_match('#(?:^|/)\.#', $path) === 1) {
            return '';
        }
        if ($root === null) {
            return $path;
        }
        $absolute = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);

        return file_exists($absolute) || (str_contains($path, '/') && is_dir(dirname($absolute))) ? $path : '';
    }

    /** Name eines neuen oder umbenannten Ordners: Umlaute umschreiben, alles andere wird zum Bindestrich; '' = unbrauchbar. */
    public static function folderName(string $name): string
    {
        // Slug::transliterate() schreibt klein; Ordnernamen behalten ihre Großbuchstaben. macOS liefert Umlaute zerlegt.
        $intl = class_exists(\Normalizer::class);
        $name = strtr(trim($intl ? (\Normalizer::normalize($name) ?: $name) : $name), self::UMLAUTS);
        $name = $intl ? (preg_replace('/\p{Mn}+/u', '', \Normalizer::normalize($name, \Normalizer::FORM_KD) ?: $name) ?? '') : $name;
        $name = preg_replace('/[^A-Za-z0-9._-]+/u', '-', $name) ?? '';
        $name = preg_replace('/-{2,}/', '-', str_replace('..', '-', $name)) ?? '';

        return trim(substr(trim($name, '._-'), 0, 80), '._-');
    }
}
