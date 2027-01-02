<?php
/**
 * Rechnungen (4.1.0, Bereich 5b): Nummernkreis (Format, lückenlos, nie wiederverwendet, Jahreswechsel, parallele
 * Transaktionen), Pflichtangaben § 14 UStG im PDF-Text (Regelbesteuerung, § 19 UStG, Reverse Charge,
 * Kleinbetragsrechnung), Storno-Rechnung mit Verweis, Download-Rechte (Eigentümer, `invoices.view`, Sperrvermerk,
 * SHA-256, Pfade), Hooks aus Bereich 5a (`cms_payment_succeeded`, `cms_subscription_renewed`), DSGVO-Sperrvermerk,
 * Einstellungen mit Rückgriff auf das Rechtstexte-Profil und Quelltext-Prüfungen der Einbindung.
 *
 * Ohne MySQL: SQLite-Attrappe (im Speicher, für den Paralleltest als Datei mit zwei Verbindungen). Die Tabellen
 * entstehen aus den MySQL-CREATE-Statements von InvoiceService::schemaQueries() (für SQLite umgeschrieben).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/invoices/run.php [-v]
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');

date_default_timezone_set('Europe/Berlin');
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/MariaDbTestDatabase.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

use CMS\Database;
use CMS\Hooks;
use CMS\Services\FeatureHooks\InvoiceHooks;
use CMS\Services\Payments\InvoiceService as I;

T::$verbose = in_array('-v', $argv ?? [], true);

function invSource(string $relative): string
{
    return (string) file_get_contents(ABSPATH . $relative);
}

/** MySQL-CREATE aus InvoiceService::schemaQueries() → SQLite. */
function invSqliteSchema(string $mysql): string
{
    $sql = (string) preg_replace('/\)\s*ENGINE=.*$/s', ')', $mysql);
    $sql = str_replace('BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY', 'INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
    $sql = (string) preg_replace('/,\s*KEY\s+\w+\s*\([^)]*\)/', '', $sql);
    $sql = (string) preg_replace('/UNIQUE KEY\s+\w+\s*\(/', 'UNIQUE (', $sql);

    return $sql;
}

function invDatabase(?string $file = null, ?PDO $pdo = null): Database
{
    return new class ($file, $pdo) extends Database {
        public PDO $sqlite;
        /** Wird vor jeder Anweisung mit dem SQL aufgerufen (Sperrfolge im Paralleltest erzwingen). */
        public ?\Closure $beforeExecute = null;

        /** @param PDO|null $pdo echte Verbindung (MariaDB/MySQL, Tabellen legt der Aufrufer an); sonst SQLite */
        public function __construct(?string $file, ?PDO $pdo)
        {
            if ($pdo !== null) {
                $this->sqlite = $pdo;

                return;
            }
            $this->sqlite = new PDO($file !== null ? 'sqlite:' . $file : 'sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 0]);
            $exists = (int) $this->sqlite->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'cms_invoices'")->fetchColumn() > 0;
            if ($exists) {
                return;
            }
            foreach (I::schemaQueries('cms_') as $sql) {
                $this->sqlite->exec(invSqliteSchema($sql));
            }
            $this->sqlite->exec("CREATE TABLE cms_orders (id INTEGER PRIMARY KEY AUTOINCREMENT, order_number TEXT UNIQUE, user_id INTEGER, plan_id INTEGER,
                customer_name TEXT, customer_email TEXT, amount NUMERIC DEFAULT 0, tax_amount NUMERIC DEFAULT 0, total_amount NUMERIC DEFAULT 0,
                currency TEXT DEFAULT 'EUR', status TEXT DEFAULT 'pending', payment_method TEXT, billing_cycle TEXT DEFAULT 'monthly', payment_ref TEXT,
                notes TEXT, contact_data TEXT, forename TEXT, lastname TEXT, company TEXT, email TEXT, phone TEXT, street TEXT, zip TEXT, city TEXT,
                country TEXT, provider TEXT, provider_checkout_id TEXT, paid_at TEXT, created_at TEXT, updated_at TEXT)");
            $this->sqlite->exec('CREATE TABLE cms_subscription_plans (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
            $this->sqlite->exec("INSERT INTO cms_subscription_plans (id, name) VALUES (1, 'Pro')");
        }

        public function execute(string $sql, array $params = []): \PDOStatement
        {
            if ($this->beforeExecute !== null) {
                ($this->beforeExecute)($sql);
            }
            $stmt = $this->sqlite->prepare($sql);
            foreach (array_values($params) as $i => $value) {
                $stmt->bindValue($i + 1, $value, is_int($value) ? PDO::PARAM_INT : ($value === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
            }
            $stmt->execute();

            return $stmt;
        }

        public function get_var(string $query, array $params = []): mixed
        {
            $value = $this->execute($query, $params)->fetchColumn();

            return $value === false ? null : $value;
        }

        public function get_results(string $query, array $params = []): array
        {
            return $this->execute($query, $params)->fetchAll(PDO::FETCH_OBJ);
        }

        public function get_row(string $query, array $params = []): ?object
        {
            return $this->execute($query, $params)->fetch(PDO::FETCH_OBJ) ?: null;
        }

        public function lastInsertId(): int
        {
            return (int) $this->sqlite->lastInsertId();
        }

        public function getPdo(): PDO
        {
            return $this->sqlite;
        }

        public function getPrefix(): string
        {
            return 'cms_';
        }
    };
}

/** Text-Ebene eines Rechnungs-HTML (so wie das PDF ihn zeigt). */
function invText(string $html): string
{
    $html = str_replace(['<br>', '</p>', '</td>', '</th>', '</tr>', '</div>', '</h1>'], ["\n", "\n", ' ', ' ', "\n", "\n", "\n"], $html);

    return html_entity_decode(strip_tags((string) preg_replace('/<style>.*?<\/style>|<title>.*?<\/title>/s', '', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function invRemoveDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

/** @var list<string> $invTempDirs */
$invTempDirs = [];

const INV_SELLER = [
    'sender_name' => 'Muster Software GmbH',
    'sender_street' => 'Hauptstraße 1',
    'sender_zip' => '79098',
    'sender_city' => 'Freiburg',
    'sender_country' => 'Deutschland',
    'sender_email' => 'rechnung@muster.example',
    'tax_number' => '06/123/45678',
    'vat_id' => 'DE123456789',
];

/**
 * @param array<string, string> $settings
 * @return array{db: Database, service: I, clock: \ArrayObject, settings: \ArrayObject, mails: \ArrayObject, html: \ArrayObject, pdf: \ArrayObject, audit: \ArrayObject, dir: string}
 */
function invFixture(array $settings = INV_SELLER, array $legal = [], ?Database $db = null, ?string $dir = null): array
{
    global $invTempDirs;
    $db ??= invDatabase();
    if ($dir === null) {
        $dir = sys_get_temp_dir() . '/cms-invoices-test-' . bin2hex(random_bytes(4));
        $invTempDirs[] = $dir;
    }
    $clock = new \ArrayObject(['now' => strtotime('2026-11-15 10:00:00')]);
    $store = new \ArrayObject($settings);
    $mails = new \ArrayObject();
    $html = new \ArrayObject();
    $pdf = new \ArrayObject(['fail' => false, 'before' => null]);
    $audit = new \ArrayObject();
    $render = static function (string $markup, string $attached = '') use ($html, $pdf): string {
        if (is_callable($pdf['before'])) {
            $before = $pdf['before'];
            $pdf['before'] = null;
            $before($attached);
        }
        if ($pdf['fail']) {
            throw new \RuntimeException('Dompdf kaputt');
        }
        $html[] = $markup;

        return "%PDF-1.4\n% Testattrappe\n" . invText($markup) . ($attached !== '' ? file_get_contents($attached) : '') . "\n%%EOF\n";
    };
    $service = new I(
        $db,
        static fn (): int => (int) $clock['now'],
        static function (string $sub) use ($dir): string {
            $path = $dir . '/invoices/' . ($sub !== '' ? $sub . '/' : '');
            if (!is_dir($path)) {
                mkdir($path, 0750, true);
            }

            return $path;
        },
        static fn (string $markup): string => $render($markup),
        static function (string $to, string $subject, string $body, string $path, string $name) use ($mails): bool {
            $mails[] = ['to' => $to, 'subject' => $subject, 'body' => $body, 'path' => $path, 'name' => $name];

            return true;
        },
        static fn (): array => $store->getArrayCopy(),
        static function (array $values) use ($store): bool {
            foreach ($values as $key => $value) {
                $store[$key] = $value;
            }

            return true;
        },
        static fn (): array => $legal,
        // Wie PDF/A-3: Die Attrappe trägt das XML, das beim Erzeugen auf der Platte liegt.
        static fn (string $markup, string $xmlPath, string $rdf): string => $render($markup, $xmlPath),
        static function (string $action, string $text, ?int $invoiceId, array $context) use ($audit): void {
            $audit[] = [$action, $invoiceId, $context];
        }
    );

    return ['db' => $db, 'service' => $service, 'clock' => $clock, 'settings' => $store, 'mails' => $mails, 'html' => $html, 'pdf' => $pdf, 'audit' => $audit, 'dir' => $dir];
}

/** @param array<string, mixed> $overrides */
function invOrder(Database $db, array $overrides = []): int
{
    static $counter = 0;
    $counter++;
    $row = $overrides + [
        'order_number' => 'ORD-' . $counter . '-' . bin2hex(random_bytes(2)),
        'user_id' => 7, 'plan_id' => 1, 'amount' => 100.00, 'tax_amount' => 19.00, 'total_amount' => 119.00, 'currency' => 'EUR',
        'status' => 'paid', 'payment_method' => 'stripe', 'billing_cycle' => 'monthly', 'forename' => 'Erika', 'lastname' => 'Mustermann',
        'company' => 'Beispiel AG', 'email' => 'erika@kunde.example', 'street' => 'Kundenweg 5', 'zip' => '10115', 'city' => 'Berlin',
        'country' => 'Deutschland', 'provider' => 'stripe', 'paid_at' => '2026-11-14 09:30:00', 'created_at' => '2026-11-14 09:00:00', 'updated_at' => '2026-11-14 09:30:00',
    ];
    $columns = array_keys($row);
    $db->execute('INSERT INTO cms_orders (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')', array_values($row));

    return $db->lastInsertId();
}

// ─────────────────────────────────────────────────────────────────────────────

/** Tabellen der Rechnungen auf MariaDB/MySQL: die echte DDL des Dienstes, dazu Bestellungen und Tarife wie in der SQLite-Attrappe. */
function invMysqlSchema(PDO $pdo): void
{
    foreach (I::schemaQueries('cms_') as $sql) {
        $pdo->exec($sql);
    }
    $pdo->exec("CREATE TABLE cms_orders (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_number VARCHAR(60) UNIQUE, user_id INT UNSIGNED, plan_id INT UNSIGNED,
        customer_name VARCHAR(190), customer_email VARCHAR(190), amount DECIMAL(10,2) DEFAULT 0, tax_amount DECIMAL(10,2) DEFAULT 0, total_amount DECIMAL(10,2) DEFAULT 0,
        currency VARCHAR(3) DEFAULT 'EUR', status VARCHAR(20) DEFAULT 'pending', payment_method VARCHAR(40), billing_cycle VARCHAR(20) DEFAULT 'monthly', payment_ref VARCHAR(190),
        notes TEXT, contact_data TEXT, forename VARCHAR(100), lastname VARCHAR(100), company VARCHAR(190), email VARCHAR(190), phone VARCHAR(60), street VARCHAR(190), zip VARCHAR(20), city VARCHAR(100),
        country VARCHAR(100), provider VARCHAR(40), provider_checkout_id VARCHAR(190), paid_at DATETIME, created_at DATETIME, updated_at DATETIME) ENGINE=InnoDB");
    $pdo->exec('CREATE TABLE cms_subscription_plans (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100)) ENGINE=InnoDB');
    $pdo->exec("INSERT INTO cms_subscription_plans (id, name) VALUES (1, 'Pro')");
    // Für die Webhook-Läufe (PaymentService::receive()): Ereignisse wie SchemaManager, Abos vereinfacht.
    $pdo->exec("CREATE TABLE cms_payment_events (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, provider VARCHAR(20) NOT NULL, provider_event_id VARCHAR(255) NOT NULL,
        type VARCHAR(80) NOT NULL, order_id BIGINT UNSIGNED NULL, status VARCHAR(12) NOT NULL DEFAULT 'received', payload_hash CHAR(64) NOT NULL, error VARCHAR(500) NULL,
        received_at DATETIME NOT NULL, processed_at DATETIME NULL, UNIQUE KEY uq_payment_events_event (provider, provider_event_id), INDEX idx_payment_events_order (order_id)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE cms_user_subscriptions (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED, plan_id INT UNSIGNED, status VARCHAR(20) DEFAULT 'active',
        billing_cycle VARCHAR(20) DEFAULT 'monthly', start_date DATETIME, end_date DATETIME, next_billing_date DATETIME, cancelled_at DATETIME, provider VARCHAR(20),
        provider_subscription_id VARCHAR(255), current_period_end DATETIME, INDEX idx_user (user_id)) ENGINE=InnoDB");
}

// Worker für den Paralleltest gegen MariaDB/MySQL (AP-10.2): eigene Verbindung je Prozess, Start über eine Signaldatei.
//   php TESTS/invoices/run.php --db-worker <datenbank> <ablage> <startdatei> <ergebnisdatei> <aufträge, kommagetrennt>
// Auftrag: `<id>` oder `inv:<id>` = createForOrder(), `cancel:<rechnungs-id>` = createCancellation(),
// `refund:<bestell-id>` bzw. `chargeback:<bestell-id>` = Erstattung/Rückbuchung über PaymentService::receive() (Transaktion des
// Webhooks, Storno-Rechnung darin), `plugin:<id>` = createForOrder() in einer fremden Transaktion, die `invoices` schon gelesen hat (4.6.0),
// `paid:<bestell-id>` = Zahlungseingang über receive() (Rechnung über InvoiceHooks).
if (($argv[1] ?? '') === '--db-worker') {
    [, , $workerDb, $workerDir, $workerStart, $workerOut, $workerJobs] = $argv;
    $workerConnection = new MariaDbTestDatabase(MariaDbTestDatabase::connect($workerDb), $workerDb);
    $invoiceConnection = invDatabase(null, $workerConnection->getPdo());
    $barrier = (string) getenv('CMS_INV_BARRIER');
    if ($barrier !== '') {
        // Sperrfolge erzwingen: Vor der ersten Sperre des Nummernkreises warten alle Prozesse aufeinander (höchstens 1,5 s).
        $invoiceConnection->beforeExecute = static function (string $sql) use ($barrier, $invoiceConnection): void {
            if (!str_contains($sql, 'invoice_sequences') || !str_contains($sql, 'FOR UPDATE')) {
                return;
            }
            $invoiceConnection->beforeExecute = null;
            touch($barrier . '-' . getmypid());
            $deadline = microtime(true) + 1.5;
            while (count(glob($barrier . '-*') ?: []) < 2 && microtime(true) < $deadline) {
                usleep(1000);
            }
            usleep(50000);
        };
    }
    // CMS_INV_EINVOICE: Einstellung der E-Rechnung in allen Prozessen (4.6.0), ohne Angabe aus.
    $fixture = invFixture(['einvoice_mode' => (string) getenv('CMS_INV_EINVOICE') ?: 'off'] + INV_SELLER, [], $invoiceConnection, $workerDir);
    I::setInstance($fixture['service']);
    $fired = [];
    foreach (['cms_payment_refunded', 'cms_subscription_ended', 'cms_invoice_created'] as $hook) {
        Hooks::addAction($hook, static function (mixed $id = 0) use (&$fired, $hook): void {
            $fired[] = $hook . ':' . (int) $id;
        });
    }
    Hooks::addAction('cms_payment_succeeded', [InvoiceHooks::class, 'onPaymentSucceeded']);
    $payments = new \CMS\Services\Payments\PaymentService(
        $workerConnection,
        new \CMS\Services\Payments\PaymentSettings(['stripe_enabled' => '1', 'test_mode' => '0', 'stripe_secret_live' => 'sk_live_abcdefghijklmnop']),
        [],
        static fn (): int => strtotime('2026-11-15 10:00:00'),
        static function (int $userId, int $planId, string $cycle) use ($workerConnection): bool {
            return (bool) $workerConnection->insert('user_subscriptions', ['user_id' => $userId, 'plan_id' => $planId, 'status' => 'active', 'billing_cycle' => $cycle, 'start_date' => '2026-11-15 10:00:00']);
        }
    );
    $deadline = microtime(true) + 30;
    while (!is_file($workerStart) && microtime(true) < $deadline) {
        usleep(2000);
    }
    $results = [];
    foreach (explode(',', $workerJobs) as $job) {
        [$op, $id] = str_contains($job, ':') ? explode(':', $job, 2) : ['inv', $job];
        $id = (int) $id;
        $fired = [];
        $status = '';
        $result = [];
        if ($op === 'inv') {
            $result = $fixture['service']->createForOrder($id);
        } elseif ($op === 'plugin') {
            $workerPdo = $workerConnection->getPdo();
            $workerPdo->beginTransaction();
            $workerPdo->query('SELECT COUNT(*) FROM cms_invoices')->fetchAll();
            usleep(random_int(0, 30000));
            $result = $fixture['service']->createForOrder($id);
            $workerPdo->commit();
        } elseif ($op === 'cancel') {
            $result = $fixture['service']->createCancellation($id, 'Paralleltest');
        } else {
            $event = ['event_id' => 'evt_' . $op . '_' . $id . '_' . getmypid(), 'type' => $op, 'order_id' => $id, 'payment_ref' => 'pi_' . $id, 'checkout_id' => '',
                'subscription_id' => '', 'amount_cents' => 11900, 'currency' => 'EUR', 'period_end' => null];
            $event += match ($op) {
                'refund' => ['kind' => 'refunded', 'reason' => 'refund'],
                'chargeback' => ['kind' => 'refunded', 'reason' => 'chargeback'],
                default => ['kind' => 'paid'],
            };
            $status = $payments->receive('stripe', $event);
            $result = ['success' => in_array($status, ['processed', 'ignored', 'duplicate'], true)];
        }
        $results[] = ['order' => $id, 'job' => $job, 'success' => !empty($result['success']), 'existing' => !empty($result['existing']), 'status' => $status, 'hooks' => $fired,
            'number' => (string) ($result['invoice']['invoice_number'] ?? ''), 'error' => (string) ($result['error'] ?? '')];
    }
    file_put_contents($workerOut, json_encode($results));
    exit(0);
}

/**
 * Startet `$workers` Prozesse mit je einer Liste von Bestellungen, gibt das Startsignal gleichzeitig und liefert die Ergebnisse
 * aller Prozesse (Bestellung, Erfolg, Nummer, Fehler) und die Zahl der Deadlocks des Servers während des Laufs.
 *
 * @param list<list<int|string>> $ordersPerWorker Bestell-IDs oder Aufträge (`cancel:<id>`, `refund:<id>` …, siehe Worker)
 * @return array{results: list<array<string, mixed>>, deadlocks: int, problems: list<string>}
 */
function invRace(string $database, string $dir, array $ordersPerWorker): array
{
    $deadlocks = static fn (): int => MariaDbTestDatabase::serverDeadlocks();
    $before = $deadlocks();
    $start = $dir . '/start-' . bin2hex(random_bytes(4));
    $procs = [];
    foreach ($ordersPerWorker as $i => $orders) {
        $out = $dir . '/out-' . $i . '-' . bin2hex(random_bytes(4)) . '.json';
        $cmd = [PHP_BINARY, __FILE__, '--db-worker', $database, $dir, $start, $out, implode(',', $orders)];
        $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
        $procs[] = [$proc, $pipes, $out];
    }
    usleep(400000);
    touch($start);
    $results = [];
    $problems = [];
    foreach ($procs as [$proc, $pipes, $out]) {
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $decoded = is_file($out) ? json_decode((string) file_get_contents($out), true) : null;
        if ($code !== 0 || !is_array($decoded)) {
            $problems[] = 'Prozess endete mit ' . $code . ': ' . trim((string) $stderr);
            continue;
        }
        array_push($results, ...$decoded);
        @unlink($out);
    }
    @unlink($start);

    return ['results' => $results, 'deadlocks' => $deadlocks() - $before, 'problems' => $problems];
}

T::run('Nummernformat und Nummernkreis (reine Regeln)', static function (): void {
    $ts = strtotime('2026-03-05 12:00:00');
    T::same('RE-2026-00042', I::formatNumber('RE-{YYYY}-{NNNNN}', 42, $ts), 'RE-{YYYY}-{NNNNN}');
    T::same('26/03-123', I::formatNumber('{YY}/{MM}-{NNN}', 123, $ts), '{YY}/{MM}-{NNN}');
    T::same('RE-1234567', I::formatNumber('RE-{NNN}', 1234567, $ts), 'Zähler wächst über die Stellen hinaus (nie abgeschnitten)');
    T::same('RE-2026-#', I::sequenceKey('RE-{YYYY}-{NNNNN}', $ts), 'Nummernkreis je Jahr');
    T::same('RE-2027-#', I::sequenceKey('RE-{YYYY}-{NNNNN}', strtotime('2027-01-01 00:00:01')), 'neues Jahr = neuer Kreis');
    T::same('RE-#', I::sequenceKey('RE-{NNNNNN}', $ts), 'ohne Datum: fortlaufend über Jahre');
    T::check(strlen(I::sequenceKey('ABCDEFGHIJKLMNOPQRSTUVWXYZ-ABCDEFGH-{NNN}', $ts)) <= 30, 'Kreis-Schlüssel höchstens 30 Zeichen');
    T::same(null, I::validateFormat(I::DEFAULT_NUMBER_FORMAT), 'Standardformat gültig');
    foreach (['RE-{YYYY}' => 'ohne Zähler', 'RE-{NNN}-{NNN}' => 'zwei Zähler', 'RE {NNNN}' => 'Leerzeichen', 'RE-{NN}' => 'Zähler zu kurz', '<b>{NNNN}' => 'HTML', '' => 'leer'] as $format => $why) {
        T::check(I::validateFormat($format) !== null, 'ungültiges Format abgelehnt (' . $why . ')');
    }
    T::same(['start' => '2026-11-14', 'end' => '2026-12-13'], I::servicePeriod('monthly', strtotime('2026-11-14 09:30')), 'Leistungszeitraum monatlich ab Zahlung');
    T::same(['start' => '2026-11-14', 'end' => '2027-11-13'], I::servicePeriod('yearly', strtotime('2026-11-14 09:30')), 'Leistungszeitraum jährlich');
    T::same(['start' => '2026-11-14', 'end' => '2026-11-14'], I::servicePeriod('lifetime', strtotime('2026-11-14 09:30')), 'einmalig: Leistungsdatum');
    T::same(['start' => '2026-11-15', 'end' => '2026-12-14'], I::servicePeriod('monthly', 0, strtotime('2026-12-15 00:00:00')), 'Verlängerung: Ende minus Abrechnungszeitraum');
    T::same(['start' => '2026-01-31', 'end' => '2026-02-27'], I::servicePeriod('monthly', strtotime('2026-01-31 23:30')), 'W4.2: ab dem 31.01. bis zum Tag vor dem 28.02. (Ortszeit)');
    T::same(['start' => '2026-02-28', 'end' => '2026-03-30'], I::servicePeriod('monthly', 0, strtotime('2026-03-31 00:00:00')), 'W4.2: Ende 31.03. minus ein Monat = 28.02. statt 03.03.');
    T::same(['start' => '2026-03-01', 'end' => '2026-03-31'], I::servicePeriod('monthly', 0, strtotime('2026-04-01 00:30:00')), 'W4.2: Rückrechnung in Ortszeit (01.04. 00:30 Berlin ist in UTC noch der 31.03.)');
    $erste = I::servicePeriod('yearly', strtotime('2027-01-02 14:20'));
    $zweite = I::servicePeriod('yearly', 0, strtotime('2029-01-02 14:20'));
    T::same(['2028-01-01', '2028-01-02', '2029-01-01'], [$erste['end'], $zweite['start'], $zweite['end']], 'Verlängerung mit Uhrzeit: Zeiträume schließen an, ohne sich zu überlappen');
    T::same(['start' => '2026-09-25', 'end' => '2026-10-24'], I::servicePeriod('monthly', 0, strtotime('2026-10-25 23:30')), 'Verlängerung mit Uhrzeit am Ende der Sommerzeit');
    T::same(['start' => '2028-02-29', 'end' => '2029-02-27'], I::servicePeriod('yearly', strtotime('2028-02-29 10:00')), 'W4.2: Schalttag jährlich bis vor den 28.02.');
    T::same(['start' => '2025-03-30', 'end' => '2026-03-29'], I::servicePeriod('yearly', strtotime('2025-03-30 00:30')), 'Audit 4.3 REST-07: Sommerzeitbeginn (29.03.2026, 23-h-Tag) kürzt den Zeitraum nicht um einen Tag');
    T::same(['start' => '2029-02-26', 'end' => '2029-03-25'], I::servicePeriod('monthly', strtotime('2029-02-26 00:30')), 'Audit 4.3 REST-07: monatlich über den Sommerzeitbeginn (25.03.2029)');
    T::same(['start' => '2026-09-25', 'end' => '2026-10-24'], I::servicePeriod('monthly', strtotime('2026-09-25 23:30')), 'Audit 4.3 REST-07: Sommerzeitende (25.10.2026, 25-h-Tag) verlängert den Zeitraum nicht um einen Tag');
});

T::run('Rechnung bei Zahlungseingang: Nummer, PDF, Ablage, Snapshot, Mail, Hook', static function (): void {
    $f = invFixture();
    $s = $f['service'];
    $hooked = new \ArrayObject();
    Hooks::addAction('cms_invoice_created', static function (mixed ...$args) use ($hooked): void {
        $hooked[] = $args;
    });
    $orderId = invOrder($f['db']);
    $result = $s->createForOrder($orderId);
    T::check(!empty($result['success']), 'Rechnung erstellt', (string) ($result['error'] ?? ''));
    $invoice = $result['invoice'];
    T::same('RE-2026-00001', $invoice['invoice_number'], 'erste Nummer im Kreis RE-2026');
    T::same(['RE-2026-#', 1], [$invoice['sequence_key'], $invoice['sequence_number']], 'Kreis und laufende Nummer gespeichert');
    T::same([100.0, 19.0, 119.0, 'EUR'], [$invoice['net_total'], $invoice['tax_total'], $invoice['gross_total'], $invoice['currency']], 'Beträge aus der eigenen Bestellung');
    T::same(['2026-11-14', '2026-12-13'], [$invoice['service_period_start'], $invoice['service_period_end']], 'Leistungszeitraum ab Zahlung');
    T::same(7, $invoice['user_id'], 'Eigentümer = Konto der Bestellung');
    T::check((bool) preg_match('#^2026/RE-2026-00001-[0-9a-f]{8}\.pdf$#', $invoice['pdf_path']), 'Ablage invoices/2026/ mit nicht erratbarem Dateinamen', $invoice['pdf_path']);
    $file = $f['dir'] . '/invoices/' . $invoice['pdf_path'];
    T::check(is_file($file) && str_starts_with((string) file_get_contents($file), '%PDF'), 'PDF liegt im privaten Speicher');
    T::same(hash_file('sha256', $file), $invoice['pdf_sha256'], 'SHA-256 der Datei gespeichert');
    $snap = $invoice['snapshot'];
    T::same(['RE-2026-00001', 'Muster Software GmbH', 'Beispiel AG', 'DE123456789', 'standard'], [$snap['number'], $snap['seller']['name'], $snap['customer']['company'], $snap['seller']['vat_id'], $snap['tax_mode']], 'Snapshot enthält Nummer, Absender, Empfänger, Steuermodus');
    T::same('Abonnement „Pro“ – monatlich', $snap['items'][0]['description'], 'Art der Leistung mit Paketname');
    T::same(1, count($f['mails']), 'Mail eingeplant');
    T::same(['erika@kunde.example', 'RE-2026-00001.pdf', $file], [$f['mails'][0]['to'], $f['mails'][0]['name'], realpath($f['mails'][0]['path'])], 'Mail an den Kunden mit PDF-Anhang');
    T::same([[(int) $invoice['id'], 'invoice', $orderId, 7]], $hooked->getArrayCopy(), 'Hook cms_invoice_created(id, Typ, Bestellung, Konto)');

    $again = $s->createForOrder($orderId);
    T::check(!empty($again['success']) && !empty($again['existing']) && $again['invoice']['id'] === $invoice['id'], 'zweiter Zahlungseingang derselben Bestellung: keine zweite Rechnung');
    T::same(1, (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_invoices'), 'genau eine Rechnung');
    T::check(empty($s->createForOrder(invOrder($f['db'], ['status' => 'pending']))['success']), 'offene Bestellung: keine Rechnung');
    T::check(empty($s->createForOrder(999)['success']), 'unbekannte Bestellung: keine Rechnung');
    T::check(empty($s->createForOrder(invOrder($f['db'], ['amount' => 100, 'tax_amount' => 19, 'total_amount' => 150]))['success']), 'widersprüchliche Beträge: keine Rechnung');
    $noMail = $s->createForOrder(invOrder($f['db']), ['send_mail' => false]);
    T::check(!empty($noMail['success']) && count($f['mails']) === 1, 'ohne Mail auf Wunsch');
});

T::run('Nummernkreis lückenlos und nie wiederverwendet', static function (): void {
    $f = invFixture();
    $s = $f['service'];
    $numbers = [];
    for ($i = 0; $i < 3; $i++) {
        $numbers[] = $s->createForOrder(invOrder($f['db']))['invoice']['invoice_number'] ?? '';
    }
    T::same(['RE-2026-00001', 'RE-2026-00002', 'RE-2026-00003'], $numbers, 'fortlaufend');

    $f['pdf']['fail'] = true;
    $failed = $s->createForOrder($failedOrder = invOrder($f['db']));
    $f['pdf']['fail'] = false;
    T::check(empty($failed['success']), 'PDF-Fehler: keine Rechnung');
    T::same([3, 4], [(int) $f['db']->get_var('SELECT COUNT(*) FROM cms_invoices'), (int) $f['db']->get_var("SELECT next_number FROM cms_invoice_sequences WHERE sequence_key = 'RE-2026-#'")], 'PDF-Fehler: Zähler und Zeilen zurückgerollt');
    T::same(3, count(glob($f['dir'] . '/invoices/2026/*.pdf') ?: []), 'PDF-Fehler: keine verwaiste Datei');
    T::same('RE-2026-00004', $s->createForOrder($failedOrder)['invoice']['invoice_number'] ?? '', 'nach dem Fehler: nächste Nummer ohne Lücke');

    $f['pdf']['before'] = static function (): void {
        $locked = new PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
        $locked->errorInfo = ['HY000', 5, 'database is locked'];
        throw $locked;
    };
    $retried = $s->createForOrder(invOrder($f['db']));
    T::same('RE-2026-00005', $retried['invoice']['invoice_number'] ?? '', 'Sperrkonflikt der Datenbank: erneuter Versuch vergibt dieselbe freie Nummer');
    $f['db']->execute("DELETE FROM cms_invoices WHERE invoice_number = 'RE-2026-00005'");
    $f['db']->execute("UPDATE cms_invoice_sequences SET next_number = 5 WHERE sequence_key = 'RE-2026-#'");

    // Zeile außerhalb des CMS gelöscht (z. B. per Datenbankwerkzeug): Nummer darf nicht erneut vergeben werden.
    $f['db']->execute("DELETE FROM cms_invoices WHERE invoice_number = 'RE-2026-00004'");
    T::same('RE-2026-00005', $s->createForOrder(invOrder($f['db']))['invoice']['invoice_number'] ?? '', 'gelöschte Nummer wird nicht wiederverwendet');

    $f['db']->execute("UPDATE cms_invoice_sequences SET next_number = 3 WHERE sequence_key = 'RE-2026-#'");
    $collision = $s->createForOrder(invOrder($f['db']));
    T::check(empty($collision['success']), 'Zähler manipuliert (zurückgesetzt): vergebene Nummer wird abgelehnt');
    T::same(4, (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_invoices'), '…ohne Doppelvergabe');
    $f['db']->execute("UPDATE cms_invoice_sequences SET next_number = 6 WHERE sequence_key = 'RE-2026-#'");

    $f['clock']['now'] = strtotime('2027-01-02 08:00:00');
    T::same('RE-2027-00001', $s->createForOrder(invOrder($f['db']))['invoice']['invoice_number'] ?? '', 'Jahreswechsel: neuer Kreis beginnt bei 1');
    $f['settings']['start_number'] = '1000';
    $f['settings']['number_format'] = 'R{YY}{MM}-{NNNN}';
    T::same('R2701-1000', $s->createForOrder(invOrder($f['db']))['invoice']['invoice_number'] ?? '', 'Startnummer gilt für neue Kreise');
    $f['settings']['start_number'] = '1';
    T::same('R2701-1001', $s->createForOrder(invOrder($f['db']))['invoice']['invoice_number'] ?? '', 'laufender Kreis zählt nie zurück');
    T::same('R2701-1002', $s->nextNumbers()['invoice'], 'Vorschau der nächsten Nummer ohne Vergabe');
    T::same('R2701-1002', $s->nextNumbers()['invoice'], 'Vorschau verbraucht keine Nummer');
});

T::run('Nummernkreis unter Parallelität (zwei Transaktionen, zwei Verbindungen)', static function (): void {
    global $invTempDirs;
    $dir = sys_get_temp_dir() . '/cms-invoices-test-' . bin2hex(random_bytes(4));
    $invTempDirs[] = $dir;
    mkdir($dir, 0750, true);
    $file = $dir . '/db.sqlite';
    $a = invFixture(INV_SELLER, [], invDatabase($file), $dir);
    $b = invFixture(INV_SELLER, [], invDatabase($file), $dir);
    $orderA = invOrder($a['db']);
    $orderB = invOrder($a['db']);
    $inner = new \ArrayObject();
    // Während A die Nummer hält (Transaktion offen, PDF wird erzeugt), versucht B auf der zweiten Verbindung zu vergeben.
    $a['pdf']['before'] = static function () use ($b, $orderB, $inner): void {
        $inner['result'] = $b['service']->createForOrder($orderB);
    };
    $resultA = $a['service']->createForOrder($orderA);
    T::info('Zweite Transaktion während der Sperre: ' . (string) ($inner['result']['error'] ?? ''));
    T::check(empty($inner['result']['success']), 'B scheitert, solange A die Sperre hält', (string) ($inner['result']['invoice']['invoice_number'] ?? ''));
    T::same('RE-2026-00001', $resultA['invoice']['invoice_number'] ?? '', 'A erhält 00001');
    $resultB = $b['service']->createForOrder($orderB);
    T::same('RE-2026-00002', $resultB['invoice']['invoice_number'] ?? '', 'B erhält nach Freigabe 00002 (keine Doppelvergabe, keine Lücke)');
    T::same(['1', '2'], array_map('strval', $a['db']->sqlite->query('SELECT sequence_number FROM cms_invoices ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)), 'Zeilen 1 und 2');
    T::same(3, (int) $a['db']->get_var("SELECT next_number FROM cms_invoice_sequences WHERE sequence_key = 'RE-2026-#'"), 'Zähler steht auf 3');

    // Gleiche Bestellung parallel: die zweite Vergabe erkennt nach der Sperre die soeben erstellte Rechnung.
    $orderC = invOrder($a['db']);
    $a['pdf']['before'] = static function () use ($b, $orderC, $inner): void {
        $inner['same'] = $b['service']->createForOrder($orderC);
    };
    $first = $a['service']->createForOrder($orderC);
    $second = $b['service']->createForOrder($orderC);
    T::check(!empty($first['success']) && !empty($second['existing']) && $second['invoice']['id'] === $first['invoice']['id'], 'gleiche Bestellung parallel: genau eine Rechnung');
    T::same(1, (int) $a['db']->get_var('SELECT COUNT(*) FROM cms_invoices WHERE order_id = ?', [$orderC]), 'eine Zeile für die Bestellung');
});

T::run('Nummernkreis auf MariaDB/MySQL: acht Prozesse vergeben gleichzeitig (Sperre, Deadlock-Wiederholung, AP-10.2)', static function (): void {
    if (!MariaDbTestDatabase::configured()) {
        T::info(MariaDbTestDatabase::skipNotice());

        return;
    }
    global $invTempDirs;
    $dir = sys_get_temp_dir() . '/cms-invoices-db-' . bin2hex(random_bytes(4));
    $invTempDirs[] = $dir;
    mkdir($dir, 0750, true);
    $mariadb = MariaDbTestDatabase::create();
    $pdo = $mariadb->getPdo();
    invMysqlSchema($pdo);
    $db = invDatabase(null, $pdo);
    $workers = 8;
    $perWorker = 5;
    // Runde 1: der Kreis des Jahres existiert noch nicht (erste Rechnung des Jahres, die Zeile entsteht im Wettlauf).
    // Runde 2: der Kreis existiert; jede Vergabe sperrt dieselbe Zeile.
    $total = 0;
    foreach ([1 => 1, 2 => $perWorker] as $round => $count) {
        $orders = [];
        for ($w = 0; $w < $workers; $w++) {
            for ($i = 0; $i < $count; $i++) {
                $orders[$w][] = invOrder($db);
            }
        }
        $race = invRace($mariadb->databaseName, $dir, $orders);
        $total += $workers * $count;
        $failed = array_values(array_filter($race['results'], static fn (array $r): bool => !$r['success'] || $r['existing']));
        T::info("Runde {$round}: Deadlocks des Servers {$race['deadlocks']}");
        T::same([], $race['problems'], "Runde {$round}: alle Prozesse laufen durch");
        T::same([], array_map(static fn (array $r): string => $r['order'] . ': ' . $r['error'], $failed), "Runde {$round}: jede der " . ($workers * $count) . ' Vergaben gelingt (keine „Datenbank belegt“)');
        $numbers = array_map('intval', $pdo->query("SELECT sequence_number FROM cms_invoices WHERE sequence_key = 'RE-2026-#' ORDER BY sequence_number")->fetchAll(PDO::FETCH_COLUMN));
        T::same(range(1, $total), $numbers, "Runde {$round}: Nummern 1 bis {$total} lückenlos und je einmal");
        T::same($total + 1, (int) $pdo->query("SELECT next_number FROM cms_invoice_sequences WHERE sequence_key = 'RE-2026-#'")->fetchColumn(), "Runde {$round}: Zähler steht auf " . ($total + 1));
        T::same($total, count(glob($dir . '/invoices/2026/*.pdf') ?: []), "Runde {$round}: je Rechnung genau ein PDF, keine verwaiste Datei");
        T::check($race['deadlocks'] === 0, "Runde {$round}: kein Deadlock (die Vergabe sperrt die Zeile des Kreises direkt, ohne vorherige Lesesperre)", (string) $race['deadlocks']);
    }
    $mariadb->dispose();
});

T::run('Storno und Erstattung auf MariaDB/MySQL: acht Prozesse gleichzeitig (AP-10, Nachtrag 13.12.2026)', static function (): void {
    if (!MariaDbTestDatabase::configured()) {
        T::info(MariaDbTestDatabase::skipNotice());

        return;
    }
    global $invTempDirs;
    $dir = sys_get_temp_dir() . '/cms-invoices-storno-' . bin2hex(random_bytes(4));
    $invTempDirs[] = $dir;
    mkdir($dir, 0750, true);
    $workers = 8;
    $sequence = static fn (PDO $pdo, string $key): array => array_map('intval', $pdo->query("SELECT sequence_number FROM cms_invoices WHERE sequence_key = '{$key}' ORDER BY sequence_number")->fetchAll(PDO::FETCH_COLUMN));
    $pdfs = static fn (): int => count(glob($dir . '/invoices/2026/*.pdf') ?: []);

    // A: Admin-Storno. Jeder Prozess storniert alle acht Rechnungen (versetzte Reihenfolge); der Storno-Kreis existiert noch nicht.
    $mariadb = MariaDbTestDatabase::create();
    $pdo = $mariadb->getPdo();
    invMysqlSchema($pdo);
    $f = invFixture(INV_SELLER, [], invDatabase(null, $pdo), $dir);
    $invoiceIds = [];
    for ($i = 0; $i < $workers; $i++) {
        $invoiceIds[] = (int) $f['service']->createForOrder(invOrder($f['db']))['invoice']['id'];
    }
    $jobs = [];
    for ($w = 0; $w < $workers; $w++) {
        for ($i = 0; $i < $workers; $i++) {
            $jobs[$w][] = 'cancel:' . $invoiceIds[($w + $i) % $workers];
        }
    }
    $race = invRace($mariadb->databaseName, $dir, $jobs);
    $won = array_values(array_filter($race['results'], static fn (array $r): bool => $r['success']));
    $lost = array_values(array_unique(array_map(static fn (array $r): string => $r['error'], array_filter($race['results'], static fn (array $r): bool => !$r['success']))));
    T::info('Storno: Deadlocks des Servers ' . $race['deadlocks'] . ', Ablehnungen: ' . implode(' | ', $lost));
    T::same([], $race['problems'], 'Storno: alle Prozesse laufen durch');
    T::same($workers, count($won), 'Storno: 64 Versuche, genau 8 gelingen (eines je Rechnung)');
    T::same([], array_diff($lost, ['Diese Rechnung wurde bereits storniert.', 'Diese Rechnung wurde soeben storniert.']), 'Storno: alle übrigen mit „bereits/soeben storniert“, keine „Datenbank belegt“');
    T::same(range(1, $workers), $sequence($pdo, 'ST-2026-#'), 'Storno: Nummern ST 1 bis 8 lückenlos und je einmal');
    T::same($workers + 1, (int) $pdo->query("SELECT next_number FROM cms_invoice_sequences WHERE sequence_key = 'ST-2026-#'")->fetchColumn(), 'Storno: Zähler steht auf 9');
    T::same($invoiceIds, array_map('intval', $pdo->query('SELECT cancels_invoice_id FROM cms_invoices WHERE cancels_invoice_id IS NOT NULL ORDER BY cancels_invoice_id')->fetchAll(PDO::FETCH_COLUMN)), 'Storno: jede Rechnung genau einmal storniert');
    T::same(2 * $workers, $pdfs(), 'Storno: je Beleg genau ein PDF, keine verwaiste Datei');
    $mariadb->dispose();
    invRemoveDir($dir);
    mkdir($dir, 0750, true);

    // B: Erstattung per Webhook (Gutschrift über Storno-Rechnung in der Transaktion des Webhooks). Je Bestellung laufen Erstattung
    // und Rückbuchung in zwei Prozessen gleichzeitig; acht Prozesse, zwei Runden: Storno-Kreis fehlt (erste Storno des Jahres), vorhanden.
    $mariadb = MariaDbTestDatabase::create();
    $pdo = $mariadb->getPdo();
    invMysqlSchema($pdo);
    $f = invFixture(INV_SELLER, [], invDatabase(null, $pdo), $dir);
    $total = 0;
    foreach ([1, 2] as $round) {
        $orders = [];
        for ($i = 0; $i < $workers; $i++) {
            $orderId = invOrder($f['db'], ['payment_ref' => 'pi_tmp']);
            $f['db']->execute('UPDATE cms_orders SET payment_ref = ? WHERE id = ?', ['pi_' . $orderId, $orderId]);
            $f['service']->createForOrder($orderId);
            $f['db']->execute("INSERT INTO cms_user_subscriptions (user_id, plan_id, status) VALUES (?, 1, 'active')", [100 + $orderId]);
            $f['db']->execute('UPDATE cms_orders SET user_id = ? WHERE id = ?', [100 + $orderId, $orderId]);
            $orders[] = $orderId;
        }
        $jobs = [];
        foreach ($orders as $i => $orderId) {
            $jobs[$i][] = 'refund:' . $orderId;
            $jobs[($i + 1) % $workers][] = 'chargeback:' . $orderId;
        }
        $race = invRace($mariadb->databaseName, $dir, $jobs);
        $total += $workers;
        $byOrder = [];
        foreach ($race['results'] as $r) {
            $byOrder[$r['order']][] = $r['status'];
        }
        $refundedHooks = array_merge(...array_map(static fn (array $r): array => array_values(array_filter($r['hooks'], static fn (string $h): bool => str_starts_with($h, 'cms_payment_refunded:'))), $race['results']));
        T::info("Erstattung Runde {$round}: Deadlocks des Servers {$race['deadlocks']}, Ergebnisse " . json_encode(array_count_values(array_column($race['results'], 'status'))));
        T::same([], $race['problems'], "Erstattung Runde {$round}: alle Prozesse laufen durch");
        T::same(array_fill(0, $workers, ['ignored', 'processed']), array_values(array_map(static function (array $s): array {
            sort($s);

            return $s;
        }, $byOrder)), "Erstattung Runde {$round}: je Bestellung genau ein Ereignis verarbeitet, das zweite ignoriert (kein „error“)");
        T::same($workers, count(array_unique($refundedHooks)) === count($refundedHooks) ? count($refundedHooks) : -1, "Erstattung Runde {$round}: cms_payment_refunded genau einmal je Bestellung");
        $state = $pdo->query('SELECT o.id, o.status, (SELECT COUNT(*) FROM cms_invoices c JOIN cms_invoices i ON c.cancels_invoice_id = i.id WHERE i.order_id = o.id) AS storno,
            (SELECT status FROM cms_user_subscriptions s WHERE s.user_id = o.user_id) AS abo FROM cms_orders o WHERE o.id IN (' . implode(',', $orders) . ') ORDER BY o.id')->fetchAll(PDO::FETCH_ASSOC);
        T::same(array_fill(0, $workers, ['refunded', 1, 'cancelled']), array_map(static fn (array $row): array => [$row['status'], (int) $row['storno'], $row['abo']], $state), "Erstattung Runde {$round}: Bestellung erstattet, genau eine Storno-Rechnung, Abo beendet (Zustand passt zusammen)");
        T::same(range(1, $total), $sequence($pdo, 'ST-2026-#'), "Erstattung Runde {$round}: Storno-Nummern 1 bis {$total} lückenlos");
        T::check($race['deadlocks'] === 0, "Erstattung Runde {$round}: kein Deadlock", (string) $race['deadlocks']);
    }
    T::same(4 * $workers, $pdfs(), 'Erstattung: je Beleg genau ein PDF');
    $mariadb->dispose();
    invRemoveDir($dir);
    mkdir($dir, 0750, true);

    // C: Zahlungseingang per Webhook, erste Rechnung des Jahres (Kreis fehlt), Rechnung über InvoiceHooks in der Transaktion.
    // Vier Runden mit leerem Kreis (TRUNCATE: eine nur gelöschte Zeile wäre bis zum Purge noch sperrbar und serialisierte die Prozesse).
    $mariadb = MariaDbTestDatabase::create();
    $pdo = $mariadb->getPdo();
    invMysqlSchema($pdo);
    $db = invDatabase(null, $pdo);
    foreach ([1, 2, 3, 4] as $round) {
        $pdo->exec('DELETE FROM cms_invoices');
        $pdo->exec('TRUNCATE TABLE cms_invoice_sequences');
        $pdo->exec('DELETE FROM cms_orders');
        $jobs = [];
        for ($i = 0; $i < $workers; $i++) {
            $jobs[$i][] = 'paid:' . invOrder($db, ['status' => 'pending', 'paid_at' => null]);
        }
        $race = invRace($mariadb->databaseName, $dir, $jobs);
        T::info("Zahlung Runde {$round}: Deadlocks des Servers " . $race['deadlocks'] . ', Ergebnisse ' . json_encode(array_count_values(array_column($race['results'], 'status'))));
        T::same(array_fill(0, $workers, 'processed'), array_column($race['results'], 'status'), "Zahlung Runde {$round}: alle acht Ereignisse verarbeitet");
        $state = $pdo->query('SELECT o.status, (SELECT COUNT(*) FROM cms_invoices i WHERE i.order_id = o.id) AS n FROM cms_orders o ORDER BY o.id')->fetchAll(PDO::FETCH_ASSOC);
        T::same(array_fill(0, $workers, ['paid', 1]), array_map(static fn (array $row): array => [$row['status'], (int) $row['n']], $state), "Zahlung Runde {$round}: jede Bestellung bezahlt mit genau einer Rechnung");
        T::same(range(1, $workers), $sequence($pdo, 'RE-2026-#'), "Zahlung Runde {$round}: Nummern 1 bis 8 lückenlos");
        T::check($race['deadlocks'] === 0, "Zahlung Runde {$round}: kein Deadlock beim Anlegen des Kreises in der Transaktion des Webhooks", (string) $race['deadlocks']);
    }
    // Feste Sperrfolge: zwei Webhooks erreichen die Sperre des fehlenden Kreises gleichzeitig (Barriere vor `FOR UPDATE`).
    // Mit Lesesperre zuerst (alter Stand) halten beide eine Lückensperre und geraten beim Anlegen sicher in einen Deadlock.
    $pdo->exec('DELETE FROM cms_invoices');
    $pdo->exec('TRUNCATE TABLE cms_invoice_sequences');
    $pdo->exec('DELETE FROM cms_orders');
    $barrier = $dir . '/barrier-' . bin2hex(random_bytes(3));
    putenv('CMS_INV_BARRIER=' . $barrier);
    $race = invRace($mariadb->databaseName, $dir, [['paid:' . invOrder($db, ['status' => 'pending', 'paid_at' => null])], ['paid:' . invOrder($db, ['status' => 'pending', 'paid_at' => null])]]);
    putenv('CMS_INV_BARRIER');
    array_map('unlink', glob($barrier . '-*') ?: []);
    $state = $pdo->query('SELECT o.status, (SELECT COUNT(*) FROM cms_invoices i WHERE i.order_id = o.id) AS n FROM cms_orders o ORDER BY o.id')->fetchAll(PDO::FETCH_ASSOC);
    T::same([['processed', 'processed'], [['paid', 1], ['paid', 1]], 0], [array_column($race['results'], 'status'), array_map(static fn (array $row): array => [$row['status'], (int) $row['n']], $state), $race['deadlocks']], 'feste Sperrfolge: beide Zahlungen verarbeitet, je eine Rechnung, kein Deadlock');
    $mariadb->dispose();
});

T::run('Webhook: Deadlock in einem Folgeschritt rollt die Transaktion zurück, Ereignis endet als Fehler (AP-10, Nachtrag 13.12.2026)', static function (): void {
    if (!MariaDbTestDatabase::configured()) {
        T::info(MariaDbTestDatabase::skipNotice());

        return;
    }
    $mariadb = MariaDbTestDatabase::create();
    $pdo = $mariadb->getPdo();
    invMysqlSchema($pdo);
    $pdo->exec('CREATE TABLE inv_dl (id INT UNSIGNED NOT NULL PRIMARY KEY, v INT NOT NULL) ENGINE=InnoDB');
    $pdo->exec('INSERT INTO inv_dl (id, v) VALUES ' . implode(', ', array_map(static fn (int $i): string => "({$i}, 0)", range(1, 600))));
    $orderId = invOrder(invDatabase(null, $pdo), ['status' => 'pending', 'paid_at' => null]);
    $payments = new \CMS\Services\Payments\PaymentService(
        $mariadb,
        new \CMS\Services\Payments\PaymentSettings(['stripe_enabled' => '1', 'test_mode' => '0', 'stripe_secret_live' => 'sk_live_abcdefghijklmnop']),
        [],
        static fn (): int => strtotime('2026-11-15 10:00:00'),
        static fn (int $userId, int $planId, string $cycle): bool => (bool) $mariadb->insert('user_subscriptions', ['user_id' => $userId, 'plan_id' => $planId, 'status' => 'active'])
    );
    $sync = sys_get_temp_dir() . '/cms-inv-dl-' . bin2hex(random_bytes(4));
    $swallowed = [];
    // Ein Folgeschritt, der wie InvoiceHooks::guard() jeden Fehler fängt, verliert einen Deadlock gegen eine zweite Verbindung,
    // die mehr Zeilen hält (der Server wählt die leichtere Transaktion als Opfer: die des Webhooks).
    $listener = static function () use ($pdo, $sync, $mariadb, &$swallowed): void {
        $code = '$p = new PDO("mysql:host=" . getenv("CMS_TEST_DB_HOST") . ";dbname=' . $mariadb->databaseName . '", getenv("CMS_TEST_DB_USER"), (string) getenv("CMS_TEST_DB_PASS"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);'
            . '$p->beginTransaction(); $p->exec("UPDATE inv_dl SET v = 1 WHERE id >= 2"); touch("' . $sync . '-b");'
            . '$t = microtime(true) + 10; while (!is_file("' . $sync . '-a") && microtime(true) < $t) { usleep(1000); } usleep(200000);'
            . 'try { $p->exec("UPDATE inv_dl SET v = 2 WHERE id = 1"); $p->commit(); echo "partner-commit"; } catch (Throwable $e) { echo "partner-" . $e->getCode(); }';
        $proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        try {
            $pdo->exec('UPDATE inv_dl SET v = 3 WHERE id = 1');
            $t = microtime(true) + 10;
            while (!is_file($sync . '-b') && microtime(true) < $t) {
                usleep(1000);
            }
            touch($sync . '-a');
            $pdo->exec('UPDATE inv_dl SET v = 3 WHERE id = 2');
        } catch (\PDOException $e) {
            $swallowed[] = (int) ($e->errorInfo[1] ?? 0);
        }
        $swallowed[] = trim((string) stream_get_contents($pipes[1]));
        proc_close($proc);
    };
    Hooks::addAction('cms_payment_succeeded', $listener, 1);
    $status = $payments->receive('stripe', ['event_id' => 'evt_dl', 'type' => 'checkout.session.completed', 'kind' => 'paid', 'order_id' => $orderId, 'payment_ref' => 'pi_dl',
        'checkout_id' => '', 'subscription_id' => '', 'amount_cents' => 11900, 'currency' => 'EUR', 'period_end' => null]);
    Hooks::removeAction('cms_payment_succeeded', $listener, 1);
    @unlink($sync . '-a');
    @unlink($sync . '-b');
    T::same([1213, 'partner-commit'], $swallowed, 'Folgeschritt verliert den Deadlock und fängt ihn; die zweite Verbindung gelingt');
    T::same('error', $status, 'Ereignis endet als interner Fehler (Antwort 500, der Anbieter wiederholt), nicht als „processed“');
    T::same(['pending', 0, 0], [
        (string) $pdo->query("SELECT status FROM cms_orders WHERE id = {$orderId}")->fetchColumn(),
        (int) $pdo->query('SELECT COUNT(*) FROM cms_user_subscriptions')->fetchColumn(),
        (int) $pdo->query('SELECT COUNT(*) FROM cms_payment_events')->fetchColumn(),
    ], 'Bestellung bleibt offen, kein Abo, kein Ereigniseintrag: die Wiederholung verarbeitet die Zahlung neu');
    $retry = $payments->receive('stripe', ['event_id' => 'evt_dl', 'type' => 'checkout.session.completed', 'kind' => 'paid', 'order_id' => $orderId, 'payment_ref' => 'pi_dl',
        'checkout_id' => '', 'subscription_id' => '', 'amount_cents' => 11900, 'currency' => 'EUR', 'period_end' => null]);
    T::same(['processed', 'paid'], [$retry, (string) $pdo->query("SELECT status FROM cms_orders WHERE id = {$orderId}")->fetchColumn()], 'Wiederholung des Anbieters: bezahlt');
    $mariadb->dispose();
});

T::run('Pflichtangaben § 14 UStG im PDF (Text-Ebene des Renderers)', static function (): void {
    $f = invFixture();
    $invoice = $f['service']->createForOrder(invOrder($f['db'], ['order_number' => 'ORD-PFLICHT']))['invoice'] ?? [];
    $text = invText((string) ($f['html'][0] ?? ''));
    $expected = [
        'Name des Leistenden' => 'Muster Software GmbH',
        'Anschrift des Leistenden' => 'Hauptstraße 1',
        'PLZ/Ort des Leistenden' => '79098 Freiburg',
        'Name des Empfängers' => 'Erika Mustermann',
        'Firma des Empfängers' => 'Beispiel AG',
        'Anschrift des Empfängers' => 'Kundenweg 5',
        'PLZ/Ort des Empfängers' => '10115 Berlin',
        'Steuernummer' => 'Steuernummer: 06/123/45678',
        'USt-IdNr.' => 'USt-IdNr.: DE123456789',
        'Ausstellungsdatum' => 'Rechnungsdatum: 15.11.2026',
        'Rechnungsnummer' => 'Rechnungsnummer: RE-2026-00001',
        'Leistungszeitraum' => 'Leistungszeitraum: 14.11.2026 – 13.12.2026',
        'Art der Leistung' => 'Abonnement „Pro“ – monatlich',
        'Entgelt nach Steuersatz' => 'Nettobetrag (19 %): 100,00 €',
        'Steuersatz und -betrag' => 'Umsatzsteuer 19 %: 19,00 €',
        'Gesamtbetrag' => 'Gesamtbetrag: 119,00 €',
        'Bestellnummer' => 'ORD-PFLICHT',
    ];
    foreach ($expected as $label => $needle) {
        T::check(str_contains($text, $needle), 'PDF-Text enthält ' . $label, $needle);
    }
    T::check((bool) preg_match('/Pos\..*Leistung.*Menge.*\n?\s*1 Abonnement „Pro“ – monatlich 1 /u', $text), 'Menge der Leistung (Pos. 1, Menge 1)');
    T::same([], I::missingMandatoryFields($invoice['snapshot'] ?? []), 'Snapshot vollständig');
    T::check(!str_contains((string) ($f['html'][0] ?? ''), '<script') && !preg_match('/\son[a-z]+=/i', (string) ($f['html'][0] ?? '')), 'PDF-HTML ohne Skripte');

    $evil = invFixture(['sender_name' => 'Böse <script>alert(1)</script> GmbH'] + INV_SELLER);
    $evil['service']->createForOrder(invOrder($evil['db'], ['company' => '<img src=x onerror=alert(1)>']));
    T::check(!str_contains((string) $evil['html'][0], '<script>') && !str_contains((string) $evil['html'][0], '<img'), 'Werte im PDF-HTML escaped');

    // Ohne Steuernummer und USt-IdNr.: keine Rechnung, keine Nummer verbraucht.
    $g = invFixture(['tax_number' => '', 'vat_id' => ''] + INV_SELLER);
    $missing = $g['service']->createForOrder(invOrder($g['db']));
    T::check(empty($missing['success']) && in_array('Steuernummer oder USt-IdNr. des Leistenden', $missing['missing'] ?? [], true), 'fehlende Steuernummer/USt-IdNr. verhindert die Rechnung');
    T::same(0, (int) $g['db']->get_var('SELECT COUNT(*) FROM cms_invoice_sequences'), '…ohne eine Nummer zu verbrauchen');
    $g['settings']['tax_number'] = '06/123/45678';
    T::same('RE-2026-00001', $g['service']->createForOrder(invOrder($g['db']))['invoice']['invoice_number'] ?? '', 'nach Ergänzung: erste Nummer');
    $noAddress = invFixture(['sender_street' => ''] + INV_SELLER);
    T::check(in_array('Straße des Leistenden', $noAddress['service']->createForOrder(invOrder($noAddress['db']))['missing'] ?? [], true), 'fehlende Anschrift des Leistenden verhindert die Rechnung');

    // Kleinbetragsrechnung (§ 33 UStDV): bis 250 € brutto ohne Empfängeranschrift erlaubt, darüber nicht.
    $h = invFixture();
    $small = $h['service']->createForOrder(invOrder($h['db'], ['street' => '', 'zip' => '', 'city' => '', 'amount' => 10, 'tax_amount' => 1.90, 'total_amount' => 11.90]));
    T::check(!empty($small['success']) && !empty($small['invoice']['snapshot']['small_amount']), 'Kleinbetragsrechnung ohne Empfängeranschrift');
    T::check(str_contains(invText((string) $h['html'][0]), 'Kleinbetragsrechnung (§ 33 UStDV).'), 'Hinweis Kleinbetragsrechnung im PDF');
    $large = $h['service']->createForOrder(invOrder($h['db'], ['street' => '', 'zip' => '', 'city' => '', 'amount' => 300, 'tax_amount' => 57, 'total_amount' => 357]));
    T::check(empty($large['success']) && in_array('Straße des Leistungsempfängers', $large['missing'] ?? [], true), 'über 250 €: Empfängeranschrift Pflicht');

    // 0 % in Regelbesteuerung: Hinweis auf die Steuerbefreiung Pflicht.
    $z = invFixture();
    $zero = $z['service']->createForOrder(invOrder($z['db'], ['tax_amount' => 0, 'total_amount' => 100]));
    T::check(empty($zero['success']) && in_array('Hinweis auf die Steuerbefreiung', $zero['missing'] ?? [], true), '0 % ohne Befreiungshinweis: keine Rechnung');
    $z['settings']['exempt_note'] = 'Steuerfreie Leistung nach § 4 Nr. 21 UStG.';
    T::check(!empty($z['service']->createForOrder(invOrder($z['db'], ['tax_amount' => 0, 'total_amount' => 100]))['success'])
        && str_contains(invText((string) $z['html'][0]), 'Steuerfreie Leistung nach § 4 Nr. 21 UStG.'), '0 % mit Befreiungshinweis im PDF');
});

T::run('Kleinunternehmer (§ 19 UStG) und Reverse Charge', static function (): void {
    $k = invFixture(['tax_mode' => I::TAX_SMALL_BUSINESS, 'vat_id' => ''] + INV_SELLER);
    $invoice = $k['service']->createForOrder(invOrder($k['db'], ['amount' => 50, 'tax_amount' => 0, 'total_amount' => 50]))['invoice'] ?? [];
    $text = invText((string) $k['html'][0]);
    T::same([50.0, 0.0, 50.0, 'small_business'], [$invoice['net_total'] ?? null, $invoice['tax_total'] ?? null, $invoice['gross_total'] ?? null, $invoice['tax_mode'] ?? null], '§ 19: keine Umsatzsteuer');
    T::check(str_contains($text, I::SMALL_BUSINESS_NOTE), '§ 19: Hinweis im PDF');
    T::check(!str_contains($text, 'Umsatzsteuer 19 %') && str_contains($text, 'Umsatzsteuer: 0,00 €'), '§ 19: kein Steuersatz ausgewiesen');
    T::check(str_contains($text, 'Steuernummer: 06/123/45678'), '§ 19: Steuernummer trotzdem Pflicht und vorhanden');

    $r = invFixture();
    $rc = $r['service']->createForOrder(invOrder($r['db'], ['tax_amount' => 0, 'total_amount' => 100, 'country' => 'AT', 'contact_data' => json_encode(['vat_id' => 'ATU 12345678'])]));
    T::same('reverse_charge', $rc['invoice']['tax_mode'] ?? '', 'EU-Ausland mit USt-IdNr. und 0 %: Reverse Charge automatisch');
    $text = invText((string) $r['html'][0]);
    T::check(str_contains($text, I::REVERSE_CHARGE_NOTE), 'Reverse Charge: Hinweis im PDF');
    T::check(str_contains($text, 'USt-IdNr. Empfänger: ATU12345678'), 'Reverse Charge: USt-IdNr. des Empfängers im PDF');
    $without = $r['service']->createForOrder(invOrder($r['db'], ['tax_amount' => 0, 'total_amount' => 100]), ['tax_mode' => I::TAX_REVERSE_CHARGE]);
    T::check(empty($without['success']) && in_array('USt-IdNr. des Leistungsempfängers (Reverse Charge)', $without['missing'] ?? [], true), 'Reverse Charge ohne USt-IdNr. des Empfängers: keine Rechnung');
    $withTax = $r['service']->createForOrder(invOrder($r['db']), ['tax_mode' => I::TAX_REVERSE_CHARGE, 'customer_vat_id' => 'ATU12345678']);
    T::check(empty($withTax['success']), 'Reverse Charge mit berechneter Umsatzsteuer: keine Rechnung (manuell prüfen)');
});

T::run('Storno-Rechnung', static function (): void {
    $f = invFixture();
    $s = $f['service'];
    $orderId = invOrder($f['db']);
    $original = $s->createForOrder($orderId)['invoice'];
    $f['clock']['now'] = strtotime('2026-11-20 14:00:00');
    $result = $s->createCancellation((int) $original['id'], 'Doppelt bezahlt', 1);
    T::check(!empty($result['success']), 'Storno erstellt', (string) ($result['error'] ?? ''));
    $storno = $result['invoice'];
    T::same(['ST-2026-00001', 'cancellation', (int) $original['id']], [$storno['invoice_number'], $storno['type'], $storno['cancels_invoice_id']], 'eigene Nummer (eigener Kreis) und Verweis auf die Rechnung');
    T::same([-100.0, -19.0, -119.0], [$storno['net_total'], $storno['tax_total'], $storno['gross_total']], 'negative Beträge');
    T::same(['RE-2026-00001', '2026-11-15'], [$storno['snapshot']['cancels']['number'], $storno['snapshot']['cancels']['issued_at']], 'Snapshot verweist auf Nummer und Datum');
    $text = invText((string) $f['html'][1]);
    T::check(str_contains($text, 'Stornorechnung') && str_contains($text, 'storniert die Rechnung Nr. RE-2026-00001 vom 15.11.2026'), 'PDF: Stornorechnung mit Verweis');
    T::check(str_contains($text, 'Grund: Doppelt bezahlt') && str_contains($text, 'Gesamtbetrag: -119,00 €') && str_contains($text, 'Rechnungsdatum: 20.11.2026'), 'PDF: Grund, negativer Betrag, eigenes Datum');
    T::same([7, $orderId], [$storno['user_id'], $storno['order_id']], 'Storno gehört demselben Konto und derselben Bestellung');
    T::check(str_starts_with($f['mails'][1]['subject'] ?? '', 'Stornorechnung ST-2026-00001'), 'Storno per Mail');

    T::check(empty($s->createCancellation((int) $original['id'])['success']), 'zweites Storno derselben Rechnung abgelehnt');
    T::check(empty($s->createCancellation((int) $storno['id'])['success']), 'Storno einer Storno-Rechnung abgelehnt');
    T::check(empty($s->createCancellation(999)['success']), 'unbekannte Rechnung');
    $list = $s->listInvoices();
    T::check($list[1]['is_cancelled'] === true && $list[0]['type'] === 'cancellation', 'Liste kennzeichnet die stornierte Rechnung');
    T::same(['RE-2026-00001'], array_column($s->listInvoices(['q' => 'RE-']), 'invoice_number'), 'Suche nach Nummer');

    $correction = $s->createForOrder($orderId);
    T::check(empty($correction['existing']) && ($correction['invoice']['invoice_number'] ?? '') === 'RE-2026-00002', 'nach Storno: neue (korrigierte) Rechnung für die Bestellung');
    T::same([], $s->ordersWithoutInvoice(), 'keine bezahlte Bestellung ohne gültige Rechnung');
    $open = invOrder($f['db'], ['status' => 'completed']);
    T::same([$open], array_column($s->ordersWithoutInvoice(), 'id'), 'bezahlte Bestellung ohne Rechnung (z. B. Rechnungskauf) für das Admin-Formular');
    $f['settings']['cancellation_format'] = 'RE-{YYYY}-{NNNNN}';
    $shared = $s->createCancellation((int) $correction['invoice']['id']);
    T::same('RE-2026-00003', $shared['invoice']['invoice_number'] ?? '', 'gleiches Format = gemeinsamer Nummernkreis');
});

T::run('Download-Rechte, Sperrvermerk, Integrität', static function (): void {
    $f = invFixture();
    $s = $f['service'];
    $mine = $s->createForOrder(invOrder($f['db'], ['user_id' => 7]))['invoice'];
    $other = $s->createForOrder(invOrder($f['db'], ['user_id' => 8]))['invoice'];
    T::check($s->downloadFor((int) $mine['id'], 7, false) !== null, 'Eigentümer darf herunterladen');
    T::same('RE-2026-00001.pdf', $s->downloadFor((int) $mine['id'], 7, false)['filename'] ?? '', 'Dateiname = Rechnungsnummer');
    T::same(null, $s->downloadFor((int) $other['id'], 7, false), 'fremde Rechnung: kein Download');
    T::same(null, $s->downloadFor((int) $mine['id'], 0, false), 'ohne Konto: kein Download');
    T::same(null, $s->downloadFor(999, 7, false), 'unbekannte Rechnung');
    T::check($s->downloadFor((int) $other['id'], 1, true) !== null, 'Recht invoices.view: jede Rechnung');
    T::same(['RE-2026-00001'], array_column($s->listForUser(7), 'invoice_number'), 'Liste nur eigene Rechnungen');
    T::same([], $s->listForUser(0), 'ohne Konto: leere Liste');

    T::same(1, $s->restrictForUser(7), 'DSGVO-Löschung: Sperrvermerk statt Löschung');
    T::same(2, (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_invoices'), 'Rechnungen bleiben erhalten (Aufbewahrung)');
    T::check(is_file($f['dir'] . '/invoices/' . $mine['pdf_path']), 'PDF bleibt erhalten');
    T::same(null, $s->downloadFor((int) $mine['id'], 7, false), 'gesperrt: kein Download im Mitgliederbereich');
    T::same([], $s->listForUser(7), 'gesperrt: nicht in der Mitgliederliste');
    T::check($s->downloadFor((int) $mine['id'], 1, true) !== null, 'gesperrt: Admin mit invoices.view weiterhin');
    T::same(0, $s->restrictForUser(7), 'Sperrvermerk idempotent');

    file_put_contents($f['dir'] . '/invoices/' . $other['pdf_path'], 'X', FILE_APPEND);
    T::same(null, $s->downloadFor((int) $other['id'], 8, false), 'veränderte Datei (SHA-256 falsch): kein Download');
    foreach (['../../../etc/passwd', '2026/../../db.sqlite', '/etc/passwd', '2026/fehlt.pdf'] as $path) {
        $f['db']->execute('UPDATE cms_invoices SET pdf_path = ? WHERE id = ?', [$path, (int) $mine['id']]);
        T::same(null, $s->downloadFor((int) $mine['id'], 1, true), 'unsicherer oder fehlender Pfad abgelehnt: ' . $path);
    }
    T::check(!I::canAccess(['user_id' => 0, 'restricted_at' => ''], 0, false), 'Rechnung ohne Konto: nur mit invoices.view');
});

T::run('DSGVO-Auskunft, Datenschutztext, Webhook invoice.created', static function (): void {
    $f = invFixture();
    $s = $f['service'];
    $mine = $s->createForOrder(invOrder($f['db'], ['user_id' => 7]))['invoice'];
    $guest = $s->createForOrder(invOrder($f['db'], ['user_id' => null, 'email' => 'Gast@Kunde.example']))['invoice'];
    $s->createForOrder(invOrder($f['db'], ['user_id' => 8, 'email' => 'fremd@kunde.example']));
    $s->restrictForUser(7);
    $export = $s->exportForPrivacy(7, '');
    T::same([(string) $mine['invoice_number']], array_column($export, 'invoice_number'), 'Auskunft enthält auch gesperrte Rechnungen des Kontos');
    T::check(isset($export[0]['snapshot']['customer']) && !isset($export[0]['pdf_path']), 'Auskunft mit Rechnungsdaten, ohne Speicherpfad');
    T::same([(string) $guest['invoice_number']], array_column($s->exportForPrivacy(0, 'gast@kunde.example'), 'invoice_number'), 'Gastbestellung über die E-Mail (ohne Groß-/Kleinschreibung)');
    T::same([], $s->exportForPrivacy(0, ''), 'ohne Konto und E-Mail: nichts');
    T::same([], $s->exportForPrivacy(9, 'niemand@kunde.example'), 'keine fremden Rechnungen');
    $doc = \CMS\Services\Payments\InvoicePrivacy::document(7, '', $export);
    T::check(str_contains((string) $doc['retention_notice'], '§ 147 AO'), 'Auskunft nennt die Aufbewahrungspflicht');
    foreach (['../x.json', 'invoices-20261115-120000-abc.json', 'invoices-20261115-120000-0123456789ab.json/../../x'] as $bad) {
        T::same(null, \CMS\Services\Payments\InvoicePrivacy::exportPath($bad), 'Export-Download: unsicherer Name abgelehnt (' . $bad . ')');
    }
    $exportDir = \CMS\Services\PrivateStorageService::getInstance()->path(\CMS\Services\Payments\InvoicePrivacy::EXPORT_AREA);
    file_put_contents($exportDir . 'notiz.json', '{}');
    file_put_contents($exportDir . 'invoices-20261115-120000-0123456789ab.json', '{}');
    T::same(null, \CMS\Services\Payments\InvoicePrivacy::exportPath('notiz.json'), 'Export-Download: nur Dateien nach dem Namensmuster');
    T::check(\CMS\Services\Payments\InvoicePrivacy::exportPath('invoices-20261115-120000-0123456789ab.json') !== null, 'Export-Download: gültiger Name');
    T::same(['invoices-20261115-120000-0123456789ab.json'], array_column(\CMS\Services\Payments\InvoicePrivacy::listExports(), 'name'), 'Liste zeigt nur Exporte');
    $hooks = invSource('core/Services/FeatureHooks/InvoiceHooks.php');
    T::check(str_contains($hooks, "addAction('dsgvo_export_data'") && str_contains($hooks, "addFilter('cms_member_export_data'"), 'Auskunft an DSGVO-Anfrage und Selbstauskunft angebunden');
    T::check(str_contains(invSource('admin/modules/legal/LegalSitesModule.php'), '§ 147 AO, § 14b UStG, § 257 HGB'), 'Datenschutz-Vorlage nennt die Aufbewahrung der Rechnungen');
    T::check(str_contains(invSource('core/Services/Webhooks/WebhookService.php'), "'invoice.created' => 'Rechnung erstellt'")
        && str_contains(invSource('core/Services/FeatureHooks/WebhookHooks.php'), "self::dispatch('invoice.created'"), 'Webhook-Ereignis invoice.created');
});

T::run('Hooks aus Bereich 5a, Menü, Aufbewahrung', static function (): void {
    $f = invFixture();
    I::setInstance($f['service']);
    InvoiceHooks::register();
    $orderId = invOrder($f['db'], ['user_id' => 11]);
    Hooks::doAction('cms_payment_succeeded', $orderId, 'stripe', ['id' => 'evt_1']);
    T::same(1, (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_invoices WHERE order_id = ?', [$orderId]), 'cms_payment_succeeded erzeugt die Rechnung');
    Hooks::doAction('cms_payment_succeeded', $orderId, 'stripe', ['id' => 'evt_1']);
    T::same(1, (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_invoices WHERE order_id = ?', [$orderId]), 'wiederholtes Ereignis: keine zweite Rechnung');

    $renewal = invOrder($f['db'], ['user_id' => 11, 'billing_cycle' => 'yearly', 'amount' => 1000, 'tax_amount' => 190, 'total_amount' => 1190, 'paid_at' => '2026-11-15 03:00:00']);
    Hooks::doAction('cms_subscription_renewed', 3, 11, $renewal, strtotime('2027-11-15 03:00:00'));
    $row = $f['db']->get_row('SELECT * FROM cms_invoices WHERE order_id = ?', [$renewal]);
    T::same(['2026-11-15', '2027-11-14', '1190'], [(string) ($row->service_period_start ?? ''), (string) ($row->service_period_end ?? ''), (string) (int) ($row->gross_total ?? 0)], 'cms_subscription_renewed: Rechnung mit Leistungszeitraum der Verlängerung');

    // Audit 4.2.0 (TMP-AP08-2): Testkäufe verbrauchen keine Nummer im fortlaufenden Kreis.
    $sequence = (string) $f['db']->get_var('SELECT next_number FROM cms_invoice_sequences ORDER BY sequence_key LIMIT 1');
    $testOrder = invOrder($f['db'], ['user_id' => 11]);
    Hooks::doAction('cms_payment_succeeded', $testOrder, 'stripe', ['id' => 'evt_t', 'test_mode' => true]);
    T::same(0, (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_invoices WHERE order_id = ?', [$testOrder]), 'Zahlung im Testmodus: keine automatische Rechnung');
    $testRenewal = invOrder($f['db'], ['user_id' => 11, 'paid_at' => '2026-11-15 03:00:00']);
    Hooks::doAction('cms_subscription_renewed', 3, 11, $testRenewal, strtotime('2026-12-15 03:00:00'), true);
    T::same(0, (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_invoices WHERE order_id = ?', [$testRenewal]), 'Verlängerung im Testmodus: keine automatische Rechnung');
    T::same($sequence, (string) $f['db']->get_var('SELECT next_number FROM cms_invoice_sequences ORDER BY sequence_key LIMIT 1'), 'Nummernkreis unverändert');
    $liveOrder = invOrder($f['db'], ['user_id' => 13]);
    Hooks::doAction('cms_payment_succeeded', $liveOrder, 'stripe', ['id' => 'evt_l', 'test_mode' => false]);
    T::same(1, (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_invoices WHERE order_id = ?', [$liveOrder]), 'Zahlung im Live-Modus: Rechnung wie bisher');

    $f['settings']['auto_create'] = '0';
    $manual = invOrder($f['db']);
    Hooks::doAction('cms_payment_succeeded', $manual, 'mollie', []);
    T::same(0, (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_invoices WHERE order_id = ?', [$manual]), 'Automatik abgeschaltet: keine Rechnung');
    Hooks::doAction('cms_payment_succeeded', 0, 'stripe', []);
    T::check(true, 'ungültige Bestellung im Hook wirft nicht');

    Hooks::doAction('dsgvo_delete_data', 11, 'x@example.org');
    T::same(2, (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_invoices WHERE user_id = 11 AND restricted_at IS NOT NULL'), 'dsgvo_delete_data: Sperrvermerk, keine Löschung');
    $f['service']->createForOrder($other = invOrder($f['db'], ['user_id' => 12]));
    Hooks::doAction('cms_user_deleted', 12);
    T::same(1, (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_invoices WHERE user_id = 12 AND restricted_at IS NOT NULL'), 'cms_user_deleted (Konto gelöscht): Sperrvermerk');

    $items = InvoiceHooks::addMemberMenuItem([['slug' => 'subscription', 'label' => 'Abo', 'url' => '/member/subscription']]);
    T::same(['invoices', 'subscription', '/member/subscription/invoices'], [$items[1]['slug'] ?? '', $items[1]['parent_slug'] ?? '', $items[1]['url'] ?? ''], 'Menü: „Rechnungen“ unter „Abo & Bestellungen“');
    T::same(1, count(InvoiceHooks::addMemberMenuItem([['slug' => 'profile']])), 'ohne Abo-Bereich kein Menüpunkt');

    InvoiceHooks::registerRetentionRule();
    $rules = (new ReflectionProperty(\CMS\Services\DataRetentionService::class, 'registeredRules'))->getValue();
    $rule = $rules[InvoiceHooks::RETENTION_RULE] ?? null;
    T::check($rule instanceof \CMS\Services\Retention\RetentionRule && $rule->days() === 0 && $rule->prune() === 0, 'Aufbewahrungsregel registriert: Frist 0 = nie automatisch löschen');
    $f['clock']['now'] = strtotime('2034-12-31 23:00:00');
    T::same(0, $f['service']->countBeyondRetention(), 'Frist (Ausstellungsjahr 2026) läuft bis 31.12.2034');
    $f['clock']['now'] = strtotime('2035-01-01 00:00:00');
    T::check($f['service']->countBeyondRetention() > 0, 'ab 2035 nur gezählt (keine automatische Löschung)');
    T::check((int) $f['db']->get_var('SELECT COUNT(*) FROM cms_invoices') > 0, 'und nichts gelöscht');
    I::setInstance(null);
});

T::run('Einstellungen und Rückgriff auf das Rechtstexte-Profil', static function (): void {
    $legal = [
        'legal_profile_entity_type' => 'company', 'legal_profile_company_name' => 'Profil Media', 'legal_profile_legal_form' => 'GmbH',
        'legal_profile_street' => 'Profilweg 2', 'legal_profile_postal_code' => '80331', 'legal_profile_city' => 'München',
        'legal_profile_country' => 'Deutschland', 'legal_profile_email' => 'info@profil.example', 'legal_profile_vat_id' => 'DE999999999',
        'legal_profile_register_court' => 'Amtsgericht München', 'legal_profile_register_number' => 'HRB 1', 'legal_profile_managing_director' => 'Max Profil',
    ];
    $f = invFixture(['sender_city' => 'Augsburg'], $legal);
    $seller = $f['service']->seller();
    T::same(['Profil Media GmbH', 'Profilweg 2', 'Augsburg', 'DE999999999', 'Amtsgericht München HRB 1'], [$seller['data']['name'], $seller['data']['street'], $seller['data']['city'], $seller['data']['vat_id'], $seller['data']['register']], 'leere Felder aus dem Rechtstexte-Profil, eigene Werte haben Vorrang');
    T::same(['legal_profile', 'invoices', ''], [$seller['sources']['name'], $seller['sources']['city'], $seller['sources']['tax_number']], 'Herkunft je Feld');
    $invoice = $f['service']->createForOrder(invOrder($f['db']))['invoice'] ?? [];
    T::same('RE-2026-00001', $invoice['invoice_number'] ?? '', 'Rechnung allein mit Profildaten (USt-IdNr. aus dem Profil)');
    T::check(str_contains(invText((string) $f['html'][0]), 'Geschäftsführung: Max Profil · Amtsgericht München HRB 1'), 'Registerangaben im Fuß');

    $s = $f['service'];
    T::check(empty($s->saveSettings(['number_format' => 'RE-{YYYY}', 'cancellation_format' => I::DEFAULT_CANCELLATION_FORMAT, 'tax_mode' => 'standard'])['success']), 'Format ohne Zähler abgelehnt');
    T::check(empty($s->saveSettings(['number_format' => I::DEFAULT_NUMBER_FORMAT, 'cancellation_format' => I::DEFAULT_CANCELLATION_FORMAT, 'tax_mode' => 'erfunden'])['success']), 'unbekannter Steuermodus abgelehnt');
    T::check(empty($s->saveSettings(['number_format' => I::DEFAULT_NUMBER_FORMAT, 'cancellation_format' => I::DEFAULT_CANCELLATION_FORMAT, 'tax_mode' => 'standard', 'iban' => 'kaputt'])['success']), 'ungültige IBAN abgelehnt');
    $saved = $s->saveSettings(['number_format' => 'INV-{YYYY}-{NNNNNN}', 'cancellation_format' => 'CN-{YYYY}-{NNNNNN}', 'tax_mode' => 'small_business',
        'sender_name' => ' <b>Neu</b> GmbH ', 'iban' => 'DE89 3704 0044 0532 0130 00', 'vat_id' => 'de 123 456 789', 'auto_create' => '1', 'start_number' => '-5']);
    T::check(!empty($saved['success']), 'gültige Einstellungen gespeichert');
    $settings = $s->settings();
    T::same(['INV-{YYYY}-{NNNNNN}', 'small_business', 'Neu GmbH', 'DE89370400440532013000', 'DE123456789', '1', '0', '1'],
        [$settings['number_format'], $settings['tax_mode'], $settings['sender_name'], $settings['iban'], $settings['vat_id'], $settings['auto_create'], $settings['send_mail'], $settings['start_number']], 'bereinigt (Tags, Leerzeichen, Großschrift, Startnummer ≥ 1)');
    $f['settings']['number_format'] = 'kaputt';
    T::same(I::DEFAULT_NUMBER_FORMAT, $s->settings()['number_format'], 'ungültiges gespeichertes Format → Standard');
});

T::run('Dompdf (echtes PDF, falls verfügbar)', static function (): void {
    if (!is_file(ABSPATH . 'assets/dompdf/src/Dompdf.php')) {
        T::info('Dompdf nicht gebündelt – übersprungen');

        return;
    }
    try {
        $pdf = \CMS\Services\PdfService::getInstance();
        if (!$pdf->isAvailable()) {
            T::info('Dompdf nicht ladbar – übersprungen');

            return;
        }
        $f = invFixture();
        $f['service']->createForOrder(invOrder($f['db']));
        $bytes = $pdf->generateFromHtml((string) $f['html'][0]);
        T::check(str_starts_with($bytes, '%PDF-') && strlen($bytes) > 1000 && str_contains($bytes, '%%EOF'), 'Dompdf rendert das Rechnungs-HTML', (string) strlen($bytes));

        // W4.2: Ein überlanges Wort (Firmenname, Paketname, Bestellnummer, Fußnote) bricht um, statt über den Seitenrand zu laufen; Beträge bleiben ganz.
        $word = str_repeat('Donaudampfschifffahrt', 8);
        $f = invFixture(['footer_note' => 'Hinweis ' . $word] + INV_SELLER);
        $f['db']->execute('UPDATE cms_subscription_plans SET name = ? WHERE id = 1', [$word]);
        $f['service']->createForOrder(invOrder($f['db'], ['company' => $word . ' GmbH', 'order_number' => substr(str_repeat('ORDLANG', 9), 0, 60)]));
        $fontCache = sys_get_temp_dir() . '/cms-test-dompdf-' . getmypid();
        @mkdir($fontCache, 0700, true);
        $measure = static function (string $html) use ($fontCache): array {
            $dompdf = new \Dompdf\Dompdf(['defaultFont' => 'DejaVu Sans', 'fontCache' => $fontCache, 'tempDir' => $fontCache]);
            $dompdf->loadHtml($html);
            $dompdf->setPaper('A4');
            $right = 0.0;
            $texts = [];
            $dompdf->setCallbacks([['event' => 'end_frame', 'f' => static function ($frame) use (&$right, &$texts): void {
                if ($frame->get_node()->nodeName !== '#text') {
                    return;
                }
                [$x] = $frame->get_position();
                $right = max($right, (float) $x + (float) $frame->get_margin_width());
                $texts[] = $frame->get_text();
            }]]);
            $dompdf->render();

            return [$right, $dompdf->getCanvas()->get_width(), $texts];
        };
        $html = (string) $f['html'][0];
        [$right, $width, $texts] = $measure($html);
        T::check($right > 0 && $right <= $width, 'langes Wort bleibt innerhalb der Seite', round($right, 1) . ' / ' . round($width, 1));
        $cells = array_map('trim', $texts);
        T::check(in_array('119,00 €', $cells, true) && in_array('100,00 €', $cells, true), 'Beträge einzeilig (nicht umbrochen)', implode('|', array_slice($cells, -30)));
        [$rightOld] = $measure(str_replace('td,p{overflow-wrap:anywhere}', '', $html));
        T::check($rightOld > $width, 'Gegenprobe: ohne Umbruch-Regel läuft das Wort über den Rand', round($rightOld, 1) . ' / ' . round($width, 1));
    } catch (\Throwable $e) {
        T::info('Dompdf-Rendering im Test nicht möglich: ' . $e->getMessage());
    }
});

T::run('B46-01: Aufbewahrung acht statt zehn Jahre, an jeder Stelle', static function (): void {
    T::same(8, I::RETENTION_YEARS, 'Frist');
    foreach (['core/Services/Payments/InvoiceService.php', 'core/Services/Payments/InvoicePrivacy.php', 'core/Services/FeatureHooks/InvoiceHooks.php', 'admin/views/subscriptions/invoices.php'] as $file) {
        T::check(preg_match('/(?:\b10|zehn)[ -]?(?:Jahre|jähr)/u', str_replace('acht statt zehn Jahre', '', invSource($file))) !== 1, $file . ' nennt keine zehn Jahre');
    }
    T::check(str_contains((string) \CMS\Services\Payments\InvoicePrivacy::document(7, '', [])['retention_notice'], 'acht Jahre'), 'Auskunft');
    T::check(str_contains(invSource('admin/modules/legal/LegalSitesModule.php'), '§ 257 HGB) acht Jahre ab Ende des Kalenderjahres'), 'Vorlage der Datenschutzerklärung');
    foreach (['de' => '8 Jahre', 'en' => '8 years'] as $locale => $term) {
        foreach (['member.invoices.retention_hint', 'retention.rule.invoices.archive_desc'] as $key) {
            T::check(preg_match('/^  "' . preg_quote($key, '/') . '": ".*' . $term . '/m', invSource('lang/' . $locale . '.yaml')) === 1, $locale . ': ' . $key);
        }
    }
});

T::run('T460-82: USt-IdNr. aus dem Bestellablauf und Hinweis zur Befreiung (B46-04, D46-17)', static function (): void {
    $note = 'Steuerfreie Leistung nach § 4 Nr. 21 UStG';
    $austria = ['country' => 'AT', 'amount' => 100, 'tax_amount' => 0, 'total_amount' => 100];
    $checkout = $austria + ['contact_data' => json_encode(['customer_type' => 'business', 'vat_id' => 'ATU12345678'])];
    $issue = static function (array $settings, array $order, array $options = []): array {
        $f = invFixture($settings + INV_SELLER);

        return [$f['service']->createForOrder(invOrder($f['db'], $order), $options)['invoice'] ?? [], $f];
    };
    [$invoice, $f] = $issue(['exempt_note' => $note], $checkout);
    T::same([I::TAX_STANDARD, $note, 'ATU12345678'], [$invoice['tax_mode'] ?? null, $invoice['snapshot']['tax_note'] ?? null, $invoice['snapshot']['customer']['vat_id'] ?? null], 'Befreiung bleibt, die Nummer steht auf der Rechnung');
    T::check(str_contains(invText((string) $f['html'][0]), $note) && !str_contains(invText((string) $f['html'][0]), 'Reverse Charge'), 'PDF nennt die Befreiung, nicht Reverse Charge');
    T::same(I::TAX_REVERSE_CHARGE, $issue([], $checkout)[0]['tax_mode'] ?? null, 'ohne Hinweis zur Befreiung: Reverse Charge wie bisher');
    T::same(I::TAX_REVERSE_CHARGE, $issue(['exempt_note' => $note], $checkout, ['customer_vat_id' => 'ATU12345678'])[0]['tax_mode'] ?? null, 'Eingabe der Verwaltung wirkt wie in 4.5.4');
    T::same(I::TAX_REVERSE_CHARGE, $issue(['exempt_note' => $note], $austria, ['customer_vat_id' => 'ATU12345678'])[0]['tax_mode'] ?? null, 'auch ohne Angabe des Kunden');
    T::same(I::TAX_REVERSE_CHARGE, $issue(['exempt_note' => $note], $austria + ['contact_data' => json_encode(['ust_id' => 'ATU12345678'])])[0]['tax_mode'] ?? null, 'Bestellung eines Plugins ohne Kundentyp: wie in 4.5.4');
    T::same(I::TAX_STANDARD, $issue([], ['country' => 'AT', 'contact_data' => $checkout['contact_data']])[0]['tax_mode'] ?? null, 'mit Steuer: Regelbesteuerung');
});

T::run('T460-84: Reverse Charge ohne eigene USt-IdNr. (B46-02)', static function (): void {
    $seller = array_diff_key(INV_SELLER, ['vat_id' => 0]);
    $f = invFixture($seller);
    T::same(false, $f['service']->needsOwnVatIdHint(), 'kein Reverse Charge: kein Hinweis');
    $order = ['country' => 'AT', 'amount' => 100, 'tax_amount' => 0, 'total_amount' => 100];
    $invoice = $f['service']->createForOrder(invOrder($f['db'], $order), ['customer_vat_id' => 'ATU12345678'])['invoice'] ?? [];
    T::same('RE-2026-00001', $invoice['invoice_number'] ?? null, 'die Rechnung entsteht wie in 4.5.4');
    T::check(str_contains(invText((string) $f['html'][0]), 'Steuerschuldnerschaft') && !str_contains((string) $f['html'][0], 'eigene USt-IdNr'), 'das PDF bleibt ohne Hinweis');
    T::same([true, true], [I::lacksOwnVatId($invoice['snapshot'] ?? []), $f['service']->needsOwnVatIdHint()], 'die Verwaltung weist darauf hin');
    $f['settings']['vat_id'] = 'DE123456789';
    T::same(false, $f['service']->needsOwnVatIdHint(), 'mit USt-IdNr. verschwindet der Hinweis');
    T::same([true, false, true], [invFixture($seller + ['tax_mode' => I::TAX_REVERSE_CHARGE])['service']->needsOwnVatIdHint(), invFixture(INV_SELLER + ['tax_mode' => I::TAX_REVERSE_CHARGE])['service']->needsOwnVatIdHint(),
        !I::lacksOwnVatId(['tax_mode' => I::TAX_STANDARD, 'seller' => []])], 'eingestellter Steuermodus, Nummer vorhanden, Regelbesteuerung');
    $view = invSource('admin/views/subscriptions/invoices.php');
    T::check(str_contains($view, "\$invData['own_vat_id_hint']") && str_contains(invSource('admin/invoices.php'), 'InvoiceService::lacksOwnVatId('), 'Hinweis auf der Seite und nach dem Erstellen');
});

T::run('Rechte je Aktion über HTTP: invoices.view nur lesend, invoices.manage, manage_settings (Audit 4.3.6 ACCESS-06)', static function (): void {
    if (!LiveSite::configured()) {
        T::info(LiveSite::skipNotice());

        return;
    }
    $site = LiveSite::start('invoices');
    $setting = static fn (): string => (string) $site->pdo()->query("SELECT option_value FROM cms_settings WHERE option_name = 'invoices.number_format'")->fetchColumn();
    $settingsPost = static fn (string $token, string $format): array => [
        'csrf_token' => $token, 'action' => 'settings', 'number_format' => $format, 'cancellation_format' => 'ST-{YYYY}-{NNNNN}',
        'tax_mode' => 'standard', 'start_number' => '1', 'auto_create' => '1',
    ];
    // Flash-Meldung nach dem POST (Weiterleitung 303 auf /admin/invoices).
    $post = static function (string $jar, array $fields) use ($site): string {
        $result = $site->request('/admin/invoices', $jar, $fields);
        if ($result['status'] !== 303) {
            return 'HTTP ' . $result['status'];
        }
        $page = $site->request('/admin/invoices', $jar);

        return preg_match('/<div class="alert[^"]*"[^>]*role="alert"[^>]*>(.*?)<\/div>/s', $page['body'], $m) === 1 || preg_match('/class="alert alert-(?:danger|success)[^"]*"[^>]*>(.*?)<\/div>/s', $page['body'], $m) === 1
            ? trim((string) preg_replace('/\s+/', ' ', strip_tags($m[1])))
            : '';
    };

    // Administrator: alles erlaubt.
    $admin = $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    T::check($admin !== null, 'Administrator angemeldet');
    $page = $site->request('/admin/invoices', $admin);
    T::same(200, $page['status'], 'Admin: Seite');
    foreach (['settings', 'create'] as $action) {
        T::check(str_contains($page['body'], 'name="action" value="' . $action . '"'), 'Admin: Formular ' . $action);
    }
    $message = $post($admin, $settingsPost(LiveSite::csrfToken($page['body'], 'method="post" action="/admin/invoices"'), 'RE-{YYYY}-{NNNNN}'));
    T::check(str_contains($message, 'gespeichert'), 'Admin: Einstellungen gespeichert', $message);
    T::same('RE-{YYYY}-{NNNNN}', $setting(), 'Admin: Nummernkreis gesetzt');

    // Delegierte Rolle (Redakteur) mit invoices.view. Tokens der Seite holen, solange die Schreibrechte noch bestehen
    // (wie eine geöffnete Seite vor dem Entzug); danach ohne Schreibrechte absenden.
    $site->createUser('buchhaltung', 'Buchhaltung-Passwort-2026!', 'editor');
    $site->grant('editor', 'invoices.view');
    $site->grant('editor', 'invoices.manage');
    $site->grant('editor', 'manage_settings');
    $jar = $site->login('buchhaltung', 'Buchhaltung-Passwort-2026!');
    T::check($jar !== null, 'Redakteur angemeldet');
    $tokens = [];
    for ($i = 0; $i < 6; $i++) {
        $tokens[] = LiveSite::csrfToken($site->request('/admin/invoices', $jar)['body'], 'method="post" action="/admin/invoices"');
    }
    T::check(!in_array('', $tokens, true), 'Tokens der Seite (Schreibrechte noch erteilt)');
    $site->grant('editor', 'invoices.manage', false);
    $site->grant('editor', 'manage_settings', false);

    $view = $site->request('/admin/invoices', $jar);
    T::same(200, $view['status'], 'invoices.view: Seite öffnet (delegiert)');
    foreach (['settings', 'create', 'cancel', 'resend'] as $action) {
        T::check(!str_contains($view['body'], 'name="action" value="' . $action . '"'), 'invoices.view: kein Formular ' . $action);
    }
    T::check(str_contains($view['body'], 'invoices.manage') && str_contains($view['body'], 'manage_settings'), 'invoices.view: Hinweis auf die fehlenden Rechte');

    $message = $post($jar, $settingsPost(array_shift($tokens), 'HACK-{YYYY}-{NNNNN}'));
    T::check(str_contains($message, 'Keine Berechtigung') && str_contains($message, 'manage_settings'), 'invoices.view: Einstellungen abgewiesen', $message);
    T::same('RE-{YYYY}-{NNNNN}', $setting(), 'invoices.view: Nummernkreis unverändert');
    foreach (['create' => ['order_id' => '1'], 'cancel' => ['invoice_id' => '1', 'reason' => 'x'], 'resend' => ['invoice_id' => '1']] as $action => $fields) {
        $message = $post($jar, ['csrf_token' => array_shift($tokens), 'action' => $action] + $fields);
        T::check(str_contains($message, 'Keine Berechtigung') && str_contains($message, 'invoices.manage'), 'invoices.view: ' . $action . ' abgewiesen', $message);
    }

    // invoices.manage ohne manage_settings: Schreibaktionen ja, Einstellungen nein.
    $site->grant('editor', 'invoices.manage');
    $manage = $site->request('/admin/invoices', $jar);
    T::check(str_contains($manage['body'], 'name="action" value="create"') && !str_contains($manage['body'], 'name="action" value="settings"'), 'invoices.manage: Erstellen sichtbar, Einstellungen nicht');
    $message = $post($jar, ['csrf_token' => array_shift($tokens), 'action' => 'resend', 'invoice_id' => '999']);
    T::check($message !== '' && !str_contains($message, 'Keine Berechtigung'), 'invoices.manage: erneut senden erreicht den Dienst', $message);
    $message = $post($jar, $settingsPost(array_shift($tokens), 'HACK-{YYYY}-{NNNNN}'));
    T::check(str_contains($message, 'Keine Berechtigung'), 'invoices.manage ohne manage_settings: Einstellungen abgewiesen', $message);
    T::same('RE-{YYYY}-{NNNNN}', $setting(), 'Nummernkreis weiter unverändert');
    $log = $site->logs();
    T::check(preg_match('/PHP (Fatal error|Warning|Deprecated)|Uncaught/', $log) !== 1, 'Server-Protokoll ohne PHP-Fehler', substr($log, -1200));
    $site->stop();
});

T::run('Einbindung (Quelltext)', static function (): void {
    $hooks = invSource('core/Services/FeatureHooks/InvoiceHooks.php');
    foreach (["'cms_payment_succeeded'", "'cms_subscription_renewed'", "'register_routes'", "'member_menu_items'", "'dsgvo_delete_data'", "'cms_user_deleted'", "'cms_init'"] as $hook) {
        T::check(str_contains($hooks, $hook), 'Hook ' . $hook);
    }
    T::check(str_contains($hooks, "'/member/subscription/invoices'") && str_contains($hooks, "'/member/invoices/:id'"), 'Mitgliederrouten');
    T::check(str_contains($hooks, '->downloadFor((int) $id, $userId, $canViewAll)') && str_contains($hooks, "hasCapability('invoices.view')"), 'Download über die Eigentumsprüfung des Dienstes');
    T::check(str_contains(invSource('core/Services/UserService.php'), "doAction('cms_user_deleted', \$user_id)"), 'Kontolöschung meldet cms_user_deleted');
    $service = invSource('core/Services/Payments/InvoiceService.php');
    T::check(str_contains($service, "' FOR UPDATE'") && str_contains($service, 'beginTransaction()'), 'Vergabe in Transaktion mit SELECT … FOR UPDATE (MySQL)');
    T::check(str_contains($service, 'PdfService::getInstance()->generateFromHtml(') && str_contains($service, 'PrivateStorageService::getInstance()'), 'PDF über PdfService, Ablage über PrivateStorageService');
    T::check(str_contains($service, 'queueWithAttachment('), 'Mail mit Anhang über die Mail-Warteschlange');
    T::check(!preg_match('/DELETE FROM \{\$this->prefix\}invoices/', $service), 'Dienst löscht nie Rechnungen');
    $admin = invSource('admin/invoices.php');
    T::check(str_contains($admin, "hasCapability('invoices.view')") && str_contains($admin, "require __DIR__ . '/partials/section-page-shell.php'"), 'Admin-Seite: invoices.view, Section-Shell');
    $view = invSource('admin/views/subscriptions/invoices.php');
    T::same(substr_count($view, '<form method="post"'), substr_count($view, 'name="csrf_token"'), 'jedes POST-Formular trägt ein CSRF-Token');
    T::check(substr_count($view, '<form method="post"') >= 4, 'POST-Formulare: Erstellen, Storno, Mail, Einstellungen');
    T::check(!preg_match('/<script|\son[a-z]+=/i', $view . invSource('member/invoices.php')), 'keine Inline-Skripte oder -Handler (CSP)');
    T::check(!preg_match('/<\?=\s*\$inv\w+\[[^\]]+\]\s*\?>/', $view), 'Admin-Ausgaben escaped (keine Rohausgabe von Feldern)');
    T::check(str_contains(invSource('member/invoices.php'), 'listForUser($controller->getUserId())'), 'Mitgliederliste nur für das eigene Konto');

    $registry = invSource('core/Services/FeatureHooks/Registry.php');
    if (!str_contains($registry, 'InvoiceHooks::class')) {
        T::info('Registry: InvoiceHooks::class noch nicht eingetragen (gemeinsame Datei)');
    }
    $schema = invSource('core/SchemaManager.php');
    if (!str_contains($schema, "'invoices'")) {
        T::info('SchemaManager: invoice_sequences/invoices noch nicht übernommen (gemeinsame Datei)');
    }
    if (!str_contains(invSource('core/Services/AdminMenu/CoreCatalog.php'), "'admin/invoices.php'")) {
        T::info('CoreCatalog: Eintrag subscriptions.invoices noch nicht eingetragen (gemeinsame Datei)');
    }
});

require __DIR__ . '/einvoice.php';

foreach ($invTempDirs as $dir) {
    invRemoveDir($dir);
}

T::finish();
