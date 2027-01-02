<?php
/**
 * Dieselbe Entscheidung wie ContentRights::decide(), als SQL-Bedingung für Listen, Zähler und Suche (4.6.1).
 *
 * Beide Wege nutzen denselben Umfang des Rechts am Typ, dieselben Regeln und dieselbe Liste abgedeckter Kategorien. Die Suite
 * `TESTS/content-rights` vergleicht sie über zufällige Regeln und Inhalte.
 *
 *   $scope = RightsScope::forType(RightsActor::current(), ContentRights::VIEW, 'post', 'p');
 *   $db->get_results("SELECT … FROM posts p WHERE {$scope->sql} AND …", [...$scope->params, …]);
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\Types\ContentTypeRepository;

if (!defined('ABSPATH')) {
    exit;
}

final readonly class RightsScope
{
    private const ALL = '1 = 1';
    private const NONE = '1 = 0';

    /**
     * @param string $sql Bedingung über die Zeilen der Inhaltstabelle, geklammert oder ein einzelner Vergleich
     * @param list<int> $params
     */
    private function __construct(public string $sql, public array $params)
    {
    }

    /**
     * Inhalte eines Typs, an denen `$actor` die Aktion ausführen darf. Bei eigenen Inhaltstypen gehört `content_type_id` zur Bedingung.
     *
     * @param string $alias Alias von `posts`, `pages` oder `content_entries` in der Abfrage
     */
    public static function forType(RightsActor $actor, string $action, string $type, string $alias = '', ?string $locale = null, ?string $fieldGroup = null): self
    {
        $column = self::prefix($alias);
        $level = ContentRights::level($actor, $action, $type);
        if ($level === ContentRights::LEVEL_NONE) {
            return new self(self::NONE, []);
        }
        $conditions = $params = [];
        if (!RightsSubject::hasCategories($type)) {
            $conditions[] = $column . 'content_type_id = ' . (int) ContentTypeRepository::getInstance()->byKey($type)?->id;
        }
        if ($level === ContentRights::LEVEL_OWN) {
            if ($actor->userId <= 0) {
                return new self(self::NONE, []);
            }
            $conditions[] = $column . 'author_id = ?';
            $params[] = $actor->userId;
        }
        if (ContentRights::restricts($actor, $type)) {
            [$sql, $ruleParams] = self::rules($actor, $action, $type, $column, $locale, $fieldGroup);
            if ($sql === self::NONE) {
                return new self(self::NONE, []);
            }
            if ($sql !== self::ALL) {
                $conditions[] = $sql;
                array_push($params, ...$ruleParams);
            }
        }

        return $conditions === [] ? new self(self::ALL, []) : new self(count($conditions) === 1 ? $conditions[0] : '(' . implode(' AND ', $conditions) . ')', $params);
    }

    /** Einträge aller eigenen Inhaltstypen. */
    public static function forEntries(RightsActor $actor, string $action, string $alias = '', ?string $locale = null, ?string $fieldGroup = null): self
    {
        $parts = $params = [];
        foreach (ContentTypeRepository::getInstance()->all() as $type) {
            $scope = self::forType($actor, $action, $type->key, $alias, $locale, $fieldGroup);
            if (!$scope->isEmpty()) {
                $parts[] = $scope->sql;
                array_push($params, ...$scope->params);
            }
        }

        return $parts === [] ? new self(self::NONE, []) : new self('(' . implode(' OR ', $parts) . ')', $params);
    }

    /**
     * Was das angemeldete Konto in den Listen der Verwaltung sieht. Ohne Bereichsregeln und ohne das Recht `content.editors` alles, wie
     * bisher; ob es die Seite öffnen darf, prüft sie selbst.
     */
    public static function visible(string $type, string $alias = ''): self
    {
        $actor = RightsActor::current();

        return ContentRights::restricts($actor, $type) || DelegatedAdminAccess::isEditor() ? self::forType($actor, ContentRights::VIEW, $type, $alias) : new self(self::ALL, []);
    }

    /** Wie `visible()` für Einträge aller eigenen Inhaltstypen. */
    public static function visibleEntries(string $alias = ''): self
    {
        $actor = RightsActor::current();

        return ContentRights::restrictsAny($actor) || DelegatedAdminAccess::isEditor() ? self::forEntries($actor, ContentRights::VIEW, $alias) : new self(self::ALL, []);
    }

    /** Kein einziger Inhalt? Dann lässt sich die Abfrage sparen. */
    public function isEmpty(): bool
    {
        return $this->sql === self::NONE;
    }

    /** Jeder Inhalt dieses Typs? */
    public function isUnrestricted(): bool
    {
        return $this->sql === self::ALL;
    }

    /** @return array{string, list<int>} */
    private static function rules(RightsActor $actor, string $action, string $type, string $column, ?string $locale, ?string $fieldGroup): array
    {
        $repository = ContentRuleRepository::getInstance();
        $parts = $params = [];
        foreach ($actor->role() === '' ? [] : $repository->rulesFor($actor->role(), $type) ?? [] as $rule) {
            if (!$rule->valid || $rule->refusal($action, $locale === '' ? ContentRights::MAIN_LOCALE : $locale, $fieldGroup) !== null) {
                continue;
            }
            $area = self::area($repository, $rule, $type, $column);
            if ($area === self::NONE || ($rule->ownOnly && $actor->userId <= 0)) {
                continue;
            }
            if (!$rule->ownOnly) {
                if ($area === self::ALL) {
                    return [self::ALL, []];
                }
                $parts[] = $area;
                continue;
            }
            $parts[] = $area === self::ALL ? $column . 'author_id = ?' : "({$area} AND {$column}author_id = ?)";
            $params[] = $actor->userId;
        }

        return match (count($parts)) {
            0 => [self::NONE, []],
            1 => [$parts[0], $params],
            default => ['(' . implode(' OR ', $parts) . ')', $params],
        };
    }

    /** Kategorien einer Regel; die Nummern kommen als Ganzzahlen aus der Datenbank. */
    private static function area(ContentRuleRepository $repository, ContentRule $rule, string $type, string $column): string
    {
        if ($rule->categoryMode === ContentRule::MODE_ALL) {
            return self::ALL;
        }
        if (!RightsSubject::hasCategories($type)) {
            return $rule->includeUncategorized ? self::ALL : self::NONE;
        }
        $ids = array_keys($repository->coveredCategories($rule));
        $covered = $ids === [] ? null : $column . 'category_id IN (' . implode(', ', $ids) . ')';
        $without = $rule->includeUncategorized ? "{$column}category_id IS NULL OR {$column}category_id = 0" : null;

        return match (true) {
            $covered === null && $without === null => self::NONE,
            $without === null => $covered,
            default => '(' . ($covered === null ? '' : $covered . ' OR ') . $without . ')',
        };
    }

    private static function prefix(string $alias): string
    {
        if ($alias !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
            throw new \InvalidArgumentException('Ungültiger Tabellenalias.');
        }

        return $alias === '' ? '' : $alias . '.';
    }
}
