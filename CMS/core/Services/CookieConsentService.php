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
use CMS\Services\Cookies\CookieInventory;
use CMS\Services\Cookies\CookiePage;
use CMS\Services\Cookies\CookiePageView;
use CMS\Services\Cookies\CookieTexts;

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
        'selection', 'selection_rejected',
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
            'bannerText' => CookieTexts::setting('cookie_banner_text', 'banner_text'),
            'acceptText' => CookieTexts::setting('cookie_accept_text', 'accept'),
            'rejectText' => CookieTexts::setting('cookie_reject_text', 'reject'),
            'essentialText' => CookieTexts::setting('cookie_essential_text', 'essential'),
            // Audit 4.3.6 (REFS-18): nur eine veröffentlichte Seite (bzw. externe Adresse); sonst kein Link statt 404.
            'policyUrl' => $this->policyUrl(),
            // Audit 4.2.0 (AP-17.6): Impressum im Banner, weil der Banner die Links im Seitenfuß verdeckt.
            'imprintUrl' => Legal\LegalPageLinks::published()['imprint']['path'] ?? '',
            'preferencesUrl' => $this->pageUrl(),
            'texts' => ['category_necessary' => $this->text('category.necessary.name')]
                + array_combine(self::CLIENT_TEXTS, array_map(fn (string $key): string => $this->text($key), self::CLIENT_TEXTS)),
            'categories' => $consentConfig['categories'],
            'sections' => $consentConfig['sections'],
            // Namen, die der Browser beim Widerruf löscht (4.5.2).
            'cookies' => (object) $consentConfig['cookies'],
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
     * Seite „Cookies und Dienste“ für die Theme-Vorlage `page`. `slug` und `content_type` behalten ihre Werte, weil Themes daran ihre
     * eigene Vorlage erkennen; die Daten dafür stehen in `consent_overview` (siehe CookieInventory::overview()).
     *
     * @param string $state einer der Zustände in CookieInventory::STATES für die Vorschau der Verwaltung, sonst der tatsächliche
     * @return array<string, mixed>
     */
    public function getPublicConsentPage(string $state = ''): array
    {
        $inventory = new CookieInventory();
        $preview = in_array($state, CookieInventory::STATES, true);
        $overview = $inventory->overview($preview ? $state : $inventory->state());

        return [
            'id' => 0,
            'title' => CookieTexts::text('page.title'),
            'slug' => 'cookie-einstellungen',
            'content_type' => 'cookie_consent',
            'meta_description' => CookieTexts::text('page.description'),
            'consent_overview' => $overview,
            'content' => CookiePageView::render($overview, $preview),
            'updated_at' => (string) $overview['updated_at'],
        ];
    }

    private function managedInDatabase(): bool
    {
        return $this->db->tableExists($this->prefix . 'cookie_categories') && $this->db->tableExists($this->prefix . 'cookie_services');
    }

    /**
     * @return array{categories: array<string, array<string, mixed>>, sections: array<int, array<string, string>>, cookies: array<string, list<string>>}
     */
    private function buildConsentConfiguration(): array
    {
        $categories = [];
        $serviceRows = [];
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
                "SELECT slug, name, category_slug, cookie_names, is_essential, is_active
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
                        'title' => CookieTexts::entry('category', $slug, 'name', (string)$row->name),
                        'description' => CookieTexts::entry('category', $slug, 'description', (string)($row->description ?? '')) ?: $this->text('section.default.description'),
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
                    'label' => CookieTexts::entry('service', (string)$service->slug, 'name', (string)$service->name),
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

        return ['categories' => $categories, 'sections' => $sections, 'cookies' => (new CookieInventory())->deletable($serviceRows ?: [])];
    }

    private function text(string $key): string
    {
        return CookieTexts::text($key);
    }

    /** Adresse der Seite „Cookies und Dienste“ in der Sprache der Anfrage. */
    public function pageUrl(): string
    {
        return SITE_URL . CookiePage::path(CookieTexts::urlLocale());
    }

    /** Interner Link in der Sprache der Seite, wenn es dort eine veröffentlichte Fassung gibt; sonst unverändert. */
    private function localizedLink(string $url): string
    {
        $locale = CookieTexts::urlLocale();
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
    public function policyUrl(): string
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
