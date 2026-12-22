<?php
/**
 * Verwaiste Connectoren (Audit 4.3, AP-432-04: QUER-05).
 *
 * Gemessen vor 4.3.2: `CMS\Services\ElfinderService::handleConnectorRequest()` war seit 2.7.373 ohne Route und ohne
 * Bibliothek, kam aber mit dem Zusammenführen in 60c6caee2 als einzelne Datei zurück. Der Connector hätte ohne Anmeldung,
 * CSRF-Token und Upload-Grenzen einen Dateimanager über ganz `uploads/` geöffnet, sobald ein Plugin elFinder mitbringt.
 * Die Auslieferung alter Vorschaubilder unter `uploads/.elfinder/.tmb/` (MediaDeliveryService) bleibt bestehen.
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
