<?php
/**
 * LdapAuthProvider – LDAP-Authentifizierung über LdapRecord
 *
 * Verbindet sich mit einem konfigurierten LDAP/Active-Directory-Server,
 * authentifiziert Benutzer und synchronisiert sie in die lokale CMS-Datenbank.
 *
 * Konfiguration über Konstanten in config/app.php:
 *   LDAP_HOST, LDAP_PORT, LDAP_BASE_DN, LDAP_USERNAME, LDAP_PASSWORD,
 *   LDAP_USE_SSL (ldaps), LDAP_USE_TLS (StartTLS), LDAP_FILTER, LDAP_DEFAULT_ROLE, optional LDAP_TIMEOUT (Sekunden)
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

    private ?Connection $connection = null;

    /** Grund des letzten Fehlschlags von authenticate(), leer nach Erfolg. */
    private string $lastFailure = '';

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct() {}

    // ── Öffentliche API ──────────────────────────────────────────────────────

    /**
     * Benutzer gegen LDAP authentifizieren.
     *
     * @return array|null  LDAP-Benutzerdaten bei Erfolg, null bei Fehlschlag
     */
    public function authenticate(string $username, string $password): ?array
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
            if ($user === null) {
                $this->lastFailure = self::FAILURE_CREDENTIALS;
                return null;
            }

            // DN des gefundenen Users zum Bind verwenden
            $dn = $user['dn'] ?? '';
            if ($dn === '') {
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

    /** Grund des letzten Fehlschlags von authenticate(): eine der Konstanten FAILURE_*, leer nach Erfolg. */
    public function lastFailure(): string
    {
        return $this->lastFailure;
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

        // Bestehenden Benutzer suchen (via E-Mail oder LDAP-Meta)
        $existing = $this->findExistingUser($email, (string)($ldapUser['dn'] ?? ''));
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
            $this->setUserMeta($existingUserId, 'ldap_dn', (string)($ldapUser['dn'] ?? ''));
            $this->setUserMeta($existingUserId, 'ldap_synced', '1');

            return [
                'success' => true,
                'action' => 'updated',
                'user_id' => $existingUserId,
                'message' => 'Bestehender LDAP-Benutzer aktualisiert.',
            ];
        }

        // Neuen Benutzer anlegen – Zufallspasswort (LDAP übernimmt Auth)
        $randomPassword = Security::instance()->hashPassword(bin2hex(random_bytes(32)));
        $defaultRole = defined('LDAP_DEFAULT_ROLE') ? LDAP_DEFAULT_ROLE : 'member';

        $db->execute(
            "INSERT INTO {$prefix}users (username, email, display_name, password, role, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 'active', NOW(), NOW())",
            [$username, $email, $name, $randomPassword, $defaultRole]
        );

        $userId = (int)$db->getPdo()->lastInsertId();
        if ($userId === 0) {
            return [
                'success' => false,
                'action' => 'error',
                'user_id' => null,
                'message' => 'Lokaler Benutzer konnte nicht angelegt werden.',
            ];
        }

        $this->setUserMeta($userId, 'ldap_dn', $ldapUser['dn'] ?? '');
        $this->setUserMeta($userId, 'ldap_synced', '1');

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

            $created = 0;
            $updated = 0;
            $skipped = 0;
            $errors = 0;

            foreach ($entries as $entry) {
                $result = $this->syncLocalUserDetailed($entry);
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
            ->select(['cn', 'displayname', 'mail', 'samaccountname', 'uid', 'dn'])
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
            ->select(['cn', 'displayname', 'mail', 'samaccountname', 'uid', 'dn'])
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
     * @return array{id: int, via: string, role: string, ldap_dn: string, status: string}|null
     */
    private function findExistingUser(string $email, string $dn): ?array
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();

        if ($dn !== '') {
            $stmt = $db->prepare(
                "SELECT user_id FROM {$prefix}user_meta WHERE meta_key = 'ldap_dn' AND meta_value = ? LIMIT 1"
            );
            $stmt->execute([$dn]);
            $metaRow = $stmt->fetch();
            if ($metaRow && isset($metaRow->user_id)) {
                return ['id' => (int)$metaRow->user_id, 'via' => 'dn', 'role' => '', 'ldap_dn' => $dn, 'status' => ''];
            }
        }

        $stmt = $db->prepare(
            "SELECT u.id, u.role, u.status, m.meta_value AS ldap_dn FROM {$prefix}users u
             LEFT JOIN {$prefix}user_meta m ON m.user_id = u.id AND m.meta_key = 'ldap_dn'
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
            'status' => (string)($userRow->status ?? ''),
        ];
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
