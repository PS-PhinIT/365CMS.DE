<?php
/**
 * Abgleich neuer Passwörter mit der Sammlung geleakter Passwörter von Have I Been Pwned (4.4.3, V50-55).
 *
 * Das Passwort verlässt den Server nicht: Übertragen werden nur die ersten fünf Zeichen seines SHA-1-Werts, der Dienst antwortet
 * mit allen bekannten Endungen dazu, verglichen wird hier (k-Anonymität). `Add-Padding` verschleiert die Länge der Antwort.
 * Geprüft wird beim Setzen eines Passworts, nicht bei der Anmeldung. Ein Ausfall des Dienstes blockiert niemanden; nach einem
 * Fehler pausiert der Abgleich {@see PAUSE} Sekunden, damit die Zeitgrenze nicht jede Änderung trifft.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Security;

use CMS\Database;
use CMS\Http\Client;
use CMS\Logger;
use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

final class LeakedPasswordService
{
    public const ENDPOINT = 'https://api.pwnedpasswords.com/range/';
    public const SETTING = 'check_leaked';
    public const MESSAGE = 'Dieses Passwort steht in einer Sammlung geleakter Passwörter und lässt sich leicht erraten. Bitte wähle ein anderes.';
    public const PAUSE = 600;
    private const PAUSE_OPTION = 'leaked_password_retry_at';
    private const TIMEOUT = 3;
    private const MAX_BYTES = 262144;

    private static ?self $instance = null;

    /** @var \Closure(string): array{success: bool, status: int, body: string} */
    private readonly \Closure $fetch;
    /** @var \Closure(): int */
    private readonly \Closure $pausedUntil;
    /** @var \Closure(int): void */
    private readonly \Closure $pause;
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    /** @param array<string, \Closure> $overrides fetch, pausedUntil, pause, clock (Tests) */
    public function __construct(array $overrides = [])
    {
        $this->fetch = $overrides['fetch'] ?? static fn (string $prefix): array => Client::getInstance()->get(self::ENDPOINT . $prefix, [
            'headers' => ['Add-Padding: true'],
            'userAgent' => '365CMS',
            'connectTimeout' => 2,
            'timeout' => self::TIMEOUT,
            'maxBytes' => self::MAX_BYTES,
        ]);
        $this->pausedUntil = $overrides['pausedUntil'] ?? static function (): int {
            $db = Database::instance();

            return (int) $db->get_var("SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name = ? LIMIT 1", [self::PAUSE_OPTION]);
        };
        $this->pause = $overrides['pause'] ?? static function (int $until): void {
            $db = Database::instance();
            $db->execute(
                "INSERT INTO {$db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                [self::PAUSE_OPTION, (string) $until]
            );
        };
        $this->clock = $overrides['clock'] ?? static fn (): int => time();
    }

    public static function enabled(): bool
    {
        try {
            return SettingsService::getInstance()->getBool(PasswordPolicyService::SETTINGS_GROUP, self::SETTING, true);
        } catch (\Throwable) {
            return false;
        }
    }

    /** true nur bei einem bestätigten Treffer; jeder Fehler gilt als „nicht bekannt“. */
    public function isLeaked(#[\SensitiveParameter] string $password): bool
    {
        if ($password === '') {
            return false;
        }
        $hash = strtoupper(sha1($password));
        try {
            $now = ($this->clock)();
            $until = ($this->pausedUntil)();
            if ($until > $now && $until <= $now + self::PAUSE) {
                return false;
            }
            $response = ($this->fetch)(substr($hash, 0, 5));
            if (empty($response['success']) || (int) $response['status'] !== 200) {
                ($this->pause)($now + self::PAUSE);
                Logger::instance()->withChannel('security')->warning('Leaked password check unavailable.', ['status' => (int) ($response['status'] ?? 0)]);

                return false;
            }

            return self::contains((string) $response['body'], substr($hash, 5));
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('security')->warning('Leaked password check failed.', ['exception' => $e::class]);

            return false;
        }
    }

    /** Antwortzeilen `<35 Zeichen>:<Anzahl>`; Füllzeilen haben die Anzahl 0. */
    public static function contains(string $body, string $suffix): bool
    {
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            [$candidate, $count] = explode(':', trim($line), 2) + [1 => '0'];
            if (strcasecmp($candidate, $suffix) === 0) {
                return (int) $count > 0;
            }
        }

        return false;
    }
}
