<?php
/**
 * Wer darf welche Aktion der Editor.js-Media-API (`/api/media`)? (Audit 4.3 QUER-02, 4.3.1)
 *
 * Administratoren (Beiträge, Seiten, Hub-Seiten, Rechtstexte) dürfen alles. Alle anderen Konten erreichen die API nur
 * über ein WYSIWYG-Profilfeld im Mitgliederbereich; für sie gelten die Regeln der Mitglieder-Uploads wie in
 * `FileUploadService`: nur Bilder, nur bei eingeschalteten Mitglieder-Uploads (`member_uploads_enabled`), Typen und
 * Größe aus `member_allowed_types`/`member_max_upload_size`, Ablage in einem eigenen Ordner. Datei-Uploads, Beitragsbilder
 * und die Bildbibliothek (die auch `import/` und Entwurfsordner zeigt) bleiben der Redaktion vorbehalten.
 *
 * Seit 4.6.1 gehören zur Redaktion auch Konten, denen `content.editors` den Editor öffnet. Sie laden nur in ihren eigenen temporären
 * Ordner hoch (`Media\TemporaryUploads`), die Mediathek braucht zusätzlich `manage_media`.
 *
 * @package CMSv2\Services
 */

declare(strict_types=1);

namespace CMS\Services\EditorJs;

if (!defined('ABSPATH')) {
    exit;
}

final class EditorJsMediaPolicy
{
    /** Aktionen nur für Administratoren. */
    public const ADMIN_ONLY_ACTIONS = ['list_images', 'list_files', 'upload_featured', 'upload_file'];

    /** Mediathek im Auswahldialog: für Nicht-Admins nur mit `content.editors` und `manage_media` (4.6.1). */
    public const LIBRARY_ACTIONS = ['list_images', 'list_files'];

    /** Hochladen im Editor mit `content.editors` (4.6.1). */
    public const EDITOR_UPLOAD_ACTIONS = ['upload_image', 'upload_featured', 'upload_file', 'fetch_image'];

    /** Aktionen, die für Nicht-Admins eine Datei anlegen und deshalb Mitglieder-Uploads voraussetzen. */
    public const MEMBER_UPLOAD_ACTIONS = ['upload_image', 'fetch_image'];

    /**
     * Wirft eine Ausnahme mit Code 403, wenn die Aktion für das Konto nicht erlaubt ist.
     *
     * @param array{admin: bool, user_id: int, editor?: string, library?: bool} $access `editor`: Inhaltstyp, in dessen Editor das Konto mit
     *        `content.editors` hochlädt; `library`: Mediathek im Auswahldialog
     * @param array<string, mixed> $mediaSettings gespeicherte Medien-Einstellungen
     */
    public static function assertAllowed(string $action, array $access, array $mediaSettings): void
    {
        if (!empty($access['admin'])) {
            return;
        }
        // 4.6.1: Mit „content.editors“ gelten die Wege der Redaktion, Dateien landen im temporären Ordner des Kontos.
        if (in_array($action, self::LIBRARY_ACTIONS, true) ? !empty($access['library']) : in_array($action, self::EDITOR_UPLOAD_ACTIONS, true) && ($access['editor'] ?? '') !== '') {
            return;
        }
        if (in_array($action, self::ADMIN_ONLY_ACTIONS, true)) {
            if (array_key_exists('library', $access)) {
                throw new \RuntimeException(__(in_array($action, self::LIBRARY_ACTIONS, true) ? 'content_editors.library_only' : 'content_editors.upload_denied'), 403);
            }
            throw new \RuntimeException('Diese Editor.js-Aktion ist der Redaktion vorbehalten.', 403);
        }
        if (in_array($action, self::MEMBER_UPLOAD_ACTIONS, true)
            && ((int) ($access['user_id'] ?? 0) <= 0 || empty($mediaSettings['member_uploads_enabled']))) {
            throw new \RuntimeException('Uploads für Mitglieder sind nicht aktiviert.', 403);
        }
    }

    /** Ablageordner für Editor.js-Bilder eines Mitglieds (öffentlich, weil Profilinhalte öffentlich angezeigt werden). */
    public static function memberTargetPath(int $userId): string
    {
        return 'editorjs/user-' . max(0, $userId);
    }
}
