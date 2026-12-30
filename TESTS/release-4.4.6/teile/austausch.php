<?php
declare(strict_types=1);

// Teil von release-4.4.6: Medien, Import/Export, Tabellen, Verwendungsindex und die Listen dazu.

$repo = dirname(__DIR__, 3);

T::run('Medien-Tools: Der Probelauf fragt nicht nach', static function () use ($repo): void {
    $view = (string) file_get_contents($repo . '/CMS/admin/views/performance/media.php');
    T::same(1, preg_match('/value="dry_run"[^>]*data-confirm-skip/', $view), 'Probelauf ohne Bestätigung');
    T::same(0, preg_match('/value="convert"[^>]*data-confirm-skip/', $view), 'Konvertierung fragt weiter');
    if (trim((string) shell_exec('command -v node')) === '') {
        T::info('Node fehlt, Verhalten von initConfirmForms() nicht geprüft');

        return;
    }
    // initConfirmForms() mit nachgebildetem Formular ausführen: Wird das Absenden angehalten?
    $script = <<<'JS'
const source = require('fs').readFileSync(process.argv[2], 'utf8');
const body = source.slice(source.indexOf('function initConfirmForms()'));
let depth = 0, end = 0;
for (let i = body.indexOf('{'); i < body.length; i++) {
    if (body[i] === '{') depth++;
    if (body[i] === '}' && --depth === 0) { end = i + 1; break; }
}
class HTMLFormElement {}
const form = Object.assign(new HTMLFormElement(), {dataset: {confirmMessage: 'Sicher?'}, listeners: {}, querySelectorAll: () => [], addEventListener(type, fn) { this.listeners[type] = fn; }});
const document = {querySelectorAll: () => [form]};
let asked = 0;
const cmsConfirm = () => { asked++; };
eval(body.slice(0, end) + '; initConfirmForms();');
const submit = (skip) => { let stopped = false; form.listeners.submit({submitter: {hasAttribute: (name) => skip && name === 'data-confirm-skip'}, preventDefault() { stopped = true; }}); return stopped; };
console.log(JSON.stringify([submit(true), asked, submit(false), asked]));
JS;
    $file = (string) tempnam(sys_get_temp_dir(), 'cms446');
    file_put_contents($file, $script);
    T::same('[false,0,true,1]', trim((string) shell_exec('node ' . escapeshellarg($file) . ' ' . escapeshellarg($repo . '/CMS/assets/js/admin.js') . ' 2>&1')), 'ohne Rückfrage abgeschickt, sonst angehalten');
    unlink($file);
});

T::run('Sprachfassungen: jede Abfrage nennt die Website', static function () use ($repo): void {
    // Der eindeutige Index beginnt mit site_id; ohne diese Spalte liest die Datenbank die ganze Tabelle.
    $missing = [];
    foreach (['core/Services/Links', 'core/Services/Content/Translation', 'core/Services/PublicApi', 'core/Services/SiteTable'] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/CMS/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            preg_match_all('/(?:content_translations|TranslationRepository::TABLE|\{\$this->table\})(?:(?!;\n).){0,120}?(?:WHERE|ON)\s(?:(?!;\n).){0,160}?entity_type\s*=/s', (string) file_get_contents((string) $file), $queries);
            foreach ($queries[0] as $query) {
                if (!str_contains($query, 'site_id')) {
                    $missing[] = $file->getBasename() . ': ' . preg_replace('/\s+/', ' ', $query);
                }
            }
        }
    }
    T::same([], $missing, 'site_id in WHERE oder ON');
});

if (!LiveSite::configured()) {
    T::info('Datenbankteil ' . LiveSite::skipNotice());

    return;
}

$site = LiveSite::start('audit446austausch');
$pdo = $site->pdo();
$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
$value = static function (string $sql, array $params = []) use ($pdo): mixed {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchColumn();
};
$insert = static function (string $table, array $row) use ($pdo): int {
    $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) $pdo->lastInsertId();
};
$act = static function (string $page, array $post) use ($site, $jar): string {
    $response = $site->request($page, $jar, $post + ['csrf_token' => LiveSite::csrfToken($site->request($page, $jar)['body'], '<main')]);

    return $response['status'] === 302 ? $site->request((string) preg_replace('#^https?://[^/]+#', '', $response['location']), $jar)['body'] : $response['body'];
};
/** Code mit gestartetem CMS (Hooks, Provider, Sprachen) in eigenem Prozess; letzte Ausgabezeile als JSON. */
$cms = static function (string $code) use ($site): mixed {
    $output = $site->runPhp("define('CMS_MODE', 'cron');\nrequire_once CORE_PATH . 'autoload.php';\nCMS\\Bootstrap::instance();\n"
        . "(new ReflectionProperty(CMS\\Auth::class, 'currentUser'))->setValue(CMS\\Auth::instance(), CMS\\Database::instance()->get_row('SELECT * FROM cms_users ORDER BY id LIMIT 1'));\n"
        . '$result = (static function (): mixed {' . $code . "})();\necho \"\\n@@\", json_encode(\$result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);");
    $position = strrpos($output, "\n@@");
    T::check($position !== false && trim(substr($output, 0, (int) $position)) === '', 'Lauf ohne Fehlerausgabe', mb_substr($output, 0, 1500) . ($position === false ? substr((string) @file_get_contents($site->dir . '/logs/error.log'), -1500) : ''));

    return $position !== false ? json_decode(substr($output, $position + 3), true) : null;
};
$image = static function (string $path, int $width = 1600, int $color = 0x3366AA) use ($site): string {
    $file = $site->dir . '/uploads/' . $path;
    @mkdir(dirname($file), 0775, true);
    $canvas = imagecreatetruecolor($width, (int) ($width * 0.75));
    imagefill($canvas, 0, 0, $color);
    imagejpeg($canvas, $file, 80);

    return $file;
};
$editor = static fn (string $text): string => (string) json_encode(['time' => 1, 'blocks' => [['id' => 'p1', 'type' => 'paragraph', 'data' => ['text' => $text]]], 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

// Export aller Arten, Paket einer anderen Website daraus machen, importieren. `$types` grenzt den Export ein.
$exchange = <<<'PHP'
    $service = CMS\Services\Exchange\ContentExchangeService::getInstance();
    $service->setCapabilityChecker(static fn (): bool => true);
    $export = static function (array $types) use ($service): string {
        $job = $service->startExport($types, CMS\Services\ContentTypes\ExchangeFilter::fromArray(['include_media_files' => true]), 1)['job'];
        for ($i = 0; $i < 200; $i++) {
            $job = $service->stepExport((int) $job['id']);
            $file = (string) (($job['state'] ?? $job['job']['state'] ?? [])['file'] ?? '');
            if ($file !== '') {
                break;
            }
        }
        return (string) $service->stageArchive((string) $service->exportFile($file ?? ''))['token'];
    };
    $foreign = static function (string $token) use ($service): void {
        $dir = (new ReflectionMethod($service, 'stagingDir'))->invoke($service, $token, false);
        $manifest = json_decode((string) file_get_contents($dir . 'manifest.json'), true);
        $manifest['site_url'] = 'https://quelle.example.test';
        file_put_contents($dir . 'manifest.json', json_encode($manifest));
        foreach (glob($dir . 'data/*.jsonl') as $file) {
            file_put_contents($file, str_replace(SITE_URL, 'https://quelle.example.test', (string) file_get_contents($file)));
        }
    };
    $import = static function (string $token, string $strategy) use ($service): array {
        $id = (int) $service->startImport($token, ['strategy' => $strategy], 1)['job']['id'];
        for ($i = 0; $i < 200; $i++) {
            $service->stepImport($id);
            $job = CMS\Services\BatchJobService::getInstance()->find($id);
            if (!in_array($job['status'], ['pending', 'running'], true)) {
                break;
            }
        }
        return ['status' => $job['status'], 'report' => $job['state']['report'] ?? [], 'errors' => $job['errors'] ?? $job['last_error'] ?? []];
    };
PHP;

// ── Medien ──────────────────────────────────────────────────────────────

T::run('Medien: Ordner mit Umlaut und Leerzeichen', static function () use ($cms, $image, $site): void {
    $image('Größe & Maße/erstes bild.jpg');
    $result = $cms(<<<'PHP'
        require_once ABSPATH . 'admin/modules/media/MediaModule.php';
        $module = new MediaModule();
        $media = CMS\Services\MediaService::getInstance();
        $created = $module->createFolder('Früh ling', '');
        $renamed = $module->renameItem('Größe & Maße/erstes bild.jpg', 'zweites bild.jpg');
        $folder = $module->renameItem('Größe & Maße', 'Größen');
        $bad = $module->createFolder('neu', '../oben');
        $module->createFolder('Gäste', '');
        $reserved = $module->renameItem('Gaeste', 'mémber');
        return [
            !empty($created['success']), is_dir(ABSPATH . 'uploads/Frueh-ling'), !empty($renamed['success']),
            !empty($folder['success']), array_column($media->getItems('Groessen')['files'] ?? [], 'name'), !empty($bad['success']),
            CMS\Services\Media\ManagedPath::normalize('a/../b'), CMS\Services\Media\ManagedPath::normalize("a\0b"),
            !empty($reserved['success']), is_dir(ABSPATH . 'uploads/Gaeste'),
        ];
    PHP);
    T::same([true, true], array_slice((array) $result, 0, 2), 'neuer Ordner mit lesbarem Namen');
    T::same([true, true, ['zweites-bild.jpg']], array_slice((array) $result, 2, 3), 'bestehender Ordner lässt sich öffnen und umbenennen');
    T::same([false, '', ''], array_slice((array) $result, 5, 3), 'Pfade nach oben bleiben gesperrt');
    T::same([false, true], array_slice((array) $result, 8), 'kein Umbenennen auf den Namen eines Systemordners');
    T::check(is_file($site->dir . '/uploads/Groessen/zweites-bild.jpg'), 'Datei im umbenannten Ordner');
});

T::run('Medien: Umbenennen auf einen vorhandenen Namen', static function () use ($cms, $image, $site): void {
    $image('doppelt/a.jpg', 40);
    $image('doppelt/b.jpg', 40, 0xAA3366);
    $before = md5_file($site->dir . '/uploads/doppelt/b.jpg');
    $result = $cms(<<<'PHP'
        require_once ABSPATH . 'admin/modules/media/MediaModule.php';
        return (new MediaModule())->renameItem('doppelt/a.jpg', 'b.jpg');
    PHP);
    T::check(empty($result['success']) && str_contains((string) ($result['error'] ?? ''), 'b.jpg') && !str_contains((string) ($result['error'] ?? ''), 'Logs'), 'Meldung nennt den vergebenen Namen', json_encode($result, JSON_UNESCAPED_UNICODE));
    T::same($before, md5_file($site->dir . '/uploads/doppelt/b.jpg'), 'vorhandene Datei unverändert');
});

T::run('Medien: Archive, AAC und M4V hochladen', static function () use ($site, $jar, $cms): void {
    $html = $site->request('/admin/posts?action=edit', $jar)['body'];
    preg_match('/id="contentEditorEditorJsConfig" value="([^"]*)"/', $html, $m);
    $token = (string) (json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES), true)['csrfToken'] ?? '');
    $cms('$media = CMS\Services\MediaService::getInstance(); $s = $media->getSettings(); $s["allowed_types"] = ["image", "document", "video", "audio", "archive"]; $media->saveSettings($s); return true;');
    $samples = [
        'paket.rar' => "Rar!\x1A\x07\x00" . str_repeat("\0", 64), 'paket5.rar' => "Rar!\x1A\x07\x01\x00" . str_repeat("\0", 64),
        'ton.aac' => str_repeat("\xFF\xF1\x50\x80\x02\x1F\xFC" . str_repeat("\0", 9), 20),
        'film.mp4' => "\0\0\0\x18ftypM4V \0\0\0\0M4V mp42" . str_repeat("\0", 64),
    ];
    foreach ($samples as $name => $content) {
        $file = (string) tempnam(sys_get_temp_dir(), 'cms446');
        file_put_contents($file, $content);
        $answer = json_decode($site->request('/api/media?action=upload_file', $jar, ['csrf_token' => $token, 'file' => new CURLFile($file, 'application/octet-stream', $name)], ['X-CSRF-Token: ' . $token])['body'], true);
        T::same(1, (int) ($answer['success'] ?? 0), $name . ' (' . (new finfo(FILEINFO_MIME_TYPE))->file($file) . '): ' . ($answer['message'] ?? ''));
        file_put_contents($file, '<?php echo 1;');
        $answer = json_decode($site->request('/api/media?action=upload_file', $jar, ['csrf_token' => $token, 'file' => new CURLFile($file, 'application/octet-stream', $name)], ['X-CSRF-Token: ' . $token])['body'], true);
        T::same(0, (int) ($answer['success'] ?? 0), $name . ' mit PHP-Inhalt bleibt abgelehnt');
        unlink($file);
    }

    // „Bild per URL“: Der Abruf selbst ist nachgebildet, der Rest läuft im Webserver (dort prüft move_uploaded_file()).
    imagepng(imagecreatetruecolor(300, 200), $site->dir . '/private/fremd.png');
    file_put_contents($site->dir . '/abruf.php', <<<'PHP'
<?php
namespace CMS\Http {
    final class Client
    {
        private static ?self $instance = null;
        public static function getInstance(): self { return self::$instance ??= new self(); }
        public function get(string $url, array $options = []): array { return ['success' => true, 'status' => 200, 'body' => (string) file_get_contents(__DIR__ . '/private/fremd.png'), 'headers' => [], 'contentType' => 'image/png']; }
        public function __call(string $name, array $arguments): array { return ['success' => false, 'status' => 0, 'body' => '', 'headers' => [], 'contentType' => '', 'error' => 'aus']; }
    }
}
namespace {
    $_SERVER['REQUEST_URI'] = '/api/media?action=fetch_image';
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
    $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';
    require __DIR__ . '/index.php';
}
PHP);
    $answer = json_decode($site->request('/abruf.php?action=fetch_image', $jar, ['csrf_token' => $token, 'url' => 'https://bilder.example.test/fremd.png'], ['X-CSRF-Token: ' . $token])['body'], true);
    unlink($site->dir . '/abruf.php');
    T::same(1, (int) ($answer['success'] ?? 0), 'Bild per URL gespeichert: ' . ($answer['message'] ?? ''));
    T::check(count(glob($site->dir . '/uploads/editorjs/fremd*.png') ?: []) >= 1, 'Datei liegt in der Mediathek');
    $rest = $cms(<<<'PHP'
        $dir = CMS\Services\PrivateStorageService::getInstance()->path('editorjs-remote') . '/cms_ejs_';
        $left = count(array_filter(glob($dir . '*') ?: [], is_file(...)));
        touch($dir . 'alt', time() - 90000); touch($dir . 'neu');
        CMS\Services\EditorJs\EditorJsRemoteMediaService::cleanupExpired();
        $result = [$left, is_file($dir . 'alt'), is_file($dir . 'neu')];
        unlink($dir . 'neu');
        return $result;
    PHP);
    T::same([0, false, true], $rest, 'keine Reste; liegen gebliebene Dateien räumt der Cron');
});

T::run('Medien: Originale mit Endungen wie -banner oder -large', static function () use ($cms, $image): void {
    foreach (['kampagne/sommer.jpg', 'kampagne/sommer-banner.jpg', 'kampagne/winter-large.jpg', 'kampagne/herbst.jpg', 'kampagne/herbst-small.jpg'] as $index => $path) {
        $image($path, 900 + $index);
    }
    $result = $cms(<<<'PHP'
        $media = CMS\Services\MediaService::getInstance();
        $media->markAsUploaded('kampagne/sommer-banner.jpg');
        $root = ABSPATH . 'uploads/kampagne/';
        $before = [md5_file($root . 'sommer-banner.jpg')];
        $provider = new CMS\Services\Exchange\MediaExchangeProvider();
        $filter = CMS\Services\ContentTypes\ExchangeFilter::fromArray([]);
        $paths = []; $cursor = 0;
        do { $batch = $provider->exportBatch($filter, $cursor, 50); $paths = [...$paths, ...array_column($batch->records, 'path')]; $cursor = $batch->nextCursor; } while (!$batch->done);
        $own = array_values(array_filter($paths, static fn (string $p): bool => str_starts_with($p, 'kampagne/')));
        sort($own);
        $media->processImageDerivativeJobItem('kampagne/sommer.jpg', false, true);
        $sizes = is_file($root . 'sommer-small.jpg');
        $before[] = md5_file($root . 'sommer-banner.jpg');
        $media->deleteItem('kampagne/sommer.jpg');
        return [$own, $sizes, $provider->countExport($filter) >= 4, $before[0] === $before[1], is_file($root . 'sommer-banner.jpg'), is_file($root . 'sommer.jpg')];
    PHP);
    T::same(['kampagne/herbst.jpg', 'kampagne/sommer-banner.jpg', 'kampagne/sommer.jpg', 'kampagne/winter-large.jpg'], $result[0] ?? null, 'Export enthält eigene Dateien, erzeugte Größen nicht');
    T::same([true, true, true, true, false], array_slice((array) $result, 1), 'Vorschaubilder überschreiben, Löschen entfernt das eigene Bild nicht');
});

T::run('Medien: importierte Originale mit solchen Namen bleiben Originale', static function () use ($cms, $exchange, $image, $site): void {
    $image('import446/regal.jpg', 700);
    $image('import446/regal-banner.jpg', 640);
    $cms('return CMS\Services\MediaService::getInstance()->markAsUploaded("import446/regal-banner.jpg");');
    $token = $cms($exchange . 'return $export(["media"]);');
    $cms('$media = CMS\Services\MediaService::getInstance(); $media->deleteItem("import446/regal-banner.jpg"); return $media->deleteItem("import446/regal.jpg");');
    $result = $cms($exchange . '$import(' . var_export($token, true) . ', "skip"); $root = ABSPATH . "uploads/import446/"; $before = md5_file($root . "regal-banner.jpg");
        CMS\Services\MediaService::getInstance()->processImageDerivativeJobItem("import446/regal.jpg", false, true);
        return [is_file($root . "regal-small.jpg"), $before !== false && $before === md5_file($root . "regal-banner.jpg")];');
    T::same([true, true], $result, 'eingespielt und von den Vorschaubildern nicht überschrieben');
});

T::run('Medien: mehr als 10.000 Dateien im Export, Warnung vor zu großen Archiven', static function () use ($cms, $site): void {
    mkdir($site->dir . '/uploads/viele', 0775);
    for ($i = 0; $i < 10050; $i++) {
        file_put_contents($site->dir . '/uploads/viele/notiz-' . $i . '.txt', 'x');
    }
    $result = $cms(<<<'PHP'
        $provider = new CMS\Services\Exchange\MediaExchangeProvider();
        $count = $provider->countExport(CMS\Services\ContentTypes\ExchangeFilter::fromArray([]));
        $zip = new ZipArchive();
        $name = 'export-20260101-000000-' . str_repeat('a', 24) . '.zip';
        $dir = CMS\Services\PrivateStorageService::getInstance()->path('exchange') . '/exports';
        is_dir($dir) || mkdir($dir, 0700, true);
        $zip->open($dir . '/' . $name, ZipArchive::CREATE);
        for ($i = 0; $i < 50001; $i++) { $zip->addFromString('files/' . $i, ''); }
        $zip->close();
        $warn = new ReflectionMethod(CMS\Services\Exchange\ContentExchangeService::class, 'importLimitWarnings');
        $warnings = $warn->invoke(CMS\Services\Exchange\ContentExchangeService::getInstance(), $name);
        unlink($dir . '/' . $name);
        return [$count, $warnings];
    PHP);
    T::check((int) ($result[0] ?? 0) > 10050, 'alle Dateien gezählt: ' . ($result[0] ?? ''));
    T::check(count($result[1] ?? []) === 1 && str_contains((string) $result[1][0], '50.000'), 'Grenze des Imports genannt', json_encode($result[1] ?? null, JSON_UNESCAPED_UNICODE));
    array_map('unlink', glob($site->dir . '/uploads/viele/*') ?: []);
});

T::run('Mediathek: Seiten statt aller Dateien', static function () use ($site, $jar): void {
    mkdir($site->dir . '/uploads/ordner', 0775);
    mkdir($site->dir . '/uploads/ordner/unter', 0775);
    for ($i = 1; $i <= 250; $i++) {
        file_put_contents($site->dir . sprintf('/uploads/ordner/datei-%03d.txt', $i), $i % 2 === 0 ? 'gleich' : 'eigen ' . str_repeat('x', $i));
    }
    $count = static fn (string $html): int => preg_match_all('/data-media-row-type="file"/', $html);
    $first = $site->request('/admin/media?path=ordner&view=list', $jar)['body'];
    T::same(100, $count($first), 'erste Seite: 100 Dateien');
    T::check(str_contains($first, 'data-media-row-type="folder"') && str_contains($first, 'page=3') && str_contains($first, '250'), 'Ordner vorn, Seitenwahl mit Gesamtzahl');
    T::check(str_contains($first, '124 Duplikate'), 'Dubletten zählen über alle Seiten');
    $third = $site->request('/admin/media?path=ordner&view=list&page=3', $jar)['body'];
    T::same([50, 0], [$count($third), substr_count($third, 'data-media-row-type="folder"')], 'letzte Seite: Rest ohne Ordner');
    T::same(200, $count($site->request('/admin/media?path=ordner&view=list&per_page=200', $jar)['body']), '200 je Seite');
    T::check(str_contains($first, 'Alle auf dieser Seite auswählen'), 'Auswahl nennt ihren Umfang');
    T::check(strlen($first) < 3000000, 'Seite bleibt klein: ' . strlen($first));
});

// ── Import und Export ───────────────────────────────────────────────────

T::run('Import: Überschreiben behält Kategorien und Schlagwörter und legt eine Revision an', static function () use ($cms, $insert, $pdo, $value, $editor, $exchange): void {
    $news = $insert('post_categories', ['name' => 'News446', 'slug' => 'news446']);
    $tips = $insert('post_categories', ['name' => 'Tipps446', 'slug' => 'tipps446']);
    $tag = $insert('post_tags', ['name' => 'Tag446', 'slug' => 'tag446']);
    $dates = ['author_id' => 1, 'published_at' => '2026-01-02 10:00:00', 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-02 10:00:00'];
    $post = $insert('posts', ['title' => 'Mit Begriffen', 'slug' => 'mit-begriffen', 'content' => $editor('Alter Stand'), 'status' => 'published', 'category_id' => $news] + $dates);
    $bare = $insert('posts', ['title' => 'Ohne Begriffe', 'slug' => 'ohne-begriffe', 'content' => $editor('x'), 'status' => 'published'] + $dates);
    $insert('post_category_rel', ['post_id' => $post, 'category_id' => $news]);
    $insert('post_category_rel', ['post_id' => $post, 'category_id' => $tips]);
    $insert('post_tag_rel', ['post_id' => $post, 'tag_id' => $tag]);
    $before = $insert('pages', ['title' => 'Seite446', 'slug' => 'seite446', 'content' => $editor('Seitentext'), 'status' => 'published', 'category_id' => $news] + $dates);
    $token = $cms($exchange . '$token = $export(["post", "page"]); $foreign($token); return $token;');

    // Ziel: dieselben Adressen, andere Nummern; „News“ hat die Nummer, die in der Quelle „Tipps“ hatte.
    $pdo->exec("UPDATE cms_post_categories SET slug = 'weg446' WHERE id = {$tips}");
    $pdo->exec("UPDATE cms_posts SET content = " . $pdo->quote($editor('Stand des Ziels')) . " WHERE id = {$post}");
    $insert('post_category_rel', ['post_id' => $bare, 'category_id' => $news]);
    $revisions = (int) $value('SELECT COUNT(*) FROM cms_post_revisions WHERE post_id = ?', [$post]);
    $result = $cms($exchange . 'return $import(' . var_export($token, true) . ', "overwrite");');
    T::same('done', $result['status'] ?? null, 'Import abgeschlossen');
    T::same([$news, (string) $news, (string) $tag], [(int) $value('SELECT category_id FROM cms_posts WHERE id = ?', [$post]), $value('SELECT GROUP_CONCAT(category_id) FROM cms_post_category_rel WHERE post_id = ?', [$post]), $value('SELECT GROUP_CONCAT(tag_id) FROM cms_post_tag_rel WHERE post_id = ?', [$post])], 'Zuordnung über die Adresse');
    T::same($news, (int) $value('SELECT category_id FROM cms_pages WHERE id = ?', [$before]), 'Kategorie der Seite bleibt');
    T::check(str_contains(json_encode($result['errors'], JSON_UNESCAPED_UNICODE) ?: '', 'tipps446'), 'Bericht nennt die unbekannte Kategorie', json_encode($result['errors'], JSON_UNESCAPED_UNICODE) ?: '');
    T::same(0, (int) $value('SELECT COUNT(*) FROM cms_post_category_rel WHERE post_id = ?', [$bare]), 'leere Zuordnung im Paket leert weiterhin');
    T::check(str_contains((string) $value('SELECT content FROM cms_posts WHERE id = ?', [$post]), 'Alter Stand'), 'Inhalt überschrieben');
    T::same($revisions + 1, (int) $value('SELECT COUNT(*) FROM cms_post_revisions WHERE post_id = ?', [$post]), 'eine Revision mit dem bisherigen Stand');
    T::check(str_contains((string) $value('SELECT content FROM cms_post_revisions WHERE post_id = ? ORDER BY id DESC LIMIT 1', [$post]), 'Stand des Ziels'), 'Revision enthält den Text des Ziels');
    T::same('import', $value('SELECT source FROM cms_post_revisions WHERE post_id = ? ORDER BY id DESC LIMIT 1', [$post]), 'Quelle der Revision: Import (4.5.0)');
    T::check((int) $value('SELECT COUNT(*) FROM cms_page_revisions WHERE page_id = ?', [$before]) >= 1, 'auch bei Seiten');

    // Keine der genannten Kategorien bekannt: Bestand bleibt.
    $token = $cms($exchange . '$token = $export(["post"]); $foreign($token); return $token;');
    $pdo->exec("UPDATE cms_post_categories SET slug = CONCAT(slug, '-neu')");
    $cms($exchange . 'return $import(' . var_export($token, true) . ', "overwrite");');
    T::same([$news, (string) $news], [(int) $value('SELECT category_id FROM cms_posts WHERE id = ?', [$post]), $value('SELECT GROUP_CONCAT(category_id) FROM cms_post_category_rel WHERE post_id = ?', [$post])], 'ohne auflösbare Kategorie bleibt der Bestand');
});

T::run('Import/Export: SEO-Angaben, Ablauf und Wiedervorlage', static function () use ($cms, $insert, $pdo, $value, $editor, $exchange, $site): void {
    $ids = [];
    foreach (['posts' => 'post', 'pages' => 'page'] as $table => $type) {
        $ids[$type] = $insert($table, ['title' => 'SEO ' . $type, 'slug' => 'seo-' . $type, 'content' => $editor('Text'), 'status' => 'published', 'author_id' => 1,
            'published_at' => '2026-01-02 10:00:00', 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-02 10:00:00', 'expires_at' => '2027-05-06 07:08:00', 'review_due_at' => '2027-04-01 00:00:00']);
    }
    $token = $cms($exchange . <<<PHP
        foreach (['post' => {$ids['post']}, 'page' => {$ids['page']}] as \$type => \$id) {
            CMS\\Services\\SEOService::getInstance()->saveContentMeta(\$type, \$id, ['robots_index' => 0, 'canonical_url' => SITE_URL . '/ziel-' . \$type, 'og_title' => 'Teilen', 'og_image' => '/uploads/kampagne/herbst.jpg', 'focus_keyphrase' => 'Kaffee']);
        }
        \$token = \$export(['post', 'page']);
        \$foreign(\$token);
        return \$token;
    PHP);
    $pdo->exec("DELETE FROM cms_seo_meta");
    $pdo->exec("UPDATE cms_posts SET expires_at = NULL, review_due_at = NULL");
    $pdo->exec("UPDATE cms_pages SET expires_at = NULL, review_due_at = NULL");
    $result = $cms($exchange . 'return $import(' . var_export($token, true) . ', "overwrite");');
    T::same('done', $result['status'] ?? null, 'Import abgeschlossen');
    foreach ($ids as $type => $id) {
        $meta = $cms("return CMS\\Services\\SEOService::getInstance()->getContentMeta('{$type}', {$id});");
        T::same([false, 'Teilen', 'Kaffee', true, $site->base . '/ziel-' . $type], [(bool) ($meta['robots_index'] ?? true), $meta['og_title'] ?? '', $meta['focus_keyphrase'] ?? '', str_ends_with((string) ($meta['og_image'] ?? ''), '/uploads/kampagne/herbst.jpg'), $meta['canonical_url'] ?? ''], $type . ': noindex, Social-Angaben, Fokus und Canonical dieser Website');
        T::same(['2027-05-06 07:08:00', '2027-04-01 00:00:00'], [$value("SELECT expires_at FROM cms_{$type}s WHERE id = ?", [$id]), $value("SELECT review_due_at FROM cms_{$type}s WHERE id = ?", [$id])], $type . ': Ablauf und Wiedervorlage');
    }

    // Pakete älterer Versionen kennen den Block nicht: Angaben des Ziels bleiben.
    $kept = $cms(<<<PHP
        \$provider = CMS\\Services\\ContentTypes\\ContentTypeRegistry::getInstance()->exchangeProvider('post');
        \$context = new CMS\\Services\\ContentTypes\\ImportContext('overwrite', 1, false, [], '', ['site_url' => 'https://quelle.example.test']);
        \$provider->import(['id' => 9, 'title' => 'SEO post', 'slug' => 'seo-post', 'content' => '', 'status' => 'published'], \$context);
        return [CMS\\Services\\SEOService::getInstance()->getContentMeta('post', {$ids['post']})['og_title'] ?? '', CMS\\Database::instance()->get_var('SELECT expires_at FROM cms_posts WHERE id = {$ids['post']}')];
    PHP);
    T::same(['Teilen', '2027-05-06 07:08:00'], $kept, 'Paket ohne diese Felder lässt sie stehen');

    // Eine längere Domain des Ziels kann den Canonical über die Grenze der Spalte schieben: Der Inhalt kommt trotzdem.
    $long = $cms(<<<PHP
        \$provider = CMS\\Services\\ContentTypes\\ContentTypeRegistry::getInstance()->exchangeProvider('post');
        \$context = new CMS\\Services\\ContentTypes\\ImportContext('overwrite', 1, false, [], '', ['site_url' => 'https://q.de']);
        \$result = \$provider->import(['id' => 9, 'title' => 'Langer Canonical', 'slug' => 'seo-post', 'content' => '', 'status' => 'published', 'seo' => ['canonical_url' => 'https://q.de/' . str_repeat('a', 487), 'og_title' => 'Lang']], \$context);
        \$meta = CMS\\Services\\SEOService::getInstance()->getContentMeta('post', {$ids['post']});
        return [\$result->status, str_contains(json_encode(\$result, JSON_UNESCAPED_UNICODE), '500'), \$meta['canonical_url'] ?? '', \$meta['og_title'] ?? ''];
    PHP);
    T::same(['updated', true, '', 'Lang'], $long, 'zu langer Canonical: Inhalt übernommen, Angabe leer, mit Hinweis');
});

T::run('Import: Tabellennummern im Text zeigen auf die richtige Tabelle', static function () use ($cms, $insert, $pdo, $value, $editor, $exchange): void {
    $table = static fn (string $name, string $rows = 'x'): int => $insert('site_tables', ['table_name' => $name, 'table_slug' => strtolower($name), 'columns_json' => '[{"label":"A"}]', 'rows_json' => (string) json_encode([['A' => $rows]]), 'settings_json' => '{"content_mode":"table"}']);
    $first = $table('Preise446');
    $second = $table('Zeiten446', '[site-table id="' . $first . '"]');
    $post = $insert('posts', ['title' => 'Tabellen', 'slug' => 'tabellen-446', 'content' => $editor('A [site-table id="' . $first . '"] B [site-table id="' . $second . '"] C [site-table id="99887"]'),
        'status' => 'published', 'author_id' => 1, 'published_at' => '2026-01-02 10:00:00', 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-02 10:00:00']);
    $token = $cms($exchange . '$token = $export(["hub_site", "post"]); $foreign($token); return $token;');

    // Im Ziel tragen andere Tabellen diese Nummern; die Verweise überlappen sich.
    $pdo->exec("DELETE FROM cms_posts WHERE id = {$post}");
    $pdo->exec("UPDATE cms_site_tables SET table_slug = 'fremd-a', table_name = 'Fremd A', rows_json = '[]' WHERE id = {$first}");
    $pdo->exec("UPDATE cms_site_tables SET table_slug = 'preise446', table_name = 'Preise446', rows_json = '[]' WHERE id = {$second}");
    $result = $cms($exchange . 'return $import(' . var_export($token, true) . ', "skip");');
    $times = (int) $value("SELECT id FROM cms_site_tables WHERE table_slug = 'zeiten446'");
    $content = (string) $value("SELECT content FROM cms_posts WHERE slug = 'tabellen-446'");
    T::check($times > 0 && $times !== $second, 'zweite Tabelle hat hier eine andere Nummer');
    preg_match_all('/id=\\\\?"(\d+)/', $content, $found);
    T::same([(string) $second, (string) $times, '0'], $found[1], 'Beitrag zeigt auf dieselben Tabellen wie in der Quelle');
    T::check(str_contains((string) $value('SELECT rows_json FROM cms_site_tables WHERE id = ?', [$times]), 'id=\\"' . $second), 'Tabelle in einer Tabelle', (string) $value('SELECT rows_json FROM cms_site_tables WHERE id = ?', [$times]));
    T::check(str_contains(json_encode($result['errors'] ?? []) ?: '', '99887'), 'Bericht nennt die fehlende Tabelle');

    // Viele Hinweise dürfen einen fehlgeschlagenen Datensatz nicht aus dem Ergebnis verdrängen.
    for ($i = 0; $i < 60; $i++) {
        $insert('posts', ['title' => $i === 0 ? 'Kaputt446' : 'Hinweis ' . $i, 'slug' => 'hinweis446-' . $i, 'content' => $editor('[site-table id="99887"]'), 'status' => 'published', 'author_id' => 1,
            'published_at' => '2026-01-02 10:00:00', 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-02 10:00:00']);
    }
    $result = $cms($exchange . <<<'PHP'
        $token = $export(['post']);
        $foreign($token);
        $file = (new ReflectionMethod($service, 'stagingDir'))->invoke($service, $token, false) . 'data/post.jsonl';
        file_put_contents($file, str_replace('"title":"Kaputt446"', '"title":"","name":"Kaputt446"', (string) file_get_contents($file)));
        CMS\Database::instance()->execute("DELETE FROM cms_posts WHERE slug LIKE 'hinweis446-%'");
        $errors = array_slice((array) $import($token, 'skip')['errors'], -50);
        CMS\Database::instance()->execute("DELETE FROM cms_posts WHERE slug LIKE 'hinweis446-%'");
        return [str_contains(implode("\n", $errors), 'Hinweis 1:'), str_contains(implode("\n", $errors), (string) __('exchange.error.invalid_record')), count($errors) <= 25, (string) end($errors)];
    PHP);
    T::same([true, true, true], array_slice($result ?? [], 0, 3), 'Fehler und erste Hinweise stehen im Ergebnis');
    T::check(str_contains((string) ($result[3] ?? ''), '39'), 'übrige Hinweise sind gezählt', (string) ($result[3] ?? ''));
});

T::run('Import: Vorschau fragt gesammelt nach', static function () use ($cms, $site): void {
    $result = $cms(<<<'PHP'
        $db = CMS\Database::instance();
        $service = CMS\Services\Exchange\ContentExchangeService::getInstance();
        $registry = CMS\Services\ContentTypes\ContentTypeRegistry::getInstance();
        $batches = new ReflectionMethod($service, 'previewBatches');
        $out = [];
        foreach (['post' => ['posts', 'title', 'slug'], 'page' => ['pages', 'title', 'slug'], 'hub_site' => ['site_tables', 'table_name', 'table_slug']] as $type => [$table, $name, $slug]) {
            $author = $table === 'site_tables' ? 'description' : 'author_id';
            for ($i = 0; $i < 10; $i++) {
                $db->execute("INSERT INTO cms_{$table} ({$name}, {$slug}, {$author}) VALUES (?, ?, 1)", ['Vorschau ' . $i, 'vorschau-' . $i]);
            }
            $dir = sys_get_temp_dir() . '/cms446-vorschau-' . getmypid() . '/';
            mkdir($dir . 'data', 0700, true);
            $lines = '';
            for ($i = 0; $i < 1000; $i++) {
                $lines .= json_encode(['id' => $i + 1, $name => 'Vorschau ' . $i, $slug => ($i === 3 ? 'Vorschau-' : 'vorschau-') . $i, 'status' => 'draft', 'settings_json' => '{}']) . "\n";
            }
            file_put_contents($dir . "data/{$type}.jsonl", $lines);
            $provider = $registry->exchangeProvider($type);
            $context = new CMS\Services\ContentTypes\ImportContext('skip', 1, false, [], $dir, []);
            $questions = static fn (): int => (int) $db->getPdo()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
            $before = $questions();
            $actions = [];
            foreach ($batches->invoke($service, $dir, $type, $provider) as $record) {
                $action = $provider->preview($record, $context)->action;
                $actions[$action] = ($actions[$action] ?? 0) + 1;
            }
            $queries = $questions() - $before;
            // Nach der Vorschau gilt wieder der Stand der Datenbank.
            $db->execute("INSERT INTO cms_{$table} ({$name}, {$slug}, {$author}) VALUES ('Neu', 'vorschau-500', 1)");
            $fresh = $provider->preview(['id' => 1, $name => 'Neu', $slug => 'vorschau-500', 'status' => 'draft', 'settings_json' => '{}'], $context)->action;
            $out[$type] = [$actions['conflict'] ?? 0, $actions['create'] ?? 0, $queries < 25 ? 'wenige' : $queries, $fresh];
            unlink($dir . "data/{$type}.jsonl"); rmdir($dir . 'data'); rmdir($dir);
            $db->execute("DELETE FROM cms_{$table} WHERE {$slug} LIKE 'vorschau-%'");
        }
        return $out;
    PHP);
    foreach (['post', 'page', 'hub_site'] as $type) {
        T::same([10, 990, 'wenige', 'conflict'], $result[$type] ?? null, $type . ': 10 Konflikte unter 1.000 mit wenigen Abfragen');
    }
});

T::run('Tabellenexport: Einträge, Sprachfassungen und Bausteine öffnen ihn, Entwürfe nicht', static function () use ($site, $insert, $pdo, $value, $editor): void {
    $dates = ['author_id' => 1, 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-02 10:00:00'];
    $live = ['status' => 'published', 'published_at' => '2026-01-02 10:00:00'];
    $pdo->exec("REPLACE INTO cms_settings (option_name, option_value) VALUES ('content_additional_locales', '[\"fr\"]')");
    $type = $insert('content_types', ['slug' => 'muster', 'label' => 'Muster', 'settings_json' => '{}', 'route_prefix' => 'muster']);
    $table = [];
    foreach (['eintrag', 'franz', 'block', 'verschachtelt', 'entwurf', 'franzentwurf', 'blockentwurf', 'andere_sprache'] as $name) {
        $table[$name] = $insert('site_tables', ['table_name' => $name, 'table_slug' => 'export-' . str_replace('_', '-', $name), 'columns_json' => '[{"label":"A"}]', 'rows_json' => '[{"A":"Zelle"}]', 'settings_json' => '{"content_mode":"table","allow_export_csv":true}']);
    }
    $code = static fn (string $name): string => $editor('[site-table id="' . $table[$name] . '"]');
    $insert('content_entries', ['content_type_id' => $type, 'title' => 'E1', 'slug' => 'e1', 'content' => $code('eintrag')] + $live + $dates);
    $insert('content_entries', ['content_type_id' => $type, 'title' => 'E2', 'slug' => 'e2', 'content' => $code('entwurf'), 'status' => 'draft'] + $dates);
    $page = $insert('pages', ['title' => 'Mit Fassung', 'slug' => 'mit-fassung', 'content' => $editor('x')] + $live + $dates);
    $second = $insert('pages', ['title' => 'Zweite', 'slug' => 'zweite-fassung', 'content' => $editor('x')] + $live + $dates);
    $translation = ['entity_type' => 'page', 'title' => 'FR', 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00', 'published_at' => '2026-01-01 10:00:00'];
    $insert('content_translations', ['entity_id' => $page, 'locale' => 'fr', 'status' => 'published', 'content_json' => $code('franz')] + $translation);
    $insert('content_translations', ['entity_id' => $page, 'locale' => 'it', 'status' => 'published', 'content_json' => $code('andere_sprache')] + $translation);
    $insert('content_translations', ['entity_id' => $second, 'locale' => 'fr', 'status' => 'draft', 'content_json' => $code('franzentwurf')] + $translation);
    $block = static fn (string $content): int => $insert('reusable_blocks', ['title' => 'B', 'content' => $content, 'status' => 'active', 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00']);
    $use = static fn (int ...$ids): string => (string) json_encode(['blocks' => array_map(static fn (int $id): array => ['type' => 'reusableBlock', 'data' => ['id' => $id]], $ids)]);
    $inner = $block($code('verschachtelt'));
    $insert('posts', ['title' => 'Mit Baustein', 'slug' => 'mit-baustein', 'content' => $use($block($code('block')), $block($use($inner)))] + $live + $dates);
    $insert('posts', ['title' => 'Entwurf', 'slug' => 'baustein-entwurf', 'content' => $use($block($code('blockentwurf'))), 'status' => 'draft'] + $dates);
    foreach (glob($site->dir . '/cache/*') ?: [] as $file) {
        if (is_file($file) && !str_starts_with(basename($file), 'platform_ok_')) {
            unlink($file);
        }
    }
    foreach (['eintrag' => 200, 'franz' => 200, 'block' => 200, 'verschachtelt' => 200, 'entwurf' => 404, 'franzentwurf' => 404, 'blockentwurf' => 404, 'andere_sprache' => 404] as $name => $status) {
        T::same($status, $site->request('/site-table/export/' . $table[$name] . '/csv')['status'], $name . ': ' . $status);
    }
});

// ── Listen und Nachweise ────────────────────────────────────────────────

T::run('Medien: Selbst hochgeladene Datei mit Namen einer Fassung bleibt beim Löschen und Umbenennen des Nachbarn', static function () use ($cms, $image, $site): void {
    foreach (['mai', 'juni'] as $name) {
        foreach (['', '-small', '-banner'] as $size) {
            $image('nachbar/' . $name . $size . '.jpg', 60);
        }
        copy($site->dir . '/uploads/nachbar/' . $name . '-banner.jpg', $site->dir . '/uploads/nachbar/' . $name . '-banner.avif');
    }
    $result = $cms(<<<'PHP'
        $media = CMS\Services\MediaService::getInstance();
        $media->markAsUploaded('nachbar/mai-banner.jpg');
        $media->markAsUploaded('nachbar/juni-banner.jpg');
        $trashed = (new CMS\Services\Trash\MediaTrashProvider())->trashPath('nachbar/mai.jpg', 1)->ok;
        return [$trashed, $media->renameItem('nachbar/juni.jpg', 'juli.jpg'), array_map('basename', glob(UPLOAD_PATH . 'nachbar/*'))];
    PHP);
    T::same([true, true], array_slice($result ?? [], 0, 2), 'gelöscht und umbenannt');
    T::same(['juli-small.jpg', 'juli.jpg', 'juni-banner.avif', 'juni-banner.jpg', 'mai-banner.avif', 'mai-banner.jpg'], $result[2] ?? null, 'eigene Dateien stehen noch da, erzeugte sind mitgegangen');
});

T::run('Verwendungsindex: Social-Bilder, Landing Page und Logo schützen vor dem Umbenennen', static function () use ($cms, $image, $insert, $editor): void {
    foreach (['alt', 'og', 'tw', 'landing', 'logo', 'orga', 'social', 'frei', 'eigen', 'eigen-banner'] as $name) {
        $image('nachweis/' . $name . '.jpg', 60);
    }
    $post = $insert('posts', ['title' => 'Social', 'slug' => 'social-446', 'content' => $editor('x'), 'status' => 'published', 'author_id' => 1, 'published_at' => '2026-01-02 10:00:00', 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-02 10:00:00']);
    $insert('landing_sections', ['type' => 'hero', 'data' => json_encode(['image' => '/uploads/nachweis/landing.jpg'])]);
    // Bestand vor dem Update: Social-Bild in der Tabelle, im Index fehlt es.
    $insert('seo_meta', ['content_type' => 'post', 'content_id' => $post, 'og_image' => '/uploads/nachweis/alt.jpg']);
    $result = $cms(<<<PHP
        update_option('media_usage_index_built_at', '2026-01-01 00:00:00');
        update_option('site_logo', '/uploads/nachweis/logo.jpg');
        update_option('seo_schema_org_logo', '/uploads/nachweis/orga.jpg');
        update_option('seo_social_default_image', '/uploads/nachweis/social.jpg');
        CMS\\Database::instance()->execute("DELETE FROM cms_settings WHERE option_name = 'media_usage_index_scope'");
        CMS\\Database::instance()->execute('DELETE FROM cms_media_usage');
        \$index = CMS\\Services\\Media\\MediaUsageIndex::getInstance();
        \$old = [\$index->isBuilt(), count(\$index->usageMap(['nachweis/alt.jpg'])['nachweis/alt.jpg']), count(\$index->usageMap(['nachweis/logo.jpg'])['nachweis/logo.jpg'])];
        \$built = CMS\\Services\\Media\\MediaUsageRebuildService::getInstance()->activeJob() === null;
        // ohne Speicher-Hook: Der Index zieht trotzdem nach.
        CMS\\Services\\SEOService::getInstance()->saveContentMeta('post', {$post}, ['og_image' => SITE_URL . '/uploads/nachweis/og.jpg', 'twitter_image' => '/uploads/nachweis/tw.jpg']);
        require_once ABSPATH . 'admin/modules/media/MediaModule.php';
        \$module = new MediaModule();
        \$answers = [];
        CMS\\Services\\MediaService::getInstance()->markAsUploaded('nachweis/eigen-banner.jpg');
        CMS\\Database::instance()->execute("UPDATE cms_posts SET featured_image = '/uploads/nachweis/eigen-banner.jpg' WHERE id = {$post}");
        \$index->reindexContent('post', {$post});
        foreach (['og', 'tw', 'landing', 'logo', 'orga', 'social', 'frei', 'eigen-banner'] as \$name) {
            \$answers[\$name] = !empty(\$module->renameItem('nachweis/' . \$name . '.jpg', \$name . '-neu.jpg')['success']);
        }
        return [\$old, \$built, \$answers];
    PHP);
    T::same([true, 1, 1], $result[0] ?? null, 'Index aus der Zeit vor dem Update gilt weiter und kennt sofort die neuen Fundorte');
    T::same(true, $result[1] ?? null, 'ohne neuen Aufbau');
    T::same(['og' => false, 'tw' => false, 'landing' => false, 'logo' => false, 'orga' => false, 'social' => false, 'frei' => true, 'eigen-banner' => false], $result[2] ?? null, 'eingebundene Bilder bleiben, freie lassen sich umbenennen');
});

T::run('API: Medienliste mit einer Abfrage, ohne Dateien aus Entwürfen', static function () use ($cms, $insert, $value, $pdo): void {
    $dates = ['status' => 'published', 'author_id' => 1, 'published_at' => '2026-01-02 10:00:00', 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-02 10:00:00'];
    $text = static fn (string $path): string => (string) json_encode(['blocks' => [['type' => 'image', 'data' => ['file' => ['url' => '/uploads/' . $path]]]]]);
    $a = $insert('posts', ['title' => 'API A', 'slug' => 'api-a', 'content' => $text('api/text.jpg'), 'featured_image' => '/uploads/api/ähre.jpg'] + $dates);
    $b = $insert('posts', ['title' => 'API B', 'slug' => 'api-b', 'content' => $text('api/zebra.jpg')] + $dates);
    $draft = $insert('posts', ['title' => 'API C', 'slug' => 'api-c', 'content' => $text('api/geheim.jpg'), 'status' => 'draft', 'published_at' => null] + $dates);
    $insert('content_translations', ['entity_type' => 'post', 'entity_id' => $a, 'locale' => 'fr', 'status' => 'draft', 'title' => 'x', 'content_json' => $text('api/nur-entwurf-fr.jpg'), 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00']);
    $result = $cms(<<<PHP
        \$index = CMS\\Services\\Media\\MediaUsageIndex::getInstance();
        foreach ([{$a}, {$b}, {$draft}] as \$id) { \$index->reindexContent('post', \$id); }
        \$index->reindexContent('post', {$a});
        \$sources = [CMS\\Services\\PublicApi\\ApiContentSource::find('posts')];
        \$reader = new CMS\\Services\\PublicApi\\ApiMediaReader();
        \$pdo = CMS\\Database::instance()->getPdo();
        \$count = static fn (): int => (int) \$pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
        \$all = \$reader->page(\$sources, ['de', 'en', 'fr'], null, 1, 50);
        \$before = \$count();
        \$again = \$reader->page(\$sources, ['de', 'en', 'fr'], null, 2, 1);
        \$queries = \$count() - \$before;
        \$one = \$reader->page(\$sources, ['de'], {$b}, 1, 50);
        CMS\\Database::instance()->execute("UPDATE cms_posts SET status = 'draft' WHERE id = {$b}");
        CMS\\Hooks::doAction('cms_after_post_save', {$b}, [], []);
        \$after = \$reader->page(\$sources, ['de', 'en', 'fr'], null, 1, 50);
        \$names = static fn (array \$page): array => array_values(array_filter(array_map(static fn (array \$item): string => basename(urldecode((string) (\$item['path'] ?? \$item['url'] ?? json_encode(\$item)))), \$page['data']), static fn (string \$n): bool => in_array(\$n, ['text.jpg', 'ähre.jpg', 'zebra.jpg', 'geheim.jpg', 'nur-entwurf-fr.jpg'], true)));
        return [\$names(\$all), \$all['total'] === count(\$all['data']), \$again['total'] === \$all['total'] && count(\$again['data']) === 1, \$queries, \$names(\$one), \$names(\$after)];
    PHP);
    T::same(['ähre.jpg', 'text.jpg', 'zebra.jpg'], $result[0] ?? null, 'öffentliche Dateien in der Reihenfolge der Datenbank');
    T::same([true, true], array_slice((array) $result, 1, 2), 'Gesamtzahl auf jeder Seite gleich');
    T::check((int) ($result[3] ?? 99) <= 6, 'weitere Seiten ohne neue Suche in den Texten: ' . ($result[3] ?? '') . ' Abfragen');
    T::same([['zebra.jpg'], ['ähre.jpg', 'text.jpg']], array_slice((array) $result, 4), 'ein Inhalt; nach dem Speichern stimmt die Liste sofort');
});

T::run('Übersetzungen: Übersicht kennt mehr als 2.000 Inhalte je Art', static function () use ($cms, $pdo, $value): void {
    $existing = (int) $value("SELECT COUNT(*) FROM cms_posts WHERE trashed_at IS NULL AND status <> 'trash'");
    $rows = [];
    for ($i = 0; $i < 2100; $i++) {
        $rows[] = "('Viele {$i}', 'viele-{$i}', '', 'published', 1, '2025-01-01 10:00:00', '2025-01-01 10:00:00', '2025-01-01 10:00:00')";
    }
    $pdo->exec('INSERT INTO cms_posts (title, slug, content, status, author_id, published_at, created_at, updated_at) VALUES ' . implode(',', $rows));
    $result = $cms(<<<'PHP'
        $service = CMS\Services\TranslationStatusService::getInstance();
        $first = $service->matrix(['type' => 'post', 'locale' => 'fr', 'status' => 'missing']);
        $last = $service->matrix(['type' => 'post', 'locale' => 'fr', 'status' => 'missing'], $first['pages']);
        $ids = [array_column($first['items'], 'id'), array_column($last['items'], 'id')];
        return [$first['total'], $first['counts']['missing'], count($last['items']), array_intersect(...$ids), $first['items'][0]['updated_at'] >= $last['items'][0]['updated_at'], memory_get_peak_usage() < 100 * 1048576];
    PHP);
    T::same([$existing - 1 + 2100, true], [$result[0] ?? 0, ($result[1] ?? 0) === ($result[0] ?? 1)], 'alle fehlenden Fassungen gezählt');
    T::check(($result[2] ?? 0) > 0 && ($result[3] ?? null) === [] && ($result[4] ?? false) && ($result[5] ?? false), 'letzte Seite gefüllt, zuletzt geänderte zuerst');
});

$assertCleanLogs($site);
