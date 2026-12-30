<?php
/**
 * Warnung bei direktem Zugriff auf die englischen Spalten (4.5.0, V45-EN, D45-23).
 *
 * `title_en`, `slug_en`, `content_en` und `excerpt_en` von Beiträgen, Seiten und Einträgen entfallen mit 5.0.0. Bis dahin meldet
 * diese Klasse Abfragen, mit denen ein Plugin oder Theme sie selbst anspricht. Der richtige Weg sind `EnglishTextReader`,
 * `EnglishTextWriter` und `ContentLocalizationService`.
 *
 * In der Abfrage wird nur gesammelt. Geschrieben wird am Ende der Anfrage: An Ort und Stelle ginge der Eintrag bei einem
 * Rollback verloren und veränderte `lastInsertId()`. Je Stelle und Tag entsteht eine Zeile im Kanal `schema.deprecated`, ohne
 * Abfragetext und Werte; die Übersicht hält höchstens {@see MAX_SITES} Stellen.
 *
 * Nicht erkannt werden `SELECT *` und Abfragen über `Database::getPdo()` oder `Database::getConnection()`.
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

final class LocaleColumnWatch
{
    public const OPTION = 'locale_column_sites';
    public const CHANNEL = 'schema.deprecated';
    public const MAX_SITES = 200;
    /** Nach so vielen Tagen ohne neuen Zugriff verschwindet eine Stelle aus der Übersicht. */
    public const KEEP_DAYS = 30;

    /** Kennzeichnet Spalten in SQL-Teilen, die der Kern für Plugins und Themes baut, siehe {@see mark()}. */
    private const MARKER = '/*i18n*/';

    private const COLUMN = '(?:title|slug|content|excerpt)_en(?![a-z0-9_])';
    private const TABLES = '(?:posts|pages|content_entries)';

    /** @var array<string, array{owner: string, file: string, line: int, columns: list<string>}> */
    private static array $found = [];
    private static bool $registered = false;

    /** Aufruf aus `Database` für jede Abfrage mit der Zeichenfolge `_en`. */
    public static function inspect(string $sql, string $prefix): void
    {
        if (preg_match('/(?<![a-z0-9_])' . self::COLUMN . '/i', $sql) !== 1
            || preg_match('/(?<![a-z0-9_])' . preg_quote($prefix, '/') . self::TABLES . '(?![a-z0-9_])/i', $sql) !== 1) {
            return;
        }
        $site = self::callSite();
        $columns = $site !== null ? self::columns($sql, $prefix) : [];
        if ($site === null || $columns === []) {
            return;
        }
        $key = $site['file'] . ':' . $site['line'];
        if (!isset(self::$found[$key]) && count(self::$found) >= self::MAX_SITES) {
            return;
        }
        $known = self::$found[$key]['columns'] ?? [];
        self::$found[$key] = $site + ['columns' => self::merge($known, $columns)];

        if (!self::$registered) {
            self::$registered = true;
            register_shutdown_function(self::flush(...));
        }
    }

    /**
     * Englische Spalten in einem SQL-Teil des Kerns kennzeichnen. Setzt ein Theme ihn in seine Abfrage ein, gilt sie nicht als
     * direkter Zugriff; eigene Nennungen daneben werden weiter gemeldet.
     */
    public static function mark(string $sql): string
    {
        return (string) preg_replace('/(?<![a-z0-9_.`])(?:[a-z_][a-z0-9_]*\.)?' . self::COLUMN . '/i', self::MARKER . '$0', $sql);
    }

    /**
     * Gemeldete Stellen, neueste zuerst.
     *
     * @return list<array{owner: string, file: string, line: int, columns: list<string>, first: string, last: string}>
     */
    public static function sites(): array
    {
        try {
            $sites = array_values(self::current(self::read(Database::instance())));
        } catch (\Throwable) {
            return [];
        }
        usort($sites, static fn (array $a, array $b): int => [$b['last'], $a['file'], $a['line']] <=> [$a['last'], $b['file'], $b['line']]);

        return $sites;
    }

    /** Gesammelte Stellen festhalten; läuft am Ende der Anfrage. Ein Fehler bleibt ohne Folgen. */
    public static function flush(): void
    {
        $found = self::$found;
        self::$found = [];
        if ($found === []) {
            return;
        }
        try {
            $db = Database::instance();
            // Eine offen gelassene Transaktion nähme den Eintrag mit zurück; der nächste Aufruf meldet die Stelle.
            if (!$db->getPdo()->inTransaction() && self::pending(self::read($db), $found) !== []) {
                self::store($db, $found);
            }
        } catch (\Throwable) {
        }
    }

    /** @param array<string, array<string, mixed>> $found */
    private static function store(Database $db, array $found): void
    {
        $lock = substr('365cms_en_' . hash('sha256', (defined('DB_NAME') ? (string) DB_NAME : '') . $db->getPrefix()), 0, 60);
        if ((int) $db->get_var('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            return; // eine andere Anfrage schreibt gerade; der nächste Aufruf meldet die Stelle
        }
        $new = [];
        try {
            $sites = self::current(self::read($db));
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
                [self::OPTION, json_encode($sites, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)]
            );
            $new = array_intersect_key($new, $sites);
        } finally {
            $db->get_var('SELECT RELEASE_LOCK(?)', [$lock]);
        }
        $logger = Logger::instance()->withChannel(self::CHANNEL);
        foreach ($new as $site) {
            $logger->warning('Direkter Zugriff auf englische Spalten; sie entfallen mit 365CMS 5.0.', [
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

    /** @return array<string, array<string, mixed>> */
    private static function read(Database $db): array
    {
        $stored = json_decode((string) $db->get_var("SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name = ?", [self::OPTION]), true);

        return array_filter(is_array($stored) ? $stored : [], static fn (mixed $site): bool => is_array($site)
            && isset($site['owner'], $site['file'], $site['line'], $site['columns'], $site['first'], $site['last']) && is_array($site['columns']));
    }

    /**
     * @param array<string, array<string, mixed>> $sites
     * @return array<string, array<string, mixed>>
     */
    private static function current(array $sites): array
    {
        $oldest = date('Y-m-d', strtotime('-' . self::KEEP_DAYS . ' days'));

        return array_filter($sites, static fn (array $site): bool => (string) $site['last'] >= $oldest);
    }

    /**
     * Stelle, die `Database` aufruft. Nur sie zählt: Ruft ein Plugin einen Dienst des Kerns, spricht der Kern die Spalten an.
     *
     * @return array{owner: string, file: string, line: int}|null
     */
    private static function callSite(): ?array
    {
        $core = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $frame) {
            $file = $frame['file'] ?? '';
            if (in_array($file, ['', __FILE__, $core . 'Database.php'], true)) {
                continue;
            }
            $owner = str_starts_with($file, $core) ? null : PluginGuard::ownerFromPath($file);

            return $owner === null ? null : [
                'owner' => $owner['type'] . ':' . $owner['slug'],
                'file' => $owner['type'] . 's/' . $owner['slug'] . '/' . $owner['file'],
                'line' => (int) ($frame['line'] ?? 0),
            ];
        }

        return null;
    }

    /**
     * Englische Spalten der drei Inhaltstabellen, die die Abfrage selbst nennt. Werte, SQL-Teile des Kerns, Aliasnamen
     * (`… AS title_en`) und gleichnamige Spalten anderer Tabellen (Kategorien, Foren) zählen nicht.
     *
     * @return list<string>
     */
    private static function columns(string $sql, string $prefix): array
    {
        $sql = preg_replace('/\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+"/s', "''", $sql) ?? '';
        $sql = preg_replace('~' . preg_quote(self::MARKER, '~') . '(?:[a-z_][a-z0-9_]*\.)?' . self::COLUMN . '~i', '', $sql) ?? '';
        $sql = strtolower(str_replace('`', '', $sql));
        if (preg_match_all('/(?:(?<![a-z0-9_])([a-z0-9_]+)\s*\.\s*)?(?<![a-z0-9_])(?<!\bas )(' . self::COLUMN . ')/', $sql, $matches, PREG_SET_ORDER) < 1) {
            return [];
        }
        $prefix = strtolower($prefix);
        $watched = '/^' . preg_quote($prefix, '/') . self::TABLES . '$/';
        $aliases = [];
        preg_match_all('/\b(?:from|join|update|into|,)\s+(?:[a-z0-9_]+\.)?(' . preg_quote($prefix, '/') . '[a-z0-9_]+)(?:\s+(?:as\s+)?([a-z0-9_]+))?/', $sql, $tables, PREG_SET_ORDER);
        foreach ($tables as $table) {
            $isWatched = preg_match($watched, $table[1]) === 1;
            foreach ([$table[1], $table[2] ?? ''] as $name) {
                $aliases[$name] = ($aliases[$name] ?? false) || $isWatched;
            }
        }
        $columns = [];
        foreach ($matches as $match) {
            if ($match[1] === '' || ($aliases[$match[1]] ?? true)) {
                $columns[] = $match[2];
            }
        }

        return self::merge([], $columns);
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<string>
     */
    private static function merge(array $a, array $b): array
    {
        $all = array_unique([...$a, ...$b]);
        sort($all);

        return $all;
    }
}
