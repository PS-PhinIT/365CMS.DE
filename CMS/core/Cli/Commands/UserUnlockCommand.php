<?php
declare(strict_types=1);

namespace CMS\Cli\Commands;

use CMS\Auth;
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
 *
 * Seit 4.3.3 (Audit 4.3 REST-05) hebt `--ldap=<name|DN>` die Sperre je Verzeichniskonto der Anmeldung mit Firmenkonto auf,
 * auch ohne lokales Konto (`LoginLockoutService::clearLdap()`); genau eine der Optionen `--user` und `--ldap` ist anzugeben.
 */
final class UserUnlockCommand extends AbstractCommand
{
    public function description(): string
    {
        return 'Anmeldesperre eines Kontos aufheben';
    }

    public function options(): array
    {
        // Audit 4.3 REST-05: --user ist nicht mehr Pflicht (eigene Definition; UserLookup::OPTION nutzen die anderen user:*-Befehle).
        return [
            'user' => ['value' => true, 'description' => 'Konto: ID, Benutzername oder E-Mail-Adresse (oder --ldap)'],
            'ldap' => ['value' => true, 'description' => 'Verzeichniskonto der Anmeldung mit Firmenkonto: Anmeldename, E-Mail-Adresse oder DN; auch ohne lokales Konto (gesperrte erste Anmeldung)'],
            'ip' => ['value' => true, 'description' => 'zusätzlich die Anmeldeversuche mit diesem Konto von dieser IP-Adresse entfernen (Sperre je IP)'],
        ];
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
        return UserLookup::auditMetadata($result)
            + (is_int($result->data['local_user_id'] ?? null) ? ['target_user_id' => $result->data['local_user_id']] : [])
            + (isset($result->data['ldap_directory']) ? ['ldap_directory' => (string) $result->data['ldap_directory']] : []);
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
        $userValue = trim((string) $input->option('user', ''));
        $ldapValue = trim((string) $input->option('ldap', ''));
        if ($userValue !== '' && $ldapValue !== '') {
            throw new UsageException('invalid_option', 'Genau eine der Optionen --user oder --ldap angeben.');
        }
        if ($userValue === '' && $ldapValue === '') {
            throw new UsageException('missing_value', 'Die Option --user oder --ldap fehlt (Konto: ID, Benutzername oder E-Mail-Adresse; Verzeichniskonto: Anmeldename oder DN).');
        }
        if ($ldapValue !== '') {
            return $this->unlockLdap($ldapValue, $ip);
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

    /** Audit 4.3 REST-05: `--ldap` – Sperre je Verzeichniskonto ohne lokales Konto aufheben. Der Wert erscheint nicht in der Meldung. */
    private function unlockLdap(string $value, ?string $ip): RunResult
    {
        $result = LoginLockoutService::clearLdap($value, $ip);
        $kept = LoginLockoutService::countIpAttempts(Auth::normalizeLoginIdentifier($value), '');
        $warnings = [];
        if ($kept > 0) {
            $warnings[] = 'Noch ' . $kept . ' Anmeldeversuch(e) mit diesem Konto zählen in die Sperre je IP-Adresse; sie verfallen mit der Sperrdauer. Die IP-Adresse des Kontoinhabers gibt --ip=<adresse> frei.';
        }
        if ($result['directory'] === LoginLockoutService::LDAP_DIRECTORY_UNAVAILABLE) {
            $warnings[] = 'Das Verzeichnis war nicht erreichbar (oder der Konsole fehlt die PHP-Erweiterung ldap); aufgehoben ist nur die Sperre unter dem eingegebenen Namen'
                . ($result['local_user_id'] !== null ? ', und die des verknüpften lokalen Kontos' : '')
                . '. Die Sperre eines vorhandenen Verzeichniseintrags hebt --ldap=<DN> auf.';
        } elseif ($result['directory'] === LoginLockoutService::LDAP_DIRECTORY_NOT_CONFIGURED) {
            $warnings[] = 'LDAP ist nicht eingerichtet (LDAP_HOST, LDAP_BASE_DN); aufgehoben ist nur die Sperre unter dem eingegebenen Namen oder DN. Die Sperre eines vorhandenen Verzeichniseintrags hebt --ldap=<DN> auf.';
        }
        if ($result['local_user_id'] !== null) {
            $warnings[] = 'Zum Namen gehört das lokale Konto mit ID ' . $result['local_user_id'] . '; dessen übrige Sperren (Verzögerung je Konto, zweiter Faktor) hebt user:unlock --user=' . $result['local_user_id'] . ' auf.';
        }

        return RunResult::ok(
            $result['removed'] > 0 ? 'Sperre der Anmeldung mit Firmenkonto aufgehoben.' : 'Für dieses Verzeichniskonto bestand keine Sperre.',
            ['ldap_directory' => $result['directory'], 'removed_attempts' => $result['removed'], 'per_address_attempts_kept' => $kept]
                + ($result['local_user_id'] !== null ? ['local_user_id' => $result['local_user_id']] : []),
            $warnings
        );
    }
}
