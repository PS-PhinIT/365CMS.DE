<?php
/**
 * Einsendungen der Upload-Seite (4.5.2): lesen, übernehmen, ablehnen und löschen. Grundlage für den Eingang in der Verwaltung.
 *
 * Dateien liegen unter `private/public-uploads/<Vorgangsnummer klein>/<Zufallsname>`. Ein leerer `stored_name` heißt: Die Datei liegt nicht mehr
 * im Eingang (übernommen oder gelöscht). Rechte prüft der Aufrufer (`uploads.inbox`, beim Übernehmen dazu das Recht des Ziels).
 *
 * @package CMSv2\Core\Services\PublicUpload
 */

declare(strict_types=1);

namespace CMS\Services\PublicUpload;

use CMS\Database;
use CMS\Hooks;
use CMS\Services\Content\ContentLock;
use CMS\Services\PrivateStorageService;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

final class UploadRepository
{
    public const AREA = 'public-uploads';
    public const SUBMISSIONS = 'upload_submissions';
    public const FILES = 'upload_files';

    public const NEW = 'new';
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';
    public const STATUSES = [self::NEW, self::ACCEPTED, self::REJECTED];

    public const SCAN_RESULTS = ['unchecked', 'clean', 'infected', 'pending', 'error'];
    public const SCAN_FILTER = 'cms_public_upload_scan';

    /** Liegt im Ordner, bis die Einsendung in der Datenbank steht. Nur solche Ordner räumt cleanupOrphans() weg. */
    public const PENDING_MARK = '.pending';
    private const ORPHAN_AFTER = 86400;
    private const BLOCK = 200;
    private const DUE_DELETE = '(status = ? AND created_at < ?) OR (status = ? AND handled_at < ?)';
    private const DUE_CLEAR = 'status = ? AND handled_at < ? AND (user_id IS NOT NULL OR sender_name IS NOT NULL OR sender_email IS NOT NULL OR message IS NOT NULL)';

    private static ?self $instance = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self(Database::instance());
    }

    public function __construct(private readonly Database $db)
    {
    }

    // ── Lesen ──────────────────────────────────────────────────────────────

    /**
     * Neueste zuerst, je Zeile dazu `file_count`, `total_bytes`, `invitation_label` und `user_name` (Anzeigename des Kontos).
     *
     * @param array{status?: string, access_mode?: string, invitation_id?: int, search?: string} $filter unbekannter Status oder Zugang = alle; Suche in Nummer, Name, E-Mail und Dateiname
     * @return list<array<string, mixed>>
     */
    public function list(array $filter = [], int $limit = 50, int $offset = 0): array
    {
        [$where, $params] = $this->where($filter);

        return $this->rows(
            "SELECT s.*, i.label AS invitation_label, u.display_name AS user_name,
                    (SELECT COUNT(*) FROM {$this->files()} f WHERE f.submission_id = s.id) AS file_count,
                    (SELECT COALESCE(SUM(f.size_bytes), 0) FROM {$this->files()} f WHERE f.submission_id = s.id) AS total_bytes
               FROM {$this->submissions()} s LEFT JOIN {$this->db->getPrefix()}upload_invitations i ON i.id = s.invitation_id
                    LEFT JOIN {$this->db->getPrefix()}users u ON u.id = s.user_id
              WHERE {$where} ORDER BY s.id DESC LIMIT " . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset),
            $params
        );
    }

    /** @param array{status?: string, access_mode?: string, invitation_id?: int, search?: string} $filter */
    public function count(array $filter = []): int
    {
        [$where, $params] = $this->where($filter);

        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->submissions()} s WHERE {$where}", $params);
    }

    /** @return array<string, int> Zahl der Einsendungen je Status, auch 0 */
    public function statusCounts(): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->rows("SELECT status, COUNT(*) AS total FROM {$this->submissions()} GROUP BY status") as $row) {
            $counts[(string) $row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    /** @return array<string, mixed>|null mit `files`, `invitation_label`, `user_name` und `handled_by_name` */
    public function find(int $id): ?array
    {
        $row = $this->rows(
            "SELECT s.*, i.label AS invitation_label, u.display_name AS user_name, h.display_name AS handled_by_name
               FROM {$this->submissions()} s LEFT JOIN {$this->db->getPrefix()}upload_invitations i ON i.id = s.invitation_id
                    LEFT JOIN {$this->db->getPrefix()}users u ON u.id = s.user_id LEFT JOIN {$this->db->getPrefix()}users h ON h.id = s.handled_by
              WHERE s.id = ?",
            [$id]
        )[0] ?? null;

        return $row === null ? null : $row + ['files' => $this->filesOf($id)];
    }

    /** @return list<array<string, mixed>> */
    public function filesOf(int $submissionId): array
    {
        return $this->rows("SELECT * FROM {$this->files()} WHERE submission_id = ? ORDER BY id", [$submissionId]);
    }

    /**
     * Dateien mehrerer Einsendungen mit einer Abfrage.
     *
     * @param list<int> $submissionIds
     * @return array<int, list<array<string, mixed>>> nach Nummer der Einsendung
     */
    public function filesOfMany(array $submissionIds): array
    {
        $files = array_fill_keys($submissionIds, []);
        if ($submissionIds !== []) {
            $marks = implode(', ', array_fill(0, count($submissionIds), '?'));
            foreach ($this->rows("SELECT * FROM {$this->files()} WHERE submission_id IN ({$marks}) ORDER BY id", $submissionIds) as $row) {
                $files[(int) $row['submission_id']][] = $row;
            }
        }

        return $files;
    }

    /** @return array<string, mixed>|null Datei mit `reference` und `status` der Einsendung */
    public function file(int $fileId): ?array
    {
        return $this->rows("SELECT f.*, s.reference, s.status FROM {$this->files()} f INNER JOIN {$this->submissions()} s ON s.id = f.submission_id WHERE f.id = ?", [$fileId])[0] ?? null;
    }

    /**
     * Pfad der Datei im Eingang; null, wenn sie dort nicht mehr liegt.
     *
     * @param array<string, mixed> $file Zeile aus file()
     */
    public function path(array $file): ?string
    {
        $stored = (string) ($file['stored_name'] ?? '');

        return preg_match('/^[0-9a-f]{32}$/D', $stored) === 1
            ? PrivateStorageService::getInstance()->resolve(self::AREA, self::folder((string) $file['reference']) . '/' . $stored)
            : null;
    }

    /** Belegter Speicher des Eingangs in Byte, ohne laufende Uploads. */
    public function inboxBytes(): int
    {
        return (int) $this->db->get_var("SELECT COALESCE(SUM(size_bytes), 0) FROM {$this->files()} WHERE stored_name <> ''");
    }

    // ── Prüfung auf Schadsoftware ──────────────────────────────────────────

    /** Prüft ein Plugin die Dateien? Ohne zeigt der Eingang einen Hinweis. */
    public static function scannerActive(): bool
    {
        return Hooks::getCallbacks(self::SCAN_FILTER) !== [];
    }

    /** Mit Prüfung nur sauber geprüfte Dateien, ohne alles außer bekannten Funden. */
    public static function mayAdopt(string $scanResult): bool
    {
        return self::scannerActive() ? $scanResult === 'clean' : $scanResult !== 'infected';
    }

    /** Alle Dateien im Eingang dieser Einsendung prüfen und das Ergebnis speichern; auch für „Erneut prüfen“. */
    public function scan(int $submissionId): void
    {
        if (!self::scannerActive()) {
            return;
        }
        foreach ($this->filesOf($submissionId) as $row) {
            $file = $this->file((int) $row['id']);
            $path = $file === null ? null : $this->path($file);
            if ($path === null) {
                continue;
            }
            try {
                $result = Hooks::applyFilters(self::SCAN_FILTER, 'unchecked', $path, [
                    'file_id' => (int) $file['id'],
                    'name' => (string) $file['original_name'],
                    'mime' => (string) $file['mime'],
                    'size' => (int) $file['size_bytes'],
                    'sha256' => (string) $file['sha256'],
                ]);
            } catch (\Throwable $e) {
                error_log('Upload-Seite: Dateiprüfung gescheitert (' . $e::class . ')');
                $result = 'error';
            }
            $this->setScanResult((int) $file['id'], is_string($result) ? $result : 'error');
        }
    }

    /** Für Plugins, die erst später antworten (`pending`). Unbekannte Werte gelten als `error`. */
    public function setScanResult(int $fileId, string $result): void
    {
        $this->db->execute("UPDATE {$this->files()} SET scan_result = ? WHERE id = ?", [in_array($result, self::SCAN_RESULTS, true) ? $result : 'error', $fileId]);
    }

    // ── Bearbeiten ─────────────────────────────────────────────────────────

    /**
     * Eine Datei übernehmen. `$store` legt sie am Ziel ab und läuft unter einer Sperre je Einsendung höchstens einmal mit Erfolg. Danach verschwindet
     * die Datei aus dem Eingang. Ist keine mehr übrig, gilt die Einsendung als übernommen.
     *
     * @param \Closure(string, array<string, mixed>): (array{type: string, ref: string}|WP_Error) $store Pfad und Zeile der Datei; muss die Datei kopieren oder verschieben
     * @return array{type: string, ref: string, already: bool}|WP_Error `already`: war schon übernommen; Fehler `upload_gone`, `upload_scan`, `upload_busy` oder der von `$store`
     */
    public function adopt(int $fileId, int $userId, \Closure $store): array|WP_Error
    {
        $file = $this->file($fileId);
        if ($file === null) {
            return self::error('gone');
        }

        return ContentLock::run(self::lockKey((int) $file['submission_id']), function () use ($fileId, $userId, $store): array|WP_Error {
            $file = $this->file($fileId);
            if ($file !== null && (string) $file['target_type'] !== '') {
                return ['type' => (string) $file['target_type'], 'ref' => (string) $file['target_ref'], 'already' => true];
            }
            $path = $file === null ? null : $this->path($file);
            if ($path === null) {
                return self::error('gone');
            }
            if (!self::mayAdopt((string) $file['scan_result'])) {
                return self::error('scan');
            }
            $target = $store($path, $file);
            if ($target instanceof WP_Error) {
                return $target;
            }
            // Vermerk und Status zusammen: Ein Abbruch dazwischen ließe eine fertig übernommene Einsendung offen stehen.
            $pdo = $this->db->getPdo();
            $own = !$pdo->inTransaction() && $pdo->beginTransaction();
            try {
                $this->db->execute("UPDATE {$this->files()} SET target_type = ?, target_ref = ?, stored_name = '' WHERE id = ?", [mb_substr($target['type'], 0, 20), mb_substr($target['ref'], 0, 500), $fileId]);
                $finished = $this->settle((int) $file['submission_id'], $userId, false);
                if ($own) {
                    $pdo->commit();
                }
            } catch (\Throwable $e) {
                if ($own && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            if (is_file($path)) {
                @unlink($path);
            }
            if ($finished) {
                self::removeFolder((string) $file['reference']);
            }

            return ['type' => $target['type'], 'ref' => $target['ref'], 'already' => false];
        }, static fn (): WP_Error => self::error('busy'));
    }

    /** Ablehnen: löscht die Dateien im Eingang. Sind einzelne Dateien schon übernommen, gilt die Einsendung als übernommen. */
    public function reject(int $submissionId, int $userId): bool|WP_Error
    {
        return ContentLock::run(self::lockKey($submissionId), function () use ($submissionId, $userId): bool|WP_Error {
            $submission = $this->find($submissionId);
            if ($submission === null || $submission['status'] !== self::NEW) {
                return self::error('gone');
            }
            $this->db->execute("UPDATE {$this->files()} SET stored_name = '' WHERE submission_id = ?", [$submissionId]);
            $this->settle($submissionId, $userId, true);
            self::removeFolder((string) $submission['reference']);

            return true;
        }, static fn (): WP_Error => self::error('busy'));
    }

    /** Einsendung samt Dateien und Zeilen löschen. */
    public function delete(int $submissionId): bool
    {
        $reference = (string) $this->db->get_var("SELECT reference FROM {$this->submissions()} WHERE id = ?", [$submissionId]);
        if ($reference === '') {
            return false;
        }

        return ContentLock::run(self::lockKey($submissionId), function () use ($submissionId, $reference): bool {
            // Erst die Dateien: Bricht der Lauf ab, findet der nächste die Zeile noch.
            if (!self::removeFolder($reference)) {
                return false;
            }
            $this->db->execute("DELETE FROM {$this->files()} WHERE submission_id = ?", [$submissionId]);
            $this->db->execute("DELETE FROM {$this->submissions()} WHERE id = ?", [$submissionId]);

            return true;
        }, static fn (): bool => false);
    }

    /** @return bool true, wenn die Einsendung fertig ist; der Ordner gehört danach gelöscht */
    private function settle(int $submissionId, int $userId, bool $closed): bool
    {
        $files = $this->filesOf($submissionId);
        $open = array_filter($files, static fn (array $file): bool => $file['stored_name'] !== '');
        if ($open !== [] && !$closed) {
            return false;
        }
        $adopted = array_filter($files, static fn (array $file): bool => (string) $file['target_type'] !== '') !== [];
        $now = date('Y-m-d H:i:s');
        $this->db->execute(
            "UPDATE {$this->submissions()} SET status = ?, handled_by = ?, handled_at = ?, updated_at = ? WHERE id = ? AND status = ?",
            [$adopted ? self::ACCEPTED : self::REJECTED, $userId > 0 ? $userId : null, $now, $now, $submissionId, self::NEW]
        );

        return true;
    }

    // ── Datenschutz und Aufräumen ──────────────────────────────────────────

    /**
     * Angaben einer Person entfernen. Einsendungen ohne übernommene Datei verschwinden samt Dateien, übernommene verlieren Konto, Name, E-Mail und
     * Nachricht; ihre noch nicht übernommenen Dateien werden gelöscht. Einladungen verlieren Ersteller und E-Mail.
     *
     * @return int betroffene Einsendungen
     */
    public function erasePerson(int $userId, string $email): int
    {
        $email = trim($email);
        $conditions = [];
        $params = [];
        if ($userId > 0) {
            $conditions[] = 'user_id = ?';
            $params[] = $userId;
        }
        if ($email !== '') {
            $conditions[] = 'sender_email = ?';
            $params[] = $email;
        }
        if ($conditions === [] || !$this->ready()) {
            return 0;
        }
        $ids = $this->db->get_col("SELECT id FROM {$this->submissions()} WHERE " . implode(' OR ', $conditions), $params) ?: [];
        foreach ($ids as $id) {
            $this->erase((int) $id);
        }
        $invitations = $this->db->getPrefix() . 'upload_invitations';
        if ($userId > 0) {
            $this->db->execute("UPDATE {$invitations} SET created_by = NULL WHERE created_by = ?", [$userId]);
        }
        if ($email !== '') {
            $this->db->execute("UPDATE {$invitations} SET email = NULL WHERE email = ?", [$email]);
        }

        return count($ids);
    }

    /** Einsendungen von Konten, die es nicht mehr gibt (Tageslauf). */
    public function eraseRemovedAccounts(): int
    {
        if (!$this->ready()) {
            return 0;
        }
        $ids = $this->db->get_col("SELECT s.id FROM {$this->submissions()} s LEFT JOIN {$this->db->getPrefix()}users u ON u.id = s.user_id WHERE s.user_id IS NOT NULL AND u.id IS NULL") ?: [];
        foreach ($ids as $id) {
            $this->erase((int) $id);
        }

        return count($ids);
    }

    private function erase(int $submissionId): void
    {
        $adopted = (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->files()} WHERE submission_id = ? AND target_type IS NOT NULL", [$submissionId]) > 0;
        if (!$adopted) {
            $this->delete($submissionId);

            return;
        }
        $this->reject($submissionId, 0);
        $this->db->execute("UPDATE {$this->submissions()} SET user_id = NULL, sender_name = NULL, sender_email = NULL, message = NULL, updated_at = ? WHERE id = ?", [date('Y-m-d H:i:s'), $submissionId]);
    }

    /** Zeilen, die die Aufbewahrungsfrist überschritten haben. */
    public function countDue(int $days): int
    {
        if ($days < 1 || !$this->ready()) {
            return 0;
        }
        $cutoff = self::cutoff($days);

        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->submissions()} WHERE " . self::DUE_DELETE, [self::NEW, $cutoff, self::REJECTED, $cutoff])
            + (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->submissions()} WHERE " . self::DUE_CLEAR, [self::ACCEPTED, $cutoff])
            + (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->db->getPrefix()}upload_invitations i WHERE " . $this->dueInvitation(), [$cutoff, $cutoff]);
    }

    /**
     * Nicht bearbeitete Einsendungen samt Dateien und abgelehnte Einträge löschen, bei übernommenen die Angaben zur Person leeren, abgelaufene
     * Einladungen löschen oder, solange Einsendungen auf sie verweisen, ihre E-Mail leeren.
     */
    public function prune(int $days): int
    {
        if ($days < 1 || !$this->ready()) {
            return 0;
        }
        $cutoff = self::cutoff($days);
        $done = 0;
        $last = 0;
        do {
            $ids = $this->db->get_col("SELECT id FROM {$this->submissions()} WHERE id > ? AND (" . self::DUE_DELETE . ') ORDER BY id LIMIT ' . self::BLOCK, [$last, self::NEW, $cutoff, self::REJECTED, $cutoff]) ?: [];
            foreach ($ids as $id) {
                $last = (int) $id;
                $done += $this->delete($last) ? 1 : 0;
            }
        } while (count($ids) === self::BLOCK);

        $now = date('Y-m-d H:i:s');
        $done += $this->db->execute("UPDATE {$this->submissions()} SET user_id = NULL, sender_name = NULL, sender_email = NULL, message = NULL, updated_at = ? WHERE " . self::DUE_CLEAR, [$now, self::ACCEPTED, $cutoff])->rowCount();
        $invitations = $this->db->getPrefix() . 'upload_invitations';
        $unused = "NOT EXISTS (SELECT 1 FROM {$this->submissions()} s WHERE s.invitation_id = {$invitations}.id)";
        $done += $this->db->execute("DELETE FROM {$invitations} WHERE (expires_at < ? OR revoked_at < ?) AND {$unused}", [$cutoff, $cutoff])->rowCount();
        $done += $this->db->execute("UPDATE {$invitations} SET email = NULL, updated_at = ? WHERE (expires_at < ? OR revoked_at < ?) AND email IS NOT NULL", [$now, $cutoff, $cutoff])->rowCount();

        return $done;
    }

    private function dueInvitation(): string
    {
        return "(i.expires_at < ? OR i.revoked_at < ?) AND (i.email IS NOT NULL OR NOT EXISTS (SELECT 1 FROM {$this->submissions()} s WHERE s.invitation_id = i.id))";
    }

    /** Ordner abgebrochener Abschlüsse löschen: noch markiert, älter als 24 Stunden und ohne Zeile. */
    public function cleanupOrphans(?int $now = null): int
    {
        $base = PrivateStorageService::getInstance()->root() . self::AREA . DIRECTORY_SEPARATOR;
        $before = ($now ?? time()) - self::ORPHAN_AFTER;
        $removed = 0;
        foreach (is_dir($base) ? (glob($base . '*' . DIRECTORY_SEPARATOR . self::PENDING_MARK) ?: []) : [] as $mark) {
            if ((int) @filemtime($mark) >= $before) {
                continue;
            }
            $reference = strtoupper(basename(dirname($mark)));
            if ((int) $this->db->get_var("SELECT COUNT(*) FROM {$this->submissions()} WHERE reference = ?", [$reference]) > 0) {
                @unlink($mark);
                continue;
            }
            $removed += self::removeFolder($reference) ? 1 : 0;
        }

        return $removed;
    }

    // ── Hilfen ─────────────────────────────────────────────────────────────

    public static function folder(string $reference): string
    {
        return strtolower($reference);
    }

    /** @return bool false, wenn eine Datei stehen blieb */
    public static function removeFolder(string $reference): bool
    {
        if (preg_match('/^[A-Za-z0-9]{12}$/D', $reference) !== 1) {
            return false;
        }
        $path = PrivateStorageService::getInstance()->root() . self::AREA . DIRECTORY_SEPARATOR . self::folder($reference);
        if (!is_dir($path) || is_link($path)) {
            return !is_link($path);
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $name) {
            @unlink($path . DIRECTORY_SEPARATOR . $name);
        }

        return @rmdir($path);
    }

    /** Sind die Tabellen da (Datenbank-Update ausgeführt)? */
    public function ready(): bool
    {
        return $this->db->tableExists($this->files());
    }

    /**
     * @param array<string, mixed> $filter
     * @return array{string, list<mixed>}
     */
    private function where(array $filter): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (in_array($filter['status'] ?? null, self::STATUSES, true)) {
            $where[] = 's.status = ?';
            $params[] = $filter['status'];
        }
        if (in_array($filter['access_mode'] ?? null, PublicUploadSettings::ACCESS_MODES, true)) {
            $where[] = 's.access_mode = ?';
            $params[] = $filter['access_mode'];
        }
        if ((int) ($filter['invitation_id'] ?? 0) > 0) {
            $where[] = 's.invitation_id = ?';
            $params[] = (int) $filter['invitation_id'];
        }
        $search = trim((string) ($filter['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where[] = "(s.reference LIKE ? OR s.sender_name LIKE ? OR s.sender_email LIKE ? OR EXISTS (SELECT 1 FROM {$this->files()} x WHERE x.submission_id = s.id AND x.original_name LIKE ?))";
            array_push($params, $like, $like, $like, $like);
        }

        return [implode(' AND ', $where), $params];
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params = []): array
    {
        return array_map(static fn (object $row): array => (array) $row, $this->db->get_results($sql, $params) ?: []);
    }

    private function submissions(): string
    {
        return $this->db->getPrefix() . self::SUBMISSIONS;
    }

    private function files(): string
    {
        return $this->db->getPrefix() . self::FILES;
    }

    private static function lockKey(int $submissionId): string
    {
        return 'upload:' . $submissionId;
    }

    private static function cutoff(int $days): string
    {
        return date('Y-m-d H:i:s', time() - $days * 86400);
    }

    private static function error(string $code): WP_Error
    {
        return new WP_Error('upload_' . $code, UploadText::t('public_upload.error.' . $code));
    }
}
