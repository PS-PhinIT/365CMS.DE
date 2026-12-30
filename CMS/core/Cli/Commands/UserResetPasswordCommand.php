<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Cli\SecretInput;
use CMS\Cli\UsageException;
use CMS\Ops\RunResult;
use CMS\Services\CmsAuthPageService;
use CMS\Services\UserService;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `user:reset-password` (4.3.0): neues Passwort über `--password-stdin` setzen (Richtlinie und Verlauf wie im Admin,
 * `UserService::updateUser()`) oder mit `--send-link` den Link „Passwort vergessen“ an die hinterlegte Adresse senden.
 */
final class UserResetPasswordCommand extends AbstractCommand
{
    /** @var \Closure(): string */
    private \Closure $secret;

    /** @param ?\Closure(): string $secret liest das Passwort; Standard {@see SecretInput::read()} */
    public function __construct(?\Closure $secret = null)
    {
        $this->secret = $secret ?? static fn (): string => SecretInput::read();
    }

    public function description(): string
    {
        return 'Passwort eines Kontos setzen (STDIN) oder Link zum Zurücksetzen senden';
    }

    public function options(): array
    {
        return UserLookup::OPTION + [
            'password-stdin' => ['description' => 'neues Passwort von STDIN lesen'],
            'send-link' => ['description' => 'Link zum Zurücksetzen an die E-Mail-Adresse des Kontos senden'],
        ];
    }

    public function writes(): bool
    {
        return true;
    }

    public function auditCategory(): string
    {
        return 'user';
    }

    public function auditMetadata(RunResult $result): array
    {
        return UserLookup::auditMetadata($result);
    }

    public function execute(Input $input, Output $output): RunResult
    {
        $stdin = $input->flag('password-stdin');
        $link = $input->flag('send-link');
        if ($stdin === $link) {
            throw new UsageException('invalid_option', 'Genau eine der Optionen --password-stdin oder --send-link angeben.');
        }
        $user = UserLookup::fromInput($input);
        if ($user === null) {
            return RunResult::failure(RunResult::ERROR, 'user_not_found', 'Kein Konto zu --user gefunden.');
        }
        $data = UserLookup::describe($user);

        if ($link) {
            if (!in_array((string) $user->status, ['active', 'unverified'], true)) {
                return RunResult::failure(RunResult::ERROR, 'user_inactive', 'Das Konto ist nicht aktiv (' . (string) $user->status . '); es wird kein Link gesendet.', $data);
            }
            if (\CMS\Auth\AuthManager::instance()->isDirectoryManaged((int) $user->id)) {
                return RunResult::failure(RunResult::ERROR, 'directory_account', 'Das Passwort dieses Kontos verwaltet das Verzeichnis (LDAP); es wird kein Link gesendet. Ein lokales Passwort setzt nur --password-stdin.', $data);
            }
            // Direkt statt über requestPasswordReset(): Das öffentliche Formular meldet immer Erfolg (keine
            // Kontoermittlung) und drosselt je IP; hier zählt, ob die Mail wirklich übergeben wurde.
            if (!CmsAuthPageService::getInstance()->sendPasswordResetLink((string) $user->email)) {
                return RunResult::failure(RunResult::ERROR, 'reset_link_failed', 'Die Mail mit dem Link ließ sich nicht senden (Mail-Einstellungen prüfen).', $data);
            }

            return RunResult::ok('Link zum Zurücksetzen an die Adresse des Kontos zum Versand übergeben.', $data + ['method' => 'link']);
        }

        $result = UserService::getInstance()->updateUser((int) $user->id, ['password' => ($this->secret)()]);
        if ($result instanceof WP_Error) {
            $failed = UserCreateCommand::failure($result);

            return RunResult::failure($failed->status, $failed->code, $failed->message, $data);
        }

        return RunResult::ok('Neues Passwort für „' . (string) $user->username . '“ gesetzt.', $data + ['method' => 'stdin']);
    }
}
