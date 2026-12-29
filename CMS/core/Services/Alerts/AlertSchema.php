<?php

declare(strict_types=1);

namespace CMS\Services\Alerts;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Einmaliger Update-Schritt `capabilities_v28` (Schema v28, 4.3.0, W3.0; DOC_PLAN/v4/4.3-DATA-MODEL.md).
 *
 * - Recht `manage_alerts` für die Rolle `admin` (Alarme ändern und bestätigen; ansehen bleibt bei `manage_system`).
 *   Vorhandene Zeilen in `role_permissions` werden nie überschrieben (`INSERT IGNORE` auf `uk_role_cap`).
 * - Übernahme von `security_alerts.last_sent` in `alert_state`: je Sicherheitsart eine entwarnte Zeile mit dem Zeitpunkt
 *   der letzten Mail (`last_sent_at`, in UTC), damit der Cooldown der Sicherheitsalarme nach dem Update weiter gilt und
 *   nicht sofort alle Sicherheitsmails erneut kommen. Vorhandene Zeilen bleiben unverändert.
 *
 * Wie `CommunityCapabilities::migrate()` arbeitet die Klasse nur mit der übergebenen Verbindung (DB-410-02) und setzt
 * den Marker erst, wenn alles geschrieben ist; bei einem Datenbankfehler fehlt er, und der nächste Lauf versucht es erneut.
 */
final class AlertSchema
{
    public const MARKER = 'capabilities_v28';

    public const CAPABILITY = 'manage_alerts';

    /** @var array<string, list<string>> Standard: nur `admin` (D43-05). */
    public const DEFAULT_GRANTS = ['admin' => [self::CAPABILITY]];

    public const TABLE = 'alert_state';

    /** Einstellung aus 4.2 (`SecurityAlertService`, Gruppe `security_alerts`, Schlüssel `last_sent`). */
    public const LEGACY_LAST_SENT = 'security_alerts.last_sent';

    /** @var array<string, string> Sicherheitsart aus 4.2 => Titel des Alarms `security.<art>` */
    public const SECURITY_TYPES = [
        'bruteforce' => 'Login-Brute-Force',
        'antispam' => 'AntiSpam-Spitze',
        'firewall' => 'Firewall-Blocks',
    ];

    /**
     * @param ?string $timezone Zeitzone, in der 4.2 `sent_at` geschrieben hat (`date()`); Standard: PHP-Zeitzone dieses Laufs
     * @return array{granted: list<array{0: string, 1: string}>, taken_over: list<string>} leer, wenn der Schritt schon lief
     *
     * @throws \Throwable bei Datenbankfehlern oder fehlender Tabelle `alert_state`; der Marker fehlt dann
     */
    public static function migrate(Database $db, ?string $timezone = null): array
    {
        $prefix = $db->getPrefix();
        $settings = $prefix . 'settings';

        if ((int) $db->get_var("SELECT COUNT(*) FROM {$settings} WHERE option_name = ?", [self::MARKER]) > 0) {
            return ['granted' => [], 'taken_over' => []];
        }
        if (!$db->tableExists($prefix . self::TABLE)) {
            throw new \RuntimeException('Tabelle ' . self::TABLE . ' fehlt; capabilities_v28 bleibt offen.');
        }

        \CMS\Services\Community\Support\CommunityCapabilities::ensurePermissionsTable($db);

        $granted = [];
        foreach (self::DEFAULT_GRANTS as $role => $capabilities) {
            foreach ($capabilities as $capability) {
                $statement = $db->execute(
                    "INSERT IGNORE INTO {$prefix}role_permissions (role, capability, granted) VALUES (?, ?, 1)",
                    [$role, $capability]
                );
                if ($statement->rowCount() === 1) {
                    $granted[] = [$role, $capability];
                }
            }
        }

        $takenOver = self::takeOverSecurityLastSent($db, $timezone ?? date_default_timezone_get());

        $db->execute(
            "INSERT INTO {$settings} (option_name, option_value, autoload) VALUES (?, ?, 0)
             ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
            [self::MARKER, gmdate('Y-m-d H:i:s')]
        );

        return ['granted' => $granted, 'taken_over' => $takenOver];
    }

    /**
     * @return list<string> übernommene Schlüssel (`security.bruteforce` …), ohne schon vorhandene
     */
    public static function takeOverSecurityLastSent(Database $db, string $timezone): array
    {
        $prefix = $db->getPrefix();
        $raw = $db->get_var("SELECT option_value FROM {$prefix}settings WHERE option_name = ?", [self::LEGACY_LAST_SENT]);
        $lastSent = self::decodeSetting(is_string($raw) ? $raw : '');

        $takenOver = [];
        foreach (self::SECURITY_TYPES as $type => $title) {
            $entry = $lastSent[$type] ?? null;
            $sentAt = is_array($entry) ? self::toUtc((string) ($entry['sent_at'] ?? ''), $timezone) : null;
            if ($sentAt === null) {
                continue;
            }
            $key = 'security.' . $type;
            $statement = $db->execute(
                "INSERT IGNORE INTO {$prefix}" . self::TABLE . " (alert_key, source, severity, title, message, context_json,
                    first_raised_at, last_raised_at, last_sent_at, last_channels, occurrences, suppressed_count, resolved_at)
                 VALUES (?, 'security', 'warning', ?, ?, NULL, ?, ?, ?, 'mail', 1, 0, ?)",
                [$key, $title, 'Aus 4.2 übernommen (letzte Sicherheitsmail).', $sentAt, $sentAt, $sentAt, $sentAt]
            );
            if ($statement->rowCount() === 1) {
                $takenOver[] = $key;
            }
        }

        return $takenOver;
    }

    /**
     * Wert aus `settings` (`SettingsService` speichert Arrays als `json:{…}`).
     *
     * @return array<string, mixed>
     */
    private static function decodeSetting(string $raw): array
    {
        if (str_starts_with($raw, 'json:')) {
            $raw = substr($raw, 5);
        }
        $decoded = $raw === '' ? null : json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** `Y-m-d H:i:s` in `$timezone` → UTC; null bei ungültigem Wert oder unbekannter Zeitzone. */
    private static function toUtc(string $value, string $timezone): ?string
    {
        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Throwable) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $zone);
        if ($date === false || $date->format('Y-m-d H:i:s') !== $value) {
            return null;
        }

        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
