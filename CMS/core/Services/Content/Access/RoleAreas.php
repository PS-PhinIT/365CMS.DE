<?php
declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Types\ContentTypeRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bereiche einer Rolle für die Rollenverwaltung (4.6.1): Inhaltstypen mit ihren Regeln, Hinweise auf wirkungslose Regeln, Vorlagen und die
 * Auswahllisten des Formulars. Liest nur; Regeln schreibt ContentRuleRepository.
 */
final class RoleAreas
{
    /** @var list<string> Vorlagen; sie füllen nur das Formular aus (D46-32) */
    public const TEMPLATES = ['department', 'translation', 'seo'];

    private function __construct()
    {
    }

    /** @return array<string, string> Inhaltstyp => Name in der Mehrzahl */
    public static function types(): array
    {
        $types = [ContentWorkflow::TYPE_POST => RightsText::get('area.posts'), ContentWorkflow::TYPE_PAGE => RightsText::get('area.pages')];
        foreach (ContentTypeRepository::getInstance()->all() as $type) {
            $types[$type->key] = RightsText::get('area.entries', ['type' => $type->label]);
        }

        return $types;
    }

    /**
     * Je Inhaltstyp eine Karte.
     *
     * @return array<string, array{label: string, rules: list<ContentRule>, summary: string, warnings: list<array{text: string, capability: string}>}>
     */
    public static function cards(string $role): array
    {
        $cards = [];
        foreach (self::types() as $type => $label) {
            $rules = ContentRuleRepository::getInstance()->rulesFor($role, $type);
            $cards[$type] = [
                'label' => $label,
                'rules' => $rules ?? [],
                'summary' => $rules === null ? RightsText::get('reason.unavailable') : self::summary($role, $type, $label, $rules),
                'warnings' => self::warnings($role, $type, $rules ?? []),
            ];
        }

        return $cards;
    }

    /** „2 Regeln: News (alles), Technik (ansehen).“ oder der Satz ohne Regel. */
    public static function sentence(string $role, string $type): string
    {
        $rules = ContentRuleRepository::getInstance()->rulesFor($role, $type);

        return $rules === null ? RightsText::get('reason.unavailable') : self::summary($role, $type, self::types()[$type] ?? $type, $rules);
    }

    /**
     * Hinweise zur Rolle selbst.
     *
     * @return list<string>
     */
    public static function roleNotes(string $role): array
    {
        return ContentRuleRepository::getInstance()->forRole($role) !== [] && ApprovalStages::roleCan($role, 'blocks.reusable') ? [RightsText::get('area.note_blocks')] : [];
    }

    /** Was ohne Regel gilt, für die Rückfrage vor dem Löschen der letzten und die Meldung danach. */
    public static function withoutRules(string $role, string $type): string
    {
        $label = self::types()[$type] ?? $type;

        return match (self::level($role, ContentRights::EDIT, $type)) {
            ContentRights::LEVEL_ALL => RightsText::get('area.last_all', ['items' => $label]),
            ContentRights::LEVEL_OWN => RightsText::get('area.last_own', ['items' => $label]),
            default => RightsText::get('area.last_none'),
        };
    }

    /** @return array<string, string> Feldgruppe => Name, in der Reihenfolge des Formulars */
    public static function fieldGroups(string $type): array
    {
        $known = array_flip(FieldGroups::map($type));
        $groups = [];
        foreach (ContentRights::FIELD_GROUPS as $group) {
            if (isset($known[$group]) && $group !== ContentRights::FIELD_CUSTOM) {
                $groups[$group] = RightsText::fieldGroup($group);
            }
        }
        $custom = self::customGroups($type);
        if ($custom !== []) {
            $groups[ContentRights::FIELD_CUSTOM] = RightsText::get('area.custom_all');
            foreach ($custom as $group => $data) {
                $groups[$group] = RightsText::get('area.custom_one', ['name' => $data['name']]);
            }
        }

        return $groups;
    }

    /** @return array<string, array{name: string, roles: list<string>}> `custom:<slug>` => Name und Rollen der Feldgruppe; ohne Rollen: alle */
    public static function customGroups(string $type): array
    {
        $slugs = array_column(\CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository::getInstance()->groups(), 'slug', 'id');
        $groups = [];
        foreach (CustomFieldService::getInstance()->editorGroups($type) as $group) {
            $groups[ContentRights::FIELD_CUSTOM . ':' . $slugs[$group['id']]] = ['name' => $group['name'], 'roles' => $group['locations']['roles']];
        }

        return $groups;
    }

    /** @return array<string, string> */
    public static function locales(): array
    {
        $locales = array_values(array_unique([...LocaleRegistry::COLUMN_LOCALES, ...LocaleRegistry::additional()]));

        return array_combine($locales, array_map(LocaleRegistry::label(...), $locales));
    }

    /**
     * Kategorien als Baum. Eine Kategorie ohne lesbare Elternkategorie steht oben, auch bei einer fehlerhaften Verkettung.
     *
     * @return list<array{id: int, name: string, children: list<mixed>}>
     */
    public static function categoryTree(): array
    {
        $categories = ContentRuleRepository::getInstance()->categories();
        $children = [];
        foreach ($categories as $id => $node) {
            $children[isset($categories[$node['parent']]) ? $node['parent'] : 0][$id] = $node['name'];
        }
        $seen = [];
        $build = static function (array $nodes) use (&$build, &$seen, $children): array {
            uasort($nodes, strnatcasecmp(...));
            $tree = [];
            foreach ($nodes as $id => $name) {
                if (!isset($seen[$id])) {
                    $seen[$id] = true;
                    $tree[] = ['id' => $id, 'name' => $name, 'children' => $build($children[$id] ?? [])];
                }
            }

            return $tree;
        };
        $tree = $build($children[0] ?? []);

        return [...$tree, ...$build(array_map(static fn (array $node): string => $node['name'], array_diff_key($categories, $seen)))];
    }

    /** @return list<string> Vorlagen, die zu diesem Typ passen */
    public static function templates(string $type): array
    {
        return RightsSubject::hasCategories($type) ? self::TEMPLATES : array_values(array_diff(self::TEMPLATES, ['department']));
    }

    /**
     * Startwerte des Formulars, in der Form von ContentRuleRepository::save().
     *
     * @return array<string, mixed>
     */
    public static function defaults(string $type, string $template = ''): array
    {
        $values = [
            'name' => '', 'category_mode' => ContentRule::MODE_ALL, 'category_ids' => [], 'include_children' => true, 'include_uncategorized' => false, 'own_only' => false,
            'actions' => array_values(array_diff(ContentRights::ACTIONS, [ContentRights::DELETE])), 'locales' => null, 'fields' => null,
        ];
        if (!in_array($template, self::templates($type), true)) {
            return $values;
        }
        $foreign = array_values(array_diff(array_keys(self::locales()), [ContentRights::MAIN_LOCALE]));

        return match ($template) {
            'department' => ['category_mode' => ContentRule::MODE_SELECTED],
            'translation' => ['actions' => [ContentRights::VIEW, ContentRights::EDIT], 'locales' => array_slice($foreign, 0, 1)],
            default => ['actions' => [ContentRights::VIEW, ContentRights::EDIT], 'fields' => array_values(array_intersect(['slug', 'seo'], array_keys(self::fieldGroups($type))))],
        } + ['name' => RightsText::get('area.template.' . $template)] + $values;
    }

    /** @param list<ContentRule> $rules */
    private static function summary(string $role, string $type, string $label, array $rules): string
    {
        if ($rules !== []) {
            return RightsText::get(count($rules) === 1 ? 'area.rule_one' : 'area.rule_many', ['count' => count($rules), 'rules' => implode(', ', array_map(RuleSummary::named(...), $rules))]);
        }

        return match (self::level($role, ContentRights::EDIT, $type)) {
            ContentRights::LEVEL_ALL => RightsText::get('area.free_all', ['items' => $label]),
            ContentRights::LEVEL_OWN => RightsText::get('area.free_own', ['items' => $label]),
            default => RightsText::get('area.free_none', ['items' => $label]),
        };
    }

    /**
     * @param list<ContentRule> $rules
     * @return list<array{text: string, capability: string}> `capability`: Zeile der Matrix, leer ohne
     */
    private static function warnings(string $role, string $type, array $rules): array
    {
        $warnings = [];
        $missing = $type === ContentWorkflow::TYPE_POST ? 'edit_all_posts' : ($type === ContentWorkflow::TYPE_PAGE ? 'manage_pages' : (string) ContentTypeRepository::getInstance()->byKey($type)?->manageCapability());
        if (self::level($role, ContentRights::EDIT, $type) === ContentRights::LEVEL_NONE) {
            $warnings[] = ['text' => RightsText::get($rules === [] ? 'area.warn_capability' : 'area.warn_capability_rules', ['capability' => $missing]), 'capability' => $missing];
        } elseif (RightsSubject::hasCategories($type) && !ApprovalStages::roleCan($role, DelegatedAdminAccess::EDITORS_CAPABILITY)) {
            $warnings[] = ['text' => RightsText::get('area.warn_editors'), 'capability' => DelegatedAdminAccess::EDITORS_CAPABILITY];
        }
        $publish = ContentWorkflow::capabilityFor($type);
        if (!ApprovalStages::roleCan($role, $publish) && array_filter($rules, static fn (ContentRule $rule): bool => in_array(ContentRights::PUBLISH, $rule->actions, true)) !== []) {
            $warnings[] = ['text' => RightsText::get('area.warn_publish', ['capability' => $publish]), 'capability' => $publish];
        }
        foreach ($rules as $rule) {
            if (RuleSummary::coversNothing($rule)) {
                $warnings[] = ['text' => RightsText::get($rule->valid ? 'area.warn_empty' : 'area.warn_broken', ['rule' => $rule->name]), 'capability' => ''];
            }
        }

        return $warnings;
    }

    private static function level(string $role, string $action, string $type): int
    {
        return ContentRights::level(RightsActor::forRole($role), $action, $type);
    }
}
