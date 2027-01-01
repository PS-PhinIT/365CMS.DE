<?php
/**
 * Adresse der öffentlichen Upload-Seite (4.5.2): `/upload`, auf Englisch `/en/upload`.
 *
 * Ausgeschaltet gibt es die Seite nicht: Eine eigene Seite mit dieser Adresse erscheint wie bisher, sonst kommt 404. Einschalten lässt sie sich
 * nur, solange die Adresse frei ist.
 *
 * @package CMSv2\Core\Services\PublicUpload
 */

declare(strict_types=1);

namespace CMS\Services\PublicUpload;

use CMS\Logger;
use CMS\Router;
use CMS\Services\ContentLocalizationService;
use CMS\Services\Cookies\CookiePage;
use CMS\Services\SettingsService;
use CMS\Services\TranslationService;

if (!defined('ABSPATH')) {
    exit;
}

final class UploadPage
{
    public const PATH = '/upload';
    public const ADMIN_ROUTE = '/admin/upload-page';
    public const INBOX_ROUTE = '/admin/upload-inbox';
    public const SETTINGS_CAPABILITY = 'uploads.settings';
    public const INVITE_CAPABILITY = 'uploads.invite';
    public const INBOX_CAPABILITY = 'uploads.inbox';

    /** Solange die Seite aus ist, ohne Abfrage: Dieser eine Wert liegt schon im Speicher der Anfrage. */
    public static function isEnabled(): bool
    {
        try {
            return (string) SettingsService::getInstance()->get(PublicUploadSettings::GROUP, 'enabled', '0') === '1' && PublicUploadSettings::getInstance()->isEnabled();
        } catch (\Throwable) {
            return false;
        }
    }

    /** Führt dieser Pfad ohne Sprachkürzel zur eingeschalteten Upload-Seite? */
    public static function owns(string $basePath): bool
    {
        return '/' . trim($basePath, '/') === self::PATH && self::isEnabled();
    }

    /** Pfad in einer Sprache, relativ zur aufgerufenen Domain. */
    public static function path(string $locale = 'de'): string
    {
        return ContentLocalizationService::getInstance()->buildLocalizedPath(self::PATH, $locale);
    }

    /** Sprache der Texte: unter `/en/…` die der Adresse, sonst die der Website. Die Texte gibt es auf Deutsch und Englisch. */
    public static function textLocale(): string
    {
        $context = Router::instance()->getRequestContext();
        $locale = !empty($context['is_localized']) ? (string) $context['locale'] : TranslationService::getInstance()->getLocale();

        return str_starts_with(strtolower($locale), 'de') ? 'de' : 'en';
    }

    /**
     * Was liegt schon unter der Adresse?
     *
     * @return array{type: string, title: string, url: string}|null `type`: page, post, hub, redirect, landing, route oder unknown; `url` in der Verwaltung, sonst ''
     */
    public static function conflict(): ?array
    {
        try {
            return CookiePage::occupant(self::PATH)
                ?? (Router::forLookup()->isYieldingRoute(self::PATH) ? null : ['type' => 'route', 'title' => '', 'url' => '']);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('public.uploads')->warning('Die Adresse der Upload-Seite konnte nicht geprüft werden.', ['exception' => $e::class]);

            return ['type' => 'unknown', 'title' => '', 'url' => ''];
        }
    }

    /** Meldung zu conflict() für die Verwaltung, '' ohne Konflikt. @param array{type: string, title: string, url: string}|null $conflict */
    public static function conflictText(?array $conflict): string
    {
        return $conflict === null ? '' : UploadText::t('public_upload.conflict.' . $conflict['type'], null, ['{title}' => $conflict['title']]);
    }
}
