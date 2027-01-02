<?php
/**
 * Alle Endpunkte der verwalteten API (4.4.0, V44-04). Routen, Prüfung der Eingaben und OpenAPI entstehen aus dieser Liste.
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

if (!defined('ABSPATH')) {
    exit;
}

final class ApiRegistry
{
    public const BASE = '/api/v1';
    public const TOKEN_PATH = self::BASE . '/oauth/token';
    public const OPENAPI_PATH = self::BASE . '/openapi.json';

    /** Stand der Schnittstelle. Neue Felder und Endpunkte erhöhen die zweite Zahl; `/api/v1` bleibt verträglich. */
    public const VERSION = '1.0';

    public const PER_PAGE = 20;
    public const MAX_PER_PAGE = 50;
    public const MAX_ADDRESSES = 1000;

    /** @return array<string, ApiEndpoint> */
    public static function endpoints(): array
    {
        $locale = new ApiParameter('locale', 'string', 'Sprache, z. B. `de` oder `en`. Ohne Angabe gilt Deutsch bzw. die erste für den Client erlaubte Sprache.', min: 2, max: 5, pattern: '^[a-z]{2}(?:-[a-z]{2})?$');
        $fallback = new ApiParameter('fallback', 'boolean', 'Fehlt die Fassung in der Sprache, die deutsche liefern. Das Feld `locale` nennt die gelieferte Sprache. Ohne Angabe fehlen solche Inhalte.', default: false);
        $page = new ApiParameter('page', 'integer', 'Seite, beginnend bei 1.', default: 1, max: 100000);
        $perPage = new ApiParameter('per_page', 'integer', 'Einträge je Seite.', default: self::PER_PAGE, max: self::MAX_PER_PAGE);
        $type = static fn (bool $inPath, ?string $default = null): ApiParameter => new ApiParameter('type', 'string', '`posts`, `pages` oder der Schlüssel eines eigenen Inhaltstyps.', default: $default, min: 2, max: 30, pattern: '^[a-z][a-z0-9_]*$', inPath: $inPath, required: $inPath);
        $list = static fn (string $schema): array => ['type' => 'object', 'required' => ['data', 'pagination'], 'properties' => ['data' => ['type' => 'array', 'items' => self::ref($schema)], 'pagination' => self::ref('Pagination')]];
        $plain = static fn (string $schema): array => ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => self::ref($schema)]]];
        $object = static fn (string $schema): array => ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => self::ref($schema)]];

        $endpoints = [
            new ApiEndpoint('getClient', self::BASE . '/client', null, 'Angaben zum eigenen Client: Scopes, erlaubte Typen und Sprachen, Ablauf', $object('Client')),
            new ApiEndpoint('listLocales', self::BASE . '/locales', ApiScopes::CONTENT_READ, 'Sprachen der Website, die der Client lesen darf', $plain('Locale')),
            new ApiEndpoint('listContentTypes', self::BASE . '/content/types', ApiScopes::CONTENT_READ, 'Inhaltstypen, die der Client lesen darf', $plain('ContentType')),
            new ApiEndpoint('listContent', self::BASE . '/content/{type}', ApiScopes::CONTENT_READ, 'Veröffentlichte Inhalte eines Typs', $list('Content'), [
                $type(true), $locale, $fallback, $page, $perPage,
                new ApiParameter('slug', 'string', 'Nur der Inhalt mit diesem Slug.', max: 200),
                new ApiParameter('category', 'integer', 'Nur Beiträge dieser Kategorie (ID) und ihrer Unterkategorien.', max: 4294967295),
                new ApiParameter('tag', 'integer', 'Nur Beiträge mit diesem Schlagwort (ID).', max: 4294967295),
                new ApiParameter('updated_since', 'datetime', 'Nur Inhalte, die seit diesem Zeitpunkt (ISO 8601) geändert oder veröffentlicht wurden. Gelöschtes wird nicht gemeldet.'),
                new ApiParameter('order', 'string', 'Sortierung: zuletzt veröffentlicht oder zuletzt geändert.', default: 'newest', enum: ['newest', 'updated']),
            ]),
            new ApiEndpoint('getContent', self::BASE . '/content/{type}/{id}', ApiScopes::CONTENT_READ, 'Ein veröffentlichter Inhalt mit Text und öffentlichen Feldern', $object('ContentDetail'), [
                $type(true), new ApiParameter('id', 'integer', 'ID des Inhalts.', max: 4294967295, inPath: true, required: true), $locale, $fallback,
            ]),
            new ApiEndpoint('listCategories', self::BASE . '/taxonomies/categories', ApiScopes::CONTENT_READ, 'Kategorien mit veröffentlichten Beiträgen', $plain('Category'), [$locale]),
            new ApiEndpoint('listTags', self::BASE . '/taxonomies/tags', ApiScopes::CONTENT_READ, 'Schlagwörter mit veröffentlichten Beiträgen', $list('Term'), [$locale, $page, $perPage]),
            new ApiEndpoint('listMedia', self::BASE . '/media', ApiScopes::MEDIA_READ, 'Dateien, die in veröffentlichten Inhalten stehen', $list('Media'), [
                new ApiParameter('type', 'string', 'Nur Dateien aus Inhalten dieses Typs.', min: 2, max: 30, pattern: '^[a-z][a-z0-9_]*$'),
                new ApiParameter('content_id', 'integer', 'Nur Dateien dieses Inhalts, zusammen mit `type`.', max: 4294967295),
                $page, $perPage,
            ]),
            new ApiEndpoint('search', self::BASE . '/search', ApiScopes::SEARCH_READ, 'Veröffentlichte Inhalte durchsuchen, nach Relevanz', $list('Content'), [
                new ApiParameter('q', 'string', 'Suchbegriff; Anführungszeichen suchen die Wortfolge.', min: 2, max: 120, required: true),
                new ApiParameter('type', 'string', 'Nur dieser Inhaltstyp.', min: 2, max: 30, pattern: '^[a-z][a-z0-9_]*$'),
                $locale, $page, $perPage,
            ]),
            new ApiEndpoint('listAddresses', self::BASE . '/sitemap', ApiScopes::CONTENT_READ, 'Adressen eines Inhaltstyps mit letzter Änderung, ohne „noindex“', $list('Address'), [
                $type(false, 'posts'), $locale, $page, new ApiParameter('per_page', 'integer', 'Einträge je Seite.', default: 500, max: self::MAX_ADDRESSES),
            ]),
        ];

        return array_column($endpoints, null, 'id');
    }

    /** @return array<string, array<string, mixed>> Schemas der Antworten */
    public static function schemas(): array
    {
        $string = ['type' => 'string'];
        $integer = ['type' => 'integer'];
        $url = ['type' => 'string', 'format' => 'uri'];
        $date = ['type' => 'string', 'format' => 'date-time'];
        $nullable = static fn (array $schema): array => ['type' => [$schema['type'], 'null']] + $schema;
        $strings = ['type' => 'array', 'items' => $string];
        $object = static fn (array $properties, array $optional = []): array => [
            'type' => 'object', 'required' => array_values(array_diff(array_keys($properties), $optional)), 'properties' => $properties,
        ];
        $term = ['id' => $integer, 'name' => $string, 'slug' => $string, 'url' => $url, 'description' => $string];
        $content = [
            'type' => $string, 'id' => $integer, 'locale' => $string, 'title' => $string + ['description' => 'Leer, wenn die Sprachfassung keinen eigenen Titel hat'], 'slug' => $string, 'url' => $url, 'excerpt' => $string,
            'featured_image' => $nullable($url), 'published_at' => $nullable($date), 'updated_at' => $nullable($date),
            'access' => ['type' => 'string', 'enum' => ['full', 'teaser'], 'description' => '„teaser“: Der Text ist durch eine Zugriffsregel gesperrt und fehlt. Nur auf Websites mit Zugriffsregeln, sonst ist alles „full“.'],
            'author' => $string + ['description' => 'Nur bei Beiträgen'],
            'categories' => ['type' => 'array', 'items' => self::ref('TermLink'), 'description' => 'Nur bei Beiträgen, Hauptkategorie zuerst'],
            'tags' => ['type' => 'array', 'items' => self::ref('TermLink'), 'description' => 'Nur bei Beiträgen'],
            'sponsored' => $nullable($string) + ['description' => 'Nur bei Beiträgen: Kennzeichnung bezahlter Inhalte, z. B. „Anzeige“. Bei Übernahme bitte mit anzeigen.'],
        ];
        $optional = ['access', 'author', 'categories', 'tags', 'sponsored'];

        return [
            'Error' => $object(['error' => $string + ['description' => 'Maschinenlesbarer Code'], 'error_description' => $string]),
            'Token' => $object(['access_token' => $string, 'token_type' => ['type' => 'string', 'enum' => ['Bearer']], 'expires_in' => $integer, 'scope' => $string]),
            'Pagination' => $object(['page' => $integer, 'per_page' => $integer, 'total' => $integer, 'total_pages' => $integer]),
            'Client' => $object(['name' => $string, 'api_version' => $string, 'scopes' => $strings, 'types' => $strings, 'locales' => $strings, 'rate_limit' => $integer, 'expires_at' => $nullable($date)]),
            'Locale' => $object(['code' => $string, 'name' => $string, 'default' => ['type' => 'boolean'], 'url' => $url]),
            'ContentType' => $object(['type' => $string, 'name' => $string, 'archive_url' => $nullable($url)]),
            'TermLink' => $object($term, ['description']),
            'Term' => $object($term + ['count' => $integer], ['description']),
            'Category' => $object($term + ['parent_id' => $nullable($integer), 'count' => $integer]),
            'Content' => $object($content, $optional),
            'ContentDetail' => $object($content + [
                'content' => $string + ['description' => 'Text als HTML, wie auf der Website, ohne Skripte; leer, wenn eine Zugriffsregel ihn sperrt'],
                'meta_title' => $string, 'meta_description' => $string,
                'fields' => ['type' => 'array', 'items' => self::ref('Field')], 'available_locales' => $strings,
            ], $optional),
            'Field' => $object(['key' => $string, 'label' => $string, 'type' => $string, 'value' => ['description' => 'Text, Zahl, Ja/Nein oder Liste, je nach Feldtyp'], 'links' => ['type' => 'array', 'items' => $object(['title' => $string, 'url' => $url])]]),
            'Media' => $object(['path' => $string, 'url' => $url, 'mime_type' => $nullable($string), 'size' => $nullable($integer), 'width' => $nullable($integer), 'height' => $nullable($integer), 'title' => $string, 'alt' => $string, 'caption' => $string, 'focus' => $nullable($object(['x' => $integer, 'y' => $integer]))]),
            'Address' => $object(['type' => $string, 'id' => $integer, 'url' => $url, 'updated_at' => $date]),
        ];
    }

    /** @return array{'$ref': string} */
    private static function ref(string $schema): array
    {
        return ['$ref' => '#/components/schemas/' . $schema];
    }
}
