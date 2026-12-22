<?php
declare(strict_types=1);

namespace CMS\Services\Security;

use CMS\Auth;
use CMS\Database;
use CMS\Security;
use CMS\Services\LoginThrottleSettings;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Anmeldesperren eines Kontos aufheben (4.3.0, Konsole `user:unlock` und `user:mfa-reset`).
 *
 * Bewusst getrennt von `Auth`: Der Passwort-Login setzt den MFA-Zähler nie zurück (Sicherheitsprüfung). Nur dieser
 * Dienst entfernt auf ausdrückliche Anweisung der Administration Fehlversuche, und nur die des einen Kontos;
 * Versuche anderer Konten von derselben IP bleiben bestehen. Anmeldeversuche, die in die Sperre je IP zählen (Aktion
 * `login`), entfernt er seit 4.3.2 nur für eine ausdrücklich genannte IP-Adresse: Sonst setzte er auch den Zähler eines
 * Angreifers zurück, der das Konto von seiner IP aus angreift (Audit 4.3 CLI-04).
 */
final class LoginLockoutService
{
    /** Kennungen je `login_attempts.action`, die zum Konto gehören. */
    public const SCOPES = ['login', 'mfa'];

    /**
     * @param list<string> $scopes `login`: Fehlversuche je Konto und seit 4.3.2 die Sperre je Verzeichniskonto der
     *                             Anmeldung mit Firmenkonto; Anmeldeversuche, die in die Sperre je IP zählen, nur mit
     *                             `$ip` und nur von dieser Adresse. `mfa`: Fehlversuche des zweiten Faktors
     * @param ?string $ip          IP-Adresse (Form wie gespeichert), deren Anmeldeversuche mit diesem Konto ebenfalls
     *                             entfernt werden (seit 4.3.2)
     * @return int entfernte Einträge
     */
    public static function clear(int $userId, string $username, string $email, array $scopes = self::SCOPES, ?string $ip = null): int
    {
        $keys = [];
        if (in_array('login', $scopes, true)) {
            $keys[] = ['action' => Auth::ACCOUNT_FAILURE_ACTION, 'identifiers' => ['uid:' . $userId, 'login:' . mb_strtolower($username, 'UTF-8'), 'login:' . mb_strtolower($email, 'UTF-8')], 'ip' => null];
            if ($ip !== null && $ip !== '') {
                $keys[] = ['action' => 'login', 'identifiers' => [$username, $email], 'ip' => $ip];
            }
            // Audit 4.3 REST-05: Sperre je Verzeichniskonto (DN aus user_meta ldap_dn, dazu eingegebene Namen ohne Eintrag).
            $ldapKeys = [];
            foreach ([$username, $email] as $name) {
                if (trim($name) !== '') {
                    $ldapKeys[] = Auth::ldapLockKey('name', $name);
                }
            }
            $ldapDn = self::ldapDn($userId);
            if ($ldapDn !== '') {
                $ldapKeys[] = Auth::ldapLockKey('dn', $ldapDn);
            }
            $keys[] = ['action' => Auth::LDAP_FAILURE_ACTION, 'identifiers' => $ldapKeys, 'ip' => null];
        }
        if (in_array('mfa', $scopes, true)) {
            $keys[] = ['action' => 'mfa_verify', 'identifiers' => ['user:' . $userId], 'ip' => null];
        }

        $db = Database::instance();
        $removed = 0;
        foreach ($keys as ['action' => $action, 'identifiers' => $identifiers, 'ip' => $keyIp]) {
            $identifiers = self::identifiers($identifiers);
            if ($identifiers === []) {
                continue;
            }
            $removed += $db->execute(
                "DELETE FROM {$db->getPrefix()}login_attempts WHERE action = ? AND username IN (" . implode(',', array_fill(0, count($identifiers), '?')) . ')'
                    . ($keyIp !== null ? ' AND ip_address = ?' : ''),
                [$action, ...$identifiers, ...($keyIp !== null ? [$keyIp] : [])]
            )->rowCount();
        }

        return $removed;
    }

    /**
     * Anmeldeversuche mit Benutzername oder E-Mail des Kontos, die noch in die Sperre je IP zählen (Fenster der
     * Sperrdauer wie in `Auth::login()`); 0 bei einem Datenbankfehler.
     */
    public static function countIpAttempts(string $username, string $email): int
    {
        $identifiers = self::identifiers([$username, $email]);
        if ($identifiers === []) {
            return 0;
        }
        try {
            $db = Database::instance();

            return (int) $db->get_var(
                "SELECT COUNT(*) FROM {$db->getPrefix()}login_attempts WHERE action = 'login' AND username IN (" . implode(',', array_fill(0, count($identifiers), '?')) . ') AND attempted_at >= ?',
                [...$identifiers, date('Y-m-d H:i:s', time() - LoginThrottleSettings::lockoutSeconds())]
            );
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @param list<string> $identifiers
     * @return list<string>
     */
    private static function identifiers(array $identifiers): array
    {
        return array_values(array_unique(array_filter(
            array_map(Security::normalizeRateLimitIdentifier(...), $identifiers),
            static fn (string $identifier): bool => $identifier !== '' && $identifier !== 'login:'
        )));
    }

    private static function ldapDn(int $userId): string
    {
        $db = Database::instance();

        return trim((string) ($db->get_var(
            "SELECT meta_value FROM {$db->getPrefix()}user_meta WHERE user_id = ? AND meta_key = 'ldap_dn' LIMIT 1",
            [$userId]
        ) ?? ''));
    }
}
