<?php
/**
 * Angemeldeter Aufrufer der verwalteten API: Client und die Scopes, die für diese Anfrage gelten (4.4.0, V44-04).
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

if (!defined('ABSPATH')) {
    exit;
}

final class ApiPrincipal
{
    /** @param list<string> $scopes */
    public function __construct(public readonly ApiClient $client, public readonly array $scopes)
    {
    }

    public function can(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function allowsType(string $type): bool
    {
        return $this->client->types === [] || in_array($type, $this->client->types, true);
    }

    public function allowsLocale(string $locale): bool
    {
        return $this->client->locales === [] || in_array($locale, $this->client->locales, true);
    }
}
