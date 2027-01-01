<?php
/**
 * Macht die Ausgabe einer eigenen Theme-Vorlage der Cookie-Seite richtig (4.5.2, V45-COOKIE). Ältere Vorlagen zeigen Knöpfe und
 * „wird geladen“, auch wenn kein Banner läuft. Geändert werden nur Elemente mit den Attributen `data-cms-consent-*`.
 *
 * @package CMSv2\Core\Services\Cookies
 */

declare(strict_types=1);

namespace CMS\Services\Cookies;

use CMS\Security;

if (!defined('ABSPATH')) {
    exit;
}

final class CookiePageOutput
{
    /** Attribute eines Tags, auch mit `>` in Anführungszeichen */
    private const ATTRIBUTES = '(?:[^>"\']|"[^"]*"|\'[^\']*\')*';

    public static function adapt(string $html, bool $banner): string
    {
        $start = strpos($html, 'data-cms-consent-page');
        if ($start === false || str_contains($html, 'class="cms-cookie-page"')) {
            return $html;
        }
        $start = (int) strrpos(substr($html, 0, $start), '<');
        [$head, $page] = [substr($html, 0, $start), substr($html, $start)];

        return $banner ? self::withBanner($head, $page) : $head . self::withoutBanner($page);
    }

    private static function withoutBanner(string $page): string
    {
        $page = self::replace('~<input\b' . self::ATTRIBUTES . '\sdata-cms-consent-(?:action|button)\b' . self::ATTRIBUTES . '>~i', static fn (): string => '', $page);
        $page = self::inner($page, '(?:action|button)', static fn (): null => null);
        $page = self::inner($page, 'status-text', static fn (): string => CookieTexts::text('page.no_banner_short'));
        $page = self::inner($page, 'status-detail', static fn (): string => CookieTexts::text('page.no_banner'));
        $page = self::inner($page, 'category-status', static fn (string $tag): ?string => self::isNecessary($tag) ? CookieTexts::text('always_active') : null);

        return self::replace('~(\sdata-cms-consent-state\s*=\s*["\'])loading(["\'])~i', static fn (array $m): string => $m[1] . 'disabled' . $m[2], $page);
    }

    /** Bis das Skript läuft, steht die Auswahl nicht fest. Ohne JavaScript bleibt es dabei, deshalb ein Hinweis statt der Knöpfe. */
    private static function withBanner(string $head, string $page): string
    {
        $page = self::inner($page, 'status-text', static fn (): string => CookieTexts::text('page.choice_heading'));
        $page = self::inner($page, 'status-detail', static fn (): string => CookieTexts::text('page.scope'));
        $page = self::inner($page, 'category-status', static fn (string $tag): string|false => self::isNecessary($tag) ? CookieTexts::text('always_active') : false);
        $notice = CookiePageView::scriptNotice();
        $page = self::replace('~<[a-z][a-z0-9-]*\b' . self::ATTRIBUTES . '\sdata-cms-consent-action\b~is', static fn (array $m): string => $notice . $m[0], $page, 1);
        $style = '<noscript><style ' . Security::instance()->nonceAttr() . '>[data-cms-consent-action]{display:none!important}</style></noscript>';
        $end = stripos($head, '</head>');

        return ($end === false ? $head : substr($head, 0, $end) . $style . "\n" . substr($head, $end)) . $page;
    }

    private static function isNecessary(string $tag): bool
    {
        return preg_match('~category-status\s*=\s*["\']necessary["\']~', $tag) === 1;
    }

    /** @param \Closure(string): (string|false|null) $text neuer Inhalt zum Anfangstag; null = Element entfällt, false = bleibt */
    private static function inner(string $page, string $attribute, \Closure $text): string
    {
        return self::replace(
            // Gruppe 3: Inhalt bis zum passenden Endtag, auch wenn darin Elemente derselben Art stehen.
            '~(<([a-z][a-z0-9-]*)\b' . self::ATTRIBUTES . '\sdata-cms-consent-' . $attribute . '\b' . self::ATTRIBUTES . '>)'
                . '((?:[^<]++|<(?!/?\2\b)|<\2\b' . self::ATTRIBUTES . '>(?3)</\2\s*>)*+)(</\2\s*>)~i',
            static function (array $m) use ($text): string {
                $value = $text($m[1]);
                if ($value === false) {
                    return $m[0];
                }

                return $value === null ? '' : $m[1] . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . $m[4];
            },
            $page
        );
    }

    /** @param \Closure(array<int, string>): string $callback */
    private static function replace(string $pattern, \Closure $callback, string $page, int $limit = -1): string
    {
        // Scheitert der Ausdruck an einer ungewöhnlichen Vorlage, bleibt deren Ausgabe unverändert.
        return preg_replace_callback($pattern, $callback, $page, $limit) ?? $page;
    }
}
