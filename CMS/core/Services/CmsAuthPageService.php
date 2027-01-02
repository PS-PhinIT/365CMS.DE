<?php
declare(strict_types=1);

namespace CMS\Services;

use CMS\Auth;
use CMS\Auth\AuthManager;
use CMS\Database;
use CMS\Logger;
use CMS\Security;
use CMS\Services\Security\PasswordPolicyService;

if (!defined('ABSPATH')) {
    exit;
}

final class CmsAuthPageService
{
    /** Bezeichnungen der Farbfelder wie im Formular, für den Hinweis auf nicht übernommene Eingaben. */
    private const COLOR_LABELS = [
        'background_start' => 'Background Start',
        'background_end' => 'Background Ende',
        'card_background' => 'Card Hintergrund',
        'text_color' => 'Textfarbe',
        'muted_color' => 'Muted Text',
        'link_color' => 'Linkfarbe',
        'primary_color' => 'Primary Button',
        'primary_text_color' => 'Primary Text',
        'input_background' => 'Input Hintergrund',
        'input_border' => 'Input Border',
    ];

    private const SETTING_PREFIX = 'cms_loginpage_';
    private const FORGOT_PASSWORD_REQUEST_RATE_LIMIT_ATTEMPTS = 5;
    private const FORGOT_PASSWORD_REQUEST_RATE_LIMIT_WINDOW = 900;
    private const FORGOT_PASSWORD_REQUEST_MIN_RESPONSE_MICROSECONDS = 350000;
    private const FORGOT_PASSWORD_RESET_RATE_LIMIT_ATTEMPTS = 10;
    private const FORGOT_PASSWORD_RESET_RATE_LIMIT_WINDOW = 900;
    private const FORGOT_PASSWORD_RESET_TOKEN_RATE_LIMIT_ATTEMPTS = 5;
    private const FORGOT_PASSWORD_RESET_TOKEN_RATE_LIMIT_WINDOW = 900;
    private const AUTH_CANONICAL_PATHS = [
        'login' => '/cms-login',
        'register' => '/cms-register',
        'forgot-password' => '/cms-password-forgot',
    ];
    private const AUTH_LEGACY_PATHS = [
        'login' => '/login',
        'register' => '/register',
        'forgot-password' => '/forgot-password',
    ];
    private const ALLOWED_LAYOUT_VARIANTS = ['centered', 'split'];
    private const ALLOWED_SLUG_MODES = ['cms', 'legacy'];
    private const SHOWCASE_PAGE_MODES = ['login', 'login_register'];
    private const SHOWCASE_IMAGE_POSITIONS = ['left', 'right'];
    private const SHOWCASE_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'avif'];
    private const SHOWCASE_MAX_FEATURES = 8;
    private const SHOWCASE_FEATURE_MAX_LENGTH = 140;
    private const SHOWCASE_PARTIAL = 'views/auth/partials/showcase.php';
    private const THEME_SHOWCASE_PARTIAL = 'auth/showcase.php';

    /**
     * Farbschlüssel der Loginseite, die ein Theme über `login_page.colors` in seiner theme.json vorschlagen kann.
     *
     * @var list<string>
     */
    public const COLOR_SETTING_KEYS = [
        'background_start',
        'background_end',
        'card_background',
        'text_color',
        'muted_color',
        'primary_color',
        'primary_text_color',
        'link_color',
        'input_background',
        'input_border',
    ];

    /** @var array<string, string> */
    private const SHARED_SETTING_DEFAULTS = [
        'registration_enabled' => '1',
        'member_registration_enabled' => '1',
        'privacy_page_id' => '0',
        'terms_page_id' => '0',
        'imprint_page_id' => '0',
        // 4.3.0 (W4.5): Knopf „Mit Firmenkonto anmelden“ im öffentlichen Login (Benutzer → Einstellungen → LDAP).
        'ldap_login_visible' => '0',
    ];

    private static ?self $instance = null;

    private Database $db;
    private Logger $logger;
    private string $prefix;

    /** @var array<string,string>|null */
    private ?array $settingsCache = null;

    private function __construct()
    {
        $this->db = Database::instance();
        $this->logger = Logger::instance()->withChannel('service.cms-auth-page');
        $this->prefix = $this->db->getPrefix();
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function getPath(string $page): string
    {
        $normalizedPage = $this->normalizePageKey($page);

        return self::AUTH_CANONICAL_PATHS[$normalizedPage] ?? self::AUTH_CANONICAL_PATHS['login'];
    }

    public function getLegacyPath(string $page): string
    {
        $normalizedPage = $this->normalizePageKey($page);

        return self::AUTH_LEGACY_PATHS[$normalizedPage] ?? self::AUTH_LEGACY_PATHS['login'];
    }

    public function getPublicPath(string $page, ?string $locale = null, ?array $settings = null): string
    {
        $settings ??= $this->getSettings();
        $normalizedPage = $this->normalizePageKey($page);
        $slugMode = $this->sanitizeEnum((string) ($settings['auth_slug_mode'] ?? 'cms'), self::ALLOWED_SLUG_MODES, 'cms');
        $path = $slugMode === 'legacy'
            ? $this->getLegacyPath($normalizedPage)
            : $this->getPath($normalizedPage);

        $resolvedLocale = trim((string) $locale);
        if ($resolvedLocale === '') {
            return $path;
        }

        try {
            return ContentLocalizationService::getInstance()->buildLocalizedPath($path, $resolvedLocale);
        } catch (\Throwable) {
            return $path;
        }
    }

    public function getPublicUrl(string $page, ?string $locale = null, array $query = []): string
    {
        $path = $this->getPublicPath($page, $locale);

        if ($query !== []) {
            $path .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $siteUrl = rtrim((string) (defined('SITE_URL') ? SITE_URL : ''), '/');
        if ($siteUrl === '') {
            return $path;
        }

        return $siteUrl . $path;
    }

    public function buildPath(string $page, array $query = []): string
    {
        $path = $this->getPath($page);
        if ($query === []) {
            return $path;
        }

        return $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string, string> */
    public function getSettings(): array
    {
        // Wird pro Request mehrfach aufgerufen (Router, Theme, Auth-Seiten) – Ergebnis merken.
        if ($this->settingsCache !== null) {
            return $this->settingsCache;
        }

        $settings = array_merge($this->getDefaultSettings(), self::SHARED_SETTING_DEFAULTS);

        try {
            // Über den Options-Cache statt zweier eigener Abfragen (LIKE-Scan auf settings) je Request.
            $store = OptionStore::getInstance();
            $prefixedNames = array_map(static fn(string $key): string => self::SETTING_PREFIX . $key, array_keys($settings));
            foreach ($store->getMany($prefixedNames) as $optionName => $value) {
                $settingKey = substr((string) $optionName, strlen(self::SETTING_PREFIX));
                if ($value !== null && $settingKey !== '' && array_key_exists($settingKey, $settings)) {
                    $settings[$settingKey] = $value;
                }
            }

            // Gemeinsam genutzte Einstellungen (ohne Präfix) haben Vorrang.
            foreach ($store->getMany(array_keys(self::SHARED_SETTING_DEFAULTS)) as $optionName => $value) {
                if ($value !== null && array_key_exists((string) $optionName, $settings)) {
                    $settings[(string) $optionName] = $value;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('CMS-Auth-Settings konnten nicht geladen werden.', [
                'exception' => $e->getMessage(),
            ]);
        }

        return $this->settingsCache = $settings;
    }

    /**
     * Auswahl der Verwaltung, samt geplanten Seiten: Ihre Zuordnung ginge sonst beim nächsten Speichern verloren. Die Links
     * auf den Anmeldeseiten erscheinen erst zum Termin (resolvePageLink()).
     *
     * @return array<int, array{id:int,title:string,slug:string,url:string}>
     */
    public function getPageOptions(): array
    {
        try {
            $rows = $this->db->get_results(
                "SELECT id, title, slug FROM {$this->prefix}pages WHERE status = 'published' ORDER BY title ASC"
            ) ?: [];

            $options = [];
            foreach ($rows as $row) {
                $id = (int) ($row->id ?? 0);
                $slug = trim((string) ($row->slug ?? ''));
                if ($id <= 0 || $slug === '') {
                    continue;
                }

                $options[] = [
                    'id' => $id,
                    'title' => trim((string) ($row->title ?? $slug)) !== '' ? (string) ($row->title ?? $slug) : $slug,
                    'slug' => $slug,
                    'url' => '/' . ltrim($slug, '/'),
                ];
            }

            return $options;
        } catch (\Throwable $e) {
            $this->logger->error('CMS-Auth-Seitenoptionen konnten nicht geladen werden.', [
                'exception' => $e->getMessage(),
            ]);
            return [];
        }
    }

    /**
     * Speichert alle Einstellungen der Loginseite. Bei Eingabefehlern (z. B. Showcase-Bild ohne Alternativtext)
     * wird nichts geschrieben; `errors` und die normalisierten `values` gehen an den Aufrufer zurück.
     *
     * @return array{success:bool,message?:string,error?:string,errors?:list<string>,values?:array<string,string>,changed_keys?:list<string>}
     */
    public function saveSettings(array $input): array
    {
        $this->settingsCache = null;

        try {
            $rejected = new \CMS\Http\RejectedInput();
            $values = $this->normalizeSettingsInput($input, $rejected);
            $errors = $this->collectSettingsErrors($input, $values);
            if ($errors !== []) {
                return [
                    'success' => false,
                    'error' => 'CMS Loginpage wurde nicht gespeichert: ' . implode(' ', $errors),
                    'errors' => $errors,
                    'values' => $values,
                ];
            }

            $previous = $this->getSettings();
            $this->settingsCache = null;
            $changedKeys = [];
            foreach ($values as $key => $value) {
                if ((string) ($previous[$key] ?? '') !== $value) {
                    $changedKeys[] = $key;
                }
            }

            foreach ($values as $key => $value) {
                $optionName = array_key_exists($key, self::SHARED_SETTING_DEFAULTS)
                    ? $key
                    : self::SETTING_PREFIX . $key;
                if (!$this->upsertSetting($optionName, $value)) {
                    throw new \RuntimeException('Einstellung „' . $optionName . '“ konnte nicht persistiert werden.');
                }
            }

            return $rejected->result('CMS Loginpage gespeichert.') + ['changed_keys' => $changedKeys];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'CMS Loginpage konnte nicht gespeichert werden: ' . $e->getMessage()];
        } finally {
            $this->settingsCache = null;
        }
    }

    /**
     * Farbvorschlag des aktiven Themes aus `theme.json` → `login_page.colors` (nur bekannte Schlüssel, nur #rrggbb).
     *
     * @return array<string, string>
     */
    public function getThemeLoginColors(): array
    {
        $themeJson = $this->readActiveThemeJson();
        $loginPage = is_array($themeJson['login_page'] ?? null) ? $themeJson['login_page'] : [];

        return $this->normalizeThemeColors($loginPage['colors'] ?? null);
    }

    /**
     * Filtert einen `login_page.colors`-Block auf die bekannten Farbschlüssel mit gültigem `#rrggbb`-Wert.
     *
     * @return array<string, string>
     */
    public function normalizeThemeColors(mixed $colors): array
    {
        if (!is_array($colors)) {
            return [];
        }

        $normalized = [];
        foreach (self::COLOR_SETTING_KEYS as $key) {
            $value = $colors[$key] ?? null;
            if (!is_string($value) || preg_match('/^#[0-9a-fA-F]{6}$/', trim($value)) !== 1) {
                continue;
            }

            $normalized[$key] = strtolower(trim($value));
        }

        return $normalized;
    }

    /**
     * Übernimmt die Farben aus `login_page.colors` des aktiven Themes in die `cms_loginpage_*`-Farbeinstellungen.
     * Andere Einstellungen bleiben unverändert.
     *
     * @return array{success:bool,message?:string,error?:string,changed_keys?:list<string>,theme?:string}
     */
    public function importThemeColors(): array
    {
        $colors = $this->getThemeLoginColors();
        $themeSlug = $this->getActiveThemeSlug();
        if ($colors === []) {
            return ['success' => false, 'error' => 'Das aktive Theme liefert keine Farben für die Loginseite (theme.json → login_page.colors).'];
        }

        $this->settingsCache = null;

        try {
            $previous = $this->getSettings();
            $changedKeys = [];
            foreach ($colors as $key => $value) {
                if ((string) ($previous[$key] ?? '') !== $value) {
                    $changedKeys[] = $key;
                }
                if (!$this->upsertSetting(self::SETTING_PREFIX . $key, $value)) {
                    throw new \RuntimeException('Einstellung „' . self::SETTING_PREFIX . $key . '“ konnte nicht persistiert werden.');
                }
            }

            return [
                'success' => true,
                'message' => count($colors) . ' Farbwert(e) aus dem Theme „' . $themeSlug . '“ übernommen.',
                'changed_keys' => $changedKeys,
                'theme' => $themeSlug,
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'Theme-Farben konnten nicht übernommen werden: ' . $e->getMessage()];
        } finally {
            $this->settingsCache = null;
        }
    }

    public function getActiveThemeSlug(): string
    {
        try {
            return class_exists(\CMS\ThemeManager::class) ? \CMS\ThemeManager::instance()->getActiveThemeSlug() : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Showcase-Bereich (Bild und Text) unter dem Login-Formular.
     *
     * Liefert null, wenn der Showcase deaktiviert ist, nicht zur Seite passt oder weder Überschrift noch
     * Feature-Punkte gesetzt sind. Alle Werte sind Rohtexte – Templates escapen selbst.
     *
     * @return array{position:string,eyebrow:string,headline:string,paragraphs:list<string>,features:list<string>,cta:?array{label:string,url:string},image:?array{src:string,webp:?string,alt:string,width:?int,height:?int}}|null
     */
    public function getShowcase(string $pageType = 'login'): ?array
    {
        return $this->buildShowcase($this->getSettings(), $pageType);
    }

    /**
     * Wie getShowcase(), aber mit übergebenen Einstellungen (Vorschau, Tests).
     *
     * @param array<string, mixed> $settings
     * @return array{position:string,eyebrow:string,headline:string,paragraphs:list<string>,features:list<string>,cta:?array{label:string,url:string},image:?array{src:string,webp:?string,alt:string,width:?int,height:?int}}|null
     */
    public function buildShowcase(array $settings, string $pageType = 'login'): ?array
    {
        if ((string) ($settings['showcase_enabled'] ?? '0') !== '1') {
            return null;
        }

        $pageMode = $this->sanitizeEnum((string) ($settings['showcase_pages'] ?? 'login'), self::SHOWCASE_PAGE_MODES, 'login');
        $allowedPages = $pageMode === 'login_register' ? ['login', 'register'] : ['login'];
        if (!in_array($pageType, $allowedPages, true)) {
            return null;
        }

        $headline = trim((string) ($settings['showcase_headline'] ?? ''));
        $features = $this->splitShowcaseFeatures((string) ($settings['showcase_features'] ?? ''));
        if ($headline === '' && $features === []) {
            return null;
        }

        $paragraphs = [];
        foreach (preg_split('/\R+/u', (string) ($settings['showcase_text'] ?? '')) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $paragraphs[] = $line;
            }
        }

        $cta = null;
        $ctaLabel = trim((string) ($settings['showcase_cta_label'] ?? ''));
        $ctaUrl = $this->sanitizeUrl($settings['showcase_cta_url'] ?? '');
        if ($ctaLabel !== '' && $ctaUrl !== '') {
            $cta = ['label' => $ctaLabel, 'url' => $ctaUrl];
        }

        $image = null;
        $imageUrl = $this->sanitizeShowcaseImageUrl($settings['showcase_image_url'] ?? '');
        $imageAlt = trim((string) ($settings['showcase_image_alt'] ?? ''));
        if ($imageUrl !== '' && $imageAlt !== '') {
            $width = (int) ($settings['showcase_image_width'] ?? 0);
            $height = (int) ($settings['showcase_image_height'] ?? 0);
            $hasSize = $width > 0 && $height > 0;
            $image = [
                'src' => $imageUrl,
                'webp' => $this->resolveShowcaseWebpUrl($imageUrl),
                'alt' => $imageAlt,
                'width' => $hasSize ? $width : null,
                'height' => $hasSize ? $height : null,
            ];
        }

        return [
            'position' => $this->sanitizeEnum((string) ($settings['showcase_image_position'] ?? 'left'), self::SHOWCASE_IMAGE_POSITIONS, 'left'),
            'eyebrow' => trim((string) ($settings['showcase_eyebrow'] ?? '')),
            'headline' => $headline,
            'paragraphs' => $paragraphs,
            'features' => $features,
            'cta' => $cta,
            'image' => $image,
        ];
    }

    /**
     * Pfad des Showcase-Partials: `<aktives Theme>/auth/showcase.php`, sonst das Core-Partial.
     */
    public function resolveShowcasePartial(): string
    {
        try {
            if (class_exists(\CMS\ThemeManager::class)) {
                $themePath = rtrim(\CMS\ThemeManager::instance()->getThemePath(), '/\\');
                $override = $themePath . '/' . self::THEME_SHOWCASE_PARTIAL;
                if ($themePath !== '' && is_file($override)) {
                    return $override;
                }
            }
        } catch (\Throwable) {
            // Ohne Theme-Kontext bleibt es beim Core-Partial.
        }

        return ABSPATH . self::SHOWCASE_PARTIAL;
    }

    /**
     * Gibt den Showcase aus (Theme-Override oder Core-Partial). Das Partial erhält `$showcase`, `$pageType`
     * und `$showcaseMode` (`cms` = Core-Loginseite, `legacy` = Theme-Vorlage).
     *
     * @param array<string, mixed>|null $showcase
     */
    public function renderShowcase(?array $showcase, string $pageType = 'login', string $mode = 'cms'): void
    {
        if ($showcase === null || $showcase === []) {
            return;
        }

        $partial = $this->resolveShowcasePartial();
        if (!is_file($partial)) {
            return;
        }

        $render = static function (string $__showcasePartial, array $showcase, string $pageType, string $showcaseMode): void {
            include $__showcasePartial;
        };

        try {
            $render($partial, $showcase, $pageType, in_array($mode, ['cms', 'legacy'], true) ? $mode : 'cms');
        } catch (\Throwable $e) {
            $this->logger->error('Login-Showcase konnte nicht gerendert werden.', [
                'partial' => basename(dirname($partial)) . '/' . basename($partial),
                'exception' => $e->getMessage(),
            ]);
        }
    }

    public function isRegistrationEnabled(?array $settings = null): bool
    {
        $settings ??= $this->getSettings();

        return ($settings['registration_enabled'] ?? '1') === '1'
            && ($settings['member_registration_enabled'] ?? '1') === '1';
    }

    public function isPasskeyLoginEnabled(?array $settings = null): bool
    {
        $settings ??= $this->getSettings();

        return ($settings['login_show_passkey'] ?? '1') === '1';
    }

    public function render(string $page, array $context = []): void
    {
        $settings = $this->getSettings();
        $siteName = defined('SITE_NAME') ? (string) SITE_NAME : '365CMS';
        $pageType = in_array($page, ['login', 'register', 'forgot-password', 'confirm-email'], true) ? $page : 'login';
        // Zwischenseite der Bestätigungslinks (PublicRouter::renderEmailConfirmationPage()): Formularziel, uid, Token und Texte.
        $confirmEmail = array_map('strval', is_array($context['confirm_email'] ?? null) ? $context['confirm_email'] : []);
        $pageTitle = match ($pageType) {
            'confirm-email' => (string) ($confirmEmail['title'] ?? 'E-Mail-Adresse bestätigen'),
            'register' => 'Registrieren',
            'forgot-password' => 'Passwort zurücksetzen',
            default => 'Anmelden',
        };

        $pageTitleText = $pageTitle . ' – ' . $siteName;
        $flashError = trim((string) ($_SESSION['error'] ?? ''));
        $flashSuccess = trim((string) ($_SESSION['success'] ?? ''));
        unset($_SESSION['error'], $_SESSION['success']);

        if ($flashError === '' && $pageType === 'login') {
            $flashError = $this->resolveLoginErrorFallback(\CMS\Http\Request::stringFromGet('login_error'));
        }

        $oldInputBag = is_array($_SESSION['auth_form_old'] ?? null) ? $_SESSION['auth_form_old'] : [];
        $oldInput = is_array($oldInputBag[$pageType] ?? null) ? $oldInputBag[$pageType] : [];
        unset($_SESSION['auth_form_old'][$pageType]);

        $csrfAction = match ($pageType) {
            'register' => 'register',
            'forgot-password' => 'forgot_password',
            default => 'login',
        };
        $csrfToken = Security::instance()->generateToken($csrfAction);

        $requestPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
        $requestLocale = 'de';
        try {
            $requestContext = ContentLocalizationService::getInstance()->resolveRequestContext($requestPath);
            $requestLocale = (string) ($requestContext['locale'] ?? 'de');
        } catch (\Throwable) {
            $requestLocale = 'de';
        }
        $documentLanguage = $this->normalizeHtmlLang($requestLocale);

        $loginUrl = $this->getPublicPath('login', $requestLocale, $settings);
        $registerUrl = $this->getPublicPath('register', $requestLocale, $settings);
        $forgotUrl = $this->getPublicPath('forgot-password', $requestLocale, $settings);
        try {
            $homeUrl = ContentLocalizationService::getInstance()->buildLocalizedPath('/', $requestLocale);
        } catch (\Throwable) {
            $homeUrl = '/';
        }
        $loginRedirect = trim((string) ($context['login_redirect'] ?? \CMS\Http\Request::stringFromGet('redirect')));
        $forgotStep = (string) ($context['forgot_step'] ?? \CMS\Http\Request::stringFromGet('step', 'request'));
        $forgotStep = in_array($forgotStep, ['request', 'reset', 'done'], true) ? $forgotStep : 'request';
        $resetToken = trim((string) ($context['reset_token'] ?? \CMS\Http\Request::stringFromGet('token')));
        if ($pageType === 'forgot-password' && $forgotStep === 'reset' && $resetToken !== '' && !headers_sent()) {
            header('Referrer-Policy: no-referrer', true);
        }
        $passkeyPayload = is_array($context['passkey_payload'] ?? null) ? $context['passkey_payload'] : ['available' => false, 'options_json' => '{}'];
        if (!$this->isPasskeyLoginEnabled($settings)) {
            $passkeyPayload = ['available' => false, 'options_json' => '{}'];
        }

        // 4.1.0 (1c): Knopf „Mit Microsoft anmelden“, sobald die Entra-ID-Anmeldung bereitsteht.
        $ssoLogin = ['available' => false, 'url' => '', 'label' => ''];
        if ($pageType === 'login') {
            try {
                $ssoService = \CMS\Auth\SSO\EntraSsoService::getInstance();
                if ($ssoService->isAvailable()) {
                    $ssoLogin = [
                        'available' => true,
                        'url' => \CMS\Auth\SSO\EntraSettings::START_PATH . (($ssoQuery = http_build_query(array_filter(
                            ['redirect' => $loginRedirect, 'lang' => $requestLocale !== 'de' ? $requestLocale : '']
                        ), '', '&', PHP_QUERY_RFC3986)) !== '' ? '?' . $ssoQuery : ''),
                        'label' => (string) ($ssoService->settings()['button_label'] ?? 'Mit Microsoft anmelden'),
                    ];
                }
            } catch (\Throwable) {
            }
        }

        $ldapLogin = $this->buildLdapLogin($pageType, $settings, $loginUrl, $loginRedirect);

        $registerEnabled = $this->isRegistrationEnabled($settings);
        $legalLinks = $this->resolveLegalLinks($settings);
        $passkeyErrorText = $this->resolveLoginErrorFallback('passkey');
        $showcase = $this->buildShowcase($settings, $pageType);

        $viewFile = ABSPATH . 'views/auth/cms-auth.php';
        if (!is_file($viewFile)) {
            throw new \RuntimeException('CMS Auth View fehlt: ' . $viewFile);
        }

        FixedTextTranslator::bufferFor($requestLocale);
        require $viewFile;
        exit;
    }

    /**
     * 4.3.0 (W4.5): Anmeldung mit Firmenkonto (LDAP). Das Formular erscheint unter `/cms-login?method=ldap`, sobald LDAP
     * eingerichtet ist; der Knopf im normalen Login nur mit der Einstellung `ldap_login_visible`.
     *
     * @param array<string, string> $settings
     * @return array{available: bool, active: bool, show_button: bool, url: string, local_url: string, label: string}
     */
    public function buildLdapLogin(string $pageType, array $settings, string $loginUrl, string $loginRedirect): array
    {
        $ldapLogin = ['available' => false, 'active' => false, 'show_button' => false, 'url' => '', 'local_url' => '', 'label' => 'Mit Firmenkonto anmelden'];
        if ($pageType !== 'login') {
            return $ldapLogin;
        }

        try {
            $available = AuthManager::instance()->isLdapEnabled()
                && \CMS\Auth\LDAP\LdapAuthProvider::instance()->isConfigured();
        } catch (\Throwable) {
            $available = false;
        }
        if (!$available) {
            return $ldapLogin;
        }

        $redirectQuery = $loginRedirect !== '' ? 'redirect=' . rawurlencode($loginRedirect) : '';
        $active = is_string($_GET['method'] ?? null) && $_GET['method'] === 'ldap';

        return [
            'available' => true,
            'active' => $active,
            'show_button' => !$active && ($settings['ldap_login_visible'] ?? '0') === '1',
            'url' => $loginUrl . '?method=ldap' . ($redirectQuery !== '' ? '&' . $redirectQuery : ''),
            'local_url' => $loginUrl . ($redirectQuery !== '' ? '?' . $redirectQuery : ''),
            'label' => 'Mit Firmenkonto anmelden',
        ];
    }

    private function resolveLoginErrorFallback(string $code): string
    {
        return match ($code) {
            'security' => 'Sicherheitsüberprüfung fehlgeschlagen. Bitte die Loginseite neu laden und erneut versuchen.',
            'passkey' => 'Die Passkey-Anmeldung konnte nicht abgeschlossen werden. Bitte erneut versuchen oder Passwort-Login nutzen.',
            'session_required' => 'Bitte melden Sie sich an, um den geschützten Bereich zu öffnen.',
            'invalid' => 'Anmeldung fehlgeschlagen. Bitte Zugangsdaten prüfen.',
            default => '',
        };
    }

    /** @return array{success:bool,message:string} */
    public function requestPasswordReset(string $email, ?string $locale = null): array
    {
        $email = trim($email);
        if ($email === '' || !Security::validateEmail($email)) {
            return ['success' => false, 'message' => 'Bitte eine gültige E-Mail-Adresse eingeben.'];
        }

        $requestStartedAt = microtime(true);

        $settings = $this->getSettings();
        $security = Security::instance();
        $clientIp = $security->getClientIp();
        $normalizedEmail = strtolower($email);

        if (!$security->checkDbRateLimit(
            $clientIp,
            'forgot_password_request',
            self::FORGOT_PASSWORD_REQUEST_RATE_LIMIT_ATTEMPTS,
            self::FORGOT_PASSWORD_REQUEST_RATE_LIMIT_WINDOW
        )) {
            $this->logger->warning('Passwort-Reset-Anfrage wegen Rate-Limit geblockt.', [
                'ip' => TrackingService::anonymizeIp($clientIp),
                'email' => $email,
            ]);

            return $this->withMinimumForgotPasswordRequestDuration([
                'success' => false,
                'message' => 'Zu viele Reset-Anfragen. Bitte warte einige Minuten und versuche es erneut.',
            ], $requestStartedAt);
        }

        if (!$this->checkPasswordResetIdentifierRateLimit(
            $normalizedEmail,
            'forgot_password_request_account',
            self::FORGOT_PASSWORD_REQUEST_RATE_LIMIT_ATTEMPTS,
            self::FORGOT_PASSWORD_REQUEST_RATE_LIMIT_WINDOW
        )) {
            $this->logger->warning('Passwort-Reset-Anfrage wegen konto-bezogenem Rate-Limit geblockt.', [
                'ip' => TrackingService::anonymizeIp($clientIp),
                'email' => $normalizedEmail,
            ]);

            return $this->withMinimumForgotPasswordRequestDuration([
                'success' => true,
                'message' => (string) ($settings['forgot_request_success_message'] ?? 'Falls ein Konto mit dieser E-Mail-Adresse existiert, haben wir einen Reset-Link versendet.'),
            ], $requestStartedAt);
        }

        Security::recordDbRateLimitAttempt($clientIp, 'forgot_password_request', $normalizedEmail);
        Security::recordDbRateLimitAttempt($clientIp, 'forgot_password_request_account', $normalizedEmail);

        try {
            // Unbestätigte Konten dürfen ebenfalls zurücksetzen: Der Link geht an dieselbe Adresse und
            // bestätigt sie damit (sonst bliebe eine fremd registrierte Adresse dauerhaft blockiert).
            $user = $this->db->get_row(
                "SELECT id, email FROM {$this->prefix}users WHERE email = ? AND status IN ('active', ?) LIMIT 1",
                [$email, EmailVerificationService::STATUS_UNVERIFIED]
            );

            if ($user !== null && !empty($user->email)) {
                if (AuthManager::instance()->isDirectoryManaged((int) $user->id)) {
                    // Kein lokales Passwort neben dem Verzeichnis (4.4.6); die Antwort bleibt dieselbe, damit sie nichts über Konten verrät.
                    $this->sendDirectoryPasswordNotice((string) $user->email, $locale);
                } else {
                    $this->sendPasswordResetLink($email, $locale);
                }
            }

            return $this->withMinimumForgotPasswordRequestDuration([
                'success' => true,
                'message' => (string) ($settings['forgot_request_success_message'] ?? 'Falls ein Konto mit dieser E-Mail-Adresse existiert, haben wir einen Reset-Link versendet.'),
            ], $requestStartedAt);
        } catch (\Throwable $e) {
            $this->logger->error('Passwort-Reset-Anfrage konnte nicht verarbeitet werden.', [
                'email' => $email,
                'exception' => $e->getMessage(),
            ]);
            return $this->withMinimumForgotPasswordRequestDuration([
                'success' => false,
                'message' => 'Die Passwort-Zurücksetzung konnte gerade nicht verarbeitet werden.',
            ], $requestStartedAt);
        }
    }

    /**
     * Mail statt Reset-Link für Konten, deren Passwort das Verzeichnis verwaltet (4.4.6).
     */
    private function sendDirectoryPasswordNotice(string $email, ?string $locale): bool
    {
        $siteName = defined('SITE_NAME') ? (string) SITE_NAME : '365CMS';
        $loginUrl = $this->getPublicUrl('login', $locale, ['method' => 'ldap']);
        $english = \CMS\Member\MemberI18n::normalizeLocale((string) $locale) === 'en';
        $subject = '[' . $siteName . '] ' . ($english ? 'Your password' : 'Dein Passwort');
        $body = $english
            ? "Hello,\n\nsomeone asked to reset the password of your account at {$siteName}. You sign in there with your company account, and your company manages its password. Please change it there or ask your IT support.\n\nThen sign in with your company account:\n{$loginUrl}\n\nIf this was not you, you can ignore this email. Nothing has changed.\n"
            : "Hallo,\n\nfür dein Konto bei {$siteName} wurde ein neues Passwort angefordert. Du meldest dich dort mit deinem Firmenkonto an, dessen Passwort dein Unternehmen verwaltet. Ändere es bitte dort oder frage deine IT.\n\nMelde dich danach mit deinem Firmenkonto an:\n{$loginUrl}\n\nWarst du das nicht, kannst du diese E-Mail ignorieren. An deinem Konto wurde nichts geändert.\n";

        return function_exists('cms_mail') && \cms_mail($email, $subject, $body, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /**
     * Legt einen Reset-Token an (ersetzt ältere der Adresse) und sendet den Link. Ohne Drosselung und ohne
     * Kontoprüfung: Aufrufer prüfen beides selbst (öffentliches Formular über `requestPasswordReset()`, Konsole
     * `user:reset-password --send-link` für ein bekanntes, aktives Konto). Seit 4.3.0 eigene Methode.
     *
     * @return bool ob die Mail übergeben wurde
     */
    public function sendPasswordResetLink(string $email, ?string $locale = null): bool
    {
        $settings = $this->getSettings();
        $expiryMinutes = max(5, min(1440, (int) ($settings['password_reset_expiry_minutes'] ?? '60')));
        $token = bin2hex(random_bytes(32));
        $hashedToken = hash('sha256', $token);
        $expiresAt = date('Y-m-d H:i:s', time() + ($expiryMinutes * 60));

        $this->db->execute("DELETE FROM {$this->prefix}password_resets WHERE email = ?", [$email]);
        $this->db->execute(
            "INSERT INTO {$this->prefix}password_resets (email, token, expires_at, created_at) VALUES (?, ?, ?, NOW())",
            [$email, $hashedToken, $expiresAt]
        );

        $resetUrl = $this->getPublicUrl('forgot-password', $locale, [
            'step' => 'reset',
            'token' => $token,
        ]);

        $subject = $this->renderTemplateText(
            (string) ($settings['password_reset_email_subject'] ?? ''),
            [
                '{site_name}' => defined('SITE_NAME') ? (string) SITE_NAME : '365CMS',
                '{brand_name}' => (string) ($settings['brand_name'] ?? '365CMS'),
                '{expires_minutes}' => (string) $expiryMinutes,
                '{reset_url}' => $resetUrl,
            ]
        );
        $body = $this->renderTemplateText(
            (string) ($settings['password_reset_email_body'] ?? ''),
            [
                '{site_name}' => defined('SITE_NAME') ? (string) SITE_NAME : '365CMS',
                '{brand_name}' => (string) ($settings['brand_name'] ?? '365CMS'),
                '{expires_minutes}' => (string) $expiryMinutes,
                '{reset_url}' => $resetUrl,
            ]
        );

        return function_exists('cms_mail') && \cms_mail($email, $subject, $body, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** @return array{success:bool,message:string} */
    public function resetPassword(string $token, string $password, string $passwordConfirmation): array
    {
        $token = trim($token);
        if ($token === '') {
            return ['success' => false, 'message' => 'Ungültiger Reset-Link.'];
        }

        $security = Security::instance();
        $clientIp = $security->getClientIp();
        $tokenRateLimitKey = hash('sha256', $token);

        // Höchstens so großzügig wie das Login-Limit (Einstellungen → Login & Sperren), mindestens das Zeitfenster
        // des Logins: Tokenversuche sind wie Passwortversuche zu behandeln.
        if (!$security->checkDbRateLimit(
            $clientIp,
            'forgot_password_reset',
            min(self::FORGOT_PASSWORD_RESET_RATE_LIMIT_ATTEMPTS, max(LoginThrottleSettings::maxAttempts(), LoginThrottleSettings::MIN_ATTEMPTS)),
            max(self::FORGOT_PASSWORD_RESET_RATE_LIMIT_WINDOW, LoginThrottleSettings::lockoutSeconds())
        )) {
            $this->logger->warning('Passwort-Reset wegen Rate-Limit geblockt.', [
                'ip' => TrackingService::anonymizeIp($clientIp),
            ]);

            return ['success' => false, 'message' => 'Zu viele Reset-Versuche. Bitte warte einige Minuten und versuche es erneut.'];
        }

        if (!$this->checkPasswordResetIdentifierRateLimit(
            $tokenRateLimitKey,
            'forgot_password_reset_token',
            self::FORGOT_PASSWORD_RESET_TOKEN_RATE_LIMIT_ATTEMPTS,
            self::FORGOT_PASSWORD_RESET_TOKEN_RATE_LIMIT_WINDOW
        )) {
            $this->logger->warning('Passwort-Reset wegen token-bezogenem Rate-Limit geblockt.', [
                'ip' => TrackingService::anonymizeIp($clientIp),
                'token_hash' => $tokenRateLimitKey,
            ]);

            return ['success' => false, 'message' => 'Zu viele Reset-Versuche. Bitte warte einige Minuten und versuche es erneut.'];
        }

        Security::recordDbRateLimitAttempt($clientIp, 'forgot_password_reset');
        Security::recordDbRateLimitAttempt($clientIp, 'forgot_password_reset_token', $tokenRateLimitKey);

        if ($password !== $passwordConfirmation) {
            return ['success' => false, 'message' => 'Die Passwörter stimmen nicht überein.'];
        }

        $policyResult = Auth::validatePasswordPolicy($password);
        if ($policyResult !== true) {
            return ['success' => false, 'message' => (string) $policyResult];
        }

        $settings = $this->getSettings();

        try {
            $row = $this->db->get_row(
                "SELECT email, expires_at FROM {$this->prefix}password_resets WHERE token = ? LIMIT 1",
                [hash('sha256', $token)]
            );

            if ($row === null || empty($row->email)) {
                return ['success' => false, 'message' => 'Ungültiger oder bereits verwendeter Reset-Link.'];
            }

            if (strtotime((string) $row->expires_at) < time()) {
                return ['success' => false, 'message' => 'Dieser Reset-Link ist abgelaufen. Bitte fordere einen neuen Link an.'];
            }

            // Wiederverwendung erst prüfbar, wenn das Konto feststeht (Historie je Benutzer).
            $resetUserId = (int) $this->db->get_var("SELECT id FROM {$this->prefix}users WHERE email = ? LIMIT 1", [(string) $row->email]);
            if (AuthManager::instance()->isDirectoryManaged($resetUserId)) {
                PasswordPolicyService::discardResetLinks($resetUserId);

                return ['success' => false, 'message' => AuthManager::DIRECTORY_PASSWORD_MESSAGE];
            }
            if ($resetUserId > 0 && PasswordPolicyService::getInstance()->isReused($resetUserId, $password)) {
                return ['success' => false, 'message' => (string) PasswordPolicyService::getInstance()->validate($password, $resetUserId)];
            }

            // SEC-410-19: Token zuerst atomar einlösen – zwei gleichzeitige Anfragen mit demselben Link setzen sonst beide
            // ein Passwort.
            $claimed = $this->db->execute(
                "DELETE FROM {$this->prefix}password_resets WHERE token = ?",
                [hash('sha256', $token)]
            )->rowCount();
            if ($claimed !== 1) {
                return ['success' => false, 'message' => 'Ungültiger oder bereits verwendeter Reset-Link.'];
            }

            $passwordHash = Security::instance()->hashPassword($password);
            $this->db->execute("UPDATE {$this->prefix}users SET password = ? WHERE email = ?", [$passwordHash, (string) $row->email]);
            if ($resetUserId > 0) {
                PasswordPolicyService::getInstance()->recordChange($resetUserId, $passwordHash, 'reset');
            }
            $this->db->execute("DELETE FROM {$this->prefix}password_resets WHERE email = ?", [(string) $row->email]);
            EmailVerificationService::getInstance()->markVerifiedByEmail((string) $row->email);
            // Bestehende Sitzungen werden über den Passwort-Fingerprint ungültig (Auth::checkSession());
            // die Einträge der Sitzungsübersicht gleich mit entfernen.
            $this->db->execute(
                "DELETE s FROM {$this->prefix}sessions s INNER JOIN {$this->prefix}users u ON u.id = s.user_id WHERE u.email = ?",
                [(string) $row->email]
            );

            return ['success' => true, 'message' => (string) ($settings['forgot_reset_success_message'] ?? 'Dein Passwort wurde erfolgreich geändert.')];
        } catch (\Throwable $e) {
            $this->logger->error('Passwort konnte nicht zurückgesetzt werden.', [
                'exception' => $e->getMessage(),
            ]);
            return ['success' => false, 'message' => 'Das Passwort konnte nicht zurückgesetzt werden.'];
        }
    }

    /**
     * Grenze je Konto (Reset anfordern) bzw. je Token (Reset ausführen). Audit 4.3.6 RACE-02: über
     * Security::checkDbIdentifierRateLimit(), das unter einer Datenbanksperre einen Eintrag reserviert, den das folgende
     * recordDbRateLimitAttempt() bestätigt. Vorher zählte hier ein SELECT ohne Reservierung, und parallele Anfragen von
     * verschiedenen IP-Adressen für dasselbe Konto lasen alle denselben Stand (im Test 17 statt 5 Reset-Mails).
     * Leere Kennung: gesperrt. Ohne nutzbare Datenbank: Grenze in der Sitzung.
     */
    private function checkPasswordResetIdentifierRateLimit(string $identifier, string $action, int $maxAttempts, int $timeWindow): bool
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return false;
        }

        return Security::checkDbIdentifierRateLimit($identifier, $action, $maxAttempts, $timeWindow, function () use ($identifier, $action, $maxAttempts, $timeWindow): bool {
            $this->logger->warning('Passwort-Reset Identifier-Rate-Limit konnte nicht geprüft werden.', ['action' => $action]);

            return Security::checkRateLimit('forgot_identifier_' . $action . '_' . hash('sha256', $identifier), $maxAttempts, $timeWindow);
        });
    }

    /** @param array{success:bool,message:string} $result */
    private function withMinimumForgotPasswordRequestDuration(array $result, float $startedAt): array
    {
        $elapsedMicroseconds = (int) ((microtime(true) - $startedAt) * 1000000);
        $remainingMicroseconds = self::FORGOT_PASSWORD_REQUEST_MIN_RESPONSE_MICROSECONDS - $elapsedMicroseconds;
        if ($remainingMicroseconds > 0) {
            usleep($remainingMicroseconds);
        }

        return $result;
    }

    /** @return array<string, string> */
    private function getDefaultSettings(): array
    {
        return [
            'brand_name' => defined('SITE_NAME') ? (string) SITE_NAME : '365CMS',
            'logo_url' => '',
            'card_width' => '520',
            'layout_variant' => 'centered',
            'auth_slug_mode' => 'cms',
            'background_start' => '#0f172a',
            'background_end' => '#1d4ed8',
            'card_background' => '#ffffff',
            'text_color' => '#0f172a',
            'muted_color' => '#475569',
            'primary_color' => '#2563eb',
            'primary_text_color' => '#ffffff',
            'link_color' => '#1d4ed8',
            'input_background' => '#f8fafc',
            'input_border' => '#cbd5e1',
            'headline_login' => 'Willkommen zurück',
            'headline_register' => 'Neues Konto erstellen',
            'headline_forgot' => 'Passwort zurücksetzen',
            'subheadline_login' => 'Melde dich direkt im CMS an – komplett unabhängig vom aktiven Frontend-Theme.',
            'subheadline_register' => 'Registriere dein Konto über die CMS-eigene Anmeldestrecke.',
            'subheadline_forgot' => 'Fordere einen sicheren Reset-Link direkt über die CMS-Loginpage an.',
            'footer_note' => '365CMS Core Login',
            'login_label_identifier' => 'Benutzername oder E-Mail',
            'login_label_password' => 'Passwort',
            'login_button_text' => 'Anmelden',
            'login_forgot_link_text' => 'Vergessen?',
            'login_identifier_placeholder' => 'name@example.de',
            'login_password_placeholder' => 'Dein Passwort',
            'login_remember_label' => 'Angemeldet bleiben',
            'login_show_remember' => '1',
            'login_show_passkey' => '1',
            'login_passkey_button_text' => 'Mit Passkey anmelden',
            'register_label_email' => 'E-Mail-Adresse',
            'register_label_username' => 'Benutzername',
            'register_label_password' => 'Passwort',
            'register_label_password_confirm' => 'Passwort bestätigen',
            'register_button_text' => 'Konto erstellen',
            'register_email_placeholder' => 'deine@email.de',
            'register_username_placeholder' => 'mein_name',
            'register_require_terms' => '1',
            // Captcha beim Registrieren (Core-Dienst `CaptchaService`, Kontext `register`): aus, bis die Vorlage es ausgibt (Standard-Vorlagen tun es).
            'register_captcha' => '0',
            'register_terms_label' => 'Ich akzeptiere die Nutzungsbedingungen und die Datenschutzerklärung.',
            'register_disabled_message' => 'Die Registrierung ist aktuell deaktiviert. Bitte kontaktiere uns bei Fragen direkt.',
            'forgot_label_email' => 'E-Mail-Adresse',
            'forgot_email_placeholder' => 'deine@email.de',
            'forgot_request_button_text' => 'Reset-Link senden',
            'forgot_reset_button_text' => 'Passwort ändern',
            'forgot_done_button_text' => 'Jetzt anmelden',
            'forgot_request_success_message' => 'Falls ein Konto mit dieser E-Mail-Adresse existiert, haben wir einen Reset-Link versendet.',
            'forgot_reset_success_message' => 'Dein Passwort wurde erfolgreich geändert.',
            'footer_link_login' => 'Zur Anmeldung',
            'footer_link_register' => 'Registrieren',
            'footer_link_forgot' => 'Passwort vergessen',
            'footer_link_home' => 'Zur Startseite',
            'showcase_enabled' => '0',
            'showcase_pages' => 'login',
            'showcase_image_url' => '',
            'showcase_image_alt' => '',
            'showcase_image_width' => '',
            'showcase_image_height' => '',
            'showcase_image_position' => 'left',
            'showcase_eyebrow' => '',
            'showcase_headline' => '',
            'showcase_text' => '',
            'showcase_features' => '',
            'showcase_cta_label' => '',
            'showcase_cta_url' => '',
            'password_reset_expiry_minutes' => '60',
            'password_reset_email_subject' => '[{site_name}] Passwort zurücksetzen',
            'password_reset_email_body' => "Hallo,\n\ndu hast eine Anfrage zum Zurücksetzen deines Passworts gestellt.\n\nKlicke auf den folgenden Link (gültig für {expires_minutes} Minuten):\n{reset_url}\n\nFalls du diese Anfrage nicht gestellt hast, kannst du diese E-Mail ignorieren.\n\nViele Grüße\n{brand_name}",
        ];
    }

    /** @return array<string, string> */
    private function normalizeSettingsInput(array $input, ?\CMS\Http\RejectedInput $rejected = null): array
    {
        $rejected ??= new \CMS\Http\RejectedInput();
        $current = array_merge($this->getDefaultSettings(), $this->getSettings());
        $color = static fn (string $key): string => $rejected->color(self::COLOR_LABELS[$key], $input[$key] ?? null, (string) $current[$key]);
        $publishedPageIds = $this->getPublishedPageIdMap();
        $showcaseImageUrl = $this->sanitizeShowcaseImageUrl($input['showcase_image_url'] ?? '');
        $showcaseImageSize = $showcaseImageUrl !== '' ? $this->readShowcaseImageSize($showcaseImageUrl) : null;

        return [
            'brand_name' => $this->sanitizeText($input['brand_name'] ?? $this->getDefaultSettings()['brand_name'], 80),
            'logo_url' => $this->sanitizeUrl($input['logo_url'] ?? ''),
            'card_width' => (string) $rejected->number('Kartenbreite', $input['card_width'] ?? null, 380, 960, (int) $current['card_width']),
            'layout_variant' => $this->sanitizeEnum((string) ($input['layout_variant'] ?? 'centered'), self::ALLOWED_LAYOUT_VARIANTS, 'centered'),
            'auth_slug_mode' => $this->sanitizeEnum((string) ($input['auth_slug_mode'] ?? 'cms'), self::ALLOWED_SLUG_MODES, 'cms'),
            'background_start' => $color('background_start'),
            'background_end' => $color('background_end'),
            'card_background' => $color('card_background'),
            'text_color' => $color('text_color'),
            'muted_color' => $color('muted_color'),
            'primary_color' => $color('primary_color'),
            'primary_text_color' => $color('primary_text_color'),
            'link_color' => $color('link_color'),
            'input_background' => $color('input_background'),
            'input_border' => $color('input_border'),
            'headline_login' => $this->sanitizeText($input['headline_login'] ?? '', 120),
            'headline_register' => $this->sanitizeText($input['headline_register'] ?? '', 120),
            'headline_forgot' => $this->sanitizeText($input['headline_forgot'] ?? '', 120),
            'subheadline_login' => $this->sanitizeTextarea($input['subheadline_login'] ?? '', 220),
            'subheadline_register' => $this->sanitizeTextarea($input['subheadline_register'] ?? '', 220),
            'subheadline_forgot' => $this->sanitizeTextarea($input['subheadline_forgot'] ?? '', 220),
            'footer_note' => $this->sanitizeText($input['footer_note'] ?? '', 120),
            'login_label_identifier' => $this->sanitizeText($input['login_label_identifier'] ?? '', 120),
            'login_label_password' => $this->sanitizeText($input['login_label_password'] ?? '', 120),
            'login_button_text' => $this->sanitizeText($input['login_button_text'] ?? '', 80),
            'login_forgot_link_text' => $this->sanitizeText($input['login_forgot_link_text'] ?? '', 80),
            'login_identifier_placeholder' => $this->sanitizeText($input['login_identifier_placeholder'] ?? '', 120),
            'login_password_placeholder' => $this->sanitizeText($input['login_password_placeholder'] ?? '', 120),
            'login_remember_label' => $this->sanitizeText($input['login_remember_label'] ?? '', 120),
            'login_show_remember' => !empty($input['login_show_remember']) ? '1' : '0',
            'login_show_passkey' => !empty($input['login_show_passkey']) ? '1' : '0',
            'login_passkey_button_text' => $this->sanitizeText($input['login_passkey_button_text'] ?? '', 120),
            'register_label_email' => $this->sanitizeText($input['register_label_email'] ?? '', 120),
            'register_label_username' => $this->sanitizeText($input['register_label_username'] ?? '', 120),
            'register_label_password' => $this->sanitizeText($input['register_label_password'] ?? '', 120),
            'register_label_password_confirm' => $this->sanitizeText($input['register_label_password_confirm'] ?? '', 120),
            'register_button_text' => $this->sanitizeText($input['register_button_text'] ?? '', 80),
            'register_email_placeholder' => $this->sanitizeText($input['register_email_placeholder'] ?? '', 120),
            'register_username_placeholder' => $this->sanitizeText($input['register_username_placeholder'] ?? '', 120),
            'register_require_terms' => !empty($input['register_require_terms']) ? '1' : '0',
            'register_captcha' => !empty($input['register_captcha']) ? '1' : '0',
            'register_terms_label' => $this->sanitizeTextarea($input['register_terms_label'] ?? '', 220),
            'register_disabled_message' => $this->sanitizeTextarea($input['register_disabled_message'] ?? '', 220),
            'forgot_label_email' => $this->sanitizeText($input['forgot_label_email'] ?? '', 120),
            'forgot_email_placeholder' => $this->sanitizeText($input['forgot_email_placeholder'] ?? '', 120),
            'forgot_request_button_text' => $this->sanitizeText($input['forgot_request_button_text'] ?? '', 80),
            'forgot_reset_button_text' => $this->sanitizeText($input['forgot_reset_button_text'] ?? '', 80),
            'forgot_done_button_text' => $this->sanitizeText($input['forgot_done_button_text'] ?? '', 80),
            'forgot_request_success_message' => $this->sanitizeTextarea($input['forgot_request_success_message'] ?? '', 220),
            'forgot_reset_success_message' => $this->sanitizeTextarea($input['forgot_reset_success_message'] ?? '', 220),
            'footer_link_login' => $this->sanitizeText($input['footer_link_login'] ?? '', 80),
            'footer_link_register' => $this->sanitizeText($input['footer_link_register'] ?? '', 80),
            'footer_link_forgot' => $this->sanitizeText($input['footer_link_forgot'] ?? '', 80),
            'footer_link_home' => $this->sanitizeText($input['footer_link_home'] ?? '', 80),
            'password_reset_expiry_minutes' => (string) $rejected->number('Gültigkeit des Reset-Links', $input['password_reset_expiry_minutes'] ?? null, 5, 1440, (int) $current['password_reset_expiry_minutes']),
            'password_reset_email_subject' => $this->sanitizeMultilineText($input['password_reset_email_subject'] ?? '', 180),
            'password_reset_email_body' => $this->sanitizeMultilineText($input['password_reset_email_body'] ?? '', 4000),
            'registration_enabled' => !empty($input['registration_enabled']) ? '1' : '0',
            'member_registration_enabled' => !empty($input['member_registration_enabled']) ? '1' : '0',
            'privacy_page_id' => $this->sanitizeExistingId($input['privacy_page_id'] ?? 0, $publishedPageIds),
            'terms_page_id' => $this->sanitizeExistingId($input['terms_page_id'] ?? 0, $publishedPageIds),
            'imprint_page_id' => $this->sanitizeExistingId($input['imprint_page_id'] ?? 0, $publishedPageIds),
            'showcase_enabled' => !empty($input['showcase_enabled']) ? '1' : '0',
            'showcase_pages' => $this->sanitizeEnum((string) ($input['showcase_pages'] ?? 'login'), self::SHOWCASE_PAGE_MODES, 'login'),
            'showcase_image_url' => $showcaseImageUrl,
            'showcase_image_alt' => $this->sanitizeText($input['showcase_image_alt'] ?? '', 160),
            'showcase_image_width' => $showcaseImageSize !== null ? (string) $showcaseImageSize['width'] : '',
            'showcase_image_height' => $showcaseImageSize !== null ? (string) $showcaseImageSize['height'] : '',
            'showcase_image_position' => $this->sanitizeEnum((string) ($input['showcase_image_position'] ?? 'left'), self::SHOWCASE_IMAGE_POSITIONS, 'left'),
            'showcase_eyebrow' => $this->sanitizeText($input['showcase_eyebrow'] ?? '', 60),
            'showcase_headline' => $this->sanitizeText($input['showcase_headline'] ?? '', 120),
            'showcase_text' => $this->sanitizeShowcaseText($input['showcase_text'] ?? ''),
            'showcase_features' => implode("\n", $this->splitShowcaseFeatures((string) ($input['showcase_features'] ?? ''))),
            'showcase_cta_label' => $this->sanitizeText($input['showcase_cta_label'] ?? '', 60),
            'showcase_cta_url' => $this->sanitizeUrl($input['showcase_cta_url'] ?? ''),
        ];
    }

    /**
     * Prüfungen, die nicht still korrigiert werden (der Admin muss die Eingabe anpassen).
     *
     * @param array<string, string> $values
     * @return list<string>
     */
    private function collectSettingsErrors(array $input, array $values): array
    {
        $errors = [];
        $rawImageUrl = trim((string) ($input['showcase_image_url'] ?? ''));
        if ($rawImageUrl !== '' && $values['showcase_image_url'] === '') {
            $errors[] = 'Showcase-Bild: Erlaubt sind nur Bilder aus der Mediathek (Pfad unter /uploads/, Endung jpg, jpeg, png, webp oder avif).';
        }

        if ($values['showcase_image_url'] !== '' && $values['showcase_image_alt'] === '') {
            $errors[] = 'Showcase-Bild: Bitte einen Alternativtext angeben.';
        }

        $rawCtaUrl = trim((string) ($input['showcase_cta_url'] ?? ''));
        if ($rawCtaUrl !== '' && $values['showcase_cta_url'] === '') {
            $errors[] = 'Showcase-Link: Die Ziel-URL ist ungültig (erlaubt sind interne Pfade und http(s)-Adressen).';
        } elseif (($values['showcase_cta_label'] === '') !== ($values['showcase_cta_url'] === '')) {
            $errors[] = 'Showcase-Link: Bitte Linktext und Ziel-URL gemeinsam angeben.';
        }

        return $errors;
    }

    /** Fließtext des Showcase: kein HTML, höchstens 600 Zeichen, jede nicht leere Zeile wird ein Absatz. */
    private function sanitizeShowcaseText(mixed $value): string
    {
        $text = $this->sanitizeMultilineText(\CMS\PlainText::stripTags((string) $value), 600);
        $lines = array_map('trim', explode("\n", $text));

        return trim(implode("\n", $lines));
    }

    /** @return list<string> */
    private function splitShowcaseFeatures(string $value): array
    {
        $features = [];
        foreach (preg_split('/\R/u', $value) ?: [] as $line) {
            $line = $this->sanitizeText($line, self::SHOWCASE_FEATURE_MAX_LENGTH);
            if ($line === '') {
                continue;
            }

            $features[] = $line;
            if (count($features) >= self::SHOWCASE_MAX_FEATURES) {
                break;
            }
        }

        return $features;
    }

    /**
     * Nur lokale Bilder aus der Mediathek: Pfad unter `/uploads/` (auch unterhalb eines `SITE_URL`-Unterpfads),
     * erlaubte Endungen, ohne Query, Fragment und Pfad-Traversal. Absolute URLs mit dem Origin von `SITE_URL`
     * werden auf den Pfad gekürzt; alle anderen externen URLs werden abgelehnt (CSP `img-src`).
     */
    private function sanitizeShowcaseImageUrl(mixed $value): string
    {
        $url = trim((string) $value);
        if ($url === '' || preg_match('/[\x00-\x20\x7F"\'<>\\\\]/', $url) === 1) {
            return '';
        }

        if (preg_match('#^https?://#i', $url) === 1) {
            $siteParts = parse_url(defined('SITE_URL') ? (string) SITE_URL : '');
            $urlParts = parse_url($url);
            if (!is_array($siteParts) || !is_array($urlParts) || empty($siteParts['host'])) {
                return '';
            }

            $sameOrigin = strtolower((string) ($urlParts['scheme'] ?? '')) === strtolower((string) ($siteParts['scheme'] ?? ''))
                && strtolower((string) ($urlParts['host'] ?? '')) === strtolower((string) $siteParts['host'])
                && (int) ($urlParts['port'] ?? 0) === (int) ($siteParts['port'] ?? 0)
                && !isset($urlParts['user'])
                && !isset($urlParts['pass']);
            if (!$sameOrigin || isset($urlParts['query']) || isset($urlParts['fragment'])) {
                return '';
            }

            $url = (string) ($urlParts['path'] ?? '');
        }

        if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return '';
        }

        if (preg_match('#^(?:/[A-Za-z0-9._~%-]+)*?/uploads/(?:[A-Za-z0-9._~%@+-]+/)*[A-Za-z0-9._~%@+-]+\.([A-Za-z0-9]+)$#', $url, $matches) !== 1) {
            return '';
        }

        if (preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $url) === 1 || preg_match('/%(?:2e|2f|5c|00)/i', $url) === 1) {
            return '';
        }

        if (!in_array(strtolower($matches[1]), self::SHOWCASE_IMAGE_EXTENSIONS, true) || $this->uploadRelativePath($url) === null) {
            return '';
        }

        return $url;
    }

    /**
     * Pfad innerhalb von `uploads/` für eine Showcase-Bild-URL, oder null, wenn die URL nicht auf das
     * Upload-Verzeichnis dieser Installation zeigt.
     */
    private function uploadRelativePath(string $url): ?string
    {
        $sitePath = rtrim((string) (parse_url(defined('SITE_URL') ? (string) SITE_URL : '', PHP_URL_PATH) ?? ''), '/');
        foreach (array_unique([$sitePath . '/uploads/', '/uploads/']) as $prefix) {
            if (!str_starts_with($url, $prefix)) {
                continue;
            }

            $relative = rawurldecode(substr($url, strlen($prefix)));

            return $relative !== '' && !str_contains($relative, '..') && !str_contains($relative, "\0") ? $relative : null;
        }

        return null;
    }

    private function resolveShowcaseFilePath(string $url): ?string
    {
        $relative = $this->uploadRelativePath($url);
        if ($relative === null) {
            return null;
        }

        $uploadRoot = rtrim(defined('UPLOAD_PATH') ? (string) UPLOAD_PATH : ABSPATH . 'uploads/', '/\\');
        $resolvedRoot = realpath($uploadRoot);
        $resolved = realpath($uploadRoot . '/' . $relative);
        if ($resolvedRoot === false || $resolved === false || !is_file($resolved)) {
            return null;
        }

        return str_starts_with($resolved, rtrim($resolvedRoot, '/\\') . DIRECTORY_SEPARATOR) ? $resolved : null;
    }

    /** @return array{width:int,height:int}|null */
    private function readShowcaseImageSize(string $url): ?array
    {
        $file = $this->resolveShowcaseFilePath($url);
        if ($file === null) {
            return null;
        }

        try {
            $dimensions = ImageService::getInstance()->getDimensions($file);
        } catch (\Throwable) {
            $dimensions = null;
        }

        $width = (int) ($dimensions['width'] ?? 0);
        $height = (int) ($dimensions['height'] ?? 0);

        return $width > 0 && $height > 0 ? ['width' => $width, 'height' => $height] : null;
    }

    /** WebP-Geschwisterdatei (`bild.jpg` → `bild.webp`), nur wenn sie im Upload-Verzeichnis existiert. */
    private function resolveShowcaseWebpUrl(string $url): ?string
    {
        $extension = strtolower((string) pathinfo($url, PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png'], true)) {
            return null;
        }

        $webpUrl = (string) preg_replace('/\.[A-Za-z0-9]+$/', '.webp', $url);

        return $webpUrl !== $url && $this->resolveShowcaseFilePath($webpUrl) !== null ? $webpUrl : null;
    }

    /** @return array<string, mixed> */
    private function readActiveThemeJson(): array
    {
        try {
            if (!class_exists(\CMS\ThemeManager::class)) {
                return [];
            }

            $file = rtrim(\CMS\ThemeManager::instance()->getThemePath(), '/\\') . '/theme.json';
            if (!is_file($file) || !is_readable($file)) {
                return [];
            }

            $decoded = json_decode((string) file_get_contents($file), true);

            return is_array($decoded) ? $decoded : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function renderTemplateText(string $template, array $variables): string
    {
        $template = str_replace(["\r\n", "\r"], "\n", $template);

        return strtr($template, $variables);
    }

    /** @return array<string, array{url:string,title:string}> */
    private function resolveLegalLinks(array $settings): array
    {
        return [
            'privacy' => $this->resolvePageLink((int) ($settings['privacy_page_id'] ?? 0), 'Datenschutzerklärung'),
            'terms' => $this->resolvePageLink((int) ($settings['terms_page_id'] ?? 0), 'Nutzungsbedingungen'),
            'imprint' => $this->resolvePageLink((int) ($settings['imprint_page_id'] ?? 0), 'Impressum'),
            // Audit 4.2.0 (AP-17.6): Die Barrierefreiheitserklärung fehlte auf Anmelde- und Registrierungsseiten.
            // Sie hat keine eigene Auswahl in den Anmeldeseiten-Einstellungen; maßgeblich ist die Zuordnung der Rechtstexte.
            'accessibility' => $this->resolvePageLink((int) (OptionStore::getInstance()->get('accessibility_page_id', '0') ?? 0), 'Barrierefreiheit'),
        ];
    }

    /** @return array{url:string,title:string} */
    private function resolvePageLink(int $pageId, string $fallbackTitle): array
    {
        if ($pageId <= 0) {
            return ['url' => '', 'title' => $fallbackTitle];
        }

        try {
            $page = $this->db->get_row(
                "SELECT slug, title FROM {$this->prefix}pages WHERE id = ? AND " . Content\Publication::sql() . ' LIMIT 1',
                [$pageId]
            );

            $slug = trim((string) ($page->slug ?? ''));
            if ($slug === '') {
                return ['url' => '', 'title' => $fallbackTitle];
            }

            $title = trim((string) ($page->title ?? ''));

            return [
                'url' => '/' . ltrim($slug, '/'),
                'title' => $title !== '' ? $title : $fallbackTitle,
            ];
        } catch (\Throwable $e) {
            return ['url' => '', 'title' => $fallbackTitle];
        }
    }

    /** @return array<int, true> */
    private function getPublishedPageIdMap(): array
    {
        $map = [];
        foreach ($this->getPageOptions() as $page) {
            $map[(int) ($page['id'] ?? 0)] = true;
        }

        unset($map[0]);

        return $map;
    }

    private function sanitizeExistingId(mixed $value, array $allowedIds): string
    {
        $id = (int) $value;

        return isset($allowedIds[$id]) ? (string) $id : '0';
    }

    private function upsertSetting(string $key, string $value): bool
    {
        $exists = (int) ($this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}settings WHERE option_name = ?",
            [$key]
        ) ?? 0);

        if ($exists > 0) {
            return $this->db->update('settings', ['option_value' => $value], ['option_name' => $key]);
        }

        $insertId = $this->db->insert('settings', ['option_name' => $key, 'option_value' => $value]);

        return is_int($insertId) && $insertId > 0;
    }

    private function sanitizeText(mixed $value, int $maxLength): string
    {
        $text = trim(\CMS\PlainText::stripTags((string) $value));
        if (function_exists('mb_substr')) {
            return (string) mb_substr($text, 0, $maxLength);
        }

        return substr($text, 0, $maxLength);
    }

    private function sanitizeTextarea(mixed $value, int $maxLength): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', \CMS\PlainText::stripTags((string) $value)) ?? '');
        if (function_exists('mb_substr')) {
            return (string) mb_substr($text, 0, $maxLength);
        }

        return substr($text, 0, $maxLength);
    }

    private function sanitizeMultilineText(mixed $value, int $maxLength): string
    {
        $text = (string) $value;
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $text) ?? '';
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        if (function_exists('mb_substr')) {
            return (string) mb_substr($text, 0, $maxLength);
        }

        return substr($text, 0, $maxLength);
    }

    private function sanitizeUrl(mixed $value): string
    {
        $url = trim((string) $value);
        if ($url === '') {
            return '';
        }

        if (preg_match('/^[A-Za-z]:[\\\\\/]/', $url) === 1 || preg_match('#^(?:javascript|data|vbscript):#i', $url) === 1) {
            return '';
        }

        if (str_starts_with($url, '//')) {
            return '';
        }

        if (str_starts_with($url, '/')) {
            return $url;
        }

        if (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            $relativePath = preg_replace('#^(?:\./)+#', '', str_replace('\\', '/', $url)) ?? '';
            $relativePath = ltrim($relativePath, '/');
            if ($relativePath === '' || str_contains($relativePath, '..')) {
                return '';
            }

            return '/' . $relativePath;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return '';
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        return in_array($scheme, ['http', 'https'], true) ? $url : '';
    }

    private function sanitizeEnum(string $value, array $allowedValues, string $fallback): string
    {
        return in_array($value, $allowedValues, true) ? $value : $fallback;
    }

    private function normalizeHtmlLang(string $locale): string
    {
        $normalizedLocale = strtolower(str_replace('_', '-', trim($locale)));
        if ($normalizedLocale === '') {
            return 'de';
        }

        return preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/i', $normalizedLocale) === 1
            ? $normalizedLocale
            : 'de';
    }

    private function normalizePageKey(string $page): string
    {
        $normalizedPage = trim(strtolower(str_replace('_', '-', $page)));

        return array_key_exists($normalizedPage, self::AUTH_CANONICAL_PATHS) ? $normalizedPage : 'login';
    }
}
