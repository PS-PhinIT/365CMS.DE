<?php
/**
 * Missbrauchsschutz unter Gleichzeitigkeit (Audit 4.3.6, AP-436-17): Ratenlimits in `login_attempts` gegen eine echte MariaDB/MySQL.
 *
 *  - AUTH-04: IPv6-Adressen zählen je /64 (`Security::rateLimitIp()`), IPv4 und IPv4 in IPv6 je Adresse; gespeichert wird die
 *    Netzadresse (eine gültige IP).
 *  - RACE-02: `checkDbRateLimit()` reserviert vor dem Zählen, `recordDbRateLimitAttempt()` bestätigt, ohne Bestätigung verfällt die
 *    Reservierung am Ende der Anfrage; `consumeDbRateLimit()`; `releaseDbRateLimitAttempt()` löscht die eigene Zeile. Parallel
 *    (30 Prozesse, Startsignal per Datei, eigene Verbindung je Prozess) ergeben die Muster der Aufrufer genau das Limit: Prüfen,
 *    Arbeit, Zählen (Registrierung, Suche, Passkey-Login), Kennung (Kontogrenze der E-Mail-Änderung), echte Kommentare
 *    (`CommentService::createPendingComment()`).
 *  - RACE-03 / CORE-16: Newsletter-Anmeldung je IP (`NewsletterFrontendController::rateLimited()`) und Bestätigungsmail je Empfänger
 *    (`NewsletterRepository::claimConfirmationSend()`) parallel; erneute Anmeldung nach Abmeldung über `NewsletterMailer` mit
 *    Versand-Attrappe (eine Mail mit gültigem Token, auch 30-fach parallel; Rücknahme bei Versandfehler).
 *  - RACE-02: Passwort-Reset je Konto und je Token (`CmsAuthPageService`), erneuter Versand der Bestätigungsmail
 *    (`EmailVerificationService::resend()`), je 30 IP-Adressen parallel.
 *  - RACE-04: echte `EmailChangeService::request()` von drei Konten an dieselbe fremde Adresse: höchstens drei Mails je Stunde.
 *  - RACE-05: Standard-Schranke der Rechenaufgabe (`MathChallenge::defaultAlternativeGate()`): drei Lösungen je IP und Stunde.
 *
 * Ohne CMS_TEST_DB_HOST/CMS_TEST_DB_USER laufen nur die Prüfungen ohne Datenbank.
 *
 *   php TESTS/rate-limits/run.php [-v]
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
define('CMS_DEBUG', false);
define('LOG_LEVEL', 'emergency');
define('LOG_PATH', sys_get_temp_dir() . '/cms-tests-logs-rate-limits-' . getmypid() . '/');
define('SITE_URL', 'https://example.test');
date_default_timezone_set('Europe/Berlin');
ini_set('error_log', '/dev/null');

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

use CMS\Database;
use CMS\SchemaManager;
use CMS\Security;

T::$verbose = in_array('-v', $argv ?? [], true);

T::run('AUTH-04: Schlüssel je IP (IPv6 je /64, IPv4 je Adresse)', static function (): void {
    T::same(64, Security::RATE_LIMIT_IPV6_PREFIX, 'Präfixlänge /64');
    T::same('2001:db8:1:2::', Security::rateLimitIp('2001:db8:1:2:aaaa:bbbb:cccc:dddd'), 'IPv6: Netzadresse des /64');
    T::same(Security::rateLimitIp('2001:db8:1:2::1'), Security::rateLimitIp('2001:0db8:0001:0002:ffff::9'), 'zwei Adressen aus demselben /64: derselbe Schlüssel');
    T::check(Security::rateLimitIp('2001:db8:1:2::1') !== Security::rateLimitIp('2001:db8:1:3::1'), 'anderes /64: anderer Schlüssel');
    T::same('203.0.113.7', Security::rateLimitIp('203.0.113.7'), 'IPv4 unverändert');
    T::same('203.0.113.7', Security::rateLimitIp('::ffff:203.0.113.7'), 'IPv4 in IPv6 zählt als IPv4');
    T::same(['0.0.0.0', '::', '', 'kaputt'], array_map([Security::class, 'rateLimitIp'], ['0.0.0.0', '::', '', 'kaputt']), 'Nulladressen, leer und ungültig unverändert');
    T::check(filter_var(Security::rateLimitIp('2001:db8:ffff:ffff:1::'), FILTER_VALIDATE_IP) !== false && strlen(Security::rateLimitIp('ffff:ffff:ffff:ffff:1:2:3:4')) <= 45, 'Schlüssel ist eine gültige IP und passt in ip_address (45)');
});

T::run('RACE-02: Bestellformular zählt vor dem INSERT, nicht erst bei Erfolg (statisch, orders.php ist ein Seitenskript)', static function (): void {
    $source = (string) file_get_contents(ABSPATH . 'orders.php');
    $check = strpos($source, "Security::checkDbRateLimit(\$clientIp, 'checkout_order'");
    $record = strpos($source, "Security::recordDbRateLimitAttempt(\$clientIp, 'checkout_order')");
    $insert = strpos($source, "\$db->insert('orders'");
    T::check($check !== false && $record !== false && $insert !== false, 'Prüfung, Zählung und INSERT vorhanden');
    T::check($check < $record && $record < $insert, 'Reihenfolge: prüfen (reserviert), zählen, dann INSERT');
    T::same(1, substr_count($source, "recordDbRateLimitAttempt(\$clientIp, 'checkout_order')"), 'genau eine Zählung (nicht zusätzlich nach dem Erfolg)');
});

if (!MariaDbTestDatabase::configured()) {
    T::info('Datenbank-Abschnitte ' . MariaDbTestDatabase::skipNotice());
    T::finish();
}

$db = MariaDbTestDatabase::create();
$pdo = $db->getPdo();
foreach (SchemaManager::getSchemaQueries('cms_', 'utf8mb4') as $sql) {
    $pdo->exec($sql);
}
(new ReflectionProperty(Database::class, 'instance'))->setValue(null, $db);

/** Zeilen in login_attempts je Aktion (optional je ip_address). */
function rlRows(PDO $pdo, string $action, ?string $ip = null): int
{
    $sql = 'SELECT COUNT(*) FROM cms_login_attempts WHERE action = ' . $pdo->quote(Security::normalizeRateLimitAction($action)) . ($ip !== null ? ' AND ip_address = ' . $pdo->quote($ip) : '');

    return (int) $pdo->query($sql)->fetchColumn();
}

/**
 * Startet je Auftrag einen eigenen PHP-Prozess (`worker.php`), wartet, bis alle bereit sind, gibt das Startsignal und liefert die
 * Ergebnisse (je Prozess ein JSON-Wert) in Auftragsreihenfolge.
 *
 * @param list<array<string, mixed>> $jobs
 * @return list<mixed>
 */
function rlParallel(MariaDbTestDatabase $db, array $jobs): array
{
    $dir = sys_get_temp_dir() . '/cms-rate-limits-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0775, true);
    $procs = $pipes = [];
    foreach ($jobs as $i => $job) {
        $job += ['db' => $db->databaseName, 'ready' => $dir . '/ready' . $i, 'start' => $dir . '/start', 'ip' => '198.51.100.20'];
        file_put_contents($dir . '/job' . $i . '.json', json_encode($job));
        $procs[$i] = proc_open([PHP_BINARY, __DIR__ . '/worker.php', $dir . '/job' . $i . '.json'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
    }
    $deadline = microtime(true) + 60;
    while (count(glob($dir . '/ready*') ?: []) < count($jobs) && microtime(true) < $deadline) {
        foreach ($procs as $i => $proc) {
            if (!is_file($dir . '/ready' . $i) && !proc_get_status($proc)['running']) {
                $deadline = 0.0; // ein Prozess ist vor dem Startsignal beendet (Fehler): nicht weiter warten
            }
        }
        usleep(5000);
    }
    touch($dir . '/start');
    $results = [];
    $failure = null;
    try {
        // Alle Prozesse einsammeln, auch wenn einer kein Ergebnis liefert; danach melden.
        foreach ($procs as $i => $proc) {
            $out = (string) stream_get_contents($pipes[$i][1]);
            $err = (string) stream_get_contents($pipes[$i][2]);
            fclose($pipes[$i][1]);
            fclose($pipes[$i][2]);
            proc_close($proc);
            $lines = array_values(array_filter(explode("\n", trim($out)), static fn (string $l): bool => $l !== ''));
            $decoded = json_decode((string) end($lines), true);
            if (!is_array($decoded) || !array_key_exists('result', $decoded)) {
                $failure ??= 'Worker ' . $i . ' ohne Ergebnis: ' . trim($out . ' ' . $err);
                continue;
            }
            $results[] = $decoded['result'];
        }
    } finally {
        // Auftragsdateien und die Protokollordner der Worker (LOG_PATH = <Ordner>/log-<pid>/) entfernen, auch bei Fehlern.
        rlRemoveDir($dir);
    }
    if ($failure !== null) {
        throw new RuntimeException($failure);
    }

    return $results;
}

/** Löscht das Arbeitsverzeichnis von rlParallel() samt Unterordnern. */
function rlRemoveDir(string $dir): void
{
    foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
        if (in_array(basename($file), ['.', '..'], true)) {
            continue;
        }
        is_dir($file) && !is_link($file) ? rlRemoveDir($file) : @unlink($file);
    }
    @rmdir($dir);
}

/** @return list<array<string, mixed>> $n gleiche Aufträge */
function rlJobs(int $n, array $job): array
{
    return array_fill(0, $n, $job);
}

T::run('AUTH-04: Fehlversuche aus einem IPv6-/64 zählen gemeinsam, IPv4 je Adresse', static function () use ($pdo): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    for ($i = 1; $i <= 5; $i++) {
        Security::recordDbRateLimitAttempt('2001:db8:1:2::' . dechex($i), 'login', 'opfer');
    }
    T::same(5, rlRows($pdo, 'login', '2001:db8:1:2::'), 'gespeichert unter der Netzadresse des /64 (keine volle Adresse)');
    T::same(false, Security::checkDbRateLimit('2001:db8:1:2::6', 'login', 5, 900), 'sechste Adresse aus demselben /64: gesperrt (früher je Adresse 1 Versuch)');
    T::same(true, Security::checkDbRateLimit('2001:db8:1:3::1', 'login', 5, 900), 'anderes /64: erlaubt');
    Security::releasePendingRateLimitReservations();

    for ($i = 1; $i <= 5; $i++) {
        Security::recordDbRateLimitAttempt('203.0.113.' . $i, 'login');
    }
    T::same(true, Security::checkDbRateLimit('203.0.113.6', 'login', 5, 900), 'IPv4: jede Adresse zählt für sich (unverändert)');
    Security::releasePendingRateLimitReservations();
    for ($i = 1; $i <= 4; $i++) {
        Security::recordDbRateLimitAttempt('203.0.113.50', 'login');
    }
    Security::recordDbRateLimitAttempt('::ffff:203.0.113.50', 'login');
    T::same(false, Security::checkDbRateLimit('203.0.113.50', 'login', 5, 900), 'IPv4 in IPv6 zählt bei derselben IPv4-Adresse mit');
    T::same(false, Security::consumeDbRateLimit('2001:db8:1:2::ffff', 'login', 5, 900), 'consumeDbRateLimit(): ebenfalls je /64');
    Security::releaseDbRateLimitAttempt('2001:db8:1:2::77', 'login', 'opfer');
    T::same(4, rlRows($pdo, 'login', '2001:db8:1:2::'), 'releaseDbRateLimitAttempt(): findet die Zeile über den /64-Schlüssel');
    Security::releasePendingRateLimitReservations();
});

T::run('RACE-02: Reservierung in checkDbRateLimit(), Bestätigung durch record, Verfall ohne Bestätigung', static function () use ($pdo): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $ip = '198.51.100.1';
    T::same(true, Security::checkDbRateLimit($ip, 'register', 5, 900), 'Prüfung erlaubt');
    T::same(1, rlRows($pdo, 'register'), 'die Prüfung hat ihren Platz schon belegt (für parallele Anfragen sichtbar)');
    Security::recordDbRateLimitAttempt($ip, 'register', 'max');
    T::same(1, rlRows($pdo, 'register'), 'record bestätigt die Reservierung statt eine zweite Zeile zu schreiben');
    T::same('max', $pdo->query("SELECT username FROM cms_login_attempts WHERE action = 'register'")->fetchColumn(), 'Bestätigung übernimmt die Kennung');
    Security::releasePendingRateLimitReservations();
    T::same(1, rlRows($pdo, 'register'), 'bestätigte Zeile bleibt am Ende der Anfrage');

    T::same(true, Security::checkDbRateLimit($ip, 'passkey_login', 5, 900), 'Prüfung ohne anschließenden Fehlversuch (Passkey-Login erfolgreich)');
    T::same(1, rlRows($pdo, 'passkey_login'), 'Reservierung während der Anfrage');
    Security::releasePendingRateLimitReservations();
    T::same(0, rlRows($pdo, 'passkey_login'), 'ohne Bestätigung verfällt die Reservierung am Ende der Anfrage (Erfolg zählt nicht)');

    // Grenze genau: vier bestätigte Versuche, die fünfte Prüfung ist erlaubt, die sechste nicht; Ablehnung schreibt nichts.
    $pdo->exec('DELETE FROM cms_login_attempts');
    for ($i = 0; $i < 4; $i++) {
        Security::recordDbRateLimitAttempt($ip, 'site_search');
    }
    Security::releasePendingRateLimitReservations();
    T::same(true, Security::checkDbRateLimit($ip, 'site_search', 5, 60), 'fünfter Versuch erlaubt');
    T::same(true, Security::checkDbRateLimit($ip, 'site_search', 5, 60), 'erneute Prüfung derselben Anfrage zählt die eigene Reservierung nicht doppelt');
    Security::recordDbRateLimitAttempt($ip, 'site_search');
    Security::releasePendingRateLimitReservations();
    T::same(false, Security::checkDbRateLimit($ip, 'site_search', 5, 60), 'sechster Versuch gesperrt');
    T::same(5, rlRows($pdo, 'site_search'), 'Ablehnung nimmt ihre Reservierung sofort zurück');
    Security::releasePendingRateLimitReservations();

    // Muster „erst zählen, dann prüfen“ (Anmeldung, Re-Auth) unverändert: record, dann check mit $max + 1.
    $pdo->exec('DELETE FROM cms_login_attempts');
    $allowed = [];
    for ($i = 0; $i < 7; $i++) {
        Security::recordDbRateLimitAttempt($ip, 'login', 'u');
        $allowed[] = Security::checkDbRateLimit($ip, 'login', 5 + 1, 900);
        Security::releasePendingRateLimitReservations();
    }
    T::same([true, true, true, true, true, false, false], $allowed, 'Anmeldung: fünf Fehlversuche erlaubt, ab dem sechsten gesperrt');
    T::same(7, rlRows($pdo, 'login'), 'kein zusätzlicher Eintrag durch die Prüfung');

    // releaseDbRateLimitAttempt() löscht die eigene Zeile, nicht die jüngste fremde.
    $pdo->exec('DELETE FROM cms_login_attempts');
    Security::recordDbRateLimitAttempt($ip, 'login', 'u');
    $own = (int) $pdo->query('SELECT MAX(id) FROM cms_login_attempts')->fetchColumn();
    $pdo->exec("INSERT INTO cms_login_attempts (username, ip_address, action, attempted_at) VALUES ('u', '{$ip}', 'login', NOW())");
    Security::releaseDbRateLimitAttempt($ip, 'login', 'u');
    T::same([0, 1], [(int) $pdo->query("SELECT COUNT(*) FROM cms_login_attempts WHERE id = {$own}")->fetchColumn(), rlRows($pdo, 'login')], 'Rücknahme trifft die eigene Zeile, die parallele bleibt');
    Security::releasePendingRateLimitReservations();

    // Kennung (checkDbIdentifierRateLimit + record) wie die Kontogrenze der E-Mail-Änderung.
    $pdo->exec('DELETE FROM cms_login_attempts');
    T::same(true, Security::checkDbIdentifierRateLimit('uid:7', 'email_change', 5, 3600), 'Kennung: erlaubt');
    Security::recordDbRateLimitAttempt($ip, 'email_change', 'uid:7');
    T::same(1, rlRows($pdo, 'email_change'), 'Kennung: Reservierung bestätigt, eine Zeile');
    Security::releasePendingRateLimitReservations();
    T::same([true, true, false], [Security::consumeDbIdentifierRateLimit('addr:x', 'email_change_addr', 2, 3600), Security::consumeDbIdentifierRateLimit('addr:x', 'email_change_addr', 2, 3600), Security::consumeDbIdentifierRateLimit('addr:x', 'email_change_addr', 2, 3600)], 'consumeDbIdentifierRateLimit(): Grenze 2');
    T::same(2, rlRows($pdo, 'email_change_addr'), 'abgelehnter Versuch ohne Zeile');
});

T::run('RACE-02: 30 parallele Anfragen ergeben genau das Limit (Registrierung, Suche, Passkey-Login, consume, Kennung)', static function () use ($db, $pdo): void {
    // checkDbRateLimit() zählt unter einer Sperre der Datenbank (GET_LOCK): genau das Limit. Ausnahme ist der heiße Pfad
    // (Security::RATE_LIMIT_UNLOCKED_ACTIONS: API, Suche, Anmeldung): nie mehr als das Limit; eine Ablehnung prüft dort einmal
    // unter der Sperre nach, damit gleichzeitige, gleich wieder zurückgenommene Reservierungen nicht alle Anfragen einer IP
    // ablehnen (ohne die Nachprüfung kamen hier 0 bis 3 von 30 durch). Jede erlaubte Anfrage hat
    // genau einen Eintrag, keine Reservierung bleibt liegen. „Nur Prüfung“ hält die Reservierung bis zum Ende der Anfrage;
    // jeder Prozess wartet dort, bis alle 30 geprüft haben.
    foreach ([
        'Registrierung (5 je 900 s)' => [true, ['action' => 'check-record', 'args' => ['action' => 'register', 'max' => 5, 'window' => 900, 'sleep' => 30]]],
        'Passkey-Login, alle schlagen fehl (5 je 900 s)' => [true, ['action' => 'check-record', 'args' => ['action' => 'passkey_login', 'max' => 5, 'window' => 900, 'sleep' => 30]]],
        'Passwort vergessen (5 je 900 s)' => [true, ['action' => 'check-record', 'args' => ['action' => 'forgot_password_request', 'max' => 5, 'window' => 900, 'sleep' => 30]]],
        'Suche (5 je 60 s, ohne Sperre)' => [false, ['action' => 'check-record', 'args' => ['action' => 'site_search', 'max' => 5, 'window' => 60, 'sleep' => 10]]],
        'Passkey-Login, alle erfolgreich (nur Prüfung, 5 je 900 s)' => [true, ['action' => 'check-only', 'args' => ['action' => 'passkey_login', 'max' => 5, 'window' => 900, 'hold_for' => 30]]],
    ] as $label => [$exact, $job]) {
        $pdo->exec('DELETE FROM cms_login_attempts');
        $allowed = count(array_filter(rlParallel($db, rlJobs(30, $job))));
        if ($exact) {
            T::same(5, $allowed, $label . ': genau 5 von 30 erlaubt (früher alle 30)');
        } else {
            T::check($allowed >= 3 && $allowed <= 5, $label . ': mindestens 3, höchstens 5 von 30 erlaubt (früher alle 30)', (string) $allowed);
        }
        T::info($label . ': ' . $allowed . ' von 30 erlaubt');
        T::same($job['action'] === 'check-only' ? 0 : $allowed, rlRows($pdo, (string) $job['args']['action']), $label . ': je erlaubter Anfrage genau ein Eintrag, keine verwaisten Reservierungen');
    }

    $pdo->exec('DELETE FROM cms_login_attempts');
    $jobs = [];
    for ($i = 0; $i < 30; $i++) {
        $jobs[] = ['action' => 'check-record', 'ip' => '2001:db8:77:1::' . dechex($i + 1), 'args' => ['action' => 'register', 'max' => 5, 'window' => 900, 'sleep' => 20]];
    }
    $allowed = count(array_filter(rlParallel($db, $jobs)));
    T::same(5, $allowed, 'IPv6: 30 Adressen aus einem /64 parallel, genau 5 erlaubt');
    T::same(['api', 'site_search', 'login'], defined(Security::class . '::RATE_LIMIT_UNLOCKED_ACTIONS') ? Security::RATE_LIMIT_UNLOCKED_ACTIONS : null, 'ohne Sperre nur API, Suche und Anmeldung');

    // Die consume…-Methoden und die Kennung zählen unter einer Sperre der Datenbank: genau das Limit.
    $pdo->exec('DELETE FROM cms_login_attempts');
    $results = rlParallel($db, rlJobs(30, ['action' => 'consume', 'args' => ['action' => 'newsletter_x', 'max' => 5, 'window' => 3600]]));
    T::same([5, 5], [count(array_filter($results)), rlRows($pdo, 'newsletter_x')], 'consumeDbRateLimit (5 je 3600 s): genau 5 von 30 erlaubt, genau 5 Einträge');

    $pdo->exec('DELETE FROM cms_login_attempts');
    $results = rlParallel($db, rlJobs(30, ['action' => 'identifier', 'args' => ['identifier' => 'uid:42', 'action' => 'email_change', 'max' => 5, 'window' => 3600, 'sleep' => 20]]));
    T::same(5, count(array_filter($results)), 'Kontogrenze (Kennung, 5 je Stunde): genau 5 von 30');
});

T::run('RACE-02: Kommentare (CommentService, 5 je 15 Minuten) parallel', static function () use ($db, $pdo): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $pdo->exec('DELETE FROM cms_comments');
    $pdo->exec("INSERT INTO cms_posts (id, title, slug, content, status, author_id, allow_comments, created_at, updated_at) VALUES (4242, 'Kommentare', 'kommentare', '', 'published', 1, 1, NOW(), NOW())");
    $jobs = [];
    for ($i = 0; $i < 30; $i++) {
        $jobs[] = ['action' => 'comment', 'args' => ['post' => 4242, 'email' => 'leser' . $i . '@example.test']];
    }
    $results = rlParallel($db, $jobs);
    T::same(5, count(array_filter($results)), 'genau 5 von 30 angenommen (früher bis zu 8 von 16)');
    T::same(5, (int) $pdo->query('SELECT COUNT(*) FROM cms_comments WHERE post_id = 4242')->fetchColumn(), 'genau 5 Kommentare gespeichert');

    $pdo->exec('DELETE FROM cms_login_attempts');
    $pdo->exec('DELETE FROM cms_comments');
    $jobs = [];
    for ($i = 0; $i < 30; $i++) {
        $jobs[] = ['action' => 'comment', 'ip' => '198.51.100.' . (100 + $i), 'args' => ['post' => 4242, 'email' => 'gleich@example.test']];
    }
    T::same(5, count(array_filter(rlParallel($db, $jobs))), 'dieselbe Adresse von 30 IPs: genau 5 angenommen');
});

T::run('RACE-03 / CORE-16: Newsletter-Anmeldung je IP und Bestätigungsmail je Empfänger parallel', static function () use ($db, $pdo): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $results = rlParallel($db, rlJobs(30, ['action' => 'newsletter-rate', 'args' => []]));
    T::same(\CMS\Services\Newsletter\NewsletterFrontendController::RATE_MAX, count(array_filter($results, static fn (mixed $limited): bool => $limited === false)), 'genau RATE_MAX (6) von 30 Anmeldungen derselben IP kommen durch');

    $pdo->exec("INSERT INTO cms_newsletter_subscribers (email, status, segment_slug, locale, source, optin_token, optin_sent_at) VALUES ('nl-victim@example.org', 'pending', 'general', 'de', 'public', '" . str_repeat('a', 48) . "', '" . date('Y-m-d H:i:s', time() - 660) . "')");
    $id = (int) $pdo->lastInsertId();
    // Jeder Prozess mit eigenem Zeitpunkt (0 … 29 s später): Gleiche Zeitstempel ergäben 0 geänderte Zeilen und verdeckten eine
    // fehlende 10-Minuten-Bedingung.
    $claims = static fn (int $n): array => array_map(static fn (int $i): array => ['action' => 'newsletter-claim', 'args' => ['id' => $id, 'offset' => $i]], range(0, $n - 1));
    $results = rlParallel($db, $claims(30));
    T::same(1, count(array_filter($results)), '30 parallele Anmeldungen derselben unbestätigten Adresse (letzte Mail vor 11 Minuten): genau eine Bestätigungsmail');
    $results = rlParallel($db, $claims(10));
    T::same(0, count(array_filter($results)), 'danach 10 Minuten keine weitere');
});

T::run('RACE-03: erneute Anmeldung nach Abmeldung innerhalb von 10 Minuten (NewsletterMailer mit Versand-Attrappe)', static function () use ($db, $pdo): void {
    $mails = new ArrayObject();
    $mailer = new class ($mails) extends \CMS\Services\MailService {
        public bool $fail = false;

        public function __construct(private ArrayObject $mails)
        {
        }

        public function sendDetailed(string $to, string $subject, string $htmlBody, array $headers = []): array
        {
            if ($this->fail) {
                return ['success' => false, 'error' => 'Testfehler'];
            }
            preg_match('~/newsletter/confirm/([a-f0-9]+)~', $htmlBody, $m);
            $this->mails[] = [$to, $m[1] ?? ''];

            return ['success' => true];
        }
    };
    $instance = new ReflectionProperty(\CMS\Services\MailService::class, 'instance');
    $instance->setValue(null, $mailer);
    $repo = \CMS\Services\Newsletter\NewsletterRepository::instance();
    $email = 'nl-resub@example.org';
    $dbRow = static fn (): array => (array) $pdo->query('SELECT status, optin_token, optin_sent_at FROM cms_newsletter_subscribers WHERE email = ' . $pdo->quote($email))->fetch(PDO::FETCH_ASSOC);
    $subscribe = static function () use ($repo, $email): array {
        $result = $repo->subscribe(['email' => $email, 'consent_text' => 'Ja'], true);

        return [$result, $repo->subscriber((int) ($result['id'] ?? 0)) ?? []];
    };

    [$result, $subscriber] = $subscribe();
    T::check(\CMS\Services\Newsletter\NewsletterMailer::sendConfirmation($subscriber), 'Anmeldung: Bestätigungsmail versendet');
    T::same(false, \CMS\Services\Newsletter\NewsletterMailer::sendConfirmation($subscriber), 'zweiter Versand ohne Admin-Recht in den 10 Minuten: keine Mail');
    T::same(1, count($mails), 'eine Mail');

    $repo->unsubscribeById((int) $result['id']);
    $stale = $subscriber;
    [$result, $subscriber] = $subscribe();
    T::check(!empty($result['send_confirmation']), 'erneute Anmeldung nach der Abmeldung (letzte Mail wenige Sekunden alt): Bestätigungsmail vorgesehen');
    T::same(null, $dbRow()['optin_sent_at'], 'erneute Anmeldung: Sperre der alten Mail aufgehoben');
    T::check(\CMS\Services\Newsletter\NewsletterMailer::sendConfirmation($subscriber), 'erneute Anmeldung: Mail versendet (früher: keine Mail, alter Link ungültig)');
    T::same(2, count($mails), 'zweite Mail');
    T::same($dbRow()['optin_token'], $mails[1][1], 'die zweite Mail trägt das gültige Token');
    T::check($mails[0][1] !== $mails[1][1], 'neues Token gegenüber der ersten Mail');

    // Veralteter Stand beim Aufrufer: Die Mail trägt trotzdem das Token aus der Datenbank.
    $repo->unsubscribeById((int) $result['id']);
    $subscribe();
    T::check(\CMS\Services\Newsletter\NewsletterMailer::sendConfirmation($stale), 'Versand mit veraltetem Abonnenten-Array');
    T::same($dbRow()['optin_token'], $mails[2][1] ?? null, 'veraltetes Array: Mail trägt das aktuelle Token');

    // Versandfehler (direkt und ohne Warteschlange): Beanspruchung zurückgenommen, die nächste Anmeldung darf senden.
    $queueInstance = new ReflectionProperty(\CMS\Services\MailQueueService::class, 'instance');
    $queueInstance->setValue(null, new class () extends \CMS\Services\MailQueueService {
        public function __construct()
        {
        }

        public function shouldQueue(array $headers = []): bool
        {
            return false;
        }
    });
    $repo->unsubscribeById((int) $result['id']);
    [, $subscriber] = $subscribe();
    $mailer->fail = true;
    T::same(false, \CMS\Services\Newsletter\NewsletterMailer::sendConfirmation($subscriber), 'Versandfehler: false');
    T::same(null, $dbRow()['optin_sent_at'], 'Versandfehler: optin_sent_at wieder auf dem vorigen Wert (leer)');
    $queueInstance->setValue(null, null);
    $mailer->fail = false;
    T::check(\CMS\Services\Newsletter\NewsletterMailer::sendConfirmation($subscriber), 'nach dem Fehler: nächster Versuch sendet');
    T::same(4, count($mails), 'insgesamt vier Mails');
    $instance->setValue(null, null);

    // 30 parallele Anmeldungen einer abgemeldeten Adresse, deren letzte Mail Sekunden alt ist: genau eine Mail mit dem gültigen Token.
    $repo->unsubscribeById((int) $result['id']);
    T::check($dbRow()['optin_sent_at'] !== null && $dbRow()['status'] === 'unsubscribed', 'abgemeldet, letzte Mail eben erst');
    // Tagesgrenze je Postfach (CONFIRMATION_MAILBOX_LIMIT): oben sind schon fünf Versuche gezählt, hier geht es um die Gleichzeitigkeit.
    T::same(false, \CMS\Security::checkDbIdentifierRateLimit($email, 'newsletter_confirm', \CMS\Services\Newsletter\NewsletterMailer::CONFIRMATION_MAILBOX_LIMIT, 86400), 'Tagesgrenze je Postfach erreicht');
    $pdo->exec("DELETE FROM cms_login_attempts WHERE action = 'newsletter_confirm'");
    $log = sys_get_temp_dir() . '/cms-rate-limits-nl-' . getmypid() . '.log';
    @unlink($log);
    $results = rlParallel($db, rlJobs(30, ['action' => 'newsletter-subscribe', 'args' => ['email' => $email, 'mailLog' => $log]]));
    $lines = array_values(array_filter(explode("\n", (string) @file_get_contents($log))));
    @unlink($log);
    T::same([1, 1], [count(array_filter($results)), count($lines)], '30 parallele erneute Anmeldungen: genau eine Mail');
    T::same($email . ' ' . $dbRow()['optin_token'], $lines[0] ?? null, 'die Mail trägt das Token aus der Datenbank');
    T::same('pending', $dbRow()['status'], 'Eintrag unbestätigt');
});

T::run('RACE-02: Passwort-Reset je Konto und je Token, erneuter Versand der Bestätigungsmail je Konto (30 IP-Adressen parallel)', static function () use ($db, $pdo): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $pdo->exec("INSERT INTO cms_users (username, email, password, display_name, role, status) VALUES ('rr1', 'reset-victim@example.org', 'x', 'rr1', 'member', 'active')");
    $log = sys_get_temp_dir() . '/cms-rate-limits-reset-' . getmypid() . '.log';
    @unlink($log);
    $ips = static fn (array $job): array => array_map(static fn (int $i): array => $job + ['ip' => '198.51.100.' . (100 + $i)], range(0, 29));
    rlParallel($db, $ips(['action' => 'forgot-request', 'args' => ['email' => 'reset-victim@example.org', 'mailLog' => $log]]));
    $mails = array_count_values(array_filter(explode("\n", (string) @file_get_contents($log))));
    @unlink($log);
    T::same(5, $mails['reset-victim@example.org'] ?? 0, 'Reset anfordern, 30 IPs, ein Konto: genau 5 Mails (vorher bis zu 17)');
    T::same(5, rlRows($pdo, 'forgot_password_request_account'), 'Grenze je Konto: genau 5 Einträge, keine verwaisten Reservierungen');

    $results = rlParallel($db, $ips(['action' => 'reset-token', 'args' => ['token' => str_repeat('c', 64)]]));
    $passed = count(array_filter($results, static fn (mixed $m): bool => !str_contains((string) $m, 'Zu viele')));
    T::same(5, $passed, 'Reset ausführen, 30 IPs, ein Token: genau 5 Versuche geprüft (vorher mehr)');
    T::same(5, rlRows($pdo, 'forgot_password_reset_token'), 'Grenze je Token: genau 5 Einträge');

    $pdo->exec("INSERT INTO cms_users (username, email, password, display_name, role, status) VALUES ('rr2', 'verify-victim@example.org', 'x', 'rr2', 'member', 'unverified')");
    $user = (int) $pdo->lastInsertId();
    rlParallel($db, $ips(['action' => 'verify-resend', 'args' => ['user' => $user, 'mailLog' => $log]]));
    $mails = array_count_values(array_filter(explode("\n", (string) @file_get_contents($log))));
    @unlink($log);
    T::same(3, $mails['verify-victim@example.org'] ?? 0, 'Bestätigungsmail erneut senden, 30 IPs, ein Konto: genau 3 Mails');
    T::same(3, rlRows($pdo, 'email_verify_resend'), 'Grenze je Konto: genau 3 Einträge');
});

T::run('RACE-02: Grenze je Konto/Token reserviert vor dem Zählen; ohne Datenbank Grenze in der Sitzung (CmsAuthPageService, EmailVerificationService)', static function () use ($pdo): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $_SESSION = [];
    $auth = \CMS\Services\CmsAuthPageService::getInstance();
    $check = new ReflectionMethod($auth, 'checkPasswordResetIdentifierRateLimit');
    T::check($check->invoke($auth, 'acc@example.org', 'forgot_password_request_account', 5, 900), 'erster Versuch erlaubt');
    T::same(1, rlRows($pdo, 'forgot_password_request_account'), 'die Prüfung reserviert sofort einen Eintrag (vorher nur SELECT COUNT, parallele Anfragen sahen einander nicht)');
    Security::releasePendingRateLimitReservations();
    T::same(0, rlRows($pdo, 'forgot_password_request_account'), 'ohne Zählung verfällt die Reservierung am Ende der Anfrage');
    T::same(false, $check->invoke($auth, '  ', 'forgot_password_request_account', 5, 900), 'leere Kennung: gesperrt');

    $pdo->exec('RENAME TABLE cms_login_attempts TO cms_login_attempts_off');
    try {
        $results = [];
        for ($i = 0; $i < 6; $i++) {
            $results[] = $check->invoke($auth, 'acc2@example.org', 'forgot_password_reset_token', 5, 900);
        }
        T::same([true, true, true, true, true, false], $results, 'Datenbank nicht nutzbar: Grenze in der Sitzung (5 erlaubt, der sechste gesperrt)');
        T::same(true, Security::checkDbIdentifierRateLimit('acc3@example.org', 'x_action', 1, 900) && Security::checkDbIdentifierRateLimit('acc3@example.org', 'x_action', 1, 900), 'ohne Ersatzgrenze des Aufrufers bleibt es beim Erlauben (wie countDbIdentifierAttempts())');
    } finally {
        $pdo->exec('RENAME TABLE cms_login_attempts_off TO cms_login_attempts');
        Security::releasePendingRateLimitReservations();
        $_SESSION = [];
    }

    $verify = (string) file_get_contents(ABSPATH . 'core/Services/EmailVerificationService.php');
    T::check(str_contains($verify, "Security::checkDbIdentifierRateLimit(\$identifier, 'email_verify_resend', self::RESEND_LIMIT, self::RESEND_WINDOW, \$sessionLimit)") && !str_contains($verify, 'function checkIdentifierRateLimit('), 'EmailVerificationService::resend(): atomare Grenze je Konto mit Sitzungs-Ersatz (Wirkung parallel: nächster Abschnitt)');
});

T::run('Testhygiene: rlParallel() räumt sein Arbeitsverzeichnis auch bei einem fehlerhaften Worker auf', static function () use ($db): void {
    $before = glob(sys_get_temp_dir() . '/cms-rate-limits-' . getmypid() . '-*') ?: [];
    $error = null;
    try {
        rlParallel($db, [['action' => 'gibt-es-nicht', 'args' => []], ['action' => 'consume', 'args' => ['action' => 'hygiene', 'max' => 5, 'window' => 60]]]);
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
    T::check($error !== null && str_contains($error, 'ohne Ergebnis'), 'fehlerhafter Worker wird gemeldet');
    T::same($before, glob(sys_get_temp_dir() . '/cms-rate-limits-' . getmypid() . '-*') ?: [], 'kein Arbeitsverzeichnis bleibt liegen');
});

T::run('RACE-04: E-Mail-Änderung von drei Konten an dieselbe fremde Adresse, je 7 Anfragen parallel', static function () use ($db, $pdo): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $users = [];
    foreach (['ec1', 'ec2', 'ec3'] as $name) {
        $pdo->exec("INSERT INTO cms_users (username, email, password, display_name, role, status) VALUES ('{$name}', '{$name}@example.test', 'x', '{$name}', 'member', 'active')");
        $users[] = (int) $pdo->lastInsertId();
    }
    $log = sys_get_temp_dir() . '/cms-rate-limits-mail-' . getmypid() . '.log';
    @unlink($log);
    $jobs = [];
    foreach ($users as $user) {
        for ($i = 0; $i < 7; $i++) {
            $jobs[] = ['action' => 'email-change', 'ip' => '198.51.100.' . (10 + $user % 50), 'args' => ['user' => $user, 'email' => 'ec-victim@example.org', 'mailLog' => $log]];
        }
    }
    rlParallel($db, $jobs);
    $mails = array_count_values(array_filter(explode("\n", (string) @file_get_contents($log))));
    @unlink($log);
    T::same(\CMS\Services\EmailChangeService::ADDRESS_LIMIT, $mails['ec-victim@example.org'] ?? 0, 'genau 3 Bestätigungsmails an die fremde Adresse (früher 15: 5 je Konto)');
    T::same(3, rlRows($pdo, \CMS\Services\EmailChangeService::ADDRESS_ACTION), 'Grenze je Adresse: 3 Einträge');
    T::check(($mails['ec1@example.test'] ?? 0) <= 5 && ($mails['ec2@example.test'] ?? 0) <= 5, 'Kontogrenze (5 je Stunde) bleibt bestehen');

    // Der zuletzt versendete Link bleibt gültig: Konto A bekommt den Link, B und C schöpfen die Grenze der Adresse aus, A fragt erneut.
    $more = [];
    foreach (['ec4', 'ec5', 'ec6'] as $name) {
        $pdo->exec("INSERT INTO cms_users (username, email, password, display_name, role, status) VALUES ('{$name}', '{$name}@example.test', 'x', '{$name}', 'member', 'active')");
        $more[] = (int) $pdo->lastInsertId();
    }
    $request = static fn (int $user): array => (array) rlParallel($db, [['action' => 'email-change', 'args' => ['user' => $user, 'email' => 'ec-other@example.org', 'mailLog' => $log]]])[0];
    $pending = static fn (int $user): array => $pdo->query("SELECT meta_key, meta_value FROM cms_user_meta WHERE user_id = {$user} AND meta_key LIKE 'pending_email%' ORDER BY meta_key")->fetchAll(PDO::FETCH_KEY_PAIR);
    $first = $request($more[0]);
    $before = $pending($more[0]);
    $request($more[1]);
    $request($more[2]);
    $again = $request($more[0]);
    $mails = array_count_values(array_filter(explode("\n", (string) @file_get_contents($log))));
    @unlink($log);
    T::check(($first['pending'] ?? false) === true && ($before['pending_email'] ?? '') === 'ec-other@example.org', 'erster Antrag: Link versendet, Adresse ausstehend');
    T::same(3, $mails['ec-other@example.org'] ?? 0, 'drei Links an die Adresse, kein vierter');
    T::check(($again['success'] ?? false) === true && str_contains((string) ($again['message'] ?? ''), 'bereits ein Bestätigungslink versendet'), 'über der Grenze: Antrag angenommen, Meldung „Link bereits versendet“');
    T::same($before, $pending($more[0]), 'ausstehende Adresse und Token unverändert: der zuletzt versendete Link gilt weiter');
});

T::run('RACE-05: Rechenaufgabe als Alternative höchstens dreimal je IP und Stunde (Standard-Schranke, parallel)', static function () use ($db, $pdo): void {
    $pdo->exec('DELETE FROM cms_login_attempts');
    $results = rlParallel($db, rlJobs(30, ['action' => 'captcha-gate', 'args' => []]));
    T::same(\CMS\Services\Security\Captcha\MathChallenge::ALTERNATIVE_LIMIT, count(array_filter($results)), 'genau 3 von 30 Lösungen derselben IP angenommen');
    $results = rlParallel($db, [['action' => 'captcha-gate', 'ip' => '198.51.100.250', 'args' => []]]);
    T::same([true], $results, 'andere IP: angenommen');
});

T::finish();
