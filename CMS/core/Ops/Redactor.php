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
 * - Werte: PEM-Blöcke, JWT, E-Mail-Adressen, IPv4/IPv6-Adressen und Zugangsdaten in Texten über
 *   `Logger::maskCredentialsInText()` (Bearer, `Authorization: Basic …`, URL-Zugangsdaten auch ohne Benutzer wie
 *   `redis://:pw@`, `password=…`/`token=…` in Text, Query und DSN, zusammengesetzte Namen wie `db_password`,
 *   `client_secret`, `access_token`, JSON-Schlüssel).
 * - Ausnahmen werden zum Klassennamen, andere Objekte ebenso; nie `getMessage()`.
 */
final class Redactor
{
    public const REMOVED = '[entfernt]';

    private const MAX_DEPTH = 8;

    /** {@see foreignText()}: längere Fremdtexte werden vor dem Maskieren auf diese Bytezahl gekürzt. */
    public const FOREIGN_TEXT_INPUT_LIMIT = 16384;

    /** Schlüsselteile (snake_case) mit Personenbezug oder Verbindungsangaben. */
    private const PERSONAL_PARTS = ['email', 'ip', 'iban', 'phone', 'recipient', 'dsn'];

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
        if (is_int($key)) {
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

    /**
     * Audit 4.2.0 (AP-20.5, INFO-3), seit 4.3.4: die eine Maske für Fremdtexte, bevor sie gespeichert werden.
     *
     * Fremdtexte sind Fehlermeldungen der Gegenstelle (SMTP-Server, Azure/Entra, Stripe, Mollie, Webhook-Empfänger).
     * Sie landen im Mail-Protokoll, an Zahlungsereignissen, im Webhook-Protokoll und im Audit-Log und können
     * zurückgespiegelte Zugangsdaten, Token, E-Mail- oder IP-Adressen enthalten.
     *
     * Ablauf: Eingabe vorab auf {@see FOREIGN_TEXT_INPUT_LIMIT} Byte begrenzen (Regex-Kosten), ungültiges UTF-8
     * ersetzen, Steuerzeichen (C0, DEL, C1, Bidi-Steuerzeichen) zu Leerzeichen, Leerraum zusammenfassen, dann
     * {@see redactText()} (Zugangsdaten, JWT, PEM, E-Mail, IP → `[entfernt]`) und erst danach auf `$maxLength` Zeichen
     * kürzen, damit ein angeschnittenes Geheimnis nicht unmaskiert stehen bleibt. Idempotent.
     */
    public static function foreignText(string $value, int $maxLength = 500): string
    {
        $maxLength = max(1, $maxLength);
        if (strlen($value) > self::FOREIGN_TEXT_INPUT_LIMIT) {
            $value = substr($value, 0, self::FOREIGN_TEXT_INPUT_LIMIT);
        }
        $value = mb_scrub($value, 'UTF-8');
        $value = preg_replace('/[\x{00}-\x{1F}\x{7F}-\x{9F}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $value) ?? '';
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if ($value === '') {
            return '';
        }

        return rtrim(mb_substr(self::redactText($value), 0, $maxLength, 'UTF-8'));
    }

    public static function redactText(string $value): string
    {
        $r = self::REMOVED;
        $value = preg_replace('/-----BEGIN [A-Z0-9 ]+-----.*?(?:-----END [A-Z0-9 ]+-----|$)/s', $r, $value) ?? $value;
        // Audit 4.3 OPS-02: Zugangsdaten über dieselben Muster wie der Logger; vor dem E-Mail-Muster, damit der Host in
        // `redis://[entfernt]@cache.local` lesbar bleibt.
        $value = Logger::maskCredentialsInText($value, $r);
        $patterns = [
            '/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]*/' => $r,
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
                // 4.3.4 (AP-20.5): IPv4 mit Port (`203.0.113.7:443`, etwa aus Verbindungsfehlern); der Port bleibt lesbar.
                if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})(:\d{1,5})$/', $candidate, $parts) === 1
                    && filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    return $r . $parts[2] . substr($match[0], strlen($candidate));
                }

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
