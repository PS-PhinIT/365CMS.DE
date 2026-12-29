<?php
/**
 * Ablehnung einer API-Anfrage: HTTP-Status, maschinenlesbarer Code und Text ohne interne Angaben (4.4.0, V44-04).
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

if (!defined('ABSPATH')) {
    exit;
}

final class ApiException extends \RuntimeException
{
    /** @param array<string, string> $headers */
    public function __construct(public readonly int $status, public readonly string $error, string $description, public readonly array $headers = [])
    {
        parent::__construct($description);
    }

    public static function invalidRequest(string $description): self
    {
        return new self(400, 'invalid_request', $description);
    }

    public static function notFound(): self
    {
        return new self(404, 'not_found', 'Der Inhalt existiert nicht oder ist für diesen Client nicht verfügbar.');
    }

    /** Immer dieselbe Antwort: Sie verrät nicht, ob es den Client gibt, ob das Geheimnis stimmt oder ob er gesperrt ist. */
    public static function invalidClient(): self
    {
        return new self(401, 'invalid_client', 'Die Anmeldung des Clients ist fehlgeschlagen.', ['WWW-Authenticate' => 'Basic realm="365CMS API"']);
    }

    public static function invalidToken(): self
    {
        return new self(401, 'invalid_token', 'Das Zugriffstoken fehlt, ist abgelaufen oder ungültig.', ['WWW-Authenticate' => 'Bearer realm="365CMS API", error="invalid_token"']);
    }

    public static function forbidden(string $error, string $description): self
    {
        return new self(403, $error, $description);
    }

    public static function tooManyRequests(int $retryAfter): self
    {
        return new self(429, 'rate_limited', 'Zu viele Anfragen. Bitte später erneut versuchen.', ['Retry-After' => (string) max(1, $retryAfter)]);
    }
}
