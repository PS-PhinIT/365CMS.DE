<?php
/**
 * Warnung, wenn ein Plugin oder Theme Texte von Inhalten selbst liest und die Zugriffsregeln nicht anwendet (4.6.1).
 *
 * Arbeitet nur, wenn es eine Zugriffsregel gibt, und nicht in der Verwaltung. Gemeldet wird eine Abfrage auf Beiträge, Seiten, eigene
 * Einträge oder ihre Übersetzungen, die `content` oder Feldwerte liest, auch über `*` und `p.*`, sofern keine ihrer Zeilen danach durch
 * `cms_content_access_rows()` oder `cms_content_access()` geht. Ebenso eine Suche im Text ohne `cms_content_access_sql()`.
 *
 * Nicht erkannt werden Abfragen über `Database::getPdo()` oder `Database::getConnection()` und Texte, die ein Plugin in eigenen Tabellen
 * hält. Ob eine Erweiterung den Text wirklich zeigt, weiß der Wächter nicht. Die Übersicht steht unter den Zugriffsregeln und nennt beides.
 *
 * In der Abfrage wird nur gesammelt, geschrieben am Ende der Anfrage ({@see CallSiteLog}).
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Database;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Schema\CallSiteLog;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentColumnWatch
{
    public const OPTION = 'content_access_sites';
    public const CHANNEL = 'content.access';

    /** Vermerk an Fundstellen, die im gesperrten Text suchen. */
    public const SEARCH = 'WHERE content';

    /** Kennzeichnet die Bedingung aus `cms_content_access_sql()`. */
    private const MARKER = '/*access*/';

    private const TABLES = ['posts' => ContentWorkflow::TYPE_POST, 'pages' => ContentWorkflow::TYPE_PAGE, 'content_entries' => 'entry', 'content_translations' => ''];
    private const COLUMNS = '(?:content|content_[a-z]{2}|custom_fields_json)(?![a-z0-9_])';

    /** So viele offene Abfragen merkt sich eine Anfrage höchstens; weitere gelten als nicht geprüft. */
    private const MAX_OPEN = 500;

    private static bool $active = false;
    private static ?CallSiteLog $log = null;

    /**
     * Abfragen, deren Zeilen noch niemand geprüft hat.
     *
     * @var array<int, array{site: array{owner: string, file: string, line: int}, columns: list<string>, types: list<string>, ids: list<int>|null, scopes: list<string>}>
     */
    private static array $open = [];
    private static int $count = 0;

    /**
     * Lesedienste des Kerns mit dem ganzen gespeicherten Text. Ruft eine Erweiterung sie direkt auf, zählt ihre Zeile wie eine eigene
     * Abfrage; die Methoden für Themes und Plugins schwärzen selbst und laufen in within().
     */
    private const READERS = ['PageManager.php', 'Services/ContentLocalizationService.php', 'Services/PostRevisionService.php', 'Services/Content/Drafts/ContentDraftRepository.php', 'Services/Content/Translation/EnglishTextReader.php',
        'Services/Content/Translation/TranslationRepository.php', 'Services/Content/Types/ContentEntryRepository.php', 'Services/Content/Types/ContentEntryRevisions.php'];

    /** within() läuft. */
    private static int $paused = 0;

    /** Nummer der Abfrage, deren Ergebnis `Database` als Nächstes meldet. */
    private static ?int $last = null;

    /** Aufruf beim Start, bevor Plugins laden. Ohne Zugriffsregel und in der Verwaltung bleibt der Wächter aus. */
    public static function start(string $mode): void
    {
        if ($mode === 'admin' || self::$active || !RuleFlags::hasAccessRules()) {
            return;
        }
        self::$active = true;
        Database::watchContent();
    }

    /** Aufruf aus `Database` für jede Abfrage, solange der Wächter läuft. */
    public static function inspect(string $sql, string $prefix): void
    {
        self::$last = null;
        if (self::$paused > 0) {
            return;
        }
        if ((!str_contains($sql, '*') && stripos($sql, 'content') === false && stripos($sql, 'custom_fields_json') === false)
            || preg_match('/(?<![a-z0-9_])' . preg_quote($prefix, '/') . '(?:' . implode('|', array_keys(self::TABLES)) . ')(?![a-z0-9_])/i', $sql) !== 1) {
            return;
        }
        $site = CallSiteLog::callSite(self::READERS);
        $found = $site !== null ? self::read($sql, $prefix) : null;
        if ($site === null || $found === null) {
            return;
        }
        if ($found['search']) {
            self::log()->add($site, [self::SEARCH]);
        }
        if ($found['columns'] === []) {
            return;
        }
        if (count(self::$open) >= self::MAX_OPEN) {
            self::log()->add($site, $found['columns']);

            return;
        }
        self::$last = ++self::$count;
        self::$open[self::$last] = ['site' => $site, 'columns' => $found['columns'], 'types' => $found['types'], 'ids' => null, 'scopes' => self::scopes(6)];
        self::log()->flushAtEnd(self::settle(...));
    }

    /**
     * Ergebnis der letzten Abfrage. Ohne Zeilen gibt es nichts zu prüfen.
     *
     * @param array<array-key, mixed> $rows
     */
    public static function rows(array $rows): void
    {
        $last = self::$last;
        self::$last = null;
        if ($last === null) {
            return;
        }
        if ($rows === []) {
            unset(self::$open[$last]);

            return;
        }
        self::$open[$last]['ids'] = self::ids($rows);
    }

    /**
     * Der Kern liest, solange `$work` läuft, und schwärzt danach selbst.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function within(\Closure $work): mixed
    {
        self::$paused++;
        try {
            return $work();
        } finally {
            self::$paused--;
        }
    }

    /**
     * Diese Zeilen gehen durch die Prüfung. Die Abfrage, aus der sie stammen, ist damit in Ordnung: Sie lief in derselben Funktion oder
     * Vorlage und lieferte, soweit bekannt, dieselben Nummern.
     *
     * @param array<array-key, array<string, mixed>|object> $rows
     */
    public static function handled(array $rows, string $type): void
    {
        if (self::$open === []) {
            return;
        }
        $type = in_array($type, [ContentWorkflow::TYPE_POST, ContentWorkflow::TYPE_PAGE], true) ? $type : 'entry';
        $ids = self::ids($rows);
        $scopes = null;
        foreach (self::$open as $number => $query) {
            if (!in_array($type, $query['types'], true) && !in_array('', $query['types'], true)) {
                continue;
            }
            // Dieselben Nummern können aus einer anderen Abfrage stammen. Deshalb muss auch der Weg im Code passen.
            $known = $query['ids'] !== null && $ids !== null && !in_array('', $query['types'], true);
            if ((!$known || array_intersect($query['ids'], $ids) !== []) && array_intersect($query['scopes'], $scopes ??= self::scopes(6)) !== []) {
                unset(self::$open[$number]);
            }
        }
    }

    /** Bedingung aus `cms_content_access_sql()` kennzeichnen; ohne laufenden Wächter unverändert. */
    public static function mark(string $sql): string
    {
        return self::$active ? self::MARKER . $sql : $sql;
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

    private static function log(): CallSiteLog
    {
        return self::$log ??= new CallSiteLog(self::OPTION, 'access', self::CHANNEL, 'Erweiterung liest Inhalte ohne Prüfung der Zugriffsregeln.');
    }

    /** Was am Ende offen ist, hat niemand geprüft. */
    private static function settle(): void
    {
        $open = self::$open;
        self::$open = [];
        foreach ($open as $query) {
            self::log()->add($query['site'], $query['columns']);
        }
    }

    /**
     * Was liest die Abfrage? null ohne lesenden Teil.
     *
     * @return array{columns: list<string>, types: list<string>, search: bool}|null
     */
    private static function read(string $sql, string $prefix): ?array
    {
        $marked = str_contains($sql, self::MARKER);
        $sql = preg_replace('/\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+"/s', "''", $sql) ?? '';
        $sql = preg_replace('~/\*.*?\*/|--\s[^\n]*|#[^\n]*~s', ' ', $sql) ?? '';
        $sql = strtolower(str_replace('`', '', $sql));
        $columns = $types = [];
        $search = false;
        foreach (self::queries($sql) as $query) {
            $select = preg_match('/\bselect\b(.*)$/s', $query, $match) === 1 ? $match[1] : null;
            if ($select === null) {
                continue;
            }
            [$list, $rest] = array_pad(preg_split('/\bfrom\b/', $select, 2) ?: [], 2, '');
            $tables = self::tables(' from ' . $rest, strtolower($prefix));
            $watched = array_filter($tables, static fn (?string $type): bool => $type !== null);
            if ($watched === []) {
                continue;
            }
            $named = self::columns($list, $tables);
            if (preg_match('/^\s*(?:(?:distinct|all|sql_[a-z_]+)\s+)*\*|,\s*\*/', $list) === 1) {
                $named[] = '*';
            }
            if ($named !== []) {
                array_push($columns, ...$named);
                array_push($types, ...array_values($watched));
            }
            // `content <> ''` fragt nur, ob es Text gibt. Erst eine Textsuche verrät gesperrte Wörter.
            $search = $search || (!$marked && array_any(
                preg_split('/\b(?:and|or|where|on)\b/', $rest) ?: [],
                static fn (string $part): bool => preg_match('/\b(?:like|regexp|rlike|match|against|instr|locate|position)\b/', $part) === 1 && array_diff(self::columns($part, $tables), ['*']) !== []
            ));
        }

        return ['columns' => CallSiteLog::merge([], $columns), 'types' => array_values(array_unique($types)), 'search' => $search];
    }

    /**
     * Abfrage in ihre Teile ohne Unterabfragen zerlegen. Andere Klammern werden eckig, damit ihr Inhalt stehen bleibt.
     *
     * @return list<string>
     */
    private static function queries(string $sql): array
    {
        $found = [];
        for ($depth = 0; $depth < 40; $depth++) {
            $next = preg_replace_callback('/\(([^()]*)\)/', static function (array $match) use (&$found): string {
                if (preg_match('/^\s*(?:select|with)\b/', $match[1]) !== 1) {
                    return '[' . $match[1] . ']';
                }
                $found[] = $match[1];

                return ' [] ';
            }, $sql, -1, $count);
            if ($next === null || $count === 0) {
                break;
            }
            $sql = $next;
        }
        $found[] = $sql;

        return array_merge(...array_map(static fn (string $query): array => preg_split('/\b(?:union(?:\s+(?:all|distinct))?|except|intersect)\b/', $query) ?: [], $found));
    }

    /**
     * Name oder Alias jeder Tabelle mit der Art des Inhalts; null = andere Tabelle.
     *
     * @return array<string, string|null>
     */
    private static function tables(string $from, string $prefix): array
    {
        $tables = [];
        preg_match_all('/(?:\b(?:from|join)\b|,)[\s\[]*(?:[a-z0-9_]+\.)?(' . preg_quote($prefix, '/') . '([a-z0-9_]+))(?:\s+(?:as\s+)?([a-z0-9_]+))?/', $from, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            foreach ([$match[1], $match[3] ?? ''] as $name) {
                if ($name !== '') {
                    $tables[$name] = self::TABLES[$match[2]] ?? null;
                }
            }
        }

        return $tables;
    }

    /**
     * @param array<string, string|null> $tables
     * @return list<string>
     */
    private static function columns(string $sql, array $tables): array
    {
        preg_match_all('/(?:(?<![a-z0-9_])([a-z0-9_]+)\s*\.\s*(\*|' . self::COLUMNS . '))|(?<![a-z0-9_.])(?<!\bas )(' . self::COLUMNS . ')/', $sql, $matches, PREG_SET_ORDER);
        $columns = [];
        foreach ($matches as $match) {
            // Ein unbekannter Alias gehört zu einer Unterabfrage, die selbst zählt.
            if (isset($match[3]) || ($tables[$match[1]] ?? null) !== null) {
                $columns[] = $match[3] ?? $match[2];
            }
        }

        return $columns;
    }

    /**
     * Nummern der Zeilen; null, wenn eine fehlt.
     *
     * @param array<array-key, mixed> $rows
     * @return list<int>|null
     */
    private static function ids(array $rows): ?array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = is_object($row) ? ($row->id ?? null) : (is_array($row) ? ($row['id'] ?? null) : null);
            if (!is_numeric($id)) {
                return null;
            }
            $ids[] = (int) $id;
        }

        return $ids;
    }

    /**
     * Die innersten Funktionen und Vorlagen von Plugins und Themes im Aufruf.
     *
     * @return list<string> „Datei|Funktion“
     */
    private static function scopes(int $limit): array
    {
        $scopes = [];
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 30);
        foreach ($frames as $index => $frame) {
            if (isset($frame['file']) && CallSiteLog::site($frame['file'], 0) !== null) {
                $outer = $frames[$index + 1] ?? [];
                $scopes[] = $frame['file'] . '|' . ($outer['class'] ?? '') . '|' . ($outer['function'] ?? '');
                if (count($scopes) >= $limit) {
                    break;
                }
            }
        }

        return $scopes;
    }
}
