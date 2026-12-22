<?php
declare(strict_types=1);

namespace CMS\Ops;

use CMS\Logger;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Entfernt Secrets und Personenbezug aus Laufergebnissen, Kontext und Diagnose (4.3, W1.4; V43-05).
 *
 * - Schlüssel: Zugangsdaten wie im Logger (`Logger::isSensitiveKey()`), dazu Personenbezug (`email`, `mail`, `ip`,
 *   `ip_address`, `user_agent`, `iban`, `phone`, `recipient`) und Verbindungsangaben (`dsn`). Der Wert wird zu `[entfernt]`.
 * - Werte: Bearer-Token, PEM-Blöcke, JWT, Zugangsdaten in URLs (`https://user:pass@`), `password=…`/`token=…` in
 *   Text, Query und DSN, E-Mail-Adressen sowie IPv4/IPv6-Adressen.
 * - Ausnahmen werden zum Klassennamen, andere Objekte ebenso; nie `getMessage()`.
 */
final class Redactor
{
    public const REMOVED = '[entfernt]';

    private const MAX_DEPTH = 8;

    /** Schlüsselteile (snake_case) mit Personenbezug oder Verbindungsangaben. */
    private const PERSONAL_PARTS = ['email', 'ip', 'iban', 'phone', 'recipient', 'dsn'];

    /**
     * Zählwerte ohne Personenbezug, deren Schlüssel nur dem Namen nach einen Teil wie `ip` enthält (Audit 4.3 CLI-04:
     * `user:unlock` meldet `ip_attempts_kept`, die Anzahl verbleibender Anmeldeversuche je IP, keine Adresse).
     */
    private const COUNT_KEYS = ['ip_attempts_kept'];

    public static function redact(mixed $value, int|string $key = '', int $depth = 0): mixed
    {
        if ($key !== '' && self::isRedactedKey($key)) {
            return self::REMOVED;
        }

        return match (true) {
            is_string($value) => self::redactText($value),
            is_array($value) => $depth >= self::MAX_DEPTH ? self::REMOVED : self::redactArray($value, $depth + 1),
            is_object($value) => $value::class,
            default => $value,
        };
    }

    public static function isRedactedKey(int|string $key): bool
    {
        if (is_int($key) || in_array($key, self::COUNT_KEYS, true)) {
            return false;
        }
        if (Logger::isSensitiveKey($key)) {
            return true;
        }

        $normalized = strtolower(preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key) ?? $key);
        $normalized = trim(preg_replace('/[^a-z0-9]+/', '_', $normalized) ?? $normalized, '_');
        $parts = explode('_', $normalized);

        return array_intersect($parts, self::PERSONAL_PARTS) !== []
            || end($parts) === 'mail'
            || str_contains($normalized, 'user_agent') || str_contains($normalized, 'useragent')
            || str_contains($normalized, 'remote_addr');
    }

    public static function redactText(string $value): string
    {
        $r = self::REMOVED;
        $patterns = [
            '/-----BEGIN [A-Z0-9 ]+-----.*?(?:-----END [A-Z0-9 ]+-----|$)/s' => $r,
            '/\bBearer\s+[A-Za-z0-9._~+\/-]+=*/i' => 'Bearer ' . $r,
            '/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]*/' => $r,
            '#\b([a-z][a-z0-9+.-]*://)[^/\s:@]+:[^/\s@]*@#i' => '$1' . $r . '@',
            '/([?&;](?:token|csrf_token|nonce|key|secret|password|passwd|pass|pwd|signature|sig)=)[^&;\s]+/i' => '$1' . $r,
            '/\b(password|passwd|passphrase|secret|token|credential|api[_-]?key|access[_-]?key|secret[_-]?key)(\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s&;,]+)/i' => '$1$2' . $r,
            '/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/' => $r,
        ];
        foreach ($patterns as $pattern => $replacement) {
            $value = preg_replace($pattern, $replacement, $value) ?? $value;
        }

        // IP-Adressen: Kandidaten aus Ziffern/Hex, Punkten und Doppelpunkten, die filter_var als IP anerkennt
        // (Versionsnummern wie 10.11.6 oder Uhrzeiten wie 12:30:45 bleiben stehen).
        return preg_replace_callback('/(?<![\w.:])[0-9A-Fa-f.:]{2,45}(?![\w:])/', static function (array $match) use ($r): string {
            $candidate = rtrim($match[0], '.');
            if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
                return $match[0];
            }

            return $r . substr($match[0], strlen($candidate));
        }, $value) ?? $value;
    }

    /**
     * @param array<int|string, mixed> $values
     * @return array<int|string, mixed>
     */
    private static function redactArray(array $values, int $depth): array
    {
        $redacted = [];
        foreach ($values as $childKey => $childValue) {
            $redacted[$childKey] = self::redact($childValue, $childKey, $depth);
        }

        return $redacted;
    }
}
