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
    T::same(['t436_sort_filter' => true], array_intersect_key($sorted->getValue()['filter'], ['t436_sort_filter' => 1]), 'Sortierstatus je Tag und Registry');

    $doc = sysCleanupRead('DOC/core/HOOKS-REFERENCE.md');
    T::check(str_contains($doc, 'während eines Laufs') && str_contains($doc, 'erst beim nächsten Auslösen'), 'HOOKS-REFERENCE.md beschreibt die Registrierung während eines Laufs');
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
    T::check(str_contains($html, '<h3 id="abbruch-und-wiederherstellung"'), 'Leerzeichen werden „-“');
    T::check(str_contains($html, '<h2 id="versionsüberwachung-1"'), 'doppelte Überschrift erhält -1');
    T::check(str_contains($html, '<h2 id="1-einleitung-cms"'), 'Satzzeichen und Code-Auszeichnung entfernt');
    T::check(str_contains($html, '<a href="#versions%C3%BCberwachung">Sprung</a>'), 'Umlaut-Anker im Link bleibt erhalten', $html);
    T::check(str_contains($html, '<a href="#1-einleitung-cms">Ziffer</a>'), 'Anker mit führender Ziffer bleibt erhalten');
    T::check(str_contains($html, ', Changelog, ') && !str_contains($html, '>Changelog</a>'), 'Link ohne Ziel erscheint als Text');

    $module = sysCleanupRead('CMS/admin/modules/system/DocumentationModule.php');
    T::check(str_contains($module, 'DocumentationCatalog::repositoryBlobUrlFromSyncZip(self::syncZipUrl())'), 'Admin-Dokumentation leitet die Repository-Adresse aus CMS_DOCS_SYNC_ZIP_URL ab');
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

    // Die verbliebenen Geschwister werden genutzt.
    T::check(str_contains(sysCleanupRead('CMS/admin/documentation.php'), 'cms_admin_documentation_redirect_url('), 'REFS-14: documentation.php nutzt cms_admin_documentation_redirect_url()');
    T::check(str_contains(sysCleanupRead('CMS/admin/theme-explorer.php'), 'cms_admin_theme_explorer_current_file_context()'), 'REFS-14: theme-explorer.php nutzt *_current_file_context()');
    T::check(substr_count(sysCleanupRead('CMS/admin/orders.php'), 'cms_admin_orders_redirect_to(') >= 2, 'REFS-14: orders.php nutzt cms_admin_orders_redirect_to()');

    $inventory = sysCleanupRead('DOC/CMSFILESTRUCTUR.md');
    $adminFiles = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/CMS/admin', FilesystemIterator::SKIP_DOTS)) as $file) {
        $adminFiles += $file->isFile() ? 1 : 0;
    }
    T::check(str_contains($inventory, '| `CMS/admin/` | ' . $adminFiles . ' |'), 'CMSFILESTRUCTUR.md nennt die Zahl der Admin-Dateien', (string) $adminFiles);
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

T::run('CORE-09: Zeitzone ehrlich beschriftet (gilt für Redaktionskalender und Community)', static function (): void {
    $view = sysCleanupRead('CMS/admin/views/settings/general.php');
    T::check(str_contains($view, '<label for="fld-timezone" class="form-label">Zeitzone für Redaktionskalender und Community</label>'), 'Beschriftung nennt die Wirkung');
    T::check(str_contains($view, 'aria-describedby="fld-timezone-hint"') && str_contains($view, 'id="fld-timezone-hint"'), 'Hilfetext ist mit dem Feld verknüpft');
    preg_match('/id="fld-timezone-hint"[^>]*>(.*?)<\/div>/s', $view, $hint);
    T::check(str_contains($hint[1] ?? '', 'Redaktionskalender') && str_contains($hint[1] ?? '', 'config/app.php'), 'Hilfetext erklärt, dass alle übrigen Zeitangaben bei der Serverzeitzone bleiben', $hint[1] ?? '');

    // Der Stand der Wirkung: nur Kalender und Community lesen die Option.
    $readers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABSPATH . 'core', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php' && preg_match("/get_option\\(\\s*'timezone'/", (string) file_get_contents($file->getPathname())) === 1) {
            $readers[] = basename($file->getPathname());
        }
    }
    sort($readers);
    T::same(['EditorialCalendarService.php', 'I18n.php'], $readers, 'nur Redaktionskalender und Community lesen die Option (globale Anwendung erst 4.4)');
    T::check(str_contains(sysCleanupRead('DOC/admin/system-settings/SYSTEM.md'), 'Zeitzone für Redaktionskalender und Community'), 'SYSTEM.md beschreibt die eingeschränkte Wirkung');
});
