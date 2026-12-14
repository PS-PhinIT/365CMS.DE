<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Cli\SecretInput;
use CMS\Cli\UsageException;
use CMS\Ops\RunResult;
use CMS\Services\UserService;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `user:create` (4.3.0): Konto anlegen wie *Benutzer → Neu* (`UserService::createUser()` mit Passwort-Richtlinie und
 * Verlauf). Das Passwort kommt nur über `--password-stdin`; ein schwaches Passwort ergibt Exit 1 ohne Konto.
 */
final class UserCreateCommand extends AbstractCommand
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
        return 'Konto anlegen (Passwort über STDIN)';
    }

    public function options(): array
    {
        return [
            'username' => ['value' => true, 'required' => true, 'description' => 'Benutzername'],
            'email' => ['value' => true, 'required' => true, 'description' => 'E-Mail-Adresse'],
            'role' => ['value' => true, 'description' => 'Rolle, Standard member (help zeigt keine Liste; ein falscher Wert nennt die Rollen)'],
            'password-stdin' => ['required' => true, 'description' => 'Passwort von STDIN lesen, im Terminal ohne Echo mit Wiederholung; nie als Argument'],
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
        $username = trim((string) $input->option('username', ''));
        $email = trim((string) $input->option('email', ''));
        if ($username === '' || $email === '') {
            throw new UsageException('missing_value', 'user:create braucht --username und --email.');
        }
        $service = UserService::getInstance();
        $role = $input->option('role', 'member');
        $roles = array_keys($service->getAvailableRoles());
        if (!in_array($role, $roles, true)) {
            throw new UsageException('invalid_value', 'Unbekannte Rolle „' . mb_substr($role, 0, 40) . '“; vorhanden: ' . implode(', ', $roles) . '.');
        }
        if (!$input->flag('password-stdin')) {
            throw new UsageException('missing_value', 'user:create braucht --password-stdin: Passwörter nimmt die Konsole nie als Argument an.');
        }
        $password = ($this->secret)();

        $result = $service->createUser(['username' => $username, 'email' => $email, 'password' => $password, 'role' => $role, 'status' => 'active']);
        if ($result instanceof WP_Error) {
            return self::failure($result);
        }

        return RunResult::ok('Konto „' . $username . '“ angelegt.', ['id' => (int) $result, 'username' => $username, 'role' => $role]);
    }

    /** Fehler von `UserService` als Laufergebnis; die Passwort-Richtlinie heißt `password_policy`. */
    public static function failure(WP_Error $error): RunResult
    {
        $code = $error->get_error_code();

        return RunResult::failure(RunResult::ERROR, $code === 'weak_password' ? 'password_policy' : ($code !== '' ? $code : 'user_failed'), $error->get_error_message());
    }
}
