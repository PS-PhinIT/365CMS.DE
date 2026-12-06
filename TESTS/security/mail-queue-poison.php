<?php
/**
 * Audit 4.2.0 (AP-20, Punkt 20.1): Ein Mail-Job, dessen Versand den Worker hart abbricht, wird nicht endlos wieder
 * freigegeben. Hängende Jobs mit aufgebrauchten Versuchen gelten beim Freigeben als endgültig fehlgeschlagen; Jobs mit
 * verbleibenden Versuchen und frische Sperren bleiben wie bisher. Läuft gegen SQLite im Speicher, ohne MariaDB.
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('AP-20 / 20.1: Mail-Queue gibt abgebrochene Jobs ohne verbleibende Versuche nicht erneut frei', static function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        T::info('pdo_sqlite fehlt: Prüfung übersprungen');

        return;
    }
    $db = new class () extends \CMS\Database {
        public PDO $sqlite;

        public function __construct()
        {
            $this->sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->sqlite->exec("CREATE TABLE cms_mail_queue (id INTEGER PRIMARY KEY, status TEXT, attempts INTEGER, max_attempts INTEGER,
                locked_at TEXT, available_at TEXT, error_category TEXT, last_error TEXT)");
        }

        public function execute(string $sql, array $params = []): \PDOStatement
        {
            // MariaDB-Ausdrücke für SQLite übersetzen
            $sql = str_replace('NOW()', "datetime('now', 'localtime')", $sql);
            $stmt = $this->sqlite->prepare($sql);
            $stmt->execute(array_values($params));

            return $stmt;
        }
    };
    $old = date('Y-m-d H:i:s', time() - 3600);
    $fresh = date('Y-m-d H:i:s', time() - 30);
    $jobs = [
        1 => ['processing', 5, 5, $old],   // hängt, Versuche aufgebraucht → failed
        2 => ['processing', 7, 5, $old],   // hängt, darüber hinaus → failed
        3 => ['processing', 2, 5, $old],   // hängt, Versuche übrig → pending
        4 => ['processing', 5, 5, $fresh], // läuft gerade → bleibt
        5 => ['pending', 5, 5, null],      // nicht gesperrt → bleibt
    ];
    foreach ($jobs as $id => [$status, $attempts, $max, $locked]) {
        $db->execute('INSERT INTO cms_mail_queue (id, status, attempts, max_attempts, locked_at) VALUES (?, ?, ?, ?, ?)', [$id, $status, $attempts, $max, $locked]);
    }

    $queue = (new ReflectionClass(\CMS\Services\MailQueueService::class))->newInstanceWithoutConstructor();
    \Closure::bind(function () use ($db): void {
        $this->db = $db;
        $this->prefix = 'cms_';
        $this->logger = \CMS\Logger::instance()->withChannel('mail-queue');
    }, $queue, \CMS\Services\MailQueueService::class)();

    $count = $queue->releaseStaleProcessingJobs(900);
    $state = [];
    foreach ($db->sqlite->query('SELECT id, status, error_category FROM cms_mail_queue ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $state[(int) $row['id']] = $row['status'] . ($row['error_category'] !== null ? '/' . $row['error_category'] : '');
    }

    T::same('failed/stale_lock', $state[1] ?? null, 'Versuche aufgebraucht: endgültig fehlgeschlagen');
    T::same('failed/stale_lock', $state[2] ?? null, 'mehr Versuche als erlaubt: endgültig fehlgeschlagen');
    T::same('pending/stale_lock', $state[3] ?? null, 'Versuche übrig: wieder freigegeben');
    T::same('processing', $state[4] ?? null, 'frische Sperre bleibt');
    T::same('pending', $state[5] ?? null, 'nicht gesperrte Jobs bleiben');
    T::same(3, $count, 'Rückgabe zählt freigegebene und beendete Jobs');
});
