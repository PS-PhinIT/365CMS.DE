<?php
/**
 * Texte der Upload-Seite (4.5.2): Oberfläche in der Sprache der Anfrage und Bereinigung fremder Eingaben.
 *
 * @package CMSv2\Core\Services\PublicUpload
 */

declare(strict_types=1);

namespace CMS\Services\PublicUpload;

use CMS\Services\TranslationService;

if (!defined('ABSPATH')) {
    exit;
}

final class UploadText
{
    private function __construct()
    {
    }

    /**
     * @param string|null $locale null = Sprache der Website (Verwaltung)
     * @param array<string, string> $replace `{name}` => Wert, nicht maskiert
     */
    public static function t(string $key, ?string $locale = null, array $replace = []): string
    {
        try {
            $text = TranslationService::getInstance()->translate($key, 'default', [], $locale);
        } catch (\Throwable) {
            $text = $key;
        }

        return strtr($text, $replace);
    }

    /**
     * Entfernt Steuerzeichen und Zeichen, die die Schreibrichtung ändern oder unsichtbar sind. HTML bleibt Text; maskiert wird bei der Ausgabe.
     */
    public static function clean(string $value, int $maxLength, bool $multiline = false): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", mb_scrub($value, 'UTF-8'));
        // Nur ZWJ und ZWNJ bleiben: Emoji und einige Schriften brauchen sie, die Richtung ändern sie nicht.
        $value = (string) preg_replace('/(?![\x{200C}\x{200D}])[\p{Cf}\x{2028}\x{2029}]/u', '', $value);
        $value = (string) preg_replace($multiline ? '/[^\P{Cc}\n\t]/u' : '/\p{Cc}+/u', $multiline ? '' : ' ', $value);

        return trim(mb_substr(trim($value), 0, max(1, $maxLength), 'UTF-8'));
    }

    /** Anzeigename einer Datei ohne Pfad; die Endung bleibt auch beim Kürzen erhalten. */
    public static function fileName(string $name, int $maxLength = 190): string
    {
        $name = str_replace('\\', '/', mb_scrub($name, 'UTF-8'));
        $name = (string) substr((string) strrchr('/' . $name, '/'), 1);
        // Hier auch ZWJ und ZWNJ: In einem Dateinamen täuschen unsichtbare Zeichen nur.
        $name = (string) preg_replace('/[\p{Cf}\x{2028}\x{2029}]/u', '', $name);
        $name = trim((string) preg_replace('/[\p{Cc}"<>:|?*]+/u', '_', $name), " .\t");
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($name, \Normalizer::FORM_C);
            $name = is_string($normalized) ? $normalized : $name;
        }
        if (mb_strlen($name, 'UTF-8') > $maxLength) {
            $extension = pathinfo($name, PATHINFO_EXTENSION);
            $extension = $extension !== '' && strlen($extension) <= 20 ? '.' . $extension : '';
            $name = rtrim(mb_substr($name, 0, $maxLength - mb_strlen($extension, 'UTF-8'), 'UTF-8'), ' .') . $extension;
        }

        return $name;
    }

    /** „12 MB“, für Meldungen; ganze Zahlen ohne Nachkommastelle. */
    public static function bytes(int $bytes, ?string $locale = null): string
    {
        $value = $bytes;
        $unit = 'Byte';
        foreach (['KB', 'MB', 'GB', 'TB'] as $next) {
            if ($value < 1024) {
                break;
            }
            $value /= 1024;
            $unit = $next;
        }
        $number = rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');

        return ($locale !== null && str_starts_with(strtolower($locale), 'en') ? $number : str_replace('.', ',', $number)) . ' ' . $unit;
    }
}
