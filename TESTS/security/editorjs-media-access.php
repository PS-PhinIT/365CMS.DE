<?php
/**
 * Editor.js-Media-API `/api/media` für Nicht-Admins (Audit 4.3, AP-431-02: QUER-02, QUER-03).
 *
 * Gemessen vor 4.3.1: Ein Mitglied mit `can_post` (Standard ohne Abo) und dem Token eines WYSIWYG-Profilfelds durfte
 * `upload_file` (PDF, Office, Archive, Video bis 64M), `upload_featured` und `list_images` (ganze Bildbibliothek samt
 * `import/` und Entwurfsordnern) aufrufen und das Ziel über `content_type`/`content_slug` frei wählen; Mitglieder-Uploads
 * mussten nicht eingeschaltet sein. Editor.js-Uploads prüften außerdem gegen die Werkseinstellungen statt gegen
 * *Medien → Einstellungen*.
 *
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

use CMS\Services\EditorJs\EditorJsMediaPolicy;
use CMS\Services\EditorJs\EditorJsUploadService;
use CMS\Services\MediaService;

T::run('Audit 4.3 QUER-02: /api/media – Aktionen für Nicht-Admins', static function (): void {
    $denied = static function (string $action, array $access, array $settings): int {
        try {
            EditorJsMediaPolicy::assertAllowed($action, $access, $settings);

            return 0;
        } catch (\RuntimeException $e) {
            return $e->getCode();
        }
    };
    $admin = ['admin' => true, 'user_id' => 1];
    $member = ['admin' => false, 'user_id' => 42];
    $on = ['member_uploads_enabled' => true];
    $off = ['member_uploads_enabled' => false];

    foreach (['list_images', 'upload_featured', 'upload_file', 'upload_image', 'fetch_image', 'fetch_link'] as $action) {
        T::same(0, $denied($action, $admin, $off), 'Admin: ' . $action . ' erlaubt (auch ohne Mitglieder-Uploads)');
    }
    foreach (EditorJsMediaPolicy::ADMIN_ONLY_ACTIONS as $action) {
        T::same(403, $denied($action, $member, $on), 'Mitglied: ' . $action . ' → 403, auch mit Mitglieder-Uploads');
    }
    foreach (EditorJsMediaPolicy::MEMBER_UPLOAD_ACTIONS as $action) {
        T::same(403, $denied($action, $member, $off), 'Mitglied: ' . $action . ' ohne Mitglieder-Uploads → 403');
        T::same(0, $denied($action, $member, $on), 'Mitglied: ' . $action . ' mit Mitglieder-Uploads erlaubt');
        T::same(403, $denied($action, ['admin' => false, 'user_id' => 0], $on), 'ohne Konto-ID: ' . $action . ' → 403');
    }
    T::same(0, $denied('fetch_link', $member, $off), 'Mitglied: fetch_link (nur Metadaten, keine Datei) erlaubt');
    T::same('editorjs/user-42', EditorJsMediaPolicy::memberTargetPath(42), 'Ablage eines Mitglieds: eigener Ordner');

    // Einbindung: Prüfung vor jeder Aktion; im Mitgliederzweig kein frei wählbares Ziel und die Mitgliederregeln.
    $source = (string) file_get_contents(ABSPATH . 'core/Services/EditorJs/EditorJsMediaService.php');
    $assert = strpos($source, 'EditorJsMediaPolicy::assertAllowed($action, $access,');
    $switch = strpos($source, "case 'list_images':");
    T::check($assert !== false && $switch !== false && $assert < $switch, 'assertAllowed() steht vor der Verteilung auf die Aktionen');
    // Seit 4.3.6 (FILES-05) zusätzlich die Konto-ID für das Upload-Kontingent.
    T::check(str_contains($source, "\$this->uploadService->uploadFile('image', true, \$memberTarget, [], \$_FILES, true, \$access['user_id'])"), 'Mitglied upload_image: eigener Ordner, ohne POST-Ziel, Mitgliederregeln');
    T::check(str_contains($source, "\$this->remoteMediaService->fetchImageByUrl(\$payload, \$remoteUrl, \$memberTarget, true, \$access['user_id'])"), 'Mitglied fetch_image: eigener Ordner, nur die URL aus der Anfrage, Mitgliederregeln');
    $guard = (string) file_get_contents(ABSPATH . 'core/Services/EditorJs/EditorJsRequestGuard.php');
    T::check(str_contains($guard, "return ['admin' => false, 'user_id' => \$userId];"), 'Zugang liefert für Mitglieder admin = false');
});

T::run('Audit 4.3 QUER-03: Editor.js-Uploads prüfen gegen die gespeicherten Medien-Einstellungen', static function (): void {
    $dir = sys_get_temp_dir() . '/cms-editorjs-media-' . getmypid();
    @mkdir($dir, 0700, true);
    $settingsFile = $dir . '/media-settings.json';
    file_put_contents($settingsFile, json_encode([
        'allowed_types' => ['image'],
        'max_upload_size' => '2M',
        'member_uploads_enabled' => true,
        'member_allowed_types' => ['image'],
        'member_max_upload_size' => '1M',
    ]));
    $media = (new ReflectionClass(MediaService::class))->newInstanceWithoutConstructor();
    \Closure::bind(function () use ($settingsFile): void {
        $this->settingsFile = $settingsFile;
    }, $media, MediaService::class)();
    $instances = new ReflectionProperty(MediaService::class, 'instances');
    $before = $instances->getValue();
    $instances->setValue(null, ['__default__' => $media] + $before);

    try {
        $upload = new EditorJsUploadService();
        $editor = $upload->validationSettings();
        $types = array_map('strval', (array) ($editor['allowed_types'] ?? []));
        T::check(in_array('jpg', $types, true) && !in_array('pdf', $types, true) && !in_array('zip', $types, true) && !in_array('mp4', $types, true), 'Redaktion: nur Bildtypen aus den Einstellungen', implode(',', $types));
        T::same(['2M', true, true], [$editor['max_upload_size'] ?? null, $editor['sanitize_filenames'] ?? null, $editor['unique_filenames'] ?? null], 'Redaktion: 2M aus den Einstellungen, Dateinamen bereinigt und eindeutig');
        $memberSettings = $upload->validationSettings(true);
        T::same('1M', $memberSettings['max_upload_size'], 'Mitglied: Größe aus member_max_upload_size');

        $pdf = $dir . '/x.pdf';
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n");
        $result = $media->validateUploadFile(['name' => 'x.pdf', 'type' => 'application/pdf', 'tmp_name' => $pdf, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pdf)], $editor);
        T::check($result instanceof \CMS\WP_Error, 'PDF über Editor.js abgewiesen, wenn nur Bilder erlaubt sind', is_array($result) ? json_encode($result) : '');
    } finally {
        $instances->setValue(null, $before);
        @unlink($dir . '/x.pdf');
        @unlink($settingsFile);
        @rmdir($dir);
    }
});

T::run('Audit 4.3.6 FILES-05: Editor.js-Bilder eines Mitglieds zählen auf sein Upload-Kontingent', static function (): void {
    // Gemessen vor 4.3.6: Kontingent nur in FileUploadService und nur für member/user-<id>; Editor.js-Uploads
    // (upload_image, fetch_image) unter editorjs/user-<id> wurden weder geprüft noch mitgezählt.
    $dir = sys_get_temp_dir() . '/cms-436-quota-' . bin2hex(random_bytes(4));
    foreach (['member/user-42', 'editorjs/user-42/2026/12/27', 'editorjs/user-43', 'member/user-420'] as $sub) {
        mkdir($dir . '/' . $sub, 0700, true);
    }
    file_put_contents($dir . '/member/user-42/a.pdf', str_repeat('a', 1000));
    file_put_contents($dir . '/editorjs/user-42/b.jpg', str_repeat('b', 300));
    file_put_contents($dir . '/editorjs/user-42/2026/12/27/c.webp', str_repeat('c', 24));
    file_put_contents($dir . '/editorjs/user-43/fremd.jpg', str_repeat('x', 5000));
    file_put_contents($dir . '/member/user-420/fremd.pdf', str_repeat('y', 7000));
    $media = (new ReflectionClass(MediaService::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(MediaService::class, 'uploadPath'))->setValue($media, $dir);
    try {
        T::same(1324, $media->memberUploadBytes(42), 'belegt: member/user-42 und editorjs/user-42 samt Datumsordnern');
        T::same(5000, $media->memberUploadBytes(43), 'nur die eigenen Ordner');
        T::same(0, $media->memberUploadBytes(0), 'ohne Konto: 0');
    } finally {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    // Einbindung: Mitgliederzweig reicht die Konto-ID durch, fetch_image ebenso; Prüfung im gemeinsamen Ablageweg.
    $remote = (string) file_get_contents(ABSPATH . 'core/Services/EditorJs/EditorJsRemoteMediaService.php');
    T::check(preg_match('/storeUploadedFile\(\s*\$uploadPayload,\s*true,\s*[^;]*\$memberContext,\s*\$quotaUserId\s*\)/', $remote) === 1, 'fetch_image: heruntergeladene Datei zählt auf das Kontingent');
    $upload = (string) file_get_contents(ABSPATH . 'core/Services/EditorJs/EditorJsUploadService.php');
    $lock = strpos($upload, '$quotaLock = MemberUploadQuota::lock($quotaUserId);');
    $check = strpos($upload, 'if (!MemberUploadQuota::allows($quotaUsed, $incoming, $quotaLimit)) {');
    $store = strpos($upload, '$storedFile = $mediaService->uploadFileDetailed(');
    T::check($lock !== false && $check !== false && $store !== false && $lock < $check && $check < $store, 'Editor.js: Sperre, dann Kontingent, dann Ablage');
    T::check(preg_match('/\} finally \{\s*MemberUploadQuota::release\(\$quotaLock\);/', $upload) === 1, 'Sperre im finally freigegeben');
    $files = (string) file_get_contents(ABSPATH . 'core/Services/FileUploadService.php');
    T::check(str_contains($files, '$quotaUsed = $mediaService->memberUploadBytes($userId);'), '/api/upload zählt die Editor.js-Bilder mit');
});

T::run('Audit 4.3.6 INJECT-05: fetch_link und fetch_image sind je Konto begrenzt', static function (): void {
    // Gemessen vor 4.3.6: kein checkDbRateLimit im ganzen Aufrufpfad; jede Anfrage löste einen ausgehenden Abruf aus.
    $db = new class () extends \CMS\Database {
        public PDO $sqlite;

        public function __construct()
        {
            $this->sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->sqlite->exec('CREATE TABLE cms_login_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, ip_address TEXT, action TEXT, attempted_at TEXT)');
        }

        private function sqlite(string $sql): string
        {
            return str_replace('NOW()', "datetime('now', 'localtime')", $sql);
        }

        public function prepare(string $sql): \PDOStatement|false
        {
            return $this->sqlite->prepare($this->sqlite($sql));
        }

        public function execute(string $sql, array $params = []): \PDOStatement
        {
            $stmt = $this->sqlite->prepare($this->sqlite($sql));
            $stmt->execute(array_values($params));

            return $stmt;
        }

        public function get_var(string $query, array $params = []): mixed
        {
            $value = $this->execute($query, $params)->fetchColumn();

            return $value === false ? null : $value;
        }

        public function getPrefix(): string
        {
            return 'cms_';
        }
    };
    $instance = new ReflectionProperty(\CMS\Database::class, 'instance');
    $before = $instance->getValue();
    $instance->setValue(null, $db);
    $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    $guard = new \CMS\Services\EditorJs\EditorJsRequestGuard();
    $code = static function (string $action, array $access) use ($guard): int {
        try {
            $guard->enforceRemoteFetchLimit($action, $access);

            return 0;
        } catch (\RuntimeException $e) {
            return $e->getCode();
        }
    };
    try {
        $member = ['admin' => false, 'user_id' => 42];
        $codes = [];
        for ($i = 0; $i < 30; $i++) {
            $codes[] = $code($i % 2 === 0 ? 'fetch_link' : 'fetch_image', $member);
        }
        T::same(array_fill(0, 30, 0), $codes, 'Mitglied: 30 Abrufe in 10 Minuten erlaubt');
        T::same(429, $code('fetch_link', $member), 'Mitglied: 31. Abruf → 429');
        T::same(429, $code('fetch_image', $member), 'Mitglied: fetch_image zählt mit → 429');
        T::same(30, (int) $db->get_var('SELECT COUNT(*) FROM cms_login_attempts WHERE username = ?', ['user:42']), 'abgelehnte Anfragen verlängern die Sperre nicht');
        T::same(0, $code('upload_image', $member), 'Uploads ohne fremde URL zählen nicht');
        T::same(0, $code('fetch_link', ['admin' => false, 'user_id' => 43]), 'anderes Konto: eigener Zähler (auch bei gleicher IP)');
        $admin = ['admin' => true, 'user_id' => 1];
        for ($i = 0; $i < 120; $i++) {
            $code('fetch_image', $admin);
        }
        T::same(429, $code('fetch_image', $admin), 'Redaktion: Grenze 120 je 10 Minuten');
        $db->execute("UPDATE cms_login_attempts SET attempted_at = datetime('now', 'localtime', '-11 minutes') WHERE username = 'user:42'");
        T::same(0, $code('fetch_link', $member), 'nach 10 Minuten wieder erlaubt');
    } finally {
        $instance->setValue(null, $before);
        if ($remoteAddr === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $remoteAddr;
        }
    }

    $source = (string) file_get_contents(ABSPATH . 'core/Services/EditorJs/EditorJsMediaService.php');
    $limit = strpos($source, '$this->requestGuard->enforceRemoteFetchLimit($action, $access);');
    $member = strpos($source, "case 'fetch_image':");
    T::check($limit !== false && $member !== false && $limit < $member, 'Grenze greift vor dem Mitglieder- und dem Redaktionszweig');
});
