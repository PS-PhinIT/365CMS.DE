<?php
/**
 * Gemeinsame Sperrzeit für alle Abfragen bei GitHub (4.5.3, S454-15): Download-Abgleich und Dokumentation teilen sich die Grenze je
 * Serveradresse. Sie gilt nur, wenn GitHub die Grenze meldet; jedes andere 403 betrifft nur die eine Anfrage.
 *
 * Der Stand liegt in `private/download-sources/limit.json`. Lässt er sich nicht schreiben, gilt er nur für diesen Prozess.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\Services\PrivateStorageService;

if (!defined('ABSPATH')) {
    exit;
}

final class GithubRateLimit
{
    private const FILE = 'limit.json';
    private const FIRST_WAIT = 60;
    private const MAX_WAIT = 3600;
    /** Mehr als einen Tag wartet niemand auf eine Zahl aus einer fremden Antwort. */
    private const MAX_RETRY_AFTER = 86400;
    /** Die Grenze je Stunde endet spätestens nach einer Stunde; der Rest gleicht Uhren aus. */
    private const MAX_RESET = 4500;

    /** @var array{until: int, step: int}|null */
    private ?array $state = null;

    /**
     * @param string|null $file eigener Ort (Tests); null = privater Speicher
     * @param (\Closure(): float)|null $clock
     */
    public function __construct(private readonly ?string $file = null, private readonly ?\Closure $clock = null)
    {
    }

    /** Meldet GitHub die Grenze? 429, oder 403 mit `retry-after`, `x-ratelimit-remaining: 0` oder einem Hinweis im Text. */
    public static function isLimit(array $response): bool
    {
        $status = (int) ($response['status'] ?? 0);
        $headers = array_change_key_case((array) ($response['headers'] ?? []));

        return $status === 429 || ($status === 403 && (trim((string) ($headers['retry-after'] ?? '')) !== ''
            || trim((string) ($headers['x-ratelimit-remaining'] ?? '')) === '0'
            || preg_match('/rate limit|abuse detection/i', substr((string) ($response['body'] ?? ''), 0, 4000)) === 1));
    }

    /** Ende der Sperrzeit (Unixzeit) oder 0 */
    public function blockedUntil(): int
    {
        $until = $this->state()['until'];

        return $until > $this->now() ? $until : 0;
    }

    /**
     * Antwort auswerten: an der Grenze sperren, nach einem Erfolg die Stufe zurücksetzen.
     *
     * @param array<string, mixed> $response Antwort von Http\Client
     * @return int Ende der Sperrzeit, 0 = keine Grenze erreicht
     */
    public function observe(array $response): int
    {
        if (self::isLimit($response)) {
            return $this->block(array_change_key_case((array) ($response['headers'] ?? [])));
        }
        if (($response['success'] ?? false) === true && $this->state()['until'] !== 0 && $this->blockedUntil() === 0) {
            $this->clear();
        }

        return 0;
    }

    /** Sperre aufheben, zum Beispiel nach einem neuen Zugangsschlüssel. */
    public function clear(): void
    {
        $this->state = ['until' => 0, 'step' => 0];
        $file = $this->path(false);
        if ($file !== null && is_file($file)) {
            @unlink($file);
        }
    }

    /** @param array<string, string> $headers */
    private function block(array $headers): int
    {
        $now = $this->now();
        $state = $this->state();
        $retry = trim((string) ($headers['retry-after'] ?? ''));
        $reset = trim((string) ($headers['x-ratelimit-reset'] ?? ''));
        if (ctype_digit($retry) && (int) $retry > 0) {
            $until = $now + min((int) $retry, self::MAX_RETRY_AFTER);
        } elseif (trim((string) ($headers['x-ratelimit-remaining'] ?? '')) === '0' && ctype_digit($reset) && (int) $reset > $now) {
            $until = min((int) $reset, $now + self::MAX_RESET);
        } else {
            $state['step'] = min($state['step'] + 1, 10);
            $until = $now + min(self::FIRST_WAIT * 2 ** ($state['step'] - 1), self::MAX_WAIT);
        }
        $this->state = ['until' => max($until, $state['until']), 'step' => $state['step']];

        $file = $this->path(true);
        if ($file !== null) {
            $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($temp, (string) json_encode($this->state)) === false || !@rename($temp, $file)) {
                @unlink($temp);
            }
        }

        return $this->state['until'];
    }

    /** @return array{until: int, step: int} */
    private function state(): array
    {
        // Ein anderer Prozess kann inzwischen gesperrt haben; der eigene Stand gilt weiter, wenn er sich nicht speichern ließ.
        $file = $this->path(false);
        $stored = $file !== null && is_file($file) ? json_decode((string) @file_get_contents($file, false, null, 0, 1000), true) : null;
        $until = is_array($stored) ? min(max(0, (int) ($stored['until'] ?? 0)), $this->now() + self::MAX_RETRY_AFTER) : 0;
        if ($until >= ($this->state['until'] ?? 0)) {
            $this->state = ['until' => $until, 'step' => is_array($stored) ? max(0, min(10, (int) ($stored['step'] ?? 0))) : 0];
        }

        return $this->state;
    }

    private function path(bool $create): ?string
    {
        if ($this->file !== null) {
            return $this->file;
        }
        try {
            $storage = PrivateStorageService::getInstance();

            return ($create ? $storage->path(GithubTreeCache::AREA) : $storage->root() . GithubTreeCache::AREA . DIRECTORY_SEPARATOR) . self::FILE;
        } catch (\Throwable) {
            return null;
        }
    }

    private function now(): int
    {
        return (int) ($this->clock !== null ? ($this->clock)() : time());
    }
}
