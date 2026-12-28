<?php
/**
 * Router des eingebauten PHP-Servers für die Suite `core-performance` (Audit 4.2.0, AP-12.1).
 *
 * Läuft je Anfrage vor `index.php` der Testinstallation (`CMS_PERF_SITE`) und ersetzt die Datenbank-Instanz des Cores durch eine
 * zählende Unterklasse von `CMS\Database` (gleiche Verbindung und Schema-Prüfung wie der echte Konstruktor). Am Ende der Anfrage
 * schreibt er nach `CMS_PERF_STATS/<X-Perf-Id>.json`:
 *  - `questions`: Anweisungen laut Server (Sitzungszähler `Questions`), zählt auch Anweisungen über `getPdo()->exec()`;
 *  - `ddl`: Schema-Arbeit laut Server (`Com_create_table`, `Com_alter_table`, `Com_drop_table`, `Com_show_fields`, `Com_show_keys`);
 *  - `log`: alle über `prepare()`/`query()` gesendeten SQL-Texte (für Muster, N+1 und DDL);
 *  - `status`: HTTP-Status.
 *
 * `/__perf/schema-exists` beantwortet der Router selbst: Database::tableExists()/columnExists() im Web-Request (Audit 4.3.6 PERF-08).
 *
 * Testumgebung mit PHP unter der Mindestversion des Releases: Die Versionsschranke wird für diesen Server auf die laufende
 * Version gesetzt (die Suite misst Abfragen, nicht die Plattform).
 */

declare(strict_types=1);

$site = rtrim((string) getenv('CMS_PERF_SITE'), '/');
$stats = rtrim((string) getenv('CMS_PERF_STATS'), '/');
if ($site === '' || $stats === '') {
    http_response_code(500);
    echo 'CMS_PERF_SITE/CMS_PERF_STATS fehlen';

    return true;
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = realpath($site . $path);
if ($file !== false && is_file($file) && !str_ends_with($file, '.php')) {
    return false;
}

define('ABSPATH', $site . '/');
if (version_compare(PHP_VERSION, '8.4.1', '<')) {
    define('CMS_MIN_PHP_VERSION', PHP_VERSION);
}
chdir($site);
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $site . '/index.php';

require_once $site . '/config.php';
spl_autoload_register(static function (string $class) use ($site): void {
    if (str_starts_with($class, 'CMS\\')) {
        $file = $site . '/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

final class PerfCountingDatabase extends \CMS\Database
{
    /** @var list<string> */
    public static array $log = [];

    public function __construct()
    {
        (new \ReflectionMethod(\CMS\Database::class, 'connect'))->invoke($this);
        try {
            (new \CMS\SchemaManager($this))->createTables();
        } catch (\Exception) {
        }
    }

    public function prepare(string $sql): \PDOStatement|false
    {
        self::$log[] = $sql;

        return parent::prepare($sql);
    }

    public function query(string $sql): \PDOStatement
    {
        self::$log[] = $sql;

        return parent::query($sql);
    }
}

$perfId = preg_replace('/[^a-z0-9_-]/i', '', (string) ($_SERVER['HTTP_X_PERF_ID'] ?? '')) ?? '';
$database = new PerfCountingDatabase();
(new \ReflectionProperty(\CMS\Database::class, 'instance'))->setValue(null, $database);

if ($perfId !== '') {
    $write = static function () use ($database, $stats, $perfId): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $status = [];
        foreach ($database->getPdo()->query("SHOW SESSION STATUS WHERE Variable_name IN ('Questions', 'Com_create_table', 'Com_alter_table', 'Com_show_fields', 'Com_show_keys', 'Com_drop_table')")->fetchAll(\PDO::FETCH_NUM) as [$name, $value]) {
            $status[strtolower((string) $name)] = (int) $value;
        }
        file_put_contents($stats . '/' . $perfId . '.json', json_encode([
            // Ohne die Zählabfrage selbst.
            'questions' => max(0, ($status['questions'] ?? 0) - 1),
            // Schema-Arbeit laut Server, auch über getPdo()->exec() (CREATE/ALTER/DROP TABLE, SHOW COLUMNS/INDEX).
            'ddl' => ($status['com_create_table'] ?? 0) + ($status['com_alter_table'] ?? 0) + ($status['com_drop_table'] ?? 0)
                + ($status['com_show_fields'] ?? 0) + ($status['com_show_keys'] ?? 0),
            'log' => PerfCountingDatabase::$log,
            'status' => http_response_code(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    };
    // Nach allen Shutdown-Funktionen des CMS zählen (verschachtelt registriert läuft zuletzt).
    register_shutdown_function(static function () use ($write): void {
        register_shutdown_function($write);
    });
}

// Audit 4.3.6 (PERF-08): Existenzprüfung im Web-Request (requestübergreifender Cache aktiv) für den Test „Existenz-Cache: DDL und
// flushSchemaCache() auf der Konsole …“. `?t[]=<tabelle>&c[]=<tabelle>.<spalte>`, Antwort als JSON.
if ($path === '/__perf/schema-exists') {
    $result = [];
    foreach ((array) ($_GET['t'] ?? []) as $table) {
        $result['t:' . $table] = $database->tableExists((string) $table);
    }
    foreach ((array) ($_GET['c'] ?? []) as $column) {
        [$table, $name] = explode('.', (string) $column, 2) + [1 => ''];
        $result['c:' . $column] = $database->columnExists($table, $name);
    }
    header('Content-Type: application/json');
    echo json_encode($result);

    return true;
}

require $site . '/index.php';
