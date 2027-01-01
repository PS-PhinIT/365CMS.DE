<?php
/**
 * Geheimer Teil eines Einladungslinks (4.5.2, S453-05): wird ganz am Anfang der Anfrage herausgenommen, bevor etwas die Adresse aufzeichnet.
 *
 * Danach steht der Wert weder in `$_GET` noch in `REQUEST_URI`, also auch nicht in Debug-Profil, Sicherheitsprotokoll, Fehlerberichten,
 * Statistik oder 404-Liste. Nur das Zugriffsprotokoll des Webservers sieht ihn noch; die Seite leitet deshalb sofort auf die Adresse ohne ihn um.
 *
 * @package CMSv2\Core\Services\PublicUpload
 */

declare(strict_types=1);

namespace CMS\Services\PublicUpload;

if (!defined('ABSPATH')) {
    exit;
}

final class InvitationLink
{
    private const PARAM = 'invitation';

    private static string $token = '';

    /** Ruft `Bootstrap` vor allem anderen auf; lädt selbst nichts nach. */
    public static function capture(): void
    {
        $token = $_GET[self::PARAM] ?? null;
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $length = strcspn($uri, '?');
        // Auch ein abgeschnittener Link verrät den größten Teil; alles andere gehört nicht zur Upload-Seite.
        if (!is_string($token) || preg_match('/^[0-9a-f]{16,}$/Di', $token) !== 1 || preg_match('#/upload/?$#Di', substr($uri, 0, $length)) !== 1) {
            return;
        }
        self::$token = $token;
        unset($_GET[self::PARAM], $_REQUEST[self::PARAM]);
        $query = implode('&', array_filter(
            explode('&', (string) substr($uri, $length + 1)),
            static fn (string $part): bool => !str_starts_with(strtolower(rawurldecode($part)), self::PARAM)
        ));
        $_SERVER['QUERY_STRING'] = $query;
        $_SERVER['REQUEST_URI'] = substr($uri, 0, $length) . ($query !== '' ? '?' . $query : '');
    }

    /** Der Wert dieser Anfrage oder ''. Nicht protokollieren. */
    public static function token(): string
    {
        return self::$token;
    }
}
