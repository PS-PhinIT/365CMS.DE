<?php
/**
 * Bekannte Geräte und Mail bei einer Anmeldung von einem neuen (4.4.3, V50-55).
 *
 * Ein Gerät ist ein Browser mit dem Cookie `cms_known_device` (Zufallswert, ein Jahr). Am Konto liegt davon nur ein Hash mit
 * grober Bezeichnung („Firefox, Windows“) und zwei Zeitpunkten, in `user_meta` unter {@see META_KEY}. Eine IP-Adresse wird nicht
 * gespeichert; sie steht nur in der Mail.
 *
 * - Die erste Anmeldung nach dem Einschalten merkt sich das Gerät still, sonst bekäme jedes Konto nach dem Update eine Mail.
 * - Höchstens {@see MAX_MAILS} Mails je Konto und Tag.
 * - Nach einer Passwortänderung gilt nur noch das Gerät, an dem sie geschah.
 *
 * Das Cookie erleichtert keine Anmeldung und umgeht keinen zweiten Faktor.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Security;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Json;
use CMS\Logger;
use CMS\Security;
use CMS\Services\MailQueueService;
use CMS\Services\MailService;
use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

final class KnownDeviceService
{
    public const COOKIE = 'cms_known_device';
    public const META_KEY = 'known_devices';
    public const SETTINGS_GROUP = 'login_notify';
    public const MODES = ['off', 'privileged', 'all'];
    public const DEFAULT_MODE = 'privileged';
    public const MAX_DEVICES = 10;
    public const MAX_AGE = 31536000;
    public const MAX_MAILS = 3;

    private static ?self $instance = null;

    /** @var \Closure(): string */
    private readonly \Closure $mode;
    /** @var \Closure(): int */
    private readonly \Closure $clock;
    /** @var \Closure(string, string, string): void */
    private readonly \Closure $mailer;
    /** @var \Closure(string): void Cookie setzen */
    private readonly \Closure $cookie;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    /** @param array<string, \Closure> $overrides mode, clock, mailer, cookie (Tests) */
    public function __construct(array $overrides = [])
    {
        $this->mode = $overrides['mode'] ?? static fn (): string => self::mode();
        $this->clock = $overrides['clock'] ?? static fn (): int => time();
        $this->mailer = $overrides['mailer'] ?? self::deliver(...);
        $this->cookie = $overrides['cookie'] ?? self::sendCookie(...);
    }

    public static function mode(): string
    {
        $mode = SettingsService::getInstance()->getString(self::SETTINGS_GROUP, 'mode', self::DEFAULT_MODE);

        return in_array($mode, self::MODES, true) ? $mode : self::DEFAULT_MODE;
    }

    /** Gilt die Überwachung für diese Rolle? `privileged` meint jede Rolle außer Mitgliedern. */
    public function appliesTo(string $role): bool
    {
        return match (($this->mode)()) {
            'all' => true,
            'privileged' => !in_array($role, ['', 'member'], true),
            default => false,
        };
    }

    /** Nach jeder vollständigen Anmeldung (`Auth::completeAuthenticatedSession()`); darf die Anmeldung nie aufhalten. */
    public function recordLogin(int $userId, string $role): void
    {
        try {
            if ($userId <= 0 || !$this->appliesTo($role)) {
                return;
            }
            $now = ($this->clock)();
            $state = $this->load($userId);
            $first = $state === null;
            $state ??= ['devices' => [], 'mails' => []];
            $token = self::cookieToken();
            $hash = $token !== '' ? self::hash($userId, $token) : '';
            foreach ($state['devices'] as $index => $device) {
                if ($hash !== '' && hash_equals($device['hash'], $hash)) {
                    if ($now - $device['last'] > 86400) {
                        $state['devices'][$index]['last'] = $now;
                        $this->store($userId, $state);
                        ($this->cookie)($token);
                    }

                    return;
                }
            }

            if ($token === '') {
                $token = bin2hex(random_bytes(32));
            }
            ($this->cookie)($token);
            $_COOKIE[self::COOKIE] = $token;
            $label = self::label((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            $state['devices'][] = ['id' => bin2hex(random_bytes(6)), 'hash' => self::hash($userId, $token), 'label' => $label, 'first' => $now, 'last' => $now];
            $state['mails'] = array_values(array_filter($state['mails'], static fn (int $sent): bool => $sent <= $now && $now - $sent < 86400));
            $email = '';
            if (!$first && count($state['mails']) < self::MAX_MAILS) {
                $db = Database::instance();
                $email = (string) $db->get_var("SELECT email FROM {$db->getPrefix()}users WHERE id = ? LIMIT 1", [$userId]);
            }
            $notify = filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
            if ($notify) {
                $state['mails'][] = $now;
            }
            $this->store($userId, $state);
            if ($first) {
                return;
            }
            AuditLogger::instance()->log(AuditLogger::CAT_AUTH, 'login_new_device', 'Anmeldung von einem neuen Gerät', 'user', $userId, ['device' => $label, 'mail' => $notify], 'warning');
            if ($notify) {
                ($this->mailer)($email, 'Neue Anmeldung bei ' . (defined('SITE_NAME') ? (string) SITE_NAME : '365CMS'), self::body($label, $now));
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('security')->warning('Known device check failed.', ['exception' => $e::class]);
        }
    }

    /** @return list<array{id: string, label: string, first: int, last: int, current: bool}> zuletzt benutzt zuerst */
    public function devices(int $userId): array
    {
        $token = self::cookieToken();
        $hash = $token !== '' ? self::hash($userId, $token) : '';
        $list = array_map(static fn (array $device): array => [
            'id' => $device['id'],
            'label' => $device['label'],
            'first' => $device['first'],
            'last' => $device['last'],
            'current' => $hash !== '' && hash_equals($device['hash'], $hash),
        ], $this->load($userId)['devices'] ?? []);
        usort($list, static fn (array $a, array $b): int => $b['last'] <=> $a['last']);

        return $list;
    }

    public function forget(int $userId, string $id): bool
    {
        $state = $this->load($userId);
        $kept = array_values(array_filter($state['devices'] ?? [], static fn (array $device): bool => $device['id'] !== $id));
        if ($state === null || count($kept) === count($state['devices'])) {
            return false;
        }
        $state['devices'] = $kept;
        $this->store($userId, $state);

        return true;
    }

    /** Nach einer Passwortänderung: nur das Gerät behalten, an dem die Person selbst angemeldet ist. */
    public function keepOnlyCurrent(int $userId): void
    {
        try {
            $state = $this->load($userId);
            if ($state === null) {
                return;
            }
            $token = (int) ($_SESSION['user_id'] ?? 0) === $userId ? self::cookieToken() : '';
            $hash = $token !== '' ? self::hash($userId, $token) : '';
            $state['devices'] = array_values(array_filter($state['devices'], static fn (array $device): bool => $hash !== '' && hash_equals($device['hash'], $hash)));
            $this->store($userId, $state);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('security')->warning('Known devices could not be reset.', ['exception' => $e::class]);
        }
    }

    /** Grobe Bezeichnung ohne Versionen. */
    public static function label(string $userAgent): string
    {
        $browser = match (true) {
            preg_match('/\bEdg(?:e|A|iOS)?\//', $userAgent) === 1 => 'Edge',
            preg_match('/\bOPR\/|\bOpera\b/', $userAgent) === 1 => 'Opera',
            preg_match('/\bSamsungBrowser\//', $userAgent) === 1 => 'Samsung Internet',
            preg_match('/\b(?:Firefox|FxiOS)\//', $userAgent) === 1 => 'Firefox',
            preg_match('/\b(?:Chrome|CriOS|Chromium)\//', $userAgent) === 1 => 'Chrome',
            preg_match('/\bVersion\/[\d.]+.*\bSafari\//', $userAgent) === 1 => 'Safari',
            default => 'Unbekannter Browser',
        };
        $system = match (true) {
            preg_match('/\b(?:iPhone|iPad|iPod)\b/', $userAgent) === 1 => 'iOS',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'CrOS') => 'ChromeOS',
            str_contains($userAgent, 'Mac OS X') => 'macOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => '',
        };

        return $system !== '' ? $browser . ', ' . $system : $browser;
    }

    private static function body(string $label, int $time): string
    {
        $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';

        return "Hallo,\n\nan deinem Konto hat sich jemand von einem Gerät angemeldet, das wir noch nicht kennen.\n\n"
            . 'Zeit: ' . date('d.m.Y H:i', $time) . ' (' . date_default_timezone_get() . ")\n"
            . 'Gerät: ' . $label . "\n"
            . 'IP-Adresse: ' . Security::getClientIp() . "\n\n"
            . "Warst du das, brauchst du nichts zu tun.\n\n"
            . "Warst du das nicht, ändere sofort dein Passwort. Das beendet auch alle anderen Sitzungen:\n" . $site . "/member/security\n";
    }

    private static function cookieToken(): string
    {
        $token = $_COOKIE[self::COOKIE] ?? '';

        return is_string($token) && preg_match('/^[a-f0-9]{64}\z/', $token) === 1 ? $token : '';
    }

    private static function hash(int $userId, string $token): string
    {
        return hash('sha256', $userId . ':' . $token);
    }

    private static function sendCookie(string $token): void
    {
        if (headers_sent() || PHP_SAPI === 'cli') {
            return;
        }
        $params = session_get_cookie_params();
        setcookie(self::COOKIE, $token, [
            'expires' => time() + self::MAX_AGE,
            'path' => (string) ($params['path'] ?: '/'),
            'domain' => (string) $params['domain'],
            'secure' => (bool) $params['secure'],
            'httponly' => true,
            // Lax: Der Rücksprung von Microsoft bringt das Cookie sonst nicht mit und jede SSO-Anmeldung gälte als neu.
            'samesite' => 'Lax',
        ]);
    }

    private static function deliver(string $to, string $subject, string $body): void
    {
        $queue = MailQueueService::getInstance();
        if ($queue->shouldQueue() && !empty($queue->enqueuePlain($to, $subject, $body, [], null, 'login_notify')['success'])) {
            return;
        }
        // Ohne Warteschlange erst nach der Antwort senden: Ein langsamer Mailserver soll die Anmeldung nicht aufhalten.
        register_shutdown_function(static function () use ($to, $subject, $body): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            try {
                MailService::getInstance()->sendPlainDetailed($to, $subject, $body);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('security')->warning('Login notification could not be sent.', ['exception' => $e::class]);
            }
        });
    }

    /** @return array{devices: list<array{id: string, hash: string, label: string, first: int, last: int}>, mails: list<int>}|null null: noch nie eine Anmeldung erfasst */
    private function load(int $userId): ?array
    {
        $db = Database::instance();
        $value = $db->get_var("SELECT meta_value FROM {$db->getPrefix()}user_meta WHERE user_id = ? AND meta_key = ? LIMIT 1", [$userId, self::META_KEY]);
        if (!is_string($value) || $value === '') {
            return null;
        }
        $data = Json::decodeArray($value, []);
        $limit = ($this->clock)() - self::MAX_AGE;
        $devices = [];
        foreach (is_array($data['devices'] ?? null) ? $data['devices'] : [] as $device) {
            if (is_array($device) && is_string($device['id'] ?? null) && is_string($device['hash'] ?? null) && (int) ($device['last'] ?? 0) > $limit) {
                $devices[] = ['id' => $device['id'], 'hash' => $device['hash'], 'label' => (string) ($device['label'] ?? ''), 'first' => (int) ($device['first'] ?? 0), 'last' => (int) $device['last']];
            }
        }

        return ['devices' => $devices, 'mails' => array_values(array_map('intval', is_array($data['mails'] ?? null) ? $data['mails'] : []))];
    }

    /** @param array{devices: list<array{id: string, hash: string, label: string, first: int, last: int}>, mails: list<int>} $state */
    private function store(int $userId, array $state): void
    {
        usort($state['devices'], static fn (array $a, array $b): int => $b['last'] <=> $a['last']);
        $state['devices'] = array_slice($state['devices'], 0, self::MAX_DEVICES);
        $db = Database::instance();
        $db->execute(
            "INSERT INTO {$db->getPrefix()}user_meta (user_id, meta_key, meta_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
            [$userId, self::META_KEY, json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]
        );
    }

    /** Daten für die Auskunft, ohne die Hashes. */
    public static function exportValue(string $value): string
    {
        $devices = Json::decodeArray($value, [])['devices'] ?? [];

        return (string) json_encode(array_map(
            static fn (array $device): array => ['device' => (string) ($device['label'] ?? ''), 'first_login' => date('c', (int) ($device['first'] ?? 0)), 'last_login' => date('c', (int) ($device['last'] ?? 0))],
            array_values(array_filter(is_array($devices) ? $devices : [], 'is_array'))
        ), JSON_UNESCAPED_UNICODE);
    }
}
