<?php
declare(strict_types=1);

namespace CMS\Routing;

use CMS\Database;
use CMS\Logger;
use CMS\PageManager;
use CMS\Router;
use CMS\Services\Content\ContentExpiryService;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentLocalizationService;
use CMS\Services\RedirectService;
use CMS\Services\SiteTableService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Darf eine gespeicherte Weiterleitung ihr Ziel nennen? (4.6.1, B46-09)
 *
 * Nach einer Umbenennung führt eine Regel von der alten auf die neue Adresse. Ist der Inhalt inzwischen privat, geplant oder ein
 * Entwurf, verriete die Umleitung dessen neue Adresse. Deshalb gilt zuerst {@see ContentGate} für den Inhalt hinter dem Ziel,
 * samt Zugriffsregel.
 *
 * Nur eigene Beiträge, Seiten und Einträge zählen. Fremde Adressen, Plugins, Übersichten und Unbekanntes bleiben offen wie bisher.
 * Eine Abfrage fällt nur an, wenn eine Regel greift.
 */
final class RedirectGate
{
    /** umleiten */
    public const OPEN = 'open';
    /** privat, niemand angemeldet: zur Anmeldung, ohne das Ziel zu nennen */
    public const LOGIN = 'login';
    /** verborgen, angemeldet ohne Leserecht: 403, ohne das Ziel zu nennen */
    public const DENIED = 'denied';
    /** abgelaufen, mit der Einstellung „410“ */
    public const GONE = 'gone';
    /** nicht öffentlich: Die alte Adresse antwortet wie jede unbekannte */
    public const HIDDEN = 'hidden';

    private function __construct()
    {
    }

    /** @return self::OPEN|self::LOGIN|self::DENIED|self::GONE|self::HIDDEN */
    public static function check(Router $router, string $target): string
    {
        try {
            $path = RedirectService::getInstance()->internalTargetPath($target);
            $found = $path !== '' ? self::contentBehind($router, (string) strtok($path, '?#')) : null;
            if ($found === null) {
                return self::OPEN;
            }
            [$row, $capability, $type] = $found;

            return match (ContentGate::decide($row, $capability, $type)) {
                ContentVisibility::LOGIN => self::LOGIN,
                ContentGate::FORBIDDEN => self::DENIED,
                ContentVisibility::DENY => ContentExpiryService::instance()->frontendStatusFor($row) === 410 ? self::GONE : self::HIDDEN,
                ContentVisibility::PUBLIC, ContentVisibility::MEMBER, ContentVisibility::PREVIEW => self::OPEN,
                // Ein Urteil, das diese Stelle nicht kennt, gibt das Ziel nicht preis.
                default => self::HIDDEN,
            };
        } catch (\Throwable $e) {
            // Ohne Auskunft über das Ziel wird es nicht genannt.
            Logger::instance()->withChannel('router')->warning('Ziel einer Weiterleitung konnte nicht geprüft werden.', ['exception' => $e]);

            return self::HIDDEN;
        }
    }

    /**
     * Inhalt, den die Website unter dieser Adresse zeigen würde, in der Reihenfolge des Routers.
     *
     * @return array{0: array<string, mixed>, 1: string, 2: string}|null Zeile, Recht für die Vorschau und Inhaltsart
     */
    private static function contentBehind(Router $router, string $path): ?array
    {
        $context = ContentLocalizationService::getInstance()->resolveRequestContext($path);
        $base = (string) ($context['base_uri'] ?? $path);
        $locale = (string) ($context['locale'] ?? 'de');

        $route = $router->matchingRoutes($base)[0] ?? null;
        if ($route !== null) {
            $callback = $route['callback'];
            $slug = rawurldecode((string) ($route['params'] !== [] ? $route['params'][array_key_last($route['params'])] : ''));
            if (is_array($callback) && $callback[0] instanceof ThemeRouter && in_array($callback[1], ['renderBlogSingle', 'renderLegacyBlogSingle'], true)) {
                $post = self::post($slug, $locale);

                return $post !== null ? [$post, 'edit_all_posts', 'post'] : (count($route['params']) === 1 && $callback[1] === 'renderBlogSingle' ? self::page($slug, $locale) : null);
            }

            return self::entry($route['pattern'], $slug, $locale);
        }

        return self::page(trim($base, '/'), $locale);
    }

    /**
     * Wie ThemeRouter::renderBlogSingle(), samt dem Rückfall deutscher Adressen auf die englische Fassung; der gilt nur für
     * öffentliche und private Beiträge.
     *
     * @return array<string, mixed>|null
     */
    private static function post(string $slug, string $locale): ?array
    {
        $db = Database::instance();
        $select = "SELECT * FROM {$db->getPrefix()}posts WHERE ";
        $english = DraftFields::english('slug');
        $id = LocaleRegistry::isTableLocale($locale) ? TranslationRepository::getInstance()->findIdBySlug('post', $slug, $locale) : null;
        $row = match (true) {
            $id !== null => $db->get_row($select . 'id = ? LIMIT 1', [$id]),
            $locale === 'en' => $db->get_row($select . "{$english} = ? OR slug = ? ORDER BY ({$english} = ?) DESC, id ASC LIMIT 1", [$slug, $slug, $slug]),
            default => $db->get_row($select . 'slug = ? LIMIT 1', [$slug]),
        };
        if ($row === null && $locale === 'de') {
            $row = $db->get_row($select . "{$english} = ? AND (status = 'private' OR " . \cms_post_publication_where() . ') ORDER BY id ASC LIMIT 1', [$slug]);
        }

        return $row !== null ? (array) $row : null;
    }

    /** @return array{0: array<string, mixed>, 1: string, 2: string}|null */
    private static function page(string $slug, string $locale): ?array
    {
        if ($slug === '' || SiteTableService::getInstance()->hubExistsBySlug($slug)) {
            return null;
        }
        $page = PageManager::instance()->storedPageBySlug($slug, $locale);

        return $page !== null ? [$page, 'manage_pages', 'page'] : null;
    }

    /** @return array{0: array<string, mixed>, 1: string, 2: string}|null */
    private static function entry(string $pattern, string $slug, string $locale): ?array
    {
        $type = array_find(ContentTypeRepository::getInstance()->active(), static fn ($type): bool => '/' . $type->routePrefix . '/:slug' === $pattern);
        $row = $type !== null && $slug !== '' ? ContentEntryRepository::getInstance()->storedBySlug($type, $slug, $locale) : null;

        return $row !== null ? [$row, $type->manageCapability(), $type->key] : null;
    }
}
