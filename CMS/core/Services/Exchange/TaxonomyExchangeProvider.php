<?php
/**
 * Export/Import von Kategorien (`post_categories`, Typ `category`) und Schlagwörtern (`post_tags`, Typ `tag`).
 *
 * Konfliktschlüssel ist der Slug. `skip` ordnet den vorhandenen Begriff zu, `overwrite` übernimmt Name, Beschreibung
 * und englischen Slug, `rename` legt den Begriff mit freiem Slug (`-2`, `-3` …) neu an. Die Zuordnung alte → neue ID
 * landet im Namensraum des Typs (`category`, `tag`) für Beiträge und Seiten.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Exchange;

use CMS\Database;
use CMS\Services\Access\AccessExchange;
use CMS\Services\Access\AccessText;
use CMS\Services\Content\Translation\TermTranslationService;
use CMS\Services\ContentTypes\ExchangeFilter;
use CMS\Services\ContentTypes\ExchangeProvider;
use CMS\Services\ContentTypes\ExportBatch;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\ContentTypes\ImportPreview;
use CMS\Services\ContentTypes\ImportResult;
use CMS\Services\ContentTypes\PreviewsInBatches;

if (!defined('ABSPATH')) {
    exit;
}

final class TaxonomyExchangeProvider implements ExchangeProvider, PreviewsInBatches
{
    /** ImportContext-Namensraum: Ziel-ID einer Kategorie => alte ID ihrer noch nicht importierten Oberkategorie. */
    private const PENDING_PARENTS = 'category_parent_pending';

    private Database $db;
    private string $table;
    private ?SlugPreload $preload = null;

    /**
     * @param 'category'|'tag' $type
     */
    public function __construct(private readonly string $type)
    {
        $this->db = Database::instance();
        $this->table = $this->db->getPrefix() . ($type === 'category' ? 'post_categories' : 'post_tags');
    }

    public function type(): string
    {
        return $this->type;
    }

    public function label(): string
    {
        return (string) __($this->type === 'category' ? 'exchange.type.category' : 'exchange.type.tag');
    }

    public function capability(): string
    {
        return 'manage_categories';
    }

    public function importPriority(): int
    {
        return $this->type === 'category' ? 10 : 11;
    }

    public function countExport(ExchangeFilter $filter): int
    {
        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->table}");
    }

    public function exportBatch(ExchangeFilter $filter, int $cursor, int $limit): ExportBatch
    {
        $limit = max(1, min(500, $limit));
        $rows = $this->db->execute("SELECT * FROM {$this->table} WHERE id > ? ORDER BY id ASC LIMIT ?", [$cursor, $limit + 1])->fetchAll(\PDO::FETCH_ASSOC);
        $done = count($rows) <= $limit;
        $rows = array_slice($rows, 0, $limit);
        $records = [];
        $next = $cursor;
        foreach ($rows as $row) {
            $next = (int) $row['id'];
            $record = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'slug' => (string) $row['slug'],
                'slug_en' => (string) ($row['slug_en'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
            ];
            $translations = TermTranslationService::getInstance()->export($this->type, $next);
            if ($translations !== []) {
                $record['translations'] = $translations;
            }
            if ($this->type === 'category') {
                $record['parent_id'] = (int) ($row['parent_id'] ?? 0);
                $record['sort_order'] = (int) ($row['sort_order'] ?? 0);
            }
            $records[] = $record;
        }

        return new ExportBatch($records, [], $next, $done);
    }

    public function preparePreview(array $records): void
    {
        $this->preload = $records !== [] ? new SlugPreload() : null;
        $this->preload?->load($this->table, 'slug', array_map(static fn (array $record): string => ExchangeSupport::slug((string) ($record['slug'] ?? ''), ExchangeSupport::text($record['name'] ?? '', 150)), $records));
    }

    public function preview(array $record, ImportContext $context): ImportPreview
    {
        $name = ExchangeSupport::text($record['name'] ?? '', 150);
        $slug = ExchangeSupport::slug((string) ($record['slug'] ?? ''), $name);
        if ($name === '' || $slug === '') {
            return new ImportPreview(ImportPreview::ACTION_INVALID, $name !== '' ? $name : '#' . (int) ($record['id'] ?? 0), '', (string) __('exchange.error.invalid_record'));
        }

        return $this->findBySlug($slug) !== null
            ? new ImportPreview(ImportPreview::ACTION_CONFLICT, $name, $slug, (string) __('exchange.preview.slug_exists'))
            : new ImportPreview(ImportPreview::ACTION_CREATE, $name, $slug);
    }

    public function import(array $record, ImportContext $context): ImportResult
    {
        $preview = $this->preview($record, $context);
        if ($preview->action === ImportPreview::ACTION_INVALID) {
            return new ImportResult(ImportResult::FAILED, null, $preview->message);
        }

        $oldId = (int) ($record['id'] ?? 0);
        $slug = $preview->conflictKey;
        $values = [
            'name' => ExchangeSupport::text($record['name'] ?? '', 150),
            'slug_en' => ExchangeSupport::slug((string) ($record['slug_en'] ?? ''), '') ?: null,
            'description' => ExchangeSupport::text($record['description'] ?? '', 5000, true),
        ];
        if ($this->type === 'category') {
            $parent = (int) ($record['parent_id'] ?? 0);
            $resolvedParent = $parent > 0 ? $context->resolve('category', $parent) : null;
            // Steht die Oberkategorie erst später im Archiv (höhere ID), bleibt parent_id offen und wird
            // nachgetragen, sobald sie importiert ist – statt die Hierarchie still zu verlieren.
            $pendingParent = $parent > 0 && $resolvedParent === null ? $parent : 0;
            if ($pendingParent === 0) {
                $values['parent_id'] = $resolvedParent !== null ? (int) $resolvedParent : null;
            }
            $values['sort_order'] = (int) ($record['sort_order'] ?? 0);
        }

        $status = ImportResult::CREATED;
        if ($preview->action === ImportPreview::ACTION_CONFLICT) {
            $existing = $this->findBySlug($slug);
            if ($existing !== null && $context->conflictStrategy === ImportContext::STRATEGY_SKIP) {
                $context->map($this->type, $oldId, (int) $existing['id']);
                $this->applyPendingParents($context, $oldId, (int) $existing['id']);

                return new ImportResult(ImportResult::SKIPPED, (int) $existing['id'], $preview->message);
            }
            if ($existing !== null && $context->conflictStrategy === ImportContext::STRATEGY_OVERWRITE) {
                // Unter einer anderen Oberkategorie könnten Inhalte ihre geerbte Zugriffsregel verlieren (4.6.1).
                $parentHeld = array_key_exists('parent_id', $values) && AccessExchange::parentOpens((int) $existing['id'], (int) $values['parent_id']);
                if ($parentHeld) {
                    unset($values['parent_id']);
                }
                $this->db->update($this->shortTable(), $values, ['id' => (int) $existing['id']]);
                TermTranslationService::getInstance()->import($this->type, (int) $existing['id'], $record['translations'] ?? null, $context->userId);
                \CMS\Services\FeatureHooks\SaveHooks::fire('cms_after_term_save', $this->type, (int) $existing['id']);
                $context->map($this->type, $oldId, (int) $existing['id']);
                $this->rememberPendingParent($context, (int) $existing['id'], $pendingParent ?? 0);
                $parentHeld = $this->applyPendingParents($context, $oldId, (int) $existing['id']) || $parentHeld;

                return new ImportResult(ImportResult::UPDATED, (int) $existing['id'], '', $this->accessNotice((int) $existing['id'], $record, $context, $parentHeld));
            }
            $slug = $this->freeSlug($slug);
            $status = ImportResult::RENAMED;
        }

        $values['slug'] = $slug;
        $newId = $this->db->insert($this->shortTable(), $values);
        if (!is_int($newId) || $newId <= 0) {
            return new ImportResult(ImportResult::FAILED, null, (string) __('exchange.error.save'));
        }
        TermTranslationService::getInstance()->import($this->type, $newId, $record['translations'] ?? null, $context->userId);
        \CMS\Services\FeatureHooks\SaveHooks::fire('cms_after_term_save', $this->type, $newId);
        $context->map($this->type, $oldId, $newId);
        $this->rememberPendingParent($context, $newId, $pendingParent ?? 0);
        $parentHeld = $this->applyPendingParents($context, $oldId, $newId);

        return new ImportResult($status, $newId, $status === ImportResult::RENAMED ? sprintf((string) __('exchange.result.renamed'), $slug) : '', $this->accessNotice($newId, $record, $context, $parentHeld));
    }

    /** Vorgabe der Kategorie für den Zugriff übernehmen; der Hinweis nennt, was beim alten Stand blieb. @param array<string, mixed> $record */
    private function accessNotice(int $categoryId, array $record, ImportContext $context, bool $parentHeld): string
    {
        if ($this->type !== 'category') {
            return '';
        }

        return trim(($parentHeld ? AccessText::get('exchange.parent_refused') : '') . ' ' . AccessExchange::applyDefault('category', $categoryId, $record, $context));
    }

    private function rememberPendingParent(ImportContext $context, int $categoryId, int $oldParentId): void
    {
        if ($this->type === 'category' && $oldParentId > 0) {
            $context->map(self::PENDING_PARENTS, $categoryId, $oldParentId);
        }
    }

    /**
     * Trägt die gerade importierte Kategorie bei allen Unterkategorien nach, die vor ihr im Archiv standen.
     *
     * @return bool true: Eine Unterkategorie behält ihre Oberkategorie, sonst läsen mehr Personen ihre Inhalte
     */
    private function applyPendingParents(ImportContext $context, int $oldId, int $targetId): bool
    {
        if ($this->type !== 'category') {
            return false;
        }

        $held = false;
        foreach (self::pendingChildrenOf($context->mapOf(self::PENDING_PARENTS), $oldId, $targetId) as $childId) {
            if (AccessExchange::parentOpens($childId, $targetId)) {
                $held = true;
            } else {
                $this->db->update($this->shortTable(), ['parent_id' => $targetId], ['id' => $childId]);
            }
            $context->map(self::PENDING_PARENTS, $childId, 0);
        }

        return $held;
    }

    /**
     * @param array<string|int, string|int> $pending Ziel-ID der Unterkategorie => alte ID der Oberkategorie (0 = erledigt)
     * @return list<int> Ziel-IDs der Unterkategorien, die auf $oldParentId warten (ohne Selbstbezug)
     */
    public static function pendingChildrenOf(array $pending, int $oldParentId, int $targetId): array
    {
        $children = [];
        foreach ($pending as $childId => $waitingFor) {
            if ($oldParentId > 0 && (int) $waitingFor === $oldParentId && (int) $childId > 0 && (int) $childId !== $targetId) {
                $children[] = (int) $childId;
            }
        }

        return $children;
    }

    private function shortTable(): string
    {
        return $this->type === 'category' ? 'post_categories' : 'post_tags';
    }

    /** @return array<string, mixed>|null */
    private function findBySlug(string $slug): ?array
    {
        if ($this->preload?->knows($slug)) {
            $id = $this->preload->id($slug);

            return $id !== null ? ['id' => $id] : null;
        }
        $row = $this->db->execute("SELECT id FROM {$this->table} WHERE slug = ? LIMIT 1", [$slug])->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function freeSlug(string $slug): string
    {
        for ($n = 2; $n < 1000; $n++) {
            $candidate = mb_substr($slug, 0, 180) . '-' . $n;
            if ($this->findBySlug($candidate) === null) {
                return $candidate;
            }
        }

        return $slug . '-' . bin2hex(random_bytes(3));
    }
}
