<?php
/**
 * Teil von public-upload: Website unter `SITE_URL` mit Unterordner (`https://host/cms`). Umleitungen und der Link zur Anmeldung bleiben in der
 * Installation. Stellt Konfiguration und Router der Testinstallation um und danach zurück.
 */

declare(strict_types=1);

T::run('SITE_URL mit Unterordner', static function () use ($site, $stelle, $dom, $hole, $ansicht, $datei, $png, $alt, $zahl): void {
    $token = (string) $stelle("Hoch::leere(); Hoch::ohneBegrenzung(); Hoch::stelle(['access_invitation' => '1', 'access_password' => '1', 'password' => 'Sesam öffne dich', 'access_login' => '1']); return CMS\\Services\\PublicUpload\\UploadInvitationService::getInstance()->create(['label' => 'Unterordner', 'max_submissions' => 2], 1)['token'];");
    $vorher = [];
    foreach (['config/app.php', 'private/live-router.php'] as $name) {
        $vorher[$name] = (string) file_get_contents("{$site->dir}/{$name}");
    }
    $app = preg_replace(["~define\('SITE_URL',\s*'([^']+)'\)~", "~define\('SITE_URL_PATH',\s*'/'\)~"], ["define('SITE_URL', '$1/cms')", "define('SITE_URL_PATH', '/cms')"], $vorher['config/app.php'], -1, $ersetzt);
    T::same(2, $ersetzt, 'Konfiguration umgestellt');
    // Der Webserver gibt /cms/… an dieselbe index.php, alles andere gehört nicht zur Installation.
    $router = str_replace('$root = (string) $_SERVER[\'DOCUMENT_ROOT\'];', "if (!str_starts_with((string) \$_SERVER['REQUEST_URI'], '/cms/')) {\n    http_response_code(404);\n    return true;\n}\n\$root = (string) \$_SERVER['DOCUMENT_ROOT'];", $vorher['private/live-router.php']);
    // OPcache sieht geänderte Dateien erst nach `opcache.revalidate_freq` Sekunden.
    $warte = static fn (): int => sleep((int) ini_get('opcache.revalidate_freq') + 1);
    try {
        file_put_contents($site->dir . '/config/app.php', $app);
        file_put_contents($site->dir . '/private/live-router.php', $router);
        $warte();
        $gast = $site->newJar();
        $seite = $dom($site->request('/cms/en/upload', $gast));
        $form = $seite->querySelector('.cms-upload form');
        T::same(['/cms/en/upload', true], [$form?->getAttribute('action'), str_starts_with((string) $seite->querySelector('.cms-upload a[href*="cms-login"]')?->getAttribute('href'), '/cms/en/cms-login?redirect=%2Fcms%2Fen%2Fupload')], 'Formular und Anmeldung mit Unterordner');
        $frei = $site->request('/cms/en/upload', $gast, ['action' => 'unlock', 'csrf_token' => (string) $form?->querySelector('input[name=csrf_token]')?->getAttribute('value'), 'upload_password' => 'Sesam öffne dich']);
        T::same([303, '/cms/en/upload'], [$frei['status'], $frei['location']], 'nach dem Passwort');

        $gast = $site->newJar();
        $zwischen = (string) $dom($site->request('/cms/upload?invitation=' . $token, $gast))->querySelector('meta[http-equiv="refresh"]')?->getAttribute('content');
        $ziel = $site->request(substr($zwischen, strlen('0;url=')), $gast);
        T::same([303, '/cms/upload'], [$ziel['status'], $ziel['location']], 'nach dem Einladungslink');
        $offen = $hole('/cms/upload', $gast);
        T::same('form', $ansicht($offen), 'Formular offen');
        $fertig = $site->request('/cms/upload', $gast, ['csrf_token' => (string) $dom($offen)->querySelector('[data-upload-form] input[name=csrf_token]')?->getAttribute('value'), '_ts' => $alt, 'consent' => '1', 'files[0]' => $datei('bild.png', $png)]);
        T::same([303, '/cms/upload?done=1', 1], [$fertig['status'], $fertig['location'], $zahl('SELECT COUNT(*) FROM cms_upload_submissions')], 'nach dem Absenden');
    } finally {
        foreach ($vorher as $name => $inhalt) {
            file_put_contents("{$site->dir}/{$name}", $inhalt);
        }
        $warte();
        $stelle("Hoch::leere(); CMS\\Services\\PublicUpload\\PublicUploadSettings::getInstance()->save(['enabled' => '0']); return 1;");
    }
});
