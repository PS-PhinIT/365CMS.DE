<?php
/**
 * Feste Reihenfolge der Verwaltungslisten (4.5.0): Bei gleichen Werten entscheidet die Nummer. Blättern zeigt jede Zeile genau einmal,
 * und die Reihenfolge ist bei jedem Aufruf dieselbe. Braucht `CMS_TEST_DB_HOST`/`CMS_TEST_DB_USER`.
 *
 *   php TESTS/list-order/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';
require_once dirname(__DIR__) . '/lib/LiveSite.php';

T::$verbose = in_array('-v', $argv ?? [], true);

if (!LiveSite::configured()) {
    T::info(LiveSite::skipNotice());
    T::finish();
}

$site = LiveSite::start('listorder');
$pdo = $site->pdo();
$time = '2026-01-01 10:00:00';
$fill = static function (string $table, int $count, \Closure $row) use ($pdo): void {
    for ($i = 1; $i <= $count; $i++) {
        $data = $row($i);
        $pdo->prepare("INSERT INTO cms_{$table} (" . implode(', ', array_keys($data)) . ') VALUES (' . implode(', ', array_fill(0, count($data), '?')) . ')')->execute(array_values($data));
    }
};
$ids = static fn (string $output): array => array_map('intval', (array) json_decode($output, true));

T::run('Benutzer: je Sortierspalte und Richtung jede Zeile genau einmal', static function () use ($site, $pdo, $fill, $time): void {
    $fill('users', 47, static fn (int $i): array => ['username' => 'u' . $i, 'email' => "u{$i}@example.test", 'password' => 'x', 'display_name' => 'U', 'role' => 'member', 'status' => 'active', 'created_at' => $time]);
    $all = array_map('intval', $pdo->query('SELECT id FROM cms_users ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    $output = $site->runPhp(<<<'PHP'
        $lists = [];
        foreach (['created_at', 'role', 'status', 'username', 'id', 'unbekannt'] as $column) {
            foreach (['ASC', 'DESC'] as $order) {
                for ($offset = 0; $offset < 48; $offset += 7) {
                    foreach (CMS\Services\UserService::getInstance()->getUsers(['orderby' => $column, 'order' => $order, 'limit' => 7, 'offset' => $offset])['users'] as $user) {
                        $lists[$column . ' ' . $order][] = (int) $user->id;
                    }
                }
            }
        }
        echo json_encode($lists);
        PHP);
    $lists = (array) json_decode($output, true);
    T::same(12, count($lists), 'alle Sortierungen geladen', $output);
    foreach ($lists as $name => $list) {
        T::same([count($all), $all], [count($list), (static function (array $list): array { sort($list); return $list; })($list)], $name . ': vollständig, nichts doppelt');
    }
    $members = static fn (array $list): array => array_values(array_diff($list, [1]));
    T::same($members(array_reverse($all)), $members($lists['created_at DESC'] ?? []), 'gleiches Datum: neueste Nummer zuerst');
    T::same($members($all), $members($lists['created_at ASC'] ?? []), 'aufsteigend: kleinste Nummer zuerst');
});

T::run('Wissensdatenbank, Anträge und Regeln: Nummer als letztes Feld', static function () use ($site, $fill, $ids, $time): void {
    $fill('kb_entries', 23, static fn (int $i): array => ['title' => 'Gleich', 'keyword' => 'k' . $i, 'slug' => 'k-' . $i, 'is_active' => 1]);
    $output = $site->runPhp(<<<'PHP'
        $repository = CMS\Services\Knowledgebase\Repository\EntryRepository::instance();
        $ids = [];
        for ($offset = 0; $offset < 25; $offset += 5) {
            foreach ($repository->getEntries(['limit' => 5, 'offset' => $offset]) as $entry) {
                $ids[] = (int) ((array) $entry)['id'];
            }
        }
        echo json_encode($ids);
        PHP);
    T::same(range(1, 23), $ids($output), 'Wissensdatenbank: fünf Seiten, jede Zeile einmal', $output);

    // Die Seiten legen ihre Tabellen beim ersten Aufruf an.
    $jar = (string) $site->login(LiveSite::ADMIN_USER, LiveSite::ADMIN_PASSWORD);
    $site->request('/admin/data-requests', $jar);
    $site->request('/admin/firewall', $jar);
    $fill('privacy_requests', 9, static fn (int $i): array => ['type' => $i % 2 ? 'export' : 'deletion', 'email' => "a{$i}@example.test", 'created_at' => $time]);
    $fill('firewall_rules', 5, static fn (int $i): array => ['rule_type' => 'block_ip', 'value' => '192.0.2.' . $i, 'created_at' => $time]);
    $order = static function (string $path, string $pattern) use ($site, $jar): array {
        preg_match_all($pattern, $site->request($path, $jar)['body'], $m);

        return array_values(array_unique(array_map('intval', $m[1])));
    };
    T::same([9, 7, 5, 3, 1, 8, 6, 4, 2], $order('/admin/data-requests', '/>\s*a(\d)@example\.test/'), 'Auskunft und Löschung: neueste Nummer zuerst');
    T::same([5, 4, 3, 2, 1], $order('/admin/firewall', '/192\.0\.2\.(\d)/'), 'Firewall-Regeln: neueste Nummer zuerst');
});

T::run('Mail-Protokoll, Nachrichten und Downloads: Nummer als letztes Feld', static function () use ($site, $pdo, $fill, $time): void {
    // Verfasser wechseln: ohne die Nummer folgt die Liste je nach Index der Kennung des Absenders.
    $absender = array_map('intval', $pdo->query("SELECT id FROM cms_users WHERE id <> 1 ORDER BY id DESC LIMIT 5")->fetchAll(\PDO::FETCH_COLUMN));
    $pdo->exec('DELETE FROM cms_mail_log');
    $fill('mail_log', 35, static fn (int $i): array => ['recipient' => 'm@example.test', 'subject' => str_repeat('x', $i % 7 * 30) . $i, 'status' => 'sent', 'created_at' => $time]);
    $fill('messages', 23, static fn (int $i): array => ['sender_id' => $absender[$i % 5], 'recipient_id' => 1, 'subject' => (string) $i, 'body' => 'x', 'created_at' => $time]);
    $fill('downloads_items', 23, static fn (int $i): array => ['title' => 'Gleich', 'slug' => 'd-' . (100 - $i), 'status' => 'published']);
    $output = $site->runPhp(<<<'PHP'
        $lists = ['mail' => [], 'inbox' => [], 'downloads' => [], 'manual' => [], 'title' => []];
        for ($page = 1; $page < 5; $page++) {
            array_push($lists['mail'], ...array_column(CMS\Services\MailLogService::getInstance()->getRecent(10, $page)['rows'], 'id'));
        }
        for ($offset = 0; $offset < 25; $offset += 5) {
            array_push($lists['inbox'], ...array_column(CMS\Services\MessageService::getInstance()->getInbox(1, 5, $offset), 'id'));
            foreach (['downloads', 'manual', 'title'] as $sort) {
                array_push($lists[$sort], ...array_column(CMS\Services\Downloads\DownloadRepository::getInstance()->searchItems([], 5, $offset, $sort), 'id'));
            }
        }
        echo json_encode(array_map(static fn (array $list): array => array_map('intval', $list), $lists));
        PHP);
    $lists = (array) json_decode($output, true);
    $down = static function (array $list): array {
        rsort($list);

        return $list;
    };
    T::same([35, $down($lists['mail'] ?? [])], [count(array_unique($lists['mail'] ?? [])), $lists['mail'] ?? null], 'Mail-Protokoll: vier Seiten, neueste Nummer zuerst', $output);
    T::same([23, $down($lists['inbox'] ?? [])], [count(array_unique($lists['inbox'] ?? [])), $lists['inbox'] ?? null], 'Posteingang: fünf Seiten, neueste Nummer zuerst');
    foreach (['downloads', 'manual', 'title'] as $sort) {
        T::same([23, array_reverse($down($lists[$sort] ?? []))], [count(array_unique($lists[$sort] ?? [])), $lists[$sort] ?? null], "Downloads nach {$sort}: jede Zeile einmal, kleinste Nummer zuerst");
    }
});

T::finish();
