<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Cli\AbstractCommand;
use CMS\Cli\Input;
use CMS\Cli\Output;
use CMS\Cli\UsageException;
use CMS\Ops\RunResult;
use CMS\Services\Security\LoginLockoutService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * `user:unlock` (4.3.0): Anmelde- und MFA-Sperren eines Kontos aufheben (`LoginLockoutService::clear()`).
 *
 * Seit 4.3.2 (Audit 4.3 CLI-04) bleiben Anmeldeversuche, die in die Sperre je IP zählen, ohne `--ip=<adresse>` stehen
 * (sonst bekäme ein Angreifer gegen das Konto neue Versuche); `data.per_address_attempts_kept` und eine Warnung nennen sie.
 * Audit 4.3 CLI-04 (Nacharbeit): Der Schlüssel enthält keinen Teil, den der Redactor als Personenbezug liest (`ip`, `email` …),
 * damit der Zählwert ohne Ausnahme im Redactor in Ausgabe und Audit lesbar bleibt.
 */
final class UserUnlockCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Anmeldesperre eines Kontos aufheben';
    }

    public function options(): array
    {
        return UserLookup::OPTION + ['ip' => ['value' => true, 'description' => 'zusätzlich die Anmeldeversuche mit diesem Konto von dieser IP-Adresse entfernen (Sperre je IP)']];
    }

    public function writes(): bool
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
        $ip = $input->option('ip');
        if ($ip !== null) {
            $ip = trim($ip);
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                throw new UsageException('invalid_value', '--ip erwartet eine IPv4- oder IPv6-Adresse.');
            }
            // Gleiche Schreibweise wie gespeichert (z. B. IPv6 verkürzt).
            $ip = (string) inet_ntop((string) inet_pton($ip));
        }
        $user = UserLookup::fromInput($input);
        if ($user === null) {
            return RunResult::failure(RunResult::ERROR, 'user_not_found', 'Kein Konto zu --user gefunden.');
        }
        $removed = LoginLockoutService::clear((int) $user->id, (string) $user->username, (string) $user->email, LoginLockoutService::SCOPES, $ip);
        $kept = LoginLockoutService::countIpAttempts((string) $user->username, (string) $user->email);
        $warnings = $kept > 0
            ? ['Noch ' . $kept . ' Anmeldeversuch(e) mit diesem Konto zählen in die Sperre je IP-Adresse; sie verfallen mit der Sperrdauer. Die IP-Adresse des Kontoinhabers gibt --ip=<adresse> frei.']
            : [];

        return RunResult::ok(
            $removed > 0 ? 'Anmeldesperre für „' . (string) $user->username . '“ aufgehoben.' : 'Für „' . (string) $user->username . '“ bestand keine Anmeldesperre.',
            UserLookup::describe($user) + ['removed_attempts' => $removed, 'per_address_attempts_kept' => $kept],
            $warnings
        );
    }
}
