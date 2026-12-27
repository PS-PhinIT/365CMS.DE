<?php
/**
 * Ed25519-Signaturprüfung für Core-Update-Pakete (42X-06, Version 4.2.9).
 *
 * Signiert wird nicht die ZIP-Datei, sondern eine kanonische Nachricht aus Schema-Kennung, Paketname, Pakettyp
 * (`update` | `full`), Version und SHA-256 des Pakets (siehe canonicalMessage()). Damit gilt eine Signatur nur für
 * genau dieses Paket dieser Version: Eine alte, gültige Signatur passt weder zu einem neueren Versionsstand noch zum
 * Vollpaket statt zum Update-Paket; ein älteres Paket mit seiner echten Signatur scheitert an der Versionsprüfung des
 * Updaters (kein Downgrade).
 *
 * Die Signaturen stehen im Update-Manifest (`signatures`: Liste aus `key_id`, `signature`), zusätzlich veröffentlicht
 * das Release-Werkzeug `sign-update.php` sie als `<paket>.zip.sig` neben dem Paket. Das Werkzeug liegt seit 4.3.4 nur
 * noch in der Git-Historie (`git show 47c15ed05^:RELEASE/tools/sign-update.php`), Ablauf in DOC/core/SECURITY.md §8a.
 * Die Vertrauensanker liegen getrennt davon im Code (UpdateTrustAnchors).
 *
 * Modus (`CMS_UPDATE_SIGNATURE_MODE` in `config/app.php`):
 *   enforce       nur gültig signierte Pakete; Standard, sobald mindestens ein Anker eingetragen ist
 *   warn          prüfen, Fehler nur protokollieren (Übergang, Fehlersuche)
 *   off           nicht prüfen (Notfall; wird in der Vorabprüfung und im Audit-Log angezeigt)
 *   unconfigured  kein Anker eingetragen und kein Modus gesetzt: Verhalten wie 4.2.0 (nur SHA-256), mit Hinweis
 *
 * @package CMSv2\Core\Services\Security
 */

declare(strict_types=1);

namespace CMS\Services\Security;

if (!defined('ABSPATH')) {
    exit;
}

final class UpdateSignatureVerifier
{
    /** Schema-Kennung, erste Zeile der signierten Nachricht und Feld `scheme` der Signatur. */
    public const SCHEME = '365cms-update-signature-v1';
    /** Paketname des Core in der signierten Nachricht (entspricht `slug` im Core-Manifest). */
    public const CORE_PACKAGE = '365cms-core';
    public const TYPE_UPDATE = 'update';
    public const TYPE_FULL = 'full';

    public const MODE_CONSTANT = 'CMS_UPDATE_SIGNATURE_MODE';
    public const MODE_ENFORCE = 'enforce';
    public const MODE_WARN = 'warn';
    public const MODE_OFF = 'off';
    public const MODE_UNCONFIGURED = 'unconfigured';

    /** Höchstens so viele Signaturen je Manifest (Rotation: alter und neuer Schlüssel). */
    public const MAX_SIGNATURES = 4;

    public const STATUS_VALID = 'valid';
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_MISSING = 'missing';
    public const STATUS_NO_ANCHOR = 'no_anchor';
    public const STATUS_UNAVAILABLE = 'unavailable';
    public const STATUS_INVALID_INPUT = 'invalid_input';
    public const STATUS_MALFORMED = 'malformed';
    public const STATUS_UNKNOWN_KEY = 'unknown_key';
    public const STATUS_NOT_YET_VALID = 'not_yet_valid';
    public const STATUS_EXPIRED = 'expired_key';
    public const STATUS_REVOKED = 'revoked_key';
    public const STATUS_BAD_SIGNATURE = 'bad_signature';

    /** Rangfolge bei mehreren fehlgeschlagenen Signaturen: der aussagekräftigste Grund wird gemeldet. */
    private const FAILURE_RANK = [
        self::STATUS_MALFORMED => 1,
        self::STATUS_UNKNOWN_KEY => 2,
        self::STATUS_NOT_YET_VALID => 3,
        self::STATUS_EXPIRED => 4,
        self::STATUS_REVOKED => 5,
        self::STATUS_BAD_SIGNATURE => 6,
    ];

    private const MESSAGES = [
        self::STATUS_VALID => 'Signatur gültig.',
        self::STATUS_SKIPPED => 'Signaturprüfung ist abgeschaltet (CMS_UPDATE_SIGNATURE_MODE = off).',
        self::STATUS_MISSING => 'Das Update-Manifest enthält keine Paketsignatur.',
        self::STATUS_NO_ANCHOR => 'Kein gültiger Vertrauensanker (öffentlicher Release-Schlüssel) hinterlegt.',
        self::STATUS_UNAVAILABLE => 'Die PHP-Erweiterung sodium fehlt; Paketsignaturen können nicht geprüft werden.',
        self::STATUS_INVALID_INPUT => 'Paketname, Pakettyp, Version oder Prüfsumme haben ein ungültiges Format.',
        self::STATUS_MALFORMED => 'Die Paketsignatur hat ein ungültiges Format.',
        self::STATUS_UNKNOWN_KEY => 'Die Paketsignatur stammt von einem unbekannten Schlüssel.',
        self::STATUS_NOT_YET_VALID => 'Der Signaturschlüssel ist noch nicht gültig.',
        self::STATUS_EXPIRED => 'Der Signaturschlüssel ist abgelaufen.',
        self::STATUS_REVOKED => 'Der Signaturschlüssel wurde widerrufen.',
        self::STATUS_BAD_SIGNATURE => 'Die Paketsignatur passt nicht zu Paket, Version und Prüfsumme.',
    ];

    /** @var list<array{key_id: string, public_key: string, valid_from: ?int, valid_until: ?int, revoked: bool, source: string, problem: string}> */
    private array $anchors;
    private string $mode;
    private string $configuredMode;
    private bool $sodiumAvailable;

    /**
     * @param list<array{key_id: string, public_key: string, valid_from: ?int, valid_until: ?int, revoked: bool, source: string, problem: string}> $anchors normalisierte Anker (UpdateTrustAnchors::merge())
     */
    public function __construct(array $anchors, mixed $configuredMode = null, ?bool $sodiumAvailable = null)
    {
        $this->anchors = array_values($anchors);
        $this->configuredMode = is_string($configuredMode) ? strtolower(trim($configuredMode)) : '';
        $this->mode = self::resolveMode($configuredMode, $this->anchors !== []);
        $this->sodiumAvailable = $sodiumAvailable ?? function_exists('sodium_crypto_sign_verify_detached');
    }

    /** Prüfer mit den Ankern aus Code und `config/app.php` und dem konfigurierten Modus. */
    public static function fromEnvironment(): self
    {
        return new self(
            UpdateTrustAnchors::load(),
            defined(self::MODE_CONSTANT) ? constant(self::MODE_CONSTANT) : null
        );
    }

    /**
     * Wirksamer Modus. Ohne (gültige) Angabe gilt `enforce`, sobald irgendein Anker eingetragen ist – auch wenn er
     * abgelaufen, widerrufen oder fehlerhaft ist (fail-closed: ein abgelaufener Schlüssel schaltet die Prüfung nicht ab).
     */
    public static function resolveMode(mixed $configured, bool $anchorsConfigured): string
    {
        $configured = is_string($configured) ? strtolower(trim($configured)) : '';

        return match ($configured) {
            self::MODE_ENFORCE, self::MODE_WARN, self::MODE_OFF => $configured,
            default => $anchorsConfigured ? self::MODE_ENFORCE : self::MODE_UNCONFIGURED,
        };
    }

    /**
     * Die signierte Nachricht. Jede Zeile `feld:wert`, Zeilenende LF, auch nach der letzten Zeile.
     *
     * @throws \InvalidArgumentException bei ungültigem Paketnamen, Typ, Versionsstring oder Hash
     */
    public static function canonicalMessage(string $package, string $type, string $version, string $sha256): string
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $package) !== 1) {
            throw new \InvalidArgumentException('Ungültiger Paketname.');
        }
        if (!in_array($type, [self::TYPE_UPDATE, self::TYPE_FULL], true)) {
            throw new \InvalidArgumentException('Ungültiger Pakettyp.');
        }
        if (preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]{1,32})?$/', $version) !== 1) {
            throw new \InvalidArgumentException('Ungültige Version.');
        }
        if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
            throw new \InvalidArgumentException('Ungültige SHA-256-Prüfsumme.');
        }

        return self::SCHEME . "\n"
            . 'package:' . $package . "\n"
            . 'type:' . $type . "\n"
            . 'version:' . $version . "\n"
            . 'sha256:' . $sha256 . "\n";
    }

    /**
     * Signaturen aus einem Manifest (`signatures` als Liste oder einzelnes `signature`-Objekt) in einer cache- und
     * JSON-tauglichen Form; unbrauchbare Einträge bleiben als `malformed` erkennbar.
     *
     * @param array<string, mixed> $manifest
     * @return list<array{scheme: string, key_id: string, signature: string}>
     */
    public static function extractSignatures(array $manifest): array
    {
        $entries = [];
        if (is_array($manifest['signatures'] ?? null)) {
            $entries = array_is_list($manifest['signatures']) ? $manifest['signatures'] : [$manifest['signatures']];
        } elseif (is_array($manifest['signature'] ?? null)) {
            $entries = [$manifest['signature']];
        }

        $signatures = [];
        foreach (array_slice($entries, 0, self::MAX_SIGNATURES) as $entry) {
            if (!is_array($entry)) {
                $signatures[] = ['scheme' => '', 'key_id' => '', 'signature' => ''];
                continue;
            }
            $signatures[] = [
                'scheme' => substr(trim((string) ($entry['scheme'] ?? self::SCHEME)), 0, 64),
                'key_id' => substr(strtolower(trim((string) ($entry['key_id'] ?? ''))), 0, 64),
                'signature' => substr(trim((string) ($entry['signature'] ?? '')), 0, 128),
            ];
        }

        return $signatures;
    }

    public function mode(): string
    {
        return $this->mode;
    }

    /**
     * Prüft die Signaturen gegen Paket, Typ, Version und SHA-256.
     *
     * @param list<array{scheme?: string, key_id?: string, signature?: string}> $signatures
     * @return array{status: string, key_id: string, message: string}
     */
    public function verify(string $package, string $type, string $version, string $sha256, array $signatures, ?int $now = null): array
    {
        $now ??= time();
        try {
            $message = self::canonicalMessage($package, $type, $version, strtolower($sha256));
        } catch (\InvalidArgumentException) {
            return $this->result(self::STATUS_INVALID_INPUT);
        }

        if (!$this->sodiumAvailable) {
            return $this->result(self::STATUS_UNAVAILABLE);
        }

        $usable = array_filter($this->anchors, static fn (array $anchor): bool => $anchor['problem'] === '');
        if ($usable === []) {
            return $this->result(self::STATUS_NO_ANCHOR);
        }

        if ($signatures === []) {
            return $this->result(self::STATUS_MISSING);
        }

        $byKeyId = [];
        foreach ($usable as $anchor) {
            $byKeyId[$anchor['key_id']] = $anchor;
        }

        $failure = '';
        $failureKeyId = '';
        foreach (array_slice($signatures, 0, self::MAX_SIGNATURES) as $signature) {
            $keyId = (string) ($signature['key_id'] ?? '');
            $status = $this->checkOne($message, $signature, $byKeyId[$keyId] ?? null, $now);
            if ($status === self::STATUS_VALID) {
                return $this->result(self::STATUS_VALID, $keyId);
            }
            if ($failure === '' || self::FAILURE_RANK[$status] > self::FAILURE_RANK[$failure]) {
                $failure = $status;
                $failureKeyId = $keyId;
            }
        }

        return $this->result($failure, $failureKeyId);
    }

    /**
     * Entscheidung nach Modus.
     *
     * @param list<array{scheme?: string, key_id?: string, signature?: string}> $signatures
     * @return array{accepted: bool, verified: bool, mode: string, status: string, key_id: string, message: string}
     */
    public function evaluate(string $package, string $type, string $version, string $sha256, array $signatures, ?int $now = null): array
    {
        if ($this->mode === self::MODE_OFF) {
            return ['accepted' => true, 'verified' => false, 'mode' => $this->mode] + $this->result(self::STATUS_SKIPPED);
        }

        $result = $this->verify($package, $type, $version, $sha256, $signatures, $now);
        $verified = $result['status'] === self::STATUS_VALID;

        return [
            'accepted' => $verified || $this->mode !== self::MODE_ENFORCE,
            'verified' => $verified,
            'mode' => $this->mode,
        ] + $result;
    }

    /**
     * Zustand für Vorabprüfung und Diagnose (ohne Schlüsselmaterial).
     *
     * @return array{mode: string, configured_mode: string, configured_mode_valid: bool, sodium: bool, anchors_total: int, anchors_usable: int, keys: list<array{key_id: string, source: string, state: string}>}
     */
    public function describe(?int $now = null): array
    {
        $now ??= time();
        $keys = [];
        $usable = 0;
        foreach ($this->anchors as $anchor) {
            $state = $anchor['problem'] !== '' ? 'fehlerhaft: ' . $anchor['problem'] : match ($this->anchorState($anchor, $now)) {
                self::STATUS_REVOKED => 'widerrufen',
                self::STATUS_EXPIRED => 'abgelaufen',
                self::STATUS_NOT_YET_VALID => 'noch nicht gültig',
                default => 'gültig',
            };
            if ($state === 'gültig') {
                $usable++;
            }
            $keys[] = ['key_id' => $anchor['key_id'], 'source' => $anchor['source'], 'state' => $state];
        }

        return [
            'mode' => $this->mode,
            'configured_mode' => $this->configuredMode,
            'configured_mode_valid' => $this->configuredMode === '' || in_array($this->configuredMode, [self::MODE_ENFORCE, self::MODE_WARN, self::MODE_OFF], true),
            'sodium' => $this->sodiumAvailable,
            'anchors_total' => count($this->anchors),
            'anchors_usable' => $usable,
            'keys' => $keys,
        ];
    }

    public static function messageFor(string $status): string
    {
        return self::MESSAGES[$status] ?? 'Unbekannter Signaturstatus.';
    }

    /**
     * @param array{scheme?: string, key_id?: string, signature?: string} $signature
     * @param array{key_id: string, public_key: string, valid_from: ?int, valid_until: ?int, revoked: bool, source: string, problem: string}|null $anchor
     */
    private function checkOne(string $message, array $signature, ?array $anchor, int $now): string
    {
        $raw = base64_decode((string) ($signature['signature'] ?? ''), true);
        if ((string) ($signature['scheme'] ?? self::SCHEME) !== self::SCHEME || !is_string($raw) || strlen($raw) !== 64) {
            return self::STATUS_MALFORMED;
        }
        if ($anchor === null) {
            return self::STATUS_UNKNOWN_KEY;
        }

        $state = $this->anchorState($anchor, $now);
        if ($state !== self::STATUS_VALID) {
            return $state;
        }

        $publicKey = base64_decode($anchor['public_key'], true);
        if (!is_string($publicKey) || strlen($publicKey) !== 32) {
            return self::STATUS_UNKNOWN_KEY;
        }

        try {
            return sodium_crypto_sign_verify_detached($raw, $message, $publicKey) ? self::STATUS_VALID : self::STATUS_BAD_SIGNATURE;
        } catch (\SodiumException) {
            return self::STATUS_BAD_SIGNATURE;
        }
    }

    /** @param array{valid_from: ?int, valid_until: ?int, revoked: bool} $anchor */
    private function anchorState(array $anchor, int $now): string
    {
        return match (true) {
            $anchor['revoked'] => self::STATUS_REVOKED,
            $anchor['valid_from'] !== null && $now < $anchor['valid_from'] => self::STATUS_NOT_YET_VALID,
            $anchor['valid_until'] !== null && $now > $anchor['valid_until'] => self::STATUS_EXPIRED,
            default => self::STATUS_VALID,
        };
    }

    /** @return array{status: string, key_id: string, message: string} */
    private function result(string $status, string $keyId = ''): array
    {
        return ['status' => $status, 'key_id' => $keyId, 'message' => self::messageFor($status)];
    }
}
