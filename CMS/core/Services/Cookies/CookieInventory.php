<?php
/**
 * Bestand an Cookies und Diensten einer Website (4.5.2, V45-COOKIE): eigene Cookies, Dienste aus der Cookie-Verwaltung, eingebundene
 * Messdienste und Meldungen der Plugins. Liefert die Daten der Seite „Cookies und Dienste“, auch für eigene Vorlagen der Themes, und
 * die Warnungen der Verwaltung.
 *
 * @package CMSv2\Core\Services\Cookies
 */

declare(strict_types=1);

namespace CMS\Services\Cookies;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\CookieConsentService;
use CMS\Services\CoreModuleService;
use CMS\Services\OptionStore;
use CMS\Services\SEO\SeoAnalyticsRenderer;
use CMS\Services\SEO\SeoSettingsStore;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type Entry array{name: string, purpose: string, provider: string, duration: string, required: bool, storage: string, category: string}
 */
final class CookieInventory
{
    /** Der Banner fragt ab: Auswahl, Knöpfe, alle Dienste. */
    public const STATE_BANNER = 'banner';
    /** Kein Banner: alle Dienste, nichts auszuwählen. */
    public const STATE_INFO = 'info';
    /** Modul „Recht“ aus oder Cookie-Verwaltung nie geöffnet: nur die eigenen Cookies. */
    public const STATE_BASIC = 'basic';
    public const STATES = [self::STATE_BANNER, self::STATE_INFO, self::STATE_BASIC];

    /** Filter: `list<Entry> $entries, string $locale, string $state` */
    public const FILTER = 'cms_cookie_entries';

    /** Eine Prüfung, die länger zurückliegt, sagt über den heutigen Stand nichts mehr. */
    public const SCAN_MAX_DAYS = 90;

    /** Dienst der Cookie-Verwaltung für die eigenen Cookies */
    public const CORE_SERVICE = 'cms_core';

    private const DEFAULT_CATEGORIES = ['necessary', 'functional', 'analytics', 'marketing', 'external_media'];

    /**
     * Messdienste, die 365CMS selbst einbinden kann (SEO → Analytics): Anbieter in SeoAnalyticsRenderer, Dienst in der Cookie-Verwaltung und
     * die Cookies, die `cms-analytics.js` beim Widerruf kennt.
     *
     * @var array<string, array{slug: string, name: string, provider: string, cookies: list<string>}>
     */
    private const PROVIDERS = [
        'matomo' => ['slug' => 'matomo', 'name' => 'Matomo', 'provider' => '', 'cookies' => ['_pk_*', 'mtm_*', 'MATOMO_SESSID']],
        'ga4' => ['slug' => 'google_analytics', 'name' => 'Google Analytics', 'provider' => 'Google', 'cookies' => ['_ga', '_ga_*', '_gid', '_gat*']],
        'gtm' => ['slug' => 'google_tag_manager', 'name' => 'Google Tag Manager', 'provider' => 'Google', 'cookies' => ['_ga', '_ga_*', '_gid', '_gat*', '_gcl_*']],
        'metaPixel' => ['slug' => 'facebook_pixel', 'name' => 'Meta Pixel', 'provider' => 'Meta', 'cookies' => ['_fbp', '_fbc']],
    ];

    /** Vorgabetext für selbst betriebenes Matomo bis 4.5.1; er wertete den Dienst, statt ihn zu beschreiben. */
    private const OLD_MATOMO_TEXT = 'Self-hosted Matomo-Instanz. Kann bei berechtigtem Interesse bzw. DSGVO-konformer Eigenhosting-Konfiguration als essenzieller Dienst behandelt werden.';

    /** @var array{categories: list<object>, services: list<object>}|null */
    private ?array $rows = null;

    public function state(): string
    {
        if (CookieConsentService::getInstance()->isEnabled()) {
            return self::STATE_BANNER;
        }

        return self::legalModule() && $this->rows() !== null ? self::STATE_INFO : self::STATE_BASIC;
    }

    /**
     * Fertige Daten für die Seite und für Vorlagen der Themes. `categories` enthält nur Kategorien mit Einträgen; die eigenen Cookies
     * stehen dort als Dienst `cms_core` und ausführlich unter `cookies`.
     *
     * @return array<string, mixed>
     */
    public function overview(string $state): array
    {
        $entries = $this->entries($state);
        $categories = $state === self::STATE_BASIC ? [] : $this->categories($state);
        $categories = ['necessary' => $categories['necessary'] ?? $this->category('necessary', '', '', true)] + $categories;

        $own = [];
        foreach ($entries as $entry) {
            if ($entry['category'] !== 'necessary' && isset($categories[$entry['category']]) && !$entry['required']) {
                $categories[$entry['category']]['cookies'][] = $entry;
            } else {
                $own[] = $entry;
            }
        }
        array_unshift($categories['necessary']['services'], [
            'slug' => self::CORE_SERVICE,
            'name' => CookieTexts::text('service.cms_core.name'),
            'provider' => CookieTexts::text('page.own_provider'),
            'description' => CookieTexts::text('service.cms_core.description'),
            'cookie_names' => implode(', ', array_column($own, 'name')),
            'is_essential' => true,
            'duration' => '',
            'no_cookies' => false,
            'lang' => '',
        ]);
        $categories = array_filter($categories, static fn (array $category): bool => $category['services'] !== [] || $category['cookies'] !== []);

        $consent = CookieConsentService::getInstance();

        return [
            'state' => $state,
            'enabled' => $state === self::STATE_BANNER,
            'policy_url' => $consent->policyUrl(),
            'preferences_url' => $consent->pageUrl(),
            'updated_at' => $state === self::STATE_BASIC || $this->scanAge() > self::SCAN_MAX_DAYS ? '' : self::option('cookie_scan_last_run'),
            'categories' => array_values($categories),
            'service_count' => array_sum(array_map(static fn (array $category): int => count($category['services']), $categories)),
            'matomo' => $state === self::STATE_BASIC ? ['enabled' => false] : $this->matomo($categories),
            'cookies' => $own,
        ];
    }

    /**
     * Eigene Cookies samt den Meldungen der Plugins und Themes. Einträge des Cores lassen sich nicht entfernen oder ändern.
     *
     * @return list<Entry>
     */
    public function entries(string $state): array
    {
        $core = CoreCookies::entries($state === self::STATE_BANNER);

        return [...$core, ...self::reported($core, $state)];
    }

    /**
     * @param list<Entry> $core
     * @return list<Entry> Einträge, die nicht vom Core stammen
     */
    private static function reported(array $core, string $state): array
    {
        try {
            $filtered = Hooks::applyFilters(self::FILTER, $core, CookieTexts::locale(), $state);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('cookies')->warning('Ein Plugin ist beim Melden seiner Cookies ausgefallen.', ['exception' => $e]);
            $filtered = [];
        }
        $known = array_flip(array_column($core, 'name'));
        $more = [];
        foreach (is_array($filtered) ? $filtered : [] as $entry) {
            $entry = self::cleanEntry($entry);
            if ($entry !== null && !isset($known[$entry['name']]) && count($more) < 100) {
                $known[$entry['name']] = true;
                $more[] = $entry;
            }
        }

        return $more;
    }

    /** @return Entry|null null = unbrauchbar */
    private static function cleanEntry(mixed $entry): ?array
    {
        if (!is_array($entry)) {
            return null;
        }
        $clean = [];
        foreach (['name' => 120, 'purpose' => 400, 'provider' => 120, 'duration' => 120] as $field => $length) {
            $value = $entry[$field] ?? '';
            if (!is_string($value) || preg_match('//u', $value) !== 1) {
                return null;
            }
            $clean[$field] = mb_substr(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', strip_tags($value))), 0, $length);
        }
        $required = $entry['required'] ?? true;
        $storage = $entry['storage'] ?? CoreCookies::COOKIE;
        $category = $entry['category'] ?? 'necessary';
        if ($clean['name'] === '' || !is_bool($required) || !is_string($category) || !in_array($storage, [CoreCookies::COOKIE, CoreCookies::LOCAL_STORAGE, CoreCookies::SESSION_STORAGE], true)) {
            return null;
        }

        return $clean + ['required' => $required, 'storage' => $storage, 'category' => $category];
    }

    /**
     * Kategorien mit ihren Diensten aus der Cookie-Verwaltung; bei laufendem Banner auch eingebundene Messdienste, die dort fehlen.
     *
     * @return array<string, array<string, mixed>>
     */
    private function categories(string $state): array
    {
        $rows = $this->rows();
        $categories = [];
        foreach ($rows['categories'] ?? [] as $row) {
            $slug = (string) $row->slug;
            $categories[$slug] = $this->category($slug, (string) $row->name, (string) ($row->description ?? ''), (int) ($row->is_required ?? 0) === 1 || $slug === 'necessary');
        }
        if ($rows === null) {
            foreach (array_diff(self::DEFAULT_CATEGORIES, ['functional']) as $slug) {
                $categories[$slug] = $this->category($slug, '', '', $slug === 'necessary');
            }
        }

        $documented = [];
        foreach ($rows['services'] ?? [] as $row) {
            $slug = (string) ($row->slug ?? '');
            $essential = (int) ($row->is_essential ?? 0) === 1;
            $category = $essential ? 'necessary' : (string) ($row->category_slug ?? 'necessary');
            $documented[] = $slug;
            if ($slug === self::CORE_SERVICE) {
                continue;
            }
            $categories[$category] ??= $this->category($category, ucfirst(str_replace('_', ' ', $category)), '', $essential);
            $categories[$category]['services'][] = $this->service($slug, (string) ($row->name ?? ''), (string) ($row->provider ?? ''), (string) ($row->description ?? ''), (string) ($row->cookie_names ?? ''), $essential);
        }
        if ($state === self::STATE_BANNER) {
            foreach (self::activeProviders() as $key => $provider) {
                $known = self::PROVIDERS[$key];
                if (!in_array($known['slug'], $documented, true) && isset($categories[$provider['category']])) {
                    $categories[$provider['category']]['services'][] = $this->service($known['slug'], $known['name'], $known['provider'], CookieTexts::text('service.' . $known['slug'] . '.description'), '', false);
                }
            }
        }

        return $categories;
    }

    /** @return array<string, mixed> */
    private function category(string $slug, string $name, string $description, bool $required): array
    {
        $default = in_array($slug, self::DEFAULT_CATEGORIES, true);

        return [
            'slug' => $slug,
            'name' => $name === '' && $default ? CookieTexts::text('category.' . $slug . '.name') : CookieTexts::entry('category', $slug, 'name', $name),
            'description' => $description === '' && $name === '' && $default ? CookieTexts::text('category.' . $slug . '.description') : CookieTexts::entry('category', $slug, 'description', $description),
            'required' => $required,
            'lang' => self::foreignText('category', $slug, $description),
            'services' => [],
            'cookies' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function service(string $slug, string $name, string $provider, string $description, string $cookies, bool $essential): array
    {
        if ($slug === 'matomo' && in_array(trim($description), [self::OLD_MATOMO_TEXT, CookieTexts::text('service.matomo.self_hosted', 'de')], true)) {
            $description = CookieTexts::text('service.matomo.self_hosted');
        }
        $extra = CookieTexts::extra('service', $slug);
        $none = ($extra['no_cookies'] ?? '') === '1';
        $names = self::names($cookies);
        if ($names === [] && !$none) {
            $names = self::knownNames($slug);
        }

        return [
            'slug' => $slug,
            'name' => CookieTexts::entry('service', $slug, 'name', $name),
            'provider' => CookieTexts::stored('service.' . $slug . '.provider', $provider),
            'description' => CookieTexts::entry('service', $slug, 'description', $description),
            'cookie_names' => $none ? '' : implode(', ', $names),
            'is_essential' => $essential,
            'duration' => $none ? '' : ((CookieTexts::locale() !== 'de' ? $extra['duration_en'] ?? '' : '') ?: ($extra['duration'] ?? '')),
            'no_cookies' => $none,
            'lang' => self::foreignText('service', $slug, $description),
        ];
    }

    /** Steht auf einer anderssprachigen Seite der deutsche Text des Betreibers? Dann bekommt er seine Sprache als Angabe. */
    private static function foreignText(string $kind, string $slug, string $description): string
    {
        return CookieTexts::locale() !== 'de' && trim($description) !== '' && $description !== CookieTexts::text($kind . '.' . $slug . '.self_hosted') && CookieTexts::entry($kind, $slug, 'description', $description) === $description ? 'de' : '';
    }

    /**
     * Namen der Cookies, die ein eingebundener Messdienst setzt. Ohne Cookies betriebenes Matomo setzt keine.
     *
     * @return list<string>
     */
    private static function knownNames(string $service): array
    {
        if ($service === 'matomo' && !empty(self::activeProviders()['matomo']['disableCookies'])) {
            return [];
        }
        foreach (self::PROVIDERS as $provider) {
            if ($provider['slug'] === $service) {
                return $provider['cookies'];
            }
        }

        return [];
    }

    /** @return list<string> */
    private static function names(string $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $list)), static fn (string $name): bool => $name !== ''));
    }

    /**
     * Muster der Cookies und Speichereinträge, die der Browser beim Widerruf einer Kategorie löschen darf; `*` steht für beliebige Zeichen.
     *
     * @param list<object> $services Zeilen aus `cookie_services` mit `slug`, `category_slug`, `is_essential` und `cookie_names`
     * @return array<string, list<string>>
     */
    public function deletable(array $services): array
    {
        $patterns = [];
        foreach ($services as $row) {
            $category = (int) ($row->is_essential ?? 0) === 1 ? 'necessary' : (string) ($row->category_slug ?? 'necessary');
            $patterns[$category] = [...$patterns[$category] ?? [], ...self::names((string) ($row->cookie_names ?? '')), ...($category === 'necessary' ? [] : self::knownNames((string) $row->slug))];
        }
        foreach (self::activeProviders() as $key => $provider) {
            $patterns[$provider['category']] = [...$patterns[$provider['category']] ?? [], ...self::PROVIDERS[$key]['cookies']];
        }
        if (Hooks::getCallbacks(self::FILTER) !== []) {
            foreach (self::reported([], self::STATE_BANNER) as $entry) {
                $patterns[$entry['required'] ? 'necessary' : $entry['category']][] = $entry['name'];
            }
        }
        $result = [];
        foreach ($patterns as $category => $names) {
            $names = array_map(static fn (string $name): string => (string) preg_replace('/<[^>]*>|\{[^}]*\}|\*+/', '*', $name), $names);
            $names = array_filter($names, static fn (string $name): bool => $name !== session_name() && preg_match('/^[^\s;,=]{2,120}$/', $name) === 1 && strlen(str_replace('*', '', $name)) >= 2);
            if ($names !== []) {
                $result[(string) $category] = array_values(array_unique($names));
            }
        }

        return $result;
    }

    /**
     * @param array<string, array<string, mixed>> $categories
     * @return array<string, mixed>
     */
    private function matomo(array $categories): array
    {
        $service = null;
        foreach ($categories as $category) {
            foreach ($category['services'] as $candidate) {
                $service = $candidate['slug'] === 'matomo' ? $candidate : $service;
            }
        }
        $active = self::activeProviders()['matomo'] ?? null;
        $url = self::sanitizeOptionalUrl(self::option('cookie_matomo_self_hosted_url')) ?: self::sanitizeOptionalUrl(self::option('seo_analytics_matomo_url'));
        if ($service === null && $active === null && $url === '') {
            return ['enabled' => false];
        }
        $setting = static fn (string $own, string $seo): bool => (($value = self::option($own)) !== '' ? $value : self::option($seo)) === '1';

        return [
            'enabled' => true,
            'url' => $url,
            'hosting_region' => CookieTexts::stored('matomo.hosting_default', CookieTexts::ownSetting('cookie_matomo_hosting_region')),
            // Bis 4.5.1 stand hier die interne Nummer der Website; Vorlagen dürfen den Schlüssel weiter lesen.
            'site_id' => '',
            'ip_anonymization' => $setting('cookie_matomo_ip_anonymization', 'seo_analytics_anonymize_ip'),
            'respect_dnt' => $setting('cookie_matomo_respect_dnt', 'seo_analytics_respect_dnt'),
            'disable_cookies' => self::option('cookie_matomo_disable_cookies') === '1' || !empty($active['disableCookies']),
            'log_retention_days' => max(0, (int) self::option('cookie_matomo_log_retention_days')),
            'note' => CookieTexts::ownSetting('cookie_matomo_dsgvo_note'),
            'is_essential' => (bool) ($service['is_essential'] ?? false),
        ];
    }

    /**
     * Hinweise für den Betreiber; die öffentliche Seite zeigt sie nicht.
     *
     * @return list<array{key: string, text: string, services: list<string>}>
     */
    public function warnings(): array
    {
        $rows = $this->rows();
        $optional = $silent = $slugs = [];
        foreach ($rows['services'] ?? [] as $row) {
            $slug = (string) $row->slug;
            $slugs[] = $slug;
            if ($slug === self::CORE_SERVICE) {
                continue;
            }
            if ((int) ($row->is_essential ?? 0) !== 1 && (string) $row->category_slug !== 'necessary') {
                $optional[] = (string) $row->name;
            }
            if (self::names((string) ($row->cookie_names ?? '')) === [] && (CookieTexts::extra('service', $slug)['no_cookies'] ?? '') !== '1' && self::knownNames($slug) === []) {
                $silent[] = (string) $row->name;
            }
        }
        $undocumented = [];
        foreach (array_keys(self::activeProviders()) as $key) {
            if (!in_array(self::PROVIDERS[$key]['slug'], $slugs, true)) {
                $undocumented[] = self::PROVIDERS[$key]['name'];
            }
        }

        $warnings = [];
        $add = static function (string $key, string $text, array $services = []) use (&$warnings): void {
            $warnings[] = ['key' => $key, 'text' => $text, 'services' => $services];
        };
        if ($optional !== [] && !CookieConsentService::getInstance()->isEnabled()) {
            $add('no_banner', 'Freiwillige Dienste sind eingetragen, aber der Cookie-Banner ist aus. Besucher können sie nicht ablehnen.', $optional);
        }
        if ($silent !== []) {
            $add('no_cookies', 'Bei diesen Diensten fehlen die Cookies. Trag die Namen ein oder wähle „Setzt keine Cookies“.', $silent);
        }
        if ($undocumented !== []) {
            $add('undocumented', 'Diese Dienste sind unter SEO → Analytics eingeschaltet, stehen aber nicht in der Liste der Dienste.', $undocumented);
        }
        $age = $this->scanAge();
        if ($age > self::SCAN_MAX_DAYS) {
            $add('scan', $age === PHP_INT_MAX ? 'Die Website wurde noch nie auf Dienste durchsucht.' : sprintf('Die letzte Suche nach Diensten ist %d Tage her. Starte sie neu, damit die Liste stimmt.', $age));
        }

        return $warnings;
    }

    /** Tage seit der letzten Suche nach Diensten; PHP_INT_MAX = nie. */
    private function scanAge(): int
    {
        $time = strtotime(self::option('cookie_scan_last_run'));

        return $time === false ? PHP_INT_MAX : max(0, intdiv(time() - $time, 86400));
    }

    /**
     * Zeilen der Cookie-Verwaltung; null, solange sie nie geöffnet wurde (dann fehlen die Tabellen).
     *
     * @return array{categories: list<object>, services: list<object>}|null
     */
    private function rows(): ?array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }
        try {
            $db = Database::instance();
            $prefix = $db->getPrefix();
            if (!$db->tableExists($prefix . 'cookie_categories') || !$db->tableExists($prefix . 'cookie_services')) {
                return null;
            }

            return $this->rows = [
                'categories' => $db->get_results("SELECT slug, name, description, is_required FROM {$prefix}cookie_categories WHERE is_active = 1 OR is_required = 1 ORDER BY sort_order ASC, name ASC") ?: [],
                'services' => $db->get_results("SELECT slug, name, provider, category_slug, description, cookie_names, is_essential FROM {$prefix}cookie_services WHERE is_active = 1 OR is_essential = 1 ORDER BY is_essential DESC, provider ASC, name ASC") ?: [],
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, array<string, mixed>> Messdienste, die `cms-analytics.js` nach der Einwilligung lädt */
    private static function activeProviders(): array
    {
        try {
            $db = Database::instance();

            return array_intersect_key((new SeoAnalyticsRenderer(new SeoSettingsStore($db, $db->getPrefix())))->getClientConfig()['providers'], self::PROVIDERS);
        } catch (\Throwable) {
            return [];
        }
    }

    private static function legalModule(): bool
    {
        try {
            return CoreModuleService::getInstance()->isModuleEnabled('legal');
        } catch (\Throwable) {
            return true;
        }
    }

    private static function option(string $name): string
    {
        return trim((string) OptionStore::getInstance()->get($name));
    }

    private static function sanitizeOptionalUrl(string $url): string
    {
        $url = self::cleanUrlInput($url);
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
        $host = self::normalizeUrlHost((string)($parts['host'] ?? ''));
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

    private static function cleanUrlInput(string $url): string
    {
        $url = str_replace(["\u{00A0}", "\u{200B}", "\u{FEFF}"], ' ', $url);
        $url = preg_replace('/[\x00-\x1F\x7F]+/u', '', $url) ?? $url;
        $url = preg_replace('/^\p{Z}+|\p{Z}+$/u', '', $url) ?? $url;

        return trim($url);
    }

    private static function normalizeUrlHost(string $host): string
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
}
