<?php
/**
 * Welche gespeicherten Geheimnisse brauchen noch einen früheren Schlüssel? (4.3.4, Audit 4.2 AP-07 Rest)
 *
 * Zählt die mit `CryptoService` verschlüsselten Werte je Speicher und Schlüssel-ID: verschlüsselte Einstellungen
 * (`settings.option_value`), TOTP-Secrets (`user_meta`, `mfa_secret`/`mfa_pending_secret`) und Webhook-Geheimnisse
 * (`webhook_endpoints.secret_encrypted`). Das Sicherheits-Audit zeigt daraus, ob nach einem Schlüsselwechsel noch Werte
 * auf einem früheren Schlüssel liegen (CMS_ENCRYPTION_KEYS_PREVIOUS dann nicht leeren) oder ob ein Schlüssel fehlt.
 * Nur lesende Zählabfragen; Klartext und Werte bleiben unberührt. Verschlüsselte Backup-Dateien zählen nicht mit
 * (sie brauchen ihren Schlüssel unabhängig davon, siehe BACKUP.md).
 *
 * @package CMSv2\Core\Services\Security
 */

declare(strict_types=1);

namespace CMS\Services\Security;

use CMS\Database;
use CMS\Services\CryptoService;

if (!defined('ABSPATH')) {
    exit;
}

final class StoredSecretKeyReport
{
    /** Bezeichnungen der Speicher für die Meldung. */
    public const STORE_LABELS = ['settings' => 'Einstellungen', 'mfa' => 'TOTP', 'webhooks' => 'Webhooks'];

    private readonly Database $db;
    private readonly CryptoService $crypto;

    public function __construct(?Database $db = null, ?CryptoService $crypto = null)
    {
        $this->db = $db ?? Database::instance();
        $this->crypto = $crypto ?? CryptoService::getInstance();
    }

    /**
     * @return array{weak_key: bool, current_key: string, previous_configured: int, total: int, stores: array<string, array<string, int>>,
     *     previous: array<string, int>, missing: array<string, int>, unavailable: list<string>}
     *     `stores`: je Speicher Schlüssel-ID → Anzahl; `previous`: Werte je früherem, noch vorhandenem Schlüssel;
     *     `missing`: Werte je Schlüssel-ID, die im Schlüsselring fehlt; `unavailable`: nicht lesbare Speicher
     */
    public function collect(): array
    {
        $prefix = $this->db->getPrefix();
        $queries = [
            'settings' => ["SELECT option_value FROM {$prefix}settings WHERE option_value LIKE ?", [CryptoService::PREFIX . '%']],
            'mfa' => ["SELECT meta_value FROM {$prefix}user_meta WHERE meta_key IN (?, ?)", ['mfa_secret', 'mfa_pending_secret']],
            'webhooks' => ["SELECT secret_encrypted FROM {$prefix}webhook_endpoints WHERE secret_encrypted IS NOT NULL AND secret_encrypted <> ''", []],
        ];

        $current = $this->crypto->currentKeyId();
        $report = [
            // Audit 4.3.6 (PRIV-06): Schlüssel aus Platzhaltern bzw. leeren AUTH_KEY/SECURE_AUTH_KEY abgeleitet.
            'weak_key' => $this->crypto->hasWeakKey(),
            'current_key' => $current,
            'previous_configured' => $this->crypto->previousKeyCount(),
            'total' => 0,
            'stores' => [],
            'previous' => [],
            'missing' => [],
            'unavailable' => [],
        ];
        foreach ($queries as $store => [$sql, $params]) {
            try {
                $values = $this->db->get_col($sql, $params);
            } catch (\Throwable) {
                $report['unavailable'][] = $store;
                continue;
            }
            $counts = [];
            foreach ($values as $value) {
                $keyId = $this->crypto->keyIdOf((string) $value);
                if ($keyId === null) {
                    continue;
                }
                $counts[$keyId] = ($counts[$keyId] ?? 0) + 1;
                $report['total']++;
                if ($keyId === $current) {
                    continue;
                }
                $bucket = $this->crypto->hasKey($keyId) ? 'previous' : 'missing';
                $report[$bucket][$keyId] = ($report[$bucket][$keyId] ?? 0) + 1;
            }
            ksort($counts);
            $report['stores'][$store] = $counts;
        }
        ksort($report['previous']);
        ksort($report['missing']);

        return $report;
    }

    /**
     * Ergebnis für das Sicherheits-Audit.
     *
     * @param array<string, mixed> $report Ergebnis von `collect()`
     * @return array{status: string, detail: string} `ok`, `warning` (früherer Schlüssel noch nötig) oder `critical` (Schlüssel fehlt)
     */
    public static function summarize(array $report): array
    {
        $current = (string) ($report['current_key'] ?? '');
        $perStore = static function (array $report, callable $match): string {
            $parts = [];
            foreach ((array) ($report['stores'] ?? []) as $store => $counts) {
                $count = 0;
                foreach ((array) $counts as $keyId => $n) {
                    if ($match((string) $keyId)) {
                        $count += (int) $n;
                    }
                }
                if ($count > 0) {
                    $parts[] = (self::STORE_LABELS[$store] ?? $store) . ': ' . $count;
                }
            }

            return implode(', ', $parts);
        };
        $unavailable = (array) ($report['unavailable'] ?? []);
        $unavailableHint = $unavailable === [] ? '' : ' Nicht geprüft (Tabelle nicht lesbar): '
            . implode(', ', array_map(static fn (string $store): string => self::STORE_LABELS[$store] ?? $store, $unavailable)) . '.';

        // Audit 4.3.6 (PRIV-06): Ohne CMS_ENCRYPTION_KEY und mit Platzhaltern in AUTH_KEY/SECURE_AUTH_KEY ist der Hauptschlüssel aus
        // öffentlich bekannten Texten ableitbar; ein Datenbankabzug genügt dann zum Entschlüsseln. Vorher nur im Backup-Status.
        // Backups verschlüsselt CryptoService::encryptFile() bewusst weiter: Eine Sperre brächte keinen Schutz (ein so verschlüsseltes
        // Backup ist so lesbar wie ein unverschlüsseltes, das ohnehin zulässig ist), würde aber die Sicherung stoppen.
        if (!empty($report['weak_key'])) {
            return [
                'status' => 'critical',
                'detail' => sprintf(
                    'Kein sicherer Schlüssel konfiguriert: CMS_ENCRYPTION_KEY fehlt und AUTH_KEY/SECURE_AUTH_KEY sind leer oder Platzhalter der Vorlage. Der Schlüssel ist öffentlich ableitbar, neue Geheimnisse (Passwörter, TOTP, Webhook-Geheimnisse) werden deshalb nicht gespeichert. Verschlüsselte Backups werden weiter erstellt, sind mit diesem Schlüssel aber nicht geschützt (wie unverschlüsselte). In config/app.php einen zufälligen CMS_ENCRYPTION_KEY setzen (64 Hex-Zeichen); vorhandene Geheimnisse (%d) werden danach umgeschlüsselt. Kann ein Datenbankabzug in fremde Hände gelangt sein, die Geheimnisse beim jeweiligen Anbieter erneuern.',
                    (int) ($report['total'] ?? 0)
                ) . $unavailableHint,
            ];
        }

        $missing = (array) ($report['missing'] ?? []);
        if ($missing !== []) {
            return [
                'status' => 'critical',
                'detail' => sprintf(
                    '%d verschlüsselte(r) Wert(e) brauchen Schlüssel %s, der nicht mehr konfiguriert ist (%s) – den früheren Schlüssel wieder in CMS_ENCRYPTION_KEYS_PREVIOUS eintragen; sonst die betroffenen Geheimnisse (Passwörter, TOTP, Webhook-Geheimnisse) neu setzen.',
                    array_sum($missing),
                    implode(', ', array_keys($missing)),
                    $perStore($report, static fn (string $keyId): bool => isset($missing[$keyId]))
                ) . $unavailableHint,
            ];
        }

        $previous = (array) ($report['previous'] ?? []);
        if ($previous !== []) {
            return [
                'status' => 'warning',
                'detail' => sprintf(
                    '%d verschlüsselte(r) Wert(e) liegen noch auf dem früheren Schlüssel %s (%s) – CMS_ENCRYPTION_KEYS_PREVIOUS und AUTH_KEY/SECURE_AUTH_KEY noch nicht ändern. Die Umschlüsselung läuft beim nächsten Seitenaufruf; bleibt der Hinweis, das Protokoll prüfen.',
                    array_sum($previous),
                    implode(', ', array_keys($previous)),
                    $perStore($report, static fn (string $keyId): bool => isset($previous[$keyId]))
                ) . $unavailableHint,
            ];
        }

        $detail = sprintf('Alle %d gespeicherten Geheimnisse nutzen den aktuellen Schlüssel %s.', (int) ($report['total'] ?? 0), $current);
        if ((int) ($report['previous_configured'] ?? 0) > 0) {
            $detail .= ' CMS_ENCRYPTION_KEYS_PREVIOUS kann geleert werden; ältere verschlüsselte Backups brauchen den früheren Schlüssel aber weiter (vor dem Leeren getrennt aufbewahren).';
        }

        return ['status' => $unavailable === [] ? 'ok' : 'warning', 'detail' => $detail . $unavailableHint];
    }
}
