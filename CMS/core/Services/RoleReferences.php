<?php
/**
 * Verweise auf Rollen außerhalb von `users` und `role_permissions` (4.4.6): MFA-Zwang, SSO-Zuordnung und -Standardrolle,
 * Registrierungsrolle, KI-Kontingente, Downloads, Feldgruppen, Freigabestufen (4.5.1),
 * Upload-Seite (4.5.2), Bereichs- und Zugriffsregeln (4.6.1) speichern den Rollen-Slug selbst.
 *
 * Beim Umbenennen und Löschen einer Rolle ziehen sie in derselben Transaktion mit (`RolesModule`). Vorher blieb der alte Slug stehen:
 * Der MFA-Zwang galt für die umbenannte Rolle nicht mehr, und eine später neu angelegte Rolle mit dem alten Slug erbte Freigaben.
 * Forenrechte zieht `FeatureHooks\CommunityHooks` über `cms_role_renamed`/`cms_role_deleted` nach.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Auth\SSO\EntraSettings;
use CMS\Database;
use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\Access\ContentAccess;
use CMS\Services\AI\AiSettingsService;
use CMS\Services\Content\Access\ContentRuleRepository;
use CMS\Services\PublicUpload\PublicUploadSettings;
use CMS\Services\Security\MfaEnforcementService;

if (!defined('ABSPATH')) {
    exit;
}

final class RoleReferences
{
    /**
     * Einmal je Vorgang aufrufen, innerhalb der Transaktion; Fehler werfen, damit der Aufrufer alles zurücknimmt.
     *
     * @param string $to neuer Slug oder '' beim Löschen (Einträge entfallen; die Rolle neuer Konten wird `member`)
     * @return list<string> geänderte Bereiche: mfa, sso, registration, ai_quota, downloads, custom_fields, approval_stages, public_uploads, content_rules, access_rules
     */
    public static function replace(string $from, string $to): array
    {
        if ($from === '' || $from === $to) {
            return [];
        }

        $db = Database::instance();
        $prefix = $db->getPrefix();
        if (!self::tableExists($db, $prefix . 'settings')) {
            return [];
        }
        $settings = SettingsService::getInstance();
        SettingsService::flushGroupCache();
        $changed = [];
        $set = static function (string $group, string $key, mixed $value) use ($settings): void {
            if (!$settings->set($group, $key, $value)) {
                throw new \RuntimeException('Rollenverweis konnte nicht gespeichert werden: ' . $group . '.' . $key);
            }
        };

        $raw = $settings->get(MfaEnforcementService::SETTINGS_GROUP, MfaEnforcementService::SETTINGS_KEY_ROLES);
        $roles = self::replaceInList(self::decode($raw), $from, $to);
        if ($roles !== null) {
            $set(MfaEnforcementService::SETTINGS_GROUP, MfaEnforcementService::SETTINGS_KEY_ROLES, is_array($raw) ? $roles : (string) json_encode($roles));
            $changed[] = 'mfa';
        }

        $raw = $settings->get(EntraSettings::GROUP, 'role_mapping');
        $rules = self::decode($raw);
        $hit = false;
        foreach ($rules as $index => $rule) {
            if (is_array($rule) && strtolower(trim((string) ($rule['role'] ?? ''))) === $from) {
                $hit = true;
                if ($to === '') {
                    unset($rules[$index]);
                } else {
                    $rules[$index]['role'] = $to;
                }
            }
        }
        if ($hit) {
            $rules = array_values($rules);
            $set(EntraSettings::GROUP, 'role_mapping', is_array($raw) ? $rules : (string) json_encode($rules, JSON_UNESCAPED_SLASHES));
        }
        $defaultHit = $settings->getString(EntraSettings::GROUP, 'default_role') === $from;
        if ($defaultHit) {
            $set(EntraSettings::GROUP, 'default_role', $to !== '' ? $to : 'member');
        }
        if ($hit || $defaultHit) {
            $changed[] = 'sso';
        }

        $updated = $db->execute(
            "UPDATE {$prefix}settings SET option_value = ? WHERE option_name = 'member_default_role' AND option_value = ?",
            [$to !== '' ? $to : 'member', $from]
        )->rowCount();
        if ($updated > 0) {
            $changed[] = 'registration';
        }

        $quotas = self::decode($settings->get(AiSettingsService::GROUP_QUOTAS, 'roles'));
        if (array_key_exists($from, $quotas)) {
            if ($to !== '') {
                $quotas[$to] = $quotas[$from];
            }
            unset($quotas[$from]);
            $set(AiSettingsService::GROUP_QUOTAS, 'roles', $quotas);
            $changed[] = 'ai_quota';
        }

        if (self::replaceInDownloads($db, $prefix, $from, $to)) {
            $changed[] = 'downloads';
        }
        if (self::replaceInFieldGroups($db, $prefix, $from, $to)) {
            $changed[] = 'custom_fields';
        }
        if (self::replaceInStages($db, $prefix, $from, $to)) {
            $changed[] = 'approval_stages';
        }

        $roles = self::replaceInList(self::decode($settings->get(PublicUploadSettings::GROUP, 'login_roles')), $from, $to);
        if ($roles !== null) {
            $set(PublicUploadSettings::GROUP, 'login_roles', $roles);
            // Eine leere Liste hieße „jedes Konto“. War die gelöschte Rolle die einzige, schließt der Zugang stattdessen.
            if ($roles === []) {
                $set(PublicUploadSettings::GROUP, 'access_login', '0');
            }
            $changed[] = 'public_uploads';
        }

        $rules = ContentRuleRepository::getInstance();
        if (($to !== '' ? $rules->renameRole($from, $to) : $rules->deleteRole($from)) > 0) {
            $changed[] = 'content_rules';
        }

        $access = AccessRuleRepository::getInstance();
        if (($to !== '' ? $access->renameRole($from, $to) : $access->deleteRole($from)) > 0) {
            $changed[] = 'access_rules';
        }

        return $changed;
    }

    /** Caches verwerfen: nach dem Commit und nach einem Rollback. */
    public static function flush(): void
    {
        SettingsService::flushGroupCache();
        OptionStore::getInstance()->flush();
        ContentRuleRepository::flush();
        AccessRuleRepository::flush();
        ContentAccess::flush();
    }

    /** Eine leere Liste sperrt den Download weiter (`access_level` bleibt `roles`). */
    private static function replaceInDownloads(Database $db, string $prefix, string $from, string $to): bool
    {
        if (!self::tableExists($db, $prefix . 'downloads_items')) {
            return false;
        }
        $hit = false;
        foreach ($db->get_results("SELECT id, access_roles FROM {$prefix}downloads_items WHERE access_roles LIKE ?", ['%"' . $from . '"%']) ?: [] as $row) {
            $roles = self::replaceInList(self::decode($row->access_roles), $from, $to);
            if ($roles !== null) {
                $db->execute("UPDATE {$prefix}downloads_items SET access_roles = ? WHERE id = ?", [$roles !== [] ? (string) json_encode($roles) : null, (int) $row->id]);
                $hit = true;
            }
        }

        return $hit;
    }

    /** Ohne Rolle gälte die Feldgruppe für alle; war die gelöschte Rolle die einzige, bleibt die Gruppe den Administratoren. */
    private static function replaceInFieldGroups(Database $db, string $prefix, string $from, string $to): bool
    {
        if (!self::tableExists($db, $prefix . 'custom_field_groups')) {
            return false;
        }
        $hit = false;
        foreach ($db->get_results("SELECT id, settings_json FROM {$prefix}custom_field_groups WHERE settings_json LIKE ?", ['%"' . $from . '"%']) ?: [] as $row) {
            $settings = self::decode($row->settings_json);
            $roles = self::replaceInList((array) ($settings['locations']['roles'] ?? []), $from, $to);
            if ($roles !== null) {
                $settings['locations']['roles'] = $roles !== [] ? $roles : ['admin'];
                $db->execute(
                    "UPDATE {$prefix}custom_field_groups SET settings_json = ? WHERE id = ?",
                    [(string) json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (int) $row->id]
                );
                $hit = true;
            }
        }

        return $hit;
    }

    /**
     * Freigabestufen (`roles_json`) und die Stufen offener Durchläufe (`stages_json`, je Stufe der Schlüssel `roles`). War die gelöschte Rolle
     * die einzige, bleibt die Stufe den Administratoren; eine leere Liste ließe sie ganz entfallen.
     */
    private static function replaceInStages(Database $db, string $prefix, string $from, string $to): bool
    {
        if (!self::tableExists($db, $prefix . 'content_approval_stages') || !self::tableExists($db, $prefix . 'content_approval_runs')) {
            return false;
        }
        $hit = false;
        foreach ($db->get_results("SELECT id, roles_json FROM {$prefix}content_approval_stages WHERE roles_json LIKE ?", ['%"' . $from . '"%']) ?: [] as $row) {
            $roles = self::replaceInList(self::decode($row->roles_json), $from, $to);
            if ($roles !== null) {
                $db->execute("UPDATE {$prefix}content_approval_stages SET roles_json = ? WHERE id = ?", [(string) json_encode($roles ?: ['admin']), (int) $row->id]);
                $hit = true;
            }
        }
        foreach ($db->get_results("SELECT id, stages_json FROM {$prefix}content_approval_runs WHERE (status = 'pending' OR open_key IS NOT NULL) AND stages_json LIKE ?", ['%"' . $from . '"%']) ?: [] as $row) {
            $stages = self::decode($row->stages_json);
            $changed = false;
            foreach ($stages as $index => $stage) {
                $roles = is_array($stage) ? self::replaceInList((array) ($stage['roles'] ?? []), $from, $to) : null;
                if ($roles !== null) {
                    $stages[$index]['roles'] = $roles ?: ['admin'];
                    $changed = true;
                }
            }
            if ($changed) {
                $db->execute("UPDATE {$prefix}content_approval_runs SET stages_json = ? WHERE id = ?", [(string) json_encode($stages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (int) $row->id]);
                $hit = true;
            }
        }

        return $hit;
    }

    /**
     * @param array<mixed> $roles
     * @return list<mixed>|null null = die Rolle kommt nicht vor
     */
    private static function replaceInList(array $roles, string $from, string $to): ?array
    {
        if (!in_array($from, $roles, true)) {
            return null;
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $role): mixed => $role === $from ? $to : $role, $roles),
            static fn (mixed $role): bool => $role !== ''
        )));
    }

    /** @return array<mixed> */
    private static function decode(mixed $raw): array
    {
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($decoded) ? $decoded : [];
    }

    private static function tableExists(Database $db, string $table): bool
    {
        try {
            $db->execute("SELECT 1 FROM {$table} LIMIT 1");

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
