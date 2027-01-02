<?php
/**
 * Wie viele Inhalte eine Änderung an Regel, Kategorie oder Vorgabe betrifft und wie viele dadurch für mehr Personen lesbar werden (4.6.1).
 *
 * Verglichen werden zwei Stände von Regeln, Kategorien und Vorgaben; gezählt wird je Tabelle in einer gruppierten Abfrage. Ausgenommene
 * Seiten und der Papierkorb zählen nicht. Bei Inhalten mit Zeitangabe zählt jede neue Bedingung als Öffnen ({@see ContentAccess::admitsMore()}),
 * denn sie bringt ihren eigenen Beginn mit. Nicht gezählt werden einzelne Blöcke im Text; die nennt `AccessRuleRepository::usage()`.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Database;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Types\ContentTypeRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type State array{rules: array<int, list<array{kind: string, value: string}>|null>, tree: array<int, array{parent: int, rule: int|null}>, types: array<string, int|null>, moved: array<int, int>}
 */
final readonly class AccessImpact
{
    /** Formularfeld der Bestätigung */
    public const FIELD_CONFIRMED = 'access_confirmed';

    private function __construct(
        /** Inhalte, deren wirksame Regel sich ändert, ohne Papierkorb */
        public int $affected = 0,
        /** davon veröffentlichte, geplante und private, die danach mehr Personen lesen dürfen */
        public int $opened = 0,
    ) {
    }

    /**
     * Bedingungen einer Regel ändern.
     *
     * @param list<array{kind: string, value: string}> $conditions
     */
    public static function ofRule(int $ruleId, array $conditions): self
    {
        return self::compare(static function (array $state) use ($ruleId, $conditions): array {
            $state['rules'][$ruleId] = $conditions === [] ? null : $conditions;

            return $state;
        });
    }

    /** Regel löschen und durch eine andere ersetzen. */
    public static function ofReplacement(int $ruleId, int $replacementId): self
    {
        return self::compare(static function (array $state) use ($ruleId, $replacementId): array {
            $state['rules'][$ruleId] = $state['rules'][$replacementId] ?? null;

            return $state;
        });
    }

    /** Vorgabe einer Kategorie ändern; null = erbt. */
    public static function ofCategoryRule(int $categoryId, ?int $ruleId): self
    {
        return self::ofCategory($categoryId, static fn (array $node): array => ['rule' => $ruleId] + $node);
    }

    /** Kategorie unter eine andere hängen; 0 = oberste Ebene. */
    public static function ofCategoryParent(int $categoryId, int $parentId): self
    {
        return self::ofCategory($categoryId, static fn (array $node): array => ['parent' => $parentId] + $node);
    }

    /**
     * Kategorien löschen. Beiträge und Seiten wechseln in die Ersatzkategorie, Unterkategorien auf die oberste Ebene. Ohne Ersatz erben
     * Seiten nur noch vom Typ.
     *
     * @param array<int, int> $replacements gelöschte Kategorie => Ersatz, 0 = keine
     */
    public static function ofCategoryDeletion(array $replacements): self
    {
        return self::compare(static function (array $state) use ($replacements): array {
            foreach ($replacements as $id => $replacement) {
                unset($state['tree'][$id]);
                $state['moved'][$id] = $replacement;
            }
            foreach ($state['tree'] as $id => $node) {
                if (isset($replacements[$node['parent']])) {
                    $state['tree'][$id]['parent'] = 0;
                }
            }

            return $state;
        });
    }

    /** Vorgabe eines Typs ändern; null = keine. */
    public static function ofTypeDefault(string $type, ?int $ruleId): self
    {
        return self::compare(static function (array $state) use ($type, $ruleId): array {
            $state['types'][$type] = $ruleId;

            return $state;
        });
    }

    /** Inhalte, die ihre Angabe von dieser Kategorie erben, auch über Unterkategorien ohne eigene Angabe; ohne Papierkorb. */
    public static function inheritingCategory(int $categoryId): int
    {
        $tree = self::current()['tree'];
        $ids = [$categoryId];
        for ($index = 0; $index < count($ids); $index++) {
            foreach ($tree as $id => $node) {
                if ($node['parent'] === $ids[$index] && $node['rule'] === null && !in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
        }
        $count = 0;
        foreach ([ContentWorkflow::TYPE_POST, ContentWorkflow::TYPE_PAGE] as $type) {
            foreach (self::groups($type) as $group) {
                $count += $group['rule'] === null && in_array($group['category'], $ids, true) ? $group['count'] : 0;
            }
        }

        return $count;
    }

    /** Inhalte eines Typs, für die seine Vorgabe gilt oder gälte; ohne Papierkorb. */
    public static function inheritingType(string $type): int
    {
        $state = self::current();
        $count = 0;
        foreach (self::groups($type) as $group) {
            $count += $group['type'] === $type && $group['rule'] === null && self::fromTree($state['tree'], $group['category']) === null ? $group['count'] : 0;
        }

        return $count;
    }

    /**
     * Rückfrage vor einer Änderung, die Inhalte für mehr Personen lesbar macht. Die Bestätigung gilt nur für die genannte Zahl: Ändert sie
     * sich bis zum Absenden, fragt die Seite noch einmal. Nutzbar als Antwort der Verwaltungsseite, ohne Skript.
     *
     * @param array<string, mixed> $post abgeschickte Eingaben; sie kommen als versteckte Felder mit
     * @param array{action: string, cancel: string, title: string, submit: string, active_page: string, notes?: list<string>} $page
     * @return array<string, mixed>|null null: keine Rückfrage nötig oder schon bestätigt
     */
    public function question(array $post, array $page): ?array
    {
        $notes = $page['notes'] ?? [];
        $expected = $this->opened . '-' . substr(hash('sha256', implode("\n", $notes)), 0, 12);
        if (($this->opened === 0 && $notes === []) || ($post[self::FIELD_CONFIRMED] ?? null) === $expected) {
            return null;
        }
        $fields = [];
        $collect = static function (array $values, string $prefix) use (&$collect, &$fields): void {
            foreach ($values as $name => $value) {
                $name = $prefix === '' ? (string) $name : "{$prefix}[{$name}]";
                if (is_array($value)) {
                    $collect($value, $name);
                } elseif (is_scalar($value)) {
                    $fields[] = [$name, (string) $value];
                }
            }
        };
        $collect(array_diff_key($post, [self::FIELD_CONFIRMED => 1, 'csrf_token' => 1]), '');
        $fields[] = [self::FIELD_CONFIRMED, $expected];

        return [
            'success' => true,
            'type' => 'warning',
            'message' => AccessText::get('confirm.pending'),
            'render_inline' => true,
            'runtime_context' => [
                'section' => 'access',
                'view_file' => ABSPATH . 'admin/views/access/confirm.php',
                'page_title' => $page['title'],
                'active_page' => $page['active_page'],
                'page_assets' => [],
                'data' => ['fields' => $fields, 'notes' => [...($this->opened > 0 ? [self::openedText($this->opened)] : []), ...$notes]] + $page,
            ],
        ];
    }

    /** „3 Inhalte werden für mehr Personen lesbar.“ */
    public static function openedText(int $count): string
    {
        return AccessText::get($count === 1 ? 'confirm.opened_one' : 'confirm.opened', ['count' => $count]);
    }

    // ── Intern ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param \Closure(array{parent: int, rule: int|null}): array{parent: int, rule: int|null} $change */
    private static function ofCategory(int $categoryId, \Closure $change): self
    {
        return self::compare(static function (array $state) use ($categoryId, $change): array {
            if (isset($state['tree'][$categoryId])) {
                $state['tree'][$categoryId] = $change($state['tree'][$categoryId]);
            }

            return $state;
        });
    }

    /** @param \Closure(State): State $change */
    private static function compare(\Closure $change): self
    {
        $before = self::current();
        $after = $change($before);
        if (!RuleFlags::hasAccessRules() && !array_any([...array_values($after['types']), ...array_column($after['tree'], 'rule')], static fn (?int $rule): bool => (int) $rule > 0)) {
            return new self();
        }
        $affected = $opened = 0;
        foreach ([ContentWorkflow::TYPE_POST, ContentWorkflow::TYPE_PAGE, RightsSubject::TYPE_ENTRY] as $type) {
            foreach (self::groups($type) as $group) {
                [$from, $to] = [self::conditions($before, $group), self::conditions($after, $group)];
                if ($from === $to) {
                    continue;
                }
                $affected += $group['count'];
                $opens = $to === [] || ($to !== null && ($from === null || ($from !== [] && ContentAccess::admitsMore($from, $to, $group['scheduled']))));
                $opened += $opens && ContentStatus::isPublishing($group['status']) ? $group['count'] : 0;
            }
        }

        return new self($affected, $opened);
    }

    /** @return State */
    private static function current(): array
    {
        $repository = AccessRuleRepository::getInstance();
        $types = [ContentWorkflow::TYPE_POST => $repository->typeDefault(ContentWorkflow::TYPE_POST), ContentWorkflow::TYPE_PAGE => $repository->typeDefault(ContentWorkflow::TYPE_PAGE)];
        foreach (ContentTypeRepository::getInstance()->all() as $definition) {
            $types[$definition->key] = $definition->accessRuleId;
        }

        return [
            'rules' => array_map(static fn (AccessRule $rule): ?array => $rule->valid ? $rule->conditions : null, $repository->all()),
            'tree' => $repository->categories(),
            'types' => $types,
            'moved' => [],
        ];
    }

    /**
     * Bedingungen, die für diese Inhalte gelten.
     *
     * @param State $state
     * @param array{rule: int|null, category: int, type: string, status: string, count: int} $group
     * @return list<array{kind: string, value: string}>|null leer = öffentlich, null = gesperrt
     */
    private static function conditions(array $state, array $group): ?array
    {
        $category = $state['moved'][$group['category']] ?? $group['category'];
        $rule = $group['rule'] ?? self::fromTree($state['tree'], $category) ?? $state['types'][$group['type']] ?? null;

        return (int) $rule > 0 ? $state['rules'][$rule] ?? null : [];
    }

    /** @param array<int, array{parent: int, rule: int|null}> $tree */
    private static function fromTree(array $tree, int $category): ?int
    {
        $seen = [];
        for ($id = $category; isset($tree[$id]) && !isset($seen[$id]); $id = $tree[$id]['parent']) {
            if ($tree[$id]['rule'] !== null) {
                return $tree[$id]['rule'];
            }
            $seen[$id] = true;
        }

        return null;
    }

    /**
     * Inhalte nach Angabe, Kategorie oder Typ und Status.
     *
     * @return list<array{rule: int|null, category: int, type: string, status: string, scheduled: bool, count: int}>
     */
    private static function groups(string $type): array
    {
        $db = Database::instance();
        $repository = AccessRuleRepository::getInstance();
        $table = $db->getPrefix() . AccessRuleRepository::table($type);
        if (!$db->tableExists($table)) {
            return [];
        }
        $rule = $repository->hasColumn($type) ? 'access_rule_id' : 'NULL';
        $part = RightsSubject::hasCategories($type) ? 'category_id' : 'content_type_id';
        $where = "status <> 'trash'";
        if ($type === ContentWorkflow::TYPE_PAGE) {
            $exempt = $repository->exemptPageIds();
            $where .= " AND slug NOT IN ('" . implode("', '", AccessRuleRepository::EXEMPT_SLUGS) . "')" . ($exempt !== [] ? ' AND id NOT IN (' . implode(', ', $exempt) . ')' : '');
        }
        $scheduled = $repository->hasSchedule($type) ? '(COALESCE(' . AccessSchedule::AFTER . ', 0) > 0 OR ' . AccessSchedule::FOR . ' IS NOT NULL)' : '0';
        $groups = [];
        foreach ($db->get_results("SELECT {$rule} AS rule_id, {$part} AS part, status, {$scheduled} AS scheduled, COUNT(*) AS n FROM {$table} WHERE {$where} GROUP BY rule_id, part, status, scheduled") ?: [] as $row) {
            $key = $part === 'content_type_id' ? ContentTypeRepository::getInstance()->find((int) $row->part)->key ?? '' : $type;
            $groups[] = [
                'rule' => $row->rule_id === null ? null : (int) $row->rule_id,
                'category' => $part === 'category_id' ? (int) $row->part : 0,
                'type' => $key,
                'status' => (string) $row->status,
                'scheduled' => (int) $row->scheduled === 1,
                'count' => (int) $row->n,
            ];
        }

        return $groups;
    }
}
