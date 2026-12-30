<?php
/**
 * Linkregel beim Ausgeben (4.3.5, S-06, D435-05/D435-06/D435-21).
 *
 * Ist ein Inhalt als „Anzeige“ gekennzeichnet, bekommen alle **externen** Links (`LinkRelPolicy::isExternal`)
 * `sponsored` und – nach Einstellung `seo_sponsored_add_nofollow`, Standard an – `nofollow`. Interne Links,
 * `mailto:`, `tel:` und Anker bleiben unverändert. Die Regel fügt nur hinzu (fehlende Tokens hinten), entfernt und
 * sortiert nichts, ist idempotent und schreibt das gespeicherte JSON nie um. Sie arbeitet auf dem fertigen HTML und
 * erfasst damit Inline-Links und alle URL-Felder von Blöcken (Button, Link-Karte, Anhänge, Embed, Timeline …).
 *
 * Aufrufstellen: `Router::prepareRenderableContent()` direkt nach dem Filter `content_render` (Einzelansicht,
 * Vorschau-Link, PDF) und `FeedService` direkt nach `purify()` (RSS-Volltext umgeht `content_render`).
 *
 * Filter `cms_link_rel_policy` (pro externem und internem `<a href>`, nur wenn ein Callback registriert ist):
 * `list<string> $add, string $href, string $rel, LinkContext $context, bool $external` → Liste der anzuhängenden
 * Tokens. Nur Werte aus `LinkRelPolicy::ALLOWED_REL` werden übernommen; vorhandene Tokens lassen sich nicht entfernen.
 *
 * Ohne Kennzeichnung und ohne Filter-Callback kommt das HTML byte-gleich zurück (kein Parsen).
 *
 * @package CMSv2\Core\Services\Content
 */

declare(strict_types=1);

namespace CMS\Services\Content;

use CMS\Hooks;

if (!defined('ABSPATH')) {
    exit;
}

final class SponsoredLinkPolicy
{
    public const SETTING_ADD_NOFOLLOW = 'seo_sponsored_add_nofollow';
    public const SETTING_LINK_MARKER = 'seo_sponsored_link_marker';
    public const MARKER_CLASS = 'cms-ad-marker';
    public const FILTER = 'cms_link_rel_policy';

    public static function apply(string $html, LinkContext $context): string
    {
        if ($html === '' || stripos($html, '<a') === false) {
            return $html;
        }

        $base = self::tokensFor($context);
        $hasPluginRules = Hooks::getCallbacks(self::FILTER) !== [];
        if ($base === [] && !$hasPluginRules) {
            return $html;
        }

        return LinkRelPolicy::transformAnchors(
            $html,
            static function (string $href, string $rel) use ($base, $context, $hasPluginRules): ?string {
                $external = LinkRelPolicy::isExternal($href);
                $add = $external ? $base : [];
                if ($hasPluginRules) {
                    $filtered = Hooks::applyFilters(self::FILTER, $add, $href, $rel, $context, $external);
                    $add = is_array($filtered) ? array_values(array_filter($filtered, 'is_string')) : $add;
                }

                return $add === [] ? null : LinkRelPolicy::ensureTokens($rel, $add);
            }
        );
    }

    /**
     * Tokens, die externe Links im Kontext bekommen: `[]` ohne Kennzeichnung, sonst `sponsored` und ggf. `nofollow`.
     *
     * @return list<string>
     */
    public static function tokensFor(LinkContext $context): array
    {
        if (!$context->isSponsored()) {
            return [];
        }

        return self::addNofollow() ? ['sponsored', 'nofollow'] : ['sponsored'];
    }

    /**
     * Sichtbarer Werbehinweis (4.3.5, S-10, D435-18): Ist `seo_sponsored_link_marker` an, steht hinter jedem Link mit
     * `sponsored` im `rel` ein `<span class="cms-ad-marker">(Werbung)</span>` – nur in Inhalten, die nicht als Anzeige
     * gekennzeichnet sind (dort steht der Hinweis schon am Anfang). Erzeugt beim Ausgeben; das JSON bleibt unverändert,
     * Abschalten wirkt sofort. Ohne Einstellung oder ohne passenden Link byte-gleich.
     */
    public static function markSponsoredLinks(string $html, LinkContext $context, string $locale = 'de'): string
    {
        if ($html === '' || $context->isSponsored() || stripos($html, 'sponsored') === false || !self::linkMarkerEnabled()) {
            return $html;
        }

        $text = self::markerText($locale);

        return LinkRelPolicy::insertAfterAnchors(
            $html,
            self::MARKER_CLASS,
            static fn (string $href, string $rel): ?string => preg_match('/(?:^|\s)sponsored(?:\s|$)/i', $rel) === 1 ? $text : null
        );
    }

    /** Einstellung `seo_sponsored_link_marker` (SEO → Technisches SEO), Standard aus. */
    public static function linkMarkerEnabled(): bool
    {
        try {
            $value = \CMS\Services\OptionStore::getInstance()->get(self::SETTING_LINK_MARKER);
        } catch (\Throwable) {
            $value = null;
        }

        return (string) $value === '1';
    }

    private static function markerText(string $locale): string
    {
        $fallback = strtolower($locale) === 'en' ? '(Advertising)' : '(Werbung)';
        try {
            $text = \CMS\Services\TranslationService::getInstance()->translate('theme.post.sponsored.link_marker', 'default', [], strtolower($locale));

            return $text !== '' && $text !== 'theme.post.sponsored.link_marker' ? $text : $fallback;
        } catch (\Throwable) {
            return $fallback;
        }
    }

    /** Einstellung `seo_sponsored_add_nofollow` (SEO → Technisches SEO), Standard an. */
    public static function addNofollow(): bool
    {
        try {
            $value = \CMS\Services\OptionStore::getInstance()->get(self::SETTING_ADD_NOFOLLOW);
        } catch (\Throwable) {
            $value = null;
        }

        return $value === null || $value === '' ? true : (string) $value === '1';
    }
}
