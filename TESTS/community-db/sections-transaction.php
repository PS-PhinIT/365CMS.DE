<?php
/**
 * Abschnitt `tx-deadlock` (Audit AP-10.2): Deadlock-Wiederholung von `Transaction::run()` mit zwei echten Verbindungen.
 *
 * Zwei Worker sperren dieselben zwei Zeilen in umgekehrter Reihenfolge und warten im ersten Versuch aufeinander; der Server
 * erkennt den Deadlock und rollt genau eine Transaktion zurück. Erwartet: beide Aufrufe gelingen, der unterlegene genau im
 * zweiten Versuch; die Protokollzeile seines ersten Versuchs ist mit zurückgerollt (nichts aus dem abgebrochenen Versuch bleibt
 * stehen), beide Erhöhungen sind genau einmal gebucht, keine Verbindung bleibt in einer Transaktion. Dasselbe mit der zweiten
 * Sperre in einer inneren `Transaction::run()` (Savepoint): Der Server bricht bei einem Deadlock die ganze Transaktion ab, nicht
 * nur den Savepoint; die innere Ebene wiederholt deshalb nicht, die äußere wiederholt den ganzen Ablauf.
 *
 * Geladen von `run.php` (nutzt `cdbSection()`, `cdbSpawn()`, `cdbFinish()`, `cdbDeadlocks()`); Worker-Aktion `tx.cross` in
 * `actions-transaction.php`.
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

cdbSection('tx-deadlock', 'tx-deadlock: erzwungener Deadlock zweier Verbindungen, Transaction::run wiederholt den unterlegenen Ablauf vollständig (auch mit Savepoint)', static function (): void {
    foreach (['flach' => false, 'mit Savepoint (innere Ebene)' => true] as $kind => $nested) {
        $db = MariaDbTestDatabase::create();
        $pdo = $db->getPdo();
        $pdo->exec('CREATE TABLE cdb_tx (id INT UNSIGNED NOT NULL PRIMARY KEY, v INT NOT NULL) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE cdb_tx_log (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, worker VARCHAR(255) NOT NULL, attempt INT NOT NULL) ENGINE=InnoDB');
        $pdo->exec('INSERT INTO cdb_tx (id, v) VALUES (1, 0), (2, 0)');
        $sync = sys_get_temp_dir() . '/cms-tx-' . getmypid() . '-' . bin2hex(random_bytes(3));
        $a = $sync . '-a';
        $b = $sync . '-b';
        $before = cdbDeadlocks();
        $results = cdbFinish(cdbSpawn($db, [
            ['action' => 'tx.cross', 'args' => ['first' => 1, 'second' => 2, 'mine' => $a, 'other' => $b, 'nested' => $nested], 'lockTimeout' => 20],
            ['action' => 'tx.cross', 'args' => ['first' => 2, 'second' => 1, 'mine' => $b, 'other' => $a, 'nested' => $nested], 'lockTimeout' => 20],
        ]));
        @unlink($a);
        @unlink($b);
        $deadlocks = cdbDeadlocks() - $before;
        T::same([[true, false], [true, false]], array_map(static fn (array $r): array => [!empty($r['result']['success']), (bool) ($r['in_transaction'] ?? true)], $results), "{$kind}: beide Aufrufe gelingen, keine Verbindung bleibt in einer Transaktion", json_encode(array_map(static fn (array $r): string => (string) ($r['exception'] ?? $r['stderr'] ?? ''), $results)));
        $attempts = array_map(static fn (array $r): int => (int) ($r['result']['attempts'] ?? 0), $results);
        sort($attempts);
        T::same([1, 2], $attempts, "{$kind}: genau einer verliert den Deadlock und gelingt im zweiten Versuch");
        T::check($deadlocks >= 1, "{$kind}: der Server meldet den Deadlock (Zähler des Servers)", (string) $deadlocks);
        T::same(['1' => 1, '2' => 1], array_map('intval', $pdo->query('SELECT id, v FROM cdb_tx ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR)), "{$kind}: beide Erhöhungen genau einmal gebucht");
        $log = $pdo->query('SELECT attempt FROM cdb_tx_log ORDER BY attempt')->fetchAll(\PDO::FETCH_COLUMN);
        T::same([1, 2], array_map('intval', $log), "{$kind}: vom abgebrochenen ersten Versuch bleibt keine Zeile stehen (eine Zeile je erfolgreichem Ablauf)");
        $db->dispose();
    }
});
