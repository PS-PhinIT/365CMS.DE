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
});

T::run('Audit 4.3.6 FILES-10: Performance-Scan überspringt versteckte Upload-Ordner, Sicherheitsprüfung meldet .elfinder', static function (): void {
    if (!function_exists('proc_open')) {
        T::info('proc_open nicht verfügbar: Prüfung übersprungen');

        return;
    }
    // Eigener Prozess, damit UPLOAD_PATH bewusst vom Ordner ABSPATH/uploads abweicht (wie bei einer eigenen Konfiguration).
    $work = sys_get_temp_dir() . '/cms-436-files10-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($work . '/daten/uploads/.elfinder/.tmb', 0777, true);
    mkdir($work . '/ohne/uploads/bilder', 0777, true);
    file_put_contents($work . '/child.php', '<?php
declare(strict_types=1);
define("ABSPATH", ' . var_export(ABSPATH, true) . ');
define("UPLOAD_PATH", ' . var_export($work . '/daten/uploads/', true) . ');
require ABSPATH . "includes/functions/escaping.php";
require ABSPATH . "admin/modules/seo/PerformanceModule.php";
require ABSPATH . "admin/modules/security/SecurityAuditModule.php";
$perf = (new ReflectionClass(PerformanceModule::class))->newInstanceWithoutConstructor();
$exclude = (new ReflectionMethod(PerformanceModule::class, "shouldExcludeMediaPath"))->getClosure($perf);
$paths = [
    ABSPATH . "uploads/.elfinder/.tmb/x.png", ABSPATH . "uploads/a/.hidden/x.jpg", ABSPATH . "uploads/.versteckt.jpg",
    ABSPATH . "uploads/bilder/x.jpg", ABSPATH . "uploads/bilder/foto.v2.jpg",
    UPLOAD_PATH . ".elfinder/.tmb/x.png", UPLOAD_PATH . "a/.hidden/x.jpg", UPLOAD_PATH . "bilder/x.jpg",
    ABSPATH . "cache/performance-webp-backups/x.jpg", "/anderswo/.hidden/x.jpg",
];
$result = ["exclude" => []];
foreach ($paths as $path) {
    $result["exclude"][] = $exclude($path);
}
$audit = (new ReflectionClass(SecurityAuditModule::class))->newInstanceWithoutConstructor();
$check = method_exists($audit, "buildLegacyElfinderCheck")
    ? (new ReflectionMethod(SecurityAuditModule::class, "buildLegacyElfinderCheck"))->getClosure($audit)
    : static fn (array $dirs): string => "Methode fehlt";
$result["found"] = $check([ABSPATH . "uploads/", UPLOAD_PATH]);
$result["none"] = $check([' . var_export($work . '/ohne/uploads/', true) . ', ""]);
echo json_encode($result);
');
    try {
        $process = proc_open([PHP_BINARY, $work . '/child.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        proc_close($process);
        $result = json_decode($output, true);
        T::check(is_array($result), 'Kindprozess liefert ein Ergebnis' . ($errors !== '' ? ': ' . trim($errors) : ''));
        if (!is_array($result)) {
            return;
        }
        // Gemessen vor der Nachbesserung: UPLOAD_PATH wurde nicht beachtet (Position 6 und 7 false), und die Prüfung auf
        // .elfinder kannte nur ABSPATH/uploads.
        T::same([true, true, true, false, false, true, true, false, true, false], $result['exclude'],
            'ausgenommen: versteckte Ordner/Dateien unter ABSPATH/uploads und UPLOAD_PATH, WebP-Sicherungen; nicht: normale Bilder, Pfade außerhalb');
        T::same(['name' => 'Altbestand uploads/.elfinder', 'status' => 'warning',
            'detail' => 'Der Ordner ' . $work . '/daten/uploads/.elfinder stammt vom entfernten Dateimanager elFinder (vor 4.3.2) und wird nicht mehr verwendet. Ordner samt Inhalt löschen.'],
            $result['found'], 'Sicherheitsprüfung meldet einen Ordner .elfinder im Upload-Verzeichnis mit Pfad');
        T::same(null, $result['none'], 'ohne Ordner .elfinder keine Meldung');
    } finally {
        foreach (['/daten/uploads/.elfinder/.tmb', '/daten/uploads/.elfinder', '/daten/uploads', '/daten', '/ohne/uploads/bilder', '/ohne/uploads', '/ohne'] as $sub) {
            @rmdir($work . $sub);
        }
        @unlink($work . '/child.php');
        @rmdir($work);
    }

    $audit = (string) file_get_contents(ABSPATH . 'admin/modules/security/SecurityAuditModule.php');
    T::check(preg_match('/\\$this->buildLegacyElfinderCheck\(\[\$uploadsDir, defined\(\'UPLOAD_PATH\'\)/', $audit) === 1, 'performChecks() prüft ABSPATH/uploads und UPLOAD_PATH');
});
