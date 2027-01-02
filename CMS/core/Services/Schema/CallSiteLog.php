<?php
/**
 * Fundstellen in Plugins und Themes, die eine Warnung auslösen: Datei, Zeile, Spalten, erster und letzter Tag.
 *
 * Grundlage von {@see LocaleColumnWatch} (4.5.0) und `CMS\Services\Access\ContentColumnWatch` (4.6.1). In der Abfrage wird nur gesammelt.
 * Geschrieben wird am Ende der Anfrage: An Ort und Stelle ginge der Eintrag bei einem Rollback verloren und veränderte `lastInsertId()`.
 * Je Stelle und Tag entsteht eine Zeile im Protokoll, ohne Abfragetext und Werte; die Übersicht hält höchstens {@see MAX_SITES} Stellen.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Schema;

use CMS\Database;
use CMS\Logger;
use CMS\PluginGuard;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type Site array{owner: string, file: string, line: int, columns: list<string>, first: string, last: string}
 */
final class CallSiteLog
{
    public const MAX_SITES = 200;
    public const KEEP_DAYS = 30;

    /** @var array<string, array{owner: string, file: string, line: int, columns: list<string>}> */
    private array $found = [];
    private bool $registered = false;

    /**
     * @param string $option Einstellung mit der Übersicht
     * @param string $lock Kürzel der Sperre, je Übersicht eines
     */
    public function __construct(private readonly string $option, private readonly string $lock, private readonly string $channel, private readonly string $message)
    {
    }

    /**
     * Stelle merken.
     *
     * @param array{owner: string, file: string, line: int} $site
     * @param list<string> $columns
     */
    public function add(array $site, array $columns): void
    {
        $key = $site['file'] . ':' . $site['line'];
        if (!isset($this->found[$key]) && count($this->found) >= self::MAX_SITES) {
            return;
        }
        $this->found[$key] = $site + ['columns' => self::merge($this->found[$key]['columns'] ?? [], $columns)];
        $this->flushAtEnd();
    }

    /** flush() am Ende der Anfrage vormerken. @param \Closure(): void|null $before läuft davor */
    public function flushAtEnd(?\Closure $before = null): void
    {
        if (!$this->registered) {
            $this->registered = true;
            register_shutdown_function(function () use ($before): void {
                $before !== null && $before();
                $this->flush();
            });
        }
    }

    /**
     * Gemeldete Stellen, neueste zuerst.
     *
     * @return list<Site>
     */
    public function sites(): array
    {
        try {
            $sites = array_values(self::current($this->read(Database::instance())));
        } catch (\Throwable) {
            return [];
        }
        usort($sites, static fn (array $a, array $b): int => [$b['last'], $a['file'], $a['line']] <=> [$a['last'], $b['file'], $b['line']]);

        return $sites;
    }

    /** Gesammelte Stellen festhalten. Ein Fehler bleibt ohne Folgen. */
    public function flush(): void
    {
        $found = $this->found;
        $this->found = [];
        if ($found === []) {
            return;
        }
        try {
            $db = Database::instance();
            // Eine offen gelassene Transaktion nähme den Eintrag mit zurück; der nächste Aufruf meldet die Stelle.
            if (!$db->getPdo()->inTransaction() && self::pending($this->read($db), $found) !== []) {
                $this->store($db, $found);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * Stelle, die `Database` aufruft. Nur sie zählt: Ruft ein Plugin einen Dienst des Kerns, fragt der Kern.
     *
     * @param list<string> $through Dateien unter `core/`, deren Aufrufer statt ihrer zählt
     * @return array{owner: string, file: string, line: int}|null null im Kern
     */
    public static function callSite(array $through = []): ?array
    {
        $core = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
        $skip = ['', __FILE__, $core . 'Database.php', __DIR__ . DIRECTORY_SEPARATOR . 'LocaleColumnWatch.php', dirname(__DIR__) . DIRECTORY_SEPARATOR . 'Access' . DIRECTORY_SEPARATOR . 'ContentColumnWatch.php', ...array_map(static fn (string $file): string => $core . str_replace('/', DIRECTORY_SEPARATOR, $file), $through)];
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $frame) {
            $file = $frame['file'] ?? '';
            if (in_array($file, $skip, true)) {
                continue;
            }

            return str_starts_with($file, $core) ? null : self::site($file, (int) ($frame['line'] ?? 0));
        }

        return null;
    }

    /** @return array{owner: string, file: string, line: int}|null null außerhalb von Plugins und Themes */
    public static function site(string $file, int $line): ?array
    {
        $owner = PluginGuard::ownerFromPath($file);

        return $owner === null ? null : [
            'owner' => $owner['type'] . ':' . $owner['slug'],
            'file' => $owner['type'] . 's/' . $owner['slug'] . '/' . $owner['file'],
            'line' => $line,
        ];
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<string>
     */
    public static function merge(array $a, array $b): array
    {
        $all = array_unique([...$a, ...$b]);
        sort($all);

        return $all;
    }

    /** @param array<string, array<string, mixed>> $found */
    private function store(Database $db, array $found): void
    {
        $lock = substr('365cms_' . $this->lock . '_' . hash('sha256', (defined('DB_NAME') ? (string) DB_NAME : '') . $db->getPrefix()), 0, 60);
        if ((int) $db->get_var('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            return; // eine andere Anfrage schreibt gerade; der nächste Aufruf meldet die Stelle
        }
        $new = [];
        try {
            $sites = self::current($this->read($db));
            $today = date('Y-m-d');
            foreach (self::pending($sites, $found) as $key => $site) {
                $sites[$key] = $site + ['first' => $sites[$key]['first'] ?? $today, 'last' => $today];
                $new[$key] = $site;
            }
            // Bei voller Übersicht weichen die ältesten Stellen. Stellen von heute bleiben, sonst entstünden doppelte Zeilen.
            uasort($sites, static fn (array $a, array $b): int => $b['last'] <=> $a['last']);
            $sites = array_slice($sites, 0, self::MAX_SITES, true);
            $db->execute(
                "INSERT INTO {$db->getPrefix()}settings (option_name, option_value, autoload) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                [$this->option, json_encode($sites, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)]
            );
            $new = array_intersect_key($new, $sites);
        } finally {
            $db->get_var('SELECT RELEASE_LOCK(?)', [$lock]);
        }
        $logger = Logger::instance()->withChannel($this->channel);
        foreach ($new as $site) {
            $logger->warning($this->message, [
                'quelle' => $site['owner'], 'datei' => $site['file'], 'zeile' => $site['line'], 'spalten' => implode(', ', $site['columns']),
            ]);
        }
    }

    /**
     * Stellen, die heute noch nicht festgehalten sind.
     *
     * @param array<string, array<string, mixed>> $sites
     * @param array<string, array<string, mixed>> $found
     * @return array<string, array<string, mixed>>
     */
    private static function pending(array $sites, array $found): array
    {
        $today = date('Y-m-d');
        $pending = array_filter($found, static fn (string $key): bool => ($sites[$key]['last'] ?? '') !== $today, ARRAY_FILTER_USE_KEY);
        $full = count(array_filter($sites, static fn (array $site): bool => ($site['last'] ?? '') === $today));

        return array_slice($pending, 0, max(0, self::MAX_SITES - $full), true);
    }

    /** @return array<string, Site> */
    private function read(Database $db): array
    {
        $stored = json_decode((string) $db->get_var("SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name = ?", [$this->option]), true);

        return array_filter(is_array($stored) ? $stored : [], static fn (mixed $site): bool => is_array($site)
            && isset($site['owner'], $site['file'], $site['line'], $site['columns'], $site['first'], $site['last']) && is_array($site['columns']));
    }

    /**
     * @param array<string, Site> $sites
     * @return array<string, Site>
     */
    private static function current(array $sites): array
    {
        $oldest = date('Y-m-d', strtotime('-' . self::KEEP_DAYS . ' days'));

        return array_filter($sites, static fn (array $site): bool => (string) $site['last'] >= $oldest);
    }
}
