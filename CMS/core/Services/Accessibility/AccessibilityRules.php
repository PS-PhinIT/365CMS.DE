<?php
/**
 * Regeln des Prüfers für Barrierefreiheit (4.5.4, V50-13): Schlüssel, Gewicht und Texte.
 *
 * Nach einer Änderung an den Regeln oder an ihrer Auswertung steigt VERSION; der nächste Lauf prüft dann alle Inhalte neu.
 *
 * @package CMSv2\Core\Services\Accessibility
 */

declare(strict_types=1);

namespace CMS\Services\Accessibility;

if (!defined('ABSPATH')) {
    exit;
}

final class AccessibilityRules
{
    public const VERSION = 1;

    public const ERROR = 'error';
    public const HINT = 'hint';

    public const IMAGE_ALT_MISSING = 'image-alt-missing';
    public const IMAGE_ALT_FILENAME = 'image-alt-filename';
    public const IMAGE_LINK_ALT = 'image-link-alt';
    public const LINK_EMPTY = 'link-empty';
    public const LINK_GENERIC = 'link-generic';
    public const LINK_RAW_URL = 'link-raw-url';
    public const HEADING_SKIP = 'heading-skip';
    public const HEADING_H1 = 'heading-h1';
    public const HEADING_EMPTY = 'heading-empty';
    public const TABLE_NO_HEADER = 'table-no-header';
    public const EMBED_NO_CAPTION = 'embed-no-caption';
    public const DUPLICATE_ID = 'duplicate-id';
    public const DETAILS_SUMMARY = 'details-summary';

    /** @var array<string, string> Regel => Gewicht */
    public const SEVERITIES = [
        self::IMAGE_ALT_MISSING => self::ERROR,
        self::IMAGE_ALT_FILENAME => self::ERROR,
        self::IMAGE_LINK_ALT => self::ERROR,
        self::LINK_EMPTY => self::ERROR,
        self::LINK_GENERIC => self::HINT,
        self::LINK_RAW_URL => self::HINT,
        self::HEADING_SKIP => self::ERROR,
        self::HEADING_H1 => self::HINT,
        self::HEADING_EMPTY => self::ERROR,
        self::TABLE_NO_HEADER => self::ERROR,
        self::EMBED_NO_CAPTION => self::HINT,
        self::DUPLICATE_ID => self::HINT,
        self::DETAILS_SUMMARY => self::HINT,
    ];

    /** Regeln, die ein Bild ohne brauchbaren Alternativtext melden. */
    public const IMAGE_RULES = [self::IMAGE_ALT_MISSING, self::IMAGE_ALT_FILENAME, self::IMAGE_LINK_ALT];

    /** Gründe, aus denen sich ein Fund ausblenden lässt: „Schmuckbild“, „Anders gelöst“, „Fehlalarm“. */
    public const IGNORE_REASONS = ['decorative', 'solved', 'false_alarm'];

    private function __construct()
    {
    }

    public static function label(string $rule): string
    {
        return self::text('rule.' . $rule, $rule);
    }

    /** Was fehlt und wie es sich beheben lässt. */
    public static function help(string $rule): string
    {
        return self::text('help.' . $rule, '');
    }

    /**
     * @param string $rule Regel des Fundes; „Schmuckbild“ passt nur zu Bildern. Leer = alle Gründe.
     * @return array<string, string> Grund => Bezeichnung
     */
    public static function ignoreReasons(string $rule = ''): array
    {
        $reasons = [];
        foreach (self::IGNORE_REASONS as $reason) {
            if ($reason === 'decorative' && $rule !== '' && !in_array($rule, self::IMAGE_RULES, true)) {
                continue;
            }
            $reasons[$reason] = self::text('reason.' . $reason, $reason);
        }

        return $reasons;
    }

    /** Fester Hinweis, der bei jedem Ergebnis steht. */
    public static function notice(): string
    {
        return self::text('notice', 'Das ist eine Prüfhilfe für Inhalte. Sie findet nur einen Teil möglicher Barrieren und ist kein Nachweis, dass deine Website gesetzliche Vorgaben erfüllt.');
    }

    private static function text(string $key, string $fallback): string
    {
        $key = 'accessibility.' . $key;
        $text = function_exists('__') ? (string) __($key) : $key;

        return $text !== '' && $text !== $key ? $text : $fallback;
    }
}
