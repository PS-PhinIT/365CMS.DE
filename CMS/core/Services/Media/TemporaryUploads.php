<?php
/**
 * Hochgeladene Dateien aus dem Editor, die noch zu keinem gespeicherten Inhalt gehören (4.6.1).
 *
 * Konten ohne Administratorrolle legen sie mit dem Recht `content.editors` unter `articles/temp/user-<id>/` oder `pages/temp/user-<id>/` ab;
 * das Speichern verschiebt sie in den Ordner des Inhalts. Der Ordner ordnet die Datei dem Konto zu: Ein anderes Konto darf sie nicht in
 * einen eigenen Inhalt übernehmen. Administratoren dürfen jede Datei verwenden.
 *
 * @package CMSv2\Core\Services\Media
 */

declare(strict_types=1);

namespace CMS\Services\Media;

use CMS\Auth;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\ContentMediaPlacementService;
use CMS\Services\EditorJs\EditorJsUploadService;
use CMS\Services\SEOService;

if (!defined('ABSPATH')) {
    exit;
}

final class TemporaryUploads
{
    /** Inhaltstyp => Seite der Verwaltung mit seinem Editor */
    private const PAGES = ['post' => 'posts', 'page' => 'pages'];
    /** Felder mit Adressen von Dateien, die das Speichern von Beiträgen und Seiten übernimmt */
    private const FIELDS = ['content', 'content_en', 'featured_image', 'featured_image_temp_path', 'custom_fields', 'og_image', 'twitter_image'];

    private function __construct()
    {
    }

    /** Ordner eines Kontos relativ zu uploads/; leer für andere Inhaltstypen. */
    public static function folder(string $contentType, int $userId): string
    {
        return isset(self::PAGES[$contentType]) && $userId > 0 ? EditorJsUploadService::BASE_FOLDERS[$contentType] . '/temp/user-' . $userId : '';
    }

    /**
     * Darf das angemeldete Konto im Editor dieses Typs hochladen? Nur für Konten, denen `content.editors` ihn öffnet.
     *
     * @param string $fieldGroup `image` (Beitragsbild), `text` (Datei im Text) oder leer: eines von beiden
     */
    public static function mayUpload(string $contentType, string $fieldGroup = ''): bool
    {
        if (!isset(self::PAGES[$contentType]) || !DelegatedAdminAccess::opensEditor(self::PAGES[$contentType])) {
            return false;
        }
        $actor = RightsActor::current();
        foreach ($fieldGroup !== '' ? [$fieldGroup] : ['text', 'image'] as $group) {
            if (ContentRights::allowsAny($actor, ContentRights::EDIT, $contentType, null, $group) || ContentRights::allowsAny($actor, ContentRights::CREATE, $contentType, null, $group)) {
                return true;
            }
        }

        return false;
    }

    /** Zeigt der Editor dem Konto die Mediathek? Ohne Administratorrolle braucht es `content.editors` und `manage_media`. */
    public static function opensLibrary(): bool
    {
        return Auth::instance()->isAdmin()
            || (Auth::instance()->hasCapability('manage_media') && array_any(self::PAGES, DelegatedAdminAccess::opensEditor(...)));
    }

    /** Darf das angemeldete Konto diese temporäre Datei in einen Inhalt übernehmen? @param string $path relativ zu uploads/ */
    public static function mayUse(string $path): bool
    {
        if (Auth::instance()->isAdmin()) {
            return true;
        }
        if (!DelegatedAdminAccess::isEditor() || str_contains($path, '..')) {
            return false;
        }
        $userId = (int) (Auth::instance()->currentUser()->id ?? 0);

        return array_any(array_keys(self::PAGES), static fn (string $type): bool => $userId > 0 && str_starts_with($path, self::folder($type, $userId) . '/'));
    }

    /**
     * Nennt das Formular temporäre Dateien anderer Konten, die nicht schon im gespeicherten Inhalt stehen? Geprüft wird nur bei Konten mit
     * `content.editors`; für alle anderen ändert sich nichts.
     *
     * @param array<string, mixed> $post Formularfelder
     * @param array<string, mixed> $stored gespeicherte Zeile, leer bei einem neuen Inhalt
     */
    public static function usesForeign(string $contentType, array $post, array $stored): bool
    {
        if (!DelegatedAdminAccess::isEditor()) {
            return false;
        }
        $files = ContentMediaPlacementService::getInstance();
        $used = $files->temporaryFiles(array_intersect_key($post, array_flip(self::FIELDS)), $contentType);
        $used = array_filter($used, static fn (string $path): bool => !self::mayUse($path));

        if ($used === []) {
            return false;
        }
        // Die Vorschaubilder für soziale Netze stehen bei den SEO-Angaben, nicht in der Zeile.
        $known = [array_intersect_key($stored, array_flip([...self::FIELDS, 'custom_fields_json'])), (int) ($stored['id'] ?? 0) > 0 ? SEOService::getInstance()->getContentMeta($contentType, (int) $stored['id']) : []];

        return array_diff($used, $files->temporaryFiles($known, $contentType)) !== [];
    }
}
