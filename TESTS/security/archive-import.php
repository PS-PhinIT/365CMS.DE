<?php
/**
 * Audit 4.2.0 (AP-06, Punkt 06.5): präparierte Archive gegen den Content-Exchange-Import. Ohne Datenbank.
 * Wird von TESTS/security/run.php eingebunden.
 *
 * Die Archive entstehen zur Laufzeit mit ZipArchive (Zip-Slip, absolute Pfade, Backslash, Laufwerk, Doppelpunkt,
 * symbolische Links über die Unix-Attribute, zu viele Einträge, gefälschte Größenangaben per Byte-Patch im lokalen und
 * zentralen Header, doppelte Namen, Datei/Ordner-Kollision in beiden Reihenfolgen). Geprüft wird `ContentExchangeService::stageArchive()`,
 * also der Code hinter dem Upload unter Inhalte → Import/Export nach der Prüfung von Upload, Endung und 256 MB.
 * Der private Speicher wird für die Dauer der Prüfung auf ein temporäres Verzeichnis umgelenkt.
 */

declare(strict_types=1);

use CMS\MigrationManager;
use CMS\Services\Exchange\ContentExchangeService;
use CMS\Services\PrivateStorageService;

if (!function_exists('__')) {
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}

T::run('AP-06 / 06.5: präparierte Archive gegen den Content-Exchange-Import', static function (): void {
    if (!class_exists(\ZipArchive::class)) {
        T::info('ext-zip fehlt: Archivprüfung übersprungen');

        return;
    }

    $base = sys_get_temp_dir() . '/cms-archive-import-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $private = $base . '/private/';
    $zips = $base . '/zips/';
    mkdir($private, 0777, true);
    mkdir($zips, 0777, true);

    // Privaten Speicher nur für diese Prüfung umlenken (Singleton, ursprünglichen Wert danach zurücksetzen).
    $storage = PrivateStorageService::getInstance();
    $rootProperty = new ReflectionProperty(PrivateStorageService::class, 'root');
    $previousRoot = $rootProperty->getValue($storage);
    $rootProperty->setValue($storage, $private);

    $manifest = static fn (array $files): string => (string) json_encode([
        'format' => ContentExchangeService::FORMAT,
        'format_version' => ContentExchangeService::FORMAT_VERSION,
        'schema_version' => MigrationManager::SCHEMA_VERSION,
        'types' => [],
        'files' => $files,
    ]);
    /** @param list<array{0:string,1:string,2?:int}> $entries Name, Inhalt, optional Unix-Modus (z. B. 0120777 für einen Link) */
    $build = static function (string $name, array $entries, array $files = []) use ($zips, $manifest): string {
        $path = $zips . $name;
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('manifest.json', $manifest($files));
        foreach ($entries as $entry) {
            $zip->addFromString($entry[0], $entry[1]);
            if (isset($entry[2])) {
                $zip->setExternalAttributesIndex($zip->numFiles - 1, \ZipArchive::OPSYS_UNIX, $entry[2] << 16);
            }
        }
        $zip->close();

        return $path;
    };
    /** Größenangabe eines Eintrags im lokalen und im zentralen Header überschreiben. */
    $spoofSize = static function (string $path, string $entry, int $size): void {
        $bytes = (string) file_get_contents($path);
        for ($i = strpos($bytes, "PK\x01\x02"); $i !== false; $i = strpos($bytes, "PK\x01\x02", $i + 4)) {
            $length = unpack('v', substr($bytes, $i + 28, 2))[1];
            if (substr($bytes, $i + 46, $length) === $entry) {
                $bytes = substr_replace($bytes, pack('V', $size), $i + 24, 4);
            }
        }
        for ($i = strpos($bytes, "PK\x03\x04"); $i !== false; $i = strpos($bytes, "PK\x03\x04", $i + 4)) {
            $length = unpack('v', substr($bytes, $i + 26, 2))[1];
            if (substr($bytes, $i + 30, $length) === $entry) {
                $bytes = substr_replace($bytes, pack('V', $size), $i + 22, 4);
            }
        }
        file_put_contents($path, $bytes);
    };
    /** Eintragsnamen gleicher Länge in beiden Headern ersetzen (ZipArchive legt keine doppelten Namen an). */
    $renameEntry = static function (string $path, string $from, string $to): void {
        file_put_contents($path, str_replace($from, $to, (string) file_get_contents($path)));
    };
    $names = static function (string $path): array {
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::RDONLY);
        $list = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $list[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();

        return $list;
    };

    $service = (new ReflectionClass(ContentExchangeService::class))->newInstanceWithoutConstructor();
    $staging = $private . 'exchange/import/';
    $marker = 'evil-' . bin2hex(random_bytes(4)) . '.php';
    $outside = [sys_get_temp_dir() . '/' . $marker, $base . '/' . $marker, $private . $marker, $private . 'exchange/' . $marker, $staging . $marker];
    $stagings = static fn (): array => glob($staging . '*', GLOB_ONLYDIR) ?: [];

    try {
        $data = "{\"a\":1}\n";
        $ok = $service->stageArchive($build('ok.zip', [['data/posts.jsonl', $data]], ['data/posts.jsonl' => hash('sha256', $data)]));
        T::check(($ok['success'] ?? false) === true, 'gültiges Archiv wird angenommen (Gegenprobe)');
        $accepted = count($stagings());

        $entryName = [
            'Zip-Slip ../' => '../' . $marker,
            'Zip-Slip data/../../' => 'data/../../' . $marker,
            'Zip-Slip files/media/../../../../' => 'files/media/../../../../' . $marker,
            'absoluter Pfad' => sys_get_temp_dir() . '/' . $marker,
            'Backslash-Pfad' => 'data\\..\\..\\' . $marker,
            'Laufwerksbuchstabe' => 'C:/' . $marker,
            'Doppelpunkt im Namen' => 'data/a:b.jsonl',
            'außerhalb von data/ und files/' => $marker,
        ];
        foreach ($entryName as $label => $entry) {
            $zipPath = $build('name-' . md5($label) . '.zip', [[$entry, '<?php echo 1;']]);
            if (!in_array($entry, $names($zipPath), true)) {
                T::info($label . ': ZipArchive hat den Namen verändert, Fall übersprungen');
                continue;
            }
            $result = $service->stageArchive($zipPath);
            T::check(($result['success'] ?? true) === false && ($result['error'] ?? '') === 'exchange.error.entry_name', $label . ': abgelehnt (entry_name)');
        }

        // Symbolischer Link als Eintrag: wird nur als gewöhnliche Datei mit dem Linkziel als Inhalt entpackt.
        $link = $service->stageArchive($build('symlink.zip', [['files/media/link.jpg', '/etc/passwd', 0120777]], ['files/media/link.jpg' => hash('sha256', '/etc/passwd')]));
        T::check(($link['success'] ?? false) === true, 'Link-Eintrag mit passender Prüfsumme: angenommen');
        $linkFile = $staging . ($link['token'] ?? 'x') . '/files/media/link.jpg';
        T::check(is_file($linkFile) && !is_link($linkFile) && (string) file_get_contents($linkFile) === '/etc/passwd', 'Link-Eintrag ist eine gewöhnliche Datei (kein symbolischer Link, 11 Byte)');
        $accepted++;

        $linkDir = $service->stageArchive($build('symlink-dir.zip', [['files/d', $base, 0120777], ['files/d/' . $marker, 'x']]));
        T::check(($linkDir['success'] ?? true) === false && ($linkDir['error'] ?? '') === 'exchange.error.entry_name', 'Link als Ordner mit Datei darunter: abgelehnt (entry_name, bisher irreführend staging_missing)');
        T::check(!is_file($base . '/' . $marker), 'Link als Ordner: nichts im Linkziel geschrieben');

        $duplicatePath = $build('duplicate.zip', [['data/p.jsonl', 'gut'], ['data/q.jsonl', 'boese']], ['data/p.jsonl' => hash('sha256', 'gut')]);
        $renameEntry($duplicatePath, 'data/q.jsonl', 'data/p.jsonl');
        T::same(['manifest.json', 'data/p.jsonl', 'data/p.jsonl'], $names($duplicatePath), 'Archiv mit doppeltem Namen gebaut');
        $duplicate = $service->stageArchive($duplicatePath);
        T::check(($duplicate['success'] ?? true) === false && ($duplicate['error'] ?? '') === 'exchange.error.entry_name', 'doppelter Eintragsname: abgelehnt');

        // Datei/Ordner-Kollision in beiden Reihenfolgen (4.3.5): Steht „data/a/b.jsonl“ vor „data/a“, legte das Entpacken den
        // Ordner data/a an und fopen() auf den Ordner scheiterte mit PHP-Warnung und „not_zip“ statt „Unzulässiger Eintrag“.
        $collisions = [
            'Datei vor Ordner (data/a, dann data/a/b.jsonl)' => [['data/a', 'x'], ['data/a/b.jsonl', 'y']],
            'Ordner vor Datei (data/a/b.jsonl, dann data/a)' => [['data/a/b.jsonl', 'y'], ['data/a', 'x']],
            'Ordner tiefer vor Datei (files/m/n/o.jpg, dann files/m)' => [['files/m/n/o.jpg', 'y'], ['files/m', 'x']],
        ];
        foreach ($collisions as $label => $entries) {
            $files = [];
            foreach ($entries as [$entry, $content]) {
                $files[$entry] = hash('sha256', $content);
            }
            $zipPath = $build('collision-' . md5($label) . '.zip', $entries, $files);
            $warnings = [];
            set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
                $warnings[] = $message;

                return true;
            });
            try {
                $collision = $service->stageArchive($zipPath);
            } finally {
                restore_error_handler();
            }
            T::check(($collision['success'] ?? true) === false && ($collision['error'] ?? '') === 'exchange.error.entry_name', $label . ': abgelehnt (entry_name), ist ' . (string) ($collision['error'] ?? 'angenommen'));
            T::same([], $warnings, $label . ': keine PHP-Warnung');
        }

        $unlisted = $service->stageArchive($build('unlisted.zip', [['data/extra.jsonl', 'x']]));
        T::check(($unlisted['success'] ?? true) === false && ($unlisted['error'] ?? '') === 'exchange.error.checksum_file', 'Datei ohne Eintrag im Manifest: abgelehnt');

        // Gefälschte Größenangaben.
        $big = str_repeat('A', 200000);
        $small = $build('spoof-small.zip', [['data/big.jsonl', $big]], ['data/big.jsonl' => hash('sha256', $big)]);
        $spoofSize($small, 'data/big.jsonl', 1);
        $spoofed = $service->stageArchive($small);
        T::check(($spoofed['success'] ?? true) === false && ($spoofed['error'] ?? '') === 'exchange.error.too_large_extracted', 'Größe 1 Byte angegeben, 200 KB enthalten: abgelehnt');
        $huge = $build('spoof-huge.zip', [['data/a.jsonl', 'x'], ['data/b.jsonl', 'y']], ['data/a.jsonl' => hash('sha256', 'x'), 'data/b.jsonl' => hash('sha256', 'y')]);
        $spoofSize($huge, 'data/a.jsonl', 0x7FFFFFF0);
        $spoofSize($huge, 'data/b.jsonl', 0x7FFFFFF0);
        $hugeResult = $service->stageArchive($huge);
        T::check(($hugeResult['success'] ?? true) === false && ($hugeResult['error'] ?? '') === 'exchange.error.too_large_extracted', 'zwei Einträge mit je ~2 GB Angabe: abgelehnt (Summe über 2 GB)');

        $many = new \ZipArchive();
        $manyPath = $zips . 'too-many.zip';
        $many->open($manyPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $many->addFromString('manifest.json', $manifest([]));
        for ($i = 0; $i < ContentExchangeService::MAX_ENTRIES; $i++) {
            $many->addFromString('data/' . $i . '.jsonl', '');
            $many->setCompressionIndex($i + 1, \ZipArchive::CM_STORE);
        }
        $many->close();
        $manyResult = $service->stageArchive($manyPath);
        T::check(($manyResult['success'] ?? true) === false && ($manyResult['error'] ?? '') === 'exchange.error.entries', (ContentExchangeService::MAX_ENTRIES + 1) . ' Einträge: abgelehnt');

        T::same([], array_values(array_filter($outside, 'file_exists')), 'keine Datei außerhalb des Staging-Verzeichnisses geschrieben');
        T::same($accepted, count($stagings()), 'abgelehnte Archive hinterlassen kein Staging-Verzeichnis');

        $source = (string) file_get_contents(ABSPATH . 'core/Services/Exchange/ContentExchangeService.php');
        T::check(str_contains($source, '$zip->getStreamIndex($index)') && !str_contains($source, '->extractTo('), 'Entpacken je Index mit begrenzter Kopie, kein extractTo()');
    } finally {
        $rootProperty->setValue($storage, $previousRoot);
        exec('rm -rf ' . escapeshellarg($base));
    }
});

T::run('AP-06 / 06.5: ungenutzter Plugin-ZIP-Upload ohne Größenprüfung nach dem Entpacken ist entfernt', static function (): void {
    // PluginManager::installPlugin(array) prüfte nur die Größenangaben im Archiv und entpackte mit extractTo(); ein
    // Archiv mit gefälschter Größe (1 Byte angegeben, 64 MiB enthalten) wurde vollständig entpackt. Es gab keinen Aufrufer.
    $source = (string) file_get_contents(ABSPATH . 'core/PluginManager.php');
    T::check(!str_contains($source, '->extractTo(') && !str_contains($source, 'validateUploadedPluginArchive'), 'PluginManager entpackt keine ZIP-Archive mehr');
    $manager = (new ReflectionClass(\CMS\PluginManager::class))->newInstanceWithoutConstructor();
    $result = $manager->installPlugin(['tmp_name' => __FILE__, 'name' => 'demo.zip', 'size' => 1]);
    T::check(is_string($result) && str_contains($result, 'nicht mehr unterstützt'), 'installPlugin(array) bleibt aufrufbar und lehnt ab (kein Fatal Error für fremden Code)');

    $callers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABSPATH, FilesystemIterator::SKIP_DOTS)) as $item) {
        if ($item->isFile() && $item->getExtension() === 'php' && preg_match('/installPlugin\(\s*\$_FILES/', (string) file_get_contents($item->getPathname())) === 1) {
            $callers[] = substr($item->getPathname(), strlen(ABSPATH));
        }
    }
    T::same([], $callers, 'kein Aufrufer mit hochgeladener Datei im CMS');
});

T::run('4.3.5: Update, Sicherung und Doku-Sync lehnen doppelte Einträge und Datei/Ordner-Kollisionen vor extractTo() ab', static function (): void {
    if (!class_exists(\ZipArchive::class)) {
        T::info('ext-zip fehlt: Archivprüfung übersprungen');

        return;
    }
    require_once ABSPATH . 'admin/modules/system/DocumentationGithubZipSync.php';

    $base = sys_get_temp_dir() . '/cms-archive-extract-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($base, 0777, true);
    /** @param list<array{0:string,1:string|null}> $entries Name, Inhalt (null = Ordner-Eintrag) */
    $build = static function (string $name, array $entries, array $rename = []) use ($base): string {
        $path = $base . '/' . $name . '.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as [$entry, $content]) {
            $content === null ? $zip->addEmptyDir($entry) : $zip->addFromString($entry, $content);
        }
        $zip->close();
        foreach ($rename as $from => $to) {
            // gleiche Länge: Name in lokalem und zentralem Header ersetzen (ZipArchive legt keine doppelten Namen an)
            file_put_contents($path, str_replace($from, $to, (string) file_get_contents($path)));
        }

        return $path;
    };
    $checkers = [
        'UpdateService::validateZipEntries' => static function (\ZipArchive $zip): bool {
            $service = (new ReflectionClass(\CMS\Services\UpdateService::class))->newInstanceWithoutConstructor();

            return (bool) (new ReflectionMethod($service, 'validateZipEntries'))->invoke($service, $zip);
        },
        'BackupService::inspectRestoreArchive' => static function (\ZipArchive $zip): bool {
            $service = (new ReflectionClass(\CMS\Services\BackupService::class))->newInstanceWithoutConstructor();

            return (bool) ((new ReflectionMethod($service, 'inspectRestoreArchive'))->invoke($service, $zip)['valid'] ?? false);
        },
        'DocumentationGithubZipSync::validateZipEntries' => static function (\ZipArchive $zip): bool {
            $sync = (new ReflectionClass(\DocumentationGithubZipSync::class))->newInstanceWithoutConstructor();

            return (bool) (new ReflectionMethod($sync, 'validateZipEntries'))->invoke($sync, $zip);
        },
    ];
    $cases = [
        'gültig mit Ordner-Einträgen (Gegenprobe)' => [true, $build('ok', [['uploads/', null], ['uploads/a/', null], ['uploads/a/b.txt', 'x'], ['uploads/c.txt', 'y']])],
        'doppelter Dateiname' => [false, $build('dup', [['uploads/p.txt', 'gut'], ['uploads/q.txt', 'boese']], ['uploads/q.txt' => 'uploads/p.txt'])],
        'Datei vor Ordner' => [false, $build('file-first', [['uploads/a', 'x'], ['uploads/a/b.txt', 'y']])],
        'Ordner vor Datei' => [false, $build('folder-first', [['uploads/a/b.txt', 'y'], ['uploads/a', 'x']])],
        'doppelter Name über leeres Segment (a//b)' => [false, $build('dslash-dup', [['uploads/p.txt', 'gut'], ['uploads//p.txt', 'boese']])],
        'Kollision über leeres Segment (a//b)' => [false, $build('dslash-col', [['uploads/a', 'x'], ['uploads//a/b.txt', 'y']])],
        'Ordner-Eintrag vor Datei gleichen Namens' => [false, $build('dir-entry', [['uploads/a/', null], ['uploads/x', 'z']], ['uploads/x' => 'uploads/a'])],
    ];

    $names = static function (string $path): array {
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::RDONLY);
        $list = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $list[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();

        return $list;
    };
    T::same(['uploads/p.txt', 'uploads/p.txt'], $names($cases['doppelter Dateiname'][1]), 'Archiv mit doppeltem Namen gebaut');
    T::same(['uploads/a/', 'uploads/a'], $names($cases['Ordner-Eintrag vor Datei gleichen Namens'][1]), 'Archiv mit Ordner- und Datei-Eintrag gleichen Namens gebaut');

    try {
        foreach ($cases as $label => [$expected, $path]) {
            $zip = new \ZipArchive();
            if (!T::check($zip->open($path, \ZipArchive::RDONLY) === true, $label . ': Archiv lesbar')) {
                continue;
            }
            foreach ($checkers as $checker => $check) {
                T::same($expected, $check($zip), $checker . ': ' . $label . ($expected ? ' angenommen' : ' abgelehnt'));
            }
            $zip->close();
        }
    } finally {
        exec('rm -rf ' . escapeshellarg($base));
    }
});
