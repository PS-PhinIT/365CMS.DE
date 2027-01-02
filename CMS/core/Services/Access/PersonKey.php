<?php
declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Security;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Prüfwert eines Postfachs (4.6.2), damit es eine Testphase je Person gibt, auch nach Löschen und neuem Anlegen des Kontos.
 *
 * HMAC mit dem Schlüssel der Installation und eigenem Zweck; Schreibweisen desselben Postfachs („+…“, Groß- und Kleinschreibung, Punkte
 * bei Gmail) ergeben denselben Wert. Er bleibt ein personenbezogenes Merkmal: nicht ausgeben, nicht protokollieren, nicht exportieren.
 */
final class PersonKey
{
    private function __construct()
    {
    }

    /** 64 Zeichen oder '' ohne gültige Adresse. */
    public static function forEmail(string $email): string
    {
        if (filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }

        return self::sign('membership.person', Security::mailboxIdentifier($email));
    }

    /** HMAC mit dem Schlüssel der Installation; der Zweck trennt verschiedene Verwendungen. */
    public static function sign(string $purpose, string $value): string
    {
        $key = '';
        foreach (['NONCE_KEY', 'AUTH_KEY', 'SECURE_AUTH_KEY'] as $constant) {
            if (defined($constant) && (string) constant($constant) !== '') {
                $key = (string) constant($constant);
                break;
            }
        }
        if ($key === '') {
            $key = hash('sha256', (defined('DB_NAME') ? (string) DB_NAME : '') . '|' . (string) ABSPATH);
        }

        return hash_hmac('sha256', $purpose . '|' . $value, $key);
    }
}
