<?php
/**
 * Texte rund um Cookies in der Sprache der aufgerufenen Seite: Vorgaben aus `CMS/lang/`, eigene Texte des Betreibers je Sprache und die
 * Angaben, für die die Cookie-Verwaltung keine Tabellenspalte hat (englische Fassung, Dauer, „setzt keine Cookies“).
 *
 * @package CMSv2\Core\Services\Cookies
 */

declare(strict_types=1);

namespace CMS\Services\Cookies;

use CMS\Services\OptionStore;
use CMS\Services\TranslationService;

if (!defined('ABSPATH')) {
    exit;
}

final class CookieTexts
{
    /** JSON: `{"category": {"<slug>": {…}}, "service": {"<slug>": {…}}}`, Felder siehe FIELDS */
    public const OPTION = 'cookie_texts';

    /** @var array<string, list<string>> */
    public const FIELDS = [
        'category' => ['name_en', 'description_en'],
        'service' => ['name_en', 'description_en', 'duration', 'duration_en', 'no_cookies'],
    ];

    /** Sprache der Texte: unter `/en/…` die der Adresse, sonst die Sprache der Website (wie TranslationService::forRequest()). */
    public static function locale(): string
    {
        $locale = self::urlLocale();

        return $locale !== '' ? $locale : TranslationService::getInstance()->getLocale();
    }

    /** Sprachkürzel der aufgerufenen Adresse, '' ohne Kürzel. */
    public static function urlLocale(): string
    {
        try {
            $context = class_exists(\CMS\Router::class, false) ? \CMS\Router::instance()->getRequestContext() : [];
        } catch (\Throwable) {
            $context = [];
        }

        return !empty($context['is_localized']) ? (string) $context['locale'] : '';
    }

    /** @param array<string, string> $values Platzhalter, z. B. `{days}` */
    public static function text(string $key, ?string $locale = null, array $values = []): string
    {
        return strtr(TranslationService::getInstance()->translate('cookie.' . $key, 'default', [], $locale ?? self::locale()), $values);
    }

    /**
     * Gespeicherter Text ohne eigenes Feld je Sprache: In anderen Sprachen als Deutsch gilt die Übersetzung, solange der deutsche
     * Vorgabetext unverändert ist; eigene Texte bleiben.
     */
    public static function stored(string $key, string $stored): string
    {
        $locale = self::locale();
        if ($locale === 'de' || trim($stored) === '' || trim($stored) !== self::text($key, 'de')) {
            return $stored;
        }

        return self::text($key, $locale);
    }

    /** Einstellung mit englischem Feld `<option>_en`: außerhalb von Deutsch zuerst dieses, dann der eigene Text, sonst die Vorgabe. */
    public static function setting(string $option, string $key): string
    {
        $stored = self::ownSetting($option);
        if ($stored === '') {
            return self::text($key);
        }

        return $stored === trim(self::option($option)) ? self::stored($key, $stored) : $stored;
    }

    /** Wie setting(), ohne Vorgabe. */
    public static function ownSetting(string $option): string
    {
        $english = self::locale() !== 'de' ? trim(self::option($option . '_en')) : '';

        return $english !== '' ? $english : trim(self::option($option));
    }

    /**
     * Text einer Kategorie oder eines Dienstes in der Sprache der Seite.
     *
     * @param string $kind `category` oder `service`
     * @param string $field `name` oder `description`
     */
    public static function entry(string $kind, string $slug, string $field, string $stored): string
    {
        if (self::locale() !== 'de') {
            $english = self::extra($kind, $slug)[$field . '_en'] ?? '';
            if ($english !== '') {
                return $english;
            }
        }

        return self::stored($kind . '.' . $slug . '.' . $field, $stored);
    }

    /**
     * Zusätzliche Angaben zu einer Kategorie oder einem Dienst; fehlende Felder fehlen im Ergebnis.
     *
     * @return array<string, string>
     */
    public static function extra(string $kind, string $slug): array
    {
        return self::all()[$kind][$slug] ?? [];
    }

    /** @return array<string, array<string, array<string, string>>> */
    public static function all(): array
    {
        $stored = json_decode(self::option(self::OPTION), true);
        $texts = [];
        foreach (self::FIELDS as $kind => $fields) {
            foreach (is_array($stored) && is_array($stored[$kind] ?? null) ? $stored[$kind] : [] as $slug => $values) {
                foreach ($fields as $field) {
                    if (is_array($values) && is_string($values[$field] ?? null) && trim($values[$field]) !== '') {
                        $texts[$kind][(string) $slug][$field] = trim($values[$field]);
                    }
                }
            }
        }

        return $texts;
    }

    private static function option(string $name): string
    {
        return OptionStore::getInstance()->get($name) ?? '';
    }
}
