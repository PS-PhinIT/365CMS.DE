<?php
/**
 * Audit 4.2.0 (AP-12, Punkt 12.7): Ist der Mail-Server nicht erreichbar, bricht ein Queue-Lauf den Batch nach dem
 * ersten Netzwerkfehler ab, statt jeden weiteren Job bis zum SMTP-Timeout zu versuchen. Die übrigen Jobs bleiben fällig
 * und ohne gezählten Versuch. Andere Fehlerarten (Empfänger abgelehnt) laufen weiter durch den Batch.
 * Läuft gegen SQLite im Speicher, ohne MariaDB und ohne Mail-Server. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('AP-12 / 12.7: Mail-Queue bricht den Batch ab, wenn der Mail-Server nicht erreichbar ist', static function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        T::info('pdo_sqlite fehlt: Prüfung übersprungen');

        return;
    }

    $db = new class () extends \CMS\Database {
        public PDO $sqlite;

        public function __construct()
        {
            $this->sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->sqlite->exec("CREATE TABLE cms_mail_queue (id INTEGER PRIMARY KEY, recipient TEXT, subject TEXT, body TEXT, headers TEXT,
                content_type TEXT, source TEXT, status TEXT, attempts INTEGER, max_attempts INTEGER, available_at TEXT, sent_at TEXT,
                locked_at TEXT, last_attempt_at TEXT, attachment_path TEXT, attachment_name TEXT, attachment_mime TEXT,
                error_category TEXT, last_error TEXT, created_at TEXT)");
        }

        public function execute(string $sql, array $params = []): \PDOStatement
        {
            $sql = str_replace('NOW()', "datetime('now', 'localtime')", $sql);
            $stmt = $this->sqlite->prepare($sql);
            $stmt->execute(array_values($params));

            return $stmt;
        }

        public function get_results(string $query, array $params = []): array
        {
            return $this->execute($query, $params)->fetchAll(PDO::FETCH_OBJ);
        }
    };

    // Einstellungen im Speicher (Queue an, Batch 10, keine Ratenbremse).
    $settings = new class () extends \CMS\Services\SettingsService {
        /** @var array<string, mixed> */
        public array $values = ['mail.queue_cron_token' => 'x', 'mail.queue_batch_size' => 10, 'mail.queue_rate_limit_per_minute' => 600];

        public function __construct()
        {
        }

        public function get(string $group, string $key, mixed $default = null): mixed
        {
            return $this->values[$group . '.' . $key] ?? $default;
        }

        public function set(string $group, string $key, mixed $value, bool $encrypted = false, int $autoload = 0): bool
        {
            $this->values[$group . '.' . $key] = $value;

            return true;
        }
    };

    // Mail-Transport-Attrappe: Ergebnis je Empfänger, Aufrufe werden gezählt.
    $mailer = new class () extends \CMS\Services\MailService {
        /** @var array<string, array<string, mixed>> */
        public array $results = [];
        /** @var list<string> */
        public array $calls = [];

        public function __construct()
        {
        }

        public function sendPlainDetailed(string $to, string $subject, string $plainBody, array $headers = []): array
        {
            $this->calls[] = $to;

            return $this->results[$to] ?? ['success' => true];
        }
    };

    $mailRef = new ReflectionProperty(\CMS\Services\MailService::class, 'instance');
    $previousMailer = $mailRef->getValue();
    $mailRef->setValue(null, $mailer);

    $queue = (new ReflectionClass(\CMS\Services\MailQueueService::class))->newInstanceWithoutConstructor();
    \Closure::bind(function () use ($db, $settings): void {
        $this->db = $db;
        $this->settings = $settings;
        $this->prefix = 'cms_';
        $this->logger = \CMS\Logger::instance()->withChannel('mail.queue');
    }, $queue, \CMS\Services\MailQueueService::class)();

    $fill = static function (int $count) use ($db): void {
        $db->sqlite->exec('DELETE FROM cms_mail_queue');
        $due = date('Y-m-d H:i:s', time() - 60);
        for ($i = 1; $i <= $count; $i++) {
            $db->execute(
                "INSERT INTO cms_mail_queue (id, recipient, subject, body, content_type, source, status, attempts, max_attempts, available_at, created_at)
                 VALUES (?, ?, 'Betreff', 'Text', 'plain', 'system', 'pending', 0, 5, ?, ?)",
                [$i, 'empf' . $i . '@example.test', $due, $due]
            );
        }
    };
    $state = static function () use ($db): array {
        $rows = [];
        foreach ($db->sqlite->query('SELECT id, status, attempts, error_category FROM cms_mail_queue ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[(int) $row['id']] = $row['status'] . '/' . $row['attempts'] . ($row['error_category'] !== null ? '/' . $row['error_category'] : '');
        }

        return $rows;
    };
    $network = ['success' => false, 'error' => 'Der Mail-Transport ist derzeit nicht erreichbar.', 'retryable' => true, 'error_category' => 'network', 'recommended_delay' => 300];

    try {
        // 1. Server antwortet nicht: ein Versuch, dann Abbruch; die übrigen vier Jobs bleiben unberührt fällig.
        $fill(5);
        foreach (range(1, 5) as $i) {
            $mailer->results['empf' . $i . '@example.test'] = $network;
        }
        $summary = $queue->processDueJobs(null, 'cron');
        $rows = $state();
        T::same(1, count($mailer->calls), 'nur ein Zustellversuch bei nicht erreichbarem Server');
        T::same('pending/1/network', $rows[1] ?? null, 'versuchter Job erneut geplant');
        T::same(['pending/0', 'pending/0', 'pending/0', 'pending/0'], [$rows[2] ?? null, $rows[3] ?? null, $rows[4] ?? null, $rows[5] ?? null], 'übrige Jobs ohne gezählten Versuch');
        T::check(!empty($summary['transport_unavailable']), 'Lauf meldet transport_unavailable');
        T::same(1, (int) ($summary['retried'] ?? 0), 'Zusammenfassung: ein Job erneut geplant');

        // 2. Letzter Versuch scheitert mit Netzwerkfehler: endgültig fehlgeschlagen, trotzdem Abbruch.
        $fill(3);
        $db->sqlite->exec('UPDATE cms_mail_queue SET attempts = 4 WHERE id = 1');
        $mailer->calls = [];
        $queue->processDueJobs(null, 'cron');
        $rows = $state();
        T::same('failed/5/network', $rows[1] ?? null, 'letzter Versuch: endgültig fehlgeschlagen');
        T::same(1, count($mailer->calls), 'auch dann kein weiterer Job im selben Lauf');

        // 3. Empfänger abgelehnt (dauerhaft, nicht netzbedingt): der Batch läuft weiter.
        $fill(3);
        $mailer->calls = [];
        $mailer->results = ['empf1@example.test' => ['success' => false, 'error' => '550 user unknown', 'retryable' => false, 'error_category' => 'recipient']];
        $summary = $queue->processDueJobs(null, 'cron');
        $rows = $state();
        T::same(3, count($mailer->calls), 'Empfängerfehler bricht den Batch nicht ab');
        T::same(['failed/1/recipient', 'sent/1', 'sent/1'], [$rows[1] ?? null, $rows[2] ?? null, $rows[3] ?? null], 'abgelehnter Job fehlgeschlagen, übrige versendet');
        T::check(empty($summary['transport_unavailable']), 'kein transport_unavailable bei Empfängerfehler');
    } finally {
        $mailRef->setValue(null, $previousMailer);
    }
});

T::run('AP-12 INFO-5: Wartezeit nach vorübergehenden Fehlern verdoppelt sich je Versuch (Obergrenze ein Tag)', static function (): void {
    $queue = (new ReflectionClass(\CMS\Services\MailQueueService::class))->newInstanceWithoutConstructor();
    $delay = static fn (array $result, int $attempt, array $config = ['retry_delay_seconds' => 300, 'throttle_delay_seconds' => 900]): int
        => (int) (new ReflectionMethod($queue, 'resolveRetryDelay'))->invoke($queue, $result, $config, $attempt);
    $temporary = ['error_category' => 'network'];
    // Vorher: 300 s bei jedem Versuch; ein Ausfall von 20 Minuten verbrauchte die fünf Standardversuche.
    T::same([300, 600, 1200, 2400], array_map(static fn (int $n): int => $delay($temporary, $n), [1, 2, 3, 4]), 'Versuche 1 bis 4: 300, 600, 1.200, 2.400 s');
    T::same(86400, $delay($temporary, 20, ['retry_delay_seconds' => 3600]), 'Obergrenze ein Tag (Grundwert 1 h, 20. Versuch)');
    T::same(900, $delay(['error_category' => 'throttle'], 4), 'Drosselung des Anbieters: feste Wartezeit (throttle_delay_seconds)');
    T::same(120, $delay(['error_category' => 'throttle', 'recommended_delay' => 120], 4), 'Drosselung: vom Mailer empfohlene Wartezeit hat Vorrang');
    // 4.4.4: Der Transport meldet bei jedem Fehler einen Grundwert; mit Vorrang wuchs die Wartezeit im Betrieb nie.
    T::same(2400, $delay(['error_category' => 'temporary', 'recommended_delay' => 300], 4), 'sonst wächst die Wartezeit trotz Vorgabe');
    T::same(60, $delay($temporary, 1, ['retry_delay_seconds' => 10]), 'Mindestens 60 s');
});

