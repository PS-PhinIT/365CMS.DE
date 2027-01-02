<?php
/**
 * Freigabestufen je Inhaltstyp (4.5.1): lesen, prüfen, speichern.
 *
 * Die Stufen stehen in `content_approval_stages`. Welche Typen Stufen haben, steht zusätzlich in einer Einstellung, die jede Anfrage
 * ohnehin liest. Ohne Stufen kostet die Frage danach deshalb keine Abfrage. Laufende Durchläufe behalten ihre Stufen
 * ({@see ApprovalRunService}).
 *
 * @package CMSv2\Core\Services\Content\Approval
 */

declare(strict_types=1);

namespace CMS\Services\Content\Approval;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\CollaborationData;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\OptionStore;
use CMS\Services\UserService;

if (!defined('ABSPATH')) {
    exit;
}

final class ApprovalStages
{
    /** JSON-Liste der Typen mit Stufen */
    public const SETTING_TYPES = 'setting_content_approval_types';
    public const MAX_STAGES = 5;
    public const MAX_APPROVALS = 5;
    public const NAME_MAX = 80;
    public const ROLE_ADMIN = 'admin';

    private function __construct()
    {
    }

    /** Bezeichnung `content_approvals.<name>` aus der Sprachdatei. @internal */
    public static function text(string $name, string|int ...$args): string
    {
        $text = (string) __('content_approvals.' . $name);

        return $args === [] ? $text : vsprintf($text, $args);
    }

    // ── Lesen ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<string> Typen mit Stufen */
    public static function types(): array
    {
        $value = function_exists('get_option') ? get_option(self::SETTING_TYPES, '') : '';
        $types = is_array($value) ? $value : ($value === '' || !is_string($value) ? [] : json_decode($value, true));

        return array_values(array_filter(is_array($types) ? $types : [], is_string(...)));
    }

    public static function isActive(string $type): bool
    {
        return in_array($type, self::types(), true);
    }

    /**
     * Stufen eines Typs in ihrer Reihenfolge. Fehlen sie trotz der Einstellung, entscheidet ein Admin: Ein Schaden an den Daten darf die
     * Freigabe nicht aufheben.
     *
     * @return list<array{position: int, name: string, roles: list<string>, min_approvals: int}>
     */
    public static function of(string $type): array
    {
        if (!self::isActive($type)) {
            return [];
        }
        $db = Database::instance();
        $rows = $db->get_results(
            "SELECT position, name, roles_json, min_approvals FROM {$db->getPrefix()}content_approval_stages WHERE site_id = 1 AND content_type = ? ORDER BY position",
            [$type]
        ) ?: [];
        $stages = [];
        foreach ($rows as $row) {
            $stages[] = self::stage(count($stages) + 1, (string) $row->name, (array) json_decode((string) $row->roles_json, true), (int) $row->min_approvals);
        }

        return $stages !== [] ? $stages : [self::stage(1, self::text('stage_default'), [self::ROLE_ADMIN], 1)];
    }

    /**
     * @internal
     * @param array<mixed> $roles
     * @return array{position: int, name: string, roles: list<string>, min_approvals: int}
     */
    public static function stage(int $position, string $name, array $roles, int $approvals): array
    {
        return [
            'position' => $position,
            'name' => $name,
            'roles' => array_values(array_unique(array_filter($roles, static fn (mixed $role): bool => is_string($role) && $role !== ''))),
            'min_approvals' => max(1, min(self::MAX_APPROVALS, $approvals)),
        ];
    }

    // ── Wer entscheidet ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Darf diese Rolle die Stufe entscheiden? Sie muss zur Stufe gehören (ein Admin gehört zu jeder), den Inhalt bearbeiten dürfen und bei
     * der letzten Stufe auch veröffentlichen. Wer schon beteiligt war, prüft {@see ApprovalRunService}.
     *
     * Seit 4.6.1 zählt auch der Bereich der Rolle: „bearbeiten“, bei der letzten Stufe „veröffentlichen“, jeweils für die Sprache. Ohne Inhalt
     * lautet die Frage, ob die Rolle das irgendwo darf.
     *
     * @param list<string> $roles Rollen der Stufe
     * @param int $userId Konto, das entscheidet; nur nötig, wenn eine Regel auf eigene Inhalte beschränkt
     * @param ReviewScope|null $scope wie `$subject`, mit den Sprachen und der Zielkategorie einer Arbeitsfassung
     */
    public static function roleDecides(string $type, string $role, array $roles, bool $last, string $locale = '', ?RightsSubject $subject = null, int $userId = 0, ?ReviewScope $scope = null): bool
    {
        if ($role === '' || ($role !== self::ROLE_ADMIN && !in_array($role, $roles, true))) {
            return false;
        }
        $edit = match ($type) {
            ContentWorkflow::TYPE_POST => 'edit_all_posts',
            ContentWorkflow::TYPE_PAGE => 'manage_pages',
            default => ContentTypeRepository::getInstance()->byKey($type)?->manageCapability() ?? '',
        };

        if ($edit === '' || !self::roleCan($role, $edit)
            || ($locale !== '' && !self::roleCan($role, 'manage_translations'))
            || ($last && !self::roleCan($role, ContentWorkflow::capabilityFor($type)))) {
            return false;
        }
        $actor = RightsActor::forRole($role, $userId);
        if (!ContentRights::restricts($actor, $type)) {
            return true;
        }
        $action = $last ? ContentRights::PUBLISH : ContentRights::EDIT;
        if ($scope !== null) {
            return $scope->allows($actor, $action);
        }
        $locale = $locale !== '' ? $locale : ContentRights::MAIN_LOCALE;

        return $subject !== null ? ContentRights::withinRules($actor, $action, $subject, $locale)->allowed : ContentRights::allowsAny($actor, $action, $type, $locale);
    }

    public static function roleCan(string $role, string $capability): bool
    {
        return $role === self::ROLE_ADMIN || ($role !== '' && function_exists('cms_load_role_capabilities') && !empty(cms_load_role_capabilities($role)[$capability]));
    }

    /**
     * Stufen, die niemand oder nur ein einziges Konto entscheiden kann. Ist dieses Konto beteiligt, kommt der Inhalt nicht weiter.
     *
     * @param list<array{position: int, name: string, roles: list<string>, min_approvals: int}>|null $stages ohne Angabe die gespeicherten
     * @return list<string> Sätze für die Oberfläche
     */
    public static function warnings(string $type, ?array $stages = null): array
    {
        $stages ??= self::of($type);
        if ($stages === []) {
            return [];
        }
        $db = Database::instance();
        $roles = [];
        foreach ($db->get_results("SELECT role, COUNT(*) AS amount FROM {$db->getPrefix()}users WHERE status = 'active' GROUP BY role") ?: [] as $row) {
            $roles[(string) $row->role] = (int) $row->amount;
        }
        $warnings = [];
        foreach ($stages as $stage) {
            $last = $stage['position'] === count($stages);
            $accounts = array_sum(array_filter($roles, static fn (int $amount, string $role): bool => self::roleDecides($type, $role, $stage['roles'], $last), ARRAY_FILTER_USE_BOTH));
            if ($accounts < $stage['min_approvals']) {
                $warnings[] = self::text('warn_few', $stage['position'], $stage['name'], $stage['min_approvals'], $accounts);
            } elseif ($accounts === 1) {
                $warnings[] = self::text('warn_one', $stage['position'], $stage['name']);
            }
        }

        return $warnings;
    }

    // ── Speichern ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Stufen eines Typs ersetzen; eine leere Liste schaltet sie ab. Laufende Durchläufe behalten ihre Stufen. Beim Einschalten bekommen
     * schon eingereichte Inhalte einen Durchlauf, beim Abschalten enden die offenen.
     *
     * @param list<array{name: string, roles: array<mixed>, min_approvals: int}> $stages
     * @return array{success: bool, error?: string, message?: string, changed?: bool}
     */
    public static function save(string $type, array $stages, int $userId): array
    {
        if (!ContentWorkflow::isSupportedType($type)) {
            return ['success' => false, 'error' => self::text('type_unknown')];
        }
        if (!ApprovalRunService::available()) {
            return ['success' => false, 'error' => self::text('unavailable')];
        }
        $known = UserService::getInstance()->getAvailableRoles();
        $clean = [];
        foreach ($stages as $stage) {
            $name = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags($stage['name']))), 0, self::NAME_MAX);
            $entry = self::stage(count($clean) + 1, $name, $stage['roles'], (int) $stage['min_approvals']);
            $error = match (true) {
                $name === '' => self::text('invalid_name', $entry['position']),
                $entry['roles'] === [] || array_diff($entry['roles'], array_keys($known)) !== [] => self::text('invalid_roles', $entry['position']),
                $stage['min_approvals'] < 1 || $stage['min_approvals'] > self::MAX_APPROVALS => self::text('invalid_approvals', $entry['position'], self::MAX_APPROVALS),
                default => null,
            };
            if ($error !== null) {
                return ['success' => false, 'error' => $error];
            }
            $clean[] = $entry;
        }
        if (count($clean) > self::MAX_STAGES) {
            return ['success' => false, 'error' => self::text('too_many', self::MAX_STAGES)];
        }

        $before = self::of($type);
        if ($before === $clean) {
            return ['success' => true, 'changed' => false];
        }
        $db = Database::instance();
        $types = array_values(array_unique($clean !== [] ? [...self::types(), $type] : array_diff(self::types(), [$type])));
        Transaction::run($db, static function () use ($db, $type, $clean, $types): void {
            $table = $db->getPrefix() . 'content_approval_stages';
            $now = date('Y-m-d H:i:s');
            $db->execute("DELETE FROM {$table} WHERE site_id = 1 AND content_type = ?", [$type]);
            foreach ($clean as $stage) {
                $db->execute(
                    "INSERT INTO {$table} (site_id, content_type, position, name, roles_json, min_approvals, created_at, updated_at) VALUES (1, ?, ?, ?, ?, ?, ?, ?)",
                    [$type, $stage['position'], $stage['name'], json_encode($stage['roles'], JSON_UNESCAPED_UNICODE), $stage['min_approvals'], $now, $now]
                );
            }
            self::writeTypes($db, $types);
        });
        OptionStore::getInstance()->flush();

        $runs = ApprovalRunService::getInstance();
        $message = self::text($clean !== [] ? 'stages_saved' : 'stages_off', ContentWorkflow::typeLabel($type));
        $context = ['before' => $before, 'after' => $clean];
        if ($clean === []) {
            $context['closed_runs'] = $runs->closeType($type);
            $message .= $context['closed_runs'] > 0 ? ' ' . self::text('stages_off_closed', $context['closed_runs']) : '';
        } elseif ($before === []) {
            $context['started_runs'] = $runs->backfill();
        }
        ContentWorkflow::instance()->forgetPending();
        AuditLogger::instance()->log(
            AuditLogger::CAT_SETTING,
            $clean === [] ? 'content.approval_stages_disabled' : ($before === [] ? 'content.approval_stages_enabled' : 'content.approval_stages_changed'),
            ($clean === [] ? 'Freigabestufen abgeschaltet: ' : ($before === [] ? 'Freigabestufen eingeschaltet: ' : 'Freigabestufen geändert: ')) . $type,
            'content_type',
            null,
            ['content_type' => $type, 'user_id' => $userId] + $context,
            $clean === [] ? 'warning' : 'info'
        );

        return ['success' => true, 'changed' => true, 'message' => $message];
    }

    /** Ein gelöschter Inhaltstyp verliert auch seine Stufen. */
    public static function forget(string $type): void
    {
        $db = Database::instance();
        if (ApprovalRunService::available()) {
            CollaborationData::deleteStages($db, $type);
        }
        if (self::isActive($type)) {
            self::writeTypes($db, array_values(array_diff(self::types(), [$type])));
            OptionStore::getInstance()->flush();
        }
    }

    /** @param list<string> $types */
    private static function writeTypes(Database $db, array $types): void
    {
        $table = $db->getPrefix() . 'settings';
        $value = (string) json_encode($types);
        // Ohne `update_option()`: Ein Fehler muss die Transaktion abbrechen.
        if ((int) $db->get_var("SELECT COUNT(*) FROM {$table} WHERE option_name = ?", [self::SETTING_TYPES]) > 0) {
            $db->execute("UPDATE {$table} SET option_value = ?, autoload = 1 WHERE option_name = ?", [$value, self::SETTING_TYPES]);
        } else {
            $db->execute("INSERT INTO {$table} (option_name, option_value, autoload) VALUES (?, ?, 1)", [self::SETTING_TYPES, $value]);
        }
    }
}
