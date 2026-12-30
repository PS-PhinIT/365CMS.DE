<?php
/**
 * AuthManager – Zentraler Authentifizierungs-Dispatcher
 *
 * Koordiniert die verschiedenen Auth-Provider:
 *  - Session-basiert (Standard via CMS\Auth)
 *  - Passkey / WebAuthn (via WebAuthnAdapter)
 *  - LDAP (via LdapAuthProvider)
 *  - MFA: TOTP + Backup-Codes
 *  - JWT für API-Authentifizierung (via JwtService)
 *
 * @package CMSv2\Core\Auth
 */

declare(strict_types=1);

namespace CMS\Auth;

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Auth\MFA\TotpAdapter;
use CMS\Auth\MFA\BackupCodesManager;
use CMS\Auth\Passkey\WebAuthnAdapter;
use CMS\Auth\LDAP\LdapAuthProvider;
use CMS\Auth\SSO\EntraSsoService;
use CMS\AuditLogger;
use CMS\Database;
use CMS\Security;

final class AuthManager
{
    /** Sekunden, die ein akzeptierter TOTP-Code gesperrt bleibt (Prüffenster ±1 Schritt plus Puffer). */
    private const TOTP_REPLAY_WINDOW = 120;

    private const PASSKEY_MAX_ATTEMPTS_PER_IP = 20;
    private const PASSKEY_IP_WINDOW = 900;
    private const PASSKEY_FAILED_MESSAGE = 'Die Anmeldung mit dem Passkey ist fehlgeschlagen. Bitte erneut versuchen.';

    /** Audit 4.3.6 AUTH-01: Gültigkeit der Passkey-Challenge auf `/mfa-challenge` (Sekunden, wie beim Passkey-Login). */
    private const PASSKEY_CHALLENGE_TTL = 300;

    /** Gültigkeit einer ausstehenden Zwei-Faktor-Prüfung nach dem Passwort-Login (Sekunden). */
    private const MFA_PENDING_TTL = 600;
    /** Fehlversuche je Passwort-Login, danach muss das Passwort erneut eingegeben werden. */
    private const MFA_MAX_ATTEMPTS_PER_LOGIN = 5;
    /** Fehlversuche je IP im Zeitfenster MFA_IP_WINDOW. */
    private const MFA_MAX_ATTEMPTS_PER_IP = 20;
    private const MFA_IP_WINDOW = 900;
    /**
     * Fehlversuche je Konto, unabhängig von Sitzung und IP: Wer das Passwort kennt, setzt den Sitzungszähler
     * durch erneutes Anmelden zurück und umgeht das IP-Limit mit wechselnden Adressen. Das Tageslimit
     * begrenzt das Raten zusätzlich (10 je 15 Minuten wären sonst rund 960 Versuche am Tag).
     */
    private const MFA_MAX_ATTEMPTS_PER_ACCOUNT = 10;
    private const MFA_ACCOUNT_WINDOW = 900;
    private const MFA_MAX_ATTEMPTS_PER_ACCOUNT_DAY = 30;
    private const MFA_ACCOUNT_DAY_WINDOW = 86400;
    private const MFA_ACCOUNT_THROTTLED_MESSAGE = 'Zu viele ungültige Codes für dieses Konto. Bitte später erneut versuchen.';

    private static ?self $instance = null;

    private Auth $sessionAuth;
    private ?WebAuthnAdapter $passkeyAdapter = null;
    private ?LdapAuthProvider $ldapProvider = null;
    private ?TotpAdapter $totpAdapter = null;
    private ?BackupCodesManager $backupCodes = null;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->sessionAuth = Auth::instance();
    }

    // ── Provider-Zugriff (Lazy Loading) ──────────────────────────────────────

    public function passkey(): WebAuthnAdapter
    {
        return $this->passkeyAdapter ??= WebAuthnAdapter::instance();
    }

    public function ldap(): LdapAuthProvider
    {
        return $this->ldapProvider ??= LdapAuthProvider::instance();
    }

    public function totp(): TotpAdapter
    {
        return $this->totpAdapter ??= TotpAdapter::instance();
    }

    public function backupCodes(): BackupCodesManager
    {
        return $this->backupCodes ??= BackupCodesManager::instance();
    }

    // ── Standard-Login ───────────────────────────────────────────────────────

    /**
     * Standard-Login über Benutzername/Passwort.
     * Delegiert an CMS\Auth::login() – gibt true, 'MFA_REQUIRED' oder Fehlertext zurück.
     */
    public function login(string $username, string $password): bool|string
    {
        return $this->sessionAuth->login($username, $password);
    }

    // ── Passkey-Login ────────────────────────────────────────────────────────

    /**
     * Passkey-Challenge-Optionen generieren (für navigator.credentials.get).
     *
     * @param int|null $userId  Wenn bekannt, nur Credentials dieses Users
     * @return array{options: \stdClass, challenge: string}
     */
    public function getPasskeyLoginOptions(?int $userId = null): array
    {
        $adapter = $this->passkey();
        $credentialIds = $userId !== null
            ? $adapter->getCredentialIdsForUser($userId)
            : [];

        return $adapter->getAuthenticationOptions($credentialIds);
    }

    /**
     * Passkey-Antwort validieren und Session starten.
     *
     * @param string $clientDataJSON      Base64-dekodiert vom Client
     * @param string $authenticatorData   Base64-dekodiert vom Client
     * @param string $signature           Base64-dekodiert vom Client
     * @param string $credentialId        Credential-ID (Base64url)
     * @param string $challenge           Gespeicherte Challenge (hex)
     * @return bool|string true bei Erfolg, 'MFA_REQUIRED' (Passkey ohne User Verification bei aktiver MFA) oder Fehlertext
     */
    public function authenticateViaPasskey(
        string $clientDataJSON,
        string $authenticatorData,
        string $signature,
        string $credentialId,
        string $challenge
    ): bool|string {
        $adapter = $this->passkey();

        // SEC-410-18: Rate-Limit je IP und eine einheitliche Meldung – „nicht gefunden“ und Bibliotheksfehler
        // verrieten sonst, ob eine Credential-ID existiert. Details stehen im Audit-Log.
        $clientIp = Security::getClientIp();
        if (!Security::checkDbRateLimit($clientIp, 'passkey_login', self::PASSKEY_MAX_ATTEMPTS_PER_IP, self::PASSKEY_IP_WINDOW)) {
            return 'Zu viele Versuche. Bitte in einigen Minuten erneut versuchen.';
        }

        $credential = $adapter->findCredentialById($credentialId);
        if ($credential === null) {
            Security::recordDbRateLimitAttempt($clientIp, 'passkey_login');

            return self::PASSKEY_FAILED_MESSAGE;
        }

        $result = $adapter->processAuthentication(
            $clientDataJSON,
            $authenticatorData,
            $signature,
            $credential['public_key'],
            $challenge,
            (int)$credential['sign_count']
        );

        if ($result !== true) {
            AuditLogger::instance()->log(
                AuditLogger::CAT_SECURITY,
                'passkey_login_failed',
                'Passkey-Login fehlgeschlagen: ' . $result,
                'user',
                (int)$credential['user_id']
            );
            Security::recordDbRateLimitAttempt($clientIp, 'passkey_login');

            return self::PASSKEY_FAILED_MESSAGE;
        }

        // Sign-Counter aktualisieren
        $newCounter = $adapter->getLastSignatureCounter();
        if ($newCounter !== null) {
            $adapter->updateSignCount((int)$credential['id'], $newCounter);
        }

        // Ohne User Verification (PIN/Biometrie, Flag UV = 0x04) ist der Passkey nur ein Besitzfaktor:
        // aktive TOTP-MFA dann zusätzlich verlangen statt sie zu überspringen.
        $userId = (int)$credential['user_id'];

        // 4.1.0 (1c): „Lokale Anmeldung“ gesperrt → auch kein Passkey an Microsoft vorbei (Offboarding über Entra).
        $localLoginRejected = EntraSsoService::getInstance()->rejectLocalLogin($userId, 'passkey');
        if ($localLoginRejected !== null) {
            return $localLoginRejected;
        }

        $authenticatorFlags = strlen($authenticatorData) > 32 ? ord($authenticatorData[32]) : 0;
        if (($authenticatorFlags & 0x04) !== 0 && (int) ($credential['user_verified'] ?? 0) !== 1) {
            // 4.1.0: Bestandspasskey mit UV nachträglich als vollwertigen Faktor markieren (MFA-Zwang).
            $adapter->markUserVerified((int) $credential['id']);
        }
        // Audit 4.3.6 AUTH-01: zweiter Schritt auch, wenn das Konto statt TOTP einen Passkey mit User Verification hat.
        if (($authenticatorFlags & 0x04) === 0 && $this->sessionAuth->requiresSecondFactor($userId)) {
            $this->sessionAuth->beginPendingSecondFactor($userId, false);
            return 'MFA_REQUIRED';
        }

        // Session starten (ohne Passwort-Check, da Passkey verifiziert)
        if (!$this->sessionAuth->completeLoginForUserId($userId)) {
            return 'Passkey-Anmeldung konnte nicht abgeschlossen werden.';
        }

        AuditLogger::instance()->log(
            AuditLogger::CAT_SECURITY,
            'passkey_login_success',
            'Passkey-Login erfolgreich.',
            'user',
            (int)$credential['user_id']
        );

        return true;
    }

    // ── LDAP-Login ───────────────────────────────────────────────────────────

    /** Meldung bei unbekanntem Namen oder falschem Passwort, gleich wie beim Passwort-Login. */
    public const LDAP_INVALID_MESSAGE = 'Ungültige Anmeldedaten.';
    /** 4.4.6: Passwortänderung oder -reset für ein Konto, dessen Passwort das Verzeichnis verwaltet. */
    public const DIRECTORY_PASSWORD_MESSAGE = 'Das Passwort dieses Kontos verwaltet dein Unternehmen. Ändere es dort und melde dich hier mit deinem Firmenkonto an.';
    public const LDAP_UNAVAILABLE_MESSAGE = 'Der Anmeldedienst Ihres Unternehmens ist gerade nicht erreichbar. Bitte versuchen Sie es später erneut.';
    public const LDAP_NOT_CONFIGURED_MESSAGE = 'Die Anmeldung mit Firmenkonto ist nicht eingerichtet.';
    public const LDAP_SYNC_FAILED_MESSAGE = 'Ihr Firmenkonto konnte keinem Benutzerkonto dieser Website zugeordnet werden. Bitte wenden Sie sich an die Verwaltung der Website.';
    /** Audit 4.3 REST-05: Sperre je Verzeichniskonto im CMS (bewusst ohne „Zu viele Login-Versuche“ der Sperre je IP). */
    public const LDAP_LOCKED_MESSAGE = 'Zu viele fehlgeschlagene Anmeldeversuche mit diesem Firmenkonto. Zum Schutz Ihres Kontos im Unternehmensverzeichnis ist die Anmeldung hier vorübergehend gesperrt. Bitte versuchen Sie es später erneut oder wenden Sie sich an die Verwaltung der Website.';

    /**
     * Authentifizierung über LDAP-Server.
     * Bei Erfolg wird der Nutzer in der lokalen DB angelegt/synchronisiert
     * und eine Session gestartet.
     *
     * Ohne eigene Anmeldesperre: Der öffentliche Login ruft {@see \CMS\Auth::loginViaLdap()} auf, das IP-Limit und
     * Kontoverzögerung wie beim Passwort-Login vorschaltet und über `$beforeBind` die Sperre je Verzeichniskonto prüft
     * (Audit 4.3 REST-05, {@see LdapAuthProvider::authenticate()}). Ob ein Fehlschlag dort zählt, sagt
     * `ldap()->lastFailure()` ({@see LdapAuthProvider::FAILURE_CREDENTIALS}; {@see LdapAuthProvider::FAILURE_LOCKED} nur im
     * IP-Limit).
     *
     * @param (\Closure(string): bool)|null $beforeBind
     * @return bool|string true bei Erfolg, 'MFA_REQUIRED' oder Fehlertext sonst
     */
    public function authenticateViaLdap(string $username, string $password, bool $remember = false, ?\Closure $beforeBind = null): bool|string
    {
        if (!$this->isLdapEnabled()) {
            return self::LDAP_NOT_CONFIGURED_MESSAGE;
        }

        $ldap = $this->ldap();

        $ldapUser = $ldap->authenticate($username, $password, $beforeBind);
        if ($ldapUser === null) {
            $reason = $ldap->lastFailure();
            $this->auditLdapFailure($username, $reason !== '' ? $reason : LdapAuthProvider::FAILURE_UNAVAILABLE);

            return match ($reason) {
                LdapAuthProvider::FAILURE_CREDENTIALS => self::LDAP_INVALID_MESSAGE,
                LdapAuthProvider::FAILURE_NOT_CONFIGURED => self::LDAP_NOT_CONFIGURED_MESSAGE,
                LdapAuthProvider::FAILURE_LOCKED => self::LDAP_LOCKED_MESSAGE,
                default => self::LDAP_UNAVAILABLE_MESSAGE,
            };
        }

        // Lokalen Benutzer anlegen oder synchronisieren. Audit 4.3 REST-03: Datenbankfehler beim Abgleich (auch im Pfad
        // „aktualisieren“) enden wie ein gescheiterter Abgleich mit Audit-Grund sync statt mit HTTP 500.
        try {
            $userId = $ldap->syncLocalUser($ldapUser);
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('ldap')->error('LDAP user sync failed unexpectedly.', [
                'ldap_dn' => (string) ($ldapUser['dn'] ?? ''),
                'exception' => $e,
            ]);
            $userId = null;
        }
        if ($userId === null) {
            $this->auditLdapFailure($username, 'sync');
            return self::LDAP_SYNC_FAILED_MESSAGE;
        }

        // 4.3.0 (W4.5): Gesperrte oder deaktivierte lokale Konten bleiben gesperrt, auch mit gültigem Verzeichnispasswort.
        // Vor der Zwei-Faktor-Prüfung, sonst begänne ein deaktiviertes Konto noch die MFA-Abfrage.
        if (!$this->isLocalUserActive($userId)) {
            $this->auditLdapFailure($username, 'inactive', $userId);
            return 'Ihr Konto ist deaktiviert.';
        }

        // 4.1.0 (1c): „Lokale Anmeldung“ gilt auch für LDAP.
        $localLoginRejected = EntraSsoService::getInstance()->rejectLocalLogin($userId, 'ldap');
        if ($localLoginRejected !== null) {
            return $localLoginRejected;
        }

        // Das Passwort liegt im Verzeichnis: Höchstalter der lokalen Richtlinie gilt hier nicht (wie bei SSO).
        unset($_SESSION['password_change_required']);

        // MFA-Check (Audit 4.3.6 AUTH-01: TOTP oder Passkey mit User Verification)
        if ($this->sessionAuth->requiresSecondFactor($userId)) {
            $this->sessionAuth->beginPendingSecondFactor($userId, $remember);
            return 'MFA_REQUIRED';
        }

        if (!$this->sessionAuth->completeLoginForUserId($userId, $remember)) {
            return 'LDAP-Anmeldung konnte nicht abgeschlossen werden.';
        }

        AuditLogger::instance()->log(
            AuditLogger::CAT_SECURITY,
            'ldap_login_success',
            'LDAP-Login erfolgreich für: ' . $username,
            'user',
            $userId
        );

        return true;
    }

    private function auditLdapFailure(string $username, string $reason, ?int $userId = null): void
    {
        AuditLogger::instance()->log(
            AuditLogger::CAT_SECURITY,
            'ldap_login_failed',
            'LDAP-Login fehlgeschlagen für: ' . $username,
            $userId !== null ? 'user' : 'ip',
            $userId,
            ['reason' => $reason, 'username' => $username],
            $reason === LdapAuthProvider::FAILURE_UNAVAILABLE ? 'error' : 'warning'
        );
    }

    private function isLocalUserActive(int $userId): bool
    {
        try {
            $db = Database::instance();
            $status = $db->get_var("SELECT status FROM {$db->getPrefix()}users WHERE id = ? LIMIT 1", [$userId]);
        } catch (\Throwable) {
            return false;
        }

        return $status === 'active';
    }

    // ── MFA-Verifizierung ────────────────────────────────────────────────────

    /**
     * MFA-Code verifizieren (TOTP oder Backup-Code).
     * Muss nach einem Login mit 'MFA_REQUIRED'-Antwort aufgerufen werden.
     *
     * @return bool|string true bei Erfolg, Fehlertext sonst
     */
    public function verifyMfa(string $code): bool|string
    {
        $userId = (int)($_SESSION['mfa_pending_user_id'] ?? 0);
        if ($userId === 0) {
            return 'Keine MFA-Verifizierung ausstehend.';
        }

        // Ausstehende Zwei-Faktor-Prüfung läuft nach 10 Minuten ab.
        $pendingSince = (int)($_SESSION['mfa_pending_since'] ?? 0);
        if ($pendingSince <= 0 || $pendingSince < time() - self::MFA_PENDING_TTL) {
            $this->clearMfaPending();
            return 'Die Zwei-Faktor-Prüfung ist abgelaufen. Bitte erneut anmelden.';
        }

        $clientIp = Security::getClientIp();
        if (!Security::checkDbRateLimit($clientIp, 'mfa_verify', self::MFA_MAX_ATTEMPTS_PER_IP, self::MFA_IP_WINDOW)) {
            return 'Zu viele Versuche. Bitte in einigen Minuten erneut versuchen.';
        }

        // Limit je Konto – vor TOTP- und Backup-Code-Prüfung, damit es beide bremst.
        $accountKey = 'user:' . $userId;
        if ($this->isMfaAccountThrottled($accountKey)) {
            return $this->rejectThrottledMfa($userId);
        }

        // Den Versuch vor der Prüfung zählen und nur bei Erfolg zurücknehmen: Parallele Anfragen aus
        // mehreren Sitzungen sehen einander so und können die Limits nicht gemeinsam überschreiten.
        Security::recordDbRateLimitAttempt($clientIp, 'mfa_verify', $accountKey);
        if (!Security::checkDbRateLimit($clientIp, 'mfa_verify', self::MFA_MAX_ATTEMPTS_PER_IP + 1, self::MFA_IP_WINDOW)) {
            Security::releaseDbRateLimitAttempt($clientIp, 'mfa_verify', $accountKey);
            return 'Zu viele Versuche. Bitte in einigen Minuten erneut versuchen.';
        }
        if ($this->isMfaAccountThrottled($accountKey, 1)) {
            Security::releaseDbRateLimitAttempt($clientIp, 'mfa_verify', $accountKey);
            return $this->rejectThrottledMfa($userId);
        }

        // Zuerst TOTP prüfen (ein bereits verwendeter Code wird nicht erneut akzeptiert)
        if (preg_match('/^\d{6}$/', $code) === 1 && $this->totp()->verifyCode($userId, $code) && $this->claimTotpCode($userId, $code)) {
            // Nur der eigene Eintrag wird zurückgenommen – frühere Fehlversuche bleiben gezählt, sonst
            // setzte eine Anmeldung des Inhabers das Budget eines Angreifers zurück.
            Security::releaseDbRateLimitAttempt($clientIp, 'mfa_verify', $accountKey);
            if ($this->completePendingLogin($userId)) {
                return true;
            }

            $this->clearMfaPending();
            return 'Anmeldung konnte nicht abgeschlossen werden.';
        }

        // Dann Backup-Code prüfen
        if ($this->backupCodes()->verify($userId, $code)) {
            Security::releaseDbRateLimitAttempt($clientIp, 'mfa_verify', $accountKey);
            if (!$this->completePendingLogin($userId)) {
                $this->clearMfaPending();
                return 'Anmeldung konnte nicht abgeschlossen werden.';
            }

            AuditLogger::instance()->log(
                AuditLogger::CAT_SECURITY,
                'mfa_backup_code_used',
                'Backup-Code verwendet. Verbleibend: ' . $this->backupCodes()->getRemainingCount($userId),
                'user',
                $userId,
                [],
                'warning'
            );

            return true;
        }

        AuditLogger::instance()->log(
            AuditLogger::CAT_SECURITY,
            'mfa_verification_failed',
            'MFA-Verifizierung fehlgeschlagen.',
            'user',
            $userId,
            [],
            'warning'
        );

        // Der Fehlversuch ist bereits gezählt (siehe oben). Mit Erreichen der Kontogrenze endet die Prüfung
        // und der Inhaber wird informiert.
        if ($this->isMfaAccountThrottled($accountKey)) {
            return $this->rejectThrottledMfa($userId);
        }

        $failedAttempts = (int)($_SESSION['mfa_failed_attempts'] ?? 0) + 1;
        $_SESSION['mfa_failed_attempts'] = $failedAttempts;
        if ($failedAttempts >= self::MFA_MAX_ATTEMPTS_PER_LOGIN) {
            // Nach mehreren Fehlversuchen muss das Passwort erneut eingegeben werden. Wer das Passwort
            // kennt, kommt so zwar zurück – dann greift das Limit je Konto (MFA_MAX_ATTEMPTS_PER_ACCOUNT).
            $this->clearMfaPending();
            return 'Zu viele ungültige Codes. Bitte erneut anmelden.';
        }

        return 'Ungültiger Code.';
    }

    /**
     * true, wenn für das Konto zu viele ungültige Codes gezählt sind (15 Minuten oder 24 Stunden).
     * `$ownAttempts`: bereits mitgezählte Einträge der laufenden Anfrage.
     */
    private function isMfaAccountThrottled(string $accountKey, int $ownAttempts = 0): bool
    {
        return self::mfaAccountLimitReached(
            Security::countDbIdentifierAttempts($accountKey, 'mfa_verify', self::MFA_ACCOUNT_WINDOW) - $ownAttempts,
            Security::countDbIdentifierAttempts($accountKey, 'mfa_verify', self::MFA_ACCOUNT_DAY_WINDOW) - $ownAttempts
        );
    }

    public static function mfaAccountLimitReached(int $failuresInWindow, int $failuresInDay): bool
    {
        return $failuresInWindow >= self::MFA_MAX_ATTEMPTS_PER_ACCOUNT
            || $failuresInDay >= self::MFA_MAX_ATTEMPTS_PER_ACCOUNT_DAY;
    }

    private function rejectThrottledMfa(int $userId): string
    {
        $this->clearMfaPending();

        AuditLogger::instance()->log(
            AuditLogger::CAT_SECURITY,
            'mfa_account_throttled',
            'Zwei-Faktor-Prüfung für das Konto wegen zu vieler ungültiger Codes vorübergehend gesperrt.',
            'user',
            $userId,
            [],
            'warning'
        );
        $this->notifyMfaAccountThrottled($userId);

        return self::MFA_ACCOUNT_THROTTLED_MESSAGE;
    }

    /**
     * Hinweis an den Inhaber, höchstens einmal in 24 Stunden: Wer bis zur Code-Abfrage kommt, kennt
     * das Passwort. Der Text enthält bewusst keine Angaben aus der Anfrage.
     */
    private function notifyMfaAccountThrottled(int $userId): void
    {
        $accountKey = 'user:' . $userId;
        if (!Security::checkDbIdentifierRateLimit($accountKey, 'mfa_lock_notice', 1, 86400)) {
            return;
        }
        Security::recordDbRateLimitAttempt(Security::getClientIp(), 'mfa_lock_notice', $accountKey);

        try {
            $db = Database::instance();
            $email = trim((string) ($db->get_var("SELECT email FROM {$db->getPrefix()}users WHERE id = ? LIMIT 1", [$userId]) ?? ''));
            if ($email === '' || !function_exists('cms_mail')) {
                return;
            }

            $siteName = defined('SITE_NAME') ? (string) SITE_NAME : '365CMS';
            $body = "Hallo,\n\n"
                . "bei der Anmeldung an deinem Konto bei {$siteName} wurde mehrfach ein ungültiger Code für die "
                . "Zwei-Faktor-Authentifizierung eingegeben. Die Code-Eingabe ist deshalb vorübergehend gesperrt.\n\n"
                . "Bis zur Code-Abfrage kommt nur, wer dein Passwort kennt. Warst du das nicht, ändere bitte "
                . "umgehend dein Passwort. Dein Konto ist weiterhin durch den zweiten Faktor geschützt.\n\n"
                . "Hast du dich nur vertippt, kannst du es später erneut versuchen.\n\n"
                . "Viele Grüße\n{$siteName}";

            \cms_mail($email, '[' . $siteName . '] Mehrere ungültige Codes bei der Anmeldung', $body, ['Content-Type' => 'text/plain; charset=UTF-8']);
        } catch (\Throwable $e) {
            error_log('AuthManager::notifyMfaAccountThrottled() Fehler: ' . $e::class);
        }
    }

    private function clearMfaPending(): void
    {
        unset($_SESSION['mfa_pending_user_id'], $_SESSION['mfa_pending_remember'], $_SESSION['mfa_pending_since'], $_SESSION['mfa_failed_attempts'], $_SESSION[EntraSsoService::SESSION_SSO_PENDING]);
        unset($_SESSION[Auth::SESSION_MFA_PASSKEY_CHALLENGE], $_SESSION[Auth::SESSION_MFA_PASSKEY_CHALLENGE_AT]);
    }

    /**
     * Audit 4.3.6 AUTH-01: Welche zweiten Faktoren kann die ausstehende Anmeldung auf `/mfa-challenge` nutzen?
     * `totp` (Authenticator-App), `passkey` (Passkey mit User Verification) und `backup` (verbleibende Backup-Codes).
     *
     * @return array{user_id:int, totp:bool, passkey:bool, backup:bool}
     */
    public function pendingSecondFactorMethods(): array
    {
        $userId = (int) ($_SESSION['mfa_pending_user_id'] ?? 0);
        if ($userId <= 0) {
            return ['user_id' => 0, 'totp' => false, 'passkey' => false, 'backup' => false];
        }

        return [
            'user_id' => $userId,
            'totp' => $this->totp()->isEnabled($userId),
            'passkey' => $this->passkey()->countUserVerifiedCredentials($userId) > 0,
            'backup' => $this->backupCodes()->hasBackupCodes($userId),
        ];
    }

    /**
     * Audit 4.3.6 AUTH-01: WebAuthn-Optionen für den Passkey als zweiten Schritt. Erlaubt sind nur die Passkeys des ausstehenden
     * Kontos mit User Verification; die Abfrage verlangt User Verification. Die Challenge liegt fünf Minuten in der Sitzung.
     *
     * @return array{options: \stdClass, challenge: string}|null null ohne ausstehende Anmeldung oder ohne solchen Passkey
     */
    public function getPendingPasskeyOptions(): ?array
    {
        $userId = (int) ($_SESSION['mfa_pending_user_id'] ?? 0);
        if ($userId <= 0 || !$this->isPasskeyAvailable()) {
            return null;
        }
        $credentialIds = $this->passkey()->getUserVerifiedCredentialIdsForUser($userId);
        if ($credentialIds === []) {
            return null;
        }

        $options = $this->passkey()->getAuthenticationOptions($credentialIds, true);
        $_SESSION[Auth::SESSION_MFA_PASSKEY_CHALLENGE] = (string) $options['challenge'];
        $_SESSION[Auth::SESSION_MFA_PASSKEY_CHALLENGE_AT] = time();

        return $options;
    }

    /**
     * Audit 4.3.6 AUTH-01: Passkey-Assertion als zweiter Schritt nach Passwort, LDAP, Entra ohne MFA-Nachweis oder Passkey ohne
     * User Verification. Gleiche Grenzen wie die Code-Abfrage (`mfa_verify` je IP und je Konto, fünf Fehlversuche je
     * Anmeldung). Gültig ist nur ein Passkey des ausstehenden Kontos mit `user_verified = 1` und gesetztem UV-Bit.
     *
     * @return bool|string true bei Erfolg, Fehlertext sonst
     */
    public function verifyMfaPasskey(string $clientDataJSON, string $authenticatorData, string $signature, string $credentialId): bool|string
    {
        $userId = (int) ($_SESSION['mfa_pending_user_id'] ?? 0);
        if ($userId === 0) {
            return 'Keine MFA-Verifizierung ausstehend.';
        }

        $pendingSince = (int) ($_SESSION['mfa_pending_since'] ?? 0);
        if ($pendingSince <= 0 || $pendingSince < time() - self::MFA_PENDING_TTL) {
            $this->clearMfaPending();
            return 'Die Zwei-Faktor-Prüfung ist abgelaufen. Bitte erneut anmelden.';
        }

        // Einmalig und höchstens fünf Minuten gültig, wie beim Passkey-Login.
        $challenge = (string) ($_SESSION[Auth::SESSION_MFA_PASSKEY_CHALLENGE] ?? '');
        $challengeAt = (int) ($_SESSION[Auth::SESSION_MFA_PASSKEY_CHALLENGE_AT] ?? 0);
        unset($_SESSION[Auth::SESSION_MFA_PASSKEY_CHALLENGE], $_SESSION[Auth::SESSION_MFA_PASSKEY_CHALLENGE_AT]);
        if ($challenge === '' || $challengeAt < time() - self::PASSKEY_CHALLENGE_TTL) {
            return 'Die Passkey-Abfrage ist abgelaufen. Bitte erneut versuchen.';
        }

        $clientIp = Security::getClientIp();
        if (!Security::checkDbRateLimit($clientIp, 'mfa_verify', self::MFA_MAX_ATTEMPTS_PER_IP, self::MFA_IP_WINDOW)) {
            return 'Zu viele Versuche. Bitte in einigen Minuten erneut versuchen.';
        }
        $accountKey = 'user:' . $userId;
        if ($this->isMfaAccountThrottled($accountKey)) {
            return $this->rejectThrottledMfa($userId);
        }
        Security::recordDbRateLimitAttempt($clientIp, 'mfa_verify', $accountKey);
        if (!Security::checkDbRateLimit($clientIp, 'mfa_verify', self::MFA_MAX_ATTEMPTS_PER_IP + 1, self::MFA_IP_WINDOW)) {
            Security::releaseDbRateLimitAttempt($clientIp, 'mfa_verify', $accountKey);
            return 'Zu viele Versuche. Bitte in einigen Minuten erneut versuchen.';
        }
        if ($this->isMfaAccountThrottled($accountKey, 1)) {
            Security::releaseDbRateLimitAttempt($clientIp, 'mfa_verify', $accountKey);
            return $this->rejectThrottledMfa($userId);
        }

        $adapter = $this->passkey();
        $credential = $adapter->findCredentialById($credentialId);
        $reason = '';
        if ($credential === null || (int) ($credential['user_id'] ?? 0) !== $userId) {
            // Passkey eines anderen Kontos (oder unbekannt): zählt als Fehlversuch dieses Kontos.
            $reason = 'credential';
        } elseif ((int) ($credential['user_verified'] ?? 0) !== 1) {
            $reason = 'not_user_verified';
        } else {
            $result = $adapter->processAuthentication(
                $clientDataJSON,
                $authenticatorData,
                $signature,
                (string) $credential['public_key'],
                $challenge,
                (int) $credential['sign_count'],
                true
            );
            if ($result === true) {
                Security::releaseDbRateLimitAttempt($clientIp, 'mfa_verify', $accountKey);
                $newCounter = $adapter->getLastSignatureCounter();
                if ($newCounter !== null) {
                    $adapter->updateSignCount((int) $credential['id'], $newCounter);
                }
                if (!$this->completePendingLogin($userId)) {
                    $this->clearMfaPending();
                    return 'Anmeldung konnte nicht abgeschlossen werden.';
                }
                AuditLogger::instance()->log(
                    AuditLogger::CAT_SECURITY,
                    'mfa_passkey_success',
                    'Zweiter Faktor per Passkey bestätigt.',
                    'user',
                    $userId
                );

                return true;
            }
            $reason = (string) $result;
        }

        AuditLogger::instance()->log(
            AuditLogger::CAT_SECURITY,
            'mfa_verification_failed',
            'MFA-Verifizierung per Passkey fehlgeschlagen.',
            'user',
            $userId,
            ['method' => 'passkey', 'reason' => mb_substr($reason, 0, 200)],
            'warning'
        );

        if ($this->isMfaAccountThrottled($accountKey)) {
            return $this->rejectThrottledMfa($userId);
        }
        $failedAttempts = (int) ($_SESSION['mfa_failed_attempts'] ?? 0) + 1;
        $_SESSION['mfa_failed_attempts'] = $failedAttempts;
        if ($failedAttempts >= self::MFA_MAX_ATTEMPTS_PER_LOGIN) {
            $this->clearMfaPending();
            return 'Zu viele Fehlversuche. Bitte erneut anmelden.';
        }

        return self::PASSKEY_FAILED_MESSAGE;
    }

    /**
     * Sitzung nach bestandener Code-Abfrage anlegen. Kam die Abfrage aus einer Entra-Anmeldung, bleibt die Sitzung
     * eine SSO-Sitzung (SEC-410-01) – sonst beendete die Sperre „Lokale Anmeldung“ sie mit der nächsten Anfrage.
     */
    private function completePendingLogin(int $userId): bool
    {
        $fromSso = EntraSsoService::isSsoMfaPending($userId);
        $remember = (string)($_SESSION['mfa_pending_remember'] ?? '') === '1';
        if (!$this->sessionAuth->completeLoginForUserId($userId, $remember)) {
            return false;
        }
        if ($fromSso) {
            EntraSsoService::markSsoSession($userId);
        }

        return true;
    }

    /**
     * Merkt sich einen akzeptierten TOTP-Code für die Dauer des Prüffensters (±1 Schritt),
     * damit ein mitgelesener Code nicht erneut verwendet werden kann.
     */
    private function claimTotpCode(int $userId, string $code): bool
    {
        // SEC-410-15: Alle im Prüffenster akzeptierten Codes merken (nicht nur den letzten) und die Liste per
        // Vergleich-und-Tausch schreiben – sonst ließe sich Code A nach Code B erneut verwenden, und zwei parallele
        // Anfragen mit demselben Code kämen beide durch.
        try {
            $db = Database::instance();
            $prefix = $db->getPrefix();
            $now = time();
            $hash = hash_hmac('sha256', $userId . ':' . $code, defined('AUTH_KEY') ? (string)AUTH_KEY : 'cms-totp');
            $stored = $db->get_var(
                "SELECT meta_value FROM {$prefix}user_meta WHERE user_id = ? AND meta_key = 'mfa_last_totp' LIMIT 1",
                [$userId]
            );

            $entries = [];
            foreach (explode(';', (string) ($stored ?? '')) as $entry) {
                if (!str_contains($entry, '|')) {
                    continue;
                }
                [$entryHash, $entryAt] = explode('|', $entry, 2);
                if ((int) $entryAt > $now - self::TOTP_REPLAY_WINDOW) {
                    if (hash_equals($entryHash, $hash)) {
                        return false;
                    }
                    $entries[] = $entryHash . '|' . (int) $entryAt;
                }
            }
            $entries[] = $hash . '|' . $now;
            $value = implode(';', array_slice($entries, -10));

            if ($stored === null || $stored === false) {
                $claimed = $db->execute(
                    "INSERT IGNORE INTO {$prefix}user_meta (user_id, meta_key, meta_value) VALUES (?, 'mfa_last_totp', ?)",
                    [$userId, $value]
                )->rowCount() === 1;
            } else {
                $claimed = $db->execute(
                    "UPDATE {$prefix}user_meta SET meta_value = ? WHERE user_id = ? AND meta_key = 'mfa_last_totp' AND meta_value = ?",
                    [$value, $userId, (string) $stored]
                )->rowCount() === 1;
            }

            return $claimed;
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('auth')->error(
                'TOTP replay protection could not confirm code consumption.',
                ['user_id' => $userId, 'exception_class' => $e::class]
            );

            return false;
        }
    }

    // ── Provider-Status ──────────────────────────────────────────────────────

    /**
     * Verfügbare Auth-Provider abfragen.
     *
     * @return array<string, bool>
     */
    public function getAvailableProviders(): array
    {
        return [
            'session'  => true,
            'passkey'  => $this->isPasskeyAvailable(),
            'ldap'     => $this->isLdapEnabled(),
            'totp'     => true,
            'backup'   => true,
        ];
    }

    public function isPasskeyAvailable(): bool
    {
        return function_exists('openssl_open')
            && defined('SITE_URL')
            && !empty(SITE_URL)
            && $this->passkey()->isAvailable();
    }

    /**
     * Verzeichniszuordnung eines Kontos, solange die Anmeldung mit Firmenkonto eingerichtet ist (4.4.6).
     *
     * @return array{dn: string, guid: string}|null
     */
    public function directoryBinding(int $userId): ?array
    {
        if ($userId <= 0 || !$this->isLdapEnabled() || !$this->ldap()->isConfigured()) {
            return null;
        }
        $db = Database::instance();
        $meta = [];
        foreach ($db->get_results(
            "SELECT meta_key, meta_value FROM {$db->getPrefix()}user_meta WHERE user_id = ? AND meta_key IN ('ldap_dn', ?)",
            [$userId, LdapAuthProvider::GUID_META_KEY]
        ) ?: [] as $row) {
            $meta[(string) $row->meta_key] = trim((string) $row->meta_value);
        }
        $binding = ['dn' => $meta['ldap_dn'] ?? '', 'guid' => $meta[LdapAuthProvider::GUID_META_KEY] ?? ''];

        return $binding['dn'] !== '' || $binding['guid'] !== '' ? $binding : null;
    }

    /**
     * Verwaltet allein das Verzeichnis das Passwort dieses Kontos? Dann darf sich die Person kein lokales setzen: Es gälte nach
     * dem Sperren im Verzeichnis weiter. Admins behalten einen lokalen Notfallzugang.
     */
    public function isDirectoryManaged(int $userId): bool
    {
        if ($this->directoryBinding($userId) === null) {
            return false;
        }
        $db = Database::instance();

        return (string) $db->get_var("SELECT role FROM {$db->getPrefix()}users WHERE id = ? LIMIT 1", [$userId]) !== 'admin';
    }

    public function isLdapEnabled(): bool
    {
        return defined('LDAP_HOST')
            && LDAP_HOST !== ''
            && extension_loaded('ldap');
    }

}
