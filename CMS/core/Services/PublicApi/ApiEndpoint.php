<?php
/**
 * Ein Endpunkt der verwalteten API (4.4.0, V44-04): Name, Adresse, nötiger Scope, Eingabe- und Antwortschema.
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

if (!defined('ABSPATH')) {
    exit;
}

final class ApiEndpoint
{
    /**
     * @param string $path mit Platzhaltern wie `{type}`
     * @param ?string $scope null = jeder gültige Client
     * @param list<ApiParameter> $parameters
     * @param array<string, mixed> $response JSON-Schema der Antwort
     */
    public function __construct(
        public readonly string $id,
        public readonly string $path,
        public readonly ?string $scope,
        public readonly string $summary,
        public readonly array $response,
        public readonly array $parameters = [],
        public readonly string $description = '',
    ) {
    }

    /** Adresse in der Schreibweise des Routers (`:type`). */
    public function routePath(): string
    {
        return (string) preg_replace('/\{(\w+)\}/', ':$1', $this->path);
    }

    /**
     * @param list<string> $pathValues Werte der Platzhalter in Reihenfolge
     * @param array<string, mixed> $query
     * @return array<string, string|int|bool|null>
     */
    public function input(array $pathValues, array $query): array
    {
        $input = [];
        foreach ($this->parameters as $parameter) {
            $input[$parameter->name] = $parameter->parse($parameter->inPath ? array_shift($pathValues) : ($query[$parameter->name] ?? null));
        }

        return $input;
    }
}
