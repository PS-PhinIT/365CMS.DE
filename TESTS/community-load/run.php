<?php
/**
 * Community – Lasttest auf echter MariaDB/MySQL (42X-02, ROADMAP WP-C13, TEST-PLAN `performance`; Bezug AP-11.13, AP-12.1, 12.2, 12.6).
 *
 * Erzeugt per Masseneinfügung (`INSERT … SELECT` über eine Zahlentabelle) eine realistisch verteilte Community – Vorgabe 10.000 Themen,
 * 500.000 Beiträge, 5.000 Mitglieder, 1 Mio. Reaktionen – und misst die Kernseiten über die echten Controller, Dienste und Repositories
 * (`TESTS/lib/CommunityPages.php::onDatabase()`, Admin-Modul, Mitgliederbereich, Suche):
 *
 *  - Zahl der Abfragen je Seite gegen das dokumentierte Budget aus `TESTS/community-performance` (bewusste Abweichung BUDGET im
 *    Audit-Katalog §2.4: Forum und Folgeseiten eines Themas 7 statt 6 bei warmem Cache); Seiten ohne Budget dort haben hier ihr eigenes;
 *  - Laufzeit je Abfrage (Median aus drei Läufen) und je Seite, Handler-Zähler je Abfrage (`Handler_read_*`, davon `Handler_read_rnd_next`
 *    = Schritte eines Tabellenscans);
 *  - `EXPLAIN` jeder SELECT-Anweisung: kein Volltabellenscan einer großen Tabelle, keine Sortierung (`filesort`) und keine temporäre Tabelle
 *    über eine große Menge, ein Index für jede Tabelle.
 *
 * Verteilung der Daten: 3 Kategorien, 11 Foren in 3 Ebenen (davon 2 private Foren einer Gruppe, ein Q&A-Forum, ein Archiv), Themen ungleich
 * auf die Foren verteilt (35 % im größten), Antworten schief auf die Themen (ältere Themen haben mehr, jedes siebte Thema keine), ein
 * „tiefes“ Thema (4.800 Antworten, letzte Seite unter `PostRepository::POSITION_MAX`) und ein „überlanges“ (6.000 Antworten), Beiträge
 * ausgeblendet (2 %), gelöscht (1 %) und wartend (0,5 %), Themen ausgeblendet, wartend, angeheftet, geschlossen und gelöst, Mitglieder
 * mit schiefer Aktivität, Reaktionen, Abos, Lesestände, Meldungen, Sperren und Moderationsprotokoll. Danach `ANALYZE TABLE`.
 *
 * Schwellenwerte (Konstanten unten, begründet in `DOC_PLAN/v4.2.X/nachweise/42X-02-2026-12-08.md`): je Abfrage höchstens
 * QUERY_MS_MAX Millisekunden, QUERY_READS_MAX Handler-Lesezugriffe und QUERY_SCAN_MAX Tabellenscan-Schritte; je Seite höchstens
 * PAGE_DB_MS_MAX Millisekunden Datenbankzeit. Ausnahmen stehen mit Grund in `allowedQueries()` und erscheinen im Bericht.
 *
 * Läuft nur mit Datenbank UND ausdrücklichem `CMS_TEST_LOAD=1` (sonst Hinweis, Exit 0; die CI-Suiten sollen nicht minutenlang laufen):
 *
 *   CMS_TEST_LOAD=1 CMS_TEST_DB_HOST='127.0.0.1;port=3306' CMS_TEST_DB_USER=root CMS_TEST_DB_PASS=… php TESTS/community-load/run.php [-v]
 *
 * Datenmenge: `CMS_TEST_LOAD_TOPICS` (Standard 10000), `CMS_TEST_LOAD_POSTS` (500000), `CMS_TEST_LOAD_MEMBERS` (5000),
 * `CMS_TEST_LOAD_REACTIONS` (1000000). `CMS_TEST_LOAD_SEARCH_INDEX=0` überspringt den Aufbau des Suchindex (TNT, im Temp-Verzeichnis);
 * `CMS_TEST_LOAD_REPORT=<datei>` schreibt den Messbericht (Markdown) zusätzlich in eine Datei.
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'warning');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs-community-load-' . getmypid() . '/');
date_default_timezone_set('Europe/Berlin');
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
ini_set('memory_limit', '1024M');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/MariaDbTestDatabase.php';
require_once dirname(__DIR__) . '/lib/CommunityPages.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (!MariaDbTestDatabase::configured() || getenv('CMS_TEST_LOAD') !== '1') {
    $why = MariaDbTestDatabase::configured() ? 'übersprungen: CMS_TEST_LOAD=1 nicht gesetzt (Lasttest läuft nur auf ausdrücklichen Wunsch)' : MariaDbTestDatabase::skipNotice();
    echo '  ' . $why . PHP_EOL;
    T::info($why);
    T::finish();
}

// Bibliotheken (CommonMark-Bündel, HTMLPurifier, TNTSearch) für Renderer und Suchindex; Admin-Modul für die Admin-Listen.
require_once ABSPATH . 'assets/autoload.php';
require_once ABSPATH . 'admin/modules/community/CommunityAdminModule.php';

use CMS\Services\Community\Repository\PostRepository;
use CMS\Services\Community\Service\CommunitySearch;
use CMS\Services\Community\Support\ContentRenderer;
use CMS\Services\Community\Support\Cursor;

// ── Schwellenwerte ──────────────────────────────────────────────────────────────────────────────────────────────

/** Laufzeit je Abfrage (Median aus drei Läufen, warmer Pufferpool), Millisekunden. */
const QUERY_MS_MAX = 25.0;
/** Handler-Lesezugriffe je Abfrage (Summe `Handler_read_*` ohne `Handler_read_rnd_next`). */
const QUERY_READS_MAX = 2500;
/**
 * `Handler_read_rnd_next` je Abfrage. Der Zähler steigt bei Tabellenscans, aber auch beim Lesen interner temporärer Tabellen
 * (GROUP BY, abgeleitete Tabelle mit LIMIT); Volltabellenscans großer Tabellen erkennt die Prüfung über EXPLAIN (`type` ALL).
 * Grenze: die gedeckelten Zählungen der Warteschlangen (`COUNT(*) FROM (… LIMIT QUEUE_COUNT_MAX)`) lesen ihre abgeleitete Tabelle
 * ganz (Deckel + 1 Schritte); mehr ist ein Scan.
 */
const QUERY_SCAN_MAX = PostRepository::QUEUE_COUNT_MAX + 50;
/** Datenbankzeit je Seite (Summe der Mediane aller Anweisungen ohne die Ausnahmen aus `allowedQueries()`), Millisekunden. */
const PAGE_DB_MS_MAX = 60.0;
/**
 * Abfragen einer Suche über den TNT-Index (Dienstaufruf ohne Seite): gemessener Stand als Obergrenze, Mitglied mit Rechte-Zeilen
 * privater Foren und Drossel-Einträgen; community-performance misst die Suche ohne Index.
 */
const SEARCH_INDEX_BUDGET = 13;
/** Ab so vielen geschätzten Zeilen gilt eine Sortierung ohne Index oder eine temporäre Tabelle als „große Menge“. */
const SORT_ROWS_MAX = 1000;

/**
 * Bewusste Ausnahmen von QUERY_READS_MAX/QUERY_MS_MAX/Sortierung: [Muster auf das SQL (Leerraum zusammengefasst), höchste
 * Lesezugriffe, höchste ms, Grund]. Jede Ausnahme hat eine eigene Obergrenze; Ausnahmen mit Befund nennen ihn.
 *
 * @param array{topics: int, posts: int} $size
 * @return list<array{0: string, 1: int, 2: float, 3: string}>
 */
function allowedQueries(array $size): array
{
    return [
        // Seitenadresse `seite-N`: liest bis zu POSITION_MAX IDs eines Themas aus dem Index (Entwurf, `PostRepository::idAtPosition()`); in der
        // Mitte großer Themen schrittweise ab der letzten ID des vorigen Schritts (seit 4.2.12, je Schritt dieselbe Grenze).
        ['/^SELECT id FROM cms_community_posts WHERE topic_id = \? AND status = \'published\'(?: AND id [<>] \?)? ORDER BY id (?:ASC|DESC) LIMIT \?$/', PostRepository::POSITION_MAX + 50, 25.0, 'Position der Seite (idAtPosition: höchstens POSITION_MAX Einträge des Index topic_id/status/id je Schritt)'],
        // Dauerlink, „ungelesen“ und Seiten hinter POSITION_MAX: Zählung im Index eines Themas (wächst mit der Größe dieses Themas; das
        // überlange Thema der Lastdaten hat 3 × POSITION_MAX + 1000 Antworten).
        ['/^SELECT COUNT\(\*\) FROM cms_community_posts WHERE topic_id = \? AND status = \'published\'(?: AND id < \?)?$/', 3 * PostRepository::POSITION_MAX + 2000, 25.0, 'Position eines Beitrags (Zählung im Index eines Themas)'],
        // LIKE-Rückfall der Suche ohne Index (nur Mitglieder): bis LIKE_WINDOW jüngste Beiträge in Stücken zu 5000 IDs (Entwurf CommunitySearch);
        // seit TMP-AP10-5 mit Indexvorgabe FORCE INDEX (PRIMARY).
        ['/^SELECT p\.id, p\.topic_id, p\.user_id, p\.is_first_post, p\.created_at, t\.forum_id, t\.title, t\.slug, t\.solution_post_id, p\.body FROM cms_community_posts p(?: FORCE INDEX \(PRIMARY\))? INNER JOIN cms_community_topics t ON t\.id = p\.topic_id WHERE p\.id > \? AND p\.id <= \?/', 10500, 60.0, 'LIKE-Rückfall der Suche ohne Index (Fenster von 5000 IDs je Anweisung, Primärschlüssel-Bereich)'],
        // Admin-Übersicht: seit 4.2.12 aus den Zählern der Foren (Befund 42X-02-B2 behoben); eine lineare Zählung hat keine Ausnahme mehr.
    ];
}

/**
 * Zahl der Abfragen ohne die Fenster des LIKE-Rückfalls (deren Zahl hängt von der Lage der Treffer ab, höchstens
 * LIKE_WINDOW / 5000 = 10) und die Zahl dieser Fenster. Grundlage des Vergleichs mit der kleinen Welt.
 *
 * @param list<string> $queries
 * @return array{0: int, 1: int}
 */
function comparableCount(array $queries): array
{
    $windows = 0;
    foreach ($queries as $sql) {
        // Seit TMP-AP10-5 mit FORCE INDEX (PRIMARY); das SQLite-Double der kleinen Welt entfernt die Vorgabe.
        if (preg_match('/^\s*SELECT p\.id, p\.topic_id, p\.user_id, p\.is_first_post, p\.created_at, t\.forum_id, t\.title, t\.slug, t\.solution_post_id, p\.body FROM cms_community_posts p(?: FORCE INDEX \(PRIMARY\))? INNER JOIN/', preg_replace('/\s+/', ' ', $sql)) === 1) {
            $windows++;
        }
    }

    return [count($queries) - $windows, $windows];
}

/**
 * Abfragen einer Messung ohne LIKE-Fenster, Rechte-Zeilen/Drossel (`structuralQueries()`) und begründete datenbedingte Abfragen:
 * diese Zahl darf nicht von der Datenmenge abhängen.
 *
 * @param array<string, mixed> $m Ergebnis von `measureCase()`
 */
function ownCount(array $m): int
{
    return comparableCount($m['page']['queries'])[0] - $m['structural'] - array_sum($m['explained']);
}

/**
 * Abfragen einer Seite, die das dokumentierte Budget (`community-performance`, Welt ohne Rechte-Zeilen und ohne Drosseltabelle) nicht
 * kennt: Rechte-Zeilen der privaten Foren (`community_forum_permissions` je Forum), die Moderatoren-Abfrage der Mengen-API für diese Foren
 * (zweites Vorkommen) und die Einträge der Suchdrossel (`INSERT INTO cms_login_attempts`; in der SQLite-Welt scheitern sie still, siehe
 * Nachweis). Ergebnis: Zahl dieser Anweisungen.
 *
 * @param list<string> $queries
 */
function structuralQueries(array $queries): int
{
    $extra = 0;
    $moderators = 0;
    foreach ($queries as $sql) {
        if (preg_match('/^\s*SELECT forum_id, subject_type, subject_key, permissions_json FROM cms_community_forum_permissions WHERE forum_id IN/', $sql) === 1
            || preg_match('/^\s*INSERT INTO cms_login_attempts\b/', $sql) === 1) {
            $extra++;
        }
        if (preg_match('/^\s*SELECT forum_id, include_children FROM cms_community_forum_moderators WHERE \(subject_type = \'user\'/', $sql) === 1 && ++$moderators > 1) {
            $extra++;
        }
    }

    return $extra;
}

// ── Größe der Daten ──────────────────────────────────────────────────────────────────────────────────────────────

/**
 * Größe aus der Umgebung; ungültige Werte beenden den Lauf (Exit 2), damit kein unbemerkt kleiner Lauf als Lasttest gilt.
 *
 * @return array{topics: int, posts: int, members: int, reactions: int, search_index: bool}
 */
function loadSize(): array
{
    $read = static function (string $name, int $default, int $min, int $max): int {
        $raw = getenv($name);
        if ($raw === false || $raw === '') {
            return $default;
        }
        if (preg_match('/^\d{1,8}$/D', $raw) !== 1 || (int) $raw < $min || (int) $raw > $max) {
            fwrite(STDERR, $name . ' ungültig: ' . $raw . ' (erlaubt ' . $min . ' bis ' . $max . ')' . PHP_EOL);
            exit(2);
        }

        return (int) $raw;
    };
    $topics = $read('CMS_TEST_LOAD_TOPICS', 10000, 500, 1000000);
    $posts = $read('CMS_TEST_LOAD_POSTS', 500000, $topics * 5, 20000000);

    return [
        'topics' => $topics,
        'posts' => $posts,
        'members' => $read('CMS_TEST_LOAD_MEMBERS', 5000, 200, 1000000),
        'reactions' => $read('CMS_TEST_LOAD_REACTIONS', 1000000, 0, 20000000),
        'search_index' => getenv('CMS_TEST_LOAD_SEARCH_INDEX') !== '0',
    ];
}

// ── Messung ─────────────────────────────────────────────────────────────────────────────────────────────────────

final class LoadProbe
{
    /** Eigenverbrauch einer Zählerabfrage (`SHOW SESSION STATUS`) je Zähler, vor jeder Messung abgezogen. */
    private array $overhead = [];

    /** @var list<array<string, mixed>> Messwerte je Seite (Bericht) */
    public array $pages = [];

    public function __construct(private readonly MariaDbTestDatabase $db)
    {
        $a = $this->rawCounters();
        $b = $this->rawCounters();
        foreach ($b as $name => $value) {
            $this->overhead[$name] = $value - ($a[$name] ?? 0);
        }
    }

    /** @return array<string, int> */
    private function rawCounters(): array
    {
        $counters = [];
        foreach ($this->db->getPdo()->query("SHOW SESSION STATUS LIKE 'Handler_read%'")->fetchAll(\PDO::FETCH_NUM) as [$name, $value]) {
            $counters[(string) $name] = (int) $value;
        }

        return $counters;
    }

    /** Differenz der Handler-Zähler um `$fn` (ohne den Eigenverbrauch der Zählerabfrage). @return array{reads: int, scan: int} */
    public function handlers(\Closure $fn): array
    {
        $before = $this->rawCounters();
        $fn();
        $after = $this->rawCounters();
        $reads = 0;
        $scan = 0;
        foreach ($after as $name => $value) {
            $delta = max(0, $value - ($before[$name] ?? 0) - ($this->overhead[$name] ?? 0));
            if ($name === 'Handler_read_rnd_next') {
                $scan = $delta;
            } else {
                $reads += $delta;
            }
        }

        return ['reads' => $reads, 'scan' => $scan];
    }

    private function statement(string $sql, array $params): \PDOStatement
    {
        $stmt = $this->db->getPdo()->prepare($sql);
        foreach (array_values($params) as $i => $value) {
            if (is_int($value)) {
                $stmt->bindValue($i + 1, $value, \PDO::PARAM_INT);
            } elseif ($value === null) {
                $stmt->bindValue($i + 1, null, \PDO::PARAM_NULL);
            } elseif (is_bool($value)) {
                $stmt->bindValue($i + 1, $value ? 1 : 0, \PDO::PARAM_INT);
            } else {
                $stmt->bindValue($i + 1, (string) $value, \PDO::PARAM_STR);
            }
        }

        return $stmt;
    }

    /**
     * Eine SELECT-Anweisung mit ihren echten Parametern: EXPLAIN, Handler-Zähler eines Laufs, Median der Laufzeit aus drei Läufen.
     *
     * @return array{plan: list<array<string, mixed>>, reads: int, scan: int, ms: float, rows: int}
     */
    public function analyse(string $sql, array $params): array
    {
        $explain = $this->statement('EXPLAIN ' . $sql, $params);
        $explain->execute();
        $plan = $explain->fetchAll(\PDO::FETCH_ASSOC);
        $rows = 0;
        $counted = $this->handlers(function () use ($sql, $params, &$rows): void {
            $stmt = $this->statement($sql, $params);
            $stmt->execute();
            $rows = count($stmt->fetchAll(\PDO::FETCH_NUM));
        });
        $times = [];
        for ($i = 0; $i < 3; $i++) {
            $started = hrtime(true);
            $stmt = $this->statement($sql, $params);
            $stmt->execute();
            $stmt->fetchAll(\PDO::FETCH_NUM);
            $times[] = (hrtime(true) - $started) / 1e6;
        }
        sort($times);

        return ['plan' => $plan, 'reads' => $counted['reads'], 'scan' => $counted['scan'], 'ms' => round($times[1], 3), 'rows' => $rows];
    }

    /**
     * Misst eine Seite: `$run` führt sie aus und liefert Abfragen und Parameter (`CommunityPages::request()`/`member()`, Admin-Modul oder
     * Dienst). Mit `$analyse` je SELECT-Anweisung EXPLAIN, Handler-Zähler und Laufzeit samt Verstößen; ohne nur die Zahl der Anweisungen.
     * Legt die Zeile für den Bericht ab und liefert sie samt Seite.
     *
     * @param \Closure(): array{queries: list<string>, params: list<list<mixed>>, view?: string, status?: int} $run
     * @param list<array{0: string, 1: int, 2: float, 3: string}> $allowedQueries
     * @return array<string, mixed>
     */
    public function page(string $label, ?int $budget, \Closure $run, ?string $budgetSource, array $allowedQueries, bool $analyse = true): array
    {
        $started = hrtime(true);
        $page = null;
        $counted = $this->handlers(function () use ($run, &$page): void {
            $page = $run();
        });
        $wall = (hrtime(true) - $started) / 1e6;
        $dbMs = 0.0;
        $allowedMs = 0.0;
        $problems = [];
        $allowed = [];
        $worst = ['ms' => 0.0, 'reads' => 0, 'sql' => ''];
        $details = [];
        foreach ($analyse ? $page['queries'] : [] as $i => $sql) {
            if (preg_match('/^\s*SELECT\b/i', $sql) !== 1) {
                continue;
            }
            $flat = (string) preg_replace('/\s+/', ' ', trim($sql));
            $m = $this->analyse($sql, $page['params'][$i] ?? []);
            $exception = null;
            foreach ($allowedQueries as [$pattern, $maxReads, $maxMs, $reason]) {
                if (preg_match($pattern, $flat) === 1) {
                    $exception = [$maxReads, $maxMs, $reason];
                    break;
                }
            }
            if ($exception === null) {
                $dbMs += $m['ms'];
            } else {
                $allowedMs += $m['ms'];
            }
            $readsMax = $exception[0] ?? QUERY_READS_MAX;
            $msMax = $exception[1] ?? QUERY_MS_MAX;
            $short = substr($flat, 0, 150);
            if ($m['reads'] > $readsMax) {
                $problems[] = 'Lesezugriffe ' . $m['reads'] . ' > ' . $readsMax . ': ' . $short;
            }
            if ($m['ms'] > $msMax) {
                $problems[] = 'Laufzeit ' . $m['ms'] . ' ms > ' . $msMax . ' ms: ' . $short;
            }
            if ($m['scan'] > QUERY_SCAN_MAX) {
                $problems[] = 'Handler_read_rnd_next ' . $m['scan'] . ' > ' . QUERY_SCAN_MAX . ': ' . $short;
            }
            foreach ($m['plan'] as $row) {
                $table = (string) ($row['table'] ?? '');
                if ($table === '' || str_starts_with($table, '<')) {
                    continue;
                }
                $estimate = (int) ($row['rows'] ?? 0);
                $extra = (string) ($row['Extra'] ?? '');
                $where = $table . ' [' . ($row['type'] ?? '?') . ', key ' . ($row['key'] ?? 'NULL') . ', rows ' . $estimate . ', ' . $extra . ']';
                if ((($row['type'] ?? '') === 'ALL' || ($row['key'] ?? null) === null) && $estimate > SORT_ROWS_MAX && !str_contains($extra, 'Impossible')) {
                    $problems[] = 'Tabellenscan ' . $where . ': ' . $short;
                }
                if ((str_contains($extra, 'filesort') || str_contains($extra, 'temporary')) && $estimate > SORT_ROWS_MAX && $exception === null) {
                    $problems[] = 'Sortierung/temporäre Tabelle über große Menge ' . $where . ': ' . $short;
                }
            }
            if ($exception !== null && ($m['reads'] > QUERY_READS_MAX || $m['ms'] > QUERY_MS_MAX)) {
                $allowed[] = $exception[2] . ' (' . $m['reads'] . ' Lesezugriffe, ' . $m['ms'] . ' ms)';
            }
            if ($m['ms'] >= $worst['ms']) {
                $worst = ['ms' => $m['ms'], 'reads' => $m['reads'], 'sql' => $short];
            }
            $details[] = ['sql' => $short, 'ms' => $m['ms'], 'reads' => $m['reads'], 'scan' => $m['scan'], 'plan' => array_map(
                static fn (array $row): string => ($row['table'] ?? '-') . ':' . ($row['type'] ?? '-') . ':' . ($row['key'] ?? 'NULL') . ':' . ($row['rows'] ?? '-') . ($row['Extra'] ? ':' . $row['Extra'] : ''),
                $m['plan']
            )];
        }
        if ($dbMs > PAGE_DB_MS_MAX) {
            $problems[] = 'Datenbankzeit der Seite ' . round($dbMs, 1) . ' ms > ' . PAGE_DB_MS_MAX . ' ms';
        }
        $row = [
            'label' => $label, 'queries' => count($page['queries']), 'structural' => structuralQueries($page['queries']),
            'writes' => count(array_filter($page['queries'], static fn (string $sql): bool => preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $sql) === 1)),
            'budget' => $budget, 'budget_source' => $budgetSource,
            'wall_ms' => round($wall, 1), 'db_ms' => round($dbMs, 1), 'allowed_ms' => round($allowedMs, 1), 'reads' => $counted['reads'], 'scan' => $counted['scan'],
            'worst' => $worst, 'problems' => $problems, 'allowed' => array_values(array_unique($allowed)), 'details' => $details,
            'view' => $page['view'] ?? null, 'status' => $page['status'] ?? null,
        ];
        if ($analyse) {
            $this->pages[] = $row;
        }

        return $row + ['page' => $page];
    }

    /** Bericht als Markdown (Tabelle je Seite, danach Abfragen mit Plan). */
    public function report(array $context): string
    {
        $out = "# Lasttest Community (42X-02)\n\n";
        foreach ($context as $key => $value) {
            $out .= '- ' . $key . ': ' . $value . "\n";
        }
        $out .= "\n| Seite | Abfragen (davon Rechte-Zeilen/Drossel) | Budget | Wandzeit ms | DB-Zeit ms (+ Ausnahmen) | Handler-Lesezugriffe | rnd_next | langsamste Abfrage ms | Ergebnis |\n|---|---|---|---|---|---|---|---|---|\n";
        foreach ($this->pages as $p) {
            $out .= '| ' . $p['label'] . ' | ' . $p['queries'] . ($p['structural'] > 0 ? ' (' . $p['structural'] . ')' : '') . ' | ' . ($p['budget'] ?? '–') . ($p['budget_source'] !== null ? ' (' . $p['budget_source'] . ')' : '')
                . ' | ' . $p['wall_ms'] . ' | ' . $p['db_ms'] . ($p['allowed_ms'] > 0 ? ' (+ ' . $p['allowed_ms'] . ')' : '') . ' | ' . $p['reads'] . ' | ' . $p['scan'] . ' | ' . $p['worst']['ms']
                . ' | ' . ($p['problems'] === [] ? 'bestanden' : count($p['problems']) . ' Verstöße') . ($p['allowed'] !== [] ? '; Ausnahme: ' . implode('; ', $p['allowed']) : '') . " |\n";
        }
        $out .= "\n## Abfragen je Seite (Plan: Tabelle:Typ:Index:geschätzte Zeilen:Extra)\n";
        foreach ($this->pages as $p) {
            $out .= "\n### " . $p['label'] . "\n\n";
            foreach ($p['details'] as $d) {
                $out .= '- ' . $d['ms'] . ' ms, ' . $d['reads'] . ' Lesezugriffe, ' . $d['scan'] . ' rnd_next – `' . str_replace('`', "'", $d['sql']) . '` – ' . implode(' | ', $d['plan']) . "\n";
            }
            foreach ($p['problems'] as $problem) {
                $out .= '- **Verstoß:** ' . $problem . "\n";
            }
        }

        return $out;
    }
}

// ── Daten ───────────────────────────────────────────────────────────────────────────────────────────────────────

/** Beitragsvorlagen (Markdown); die fünfte enthält ein seltenes Wort für die Suche und kommt in etwa 0,1 % der Beiträge vor. */
const BODIES = [
    "Hallo zusammen,\n\nich suche **Tipps** zur Einrichtung meines Servers. Was ist _wichtig_?\n\n- Netzwerk prüfen\n- Updates einspielen\n- Sicherung anlegen\n\n```bash\nsudo apt update && sudo apt upgrade\n```\n\nDanke vorab für jede Einrichtung-Erfahrung!",
    "Bei mir lag es am Netzwerk: Der Router hat nach dem Update die DNS-Einstellungen verloren. Mit einem [Handbuch](https://example.org/handbuch) ging es dann.\n\n> Erst prüfen, dann neu starten.\n\nVielleicht hilft dir das weiter.",
    'Danke, das hat geholfen. Bei mir läuft jetzt alles.',
    "Der Drucker wird erkannt, aber der Treiber meldet einen Fehler. Ich habe schon folgende Schritte versucht:\n\n1. Treiber neu installiert\n2. Dienst neu gestartet\n3. Anderen USB-Anschluss genommen\n\nHat jemand eine Idee, woran es liegen kann?",
    "Kurzer Hinweis zur Zeitsynchronisation: Wenn die Uhr des Servers abweicht, scheitern Anmeldung und Zertifikate. Prüfe `timedatectl` und den NTP-Dienst.",
];

/**
 * Gerendertes HTML der Vorlagen (echter Renderer, sonst Absatz mit escaptem Text).
 *
 * @return list<string>
 */
function renderedBodies(): array
{
    $html = [];
    foreach (BODIES as $body) {
        $result = ContentRenderer::instance()->render($body);
        $html[] = is_string($result['html'] ?? null) && $result['html'] !== '' ? $result['html'] : '<p>' . htmlspecialchars($body, ENT_QUOTES, 'UTF-8') . '</p>';
    }

    return $html;
}

/** Ausdruck für eine Zahl in [0, 1) aus `$n` (multiplikativer Hash, gleich auf MariaDB und MySQL). */
function hashExpr(string $n, int $multiplier): string
{
    return "(((({$n}) * {$multiplier}) MOD 4294967296) / 4294967296)";
}

/**
 * Füllt die Datenbank. Liefert IDs (Konten, Foren, besondere Themen) und Zählungen.
 *
 * @param array{topics: int, posts: int, members: int, reactions: int} $size
 * @return array<string, mixed>
 */
function loadData(MariaDbTestDatabase $db, CommunityPages $w, array $size): array
{
    $pdo = $db->getPdo();
    $T = $size['topics'];
    $P = $size['posts'];
    $M = $size['members'];
    $R = $size['reactions'];
    $timing = [];
    $step = static function (string $name, \Closure $fn) use (&$timing): void {
        $started = microtime(true);
        $fn();
        $timing[$name] = round(microtime(true) - $started, 1);
    };

    // Zeitraum: 2024-01-01 bis einen Tag vor der Uhr der Seiten (CommunityPages: 1800000000 = 2027-01-15 08:00 UTC).
    $base = 1704067200;
    $end = 1800000000 - 86400;
    $span = $end - $base;
    $topicStep = intdiv((int) ($span * 0.95), $T);
    $baseSql = "TIMESTAMP('" . gmdate('Y-m-d H:i:s', $base) . "')";

    // Konten mit Rollen, danach die Mitglieder in einem Zug.
    $w->ids['admin'] = $db->user(['username' => 'admin', 'display_name' => 'Anna Admin', 'role' => 'admin']);
    $w->ids['moderator'] = $db->user(['username' => 'moderator', 'display_name' => 'Moritz Moderator', 'role' => 'moderator']);
    $max = max($P, $R, $M, 400000);
    $step('Zahlentabelle', static function () use ($pdo, $max): void {
        $pdo->exec('CREATE TABLE load_digits (d TINYINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
        $pdo->exec('INSERT INTO load_digits (d) VALUES (0), (1), (2), (3), (4), (5), (6), (7), (8), (9)');
        $pdo->exec('CREATE TABLE load_numbers (n INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
        $digits = strlen((string) ($max - 1));
        $expr = [];
        $from = [];
        for ($i = 0; $i < $digits; $i++) {
            $expr[] = 'd' . $i . '.d * ' . (10 ** $i);
            $from[] = 'load_digits d' . $i;
        }
        $pdo->exec('INSERT INTO load_numbers (n) SELECT ' . implode(' + ', $expr) . ' AS n FROM ' . implode(', ', $from) . ' HAVING n < ' . $max);
    });
    $step('Mitglieder', static function () use ($pdo, $M, $baseSql): void {
        $pdo->exec(
            "INSERT INTO cms_users (username, email, password, display_name, role, status, created_at)
             SELECT CONCAT('mitglied', n), CONCAT('mitglied', n, '@example.test'), 'x', CONCAT('Mitglied ', n), 'member',
                    CASE WHEN n MOD 250 = 7 THEN 'inactive' ELSE 'active' END, {$baseSql} + INTERVAL n MINUTE
             FROM load_numbers WHERE n < {$M} ORDER BY n"
        );
    });
    $userBase = (int) $pdo->query("SELECT MIN(id) FROM cms_users WHERE username LIKE 'mitglied%'")->fetchColumn();
    $w->ids['member'] = $userBase;              // aktivstes Mitglied (schiefe Verteilung: Index 0 schreibt am meisten)
    $w->ids['typical'] = $userBase + intdiv($M, 2);
    $w->ids['team'] = $userBase + 3;            // Mitglied der Gruppe „Team“ (privates Forum)

    // Struktur: 3 Kategorien, 11 Foren in 3 Ebenen.
    $cTech = $db->category(['title' => 'Technik & Hilfe', 'slug' => 'technik-hilfe', 'sort' => 1]);
    $cCommunity = $db->category(['title' => 'Community', 'slug' => 'community', 'sort' => 2]);
    $cIntern = $db->category(['title' => 'Intern', 'slug' => 'intern', 'sort' => 3]);
    $f = [];
    $f['technik'] = $db->forum(['title' => 'Technik', 'slug' => 'technik', 'category' => $cTech, 'sort' => 1]);
    $f['netzwerk'] = $db->forum(['title' => 'Netzwerk', 'slug' => 'netzwerk', 'parent' => $f['technik'], 'sort' => 1]);
    $f['wlan'] = $db->forum(['title' => 'WLAN', 'slug' => 'wlan', 'parent' => $f['netzwerk'], 'sort' => 1]);
    $f['software'] = $db->forum(['title' => 'Software', 'slug' => 'software', 'category' => $cTech, 'sort' => 2]);
    $f['fragen'] = $db->forum(['title' => 'Fragen & Antworten', 'slug' => 'fragen', 'category' => $cTech, 'sort' => 3, 'type' => 'qa']);
    $f['plauderecke'] = $db->forum(['title' => 'Plauderecke', 'slug' => 'plauderecke', 'category' => $cCommunity, 'sort' => 1]);
    $f['projekte'] = $db->forum(['title' => 'Projekte', 'slug' => 'projekte', 'category' => $cCommunity, 'sort' => 2]);
    $f['vorstellungen'] = $db->forum(['title' => 'Vorstellungen', 'slug' => 'vorstellungen', 'parent' => $f['projekte'], 'sort' => 1]);
    $f['team'] = $db->forum(['title' => 'Team', 'slug' => 'team', 'category' => $cIntern, 'sort' => 1, 'inherit' => false]);
    $f['moderation'] = $db->forum(['title' => 'Moderation intern', 'slug' => 'moderation-intern', 'category' => $cIntern, 'sort' => 2, 'inherit' => false]);
    $f['archiv'] = $db->forum(['title' => 'Archiv', 'slug' => 'archiv', 'category' => $cIntern, 'sort' => 3, 'status' => 'archived']);
    // Anteile der Themen in Prozent (Summe 100), in der Reihenfolge der Foren oben.
    $shares = ['technik' => 35, 'netzwerk' => 10, 'wlan' => 5, 'software' => 12, 'fragen' => 12, 'plauderecke' => 10, 'projekte' => 6, 'vorstellungen' => 3, 'team' => 3, 'moderation' => 2, 'archiv' => 2];
    $case = 'CASE';
    $upper = 0;
    foreach ($shares as $key => $share) {
        $upper += $share;
        $case .= ' WHEN n MOD 100 < ' . $upper . ' THEN ' . $f[$key];
    }
    $case .= ' END';

    // Private Foren: Rechte-Zeilen nur für die Gruppe (wer keine Zeile hat, sieht das Forum nicht; ZUGRIFF: 404).
    $team = $db->group('Team');
    $mods = $db->group('Moderation');
    $all = json_encode(array_fill_keys(\CMS\Services\Community\Support\Settings::PERMISSION_KEYS, 1), JSON_THROW_ON_ERROR);
    foreach ([[$f['team'], $team], [$f['moderation'], $mods]] as [$forumId, $groupId]) {
        $db->execute('INSERT INTO cms_community_forum_permissions (forum_id, subject_type, subject_key, permissions_json, updated_at) VALUES (?, ?, ?, ?, ?)', [$forumId, 'group', (string) $groupId, $all, '2024-01-01 00:00:00']);
    }
    $pdo->exec("INSERT INTO cms_user_group_members (user_id, group_id) SELECT {$userBase} + n * 7 + 3, {$team} FROM load_numbers WHERE n < 25");
    $db->join($w->ids['moderator'], $mods);
    $db->join($w->ids['moderator'], $team);
    $db->execute('INSERT INTO cms_community_forum_moderators (forum_id, subject_type, subject_id, include_children) VALUES (?, ?, ?, 1)', [$f['technik'], 'user', $w->ids['moderator']]);
    foreach ([[0, 'Neuling'], [10, 'Mitglied'], [100, 'Stammgast'], [1000, 'Urgestein']] as $i => [$min, $title]) {
        $db->rank(['title' => $title, 'min_posts' => $min, 'sort' => $i]);
    }

    // Themen: Forum nach Anteil, Autor schief verteilt, Zustände nach Rest, zwei besondere Themen im größten Forum.
    $deepReplies = min(PostRepository::POSITION_MAX - 200, intdiv($P - $T, 8));
    // Überlanges Thema: mehr als 2 × POSITION_MAX Antworten, damit die Mitte weder vom Anfang noch vom Ende direkt erreichbar ist (Rest B1).
    $longReplies = intdiv($P - $T, 5) >= 3 * PostRepository::POSITION_MAX + 1000 ? 3 * PostRepository::POSITION_MAX + 1000 : 0;
    $deepIdx = $T - 50;     // n MOD 100 = 50 → nicht im größten Forum; die Fälle unten setzen das Forum ausdrücklich
    $longIdx = $T - 40;
    $isSpecial = "n IN ({$deepIdx}, {$longIdx})";
    $hTopicUser = hashExpr('n + 7', 2246822519);
    $step('Themen', static function () use ($pdo, $T, $M, $userBase, $case, $isSpecial, $f, $baseSql, $topicStep, $hTopicUser): void {
        $pdo->exec(
            "INSERT INTO cms_community_topics (forum_id, user_id, title, slug, status, is_pinned, is_locked, created_at, updated_at, last_post_at)
             SELECT CASE WHEN {$isSpecial} THEN {$f['technik']} ELSE {$case} END,
                    {$userBase} + FLOOR({$M} * POW({$hTopicUser}, 2)),
                    CONCAT(ELT(1 + n MOD 8, 'Frage zur Einrichtung', 'Netzwerk bricht ab', 'Drucker meldet Fehler', 'Update schlägt fehl', 'Neues Projekt', 'Erfahrungen mit Backups', 'WLAN langsam', 'Vorstellung'), ' ', n),
                    CONCAT(ELT(1 + n MOD 8, 'frage-zur-einrichtung', 'netzwerk-bricht-ab', 'drucker-meldet-fehler', 'update-schlaegt-fehl', 'neues-projekt', 'erfahrungen-mit-backups', 'wlan-langsam', 'vorstellung'), '-', n),
                    CASE WHEN {$isSpecial} THEN 'published' WHEN n MOD 37 = 5 THEN 'hidden' WHEN n MOD 101 = 3 THEN 'pending' ELSE 'published' END,
                    CASE WHEN {$isSpecial} THEN 0 WHEN n MOD 997 = 11 THEN 1 ELSE 0 END,
                    CASE WHEN {$isSpecial} THEN 0 WHEN n MOD 53 = 9 THEN 1 ELSE 0 END,
                    {$baseSql} + INTERVAL (n * {$topicStep}) SECOND, {$baseSql} + INTERVAL (n * {$topicStep}) SECOND, {$baseSql} + INTERVAL (n * {$topicStep}) SECOND
             FROM load_numbers WHERE n < {$T} ORDER BY n"
        );
    });
    $topicBase = (int) $pdo->query('SELECT MIN(id) FROM cms_community_topics')->fetchColumn();
    T::same($T - 1, (int) $pdo->query('SELECT MAX(id) FROM cms_community_topics')->fetchColumn() - $topicBase, 'Themen-IDs lückenlos (Index = ID - ' . $topicBase . ')');

    // Beiträge: zuerst eine Quelltabelle (Thema, Zeit, Autor, Status, Vorlage), dann in Zeitfolge eingefügt (IDs steigen mit der Zeit).
    $hTopic = hashExpr('n', 2654435761);
    $hTime = hashExpr('n + 3', 3266489917);
    $hUser = hashExpr('n + 11', 2246822519);
    $replies = $P - $T;
    $created = static fn (string $idx): string => "({$baseSql} + INTERVAL ({$idx} * {$topicStep}) SECOND)";
    $step('Beiträge (Quelle)', static function () use ($pdo, $T, $M, $userBase, $replies, $deepReplies, $longReplies, $deepIdx, $longIdx, $hTopic, $hTime, $hUser, $created, $end, $base, $topicStep): void {
        $pdo->exec('CREATE TABLE load_src (seq INT UNSIGNED NOT NULL PRIMARY KEY, topic_idx INT UNSIGNED NOT NULL, is_first TINYINT NOT NULL, status VARCHAR(20) NOT NULL, user_idx INT UNSIGNED NOT NULL, created_at DATETIME NOT NULL, tpl TINYINT UNSIGNED NOT NULL) ENGINE=InnoDB');
        // Themenstarts: Zeit und Autor des Themas; Status wartend bei wartenden Themen.
        $pdo->exec(
            "INSERT INTO load_src (seq, topic_idx, is_first, status, user_idx, created_at, tpl)
             SELECT n, n, 1, CASE WHEN n MOD 101 = 3 AND n NOT IN ({$deepIdx}, {$longIdx}) THEN 'pending' ELSE 'published' END,
                    FLOOR({$M} * POW(" . hashExpr('n + 7', 2246822519) . ", 2)), {$created('n')}, CASE WHEN n MOD 997 = 0 THEN 5 ELSE 1 + n MOD 4 END
             FROM load_numbers WHERE n < {$T}"
        );
        // Antworten: Thema schief (ältere Themen mehr), jedes siebte Thema ohne Antwort, besondere Themen zuerst; Zeit zwischen Themenstart und Ende.
        $topicIdx = "CASE WHEN n < {$deepReplies} THEN {$deepIdx} WHEN n < " . ($deepReplies + $longReplies) . " THEN {$longIdx}"
            . " ELSE IF(FLOOR({$T} * POW({$hTopic}, 1.5)) MOD 7 = 2, IF(FLOOR({$T} * POW({$hTopic}, 1.5)) = 0, 1, FLOOR({$T} * POW({$hTopic}, 1.5)) - 1), FLOOR({$T} * POW({$hTopic}, 1.5))) END";
        $pdo->exec(
            "INSERT INTO load_src (seq, topic_idx, is_first, status, user_idx, created_at, tpl)
             SELECT {$T} + n, x.idx, 0,
                    CASE WHEN n MOD 50 = 7 THEN 'hidden' WHEN n MOD 100 = 13 THEN 'deleted' WHEN n MOD 200 = 21 THEN 'pending' ELSE 'published' END,
                    FLOOR({$M} * POW({$hUser}, 2.5)),
                    TIMESTAMP('" . gmdate('Y-m-d H:i:s', $base) . "') + INTERVAL (x.idx * {$topicStep} + 60 + FLOOR({$hTime} * ({$end} - {$base} - x.idx * {$topicStep} - 60))) SECOND,
                    CASE WHEN n MOD 997 = 0 THEN 5 ELSE 1 + n MOD 4 END
             FROM (SELECT n, {$topicIdx} AS idx FROM load_numbers WHERE n < {$replies}) x"
        );
    });
    $quoted = static fn (array $list): string => implode(', ', array_map(static fn (string $s): string => (string) $pdo->quote($s), $list));
    $bodies = $quoted(BODIES);
    $htmls = $quoted(renderedBodies());
    $version = ContentRenderer::VERSION;
    $step('Beiträge', static function () use ($pdo, $topicBase, $userBase, $bodies, $htmls, $version): void {
        $pdo->exec(
            "INSERT INTO cms_community_posts (topic_id, forum_id, user_id, is_first_post, status, format, body, body_html, rendered_version, deleted_at, created_at, updated_at)
             SELECT t.id, t.forum_id, {$userBase} + s.user_idx, s.is_first, s.status, 'markdown',
                    CONCAT(ELT(s.tpl, {$bodies}), '\n\nBeitrag ', s.seq), CONCAT(ELT(s.tpl, {$htmls}), '<p>Beitrag ', s.seq, '</p>'), {$version},
                    IF(s.status = 'deleted', s.created_at + INTERVAL 1 DAY, NULL), s.created_at, s.created_at
             FROM load_src s INNER JOIN cms_community_topics t ON t.id = {$topicBase} + s.topic_idx
             ORDER BY s.created_at, s.is_first DESC, s.seq"
        );
        $pdo->exec('DROP TABLE load_src');
    });
    $postBase = (int) $pdo->query('SELECT MIN(id) FROM cms_community_posts')->fetchColumn();

    // Zähler wie im Betrieb (S1): Antworten = veröffentlichte Beiträge ohne Themenstart; letzter Beitrag nur veröffentlicht.
    $step('Zähler Themen', static function () use ($pdo): void {
        $pdo->exec(
            "UPDATE cms_community_topics t INNER JOIN (
                SELECT topic_id, MIN(id) AS first_id, MAX(CASE WHEN status = 'published' THEN id END) AS last_id,
                       SUM(status = 'published' AND is_first_post = 0) AS replies
                FROM cms_community_posts GROUP BY topic_id) a ON a.topic_id = t.id
             SET t.first_post_id = a.first_id, t.last_post_id = COALESCE(a.last_id, a.first_id), t.reply_count = a.replies"
        );
        $pdo->exec('UPDATE cms_community_topics t INNER JOIN cms_community_posts p ON p.id = t.last_post_id SET t.last_post_at = p.created_at, t.last_poster_id = p.user_id, t.updated_at = p.created_at');
        $pdo->exec(
            "UPDATE cms_community_topics t INNER JOIN (SELECT topic_id, SUM(reaction_count) AS r FROM cms_community_posts GROUP BY topic_id) a ON a.topic_id = t.id SET t.reaction_count = a.r"
        );
    });
    // Q&A: zwei von drei beantworteten Themen gelöst (letzte Antwort als Lösung).
    $pdo->exec("UPDATE cms_community_topics SET solution_post_id = last_post_id, solved_at = last_post_at, solved_by = user_id WHERE forum_id = {$f['fragen']} AND reply_count > 0 AND id MOD 3 <> 0");
    // Eine abgelaufene Anheftung im größten Forum (bleibt bis zum Cron angeheftet und läuft im Strom mit).
    $pdo->exec("UPDATE cms_community_topics SET is_pinned = 1, pinned_until = '2026-06-01 00:00:00' WHERE forum_id = {$f['technik']} AND status = 'published' AND is_pinned = 0 ORDER BY id LIMIT 1");

    // Reaktionen: Beiträge schief (ältere mehr), Mitglied gleich verteilt; Dubletten (Beitrag, Mitglied) entfallen.
    if ($R > 0) {
        $step('Reaktionen', static function () use ($pdo, $R, $P, $M, $postBase, $userBase): void {
            $pdo->exec(
                "INSERT IGNORE INTO cms_community_reactions (post_id, user_id, reaction, created_at)
                 SELECT {$postBase} + FLOOR({$P} * POW(" . hashExpr('n', 2654435761) . ", 1.3)), {$userBase} + FLOOR({$M} * " . hashExpr('n + 5', 3266489917) . "),
                        ELT(1 + n MOD 8, 'like', 'like', 'thanks', 'idea', 'love', 'laugh', 'like', 'celebrate'), '2026-06-01 00:00:00'
                 FROM load_numbers WHERE n < {$R}"
            );
            $pdo->exec('UPDATE cms_community_posts p INNER JOIN (SELECT post_id, COUNT(*) AS c FROM cms_community_reactions GROUP BY post_id) r ON r.post_id = p.id SET p.reaction_count = r.c');
            $pdo->exec('UPDATE cms_community_topics t INNER JOIN (SELECT topic_id, SUM(reaction_count) AS r FROM cms_community_posts GROUP BY topic_id) a ON a.topic_id = t.id SET t.reaction_count = a.r');
        });
    }

    $step('Zähler Foren und Mitglieder', static function () use ($pdo): void {
        $pdo->exec(
            "UPDATE cms_community_forums f INNER JOIN (
                SELECT forum_id, COUNT(*) AS topics, SUM(reply_count + 1) AS posts, MAX(last_post_at) AS last_at FROM cms_community_topics WHERE status = 'published' GROUP BY forum_id) a ON a.forum_id = f.id
             SET f.topic_count = a.topics, f.post_count = a.posts, f.last_post_at = a.last_at"
        );
        $pdo->exec(
            "UPDATE cms_community_forums f SET
                f.last_topic_id = (SELECT t.id FROM cms_community_topics t WHERE t.forum_id = f.id AND t.status = 'published' ORDER BY t.last_post_at DESC, t.id DESC LIMIT 1)"
        );
        $pdo->exec('UPDATE cms_community_forums f INNER JOIN cms_community_topics t ON t.id = f.last_topic_id SET f.last_post_id = t.last_post_id, f.last_poster_id = t.last_poster_id');
        $pdo->exec(
            // last_seen_at = jetzt: Dauerbetrieb, das Mitglied war eben da (der erste Besuch je Fenster schreibt einmal, siehe community-performance).
            "INSERT INTO cms_community_user_stats (user_id, topic_count, post_count, reactions_received, trust_level, signature, signature_html, last_post_at, last_seen_at, updated_at)
             SELECT user_id, SUM(is_first_post), COUNT(*), SUM(reaction_count), CASE WHEN COUNT(*) >= 100 THEN 3 WHEN COUNT(*) >= 10 THEN 2 ELSE 1 END,
                    IF(user_id MOD 10 = 3, 'Grüße aus dem Netz', NULL), IF(user_id MOD 10 = 3, '<p>Grüße aus dem Netz</p>', NULL), MAX(created_at), UTC_TIMESTAMP(), '2026-12-01 00:00:00'
             FROM cms_community_posts WHERE status = 'published' AND user_id IS NOT NULL GROUP BY user_id"
        );
    });

    // Abos (Themen und Foren), Lesestände, Meldungen, Sperren, Moderationsprotokoll.
    $step('Abos, Lesestände, Moderation', static function () use ($pdo, $T, $M, $userBase, $topicBase, $f, $w, $postBase, $P): void {
        $subs = $M * 10;
        $pdo->exec(
            "INSERT IGNORE INTO cms_community_subscriptions (user_id, target_type, target_id, mode, created_at)
             SELECT {$userBase} + FLOOR({$M} * POW(" . hashExpr('n + 13', 2654435761) . ", 2)), 'topic', {$topicBase} + FLOOR({$T} * " . hashExpr('n + 17', 3266489917) . "),
                    IF(n MOD 9 = 4, 'digest', 'instant'), '2026-06-01 00:00:00'
             FROM load_numbers WHERE n < {$subs}"
        );
        $forums = implode(', ', [$f['technik'], $f['software'], $f['fragen'], $f['plauderecke'], $f['projekte']]);
        $pdo->exec("INSERT IGNORE INTO cms_community_subscriptions (user_id, target_type, target_id, mode, created_at) SELECT {$userBase} + n * 3, 'forum', ELT(1 + n MOD 5, {$forums}), 'instant', '2026-06-01 00:00:00' FROM load_numbers WHERE n < " . intdiv($M, 3));
        $reads = $M * 60;
        $pdo->exec(
            "INSERT IGNORE INTO cms_community_read_states (user_id, topic_id, last_read_post_id, updated_at)
             SELECT {$userBase} + FLOOR({$M} * POW(" . hashExpr('n + 19', 2246822519) . ", 2)), t.id, t.first_post_id, '2026-10-01 00:00:00'
             FROM load_numbers x INNER JOIN cms_community_topics t ON t.id = {$topicBase} + FLOOR({$T} * " . hashExpr('x.n + 23', 2654435761) . ")
             WHERE x.n < {$reads}"
        );
        // Meldungen: 300 offen, 2000 erledigt; Ziel ein Beitrag, Forum des Beitrags.
        $pdo->exec(
            "INSERT INTO cms_community_reports (target_type, target_id, forum_id, reporter_id, reason, message, status, handled_by, handled_at, created_at)
             SELECT 'post', p.id, p.forum_id, {$userBase} + (x.n * 37) MOD {$M}, ELT(1 + x.n MOD 4, 'spam', 'offensive', 'off_topic', 'other'), 'Bitte prüfen',
                    IF(x.n < 300, 'open', 'resolved'), IF(x.n < 300, NULL, {$w->ids['moderator']}), IF(x.n < 300, NULL, '2026-11-01 00:00:00'),
                    TIMESTAMP('2026-10-01 00:00:00') + INTERVAL x.n HOUR
             FROM load_numbers x INNER JOIN cms_community_posts p ON p.id = {$postBase} + FLOOR({$P} * " . hashExpr('x.n + 29', 3266489917) . ")
             WHERE x.n < 2300"
        );
        // Sperren: 40 aktiv (Ende in der Zukunft oder dauerhaft), 300 aufgehoben oder abgelaufen.
        $pdo->exec(
            "INSERT INTO cms_community_bans (user_id, scope, reason, issued_by, starts_at, ends_at, lifted_at, created_at)
             SELECT {$userBase} + 100 + n * 11, IF(n MOD 3 = 0, 'full', 'write'), 'Regelverstoß', {$w->ids['moderator']}, '2026-01-01 00:00:00',
                    CASE WHEN n < 40 THEN IF(n MOD 2 = 0, NULL, '2027-06-01 00:00:00') WHEN n MOD 2 = 0 THEN '2026-03-01 00:00:00' ELSE NULL END,
                    IF(n >= 40 AND n MOD 2 = 1, '2026-02-01 00:00:00', NULL), '2026-01-01 00:00:00'
             FROM load_numbers WHERE n < 340"
        );
        $actions = implode(', ', array_map(static fn (string $a): string => "'" . $a . "'", \CMS\Services\Community\Repository\ModerationLogRepository::ACTIONS));
        $pdo->exec(
            "INSERT INTO cms_community_moderation_log (actor_id, action, target_type, target_id, forum_id, reason, created_at)
             SELECT IF(n MOD 4 = 0, {$w->ids['admin']}, {$w->ids['moderator']}), ELT(1 + n MOD " . count(\CMS\Services\Community\Repository\ModerationLogRepository::ACTIONS) . ", {$actions}),
                    'topic', {$topicBase} + n MOD {$T}, {$f['technik']}, 'Protokolltest', TIMESTAMP('2025-01-01 00:00:00') + INTERVAL (n * 900) SECOND
             FROM load_numbers WHERE n < 20000"
        );
        // Das aktivste Mitglied hat viele Abos (Reiter „Abos“ mit mehreren Seiten).
        $pdo->exec("INSERT IGNORE INTO cms_community_subscriptions (user_id, target_type, target_id, mode, created_at) SELECT {$w->ids['member']}, 'topic', {$topicBase} + n * 31, 'instant', '2026-06-01 00:00:00' FROM load_numbers WHERE n * 31 < {$T}");
    });

    // Lesestand des aktivsten Mitglieds im tiefen Thema: Mitte des Themas (Messung „ungelesen“ unabhängig vom Zufall der Daten).
    $deepId = $topicBase + $deepIdx;
    $pdo->exec("REPLACE INTO cms_community_read_states (user_id, topic_id, last_read_post_id, updated_at) SELECT {$w->ids['member']}, {$deepId}, id, '2026-10-01 00:00:00' FROM cms_community_posts WHERE topic_id = {$deepId} AND status = 'published' ORDER BY id LIMIT 1 OFFSET " . intdiv($deepReplies, 2));

    $step('ANALYZE', static function () use ($pdo): void {
        $pdo->exec('DROP TABLE load_numbers');
        $pdo->exec('DROP TABLE load_digits');
        $pdo->query('ANALYZE TABLE cms_users, cms_community_topics, cms_community_posts, cms_community_reactions, cms_community_subscriptions, cms_community_read_states, cms_community_user_stats, cms_community_reports, cms_community_bans, cms_community_moderation_log, cms_community_forums')->fetchAll();
    });

    $w->ids['deep'] = $topicBase + $deepIdx;
    $w->ids['long'] = $longReplies > 0 ? $topicBase + $longIdx : 0;
    $popular = (int) $pdo->query("SELECT id FROM cms_community_topics WHERE forum_id = {$f['technik']} AND status = 'published' AND reply_count BETWEEN 10 AND 200 ORDER BY ABS(CAST(reply_count AS SIGNED) - 50) ASC, id DESC LIMIT 1")->fetchColumn();
    $w->ids['popular'] = $popular;
    // Lesestand des aktivsten Mitglieds im typischen Thema: nur der Themenstart (Seite 1 rückt ihn in jeder Welt einmal vor).
    $pdo->exec("REPLACE INTO cms_community_read_states (user_id, topic_id, last_read_post_id, updated_at) SELECT {$w->ids['member']}, id, first_post_id, '2026-10-01 00:00:00' FROM cms_community_topics WHERE id = {$popular}");
    // Drei ausgeblendete Antworten auf Seite 1 des typischen Themas (Moderationsansicht, Befund B3), Zähler wie im Betrieb (S1).
    $hidden = (int) $pdo->exec("UPDATE cms_community_posts SET status = 'hidden' WHERE topic_id = {$popular} AND is_first_post = 0 AND status = 'published' AND id < (SELECT last_post_id FROM cms_community_topics WHERE id = {$popular}) ORDER BY id LIMIT 3");
    $pdo->exec("UPDATE cms_community_topics SET reply_count = reply_count - {$hidden} WHERE id = {$popular}");
    $pdo->exec("UPDATE cms_community_forums SET post_count = post_count - {$hidden} WHERE id = {$f['technik']}");
    $w->ids['team_topic'] = (int) $pdo->query("SELECT id FROM cms_community_topics WHERE forum_id = {$f['team']} AND status = 'published' ORDER BY last_post_at DESC LIMIT 1")->fetchColumn();

    return ['forums' => $f, 'topic_base' => $topicBase, 'post_base' => $postBase, 'user_base' => $userBase, 'deep_replies' => $deepReplies, 'long_replies' => $longReplies, 'timing' => $timing];
}

/** Slug eines Themas für die Adresse. */
function topicPath(CommunityPages $w, int $id, string $suffix = ''): string
{
    $slug = (string) $w->db->getPdo()->query('SELECT slug FROM cms_community_topics WHERE id = ' . $id)->fetchColumn();

    return '/forum/thema/' . $id . '-' . $slug . $suffix;
}

/** Dienste mit Singleton, die eine Messung außerhalb von `CommunityPages::freshProcess()` frisch braucht (Admin, Profil, Moderation). */
function freshServices(): void
{
    foreach ([
        \CMS\Services\Community\Service\ModerationService::class, \CMS\Services\Community\Service\ReportService::class,
        \CMS\Services\Community\Service\BanService::class, \CMS\Services\Community\Service\RankService::class,
        \CMS\Services\Community\Service\ProfileService::class, \CMS\Services\Community\Service\QuoteService::class,
    ] as $class) {
        CommunityWiring::swap($class, null);
    }
}

/**
 * Budgets aus `TESTS/community-performance/run.php` (Quelle der Wahrheit; hier gelesen, nicht abgeschrieben).
 *
 * @return array<string, int> Bezeichnung => Abfragen
 */
function documentedBudgets(): array
{
    $source = (string) file_get_contents(dirname(__DIR__) . '/community-performance/run.php');
    $budgets = [];
    preg_match_all("/\\['([^']+)', '\\/forum[^']*', (?:null|'[a-z]+'), \\[[^\\]]*\\], '[a-z]+', (\\d+), \\d+\\]/u", $source, $pages, PREG_SET_ORDER);
    foreach ($pages as $m) {
        $budgets[$m[1]] = (int) $m[2];
    }
    preg_match_all("/\\['([^']+)', '([a-z]+)', '([a-z]+)', (\\d+)\\]/u", $source, $tabs, PREG_SET_ORDER);
    foreach ($tabs as $m) {
        $budgets['Mitgliederbereich: ' . $m[1]] = (int) $m[4];
    }

    return $budgets;
}

/**
 * Eine Welt: frische Datenbank aus der echten DDL, Lastdaten, Seiten verdrahtet.
 *
 * @param array{topics: int, posts: int, members: int, reactions: int} $size
 * @return array{db: MariaDbTestDatabase, w: CommunityPages, data: array<string, mixed>, seconds: float}
 */
function buildWorld(array $size): array
{
    $db = MariaDbTestDatabase::create();
    $db->getPdo()->exec(\CMS\SchemaManager::getSchemaQueries('cms_', 'utf8mb4')['login_attempts']);
    $started = microtime(true);
    $data = [];
    $w = CommunityPages::onDatabase($db, static function (CommunityPages $w) use ($db, $size, &$data): void {
        $data = loadData($db, $w, $size);
    }, ['posts_per_page' => 15, 'topics_per_page' => 20]);

    return ['db' => $db, 'w' => $w, 'data' => $data, 'seconds' => round(microtime(true) - $started, 1)];
}

/**
 * Die gemessenen Seiten: [Bezeichnung, Art, Ziel, Konto, Abfrageparameter, Budget (Schlüssel aus `community-performance` oder eigene Zahl),
 * erwartete Ansicht, erwarteter Status, frischer Prozess]. Art `page` = Adresse, `member` = Reiter, `admin` = Bereich des Admin-Moduls,
 * `service` = Dienstaufruf hinter einer weiterleitenden Seite. Eigene Budgets sind die gemessenen Zahlen dieses Laufs (Obergrenze).
 *
 * @return list<array{0: string, 1: string, 2: mixed, 3: ?string, 4: array<string, string>, 5: string|int, 6: string, 7: int, 8: bool}>
 */
function loadCases(CommunityPages $w, array $data): array
{
    $pdo = $w->db->getPdo();
    $f = $data['forums'];
    // Tiefe Forumseite: Cursor an Position 80 % des Stroms (Keyset, kein OFFSET in der Anwendung; hier nur zur Wahl der Position).
    $streamed = (int) $pdo->query("SELECT COUNT(*) FROM cms_community_topics WHERE forum_id = {$f['technik']} AND status = 'published' AND is_pinned = 0")->fetchColumn();
    $row = $pdo->query("SELECT id, last_post_at FROM cms_community_topics WHERE forum_id = {$f['technik']} AND status = 'published' AND is_pinned = 0 ORDER BY last_post_at DESC, id DESC LIMIT 1 OFFSET " . (int) floor($streamed * 0.8))->fetch(\PDO::FETCH_ASSOC);
    $deepCursor = (new Cursor((string) $row['last_post_at'], (int) $row['id']))->encode();
    $unanswered = (string) ($w->request('/forum/unbeantwortet')['vars']['next'] ?? '');
    $deep = $w->ids['deep'];
    $deepLast = (int) ceil(((int) $pdo->query('SELECT reply_count FROM cms_community_topics WHERE id = ' . $deep)->fetchColumn() + 1) / 15);
    $lastPost = (int) $pdo->query("SELECT MAX(id) FROM cms_community_posts WHERE topic_id = {$deep} AND status = 'published'")->fetchColumn();

    $cases = [
        ['Startseite (Gast)', 'page', '/forum', null, [], 'Startseite (Gast)', 'index', 200, true],
        ['Startseite (Mitglied)', 'page', '/forum', 'member', [], 9, 'index', 200, true],
        ['Forum (Gast)', 'page', '/forum/technik', null, [], 'Forum (Gast)', 'forum', 200, true],
        ['Forum (Mitglied)', 'page', '/forum/technik', 'member', [], 'Forum (Mitglied)', 'forum', 200, true],
        ['Forum tiefe Seite bei 80 % (Gast)', 'page', '/forum/technik', null, ['nach' => $deepCursor], 'Forum (Gast)', 'forum', 200, true],
        ['Unterforum Ebene 3 (Gast)', 'page', '/forum/wlan', null, [], 'Forum (Gast)', 'forum', 200, true],
        ['Privates Forum (Teammitglied)', 'page', '/forum/team', 'team', [], 'Forum (Mitglied)', 'forum', 200, true],
        ['Privates Forum (Gast)', 'page', '/forum/team', null, [], 'Forum (Gast)', 'not-found', 404, true],
        ['Privates Forum (Mitglied ohne Gruppe)', 'page', '/forum/team', 'member', [], 'Forum (Mitglied)', 'not-found', 404, true],
        ['Thema im privaten Forum (Gast)', 'page', topicPath($w, $w->ids['team_topic']), null, [], 'Thema Seite 1 (Gast)', 'not-found', 404, true],
        ['Thema Seite 1 (Gast)', 'page', topicPath($w, $w->ids['popular']), null, [], 'Thema Seite 1 (Gast)', 'topic', 200, true],
        // Autoren sehen ihre eigenen ausgeblendeten Beiträge mit Text; seit 4.2.12 eine Sammelabfrage für die ganze Seite (Befund B3 behoben).
        ['Thema Seite 1 (Mitglied)', 'page', topicPath($w, $w->ids['popular']), 'member', [], 'Thema Seite 1 (Mitglied)', 'topic', 200, true,
            ['/^\s*SELECT \* FROM cms_community_posts WHERE id IN \(/' => 'Text der eigenen nicht veröffentlichten Beiträge der Seite (eine Sammelabfrage)']],
        ['Thema Seite 1 (Moderation)', 'page', topicPath($w, $w->ids['popular']), 'admin', [], 'Thema Seite 1 (Moderation)', 'topic', 200, true,
            ['/^\s*SELECT \* FROM cms_community_posts WHERE id IN \(/' => 'Text der nicht veröffentlichten Beiträge der Seite (eine Sammelabfrage)']],
        // Vor den Themenseiten des Mitglieds: deren Aufruf rückt den Lesestand bis zur letzten Seite vor.
        ['Ungelesen im tiefen Thema (Mitglied)', 'service', static function () use ($w, $deep): int {
            $postId = \CMS\Services\Community\Service\ReadStateService::instance()->firstUnreadPostId($w->ids['member'], $deep);

            return $postId === null ? 0 : \CMS\Services\Community\Service\PostService::instance()->pageOf($deep, $postId);
        }, 'member', [], 13, 'service', 200, true],
        ['Tiefes Thema Seite 1 (Gast)', 'page', topicPath($w, $deep), null, [], 'Thema Seite 1 (Gast)', 'topic', 200, true],
        ['Tiefes Thema letzte Seite (Gast)', 'page', topicPath($w, $deep, '/seite-' . $deepLast), null, [], 'Thema Seite 3 (Gast)', 'topic', 200, true],
        ['Tiefes Thema letzte Seite (Mitglied)', 'page', topicPath($w, $deep, '/seite-' . $deepLast), 'member', [], 25, 'topic', 200, true],
        // BUDGET (Katalog §2.4): 7; die Welt von community-performance hat auf Folgeseiten keine Reaktionen (Befund INFO-1 im Nachweis).
        ['Thema Seite 2, warmer Prozess (Gast, BUDGET 7)', 'page', topicPath($w, $deep, '/seite-2'), null, [], 7, 'topic', 200, false,
            ['/^\s*SELECT post_id, reaction, COUNT\(\*\) AS n FROM cms_community_reactions WHERE post_id IN/' => 'Reaktionen der Seite (in community-performance ohne Reaktionen auf Seite 2)']],
        ['Forum, warmer Prozess (Gast, BUDGET 7)', 'page', '/forum/technik', null, [], 7, 'forum', 200, false],
        ['Dauerlink letzter Beitrag des tiefen Themas (Gast)', 'service', static function () use ($deep, $lastPost): int {
            $post = (new PostRepository())->find($lastPost);
            $topic = \CMS\Services\Community\Service\TopicService::instance()->get(null, (int) $post['topic_id']);
            if ($topic === null || !\CMS\Services\Community\Service\CommunityAccess::instance()->can(null, 'read', ['post_id' => $lastPost])->allowed) {
                throw new \RuntimeException('Dauerlink: Beitrag nicht lesbar');
            }

            return \CMS\Services\Community\Service\PostService::instance()->pageOf($deep, $lastPost);
        }, null, [], 7, 'service', 200, true],
        ['Liste „neu“ (Gast)', 'page', '/forum/neu', null, [], 'Liste „neu“ (Gast)', 'listing', 200, true],
        ['Liste „neu“ (Mitglied)', 'page', '/forum/neu', 'member', [], 10, 'listing', 200, true],
        // Audit AP-10 (TMP-AP10-5): „aktiv“ und „unbeantwortet“ lesen in zwei Schritten (IDs über idx_community_topics_activity, Zeilen über
        // den Primärschlüssel), damit MySQL 8.0 nicht über alle Themen sortiert; eine Abfrage mehr als „neu“ (Budget 4), Nachmessung AP-11.13.
        ['Liste „aktiv“ (Gast)', 'page', '/forum/aktiv', null, [], 5, 'listing', 200, true],
        ['Liste „unbeantwortet“ (Gast)', 'page', '/forum/unbeantwortet', null, [], 5, 'listing', 200, true],
        ['Liste „unbeantwortet“ Folgeseite (Gast)', 'page', '/forum/unbeantwortet', null, ['nach' => $unanswered], 5, 'listing', 200, true],
        ['Suche ohne Index (Gast)', 'page', '/forum/suche', null, ['q' => 'Einrichtung'], 'Suche (Gast)', 'search', 200, true],
        ['Suche ohne Index, LIKE, häufiges Wort (Mitglied)', 'page', '/forum/suche', 'member', ['q' => 'Einrichtung'], 17, 'search', 200, true],
        ['Suche ohne Index, LIKE, seltenes Wort (Mitglied)', 'page', '/forum/suche', 'member', ['q' => 'Zeitsynchronisation'], 24, 'search', 200, true],
        ['Profil aktivstes Mitglied (Gast)', 'page', '/forum/mitglieder/' . $w->ids['member'], null, [], 8, 'member', 200, true],
        ['Profil gewöhnliches Mitglied (Gast)', 'page', '/forum/mitglieder/' . $w->ids['typical'], null, [], 8, 'member', 200, true],
        ['Mitgliederbereich: Meine Themen', 'member', 'themen', 'member', [], 'Mitgliederbereich: Meine Themen', 'member-themen', 200, true],
        ['Mitgliederbereich: Meine Antworten (Mitglied)', 'member', 'beitraege', 'member', [], 'Mitgliederbereich: Meine Antworten (Mitglied)', 'member-beitraege', 200, true],
        ['Mitgliederbereich: Meine Antworten (Moderation)', 'member', 'beitraege', 'admin', [], 'Mitgliederbereich: Meine Antworten (Moderation)', 'member-beitraege', 200, true],
        ['Mitgliederbereich: Abos', 'member', 'abos', 'member', [], 'Mitgliederbereich: Abos', 'member-abos', 200, true],
        ['Mitgliederbereich: Einstellungen', 'member', 'einstellungen', 'member', [], 'Mitgliederbereich: Einstellungen', 'member-einstellungen', 200, true],
        ['Mitgliederbereich: Moderation (Admin)', 'member', 'moderation', 'admin', [], 'Mitgliederbereich: Moderation', 'member-moderation', 200, true],
        ['Mitgliederbereich: Moderation (Forum-Moderator)', 'member', 'moderation', 'moderator', [], 9, 'member-moderation', 200, true],
        ['Admin: Übersicht', 'admin', 'overview', 'admin', [], 11, 'admin-overview', 200, true],
        ['Admin: Freigaben', 'admin', 'queue', 'admin', [], 5, 'admin-queue', 200, true],
        ['Admin: Meldungen', 'admin', 'reports', 'admin', [], 6, 'admin-reports', 200, true],
        ['Admin: Themen eines großen Forums', 'admin', 'topics', 'admin', ['forum_id' => (string) $f['technik']], 6, 'admin-topics', 200, true],
        ['Admin: Themen eines großen Forums, wartend', 'admin', 'topics', 'admin', ['forum_id' => (string) $f['technik'], 'status' => 'pending'], 6, 'admin-topics', 200, true],
        ['Admin: Sperren', 'admin', 'sanctions', 'admin', [], 3, 'admin-sanctions', 200, true],
        ['Admin: Moderationsprotokoll', 'admin', 'log', 'admin', [], 4, 'admin-log', 200, true],
        ['Admin: Moderationsprotokoll, Filter Aktion', 'admin', 'log', 'admin', ['action' => 'topic.lock'], 4, 'admin-log', 200, true],
        ['Admin: Struktur', 'admin', 'structure', 'admin', [], 3, 'admin-structure', 200, true],
    ];
    // Folgeseite der Freigaben über den Cursor der ersten Seite (Admin-Modul).
    $w->actAs('admin');
    freshServices();
    $first = (new CommunityAdminModule('queue'))->getData($w->ids['admin'], []);
    $cases[] = ['Admin: Freigaben Folgeseite', 'admin', 'queue', 'admin', ['cursor' => (string) ($first['result']['next'] ?? '')], 5, 'admin-queue', 200, true];
    if ($w->ids['long'] > 0) {
        $long = $w->ids['long'];
        $pages = (int) ceil(((int) $pdo->query('SELECT reply_count FROM cms_community_topics WHERE id = ' . $long)->fetchColumn() + 1) / 15);
        $edge = intdiv(PostRepository::POSITION_MAX, 15) + 1;
        $cases[] = ['Überlanges Thema Seite 1 (Gast)', 'page', topicPath($w, $long), null, [], 'Thema Seite 1 (Gast)', 'topic', 200, true];
        $cases[] = ['Überlanges Thema Seite ' . $edge . ' (an der Grenze POSITION_MAX, Gast)', 'page', topicPath($w, $long, '/seite-' . $edge), null, [], 'Thema Seite 3 (Gast)', 'topic', 200, true];
        $cases[] = ['Überlanges Thema letzte Seite ' . $pages . ' (Gast)', 'page', topicPath($w, $long, '/seite-' . $pages), null, [], 'Thema Seite 3 (Gast)', 'topic', 200, true];
        // Mitte des Themas: weiter als POSITION_MAX vom Anfang und vom Ende (bis 4.2.12 404); Folgeschritte über den Schlüssel.
        $cases[] = ['Überlanges Thema Seite ' . intdiv($pages, 2) . ' (Mitte, Gast)', 'page', topicPath($w, $long, '/seite-' . intdiv($pages, 2)), null, [], 'Thema Seite 3 (Gast)', 'topic', 200, true,
            ['/^\s*SELECT id FROM cms_community_posts WHERE topic_id = \? AND status = \'published\' AND id [<>] \? ORDER BY id/' => 'Folgeschritt zur Position in der Mitte eines Themas (je höchstens POSITION_MAX IDs)']];
    }

    return $cases;
}

/**
 * Führt eine Seite aus und misst sie.
 *
 * @param array{0: string, 1: string, 2: mixed, 3: ?string, 4: array<string, string>, 5: string|int, 6: string, 7: int, 8: bool} $case
 * @param array<string, int> $budgets
 * @return array<string, mixed>
 */
function measureCase(array $case, CommunityPages $w, LoadProbe $probe, array $budgets, array $allowedQueries, bool $analyse): array
{
    [$label, $kind, $target, $viewer, $query, $budgetRef, , , $fresh] = $case;
    $explain = $case[9] ?? [];
    $budget = is_string($budgetRef) ? ($budgets[$budgetRef] ?? throw new \RuntimeException('Budget fehlt in community-performance: ' . $budgetRef)) : $budgetRef;
    $source = is_string($budgetRef) ? 'community-performance „' . $budgetRef . '“' : null;
    $db = $w->db;
    $collect = static function (int $before, array $extra) use ($db): array {
        $queries = array_slice($db->log, $before);
        $params = [];
        foreach (array_keys($queries) as $i) {
            $params[] = $db->paramsAt($before + $i);
        }

        return ['queries' => array_values($queries), 'params' => $params] + $extra;
    };
    freshServices();
    if ($kind === 'page' && !$fresh) {
        $w->request($target, $viewer, $query);   // warm wie in community-performance: dieselbe Seite zuvor im selben Prozess
    }
    $run = match ($kind) {
        'page' => static fn (): array => $w->request($target, $viewer, $query, $fresh),
        'member' => static fn (): array => $w->member($target, (string) $viewer) + ['view' => 'member-' . $target, 'status' => 200],
        'admin' => static function () use ($w, $target, $query, $db, $collect): array {
            $w->actAs('admin');                  // Konto und Rechte wie im Adminbereich (Rolle admin), Dienste frisch
            freshServices();
            $before = count($db->log);
            $data = (new CommunityAdminModule($target))->getData($w->ids['admin'], $query);

            return $collect($before, ['view' => 'admin-' . $target, 'status' => 200, 'data' => $data]);
        },
        'service' => static function () use ($w, $target, $viewer, $db, $collect): array {
            $w->actAs($viewer);
            freshServices();
            $before = count($db->log);
            $result = \CMS\Services\Community\Support\ReadScope::run($target);

            return $collect($before, ['view' => 'service', 'status' => 200, 'result' => $result]);
        },
    };

    $m = $probe->page($label, $budget, $run, $source, $allowedQueries, $analyse);
    // Datenbedingte Abfragen, die die Welt des Budgets nicht auslöst (je Fall begründet, im Nachweis als INFO geführt).
    $m['explained'] = [];
    foreach ($explain as $pattern => $reason) {
        $n = count(array_filter($m['page']['queries'], static fn (string $sql): bool => preg_match($pattern, $sql) === 1));
        if ($n > 0) {
            $m['explained'][$reason] = $n;
        }
    }

    return $m;
}

// ── Lauf ────────────────────────────────────────────────────────────────────────────────────────────────────────

$size = loadSize();
$budgets = documentedBudgets();
T::run('Budgets aus community-performance gelesen', static function () use ($budgets): void {
    foreach (['Startseite (Gast)', 'Forum (Gast)', 'Forum (Mitglied)', 'Thema Seite 1 (Gast)', 'Thema Seite 3 (Gast)', 'Thema Seite 1 (Mitglied)', 'Thema Seite 1 (Moderation)', 'Liste „neu“ (Gast)', 'Suche (Gast)', 'Mitgliederbereich: Meine Themen', 'Mitgliederbereich: Abos', 'Mitgliederbereich: Moderation'] as $key) {
        T::check(isset($budgets[$key]), 'Budget „' . $key . '“: ' . ($budgets[$key] ?? 'fehlt'));
    }
});

// 1. Kleine Welt mit gleicher Struktur (ein Zwanzigstel): nur die Zahl der Abfragen je Seite, zum Vergleich mit der großen.
$small = ['topics' => max(500, intdiv($size['topics'], 20)), 'members' => max(200, intdiv($size['members'], 20)), 'reactions' => intdiv($size['reactions'], 20)];
$small['posts'] = max($small['topics'] * 5, intdiv($size['posts'], 20));
$smallCounts = [];
$world = buildWorld($small);
$probe = new LoadProbe($world['db']);
foreach (loadCases($world['w'], $world['data']) as $case) {
    $smallMeasure = measureCase($case, $world['w'], $probe, $budgets, allowedQueries($small), false);
    $smallQueries = $smallMeasure['page']['queries'];
    $smallCounts[$case[0]] = [ownCount($smallMeasure), $smallQueries];
}
$world['w']->close();
$world['db']->dispose();
T::info('kleine Welt: ' . $small['topics'] . ' Themen, ' . $small['posts'] . ' Beiträge, aufgebaut in ' . $world['seconds'] . ' s');

// 2. Große Welt: Messung mit EXPLAIN, Handler-Zählern und Laufzeiten.
$world = buildWorld($size);
$db = $world['db'];
$w = $world['w'];
$data = $world['data'];
$pdo = $db->getPdo();
$probe = new LoadProbe($db);
$allowed = allowedQueries($size);
$variables = [];
foreach ($pdo->query("SHOW VARIABLES WHERE Variable_name IN ('innodb_buffer_pool_size', 'innodb_flush_log_at_trx_commit', 'sort_buffer_size', 'tmp_table_size', 'join_buffer_size')")->fetchAll(\PDO::FETCH_NUM) as [$name, $value]) {
    $variables[$name] = $value;
}
$counts = [];
foreach (['cms_community_topics', 'cms_community_posts', 'cms_users', 'cms_community_reactions', 'cms_community_subscriptions', 'cms_community_read_states', 'cms_community_reports', 'cms_community_moderation_log'] as $table) {
    $counts[$table] = (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
}
$sizes = [];
foreach ($pdo->query("SELECT table_name, ROUND((data_length + index_length) / 1048576) FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name IN ('cms_community_posts', 'cms_community_topics', 'cms_community_reactions', 'cms_community_read_states')")->fetchAll(\PDO::FETCH_NUM) as [$name, $mb]) {
    $sizes[(string) $name] = (int) $mb . ' MB';
}
$context = [
    'Server' => (string) $pdo->query('SELECT VERSION()')->fetchColumn(),
    'Konfiguration' => implode(', ', array_map(static fn (string $k, string $v): string => $k . '=' . $v, array_keys($variables), array_values($variables))) . ', sonst Standard',
    'PHP' => PHP_VERSION,
    'Datenmenge' => implode(', ', array_map(static fn (string $k, int $v): string => $k . ' ' . $v, array_keys($counts), array_values($counts))),
    'Tabellengrößen' => implode(', ', array_map(static fn (string $k, string $v): string => $k . ' ' . $v, array_keys($sizes), array_values($sizes))),
    'Erzeugung' => $world['seconds'] . ' s (' . implode(', ', array_map(static fn (string $k, float $v): string => $k . ' ' . $v . ' s', array_keys($data['timing']), array_values($data['timing']))) . ')',
    'Vergleichswelt' => $small['topics'] . ' Themen, ' . $small['posts'] . ' Beiträge',
];
foreach ($context as $key => $value) {
    T::info($key . ': ' . $value);
}

T::run('Datenmenge und Verteilung', static function () use ($pdo, $size, $counts, $data, $w): void {
    $f = $data['forums'];
    T::same($size['topics'], $counts['cms_community_topics'], 'Themen: ' . $counts['cms_community_topics']);
    T::same($size['posts'], $counts['cms_community_posts'], 'Beiträge: ' . $counts['cms_community_posts']);
    T::check($counts['cms_users'] >= $size['members'], 'Mitglieder: ' . $counts['cms_users']);
    T::check($size['reactions'] === 0 || $counts['cms_community_reactions'] > $size['reactions'] * 0.8, 'Reaktionen: ' . $counts['cms_community_reactions'] . ' (Dubletten entfallen)');
    $status = $pdo->query('SELECT status, COUNT(*) FROM cms_community_posts GROUP BY status')->fetchAll(\PDO::FETCH_KEY_PAIR);
    T::check(($status['hidden'] ?? 0) > 0 && ($status['deleted'] ?? 0) > 0 && ($status['pending'] ?? 0) > 0, 'Beiträge in allen Zuständen: ' . json_encode($status));
    $topics = $pdo->query('SELECT status, COUNT(*) FROM cms_community_topics GROUP BY status')->fetchAll(\PDO::FETCH_KEY_PAIR);
    T::check(($topics['hidden'] ?? 0) > 0 && ($topics['pending'] ?? 0) > 0, 'Themen in allen Zuständen: ' . json_encode($topics));
    $perForum = $pdo->query('SELECT forum_id, COUNT(*) FROM cms_community_topics GROUP BY forum_id')->fetchAll(\PDO::FETCH_KEY_PAIR);
    T::check(count($perForum) === count($f) && max($perForum) >= 0.3 * $size['topics'], 'Themen in allen ' . count($f) . ' Foren, das größte mit ' . max($perForum));
    T::check((int) $pdo->query("SELECT COUNT(*) FROM cms_community_topics WHERE status = 'published' AND reply_count = 0")->fetchColumn() > $size['topics'] * 0.08, 'unbeantwortete Themen vorhanden');
    $deepReplies = (int) $pdo->query('SELECT COUNT(*) FROM cms_community_posts WHERE is_first_post = 0 AND topic_id = ' . $w->ids['deep'])->fetchColumn();
    T::check($deepReplies >= $data['deep_replies'] && $deepReplies < PostRepository::POSITION_MAX, 'tiefes Thema: ' . $deepReplies . ' Antworten (unter POSITION_MAX)');
    T::check($w->ids['popular'] > 0 && $w->ids['team_topic'] > 0, 'typisches Thema (Antwortzahl nahe 50) und Thema im privaten Forum gefunden');
    $wrong = (int) $pdo->query("SELECT COUNT(*) FROM cms_community_topics t WHERE t.reply_count <> (SELECT COUNT(*) FROM cms_community_posts p WHERE p.topic_id = t.id AND p.status = 'published' AND p.is_first_post = 0)")->fetchColumn();
    T::same(0, $wrong, 'reply_count stimmt für jedes Thema (S1)');
});

$results = [];
T::run('Seiten: Ansicht, Abfragebudget, gleiche Abfragezahl wie in der kleinen Welt, EXPLAIN, Lesezugriffe, Laufzeit', static function () use ($w, $data, $probe, $budgets, $allowed, $smallCounts, &$results): void {
    foreach (loadCases($w, $data) as $case) {
        [$label, , , , , , $view, $status] = $case;
        $m = measureCase($case, $w, $probe, $budgets, $allowed, true);
        $results[$label] = $m;
        T::same([$view, $status], [$m['view'], $m['status']], $label . ': Ansicht ' . $view . ', Status ' . $status);
        $explained = array_sum($m['explained']);
        $own = $m['queries'] - $m['structural'] - $explained;
        T::check($own <= $m['budget'], $label . ': ' . $m['queries'] . ' Abfragen'
            . ($m['structural'] > 0 ? ', ohne ' . $m['structural'] . ' für Rechte-Zeilen privater Foren/Drossel' : '')
            . ($explained > 0 ? ', ohne ' . $explained . ' datenbedingte (' . implode('; ', array_keys($m['explained'])) . ')' : '')
            . ($own !== $m['queries'] ? ': ' . $own : '') . ' (Budget ' . $m['budget'] . ($m['budget_source'] !== null ? ', ' . $m['budget_source'] : '') . ')');
        [, $windows] = comparableCount($m['page']['queries']);
        $comparable = ownCount($m);
        if (isset($smallCounts[$label])) {
            T::same($smallCounts[$label][0], $comparable, $label . ': gleiche Zahl an Abfragen wie mit einem Zwanzigstel der Daten (ohne Rechte-Zeilen, datenbedingte' . ($windows > 0 ? ' und ' . $windows . ' LIKE-Fenster' : '') . ')');
            if ($smallCounts[$label][0] !== $comparable) {
                $shape = static fn (array $list): array => array_count_values(array_map(static fn (string $sql): string => substr(preg_replace('/\s+/', ' ', $sql), 0, 120), $list));
                [$a, $b] = [$shape($smallCounts[$label][1]), $shape($m['page']['queries'])];
                foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $sql) {
                    if (($a[$sql] ?? 0) !== ($b[$sql] ?? 0)) {
                        T::info('  Unterschied ' . ($a[$sql] ?? 0) . ' → ' . ($b[$sql] ?? 0) . ': ' . $sql);
                    }
                }
            }
        }
        T::check($windows <= intdiv(CommunitySearch::LIKE_WINDOW, 5000), $label . ': höchstens zehn LIKE-Fenster (' . $windows . ')');
        T::same([], $m['problems'], $label . ': EXPLAIN, Lesezugriffe und Laufzeit in den Grenzen (DB ' . $m['db_ms'] . ' ms, ' . $m['reads'] . ' Lesezugriffe)');
        T::info($label . ': ' . $m['queries'] . ' Abfragen, Wand ' . $m['wall_ms'] . ' ms, DB ' . $m['db_ms'] . ' ms' . ($m['allowed_ms'] > 0 ? ' + ' . $m['allowed_ms'] . ' ms Ausnahmen' : '') . ', langsamste ' . $m['worst']['ms'] . ' ms');
    }
});

T::run('Einzelprüfungen: Keyset, Rechte, Suche, Thema-Seiten', static function () use ($results, $w, $data, $pdo): void {
    $first = $results['Forum (Gast)'];
    $deep = $results['Forum tiefe Seite bei 80 % (Gast)'];
    T::check(count($first['page']['vars']['topics'] ?? []) >= 20 && count($deep['page']['vars']['topics'] ?? []) === 20, 'Forum: 20 Themen auf Seite 1 (plus Anheftungen) und auf der tiefen Seite');
    T::check($deep['reads'] <= $first['reads'] * 2 + 200, 'tiefe Forumseite liest nicht mit der Position mehr (' . $deep['reads'] . ' gegen ' . $first['reads'] . ' Lesezugriffe auf Seite 1)');
    foreach ($results as $label => $m) {
        T::check(!preg_match('/\bOFFSET\b/i', implode(' ', $m['page']['queries'])), $label . ': kein OFFSET (ZÄHLER)');
    }
    $last = $results['Tiefes Thema letzte Seite (Gast)'];
    T::check(count($last['page']['vars']['posts'] ?? []) >= 1 && ($last['page']['meta']['next'] ?? null) === null, 'tiefes Thema: letzte Seite zeigt Beiträge und keine Folgeseite');
    T::same('unavailable', $results['Suche ohne Index (Gast)']['page']['vars']['result']['source'] ?? null, 'Suche ohne Index: Gäste „nicht verfügbar“');
    foreach (['Suche ohne Index, LIKE, häufiges Wort (Mitglied)', 'Suche ohne Index, LIKE, seltenes Wort (Mitglied)'] as $label) {
        $hits = $results[$label]['page']['vars']['result']['results'] ?? [];
        T::check($hits !== [], $label . ': Treffer (' . count($hits) . ')');
        $private = array_filter($hits, static fn (array $hit): bool => in_array((int) $hit['forum_id'], [$data['forums']['team'], $data['forums']['moderation']], true));
        T::same([], array_values($private), $label . ': kein Treffer aus einem privaten Forum für ein Mitglied ohne Gruppe');
    }
    $state = $pdo->query('SELECT t.last_post_id, t.last_post_at, t.status, r.last_read_post_id FROM cms_community_topics t LEFT JOIN cms_community_read_states r ON r.topic_id = t.id AND r.user_id = ' . $w->ids['member'] . ' WHERE t.id = ' . $w->ids['deep'])->fetch(\PDO::FETCH_ASSOC);
    T::check(($results['Ungelesen im tiefen Thema (Mitglied)']['page']['result'] ?? 0) > 1, 'ungelesen: Seite des ersten ungelesenen Beitrags in der Mitte des Themas (Seite ' . ($results['Ungelesen im tiefen Thema (Mitglied)']['page']['result'] ?? 0) . ', ' . json_encode($state) . ')');
    // Befund B3 (behoben 4.2.12): die Moderation lädt den Text der nicht veröffentlichten Beiträge der Seite in einer Sammelabfrage.
    $moderation = $results['Thema Seite 1 (Moderation)'];
    $unpublished = count(array_filter($moderation['page']['vars']['posts'] ?? [], static fn (array $p): bool => ($p['status'] ?? 'published') !== 'published' && ($p['view'] ?? '') === 'full' && (string) ($p['body'] ?? '') !== ''));
    $single = count(array_filter($moderation['page']['queries'], static fn (string $sql): bool => preg_match('/^\s*SELECT \* FROM cms_community_posts WHERE id = \? LIMIT 1$/', $sql) === 1));
    $batched = count(array_filter($moderation['page']['queries'], static fn (string $sql): bool => preg_match('/^\s*SELECT \* FROM cms_community_posts WHERE id IN \(/', $sql) === 1));
    T::check($unpublished >= 3, 'Thema Seite 1 (Moderation): mindestens drei nicht veröffentlichte Beiträge mit Text auf der Seite (' . $unpublished . ')');
    T::same([0, 1], [$single, $batched], 'Thema Seite 1 (Moderation): keine Einzelabfrage, eine Sammelabfrage für ' . $unpublished . ' nicht veröffentlichte Beiträge (Befund B3)');
    // Befund B2 (behoben 4.2.12): Übersicht aus den Zählern der Foren, gleich der Zählung nach S1.
    $overview = $results['Admin: Übersicht']['page']['data']['stats'] ?? [];
    $s1 = $pdo->query("SELECT (SELECT COUNT(*) FROM cms_community_topics WHERE status = 'published'), (SELECT COUNT(*) FROM cms_community_posts p INNER JOIN cms_community_topics t ON t.id = p.topic_id WHERE t.status = 'published' AND p.status = 'published')")->fetch(\PDO::FETCH_NUM);
    T::same([(int) $s1[0], (int) $s1[1]], [(int) ($overview['topics'] ?? -1), (int) ($overview['posts'] ?? -1)], 'Admin-Übersicht: Themen und Beiträge aus den Forenzählern gleich der Zählung (Befund B2)');
    T::check($results['Admin: Übersicht']['reads'] < 5000, 'Admin-Übersicht: ' . $results['Admin: Übersicht']['reads'] . ' Lesezugriffe (vorher rund 494.000)');
    $queue = $results['Admin: Freigaben']['page']['data']['result'] ?? [];
    T::check(count($queue['items'] ?? []) === CommunityAdminModule::PER_PAGE && ($queue['next'] ?? null) !== null, 'Freigaben: volle Seite mit Folgeseite');
    if ($w->ids['long'] > 0) {
        $replies = (int) $pdo->query('SELECT reply_count FROM cms_community_topics WHERE id = ' . $w->ids['long'])->fetchColumn();
        $pages = (int) ceil(($replies + 1) / 15);
        T::same($pages, (int) ($results['Überlanges Thema Seite 1 (Gast)']['page']['vars']['pages'] ?? 0), 'überlanges Thema: Seitenzahl aus ' . $replies . ' Antworten');
        T::check($replies > 2 * PostRepository::POSITION_MAX, 'überlanges Thema: mehr als 2 × POSITION_MAX Antworten (' . $replies . ')');
        $middle = $results['Überlanges Thema Seite ' . intdiv($pages, 2) . ' (Mitte, Gast)'];
        $shown = array_values(array_filter($middle['page']['vars']['posts'] ?? [], static fn (array $p): bool => ($p['status'] ?? '') === 'published'));
        $position = (intdiv($pages, 2) - 1) * 15 + 1;
        $expectedFirst = (int) $pdo->query("SELECT id FROM cms_community_posts WHERE topic_id = {$w->ids['long']} AND status = 'published' ORDER BY id LIMIT 1 OFFSET " . ($position - 1))->fetchColumn();
        T::same([200, 15, $expectedFirst], [$middle['page']['status'] ?? 0, count($shown), (int) ($shown[0]['id'] ?? 0)], 'überlanges Thema: Seite in der Mitte zeigt 15 Beiträge ab Position ' . $position . ' (bis 4.2.12 404)');
    } else {
        T::info('überlanges Thema übersprungen: zu wenige Beiträge für ' . (3 * PostRepository::POSITION_MAX + 1000) . ' Antworten');
    }
});

T::run('Suchindex (TNT): Aufbau und Suche über den Index', static function () use ($size, $db, $w, $probe, $allowed): void {
    if (!$size['search_index']) {
        T::info('Suchindex übersprungen (CMS_TEST_LOAD_SEARCH_INDEX=0)');

        return;
    }
    $dir = sys_get_temp_dir() . '/cms-community-load-index-' . getmypid();
    @mkdir($dir, 0700, true);
    register_shutdown_function(static function () use ($dir): void {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    });
    $make = static fn (): CommunitySearch => new CommunitySearch($db, null, static fn (): int => 1800000000, null, null, null, static fn (): string => $dir, null, null, 'de', static fn (): string => str_repeat('k', 48));
    $search = $make();
    $state = ['after_id' => 0, 'max_id' => (int) $db->getPdo()->query('SELECT MAX(id) FROM cms_community_posts')->fetchColumn(), 'created' => false];
    $started = microtime(true);
    do {
        $step = $search->rebuildStep($state);
        $state = $step['state'];
    } while (!$step['done']);
    $built = round(microtime(true) - $started, 1);
    T::info('Suchindex aufgebaut in ' . $built . ' s');
    T::check(($make()->status()['built'] ?? false) === true, 'Suchindex aufgebaut (' . $built . ' s)');
    foreach ([['Einrichtung', 'häufiges Wort'], ['Zeitsynchronisation', 'seltenes Wort'], ['Drucker Treiber', 'zwei Wörter']] as [$q, $what]) {
        foreach ([[null, 'Gast'], ['member', 'Mitglied']] as [$viewer, $who]) {
            $label = 'Suche mit Index, ' . $what . ' (' . $who . ')';
            freshServices();
            $m = $probe->page($label, SEARCH_INDEX_BUDGET, static function () use ($w, $make, $q, $viewer, $db): array {
                $w->actAs($viewer);
                $before = count($db->log);
                $result = $make()->search($viewer === null ? null : $w->ids[$viewer], $q);
                $queries = array_slice($db->log, $before);
                $params = [];
                foreach (array_keys($queries) as $i) {
                    $params[] = $db->paramsAt($before + $i);
                }

                return ['queries' => array_values($queries), 'params' => $params, 'view' => 'search-service', 'status' => !empty($result['success']) ? 200 : 500, 'result' => $result];
            }, null, $allowed);
            T::same(200, $m['status'], $label . ': Erfolg');
            T::check($m['queries'] <= SEARCH_INDEX_BUDGET, $label . ': ' . $m['queries'] . ' Abfragen (Budget ' . SEARCH_INDEX_BUDGET . ')');
            T::same([], $m['problems'], $label . ': EXPLAIN, Lesezugriffe und Laufzeit in den Grenzen (DB ' . $m['db_ms'] . ' ms, Wand ' . $m['wall_ms'] . ' ms)');
            T::check(($m['page']['result']['source'] ?? '') === 'index' && count($m['page']['result']['results'] ?? []) > 0, $label . ': Treffer aus dem Index (' . count($m['page']['result']['results'] ?? []) . ')');
            T::info($label . ': ' . $m['queries'] . ' Abfragen, Wand ' . $m['wall_ms'] . ' ms, DB ' . $m['db_ms'] . ' ms');
        }
    }
});

$report = $probe->report($context + ['Lauf' => gmdate('Y-m-d H:i') . ' UTC']);
$file = getenv('CMS_TEST_LOAD_REPORT');
if (is_string($file) && $file !== '') {
    file_put_contents($file, $report);
    T::info('Bericht: ' . $file);
}
if (T::$verbose) {
    echo PHP_EOL . $report;
}
$w->close();
$db->dispose();

T::finish();
