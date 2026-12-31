<?php
/**
 * Linkregel für Nutzerinhalte beim Ausgeben (4.5.0): Links aus Forenbeiträgen und Signaturen tragen immer `ugc`, dazu
 * `nofollow`, solange der Schalter unter „Voreinstellungen für den Block-Editor“ an ist (Vorgabe).
 *
 * Gespeichert steht immer `nofollow ugc` (PurifierService, ProfileService). Bei ausgeschaltetem Schalter nimmt diese Klasse
 * `nofollow` erst aus der Ausgabe; gespeicherte Beiträge bleiben, wie sie sind, und der Schalter wirkt in beide Richtungen sofort.
 * Kommentare sind reiner Text ohne Links.
 *
 * @package CMSv2\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content;

use CMS\Services\EditorJs\EditorDefaults;

if (!defined('ABSPATH')) {
    exit;
}

final class UgcLinkPolicy
{
    /** @param string $html bereits gereinigtes HTML */
    public static function apply(string $html): string
    {
        if (stripos($html, 'nofollow') === false || EditorDefaults::ugcNofollow()) {
            return $html;
        }

        return preg_replace_callback('/(<a\s(?:[^>"]|"[^"]*")*?\srel="|<a\srel=")([^"]*)(")/i', static function (array $match): string {
            $tokens = preg_split('/\s+/', strtolower(trim($match[2]))) ?: [];
            if (!in_array('ugc', $tokens, true)) {
                return $match[0];
            }

            return $match[1] . implode(' ', array_values(array_diff($tokens, ['nofollow']))) . $match[3];
        }, $html) ?? $html;
    }
}
