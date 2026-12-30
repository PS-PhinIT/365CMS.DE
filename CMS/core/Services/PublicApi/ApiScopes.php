<?php
/**
 * Scopes der verwalteten API (4.4.0, V44-04). Ein Scope ist kein Recht eines Kontos: Er öffnet nur die Endpunkte, die ihn nennen.
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

if (!defined('ABSPATH')) {
    exit;
}

final class ApiScopes
{
    public const CONTENT_READ = 'content:read';
    public const MEDIA_READ = 'media:read';
    public const SEARCH_READ = 'search:read';

    /** Wirksame Scopes: Zu jedem gibt es in dieser Version Endpunkte. */
    public const READ = [
        self::CONTENT_READ => 'Inhalte, Kategorien, Schlagwörter, Sprachen und Sitemap lesen',
        self::MEDIA_READ => 'Angaben zu Bildern und Dateien veröffentlichter Inhalte lesen',
        self::SEARCH_READ => 'Veröffentlichte Inhalte durchsuchen',
    ];

    /** Vergebbar, aber ohne Endpunkt und damit wirkungslos (D44-10); Tokens tragen sie nicht. */
    public const RESERVED = [
        'posts:write' => 'Beiträge anlegen',
        'api:token:rotate' => 'Eigenes Geheimnis erneuern',
    ];

    /** @return list<string> gespeicherte Auswahl: nur bekannte Scopes, direkte Schlüssel nur lesend */
    public static function clean(mixed $scopes, string $kind): array
    {
        $known = array_keys($kind === ApiClient::KIND_KEY ? self::READ : self::READ + self::RESERVED);

        return array_values(array_intersect($known, is_array($scopes) ? array_filter($scopes, 'is_string') : []));
    }

    /**
     * @param list<string> $scopes
     * @return list<string>
     */
    public static function effective(array $scopes): array
    {
        return array_values(array_intersect(array_keys(self::READ), $scopes));
    }
}
