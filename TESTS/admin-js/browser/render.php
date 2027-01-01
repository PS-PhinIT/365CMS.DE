<?php
/**
 * Server-Teil des Browser-Tests `admin-js` (ohne Datenbank).
 *
 *   php render.php member '<Editor.js-JSON>'   Mitgliederprofil mit Editor-Feld „Biografie“: Stylesheets wie im Kopf des
 *                                              Mitgliederbereichs (aus member/partials/header.php gelesen), Editor-Ausgabe
 *                                              von EditorJsAssetService::render() (Assets, Schnellleiste, Holder, Boot-Skript)
 *   php render.php sponsored '<Editor.js-JSON>' 1, wenn der Server den Hinweis „Beitrag als Anzeige kennzeichnen?“ zeigt
 *                                              (PostPublishChecklistService::containsSponsoredLinks()), sonst 0
 *   php render.php css-urls                    Stylesheets, die EditorJsAssetService für jeden Editor ausgibt (eine URL je Zeile)
 *   php render.php icons '{"full":false,"nav":["dashboard"]}'
 *                                              Admin-Kopf mit den Icon-Tags (AdminIconSubset::headTags()) und die
 *                                              Seitenleisten-Liste (admin/partials/sidebar-nav.php) mit diesen Symbolen
 *   php render.php bulk                        Liste mit Mehrfachauswahl (CMS\Http\BulkAction, admin/views/partials/bulk-bar.php)
 */

declare(strict_types=1);

namespace CMS {
    // Attrappen: keine Sitzung, kein Admin (wie im Mitgliederbereich).
    final class Security
    {
        public static function instance(): self
        {
            return new self();
        }

        public function nonceAttr(): string
        {
            return '';
        }

        public function generateToken(string $action = ''): string
        {
            return 'test-token';
        }
    }

    final class Auth
    {
        public static function instance(): self
        {
            return new self();
        }

        public function isAdmin(): bool
        {
            return false;
        }
    }
}

namespace {
    define('ABSPATH', dirname(__DIR__, 3) . '/CMS/');
    define('ASSETS_PATH', ABSPATH . 'assets/');
    define('SITE_URL', '');
    define('CMS_DEBUG', false);
    define('LOG_LEVEL', 'emergency');
    define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');

    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'CMS\\')) {
            $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });

    function cms_asset_url(string $relativePath, bool $withVersion = true, string|int|null $fallbackVersion = ''): string
    {
        return '/assets/' . ltrim($relativePath, '/');
    }

    function cms_assets_path(string $path = ''): string
    {
        return ASSETS_PATH . ltrim($path, '/');
    }

    /** Stylesheets aus dem <head> des Mitgliederbereichs (cms_asset_url('…css')). */
    function memberHeadStylesheets(): array
    {
        $source = (string) file_get_contents(ABSPATH . 'member/partials/header.php');
        $head = substr($source, 0, (int) strpos($source, '</head>'));
        preg_match_all("/cms_asset_url\\('([^']+\\.css)'\\)/", $head, $matches);

        return $matches[1];
    }

    $mode = (string) ($argv[1] ?? '');
    $content = (string) ($argv[2] ?? '');

    if ($mode === 'sponsored') {
        $service = (new ReflectionClass(\CMS\Services\PostPublishChecklistService::class))->newInstanceWithoutConstructor();
        echo $service->containsSponsoredLinks($content) ? '1' : '0';
        exit(0);
    }

    if ($mode === 'css-urls') {
        echo implode("\n", (new \CMS\Services\EditorJs\EditorJsAssetService())->getPageAssets()['css']);
        exit(0);
    }

    if ($mode === 'icons') {
        // Admin-Kopf (Icon-Tags aus AdminIconSubset::headTags() wie in admin/partials/header.php) und die echte
        // Seitenleisten-Liste (admin/partials/sidebar-nav.php) mit den Symbolen aus `nav`.
        $options = json_decode($content, true) ?: [];
        $entries = [];
        foreach ((array) ($options['nav'] ?? []) as $index => $name) {
            $entries[] = ['id' => 'e' . $index, 'dom_id' => 'e' . $index, 'children' => [], 'url' => '#', 'label' => 'Eintrag ' . $index,
                'icon' => ['type' => 'tabler', 'name' => (string) $name]];
        }
        $navModel = ['groups' => [['plain' => true, 'id' => 'g', 'dom_id' => 'cms-nav-g', 'entries' => $entries]]];
        $navPreview = false;
        $head = \CMS\Services\AdminIconSubset::headTags(!empty($options['full']), ASSETS_PATH);
        ob_start();
        require ABSPATH . 'admin/partials/sidebar-nav.php';
        $nav = (string) ob_get_clean();
        echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Symbole – Test</title>' . $head . '</head>'
            . '<body><nav id="nav">' . $nav . '</nav><div id="dynamic"></div></body></html>';
        exit(0);
    }

    if ($mode === 'bulk') {
        $bulkBar = new \CMS\Http\BulkAction('probeBulk', [
            'on' => ['label' => 'Aktivieren', 'done' => ['', '']],
            'delete' => ['label' => 'Löschen', 'done' => ['', ''], 'max' => 2],
        ]);
        $bulkUrl = '/bulk-submit';
        // „breit“: Liste wie Formulare oder Tabellen, die schmal seitlich rollt und ihren Tabellenkopf behält.
        $bulkWide = ($argv[2] ?? '') === 'breit';
        if (!$bulkWide) {
            $bulkAll = 'd-md-none';
        }
        $csrfToken = 'test-token';
        $_SERVER['QUERY_STRING'] = 'status=broken&page=2';
        $rows = '';
        foreach ([1 => '', 2 => '', 3 => '', 4 => 'Das aktive Theme bleibt.'] as $id => $locked) {
            $rows .= '<tr><td>' . $bulkBar->checkbox((string) $id, 'Eintrag ' . $id, $locked) . '</td><td data-label="Name">Eintrag ' . $id . '</td></tr>';
        }
        ob_start();
        require ABSPATH . 'admin/views/partials/bulk-bar.php';
        echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Mehrfachauswahl – Test</title>'
            . '<link rel="stylesheet" href="/assets/tabler/css/tabler.min.css"><link rel="stylesheet" href="/assets/css/admin-tabler.css"><link rel="stylesheet" href="/assets/css/admin.css"></head>'
            . '<body class="admin-body"><div class="page-body"><div class="container-xl"><div class="card">' . ob_get_clean()
            . ($bulkWide ? '<div class="table-responsive"><table class="table card-table text-nowrap">' : '<div><table class="table table-mobile-md card-table">')
            . '<thead><tr><th class="w-1">' . $bulkBar->headCheckbox() . '</th><th>Name</th>' . ($bulkWide ? str_repeat('<th>Eine weitere Spalte</th>', 5) : '') . '</tr></thead><tbody>' . $rows . '</tbody></table></div></div></div></div>'
            . '<script src="/assets/js/admin-bulk.js" defer></script></body></html>';
        exit(0);
    }

    if ($mode !== 'member') {
        fwrite(STDERR, "Modus fehlt\n");
        exit(2);
    }

    // enqueueEditorAssets() schreibt die Asset-Tags direkt in die Ausgabe (wie im Mitgliederprofil an der Stelle des Feldes).
    ob_start();
    $editor = (new \CMS\Services\EditorJs\EditorJsAssetService())->render('bio', $content, [
        'height' => 320,
        'context' => 'member_bio',
        'content_width' => 760,
        'aria_label' => 'Biografie',
    ]);
    $editor = (string) ob_get_clean() . $editor;
    $styles = implode('', array_map(static fn (string $css): string => '<link rel="stylesheet" href="' . htmlspecialchars(cms_asset_url($css), ENT_QUOTES) . '">', memberHeadStylesheets()));
    $filler = str_repeat('<p>Weitere Profilangaben und Hinweise im Mitgliederbereich.</p>', 12);

    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Profil – Test</title>' . $styles . '</head>'
        . '<body class="member-body"><div class="page member-layout"><div class="page-wrapper member-page-wrapper"><main id="main-content" class="page-body">'
        . '<div class="container-xl"><form id="profileForm" method="post" action="#"><div class="card"><div class="card-body">'
        . '<label class="form-label" for="bio">Biografie</label>' . $editor
        . '</div></div></form>' . $filler . '</div></main>'
        . '<footer class="footer member-footer"><div class="container-xl">Fußzeile des Mitgliederbereichs</div></footer>'
        . '</div></div></body></html>';
}
