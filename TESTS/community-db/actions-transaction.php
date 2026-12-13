<?php
/**
 * Worker-Aktionen des Abschnitts `tx-deadlock` (Audit AP-10.2, `sections-transaction.php`): ein erzwungener Deadlock zwischen zwei
 * Verbindungen, die `Transaction::run()` in umgekehrter Reihenfolge Zeilen sperren lassen. Geladen von `worker.php`; sieht `$db`
 * und `$job`.
 *
 * `tx.cross` (args: `first`, `second`, `mine`, `other`, `nested`): Transaktion über `Transaction::run()`; jeder Versuch schreibt
 * eine Protokollzeile (`cdb_tx_log`, Versuchsnummer), sperrt `first` per `FOR UPDATE` und wartet im ersten Versuch, bis der
 * andere Worker seine erste Zeile ebenfalls hält (Dateien `mine`/`other`). Danach erhöht er `second`; mit `nested` geschieht
 * das in einer inneren `Transaction::run()` (Savepoint). Ergebnis: Zahl der Versuche.
 *
 * @package CMSv2\Core\Services\Community
 */

declare(strict_types=1);

use CMS\Services\Community\Support\Transaction;

return [
    'tx.cross' => static function (array $args) use ($db): array {
        $attempts = 0;
        $pdo = $db->getPdo();
        Transaction::run($db, static function () use ($db, $pdo, $args, &$attempts): void {
            $attempts++;
            $db->execute('INSERT INTO cdb_tx_log (worker, attempt) VALUES (?, ?)', [(string) $args['mine'], $attempts]);
            $db->execute('SELECT v FROM cdb_tx WHERE id = ? FOR UPDATE', [(int) $args['first']])->fetchAll();
            if ($attempts === 1) {
                touch((string) $args['mine']);
                $deadline = microtime(true) + 10;
                while (!is_file((string) $args['other']) && microtime(true) < $deadline) {
                    usleep(1000);
                }
                usleep(100000);
            }
            $second = static fn () => $db->execute('UPDATE cdb_tx SET v = v + 1 WHERE id = ?', [(int) $args['second']]);
            !empty($args['nested']) ? Transaction::run($db, $second) : $second();
        });

        return ['success' => true, 'attempts' => $attempts, 'in_transaction' => $pdo->inTransaction()];
    },
];
