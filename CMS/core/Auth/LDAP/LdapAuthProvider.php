<?php
/**
 * LdapAuthProvider – LDAP-Authentifizierung über LdapRecord
 *
 * Verbindet sich mit einem konfigurierten LDAP/Active-Directory-Server,
 * authentifiziert Benutzer und synchronisiert sie in die lokale CMS-Datenbank.
 *
 * Konfiguration über Konstanten in config/app.php:
 *   LDAP_HOST, LDAP_PORT, LDAP_BASE_DN, LDAP_USERNAME, LDAP_PASSWORD,
 *   LDAP_USE_SSL (ldaps), LDAP_USE_TLS (StartTLS), LDAP_FILTER, LDAP_DEFAULT_ROLE, optional LDAP_TIMEOUT (Sekunden),
 *   optional LDAP_LOCKOUT_THRESHOLD (0 = aus, höchstens 10) und LDAP_LOCKOUT_WINDOW (60 bis 7200 Sekunden),
 *   optional LDAP_UID_ATTRIBUTE (seit 4.3.3: Attribut der stabilen Verzeichniskennung; auto = objectGUID, sonst entryUUID;
 *   'none' = aus)
 *
 * Seit 4.3.3 sucht findDn() für `user:unlock --ldap` den DN eines Anmeldenamens.
 *
 * @package CMSv2\Core\Auth\LDAP
 */

declare(strict_types=1);

namespace CMS\Auth\LDAP;

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Database;
use CMS\Security;
use LdapRecord\Connection;
use LdapRecord\Auth\BindException;

final class LdapAuthProvider
{
    /** Sekunden für Verbindungsaufbau und jede synchrone LDAP-Operation (überschreibbar mit `LDAP_TIMEOUT`, 1 bis 60). */
    public const DEFAULT_TIMEOUT = 5;

    private static ?self $instance = null;

    /** Fehlschlag ohne gültige Zugangsdaten: Benutzer unbekannt oder Passwort falsch (zählt für die Anmeldesperre). */
    public const FAILURE_CREDENTIALS = 'credentials';
    /** Verzeichnis nicht erreichbar, Zeitlimit überschritten oder Dienstkonto abgewiesen (zählt nicht für die Sperre). */
    public const FAILURE_UNAVAILABLE = 'unavailable';
    /** LDAP ist nicht eingerichtet. */
    public const FAILURE_NOT_CONFIGURED = 'not_configured';
    /** Audit 4.3 REST-05: Im CMS vorübergehend gesperrt, kein Bind mit dem Passwort (zählt im IP-Limit, nicht in der Kette je Konto). */
    public const FAILURE_LOCKED = 'locked';

    /**
     * Audit 4.3 REST-05: Fehlversuche je Verzeichniskonto bis zur Sperre im CMS (`LDAP_LOCKOUT_THRESHOLD`, 0 = aus, höchstens
     * 10) und höchster Abstand der Fehlversuche einer Kette in Sekunden (`LDAP_LOCKOUT_WINDOW`, 60 bis 7200).
     */
    public const DEFAULT_LOCKOUT_THRESHOLD = 3;
    public const DEFAULT_LOCKOUT_WINDOW = 1800;

    /** Audit 4.3 REST-04: RDN ohne Verzeichniseintrag für den Ausgleichs-Bind bei unbekanntem Namen (Ergebnis wird nie ausgewertet). */
    public const TIMING_DUMMY_RDN = 'cn=365cms-timing-dummy';

    /**
     * Audit 4.3 REST-03b: stabile Verzeichniskennung eines lokalen Kontos in `user_meta` (`<attribut>:<wert>`, etwa
     * `entryuuid:…` oder `objectguid:…`). Sie bleibt bei Umbenennen und Verschieben des Eintrags gleich, ein neu angelegter
     * Eintrag unter demselben DN erhält eine neue.
     */
    public const GUID_META_KEY = 'ldap_guid';

    /** Audit 4.3 REST-03b: Kennungsattribute bei `LDAP_UID_ATTRIBUTE` auto (Active Directory, sonst OpenLDAP und andere). */
    public const UID_ATTRIBUTE_AUTO = ['objectguid', 'entryuuid'];

    /** @var list<string>|null Audit 4.3 REST-03b: ausgewertetes `LDAP_UID_ATTRIBUTE` (je Anfrage einmal, Warnung nur einmal) */
    private static ?array $uidAttributes = null;

    private ?Connection $connection = null;

    /** Grund des letzten Fehlschlags von authenticate(), leer nach Erfolg. */
    private string $lastFailure = '';

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct() {}

    // ── Öffentliche API ──────────────────────────────────────────────────────

    /** Audit 4.3 REST-05: Schwelle der Sperre je Verzeichniskonto, 0 = aus. */
    public static function lockoutThreshold(): int
    {
        return defined('LDAP_LOCKOUT_THRESHOLD') ? max(0, min(10, (int) LDAP_LOCKOUT_THRESHOLD)) : self::DEFAULT_LOCKOUT_THRESHOLD;
    }

    /** Audit 4.3 REST-05: höchster Abstand zweier Fehlversuche einer Kette und Dauer der Sperre nach dem letzten (Sekunden). */
    public static function lockoutWindow(): int
    {
        return defined('LDAP_LOCKOUT_WINDOW') ? max(60, min(7200, (int) LDAP_LOCKOUT_WINDOW)) : self::DEFAULT_LOCKOUT_WINDOW;
    }

    /**
     * Audit 4.3 REST-03b: Attribute der stabilen Verzeichniskennung in Prüfreihenfolge (kleingeschrieben), leer = Zuordnung
     * über die Kennung aus. `LDAP_UID_ATTRIBUTE` nicht gesetzt, leer oder `auto`: objectGUID, sonst entryUUID; `none`, `off`
     * oder false: aus (Verhalten von 4.3.2, nur DN und E-Mail-Adresse); sonst ein Attributname nach RFC 4512 (etwa
     * `nsUniqueId`). Ein ungültiger Name gilt als auto (Warnung im Kanal ldap).
     *
     * @return list<string>
     */
    public static function uidAttributes(): array
    {
        if (self::$uidAttributes !== null) {
            return self::$uidAttributes;
        }
        $configured = defined('LDAP_UID_ATTRIBUTE') ? LDAP_UID_ATTRIBUTE : 'auto';
        if ($configured === false) {
            return self::$uidAttributes = [];
        }
        $value = strtolower(trim(is_scalar($configured) ? (string) $configured : ''));
        if ($value === '' || $value === 'auto') {
            return self::$uidAttributes = self::UID_ATTRIBUTE_AUTO;
        }
        if ($value === 'none' || $value === 'off') {
            return self::$uidAttributes = [];
        }
        if (preg_match('/^[a-z][a-z0-9-]{0,63}$/', $value) === 1) {
            return self::$uidAttributes = [$value];
        }
        \CMS\Logger::instance()->withChannel('ldap')->warning('LDAP_UID_ATTRIBUTE invalid, using auto.');

        return self::$uidAttributes = self::UID_ATTRIBUTE_AUTO;
    }

    /**
     * Audit 4.3 REST-03b: stabile Kennung eines Verzeichniseintrags als `<attribut>:<wert>` (erstes nicht leeres Attribut aus
     * {@see uidAttributes()}), leer ohne Kennung. Das Attribut im Präfix hält objectGUID und entryUUID auseinander.
     */
    public static function directoryId(array $entry): string
    {
        foreach (self::uidAttributes() as $attribute) {
            $value = $entry[$attribute] ?? null;
            if (is_array($value)) {
                $value = $value[0] ?? null;
            }
            if (!is_string($value) || $value === '') {
                continue;
            }
            $normalized = self::normalizeDirectoryId($attribute, $value);
            if ($normalized !== '') {
                return $attribute . ':' . $normalized;
            }
        }

        return '';
    }

    /**
     * Audit 4.3 REST-03b: Kennungswert vergleichbar machen. objectGUID (binär, 16 Byte) in der Schreibweise des Active
     * Directory, Text kleingeschrieben, andere Binärwerte als `hex:…`; leer bei unbrauchbarem oder überlangem Wert.
     */
    public static function normalizeDirectoryId(string $attribute, string $raw): string
    {
        try {
            if ($attribute === 'objectguid') {
                if (strlen($raw) === 16) {
                    $value = strtolower((string) new \LdapRecord\Models\Attributes\Guid($raw));
                } elseif (\LdapRecord\Models\Attributes\Guid::isValid(trim($raw))) {
                    $value = strtolower(trim($raw));
                } else {
                    return '';
                }
            } else {
                $text = trim($raw);
                if ($text !== '' && mb_check_encoding($text, 'UTF-8') && preg_match('/[\x00-\x1F\x7F]/', $text) !== 1) {
                    $value = strtolower($text);
                } else {
                    $value = $raw !== '' ? 'hex:' . bin2hex($raw) : '';
                }
            }
        } catch (\Throwable) {
            return '';
        }

        return strlen($value) <= 255 ? $value : '';
    }

    /**
     * Benutzer gegen LDAP authentifizieren.
     *
     * Audit 4.3 REST-05: `$beforeBind` erhält nach der Suche den DN (leer bei unbekanntem Namen) und entscheidet, ob mit dem
     * Passwort gebunden wird. Liefert er nicht true, endet der Versuch mit {@see FAILURE_LOCKED}, ohne weiteren Bind.
     *
     * @param (\Closure(string): bool)|null $beforeBind
     * @return array|null  LDAP-Benutzerdaten bei Erfolg, null bei Fehlschlag
     */
    public function authenticate(string $username, string $password, ?\Closure $beforeBind = null): ?array
    {
        $this->lastFailure = '';
        if (!$this->isConfigured()) {
            $this->lastFailure = self::FAILURE_NOT_CONFIGURED;
            return null;
        }

        // 4.3.0 (W4.5): Leere Eingaben gar nicht erst an den Server schicken. Ein leeres Passwort wäre bei vielen
        // Servern ein „unauthenticated bind“, der ohne Prüfung gelingt (LdapRecord lehnt es ebenfalls ab).
        if (trim($username) === '' || $password === '') {
            $this->lastFailure = self::FAILURE_CREDENTIALS;
            return null;
        }

        try {
            $conn = $this->getConnection();

            // Service-Account binden, um den User zu suchen. Scheitert das (Server weg, Zeitlimit, Dienstkonto
            // abgewiesen), liegt es nicht an den Zugangsdaten der Person: eigener Grund, zählt nicht für die Sperre.
            try {
                $conn->connect();
            } catch (\Throwable $e) {
                $this->lastFailure = self::FAILURE_UNAVAILABLE;
                \CMS\Logger::instance()->withChannel('ldap')->warning('LDAP server unavailable or service bind rejected.', [
                    'exception' => $e,
                ]);
                return null;
            }

            $user = $this->findLdapUser($conn, $username);
            // DN des gefundenen Users zum Bind verwenden
            $dn = is_array($user) && is_string($user['dn'] ?? null) ? $user['dn'] : '';

            // Audit 4.3 REST-05: Sperre je Verzeichniskonto genau einmal und vor dem Ausgleichs-Bind prüfen. Gesperrt kostet
            // damit für bekannte und unbekannte Namen gleich viel (Dienstkonto-Bind und Suche) und bindet nicht mehr.
            if ($beforeBind !== null && $beforeBind($dn) !== true) {
                $this->lastFailure = self::FAILURE_LOCKED;
                return null;
            }

            if ($dn === '') {
                // Audit 4.3 REST-04: gleiche Bind-Folge wie bei falschem Passwort, damit bekannte Verzeichnisnamen nicht an der
                // Antwortzeit erkennbar sind.
                $this->bindTimingDummy($conn, $password);
                $this->lastFailure = self::FAILURE_CREDENTIALS;
                return null;
            }

            // attempt() bindet danach wieder als Dienstkonto; bricht der Server dabei weg, wirft das (→ unavailable).
            if (!$conn->auth()->attempt($dn, $password)) {
                $this->lastFailure = self::FAILURE_CREDENTIALS;
                return null;
            }

            return $user;
        } catch (BindException $e) {
            $this->lastFailure = self::FAILURE_UNAVAILABLE;
            \CMS\Logger::instance()->withChannel('ldap')->warning('LDAP bind failed for user.', [
                'username' => $username,
                'exception' => $e,
            ]);
            return null;
        } catch (\Throwable $e) {
            $this->lastFailure = self::FAILURE_UNAVAILABLE;
            \CMS\Logger::instance()->withChannel('ldap')->warning('LDAP authentication failed unexpectedly.', [
                'username' => $username,
                'exception' => $e,
            ]);
            return null;
        }
    }

    /**
     * Passwort eines zugeordneten Kontos prüfen, ohne Abgleich des lokalen Kontos (Passwortabfragen, 4.4.6). Gesucht wird über den
     * gespeicherten DN, bei verschobenem oder ersetztem Eintrag über die Verzeichniskennung; der lokale Benutzername kann
     * abweichen. Ein neuer Eintrag unter dem alten DN gehört nicht zu diesem Konto. Grund des Fehlschlags: {@see lastFailure()}.
     *
     * @param (\Closure(string): bool)|null $beforeBind wie bei {@see authenticate()}
     */
    public function verifyLinkedPassword(string $dn, string $guid, string $password, ?\Closure $beforeBind = null): bool
    {
        $this->lastFailure = '';
        if (!$this->isConfigured()) {
            $this->lastFailure = self::FAILURE_NOT_CONFIGURED;

            return false;
        }
        if ($password === '') {
            $this->lastFailure = self::FAILURE_CREDENTIALS;

            return false;
        }

        try {
            $conn = $this->getConnection();
            $conn->connect();
            $entryDn = $this->findLinkedDn($conn, $dn, $guid);
            if ($entryDn === '') {
                $this->lastFailure = self::FAILURE_CREDENTIALS;
            } elseif ($beforeBind !== null && $beforeBind($entryDn) !== true) {
                $this->lastFailure = self::FAILURE_LOCKED;
            } elseif (!$conn->auth()->attempt($entryDn, $password)) {
                $this->lastFailure = self::FAILURE_CREDENTIALS;
            }
        } catch (\Throwable $e) {
            $this->lastFailure = self::FAILURE_UNAVAILABLE;
            \CMS\Logger::instance()->withChannel('ldap')->warning('LDAP password confirmation failed unexpectedly.', ['exception' => $e]);
        }

        return $this->lastFailure === '';
    }

    /** DN des Eintrags, der zu gespeichertem DN und Verzeichniskennung gehört; leer, wenn es ihn nicht (mehr) gibt. */
    private function findLinkedDn(Connection $conn, string $dn, string $guid): string
    {
        $columns = array_merge(['dn'], self::uidAttributes());
        $entry = $dn !== '' ? $conn->query()->find($dn, $columns) : null;
        $useGuid = $guid !== '' && self::uidAttributes() !== [];
        $entryId = is_array($entry) ? self::directoryId($entry) : '';
        // Wie bei der Anmeldung zählt der DN, wenn der Eintrag keine Kennung liefert oder sie aus einem anderen Attribut stammt.
        if (is_array($entry) && (!$useGuid || $entryId === '' || $entryId === $guid || strstr($entryId, ':', true) !== strstr($guid, ':', true))) {
            return (string) ($entry['dn'] ?? $dn);
        }
        [$attribute, $value] = explode(':', $guid, 2) + [1 => ''];
        if (!$useGuid || $value === '' || !in_array($attribute, self::uidAttributes(), true)) {
            return '';
        }
        $filterValue = match (true) {
            $attribute === 'objectguid' => (new \LdapRecord\Models\Attributes\Guid($value))->getEncodedHex(),
            str_starts_with($value, 'hex:') => (string) preg_replace('/([0-9a-f]{2})/', '\\\\$1', substr($value, 4)),
            default => $this->escapeLdapFilter($value),
        };
        $found = $conn->query()->rawFilter('(' . $attribute . '=' . $filterValue . ')')->in(LDAP_BASE_DN)->select($columns)->limit(1)->get();
        $entry = is_array($found) ? ($found[0] ?? null) : null;

        return is_array($entry) && self::directoryId($entry) === $guid ? (string) ($entry['dn'] ?? '') : '';
    }

    /**
     * Audit 4.3 REST-05 (4.3.3): DN zu einem Anmeldenamen über Dienstkonto und Suchfilter wie bei der Anmeldung (für
     * `user:unlock --ldap`). Der DN ist derselbe Text, mit dem authenticate() die Sperre je Verzeichniskonto bildet.
     *
     * @return string|null DN, '' ohne Eintrag, null wenn LDAP nicht eingerichtet oder das Verzeichnis nicht erreichbar ist
     *                     (auch ohne PHP-Erweiterung ldap)
     */
    public function findDn(string $username): ?string
    {
        if (!$this->isConfigured() || trim($username) === '') {
            return null;
        }
        try {
            $conn = $this->getConnection();
            $conn->connect();
            $user = $this->findLdapUser($conn, $username);
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('ldap')->warning('LDAP lookup for unlock failed.', ['exception' => $e]);

            return null;
        }

        return is_array($user) && is_string($user['dn'] ?? null) ? $user['dn'] : '';
    }

    /** Grund des letzten Fehlschlags von authenticate(): eine der Konstanten FAILURE_*, leer nach Erfolg. */
    public function lastFailure(): string
    {
        return $this->lastFailure;
    }

    /**
     * Audit 4.3 REST-04: Bind mit einem DN ohne Eintrag und danach wieder als Dienstkonto, wie attempt() bei einem bekannten
     * Namen. Das Ergebnis zählt nicht. Ein abgewiesener Bind endet in attempt() mit false; wirft das erneute Binden als
     * Dienstkonto, gilt wie bei einem bekannten Namen „nicht erreichbar“.
     */
    private function bindTimingDummy(Connection $conn, string $password): void
    {
        $conn->auth()->attempt(self::TIMING_DUMMY_RDN . ',' . LDAP_BASE_DN, $password);
    }

    /**
     * LDAP-Benutzer in der lokalen CMS-Datenbank anlegen oder aktualisieren.
     *
     * @param array $ldapUser  Ergebnis von authenticate() / findLdapUser()
     * @return int|null        user-ID bei Erfolg, null bei Fehler
     */
    public function syncLocalUser(array $ldapUser): ?int
    {
        $result = $this->syncLocalUserDetailed($ldapUser);

        return $result['success'] ? $result['user_id'] : null;
    }

    /**
     * LDAP-Benutzer in der lokalen CMS-Datenbank anlegen oder aktualisieren.
     * Liefert zusätzliche Statusinformationen für Admin-Sync-Läufe.
     *
     * @param array $ldapUser
     * @return array{success: bool, action: string, user_id: int|null, message: string}
     */
    public function syncLocalUserDetailed(array $ldapUser): array
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();

        $email    = $this->extractAttribute($ldapUser, 'mail');
        $name     = $this->extractAttribute($ldapUser, 'cn')
                    ?: $this->extractAttribute($ldapUser, 'displayname');
        $username = $this->extractAttribute($ldapUser, 'samaccountname')
                    ?: $this->extractAttribute($ldapUser, 'uid')
                    ?: $email;

        if ($email === '' || $username === '') {
            \CMS\Logger::instance()->withChannel('ldap')->warning('LDAP user sync skipped because required identity fields are missing.', [
                'has_email' => $email !== '',
                'has_username' => $username !== '',
                'ldap_dn' => (string) ($ldapUser['dn'] ?? ''),
            ]);
            return [
                'success' => false,
                'action' => 'skipped',
                'user_id' => null,
                'message' => 'LDAP-Eintrag ohne E-Mail oder Benutzername übersprungen.',
            ];
        }

        // Bestehenden Benutzer suchen. Audit 4.3 REST-03b: zuerst über die stabile Verzeichniskennung, dann über den DN, dann
        // über die E-Mail-Adresse.
        $dn = (string)($ldapUser['dn'] ?? '');
        $guid = self::directoryId($ldapUser);
        $existing = $this->findExistingUser($email, $dn, $guid);
        $existingUserId = $existing['id'] ?? null;

        // Über die E-Mail-Adresse nur unprivilegierte Konten ohne andere Verzeichniszuordnung übernehmen
        // (wie die automatische Verknüpfung bei Entra-SSO). Sonst bestimmte ein Verzeichniseintrag mit der
        // Adresse eines lokalen Admins, wessen Konto er übernimmt. Audit 4.3 REST-01: zudem nur aktive Konten mit
        // bestätigter Adresse und ohne MFA-Zwang – sonst übernähme ein Mitarbeiter bei der ersten LDAP-Anmeldung ein
        // Konto, das ein Dritter vorher mit seiner Adresse registriert hat (und dessen Passwort weiter gälte).
        if ($existing !== null && $existing['via'] === 'email'
            && !self::mayAdoptByEmail($existing['role'], $existing['ldap_dn'], $existing['status'], self::emailVerified($existing['id']), self::mfaEnforcedRoles())) {
            \CMS\Logger::instance()->withChannel('ldap')->warning('LDAP user sync skipped: e-mail matches a local account that may not be adopted.', [
                'user_id' => $existing['id'],
                'ldap_dn' => (string) ($ldapUser['dn'] ?? ''),
            ]);
            return [
                'success' => false,
                'action' => 'skipped',
                'user_id' => null,
                'message' => 'LDAP-Eintrag übersprungen: Die E-Mail-Adresse gehört zu einem lokalen Konto, das nicht automatisch zugeordnet wird (erweiterte Rechte, andere Verzeichniszuordnung, inaktiv oder Adresse nicht bestätigt).',
            ];
        }

        if ($existingUserId !== null) {
            if ($existing['via'] === 'email') {
                // Erste Zuordnung eines lokalen Kontos: Ab jetzt meldet das Verzeichnis an. Das lokale Passwort wird durch
                // ein zufälliges ersetzt; über den Passwort-Fingerprint enden damit auch bestehende Sitzungen des Kontos.
                $db->execute(
                    "UPDATE {$prefix}users SET password = ?, updated_at = NOW() WHERE id = ?",
                    [Security::instance()->hashPassword(bin2hex(random_bytes(32))), $existingUserId]
                );
            }
            // Nur Name aktualisieren
            $db->execute(
                "UPDATE {$prefix}users SET display_name = ?, updated_at = NOW() WHERE id = ?",
                [$name, $existingUserId]
            );
            if ($existing['via'] === 'guid' && strcasecmp($existing['ldap_dn'], $dn) !== 0) {
                // Audit 4.3 REST-03b: Eintrag verschoben oder umbenannt; das Konto folgt ihm.
                \CMS\Logger::instance()->withChannel('ldap')->info('LDAP DN changed for linked account.', [
                    'user_id' => $existingUserId,
                    'old_dn' => $existing['ldap_dn'],
                    'new_dn' => $dn,
                ]);
            }
            $this->setUserMeta($existingUserId, 'ldap_dn', $dn);
            $this->setUserMeta($existingUserId, 'ldap_synced', '1');
            if ($guid !== '' && $existing['ldap_guid'] !== $guid) {
                $this->setUserMeta($existingUserId, self::GUID_META_KEY, $guid);
            }
            $this->releaseDnFromOtherObjects($existingUserId, $dn, $guid);

            return [
                'success' => true,
                'action' => 'updated',
                'user_id' => $existingUserId,
                'message' => 'Bestehender LDAP-Benutzer aktualisiert.',
            ];
        }

        // Audit 4.3 REST-03: Die Spalte email fasst 100 Zeichen. Ohne Strict-Modus kürzte die Datenbank die Adresse still.
        if (mb_strlen($email, 'UTF-8') > 100) {
            \CMS\Logger::instance()->withChannel('ldap')->warning('LDAP user sync failed: e-mail address too long for a local account.', [
                'ldap_dn' => (string) ($ldapUser['dn'] ?? ''),
            ]);
            return [
                'success' => false,
                'action' => 'error',
                'user_id' => null,
                'message' => 'Die E-Mail-Adresse des LDAP-Eintrags ist zu lang für ein lokales Konto.',
            ];
        }

        // Audit 4.3 REST-03: Ein lokales Konto mit demselben Namen wird nicht übernommen (das wäre eine Kontoübernahme); das
        // neue Konto erhält einen freien Namen mit Zusatz.
        $localUsername = $this->uniqueLocalUsername($username);
        if ($localUsername === '') {
            \CMS\Logger::instance()->withChannel('ldap')->warning('LDAP user sync failed: no free local username.', [
                'ldap_dn' => (string) ($ldapUser['dn'] ?? ''),
            ]);
            return [
                'success' => false,
                'action' => 'error',
                'user_id' => null,
                'message' => 'Für den LDAP-Eintrag ließ sich kein freier lokaler Benutzername bilden.',
            ];
        }
        if ($localUsername !== $username) {
            \CMS\Logger::instance()->withChannel('ldap')->info('LDAP user created with alternative username because the directory name is taken locally or too long.', [
                'ldap_dn' => (string) ($ldapUser['dn'] ?? ''),
                'username' => $localUsername,
            ]);
        }

        // Neuen Benutzer anlegen – Zufallspasswort (LDAP übernimmt Auth)
        $randomPassword = Security::instance()->hashPassword(bin2hex(random_bytes(32)));
        $defaultRole = defined('LDAP_DEFAULT_ROLE') ? LDAP_DEFAULT_ROLE : 'member';

        // Audit 4.3 REST-03: Integritätsfehler (Wettlauf um Name oder Adresse, zu langer Anzeigename) enden als Fehler statt
        // als HTTP 500; die Anmeldung meldet dann „nicht zugeordnet“ mit Audit-Grund sync.
        try {
            $db->execute(
                "INSERT INTO {$prefix}users (username, email, display_name, password, role, status, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, 'active', NOW(), NOW())",
                [$localUsername, $email, $name, $randomPassword, $defaultRole]
            );
            $userId = (int)$db->getPdo()->lastInsertId();
        } catch (\PDOException $e) {
            \CMS\Logger::instance()->withChannel('ldap')->warning('LDAP user sync failed: local account could not be created.', [
                'ldap_dn' => (string) ($ldapUser['dn'] ?? ''),
                'exception' => $e,
            ]);
            $userId = 0;
        }
        if ($userId === 0) {
            return [
                'success' => false,
                'action' => 'error',
                'user_id' => null,
                'message' => 'Lokaler Benutzer konnte nicht angelegt werden.',
            ];
        }

        $this->setUserMeta($userId, 'ldap_dn', $dn);
        $this->setUserMeta($userId, 'ldap_synced', '1');
        if ($guid !== '') {
            $this->setUserMeta($userId, self::GUID_META_KEY, $guid);
        }
        $this->releaseDnFromOtherObjects($userId, $dn, $guid);

        return [
            'success' => true,
            'action' => 'created',
            'user_id' => $userId,
            'message' => 'LDAP-Benutzer lokal angelegt.',
        ];
    }

    /**
     * Initiale LDAP-Synchronisierung aus dem Admin.
     *
     * @return array{success: bool, message: string, created: int, updated: int, skipped: int, errors: int, processed: int}
     */
    public function syncDirectoryUsers(int $limit = 250): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'message' => 'LDAP ist nicht konfiguriert.',
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'errors' => 0,
                'processed' => 0,
            ];
        }

        if (!extension_loaded('ldap')) {
            return [
                'success' => false,
                'message' => 'PHP-LDAP-Extension ist nicht installiert.',
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'errors' => 0,
                'processed' => 0,
            ];
        }

        try {
            $conn = $this->getConnection();
            $conn->connect();
            $conn->auth()->bindAsConfiguredUser();

            $entries = $this->findDirectoryUsers($conn, max(1, min(1000, $limit)));

            ['created' => $created, 'updated' => $updated, 'skipped' => $skipped, 'errors' => $errors] = $this->syncDirectoryEntries($entries);

            $processed = count($entries);
            $message = sprintf(
                'LDAP-Sync abgeschlossen: %d verarbeitet, %d neu, %d aktualisiert, %d übersprungen, %d Fehler.',
                $processed,
                $created,
                $updated,
                $skipped,
                $errors
            );

            return [
                'success' => true,
                'message' => $message,
                'created' => $created,
                'updated' => $updated,
                'skipped' => $skipped,
                'errors' => $errors,
                'processed' => $processed,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'LDAP-Sync fehlgeschlagen: ' . $e->getMessage(),
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'errors' => 1,
                'processed' => 0,
            ];
        }
    }

    /**
     * Einträge der Erstsynchronisierung einzeln abgleichen und zählen. Audit 4.3 REST-03: Ein fehlerhafter Eintrag zählt als
     * Fehler und bricht den Lauf nicht ab; die Zähler bleiben stimmig, und Datenbankmeldungen erscheinen nicht im Admin.
     *
     * @param array<int, array> $entries
     * @return array{created: int, updated: int, skipped: int, errors: int}
     */
    private function syncDirectoryEntries(array $entries): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = 0;

        foreach ($entries as $entry) {
            try {
                $result = $this->syncLocalUserDetailed($entry);
            } catch (\Throwable $e) {
                $errors++;
                \CMS\Logger::instance()->withChannel('ldap')->warning('LDAP directory sync entry failed.', [
                    'ldap_dn' => is_array($entry) ? (string) ($entry['dn'] ?? '') : '',
                    'exception' => $e,
                ]);
                continue;
            }
            switch ($result['action']) {
                case 'created':
                    $created++;
                    break;
                case 'updated':
                    $updated++;
                    break;
                case 'skipped':
                    $skipped++;
                    break;
                default:
                    if (!$result['success']) {
                        $errors++;
                    }
                    break;
            }
        }

        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * Verbindung zum LDAP-Server testen.
     *
     * @return array{success: bool, message: string}
     */
    public function testConnection(): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'LDAP ist nicht konfiguriert.'];
        }

        if (!extension_loaded('ldap')) {
            return ['success' => false, 'message' => 'PHP-LDAP-Extension ist nicht installiert.'];
        }

        try {
            $conn = $this->getConnection();
            $conn->connect();
            $conn->auth()->bindAsConfiguredUser();
            return ['success' => true, 'message' => 'Verbindung erfolgreich.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Prüft ob LDAP konfiguriert ist.
     */
    public function isConfigured(): bool
    {
        return defined('LDAP_HOST')
            && LDAP_HOST !== ''
            && defined('LDAP_BASE_DN')
            && LDAP_BASE_DN !== '';
    }

    /**
     * Audit 4.3 REST-03: lokaler Benutzername für ein neues Konto. Der Verzeichnisname bleibt, wenn er frei ist und in die Spalte
     * passt (60 Zeichen); sonst Kurzform mit Zufallszusatz wie bei SSO (`name-1a2b`). Leer, wenn kein freier Name gefunden wird.
     */
    private function uniqueLocalUsername(string $username): string
    {
        if (mb_strlen($username, 'UTF-8') <= 60 && !$this->usernameTaken($username)) {
            return $username;
        }

        $base = \CMS\Auth\SSO\IdentityLinker::usernameBase($username);
        for ($i = 0; $i < 6; $i++) {
            $candidate = $base . '-' . bin2hex(random_bytes(2));
            if (!$this->usernameTaken($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    /** Benutzername lokal vergeben? Die Kollation unterscheidet wie der UNIQUE-Schlüssel nicht nach Groß- und Kleinschreibung. */
    private function usernameTaken(string $username): bool
    {
        $db = Database::instance();

        return (int) $db->get_var("SELECT COUNT(*) FROM {$db->getPrefix()}users WHERE username = ?", [$username]) > 0;
    }

    // ── LDAP-Suche ───────────────────────────────────────────────────────────

    /**
     * Benutzer im LDAP-Verzeichnis suchen.
     */
    private function findLdapUser(Connection $conn, string $username): ?array
    {
        $filter = defined('LDAP_FILTER') && LDAP_FILTER !== ''
            ? str_replace('{username}', $this->escapeLdapFilter($username), LDAP_FILTER)
            : '(|(sAMAccountName=' . $this->escapeLdapFilter($username) . ')'
              . '(uid=' . $this->escapeLdapFilter($username) . ')'
              . '(mail=' . $this->escapeLdapFilter($username) . '))';

        $results = $conn->query()
            ->rawFilter($filter)
            ->in(LDAP_BASE_DN)
            // Audit 4.3 REST-03b: Kennungsattribute ausdrücklich anfordern (entryUUID ist operational und käme sonst nicht mit).
            ->select(array_merge(['cn', 'displayname', 'mail', 'samaccountname', 'uid', 'dn'], self::uidAttributes()))
            ->limit(1)
            ->get();

        if (empty($results)) {
            return null;
        }

        return $results[0] ?? null;
    }

    /**
     * Mehrere Benutzer für einen Erstsync laden.
     *
     * @return array<int, array>
     */
    private function findDirectoryUsers(Connection $conn, int $limit): array
    {
        $filter = $this->buildDirectorySyncFilter();

        $results = $conn->query()
            ->rawFilter($filter)
            ->in(LDAP_BASE_DN)
            // Audit 4.3 REST-03b: Kennungsattribute ausdrücklich anfordern (entryUUID ist operational und käme sonst nicht mit).
            ->select(array_merge(['cn', 'displayname', 'mail', 'samaccountname', 'uid', 'dn'], self::uidAttributes()))
            ->limit($limit)
            ->get();

        return is_array($results) ? $results : [];
    }

    // ── Connection-Management ────────────────────────────────────────────────

    private function getConnection(): Connection
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        $this->connection = new Connection(self::connectionConfig());

        return $this->connection;
    }

    /**
     * Konfiguration für LdapRecord\Connection aus den Konstanten `LDAP_*`.
     *
     * Audit 4.2.0 (AP-20, TMP-AP20-3): LdapRecord 3 kennt `use_tls` (ldaps://) und `use_starttls`; der bisherige
     * Schlüssel `use_ssl` ließ den Konstruktor mit „Option use_ssl does not exist“ scheitern, LDAP-Test und
     * Erstsynchronisierung brachen deshalb immer ab. `LDAP_USE_SSL` wählt ldaps, sonst `LDAP_USE_TLS` StartTLS.
     * `timeout` begrenzt den Verbindungsaufbau, `LDAP_OPT_TIMEOUT` jede synchrone Operation (StartTLS, Bind, Suche),
     * damit ein Server, der die Verbindung annimmt und nicht antwortet, den Admin-Request nicht unbegrenzt festhält.
     *
     * @return array<string, mixed>
     */
    public static function connectionConfig(): array
    {
        $ssl = defined('LDAP_USE_SSL') && (bool) LDAP_USE_SSL;
        $timeout = defined('LDAP_TIMEOUT') ? max(1, min(60, (int) LDAP_TIMEOUT)) : self::DEFAULT_TIMEOUT;
        $options = [];
        if (defined('LDAP_OPT_TIMEOUT')) {
            $options[LDAP_OPT_TIMEOUT] = $timeout;
        }

        return [
            'hosts'        => [LDAP_HOST],
            'port'         => defined('LDAP_PORT') ? (int) LDAP_PORT : ($ssl ? 636 : 389),
            'base_dn'      => LDAP_BASE_DN,
            'username'     => defined('LDAP_USERNAME') ? LDAP_USERNAME : '',
            'password'     => defined('LDAP_PASSWORD') ? LDAP_PASSWORD : '',
        ] + self::transportOptions($ssl, defined('LDAP_USE_TLS') ? (bool) LDAP_USE_TLS : true) + [
            'timeout'      => $timeout,
            'options'      => $options,
        ];
    }

    /**
     * Übersetzt die CMS-Schalter in die Optionen der gebündelten LdapRecord-Fassung (Audit AP-01, TMP-AP01-5; AP-20, TMP-AP20-3).
     *
     * LdapRecord kennt kein `use_ssl` mehr (die Verbindung scheiterte sonst mit „Option use_ssl does not exist“):
     * `use_tls` bedeutet dort ldaps://, `use_starttls` die Aufwertung einer ldap://-Verbindung.
     * `LDAP_USE_SSL` steht im CMS für ldaps://, `LDAP_USE_TLS` für StartTLS.
     *
     * @return array{use_tls: bool, use_starttls: bool}
     */
    public static function transportOptions(bool $useSsl, bool $useStartTls): array
    {
        return [
            'use_tls' => $useSsl,
            'use_starttls' => !$useSsl && $useStartTls,
        ];
    }

    // ── Hilfsmethoden ────────────────────────────────────────────────────────

    /**
     * Einzelnes Attribut aus einem LDAP-Eintrag extrahieren.
     * LDAP-Attribute sind oft Arrays: ['mail' => ['user@example.com', 'count' => 1]]
     */
    private function extractAttribute(array $entry, string $key): string
    {
        $key = strtolower($key);

        if (!isset($entry[$key])) {
            return '';
        }

        $value = $entry[$key];
        if (is_array($value)) {
            return (string)($value[0] ?? '');
        }

        return (string)$value;
    }

    /**
     * Darf ein über die E-Mail-Adresse gefundenes lokales Konto dem Verzeichniseintrag zugeordnet werden?
     * Nur ein aktives Konto mit bestätigter Adresse, ohne Rolle mit erweiterten Rechten oder MFA-Zwang und ohne
     * Zuordnung zu einem anderen DN – dieselben Regeln wie die automatische Verknüpfung bei Entra-SSO
     * (`IdentityLinker::autoLinkCandidate()`).
     *
     * @param list<string> $mfaRoles Rollen mit MFA-Zwang
     */
    public static function mayAdoptByEmail(string $role, string $linkedDn, string $status, bool $emailVerified, array $mfaRoles = []): bool
    {
        $role = strtolower(trim($role));

        return $linkedDn === ''
            && $status === 'active'
            && $emailVerified
            && !in_array($role, \CMS\Auth\SSO\IdentityLinker::PRIVILEGED_ROLES, true)
            && !in_array($role, array_map(static fn (string $r): string => strtolower(trim($r)), $mfaRoles), true);
    }

    private static function emailVerified(int $userId): bool
    {
        try {
            return \CMS\Services\EmailVerificationService::getInstance()->isEmailVerified($userId);
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    private static function mfaEnforcedRoles(): array
    {
        try {
            return array_values(array_map('strval', \CMS\Services\Security\MfaEnforcementService::getInstance()->enforcedRoles()));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Lokales Konto zum Verzeichniseintrag. Audit 4.3 REST-03b: Reihenfolge Kennung (`ldap_guid`), DN, E-Mail-Adresse. Über
     * den DN nur, wenn das Konto noch keine Kennung desselben Attributs trägt (Altbestand, Eintrag ohne Kennung, anderes
     * Kennungsattribut); trägt es eine andere, gehört der DN jetzt einem anderen Verzeichnisobjekt (gelöscht und neu
     * angelegt) und das Konto wird nicht übernommen. Ein nur über die Kennung verknüpftes Konto gilt bei der E-Mail-Adresse
     * als verknüpft und wird darüber nie übernommen.
     *
     * @return array{id: int, via: string, role: string, ldap_dn: string, ldap_guid: string, status: string}|null
     */
    private function findExistingUser(string $email, string $dn, string $guid = ''): ?array
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $log = \CMS\Logger::instance()->withChannel('ldap');

        if ($guid !== '') {
            $row = $db->get_row(
                "SELECT g.user_id, COALESCE(d.meta_value, '') AS ldap_dn FROM {$prefix}user_meta g
                 LEFT JOIN {$prefix}user_meta d ON d.user_id = g.user_id AND d.meta_key = 'ldap_dn'
                 WHERE g.meta_key = ? AND g.meta_value = ? ORDER BY g.user_id LIMIT 1",
                [self::GUID_META_KEY, $guid]
            );
            if ($row !== null && isset($row->user_id)) {
                return ['id' => (int)$row->user_id, 'via' => 'guid', 'role' => '', 'ldap_dn' => (string)$row->ldap_dn, 'ldap_guid' => $guid, 'status' => ''];
            }
        }

        if ($dn !== '') {
            $row = $db->get_row(
                "SELECT m.user_id, COALESCE(g.meta_value, '') AS ldap_guid FROM {$prefix}user_meta m
                 LEFT JOIN {$prefix}user_meta g ON g.user_id = m.user_id AND g.meta_key = ?
                 WHERE m.meta_key = 'ldap_dn' AND m.meta_value = ? ORDER BY m.user_id LIMIT 1",
                [self::GUID_META_KEY, $dn]
            );
            if ($row !== null && isset($row->user_id)) {
                $stored = (string)$row->ldap_guid;
                $match = ['id' => (int)$row->user_id, 'via' => 'dn', 'role' => '', 'ldap_dn' => $dn, 'ldap_guid' => $stored, 'status' => ''];
                if ($guid === '' || $stored === '') {
                    if ($guid === '' && $stored !== '' && self::uidAttributes() !== []) {
                        $log->info('LDAP entry carries no directory ID; account matched by DN.', ['user_id' => $match['id'], 'ldap_dn' => $dn]);
                    }
                    return $match;
                }
                if (strstr($stored, ':', true) !== strstr($guid, ':', true)) {
                    $log->info('LDAP directory ID attribute changed; account re-linked by DN.', ['user_id' => $match['id'], 'ldap_dn' => $dn]);
                    return $match;
                }
                $log->warning('LDAP DN is linked to a local account of a different directory object; not adopted.', ['user_id' => $match['id'], 'ldap_dn' => $dn]);
            }
        }

        $stmt = $db->prepare(
            "SELECT u.id, u.role, u.status, COALESCE(NULLIF(m.meta_value, ''), g.meta_value, '') AS ldap_dn FROM {$prefix}users u
             LEFT JOIN {$prefix}user_meta m ON m.user_id = u.id AND m.meta_key = 'ldap_dn'
             LEFT JOIN {$prefix}user_meta g ON g.user_id = u.id AND g.meta_key = 'ldap_guid'
             WHERE u.email = ? LIMIT 1"
        );
        $stmt->execute([$email]);
        $userRow = $stmt->fetch();
        if (!$userRow || !isset($userRow->id)) {
            return null;
        }

        return [
            'id' => (int)$userRow->id,
            'via' => 'email',
            'role' => (string)($userRow->role ?? ''),
            'ldap_dn' => (string)($userRow->ldap_dn ?? ''),
            'ldap_guid' => '',
            'status' => (string)($userRow->status ?? ''),
        ];
    }

    /**
     * Audit 4.3 REST-03b: Den DN von anderen Konten lösen, die mit einem anderen Verzeichnisobjekt verknüpft sind (DN
     * wiederverwendet). Danach gehört jeder DN genau einem Konto; auch ohne Kennung (Eintrag ohne Attribut,
     * `LDAP_UID_ATTRIBUTE` none) führt der DN nicht mehr auf das alte Konto. Dieses behält `ldap_guid` und bleibt damit
     * verknüpft (keine Übernahme über die E-Mail-Adresse).
     */
    private function releaseDnFromOtherObjects(int $userId, string $dn, string $guid): void
    {
        if ($guid === '' || $dn === '') {
            return;
        }
        $db = Database::instance();
        $prefix = $db->getPrefix();
        // Zwei Anweisungen: MySQL erlaubt im DELETE keine Unterabfrage auf dieselbe Tabelle (Fehler 1093).
        $ids = array_map('intval', $db->get_col(
            "SELECT m.user_id FROM {$prefix}user_meta m
             JOIN {$prefix}user_meta g ON g.user_id = m.user_id AND g.meta_key = ? AND g.meta_value <> '' AND g.meta_value <> ?
             WHERE m.meta_key = 'ldap_dn' AND m.meta_value = ? AND m.user_id <> ?",
            [self::GUID_META_KEY, $guid, $dn, $userId]
        ));
        if ($ids === []) {
            return;
        }
        $db->execute(
            "DELETE FROM {$prefix}user_meta WHERE meta_key = 'ldap_dn' AND user_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')',
            $ids
        );
        foreach ($ids as $id) {
            \CMS\Logger::instance()->withChannel('ldap')->info('LDAP DN released from account of a previous directory object.', ['user_id' => $id, 'ldap_dn' => $dn]);
        }
    }

    private function buildDirectorySyncFilter(): string
    {
        if (defined('LDAP_FILTER') && LDAP_FILTER !== '') {
            if (str_contains(LDAP_FILTER, '{username}')) {
                return str_replace('{username}', '*', LDAP_FILTER);
            }

            return LDAP_FILTER;
        }

        return '(&(objectClass=person)(|(mail=*)(uid=*)(sAMAccountName=*)))';
    }

    /**
     * LDAP-Filter-Werte escapen (RFC 4515).
     */
    private function escapeLdapFilter(string $value): string
    {
        return str_replace(
            ['\\', '*', '(', ')', "\x00"],
            ['\\5c', '\\2a', '\\28', '\\29', '\\00'],
            $value
        );
    }

    /**
     * user_meta setzen (Upsert).
     */
    private function setUserMeta(int $userId, string $key, string $value): void
    {
        $db = Database::instance();
        $db->execute(
            "INSERT INTO {$db->getPrefix()}user_meta (user_id, meta_key, meta_value)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
            [$userId, $key, $value]
        );
    }
}
