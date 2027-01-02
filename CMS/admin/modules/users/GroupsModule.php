<?php
declare(strict_types=1);

/**
 * Groups Module – Business-Logik für Benutzergruppen
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Database;
use CMS\AuditLogger;
use CMS\Logger;
use CMS\Services\Access\AccessRuleRepository;

class GroupsModule
{
    private Database $db;
    private string $prefix;

    /** @var string[] */
    private const ALLOWED_BULK_ACTIONS = ['activate', 'deactivate', 'delete', 'set_plan', 'clear_plan'];

    /** Namen auf der Kachel einer Gruppe. */
    private const MEMBER_PREVIEW = 4;

    /** Einträge je Seite im Mitglieder-Dialog. */
    private const MEMBER_PAGE = 50;

    public function __construct()
    {
        $this->db     = Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    /**
     * Alle Gruppen mit Mitgliederzahl laden
     */
    public function getData(): array
    {
        $groups = $this->db->get_results(
            "SELECT g.*, sp.name AS plan_name, sp.slug AS plan_slug,
                    (
                        SELECT COUNT(*)
                        FROM {$this->prefix}user_group_members ugm
                        WHERE ugm.group_id = g.id
                    ) AS member_count
             FROM {$this->prefix}user_groups g
             LEFT JOIN {$this->prefix}subscription_plans sp ON sp.id = g.plan_id
             ORDER BY g.is_active DESC, g.name ASC, g.id ASC"
        ) ?: [];

        $groupIds = array_values(array_filter(array_map(
            static fn(object $group): int => (int)($group->id ?? 0),
            $groups
        ), static fn(int $groupId): bool => $groupId > 0));
        $expiringContractsByGroup = $this->loadExpiringContractsByGroup($groupIds);
        $planIds = array_values(array_unique(array_filter(array_map(
            static fn(object $group): int => (int)($group->plan_id ?? 0),
            $groups
        ), static fn(int $planId): bool => $planId > 0)));
        $planModulesById = $this->loadPlanModulesById($planIds);

        $previews = $this->loadMemberPreviews($groups);

        $normalizedGroups = [];
        foreach ($groups as $group) {
            $groupId = (int)($group->id ?? 0);
            $group->slug = (string)($group->slug ?? '');
            $group->is_active = (int)($group->is_active ?? 1);
            $group->members = $previews[$groupId] ?? [];
            $planId = (int)($group->plan_id ?? 0);
            $group->support_context = $this->buildGroupSupportContext($group, $expiringContractsByGroup[$groupId] ?? [], $planModulesById[$planId] ?? []);
            $normalizedGroups[] = $group;
        }

        return [
            'groups' => $normalizedGroups,
            'planOptions' => $this->getPlanOptions(),
        ];
    }

    /**
     * Zuweisung des Pakets samt Zeitpunkt (4.6.2): `plan_since` zählt für Inhalte, die erst ab einem Tag der Mitgliedschaft offen sind, und
     * ändert sich nur mit dem Paket. MySQL wertet SET von links aus, deshalb steht der Zeitpunkt vor dem Paket.
     *
     * @return array{string, list<int|string|null>}
     */
    private function planAssignment(?int $planId): array
    {
        if (!$this->db->columnExists($this->prefix . 'user_groups', 'plan_since')) {
            return ['plan_id = ?', [$planId]];
        }

        return ['plan_since = CASE WHEN plan_id <=> ? THEN plan_since ELSE ? END, plan_id = ?', [$planId, $planId !== null ? date('Y-m-d H:i:s') : null, $planId]];
    }

    /**
     * @param array<int,int> $groupIds
     * @return array<int,array<int,array<string,string>>>
     */
    private function loadExpiringContractsByGroup(array $groupIds): array
    {
        $groupIds = array_values(array_unique(array_filter(array_map('intval', $groupIds), static fn(int $id): bool => $id > 0)));
        if ($groupIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($groupIds), '?'));
        $cutoff = (new \DateTimeImmutable('today'))->modify('+14 days')->format('Y-m-d 23:59:59');

        // Pausierte Abos (`suspended`) laufen nicht ab: Ihr Ende verschiebt sich beim Fortsetzen.
        try {
            $rows = $this->db->get_results(
                "SELECT ugm.group_id, us.user_id, us.status, us.end_date, us.next_billing_date,
                        u.username, u.display_name, sp.name AS plan_name
                   FROM {$this->prefix}user_group_members ugm
                   INNER JOIN {$this->prefix}user_subscriptions us ON us.user_id = ugm.user_id
                   INNER JOIN {$this->prefix}users u ON u.id = ugm.user_id
                   LEFT JOIN {$this->prefix}subscription_plans sp ON sp.id = us.plan_id
                  WHERE ugm.group_id IN ({$placeholders})
                    AND us.status IN ('active', 'trial')
                    AND COALESCE(us.next_billing_date, us.end_date) IS NOT NULL
                    AND COALESCE(us.next_billing_date, us.end_date) <= ?
                  ORDER BY COALESCE(us.next_billing_date, us.end_date) ASC",
                array_merge($groupIds, [$cutoff])
            ) ?: [];
        } catch (\Throwable) {
            return [];
        }

        $byGroup = [];
        foreach ($rows as $row) {
            $groupId = (int)($row->group_id ?? 0);
            if ($groupId <= 0) {
                continue;
            }

            $dueAt = $this->normalizeScalarText((string)(($row->next_billing_date ?? '') ?: ($row->end_date ?? '')), 40);
            $state = $this->buildContractState($dueAt);
            $displayName = $this->normalizeScalarText((string)($row->display_name ?? ''), 80);
            if ($displayName === '') {
                $displayName = $this->normalizeScalarText((string)($row->username ?? 'Benutzer'), 80);
            }

            $byGroup[$groupId][] = [
                'user_label' => $displayName !== '' ? $displayName : 'Benutzer',
                'plan_label' => $this->normalizeScalarText((string)($row->plan_name ?? 'Paket'), 80),
                'due_at' => $dueAt,
                'label' => $state['label'],
                'severity' => $state['severity'],
            ];
        }

        return $byGroup;
    }

    /**
     * @param array<int,array<string,string>> $expiringContracts
     * @param array<int,string> $planModules
     * @return array<string,mixed>
     */
    private function buildGroupSupportContext(object $group, array $expiringContracts, array $planModules): array
    {
        $planName = $this->normalizeScalarText((string)($group->plan_name ?? ''), 120);
        $memberAreaModules = $this->getGlobalMemberAreaLabels();
        $overdueCount = 0;

        foreach ($expiringContracts as $contract) {
            if (($contract['severity'] ?? '') === 'danger') {
                $overdueCount++;
            }
        }

        return [
            'plan_label' => $planName,
            'plan_modules' => array_slice($planModules, 0, 5),
            'plan_module_count' => count($planModules),
            'member_modules' => array_slice($memberAreaModules, 0, 5),
            'member_module_count' => count($memberAreaModules),
            'expiring_contracts' => array_slice($expiringContracts, 0, 3),
            'expiring_contract_count' => count($expiringContracts),
            'overdue_contract_count' => $overdueCount,
        ];
    }

    /**
     * @param array<int,int> $planIds
     * @return array<int,array<int,string>>
     */
    private function loadPlanModulesById(array $planIds): array
    {
        $planIds = array_values(array_unique(array_filter(array_map('intval', $planIds), static fn(int $id): bool => $id > 0)));
        if ($planIds === []) {
            return [];
        }

        $map = [
            'plugin_experts' => 'Experten',
            'plugin_companies' => 'Companies',
            'plugin_events' => 'Events',
            'plugin_speakers' => 'Speaker',
            'feature_analytics' => 'Analytics',
            'feature_api_access' => 'API-Zugriff',
            'feature_priority_support' => 'Priority Support',
            'feature_export_data' => 'Datenexport',
            'feature_integrations' => 'Integrationen',
            'feature_custom_branding' => 'Branding',
        ];

        $availableColumns = $this->getExistingColumns('subscription_plans', array_keys($map));
        if ($availableColumns === []) {
            return [];
        }

        $selectColumns = array_values(array_intersect(array_keys($map), $availableColumns));
        $placeholders = implode(', ', array_fill(0, count($planIds), '?'));

        try {
            $rows = $this->db->get_results(
                "SELECT id, " . implode(', ', $selectColumns) . "
                   FROM {$this->prefix}subscription_plans
                  WHERE id IN ({$placeholders})",
                $planIds
            ) ?: [];
        } catch (\Throwable) {
            return [];
        }

        $modulesById = [];
        foreach ($rows as $row) {
            $planId = (int)($row->id ?? 0);
            if ($planId <= 0) {
                continue;
            }

            foreach ($selectColumns as $field) {
                if (!empty($row->{$field})) {
                    $modulesById[$planId][] = $map[$field];
                }
            }
        }

        return $modulesById;
    }

    /**
     * @param array<int,string> $candidates
     * @return array<int,string>
     */
    private function getExistingColumns(string $table, array $candidates): array
    {
        $candidateLookup = array_fill_keys($candidates, true);
        if ($candidateLookup === []) {
            return [];
        }

        try {
            $rows = $this->db->get_results("SHOW COLUMNS FROM {$this->prefix}{$table}") ?: [];
        } catch (\Throwable) {
            return [];
        }

        $columns = [];
        foreach ($rows as $row) {
            $field = (string)($row->Field ?? '');
            if ($field !== '' && isset($candidateLookup[$field])) {
                $columns[] = $field;
            }
        }

        return $columns;
    }

    /** @return array<int,string> */
    private function getGlobalMemberAreaLabels(): array
    {
        $labels = ['Profil', 'Sicherheit', 'Benachrichtigungen', 'Nachrichten', 'Dateien', 'Favoriten', 'Datenschutz'];

        if ($this->isSettingEnabled('member_dashboard_enabled', true)
            && $this->isCoreModuleEnabled('member_dashboard', true)) {
            array_unshift($labels, 'Dashboard');
        }

        if ($this->isSettingEnabled('member_subscription_visible', true)
            && $this->isCoreModuleEnabled('subscription_member_area', true)) {
            $labels[] = 'Abo & Bestellungen';
        }

        return array_values(array_unique($labels));
    }

    private function isSettingEnabled(string $key, bool $default): bool
    {
        try {
            $value = $this->db->get_var(
                "SELECT option_value FROM {$this->prefix}settings WHERE option_name = ? LIMIT 1",
                [$key]
            );
        } catch (\Throwable) {
            return $default;
        }

        if ($value === null) {
            return $default;
        }

        return !in_array(strtolower(trim((string)$value)), ['0', 'false', 'off', 'no'], true);
    }

    private function isCoreModuleEnabled(string $module, bool $default): bool
    {
        if (!class_exists('CMS\\Services\\CoreModuleService')) {
            return $default;
        }

        try {
            return \CMS\Services\CoreModuleService::getInstance()->isModuleEnabled($module);
        } catch (\Throwable) {
            return $default;
        }
    }

    /** @return array{label:string,severity:string} */
    private function buildContractState(string $dueAt): array
    {
        $dueAt = trim($dueAt);
        if ($dueAt === '') {
            return ['label' => 'Keine Laufzeitfrist', 'severity' => 'secondary'];
        }

        try {
            $dueDate = new \DateTimeImmutable($dueAt);
            $today = new \DateTimeImmutable('today');
        } catch (\Throwable) {
            return ['label' => 'Frist unlesbar', 'severity' => 'secondary'];
        }

        $days = (int)$today->diff($dueDate->setTime(0, 0))->format('%r%a');
        if ($days < 0) {
            return ['label' => 'Überfällig seit ' . abs($days) . ' Tag' . (abs($days) === 1 ? '' : 'en'), 'severity' => 'danger'];
        }

        if ($days === 0) {
            return ['label' => 'Heute fällig', 'severity' => 'warning'];
        }

        return ['label' => 'Fällig in ' . $days . ' Tag' . ($days === 1 ? '' : 'en'), 'severity' => 'warning'];
    }

    private function normalizeScalarText(mixed $value, int $maxLength): string
    {
        if (is_array($value) || is_object($value)) {
            return '';
        }

        $normalized = trim((string) $value);
        $normalized = preg_replace('/[\x00-\x1F\x7F]+/u', '', $normalized) ?? '';

        return function_exists('mb_substr')
            ? mb_substr($normalized, 0, $maxLength)
            : substr($normalized, 0, $maxLength);
    }

    private function groupExists(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }

        $count = $this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}user_groups WHERE id = ?",
            [$id]
        );

        return $count !== null && (int) $count > 0;
    }

    /**
     * @param array<int,int> $ids
     * @return array<int,int>
     */
    private function getExistingGroupIds(array $ids): array
    {
        $normalizedIds = [];
        foreach ($ids as $id) {
            $normalizedId = (int) $id;
            if ($normalizedId > 0) {
                $normalizedIds[$normalizedId] = $normalizedId;
            }
        }

        if ($normalizedIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($normalizedIds), '?'));
        $rows = $this->db->get_col(
            "SELECT id FROM {$this->prefix}user_groups WHERE id IN ({$placeholders})",
            array_values($normalizedIds)
        );

        $existingIds = array_map('intval', $rows);
        sort($existingIds, SORT_NUMERIC);

        return array_values(array_unique(array_filter($existingIds, static fn (int $id): bool => $id > 0)));
    }

    /**
     * Die ersten Namen je Gruppe für die Kachel. Die vollständige Liste lädt der Dialog seitenweise (4.4.5). Vorher stand für
     * jeden Benutzer eine Checkbox in der Seite: 6,6 MB bei 10.000 Konten, und ab `max_input_vars` gingen Mitglieder verloren.
     *
     * @param array<int,object> $groups
     * @return array<int,list<array{username:string,display_name:string}>>
     */
    private function loadMemberPreviews(array $groups): array
    {
        $groupIds = [];
        foreach ($groups as $group) {
            if ((int)($group->id ?? 0) > 0 && (int)($group->member_count ?? 0) > 0) {
                $groupIds[] = (int)$group->id;
            }
        }

        $part = "(SELECT ugm.group_id, u.username, u.display_name
                    FROM {$this->prefix}user_group_members ugm
                    INNER JOIN {$this->prefix}users u ON u.id = ugm.user_id
                   WHERE ugm.group_id = ?
                   ORDER BY u.username ASC LIMIT " . self::MEMBER_PREVIEW . ')';
        $previews = [];
        foreach (array_chunk($groupIds, 50) as $chunk) {
            foreach ($this->db->get_results(implode(' UNION ALL ', array_fill(0, count($chunk), $part)), $chunk) ?: [] as $row) {
                $previews[(int)$row->group_id][] = [
                    'username' => (string)($row->username ?? ''),
                    'display_name' => (string)($row->display_name ?? ''),
                ];
            }
        }

        return $previews;
    }

    /**
     * Konten für den Mitglieder-Dialog: ohne Suche die Mitglieder der Gruppe, mit Suche alle passenden Benutzer.
     *
     * @return array{items:list<array{id:int,label:string,detail:string,member:bool}>,page:int,pages:int,total:int}
     */
    public function searchMembers(int $groupId, string $search, int $page): array
    {
        $search = $this->normalizeScalarText($search, 100);
        $where = 'ugm.user_id IS NOT NULL';
        $params = [$groupId];
        if ($search !== '') {
            $like = '%' . addcslashes($search, '\\%_') . '%';
            $where = '(u.username LIKE ? OR u.display_name LIKE ? OR u.email LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        $from = "FROM {$this->prefix}users u
                 LEFT JOIN {$this->prefix}user_group_members ugm ON ugm.user_id = u.id AND ugm.group_id = ?
                 WHERE {$where}";
        $paging = \CMS\Http\ListPagination::resolve((int)$this->db->get_var("SELECT COUNT(*) {$from}", $params), $page, self::MEMBER_PAGE);
        $rows = $this->db->get_results(
            "SELECT u.id, u.username, u.display_name, u.email, u.status, ugm.user_id AS member_id {$from}
             ORDER BY u.username ASC, u.id ASC LIMIT {$paging['per_page']} OFFSET {$paging['offset']}",
            $params
        ) ?: [];

        $items = [];
        foreach ($rows as $row) {
            $username = trim((string)($row->username ?? ''));
            $label = trim((string)($row->display_name ?? '')) ?: $username;
            $items[] = [
                'id' => (int)$row->id,
                'label' => $label !== '' ? $label : 'Benutzer',
                'detail' => (trim((string)($row->email ?? '')) ?: $username) . (match ((string)($row->status ?? '')) {
                    'active' => '',
                    'banned' => ' · gesperrt',
                    default => ' · inaktiv',
                }),
                'member' => $row->member_id !== null,
            ];
        }

        return ['items' => $items, 'page' => $paging['page'], 'pages' => $paging['pages'], 'total' => $paging['total']];
    }

    private function getPlanOptions(): array
    {
        try {
            $rows = $this->db->get_results(
                "SELECT id, name, slug, is_active
                 FROM {$this->prefix}subscription_plans
                 ORDER BY is_active DESC, sort_order ASC, name ASC"
            ) ?: [];
        } catch (\Throwable) {
            return [];
        }

        return array_map(static function (object $row): array {
            return [
                'id' => (int)($row->id ?? 0),
                'name' => (string)($row->name ?? ''),
                'slug' => (string)($row->slug ?? ''),
                'is_active' => (int)($row->is_active ?? 0),
            ];
        }, $rows);
    }

    private function sanitizeExistingPlanId(mixed $value): ?int
    {
        $planId = (int)$value;
        if ($planId <= 0) {
            return null;
        }

        try {
            $exists = (int)$this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}subscription_plans WHERE id = ?",
                [$planId]
            );
        } catch (\Throwable) {
            return null;
        }

        return $exists > 0 ? $planId : null;
    }

    private function normalizeSlug(mixed $value, string $fallback): string
    {
        $slug = $this->normalizeScalarText($value, 100);
        if ($slug === '') {
            $slug = $fallback;
        }

        // user_groups.slug ist VARCHAR(100)
        $slug = \CMS\Slug::fromText($slug, 100);

        return $slug !== '' ? $slug : 'gruppe';
    }

    private function ensureUniqueSlug(string $slug, int $groupId = 0): string
    {
        $baseSlug = $slug;
        $suffix = 2;

        while ($this->slugExists($slug, $groupId)) {
            // Basis kürzen, damit Slug samt Zähler in VARCHAR(100) passt
            $suffixText = '-' . $suffix;
            $slug = rtrim(substr($baseSlug, 0, 100 - strlen($suffixText)), '-') . $suffixText;
            $suffix++;
        }

        return $slug;
    }

    private function slugExists(string $slug, int $groupId = 0): bool
    {
        if ($groupId > 0) {
            $count = $this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}user_groups WHERE slug = ? AND id != ?",
                [$slug, $groupId]
            );
        } else {
            $count = $this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}user_groups WHERE slug = ?",
                [$slug]
            );
        }

        return (int)$count > 0;
    }

    /**
     * Vorhandene Konten aus einer Liste „1,2,3“. Ein einzelnes Feld, damit `max_input_vars` nichts abschneidet.
     *
     * @return list<int>
     */
    private function existingUserIds(mixed $value): array
    {
        $ids = is_string($value) ? array_values(array_unique(array_filter(array_map('intval', explode(',', $value)), static fn (int $id): bool => $id > 0))) : [];
        $existing = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->db->get_col("SELECT id FROM {$this->prefix}users WHERE id IN ({$placeholders})", $chunk) as $id) {
                $existing[] = (int)$id;
            }
        }

        return $existing;
    }

    /**
     * Nur die Änderungen übernehmen: Wer im Dialog nicht angefasst wurde, bleibt Mitglied, auch wenn ihn inzwischen jemand
     * anderes hinzugefügt hat.
     *
     * @param list<int> $add
     * @param list<int> $remove
     */
    private function changeGroupMembers(int $groupId, array $add, array $remove): void
    {
        foreach (array_chunk($remove, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $this->db->execute("DELETE FROM {$this->prefix}user_group_members WHERE group_id = ? AND user_id IN ({$placeholders})", [$groupId, ...$chunk]);
        }
        foreach (array_chunk($add, 500) as $chunk) {
            $params = [];
            foreach ($chunk as $userId) {
                array_push($params, $userId, $groupId);
            }
            $this->db->execute(
                "INSERT IGNORE INTO {$this->prefix}user_group_members (user_id, group_id, joined_at) VALUES " . implode(', ', array_fill(0, count($chunk), '(?, ?, NOW())')),
                $params
            );
        }
    }

    /**
     * Gruppe erstellen oder aktualisieren
     */
    public function save(array $post): array
    {
        $id          = (int)($post['id'] ?? 0);
        $name        = $this->normalizeScalarText($post['name'] ?? '', 100);
        $slug        = $this->normalizeSlug($post['slug'] ?? '', $name);
        $description = $this->normalizeScalarText($post['description'] ?? '', 500);
        $remove      = $this->existingUserIds($post['member_remove'] ?? '');
        $add         = array_values(array_diff($this->existingUserIds($post['member_add'] ?? ''), $remove));
        $isActive    = !empty($post['is_active']) ? 1 : 0;
        $planId      = $this->sanitizeExistingPlanId($post['plan_id'] ?? 0);

        if ($name === '') {
            return ['success' => false, 'error' => 'Gruppenname darf nicht leer sein.'];
        }

        $slug = $this->ensureUniqueSlug($slug, $id);

        if ($id > 0 && !$this->groupExists($id)) {
            return ['success' => false, 'error' => 'Die angeforderte Gruppe existiert nicht mehr.'];
        }

        try {
            [$planSql, $planParams] = $this->planAssignment($planId);
            $pdo = $this->db->getPdo();
            $startedTransaction = !$pdo->inTransaction();
            if ($startedTransaction) {
                $pdo->beginTransaction();
            }

            if ($id > 0) {
                $this->db->execute(
                    "UPDATE {$this->prefix}user_groups SET name = ?, slug = ?, description = ?, {$planSql}, is_active = ?, updated_at = NOW() WHERE id = ?",
                    [$name, $slug, $description, ...$planParams, $isActive, $id]
                );
            } else {
                $this->db->execute(
                    "INSERT INTO {$this->prefix}user_groups SET name = ?, slug = ?, description = ?, {$planSql}, is_active = ?, created_at = NOW(), updated_at = NOW()",
                    [$name, $slug, $description, ...$planParams, $isActive]
                );
                $id = (int)$pdo->lastInsertId();
            }

            $this->changeGroupMembers($id, $add, $remove);
            $memberCount = (int)$this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}user_group_members WHERE group_id = ?", [$id]);

            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->commit();
            }

            AuditLogger::instance()->log(
                AuditLogger::CAT_USER,
                !empty($post['id']) ? 'groups.update' : 'groups.create',
                !empty($post['id']) ? 'Benutzergruppe aktualisiert.' : 'Benutzergruppe erstellt.',
                'user_group',
                $id,
                [
                    'slug' => $slug,
                    'member_count' => $memberCount,
                    'members_added' => count($add),
                    'members_removed' => count($remove),
                    'plan_id' => $planId,
                    'is_active' => $isActive,
                ],
                'info'
            );

            $memberLabel = $memberCount === 1 ? '1 Mitglied' : $memberCount . ' Mitglieder';
            $planLabel = $planId !== null ? ' Paket verknüpft.' : ' Kein Paket verknüpft.';

            return [
                'success' => true,
                'message' => $post['id'] ?? false
                    ? 'Gruppe aktualisiert · ' . $memberLabel . ' zugeordnet.' . $planLabel
                    : 'Gruppe erstellt · ' . $memberLabel . ' zugeordnet.' . $planLabel,
            ];
        } catch (\Throwable $e) {
            $pdo = $this->db->getPdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            Logger::instance()->withChannel('admin.users.groups')->error('Benutzergruppe konnte nicht gespeichert werden.', [
                'group_id' => $id,
                'exception' => $e,
            ]);

            return ['success' => false, 'error' => 'Die Gruppe konnte nicht gespeichert werden.'];
        }
    }

    /**
     * Gruppe löschen
     */
    public function delete(int $id): array
    {
        if ($id <= 0) {
            return ['success' => false, 'error' => 'Ungültige Gruppen-ID.'];
        }

        if (!$this->groupExists($id)) {
            return ['success' => false, 'error' => 'Die angeforderte Gruppe existiert nicht mehr.'];
        }

        try {
            // 4.6.1 (B46-08): Ohne die Gruppe sperrte jede Zugriffsregel, die sie nennt, ihre Inhalte auch für die bisherigen Mitglieder.
            $refusal = AccessRuleRepository::getInstance()->groupRefusal($id);
            if ($refusal !== null) {
                return ['success' => false, 'error' => $refusal];
            }

            $pdo = $this->db->getPdo();
            $startedTransaction = !$pdo->inTransaction();
            if ($startedTransaction) {
                $pdo->beginTransaction();
            }

            $this->db->execute("DELETE FROM {$this->prefix}user_group_members WHERE group_id = ?", [$id]);
            $deleteGroupStatement = $this->db->execute("DELETE FROM {$this->prefix}user_groups WHERE id = ? LIMIT 1", [$id]);

            if ($deleteGroupStatement->rowCount() < 1) {
                throw new \RuntimeException('Die Gruppen-Löschung konnte nicht bestätigt werden.');
            }

            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->commit();
            }

            AuditLogger::instance()->log(
                AuditLogger::CAT_USER,
                'groups.delete',
                'Benutzergruppe gelöscht.',
                'user_group',
                $id,
                [],
                'warning'
            );

            return ['success' => true, 'message' => 'Gruppe gelöscht.'];
        } catch (\Throwable $e) {
            $pdo = $this->db->getPdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            Logger::instance()->withChannel('admin.users.groups')->error('Benutzergruppe konnte nicht gelöscht werden.', [
                'group_id' => $id,
                'exception' => $e,
            ]);

            return ['success' => false, 'error' => 'Die Gruppe konnte nicht gelöscht werden.'];
        }
    }

    public function bulkAction(string $action, array $ids, array $payload = []): array
    {
        $action = trim($action);
        if (!in_array($action, self::ALLOWED_BULK_ACTIONS, true)) {
            return ['success' => false, 'error' => 'Unbekannte Bulk-Aktion für Gruppen.'];
        }

        $normalizedIds = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0
        )));

        if ($normalizedIds === []) {
            return ['success' => false, 'error' => 'Bitte mindestens eine Gruppe auswählen.'];
        }

        $existingIds = $this->getExistingGroupIds($normalizedIds);
        if ($existingIds === []) {
            return ['success' => false, 'error' => 'Die ausgewählten Gruppen existieren nicht mehr.'];
        }

        if (count($existingIds) !== count($normalizedIds)) {
            return ['success' => false, 'error' => 'Mindestens eine ausgewählte Gruppe existiert nicht mehr. Bitte Liste neu laden.'];
        }

        $placeholders = implode(', ', array_fill(0, count($existingIds), '?'));
        $processedCount = count($existingIds);

        try {
            switch ($action) {
                case 'activate':
                case 'deactivate':
                    $isActive = $action === 'activate' ? 1 : 0;
                    $params = array_merge([$isActive], $existingIds);
                    $this->db->execute(
                        "UPDATE {$this->prefix}user_groups SET is_active = ?, updated_at = NOW() WHERE id IN ({$placeholders})",
                        $params
                    );

                    $label = $isActive === 1 ? 'aktiviert' : 'deaktiviert';
                    AuditLogger::instance()->log(
                        AuditLogger::CAT_USER,
                        'groups.bulk.' . $action,
                        $processedCount . ' Benutzergruppe(n) ' . $label . '.',
                        'user_group',
                        null,
                        ['group_ids' => $existingIds, 'processed_count' => $processedCount, 'is_active' => $isActive],
                        'info'
                    );

                    return ['success' => true, 'message' => $processedCount . ' Gruppe(n) ' . $label . '.'];

                case 'set_plan':
                    $planId = $this->sanitizeExistingPlanId($payload['bulk_plan_id'] ?? 0);
                    if ($planId === null) {
                        return ['success' => false, 'error' => 'Bitte ein gültiges Paket für die Sammelaktion auswählen.'];
                    }

                    [$planSql, $planParams] = $this->planAssignment($planId);
                    $params = [...$planParams, ...$existingIds];
                    $this->db->execute(
                        "UPDATE {$this->prefix}user_groups SET {$planSql}, updated_at = NOW() WHERE id IN ({$placeholders})",
                        $params
                    );

                    AuditLogger::instance()->log(
                        AuditLogger::CAT_USER,
                        'groups.bulk.set_plan',
                        $processedCount . ' Benutzergruppe(n) einem Paket zugewiesen.',
                        'user_group',
                        null,
                        ['group_ids' => $existingIds, 'processed_count' => $processedCount, 'plan_id' => $planId],
                        'info'
                    );

                    return ['success' => true, 'message' => $processedCount . ' Gruppe(n) einem Paket zugewiesen.'];

                case 'clear_plan':
                    [$planSql, $planParams] = $this->planAssignment(null);
                    $this->db->execute(
                        "UPDATE {$this->prefix}user_groups SET {$planSql}, updated_at = NOW() WHERE id IN ({$placeholders})",
                        [...$planParams, ...$existingIds]
                    );

                    AuditLogger::instance()->log(
                        AuditLogger::CAT_USER,
                        'groups.bulk.clear_plan',
                        $processedCount . ' Benutzergruppe(n) vom Paket gelöst.',
                        'user_group',
                        null,
                        ['group_ids' => $existingIds, 'processed_count' => $processedCount],
                        'info'
                    );

                    return ['success' => true, 'message' => $processedCount . ' Gruppe(n) vom Paket gelöst.'];

                case 'delete':
                    // 4.6.1 (B46-08): wie beim einzelnen Löschen; eine verwendete Gruppe hält die ganze Auswahl an.
                    foreach ($existingIds as $groupId) {
                        $refusal = AccessRuleRepository::getInstance()->groupRefusal($groupId);
                        if ($refusal !== null) {
                            $name = (string) $this->db->get_var("SELECT name FROM {$this->prefix}user_groups WHERE id = ?", [$groupId]);

                            return ['success' => false, 'error' => 'Nichts gelöscht. ' . $name . ': ' . $refusal];
                        }
                    }

                    $pdo = $this->db->getPdo();
                    $startedTransaction = !$pdo->inTransaction();
                    if ($startedTransaction) {
                        $pdo->beginTransaction();
                    }

                    $this->db->execute(
                        "DELETE FROM {$this->prefix}user_group_members WHERE group_id IN ({$placeholders})",
                        $existingIds
                    );

                    $deleteStatement = $this->db->execute(
                        "DELETE FROM {$this->prefix}user_groups WHERE id IN ({$placeholders})",
                        $existingIds
                    );

                    if (!$deleteStatement || $deleteStatement->rowCount() < $processedCount) {
                        throw new \RuntimeException('Mindestens eine Gruppe konnte nicht gelöscht werden.');
                    }

                    if ($startedTransaction && $pdo->inTransaction()) {
                        $pdo->commit();
                    }

                    AuditLogger::instance()->log(
                        AuditLogger::CAT_USER,
                        'groups.bulk.delete',
                        $processedCount . ' Benutzergruppe(n) gelöscht.',
                        'user_group',
                        null,
                        ['group_ids' => $existingIds, 'processed_count' => $processedCount],
                        'warning'
                    );

                    return ['success' => true, 'message' => $processedCount . ' Gruppe(n) gelöscht.'];
            }
        } catch (\Throwable $e) {
            $pdo = $this->db->getPdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            Logger::instance()->withChannel('admin.users.groups')->error('Bulk-Aktion für Benutzergruppen fehlgeschlagen.', [
                'bulk_action' => $action,
                'group_ids' => $existingIds,
                'exception' => $e,
            ]);

            return ['success' => false, 'error' => 'Die Sammelaktion für Gruppen konnte nicht abgeschlossen werden.'];
        }

        return ['success' => false, 'error' => 'Unbekannte Bulk-Aktion für Gruppen.'];
    }
}
