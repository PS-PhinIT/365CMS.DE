<?php
/**
 * Anfragen der verwalteten API (4.4.0, V44-04): anmelden, Scope und Limit prüfen, Endpunkt ausführen, antworten.
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

use CMS\Auth;
use CMS\Logger;
use CMS\Router;
use CMS\Routing\ThemeRouter;
use CMS\Security;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Content\ChangeSource;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\ContentLocalizationService;
use CMS\Services\JwtService;
use CMS\Services\SiteSearchService;

if (!defined('ABSPATH')) {
    exit;
}

final class ApiController
{
    /** Zugangsdaten gehören in Kopfzeile oder Formular; Adressen landen in Protokollen. */
    private const FORBIDDEN_QUERY = ['access_token', 'token', 'client_secret', 'api_key', 'key', 'secret'];

    private ?ApiPrincipal $principal = null;

    public function __construct(private readonly Router $router)
    {
    }

    public function registerRoutes(): void
    {
        $this->router->addRoute('POST', ApiRegistry::TOKEN_PATH, fn () => $this->respond($this->token(...)));
        $this->router->addRoute('GET', ApiRegistry::OPENAPI_PATH, fn () => $this->respond($this->openApi(...), public: true));
        foreach (ApiRegistry::endpoints() as $endpoint) {
            $this->router->addRoute('GET', $endpoint->routePath(), fn (string ...$path) => $this->respond(fn (): array => $this->run($endpoint, array_values($path))));
        }
    }

    // ── Ablauf ───────────────────────────────────────────────────────────

    /** @param \Closure(): array<string, mixed> $action */
    private function respond(\Closure $action, bool $public = false): never
    {
        Auth::instance()->ignoreSessionForRequest();
        $status = 200;
        $headers = [];
        try {
            foreach (self::FORBIDDEN_QUERY as $name) {
                if (isset($_GET[$name])) {
                    throw ApiException::invalidRequest('Zugangsdaten dürfen nicht in der Adresse stehen. Bitte die Kopfzeile „Authorization“ verwenden.');
                }
            }
            $body = ChangeSource::during(ChangeSource::API, $action);
        } catch (ApiException $e) {
            [$status, $headers, $body] = [$e->status, $e->headers, ['error' => $e->error, 'error_description' => $e->getMessage()]];
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('api')->error('Anfrage an die verwaltete API fehlgeschlagen.', ['exception' => $e]);
            [$status, $body] = [500, ['error' => 'server_error', 'error_description' => 'Die Anfrage konnte nicht verarbeitet werden.']];
        }

        $json = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $isGet = in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true);
        if ($status === 200 && $isGet) {
            $etag = '"' . hash('xxh128', $json) . '"';
            header('ETag: ' . $etag);
            header('Cache-Control: ' . ($public ? 'public, max-age=300' : 'private, no-cache'));
            $known = array_map(static fn (string $tag): string => preg_replace('/^W\//', '', trim($tag)) ?? '', explode(',', (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')));
            $status = in_array($etag, $known, true) ? 304 : 200;
        } else {
            header('Cache-Control: no-store');
        }
        header('Pragma:');
        header('Expires:');
        header('Content-Type: application/json; charset=utf-8');
        header('X-Robots-Tag: noindex');
        header('Vary: Authorization');
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
        http_response_code($status);
        if ($status !== 304) {
            // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- JSON-Antwort mit Content-Type application/json
            echo $json;
        }
        exit;
    }

    /**
     * @param list<string> $path
     * @return array<string, mixed>
     */
    private function run(ApiEndpoint $endpoint, array $path): array
    {
        $principal = $this->principal = $this->authenticate();
        $service = ApiClientService::getInstance();
        $rate = $service->consume($principal->client);
        header('RateLimit-Limit: ' . $rate['limit']);
        header('RateLimit-Remaining: ' . $rate['remaining']);
        header('RateLimit-Reset: ' . $rate['reset']);
        if ($rate['exceeded']) {
            throw ApiException::tooManyRequests($rate['reset']);
        }
        if ($endpoint->scope !== null && !$principal->can($endpoint->scope)) {
            throw ApiException::forbidden('insufficient_scope', sprintf('Dafür braucht der Client den Scope „%s“.', $endpoint->scope));
        }
        $input = $endpoint->input($path, $_GET);

        // Ein Client ist keine Person mit Leserecht: Zugriffsregeln wirken wie für Gäste (4.6.1).
        return ContentAccess::asGuest(fn (): array => $this->dispatch($endpoint, $input));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function dispatch(ApiEndpoint $endpoint, array $input): array
    {
        return match ($endpoint->id) {
            'getClient' => ['data' => $this->client()],
            'listLocales' => ['data' => $this->localeList()],
            'listContentTypes' => ['data' => array_map($this->describeType(...), $this->sources())],
            'listContent' => $this->contentList($input),
            'getContent' => $this->content($input),
            'listCategories' => ['data' => $this->postsOnly()->categories($this->locale($input))],
            'listTags' => $this->paged($this->postsOnly()->tags($this->locale($input), $input['page'], $input['per_page']), $input),
            'listMedia' => $this->media($input),
            'search' => $this->search($input),
            'listAddresses' => $this->paged($this->reader()->addresses($this->source($input['type']), $this->locale($input), $input['page'], $input['per_page']), $input),
            default => throw ApiException::notFound(),
        };
    }

    private function authenticate(): ApiPrincipal
    {
        $token = JwtService::extractBearerToken();
        if ($token === null || strlen($token) > 4096) {
            throw ApiException::invalidToken();
        }
        $ip = Security::getClientIp();
        if (!str_starts_with($token, ApiClientService::KEY_PREFIX)) {
            return (new ApiTokenService())->principal($token, $ip);
        }
        [$clientId, $secret] = explode('_', substr($token, strlen(ApiClientService::KEY_PREFIX)), 2) + [1 => ''];
        try {
            $client = ApiClientService::getInstance()->authenticate($clientId, $secret, ApiClient::KIND_KEY, $ip);
        } catch (ApiException $e) {
            throw $e->status === 401 ? ApiException::invalidToken() : $e;
        }

        return new ApiPrincipal($client, ApiScopes::effective($client->scopes));
    }

    // ── Token und Beschreibung ───────────────────────────────────────────

    /** @return array<string, mixed> Antwort nach RFC 6749, Abschnitt 4.4 */
    private function token(): array
    {
        $ip = Security::getClientIp();
        $post = static function (string $name): string {
            $value = $_POST[$name] ?? '';

            return is_string($value) ? $value : throw ApiException::invalidRequest(sprintf('Das Feld „%s“ ist ungültig.', $name));
        };
        if ($post('grant_type') !== 'client_credentials') {
            throw $post('grant_type') === '' ? ApiException::invalidRequest('Das Feld „grant_type“ fehlt.') : new ApiException(400, 'unsupported_grant_type', 'Unterstützt wird nur „client_credentials“.');
        }
        [$clientId, $secret] = self::basicCredentials() ?? ['', ''];
        if ($post('client_id') !== '' || $post('client_secret') !== '') {
            if ($clientId !== '') {
                throw ApiException::invalidRequest('Zugangsdaten bitte nur auf einem Weg senden.');
            }
            [$clientId, $secret] = [$post('client_id'), $post('client_secret')];
        }
        if ($clientId === '' || $secret === '') {
            throw ApiException::invalidClient();
        }
        if (!Security::consumeDbRateLimit($ip, ApiClientService::TOKEN_ACTION, ApiClientService::TOKEN_LIMIT, 60)) {
            throw ApiException::tooManyRequests(60);
        }
        $client = ApiClientService::getInstance()->authenticate($clientId, $secret, ApiClient::KIND_CLIENT, $ip);

        $scopes = ApiScopes::effective($client->scopes);
        $requested = preg_split('/ +/', trim($post('scope')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($requested !== []) {
            if (array_diff($requested, $scopes) !== []) {
                throw new ApiException(400, 'invalid_scope', 'Ein angeforderter Scope ist unbekannt, wirkungslos oder dem Client nicht erlaubt.');
            }
            $scopes = array_values(array_intersect($scopes, $requested));
        }
        $rate = ApiClientService::getInstance()->consume($client);
        if ($rate['exceeded']) {
            throw ApiException::tooManyRequests($rate['reset']);
        }
        $issued = (new ApiTokenService())->issue($client, $scopes);

        return ['access_token' => $issued['token'], 'token_type' => 'Bearer', 'expires_in' => $issued['expires_in'], 'scope' => implode(' ', $scopes)];
    }

    /** @return array{0: string, 1: string}|null */
    private static function basicCredentials(): ?array
    {
        if (isset($_SERVER['PHP_AUTH_USER'])) {
            return [rawurldecode((string) $_SERVER['PHP_AUTH_USER']), rawurldecode((string) ($_SERVER['PHP_AUTH_PW'] ?? ''))];
        }
        $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        $decoded = stripos($header, 'Basic ') === 0 ? base64_decode(substr($header, 6), true) : false;

        return $decoded !== false && str_contains($decoded, ':') ? array_map(rawurldecode(...), explode(':', $decoded, 2)) : null;
    }

    /** @return array<string, mixed> */
    private function openApi(): array
    {
        return OpenApiDocument::build();
    }

    // ── Endpunkte ────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function client(): array
    {
        $client = $this->me()->client;

        return [
            'name' => $client->name,
            'api_version' => ApiRegistry::VERSION,
            'scopes' => $this->me()->scopes,
            'types' => array_column($this->sources(), 'key'),
            'locales' => $this->locales(),
            'rate_limit' => $client->rateLimit,
            'expires_at' => $client->expiresAt > 0 ? date(DATE_ATOM, $client->expiresAt) : null,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function localeList(): array
    {
        $localization = ContentLocalizationService::getInstance();

        return array_map(static fn (string $locale): array => [
            'code' => $locale,
            'name' => LocaleRegistry::nativeLabel($locale),
            'default' => $locale === 'de',
            'url' => ApiContentReader::absolute($localization->buildLocalizedPath('/', $locale)),
        ], $this->locales());
    }

    /** @return array<string, mixed> */
    private function describeType(ApiContentSource $source): array
    {
        $type = $source->definition;

        return [
            'type' => $source->key,
            'name' => $type->label ?? ($source->key === 'posts' ? 'Beiträge' : 'Seiten'),
            'archive_url' => $type !== null && $type->hasArchive ? ApiContentReader::absolute($type->archivePath()) : null,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function contentList(array $input): array
    {
        $source = $this->source($input['type']);
        if (($input['category'] !== null || $input['tag'] !== null) && $source->kind !== 'post') {
            throw ApiException::invalidRequest('Kategorien und Schlagwörter gibt es nur bei Beiträgen.');
        }

        return $this->paged($this->reader()->page($source, $this->locale($input), $this->fallback($input), $input), $input);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function content(array $input): array
    {
        $source = $this->source($input['type']);
        $item = $this->reader()->single($source, $input['id'], $this->locale($input), $this->fallback($input), $this->me()->allowsType(...)) ?? throw ApiException::notFound();

        return ['data' => $item + ['available_locales' => $this->reader()->availableLocales($source, $input['id'], $this->locales())]];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function media(array $input): array
    {
        if ($input['content_id'] !== null && $input['type'] === null) {
            throw ApiException::invalidRequest('„content_id“ braucht auch „type“.');
        }
        $sources = $input['type'] !== null ? [$this->source($input['type'])] : $this->sources();

        return $this->paged((new ApiMediaReader())->page($sources, $this->locales(), $input['content_id'], $input['page'], $input['per_page']), $input);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function search(array $input): array
    {
        $locale = $this->locale($input);
        $sources = $input['type'] !== null ? [$this->source($input['type'])] : $this->sources();
        $parsed = SiteSearchService::parseQuery($input['q']);
        if ($parsed['terms'] === []) {
            throw ApiException::invalidRequest('Der Suchbegriff ist zu kurz.');
        }
        // Eine Suche ist teuer: Es gilt dasselbe Kontingent je IP wie auf der Website.
        if (!SiteSearchService::claimSearch()) {
            throw ApiException::tooManyRequests(SiteSearchService::RATE_WINDOW);
        }
        $byType = [];
        foreach ($sources as $source) {
            $byType[$source->contentType()] = $source;
        }
        $found = (new ThemeRouter($this->router))->searchPublicIds($parsed, array_map('strval', array_keys($byType)), $locale);
        $ids = [];
        foreach ($found as $result) {
            $ids[$result['type']][] = $result['id'];
        }
        $items = [];
        foreach ($ids as $type => $typeIds) {
            $items[$type] = $this->reader()->byIds($byType[$type], $typeIds, $locale, false);
        }
        $visible = array_values(array_filter(array_map(static fn (array $result): ?array => $items[$result['type']][$result['id']] ?? null, $found)));

        return $this->paged(['data' => array_slice($visible, ($input['page'] - 1) * $input['per_page'], $input['per_page']), 'total' => count($visible)], $input);
    }

    // ── Rechte des Clients ───────────────────────────────────────────────

    private function me(): ApiPrincipal
    {
        return $this->principal ?? throw ApiException::invalidToken();
    }

    private function reader(): ApiContentReader
    {
        return new ApiContentReader($this->router);
    }

    private function postsOnly(): ApiContentReader
    {
        $this->source('posts');

        return $this->reader();
    }

    /** @return list<ApiContentSource> */
    private function sources(): array
    {
        return array_values(array_filter(array_map(
            fn (string $key): ?ApiContentSource => $this->me()->allowsType($key) ? ApiContentSource::find($key) : null,
            ApiClientService::contentTypes()
        )));
    }

    /** Unbekannte und gesperrte Typen antworten gleich, damit niemand nach vorhandenen Typen suchen kann. */
    private function source(string $key): ApiContentSource
    {
        return ($this->me()->allowsType($key) ? ApiContentSource::find($key) : null)
            ?? throw ApiException::forbidden('type_not_allowed', 'Diesen Inhaltstyp gibt es nicht oder der Client darf ihn nicht lesen.');
    }

    /** @return list<string> */
    private function locales(): array
    {
        return array_values(array_filter(ApiClientService::locales(), $this->me()->allowsLocale(...)));
    }

    /** @param array<string, mixed> $input */
    private function locale(array $input): string
    {
        $locales = $this->locales();
        $locale = $input['locale'] ?? $locales[0] ?? '';

        return in_array($locale, $locales, true) ? $locale : throw ApiException::forbidden('locale_not_allowed', 'Diese Sprache gibt es nicht oder der Client darf sie nicht lesen.');
    }

    /** @param array<string, mixed> $input */
    private function fallback(array $input): bool
    {
        if ($input['fallback'] === true && !$this->me()->allowsLocale('de')) {
            throw ApiException::forbidden('locale_not_allowed', 'Der Rückfall auf Deutsch ist diesem Client nicht erlaubt.');
        }

        return $input['fallback'] === true;
    }

    /**
     * @param array{data: list<array<string, mixed>>, total: int} $result
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function paged(array $result, array $input): array
    {
        return ['data' => $result['data'], 'pagination' => [
            'page' => $input['page'],
            'per_page' => $input['per_page'],
            'total' => $result['total'],
            'total_pages' => (int) ceil($result['total'] / $input['per_page']),
        ]];
    }
}
