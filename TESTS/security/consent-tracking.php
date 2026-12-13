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

/**
 * Audit 4.2.0 (AP-17, INFO-6, entschieden 13.12.2026): Die Funktionsnutzung erfasst Angemeldete nur noch mit Einwilligung in
 * „analytics“, wie Gäste. Die Datenschutz-Vorlage nennt die Statistik, solange sie erfassen kann (Consent-Banner aktiv).
 * Ohne Datenbank: der Dienst schreibt in eine Attrappe, die nur die INSERT-Aufrufe zählt.
 */
T::run('AP-17 / INFO-6: Funktionsnutzung Angemeldeter nur mit Einwilligung, Abschnitt in der Datenschutz-Vorlage', static function (): void {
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

    $db = new class () extends \CMS\Database {
        /** @var list<array> */
        public array $inserts = [];

        public function __construct()
        {
        }

        public function getPrefix(): string
        {
            return 'cms_';
        }

        public function execute(string $sql, array $params = []): \PDOStatement
        {
            $this->inserts[] = $params;

            return (new \PDO('sqlite::memory:'))->prepare('SELECT 1');
        }
    };
    $usage = (new ReflectionClass(\CMS\Services\FeatureUsageService::class))->newInstanceWithoutConstructor();
    \Closure::bind(function () use ($db): void {
        $this->db = $db;
        $this->tableReady = true;
    }, $usage, \CMS\Services\FeatureUsageService::class)();

    $cookie = static fn (array $categories): string => rawurlencode((string) json_encode(['categories' => $categories, 'services' => new stdClass()]));
    $track = static function (string $key) use ($usage, $db): array {
        $before = count($db->inserts);
        $result = $usage->trackFeatureUsage($key, 'member', '/member/' . $key);

        return [$result, count($db->inserts) - $before];
    };

    try {
        $optionRef->setValue(null, $options);
        $moduleRef->setValue(null, $modules);
        $consentRef->setValue(null, $consent);
        $setOptions(['cookie_consent_enabled' => '1']);

        $_SESSION = ['user_id' => 7];
        $_COOKIE = [];
        T::check($track('profil') === [false, 0], 'angemeldet ohne Entscheidung: keine Funktionsnutzung gespeichert');

        $_COOKIE = ['cc_cookie' => $cookie(['necessary'])];
        T::check($track('nachrichten') === [false, 0], 'angemeldet, nur notwendige: keine Funktionsnutzung gespeichert');

        $_SESSION = [];
        T::check($track('forum') === [false, 0], 'Gast ohne Einwilligung: weiterhin nichts gespeichert');

        $_COOKIE = ['cc_cookie' => $cookie(['necessary', 'analytics'])];
        T::check($track('suche') === [true, 1], 'Gast mit Einwilligung „analytics“: gespeichert');

        $_SESSION = ['user_id' => 7];
        T::check($track('dashboard') === [true, 1], 'angemeldet mit Einwilligung „analytics“: gespeichert');
        T::check(($db->inserts[count($db->inserts) - 1][6] ?? null) === 7, 'angemeldet mit Einwilligung: Konto-ID wie bisher mitgeschrieben');

        T::check(\CMS\Services\FeatureUsageService::isCollectionActive(), 'Consent-Banner aktiv: Statistik gilt als aktiv');
        $setOptions(['cookie_consent_enabled' => '0']);
        T::check(!\CMS\Services\FeatureUsageService::isCollectionActive(), 'Consent-Banner aus: Statistik gilt als inaktiv');
        T::check($track('einstellungen') === [false, 0], 'Consent-Banner aus: auch Angemeldete werden nicht erfasst');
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

    $section = \CMS\Services\FeatureUsageService::privacySection(true, 180);
    T::check(str_contains($section, '<h3>9a. Statistik zur Nutzung von Funktionen</h3>'), 'Datenschutz-Abschnitt 9a vorhanden, wenn aktiv');
    T::check(str_contains($section, '180 Tage') && str_contains($section, 'Art. 6 Abs. 1 lit. a DSGVO') && str_contains($section, '§ 25 Abs. 1'), 'Abschnitt nennt Frist und Rechtsgrundlage');
    T::check(str_contains(\CMS\Services\FeatureUsageService::privacySection(true, 0), 'ohne feste Frist'), 'Abschnitt ohne Frist sagt das');
    T::check(\CMS\Services\FeatureUsageService::privacySection(false, 180) === '', 'inaktiv: kein Abschnitt');

    $legal = (string) file_get_contents(ABSPATH . 'admin/modules/legal/LegalSitesModule.php');
    T::check(
        preg_match('/function buildPrivacyTemplate\b.*?\$html \.= \$this->buildFeatureUsagePrivacySection\(\);/s', $legal) === 1
            && preg_match('/function buildFeatureUsagePrivacySection\b.*?FeatureUsageService::privacySection\(\s*\\\\CMS\\\\Services\\\\FeatureUsageService::isCollectionActive\(\)/s', $legal) === 1,
        'Datenschutz-Vorlage übernimmt den Abschnitt zur Funktionsnutzung'
    );
});
