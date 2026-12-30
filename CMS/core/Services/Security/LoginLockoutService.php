<?php
declare(strict_types=1);

namespace CMS\Services\Security;

use CMS\Auth;
use CMS\Auth\LDAP\LdapAuthProvider;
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
 *
 * Seit 4.3.3 hebt clearLdap() die Sperre je Verzeichniskonto der Anmeldung mit Firmenkonto über Anmeldenamen oder DN auf,
 * auch ohne lokales Konto (`user:unlock --ldap`, Audit 4.3 REST-05).
 */
final class LoginLockoutService
{
    /** Kennungen je `login_attempts.action`, die zum Konto gehören. */
    public const SCOPES = ['login', 'mfa'];

    /** Audit 4.3 REST-05 (4.3.3): Ergebnis der Verzeichnissuche in clearLdap() (`data.ldap_directory` von `user:unlock --ldap`). */
    public const LDAP_DIRECTORY_FOUND = 'found';
    public const LDAP_DIRECTORY_NOT_FOUND = 'not_found';
    public const LDAP_DIRECTORY_UNAVAILABLE = 'unavailable';
    public const LDAP_DIRECTORY_NOT_CONFIGURED = 'not_configured';
    /** Eingabe ist ein DN (keine Suche nötig) oder leer. */
    public const LDAP_DIRECTORY_SKIPPED = 'skipped';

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
            $keys[] = ['action' => Auth::ACCOUNT_FAILURE_ACTION, 'identifiers' => ['uid:' . $userId, 'login:' . mb_strtolower($username, 'UTF-8'), 'login:' . mb_strtolower($email, 'UTF-8'),
                'ldap:' . mb_strtolower($username, 'UTF-8'), 'ldap:' . mb_strtolower($email, 'UTF-8')], 'ip' => null];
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

        return self::deleteKeys($keys);
    }

    /**
     * Audit 4.3 REST-05 (4.3.3): Sperre je Verzeichniskonto der Anmeldung mit Firmenkonto über Anmeldenamen, E-Mail-Adresse
     * oder DN aufheben, auch ohne lokales Konto (gesperrte erste Anmeldung). Einen Namen löst das Verzeichnis zum DN auf (gleicher
     * Suchfilter wie die Anmeldung); ein DN wird direkt verwendet. Dazu kommen die Sperre unter dem eingegebenen Namen, der DN
     * eines lokalen Kontos mit genau diesem Benutzernamen oder dieser Adresse und die Verzögerung je Konto für den Namen.
     * Anmeldeversuche, die in die Sperre je IP zählen, nur mit `$ip` (wie clear()).
     *
     * @return array{removed: int, directory: string, local_user_id: ?int}
     */
    public static function clearLdap(string $nameOrDn, ?string $ip = null): array
    {
        $name = Auth::normalizeLoginIdentifier($nameOrDn);
        if ($name === '') {
            return ['removed' => 0, 'directory' => self::LDAP_DIRECTORY_SKIPPED, 'local_user_id' => null];
        }
        // Ein Namensschlüssel trifft nie einen DN-Schlüssel; beide zu löschen ist unschädlich.
        $ldapKeys = [Auth::ldapLockKey('name', $name), Auth::ldapLockKey('dn', $name)];
        $isDn = str_contains($name, '=');
        if ($isDn) {
            // „uid=x, ou=y“ mit Leerzeichen wie „uid=x,ou=y“ aus dem Verzeichnis. Maskierte Zeichen im Wert („CN=Muster\, Lena“)
            // bleiben samt folgendem Leerzeichen unverändert, denn das Verzeichnis liefert sie so.
            $ldapKeys[] = Auth::ldapLockKey('dn', preg_replace('/(?<!\\\\)\s*(?<!\\\\)([,=+])\s*/u', '$1', $name) ?? $name);
        }

        $db = Database::instance();
        $localUserId = null;
        $linked = $db->get_row(
            "SELECT u.id, m.meta_value FROM {$db->getPrefix()}users u
             JOIN {$db->getPrefix()}user_meta m ON m.user_id = u.id AND m.meta_key = 'ldap_dn'
             WHERE u.username = ? OR u.email = ? LIMIT 1",
            [$name, $name]
        );
        if ($linked !== null && trim((string) $linked->meta_value) !== '') {
            $ldapKeys[] = Auth::ldapLockKey('dn', trim((string) $linked->meta_value));
            $localUserId = (int) $linked->id;
        }

        $provider = LdapAuthProvider::instance();
        if ($isDn) {
            $directory = self::LDAP_DIRECTORY_SKIPPED;
        } elseif (!$provider->isConfigured()) {
            $directory = self::LDAP_DIRECTORY_NOT_CONFIGURED;
        } else {
            $dn = $provider->findDn($name);
            if ($dn === null) {
                $directory = self::LDAP_DIRECTORY_UNAVAILABLE;
            } elseif ($dn === '') {
                $directory = self::LDAP_DIRECTORY_NOT_FOUND;
            } else {
                $directory = self::LDAP_DIRECTORY_FOUND;
                $ldapKeys[] = Auth::ldapLockKey('dn', $dn);
            }
        }

        $keys = [
            ['action' => Auth::LDAP_FAILURE_ACTION, 'identifiers' => $ldapKeys, 'ip' => null],
            // Verzögerung je Konto unter dem eingegebenen Namen (Auth::loginViaLdap(), Auth::loginAccountKey() ohne lokales Konto).
            ['action' => Auth::ACCOUNT_FAILURE_ACTION, 'identifiers' => ['ldap:' . mb_strtolower($name, 'UTF-8'), 'login:' . mb_strtolower($name, 'UTF-8')], 'ip' => null],
        ];
        if ($ip !== null && $ip !== '') {
            $keys[] = ['action' => 'login', 'identifiers' => [$name], 'ip' => $ip];
        }

        return ['removed' => self::deleteKeys($keys), 'directory' => $directory, 'local_user_id' => $localUserId];
    }

    /**
     * @param list<array{action: string, identifiers: list<string>, ip: ?string}> $keys
     * @return int entfernte Einträge
     */
    private static function deleteKeys(array $keys): int
    {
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
            static fn (string $identifier): bool => !in_array($identifier, ['', 'login:', 'ldap:'], true)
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
