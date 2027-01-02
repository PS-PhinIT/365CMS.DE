<?php
/**
 * Database Class - PDO Wrapper with Security
 * 
 * Secure database abstraction layer with prepared statements
 * 
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS;

use PDO;
use PDOException;
use CMS\Contracts\DatabaseInterface;

if (!defined('ABSPATH')) {
    exit;
}

class Database implements DatabaseInterface
{
    private static ?self $instance = null;
    private static bool $watchContent = false;
    private ?PDO $pdo = null;
    public string $prefix = 'cms_';
    public string $last_error = '';
    private ?\PDOStatement $lastStatement = null;

    /**
     * Release-Prüfung 4.1.0 (PERF, db:3): Request-Cache für tableExists()/columnExists().
     * Gemerkt werden nur positive Ergebnisse (eine Tabelle, die über rohes PDO angelegt wird, bleibt so
     * sofort sichtbar); CREATE/ALTER/DROP/RENAME über diese Klasse leeren den Cache in noteWrite().
     *
     * @var array<string, true>
     */
    private array $schemaExistsCache = [];

    /**
     * Audit 4.3.6 (PERF-08): Existenzprüfungen über Requests hinweg in einer Datei unter cache/ (je Datenbank, Präfix und
     * Schemastand). Treffer gelten eine Stunde, Fehlanzeigen fünf Minuten. DROP/RENAME/ALTER/CREATE über diese Klasse
     * verwerfen die Einträge der Tabelle und alle Fehlanzeigen, flushSchemaCache() und eine Schemareparatur
     * (SchemaManager::clearFlag()) die Datei. Gelesen und geschrieben wird der Cache nur im Web-Request, damit Cron, Konsole und
     * Tests den Stand der Datenbank immer direkt lesen. Verworfen wird er überall: DDL und flushSchemaCache() auf der Konsole
     * (z. B. `backup:restore`, `schema:update`) bereinigen dieselbe Datei wie im Web-Request.
     *
     * Jede Bereinigung schreibt den Zeitpunkt nach `_flushed`. Ein Request, dessen information_schema-Abfrage vor diesem
     * Zeitpunkt begann, schreibt sein Ergebnis nicht mehr zurück (es könnte vor der Schemaänderung gelesen sein).
     *
     * Viele Stellen legen Tabellen und Spalten über getPdo()->exec() an, das noteWrite() nicht sieht; die Verbindung
     * (Db\SchemaTrackingPdo) meldet solche DDL deshalb selbst (forgetSchemaAfterDdl()). Fehlanzeigen aus dem laufenden
     * Request gelten erst ab dem nächsten (eine im Request gemerkte Fehlanzeige verhinderte im ersten Entwurf in
     * SchemaManager::ensurePostLocaleColumns() die Indizes idx_status_locale_*).
     *
     * @var array<string, array{0: bool, 1: int}>|null
     */
    private ?array $persistentSchemaCache = null;
    /** Gab es die Cache-Datei, als dieser Request sie gelesen hat? (Fehlt sie später, hat jemand sie gelöscht.) */
    private bool $persistentSchemaFileLoaded = false;
    private const SCHEMA_CACHE_HIT_TTL = 3600;
    private const SCHEMA_CACHE_MISS_TTL = 300;

    /**
     * Audit 4.2.0 (AP-10.8): Fehlercodes einer abgerissenen Verbindung (2006 „server has gone away“, 2013 „Lost connection“,
     * 4031 MySQL 8 nach `wait_timeout`, 1927 MariaDB nach `KILL`).
     */
    private const CONNECTION_LOST_CODES = [2006, 2013, 4031, 1927];

    /** Audit 4.2.0 (AP-10.8): Nach so vielen Sekunden ohne Anweisung wird die Verbindung vor der nächsten geprüft. */
    private const IDLE_PING_SECONDS = 5.0;

    /** Verbindung, Sitzungszone und Wiederaufbau liegen bei dieser Klasse (gesetzt von connect()). */
    private bool $managedConnection = false;
    private float $lastActivity = 0.0;
    /** PHP-Versatz (`date('P')`), für den die Sitzungszone zuletzt gesetzt wurde. */
    private string $sessionOffset = '';
    /** Wert, den connect()/syncSessionTimeZone() für `time_zone` gesetzt hat ('' = keiner). */
    private string $appliedTimeZone = '';
    /** Die Anfrage darf nur lesen (4.5.4, Http\ReadOnlyMode); gilt auch für jede neue Verbindung. */
    private bool $readOnly = false;
    /** Abweichung von NOW() gegenüber der PHP-Ortszeit in Minuten (0 = exakt; nur bei Zonen außerhalb des Serverbereichs). */
    private int $sessionTimeZoneDeviation = 0;
    
    /**
     * Singleton instance
     */
    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Alias for instance() – WordPress-style naming used by plugins
     */
    public static function get_instance(): self
    {
        return self::instance();
    }
    
    /**
     * Private constructor
     */
    private function __construct()
    {
        $this->connect();
        
        // H-10: Schema-Erstellung via SchemaManager (ausgelagert aus Database-God-Klasse)
        try {
            (new SchemaManager($this))->createTables();
        } catch (\Exception $e) {
            error_log('Database: SchemaManager::createTables() warning: ' . $this->sanitizeDiagnosticText($e->getMessage()));
            // Nicht werfen – App soll weiterlaufen
        }
    }

    /**
     * 4.4.6: Ist die Datenbank nicht erreichbar (Aufbau gescheitert oder Verbindung abgerissen)? Fehlerhafte Anweisungen und
     * fehlende Tabellen zählen nicht: Sie gehen durch Warten nicht weg.
     */
    public static function isConnectionFailure(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof \RuntimeException && str_starts_with($current->getMessage(), 'Database connection failed')) {
                return true;
            }
            if ($current instanceof PDOException && in_array((int) ($current->errorInfo[1] ?? 0), [2002, 2003, ...self::CONNECTION_LOST_CODES], true)) {
                // Ein Plugin kann eine eigene, fremde Datenbank ansprechen. Antwortet die des CMS noch, ist es dessen Fehler.
                return !self::isReachable();
            }
        }

        return false;
    }

    private static function isReachable(): bool
    {
        if (self::$instance?->pdo === null) {
            return false;
        }
        try {
            @self::$instance->pdo->query('SELECT 1')->closeCursor();
        } catch (PDOException $e) {
            return !self::isConnectionLost($e);
        }

        return true;
    }

    /**
     * Connect to database
     */
    private function connect(): void
    {
        // Präfix aus Konfigurationskonstante übernehmen (muss VOR SchemaManager gesetzt sein)
        $this->prefix = defined('DB_PREFIX') ? DB_PREFIX : 'cms_';

        try {
            $dsn = sprintf(
                'mysql:host=%s;dbname=%s;charset=%s',
                DB_HOST,
                DB_NAME,
                DB_CHARSET
            );
            
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
                // H-11: Native Prepared Statements (sicherer, kein PHP-seitiges Quoting)
                // bindParams() stellt sicher, dass LIMIT/OFFSET als PARAM_INT gebunden werden,
                // sodass MariaDB diese korrekt akzeptiert (keine String-Quotierung wie bei Emulation).
                PDO::ATTR_EMULATE_PREPARES   => false,
                // Seit PHP 8.5 ist PDO::MYSQL_ATTR_INIT_COMMAND veraltet; Pdo\Mysql gibt es ab PHP 8.4.
                // 4.3.6 (INJECT-04): zusammen mit dem Zeichensatz NO_BACKSLASH_ESCAPES aus dem sql_mode der Sitzung nehmen.
                self::mysqlAttribute('ATTR_INIT_COMMAND') => self::sessionInitCommand((string) DB_CHARSET),
            ];
            
            // Audit 4.3.6 (PERF-08): meldet DDL auch über getPdo()->exec() an den Existenz-Cache.
            $pdo = new Db\SchemaTrackingPdo($dsn, DB_USER, DB_PASS, $options);
            $pdo->onSchemaChange(fn (string $sql) => $this->forgetSchemaAfterDdl($sql));
            $this->pdo = $pdo;
            $this->managedConnection = true;
            $this->lastActivity = microtime(true);

            // Sitzungszeitzone an PHP angleichen: Viele Abfragen vergleichen NOW()/CURRENT_TIMESTAMP-
            // Werte mit date(...) aus PHP (Rate-Limits, Firewall, Sicherheitsalarme, Mail-Queue).
            // Läuft MySQL z. B. in UTC und PHP in Europe/Berlin, lag das Prüffenster sonst in der Zukunft
            // und Login-/Reset-/API-Limits zählten nie. Fehler hier dürfen die Verbindung nicht kippen.
            $this->sessionOffset = '';
            $this->appliedTimeZone = '';
            $this->syncSessionTimeZone();
            if ($this->readOnly) {
                $pdo->enterReadOnly();
            }
            
        } catch (PDOException $e) {
            error_log('Database connection failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
            $this->pdo = null;
            throw new \RuntimeException('Database connection failed. Please check the database configuration.', 0, $e);
        }
    }
    
    /**
     * 4.5.4 („Als Benutzer ansehen“): Ab jetzt nur noch lesen, bis zum Ende der Anfrage. Diese Klasse und die Verbindung lehnen andere
     * Anweisungen ab, und der Server öffnet jede Transaktion nur lesend. Nach einem Neuaufbau gilt alles wieder.
     *
     * @throws \PDOException wenn der Server die Nur-Lese-Sitzung ablehnt
     */
    public function enterReadOnlyMode(): void
    {
        $this->ensureConnection();
        if ($this->pdo instanceof Db\SchemaTrackingPdo) {
            $this->pdo->enterReadOnly();
        } elseif ($this->pdo !== null) {
            $this->pdo->exec(Db\SchemaTrackingPdo::READ_ONLY_SESSION);
        }
        $this->readOnly = true;
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    /** @throws Db\ReadOnlyException */
    private function assertReadable(string $sql): void
    {
        if ($this->readOnly && !Http\ReadOnlyMode::allows($sql)) {
            throw new Db\ReadOnlyException('In dieser Anfrage gesperrt: ' . (self::statementKeyword($sql) ?: 'unbekannte Anweisung'));
        }
    }

    /**
     * Audit 4.2.0 (AP-10, INFO-4 und INFO-5): Sitzungszone = aktueller PHP-Versatz. Läuft ein Prozess (Cron, Warteschlange) über
     * eine Zeitumstellung, ändert sich `date('P')`; die Zone wird dann vor der nächsten Anweisung neu gesetzt, sonst rechnete
     * NOW() bis zum Ende der Verbindung eine Stunde falsch. Hat jemand die Zone inzwischen selbst gesetzt (Datenbank-Sicherung:
     * `+00:00` für den Dump), bleibt sie.
     *
     * Versätze außerhalb des Serverbereichs (MariaDB: -12:59 bis +13:00; Pacific/Chatham +13:45, Pacific/Kiritimati +14:00):
     * zuerst die benannte PHP-Zone (wirkt, wenn die Zeitzonentabellen des Servers geladen sind), sonst bleibt eine Sitzung,
     * deren Zone schon stimmt (Server in derselben Zone), sonst der nächstgelegene zulässige Versatz. Die verbleibende
     * Abweichung steht in `sessionTimeZoneDeviation()` und einmal im Fehlerprotokoll.
     */
    private function syncSessionTimeZone(): void
    {
        $offset = date('P');
        $previous = $this->sessionOffset;
        $this->sessionOffset = $offset;
        if ($this->pdo === null || preg_match('/^[+-]\d{2}:\d{2}$/', $offset) !== 1) {
            return;
        }
        try {
            if ($previous !== '' && $this->appliedTimeZone !== ''
                && (string) $this->pdo->query('SELECT @@session.time_zone')->fetchColumn() !== $this->appliedTimeZone) {
                return;
            }
            $minutes = intdiv((int) date('Z'), 60);
            try {
                $this->pdo->exec("SET time_zone = '" . $offset . "'");
                $this->appliedTimeZone = $offset;
                $this->sessionTimeZoneDeviation = 0;

                return;
            } catch (\PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1298) {
                    throw $e;
                }
            }
            $named = date_default_timezone_get();
            if (preg_match('#^[A-Za-z]+(?:/[A-Za-z0-9_+\-]+)+$#', $named) === 1) {
                try {
                    $this->pdo->exec('SET time_zone = ' . $this->pdo->quote($named));
                    if ($this->sessionDeviationMinutes($minutes) === 0) {
                        $this->appliedTimeZone = $named;
                        $this->sessionTimeZoneDeviation = 0;

                        return;
                    }
                } catch (\PDOException) {
                    // Zeitzonentabellen nicht geladen (Fehler 1298): weiter mit dem Rückfall.
                }
            }
            if ($previous === '' && $this->sessionDeviationMinutes($minutes) === 0) {
                $this->appliedTimeZone = (string) $this->pdo->query('SELECT @@session.time_zone')->fetchColumn();
                $this->sessionTimeZoneDeviation = 0;

                return;
            }
            $clamped = $minutes > 0 ? '+13:00' : '-12:59';
            $this->pdo->exec("SET time_zone = '" . $clamped . "'");
            $this->appliedTimeZone = $clamped;
            $this->sessionTimeZoneDeviation = $minutes - ($minutes > 0 ? 780 : -779);
            error_log('Database: Sitzungszone ' . $offset . ' (' . $this->sanitizeDiagnosticText($named, 60) . ') vom Server abgelehnt, '
                . $clamped . ' gesetzt; NOW() weicht ' . $this->sessionTimeZoneDeviation . ' Minuten von der PHP-Ortszeit ab. Zeitzonentabellen laden (mariadb-tzinfo-to-sql) behebt das.');
        } catch (\Throwable $e) {
            error_log('Database: time_zone konnte nicht gesetzt werden: ' . $this->sanitizeDiagnosticText($e->getMessage()));
        }
    }

    /** Minuten, um die NOW() der Sitzung von der erwarteten PHP-Ortszeit abweicht. */
    private function sessionDeviationMinutes(int $expectedMinutes): int
    {
        return $expectedMinutes - (int) $this->pdo->query('SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW())')->fetchColumn();
    }

    /**
     * Abweichung von NOW() gegenüber der PHP-Ortszeit in Minuten: 0 im Normalfall; ungleich 0 nur, wenn der Server den Versatz
     * der PHP-Zone nicht annimmt und keine Zeitzonentabellen hat (Audit AP-10, INFO-5).
     */
    public function sessionTimeZoneDeviation(): int
    {
        return $this->sessionTimeZoneDeviation;
    }

    /**
     * Audit 4.2.0 (AP-10.8): vor einer Anweisung. War die Verbindung länger ungenutzt (Cron, Warteschlange, lange Uploads), wird
     * sie geprüft und außerhalb einer Transaktion neu aufgebaut, bevor `wait_timeout` des Servers zu „server has gone away“
     * führt; danach die Sitzungszone, falls sich der PHP-Versatz geändert hat (INFO-4).
     */
    private function ensureConnection(): void
    {
        if (!$this->managedConnection || $this->pdo === null) {
            return;
        }
        $now = microtime(true);
        if ($now - $this->lastActivity >= self::IDLE_PING_SECONDS) {
            try {
                @$this->pdo->query('SELECT 1')->closeCursor();
            } catch (\PDOException $e) {
                if (!self::isConnectionLost($e) || $this->pdo->inTransaction()) {
                    throw $e;
                }
                $this->reconnect('Verbindung nach ' . (int) ($now - $this->lastActivity) . ' s ohne Anweisung getrennt');
            }
        }
        $this->lastActivity = $now;
        if (date('P') !== $this->sessionOffset) {
            $this->syncSessionTimeZone();
        }
    }

    /** Audit 4.2.0 (AP-10.8): Verbindung abgerissen (Server neu gestartet, `wait_timeout`, `KILL`)? */
    public static function isConnectionLost(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof PDOException && in_array((int) ($current->errorInfo[1] ?? 0), self::CONNECTION_LOST_CODES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Audit 4.2.0 (AP-10.8): neue Verbindung mit denselben Einstellungen. Nur außerhalb einer Transaktion: eine abgerissene
     * Transaktion ist auf dem Server verworfen, ihr Rest darf nicht still in einer neuen Verbindung weiterlaufen.
     */
    private function reconnect(string $reason): void
    {
        error_log('Database: ' . $reason . '; neue Verbindung.');
        $this->pdo = null;
        $this->connect();
    }

    /**
     * Create required tables (Public wrapper for repair)
     * H-10: Delegiert an MigrationManager
     */
    /**
     * @return list<string> unerwartete Fehler der Migrationsschritte (leer = ohne Fehler), siehe MigrationManager::failures()
     */
    public function repairTables(): array
    {
        return (new MigrationManager($this))->repairTables();
    }



    
    /**
     * Prepare statement
     */
    public function prepare(string $sql): \PDOStatement|false
    {
        if ($this->pdo === null) {
            error_log('Database::prepare() - CRITICAL: PDO connection is null!');
            error_log('SQL attempted: ' . $this->summarizeSqlForLog($sql));
            error_log('DB Config - Host: ' . $this->sanitizeDiagnosticText((string)DB_HOST, 160) . ', Name: ' . $this->sanitizeDiagnosticText((string)DB_NAME, 160));
            throw new \RuntimeException('Database connection is not available. PDO is null.');
        }
        
        $this->assertReadable($sql);
        $this->noteWrite($sql);
        if (str_contains($sql, '_en')) {
            $this->watchLocaleColumns($sql);
        }
        if (self::$watchContent) {
            $this->watchContentColumns($sql);
        }
        $this->ensureConnection();

        try {
            try {
                $stmt = $this->pdo->prepare($sql);
            } catch (\PDOException $e) {
                // Audit 4.2.0 (AP-10.8): abgerissene Verbindung außerhalb einer Transaktion einmal neu aufbauen.
                if (!$this->managedConnection || !self::isConnectionLost($e) || $this->pdo->inTransaction()) {
                    throw $e;
                }
                $this->reconnect('Verbindung getrennt (' . (int) ($e->errorInfo[1] ?? 0) . ')');
                $stmt = $this->pdo->prepare($sql);
            }
            if ($stmt === false) {
                error_log('Database::prepare() - prepare() returned false: ' . $this->summarizeSqlForLog($sql));
                $errorInfo = $this->pdo->errorInfo();
                error_log('PDO Error: ' . $this->formatPdoErrorInfo($errorInfo));
                throw new \RuntimeException('PDO prepare failed: ' . $this->sanitizeDiagnosticText((string)($errorInfo[2] ?? 'Unknown error')));
            }
            return $stmt;
        } catch (\PDOException $e) {
            error_log('Database::prepare() Exception: ' . $this->sanitizeDiagnosticText($e->getMessage()) . ' | SQL: ' . $this->summarizeSqlForLog($sql));
            throw new \RuntimeException('Database prepare error: ' . $this->sanitizeDiagnosticText($e->getMessage()), 0, $e);
        }
    }
    
    /**
     * Execute query (ungeparametrisiert – nur für vertrauenswürdige SQL-Strings!)
     */
    public function query(string $sql): \PDOStatement
    {
        if ($this->pdo === null) {
            throw new \RuntimeException('Database connection is not available. PDO is null.');
        }

        $this->assertReadable($sql);
        $this->noteWrite($sql);
        if (str_contains($sql, '_en')) {
            $this->watchLocaleColumns($sql);
        }
        if (self::$watchContent) {
            $this->watchContentColumns($sql);
        }
        $this->ensureConnection();

        $startedAt = microtime(true);
        try {
            $statement = $this->pdo->query($sql);
        } catch (PDOException $e) {
            if (!$this->managedConnection || !self::isConnectionLost($e) || $this->pdo->inTransaction()) {
                throw $e;
            }
            $this->reconnect('Verbindung getrennt (' . (int) ($e->errorInfo[1] ?? 0) . ')');
            $statement = $this->pdo->query($sql);
        }
        $this->logQueryTelemetry($sql, null, $startedAt);
        // 4.3.6 (CORE-06): auch query() bestimmt affected_rows().
        $this->lastStatement = $statement instanceof \PDOStatement ? $statement : null;

        return $statement;
    }

    /** Erstes Schlüsselwort einer Anweisung in Großbuchstaben, ohne führende Kommentare und Klammern; '' = nicht erkennbar (4.5.0). */
    public static function statementKeyword(string $sql): string
    {
        $offset = strspn($sql, " \t\r\n\f\v(;");
        $first = $sql[$offset] ?? '';
        // `/*!…*/` und `/*M!…*/` führt der Server aus; sie bleiben stehen und gelten damit als nicht erkennbar.
        if (($first === '/' || $first === '#' || $first === '-')
            && preg_match('~\G(?:[\s(;]++|/\*(?!M?!)(?:[^*]++|\*(?!/))*+\*/|(?:\#|--(?=\s|\z))[^\n]*+)++~', $sql, $m, 0, $offset) === 1) {
            $offset += strlen($m[0]);
        }

        return strtoupper(substr($sql, $offset, strspn($sql, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_', $offset)));
    }

    /**
     * Kann die Anweisung Daten, Schema oder Servereinstellungen ändern (4.5.0)? Im Zweifel ja: Als lesend gilt nur, was hier
     * eindeutig als lesend erkannt wird. Sitzungswerte (`SET NAMES`, `SET time_zone`) und Transaktionsgrenzen zählen nicht als
     * Schreiben. Ein `SELECT`, das eine gespeicherte Funktion mit Schreibzugriff aufruft, ist von außen nicht zu erkennen.
     */
    public static function isWriteStatement(string $sql): bool
    {
        // Werte und Bezeichner werden zu „?“, Kommentare zu einem Leerzeichen: Ein Titel „; DELETE“ ist keine zweite Anweisung.
        $code = preg_replace_callback(
            '~\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+"|`[^`]*+`|(/\*(?!M?!)(?:[^*]++|\*(?!/))*+\*/|(?:\#|--(?=\s|\z))[^\n]*+)~s',
            static fn (array $match): string => isset($match[1]) ? ' ' : ' ? ',
            $sql
        );
        if ($code === null || preg_match('~;[\s?]*[^\s;?]|/\*|\bINTO\s+(?:OUTFILE|DUMPFILE)\b~i', $code) === 1) {
            return true;
        }

        return match (self::statementKeyword($sql)) {
            'SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'VALUES', 'TABLE',
            'BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'RELEASE' => false,
            // `START SLAVE` und Ähnliches steuert den Server.
            'START' => preg_match('/^[\s(;]*START\s+TRANSACTION\b/i', $code) !== 1,
            // `INSERT(…)` ist auch eine Textfunktion, `UPDATE (a, b) SET` dagegen eine Anweisung.
            'WITH' => preg_match('/(?<!\bFOR )\b(?:UPDATE|DELETE|INSERT\b(?!\s*\())\b/i', $code) === 1,
            'SET' => preg_match('/^[\s;]*SET\s+STATEMENT\b.*?\bFOR\s+(.+)$/is', $code, $m) === 1
                ? self::isWriteStatement($m[1])
                : preg_match('/\b(?:GLOBAL|PERSIST|PERSIST_ONLY|PASSWORD|ROLE)\b/i', $code) === 1,
            default => true,
        };
    }

    /** Ab jetzt Abfragen von Plugins und Themes auf gesperrten Text prüfen (4.6.1). Nur ContentColumnWatch ruft das auf. */
    public static function watchContent(): void
    {
        self::$watchContent = true;
    }

    private function watchContentColumns(string $sql): void
    {
        try {
            Services\Access\ContentColumnWatch::inspect($sql, $this->prefix);
        } catch (\Throwable) {
        }
    }

    /** Meldet Plugins und Themes, die Spalten wie `title_en` selbst ansprechen (4.5.0). Ein Fehler hier darf keine Abfrage stören. */
    private function watchLocaleColumns(string $sql): void
    {
        try {
            Services\Schema\LocaleColumnWatch::inspect($sql, $this->prefix);
        } catch (\Throwable) {
        }
    }

    /**
     * Leert den Options-Cache, sobald eine Anweisung in die Tabelle `settings` schreibt.
     */
    private function noteWrite(string $sql): void
    {
        $keyword = self::statementKeyword($sql);

        // Release-Prüfung 4.1.0 (PERF, db:3): Schemaänderungen verwerfen den Request-Cache der Existenzprüfungen.
        if (in_array($keyword, ['CREATE', 'ALTER', 'DROP', 'RENAME'], true)) {
            $this->forgetSchemaAfterDdl($sql);

            return;
        }

        if (!in_array($keyword, ['INSERT', 'UPDATE', 'DELETE', 'REPLACE'], true)) {
            return;
        }

        if (preg_match('/`?' . preg_quote($this->prefix, '/') . 'settings`?(?![a-z0-9_])/i', $sql) === 1) {
            if (class_exists(Services\OptionStore::class, false)) {
                Services\OptionStore::getInstance()->flush();
            }
            // Release-Prüfung 4.1.0 (PERF, db:7): Request-Cache von SettingsService::getGroup() ebenso verwerfen.
            if (class_exists(Services\SettingsService::class, false)) {
                Services\SettingsService::flushGroupCache();
            }
        }

        // Audit 4.2.0 (AP-12.1): Rechte je Rolle sind je Anfrage gemerkt (cms_load_role_capabilities()); jede Änderung verwirft sie.
        if (preg_match('/`?' . preg_quote($this->prefix, '/') . 'role_permissions`?(?![a-z0-9_])/i', $sql) === 1
            && function_exists('cms_flush_role_capability_cache')) {
            \cms_flush_role_capability_cache();
        }

        // 4.6.1: Bereichsregeln und der Kategoriebaum dahinter sind ebenso je Anfrage gemerkt.
        if (class_exists(Services\Content\Access\ContentRuleRepository::class, false)
            && preg_match('/`?' . preg_quote($this->prefix, '/') . '(?:role_content_rules|role_content_rule_categories|post_categories)`?(?![a-z0-9_])/i', $sql) === 1) {
            Services\Content\Access\ContentRuleRepository::flush();
        }

        // 4.6.1: Zugriffsregeln, ihre Bedingung in SQL und die Mitgliedschaften dahinter ebenso.
        if (class_exists(Services\Access\ContentAccess::class, false)
            && preg_match('/`?' . preg_quote($this->prefix, '/') . '(?:access_rules|access_rule_conditions|post_categories|content_types|settings|role_content_rules|role_content_rule_categories|posts|pages|content_entries)`?(?![a-z0-9_])/i', $sql) === 1) {
            Services\Access\ContentAccess::flush();
        }
        if (class_exists(Services\Access\AccessRuleRepository::class, false)
            && preg_match('/`?' . preg_quote($this->prefix, '/') . '(?:access_rules|access_rule_conditions|post_categories)`?(?![a-z0-9_])/i', $sql) === 1) {
            Services\Access\AccessRuleRepository::flush();
        }
        if (class_exists(Services\Access\Membership::class, false)
            && preg_match('/`?' . preg_quote($this->prefix, '/') . '(?:user_subscriptions|user_groups|user_group_members|subscription_plans)`?(?![a-z0-9_])/i', $sql) === 1) {
            Services\Access\Membership::flush();
            if (class_exists(Services\Access\ContentAccess::class, false)) {
                Services\Access\ContentAccess::flush();
            }
        }

        // RSS-Feed-Cache (Services\FeedService::serveRssFeed) auch bei Massenänderungen und Taxonomie-Pflege
        // verwerfen, die keine Inhalts-Hooks auslösen; der Aufrufzähler (`views = views + 1`) zählt nicht.
        if (preg_match('/`?' . preg_quote($this->prefix, '/') . '(?:posts|post_categories|post_category_rel|post_tags|post_tag_rel)`?(?![a-z0-9_])/i', $sql) === 1
            && preg_match('/^\s*UPDATE\s+\S+\s+SET\s+views\s*=\s*views\s*\+\s*1\s*(?:,\s*updated_at\s*=\s*updated_at\s*)?WHERE/i', $sql) !== 1) {
            Services\FeedService::invalidatePublicFeedCache();
            // Release-Prüfung 4.1.0 (PERF, db:8): gecachte Kategorie-/Schlagwort-Übersichten der Theme-Sidebar verwerfen.
            Routing\ThemeArchiveRepository::invalidateOverviewCache();
        }
    }

    /**
     * Bind parameters to a prepared statement with correct PDO types.
     * Mit ATTR_EMULATE_PREPARES => false (native Prepared Statements) ist explizites
     * Type-Binding für LIMIT/OFFSET-Parameter erforderlich, damit PARAM_INT korrekt
     * an MySQL/MariaDB übergeben wird (kein String-Quoting durch PHP-Emulation).
     */
    private function bindParams(\PDOStatement $stmt, array $params): void
    {
        foreach (array_values($params) as $i => $value) {
            if (is_int($value)) {
                $stmt->bindValue($i + 1, $value, PDO::PARAM_INT);
            } elseif (is_bool($value)) {
                $stmt->bindValue($i + 1, $value, PDO::PARAM_BOOL);
            } elseif ($value === null) {
                $stmt->bindValue($i + 1, $value, PDO::PARAM_NULL);
            } else {
                $stmt->bindValue($i + 1, (string) $value, PDO::PARAM_STR);
            }
        }
    }

    private function logQueryTelemetry(string $sql, ?array $params, float $startedAt): void
    {
        if (!defined('CMS_DEBUG') || !CMS_DEBUG) {
            return;
        }

        Debug::query($sql, $params, microtime(true) - $startedAt);
    }

    /**
     * Execute query with parameters (prepared statement)
     *
     * 4.3.6 (CORE-06): Die Anweisung gilt danach für affected_rows() (wie insert(), update() und delete()).
     */
    public function execute(string $sql, array $params = []): \PDOStatement
    {
        $startedAt = microtime(true);
        $stmt = $this->prepare($sql);
        $this->bindParams($stmt, $params);
        $stmt->execute();
        $this->lastStatement = $stmt;
        $this->logQueryTelemetry($sql, $params, $startedAt);
        return $stmt;
    }

    /**
     * 4.3.6 (CORE-06): Lesehelfer (get_row(), get_var(), get_results(), get_col()) laufen über execute(), ändern
     * affected_rows() aber nicht: ein SELECT dazwischen überschreibt die Zahl der zuletzt geänderten Zeilen nicht.
     */
    private function executeRead(string $sql, array $params): \PDOStatement
    {
        $previous = $this->lastStatement;
        try {
            return $this->execute($sql, $params);
        } finally {
            $this->lastStatement = $previous;
        }
    }

    /**
     * Validiert einen Tabellen- oder Spaltennamen gegen SQL-Injection.
     *
     * @throws \InvalidArgumentException Bei ungültigem Bezeichner
     */
    private function validateIdentifier(string $name): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException(
                'Ungültiger SQL-Bezeichner: ' . substr($name, 0, 50)
            );
        }
        return '`' . $name . '`';
    }

    /**
     * Insert data (mit Error-Tracking)
     *
     * Ausführungsfehler → false, `last_error` und Eintrag im Fehlerlog; Vorbereitungs-/Bezeichnerfehler → Exception.
     */
    public function insert(string $table, array $data): int|bool
    {
        if ($this->readOnly) {
            return $this->refuseWrite();
        }
        $startedAt = microtime(true);
        $this->last_error = '';
        $sql = '';
        try {
            $table = $this->prefix . $table;
            $keys = array_keys($data);
            $escapedFields = array_map([$this, 'validateIdentifier'], $keys);
            $fields = implode(', ', $escapedFields);
            $placeholders = implode(', ', array_fill(0, count($keys), '?'));

            $sql = "INSERT INTO `{$table}` ({$fields}) VALUES ({$placeholders})";
            $this->lastStatement = $this->prepare($sql);
            $this->bindParams($this->lastStatement, array_values($data));
            $result = $this->lastStatement->execute();

            if (!$result) {
                $error = $this->lastStatement->errorInfo();
                return $this->recordWriteFailure('insert', $table, (string) ($error[2] ?? 'Unknown error'), $sql);
            }

            $this->logQueryTelemetry($sql, array_values($data), $startedAt);

            return (int) $this->pdo->lastInsertId();
        } catch (\PDOException $e) {
            return $this->recordWriteFailure('insert', $table, $e->getMessage(), $sql);
        }
    }

    /**
     * Update data (mit Error-Tracking)
     *
     * Ausführungsfehler → false, `last_error` und Eintrag im Fehlerlog; Vorbereitungs-/Bezeichnerfehler → Exception.
     */
    public function update(string $table, array $data, array $where): bool
    {
        if ($this->readOnly) {
            return $this->refuseWrite();
        }
        $startedAt = microtime(true);
        $this->last_error = '';
        $sql = '';
        try {
            $table = $this->prefix . $table;
            $set = [];
            $values = [];

            foreach ($data as $key => $value) {
                $set[] = $this->validateIdentifier($key) . " = ?";
                $values[] = $value;
            }

            $whereClauses = [];
            foreach ($where as $key => $value) {
                $whereClauses[] = $this->validateIdentifier($key) . " = ?";
                $values[] = $value;
            }

            $sql = "UPDATE `{$table}` SET " . implode(', ', $set) . " WHERE " . implode(' AND ', $whereClauses);
            $this->lastStatement = $this->prepare($sql);
            $this->bindParams($this->lastStatement, $values);
            $result = $this->lastStatement->execute();

            if (!$result) {
                $error = $this->lastStatement->errorInfo();
                return $this->recordWriteFailure('update', $table, (string) ($error[2] ?? 'Unknown error'), $sql);
            }

            $this->logQueryTelemetry($sql, $values, $startedAt);

            return true;
        } catch (\PDOException $e) {
            return $this->recordWriteFailure('update', $table, $e->getMessage(), $sql);
        }
    }

    /** Schreibhelfer in einer Anfrage, die nur lesen darf: false wie bei einem Fehler, ohne Anweisung und ohne Eintrag im Protokoll. */
    private function refuseWrite(): false
    {
        $this->last_error = 'Diese Anfrage darf nur lesen.';
        $this->lastStatement = null;

        return false;
    }

    /** Merkt und protokolliert einen Ausführungsfehler von insert()/update() (ohne Parameterwerte). */
    private function recordWriteFailure(string $operation, string $table, string $message, string $sql): false
    {
        $this->last_error = $message;
        // Doppelte Werte (z. B. E-Mail-Adressen) nicht ins Log übernehmen.
        $logMessage = preg_replace("/(Duplicate entry ').*?(' for key)/s", '$1***$2', $message) ?? $message;
        error_log('Database::' . $operation . '(' . $this->sanitizeDiagnosticText($table, 120) . ') failed: '
            . $this->sanitizeDiagnosticText($logMessage) . ($sql !== '' ? ' | SQL: ' . $this->summarizeSqlForLog($sql) : ''));

        return false;
    }

    /**
     * Delete data
     */
    public function delete(string $table, array $where): bool
    {
        if ($this->readOnly) {
            return $this->refuseWrite();
        }
        $startedAt = microtime(true);
        $table = $this->prefix . $table;
        $whereClauses = [];
        $values = [];

        foreach ($where as $key => $value) {
            $whereClauses[] = $this->validateIdentifier($key) . " = ?";
            $values[] = $value;
        }

        $sql  = "DELETE FROM `{$table}` WHERE " . implode(' AND ', $whereClauses);
        $stmt = $this->prepare($sql);
        $this->bindParams($stmt, $values);
        // 4.3.6 (CORE-06): bis 4.3.5 lieferte affected_rows() nach delete() den Wert des letzten insert()/update().
        $this->lastStatement = $stmt;
        $result = $stmt->execute();
        if ($result) {
            $this->logQueryTelemetry($sql, $values, $startedAt);
        }
        return $result;
    }

    /**
     * WordPress-compatible: Get single row as object
     */
    public function get_row(string $query, array $params = []): ?object
    {
        $stmt = $this->executeRead($query, $params);
        $result = $stmt->fetch(PDO::FETCH_OBJ);
        if (self::$watchContent) {
            Services\Access\ContentColumnWatch::rows($result ? [$result] : []);
        }
        return $result ?: null;
    }

    /**
     * WordPress-compatible: Get single variable (column value)
     */
    public function get_var(string $query, array $params = []): mixed
    {
        $stmt = $this->executeRead($query, $params);
        $result = $stmt->fetchColumn();
        if (self::$watchContent) {
            Services\Access\ContentColumnWatch::rows($result !== false ? [$result] : []);
        }
        return $result !== false ? $result : null;
    }

    /**
     * WordPress-compatible: Get multiple rows as objects
     */
    public function get_results(string $query, array $params = []): array
    {
        $stmt = $this->executeRead($query, $params);
        $rows = $stmt->fetchAll(PDO::FETCH_OBJ);
        if (self::$watchContent) {
            Services\Access\ContentColumnWatch::rows($rows);
        }
        return $rows;
    }

    /**
     * WordPress-compatible: Get column values as array
     */
    public function get_col(string $query, array $params = []): array
    {
        $stmt = $this->executeRead($query, $params);
        $values = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (self::$watchContent) {
            Services\Access\ContentColumnWatch::rows($values);
        }
        return $values;
    }

    /**
     * Zeilenzahl der letzten über execute(), query(), insert(), update() oder delete() (auch die statische Kurzform exec())
     * ausgeführten Anweisung. Läuft ein SELECT über execute() oder query() (`$db->execute('SELECT …')->fetch()`), gilt danach
     * dessen rowCount(). Die Lesehelfer get_row(), get_var(), get_results(), get_col(), fetchAll() und fetchOne() ändern den
     * Wert nicht; Statements aus prepare(), die der Aufrufer selbst ausführt, zählen nicht (dort `rowCount()` des Statements
     * verwenden).
     */
    public function affected_rows(): int
    {
        if ($this->lastStatement) {
            return $this->lastStatement->rowCount();
        }
        return 0;
    }
    
    /**
     * Get last insert ID
     */
    public function insert_id(): int
    {
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Kompatibilitätsalias für bestehende Module.
     */
    public function lastInsertId(): int
    {
        return (int) $this->pdo->lastInsertId();
    }
    
    /**
     * Get table prefix
     *
     * @deprecated Use getPrefix() instead
     * Accepts an optional table name: prefix('users') returns 'cms_users'.
     */
    public function prefix(string $table = ''): string
    {
        return $table !== '' ? $this->prefix . $table : $this->prefix;
    }

    /**
     * Get PDO instance
     */
    public function getPdo(): PDO
    {
        $this->ensureConnection();

        return $this->pdo;
    }
    
    /**
     * Get connection (alias for getPdo for compatibility)
     */
    public function getConnection(): PDO
    {
        $this->ensureConnection();

        return $this->pdo;
    }
    
    /**
     * Get table prefix
     */
    public function getPrefix(): string
    {
        return $this->prefix;
    }

    /**
     * Prüft sicher, ob eine Tabelle in der aktuellen Datenbank existiert.
     *
     * Wichtig: MySQL/MariaDB akzeptiert native Prepared Statements nicht zuverlässig
     * für `SHOW TABLES/COLUMNS ... LIKE ?`. Deshalb laufen Schema-Kompatibilitätschecks
     * über `information_schema`.
     */
    public function tableExists(string $table): bool
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return false;
        }

        // Release-Prüfung 4.1.0 (PERF, db:3): je Request nur einmal information_schema fragen (nur Treffer gemerkt).
        $cacheKey = 't:' . $table;
        if (isset($this->schemaExistsCache[$cacheKey])) {
            return true;
        }
        // Audit 4.3.6 (PERF-08): Stand aus früheren Requests.
        $known = $this->persistentSchemaLookup($cacheKey);
        if ($known !== null) {
            if ($known) {
                $this->schemaExistsCache[$cacheKey] = true;
            }
            return $known;
        }

        $queriedAt = microtime(true);
        $exists = (int)($this->get_var(
            'SELECT COUNT(*)
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?',
            [$table]
        ) ?? 0) > 0;
        if ($exists) {
            $this->schemaExistsCache[$cacheKey] = true;
        }
        $this->persistentSchemaRemember($cacheKey, $exists, $queriedAt);

        return $exists;
    }

    /**
     * Prüft sicher, ob eine Spalte in der aktuellen Datenbank existiert.
     */
    public function columnExists(string $table, string $column): bool
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            return false;
        }

        // Release-Prüfung 4.1.0 (PERF, db:3): Request-Cache wie bei tableExists().
        $cacheKey = 'c:' . $table . '.' . strtolower($column);
        if (isset($this->schemaExistsCache[$cacheKey])) {
            return true;
        }
        $known = $this->persistentSchemaLookup($cacheKey);
        if ($known !== null) {
            if ($known) {
                $this->schemaExistsCache[$cacheKey] = true;
            }
            return $known;
        }

        $queriedAt = microtime(true);
        $exists = (int)($this->get_var(
            'SELECT COUNT(*)
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND COLUMN_NAME = ?',
            [$table, $column]
        ) ?? 0) > 0;
        if ($exists) {
            $this->schemaExistsCache[$cacheKey] = true;
        }
        $this->persistentSchemaRemember($cacheKey, $exists, $queriedAt);

        return $exists;
    }

    /**
     * Audit 4.3.6 (PERF-08): Datei des requestübergreifenden Existenz-Caches ('' ohne ABSPATH). Der Pfad hängt nicht von der
     * Laufzeitumgebung ab: Die Konsole bereinigt dieselbe Datei, die Web-Requests lesen.
     * Der Name beginnt mit db_runtime_, damit SchemaManager::clearFlag() ihn bei einer Reparatur mit entfernt.
     */
    private function persistentSchemaCacheFile(): string
    {
        if (!defined('ABSPATH')) {
            return '';
        }
        $database = defined('DB_NAME') ? (string) DB_NAME : '';
        $host = defined('DB_HOST') ? (string) DB_HOST : '';
        $version = class_exists(SchemaManager::class) ? SchemaManager::SCHEMA_VERSION : '';

        return ABSPATH . 'cache/db_runtime_exists_' . preg_replace('/[^a-z0-9_]/i', '', $this->prefix)
            . substr(hash('sha256', $host . '|' . $database . '|' . $version), 0, 16) . '.flag';
    }

    /**
     * Audit 4.3.6 (PERF-08): Nachschlagen und Merken nur im Web-Request. Konsole und Cron lesen den Stand immer direkt aus der
     * Datenbank (bereinigen die Datei aber, siehe forgetPersistentSchemaCache()).
     */
    protected function persistentSchemaCacheEnabled(): bool
    {
        return PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg';
    }

    /**
     * Audit 4.3.6 (PERF-08): Schemaänderung über diese Klasse oder direkt über die Verbindung (Db\SchemaTrackingPdo):
     * Request-Cache leeren, im requestübergreifenden Cache die Einträge der Tabelle und alle Fehlanzeigen verwerfen.
     */
    private function forgetSchemaAfterDdl(string $sql): void
    {
        $this->schemaExistsCache = [];
        $this->forgetPersistentSchemaCache(self::ddlTables($sql));
    }

    private function persistentSchemaLookup(string $key): ?bool
    {
        if (!$this->persistentSchemaCacheEnabled()) {
            return null;
        }
        if ($this->persistentSchemaCache === null) {
            $this->persistentSchemaCache = [];
            $this->persistentSchemaFileLoaded = false;
            $file = $this->persistentSchemaCacheFile();
            if ($file !== '' && is_file($file)) {
                $this->persistentSchemaFileLoaded = true;
                $decoded = json_decode((string) @file_get_contents($file), true);
                $this->persistentSchemaCache = is_array($decoded) ? $decoded : [];
            }
        }
        $entry = $this->persistentSchemaCache[$key] ?? null;
        if (!is_array($entry) || count($entry) !== 2) {
            return null;
        }
        $exists = (bool) $entry[0];
        $ttl = $exists ? self::SCHEMA_CACHE_HIT_TTL : self::SCHEMA_CACHE_MISS_TTL;

        return ((int) $entry[1]) + $ttl >= time() ? $exists : null;
    }

    /**
     * @param float $queriedAt Beginn der information_schema-Abfrage (microtime(true))
     */
    private function persistentSchemaRemember(string $key, bool $exists, float $queriedAt): void
    {
        if ($this->readOnly || !$this->persistentSchemaCacheEnabled()) {
            return;
        }
        $file = $this->persistentSchemaCacheFile();
        if ($file === '') {
            return;
        }
        if ($exists) {
            // Fehlanzeigen nur in die Datei, nicht in den Stand dieses Requests (er könnte die Tabelle gleich anlegen).
            $this->persistentSchemaCache ??= [];
            $this->persistentSchemaCache[$key] = [true, time()];
        }
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }
        clearstatcache(true, $file);
        $present = is_file($file);
        if (!$present && $this->persistentSchemaFileLoaded) {
            // Seit dem Lesen gelöscht (Reparatur, Neuinstallation, Wiederherstellung): dieses Ergebnis nicht zurückschreiben.
            return;
        }
        // Einträge anderer Requests übernehmen, die seit dem Lesen dazugekommen sind.
        $current = $present ? json_decode((string) @file_get_contents($file), true) : [];
        $merged = (is_array($current) ? $current : []);
        // Seit Beginn der Abfrage bereinigt (DDL oder flushSchemaCache() in einem anderen Prozess): Ergebnis womöglich veraltet.
        if ((float) ($merged['_flushed'] ?? 0) >= $queriedAt) {
            return;
        }
        $merged[$key] = [$exists, time()];
        if (@file_put_contents($file, (string) json_encode($merged), LOCK_EX) !== false) {
            $this->persistentSchemaFileLoaded = true;
        }
    }

    /**
     * Verwirft den requestübergreifenden Existenz-Cache: ohne Angaben ganz, sonst die Einträge der genannten Tabellen und alle
     * Fehlanzeigen. Läuft auch auf der Konsole (DDL aus Cron, `backup:restore`, `schema:update`), damit Web-Requests danach den
     * neuen Stand sehen. Hält den Zeitpunkt in `_flushed` fest (siehe persistentSchemaRemember()).
     *
     * @param list<string> $tables
     */
    private function forgetPersistentSchemaCache(array $tables = []): void
    {
        if ($this->readOnly) {
            return;
        }
        $this->persistentSchemaCache = null;
        $file = $this->persistentSchemaCacheFile();
        if ($file === '') {
            return;
        }
        clearstatcache(true, $file);
        $marker = ['_flushed' => microtime(true)];
        if (!is_file($file)) {
            // Ohne Datei nichts zu verwerfen. Den Zeitpunkt trotzdem festhalten, damit ein laufender Request keine vor dieser
            // Änderung gelesene Fehlanzeige anlegt; neu anlegen nur, wenn die Datei danach dem Web-Benutzer gehört.
            if ($this->mayCreatePersistentSchemaFile(dirname($file))) {
                @file_put_contents($file, (string) json_encode($marker), LOCK_EX);
            }
            return;
        }
        $current = $tables === [] ? [] : json_decode((string) @file_get_contents($file), true);
        $kept = [];
        foreach (is_array($current) ? $current : [] as $key => $entry) {
            if (!is_array($entry) || empty($entry[0])) {
                continue;
            }
            $name = (string) preg_replace('/^[tc]:([^.]*).*$/', '$1', (string) $key);
            if (in_array(strtolower($name), $tables, true)) {
                continue;
            }
            $kept[$key] = $entry;
        }
        // Bestehende Datei überschreiben (Eigentümer bleibt erhalten, auch wenn die Konsole unter einem anderen Benutzer läuft).
        if (@file_put_contents($file, (string) json_encode($marker + $kept), LOCK_EX) === false) {
            @unlink($file);
        }
    }

    /**
     * Neue Cache-Datei nur im Web-Request oder auf der Konsole unter dem Eigentümer von cache/ anlegen (sonst gehörte sie z. B.
     * root, und der Webserver könnte sie nicht mehr fortschreiben).
     */
    private function mayCreatePersistentSchemaFile(string $dir): bool
    {
        if (!is_dir($dir)) {
            return false;
        }
        if ($this->persistentSchemaCacheEnabled()) {
            return true;
        }
        if (!function_exists('posix_geteuid')) {
            return false;
        }
        $owner = @fileowner($dir);

        return $owner !== false && $owner === posix_geteuid();
    }

    /**
     * Tabellen einer DDL-Anweisung (CREATE/ALTER/DROP/RENAME TABLE …); leer, wenn nicht eindeutig (dann wird alles verworfen).
     *
     * @return list<string>
     */
    private static function ddlTables(string $sql): array
    {
        $tables = [];
        if (preg_match('/^\s*(?:CREATE\s+(?:TEMPORARY\s+)?TABLE(?:\s+IF\s+NOT\s+EXISTS)?|ALTER\s+TABLE|DROP\s+(?:TEMPORARY\s+)?TABLE(?:\s+IF\s+EXISTS)?|RENAME\s+TABLE)\s+(.+)$/is', $sql, $m) !== 1) {
            return [];
        }
        $list = preg_split('/[\s(]/', trim($m[1]), 2)[0] ?? '';
        if (preg_match('/^RENAME/i', ltrim($sql)) === 1 || preg_match('/^DROP/i', ltrim($sql)) === 1) {
            preg_match_all('/`?([A-Za-z0-9_]+)`?\s*(?:,|\bTO\b|$)/i', $m[1], $all);
            $tables = $all[1] ?? [];
        } else {
            $tables = [trim($list, '`')];
        }
        $tables = array_values(array_filter(array_map('strtolower', $tables), static fn (string $t): bool => preg_match('/^[a-z0-9_]+$/', $t) === 1));

        return $tables;
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, db:3): verwirft den Request-Cache der Existenzprüfungen, z. B. nach
     * Schemaänderungen über eine eigene PDO-Verbindung, die weder noteWrite() noch Db\SchemaTrackingPdo sieht.
     * Audit 4.3.6 (PERF-08): verwirft auch den requestübergreifenden Cache in cache/ – im Web-Request wie auf der Konsole.
     */
    public function flushSchemaCache(): void
    {
        $this->schemaExistsCache = [];
        $this->forgetPersistentSchemaCache();
    }

    /**
     * Führt eine idempotente Schema-Prüfung (CREATE TABLE IF NOT EXISTS, fehlende
     * Spalten) nur einmal je Codestand aus statt bei jedem Request.
     *
     * Die Flag-Datei unter cache/ enthält einen Hash der Quelldatei; ändert ein
     * Update die Tabellendefinition, läuft die Prüfung einmal erneut. Wirft der
     * Callback eine Exception oder liefert er `false`, wird kein Flag geschrieben
     * und die Prüfung beim nächsten Request wiederholt.
     *
     * `$variant` ergänzt den Codestand um einen weiteren Stand (z. B. Schlüsselring);
     * Flags früherer Varianten werden wie alte Codestände aufgeräumt.
     */
    public function runSchemaOnce(string $key, string $sourceFile, callable $callback, string $variant = ''): void
    {
        if ($this->readOnly) {
            return;
        }
        $key = preg_replace('/[^a-z0-9_]/', '', strtolower($key)) ?? '';
        if ($key === '' || !defined('ABSPATH')) {
            $callback();
            return;
        }

        $hash = is_file($sourceFile) ? @hash_file('crc32b', $sourceFile) : false;
        $revision = is_string($hash) && $hash !== '' ? $hash : 'unknown';
        $variant = preg_replace('/[^a-z0-9]/', '', strtolower($variant)) ?? '';
        if ($variant !== '') {
            $revision .= '_' . $variant;
        }
        $cacheDir = ABSPATH . 'cache';
        $flagFile = $cacheDir . '/db_runtime_' . $key . '_' . $this->prefix . $revision . '.flag';

        if (is_file($flagFile)) {
            return;
        }

        if ($callback() === false) {
            return;
        }

        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) {
            return;
        }

        foreach (glob($cacheDir . '/db_runtime_' . $key . '_' . $this->prefix . '*.flag') ?: [] as $staleFlag) {
            if ($staleFlag !== $flagFile) {
                @unlink($staleFlag);
            }
        }

        @file_put_contents($flagFile, date('Y-m-d H:i:s'), LOCK_EX);
    }

    /**
     * Vergisst den Lauf von `runSchemaOnce($key, …)` für diese Installation (alle Codestände und Varianten): der nächste
     * Aufruf führt den Callback wieder aus. Genutzt nach einer Wiederherstellung (4.3.4, NEW-07-2): die eingespielten Daten
     * können Geheimnisse mit einem früheren Schlüssel enthalten, obwohl das Flag des aktuellen Schlüsselrings noch steht.
     */
    public function forgetSchemaOnce(string $key): void
    {
        if ($this->readOnly) {
            return;
        }
        $key = preg_replace('/[^a-z0-9_]/', '', strtolower($key)) ?? '';
        if ($key === '' || !defined('ABSPATH')) {
            return;
        }
        foreach (glob(ABSPATH . 'cache/db_runtime_' . $key . '_' . $this->prefix . '*.flag') ?: [] as $flag) {
            @unlink($flag);
        }
    }

    private function sanitizeDiagnosticText(string $value, int $maxLength = 500): string
    {
        $value = $this->maskInlineSecrets($value);
        $value = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '');

        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength, 'UTF-8') : substr($value, 0, $maxLength);
    }

    private function summarizeSqlForLog(string $sql): string
    {
        $sql = preg_replace('/\s+/', ' ', $sql) ?? $sql;

        return $this->sanitizeDiagnosticText($sql, 800);
    }

    /** @param array<int|string,mixed> $errorInfo */
    private function formatPdoErrorInfo(array $errorInfo): string
    {
        $safe = [];
        foreach ($errorInfo as $key => $value) {
            $safe[$key] = is_string($value) ? $this->sanitizeDiagnosticText($value, 240) : $value;
        }

        $json = json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : '[unserializable pdo error]';
    }

    private function maskInlineSecrets(string $value): string
    {
        $value = preg_replace('/([?&](?:token|csrf_token|nonce|key|secret|password|pass|db_pass)=)[^&\s]+/i', '$1***', $value) ?? $value;
        $value = preg_replace('/\b(Bearer\s+)[A-Za-z0-9._~+\/-]+=*/i', '$1***', $value) ?? $value;
        $value = preg_replace('/(password|passwd|secret|token|credential|api[_-]?key)(\s*[=:]\s*)\S+/i', '$1$2***', $value) ?? $value;

        return $value;
    }

    /**
     * Fetch all rows as an associative array
     */
    public static function fetchAll(string $query, array $params = []): array
    {
        $db = self::instance();
        $stmt = $db->executeRead($query, $params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (self::$watchContent) {
            Services\Access\ContentColumnWatch::rows($rows);
        }
        return $rows;
    }

    /**
     * Fetch single row as an associative array
     */
    public static function fetchOne(string $query, array $params = []): ?array
    {
        $db = self::instance();
        $stmt = $db->executeRead($query, $params);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        if (self::$watchContent) {
            Services\Access\ContentColumnWatch::rows($result ? [$result] : []);
        }
        return $result ?: null;
    }

    /**
     * Execute a query with parameters (Static wrapper)
     */
    public static function exec(string $query, array $params = []): bool
    {
        $db = self::instance();
        if (empty($params)) {
            return (bool) $db->query($query);
        }
        $stmt = $db->execute($query, $params);
        return $stmt->rowCount() >= 0;
    }

    /**
     * 4.3.6 (INJECT-04): Init-Befehl jeder Verbindung. Setzt den Zeichensatz und nimmt `NO_BACKSLASH_ESCAPES` aus dem sql_mode
     * der Sitzung: `cms_escape_like()`, `PDO::quote()` und die Dumps der Sicherung maskieren mit Backslash. Steht der Modus
     * in der Serverkonfiguration, wirkten Suchbegriffe mit `%` oder `_` unter MySQL sonst als Platzhalter. Strikte Modi
     * bleiben unverändert.
     */
    public static function sessionInitCommand(string $charset): string
    {
        $charset = preg_replace('/[^A-Za-z0-9_]/', '', $charset) ?: 'utf8mb4';

        return 'SET NAMES ' . $charset . ", @@SESSION.sql_mode = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', @@SESSION.sql_mode, ','), ',NO_BACKSLASH_ESCAPES,', ','))";
    }

    /**
     * 4.3.6 (INJECT-04): Maskiert `%`, `_` und das Escape-Zeichen für `LIKE ? ESCAPE '!'`. Das Ausrufezeichen wirkt unabhängig
     * vom sql_mode (auch unter NO_BACKSLASH_ESCAPES) gleich.
     */
    public static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * 4.3.6 (INJECT-02): LIKE-Muster für alle Tabellen mit dem Präfix, für `LIKE ? ESCAPE '!'`. Ohne Maskierung ist `_` im
     * Präfix ein Platzhalter: `cms_%` traf auch `cms2_posts` oder `cmsold_users` einer anderen Installation.
     */
    public static function prefixLikePattern(string $prefix): string
    {
        return self::escapeLike($prefix) . '%';
    }

    /**
     * 4.3.6 (INJECT-01/02): Gehört die Tabelle zur Installation mit diesem Präfix? Groß-/Kleinschreibung zählt nicht
     * (lower_case_table_names = 1 speichert `CMS_users` als `cms_users`). Ohne Präfix gehört jede Tabelle dazu.
     */
    public static function hasTablePrefix(string $table, string $prefix): bool
    {
        return $table !== '' && ($prefix === '' || strncasecmp($table, $prefix, strlen($prefix)) === 0);
    }

    /**
     * 4.3.6 (INJECT-01/02/03): Tabellen dieser Installation (Präfix DB_PREFIX), sortiert. Ohne `$baseTablesOnly` auch Views.
     *
     * @return list<string>
     */
    public function prefixedTableNames(bool $baseTablesOnly = true): array
    {
        $names = $this->get_col(
            "SELECT TABLE_NAME AS table_name
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME LIKE ? ESCAPE '!'" . ($baseTablesOnly ? "
               AND TABLE_TYPE = 'BASE TABLE'" : '') . '
             ORDER BY TABLE_NAME ASC',
            [self::prefixLikePattern($this->prefix)]
        );

        return array_values(array_filter(
            array_map('strval', $names),
            fn (string $name): bool => self::hasTablePrefix($name, $this->prefix)
        ));
    }

    /**
     * Treiberspezifische MySQL-Attribute: `Pdo\Mysql::<NAME>` (ab PHP 8.4), sonst die bis PHP 8.4 gültige
     * Konstante `PDO::MYSQL_<NAME>` – ohne Deprecation-Meldung unter PHP 8.5.
     */
    public static function mysqlAttribute(string $name): int
    {
        $modern = 'Pdo\\Mysql::' . $name;

        return (int) (defined($modern) ? constant($modern) : constant('PDO::MYSQL_' . $name));
    }
}
