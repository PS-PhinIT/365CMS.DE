<?php
/**
 * Abfragen zur Freigabe je Konto (4.5.1), für die Arbeitsseite, das Dashboard und die Zähler im Menü: „Zu prüfen“ und „Von mir
 * eingereicht“, seitenweise.
 *
 * Alle Methoden lesen nur. Rechte und Rollen gelten so, wie sie beim Anzeigen sind; ein entzogenes Recht wirkt sofort. Zurück kommen Titel,
 * Personen und Zeitpunkte, keine Inhalte.
 *
 * @package CMSv2\Core\Services\Content\Approval
 */

declare(strict_types=1);

namespace CMS\Services\Content\Approval;

use CMS\Auth;
use CMS\Database;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\CollaborationData;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\ContentEditPermission;

if (!defined('ABSPATH')) {
    exit;
}

final class ApprovalInbox
{
    public const PER_PAGE = 25;
    public const PER_PAGE_MAX = 100;

    /** So viele offene Durchläufe je Typ werden höchstens gelesen. */
    private const RUN_LIMIT = 2000;

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly string $prefix;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    // ── Arbeitsseite ────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * „Zu prüfen“: alles, was dieses Konto jetzt freigeben oder nach der Freigabe veröffentlichen könnte, mit und ohne Freigabestufen,
     * älteste Einreichung zuerst.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pages: int} Einträge wie aus `ContentWorkflow::pendingItems()`, bei
     *         Freigabestufen zusätzlich `stage`
     */
    public function toReview(int $userId, int $page = 1, int $perPage = self::PER_PAGE): array
    {
        $items = $userId > 0 ? array_values(array_filter(
            ContentWorkflow::instance()->pendingItems(PHP_INT_MAX, $userId),
            fn (array $item): bool => $this->mayOpen($item['type'], $item['id'], $item['author_id'], $item['locale'], $userId, ReviewScope::subject($item))
        )) : [];
        [$page, $pages, $offset, $perPage] = self::page(count($items), $page, $perPage);

        return ['items' => array_slice($items, $offset, $perPage), 'total' => count($items), 'page' => $page, 'pages' => $pages];
    }

    /**
     * „Von mir eingereicht“: je Inhalt und Sprachfassung die letzte eigene Einreichung mit ihrem heutigen Stand, neueste zuerst. Inhalte,
     * die das Konto nicht mehr bearbeiten darf, stehen ohne Titel und Link darin.
     *
     * @return array{items: list<array{type: string, id: int, locale: string, title: string, edit_url: string, visible: bool, submitted_at: string, state: string, stage: array{position: int, count: int, name: string}|null}>, total: int, page: int, pages: int}
     *         `state`: `waiting`, `approved` (frei, noch nicht veröffentlicht), `published`, `returned`, `withdrawn`, `deleted` oder `draft`
     */
    public function submittedBy(int $userId, int $page = 1, int $perPage = self::PER_PAGE): array
    {
        $types = array_keys(ContentWorkflow::tables());
        $events = "{$this->prefix}content_workflow_events";
        $actions = [ContentWorkflow::ACTION_SUBMITTED, ContentWorkflow::ACTION_DRAFT_SUBMITTED];
        $where = 'user_id = ? AND action IN (?, ?) AND content_type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
        $params = [$userId, ...$actions, ...$types];
        $total = $userId > 0 ? (int) $this->db->get_var("SELECT COUNT(DISTINCT content_type, content_id, locale) FROM {$events} WHERE {$where}", $params) : 0;
        [$page, $pages, $offset, $perPage] = self::page($total, $page, $perPage);
        if ($total === 0) {
            return ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        }
        $rows = $this->db->get_results(
            "SELECT content_type, content_id, locale, MAX(id) AS last_id, MAX(created_at) AS submitted_at FROM {$events} WHERE {$where}
             GROUP BY content_type, content_id, locale ORDER BY last_id DESC LIMIT {$perPage} OFFSET {$offset}",
            $params
        ) ?: [];
        $contents = $this->contents($rows);
        $runs = $this->openRuns(array_map(static fn (object $row): string => CollaborationData::openKey((string) $row->content_type, (int) $row->content_id, (string) $row->locale), $rows));
        $steps = $this->latestSteps($rows);
        $items = [];
        foreach ($rows as $row) {
            [$type, $id, $locale] = [(string) $row->content_type, (int) $row->content_id, (string) $row->locale];
            $content = $contents[$type][$id] ?? null;
            $run = $runs[CollaborationData::openKey($type, $id, $locale)] ?? null;
            $visible = $content !== null && $this->mayOpen($type, $id, $content['author_id'], $locale, $userId, $content['subject']);
            $items[] = [
                'type' => $type,
                'id' => $id,
                'locale' => $locale,
                'title' => $visible ? $content['title'] : '',
                'edit_url' => $visible ? self::editUrl($type, $id, $locale) : '',
                'visible' => $visible,
                'submitted_at' => (string) $row->submitted_at,
                'state' => $content === null || $content['status'] === ContentStatus::TRASH ? 'deleted' : self::submissionState($run, $steps["{$type}:{$id}:{$locale}"] ?? '', $content['status']),
                'stage' => $run !== null && $run['status'] === ApprovalRunService::PENDING ? self::stage($run) : null,
            ];
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * Zähler der Reiter.
     *
     * @return array{to_review: int, submitted: int} `submitted` zählt nur, was noch auf eine Entscheidung wartet
     */
    public function counts(int $userId): array
    {
        if ($userId <= 0) {
            return ['to_review' => 0, 'submitted' => 0];
        }
        $submitted = count(array_filter(ContentWorkflow::instance()->pendingItems(PHP_INT_MAX), static fn (array $item): bool => $item['submitted_by'] === $userId));
        // Unveröffentlichte Sprachfassungen sind nur über ihren Durchlauf eingereicht.
        if (ApprovalStages::types() !== []) {
            $submitted += (int) $this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}content_approval_runs r WHERE r.submitted_by = ? AND r.open_key IS NOT NULL AND r.locale <> ''
                 AND NOT EXISTS (SELECT 1 FROM {$this->prefix}content_drafts d WHERE d.site_id = 1 AND d.entity_id = r.content_id AND d.locale = r.locale AND d.status = 'pending'
                    AND d.entity_type = CASE WHEN r.content_type IN ('post', 'page') THEN r.content_type ELSE 'content_entry' END)",
                [$userId]
            );
        }

        return ['to_review' => $this->toReview($userId)['total'], 'submitted' => $submitted];
    }

    // ── Freigabestufen ──────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Inhalte eines Typs mit Freigabestufen, die auf eine Entscheidung dieses Kontos warten.
     *
     * @internal für `ContentWorkflow::pendingItems()` und `pendingCount()`
     * @param list<array<string, mixed>> $waiting eingereichte Inhalte und Arbeitsfassungen, mit `involved`
     * @return list<array<string, mixed>>
     */
    public function waitingFor(string $type, int $userId, array $waiting): array
    {
        $role = (string) $this->db->get_var("SELECT role FROM {$this->prefix}users WHERE id = ? AND status = 'active'", [$userId]);
        if ($role === '' || $userId <= 0) {
            return [];
        }
        $runs = [];
        foreach ($this->db->get_results("SELECT * FROM {$this->db->getPrefix()}content_approval_runs WHERE content_type = ? AND open_key IS NOT NULL ORDER BY submitted_at, id LIMIT " . self::RUN_LIMIT, [$type]) ?: [] as $row) {
            $run = ApprovalRunService::run($row);
            $runs[$run['content_id'] . ':' . $run['locale']] = $run;
        }
        $known = [];
        foreach ($waiting as $item) {
            $known[$item['id'] . ':' . $item['locale']] = $item;
        }
        $known += $this->missing($type, array_diff_key($runs, $known));

        $decisions = ApprovalRunService::getInstance()->decisions(array_column($runs, 'id'));
        $releases = $this->releases(array_map(static fn (array $run): string => CollaborationData::openKey($type, $run['content_id'], $run['locale']), array_filter($runs, static fn (array $run): bool => $run['status'] === ApprovalRunService::APPROVED)));
        $stages = ApprovalStages::of($type);
        $scopes = RuleFlags::hasAreaRules() ? ReviewScope::many($known) : [];
        $items = [];
        foreach ($known as $name => $item) {
            // Ohne Durchlauf beginnt die Freigabe bei Stufe 1.
            $run = $runs[$name] ?? ['id' => 0, 'stages' => $stages, 'position' => 1, 'status' => ApprovalRunService::PENDING, 'editors' => [], 'author_id' => 0, 'submitted_by' => 0];
            $approved = $run['status'] === ApprovalRunService::APPROVED;
            $stage = $run['stages'][min($run['position'], count($run['stages'])) - 1];
            $decided = array_column($approved ? [] : $decisions[$run['id']] ?? [], 'user_id');
            if (in_array($userId, [...$item['involved'], ...$run['editors'], $run['author_id'], $run['submitted_by'], ...$decided], true)
                || ($approved && isset($releases[CollaborationData::openKey($type, $item['id'], $item['locale'])]))
                || !ApprovalStages::roleDecides($type, $role, $stage['roles'], $stage['position'] === count($run['stages']), $item['locale'], null, $userId, $scopes[$name] ?? null)) {
                continue;
            }
            $items[] = ['stage' => self::stage($run), 'approved' => $approved] + array_diff_key($item, ['involved' => 1]);
        }

        return $items;
    }

    /**
     * Angaben zu Durchläufen, die nicht in der Liste der wartenden Inhalte stehen: unveröffentlichte Sprachfassungen und, was über deren
     * Obergrenze hinausgeht. Was inzwischen nicht mehr wartet, fehlt.
     *
     * @param array<string, array<string, mixed>> $runs
     * @return array<string, array<string, mixed>>
     */
    private function missing(string $type, array $runs): array
    {
        if ($runs === []) {
            return [];
        }
        $entity = ContentWorkflow::draftEntity($type);
        $ids = implode(',', array_unique(array_map(static fn (array $run): int => $run['content_id'], $runs)));
        $contents = $this->contents(array_map(static fn (array $run): object => (object) ['content_type' => $type, 'content_id' => $run['content_id']], $runs))[$type] ?? [];
        $drafts = array_flip($this->db->get_col("SELECT CONCAT(entity_id, ':', locale) FROM {$this->prefix}content_drafts WHERE site_id = 1 AND entity_type = ? AND status = 'pending' AND entity_id IN ({$ids})", [$entity]));
        $unpublished = array_flip($this->db->get_col("SELECT CONCAT(entity_id, ':', locale) FROM {$this->prefix}content_translations WHERE entity_type = ? AND status = 'draft' AND entity_id IN ({$ids})", [$entity]));
        $found = [];
        foreach ($runs as $name => $run) {
            $content = $contents[$run['content_id']] ?? null;
            $waits = isset($drafts[$name]) || ($run['locale'] === '' ? ($content['status'] ?? '') === ContentStatus::PENDING : isset($unpublished[$name]) && LocaleRegistry::isTableLocale($run['locale']));
            if ($content === null || $content['status'] === ContentStatus::TRASH || !$waits) {
                continue;
            }
            $found[$name] = [
                'type' => $type,
                'id' => $run['content_id'],
                'title' => $content['title'],
                'author_id' => $content['author_id'],
                'category_id' => (int) $content['subject']->categoryId,
                'author_name' => $content['author_name'],
                'submitted_at' => $run['submitted_at'],
                'submitted_by' => $run['submitted_by'],
                'edit_url' => self::editUrl($type, $run['content_id'], $run['locale']),
                'draft' => isset($drafts[$name]),
                'locale' => $run['locale'],
                'involved' => [$content['author_id']],
            ];
        }

        return $found;
    }

    // ── Bausteine ───────────────────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $run @return array{position: int, count: int, name: string} */
    private static function stage(array $run): array
    {
        $position = min($run['position'], count($run['stages']));

        return ['position' => $position, 'count' => count($run['stages']), 'name' => $run['stages'][$position - 1]['name']];
    }

    /** @param array<string, mixed>|null $run */
    private static function submissionState(?array $run, string $step, string $status): string
    {
        return match (true) {
            $run !== null => $run['status'] === ApprovalRunService::APPROVED ? 'approved' : 'waiting',
            in_array($step, [ContentWorkflow::ACTION_SUBMITTED, ContentWorkflow::ACTION_DRAFT_SUBMITTED], true) => $step === ContentWorkflow::ACTION_DRAFT_SUBMITTED || $status === ContentStatus::PENDING ? 'waiting' : 'draft',
            in_array($step, [ContentWorkflow::ACTION_APPROVED, ContentWorkflow::ACTION_DRAFT_APPROVED, ContentWorkflow::ACTION_DRAFT_PUBLISHED], true) => 'published',
            in_array($step, [ContentWorkflow::ACTION_RETURNED, ContentWorkflow::ACTION_DRAFT_RETURNED], true) => 'returned',
            in_array($step, [ContentWorkflow::ACTION_WITHDRAWN, ContentWorkflow::ACTION_DRAFT_WITHDRAWN, ContentWorkflow::ACTION_DRAFT_DISCARDED], true) => 'withdrawn',
            default => 'draft',
        };
    }

    /**
     * Letzter Schritt je Inhalt und Sprachfassung.
     *
     * @param list<object> $rows
     * @return array<string, string> `typ:id:sprache` => Aktion
     */
    private function latestSteps(array $rows): array
    {
        $actions = [
            ContentWorkflow::ACTION_SUBMITTED, ContentWorkflow::ACTION_APPROVED, ContentWorkflow::ACTION_RETURNED, ContentWorkflow::ACTION_WITHDRAWN, ContentWorkflow::ACTION_DRAFT_SUBMITTED,
            ContentWorkflow::ACTION_DRAFT_APPROVED, ContentWorkflow::ACTION_DRAFT_RETURNED, ContentWorkflow::ACTION_DRAFT_WITHDRAWN, ContentWorkflow::ACTION_DRAFT_PUBLISHED, ContentWorkflow::ACTION_DRAFT_DISCARDED,
        ];
        $last = $rows !== [] ? $this->db->get_results(
            "SELECT e.content_type, e.content_id, e.locale, e.action FROM {$this->prefix}content_workflow_events e INNER JOIN (
                SELECT MAX(id) AS id FROM {$this->prefix}content_workflow_events
                WHERE (content_type, content_id, locale) IN (" . implode(',', array_fill(0, count($rows), '(?, ?, ?)')) . ') AND action IN (' . implode(',', array_fill(0, count($actions), '?')) . ')
                GROUP BY content_type, content_id, locale) x ON x.id = e.id',
            [...array_merge(...array_map(static fn (object $row): array => [$row->content_type, (int) $row->content_id, $row->locale], $rows)), ...$actions]
        ) ?: [] : [];

        return array_column(array_map(static fn (object $row): array => ["{$row->content_type}:{$row->content_id}:{$row->locale}", (string) $row->action], $last), 1, 0);
    }

    /**
     * @param array<array-key, object> $rows mit `content_type` und `content_id`
     * @return array<string, array<int, array{title: string, status: string, author_id: int, author_name: string, subject: RightsSubject}>>
     */
    private function contents(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[(string) $row->content_type][(int) $row->content_id] = (int) $row->content_id;
        }
        $found = [];
        foreach ($ids as $type => $list) {
            [$table, $scope] = ContentWorkflow::source($type);
            foreach ($this->db->get_results(
                "SELECT c.id, c.title, c.status, c.author_id, " . (RightsSubject::hasCategories($type) ? 'c.category_id, ' : '') . "COALESCE(NULLIF(u.display_name, ''), u.username, '') AS author_name
                 FROM {$this->prefix}{$table} c LEFT JOIN {$this->prefix}users u ON u.id = c.author_id WHERE c.id IN (" . implode(',', $list) . "){$scope}"
            ) ?: [] as $row) {
                $found[$type][(int) $row->id] = ['title' => (string) $row->title, 'status' => (string) $row->status, 'author_id' => (int) $row->author_id, 'author_name' => (string) $row->author_name, 'subject' => RightsSubject::ofRow($type, $row)];
            }
        }

        return $found;
    }

    /** @param list<string> $keys @return array<string, array<string, mixed>> `open_key` => Durchlauf */
    private function openRuns(array $keys): array
    {
        if ($keys === [] || ApprovalStages::types() === []) {
            return [];
        }
        $runs = [];
        foreach ($this->db->get_results("SELECT * FROM {$this->prefix}content_approval_runs WHERE open_key IN (" . implode(',', array_fill(0, count($keys), '?')) . ')', $keys) ?: [] as $row) {
            $runs[(string) $row->open_key] = ApprovalRunService::run($row);
        }

        return $runs;
    }

    /** @param array<array-key, string> $keys @return array<string, int> `open_key` der Inhalte in einem offenen Paket */
    private function releases(array $keys): array
    {
        return $keys === [] ? [] : array_flip($this->db->get_col("SELECT open_key FROM {$this->prefix}content_release_items WHERE open_key IN (" . implode(',', array_fill(0, count($keys), '?')) . ')', array_values($keys)));
    }

    /**
     * Darf das angemeldete Konto den Inhalt bearbeiten? Nur dann sieht es ihn auf der Arbeitsseite.
     *
     * @param RightsSubject|null $subject für die Bereichsregeln (4.6.1); ohne Angabe bei Bedarf gelesen
     */
    public function mayOpen(string $type, int $id, int $authorId, string $locale, int $userId, ?RightsSubject $subject = null): bool
    {
        if (RuleFlags::hasAreaRules() && FieldGuard::restrictedActor($userId, $type) !== null) {
            $subject ??= RightsSubject::load($type, $id);
            if ($subject === null || !FieldGuard::allows($userId, ContentRights::EDIT, $subject, $locale !== '' ? $locale : null)) {
                return false;
            }
        }
        $entity = ContentWorkflow::draftEntity($type);
        if ($locale !== '') {
            return TranslationEditorService::canEdit($entity, $id, null, $locale, $subject);
        }
        if ($entity !== 'content_entry') {
            return ContentEditPermission::canEdit($type, $authorId, $userId, Auth::instance()->hasCapability(...), $subject);
        }
        $definition = ContentEntryRepository::getInstance()->typeOf($id);

        return $definition !== null && ContentEntryService::canEdit($definition, ['id' => $id, 'author_id' => $authorId], $userId);
    }

    private static function editUrl(string $type, int $id, string $locale): string
    {
        return $locale === '' ? ContentWorkflow::editUrl($type, $id)
            : '/admin/translations?' . http_build_query(['action' => 'edit', 'type' => ContentWorkflow::draftEntity($type), 'id' => $id, 'locale' => $locale]);
    }

    /** @return array{int, int, int, int} Seite, Seiten, Versatz, Einträge je Seite */
    private static function page(int $total, int $page, int $perPage): array
    {
        $perPage = max(1, min(self::PER_PAGE_MAX, $perPage));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));

        return [$page, $pages, ($page - 1) * $perPage, $perPage];
    }
}
