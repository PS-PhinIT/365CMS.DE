<?php
declare(strict_types=1);

namespace CMS\Services;

use CMS\Services\Community\Support\IpHash;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Besucherschlüssel statt Sitzungskennung (PRIV-01, Schema v29, 4.3.6).
 *
 * `page_views.session_id`, `core_web_vitals.session_id` und `feature_usage.session_id` enthielten bis 4.3.5 die rohe PHP-Sitzungskennung (den Wert des
 * Cookies PHPSESSID). Wer die Tabellen lesen konnte (Datenbankabzug, Sicherung, SQL-Lesezugriff), konnte damit laufende
 * Sitzungen angemeldeter Benutzer übernehmen. Gespeichert wird seitdem ein nicht umkehrbarer Schlüssel:
 *
 *   `vk1:` + die ersten 32 Hex-Zeichen von HMAC-SHA256(Sitzungskennung, Schlüssel)
 *
 * Der Schlüssel wird per HKDF aus `AUTH_KEY` und `SECURE_AUTH_KEY` abgeleitet (ohne brauchbare Werte aus Datenbankname, Präfix
 * und Installationspfad; die Kennung selbst bleibt auch dann nicht rekonstruierbar). Dieselbe Sitzung ergibt denselben Schlüssel,
 * die Statistik (`COUNT(DISTINCT session_id)`) bleibt deshalb gleich. Das Präfix `vk1:` enthält einen Doppelpunkt, den PHP in
 * Sitzungskennungen nicht zulässt (erlaubt sind `a-z A-Z 0-9 , -`): Ein gehashter Wert ist so von einem rohen unterscheidbar, und
 * die Datenübernahme von Schema v29 (Services\Schema\SchemaV29::hashVisitorKeys()) hasht nichts doppelt.
 *
 * Schreiber (TrackingService, CoreWebVitalsService, FeatureUsageService; AP-436-10) nutzen {@see forCurrentSession()} bzw. {@see fromSessionId()}.
 */
final class VisitorKey
{
    public const PREFIX = 'vk1:';

    /** Hex-Zeichen des HMAC nach dem Präfix (128 Bit). */
    public const HASH_LENGTH = 32;

    /** Gesamtlänge eines Schlüssels (passt in `session_id VARCHAR(128)`). */
    public const LENGTH = 36;

    private const HKDF_INFO = '365cms-visitor-key-v1';

    private static ?string $key = null;

    private function __construct()
    {
    }

    /** Schlüssel zu einer Sitzungskennung; `null` für eine leere Kennung. Ein schon gehashter Wert bleibt unverändert. */
    public static function fromSessionId(?string $sessionId): ?string
    {
        $sessionId = trim((string) $sessionId);
        if ($sessionId === '') {
            return null;
        }
        if (self::isKey($sessionId)) {
            return $sessionId;
        }

        return self::PREFIX . substr(hash_hmac('sha256', $sessionId, self::key()), 0, self::HASH_LENGTH);
    }

    /** Schlüssel der laufenden PHP-Sitzung oder `null` ohne Sitzung. */
    public static function forCurrentSession(): ?string
    {
        return self::fromSessionId(session_id() ?: '');
    }

    /** Ist der Wert ein Besucherschlüssel (und keine rohe Sitzungskennung)? */
    public static function isKey(?string $value): bool
    {
        return is_string($value) && preg_match('/^vk1:[0-9a-f]{32}$/D', $value) === 1;
    }

    /** Nur für Tests: abgeleiteten Schlüssel verwerfen (andere Konstanten in einem neuen Prozess). */
    public static function resetForTests(): void
    {
        self::$key = null;
    }

    private static function key(): string
    {
        if (self::$key !== null) {
            return self::$key;
        }

        $material = '';
        foreach (['AUTH_KEY', 'SECURE_AUTH_KEY'] as $constant) {
            $value = defined($constant) ? constant($constant) : null;
            if (IpHash::usableSecret($value)) {
                $material .= $constant . '=' . (string) $value . "\n";
            }
        }
        if ($material === '') {
            $material = 'fallback|' . (defined('DB_NAME') ? (string) DB_NAME : '') . '|' . (defined('DB_PREFIX') ? (string) DB_PREFIX : '')
                . '|' . (defined('ABSPATH') ? (string) ABSPATH : __DIR__);
        }

        return self::$key = hash_hkdf('sha256', $material, 32, self::HKDF_INFO);
    }
}
