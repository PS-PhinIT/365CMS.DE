<?php
/**
 * Links auf die Pflichtseiten Impressum, Datenschutzerklärung und Barrierefreiheitserklärung.
 *
 * Audit 4.2.0 (AP-17.6): Wartungsseite, Mitgliederbereich und Anmeldeseiten haben keinen Theme-Fuß. Damit die Pflichtseiten
 * dort trotzdem verlinkt sind, liefert dieser Helfer die zugeordneten (`imprint_page_id`, `privacy_page_id`,
 * `accessibility_page_id`), veröffentlichten und nicht gelöschten Seiten. Freie Pfade gibt es bewusst nicht: Nur was in den
 * Rechtstexten zugeordnet ist, wird verlinkt und im Wartungsmodus freigegeben.
 *
 * @package CMSv2\Core\Services\Legal
 */

declare(strict_types=1);

namespace CMS\Services\Legal;

use CMS\PageManager;
use CMS\Services\OptionStore;

if (!defined('ABSPATH')) {
    exit;
}

final class LegalPageLinks
{
    /** Option => Ersatztitel, in der Reihenfolge der Anzeige. */
    public const PAGE_OPTIONS = [
        'imprint_page_id' => 'Impressum',
        'privacy_page_id' => 'Datenschutz',
        'accessibility_page_id' => 'Barrierefreiheit',
    ];

    /**
     * @return array<string, array{path: string, title: string}> Schlüssel `imprint`, `privacy`, `accessibility`; fehlende Seiten fehlen
     */
    public static function published(): array
    {
        $links = [];
        try {
            $options = OptionStore::getInstance();
            $pageManager = PageManager::instance();
            foreach (self::PAGE_OPTIONS as $option => $fallback) {
                $pageId = (int) $options->get($option, '0');
                if ($pageId <= 0) {
                    continue;
                }
                $page = $pageManager->getPage($pageId);
                $slug = trim((string) ($page['slug'] ?? ''), '/');
                if ($page === null || $slug === '' || (string) ($page['status'] ?? '') !== 'published' || !empty($page['trashed_at'])) {
                    continue;
                }
                $title = trim((string) ($page['title'] ?? ''));
                $links[substr($option, 0, -strlen('_page_id'))] = ['path' => '/' . $slug, 'title' => $title !== '' ? $title : $fallback];
            }
        } catch (\Throwable) {
            return [];
        }

        return $links;
    }

    /** Linkleiste als HTML (leer ohne veröffentlichte Pflichtseite). */
    public static function navHtml(string $class = 'legal-links'): string
    {
        $items = [];
        foreach (self::published() as $link) {
            $items[] = '<a href="' . htmlspecialchars($link['path'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($link['title'], ENT_QUOTES, 'UTF-8') . '</a>';
        }

        return $items === []
            ? ''
            : '<nav class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" aria-label="Rechtliche Hinweise">' . implode(' · ', $items) . '</nav>';
    }
}
