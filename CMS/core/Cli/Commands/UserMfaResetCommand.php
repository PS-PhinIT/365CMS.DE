<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Auth;
use CMS\Auth\MFA\TotpAdapter;
use CMS\Auth\Passkey\WebAuthnAdapter;
use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Cli\UsageException;
use CMS\Logger;
use CMS\Ops\RunResult;
use CMS\Services\MailService;
use CMS\Services\Security\LoginLockoutService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `user:mfa-reset` (4.3.0): Notfallzugang, wenn das zweite Gerät verloren ist. Entfernt TOTP-Geheimnis und
 * Backup-Codes (`TotpAdapter::disable()`, Audit `mfa_disabled`) und die MFA-Fehlversuche, und informiert das Konto
 * per Mail. Zerstörend: verlangt eine Bestätigung, der Eintrag `cli.user:mfa-reset` hat den Schweregrad `warning`.
 *
 * Seit 4.3.2 (Audit 4.3 CLI-05): Passkeys melden ohne TOTP allein an; `--end-sessions` beendet alle Sitzungen und
 * API-Tokens (`Auth::revokeAllSessions()`, Initiator `cli`). Seit 4.3.3 entfernt der Befehl standardmäßig alle
 * Passkeys des Kontos (Audit `passkeys_revoked`, `data.passkeys_revoked`), auch ohne TOTP; `--keep-passkeys` behält
 * sie (Warnung, `data.passkeys`). `--revoke-passkeys` bleibt als wirkungsloser Kompatibilitätsschalter erlaubt;
 * zusammen mit `--keep-passkeys`: Exit 2 `invalid_option`.
 */
final class UserMfaResetCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Zwei-Faktor-Anmeldung eines Kontos zurücksetzen (Notfallzugang)';
    }

    public function options(): array
    {
        return UserLookup::OPTION + [
            'keep-passkeys' => ['description' => 'Passkeys des Kontos behalten (Standard seit 4.3.3: alle entfernen)'],
            'revoke-passkeys' => ['description' => 'veraltet, ohne Wirkung: Passkeys werden seit 4.3.3 standardmäßig entfernt'],
            'end-sessions' => ['description' => 'alle Sitzungen und API-Tokens des Kontos beenden'],
        ];
    }

    public function destructive(): bool
    {
        return true;
    }

    public function auditCategory(): string
    {
        return 'security';
    }

    public function auditMetadata(RunResult $result): array
    {
        return UserLookup::auditMetadata($result);
    }

    public function execute(Input $input, Output $output): RunResult
    {
        // Audit 4.3 CLI-05: Widersprüchliche Schalter vor jeder Änderung abweisen.
        $keep = $input->flag('keep-passkeys');
        if ($keep && $input->flag('revoke-passkeys')) {
            throw new UsageException('invalid_option', 'Die Optionen --keep-passkeys und --revoke-passkeys schließen sich aus.');
        }
        $user = UserLookup::fromInput($input);
        if ($user === null) {
            return RunResult::failure(RunResult::ERROR, 'user_not_found', 'Kein Konto zu --user gefunden.');
        }
        $data = UserLookup::describe($user);
        $userId = (int) $user->id;
        $name = (string) $user->username;
        $totp = TotpAdapter::instance();
        $totpReset = false;
        if ($totp->isEnabled($userId)) {
            $totp->disable($userId);
            LoginLockoutService::clear($userId, '', '', ['mfa']);
            $totpReset = true;
        }
        // Audit 4.3 CLI-05 (seit 4.3.3): Ohne TOTP meldet jeder Passkey allein an (auch ohne User Verification);
        // deshalb standardmäßig alle entfernen, `--keep-passkeys` behält sie.
        $passkeys = WebAuthnAdapter::instance();
        $revoked = $keep ? 0 : $passkeys->deleteAllForUser($userId);
        $remaining = count($passkeys->getCredentialIdsForUser($userId));
        $endSessions = $input->flag('end-sessions');
        $sessionsEnded = $endSessions && Auth::instance()->revokeAllSessions($userId, 'cli');
        $data += ['two_factor_reset' => $totpReset, 'passkeys_revoked' => $revoked, 'passkeys' => $remaining, 'sessions_ended' => $sessionsEnded];
        $warnings = $remaining > 0
            ? ['Das Konto hat weiterhin ' . $remaining . ' Passkey(s)' . ($keep ? ' (--keep-passkeys)' : '') . '; sie melden ohne weiteren Faktor an.']
            : [];

        if (!$totpReset && $revoked === 0 && !$endSessions) {
            return RunResult::ok(
                $remaining > 0
                    ? 'Für „' . $name . '“ ist kein TOTP eingerichtet; nichts geändert.'
                    : 'Für „' . $name . '“ ist keine Zwei-Faktor-Anmeldung eingerichtet; nichts geändert.',
                $data + ['notified' => false],
                $warnings
            );
        }

        $notified = false;
        if ($totpReset || $revoked > 0) {
            $notified = self::notify($user, $totpReset, $revoked, $sessionsEnded);
            if (!$notified) {
                $warnings[] = 'Die Benachrichtigung an das Konto ließ sich nicht senden (Mail-Einstellungen prüfen).';
            }
        }
        if ($endSessions && !$sessionsEnded) {
            return RunResult::failure(RunResult::ERROR, 'sessions_end_failed', 'Die Sitzungen ließen sich nicht beenden (Details im Server-Log).', $data + ['notified' => $notified]);
        }

        $message = $totpReset
            ? 'Zwei-Faktor-Anmeldung für „' . $name . '“ zurückgesetzt; bei der nächsten Anmeldung neu einrichten.'
            : 'Für „' . $name . '“ war kein TOTP eingerichtet.';
        if ($revoked > 0) {
            $message .= ' ' . $revoked . ' Passkey(s) entfernt.';
        }
        if ($sessionsEnded) {
            $message .= ' Alle Sitzungen und API-Tokens beendet.';
        }

        return RunResult::ok($message, $data + ['notified' => $notified], $warnings);
    }

    private static function notify(object $user, bool $totpReset, int $revokedPasskeys, bool $sessionsEnded): bool
    {
        $site = defined('SITE_NAME') ? (string) SITE_NAME : '365CMS';
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $account = '<p>Für das Konto <strong>' . $escape((string) $user->username) . '</strong> bei ' . $escape($site);
        $body = ($totpReset
                ? $account . ' wurde die Zwei-Faktor-Anmeldung von der Administration zurückgesetzt. Bei der nächsten Anmeldung muss sie neu eingerichtet werden.</p>'
                    . ($revokedPasskeys > 0 ? '<p>Dabei wurden auch alle Passkeys des Kontos entfernt; sie müssen neu registriert werden.</p>' : '')
                : $account . ' wurden alle Passkeys von der Administration entfernt; sie müssen neu registriert werden.</p>')
            . ($sessionsEnded ? '<p>Alle Sitzungen wurden beendet.</p>' : '')
            . '<p>Wurde das nicht veranlasst, bitte sofort das Passwort ändern und die Administration informieren.</p>';
        try {
            return MailService::getInstance()->send((string) $user->email, $site . ': Zwei-Faktor-Anmeldung zurückgesetzt', $body);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('cli')->warning('Benachrichtigung nach MFA-Rücksetzung fehlgeschlagen.', ['user_id' => (int) $user->id, 'exception_class' => $e::class]);

            return false;
        }
    }
}
