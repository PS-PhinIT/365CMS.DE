<?php
/**
 * „Deine Inhalte“ im Mitgliederbereich (4.6.2, K462-19): veröffentlichte Inhalte mit Zugriffsregel, deren Bedingung die angemeldete Person
 * erfüllt, getrennt nach „jetzt frei“ und „demnächst“.
 *
 * Inhalte mit dem Status „Privat“ fehlen ganz, ihr Titel ist vertraulich. Abgelaufene fehlen ebenfalls. Was der Filter
 * `cms_content_access_decision` sperrt, steht nicht in der Liste; die Zahl kennt ihn nicht.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Database;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Publication;
use CMS\Services\Content\Translation\EnglishTextReader;
use CMS\Services\Content\Types\ContentTypeDefinition;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentLocalizationService;
use CMS\Services\PermalinkService;

if (!defined('ABSPATH')) {
    exit;
}

final class MemberContents
{
    public const PER_PAGE = 20;

    private const TYPES = [ContentWorkflow::TYPE_POST, ContentWorkflow::TYPE_PAGE, RightsSubject::TYPE_ENTRY];

    private function __construct()
    {
    }

    /**
     * Eine Seite der Liste. Jetzt freie Inhalte stehen nach Datum, die neuesten zuerst; künftige nach dem Tag der Freigabe.
     *
     * @return array{items: list<array{title: string, url: string, type: string, opens: string, closes: string}>, total: int, page: int, pages: int}
     *     `type`: `post`, `page` oder Name des Inhaltstyps; `opens` und `closes` als `Y-m-d` oder ''. `closes` ist der letzte freie Tag
     */
    public static function page(bool $upcoming, int $page, string $locale): array
    {
        $sources = self::sources($upcoming, $locale);
        $empty = ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        if ($sources === []) {
            return $empty;
        }
        $union = implode(' UNION ALL ', $sources);
        $db = Database::instance();
        $total = (int) $db->get_var("SELECT COUNT(*) FROM ({$union}) c");
        if ($total === 0) {
            return $empty;
        }
        $pages = (int) ceil($total / self::PER_PAGE);
        $page = max(1, min($pages, $page));
        $order = $upcoming ? 'wait ASC, kind ASC, id ASC' : 'shown_at DESC, kind ASC, id DESC';
        $found = $db->get_results("SELECT kind, id, wait FROM ({$union}) c ORDER BY {$order} LIMIT " . self::PER_PAGE . ' OFFSET ' . ($page - 1) * self::PER_PAGE) ?: [];

        return ['items' => self::items($found, $upcoming, $locale), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * Veröffentlichte Inhalte, die erst ab einem Tag der Mitgliedschaft frei sind, mit ihrer wirksamen Regel. Ohne Blick auf eine Person:
     * Für {@see MemberDigest}, der für jede einzeln urteilt.
     *
     * @internal
     * @return list<array{type: string, row: object, rule: AccessRule, schedule: AccessSchedule, title: string, url: string}>
     */
    public static function scheduled(string $locale): array
    {
        $db = Database::instance();
        $repository = AccessRuleRepository::getInstance();
        $types = [];
        foreach (ContentTypeRepository::getInstance()->active() as $definition) {
            $types[$definition->id] = $definition->key;
        }
        $contents = [];
        foreach (self::TYPES as $type) {
            $table = $db->getPrefix() . AccessRuleRepository::table($type);
            $entry = $type === RightsSubject::TYPE_ENTRY;
            if (!$db->tableExists($table) || !$repository->hasSchedule($type) || ($entry && $types === [])) {
                continue;
            }
            $rows = $db->get_results(
                'SELECT c.id, ' . EnglishTextReader::columns($type, 'c', ['title', 'slug']) . ', c.published_at, c.created_at' . ContentAccess::columnsSql('c', $type)
                . " FROM {$table} c WHERE " . Publication::sql('c') . ' AND c.' . AccessSchedule::AFTER . ' > 0'
                . ($entry ? ' AND c.content_type_id IN (' . implode(', ', array_keys($types)) . ')' : '') . ' ORDER BY COALESCE(c.published_at, c.created_at) DESC, c.id DESC'
            ) ?: [];
            foreach ($rows as $row) {
                $origin = $repository->origin($entry ? $types[(int) $row->content_type_id] : $type, $row->access_rule_id === null ? null : (int) $row->access_rule_id, (int) ($row->category_id ?? 0), (int) $row->id, (string) $row->slug);
                $rule = $origin['source'] === 'unavailable' ? null : $repository->find((int) $origin['rule']);
                $title = (string) preg_replace('/\s+/u', ' ', self::title($row, $locale));
                if ($rule !== null && $rule->valid && $rule->hasBegin() && $title !== '') {
                    $contents[] = ['type' => $type, 'row' => $row, 'rule' => $rule, 'schedule' => AccessSchedule::ofRow((array) $row), 'title' => $title, 'url' => self::url($row, $type, $locale)];
                }
            }
        }

        return $contents;
    }

    /** @return list<string> je Tabelle eine Abfrage mit kind, id, wait und shown_at */
    private static function sources(bool $upcoming, string $locale): array
    {
        if (!RuleFlags::hasAccessRules()) {
            return [];
        }
        $db = Database::instance();
        $sources = [];
        foreach (self::TYPES as $kind => $type) {
            $table = $db->getPrefix() . AccessRuleRepository::table($type);
            $titles = $locale === 'en' ? explode(', ', EnglishTextReader::columns($type, 'c', ['title'])) : ['c.title'];
            $titles = array_map(static fn (string $column): string => $column . " <> ''", $titles);
            $own = $db->tableExists($table) ? ContentAccess::memberSql('c', $type, $upcoming) : null;
            if ($own === null) {
                continue;
            }
            $where = Publication::sql('c') . ' AND ' . $own['where'] . ' AND (' . implode(' OR ', $titles) . ')';
            if ($type === RightsSubject::TYPE_ENTRY) {
                $types = array_map(static fn (ContentTypeDefinition $definition): int => $definition->id, array_values(ContentTypeRepository::getInstance()->active()));
                if ($types === []) {
                    continue;
                }
                $where .= ' AND c.content_type_id IN (' . implode(', ', $types) . ')';
            }
            $sources[] = "SELECT {$kind} AS kind, c.id, {$own['days']} AS wait, COALESCE(c.published_at, c.created_at) AS shown_at FROM {$table} c WHERE {$where}";
        }

        return $sources;
    }

    /**
     * @param list<object> $found
     * @return list<array{title: string, url: string, type: string, opens: string, closes: string}>
     */
    private static function items(array $found, bool $upcoming, string $locale): array
    {
        $db = Database::instance();
        $items = [];
        foreach (self::TYPES as $kind => $type) {
            $ids = [];
            foreach ($found as $position => $row) {
                if ((int) $row->kind === $kind) {
                    $ids[(int) $row->id] = $position;
                }
            }
            if ($ids === []) {
                continue;
            }
            $rows = $db->get_results(
                'SELECT c.id, ' . EnglishTextReader::columns($type, 'c', ['title', 'slug']) . ', c.published_at, c.created_at' . ContentAccess::columnsSql('c', $type)
                . " FROM {$db->getPrefix()}" . AccessRuleRepository::table($type) . ' c WHERE c.id IN (' . implode(', ', array_keys($ids)) . ')'
            ) ?: [];
            foreach (ContentAccess::decideRows($rows, $type) as $key => $decision) {
                $row = $rows[$key];
                // Nur der Filter kann hier noch sperren.
                if ($decision->reason === AccessDecision::FILTER || $decision->isHidden()) {
                    continue;
                }
                $position = $ids[(int) $row->id];
                $items[$position] = [
                    'title' => self::title($row, $locale),
                    'url' => self::url($row, $type, $locale),
                    'type' => $type === RightsSubject::TYPE_ENTRY ? ContentTypeRepository::getInstance()->find((int) $row->content_type_id)->label ?? '' : $type,
                    'opens' => $upcoming ? self::day((int) $found[$position]->wait) : '',
                    'closes' => $upcoming || $decision->closesAt === '' ? '' : gmdate('Y-m-d', (int) strtotime($decision->closesAt . ' UTC') - 86400),
                ];
            }
        }
        ksort($items);

        return array_values($items);
    }

    /** Datum in so vielen Tagen, ohne Zeitumstellung gerechnet. */
    private static function day(int $wait): string
    {
        return gmdate('Y-m-d', (int) strtotime(date('Y-m-d') . ' UTC') + $wait * 86400);
    }

    private static function title(object $row, string $locale): string
    {
        $own = self::text($row, 'title', $locale);

        return $own !== '' ? $own : trim((string) $row->title);
    }

    /** Fassung in dieser Sprache, sonst ''. */
    private static function text(object $row, string $field, string $locale): string
    {
        return $locale !== 'de' ? trim((string) ($row->{$field . '_' . $locale} ?? '')) : '';
    }

    private static function url(object $row, string $type, string $locale): string
    {
        // Ohne eigene Fassung führt der Verweis zur deutschen.
        $locale = self::text($row, 'title', $locale) !== '' ? $locale : 'de';
        if ($type === ContentWorkflow::TYPE_POST) {
            return PermalinkService::getInstance()->buildPostPath($row, $locale);
        }
        if ($type === ContentWorkflow::TYPE_PAGE) {
            $own = self::text($row, 'slug', $locale);
            $slug = $own !== '' ? $own : $row->slug;

            return ContentLocalizationService::getInstance()->buildLocalizedPath('/' . trim((string) $slug, '/'), $locale);
        }

        return ContentTypeRepository::getInstance()->find((int) $row->content_type_id)?->entryPath((array) $row, $locale) ?? '';
    }
}
