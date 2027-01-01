<?php
/**
 * Freiwilliger Zugangsschlüssel für GitHub (4.5.3), einer für die ganze Website.
 *
 * Er steht verschlüsselt in der Gruppe `downloads_github` und wird nirgends angezeigt. Lässt er sich nicht entschlüsseln, meldet `state()`
 * das: Der Abgleich hält dann an, statt ohne Schlüssel weiterzulaufen.
 *
 * @package CMSv2\Core\Services\Downloads
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\Services\OptionStore;
use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

final class GithubToken
{
    public const GROUP = 'downloads_github';
    public const KEY = 'token';

    public const NONE = 'none';
    public const READY = 'ready';
    public const UNREADABLE = 'unreadable';

    private function __construct()
    {
    }

    /** @return string `none`, `ready` oder `unreadable` */
    public static function state(): string
    {
        if ((string) OptionStore::getInstance()->get(self::GROUP . '.' . self::KEY, '') === '') {
            return self::NONE;
        }

        return self::get() !== '' ? self::READY : self::UNREADABLE;
    }

    /** Der Schlüssel im Klartext; leer, wenn keiner hinterlegt oder er nicht lesbar ist (siehe state()). */
    public static function get(): string
    {
        $token = SettingsService::getInstance()->getString(self::GROUP, self::KEY);

        return self::isValid($token) ? $token : '';
    }

    /** Nur Zeichen, die in eine Kopfzeile dürfen. */
    public static function isValid(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_.\-]{20,1000}\z/', $token) === 1;
    }

    /** @return bool false bei ungültiger Form, ohne sicheren Schlüssel der Website oder bei einem Datenbankfehler; der bisherige bleibt dann */
    public static function save(string $token): bool
    {
        $token = trim($token);

        return self::isValid($token) && SettingsService::getInstance()->set(self::GROUP, self::KEY, $token, true);
    }

    public static function delete(): bool
    {
        return SettingsService::getInstance()->forget(self::GROUP, self::KEY);
    }
}
