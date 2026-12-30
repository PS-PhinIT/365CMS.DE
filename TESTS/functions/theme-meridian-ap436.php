<?php
/**
 * Theme cms-default 1.2.0 (Audit 4.3.6, AP-436-13): Auszüge, Menülinks, Customizer-Prüfungen, Ausgabe-Prüfungen für CSS und
 * Links, UTF-8-Hilfen und Vorlagen. Ohne Datenbank: die Funktionen werden aus dem Quelltext gelesen, Vorlagen statisch
 * geprüft. Laufzeitprüfungen (Abfragen, HTML der Seiten) stehen in TESTS/core-performance.
 * Wird von TESTS/functions/run.php eingebunden (nach theme-locale-formats.php: deren Stellvertreter für meridian_t() und
 * meridian_current_request_locale() gelten auch hier).
 */

declare(strict_types=1);

/** Quelltext einer Theme-Funktion (eingerückt in `if (!function_exists())` oder nicht) und einmal laden. */
function themeAp13Load(string $name, string $file = 'themes/cms-default/functions.php'): bool
{
    if (function_exists($name)) {
        return true;
    }
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/' . $file);
    if (preg_match('/^( *)function ' . preg_quote($name, '/') . '\(.*?^\1\}$/ms', $source, $match) !== 1) {
        return false;
    }
    eval($match[0]);

    return function_exists($name);
}

function themeAp13Source(string $relative): string
{
    return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/themes/cms-default/' . $relative));
}

T::run('THEME-01: meridian_excerpt() liefert reinen Text ohne Editor.js-JSON und ohne Escaping (Audit 4.3.6)', static function (): void {
    if (!T::check(themeAp13Load('meridian_excerpt'), 'meridian_excerpt() ist definiert')) {
        return;
    }
    T::same('Tom & Jerry sagen "Hallo" <Welt>', meridian_excerpt('Tom &amp; Jerry sagen "Hallo" &lt;Welt&gt;'), 'Entitäten dekodiert, nicht escapt (Vorlagen escapen einmal; bis 1.1.1 &amp;quot; nach zweitem Escaping)');
    T::same('Fett und kursiv', meridian_excerpt('<p><b>Fett</b> und <i>kursiv</i></p><script>alert(1)</script>'), 'Tags und Skriptinhalt entfernt');
    T::same('Absatz eins Absatz zwei', meridian_excerpt("<p>Absatz eins</p><p>Absatz\n\n zwei</p>"), 'Blockgrenzen werden zu Leerzeichen');

    $json = (string) json_encode(['time' => 1, 'blocks' => [
        ['type' => 'header', 'data' => ['text' => 'Überschrift', 'level' => 2]],
        ['type' => 'image', 'data' => ['file' => ['url' => '/uploads/x.jpg'], 'caption' => 'Bildunterschrift']],
        ['type' => 'paragraph', 'data' => ['text' => 'Erster Absatz mit <b>Fett</b> &amp; Ampersand.']],
        ['type' => 'list', 'data' => ['style' => 'unordered', 'items' => ['Punkt A', 'Punkt B']]],
    ], 'version' => '2.28.0'], JSON_UNESCAPED_UNICODE);
    $excerpt = meridian_excerpt($json, 300);
    T::check(!str_contains($excerpt, '{') && !str_contains($excerpt, '"blocks"') && !str_contains($excerpt, '"time"'), 'Editor.js-JSON erscheint nicht im Auszug', $excerpt);
    T::check(str_contains($excerpt, 'Überschrift') && str_contains($excerpt, 'Erster Absatz mit Fett & Ampersand.') && str_contains($excerpt, 'Punkt A'), 'Texte der Textblöcke stehen im Auszug', $excerpt);
    T::check(!str_contains($excerpt, 'Bildunterschrift') && !str_contains($excerpt, '<'), 'Bildblöcke und Markup nicht im Auszug', $excerpt);

    // Integration 4.3.6 (PERF-25 mit THEME-01): Der Auszug einer Karte zählt nicht als Editor-Inhalt der Seite. Sonst banden
    // Startseite, Blogliste und Archive mit Beiträgen ohne Kurzfassung editorjs-content.css am Seitenende ein.
    if (class_exists(\CMS\Services\EditorJsRenderer::class) && class_exists(\CMS\Services\EditorService::class)) {
        $flag = new ReflectionProperty(\CMS\Services\EditorJsRenderer::class, 'contentRendered');
        $previous = $flag->getValue();
        $flag->setValue(null, false);
        try {
            T::check(meridian_excerpt($json, 300) !== '' && !\CMS\Services\EditorJsRenderer::hasRenderedContent(), 'Auszug aus Editor.js-JSON markiert keinen Editor-Inhalt der Seite (kein editorjs-content.css auf Kartenlisten)');
            $flag->setValue(null, true);
            meridian_excerpt($json, 300);
            T::check(\CMS\Services\EditorJsRenderer::hasRenderedContent(), 'schon gerenderter Inhalt bleibt markiert');
        } finally {
            $flag->setValue(null, $previous);
        }
    }

    $long = meridian_excerpt(str_repeat('Wort ', 100), 23);
    T::same('Wort Wort Wort Wort…', $long, 'gekürzt an einer Wortgrenze mit „…“');
    T::same('', meridian_excerpt(''), 'leerer Inhalt ergibt leeren Auszug');

    // Vorlagen escapen den Auszug genau einmal; home-landing.php gab ihn bis 1.1.1 ungeschützt aus.
    $landing = themeAp13Source('partials/home-landing.php');
    T::check(preg_match('/echo\s+meridian_excerpt\(/', $landing) !== 1, 'home-landing.php gibt meridian_excerpt() nicht ungeschützt aus');
    foreach (['home.php', 'search.php', 'partials/blog-list-cards.php', 'partials/blog-grid-cards.php', 'partials/home-landing.php'] as $template) {
        $code = themeAp13Source($template);
        T::check(preg_match('/htmlspecialchars\(\s*htmlspecialchars\(/', $code) !== 1, "$template: kein doppeltes htmlspecialchars()");
    }
});

T::run('THEME-18: Menülinks behalten mailto:, tel:, Anker und absolute Ziele (Audit 4.3.6)', static function (): void {
    if (!T::check(themeAp13Load('meridian_menu_url'), 'meridian_menu_url() ist definiert')) {
        return;
    }
    $site = 'https://example.test';
    $cases = [
        'mailto:info@example.test' => 'mailto:info@example.test',
        'tel:+4930123456' => 'tel:+4930123456',
        '#kontakt' => '#kontakt',
        '//cdn.example.org/x' => '//cdn.example.org/x',
        'https://example.org/a' => 'https://example.org/a',
        'http://example.org/a' => 'http://example.org/a',
        '/blog' => 'https://example.test/blog',
        'blog/archiv' => 'https://example.test/blog/archiv',
        '?q=1' => '?q=1',
        'javascript:alert(1)' => '#',
        ' JavaScript:alert(1)' => '#',
        'data:text/html,x' => '#',
        '' => '#',
        // bis 1.1.1: alles, was nicht mit „http“ begann, bekam die Website-Adresse davor
        'httpfoo' => 'https://example.test/httpfoo',
    ];
    foreach ($cases as $input => $expected) {
        T::same($expected, meridian_menu_url($input, $site . '/'), "Menüziel '{$input}'");
    }
    $functions = themeAp13Source('functions.php');
    T::check(str_contains($functions, '$fullUrl  = meridian_menu_url('), 'meridian_nav_menu() nutzt meridian_menu_url()');
    T::check(!str_contains($functions, "str_starts_with(\$url, 'http') ? \$url : rtrim(\$siteUrl, '/')"), 'alte Präfix-Regel entfernt');
});

T::run('THEME-17: Customizer prüft Werte je Feldtyp und wertet set() aus (Audit 4.3.6)', static function (): void {
    $root = dirname(__DIR__, 2) . '/CMS/themes/cms-default/admin/customizer/';
    require_once $root . 'helpers.php';
    if (!T::check(function_exists('cms_default_theme_customizer_sanitize_field'), 'cms_default_theme_customizer_sanitize_field() ist definiert')) {
        return;
    }
    $check = static fn (array $field, mixed $value): array => cms_default_theme_customizer_sanitize_field($field, $value);
    $color = ['type' => 'color'];
    T::same(['ok' => true, 'value' => '#c0862a', 'reason' => ''], $check($color, ' #C0862A '), 'Farbe: Hex wird angenommen (klein)');
    T::same(true, $check($color, '#abc')['ok'] && $check($color, '#aabbccdd')['ok'] && $check($color, '')['ok'], 'Farbe: #rgb, #rrggbbaa und leer');
    foreach (['red;}body{display:none}', '#12345', 'url(x)', 'rgb(1,2,3)', "#fff;x"] as $bad) {
        T::check($check($color, $bad)['ok'] === false, 'Farbe abgewiesen: ' . json_encode($bad));
    }
    $number = ['type' => 'number', 'min' => 10, 'max' => 32];
    T::same('15', $check($number, '15')['value'], 'Zahl im Bereich');
    T::check(!$check($number, '9')['ok'] && !$check($number, '33')['ok'] && !$check($number, '1e9')['ok'] && !$check($number, 'abc')['ok'], 'Zahl außerhalb Min/Max oder keine Zahl abgewiesen');
    $select = ['type' => 'select', 'options' => ['600' => 'a', '700' => 'b']];
    T::check($check($select, '700')['ok'] && !$check($select, '650')['ok'] && !$check($select, '700;')['ok'], 'Auswahl nur aus den Optionen');
    T::check(!$check(['type' => 'text'], ['a', 'b'])['ok'] && !$check($color, ['#fff'])['ok'], 'Arrays werden abgewiesen (bis 1.1.1 still verworfen, trotzdem „gespeichert“)');
    $url = ['type' => 'text', 'format' => 'url'];
    foreach (['https://example.org/x', 'mailto:a@example.org', 'tel:+49301234', '/blog', '#top', ''] as $good) {
        T::check($check($url, $good)['ok'], 'Link angenommen: ' . $good);
    }
    foreach (['javascript:alert(1)', 'data:text/html,x', '//evil.example', 'ftp://example.org', 'https://exa mple.org'] as $bad) {
        T::check(!$check($url, $bad)['ok'], 'Link abgewiesen: ' . $bad);
    }
    $length = ['type' => 'text', 'format' => 'css_length'];
    T::check($check($length, '0.05em')['ok'] && $check($length, '-0.02em')['ok'] && $check($length, '0')['ok'], 'CSS-Länge angenommen');
    T::check(!$check($length, '1px;}body{color:red')['ok'] && !$check($length, 'calc(1px)')['ok'], 'CSS-Länge mit Fremdtext abgewiesen');
    T::check($check(['type' => 'text', 'format' => 'line_height'], '1,6')['ok'] && !$check(['type' => 'text', 'format' => 'line_height'], '9')['ok'], 'Zeilenhöhe 1 bis 3');
    T::same('1', $check(['type' => 'checkbox'], '1')['value'], 'Kontrollkästchen');

    $helpers = (string) file_get_contents($root . 'helpers.php');
    T::check(str_contains($helpers, 'if (!$customizer->set($sectionKey, $fieldKey, $checked[\'value\']))'), 'handle_save wertet den Rückgabewert von set() aus');
    T::check(str_contains($helpers, 'nur teilweise gespeichert'), 'abgewiesene oder nicht gespeicherte Felder werden gemeldet');

    $config = require $root . 'config.php';
    foreach ($config as $tab => $group) {
        foreach ($group['sections'] as $key => $field) {
            if (($field['type'] ?? '') === 'number') {
                T::check(isset($field['min'], $field['max']) && $field['default'] >= $field['min'] && $field['default'] <= $field['max'], "$tab.$key: Zahlenfeld mit min/max, Vorgabe im Bereich");
            }
        }
    }
    foreach (['footer.social_twitter', 'footer.social_instagram', 'footer.social_linkedin', 'footer.social_youtube', 'homepage.homepage_cta_url'] as $path) {
        [$tab, $key] = explode('.', $path);
        T::same('url', $config[$tab]['sections'][$key]['format'] ?? null, "$path wird als Link geprüft");
    }
});

T::run('THEME-17: Farben, Längen, Schriftstapel und Links werden bei der Ausgabe geprüft (Audit 4.3.6)', static function (): void {
    foreach (['meridian_css_color', 'meridian_css_length', 'meridian_css_font_stack', 'meridian_safe_link_url'] as $name) {
        if (!T::check(themeAp13Load($name), "$name() ist definiert")) {
            return;
        }
    }
    T::same('#c0862a', meridian_css_color('#c0862a', '#000'), 'gültige Farbe bleibt');
    T::same('#000', meridian_css_color('red;}body{display:none', '#000'), 'ungültige Farbe fällt auf die Vorgabe');
    T::same('#000', meridian_css_color('', '#000'), 'leere Farbe fällt auf die Vorgabe');
    T::same('0.05em', meridian_css_length('0.05em'), 'CSS-Länge bleibt');
    T::same('0', meridian_css_length('1px;}x{'), 'ungültige Länge fällt auf 0');
    T::same('"DM Sans", system-ui, sans-serif', meridian_css_font_stack('"DM Sans", system-ui, sans-serif'), 'Schriftstapel bleibt');
    T::same("'Inter', sans-serif", meridian_css_font_stack("'Inter', sans-serif"), 'Schriftstapel mit einfachen Anführungszeichen');
    foreach (['Arial;}body{display:none', 'Arial</style><script>', 'x"; y', "Arial\nfoo", 'url(x)'] as $bad) {
        T::same('', meridian_css_font_stack($bad), 'Schriftstapel abgewiesen: ' . json_encode($bad));
    }
    T::same('https://example.org/p', meridian_safe_link_url('https://example.org/p'), 'https-Link bleibt');
    T::same('', meridian_safe_link_url('javascript:alert(1)'), 'javascript:-Link entfällt');
    T::same('', meridian_safe_link_url('data:text/html,x'), 'data:-Link entfällt');

    $functions = themeAp13Source('functions.php');
    T::check(str_contains($functions, 'return meridian_css_font_stack((string) $value);'), 'getStoredFontStack() prüft gespeicherte Schriftstapel');
    T::check(str_contains($functions, '$accent      = meridian_css_color($accent, ') && !str_contains($functions, "\$accent      = \$accent      ?: '#c0862a';"), 'outputCustomStyles() prüft die Farben');
    $footer = themeAp13Source('footer.php');
    T::check(substr_count($footer, 'meridian_safe_link_url(meridian_setting(') === 4, 'footer.php prüft alle vier Social-Links');
    $landing = themeAp13Source('partials/home-landing.php');
    T::check(preg_match('/=\s*\$safe\(\$lp(?:Colors|Design)\[/', $landing) !== 1, 'home-landing.php: Landing-Farben nicht mehr nur mit htmlspecialchars()');
});

T::run('THEME-28: UTF-8-Lesezeit und Initialen, datetime, Kategoriename, Vorlagen-Markup (Audit 4.3.6)', static function (): void {
    foreach (['meridian_reading_time', 'meridian_author_initials', 'meridian_time_datetime_attribute'] as $name) {
        if (!T::check(themeAp13Load($name), "$name() ist definiert")) {
            return;
        }
    }
    // 400 Wörter mit Umlauten: str_word_count() zählte „Übersicht“ als zwei, „für“ als ein Wort ohne „ü“ … (zu viele Wörter)
    T::same(2, meridian_reading_time(str_repeat('Übersicht für Größe ', 133) . 'Ende'), 'Lesezeit zählt Wörter mit Umlauten richtig (400 Wörter → 2 min)');
    T::same(1, meridian_reading_time(''), 'leerer Text: 1 min');
    T::same('ÄÖ', meridian_author_initials('änne özdemir'), 'Initialen mit mb_strtoupper');
    T::same('ÜB', meridian_author_initials('über'), 'ein Wort: zwei Buchstaben, groß');
    T::same('MM', meridian_author_initials("Max\tMuster"), 'Trennung an jedem Leerraum');
    T::check(preg_match('/^ datetime="2026-03-10T08:15:00[+-]\d\d:\d\d"$/', meridian_time_datetime_attribute('2026-03-10 08:15:00')) === 1, 'datetime im ISO-8601-Format');
    T::same('', meridian_time_datetime_attribute('kein Datum'), 'ungültiges Datum: kein Attribut');

    T::check(!str_contains(themeAp13Source('page.php'), 'Slug: <code>'), 'page.php zeigt keine Slug-Zeile');
    $single = themeAp13Source('blog-single.php');
    T::check(!str_contains($single, "header('Location: '"), 'blog-single.php leitet nicht nach Ausgabebeginn um');
    $home = themeAp13Source('home.php');
    T::check(!str_contains($home, 'strtoupper($heroPost->category_slug'), 'home.php zeigt den Kategorienamen statt des Slugs');
    foreach (['home.php', 'index.php', 'partials/blog-list-cards.php'] as $template) {
        T::check(!str_contains(themeAp13Source($template), '<div class="art-title">'), "$template: Listentitel als Überschrift");
    }
    T::check(str_contains(themeAp13Source('partials/blog-list-cards.php'), '<time<?php echo meridian_time_datetime_attribute('), 'Listenkarten: <time> mit datetime');
    foreach (glob(dirname(__DIR__, 2) . '/CMS/themes/cms-default/*.php') ?: [] as $file) {
        $code = (string) file_get_contents($file);
        T::check(!str_contains($code, 'aria-label="Breadcrumb"') && !str_contains($code, 'aria-label="Sidebar"'), basename($file) . ': Beschriftungen über meridian_t()');
    }
});

T::run('THEME-20/THEME-21/THEME-16/PERF-10/THEME-07/THEME-15: Vorlagen und Abfragen (Audit 4.3.6)', static function (): void {
    foreach (['home.php', 'index.php', 'partials/newsletter.php', 'partials/sidebar.php'] as $template) {
        $code = themeAp13Source($template);
        T::check(preg_match('/<form[^>]*meridian_auth_url\(\'register\'\)/', $code) !== 1, "$template: Newsletter-Widget schickt nicht an die Registrierung");
    }
    T::check(str_contains(themeAp13Source('partials/newsletter.php'), 'meridian_newsletter_url()'), 'Newsletter-Widget verlinkt die Anmeldeseite');
    if (T::check(themeAp13Load('meridian_newsletter_url'), 'meridian_newsletter_url() ist definiert')) {
        defined('SITE_URL') || define('SITE_URL', 'https://example.test');
        T::same(rtrim(SITE_URL, '/') . '/newsletter', meridian_newsletter_url('de'), 'Anmeldeseite deutsch');
        T::same(rtrim(SITE_URL, '/') . '/en/newsletter', meridian_newsletter_url('en'), 'Anmeldeseite englisch');
    }

    $single = themeAp13Source('blog-single.php');
    T::check(!str_contains($single, "meridian_t('theme.post.author_bio')") && !str_contains($single, "meridian_t('theme.post.author_focus'"), 'Autorenkasten ohne erfundenen Sammeltext');
    T::check(str_contains($single, 'getPublicAuthorProfile(') && str_contains($single, "author_display_name ?? ''"), 'Autorenkasten liest das öffentliche Profil, nicht bei eigenem Autorennamen');

    $functions = themeAp13Source('functions.php');
    $posts = preg_match('/^function meridian_get_posts\(.*?^\}$/ms', $functions, $m) === 1 ? $m[0] : '';
    T::check($posts !== '' && !str_contains($posts, 'username'), 'meridian_get_posts() liest keinen Login-Namen');
    T::check(str_contains($posts, "meridian_t('theme.post.default_author')"), 'ohne Anzeigenamen: theme.post.default_author');
    $home = themeAp13Source('home.php');
    T::check(!str_contains($home, 'u.username'), 'home.php liest keinen Login-Namen (bis 1.1.1 Rückfall auf u.username)');
    T::check(str_contains($home, "?: meridian_t('theme.post.default_author')"), 'home.php: ohne Anzeigenamen theme.post.default_author');

    foreach (['meridian_default_link_available', 'meridian_footer_fallback_links'] as $name) {
        $code = preg_match('/^function ' . $name . '\(.*?^\}$/ms', $functions, $m) === 1 ? $m[0] : '';
        T::check($code !== '' && !str_contains($code, 'getPageBySlug') && str_contains($code, 'meridian_published_page_available('), "$name(): leichte Existenzprüfung statt getPageBySlug()");
    }
    $slugs = preg_match('/^function meridian_published_page_slugs\(.*?^\}$/ms', $functions, $m) === 1 ? $m[0] : '';
    // 4.5.0: Die Abfrage selbst steht im Kern (Verhalten prüft die Suite locale-columns).
    $reader = (string) file_get_contents(ABSPATH . 'core/Services/Content/Translation/EnglishTextReader.php');
    T::check(str_contains($reader, 'SELECT slug, slug_en FROM') && str_contains($slugs, 'EnglishTextReader::publishedPageSlugs(') && !str_contains($slugs, 'SELECT ') && str_contains($slugs, 'siteContentVersion()'), 'eine Abfrage ohne Inhaltsspalten, gecacht mit siteContentVersion');

    foreach (['header.php', 'footer.php'] as $template) {
        T::check(str_contains(themeAp13Source($template), "trim((string) meridian_setting('header', 'logo_text', '')) ?: "), "$template: leerer Logo-Text fällt auf den Seitennamen zurück");
    }
    $theme = json_decode(themeAp13Source('theme.json'), true);
    $config = require dirname(__DIR__, 2) . '/CMS/themes/cms-default/admin/customizer/config.php';
    T::same('', (string) ($config['header']['sections']['logo_text']['default'] ?? 'x'), 'Customizer-Vorgabe für logo_text ist leer (Seitenname)');
    T::same('', (string) ($theme['customization']['header']['settings']['logo_text']['default'] ?? $theme['customizer']['header']['settings']['logo_text']['default'] ?? ''), 'theme.json-Vorgabe für logo_text ist leer');

    foreach (['blog-single.php' => '$post->featured_image', 'home.php' => '$heroPost->featured_image', 'page.php' => "\$page['featured_image']"] as $template => $reference) {
        $code = themeAp13Source($template);
        T::check(str_contains($code, 'meridian_hero_picture((string) (' . $reference), "$template: Titelbild über meridian_hero_picture() (srcset, Alt-Text aus der Mediathek)");
        T::check(preg_match('/alt="<\?php echo (?:\$pTitle|\$pageTitle|htmlspecialchars\(\$heroPost->title\)); \?>"/', $code) !== 1, "$template: Titel nicht mehr als Alternativtext des Titelbilds");
    }
});

/** Führt PHP-Code in einem eigenen Prozess aus (eigene Konstanten wie SITE_URL) und liefert die Ausgabe. */
function themeAp13Subprocess(string $code): string
{
    $file = tempnam(sys_get_temp_dir(), 'theme-ap13-') . '.php';
    file_put_contents($file, "<?php\ndeclare(strict_types=1);\n" . $code);
    try {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $output);

        return implode("\n", $output);
    } finally {
        @unlink($file);
        @unlink(substr($file, 0, -4));
    }
}

T::run('THEME-02: Übersichtsseiten und Seitentitel auch bei Installation im Unterordner (Audit 4.3.6, Nachprüfung)', static function (): void {
    // SITE_URL https://example.test/cms: REQUEST_URI beginnt mit /cms. Bis zur Nachprüfung verglich meridian_overview_page_label()
    // den rohen REQUEST_URI mit /sitemap bzw. /authors; der Seitentitel nannte dort nur den Seitennamen.
    $functions = var_export(dirname(__DIR__, 2) . '/CMS/themes/cms-default/functions.php', true);
    $output = themeAp13Subprocess(<<<PHP
        define('SITE_URL', 'https://example.test/cms');
        function meridian_t(string \$key, array \$params = [], ?string \$locale = null): string { return \$key; }
        \$source = (string) file_get_contents({$functions});
        foreach (['meridian_site_relative_path', 'meridian_path_without_locale', 'meridian_overview_page_label'] as \$name) {
            if (preg_match('/^( *)function ' . \$name . '\\(.*?^\\1\\}\$/ms', \$source, \$m) === 1) { eval(\$m[0]); }
        }
        \$out = [];
        foreach (['/cms/en/sitemap', '/cms/sitemap/', '/cms/authors?x=1', '/cms/autoren', '/cms/blog', '/sitemap', '/cmsx/sitemap'] as \$uri) {
            \$_SERVER['REQUEST_URI'] = \$uri;
            \$out[\$uri] = [function_exists('meridian_site_relative_path') ? meridian_site_relative_path() : null, meridian_overview_page_label()];
        }
        echo json_encode(\$out);
        PHP);
    $result = json_decode($output, true);
    if (!T::check(is_array($result), 'Unterprozess liefert ein Ergebnis', $output)) {
        return;
    }
    T::same(['/en/sitemap', 'theme.sitemap.title'], $result['/cms/en/sitemap'] ?? null, '/cms/en/sitemap: Pfad ohne Unterordner, Titel der Seitenübersicht');
    T::same(['/sitemap', 'theme.sitemap.title'], $result['/cms/sitemap/'] ?? null, '/cms/sitemap/: abschließender Schrägstrich');
    T::same(['/authors', 'theme.authors.title'], $result['/cms/authors?x=1'] ?? null, '/cms/authors?x=1: Abfrageteil zählt nicht');
    T::same(['/autoren', 'theme.authors.title'], $result['/cms/autoren'] ?? null, '/cms/autoren: deutscher Pfad');
    T::same(['/blog', ''], $result['/cms/blog'] ?? null, '/cms/blog: kein Übersichtstitel');
    T::same(['/sitemap', 'theme.sitemap.title'], $result['/sitemap'] ?? null, 'Pfad ohne Unterordner bleibt');
    T::same(['/cmsx/sitemap', ''], $result['/cmsx/sitemap'] ?? null, '/cmsx ist nicht der Unterordner /cms');

    $source = themeAp13Source('functions.php');
    $title = preg_match('/^function meridian_document_title\(.*?^\}$/ms', $source, $m) === 1 ? $m[0] : '';
    T::check(str_contains($title, '$path = meridian_site_relative_path();') && !str_contains($title, "\$_SERVER['REQUEST_URI']"), 'meridian_document_title(): Pfadvergleiche (Suche, Blog) relativ zur Website');
});

T::run('THEME-28: jedes <time> im Theme mit datetime, Docblock bei seiner Funktion (Audit 4.3.6, Nachprüfung)', static function (): void {
    $root = dirname(__DIR__, 2) . '/CMS/themes/cms-default';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $missing = [];
    $count = 0;
    foreach ($files as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        foreach (preg_split('/\R/', (string) file_get_contents($file->getPathname())) ?: [] as $index => $line) {
            if (preg_match_all('/<time\b/', $line) < 1 || preg_match('#^\s*(?:\*|//|/\*)#', $line) === 1) {
                continue; // Kommentarzeilen (z. B. Docblock „für `<time>`“) sind kein Markup
            }
            $count++;
            // Das Attribut steht im öffnenden Tag: als datetime="…" oder über meridian_time_datetime_attribute().
            if (preg_match('/<time\b(?:[^>]|\?>)*?(?:datetime=|meridian_time_datetime_attribute\()/', $line) !== 1) {
                $missing[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($index + 1);
            }
        }
    }
    T::check($count >= 15, "Vorlagen mit <time> gefunden ({$count})");
    T::same([], $missing, 'kein <time> ohne datetime (ISO 8601) in CMS/themes/cms-default/**/*.php');

    $functions = themeAp13Source('functions.php');
    T::check(preg_match('#\* Ganze Zahl mit Tausendertrennzeichen[^\n]*\n(?: \*[^\n]*\n)* \*/\nif \(!function_exists\(\'meridian_number\'\)\) \{#', $functions) === 1, 'Docblock „Ganze Zahl mit Tausendertrennzeichen“ steht direkt über meridian_number()');
    T::check(preg_match('#\*/\nif \(!function_exists\(\'meridian_time_datetime_attribute\'\)\) \{#', $functions) !== 1, 'meridian_time_datetime_attribute() steht nicht unter einem fremden Docblock');
});

T::run('THEME-16: Core zeigt nie den Login-Namen als Autor (Audit 4.3.6, Nachprüfung)', static function (): void {
    $cms = dirname(__DIR__, 2) . '/CMS/';
    $read = static fn (string $file): string => str_replace("\r\n", "\n", (string) file_get_contents($cms . $file));
    foreach (['core/Routing/ThemeRouter.php', 'core/Services/FeedService.php', 'themes/cms-default/partials/home-landing.php', 'themes/cms-default/functions.php', 'themes/cms-default/home.php'] as $file) {
        T::check(!str_contains($read($file), 'NULLIF(u.username'), "{$file}: kein Rückfall auf u.username im Autorennamen");
    }
    $router = $read('core/Routing/ThemeRouter.php');
    // Jede Spalte author_name des Routers (Blog, Kategorie, Schlagwort, Einzelbeitrag, Vorschau) und des Feeds über den Helfer.
    foreach (['core/Routing/ThemeRouter.php' => 6, 'core/Services/FeedService.php' => 1] as $file => $atLeast) {
        $lines = array_values(array_filter(explode("\n", $read($file)), static fn (string $line): bool => str_contains($line, 'AS author_name')));
        $other = array_values(array_filter($lines, static fn (string $line): bool => !str_contains($line, '\cms_post_author_name_sql(')));
        T::check(count($lines) >= $atLeast, "{$file}: Spalten author_name gefunden (" . count($lines) . ')');
        T::same([], array_map('trim', $other), "{$file}: jede Spalte author_name über cms_post_author_name_sql()");
    }
    T::check(!str_contains($router, "\$user->username ?? 'Autor'"), 'ThemeRouter: Autorenseite ohne Login-Namen');
    T::check(!str_contains($read('core/Services/MemberService.php'), "\$user->username ?? 'Autor'"), 'MemberService::getPublicAuthorProfile(): ohne Login-Namen');
    T::check(!preg_match("/\\\$a\\['username'\\]\\s*\\?\\?\\s*meridian_t/", $read('themes/cms-default/author.php')), 'author.php: Überschrift ohne Login-Namen');

    // cms_post_author_name_sql() mit einem Text aus dem Sprachkatalog, der Anführungszeichen und Backslash enthält.
    $translation = var_export($cms . 'includes/functions/translation.php', true);
    $output = themeAp13Subprocess(<<<PHP
        namespace CMS\\Services { final class TranslationService {
            public static function getInstance(): self { return new self(); }
            public function translate(string \$m, string \$d = 'default', array \$p = [], ?string \$l = null): string {
                return \$m === 'theme.post.default_author' ? (\$l === 'en' ? "O'Brien \\\\ Team" : '') : \$m;
            }
        } }
        namespace { define('ABSPATH', '/'); require {$translation};
            echo json_encode([cms_default_author_label('de'), cms_default_author_label('en'), cms_post_author_name_sql('en'), cms_post_author_name_sql('de', 'x', 'y')]);
            try { cms_post_author_name_sql('de', 'p;DROP'); echo 'kein Fehler'; } catch (\InvalidArgumentException) { echo ' alias-ok'; }
        }
        PHP);
    T::same(
        json_encode(['Redaktion', "O'Brien \\ Team", "COALESCE(NULLIF(p.author_display_name, ''), NULLIF(u.display_name, ''), 'O''Brien  Team')", "COALESCE(NULLIF(x.author_display_name, ''), NULLIF(y.display_name, ''), 'Redaktion')"]) . ' alias-ok',
        $output,
        'Rückfall „Redaktion“ ohne Übersetzung, Text aus dem Katalog als SQL-Literal (\' verdoppelt, ohne Backslash), Aliase geprüft'
    );
});
