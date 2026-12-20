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
    T::check(str_contains($source, "\$this->uploadService->uploadFile('image', true, \$memberTarget, [], \$_FILES, true)"), 'Mitglied upload_image: eigener Ordner, ohne POST-Ziel, Mitgliederregeln');
    T::check(str_contains($source, '$this->remoteMediaService->fetchImageByUrl($payload, $remoteUrl, $memberTarget, true)'), 'Mitglied fetch_image: eigener Ordner, nur die URL aus der Anfrage, Mitgliederregeln');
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
