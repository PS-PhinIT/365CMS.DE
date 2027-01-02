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
use CMS\Services\Content\Publication;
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
                $page = $pageManager->storedPage($pageId);
                $slug = trim((string) ($page['slug'] ?? ''), '/');
                if ($page === null || $slug === '' || !Publication::isPublic($page) || !empty($page['trashed_at'])) {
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

    /**
     * Pfad der zugeordneten, veröffentlichten Datenschutzerklärung (`privacy_page_id`) oder '' (Audit 4.3.6, REFS-18).
     */
    public static function privacyPath(): string
    {
        return self::published()['privacy']['path'] ?? '';
    }

    /**
     * Ziel des Datenschutz-Links von Kontaktformular, Newsletter, Cookie-Banner und Registrierung (Audit 4.3.6, REFS-18).
     *
     * Vorher stand dort fest `/datenschutz`; auf einer frischen Installation ohne diese Seite führte der Link ins Leere (404).
     * `$configured` ist die frei eingetragene Adresse (Einstellungen → Formulare, Cookie-Manager):
     *  - eine externe `http(s)`-Adresse bleibt unverändert;
     *  - ein interner Pfad gilt, wenn er auf die zugeordnete Datenschutzerklärung oder eine andere veröffentlichte Seite zeigt;
     *  - sonst (leer, Seite fehlt, Entwurf, Papierkorb) die zugeordnete, veröffentlichte Datenschutzerklärung, ohne sie ''.
     * '' heißt: kein Link (die Aufrufer zeigen den Text ohne Verweis).
     */
    public static function privacyUrl(string $configured = ''): string
    {
        $configured = trim($configured);
        if ($configured !== '' && preg_match('#^https?://[^\s/]+#i', $configured) === 1) {
            return $configured;
        }

        $assigned = self::privacyPath();
        if ($configured !== '' && str_starts_with($configured, '/') && !str_starts_with($configured, '//')) {
            if ($assigned !== '' && rtrim($configured, '/') === $assigned) {
                return $assigned;
            }
            if (self::isPublishedPagePath($configured)) {
                return $configured;
            }
        }

        return $assigned;
    }

    /** Zeigt der interne Pfad (`/slug`, `/en/slug`) auf eine veröffentlichte, nicht gelöschte Seite? */
    private static function isPublishedPagePath(string $path): bool
    {
        $path = (string) parse_url($path, PHP_URL_PATH);
        $slug = trim($path, '/');
        $locale = 'de';
        if (str_starts_with($slug, 'en/')) {
            $slug = substr($slug, 3);
            $locale = 'en';
        }
        if ($slug === '' || preg_match('#^[A-Za-z0-9._/-]{1,200}$#', $slug) !== 1) {
            return false;
        }

        try {
            $page = PageManager::instance()->storedPageBySlug($slug, $locale);
        } catch (\Throwable) {
            return false;
        }

        return $page !== null && Publication::isPublic($page) && empty($page['trashed_at']);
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
