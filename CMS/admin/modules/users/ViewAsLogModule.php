<?php
declare(strict_types=1);

/**
 * Protokoll „Als Benutzer ansehen“ (4.5.4): Liste der Ansichten mit Filtern, Einzelansicht mit allen Aufrufen.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Database;
use CMS\Http\ListPagination;
use CMS\Services\DataRetentionService;
use CMS\Services\ViewAs\ViewAsLog;
use CMS\Services\ViewAs\ViewAsPage;
use CMS\Services\ViewAs\ViewAsService;

final class ViewAsLogModule
{
    public const ROUTE = '/admin/view-as-log';
    /** Gründe des Endes; `running` = noch offen und nicht abgelaufen. */
    public const STATES = ['running', 'ended', 'expired', 'replaced', 'disabled', 'rights', 'target', 'session'];
    private const PER_PAGE = 25;
    private const REQUESTS_PER_PAGE = 100;

    private readonly Database $db;
    private readonly string $p;

    public function __construct()
    {
        $this->db = Database::instance();
        $this->p = $this->db->getPrefix();
    }

    /** @return array<string, mixed> */
    public function requestContext(): array
    {
        if (!ViewAsLog::ready()) {
            return ['data' => ['ready' => false]];
        }
        if (!isset($_GET['id'])) {
            return ['data' => $this->listData($_GET)];
        }
        $view = $this->view(self::number($_GET, 'id'));
        if ($view === null) {
            $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => ViewAsPage::text('log.missing')];
            header('Location: ' . self::ROUTE, true, 303);
            exit;
        }

        return [
            'section' => 'detail',
            'view_file' => dirname(__DIR__, 2) . '/views/users/view-as-log-detail.php',
            'page_title' => ViewAsPage::text('log.detail_title', ['{date}' => $view['started']]),
            'data' => $this->detailData($view, $_GET),
        ];
    }

    // ── Liste ────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $query @return array<string, mixed> */
    private function listData(array $query): array
    {
        $filter = [
            'admin' => self::number($query, 'admin'),
            'target' => mb_substr(trim(self::string($query, 'target')), 0, 100),
            'from' => self::date($query, 'from'),
            'to' => self::date($query, 'to'),
            'state' => in_array($query['state'] ?? null, self::STATES, true) ? (string) $query['state'] : '',
            'blocked' => self::string($query, 'blocked') === '1' ? 1 : 0,
        ];
        [$where, $params] = $this->conditions($filter);
        $from = "FROM {$this->p}view_as_sessions s LEFT JOIN {$this->p}users u ON u.id = s.target_id WHERE {$where}";
        $pagination = ListPagination::resolve((int) $this->db->get_var("SELECT COUNT(*) {$from}", $params), ListPagination::page($query['page'] ?? 1), self::PER_PAGE);
        $rows = $this->db->get_results(
            "SELECT s.*, u.username AS target_username, u.display_name AS target_display {$from} ORDER BY s.started_at DESC, s.id DESC LIMIT " . self::PER_PAGE . ' OFFSET ' . (int) $pagination['offset'],
            $params
        );
        $counts = $this->requestCounts(array_map(static fn (object $row): int => (int) $row->id, $rows));
        $admins = [];
        foreach ($this->db->get_results("SELECT admin_id, MAX(admin_name) AS name FROM {$this->p}view_as_sessions WHERE admin_id IS NOT NULL GROUP BY admin_id ORDER BY name") as $row) {
            $admins[(int) $row->admin_id] = (string) $row->name;
        }

        return $this->frame() + [
            'items' => array_map(static fn (object $row): array => self::row($row) + ($counts[(int) $row->id] ?? ['requests' => 0, 'blocked' => 0]), $rows),
            'filter' => $filter,
            'filtered' => array_filter($filter) !== [],
            'admins' => $admins,
            'pagination' => $pagination,
        ];
    }

    /** @param array<string, mixed> $filter @return array{0: string, 1: list<mixed>} */
    private function conditions(array $filter): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($filter['admin'] > 0) {
            $where[] = 's.admin_id = ?';
            $params[] = $filter['admin'];
        }
        if ($filter['target'] !== '') {
            $where[] = '(u.username LIKE ? OR u.display_name LIKE ?)';
            $like = '%' . addcslashes($filter['target'], '\\%_') . '%';
            array_push($params, $like, $like);
        }
        if ($filter['from'] !== '') {
            $where[] = 's.started_at >= ?';
            $params[] = $filter['from'] . ' 00:00:00';
        }
        if ($filter['to'] !== '') {
            $where[] = 's.started_at <= ?';
            $params[] = $filter['to'] . ' 23:59:59';
        }
        // Eine verlassene Ansicht schließt erst der nächste Aufruf oder der Cron; abgelaufen ist sie trotzdem.
        $now = date('Y-m-d H:i:s');
        if ($filter['state'] === 'running') {
            $where[] = 's.ended_at IS NULL AND s.expires_at > ?';
            $params[] = $now;
        } elseif ($filter['state'] === 'expired') {
            $where[] = "((s.ended_at IS NOT NULL AND s.end_reason = 'expired') OR (s.ended_at IS NULL AND s.expires_at <= ?))";
            $params[] = $now;
        } elseif ($filter['state'] !== '') {
            $where[] = 's.ended_at IS NOT NULL AND s.end_reason = ?';
            $params[] = $filter['state'];
        }
        if ($filter['blocked'] === 1) {
            $where[] = "EXISTS (SELECT 1 FROM {$this->p}view_as_requests r WHERE r.view_id = s.id AND r.result = 'blocked')";
        }

        return [implode(' AND ', $where), $params];
    }

    /** @param list<int> $ids @return array<int, array{requests: int, blocked: int}> */
    private function requestCounts(array $ids): array
    {
        $counts = [];
        if ($ids !== []) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            foreach ($this->db->get_results("SELECT view_id, COUNT(*) AS requests, SUM(result = 'blocked') AS blocked FROM {$this->p}view_as_requests WHERE view_id IN ({$marks}) GROUP BY view_id", $ids) as $row) {
                $counts[(int) $row->view_id] = ['requests' => (int) $row->requests, 'blocked' => (int) $row->blocked];
            }
        }

        return $counts;
    }

    // ── Einzelansicht ────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    private function view(int $id): ?array
    {
        $row = $id > 0 ? $this->db->get_row("SELECT s.*, u.username AS target_username, u.display_name AS target_display FROM {$this->p}view_as_sessions s LEFT JOIN {$this->p}users u ON u.id = s.target_id WHERE s.id = ? LIMIT 1", [$id]) : null;

        return $row === null ? null : self::row($row);
    }

    /** @param array<string, mixed> $view @param array<string, mixed> $query @return array<string, mixed> */
    private function detailData(array $view, array $query): array
    {
        $result = in_array($query['result'] ?? null, ['allowed', 'blocked'], true) ? (string) $query['result'] : '';
        $where = 'view_id = ?' . ($result !== '' ? ' AND result = ?' : '');
        $params = $result !== '' ? [$view['id'], $result] : [$view['id']];
        $pagination = ListPagination::resolve((int) $this->db->get_var("SELECT COUNT(*) FROM {$this->p}view_as_requests WHERE {$where}", $params), ListPagination::page($query['page'] ?? 1), self::REQUESTS_PER_PAGE);

        return $this->frame() + [
            'view' => $view + ($this->requestCounts([$view['id']])[$view['id']] ?? ['requests' => 0, 'blocked' => 0]),
            'result' => $result,
            'requests' => array_map(static fn (object $row): array => [
                'time' => self::time((string) $row->requested_at, 'd.m.Y H:i:s'),
                'method' => (string) $row->method,
                'path' => (string) $row->path,
                'result' => (string) $row->result === 'blocked' ? 'blocked' : 'allowed',
            ], $this->db->get_results("SELECT requested_at, method, path, result FROM {$this->p}view_as_requests WHERE {$where} ORDER BY id LIMIT " . self::REQUESTS_PER_PAGE . ' OFFSET ' . (int) $pagination['offset'], $params)),
            'pagination' => $pagination,
        ];
    }

    // ── Gemeinsames ──────────────────────────────────────────────────────────

    /** @return array{ready: bool, enabled: bool, retention_days: int} */
    private function frame(): array
    {
        return [
            'ready' => true,
            'enabled' => ViewAsService::isEnabled(),
            'retention_days' => (int) (DataRetentionService::getInstance()->getRetentionDays()['view_as_sessions'] ?? 180),
        ];
    }

    /** @return array<string, mixed> */
    private static function row(object $row): array
    {
        $ended = $row->ended_at !== null;
        $state = $ended ? (string) $row->end_reason : (strtotime((string) $row->expires_at) > time() ? 'running' : 'expired');
        $name = trim((string) ($row->target_display ?? '')) ?: (string) ($row->target_username ?? '');

        return [
            'id' => (int) $row->id,
            'started' => self::time((string) $row->started_at),
            'ended' => $state === 'running' ? '' : self::time((string) ($row->ended_at ?? $row->expires_at)),
            'state' => in_array($state, self::STATES, true) ? $state : 'ended',
            'admin' => (string) $row->admin_name,
            'target_id' => $name !== '' ? (int) $row->target_id : 0,
            'target' => $name !== '' ? $name : ViewAsPage::text('log.deleted'),
            'reason' => (string) $row->reason !== '' ? (string) $row->reason : ViewAsPage::text('log.no_reason'),
        ];
    }

    private static function time(string $value, string $format = 'd.m.Y H:i'): string
    {
        $time = strtotime($value);

        return $time === false ? '' : date($format, $time);
    }

    /** @param array<string, mixed> $source */
    private static function string(array $source, string $key): string
    {
        return is_string($source[$key] ?? null) ? mb_scrub($source[$key], 'UTF-8') : '';
    }

    /** @param array<string, mixed> $source */
    private static function number(array $source, string $key): int
    {
        return (int) filter_var($source[$key] ?? 0, FILTER_VALIDATE_INT, ['options' => ['default' => 0, 'min_range' => 0]]);
    }

    /** Datum aus `<input type="date">`, '' = keins oder keins, das es gibt. @param array<string, mixed> $source */
    private static function date(array $source, string $key): string
    {
        $value = self::string($source, $key);

        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) === 1 && (int) $m[1] >= 1000 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : '';
    }
}
