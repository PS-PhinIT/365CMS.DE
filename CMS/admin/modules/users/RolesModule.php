<?php
declare(strict_types=1);

/**
 * Roles Module – Rollen- und Rechteverwaltung
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\Database;
use CMS\Logger;
use CMS\Services\Access\AccessRule;
use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\Access\AccessText;
use CMS\Services\Content\Access\ContentRuleRepository;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\RoleReferences;
use CMS\Services\UserService;

class RolesModule
{
    private Database $db;
    private string $prefix;

    // 4.2.0: „moderator“ ist Standardrolle (Community, capabilities_v27) und damit nicht umbenenn- oder löschbar.
    private const ROLES = ['admin', 'editor', 'author', 'member', 'moderator'];
    // Spaltenbreiten: users.role VARCHAR(20), role_permissions.capability VARCHAR(100)
    /** Rollen, auf die beim Löschen einer Rolle nicht umgehängt wird (keine stille Massen-Rechteausweitung). */
    private const PRIVILEGED_ROLES = ['admin', 'moderator'];
    private const MAX_ROLE_SLUG_LENGTH = 20;
    private const MAX_CAPABILITY_LENGTH = 100;

    private const CAPABILITIES = [
        'pages'    => ['pages.view', 'pages.create', 'pages.edit', 'pages.delete', 'pages.publish', 'manage_pages'],
        'posts'    => ['posts.view', 'posts.create', 'posts.edit', 'posts.delete', 'posts.publish', 'edit_all_posts', 'delete_all_posts', 'edit_own_posts'],
        'media'    => ['media.view', 'media.upload', 'media.delete', 'media.settings', 'manage_media'],
        'users'    => ['users.view', 'users.create', 'users.edit', 'users.delete', 'users.roles', 'manage_users', 'users.view_as'],
        'themes'   => ['themes.view', 'themes.activate', 'themes.customize', 'themes.install'],
        'plugins'  => ['plugins.view', 'plugins.activate', 'plugins.install', 'plugins.settings'],
        'settings' => ['settings.view', 'settings.edit', 'settings.system', 'manage_settings', 'manage_system', 'manage_alerts'],
        'ai'       => ['manage_ai_services', 'use_ai_translation', 'use_ai_rewrite', 'use_ai_summary', 'use_ai_seo_meta'],
        'analytics'=> ['view_analytics'],
        'comments' => ['comments.view', 'comments.moderate', 'comments.delete'],
        'content'  => ['manage_trash', 'view_editorial_calendar', 'manage_translations', 'import_export', 'blocks.reusable', 'content.review', 'content.releases', 'content.approve_emergency', 'lists.share', 'content.editors', 'content_access.manage'],
        'forms'    => ['manage_forms', 'view_form_submissions'],
        'downloads'=> ['manage_downloads', 'upload_downloads', 'view_download_stats'],
        'uploads'  => ['uploads.inbox', 'uploads.invite', 'uploads.settings'],
        'knowledgebase' => ['manage_knowledgebase'],
        'newsletter' => ['manage_newsletter'],
        'system'   => ['manage_search_index', 'manage_feeds', 'manage_admin_menu'],
        'security' => ['security.sso'],
        'backups'  => ['backups.offsite'],
        'webhooks' => ['webhooks.manage'],
        'api'      => ['api.manage'],
        'payments' => ['payments.manage', 'invoices.view', 'invoices.manage'],
        // 4.2.0: Community-Modul (CommunityCapabilities::ALL, PERMISSIONS-MODERATION.md §2).
        'community' => ['community.view', 'community.participate', 'community.moderate', 'community.ban', 'community.manage', 'community.view_private_data'],
    ];

    /**
     * Audit 4.3.6 (AIHUB-10): Rechte, die in der Matrix vergeben werden können, derzeit aber nur für Admins wirken. SEO-Metadaten
     * entstehen im Beitrags- und Seiteneditor, den nur Admins öffnen.
     */
    public const ADMIN_ONLY_CAPABILITIES = ['use_ai_seo_meta'];

    /** 4.4.3 (F8-8): wirken für andere Rollen erst mit einem Kontingent in den KI-Einstellungen ({@see \CMS\Services\AI\AiRoleAccess}). */
    public const QUOTA_CAPABILITIES = ['use_ai_translation', 'use_ai_rewrite', 'use_ai_summary'];

    public function __construct()
    {
        $this->db     = Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    /**
     * Rollen-Daten mit Berechtigungen laden
     */
    public function getData(array $query = []): array
    {
        $roles        = $this->getKnownRoles();
        $capabilities = $this->getKnownCapabilities();
        $permissions  = $this->getPermissionsMatrix($roles, $capabilities);
        $roleCounts   = [];

        foreach ($roles as $role) {
            $roleCounts[$role] = (int)$this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}users WHERE role = ?",
                [$role]
            );
        }

        return [
            'roles'        => $roles,
            'roleLabels'   => $this->getRoleLabels($roles),
            'capabilities' => $capabilities,
            'permissions'  => $permissions,
            'roleCounts'   => $roleCounts,
            'customRoles'  => $this->getCustomRoles($roles),
            'customCapabilities' => $this->getCustomCapabilities($capabilities),
            'roleComparison' => $this->buildRoleComparison($roles, $capabilities, $permissions, $query),
            'adminOnlyCapabilities' => self::ADMIN_ONLY_CAPABILITIES,
            'quotaCapabilities' => self::QUOTA_CAPABILITIES,
        ];
    }

    /**
     * @param list<string> $roles
     * @param array<string,list<string>> $capabilities
     * @param array<string,array<string,bool>> $permissions
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    private function buildRoleComparison(array $roles, array $capabilities, array $permissions, array $query): array
    {
        if (count($roles) < 2) {
            return [
                'available' => false,
                'from_role' => '',
                'to_role' => '',
                'shared_count' => 0,
                'from_only_count' => 0,
                'to_only_count' => 0,
                'from_only_by_group' => [],
                'to_only_by_group' => [],
            ];
        }

        $fromRole = $this->normalizeComparisonRole((string)($query['compare_from'] ?? ''), $roles, 'editor');
        $toRole = $this->normalizeComparisonRole((string)($query['compare_to'] ?? ''), $roles, 'author');

        if ($fromRole === '') {
            $fromRole = $roles[0];
        }

        if ($toRole === '' || $toRole === $fromRole) {
            foreach ($roles as $role) {
                if ($role !== $fromRole) {
                    $toRole = $role;
                    break;
                }
            }
        }

        $fromOnly = [];
        $toOnly = [];
        $sharedCount = 0;

        foreach ($capabilities as $group => $caps) {
            foreach ($caps as $capability) {
                $fromGranted = !empty($permissions[$fromRole][$capability]);
                $toGranted = !empty($permissions[$toRole][$capability]);

                if ($fromGranted && $toGranted) {
                    $sharedCount++;
                    continue;
                }

                if ($fromGranted) {
                    $fromOnly[$group][] = $capability;
                } elseif ($toGranted) {
                    $toOnly[$group][] = $capability;
                }
            }
        }

        return [
            'available' => true,
            'from_role' => $fromRole,
            'to_role' => $toRole,
            'shared_count' => $sharedCount,
            'from_only_count' => array_sum(array_map('count', $fromOnly)),
            'to_only_count' => array_sum(array_map('count', $toOnly)),
            'from_only_by_group' => $fromOnly,
            'to_only_by_group' => $toOnly,
        ];
    }

    /** @param list<string> $roles */
    private function normalizeComparisonRole(string $role, array $roles, string $fallback): string
    {
        $role = $this->sanitizeRoleSlug($role);
        if ($role !== '' && in_array($role, $roles, true)) {
            return $role;
        }

        return in_array($fallback, $roles, true) ? $fallback : '';
    }

    /**
     * Geänderte Berechtigungen speichern (4.4.6: nur die geänderten, siehe `MatrixForm`).
     */
    public function savePermissions(array $post): array
    {
        $cells = \CMS\Http\MatrixForm::cells($post, 'permissions');
        if ($cells === null) {
            return ['success' => false, 'error' => \CMS\Http\MatrixForm::incompleteMessage()];
        }

        $roles = $this->getKnownRoles();
        $capabilities = $this->getKnownCapabilities();
        $current = $this->getPermissionsMatrix($roles, $capabilities);
        $known = array_fill_keys($this->flattenCapabilities($capabilities), true);
        $changes = [];
        $unknown = false;
        foreach ($cells as [$role, $capability, $value]) {
            if ($role === 'admin') {
                continue;
            }
            // Zwischenzeitlich gelöscht oder umbenannt: nicht wieder anlegen.
            if (!in_array($role, $roles, true) || !isset($known[$capability])) {
                $unknown = true;
                continue;
            }
            // Unveränderte Zellen nicht schreiben: Rechte ohne Zeile folgen sonst nicht mehr den Standardrechten.
            if (($value === '1') !== !empty($current[$role][$capability])) {
                $changes[$role][$capability] = $value === '1';
            }
        }

        $result = $this->writePermissions($changes, false);
        if (!empty($result['success']) && $unknown) {
            $result['message'] .= ' ' . __('admin.roles.unknown_skipped');
        }

        return $result;
    }

    /**
     * @param array<string, array<string, bool>> $permissions Rolle => Recht => erlaubt
     * @param bool $replaceAll true: vorher alle Zeilen löschen (Standardrechte wiederherstellen)
     */
    private function writePermissions(array $permissions, bool $replaceAll): array
    {
        try {
            $this->ensureTable();
            $pdo = $this->db->getPdo();
            $startedTransaction = !$pdo->inTransaction();
            if ($startedTransaction) {
                $pdo->beginTransaction();
            }

            if ($replaceAll) {
                $this->db->execute("DELETE FROM {$this->prefix}role_permissions");
            }
            foreach ($permissions as $role => $capabilities) {
                foreach ($capabilities as $capability => $granted) {
                    $this->db->execute(
                        "INSERT INTO {$this->prefix}role_permissions (role, capability, granted) VALUES (?, ?, ?)
                         ON DUPLICATE KEY UPDATE granted = VALUES(granted)",
                        [$role, $capability, $granted ? 1 : 0]
                    );
                }
            }

            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->commit();
            }

            return ['success' => true, 'message' => 'Berechtigungen gespeichert.'];
        } catch (\Throwable $e) {
            $pdo = $this->db->getPdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return $this->buildRoleOperationFailure('Berechtigungen konnten nicht gespeichert werden.', $e, 'save_permissions');
        }
    }

    /**
     * Stellt die dokumentierten Standardrechte wieder her.
     */
    public function resetPermissions(): array
    {
        $permissions = [];
        $defaults = $this->getDefaultPermissions();

        foreach ($this->getKnownRoles() as $role) {
            foreach ($this->getKnownCapabilities() as $capabilities) {
                foreach ($capabilities as $capability) {
                    $permissions[$role][$capability] = $role === 'admin' || !empty($defaults[$role][$capability]);
                }
            }
        }

        $result = $this->writePermissions($permissions, true);
        if (!empty($result['success'])) {
            $result['message'] = 'Standardrechte wurden wiederhergestellt.'
                . (RuleFlags::hasAreaRules() ? ' ' . __('admin.roles.reset_keeps_rules') : '');
        }

        return $result;
    }

    /**
     * Neue Rolle anlegen
     */
    public function addRole(array $post): array
    {
        $slug = $this->sanitizeRoleSlug((string)($post['role_slug'] ?? ''));
        if ($slug === '') {
            return ['success' => false, 'error' => 'Bitte einen gültigen Rollen-Slug angeben.'];
        }
        if (strlen($slug) > self::MAX_ROLE_SLUG_LENGTH) {
            return ['success' => false, 'error' => sprintf((string) __('admin.roles.error.role_slug_too_long'), self::MAX_ROLE_SLUG_LENGTH)];
        }

        $roles = $this->getKnownRoles();
        if (in_array($slug, $roles, true)) {
            return ['success' => false, 'error' => 'Diese Rolle existiert bereits.'];
        }

        try {
            $this->ensureTable();
            $pdo = $this->db->getPdo();
            $startedTransaction = !$pdo->inTransaction();
            if ($startedTransaction) {
                $pdo->beginTransaction();
            }

            $capabilities = $this->getKnownCapabilities();
            $templateRole = $this->sanitizeRoleSlug((string)($post['copy_role'] ?? 'member'));
            if (!in_array($templateRole, $roles, true)) {
                $templateRole = 'member';
            }
            $defaults     = $this->getPermissionsMatrix(array_merge($roles, [$slug]), $capabilities);

            foreach ($capabilities as $caps) {
                foreach ($caps as $cap) {
                    $granted = !empty($defaults[$templateRole][$cap]) ? 1 : 0;
                    $this->db->execute(
                        "INSERT INTO {$this->prefix}role_permissions (role, capability, granted) VALUES (?, ?, ?)",
                        [$slug, $cap, $granted]
                    );
                }
            }
            // 4.6.1: Die neue Rolle bekommt auch die Bereichsregeln der Vorlage; Reste einer früheren Rolle mit diesem Namen entfallen.
            $copiedRules = ContentRuleRepository::getInstance()->copyRole($templateRole, $slug);

            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->commit();
            }
            if ($copiedRules > 0) {
                $this->auditAreaRules('copied', 'Bereichsregeln in neue Rolle übernommen', $templateRole, $slug, null, ContentRuleRepository::getInstance()->describeRole($slug));
            }

            return ['success' => true, 'message' => 'Neue Rolle wurde angelegt.'];
        } catch (\Throwable $e) {
            $pdo = $this->db->getPdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            RoleReferences::flush();

            return $this->buildRoleOperationFailure('Rolle konnte nicht angelegt werden.', $e, 'add_role');
        }
    }

    public function updateRole(array $post): array
    {
        $currentRole = $this->sanitizeRoleSlug((string)($post['current_role'] ?? ''));
        $newRole     = $this->sanitizeRoleSlug((string)($post['role_slug'] ?? ''));

        if ($currentRole === '' || $newRole === '') {
            return ['success' => false, 'error' => 'Bitte gültige Rollen-Slugs angeben.'];
        }
        if (strlen($newRole) > self::MAX_ROLE_SLUG_LENGTH) {
            return ['success' => false, 'error' => sprintf((string) __('admin.roles.error.role_slug_too_long'), self::MAX_ROLE_SLUG_LENGTH)];
        }

        if (in_array($currentRole, self::ROLES, true)) {
            return ['success' => false, 'error' => 'Systemrollen können nicht umbenannt werden.'];
        }

        if (!$this->roleExists($currentRole)) {
            return ['success' => false, 'error' => 'Die ausgewählte Rolle existiert nicht mehr.'];
        }

        if ($currentRole === $newRole) {
            return ['success' => true, 'message' => 'Rolle bleibt unverändert.'];
        }

        if ($currentRole !== $newRole && in_array($newRole, $this->getKnownRoles(), true)) {
            return ['success' => false, 'error' => 'Die Zielrolle existiert bereits.'];
        }

        try {
            $this->ensureTable();
            $pdo = $this->db->getPdo();
            $startedTransaction = !$pdo->inTransaction();
            if ($startedTransaction) {
                $pdo->beginTransaction();
            }

            // 4.2.0: Betroffene Konten vor der Umbenennung merken (danach sind sie über die alte Rolle nicht mehr zu finden).
            $affectedUserIds = $this->lockUserIdsWithRole($currentRole);

            $permissionStatement = $this->db->execute(
                "UPDATE {$this->prefix}role_permissions SET role = ? WHERE role = ?",
                [$newRole, $currentRole]
            );

            $userStatement = $this->db->execute(
                "UPDATE {$this->prefix}users SET role = ? WHERE role = ?",
                [$newRole, $currentRole]
            );

            if ($permissionStatement->rowCount() < 1 && $userStatement->rowCount() < 1) {
                throw new \RuntimeException('Die Rollen-Umbenennung konnte nicht bestätigt werden.');
            }

            // 4.4.6: MFA-Zwang, SSO, Registrierung, KI-Kontingente, Downloads und Feldgruppen ziehen mit.
            $references = RoleReferences::replace($currentRole, $newRole);

            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->commit();
            }

            // Erst nach dem Commit; ein Fehler eines Verbrauchers ändert am Ergebnis nichts (UserService::announceRoleChange()).
            RoleReferences::flush();
            $this->auditRoleReferences($currentRole, $newRole, $references);
            $this->announceRoleChanges($affectedUserIds, $currentRole, $newRole, UserService::ROLE_SOURCE_ROLE_RENAMED);
            $this->announceRole('cms_role_renamed', $currentRole, $newRole);

            return ['success' => true, 'message' => 'Rolle wurde aktualisiert.' . $this->ldapRoleHint($currentRole)];
        } catch (\Throwable $e) {
            $pdo = $this->db->getPdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            RoleReferences::flush();
            return $this->buildRoleOperationFailure('Rolle konnte nicht bearbeitet werden.', $e, 'update_role');
        }
    }

    public function deleteRole(array $post): array
    {
        $role         = $this->sanitizeRoleSlug((string)($post['role_slug'] ?? ''));
        $fallbackRole = $this->sanitizeRoleSlug((string)($post['fallback_role'] ?? 'member'));

        if ($role === '') {
            return ['success' => false, 'error' => 'Ungültige Rolle.'];
        }

        if (in_array($role, self::ROLES, true)) {
            return ['success' => false, 'error' => 'Systemrollen können nicht gelöscht werden.'];
        }

        if (!$this->roleExists($role)) {
            return ['success' => false, 'error' => 'Die ausgewählte Rolle existiert nicht mehr.'];
        }

        if (in_array($fallbackRole, self::PRIVILEGED_ROLES, true)) {
            return ['success' => false, 'error' => 'Als Ersatzrolle sind Administrator und Moderator nicht erlaubt. Rollen bitte einzeln in der Benutzerverwaltung vergeben.'];
        }

        if ($fallbackRole === '' || $fallbackRole === $role) {
            $fallbackRole = 'member';
        }

        if (!$this->roleExists($fallbackRole)) {
            $fallbackRole = 'member';
        }

        try {
            $this->ensureTable();
            $pdo = $this->db->getPdo();
            $startedTransaction = !$pdo->inTransaction();
            if ($startedTransaction) {
                $pdo->beginTransaction();
            }

            // 4.2.0: Betroffene Konten vor dem Umhängen merken (siehe updateRole()).
            $affectedUserIds = $this->lockUserIdsWithRole($role);

            $usersStatement = $this->db->execute(
                "UPDATE {$this->prefix}users SET role = ? WHERE role = ?",
                [$fallbackRole, $role]
            );

            $permissionStatement = $this->db->execute(
                "DELETE FROM {$this->prefix}role_permissions WHERE role = ?",
                [$role]
            );

            if ($usersStatement->rowCount() < 1 && $permissionStatement->rowCount() < 1) {
                throw new \RuntimeException('Die Rollen-Löschung konnte nicht bestätigt werden.');
            }

            $accessRules = RuleFlags::hasAccessRules() ? AccessRuleRepository::getInstance()->rulesWith(AccessRule::ROLE, $role) : [];
            $areaRules = RuleFlags::hasAreaRules() ? ContentRuleRepository::getInstance()->describeRole($role) : [];
            $references = RoleReferences::replace($role, '');

            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->commit();
            }

            RoleReferences::flush();
            $this->auditRoleReferences($role, '', $references);
            if ($areaRules !== []) {
                $this->auditAreaRules('removed', 'Bereichsregeln mit der Rolle gelöscht', $role, '', $areaRules, null);
            }
            $this->announceRoleChanges($affectedUserIds, $role, $fallbackRole, UserService::ROLE_SOURCE_ROLE_DELETED);
            $this->announceRole('cms_role_deleted', $role, $fallbackRole);

            return ['success' => true, 'message' => 'Rolle wurde gelöscht.'
                . (in_array('mfa', $references, true) && $affectedUserIds !== [] ? ' ' . str_replace('{role}', $fallbackRole, (string) __('admin.roles.deleted_mfa')) : '')
                . $this->accessRuleHint($accessRules)
                . $this->ldapRoleHint($role)];
        } catch (\Throwable $e) {
            $pdo = $this->db->getPdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            RoleReferences::flush();
            return $this->buildRoleOperationFailure('Rolle konnte nicht gelöscht werden.', $e, 'delete_role');
        }
    }

    /**
     * Regeln, die mit einer Rolle entstehen oder entfallen (4.6.1); einzelne Änderungen protokolliert ContentRuleRepository.
     *
     * @param list<array<string, mixed>>|null $before
     * @param list<array<string, mixed>>|null $after
     */
    private function auditAreaRules(string $event, string $text, string $from, string $to, ?array $before, ?array $after): void
    {
        AuditLogger::instance()->log(AuditLogger::CAT_SECURITY, 'users.role.area_rules_' . $event, $text . ': ' . ($to !== '' ? $to : $from), 'role', null, ['from' => $from, 'to' => $to, 'before' => $before, 'after' => $after], 'warning');
    }

    /** @param list<string> $areas Ergebnis von RoleReferences::replace() */
    private function auditRoleReferences(string $from, string $to, array $areas): void
    {
        if ($areas !== []) {
            AuditLogger::instance()->log(
                AuditLogger::CAT_SECURITY,
                'users.role.references',
                $to !== '' ? 'Verweise auf umbenannte Rolle angepasst' : 'Verweise auf gelöschte Rolle entfernt',
                'role',
                null,
                ['from' => $from, 'to' => $to, 'areas' => $areas],
                'warning'
            );
        }
    }

    /**
     * Zugriffsregeln, die die gelöschte Rolle nannten (4.6.1); die ohne weitere Bedingung sperren jetzt.
     *
     * @param array<int, AccessRule> $rules Stand vor dem Löschen
     */
    private function accessRuleHint(array $rules): string
    {
        if ($rules === []) {
            return '';
        }
        $names = static fn (array $list): string => AccessText::names(array_values(array_map(static fn (AccessRule $rule): string => $rule->name, $list)));
        $empty = array_filter($rules, static fn (AccessRule $rule): bool => count($rule->conditions) === 1);

        return ' ' . AccessText::get('role_removed', ['names' => $names($rules)]) . ($empty !== [] ? ' ' . AccessText::get('role_removed_empty', ['names' => $names($empty)]) : '');
    }

    /** Die LDAP-Standardrolle steht in der Konfigurationsdatei und lässt sich hier nicht ändern. */
    private function ldapRoleHint(string $role): string
    {
        return defined('LDAP_DEFAULT_ROLE') && (string) constant('LDAP_DEFAULT_ROLE') === $role ? ' ' . __('admin.roles.ldap_default_hint') : '';
    }

    /**
     * IDs aller Konten mit dieser Rolle; `FOR UPDATE` hält sie bis zum Commit fest, damit zwischen Auswahl und
     * `UPDATE` kein Konto die Rolle wechselt (sonst fehlte dafür der Hook).
     *
     * @return list<int>
     */
    private function lockUserIdsWithRole(string $role): array
    {
        $ids = $this->db->get_col(
            "SELECT id FROM {$this->prefix}users WHERE role = ? ORDER BY id ASC FOR UPDATE",
            [$role]
        );

        return array_values(array_map('intval', $ids));
    }

    /**
     * Hook `user_role_changed` je betroffenem Konto (Rollen-Umbenennung/-Löschung ändert die Rolle jedes Kontos).
     * Läuft der Aufruf in einer fremden Transaktion (`$startedTransaction = false`), feuert der Hook vor deren Commit;
     * heute ruft nur `admin/roles.php` ohne äußere Transaktion auf.
     *
     * @param list<int> $userIds
     */
    private function announceRoleChanges(array $userIds, string $fromRole, string $toRole, string $source): void
    {
        foreach ($userIds as $userId) {
            UserService::announceRoleChange($userId, $fromRole, $toRole, $source);
        }
    }

    /**
     * Hooks `cms_role_renamed($oldSlug, $newSlug)` und `cms_role_deleted($slug, $fallbackSlug)` (4.2.0): einmal je Vorgang, nach dem
     * Commit. Ein Fehler eines Verbrauchers wird protokolliert und ändert das Ergebnis nicht. 42X-09: Jeder Verbraucher läuft einzeln
     * abgesichert (`Hooks::doActionIsolated()`); ein früher werfender Verbraucher hält die übrigen nicht auf, sonst blieben die
     * Forenrechte der Rolle (`FeatureHooks\CommunityHooks`) stehen und eine spätere Rolle mit demselben Slug erbte sie.
     */
    private function announceRole(string $hook, string $role, string $other): void
    {
        \CMS\Hooks::doActionIsolated($hook, static function (\Throwable $e) use ($hook): void {
            Logger::instance()->withChannel('admin.roles')->warning('Ein Verbraucher von ' . $hook . ' ist fehlgeschlagen.', ['exception' => $e]);
        }, $role, $other);
    }

    /**
     * Neue Berechtigung anlegen
     */
    public function addCapability(array $post): array
    {
        $rawCapability = (string)($post['capability_slug'] ?? '');
        $capability    = $this->sanitizeCapability($rawCapability);
        if ($capability === '') {
            return [
                'success' => false,
                'error'   => 'Bitte eine gültige Berechtigung im Format modul.aktion angeben, z. B. shop.orders.view.',
            ];
        }
        if (strlen($capability) > self::MAX_CAPABILITY_LENGTH) {
            return ['success' => false, 'error' => sprintf((string) __('admin.roles.error.capability_too_long'), self::MAX_CAPABILITY_LENGTH)];
        }

        $capabilities = $this->getKnownCapabilities();
        foreach ($capabilities as $caps) {
            if (in_array($capability, $caps, true)) {
                return ['success' => false, 'error' => 'Diese Berechtigung existiert bereits.'];
            }
        }

        try {
            $this->ensureTable();
            $pdo = $this->db->getPdo();
            $startedTransaction = !$pdo->inTransaction();
            if ($startedTransaction) {
                $pdo->beginTransaction();
            }

            foreach ($this->getKnownRoles() as $role) {
                $granted = $role === 'admin' ? 1 : 0;
                $this->db->execute(
                    "INSERT INTO {$this->prefix}role_permissions (role, capability, granted) VALUES (?, ?, ?)",
                    [$role, $capability, $granted]
                );
            }

            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->commit();
            }

            return ['success' => true, 'message' => 'Neue Berechtigung wurde angelegt: ' . $capability];
        } catch (\Throwable $e) {
            $pdo = $this->db->getPdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return $this->buildRoleOperationFailure('Berechtigung konnte nicht angelegt werden.', $e, 'add_capability');
        }
    }

    public function updateCapability(array $post): array
    {
        $currentCapability = $this->sanitizeCapability((string)($post['current_capability'] ?? ''));
        $newCapability     = $this->sanitizeCapability((string)($post['capability_slug'] ?? ''));

        if ($currentCapability === '' || $newCapability === '') {
            return ['success' => false, 'error' => 'Bitte gültige Berechtigungen angeben.'];
        }
        if (strlen($newCapability) > self::MAX_CAPABILITY_LENGTH) {
            return ['success' => false, 'error' => sprintf((string) __('admin.roles.error.capability_too_long'), self::MAX_CAPABILITY_LENGTH)];
        }

        if ($this->isCoreCapability($currentCapability)) {
            return ['success' => false, 'error' => 'Systemrechte können nicht umbenannt werden.'];
        }

        if (!$this->capabilityExists($currentCapability)) {
            return ['success' => false, 'error' => 'Die ausgewählte Berechtigung existiert nicht mehr.'];
        }

        if ($currentCapability === $newCapability) {
            return ['success' => true, 'message' => 'Berechtigung bleibt unverändert.'];
        }

        if ($currentCapability !== $newCapability && $this->capabilityExists($newCapability)) {
            return ['success' => false, 'error' => 'Diese Ziel-Berechtigung existiert bereits.'];
        }

        try {
            $this->ensureTable();
            $statement = $this->db->execute(
                "UPDATE {$this->prefix}role_permissions SET capability = ? WHERE capability = ?",
                [$newCapability, $currentCapability]
            );

            if ($statement->rowCount() < 1) {
                return ['success' => false, 'error' => 'Die ausgewählte Berechtigung existiert nicht mehr.'];
            }

            return ['success' => true, 'message' => 'Berechtigung wurde aktualisiert.'];
        } catch (\Throwable $e) {
            return $this->buildRoleOperationFailure('Berechtigung konnte nicht bearbeitet werden.', $e, 'update_capability');
        }
    }

    public function deleteCapability(array $post): array
    {
        $capability = $this->sanitizeCapability((string)($post['capability_slug'] ?? ''));

        if ($capability === '') {
            return ['success' => false, 'error' => 'Ungültige Berechtigung.'];
        }

        if ($this->isCoreCapability($capability)) {
            return ['success' => false, 'error' => 'Systemrechte können nicht gelöscht werden.'];
        }

        if (!$this->capabilityExists($capability)) {
            return ['success' => false, 'error' => 'Die ausgewählte Berechtigung existiert nicht mehr.'];
        }

        try {
            $this->ensureTable();
            $statement = $this->db->execute(
                "DELETE FROM {$this->prefix}role_permissions WHERE capability = ?",
                [$capability]
            );

            if ($statement->rowCount() < 1) {
                return ['success' => false, 'error' => 'Die ausgewählte Berechtigung existiert nicht mehr.'];
            }

            return ['success' => true, 'message' => 'Berechtigung wurde gelöscht.'];
        } catch (\Throwable $e) {
            return $this->buildRoleOperationFailure('Berechtigung konnte nicht gelöscht werden.', $e, 'delete_capability');
        }
    }

    private function buildRoleOperationFailure(string $message, \Throwable $exception, string $operation): array
    {
        Logger::instance()->withChannel('admin.roles')->error($message, [
            'operation' => $operation,
            'exception_class' => $exception::class,
        ]);

        return [
            'success' => false,
            'error' => $message . ' Details wurden im Server-Log protokolliert.',
        ];
    }

    /**
     * Tabelle anlegen falls nötig
     */
    private function ensureTable(): void
    {
        $this->db->getPdo()->exec("CREATE TABLE IF NOT EXISTS {$this->prefix}role_permissions (
            id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            role       VARCHAR(50) NOT NULL,
            capability VARCHAR(100) NOT NULL,
            granted    TINYINT(1) NOT NULL DEFAULT 0,
            UNIQUE KEY uk_role_cap (role, capability)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    /**
     * Standard-Berechtigungen
     */
    private function getDefaultPermissions(): array
    {
        $perms = [];
        foreach ($this->flattenCapabilities(self::CAPABILITIES) as $cap) {
            $perms['admin'][$cap] = true;
        }

        // Editor: alles außer Users und Settings
        foreach (['pages', 'posts', 'media', 'comments'] as $group) {
            foreach (self::CAPABILITIES[$group] as $cap) {
                $perms['editor'][$cap] = true;
            }
        }
        // Derzeit nur Admin wirksam (ADMIN_ONLY_CAPABILITIES, F8-8); die Vergabe bleibt für die KI-Freigabe in 4.4.3.
        foreach (self::ADMIN_ONLY_CAPABILITIES as $cap) {
            $perms['editor'][$cap] = true;
        }

        // Author: eigene Inhalte
        foreach (['pages.view', 'pages.create', 'pages.edit', 'posts.view', 'posts.create', 'posts.edit', 'media.view', 'media.upload', 'comments.view', 'edit_own_posts'] as $cap) {
            $perms['author'][$cap] = true;
        }

        // Member: nur Lesen
        foreach (['pages.view', 'posts.view', 'media.view', 'comments.view'] as $cap) {
            $perms['member'][$cap] = true;
        }

        // 4.2.0 Community (capabilities_v27, CommunityCapabilities::DEFAULT_GRANTS): lesen und mitschreiben dürfen
        // Redakteur, Autor und Mitglied; „moderator“ ist wie ein Mitglied, moderiert aber zusätzlich.
        foreach (['editor', 'author', 'member', 'moderator'] as $role) {
            foreach (['community.view', 'community.participate'] as $cap) {
                $perms[$role][$cap] = true;
            }
        }
        foreach (['read', 'edit_profile', 'view_content', 'pages.view', 'posts.view', 'media.view', 'comments.view', 'community.moderate'] as $cap) {
            $perms['moderator'][$cap] = true;
        }

        return $perms;
    }

    private function getKnownRoles(): array
    {
        $roles = self::ROLES;

        try {
            $dbRoles = $this->db->get_results("SELECT DISTINCT role FROM {$this->prefix}role_permissions ORDER BY role ASC") ?: [];
            foreach ($dbRoles as $row) {
                if (!empty($row->role)) {
                    $roles[] = (string)$row->role;
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            $userRoles = $this->db->get_results("SELECT DISTINCT role FROM {$this->prefix}users ORDER BY role ASC") ?: [];
            foreach ($userRoles as $row) {
                if (!empty($row->role)) {
                    $roles[] = (string)$row->role;
                }
            }
        } catch (\Throwable $e) {
        }

        $roles = array_values(array_unique(array_filter($roles, static fn ($role): bool => is_string($role) && $role !== '')));

        usort($roles, static function (string $a, string $b): int {
            $priority = array_flip(self::ROLES);
            $aIndex   = $priority[$a] ?? 999;
            $bIndex   = $priority[$b] ?? 999;

            return $aIndex === $bIndex ? strcasecmp($a, $b) : ($aIndex <=> $bIndex);
        });

        return $roles;
    }

    private function getKnownCapabilities(): array
    {
        $capabilities = self::CAPABILITIES;
        // 4.4.0 (V44-01): zwei Rechte je eigenem Inhaltstyp.
        foreach (\CMS\Services\Content\Types\ContentTypeRepository::getInstance()->all() as $type) {
            array_push($capabilities['content'], $type->editCapability(), $type->manageCapability());
        }
        $knownCapabilities = [];
        foreach ($capabilities as $caps) {
            foreach ($caps as $capability) {
                $knownCapabilities[$capability] = true;
            }
        }

        try {
            $rows = $this->db->get_results("SELECT DISTINCT capability FROM {$this->prefix}role_permissions ORDER BY capability ASC") ?: [];
            foreach ($rows as $row) {
                $capability = (string)($row->capability ?? '');
                if ($capability === '' || isset($knownCapabilities[$capability])) {
                    continue;
                }

                [$group] = array_pad(explode('.', $capability, 2), 2, 'general');
                $group = $group !== '' ? $group : 'general';

                if (!isset($capabilities[$group])) {
                    $capabilities[$group] = [];
                }

                $capabilities[$group][] = $capability;
                $knownCapabilities[$capability] = true;
            }
        } catch (\Throwable $e) {
        }

        foreach ($capabilities as &$caps) {
            sort($caps, SORT_NATURAL | SORT_FLAG_CASE);
        }
        unset($caps);

        ksort($capabilities, SORT_NATURAL | SORT_FLAG_CASE);

        return $capabilities;
    }

    private function getPermissionsMatrix(array $roles, array $capabilities): array
    {
        $permissions = [];
        $defaults    = $this->getDefaultPermissions();

        foreach ($roles as $role) {
            foreach ($capabilities as $caps) {
                foreach ($caps as $cap) {
                    $permissions[$role][$cap] = !empty($defaults[$role][$cap]);
                }
            }
        }

        try {
            $rows = $this->db->get_results("SELECT role, capability, granted FROM {$this->prefix}role_permissions") ?: [];
            foreach ($rows as $row) {
                $role = (string)($row->role ?? '');
                $cap  = (string)($row->capability ?? '');
                if ($role === '' || $cap === '') {
                    continue;
                }

                $permissions[$role][$cap] = (bool)$row->granted;
            }
        } catch (\Throwable $e) {
            $rows = [];
        }

        // If the persistence table is unavailable or has not been initialized,
        // keep the visible matrix usable with the documented role defaults.
        if ($rows === []) {
            foreach ($roles as $role) {
                foreach ($capabilities as $caps) {
                    foreach ($caps as $cap) {
                        $permissions[$role][$cap] = !empty($defaults[$role][$cap]);
                    }
                }
            }
        }

        foreach ($capabilities as $caps) {
            foreach ($caps as $cap) {
                $permissions['admin'][$cap] = true;
            }
        }

        return $permissions;
    }

    private function getRoleLabels(array $roles): array
    {
        $labels = [
            'admin'  => 'Administrator',
            'editor' => 'Editor',
            'author' => 'Autor',
            'member' => 'Mitglied',
            'moderator' => 'Moderator',
        ];

        foreach ($roles as $role) {
            if (!isset($labels[$role])) {
                $labels[$role] = $this->humanizeSlug($role);
            }
        }

        return $labels;
    }

    private function getCustomRoles(array $roles): array
    {
        return array_values(array_filter($roles, fn (string $role): bool => !in_array($role, self::ROLES, true)));
    }

    private function roleExists(string $role): bool
    {
        return $role !== '' && in_array($role, $this->getKnownRoles(), true);
    }

    private function getCustomCapabilities(array $capabilities): array
    {
        $custom = [];

        foreach ($capabilities as $group => $caps) {
            foreach ($caps as $capability) {
                if ($this->isCoreCapability($capability)) {
                    continue;
                }

                $custom[] = [
                    'group' => $group,
                    'capability' => $capability,
                ];
            }
        }

        return $custom;
    }

    private function capabilityExists(string $capability): bool
    {
        foreach ($this->getKnownCapabilities() as $caps) {
            if (in_array($capability, $caps, true)) {
                return true;
            }
        }

        return false;
    }

    private function isCoreCapability(string $capability): bool
    {
        foreach (self::CAPABILITIES as $caps) {
            if (in_array($capability, $caps, true)) {
                return true;
            }
        }

        return false;
    }

    private function sanitizeRoleSlug(string $role): string
    {
        $role = strtolower(trim($role));
        $role = preg_replace('/[^a-z0-9_-]+/', '-', $role) ?? '';
        $role = trim($role, '-_');

        return $role;
    }

    private function sanitizeCapability(string $capability): string
    {
        $capability = strtolower(trim($capability));

        if ($capability === '') {
            return '';
        }

        $capability = str_replace(['\\', '/', ':'], '.', $capability);
        $capability = preg_replace('/\s+/', '.', $capability) ?? '';
        $capability = preg_replace('/[^a-z0-9._-]+/', '-', $capability) ?? '';
        $capability = preg_replace('/\.{2,}/', '.', $capability) ?? '';
        $capability = preg_replace('/-{2,}/', '-', $capability) ?? '';
        $capability = trim($capability, '.-_');

        if ($capability === '' || !preg_match('/^[a-z0-9_-]+(?:\.[a-z0-9_-]+)+$/', $capability)) {
            return '';
        }

        return $capability;
    }

    private function humanizeSlug(string $value): string
    {
        $value = str_replace(['_', '-', '.'], ' ', strtolower($value));
        return ucwords(trim($value));
    }

    private function flattenCapabilities(array $capabilities): array
    {
        $flat = [];
        foreach ($capabilities as $caps) {
            $flat = array_merge($flat, $caps);
        }

        return array_values(array_unique($flat));
    }
}
