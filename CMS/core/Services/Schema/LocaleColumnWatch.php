<?php
/**
 * Warnung bei direktem Zugriff auf die englischen Spalten (4.5.0, V45-EN, D45-23).
 *
 * `title_en`, `slug_en`, `content_en` und `excerpt_en` von Beiträgen, Seiten und Einträgen entfallen mit 5.0.0. Bis dahin meldet
 * diese Klasse Abfragen, mit denen ein Plugin oder Theme sie selbst anspricht. Der richtige Weg sind `EnglishTextReader`,
 * `EnglishTextWriter` und `ContentLocalizationService`.
 *
 * In der Abfrage wird nur gesammelt, geschrieben am Ende der Anfrage ({@see CallSiteLog}), in den Kanal `schema.deprecated`.
 *
 * Nicht erkannt werden `SELECT *` und Abfragen über `Database::getPdo()` oder `Database::getConnection()`.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Schema;

if (!defined('ABSPATH')) {
    exit;
}

final class LocaleColumnWatch
{
    public const OPTION = 'locale_column_sites';
    public const CHANNEL = 'schema.deprecated';
    public const MAX_SITES = CallSiteLog::MAX_SITES;
    /** Nach so vielen Tagen ohne neuen Zugriff verschwindet eine Stelle aus der Übersicht. */
    public const KEEP_DAYS = CallSiteLog::KEEP_DAYS;

    /** Kennzeichnet Spalten in SQL-Teilen, die der Kern für Plugins und Themes baut, siehe {@see mark()}. */
    private const MARKER = '/*i18n*/';

    private const COLUMN = '(?:title|slug|content|excerpt)_en(?![a-z0-9_])';
    private const TABLES = '(?:posts|pages|content_entries)';

    private static ?CallSiteLog $log = null;

    /** Aufruf aus `Database` für jede Abfrage mit der Zeichenfolge `_en`. */
    public static function inspect(string $sql, string $prefix): void
    {
        if (preg_match('/(?<![a-z0-9_])' . self::COLUMN . '/i', $sql) !== 1
            || preg_match('/(?<![a-z0-9_])' . preg_quote($prefix, '/') . self::TABLES . '(?![a-z0-9_])/i', $sql) !== 1) {
            return;
        }
        $site = CallSiteLog::callSite();
        $columns = $site !== null ? self::columns($sql, $prefix) : [];
        if ($site !== null && $columns !== []) {
            self::log()->add($site, $columns);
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
        return self::log()->sites();
    }

    /** Gesammelte Stellen festhalten; läuft am Ende der Anfrage. Ein Fehler bleibt ohne Folgen. */
    public static function flush(): void
    {
        self::log()->flush();
    }

    private static function log(): CallSiteLog
    {
        return self::$log ??= new CallSiteLog(self::OPTION, 'en', self::CHANNEL, 'Direkter Zugriff auf englische Spalten; sie entfallen mit 365CMS 5.0.');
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

        return CallSiteLog::merge([], $columns);
    }
}
