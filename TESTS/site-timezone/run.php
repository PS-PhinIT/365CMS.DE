<?php
/**
 * Zeitzone der Website (4.4.0, V44-05 und V44-06 Nr. 14) und Datumsformat im Theme (Nr. 17).
 *
 * Teil 1 (immer): Umrechnungsschritte samt Sommer- und Winterzeit, geprüft gegen PHP.
 * Teil 2 (nur mit `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`): Wegwerf-Installation (`lib/LiveSite`): Umstellung von `published_at`,
 * Zonenwechsel, ungültige Zone, geplanter Beitrag, Inventar der Zeitspalten.
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis: php TESTS/site-timezone/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

define('ABSPATH', dirname(__DIR__, 2) . '/CMS/');
require_once ABSPATH . 'core/Services/SiteTimeZone.php';

use CMS\Services\SiteTimeZone;

T::$verbose = in_array('-v', $argv ?? [], true);
date_default_timezone_set('Europe/Berlin');

/** Ortszeit in `$from` als Ortszeit in `$to`, gerechnet von PHP. */
function stzConvert(string $local, string $from, string $to): string
{
    return (new DateTimeImmutable($local, new DateTimeZone($from)))->setTimezone(new DateTimeZone($to))->format('Y-m-d H:i:s');
}

T::run('Umrechnungsschritte', static function (): void {
    foreach ([['UTC', 'Europe/Berlin'], ['Europe/Berlin', 'America/New_York'], ['America/New_York', 'Europe/Berlin'], ['Europe/Berlin', 'Australia/Sydney'], ['Asia/Tokyo', 'UTC']] as [$from, $to]) {
        $steps = SiteTimeZone::steps($from, $to, '2023-01-01 00:00:00', '2027-12-31 00:00:00');
        $wrong = [];
        for ($t = strtotime('2023-01-01 00:15:00 UTC'); $t < strtotime('2027-12-31 UTC'); $t += 5 * 3600 + 1800) {
            $local = (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone($from))->format('Y-m-d H:i:s');
            foreach ($steps as [$until, $seconds]) {
                if ($until === '' || $local < $until) {
                    break;
                }
            }
            $actual = (new DateTimeImmutable($local, new DateTimeZone('UTC')))->modify(sprintf('%+d seconds', $seconds))->format('Y-m-d H:i:s');
            if ($actual !== stzConvert($local, $from, $to)) {
                $wrong[] = $local . ' → ' . $actual;
            }
        }
        T::same([], array_slice($wrong, 0, 5), $from . ' → ' . $to . ' wie PHP');
    }
    T::same([['', 0]], SiteTimeZone::steps('Europe/Berlin', 'Europe/Vienna', '2020-01-01', '2027-01-01'), 'gleiche Uhrzeit: nichts zu tun');
});

T::run('Prüfung der Zone', static function (): void {
    T::same([true, true, false, false, false], array_map(SiteTimeZone::isValid(...), ['Europe/Berlin', 'UTC', '', 'Mars/Olympus', '+02:00']), 'nur bekannte Namen');
});

if (!LiveSite::configured()) {
    echo LiveSite::skipNotice();
    T::finish('site-timezone');
}

$site = LiveSite::start('sitetimezone');
$pdo = $site->pdo();
$site->request('/');
$option = static fn (string $name): string => (string) $pdo->query("SELECT option_value FROM cms_settings WHERE option_name = '{$name}'")->fetchColumn();
$setOption = static fn (string $name, string $value) => $pdo->prepare('REPLACE INTO cms_settings (option_name, option_value, autoload) VALUES (?, ?, 1)')->execute([$name, $value]);
$type = static fn (string $table, string $column): string => (string) $pdo->query("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cms_{$table}' AND COLUMN_NAME = '{$column}'")->fetchColumn();

T::run('Inventar der Zeitspalten', static function () use ($pdo): void {
    $unknown = [];
    foreach ($pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE = 'datetime'")->fetchAll(PDO::FETCH_NUM) as [$table, $column]) {
        $table = substr((string) $table, 4);
        $other = SiteTimeZone::OTHER_COLUMNS[str_starts_with($table, 'community_') ? 'community_*' : $table] ?? [];
        $local = in_array($column, SiteTimeZone::LOCAL_COLUMNS[$table] ?? [], true);
        if ($local === ($other === ['*'] || in_array($column, $other, true))) {
            $unknown[] = $table . '.' . $column;
        }
    }
    T::same([], $unknown, 'jede DATETIME-Spalte steht in genau einer Liste');
    $missing = [];
    foreach (SiteTimeZone::LOCAL_COLUMNS as $table => $columns) {
        foreach ($columns as $column) {
            $found = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cms_{$table}' AND COLUMN_NAME = '{$column}'")->fetchColumn();
            $found === 1 || $missing[] = $table . '.' . $column;
        }
    }
    T::same([], $missing, 'keine Spalte ist verschwunden');
});

T::run('Neuinstallation', static function () use ($type, $option): void {
    T::same(['datetime', 'datetime', 'datetime', 'datetime'], [$type('posts', 'published_at'), $type('pages', 'published_at'), $type('post_revisions', 'published_at'), $type('post_tag_rel', 'sort_at')], 'Spaltentypen');
    T::same('', $option('timezone_applied'), 'keine Umrechnung nötig');
});

// Bestand wie bis 4.3: TIMESTAMP, geschrieben mit dem Versatz der jeweiligen Jahreszeit.
$insert = static function (string $title, string $utc, string $extra = '') use ($pdo): int {
    $pdo->exec("SET time_zone = '+00:00'");
    $pdo->prepare("INSERT INTO cms_posts (title, slug, content, status, author_id, published_at, updated_at) VALUES (?, ?, '', 'published', 1, ?, '2024-05-05 05:05:05')")->execute([$title, strtolower($title), $utc]);

    return (int) $pdo->lastInsertId();
};
$published = static fn (int $id): string => (string) $pdo->query("SELECT published_at FROM cms_posts WHERE id = {$id}")->fetchColumn();
$updated = static function () use ($pdo): array {
    $pdo->exec("SET time_zone = '+00:00'");

    return $pdo->query('SELECT DISTINCT updated_at FROM cms_posts WHERE title LIKE \'Zeit%\'')->fetchAll(PDO::FETCH_COLUMN);
};
$future = (new DateTimeImmutable('+300 days', new DateTimeZone('UTC')))->format('Y-m-d') . ' 09:00:00';

T::run('Update von 4.3: TIMESTAMP wird Ortszeit', static function () use ($site, $pdo, $insert, $published, $updated, $type, $option, $setOption, $future): void {
    foreach (['posts' => 'published_at', 'pages' => 'published_at', 'post_revisions' => 'published_at', 'post_tag_rel' => 'sort_at'] as $table => $column) {
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("ALTER TABLE cms_{$table} MODIFY COLUMN {$column} TIMESTAMP NULL DEFAULT NULL");
    }
    $GLOBALS['stz'] = [$insert('ZeitSommer', '2025-07-01 08:00:00'), $insert('ZeitWinter', '2025-01-01 09:00:00'), $insert('ZeitPlan', $future)];
    [$summer, $winter, $planned] = $GLOBALS['stz'];
    $setOption('date_format', 'd.m.Y');
    $pdo->exec("DELETE FROM cms_settings WHERE option_name = 'schema_v30_date_format'");
    $setOption('db_schema_version', 'v29');
    $site->request('/');
    T::same(['datetime', 'datetime', 'datetime', 'datetime'], [$type('posts', 'published_at'), $type('pages', 'published_at'), $type('post_revisions', 'published_at'), $type('post_tag_rel', 'sort_at')], 'umgestellt');
    T::same(['2025-07-01 10:00:00', '2025-01-01 10:00:00'], [$published($summer), $published($winter)], 'im Sommer und im Winter 10 Uhr');
    T::same(stzConvert($future, 'UTC', 'Europe/Berlin'), $published($planned), 'geplanter Beitrag behält seinen Zeitpunkt');
    T::same(['2024-05-05 05:05:05'], $updated(), 'updated_at unverändert');
    T::same(['long', 0], [$option('date_format'), (int) $pdo->query("SELECT COUNT(*) FROM cms_settings WHERE option_name LIKE 'schema\\_v30\\_utc%'")->fetchColumn()], 'Datumsformat ausgeschrieben, keine offene Marke');
});

T::run('Abgebrochene Umstellung wird fortgesetzt', static function () use ($site, $pdo, $published, $setOption): void {
    [$summer] = $GLOBALS['stz'];
    $before = $published($summer);
    $pdo->exec("UPDATE cms_posts SET published_at = published_at - INTERVAL 2 HOUR, updated_at = updated_at WHERE id = {$summer}");
    $others = $pdo->query("SELECT id, published_at FROM cms_posts WHERE id <> {$summer} AND published_at IS NOT NULL")->fetchAll(PDO::FETCH_KEY_PAIR);
    $restore = $pdo->prepare('UPDATE cms_posts SET published_at = ?, updated_at = updated_at WHERE id = ?');
    foreach ($others as $id => $value) {
        $restore->execute([stzConvert($value, 'Europe/Berlin', 'UTC'), $id]);
    }
    $setOption('schema_v30_utc_posts', 'x');
    $setOption('db_schema_version', 'v29');
    $site->request('/');
    T::same([$before, $others], [$published($summer), $pdo->query("SELECT id, published_at FROM cms_posts WHERE id <> {$summer} AND published_at IS NOT NULL")->fetchAll(PDO::FETCH_KEY_PAIR)], 'nur die Umrechnung nachgeholt');
    $setOption('db_schema_version', 'v29');
    $site->request('/');
    T::same($before, $published($summer), 'ein weiterer Lauf ändert nichts');
});

T::run('Zonenwechsel', static function () use ($site, $pdo, $published, $updated, $option, $setOption, $future): void {
    [$summer, $winter, $planned] = $GLOBALS['stz'];
    $pdo->exec("INSERT INTO cms_community_drafts (user_id, updated_at) VALUES (1, '2025-07-01 08:00:00')");
    $pdo->exec("UPDATE cms_posts SET planned_at = '2025-07-01 10:00:00', updated_at = updated_at WHERE id = {$summer}");
    $setOption('timezone', 'America/New_York');
    $site->request('/');
    T::same(['2025-07-01 04:00:00', '2025-01-01 04:00:00', stzConvert($future, 'UTC', 'America/New_York')], [$published($summer), $published($winter), $published($planned)], 'gleiche Zeitpunkte');
    T::same('2025-07-01 04:00:00', (string) $pdo->query("SELECT planned_at FROM cms_posts WHERE id = {$summer}")->fetchColumn(), 'Planung');
    T::same('2025-07-01 08:00:00', (string) $pdo->query("SELECT updated_at FROM cms_community_drafts WHERE user_id = 1")->fetchColumn(), 'UTC-Spalten bleiben');
    T::same([['2024-05-05 05:05:05'], 'America/New_York'], [$updated(), $option('timezone_applied')], 'updated_at unverändert, Zone vermerkt');
    $site->request('/');
    T::same('2025-07-01 04:00:00', $published($summer), 'nur einmal umgerechnet');
    $zone = $site->runPhp("require_once ABSPATH . 'includes/functions.php'; \\CMS\\Services\\SiteTimeZone::apply(\\CMS\\Database::instance()); echo date_default_timezone_get(), '|', abs(strtotime((string) \\CMS\\Database::instance()->get_var('SELECT NOW()')) - time()) < 5 ? 'gleich' : 'verschieden';");
    T::same('America/New_York|gleich', $zone, 'PHP und Datenbanksitzung in der neuen Zone');
});

T::run('Veröffentlichung zum selben Moment', static function () use ($site, $pdo, $setOption): void {
    $pdo->exec("SET time_zone = '+00:00'");
    $now = new DateTimeImmutable('now', new DateTimeZone('America/New_York'));
    foreach (['zeit-gerade-erschienen' => '-10 minutes', 'zeit-gleich' => '+10 minutes'] as $slug => $offset) {
        $pdo->prepare("INSERT INTO cms_posts (title, slug, content, status, author_id, published_at) VALUES (?, ?, 'x', 'published', 1, ?)")->execute([$slug, $slug, $now->modify($offset)->format('Y-m-d H:i:s')]);
    }
    foreach (['America/New_York', 'Europe/Berlin', 'Asia/Tokyo'] as $zone) {
        $setOption('timezone', $zone);
        $site->request('/');
        T::same([200, 404], [$site->request('/blog/zeit-gerade-erschienen')['status'], $site->request('/blog/zeit-gleich')['status']], $zone . ': sichtbar bzw. noch nicht');
    }
    preg_match('#zeit-gerade-erschienen.*?<pubDate>(.*?)</pubDate>#s', $site->request('/feed')['body'], $match);
    T::check(abs((strtotime($match[1] ?? '') ?: 0) - $now->modify('-10 minutes')->getTimestamp()) < 2, 'Feed nennt den Zeitpunkt', $match[1] ?? 'kein pubDate');
});

T::run('Ungültige Zone', static function () use ($site, $published, $setOption, $option): void {
    [$summer] = $GLOBALS['stz'];
    $setOption('timezone', 'Mars/Olympus');
    $site->request('/');
    $site->request('/');
    T::same(['2025-07-01 10:00:00', 'Europe/Berlin'], [$published($summer), $option('timezone_applied')], 'Rückfall auf config/app.php');
    T::same(1, substr_count($site->logs(), 'Die gespeicherte Zeitzone ist unbekannt'), 'einmal protokolliert');
});

T::run('Einstellungen und Theme', static function () use ($site, $setOption): void {
    $setOption('timezone', 'Europe/Berlin');
    $site->createUser('chef', 'Chef-Passwort-123!', 'admin');
    $jar = (string) $site->login('chef', 'Chef-Passwort-123!');
    $page = $site->request('/admin/settings', $jar)['body'];
    T::check(str_contains($page, 'value="Europe/Warsaw"') && str_contains($page, 'value="Europe/Berlin" selected'), 'alle Zonen wählbar');
    $dates = [];
    foreach (['long', 'd.m.Y', 'm/d/Y'] as $format) {
        $setOption('date_format', $format);
        preg_match('#<span class="post-stat-card__value">\s*([^<]*2025)\s*<#', $site->request('/blog/zeitsommer?f=' . $format)['body'], $match);
        $dates[] = html_entity_decode($match[1] ?? '');
    }
    T::same(['1. Juli 2025', '01.07.2025', '07/01/2025'], $dates, 'Datumsformat wirkt im Theme');
});

preg_match_all('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal)|SQLSTATE|failed:).*$/mi', $site->logs(), $lines);
T::same([], $lines[0], 'keine Fehler im Protokoll');
$site->stop();
T::finish('site-timezone');
