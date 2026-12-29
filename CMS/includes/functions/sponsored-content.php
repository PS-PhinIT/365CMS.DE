<?php
declare(strict_types=1);

/**
 * Kernhelfer für die Kennzeichnung „Gesponsert / Anzeige“ (4.3.5, S-05). Themes und Plugins lesen die Kennzeichnung
 * nur über diese Funktionen (Speicherort: `posts.post_meta_json` → `_cms.sponsored`).
 *
 * Filter:
 * - `cms_post_sponsorship` (`?array $sponsorship, array|object $post`): Ergebnis wird erneut normalisiert.
 * - `cms_sponsored_badge_html` (`string $html, array $sponsorship, array|object $post, string $context, string $locale`):
 *   Rückgabe ist HTML und muss escaped sein.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('cms_post_sponsorship')) {
/**
 * Normalisierte Kennzeichnung eines Beitrags (`v`, `enabled`, `label`, `sponsor_name`, `sponsor_url`, `disclosure`,
 * `set_by`, `set_at`) oder `null`, wenn er nicht als Anzeige gekennzeichnet ist. Erwartet eine Zeile mit
 * `post_meta_json` (z. B. `SELECT p.*`); ohne die Spalte gilt der Beitrag als nicht gekennzeichnet.
 *
 * @param array<string,mixed>|object $post
 * @return array<string,mixed>|null
 */
function cms_post_sponsorship(array|object $post): ?array {
    try {
        return \CMS\Services\Content\SponsoredContentService::getInstance()->fromRow($post, 'post');
    } catch (\Throwable) {
        return null;
    }
}
}

if (!function_exists('cms_post_sponsored_badge')) {
/**
 * Escaptes HTML der Kennzeichnung oder `''` ohne Kennzeichnung.
 *
 * - `$context` `list` (Standard), `card`, `single` …: `<span class="cms-sponsored-badge cms-sponsored-badge--<context>">Anzeige</span>`
 * - `$context` `notice`: Hinweiskasten für den Inhaltsanfang mit Label und Hinweistext („Dieser Beitrag entstand in
 *   Zusammenarbeit mit {sponsor}.“ bzw. eigener Hinweistext); eine Sponsor-URL wird mit `rel="sponsored noopener"`
 *   (+ `nofollow` nach Einstellung `seo_sponsored_add_nofollow`) verlinkt.
 *
 * Texte kommen aus `CMS/lang/<locale>.yaml` (`theme.post.sponsored.*`); `$locale` `null` = Sprache der Anfrage.
 *
 * @param array<string,mixed>|object $post
 */
function cms_post_sponsored_badge(array|object $post, string $context = 'list', ?string $locale = null): string {
    $sponsorship = cms_post_sponsorship($post);
    if ($sponsorship === null) {
        return '';
    }

    $context = preg_replace('/[^a-z0-9_-]/', '', strtolower($context)) ?: 'list';
    $locale = $locale !== null && in_array(strtolower($locale), ['de', 'en'], true) ? strtolower($locale) : cms_sponsored_request_locale();
    $service = \CMS\Services\Content\SponsoredContentService::getInstance();
    $label = htmlspecialchars($service->label($sponsorship, $locale), ENT_QUOTES, 'UTF-8');

    if ($context === 'notice') {
        $translate = static function (string $key, string $fallback) use ($locale): string {
            try {
                $text = \CMS\Services\TranslationService::getInstance()->translate($key, 'default', [], $locale);

                return $text !== '' && $text !== $key ? $text : $fallback;
            } catch (\Throwable) {
                return $fallback;
            }
        };

        $sponsorName = (string) ($sponsorship['sponsor_name'] ?? '');
        $sponsorUrl = (string) ($sponsorship['sponsor_url'] ?? '');
        $disclosure = (string) ($sponsorship['disclosure'] ?? '');

        if ($disclosure !== '') {
            $text = htmlspecialchars($disclosure, ENT_QUOTES, 'UTF-8');
        } elseif ($sponsorName !== '') {
            $sponsorHtml = htmlspecialchars($sponsorName, ENT_QUOTES, 'UTF-8');
            if ($sponsorUrl !== '') {
                $rel = \CMS\Services\Content\LinkRelPolicy::ensureTokens('sponsored noopener', \CMS\Services\Content\SponsoredLinkPolicy::addNofollow() ? ['nofollow'] : []);
                $sponsorHtml = '<a href="' . htmlspecialchars($sponsorUrl, ENT_QUOTES, 'UTF-8') . '" rel="' . htmlspecialchars($rel, ENT_QUOTES, 'UTF-8') . '">' . $sponsorHtml . '</a>';
            }
            $template = !in_array($locale, ['', 'de'], true)
                ? 'This post was created in cooperation with {sponsor}.'
                : 'Dieser Beitrag entstand in Zusammenarbeit mit {sponsor}.';
            $text = str_replace(
                '{sponsor}',
                $sponsorHtml,
                htmlspecialchars($translate('theme.post.sponsored.disclosure', $template), ENT_QUOTES, 'UTF-8')
            );
        } else {
            $text = htmlspecialchars($translate(
                'theme.post.sponsored.disclosure_generic',
                !in_array($locale, ['', 'de'], true) ? 'This post is a paid partnership.' : 'Dieser Beitrag ist eine bezahlte Kooperation.'
            ), ENT_QUOTES, 'UTF-8');
        }

        $html = '<p class="cms-sponsored-notice"><strong class="cms-sponsored-notice__label">' . $label . '</strong> '
            . '<span class="cms-sponsored-notice__text">' . $text . '</span></p>';
    } else {
        $html = '<span class="cms-sponsored-badge cms-sponsored-badge--' . $context . '">' . $label . '</span>';
    }

    $filtered = \CMS\Hooks::applyFilters('cms_sponsored_badge_html', $html, $sponsorship, $post, $context, $locale);

    return is_string($filtered) ? $filtered : $html;
}
}

if (!function_exists('cms_sponsored_request_locale')) {
/** Sprache der aktuellen Anfrage (`/en/…` → `en`), sonst `de`. */
function cms_sponsored_request_locale(): string {
    try {
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
        $context = \CMS\Services\ContentLocalizationService::getInstance()->resolveRequestContext($path);
        $locale = strtolower((string) ($context['locale'] ?? 'de'));

        return in_array($locale, ['de', 'en'], true) ? $locale : 'de';
    } catch (\Throwable) {
        return 'de';
    }
}
}
