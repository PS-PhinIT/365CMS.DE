<?php
/**
 * Authentication Class
 * 
 * Handles user login, registration, session management
 * 
 * @package CMSv2\Core
 */

declare(strict_types=1);
namespace CMS;

use CMS\Auth\MFA\TotpAdapter;
use CMS\Services\EmailVerificationService;
use CMS\Services\Security\PasswordPolicyService;
use CMS\Services\UserService;

if (!defined('ABSPATH')) {
    exit;
}

class Auth
{

    private const DEVICE_COOKIE_NAME = 'cms_device';
    /** bcrypt-Hash (Kosten wie Security::hashPassword) eines festen Werts – nur für Timing-Angleichung. */
    // nosemgrep: generic.secrets.security.detected-bcrypt-hash.detected-bcrypt-hash -- absichtlicher Vergleichs-Hash eines festen Werts gegen Zeitmessung, kein Geheimnis
    private const LOGIN_TIMING_DUMMY_HASH = '$2y$12$Ka0ROJ/q3DghtbJ2sUBc9eIT4fFu2DpKB2mzGWtsGrJL/X7ZZmwDe';
    private const DEVICE_COOKIE_TTL = 7200;
    private const SESSION_LIFETIME_OPTION_ADMIN = 'perf_session_timeout_admin';
    private const SESSION_LIFETIME_OPTION_MEMBER = 'perf_session_timeout_member';
    private const DEFAULT_SESSION_LIFETIME_ADMIN = 28_800;
    private const DEFAULT_SESSION_LIFETIME_MEMBER = 2_592_000;
    /** user_meta-Schlüssel der Token-Version: erhöhen beendet alle Sitzungen und API-Tokens. */
    public const TOKEN_VERSION_META_KEY = 'auth_token_version';
    /** Audit 4.3.6 AUTH-01: Challenge (hex) der Passkey-Abfrage auf `/mfa-challenge` und ihr Ausstellungszeitpunkt. */
    public const SESSION_MFA_PASSKEY_CHALLENGE = 'mfa_passkey_challenge';
    public const SESSION_MFA_PASSKEY_CHALLENGE_AT = 'mfa_passkey_challenge_at';
    /** login_attempts.action für Fehlversuche je Konto (Folgeaudit OFFEN-25); öffentlich seit 4.3.0 für `LoginLockoutService`. */
    public const ACCOUNT_FAILURE_ACTION = 'login_account';
    /**
     * Audit 4.3 REST-05: login_attempts.action für Fehlversuche je Verzeichniskonto (Anmeldung mit Firmenkonto). Die Kennung
     * ist {@see ldapLockKey()}: der DN, bei unbekanntem Namen der eingegebene Name.
     */
    public const LDAP_FAILURE_ACTION = 'ldap_account';
    private const ACCOUNT_FAILURE_WINDOW = 900;
    private const ACCOUNT_FAILURE_FREE_ATTEMPTS = 5;
    private const ACCOUNT_FAILURE_MAX_DELAY = 30;
    /**
     * Release-Prüfung 4.1.0 (PERF, blocking:4): Session-Schlüssel der Wartefreigaben je Konto, deren Gültigkeit
     * nach Ablauf der Wartezeit (Sekunden) und die Höchstzahl gemerkter Freigaben je Session.
     */
    private const ACCOUNT_DELAY_SESSION_KEY = 'auth_account_delay_tickets';
    private const ACCOUNT_DELAY_TICKET_TTL = 600;
    private const ACCOUNT_DELAY_TICKET_LIMIT = 20;
    /**
     * login_attempts.action für befristet reservierte Benutzernamen (Registrierung mit bereits vergebener
     * Adresse). 24 Stunden: Ältere Einträge entfernt die Bereinigung in Security::checkDbRateLimit().
     */
    private const REGISTRATION_RESERVED_ACTION = 'register_reserved';
    private const REGISTRATION_RESERVED_WINDOW = 86400;
    /** Höchstens so viele Namensreservierungen je E-Mail-Adresse im Reservierungszeitraum (Missbrauchsgrenze). */
    private const REGISTRATION_RESERVED_LIMIT_PER_EMAIL = 3;
    private const EMAIL_UNVERIFIED_MESSAGE = 'Ihre E-Mail-Adresse ist noch nicht bestätigt. Bitte nutzen Sie den neuesten Link aus unserer Bestätigungs-E-Mail (auch im Spam-Ordner nachsehen).';
    private const REGISTRATION_NOTICE_LIMIT = 3;
    private const REGISTRATION_NOTICE_WINDOW = 3600;
    private const USERNAME_MIN_LENGTH = 3;
    private const USERNAME_MAX_LENGTH = 50;
    private const EMAIL_MAX_LENGTH = 100;
    private const DISPLAY_NAME_MAX_LENGTH = 100;

    private static ?self $instance = null;
    private ?object $currentUser = null;

    /** true, wenn der aktuelle Request per JWT-Bearer-Token (statt Session) angemeldet ist */
    private bool $bearerAuthenticated = false;
    /** @var array{admin:int,member:int}|null */
    private ?array $sessionLifetimes = null;
    /** Zählt der laufende Passwort-Login als Fehlversuch für die IP-Grenze? (siehe `login()`) */
    private bool $loginAttemptCounts = false;

    /**
     * Singleton instance
     */
    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Private constructor
     */
    private function __construct()
    {
        $this->checkSession();
    }
    
    /**
     * Check if user is logged in via session
     * M-17: Session-Lifetime nach Rolle prüfen.
     */
    private function checkSession(): void
    {
        if (!isset($_SESSION['user_id'])) {
            return;
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            $this->forceExpireSession();
            return;
        }

        // M-17: Maximale Lebensdauer je Rolle
        $role = (string)($_SESSION['user_role'] ?? 'member');
        $maxLifetime = $this->getConfiguredSessionLifetime($role);

        $sessionStart = (int)($_SESSION['session_start_time'] ?? 0);

        if ($sessionStart === 0 || (time() - $sessionStart) > $maxLifetime) {
            // Session abgelaufen oder kein Startzeit-Stempel → sauber beenden
            $this->forceExpireSession();
            return;
        }

        // Audit 4.3.6 AUTH-02: `cms_device` ist ein Hilfscookie für verzögerte Sitzungen (siehe `index.php`, Lazy Sessions) und
        // keine Sitzungsbindung. Fehlt es oder passt es nicht (TTL 2 h, Admin-Sitzung 8 h), wird es neu ausgestellt; die Sitzung
        // läuft weiter. Gegen gestohlene Sitzungen wirken Passwort-Fingerprint, Laufzeit je Rolle und „Alle Sitzungen beenden“.
        if (!$this->hasValidDeviceCookie($userId)) {
            $this->bindCurrentSessionToDeviceCookie($userId);
        }

        $this->currentUser = $this->getUserById((int)$_SESSION['user_id']);
        if ($this->currentUser === null) {
            $this->forceExpireSession();
            return;
        }

        // Passwortwechsel (Reset, Profil, Admin) beendet alle anderen Sitzungen: Wer eine
        // gestohlene Session hält, bleibt sonst auch nach dem Zurücksetzen angemeldet.
        $fingerprint = (string) ($this->currentUser->password_fingerprint ?? '');
        $sessionFingerprint = (string) ($_SESSION['auth_password_fingerprint'] ?? '');
        if ($sessionFingerprint === '') {
            $_SESSION['auth_password_fingerprint'] = $fingerprint;
        } elseif ($fingerprint !== '' && !hash_equals($sessionFingerprint, $fingerprint)) {
            $this->forceExpireSession();
        }
        unset($this->currentUser->password_fingerprint);

        // Audit 4.2.0 (AP-01.1): Rollenwechsel während einer laufenden Sitzung. Die Rolle der Sitzung bestimmt die Höchstdauer;
        // ohne Abgleich lief eine zum Admin beförderte Mitgliedssitzung mit 30 Tagen statt 8 Stunden weiter, mit derselben ID.
        if ($this->currentUser !== null) {
            $currentRole = (string) ($this->currentUser->role ?? '');
            $roleDecision = self::sessionRoleDecision($role, $currentRole, $sessionStart, time(), $this->getConfiguredSessionLifetimes());
            if ($roleDecision === 'expire') {
                $this->forceExpireSession();
                return;
            }
            if ($roleDecision === 'rotate') {
                $_SESSION['user_role'] = $currentRole;
                $role = $currentRole;
                $maxLifetime = $this->getConfiguredSessionLifetime($role);
                $this->rotateCurrentSession();
                $this->bindCurrentSessionToDeviceCookie($userId);
            }
        }

        // 4.1.0 (1c): Sperre „Lokale Anmeldung“ eingeschaltet → lokal begonnene Sitzungen betroffener Konten enden mit
        // der nächsten Anfrage; über Microsoft begonnene Sitzungen und Admins bleiben angemeldet.
        if ($this->currentUser !== null
            && !\CMS\Auth\SSO\EntraSsoService::sessionMayContinue((int) $userId, (string) ($this->currentUser->role ?? ''))) {
            AuditLogger::instance()->log(
                AuditLogger::CAT_SECURITY,
                'session_local_login_ended',
                'Lokale Sitzung beendet: Konto meldet sich nur noch über Microsoft an.',
                'user',
                (int) $userId,
                [],
                'warning'
            );
            $this->forceExpireSession();
            return;
        }

        if ($this->currentUser !== null) {
            $this->touchSessionRegistry((int) $userId, $maxLifetime, $sessionStart);
        }
    }

    /**
     * Audit 4.2.0 (AP-01.1): Was geschieht mit einer Sitzung, deren gespeicherte Rolle nicht mehr der Rolle des Kontos entspricht?
     * `keep`: Rolle unverändert. `expire`: Die Sitzung ist für die neue Rolle bereits zu alt (z. B. Beförderung zum Admin nach
     * mehr als 8 Stunden Mitgliedssitzung). `rotate`: neue Sitzungs-ID, Rolle und Höchstdauer der Sitzung nachziehen.
     *
     * @param array{admin:int,member:int} $lifetimes
     * @return 'keep'|'rotate'|'expire'
     */
    public static function sessionRoleDecision(string $sessionRole, string $currentRole, int $sessionStart, int $now, array $lifetimes): string
    {
        if ($currentRole === '' || $currentRole === $sessionRole) {
            return 'keep';
        }

        $lifetime = $currentRole === 'admin' ? (int) $lifetimes['admin'] : (int) $lifetimes['member'];
        if ($sessionStart <= 0 || ($now - $sessionStart) > $lifetime) {
            return 'expire';
        }

        return 'rotate';
    }

    /**
     * Pflegt die Tabelle `sessions` (Mitgliederbereich „Aktive Sessions“, Dashboard-Statistik).
     * Gespeichert wird nur ein Hash der Session-ID, nie die ID selbst; aktualisiert höchstens
     * alle fünf Minuten, um Schreibzugriffe pro Request zu vermeiden.
     */
    private function touchSessionRegistry(int $userId, int $lifetime, int $sessionStart, bool $force = false): void
    {
        if ($userId <= 0 || session_status() !== PHP_SESSION_ACTIVE || Http\ReadOnlyMode::active()) {
            return;
        }

        $lastTouch = (int) ($_SESSION['session_registry_touched_at'] ?? 0);
        if (!$force && $lastTouch > 0 && (time() - $lastTouch) < 300) {
            return;
        }

        try {
            $db = Database::instance();
            $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
            $db->execute(
                // Kein REPLACE: created_at (Beginn der Sitzung) bleibt bei Folgeschreibvorgängen erhalten.
                "INSERT INTO {$db->getPrefix()}sessions (id, user_id, ip_address, user_agent, payload, last_activity, expires_at)
                 VALUES (?, ?, ?, ?, NULL, ?, ?)
                 ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), ip_address = VALUES(ip_address), user_agent = VALUES(user_agent),
                    payload = VALUES(payload), last_activity = VALUES(last_activity), expires_at = VALUES(expires_at)",
                [
                    self::sessionRegistryId(),
                    $userId,
                    substr(Security::getClientIp(), 0, 45),
                    $userAgent,
                    date('Y-m-d H:i:s'),
                    date('Y-m-d H:i:s', ($sessionStart > 0 ? $sessionStart : time()) + max(300, $lifetime)),
                ]
            );
            $_SESSION['session_registry_touched_at'] = time();
        } catch (\Throwable) {
            // Sitzungsverwaltung ist Komfort; Anmeldung darf daran nicht scheitern.
        }
    }

    private function removeSessionRegistryEntry(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE || session_id() === '' || Http\ReadOnlyMode::active()) {
            return;
        }

        try {
            $db = Database::instance();
            $db->execute("DELETE FROM {$db->getPrefix()}sessions WHERE id = ?", [self::sessionRegistryId()]);
        } catch (\Throwable) {
        }
    }

    private static function sessionRegistryId(): string
    {
        return hash('sha256', session_id());
    }

    /**
     * Neue Sitzungsnummer für die laufende Anmeldung (4.5.0): Der alte Eintrag in `sessions` entfällt, „Angemeldet bleiben“ gilt
     * für die Restzeit weiter. Rolle und Beginn stammen aus der Sitzung; den neuen Eintrag schreibt der nächste touchSessionRegistry().
     */
    public function rotateCurrentSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE || (int) ($_SESSION['user_id'] ?? 0) <= 0 || Http\ReadOnlyMode::active()) {
            return;
        }

        $this->removeSessionRegistryEntry();
        if (!headers_sent()) {
            session_regenerate_id(true);
            $this->keepRememberedCookie((string) ($_SESSION['user_role'] ?? 'member'), (int) ($_SESSION['session_start_time'] ?? time()));
        }
        unset($_SESSION['session_registry_touched_at']);
    }

    /**
     * 4.5.4 („Als Benutzer ansehen“): Konto für den Rest dieser Anfrage, nur im Speicher. Die Sitzung des Admins bleibt, wie sie ist;
     * davor muss die Anfrage auf Nur-Lesen stehen ({@see Http\ReadOnlyMode}). false, wenn das Konto nicht aktiv ist.
     */
    public function assumeForViewing(int $userId): bool
    {
        if (!Http\ReadOnlyMode::active()) {
            throw new \LogicException('Ein Konto lässt sich nur in einer lesenden Anfrage ansehen.');
        }
        $user = $this->getUserById($userId);
        if ($user === null || (string) $user->role === 'admin') {
            $this->currentUser = null;

            return false;
        }
        unset($user->password_fingerprint);
        $this->currentUser = $user;
        $this->bearerAuthenticated = false;

        return true;
    }

    /** 4.5.4: Nach „Als Benutzer ansehen“ bekommt die Sitzung des Admins eine neue Nummer und gleich wieder ihren Eintrag in `sessions`. */
    public function renewSessionAfterViewing(): void
    {
        $userId = (int) ($this->currentUser->id ?? 0);
        if ($userId <= 0 || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $this->rotateCurrentSession();
        $this->bindCurrentSessionToDeviceCookie($userId);
        $role = (string) ($_SESSION['user_role'] ?? 'member');
        $this->touchSessionRegistry($userId, $this->getConfiguredSessionLifetime($role), (int) ($_SESSION['session_start_time'] ?? time()), true);
    }

    /**
     * Nach einer Passwortänderung durch den angemeldeten Benutzer selbst aufrufen, damit nur
     * die anderen Sitzungen enden und die aktuelle gültig bleibt.
     */
    public function refreshPasswordFingerprint(int $userId): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE || (int) ($_SESSION['user_id'] ?? 0) !== $userId) {
            return;
        }

        $_SESSION['auth_password_fingerprint'] = $this->loadPasswordFingerprint($userId);
        $this->rotateCurrentSession();
        try {
            // Andere Sitzungen sind mit dem neuen Passwort ungültig – Einträge entfernen.
            Database::instance()->execute(
                "DELETE FROM " . Database::instance()->getPrefix() . "sessions WHERE user_id = ?",
                [$userId]
            );
        } catch (\Throwable) {
        }
        $this->touchSessionRegistry(
            $userId,
            $this->getConfiguredSessionLifetime((string) ($_SESSION['user_role'] ?? 'member')),
            (int) ($_SESSION['session_start_time'] ?? time()),
            true
        );
    }

    /**
     * Beendet alle Sitzungen und macht alle API-Tokens (Access und Refresh) des Kontos ungültig,
     * ohne das Passwort zu ändern (Folgeaudit OFFEN-23). Gehört die aktuelle Sitzung zu diesem
     * Konto, bleibt sie angemeldet.
     */
    public function revokeAllSessions(int $userId, string $initiator = 'self'): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $db = Database::instance();
        $prefix = $db->getPrefix();

        try {
            $current = $db->get_var(
                "SELECT meta_value FROM {$prefix}user_meta WHERE user_id = ? AND meta_key = ? LIMIT 1",
                [$userId, self::TOKEN_VERSION_META_KEY]
            );
            $db->execute(
                "INSERT INTO {$prefix}user_meta (user_id, meta_key, meta_value) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
                [$userId, self::TOKEN_VERSION_META_KEY, (string) (self::normalizeTokenVersion($current) + 1)]
            );
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('auth')->error('Sitzungen konnten nicht widerrufen werden.', [
                'user_id' => $userId,
                'exception' => $e::class,
            ]);

            return false;
        }

        try {
            $db->execute("DELETE FROM {$prefix}sessions WHERE user_id = ?", [$userId]);
        } catch (\Throwable) {
        }

        // Ein noch offener Link zum Zurücksetzen gäbe sonst jedem mit Zugriff auf die Mail wieder eine Sitzung.
        PasswordPolicyService::discardResetLinks($userId);

        // Die eigene Sitzung auf die neue Token-Version heben, alle anderen enden beim nächsten Request.
        $this->refreshPasswordFingerprint($userId);

        AuditLogger::instance()->log(
            AuditLogger::CAT_SECURITY,
            'sessions_revoked',
            'Alle Sitzungen und API-Tokens des Kontos wurden widerrufen.',
            'user',
            $userId,
            ['initiator' => $initiator],
            'warning'
        );
        Hooks::doAction('user_sessions_revoked', $userId, $initiator);

        return true;
    }

    /**
     * Bindungswert für Sitzungen und API-Tokens: Passwort-Hash plus Token-Version. Version 0
     * entspricht der Formel vor 4.0.0, damit bestehende Sitzungen das Update überstehen.
     */
    private static function passwordFingerprint(string $passwordHash, int $tokenVersion = 0): string
    {
        if ($passwordHash === '') {
            return '';
        }

        $material = $tokenVersion > 0 ? $passwordHash . '|token-version:' . $tokenVersion : $passwordHash;

        return hash_hmac('sha256', $material, 'cms-session-password-binding');
    }

    private static function normalizeTokenVersion(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    private function loadPasswordFingerprint(int $userId): string
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $row = $db->get_row(
            "SELECT u.password, tv.meta_value AS token_version
             FROM {$prefix}users u
             LEFT JOIN {$prefix}user_meta tv ON tv.user_id = u.id AND tv.meta_key = ?
             WHERE u.id = ? LIMIT 1",
            [self::TOKEN_VERSION_META_KEY, $userId]
        );

        return is_object($row)
            ? self::passwordFingerprint((string) ($row->password ?? ''), self::normalizeTokenVersion($row->token_version ?? null))
            : '';
    }

    /**
     * M-17: Session ohne Redirect sauber invalidieren
     * (kein header()-Aufruf – checkSession läuft im Konstruktor).
     * Nur aufrufen wenn session_start() bereits erfolgt ist.
     */
    private function forceExpireSession(): void
    {
        if (Http\ReadOnlyMode::active()) {
            $this->currentUser = null;
            return;
        }
        if (isset($_SESSION[Services\ViewAs\ViewAsService::SESSION_KEY])) {
            Services\ViewAs\ViewAsService::closeWithSession();
        }
        $this->clearDeviceCookie();
        $this->removeSessionRegistryEntry();

        if (session_status() !== PHP_SESSION_ACTIVE) {
            $this->currentUser = null;
            return;
        }

        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(), '',
                time() - 42000,
                $params['path'], $params['domain'],
                $params['secure'], $params['httponly']
            );
        }
        session_destroy();
        $this->currentUser = null;
    }
    
    /**
     * 4.3.0 (W4.5): Anmeldung mit Firmenkonto (LDAP) am öffentlichen Login.
     *
     * Gleiche Bremsen wie {@see login()}: Der Versuch wird vor der Prüfung im IP-Limit „login“ eingetragen (gemeinsamer
     * Zähler für Passwort und LDAP, sonst verdoppelte der zweite Weg die erlaubten Versuche), und die Verzögerung je Konto
     * nutzt denselben Schlüssel wie der Passwort-Login. Als Fehlversuch zählen nur unbekannter Name und falsches Passwort;
     * ein nicht erreichbares Verzeichnis sperrt niemanden aus.
     *
     * Audit 4.3 REST-05: Dazu kommt eine harte Grenze je Verzeichniskonto, unabhängig von IP, Sitzung und Schreibweise des
     * Namens (Schlüssel ist der DN). Nach einer Kette von `LDAP_LOCKOUT_THRESHOLD` Fehlversuchen (Standard 3), deren Abstände
     * und deren letzter höchstens `LDAP_LOCKOUT_WINDOW` Sekunden (Standard 1800) zurückliegen, bindet das CMS dieses Konto
     * nicht mehr, auch nicht mit richtigem Passwort. So sperrt der CMS-Login das Konto nicht im Verzeichnis (badPwdCount).
     * Gesperrte Versuche verlängern die Sperre nicht, zählen aber im IP-Limit „login“ wie ein Fehlversuch; ein gelungener
     * Bind löscht die Kette; `user:unlock` hebt sie auf.
     */
    public function loginViaLdap(string $username, string $password, bool $remember = false): bool|string
    {
        $security = Security::instance();
        $authManager = \CMS\Auth\AuthManager::instance();
        if (!$authManager->isLdapEnabled()) {
            return \CMS\Auth\AuthManager::LDAP_NOT_CONFIGURED_MESSAGE;
        }

        $maxLoginAttempts = Services\LoginThrottleSettings::maxAttempts();
        $loginLockout = Services\LoginThrottleSettings::lockoutSeconds();
        $clientIp = $security->getClientIp();
        $username = $this->normalizeLoginIdentifier($username);
        Security::recordDbRateLimitAttempt($clientIp, 'login', $username);
        if (!$security->checkDbRateLimit($clientIp, 'login', $maxLoginAttempts + 1, $loginLockout)) {
            Security::releaseDbRateLimitAttempt($clientIp, 'login', $username);
            AuditLogger::instance()->log(
                AuditLogger::CAT_SECURITY,
                'login_blocked',
                'Brute-Force-Sperre für IP: ' . $clientIp,
                'ip',
                null,
                ['ip' => $clientIp, 'method' => 'ldap'],
                'warning'
            );
            $lockoutMinutes = max(1, (int) ceil($loginLockout / 60));
            return 'Zu viele Login-Versuche. Bitte warten Sie ' . $lockoutMinutes . ($lockoutMinutes === 1 ? ' Minute.' : ' Minuten.');
        }

        $counts = false;
        try {
            if ($username === '' || $password === '') {
                return 'Ungültige Anmeldedaten.';
            }

            // 4.4.3: Eigene Kette für das Firmenkonto. Fehlversuche verzögern so kein gleichnamiges lokales Konto. Umgekehrt gelten
            // die des Passwort-Logins auch hier; sonst verriete die Antwort, ob es zu einem Namen ein lokales Konto gibt.
            $accountKey = 'ldap:' . mb_strtolower($username, 'UTF-8');
            $accountDelayMessage = $this->delayRepeatedAccountFailures($accountKey, $username, $this->loginAccountKey($username));
            if ($accountDelayMessage !== null) {
                return $accountDelayMessage;
            }

            $ldapLockKey = null;
            $lockThreshold = \CMS\Auth\LDAP\LdapAuthProvider::lockoutThreshold();
            $guard = $lockThreshold > 0
                ? $this->ldapAccountLockGuard($clientIp, $username, $lockThreshold, \CMS\Auth\LDAP\LdapAuthProvider::lockoutWindow(), $ldapLockKey)
                : null;
            $result = $authManager->authenticateViaLdap($username, $password, $remember, $guard);
            if ($result === true || $result === 'MFA_REQUIRED') {
                $this->clearAccountLoginFailures($accountKey);
            } elseif ($authManager->ldap()->lastFailure() === \CMS\Auth\LDAP\LdapAuthProvider::FAILURE_CREDENTIALS) {
                $counts = true;
                $this->recordAccountLoginFailure($accountKey);
            } elseif ($authManager->ldap()->lastFailure() === \CMS\Auth\LDAP\LdapAuthProvider::FAILURE_LOCKED) {
                // Audit 4.3 REST-05: Auch ein gesperrter Versuch kostet Dienstkonto-Bind, Suche und Audit-Zeile. Er bleibt im
                // IP-Limit „login“ stehen, sonst schickte eine IP für einen gesperrten Namen beliebig viele Anfragen an das
                // Verzeichnis. Die Kette je Verzeichniskonto und die Kontoverzögerung verlängert er nicht.
                $counts = true;
            }
            $this->settleLdapAccountLock($ldapLockKey, $clientIp, $authManager->ldap()->lastFailure());

            return $result;
        } finally {
            if (!$counts) {
                Security::releaseDbRateLimitAttempt($clientIp, 'login', $username);
            }
        }
    }

    /** Schlüssel der Kontoverzögerung: lokales Konto per Name oder E-Mail, sonst der eingegebene Name. */
    private function loginAccountKey(string $loginIdentifier): string
    {
        try {
            $db = Database::instance();
            $id = $db->get_var(
                "SELECT id FROM {$db->getPrefix()}users WHERE username = ? OR email = ? LIMIT 1",
                [$loginIdentifier, $loginIdentifier]
            );
        } catch (\Throwable) {
            $id = null;
        }

        return $id !== null && (int) $id > 0 ? 'uid:' . (int) $id : 'login:' . mb_strtolower($loginIdentifier, 'UTF-8');
    }

    /**
     * Audit 4.3 REST-05: Kennung der Sperre je Verzeichniskonto in `login_attempts.username` (höchstens 50 Zeichen).
     * `$kind` ist `dn` (gefundener Eintrag) oder `name` (unbekannter Name); Groß- und Kleinschreibung zählt nicht.
     */
    public static function ldapLockKey(string $kind, string $value): string
    {
        return 'ldap:' . $kind . ':' . substr(hash('sha256', mb_strtolower(trim($value), 'UTF-8')), 0, 40);
    }

    /**
     * Audit 4.3 REST-05: Kettenregel der Sperre je Verzeichniskonto. `$ages` sind die Sekunden seit den jüngsten
     * Fehlversuchen, der neueste zuerst. Gesperrt ist, wenn die `$threshold` neuesten eine Kette bilden: der neueste höchstens
     * `$window` Sekunden alt und jeder Abstand zum nächstälteren höchstens `$window`. So zählt das CMS wie ein Verzeichnis,
     * das seinen Fehlerzähler erst nach `$window` Sekunden ohne Fehlversuch zurücksetzt.
     *
     * @param list<int> $ages
     */
    public static function ldapFailureChainBlocks(array $ages, int $threshold, int $window): bool
    {
        $ages = array_values($ages);
        if ($threshold < 1 || count($ages) < $threshold || (int) $ages[0] > $window) {
            return false;
        }
        for ($i = 0; $i < $threshold - 1; $i++) {
            if ((int) $ages[$i + 1] - (int) $ages[$i] > $window) {
                return false;
            }
        }

        return true;
    }

    /**
     * Audit 4.3 REST-05: Wächter für {@see \CMS\Auth\LDAP\LdapAuthProvider::authenticate()}. Trägt vor der Prüfung einen
     * Versuch ein (gegen Wettläufe, wie beim IP-Limit) und nimmt ihn bei Sperre zurück. Bei Freigabe steht die Kennung danach
     * in `$lockKey`, damit {@see settleLdapAccountLock()} den Eintrag je nach Ergebnis behält, löscht oder zurücknimmt.
     */
    private function ldapAccountLockGuard(string $clientIp, string $username, int $threshold, int $window, ?string &$lockKey): \Closure
    {
        return function (string $dn) use ($clientIp, $username, $threshold, $window, &$lockKey): bool {
            $key = $dn !== '' ? self::ldapLockKey('dn', $dn) : self::ldapLockKey('name', $username);
            Security::recordDbRateLimitAttempt($clientIp, self::LDAP_FAILURE_ACTION, $key);
            if (self::ldapFailureChainBlocks($this->ldapFailureAges($key, $threshold + 1), $threshold + 1, $window)) {
                Security::releaseDbRateLimitAttempt($clientIp, self::LDAP_FAILURE_ACTION, $key);

                return false;
            }
            $lockKey = $key;

            return true;
        };
    }

    /**
     * Audit 4.3 REST-05: Nach dem Bind: Falsches Passwort oder unbekannter Name bleibt als Fehlversuch stehen; ein gelungener
     * Bind (auch wenn danach Abgleich, Status oder zweiter Faktor scheitern) löscht die Kette, wie das Verzeichnis seinen
     * Zähler; jeder andere Ausgang (nicht erreichbar) nimmt den eigenen Eintrag zurück.
     */
    private function settleLdapAccountLock(?string $lockKey, string $clientIp, string $lastFailure): void
    {
        if ($lockKey === null || $lastFailure === \CMS\Auth\LDAP\LdapAuthProvider::FAILURE_CREDENTIALS) {
            return;
        }
        if ($lastFailure !== '') {
            Security::releaseDbRateLimitAttempt($clientIp, self::LDAP_FAILURE_ACTION, $lockKey);

            return;
        }
        try {
            $db = Database::instance();
            $db->execute(
                "DELETE FROM {$db->getPrefix()}login_attempts WHERE username = ? AND action = ?",
                [$lockKey, self::LDAP_FAILURE_ACTION]
            );
        } catch (\Throwable) {
        }
    }

    /**
     * Audit 4.3 REST-05: Sekunden seit den jüngsten Fehlversuchen einer Kennung, der neueste zuerst. Beide Zeiten aus der
     * Datenbank, ohne Umrechnung zwischen Zeitzonen. Bei Datenbankfehlern leer (keine Sperre, wie countDbIdentifierAttempts()).
     *
     * @return list<int>
     */
    private function ldapFailureAges(string $key, int $limit): array
    {
        try {
            $db = Database::instance();
            $rows = $db->get_col(
                "SELECT GREATEST(0, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(attempted_at)) FROM {$db->getPrefix()}login_attempts
                  WHERE username = ? AND action = ? ORDER BY attempted_at DESC, id DESC LIMIT " . max(1, $limit),
                [$key, self::LDAP_FAILURE_ACTION]
            );
        } catch (\Throwable $e) {
            error_log('Auth::ldapFailureAges() Fehler: ' . $e->getMessage());

            return [];
        }

        return array_map(static fn (mixed $age): int => (int) $age, is_array($rows) ? array_values($rows) : []);
    }

    /**
     * Login user
     */
    public function login(string $username, string $password, bool $remember = false): bool|string
    {
        $security = Security::instance();

        // H-05: DB-basiertes Rate-Limiting (schützt auch gegen verteilte Brute-Force)
        // Grenzwerte: Einstellung unter Einstellungen → Login & Sperren, sonst MAX_LOGIN_ATTEMPTS/LOGIN_TIMEOUT.
        // Audit 4.2.0 (AP-01.2): Den Versuch vor der Passwortprüfung eintragen und nur zurücknehmen, wenn er nicht als
        // Fehlversuch zählt (wie bei der MFA-Grenze in AuthManager::verifyMfa()). Vorher prüften gleichzeitige Anfragen derselben
        // IP alle gegen denselben alten Zählerstand und überschritten die Grenze gemeinsam (gemessen: 9 statt 5 Prüfungen).
        $maxLoginAttempts = Services\LoginThrottleSettings::maxAttempts();
        $loginLockout = Services\LoginThrottleSettings::lockoutSeconds();
        $clientIp = $security->getClientIp();
        $username = $this->normalizeLoginIdentifier($username);
        Security::recordDbRateLimitAttempt($clientIp, 'login', $username);
        if (!$security->checkDbRateLimit($clientIp, 'login', $maxLoginAttempts + 1, $loginLockout)) {
            Security::releaseDbRateLimitAttempt($clientIp, 'login', $username);
            AuditLogger::instance()->log(
                AuditLogger::CAT_SECURITY,
                'login_blocked',
                'Brute-Force-Sperre für IP: ' . $security->getClientIp(),
                'ip',
                null,
                ['ip' => $security->getClientIp()],
                'warning'
            );
            $lockoutMinutes = max(1, (int) ceil($loginLockout / 60));
            return 'Zu viele Login-Versuche. Bitte warten Sie ' . $lockoutMinutes . ($lockoutMinutes === 1 ? ' Minute.' : ' Minuten.');
        }

        $this->loginAttemptCounts = false;
        try {
            return $this->loginWithReservedAttempt($username, $password, $remember);
        } finally {
            if (!$this->loginAttemptCounts) {
                Security::releaseDbRateLimitAttempt($clientIp, 'login', $username);
            }
            $this->loginAttemptCounts = false;
        }
    }

    /** Passwort-Login nach eingetragenem Versuch; Fehlversuche setzen `$loginAttemptCounts`, alles andere nimmt den Eintrag zurück. */
    private function loginWithReservedAttempt(string $username, string $password, bool $remember): bool|string
    {
        $security = Security::instance();
        $db = Database::instance();

        if ($username === '' || $password === '') {
            return 'Ungültige Anmeldedaten.';
        }
        
        $stmt = $db->prepare("SELECT id, username, email, password, display_name, role, status FROM {$db->getPrefix()}users WHERE username = ? OR email = ? LIMIT 1");
        $stmt->execute([$username, $username]);
        $user = $stmt->fetchObject();

        // Folgeaudit OFFEN-25: zusätzlich zum IP-Limit wachsende Verzögerung je Konto. Keine harte
        // Sperre, damit Dritte ein Konto nicht aussperren können; unbekannte Namen verhalten sich gleich.
        $accountKey = $user ? 'uid:' . (int) $user->id : 'login:' . mb_strtolower($username, 'UTF-8');
        // Release-Prüfung 4.1.0 (PERF, blocking:4): kein sleep() im Request mehr. Die Wartezeit läuft als
        // Freigabe in der eigenen Session ab, der Worker ist sofort frei. Dritte können diese Freigabe nicht
        // verschieben, Konten bleiben also nicht aussperrbar (OFFEN-25, SEC-64).
        $accountDelayMessage = $this->delayRepeatedAccountFailures($accountKey, $username);
        if ($accountDelayMessage !== null) {
            return $accountDelayMessage;
        }
        
        if (!$user) {
            // Gleiche Laufzeit wie bei falschem Passwort, damit Benutzernamen nicht per Timing erkennbar sind.
            self::matchingPassword($password, self::LOGIN_TIMING_DUMMY_HASH);
            // Zugangsdaten einer Registrierung, für die wegen bereits vergebener Adresse kein Konto entstand:
            // gleiche Antwort wie für das unbestätigte Konto, das bei freier Adresse entstanden wäre.
            if ($this->isReservedRegistrationLogin($username, $password)) {
                $this->clearAccountLoginFailures($accountKey);

                return self::EMAIL_UNVERIFIED_MESSAGE;
            }
            $this->loginAttemptCounts = true;
            $this->recordAccountLoginFailure($accountKey);
            // H-01: Fehlgeschlagenen Login protokollieren
            AuditLogger::instance()->loginFailed($username);
            if (function_exists('cms_log')) {
                cms_log('notice', "Login fehlgeschlagen: Benutzer '{$username}' nicht gefunden", ['category' => 'auth', 'username' => $username]);
            }
            return 'Ungültige Anmeldedaten.';
        }
        
        $matchedPassword = self::matchingPassword($password, (string) $user->password);
        if ($matchedPassword === null) {
            // Reservierte Registrierung (siehe oben). Der Zähler des bestehenden Kontos bleibt unberührt –
            // sonst ließe sich die Anmeldeverzögerung mit selbst gewählten Zugangsdaten zurücksetzen.
            if ($this->isReservedRegistrationLogin($username, $password)) {
                return self::EMAIL_UNVERIFIED_MESSAGE;
            }
            $this->loginAttemptCounts = true;
            $this->recordAccountLoginFailure($accountKey);
            // H-01: Fehlgeschlagenen Login protokollieren
            AuditLogger::instance()->loginFailed($username);
            if (function_exists('cms_log')) {
                cms_log('notice', "Login fehlgeschlagen: Falsches Passwort für '{$username}'", ['category' => 'auth', 'username' => $username]);
            }
            return 'Ungültige Anmeldedaten.';
        }

        $this->clearAccountLoginFailures($accountKey);
        
        if ($user->status === EmailVerificationService::STATUS_UNVERIFIED) {
            // Erst nach korrektem Passwort erreichbar. Ein neuer Link geht höchstens begrenzt oft hinaus;
            // die Meldung ist immer dieselbe (siehe reservierte Registrierung oben).
            try {
                EmailVerificationService::getInstance()->resend((int) $user->id);
            } catch (\Throwable) {
            }

            return self::EMAIL_UNVERIFIED_MESSAGE;
        }

        if ($user->status !== 'active') {
            return 'Ihr Konto ist deaktiviert.';
        }

        // 4.1.0 (1c): Einstellung „Lokale Anmeldung“ (gilt ebenso für Passkey und LDAP, siehe AuthManager).
        // Erst nach korrektem Passwort geprüft – verrät nichts über fremde Konten.
        $localLoginRejected = \CMS\Auth\SSO\EntraSsoService::getInstance()->rejectLocalLogin((int) $user->id, 'password', (string) ($user->role ?? ''));
        if ($localLoginRejected !== null) {
            return $localLoginRejected;
        }

        // 4.1.0: Abgelaufenes Passwort (Höchstalter der Richtlinie) – die Weiche in Router::dispatch() erlaubt dann nur
        // noch die Passwortänderung. Gilt nur für den Passwort-Login; SSO-Anmeldungen setzen kein Flag.
        if (PasswordPolicyService::getInstance()->isExpired((int) $user->id)) {
            // Verzeichniskonten können sich kein neues lokales Passwort setzen (4.4.6); die Weiche ließe sie sonst nicht mehr heraus.
            if (\CMS\Auth\AuthManager::instance()->isDirectoryManaged((int) $user->id)) {
                return \CMS\Auth\AuthManager::DIRECTORY_PASSWORD_MESSAGE;
            }
            $_SESSION['password_change_required'] = true;
        } else {
            unset($_SESSION['password_change_required']);
        }

        // H-02: Zweiter Faktor – mit TOTP oder Passkey (UV) Pending-Session setzen statt direkt einloggen.
        // Audit 4.3.6 AUTH-01: Vorher zählte nur TOTP; Konten mit Passkey als einzigem Faktor meldeten sich per Passwort an.
        if ($this->requiresSecondFactor((int)$user->id)) {
            $this->beginPendingSecondFactor((int)$user->id, $remember);
            return 'MFA_REQUIRED';
        }

        // Audit 4.2.0 (Nachprüfung AP-01): Alte Hashes erst nach vollständig bestandener Anmeldung auffrischen. Der Sitzungs- und
        // Token-Fingerprint hängt am Hash (`passwordFingerprint()`): ein Rehash beendet alle anderen Sitzungen und API-Tokens des
        // Kontos. Davor (Passwort richtig, MFA offen) darf das nicht möglich sein, sonst könnte ein Dritter mit bekanntem
        // Passwort die Sitzungen des Inhabers beenden. Konten mit MFA behalten den alten Hash bis zur nächsten Passwortänderung.
        if (Security::passwordNeedsRehash((string) $user->password)) {
            $storedHash = (string) $user->password;
            $newHash = $security->hashPassword($matchedPassword);
            $updated = $db->execute(
                "UPDATE {$db->getPrefix()}users SET password = ? WHERE id = ? AND password = ?",
                [$newHash, (int) $user->id, $storedHash]
            )->rowCount();

            if ($updated === 1) {
                $user->password = $newHash;
            } else {
                // Ein gleichzeitiger Login kann denselben Hash bereits aktualisiert haben. Eine parallele
                // Passwortänderung darf dagegen nicht durch diesen Login wieder überschrieben werden.
                $currentHash = $db->get_var(
                    "SELECT password FROM {$db->getPrefix()}users WHERE id = ? LIMIT 1",
                    [(int) $user->id]
                );
                if (!is_string($currentHash) || !$security->verifyPassword($matchedPassword, $currentHash)) {
                    return 'Ungültige Anmeldedaten.';
                }
                $user->password = $currentHash;
            }
        }

        $this->completeAuthenticatedSession($user, $remember);

        // H-01: Erfolgreichen Login protokollieren
        AuditLogger::instance()->loginSuccess($username);
        
        return true;
    }

    /**
     * Check Capability (Advanced Support)
     */
    public function hasCapability(string $cap): bool
    {
        if (!$this->isLoggedIn()) {
            return false;
        }

        $role = $this->currentUser->role;
        $capability = function_exists('cms_normalize_role_capability')
            ? cms_normalize_role_capability($cap)
            : strtolower(trim($cap));

        if ($capability === '') {
            return false;
        }

        // Admin has all caps
        if ($role === 'admin') {
            return true;
        }

        if (function_exists('cms_load_role_capabilities')) {
            $capabilities = cms_load_role_capabilities((string) $role);
            return !empty($capabilities[$capability]);
        }

        $db = Database::instance();

        try {
            $granted = $db->get_var(
                "SELECT granted FROM {$db->getPrefix()}role_permissions WHERE role = ? AND capability = ? LIMIT 1",
                [$role, $capability]
            );

            return $granted !== null ? (bool) $granted : false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Get Current User
     */
    public function currentUser(): ?object
    {
        return $this->currentUser;
    }

    public function completeLoginForUserId(int $userId, bool $remember = false): bool
    {
        $user = $this->getUserById($userId);
        if ($user === null) {
            return false;
        }

        $this->completeAuthenticatedSession($user, $remember);
        return true;
    }
    
    /**
     * Register new user
     */
    public function register(array $data): bool|string
    {
        $security = Security::instance();
        $db = Database::instance();
        $registrationRole = $this->resolveRegistrationRole($db);
        $username = $this->normalizeRegistrationUsername($data['username'] ?? '');
        $email = $security->sanitize($this->normalizeScalarString($data['email'] ?? '', 254), 'email');
        // Unverändert wie bei Passwortänderung und Verwaltung; gekürzt passte es später zu keiner Eingabe.
        $password = self::passwordInput($data['password'] ?? '');
        $displayName = $this->normalizeDisplayName($data['display_name'] ?? $username, $username);
        
        // Validate required fields
        if ($username === '') {
            return "Feld 'username' ist erforderlich.";
        }

        if (strlen($username) < self::USERNAME_MIN_LENGTH || strlen($username) > self::USERNAME_MAX_LENGTH) {
            return 'Der Benutzername muss ' . self::USERNAME_MIN_LENGTH . ' bis ' . self::USERNAME_MAX_LENGTH
                . ' Zeichen lang sein (Buchstaben, Zahlen, Unterstrich).';
        }

        if ($email === '') {
            return "Feld 'email' ist erforderlich.";
        }

        if ($password === '') {
            return "Feld 'password' ist erforderlich.";
        }
        
        // Validate email
        if (!$security->validateEmail($email)) {
            return 'Ungültige E-Mail-Adresse.';
        }

        if (strlen($email) > self::EMAIL_MAX_LENGTH) {
            return 'Die E-Mail-Adresse darf höchstens ' . self::EMAIL_MAX_LENGTH . ' Zeichen lang sein.';
        }

        // M-18: Passwort-Policy prüfen (min. 12 Zeichen, Komplexität)
        $policyResult = self::validatePasswordPolicy($password);
        if ($policyResult !== true) {
            return $policyResult;
        }

        // Check if username exists
        $stmt = $db->prepare("SELECT COUNT(*) as count FROM {$db->getPrefix()}users WHERE username = ?");
        $stmt->execute([$username]);
        // Auch befristet reservierte Namen gelten als vergeben (siehe unten) – die Antwort hängt damit
        // nicht davon ab, ob eine frühere Registrierung mit diesem Namen ein Konto erzeugt hat.
        if ($stmt->fetch()->count > 0 || $this->isRegistrationUsernameReserved($username)) {
            return 'Benutzername bereits vergeben.';
        }
        
        // Folgeaudit OFFEN-24: Eine bereits registrierte Adresse wird nicht verraten. Der Inhaber
        // erhält einen Hinweis, die Antwort gleicht einer erfolgreichen Registrierung.
        $existingUserId = (int) $db->get_var(
            "SELECT id FROM {$db->getPrefix()}users WHERE email = ? LIMIT 1",
            [$email]
        );
        if ($existingUserId > 0) {
            // Gleicher Aufwand wie bei einer echten Registrierung (Passwort-Hash).
            $security->hashPassword($password);
            // Den gewählten Namen reservieren: Sonst verriete eine zweite Registrierung mit demselben Namen
            // („bereits vergeben“ oder nicht), ob hier ein Konto entstanden ist – und damit die Adresse.
            // Je Adresse begrenzt, damit sich mit einer bekannten Adresse nicht beliebig viele Namen sperren lassen.
            if ($this->claimRegistrationSlot($email)) {
                $this->reserveRegistration($username, $email, $password);
            }
            $this->notifyExistingAccountOfRegistration($existingUserId, $email);

            return true;
        }
        
        $requiresVerification = $this->isEmailVerificationRequired();

        // Create user
        $passwordHash = $security->hashPassword($password);
        $userId = $db->insert('users', [
            'username' => $username,
            'email' => $email,
            'password' => $passwordHash,
            'display_name' => $displayName,
            'role' => $registrationRole,
            'status' => $requiresVerification ? EmailVerificationService::STATUS_UNVERIFIED : 'active'
        ]);
        
        if ($userId) {
            PasswordPolicyService::getInstance()->recordChange((int) $userId, $passwordHash, 'register');

            try {
                SubscriptionManager::instance()->assignConfiguredDefaultPlan((int) $userId);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('auth.register')->warning(
                    'Standardpaket konnte nach Registrierung nicht automatisch zugewiesen werden.',
                    [
                        'user_id' => (int) $userId,
                        'exception' => $e::class,
                    ]
                );
            }

            if ($requiresVerification) {
                try {
                    EmailVerificationService::getInstance()->sendVerificationMail((int) $userId);
                } catch (\Throwable $e) {
                    Logger::instance()->withChannel('auth.register')->warning(
                        'Bestätigungs-E-Mail konnte nach Registrierung nicht versendet werden.',
                        [
                            'user_id' => (int) $userId,
                            'exception' => $e::class,
                        ]
                    );
                }
            }

            // Zählt wie eine Reservierung: So verhält sich eine frisch registrierte Adresse bei weiteren
            // Registrierungen genauso wie eine schon länger vergebene (gleiche Grenze, gleiche Antworten).
            $this->claimRegistrationSlot($email);
            Hooks::doAction('user_registered', (int) $userId);
            return true;
        }

        // Ein gleichzeitiger Vorgang (zweite Registrierung, bestätigte Adressänderung) kann Adresse oder Namen
        // zwischen Prüfung und Einfügen belegt haben; der eindeutige Index lehnt dann ab. Die Antwort folgt
        // dem Ergebnis, nicht dem Zeitpunkt: belegte Adresse wie oben (keine Auskunft), belegter Name wie oben.
        $raceUserId = (int) $db->get_var(
            "SELECT id FROM {$db->getPrefix()}users WHERE email = ? LIMIT 1",
            [$email]
        );
        if ($raceUserId > 0) {
            if ($this->claimRegistrationSlot($email)) {
                $this->reserveRegistration($username, $email, $password);
            }
            $this->notifyExistingAccountOfRegistration($raceUserId, $email);

            return true;
        }
        if ((int) $db->get_var("SELECT COUNT(*) FROM {$db->getPrefix()}users WHERE username = ?", [$username]) > 0) {
            return 'Benutzername bereits vergeben.';
        }

        return 'Registrierung fehlgeschlagen.';
    }

    /**
     * true, wenn neue Registrierungen ihre E-Mail-Adresse bestätigen müssen
     * (Mitglieder → Einstellungen: „E-Mail-Verifizierung für neue Mitglieder erzwingen“).
     */
    public function isEmailVerificationRequired(): bool
    {
        try {
            return EmailVerificationService::getInstance()->isRequired();
        } catch (\Throwable) {
            return false;
        }
    }

    private function resolveRegistrationRole(Database $db): string
    {
        try {
            $configuredRole = (string)$db->get_var(
                "SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name = ? LIMIT 1",
                ['member_default_role']
            );

            return UserService::getInstance()->resolveRegistrationRole($configuredRole);
        } catch (\Throwable) {
            return 'member';
        }
    }

    /**
     * Eingegebenen Anmeldenamen normalisieren (Tags, Steuerzeichen, höchstens 254 Zeichen). Audit 4.3 REST-05 (4.3.3):
     * öffentlich, damit `user:unlock --ldap` den Namen wie die Anmeldung normalisiert.
     */
    public static function normalizeLoginIdentifier(string $value): string
    {
        $value = trim(\CMS\PlainText::stripTags($value));
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', '', $value) ?? '';

        return function_exists('mb_substr') ? mb_substr($value, 0, 254, 'UTF-8') : substr($value, 0, 254);
    }

    private function normalizeRegistrationUsername(mixed $value): string
    {
        $value = $this->normalizeScalarString($value, 80);
        $value = Security::sanitize($value, 'username');

        return $value !== '' ? $value : '';
    }

    private function normalizeDisplayName(mixed $value, string $fallback): string
    {
        $displayName = $this->normalizeScalarString($value, self::DISPLAY_NAME_MAX_LENGTH);
        $displayName = trim(\CMS\PlainText::stripTags($displayName));

        return $displayName !== '' ? $displayName : $fallback;
    }

    private function normalizeScalarString(mixed $value, int $maxLength): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $value = trim((string) $value);
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', '', $value) ?? '';

        return function_exists('mb_substr') ? mb_substr($value, 0, max(1, $maxLength), 'UTF-8') : substr($value, 0, max(1, $maxLength));
    }

    /**
     * Liefert die wirksame Passwort-Richtlinie als strukturierte Definition (konfigurierbar seit 4.1.0,
     * `PasswordPolicyService`; Standard = bisheriges Verhalten: 12 Zeichen, vier Zeichenklassen).
     *
     * @return array<string, mixed>
     */
    public static function getPasswordPolicyDefinition(): array
    {
        return PasswordPolicyService::getInstance()->evaluate('')['definition'];
    }

    /**
     * Bewertet ein Passwort gegen die wirksame Richtlinie; mit Benutzer-ID zusätzlich gegen die Passwort-Historie.
     *
     * @return array<string, mixed>
     */
    public static function evaluatePasswordPolicy(string $password, ?int $userId = null): array
    {
        return PasswordPolicyService::getInstance()->evaluate($password, $userId);
    }

    /**
     * M-18: Passwort-Richtlinie prüfen (Mindestlänge, Zeichenklassen; mit Benutzer-ID auch Wiederverwendung).
     *
     * @param  string   $password Das zu prüfende Passwort (Klartext).
     * @param  int|null $userId   Konto, dessen Historie geprüft wird (Änderung/Zurücksetzen); null bei Neuanlage.
     * @return true|string        true wenn gültig, Fehlermeldung sonst.
     */
    public static function validatePasswordPolicy(string $password, ?int $userId = null): true|string
    {
        return PasswordPolicyService::getInstance()->validate($password, $userId);
    }

    /**
     * Logout user
     */
    public function logout(): void
    {
        if (Http\ReadOnlyMode::active()) {
            return;
        }
        if (isset($_SESSION[Services\ViewAs\ViewAsService::SESSION_KEY])) {
            Services\ViewAs\ViewAsService::closeWithSession();
        }
        $this->clearDeviceCookie();
        $this->removeSessionRegistryEntry();

        // Clear session data
        $_SESSION = [];
        
        // Expire the session cookie
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(), '',
                time() - 42000,
                $params['path'], $params['domain'],
                $params['secure'], $params['httponly']
            );
        }
        
        // Destroy session
        session_destroy();
        $this->currentUser = null;
    }

    public function bindCurrentSessionToDeviceCookie(int $userId): void
    {
        if ($userId <= 0 || session_status() !== PHP_SESSION_ACTIVE || Http\ReadOnlyMode::active()) {
            return;
        }

        $sessionId = session_id();
        if ($sessionId === '') {
            return;
        }

        $issuedAt = time();
        $expiresAt = $issuedAt + self::DEVICE_COOKIE_TTL;
        $payload = implode('|', [
            (string)$userId,
            (string)$issuedAt,
            (string)$expiresAt,
            hash('sha256', $sessionId),
        ]);
        $signature = hash_hmac('sha256', $payload, $this->getDeviceCookieSigningKey());
        $cookieValue = rtrim(strtr(base64_encode($payload . '|' . $signature), '+/', '-_'), '=');

        $this->setDeviceCookie($cookieValue, $expiresAt);
    }
    
    /**
     * Check if user is logged in (static wrapper)
     */
    public static function isLoggedIn(): bool
    {
        return self::instance()->currentUser !== null;
    }
    
    /**
     * Check if current user has role (static wrapper)
     */
    public static function hasRole(string $role): bool
    {
        $instance = self::instance();
        if (!$instance->currentUser) {
            return false;
        }
        
        return $instance->currentUser->role === $role;
    }
    
    /**
     * Check if current user is admin (static wrapper)
     */
    public static function isAdmin(): bool
    {
        return self::hasRole('admin');
    }
    
    /**
     * Get current user (static wrapper)
     */
    public static function getCurrentUser(): ?object
    {
        return self::instance()->currentUser;
    }
    
    /**
     * Meldet einen API-Request per `Authorization: Bearer <JWT>` an (ohne Session).
     * Nur wenn JWT aktiviert ist, kein Session-Benutzer vorliegt, das Token gültig und kein
     * Refresh-Token ist und der Benutzer aktiv ist.
     */
    public function authenticateBearerToken(): bool
    {
        if ($this->currentUser !== null || !Services\JwtService::isApiAuthEnabled()) {
            return false;
        }

        $token = Services\JwtService::extractBearerToken();
        // Schlüssel der verwalteten API (4.4.0, V44-04) sind keine JWT und melden kein Konto an.
        if ($token === null || str_starts_with($token, Services\PublicApi\ApiClientService::KEY_PREFIX)) {
            return false;
        }

        $payload = Services\JwtService::getInstance()->validateToken($token);
        if ($payload === null || ($payload->type ?? '') === 'refresh' || !isset($payload->sub)) {
            return false;
        }

        if (self::isPreBindingApiToken($payload)) {
            // Tokens von vor 3.5.0 tragen keinen `pwf`-Claim (Folgeaudit SEC-30/OFFEN-19).
            if (!headers_sent()) {
                header('WWW-Authenticate: Bearer error="invalid_token", error_description="' . self::PRE_BINDING_TOKEN_HINT . '"');
            }
            return false;
        }

        $user = $this->getUserById((int) $payload->sub);
        if ($user === null || !self::matchesApiTokenBinding($user, $payload) || !self::apiTokenPoliciesAllow($user, $payload)) {
            return false;
        }

        unset($user->password_fingerprint);
        $this->currentUser = $user;
        $this->bearerAuthenticated = true;

        return true;
    }

    /**
     * Verwaltete API (4.4.0, V44-04): Eine zufällig mitgesendete Browser-Anmeldung zählt für diese Anfrage nicht. Die Sitzung selbst
     * bleibt unverändert, sie ist vorher schon geschrieben.
     */
    public function ignoreSessionForRequest(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SESSION = [];
        $this->currentUser = null;
        $this->bearerAuthenticated = false;
    }

    public function isBearerAuthenticated(): bool
    {
        return $this->bearerAuthenticated;
    }

    /**
     * Prüft, ob eine Benutzer-ID zu einem aktiven Konto gehört (für Refresh-Tokens).
     */
    public function isActiveUserId(int $userId): bool
    {
        return $userId > 0 && $this->getUserById($userId) !== null;
    }

    /**
     * Bindungswert (`pwf`-Claim) für API-Tokens: leitet sich aus dem Passwort-Hash ab.
     * Nach Passwortänderung oder -reset passen ausgestellte Access- und Refresh-Tokens
     * nicht mehr und werden abgelehnt. `null`, wenn das Konto nicht aktiv ist.
     */
    public function apiTokenBinding(int $userId): ?string
    {
        $user = $userId > 0 ? $this->getUserById($userId) : null;
        if ($user === null) {
            return null;
        }

        $fingerprint = (string) ($user->password_fingerprint ?? '');

        return $fingerprint === '' ? null : substr($fingerprint, 0, 32);
    }

    /**
     * Prüft ein Refresh-/Access-Token-Payload gegen das aktive Konto (Status + Passwort-Bindung).
     */
    public function isValidApiTokenSubject(object $payload): bool
    {
        $userId = (int) ($payload->sub ?? 0);
        $user = $userId > 0 ? $this->getUserById($userId) : null;

        return $user !== null && self::matchesApiTokenBinding($user, $payload) && self::apiTokenPoliciesAllow($user, $payload);
    }

    /**
     * Herkunfts-Claims für API-Tokens aus der laufenden Sitzung (SEC-410-09): `sso` = Sitzung über Microsoft begonnen,
     * `smfa` = MFA-Nachweis aus dem Entra-Token. Werden beim Refresh übernommen.
     *
     * @return array<string, int>
     */
    public static function apiTokenOriginClaims(int $userId): array
    {
        $claims = [];
        if ($userId > 0 && (int) ($_SESSION[\CMS\Auth\SSO\EntraSsoService::SESSION_SSO_USER] ?? 0) === $userId) {
            $claims['sso'] = 1;
        }
        if ($userId > 0 && (int) ($_SESSION[Services\Security\MfaEnforcementService::SESSION_SSO_MFA] ?? 0) === $userId) {
            $claims['smfa'] = 1;
        }

        return $claims;
    }

    /**
     * SEC-410-09: Kontoregeln, die nach der Ausstellung eines API-Tokens eingeschaltet werden können, gelten auch für
     * Bearer-Anfragen und Refresh: Sperre „Lokale Anmeldung“, MFA-Zwang ohne Faktor, abgelaufenes Passwort. Wie bei
     * Sitzungen gilt: Lesefehler sperren niemanden aus.
     */
    private static function apiTokenPoliciesAllow(object $user, object $payload): bool
    {
        $userId = (int) ($user->id ?? 0);
        $role = (string) ($user->role ?? '');
        $viaSso = !empty($payload->sso);

        try {
            $mode = Services\SettingsService::getInstance()->getString(
                \CMS\Auth\SSO\EntraSettings::GROUP,
                \CMS\Auth\SSO\EntraSettings::ENFORCED_LOCAL_LOGIN_KEY,
                \CMS\Auth\SSO\EntraSettings::LOCAL_LOGIN_ALL
            );
            if (!\CMS\Auth\SSO\EntraSettings::sessionMayContinue(
                $userId,
                $role,
                $mode,
                $viaSso ? [\CMS\Auth\SSO\EntraSsoService::SESSION_SSO_USER => $userId] : [],
                static fn (int $id): bool => \CMS\Auth\SSO\EntraSsoService::getInstance()->isLinked($id)
            )) {
                return false;
            }
        } catch (\Throwable) {
        }

        try {
            $mfa = Services\Security\MfaEnforcementService::getInstance();
            if (empty($payload->smfa) && $mfa->isRequiredFor($user) && !$mfa->hasRecognisedFactor($userId)) {
                return false;
            }
        } catch (\Throwable) {
        }

        try {
            if (!$viaSso && PasswordPolicyService::getInstance()->isExpired($userId)) {
                return false;
            }
        } catch (\Throwable) {
        }

        return true;
    }

    /**
     * Hinweis für API-Clients mit Tokens ohne Passwort-Bindung (ASCII, da auch als HTTP-Header genutzt).
     */
    public const PRE_BINDING_TOKEN_HINT = 'Token issued before 365CMS 3.5.0 without password binding; request a new token via POST /api/v1/auth/token';

    /**
     * Gültig signiertes Token ohne `pwf`-Claim, also vor 3.5.0 ausgestellt.
     */
    public static function isPreBindingApiToken(object $payload): bool
    {
        return !isset($payload->pwf) || !is_string($payload->pwf) || $payload->pwf === '';
    }

    private static function matchesApiTokenBinding(object $user, object $payload): bool
    {
        $expected = substr((string) ($user->password_fingerprint ?? ''), 0, 32);
        $given = is_string($payload->pwf ?? null) ? $payload->pwf : '';

        return $expected !== '' && $given !== '' && hash_equals($expected, $given);
    }

    /**
     * Get user by ID
     */
    private function getUserById(int $id): ?object
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $stmt = $db->prepare(
            "SELECT u.id, u.username, u.email, u.display_name, u.role, u.status, u.password, tv.meta_value AS auth_token_version
             FROM {$prefix}users u
             LEFT JOIN {$prefix}user_meta tv ON tv.user_id = u.id AND tv.meta_key = ?
             WHERE u.id = ? AND u.status = 'active' LIMIT 1"
        );
        $stmt->execute([self::TOKEN_VERSION_META_KEY, $id]);

        $user = $stmt->fetch() ?: null;
        if (is_object($user)) {
            // Der Hash selbst verlässt diese Methode nicht.
            $user->password_fingerprint = self::passwordFingerprint(
                (string) ($user->password ?? ''),
                self::normalizeTokenVersion($user->auth_token_version ?? null)
            );
            unset($user->password, $user->auth_token_version);
        }

        return $user;
    }
    
    /**
     * Wartezeit vor der Passwortprüfung nach wiederholten Fehlversuchen für ein Konto:
     * die ersten fünf Versuche ohne Verzögerung, danach 1, 2, 4, 8, 16 und höchstens 30 Sekunden.
     */
    public static function accountFailureDelaySeconds(int $failures): int
    {
        if ($failures < self::ACCOUNT_FAILURE_FREE_ATTEMPTS) {
            return 0;
        }

        return min(self::ACCOUNT_FAILURE_MAX_DELAY, 2 ** min(5, $failures - self::ACCOUNT_FAILURE_FREE_ATTEMPTS));
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, blocking:4): Entscheidet über eine Wartefreigabe je Konto, ohne den Request
     * schlafen zu lassen. Ohne gültige Freigabe beginnt die Wartezeit jetzt (not_before = jetzt + Verzögerung),
     * ein früherer Versuch verschiebt sie nicht. Nach Ablauf gilt die Freigabe einmalig ACCOUNT_DELAY_TICKET_TTL
     * Sekunden lang für genau eine Passwortprüfung. Das entspricht der bisherigen Wartezeit vor der Prüfung.
     *
     * @return array{allow:bool,not_before:?int,wait:int}
     */
    public static function resolveAccountDelayTicket(?int $notBefore, int $now, int $delay, int $ticketTtl = self::ACCOUNT_DELAY_TICKET_TTL): array
    {
        if ($delay <= 0) {
            return ['allow' => true, 'not_before' => null, 'wait' => 0];
        }

        if ($notBefore !== null && $now >= $notBefore && $now <= $notBefore + $ticketTtl) {
            return ['allow' => true, 'not_before' => null, 'wait' => 0];
        }

        if ($notBefore === null || $now > $notBefore + $ticketTtl) {
            $notBefore = $now + $delay;
        }

        return ['allow' => false, 'not_before' => $notBefore, 'wait' => max(1, $notBefore - $now)];
    }

    /**
     * Wartezeit nach wiederholten Fehlversuchen für ein Konto. Liefert null, wenn die Passwortprüfung jetzt
     * laufen darf, sonst die Meldung mit der verbleibenden Wartezeit.
     */
    private function delayRepeatedAccountFailures(string $accountKey, string $loginIdentifier, ?string $secondKey = null): ?string
    {
        $failures = Security::countDbIdentifierAttempts($accountKey, self::ACCOUNT_FAILURE_ACTION, self::ACCOUNT_FAILURE_WINDOW);
        if ($secondKey !== null) {
            $failures = max($failures, Security::countDbIdentifierAttempts($secondKey, self::ACCOUNT_FAILURE_ACTION, self::ACCOUNT_FAILURE_WINDOW));
        }
        $delay = self::accountFailureDelaySeconds($failures);
        if ($delay <= 0) {
            return null;
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            // Ohne Session lässt sich keine Freigabe merken: bisheriges Verhalten (Wartezeit vor der Prüfung).
            if (function_exists('cms_log')) {
                cms_log('notice', "Login um {$delay} s verzögert: {$failures} Fehlversuche für '{$loginIdentifier}' in 15 Minuten", [
                    'category' => 'auth',
                    'username' => $loginIdentifier,
                ]);
            }

            sleep($delay);

            return null;
        }

        $now = time();
        $ticketId = hash('sha256', $accountKey);
        $tickets = is_array($_SESSION[self::ACCOUNT_DELAY_SESSION_KEY] ?? null) ? $_SESSION[self::ACCOUNT_DELAY_SESSION_KEY] : [];
        $tickets = array_filter(
            $tickets,
            static fn (mixed $notBefore): bool => is_int($notBefore) && $now <= $notBefore + self::ACCOUNT_DELAY_TICKET_TTL
        );
        $current = isset($tickets[$ticketId]) ? (int) $tickets[$ticketId] : null;
        $decision = self::resolveAccountDelayTicket($current, $now, $delay);

        if ($decision['allow']) {
            unset($tickets[$ticketId]);
        } else {
            $tickets[$ticketId] = (int) $decision['not_before'];
            if (count($tickets) > self::ACCOUNT_DELAY_TICKET_LIMIT) {
                asort($tickets);
                $tickets = array_slice($tickets, -self::ACCOUNT_DELAY_TICKET_LIMIT, null, true);
            }
        }

        if ($tickets === []) {
            unset($_SESSION[self::ACCOUNT_DELAY_SESSION_KEY]);
        } else {
            $_SESSION[self::ACCOUNT_DELAY_SESSION_KEY] = $tickets;
        }

        if ($decision['allow']) {
            return null;
        }

        $wait = (int) $decision['wait'];
        if ($current === null && function_exists('cms_log')) {
            cms_log('notice', "Login um {$delay} s verzögert: {$failures} Fehlversuche für '{$loginIdentifier}' in 15 Minuten", [
                'category' => 'auth',
                'username' => $loginIdentifier,
            ]);
        }

        return 'Zu viele fehlgeschlagene Anmeldeversuche. Bitte versuchen Sie es in ' . $wait
            . ($wait === 1 ? ' Sekunde' : ' Sekunden') . ' erneut.';
    }

    private function recordAccountLoginFailure(string $accountKey): void
    {
        Security::recordDbRateLimitAttempt(Security::getClientIp(), self::ACCOUNT_FAILURE_ACTION, $accountKey);
    }

    private function clearAccountLoginFailures(string $accountKey): void
    {
        try {
            $db = Database::instance();
            $db->execute(
                "DELETE FROM {$db->getPrefix()}login_attempts WHERE username = ? AND action = ?",
                [Security::normalizeRateLimitIdentifier($accountKey), self::ACCOUNT_FAILURE_ACTION]
            );
        } catch (\Throwable) {
        }
    }

    private function registrationReservationKey(string $username): string
    {
        return 'regname:' . mb_strtolower($username, 'UTF-8');
    }

    /**
     * Kennung für „diese Zugangsdaten wurden bei einer reservierten Registrierung gewählt“. Kein
     * Passwort-Hash zum Anmelden: ein mit dem Server-Schlüssel gebildeter, gekürzter HMAC, der nur die
     * Antwort des Logins angleicht und mit der Reservierung verfällt.
     */
    private function registrationCredentialKey(string $loginIdentifier, string $password): string
    {
        $material = mb_strtolower($loginIdentifier, 'UTF-8') . "\n" . $password;

        return 'regpw:' . substr(hash_hmac('sha256', $material, $this->getDeviceCookieSigningKey()), 0, 54);
    }

    /**
     * Belegt einen der REGISTRATION_RESERVED_LIMIT_PER_EMAIL Plätze der Adresse; false, wenn alle belegt sind.
     */
    private function claimRegistrationSlot(string $email): bool
    {
        $identifier = 'regmail:' . mb_strtolower($email, 'UTF-8');
        if (!Security::checkDbIdentifierRateLimit(
            $identifier,
            self::REGISTRATION_RESERVED_ACTION,
            self::REGISTRATION_RESERVED_LIMIT_PER_EMAIL,
            self::REGISTRATION_RESERVED_WINDOW
        )) {
            return false;
        }
        Security::recordDbRateLimitAttempt(Security::getClientIp(), self::REGISTRATION_RESERVED_ACTION, $identifier);

        return true;
    }

    private function reserveRegistration(string $username, string $email, string $password): void
    {
        $clientIp = Security::getClientIp();
        Security::recordDbRateLimitAttempt($clientIp, self::REGISTRATION_RESERVED_ACTION, $this->registrationReservationKey($username));
        // Anmelden ist mit Benutzername oder E-Mail-Adresse möglich – beide Kombinationen merken.
        Security::recordDbRateLimitAttempt($clientIp, self::REGISTRATION_RESERVED_ACTION, $this->registrationCredentialKey($username, $password));
        Security::recordDbRateLimitAttempt($clientIp, self::REGISTRATION_RESERVED_ACTION, $this->registrationCredentialKey($email, $password));
    }

    private function isRegistrationUsernameReserved(string $username): bool
    {
        return Security::countDbIdentifierAttempts(
            $this->registrationReservationKey($username),
            self::REGISTRATION_RESERVED_ACTION,
            self::REGISTRATION_RESERVED_WINDOW
        ) > 0;
    }

    /**
     * Nur mit Verifizierungspflicht: Ohne sie meldete sich ein echtes neues Konto sofort an, eine
     * gleichlautende Antwort für die Reservierung gibt es dann nicht (dokumentiertes Restrisiko).
     */
    private function isReservedRegistrationLogin(string $loginIdentifier, string $password): bool
    {
        if (!$this->isEmailVerificationRequired()) {
            return false;
        }

        // Dieselben Schreibweisen wie beim Passwort eines echten Kontos, sonst verriete die Antwort vorhandene Adressen.
        return array_any(
            array_filter([$password, self::trimmedPassword($password)], is_string(...)),
            fn (string $candidate): bool => Security::countDbIdentifierAttempts(
                $this->registrationCredentialKey($loginIdentifier, $candidate),
                self::REGISTRATION_RESERVED_ACTION,
                self::REGISTRATION_RESERVED_WINDOW
            ) > 0
        );
    }

    /**
     * Passwort aus einem Formular (4.4.6): unverändert, auch mit Leerzeichen am Rand. Kein Text, länger als 4096 Zeichen oder mit
     * Nullbyte (bcrypt lehnt es ab): leer, also abgewiesen statt still gekürzt.
     */
    public static function passwordInput(mixed $value): string
    {
        return is_string($value) && mb_strlen($value, 'UTF-8') <= 4096 && !str_contains($value, "\0") ? $value : '';
    }

    /**
     * Bis 4.4.5 kürzten Anmeldung, Registrierung und Zurücksetzen das Passwort um Leerraum am Rand und Steuerzeichen. Solche
     * Konten bleiben mit ihrer gewohnten Eingabe nutzbar. null, wenn die Kürzung nichts ändert.
     */
    private static function trimmedPassword(string $password): ?string
    {
        $trimmed = preg_replace('/[\x00-\x1F\x7F]+/u', '', trim($password)) ?? '';

        return $trimmed !== '' && $trimmed !== $password ? $trimmed : null;
    }

    /** Welche Schreibweise des Passworts passt zum Hash: die Eingabe oder die früher gekürzte? null: keine. */
    private static function matchingPassword(string $password, string $hash): ?string
    {
        $trimmed = self::trimmedPassword($password);

        return match (true) {
            Security::verifyPassword($password, $hash) => $password,
            $trimmed !== null && Security::verifyPassword($trimmed, $hash) => $trimmed,
            default => null,
        };
    }

    /**
     * Hinweis an den Inhaber einer bereits registrierten Adresse (Folgeaudit OFFEN-24), höchstens
     * REGISTRATION_NOTICE_LIMIT Mails je Adresse und Stunde.
     */
    private function notifyExistingAccountOfRegistration(int $userId, string $email): void
    {
        $identifier = 'regnotice:' . strtolower($email);
        if (!Security::checkDbIdentifierRateLimit($identifier, 'register_existing', self::REGISTRATION_NOTICE_LIMIT, self::REGISTRATION_NOTICE_WINDOW)) {
            return;
        }
        Security::recordDbRateLimitAttempt(Security::getClientIp(), 'register_existing', $identifier);

        $siteName = defined('SITE_NAME') ? (string) SITE_NAME : '365CMS';
        $loginUrl = '';
        $forgotUrl = '';
        try {
            $authPages = Services\CmsAuthPageService::getInstance();
            $loginUrl = $authPages->getPublicUrl('login');
            $forgotUrl = $authPages->getPublicUrl('forgot-password');
        } catch (\Throwable) {
        }

        $body = "Hallo,\n\n"
            . "soeben wurde versucht, mit dieser E-Mail-Adresse ein neues Konto bei {$siteName} anzulegen. "
            . "Für diese Adresse besteht bereits ein Konto, deshalb wurde kein weiteres angelegt.\n\n"
            . "Warst du das? Dann melde dich mit deinem bestehenden Konto an"
            . ($loginUrl !== '' ? ":\n{$loginUrl}\n" : ".\n")
            . 'Passwort vergessen? Du kannst es hier zurücksetzen'
            . ($forgotUrl !== '' ? ":\n{$forgotUrl}\n\n" : ".\n\n")
            . "Warst du das nicht, kannst du diese E-Mail ignorieren. An deinem Konto wurde nichts geändert.\n\n"
            . "Viele Grüße\n{$siteName}";

        $sent = false;
        try {
            $sent = function_exists('cms_mail')
                && \cms_mail($email, '[' . $siteName . '] Registrierungsversuch mit deiner E-Mail-Adresse', $body, ['Content-Type' => 'text/plain; charset=UTF-8']);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('auth.register')->warning('Hinweis an bestehendes Konto konnte nicht versendet werden.', [
                'user_id' => $userId,
                'exception' => $e::class,
            ]);
        }

        AuditLogger::instance()->log(
            AuditLogger::CAT_SECURITY,
            'register_existing_email',
            'Registrierung mit bereits verwendeter E-Mail-Adresse; Inhaber benachrichtigt.',
            'user',
            $userId,
            ['notice_sent' => $sent],
            'info'
        );
    }

    /**
     * Erneute Bestätigung mit dem aktuellen Passwort für sicherheitskritische Änderungen
     * (MFA deaktivieren, Backup-Codes erneuern, Passkey hinzufügen, E-Mail ändern).
     * Fehlversuche zählen je IP (10 in 15 Minuten), damit eine übernommene Sitzung das
     * Passwort nicht durchprobieren kann.
     */
    public function verifyCurrentPassword(int $userId, string $password): bool|string
    {
        // 4.4.6: Dieselbe Eingaberegel wie bei der Anmeldung. Ein Nullbyte ließe sonst nur die Anfrage an das Verzeichnis scheitern.
        $password = self::passwordInput($password);
        if ($userId <= 0 || $password === '') {
            return 'Bitte das aktuelle Passwort eingeben.';
        }

        // Audit 4.2.0 (AP-01.2): Versuch vor der Prüfung eintragen, damit gleichzeitige Anfragen das Limit nicht gemeinsam überschreiten.
        $clientIp = Security::getClientIp();
        $reauthKey = 'user:' . $userId;
        Security::recordDbRateLimitAttempt($clientIp, 'reauth', $reauthKey);
        if (!Security::checkDbRateLimit($clientIp, 'reauth', 10 + 1, 900)) {
            Security::releaseDbRateLimitAttempt($clientIp, 'reauth', $reauthKey);
            return 'Zu viele Fehlversuche. Bitte in einigen Minuten erneut versuchen.';
        }

        $db = Database::instance();
        $hash = (string)($db->get_var("SELECT password FROM {$db->getPrefix()}users WHERE id = ? LIMIT 1", [$userId]) ?? '');
        if ($hash !== '' && self::matchingPassword($password, $hash) !== null) {
            Security::releaseDbRateLimitAttempt($clientIp, 'reauth', $reauthKey);
            return true;
        }

        // 4.4.6: Konten mit Firmenanmeldung haben lokal nur ein Zufallspasswort; es gilt das Passwort im Verzeichnis.
        $directoryResult = $this->verifyDirectoryPassword($userId, $password, $clientIp);
        // Ein Ausfall des Verzeichnisses zählt nur dann nicht, wenn es allein das Passwort verwaltet. Admins haben daneben ein lokales
        // Notfallpasswort; es wurde gerade falsch eingegeben und ließe sich sonst unbegrenzt durchprobieren.
        $uncounted = $directoryResult === \CMS\Auth\AuthManager::LDAP_UNAVAILABLE_MESSAGE && \CMS\Auth\AuthManager::instance()->isDirectoryManaged($userId);
        if ($directoryResult === true || $uncounted) {
            Security::releaseDbRateLimitAttempt($clientIp, 'reauth', $reauthKey);

            return $directoryResult;
        }

        AuditLogger::instance()->log(
            AuditLogger::CAT_SECURITY,
            'reauth_failed',
            'Passwortbestätigung fehlgeschlagen.',
            'user',
            $userId,
            [],
            'warning'
        );

        return $directoryResult ?? 'Das aktuelle Passwort ist nicht korrekt.';
    }

    /**
     * Passwortabfrage eines Verzeichniskontos (4.4.6): Bind mit dem Eintrag, der diesem Konto zugeordnet ist, mit derselben
     * Sperre je Verzeichniskonto wie die Anmeldung. null: Konto ohne Verzeichniszuordnung oder LDAP nicht eingerichtet.
     */
    private function verifyDirectoryPassword(int $userId, string $password, string $clientIp): bool|string|null
    {
        $authManager = \CMS\Auth\AuthManager::instance();
        $binding = $authManager->directoryBinding($userId);
        if ($binding === null) {
            return null;
        }

        $lockKey = null;
        $threshold = \CMS\Auth\LDAP\LdapAuthProvider::lockoutThreshold();
        $guard = $threshold > 0
            ? $this->ldapAccountLockGuard($clientIp, '', $threshold, \CMS\Auth\LDAP\LdapAuthProvider::lockoutWindow(), $lockKey)
            : null;
        $ldap = $authManager->ldap();
        $valid = $ldap->verifyLinkedPassword($binding['dn'], $binding['guid'], $password, $guard);
        $this->settleLdapAccountLock($lockKey, $clientIp, $ldap->lastFailure());

        return $valid ? true : match ($ldap->lastFailure()) {
            \CMS\Auth\LDAP\LdapAuthProvider::FAILURE_CREDENTIALS => 'Das Passwort ist nicht korrekt. Gib das Passwort deines Firmenkontos ein.',
            \CMS\Auth\LDAP\LdapAuthProvider::FAILURE_LOCKED => \CMS\Auth\AuthManager::LDAP_LOCKED_MESSAGE,
            default => \CMS\Auth\AuthManager::LDAP_UNAVAILABLE_MESSAGE,
        };
    }

    // ── H-02: TOTP / MFA ─────────────────────────────────────────────────────
    // Einzige Implementierung ist TotpAdapter (verschlüsselte Secrets, Audit-Log, Backup-Codes).

    /**
     * Prüft, ob TOTP für den Nutzer aktiv ist (user_meta mfa_enabled). Ob eine Anmeldung einen zweiten Schritt braucht,
     * entscheidet {@see requiresSecondFactor()} (TOTP oder Passkey).
     */
    public function isMfaEnabled(int $userId): bool
    {
        return TotpAdapter::instance()->isEnabled($userId);
    }

    /**
     * Audit 4.3.6 AUTH-01: Braucht eine Anmeldung per Passwort, LDAP, Entra ohne MFA-Nachweis oder Passkey ohne User
     * Verification einen zweiten Schritt? Ja, sobald das Konto einen anerkannten dauerhaften Faktor hat: aktives TOTP oder
     * einen Passkey mit User Verification (`user_verified = 1`, wie beim MFA-Zwang). Den Passkey fragt `/mfa-challenge` dann
     * als WebAuthn-Assertion ab (nur Passkeys dieses Kontos, User Verification Pflicht).
     */
    public function requiresSecondFactor(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        return $this->isMfaEnabled($userId)
            || \CMS\Auth\Passkey\WebAuthnAdapter::instance()->countUserVerifiedCredentials($userId) > 0;
    }

    /**
     * Startet die ausstehende Zwei-Faktor-Prüfung (`/mfa-challenge`) nach bestandenem erstem Faktor. Ein älteres SSO-Merkmal
     * und eine alte Passkey-Challenge der Abfrage verfallen; der Entra-Weg setzt sein Merkmal danach selbst.
     */
    public function beginPendingSecondFactor(int $userId, bool $remember): void
    {
        $_SESSION['mfa_pending_user_id'] = $userId;
        $_SESSION['mfa_pending_remember'] = $remember ? '1' : '0';
        $_SESSION['mfa_pending_since'] = time();
        $_SESSION['mfa_failed_attempts'] = 0;
        unset(
            $_SESSION[\CMS\Auth\SSO\EntraSsoService::SESSION_SSO_PENDING],
            $_SESSION[self::SESSION_MFA_PASSKEY_CHALLENGE],
            $_SESSION[self::SESSION_MFA_PASSKEY_CHALLENGE_AT]
        );
    }

    /**
     * Beginnt den MFA-Einrichtungsflow: erzeugt ein neues TOTP-Secret,
     * speichert es verschlüsselt als "pending" und gibt die Setup-Daten zurück.
     * `$resumeSecret` führt eine begonnene Einrichtung weiter, solange dieses Secret noch aussteht (4.4.6).
     *
     * @return array{secret: string, qr_url: string, otp_uri: string, qr_data_uri: string}
     */
    public function setupMfaSecret(int $userId, string $resumeSecret = ''): array
    {
        $user  = $this->getUserById($userId);
        $label = $user ? $user->email : (string)$userId;

        return TotpAdapter::instance()->resumeSetup($userId, $label, $resumeSecret)
            ?? TotpAdapter::instance()->startSetup($userId, $label);
    }

    /**
     * Bestätigt die MFA-Einrichtung mit dem ersten TOTP-Code. Ein aktiver Authenticator
     * wird nie überschrieben; mit $expectedSecret nur das in dieser Sitzung angezeigte Secret.
     */
    public function confirmMfaSetup(int $userId, string $code, ?string $expectedSecret = null): bool
    {
        return TotpAdapter::instance()->confirmSetup($userId, $code, $expectedSecret);
    }

    /**
     * Verifiziert einen TOTP-Code gegen das gespeicherte Secret.
     */
    public function verifyMfaCode(int $userId, string $code): bool
    {
        return TotpAdapter::instance()->verifyCode($userId, $code);
    }

    /**
     * Deaktiviert MFA (Secrets, Status und Backup-Codes).
     */
    public function disableMfa(int $userId): void
    {
        TotpAdapter::instance()->disable($userId);
    }

    private function hasValidDeviceCookie(int $userId): bool
    {
        $rawCookie = trim((string)($_COOKIE[self::DEVICE_COOKIE_NAME] ?? ''));
        if ($rawCookie === '' || session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }

        $normalizedCookie = strtr($rawCookie, '-_', '+/');
        $padding = strlen($normalizedCookie) % 4;
        if ($padding !== 0) {
            $normalizedCookie .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode($normalizedCookie, true);
        if (!is_string($decoded) || $decoded === '') {
            return false;
        }

        $parts = explode('|', $decoded);
        if (count($parts) !== 5) {
            return false;
        }

        [$cookieUserId, $issuedAt, $expiresAt, $sessionHash, $signature] = $parts;
        $payload = implode('|', [$cookieUserId, $issuedAt, $expiresAt, $sessionHash]);
        $expectedSignature = hash_hmac('sha256', $payload, $this->getDeviceCookieSigningKey());

        if (!hash_equals($expectedSignature, $signature)) {
            return false;
        }

        $now = time();
        if ((int)$cookieUserId !== $userId || (int)$expiresAt < $now || (int)$issuedAt > $now) {
            return false;
        }

        $sessionId = session_id();
        if ($sessionId === '') {
            return false;
        }

        return hash_equals($sessionHash, hash('sha256', $sessionId));
    }

    private function getDeviceCookieSigningKey(): string
    {
        foreach (['JWT_SECRET', 'SECURE_AUTH_KEY', 'AUTH_KEY'] as $constant) {
            $secret = $this->getConfiguredSecret($constant);
            if ($secret !== '') {
                return $secret;
            }
        }

        return hash('sha256', __FILE__ . PHP_VERSION);
    }

    private function getConfiguredSecret(string $constant): string
    {
        if (!defined($constant)) {
            return '';
        }

        $value = trim((string) constant($constant));
        if ($value === '' || str_contains($value, 'REPLACE_VIA_INSTALLER') || str_contains($value, 'YOUR_')) {
            return '';
        }

        return $value;
    }

    private function setDeviceCookie(string $value, int $expiresAt): void
    {
        $params = session_get_cookie_params();
        $cookieDomain = $this->resolveCookieDomain((string)($params['domain'] ?? ''));
        setcookie(self::DEVICE_COOKIE_NAME, $value, [
            'expires' => $expiresAt,
            'path' => $params['path'] ?? '/',
            'domain' => $cookieDomain,
            'secure' => (bool)($params['secure'] ?? false),
            'httponly' => true,
            'samesite' => (string)($params['samesite'] ?? 'Strict'),
        ]);
        $_COOKIE[self::DEVICE_COOKIE_NAME] = $value;
    }

    private function clearDeviceCookie(): void
    {
        $params = session_get_cookie_params();
        $cookieDomain = $this->resolveCookieDomain((string)($params['domain'] ?? ''));
        setcookie(self::DEVICE_COOKIE_NAME, '', [
            'expires' => time() - 42000,
            'path' => $params['path'] ?? '/',
            'domain' => $cookieDomain,
            'secure' => (bool)($params['secure'] ?? false),
            'httponly' => true,
            'samesite' => (string)($params['samesite'] ?? 'Strict'),
        ]);
        unset($_COOKIE[self::DEVICE_COOKIE_NAME]);
    }

    private function resolveCookieDomain(string $configuredDomain = ''): string
    {
        $domain = strtolower(trim($configuredDomain));
        if ($domain !== '') {
            return ltrim($domain, '.');
        }

        return '';
    }

    /**
     * session_regenerate_id() sendet ein Cookie ohne Ablauf. „Angemeldet bleiben“ gilt weiter, aber nur für die Zeit, die der
     * Server der Sitzung noch lässt (4.4.6).
     */
    private function keepRememberedCookie(string $role, int $sessionStart): void
    {
        $remaining = $sessionStart + $this->getConfiguredSessionLifetime($role) - time();
        if (!empty($_SESSION['auth_remember']) && $remaining > 0 && !headers_sent()) {
            $this->refreshSessionCookie($role, true, $remaining);
        }
    }

    private function refreshSessionCookie(string $role, bool $remember, ?int $lifetime = null): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE || ini_get('session.use_cookies') === '0') {
            return;
        }

        $params = session_get_cookie_params();
        $cookieLifetime = 0;

        if ($remember) {
            $cookieLifetime = $lifetime ?? $this->getConfiguredSessionLifetime($role);
        }

        setcookie(session_name(), session_id(), [
            'expires' => $cookieLifetime > 0 ? time() + $cookieLifetime : 0,
            'path' => $params['path'] ?? '/',
            'domain' => $params['domain'] ?? '',
            'secure' => (bool) ($params['secure'] ?? false),
            'httponly' => (bool) ($params['httponly'] ?? true),
            'samesite' => (string) ($params['samesite'] ?? 'Strict'),
        ]);
    }

    private function completeAuthenticatedSession(object $user, bool $remember): void
    {
        $fingerprint = $this->loadPasswordFingerprint((int) $user->id);
        unset($user->password, $user->password_fingerprint);

        session_regenerate_id(true);
        $_SESSION['auth_password_fingerprint'] = $fingerprint;
        $_SESSION['user_id'] = $user->id;
        $_SESSION['user_role'] = $user->role;
        $_SESSION['session_start_time'] = time();
        $_SESSION['auth_remember'] = $remember;
        $this->touchSessionRegistry((int) $user->id, $this->getConfiguredSessionLifetime((string) ($user->role ?? 'member')), time(), true);
        unset($_SESSION['mfa_pending_user_id'], $_SESSION['mfa_pending_remember'], $_SESSION['mfa_pending_since'], $_SESSION['mfa_failed_attempts']);
        unset($_SESSION[self::SESSION_MFA_PASSKEY_CHALLENGE], $_SESSION[self::SESSION_MFA_PASSKEY_CHALLENGE_AT]);
        // 4.1.0 (1c): SSO-Merkmale gelten nur für die Anmeldung, die sie gesetzt hat (EntraSsoService setzt sie danach neu).
        unset($_SESSION['auth_sso_mfa_user_id'], $_SESSION['auth_sso_user_id'], $_SESSION['auth_sso_at'], $_SESSION['auth_sso_mfa_pending_user_id']);

        $this->refreshSessionCookie((string) ($user->role ?? 'member'), $remember);
        $this->bindCurrentSessionToDeviceCookie((int)$user->id);

        Database::instance()->update('users', ['last_login' => date('Y-m-d H:i:s')], ['id' => $user->id]);
        $this->currentUser = $user;
        Services\Security\KnownDeviceService::getInstance()->recordLogin((int) $user->id, (string) ($user->role ?? 'member'));
    }

    private function getConfiguredSessionLifetime(string $role): int
    {
        $lifetimes = $this->getConfiguredSessionLifetimes();

        return $role === 'admin'
            ? $lifetimes['admin']
            : $lifetimes['member'];
    }

    /** @return array{admin:int,member:int} */
    private function getConfiguredSessionLifetimes(): array
    {
        if ($this->sessionLifetimes !== null) {
            return $this->sessionLifetimes;
        }

        $lifetimes = [
            'admin' => self::DEFAULT_SESSION_LIFETIME_ADMIN,
            'member' => self::DEFAULT_SESSION_LIFETIME_MEMBER,
        ];

        try {
            $db = Database::instance();
            $rows = $db->get_results(
                "SELECT option_name, option_value FROM {$db->getPrefix()}settings WHERE option_name IN (?, ?)",
                [self::SESSION_LIFETIME_OPTION_ADMIN, self::SESSION_LIFETIME_OPTION_MEMBER]
            );

            foreach ($rows as $row) {
                $optionName = (string)($row->option_name ?? '');
                $optionValue = (int)($row->option_value ?? 0);

                if ($optionName === self::SESSION_LIFETIME_OPTION_ADMIN) {
                    $lifetimes['admin'] = max(300, min(604800, $optionValue));
                    continue;
                }

                if ($optionName === self::SESSION_LIFETIME_OPTION_MEMBER) {
                    $lifetimes['member'] = max(300, min(31536000, $optionValue));
                }
            }
        } catch (\Throwable) {
        }

        $this->sessionLifetimes = $lifetimes;

        return $this->sessionLifetimes;
    }
}
