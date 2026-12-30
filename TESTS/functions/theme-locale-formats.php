<?php
/**
 * Sprachformate des Themes cms-default (Audit 4.2 AP-14.5): Datum, relative Zeit und Zahlen folgen der Seitensprache,
 * feste Bedientexte der Listen-, Such- und Archivseiten kommen aus CMS/lang/<sprache>.yaml. Ohne Datenbank: die Funktionen
 * werden aus dem Quelltext gelesen und mit ausdrücklicher Sprache aufgerufen.
 * Wird von TESTS/functions/run.php eingebunden.
 */

declare(strict_types=1);

/** Quelltext einer Funktion `function <name>(` bis zur schließenden Klammer auf gleicher Einrückung. */
function themeLocaleFunctionSource(string $source, string $name): string
{
    if (preg_match('/^( *)function ' . preg_quote($name, '/') . '\(.*?^\1\}$/ms', $source, $match) !== 1) {
        return '';
    }

    return $match[0];
}

/** Lädt die Funktionen einmal (ohne den Rest von functions.php bzw. redirects-auth.php). */
function themeLocaleLoad(): bool
{
    $root = dirname(__DIR__, 2) . '/CMS/';
    if (!function_exists('meridian_current_request_locale')) {
        // Stellvertreter: die echte Funktion fragt ContentLocalizationService (Datenbank).
        eval('function meridian_current_request_locale(): string { return (string) ($GLOBALS[\'themeLocaleRequest\'] ?? \'de\'); }');
    }
    $theme = (string) file_get_contents($root . 'themes/cms-default/functions.php');
    foreach (['meridian_format_date', 'meridian_number'] as $name) {
        $code = themeLocaleFunctionSource($theme, $name);
        if ($code === '') {
            return false;
        }
        if (!function_exists($name)) {
            eval($code);
        }
    }
    $code = themeLocaleFunctionSource((string) file_get_contents($root . 'includes/functions/redirects-auth.php'), 'time_ago');
    if ($code === '') {
        return false;
    }
    if (!function_exists('time_ago')) {
        eval($code);
    }

    return true;
}

T::run('AP-14.5: Datum, relative Zeit und Zahlen in der Seitensprache (Audit 4.2)', static function (): void {
    if (!T::check(themeLocaleLoad(), 'meridian_format_date(), meridian_number() und time_ago() sind im Quelltext vorhanden')) {
        return;
    }
    T::same('10. März 2026', meridian_format_date('2026-03-10', false, 'de'), 'Datum deutsch unverändert');
    T::same('Mar 10, 2026', meridian_format_date('2026-03-10', false, 'en'), 'Datum englisch');
    T::same('Dec 1, 2026', meridian_format_date('2026-12-01 08:00:00', true, 'en'), 'Datum englisch, Dezember');
    $GLOBALS['themeLocaleRequest'] = 'en';
    T::same('Jun 28, 2026', meridian_format_date('2026-06-28'), 'ohne Sprache: Request-Sprache (/en/… → en)');
    $GLOBALS['themeLocaleRequest'] = 'de';
    T::same('28. Juni 2026', meridian_format_date('2026-06-28'), 'ohne Sprache: Request-Sprache (/ → de)');

    T::same(['1.234', '1,234', '12.345.678', '0'], [meridian_number(1234, 'de'), meridian_number(1234, 'en'), meridian_number(12345678), meridian_number(0, 'en')], 'Tausendertrennzeichen je Sprache (vorher number_format() ohne Trennzeichen: „1,234“ auch auf deutschen Seiten)');

    // Audit 4.3.6 PERF-16: time_ago() fragt Carbon nicht mehr an (vorher class_exists('Carbon\\Carbon') mit Autoload: rund 70
    // Dateien auf jeder Beitrags- und Blogseite). Ein Autoloader wie der des CMS (VendorRegistry) merkt sich jede Anfrage.
    $carbonRequests = [];
    $carbonLoader = static function (string $class) use (&$carbonRequests): void {
        if (str_starts_with($class, 'Carbon\\')) {
            $carbonRequests[] = $class;
        }
    };
    spl_autoload_register($carbonLoader);
    $now = time();
    time_ago($now - 125, 'de');
    time_ago(date('Y-m-d H:i:s', $now - 90000), 'en');
    spl_autoload_unregister($carbonLoader);
    T::same([], $carbonRequests, 'time_ago() lädt Carbon nicht (PERF-16)');

    T::same(['vor 2 Minuten', 'vor 2 Minuten', '2 minutes ago'], [time_ago($now - 125), time_ago($now - 125, 'de'), time_ago($now - 125, 'en')], 'time_ago(): ohne Sprache deutsch wie bis 4.3.3, mit en englisch');
    T::same(['vor 1 Stunde', '1 hour ago', 'Gestern', 'Yesterday', 'vor 3 Tagen', '3 days ago'], [time_ago($now - 3700, 'de'), time_ago($now - 3700, 'en'), time_ago($now - 90000, 'de'), time_ago($now - 90000, 'en'), time_ago($now - 3 * 86400 - 10, 'de'), time_ago($now - 3 * 86400 - 10, 'en_US')], 'Stunden und Tage');
    T::same(['Gerade eben', 'Just now', 'In der Zukunft', 'In the future', '2 years ago', '2 years ago', '-'], [time_ago($now - 5, 'de'), time_ago($now - 5, 'en'), time_ago($now + 600, 'de'), time_ago($now + 600, 'en'), time_ago($now - 2 * 31536000 - 10, 'fr'), time_ago($now - 2 * 31536000 - 10, 'EN'), time_ago('kein Datum', 'en')], 'Rückfalltexte; weitere Sprachen (4.4.0) auf Englisch wie das Theme');
});

T::run('AP-14.5: Theme-Vorlagen ohne feste deutsche Bedientexte, Sprachschlüssel in de und en (Audit 4.2)', static function (): void {
    $root = dirname(__DIR__, 2) . '/CMS/themes/cms-default/';
    $templates = ['404.php', 'archive.php', 'author.php', 'blog-single.php', 'blog.php', 'category.php', 'home.php', 'index.php', 'page.php', 'search.php', 'tag.php', 'partials/archive-overview.php', 'partials/blog-grid-cards.php', 'partials/blog-list-cards.php', 'partials/home-landing.php', 'partials/sidebar.php', 'partials/newsletter.php'];
    $literals = ['Weitere Artikel', 'Kein Artikel verpassen', 'Jetzt abonnieren', 'Nächste Seite', 'Vorherige Seite', 'Seitennavigation', 'Artikel suchen …', 'Treffer gefunden', 'Neueste zuerst', "'Alle Inhalte'", 'aria-label="Suche verfeinern"', 'Suchergebnisse für:', 'Keine Ergebnisse für', 'mit veröffentlichten Artikeln', 'mit diesem Tag', 'veröffentlichte Artikel', 'Anzeigen →', 'Alle Artikel anzeigen', 'Keine Artikel gefunden', 'Nichts gefunden', 'Zuletzt erschienen', 'Aktuelle Beiträge', 'Aktuelle Artikel', 'hat noch keine Beiträge veröffentlicht', 'Gib einen Suchbegriff ein', '>Autor<',
        // 4.3.5 (Restpunkte AP-14.5): Brotkrumen, Lesen-Links, Seitenzahl, Kennzeichnungen und Rückfallwerte, Seitenleiste, Startseiten-Hinweise
        '>Startseite<', 'Lesen →', 'Weiterlesen', "' – Seite '", "'Übersicht'", "'Tag-Archiv'", "'Kategorie'", "'Archiv'", "'Autor'", "'Allgemein'", "'Redaktion'", "'Tipp'",
        'Microsoft 365 Anleitungen', 'Schritt-für-Schritt', 'Script-Bibliothek', 'Zum Repository', 'Alle Anleitungen', 'Seiten-Seitenleiste', '>Kategorien<', 'Noch keine Artikel veröffentlicht',
        'Freitext-Bereich', 'noch nicht konfiguriert', 'Trage im Admin', 'Richte die Landing Page', 'deine@email.de', 'E-Mail-Adresse für Newsletter', 'Praxiswissen direkt'];
    $keys = [];
    foreach ($templates as $template) {
        $source = (string) file_get_contents($root . $template);
        T::same(0, preg_match_all('/\bnumber_format\(/', $source), $template . ': Zahlen über meridian_number() (Trennzeichen der Seitensprache)');
        $visible = (string) preg_replace('/<!--.*?-->/s', '', $source);
        $found = array_values(array_filter($literals, static fn (string $literal): bool => str_contains($visible, $literal)));
        T::same([], $found, $template . ': keine festen deutschen Bedientexte');
        T::same(0, preg_match_all('/time_ago\((?![^;]*meridian_current_request_locale\(\))/', $source), $template . ': time_ago() mit der Request-Sprache');
        preg_match_all("/meridian_t\\(\\s*(?:\\\$[a-zA-Z]+(?: === 1)? \\? )?'(theme\\.[a-z0-9_.]+)'(?: : '(theme\\.[a-z0-9_.]+)')?/", $source, $matches);
        preg_match_all("/meridian_setting_text\\([^;]*?'(theme\\.[a-z0-9_.]+)'\\)/", $source, $settingMatches);
        $keys = array_merge($keys, $settingMatches[1]);
        $keys = array_merge($keys, $matches[1], array_filter($matches[2]));
    }
    $keys = array_values(array_unique($keys));
    T::check(count($keys) >= 30, 'Vorlagen nutzen Sprachschlüssel (' . count($keys) . ')');
    foreach (['de', 'en'] as $locale) {
        $yaml = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/lang/' . $locale . '.yaml');
        $missing = array_values(array_filter($keys, static fn (string $key): bool => !str_contains($yaml, '  "' . $key . '": ')));
        T::same([], $missing, 'alle Schlüssel der Vorlagen stehen in lang/' . $locale . '.yaml');
    }
    $functions = (string) file_get_contents($root . 'functions.php');
    T::check(str_contains($functions, "str_replace('Alle Rechte vorbehalten.', 'All rights reserved.', \$template)"), 'Fußzeile: unveränderte deutsche Copyright-Vorgabe erscheint auf englischen Seiten englisch');
    // 4.3.5: Seitentitel (<title>) mit Seitenzahl und Suchbegriff in der Seitensprache
    T::same([], array_values(array_filter(["' – Seite '", "'Suche: '", ": 'Suche';"], static fn (string $literal): bool => str_contains($functions, $literal))), 'functions.php: Seitenzahl und Suche im Seitentitel ohne feste deutsche Texte');
    foreach (['theme.pagination.page_n', 'theme.search.title_query'] as $key) {
        T::check(str_contains($functions, "meridian_t('" . $key . "'"), 'functions.php nutzt ' . $key);
    }
});

/** Katalog-Wert aus CMS/lang/<sprache>.yaml (nur einfache Zeilen `  "schlüssel": "wert"`). */
function themeLocaleCatalog(string $locale, string $key): string
{
    static $catalogs = [];
    if (!isset($catalogs[$locale])) {
        $catalogs[$locale] = [];
        $yaml = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/lang/' . $locale . '.yaml');
        preg_match_all('/^  "(theme\.[a-z0-9_.]+)": "((?:[^"\\\\]|\\\\.)*)"$/m', $yaml, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $catalogs[$locale][$match[1]] = stripcslashes($match[2]);
        }
    }

    return $catalogs[$locale][$key] ?? $key;
}

T::run('AP-14.5: Customizer-Texte bleiben wie eingegeben, nur die unveränderte deutsche Vorgabe folgt der Seitensprache (Audit 4.2, 4.3.5)', static function (): void {
    $theme = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/themes/cms-default/functions.php');
    $code = themeLocaleFunctionSource($theme, 'meridian_setting_text');
    if (!T::check($code !== '', 'meridian_setting_text() ist im Quelltext vorhanden')) {
        return;
    }
    // Stellvertreter für meridian_t() und meridian_setting() (die echten Funktionen brauchen Datenbank und Customizer).
    if (!function_exists('meridian_t')) {
        eval('function meridian_t(string $key, array $params = [], ?string $locale = null): string { return strtr(themeLocaleCatalog($locale ?? (string) ($GLOBALS[\'themeLocaleRequest\'] ?? \'de\'), $key), array_map(\'strval\', $params)); }');
    }
    if (!function_exists('meridian_setting')) {
        eval('function meridian_setting(string $section, string $key, mixed $default = null): mixed { return array_key_exists($section . \'.\' . $key, $GLOBALS[\'themeLocaleSettings\'] ?? []) ? $GLOBALS[\'themeLocaleSettings\'][$section . \'.\' . $key] : $default; }');
    }
    if (!function_exists('meridian_setting_text')) {
        eval($code);
    }
    $read = static fn (): array => [
        meridian_setting_text('newsletter', 'widget_title', 'theme.newsletter.title'),
        meridian_setting_text('newsletter', 'widget_btn_text', 'theme.newsletter.submit'),
    ];

    $GLOBALS['themeLocaleSettings'] = [];
    $GLOBALS['themeLocaleRequest'] = 'en';
    T::same(['Never miss an article', 'Subscribe now →'], $read(), 'nichts gespeichert, englische Seite: Text aus lang/en.yaml');
    $GLOBALS['themeLocaleSettings'] = ['newsletter.widget_title' => 'Kein Artikel verpassen', 'newsletter.widget_btn_text' => 'Jetzt abonnieren →'];
    T::same(['Never miss an article', 'Subscribe now →'], $read(), 'unveränderte deutsche Vorgabe aus theme.json, englische Seite: englisch');
    $GLOBALS['themeLocaleRequest'] = 'de';
    T::same(['Kein Artikel verpassen', 'Jetzt abonnieren →'], $read(), 'unveränderte Vorgabe, deutsche Seite: deutsch');
    $GLOBALS['themeLocaleSettings'] = ['newsletter.widget_title' => 'Unser Wochenbrief', 'newsletter.widget_btn_text' => ''];
    $GLOBALS['themeLocaleRequest'] = 'en';
    T::same(['Unser Wochenbrief', ''], $read(), 'eingegebener Text (auch leer) bleibt auf englischen Seiten unverändert');
    $GLOBALS['themeLocaleSettings'] = [];
    $GLOBALS['themeLocaleRequest'] = 'de';
});
