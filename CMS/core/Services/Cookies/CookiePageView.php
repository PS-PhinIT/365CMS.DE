<?php
/**
 * Ausgabe der Seite „Cookies und Dienste“ (4.5.2). Die Seite liegt in öffentlichen Zwischenspeichern, deshalb steht hier nichts über die
 * Auswahl des Besuchers: Die liest `cookieconsent-init.js` im Browser.
 *
 * @package CMSv2\Core\Services\Cookies
 */

declare(strict_types=1);

namespace CMS\Services\Cookies;

if (!defined('ABSPATH')) {
    exit;
}

final class CookiePageView
{
    /** @param array<string, mixed> $overview siehe CookieInventory::overview() */
    public static function render(array $overview, bool $preview = false): string
    {
        $banner = $overview['state'] === CookieInventory::STATE_BANNER;
        $html = '<link rel="stylesheet" href="' . self::e(\cms_asset_url('css/cms-cookie-page.css')) . '">'
            . '<div class="cms-cookie-page" data-cms-consent-page data-cms-consent-state="' . ($banner ? 'unavailable' : 'disabled') . '">';
        if ($preview) {
            $html .= '<p class="cms-cookie-page__preview">' . self::t('page.preview.' . $overview['state']) . '</p>';
        }
        $html .= self::choice($banner, $preview, in_array('cms_cookie_consent', array_column($overview['cookies'], 'name'), true))
            . '<section class="cms-cookie-page__section"><h2>' . self::t('page.own_heading') . '</h2><p>' . self::t('page.own_text') . '</p>'
            . self::table(array_map(self::entryRow(...), $overview['cookies']), self::text('page.own_heading'), self::text('page.column.name')) . '</section>';

        $services = '';
        foreach ($overview['categories'] as $category) {
            $services .= self::category($category, $banner);
        }
        if ($services !== '') {
            $html .= '<section class="cms-cookie-page__section"><h2>' . self::t('page.services_heading') . '</h2>' . $services . '</section>';
        }
        if (!empty($overview['matomo']['enabled'])) {
            $html .= self::matomo($overview['matomo']);
        }
        if ($overview['policy_url'] !== '') {
            $html .= '<p class="cms-cookie-page__policy">' . self::t('page.policy') . ' <a href="' . self::e($overview['policy_url']) . '">' . self::t('privacy_policy') . '</a></p>';
        }

        return $html . '</div>';
    }

    /** Hinweis für Besucher ohne JavaScript; auch Vorlagen der Themes bekommen ihn vor ihre Knöpfe. */
    public static function scriptNotice(): string
    {
        return '<noscript><p class="cms-cookie-page__noscript">' . self::t('page.noscript') . '</p></noscript>';
    }

    /** `$notice`: Das Theme zeigt ohne den Banner des Cores einen eigenen Hinweis, der nichts schaltet. */
    private static function choice(bool $banner, bool $preview, bool $notice): string
    {
        $html = '<section class="cms-cookie-page__section cms-cookie-page__choice"><h2>' . self::t('page.choice_heading') . '</h2>';
        if (!$banner) {
            return $html . '<p>' . self::t($notice ? 'page.notice_only' : 'page.no_banner') . '</p></section>';
        }
        // In der Vorschau wirken die Knöpfe nicht; sonst blendet sie das Skript ein, sobald es läuft.
        $state = $preview ? ' disabled' : ' hidden';

        return $html . '<p role="status" data-cms-consent-status-detail>' . ($preview ? self::t('status_none') . '.' : '') . '</p>'
            . ($preview ? '' : self::scriptNotice())
            . '<div class="cms-cookie-page__actions">'
            . '<button type="button" class="cms-cookie-page__button cms-cookie-page__button--primary" data-cms-consent-action="preferences"' . $state . '>' . self::t('page.change') . '</button>'
            . '<button type="button" class="cms-cookie-page__button" data-cms-consent-action="revoke"' . $state . '>' . self::t('page.revoke') . '</button>'
            . '</div><p class="cms-cookie-page__note">' . self::t('page.scope') . '</p></section>';
    }

    /** @param array<string, mixed> $category */
    private static function category(array $category, bool $banner): string
    {
        $rows = [];
        foreach ($category['services'] as $service) {
            if ($service['slug'] !== CookieInventory::CORE_SERVICE) {
                $rows[] = self::serviceRow($service, (bool) $category['required']);
            }
        }
        array_push($rows, ...array_map(self::entryRow(...), $category['cookies']));
        if ($rows === []) {
            return '';
        }
        $slug = self::e((string) $category['slug']);
        $status = match (true) {
            (bool) $category['required'] => '<span class="cms-cookie-page__badge">' . self::t('always_active') . '</span>',
            $banner => '<span class="cms-cookie-page__badge" data-cms-consent-category-status="' . $slug . '" hidden></span>',
            default => '',
        };

        return '<div class="cms-cookie-page__category" data-cms-consent-category="' . $slug . '"><h3>' . self::e((string) $category['name']) . ' ' . $status . '</h3>'
            . ((string) $category['description'] !== '' ? '<p' . self::lang($category) . '>' . self::e((string) $category['description']) . '</p>' : '')
            . self::table($rows, (string) $category['name'], self::text('page.column.service')) . '</div>';
    }

    /** @param array<string, mixed> $matomo */
    private static function matomo(array $matomo): string
    {
        $facts = [];
        if ($matomo['url'] !== '') {
            $facts['url'] = '<a href="' . self::e($matomo['url']) . '" target="_blank" rel="noopener noreferrer">' . self::e($matomo['url']) . '</a>';
        }
        if ($matomo['hosting_region'] !== '') {
            $facts['hosting'] = self::e($matomo['hosting_region']);
        }
        $facts['ip'] = self::t($matomo['ip_anonymization'] ? 'matomo.ip_yes' : 'matomo.ip_no');
        $facts['dnt'] = self::t($matomo['respect_dnt'] ? 'matomo.dnt_yes' : 'matomo.dnt_no');
        $facts['cookies'] = self::t($matomo['disable_cookies'] ? 'matomo.cookies_off' : 'matomo.cookies_on');
        if ($matomo['log_retention_days'] > 0) {
            $facts['retention'] = self::e(CookieTexts::text('matomo.days', null, ['{days}' => (string) $matomo['log_retention_days']]));
        }
        $html = '<section class="cms-cookie-page__section"><h2>' . self::t('matomo.heading') . '</h2><dl class="cms-cookie-page__facts">';
        foreach ($facts as $key => $value) {
            $html .= '<div><dt>' . self::t('matomo.' . $key) . '</dt><dd>' . $value . '</dd></div>';
        }

        return $html . '</dl>' . ($matomo['note'] !== '' ? '<p>' . nl2br(self::e(trim(strip_tags($matomo['note'])))) . '</p>' : '') . '</section>';
    }

    /**
     * @param array<string, mixed> $entry
     * @return array{string, string, string, string, string}
     */
    private static function entryRow(array $entry): array
    {
        $storage = $entry['storage'] === CoreCookies::COOKIE ? '' : ' <span class="cms-cookie-page__kind">' . self::t('page.storage.' . $entry['storage']) . '</span>';

        return [
            self::names((string) $entry['name']) . $storage,
            self::orMissing((string) $entry['purpose']),
            self::orMissing((string) $entry['provider']),
            self::orMissing((string) $entry['duration']),
            self::t($entry['required'] ? 'page.needed' : 'page.voluntary'),
        ];
    }

    /**
     * @param array<string, mixed> $service
     * @return array{string, string, string, string, string}
     */
    private static function serviceRow(array $service, bool $required): array
    {
        $cookies = match (true) {
            $service['no_cookies'] => self::t('page.no_cookies'),
            $service['cookie_names'] !== '' => self::names((string) $service['cookie_names']),
            default => self::t('page.cookies_unknown'),
        };

        return [
            '<strong>' . self::e((string) $service['name']) . '</strong><br>' . $cookies,
            $service['description'] !== '' ? '<span' . self::lang($service) . '>' . self::e((string) $service['description']) . '</span>' : self::t('page.not_stated'),
            self::orMissing((string) $service['provider']),
            $service['no_cookies'] ? '–' : self::orMissing((string) $service['duration']),
            self::t($required ? 'page.needed' : 'page.voluntary'),
        ];
    }

    /**
     * @param list<array{string, string, string, string, string}> $rows fertig maskierte Zellen
     * @param string $caption Text für Screenreader
     */
    private static function table(array $rows, string $caption, string $first): string
    {
        $columns = [$first, ...array_map(self::text(...), ['page.column.purpose', 'page.column.provider', 'page.column.duration', 'page.column.required'])];
        // Auf schmalen Bildschirmen stehen die Zellen untereinander. Die Rollen halten die Tabelle dann für Screenreader zusammen.
        $html = '<table class="cms-cookie-page__table" role="table"><caption>' . self::e($caption) . '</caption><thead role="rowgroup"><tr role="row">';
        foreach ($columns as $column) {
            $html .= '<th scope="col" role="columnheader">' . self::e($column) . '</th>';
        }
        $html .= '</tr></thead><tbody role="rowgroup">';
        foreach ($rows as $row) {
            $html .= '<tr role="row"><th scope="row" role="rowheader">' . array_shift($row) . '</th>';
            foreach ($row as $index => $cell) {
                $html .= '<td role="cell" data-label="' . self::e($columns[$index + 1]) . '">' . $cell . '</td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table>';
    }

    private static function names(string $names): string
    {
        return implode(', ', array_map(static fn (string $name): string => '<code>' . self::e(trim($name)) . '</code>', explode(',', $names)));
    }

    private static function orMissing(string $value): string
    {
        return trim($value) !== '' ? self::e($value) : self::t('page.not_stated');
    }

    /** @param array<string, mixed> $row */
    private static function lang(array $row): string
    {
        return ($row['lang'] ?? '') !== '' ? ' lang="' . self::e((string) $row['lang']) . '"' : '';
    }

    private static function text(string $key): string
    {
        return CookieTexts::text($key);
    }

    private static function t(string $key): string
    {
        return self::e(CookieTexts::text($key));
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
