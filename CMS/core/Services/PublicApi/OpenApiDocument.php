<?php
/**
 * OpenAPI-Beschreibung der verwalteten API, erzeugt aus ApiRegistry (4.4.0, V44-04, D44-13).
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

if (!defined('ABSPATH')) {
    exit;
}

final class OpenApiDocument
{
    /** @return array<string, mixed> */
    public static function build(): array
    {
        $paths = [ApiRegistry::TOKEN_PATH => ['post' => self::tokenOperation()]];
        foreach (ApiRegistry::endpoints() as $endpoint) {
            $paths[$endpoint->path] = ['get' => self::operation($endpoint)];
        }

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => trim(\cms_get_site_name() . ' API'),
                'version' => ApiRegistry::VERSION,
                'description' => 'Lesender Zugriff auf veröffentlichte Inhalte. Zugangsdaten vergibt die Administration der Website.',
            ],
            'servers' => [['url' => rtrim((string) SITE_URL, '/')]],
            'paths' => $paths,
            'components' => [
                'securitySchemes' => [
                    'clientCredentials' => ['type' => 'oauth2', 'flows' => ['clientCredentials' => ['tokenUrl' => rtrim((string) SITE_URL, '/') . ApiRegistry::TOKEN_PATH, 'scopes' => ApiScopes::READ]]],
                    'apiKey' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'Fester Schlüssel einer nur lesenden Integration.'],
                    'clientBasic' => ['type' => 'http', 'scheme' => 'basic', 'description' => 'Client-ID und Geheimnis, nur zum Abholen eines Tokens.'],
                ],
                'headers' => [
                    'RateLimit-Limit' => ['description' => 'Anfragen je Minute', 'schema' => ['type' => 'integer']],
                    'RateLimit-Remaining' => ['description' => 'Verbleibende Anfragen in dieser Minute', 'schema' => ['type' => 'integer']],
                    'RateLimit-Reset' => ['description' => 'Sekunden bis zur nächsten Minute', 'schema' => ['type' => 'integer']],
                    'Retry-After' => ['description' => 'Sekunden bis zum nächsten Versuch', 'schema' => ['type' => 'integer']],
                ],
                'schemas' => ApiRegistry::schemas(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function operation(ApiEndpoint $endpoint): array
    {
        $scopes = $endpoint->scope !== null ? [$endpoint->scope] : [];
        $responses = [
            '200' => ['description' => 'Antwort', 'headers' => self::headers(['RateLimit-Limit', 'RateLimit-Remaining', 'RateLimit-Reset']), 'content' => self::json($endpoint->response)],
            '304' => ['description' => 'Unverändert seit der Fassung aus `If-None-Match`'],
            '400' => self::error('Ungültiger Parameter'),
            '401' => self::error('Token fehlt, ist abgelaufen oder ungültig'),
            '403' => self::error('Scope, Inhaltstyp oder Sprache nicht erlaubt'),
            '404' => self::error('Nicht vorhanden oder nicht öffentlich'),
            '429' => self::error('Zu viele Anfragen', ['Retry-After']),
            '503' => self::error('Vorübergehend nicht verfügbar'),
        ];

        return [
            'operationId' => $endpoint->id,
            'summary' => $endpoint->summary,
            'security' => [['clientCredentials' => $scopes], ['apiKey' => []]],
            'parameters' => array_map(static fn (ApiParameter $parameter): array => $parameter->describe(), $endpoint->parameters),
            'responses' => $responses,
        ] + ($endpoint->scope !== null ? ['x-required-scope' => $endpoint->scope] : []);
    }

    /** @return array<string, mixed> */
    private static function tokenOperation(): array
    {
        return [
            'operationId' => 'createToken',
            'summary' => 'Client-ID und Geheimnis gegen ein kurzlebiges Token tauschen',
            'security' => [['clientBasic' => []], (object) []],
            'requestBody' => ['required' => true, 'content' => ['application/x-www-form-urlencoded' => ['schema' => [
                'type' => 'object',
                'required' => ['grant_type'],
                'properties' => [
                    'grant_type' => ['type' => 'string', 'enum' => ['client_credentials']],
                    'client_id' => ['type' => 'string', 'description' => 'Nur ohne HTTP Basic'],
                    'client_secret' => ['type' => 'string', 'description' => 'Nur ohne HTTP Basic', 'writeOnly' => true],
                    'scope' => ['type' => 'string', 'description' => 'Durch Leerzeichen getrennt; ohne Angabe alle Scopes des Clients'],
                ],
            ]]]],
            'responses' => [
                '200' => ['description' => 'Token', 'content' => self::json(['$ref' => '#/components/schemas/Token'])],
                '400' => self::error('Ungültige Anfrage oder nicht erlaubter Scope'),
                '401' => self::error('Anmeldung fehlgeschlagen'),
                '429' => self::error('Zu viele Anfragen', ['Retry-After']),
                '503' => self::error('Vorübergehend nicht verfügbar'),
            ],
        ];
    }

    /**
     * @param list<string> $headers
     * @return array<string, mixed>
     */
    private static function error(string $description, array $headers = []): array
    {
        return ['description' => $description, 'content' => self::json(['$ref' => '#/components/schemas/Error'])] + ($headers !== [] ? ['headers' => self::headers($headers)] : []);
    }

    /**
     * @param list<string> $names
     * @return array<string, array{'$ref': string}>
     */
    private static function headers(array $names): array
    {
        return array_combine($names, array_map(static fn (string $name): array => ['$ref' => '#/components/headers/' . $name], $names));
    }

    /** @param array<string, mixed> $schema */
    private static function json(array $schema): array
    {
        return ['application/json' => ['schema' => $schema]];
    }
}
