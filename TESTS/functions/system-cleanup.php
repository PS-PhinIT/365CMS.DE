<?php
/**
 * 4.3.6 (AP-436-21): Hooks bei Registrierung während eines Laufs und Sortierstatus (CORE-14), Links der In-App-Dokumentation
 * mit Anker und nach außerhalb von DOC/ (REFS-21), entfernter toter Code (REFS-10, REFS-11, REFS-12, REFS-14), Sprachkataloge
 * ohne ungenutzte Core-Schlüssel (REFS-15) und die ehrlich beschriftete Zeitzone (CORE-09). Ohne Datenbank.
 * Wird von TESTS/functions/run.php eingebunden.
 */

declare(strict_types=1);

use CMS\Hooks;

function sysCleanupRoot(): string
{
    return dirname(__DIR__, 2);
}

function sysCleanupRead(string $relativePath): string
{
    return (string) file_get_contents(sysCleanupRoot() . '/' . $relativePath);
}

T::run('CORE-14: Hooks – während eines Laufs registrierte Callbacks höherer Priorität laufen noch im selben Lauf', static function (): void {
    $log = [];
    $registered = false;
    Hooks::addAction('t436_reg_action', static function () use (&$log, &$registered): void {
        $log[] = 'a10';
        if ($registered) {
            return;
        }
        $registered = true;
        Hooks::addAction('t436_reg_action', static function () use (&$log): void { $log[] = 'c10'; }, 10);
        Hooks::addAction('t436_reg_action', static function () use (&$log): void { $log[] = 'b20'; }, 20);
        Hooks::addAction('t436_reg_action', static function () use (&$log): void { $log[] = 'd5'; }, 5);
    }, 10);

    Hooks::doAction('t436_reg_action');
    T::same(['a10', 'b20'], $log, 'erster Lauf: höhere Priorität 20 läuft mit, gleiche (10) und niedrigere (5) noch nicht');
    $log = [];
    Hooks::doAction('t436_reg_action');
    T::same(['d5', 'a10', 'c10', 'b20'], $log, 'zweiter Lauf: alle Callbacks in Prioritätsfolge');

    // Filter verhalten sich genauso.
    $added = false;
    Hooks::addFilter('t436_reg_filter', static function (string $value) use (&$added): string {
        if (!$added) {
            $added = true;
            Hooks::addFilter('t436_reg_filter', static fn (string $v): string => $v . '|f30', 30);
            Hooks::addFilter('t436_reg_filter', static fn (string $v): string => $v . '|f10b', 10);
        }

        return $value . '|f10';
    }, 10);
    T::same('x|f10|f30', Hooks::applyFilters('t436_reg_filter', 'x'), 'Filter: höhere Priorität läuft im selben Lauf');
    T::same('x|f10|f10b|f30', Hooks::applyFilters('t436_reg_filter', 'x'), 'Filter: nächster Lauf mit allen Callbacks');

    // doActionIsolated() wie doAction().
    $isolated = [];
    $isolatedAdded = false;
    Hooks::addAction('t436_reg_isolated', static function () use (&$isolated, &$isolatedAdded): void {
        $isolated[] = 'a';
        if (!$isolatedAdded) {
            $isolatedAdded = true;
            Hooks::addAction('t436_reg_isolated', static function () use (&$isolated): void { $isolated[] = 'late'; }, 50);
        }
        throw new RuntimeException('Absicht');
    }, 10);
    Hooks::doActionIsolated('t436_reg_isolated', null);
    T::same(['a', 'late'], $isolated, 'doActionIsolated: späterer Callback läuft trotz Ausnahme und Registrierung während des Laufs');

    // Ein Callback einer späteren Priorität, der während des Laufs entfernt wird, läuft nicht mehr.
    $removedLog = [];
    $late = static function () use (&$removedLog): void { $removedLog[] = 'late'; };
    Hooks::addAction('t436_reg_remove', static function () use (&$removedLog, $late): void {
        $removedLog[] = 'first';
        Hooks::removeAction('t436_reg_remove', $late, 20);
    }, 10);
    Hooks::addAction('t436_reg_remove', $late, 20);
    Hooks::doAction('t436_reg_remove');
    T::same(['first'], $removedLog, 'während des Laufs entfernter Callback späterer Priorität läuft nicht');

    // Während des Laufs in eine schon vorhandene höhere Priorität eingetragen: läuft im selben Lauf (die Gruppe wird erst beim Erreichen gelesen).
    $existing = [];
    $existingAdded = false;
    Hooks::addAction('t436_reg_existing', static function () use (&$existing, &$existingAdded): void {
        $existing[] = 'a10';
        if (!$existingAdded) {
            $existingAdded = true;
            Hooks::addAction('t436_reg_existing', static function () use (&$existing): void { $existing[] = 'new20'; }, 20);
        }
    }, 10);
    Hooks::addAction('t436_reg_existing', static function () use (&$existing): void { $existing[] = 'old20'; }, 20);
    Hooks::doAction('t436_reg_existing');
    T::same(['a10', 'old20', 'new20'], $existing, 'Callback in vorhandener höherer Priorität läuft im selben Lauf');

    // Filter: entfernter späterer Filter läuft nicht mehr; Registrierung an einem anderen Tag stört die Reihenfolge nicht.
    $lateFilter = static fn (string $v): string => $v . '|late';
    Hooks::addFilter('t436_reg_filter_remove', static function (string $v) use ($lateFilter): string {
        Hooks::removeFilter('t436_reg_filter_remove', $lateFilter, 20);
        Hooks::addFilter('t436_reg_other_tag', static fn (string $x): string => $x, 1);

        return $v . '|first';
    }, 10);
    Hooks::addFilter('t436_reg_filter_remove', $lateFilter, 20);
    Hooks::addFilter('t436_reg_filter_remove', static fn (string $v): string => $v . '|p30', 30);
    T::same('x|first|p30', Hooks::applyFilters('t436_reg_filter_remove', 'x'), 'Filter: entfernter späterer Filter läuft nicht, übrige in Folge');
    T::same('x|first|p30', Hooks::applyFilters('t436_reg_filter_remove', 'x'), 'Filter: nächster Lauf gleich');

    // doActionIsolated(): nach einer Änderung der Registrierung bleiben Ausnahmen abgesichert und $onError wird gerufen.
    $isoLog = [];
    $isoErrors = [];
    $isoLate = static function () use (&$isoLog): void { $isoLog[] = 'removed'; };
    Hooks::addAction('t436_reg_iso_remove', static function () use (&$isoLog, $isoLate): void {
        $isoLog[] = 'first';
        Hooks::removeAction('t436_reg_iso_remove', $isoLate, 20);
    }, 10);
    Hooks::addAction('t436_reg_iso_remove', $isoLate, 20);
    Hooks::addAction('t436_reg_iso_remove', static function () use (&$isoLog): void { $isoLog[] = 'throws30'; throw new RuntimeException('dreißig'); }, 30);
    Hooks::addAction('t436_reg_iso_remove', static function () use (&$isoLog): void { $isoLog[] = 'p40'; }, 40);
    Hooks::doActionIsolated('t436_reg_iso_remove', static function (Throwable $e) use (&$isoErrors): void { $isoErrors[] = $e->getMessage(); });
    T::same([['first', 'throws30', 'p40'], ['dreißig']], [$isoLog, $isoErrors], 'doActionIsolated: entfernter Callback läuft nicht, Ausnahme danach abgesichert und gemeldet');

    // Verschachteltes Auslösen desselben Tags.
    $nested = [];
    $depth = 0;
    Hooks::addAction('t436_reg_nested', static function () use (&$nested, &$depth): void {
        $nested[] = 'outer' . $depth;
        if ($depth === 0) {
            $depth++;
            Hooks::doAction('t436_reg_nested');
        }
    }, 10);
    Hooks::addAction('t436_reg_nested', static function () use (&$nested): void { $nested[] = 'p20'; }, 20);
    Hooks::doAction('t436_reg_nested');
    T::same(['outer0', 'outer1', 'p20', 'p20'], $nested, 'verschachtelter Lauf desselben Tags bleibt vollständig');
});

T::run('CORE-14: Hooks – Sortierung nur nach neuer Priorität, nicht bei jedem Aufruf', static function (): void {
    $sorted = new ReflectionProperty(Hooks::class, 'sorted');
    $state = static fn (string $type, string $tag): bool => isset($sorted->getValue()[$type][$tag]);

    $order = [];
    Hooks::addAction('t436_sort', static function () use (&$order): void { $order[] = 30; }, 30);
    Hooks::addAction('t436_sort', static function () use (&$order): void { $order[] = 5; }, 5);
    Hooks::addAction('t436_sort', static function () use (&$order): void { $order[] = 20; }, 20);
    T::same(false, $state('action', 't436_sort'), 'neue Prioritäten: Tag gilt als unsortiert');
    Hooks::doAction('t436_sort');
    T::same([5, 20, 30], $order, 'Ausführung in Prioritätsfolge');
    T::same(true, $state('action', 't436_sort'), 'nach dem Lauf: Sortierstatus gemerkt');
    Hooks::addAction('t436_sort', static function () use (&$order): void { $order[] = 21; }, 20);
    T::same(true, $state('action', 't436_sort'), 'weiterer Callback einer vorhandenen Priorität: keine neue Sortierung nötig');
    Hooks::addAction('t436_sort', static function () use (&$order): void { $order[] = 1; }, 1);
    T::same(false, $state('action', 't436_sort'), 'neue Priorität: Sortierstatus verworfen');
    $order = [];
    Hooks::doAction('t436_sort');
    T::same([1, 5, 20, 21, 30], $order, 'neu sortiert');

    Hooks::addFilter('t436_sort_filter', static fn (array $v): array => [...$v, 9], 9);
    Hooks::addFilter('t436_sort_filter', static fn (array $v): array => [...$v, 2], 2);
    T::same([2, 9], Hooks::applyFilters('t436_sort_filter', []), 'Filter in Prioritätsfolge');
    T::same(true, $state('filter', 't436_sort_filter'), 'Filter: Sortierstatus gemerkt');
    T::same(['t436_sort_filter' => [2, 9]], array_intersect_key($sorted->getValue()['filter'], ['t436_sort_filter' => 1]), 'sortierte Prioritäten je Tag und Registry gemerkt');
    Hooks::applyFilters('t436_unknown_filter', 'x');
    Hooks::doAction('t436_unknown_action');
    T::same([false, false], [$state('filter', 't436_unknown_filter'), $state('action', 't436_unknown_action')], 'Tag ohne Callbacks: kein Sortierstatus angelegt');

    // Laufzeit je Aufruf (Prüfer-Hinweis zu CORE-14: 4.3.6 vor der Korrektur etwa doppelt so langsam wie 4.3.5, weil die Schleife
    // nach jeder Gruppe alle Prioritäten erneut von vorn durchsuchte und Tags ohne Callbacks nicht mehr sofort zurückkehrten).
    // Vergleich im selben Prozess mit der 4.3.5-Schleife (ksort und foreach je Aufruf); bestes von sieben Durchgängen.
    $legacy = static function (array &$registry, string $tag, mixed $value, mixed ...$args): mixed {
        if (!isset($registry[$tag])) {
            return $value;
        }
        ksort($registry[$tag]);
        foreach ($registry[$tag] as $callbacks) {
            foreach ($callbacks as $callback) {
                $value = call_user_func_array($callback, array_merge([$value], $args));
            }
        }

        return $value;
    };
    $legacyRegistry = [];
    foreach ([5, 10, 20, 30, 99] as $priority) {
        $callback = static fn (int $v): int => $v + 1;
        Hooks::addFilter('t436_bench_five', $callback, $priority);
        $legacyRegistry['t436_bench_five'][$priority][] = $callback;
    }
    $best = static function (callable $run): float {
        $best = INF;
        for ($round = 0; $round < 7; $round++) {
            $start = hrtime(true);
            $run();
            $best = min($best, (float) (hrtime(true) - $start));
        }

        return $best;
    };
    $calls = 20000;
    T::same(5, Hooks::applyFilters('t436_bench_five', 0), 'Messfilter: fünf Prioritäten');
    $hooksFive = $best(static function () use ($calls): void { for ($i = 0; $i < $calls; $i++) { Hooks::applyFilters('t436_bench_five', 0); } });
    $legacyFive = $best(static function () use ($calls, $legacy, &$legacyRegistry): void { for ($i = 0; $i < $calls; $i++) { $legacy($legacyRegistry, 't436_bench_five', 0); } });
    $hooksNone = $best(static function () use ($calls): void { for ($i = 0; $i < $calls; $i++) { Hooks::applyFilters('t436_bench_none', 0); } });
    $legacyNone = $best(static function () use ($calls, $legacy, &$legacyRegistry): void { for ($i = 0; $i < $calls; $i++) { $legacy($legacyRegistry, 't436_bench_none', 0); } });
    // Schwelle 1,8: gemessen 1,3 (die Vergleichsschleife ist eine Closure ohne Klassen-Eigenschaften), vor der Korrektur 3,2.
    T::check($hooksFive < 1.8 * $legacyFive, 'applyFilters() mit fünf Prioritäten höchstens 1,8-mal so lang wie die 4.3.5-Schleife', sprintf('%.0f gegen %.0f ns', $hooksFive / $calls, $legacyFive / $calls));
    // Gemessen 0,8, vor der Korrektur 1,8.
    T::check($hooksNone < 1.4 * $legacyNone, 'applyFilters() ohne Callbacks kehrt sofort zurück (höchstens 1,4-mal so lang wie die 4.3.5-Schleife)', sprintf('%.0f gegen %.0f ns', $hooksNone / $calls, $legacyNone / $calls));

    $doc = sysCleanupRead('DOC/core/HOOKS-REFERENCE.md');
    T::check(str_contains($doc, 'während eines Laufs') && str_contains($doc, 'erst beim nächsten Auslösen'), 'HOOKS-REFERENCE.md beschreibt die Registrierung während eines Laufs');
    T::check(str_contains($doc, 'Während eines Laufs entfernte Callbacks einer späteren Priorität laufen im selben Lauf nicht mehr'), 'HOOKS-REFERENCE.md beschreibt das Entfernen während eines Laufs');
});

T::run('REFS-21: In-App-Dokumentation – Links mit Anker und nach außerhalb von DOC/', static function (): void {
    require_once ABSPATH . 'includes/functions/escaping.php';
    require_once ABSPATH . 'admin/modules/system/DocumentationCatalog.php';
    require_once ABSPATH . 'admin/modules/system/DocumentationRenderer.php';

    $docsRoot = sysCleanupRoot() . '/DOC';
    // Befund: pathinfo('X.md#anker') lieferte die Endung „md#anker“, der Link wurde zu „#“; '../' über DOC/ hinaus wurde abgeschnitten.
    $legacy = new DocumentationCatalog($docsRoot, '');
    T::same('/admin/documentation?doc=a%2FB.md#x', $legacy->resolveLink('README.md', 'a/B.md#x'), 'Anker bleibt erhalten statt „#“');
    T::check(!str_contains($legacy->resolveLink('admin/system-settings/UPDATES.md', '../../../Changelog.md'), '?doc='), "'../../../Changelog.md' liefert keinen ?doc=-Link");
    $blob = DocumentationCatalog::repositoryBlobUrlFromSyncZip('https://codeload.github.com/PS-PhinIT/365CMS.DE/zip/refs/heads/main');
    T::same('https://github.com/PS-PhinIT/365CMS.DE/blob/main/', $blob, 'Blob-Basis aus der ZIP-Adresse des Doku-Syncs');
    T::same('', DocumentationCatalog::repositoryBlobUrlFromSyncZip('https://example.org/docs.zip'), 'fremde ZIP-Adresse: keine Blob-Basis');
    T::same('', DocumentationCatalog::repositoryBlobUrlFromSyncZip('https://codeload.github.com/a/b/zip/refs/heads/../x'), 'Branch mit „..“ abgelehnt');

    $catalog = new DocumentationCatalog($docsRoot, '', $blob);
    $plain = new DocumentationCatalog($docsRoot, '');

    T::same('/admin/documentation?doc=a%2FB.md#x', $catalog->resolveLink('README.md', 'a/B.md#x'), "'a/B.md#x' → ?doc=a%2FB.md#x");
    T::same('/admin/documentation?doc=theme%2FCOMPONENTS.md#kennzeichnung-anzeige', $catalog->resolveLink('theme/THEME-DEVELOPMENT.md', 'COMPONENTS.md#kennzeichnung-anzeige'), 'Anker an Dokument im selben Ordner');
    T::same('/admin/documentation?doc=admin%2FREADME.md#versions%C3%BCberwachung', $catalog->resolveLink('admin/system-settings/UPDATES.md', '../README.md#versionsüberwachung'), 'Umlaut-Anker prozentkodiert');
    T::same('#versions%C3%BCberwachung', $catalog->resolveLink('admin/README.md', '#versionsüberwachung'), 'Sprung im selben Dokument');
    T::same('/admin/documentation?doc=core%2FCLI.csv', $catalog->resolveLink('core/README.md', 'CLI.csv'), 'CSV ohne Anker');

    T::same('https://github.com/PS-PhinIT/365CMS.DE/blob/main/Changelog.md', $catalog->resolveLink('README.md', '../Changelog.md'), "'../Changelog.md' zeigt ins Repository");
    T::same('https://github.com/PS-PhinIT/365CMS.DE/blob/main/Changelog.md', $catalog->resolveLink('admin/system-settings/UPDATES.md', '../../../Changelog.md'), 'auch aus Unterordnern');
    T::same('https://github.com/PS-PhinIT/365CMS.DE/blob/main/DOC_PLAN/ADMIN-MENU-PROFILE.md#teil-1', $catalog->resolveLink('admin/README.md', '../../DOC_PLAN/ADMIN-MENU-PROFILE.md#teil-1'), 'DOC_PLAN mit Anker');
    T::same('https://github.com/PS-PhinIT/365CMS.DE/blob/main/DOC/assets/images/logo.png', $catalog->resolveLink('assets/README.md', 'images/logo.png'), 'andere Dateien in DOC/ zeigen ins Repository');
    T::same('', $catalog->resolveLink('README.md', '../../outside.md'), 'Ziel außerhalb des Repositorys: kein Link');
    T::same('', $plain->resolveLink('README.md', '../Changelog.md'), 'ohne Repository-Adresse: kein Link (Text)');
    T::check(!str_contains($plain->resolveLink('admin/README.md', '../../DOC_PLAN/ADMIN-MENU-PROFILE.md'), '?doc='), 'kein ?doc=-Link auf ein Dokument außerhalb von DOC/');

    // Gesamter Bestand: kein Link mit Pfad und Anker wird zu „#“, kein Link aus DOC/ hinaus wird zu ?doc=.
    $anchorToHash = [];
    $outsideAsDoc = [];
    $links = 0;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($docsRoot, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'md') {
            continue;
        }
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($docsRoot) + 1));
        $text = (string) preg_replace('/```.*?```|`[^`\n]*`/s', '', (string) file_get_contents($file->getPathname()));
        preg_match_all('/\]\(([^)\s]+)\)/', $text, $matches);
        foreach ($matches[1] as $target) {
            if (preg_match('#^(?:[a-z][a-z0-9+.-]*:|/)#i', $target) === 1) {
                continue;
            }
            $links++;
            $href = $catalog->resolveLink($relative, $target);
            if (str_contains($target, '#') && !str_starts_with($target, '#') && $href === '#') {
                $anchorToHash[] = $relative . ' → ' . $target;
            }
            $depth = substr_count(trim(dirname($relative), '.'), '/') + (trim(dirname($relative), '.') === '' ? 0 : 1);
            $ups = substr_count((string) preg_replace('/[#?].*$/', '', $target), '../');
            if ($ups > $depth && str_contains($href, '?doc=')) {
                $outsideAsDoc[] = $relative . ' → ' . $target;
            }
        }
    }
    T::check($links > 500, 'relative Links in DOC/ gefunden', (string) $links);
    T::same([], array_slice($anchorToHash, 0, 5), 'kein Link mit Anker wird zu „#“ (' . count($anchorToHash) . ')');
    T::same([], array_slice($outsideAsDoc, 0, 5), 'kein Link aus DOC/ hinaus wird zu ?doc= (' . count($outsideAsDoc) . ')');

    // Renderer: Überschriften tragen GitHub-Anker, Links ohne Ziel bleiben Text.
    $renderer = new DocumentationRenderer([$plain, 'resolveLink']);
    $html = $renderer->renderDocument("## Versionsüberwachung\n\n### Abbruch und Wiederherstellung\n\n## Versionsüberwachung\n\n## 1. Einleitung (`CMS`)\n\n"
        . "[Sprung](#versionsüberwachung), [Changelog](../../Changelog.md), [Ziffer](#1-einleitung-cms)\n", 'md', 'admin/README.md');
    T::check(str_contains($html, '<h2 id="versionsüberwachung"'), 'Überschrift mit Anker', $html);
    $logo = $renderer->renderDocument("<div align=\"center\"><img src=\"https://example.org/l.png\" alt=\"Logo\" /></div>\n</br>\n\nText mit <br> im Satz\n\n```\n<div>\n```\n", 'md', 'README.md');
    T::check(!str_contains($logo, 'example.org') && str_contains($logo, 'Text mit &lt;br&gt; im Satz') && str_contains($logo, '&lt;div&gt;'), 'Gestaltungszeilen entfallen, Text und Code bleiben', $logo);
    T::check(str_contains($html, '<h3 id="abbruch-und-wiederherstellung"'), 'Leerzeichen werden „-“');
    T::check(str_contains($html, '<h2 id="versionsüberwachung-1"'), 'doppelte Überschrift erhält -1');
    T::check(str_contains($html, '<h2 id="1-einleitung-cms"'), 'Satzzeichen und Code-Auszeichnung entfernt');
    T::check(str_contains($html, '<a href="#versions%C3%BCberwachung">Sprung</a>'), 'Umlaut-Anker im Link bleibt erhalten', $html);
    T::check(str_contains($html, '<a href="#1-einleitung-cms">Ziffer</a>'), 'Anker mit führender Ziffer bleibt erhalten');
    T::check(str_contains($html, ', Changelog, ') && !str_contains($html, '>Changelog</a>'), 'Link ohne Ziel erscheint als Text');

    $module = sysCleanupRead('CMS/admin/modules/system/DocumentationModule.php');
    T::check(str_contains($module, 'DocumentationCatalog::repositoryBlobUrlFromSyncZip(self::syncZipUrl())'), 'Admin-Dokumentation leitet die Repository-Adresse aus CMS_DOCS_SYNC_ZIP_URL ab');

    // Benutzerdoku: Anker, Überschriften-Anker, Links aus DOC/ hinaus mit GitHub-Ziel aus CMS_DOCS_SYNC_ZIP_URL und Text-Rückfall.
    $system = sysCleanupRead('DOC/admin/system-settings/SYSTEM.md');
    foreach ([
        '`?doc=<pfad>#anker`' => 'Anker bleibt erhalten',
        'Überschriften erhalten dafür Anker wie auf GitHub' => 'Überschriften-Anker',
        'Links aus `DOC/` hinaus' => 'Links aus DOC/ hinaus',
        '`https://github.com/<owner>/<repo>/blob/<branch>/…`, abgeleitet aus `CMS_DOCS_SYNC_ZIP_URL` (Standard `PS-PhinIT/365CMS.DE`, Branch `main`)' => 'GitHub-Ziel und Standard',
        'erscheint der Link als reiner Text' => 'Text ohne GitHub-Adresse oder außerhalb des Repositorys',
        'optional `CMS_DOCS_SYNC_ZIP_URL` (bestimmt auch das Ziel der Links aus `DOC/` hinaus' => 'Sync-Tabelle nennt das Linkziel',
    ] as $needle => $label) {
        T::check(str_contains($system, $needle), 'SYSTEM.md: ' . $label);
    }
});

T::run('REFS-10/11/12/14: toter Code entfernt', static function (): void {
    $root = sysCleanupRoot();
    foreach ([
        'CMS/admin/modules/system/SupportModule.php' => 'REFS-10',
        'CMS/admin/views/system/support.php' => 'REFS-10',
        'CMS/admin/partials/editorjs-inline-boot.php' => 'REFS-11',
        'CMS/core/Services/ContentLanguageCopyService.php' => 'REFS-12',
    ] as $file => $finding) {
        T::check(!is_file($root . '/' . $file), $finding . ': ' . $file . ' ist entfernt');
    }
    T::check(str_contains(sysCleanupRead('CMS/admin/support.php'), "'target_url' => '/admin/documentation'"), 'REFS-10: /admin/support bleibt als Weiterleitung');

    $needles = ['SupportModule', 'views/system/support.php', 'editorjs-inline-boot', 'editorInlineBootConfig', 'ContentLanguageCopyService',
        'function cms_admin_documentation_redirect(', 'function cms_admin_theme_explorer_current_file(', 'function cms_admin_orders_redirect(',
        'meridian_get_category_post_count'];
    $hits = [];
    foreach (['CMS', 'DOC'] as $base) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $base, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            if (!$file->isFile() || !in_array($file->getExtension(), ['php', 'js', 'md'], true) || str_contains($path, '/CMS/assets/')) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            foreach ($needles as $needle) {
                if (str_contains($source, $needle)) {
                    $hits[] = substr($path, strlen($root) + 1) . ': ' . $needle;
                }
            }
        }
    }
    T::same([], $hits, 'keine Verweise auf entfernte Dateien, Klassen und Hilfsfunktionen in CMS/ und DOC/');

    // 4.4-Plan: Grundlage des N-Sprachen-Modells ist die Kopie in den Modulen, nicht der entfernte Dienst.
    $plan44 = ['CATALOG.md' => sysCleanupRead('DOC_PLAN/v4/4.4-CATALOG.md'), 'ARCHITECTURE.md' => sysCleanupRead('DOC_PLAN/v4/4.4-ARCHITECTURE.md'), 'SOURCES.md' => sysCleanupRead('DOC_PLAN/v4/4.4-SOURCES.md')];
    foreach ($plan44 as $name => $text) {
        T::check(str_contains($text, 'copyGermanToEnglish()') && preg_match('/ContentLanguageCopyService`[^\n]*\n?[^\n]*(?:entfernt|entfiel)/', $text) === 1, 'DOC_PLAN/v4/4.4-' . $name . ': copyGermanToEnglish() als Basis, ContentLanguageCopyService als entfernt vermerkt');
    }
    T::check(!str_contains($plan44['SOURCES.md'], '- `CMS/core/Services/ContentLanguageCopyService.php`'), 'DOC_PLAN/v4/4.4-SOURCES.md listet die gelöschte Datei nicht mehr als Evidenz');

    // Die verbliebenen Geschwister werden genutzt.
    T::check(str_contains(sysCleanupRead('CMS/admin/documentation.php'), 'cms_admin_documentation_redirect_url('), 'REFS-14: documentation.php nutzt cms_admin_documentation_redirect_url()');
    T::check(str_contains(sysCleanupRead('CMS/admin/theme-explorer.php'), 'cms_admin_theme_explorer_current_file_context()'), 'REFS-14: theme-explorer.php nutzt *_current_file_context()');
    T::check(substr_count(sysCleanupRead('CMS/admin/orders.php'), 'cms_admin_orders_redirect_to(') >= 2, 'REFS-14: orders.php nutzt cms_admin_orders_redirect_to()');

    $inventory = sysCleanupRead('DOC/CMSFILESTRUCTUR.md');
    $count = static function (string $folder) use ($root): int {
        $files = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            $files += $file->isFile() ? 1 : 0;
        }

        return $files;
    };
    $adminFiles = $count('CMS/admin');
    $coreFiles = $count('CMS/core');
    T::check(str_contains($inventory, '| `CMS/admin/` | ' . $adminFiles . ' |'), 'CMSFILESTRUCTUR.md nennt die Zahl der Admin-Dateien', (string) $adminFiles);
    T::check(str_contains($inventory, '`CMS/admin/` contains ' . $adminFiles . ' files') && str_contains($inventory, '`CMS/admin/` enthält ' . $adminFiles . ' Dateien'),
        'CMSFILESTRUCTUR.md nennt dieselbe Zahl auch im Text', (string) $adminFiles);
    T::check(str_contains($inventory, '| `CMS/core/` | ' . $coreFiles . ' |'), 'CMSFILESTRUCTUR.md nennt die Zahl der Core-Dateien', (string) $coreFiles);
});

T::run('REFS-15: Sprachkataloge ohne ungenutzte Core-Schlüssel, Meldestatus einheitlich', static function (): void {
    $removed = ['Settings', 'Posts', 'Pages', 'forms.captcha.question', 'forms.inbox.manage_forms', 'community.admin.reports.status_valid', 'community.admin.reports.status_invalid'];
    foreach (['de', 'en'] as $locale) {
        preg_match_all('/^  "([^"]+)": /m', sysCleanupRead('CMS/lang/' . $locale . '.yaml'), $keys);
        T::same([], array_values(array_intersect($removed, $keys[1])), $locale . '.yaml enthält keine ungenutzten Core-Schlüssel mehr');
        foreach (\CMS\Services\Community\Service\ReportService::RESOLUTIONS as $resolution) {
            T::check(in_array('community.report.status.' . $resolution, $keys[1], true), $locale . '.yaml: community.report.status.' . $resolution);
        }
        foreach (['cms_events.', 'cms_experts.', 'cms_companies.', 'cms_speakers.'] as $prefix) {
            T::check(count(array_filter($keys[1], static fn (string $key): bool => str_starts_with($key, $prefix))) > 0, $locale . '.yaml: Plugin-Bestand ' . $prefix . '* bleibt');
        }
    }

    $view = sysCleanupRead('CMS/admin/views/community/index.php');
    T::check(str_contains($view, "ReportService::RESOLUTIONS as \$resolution") && str_contains($view, "I18n::t('community.report.status.' . \$resolution)"), 'Meldungen erledigen: Auswahl aus ReportService::RESOLUTIONS mit community.report.status.*');

    // Keiner der entfernten Schlüssel wird noch im Code abgefragt.
    $code = '';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABSPATH, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', $file->getPathname());
        if ($file->isFile() && in_array($file->getExtension(), ['php', 'js'], true) && !str_contains($path, '/CMS/assets/')) {
            $code .= (string) file_get_contents($file->getPathname());
        }
    }
    foreach ($removed as $key) {
        T::check(preg_match("/__\\(\\s*['\"]" . preg_quote($key, '/') . "['\"]|::t\\(\\s*['\"]" . preg_quote($key, '/') . "['\"]/", $code) !== 1, 'nicht mehr abgefragt: ' . $key);
    }

    $services = sysCleanupRead('DOC/core/SERVICES.md');
    T::check(str_contains($services, '`cms_events.*`') && str_contains($services, 'Plugin-Bestand'), 'SERVICES.md begründet den Plugin-Bestand im Core-Katalog');
});

T::run('CORE-09: Zeitzone gilt für die ganze Website (seit 4.4.0)', static function (): void {
    $view = sysCleanupRead('CMS/admin/views/settings/general.php');
    T::check(str_contains($view, '<label for="fld-timezone" class="form-label">Zeitzone</label>'), 'Beschriftung');
    T::check(str_contains($view, 'aria-describedby="fld-timezone-hint"') && str_contains($view, 'id="fld-timezone-hint"'), 'Hilfetext ist mit dem Feld verknüpft');
    T::check(str_contains(sysCleanupRead('CMS/core/Bootstrap.php'), 'Services\\SiteTimeZone::apply($this->db);'), 'Bootstrap setzt die Zone');

    // Alle übrigen Stellen nehmen die Zone von PHP; niemand liest die Option an SiteTimeZone vorbei.
    $readers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABSPATH . 'core', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php' && preg_match("/get_option\\(\\s*'timezone'/", (string) file_get_contents($file->getPathname())) === 1) {
            $readers[] = basename($file->getPathname());
        }
    }
    T::same([], $readers, 'eine Zone für alle');

    // F8-4: globale Anwendung im 4.4-Plan vorgemerkt.
    $catalog44 = sysCleanupRead('DOC_PLAN/v4/4.4-CATALOG.md');
    T::check(preg_match('/## V44-05 – Zeitzone der Website global anwenden.*?CORE-09.*?F8-4.*?date_default_timezone_set\(\).*?Database::syncSessionTimeZone\(\).*?Migration.*?Upgrade-Hinweis/s', $catalog44) === 1, '4.4-Katalog: V44-05 Zeitzone global (Bootstrap, Datenbanksitzung, Migration, Upgrade-Hinweis)');
    T::check(str_contains(sysCleanupRead('DOC_PLAN/v4/4.4-ROADMAP.md'), 'Zeitzone der Website global anwenden (V44-05'), '4.4-Lieferplan nennt V44-05');
});
