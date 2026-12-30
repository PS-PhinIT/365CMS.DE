<?php
/**
 * Inhaltssprachen der Website (4.4.0, V44-02).
 *
 * Deutsch und Englisch sind fest eingebaut und stehen in eigenen Spalten (`title`, `title_en` …). Jede weitere Sprache wird unter
 * *Werkzeuge → Übersetzungen* eingeschaltet; ihre Texte stehen ausschließlich in `content_translations`.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\Services\OptionStore;

if (!defined('ABSPATH')) {
    exit;
}

final class LocaleRegistry
{
    public const OPTION = 'content_additional_locales';
    public const FALLBACK_OPTION = 'content_locale_fallback';

    public const SOURCE = 'de';

    /** Sprachen mit eigenen Spalten in den Inhaltstabellen. */
    public const COLUMN_LOCALES = ['de', 'en'];

    /** Fehlt eine Sprachfassung: 404 (ab Werk) oder vorübergehende Weiterleitung auf die deutsche Fassung. */
    public const FALLBACKS = ['not_found', 'redirect'];
    public const FALLBACK_TYPES = ['post', 'page'];

    public const MAX_ADDITIONAL = 20;

    /** Kennung => [deutscher Name, Eigenname, og:locale]. */
    public const KNOWN = [
        'de' => ['Deutsch', 'Deutsch', 'de_DE'],
        'en' => ['Englisch', 'English', 'en_US'],
        'ar' => ['Arabisch', 'العربية', 'ar_AR'],
        'bg' => ['Bulgarisch', 'Български', 'bg_BG'],
        'ca' => ['Katalanisch', 'Català', 'ca_ES'],
        'cs' => ['Tschechisch', 'Čeština', 'cs_CZ'],
        'da' => ['Dänisch', 'Dansk', 'da_DK'],
        'el' => ['Griechisch', 'Ελληνικά', 'el_GR'],
        'es' => ['Spanisch', 'Español', 'es_ES'],
        'et' => ['Estnisch', 'Eesti', 'et_EE'],
        'fi' => ['Finnisch', 'Suomi', 'fi_FI'],
        'fr' => ['Französisch', 'Français', 'fr_FR'],
        'he' => ['Hebräisch', 'עברית', 'he_IL'],
        'hr' => ['Kroatisch', 'Hrvatski', 'hr_HR'],
        'hu' => ['Ungarisch', 'Magyar', 'hu_HU'],
        'it' => ['Italienisch', 'Italiano', 'it_IT'],
        'ja' => ['Japanisch', '日本語', 'ja_JP'],
        'ko' => ['Koreanisch', '한국어', 'ko_KR'],
        'lt' => ['Litauisch', 'Lietuvių', 'lt_LT'],
        'lv' => ['Lettisch', 'Latviešu', 'lv_LV'],
        'nb' => ['Norwegisch (Bokmål)', 'Norsk bokmål', 'nb_NO'],
        'nl' => ['Niederländisch', 'Nederlands', 'nl_NL'],
        'pl' => ['Polnisch', 'Polski', 'pl_PL'],
        'pt' => ['Portugiesisch', 'Português', 'pt_PT'],
        'pt-br' => ['Portugiesisch (Brasilien)', 'Português (Brasil)', 'pt_BR'],
        'ro' => ['Rumänisch', 'Română', 'ro_RO'],
        'ru' => ['Russisch', 'Русский', 'ru_RU'],
        'sk' => ['Slowakisch', 'Slovenčina', 'sk_SK'],
        'sl' => ['Slowenisch', 'Slovenščina', 'sl_SI'],
        'sr' => ['Serbisch', 'Српски', 'sr_RS'],
        'sv' => ['Schwedisch', 'Svenska', 'sv_SE'],
        'tr' => ['Türkisch', 'Türkçe', 'tr_TR'],
        'uk' => ['Ukrainisch', 'Українська', 'uk_UA'],
        'zh' => ['Chinesisch', '中文', 'zh_CN'],
    ];

    /** @var list<string>|null */
    private static ?array $additional = null;

    /** @var array<string, string>|null */
    private static ?array $fallbacks = null;

    /**
     * Eingeschaltete weitere Sprachen (ohne Deutsch und Englisch).
     *
     * @return list<string>
     */
    public static function additional(): array
    {
        if (self::$additional !== null) {
            return self::$additional;
        }
        try {
            $stored = json_decode((string) (OptionStore::getInstance()->get(self::OPTION) ?? ''), true);
        } catch (\Throwable) {
            return [];
        }

        return self::$additional = self::clean(is_array($stored) ? $stored : []);
    }

    /**
     * @param array<mixed> $locales
     * @return list<string>
     */
    public static function clean(array $locales): array
    {
        $clean = [];
        foreach ($locales as $locale) {
            $locale = is_string($locale) ? strtolower(trim($locale)) : '';
            if (isset(self::KNOWN[$locale]) && !in_array($locale, self::COLUMN_LOCALES, true)) {
                $clean[$locale] = $locale;
            }
        }
        ksort($clean);

        return array_slice(array_values($clean), 0, self::MAX_ADDITIONAL);
    }

    /** Stehen die Texte der Sprache nur in `content_translations`? */
    public static function isTableLocale(string $locale): bool
    {
        return !in_array($locale, self::COLUMN_LOCALES, true) && in_array($locale, self::additional(), true);
    }

    public static function label(string $locale): string
    {
        return self::KNOWN[$locale][0] ?? strtoupper($locale);
    }

    public static function nativeLabel(string $locale): string
    {
        return self::KNOWN[$locale][1] ?? strtoupper($locale);
    }

    public static function ogLocale(string $locale): string
    {
        return self::KNOWN[$locale][2] ?? (preg_match('/^[a-z]{2}$/', $locale) === 1 ? $locale . '_' . strtoupper($locale) : str_replace('-', '_', $locale));
    }

    /** Wert für `lang` und `hreflang` (Region groß: `pt-BR`). */
    public static function languageTag(string $locale): string
    {
        [$language, $region] = array_pad(explode('-', $locale, 2), 2, '');

        return $region !== '' ? $language . '-' . strtoupper($region) : $language;
    }

    /** Schreibrichtung für `dir`. */
    public static function direction(string $locale): string
    {
        return in_array($locale, ['ar', 'he'], true) ? 'rtl' : 'ltr';
    }

    /** Startseite einer Sprache (`/en`, `/fr/`) oder der Website, Pfad ohne Unterverzeichnis der Installation. */
    public static function isLocaleHome(string $path): bool
    {
        $path = trim($path, '/');

        return $path === '' || $path === 'en' || in_array($path, self::additional(), true);
    }

    /** Verhalten bei fehlender Sprachfassung. */
    public static function fallbackFor(string $type): string
    {
        if (self::$fallbacks === null) {
            try {
                $stored = json_decode((string) (OptionStore::getInstance()->get(self::FALLBACK_OPTION) ?? ''), true);
            } catch (\Throwable) {
                $stored = [];
            }
            self::$fallbacks = is_array($stored) ? array_filter($stored, 'is_string') : [];
        }
        $value = self::$fallbacks[$type] ?? '';

        return in_array($value, self::FALLBACKS, true) ? $value : 'not_found';
    }

    /** Nach dem Speichern der Einstellung (und in Tests). */
    public static function flush(): void
    {
        self::$additional = null;
        self::$fallbacks = null;
    }
}
