<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Auth\MFA\TotpAdapter;
use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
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
 */
final class UserMfaResetCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Zwei-Faktor-Anmeldung eines Kontos zurücksetzen (Notfallzugang)';
    }

    public function options(): array
    {
        return UserLookup::OPTION;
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
        $user = UserLookup::fromInput($input);
        if ($user === null) {
            return RunResult::failure(RunResult::ERROR, 'user_not_found', 'Kein Konto zu --user gefunden.');
        }
        $data = UserLookup::describe($user);
        $totp = TotpAdapter::instance();
        if (!$totp->isEnabled((int) $user->id)) {
            return RunResult::ok('Für „' . (string) $user->username . '“ ist keine Zwei-Faktor-Anmeldung eingerichtet; nichts geändert.', $data + ['two_factor_reset' => false]);
        }

        $totp->disable((int) $user->id);
        LoginLockoutService::clear((int) $user->id, '', '', ['mfa']);
        $notified = self::notify($user);

        return RunResult::ok(
            'Zwei-Faktor-Anmeldung für „' . (string) $user->username . '“ zurückgesetzt; bei der nächsten Anmeldung neu einrichten.',
            $data + ['two_factor_reset' => true, 'notified' => $notified],
            $notified ? [] : ['Die Benachrichtigung an das Konto ließ sich nicht senden (Mail-Einstellungen prüfen).']
        );
    }

    private static function notify(object $user): bool
    {
        $site = defined('SITE_NAME') ? (string) SITE_NAME : '365CMS';
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $body = '<p>Für das Konto <strong>' . $escape((string) $user->username) . '</strong> bei ' . $escape($site)
            . ' wurde die Zwei-Faktor-Anmeldung von der Administration zurückgesetzt. Bei der nächsten Anmeldung muss sie neu eingerichtet werden.</p>'
            . '<p>Wurde das nicht veranlasst, bitte sofort das Passwort ändern und die Administration informieren.</p>';
        try {
            return MailService::getInstance()->send((string) $user->email, $site . ': Zwei-Faktor-Anmeldung zurückgesetzt', $body);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('cli')->warning('Benachrichtigung nach MFA-Rücksetzung fehlgeschlagen.', ['user_id' => (int) $user->id, 'exception_class' => $e::class]);

            return false;
        }
    }
}
