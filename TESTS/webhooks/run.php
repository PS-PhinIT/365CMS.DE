<?php
/**
 * Ausgehende Webhooks (4.1.0, Bereich 4b): Signatur (bekannter Wert, Zeitstempel im Header = signierter
 * Zeitstempel), Ereignisfilter, Warteschlange statt Sofortzustellung, Wiederholungsplan, 410 → deaktiviert,
 * 20 Fehlschläge → deaktiviert, private/unsichere Ziele abgelehnt, Geheimnis nie im Protokoll, Löschfrist und
 * Quelltext-Prüfungen der Einbindung. Ohne Datenbank: SQLite-Attrappe im Speicher.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/webhooks/run.php [-v]
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs/');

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

use CMS\Database;
use CMS\Services\Webhooks\WebhookService as W;

T::$verbose = in_array('-v', $argv ?? [], true);

function whSource(string $relative): string
{
    return (string) file_get_contents(ABSPATH . $relative);
}

function whDatabase(): Database
{
    return new class () extends Database {
        public PDO $sqlite;

        public function __construct()
        {
            $this->sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->sqlite->exec('CREATE TABLE cms_webhook_endpoints (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, url TEXT, events_json TEXT, secret_encrypted TEXT,
                is_active INTEGER DEFAULT 1, consecutive_failures INTEGER DEFAULT 0, disabled_reason TEXT, created_by INTEGER, created_at TEXT, updated_at TEXT)');
            $this->sqlite->exec("CREATE TABLE cms_webhook_deliveries (id INTEGER PRIMARY KEY AUTOINCREMENT, endpoint_id INTEGER, delivery_uuid TEXT UNIQUE, event TEXT,
                payload_json TEXT, status TEXT DEFAULT 'pending', attempts INTEGER DEFAULT 0, next_attempt_at TEXT, response_status INTEGER, last_error TEXT,
                created_at TEXT, delivered_at TEXT)");
        }

        public function execute(string $sql, array $params = []): \PDOStatement
        {
            $stmt = $this->sqlite->prepare($sql);
            $stmt->execute(array_values($params));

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

        public function getPrefix(): string
        {
            return 'cms_';
        }
    };
}

/**
 * @return array{db: Database, service: W, sent: \ArrayObject, clock: \ArrayObject, responses: \ArrayObject}
 */
function whFixture(): array
{
    $db = whDatabase();
    $sent = new \ArrayObject();
    $clock = new \ArrayObject(['now' => strtotime('2026-11-15 10:00:00')]);
    $responses = new \ArrayObject(['status' => 200]);
    $counter = new \ArrayObject(['n' => 0]);
    // W4.4: DNS-Attrappe; *.example.com löst öffentlich auf, sonst wie in 'hosts' eingetragen oder gar nicht.
    $dns = new \ArrayObject(['hosts' => [], 'asked' => []]);
    $service = new W(
        $db,
        static fn (string $plain, int $id): string => 'ENC[' . $id . ']' . strrev($plain),
        static fn (string $value, int $id): string => str_starts_with($value, 'ENC[' . $id . ']') ? strrev(substr($value, strlen('ENC[' . $id . ']'))) : '',
        static function (string $url, array $headers, string $body) use ($sent, $responses): array {
            $sent[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
            $status = (int) $responses['status'];

            return ['success' => $status >= 200 && $status < 300, 'status' => $status, 'error' => $status === 0 ? 'Timeout' : ''];
        },
        static fn (): int => (int) $clock['now'],
        static function () use ($counter): string {
            $counter['n']++;

            return sprintf('00000000-0000-4000-8000-%012d', $counter['n']);
        },
        static function (string $host) use ($dns): array {
            $dns['asked'][] = $host;

            if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
                return [$host];
            }

            return $dns['hosts'][$host] ?? (str_ends_with($host, '.example.com') ? ['93.184.215.14'] : []);
        }
    );

    return ['db' => $db, 'service' => $service, 'sent' => $sent, 'clock' => $clock, 'responses' => $responses, 'dns' => $dns];
}

T::run('Signatur und Ziele', static function (): void {
    T::same('v1=bed691a05e3d0c3bb319b86d07d7281c8cbf4abe7fe56baee292339445d4cf62', W::signature('geheim', 1700000000, '{"event":"x"}'), 'bekannter Wert: v1=HMAC-SHA256(secret, ts.body)');
    T::check(W::signature('geheim', 1700000001, '{"event":"x"}') !== W::signature('geheim', 1700000000, '{"event":"x"}'), 'Zeitstempel ist Teil der Signatur');
    foreach (['http://hooks.example.com/x' => 'HTTPS', 'https://127.0.0.1/x' => 'IP', 'https://10.0.0.5/x' => 'IP', 'https://[::1]/x' => 'IP',
        'https://localhost/x' => 'Intern', 'https://nas.local/x' => 'Intern', 'https://user:pw@hooks.example.com/' => 'Zugangsdaten', 'ftp://x.example.com' => 'HTTPS', 'kein-url' => 'gültige'] as $url => $reason) {
        T::check(W::validateUrl($url) !== null, 'abgelehnt (' . $reason . '): ' . $url);
    }
    T::same(null, W::validateUrl('https://hooks.example.com/365cms?x=1'), 'öffentliches HTTPS-Ziel erlaubt');
    T::same([60, 300, 1800, 7200, 43200, null], array_map([W::class, 'nextAttemptDelay'], [0, 1, 2, 3, 4, 5]), 'Wiederholungsplan 1, 5, 30, 120, 720 Minuten, dann Schluss');
});

T::run('Empfänger anlegen, Geheimnis', static function (): void {
    $f = whFixture();
    $s = $f['service'];
    T::check(empty($s->createEndpoint('', 'https://a.example.com', ['user.registered'], 1)['success']), 'Name Pflicht');
    T::check(empty($s->createEndpoint('A', 'https://a.example.com', ['gibt.esnicht'], 1)['success']), 'unbekannte Ereignisse zählen nicht – mindestens eines nötig');
    T::check(empty($s->createEndpoint('A', 'http://127.0.0.1/hook', ['user.registered'], 1)['success']), 'Ziel http://127.0.0.1 abgelehnt');
    $created = $s->createEndpoint('Zapier', 'https://hooks.example.com/a', ['content.published', 'user.registered', 'erfunden'], 1);
    T::check(!empty($created['success']) && strlen((string) $created['secret']) === 64, 'Geheimnis: 32 Byte hex, einmal zurückgegeben');
    $stored = (string) $f['db']->get_var('SELECT secret_encrypted FROM cms_webhook_endpoints');
    T::check($stored !== $created['secret'] && !str_contains($stored, (string) $created['secret']), 'Geheimnis verschlüsselt gespeichert');
    T::same(['content.published', 'user.registered'], $s->endpoint((int) $created['id'])['events'], 'nur bekannte Ereignisse gespeichert');
    T::check(!array_key_exists('secret_encrypted', $s->endpoint((int) $created['id'])) && !array_key_exists('secret', $s->endpoints()[0]), 'Geheimnis nie in Listen');
    $new = $s->regenerateSecret((int) $created['id']);
    T::check($new['success'] && $new['secret'] !== $created['secret'], 'Geheimnis neu erzeugen');
});

T::run('Ziel beim Anlegen wie bei der Zustellung (W4.4, AP-08 INFO-2)', static function (): void {
    $f = whFixture();
    $s = $f['service'];
    $f['dns']['hosts'] = [
        'intern.example.com' => ['10.0.0.8'],
        'gemischt.example.com' => ['93.184.215.14', '192.168.1.20'],
        'v6.example.com' => ['fd00::1'],
        'mapped.example.com' => ['::ffff:127.0.0.1'],
        'meta.example.com' => ['169.254.169.254'],
        'weg.example.com' => [],
        'v6ok.example.com' => ['2606:2800:220:1::'],
    ];
    $private = 'Das Ziel zeigt auf eine private oder lokale IP-Adresse.';
    foreach (['intern', 'gemischt', 'v6', 'mapped', 'meta'] as $host) {
        T::same($private, $s->checkTarget('https://' . $host . '.example.com/hook'), 'abgelehnt: ' . $host . ' (' . implode(', ', $f['dns']['hosts'][$host . '.example.com']) . ')');
    }
    T::same('Der Host des Ziels lässt sich nicht auflösen.', $s->checkTarget('https://weg.example.com/hook'), 'nicht auflösbar abgelehnt');
    T::same([null, null], [$s->checkTarget('https://hooks.example.com/a'), $s->checkTarget('https://v6ok.example.com/a')], 'öffentliche IPv4 und IPv6 erlaubt');
    T::same(null, $s->checkTarget('https://93.184.215.14/a'), 'öffentliche IP-Adresse als Host erlaubt');
    $f['dns']['asked'] = [];
    T::same('Webhooks werden nur über HTTPS zugestellt.', $s->checkTarget('http://hooks.example.com/a'), 'formale Prüfung zuerst');
    T::same([], $f['dns']['asked'], 'ohne gültige URL keine DNS-Abfrage');
    T::same(null, $s->checkTarget('https://HOOKS.Example.com/a'), 'Host in Kleinbuchstaben aufgelöst');
    T::same(['hooks.example.com'], $f['dns']['asked'], 'genau eine Abfrage für den Host');
    T::check($s->checkTarget('https://[2606:2800:220:1::]/a') === null && in_array('2606:2800:220:1::', $f['dns']['asked'], true), 'IPv6-Literal ohne Klammern aufgelöst');

    $created = $s->createEndpoint('Intern', 'https://intern.example.com/hook', ['user.registered'], 1);
    T::same(['success' => false, 'error' => $private], $created, 'Anlegen: privates Ziel abgelehnt');
    T::same(['success' => false, 'error' => 'Der Host des Ziels lässt sich nicht auflösen.'], $s->createEndpoint('Weg', 'https://weg.example.com/hook', ['user.registered'], 1), 'Anlegen: nicht auflösbar abgelehnt');
    T::same(0, (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_webhook_endpoints'), 'nichts angelegt');
    $ok = $s->createEndpoint('Ok', 'https://hooks.example.com/a', ['user.registered'], 1);
    T::check(!empty($ok['success']), 'Anlegen: öffentliches Ziel');
    $id = (int) $ok['id'];
    T::same(['success' => false, 'error' => $private], $s->updateEndpoint($id, 'Ok', 'https://intern.example.com/hook', ['user.registered'], true), 'Ändern auf privates Ziel abgelehnt');
    T::same('https://hooks.example.com/a', $s->endpoint($id)['url'], 'Ziel unverändert');
    $f['dns']['hosts']['hooks.example.com'] = [];
    $f['dns']['asked'] = [];
    T::same(['success' => true], $s->updateEndpoint($id, 'Umbenannt', ' https://hooks.example.com/a ', ['user.registered'], false), 'unverändertes Ziel: ohne DNS-Abfrage (Umbenennen, Abschalten)');
    T::same([], $f['dns']['asked'], 'keine Abfrage für das unveränderte Ziel');
    T::same(['success' => false, 'error' => 'Webhooks werden nur über HTTPS zugestellt.'], $s->updateEndpoint($id, 'Ok', 'http://hooks.example.com/a', ['user.registered'], true), 'geändertes Ziel formal geprüft');
    T::same(['success' => true], $s->updateEndpoint($id, 'Ok', 'https://v6ok.example.com/neu', ['user.registered'], true), 'Ändern auf öffentliches Ziel');
    T::same('https://v6ok.example.com/neu', $s->endpoint($id)['url'], 'neues Ziel gespeichert');
    $f['db']->execute("UPDATE cms_webhook_endpoints SET url = 'http://alt.example.com/hook' WHERE id = ?", [$id]);
    T::same(['success' => false, 'error' => 'Webhooks werden nur über HTTPS zugestellt.'], $s->updateEndpoint($id, 'Ok', 'http://alt.example.com/hook', ['user.registered'], true), 'unverändertes Altziel weiter formal geprüft');
    T::check(str_contains(whSource('core/Services/Webhooks/WebhookService.php'), "\$this->resolver = \$resolver ?? static fn (string \$host): array => \\CMS\\Http\\Client::resolveHostAddresses(\$host);"), 'Standard: dieselbe Auflösung wie der HTTP-Client der Zustellung');
});

T::run('Warteschlange und Zustellung', static function (): void {
    $f = whFixture();
    $s = $f['service'];
    $endpoint = $s->createEndpoint('A', 'https://hooks.example.com/a', ['content.published'], 1);
    $s->createEndpoint('B', 'https://hooks.example.com/b', ['user.registered'], 1);
    T::same(0, $s->dispatch('nicht.vorhanden', []), 'unbekanntes Ereignis wird ignoriert');
    T::same(1, $s->dispatch('content.published', ['type' => 'post', 'id' => 7]), 'nur der Empfänger mit dem Ereignis erhält eine Zustellung');
    T::same(0, count($f['sent']), 'keine Zustellung im Request (nur Warteschlange)');
    T::same(['delivered' => 1, 'failed' => 0, 'dead' => 0], $s->deliverDue(), 'Cron stellt zu');
    $request = $f['sent'][0];
    $body = $request['body'];
    T::same($request['headers']['X-365CMS-Signature'], W::signature((string) $endpoint['secret'], (int) $request['headers']['X-365CMS-Timestamp'], $body), 'Signatur passt zum Zeitstempel im Header und zum Body');
    T::same('content.published', $request['headers']['X-365CMS-Event'], 'Ereignis-Header');
    T::same('00000000-0000-4000-8000-000000000001', $request['headers']['X-365CMS-Delivery'], 'Zustell-ID-Header');
    T::same('application/json', $request['headers']['Content-Type'], 'JSON');
    $decoded = json_decode($body, true);
    T::same(['type' => 'post', 'id' => 7], $decoded['data'], 'Nutzdaten');
    T::same('delivered', (string) $f['db']->get_var('SELECT status FROM cms_webhook_deliveries'), 'Status zugestellt');
    T::check(!str_contains((string) $f['db']->get_var('SELECT group_concat(payload_json || coalesce(last_error, \'\')) FROM cms_webhook_deliveries'), (string) $endpoint['secret']), 'Geheimnis nie im Protokoll');
    T::same(['delivered' => 0, 'failed' => 0, 'dead' => 0], $s->deliverDue(), 'nichts doppelt zugestellt');

    \CMS\Hooks::addFilter('cms_webhook_event', static fn (array $events): array => $events + ['shop.coupon_used' => 'Gutschein eingelöst', 'Böse Taste' => 'x']);
    $s->updateEndpoint((int) $endpoint['id'], 'A', 'https://hooks.example.com/a', ['content.published', 'shop.coupon_used', 'Böse Taste'], true);
    T::same(['content.published', 'shop.coupon_used'], $s->endpoint((int) $endpoint['id'])['events'], 'Filter cms_webhook_event erweitert die Liste (nur gültige Namen)');
});

T::run('Wiederholungen und Deaktivieren', static function (): void {
    $f = whFixture();
    $s = $f['service'];
    $endpoint = $s->createEndpoint('A', 'https://hooks.example.com/a', ['user.registered'], 1);
    $f['responses']['status'] = 500;
    $s->dispatch('user.registered', ['user_id' => 3]);
    T::same(['delivered' => 0, 'failed' => 1, 'dead' => 0], $s->deliverDue(), 'HTTP 500: fehlgeschlagen, erneut geplant');
    $row = $f['db']->get_row('SELECT * FROM cms_webhook_deliveries');
    T::same(['pending', 1, '2026-11-15 10:01:00', 'HTTP 500'], [$row->status, (int) $row->attempts, $row->next_attempt_at, $row->last_error], 'nächster Versuch nach 1 Minute');
    T::same(['delivered' => 0, 'failed' => 0, 'dead' => 0], $s->deliverDue(), 'vor dem Termin kein Versuch');
    foreach ([60, 300, 1800, 7200] as $wait) {
        $f['clock']['now'] += $wait;
        $s->deliverDue();
    }
    T::same('2026-11-16 00:36:00', (string) $f['db']->get_var('SELECT next_attempt_at FROM cms_webhook_deliveries'), 'Plan 1, 5, 30, 120, 720 Minuten (10:00 + 1 + 5 + 30 + 120 + 720 min)');
    $f['clock']['now'] += 43200;
    T::same(['delivered' => 0, 'failed' => 0, 'dead' => 1], $s->deliverDue(), 'nach 5 Versuchen aufgegeben… ');
    T::same(['dead', 6], [(string) $f['db']->get_var('SELECT status FROM cms_webhook_deliveries'), (int) $f['db']->get_var('SELECT attempts FROM cms_webhook_deliveries')], '…mit 6 Versuchen insgesamt (1 + 5 Wiederholungen)');

    $f['responses']['status'] = 410;
    $s->dispatch('user.registered', ['user_id' => 4]);
    T::same(['delivered' => 0, 'failed' => 0, 'dead' => 1], $s->deliverDue(), '410: sofort aufgegeben');
    $after = $s->endpoint((int) $endpoint['id']);
    T::check(!$after['is_active'] && str_contains($after['disabled_reason'], '410'), '410: Empfänger deaktiviert');
    T::same(0, $s->dispatch('user.registered', ['user_id' => 5]), 'deaktivierte Empfänger erhalten nichts');

    $g = whFixture();
    $e2 = $g['service']->createEndpoint('B', 'https://hooks.example.com/b', ['user.registered'], 1);
    $g['responses']['status'] = 0;
    for ($i = 0; $i < 20; $i++) {
        $g['service']->dispatch('user.registered', ['user_id' => $i]);
        $g['service']->deliverDue();
        $g['clock']['now'] += 7200;
    }
    $state = $g['service']->endpoint((int) $e2['id']);
    T::check(!$state['is_active'] && str_contains($state['disabled_reason'], '20 Fehlschläge'), '20 Fehlschläge in Folge: deaktiviert');
    T::check(str_contains((string) $g['db']->get_var('SELECT last_error FROM cms_webhook_deliveries ORDER BY id LIMIT 1'), 'Timeout'), 'Fehler ohne Antwort: Grund gespeichert');
    $g['responses']['status'] = 204;
    $g['service']->updateEndpoint((int) $e2['id'], 'B', 'https://hooks.example.com/b', ['user.registered'], true);
    T::same(0, $g['service']->endpoint((int) $e2['id'])['consecutive_failures'], 'Reaktivieren setzt den Fehlerzähler zurück');
    T::check($g['service']->sendTest((int) $e2['id'])['success'], 'Test-Ereignis wird sofort zugestellt');
    T::same('webhook.test', $g['sent'][count($g['sent']) - 1]['headers']['X-365CMS-Event'], 'Test-Ereignis');
    T::same(0, (int) $g['db']->get_var("SELECT COUNT(*) FROM cms_webhook_deliveries WHERE endpoint_id = ? AND status = 'pending' AND event <> 'webhook.test'", [(int) $e2['id']]), 'FUN-410-23: offene Zustellungen eines abgeschalteten Empfängers wurden aufgegeben (kein Schwall beim Reaktivieren)');

    // FUN-410-22: fehlgeschlagener Test wird nicht wiederholt und zählt nicht zur Abschaltung.
    $g['responses']['status'] = 500;
    T::check(empty($g['service']->sendTest((int) $e2['id'])['success']), 'fehlgeschlagener Test meldet den Fehler');
    T::same('dead', (string) $g['db']->get_var("SELECT status FROM cms_webhook_deliveries WHERE event = 'webhook.test' ORDER BY id DESC LIMIT 1"), 'Test-Zustellung wird nicht erneut versucht');
    T::same(0, $g['service']->endpoint((int) $e2['id'])['consecutive_failures'], 'Test zählt nicht zum Fehlerzähler');
});

T::run('Löschfrist', static function (): void {
    $f = whFixture();
    $s = $f['service'];
    $s->createEndpoint('A', 'https://hooks.example.com/a', ['user.registered'], 1);
    $s->dispatch('user.registered', ['user_id' => 1]);
    $s->deliverDue();
    $f['clock']['now'] += 31 * 86400;
    // Seit 4.3.4 (AP-08 08.7) gibt die Löschfrist nach 30 Tagen noch offene Zustellungen auf; die ausstehende Zustellung
    // ist deshalb frisch (eigener Fall unten).
    $s->dispatch('user.registered', ['user_id' => 2]);
    T::same(1, $s->countPurgeable(30), 'nur abgeschlossene, ältere Zustellungen');
    T::same(1, $s->purgeDeliveries(30), 'gelöscht');
    T::same('pending', (string) $f['db']->get_var('SELECT status FROM cms_webhook_deliveries'), 'ausstehende bleiben');
    T::check($s->deleteEndpoint(1) && (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_webhook_deliveries') === 0, 'Löschen des Empfängers entfernt seine Zustellungen');
});

/**
 * Audit 4.2.0 (AP-20.5): Dienst mit eigenem Transport. Der Transport bekommt das Zeitlimit als vierten Parameter.
 */
function whCustomService(Database $db, \Closure $transport, \ArrayObject $clock): W
{
    return new W(
        $db,
        static fn (string $plain, int $id): string => 'ENC[' . $id . ']' . strrev($plain),
        static fn (string $value, int $id): string => str_starts_with($value, 'ENC[' . $id . ']') ? strrev(substr($value, strlen('ENC[' . $id . ']'))) : '',
        $transport,
        static fn (): int => (int) $clock['now'],
        null,
        static fn (string $host): array => ['93.184.215.14']
    );
}

T::run('AP-08 (08.7): nach 30 Tagen noch offene Zustellungen werden aufgegeben, nicht verspätet gesendet', static function (): void {
    $f = whFixture();
    $s = $f['service'];
    $a = $s->createEndpoint('A', 'https://hooks.example.com/a', ['user.registered'], 1);
    $s->dispatch('user.registered', ['user_id' => 1]);
    $s->dispatch('user.registered', ['user_id' => 2]);
    // Zweite Zustellung ohne Termin (z. B. Altbestand): wurde nie zugestellt und nie gelöscht.
    $f['db']->execute("UPDATE cms_webhook_deliveries SET next_attempt_at = NULL WHERE id = 2");
    $f['clock']['now'] += 40 * 86400;
    $s->dispatch('user.registered', ['user_id' => 3]);
    T::same(2, $s->countPurgeable(30), 'Trockenlauf zählt die beiden alten offenen Zustellungen');
    T::same(['pending', 'pending', 'pending'], array_column($f['db']->get_results('SELECT status FROM cms_webhook_deliveries ORDER BY id'), 'status'), 'Trockenlauf ändert nichts');
    T::same(['delivered' => 1, 'failed' => 0, 'dead' => 0], $s->deliverDue(), 'nur die frische Zustellung wird gesendet');
    T::same(1, count($f['sent']), 'genau ein Versand');
    T::same(['user_id' => 3], json_decode((string) $f['sent'][0]['body'], true)['data'] ?? null, 'gesendet wurde das frische Ereignis, nicht das 40 Tage alte');
    $rows = $f['db']->get_results('SELECT status, last_error, next_attempt_at FROM cms_webhook_deliveries ORDER BY id');
    T::same([['dead', W::STALE_PENDING_REASON, null], ['dead', W::STALE_PENDING_REASON, null], ['delivered', null, null]],
        array_map(static fn (object $r): array => [$r->status, $r->last_error, $r->next_attempt_at], $rows), 'alte offene Zustellungen (fällig und ohne Termin) aufgegeben, mit Grund');
    T::same(2, $s->purgeDeliveries(30), 'Löschfrist entfernt sie');
    T::same(['delivered'], array_column($f['db']->get_results('SELECT status FROM cms_webhook_deliveries'), 'status'), 'frische Zustellung bleibt');

    // Löschfrist ohne vorherigen Cron-Lauf: purgeDeliveries() gibt selbst auf und löscht.
    $s->dispatch('user.registered', ['user_id' => 4]);
    $f['clock']['now'] += 31 * 86400;
    T::same([2, 2], [$s->countPurgeable(30), $s->purgeDeliveries(30)], 'Löschfrist allein: alte offene und alte zugestellte Zustellung gezählt und gelöscht');
    T::same(0, (int) $f['db']->get_var('SELECT COUNT(*) FROM cms_webhook_deliveries'), 'nichts übrig');

    // Wiedereinschalten: Reste aus der inaktiven Zeit (Wettlauf dispatch/Abschalten) gehen nicht mehr hinaus.
    $id = (int) $a['id'];
    $s->dispatch('user.registered', ['user_id' => 5]);
    $f['db']->execute('UPDATE cms_webhook_endpoints SET is_active = 0, disabled_reason = ? WHERE id = ?', ['von Hand', $id]);
    $f['clock']['now'] += 3 * 86400;
    $before = count($f['sent']);
    T::same(['success' => true], $s->updateEndpoint($id, 'A', 'https://hooks.example.com/a', ['user.registered'], true), 'Wiedereinschalten');
    T::same(['dead', 'Vor dem Wiedereinschalten angelegt.'], array_values((array) $f['db']->get_row("SELECT status, last_error FROM cms_webhook_deliveries ORDER BY id DESC LIMIT 1")), 'Zustellung aus der inaktiven Zeit aufgegeben');
    T::same(['delivered' => 0, 'failed' => 0, 'dead' => 0], $s->deliverDue(), 'danach nichts fällig');
    T::same($before, count($f['sent']), 'Transport nicht aufgerufen');
    $s->dispatch('user.registered', ['user_id' => 6]);
    T::same(['delivered' => 1, 'failed' => 0, 'dead' => 0], $s->deliverDue(), 'neue Ereignisse nach dem Wiedereinschalten werden zugestellt');
    T::same(['success' => true], $s->updateEndpoint($id, 'A2', 'https://hooks.example.com/a', ['user.registered'], true), 'Umbenennen eines aktiven Empfängers…');
    $s->dispatch('user.registered', ['user_id' => 7]);
    T::same(['success' => true], $s->updateEndpoint($id, 'A3', 'https://hooks.example.com/a', ['user.registered'], true), '…und noch einmal mit offener Zustellung');
    T::same('pending', (string) $f['db']->get_var('SELECT status FROM cms_webhook_deliveries ORDER BY id DESC LIMIT 1'), 'gibt bei einem aktiven Empfänger nichts auf');
    T::check(str_contains(whSource('core/Services/FeatureHooks/WebhookHooks.php'), 'nach 30 Tagen noch offene'), 'Beschreibung der Löschregel nennt offene Zustellungen');
});

T::run('AP-20.5: hängende Empfänger verdrängen keine gesunden und überziehen das Budget nicht', static function (): void {
    $db = whDatabase();
    $clock = new \ArrayObject(['now' => strtotime('2026-11-15 10:00:00')]);
    $calls = new \ArrayObject();
    $sleep = new \ArrayObject(['on' => false]);
    $transport = static function (string $url, array $headers, string $body, int $timeout = W::TIMEOUT) use ($calls, $sleep): array {
        $calls[] = ['host' => (string) parse_url($url, PHP_URL_HOST), 'timeout' => $timeout];
        if (str_contains($url, 'hang.example.com')) {
            if ($sleep['on']) {
                usleep($timeout * 1000000);
            }

            return ['success' => false, 'status' => 0, 'error' => 'Operation timed out after ' . $timeout . '000 milliseconds'];
        }

        return ['success' => true, 'status' => 204];
    };
    $s = whCustomService($db, $transport, $clock);
    $hang = (int) $s->createEndpoint('Hängt', 'https://hang.example.com/h', ['user.registered'], 1)['id'];
    $ok = (int) $s->createEndpoint('Gesund', 'https://ok.example.com/o', ['user.registered'], 1)['id'];
    for ($i = 1; $i <= 3; $i++) {
        $s->dispatch('user.registered', ['user_id' => $i]);
    }
    T::same(['delivered' => 3, 'failed' => 1, 'dead' => 0], $s->deliverDue(), 'ein Fehlversuch an den hängenden Empfänger, alles an den gesunden zugestellt');
    $hosts = array_column($calls->getArrayCopy(), 'host');
    T::same(1, count(array_keys($hosts, 'hang.example.com', true)), '(a) hängender Empfänger: genau ein Versuch je Lauf');
    T::same(3, count(array_keys($hosts, 'ok.example.com', true)), '(a) gesunder Empfänger: alle drei Zustellungen');
    T::same([['pending', 0], ['pending', 0]], array_map(static fn (object $r): array => [$r->status, (int) $r->attempts],
        $db->get_results('SELECT status, attempts FROM cms_webhook_deliveries WHERE endpoint_id = ? AND attempts = 0 ORDER BY id', [$hang])), '(a) übrige Zustellungen des hängenden Empfängers bleiben offen, ohne gezählten Versuch');
    T::same([10, 10, 10, 10], array_column($calls->getArrayCopy(), 'timeout'), '(c) ohne Budgetgrenze: Zeitlimit 10 s');

    // (b) Gestörter Empfänger (consecutive_failures > 0) kommt nach dem gesunden, auch wenn seine Zustellung älter ist.
    $calls->exchangeArray([]);
    $clock['now'] += 120;
    $s->dispatch('user.registered', ['user_id' => 4]);
    $s->deliverDue(50, 3.5);
    T::same('ok.example.com', $calls[0]['host'] ?? '', '(b) erster Aufruf an den gesunden Empfänger');
    T::same(3, $calls[0]['timeout'] ?? 0, '(c) Zeitlimit höchstens Restbudget: deliverDue(50, 3.5) → 3 s');
    T::same(1, count(array_keys(array_column($calls->getArrayCopy(), 'host'), 'hang.example.com', true)), '(a) wieder nur ein Versuch an den hängenden Empfänger');
    T::same(0, (int) $db->get_var("SELECT COUNT(*) FROM cms_webhook_deliveries WHERE endpoint_id = ? AND status <> 'delivered'", [$ok]), 'gesunder Empfänger: alles zugestellt');

    // (d) Zeitmessung: Der Transport wartet sein Zeitlimit ab (wie ein Empfänger, der nie antwortet).
    $sleep['on'] = true;
    $calls->exchangeArray([]);
    $clock['now'] += 3600;
    $started = microtime(true);
    $s->deliverDue(50, 1.5);
    $elapsed = microtime(true) - $started;
    T::check($elapsed < 2.5, '(d) deliverDue(50, 1.5) mit hängendem Empfänger dauert < 2,5 s', sprintf('%.2f s', $elapsed));
    T::same([1], array_column($calls->getArrayCopy(), 'timeout'), '(d) ein Versuch mit 1 s Zeitlimit');

    // Eine URL-Ablehnung zählt ebenfalls einen Fehlversuch je Lauf.
    $sleep['on'] = false;
    $calls->exchangeArray([]);
    $clock['now'] += 7200;
    $db->execute("UPDATE cms_webhook_endpoints SET is_active = 0 WHERE id = ?", [$hang]);
    $bad = (int) $s->createEndpoint('Altziel', 'https://alt.example.com/x', ['user.registered'], 1)['id'];
    $db->execute("UPDATE cms_webhook_endpoints SET url = 'http://alt.example.com/x' WHERE id = ?", [$bad]);
    $s->dispatch('user.registered', ['user_id' => 5]);
    $s->dispatch('user.registered', ['user_id' => 6]);
    $s->deliverDue();
    $s->deliverDue();
    T::same(2, (int) $db->get_var('SELECT SUM(attempts) FROM cms_webhook_deliveries WHERE endpoint_id = ?', [$bad]), 'abgelehnte URL: beide Zustellungen mit gezähltem Versuch');
    T::same([], array_values(array_filter(array_column($calls->getArrayCopy(), 'host'), static fn (string $h): bool => $h === 'alt.example.com')), 'abgelehnte URL: kein Transportaufruf');
    T::same([20.0, 5.0, 0.0, 20.0], [
        \CMS\Services\FeatureHooks\WebhookHooks::cronBudget(120.0),
        \CMS\Services\FeatureHooks\WebhookHooks::cronBudget(5.0),
        \CMS\Services\FeatureHooks\WebhookHooks::cronBudget(0.0),
        \CMS\Services\FeatureHooks\WebhookHooks::cronBudget(),
    ], 'Cron: Budget höchstens Restzeit des Cron-Laufs (ohne Grenze 20 s)');
    T::check(str_contains(whSource('core/Services/FeatureHooks/WebhookHooks.php'), 'deliverDue(50, self::cronBudget())')
        && str_contains(whSource('core/Services/FeatureHooks/WebhookHooks.php'), 'CronRunnerService::remainingSeconds()'), 'Cron-Hooks nutzen die Restzeit des Cron-Laufs');
});

T::run('Zustellung praktisch: echter HTTP-Empfänger, Signaturprüfung beim Empfänger, gleichzeitiger Cron (AP-12 INFO-9)', static function (): void {
    if (!function_exists('curl_init') || !function_exists('proc_open')) {
        T::info('übersprungen: curl oder proc_open fehlt');

        return;
    }
    // Empfänger wie bei einem Kunden: prüft v1=HMAC-SHA256(Geheimnis, Zeitstempel.Body) und den Zeitstempel, protokolliert jede
    // Zustell-ID und antwortet nach einer kurzen Bearbeitungszeit mit 204. Die SSRF-Prüfung lässt lokale Ziele nicht zu; die
    // Adresse des Empfängers (https://hooks.example.com) wird deshalb erst im Transport auf den lokalen Server umgelenkt.
    $dir = sys_get_temp_dir() . '/cms-webhooks-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($dir);
    file_put_contents($dir . '/receiver.php', <<<'PHP'
<?php
$body = (string) file_get_contents('php://input');
$ts = (int) ($_SERVER['HTTP_X_365CMS_TIMESTAMP'] ?? 0);
$expected = 'v1=' . hash_hmac('sha256', $ts . '.' . $body, (string) getenv('WH_SECRET'));
$valid = hash_equals($expected, (string) ($_SERVER['HTTP_X_365CMS_SIGNATURE'] ?? '')) && abs(time() - $ts) < 300;
file_put_contents(getenv('WH_LOG'), json_encode(['id' => $_SERVER['HTTP_X_365CMS_DELIVERY'] ?? '', 'event' => $_SERVER['HTTP_X_365CMS_EVENT'] ?? '', 'valid' => $valid]) . "\n", FILE_APPEND | LOCK_EX);
usleep(200000);
http_response_code($valid ? 204 : 401);
PHP);
    $f = whFixture();
    // Der Dienst unten nutzt die echte Uhr (der Empfänger prüft den Zeitstempel); seit 4.3.4 (AP-08 08.7) gäbe er sonst
    // die mit der Testuhr angelegte, scheinbar 30 Tage alte Zustellung auf.
    $f['clock']['now'] = time();
    $s0 = $f['service'];
    $endpoint = $s0->createEndpoint('Kunde', 'https://hooks.example.com/365cms', ['content.published'], 1);
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $address = (string) stream_socket_get_name($probe, false);
    fclose($probe);
    $server = proc_open([PHP_BINARY, '-S', $address, $dir . '/receiver.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, $dir,
        array_merge(getenv(), ['WH_SECRET' => (string) $endpoint['secret'], 'WH_LOG' => $dir . '/received.log']));
    for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', (int) substr($address, strrpos($address, ':') + 1)) === false; $i++) {
        usleep(50000);
    }
    try {
        $cron = new \ArrayObject(['service' => null, 'runs' => 0]);
        $service = new W(
            $f['db'],
            static fn (string $plain, int $id): string => 'ENC[' . $id . ']' . strrev($plain),
            static fn (string $value, int $id): string => str_starts_with($value, 'ENC[' . $id . ']') ? strrev(substr($value, strlen('ENC[' . $id . ']'))) : '',
            static function (string $url, array $headers, string $body) use ($address, $cron): array {
                // Während die erste Anfrage läuft, startet der Cron (cms_cron_mail_queue) und arbeitet die Warteschlange ab.
                if ($cron['runs'] === 0) {
                    $cron['runs']++;
                    $cron['result'] = $cron['service']->deliverDue();
                }
                $lines = [];
                foreach ($headers as $name => $value) {
                    $lines[] = $name . ': ' . $value;
                }
                $ch = curl_init(str_replace('https://hooks.example.com', 'http://' . $address, $url));
                curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $lines, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
                curl_exec($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_close($ch);

                return ['success' => $status >= 200 && $status < 300, 'status' => $status, 'error' => $status === 0 ? 'keine Antwort' : ''];
            }
        );
        $cron['service'] = $service;
        $s0->dispatch('content.published', ['type' => 'post', 'id' => 11]);
        $test = $service->sendTest((int) $endpoint['id']);
        $received = array_map(static fn (string $line): array => (array) json_decode($line, true), file($dir . '/received.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
        $ids = array_column($received, 'id');
        T::check(!empty($test['success']), 'Test senden: zugestellt (' . ($test['message'] ?? $test['error'] ?? '') . ')');
        T::same(2, count($received), 'Empfänger erhält zwei Anfragen: das Testereignis und das ausstehende Ereignis');
        T::same(count($ids), count(array_unique($ids)), 'jede Zustell-ID genau einmal (vorher: das Testereignis zweimal, vom Test und vom gleichzeitigen Cron)');
        T::same([true, true], array_column($received, 'valid'), 'Empfänger prüft die Signatur über Zeitstempel und Body mit dem Geheimnis: gültig');
        $events = array_column($received, 'event');
        sort($events);
        T::same(['content.published', 'webhook.test'], $events, 'Ereignisse: Testereignis und content.published');
        T::same(['delivered', 'delivered'], array_column($f['db']->get_results('SELECT status FROM cms_webhook_deliveries ORDER BY id'), 'status'), 'beide Zustellungen gespeichert als zugestellt');
        T::same(['delivered' => 0, 'failed' => 0, 'dead' => 0], $service->deliverDue(), 'danach nichts mehr fällig');
    } finally {
        proc_terminate($server);
        proc_close($server);
        array_map('unlink', glob($dir . '/*') ?: []);
        rmdir($dir);
    }
});

T::run('Schlüsselwechsel: Geheimnisse auf den aktuellen Schlüssel bringen (NEW-07-1, 4.3.4)', static function (): void {
    $db = whDatabase();
    // „OLD[id]“ = früherer Schlüssel, „NEW[id]“ = aktueller Schlüssel, „KAPUTT“ = Schlüssel fehlt (Entschlüsselung wirft).
    $race = new \ArrayObject(['id' => 0]);
    $service = new W(
        $db,
        static fn (string $plain, int $id): string => 'NEW[' . $id . ']' . $plain,
        static function (string $value, int $id) use ($db, $race): string {
            if ((int) $race['id'] === $id) {
                // Zwischen Lesen und Schreiben erzeugt jemand ein neues Geheimnis (Admin „Neu erzeugen“).
                $db->execute('UPDATE cms_webhook_endpoints SET secret_encrypted = ? WHERE id = ?', ['NEW[' . $id . ']parallel', $id]);
            }
            foreach (['OLD', 'NEW'] as $tag) {
                if (str_starts_with($value, $tag . '[' . $id . ']')) {
                    return substr($value, strlen($tag . '[' . $id . ']'));
                }
            }
            throw new \RuntimeException('Schlüssel ist nicht konfiguriert');
        },
        static fn (): array => ['success' => true, 'status' => 200],
        null,
        null,
        static fn (string $host): array => ['93.184.215.14'],
        static fn (string $value): bool => !str_starts_with($value, 'NEW[')
    );
    $insert = static fn (int $id, string $secret) => $db->execute('INSERT INTO cms_webhook_endpoints (id, name, url, events_json, secret_encrypted) VALUES (?, ?, ?, ?, ?)', [$id, 'E' . $id, 'https://hooks.example.com/' . $id, '[]', $secret]);
    $insert(1, 'OLD[1]geheim-eins');
    $insert(2, 'NEW[2]geheim-zwei');
    $insert(3, 'KAPUTT');
    $insert(4, '');
    $insert(5, 'OLD[5]geheim-fuenf');
    $secrets = static fn (): array => $db->sqlite->query('SELECT id, secret_encrypted FROM cms_webhook_endpoints ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);

    T::same(false, $service->migrateStoredSecrets(1), 'Limit 1 bei zwei offenen Werten: false (weitere offen)');
    T::same('NEW[1]geheim-eins', $secrets()[1], 'erster Wert mit dem aktuellen Schlüssel neu verschlüsselt');
    T::same(true, $service->migrateStoredSecrets(), 'zweiter Lauf: true (nichts mehr offen)');
    T::same([1 => 'NEW[1]geheim-eins', 2 => 'NEW[2]geheim-zwei', 3 => 'KAPUTT', 4 => '', 5 => 'NEW[5]geheim-fuenf'], $secrets(), 'alte Werte umgeschlüsselt; aktuelle, leere und nicht lesbare unverändert');
    $before = $secrets();
    T::same([true, $before], [$service->migrateStoredSecrets(), $secrets()], 'dritter Lauf ändert nichts (idempotent)');

    $insert(6, 'OLD[6]alt');
    $race['id'] = 6;
    $service->migrateStoredSecrets();
    T::same('NEW[6]parallel', $secrets()[6], 'paralleles Neuerzeugen wird nicht überschrieben (bedingtes UPDATE)');

    $empty = new class () extends Database {
        public function __construct()
        {
        }

        public function get_results(string $query, array $params = []): array
        {
            throw new \RuntimeException('Tabelle fehlt');
        }

        public function getPrefix(): string
        {
            return 'cms_';
        }
    };
    T::same(true, (new W($empty, static fn (string $p, int $i): string => $p, static fn (string $v, int $i): string => $v))->migrateStoredSecrets(), 'fehlende Tabelle: true (der Bootstrap-Lauf bleibt nicht hängen)');

    $bootstrap = whSource('core/Bootstrap.php');
    T::check(
        str_contains($bootstrap, '&& Services\\Webhooks\\WebhookService::getInstance()->migrateStoredSecrets()')
            && str_contains($bootstrap, "Services\\CryptoService::getInstance()->keyRingId() . 'w'"),
        'Bootstrap::migrateStoredSecrets() bringt auch Webhook-Geheimnisse um (Variante „w“: einmal nachgeholt)'
    );
});

T::run('Einbindung (Quelltext)', static function (): void {
    $hooks = whSource('core/Services/FeatureHooks/WebhookHooks.php');
    foreach (["'cms_backup_offsite_uploaded'", "'cms_backup_offsite_failed'", "'cms_content_submitted'", "'cms_content_status_changed'", "'user_registered'", "'cms_cron_mail_queue'", "'cms_cron_hourly'"] as $hook) {
        T::check(str_contains($hooks, $hook), 'Hook ' . $hook);
    }
    T::check(str_contains($hooks, "['user_id' => (int) \$userId]") && !str_contains($hooks, 'email'), 'user.registered nur mit Benutzer-ID (keine E-Mail)');
    T::check(str_contains($hooks, 'DataRetentionService::registerRule('), 'Löschfrist registriert');
    T::check(str_contains(whSource('core/Services/FeatureHooks/Registry.php'), 'WebhookHooks::class'), 'Hooks registriert');
    T::check(str_contains(whSource('core/Services/Content/ContentWorkflow.php'), "Hooks::doAction('cms_content_status_changed'"), 'Statuswechsel-Hook im Freigabe-Ablauf');
    $service = whSource('core/Services/Webhooks/WebhookService.php');
    T::check(str_contains($service, "'maxBytes' => self::RESPONSE_LIMIT") && str_contains($service, 'RESPONSE_LIMIT = 65536') && str_contains($service, 'TIMEOUT = 10;')
        && str_contains($service, 'string $body, int $timeout = self::TIMEOUT): array') && str_contains($service, "\$timeout = max(1, min(self::TIMEOUT, \$timeout));") && str_contains($service, "'timeout' => \$timeout,"),
        'Antwort auf 64 KB begrenzt, Timeout höchstens 10 s (seit 4.3.4 höchstens das Restbudget des Laufs)');
    T::check(str_contains($service, '\\CMS\\Http\\Client::getInstance()->post('), 'Zustellung über Http\\Client (SSRF-Schutz)');
    T::check(str_contains(whSource('admin/webhooks.php'), "hasCapability('webhooks.manage')") && str_contains(whSource('admin/modules/users/RolesModule.php'), "'webhooks.manage'"), 'Recht webhooks.manage');
    $view = whSource('admin/views/system/webhooks.php');
    T::same(substr_count($view, '<form method="post"'), substr_count($view, 'name="csrf_token"'), 'jedes POST-Formular trägt ein CSRF-Token');
    T::check(!preg_match('/<script|\son[a-z]+=/i', $view), 'keine Inline-Skripte (CSP)');
    T::check(!str_contains($view, 'secret'), 'Formulare zeigen kein Geheimnis');
});

T::finish();
