<?php
/**
 * Cookie Consent Service
 *
 * Rendert die 365CMS Consent-Konfiguration samt nativer Frontend-Assets.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

final class CookieConsentService
{
    /** Auch die Vorgabe im Cookie-Manager; weiße Schrift darauf erreicht 5,2:1. */
    public const DEFAULT_PRIMARY_COLOR = '#2563eb';

    /** Texte des Skripts `cookieconsent-init.js`, Schlüssel ohne `cookie.`. */
    private const CLIENT_TEXTS = [
        'banner_title', 'settings', 'privacy', 'privacy_policy', 'imprint', 'close', 'modal_title', 'modal_intro', 'more_details', 'save',
        'category', 'service', 'service_none', 'service_shared', 'always_active', 'optional', 'info', 'status_none', 'status_none_detail',
        'status_all', 'status_necessary', 'status_custom', 'status_active', 'status_rejected', 'status_accepted', 'status_pending',
    ];

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly string $prefix;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    public function isEnabled(): bool
    {
        if (!$this->isLegalModuleEnabled()) {
            return false;
        }

        return $this->getSetting('cookie_consent_enabled', $this->getSetting('cookie_banner_enabled', '0')) === '1';
    }

    /**
     * Schaltet den Legacy-Banner im Theme aus, sobald der neue Consent-Flow aktiv ist.
     */
    public function isManagedExternally(): bool
    {
        return $this->isEnabled();
    }

    public function render(): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        if ($this->isAdminRequest()) {
            return;
        }

        $consentConfig = $this->buildConsentConfiguration();

        $config = [
            'position' => $this->sanitizePosition($this->getSetting('cookie_banner_position', 'bottom')),
            'theme' => $this->getSetting('cookie_banner_theme', 'light') === 'dark' ? 'dark' : 'light',
            'lifetimeDays' => max(1, min(365, (int) $this->getSetting('cookie_lifetime_days', '182') ?: 182)),
            'primaryColor' => $this->sanitizeHexColor($this->getSetting('cookie_primary_color', self::DEFAULT_PRIMARY_COLOR)),
            'bannerText' => $this->settingText('cookie_banner_text', 'banner_text'),
            'acceptText' => $this->settingText('cookie_accept_text', 'accept'),
            'rejectText' => $this->settingText('cookie_reject_text', 'reject'),
            'essentialText' => $this->settingText('cookie_essential_text', 'essential'),
            // Audit 4.3.6 (REFS-18): nur eine veröffentlichte Seite (bzw. externe Adresse); sonst kein Link statt 404.
            'policyUrl' => $this->resolvePolicyUrl(),
            // Audit 4.2.0 (AP-17.6): Impressum im Banner, weil der Banner die Links im Seitenfuß verdeckt.
            'imprintUrl' => Legal\LegalPageLinks::published()['imprint']['path'] ?? '',
            'preferencesUrl' => $this->preferencesUrl(),
            'texts' => ['category_necessary' => $this->text('category.necessary.name')]
                + array_combine(self::CLIENT_TEXTS, array_map(fn (string $key): string => $this->text($key), self::CLIENT_TEXTS)),
            'categories' => $consentConfig['categories'],
            'sections' => $consentConfig['sections'],
        ];
        $config['imprintUrl'] = $this->localizedLink($config['imprintUrl']);

        $cookieCssHref = htmlspecialchars(\cms_asset_url('css/cms-cookie-consent.css'), ENT_QUOTES, 'UTF-8');
        echo '<link rel="stylesheet" href="' . $cookieCssHref . '">' . "\n";
        echo '<script ' . \CMS\Security::instance()->nonceAttr() . '>window.CMS_COOKIECONSENT_CONFIG=' . json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>' . "\n";
        echo '<script src="' . htmlspecialchars(\cms_asset_url('js/cookieconsent-init.js'), ENT_QUOTES, 'UTF-8') . '" defer></script>' . "\n";
    }

    private function isAdminRequest(): bool
    {
        if (defined('CMS_MODE') && CMS_MODE !== 'web') {
            return true;
        }

        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = (string)(strtok((string)$uri, '?') ?: '/');

        return $path === '/admin'
            || str_starts_with($path, '/admin/')
            || str_starts_with($path, '/api/');
    }

    private function isLegalModuleEnabled(): bool
    {
        if (!class_exists(CoreModuleService::class)) {
            return true;
        }

        try {
            return CoreModuleService::getInstance()->isModuleEnabled('legal');
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getPublicConsentPage(): array
    {
        $overview = $this->getPublicConsentOverview();

        return [
            'id' => 0,
            'title' => $this->text('page.title'),
            'slug' => 'cookie-einstellungen',
            'content_type' => 'cookie_consent',
            'consent_overview' => $overview,
            'content' => $this->buildPublicConsentPageContent($overview),
            'updated_at' => (string)($overview['updated_at'] ?? ''),
        ];
    }

    private function managedInDatabase(): bool
    {
        return $this->db->tableExists($this->prefix . 'cookie_categories') && $this->db->tableExists($this->prefix . 'cookie_services');
    }

    /**
     * @return array{categories: array<string, array<string, mixed>>, sections: array<int, array<string, string>>}
     */
    private function buildConsentConfiguration(): array
    {
        $categories = [];
        $sections = [
            [
                'title' => $this->text('section.necessary.title'),
                'description' => $this->text('section.necessary.description'),
            ],
        ];

        try {
            // Die Tabellen legt erst die Cookie-Verwaltung an; bis dahin gilt die Vorgabe, ohne Eintrag im Fehlerprotokoll (4.5.0).
            $managed = $this->managedInDatabase();
            $categoryRows = $managed ? $this->db->get_results(
                "SELECT slug, name, description, is_required, is_active
                 FROM {$this->prefix}cookie_categories
                 WHERE is_active = 1 OR is_required = 1
                 ORDER BY sort_order ASC, name ASC"
            ) : [];

            $serviceRows = $managed ? $this->db->get_results(
                "SELECT slug, name, category_slug, is_essential, is_active
                 FROM {$this->prefix}cookie_services
                 WHERE is_active = 1 OR is_essential = 1
                 ORDER BY is_essential DESC, provider ASC, name ASC"
            ) : [];

            foreach ($categoryRows as $row) {
                $slug = (string)$row->slug;
                $isRequired = (int)($row->is_required ?? 0) === 1 || $slug === 'necessary';
                $categories[$slug] = [
                    'enabled' => $isRequired,
                    'readOnly' => $isRequired,
                    'services' => [],
                ];

                if (!$isRequired) {
                    $sections[] = [
                        'title' => $this->storedText('category.' . $slug . '.name', (string)$row->name),
                        'description' => $this->storedText('category.' . $slug . '.description', (string)($row->description ?? '')) ?: $this->text('section.default.description'),
                        'linkedCategory' => $slug,
                    ];
                }
            }

            foreach ($serviceRows as $service) {
                $categorySlug = (string)($service->category_slug ?? 'necessary');
                $isEssential = (int)($service->is_essential ?? 0) === 1;
                if ($isEssential) {
                    $categorySlug = 'necessary';
                }

                if (!isset($categories[$categorySlug])) {
                    $categories[$categorySlug] = [
                        'enabled' => $isEssential,
                        'readOnly' => $isEssential,
                        'services' => [],
                    ];
                }

                $categories[$categorySlug]['services'][(string)$service->slug] = [
                    'label' => $this->storedText('service.' . (string)$service->slug . '.name', (string)$service->name),
                ];
            }
        } catch (\Throwable) {
            $categories = [];
        }

        if ($categories === []) {
            $categories = [
                'necessary' => ['enabled' => true, 'readOnly' => true, 'services' => []],
                'analytics' => ['enabled' => false, 'readOnly' => false, 'services' => []],
                'marketing' => ['enabled' => false, 'readOnly' => false, 'services' => []],
                // Audit 4.2.0 (AP-17, INFO-4): wie im Cookie-Manager (DEFAULT_CATEGORIES), für Einbettungen mit Einwilligung.
                'external_media' => ['enabled' => false, 'readOnly' => false, 'services' => []],
            ];
            $sections[] = [
                'title' => $this->text('section.analytics.title'),
                'description' => $this->text('section.analytics.description'),
                'linkedCategory' => 'analytics',
            ];
            $sections[] = [
                'title' => $this->text('section.marketing.title'),
                'description' => $this->text('section.marketing.description'),
                'linkedCategory' => 'marketing',
            ];
            $sections[] = [
                'title' => $this->text('section.external_media.title'),
                'description' => $this->text('section.external_media.description'),
                'linkedCategory' => 'external_media',
            ];
        }

        return ['categories' => $categories, 'sections' => $sections];
    }

    /**
     * @return array<string, mixed>
     */
    private function getPublicConsentOverview(): array
    {
        $categories = [];
        $servicesByCategory = [];

        try {
            // Die Tabellen legt erst die Cookie-Verwaltung an; bis dahin gilt die Vorgabe, ohne Eintrag im Fehlerprotokoll (4.5.0).
            $managed = $this->managedInDatabase();
            $categoryRows = $managed ? $this->db->get_results(
                "SELECT slug, name, description, is_required, is_active
                 FROM {$this->prefix}cookie_categories
                 WHERE is_active = 1 OR is_required = 1
                 ORDER BY sort_order ASC, name ASC"
            ) : [];

            $serviceRows = $managed ? $this->db->get_results(
                "SELECT slug, name, provider, category_slug, description, cookie_names, is_essential, is_active
                 FROM {$this->prefix}cookie_services
                 WHERE is_active = 1 OR is_essential = 1
                 ORDER BY is_essential DESC, provider ASC, name ASC"
            ) : [];

            foreach ($categoryRows as $row) {
                $slug = (string)$row->slug;
                $categories[$slug] = [
                    'slug' => $slug,
                    'name' => $this->storedText('category.' . $slug . '.name', (string)$row->name),
                    'description' => $this->storedText('category.' . $slug . '.description', (string)($row->description ?? '')),
                    'required' => (int)($row->is_required ?? 0) === 1 || $slug === 'necessary',
                    'services' => [],
                ];
            }

            foreach ($serviceRows as $service) {
                $categorySlug = (string)($service->category_slug ?? 'necessary');
                $isEssential = (int)($service->is_essential ?? 0) === 1;
                if ($isEssential) {
                    $categorySlug = 'necessary';
                }

                if (!isset($categories[$categorySlug])) {
                    $categories[$categorySlug] = [
                        'slug' => $categorySlug,
                        'name' => ucfirst(str_replace('_', ' ', $categorySlug)),
                        'description' => '',
                        'required' => $isEssential,
                        'services' => [],
                    ];
                }

                $serviceKey = 'service.' . (string)($service->slug ?? '');
                $servicesByCategory[$categorySlug][] = [
                    'slug' => (string)($service->slug ?? ''),
                    'name' => $this->storedText($serviceKey . '.name', (string)($service->name ?? '')),
                    'provider' => $this->storedText($serviceKey . '.provider', (string)($service->provider ?? '')),
                    'description' => $this->storedText($serviceKey . '.description', (string)($service->description ?? '')),
                    'cookie_names' => (string)($service->cookie_names ?? ''),
                    'is_essential' => $isEssential,
                ];
            }
        } catch (
            \Throwable
        ) {
            $categories = [];
            $servicesByCategory = [];
        }

        foreach ($categories as $slug => $category) {
            $categories[$slug]['services'] = $servicesByCategory[$slug] ?? [];
        }

        $matomoUrl = $this->sanitizeOptionalUrl($this->getSetting('cookie_matomo_self_hosted_url', ''));
        if ($matomoUrl === '') {
            $matomoUrl = $this->sanitizeOptionalUrl($this->getSetting('seo_analytics_matomo_url', ''));
        }
        $matomoInfo = $this->buildMatomoTransparencyInfo($categories, $matomoUrl);

        return [
            'enabled' => $this->isEnabled(),
            'policy_url' => $this->resolvePolicyUrl(),
            'preferences_url' => $this->preferencesUrl(),
            'updated_at' => $this->getSetting('cookie_scan_last_run', ''),
            'categories' => array_values($categories),
            'service_count' => array_reduce($categories, static fn(int $carry, array $category): int => $carry + count($category['services'] ?? []), 0),
            'matomo' => $matomoInfo,
        ];
    }

    /**
     * @param array<string, mixed> $overview
     */
    private function buildPublicConsentPageContent(array $overview): string
    {
        $enabled = !empty($overview['enabled']);
        $t = fn (string $key): string => $this->escape($this->text($key));
        $categories = (array)($overview['categories'] ?? []);
        $serviceCount = (int)($overview['service_count'] ?? 0);
        $policyUrl = (string)($overview['policy_url'] ?? '');
        $acceptText = $this->settingText('cookie_accept_text', 'accept');
        $rejectText = $this->settingText('cookie_reject_text', 'reject');
        $matomo = (array)($overview['matomo'] ?? []);
        $updatedAt = $this->formatOverviewTimestamp((string)($overview['updated_at'] ?? ''));

        $html = $this->buildPublicConsentPageStyles();
        $html .= '<section class="cms-consent-page" data-cms-consent-page data-cms-consent-state="loading">';
        $html .= '<div class="cms-consent-hero">';
        $html .= '<div class="cms-consent-hero__content">';
        $html .= '<span class="cms-consent-kicker">' . $t('page.kicker') . '</span>';
        $html .= '<p class="cms-consent-lead">' . $t($enabled ? 'page.lead' : 'page.lead_disabled') . '</p>';
        $html .= '</div>';
        $html .= '<div class="cms-consent-hero__stats">';
        $html .= '<div class="cms-consent-stat"><span class="cms-consent-stat__label">' . $t('page.categories') . '</span><strong>' . count($categories) . '</strong></div>';
        $html .= '<div class="cms-consent-stat"><span class="cms-consent-stat__label">' . $t('page.services') . '</span><strong>' . $serviceCount . '</strong></div>';
        $html .= '<div class="cms-consent-stat"><span class="cms-consent-stat__label">' . $t('page.checked') . '</span><strong>' . ($updatedAt !== '' ? $this->escape($updatedAt) : $t('page.not_documented')) . '</strong></div>';
        $html .= '</div>';
        $html .= '</div>';

        $html .= '<div class="cms-consent-panel-grid">';
        $html .= '<section class="cms-consent-card cms-consent-summary">';
        $html .= '<div class="cms-consent-card__header">';
        $html .= '<h2>' . $t('page.status_heading') . '</h2>';
        $html .= '<span class="cms-consent-status-pill" data-cms-consent-status-text>' . $t($enabled ? 'page.enabled' : 'page.disabled') . '</span>';
        $html .= '</div>';
        $html .= '<p data-cms-consent-status-detail>' . $t($enabled ? 'page.status_detail' : 'page.disabled_detail') . '</p>';
        $html .= '<div class="cms-consent-meta-list">';
        if ($policyUrl !== '') {
            $html .= '<div><span>' . $t('privacy_policy') . '</span><a href="' . $this->escapeAttr($policyUrl) . '">' . $t('page.open') . '</a></div>';
        }
        $html .= '<div><span>' . $t('page.essential_services') . '</span><strong>' . $t('always_active') . '</strong></div>';
        $html .= '<div><span>' . $t('page.optional_categories') . '</span><strong>' . max(0, count($categories) - 1) . '</strong></div>';
        $html .= '</div>';
        $html .= '</section>';

        // Ohne Banner lädt das Skript nicht: Knöpfe und Auswahlstatus wären wirkungslos (4.4.6).
        if ($enabled) {
            $html .= '<section class="cms-consent-card">';
            $html .= '<div class="cms-consent-card__header">';
            $html .= '<h2>' . $t('page.manage_heading') . '</h2>';
            $html .= '<span class="cms-consent-hint">' . $t('page.manage_hint') . '</span>';
            $html .= '</div>';
            $html .= '<p class="cms-consent-muted">' . $t('page.manage_text') . '</p>';
            $html .= '<div class="cms-consent-actions">';
            $html .= '<button type="button" class="cms-consent-button cms-consent-button--primary" data-cms-consent-action="preferences">' . $t('page.manage_button') . '</button>';
            $html .= '<button type="button" class="cms-consent-button cms-consent-button--secondary" data-cms-consent-action="accept-all">' . $this->escape($acceptText) . '</button>';
            $html .= '<button type="button" class="cms-consent-button cms-consent-button--ghost" data-cms-consent-action="reject">' . $this->escape($rejectText) . '</button>';
            $html .= '</div>';
            $html .= '</section>';
        }
        $html .= '</div>';

        $html .= '<section class="cms-consent-section">';
        $html .= '<div class="cms-consent-section__header">';
        $html .= '<h2>' . $t('page.list_heading') . '</h2>';
        $html .= '<p>' . $t('page.list_text') . '</p>';
        $html .= '</div>';
        $html .= '<div class="cms-consent-category-grid">';

        foreach ($categories as $category) {
            $slug = (string)($category['slug'] ?? '');
            $html .= '<article class="cms-consent-category" data-cms-consent-category="' . $this->escapeAttr($slug) . '">';
            $html .= '<div class="cms-consent-category__header">';
            $html .= '<div>';
            $html .= '<h3>' . $this->escape((string)($category['name'] ?? '')) . '</h3>';
            $html .= '<p>' . $this->escape((string)($category['description'] ?? '')) . '</p>';
            $html .= '</div>';
            $html .= '<div class="cms-consent-category__badges">';
            if ($enabled) {
                $html .= '<span class="cms-consent-category__status" data-cms-consent-category-status="' . $this->escapeAttr($slug) . '">' . $t('status_pending') . '</span>';
            }
            if (!empty($category['required'])) {
                $html .= '<span class="cms-consent-category__badge cms-consent-category__badge--required">' . $t('page.required') . '</span>';
            }
            $html .= '</div>';
            $html .= '</div>';

            $services = (array)($category['services'] ?? []);
            if ($services !== []) {
                $html .= '<ul class="cms-consent-service-list">';
                foreach ($services as $service) {
                    $html .= '<li class="cms-consent-service-item">';
                    $html .= '<div class="cms-consent-service-item__title">';
                    $html .= '<strong>' . $this->escape((string)($service['name'] ?? '')) . '</strong>';
                    $provider = trim((string)($service['provider'] ?? ''));
                    if ($provider !== '') {
                        $html .= '<span>' . $this->escape($provider) . '</span>';
                    }
                    $html .= '</div>';
                    $description = trim((string)($service['description'] ?? ''));
                    if ($description !== '') {
                        $html .= '<p>' . $this->escape($description) . '</p>';
                    }
                    $cookieNames = $this->formatCookieNames((string)($service['cookie_names'] ?? ''));
                    if ($cookieNames !== '') {
                        $html .= '<div class="cms-consent-service-item__meta"><span>' . $t('page.cookies') . '</span><small>' . $this->escape($cookieNames) . '</small></div>';
                    }
                    if (!empty($service['is_essential'])) {
                        $html .= '<div class="cms-consent-service-item__meta"><span>' . $t('page.status') . '</span><small>' . $t('page.essential_service') . '</small></div>';
                    }
                    $html .= '</li>';
                }
                $html .= '</ul>';
            } else {
                $html .= '<p class="cms-consent-empty">' . $t('page.no_services') . '</p>';
            }

            $html .= '</article>';
        }

        $html .= '</div>';
        $html .= '</section>';

        if (!empty($matomo['enabled'])) {
            $html .= '<section class="cms-consent-section">';
            $html .= '<div class="cms-consent-card cms-consent-card--accent">';
            $html .= '<div class="cms-consent-card__header">';
            $html .= '<h2>' . $t('matomo.heading') . '</h2>';
            $html .= '<span class="cms-consent-hint">' . $t('matomo.hint') . '</span>';
            $html .= '</div>';
            $html .= '<p class="cms-consent-muted">' . $t('matomo.intro') . '</p>';
            $html .= '<div class="cms-consent-info-grid">';
            if (!empty($matomo['url'])) {
                $html .= '<div class="cms-consent-info-item"><span>' . $t('matomo.url') . '</span><strong><a href="' . $this->escapeAttr((string)$matomo['url']) . '" target="_blank" rel="noopener noreferrer">' . $this->escape((string)$matomo['url']) . '</a></strong></div>';
            }
            if (!empty($matomo['site_id'])) {
                $html .= '<div class="cms-consent-info-item"><span>' . $t('matomo.site_id') . '</span><strong>' . $this->escape((string)$matomo['site_id']) . '</strong></div>';
            }
            $html .= '<div class="cms-consent-info-item"><span>' . $t('matomo.hosting') . '</span><strong>' . $this->escape($this->storedText('matomo.hosting_default', (string)($matomo['hosting_region'] ?? ''))) . '</strong></div>';
            $html .= '<div class="cms-consent-info-item"><span>' . $t('matomo.ip') . '</span><strong>' . $t(!empty($matomo['ip_anonymization']) ? 'matomo.ip_yes' : 'matomo.ip_no') . '</strong></div>';
            $html .= '<div class="cms-consent-info-item"><span>' . $t('matomo.dnt') . '</span><strong>' . $t(!empty($matomo['respect_dnt']) ? 'matomo.dnt_yes' : 'matomo.dnt_no') . '</strong></div>';
            $html .= '<div class="cms-consent-info-item"><span>' . $t('matomo.cookies') . '</span><strong>' . $t(!empty($matomo['disable_cookies']) ? 'matomo.cookies_off' : 'matomo.cookies_on') . '</strong></div>';
            $html .= '<div class="cms-consent-info-item"><span>' . $t('matomo.retention') . '</span><strong>' . str_replace('{days}', (string)(int)($matomo['log_retention_days'] ?? 180), $t('matomo.days')) . '</strong></div>';
            $html .= '<div class="cms-consent-info-item"><span>' . $t('matomo.rating') . '</span><strong>' . $t(!empty($matomo['is_essential']) ? 'matomo.rating_essential' : 'matomo.rating_analytics') . '</strong></div>';
            $html .= '</div>';
            $html .= '<p class="cms-consent-muted">' . $t('matomo.disclaimer') . '</p>';

            $note = trim((string)($matomo['note'] ?? ''));
            if ($note !== '') {
                $html .= '<div class="cms-consent-note">' . nl2br($this->escape($note)) . '</div>';
            }
            $html .= '</div>';
            $html .= '</section>';
        }

        $html .= '</section>';

        return $html;
    }

    /**
     * @param array<int, array<string, mixed>> $categories
     * @return array<string, mixed>
     */
    private function buildMatomoTransparencyInfo(array $categories, string $matomoUrl): array
    {
        $matomoService = null;

        foreach ($categories as $category) {
            foreach ((array)($category['services'] ?? []) as $service) {
                if (($service['slug'] ?? '') === 'matomo') {
                    $matomoService = $service;
                    break 2;
                }
            }
        }

        $provider = strtolower((string)($matomoService['provider'] ?? ''));
        $name = strtolower((string)($matomoService['name'] ?? ''));
        $siteId = trim($this->getSetting('cookie_matomo_site_id', $this->getSetting('seo_analytics_matomo_site_id', '')));
        $hostingRegion = trim($this->getSetting('cookie_matomo_hosting_region', ''));
        $note = $this->getSetting('cookie_matomo_dsgvo_note', '');
        $respectDntSetting = $this->getSetting('cookie_matomo_respect_dnt', $this->getSetting('seo_analytics_respect_dnt', ''));
        $disableCookiesSetting = $this->getSetting('cookie_matomo_disable_cookies', '');
        $ipAnonymizationSetting = $this->getSetting('cookie_matomo_ip_anonymization', $this->getSetting('seo_analytics_anonymize_ip', ''));
        $respectDnt = $respectDntSetting === '1';
        $disableCookies = $disableCookiesSetting === '1';
        $ipAnonymization = $ipAnonymizationSetting === '1';
        $logRetentionSetting = trim($this->getSetting('cookie_matomo_log_retention_days', ''));
        $logRetentionDays = $logRetentionSetting !== '' ? max(1, (int)$logRetentionSetting) : 0;
        $isSelfHosted = $matomoUrl !== ''
            || (bool)($matomoService['is_essential'] ?? false)
            || str_contains($provider, 'self-hosted')
            || str_contains($name, 'self-hosted');

        $hasTransparencySettings = $matomoUrl !== ''
            || $siteId !== ''
            || $hostingRegion !== ''
            || trim($note) !== ''
            || $respectDntSetting !== ''
            || $disableCookiesSetting !== ''
            || $ipAnonymizationSetting !== ''
            || $logRetentionSetting !== '';

        if (!$isSelfHosted && !$hasTransparencySettings) {
            return ['enabled' => false];
        }

        return [
            'enabled' => true,
            'url' => $matomoUrl,
            'hosting_region' => $hostingRegion,
            'site_id' => $siteId,
            'ip_anonymization' => $ipAnonymization,
            'respect_dnt' => $respectDnt,
            'disable_cookies' => $disableCookies,
            'log_retention_days' => $logRetentionDays > 0 ? $logRetentionDays : 180,
            'note' => $note,
            'is_essential' => (bool)($matomoService['is_essential'] ?? false),
        ];
    }

    private function buildPublicConsentPageStyles(): string
    {
        return '<style ' . \CMS\Security::instance()->nonceAttr() . '>'
            . '.cms-consent-page{--cms-consent-border:#e5e7eb;--cms-consent-text:#0f172a;--cms-consent-muted:#596373;--cms-consent-bg:#ffffff;--cms-consent-bg-soft:#f8fafc;--cms-consent-accent:#2563eb;display:grid;gap:2rem;margin:0 0 2.5rem;color:var(--cms-consent-text)}'
            . '.cms-consent-page *{box-sizing:border-box}'
            . '.cms-consent-hero{display:grid;gap:1.25rem;padding:1.5rem;border:1px solid var(--cms-consent-border);border-radius:24px;background:linear-gradient(135deg,#eff6ff 0%,#ffffff 50%,#f8fafc 100%);box-shadow:0 20px 45px -34px rgba(15,23,42,.45)}'
            . '.cms-consent-kicker{display:inline-flex;align-items:center;gap:.5rem;padding:.35rem .75rem;border-radius:999px;background:rgba(37,99,235,.1);color:var(--cms-consent-accent);font-size:.8rem;font-weight:700;letter-spacing:.04em;text-transform:uppercase}'
            . '.cms-consent-lead{margin:.5rem 0 0;font-size:1.05rem;line-height:1.7;color:#1e293b}'
            . '.cms-consent-hero__stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:1rem}'
            . '.cms-consent-stat{padding:1rem 1.1rem;border:1px solid rgba(148,163,184,.22);border-radius:18px;background:rgba(255,255,255,.82);backdrop-filter:blur(8px)}'
            . '.cms-consent-stat__label{display:block;margin-bottom:.45rem;color:var(--cms-consent-muted);font-size:.82rem;text-transform:uppercase;letter-spacing:.04em}'
            . '.cms-consent-stat strong{font-size:1rem;line-height:1.5}'
            . '.cms-consent-panel-grid,.cms-consent-category-grid{display:grid;gap:1.5rem}'
            . '.cms-consent-panel-grid{grid-template-columns:repeat(auto-fit,minmax(280px,1fr))}'
            . '.cms-consent-card,.cms-consent-category{padding:1.5rem;border:1px solid var(--cms-consent-border);border-radius:24px;background:var(--cms-consent-bg);box-shadow:0 18px 40px -34px rgba(15,23,42,.32)}'
            . '.cms-consent-card--accent{background:linear-gradient(180deg,#ffffff 0%,#f8fbff 100%)}'
            . '.cms-consent-card__header,.cms-consent-category__header,.cms-consent-section__header{display:flex;justify-content:space-between;gap:1rem;align-items:flex-start;flex-wrap:wrap}'
            . '.cms-consent-card__header h2,.cms-consent-section__header h2,.cms-consent-category__header h3{margin:0;color:var(--cms-consent-text)}'
            . '.cms-consent-section{display:grid;gap:1.25rem}'
            . '.cms-consent-section__header p,.cms-consent-category__header p,.cms-consent-muted,.cms-consent-empty{margin:.55rem 0 0;color:var(--cms-consent-muted);line-height:1.7}'
            . '.cms-consent-status-pill,.cms-consent-category__status,.cms-consent-category__badge,.cms-consent-hint{display:inline-flex;align-items:center;justify-content:center;padding:.45rem .8rem;border-radius:999px;font-size:.82rem;font-weight:700;background:#eff6ff;color:#1d4ed8}'
            . '.cms-consent-hint{background:#f1f5f9;color:#334155}'
            . '.cms-consent-meta-list{display:grid;gap:.85rem;margin-top:1.15rem}'
            . '.cms-consent-meta-list div,.cms-consent-info-item,.cms-consent-service-item__meta{display:flex;justify-content:space-between;gap:1rem;align-items:flex-start;flex-wrap:wrap}'
            . '.cms-consent-meta-list span,.cms-consent-info-item span,.cms-consent-service-item__meta span{color:var(--cms-consent-muted);font-size:.92rem}'
            . '.cms-consent-meta-list a{font-weight:700;text-decoration:none}'
            . '.cms-consent-actions{display:flex;flex-wrap:wrap;gap:.85rem;margin-top:1rem}'
            . '.cms-consent-button{appearance:none;border:1px solid transparent;border-radius:999px;padding:.9rem 1.2rem;font-weight:700;cursor:pointer;transition:all .2s ease}'
            . '.cms-consent-button--primary{background:var(--cms-consent-accent);color:#fff}'
            . '.cms-consent-button--secondary{background:#0f172a;color:#fff}'
            . '.cms-consent-button--ghost{background:#fff;border-color:var(--cms-consent-border);color:#0f172a}'
            . '.cms-consent-button:hover{transform:translateY(-1px);box-shadow:0 10px 25px -18px rgba(15,23,42,.75)}'
            . '.cms-consent-category{display:grid;gap:1rem;border-left:4px solid #cbd5e1}'
            . '.cms-consent-category[data-cms-consent-category-state="accepted"]{border-left-color:#16a34a;background:linear-gradient(180deg,#ffffff 0%,#f0fdf4 100%)}'
            . '.cms-consent-category[data-cms-consent-category-state="rejected"]{border-left-color:#dc2626;background:linear-gradient(180deg,#ffffff 0%,#fef2f2 100%)}'
            . '.cms-consent-category[data-cms-consent-category-state="always"]{border-left-color:#2563eb;background:linear-gradient(180deg,#ffffff 0%,#eff6ff 100%)}'
            . '.cms-consent-category__badges{display:flex;gap:.6rem;flex-wrap:wrap;align-items:center}'
            . '.cms-consent-category__badge--required{background:#dbeafe;color:#1e40af}'
            . '.cms-consent-service-list{display:grid;gap:.85rem;padding:0;margin:0;list-style:none}'
            . '.cms-consent-service-item{padding:1rem 1rem 1.05rem;border-radius:18px;background:var(--cms-consent-bg-soft);border:1px solid rgba(148,163,184,.2)}'
            . '.cms-consent-service-item__title{display:flex;justify-content:space-between;gap:1rem;flex-wrap:wrap;align-items:flex-start;margin-bottom:.55rem}'
            . '.cms-consent-service-item__title span{color:var(--cms-consent-muted);font-size:.92rem}'
            . '.cms-consent-service-item p{margin:.35rem 0 .75rem;color:#334155;line-height:1.65}'
            . '.cms-consent-info-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:1rem;margin-top:1rem}'
            . '.cms-consent-info-item{padding:1rem 1.05rem;border-radius:18px;background:rgba(255,255,255,.8);border:1px solid rgba(148,163,184,.22)}'
            . '.cms-consent-info-item strong,.cms-consent-info-item a{font-size:.98rem;line-height:1.5;word-break:break-word}'
            . '.cms-consent-note{margin-top:1rem;padding:1rem 1.1rem;border-radius:18px;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;line-height:1.7}'
            . '.cms-consent-page[data-cms-consent-state="all"] .cms-consent-status-pill{background:#dcfce7;color:#166534}'
            . '.cms-consent-page[data-cms-consent-state="necessary"] .cms-consent-status-pill{background:#e0f2fe;color:#075985}'
            . '.cms-consent-page[data-cms-consent-state="custom"] .cms-consent-status-pill{background:#ede9fe;color:#5b21b6}'
            . '.cms-consent-page[data-cms-consent-state="unavailable"] .cms-consent-status-pill{background:#f1f5f9;color:#475569}'
            . '@media (max-width:768px){.cms-consent-page{gap:1.5rem}.cms-consent-hero,.cms-consent-card,.cms-consent-category{padding:1.2rem;border-radius:20px}.cms-consent-actions{flex-direction:column}.cms-consent-button{width:100%}}'
            . '</style>';
    }

    private function formatOverviewTimestamp(string $timestamp): string
    {
        $timestamp = trim($timestamp);
        if ($timestamp === '') {
            return '';
        }

        $date = date_create($timestamp);
        if ($date === false) {
            return $timestamp;
        }

        return $date->format($this->locale() === 'de' ? 'd.m.Y H:i' : 'Y-m-d H:i');
    }

    /** Sprache der Texte: unter `/en/…` die der Adresse, sonst die Sprache der Website (wie TranslationService::forRequest()). */
    private function locale(): string
    {
        $locale = $this->urlLocale();

        return $locale !== '' ? $locale : TranslationService::getInstance()->getLocale();
    }

    /** Sprachpräfix der aufgerufenen Adresse, '' ohne Präfix. */
    private function urlLocale(): string
    {
        try {
            $context = class_exists(\CMS\Router::class, false) ? \CMS\Router::instance()->getRequestContext() : [];
        } catch (\Throwable) {
            $context = [];
        }

        return !empty($context['is_localized']) ? (string)$context['locale'] : '';
    }

    private function text(string $key, ?string $locale = null): string
    {
        return TranslationService::getInstance()->translate('cookie.' . $key, 'default', [], $locale ?? $this->locale());
    }

    /**
     * Gespeicherter Text ohne eigenes Feld je Sprache (Kategorien, Dienste): In anderen Sprachen als Deutsch gilt die Übersetzung,
     * solange der deutsche Vorgabetext unverändert ist; eigene Texte bleiben.
     */
    private function storedText(string $key, string $stored): string
    {
        $locale = $this->locale();
        if ($locale === 'de' || trim($stored) === '' || trim($stored) !== $this->text($key, 'de')) {
            return $stored;
        }

        return $this->text($key, $locale);
    }

    /** Banner- oder Knopftext: außerhalb von Deutsch zuerst das englische Feld, dann der eigene Text, sonst die Vorgabe. */
    private function settingText(string $option, string $key): string
    {
        if ($this->locale() !== 'de') {
            $english = trim($this->getSetting($option . '_en'));
            if ($english !== '') {
                return $english;
            }
        }
        $stored = trim($this->getSetting($option));

        return $stored !== '' ? $this->storedText($key, $stored) : $this->text($key);
    }

    private function preferencesUrl(): string
    {
        return SITE_URL . ContentLocalizationService::getInstance()->buildLocalizedPath('/cookie-einstellungen', $this->urlLocale());
    }

    /** Interner Link in der Sprache der Seite, wenn es dort eine veröffentlichte Fassung gibt; sonst unverändert. */
    private function localizedLink(string $url): string
    {
        $locale = $this->urlLocale();
        if ($url === '' || $locale === '') {
            return $url;
        }

        return (string)(Content\Translation\MenuLocalizer::localize([['url' => $url]], $locale)[0]['url'] ?? $url);
    }

    private function getSetting(string $key, string $default = ''): string
    {
        return OptionStore::getInstance()->get($key) ?? $default;
    }

    private function sanitizePosition(string $position): string
    {
        return in_array($position, ['bottom', 'center'], true) ? $position : 'bottom';
    }

    private function sanitizeHexColor(string $hex): string
    {
        return preg_match('/^#[a-f0-9]{6}$/i', $hex) === 1 ? $hex : self::DEFAULT_PRIMARY_COLOR;
    }

    /**
     * Audit 4.3.6 (REFS-18): Datenschutz-Link des Banners über Legal\LegalPageLinks::privacyUrl(); die Einstellung
     * `cookie_policy_url` gilt nur, wenn sie extern ist oder auf eine veröffentlichte Seite zeigt. '' = kein Link.
     */
    private function resolvePolicyUrl(): string
    {
        $configured = trim($this->getSetting('cookie_policy_url', ''));
        if ($configured !== '' && $this->sanitizeUrl($configured) !== $configured) {
            $configured = '';
        }

        return $this->localizedLink(Legal\LegalPageLinks::privacyUrl($configured));
    }

    private function sanitizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || str_starts_with($url, '/') || filter_var($url, FILTER_VALIDATE_URL)) {
            return $url;
        }

        return '';
    }

    private function sanitizeOptionalUrl(string $url): string
    {
        $url = $this->cleanUrlInput($url);
        if ($url === '') {
            return '';
        }

        if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $url) && preg_match('~^[^\s/:?#]+(?::\d+)?(?:[/?#].*)?$~u', $url)) {
            $url = 'https://' . ltrim($url, '/');
        }

        if (preg_match('/\s/u', $url) === 1) {
            return '';
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return '';
        }

        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = $this->normalizeUrlHost((string)($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }

        if (isset($parts['port']) && ((int)$parts['port'] < 1 || (int)$parts['port'] > 65535)) {
            return '';
        }

        $normalized = $scheme . '://' . $host;
        if (isset($parts['port'])) {
            $normalized .= ':' . (int)$parts['port'];
        }

        $path = trim((string)($parts['path'] ?? ''));
        if ($path !== '') {
            $normalized .= '/' . ltrim($path, '/');
        }

        $query = trim((string)($parts['query'] ?? ''));
        if ($query !== '') {
            $normalized .= '?' . $query;
        }

        return $normalized;
    }

    private function cleanUrlInput(string $url): string
    {
        $url = str_replace(["\u{00A0}", "\u{200B}", "\u{FEFF}"], ' ', $url);
        $url = preg_replace('/[\x00-\x1F\x7F]+/u', '', $url) ?? $url;
        $url = preg_replace('/^\p{Z}+|\p{Z}+$/u', '', $url) ?? $url;

        return trim($url);
    }

    private function normalizeUrlHost(string $host): string
    {
        $host = trim($host);
        if ($host === '') {
            return '';
        }

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $ipv6 = trim($host, '[]');
            return filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[' . strtolower($ipv6) . ']' : '';
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }

        if (function_exists('idn_to_ascii')) {
            $asciiHost = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($asciiHost) && $asciiHost !== '') {
                $host = $asciiHost;
            }
        }

        $host = strtolower($host);
        if (preg_match('/^[a-z0-9._-]+$/', $host) !== 1 || str_contains($host, '..')) {
            return '';
        }

        return $host;
    }

    private function formatCookieNames(string $cookieNames): string
    {
        $names = array_values(array_filter(array_map('trim', explode(',', $cookieNames))));
        return implode(', ', $names);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    private function escapeAttr(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    public function hasConsentForCategory(string $categorySlug, bool $blockWithoutDecision = false): bool
    {
        $categorySlug = trim($categorySlug);
        if ($categorySlug === '' || $categorySlug === 'necessary' || !$this->isEnabled()) {
            return true;
        }

        $snapshot = $this->getRequestConsentSnapshot();
        if ($snapshot === null) {
            return !$blockWithoutDecision;
        }

        return in_array($categorySlug, $snapshot['accepted_categories'], true);
    }

    public function hasConsentForService(string $serviceSlug, string $fallbackCategory = '', bool $blockWithoutDecision = false): bool
    {
        $serviceSlug = trim($serviceSlug);
        if ($serviceSlug === '' && $fallbackCategory === '') {
            return true;
        }

        if (!$this->isEnabled()) {
            return true;
        }

        $snapshot = $this->getRequestConsentSnapshot();
        if ($snapshot === null) {
            return !$blockWithoutDecision;
        }

        if ($serviceSlug !== '' && in_array($serviceSlug, $snapshot['accepted_services'], true)) {
            return true;
        }

        if ($fallbackCategory !== '') {
            return in_array($fallbackCategory, $snapshot['accepted_categories'], true);
        }

        return false;
    }

    /**
     * @return array{accepted_categories: array<int, string>, accepted_services: array<int, string>}|null
     */
    private function getRequestConsentSnapshot(): ?array
    {
        $cookieValue = $_COOKIE['cc_cookie'] ?? null;
        if (!is_string($cookieValue) || trim($cookieValue) === '') {
            return null;
        }

        $decoded = json_decode(rawurldecode($cookieValue), true);
        if (!is_array($decoded)) {
            $decoded = json_decode($cookieValue, true);
        }

        if (!is_array($decoded)) {
            return null;
        }

        $acceptedCategories = array_values(array_filter(array_map(
            static fn($value): string => is_scalar($value) ? trim((string)$value) : '',
            is_array($decoded['categories'] ?? null) ? $decoded['categories'] : []
        )));

        if (!in_array('necessary', $acceptedCategories, true)) {
            array_unshift($acceptedCategories, 'necessary');
        }

        return [
            'accepted_categories' => array_values(array_unique($acceptedCategories)),
            'accepted_services' => $this->flattenAcceptedServices(is_array($decoded['services'] ?? null) ? $decoded['services'] : []),
        ];
    }

    /**
     * @param array<string, mixed> $services
     * @return array<int, string>
     */
    private function flattenAcceptedServices(array $services): array
    {
        $acceptedServices = [];

        foreach ($services as $serviceGroup) {
            if (!is_array($serviceGroup)) {
                continue;
            }

            foreach ($serviceGroup as $serviceSlug) {
                if (!is_scalar($serviceSlug)) {
                    continue;
                }

                $slug = trim((string)$serviceSlug);
                if ($slug !== '') {
                    $acceptedServices[] = $slug;
                }
            }
        }

        return array_values(array_unique($acceptedServices));
    }
}
