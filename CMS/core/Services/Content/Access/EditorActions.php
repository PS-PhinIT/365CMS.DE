<?php
/**
 * Erlaubte Aktionen für die Knöpfe in Listen und Editoren von Beiträgen und Seiten (4.6.1).
 *
 * Nur Konten, denen `content.editors` die Verwaltung öffnet, bekommen hier ein Nein; für alle anderen bleiben die Knöpfe, wie sie sind.
 * Die Antworten steuern nur die Anzeige: Jede Aktion prüft ihr Recht beim Ausführen selbst.
 *
 * @package CMSv2\Core\Services\Content\Access
 */

declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\Auth;
use CMS\Database;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\Approval\ContentReviews;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Media\TemporaryUploads;

if (!defined('ABSPATH')) {
    exit;
}

final class EditorActions
{
    private const PAGES = [ContentWorkflow::TYPE_POST => 'posts', ContentWorkflow::TYPE_PAGE => 'pages'];

    private function __construct()
    {
    }

    /**
     * Was darf das angemeldete Konto an irgendeinem Inhalt dieses Typs?
     *
     * @return array{create: bool, edit: bool, publish: bool, trash: bool, delete: bool, category: bool, byline: bool}
     */
    public static function anywhere(string $type): array
    {
        $open = !DelegatedAdminAccess::isEditor();
        $actor = RightsActor::current();
        $may = static fn (string $action, ?string $field = null): bool => $open || ContentRights::allowsAny($actor, $action, $type, null, $field);

        return [
            'create' => $may(ContentRights::CREATE),
            'edit' => $may(ContentRights::EDIT),
            'publish' => $may(ContentRights::PUBLISH),
            'trash' => $may(ContentRights::TRASH),
            'delete' => $may(ContentRights::DELETE),
            'category' => $may(ContentRights::EDIT, 'category'),
            'byline' => $may(ContentRights::EDIT, 'byline'),
        ];
    }

    /**
     * Was darf das angemeldete Konto an diesem Inhalt?
     *
     * @param array<string, mixed>|object $row Zeile mit `id`, `author_id`, `status` und `category_id`
     * @return array{view: bool, edit: bool, publish: bool, trash: bool, delete: bool}
     */
    public static function forRow(string $type, array|object $row): array
    {
        $actions = [ContentRights::VIEW, ContentRights::EDIT, ContentRights::PUBLISH, ContentRights::TRASH, ContentRights::DELETE];
        if (!DelegatedAdminAccess::isEditor()) {
            return array_fill_keys($actions, true);
        }
        $actor = RightsActor::current();
        $subject = RightsSubject::ofRow($type, $row);

        return array_combine($actions, array_map(static fn (string $action): bool => ContentRights::decide($actor, $action, $subject)->allowed, $actions));
    }

    /**
     * „Warum?“ an einer Zeile, die das angemeldete Konto ansehen, aber nicht bearbeiten darf.
     *
     * @param array<string, mixed>|object $row wie bei forRow()
     * @return list<string> Sätze für die Oberfläche
     */
    public static function editRefusal(string $type, array|object $row): array
    {
        $actor = RightsActor::current();

        return RuleSummary::explain(ContentRights::decide($actor, ContentRights::EDIT, RightsSubject::ofRow($type, $row)), $actor->role(), $type);
    }

    /**
     * Kennzeichen am Rahmen eines Editors für Konten mit `content.editors`: keine Mediathek ohne `manage_media`, kein Download-Block ohne
     * Recht an Downloads. Leer für alle anderen.
     */
    public static function editorAttributes(): string
    {
        if (!DelegatedAdminAccess::isEditor()) {
            return '';
        }

        return (TemporaryUploads::opensLibrary() ? '' : ' data-editorjs-no-library') . (self::mayUseDownloads() ? '' : ' data-editorjs-no-insert="download"');
    }

    public static function mayUseDownloads(): bool
    {
        $auth = Auth::instance();

        return !DelegatedAdminAccess::isEditor() || $auth->hasCapability('upload_downloads') || $auth->hasCapability('manage_downloads');
    }

    /** Vorschau des gespeicherten Stands, für Konten ohne das Recht zu bearbeiten. */
    public static function viewUrl(string $type, int $id): string
    {
        return ContentReviews::PREVIEW_ROUTE . '?' . http_build_query(['type' => $type, 'id' => $id]);
    }

    /**
     * Gespeicherter Stand für diese Vorschau. null, wenn das Konto den Inhalt nicht ansehen darf oder es ihn nicht gibt.
     *
     * @return array{type: string, row: array<string, mixed>}|null
     */
    public static function viewableRow(string $type, int $id): ?array
    {
        if ($id <= 0 || !isset(self::PAGES[$type]) || !DelegatedAdminAccess::opensEditor(self::PAGES[$type])) {
            return null;
        }
        $db = Database::instance();
        $row = $db->execute('SELECT * FROM ' . $db->getPrefix() . self::PAGES[$type] . ' WHERE id = ?', [$id])->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) && ($row['status'] ?? '') !== ContentStatus::TRASH && ContentRights::decide(RightsActor::current(), ContentRights::VIEW, RightsSubject::ofRow($type, $row))->allowed
            ? ['type' => $type, 'row' => $row]
            : null;
    }
}
