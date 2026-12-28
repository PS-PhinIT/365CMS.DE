<?php
/**
 * Performance → Datenbank-Wartung und Kapazitätsprüfung (4.3.9).
 *
 * Teil 1 ohne Datenbank: Schwelle für OPTIMIZE, Last ohne Bewertung.
 * Teil 2 per HTTP an einer Wegwerf-Installation (`CMS_TEST_DB_*`): Revisionen zählen und bereinigen, Optimieren nur bei
 * Bedarf, Zurückspielen, Zählzeilen des Rate-Limits.
 *
 * Aufruf: php TESTS/performance-database/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';
T::$verbose = in_array('-v', $argv ?? [], true);

$root = dirname(__DIR__, 2) . '/CMS/';
if (!defined('ABSPATH')) {
    define('ABSPATH', $root);
}
require_once $root . 'admin/modules/seo/PerformanceModule.php';

T::run('OPTIMIZE nur, wenn es sich lohnt', static function (): void {
    $mb = 1048576;
    foreach ([
        ['INNODB', 37 * $mb, 6 * $mb, false, 'InnoDB-Reserve von 6 MB'],
        ['INNODB', 500 * $mb, 20 * $mb, false, '20 MB frei bei 500 MB'],
        ['INNODB', 37 * $mb, 20 * $mb, true, '20 MB frei bei 37 MB'],
        ['INNODB', 0, 0, false, 'leere Tabelle'],
        ['MYISAM', $mb, 1024, true, 'MyISAM mit Lücken'],
        ['MYISAM', $mb, 0, false, 'MyISAM ohne Lücken'],
    ] as [$engine, $size, $free, $expected, $label]) {
        T::same($expected, PerformanceModule::isOptimizeWorthwhile($engine, $size, $free), $label);
    }
});

T::run('Serverlast wird nur angezeigt', static function () use ($root): void {
    $module = (string) file_get_contents($root . 'admin/modules/seo/PerformanceModule.php');
    T::check(!str_contains($module, 'Systemlast') && !str_contains($module, 'CAPACITY_WARNING_LOAD'), 'keine Warnung und keine Schwelle für die Last');
    foreach (['cache', 'database', 'media'] as $view) {
        $source = (string) file_get_contents($root . 'admin/views/performance/' . $view . '.php');
        T::check(str_contains($source, "require __DIR__ . '/capacity.php'") && !str_contains($source, 'load_1m'), $view . ' nutzt den gemeinsamen Kapazitätsblock');
    }
});

if (!LiveSite::configured()) {
    echo '  ' . LiveSite::skipNotice() . PHP_EOL;
    T::info(LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('perfdb');
$pdo = $site->pdo();
$jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
const PD_PAGE = '/admin/performance-database';
$page = static fn (): string => $site->request(PD_PAGE, $jar)['body'];
$post = static function (array $fields) use ($site, $jar): string {
    // Token der Aktion admin_performance: jede Performance-Seite mit Formular liefert es.
    $token = LiveSite::csrfToken($site->request('/admin/performance-sessions', $jar)['body'], 'Session-Verwaltung');
    $answer = $site->request(PD_PAGE, $jar, ['csrf_token' => $token] + $fields);

    return $answer['status'] >= 300 && $answer['status'] < 400 ? $site->request(PD_PAGE, $jar)['body'] : $answer['body'];
};
$backups = static fn (): int => count(glob($site->dir . '/backups/database_backup_*') ?: []);
$counts = static fn (string $table, string $column): array => array_map('intval', $pdo->query("SELECT {$column}, COUNT(*) FROM cms_{$table} WHERE {$column} >= 9000 GROUP BY {$column} ORDER BY {$column}")->fetchAll(PDO::FETCH_KEY_PAIR));

$pdo->exec('DELETE FROM cms_post_revisions');
$pdo->exec('DELETE FROM cms_page_revisions');
foreach ([['post_revisions', 'post_id', 9001, 25], ['post_revisions', 'post_id', 9002, 10], ['post_revisions', 'post_id', 9003, 3], ['page_revisions', 'page_id', 9001, 12]] as [$table, $column, $id, $rows]) {
    $insert = $pdo->prepare("INSERT INTO cms_{$table} ({$column}, title, content) VALUES (?, ?, 'x')");
    for ($i = 1; $i <= $rows; $i++) {
        $insert->execute([$id, 'Fassung ' . $i]);
    }
}

T::run('Kennzahlen', static function () use ($page, $site, $jar): void {
    $html = $page();
    T::check(str_contains($html, '38 Beiträge, 12 Seiten'), 'Revisionen von Beiträgen und Seiten gezählt');
    T::check(str_contains($html, 'die neuesten 10 (löscht 17)') && str_contains($html, 'die neuesten 5 (löscht 32)') && str_contains($html, 'die neuesten 20 (löscht 5)'), 'Vorschau je Auswahl');
    T::check(str_contains($html, 'Nichts zu optimieren') && !str_contains($html, 'value="optimize_database"'), 'ohne freien Platz kein Knopf zum Optimieren');
    T::check(!str_contains($html, 'value="repair_tables"'), 'ohne passende Engine kein Knopf zum Reparieren');
    foreach (['performance', 'performance-cache', 'performance-media', 'performance-database', 'performance-sessions', 'performance-settings'] as $slug) {
        $answer = $site->request('/admin/' . $slug, $jar);
        T::check($answer['status'] === 200 && !str_contains($answer['body'], 'Systemlast'), $slug . ': erreichbar, keine Lastwarnung');
    }
    T::check(str_contains($site->request('/admin/performance', $jar)['body'], '50 Revisionen gespeichert'), 'Übersicht nennt dieselbe Zahl');
});

T::run('Ohne Bedarf keine Wartung und kein Backup', static function () use ($post, $backups): void {
    $before = $backups();
    T::check(str_contains($post(['action' => 'optimize_database']), 'Nichts zu optimieren: Keine Tabelle'), 'Optimieren meldet „nichts zu tun“');
    T::check(str_contains($post(['action' => 'prune_revisions', 'revision_keep' => '3']), 'Bitte wählen'), 'unzulässige Anzahl abgelehnt');
    T::check(str_contains($post(['action' => 'prune_revisions']), 'Bitte wählen'), 'fehlende Anzahl abgelehnt');
    T::same($before, $backups(), 'kein Backup angelegt');
});

T::run('Revisionen bereinigen und zurückspielen', static function () use ($post, $backups, $counts, $pdo): void {
    $before = $backups();
    $html = $post(['action' => 'prune_revisions', 'revision_keep' => '10']);
    T::check(str_contains($html, '17 Revisionen gelöscht'), 'Meldung nennt die Anzahl');
    T::same([9001 => 10, 9002 => 10, 9003 => 3], $counts('post_revisions', 'post_id'), 'Beiträge: höchstens 10 je Beitrag');
    T::same([9001 => 10], $counts('page_revisions', 'page_id'), 'Seiten: höchstens 10 je Seite');
    T::same(['Fassung 16', 'Fassung 25'], $pdo->query('SELECT title FROM cms_post_revisions WHERE post_id = 9001 AND id IN ((SELECT MIN(id) FROM cms_post_revisions WHERE post_id = 9001), (SELECT MAX(id) FROM cms_post_revisions WHERE post_id = 9001)) ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'die neuesten bleiben');
    T::same($before + 1, $backups(), 'ein Backup vorher');
    $before = $backups();
    T::check(str_contains($post(['action' => 'prune_revisions', 'revision_keep' => '10']), 'Nichts zu bereinigen'), 'zweiter Lauf: nichts zu tun');
    T::same($before, $backups(), 'zweiter Lauf ohne Backup');

    $html = $post(['action' => 'rollback_database_maintenance']);
    T::check(str_contains($html, 'erfolgreich wiederhergestellt'), 'Zurückspielen gemeldet');
    T::same([9001 => 25, 9002 => 10, 9003 => 3], $counts('post_revisions', 'post_id'), 'Revisionen wieder da');
});

T::run('Optimieren trifft nur Tabellen mit freiem Platz', static function () use ($page, $post, $pdo): void {
    $insert = $pdo->prepare("INSERT INTO cms_security_log (action, ip_address, user_agent, rule_matched, extra) VALUES ('blocked', '192.0.2.1', ?, 'test', ?)");
    $pdo->beginTransaction();
    for ($i = 0; $i < 3000; $i++) {
        $insert->execute([str_repeat('a', 400), str_repeat('b', 12000)]);
    }
    $pdo->commit();
    $pdo->exec("DELETE FROM cms_security_log WHERE rule_matched = 'test'");
    // InnoDB räumt gelöschte Zeilen im Hintergrund auf.
    for ($i = 0, $html = ''; $i < 60 && !str_contains($html, 'value="optimize_database"'); $i++) {
        usleep(250000);
        $pdo->query('ANALYZE TABLE cms_security_log')->fetchAll();
        $html = $page();
    }
    T::check(str_contains($html, '<li><code>cms_security_log</code></li>') && substr_count($html, '<li><code>cms_') === 1, 'nur die betroffene Tabelle vorgeschlagen');
    T::check(str_contains($post(['action' => 'optimize_database']), '1 Tabelle(n) optimiert, 0 übersprungen, 0 fehlgeschlagen'), 'nur diese Tabelle neu aufgebaut');
    T::check(str_contains($page(), 'Nichts zu optimieren'), 'danach nichts mehr zu tun');
});

T::run('Zählzeilen des Rate-Limits', static function () use ($site, $pdo): void {
    $pdo->exec("INSERT INTO cms_settings (option_name, option_value) VALUES ('firewall_enabled', '1'), ('firewall_rate_limit', '1000') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)");
    $pdo->exec("INSERT INTO cms_security_log (action, ip_address, rule_matched, created_at) VALUES
        ('allowed', '192.0.2.10', '', NOW() - INTERVAL 3 HOUR), ('allowed', '192.0.2.11', '', NOW() - INTERVAL 1 HOUR),
        ('allowed', '192.0.2.12', 'allow_ip', NOW() - INTERVAL 3 HOUR), ('blocked', '192.0.2.13', 'block_ip', NOW() - INTERVAL 3 HOUR)");
    $left = static fn (): array => $pdo->query("SELECT ip_address FROM cms_security_log WHERE ip_address LIKE '192.0.2.%' ORDER BY ip_address")->fetchAll(PDO::FETCH_COLUMN);
    // Das Aufräumen läuft bei jeder fünfzigsten Anfrage (Zufall).
    for ($i = 0; $i < 700 && in_array('192.0.2.10', $left(), true); $i++) {
        $site->request('/api/v1/status');
    }
    T::same(['192.0.2.11', '192.0.2.12', '192.0.2.13'], $left(), 'nur alte Zählzeilen gelöscht; frische, Regeltreffer und Sperren bleiben');
});

T::run('Keine PHP-Meldungen', static function () use ($site): void {
    T::check(preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $site->logs()) !== 1, 'Protokolle sauber', substr($site->logs(), 0, 600));
});

$site->stop();
T::finish();
