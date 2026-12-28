<?php
/**
 * Laufzeitprüfung 4.3.0 (W5.2) gegen eine echte MySQL/MariaDB: Update einer 4.2.0-Installation (Schema v27) auf den Code-Stand
 * des Repositorys und Betrieb über die Konsole, so wie ein Betreiber es nach DOC/INSTALLATION.md macht.
 *
 *  1. 4.2.0 aus dem Git-Tag V4.2.0 (oder CMS_TEST_V420_SOURCE = Verzeichnis mit dem CMS-Ordner von 4.2.0) mit dessen eigenem
 *     Installer einrichten, Daten wie aus dem Betrieb anlegen (Benutzer, Seite, `security_alerts.last_sent`, Alarm-Empfänger).
 *  2. Dateien gegen den aktuellen Stand tauschen (config/, cache/, uploads/, backups/ bleiben), dann nur `php cli.php`:
 *     `schema:status`, `schema:update --backup` (v27 → v28, zweiter Lauf ändert nichts), `status`, `check`, `cron:run`,
 *     `backup:create`/`list`/`verify`, `user:create --password-stdin`, `maintenance:on`/`off`, `alerts:test`/`list`/`ack`,
 *     `queue:run`, `webhooks:deliver`; jeder Aufruf ein eigener Prozess mit vollem Bootstrap.
 *  3. Alarme gehen an einen echten SMTP-Testserver (`smtp-sink.php`, ohne TLS) und an einen Webhook-Empfänger
 *     (`receiver.php`, prüft die HMAC-Signatur); die Website antwortet über den eingebauten PHP-Server (Wartungsmodus, Login).
 *
 * Optional: läuft nur mit CMS_TEST_DB_HOST und CMS_TEST_DB_USER (Recht CREATE/DROP DATABASE), sonst Hinweis (Exit 0).
 * Ohne Git-Tag V4.2.0 und ohne CMS_TEST_V420_SOURCE ebenfalls Hinweis. In CI läuft die Suite im Job „Test-Suiten mit …“
 * auf MariaDB 10.11 und MySQL 8.0.
 *
 *   CMS_TEST_DB_HOST=127.0.0.1 CMS_TEST_DB_USER=… CMS_TEST_DB_PASS=… php TESTS/release-4.3.0/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/TestDatabasePrefix.php';

T::$verbose = in_array('-v', $argv ?? [], true);

const REL_ADMIN_PASSWORD = 'Admin-Release-2026!x';
const REL_EDITOR_PASSWORD = 'Redaktion-Konsole-2026!y';
const REL_ALERT_RECIPIENT = 'leitstand@example.test';

$repo = dirname(__DIR__, 2);
$skip = null;
if ((string) getenv('CMS_TEST_DB_HOST') === '' || (string) getenv('CMS_TEST_DB_USER') === '' || !extension_loaded('pdo_mysql') || !extension_loaded('curl') || !function_exists('proc_open')) {
    $skip = 'übersprungen: CMS_TEST_DB_HOST/CMS_TEST_DB_USER nicht gesetzt (oder pdo_mysql/curl/proc_open fehlt)';
}

$minPhp = preg_match("/MIN_PHP = '([0-9.]+)'/", (string) file_get_contents($repo . '/CMS/core/Version.php'), $m) === 1 ? $m[1] : '8.4.1';
if ($skip === null && version_compare(PHP_VERSION, $minPhp, '<')) {
    // Die Vorprüfung der Konsole sperrt schreibende Befehle unter der Mindestversion (Exit 3); geprüft wird der Betrieb.
    $skip = 'übersprungen: PHP ' . PHP_VERSION . ' liegt unter der Mindestversion ' . $minPhp . ' des Releases';
}

$work = sys_get_temp_dir() . '/cms-release-430-' . getmypid();
$oldSource = '';
if ($skip === null) {
    $given = rtrim((string) getenv('CMS_TEST_V420_SOURCE'), '/');
    if ($given !== '') {
        $oldSource = is_dir($given . '/CMS') ? $given . '/CMS' : $given;
    } elseif (trim((string) shell_exec('git -C ' . escapeshellarg($repo) . ' rev-parse -q --verify V4.2.0 2>/dev/null')) !== '') {
        @mkdir($work . '/v420', 0755, true);
        shell_exec('git -C ' . escapeshellarg($repo) . ' archive V4.2.0 CMS | tar -x -C ' . escapeshellarg($work . '/v420'));
        $oldSource = $work . '/v420/CMS';
    }
    if ($oldSource === '' || !is_file($oldSource . '/core/Version.php')) {
        $skip = 'übersprungen: Ausgangsstand 4.2.0 fehlt (Git-Tag V4.2.0 oder CMS_TEST_V420_SOURCE)';
    } elseif (!str_contains((string) file_get_contents($oldSource . '/core/Version.php'), "CURRENT = '4.2.0'")) {
        $skip = 'übersprungen: ' . $oldSource . ' ist nicht 4.2.0';
    }
}
if ($skip !== null) {
    echo '  ' . $skip . PHP_EOL;
    T::info($skip);
    relRemoveTree($work);
    T::finish();
}

$site = $work . '/site';
$dbName = TestDatabasePrefix::resolve('rel430_') . getmypid();
$processes = [];
register_shutdown_function(static function () use (&$processes, $dbName, $work): void {
    foreach ($processes as $process) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    try {
        relAdminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
    } catch (\Throwable) {
    }
    relRemoveTree($work);
});

$target = preg_match("/public const SCHEMA_VERSION = '(v\d+)';/", (string) file_get_contents($repo . '/CMS/core/SchemaManager.php'), $m) === 1 ? $m[1] : 'v?';
$currentVersion = preg_match("/public const CURRENT = '([^']+)';/", (string) file_get_contents($repo . '/CMS/core/Version.php'), $m) === 1 ? $m[1] : '?';

// ── 1. Installation 4.2.0 ──────────────────────────────────────────────────────────────────────────────────────

relLinkCode($site, $oldSource, true);
relAdminPdo()->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
relAdminPdo()->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$install = relProcess([PHP_BINARY, __DIR__ . '/site.php', 'install', $site, $dbName], ['CMS_RELEASE_TEST_ADMIN_PASS' => REL_ADMIN_PASSWORD]);
$pdo = relSitePdo($dbName);
$seed = [];

T::run('4.2.0 mit dem eigenen Installer eingerichtet, Daten aus dem Betrieb', static function () use ($install, $pdo, $site, &$seed, &$processes): void {
    T::info('Datenbank: ' . $pdo->query('SELECT VERSION()')->fetchColumn() . ', PHP ' . PHP_VERSION);
    T::same(0, $install['code'], 'Installer 4.2.0 läuft durch', $install['out'] . $install['err']);
    T::same('v27', relOption($pdo, 'db_schema_version'), 'Schema der Ausgangsinstallation: v27');
    T::check(is_file($site . '/config/app.php'), 'config/app.php vom Installer 4.2.0 geschrieben');

    // Daten wie aus dem Betrieb: Redaktionskonto, Seite, letzter Sicherheitsalarm (4.2-Format) und Alarm-Empfänger der Monitoring-Seite.
    $pdo->prepare("INSERT INTO cms_users (username, email, password, display_name, role, status, created_at) VALUES ('bestand', 'bestand@example.test', ?, 'Bestand', 'member', 'active', NOW())")
        ->execute([password_hash('Bestand-Konto-2026!z', PASSWORD_BCRYPT)]);
    $pdo->exec("INSERT INTO cms_pages (title, slug, content, status, author_id, created_at, updated_at) VALUES ('Impressum aus 4.2', 'impressum-42', '<p>Inhalt aus 4.2</p>', 'published', 1, NOW(), NOW())");
    $pdo->prepare("INSERT INTO cms_settings (option_name, option_value, autoload) VALUES ('security_alerts.last_sent', ?, 0)")
        ->execute(['json:' . json_encode(['bruteforce' => ['sent_at' => date('Y-m-d H:i:s', time() - 600)]])]);
    $setting = $pdo->prepare('INSERT INTO cms_settings (option_name, option_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)');
    $setting->execute(['monitor_alert_email', REL_ALERT_RECIPIENT]);
    $setting->execute(['monitor_email_notifications_enabled', '1']);
    $seed = [
        'users' => (int) $pdo->query('SELECT COUNT(*) FROM cms_users')->fetchColumn(),
        'pages' => (int) $pdo->query('SELECT COUNT(*) FROM cms_pages')->fetchColumn(),
    ];

    [$processes[], $base] = relServer($site);
    $home = relHttp($base, '/', relJar());
    T::same(200, $home['status'], 'Startseite der 4.2.0-Installation antwortet');
    T::same(200, relHttp($base, '/impressum-42', relJar())['status'], 'Seite aus dem Betrieb erreichbar');
    relStop(array_pop($processes));
});

// ── 2. Dateien tauschen, Datenbank-Update über die Konsole ────────────────────────────────────────────────────

relLinkCode($site, $repo . '/CMS', false);
$cli = static fn (array $args, string $stdin = ''): array => relCli($site, $args, $stdin);

T::run('Neuer Code: der erste Konsolen-Aufruf hebt das Schema an, schema:status nennt den offenen Versionsstand', static function () use ($cli, $pdo, $site, $target, $currentVersion): void {
    $version = $cli(['--version']);
    T::same([0, '365CMS ' . $currentVersion . ' (Schema ' . $target . ')'], [$version['code'], trim($version['out'])], 'php cli.php --version', $version['err']);
    T::same('v27', relOption($pdo, 'db_schema_version'), '--version lädt das CMS nicht: Schema noch v27');

    // Wie bei jedem Request nach dem Dateitausch: Database → SchemaManager::createTables() legt fehlende Tabellen an und führt
    // die Migrationen aus (Flag-Datei je Schema-Stand). Offen bleibt der Versionsstand, den erst schema:update setzt.
    $status = $cli(['schema:status', '--json']);
    T::same(0, $status['code'], 'schema:status: Exit 0', $status['out'] . $status['err']);
    $json = relJson($status);
    T::same($target, $json['data']['schema']['installed_schema_version'] ?? null, 'Schema nach dem ersten Laden: ' . $target);
    T::same('4.2.0', $json['data']['schema']['installed_version'] ?? null, 'Versionsstand noch 4.2.0');
    T::same('Datenbank-Update ausstehend (Version 4.2.0 → ' . $currentVersion . ', Schema ' . $target . ').', $json['message'] ?? null, 'Meldung nennt den offenen Versionsstand (nicht „' . $target . ' → ' . $target . '“)');
    T::same(['Datenbank-Update ausstehend: schema:update ausführen.'], $json['warnings'] ?? null, 'Warnung: schema:update ausführen');
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'cms_alert_state'")->fetchColumn(), 'alert_state angelegt');
    $state = $pdo->query("SELECT source, last_sent_at, resolved_at FROM cms_alert_state WHERE alert_key = 'security.bruteforce'")->fetch(\PDO::FETCH_ASSOC);
    T::check(is_array($state) && $state['source'] === 'security' && $state['last_sent_at'] !== null && $state['resolved_at'] !== null, 'security_alerts.last_sent übernommen (Entprellung läuft weiter, kein offener Alarm)', json_encode($state));
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_role_permissions WHERE role = 'admin' AND capability = 'manage_alerts' AND granted = 1")->fetchColumn(), 'Recht manage_alerts für admin');
});

T::run('schema:update --backup: Sicherung, Versionsstand gesetzt; zweiter Lauf ändert nichts', static function () use ($cli, $pdo, $site, $target, $currentVersion): void {
    $run = $cli(['schema:update', '--backup', '--yes', '--json']);
    T::same(0, $run['code'], 'schema:update --backup: Exit 0', $run['out'] . $run['err']);
    $json = relJson($run);
    T::same('ok', $json['status'] ?? null, 'Status ok');
    $backup = (string) ($json['data']['backup'] ?? '');
    T::check($backup !== '' && glob($site . '/backups/' . $backup . '*') !== [], 'Datenbanksicherung vorher angelegt: ' . $backup);
    T::same('4.2.0', $json['data']['before']['installed_version'] ?? null, 'vorher: Versionsstand 4.2.0');
    T::same($currentVersion, relOption($pdo, 'installed_cms_version'), 'danach: Versionsstand ' . $currentVersion);
    T::same($target, relOption($pdo, 'db_schema_version'), 'Schema ' . $target);

    $before = relTableSnapshot($pdo);
    $again = $cli(['schema:update', '--yes', '--json']);
    T::same(0, $again['code'], 'zweiter Lauf: Exit 0', $again['out'] . $again['err']);
    T::same($before, relTableSnapshot($pdo), 'zweiter Lauf ändert keine Tabelle und keinen Index');
    $status = relJson($cli(['schema:status', '--json']));
    T::same('Schema ' . $target . ' ist aktuell.', $status['message'] ?? null, 'schema:status danach: aktuell');
    T::same([], $status['warnings'] ?? null, 'keine Warnungen');

    $audit = $pdo->query("SELECT action FROM cms_audit_log WHERE action = 'cli.schema:update' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
    T::same(2, count($audit), 'beide Läufe im Audit-Log (cli.schema:update)');
});

T::run('Daten aus 4.2.0 erhalten', static function () use ($pdo, &$seed): void {
    T::same($seed['users'], (int) $pdo->query('SELECT COUNT(*) FROM cms_users')->fetchColumn(), 'Benutzer unverändert');
    T::same($seed['pages'], (int) $pdo->query('SELECT COUNT(*) FROM cms_pages')->fetchColumn(), 'Seiten unverändert');
    T::same('<p>Inhalt aus 4.2</p>', (string) $pdo->query("SELECT content FROM cms_pages WHERE slug = 'impressum-42'")->fetchColumn(), 'Inhalt der Seite unverändert');
    T::same(REL_ALERT_RECIPIENT, relOption($pdo, 'monitor_alert_email'), 'Alarm-Empfänger unverändert');
});

// ── 3. Konsole Ende-zu-Ende ───────────────────────────────────────────────────────────────────────────────────

T::run('status, check, cron:run, cron:status', static function () use ($cli, $target): void {
    $status = $cli(['status', '--json']);
    $json = relJson($status);
    T::check(in_array($status['code'], [0, 1], true) && ($json['command'] ?? null) === 'status', 'status: JSON-Rahmen, Exit ' . $status['code'], $status['out'] . $status['err']);
    T::info('status: ' . ($json['message'] ?? '') . ' | Warnungen: ' . implode(' / ', (array) ($json['warnings'] ?? [])));

    $cron = $cli(['cron:run', '--json']);
    T::same(0, $cron['code'], 'cron:run: Exit 0', $cron['out'] . $cron['err']);
    $cronStatus = relJson($cli(['cron:status', '--json']));
    T::same('ok', $cronStatus['status'] ?? null, 'cron:status nach dem Lauf: ok', json_encode($cronStatus));

    $check = $cli(['check', '--json']);
    $checkJson = relJson($check);
    T::check(in_array($check['code'], [0, 1], true) && ($checkJson['status'] ?? '') !== 'error', 'check: kein Fehler (Exit ' . $check['code'] . ')', $check['out'] . $check['err']);
    T::info('check: ' . ($checkJson['message'] ?? '') . ' | Warnungen: ' . implode(' / ', (array) ($checkJson['warnings'] ?? [])));
});

T::run('backup:create, backup:list, backup:verify', static function () use ($cli, $site): void {
    $create = $cli(['backup:create', '--type=database', '--json']);
    T::same(0, $create['code'], 'backup:create --type=database: Exit 0', $create['out'] . $create['err']);
    $name = (string) (relJson($create)['data']['name'] ?? '');
    T::check($name !== '', 'Name der Sicherung: ' . $name);
    $list = relJson($cli(['backup:list', '--json']));
    $names = array_column((array) ($list['data']['backups'] ?? []), 'name');
    T::check(in_array($name, $names, true), 'backup:list enthält die neue Sicherung', json_encode($names));
    T::check(count($names) >= 2, 'und die Sicherung vor dem Datenbank-Update');
    $verify = $cli(['backup:verify', $name, '--json']);
    T::same(0, $verify['code'], 'backup:verify: Exit 0', $verify['out'] . $verify['err']);
});

T::run('user:create --password-stdin, Anmeldung im Web', static function () use ($cli, $pdo, $site, &$processes): void {
    $create = $cli(['user:create', '--username=redaktion', '--email=redaktion@example.test', '--role=editor', '--password-stdin', '--json'], REL_EDITOR_PASSWORD . "\n");
    T::same(0, $create['code'], 'user:create: Exit 0', $create['out'] . $create['err']);
    T::check(!str_contains($create['out'] . $create['err'], REL_EDITOR_PASSWORD), 'Passwort erscheint nicht in der Ausgabe');
    $row = $pdo->query("SELECT role, status, password FROM cms_users WHERE username = 'redaktion'")->fetch(\PDO::FETCH_ASSOC);
    T::check(is_array($row) && $row['role'] === 'editor' && password_verify(REL_EDITOR_PASSWORD, (string) $row['password']), 'Konto mit Rolle editor und gehashtem Passwort');
    $again = $cli(['user:create', '--username=redaktion', '--email=redaktion2@example.test', '--password-stdin', '--json'], REL_EDITOR_PASSWORD . "\n");
    T::check($again['code'] !== 0, 'doppelter Benutzername abgewiesen (Exit ' . $again['code'] . ')');

    [$processes[], $base] = relServer($site);
    $jar = relJar();
    $login = relLogin($base, $jar, 'redaktion', REL_EDITOR_PASSWORD);
    T::same('/member/dashboard', parse_url($login['location'], PHP_URL_PATH), 'Anmeldung mit dem Konsolen-Konto: Weiterleitung direkt auf die Startseite des Mitgliederbereichs (Audit 4.3.6 REFS-19) (' . $login['location'] . ')');
    T::same(200, relHttp($base, '/member/dashboard', $jar)['status'], 'Sitzung des Konsolen-Kontos gültig (/member/dashboard)');
    $admin = relLogin($base, relJar(), 'admin', REL_ADMIN_PASSWORD);
    T::same('/admin', parse_url($admin['location'], PHP_URL_PATH), 'Admin aus 4.2.0 meldet sich weiter an');
    relStop(array_pop($processes));
});

T::run('maintenance:on / maintenance:off', static function () use ($cli, $site, &$processes): void {
    [$processes[], $base] = relServer($site);
    $on = $cli(['maintenance:on', '--message=Wartung nach dem Update auf 4.3.0', '--json']);
    T::same(0, $on['code'], 'maintenance:on: Exit 0', $on['out'] . $on['err']);
    $page = relHttp($base, '/', relJar());
    T::same(503, $page['status'], 'Website im Wartungsmodus: 503');
    T::check(str_contains($page['body'], 'Wartung nach dem Update auf 4.3.0'), 'Wartungstext erscheint');
    $off = $cli(['maintenance:off', '--json']);
    T::same(0, $off['code'], 'maintenance:off: Exit 0', $off['out'] . $off['err']);
    T::same(200, relHttp($base, '/', relJar())['status'], 'danach wieder 200');
    relStop(array_pop($processes));
});

// ── 4. Alarme: echter SMTP-Testserver und Webhook-Empfänger ──────────────────────────────────────────────────

$mailDir = $work . '/mail';
mkdir($mailDir, 0755, true);
$sink = proc_open([PHP_BINARY, __DIR__ . '/smtp-sink.php', $mailDir], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $work . '/smtp-sink.log', 'a']], $sinkPipes);
$processes[] = $sink;
$smtpPort = (int) trim((string) fgets($sinkPipes[1]));
relConfigureSmtp($site, $smtpPort);

T::run('alerts:test über den Mail-Kanal: kritisch direkt an den SMTP-Server, danach die Entwarnung', static function () use ($cli, $mailDir, $pdo): void {
    $test = $cli(['alerts:test', '--severity=critical', '--channel=mail', '--json']);
    T::same(0, $test['code'], 'alerts:test --severity=critical --channel=mail: Exit 0', $test['out'] . $test['err']);
    T::same(['mail'], relJson($test)['data']['channels'] ?? null, 'zugestellt über: mail');
    $mails = relMails($mailDir);
    T::same(2, count($mails), 'zwei Mails beim SMTP-Server: Alarm und Entwarnung (der Testalarm wird sofort entwarnt)', relSubjects($mails));
    T::same([[REL_ALERT_RECIPIENT], [REL_ALERT_RECIPIENT]], array_map(static fn (array $mail): array => $mail['envelope']['to'], $mails), 'Empfänger aus monitor_alert_email (Einstellung aus 4.2)');
    T::same('cms@example.test', $mails[0]['envelope']['from'] ?? null, 'Absender aus SMTP_FROM_EMAIL');
    T::check(str_starts_with(relSubject($mails[0] ?? null), '[365CMS][Kritisch] '), 'Betreff der Alarm-Mail: ' . relSubject($mails[0] ?? null));
    T::check(str_starts_with(relSubject($mails[1] ?? null), '[365CMS][Entwarnung] '), 'Betreff der Entwarnung: ' . relSubject($mails[1] ?? null));
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_mail_queue WHERE status = 'pending'")->fetchColumn(), 'kritisch: nicht über die Warteschlange');
});

T::run('alerts:test Warnung über die Mail-Warteschlange, queue:run stellt zu', static function () use ($cli, $mailDir, $pdo): void {
    $test = $cli(['alerts:test', '--severity=warning', '--channel=mail', '--json']);
    T::same(0, $test['code'], 'alerts:test --severity=warning --channel=mail: Exit 0', $test['out'] . $test['err']);
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_mail_queue WHERE status = 'pending'")->fetchColumn(), 'Warnung liegt in der Mail-Warteschlange');
    $mails = relMails($mailDir);
    T::same(2, count($mails), 'noch keine weitere Mail (Warnung wartet; Entwarnungen nur ab Schwere error)', relSubjects($mails));
    $run = $cli(['queue:run', '--json']);
    T::same(0, $run['code'], 'queue:run: Exit 0', $run['out'] . $run['err']);
    $mails = relMails($mailDir);
    T::same(3, count($mails), 'Warnung nach queue:run angekommen', relSubjects($mails));
    T::check(str_starts_with(relSubject($mails[2] ?? null), '[365CMS][Warnung] '), 'Betreff: ' . relSubject($mails[2] ?? null));
    T::same(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_mail_queue WHERE status = 'pending'")->fetchColumn(), 'Warteschlange leer');
});

$staleMail = static function (PDO $pdo): void {
    $pdo->exec("INSERT INTO cms_mail_queue (recipient, subject, body, headers, content_type, source, status, available_at, created_at)
        VALUES ('kunde@example.test', 'Bestellbestätigung', '<p>Danke</p>', '{}', 'html', 'system', 'pending', NOW() - INTERVAL 2 HOUR, NOW() - INTERVAL 2 HOUR)");
};

T::run('alerts:check in der Schonfrist nach dem Update: hängende Warteschlange nur als Admin-Hinweis; alerts:list, alerts:ack', static function () use ($cli, $mailDir, $pdo, $staleMail): void {
    $staleMail($pdo);
    $before = count(relMails($mailDir));
    $check = $cli(['alerts:check', '--json']);
    T::same(0, $check['code'], 'alerts:check: Exit 0', $check['out'] . $check['err']);
    T::same(['mail.queue_stale'], relJson($check)['data']['raised'] ?? null, 'gemeldet: mail.queue_stale', $check['out']);
    T::same($before, count(relMails($mailDir)), 'in den ersten 24 Stunden nach dem Update keine Mail (Schonfrist)');
    T::same('admin_notice', (string) $pdo->query("SELECT last_channels FROM cms_alert_state WHERE alert_key = 'mail.queue_stale'")->fetchColumn(), 'nur Admin-Hinweis');

    $list = $cli(['alerts:list', '--open', '--json']);
    T::same(0, $list['code'], 'alerts:list --open: Exit 0', $list['out'] . $list['err']);
    $alerts = (array) (relJson($list)['data']['alerts'] ?? []);
    T::same(['mail.queue_stale'], array_column($alerts, 'alert'), 'offener Alarm in der Liste', $list['out']);
    T::same('error', $alerts[0]['severity'] ?? null, 'Schwere error');

    $ack = $cli(['alerts:ack', 'mail.queue_stale', '--json']);
    T::same(0, $ack['code'], 'alerts:ack mail.queue_stale: Exit 0', $ack['out'] . $ack['err']);
    T::check($pdo->query("SELECT acknowledged_at FROM cms_alert_state WHERE alert_key = 'mail.queue_stale'")->fetchColumn() !== null, 'bestätigt in alert_state');
    $audit = $pdo->query("SELECT action FROM cms_audit_log WHERE action IN ('cli.alerts:test', 'cli.alerts:ack', 'cli.alerts:check') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    T::same(['cli.alerts:test', 'cli.alerts:test', 'cli.alerts:ack'], array_values(array_diff($audit, ['cli.alerts:check'])), 'Testalarme und Bestätigung im Audit-Log (Quelle cli)', json_encode($audit));

    $run = $cli(['queue:run', '--json']);
    T::same(0, $run['code'], 'queue:run stellt die hängende Mail zu', $run['out'] . $run['err']);
    T::same(['kunde@example.test'], relMails($mailDir)[$before]['envelope']['to'] ?? null, 'Bestellbestätigung beim SMTP-Server');
    $cli(['alerts:check', '--json']);
    T::check($pdo->query("SELECT resolved_at FROM cms_alert_state WHERE alert_key = 'mail.queue_stale'")->fetchColumn() !== null, 'alerts:check entwarnt, sobald die Warteschlange läuft');
    T::same([], (array) (relJson($cli(['alerts:list', '--open', '--json']))['data']['alerts'] ?? ['?']), 'keine offenen Alarme mehr');
});

T::run('alerts:check nach der Schonfrist: hängende Warteschlange als Mail an den SMTP-Server (direkt, nie über die Warteschlange)', static function () use ($cli, $mailDir, $pdo, $staleMail): void {
    // Upgrade-Zeitpunkt (Marker capabilities_v28, UTC) um 25 Stunden zurückdatieren: Die Schonfrist ist vorbei.
    $pdo->prepare("UPDATE cms_settings SET option_value = ? WHERE option_name = 'capabilities_v28'")->execute([gmdate('Y-m-d H:i:s', time() - 25 * 3600)]);
    $staleMail($pdo);
    $before = count(relMails($mailDir));
    $check = $cli(['alerts:check', '--json']);
    T::same(0, $check['code'], 'alerts:check: Exit 0', $check['out'] . $check['err']);
    $mails = array_slice(relMails($mailDir), $before);
    T::same(1, count($mails), 'eine Alarm-Mail beim SMTP-Server', relSubjects($mails));
    T::same([REL_ALERT_RECIPIENT], $mails[0]['envelope']['to'] ?? null, 'an den Alarm-Empfänger');
    T::check(str_starts_with(relSubject($mails[0] ?? null), '[365CMS][Fehler] Mail-Warteschlange hängt'), 'Betreff: ' . relSubject($mails[0] ?? null));
    T::same(1, (int) $pdo->query("SELECT COUNT(*) FROM cms_mail_queue WHERE status = 'pending'")->fetchColumn(), 'Alarm nicht in die hängende Warteschlange gestellt');
    $pdo->exec("DELETE FROM cms_mail_queue WHERE status = 'pending'");
    $cli(['alerts:check', '--json']);
});

T::run('Webhook alert.raised: Warteschlange, Zustellung, Signatur beim Empfänger', static function () use ($cli, $site, $work, $pdo, &$processes): void {
    $endpoint = relProcess([PHP_BINARY, __DIR__ . '/site.php', 'webhook-endpoint', $site]);
    $created = json_decode(trim((string) strrchr("\n" . trim($endpoint['out']), "\n")), true);
    T::check(is_array($created) && !empty($created['success']), 'Empfänger für alert.raised angelegt', $endpoint['out'] . $endpoint['err']);
    T::check(!str_contains((string) $pdo->query('SELECT secret_encrypted FROM cms_webhook_endpoints')->fetchColumn(), (string) ($created['secret'] ?? 'x')), 'Geheimnis verschlüsselt gespeichert');

    $test = $cli(['alerts:test', '--severity=error', '--channel=webhook', '--json']);
    T::same(0, $test['code'], 'alerts:test --severity=error --channel=webhook: Exit 0', $test['out'] . $test['err']);
    T::same(['webhook'], relJson($test)['data']['channels'] ?? null, 'zugestellt über: webhook (in die Warteschlange)');
    T::same(['alert.raised'], $pdo->query("SELECT event FROM cms_webhook_deliveries WHERE status = 'pending'")->fetchAll(\PDO::FETCH_COLUMN), 'Zustellung alert.raised in der Warteschlange');

    $log = $work . '/webhook.log';
    $port = relFreePort();
    $receiver = proc_open([PHP_BINARY, '-d', 'opcache.jit=disable', '-S', '127.0.0.1:' . $port, __DIR__ . '/receiver.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, $work,
        array_merge(getenv(), ['WH_SECRET' => (string) ($created['secret'] ?? ''), 'WH_LOG' => $log]));
    $processes[] = $receiver;
    relWaitPort($port);
    $deliver = relProcess([PHP_BINARY, __DIR__ . '/site.php', 'webhook-deliver', $site, '127.0.0.1:' . $port]);
    T::check(str_contains($deliver['out'], '"delivered":1'), 'eine Zustellung gesendet: ' . trim($deliver['out']), $deliver['err']);
    $received = array_map(static fn (string $line): array => (array) json_decode($line, true), is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : []);
    T::same(1, count($received), 'Empfänger erhält eine Anfrage');
    T::same('alert.raised', $received[0]['event'] ?? null, 'Ereignis alert.raised');
    T::same(true, $received[0]['valid'] ?? null, 'Signatur beim Empfänger gültig');
    $payload = json_decode((string) ($received[0]['body'] ?? ''), true);
    T::same(['system.test', 'error'], [$payload['data']['alert']['key'] ?? null, $payload['data']['alert']['severity'] ?? null], 'Body: Schlüssel und Schwere des Alarms');
    T::same(['delivered'], $pdo->query('SELECT status FROM cms_webhook_deliveries')->fetchAll(\PDO::FETCH_COLUMN), 'Zustellung als zugestellt gespeichert');
    relStop(array_pop($processes));
});

T::run('Abschluss: Website und Konsole nach allen Schritten', static function () use ($cli, $site, &$processes): void {
    [$processes[], $base] = relServer($site);
    T::same(200, relHttp($base, '/', relJar())['status'], 'Startseite antwortet');
    T::same(200, relHttp($base, '/impressum-42', relJar())['status'], 'Seite aus 4.2 erreichbar');
    relStop(array_pop($processes));
    $status = relJson($cli(['schema:status', '--json']));
    T::same([], $status['warnings'] ?? null, 'Schema weiter aktuell');
    $log = $site . '/logs';
    $errors = [];
    foreach (glob($log . '/*.log') ?: [] as $file) {
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/PHP (Fatal|Warning|Deprecated|Notice)|Uncaught/i', $line) === 1) {
                $errors[] = basename($file) . ': ' . $line;
            }
        }
    }
    T::same([], array_slice($errors, 0, 10), 'keine PHP-Fehler, Warnungen oder Deprecations in den Logs');
});

T::finish();

// ── Hilfsfunktionen ─────────────────────────────────────────────────────────────────────────────────────────

function relAdminPdo(): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

function relSitePdo(string $dbName): \PDO
{
    return new \PDO('mysql:host=' . getenv('CMS_TEST_DB_HOST') . ';dbname=' . $dbName . ';charset=utf8mb4', (string) getenv('CMS_TEST_DB_USER'), (string) getenv('CMS_TEST_DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

function relOption(\PDO $pdo, string $name): ?string
{
    $statement = $pdo->prepare('SELECT option_value FROM cms_settings WHERE option_name = ?');
    $statement->execute([$name]);
    $value = $statement->fetchColumn();

    return $value === false ? null : (string) $value;
}

/** Tabellen, Spalten und Indizes der Datenbank (für „zweiter Lauf ändert nichts“). */
function relTableSnapshot(\PDO $pdo): array
{
    $columns = $pdo->query('SELECT table_name, column_name, column_type, is_nullable, column_default FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY table_name, ordinal_position')->fetchAll(\PDO::FETCH_NUM);
    $indexes = $pdo->query('SELECT table_name, index_name, seq_in_index, column_name FROM information_schema.statistics WHERE table_schema = DATABASE() ORDER BY table_name, index_name, seq_in_index')->fetchAll(\PDO::FETCH_NUM);

    return [$columns, $indexes];
}

/**
 * Installation aus Symlinks auf den Code-Stand `$source`. Einstiegsdateien (`*.php` im Wurzelverzeichnis) werden kopiert,
 * weil sie über `__DIR__` die Konfiguration der Installation laden. Beim Tausch (`$fresh = false`) bleiben config/, cache/,
 * logs/, uploads/, backups/ und private/ wie bei einem Update von Hand.
 */
function relLinkCode(string $site, string $source, bool $fresh): void
{
    $keep = ['cache', 'logs', 'uploads', 'config', 'backups', 'private'];
    if ($fresh) {
        relRemoveTree($site);
        mkdir($site, 0755, true);
        foreach ($keep as $dir) {
            mkdir($site . '/' . $dir, 0755, true);
        }
    }
    foreach (scandir($site) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..' && !in_array($entry, $keep, true)) {
            is_link($site . '/' . $entry) || is_file($site . '/' . $entry) ? unlink($site . '/' . $entry) : relRemoveTree($site . '/' . $entry);
        }
    }
    foreach (scandir($source) ?: [] as $entry) {
        if (in_array($entry, ['.', '..', 'install.lock'], true) || in_array($entry, $keep, true)) {
            continue;
        }
        if (is_file($source . '/' . $entry) && str_ends_with($entry, '.php')) {
            copy($source . '/' . $entry, $site . '/' . $entry);
        } else {
            symlink($source . '/' . $entry, $site . '/' . $entry);
        }
    }
    $minPhp = preg_match("/MIN_PHP = '([0-9.]+)'/", (string) file_get_contents($source . '/core/Version.php'), $m) === 1 ? $m[1] : '8.4.1';
    if (version_compare(PHP_VERSION, $minPhp, '<')) {
        $signature = PHP_VERSION . '|' . $minPhp;
        foreach (['mailer', 'mime', 'translation', 'yaml', 'clock', 'egulias-email-validator'] as $package) {
            $manifest = $site . '/assets/' . $package . '/composer.json';
            $signature .= '|' . (is_file($manifest) ? (string) filemtime($manifest) : '-');
        }
        file_put_contents($site . '/cache/platform_ok_' . hash('crc32b', $signature) . '.flag', '');
    }
}

/** SMTP wie ein Betreiber in config/app.php: Server ohne TLS auf 127.0.0.1 (lokal, daher ohne TLS-Pflicht). */
function relConfigureSmtp(string $site, int $port): void
{
    $file = $site . '/config/app.php';
    $config = (string) file_get_contents($file);
    $block = "\n// SMTP-Testserver der Suite release-4.3.0\n"
        . "define('SMTP_HOST', '127.0.0.1');\ndefine('SMTP_PORT', " . $port . ");\ndefine('SMTP_USER', '');\ndefine('SMTP_PASS', '');\n"
        . "define('SMTP_ENCRYPTION', '');\ndefine('SMTP_FROM_EMAIL', 'cms@example.test');\ndefine('SMTP_FROM_NAME', 'Release-Test');\n";
    $config = preg_replace("/^(?:defined\('SMTP_[A-Z_]+'\) \|\| )?define\('SMTP_[A-Z_]+',.*\);\R/m", '', $config) ?? $config;
    $config = preg_replace('/declare\(strict_types=1\);\R/', '$0' . $block, $config, 1) ?? $config;
    file_put_contents($file, $config);
}

/** @return array{code: int, out: string, err: string} */
function relProcess(array $command, array $env = [], string $stdin = ''): array
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), $env));
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['code' => proc_close($process), 'out' => $out, 'err' => $err];
}

/** `php cli.php …` der Installation als eigener Prozess (Container in CI laufen nicht als root, lokal ggf. schon). */
function relCli(string $site, array $args, string $stdin = ''): array
{
    $result = relProcess(array_merge([PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/prepend.php', $site . '/cli.php'], $args, ['--allow-root']), [], $stdin);
    if (T::$verbose) {
        echo '    $ php cli.php ' . implode(' ', $args) . ' → ' . $result['code'] . PHP_EOL;
    }

    return $result;
}

/** @return array<string, mixed> */
function relJson(array $result): array
{
    $decoded = json_decode($result['out'], true);

    return is_array($decoded) ? $decoded : [];
}

function relFreePort(): int
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($probe, false);
    fclose($probe);

    return (int) substr($name, strrpos($name, ':') + 1);
}

function relWaitPort(int $port): void
{
    for ($i = 0; $i < 100; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($socket !== false) {
            fclose($socket);

            return;
        }
        usleep(50000);
    }
}

/** @return array{0: resource, 1: string} Prozess und Basis-URL */
function relServer(string $site): array
{
    $port = relFreePort();
    $env = array_merge(getenv(), ['CMS_RELEASE_TEST_SITE' => $site, 'PHP_CLI_SERVER_WORKERS' => '2']);
    // Ohne JIT: Mit einer Erweiterung, die zend_execute_ex() überschreibt (etwa ein Coverage-Treiber der CI), meldet PHP
    // sonst beim Start „JIT is incompatible …“ ins Server-Log, und die Prüfung auf PHP-Warnungen am Ende schlüge an.
    $process = proc_open([PHP_BINARY, '-d', 'opcache.jit=disable', '-S', '127.0.0.1:' . $port, '-t', $site, __DIR__ . '/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $site . '/logs/server.log', 'a'], 2 => ['file', $site . '/logs/server.log', 'a']], $pipes, $site, $env);
    relWaitPort($port);

    return [$process, 'http://127.0.0.1:' . $port];
}

function relStop(mixed $process): void
{
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
}

function relJar(): string
{
    return (string) tempnam(sys_get_temp_dir(), 'cms-rel-jar');
}

/** @return array{status: int, location: string, body: string} */
function relHttp(string $base, string $path, string $jar, array $post = []): array
{
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) release-4.3.0'],
        CURLOPT_TIMEOUT => 60,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_COOKIEJAR => $jar,
    ]);
    if ($post !== []) {
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    }
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $location = (string) (curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: '');

    return ['status' => $status, 'location' => $location, 'body' => $body];
}

/** @return array{status: int, location: string, body: string} */
function relLogin(string $base, string $jar, string $user, string $password): array
{
    $form = relHttp($base, '/cms-login', $jar);
    preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $m);

    return relHttp($base, '/cms-login', $jar, ['csrf_token' => $m[1] ?? '', 'username' => $user, 'password' => $password]);
}

/** @return list<array{envelope: array{from: string, to: list<string>}, raw: string}> */
function relMails(string $dir): array
{
    $mails = [];
    for ($i = 1; is_file($dir . '/' . $i . '.eml'); $i++) {
        $mails[] = ['envelope' => (array) json_decode((string) file_get_contents($dir . '/' . $i . '.json'), true), 'raw' => (string) file_get_contents($dir . '/' . $i . '.eml')];
    }

    return $mails;
}

function relUnfold(string $raw): string
{
    return (string) preg_replace("/\r?\n[ \t]+/", ' ', $raw);
}

function relDecodeHeader(string $value): string
{
    return mb_decode_mimeheader(trim($value));
}

function relSubject(?array $mail): string
{
    return $mail !== null && preg_match('/^Subject: (.+)$/mi', relUnfold($mail['raw']), $m) === 1 ? relDecodeHeader($m[1]) : '';
}

/** Betreffzeilen der angekommenen Mails (für Meldungen). */
function relSubjects(array $mails): string
{
    $subjects = [];
    foreach ($mails as $mail) {
        $subjects[] = preg_match('/^Subject: (.+)$/mi', relUnfold($mail['raw']), $m) === 1 ? relDecodeHeader($m[1]) : '?';
    }

    return implode(' | ', $subjects);
}

function relRemoveTree(string $dir): void
{
    if (is_link($dir) || is_file($dir)) {
        @unlink($dir);

        return;
    }
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            relRemoveTree($dir . '/' . $entry);
        }
    }
    @rmdir($dir);
}
