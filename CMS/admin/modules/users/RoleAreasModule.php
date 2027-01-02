<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Database;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\ContentRule;
use CMS\Services\Content\Access\ContentRuleRepository;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsCheck;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RightsText;
use CMS\Services\Content\Access\RoleAreas;
use CMS\Services\Content\Access\RuleSummary;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\UserService;

/**
 * Rollenverwaltung, Reiter „Bereiche“ und „Rechte prüfen“ (4.6.1). Regeln speichert ContentRuleRepository samt Audit-Eintrag; die Rechte des
 * Kontos prüft `admin/roles.php` und hier jede schreibende Aktion noch einmal.
 */
final class RoleAreasModule
{
    private const MAX_CHOICES = 20;

    // ── Lesen ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function areas(array $query): array
    {
        $role = $this->role($query, 'role');
        $data = ['roles' => $this->roles(), 'role' => $role, 'is_admin_role' => $role === RightsActor::ROLE_ADMIN, 'cards' => [], 'notes' => [], 'form' => null, 'delete' => null];
        if ($data['is_admin_role']) {
            return $data;
        }
        $rule = ($id = $this->number($query, 'rule')) > 0 ? ContentRuleRepository::getInstance()->find($id) : null;
        $delete = ($id = $this->number($query, 'delete')) > 0 ? ContentRuleRepository::getInstance()->find($id) : null;
        $type = $this->text($query, 'new');
        if ($rule !== null) {
            $data['role'] = $rule->role;
            $data['form'] = $this->form($rule->role, $rule->contentType, $this->values($rule), $rule->id, $rule->version);
        } elseif (isset(RoleAreas::types()[$type])) {
            $data['form'] = $this->form($role, $type, RoleAreas::defaults($type, $this->text($query, 'template')));
        } elseif ($delete !== null) {
            $data['role'] = $delete->role;
            $rules = ContentRuleRepository::getInstance()->rulesFor($delete->role, $delete->contentType) ?? [];
            $last = count($rules) === 1;
            $data['delete'] = [
                'rule' => $delete,
                'details' => $delete->valid ? RuleSummary::details($delete) : [],
                'text' => $last ? RightsText::get('ui.delete_last') . ' ' . RoleAreas::withoutRules($delete->role, $delete->contentType) : RightsText::get('ui.delete_others'),
            ];
        } else {
            $data['cards'] = RoleAreas::cards($role);
            $data['notes'] = RoleAreas::roleNotes($role);
        }

        return $data;
    }

    /**
     * Formular nach einem abgelehnten Speichern, mit den Eingaben.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $result aus saveRule()
     * @return array<string, mixed>
     */
    public function rejected(array $post, array $result): array
    {
        $input = $this->input($post);
        $form = $this->form((string) $input['role'], (string) $input['content_type'], $input, $this->number($post, 'rule'), $this->number($post, 'version'));

        return ['roles' => $this->roles(), 'role' => $form['role'], 'is_admin_role' => false, 'cards' => [], 'notes' => [], 'delete' => null,
            'form' => ['error' => (string) $result['error'], 'conflict' => !empty($result['conflict'])] + $form];
    }

    /**
     * „Rechte prüfen“.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function check(array $query): array
    {
        $types = RoleAreas::types();
        $locales = RoleAreas::locales();
        $data = [
            'roles' => $this->roles(), 'types' => $types, 'locales' => $locales,
            'role' => $this->role($query, 'role'), 'account' => $this->text($query, 'account'), 'content' => $this->text($query, 'content'), 'own' => $this->text($query, 'own') === '1',
            'type' => isset($types[$this->text($query, 'type')]) ? $this->text($query, 'type') : (string) array_key_first($types),
            'locale' => isset($locales[$this->text($query, 'locale')]) ? $this->text($query, 'locale') : ContentRights::MAIN_LOCALE,
            'error' => '', 'choices' => [], 'result' => null,
        ];
        if (!array_key_exists('content', $query)) {
            return $data;
        }
        $account = $data['account'] !== '' ? $this->account($data['account']) : null;
        $contents = $this->contents($data['type'], $data['content']);
        $data['error'] = match (true) {
            $data['account'] !== '' && $account === null => RightsText::get('ui.check_account_missing'),
            $data['content'] === '' => RightsText::get('ui.check_content_empty'),
            $contents === [] => RightsText::get('ui.check_content_missing'),
            default => '',
        };
        if ($data['error'] !== '' || count($contents) > 1) {
            $data['choices'] = $data['error'] === '' ? $contents : [];

            return $data;
        }
        $subject = RightsSubject::load($data['type'], (int) array_key_first($contents));
        if ($subject === null) {
            return ['error' => RightsText::get('ui.check_content_missing')] + $data;
        }
        $actor = $account !== null ? RightsActor::forUser($account['id']) : RightsActor::forRole($data['role'], $data['own'] ? $subject->authorId : 0);
        $roleLabel = $this->roles()[$actor->role()] ?? RightsText::role($actor->role());
        $data['result'] = [
            'title' => RightsText::get('ui.check_result', [
                'who' => $account !== null ? RightsText::get('ui.check_result_account', ['name' => $account['name'], 'role' => $roleLabel]) : RightsText::get('ui.check_result_role', ['role' => $roleLabel]),
                'title' => $contents[$subject->id],
                'locale' => $locales[$data['locale']],
            ]),
            'admin' => $actor->isAdmin(),
            'content_id' => $subject->id,
        ] + RightsCheck::run($actor, $subject, $data['locale']);

        return $data;
    }

    /**
     * Zeilen für den Rollenvergleich.
     *
     * @return array<string, array{string, string}> Inhaltstyp => Satz je Rolle
     */
    public static function comparison(string $from, string $to): array
    {
        $rows = [];
        foreach (RoleAreas::types() as $type => $label) {
            $rows[$label] = array_map(static fn (string $role): string => $role === RightsActor::ROLE_ADMIN ? RightsText::get('error.admin') : RoleAreas::sentence($role, $type), [$from, $to]);
        }

        return $rows;
    }

    // ── Schreiben ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $post
     * @return array{success: bool, message?: string, error?: string, conflict?: bool, role?: string}
     */
    public function saveRule(array $post): array
    {
        if (!Auth::instance()->isAdmin()) {
            return ['success' => false, 'error' => RightsText::get('error.role')];
        }
        $input = $this->input($post);
        $id = $this->number($post, 'rule');
        $result = ContentRuleRepository::getInstance()->save($input, (int) (Auth::getCurrentUser()->id ?? 0), $id > 0 ? $id : null, $this->number($post, 'version'));

        return $result['success'] ? ['success' => true, 'message' => RightsText::get('ui.saved'), 'role' => (string) $input['role']] : $result;
    }

    /**
     * @param array<string, mixed> $post
     * @return array{success: bool, message?: string, error?: string, conflict?: bool, role?: string}
     */
    public function deleteRule(array $post): array
    {
        if (!Auth::instance()->isAdmin()) {
            return ['success' => false, 'error' => RightsText::get('error.role')];
        }
        $id = $this->number($post, 'rule');
        $rule = ContentRuleRepository::getInstance()->find($id);
        $result = ContentRuleRepository::getInstance()->delete($id, $this->number($post, 'version'), (int) (Auth::getCurrentUser()->id ?? 0));
        $role = $rule !== null ? $rule->role : $this->text($post, 'role');
        if (!$result['success']) {
            return ['role' => $role] + $result;
        }

        return ['success' => true, 'role' => $role, 'message' => RightsText::get('ui.deleted') . (!empty($result['last']) && $rule !== null ? ' ' . RoleAreas::withoutRules($role, $rule->contentType) : '')];
    }

    // ── Innenleben ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function form(string $role, string $type, array $values, int $id = 0, int $version = 0): array
    {
        $fields = RoleAreas::fieldGroups($type);
        // Eine inzwischen gelöschte Gruppe eigener Felder bleibt sichtbar, sonst fiele sie beim Speichern still weg.
        foreach ($values['fields'] ?? [] as $group) {
            $fields += [$group => RightsText::fieldGroup($group)];
        }

        return [
            'role' => $role, 'type' => $type, 'type_label' => RoleAreas::types()[$type] ?? $type, 'id' => $id, 'version' => $version, 'values' => $values,
            'has_categories' => RightsSubject::hasCategories($type), 'categories' => RightsSubject::hasCategories($type) ? RoleAreas::categoryTree() : [],
            'locales' => RoleAreas::locales(), 'fields' => $fields, 'templates' => $id > 0 ? [] : RoleAreas::templates($type), 'error' => '', 'conflict' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function values(ContentRule $rule): array
    {
        return [
            'name' => $rule->name, 'category_mode' => $rule->categoryMode, 'category_ids' => $rule->categoryIds, 'include_children' => $rule->includeChildren || $rule->categoryMode === ContentRule::MODE_ALL,
            'include_uncategorized' => $rule->includeUncategorized, 'own_only' => $rule->ownOnly, 'actions' => $rule->actions, 'locales' => $rule->locales, 'fields' => $rule->fields,
        ];
    }

    /**
     * Eingabe in der Form von ContentRuleRepository::save(); dort wird sie geprüft.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function input(array $post): array
    {
        $list = static fn (string $key): array => array_values(array_filter(is_array($post[$key] ?? null) ? $post[$key] : [], is_string(...)));

        return [
            'role' => $this->text($post, 'role'),
            'content_type' => $this->text($post, 'content_type'),
            'name' => $this->text($post, 'name'),
            'category_mode' => $this->text($post, 'category_mode') ?: ContentRule::MODE_ALL,
            'category_ids' => array_map(intval(...), $list('category_ids')),
            'include_children' => $this->text($post, 'include_children') === '1',
            'include_uncategorized' => $this->text($post, 'include_uncategorized') === '1',
            'own_only' => $this->text($post, 'scope') === 'own',
            'actions' => $list('actions'),
            'locales' => $this->text($post, 'locale_mode') === 'selected' ? $list('locales') : null,
            'fields' => $this->text($post, 'field_mode') === 'selected' ? $list('fields') : null,
        ];
    }

    /** @return array<string, string> */
    private function roles(): array
    {
        return UserService::getInstance()->getAvailableRoles();
    }

    /** @param array<string, mixed> $query */
    private function role(array $query, string $key): string
    {
        $roles = $this->roles();
        $role = $this->text($query, $key);

        return isset($roles[$role]) ? $role : (isset($roles['editor']) ? 'editor' : (string) array_key_first($roles));
    }

    /** @return array{id: int, name: string}|null */
    private function account(string $value): ?array
    {
        $db = Database::instance();
        $row = $db->get_row("SELECT id, username FROM {$db->getPrefix()}users WHERE username = ? OR id = ? ORDER BY username = ? DESC LIMIT 1", [$value, ctype_digit($value) ? (int) $value : 0, $value]);

        return $row ? ['id' => (int) $row->id, 'name' => (string) $row->username] : null;
    }

    /** @return array<int, string> Nummer => Titel; genaue Treffer gehen vor */
    private function contents(string $type, string $value): array
    {
        if ($value === '') {
            return [];
        }
        $db = Database::instance();
        [$table, $where, $params] = match (true) {
            $type === 'post' => ['posts', '', []],
            $type === 'page' => ['pages', '', []],
            default => ['content_entries', 'content_type_id = ? AND ', [(int) ContentTypeRepository::getInstance()->byKey($type)?->id]],
        };
        $select = "SELECT id, title FROM {$db->getPrefix()}{$table} WHERE {$where}";
        $exact = ctype_digit($value) ? $db->get_results($select . 'id = ?', [...$params, (int) $value]) : $db->get_results($select . 'slug = ? LIMIT 2', [...$params, $value]);
        $like = '%' . addcslashes($value, '%_\\') . '%';
        $rows = $exact ?: $db->get_results($select . '(title LIKE ? OR slug LIKE ?) ORDER BY id DESC LIMIT ' . self::MAX_CHOICES, [...$params, $like, $like]);
        $contents = [];
        foreach ($rows ?: [] as $row) {
            $contents[(int) $row->id] = trim((string) $row->title) !== '' ? (string) $row->title : '#' . (int) $row->id;
        }

        return $contents;
    }

    /** @param array<string, mixed> $source */
    private function text(array $source, string $key): string
    {
        return is_scalar($source[$key] ?? null) ? trim((string) $source[$key]) : '';
    }

    /** @param array<string, mixed> $source */
    private function number(array $source, string $key): int
    {
        return max(0, (int) $this->text($source, $key));
    }
}
