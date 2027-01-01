<?php
/**
 * Zugang zur Upload-Seite (4.5.2): die eine Stelle, die sagt, ob und mit welchen Grenzen diese Anfrage einsenden darf.
 *
 * grant() liest Einstellungen, Konto und Einladung jedes Mal neu. Die Sitzung merkt sich nur, womit jemand sich ausgewiesen hat: den
 * Fingerabdruck des Passwort-Hashs und den Hash des Einladungslinks. Ein neues Passwort oder ein Widerruf wirkt deshalb beim nächsten Teilstück.
 *
 * @package CMSv2\Core\Services\PublicUpload
 */

declare(strict_types=1);

namespace CMS\Services\PublicUpload;

use CMS\Auth;
use CMS\Security;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

final class UploadAccess
{
    public const SESSION_KEY = 'cms_public_upload';

    /** Versuche je Adresse und Fehlversuche insgesamt im Zeitfenster. */
    public const PASSWORD_TRIES = 20;
    public const PASSWORD_FAILURES_TOTAL = 200;
    public const INVITATION_TRIES = 30;
    public const WINDOW = 900;
    private const PASSWORD_ACTION = 'public_upload_password';
    private const PASSWORD_TOTAL_ACTION = 'public_upload_password_all';
    private const INVITATION_ACTION = 'public_upload_invitation';

    private static ?self $instance = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self(PublicUploadSettings::getInstance(), UploadInvitationService::getInstance());
    }

    public function __construct(private readonly PublicUploadSettings $settings, private readonly UploadInvitationService $invitations)
    {
    }

    /**
     * Erlaubnis für diese Anfrage oder null. Bei mehreren passenden Zugängen gilt der erste: Einladung, Anmeldung, Passwort, offen.
     */
    public function grant(): ?UploadGrant
    {
        foreach (['invitation', 'login', 'password', 'open'] as $mode) {
            $grant = $this->byMode($mode);
            if ($grant !== null) {
                return $grant;
            }
        }

        return null;
    }

    /** Gilt genau der Zugang noch, unter dem ein Upload begonnen hat? Ein anderer, der inzwischen passt, zählt nicht. */
    public function grantFor(string $key): ?UploadGrant
    {
        $grant = $this->byMode(explode(':', $key, 2)[0]);

        return $grant !== null && $grant->key() === $key ? $grant : null;
    }

    /**
     * Was die Seite anbieten soll, wenn grant() null liefert.
     *
     * @return array{enabled: bool, modes: list<string>, login: bool, password: bool, denied_role: bool} `login`/`password`: Anmeldung oder Passwortfeld anbieten;
     *         `denied_role`: angemeldet, aber die Rolle ist nicht zugelassen
     */
    public function options(): array
    {
        $enabled = $this->settings->isEnabled();
        $modes = $enabled ? $this->settings->accessModes() : [];
        $user = self::user();

        return [
            'enabled' => $enabled,
            'modes' => $modes,
            'login' => in_array('login', $modes, true) && $user === null,
            'password' => in_array('password', $modes, true) && $this->byMode('password') === null,
            'denied_role' => in_array('login', $modes, true) && $user !== null && $this->byMode('login') === null,
        ];
    }

    /** Passwort der Seite prüfen und die Sitzung freischalten. Jeder Fehlschlag, auch durch die Begrenzung, liefert dieselbe Meldung. */
    public function unlock(#[\SensitiveParameter] string $password, ?string $locale = null): true|WP_Error
    {
        $hash = $this->settings->passwordHash();
        $failed = new WP_Error('upload_password', UploadText::t('public_upload.error.password', $locale));
        if (!in_array('password', $this->settings->accessModes(), true) || !$this->settings->isEnabled()) {
            return $failed;
        }
        if (!Security::consumeDbRateLimit(Security::getClientIp(), self::PASSWORD_ACTION, self::PASSWORD_TRIES, self::WINDOW)
            || Security::countDbIdentifierAttempts('all', self::PASSWORD_TOTAL_ACTION, self::WINDOW) >= self::PASSWORD_FAILURES_TOTAL) {
            return $failed;
        }
        if ($password === '' || strlen($password) > 1000 || !Security::verifyPassword($password, $hash)) {
            Security::recordDbRateLimitAttempt(Security::getClientIp(), self::PASSWORD_TOTAL_ACTION, 'all');

            return $failed;
        }
        $_SESSION[self::SESSION_KEY]['password'] = self::fingerprint($hash);

        return true;
    }

    /** Einladungslink in die Sitzung übernehmen. Abgelaufen, widerrufen, verbraucht und unbekannt ergeben dieselbe Meldung. */
    public function acceptInvitation(#[\SensitiveParameter] string $token, ?string $locale = null): true|WP_Error
    {
        $ok = $this->settings->isEnabled() && in_array('invitation', $this->settings->accessModes(), true)
            && Security::consumeDbRateLimit(Security::getClientIp(), self::INVITATION_ACTION, self::INVITATION_TRIES, self::WINDOW)
            && $this->invitations->findByToken($token) !== null;
        if (!$ok) {
            return new WP_Error('upload_invitation', UploadText::t('public_upload.error.invitation', $locale));
        }
        $_SESSION[self::SESSION_KEY]['invitation'] = UploadInvitationService::hash($token);

        return true;
    }

    /** Hat die Sitzung eine Einladung, die nicht mehr gilt? Die Seite zeigt dann die Meldung dazu. */
    public function invitationLapsed(): bool
    {
        return is_string($_SESSION[self::SESSION_KEY]['invitation'] ?? null) && $this->byMode('invitation') === null;
    }

    private function byMode(string $mode): ?UploadGrant
    {
        if (!$this->settings->isEnabled() || !in_array($mode, $this->settings->accessModes(), true)) {
            return null;
        }
        $user = self::user();
        $userId = $user !== null ? (int) $user->id : 0;
        switch ($mode) {
            case 'login':
                $roles = (array) $this->settings->get('login_roles');
                if ($userId < 1 || ($roles !== [] && !in_array((string) ($user->role ?? ''), $roles, true))) {
                    return null;
                }

                return new UploadGrant('login', $this->settings->limits('login'), 'pu-u' . $userId, $userId);
            case 'password':
                $known = $_SESSION[self::SESSION_KEY]['password'] ?? null;
                if (!is_string($known) || !hash_equals(self::fingerprint($this->settings->passwordHash()), $known)) {
                    return null;
                }

                return new UploadGrant('password', $this->settings->limits('password'), self::guest(), $userId);
            case 'invitation':
                $hash = $_SESSION[self::SESSION_KEY]['invitation'] ?? null;
                $invitation = is_string($hash) ? $this->invitations->findByHash($hash) : null;
                if ($invitation === null) {
                    return null;
                }

                return new UploadGrant('invitation', $this->settings->limits('invitation', $invitation['limits']), self::guest(), $userId, (int) $invitation['id']);
            default:
                return new UploadGrant('open', $this->settings->limits('open'), self::guest(), $userId, 0, true);
        }
    }

    /** Zufällige Kennung des Gasts aus der Sitzung, nicht aus einem eigenen Cookie. */
    private static function guest(): string
    {
        $guest = $_SESSION[self::SESSION_KEY]['guest'] ?? null;
        if (!is_string($guest) || preg_match('/^[0-9a-f]{32}$/D', $guest) !== 1) {
            $guest = bin2hex(random_bytes(16));
            $_SESSION[self::SESSION_KEY]['guest'] = $guest;
        }

        return 'pu-g' . $guest;
    }

    private static function user(): ?object
    {
        return Auth::getCurrentUser();
    }

    private static function fingerprint(string $hash): string
    {
        return hash('sha256', 'public-upload|' . $hash);
    }
}
