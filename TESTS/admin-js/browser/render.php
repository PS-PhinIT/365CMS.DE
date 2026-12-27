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
