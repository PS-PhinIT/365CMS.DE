<?php
declare(strict_types=1);

/**
 * Meridian CMS Default Theme – Functions
 *
 * @package CMSDefault
 * @version 1.3.6
 */

if (!defined('ABSPATH')) {
    exit;
}

if (defined('MERIDIAN_THEME_FUNCTIONS_LOADED')) {
    return;
}

define('MERIDIAN_THEME_FUNCTIONS_LOADED', true);

define('MERIDIAN_THEME_VERSION', '1.3.6');
define('MERIDIAN_THEME_DIR',     THEME_PATH . 'cms-default/');
define('MERIDIAN_THEME_URL',     \CMS\ThemeManager::instance()->getThemeUrl());

/**
 * Liest eine Option aus `settings` – über den Core-Options-Cache (ab 3.4.12),
 * auf älteren Cores per Einzelabfrage.
 */
function meridian_option(string $name, ?string $default = null): ?string
{
    if (class_exists('\\CMS\\Services\\OptionStore')) {
        return \CMS\Services\OptionStore::getInstance()->get($name, $default);
    }

    try {
        $db = \CMS\Database::instance();
        $value = $db->get_var("SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name = ? LIMIT 1", [$name]);
    } catch (\Throwable) {
        return $default;
    }

    return $value !== null ? (string) $value : $default;
}

/**
 * @param list<string> $names
 * @return array<string, ?string>
 */
function meridian_options(array $names, ?string $default = null): array
{
    if (class_exists('\\CMS\\Services\\OptionStore')) {
        return \CMS\Services\OptionStore::getInstance()->getMany($names, $default);
    }

    $result = [];
    foreach ($names as $name) {
        $result[$name] = meridian_option($name, $default);
    }

    return $result;
}

/**
 * Meridian CMS Default Theme Bootstrap
 */
class MeridianCMSDefaultTheme
{
    private static ?self $instance = null;

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        // Head-Assets
        \CMS\Hooks::addAction('head', [$this, 'outputPreconnect'],       1);
        \CMS\Hooks::addAction('head', [$this, 'outputLocalFonts'],       5);
        \CMS\Hooks::addAction('head', [$this, 'enqueueStyles'],         10);
        \CMS\Hooks::addAction('head', [$this, 'outputMetaTags'],        15);
        \CMS\Hooks::addAction('head', [$this, 'outputCustomStyles'],    20);
        \CMS\Hooks::addAction('head', [$this, 'outputCustomHeaderCode'], 99);

        // Footer-Scripts
        \CMS\Hooks::addAction('before_footer', [$this, 'enqueueScripts'], 10);
        \CMS\Hooks::addAction('before_footer', [$this, 'outputCookieBanner'], 20);
        \CMS\Hooks::addFilter('cms_cookie_entries', [$this, 'addCookieEntries']);

        // Menüpositionen
        \CMS\Hooks::addFilter('register_menu_locations', [$this, 'registerMenuLocations']);

        // Standard-Menü beim ersten Start
        \CMS\Hooks::addAction('cms_init', [$this, 'seedDefaultMenus']);

        // 1.2.0 (THEME-02): Seitentitel der Übersichten /sitemap und /authors (Funktionen stehen weiter unten in der Datei).
        \CMS\Hooks::addFilter('page_title', static fn (mixed $title): mixed => function_exists('meridian_overview_page_title') && is_string($title) ? meridian_overview_page_title($title) : $title, 20);
    }

    // ─── Preconnect / Performance ───────────────────────────────────────────

    public function outputPreconnect(): void
    {
        if (!$this->shouldLoadExternalFonts()) {
            return;
        }

        echo '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n";
        echo '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n";
    }

    /**
     * Prüft ob Local Fonts (DSGVO) im CMS aktiviert sind
     */
    private ?bool $localFontsEnabled = null;

    private function isLocalFontsEnabled(): bool
    {
        // Wird pro Request mehrfach abgefragt (outputLocalFonts + shouldLoadExternalFonts).
        if ($this->localFontsEnabled !== null) {
            return $this->localFontsEnabled;
        }

        return $this->localFontsEnabled = (meridian_option('privacy_use_local_fonts', '0') === '1');
    }

    // ─── Local / Remote Fonts ───────────────────────────────────────────────

    /**
     * Google-Fonts-Stylesheet, wenn externe Schriften erlaubt sind. Lokale Schriften (Datenschutz → „Lokale Schriften“)
     * gibt der Core im Hook `head` aus (Bootstrap, Dateien des Font-Managers unter `uploads/fonts/<slug>.css`); bis 1.1.1
     * suchte das Theme zusätzlich eine `assets/css/local-fonts.css`, die keine Komponente erzeugt (REFS-26).
     */
    public function outputLocalFonts(): void
    {
        if (!$this->shouldLoadExternalFonts()) {
            return;
        }

        $fontUrl = $this->getGoogleFontsStylesheetUrl();
        if ($fontUrl !== '') {
            echo '<link href="' . htmlspecialchars($fontUrl, ENT_QUOTES, 'UTF-8') . '" rel="stylesheet">' . "\n";
        }
    }

    private function shouldLoadExternalFonts(): bool
    {
        if ($this->isLocalFontsEnabled()) {
            return false;
        }

        try {
            // Standard aus: externe Fonts übermitteln die Besucher-IP an Google (DSGVO).
            return (bool) \CMS\Services\ThemeCustomizer::instance()->get('typography', 'google_fonts', false);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function getGoogleFontsStylesheetUrl(): string
    {
        try {
            $customizer = \CMS\Services\ThemeCustomizer::instance();
            $fontBody = (string) $customizer->get('typography', 'font_family_body', 'dm-sans');
            $fontHeading = (string) $customizer->get('typography', 'font_family_heading', 'libre-baskerville');
        } catch (\Throwable $e) {
            $fontBody = 'dm-sans';
            $fontHeading = 'libre-baskerville';
        }

        $googleMap = [
            'dm-sans' => 'DM+Sans:ital,opsz,wght@0,9..40,300;0,9..40,400;0,9..40,500;0,9..40,600;1,9..40,400',
            'libre-baskerville' => 'Libre+Baskerville:ital,wght@0,400;0,700;1,400',
            'inter' => 'Inter:wght@400;500;600;700',
            'playfair-display' => 'Playfair+Display:ital,wght@0,400;0,700;1,400',
            'merriweather' => 'Merriweather:ital,wght@0,400;0,700;1,400',
        ];

        $families = [];

        if (isset($googleMap[$fontBody])) {
            $families[] = $googleMap[$fontBody];
        }

        if ($fontHeading !== $fontBody && isset($googleMap[$fontHeading])) {
            $families[] = $googleMap[$fontHeading];
        }

        if (!in_array('DM+Mono:wght@400;500', $families, true)) {
            $families[] = 'DM+Mono:wght@400;500';
        }

        if ($families === []) {
            return '';
        }

        return 'https://fonts.googleapis.com/css2?family=' . implode('&family=', $families) . '&display=swap';
    }

    /** @return array{font_body:string,font_heading:string,font_size_base:?int,font_line_height:?float} */
    private function getLocalFontRuntimeSettings(): array
    {
        try {
            $db = \CMS\Database::instance();
            $rows = $db->get_results(
                "SELECT option_name, option_value FROM {$db->getPrefix()}settings WHERE option_name IN ('font_body', 'font_heading', 'font_size_base', 'font_line_height')"
            ) ?: [];
        } catch (\Throwable $e) {
            return [
                'font_body' => '',
                'font_heading' => '',
                'font_size_base' => null,
                'font_line_height' => null,
            ];
        }

        $settings = [
            'font_body' => '',
            'font_heading' => '',
            'font_size_base' => null,
            'font_line_height' => null,
        ];

        foreach ($rows as $row) {
            $name = (string) ($row->option_name ?? '');
            $value = trim((string) ($row->option_value ?? ''));

            if ($name === 'font_body' || $name === 'font_heading') {
                $settings[$name] = $this->sanitizeFontKey($value);
                continue;
            }

            if ($name === 'font_size_base' && $value !== '' && is_numeric($value)) {
                $settings[$name] = max(10, min(72, (int) round((float) $value)));
                continue;
            }

            if ($name === 'font_line_height' && $value !== '' && is_numeric(str_replace(',', '.', $value))) {
                $settings[$name] = max(1.0, min(3.0, (float) str_replace(',', '.', $value)));
            }
        }

        return $settings;
    }

    private function resolveConfiguredFontStack(string $fontKey, string $fallback): string
    {
        $fontKey = $this->sanitizeFontKey($fontKey);
        if ($fontKey === '') {
            return $fallback;
        }

        $customStack = $this->getStoredFontStack($fontKey);
        if ($customStack !== '') {
            return $customStack;
        }

        return match ($fontKey) {
            'system-ui' => 'system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif',
            'arial' => 'Arial, "Helvetica Neue", Helvetica, sans-serif',
            'georgia' => 'Georgia, "Times New Roman", Times, serif',
            'times-new-roman' => '"Times New Roman", Times, serif',
            'courier-new' => '"Courier New", Courier, monospace',
            'verdana' => 'Verdana, Geneva, sans-serif',
            'trebuchet-ms' => '"Trebuchet MS", "Lucida Grande", sans-serif',
            'inter' => '"Inter", system-ui, sans-serif',
            'dm-sans' => '"DM Sans", system-ui, sans-serif',
            'libre-baskerville' => '"Libre Baskerville", Georgia, serif',
            'playfair-display' => '"Playfair Display", Georgia, serif',
            'merriweather' => '"Merriweather", Georgia, serif',
            default => $fallback,
        };
    }

    private function getStoredFontStack(string $fontKey): string
    {
        try {
            $value = meridian_option('font_stack_' . $fontKey, '');
        } catch (\Throwable $e) {
            return '';
        }

        // THEME-17: Schriftstapel gehen ungefiltert in den <style>-Block; nur Zeichen eines Schriftstapels zulassen.
        return meridian_css_font_stack((string) $value);
    }

    private function sanitizeFontKey(string $fontKey): string
    {
        return preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($fontKey))) ?? '';
    }

    // ─── Stylesheets ────────────────────────────────────────────────────────

    public function enqueueStyles(): void
    {
        $themeUrl = MERIDIAN_THEME_URL;
        $version  = MERIDIAN_THEME_VERSION;
        $href = $themeUrl . '/style.css?v=' . $version;
        if (class_exists('\\CMS\\Services\\AssetOptimizerService')) {
            $href = \CMS\Services\AssetOptimizerService::instance()->getAssetUrl(
                MERIDIAN_THEME_DIR . 'style.css',
                $themeUrl . '/style.css',
                'css',
                $version
            );
        }

        echo '<link rel="stylesheet" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . "\n";
    }

    // ─── Meta Tags ──────────────────────────────────────────────────────────

    public function outputMetaTags(): void
    {
        // Vollständige SEO-Ausgabe des Cores: Beschreibung, Robots, Canonical, Open Graph,
        // Twitter Cards und JSON-LD inkl. Redaktions-Overrides aus dem SEO-Panel.
        $headTags = '';
        try {
            $seo = \CMS\Services\SEOService::getInstance();
            $headTags = method_exists($seo, 'renderCurrentHeadTags') ? $seo->renderCurrentHeadTags() : '';
            if ($headTags === '') {
                $metaDesc = trim($seo->getMetaDescription());
                if ($metaDesc !== '') {
                    $headTags = '<meta name="description" content="' . htmlspecialchars($metaDesc, ENT_QUOTES, 'UTF-8') . '">' . "\n";
                }
            }
        } catch (\Throwable $e) {
            $headTags = '';
        }

        echo $headTags;
        // Audit 4.3.6 (THEME-25): hreflang, og:locale und rel prev/next der Archive (vorbereitet in header.php).
        echo meridian_archive_head_tags();
        // Audit 4.3.6 (THEME-29): Browserleiste in der Seitenfarbe aus dem Customizer; das Theme hat nur ein helles Farbschema.
        echo '<meta name="color-scheme" content="light">' . "\n";
        echo '<meta name="theme-color" content="' . htmlspecialchars($this->themeColor(), ENT_QUOTES, 'UTF-8') . '">' . "\n";
        $feedSettings = \CMS\Services\SettingsService::getInstance()->getGroup('feeds');
        if (!array_key_exists('enabled', $feedSettings) || filter_var($feedSettings['enabled'], FILTER_VALIDATE_BOOLEAN)) {
            $feedName = (defined('SITE_NAME') ? SITE_NAME : '365CMS') . ' – Feed';
            $feedBaseUrl = rtrim((string) SITE_URL, '/') . '/feed';
            echo '<link rel="alternate" type="application/rss+xml" title="' . htmlspecialchars($feedName, ENT_QUOTES, 'UTF-8') . '" href="' . htmlspecialchars($feedBaseUrl, ENT_QUOTES, 'UTF-8') . '">' . "\n";
            $languageFeedsEnabled = !array_key_exists('language_feeds', $feedSettings)
                || filter_var($feedSettings['language_feeds'], FILTER_VALIDATE_BOOLEAN);
            if ($languageFeedsEnabled) {
                foreach (\CMS\Services\ContentLocalizationService::getInstance()->getContentLocales() as $feedLocale) {
                    $localizedFeedUrl = $feedBaseUrl . '?' . http_build_query(['lang' => $feedLocale], '', '&', PHP_QUERY_RFC3986);
                    $localizedFeedName = $feedName . ' (' . strtoupper($feedLocale) . ')';
                    echo '<link rel="alternate" type="application/rss+xml" hreflang="' . htmlspecialchars($feedLocale, ENT_QUOTES, 'UTF-8') . '" title="' . htmlspecialchars($localizedFeedName, ENT_QUOTES, 'UTF-8') . '" href="' . htmlspecialchars($localizedFeedUrl, ENT_QUOTES, 'UTF-8') . '">' . "\n";
                }
            }
        }
    }

    /**
     * Farbe für `<meta name="theme-color">`: Seitenhintergrund aus dem Customizer, sonst der Standard des Themes.
     */
    private function themeColor(): string
    {
        try {
            $ground = trim((string) \CMS\Services\ThemeCustomizer::instance()->get('colors', 'ground_color', '#f7f6f2'));
        } catch (\Throwable) {
            $ground = '';
        }

        return preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $ground) === 1 ? strtolower($ground) : '#f7f6f2';
    }

    // ─── Custom CSS aus Customizer ───────────────────────────────────────────

    public function outputCustomStyles(): void
    {
        try {
            $c = \CMS\Services\ThemeCustomizer::instance();

            // ── Farben ────────────────────────────────────────────────────────
            $accent       = (string)$c->get('colors', 'accent_color',        '#c0862a');
            $accentDark   = (string)$c->get('colors', 'accent_dark_color',   '#a06b18');
            $ink          = (string)$c->get('colors', 'ink_color',           '#1a1a18');
            $inkSoft      = (string)$c->get('colors', 'ink_soft_color',      '#3d3d3a');
            $inkMuted     = (string)$c->get('colors', 'ink_muted_color',     '#7a7a74');
            $ground       = (string)$c->get('colors', 'ground_color',        '#f7f6f2');
            $surface      = (string)$c->get('colors', 'surface_color',       '#ffffff');
            $surfaceTint  = (string)$c->get('colors', 'surface_tint_color',  '#f2f1ec');
            $rule         = (string)$c->get('colors', 'rule_color',          '#e2e0d8');
            $ruleHeavy    = (string)$c->get('colors', 'rule_heavy_color',    '#c8c6bc');
            $inputBorder  = (string)$c->get('colors', 'input_border_color',  '#8a887f');
            $headerBg     = (string)$c->get('colors', 'header_bg_color',     '#ffffff');
            $stripe       = (string)$c->get('colors', 'header_stripe_color', '#1a1a18');
            $linkColor    = (string)$c->get('colors', 'link_color',          $accent);
            $linkHover    = (string)$c->get('colors', 'link_hover_color',    $accentDark);
            $catBarBg     = (string)$c->get('colors', 'category_bar_bg',     '#f2f1ec');
            $catBarText   = (string)$c->get('colors', 'category_bar_text',   '#3d3d3a');

            // ── Footer ────────────────────────────────────────────────────────
            $footerBg     = (string)$c->get('footer', 'footer_bg_color',     '#1a1a18');
            $footerText   = (string)$c->get('footer', 'footer_text_color',   '#9a9a94');
            $footerAccent = (string)$c->get('footer', 'footer_accent_color', '#c0862a');

            // ── Layout ────────────────────────────────────────────────────────
            $maxWidth     = max(600, (int)$c->get('layout', 'max_width',       1140));
            $colWidth     = max(300, (int)$c->get('layout', 'post_col_width',   680));
            $borderRadius = max(0,   (int)$c->get('layout', 'border_radius',     3));
            $cardGap      = max(4,   (int)$c->get('layout', 'card_gap',          24));
            $stickyHeader = (string)$c->get('layout', 'sticky_header', '1') !== '0';

            // ── Typografie ────────────────────────────────────────────────────
            $baseFontSz    = max(10, (int)$c->get('typography', 'font_size_base',      15));
            $lineHeight    = (float)str_replace(',', '.', (string)$c->get('typography', 'line_height', '1.6'));
            if ($lineHeight < 1.0 || $lineHeight > 3.0) { $lineHeight = 1.6; }
            $headingWeight = (int)$c->get('typography', 'heading_weight', 700);
            if (!in_array($headingWeight, [600, 700, 800, 900])) { $headingWeight = 700; }
            $fontBody      = (string)$c->get('typography', 'font_family_body',    'dm-sans');
            $fontHeading   = (string)$c->get('typography', 'font_family_heading', 'libre-baskerville');
            $lsHeadings    = meridian_css_length((string)$c->get('typography', 'letter_spacing_headings', '0'), '0');
            $h1Size        = max(18, (int)$c->get('typography', 'h1_size', 38));
            $h2Size        = max(14, (int)$c->get('typography', 'h2_size', 28));
            $h3Size        = max(12, (int)$c->get('typography', 'h3_size', 22));

            if ($this->isLocalFontsEnabled()) {
                $fontRuntimeSettings = $this->getLocalFontRuntimeSettings();

                if ($fontRuntimeSettings['font_body'] !== '') {
                    $fontBody = $fontRuntimeSettings['font_body'];
                }

                if ($fontRuntimeSettings['font_heading'] !== '') {
                    $fontHeading = $fontRuntimeSettings['font_heading'];
                }

                if ($fontRuntimeSettings['font_size_base'] !== null) {
                    $baseFontSz = $fontRuntimeSettings['font_size_base'];
                }

                if ($fontRuntimeSettings['font_line_height'] !== null) {
                    $lineHeight = $fontRuntimeSettings['font_line_height'];
                }
            }

            // ── Navigation ────────────────────────────────────────────────────
            $navFontSize   = max(11, (int)$c->get('navigation', 'nav_font_size',     14));
            $navUppercase  = (string)$c->get('navigation', 'nav_uppercase', '0') !== '0';
            $navLetterSp   = meridian_css_length((string)$c->get('navigation', 'nav_letter_spacing', '0'), '0');

            // ── Header-Streifen ───────────────────────────────────────────────
            $stripeEnabled = (string)$c->get('header', 'header_stripe_enabled', '1') !== '0';

            // ── Erweitert ─────────────────────────────────────────────────────
            $customCss     = (string)$c->get('advanced', 'custom_css', '');

            // ── Schrift-Familien-Mapping ──────────────────────────────────────
            $fontBodyCss = $this->resolveConfiguredFontStack($fontBody, '"DM Sans", system-ui, sans-serif');
            $fontHeadingCss = $this->resolveConfiguredFontStack($fontHeading, '"Libre Baskerville", Georgia, serif');

            $esc = fn(string $v) => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

            echo '<style id="meridian-custom-vars" ' . \CMS\Security::instance()->nonceAttr() . '>' . "\n";

            // ── CSS Custom Properties (:root) ─────────────────────────────────
            // Abgeleitete Farben berechnen (leere DB-Werte auf Style.css-Defaults zurückfallen)
            // THEME-17: nur Hex-Farben (#rgb, #rgba, #rrggbb, #rrggbbaa); Leeres und Ungültiges fällt auf die style.css-Vorgabe
            // zurück. htmlspecialchars() schützte im CSS-Kontext nicht vor `;}`.
            $accent      = meridian_css_color($accent, '#c0862a');
            $accentDark  = meridian_css_color($accentDark, '#a06b18');
            $ink         = meridian_css_color($ink, '#1a1a18');
            $inkSoft     = meridian_css_color($inkSoft, '#3d3d3a');
            $inkMuted    = meridian_css_color($inkMuted, '#7a7a74');
            $ground      = meridian_css_color($ground, '#f7f6f2');
            $surface     = meridian_css_color($surface, '#ffffff');
            $surfaceTint = meridian_css_color($surfaceTint, '#f2f1ec');
            $rule        = meridian_css_color($rule, '#e2e0d8');
            $ruleHeavy   = meridian_css_color($ruleHeavy, '#c8c6bc');
            $inputBorder = meridian_css_color($inputBorder, '#8a887f');
            $headerBg    = meridian_css_color($headerBg, '#ffffff');
            $stripe      = meridian_css_color($stripe, '#1a1a18');
            $linkColor   = meridian_css_color($linkColor, $accent);
            $linkHover   = meridian_css_color($linkHover, $accentDark);
            $catBarBg    = meridian_css_color($catBarBg, '#f2f1ec');
            $catBarText  = meridian_css_color($catBarText, '#3d3d3a');
            $footerBg    = meridian_css_color($footerBg, '#1a1a18');
            $footerText  = meridian_css_color($footerText, '#9a9a94');
            $footerAccent = meridian_css_color($footerAccent, '#c0862a');
            // Barrierefreiheit: Sekundärtexte (Datum, Lesezeit, Meta) und Akzent-Links müssen auf
            // Grund- und Kartenfläche WCAG AA (4,5:1) erreichen. Die Voreinstellungen lagen bei
            // 4,0:1 (ink-muted), 2,0:1 (ink-ghost) und 3,1:1 (accent als Textfarbe).
            $textBackgrounds = [$ground, $surface, $surfaceTint];
            $inkMuted = $this->ensureReadableTextColor($inkMuted, $textBackgrounds);
            $inkGhost = $this->ensureReadableTextColor($this->lightenHex($inkMuted, 0.12), $textBackgrounds);
            $accentText = $this->ensureReadableTextColor($accent, $textBackgrounds);
            $linkColor = $this->ensureReadableTextColor($linkColor, $textBackgrounds);
            $linkHover = $this->ensureReadableTextColor($linkHover, $textBackgrounds);
            // Audit 4.3.6 (THEME-08): Eingabefelder erkennt man nur an ihrem Rahmen. Er braucht gegen Feld und Umgebung
            // mindestens 3:1 (WCAG 1.4.11): Fläche, Seitengrund und getönte Fläche (Kommentarformular, Suchkopf der Suchseite);
            // zu helle Customizer-Werte werden abgedunkelt.
            $inputBorder = $this->ensureReadableTextColor($inputBorder, [$surface, $ground, $surfaceTint], 3.0);

            echo ':root {' . "\n";
            echo '  --accent:           ' . $esc($accent)       . ";\n";
            echo '  --accent-dark:      ' . $esc($accentDark)   . ";\n";
            echo '  --accent-text:      ' . $esc($accentText)   . ";\n";
            echo '  --accent-light:     ' . $this->hexToRgba($accent, 0.08) . ";\n";
            echo '  --accent-mid:       ' . $this->hexToRgba($accent, 0.15) . ";\n";
            echo '  --ink:              ' . $esc($ink)          . ";\n";
            echo '  --ink-soft:         ' . $esc($inkSoft)      . ";\n";
            echo '  --ink-muted:        ' . $esc($inkMuted)     . ";\n";
            echo '  --ink-ghost:        ' . $esc($inkGhost)     . ";\n";
            echo '  --ground:           ' . $esc($ground)       . ";\n";
            echo '  --surface:          ' . $esc($surface)      . ";\n";
            echo '  --surface-tint:     ' . $esc($surfaceTint)  . ";\n";
            echo '  --rule:             ' . $esc($rule)         . ";\n";
            echo '  --rule-heavy:       ' . $esc($ruleHeavy)    . ";\n";
            echo '  --input-border:     ' . $esc($inputBorder)  . ";\n";
            echo '  --tag-bg:           ' . $esc($surfaceTint)  . ";\n";
            echo '  --tag-color:        ' . $esc($inkMuted)     . ";\n";
            echo '  --max:              ' . $maxWidth           . "px;\n";
            echo '  --col:              ' . $colWidth           . "px;\n";
            echo '  --r:                ' . $borderRadius       . "px;\n";
            echo '  --font-sans:        ' . $fontBodyCss        . ";\n";
            echo '  --font-serif:       ' . $fontHeadingCss     . ";\n";
            echo '  --card-gap:         ' . $cardGap            . "px;\n";
            echo '}' . "\n";

            // ── Basis-Elemente ────────────────────────────────────────────────
            echo 'body { font-size:' . $baseFontSz . 'px; line-height:' . $lineHeight . '; background:' . $esc($ground) . '; color:' . $esc($ink) . "; }\n";
            echo 'h1,h2,h3,h4,h5,h6 { font-weight:' . $headingWeight . '; letter-spacing:' . $esc($lsHeadings) . "; }\n";
            echo 'h1 { font-size:' . $h1Size . "px; }\n";
            echo 'h2 { font-size:' . $h2Size . "px; }\n";
            echo 'h3 { font-size:' . $h3Size . "px; }\n";
            // Post-Body-Links separat, damit globaler a:hover nicht Menü/Buttons betrifft
            echo '.post-body a, .article-content a { color:' . $esc($linkColor) . "; }\n";
            echo '.post-body a:hover, .article-content a:hover { color:' . $esc($linkHover) . "; }\n";

            // ── Header ────────────────────────────────────────────────────────
            echo '.site-header { background:' . $esc($headerBg) . "; }\n";
            echo '.site-header::before { height:' . ($stripeEnabled ? '3px' : '0') . '; background:' . $esc($stripe) . "; }\n";
            if (!$stickyHeader) {
                echo ".site-header { position:static !important; top:auto !important; }\n";
            }

            // ── Navigation ────────────────────────────────────────────────────
            $navTransform = $navUppercase ? 'uppercase' : 'none';
            echo '.main-nav a, .nav-link { font-size:' . $navFontSize . 'px; text-transform:' . $navTransform . '; letter-spacing:' . $esc($navLetterSp) . "; }\n";
            echo '.category-bar { background:' . $esc($catBarBg) . "; }\n";
            echo '.category-bar a, .category-bar .cat-label { color:' . $esc($catBarText) . "; }\n";
            echo '.category-bar a:hover, .category-bar a.active { color:' . $esc($accentText) . "; }\n";

            // ── Karten & Grid ─────────────────────────────────────────────────
            echo '.card-grid, .articles-grid, .dashboard-grid { gap:' . $cardGap . "px; }\n";
            echo '.article-row + .article-row { margin-top:' . $cardGap . "px; }\n";

            // ── Footer ────────────────────────────────────────────────────────
            echo '.site-footer { background:' . $esc($footerBg) . '; color:' . $esc($footerText) . "; }\n";
            echo '.site-footer a { color:' . $esc($footerText) . "; }\n";
            echo '.site-footer a:hover, .ft-col a:hover { color:' . $esc($footerAccent) . " !important; }\n";
            echo '.ft-col h4, .ft-col h2, .ft-col-title, .footer-col-title { color:' . $esc($footerAccent) . "; }\n";
            echo '.ft-copyright { color:' . $esc($footerText) . "; opacity:.7; }\n";

            // ── Custom CSS ────────────────────────────────────────────────────
            if ($customCss && trim($customCss) !== '') {
                echo "\n/* ── Custom CSS (Theme Customizer) ── */\n" . $customCss . "\n";
            }

            echo '</style>' . "\n";

        } catch (\Throwable $e) {
            error_log('meridian outputCustomStyles error: ' . $e->getMessage());
        }
    }

    /**
     * Hilfsfunktion: HEX zu rgba()
     */
    private function hexToRgba(string $hex, float $alpha): string
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));
        return 'rgba(' . $r . ',' . $g . ',' . $b . ',' . $alpha . ')';
    }

    /**
     * Hilfsfunktion: Farbe in Richtung Weiß aufhellen (für --ink-ghost Ableitung)
     * $factor 0 = unverändert · 1 = weiß
     */
    private function lightenHex(string $hex, float $factor): string
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        $r = (int)round(hexdec(substr($hex, 0, 2)) + (255 - hexdec(substr($hex, 0, 2))) * $factor);
        $g = (int)round(hexdec(substr($hex, 2, 2)) + (255 - hexdec(substr($hex, 2, 2))) * $factor);
        $b = (int)round(hexdec(substr($hex, 4, 2)) + (255 - hexdec(substr($hex, 4, 2))) * $factor);
        return sprintf('#%02x%02x%02x', min(255, $r), min(255, $g), min(255, $b));
    }

    /**
     * WCAG-Kontrastverhältnis zweier Hex-Farben (1–21).
     */
    private function contrastRatio(string $foreground, string $background): float
    {
        $luminance = static function (string $hex): float {
            $hex = ltrim($hex, '#');
            if (strlen($hex) === 3) {
                $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
            }
            if (preg_match('/^[0-9a-f]{6}$/i', $hex) !== 1) {
                return 0.0;
            }
            $channels = [];
            foreach ([0, 2, 4] as $offset) {
                $c = hexdec(substr($hex, $offset, 2)) / 255;
                $channels[] = $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            }
            return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
        };

        $a = $luminance($foreground);
        $b = $luminance($background);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    /**
     * Dunkelt eine Textfarbe schrittweise ab, bis sie auf allen Hintergründen WCAG AA (4,5:1)
     * erreicht. Bereits ausreichende (auch individuell gewählte) Farben bleiben unverändert.
     *
     * @param list<string> $backgrounds
     */
    private function ensureReadableTextColor(string $color, array $backgrounds, float $minimum = 4.5): string
    {
        $hex = ltrim($color, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        if (preg_match('/^[0-9a-f]{6}$/i', $hex) !== 1) {
            return $color;
        }

        $rgb = [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
        for ($step = 0; $step < 40; $step++) {
            $candidate = sprintf('#%02x%02x%02x', ...$rgb);
            $readable = true;
            foreach ($backgrounds as $background) {
                if ($this->contrastRatio($candidate, $background) < $minimum) {
                    $readable = false;
                    break;
                }
            }
            if ($readable) {
                return $step === 0 ? $color : $candidate;
            }
            $rgb = array_map(static fn(int|float $c): int => max(0, (int) floor($c * 0.94)), $rgb);
        }

        return sprintf('#%02x%02x%02x', ...$rgb);
    }

    // ─── Custom Header Code (SEO / Tracking) ─────────────────────────────────

    public function outputCustomHeaderCode(): void
    {
        try {
            $code = \CMS\Services\SEOService::getInstance()->getCustomHeaderCode();
            if (!empty($code)) {
                echo "\n<!-- Custom Header Code -->\n" . $code . "\n<!-- /Custom Header Code -->\n";
            }
        } catch (\Throwable $e) {
            // SEO Service nicht verfügbar
        }
        // Customizer: eigener Head-Code (Tracking, Analytics etc.)
        try {
            $customHeadCode = \CMS\Services\ThemeCustomizer::instance()->get('advanced', 'custom_head_code', '');
            if (!empty(trim($customHeadCode))) {
                echo "\n<!-- Theme Custom Head Code -->\n" . $customHeadCode . "\n<!-- /Theme Custom Head Code -->\n";
            }
        } catch (\Throwable $e) {}
    }

    // ─── JavaScript ──────────────────────────────────────────────────────────

    public function enqueueScripts(): void
    {
        $themeUrl = MERIDIAN_THEME_URL;
        $version  = MERIDIAN_THEME_VERSION;
        $src = $themeUrl . '/js/theme.js?v=' . $version;
        if (class_exists('\\CMS\\Services\\AssetOptimizerService')) {
            $src = \CMS\Services\AssetOptimizerService::instance()->getAssetUrl(
                MERIDIAN_THEME_DIR . 'js/theme.js',
                $themeUrl . '/js/theme.js',
                'js',
                $version
            );
        }

        echo '<script src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" defer></script>' . "\n";
        // Footer-Code aus Customizer
        try {
            $footerCode = \CMS\Services\ThemeCustomizer::instance()->get('advanced', 'custom_footer_code', '');
            if (!empty(trim($footerCode))) {
                echo "\n<!-- Theme Custom Footer Code -->\n" . $footerCode . "\n<!-- /Theme Custom Footer Code -->\n";
            }
        } catch (\Throwable $e) {}
    }

    // ─── Cookie Banner ────────────────────────────────────────────────────────

    /** Zeigt das Theme seinen eigenen einfachen Banner? Der des Cores (Kategorien, Widerruf) geht vor. */
    private function hasOwnCookieBanner(): bool
    {
        if (class_exists('\\CMS\\Services\\CookieConsentService')
            && \CMS\Services\CookieConsentService::getInstance()->isManagedExternally()) {
            return false;
        }

        return meridian_option('cookie_consent_enabled', '0') === '1';
    }

    /** Nennt den Speichereintrag des eigenen Banners auf der Seite „Cookies und Dienste“. */
    public function addCookieEntries(mixed $entries): mixed
    {
        if (is_array($entries) && $this->hasOwnCookieBanner()) {
            $entries[] = [
                'name' => 'cms_cookie_consent', 'purpose' => meridian_t('cookie.core.choice.purpose'), 'provider' => meridian_t('cookie.page.own_provider'),
                'duration' => meridian_t('cookie.core.local.duration'), 'required' => true, 'storage' => 'local',
            ];
        }

        return $entries;
    }

    public function outputCookieBanner(): void
    {
        try {
            if (!$this->hasOwnCookieBanner()) {
                return;
            }

            $keys = ['cookie_banner_text', 'cookie_accept_text', 'cookie_essential_text', 'cookie_policy_url'];
            // Gemeinsamer Options-Cache statt Einzelabfragen (vorher N+1 pro Seitenaufruf).
            $s = array_map('strval', meridian_options($keys, ''));
            // Audit 4.3.6 (THEME-12): Vorgaben in der Seitensprache; eingegebene Texte bleiben unverändert.
            $text    = htmlspecialchars($s['cookie_banner_text']    ?: meridian_t('theme.cookie.text'),      ENT_QUOTES, 'UTF-8');
            $accept  = htmlspecialchars($s['cookie_accept_text']    ?: meridian_t('theme.cookie.accept'),    ENT_QUOTES, 'UTF-8');
            $essential = htmlspecialchars($s['cookie_essential_text'] ?: meridian_t('theme.cookie.essential'), ENT_QUOTES, 'UTF-8');
            $ariaLabel = htmlspecialchars(meridian_t('theme.cookie.aria'), ENT_QUOTES, 'UTF-8');
            $more    = htmlspecialchars(meridian_t('theme.cookie.more'), ENT_QUOTES, 'UTF-8');
            $policyUrl = trim($s['cookie_policy_url']);
            $policy  = htmlspecialchars(preg_match('#^(https?://|/(?!/))#i', $policyUrl) === 1 ? $policyUrl : '#', ENT_QUOTES, 'UTF-8');
        } catch (\Throwable $e) {
            return;
        }

        $nonceAttr = \CMS\Security::instance()->nonceAttr();

        echo <<<HTML
<div id="cms-cookie-bar" role="region" aria-label="{$ariaLabel}" hidden style="position:fixed;bottom:0;left:0;width:100%;background:var(--ink);color:rgba(255,255,255,.7);padding:.9rem 1.5rem;z-index:9999;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;box-shadow:0 -2px 10px rgba(0,0,0,.2);">
    <p style="margin:0;font-size:.82rem;line-height:1.6;">{$text} <a href="{$policy}" style="color:var(--accent);text-decoration:underline;">{$more}</a></p>
    <div style="display:flex;gap:.6rem;flex-shrink:0;">
        <button type="button" data-cms-cookie-choice="essential" style="padding:.35rem .85rem;background:rgba(255,255,255,.1);border:1px solid rgba(255,255,255,.2);border-radius:3px;color:rgba(255,255,255,.85);font-size:.78rem;cursor:pointer;">{$essential}</button>
        <button type="button" data-cms-cookie-choice="all" style="padding:.35rem .85rem;background:var(--accent-dark, #a06b18);border:1px solid var(--accent-dark, #a06b18);border-radius:3px;color:#fff;font-size:.78rem;font-weight:600;cursor:pointer;">{$accept}</button>
    </div>
</div>
<script {$nonceAttr}>
(function(){
    var b = document.getElementById('cms-cookie-bar');
    if (!b) { return; }
    var stored = null;
    try { stored = window.localStorage.getItem('cms_cookie_consent'); } catch (e) { stored = null; }
    // Audit 4.3.6 (THEME-12): ohne JavaScript bleibt der Banner (hidden) unsichtbar; eingeblendet wird er nur ohne gespeicherte Wahl.
    if (!stored) { b.hidden = false; b.style.display = 'flex'; }
    function choose(value){ try { window.localStorage.setItem('cms_cookie_consent', value); } catch (e) {} b.hidden = true; b.style.display = 'none'; }
    window.cmsAcceptCookies  = function(){ choose('all'); };
    window.cmsDeclineCookies = function(){ choose('essential'); };
    b.querySelectorAll('[data-cms-cookie-choice]').forEach(function(button){
        button.addEventListener('click', function(){ choose(button.getAttribute('data-cms-cookie-choice') === 'all' ? 'all' : 'essential'); });
    });
})();
</script>
HTML;
    }

    // ─── Menüs ────────────────────────────────────────────────────────────────

    public function registerMenuLocations(array $locations): array
    {
        $locations[] = ['slug' => 'primary', 'label' => 'Hauptmenü (Header)'];
        $locations[] = ['slug' => 'secondary', 'label' => 'Sekundäres Menü (unter Header)'];
        $locations[] = ['slug' => 'mobile',  'label' => 'Mobiles Menü'];
        $locations[] = ['slug' => 'footer',  'label' => 'Footer-Navigation (allgemein)'];
        $locations[] = ['slug' => 'footer_topics', 'label' => 'Footer – Spalte Rubriken'];
        $locations[] = ['slug' => 'footer_resources', 'label' => 'Footer – Spalte Ressourcen'];
        $locations[] = ['slug' => 'footer_about', 'label' => 'Footer – Spalte Über'];
        $locations[] = ['slug' => 'footer_legal', 'label' => 'Footer – Legal-Leiste unten'];
        return $locations;
    }

    public function seedDefaultMenus(): void
    {
        $themeManager = \CMS\ThemeManager::instance();

        // Audit 4.3.6 (THEME-11, REFS-20, CORE-04/F8-6): Standardmenüs neuer Installationen. `locale_prefix` lässt das Ziel auf
        // /en-Seiten mit Sprachpräfix ausgeben (optionale Seiten in ihrer Sprachfassung, sonst die deutsche Seite), `label_key`
        // den Text in der Seitensprache (meridian_menu_item_localize()). Beide Merkmale kennt nur dieser Seed; im Menü-Editor
        // gespeicherte Menüs bleiben unverändert. Kein Eintrag „Anmelden“ (header.php gibt Anmelden/Registrieren bzw. Mein
        // Bereich/Abmelden selbst aus). Optionale Seiten (/about, /impressum, /datenschutz) verlinkt footer.php nur, wenn sie
        // veröffentlicht sind. Kein allgemeines Menü `footer` mehr: Die Spalte „Rubriken“ zeigt ohne eigenes Menü die Kategorien.
        $seed = static fn (string $label, string $url, string $labelKey): array => [
            'label' => $label, 'url' => $url, 'target' => '_self', 'locale_prefix' => true, 'label_key' => $labelKey,
        ];
        $defaults = [
            'primary' => [
                $seed('Startseite', '/', 'theme.nav.home'),
                $seed('Blog', '/blog', 'theme.nav.blog'),
            ],
            'mobile'  => [
                $seed('Startseite', '/', 'theme.nav.home'),
                $seed('Blog', '/blog', 'theme.nav.blog'),
            ],
            'footer_resources' => [
                $seed('Script-Bibliothek', '/blog', 'theme.footer.script_library'),
                $seed('Tutorials', '/blog', 'theme.footer.tutorials'),
                $seed('Suche', '/search', 'theme.footer.search'),
                ['label' => 'Newsletter', 'url' => '/newsletter', 'target' => '_self', 'locale_prefix' => true, 'label_key' => 'theme.footer.newsletter'],
            ],
            'footer_about' => [
                $seed('Über uns', '/about', 'theme.footer.about_us'),
                $seed('Kontakt', '/contact', 'theme.footer.contact'),
                $seed('Impressum', '/impressum', 'theme.footer.imprint'),
                $seed('Datenschutz', '/datenschutz', 'theme.footer.privacy'),
            ],
            'footer_legal' => [
                $seed('Impressum', '/impressum', 'theme.footer.imprint'),
                $seed('Datenschutz', '/datenschutz', 'theme.footer.privacy'),
            ],
        ];

        foreach ($defaults as $location => $items) {
            if (empty($themeManager->getMenu($location))) {
                $themeManager->saveMenu($location, $items);
            }
        }
    }
}

// Theme initialisieren
MeridianCMSDefaultTheme::instance();

/**
 * Globaler Wrapper – direkt in header.php o.ä. Templates aufrufbar.
 * Gibt den <style>-Block mit allen CSS-Variablen aus dem Customizer aus.
 */
if (!function_exists('meridian_output_custom_styles')) {
    function meridian_output_custom_styles(): void
    {
        MeridianCMSDefaultTheme::instance()->outputCustomStyles();
    }
}

/**
 * Globaler Wrapper für Preconnect + Fonts.
 * Berücksichtigt automatisch lokale Schriften (DSGVO) und Customizer-Einstellungen.
 */
if (!function_exists('meridian_output_fonts')) {
    function meridian_output_fonts(): void
    {
        MeridianCMSDefaultTheme::instance()->outputPreconnect();
        MeridianCMSDefaultTheme::instance()->outputLocalFonts();
    }
}

if (!function_exists('meridian_safe_public_url')) {
    /**
     * Normalisiert öffentliche Theme-URLs defensiv auf site-lokale oder valide absolute Ziele.
     */
    function meridian_safe_public_url(?string $value, ?string $siteUrl = null): string
    {
        $normalizedUrl = trim(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($normalizedUrl === '' || str_starts_with($normalizedUrl, 'data:') || str_contains($normalizedUrl, "\0")) {
            return '';
        }

        $siteBase = rtrim((string) ($siteUrl ?? (defined('SITE_URL') ? SITE_URL : '')), '/');

        if (preg_match('#^https?://#i', $normalizedUrl) === 1) {
            return filter_var($normalizedUrl, FILTER_VALIDATE_URL) ? $normalizedUrl : '';
        }

        if (str_starts_with($normalizedUrl, '/')) {
            return $siteBase !== '' ? $siteBase . $normalizedUrl : $normalizedUrl;
        }

        $relativePath = preg_replace('#^(?:\./)+#', '', $normalizedUrl) ?? '';
        $relativePath = ltrim($relativePath, '/');

        if ($relativePath === '' || str_contains($relativePath, '..')) {
            return '';
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $relativePath) === 1) {
            return '';
        }

        return $siteBase !== '' ? $siteBase . '/' . $relativePath : '/' . $relativePath;
    }
}

if (!function_exists('meridian_safe_public_media_url')) {
    /**
     * Alias für öffentliche Medienpfade.
     */
    function meridian_safe_public_media_url(?string $value, ?string $siteUrl = null): string
    {
        return meridian_safe_public_url($value, $siteUrl);
    }
}

if (!function_exists('meridian_normalize_public_media_url')) {
    /**
     * Konvertiert Medienreferenzen in frontend-taugliche, kanonische URLs.
     */
    function meridian_normalize_public_media_url(?string $value, bool $preferInline = true, ?string $siteUrl = null): string
    {
        $url = trim((string) $value);
        if ($url === '') {
            return '';
        }

        try {
            if (class_exists('\\CMS\\Services\\MediaDeliveryService')) {
                $url = \CMS\Services\MediaDeliveryService::getInstance()->normalizeUrl($url, $preferInline);
            }
        } catch (\Throwable) {
        }

        return meridian_safe_public_media_url($url, $siteUrl);
    }
}

if (!function_exists('meridian_is_image_lazy_loading_enabled')) {
    /**
     * Prüft, ob browserbasiertes Lazy Loading aktiviert ist.
     */
    function meridian_is_image_lazy_loading_enabled(): bool
    {
        static $lazyLoadingEnabled = null;

        if (is_bool($lazyLoadingEnabled)) {
            return $lazyLoadingEnabled;
        }

        $lazyLoadingEnabled = true;

        try {
            $setting = \CMS\Services\ThemeCustomizer::instance()->get('performance', 'lazyload_images', true);
            $lazyLoadingEnabled = filter_var($setting, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($lazyLoadingEnabled === null) {
                $lazyLoadingEnabled = true;
            }
        } catch (\Throwable) {
            $lazyLoadingEnabled = true;
        }
        // Der Schalter unter „Performance“ gilt für die ganze Website, nicht nur für Bilder im Block-Editor-Inhalt.
        if ($lazyLoadingEnabled && function_exists('get_option')) {
            $lazyLoadingEnabled = (string) get_option('perf_lazy_loading', '1') !== '0';
        }

        return $lazyLoadingEnabled;
    }
}

if (!function_exists('meridian_image_loading_attributes')) {
    /**
     * Liefert standardisierte Loading-/Priority-Attribute für Theme-Bilder.
     */
    function meridian_image_loading_attributes(bool $aboveTheFold = false, bool $highPriority = true): string
    {
        if ($aboveTheFold) {
            return $highPriority
                ? 'loading="eager" fetchpriority="high" decoding="async"'
                : 'loading="eager" decoding="async"';
        }

        if (!meridian_is_image_lazy_loading_enabled()) {
            return 'decoding="async"';
        }

        return 'loading="lazy" decoding="async"';
    }
}

if (!function_exists('meridian_list_image_loading_attributes')) {
    /** Listen und Karten: Das erste Bild der Seite steht im sichtbaren Bereich und lädt sofort, alle weiteren verzögert. */
    function meridian_list_image_loading_attributes(): string
    {
        static $first = true;
        $attributes = meridian_image_loading_attributes($first);
        $first = false;

        return $attributes;
    }
}

if (!function_exists('meridian_get_local_image_path')) {
    /**
     * Löst eine öffentliche Bildreferenz nach Möglichkeit auf einen lokalen Dateipfad auf.
     */
    function meridian_get_local_image_path(?string $reference): string
    {
        $value = trim(html_entity_decode((string) $reference, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($value === '' || str_starts_with($value, 'data:') || str_starts_with($value, '//')) {
            return '';
        }

        $basePath = rtrim((string) ABSPATH, "\\/");
        $siteUrl = rtrim((string) (defined('SITE_URL') ? SITE_URL : ''), '/');
        $uploadUrl = rtrim((string) (defined('UPLOAD_URL') ? UPLOAD_URL : ''), '/');
        $uploadPath = rtrim((string) (defined('UPLOAD_PATH') ? UPLOAD_PATH : ''), "\\/");
        $themeUrl = rtrim((string) (defined('MERIDIAN_THEME_URL') ? MERIDIAN_THEME_URL : ''), '/');
        $themeDir = rtrim((string) (defined('MERIDIAN_THEME_DIR') ? MERIDIAN_THEME_DIR : ''), "\\/");
        $candidates = [];

        $appendAbsoluteCandidate = static function (array &$paths, string $candidate): void {
            $candidate = trim($candidate);
            if ($candidate === '') {
                return;
            }

            $paths[] = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $candidate);
        };

        $appendRelativeCandidate = static function (array &$paths, string $root, string $relativePath): void {
            $relativePath = trim(str_replace('\\', '/', $relativePath), '/');
            if ($root === '' || $relativePath === '' || str_contains($relativePath, '..')) {
                return;
            }

            $paths[] = rtrim($root, "\\/") . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        };

        $appendFromSitePath = static function (array &$paths, string $path) use ($appendRelativeCandidate, $basePath): void {
            $path = trim((string) parse_url($path, PHP_URL_PATH));
            if ($path === '') {
                return;
            }

            $appendRelativeCandidate($paths, $basePath, $path);
        };

        if (preg_match('/^[A-Za-z]:[\\\\\/]/', $value) === 1) {
            $appendAbsoluteCandidate($candidates, $value);
        } elseif (preg_match('#^https?://#i', $value) === 1) {
            if ($siteUrl !== '' && str_starts_with($value, $siteUrl . '/')) {
                $appendFromSitePath($candidates, $value);
            }

            if ($uploadUrl !== '' && str_starts_with($value, $uploadUrl . '/')) {
                $relativeUploadPath = ltrim(substr($value, strlen($uploadUrl)), '/');
                $appendRelativeCandidate($candidates, $uploadPath !== '' ? $uploadPath : $basePath, $relativeUploadPath);
            }

            if ($themeUrl !== '' && str_starts_with($value, $themeUrl . '/')) {
                $relativeThemePath = ltrim(substr($value, strlen($themeUrl)), '/');
                $appendRelativeCandidate($candidates, $themeDir, $relativeThemePath);
            }

            if (preg_match('#/media-file(?:$|\?)#', $value) === 1) {
                $query = (string) parse_url($value, PHP_URL_QUERY);
                parse_str($query, $params);
                $mediaPath = trim(str_replace('\\', '/', (string) ($params['path'] ?? '')), '/');
                $appendRelativeCandidate($candidates, $basePath, $mediaPath);
                $appendRelativeCandidate($candidates, $uploadPath !== '' ? $uploadPath : $basePath, $mediaPath);
            }
        } elseif (str_starts_with($value, '/media-file')) {
            $query = (string) parse_url($value, PHP_URL_QUERY);
            parse_str($query, $params);
            $mediaPath = trim(str_replace('\\', '/', (string) ($params['path'] ?? '')), '/');
            $appendRelativeCandidate($candidates, $basePath, $mediaPath);
            $appendRelativeCandidate($candidates, $uploadPath !== '' ? $uploadPath : $basePath, $mediaPath);
        } elseif (str_starts_with($value, '/')) {
            $appendFromSitePath($candidates, $value);
        } else {
            $appendRelativeCandidate($candidates, $uploadPath !== '' ? $uploadPath : $basePath, $value);
            $appendRelativeCandidate($candidates, $themeDir, $value);
            $appendRelativeCandidate($candidates, $basePath, $value);
        }

        foreach (array_values(array_unique($candidates)) as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return '';
    }
}

if (!function_exists('meridian_get_image_dimensions')) {
    /**
     * Ermittelt Bilddimensionen für lokale Bilder mit kleinem Request-Cache.
     *
     * @return array{width:int,height:int}|null
     */
    function meridian_get_image_dimensions(?string $reference): ?array
    {
        static $dimensionCache = [];

        $cacheKey = trim((string) $reference);
        if ($cacheKey === '') {
            return null;
        }

        if (array_key_exists($cacheKey, $dimensionCache)) {
            return $dimensionCache[$cacheKey];
        }

        $filePath = meridian_get_local_image_path($cacheKey);
        if ($filePath === '') {
            $dimensionCache[$cacheKey] = null;
            return null;
        }

        $size = @getimagesize($filePath);
        if (!is_array($size) || empty($size[0]) || empty($size[1])) {
            $dimensionCache[$cacheKey] = null;
            return null;
        }

        $dimensionCache[$cacheKey] = [
            'width' => max(1, (int) $size[0]),
            'height' => max(1, (int) $size[1]),
        ];

        return $dimensionCache[$cacheKey];
    }
}

if (!function_exists('meridian_local_path_to_public_url')) {
    /**
     * Übersetzt einen lokalen Dateipfad zurück in eine öffentliche URL.
     */
    function meridian_local_path_to_public_url(?string $path): string
    {
        $resolvedPath = realpath(trim((string) $path));
        if ($resolvedPath === false || $resolvedPath === '') {
            return '';
        }

        $normalizedPath = str_replace('\\', '/', $resolvedPath);
        $roots = [
            [defined('UPLOAD_PATH') ? (realpath((string) UPLOAD_PATH) ?: '') : '', defined('UPLOAD_URL') ? rtrim((string) UPLOAD_URL, '/') : ''],
            [defined('MERIDIAN_THEME_DIR') ? (realpath((string) MERIDIAN_THEME_DIR) ?: '') : '', defined('MERIDIAN_THEME_URL') ? rtrim((string) MERIDIAN_THEME_URL, '/') : ''],
            [realpath((string) ABSPATH) ?: '', defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : ''],
        ];

        foreach ($roots as [$rootPath, $baseUrl]) {
            $normalizedRoot = str_replace('\\', '/', (string) $rootPath);
            if ($normalizedRoot === '' || $baseUrl === '') {
                continue;
            }

            if ($normalizedPath !== $normalizedRoot && !str_starts_with($normalizedPath, $normalizedRoot . '/')) {
                continue;
            }

            $relativePath = ltrim(substr($normalizedPath, strlen($normalizedRoot)), '/');
            if ($relativePath === '') {
                return $baseUrl;
            }

            $segments = array_map(static fn(string $segment): string => rawurlencode($segment), explode('/', $relativePath));

            return $baseUrl . '/' . implode('/', $segments);
        }

        return '';
    }
}

if (!function_exists('meridian_get_picture_sources')) {
    /**
     * Liefert bevorzugte Bildquellen inkl. optionalem lokal generiertem WebP-Fallback.
     *
     * @return array{url:string,webp_url:string,width:int,height:int}
     */
    function meridian_get_picture_sources(?string $reference, ?string $siteUrl = null, int $fallbackWidth = 0, int $fallbackHeight = 0): array
    {
        $normalizedUrl = meridian_normalize_public_media_url($reference, false, $siteUrl);
        $dimensions = meridian_get_image_dimensions($reference);

        $result = [
            'url' => $normalizedUrl,
            'avif_url' => '',
            'webp_url' => '',
            'width' => max(0, (int) ($dimensions['width'] ?? $fallbackWidth)),
            'height' => max(0, (int) ($dimensions['height'] ?? $fallbackHeight)),
        ];

        if ($normalizedUrl === '') {
            return $result;
        }

        $sourcePath = meridian_get_local_image_path($reference);
        if ($sourcePath === '' || !is_file($sourcePath)) {
            return $result;
        }

        $extension = strtolower((string) pathinfo($sourcePath, PATHINFO_EXTENSION));

        // 365CMS 4.1.0: vorhandene AVIF-Fassung (Medien → Einstellungen „AVIF zusätzlich erzeugen“); nie zur Laufzeit erzeugt.
        // GIF ohne AVIF (statische Fassung würde eine Animation ersetzen); nur Fassungen, die nicht älter als das Original sind.
        if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $avifPath = preg_replace('/\.[a-z0-9]+$/i', '.avif', $sourcePath);
            if (is_string($avifPath) && $avifPath !== $sourcePath && is_file($avifPath) && (int) filemtime($avifPath) >= (int) filemtime($sourcePath)) {
                $avifUrl = meridian_local_path_to_public_url($avifPath);
                if ($avifUrl !== '') {
                    $result['avif_url'] = meridian_safe_public_media_url($avifUrl, $siteUrl);
                }
            }
        }

        // Release-Prüfung 4.1.0 (PERF, cwv:4): Keine WebP-Erzeugung mehr beim Rendern (GD-Dekodierung je Bild und Request).
        // Genutzt wird nur eine vorhandene WebP-Fassung, die nicht älter als das Original ist (wie bei AVIF oben).
        // Fehlende Fassungen entstehen beim Upload (Medien-Einstellung „auto_webp“) oder per Stapelverarbeitung.
        if (!in_array($extension, ['jpg', 'jpeg', 'png'], true)) {
            return $result;
        }

        try {
            $webpPath = preg_replace('/\.[a-z0-9]+$/i', '.webp', $sourcePath);
            if (!is_string($webpPath) || $webpPath === '' || $webpPath === $sourcePath || !is_file($webpPath)) {
                return $result;
            }

            if ((int) filemtime($webpPath) < (int) filemtime($sourcePath)) {
                return $result;
            }

            $sourceSize = (int) (filesize($sourcePath) ?: 0);
            $webpSize = (int) (filesize($webpPath) ?: 0);
            if ($webpSize <= 0 || ($sourceSize > 0 && $webpSize >= $sourceSize)) {
                return $result;
            }

            $webpUrl = meridian_local_path_to_public_url($webpPath);
            if ($webpUrl === '') {
                return $result;
            }

            $result['webp_url'] = meridian_safe_public_media_url($webpUrl, $siteUrl);
        } catch (\Throwable) {
            return $result;
        }

        return $result;
    }
}

if (!function_exists('meridian_get_responsive_picture_sources')) {
    /**
     * Release-Prüfung 4.1.0 (PERF, cwv:8): Wie meridian_get_picture_sources(), zusätzlich mit Breiten-srcsets aus bereits
     * erzeugten Größen (`-small`, `-medium`, `-large`, `-banner`, Medien-Einstellung „Thumbnails erzeugen“ bzw.
     * Stapelverarbeitung „Bildgrößen neu erzeugen“). Es wird nie zur Laufzeit skaliert; berücksichtigt werden nur
     * Dateien, die nicht älter als das Original sind. Ohne erzeugte Größen bleiben die srcset-Felder leer und die
     * Ausgabe entspricht der bisherigen.
     *
     * @return array{url:string,avif_url:string,webp_url:string,width:int,height:int,srcset:string,webp_srcset:string,avif_srcset:string}
     */
    function meridian_get_responsive_picture_sources(?string $reference, ?string $siteUrl = null, int $fallbackWidth = 0, int $fallbackHeight = 0): array
    {
        static $variantWidthCache = [];

        $result = meridian_get_picture_sources($reference, $siteUrl, $fallbackWidth, $fallbackHeight);
        $result['srcset'] = '';
        $result['webp_srcset'] = '';
        $result['avif_srcset'] = '';

        if ($result['url'] === '') {
            return $result;
        }

        $sourcePath = meridian_get_local_image_path($reference);
        if ($sourcePath === '' || !is_file($sourcePath)) {
            return $result;
        }

        $extension = strtolower((string) pathinfo($sourcePath, PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return $result;
        }

        $sourceTime = (int) (filemtime($sourcePath) ?: 0);
        $directory = dirname($sourcePath);
        $filename = (string) pathinfo($sourcePath, PATHINFO_FILENAME);
        // Echte Breite des Originals (nicht die Ersatzbreite des Templates), sonst stimmt der w-Deskriptor nicht.
        $originalSize = meridian_get_image_dimensions($reference);
        $originalWidth = (int) ($originalSize['width'] ?? 0);
        $formats = [
            'srcset' => [$extension, $result['url']],
            'webp_srcset' => ['webp', (string) ($result['webp_url'] ?? '')],
            'avif_srcset' => ['avif', (string) ($result['avif_url'] ?? '')],
        ];

        foreach ($formats as $key => [$format, $originalUrl]) {
            $candidates = [];
            foreach (['small', 'medium', 'large', 'banner'] as $suffix) {
                $variantPath = $directory . DIRECTORY_SEPARATOR . $filename . '-' . $suffix . '.' . $format;
                if (!is_file($variantPath) || (int) (filemtime($variantPath) ?: 0) < $sourceTime) {
                    continue;
                }
                if (!array_key_exists($variantPath, $variantWidthCache)) {
                    $variantSize = @getimagesize($variantPath);
                    $variantWidthCache[$variantPath] = is_array($variantSize) ? max(0, (int) ($variantSize[0] ?? 0)) : 0;
                }
                $variantWidth = $variantWidthCache[$variantPath];
                if ($variantWidth <= 0 || ($originalWidth > 0 && $variantWidth >= $originalWidth) || isset($candidates[$variantWidth])) {
                    continue;
                }
                $variantUrl = meridian_local_path_to_public_url($variantPath);
                if ($variantUrl === '') {
                    continue;
                }
                $candidates[$variantWidth] = meridian_safe_public_media_url($variantUrl, $siteUrl) . ' ' . $variantWidth . 'w';
            }

            if ($candidates === [] || $originalUrl === '' || $originalWidth <= 0) {
                continue;
            }

            ksort($candidates);
            $candidates[$originalWidth] = $originalUrl . ' ' . $originalWidth . 'w';
            $result[$key] = implode(', ', $candidates);
        }

        return $result;
    }
}

if (!function_exists('meridian_picture_source_attributes')) {
    /**
     * Release-Prüfung 4.1.0 (PERF, cwv:8): ` srcset="…"` (bei Breiten-srcset mit `sizes`) für die AVIF- bzw.
     * WebP-`<source>`; leer, wenn die Quelle entfallen soll. Gibt es nur kleinere Größen im Originalformat, aber
     * keine in AVIF/WebP, entfällt die moderne Quelle: Sonst lüde der Browser statt einer kleinen Größe die volle
     * AVIF/WebP-Fassung.
     *
     * @param array<string, mixed> $image Ergebnis von meridian_get_responsive_picture_sources() oder meridian_get_picture_sources()
     */
    function meridian_picture_source_attributes(array $image, string $format, string $sizes): string
    {
        if (!in_array($format, ['avif', 'webp'], true)) {
            return '';
        }

        $srcset = (string) ($image[$format . '_srcset'] ?? '');
        if ($srcset !== '') {
            return ' srcset="' . htmlspecialchars($srcset, ENT_QUOTES, 'UTF-8') . '" sizes="' . htmlspecialchars($sizes, ENT_QUOTES, 'UTF-8') . '"';
        }

        $single = (string) ($image[$format . '_url'] ?? '');
        if ($single === '' || (string) ($image['srcset'] ?? '') !== '') {
            return '';
        }

        return ' srcset="' . htmlspecialchars($single, ENT_QUOTES, 'UTF-8') . '"';
    }
}

if (!function_exists('meridian_picture_source_tags')) {
    /**
     * Release-Prüfung 4.1.0 (PERF, cwv:8): AVIF- und WebP-`<source>`-Tags über meridian_picture_source_attributes().
     *
     * @param array<string, mixed> $image Ergebnis von meridian_get_responsive_picture_sources()
     */
    function meridian_picture_source_tags(array $image, string $sizes): string
    {
        $html = '';
        foreach (['avif' => 'image/avif', 'webp' => 'image/webp'] as $format => $type) {
            $attributes = meridian_picture_source_attributes($image, $format, $sizes);
            if ($attributes !== '') {
                $html .= '<source' . $attributes . ' type="' . $type . '">' . "\n";
            }
        }

        return $html;
    }
}

if (!function_exists('meridian_picture_img_srcset_attributes')) {
    /**
     * Release-Prüfung 4.1.0 (PERF, cwv:8): ` srcset="…" sizes="…"` für das `<img>`, nur wenn erzeugte Größen existieren.
     *
     * @param array<string, mixed> $image Ergebnis von meridian_get_responsive_picture_sources()
     */
    function meridian_picture_img_srcset_attributes(array $image, string $sizes): string
    {
        $srcset = (string) ($image['srcset'] ?? '');
        if ($srcset === '') {
            return '';
        }

        return ' srcset="' . htmlspecialchars($srcset, ENT_QUOTES, 'UTF-8') . '" sizes="' . htmlspecialchars($sizes, ENT_QUOTES, 'UTF-8') . '"';
    }
}

if (!function_exists('meridian_image_dimension_attributes')) {
    /**
     * Liefert width-/height-Attribute für Bilder.
     */
    function meridian_image_dimension_attributes(?string $reference, int $fallbackWidth = 0, int $fallbackHeight = 0): string
    {
        $dimensions = meridian_get_image_dimensions($reference);
        $width = max(0, (int) ($dimensions['width'] ?? $fallbackWidth));
        $height = max(0, (int) ($dimensions['height'] ?? $fallbackHeight));

        if ($width < 1 || $height < 1) {
            return '';
        }

        return 'width="' . $width . '" height="' . $height . '"';
    }
}

// ─── Ausgabe-Prüfungen für Customizer-Werte (THEME-17, seit 1.2.0) ────────────

if (!function_exists('meridian_css_color')) {
    /**
     * Farbwert für den `<style>`-Block: nur Hex-Farben (`#rgb`, `#rgba`, `#rrggbb`, `#rrggbbaa`), sonst `$fallback`.
     * htmlspecialchars() schützt im CSS-Kontext nicht: `red;}body{display:none` wäre unverändert durchgegangen.
     */
    function meridian_css_color(mixed $value, string $fallback = ''): string
    {
        $color = trim((string) $value);
        if (preg_match('/^#(?:[0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $color) === 1) {
            return $color;
        }

        return $fallback !== '' && preg_match('/^#(?:[0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $fallback) === 1 ? $fallback : '';
    }
}

if (!function_exists('meridian_css_length')) {
    /**
     * CSS-Länge oder Zahl (`0`, `1.6`, `-0.02em`, `0.05rem`, `2px`, `normal`) für den `<style>`-Block, sonst `$fallback`.
     */
    function meridian_css_length(mixed $value, string $fallback = '0'): string
    {
        $length = trim((string) $value);
        if ($length === 'normal' || preg_match('/^-?(?:\d{1,4}(?:\.\d{1,4})?|\.\d{1,4})(?:px|em|rem|%|ch|ex|vw|vh|pt)?$/', $length) === 1) {
            return $length;
        }

        return $fallback;
    }
}

if (!function_exists('meridian_css_font_stack')) {
    /**
     * Schriftstapel für `font-family`: nur Buchstaben, Ziffern, Leerzeichen, Komma, Bindestrich, Unterstrich und
     * Anführungszeichen; Anführungszeichen müssen paarig sein. Sonst leer (Aufrufer nimmt dann die Vorgabe des Themes).
     */
    function meridian_css_font_stack(mixed $value): string
    {
        $stack = trim((string) $value);
        if ($stack === '' || strlen($stack) > 300 || preg_match('/^[A-Za-z0-9 ,\'"_-]+$/', $stack) !== 1) {
            return '';
        }
        if (substr_count($stack, '"') % 2 !== 0 || substr_count($stack, "'") % 2 !== 0) {
            return '';
        }

        return $stack;
    }
}

if (!function_exists('meridian_safe_link_url')) {
    /**
     * Link-Ziel aus Theme-Einstellungen (Social-Links, CTA): `http(s)://…`, `mailto:`, `tel:` oder ein Pfad der Website
     * (`/…`, `#…`); alles andere (`javascript:`, `data:`, Text) ergibt ''.
     */
    function meridian_safe_link_url(mixed $value): string
    {
        $url = trim((string) $value);
        if ($url === '' || preg_match('/[\x00-\x1F\x7F\s]/', $url) === 1) {
            return '';
        }
        if (preg_match('#^https?://#i', $url) === 1) {
            return filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : '';
        }
        if (preg_match('/^mailto:[^@\s]+@[^@\s]+$/i', $url) === 1 || preg_match('/^tel:\+?[0-9()\/.-]{3,32}$/i', $url) === 1) {
            return $url;
        }
        if ((str_starts_with($url, '/') && !str_starts_with($url, '//')) || str_starts_with($url, '#')) {
            return $url;
        }

        return '';
    }
}

// ─── Bilder: Alternativtext und Titelbild (THEME-15, seit 1.2.0) ─────────────

if (!function_exists('meridian_media_alt_text')) {
    /**
     * Alternativtext eines Bildes aus der Mediathek (`media.alt_text`, Pflege unter Medien → Alt-Texte). Bilder, die nur
     * schmücken oder deren Inhalt die Überschrift daneben schon sagt, bekommen sonst `alt=""`: Der Titel als Alternativtext
     * wurde von Screenreadern doppelt vorgelesen. Gemerkt je Anfrage und im CacheManager bis zur nächsten seitenweiten
     * Änderung (jede schreibende Admin-Anfrage, also auch das Speichern eines Alt-Texts, setzt die Version neu).
     */
    function meridian_media_alt_text(?string $reference): string
    {
        static $resolved = [];

        $localPath = meridian_get_local_image_path($reference);
        $uploadPath = rtrim(str_replace('\\', '/', (string) (defined('UPLOAD_PATH') ? UPLOAD_PATH : '')), '/');
        $localPath = str_replace('\\', '/', $localPath);
        if ($localPath === '' || $uploadPath === '' || !str_starts_with($localPath, $uploadPath . '/')) {
            return '';
        }
        $relative = ltrim(substr($localPath, strlen($uploadPath)), '/');
        if ($relative === '' || str_contains($relative, '..')) {
            return '';
        }
        if (array_key_exists($relative, $resolved)) {
            return $resolved[$relative];
        }

        $version = class_exists('\\CMS\\CacheManager') ? \CMS\CacheManager::siteContentVersion() : 0;
        $cacheKey = 'meridian_media_alt_' . hash('sha256', $relative);
        $cache = null;
        try {
            $cache = \CMS\CacheManager::instance();
            $stored = $cache->get($cacheKey);
            if (is_array($stored) && (int) ($stored['version'] ?? -1) === $version && is_string($stored['alt'] ?? null)) {
                return $resolved[$relative] = $stored['alt'];
            }
        } catch (\Throwable) {
            $cache = null;
        }

        $alt = '';
        try {
            $db = \CMS\Database::instance();
            $alt = trim((string) ($db->get_var("SELECT alt_text FROM {$db->getPrefix()}media WHERE filepath = ? LIMIT 1", [$relative]) ?? ''));
        } catch (\Throwable) {
            $alt = '';
        }
        $alt = mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags($alt)) ?? ''), 0, 255);

        if ($cache !== null) {
            try {
                $cache->set($cacheKey, ['version' => $version, 'alt' => $alt], 3600);
            } catch (\Throwable) {
            }
        }

        return $resolved[$relative] = $alt;
    }
}

if (!function_exists('meridian_hero_picture')) {
    /**
     * Titelbild über dem Inhalt (Beitrag, Seite, Startseiten-Hero) als `<picture>` mit Breiten-srcset aus erzeugten
     * Bildgrößen, AVIF/WebP-Quellen, festen Abmessungen und `loading="eager" fetchpriority="high"` (LCP-Bild); Alternativtext
     * aus der Mediathek, sonst `alt=""` (THEME-15). Leer, wenn es kein Bild gibt.
     *
     * @param array{img_class?: string, picture_class?: string, alt?: string, high_priority?: bool} $options
     */
    function meridian_hero_picture(?string $reference, string $sizes, int $fallbackWidth = 1600, int $fallbackHeight = 900, array $options = []): string
    {
        $reference = trim((string) $reference);
        if ($reference === '') {
            return '';
        }

        $image = meridian_get_responsive_picture_sources($reference, null, $fallbackWidth, $fallbackHeight);
        if (($image['url'] ?? '') === '') {
            return '';
        }

        $alt = array_key_exists('alt', $options) ? trim((string) $options['alt']) : meridian_media_alt_text($reference);
        $dimensions = meridian_image_dimension_attributes($reference, $fallbackWidth, $fallbackHeight);
        $loading = meridian_image_loading_attributes(true, (bool) ($options['high_priority'] ?? true));
        $pictureClass = trim((string) ($options['picture_class'] ?? ''));
        $imgClass = trim((string) ($options['img_class'] ?? ''));

        return '<picture' . ($pictureClass !== '' ? ' class="' . htmlspecialchars($pictureClass, ENT_QUOTES, 'UTF-8') . '"' : '') . '>' . "\n"
            . meridian_picture_source_tags($image, $sizes)
            . '<img src="' . htmlspecialchars((string) $image['url'], ENT_QUOTES, 'UTF-8') . '"'
            . meridian_picture_img_srcset_attributes($image, $sizes)
            . ($imgClass !== '' ? ' class="' . htmlspecialchars($imgClass, ENT_QUOTES, 'UTF-8') . '"' : '')
            . ' alt="' . htmlspecialchars($alt, ENT_QUOTES, 'UTF-8') . '"'
            . ($loading !== '' ? ' ' . $loading : '')
            . ($dimensions !== '' ? ' ' . $dimensions : '')
            . '>' . "\n"
            . '</picture>';
    }
}

// ─── Template Helper-Funktionen ─────────────────────────────────────────────

/**
 * Lesezeit in Minuten berechnen (ca. 200 Wörter/Min)
 */
if (!function_exists('meridian_reading_time')) {
    function meridian_reading_time(string $content): int
    {
        // THEME-28: str_word_count() zählt nur ASCII-Buchstaben („Übersicht“ ergab zwei Wörter, „für“ eines).
        $words = preg_split('/\s+/u', trim(strip_tags($content)), -1, PREG_SPLIT_NO_EMPTY);
        $wordCount = is_array($words) ? count($words) : 0;
        return max(1, (int)ceil($wordCount / 200));
    }
}

/**
 * Autor-Initialen ermitteln (für Avatar-Fallback)
 */
if (!function_exists('meridian_author_initials')) {
    function meridian_author_initials(string $name): string
    {
        // THEME-28: mb_strtoupper() und Trennung an jedem Leerraum (strtoupper() ließ „ä“ klein, explode(' ') kannte keinen Tab).
        $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($parts) >= 2) {
            return mb_strtoupper(mb_substr($parts[0], 0, 1) . mb_substr((string) end($parts), 0, 1));
        }
        return mb_strtoupper(mb_substr(trim($name), 0, 2));
    }
}

/**
 * Datum in der Sprache der Seite (kurz): Deutsch „10. März 2026“, Englisch „Mar 10, 2026“. `$locale` null = Request-Sprache
 * (`meridian_current_request_locale()`, /en/… → en); bis 4.3.3 stand auf englischen Seiten das deutsche Datum (Audit 4.2 AP-14.5).
 */
if (!function_exists('meridian_format_date')) {
    function meridian_format_date(string $dateStr, bool $short = true, ?string $locale = null): string
    {
        if (empty($dateStr)) {
            return '';
        }
        $ts = strtotime($dateStr);
        if (!$ts) {
            return htmlspecialchars($dateStr, ENT_QUOTES, 'UTF-8');
        }
        $locale ??= meridian_current_request_locale();
        // 4.4.0: Datumsformat aus den Einstellungen; „long“ (ab Werk) schreibt den Monat aus.
        $format = function_exists('get_option') ? (string) get_option('date_format', 'long') : 'long';
        if (in_array($format, ['d.m.Y', 'Y-m-d', 'm/d/Y', 'd/m/Y'], true)) {
            return date($format, $ts);
        }
        $day    = (int)date('j', $ts);
        $year   = (int)date('Y', $ts);
        // Weitere Sprachen (4.4.0) zeigen die Theme-Texte auf Englisch, das Datum passt dazu.
        if (!str_starts_with(strtolower($locale), 'de')) {
            $months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
            return $months[(int)date('n', $ts) - 1] . ' ' . $day . ', ' . $year;
        }
        $months = ['Jan.','Feb.','März','Apr.','Mai','Juni','Juli','Aug.','Sep.','Okt.','Nov.','Dez.'];
        $month  = $months[(int)date('n', $ts) - 1];
        return $day . '. ' . $month . ' ' . $year;
    }
}

if (!function_exists('meridian_time_datetime_attribute')) {
    /**
     * ` datetime="2026-03-10T08:00:00+01:00"` für `<time>` (ISO 8601, THEME-28); leer bei leerem oder ungültigem Datum.
     */
    function meridian_time_datetime_attribute(string $dateStr): string
    {
        $dateStr = trim($dateStr);
        $timestamp = $dateStr !== '' ? strtotime($dateStr) : false;
        if ($timestamp === false) {
            return '';
        }

        return ' datetime="' . htmlspecialchars(date('c', $timestamp), ENT_QUOTES, 'UTF-8') . '"';
    }
}

/**
 * Ganze Zahl mit Tausendertrennzeichen der Seitensprache: Deutsch „1.234“, Englisch „1,234“ (seit 4.3.4; vorher ergab
 * `number_format()` ohne Trennzeichen auch auf deutschen Seiten „1,234“, Audit 4.2 AP-14.5). `$locale` null = Request-Sprache.
 */
if (!function_exists('meridian_number')) {
    function meridian_number(int|float $number, ?string $locale = null): string
    {
        $locale ??= meridian_current_request_locale();
        $english = !str_starts_with(strtolower($locale), 'de');

        return number_format((float) $number, 0, $english ? '.' : ',', $english ? ',' : '.');
    }
}

/**
 * Rendert das dezente Update-Badge für Beiträge mit manuell gepflegtem Aktualisierungsdatum.
 *
 * @param array<string,mixed>|object $post
 */
if (!function_exists('meridian_post_update_badge')) {
    function meridian_post_update_badge(array|object $post): string
    {
        $contentUpdatedAt = is_array($post)
            ? trim((string) ($post['content_updated_at'] ?? ''))
            : trim((string) ($post->content_updated_at ?? ''));

        // Text übersetzbar (4.3.5, S-07); Standard „UPDATE“ in beiden Sprachen, die Ausgabe bleibt gleich.
        if ($contentUpdatedAt === '') {
            return '';
        }
        $label = meridian_t('theme.post.update_badge');
        $label = $label !== '' && $label !== 'theme.post.update_badge' ? $label : 'UPDATE';

        return '<span class="meridian-update-badge">[' . esc_html($label) . ']</span>';
    }
}

/**
 * Kennzeichnung „Anzeige“ eines Beitrags (4.3.5, S-07, D435-08) an allen Stellen des Update-Badges, in der Einzelansicht
 * vor dem Titel (`single`) und als Hinweiskasten am Inhaltsanfang (`notice`). Nutzt den Kernhelfer
 * `cms_post_sponsored_badge()` (Text aus `theme.post.sponsored.*` in der Sprache der Anfrage) und ergänzt die
 * Theme-Klasse. Ohne Kennzeichnung leer – die Ausgabe der Vorlagen bleibt dann byte-gleich.
 *
 * @param array<string,mixed>|object $post Zeile mit `post_meta_json`
 */
if (!function_exists('meridian_post_sponsored_badge')) {
    function meridian_post_sponsored_badge(array|object $post, string $context = 'list'): string
    {
        if (!function_exists('cms_post_sponsored_badge')) {
            return '';
        }

        $html = cms_post_sponsored_badge($post, $context, meridian_current_request_locale());
        if ($html === '') {
            return '';
        }

        if ($context === 'notice') {
            return str_starts_with($html, '<p class="cms-sponsored-notice"')
                ? '<p class="meridian-sponsored-notice cms-sponsored-notice"' . substr($html, strlen('<p class="cms-sponsored-notice"'))
                : $html;
        }

        return str_starts_with($html, '<span class="cms-sponsored-badge ')
            ? '<span class="meridian-sponsored-badge cms-sponsored-badge ' . substr($html, strlen('<span class="cms-sponsored-badge '))
            : $html;
    }
}

/**
 * Zusatzklasse für Teaser gekennzeichneter Beiträge (sichtbar abgesetzt, MStV § 22 Abs. 1): ` meridian-sponsored-teaser`
 * oder `''`.
 *
 * @param array<string,mixed>|object $post
 */
if (!function_exists('meridian_post_sponsored_class')) {
    function meridian_post_sponsored_class(array|object $post): string
    {
        return function_exists('cms_post_sponsorship') && cms_post_sponsorship($post) !== null ? ' meridian-sponsored-teaser' : '';
    }
}

/**
 * Auszug als reiner Text (THEME-01, seit 1.2.0): Der Rückgabewert ist NICHT escapt, Vorlagen escapen ihn genau einmal bei der
 * Ausgabe. Editor.js-JSON wird zuerst über `EditorService::renderContent()` gerendert (nur Textblöcke, damit Bilder kein
 * Eager-Budget des Renderers verbrauchen), danach Tags entfernt, Entitäten dekodiert, Leerraum zusammengefasst und an einer
 * Wortgrenze gekürzt. Bis 1.1.1 kam bei Beiträgen ohne Auszug das rohe JSON (`{"time":…`) und doppelt escapter Text heraus.
 */
if (!function_exists('meridian_excerpt')) {
    function meridian_excerpt(string $content, int $maxChars = 160): string
    {
        $html = $content;
        $trimmed = ltrim($content);
        if ($trimmed !== '' && $trimmed[0] === '{') {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded) && is_array($decoded['blocks'] ?? null)) {
                $textTypes = ['paragraph', 'header', 'list', 'checklist', 'quote', 'warning', 'alert', 'callout', 'core/paragraph', 'wp:paragraph', 'core/heading', 'wp:heading', 'core/list', 'wp:list', 'core/quote', 'wp:quote'];
                $blocks = [];
                foreach ($decoded['blocks'] as $block) {
                    if (is_array($block) && in_array((string) ($block['type'] ?? ''), $textTypes, true)) {
                        $blocks[] = $block;
                    }
                    if (count($blocks) >= 12) {
                        break;
                    }
                }
                $html = '';
                if ($blocks !== []) {
                    $json = (string) json_encode(['blocks' => $blocks] + array_intersect_key($decoded, ['time' => true, 'version' => true]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    try {
                        // Nur Text für die Karte: zählt nicht als Editor-Inhalt der Seite (kein editorjs-content.css, PERF-25).
                        $render = static fn (): string => (string) \CMS\Services\EditorService::getInstance()->renderContent($json);
                        $html = class_exists('\\CMS\\Services\\EditorService')
                            ? (method_exists('\\CMS\\Services\\EditorJsRenderer', 'withoutContentMark') ? \CMS\Services\EditorJsRenderer::withoutContentMark($render) : $render())
                            : '';
                    } catch (\Throwable) {
                        $html = '';
                    }
                    if ($html === '') {
                        // Ohne Renderer: Texte der Blöcke direkt (wie der Rückfall des EditorService).
                        foreach ($blocks as $block) {
                            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
                            $html .= ' ' . (string) ($data['text'] ?? '');
                            foreach ((array) ($data['items'] ?? []) as $item) {
                                $html .= ' ' . (is_array($item) ? (string) ($item['content'] ?? $item['text'] ?? '') : (string) $item);
                            }
                        }
                    }
                }
            }
        }

        $html = preg_replace('#<(script|style|template)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $text = strip_tags(preg_replace('/<[^>]*>/', ' ', $html) ?? $html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if (mb_strlen($text) <= $maxChars) {
            return $text;
        }
        $cut = mb_substr($text, 0, $maxChars);
        $lastSpace = mb_strrpos($cut, ' ');
        if ($lastSpace !== false && $lastSpace > 0) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }
        return rtrim($cut, " \t\n\r\0\x0B,;:-") . '…';
    }
}

/**
 * Post-Tags als Array liefern
 */
if (!function_exists('meridian_post_tags')) {
    function meridian_post_tags(string $tags): array
    {
        if (empty($tags)) {
            return [];
        }
        return array_filter(array_map('trim', explode(',', $tags)));
    }
}

/**
 * Kategorie-Farb-Gradient (für Thumbnail-Hintergründe)
 */
if (!function_exists('meridian_cat_gradient')) {
    function meridian_cat_gradient(string $category = ''): string
    {
        $map = [
            'microsoft'    => 'linear-gradient(135deg,#1e2a3e,#1a1a18)',
            'exchange'     => 'linear-gradient(135deg,#1e2a2a,#1a1a18)',
            'powershell'   => 'linear-gradient(135deg,#1a2a1a,#1a1a18)',
            'security'     => 'linear-gradient(135deg,#2a1a1a,#1a1a18)',
            'azure'        => 'linear-gradient(135deg,#1a1a2a,#1a1a18)',
            'linux'        => 'linear-gradient(135deg,#2a2a1a,#1a1a18)',
            'guides'       => 'linear-gradient(135deg,#2a1a2a,#1a1a18)',
            'tutorials'    => 'linear-gradient(135deg,#1a2a2e,#1a1a18)',
        ];
        $key = strtolower($category);
        foreach ($map as $k => $v) {
            if (str_contains($key, $k)) {
                return $v;
            }
        }
        return 'linear-gradient(135deg,#2a2a26,#1a1a18)';
    }
}

if (!function_exists('meridian_menu_url')) {
/**
 * Ziel eines Menüeintrags (THEME-18): Nur relative Pfade bekommen die Website-Adresse vorangestellt. Absolute Ziele
 * (`https://`, `mailto:`, `tel:`), Anker (`#…`), Abfragen (`?…`) und protokollrelative Adressen (`//…`) bleiben unverändert;
 * `javascript:`, `data:` und `vbscript:` werden zu `#`. Bis 1.1.1 wurde aus `mailto:x@y` der Link `<SITE_URL>/mailto:x@y`.
 */
function meridian_menu_url(string $url, string $siteUrl = ''): string
{
    $url = trim($url);
    if ($url === '') {
        return '#';
    }
    if (preg_match('#^\s*(?:javascript|data|vbscript):#i', $url) === 1) {
        return '#';
    }
    if ($url[0] === '#' || $url[0] === '?' || str_starts_with($url, '//') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) === 1) {
        return $url;
    }

    return rtrim($siteUrl, '/') . '/' . ltrim($url, '/');
}
}

/**
 * Gibt das aktive Menü für eine Position aus (HTML-Liste)
 * Unterstützt Dropdowns für Meridan-Layout
 */
if (!function_exists('meridian_nav_menu')) {
function meridian_nav_menu(string $location, string $currentPath = ''): void
{
    $items = [];
    try {
        $items = theme_get_menu($location);
    } catch (\Throwable $e) {
        // Kein Menü vorhanden
    }

    if (empty($items)) {
        return;
    }

    $siteUrl = defined('SITE_URL') ? SITE_URL : '';
    
    // Helper für recursive items
    $renderItems = function(array $list) use (&$renderItems, $siteUrl, $currentPath) {
        foreach ($list as $item) {
            $label    = htmlspecialchars($item['label'] ?? '', ENT_QUOTES, 'UTF-8');
            $fullUrl  = meridian_menu_url((string) ($item['url'] ?? '#'), $siteUrl);
            $target   = ($item['target'] ?? '_self') === '_blank' ? ' target="_blank" rel="noopener"' : '';
            
            // Active check
            $path     = parse_url($fullUrl, PHP_URL_PATH) ?: '/';
            $isActive = ($currentPath !== '' && rtrim($currentPath, '/') === rtrim($path, '/'));
            $activeClass = $isActive ? ' active' : '';
            
            // Children
            $children = $item['children'] ?? [];
            $hasChild = !empty($children);
            
            if ($hasChild) {
                echo '<div class="nav-group' . $activeClass . '">' . "\n";
                echo '  <a href="' . htmlspecialchars($fullUrl, ENT_QUOTES, 'UTF-8') . '"' . $target . '>' . $label . ' <svg viewBox="0 0 10 10"><polyline points="2,3 5,7 8,3"/></svg></a>' . "\n";
                echo '  <div class="nav-dropdown">' . "\n";
                $renderItems($children);
                echo '  </div>' . "\n";
                echo '</div>' . "\n";
            } else {
                echo '<a href="' . htmlspecialchars($fullUrl, ENT_QUOTES, 'UTF-8') . '" class="nav-link' . $activeClass . '"' . $target . '>' . $label . '</a>' . "\n";
            }
        }
    };

    $renderItems($items);
}
}

if (!function_exists('meridian_post_url')) {
/**
 * Kanonische Beitrags-URL gemäß Permalink-Struktur und Sprache. Fest verdrahtete
 * /blog/<slug>-Links liefen bei abweichender Struktur über eine 301-Weiterleitung.
 *
 * @param array<string, mixed>|object $post
 */
function meridian_post_url(array|object $post): string
{
    $data = is_object($post) ? get_object_vars($post) : $post;
    $slug = trim((string) ($data['slug'] ?? ''), '/');
    if ($slug === '') {
        return rtrim((string) SITE_URL, '/') . '/blog';
    }

    if (class_exists('\\CMS\\Services\\PermalinkService')) {
        try {
            $locale = function_exists('meridian_current_request_locale') ? meridian_current_request_locale() : 'de';
            return \CMS\Services\PermalinkService::getInstance()->buildPostUrl($data, $locale);
        } catch (\Throwable) {
        }
    }

    return rtrim((string) SITE_URL, '/') . '/blog/' . rawurlencode($slug);
}
}

if (!function_exists('meridian_archive_url')) {
/**
 * Kanonische Archiv-URL (z. B. /category/<slug>) statt der Filter-URL /blog?category=…,
 * die nur per 301 weiterleitet und interne Links verwässert.
 */
function meridian_archive_url(string $type, string $slug = ''): string
{
    $slug = trim($slug);
    if (function_exists('cms_get_archive_url')) {
        try {
            return cms_get_archive_url($type, $slug, function_exists('meridian_current_request_locale') ? meridian_current_request_locale() : null);
        } catch (\Throwable) {
        }
    }

    return rtrim((string) SITE_URL, '/') . '/blog' . ($slug !== '' ? '?' . $type . '=' . urlencode($slug) : '');
}
}

if (!function_exists('meridian_optional_page_slugs')) {
/**
 * Slugs der optionalen Seiten, die Standardmenüs und Footer nur verlinken, wenn sie veröffentlicht sind.
 *
 * @return list<string>
 */
function meridian_optional_page_slugs(): array
{
    // `agb`: Link auf die Nutzungsbedingungen im Registrierungsformular (THEME-11), nur mit veröffentlichter Seite.
    return ['about', 'ueber-uns', 'ueber', 'impressum', 'datenschutz', 'agb'];
}
}

if (!function_exists('meridian_published_page_slugs')) {
/**
 * Veröffentlichte optionale Seiten je Sprache (PERF-10, seit 1.2.0): eine Abfrage ohne Seiteninhalt
 * (`EnglishTextReader::publishedPageSlugs()`), gemerkt je Anfrage und im CacheManager bis zur nächsten seitenweiten Änderung
 * (`CacheManager::siteContentVersion()`, jedes Speichern einer Seite setzt sie neu) bzw. höchstens zehn Minuten. Bis 1.1.1 lud
 * jedes geprüfte Ziel die ganze Seitenzeile per
 * `SELECT *` (bis zu fünf Abfragen je Seitenaufruf, mit zwei getrennten statischen Caches).
 *
 * @return array{de: array<string, true>, en: array<string, true>}
 */
function meridian_published_page_slugs(): array
{
    static $resolved = null;
    if ($resolved !== null) {
        return $resolved;
    }

    $version = class_exists('\\CMS\\CacheManager') ? \CMS\CacheManager::siteContentVersion() : 0;
    $cacheKey = 'meridian_optional_page_slugs';
    $cache = null;
    try {
        $cache = \CMS\CacheManager::instance();
        $stored = $cache->get($cacheKey);
        if (is_array($stored) && (int) ($stored['version'] ?? -1) === $version && is_array($stored['slugs']['de'] ?? null) && is_array($stored['slugs']['en'] ?? null)) {
            return $resolved = [
                'de' => array_fill_keys(array_map('strval', $stored['slugs']['de']), true),
                'en' => array_fill_keys(array_map('strval', $stored['slugs']['en']), true),
            ];
        }
    } catch (\Throwable) {
        $cache = null;
    }

    try {
        $found = \CMS\Services\Content\Translation\EnglishTextReader::publishedPageSlugs(meridian_optional_page_slugs());
    } catch (\Throwable) {
        // Ohne Tabelle oder Verbindung gilt keine optionale Seite als vorhanden (wie bisher).
        return $resolved = ['de' => [], 'en' => []];
    }

    if ($cache !== null) {
        try {
            $cache->set($cacheKey, ['version' => $version, 'slugs' => ['de' => array_keys($found['de']), 'en' => array_keys($found['en'])]], 600);
        } catch (\Throwable) {
        }
    }

    return $resolved = $found;
}
}

if (!function_exists('meridian_published_page_available')) {
/** Ob eine der optionalen Seiten (`meridian_optional_page_slugs()`) in der Sprache veröffentlicht ist (PERF-10). */
function meridian_published_page_available(string $slug, string $locale = 'de'): bool
{
    if (!in_array($locale, ['', 'de', 'en'], true)) {
        // Weitere Sprachen (4.4.0): eigene Sprachfassung der Seite.
        static $translated = [];
        try {
            $pages = \CMS\PageManager::instance();
            $page = $translated[$locale . ':' . $slug] ??= $pages->getPageBySlug($slug, $locale) ?? [];

            return $page !== [] && cms_post_is_publicly_visible($page) && $pages->pageMatchesLocaleAvailability($page, $locale);
        } catch (\Throwable) {
            return false;
        }
    }
    $pages = meridian_published_page_slugs();

    return isset($pages[$locale === 'en' ? 'en' : 'de'][$slug]);
}
}

if (!function_exists('meridian_default_link_available')) {
/**
 * Ob ein Menüziel erreichbar ist. Geprüft werden nur die optionalen Seiten der Standardmenüs
 * (/impressum, /datenschutz, /about) und /agb (Registrierung): ohne veröffentlichte Seite liefe der Link auf 404. Alle anderen Ziele
 * gelten als erreichbar.
 */
function meridian_default_link_available(string $url): bool
{
    $path = (string) (parse_url(trim($url), PHP_URL_PATH) ?? '');
    $sitePath = defined('SITE_URL') ? rtrim((string) (parse_url((string) SITE_URL, PHP_URL_PATH) ?? ''), '/') : '';
    if ($sitePath !== '' && str_starts_with($path, $sitePath . '/')) {
        $path = substr($path, strlen($sitePath));
    }

    $locale = 'de';
    try {
        $context = \CMS\Services\ContentLocalizationService::getInstance()->resolveRequestContext($path);
        $locale = (string) $context['locale'];
        $path = (string) $context['base_uri'];
    } catch (\Throwable) {
    }

    $slug = trim($path, '/');
    if (!in_array($slug, ['impressum', 'datenschutz', 'about', 'agb'], true)) {
        return true;
    }

    // PERF-10: eine leichte Existenzprüfung für alle optionalen Seiten statt je Ziel `SELECT *` (mit Inhalt) über PageManager.
    return meridian_published_page_available($slug, $locale);
}
}

if (!function_exists('meridian_footer_fallback_links')) {
/**
 * Fallback-Links für die Footer-Spalte „Über uns“, wenn kein Menü gepflegt ist.
 * Seiten werden nur verlinkt, wenn sie veröffentlicht sind; `/contact` ist eine feste Route.
 *
 * @return list<array{label:string,url:string}>
 */
function meridian_footer_fallback_links(): array
{
    static $links = null;
    if ($links !== null) {
        return $links;
    }

    $pageExists = static fn (string $slug): bool => meridian_published_page_available($slug, 'de');

    $links = [];
    foreach (['about', 'ueber-uns', 'ueber'] as $slug) {
        if ($pageExists($slug)) {
            $links[] = ['label' => meridian_t('theme.footer.about_us'), 'url' => '/' . $slug];
            break;
        }
    }
    $links[] = ['label' => meridian_t('theme.footer.contact'), 'url' => '/contact'];
    foreach (['impressum' => meridian_t('theme.footer.imprint'), 'datenschutz' => meridian_t('theme.footer.privacy')] as $slug => $label) {
        if ($pageExists($slug)) {
            $links[] = ['label' => $label, 'url' => '/' . $slug];
        }
    }

    return $links;
}
}

if (!function_exists('meridian_cookie_page_url')) {
/**
 * Link auf „Cookies und Dienste“ in der Sprache der Seite; '' wenn das Menü die Seite schon nennt oder der Core sie nicht kennt.
 *
 * @param array<int|string, mixed> $menu Menü, neben dem der Link steht
 */
function meridian_cookie_page_url(array $menu): string
{
    $service = '\\CMS\\Services\\CookieConsentService';
    $page = '\\CMS\\Services\\Cookies\\CookiePage';
    if (!class_exists($service) || !method_exists($service, 'pageUrl') || !class_exists($page)) {
        return '';
    }
    foreach ($menu as $item) {
        if (is_array($item) && is_string($item['url'] ?? null) && $page::isLink($item['url'])) {
            return '';
        }
    }

    return $service::getInstance()->pageUrl();
}
}

if (!function_exists('meridian_tag_link_data')) {
/**
 * Name und Archiv-Slug eines Tags. Akzeptiert Tag-Arrays (`name`/`title`, `slug`) und reine Namen;
 * ohne Slug wird der Name wie im Router normalisiert (Links über den Namen führten bei eigenem Slug ins 404).
 *
 * @return array{name:string,slug:string}
 */
function meridian_tag_link_data(mixed $tag): array
{
    if (is_object($tag)) {
        $tag = (array) $tag;
    }
    $name = is_array($tag) ? trim((string) ($tag['name'] ?? $tag['title'] ?? '')) : trim((string) $tag);
    $slug = is_array($tag) ? trim((string) ($tag['slug'] ?? '')) : '';
    if ($slug === '' && $name !== '') {
        $slug = (new \CMS\Routing\ThemeArchiveRepository())->normalizeArchiveSlug($name);
    }

    return ['name' => $name, 'slug' => $slug];
}
}

if (!function_exists('meridian_document_title')) {
/**
 * Eindeutiger Dokumenttitel je URL statt überall nur des Website-Namens.
 *
 * Beiträge und Seiten übernehmen den vom Core aufgelösten Meta-Titel (inkl. Titel-Template
 * und Redaktions-Override); Archive, Suche und Fehlerseiten erhalten einen sprechenden Präfix.
 *
 * @param array<string, mixed> $context Template-Variablen (category, tag, author, title, currentPage, error_code)
 */
function meridian_document_title(string $siteTitle, array $context = []): string
{
    $separator = '|';
    try {
        $seo = \CMS\Services\SEOService::getInstance();
        $separator = trim((string) $seo->getTitleSeparator()) ?: '|';
        $payload = method_exists($seo, 'getCurrentSeoPayload') ? $seo->getCurrentSeoPayload() : [];
        $statusCode = http_response_code();
        if ((!is_int($statusCode) || $statusCode < 400)
            && in_array((string) ($payload['content_type'] ?? ''), ['post', 'page', 'request', 'home'], true)
            && trim((string) ($payload['title'] ?? '')) !== ''
        ) {
            return trim((string) $payload['title']);
        }
    } catch (\Throwable) {
    }

    $readName = static function (mixed $value): string {
        if (is_object($value)) {
            $value = (array) $value;
        }
        if (!is_array($value)) {
            return '';
        }
        return trim((string) ($value['name'] ?? $value['display_name'] ?? '')); // THEME-16: nie der Login-Name
    };

    $label = '';
    $statusCode = http_response_code();
    $path = meridian_site_relative_path();
    if (is_int($statusCode) && $statusCode === 404) {
        $label = meridian_t('theme.404.title');
    } elseif (!empty($context['error_code'])) {
        $label = meridian_t('theme.error.title_code', ['{code}' => (int) $context['error_code']]);
    } elseif (($name = $readName($context['category'] ?? null)) !== '') {
        $label = $name;
    } elseif (($name = $readName($context['tag'] ?? null)) !== '') {
        $label = $name;
    } elseif (($name = $readName($context['author'] ?? null)) !== '') {
        $label = $name;
    } elseif (is_string($context['title'] ?? null) && trim((string) $context['title']) !== '') {
        $label = trim((string) $context['title']);
    } elseif (preg_match('#^/(?:search|suche)$#', meridian_path_without_locale($path)) === 1) {
        $query = is_string($_GET['q'] ?? null) ? trim((string) $_GET['q']) : '';
        $label = $query !== '' ? meridian_t('theme.search.title_query', ['{query}' => mb_substr($query, 0, 80)]) : meridian_t('theme.search.heading');
    } elseif (preg_match('#^/blog$#', meridian_path_without_locale($path)) === 1) {
        $label = meridian_t('theme.nav.blog');
    }

    if ($label === '') {
        return $siteTitle;
    }

    $pageNumber = (int) ($context['currentPage'] ?? 0);
    if ($pageNumber > 1) {
        $label .= ' – ' . meridian_t('theme.pagination.page_n', ['{page}' => $pageNumber]);
    }

    return $label . ' ' . $separator . ' ' . $siteTitle;
}
}

// ─── Übersichtsseiten /sitemap und /authors (THEME-02, seit 1.2.0) ───────────

if (!function_exists('meridian_site_relative_path')) {
/**
 * Pfad einer Adresse (ohne Angabe: der Anfrage) relativ zur Website, mit führendem und ohne abschließenden Schrägstrich. Bei
 * einer Installation im Unterordner (SITE_URL `https://host/cms`) entfällt dessen Pfad: `/cms/en/sitemap` → `/en/sitemap`.
 * Vergleiche mit festen Pfaden (`/sitemap`, `/blog`) trafen dort sonst nie zu.
 */
function meridian_site_relative_path(?string $url = null): string
{
    $path = (string) (parse_url((string) ($url ?? ($_SERVER['REQUEST_URI'] ?? '/')), PHP_URL_PATH) ?: '/');
    $sitePath = defined('SITE_URL') ? rtrim((string) (parse_url((string) SITE_URL, PHP_URL_PATH) ?? ''), '/') : '';
    if ($sitePath !== '' && ($path === $sitePath || str_starts_with($path, $sitePath . '/'))) {
        $path = substr($path, strlen($sitePath));
    }

    return '/' . trim($path, '/');
}
}

if (!function_exists('meridian_path_without_locale')) {
/** Pfad ohne Sprachpräfix (`/en/blog`, `/fr/blog` → `/blog`). */
function meridian_path_without_locale(string $path): string
{
    try {
        return (string) (\CMS\Services\ContentLocalizationService::getInstance()->resolveRequestContext($path)['base_uri'] ?? $path);
    } catch (\Throwable) {
        return preg_replace('#^/en(?=/|$)#', '', $path) ?: '/';
    }
}
}

if (!function_exists('meridian_overview_page_label')) {
/**
 * Seitentitel der Übersichtsseiten des Routers ohne eigenen Inhalt (`/sitemap`, `/authors` bzw. `/autoren`, auch unter
 * `/en/`); '' für alle anderen Pfade.
 */
function meridian_overview_page_label(?string $path = null): string
{
    $path = meridian_path_without_locale(meridian_site_relative_path($path));
    if ($path === '/sitemap') {
        return meridian_t('theme.sitemap.title');
    }
    if (in_array($path, ['/authors', '/autoren'], true)) {
        return meridian_t('theme.authors.title');
    }

    return '';
}
}

if (!function_exists('meridian_overview_page_title')) {
/**
 * Filter `page_title`: „Seitenübersicht | Seitenname“ bzw. „Autorinnen und Autoren | Seitenname“ statt nur des Seitennamens.
 */
function meridian_overview_page_title(string $title): string
{
    $statusCode = http_response_code();
    if (is_int($statusCode) && $statusCode >= 400) {
        return $title;
    }
    $label = meridian_overview_page_label();
    if ($label === '' || str_starts_with($title, $label)) {
        return $title;
    }
    $separator = '|';
    try {
        $separator = trim((string) \CMS\Services\SEOService::getInstance()->getTitleSeparator()) ?: '|';
    } catch (\Throwable) {
    }

    return $label . ' ' . $separator . ' ' . $title;
}
}

if (!function_exists('meridian_localized_site_path')) {
/** Pfad einer Seite oder Übersicht in der Seitensprache (`/impressum`, englisch `/en/imprint`). */
function meridian_localized_site_path(string $slug, ?string $locale = null): string
{
    $locale = $locale ?? meridian_current_request_locale();
    $segments = array_filter(explode('/', trim($slug, '/')), static fn (string $segment): bool => $segment !== '');
    $path = '/' . implode('/', array_map('rawurlencode', $segments));

    return rtrim((string) SITE_URL, '/') . (in_array($locale, ['', 'de'], true) ? '' : '/' . $locale) . ($path === '/' ? '/' : $path);
}
}

if (!function_exists('meridian_html_sitemap_pages')) {
/**
 * Veröffentlichte Seiten für `/sitemap` in der Seitensprache (sonst nur Seiten mit Fassung in dieser Sprache, wie die
 * XML-Sitemap). Eine Abfrage ohne Inhaltsspalten.
 *
 * @return list<array{title: string, url: string}>
 */
function meridian_html_sitemap_pages(int $limit = 500): array
{
    $locale = meridian_current_request_locale();
    $limit = max(1, min(2000, $limit));
    try {
        $db = \CMS\Database::instance();
        $localization = \CMS\Services\ContentLocalizationService::getInstance();
        $columns = \CMS\Services\Content\Translation\EnglishTextReader::columns('page', 'pg', ['title', 'slug']);
        $where = \CMS\Services\Content\Translation\EnglishTextReader::pageTextSql('pg', $locale);
        $rows = $db->get_results(
            "SELECT pg.id, {$columns} FROM {$db->getPrefix()}pages pg WHERE " . cms_post_publication_where('pg') . " AND {$where} ORDER BY pg.title ASC LIMIT {$limit}"
        ) ?: [];
        // 4.6.1: Seiten, die der Filter `cms_content_access_decision` ganz verbirgt, fehlen auch hier.
        $rows = function_exists('cms_content_access_rows') ? cms_content_access_rows($rows, 'page') : $rows;
        $localization->primeTranslations('page', array_map(static fn (object $row): int => (int) $row->id, $rows), $locale);
    } catch (\Throwable) {
        return [];
    }

    $items = [];
    foreach ($rows as $row) {
        $data = $localization->localizePage((array) $row, $locale);
        $slug = $localization->resolveLocalizedSlug($data, $locale);
        if (trim($slug) === '') {
            continue;
        }
        $title = (string) ($data['title'] ?? '');
        $items[] = ['title' => trim($title) !== '' ? trim($title) : $slug, 'url' => meridian_localized_site_path($slug, $locale)];
    }

    return $items;
}
}

if (!function_exists('meridian_html_sitemap_posts')) {
/**
 * Neueste veröffentlichte Beiträge für `/sitemap` (Titel, Adresse, Datum), eine Abfrage ohne Inhaltsspalten.
 *
 * @return list<array{title: string, url: string, date: string}>
 */
function meridian_html_sitemap_posts(int $limit = 100): array
{
    $locale = meridian_current_request_locale();
    $limit = max(1, min(1000, $limit));
    try {
        $db = \CMS\Database::instance();
        $rows = $db->get_results(
            'SELECT p.id, ' . \CMS\Services\Content\Translation\EnglishTextReader::columns('post', 'p', ['title', 'slug']) . ", p.published_at, p.created_at
             FROM {$db->getPrefix()}posts p
             WHERE " . cms_post_publication_where('p') . ' AND ' . meridian_post_locale_availability_expression('p') . "
             ORDER BY COALESCE(p.published_at, p.created_at) DESC
             LIMIT {$limit}"
        ) ?: [];
    } catch (\Throwable) {
        return [];
    }

    $items = [];
    foreach (meridian_localize_post_rows(array_map(static fn (object $row): array => (array) $row, $rows), $locale) as $data) {
        $title = (string) ($data['title'] ?? '');
        $items[] = [
            'title' => trim($title),
            'url' => meridian_post_url($data),
            'date' => (string) ($data['published_at'] ?? $data['created_at'] ?? ''),
        ];
    }

    return $items;
}
}

if (!function_exists('meridian_authors_index')) {
/**
 * Autorinnen und Autoren mit veröffentlichten Beiträgen in der Seitensprache für `/authors`: Anzeigename (nie der
 * Login-Name), Zahl der Beiträge und Profiladresse `/author/user-<id>`. Eine Abfrage.
 *
 * @return list<array{id: int, name: string, count: int, url: string}>
 */
function meridian_authors_index(int $limit = 500): array
{
    $locale = meridian_current_request_locale();
    $limit = max(1, min(2000, $limit));
    try {
        $db = \CMS\Database::instance();
        $prefix = $db->getPrefix();
        $rows = $db->get_results(
            "SELECT u.id, u.display_name, COUNT(p.id) AS post_count
             FROM {$prefix}posts p
             INNER JOIN {$prefix}users u ON u.id = p.author_id
             WHERE " . cms_post_publication_where('p') . ' AND ' . meridian_post_locale_availability_expression('p') . "
               AND COALESCE(u.status, 'active') <> 'banned'
             GROUP BY u.id, u.display_name
             ORDER BY post_count DESC, u.display_name ASC
             LIMIT {$limit}"
        ) ?: [];
    } catch (\Throwable) {
        return [];
    }

    $defaultAuthor = meridian_t('theme.post.default_author');
    $items = [];
    foreach ($rows as $row) {
        $id = (int) ($row->id ?? 0);
        if ($id <= 0) {
            continue;
        }
        $name = trim((string) ($row->display_name ?? ''));
        $items[] = [
            'id' => $id,
            'name' => $name !== '' ? $name : $defaultAuthor,
            'count' => (int) ($row->post_count ?? 0),
            'url' => meridian_localized_site_path('author/user-' . $id, $locale),
        ];
    }

    return $items;
}
}

if (!function_exists('meridian_current_request_locale')) {
function meridian_current_request_locale(): string
{
    try {
        $requestPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
        $context = \CMS\Services\ContentLocalizationService::getInstance()->resolveRequestContext($requestPath);

        return (string) ($context['locale'] ?? 'de');
    } catch (\Throwable $e) {
        return 'de';
    }
}

/**
 * Theme-Text in der Request-Sprache (/en/… → en), Schlüssel aus CMS/lang/<locale>.yaml.
 *
 * @param array<string, string|int> $params Platzhalter, z. B. ['{count}' => 3]
 * @param string|null $locale Sprache ausdrücklich (z. B. 'de' für den Vergleich mit der deutschen Vorgabe), sonst die Request-Sprache
 */
function meridian_t(string $key, array $params = [], ?string $locale = null): string
{
    static $requestLocale = null;
    $requestLocale ??= meridian_current_request_locale();

    try {
        return \CMS\Services\TranslationService::getInstance()->translate($key, 'default', array_map('strval', $params), $locale ?? $requestLocale);
    } catch (\Throwable) {
        return $key;
    }
}

function meridian_auth_path(string $page = 'login', ?string $locale = null): string
{
    try {
        if (class_exists('\CMS\Services\CmsAuthPageService')) {
            return \CMS\Services\CmsAuthPageService::getInstance()->getPublicPath($page, $locale ?? meridian_current_request_locale());
        }
    } catch (\Throwable $e) {
    }

    return match (strtolower(trim($page))) {
        'register' => '/cms-register',
        'forgot-password' => '/cms-password-forgot',
        default => '/cms-login',
    };
}

function meridian_auth_url(string $page = 'login', array $query = [], ?string $locale = null): string
{
    $path = meridian_auth_path($page, $locale);
    if ($query !== []) {
        $path .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    return rtrim((string) SITE_URL, '/') . $path;
}

if (!function_exists('meridian_newsletter_url')) {
/**
 * Anmeldeseite des Newsletter-Moduls in der Seitensprache (`/newsletter`, englisch `/en/newsletter`, THEME-20).
 */
function meridian_newsletter_url(?string $locale = null): string
{
    $locale = $locale ?? meridian_current_request_locale();

    return rtrim((string) SITE_URL, '/') . (in_array($locale, ['', 'de'], true) ? '' : '/' . $locale) . '/newsletter';
}
}

/**
 * Helper: Eingeloggter Benutzer?
 */
function meridian_is_logged_in(): bool
{
    try {
        return \CMS\Auth::instance()->isLoggedIn();
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * Helper: Flash-Message
 */
function meridian_get_flash(): ?array
{
    if (session_status() === PHP_SESSION_NONE) {
        return null;
    }
    // Check various keys
    foreach (['success', 'error', 'info', 'warning'] as $type) {
        if (isset($_SESSION[$type])) {
            $msg = $_SESSION[$type];
            unset($_SESSION[$type]);
            return ['type' => $type, 'message' => $msg];
        }
    }
    return null;
}

/**
 * Zielpfad für bereits eingeloggte Benutzer bestimmen.
 */
function meridian_logged_in_redirect_path(): string
{
    try {
        $user = \CMS\Auth::instance()->getCurrentUser();
        $role = strtolower((string)($user->role ?? $user['role'] ?? ''));

        if ($role === 'admin') {
            return '/admin';
        }
    } catch (\Throwable $e) {
    }

    return '/member';
}

/**
 * Account-Zielpfad für Header-/Navigation-Links bestimmen.
 */
function meridian_account_path(): string
{
    try {
        $user = \CMS\Auth::instance()->getCurrentUser();
        $role = strtolower((string)($user->role ?? $user['role'] ?? ''));

        if ($role === 'admin') {
            return '/admin';
        }
    } catch (\Throwable $e) {
    }

    return '/member/profile';
}


/**
 * ThemeCustomizer-Wert sicher auslesen
 */
function meridian_setting(string $section, string $key, mixed $default = null): mixed
{
    try {
        return \CMS\Services\ThemeCustomizer::instance()->get($section, $key, $default);
    } catch (\Throwable $e) {
        return $default;
    }
}

/**
 * Text aus dem Customizer in der Seitensprache (Audit 4.2 AP-14.5): Eingegebene Texte bleiben unverändert. Steht dort noch die
 * deutsche Vorgabe (Wert des Sprachschlüssels in lang/de.yaml), kommt der Text aus dem Schlüssel in der Sprache der Seite.
 */
if (!function_exists('meridian_setting_text')) {
function meridian_setting_text(string $section, string $key, string $langKey): string
{
    $localized = meridian_t($langKey);
    $value = meridian_setting($section, $key, $localized);
    if (!is_string($value)) {
        return $localized;
    }
    $german = meridian_t($langKey, [], 'de');

    return ($german !== '' && $german !== $langKey && trim($value) === $german) ? $localized : $value;
}
}

if (!function_exists('meridian_localized_url')) {
/**
 * Audit 4.3.6 (THEME-11, CORE-04): Absolute URL eines internen Ziels in der Sprache der Seite (`/blog` → `/en/blog` auf englischen
 * Seiten). Query und Anker bleiben erhalten; bereits präfixierte Pfade werden nicht doppelt präfixiert.
 */
function meridian_localized_url(string $path = '/', ?string $locale = null): string
{
    $locale ??= meridian_current_request_locale();
    $suffix = '';
    $cut = strcspn($path, '?#');
    if ($cut < strlen($path)) {
        $suffix = substr($path, $cut);
        $path = substr($path, 0, $cut);
    }
    $path = '/' . ltrim($path, '/');

    try {
        $path = \CMS\Services\ContentLocalizationService::getInstance()->buildLocalizedPath($path, $locale);
    } catch (\Throwable) {
        if ($locale !== '' && $locale !== 'de') {
            $path = '/' . $locale . ($path === '/' ? '' : $path);
        }
    }

    return rtrim((string) SITE_URL, '/') . ($path === '/' ? '/' : $path) . $suffix;
}
}

if (!function_exists('meridian_menu_item_localize')) {
/**
 * Audit 4.3.6 (THEME-11, CORE-04/F8-6): Standard-Menüeinträge des Themes in der Seitensprache. Nur Einträge mit `locale_prefix`
 * (gesetzt von seedDefaultMenus() neuer Installationen) erhalten das Sprachpräfix, und nur relative Pfade (`/…`); `label_key`
 * liefert den Text aus dem Sprachschlüssel. Im Menü-Editor gespeicherte Einträge tragen diese Merkmale nicht und bleiben unverändert.
 *
 * @param array<string,mixed> $item
 * @return array<string,mixed>
 */
function meridian_menu_item_localize(array $item, ?string $locale = null): array
{
    if (!empty($item['locale_prefix'])) {
        foreach (['url', 'href'] as $field) {
            $url = (string) ($item[$field] ?? '');
            if ($url === '' || !str_starts_with($url, '/') || str_starts_with($url, '//')) {
                continue;
            }
            if (in_array(trim((string) parse_url($url, PHP_URL_PATH), '/'), ['impressum', 'datenschutz', 'about'], true)) {
                // Optionale Seite: Sprachfassung, sonst die deutsche Seite; ohne Seite bleibt das Ziel (footer.php blendet es aus).
                $item[$field] = meridian_localized_page_url($url) ?? $url;
                continue;
            }
            $item[$field] = meridian_localized_url($url, $locale);
        }
    }
    $labelKey = trim((string) ($item['label_key'] ?? ''));
    if ($labelKey !== '') {
        $label = meridian_t($labelKey, [], $locale);
        if ($label !== '' && $label !== $labelKey) {
            $item['label'] = $label;
        }
    }
    if (is_array($item['children'] ?? null)) {
        $item['children'] = array_map(
            static fn ($child) => is_array($child) ? meridian_menu_item_localize($child, $locale) : $child,
            $item['children']
        );
    }

    return $item;
}
}

if (!function_exists('meridian_auth_menu_target')) {
/**
 * Audit 4.3.6 (REFS-20): 'login' bzw. 'register', wenn ein Menüziel auf die Anmelde- oder Registrierungsseite zeigt (mit oder
 * ohne Sprachpräfix, CMS- oder Legacy-Pfad), sonst null. header.php gibt diese Links selbst aus und blendet solche Menüeinträge aus.
 */
function meridian_auth_menu_target(string $url): ?string
{
    $path = (string) (parse_url(trim($url), PHP_URL_PATH) ?? '');
    if ($path === '') {
        return null;
    }
    $sitePath = rtrim((string) (parse_url((string) SITE_URL, PHP_URL_PATH) ?? ''), '/');
    if ($sitePath !== '' && str_starts_with($path, $sitePath . '/')) {
        $path = substr($path, strlen($sitePath));
    }
    try {
        $path = (string) (\CMS\Services\ContentLocalizationService::getInstance()->resolveRequestContext($path)['base_uri'] ?? $path);
    } catch (\Throwable) {
    }
    $path = '/' . trim($path, '/');

    foreach (['login' => ['/cms-login', '/login'], 'register' => ['/cms-register', '/register']] as $page => $paths) {
        $paths[] = '/' . trim(meridian_auth_path($page, 'de'), '/');
        if (in_array($path, $paths, true)) {
            return $page;
        }
    }

    return null;
}
}

if (!function_exists('meridian_localized_page_url')) {
/**
 * Audit 4.3.6 (THEME-11): URL einer optionalen Seite (/impressum, /datenschutz, /about, /agb …) bzw. von /contact in der Seitensprache.
 * Auf deutschen Seiten wie bisher (meridian_default_link_available()). Auf anderen Sprachen die Sprachfassung, wenn die Seite eine
 * hat, sonst die deutsche Seite (Rechtsseiten bleiben erreichbar, kein Link ins 404); null ohne veröffentlichte Seite.
 *
 * @param bool $checked Existenz bereits geprüft (meridian_footer_fallback_links())
 */
function meridian_localized_page_url(string $path, bool $checked = false): ?string
{
    static $cache = [];

    $path = '/' . trim($path, '/');
    $locale = meridian_current_request_locale();
    $siteUrl = rtrim((string) SITE_URL, '/');
    if ($locale === '' || $locale === 'de') {
        return ($checked || meridian_default_link_available($path)) ? $siteUrl . $path : null;
    }
    $slug = trim($path, '/');
    if (!in_array($slug, ['impressum', 'datenschutz', 'about', 'ueber-uns', 'ueber', 'agb'], true)) {
        return meridian_localized_url($path, $locale);
    }

    $key = $locale . ':' . $slug;
    if (!array_key_exists($key, $cache)) {
        $cache[$key] = null;
        try {
            $pages = \CMS\PageManager::instance();
            $page = $pages->getPageBySlug($slug, $locale);
            if ($page !== null && cms_post_is_publicly_visible($page)) {
                $cache[$key] = $pages->pageMatchesLocaleAvailability($page, $locale)
                    ? meridian_localized_url('/' . (trim((string) ($page['slug_' . $locale] ?? '')) ?: (string) $page['slug']), $locale)
                    : $siteUrl . '/' . (string) $page['slug'];
            }
        } catch (\Throwable) {
            $cache[$key] = null;
        }
    }

    return $cache[$key];
}
}

if (!function_exists('meridian_feed_url')) {
/**
 * Audit 4.3.6 (THEME-19): Feed-URL für Symbole im Seitenrahmen; dieselbe Prüfung wie die Feed-Links im Kopf (outputMetaTags).
 * Null, wenn die Feeds abgeschaltet sind; auf Seiten in anderen Sprachen der Sprach-Feed (?lang=en), sofern Sprach-Feeds an sind.
 */
function meridian_feed_url(): ?string
{
    try {
        $feedSettings = \CMS\Services\SettingsService::getInstance()->getGroup('feeds');
    } catch (\Throwable) {
        $feedSettings = [];
    }
    if (array_key_exists('enabled', $feedSettings) && !filter_var($feedSettings['enabled'], FILTER_VALIDATE_BOOLEAN)) {
        return null;
    }

    $url = rtrim((string) SITE_URL, '/') . '/feed';
    $locale = meridian_current_request_locale();
    $languageFeeds = !array_key_exists('language_feeds', $feedSettings) || filter_var($feedSettings['language_feeds'], FILTER_VALIDATE_BOOLEAN);
    try {
        $contentLocales = \CMS\Services\ContentLocalizationService::getInstance()->getContentLocales();
    } catch (\Throwable) {
        $contentLocales = [];
    }
    if ($languageFeeds && $locale !== 'de' && in_array($locale, $contentLocales, true)) {
        $url .= '?' . http_build_query(['lang' => $locale], '', '&', PHP_QUERY_RFC3986);
    }

    return $url;
}
}

if (!function_exists('meridian_localize_post_rows')) {
/**
 * Audit 4.3.6 (CORE-04): Beitragszeilen in der Sprache der Seite (Titel, Auszug, Inhalt und Slug aus den *_en-Feldern über
 * ContentLocalizationService::localizePost()). Auf deutschen Seiten unverändert.
 *
 * Danach wirken die Zugriffsregeln (CMS 4.6.1): Gesperrter Text ist leer, `access_state` nennt den Zustand, verborgene Beiträge fehlen.
 * Jede Beitragsliste dieses Themes läuft deshalb hier durch.
 *
 * @template T of array<string,mixed>|object
 * @param list<T> $rows
 * @return list<T>
 */
function meridian_localize_post_rows(array $rows, ?string $locale = null): array
{
    $rows = meridian_translate_post_rows($rows, $locale ?? meridian_current_request_locale());

    return function_exists('cms_content_access_rows') ? cms_content_access_rows($rows, 'post') : $rows;
}
}

if (!function_exists('meridian_post_list_where')) {
/** Bedingung „steht in Listen“: veröffentlicht, dazu verborgene Beiträge, die die angemeldete Person lesen darf (CMS 4.6.1). */
function meridian_post_list_where(string $alias = 'p'): string
{
    if (function_exists('cms_content_access_list_sql')) {
        return cms_content_access_list_sql($alias, 'post');
    }

    return function_exists('cms_post_publication_where') ? cms_post_publication_where($alias) : "{$alias}.status = 'published'";
}
}

if (!function_exists('meridian_post_access_columns')) {
/** Spalten für die Zugriffsregeln (CMS 4.6.1) hinter einer eigenen Spaltenliste, mit führendem Komma; sonst ''. */
function meridian_post_access_columns(string $alias = 'p'): string
{
    return function_exists('cms_content_access_columns_sql') ? cms_content_access_columns_sql($alias, 'post') : '';
}
}

if (!function_exists('meridian_post_list_from')) {
/**
 * `FROM`-Quelle einer Beitragsliste mit dem Alias `p`. Darf die Person verborgene Beiträge lesen (CMS 4.6.1), stellt sie die Liste aus
 * beiden Teilen zusammen: Nur je Status gibt der Index die Reihenfolge vor.
 *
 * @param string $filter weitere Bedingungen für den Alias `p`, ohne Platzhalter
 * @param string $order Reihenfolge für den Alias `p`
 */
function meridian_post_list_from(string $filter, string $order, int $limit): string
{
    $posts = \CMS\Database::instance()->getPrefix() . 'posts p';
    $hidden = function_exists('cms_content_access_hidden') ? cms_content_access_hidden('post') : [];
    if ($hidden === []) {
        return $posts;
    }
    $part = static fn (string $where): string => "SELECT part.id FROM (SELECT p.id FROM {$posts} WHERE {$where} AND {$filter} ORDER BY {$order} LIMIT {$limit}) part";

    return '(' . $part(cms_post_publication_where('p')) . ' UNION ALL ' . $part('p.id IN (' . implode(', ', $hidden) . ')') . ") pick JOIN {$posts} ON p.id = pick.id";
}
}

if (!function_exists('meridian_access_badge')) {
/**
 * Kennzeichen an Karten von Beiträgen, deren Text die Person nicht lesen darf (CMS 4.6.1); sonst ''.
 *
 * @param array<string,mixed>|object $post
 */
function meridian_access_badge(array|object $post): string
{
    $html = function_exists('cms_content_access_badge') ? cms_content_access_badge($post, meridian_current_request_locale()) : '';

    return $html === '' ? '' : str_replace('<span class="cms-access-badge"', '<span class="meridian-access-badge cms-access-badge"', $html) . ' ';
}
}

if (!function_exists('meridian_translate_post_rows')) {
/**
 * Sprachfassung für meridian_localize_post_rows(), ohne Zugriffsregeln.
 *
 * @template T of array<string,mixed>|object
 * @param list<T> $rows
 * @return list<T>
 */
function meridian_translate_post_rows(array $rows, string $locale): array
{
    if ($locale === '' || $locale === 'de') {
        return $rows;
    }

    try {
        $localization = \CMS\Services\ContentLocalizationService::getInstance();
    } catch (\Throwable) {
        return $rows;
    }
    if (method_exists($localization, 'primeTranslations')) {
        // Sprachfassungen der Liste in einer Abfrage statt je Zeile (4.4.0).
        $localization->primeTranslations('post', array_map(static fn (mixed $row): int => (int) (is_object($row) ? ($row->id ?? 0) : (((array) $row)['id'] ?? 0)), $rows), $locale);
    }

    return array_map(static function ($row) use ($localization, $locale) {
        if (is_object($row)) {
            return (object) $localization->localizePost(get_object_vars($row), $locale);
        }

        return is_array($row) ? $localization->localizePost($row, $locale) : $row;
    }, $rows);
}
}

if (!function_exists('meridian_archive_head')) {
/**
 * Audit 4.3.6 (THEME-25): Kopfangaben der Archive (Startseite, /blog, Kategorie, Tag, Autor). Wird in header.php nach dem
 * Dokumenttitel vorbereitet und im Hook `head` (outputMetaTags) ausgegeben:
 *
 * - Meta-Beschreibung aus der Kategorie-/Tag-Beschreibung bzw. der Autor-Bio (sonst ein Sprachtext) über SEOService::setRequestMeta();
 *   /blog und Startseite behalten die unter SEO gepflegte Beschreibung und erhalten nur ohne sie den Sprachtext.
 * - hreflang de/en/x-default auf der ersten Seite ohne Suchbegriff, wenn die Gegenseite existiert. Für Kategorien und Tags gilt
 *   die Gegenseite als vorhanden, wenn die gecachte Archiv-Übersicht der anderen Sprache sie führt (keine zusätzliche Abfrage
 *   im Dauerbetrieb); /blog, Startseite und Autorenseiten gibt es in jeder Sprache.
 * - og:locale und rel prev/next (Parameter `page` wie die Paginierung der Archive).
 *
 * @param array<string,mixed>|null $prepare Kontext aus header.php (title, category, tag, author, currentPage, totalPages, isOverview)
 * @return array<string,mixed> vorbereitete Angaben (leer außerhalb der Archive)
 */
function meridian_archive_head(?array $prepare = null): array
{
    static $head = [];
    if ($prepare === null) {
        return $head;
    }
    $head = [];

    $status = http_response_code();
    if ((is_int($status) && $status >= 400) || !empty($GLOBALS['post']) || !empty($GLOBALS['page']) || !empty($prepare['error_code'])) {
        return $head;
    }

    $read = static fn (mixed $value): array => is_object($value) ? get_object_vars($value) : (is_array($value) ? $value : []);
    $category = $read($prepare['category'] ?? null);
    $tag = $read($prepare['tag'] ?? null);
    $author = $read($prepare['author'] ?? null);
    $isOverview = !empty($prepare['isOverview']);
    $locale = meridian_current_request_locale();
    $requestPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
    $sitePath = rtrim((string) (parse_url((string) SITE_URL, PHP_URL_PATH) ?? ''), '/');
    if ($sitePath !== '' && str_starts_with($requestPath, $sitePath)) {
        $requestPath = substr($requestPath, strlen($sitePath)) ?: '/';
    }
    try {
        $localization = \CMS\Services\ContentLocalizationService::getInstance();
        $basePath = (string) ($localization->resolveRequestContext($requestPath)['base_uri'] ?? $requestPath);
        $contentLocales = $localization->getContentLocales();
    } catch (\Throwable) {
        return $head;
    }
    $basePath = '/' . trim($basePath, '/');

    $type = '';
    if (!$isOverview && trim((string) ($category['slug'] ?? '')) !== '') {
        $type = 'category';
    } elseif (!$isOverview && trim((string) ($tag['slug'] ?? '')) !== '') {
        $type = 'tag';
    } elseif ((int) ($author['id'] ?? 0) > 0) {
        $type = 'author';
    } elseif ($basePath === '/blog') {
        $type = 'blog';
    } elseif ($basePath === '/') {
        $type = 'home';
    }
    if ($type === '') {
        return $head;
    }

    $siteName = defined('SITE_NAME') ? (string) SITE_NAME : '365CMS';
    $name = match ($type) {
        'category' => trim((string) ($category['name'] ?? '')),
        'tag' => trim((string) ($tag['name'] ?? '')),
        'author' => trim((string) ($author['display_name'] ?? $author['name'] ?? '')),
        default => $siteName,
    };
    $description = match ($type) {
        'category' => trim((string) ($category['description'] ?? '')),
        'tag' => trim((string) ($tag['description'] ?? '')),
        'author' => trim((string) ($author['bio'] ?? '')),
        default => '',
    };
    if ($type === 'author' && $description !== '' && class_exists('\\CMS\\Services\\EditorService')) {
        // Die Bio kann Editor.js-JSON sein (author.php rendert sie ebenso).
        try {
            // Nur Text für die Meta-Beschreibung: zählt nicht als Editor-Inhalt der Seite (PERF-25).
            $render = static fn (): string => (string) \CMS\Services\EditorService::getInstance()->renderContent($description);
            $description = method_exists('\\CMS\\Services\\EditorJsRenderer', 'withoutContentMark') ? \CMS\Services\EditorJsRenderer::withoutContentMark($render) : $render();
        } catch (\Throwable) {
        }
    }
    $description = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($description), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    $seo = null;
    try {
        $seo = \CMS\Services\SEOService::getInstance();
    } catch (\Throwable) {
    }
    if (in_array($type, ['blog', 'home'], true) && $seo !== null) {
        $configured = $type === 'home' ? trim($seo->getHomepageDescription('')) : '';
        if ($configured === '') {
            $configured = trim($seo->getMetaDescription(''));
        }
        if ($configured !== '') {
            $description = '';
            $name = '';
        }
    }
    if ($name !== '' && $description === '') {
        $description = meridian_t('theme.archive.meta_' . $type, ['{name}' => $name, '{site}' => $siteName]);
    }
    if ($description !== '' && $seo !== null) {
        // Ohne `title` (außer auf der Startseite, deren Titel unter SEO gepflegt wird): der Filter `page_title` bleibt unberührt.
        $title = trim((string) ($prepare['title'] ?? ''));
        $seo->setRequestMeta(array_filter([
            'title' => $type === 'home' ? $title : '',
            'description' => mb_substr($description, 0, 300),
            'og_title' => $title,
            'twitter_title' => $title,
        ], static fn (string $value): bool => $value !== ''));
    }

    $head['og_locale'] = \CMS\Services\Content\Translation\LocaleRegistry::ogLocale($locale);

    $query = is_string($_GET['q'] ?? null) ? trim((string) $_GET['q']) : '';
    $currentPage = max(1, (int) ($prepare['currentPage'] ?? 1));
    $totalPages = max(1, (int) ($prepare['totalPages'] ?? 1));
    $hreflangEnabled = meridian_option('seo_technical_hreflang_enabled', '1') !== '0';
    $locales = array_values(array_unique(array_merge(['de'], $contentLocales)));
    if ($hreflangEnabled && $query === '' && $currentPage === 1 && in_array($locale, $locales, true) && count($locales) > 1) {
        $alternates = [];
        foreach ($locales as $targetLocale) {
            $url = match ($type) {
                'category', 'tag' => meridian_archive_alternate_url($type, $type === 'category' ? $category : $tag, $locale, $targetLocale),
                default => meridian_localized_url($basePath, $targetLocale),
            };
            // Fehlt das Archiv in einer Sprache, nennen die übrigen einander weiter (4.4.0, mehr als zwei Sprachen).
            if ($url !== null) {
                $alternates[\CMS\Services\Content\Translation\LocaleRegistry::languageTag($targetLocale)] = $url;
            }
        }
        if (isset($alternates['de']) && count($alternates) > 1) {
            $alternates['x-default'] = $alternates['de'];
            $head['alternates'] = $alternates;
        }
    }

    // rel prev/next nur mit „Pagination-SEO“ (SEO → Technisches SEO, wie der Canonical mit Seitenparameter).
    if ($totalPages > 1 && meridian_option('seo_technical_pagination_rel', '1') !== '0') {
        $params = $query !== '' ? ['q' => $query] : [];
        $pageUrl = static function (int $page) use ($basePath, $params, $locale): string {
            $pageParams = $page > 1 ? $params + ['page' => $page] : $params;
            return meridian_localized_url($basePath, $locale) . ($pageParams !== [] ? '?' . http_build_query($pageParams, '', '&', PHP_QUERY_RFC3986) : '');
        };
        if ($currentPage > 1) {
            $head['prev'] = $pageUrl(min($currentPage - 1, $totalPages));
        }
        if ($currentPage < $totalPages) {
            $head['next'] = $pageUrl($currentPage + 1);
        }
    }

    return $head;
}
}

if (!function_exists('meridian_archive_alternate_url')) {
/**
 * Audit 4.3.6 (THEME-25): URL eines Kategorie- oder Tag-Archivs in einer anderen Sprache oder null, wenn es dort keine
 * veröffentlichten Beiträge hat (Archiv antwortet mit 404). Grundlage ist die gecachte Archiv-Übersicht des Cores.
 *
 * @param array<string,mixed> $archive Kategorie- bzw. Tag-Daten des Routers (slug, slug_de, slug_en)
 */
function meridian_archive_alternate_url(string $type, array $archive, string $currentLocale, string $targetLocale): ?string
{
    $slugDe = trim((string) ($archive['slug_de'] ?? ''));
    if ($slugDe === '') {
        return null;
    }
    $slugEn = trim((string) ($archive['slug_en'] ?? ''));
    $targetSlug = \CMS\Services\Content\Translation\TermTranslationService::getInstance()->slug($type, (int) ($archive['id'] ?? 0), $targetLocale, $slugDe, $slugEn);
    if ($targetLocale !== $currentLocale) {
        try {
            $repository = new \CMS\Routing\ThemeArchiveRepository();
            $expression = meridian_post_locale_availability_expression('p', $targetLocale);
            $items = $type === 'category'
                ? $repository->getPublishedCategoryOverview($targetLocale, $expression)
                : $repository->getPublishedTagOverview($targetLocale, $expression);
        } catch (\Throwable) {
            return null;
        }
        $found = false;
        foreach ($items as $item) {
            if ((string) ($item['slug'] ?? '') === $targetSlug && (int) ($item['count'] ?? 0) > 0) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            return null;
        }
    }

    return cms_get_archive_url($type, $targetSlug, $targetLocale);
}
}

if (!function_exists('meridian_archive_head_tags')) {
/**
 * Audit 4.3.6 (THEME-25): HTML der vorbereiteten Archiv-Kopfangaben (hreflang, og:locale, rel prev/next).
 */
function meridian_archive_head_tags(): string
{
    $head = meridian_archive_head();
    if ($head === []) {
        return '';
    }
    $esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $lines = [];
    foreach ((array) ($head['alternates'] ?? []) as $hreflang => $url) {
        $lines[] = '<link rel="alternate" hreflang="' . $esc((string) $hreflang) . '" href="' . $esc((string) $url) . '">';
    }
    if (($head['og_locale'] ?? '') !== '') {
        $lines[] = '<meta property="og:locale" content="' . $esc((string) $head['og_locale']) . '">';
    }
    foreach (['prev', 'next'] as $rel) {
        if (($head[$rel] ?? '') !== '') {
            $lines[] = '<link rel="' . $rel . '" href="' . $esc((string) $head[$rel]) . '">';
        }
    }

    return $lines !== [] ? implode("\n", $lines) . "\n" : '';
}
}

/**
 * Sidebar in Listen-Ansichten: Customizer „Layout → Inhalts-Layout" (full_width = ohne Sidebar).
 * Ein früher gespeichertes layout.show_sidebar = false gilt weiter.
 */
function meridian_show_sidebar(): bool
{
    if ((string) meridian_setting('layout', 'content_layout', 'with_sidebar') === 'full_width') {
        return false;
    }

    return (bool) meridian_setting('layout', 'show_sidebar', true);
}

function meridian_show_author(): bool
{
    return (bool) meridian_setting('blog', 'show_author', true);
}

function meridian_post_locale_availability_expression(string $alias = 'p', ?string $locale = null): string
{
    try {
        $localization = \CMS\Services\ContentLocalizationService::getInstance();

        // Indizierte Spalten has_locale_* des Kerns (mit gleichwertigem Fallback).
        return $localization->buildPostAvailabilitySql($alias, $localization->normalizeLocale($locale ?? meridian_current_request_locale()));
    } catch (\Throwable $e) {
        return '1=1';
    }
}

/**
 * @param array<int,array<string,mixed>> $rows
 * @return array<int,array<string,mixed>>
 */
function meridian_build_category_tree_rows(array $rows): array
{
    $byId = [];
    foreach ($rows as $row) {
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }

        $row['id'] = $id;
        $row['parent_id'] = (int) ($row['parent_id'] ?? 0);
        $row['post_count_direct'] = (int) ($row['post_count_direct'] ?? $row['post_count'] ?? 0);
        $byId[$id] = $row;
    }

    $byParent = [];
    foreach ($byId as $id => $row) {
        $parentId = (int) ($row['parent_id'] ?? 0);
        if ($parentId > 0 && !isset($byId[$parentId])) {
            $parentId = 0;
        }

        $byParent[$parentId][] = $id;
    }

    $flat = [];
    $walker = function (int $parentId, int $depth) use (&$walker, &$flat, $byParent, $byId): int {
        $branchTotal = 0;

        foreach ($byParent[$parentId] ?? [] as $categoryId) {
            if (!isset($byId[$categoryId])) {
                continue;
            }

            $row = $byId[$categoryId];
            $row['depth'] = $depth;
            $row['name_plain'] = (string) ($row['name'] ?? '');
            $row['name'] = str_repeat('— ', $depth) . (string) ($row['name'] ?? '');
            $index = count($flat);
            $flat[] = $row;
            $childrenTotal = $walker($categoryId, $depth + 1);
            $row['post_count'] = (int) ($row['post_count_direct'] ?? 0) + $childrenTotal;
            $flat[$index] = $row;
            $branchTotal += (int) $row['post_count'];
        }

        return $branchTotal;
    };

    $walker(0, 0);

    return $flat;
}

/**
 * Kategorie-Leiste: Holt Kategorien aus der DB
 *
 * @param int $limit 0 = alle
 */
function meridian_get_categories(int $limit = 0): array
{
    // Header, Kategorie-Leiste, Sidebar und Footer fragen die Liste mehrfach pro Seite ab:
    // je Request (und Sprachfilter) nur einmal berechnen.
    static $cache = [];

    try {
        $localeAvailability = meridian_post_locale_availability_expression('p');
        $cacheKey = md5($localeAvailability);
        if (!array_key_exists($cacheKey, $cache)) {
            $cache[$cacheKey] = meridian_load_categories($localeAvailability);
        }

        $cats = $cache[$cacheKey];

        return $limit > 0 ? array_slice($cats, 0, $limit) : $cats;
    } catch (\Throwable $e) {
        return [];
    }
}

/**
 * Lädt die Kategorien mit veröffentlichten Beiträgen (ohne Limit) für meridian_get_categories().
 */
function meridian_load_categories(string $localeAvailability): array
{
    try {
        $db = \CMS\Database::instance();
        $prefix = $db->getPrefix();
        $categories = $db->get_results(
            'SELECT id, name, ' . \CMS\Services\Content\Translation\EnglishTextReader::columns('category', '', ['slug']) . ", parent_id, sort_order
             FROM {$prefix}post_categories
             ORDER BY sort_order ASC, name ASC"
        ) ?: [];

        if ($categories === []) {
            return [];
        }

        // Audit 4.3.6 (CORE-04): unter /en der englische Slug (kanonische Archiv-URL).
        $locale = meridian_current_request_locale();
        $terms = \CMS\Services\Content\Translation\TermTranslationService::getInstance();
        $rows = array_map(static fn (object $category): array => $terms->localize('category', (array) $category, $locale), $categories);

        // Audit 4.2.0 (AP-12.1): Beitragszahlen aus dem gemeinsamen Übersichts-Cache des Cores (verworfen bei jeder Änderung an
        // Beiträgen und Kategorien, spätestens nach 10 Minuten oder zur nächsten geplanten Veröffentlichung) statt bei jedem
        // Seitenaufruf alle veröffentlichten Beiträge zu lesen.
        $counts = (new \CMS\Routing\ThemeArchiveRepository())->getPublishedCategoryPostCounts(
            meridian_current_request_locale(),
            $localeAvailability
        );
        foreach ($rows as &$row) {
            $row['post_count_direct'] = $counts[(int) ($row['id'] ?? 0)] ?? 0;
        }
        unset($row);

        return meridian_filter_category_tree_rows($rows);
    } catch (\Throwable $e) {
        return [];
    }
}

/**
 * Baum der Kategorien mit Beitragszahlen; nur Kategorien mit Slug und mindestens einem Beitrag (auch in Unterkategorien).
 *
 * @param array<int,array<string,mixed>> $rows Kategorien mit `post_count_direct`
 * @return array<int,array<string,mixed>>
 */
function meridian_filter_category_tree_rows(array $rows): array
{
    return array_values(array_filter(
        meridian_build_category_tree_rows($rows),
        static fn(array $category): bool => trim((string) ($category['slug'] ?? '')) !== ''
            && ((int) ($category['post_count'] ?? 0)) > 0
    ));
}

/**
 * Tag-Cloud: Holt alle verwendeten Tags aus der DB
 *
 * @param int $limit 0 = alle
 */
function meridian_get_tags(int $limit = 30): array
{
    // Sidebar, Archiv-Templates und Startseite rufen die Tag-Übersicht mehrfach ab: je Request und Sprache einmal laden.
    static $overviewCache = [];

    try {
        $locale = meridian_current_request_locale();
        // 4.3.6 (PERF-19): nur die angezeigten Einträge laden (Zählung in SQL, LIMIT), nicht die ganze Übersicht.
        $cacheKey = $locale . '|' . max(0, $limit);
        if (!isset($overviewCache[$cacheKey])) {
            $repository = new \CMS\Routing\ThemeArchiveRepository();
            $overviewCache[$cacheKey] = $repository->getPublishedTagOverview(
                $locale,
                meridian_post_locale_availability_expression('p'),
                $limit > 0 ? $limit : null
            );
        }
        $items = $overviewCache[$cacheKey];

        return array_values(array_map(static function (array $item): array {
            return [
                'name' => trim((string) ($item['title'] ?? '')),
                'slug' => trim((string) ($item['slug'] ?? '')),
                'count' => (int) ($item['count'] ?? 0),
            ];
        }, $items));
    } catch (\Throwable $e) {
        return [];
    }
}

/**
 * 4.3.6 (CORE-07): ORDER BY öffentlicher Beitragslisten des Themes wie im Core (ThemeArchiveRepository::postSortKey()): nach
 * published_at, solange es veröffentlichte Beiträge ohne Datum gibt nach COALESCE(published_at, created_at), bei Gleichstand nach ID.
 */
if (!function_exists('meridian_post_sort_order')) {
function meridian_post_sort_order(string $alias = 'p'): string
{
    $column = rtrim($alias, '.') . '.';
    try {
        return (new \CMS\Routing\ThemeArchiveRepository())->postSortKey($alias) . " DESC, {$column}id DESC";
    } catch (\Throwable) {
        return "COALESCE({$column}published_at, {$column}created_at) DESC, {$column}id DESC";
    }
}
}

/**
 * Neueste Posts aus der DB
 *
 * Audit 4.3.6 (CORE-04): nur Beiträge mit Fassung in der Seitensprache (wie Blog und Archive), Titel, Auszug und Slug in dieser
 * Sprache; vorher führte die Seitenleiste unter /en nur-deutsche Beiträge mit deutschem Titel (Links ins 404).
 */
function meridian_get_recent_posts(int $limit = 5, ?int $excludeId = null): array
{
    try {
        $db     = \CMS\Database::instance();
        $prefix = $db->getPrefix();
        $columns = \CMS\Services\Content\Translation\EnglishTextReader::columns('post', 'p', ['title', 'slug', 'excerpt']);
        $access = meridian_post_access_columns('p');
        $sql    = "SELECT p.id, p.category_id, {$columns}, p.featured_image, p.published_at, p.created_at, p.content_updated_at, p.post_meta_json, c.name AS category_name{$access}
                   FROM {$prefix}posts p
                   LEFT JOIN {$prefix}post_categories c ON c.id = p.category_id
                   WHERE " . meridian_post_list_where('p')
                   . ' AND ' . meridian_post_locale_availability_expression('p');
        $params = [];
        if ($excludeId !== null) {
            $sql .= ' AND p.id != ?';
            $params[] = $excludeId;
        }
        // 4.3.6 (CORE-07): Reihenfolge wie Blog und Startseite (Beiträge ohne published_at nach created_at, Gleichstand nach ID).
        $sql .= ' ORDER BY ' . meridian_post_sort_order() . ' LIMIT ?';
        $params[] = $limit;
        $rows = $db->get_results($sql, $params);
        return $rows ? meridian_localize_post_rows(array_map(static fn(object $row): array => (array)$row, $rows)) : [];
    } catch (\Throwable $e) {
        return [];
    }
}

/**
 * Verwandte Posts (gleiche Kategorie)
 *
 * Audit 4.3.6 (CORE-04): Haupt- oder Zusatzkategorie (post_category_rel), nur Beiträge in der Seitensprache, Felder lokalisiert.
 */
function meridian_get_related_posts(int $categoryId, int $excludeId, int $limit = 3): array
{
    if ($categoryId <= 0) {
        return meridian_get_recent_posts($limit, $excludeId);
    }
    try {
        $db     = \CMS\Database::instance();
        $prefix = $db->getPrefix();
        $columns = \CMS\Services\Content\Translation\EnglishTextReader::columns('post', 'p', ['title', 'slug', 'excerpt']);
        $access = meridian_post_access_columns('p');
        $rows   = $db->get_results(
            "SELECT p.id, p.category_id, {$columns}, p.featured_image, p.published_at, p.created_at, p.content_updated_at, p.post_meta_json, c.name AS category_name{$access}
             FROM (SELECT id FROM {$prefix}posts WHERE category_id = ? UNION SELECT post_id FROM {$prefix}post_category_rel WHERE category_id = ?) cat
             JOIN {$prefix}posts p ON p.id = cat.id
             LEFT JOIN {$prefix}post_categories c ON c.id = p.category_id
             WHERE " . meridian_post_list_where('p') . "
               AND " . meridian_post_locale_availability_expression('p') . "
               AND p.id != ?
             ORDER BY " . meridian_post_sort_order() . " LIMIT ?",
            [$categoryId, $categoryId, $excludeId, $limit]
        );
        return $rows ? meridian_localize_post_rows(array_map(static fn(object $row): array => (array)$row, $rows)) : meridian_get_recent_posts($limit, $excludeId);
    } catch (\Throwable $e) {
        return meridian_get_recent_posts($limit, $excludeId);
    }
}

/**
 * Universelle Funktion zum Abrufen von Beiträgen (für index.php)
 */
function meridian_get_posts(array $args = []): array
{
    $defaults = [
        'limit'   => 5,
        'offset'  => 0,
        'sticky'  => false,
        'exclude' => [], // array of IDs
        'category'=> null,
        'orderby' => 'published_at',
        'order'   => 'DESC'
    ];
    $args = array_merge($defaults, $args);

    try {
        $db     = \CMS\Database::instance();
        $prefix = $db->getPrefix();
    
        // THEME-16: Anzeigename wie in home.php, aber nie der Login-Name (Teil der Zugangsdaten). Ohne Namen
        // setzt die Funktion unten den Rückfall theme.post.default_author.
        // MySQL: ohne Hash-Tabelle, wie in home.php.
        $sql = "SELECT /*+ NO_BNL(u, c) */ p.*, c.name AS category_name, c.slug AS category_slug,
                       COALESCE(NULLIF(TRIM(p.author_display_name), ''), NULLIF(TRIM(u.display_name), '')) AS author_name
                FROM {$prefix}posts p 
                LEFT JOIN {$prefix}post_categories c ON c.id = p.category_id 
                LEFT JOIN {$prefix}users u ON u.id = p.author_id 
                WHERE " . meridian_post_list_where('p');
        // Audit 4.3.6 (CORE-04): unter /en nur Beiträge mit englischer Fassung (index.php rendert u. a. /en/authors und /en/sitemap),
        // Felder unten lokalisiert. Deutsche Abfrage unverändert.
        $locale = meridian_current_request_locale();
        if ($locale !== 'de') {
            $sql .= ' AND ' . meridian_post_locale_availability_expression('p', $locale);
        }

        $params = [];

        // Exclude
        if (!empty($args['exclude'])) {
            $ids = array_map('intval', (array)$args['exclude']);
            if (!empty($ids)) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $sql .= " AND p.id NOT IN ($placeholders)";
                $params = array_merge($params, $ids);
            }
        }

        // Sticky: Wenn is_sticky-Spalte existiert, bevorzuge angeheftete Beiträge
        // (Kernschema hat keine is_sticky-Spalte; Prüfung einmal je Request statt fehlschlagender Abfrage.)
        static $hasStickyColumn = null;
        if ($args['sticky'] === true) {
            try {
                $hasStickyColumn ??= $db->columnExists($prefix . 'posts', 'is_sticky');
            } catch (\Throwable $e) {
                $hasStickyColumn = false;
            }
            if ($hasStickyColumn) {
                $sql .= " AND p.is_sticky = 1";
            }
        }

        // Order
        $validOrders = ['published_at', 'created_at', 'title', 'views'];
        $orderby = in_array($args['orderby'], $validOrders) ? $args['orderby'] : 'published_at';
        $order   = strtoupper($args['order']) === 'ASC' ? 'ASC' : 'DESC';
        $sql .= " ORDER BY p.{$orderby} {$order}";

        // Limit / Offset
        $sql .= " LIMIT ? OFFSET ?";
        $params[] = (int)$args['limit'];
        $params[] = (int)$args['offset'];

        $rows = $db->get_results($sql, $params);
        $rows = $rows ? meridian_localize_post_rows($rows, $locale) : [];
        $defaultAuthor = meridian_t('theme.post.default_author');

        return $rows ? array_map(static function (object $row) use ($defaultAuthor): array {
            $post = (array) $row;
            if (trim((string) ($post['author_name'] ?? '')) === '') {
                $post['author_name'] = $defaultAuthor;
            }

            return $post;
        }, $rows) : [];

    } catch (\Throwable $e) {
        // Fallback or log error
        return [];
    }
}

// ─── Template-Alias-Funktionen ───────────────────────────────────────────────
// Werden in header.php, login.php, register.php etc. genutzt.

/**
 * Alias: Eingeloggter Benutzer?
 */
function theme_is_logged_in(): bool
{
    return meridian_is_logged_in();
}

/**
 * Alias: Flash-Message aus der Session
 */
function theme_get_flash(): ?array
{
    return meridian_get_flash();
}

/**
 * Alias: Zielpfad für eingeloggte Benutzer.
 */
function theme_logged_in_redirect_path(): string
{
    return meridian_logged_in_redirect_path();
}

/**
 * Alias: Konto-/Bereichs-Link für eingeloggte Benutzer.
 */
function theme_account_path(): string
{
    return meridian_account_path();
}

/**
 * Alias: Aktives Menü für eine Position
 */
function theme_get_menu(string $location): array
{
    try {
        // Texte und Ziele der Sprache aus dem Menü-Editor (4.4.0).
        $items = \CMS\ThemeManager::instance()->getLocalizedMenu($location, meridian_current_request_locale());
    } catch (\Throwable $e) {
        return [];
    }

    // Audit 4.3.6 (THEME-11): Standardeinträge des Seeds in der Seitensprache.
    return array_map(static fn ($item) => is_array($item) ? meridian_menu_item_localize($item) : $item, $items);
}

/**
 * Benutzer einloggen (delegiert an Auth-Service)
 * Gibt true zurück oder eine Fehlermeldung als String.
 */
function theme_login_user(string $email, string $password): bool|string
{
    try {
        $auth   = \CMS\Auth::instance();
        $result = $auth->login($email, $password);
        if ($result === true) {
            return true;
        }
        return is_string($result) ? $result : meridian_t('theme.auth.invalid_credentials');
    } catch (\Throwable $e) {
        // Keine Exception-Texte (z. B. SQL-Details) an Besucher ausgeben.
        error_log('theme_login_user: ' . $e::class . ': ' . $e->getMessage());

        return meridian_t('theme.auth.login_failed');
    }
}

/**
 * Neues Konto registrieren (delegiert an Auth/User-Service)
 * Gibt true zurück oder eine Fehlermeldung als String.
 */
function theme_register_user(string $email, string $username, string $password): bool|string
{
    try {
        // Auth::register() prüft Benutzername und E-Mail selbst und verrät eine bereits
        // registrierte Adresse nicht (Folgeaudit OFFEN-24).
        $result = \CMS\Auth::instance()->register([
            'email' => $email,
            'username' => $username,
            'password' => $password,
            'display_name' => $username,
        ]);

        return $result === true ? true : (is_string($result) ? $result : meridian_t('theme.auth.register_failed'));
    } catch (\Throwable $e) {
        error_log('theme_register_user: ' . $e::class . ': ' . $e->getMessage());

        return meridian_t('theme.auth.register_failed');
    }
}

/**
 * Copyright-Text mit Platzhaltern auflösen
 * Unterstützte Platzhalter: {year}, {site_title}
 */
if (!function_exists('meridian_copyright')) {
    function meridian_copyright(string $template = ''): string
    {
        if ($template === '') {
            $template = meridian_setting('footer', 'copyright_text', meridian_t('theme.footer.copyright'));
        }
        // Unveränderte deutsche Vorgabe aus theme.json oder Customizer: auf englischen Seiten englisch (Audit 4.2 AP-14.5).
        if (in_array($template, ['© {year} {site_title}. Alle Rechte vorbehalten.', '© {year} 365CMS. Alle Rechte vorbehalten.'], true)
            && !str_starts_with(strtolower(meridian_current_request_locale()), 'de')) {
            $template = str_replace('Alle Rechte vorbehalten.', 'All rights reserved.', $template);
        }
        $siteName = defined('SITE_NAME') ? SITE_NAME : '365CMS';
        $text = str_replace(['{year}', '{site_title}'], [date('Y'), $siteName], $template);
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
}
