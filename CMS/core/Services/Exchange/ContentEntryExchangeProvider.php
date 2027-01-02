<?php
/**
 * Import/Export der Einträge aller eigenen Inhaltstypen (4.4.0, V44-01).
 *
 * Ein gemeinsamer Provider statt einem je Typ: Der Import kennt nur angemeldete Typen, und auf der Zielinstallation gibt es
 * den Typ womöglich noch nicht. Jeder Datensatz nennt deshalb seinen Typ (`content_type`); Einträge unbekannter Typen werden
 * mit Meldung abgelehnt. Deshalb verlangt der Austausch `manage_settings` statt der Rechte einzelner Typen.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Exchange;

use CMS\Database;
use CMS\Hooks;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\TranslationStatusService;
use CMS\Logger;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryRevisions;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeDefinition;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentTypes\ExchangeFilter;
use CMS\Services\ContentTypes\ExchangeProvider;
use CMS\Services\ContentTypes\ExportBatch;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\ContentTypes\ImportPreview;
use CMS\Services\ContentTypes\ImportResult;
use CMS\Services\ContentTypes\PreviewsInBatches;
use CMS\Services\Access\AccessExchange;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\PostRevisionService;
use CMS\Slug;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentEntryExchangeProvider implements ExchangeProvider, ReportsExchangeAuthors, PreviewsInBatches
{
    public const TYPE = 'content_entry';
    private const COLUMNS = ['title', 'title_en', 'slug', 'slug_en', 'content', 'content_en', 'excerpt', 'excerpt_en', 'featured_image',
        'status', 'custom_fields_json', 'author_id', 'published_at', 'created_at', 'updated_at'];

    private Database $db;
    private string $table;
    private ?SlugPreload $preload = null;

    public function __construct()
    {
        $this->db = Database::instance();
        $this->table = $this->db->getPrefix() . 'content_entries';
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return (string) __('exchange.type.content_entry');
    }

    public function capability(): string
    {
        return 'manage_settings';
    }

    public function importPriority(): int
    {
        return 52;
    }

    public function exchangeAuthorIds(): array
    {
        return array_values(array_map('intval', $this->db->get_col("SELECT DISTINCT author_id FROM {$this->table} WHERE author_id IS NOT NULL")));
    }

    public function countExport(ExchangeFilter $filter): int
    {
        [$where, $params] = $this->where($filter);

        return $where !== '' ? (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->table} WHERE {$where}", $params) : 0;
    }

    public function exportBatch(ExchangeFilter $filter, int $cursor, int $limit): ExportBatch
    {
        $limit = max(1, min(200, $limit));
        [$where, $params] = $this->where($filter);
        $rows = $where === '' ? [] : $this->db->execute(
            'SELECT id, content_type_id, ' . implode(', ', self::COLUMNS) . " FROM {$this->table} WHERE {$where} AND id > ? ORDER BY id ASC LIMIT ?",
            [...$params, $cursor, $limit + 1]
        )->fetchAll(\PDO::FETCH_ASSOC);
        $done = count($rows) <= $limit;

        $records = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $cursor = (int) $row['id'];
            $row['id'] = $cursor;
            $row = ['id' => $cursor, 'content_type' => ContentTypeRepository::getInstance()->find((int) $row['content_type_id'])?->key] + $row;
            unset($row['content_type_id']);
            $translations = TranslationExchange::export(self::TYPE, $cursor, TranslationStatusService::sourceHash($row), $row);
            if ($translations !== []) {
                $row['translations'] = $translations;
            }
            $row['custom_fields_json'] = CustomFieldService::getInstance()->exportJson($row['custom_fields_json'] !== null ? (string) $row['custom_fields_json'] : null);
            $records[] = $row;
        }

        return new ExportBatch($records, [], $cursor, $done);
    }

    public function preparePreview(array $records): void
    {
        $this->preload = $records !== [] ? new SlugPreload() : null;
        $slugs = [];
        foreach ($records as $record) {
            $type = $this->typeFor($record);
            if ($type !== null) {
                $title = self::recordTitle($record);
                $slugs[$type->id][] = self::recordSlug($record, $title);
            }
        }
        foreach ($slugs as $typeId => $own) {
            $this->preload?->load($this->table, 'slug', $own, 'content_type_id = ' . (int) $typeId);
        }
    }

    /** @param array<string, mixed> $record */
    private static function recordTitle(array $record): string
    {
        return ExchangeSupport::text($record['title'] ?? '', 255) ?: ExchangeSupport::text($record['title_en'] ?? '', 255);
    }

    /** @param array<string, mixed> $record */
    private static function recordSlug(array $record, string $title): string
    {
        return self::slug(is_string($record['slug'] ?? null) && trim($record['slug']) !== '' ? $record['slug'] : $title);
    }

    public function preview(array $record, ImportContext $context): ImportPreview
    {
        $title = self::recordTitle($record);
        $slug = self::recordSlug($record, $title);
        if ($title === '' || $slug === '') {
            return new ImportPreview(ImportPreview::ACTION_INVALID, $title !== '' ? $title : '#' . (int) ($record['id'] ?? 0), '', (string) __('exchange.error.invalid_record'));
        }
        $type = $this->typeFor($record);
        if ($type === null) {
            // Die Vorschau läuft vor dem Import: Der Typ kann noch aus demselben Paket kommen; import() prüft endgültig.
            return isset($context->manifest['types'][ContentTypeExchangeProvider::TYPE])
                ? new ImportPreview(ImportPreview::ACTION_CREATE, $title, $slug)
                : new ImportPreview(ImportPreview::ACTION_INVALID, $title, $slug, sprintf((string) __('exchange.error.unknown_content_type'), ExchangeSupport::text($record['content_type'] ?? '', 40)));
        }

        return $this->idBySlug($type, $slug) !== null
            ? new ImportPreview(ImportPreview::ACTION_CONFLICT, $title, $slug, (string) __('exchange.preview.slug_exists'))
            : new ImportPreview(ImportPreview::ACTION_CREATE, $title, $slug);
    }

    public function import(array $record, ImportContext $context): ImportResult
    {
        $target = function () use ($record): ?int {
            $type = $this->typeFor($record);
            $title = self::recordTitle($record);

            return $type !== null ? $this->idBySlug($type, self::recordSlug($record, $title)) : null;
        };

        return TranslationExchange::exclusive(self::TYPE, $target, $record['translations'] ?? null, $context, fn (): ImportResult => $this->write($record, $context));
    }

    /** @param array<string, mixed> $record */
    private function write(array $record, ImportContext $context): ImportResult
    {
        // 4.6.1: Ein Import kennt keinen Bereich.
        $refused = ContentRights::siteWideRefusal($context->userId);
        if ($refused !== null) {
            return new ImportResult(ImportResult::FAILED, null, $refused);
        }
        $preview = $this->preview($record, $context);
        $type = $this->typeFor($record);
        if ($preview->action === ImportPreview::ACTION_INVALID || $type === null) {
            return new ImportResult(ImportResult::FAILED, null, $preview->message !== '' ? $preview->message
                : sprintf((string) __('exchange.error.unknown_content_type'), ExchangeSupport::text($record['content_type'] ?? '', 40)));
        }

        $repository = ContentEntryRepository::getInstance();
        $oldId = (int) ($record['id'] ?? 0);
        $slug = $preview->conflictKey;
        $status = ImportResult::CREATED;
        $existing = null;
        $rename = false;
        $existingId = $this->idBySlug($type, $slug);
        if ($existingId !== null) {
            if ($context->conflictStrategy === ImportContext::STRATEGY_SKIP) {
                $context->map(self::TYPE, $oldId, $existingId);

                return new ImportResult(ImportResult::SKIPPED, $existingId, $preview->message);
            }
            if ($context->conflictStrategy === ImportContext::STRATEGY_OVERWRITE) {
                if (PublishGate::instance()->heldIds($type->key, [$existingId]) !== []) {
                    $context->map(self::TYPE, $oldId, $existingId);

                    return new ImportResult(ImportResult::FAILED, $existingId, ContentDraftService::text('held_refused'));
                }
                $existing = $repository->stored($type, $existingId);
                $status = ImportResult::UPDATED;
            } else {
                $rename = true;
            }
        }
        // Auch der englische Slug eines anderen Eintrags belegt die Adresse.
        if ($rename || ($existing === null && $repository->slugTaken($type, $slug, 0))) {
            $base = $slug;
            for ($n = 2; $n < 1000 && $repository->slugTaken($type, $slug, 0); $n++) {
                $slug = mb_substr($base, 0, ContentEntryService::SLUG_MAX - 5) . '-' . $n;
            }
            $status = ImportResult::RENAMED;
        }

        $values = $this->values($record, $context);
        // Freigabepflicht (4.5.0): Ohne Freigaberecht legt ein Import nur Entwürfe an und ersetzt nichts Veröffentlichtes.
        $held = ContentStatus::isPublishing((string) ($values['status'] ?? '')) && PublishGate::instance()->holdsNew($type->key);
        if ($held) {
            $values['status'] = ContentStatus::DRAFT;
        }
        // Release-Paket (4.5.1): Ein Import soll nicht vorab zeigen, was mit dem Paket erscheint.
        $inRelease = $existing !== null ? ReleaseService::getInstance()->saveRefusal($type->key, (int) $existing['id'], (string) $existing['status'], $existing['published_at'] ?? null, (string) ($values['status'] ?? ''), $values['published_at'] ?? null) : null;
        if ($inRelease !== null) {
            $context->map(self::TYPE, $oldId, (int) $existing['id']);

            return new ImportResult(ImportResult::FAILED, (int) $existing['id'], $inRelease);
        }
        $values['slug'] = $slug;
        if (($values['slug_en'] ?? null) !== null && $repository->slugTaken($type, (string) $values['slug_en'], (int) ($existing['id'] ?? 0))) {
            $values['slug_en'] = null;
        }
        if (array_key_exists('custom_fields_json', $values)) {
            $values['custom_fields_json'] = CustomFieldService::getInstance()->importJson($values['custom_fields_json'], is_string($existing['custom_fields_json'] ?? null) ? $existing['custom_fields_json'] : null, $context);
        }

        $blocks = $existing !== null ? AccessExchange::blockRefusal($type->key, $existing, $values, $context) : null;
        if ($blocks !== null) {
            $context->map(self::TYPE, $oldId, (int) $existing['id']);

            return new ImportResult(ImportResult::FAILED, (int) $existing['id'], $blocks);
        }
        $access = AccessExchange::forContent($type->key, $record, $context, ['slug' => $slug] + ($existing ?? ['author_id' => (int) ($values['author_id'] ?? 0)]) + ['content_type_id' => $type->id]);
        $values = $access['values'] + $values;
        if ($access['draft']) {
            $values['status'] = ContentStatus::DRAFT;
        }

        $revisions = new ContentEntryRevisions($this->db);
        try {
            if ($existing !== null) {
                $id = (int) $existing['id'];
                $revisions->record($existing, PostRevisionService::TYPE_BASELINE, 0);
                unset($values['created_at'], $values['updated_at']);
                $ok = $this->db->update('content_entries', $values, ['id' => $id]);
            } else {
                $values += ['author_id' => $context->userId > 0 ? $context->userId : null];
                $id = (int) $this->db->insert('content_entries', $values + ['content_type_id' => $type->id]);
                $ok = $id > 0;
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('exchange')->warning('Import eines Eintrags fehlgeschlagen.', ['type' => $type->key, 'exception' => $e->getMessage()]);
            $ok = false;
            $id = 0;
        }
        if (!$ok) {
            return new ImportResult(ImportResult::FAILED, null, (string) __('exchange.error.save'));
        }

        $context->map(self::TYPE, $oldId, $id);
        $revisions->record($repository->stored($type, $id) ?? [], PostRevisionService::TYPE_MANUAL, max(0, $context->userId));
        try {
            Hooks::doAction(ContentEntryService::SAVE_HOOK, $id, $values, []);
        } catch (\Throwable) {
        }
        $translationNotice = TranslationExchange::import(self::TYPE, $id, $record['translations'] ?? null, $context);
        ApprovalRunService::getInstance()->afterImport($type->key, $id, max(0, $context->userId));

        return new ImportResult($status, $id, $status === ImportResult::RENAMED ? sprintf((string) __('exchange.result.renamed'), $slug) : '', implode(' ', array_filter([$held ? (string) __('exchange.notice.held') : '', $access['notice'], $translationNotice])));
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $record */
    private function typeFor(array $record): ?ContentTypeDefinition
    {
        return is_string($record['content_type'] ?? null) ? ContentTypeRepository::getInstance()->byKey($record['content_type']) : null;
    }

    private function idBySlug(ContentTypeDefinition $type, string $slug): ?int
    {
        $scope = 'content_type_id = ' . $type->id;
        if ($this->preload?->knows($slug, $scope)) {
            return $this->preload->id($slug, $scope);
        }
        $id = $this->db->get_var("SELECT id FROM {$this->table} WHERE content_type_id = ? AND slug = ? LIMIT 1", [$type->id, $slug]);

        return is_numeric($id) ? (int) $id : null;
    }

    /** @return array{0:string, 1:list<mixed>} leer, solange es keine Typen gibt */
    private function where(ExchangeFilter $filter): array
    {
        $typeIds = array_map(static fn (ContentTypeDefinition $type): int => $type->id, array_values(ContentTypeRepository::getInstance()->all()));
        if ($typeIds === []) {
            return ['', []];
        }
        $where = ["status <> 'trash'", 'content_type_id IN (' . implode(',', $typeIds) . ')'];
        $params = [];
        $statuses = array_values(array_intersect(ContentRowExchangeProvider::STATUSES, $filter->statuses));
        if ($statuses !== []) {
            $where[] = 'status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
            array_push($params, ...$statuses);
        }
        foreach ([[$filter->dateFrom, 'updated_at >= ?', ' 00:00:00'], [$filter->dateTo, 'updated_at <= ?', ' 23:59:59']] as [$date, $condition, $time]) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
                $where[] = $condition;
                $params[] = $date . $time;
            }
        }

        return [implode(' AND ', $where), $params];
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function values(array $record, ImportContext $context): array
    {
        $values = [];
        foreach (self::COLUMNS as $column) {
            if (!array_key_exists($column, $record)) {
                continue;
            }
            $value = is_scalar($record[$column]) ? $record[$column] : null;
            $values[$column] = match ($column) {
                'title' => ExchangeSupport::text($value, 255),
                'title_en' => ExchangeSupport::text($value, 255) ?: null,
                'slug' => '',
                'slug_en' => self::slug((string) $value) ?: null,
                'content', 'content_en' => is_string($value) && $value !== '' ? ExchangeSupport::editorJson(ExchangeSupport::rewriteMedia($value, $context)) : null,
                'excerpt', 'excerpt_en' => ExchangeSupport::text($value, 1000, true) ?: null,
                'featured_image' => ContentEntryService::image(ExchangeSupport::rewriteMedia(ExchangeSupport::text($value, 500), $context)) ?: null,
                'custom_fields_json' => is_string($value) ? ExchangeSupport::rewriteMedia($value, $context) : null,
                'status' => in_array($value, ['published', 'draft', 'private', 'pending'], true) ? $value : 'draft',
                'author_id' => $context->authorFor((int) $value),
                'published_at', 'created_at', 'updated_at' => self::dateTime($value),
            };
        }
        if ($context->importAsDraft) {
            $values['status'] = 'draft';
        }
        foreach (['created_at', 'updated_at'] as $column) {
            if (($values[$column] ?? null) === null) {
                unset($values[$column]);
            }
        }

        return $values;
    }

    private static function slug(string $value): string
    {
        return Slug::fromText($value, ContentEntryService::SLUG_MAX);
    }

    private static function dateTime(mixed $value): ?string
    {
        $time = is_string($value) && trim($value) !== '' ? strtotime($value) : false;

        return $time !== false ? date('Y-m-d H:i:s', $time) : null;
    }
}
