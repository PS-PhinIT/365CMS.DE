<?php
/**
 * Ein verwalteter API-Client (4.4.0, V44-04). Er ist kein CMS-Konto und hat keine Rolle.
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

if (!defined('ABSPATH')) {
    exit;
}

final class ApiClient
{
    /** Tauscht `client_id` und `client_secret` gegen ein kurzlebiges Token. */
    public const KIND_CLIENT = 'client';
    /** Fester Schlüssel für einfache, nur lesende Integrationen. */
    public const KIND_KEY = 'key';

    public const ACTIVE = 'active';
    public const PAUSED = 'paused';
    public const REVOKED = 'revoked';

    /**
     * @param list<string> $scopes
     * @param list<string> $types erlaubte Inhaltstypen, leer = alle
     * @param list<string> $locales erlaubte Sprachen, leer = alle
     * @param list<string> $allowedIps Adressen oder Netze, leer = alle
     */
    public function __construct(
        public readonly int $id,
        public readonly string $clientId,
        public readonly string $name,
        public readonly string $description,
        public readonly string $kind,
        public readonly array $scopes,
        public readonly array $types,
        public readonly array $locales,
        public readonly array $allowedIps,
        public readonly int $rateLimit,
        public readonly string $status,
        public readonly int $secretVersion,
        public readonly int $expiresAt,
        public readonly int $lastUsedAt,
        public readonly int $lastFailedAt,
        public readonly string $lastFailure,
        public readonly int $createdBy,
        public readonly int $createdAt,
        public readonly int $rotatedAt,
        public readonly int $revokedAt,
    ) {
    }

    /** @param array<string, mixed> $row Zeile aus `api_clients`; der Hash des Geheimnisses wird bewusst nicht übernommen */
    public static function fromRow(array $row): self
    {
        $list = static function (string $json): array {
            $value = json_decode($json, true);

            return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
        };

        return new self(
            (int) $row['id'],
            (string) $row['client_id'],
            (string) $row['name'],
            (string) ($row['description'] ?? ''),
            (string) $row['kind'] === self::KIND_KEY ? self::KIND_KEY : self::KIND_CLIENT,
            $list((string) $row['scopes_json']),
            $list((string) $row['types_json']),
            $list((string) $row['locales_json']),
            $list((string) $row['allowed_ips_json']),
            (int) $row['rate_limit'],
            (string) $row['status'],
            (int) $row['secret_version'],
            (int) $row['expires_at'],
            (int) $row['last_used_at'],
            (int) $row['last_failed_at'],
            (string) $row['last_failure'],
            (int) $row['created_by'],
            (int) $row['created_at'],
            (int) $row['rotated_at'],
            (int) $row['revoked_at'],
        );
    }

    public function isExpired(?int $now = null): bool
    {
        return $this->expiresAt > 0 && $this->expiresAt <= ($now ?? time());
    }

    /** Grund, aus dem der Client gerade nicht arbeiten darf, sonst null. */
    public function blockedReason(?int $now = null): ?string
    {
        return match (true) {
            $this->status === self::REVOKED => 'revoked',
            $this->status !== self::ACTIVE => 'paused',
            $this->isExpired($now) => 'expired',
            default => null,
        };
    }
}
