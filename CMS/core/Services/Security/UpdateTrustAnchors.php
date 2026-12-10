<?php
/**
 * Vertrauensanker für signierte Core-Update-Pakete (42X-06, Version 4.2.9).
 *
 * Die öffentlichen Ed25519-Schlüssel liegen bewusst im ausgelieferten Code und nicht im Update-Feed: Wer den Feed
 * (`update.json`) oder den Download-Host kontrolliert, kann Paket, Prüfsumme und Signatur austauschen, aber keinen
 * Anker einschleusen. Neue Anker kommen nur mit einem Update, das bereits von einem vertrauten Schlüssel signiert ist,
 * oder per Hand über `config/app.php` (Konstante `CMS_UPDATE_TRUST_ANCHORS`, siehe unten).
 *
 * Eintrag:
 *   'key_id'      => '365cms-release-2027a'    Kennung, steht auch in der Signatur ([a-z0-9][a-z0-9._-]{2,63})
 *   'public_key'  => '<Base64, 32 Byte>'        öffentlicher Ed25519-Schlüssel (libsodium `crypto_sign`)
 *   'valid_from'  => '2027-01-01'               erster gültiger Tag (UTC, optional)
 *   'valid_until' => '2029-12-31'               letzter gültiger Tag (UTC, einschließlich, optional)
 *   'revoked'     => false                       true = widerrufen (Kompromittierung, Ausmusterung)
 *
 * `config/app.php` darf Anker nur ergänzen oder einen Anker aus dem Code widerrufen, nie dessen Schlüssel oder Laufzeit
 * ändern: `define('CMS_UPDATE_TRUST_ANCHORS', [['key_id' => '…', 'public_key' => '…'], ['key_id' => '…', 'revoked' => true]]);`
 *
 * Ablauf von Schlüsselerzeugung, Rotation und Widerruf: DOC/core/SECURITY.md §8a.
 *
 * @package CMSv2\Core\Services\Security
 */

declare(strict_types=1);

namespace CMS\Services\Security;

if (!defined('ABSPATH')) {
    exit;
}

final class UpdateTrustAnchors
{
    /**
     * Vom Herausgeber gepflegte Anker. Noch leer: Es gibt noch keinen Release-Schlüssel. Solange die Liste (einschließlich
     * `CMS_UPDATE_TRUST_ANCHORS`) leer ist, installiert der Updater wie 4.2.0 nur mit SHA-256-Prüfung und zeigt einen Hinweis.
     *
     * @var list<array{key_id: string, public_key: string, valid_from?: string, valid_until?: string, revoked?: bool}>
     */
    public const ANCHORS = [];

    /** Konstante in `config/app.php` für zusätzliche Anker und Widerrufe. */
    public const CONFIG_CONSTANT = 'CMS_UPDATE_TRUST_ANCHORS';

    private const KEY_ID_PATTERN = '/^[a-z0-9][a-z0-9._-]{2,63}$/';
    private const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';

    /**
     * Anker aus Code und Konfiguration.
     *
     * @return list<array{key_id: string, public_key: string, valid_from: ?int, valid_until: ?int, revoked: bool, source: string, problem: string}>
     */
    public static function load(): array
    {
        $configured = defined(self::CONFIG_CONSTANT) ? constant(self::CONFIG_CONSTANT) : [];

        return self::merge(self::ANCHORS, is_array($configured) ? $configured : []);
    }

    /**
     * Führt Code- und Konfigurationsanker zusammen. Fehlerhafte Einträge bleiben mit `problem` in der Liste, damit sie in
     * der Vorabprüfung sichtbar sind und als „konfiguriert“ zählen (fail-closed), werden aber nie zum Prüfen verwendet.
     *
     * @param array<int|string, mixed> $code
     * @param array<int|string, mixed> $config
     * @return list<array{key_id: string, public_key: string, valid_from: ?int, valid_until: ?int, revoked: bool, source: string, problem: string}>
     */
    public static function merge(array $code, array $config): array
    {
        /** @var array<string, array{key_id: string, public_key: string, valid_from: ?int, valid_until: ?int, revoked: bool, source: string, problem: string}> $anchors */
        $anchors = [];
        $broken = [];

        foreach ($code as $entry) {
            $anchor = self::normalize($entry, 'code');
            if ($anchor['problem'] !== '' || isset($anchors[$anchor['key_id']])) {
                if ($anchor['problem'] === '') {
                    $anchor['problem'] = 'Schlüsselkennung doppelt vergeben.';
                }
                $broken[] = $anchor;
                continue;
            }
            $anchors[$anchor['key_id']] = $anchor;
        }

        foreach ($config as $entry) {
            $keyId = is_array($entry) ? strtolower(trim((string) ($entry['key_id'] ?? ''))) : '';
            if ($keyId !== '' && isset($anchors[$keyId])) {
                // Ein Code-Anker lässt sich per Konfiguration nur widerrufen, nicht ersetzen oder verlängern.
                $publicKey = trim((string) ($entry['public_key'] ?? ''));
                if ($publicKey !== '' && !hash_equals($anchors[$keyId]['public_key'], $publicKey)) {
                    $broken[] = ['key_id' => $keyId, 'public_key' => '', 'valid_from' => null, 'valid_until' => null, 'revoked' => true, 'source' => 'config',
                        'problem' => 'Schlüssel weicht vom gleichnamigen Anker im Code ab und wird ignoriert.'];
                    continue;
                }
                if (!empty($entry['revoked'])) {
                    $anchors[$keyId]['revoked'] = true;
                }
                continue;
            }

            $anchor = self::normalize($entry, 'config');
            if ($anchor['problem'] !== '' || isset($anchors[$anchor['key_id']])) {
                if ($anchor['problem'] === '') {
                    $anchor['problem'] = 'Schlüsselkennung doppelt vergeben.';
                }
                $broken[] = $anchor;
                continue;
            }
            $anchors[$anchor['key_id']] = $anchor;
        }

        return [...array_values($anchors), ...$broken];
    }

    /**
     * @return array{key_id: string, public_key: string, valid_from: ?int, valid_until: ?int, revoked: bool, source: string, problem: string}
     */
    public static function normalize(mixed $entry, string $source): array
    {
        $anchor = ['key_id' => '', 'public_key' => '', 'valid_from' => null, 'valid_until' => null, 'revoked' => true, 'source' => $source, 'problem' => ''];
        if (!is_array($entry)) {
            $anchor['problem'] = 'Eintrag ist keine Liste.';

            return $anchor;
        }

        $anchor['key_id'] = strtolower(trim((string) ($entry['key_id'] ?? '')));
        if (preg_match(self::KEY_ID_PATTERN, $anchor['key_id']) !== 1) {
            $anchor['problem'] = 'Ungültige Schlüsselkennung.';

            return $anchor;
        }

        $publicKey = trim((string) ($entry['public_key'] ?? ''));
        $raw = base64_decode($publicKey, true);
        if (!is_string($raw) || strlen($raw) !== 32) {
            $anchor['problem'] = 'Öffentlicher Schlüssel ist kein Base64-kodierter Ed25519-Schlüssel (32 Byte).';

            return $anchor;
        }
        $anchor['public_key'] = $publicKey;

        foreach (['valid_from' => false, 'valid_until' => true] as $field => $endOfDay) {
            $value = trim((string) ($entry[$field] ?? ''));
            if ($value === '') {
                continue;
            }
            $date = preg_match(self::DATE_PATTERN, $value) === 1
                ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'))
                : false;
            if (!$date instanceof \DateTimeImmutable || $date->format('Y-m-d') !== $value) {
                $anchor['problem'] = 'Ungültiges Datum in ' . $field . ' (erwartet JJJJ-MM-TT).';

                return $anchor;
            }
            $anchor[$field] = $date->getTimestamp() + ($endOfDay ? 86399 : 0);
        }

        if ($anchor['valid_from'] !== null && $anchor['valid_until'] !== null && $anchor['valid_until'] < $anchor['valid_from']) {
            $anchor['problem'] = 'valid_until liegt vor valid_from.';

            return $anchor;
        }

        $anchor['revoked'] = !empty($entry['revoked']);

        return $anchor;
    }
}
