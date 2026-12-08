<?php
/**
 * E-Mail-Verifizierung neuer Konten (Option `member_email_verification`).
 *
 * Ist die Option aktiv, legt Auth::register() Konten mit dem Status `unverified` an und verschickt
 * einen Bestätigungslink. Erst der Link (oder ein abgeschlossener Passwort-Reset, der ebenfalls den
 * Zugriff auf das Postfach belegt) setzt das Konto auf `active`. Bis dahin scheitern Login, Passkey,
 * Remember-me und Sitzungen an der bestehenden Statusprüfung (`status = 'active'`).
 *
 * Bestätigte Adresse: Als nachgewiesen gilt die Konto-Adresse nur mit der User-Meta `email_verified_at`
 * (Bestätigungslink der Registrierung oder der E-Mail-Änderung, abgeschlossener Passwort-Reset). Die zentrale
 * Prüfung ist matchableEmail()/isEmailVerified(): Nur damit dürfen Daten ohne Kontobezug (anonyme
 * Formulareingänge, Newsletter-Abonnements, DSGVO-Auskunft/-Löschung) über die Adresse zugeordnet werden.
 * Konten ohne diese Meta – Registrierung ohne Verifizierungspflicht, vom Admin angelegt oder geändert,
 * Import/LDAP, Bestand aus Versionen vor der Verifizierung – gelten als unbestätigt und werden nur über die
 * user_id zugeordnet, bis ein Passwort-Reset oder eine bestätigte E-Mail-Änderung den Postfachzugriff belegt.
 * Der Bestätigungslink wird in zwei Schritten eingelöst: Der Abruf per GET prüft nur (peek()) und zeigt eine
 * Seite mit Schaltfläche, erst deren POST bestätigt (verify()). Ein Mail-Filter, der Links vorab abruft, kann
 * eine Adresse damit nicht „bestätigen“. Einen eigenen Bestätigungslink für aktive Konten gibt es nicht; dort
 * belegt der Passwort-Reset (mit Eingabe) den Postfachzugriff.
 *
 * @package 365CMS
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Router;
use CMS\Security;

if (!defined('ABSPATH')) {
    exit;
}

final class EmailVerificationService
{
    public const OPTION = 'member_email_verification';
    public const STATUS_UNVERIFIED = 'unverified';
    public const PATH = '/cms-verify-email';
    public const TOKEN_TTL_SECONDS = 172800;

    private const META_TOKEN = 'email_verification_token';
    private const META_EXPIRES = 'email_verification_expires';
    private const META_VERIFIED_AT = 'email_verified_at';
    /** Hashes der Links, mit denen das Konto bestätigt wurde (erneuter Klick → „bereits bestätigt“). */
    private const META_USED = 'email_verification_used';
    /** Gleichzeitig gültige Links je Konto: ein neuer Link macht ältere, noch gültige nicht ungültig. */
    private const MAX_ACTIVE_TOKENS = 5;

    private const RESEND_LIMIT = 3;
    private const RESEND_WINDOW = 3600;
    private const VERIFY_IP_LIMIT = 10;
    private const VERIFY_IP_WINDOW = 900;

    private static ?self $instance = null;

    private Database $db;
    private string $prefix;
    private Logger $logger;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
        $this->prefix = $this->db->getPrefix();
        $this->logger = Logger::instance()->withChannel('auth.email-verification');
    }

    public function isRequired(): bool
    {
        return OptionStore::getInstance()->get(self::OPTION, '0') === '1';
    }

    /**
     * Zentrale Prüfung für jede Zuordnung von Daten über die E-Mail-Adresse eines Kontos.
     *
     * Liefert die aktuelle Konto-Adresse, wenn sie nachweislich bestätigt ist (`email_verified_at` gesetzt),
     * sonst ''. Mit `$expectedEmail` zusätzlich nur, wenn diese der aktuellen Konto-Adresse entspricht
     * (z. B. die in einem Löschantrag gespeicherte Adresse). Im Fehlerfall '' – dann wird nur über die
     * user_id zugeordnet.
     */
    public function matchableEmail(int $userId, ?string $expectedEmail = null): string
    {
        if ($userId <= 0) {
            return '';
        }

        try {
            $row = $this->db->get_row(
                "SELECT u.email, m.meta_value AS verified_at
                 FROM {$this->prefix}users u
                 LEFT JOIN {$this->prefix}user_meta m ON m.user_id = u.id AND m.meta_key = ?
                 WHERE u.id = ? LIMIT 1",
                [self::META_VERIFIED_AT, $userId]
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Bestätigungsstatus der E-Mail-Adresse konnte nicht gelesen werden.', [
                'user_id' => $userId,
                'exception' => $e->getMessage(),
            ]);
            return '';
        }

        $email = trim((string) ($row->email ?? ''));
        if ($email === '' || trim((string) ($row->verified_at ?? '')) === '') {
            return '';
        }
        if ($expectedEmail !== null && strcasecmp(trim($expectedEmail), $email) !== 0) {
            return '';
        }

        return $email;
    }

    public function isEmailVerified(int $userId): bool
    {
        return $this->matchableEmail($userId) !== '';
    }

    /**
     * Erzeugt einen neuen Bestätigungslink (ein älterer wird ungültig) und verschickt ihn.
     */
    public function sendVerificationMail(int $userId, ?string $locale = null): bool
    {
        $user = $this->findUnverifiedUser($userId);
        if ($user === null || trim((string) ($user->email ?? '')) === '') {
            return false;
        }

        $token = $this->issueToken($userId);

        $siteName = defined('SITE_NAME') ? (string) SITE_NAME : '365CMS';
        $subject = '[' . $siteName . '] E-Mail-Adresse bestätigen';
        // Neutrale Anrede: Die Mail geht an eine noch unbestätigte, frei angegebene Adresse – ein frei
        // wählbarer Anzeigename wäre dort ein Köder-Text mit dem Absender der Website.
        $body = "Hallo,\n\n"
            . "bitte bestätige deine E-Mail-Adresse, um dein Konto bei {$siteName} zu aktivieren.\n\n"
            . 'Klicke auf den folgenden Link (gültig für ' . intdiv(self::TOKEN_TTL_SECONDS, 3600) . " Stunden):\n"
            . $this->buildVerificationUrl($userId, $token, $locale) . "\n\n"
            . "Falls du dich nicht registriert hast, kannst du diese E-Mail ignorieren.\n\n"
            . "Viele Grüße\n{$siteName}";

        $sent = false;
        try {
            // Direkt senden statt über die Mail-Warteschlange: Bis der Cron die Mail verschickt, meldet sich der
            // Nutzer oft an und erhält weitere Links. Scheitert der direkte Versand, übernimmt die Warteschlange.
            $headers = ['Content-Type' => 'text/plain; charset=UTF-8'];
            $sent = function_exists('cms_mail')
                && \cms_mail((string) $user->email, $subject, $body, $headers + ['X-365CMS-Force-Direct' => '1']);
            if (!$sent && function_exists('cms_mail') && MailQueueService::getInstance()->isEnabled()) {
                $sent = \cms_mail((string) $user->email, $subject, $body, $headers);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Bestätigungs-E-Mail konnte nicht versendet werden.', [
                'user_id' => $userId,
                'exception' => $e->getMessage(),
            ]);
            return false;
        }

        if (!$sent) {
            $this->logger->warning('Bestätigungs-E-Mail wurde vom Mailer nicht angenommen.', ['user_id' => $userId]);
        }

        return $sent;
    }

    /**
     * Neuer Link für ein unbestätigtes Konto (Login mit korrektem Passwort); höchstens
     * RESEND_LIMIT Mails je Konto und Stunde.
     */
    public function resend(int $userId, ?string $locale = null): bool
    {
        if ($this->findUnverifiedUser($userId) === null) {
            return false;
        }

        $identifier = 'uid:' . $userId;
        if (!$this->checkIdentifierRateLimit($identifier, 'email_verify_resend', self::RESEND_LIMIT, self::RESEND_WINDOW)) {
            return false;
        }
        Security::recordDbRateLimitAttempt(Security::getClientIp(), 'email_verify_resend', $identifier);

        return $this->sendVerificationMail($userId, $locale);
    }

    private function confirmActiveAddress(int $userId, string $via): void
    {
        $this->setMeta($userId, self::META_VERIFIED_AT, date('Y-m-d H:i:s'));
        AuditLogger::instance()->log(
            AuditLogger::CAT_AUTH,
            'auth.email_verified',
            'E-Mail-Adresse eines aktiven Kontos bestätigt',
            'user',
            $userId,
            ['via' => $via],
            'info'
        );
    }

    /**
     * Prüft einen Bestätigungslink nur lesend (Aufruf des Links per GET): ändert nichts am Konto und verbraucht
     * den Token nicht. Mailfilter rufen Links vorab ab – eingelöst wird deshalb erst mit verify() per POST.
     * Nur Abrufe mit ungültigem Token zählen als Versuch für das IP-Limit.
     *
     * @return array{success:bool,message:string,pending:bool} `pending`: Link ist gültig und wartet auf die Bestätigung
     */
    public function peek(int $userId, string $token): array
    {
        $invalid = ['success' => false, 'message' => 'Ungültiger oder bereits verwendeter Bestätigungslink.', 'pending' => false];
        $token = strtolower(trim($token));
        if ($userId <= 0 || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return $invalid;
        }

        $clientIp = Security::getClientIp();
        if (!Security::checkDbRateLimit($clientIp, 'email_verify', self::VERIFY_IP_LIMIT, self::VERIFY_IP_WINDOW)) {
            return ['success' => false, 'message' => 'Zu viele Bestätigungsversuche. Bitte versuchen Sie es in einigen Minuten erneut.', 'pending' => false];
        }

        $tokenHash = hash('sha256', $token);
        try {
            if ($this->findUnverifiedUser($userId) === null) {
                if (in_array($tokenHash, $this->usedHashes($userId), true)) {
                    return ['success' => true, 'message' => 'Ihre E-Mail-Adresse ist bereits bestätigt. Sie können sich anmelden.', 'pending' => false];
                }
            } else {
                foreach ($this->tokenEntries($userId) as $entry) {
                    if (hash_equals($entry['h'], $tokenHash)) {
                        return $entry['e'] < time()
                            ? ['success' => false, 'message' => 'Dieser Bestätigungslink ist abgelaufen. Melden Sie sich an, um einen neuen Link zu erhalten.', 'pending' => false]
                            : ['success' => true, 'message' => '', 'pending' => true];
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('E-Mail-Bestätigungslink konnte nicht geprüft werden.', [
                'user_id' => $userId,
                'exception' => $e->getMessage(),
            ]);
            return ['success' => false, 'message' => 'Die Bestätigung konnte gerade nicht verarbeitet werden.', 'pending' => false];
        }

        Security::recordDbRateLimitAttempt($clientIp, 'email_verify');

        return $invalid;
    }

    /**
     * Löst einen Bestätigungslink ein und aktiviert das Konto. Nur per POST der Bestätigungsseite aufrufen,
     * nie beim bloßen Abruf des Links (siehe peek()).
     *
     * @return array{success:bool,message:string}
     */
    public function verify(int $userId, string $token): array
    {
        $invalid = ['success' => false, 'message' => 'Ungültiger oder bereits verwendeter Bestätigungslink.'];
        $token = strtolower(trim($token));
        if ($userId <= 0 || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return $invalid;
        }

        $clientIp = Security::getClientIp();
        if (!Security::checkDbRateLimit($clientIp, 'email_verify', self::VERIFY_IP_LIMIT, self::VERIFY_IP_WINDOW)) {
            $this->logger->warning('E-Mail-Bestätigung wegen Rate-Limit geblockt.', ['ip' => TrackingService::anonymizeIp($clientIp)]);
            return ['success' => false, 'message' => 'Zu viele Bestätigungsversuche. Bitte versuchen Sie es in einigen Minuten erneut.'];
        }
        Security::recordDbRateLimitAttempt($clientIp, 'email_verify');

        $tokenHash = hash('sha256', $token);
        try {
            if ($this->findUnverifiedUser($userId) === null) {
                // Mit genau diesem Link schon bestätigt (z. B. Doppelklick oder zweiter Aufruf eines der verschickten Links).
                return in_array($tokenHash, $this->usedHashes($userId), true)
                    ? ['success' => true, 'message' => 'Ihre E-Mail-Adresse ist bereits bestätigt. Sie können sich anmelden.']
                    : $invalid;
            }

            $match = null;
            $entries = $this->tokenEntries($userId);
            foreach ($entries as $entry) {
                if (hash_equals($entry['h'], $tokenHash)) {
                    $match = $entry;
                    break;
                }
            }
            if ($match === null) {
                return $invalid;
            }
            if ($match['e'] < time()) {
                return ['success' => false, 'message' => 'Dieser Bestätigungslink ist abgelaufen. Melden Sie sich an, um einen neuen Link zu erhalten.'];
            }

            if (!$this->activate($userId, 'link')) {
                return $invalid;
            }
            // Alle zu diesem Zeitpunkt verschickten Links gelten als benutzt – ein späterer Klick auf einen davon
            // meldet „bereits bestätigt“ statt „ungültig“.
            $this->setMeta($userId, self::META_USED, (string) json_encode(array_values(array_unique(array_column($entries, 'h')))));
        } catch (\Throwable $e) {
            $this->logger->error('E-Mail-Bestätigung fehlgeschlagen.', [
                'user_id' => $userId,
                'exception' => $e->getMessage(),
            ]);
            return ['success' => false, 'message' => 'Die Bestätigung konnte gerade nicht verarbeitet werden.'];
        }

        return ['success' => true, 'message' => 'Ihre E-Mail-Adresse ist bestätigt. Sie können sich jetzt anmelden.'];
    }

    /**
     * Ein abgeschlossener Passwort-Reset belegt den Zugriff auf das Postfach und bestätigt damit
     * auch ein noch unbestätigtes Konto. Bei bereits aktiven Konten ohne Nachweis (Bestand, Registrierung
     * ohne Verifizierungspflicht, Admin-Anlage) wird nur der Nachweis `email_verified_at` nachgetragen.
     *
     * @return bool true, wenn ein unbestätigtes Konto aktiviert wurde
     */
    public function markVerifiedByEmail(string $email): bool
    {
        $userId = (int) $this->db->get_var(
            "SELECT id FROM {$this->prefix}users WHERE email = ? AND status = ? LIMIT 1",
            [$email, self::STATUS_UNVERIFIED]
        );
        if ($userId > 0) {
            return $this->activate($userId, 'password_reset');
        }

        try {
            $activeId = (int) $this->db->get_var(
                "SELECT id FROM {$this->prefix}users WHERE email = ? AND status = 'active' LIMIT 1",
                [$email]
            );
            if ($activeId > 0 && trim((string) ($this->getMeta($activeId, self::META_VERIFIED_AT) ?? '')) === '') {
                $this->confirmActiveAddress($activeId, 'password_reset');
            }
        } catch (\Throwable $e) {
            // Der Passwort-Reset selbst darf am fehlenden Nachweis nicht scheitern.
            $this->logger->warning('Bestätigungsnachweis konnte nicht nachgetragen werden.', [
                'exception' => $e->getMessage(),
            ]);
        }

        return false;
    }

    private function activate(int $userId, string $via): bool
    {
        $stmt = $this->db->execute(
            "UPDATE {$this->prefix}users SET status = 'active' WHERE id = ? AND status = ?",
            [$userId, self::STATUS_UNVERIFIED]
        );
        if ($stmt->rowCount() < 1) {
            return false;
        }

        $this->db->execute(
            "DELETE FROM {$this->prefix}user_meta WHERE user_id = ? AND meta_key IN (?, ?)",
            [$userId, self::META_TOKEN, self::META_EXPIRES]
        );
        $this->setMeta($userId, self::META_VERIFIED_AT, date('Y-m-d H:i:s'));

        AuditLogger::instance()->log(
            AuditLogger::CAT_AUTH,
            'auth.email_verified',
            'E-Mail-Adresse bestätigt, Konto aktiviert',
            'user',
            $userId,
            ['via' => $via],
            'info'
        );

        // Folgeaudit OFFEN-22: Gastbestellungen erst mit bestätigter Adresse dem Konto zuordnen (vgl. SEC-36).
        $email = (string) ($this->db->get_var("SELECT email FROM {$this->prefix}users WHERE id = ?", [$userId]) ?? '');
        EmailChangeService::getInstance()->assignGuestOrders($userId, $email);

        Hooks::doAction('user_email_verified', $userId);

        return true;
    }

    private function buildVerificationUrl(int $userId, string $token, ?string $locale): string
    {
        $path = self::PATH;
        try {
            $path = ContentLocalizationService::getInstance()->buildLocalizedPath($path, $this->resolveLocale($locale));
        } catch (\Throwable) {
        }

        $siteUrl = rtrim(defined('SITE_URL') ? (string) SITE_URL : '', '/');

        return $siteUrl . $path . '?' . http_build_query(['uid' => $userId, 'token' => $token], '', '&', PHP_QUERY_RFC3986);
    }

    private function resolveLocale(?string $locale): string
    {
        $locale = trim((string) $locale);
        if ($locale === '' && PHP_SAPI !== 'cli') {
            try {
                $locale = Router::instance()->getRequestLocale();
            } catch (\Throwable) {
                $locale = '';
            }
        }

        return $locale !== '' ? $locale : 'de';
    }

    /**
     * Neuen Bestätigungs-Token anlegen; noch gültige ältere bleiben gültig (höchstens MAX_ACTIVE_TOKENS).
     * Gespeichert werden nur SHA-256-Hashes mit Ablaufzeit.
     */
    private function issueToken(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $now = time();
        $entries = array_values(array_filter($this->tokenEntries($userId), static fn (array $e): bool => $e['e'] >= $now));
        $entries[] = ['h' => hash('sha256', $token), 'e' => $now + self::TOKEN_TTL_SECONDS];
        $entries = array_slice($entries, -self::MAX_ACTIVE_TOKENS);
        $this->setMeta($userId, self::META_TOKEN, (string) json_encode($entries));
        $this->setMeta($userId, self::META_EXPIRES, (string) max(array_column($entries, 'e')));

        return $token;
    }

    /**
     * Gespeicherte Tokens: JSON-Liste `[{h, e}]` oder – aus Versionen vor dieser Änderung – ein einzelner Hash
     * mit Ablaufzeit in META_EXPIRES.
     *
     * @return list<array{h:string,e:int}>
     */
    private function tokenEntries(int $userId): array
    {
        $raw = trim((string) ($this->getMeta($userId, self::META_TOKEN) ?? ''));
        if ($raw === '') {
            return [];
        }
        if (preg_match('/^[a-f0-9]{64}$/', $raw) === 1) {
            return [['h' => $raw, 'e' => (int) ($this->getMeta($userId, self::META_EXPIRES) ?? 0)]];
        }
        $decoded = json_decode($raw, true);
        $entries = [];
        foreach (is_array($decoded) ? $decoded : [] as $entry) {
            if (is_array($entry) && is_string($entry['h'] ?? null) && preg_match('/^[a-f0-9]{64}$/', $entry['h']) === 1) {
                $entries[] = ['h' => $entry['h'], 'e' => (int) ($entry['e'] ?? 0)];
            }
        }

        return $entries;
    }

    /** @return list<string> */
    private function usedHashes(int $userId): array
    {
        $decoded = json_decode((string) ($this->getMeta($userId, self::META_USED) ?? ''), true);

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }

    private function findUnverifiedUser(int $userId): ?object
    {
        if ($userId <= 0) {
            return null;
        }

        return $this->db->get_row(
            "SELECT id, username, email, display_name FROM {$this->prefix}users WHERE id = ? AND status = ? LIMIT 1",
            [$userId, self::STATUS_UNVERIFIED]
        );
    }

    private function checkIdentifierRateLimit(string $identifier, string $action, int $maxAttempts, int $timeWindow): bool
    {
        try {
            $count = (int) $this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}login_attempts WHERE username = ? AND action = ? AND attempted_at >= ?",
                [
                    Security::normalizeRateLimitIdentifier($identifier),
                    Security::normalizeRateLimitAction($action),
                    date('Y-m-d H:i:s', time() - $timeWindow),
                ]
            );

            return $count < $maxAttempts;
        } catch (\Throwable) {
            return Security::checkRateLimit($action . '_' . hash('sha256', $identifier), $maxAttempts, $timeWindow);
        }
    }

    private function getMeta(int $userId, string $key): ?string
    {
        $value = $this->db->get_var(
            "SELECT meta_value FROM {$this->prefix}user_meta WHERE user_id = ? AND meta_key = ? LIMIT 1",
            [$userId, $key]
        );

        return $value !== null && $value !== false ? (string) $value : null;
    }

    private function setMeta(int $userId, string $key, string $value): void
    {
        $this->db->execute(
            "INSERT INTO {$this->prefix}user_meta (user_id, meta_key, meta_value) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
            [$userId, $key, $value]
        );
    }
}
