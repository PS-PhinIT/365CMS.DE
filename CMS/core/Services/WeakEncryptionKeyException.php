<?php
/**
 * Ausnahme von `CryptoService::encrypt()`, wenn kein brauchbarer Schlüssel konfiguriert ist (Audit 4.3.6, PRIV-06).
 *
 * Ohne CMS_ENCRYPTION_KEY und mit den Platzhaltern der Vorlage `config/app.php` in AUTH_KEY/SECURE_AUTH_KEY ist der
 * Hauptschlüssel aus öffentlich bekannten Texten abgeleitet; wer einen Datenbankabzug hat, könnte jedes so verschlüsselte
 * Geheimnis entschlüsseln. Neue Geheimnisse werden deshalb nicht gespeichert. Abhilfe: in `config/app.php` einen
 * zufälligen CMS_ENCRYPTION_KEY setzen (z. B. `php -r "echo bin2hex(random_bytes(32));"`).
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

if (!defined('ABSPATH')) {
    exit;
}

final class WeakEncryptionKeyException extends \RuntimeException
{
    public const MESSAGE = 'Geheimnis nicht gespeichert: Es ist kein sicherer Schlüssel konfiguriert (CMS_ENCRYPTION_KEY fehlt, AUTH_KEY/SECURE_AUTH_KEY sind Platzhalter). Bitte in config/app.php einen zufälligen CMS_ENCRYPTION_KEY setzen.';

    public function __construct(string $message = self::MESSAGE)
    {
        parent::__construct($message);
    }
}
