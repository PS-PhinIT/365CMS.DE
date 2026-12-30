<?php
/**
 * Überschriften der Verwaltung (4.5.0): Jede Adminseite hat genau eine h1, ihr folgt keine Lücke in der Rangfolge.
 *
 * Teil 1: alle Vorlagen im Quelltext (kein Seitentitel als h2). Teil 2 (mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): jede Seite einer
 * Wegwerf-Installation, dazu Editoren und Unterseiten. Teil 3 (nur mit `node` und Playwright, sonst Hinweis): Schriftbild des
 * Seitentitels und, wenn axe-core vorhanden ist (`node_modules` oder `CMS_TEST_AXE`), die Regeln für Überschriften und Landmarken.
 *
 *   php TESTS/admin-headings/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);
const CMS_DIR = __DIR__ . '/../../CMS/';

/**
 * Rang jeder Überschrift, die beim Laden sichtbar ist: ohne Dialoge, Vorlagen und Verborgenes.
 *
 * @return list<int>
 */
function headingLevels(string $html): array
{
    $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $levels = [];
    foreach ($document->querySelectorAll('h1, h2, h3, h4, h5, h6') as $heading) {
        if ($heading->closest('template, dialog:not([open]), .modal, .offcanvas, .dropdown-menu, .d-none, [hidden], [aria-hidden="true"], details:not([open])') === null) {
            $levels[] = (int) substr($heading->localName, 1);
        }
    }

    return $levels;
}

/** Erste Lücke der Rangfolge, z. B. „h1 → h3“, sonst ''. */
function headingGap(array $levels): string
{
    $previous = 0;
    foreach ($levels as $level) {
        if ($level > $previous + 1) {
            return ($previous === 0 ? 'Anfang' : 'h' . $previous) . ' → h' . $level;
        }
        $previous = $level;
    }

    return '';
}

T::run('Gegenprobe der Prüfung', static function (): void {
    T::same([1, 2], headingLevels('<h1>A</h1><div class="modal"><h5>x</h5></div><template><h4>y</h4></template><h2>B</h2><div class="d-none"><h6>z</h6></div>'), 'Dialoge und Verborgenes zählen nicht');
    T::same(['', 'h1 → h3', 'Anfang → h2', ''], array_map(headingGap(...), [[1, 2, 3, 2], [1, 3], [2, 3], [1, 2, 3, 4, 2]]), 'Lücken erkannt');
});

T::run('Vorlagen: Seitentitel ist eine h1', static function (): void {
    $titles = 0;
    $wrong = [];
    foreach (['admin', 'themes/cms-default/admin', 'plugins'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(CMS_DIR . $dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            $titles += preg_match_all('/<h1[^>]*class="[^"]*\bpage-title\b/', $source);
            if (preg_match('/<h[2-6][^>]*class="[^"]*\bpage-title\b/', $source) === 1 || preg_match('/class="admin-page-header">\s*(?:<div>\s*)?<h[2-6]/', $source) === 1) {
                $wrong[] = basename(dirname($file->getPathname())) . '/' . $file->getBasename();
            }
        }
    }
    T::check($titles > 120, 'Seitentitel gefunden (' . $titles . ')');
    T::same([], $wrong, 'kein Seitentitel mit niedrigerem Rang');
});

if (!LiveSite::configured()) {
    T::info('Seiten im Betrieb ' . LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('headings');
$pdo = $site->pdo();
$content = (string) json_encode(['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Text']]]]);
$now = '2026-01-01 10:00:00';
$insert = static function (string $table, array $data) use ($pdo): void {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($data)) . ') VALUES (' . implode(', ', array_fill(0, count($data), '?')) . ')')->execute(array_values($data));
};
$insert('posts', ['title' => 'Beitrag', 'slug' => 'beitrag', 'content' => $content, 'status' => 'draft', 'author_id' => 1, 'created_at' => $now, 'updated_at' => $now]);
$insert('post_revisions', ['post_id' => 1, 'title' => 'Alt', 'content' => $content, 'author_id' => 1, 'created_at' => $now]);
$insert('pages', ['title' => 'Seite', 'slug' => 'seite', 'content' => $content, 'status' => 'published', 'author_id' => 1, 'created_at' => $now, 'updated_at' => $now]);
$insert('site_tables', ['table_name' => 'Tabelle', 'table_slug' => 'tabelle', 'columns_json' => '[{"label":"A","type":"text"}]', 'rows_json' => '[{"A":"1"}]', 'settings_json' => '{}']);
$insert('site_tables', ['table_name' => 'Hub', 'table_slug' => 'hub', 'columns_json' => '[]', 'rows_json' => '[]', 'settings_json' => '{"content_mode":"hub","hub_slug":"hub","hub_template":"general-it"}']);
$insert('content_types', ['slug' => 'projekte', 'label' => 'Projekte', 'settings_json' => '{}', 'route_prefix' => 'projekte', 'is_active' => 1]);
$insert('kb_entries', ['title' => 'Begriff', 'keyword' => 'Begriff', 'slug' => 'begriff', 'is_active' => 1]);
$insert('downloads_items', ['title' => 'Datei', 'slug' => 'datei', 'status' => 'published']);
$insert('reusable_blocks', ['title' => 'Vorlage', 'content' => $content, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
$insert('comments', ['post_id' => 1, 'author' => 'Gast', 'author_email' => 'gast@example.test', 'content' => 'Hallo', 'status' => 'pending', 'post_date' => $now]);

$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
// Alle Module einschalten (auch die Community), damit jede Seite erreichbar ist.
$modules = $site->request('/admin/modules', $jar)['body'];
preg_match_all('/name="modules\[([a-z_]+)\]"/', $modules, $names);
$site->request('/admin/modules', $jar, ['csrf_token' => LiveSite::csrfToken($modules, 'value="save_modules"') ?: LiveSite::csrfToken(substr($modules, (int) strpos($modules, '<main'))), 'action' => 'save_modules'] + ['modules' => array_fill_keys(array_unique($names[1]), '1')]);

$paths = array_map(static fn (string $file): string => '/admin/' . basename($file, '.php'), glob(CMS_DIR . 'admin/*.php') ?: []);
// Endpunkte ohne Seite
$paths = array_filter($paths, static fn (string $path): bool => preg_match('~-api$|-page$|/(?:admin-ui|ai-assist|ai-generate-seo-metadata|ai-translate-editorjs|error-report|link-suggestions|monitor-cron-runner|translation-service)$~', $path) !== 1);
$views = ['/admin', '/admin/plugins/cms-importer/cms-importer', '/admin/plugins/cms-importer/cms-importer-log', '/admin/plugins/gibt-es-nicht/seite',
    '/admin/posts?action=edit', '/admin/posts?action=edit&id=1', '/admin/posts?action=edit&id=1&lang=en', '/admin/posts?action=edit&id=1&revision=1', '/admin/posts?status=trash',
    '/admin/pages?action=edit', '/admin/pages?action=edit&id=1', '/admin/site-tables?action=edit&id=1', '/admin/site-tables?action=settings',
    '/admin/hub-sites?action=edit&id=2', '/admin/hub-sites?action=templates', '/admin/hub-sites?action=template-edit', '/admin/content-types?action=type', '/admin/content-types?action=type&id=1',
    '/admin/content-entries?type=projekte', '/admin/content-entries?type=projekte&action=edit', '/admin/custom-fields?action=group', '/admin/custom-fields?action=field',
    '/admin/knowledgebase?section=edit&id=1', '/admin/knowledgebase?section=entries', '/admin/knowledgebase?section=categories', '/admin/knowledgebase?section=settings', '/admin/knowledgebase?section=settings&tab=design',
    '/admin/downloads?action=edit&id=1', '/admin/downloads?action=new', '/admin/downloads?tab=stats', '/admin/downloads?tab=categories', '/admin/downloads?tab=settings',
    '/admin/reusable-blocks?action=edit&id=1', '/admin/forms?action=edit&id=1', '/admin/forms?tab=settings', '/admin/users?action=edit', '/admin/users?action=edit&id=1',
    '/admin/settings?tab=content', '/admin/settings?tab=feeds', '/admin/settings?tab=admin-menu', '/admin/settings?tab=security', '/admin/settings?tab=sso',
    '/admin/settings?tab=feeds&section=settings', '/admin/settings?tab=feeds&section=import', '/admin/settings?tab=feeds&section=sources',
    '/admin/media?tab=featured', '/admin/media?tab=categories', '/admin/media?tab=check', '/admin/media?tab=settings', '/admin/landing-page?tab=content', '/admin/landing-page?tab=design', '/admin/landing-page?tab=plugins',
    '/admin/mail-settings?tab=azure', '/admin/mail-settings?tab=queue', '/admin/newsletter?section=campaign', '/admin/newsletter?section=subscribers', '/admin/newsletter?section=templates', '/admin/newsletter?section=settings',
    '/admin/search-index?tab=settings', '/admin/search-index?tab=stats', '/admin/theme-editor?tab=colors', '/admin/translations?action=glossary', '/admin/translations?action=terms&type=category&locale=en',
    '/admin/logs/channels', '/admin/logs/operational', '/admin/logs/php-errors', '/admin/logs/security-audit', '/admin/configuration?group=health', '/admin/configuration?group=gibtesnicht', '/admin/multisites?edit=127.0.0.1'];

T::run('Jede Seite: genau eine h1, keine Lücke in der Rangfolge', static function () use ($site, $jar, $paths, $views): void {
    $seen = [];
    $count = [];
    $gaps = [];
    foreach ([...array_values($paths), ...$views] as $path) {
        $page = $site->request($path, $jar);
        for ($hop = 0; $hop < 3 && $page['location'] !== '' && str_contains($page['location'], '/admin'); $hop++) {
            $path = (string) substr($page['location'], (int) strpos($page['location'], '/admin'));
            $page = $site->request($path, $jar);
        }
        if (isset($seen[$path]) || !str_contains($page['body'], 'admin-body')) {
            continue;
        }
        $seen[$path] = true;
        $levels = headingLevels($page['body']);
        $h1 = count(array_keys($levels, 1, true));
        if ($h1 !== 1) {
            $count[$path] = $h1;
        }
        if (headingGap($levels) !== '') {
            $gaps[$path] = headingGap($levels);
        }
    }
    T::check(count($seen) > 150 && isset($seen['/admin/community'], $seen['/admin/community-structure']), 'Seiten geladen (' . count($seen) . ')');
    T::same([], $count, 'überall genau eine h1');
    T::same([], $gaps, 'Rangfolge ohne Sprung');
});

T::run('Landmarken: Bereiche mit eigenem Namen', static function () use ($site, $jar): void {
    foreach (['/admin/legal-sites', '/admin/knowledgebase?section=edit&id=1'] as $path) {
        $document = \Dom\HTMLDocument::createFromString($site->request($path, $jar)['body'], LIBXML_NOERROR);
        $names = [];
        foreach ($document->querySelectorAll('[role="region"], section[aria-label], section[aria-labelledby]') as $region) {
            $name = (string) $region->getAttribute('aria-label');
            foreach (preg_split('/\s+/', (string) $region->getAttribute('aria-labelledby'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $id) {
                $name .= ' ' . trim((string) $document->getElementById($id)?->textContent);
            }
            $names[] = trim($name);
        }
        T::check(count($names) > 3 && !in_array('', $names, true), $path . ': ' . count($names) . ' benannte Bereiche');
        T::same([], array_values(array_diff_key($names, array_unique($names))), $path . ': kein Name doppelt');
    }
});

T::run('Browser: Schriftbild des Seitentitels, Regeln von axe-core', static function () use ($site): void {
    $command = 'node ' . escapeshellarg(__DIR__ . '/browser.cjs') . ' ' . escapeshellarg($site->base) . ' ' . LiveSite::ADMIN_USER . ' ' . escapeshellarg(LiveSite::ADMIN_PASSWORD) . ' 2>&1';
    $result = json_decode((string) shell_exec($command), true);
    if (!is_array($result)) {
        T::info('übersprungen: node oder Playwright fehlt');

        return;
    }
    T::same([], $result['titles'], 'Seitentitel wie bisher: 22 px, fett, ohne Außenabstand');
    if ($result['axe'] === null) {
        T::info('axe-core fehlt, Regeln nicht geprüft');

        return;
    }
    T::same([], $result['axe'], 'page-has-heading-one, heading-order, landmark-unique');
});

T::finish();
