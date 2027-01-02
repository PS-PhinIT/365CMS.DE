<?php
declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Router;
use CMS\Services\TranslationService;

if (!defined('ABSPATH')) {
    exit;
}

/** Texte der Zugriffsregeln aus der Sprachdatei, Abschnitt `content_access` (4.6.1). */
final class AccessText
{
    private function __construct()
    {
    }

    /**
     * @param array<string, string|int> $values Platzhalter `{name}` => Wert
     * @param string|null $locale Sprache der Seite; null = Sprache der Verwaltung
     */
    public static function get(string $key, array $values = [], ?string $locale = null): string
    {
        $text = TranslationService::getInstance()->translate('content_access.' . $key, locale: $locale);

        return strtr($text, array_combine(array_map(static fn (string $name): string => '{' . $name . '}', array_keys($values)), array_map(strval(...), $values)));
    }

    /** Sprache der aufgerufenen Seite, auch eine weitere Inhaltssprache; ohne Anfrage Deutsch. */
    public static function requestLocale(): string
    {
        try {
            return strtolower(Router::instance()->getRequestLocale()) ?: 'de';
        } catch (\Throwable) {
            return 'de';
        }
    }

    /**
     * Aufzählung mit höchstens fünf Namen, dazu die Zahl der übrigen.
     *
     * @param list<string> $names
     */
    public static function names(array $names): string
    {
        $shown = implode(', ', array_map(static fn (string $name): string => '„' . $name . '“', array_slice($names, 0, 5)));

        return count($names) > 5 ? $shown . ' ' . self::get('and_more', ['count' => count($names) - 5]) : $shown;
    }

    /**
     * Wer eine Regel an einer Stelle verwendet, als ein Satzteil: „3 Beiträge, 1 Seite, Kategorie „Intern““. Leer ohne Verwendung.
     *
     * @param array{posts: int, pages: int, entries: int, categories: list<string>, types: list<string>, blocks: int, revisions?: int} $usage Ergebnis von AccessRuleRepository::usage()
     */
    public static function usage(array $usage): string
    {
        $parts = [];
        foreach (['posts', 'pages', 'entries', 'blocks'] as $name) {
            if ($usage[$name] > 0) {
                $parts[] = self::get('usage.' . $name . ($usage[$name] === 1 ? '_one' : ''), ['count' => $usage[$name]]);
            }
        }
        foreach (['categories', 'types'] as $name) {
            if ($usage[$name] !== []) {
                $parts[] = self::get('usage.' . $name, ['names' => self::names($usage[$name])]);
            }
        }

        if (($usage['revisions'] ?? 0) > 0) {
            $parts[] = self::get('usage.revisions' . ($usage['revisions'] === 1 ? '_one' : ''), ['count' => $usage['revisions']]);
        }

        return implode(', ', $parts);
    }
}
