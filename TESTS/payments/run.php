<?php
/**
 * Zahlungen (4.1.0, Bereich 5a): Stripe-Signatur (gültig, falsch, alt, mehrere v1), Ereignis-Abbildung Stripe/Mollie,
 * Mollie-Abrufpfad mit Fake-Transport, Checkout mit Betrag aus der Bestellung, Idempotenz, Betragsabweichung,
 * Zustandsautomat, Abo-Aktivierung und -Verlängerung, signierter Rücksprung, Einstellungen, Einbindung.
 * Ohne Datenbank und Netz: SQLite-Attrappe und Fake-Transport.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/payments/run.php [-v]
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');
define('SITE_URL', 'https://shop.example');
// Audit 4.2.0 (AP-20.5): Mollie-Webhooks belegen Plätze über JobLock; eigenes Sperrverzeichnis statt CMS/cache/locks.
define('CMS_LOCK_PATH', sys_get_temp_dir() . '/cms-payments-locks-' . getmypid());
register_shutdown_function(static function (): void {
    array_map('unlink', glob(CMS_LOCK_PATH . '/*.lock') ?: []);
    @rmdir(CMS_LOCK_PATH);
});

// Gegenprobe-Haken (TESTS/lib/Mutant.php, Audit 4.2.0): mit CMS_TEST_MUTANT=<name> lädt der Autoloader eine Mutante.
require_once dirname(__DIR__) . '/lib/Mutant.php';

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CMS\\')) {
        return;
    }
    $file = ABSPATH . 'core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        Mutant::load($file);
    }
});

require_once dirname(__DIR__) . '/lib/TestRunner.php';

use CMS\Database;
use CMS\Hooks;
use CMS\Services\Payments\BillingCycle;
use CMS\Services\Payments\MollieGateway;
use CMS\Services\Payments\PaymentService as P;
use CMS\Services\Payments\PaymentSettings;
use CMS\Services\Payments\StripeGateway;

T::$verbose = in_array('-v', $argv ?? [], true);

const PY_WHSEC = 'whsec_testgeheimnis1234567890';
const PY_NOW = 1763200000; // 2025-11-15 09:46:40 UTC

function pySource(string $relative): string
{
    return (string) file_get_contents(ABSPATH . $relative);
}

function pyDatabase(): Database
{
    return new class () extends Database {
        public PDO $sqlite;
        /** TMP-AP08-1: wird vor jeder Anweisung mit dem SQL aufgerufen (paralleler Schreiber zwischen Lesen und Schreiben). */
        public ?\Closure $beforeExecute = null;

        public function __construct()
        {
            $this->sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->sqlite->exec("CREATE TABLE cms_orders (id INTEGER PRIMARY KEY AUTOINCREMENT, order_number TEXT UNIQUE, user_id INTEGER, plan_id INTEGER,
                customer_name TEXT, customer_email TEXT, amount REAL DEFAULT 0, tax_amount REAL DEFAULT 0, total_amount REAL DEFAULT 0, currency TEXT DEFAULT 'EUR',
                status TEXT DEFAULT 'pending', payment_method TEXT, billing_cycle TEXT DEFAULT 'monthly', payment_ref TEXT, notes TEXT, contact_data TEXT,
                forename TEXT, lastname TEXT, company TEXT, email TEXT, phone TEXT, street TEXT, zip TEXT, city TEXT, country TEXT,
                provider TEXT, provider_checkout_id TEXT, paid_at TEXT, created_at TEXT, updated_at TEXT)");
            $this->sqlite->exec("CREATE TABLE cms_user_subscriptions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, plan_id INTEGER, status TEXT DEFAULT 'active',
                billing_cycle TEXT DEFAULT 'monthly', start_date TEXT, end_date TEXT, next_billing_date TEXT, cancelled_at TEXT,
                provider TEXT, provider_subscription_id TEXT, current_period_end TEXT)");
            $this->sqlite->exec('CREATE TABLE cms_subscription_plans (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, price_monthly REAL DEFAULT 0, price_yearly REAL DEFAULT 0)');
            $this->sqlite->exec("CREATE TABLE cms_payment_events (id INTEGER PRIMARY KEY AUTOINCREMENT, provider TEXT NOT NULL, provider_event_id TEXT NOT NULL,
                type TEXT, order_id INTEGER, status TEXT DEFAULT 'received', payload_hash TEXT, error TEXT, received_at TEXT, processed_at TEXT,
                UNIQUE (provider, provider_event_id))");
        }

        public function execute(string $sql, array $params = []): \PDOStatement
        {
            if ($this->beforeExecute !== null) {
                ($this->beforeExecute)($sql);
            }
            $stmt = $this->sqlite->prepare($sql);
            $stmt->execute(array_values($params));

            return $stmt;
        }

        public function insert(string $table, array $data): int|bool
        {
            $keys = array_keys($data);
            try {
                $this->execute('INSERT INTO cms_' . $table . ' (' . implode(', ', $keys) . ') VALUES (' . implode(', ', array_fill(0, count($keys), '?')) . ')', array_values($data));
            } catch (\PDOException) {
                return false;
            }

            return (int) $this->sqlite->lastInsertId();
        }

        public function update(string $table, array $data, array $where): bool
        {
            $set = implode(', ', array_map(static fn (string $k): string => $k . ' = ?', array_keys($data)));
            $cond = implode(' AND ', array_map(static fn (string $k): string => $k . ' = ?', array_keys($where)));
            $this->execute('UPDATE cms_' . $table . ' SET ' . $set . ' WHERE ' . $cond, [...array_values($data), ...array_values($where)]);

            return true;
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

        public function getPrefix(): string
        {
            return 'cms_';
        }

        public function getPdo(): PDO
        {
            return $this->sqlite;
        }
    };
}

function pySettings(array $overrides = []): PaymentSettings
{
    return new PaymentSettings($overrides + [
        'stripe_enabled' => '1', 'mollie_enabled' => '1', 'test_mode' => '1', 'recurring' => '1',
        'stripe_secret_test' => 'sk_test_abcdefghijklmnop', 'stripe_webhook_secret_test' => PY_WHSEC,
        'mollie_key_test' => 'test_abcdefghijklmnopqrstuvwxyz', 'return_key' => str_repeat('k', 64),
    ]);
}

/**
 * @return array{db: Database, service: P, calls: \ArrayObject, responses: \ArrayObject, assigned: \ArrayObject, clock: \ArrayObject}
 */
function pyFixture(array $settings = []): array
{
    $db = pyDatabase();
    $calls = new \ArrayObject();
    $responses = new \ArrayObject();
    $assigned = new \ArrayObject();
    $clock = new \ArrayObject(['now' => PY_NOW]);
    $transport = static function (string $method, string $url, string $body, array $headers) use ($calls, $responses): array {
        $calls[] = ['method' => $method, 'url' => $url, 'body' => $body, 'headers' => $headers];
        foreach ($responses as $prefix => $response) {
            if (str_starts_with($method . ' ' . $url, (string) $prefix)) {
                return $response;
            }
        }

        return ['status' => 404, 'body' => '{}'];
    };
    $config = pySettings($settings);
    $afterCancel = new \ArrayObject(['reports' => [], 'throw' => false]);
    $renewals = new \ArrayObject();
    $openCases = new \ArrayObject();
    $clockFn = static fn (): int => (int) $clock['now'];
    $service = new P(
        $db,
        $config,
        ['stripe' => new StripeGateway($config, $transport, $clockFn), 'mollie' => new MollieGateway($config, $transport)],
        $clockFn,
        static function (int $userId, int $planId, string $cycle) use ($db, $assigned): bool {
            $assigned[] = [$userId, $planId, $cycle];
            $db->insert('user_subscriptions', ['user_id' => $userId, 'plan_id' => $planId, 'status' => 'active', 'billing_cycle' => $cycle, 'start_date' => '2025-11-15 00:00:00']);

            return true;
        },
        static function (array $payment) use ($afterCancel): void {
            if ($afterCancel['throw']) {
                throw new \RuntimeException('Alarmdienst weg');
            }
            $afterCancel['reports'] = [...$afterCancel['reports'], $payment];
        },
        static function (array $renewal) use ($renewals): void {
            $renewals[] = $renewal;
        },
        static function (string $case, array $data) use ($openCases, $db): void {
            $openCases[] = [$case, $data['reason'], $data['subscription_id'], $db->getPdo()->inTransaction()];
        }
    );

    return ['db' => $db, 'service' => $service, 'calls' => $calls, 'responses' => $responses, 'assigned' => $assigned, 'clock' => $clock, 'afterCancel' => $afterCancel, 'renewals' => $renewals, 'openCases' => $openCases];
}

function pyOrder(Database $db, array $values = []): int
{
    return (int) $db->insert('orders', $values + [
        'order_number' => 'BST202511-0001', 'user_id' => 7, 'plan_id' => 3, 'customer_name' => 'Erika Muster', 'customer_email' => 'erika@example.com',
        'amount' => 10.08, 'tax_amount' => 1.91, 'total_amount' => 11.99, 'currency' => 'EUR', 'status' => 'pending', 'billing_cycle' => 'monthly',
        'created_at' => '2025-11-15 09:00:00',
    ]);
}

function pyStripeBody(string $id, string $type, array $object, ?bool $livemode = false): string
{
    return (string) json_encode(['id' => $id, 'type' => $type, 'livemode' => $livemode, 'data' => ['object' => $object]]);
}

function pyStripeHeaders(string $body, int $ts = PY_NOW, string $secret = PY_WHSEC): array
{
    return ['stripe-signature' => 't=' . $ts . ',v1=' . hash_hmac('sha256', $ts . '.' . $body, $secret)];
}

function pyOrderRow(Database $db, int $id): array
{
    return (array) $db->get_row('SELECT * FROM cms_orders WHERE id = ?', [$id]);
}

// ─────────────────────────────────────────────────────────────────────────────

T::run('Stripe-Signatur', static function (): void {
    $body = '{"id":"evt_1"}';
    $good = 't=' . PY_NOW . ',v1=' . hash_hmac('sha256', PY_NOW . '.' . $body, PY_WHSEC);
    T::check(StripeGateway::verifySignature($good, $body, PY_WHSEC, PY_NOW)['valid'], 'gültige Signatur');
    T::check(!StripeGateway::verifySignature($good, $body . ' ', PY_WHSEC, PY_NOW)['valid'], 'veränderter Körper → ungültig');
    T::check(!StripeGateway::verifySignature($good, $body, 'whsec_anderesgeheimnis99', PY_NOW)['valid'], 'falsches Geheimnis → ungültig');
    T::same('Signatur zu alt.', StripeGateway::verifySignature($good, $body, PY_WHSEC, PY_NOW + 301)['error'] ?? '', 'älter als 300 s → abgelehnt');
    T::check(StripeGateway::verifySignature($good, $body, PY_WHSEC, PY_NOW + 300)['valid'], 'genau 300 s → noch gültig');
    T::check(!StripeGateway::verifySignature($good, $body, PY_WHSEC, PY_NOW - 301)['valid'], 'Zeitstempel aus der Zukunft → abgelehnt');
    $multi = 't=' . PY_NOW . ',v1=' . str_repeat('0', 64) . ',v1=' . hash_hmac('sha256', PY_NOW . '.' . $body, PY_WHSEC) . ',v0=abc';
    T::check(StripeGateway::verifySignature($multi, $body, PY_WHSEC, PY_NOW)['valid'], 'mehrere v1 (Schlüsselwechsel): eine passt');
    T::check(!StripeGateway::verifySignature('v1=' . hash_hmac('sha256', PY_NOW . '.' . $body, PY_WHSEC), $body, PY_WHSEC, PY_NOW)['valid'], 'ohne t= → ungültig');
    T::check(!StripeGateway::verifySignature($good, $body, '', PY_NOW)['valid'], 'ohne Geheimnis → nie gültig');
    T::check(str_contains(pySource('core/Services/Payments/StripeGateway.php'), 'hash_equals($expected, $signature)'), 'Vergleich zeitkonstant');
});

T::run('Ereignis-Abbildung', static function (): void {
    $paid = StripeGateway::mapEvent(['id' => 'evt_a', 'type' => 'checkout.session.completed', 'data' => ['object' => [
        'id' => 'cs_1', 'payment_status' => 'paid', 'amount_total' => 1199, 'currency' => 'eur', 'metadata' => ['order_id' => '5'], 'subscription' => 'sub_9', 'payment_intent' => 'pi_1',
    ]]]);
    T::same(['paid', 5, 'cs_1', 'sub_9', 1199, 'EUR', 'pi_1'], [$paid['kind'], $paid['order_id'], $paid['checkout_id'], $paid['subscription_id'], $paid['amount_cents'], $paid['currency'], $paid['payment_ref']], 'Stripe: Checkout bezahlt');
    $unpaid = StripeGateway::mapEvent(['id' => 'evt_b', 'type' => 'checkout.session.completed', 'data' => ['object' => ['payment_status' => 'unpaid']]]);
    T::same('ignored', $unpaid['kind'], 'Stripe: Checkout abgeschlossen, aber noch unbezahlt (z. B. SEPA) → abwarten');
    T::same('failed', StripeGateway::mapEvent(['id' => 'e', 'type' => 'checkout.session.async_payment_failed', 'data' => ['object' => []]])['kind'], 'Stripe: asynchron fehlgeschlagen');
    T::same('cancelled', StripeGateway::mapEvent(['id' => 'e', 'type' => 'checkout.session.expired', 'data' => ['object' => []]])['kind'], 'Stripe: abgelaufen');
    $cycle = StripeGateway::mapEvent(['id' => 'evt_c', 'type' => 'invoice.paid', 'data' => ['object' => [
        'id' => 'in_1', 'billing_reason' => 'subscription_cycle', 'parent' => ['subscription_details' => ['subscription' => 'sub_9']],
        'amount_paid' => 1199, 'currency' => 'eur', 'lines' => ['data' => [['period' => ['end' => PY_NOW + 86400 * 60]]]],
    ]]]);
    T::same(['renewed', 'sub_9', PY_NOW + 86400 * 60], [$cycle['kind'], $cycle['subscription_id'], $cycle['period_end']], 'Stripe: Verlängerung mit Periodenende (neues Feld parent.subscription_details)');
    T::same('ignored', StripeGateway::mapEvent(['id' => 'e', 'type' => 'invoice.paid', 'data' => ['object' => ['billing_reason' => 'subscription_create', 'subscription' => 'sub_9']]])['kind'], 'Stripe: erste Abo-Rechnung kommt über den Checkout');
    T::same('subscription_ended', StripeGateway::mapEvent(['id' => 'e', 'type' => 'customer.subscription.deleted', 'data' => ['object' => ['id' => 'sub_9']]])['kind'], 'Stripe: Abo beendet');
    T::same('ignored', StripeGateway::mapEvent(['id' => 'e', 'type' => 'charge.refunded', 'data' => ['object' => []]])['kind'], 'Stripe: andere Ereignisse ignoriert');

    $mollie = MollieGateway::mapPayment(['id' => 'tr_abc1', 'status' => 'paid', 'amount' => ['value' => '11.99', 'currency' => 'EUR'], 'metadata' => ['order_id' => 5], 'customerId' => 'cst_x1']);
    T::same(['tr_abc1:paid', 'paid', 5, 1199, 'cst_x1'], [$mollie['event_id'], $mollie['kind'], $mollie['order_id'], $mollie['amount_cents'], $mollie['customer_id']], 'Mollie: Ereignis-ID je Status, Betrag aus Zeichenkette');
    T::same('renewed', MollieGateway::mapPayment(['id' => 'tr_abc2', 'status' => 'paid', 'subscriptionId' => 'sub_m1', 'amount' => ['value' => '11.99', 'currency' => 'EUR']])['kind'], 'Mollie: Folgezahlung eines Abos = Verlängerung');
    T::same(['cancelled', 'cancelled', 'ignored'], [
        MollieGateway::mapPayment(['id' => 'tr_a', 'status' => 'canceled'])['kind'],
        MollieGateway::mapPayment(['id' => 'tr_a', 'status' => 'expired'])['kind'],
        MollieGateway::mapPayment(['id' => 'tr_a', 'status' => 'open'])['kind'],
    ], 'Mollie: abgebrochen/abgelaufen, offen wird abgewartet');
    T::same([null, 1199, '12.00'], [MollieGateway::parseAmount('11.9'), MollieGateway::parseAmount('11.99'), MollieGateway::formatAmount(1200)], 'Mollie: Betragsformat streng');
});

T::run('Checkout', static function (): void {
    $f = pyFixture();
    $id = pyOrder($f['db']);
    $f['responses']['POST https://api.stripe.com/v1/checkout/sessions'] = ['status' => 200, 'body' => '{"id":"cs_test_1","url":"https://checkout.stripe.com/c/pay/cs_test_1"}'];
    $result = $f['service']->startCheckout($id, 'stripe', 'https://shop.example/', 'Pro (monatlich)');
    T::same(['success' => true, 'redirect_url' => 'https://checkout.stripe.com/c/pay/cs_test_1'], $result, 'Stripe: Weiterleitung zur Checkout-URL');
    parse_str((string) $f['calls'][0]['body'], $sent);
    T::same(['1199', 'eur', 'subscription', 'month', (string) $id], [
        $sent['line_items'][0]['price_data']['unit_amount'] ?? '', $sent['line_items'][0]['price_data']['currency'] ?? '', $sent['mode'] ?? '',
        $sent['line_items'][0]['price_data']['recurring']['interval'] ?? '', $sent['metadata']['order_id'] ?? '',
    ], 'Betrag, Währung, Abo-Modus und Zuordnung aus der Bestellung');
    T::check(str_starts_with((string) $sent['success_url'], 'https://shop.example/payments/return/BST202511-0001?sig='), 'Rücksprung signiert');
    T::check(in_array('Authorization: Bearer sk_test_abcdefghijklmnop', $f['calls'][0]['headers'], true), 'Test-Schlüssel im Testmodus');
    $row = pyOrderRow($f['db'], $id);
    T::same(['stripe', 'cs_test_1', 'stripe'], [$row['provider'], $row['provider_checkout_id'], $row['payment_method']], 'Checkout-ID gemerkt');

    $guest = pyOrder($f['db'], ['order_number' => 'BST-G', 'user_id' => null]);
    $f['service']->startCheckout($guest, 'stripe', 'https://shop.example');
    parse_str((string) $f['calls'][1]['body'], $sentGuest);
    T::same('payment', $sentGuest['mode'] ?? '', 'Gastbestellung: Einmalzahlung, keine automatische Verlängerung');

    $paidOrder = pyOrder($f['db'], ['order_number' => 'BST-P', 'status' => 'paid']);
    T::check(!$f['service']->startCheckout($paidOrder, 'stripe', 'https://shop.example')['success'], 'bezahlte Bestellung lässt sich nicht erneut bezahlen');
    T::check(!$f['service']->startCheckout($id, 'invoice', 'https://shop.example')['success'], 'Rechnung ist keine Online-Zahlart');

    $m = pyFixture();
    $mid = pyOrder($m['db']);
    $m['responses']['POST https://api.mollie.com/v2/customers'] = ['status' => 201, 'body' => '{"id":"cst_test1"}'];
    $m['responses']['POST https://api.mollie.com/v2/payments'] = ['status' => 201, 'body' => '{"id":"tr_test1","_links":{"checkout":{"href":"https://www.mollie.com/checkout/tr_test1"}}}'];
    T::check($m['service']->startCheckout($mid, 'paypal', 'https://shop.example')['success'], 'PayPal über Mollie');
    $payment = json_decode((string) $m['calls'][1]['body'], true);
    T::same(['11.99', 'EUR', 'paypal', 'first', 'cst_test1', 'https://shop.example/payments/webhook/mollie'], [
        $payment['amount']['value'], $payment['amount']['currency'], $payment['method'], $payment['sequenceType'], $payment['customerId'], $payment['webhookUrl'],
    ], 'Mollie: Betrag als Zeichenkette, Erstzahlung mit Kunde (Mandat), Webhook-URL');

    $off = pyFixture(['stripe_enabled' => '0', 'mollie_key_test' => '']);
    T::same(['invoice'], $off['service']->filterMethods(['invoice', 'stripe', 'mollie', 'paypal']), 'Checkout bietet nur eingerichtete Anbieter an');
});

T::run('Webhook: Prüfung, Idempotenz, Betrag', static function (): void {
    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_1']);
    $object = ['id' => 'cs_1', 'payment_status' => 'paid', 'amount_total' => 1199, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $id], 'subscription' => 'sub_1', 'payment_intent' => 'pi_1'];
    $body = pyStripeBody('evt_paid', 'checkout.session.completed', $object);
    $fired = new \ArrayObject();
    Hooks::addAction('cms_payment_succeeded', static function (int $orderId) use ($fired): void {
        $fired[] = $orderId;
    });

    T::same(400, $f['service']->handleWebhook('stripe', ['stripe-signature' => 't=' . PY_NOW . ',v1=' . str_repeat('a', 64)], $body)['status'], 'falsche Signatur → 400, nichts verarbeitet');
    T::same('pending', pyOrderRow($f['db'], $id)['status'], 'Bestellung bleibt offen');
    T::same(413, $f['service']->handleWebhook('stripe', [], str_repeat('x', P::MAX_WEBHOOK_BYTES + 1))['status'], 'zu großer Körper → 413');
    T::same(404, $f['service']->handleWebhook('paypal', [], '{}')['status'], 'unbekannter Anbieter → 404');

    T::same(200, $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body)['status'], 'gültiges Ereignis → 200');
    $row = pyOrderRow($f['db'], $id);
    T::same(['paid', 'pi_1'], [$row['status'], $row['payment_ref']], 'Bestellung bezahlt');
    T::same([[7, 3, 'monthly']], $f['assigned']->getArrayCopy(), 'Abo zugewiesen');
    $sub = (array) $f['db']->get_row('SELECT * FROM cms_user_subscriptions WHERE user_id = 7');
    T::same(['stripe', 'sub_1', gmdate('Y-m-d H:i:s', (int) P::periodEnd(PY_NOW, 'monthly'))], [$sub['provider'], $sub['provider_subscription_id'], $sub['current_period_end']], 'Anbieter-Abo und Periodenende gespeichert');

    T::same(200, $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body)['status'], 'Wiederholung → 200');
    T::same(1, (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_payment_events'), 'Ereignis nur einmal gespeichert');
    T::same(1, count($f['assigned']), 'keine zweite Zuweisung');
    T::same([$id], $fired->getArrayCopy(), 'cms_payment_succeeded genau einmal');

    $other = pyOrder($f['db'], ['order_number' => 'BST-2', 'provider' => 'stripe', 'provider_checkout_id' => 'cs_2']);
    $cheap = pyStripeBody('evt_cheap', 'checkout.session.completed', ['id' => 'cs_2', 'payment_status' => 'paid', 'amount_total' => 100, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $other]]);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($cheap), $cheap);
    $event = (array) $f['db']->get_row("SELECT * FROM cms_payment_events WHERE provider_event_id = 'evt_cheap'");
    T::same(['failed', 'pending'], [$event['status'], pyOrderRow($f['db'], $other)['status']], 'Betragsabweichung → Ereignis failed, Bestellung bleibt offen');
    T::check(str_contains((string) $event['error'], 'erwartet 1199 EUR'), 'Fehler nennt den erwarteten Betrag');
    $usd = pyStripeBody('evt_usd', 'checkout.session.completed', ['id' => 'cs_2', 'payment_status' => 'paid', 'amount_total' => 1199, 'currency' => 'usd', 'metadata' => ['order_id' => (string) $other]]);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($usd), $usd);
    T::same('pending', pyOrderRow($f['db'], $other)['status'], 'falsche Währung → nicht bezahlt');
    $wrongSession = pyStripeBody('evt_ws', 'checkout.session.completed', ['id' => 'cs_fremd', 'payment_status' => 'paid', 'amount_total' => 1199, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $other]]);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($wrongSession), $wrongSession);
    T::same('pending', pyOrderRow($f['db'], $other)['status'], 'fremde Checkout-Session → nicht bezahlt');

    $late = pyStripeBody('evt_late', 'checkout.session.expired', ['id' => 'cs_1', 'metadata' => ['order_id' => (string) $id]]);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($late), $late);
    T::same('paid', pyOrderRow($f['db'], $id)['status'], 'kein Rücksprung von paid zu cancelled');
});

T::run('Mollie-Abrufpfad', static function (): void {
    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'mollie', 'provider_checkout_id' => 'tr_WDqYK6vllg', 'user_id' => 9]);
    T::same(400, $f['service']->handleWebhook('mollie', [], 'id=evil')['status'], 'ungültige ID → 400 ohne Abruf');
    T::same(0, count($f['calls']), 'kein Abruf für ungültige IDs');
    $f['responses']['GET https://api.mollie.com/v2/payments/tr_WDqYK6vllg'] = ['status' => 200, 'body' => (string) json_encode([
        'id' => 'tr_WDqYK6vllg', 'status' => 'paid', 'amount' => ['value' => '11.99', 'currency' => 'EUR'], 'metadata' => ['order_id' => $id],
        'sequenceType' => 'first', 'customerId' => 'cst_8wmqcHMN4U',
    ])];
    $f['responses']['POST https://api.mollie.com/v2/customers/cst_8wmqcHMN4U/subscriptions'] = ['status' => 201, 'body' => '{"id":"sub_m1"}'];
    T::same(200, $f['service']->handleWebhook('mollie', [], 'id=tr_WDqYK6vllg')['status'], 'Webhook mit ID → Abruf → 200');
    T::same('GET https://api.mollie.com/v2/payments/tr_WDqYK6vllg', $f['calls'][0]['method'] . ' ' . $f['calls'][0]['url'], 'Wahrheit kommt aus dem Abruf beim Anbieter');
    T::same('paid', pyOrderRow($f['db'], $id)['status'], 'bezahlt');
    $subscription = json_decode((string) $f['calls'][1]['body'], true);
    T::same(['1 month', gmdate('Y-m-d', (int) P::periodEnd(PY_NOW, 'monthly')), 'https://shop.example/payments/webhook/mollie'], [$subscription['interval'], $subscription['startDate'], $subscription['webhookUrl']], 'Mollie-Abo ab der nächsten Periode');
    T::same('sub_m1', (string) $f['db']->get_var('SELECT provider_subscription_id FROM cms_user_subscriptions WHERE user_id = 9'), 'Mollie-Abo-ID gespeichert');
    $f['responses']['GET https://api.mollie.com/v2/payments/tr_404notfound'] = ['status' => 404, 'body' => '{"detail":"Not found"}'];
    T::same(400, $f['service']->handleWebhook('mollie', [], 'id=tr_404notfound')['status'], 'unbekannte Zahlung beim Anbieter → 400');
});

T::run('Verlängerung und Ende', static function (): void {
    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_1']);
    $paid = pyStripeBody('evt_p', 'checkout.session.completed', ['id' => 'cs_1', 'payment_status' => 'paid', 'amount_total' => 1199, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $id], 'subscription' => 'sub_1']);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($paid), $paid);
    $renewed = new \ArrayObject();
    Hooks::addAction('cms_subscription_renewed', static function (int $subId, int $userId, int $orderId, int $end) use ($renewed): void {
        $renewed[] = [$userId, $orderId, $end];
    });
    $f['clock']['now'] = PY_NOW + 86400 * 30;
    $end = PY_NOW + 86400 * 61;
    $cycle = pyStripeBody('evt_r', 'invoice.paid', ['id' => 'in_2', 'billing_reason' => 'subscription_cycle', 'subscription' => 'sub_1', 'amount_paid' => 1199, 'currency' => 'eur',
        'lines' => ['data' => [['period' => ['end' => $end]]]]]);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($cycle, PY_NOW + 86400 * 30), $cycle);
    $sub = (array) $f['db']->get_row('SELECT * FROM cms_user_subscriptions WHERE provider_subscription_id = ?', ['sub_1']);
    T::same([gmdate('Y-m-d H:i:s', $end), gmdate('Y-m-d H:i:s', $end), 'active'], [$sub['current_period_end'], $sub['end_date'], $sub['status']], 'Verlängerung setzt current_period_end und end_date');
    $copy = (array) $f['db']->get_row("SELECT * FROM cms_orders WHERE order_number LIKE 'BST202511-0001-V%'");
    T::same(['paid', 'in_2', '11.99'], [$copy['status'] ?? '', $copy['payment_ref'] ?? '', number_format((float) ($copy['total_amount'] ?? 0), 2, '.', '')], 'bezahlte Folgebestellung für die Rechnung');
    T::same([[7, (int) ($copy['id'] ?? 0), $end]], $renewed->getArrayCopy(), 'cms_subscription_renewed mit Folgebestellung und Periodenende');

    $unknown = pyStripeBody('evt_u', 'invoice.paid', ['id' => 'in_3', 'billing_reason' => 'subscription_cycle', 'subscription' => 'sub_fremd', 'amount_paid' => 1199, 'currency' => 'eur']);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($unknown, PY_NOW + 86400 * 30), $unknown);
    T::same('failed', (string) $f['db']->get_var("SELECT status FROM cms_payment_events WHERE provider_event_id = 'evt_u'"), 'Verlängerung eines unbekannten Abos → failed');

    $deleted = pyStripeBody('evt_d', 'customer.subscription.deleted', ['id' => 'sub_1']);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($deleted, PY_NOW + 86400 * 30), $deleted);
    T::same('cancelled', (string) $f['db']->get_var('SELECT status FROM cms_user_subscriptions WHERE provider_subscription_id = ?', ['sub_1']), 'Abo beim Anbieter beendet → gekündigt');
    // FUN-410-20: Eine spätere Verlängerung reaktiviert das gekündigte Abo nicht.
    $late = pyStripeBody('evt_late_r', 'invoice.paid', ['id' => 'in_9', 'billing_reason' => 'subscription_cycle', 'subscription' => 'sub_1', 'amount_paid' => 1199, 'currency' => 'eur']);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($late, PY_NOW + 86400 * 30), $late);
    T::same('cancelled', (string) $f['db']->get_var('SELECT status FROM cms_user_subscriptions WHERE provider_subscription_id = ?', ['sub_1']), 'Verlängerung nach Kündigung bleibt gekündigt');
    T::same('failed', (string) $f['db']->get_var("SELECT status FROM cms_payment_events WHERE provider_event_id = 'evt_late_r'"), 'und steht als failed am Ereignis');
});

T::run('Audit 4.1.0: atomarer Zustandswechsel, Wiederholung nach Fehler, Verlängerungsbetrag', static function (): void {
    // SEC-410-03: zweites „bezahlt“-Ereignis (andere Ereignis-ID) aktiviert das Abo nicht erneut.
    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_1']);
    $object = ['id' => 'cs_1', 'payment_status' => 'paid', 'amount_total' => 1199, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $id], 'subscription' => 'sub_1'];
    $first = pyStripeBody('evt_a', 'checkout.session.completed', $object);
    $second = pyStripeBody('evt_b', 'checkout.session.async_payment_succeeded', $object);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($first), $first);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($second), $second);
    T::same(1, count($f['assigned']), 'SEC-410-03: zweites Bezahlt-Ereignis weist kein zweites Abo zu');
    T::same('ignored', (string) $f['db']->get_var("SELECT status FROM cms_payment_events WHERE provider_event_id = 'evt_b'"), 'zweites Ereignis steht auf ignored');
    T::check(str_contains(pySource('core/Services/Payments/PaymentService.php'), "WHERE id = ? AND status IN ('pending', 'failed')"), 'Statuswechsel nur aus pending/failed (bedingtes UPDATE)');

    // SEC-410-04: interner Fehler → 500, nichts verbucht, Wiederholung verarbeitet neu.
    $db = pyDatabase();
    $config = pySettings();
    $fail = new \ArrayObject(['on' => true]);
    $assigned = new \ArrayObject();
    $service = new P($db, $config, ['stripe' => new StripeGateway($config, static fn (): array => ['status' => 404, 'body' => '{}'], static fn (): int => PY_NOW)], static fn (): int => PY_NOW,
        static function (int $userId, int $planId, string $cycle) use ($fail, $assigned, $db): bool {
            if ($fail['on']) {
                throw new \RuntimeException('DB weg');
            }
            $assigned[] = $userId;
            $db->insert('user_subscriptions', ['user_id' => $userId, 'plan_id' => $planId, 'status' => 'active', 'billing_cycle' => $cycle]);

            return true;
        });
    $orderId = pyOrder($db, ['provider' => 'stripe', 'provider_checkout_id' => 'cs_9']);
    $body = pyStripeBody('evt_retry', 'checkout.session.completed', ['id' => 'cs_9', 'payment_status' => 'paid', 'amount_total' => 1199, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $orderId]]);
    T::same(500, $service->handleWebhook('stripe', pyStripeHeaders($body), $body)['status'], 'SEC-410-04: interner Fehler → 500 (Anbieter wiederholt)');
    T::same('pending', pyOrderRow($db, $orderId)['status'], 'Transaktion zurückgerollt: Bestellung bleibt offen');
    T::same(0, (int) $db->get_var('SELECT COUNT(*) FROM cms_payment_events'), 'Ereignis nicht als erledigt gespeichert');
    $fail['on'] = false;
    T::same(200, $service->handleWebhook('stripe', pyStripeHeaders($body), $body)['status'], 'Wiederholung → 200');
    T::same(['paid', 1], [pyOrderRow($db, $orderId)['status'], count($assigned)], 'Wiederholung bezahlt die Bestellung und weist das Abo zu');
    $source = pySource('core/Services/Payments/PaymentService.php');
    T::check(preg_match('/payment_events WHERE id = \\? AND status = \'received\' AND received_at = \\?", \\[\\$rowId, \\$receivedAt\\]\\);\\s*\\} catch \\(\\\\Throwable \\$cleanup\\) \\{.*?->critical\\(/s', $source) === 1,
        'Audit 4.2.0 (AP-15): scheitert das Entfernen des Ereignisses, wird das kritisch protokolliert');

    // SEC-410-05: Verlängerung mit abweichender Währung steht sichtbar am Ereignis.
    $f['clock']['now'] = PY_NOW + 86400 * 30;
    $usd = pyStripeBody('evt_usd_r', 'invoice.paid', ['id' => 'in_9', 'billing_reason' => 'subscription_cycle', 'subscription' => 'sub_1', 'amount_paid' => 1199, 'currency' => 'usd']);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($usd, PY_NOW + 86400 * 30), $usd);
    $event = (array) $f['db']->get_row("SELECT status, error FROM cms_payment_events WHERE provider_event_id = 'evt_usd_r'");
    T::check(($event['status'] ?? '') === 'processed' && str_contains((string) ($event['error'] ?? ''), 'abweichendem Betrag'), 'SEC-410-05: Verlängerung verbucht, Abweichung am Ereignis vermerkt');
});

T::run('Zustandsautomat, Laufzeit, Rücksprung', static function (): void {
    T::same([true, true, true, false, true, false, false, false], [
        P::canTransition('pending', 'paid'), P::canTransition('pending', 'failed'), P::canTransition('failed', 'paid'),
        P::canTransition('paid', 'pending'), P::canTransition('paid', 'refunded'), P::canTransition('paid', 'cancelled'),
        P::canTransition('refunded', 'paid'), P::canTransition('cancelled', 'paid'),
    ], 'pending → paid|failed|cancelled, failed → paid, paid → refunded, keine Rücksprünge');
    T::same([gmdate('Y-m-d', strtotime('2026-02-28 12:00:00 UTC')), null], [gmdate('Y-m-d', (int) P::periodEnd(strtotime('2026-01-28 12:00:00 UTC'), 'monthly')), P::periodEnd(PY_NOW, 'lifetime')], 'Periodenende monatlich, lifetime ohne Ende');
    $f = pyFixture();
    pyOrder($f['db']);
    $order = (array) $f['db']->get_row('SELECT * FROM cms_orders LIMIT 1');
    $sig = $f['service']->returnSignature($order);
    T::check($f['service']->orderForReturn('BST202511-0001', $sig) !== null, 'signierter Rücksprung zeigt die Bestellung');
    T::same(null, $f['service']->orderForReturn('BST202511-0001', substr($sig, 0, -1) . (substr($sig, -1) === 'a' ? 'b' : 'a')), 'veränderte Signatur → nichts');
    T::same(null, $f['service']->orderForReturn('BST202511-0001', ''), 'ohne Signatur → nichts');
});

T::run('Einstellungen', static function (): void {
    $writes = [];
    $writer = static function (string $key, string $value, bool $secret) use (&$writes): void {
        $writes[$key] = [$value, $secret];
    };
    $empty = new PaymentSettings([]);
    T::check($empty->testMode(), 'ohne Einstellung gilt der Testmodus');
    $bad = PaymentSettings::save(['stripe_enabled' => '1', 'test_mode' => '1', 'stripe_secret_test' => 'sk_live_abcdefghijklmnop'], $empty, $writer);
    T::check(!$bad['success'] && $writes === [], 'Live-Schlüssel im Test-Feld → abgelehnt, nichts gespeichert');
    $missing = PaymentSettings::save(['stripe_enabled' => '1', 'test_mode' => '1', 'stripe_secret_test' => 'sk_test_abcdefghijklmnop'], $empty, $writer);
    T::check(!$missing['success'] && str_contains(implode(' ', $missing['details'] ?? []), 'Webhook-Geheimnis (Test)'), 'eingeschaltet ohne Webhook-Geheimnis → abgelehnt');
    $ok = PaymentSettings::save(['stripe_enabled' => '1', 'test_mode' => '1', 'stripe_secret_test' => '', 'stripe_webhook_secret_test' => PY_WHSEC], pySettings(), $writer);
    T::check($ok['success'], 'leeres Schlüsselfeld behält den gespeicherten Wert');
    T::same([PY_WHSEC, true], $writes['stripe_webhook_secret_test'] ?? null, 'Geheimnisse verschlüsselt gespeichert');
    T::check(!isset($writes['stripe_secret_test']), 'leeres Feld überschreibt nichts');
    T::same(['1', false], $writes['stripe_enabled'] ?? null, 'Schalter im Klartext');
});

T::run('Einbindung', static function (): void {
    $router = pySource('core/Router.php');
    T::check(str_contains($router, "'/payments/webhook/']") && str_contains($router, "loadRouteModule('PaymentRouter')"), 'Router: Webhook ohne CSRF, Modul geladen');
    T::check(str_contains($router, "str_starts_with(\$routingUri, '/payments/webhook/')"), 'Webhook auch im Wartungsmodus');
    $paymentRouter = pySource('core/Routing/PaymentRouter.php');
    T::check(str_contains($paymentRouter, "checkDbRateLimit(\$ip, 'payment_webhook'") && str_contains($paymentRouter, 'MAX_WEBHOOK_BYTES + 1'), 'Rate-Limit und Größenlimit an der Route');
    $orders = pySource('orders.php');
    T::check(str_contains($orders, 'filterMethods($paymentMethods)') && str_contains($orders, '->startCheckout('), 'Checkout nutzt den Zahlungsdienst');
    T::check(!str_contains($orders, "\$_POST['amount']") && !str_contains($orders, "\$_POST['total"), 'keine Beträge aus dem Formular');
    $schema = pySource('core/SchemaManager.php');
    T::check(str_contains($schema, 'UNIQUE KEY uq_payment_events_event (provider, provider_event_id)'), 'Schema: Ereignis eindeutig');
    T::check(str_contains($schema, "'provider_checkout_id' => 'VARCHAR(255) DEFAULT NULL'") && str_contains($schema, "'current_period_end' => 'DATETIME DEFAULT NULL'"), 'Schema: Spalten für bestehende Installationen');
    T::check(str_contains(pySource('core/Services/AdminMenu/CoreCatalog.php'), "'id' => 'subscriptions.payments'"), 'Menüeintrag Zahlungen');
    T::check(str_contains(pySource('core/Services/FeatureHooks/WebhookHooks.php'), "self::dispatch('order.paid'"), 'Webhook-Ereignis order.paid');
    $view = pySource('admin/views/subscriptions/payments.php');
    T::check(str_contains($view, 'name="csrf_token"') && !preg_match('/\son[a-z]+=|<script/i', $view), 'Admin: CSRF, keine Inline-Skripte');
    T::check(!preg_match('/value="<\?= \$pyE\(\$pySecrets/', $view) && str_contains($view, 'type="password"'), 'Admin: Schlüssel werden nie ausgegeben');
});

T::run('Release-Prüfung 4.1.0: Erstattung, Rückbuchung, Kündigung beim Anbieter (FUN-410-21, FUN-410-27)', static function (): void {
    // Abbildung der Ereignisse
    $full = StripeGateway::mapEvent(['id' => 'evt_rf', 'type' => 'charge.refunded', 'data' => ['object' => ['refunded' => true, 'amount_refunded' => 1199, 'payment_intent' => 'pi_1', 'currency' => 'eur']]]);
    $partial = StripeGateway::mapEvent(['id' => 'evt_rp', 'type' => 'charge.refunded', 'data' => ['object' => ['refunded' => false, 'amount_refunded' => 500, 'payment_intent' => 'pi_1']]]);
    $dispute = StripeGateway::mapEvent(['id' => 'evt_dp', 'type' => 'charge.dispute.created', 'data' => ['object' => ['amount' => 1199, 'payment_intent' => 'pi_1']]]);
    T::same(['refunded', 'ignored', 'refunded', 'chargeback'], [$full['kind'], $partial['kind'], $dispute['kind'], $dispute['reason'] ?? ''], 'Stripe: volle Erstattung und Dispute → refunded, Teilerstattung ignoriert');
    $mPaid = MollieGateway::mapPayment(['id' => 'tr_abcd1', 'status' => 'paid', 'amount' => ['value' => '11.99', 'currency' => 'EUR']]);
    $mRefund = MollieGateway::mapPayment(['id' => 'tr_abcd1', 'status' => 'paid', 'amount' => ['value' => '11.99', 'currency' => 'EUR'], 'amountRefunded' => ['value' => '11.99', 'currency' => 'EUR']]);
    $mBack = MollieGateway::mapPayment(['id' => 'tr_abcd1', 'status' => 'paid', 'amount' => ['value' => '11.99', 'currency' => 'EUR'], 'amountChargedBack' => ['value' => '11.99', 'currency' => 'EUR']]);
    T::same(['paid', 'refunded', 'refunded'], [$mPaid['kind'], $mRefund['kind'], $mBack['kind']], 'Mollie: amountRefunded/amountChargedBack → refunded');
    T::check($mPaid['event_id'] !== $mRefund['event_id'] && $mRefund['event_id'] !== $mBack['event_id'], 'Mollie: eigene Ereignis-IDs, keine Verwechslung mit dem Zahlungseingang');

    // Erstattung über den Webhook: Bestellung refunded, Abo beendet, Anbieter-Abo gelöscht
    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_r']);
    $paid = pyStripeBody('evt_pr', 'checkout.session.completed', ['id' => 'cs_r', 'payment_status' => 'paid', 'amount_total' => 1199, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $id], 'subscription' => 'sub_rfund1', 'payment_intent' => 'pi_r1']);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($paid), $paid);
    T::same('paid', pyOrderRow($f['db'], $id)['status'], 'Ausgangslage: bezahlt');
    $refunded = new \ArrayObject();
    Hooks::addAction('cms_payment_refunded', static function (int $orderId) use ($refunded): void {
        $refunded[] = $orderId;
    });
    $f['responses']['DELETE https://api.stripe.com/v1/subscriptions/sub_rfund1'] = ['status' => 200, 'body' => '{"id":"sub_rfund1","status":"canceled"}'];
    $rf = pyStripeBody('evt_rf1', 'charge.refunded', ['refunded' => true, 'amount_refunded' => 1199, 'payment_intent' => 'pi_r1', 'currency' => 'eur']);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($rf), $rf);
    T::same('refunded', pyOrderRow($f['db'], $id)['status'], 'Erstattung → Bestellung refunded');
    $sub = (array) $f['db']->get_row('SELECT * FROM cms_user_subscriptions WHERE user_id = 7 ORDER BY id DESC LIMIT 1');
    T::same('cancelled', $sub['status'] ?? '', 'Erstattung beendet das Abo');
    $deletes = array_values(array_filter($f['calls']->getArrayCopy(), static fn (array $c): bool => $c['method'] === 'DELETE'));
    T::same(['https://api.stripe.com/v1/subscriptions/sub_rfund1'], array_column($deletes, 'url'), 'Anbieter-Abo wird gelöscht (keine weitere Abbuchung)');
    T::same([$id], $refunded->getArrayCopy(), 'Hook cms_payment_refunded');
    $f['service']->handleWebhook('stripe', pyStripeHeaders($rf), $rf);
    T::same(1, count(array_filter($f['calls']->getArrayCopy(), static fn (array $c): bool => $c['method'] === 'DELETE')), 'Wiederholtes Ereignis wirkt nicht doppelt');

    // Kündigung durch das Mitglied: Stripe zum Periodenende, Mollie über die Kunden-ID aus der Zahlung
    $g = pyFixture();
    $g['db']->insert('user_subscriptions', ['user_id' => 9, 'plan_id' => 3, 'status' => 'active', 'end_date' => '2099-01-01 00:00:00', 'provider' => 'stripe', 'provider_subscription_id' => 'sub_mem1']);
    $g['responses']['POST https://api.stripe.com/v1/subscriptions/sub_mem1'] = ['status' => 200, 'body' => '{"id":"sub_mem1","cancel_at_period_end":true}'];
    $result = $g['service']->cancelMemberSubscription(9);
    $row = (array) $g['db']->get_row('SELECT * FROM cms_user_subscriptions WHERE user_id = 9');
    T::check(!empty($result['success']) && !empty($row['cancelled_at']) && $row['status'] === 'active', 'Mitglied kündigt: bleibt bis end_date aktiv, cancelled_at gesetzt');
    $last = $g['calls'][count($g['calls']) - 1];
    T::same(['POST', 'cancel_at_period_end=true'], [$last['method'], $last['body']], 'Stripe: cancel_at_period_end');
    T::same('Das Abo ist bereits gekündigt.', (string) ($g['service']->cancelMemberSubscription(9)['message'] ?? ''), 'zweite Kündigung ohne erneuten Anbieteraufruf');

    $g['db']->insert('user_subscriptions', ['user_id' => 11, 'plan_id' => 3, 'status' => 'active', 'end_date' => '2099-01-01 00:00:00', 'provider' => 'mollie', 'provider_subscription_id' => 'sub_moll1']);
    pyOrder($g['db'], ['order_number' => 'BST-M1', 'user_id' => 11, 'provider' => 'mollie', 'status' => 'paid', 'payment_ref' => 'tr_pay11']);
    $g['responses']['GET https://api.mollie.com/v2/payments/tr_pay11'] = ['status' => 200, 'body' => '{"id":"tr_pay11","customerId":"cst_kunde1"}'];
    $g['responses']['DELETE https://api.mollie.com/v2/customers/cst_kunde1/subscriptions/sub_moll1'] = ['status' => 200, 'body' => '{"id":"sub_moll1","status":"canceled"}'];
    T::check(!empty($g['service']->cancelMemberSubscription(11)['success']), 'Mollie: Kündigung über die Kunden-ID der letzten Zahlung');
    $failed = new MollieGateway(pySettings(), static fn (): array => ['status' => 500, 'body' => '{"detail":"Fehler"}']);
    T::check(empty($failed->cancelRecurring('sub_moll1', ['customer_id' => 'cst_kunde1'])['success']), 'Fehler beim Anbieter wird gemeldet');
    T::check(!empty((new StripeGateway(pySettings(), static fn (): array => ['status' => 404, 'body' => '{}'], static fn (): int => PY_NOW))->cancelRecurring('sub_weg1')['success']), 'bereits gelöschtes Stripe-Abo gilt als beendet');

    $src = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/core/SubscriptionManager.php');
    T::check(str_contains($src, 'PaymentService::getInstance()->endRecurring($row, \'plan_change\');') && str_contains($src, 'PaymentService::$assigningProviderSubscriptionId'), 'Tarifwechsel beendet das alte Anbieter-Abo, nicht das neue');
    $member = (string) file_get_contents(dirname(__DIR__, 2) . '/CMS/member/subscription.php');
    T::check(str_contains($member, "verifyCsrf('subscription_cancel')") && str_contains($member, 'name="confirm_cancel"') && !str_contains($member, 'onsubmit='), 'Mitglieder-Kündigung: CSRF, Bestätigung, ohne Inline-Skript (CSP)');
});

T::run('FUN-410-38: fehlgeschlagene Verlängerung nennt die Bestellung', static function (): void {
    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_rf38']);
    $paid = pyStripeBody('evt_p38', 'checkout.session.completed', ['id' => 'cs_rf38', 'payment_status' => 'paid', 'amount_total' => 1199, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $id], 'subscription' => 'sub_fail38']);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($paid), $paid);
    $seen = new \ArrayObject();
    Hooks::addAction('cms_payment_failed', static function (int $orderId, string $provider, array $event) use ($seen): void {
        $seen[] = [$orderId, !empty($event['renewal'])];
    });
    $fail = pyStripeBody('evt_f38', 'invoice.payment_failed', ['id' => 'in_f38', 'subscription' => 'sub_fail38', 'amount_due' => 1199, 'amount_paid' => 0, 'currency' => 'eur']);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($fail), $fail);
    T::same([[$id, true]], $seen->getArrayCopy(), 'cms_payment_failed mit der Bestellung des Abos und renewal=true');
});

T::run('Audit 4.2.0: Bestellnummer aus der echten ID (DB-420-01)', static function (): void {
    $ts = 1763200000; // 2025-11-15
    $fixed = static fn (int $n): string => str_repeat("\xAB", $n);
    T::same('BST' . date('Ym', $ts) . '-0042', P::formatOrderNumber('BST{Y}{M}-{ID}', 42, $ts, $fixed), 'Standardformat mit der echten ID');
    T::same('BST' . date('Ym', $ts) . '-123456', P::formatOrderNumber('BST{Y}{M}-{ID}', 123456, $ts, $fixed), 'lange IDs werden nicht gekürzt');
    T::same('X' . date('d', $ts) . 'ABAB-0042', P::formatOrderNumber('X{D}{R}', 42, $ts, $fixed), 'ohne {ID} wird -{ID} angehängt; {R} aus random_bytes');
    T::check(P::formatOrderNumber('BST{Y}{M}-{ID}', 7, $ts) !== P::formatOrderNumber('BST{Y}{M}-{ID}', 8, $ts), 'verschiedene IDs ergeben verschiedene Nummern');
    T::same('BST' . date('Ym', $ts) . '-0042', P::formatOrderNumber("<b>{ID}\n", 42, $ts, $fixed), 'unzulässige Zeichen: Rückfall auf das Standardformat');
    T::same('BST' . date('Ym', $ts) . '-0042', P::formatOrderNumber(str_repeat('A', 60) . '{ID}', 42, $ts, $fixed), 'zu lang (Spalte 64, Verlängerung -Vxxxxxx): Rückfall');
    T::same('BST' . date('Ym', $ts) . '-0042', P::formatOrderNumber('   ', 42, $ts, $fixed), 'leeres Format: Rückfall');
    $tmp = P::provisionalOrderNumber($fixed);
    T::same('TMP-' . str_repeat('ab', 16), $tmp, 'vorläufige Nummer: TMP- und 32 Hex-Zeichen');
    T::check(P::provisionalOrderNumber() !== P::provisionalOrderNumber(), 'vorläufige Nummern sind zufällig');

    // Ablauf wie orders.php gegen eine Tabelle mit eindeutiger order_number: zwei Bestellungen hintereinander.
    $db = pyDatabase();
    $numbers = [];
    foreach ([1, 2] as $unused) {
        $id = $db->insert('orders', ['order_number' => P::provisionalOrderNumber(), 'plan_id' => 3, 'status' => 'pending']);
        T::check(is_int($id) && $id > 0, 'Einfügen mit vorläufiger Nummer gelingt');
        $final = P::formatOrderNumber('BST{Y}{M}-{ID}', (int) $id, $ts);
        $db->update('orders', ['order_number' => $final], ['id' => (int) $id]);
        $numbers[] = (string) $db->get_var('SELECT order_number FROM cms_orders WHERE id = ?', [(int) $id]);
    }
    T::same(['BST' . date('Ym', $ts) . '-0001', 'BST' . date('Ym', $ts) . '-0002'], $numbers, 'zweite Bestellung scheitert nicht an der eindeutigen Nummer');

    $orders = pySource('orders.php');
    T::check(!str_contains($orders, 'FROM information_schema') && !str_contains($orders, 'uniqid('), 'orders.php: keine Nummer aus information_schema oder uniqid()');
    T::check(str_contains($orders, 'PaymentService::provisionalOrderNumber()') && str_contains($orders, 'PaymentService::formatOrderNumber($format, (int) $orderId, time())'), 'orders.php: vorläufige Nummer, dann endgültige aus der ID');
    T::check(preg_match('/if \(!\$success\) \{\s*\/\/[^\n]*\n\s*\$error = /', $orders) === 1, 'orders.php: gescheitertes Einfügen zeigt eine Fehlermeldung');
});

T::run('Audit 4.2.0: Formularfelder des Checkouts (SEC-420-01)', static function (): void {
    $orders = pySource('orders.php');
    T::check(!preg_match('/trim\(\$_POST\[/', $orders) && !preg_match('/htmlspecialchars\(\$_POST\[/', $orders), 'kein trim()/htmlspecialchars() direkt auf $_POST (Array → TypeError)');
    T::check(str_contains($orders, "function cms_checkout_post_string(string \$key, int \$maxLength = 190): string") && str_contains($orders, 'if (!is_string($value)) {'), 'Helfer nimmt nur Zeichenketten an');
    T::check(str_contains($orders, "cms_checkout_post_string('zip', 20)") && str_contains($orders, "cms_checkout_post_string('email', 190)"), 'Längengrenzen je Feld');
    T::check(str_contains($orders, "verifyToken(is_string(\$_POST['csrf_token'] ?? null) ? \$_POST['csrf_token'] : '', 'checkout_process')"), 'CSRF-Token nur als Zeichenkette');
});

T::run('Audit 4.2.0: Zeitzone der Abo-Spalten (DB-420-02)', static function (): void {
    $previous = date_default_timezone_get();
    date_default_timezone_set('Europe/Berlin');
    try {
        $f = pyFixture();
        $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_tz']);
        $paid = pyStripeBody('evt_tz', 'checkout.session.completed', ['id' => 'cs_tz', 'payment_status' => 'paid', 'amount_total' => 1199, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $id], 'subscription' => 'sub_tz']);
        $f['service']->handleWebhook('stripe', pyStripeHeaders($paid), $paid);
        T::same(date('Y-m-d H:i:s', PY_NOW), (string) pyOrderRow($f['db'], $id)['paid_at'], 'paid_at in Ortszeit wie created_at aus orders.php');
        $f['clock']['now'] = PY_NOW + 86400 * 30;
        $end = PY_NOW + 86400 * 61;
        $cycle = pyStripeBody('evt_tz2', 'invoice.paid', ['id' => 'in_tz', 'billing_reason' => 'subscription_cycle', 'subscription' => 'sub_tz', 'amount_paid' => 1199, 'currency' => 'eur',
            'lines' => ['data' => [['period' => ['end' => $end]]]]]);
        $f['service']->handleWebhook('stripe', pyStripeHeaders($cycle, PY_NOW + 86400 * 30), $cycle);
        $sub = (array) $f['db']->get_row('SELECT * FROM cms_user_subscriptions WHERE provider_subscription_id = ?', ['sub_tz']);
        T::same(gmdate('Y-m-d H:i:s', $end), (string) $sub['current_period_end'], 'current_period_end bleibt UTC (Anbieter-Periode)');
        T::same([date('Y-m-d H:i:s', $end), date('Y-m-d H:i:s', $end)], [(string) $sub['end_date'], (string) $sub['next_billing_date']], 'end_date und next_billing_date in Ortszeit (Leser vergleichen mit NOW())');
        T::check((string) $sub['end_date'] !== (string) $sub['current_period_end'], 'in Europe/Berlin weichen Ortszeit und UTC ab (Test greift)');
        $copy = (array) $f['db']->get_row("SELECT * FROM cms_orders WHERE notes = 'Automatische Verlängerung'");
        T::same([date('Y-m-d H:i:s', PY_NOW + 86400 * 30), date('Y-m-d H:i:s', PY_NOW + 86400 * 30)], [(string) ($copy['paid_at'] ?? ''), (string) ($copy['created_at'] ?? '')], 'Folgebestellung in Ortszeit');
    } finally {
        date_default_timezone_set($previous);
    }
});

T::run('42X-13: Hinweis „Nächste Verlängerung“ rechnet current_period_end (UTC) in Ortszeit um', static function (): void {
    $previous = date_default_timezone_get();
    date_default_timezone_set('Europe/Berlin');
    try {
        $manager = (new \ReflectionClass(\CMS\SubscriptionManager::class))->newInstanceWithoutConstructor();
        $due = static fn (array $row): ?\DateTimeImmutable => \Closure::bind(fn () => $this->resolveSubscriptionDueDate($row), $manager, \CMS\SubscriptionManager::class)();
        // Periodenende 28.03.2027 23:30 UTC liegt nach der Umstellung auf Sommerzeit: Ortszeit 29.03.2027 01:30 (CEST).
        $row = ['current_period_end' => '2027-03-28 23:30:00', 'end_date' => '2027-03-29 01:30:00', 'next_billing_date' => '2027-03-29 01:30:00'];
        T::same('2027-03-29 01:30', $due($row)?->format('Y-m-d H:i'), 'UTC-Periodenende als Ortszeit (Tag und Stunde wie end_date)');
        T::same('Europe/Berlin', $due($row)?->getTimezone()->getName(), 'Ergebnis in der Zeitzone von PHP');
        T::same('2026-12-01 10:00', $due(['current_period_end' => '2026-12-01 09:00:00'])?->format('Y-m-d H:i'), 'Winterzeit: +1 Stunde');
        T::same('2026-12-24 00:00', $due(['end_date' => '2026-12-24 00:00:00'])?->format('Y-m-d H:i'), 'ohne current_period_end: end_date unverändert (Ortszeit)');
        T::same('2026-12-24 00:00', $due(['current_period_end' => 'kein Datum', 'end_date' => '2026-12-24 00:00:00'])?->format('Y-m-d H:i'), 'ungültiges current_period_end: Rückfall auf end_date');
    } finally {
        date_default_timezone_set($previous);
    }
});

T::run('W4.2: Periodenende am Monatsletzten (AP-08 INFO-6)', static function (): void {
    $utc = new DateTimeZone('UTC');
    $at = static fn (string $time, string $zone = 'UTC'): int => (new DateTimeImmutable($time, new DateTimeZone($zone)))->getTimestamp();
    $fmt = static fn (?int $ts, string $zone = 'UTC'): ?string => $ts === null ? null : (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone($zone))->format('Y-m-d H:i');
    foreach ([
        ['2026-01-31 12:00', 'monthly', 1, '2026-02-28 12:00'],
        ['2028-01-31 12:00', 'monthly', 1, '2028-02-29 12:00'],
        ['2026-03-31 08:15', 'monthly', 1, '2026-04-30 08:15'],
        ['2026-12-31 23:59', 'monthly', 1, '2027-01-31 23:59'],
        ['2026-01-15 10:00', 'monthly', 1, '2026-02-15 10:00'],
        ['2026-02-28 10:00', 'monthly', 1, '2026-03-28 10:00'],
        ['2028-02-29 10:00', 'yearly', 1, '2029-02-28 10:00'],
        ['2026-03-31 10:00', 'yearly', 1, '2027-03-31 10:00'],
        ['2026-03-31 10:00', 'monthly', -1, '2026-02-28 10:00'],
        ['2026-01-31 10:00', 'monthly', -1, '2025-12-31 10:00'],
        ['2028-02-29 10:00', 'yearly', -1, '2027-02-28 10:00'],
        ['2026-05-31 10:00', 'monthly', 3, '2026-08-31 10:00'],
        ['2026-05-31 10:00', 'monthly', -15, '2025-02-28 10:00'],
    ] as [$from, $cycle, $steps, $to]) {
        T::same($to, $fmt(BillingCycle::shift($at($from), $cycle, $steps)), sprintf('%s %s %+d → %s', $from, $cycle, $steps, $to));
    }
    T::same([null, null], [BillingCycle::shift($at('2026-01-31'), 'lifetime'), P::periodEnd($at('2026-01-31'), 'once')], 'ohne Zeitraum: null');
    $berlin = new DateTimeZone('Europe/Berlin');
    $early = $at('2026-03-31 00:30', 'Europe/Berlin');
    T::same(['2026-04-30 00:30', '2026-05-01 00:30'], [$fmt(BillingCycle::shift($early, 'monthly', 1, $berlin), 'Europe/Berlin'), $fmt(BillingCycle::shift($early, 'monthly'), 'Europe/Berlin')], 'Zeitzone zählt: 31.03. 00:30 Berlin ist in UTC noch der 30.03.');
    T::same('2026-02-28 12:00', $fmt(P::periodEnd($at('2026-01-31 12:00'), 'monthly')), 'PaymentService::periodEnd nutzt BillingCycle');
    $previous = date_default_timezone_get();
    date_default_timezone_set('Europe/Berlin');
    try {
        T::same('2026-02-28 00:30', $fmt(P::periodEnd($at('2026-01-31 00:30', 'Europe/Berlin'), 'monthly'), 'Europe/Berlin'), 'periodEnd in der Zeitzone der Seite (31.01. 00:30 Berlin → 28.02., nicht 01.03.)');
    } finally {
        date_default_timezone_set($previous);
    }
    T::same('2026-02-28 12:00', $fmt(BillingCycle::addMonths(new DateTimeImmutable('2026-01-31 12:00', $utc), 1)->getTimestamp()), 'addMonths');
    T::same(1, (int) BillingCycle::addMonths(new DateTimeImmutable('2026-01-01 00:00', $utc), 0)->format('j'), 'null Monate: unverändert');
    T::check(str_contains((string) file_get_contents(ABSPATH . 'core/SubscriptionManager.php'), '\\CMS\\Services\\Payments\\BillingCycle::shift(time(), $billingCycle, 1, new \\DateTimeZone(date_default_timezone_get()))'), 'SubscriptionManager: gleiche Rechnung in Ortszeit');
});

T::run('W4.2: Erstattung beendet das Abo nur für die aktuelle Periode (AP-08 INFO-4)', static function (): void {
    $refunded = new \ArrayObject();
    $hook = static function (int $orderId) use ($refunded): void {
        $refunded[] = $orderId;
    };
    Hooks::addAction('cms_payment_refunded', $hook);
    $refund = static fn (string $id, string $intent): string => pyStripeBody($id, 'charge.refunded', ['refunded' => true, 'amount_refunded' => 1199, 'payment_intent' => $intent, 'currency' => 'eur']);
    $f = pyFixture();
    $first = pyOrder($f['db'], ['order_number' => 'BST-A1', 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_old']);
    $renewal = pyOrder($f['db'], ['order_number' => 'BST-A2', 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_new']);
    pyOrder($f['db'], ['order_number' => 'BST-X1', 'user_id' => 8, 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_other_user']);
    pyOrder($f['db'], ['order_number' => 'BST-X2', 'plan_id' => 4, 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_other_plan']);
    $f['db']->insert('user_subscriptions', ['user_id' => 7, 'plan_id' => 3, 'status' => 'active', 'end_date' => '2099-01-01 00:00:00', 'provider' => 'stripe', 'provider_subscription_id' => 'sub_keep']);
    $body = $refund('evt_rf_old', 'pi_old');
    $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    $sub = (array) $f['db']->get_row('SELECT * FROM cms_user_subscriptions WHERE user_id = 7');
    T::same(['refunded', 'active', null], [pyOrderRow($f['db'], $first)['status'], $sub['status'], $sub['cancelled_at']], 'frühere Periode erstattet: Bestellung refunded, Abo läuft weiter');
    T::same([], array_values(array_filter($f['calls']->getArrayCopy(), static fn (array $c): bool => $c['method'] === 'DELETE')), 'Anbieter-Abo bleibt');
    $event = (array) $f['db']->get_row("SELECT status, error FROM cms_payment_events WHERE provider_event_id = 'evt_rf_old'");
    T::same(['processed', 'Erstattung einer früheren Periode: Das Abo läuft weiter, weil eine neuere Zahlung die aktuelle Periode deckt.'], [$event['status'], $event['error']], 'Ereignis mit Hinweis');
    T::same([$first], $refunded->getArrayCopy(), 'cms_payment_refunded trotzdem');

    $f['responses']['DELETE https://api.stripe.com/v1/subscriptions/sub_keep'] = ['status' => 200, 'body' => '{"id":"sub_keep","status":"canceled"}'];
    $body = $refund('evt_rf_new', 'pi_new');
    $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    $sub = (array) $f['db']->get_row('SELECT * FROM cms_user_subscriptions WHERE user_id = 7');
    T::same(['refunded', 'cancelled'], [pyOrderRow($f['db'], $renewal)['status'], $sub['status']], 'aktuelle Periode erstattet: Abo endet');
    T::same(1, count(array_filter($f['calls']->getArrayCopy(), static fn (array $c): bool => $c['method'] === 'DELETE')), 'Anbieter-Abo gelöscht');
    T::same([$first, $renewal], $refunded->getArrayCopy(), 'Hook je Erstattung');

    // Ältere bezahlte Bestellungen sowie neuere anderer Konten, anderer Pakete oder ohne Zahlung zählen nicht.
    $g = pyFixture();
    pyOrder($g['db'], ['order_number' => 'BST-B0', 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_b0']);
    $only = pyOrder($g['db'], ['order_number' => 'BST-B1', 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_only']);
    pyOrder($g['db'], ['order_number' => 'BST-B2', 'user_id' => 8, 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_b2']);
    pyOrder($g['db'], ['order_number' => 'BST-B3', 'plan_id' => 4, 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_b3']);
    pyOrder($g['db'], ['order_number' => 'BST-B4', 'provider' => 'stripe', 'status' => 'pending']);
    pyOrder($g['db'], ['order_number' => 'BST-B5', 'provider' => 'stripe', 'status' => 'refunded', 'payment_ref' => 'pi_b5']);
    $g['db']->insert('user_subscriptions', ['user_id' => 7, 'plan_id' => 3, 'status' => 'active', 'end_date' => '2099-01-01 00:00:00']);
    $body = $refund('evt_rf_only', 'pi_only');
    $g['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same(['refunded', 'cancelled'], [pyOrderRow($g['db'], $only)['status'], (string) $g['db']->get_var('SELECT status FROM cms_user_subscriptions WHERE user_id = 7')], 'nur ältere bezahlte oder fremde, offene, erstattete neuere Bestellungen: Abo endet');
    Hooks::removeAction('cms_payment_refunded', $hook);
});

T::run('Audit 4.3 F7-7: Erstattung und Vorlage nach Zahlungszeit (paid_at), nicht nach ID', static function (): void {
    $refund = static fn (string $id, string $intent): string => pyStripeBody($id, 'charge.refunded', ['refunded' => true, 'amount_refunded' => 1199, 'payment_intent' => $intent, 'currency' => 'eur']);
    $deletes = static fn (array $f): int => count(array_filter($f['calls']->getArrayCopy(), static fn (array $c): bool => $c['method'] === 'DELETE'));
    $subStatus = static fn (array $f): string => (string) $f['db']->get_var('SELECT status FROM cms_user_subscriptions WHERE user_id = 7 AND plan_id = 3');
    // Zwei offene Bestellungen desselben Pakets, in umgekehrter Reihenfolge bezahlt: A (kleinere ID) zuletzt, B (größere ID) zuerst.
    $setup = static function (): array {
        $f = pyFixture();
        $a = pyOrder($f['db'], ['order_number' => 'BST-F1', 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_f1', 'paid_at' => '2025-11-20 10:00:00']);
        $b = pyOrder($f['db'], ['order_number' => 'BST-F2', 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_f2', 'paid_at' => '2025-11-16 10:00:00']);
        $f['db']->insert('user_subscriptions', ['user_id' => 7, 'plan_id' => 3, 'status' => 'active', 'end_date' => '2099-01-01 00:00:00', 'provider' => 'stripe', 'provider_subscription_id' => 'sub_f7aa']);
        $f['responses']['DELETE https://api.stripe.com/v1/subscriptions/sub_f7aa'] = ['status' => 200, 'body' => '{"id":"sub_f7aa","status":"canceled"}'];

        return [$f, $a, $b];
    };

    // 2) Früher bezahlte Bestellung (größere ID) erstattet: A deckt die aktuelle Periode, das Abo läuft weiter.
    [$f, $a, $b] = $setup();
    $body = $refund('evt_f7_b', 'pi_f2');
    $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same(['refunded', 'active'], [pyOrderRow($f['db'], $b)['status'], $subStatus($f)], 'früher bezahlte Bestellung mit größerer ID erstattet: Abo läuft weiter');
    T::same(['processed', 'Erstattung einer früheren Periode: Das Abo läuft weiter, weil eine neuere Zahlung die aktuelle Periode deckt.'], array_values((array) $f['db']->get_row("SELECT status, error FROM cms_payment_events WHERE provider_event_id = 'evt_f7_b'")), 'Ereignis mit Hinweis „frühere Periode“');
    T::same(0, $deletes($f), 'Anbieter-Abo bleibt');

    // 3) Zuletzt bezahlte Bestellung (kleinere ID) erstattet: Abo endet.
    [$f, $a] = $setup();
    $body = $refund('evt_f7_a', 'pi_f1');
    $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same(['refunded', 'cancelled'], [pyOrderRow($f['db'], $a)['status'], $subStatus($f)], 'zuletzt bezahlte Bestellung mit kleinerer ID erstattet: Abo endet');
    T::same(1, $deletes($f), 'Anbieter-Abo gelöscht');
    T::same('', (string) $f['db']->get_var("SELECT COALESCE(error, '') FROM cms_payment_events WHERE provider_event_id = 'evt_f7_a'"), 'Ereignis ohne Hinweis');

    // 4) Gleiche Zahlungszeit: die größere ID gilt als neuer. Ohne paid_at zählt created_at.
    $g = pyFixture();
    $t1 = pyOrder($g['db'], ['order_number' => 'BST-G1', 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_g1', 'paid_at' => '2025-11-20 10:00:00']);
    pyOrder($g['db'], ['order_number' => 'BST-G2', 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_g2', 'paid_at' => '2025-11-20 10:00:00']);
    $g['db']->insert('user_subscriptions', ['user_id' => 7, 'plan_id' => 3, 'status' => 'active', 'end_date' => '2099-01-01 00:00:00']);
    $body = $refund('evt_f7_tie', 'pi_g1');
    $g['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same(['refunded', 'active'], [pyOrderRow($g['db'], $t1)['status'], $subStatus($g)], 'gleiche Zahlungszeit, kleinere ID erstattet: Abo läuft weiter');
    $h = pyFixture();
    $paid = pyOrder($h['db'], ['order_number' => 'BST-H1', 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_h1', 'paid_at' => '2025-11-20 10:00:00', 'created_at' => '2025-11-20 09:00:00']);
    pyOrder($h['db'], ['order_number' => 'BST-H0', 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_h0', 'paid_at' => null, 'created_at' => '2025-11-25 00:00:00']);
    $h['db']->insert('user_subscriptions', ['user_id' => 7, 'plan_id' => 3, 'status' => 'active', 'end_date' => '2099-01-01 00:00:00']);
    $body = $refund('evt_f7_created', 'pi_h1');
    $h['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same(['refunded', 'active'], [pyOrderRow($h['db'], $paid)['status'], $subStatus($h)], 'Bestellung ohne paid_at, aber später angelegt (created_at), gilt als neuer: Abo läuft weiter');
    $k = pyFixture();
    pyOrder($k['db'], ['order_number' => 'BST-K0', 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_k0', 'paid_at' => null, 'created_at' => '2025-11-10 00:00:00']);
    $latest = pyOrder($k['db'], ['order_number' => 'BST-K1', 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_k1', 'paid_at' => '2025-11-20 10:00:00']);
    $k['db']->insert('user_subscriptions', ['user_id' => 7, 'plan_id' => 3, 'status' => 'active', 'end_date' => '2099-01-01 00:00:00']);
    $body = $refund('evt_f7_k', 'pi_k1');
    $k['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same(['refunded', 'cancelled'], [pyOrderRow($k['db'], $latest)['status'], $subStatus($k)], 'ältere Bestellung ohne paid_at (created_at früher) zählt nicht: Abo endet');

    // 5) Vorlage der Folgebestellung: die zuletzt bezahlte Bestellung (A, monatlich 11,99), nicht die mit größerer ID (B, jährlich 119,90).
    $t = pyFixture();
    pyOrder($t['db'], ['order_number' => 'BST-T1', 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_t1', 'paid_at' => '2025-11-20 10:00:00']);
    pyOrder($t['db'], ['order_number' => 'BST-T2', 'provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_t2', 'paid_at' => '2025-11-16 10:00:00',
        'amount' => 100.76, 'tax_amount' => 19.14, 'total_amount' => 119.90, 'billing_cycle' => 'yearly']);
    $t['db']->insert('user_subscriptions', ['user_id' => 7, 'plan_id' => 3, 'status' => 'active', 'billing_cycle' => 'monthly', 'end_date' => '2099-01-01 00:00:00', 'provider' => 'stripe', 'provider_subscription_id' => 'sub_f7tt']);
    $t['clock']['now'] = PY_NOW + 86400 * 30;
    $cycle = pyStripeBody('evt_f7_r', 'invoice.paid', ['id' => 'in_f7', 'billing_reason' => 'subscription_cycle', 'subscription' => 'sub_f7tt', 'amount_paid' => 1199, 'currency' => 'eur']);
    $t['service']->handleWebhook('stripe', pyStripeHeaders($cycle, PY_NOW + 86400 * 30), $cycle);
    $copy = (array) $t['db']->get_row("SELECT * FROM cms_orders WHERE notes = 'Automatische Verlängerung'");
    T::same(['BST-T1', '11.99', 'monthly'], [preg_replace('/-V[0-9a-f]{6}$/', '', (string) ($copy['order_number'] ?? '')), number_format((float) ($copy['total_amount'] ?? 0), 2, '.', ''), $copy['billing_cycle'] ?? null], 'Folgebestellung nach der zuletzt bezahlten Bestellung');
    $event = (array) $t['db']->get_row("SELECT status, error FROM cms_payment_events WHERE provider_event_id = 'evt_f7_r'");
    T::same(['processed', ''], [$event['status'] ?? null, (string) ($event['error'] ?? '')], 'Verlängerung ohne Hinweis „abweichender Betrag“');

    // 6) Manuell auf „bezahlt“ gesetzt hält die Zahlungszeit einmal fest.
    T::check(str_contains(pySource('admin/modules/subscriptions/OrdersModule.php'), "paid_at = CASE WHEN paid_at IS NOT NULL THEN paid_at WHEN ? = 'paid' THEN ? WHEN"), 'OrdersModule: manuell bezahlt setzt paid_at einmal');
});

T::run('W4.2: livemode und getrennte Webhook-Geheimnisse (AP-08 INFO-1)', static function (): void {
    $live = ['test_mode' => '0', 'stripe_secret_live' => 'sk_live_abcdefghijklmnop', 'stripe_webhook_secret_live' => PY_WHSEC, 'mollie_key_live' => 'live_abcdefghijklmnopqrstuvwxyz'];
    foreach ([
        'Testmodus, Live-Ereignis' => [[], true, 400],
        'Testmodus, Test-Ereignis' => [[], false, 200],
        'Live-Modus, Test-Ereignis' => [$live, false, 400],
        'Live-Modus, Live-Ereignis' => [$live, true, 200],
        'ohne livemode' => [[], null, 400],
    ] as $label => [$settings, $livemode, $status]) {
        $f = pyFixture($settings);
        $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_lm']);
        $object = ['id' => 'cs_lm', 'payment_status' => 'paid', 'amount_total' => 1199, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $id]];
        $body = $livemode === null ? (string) json_encode(['id' => 'evt_lm', 'type' => 'checkout.session.completed', 'data' => ['object' => $object]]) : pyStripeBody('evt_lm', 'checkout.session.completed', $object, $livemode);
        T::same($status, $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body)['status'], $label . ': HTTP ' . $status);
        T::same([$status === 200 ? 'paid' : 'pending', $status === 200 ? 1 : 0], [pyOrderRow($f['db'], $id)['status'], (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_payment_events')], $label . ': ' . ($status === 200 ? 'verbucht' : 'nichts verbucht, kein Ereignis gespeichert'));
    }
    $stripe = new StripeGateway(pySettings(), static fn (): array => ['status' => 404, 'body' => '{}'], static fn (): int => PY_NOW);
    $body = pyStripeBody('evt_x', 'checkout.session.completed', [], true);
    T::same(['valid' => false, 'error' => 'Live-Ereignis im Testmodus abgelehnt.'], $stripe->parseWebhook(pyStripeHeaders($body), $body), 'Grund: Live-Ereignis im Testmodus');
    $body = (string) json_encode(['id' => 'evt_x', 'type' => 'x', 'livemode' => 'false']);
    T::same('Ereignis ohne livemode abgelehnt.', $stripe->parseWebhook(pyStripeHeaders($body), $body)['error'] ?? '', 'livemode als Text gilt nicht');
    $liveGateway = new StripeGateway(pySettings($live), static fn (): array => ['status' => 404, 'body' => '{}'], static fn (): int => PY_NOW);
    $body = pyStripeBody('evt_x', 'checkout.session.completed', [], false);
    T::same('Test-Ereignis im Live-Modus abgelehnt.', $liveGateway->parseWebhook(pyStripeHeaders($body), $body)['error'] ?? '', 'Grund: Test-Ereignis im Live-Modus');

    $writes = [];
    $writer = static function (string $key, string $value, bool $secret) use (&$writes): void {
        $writes[] = $key;
    };
    $same = 'whsec_' . str_repeat('A', 24);
    $base = ['stripe_enabled' => '1', 'test_mode' => '1', 'stripe_secret_test' => 'sk_test_abcdefghijklmnop'];
    $result = PaymentSettings::save($base + ['stripe_webhook_secret_test' => $same, 'stripe_webhook_secret_live' => $same], new PaymentSettings([]), $writer);
    T::same([false, ['Stripe Webhook-Geheimnis: Test und Live müssen verschieden sein (je ein eigener Webhook im Stripe-Dashboard).'], []], [$result['success'], $result['details'] ?? [], $writes], 'gleiches Geheimnis in Test und Live: abgelehnt, nichts gespeichert');
    $result = PaymentSettings::save($base + ['stripe_webhook_secret_live' => $same], new PaymentSettings(['stripe_webhook_secret_test' => $same]), $writer);
    T::same(false, $result['success'], 'auch gegen das gespeicherte Test-Geheimnis');
    $result = PaymentSettings::save($base + ['stripe_webhook_secret_test' => $same, 'stripe_webhook_secret_live' => 'whsec_' . str_repeat('B', 24)], new PaymentSettings([]), $writer);
    T::same(true, $result['success'], 'verschiedene Geheimnisse: gespeichert');
    $writes = [];
    T::same(true, PaymentSettings::save($base + ['stripe_webhook_secret_test' => $same], new PaymentSettings([]), $writer)['success'], 'nur Test-Geheimnis: gespeichert');
    T::same(true, PaymentSettings::save(['test_mode' => '1'], new PaymentSettings([]), $writer)['success'], 'ohne beide Webhook-Geheimnisse (leer = gleich): kein Fehler');
});

T::run('W4.3: Zahlung nach Storno (AP-08 INFO-3)', static function (): void {
    $paid = static fn (string $eventId, string $session, int $orderId, int $amount = 1199): string => pyStripeBody($eventId, 'checkout.session.completed',
        ['id' => $session, 'payment_status' => 'paid', 'amount_total' => $amount, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $orderId], 'payment_intent' => 'pi_' . $eventId]);
    $fired = new \ArrayObject();
    $hook = static function (int $orderId) use ($fired): void {
        $fired[] = $orderId;
    };
    Hooks::addAction('cms_payment_succeeded', $hook);
    $event = static fn (array $f, string $id): array => (array) $f['db']->get_row('SELECT status, error, order_id FROM cms_payment_events WHERE provider_event_id = ?', [$id]);
    $note = 'Zahlung nach Storno: Bestellung bleibt storniert, Betrag beim Anbieter erstatten.';

    $f = pyFixture();
    $id = pyOrder($f['db'], ['order_number' => 'BST202511-0042', 'provider' => 'stripe', 'provider_checkout_id' => 'cs_c', 'status' => 'cancelled']);
    $body = $paid('evt_after', 'cs_c', $id);
    T::same(200, $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body)['status'], 'Antwort 200: keine Wiederholung durch den Anbieter');
    T::same(['cancelled', null], [pyOrderRow($f['db'], $id)['status'], pyOrderRow($f['db'], $id)['payment_ref']], 'Bestellung bleibt storniert, ohne Zahlungsreferenz');
    T::same(['status' => 'failed', 'error' => $note, 'order_id' => $id], $event($f, 'evt_after'), 'Ereignis fehlgeschlagen mit Hinweis');
    T::same([[], []], [$f['assigned']->getArrayCopy(), $fired->getArrayCopy()], 'kein Abo, kein cms_payment_succeeded');
    T::same([['order_id' => $id, 'order_number' => 'BST202511-0042', 'provider' => 'stripe', 'amount_cents' => 1199, 'currency' => 'EUR']], $f['afterCancel']['reports'], 'genau eine Meldung mit Bestellung, Anbieter und Betrag');
    $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same(1, count($f['afterCancel']['reports']), 'Wiederholung des Ereignisses: keine zweite Meldung');

    $cheap = $paid('evt_after_cheap', 'cs_c', $id, 100);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($cheap), $cheap);
    T::check(str_contains((string) $event($f, 'evt_after_cheap')['error'], 'Betrag passt nicht') && count($f['afterCancel']['reports']) === 1, 'falscher Betrag: Betragsfehler, keine Meldung');

    $failed = pyOrder($f['db'], ['order_number' => 'BST202511-0043', 'provider' => 'stripe', 'provider_checkout_id' => 'cs_f', 'status' => 'failed']);
    $body = $paid('evt_failed_paid', 'cs_f', $failed);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same(['paid', 1], [pyOrderRow($f['db'], $failed)['status'], count($f['afterCancel']['reports'])], 'fehlgeschlagene Bestellung wird wie bisher bezahlt');
    $refunded = pyOrder($f['db'], ['order_number' => 'BST202511-0044', 'provider' => 'stripe', 'provider_checkout_id' => 'cs_r', 'status' => 'refunded']);
    $body = $paid('evt_refunded_paid', 'cs_r', $refunded);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same(['ignored', 1], [$event($f, 'evt_refunded_paid')['status'], count($f['afterCancel']['reports'])], 'erstattete Bestellung: ignoriert wie bisher');

    // Paralleler Storno zwischen Lesen und Umstellen auf „bezahlt“.
    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_race']);
    $once = new \ArrayObject(['done' => false]);
    $f['db']->beforeExecute = static function (string $sql) use ($f, $once): void {
        if (!$once['done'] && str_starts_with(ltrim($sql), "UPDATE cms_orders SET status = 'paid'")) {
            $once['done'] = true;
            $f['db']->sqlite->exec("UPDATE cms_orders SET status = 'cancelled'");
        }
    };
    $body = $paid('evt_race', 'cs_race', $id);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same(['cancelled', 'failed', 1], [pyOrderRow($f['db'], $id)['status'], $event($f, 'evt_race')['status'], count($f['afterCancel']['reports'])], 'parallel storniert: als Zahlung nach Storno gemeldet');
    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_race2']);
    $once = new \ArrayObject(['done' => false]);
    $f['db']->beforeExecute = static function (string $sql) use ($f, $once): void {
        if (!$once['done'] && str_starts_with(ltrim($sql), "UPDATE cms_orders SET status = 'paid'")) {
            $once['done'] = true;
            $f['db']->sqlite->exec("UPDATE cms_orders SET status = 'paid'");
        }
    };
    $body = $paid('evt_race2', 'cs_race2', $id);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same(['paid', 'ignored', []], [pyOrderRow($f['db'], $id)['status'], $event($f, 'evt_race2')['status'], $f['afterCancel']['reports']], 'parallel bezahlt: ignoriert, keine Meldung');

    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_paral', 'status' => 'paid']);
    $body = $paid('evt_paid_again', 'cs_paral', $id);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same(['ignored', []], [$event($f, 'evt_paid_again')['status'], $f['afterCancel']['reports']], 'schon bezahlt: ignoriert, keine Meldung');

    $f = pyFixture();
    $f['afterCancel']['throw'] = true;
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_t', 'status' => 'cancelled']);
    $body = $paid('evt_throw', 'cs_t', $id);
    T::same(200, $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body)['status'], 'Meldung wirft: trotzdem 200');
    T::same('failed', $event($f, 'evt_throw')['status'], 'Ereignis trotzdem gespeichert');
    Hooks::removeAction('cms_payment_succeeded', $hook);

    $source = (string) file_get_contents(ABSPATH . 'core/Services/Payments/PaymentService.php');
    T::check(str_contains($source, "\$this->reportAfterCancel();") && strpos($source, "\$this->reportAfterCancel();") > strpos($source, '$pdo->commit();'), 'Meldung erst nach dem Commit');
});

T::run('Audit 4.3 REST-02: Abo-Zahlung nach Storno beendet das Anbieter-Abo, fremde Verlängerung alarmiert', static function (): void {
    $paid = static fn (string $eventId, string $session, int $orderId, string $subscription): string => pyStripeBody($eventId, 'checkout.session.completed',
        ['id' => $session, 'mode' => 'subscription', 'payment_status' => 'paid', 'amount_total' => 1199, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $orderId],
            'subscription' => $subscription, 'customer' => 'cus_storno']);
    $deletes = static fn (array $f): array => array_values(array_map(
        static fn (array $call): string => $call['url'],
        array_filter($f['calls']->getArrayCopy(), static fn (array $call): bool => $call['method'] === 'DELETE')
    ));

    // Stornierte Abo-Bestellung, Stripe legt mit der Zahlung das Abo an: Es wird sofort beendet.
    $f = pyFixture();
    $f['responses']['DELETE https://api.stripe.com/v1/subscriptions/sub_Storno1'] = ['status' => 200, 'body' => '{"id":"sub_Storno1","status":"canceled"}'];
    $id = pyOrder($f['db'], ['order_number' => 'BST202511-0050', 'provider' => 'stripe', 'provider_checkout_id' => 'cs_sub', 'status' => 'cancelled']);
    $body = $paid('evt_sub_after', 'cs_sub', $id, 'sub_Storno1');
    T::same(200, $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body)['status'], 'Antwort 200');
    T::same('cancelled', pyOrderRow($f['db'], $id)['status'], 'Bestellung bleibt storniert');
    T::same(['https://api.stripe.com/v1/subscriptions/sub_Storno1'], $deletes($f), 'Anbieter-Abo sofort gelöscht (DELETE, nicht zum Periodenende)');
    T::same([['order_id' => $id, 'order_number' => 'BST202511-0050', 'provider' => 'stripe', 'amount_cents' => 1199, 'currency' => 'EUR',
        'subscription_id' => 'sub_Storno1', 'subscription_cancelled' => true]], $f['afterCancel']['reports'], 'Meldung nennt Abo-ID und Ergebnis, ohne Konto-ID');
    T::same([[], 0], [$f['assigned']->getArrayCopy(), (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_user_subscriptions')], 'kein Abo hier angelegt');
    T::check($f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body)['status'] === 200 && count($deletes($f)) === 1 && count($f['afterCancel']['reports']) === 1, 'Wiederholung: kein zweites Löschen, keine zweite Meldung');

    // Löschen scheitert: Meldung sagt es, damit der Admin das Abo von Hand beendet.
    $f = pyFixture();
    $f['responses']['DELETE https://api.stripe.com/v1/subscriptions/sub_Storno2'] = ['status' => 500, 'body' => '{"error":{"message":"kaputt"}}'];
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_sub2', 'status' => 'cancelled']);
    $body = $paid('evt_sub_after2', 'cs_sub2', $id, 'sub_Storno2');
    T::same(200, $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body)['status'], 'Anbieter-Fehler: trotzdem 200');
    T::same([false, 'sub_Storno2'], [$f['afterCancel']['reports'][0]['subscription_cancelled'] ?? null, $f['afterCancel']['reports'][0]['subscription_id'] ?? null], 'Meldung: nicht beendet');

    // Gehört das Anbieter-Abo zu einem aktiven Abo hier (andere Bestellung), bleibt es bestehen.
    $f = pyFixture();
    $f['db']->insert('user_subscriptions', ['user_id' => 7, 'plan_id' => 3, 'status' => 'active', 'billing_cycle' => 'monthly', 'start_date' => '2025-11-15 00:00:00',
        'provider' => 'stripe', 'provider_subscription_id' => 'sub_Aktiv1']);
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_sub3', 'status' => 'cancelled']);
    $body = $paid('evt_sub_after3', 'cs_sub3', $id, 'sub_Aktiv1');
    $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same([[], false], [$deletes($f), $f['afterCancel']['reports'][0]['subscription_cancelled'] ?? null], 'aktives Abo hier: nicht gelöscht, nur gemeldet');

    // Verlängerung für ein unbekanntes Abo: Alarm nach dem Commit, Ereignis wie bisher fehlgeschlagen.
    $f = pyFixture();
    $unknown = pyStripeBody('evt_unk', 'invoice.paid', ['id' => 'in_unk', 'billing_reason' => 'subscription_cycle', 'subscription' => 'sub_Fremd9', 'amount_paid' => 1199, 'currency' => 'eur']);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($unknown), $unknown);
    T::same('failed', (string) $f['db']->get_var("SELECT status FROM cms_payment_events WHERE provider_event_id = 'evt_unk'"), 'Ereignis fehlgeschlagen');
    T::same([['provider' => 'stripe', 'subscription_id' => 'sub_Fremd9', 'reason' => 'unknown', 'amount_cents' => 1199, 'currency' => 'EUR']], $f['renewals']->getArrayCopy(), 'Meldung: unbekanntes Abo mit Betrag');
    $f['service']->handleWebhook('stripe', pyStripeHeaders($unknown), $unknown);
    T::same(1, count($f['renewals']), 'Wiederholung des Ereignisses: keine zweite Meldung');
    $f['db']->insert('user_subscriptions', ['user_id' => 7, 'plan_id' => 3, 'status' => 'cancelled', 'billing_cycle' => 'monthly', 'start_date' => '2025-11-15 00:00:00',
        'provider' => 'stripe', 'provider_subscription_id' => 'sub_Weg1']);
    $gone = pyStripeBody('evt_gone', 'invoice.paid', ['id' => 'in_gone', 'billing_reason' => 'subscription_cycle', 'subscription' => 'sub_Weg1', 'amount_paid' => 1199, 'currency' => 'eur']);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($gone), $gone);
    T::same(['sub_Weg1', 'cancelled'], [$f['renewals'][1]['subscription_id'] ?? '', $f['renewals'][1]['reason'] ?? ''], 'gekündigtes Abo: Meldung mit Grund');
    $first = pyStripeBody('evt_first', 'invoice.paid', ['id' => 'in_first', 'billing_reason' => 'subscription_create', 'subscription' => 'sub_Neu1', 'amount_paid' => 1199, 'currency' => 'eur']);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($first), $first);
    T::same(2, count($f['renewals']), 'erste Rechnung eines Abos (subscription_create): keine Meldung');

    $source = (string) file_get_contents(ABSPATH . 'core/Services/Payments/PaymentService.php');
    T::check(strpos($source, "\$this->reportUnexpectedRenewal();") > strpos($source, '$pdo->commit();'), 'Meldung erst nach dem Commit');
});

T::run('4.4.6: Mollie-Abo beim richtigen Kunden beenden', static function (): void {
    $payment = static fn (string $id, ?string $customer): array => ['status' => 200, 'body' => (string) json_encode(['id' => $id, 'customerId' => $customer])];
    $order = static fn (array $f, string $ref, array $values = []): int => pyOrder($f['db'], $values + ['order_number' => 'B-' . $ref, 'provider' => 'mollie', 'status' => 'paid', 'payment_ref' => $ref]);
    $requests = static fn (array $f): array => array_map(static fn (array $c): string => $c['method'] . ' ' . basename($c['url']), $f['calls']->getArrayCopy());
    $row = ['id' => 1, 'user_id' => 7, 'plan_id' => 3, 'status' => 'active', 'provider' => 'mollie', 'provider_subscription_id' => 'sub_alt1'];

    // Monatlich → jährlich im selben Paket: Die neueste Bestellung gehört schon zum neuen Kunden, eine Einmalzahlung hat keinen.
    $f = pyFixture();
    $order($f, 'tr_alt1');
    $order($f, 'tr_verl1', ['notes' => 'Automatische Verlängerung']);
    $order($f, 'tr_einm1');
    $order($f, 'tr_neu1');
    $f['responses']['GET https://api.mollie.com/v2/payments/tr_alt1'] = $payment('tr_alt1', 'cst_alt1');
    $f['responses']['GET https://api.mollie.com/v2/payments/tr_einm1'] = $payment('tr_einm1', null);
    $f['responses']['GET https://api.mollie.com/v2/payments/tr_neu1'] = $payment('tr_neu1', 'cst_neu1');
    $f['responses']['DELETE https://api.mollie.com/v2/customers/cst_alt1/subscriptions/sub_alt1'] = ['status' => 200, 'body' => '{"status":"canceled"}'];
    T::same([['success' => true], []], [$f['service']->cancelRecurring($row, false), $f['openCases']->getArrayCopy()], 'beendet, kein Alarm');
    T::same(['GET tr_neu1', 'DELETE sub_alt1', 'GET tr_einm1', 'GET tr_alt1', 'DELETE sub_alt1'], $requests($f), 'nacheinander, Verlängerungen erst zuletzt');

    // Kennt es kein Kunde: hier kündbar, aber mit Alarm; nicht für ein schon gekündigtes Abo.
    $f = pyFixture();
    $order($f, 'tr_neu1');
    $f['responses']['GET https://api.mollie.com/v2/payments/tr_neu1'] = $payment('tr_neu1', 'cst_neu1');
    T::same(['success' => true, 'not_found' => true], $f['service']->cancelRecurring($row, false), 'nicht gefunden ist unterscheidbar');
    T::same([['recurring_open', 'not_found', 'sub_alt1', false]], $f['openCases']->getArrayCopy(), 'Alarm mit Abo-ID');
    $f['service']->cancelRecurring($row + ['cancelled_at' => '2025-11-01 00:00:00'], false);
    T::same(1, count($f['openCases']), 'schon gekündigt: kein Alarm');

    // Ein bei Mollie gelöschter anderer Kunde (410) beendet die Suche nicht; ein zweites Abo ruft keine Zahlung erneut ab.
    $f = pyFixture();
    $order($f, 'tr_alt1');
    $order($f, 'tr_weg1');
    $f['responses']['GET https://api.mollie.com/v2/payments/tr_alt1'] = $payment('tr_alt1', 'cst_alt1');
    $f['responses']['GET https://api.mollie.com/v2/payments/tr_weg1'] = $payment('tr_weg1', 'cst_weg1');
    $f['responses']['DELETE https://api.mollie.com/v2/customers/cst_weg1/'] = ['status' => 410, 'body' => '{"status":410}'];
    $f['responses']['DELETE https://api.mollie.com/v2/customers/cst_alt1/subscriptions/sub_alt1'] = ['status' => 200, 'body' => '{"status":"canceled"}'];
    T::same(['success' => true], $f['service']->cancelRecurring($row, false), 'nach dem gelöschten Kunden weitergesucht');
    T::same('DELETE https://api.mollie.com/v2/customers/cst_alt1/subscriptions/sub_alt1', $f['calls'][count($f['calls']) - 1]['method'] . ' ' . $f['calls'][count($f['calls']) - 1]['url'], 'Abo beim richtigen Kunden beendet');
    T::same(['success' => true], $f['service']->cancelRecurring(['provider_subscription_id' => 'sub_anderes1'] + $row, false), 'nur der gelöschte Kunde kommt infrage: beendet');
    T::same(2, count(array_filter($f['calls']->getArrayCopy(), static fn (array $c): bool => $c['method'] === 'GET')), 'jede Zahlung nur einmal abgerufen');

    // Anbieter gestört: ein Abruf, Fehler; endRecurring() meldet ihn.
    $f = pyFixture();
    $order($f, 'tr_neu1');
    $order($f, 'tr_neu2');
    $f['responses']['GET '] = ['status' => 503, 'body' => '{}'];
    T::same([false, 1], [$f['service']->endRecurring($row, 'plan_change'), count($f['calls'])], 'kein weiterer Abruf nach einer Störung');
    T::same([['recurring_open', 'failed', 'sub_alt1', false]], $f['openCases']->getArrayCopy(), 'Alarm nach gescheitertem Beenden');
});

T::run('4.4.6: Stripe-Erstattung und Rückbuchung für Abo-Zahlungen', static function (): void {
    $api = 'GET https://api.stripe.com/v1/';
    $send = static function (array $f, string $id, string $type, array $object): int {
        $body = pyStripeBody($id, $type, $object + ['currency' => 'eur']);

        return $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body)['status'];
    };
    $bought = static function () use ($send): array {
        $f = pyFixture();
        $f['order'] = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_abo']);
        $f['responses']['DELETE https://api.stripe.com/v1/subscriptions/sub_abo1'] = ['status' => 200, 'body' => '{"status":"canceled"}'];
        $send($f, 'evt_kauf', 'checkout.session.completed', ['id' => 'cs_abo', 'mode' => 'subscription', 'payment_status' => 'paid', 'amount_total' => 1199,
            'metadata' => ['order_id' => (string) $f['order']], 'subscription' => 'sub_abo1', 'payment_intent' => null, 'invoice' => 'in_erste']);

        return $f;
    };
    $state = static fn (array $f, int $order): array => [
        pyOrderRow($f['db'], $order)['status'],
        (string) $f['db']->get_var('SELECT status FROM cms_user_subscriptions ORDER BY id DESC LIMIT 1'),
        count(array_filter($f['calls']->getArrayCopy(), static fn (array $c): bool => $c['method'] === 'DELETE')),
    ];
    $refund = ['refunded' => true, 'amount_refunded' => 1199, 'payment_intent' => 'pi_erste'];

    $f = $bought();
    $send($f, 'evt_r', 'charge.refunded', $refund + ['invoice' => 'in_erste']);
    T::same(['refunded', 'cancelled', 1], $state($f, $f['order']), 'Rechnung im Ereignis');
    T::same(['DELETE'], array_column($f['calls']->getArrayCopy(), 'method'), 'ohne Nachschlagen');

    $f = $bought();
    $f['responses'][$api . 'payment_intents/pi_erste'] = ['status' => 200, 'body' => '{"id":"pi_erste","invoice":"in_erste"}'];
    $send($f, 'evt_d', 'charge.dispute.created', ['amount' => 1199, 'payment_intent' => 'pi_erste']);
    T::same(['refunded', 'cancelled', 1], $state($f, $f['order']), 'Rückbuchung ohne Rechnung: am PaymentIntent nachgeschlagen');

    $f = $bought();
    $f['responses'][$api . 'payment_intents/pi_erste'] = ['status' => 200, 'body' => '{"id":"pi_erste"}'];
    $f['responses'][$api . 'invoice_payments?payment%5Btype%5D=payment_intent&payment%5Bpayment_intent%5D=pi_erste'] = ['status' => 200, 'body' => '{"data":[{"invoice":"in_erste"}]}'];
    $send($f, 'evt_n', 'charge.refunded', $refund);
    T::same(['refunded', 'cancelled', 1], $state($f, $f['order']), 'neuere API: über invoice_payments');

    // Verlängerung: Der PaymentIntent steht an der Folgebestellung.
    foreach (['alt' => ['payment_intent' => 'pi_zwei'], 'neu' => ['payments' => ['data' => [['payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_zwei']]]]]] as $form => $intent) {
        $f = $bought();
        $send($f, 'evt_v', 'invoice.paid', ['id' => 'in_zwei', 'billing_reason' => 'subscription_cycle', 'subscription' => 'sub_abo1', 'amount_paid' => 1199] + $intent);
        $renewal = (int) $f['db']->get_var('SELECT MAX(id) FROM cms_orders');
        T::same(['in_zwei', 'pi_zwei'], [pyOrderRow($f['db'], $renewal)['payment_ref'], pyOrderRow($f['db'], $renewal)['provider_checkout_id']], "Verlängerung ({$form}): beide Kennungen gespeichert");
        $f['db']->execute("UPDATE cms_orders SET paid_at = '2025-10-01 00:00:00' WHERE id = ?", [$f['order']]);
        $send($f, 'evt_vr', 'charge.dispute.created', ['amount' => 1199, 'payment_intent' => 'pi_zwei']);
        T::same([['refunded', 'cancelled', 1], 'paid'], [$state($f, $renewal), pyOrderRow($f['db'], $f['order'])['status']], "Rückbuchung der Verlängerung ({$form})");
    }

    // Anbieter nicht erreichbar: Stripe soll wiederholen, das Ereignis bleibt nicht liegen.
    $f = $bought();
    $f['responses'][$api . 'payment_intents/'] = ['status' => 503, 'body' => '{}'];
    T::same([500, 0], [$send($f, 'evt_w', 'charge.refunded', $refund), (int) $f['db']->get_var("SELECT COUNT(*) FROM cms_payment_events WHERE provider_event_id = 'evt_w'")], 'Störung beim Nachschlagen: 500');
    unset($f['responses'][$api . 'payment_intents/']);
    $f['responses'][$api . 'payment_intents/pi_erste'] = ['status' => 200, 'body' => '{"invoice":"in_erste"}'];
    T::same([200, 'refunded'], [$send($f, 'evt_w', 'charge.refunded', $refund), $state($f, $f['order'])[0]], 'Wiederholung verarbeitet');

    // Alarm nur für ein hier geführtes Abo oder ein fehlendes Leserecht, nicht für fremde Zahlungen desselben Kontos.
    foreach ([['sub_abo1', [['refund_unmatched', 'no_order', 'sub_abo1', false]]], ['sub_fremd1', []]] as [$subscription, $expected]) {
        $f = $bought();
        $f['responses'][$api . 'payment_intents/pi_x'] = ['status' => 200, 'body' => '{"invoice":"in_x"}'];
        $f['responses'][$api . 'invoices/in_x'] = ['status' => 200, 'body' => (string) json_encode(['parent' => ['subscription_details' => ['subscription' => $subscription]]])];
        T::same([200, $expected, 'paid'], [$send($f, 'evt_x', 'charge.refunded', ['payment_intent' => 'pi_x'] + $refund), $f['openCases']->getArrayCopy(), $state($f, $f['order'])[0]], "ohne Bestellung, {$subscription}");
    }
    $f = $bought();
    $f['responses'][$api] = ['status' => 403, 'body' => '{"error":{"message":"rk"}}'];
    $send($f, 'evt_403', 'charge.refunded', $refund);
    T::same([['refund_unmatched', 'denied', '', false]], $f['openCases']->getArrayCopy(), 'Schlüssel ohne Leserecht: Alarm');

    // Erstattung und Rückbuchung gleichzeitig nach „von Hand erstattet“: Die zweite Meldung findet das Abo schon beendet.
    $f = $bought();
    $f['db']->execute("UPDATE cms_orders SET status = 'refunded' WHERE id = ?", [$f['order']]);
    $f['db']->beforeExecute = static function (string $sql) use ($f): void {
        if (str_starts_with(ltrim($sql), 'UPDATE cms_user_subscriptions')) {
            $f['db']->beforeExecute = null;
            $f['db']->sqlite->exec("UPDATE cms_user_subscriptions SET status = 'cancelled'");
        }
    };
    $send($f, 'evt_zwei', 'charge.refunded', $refund + ['invoice' => 'in_erste']);
    T::same(['ignored', 0], [(string) $f['db']->get_var("SELECT status FROM cms_payment_events WHERE provider_event_id = 'evt_zwei'"), count($f['calls'])], 'gleichzeitige Meldung beendet das Abo nicht noch einmal');

    // Gleiche Bestell-ID aus einem anderen Shop am selben Stripe-Konto.
    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'status' => 'paid', 'payment_ref' => 'pi_eigene']);
    $send($f, 'evt_f', 'charge.refunded', ['payment_intent' => 'pi_fremd', 'metadata' => ['order_id' => (string) $id]] + $refund);
    T::same('paid', pyOrderRow($f['db'], $id)['status'], 'fremde Zahlung mit gleicher Bestell-ID erstattet nichts');
});

T::run('4.4.6: Ereignis geht bei Schreibfehler oder Abbruch nicht verloren', static function (): void {
    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_v']);
    $body = pyStripeBody('evt_v', 'checkout.session.completed', ['id' => 'cs_v', 'payment_status' => 'paid', 'amount_total' => 1199, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $id], 'subscription' => 'sub_v1']);
    $send = static fn (): int => $f['service']->handleWebhook('stripe', pyStripeHeaders($body, (int) $f['clock']['now']), $body)['status'];
    $result = static fn (): array => [pyOrderRow($f['db'], $id)['status'], count($f['assigned'])];
    $fail = static fn (string $start): \Closure => static function (string $sql) use ($start): void {
        if (str_starts_with(ltrim($sql), $start)) {
            throw new \PDOException('Lock wait timeout exceeded');
        }
    };

    $f['db']->beforeExecute = $fail('INSERT INTO cms_payment_events');
    T::same([500, ['pending', 0]], [$send(), $result()], 'Speichern scheitert: 500, der Anbieter wiederholt');

    // Abschluss scheitert und das Aufräumen auch: wie ein Prozess, der mitten in der Verarbeitung endet.
    $f['db']->beforeExecute = static function (string $sql) use ($fail): void {
        $fail('UPDATE cms_payment_events')($sql);
        $fail('DELETE FROM cms_payment_events')($sql);
    };
    T::same([500, ['pending', 1]], [$send(), $result()], 'Endstatus nicht gespeichert: alles zurückgerollt');
    $f['db']->beforeExecute = null;
    T::same('received', (string) $f['db']->get_var('SELECT status FROM cms_payment_events'), 'Ereignis liegt auf „empfangen“');
    T::same([503, ['pending', 1]], [$send(), $result()], 'frisch: 503, weder verworfen noch doppelt verarbeitet');
    $f['clock']['now'] = PY_NOW + P::EVENT_TAKEOVER_SECONDS;
    T::same([200, ['paid', 2]], [$send(), $result()], 'nach der Frist übernommen');
    T::same([200, ['paid', 2]], [$send(), $result()], 'danach Duplikat');

    // Eine zweite Zustellung übernimmt, während die erste noch rechnet: Nur eine verbucht.
    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_v']);
    $f['db']->beforeExecute = static function (string $sql) use ($f): void {
        if (str_starts_with(ltrim($sql), 'UPDATE cms_payment_events SET status')) {
            $f['db']->beforeExecute = null;
            $f['db']->sqlite->exec("UPDATE cms_payment_events SET received_at = '2030-01-01 00:00:00'");
        }
    };
    T::same([500, 'pending'], [$f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body)['status'], pyOrderRow($f['db'], $id)['status']], 'abgelöste Verarbeitung verbucht nichts');
});

T::run('Audit 4.2.0 (TMP-AP08-1): failed, cancelled und refunded nur als bedingtes UPDATE', static function (): void {
    // Paralleler Schreiber: Zwischen dem Lesen der Bestellung und dem Umstellen setzt ein zweites Ereignis (anderer Prozess)
    // den Zustand. Auf MariaDB gemessen: „bezahlt“ und „fehlgeschlagen“ gleichzeitig ließen bezahlte Bestellungen auf failed
    // bzw. cancelled zurückfallen; Erstattung und Rückbuchung gleichzeitig verarbeiteten die Erstattung zweimal.
    $interleave = static function (Database $db, string $set): void {
        $once = new \ArrayObject(['done' => false]);
        $db->beforeExecute = static function (string $sql) use ($db, $set, $once): void {
            if (!$once['done'] && preg_match('/^UPDATE cms_orders SET (status = \?|status = \? WHERE)/', ltrim($sql)) === 1) {
                $once['done'] = true;
                $db->sqlite->exec("UPDATE cms_orders SET status = '" . $set . "'");
            }
        };
    };
    $failedHooks = new \ArrayObject();
    $refundedHooks = new \ArrayObject();
    Hooks::addAction('cms_payment_failed', static function (int $orderId) use ($failedHooks): void {
        $failedHooks[] = $orderId;
    });
    Hooks::addAction('cms_payment_refunded', static function (int $orderId) use ($refundedHooks): void {
        $refundedHooks[] = $orderId;
    });

    foreach (['checkout.session.async_payment_failed' => 'failed', 'checkout.session.expired' => 'cancelled'] as $type => $target) {
        $f = pyFixture();
        $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_x' . $target]);
        $interleave($f['db'], 'paid');
        $body = pyStripeBody('evt_' . $target, $type, ['id' => 'cs_x' . $target, 'metadata' => ['order_id' => (string) $id]]);
        $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
        T::same(['paid', 'ignored'], [pyOrderRow($f['db'], $id)['status'], (string) $f['db']->get_var('SELECT status FROM cms_payment_events')],
            $target . ' nach parallel verbuchter Zahlung: Bestellung bleibt bezahlt, Ereignis ignoriert');
    }
    T::same([], $failedHooks->getArrayCopy(), 'kein cms_payment_failed für eine inzwischen bezahlte Bestellung');

    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_rr', 'status' => 'paid', 'payment_ref' => 'pi_rr1']);
    $f['db']->insert('user_subscriptions', ['user_id' => 7, 'plan_id' => 3, 'status' => 'active']);
    $interleave($f['db'], 'refunded');
    $body = pyStripeBody('evt_dp_rr', 'charge.dispute.created', ['amount' => 1199, 'payment_intent' => 'pi_rr1', 'currency' => 'eur']);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same(['ignored', 'active'], [(string) $f['db']->get_var('SELECT status FROM cms_payment_events'), (string) $f['db']->get_var('SELECT status FROM cms_user_subscriptions')],
        'Rückbuchung nach parallel verbuchter Erstattung: ignoriert, nichts ein zweites Mal beendet');
    T::same([], $refundedHooks->getArrayCopy(), 'cms_payment_refunded nicht ein zweites Mal');

    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_ok']);
    $body = pyStripeBody('evt_ok_failed', 'checkout.session.async_payment_failed', ['id' => 'cs_ok', 'metadata' => ['order_id' => (string) $id]]);
    $f['service']->handleWebhook('stripe', pyStripeHeaders($body), $body);
    T::same('failed', pyOrderRow($f['db'], $id)['status'], 'ohne parallelen Schreiber: pending → failed wie bisher');
});

T::run('Audit 4.2.0 (TMP-AP08-2): Zahlungsereignisse nennen den Testmodus (keine Rechnung aus Testkäufen)', static function (): void {
    $seen = new \ArrayObject();
    Hooks::addAction('cms_payment_succeeded', static function (int $orderId, string $provider, array $event) use ($seen): void {
        $seen['paid'][] = $event['test_mode'] ?? null;
    });
    Hooks::addAction('cms_subscription_renewed', static function (int $subId, int $userId, int $orderId, int $end, mixed $testMode = null) use ($seen): void {
        $seen['renewed'][] = $testMode;
    });
    $live = ['test_mode' => '0', 'stripe_secret_live' => 'sk_live_abcdefghijklmnop', 'stripe_webhook_secret_live' => PY_WHSEC, 'mollie_key_live' => 'live_abcdefghijklmnopqrstuvwxyz'];
    foreach (['Testmodus' => [[], true], 'Live-Modus' => [$live, false]] as $label => [$settings, $expected]) {
        $seen->exchangeArray([]);
        $f = pyFixture($settings);
        $id = pyOrder($f['db'], ['provider' => 'stripe', 'provider_checkout_id' => 'cs_m']);
        $paid = pyStripeBody('evt_m', 'checkout.session.completed', ['id' => 'cs_m', 'payment_status' => 'paid', 'amount_total' => 1199, 'currency' => 'eur', 'metadata' => ['order_id' => (string) $id], 'subscription' => 'sub_m'], !$expected);
        T::same(200, $f['service']->handleWebhook('stripe', pyStripeHeaders($paid), $paid)['status'], $label . ': Zahlung verarbeitet');
        $f['clock']['now'] = PY_NOW + 86400 * 30;
        $cycle = pyStripeBody('evt_mr', 'invoice.paid', ['id' => 'in_m2', 'billing_reason' => 'subscription_cycle', 'subscription' => 'sub_m', 'amount_paid' => 1199, 'currency' => 'eur',
            'lines' => ['data' => [['period' => ['end' => PY_NOW + 86400 * 61]]]]], !$expected);
        $f['service']->handleWebhook('stripe', pyStripeHeaders($cycle, PY_NOW + 86400 * 30), $cycle);
        T::same(['paid' => [$expected], 'renewed' => [$expected]], $seen->getArrayCopy(), $label . ': test_mode am Zahlungsereignis und an der Verlängerung');
    }
});

T::run('AP-20.5 INFO-3: Fehlertexte der Anbieter werden an Zahlungsereignissen maskiert gespeichert', static function (): void {
    $f = pyFixture();
    $id = pyOrder($f['db'], ['provider' => 'mollie', 'provider_checkout_id' => 'tr_MaskTest01', 'user_id' => 9]);
    $f['responses']['GET https://api.mollie.com/v2/payments/tr_MaskTest01'] = ['status' => 200, 'body' => (string) json_encode([
        'id' => 'tr_MaskTest01', 'status' => 'paid', 'amount' => ['value' => '11.99', 'currency' => 'EUR'], 'metadata' => ['order_id' => $id],
        'sequenceType' => 'first', 'customerId' => 'cst_8wmqcHMN4U',
    ])];
    // Gegenstelle spiegelt einen Schlüssel samt Zeilenumbruch zurück (Abo anlegen schlägt fehl).
    $f['responses']['POST https://api.mollie.com/v2/customers/cst_8wmqcHMN4U/subscriptions'] = ['status' => 422, 'body' => (string) json_encode([
        'detail' => "Invalid api_key=live_LAB123\r\nX-Injected: 1\x07 von 203.0.113.77",
    ])];
    T::same(200, $f['service']->handleWebhook('mollie', [], 'id=tr_MaskTest01')['status'], 'Zahlung verarbeitet');
    $error = (string) $f['db']->get_var("SELECT error FROM cms_payment_events WHERE provider_event_id = 'tr_MaskTest01:paid'");
    T::check(str_contains($error, 'Automatische Verlängerung nicht eingerichtet: Mollie: Invalid api_key=[entfernt]'), 'Fehlertext lesbar, Schlüssel als [entfernt]', $error);
    T::check(!str_contains($error, 'live_LAB123') && !str_contains($error, '203.0.113.77'), 'weder Schlüssel noch IP-Adresse gespeichert', $error);
    T::check(preg_match('/[\x00-\x1F\x7F]/', $error) !== 1, 'keine Steuerzeichen (CR, LF, BEL) im gespeicherten Fehler', T::export($error));
});

T::run('AP-20.5: Mollie-Webhooks begrenzt, kürzeres Zeitlimit, 503 bei nicht erreichbarer API (INFO-6)', static function (): void {
    $db = pyDatabase();
    $config = pySettings();
    $calls = new \ArrayObject();
    $responses = new \ArrayObject();
    // Transport mit Zeitlimit (fünfter Parameter); ohne passende Antwort: keine Verbindung (Status 0).
    $transport = static function (string $method, string $url, string $body, array $headers, ?int $timeout = null) use ($calls, $responses): array {
        $calls[] = ['call' => $method . ' ' . $url, 'timeout' => $timeout];
        foreach ($responses as $prefix => $response) {
            if (str_starts_with($method . ' ' . $url, (string) $prefix)) {
                return $response;
            }
        }

        return ['status' => 0, 'body' => '', 'error' => 'Operation timed out after 8000 milliseconds'];
    };
    $clock = static fn (): int => PY_NOW;
    $service = new P($db, $config, ['stripe' => new StripeGateway($config, $transport, $clock), 'mollie' => new MollieGateway($config, $transport)], $clock,
        static fn (int $userId, int $planId, string $cycle): bool => true, static function (array $payment): void {
        }, static function (array $renewal): void {
        });

    // (a) INFO-6: API nicht erreichbar → 503 statt 400, damit Mollie wiederholt.
    T::same(['status' => 503, 'message' => 'Später erneut.'], $service->handleWebhook('mollie', [], 'id=tr_abcd1234'), '(a) Mollie-API nicht erreichbar → 503');
    $responses['GET https://api.mollie.com/v2/payments/tr_bad5xx'] = ['status' => 502, 'body' => '<html>Bad Gateway</html>'];
    $responses['GET https://api.mollie.com/v2/payments/tr_busy429'] = ['status' => 429, 'body' => '{"detail":"Too many requests"}'];
    $responses['GET https://api.mollie.com/v2/payments/tr_gone404'] = ['status' => 404, 'body' => '{"detail":"Not found"}'];
    T::same([503, 503, 400], [
        $service->handleWebhook('mollie', [], 'id=tr_bad5xx')['status'],
        $service->handleWebhook('mollie', [], 'id=tr_busy429')['status'],
        $service->handleWebhook('mollie', [], 'id=tr_gone404')['status'],
    ], '(a) 5xx und 429 → 503, unbekannte Zahlung (404) bleibt 400');
    T::same(0, (int) $db->get_var('SELECT COUNT(*) FROM cms_payment_events'), 'nichts gespeichert');

    // (b) Zeitlimit: Abruf im Webhook höchstens 8 s, Checkout mit dem Standard (20 s).
    T::same([8, 8, 8, 8], array_column($calls->getArrayCopy(), 'timeout'), '(b) Webhook-Abruf mit 8 s Zeitlimit');
    $calls->exchangeArray([]);
    $responses['POST https://api.mollie.com/v2/customers'] = ['status' => 201, 'body' => '{"id":"cst_test1"}'];
    $responses['POST https://api.mollie.com/v2/payments'] = ['status' => 201, 'body' => '{"id":"tr_test1","_links":{"checkout":{"href":"https://www.mollie.com/checkout/tr_test1"}}}'];
    $order = pyOrder($db);
    T::check($service->startCheckout($order, 'mollie', 'https://shop.example')['success'], 'Checkout angelegt');
    T::same([null, null], array_column($calls->getArrayCopy(), 'timeout'), '(b) Checkout ohne eigenes Zeitlimit (Standard 20 s)');
    $gateway = pySource('core/Services/Payments/AbstractGateway.php');
    T::check(str_contains($gateway, 'public const TIMEOUT = 20;') && str_contains($gateway, "'timeout' => \$timeout,") && str_contains($gateway, 'public const WEBHOOK_LOOKUP_TIMEOUT = 8;')
        && str_contains($gateway, "'connectTimeout' => max(1, min(self::CONNECT_TIMEOUT, intdiv(\$timeout, 2))),"), '(b) Standard-Transport: 20 s bzw. Zeitlimit des Aufrufs, Verbindungsaufbau die Hälfte');

    // (c) Plätze: Sind alle belegt, antwortet der Webhook sofort 503 ohne Abruf beim Anbieter.
    T::same(4, P::webhookSlots(), 'Standard: 4 Plätze');
    T::same([0, 0, 8, 8, 32, 4, 4, 4, 4], array_map([P::class, 'parseWebhookSlots'], [0, '0', 8, ' 8 ', 99, -1, 'viele', 2.5, true]), 'CMS_PAYMENT_WEBHOOK_SLOTS: 0 = ohne Begrenzung, höchstens 32, ungültig = 4');
    $held = [];
    for ($i = 1; $i <= 4; $i++) {
        $held[] = \CMS\Ops\JobLock::acquire(P::WEBHOOK_SLOT_PREFIX . $i, 60, 'test');
    }
    T::check(!in_array(null, $held, true), 'alle vier Plätze im Test belegt');
    $calls->exchangeArray([]);
    $responses['GET https://api.mollie.com/v2/payments/tr_open1234'] = ['status' => 200, 'body' => '{"id":"tr_open1234","status":"open"}'];
    T::same(['status' => 503, 'message' => 'Später erneut.'], $service->handleWebhook('mollie', [], 'id=tr_open1234'), '(c) alle Plätze belegt → 503');
    T::same(0, count($calls), '(c) kein Abruf beim Anbieter');
    // Stripe prüft nur die Signatur (kein Abruf) und ist nicht begrenzt.
    $stripeBody = pyStripeBody('evt_slots', 'checkout.session.expired', ['id' => 'cs_x', 'metadata' => ['order_id' => '0']]);
    T::same(200, $service->handleWebhook('stripe', pyStripeHeaders($stripeBody), $stripeBody)['status'], '(c) Stripe bleibt unbegrenzt');
    $held[3]->release();
    T::same(['status' => 200, 'message' => 'OK'], $service->handleWebhook('mollie', [], 'id=tr_open1234'), '(c) nach Freigabe eines Platzes wieder verarbeitet');
    T::same(1, count($calls), '(c) ein Abruf beim Anbieter');
    T::same(null, \CMS\Ops\JobLock::holder(P::WEBHOOK_SLOT_PREFIX . '4'), '(c) Platz nach dem Webhook wieder frei');
    foreach ($held as $lock) {
        $lock?->release();
    }

    // Router: 503 mit Retry-After; JobLock räumt die Platz-Dateien als eigene auf.
    $router = pySource('core/Routing/PaymentRouter.php');
    T::check(str_contains($router, "if (\$result['status'] === 503)") && str_contains($router, "header('Retry-After: ' . PaymentService::WEBHOOK_RETRY_AFTER_SECONDS);"), 'Router setzt Retry-After bei 503');
    T::same(60, P::WEBHOOK_RETRY_AFTER_SECONDS, 'Retry-After 60 s');
    T::check(in_array('payment-webhook-', (new ReflectionClassConstant(\CMS\Ops\JobLock::class, 'KNOWN_PREFIXES'))->getValue(), true), 'Platz-Sperren gelten bei der Aufräumregel als eigene Dateien');

    // Konstante CMS_PAYMENT_WEBHOOK_SLOTS (am Ende, weil Konstanten nicht zurückgesetzt werden können).
    define('CMS_PAYMENT_WEBHOOK_SLOTS', '1');
    T::same(1, P::webhookSlots(), 'CMS_PAYMENT_WEBHOOK_SLOTS = 1');
    $one = \CMS\Ops\JobLock::acquire(P::WEBHOOK_SLOT_PREFIX . '1', 60, 'test');
    T::same(503, $service->handleWebhook('mollie', [], 'id=tr_open1234')['status'], 'mit einem Platz: belegt → 503');
    $one?->release();
    T::same(200, $service->handleWebhook('mollie', [], 'id=tr_open1234')['status'], 'mit einem Platz: frei → 200');
});

T::finish();
