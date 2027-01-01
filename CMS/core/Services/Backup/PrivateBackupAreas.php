<?php
declare(strict_types=1);

namespace CMS\Services\Backup;

use CMS\Database;
use CMS\Services\Community\Service\AttachmentService;
use CMS\Services\Downloads\DownloadSettings;
use CMS\Services\Forms\FormUploadService;
use CMS\Services\Payments\InvoiceService;
use CMS\Services\PrivateStorageService;
use CMS\Services\PublicUpload\UploadRepository;
use CMS\Services\Trash\MediaTrashProvider;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bereiche des privaten Speichers, die eine Vollsicherung enthält (4.4.6). Positivliste: nur Nutzdaten, auf die Zeilen der
 * Datenbank verweisen. Nicht gesichert werden Import- und Exportdateien, Upload-Teile, der Zwischenspeicher der GitHub-Verbindungen
 * (`download-sources`, der nächste Abgleich lädt ihn neu), Suchindex, htaccess-Sicherungen und die Auskunftsdateien nach DSGVO
 * (`…/privacy-exports`), die nach kurzer Frist gelöscht werden.
 */
final class PrivateBackupAreas
{
    /** Unterordner und Arbeitsdateien eines Bereichs, die Sicherung und Wiederherstellung unberührt lassen. */
    public const EXCLUDED_CHILDREN = ['privacy-exports', '.gd-1.lock', '.gd-2.lock'];

    private const AREAS = [
        'downloads',
        AttachmentService::AREA,
        FormUploadService::AREA,
        InvoiceService::STORAGE_AREA,
        MediaTrashProvider::STORAGE_AREA,
        UploadRepository::AREA,
    ];

    private const NEVER = ['exchange', 'upload-parts', 'download-sources', 'community-index', 'htaccess-backups', 'privacy', 'newsletter', 'forms', 'trash'];

    private function __construct()
    {
    }

    /**
     * Feste Bereiche und die Ordner der geschützten Downloads (Einstellung „Speicherordner“; ältere Versionen können noch in
     * einem früher eingestellten Ordner liegen).
     *
     * @return list<string>
     */
    public static function all(Database $db): array
    {
        return self::filter([...self::AREAS, ...self::downloadAreas($db)]);
    }

    /**
     * Ordner geschützter Downloads, die in einem Arbeitsbereich liegen und deshalb in keiner Sicherung stehen.
     *
     * @return list<string>
     */
    public static function uncovered(Database $db): array
    {
        return array_values(array_unique(array_filter(self::downloadAreas($db), static fn (string $area): bool => $area !== '' && self::filter([$area]) === []
            && is_dir(PrivateStorageService::getInstance()->root() . $area))));
    }

    /** @return list<string> */
    private static function downloadAreas(Database $db): array
    {
        $areas = [];
        try {
            $areas[] = DownloadSettings::getInstance()->string('storage_area');
            if (!$db->tableExists($db->getPrefix() . 'downloads_versions')) {
                return $areas;
            }
            foreach ($db->get_col("SELECT DISTINCT file_area FROM {$db->getPrefix()}downloads_versions") ?: [] as $area) {
                $areas[] = (string) $area;
            }
        } catch (\Throwable) {
            // Ohne Download-Tabellen bleiben die festen Bereiche.
        }

        return $areas;
    }

    /**
     * Gültige Bereiche aus einem Manifest oder der Datenbank.
     *
     * @param array<mixed> $areas
     * @return list<string>
     */
    public static function filter(array $areas): array
    {
        $valid = array_filter($areas, static fn (mixed $area): bool => is_string($area)
            && preg_match('/^[a-z0-9][a-z0-9_-]{0,40}(?:\/[a-z0-9][a-z0-9_-]{0,40}){0,2}\z/', $area) === 1
            && !in_array($area, self::NEVER, true)
            && !in_array(explode('/', $area)[0], array_slice(self::NEVER, 0, 7), true)
            && !str_ends_with($area, '/privacy-exports'));

        // Ein Bereich unter einem anderen (`downloads/intern`) ist dort schon enthalten; doppelt gesichert wäre das Archiv ungültig.
        return array_values(array_unique(array_filter($valid, static fn (string $area): bool => array_filter(
            $valid,
            static fn (string $other): bool => str_starts_with($area, $other . '/')
        ) === [])));
    }
}
