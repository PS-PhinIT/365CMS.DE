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

    if (class_exists('Carbon\\Carbon', false)) {
        T::info('Carbon geladen: die festen Rückfalltexte von time_ago() werden hier nicht geprüft.');

        return;
    }
    $now = time();
    T::same(['vor 2 Minuten', 'vor 2 Minuten', '2 minutes ago'], [time_ago($now - 125), time_ago($now - 125, 'de'), time_ago($now - 125, 'en')], 'time_ago(): ohne Sprache deutsch wie bis 4.3.3, mit en englisch');
    T::same(['vor 1 Stunde', '1 hour ago', 'Gestern', 'Yesterday', 'vor 3 Tagen', '3 days ago'], [time_ago($now - 3700, 'de'), time_ago($now - 3700, 'en'), time_ago($now - 90000, 'de'), time_ago($now - 90000, 'en'), time_ago($now - 3 * 86400 - 10, 'de'), time_ago($now - 3 * 86400 - 10, 'en_US')], 'Stunden und Tage');
    T::same(['Gerade eben', 'Just now', 'In der Zukunft', 'In the future', 'vor 2 Jahren', '2 years ago', '-'], [time_ago($now - 5, 'de'), time_ago($now - 5, 'en'), time_ago($now + 600, 'de'), time_ago($now + 600, 'en'), time_ago($now - 2 * 31536000 - 10, 'fr'), time_ago($now - 2 * 31536000 - 10, 'EN'), time_ago('kein Datum', 'en')], 'Rückfalltexte; unbekannte Sprache ergibt Deutsch');
});

T::run('AP-14.5: Theme-Vorlagen ohne feste deutsche Bedientexte, Sprachschlüssel in de und en (Audit 4.2)', static function (): void {
    $root = dirname(__DIR__, 2) . '/CMS/themes/cms-default/';
    $templates = ['404.php', 'archive.php', 'author.php', 'blog-single.php', 'blog.php', 'category.php', 'home.php', 'index.php', 'page.php', 'search.php', 'tag.php', 'partials/archive-overview.php', 'partials/blog-grid-cards.php', 'partials/blog-list-cards.php'];
    $literals = ['Weitere Artikel', 'Kein Artikel verpassen', 'Jetzt abonnieren', 'Nächste Seite', 'Vorherige Seite', 'Seitennavigation', 'Artikel suchen …', 'Treffer gefunden', 'Neueste zuerst', "'Alle Inhalte'", 'aria-label="Suche verfeinern"', 'Suchergebnisse für:', 'Keine Ergebnisse für', 'mit veröffentlichten Artikeln', 'mit diesem Tag', 'veröffentlichte Artikel', 'Anzeigen →', 'Alle Artikel anzeigen', 'Keine Artikel gefunden', 'Nichts gefunden', 'Zuletzt erschienen', 'Aktuelle Beiträge', 'Aktuelle Artikel', 'hat noch keine Beiträge veröffentlicht', 'Gib einen Suchbegriff ein', '>Autor<'];
    $keys = [];
    foreach ($templates as $template) {
        $source = (string) file_get_contents($root . $template);
        T::same(0, preg_match_all('/\bnumber_format\(/', $source), $template . ': Zahlen über meridian_number() (Trennzeichen der Seitensprache)');
        $visible = (string) preg_replace('/<!--.*?-->/s', '', $source);
        $found = array_values(array_filter($literals, static fn (string $literal): bool => str_contains($visible, $literal)));
        T::same([], $found, $template . ': keine festen deutschen Bedientexte');
        T::same(0, preg_match_all('/time_ago\((?![^;]*meridian_current_request_locale\(\))/', $source), $template . ': time_ago() mit der Request-Sprache');
        preg_match_all("/meridian_t\\(\\s*(?:\\\$[a-zA-Z]+ === 1 \\? )?'(theme\\.[a-z0-9_.]+)'(?: : '(theme\\.[a-z0-9_.]+)')?/", $source, $matches);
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
});
