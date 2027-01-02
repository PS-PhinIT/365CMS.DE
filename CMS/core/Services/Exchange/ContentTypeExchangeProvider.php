<?php
/**
 * Import/Export der eigenen Inhaltstypen (4.4.0, V44-01): nur die Definitionen, Einträge überträgt ContentEntryExchangeProvider.
 *
 * Importiert wird vor Feldgruppen und Einträgen. Der Schlüssel entscheidet über den Konflikt; ein belegter Adressanfang führt
 * zu einer Meldung statt zu einer stillen Umbenennung.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Exchange;

use CMS\Services\Access\AccessExchange;
use CMS\Services\Content\Types\ContentTypeDefinition;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentTypes\ExchangeFilter;
use CMS\Services\ContentTypes\ExchangeProvider;
use CMS\Services\ContentTypes\ExportBatch;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\ContentTypes\ImportPreview;
use CMS\Services\ContentTypes\ImportResult;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentTypeExchangeProvider implements ExchangeProvider
{
    public const TYPE = 'content_type';

    private ContentTypeRepository $repository;

    public function __construct(?ContentTypeRepository $repository = null)
    {
        $this->repository = $repository ?? ContentTypeRepository::getInstance();
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return (string) __('exchange.type.content_type');
    }

    public function capability(): string
    {
        return 'manage_settings';
    }

    public function importPriority(): int
    {
        return 14;
    }

    public function countExport(ExchangeFilter $filter): int
    {
        return count($this->repository->all());
    }

    public function exportBatch(ExchangeFilter $filter, int $cursor, int $limit): ExportBatch
    {
        $types = [];
        foreach ($this->repository->all() as $type) {
            if ($type->id > $cursor) {
                $types[$type->id] = $type;
            }
        }
        ksort($types);
        $batch = array_slice($types, 0, max(1, min(500, $limit)), true);
        $records = array_values(array_map(static fn (ContentTypeDefinition $type): array => [
            'id' => $type->id,
            'key' => $type->key,
            'label' => $type->label,
            'singular' => $type->singular,
            'label_en' => $type->labelEn,
            'singular_en' => $type->singularEn,
            'description' => $type->description,
            'description_en' => $type->descriptionEn,
            'route_prefix' => $type->routePrefix,
            'icon' => $type->icon,
            'content' => $type->hasContent,
            'excerpt' => $type->hasExcerpt,
            'image' => $type->hasImage,
            'archive' => $type->hasArchive,
            'per_page' => $type->perPage,
            'search' => $type->searchable,
            'sitemap' => $type->inSitemap,
            'is_active' => $type->active,
            'schema' => $type->schema,
        ], $batch));

        return new ExportBatch($records, [], (int) (array_key_last($batch) ?? $cursor), count($batch) === count($types));
    }

    public function preview(array $record, ImportContext $context): ImportPreview
    {
        $key = is_string($record['key'] ?? null) ? $record['key'] : '';
        $label = ExchangeSupport::text($record['label'] ?? '', 150);
        if ($label === '' || preg_match(ContentTypeDefinition::KEY_PATTERN, $key) !== 1) {
            return new ImportPreview(ImportPreview::ACTION_INVALID, $label !== '' ? $label : '#' . (int) ($record['id'] ?? 0), '', (string) __('exchange.error.invalid_record'));
        }
        if ($this->repository->byKey($key) !== null) {
            return new ImportPreview(ImportPreview::ACTION_CONFLICT, $label, $key, (string) __('exchange.preview.slug_exists'));
        }
        $error = $this->repository->keyError($key);

        return $error !== null
            ? new ImportPreview(ImportPreview::ACTION_INVALID, $label, $key, $error)
            : new ImportPreview(ImportPreview::ACTION_CREATE, $label, $key);
    }

    public function import(array $record, ImportContext $context): ImportResult
    {
        $preview = $this->preview($record, $context);
        if ($preview->action === ImportPreview::ACTION_INVALID) {
            return new ImportResult(ImportResult::FAILED, null, $preview->message);
        }
        $existing = $this->repository->byKey($preview->conflictKey);
        if ($existing !== null && $context->conflictStrategy !== ImportContext::STRATEGY_OVERWRITE) {
            return new ImportResult(ImportResult::SKIPPED, $existing->id, $preview->message);
        }

        if ($existing !== null) {
            // Öffentliche Adressen dieser Installation ändert kein Paket: Dafür gäbe es keine Weiterleitungen.
            $record['route_prefix'] = $existing->routePrefix;
        }
        $saved = $this->repository->save($existing->id ?? 0, $record);

        return $saved['success']
            ? new ImportResult($existing !== null ? ImportResult::UPDATED : ImportResult::CREATED, (int) $saved['id'], '', AccessExchange::applyDefault(self::TYPE, $preview->conflictKey, $record, $context))
            : new ImportResult(ImportResult::FAILED, null, (string) ($saved['error'] ?? __('exchange.error.save')));
    }
}
