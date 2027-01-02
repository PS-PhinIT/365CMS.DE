<?php
declare(strict_types=1);

namespace CMS\Services\ViewAs;

use CMS\Database;
use CMS\Logger;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Protokoll „Als Benutzer ansehen“ (4.5.4): Tabellen `view_as_sessions` und `view_as_requests`.
 *
 * Jeder Aufruf steht im Protokoll, bevor die Seite etwas ausgibt. Danach ist die Verbindung der Anfrage gesperrt; sperrt erst der Router
 * einen Weg, trägt markBlocked() das über eine eigene, kurze Verbindung nach.
 */
final class ViewAsLog
{
    private function __construct()
    {
    }

    /** Sind die Tabellen da (Datenbank-Update auf v35)? */
    public static function ready(): bool
    {
        $db = Database::instance();

        return $db->tableExists($db->getPrefix() . 'view_as_sessions') && $db->tableExists($db->getPrefix() . 'view_as_requests');
    }

    /**
     * Neue Ansicht. Eine noch offene Ansicht desselben Admins endet dabei mit `replaced`; die Zeile des Kontos dient als Sperre, damit zwei
     * Starts zugleich nicht zwei Ansichten ergeben.
     *
     * @param \Closure(): string $check letzte Prüfung unter der Sperre, '' = in Ordnung
     * @return array{id: int, refusal: string, expires_at: string}
     * @throws \Throwable wenn die Datenbank nicht mitmacht
     */
    public static function open(int $adminId, string $adminName, int $targetId, string $reason, int $now, int $seconds, \Closure $check): array
    {
        $db = Database::instance();
        $p = $db->getPrefix();
        $pdo = $db->getPdo();
        $started = date('Y-m-d H:i:s', $now);
        $expires = date('Y-m-d H:i:s', $now + $seconds);
        $pdo->beginTransaction();
        try {
            $db->execute("SELECT id FROM {$p}users WHERE id = ? FOR UPDATE", [$adminId])->fetchAll();
            $refusal = $check();
            if ($refusal !== '') {
                $pdo->rollBack();

                return ['id' => 0, 'refusal' => $refusal, 'expires_at' => ''];
            }
            $db->execute("UPDATE {$p}view_as_sessions SET ended_at = ?, end_reason = 'replaced' WHERE admin_id = ? AND ended_at IS NULL AND expires_at > ?", [$started, $adminId, $started]);
            self::closeExpired($now);
            $db->execute(
                "INSERT INTO {$p}view_as_sessions (admin_id, admin_name, target_id, reason, started_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)",
                [$adminId, mb_substr($adminName, 0, 100), $targetId, $reason, $started, $expires]
            );
            $id = $db->lastInsertId();
            $pdo->commit();

            return ['id' => $id, 'refusal' => '', 'expires_at' => $expires];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return object{admin_id: ?int, target_id: ?int, expires_at: string, ended_at: ?string, end_reason: string}|null */
    public static function find(int $viewId): ?object
    {
        $db = Database::instance();

        return $db->get_row("SELECT admin_id, target_id, expires_at, ended_at, end_reason FROM {$db->getPrefix()}view_as_sessions WHERE id = ? LIMIT 1", [$viewId]);
    }

    public static function close(int $viewId, string $reason): void
    {
        $db = Database::instance();
        $db->execute(
            "UPDATE {$db->getPrefix()}view_as_sessions SET ended_at = ?, end_reason = ? WHERE id = ? AND ended_at IS NULL",
            [date('Y-m-d H:i:s'), mb_substr($reason, 0, 40), $viewId]
        );
    }

    /** Abgelaufene Ansichten, nach denen niemand mehr etwas aufgerufen hat. Endzeit ist der Ablauf. */
    public static function closeExpired(?int $now = null): int
    {
        $db = Database::instance();

        return $db->execute(
            "UPDATE {$db->getPrefix()}view_as_sessions SET ended_at = expires_at, end_reason = 'expired' WHERE ended_at IS NULL AND expires_at <= ?",
            [date('Y-m-d H:i:s', $now ?? time())]
        )->rowCount();
    }

    /**
     * Aufruf eintragen; vor der Sperre und vor jeder Ausgabe.
     *
     * @throws \Throwable wenn der Eintrag nicht gelingt
     */
    public static function request(int $viewId, string $method, string $path, bool $allowed): int
    {
        $db = Database::instance();
        $db->execute(
            "INSERT INTO {$db->getPrefix()}view_as_requests (view_id, requested_at, method, path, result) VALUES (?, ?, ?, ?, ?)",
            [$viewId, date('Y-m-d H:i:s'), substr((string) preg_replace('/[^A-Z]/', '', $method), 0, 10), mb_substr($path, 0, 500, 'UTF-8'), $allowed ? 'allowed' : 'blocked']
        );
        $id = $db->lastInsertId();
        if ($id < 1) {
            throw new \RuntimeException('Der Aufruf steht nicht im Protokoll.');
        }

        return $id;
    }

    /** Ein Aufruf, den erst der Router oder die Datenbanksperre abgelehnt hat. Die Verbindung der Anfrage bleibt dabei lesend. */
    public static function markBlocked(int $requestId): bool
    {
        if ($requestId < 1) {
            return false;
        }
        try {
            $pdo = new \PDO(
                sprintf('mysql:host=%s;dbname=%s;charset=%s', DB_HOST, DB_NAME, DB_CHARSET),
                DB_USER,
                DB_PASS,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
            );
            $pdo->prepare('UPDATE `' . Database::instance()->getPrefix() . "view_as_requests` SET result = 'blocked' WHERE id = ?")->execute([$requestId]);

            return true;
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('view.as')->error('Ein gesperrter Aufruf steht als erlaubt im Protokoll.', ['request_id' => $requestId, 'exception' => $e::class]);

            return false;
        }
    }
}
