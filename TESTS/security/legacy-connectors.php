<?php
/**
 * Verwaiste Connectoren (Audit 4.3, AP-432-04: QUER-05).
 *
 * Gemessen vor 4.3.2: `CMS\Services\ElfinderService::handleConnectorRequest()` war seit 2.7.373 ohne Route und ohne
 * Bibliothek, kam aber mit dem Zusammenführen in 60c6caee2 als einzelne Datei zurück. Der Connector hätte ohne Anmeldung,
 * CSRF-Token und Upload-Grenzen einen Dateimanager über ganz `uploads/` geöffnet, sobald ein Plugin elFinder mitbringt.
 * Die Auslieferung alter Vorschaubilder unter `uploads/.elfinder/.tmb/` (MediaDeliveryService) blieb bis 4.3.5 als Ausnahme
 * von der Sperre versteckter Pfade bestehen; seit 4.3.6 (FILES-10) ist sie entfernt.
 *
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('Audit 4.3 QUER-05: kein verwaister elFinder-Connector', static function (): void {
    T::check(!is_file(ABSPATH . 'core/Services/ElfinderService.php'), 'ElfinderService ist entfernt');
    T::check(!class_exists('CMS\\Services\\ElfinderService'), 'Klasse ElfinderService ist nicht mehr ladbar');

    $hits = [];
    foreach (['core', 'admin', 'member', 'plugins', 'themes'] as $dir) {
        $root = ABSPATH . $dir;
        if (!is_dir($root)) {
            continue;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (str_contains($source, 'elFinderConnector') || str_contains($source, 'ElfinderService')) {
                $hits[] = substr($file->getPathname(), strlen(ABSPATH));
            }
        }
    }
    T::same([], $hits, 'kein Quelltext ruft einen elFinder-Connector auf');

    $router = (string) file_get_contents(ABSPATH . 'core/Routing/ApiRouter.php');
    T::check(!str_contains($router, '/media/elfinder'), 'keine elFinder-Route im ApiRouter');
});

T::run('Audit 4.3.6 FILES-10: keine Ausnahme mehr für elFinder-Vorschaubilder', static function (): void {
    foreach (['UPLOAD_URL' => 'https://example.test/uploads', 'SITE_URL' => 'https://example.test'] as $constant => $value) {
        if (!defined($constant)) {
            define($constant, $value);
        }
    }
    $auth = new ReflectionProperty(\CMS\Auth::class, 'instance');
    $authBefore = $auth->getValue();
    $auth->setValue(null, (new ReflectionClass(\CMS\Auth::class))->newInstanceWithoutConstructor());
    try {
        // Gemessen vor 4.3.6: Der Hash l1_<base64("foo.png")> wurde zu foo.png aufgelöst und der versteckte Pfad freigegeben.
        $thumb = '/uploads/.elfinder/.tmb/l1_Zm9vLnBuZw.png';
        T::same($thumb, \CMS\Services\MediaDeliveryService::getInstance()->normalizeAdminVisibleUrl($thumb), 'Vorschaubild-Pfad wird nicht mehr als Auslieferungs-URL freigegeben');
        T::same(rtrim(SITE_URL, '/') . '/media-file?path=.elfinder%2F.tmb%2Fl1_Zm9vLnBuZw.png', \CMS\Services\MediaDeliveryService::getInstance()->normalizeAdminVisibleUrl(rtrim(SITE_URL, '/') . '/media-file?path=.elfinder%2F.tmb%2Fl1_Zm9vLnBuZw.png'), 'auch über /media-file');
    } finally {
        $auth->setValue(null, $authBefore);
    }

    T::check(stripos((string) file_get_contents(ABSPATH . 'core/Services/MediaDeliveryService.php'), 'elfinder') === false, 'MediaDeliveryService: keine elFinder-Sonderregel');
    T::check(!str_contains((string) file_get_contents(ABSPATH . 'admin/modules/seo/PerformanceModule.php'), '.elfinder'), 'PerformanceModule: keine elFinder-Pfade mehr (versteckte Ordner allgemein ausgenommen)');
    $audit = (string) file_get_contents(ABSPATH . 'admin/modules/security/SecurityAuditModule.php');
    T::check(str_contains($audit, "is_dir(\$uploadsDir . '.elfinder')") && str_contains($audit, 'Altbestand uploads/.elfinder'), 'Sicherheitsprüfung meldet uploads/.elfinder als Altbestand');
});
