<?php
/**
 * Extraktor des Cores für den Verwendungsindex (4.4.6): Bilder der Website selbst statt einzelner Inhalte.
 *
 * @package CMSv2\Core\Services\Media\Usage
 */

declare(strict_types=1);

namespace CMS\Services\Media\Usage;

use CMS\Database;
use CMS\Logger;
use CMS\Services\Media\MediaReferenceExtractor;
use CMS\Services\Media\MediaUsageIndex;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Landing Page (`landing_sections`) und Einstellungen mit Bildadresse; je ein Eintrag mit ID 0.
 */
final class SiteReferenceExtractor implements MediaReferenceExtractor
{
    public const LANDING = 'landing_page';
    public const SETTINGS = 'site_settings';

    private const IMAGE_SETTINGS = ['site_logo', 'site_favicon', 'seo_schema_org_logo', 'seo_social_default_image', 'member_dashboard_logo'];

    /** @param self::LANDING|self::SETTINGS $type */
    public function __construct(private readonly string $type)
    {
    }

    public function contentType(): string
    {
        return $this->type;
    }

    public function label(): string
    {
        return $this->type === self::LANDING ? 'Landing Page' : 'Einstellungen';
    }

    public function ids(int $afterId, int $limit): array
    {
        return $afterId < 0 ? [0] : [];
    }

    public function load(int $id): ?array
    {
        if ($id !== 0) {
            return null;
        }
        $db = Database::instance();
        $rows = $this->type === self::LANDING
            ? $db->get_col("SELECT data FROM {$db->getPrefix()}landing_sections")
            : $db->get_col(
                "SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name IN (" . implode(',', array_fill(0, count(self::IMAGE_SETTINGS), '?')) . ')',
                self::IMAGE_SETTINGS
            );

        return [
            'title' => $this->type === self::LANDING ? 'Landing Page' : 'Einstellungen (Logo, Favicon, Social-Bild)',
            'edit_url' => $this->type === self::LANDING ? '/admin/landing-page' : '/admin/settings',
            'values' => array_map(static fn (mixed $value): array => ['context' => 'setting', 'value' => (string) $value], $rows),
        ];
    }

    /** Nach dem Speichern einmal am Ende der Anfrage neu indizieren (ein Formular speichert oft mehrere Werte). */
    public static function refreshLater(string $type): void
    {
        static $scheduled = [];
        if (isset($scheduled[$type])) {
            return;
        }
        $scheduled[$type] = true;
        register_shutdown_function(static function () use ($type): void {
            try {
                MediaUsageIndex::getInstance()->reindexContent($type, 0);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('media')->warning('Verwendungsindex der Medien konnte nicht aktualisiert werden.', ['exception' => $e->getMessage()]);
            }
        });
    }
}
