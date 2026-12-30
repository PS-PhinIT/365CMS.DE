<?php
/**
 * Notzugang und abgesicherter Modus (4.4.3, V50-56).
 *
 * Im abgesicherten Modus lädt das CMS für die eigene Sitzung keine Plugins; auf der Anmeldung entfällt auch das Theme. Er
 * ersetzt keine Anmeldung: Wer ihn startet, muss sich danach wie immer anmelden. Wege hinein:
 *
 * - `/cms-emergency` als angemeldeter Admin,
 * - ein Einmal-Link an die Adresse der Website-Verwaltung, angefordert unter `/cms-emergency`, auf der Konsole
 *   (`plugin:emergency-link`) oder selbsttätig, wenn ein Plugin die Anmeldung oder den Start der Website abbricht,
 * - `define('CMS_SAFE_MODE', true);` in `config/app.php` für alle Sitzungen.
 *
 * Gespeichert werden nur Hashes der Links. Die Adresse `/cms-emergency` lädt nie Plugins oder Theme und bleibt deshalb auch
 * erreichbar, wenn ein Plugin die Website hängen lässt.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Security;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Json;
use CMS\Logger;
use CMS\PluginGuard;
use CMS\Services\MailService;
use CMS\Services\OptionStore;
use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

final class EmergencyAccessService
{
    public const PATH = '/cms-emergency';
    public const OPTION = 'emergency_access';
    public const SESSION_KEY = 'cms_safe_mode_until';

    /** Gültigkeit eines Links und der Sitzung danach (Sekunden) */
    public const TOKEN_TTL = 7200;
    public const SAFE_MODE_TTL = 7200;
    /** Abstand zweier Mails: auf Anforderung und selbsttätig */
    public const REQUEST_INTERVAL = 1800;
    public const AUTO_INTERVAL = 21600;
    private const MAX_TOKENS = 4;

    private const LOGIN_PATHS = ['/cms-login', '/login', '/mfa-challenge', '/cms-password-forgot', '/forgot-password'];

    private static ?self $instance = null;

    /** @var \Closure(): int */
    private readonly \Closure $clock;
    /** @var \Closure(string, string, string): bool Empfänger, Betreff, Text */
    private readonly \Closure $mailer;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * @param (\Closure(): int)|null $clock
     * @param (\Closure(string, string, string): bool)|null $mailer
     */
    public function __construct(?\Closure $clock = null, ?\Closure $mailer = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
        $this->mailer = $mailer ?? static fn (string $to, string $subject, string $body): bool
            => !empty(MailService::getInstance()->sendPlainDetailed($to, $subject, $body)['success']);
    }

    // ── Abgesicherter Modus ──────────────────────────────────────────────────

    /** Lädt diese Anfrage Plugins? Fragt `PluginManager::loadPlugins()`, also vor Routing und Rechten. */
    public static function pluginsSuspended(): bool
    {
        return self::forced() || self::isEmergencyRequest() || self::safeModeUntil() > time();
    }

    /** Auf Notseite und Anmeldung entfällt im abgesicherten Modus auch das Theme. */
    public static function themeSuspended(): bool
    {
        return self::isEmergencyRequest() || (self::pluginsSuspended() && in_array(PluginGuard::requestPath(), self::LOGIN_PATHS, true));
    }

    public static function forced(): bool
    {
        return PHP_SAPI !== 'cli' && defined('CMS_SAFE_MODE') && constant('CMS_SAFE_MODE') === true;
    }

    public static function isEmergencyRequest(): bool
    {
        return PHP_SAPI !== 'cli' && PluginGuard::requestPath() === self::PATH;
    }

    /** Ende des abgesicherten Modus dieser Sitzung (Unix-Zeit), 0 = aus. */
    public static function safeModeUntil(): int
    {
        $until = $_SESSION[self::SESSION_KEY] ?? 0;

        return is_int($until) && $until > time() ? $until : 0;
    }

    public function enter(string $origin): void
    {
        $_SESSION[self::SESSION_KEY] = time() + self::SAFE_MODE_TTL;
        $this->audit('safe_mode_started', 'Abgesicherter Modus gestartet', ['origin' => $origin]);
    }

    public function leave(): void
    {
        if (isset($_SESSION[self::SESSION_KEY])) {
            unset($_SESSION[self::SESSION_KEY]);
            $this->audit('safe_mode_ended', 'Abgesicherter Modus beendet', []);
        }
    }

    // ── Einmal-Link ──────────────────────────────────────────────────────────

    /** Erzeugt einen Link; der Aufrufer zeigt oder verschickt ihn. */
    public function createLink(string $origin): string
    {
        $token = bin2hex(random_bytes(32));
        $state = $this->state();
        $tokens = $this->validTokens($state);
        array_unshift($tokens, ['hash' => hash('sha256', $token), 'expires' => ($this->clock)() + self::TOKEN_TTL]);
        $state['tokens'] = array_slice($tokens, 0, self::MAX_TOKENS);
        $this->store($state);
        $this->audit('emergency_link_created', 'Notzugang: Einmal-Link erzeugt', ['origin' => $origin]);

        return rtrim(defined('SITE_URL') ? (string) SITE_URL : '', '/') . self::PATH . '?token=' . $token;
    }

    public function isValidToken(string $token): bool
    {
        return $this->findToken($this->state(), $token) !== null;
    }

    /** Löst den Link ein und startet den abgesicherten Modus; jeder Link gilt einmal. */
    public function redeem(string $token): bool
    {
        return $this->locked(fn (): bool => $this->redeemLocked($token));
    }

    private function redeemLocked(string $token): bool
    {
        $state = $this->state();
        $index = $this->findToken($state, $token);
        if ($index === null) {
            return false;
        }
        $tokens = $this->validTokens($state);
        unset($tokens[$index]);
        $state['tokens'] = array_values($tokens);
        $this->store($state);
        $this->enter('link');

        return true;
    }

    /**
     * Schickt einen Link an die Website-Verwaltung, höchstens alle {@see REQUEST_INTERVAL} Sekunden. Der Aufrufer sagt nicht,
     * ob eine Mail hinausging.
     */
    public function request(): bool
    {
        return $this->send('request', self::REQUEST_INTERVAL, 'Jemand hat auf deiner Website den Notzugang angefordert.');
    }

    /** Selbsttätiger Versand nach einem Absturz, der Anmeldung oder Start der Website betrifft; abschaltbar. */
    public function sendAutomatically(string $slug): bool
    {
        if (!SettingsService::getInstance()->getBool(PluginGuard::SETTINGS_GROUP, 'emergency_mail', true)) {
            return false;
        }

        return $this->send('auto', self::AUTO_INTERVAL, 'Das Plugin „' . $slug . '“ bricht auf deiner Website Seitenaufrufe ab. Vielleicht kommst du deshalb nicht mehr in den Adminbereich.');
    }

    public static function recipient(): string
    {
        foreach ([OptionStore::getInstance()->get('admin_email'), defined('ADMIN_EMAIL') ? (string) ADMIN_EMAIL : ''] as $address) {
            $address = trim((string) $address);
            if (filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
                return $address;
            }
        }

        return '';
    }

    private function send(string $kind, int $interval, string $reason): bool
    {
        $to = self::recipient();
        // Vor dem Versand merken: Gleichzeitige Anfragen und ein hängender Mailserver sollen keine Mailflut auslösen.
        $link = $to === '' ? '' : $this->locked(function () use ($kind, $interval): string {
            $now = ($this->clock)();
            $state = $this->state();
            $last = (int) ($state['sent'][$kind] ?? 0);
            if ($last > 0 && $last <= $now && $now - $last < $interval) {
                return '';
            }
            $state['sent'][$kind] = $now;
            $this->store($state);

            return $this->createLink($kind);
        });
        if ($link === '') {
            return false;
        }
        $body = $reason . "\n\n"
            . "Mit diesem Link startest du den abgesicherten Modus. Er lädt für deine Sitzung keine Plugins, danach meldest du dich wie gewohnt an:\n\n"
            . $link . "\n\n"
            . 'Der Link gilt ' . (int) (self::TOKEN_TTL / 3600) . " Stunden und nur einmal. Er meldet niemanden an.\n"
            . 'Unter Plugins kannst du das betroffene Plugin danach pausieren oder ausschalten.' . "\n\n"
            . 'Hast du nichts angefordert, kannst du diese Mail ignorieren.' . "\n";
        try {
            $sent = ($this->mailer)($to, 'Notzugang für ' . (defined('SITE_NAME') ? (string) SITE_NAME : '365CMS'), $body);
        } catch (\Throwable) {
            $sent = false;
        }
        if (!$sent) {
            Logger::instance()->withChannel('security')->warning('Emergency access mail could not be sent.', ['kind' => $kind]);
        }

        return $sent;
    }

    /** @param array<string, mixed> $state */
    private function findToken(array $state, string $token): ?int
    {
        if (preg_match('/^[a-f0-9]{64}\z/', $token) !== 1) {
            return null;
        }
        $hash = hash('sha256', $token);
        $found = null;
        foreach ($this->validTokens($state) as $index => $entry) {
            if (hash_equals($entry['hash'], $hash)) {
                $found = $index;
            }
        }

        return $found;
    }

    /**
     * @param array<string, mixed> $state
     * @return list<array{hash: string, expires: int}>
     */
    private function validTokens(array $state): array
    {
        $now = ($this->clock)();
        $tokens = [];
        foreach (is_array($state['tokens'] ?? null) ? $state['tokens'] : [] as $entry) {
            if (is_array($entry) && is_string($entry['hash'] ?? null) && (int) ($entry['expires'] ?? 0) > $now) {
                $tokens[] = ['hash' => $entry['hash'], 'expires' => (int) $entry['expires']];
            }
        }

        return $tokens;
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        try {
            // Am Cache vorbei: Der Link gilt nur einmal.
            $db = Database::instance();
            $value = $db->get_var("SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name = ? LIMIT 1", [self::OPTION]);
        } catch (\Throwable) {
            return [];
        }

        return is_string($value) && $value !== '' ? Json::decodeArray($value, []) : [];
    }

    /**
     * Lesen, prüfen und schreiben in einem Zug, damit ein Link nur einmal gilt und je Abstand nur eine Mail hinausgeht. Ohne
     * Sperrfunktion der Datenbank läuft `$fn` ohne Sperre: Der Notzugang soll auch dann funktionieren.
     *
     * @template T
     * @param \Closure(): T $fn
     * @return T
     */
    private function locked(\Closure $fn): mixed
    {
        $db = Database::instance();
        $name = 'cms_emergency:' . substr(hash('sha256', (string) $db->get_var('SELECT DATABASE()') . '|' . $db->getPrefix()), 0, 40);
        try {
            $held = (int) $db->get_var('SELECT GET_LOCK(?, 5)', [$name]) === 1;
        } catch (\Throwable) {
            $held = false;
        }
        try {
            return $fn();
        } finally {
            if ($held) {
                $db->get_var('SELECT RELEASE_LOCK(?)', [$name]);
            }
        }
    }

    /** @param array<string, mixed> $state */
    private function store(array $state): void
    {
        $db = Database::instance();
        $db->execute(
            "INSERT INTO {$db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
            [self::OPTION, json_encode($state, JSON_THROW_ON_ERROR)]
        );
    }

    /** @param array<string, mixed> $context */
    private function audit(string $action, string $message, array $context): void
    {
        try {
            AuditLogger::instance()->log(AuditLogger::CAT_SECURITY, $action, $message, 'system', null, $context, 'warning');
        } catch (\Throwable) {
        }
    }
}
