<?php
/**
 * Audit 4.2.0 (AP-17, Punkt 17.2): Eigene Reichweitenmessung (Seitenaufrufe, Web-Vitals, Funktionsnutzung von Gästen) nur mit
 * Einwilligung in die Kategorie „analytics“ aus dem Consent-Banner, für Gäste und Angemeldete gleich. Vorher galten Angemeldete
 * pauschal als eingewilligt und Gäste nie. Ohne Datenbank: Optionen, Modulstatus und Consent-Dienst im Speicher.
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('AP-17 / 17.2: Reichweitenmessung nur mit Einwilligung „analytics“, auch für Angemeldete', static function (): void {
    $optionRef = new ReflectionProperty(\CMS\Services\OptionStore::class, 'instance');
    $moduleRef = new ReflectionProperty(\CMS\Services\CoreModuleService::class, 'instance');
    $consentRef = new ReflectionProperty(\CMS\Services\CookieConsentService::class, 'instance');
    $saved = [$optionRef->getValue(), $moduleRef->getValue(), $consentRef->getValue(), $_SESSION ?? null, $_COOKIE];

    $options = (new ReflectionClass(\CMS\Services\OptionStore::class))->newInstanceWithoutConstructor();
    $setOptions = static function (array $values) use ($options): void {
        \Closure::bind(function () use ($values): void {
            $this->values = $values;
            $this->autoloaded = true;
            $this->complete = true;
            $this->lazy = [];
        }, $options, \CMS\Services\OptionStore::class)();
    };
    $settings = new class () extends \CMS\Services\SettingsService {
        public function __construct()
        {
        }

        public function get(string $group, string $key, mixed $default = null): mixed
        {
            return $default;
        }
    };
    $modules = (new ReflectionClass(\CMS\Services\CoreModuleService::class))->newInstanceWithoutConstructor();
    \Closure::bind(function () use ($settings): void {
        $this->settings = $settings;
    }, $modules, \CMS\Services\CoreModuleService::class)();
    $consent = (new ReflectionClass(\CMS\Services\CookieConsentService::class))->newInstanceWithoutConstructor();

    $cookie = static fn (array $categories): string => rawurlencode((string) json_encode(['categories' => $categories, 'services' => new stdClass()]));

    try {
        $optionRef->setValue(null, $options);
        $moduleRef->setValue(null, $modules);
        $consentRef->setValue(null, $consent);
        $setOptions(['cookie_consent_enabled' => '1']);

        $_SESSION = ['user_id' => 7];
        $_COOKIE = [];
        T::check(\CMS\Services\CookieConsentService::getInstance()->isEnabled(), 'Vorbedingung: Consent-Banner aktiv');
        T::check(!\CMS\Services\TrackingService::hasAnalyticsConsent(), 'angemeldet ohne Entscheidung: keine Einwilligung');

        $_COOKIE = ['cc_cookie' => $cookie(['necessary'])];
        T::check(!\CMS\Services\TrackingService::hasAnalyticsConsent(), 'angemeldet, nur notwendige: keine Einwilligung');

        $_COOKIE = ['cc_cookie' => $cookie(['necessary', 'marketing'])];
        T::check(!\CMS\Services\TrackingService::hasAnalyticsConsent(), 'nur Marketing gewählt: keine Einwilligung für Statistik');

        $_SESSION = [];
        $_COOKIE = ['cc_cookie' => $cookie(['necessary', 'analytics'])];
        T::check(\CMS\Services\TrackingService::hasAnalyticsConsent(), 'Gast mit Einwilligung „analytics“: erfasst');

        $_SESSION = ['user_id' => 7];
        T::check(\CMS\Services\TrackingService::hasAnalyticsConsent(), 'angemeldet mit Einwilligung „analytics“: erfasst');

        $setOptions(['cookie_consent_enabled' => '0']);
        T::check(!\CMS\Services\TrackingService::hasAnalyticsConsent(), 'Consent-Banner aus: keine Einwilligung, auch mit altem Cookie');

        $_COOKIE = [];
        $_SESSION = ['analytics_consent' => true];
        T::check(\CMS\Services\TrackingService::hasAnalyticsConsent(), 'von einer Erweiterung gesetzte Sitzungs-Einwilligung gilt weiter');
    } finally {
        $optionRef->setValue(null, $saved[0]);
        $moduleRef->setValue(null, $saved[1]);
        $consentRef->setValue(null, $saved[2]);
        if ($saved[3] === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $saved[3];
        }
        $_COOKIE = $saved[4];
    }
});
