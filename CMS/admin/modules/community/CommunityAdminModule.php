<?php
declare(strict_types=1);

/**
 * Community – Admin-Modul (4.2.0, PR #3): Übersicht, Freigaben, Meldungen, Sperren, Moderationsprotokoll, Themen, Ränge, Einstellungen.
 *
 * Reine Oberfläche: Jede Entscheidung trifft ein Dienst unter `CMS\Services\Community\Service\` (Rechte über `CommunityAccess`,
 * Pflichtgrund, Moderationsprotokoll, Hooks). Dieses Modul liest, bereitet auf und reicht Eingaben unverändert weiter.
 * Struktur (Kategorien/Foren) und Rechte-Matrix folgen im zweiten Teil von PR #3.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Database;
use CMS\Http\BulkAction;
use CMS\Services\Community\Repository\CategoryRepository;
use CMS\Services\Community\Repository\ForumRepository;
use CMS\Services\Community\Repository\TopicRepository;
use CMS\Services\Community\Service\BanService;
use CMS\Services\Community\Service\ModerationService;
use CMS\Services\Community\Service\RankService;
use CMS\Services\Community\Service\ReportService;
use CMS\Services\Community\Support\Codes;
use CMS\Services\Community\Support\Cursor;
use CMS\Services\Community\Service\CommunityAccess;
use CMS\Services\Community\Support\I18n;
use CMS\Services\Community\Support\Slugger;
use CMS\Services\Community\CommunityPrivacy;
use CMS\Services\Community\Support\Settings;
use CMS\Services\Community\Support\RecountHint;

final class CommunityAdminModule
{
    /** Bereich => [Seitenpfad, Titel, Capabilities (eine genügt)]. */
    public const SECTIONS = [
        'overview' => ['/admin/community', 'Community', ['community.moderate', 'community.manage']],
        'queue' => ['/admin/community-queue', 'Freigaben', ['community.moderate']],
        'reports' => ['/admin/community-reports', 'Meldungen', ['community.moderate']],
        'topics' => ['/admin/community-topics', 'Themen', ['community.moderate']],
        'sanctions' => ['/admin/community-sanctions', 'Sperren', ['community.moderate']],
        'log' => ['/admin/community-log', 'Moderationsprotokoll', ['community.moderate']],
        'structure' => ['/admin/community-structure', 'Struktur', ['community.manage']],
        'permissions' => ['/admin/community-permissions', 'Rechte', ['community.manage']],
        'ranks' => ['/admin/community-ranks', 'Ränge', ['community.manage']],
        'settings' => ['/admin/community-settings', 'Community-Einstellungen', ['community.manage']],
    ];

    public const PER_PAGE = 25;

    /** Höchste Verschachtelung der Foren (Ebenen; ein Forum der Tiefe 2 hat zwei Elternforen). */
    public const MAX_FORUM_DEPTH = 3;

    /** Aktionen, die `community.manage` verlangen (die Einstiegslogik prüft das je POST). */
    public const MANAGE_ACTIONS = ['save_settings', 'save_rank', 'delete_rank', 'bulk_ranks', 'save_category', 'save_forum', 'move', 'reorder', 'delete_category', 'delete_forum', 'save_permissions', 'export_download', 'export_delete', 'dismiss_recount_hint'];

    /** Zeitangaben der Sperre: Auswahl in Tagen (0 = dauerhaft, nur mit `community.ban`, der Dienst prüft das). */
    public const BAN_DAYS = [1, 3, 7, 14, 30, 90, 365, 0];

    public function __construct(private readonly string $section = 'overview')
    {
    }

    /** @param array<string, scalar|null> $params */
    public static function url(string $section, array $params = []): string
    {
        $path = self::SECTIONS[$section][0] ?? '/admin/community';
        $params = array_filter($params, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== 0);

        return $path . ($params !== [] ? '?' . http_build_query($params) : '');
    }

    /** Meldungstext zu einem Fehlercode eines Dienstes. */
    public static function errorText(mixed $code): string
    {
        $code = is_string($code) ? $code : 'db_error';
        $key = Codes::errorKey($code);
        $text = I18n::t($key);

        return $text !== '' && $text !== $key ? $text : I18n::t('community.admin.msg.action_failed', ['code' => $code]);
    }

    /** Übersetzter Titel eines Bereichs (Übersicht: „Community“ in allen Sprachen). */
    public static function sectionTitle(string $section): string
    {
        $title = (string) (self::SECTIONS[$section][1] ?? '');
        if ($section === 'overview' || $title === '') {
            return $title;
        }
        $key = 'community.admin.section.' . $section;
        $text = I18n::t($key);

        return $text !== '' && $text !== $key ? $text : $title;
    }

    public static function date(mixed $utc): string
    {
        return is_string($utc) && $utc !== '' ? I18n::date($utc, 'd.m.Y H:i') : '–';
    }

    // ── Daten ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function getData(int $userId, array $query): array
    {
        return match ($this->section) {
            'queue' => $this->queueData($userId, $query),
            'reports' => $this->reportsData($userId, $query),
            'topics' => $this->topicsData($query),
            'sanctions' => $this->sanctionsData($userId, $query),
            'log' => $this->logData($userId, $query),
            'structure' => $this->structureData(),
            'permissions' => $this->permissionsData($query),
            'ranks' => ['ranks' => RankService::instance()->all(), 'bulk' => self::bulkAction('ranks')],
            'settings' => $this->settingsData(),
            default => $this->overviewData($userId),
        };
    }

    /** @return array<string, mixed> */
    private function overviewData(int $userId): array
    {
        $queue = ModerationService::instance()->queueSummary($userId);
        $db = Database::instance();
        $count = static function (string $table, string $where = '1=1') use ($db): int {
            try {
                return (int) ($db->get_var('SELECT COUNT(*) FROM ' . $db->getPrefix() . $table . ' WHERE ' . $where) ?? 0);
            } catch (\Throwable) {
                return 0;
            }
        };
        $forumCount = $count('community_forums');
        $categoryCount = $count('community_categories');
        $settings = Settings::getInstance();
        // Themen und Beiträge aus den Zählern der Foren (Semantik S1, CounterBook: veröffentlicht in veröffentlichten Themen) statt
        // einer Zählung über alle Beiträge (42X-02-B2: rund 494.000 Lesezugriffe bei 500.000 Beiträgen); eine Abfrage über die Foren.
        try {
            $sums = $db->get_row('SELECT COALESCE(SUM(topic_count), 0) AS topics, COALESCE(SUM(post_count), 0) AS posts FROM ' . $db->getPrefix() . 'community_forums');
        } catch (\Throwable) {
            $sums = null;
        }

        return [
            'queue' => ['count' => (int) ($queue['count'] ?? 0), 'oldest_at' => $queue['oldest_at'] ?? null, 'ok' => !empty($queue['success'])],
            'reports' => ReportService::instance()->countOpen($userId),
            'stats' => [
                'forums' => $forumCount,
                'topics' => (int) ($sums->topics ?? 0),
                'posts' => (int) ($sums->posts ?? 0),
                'bans' => $count('community_bans', 'lifted_at IS NULL AND (ends_at IS NULL OR ends_at > UTC_TIMESTAMP())'),
            ],
            'checklist' => [
                ['ok' => $categoryCount > 0, 'text' => I18n::t('community.admin.checklist.category'), 'link' => '/admin/community-structure'],
                ['ok' => $forumCount > 0, 'text' => I18n::t('community.admin.checklist.forum'), 'link' => '/admin/community-structure'],
                ['ok' => $settings->bool('guests_can_read'), 'text' => I18n::t('community.admin.checklist.guests'), 'link' => '/admin/community-settings'],
                ['ok' => $settings->bool('require_verified_email'), 'text' => I18n::t('community.admin.checklist.verified'), 'link' => '/admin/community-settings'],
            ],
            'base_path' => '/' . $settings->string('base_path'),
            // Audit 4.3 F7-8: Hinweis „Community-Zähler neu berechnen“ nach einem Update von einer Version vor 4.3.0.
            'recount_hint' => RecountHint::pending($db),
        ];
    }

    /** @return array<string, mixed> */
    private function queueData(int $userId, array $query): array
    {
        $cursor = is_string($query['cursor'] ?? null) ? $query['cursor'] : null;
        $result = ModerationService::instance()->queue($userId, $cursor, self::PER_PAGE);

        return ['result' => $result, 'forums' => $this->forumNames(), 'bulk' => self::bulkAction('queue')];
    }

    /** @return array<string, mixed> */
    private function reportsData(int $userId, array $query): array
    {
        $service = ReportService::instance();
        $filter = [];
        $type = $query['type'] ?? '';
        if (is_string($type) && in_array($type, ReportService::TARGET_TYPES, true)) {
            $filter['target_type'] = $type;
        }
        $cursor = is_string($query['cursor'] ?? null) ? $query['cursor'] : null;
        $list = $service->listOpen($userId, $cursor, self::PER_PAGE, $filter);

        $detail = null;
        $targetType = $query['target_type'] ?? '';
        $targetId = (int) ($query['target_id'] ?? 0);
        if (is_string($targetType) && in_array($targetType, ReportService::TARGET_TYPES, true) && $targetId > 0) {
            $detail = ['target_type' => $targetType, 'target_id' => $targetId] + $service->bundle($userId, $targetType, $targetId);
        }

        return ['result' => $list, 'detail' => $detail, 'type' => $filter['target_type'] ?? '', 'forums' => $this->forumNames()];
    }

    /** @return array<string, mixed> */
    private function topicsData(array $query): array
    {
        $forums = (new ForumRepository())->tree();
        $forumId = (int) ($query['forum_id'] ?? 0);
        if ($forumId < 1 || !isset($forums[$forumId])) {
            $forumId = 0;
        }
        $status = is_string($query['status'] ?? null) && in_array($query['status'], ['published', 'pending', 'hidden'], true) ? (string) $query['status'] : 'published';
        $items = [];
        $next = null;
        if ($forumId > 0) {
            $cursor = is_string($query['cursor'] ?? null) ? Cursor::decode($query['cursor']) : null;
            $page = (new TopicRepository())->listForum($forumId, gmdate('Y-m-d H:i:s'), $cursor, self::PER_PAGE, $status);
            $items = $page->items;
            $next = $page->next;
        }

        return ['forums' => $forums, 'forum_id' => $forumId, 'status' => $status, 'items' => $items, 'next' => $next];
    }

    /** @return array<string, mixed> */
    private function sanctionsData(int $userId, array $query): array
    {
        $cursor = is_string($query['cursor'] ?? null) ? $query['cursor'] : null;

        return ['result' => BanService::instance()->listActive($userId, $cursor, self::PER_PAGE), 'ban_days' => self::BAN_DAYS, 'scopes' => BanService::SCOPES, 'bulk' => self::bulkAction('sanctions')];
    }

    /** @return array<string, mixed> */
    private function logData(int $userId, array $query): array
    {
        $filter = [];
        $action = $query['action'] ?? '';
        if (is_string($action) && $action !== '') {
            $filter['action'] = $action;
        }
        $actor = (int) ($query['actor_id'] ?? 0);
        if ($actor > 0) {
            $filter['actor_id'] = $actor;
        }
        $cursor = is_string($query['cursor'] ?? null) ? $query['cursor'] : null;

        return [
            'result' => ModerationService::instance()->log($userId, $filter, $cursor, self::PER_PAGE),
            'filter' => $filter + ['action' => '', 'actor_id' => 0],
            'actions' => \CMS\Services\Community\Repository\ModerationLogRepository::ACTIONS,
        ];
    }

    /** @return array<string, mixed> */
    private function settingsData(): array
    {
        return [
            'values' => Settings::getInstance()->all(),
            'definitions' => Settings::DEFINITIONS,
            // Exportdateien der DSGVO-Auskunft (private Ablage), die der tägliche Cron nach EXPORT_KEEP_DAYS Tagen löscht.
            'exports' => CommunityPrivacy::listExports(),
            'export_keep_days' => CommunityPrivacy::EXPORT_KEEP_DAYS,
        ];
    }

    /** @return array<int, string> */
    private function forumNames(): array
    {
        $names = [];
        foreach ((new ForumRepository())->tree() as $id => $forum) {
            $names[(int) $id] = (string) ($forum['title'] ?? '');
        }

        return $names;
    }

    // ── Aktionen (POST) ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed> `success`, `message` | `error`
     */
    public function handlePost(array $post, int $userId): array
    {
        $action = is_string($post['action'] ?? null) ? (string) $post['action'] : '';
        $reason = trim((string) ($post['reason'] ?? ''));

        return match ($action) {
            'approve_post' => $this->outcome(ModerationService::instance()->approvePost($userId, (int) ($post['id'] ?? 0), $reason), I18n::t('community.admin.msg.post_approved')),
            'reject_post' => $this->outcome(ModerationService::instance()->rejectPost($userId, (int) ($post['id'] ?? 0), $reason), I18n::t('community.admin.msg.post_rejected')),
            'resolve_report' => $this->resolveReport($post, $userId, $reason),
            'ban' => $this->ban($post, $userId, $reason),
            'lift_ban' => $this->outcome(BanService::instance()->lift($userId, (int) ($post['id'] ?? 0), $reason), I18n::t('community.admin.msg.ban_lifted')),
            'bulk' => $this->bulk($post, $userId, $reason),
            'bulk_queue', 'bulk_sanctions', 'bulk_ranks' => $this->bulkEntries(substr($action, strlen('bulk_')), $post, $userId),
            'save_rank' => $this->saveRank($post, $userId),
            'delete_rank' => $this->outcome(RankService::instance()->delete($userId, (int) ($post['id'] ?? 0)), I18n::t('community.admin.msg.rank_deleted')),
            'save_settings' => $this->saveSettings($post),
            'save_category' => $this->saveCategory($post),
            'save_forum' => $this->saveForum($post),
            'move' => $this->move($post),
            'reorder' => $this->reorder($post),
            'delete_category' => $this->deleteCategory($post),
            'delete_forum' => $this->deleteForum($post),
            'save_permissions' => $this->savePermissions($post),
            'export_download' => $this->exportDownload($post, $userId),
            'export_delete' => CommunityPrivacy::deleteExport(is_string($post['file'] ?? null) ? (string) $post['file'] : '', $userId)
                ? ['success' => true, 'message' => I18n::t('community.admin.msg.export_deleted')]
                : ['success' => false, 'error' => I18n::t('community.admin.msg.export_not_found')],
            'dismiss_recount_hint' => $this->dismissRecountHint($userId),
            default => ['success' => false, 'error' => I18n::t('community.admin.msg.unknown_action')],
        };
    }

    /**
     * Audit 4.3 F7-8: Hinweis „Community-Zähler neu berechnen“ ausblenden (Recht `community.manage`, über MANAGE_ACTIONS).
     *
     * @return array<string, mixed>
     */
    private function dismissRecountHint(int $userId): array
    {
        RecountHint::dismiss(Database::instance(), $userId, time());
        try {
            \CMS\Services\AdminNoticeService::getInstance()->clearCache();
        } catch (\Throwable) {
        }
        try {
            \CMS\AuditLogger::instance()->log(\CMS\AuditLogger::CAT_SYSTEM, 'community.recount_hint_dismissed', 'Hinweis „Community-Zähler neu berechnen“ ausgeblendet.', 'community', null, [], 'info');
        } catch (\Throwable) {
        }

        return ['success' => true, 'message' => I18n::t('community.admin.msg.recount_hint_dismissed')];
    }

    /**
     * @param array<string, mixed> $result Ergebnis eines Dienstes
     * @return array<string, mixed>
     */
    private function outcome(array $result, string $message): array
    {
        if (!empty($result['success'])) {
            return ['success' => true, 'message' => $message];
        }

        return ['success' => false, 'error' => self::errorText($result['error'] ?? null)];
    }

    /**
     * Exportdatei herunterladen (`export_download`, nur `community.manage`): sendet die JSON-Datei als Anhang und beendet die Anfrage; bei
     * ungültigem Namen oder fehlender Datei der Fehler für die Seite. Der Abruf kommt ins Audit-Protokoll (Dateiname, Administrator).
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function exportDownload(array $post, int $userId): array
    {
        $name = is_string($post['file'] ?? null) ? (string) $post['file'] : '';
        $path = CommunityPrivacy::exportPath($name);
        if ($path === null || headers_sent()) {
            return ['success' => false, 'error' => I18n::t('community.admin.msg.export_not_found')];
        }
        \CMS\AuditLogger::instance()->log(\CMS\AuditLogger::CAT_SETTING, 'community.privacy.export_download', 'DSGVO-Auskunft: Exportdatei der Community heruntergeladen', 'community_export', null, ['file' => $name, 'user_id' => $userId], 'info');
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . (string) filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }

    /** @return array<string, mixed> */
    private function resolveReport(array $post, int $userId, string $note): array
    {
        $status = (string) ($post['status'] ?? '');
        $result = ReportService::instance()->resolve($userId, (int) ($post['id'] ?? 0), $status, $note, isset($post['up_to']) ? (int) $post['up_to'] : null);
        if (!empty($result['success']) && !empty($result['remaining'])) {
            return ['success' => true, 'message' => I18n::t('community.admin.msg.report_partial')];
        }

        return $this->outcome($result, I18n::t('community.admin.msg.report_resolved'));
    }

    /** @return array<string, mixed> */
    private function ban(array $post, int $userId, string $reason): array
    {
        $days = (int) ($post['days'] ?? 7);
        if (!in_array($days, self::BAN_DAYS, true)) {
            return ['success' => false, 'error' => self::errorText('invalid_input')];
        }
        $scope = (string) ($post['scope'] ?? 'write');
        $result = BanService::instance()->ban($userId, (int) ($post['user_id'] ?? 0), $scope, $days === 0 ? null : $days * 86400, $reason, trim((string) ($post['note'] ?? '')));

        return $this->outcome($result, I18n::t('community.admin.msg.member_banned'));
    }

    /** @return array<string, mixed> */
    private function bulk(array $post, int $userId, string $reason): array
    {
        $operation = (string) ($post['operation'] ?? '');
        $ids = array_values(array_filter(array_map('intval', is_array($post['ids'] ?? null) ? $post['ids'] : []), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return ['success' => false, 'error' => I18n::t('community.admin.msg.bulk_none')];
        }
        $params = ['reason' => $reason];
        if ($operation === 'topic.move') {
            $params['target_forum_id'] = (int) ($post['target_forum_id'] ?? 0);
        }
        $result = ModerationService::instance()->bulk($userId, $operation, $ids, $params);
        if (empty($result['success'])) {
            return ['success' => false, 'error' => self::errorText($result['error'] ?? null)];
        }
        $failed = (int) ($result['failed'] ?? 0);
        $summary = I18n::t('community.admin.msg.bulk_result', ['done' => (int) ($result['done'] ?? 0), 'failed' => $failed]);

        return [
            'success' => $failed === 0,
            'message' => $summary,
            'error' => $summary,
        ];
    }

    /**
     * 4.5.1: Mehrfachauswahl für Freigaben, Sperren und Ränge. Ablehnen bleibt einzeln: Jeder Beitrag braucht dort seinen Grund.
     */
    public static function bulkAction(string $section): BulkAction
    {
        $pair = static fn (string $key): array => [I18n::t('community.admin.bulk.' . $key . '_one'), I18n::t('community.admin.bulk.' . $key . '_many')];

        return new BulkAction('community' . ucfirst($section) . 'Bulk', match ($section) {
            'queue' => ['approve' => ['label' => I18n::t('community.admin.common.approve'), 'done' => $pair('approved')]],
            'sanctions' => ['lift' => ['label' => I18n::t('community.admin.sanctions.lift'), 'done' => $pair('lifted')]],
            'ranks' => ['delete' => [
                'label' => I18n::t('community.admin.common.delete'), 'done' => $pair('ranks_deleted'), 'danger' => true,
                'question' => $pair('ranks_question'), 'warning' => I18n::t('community.admin.bulk.ranks_warning'),
            ]],
        });
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function bulkEntries(string $section, array $post, int $userId): array
    {
        $single = ['queue' => 'approve_post', 'sanctions' => 'lift_ban', 'ranks' => 'delete_rank'][$section];
        $ranks = $section === 'ranks' ? array_column(RankService::instance()->all(), 'title', 'id') : [];
        $db = Database::instance();

        return self::bulkAction($section)->handle($post, fn (string $id): array => $this->handlePost(['action' => $single, 'id' => $id], $userId), [
            'name' => static fn (string $id): string => match ($section) {
                'queue' => I18n::t('community.admin.common.post') . ' #' . $id,
                'sanctions' => I18n::t('community.admin.common.member_id', ['id' => (int) $db->get_var("SELECT user_id FROM {$db->getPrefix()}community_bans WHERE id = ?", [(int) $id])]),
                'ranks' => (string) ($ranks[(int) $id] ?? ''),
            },
        ]);
    }

    // ── Struktur ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function structureData(): array
    {
        $db = Database::instance();
        $categories = [];
        try {
            $categories = $db->get_results('SELECT * FROM ' . $db->getPrefix() . 'community_categories ORDER BY sort_order ASC, id ASC') ?: [];
        } catch (\Throwable) {
        }
        $forums = (new ForumRepository())->tree();

        return [
            'categories' => array_map(static fn ($row): array => (array) $row, $categories),
            'forums' => $forums,
            'types' => ForumRepository::TYPES,
            'statuses' => ForumRepository::STATUSES,
            'max_depth' => self::MAX_FORUM_DEPTH,
        ];
    }

    /** @return array<string, mixed> */
    private function saveCategory(array $post): array
    {
        $repo = new CategoryRepository();
        $id = (int) ($post['id'] ?? 0);
        $title = trim((string) ($post['title'] ?? ''));
        if ($title === '') {
            return ['success' => false, 'error' => self::errorText('invalid_input')];
        }
        $slug = trim((string) ($post['slug'] ?? ''));
        $data = [
            'title' => $title,
            'slug' => $slug !== '' ? $slug : Slugger::slugify($title, 100),
            'description' => trim((string) ($post['description'] ?? '')) ?: null,
            'is_visible' => isset($post['is_visible']) ? 1 : 0,
        ];
        $now = gmdate('Y-m-d H:i:s');
        if ($id > 0) {
            $result = $repo->update($id, $data, $now);
        } else {
            $data['sort_order'] = $this->nextSort('community_categories');
            $result = $repo->create($data, $now);
        }
        $this->flush();

        return $this->outcome($result, I18n::t('community.admin.msg.category_saved'));
    }

    /** @return array<string, mixed> */
    private function saveForum(array $post): array
    {
        $repo = new ForumRepository();
        $id = (int) ($post['id'] ?? 0);
        $title = trim((string) ($post['title'] ?? ''));
        if ($title === '') {
            return ['success' => false, 'error' => self::errorText('invalid_input')];
        }
        $slug = trim((string) ($post['slug'] ?? ''));
        if ($slug === '') {
            $slug = Slugger::forumSlug($title, function (string $candidate, ?int $ignore) use ($repo): bool {
                $found = $repo->findBySlug($candidate);

                return $found !== null && (int) $found['id'] !== (int) $ignore;
            }, $id > 0 ? $id : null);
        }
        $data = [
            'category_id' => (int) ($post['category_id'] ?? 0),
            'title' => $title,
            'slug' => $slug,
            'description' => trim((string) ($post['description'] ?? '')) ?: null,
            'type' => (string) ($post['type'] ?? 'discussion'),
            'status' => (string) ($post['status'] ?? 'open'),
            'require_approval' => isset($post['require_approval']) ? 1 : 0,
            'inherit_permissions' => isset($post['inherit_permissions']) ? 1 : 0,
            'slow_mode_seconds' => max(0, (int) ($post['slow_mode_seconds'] ?? 0)),
        ];
        $now = gmdate('Y-m-d H:i:s');
        if ($id > 0) {
            $result = $repo->update($id, $data, $now);
        } else {
            $data['parent_id'] = (int) ($post['parent_id'] ?? 0);
            $data['sort_order'] = $this->nextSort('community_forums');
            $result = $repo->create($data, self::MAX_FORUM_DEPTH, $now);
        }
        $this->flush();

        return $this->outcome($result, I18n::t('community.admin.msg.forum_saved'));
    }

    /** Neue Position am Ende (alle Zeilen der Tabelle; die Reihenfolge gilt je Ebene). */
    private function nextSort(string $table): int
    {
        $db = Database::instance();

        return ((int) ($db->get_var('SELECT COALESCE(MAX(sort_order), 0) FROM ' . $db->getPrefix() . $table) ?? 0)) + 10;
    }

    /**
     * Eine Position nach oben oder unten (Tastatur-Alternative zum Ziehen): tauscht mit dem Nachbarn derselben Ebene und nummeriert
     * die Geschwister neu (10, 20, …).
     *
     * @return array<string, mixed>
     */
    private function move(array $post): array
    {
        $kind = (string) ($post['kind'] ?? '');
        $id = (int) ($post['id'] ?? 0);
        $delta = (string) ($post['dir'] ?? '') === 'up' ? -1 : 1;
        $siblings = $this->siblings($kind, $id);
        if (is_string($siblings)) {
            return ['success' => false, 'error' => self::errorText($siblings)];
        }
        $index = array_search($id, $siblings, true);
        $target = $index === false ? false : $index + $delta;
        if ($index === false || $target < 0 || $target >= count($siblings)) {
            return ['success' => true, 'message' => I18n::t('community.admin.msg.position_unchanged')];
        }
        [$siblings[$index], $siblings[$target]] = [$siblings[$target], $siblings[$index]];
        $this->applyOrder($kind, $siblings);

        return ['success' => true, 'message' => I18n::t('community.admin.msg.order_changed')];
    }

    /**
     * Neue Reihenfolge einer Ebene nach dem Ziehen (`order` = IDs mit Komma, z. B. „4,2,7“). Die Liste muss genau die Geschwister
     * des ersten Eintrags enthalten (gleiche Kategorie und gleiches Oberforum); sonst bleibt alles unverändert.
     *
     * @return array<string, mixed>
     */
    private function reorder(array $post): array
    {
        $kind = (string) ($post['kind'] ?? '');
        $order = array_map('intval', array_filter(explode(',', (string) ($post['order'] ?? '')), static fn (string $part): bool => preg_match('/^\d{1,10}$/', $part) === 1));
        $siblings = $order === [] ? 'invalid_input' : $this->siblings($kind, $order[0]);
        if (is_string($siblings)) {
            return ['success' => false, 'error' => self::errorText($siblings)];
        }
        $sortedOrder = $order;
        $sortedSiblings = $siblings;
        sort($sortedOrder);
        sort($sortedSiblings);
        if ($sortedOrder !== $sortedSiblings) {
            return ['success' => false, 'error' => I18n::t('community.admin.msg.structure_changed')];
        }
        $this->applyOrder($kind, array_values($order));

        return ['success' => true, 'message' => I18n::t('community.admin.msg.order_changed')];
    }

    /**
     * IDs derselben Ebene in der aktuellen Reihenfolge (Kategorien: alle; Foren: gleiche Kategorie und gleiches Oberforum) oder ein
     * Fehlercode.
     *
     * @return list<int>|string
     */
    private function siblings(string $kind, int $id): array|string
    {
        if ($kind === 'category') {
            $db = Database::instance();

            return array_map(static fn ($row): int => (int) ((array) $row)['id'], $db->get_results('SELECT id FROM ' . $db->getPrefix() . 'community_categories ORDER BY sort_order ASC, id ASC') ?: []);
        }
        if ($kind !== 'forum') {
            return 'invalid_input';
        }
        $repo = new ForumRepository();
        $forum = $repo->find($id);
        if ($forum === null) {
            return 'forum_not_found';
        }
        $siblings = [];
        foreach ($repo->tree() as $row) {
            if ((int) $row['category_id'] === (int) $forum['category_id'] && (int) ($row['parent_id'] ?? 0) === (int) ($forum['parent_id'] ?? 0)) {
                $siblings[] = (int) $row['id'];
            }
        }

        return $siblings;
    }

    /** Nummeriert eine Ebene neu (10, 20, …) und verwirft die Zwischenspeicher. @param list<int> $ids */
    private function applyOrder(string $kind, array $ids): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $repo = $kind === 'category' ? new CategoryRepository() : new ForumRepository();
        foreach ($ids as $position => $rowId) {
            $repo->update($rowId, ['sort_order' => ($position + 1) * 10], $now);
        }
        $this->flush();
    }

    /** @return array<string, mixed> */
    private function deleteCategory(array $post): array
    {
        $result = (new CategoryRepository())->delete((int) ($post['id'] ?? 0));
        $this->flush();
        if (($result['error'] ?? '') === 'invalid_state') {
            return ['success' => false, 'error' => I18n::t('community.admin.msg.category_not_empty')];
        }

        return $this->outcome($result, I18n::t('community.admin.msg.category_deleted'));
    }

    /** @return array<string, mixed> */
    private function deleteForum(array $post): array
    {
        $result = (new ForumRepository())->delete((int) ($post['id'] ?? 0));
        $this->flush();
        if (($result['error'] ?? '') === 'invalid_state') {
            return ['success' => false, 'error' => I18n::t('community.admin.msg.forum_not_empty')];
        }

        return $this->outcome($result, I18n::t('community.admin.msg.forum_deleted'));
    }

    // ── Rechte ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function permissionsData(array $query): array
    {
        $repo = new ForumRepository();
        $forums = $repo->tree();
        $forumId = (int) ($query['forum_id'] ?? 0);
        if (!isset($forums[$forumId])) {
            $forumId = 0;
        }
        $rows = [];
        $moderators = [];
        if ($forumId > 0) {
            foreach ($repo->permissionRowsOf($forumId) as $row) {
                $rows[$row['subject_type'] . ':' . $row['subject_key']] = $row['permissions'] ?? [];
            }
            $moderators = $repo->moderatorRowsOf($forumId);
        }

        return ['forums' => $forums, 'forum_id' => $forumId, 'rows' => $rows, 'moderators' => $moderators, 'roles' => $this->roleSlugs(), 'groups' => $this->groups(), 'keys' => Settings::PERMISSION_KEYS];
    }

    /** @return array<int, string> Benutzergruppen des Cores (`user_groups`, ID => Name, inaktive markiert) als Subjekte der Matrix. */
    private function groups(): array
    {
        $db = Database::instance();
        $groups = [];
        try {
            foreach ($db->get_results('SELECT id, name, is_active FROM ' . $db->getPrefix() . 'user_groups ORDER BY name ASC, id ASC') ?: [] as $row) {
                $row = (array) $row;
                $groups[(int) $row['id']] = (string) $row['name'] . (empty($row['is_active']) ? ' (' . I18n::t('community.admin.msg.group_inactive') . ')' : '');
            }
        } catch (\Throwable) {
        }

        return $groups;
    }

    /** @return list<string> Rollen, die als Subjekt der Matrix wählbar sind (ohne `admin`/`moderator`: sie wirken über ihre Capabilities). */
    private function roleSlugs(): array
    {
        $db = Database::instance();
        $roles = ['member', 'author', 'editor'];
        foreach (['users', 'role_permissions'] as $table) {
            try {
                foreach ($db->get_col('SELECT DISTINCT role FROM ' . $db->getPrefix() . $table) ?: [] as $role) {
                    if (is_string($role) && preg_match('/^[a-z0-9_-]{1,50}$/', $role) === 1) {
                        $roles[] = $role;
                    }
                }
            } catch (\Throwable) {
            }
        }
        $roles = array_values(array_unique(array_diff($roles, ['admin', 'moderator'])));
        sort($roles);

        return $roles;
    }

    /**
     * Zelle der Matrix: '' = nicht festgelegt (Zeile ohne diesen Schlüssel), '1' = erlaubt, '0' = verboten.
     *
     * @return array<string, mixed>
     */
    private function savePermissions(array $post): array
    {
        $repo = new ForumRepository();
        $forumId = (int) ($post['forum_id'] ?? 0);
        if ($repo->find($forumId) === null) {
            return ['success' => false, 'error' => self::errorText('forum_not_found')];
        }
        // 4.4.6: nur die gesendeten Zellen ändern, alles andere aus dem Bestand übernehmen (siehe MatrixForm).
        $cells = \CMS\Http\MatrixForm::cells($post, 'perm');
        if ($cells === null) {
            return ['success' => false, 'error' => \CMS\Http\MatrixForm::incompleteMessage()];
        }
        $matrix = [];
        foreach ($repo->permissionRowsOf($forumId) as $row) {
            $matrix[$row['subject_type'] . ':' . $row['subject_key']] = $row['permissions'];
        }
        foreach ($cells as [$subject, $permission, $value]) {
            if (!str_contains($subject, ':') || !in_array($permission, Settings::PERMISSION_KEYS, true)) {
                continue;
            }
            if ($value === '1' || $value === '0') {
                $matrix[$subject][$permission] = (int) $value;
            } else {
                unset($matrix[$subject][$permission]);
            }
        }
        $rows = [];
        foreach ($matrix as $subject => $permissions) {
            if ($permissions !== []) {
                [$type, $key] = explode(':', (string) $subject, 2);
                $rows[] = ['subject_type' => $type, 'subject_key' => $key, 'permissions' => $permissions];
            }
        }
        $moderators = [];
        $includeChildren = isset($post['mod_children']) ? 1 : 0;
        foreach (preg_split('/[\s,;]+/', trim((string) ($post['moderators'] ?? ''))) ?: [] as $token) {
            if (preg_match('/^([ug])(\d{1,10})$/i', $token, $m) === 1) {
                $moderators[] = ['subject_type' => strtolower($m[1]) === 'g' ? 'group' : 'user', 'subject_id' => (int) $m[2], 'include_children' => $includeChildren];
            } elseif ($token !== '') {
                return ['success' => false, 'error' => I18n::t('community.admin.msg.moderators_invalid')];
            }
        }
        try {
            $now = gmdate('Y-m-d H:i:s');
            $repo->savePermissions($forumId, $rows, $now);
            $repo->saveModerators($forumId, $moderators);
            $repo->touch([$forumId], $now);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'error' => I18n::t('community.admin.msg.invalid_input', ['detail' => $e->getMessage()])];
        }
        $this->flush();

        return ['success' => true, 'message' => I18n::t('community.admin.msg.permissions_saved')];
    }

    /** Rechte-Cache und Baum verwerfen (Struktur oder Rechte haben sich geändert). */
    private function flush(): void
    {
        try {
            CommunityAccess::instance()->flush();
        } catch (\Throwable) {
        }
    }

    /** @return array<string, mixed> */
    private function saveRank(array $post, int $userId): array
    {
        $id = (int) ($post['id'] ?? 0);
        $data = [
            'title' => trim((string) ($post['title'] ?? '')),
            'title_en' => ($t = trim((string) ($post['title_en'] ?? ''))) === '' ? null : $t,
            'min_posts' => ($m = trim((string) ($post['min_posts'] ?? ''))) === '' ? null : (int) $m,
            'color' => ($c = trim((string) ($post['color'] ?? ''))) === '' ? null : strtolower($c),
            'icon' => ($i = trim((string) ($post['icon'] ?? ''))) === '' ? null : $i,
            'sort_order' => (int) ($post['sort_order'] ?? 0),
        ];

        return $this->outcome(RankService::instance()->save($userId, $data, $id > 0 ? $id : null), I18n::t('community.admin.msg.rank_saved'));
    }

    /** @return array<string, mixed> */
    private function saveSettings(array $post): array
    {
        $values = [];
        $current = Settings::getInstance();
        $rejected = new \CMS\Http\RejectedInput();
        foreach (Settings::DEFINITIONS as $key => $definition) {
            $type = $definition['type'];
            $field = 's_' . $key;
            if ($type === 'bool') {
                $values[$key] = isset($post[$field]) && $post[$field] === '1';
            } elseif ($type === 'int' || $type === 'slug' || $type === 'enum') {
                if (isset($post[$field]) && is_scalar($post[$field])) {
                    $values[$key] = $type === 'int'
                        ? $rejected->number(I18n::t('community.admin.settings.label.' . $key), $post[$field], (int) $definition['min'], (int) $definition['max'], $current->int($key))
                        : trim((string) $post[$field]);
                }
            }
        }

        // Strukturen
        $limits = [];
        foreach (Settings::TRUST_LEVELS as $level) {
            foreach (Settings::LIMIT_FIELDS as $limitField) {
                $limits[$level][$limitField] = $rejected->number(
                    I18n::t('community.admin.settings.limit.' . $limitField),
                    $post['limit'][$level][$limitField] ?? null,
                    -1,
                    Settings::LIMIT_MAX,
                    (int) ($current->get('trust_limits')[$level][$limitField] ?? 0)
                );
            }
        }
        $values['trust_limits'] = $limits;

        $permissions = [];
        foreach (Settings::PERMISSION_SUBJECTS as $subject) {
            foreach (Settings::PERMISSION_KEYS as $permission) {
                $permissions[$subject][$permission] = isset($post['perm'][$subject][$permission]) ? 1 : 0;
            }
        }
        $values['default_permissions'] = $permissions;

        $reactions = is_array($post['reaction_set'] ?? null) ? array_values(array_intersect(Settings::REACTION_KEYS, array_map('strval', $post['reaction_set']))) : [];
        $values['reaction_set'] = $reactions;

        $types = [];
        foreach (Settings::ATTACHMENT_TYPES as $ext) {
            $types[$ext] = isset($post['attachment_types'][$ext]) ? 1 : 0;
        }
        $values['attachment_types'] = $types;

        $filter = ['replacement' => trim((string) ($post['wf_replacement'] ?? '***'))];
        foreach (Settings::WORD_FILTER_LISTS as $list) {
            $lines = preg_split('/\R/u', (string) ($post['wf_' . $list] ?? '')) ?: [];
            $filter[$list] = array_values(array_filter(array_map('trim', $lines), static fn (string $line): bool => $line !== ''));
        }
        $values['word_filter'] = $filter;

        return Settings::getInstance()->save($values)
            ? $rejected->result(I18n::t('community.admin.msg.settings_saved'))
            : ['success' => false, 'error' => I18n::t('community.admin.msg.settings_failed')];
    }
}
