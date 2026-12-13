<?php
/**
 * Abschnitte zur Zeit (Audit AP-10.6): Sitzungszone von `CMS\Database`, Sommerzeit und Keyset-Cursor über Zeitstempel.
 *
 *  time-session  `Database::connect()` in einem eigenen PHP-Prozess je Zeitzone (UTC, Europe/Berlin, Asia/Kolkata,
 *                America/St_Johns, Pacific/Chatham): Sitzungszone = `date('P')`, `NOW()` = PHP-Ortszeit, `UTC_TIMESTAMP()` = `gmdate()`;
 *                DATETIME-Spalten bleiben von der Sitzungszone unberührt (die Community schreibt UTC aus PHP); Versätze über +13:00
 *                lehnt MariaDB ab (Fehler 1298, die Verbindung bleibt nutzbar)
 *  time-keyset   45 Themen in drei Gruppen gleicher Zeitstempel rund um die Umstellung auf Sommerzeit (UTC 01:00 am 30.03.2036),
 *                Seiten zu 7: Forenliste und die globalen Listen „aktiv“, „unbeantwortet“ und „neu“ liefern jedes Thema genau einmal
 *                in der Reihenfolge `zeit DESC, id DESC`, unabhängig von der Sitzungszone (+01:00, +05:30) und der PHP-Zone
 *                (Europe/Berlin); der Cursor bleibt über die Umstellung hinweg UTC
 *
 * Geladen von `run.php` (nutzt `cdbSection()`, `cdbOpenForum()`, `cdbScalar()`).
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

use CMS\Services\Community\Repository\TopicRepository;
use CMS\Services\Community\Support\Cursor;

cdbSection('time-session', 'time-session: Database::connect() setzt die Sitzungszone je PHP-Zeitzone (5 Zonen, je ein Prozess; AP-10.6)', static function (): void {
    $db = MariaDbTestDatabase::create();
    $script = sys_get_temp_dir() . '/cms-time-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '.php';
    file_put_contents($script, <<<'PHP'
        <?php
        declare(strict_types=1);
        [$root, $zone, $name] = [$argv[1], $argv[2], $argv[3]];
        define('ABSPATH', $root . '/CMS/');
        define('CMS_DEBUG', false);
        define('DB_HOST', (string) getenv('CMS_TEST_DB_HOST'));
        define('DB_USER', (string) getenv('CMS_TEST_DB_USER'));
        define('DB_PASS', (string) getenv('CMS_TEST_DB_PASS'));
        define('DB_NAME', $name);
        define('DB_CHARSET', 'utf8mb4');
        define('DB_PREFIX', 'cms_');
        date_default_timezone_set($zone);
        spl_autoload_register(static function (string $class) use ($root): void {
            if (str_starts_with($class, 'CMS\\')) {
                $file = $root . '/CMS/core/' . str_replace('\\', '/', substr($class, 4)) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        });
        // connect() ohne den Konstruktor (der legte zusätzlich das ganze Schema an).
        $reflection = new ReflectionClass(CMS\Database::class);
        $db = $reflection->newInstanceWithoutConstructor();
        $reflection->getMethod('connect')->invoke($db);
        $pdo = $db->getPdo();
        $row = $pdo->query("SELECT @@session.time_zone AS zone, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()) AS diff, UTC_TIMESTAMP() AS utc, NOW() AS local")->fetch(PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TEMPORARY TABLE cdb_time (at DATETIME NOT NULL)');
        $pdo->exec("INSERT INTO cdb_time (at) VALUES ('2036-03-30 01:30:00')");
        $stored = $pdo->query('SELECT at FROM cdb_time')->fetchColumn();
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        echo json_encode(['version' => $version, 'php' => date('P'), 'php_offset' => (int) date('Z'), 'gm' => gmdate('Y-m-d H:i:s'), 'local' => date('Y-m-d H:i:s'), 'stored' => $stored, 'summer' => date('P', gmmktime(12, 0, 0, 7, 1, 2036))] + (array) $row);
        PHP);
    try {
        foreach (['UTC', 'Europe/Berlin', 'Asia/Kolkata', 'America/St_Johns', 'Pacific/Chatham'] as $zone) {
            $out = [];
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg(dirname(__DIR__, 2)) . ' ' . escapeshellarg($zone) . ' ' . escapeshellarg($db->databaseName) . ' 2>&1', $out, $exit);
            $r = json_decode((string) end($out), true);
            if (!is_array($r)) {
                T::check(false, $zone . ': Prozess liefert ein Ergebnis', implode("\n", $out));
                continue;
            }
            T::check(abs(strtotime((string) $r['utc'] . ' UTC') - strtotime((string) $r['gm'] . ' UTC')) <= 5, $zone . ': UTC_TIMESTAMP() = gmdate()', $r['utc'] . ' / ' . $r['gm']);
            T::same('2036-03-30 01:30:00', (string) $r['stored'], $zone . ': DATETIME bleibt, wie PHP ihn schreibt (keine Umrechnung durch die Sitzungszone)');
            // MariaDB nimmt Versätze nur von -12:59 bis +13:00 an (MySQL 8.0 bis +14:00): darüber setzt connect() die benannte Zone oder
            // den nächsten zulässigen Versatz und weist die Abweichung aus (Audit AP-10, INFO-5; Prüfung im Abschnitt `conn-timezone`).
            $minutes = intdiv((int) $r['php_offset'], 60);
            if (str_contains((string) $r['version'], 'MariaDB') && ($minutes > 13 * 60 || $minutes < -(12 * 60 + 59))) {
                T::check((string) $r['zone'] !== $r['php'], $zone . ': MariaDB lehnt ' . $r['php'] . ' ab, die Verbindung bleibt nutzbar');
                T::info($zone . ': MariaDB lehnt die Sitzungszone ' . $r['php'] . ' ab (Fehler 1298), NOW() läuft in ' . $r['zone'] . ' (Audit AP-10, INFO-5, siehe conn-timezone)');
                continue;
            }
            T::same([$r['php'], $r['php_offset']], [(string) $r['zone'], (int) $r['diff']], $zone . ': Sitzungszone = date(\'P\'), NOW() − UTC_TIMESTAMP() = PHP-Versatz');
            T::check(abs(strtotime((string) $r['local'] . ' UTC') - strtotime((string) $r['gm'] . ' UTC') - (int) $r['php_offset']) <= 5, $zone . ': NOW() = PHP-Ortszeit', (string) $r['local']);
            if ($r['summer'] !== $r['php']) {
                T::info($zone . ': Sitzungszone ' . $r['php'] . ', am 1. Juli ' . $r['summer'] . '; die nächste Anweisung nach der Umstellung setzt sie neu (Audit AP-10, INFO-4, siehe conn-timezone)');
            }
        }
    } finally {
        @unlink($script);
        $db->dispose();
    }
});

cdbSection('time-keyset', 'time-keyset: gleiche Zeitstempel an Seitengrenzen rund um die Sommerzeit, Sitzung +01:00 und +05:30 (AP-10.6)', static function (): void {
    $previous = date_default_timezone_get();
    date_default_timezone_set('Europe/Berlin');
    try {
        foreach (['+01:00', '+05:30'] as $session) {
            $db = MariaDbTestDatabase::create($session);
            $forum = cdbOpenForum($db);
            $user = $db->user();
            // Drei Gruppen zu 15: gleiche Zeit vor der Umstellung, gleiche Zeit genau an ihr (UTC 01:00 = 03:00 Sommerzeit), je
            // Minute durch die Stunde, die es in Berlin nicht gibt; dazwischen gemischt, damit die IDs die Zeitfolge nicht abbilden.
            $times = [];
            for ($i = 0; $i < 15; $i++) {
                $times[] = '2036-03-30 00:59:59';
                $times[] = '2036-03-30 01:00:00';
                $times[] = gmdate('Y-m-d H:i:s', strtotime('2036-03-30 00:30:00 UTC') + $i * 240);
            }
            $ids = [];
            foreach ($times as $i => $at) {
                $topic = $db->topic(['forum' => $forum, 'user' => $user, 'created_at' => $at, 'last_post_at' => $at, 'reply_count' => $i % 2]);
                $ids[$topic] = $at;
            }
            $repo = new TopicRepository($db);
            $expect = static fn (string $column, string $where = ''): array => array_map('intval', $db->execute("SELECT id FROM cms_community_topics WHERE forum_id = ? AND status = 'published'{$where} ORDER BY {$column} DESC, id DESC", [$forum])->fetchAll(\PDO::FETCH_COLUMN));
            $walk = static function (\Closure $page): array {
                $seen = [];
                $cursor = null;
                for ($n = 0; $n < 20; $n++) {
                    $result = $page($cursor === null ? null : Cursor::decode($cursor));
                    foreach ($result->items as $item) {
                        $seen[] = (int) $item['id'];
                    }
                    if ($result->next === null) {
                        break;
                    }
                    $cursor = $result->next;
                }

                return $seen;
            };
            $now = '2036-04-01 00:00:00';
            $cases = [
                'Forenliste' => [$walk(static fn (?Cursor $c): \CMS\Services\Community\Support\Page => $repo->listForum($forum, $now, $c, 7)), $expect('last_post_at')],
                'global aktiv' => [$walk(static fn (?Cursor $c): \CMS\Services\Community\Support\Page => $repo->listGlobal('active', [$forum], $c, 7)), $expect('last_post_at')],
                'global unbeantwortet' => [$walk(static fn (?Cursor $c): \CMS\Services\Community\Support\Page => $repo->listGlobal('unanswered', [$forum], $c, 7)), $expect('created_at', ' AND reply_count = 0')],
                'global neu' => [$walk(static fn (?Cursor $c): \CMS\Services\Community\Support\Page => $repo->listGlobal('new', [$forum], $c, 7)), $expect('id')],
            ];
            foreach ($cases as $label => [$seen, $expected]) {
                T::same([count($expected), $expected], [count(array_unique($seen)), $seen], "Sitzung {$session}, {$label}: jedes Thema genau einmal in der Reihenfolge zeit DESC, id DESC");
            }
            $cursor = new Cursor('2036-03-30 01:30:00', 5);
            T::same(['2036-03-30 01:30:00', 5], [Cursor::decode($cursor->encode())?->at, Cursor::decode($cursor->encode())?->id], "Sitzung {$session}: Cursor in der Berliner Lücke (UTC 01:30) bleibt UTC");
            T::same(max($times), (string) cdbScalar($db, 'SELECT MAX(last_post_at) FROM cms_community_topics WHERE forum_id = ?', [$forum]), "Sitzung {$session}: DATETIME unverändert gelesen");
            $db->dispose();
        }
    } finally {
        date_default_timezone_set($previous);
    }
});
