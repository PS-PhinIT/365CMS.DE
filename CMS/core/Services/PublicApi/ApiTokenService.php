<?php
/**
 * Kurzlebige Zugriffstokens der API-Clients (4.4.0, V44-04).
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

use CMS\Services\JwtService;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Der Schlüssel ist aus dem Schlüssel der Website abgeleitet und nur für diesen Zweck gültig: Ein Token eines Clients meldet nie
 * ein Konto an, ein Token eines Kontos öffnet nie die verwaltete API.
 */
final class ApiTokenService
{
    public const TTL = 900;
    private const PURPOSE = 'api-client';
    private const ALGORITHM = 'HS256';

    /** Lässt sich unterschreiben? Nein, wenn weder JWT_SECRET noch AUTH_KEY eingerichtet ist. */
    public static function available(): bool
    {
        return JwtService::getInstance()->deriveKey(self::PURPOSE) !== '';
    }

    /**
     * @param list<string> $scopes
     * @return array{token: string, expires_in: int}
     */
    public function issue(ApiClient $client, array $scopes): array
    {
        $now = time();
        $ttl = $client->expiresAt > 0 ? min(self::TTL, $client->expiresAt - $now) : self::TTL;
        $token = JWT::encode([
            'iss' => JwtService::getInstance()->getIssuer(),
            'aud' => self::audience(),
            'sub' => $client->clientId,
            'scope' => implode(' ', $scopes),
            'ver' => $client->secretVersion,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $ttl,
            'jti' => bin2hex(random_bytes(16)),
        ], $this->key(), self::ALGORITHM);

        return ['token' => $token, 'expires_in' => $ttl];
    }

    public function principal(string $token, string $ip): ApiPrincipal
    {
        try {
            $claims = JWT::decode($token, new Key($this->key(), self::ALGORITHM));
        } catch (ApiException $e) {
            throw $e;
        } catch (\Throwable) {
            throw ApiException::invalidToken();
        }
        // Ablauf und Unterschrift hat JWT::decode() geprüft, aber nur, wenn das Token die Angaben enthält.
        if (($claims->iss ?? null) !== JwtService::getInstance()->getIssuer() || ($claims->aud ?? null) !== self::audience()
            || !is_string($claims->sub ?? null) || !is_string($claims->scope ?? null) || !is_int($claims->ver ?? null)
            || !is_int($claims->exp ?? null) || !is_string($claims->jti ?? null) || $claims->jti === '') {
            throw ApiException::invalidToken();
        }
        $client = ApiClientService::getInstance()->forToken($claims->sub, $claims->ver, $ip);

        // Es gelten nur Scopes, die der Client auch jetzt noch hat.
        return new ApiPrincipal($client, array_values(array_intersect(ApiScopes::effective($client->scopes), explode(' ', $claims->scope))));
    }

    private static function audience(): string
    {
        return rtrim((string) SITE_URL, '/') . '/api/v1';
    }

    private function key(): string
    {
        $key = JwtService::getInstance()->deriveKey(self::PURPOSE);

        return $key !== '' ? $key : throw new ApiException(503, 'temporarily_unavailable', 'Die Anmeldung ist auf dieser Website nicht eingerichtet.');
    }
}
