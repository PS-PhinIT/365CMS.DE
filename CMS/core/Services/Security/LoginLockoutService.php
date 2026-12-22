<?php
declare(strict_types=1);

namespace CMS\Services\Security;

use CMS\Auth;
use CMS\Database;
use CMS\Security;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Anmeldesperren eines Kontos aufheben (4.3.0, Konsole `user:unlock` und `user:mfa-reset`).
 *
 * Bewusst getrennt von `Auth`: Der Passwort-Login setzt den MFA-Zähler nie zurück (Sicherheitsprüfung). Nur dieser
 * Dienst entfernt auf ausdrückliche Anweisung der Administration Fehlversuche, und nur die des einen Kontos;
 * Versuche anderer Konten von derselben IP bleiben bestehen.
 */
final class LoginLockoutService
{
    /** Kennungen je `login_attempts.action`, die zum Konto gehören. */
    public const SCOPES = ['login', 'mfa'];

    /**
     * @param list<string> $scopes `login` (Fehlversuche je Konto, Anmeldeversuche mit Benutzername oder E-Mail, die in
     *                             die Sperre je IP zählen, und seit 4.3.2 die Sperre je Verzeichniskonto der Anmeldung mit
     *                             Firmenkonto), `mfa` (Fehlversuche des zweiten Faktors)
     * @return int entfernte Einträge
     */
    public static function clear(int $userId, string $username, string $email, array $scopes = self::SCOPES): int
    {
        $keys = [];
        if (in_array('login', $scopes, true)) {
            $keys[Auth::ACCOUNT_FAILURE_ACTION] = ['uid:' . $userId, 'login:' . mb_strtolower($username, 'UTF-8'), 'login:' . mb_strtolower($email, 'UTF-8')];
            $keys['login'] = [$username, $email];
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
            $keys[Auth::LDAP_FAILURE_ACTION] = $ldapKeys;
        }
        if (in_array('mfa', $scopes, true)) {
            $keys['mfa_verify'] = ['user:' . $userId];
        }

        $db = Database::instance();
        $removed = 0;
        foreach ($keys as $action => $identifiers) {
            $identifiers = array_values(array_unique(array_filter(
                array_map(Security::normalizeRateLimitIdentifier(...), $identifiers),
                static fn (string $identifier): bool => $identifier !== '' && $identifier !== 'login:'
            )));
            if ($identifiers === []) {
                continue;
            }
            $removed += $db->execute(
                "DELETE FROM {$db->getPrefix()}login_attempts WHERE action = ? AND username IN (" . implode(',', array_fill(0, count($identifiers), '?')) . ')',
                [$action, ...$identifiers]
            )->rowCount();
        }

        return $removed;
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
