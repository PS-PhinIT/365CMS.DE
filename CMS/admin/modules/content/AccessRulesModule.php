<?php
declare(strict_types=1);

/**
 * Zugriffsregeln (4.6.1): Liste, Formular, Löschen mit Ersatzregel und Vorgaben für Kategorien und Inhaltstypen.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Services\Access\AccessChange;
use CMS\Services\Access\AccessEditor;
use CMS\Services\Access\AccessImpact;
use CMS\Services\Access\AccessRule;
use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\Access\AccessSummary;
use CMS\Services\Access\AccessText;
use CMS\Services\Access\ContentColumnWatch;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentEditPermission;

class AccessRulesModule
{
    private const TEMPLATES = ['logged_in', 'plan', 'group'];

    private AccessRuleRepository $rules;
    private int $userId;

    public function __construct()
    {
        $this->rules = AccessRuleRepository::getInstance();
        $this->userId = ContentEditPermission::currentUserId();
    }

    /** @return array<string, mixed> */
    public function requestContext(): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            return ['data' => []];
        }
        if (isset($_GET['new'])) {
            return $this->form(self::template(self::text($_GET, 'new')));
        }
        foreach (['rule', 'delete'] as $name) {
            if (isset($_GET[$name])) {
                $rule = $this->rules->find(self::number($_GET, $name)) ?? self::back(AccessText::get('error.gone'));

                return $name === 'rule' ? $this->form($rule) : $this->deletion($rule);
            }
        }
        if (isset($_GET['category']) && self::number($_GET, 'category') > 0) {
            return $this->defaultView('category', (string) self::number($_GET, 'category'));
        }
        if (isset($_GET['type']) && self::text($_GET, 'type') !== '') {
            return $this->defaultView('type', self::text($_GET, 'type'));
        }

        return ['data' => $this->listData()];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function handlePost(array $post): array
    {
        return match (self::text($post, 'action')) {
            'save' => $this->save($post),
            'copy' => $this->copy(self::number($post, 'rule')),
            'delete' => $this->delete($post),
            'save_default' => $this->saveDefault($post),
            default => ['success' => false, 'error' => AccessText::get('ui.unknown_action')],
        };
    }

    // ── Ansichten ───────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function listData(): array
    {
        $rules = [];
        $usages = $this->rules->usages(array_keys($this->rules->all()));
        foreach ($this->rules->all() as $id => $rule) {
            $rules[] = ['id' => $id, 'name' => $rule->name, 'valid' => $rule->valid, 'sentence' => AccessSummary::sentence($rule->conditions, $rule->valid), 'usage' => AccessText::usage($usages[$id])];
        }
        $types = [];
        foreach ($this->types() as $key => $label) {
            $types[] = ['key' => $key, 'label' => $label, 'rule' => (int) $this->rules->typeDefault($key), 'count' => AccessImpact::inheritingType($key)];
        }
        $categories = [];
        foreach ($this->rules->categories() as $id => $category) {
            if ($category['rule'] !== null) {
                $categories[] = ['id' => $id, 'name' => $category['name'], 'rule' => $category['rule'], 'count' => AccessImpact::inheritingCategory($id)];
            }
        }

        return [
            'ready' => $this->rules->hasColumn(ContentWorkflow::TYPE_POST),
            'rules' => $rules,
            'types' => $types,
            'categories' => $categories,
            'category_options' => $this->categoryTree(),
            'templates' => self::TEMPLATES,
            'sites' => $rules === [] ? [] : ContentColumnWatch::sites(),
        ];
    }

    /**
     * @param array<string, mixed>|null $values abgelehnte Eingaben
     * @return array<string, mixed>
     */
    private function form(AccessRule $rule, ?array $values = null, string $error = '', bool $conflict = false): array
    {
        $chosen = $values['conditions'] ?? $rule->conditions;
        $choices = [
            AccessRule::ROLE => AccessSummary::roles(),
            AccessRule::GROUP => AccessSummary::groups(),
            AccessRule::PLAN => AccessSummary::plans() === [] ? [] : [AccessRule::ANY_PLAN => AccessText::get('ui.any_plan')] + AccessSummary::plans(),
        ];
        $selected = array_fill_keys(AccessRule::KINDS, []);
        $gone = [];
        foreach ($chosen as $condition) {
            $selected[$condition['kind']][] = (string) $condition['value'];
            if (isset($choices[$condition['kind']]) && !isset($choices[$condition['kind']][$condition['value']])) {
                $gone[] = AccessSummary::condition($condition);
            }
        }

        return self::view('rule', AccessText::get($rule->id > 0 ? 'ui.edit_title' : 'ui.new_title'), [
            'id' => $rule->id,
            'version' => $values['version'] ?? $rule->version,
            'values' => ($values ?? []) + ['name' => $rule->name, 'notice_de' => $rule->noticeDe, 'notice_en' => $rule->noticeEn, 'button_url' => $rule->buttonUrl, 'index_teaser' => $rule->indexTeaser],
            'choices' => $choices,
            'selected' => $selected,
            'gone' => $gone,
            'sentence' => $rule->id > 0 ? AccessSummary::sentence($rule->conditions, $rule->valid) : '',
            'usage' => $rule->id > 0 ? AccessText::usage($this->rules->usage($rule->id)) : '',
            'templates' => $rule->id > 0 ? [] : self::TEMPLATES,
            'error' => $error,
            'conflict' => $conflict,
        ]);
    }

    /** @return array<string, mixed> */
    private function deletion(AccessRule $rule, string $error = ''): array
    {
        $usage = $this->rules->usage($rule->id);
        $replacements = [];
        foreach ($this->rules->all() as $id => $other) {
            if ($id !== $rule->id && $other->valid) {
                $replacements[(string) $id] = $other->name . ': ' . AccessSummary::sentence($other->conditions);
            }
        }

        return self::view('rule-delete', AccessText::get('ui.delete_title', ['name' => $rule->name]), ['id' => $rule->id, 'name' => $rule->name, 'version' => $rule->version, 'usage' => AccessText::usage($usage), 'blocks' => $usage['blocks'], 'replacements' => $replacements, 'error' => $error]);
    }

    /** @return array<string, mixed> */
    private function defaultView(string $kind, string $key, ?string $selected = null, string $error = ''): array
    {
        $target = $this->target($kind, $key) ?? self::back(AccessText::get($kind === 'category' ? 'ui.category_gone' : 'error.type'));

        return self::view('default', AccessText::get($kind === 'category' ? 'ui.default_category' : 'ui.default_type', ['name' => $target['label']]), [
            'kind' => $kind,
            'key' => $key,
            'count' => $kind === 'category' ? AccessImpact::inheritingCategory((int) $key) : AccessImpact::inheritingType($key),
            'options' => $target['options'],
            'selected' => $selected ?? ($target['rule'] === null ? '' : (string) $target['rule']),
            'loaded' => $target['rule'] === null ? '' : (string) $target['rule'],
            'error' => $error,
        ]);
    }

    // ── Aktionen ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function save(array $post): array
    {
        $id = self::number($post, 'rule');
        $rule = $id > 0 ? $this->rules->find($id) : null;
        if ($id > 0 && $rule === null) {
            return ['success' => false, 'error' => AccessText::get('error.gone')];
        }
        $input = [
            'name' => self::text($post, 'name'),
            'conditions' => self::conditions($post),
            'notice_de' => self::text($post, 'notice_de'),
            'notice_en' => self::text($post, 'notice_en'),
            'button_url' => self::text($post, 'button_url'),
            'index_teaser' => !empty($post['index_teaser']),
        ];
        $version = self::number($post, 'version');
        if ($rule !== null && $rule->version === $version && self::comparable($input['conditions']) !== self::comparable($rule->conditions)) {
            $blocks = $this->rules->usage($id)['blocks'];
            $question = AccessImpact::ofRule($id, $input['conditions'])->question($post, [
                'action' => AccessChange::ROUTE,
                'cancel' => AccessChange::ROUTE . '?rule=' . $id,
                'title' => AccessText::get('confirm.rule', ['name' => $rule->name]),
                'submit' => AccessText::get('confirm.save'),
                'active_page' => 'access-rules',
                'notes' => $blocks > 0 ? [AccessText::get($blocks === 1 ? 'confirm.blocks_one' : 'confirm.blocks', ['count' => $blocks])] : [],
            ]);
            // Ungültige Eingaben meldet das Formular, nicht erst die Seite nach der Rückfrage.
            if ($question !== null && $input['conditions'] !== [] && trim($input['name']) !== '') {
                return $question;
            }
        }
        $result = $this->rules->save($input, $this->userId, $id > 0 ? $id : null, $version);
        if (!$result['success']) {
            $rule ??= new AccessRule(0, '', []);

            return $this->inline($this->form($rule, $input + ['version' => $version], (string) $result['error'], !empty($result['conflict'])), (string) $result['error']);
        }

        return ['success' => true, 'message' => AccessText::get('ui.saved', ['name' => trim($input['name'])]), '__redirect' => AccessChange::ROUTE];
    }

    /** @return array<string, mixed> */
    private function copy(int $id): array
    {
        $result = $this->rules->copy($id, $this->userId);

        return $result['success'] ? ['success' => true, 'message' => AccessText::get('ui.copied'), '__redirect' => AccessChange::ROUTE . '?rule=' . (int) $result['id']] : $result;
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function delete(array $post): array
    {
        $id = self::number($post, 'rule');
        $rule = $this->rules->find($id);
        if ($rule === null) {
            return ['success' => false, 'error' => AccessText::get('error.gone')];
        }
        $replacement = self::number($post, 'replacement') ?: null;
        if ($replacement !== null && $rule->version === self::number($post, 'version')) {
            $question = AccessImpact::ofReplacement($id, $replacement)->question($post, [
                'action' => AccessChange::ROUTE,
                'cancel' => AccessChange::ROUTE . '?delete=' . $id,
                'title' => AccessText::get('ui.delete_title', ['name' => $rule->name]),
                'submit' => AccessText::get('confirm.delete'),
                'active_page' => 'access-rules',
            ]);
            if ($question !== null) {
                return $question;
            }
        }
        $result = $this->rules->delete($id, self::number($post, 'version'), $this->userId, $replacement);
        if (!$result['success']) {
            $current = $this->rules->find($id);

            return $current === null ? $result : $this->inline($this->deletion($current, (string) $result['error']), (string) $result['error']);
        }

        return ['success' => true, 'message' => AccessText::get($result['replaced'] > 0 ? 'ui.deleted_replaced' : 'ui.deleted', ['name' => $rule->name]), '__redirect' => AccessChange::ROUTE];
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function saveDefault(array $post): array
    {
        $kind = self::text($post, 'kind') === 'category' ? 'category' : 'type';
        $key = self::text($post, 'key');
        $target = $this->target($kind, $key);
        $rule = AccessSummary::parse($post[AccessEditor::FIELD] ?? null);
        $loaded = AccessSummary::parse($post[AccessEditor::FIELD_LOADED] ?? null);
        if ($target === null || $rule === false) {
            return ['success' => false, 'error' => AccessText::get($target !== null ? 'bulk.choose' : ($kind === 'category' ? 'ui.category_gone' : 'error.type'))];
        }
        $page = AccessChange::ROUTE . '?' . http_build_query([$kind => $key]);
        if ($loaded !== $target['rule'] && $rule !== $target['rule']) {
            return ['success' => false, 'error' => AccessText::get('ui.default_conflict'), '__redirect' => $page];
        }
        $impact = $kind === 'category' ? AccessImpact::ofCategoryRule((int) $key, $rule) : AccessImpact::ofTypeDefault($key, $rule);
        $question = $impact->question($post, [
            'action' => AccessChange::ROUTE,
            'cancel' => $page,
            'title' => AccessText::get($kind === 'category' ? 'ui.default_category' : 'ui.default_type', ['name' => $target['label']]),
            'submit' => AccessText::get('confirm.save'),
            'active_page' => 'access-rules',
        ]);
        if ($question !== null) {
            return $question;
        }
        $result = $kind === 'category'
            ? $this->rules->assign(AccessRuleRepository::TYPE_CATEGORY, [(int) $key], $rule, $this->userId)
            : $this->rules->setTypeDefault($key, $rule, $this->userId);

        return $result['success']
            ? ['success' => true, 'message' => AccessText::get($impact->affected === 1 ? 'ui.default_saved_one' : 'ui.default_saved', ['count' => $impact->affected]), '__redirect' => AccessChange::ROUTE]
            : $result + ['__redirect' => $page];
    }

    // ── Hilfen ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** Vorlage als Regel, die es noch nicht gibt. */
    private static function template(string $name): AccessRule
    {
        $name = in_array($name, self::TEMPLATES, true) ? $name : '';
        $condition = match ($name) {
            'logged_in' => ['kind' => AccessRule::LOGGED_IN, 'value' => ''],
            'plan' => ['kind' => AccessRule::PLAN, 'value' => (string) array_key_first(AccessSummary::plans())],
            'group' => ['kind' => AccessRule::GROUP, 'value' => (string) array_key_first(AccessSummary::groups())],
            default => null,
        };
        $missing = $condition === null || ($name !== 'logged_in' && $condition['value'] === '');
        $label = match (true) {
            $missing => '',
            $name === 'logged_in' => AccessText::get('ui.template.logged_in'),
            $name === 'plan' => AccessSummary::plans()[$condition['value']],
            default => AccessSummary::groups()[$condition['value']],
        };

        return new AccessRule(0, $label, $missing ? [] : [$condition]);
    }

    /** @return array<string, string> Schlüssel => Name */
    private function types(): array
    {
        $types = [ContentWorkflow::TYPE_POST => AccessText::get('ui.posts'), ContentWorkflow::TYPE_PAGE => AccessText::get('ui.pages')];
        foreach (ContentTypeRepository::getInstance()->all() as $definition) {
            $types[$definition->key] = $definition->label;
        }

        return $types;
    }

    /** @return array{label: string, rule: int|null, options: array<array-key, string>}|null */
    private function target(string $kind, string $key): ?array
    {
        if ($kind === 'category') {
            $category = $this->rules->categories()[(int) $key] ?? null;

            return $category === null ? null : ['label' => $category['name'], 'rule' => $category['rule'], 'options' => AccessSummary::options(AccessText::get('ui.inherit_category'))];
        }
        $label = $this->types()[$key] ?? null;
        if ($label === null) {
            return null;
        }
        $options = AccessSummary::options(AccessText::get('option.public'));
        unset($options['0']);

        return ['label' => $label, 'rule' => $this->rules->typeDefault($key) ?: null, 'options' => $options];
    }

    /** @return array<int, string> Kategorien als Baum für die Auswahl, Unterkategorien eingerückt */
    private function categoryTree(): array
    {
        $tree = $this->rules->categories();
        $options = [];
        $add = static function (int $parent, int $depth) use (&$add, &$options, $tree): void {
            foreach ($tree as $id => $category) {
                $under = isset($tree[$category['parent']]) && $category['parent'] !== $id ? $category['parent'] : 0;
                if ($under === $parent && !isset($options[$id])) {
                    $options[$id] = str_repeat('– ', $depth) . $category['name'];
                    $add($id, $depth + 1);
                }
            }
        };
        $add(0, 0);

        return $options;
    }

    /** @param array<string, mixed> $post @return list<array{kind: string, value: string}> */
    private static function conditions(array $post): array
    {
        $conditions = empty($post['logged_in']) ? [] : [['kind' => AccessRule::LOGGED_IN, 'value' => '']];
        foreach ([AccessRule::ROLE => 'roles', AccessRule::GROUP => 'groups', AccessRule::PLAN => 'plans'] as $kind => $field) {
            foreach (is_array($post[$field] ?? null) ? $post[$field] : [] as $value) {
                if (is_string($value) && $value !== '') {
                    $conditions[] = ['kind' => $kind, 'value' => $value];
                }
            }
        }

        return $conditions;
    }

    /** @param list<array{kind: string, value: string}> $conditions @return list<string> */
    private static function comparable(array $conditions): array
    {
        $keys = array_map(static fn (array $condition): string => $condition['kind'] . ':' . $condition['value'], $conditions);
        sort($keys);

        return $keys;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private static function view(string $name, string $title, array $data): array
    {
        return ['section' => $name, 'view_file' => dirname(__DIR__, 2) . '/views/access/' . $name . '.php', 'page_title' => $title, 'data' => $data];
    }

    /** @param array<string, mixed> $context @return array<string, mixed> Formular mit den Eingaben und dem Fehler noch einmal zeigen */
    private function inline(array $context, string $error): array
    {
        return ['success' => false, 'error' => $error, 'render_inline' => true, 'runtime_context' => $context];
    }

    private static function back(string $error): never
    {
        $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => $error];
        header('Location: ' . AccessChange::ROUTE, true, 303);
        exit;
    }

    /** @param array<string, mixed> $values */
    private static function text(array $values, string $name): string
    {
        return is_string($values[$name] ?? null) ? trim($values[$name]) : '';
    }

    /** @param array<string, mixed> $values */
    private static function number(array $values, string $name): int
    {
        return is_scalar($values[$name] ?? null) ? max(0, (int) $values[$name]) : 0;
    }
}
