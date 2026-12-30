<?php
/**
 * Export/Import der Definitionen eigener Felder (`custom_field_groups` samt `custom_fields`, Typ `custom_field_group`).
 *
 * Läuft vor Seiten und Beiträgen, damit deren Feldwerte beim Import gegen die Definition geprüft werden. Konfliktschlüssel
 * ist der Slug der Gruppe. Feldschlüssel sind über alle Gruppen eindeutig: Bei `overwrite` werden vorhandene Felder der
 * Gruppe mit gleichem Typ aktualisiert und fehlende ergänzt, nie gelöscht. `rename` wirkt wie `skip`, denn eine zweite
 * Gruppe hätte dieselben, bereits vergebenen Schlüssel.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Exchange;

use CMS\Database;
use CMS\Services\Content\CustomFields\CustomFieldDefinition;
use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;
use CMS\Services\Content\CustomFields\CustomFieldReferences;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\CustomFields\CustomFieldTypes;
use CMS\Services\Content\CustomFields\CustomFieldValueBag;
use CMS\Services\ContentTypes\ExchangeFilter;
use CMS\Services\ContentTypes\ExchangeProvider;
use CMS\Services\ContentTypes\ExportBatch;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\ContentTypes\ImportPreview;
use CMS\Services\ContentTypes\ImportResult;

if (!defined('ABSPATH')) {
    exit;
}

final class CustomFieldGroupExchangeProvider implements ExchangeProvider, ReportsExchangeAuthors
{
    public const TYPE = 'custom_field_group';
    private const MAX_FIELDS = 200;

    private CustomFieldDefinitionRepository $repository;

    public function __construct(?CustomFieldDefinitionRepository $repository = null)
    {
        $this->repository = $repository ?? CustomFieldDefinitionRepository::getInstance();
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return (string) __('exchange.type.custom_field_group');
    }

    public function capability(): string
    {
        return 'manage_settings';
    }

    public function importPriority(): int
    {
        return 15;
    }

    /** Konten aus Benutzerfeldern (V44-09), damit der Import sie wie Autoren zuordnen kann. */
    public function exchangeAuthorIds(): array
    {
        $keys = array_keys(array_filter($this->repository->fields(), static fn (CustomFieldDefinition $field): bool => $field->type === CustomFieldTypes::USER && $field->exportable));
        if ($keys === []) {
            return [];
        }
        $db = Database::instance();
        $ids = [];
        foreach (['posts', 'pages', 'content_entries'] as $table) {
            foreach ($db->get_col('SELECT ' . CustomFieldService::COLUMN . " FROM {$db->getPrefix()}{$table} WHERE " . CustomFieldService::COLUMN . ' LIKE \'%"user:%\'') ?: [] as $json) {
                $bag = CustomFieldValueBag::fromJson((string) $json);
                foreach ($keys as $key) {
                    foreach ((array) $bag->get($key) as $reference) {
                        if (is_string($reference) && str_starts_with($reference, 'user:')) {
                            $ids[(int) substr($reference, 5)] = true;
                        }
                    }
                }
            }
        }

        return array_keys($ids);
    }

    public function countExport(ExchangeFilter $filter): int
    {
        return count($this->repository->groups());
    }

    public function exportBatch(ExchangeFilter $filter, int $cursor, int $limit): ExportBatch
    {
        $groups = $this->repository->groups();
        ksort($groups);
        $pending = array_filter($groups, static fn (int $id): bool => $id > $cursor, ARRAY_FILTER_USE_KEY);
        $batch = array_slice($pending, 0, max(1, min(500, $limit)), true);
        $records = [];
        foreach ($batch as $group) {
            $group['locations']['categories'] = array_values(array_filter(array_map(
                static fn (string $reference): ?string => CustomFieldReferences::getInstance()->portable($reference),
                $group['locations']['categories']
            )));
            $group['fields'] = array_map(static fn (CustomFieldDefinition $field): array => [
                'key' => $field->key,
                'name' => $field->name,
                'type' => $field->type,
                'help_text' => $field->helpText,
                'options' => array_map(static fn (int|string $value, string $label): array => ['value' => (string) $value, 'label' => $label], array_keys($field->options), $field->options),
                'sort_order' => $field->sortOrder,
                'is_public' => $field->public,
                'is_searchable' => $field->searchable,
                'is_exportable' => $field->exportable,
                'is_active' => $field->ownActive,
            ] + $field->rules() + $field->settings, $group['fields']);
            $records[] = $group;
        }

        return new ExportBatch($records, [], (int) (array_key_last($batch) ?? $cursor), count($batch) === count($pending));
    }

    public function preview(array $record, ImportContext $context): ImportPreview
    {
        $name = ExchangeSupport::text($record['name'] ?? '', 150);
        $slug = mb_substr(ExchangeSupport::slug(is_string($record['slug'] ?? null) ? $record['slug'] : '', $name), 0, 90);
        $targets = is_array($record['targets'] ?? null) ? array_intersect(array_keys(CustomFieldDefinitionRepository::targets()), array_filter($record['targets'], 'is_string')) : [];
        // Die Vorschau läuft vor dem Import: Der Inhaltstyp der Gruppe kann noch aus demselben Paket kommen; import() prüft endgültig.
        $pendingTarget = !empty($record['targets']) && isset($context->manifest['types'][ContentTypeExchangeProvider::TYPE]);
        if ($name === '' || $slug === '' || ($targets === [] && !$pendingTarget)) {
            return new ImportPreview(ImportPreview::ACTION_INVALID, $name !== '' ? $name : '#' . (int) ($record['id'] ?? 0), '', (string) __('exchange.error.invalid_record'));
        }

        return $this->repository->groupBySlug($slug) !== null
            ? new ImportPreview(ImportPreview::ACTION_CONFLICT, $name, $slug, (string) __('exchange.preview.slug_exists'))
            : new ImportPreview(ImportPreview::ACTION_CREATE, $name, $slug);
    }

    public function import(array $record, ImportContext $context): ImportResult
    {
        $preview = $this->preview($record, $context);
        if ($preview->action === ImportPreview::ACTION_INVALID) {
            return new ImportResult(ImportResult::FAILED, null, $preview->message);
        }

        $existing = $this->repository->groupBySlug($preview->conflictKey);
        if ($existing !== null && $context->conflictStrategy !== ImportContext::STRATEGY_OVERWRITE) {
            return new ImportResult(ImportResult::SKIPPED, $existing['id'], $preview->message);
        }

        $saved = $this->repository->saveGroup($existing['id'] ?? 0, ['slug' => $preview->conflictKey] + array_intersect_key($record, array_flip(['name', 'targets', 'display', 'locations', 'sort_order', 'is_active'])));
        $groupId = (int) ($saved['id'] ?? 0);
        if (!$saved['success'] || $groupId <= 0) {
            return new ImportResult(ImportResult::FAILED, null, (string) ($saved['error'] ?? __('exchange.error.save')));
        }

        $problems = [];
        foreach (array_slice(is_array($record['fields'] ?? null) ? $record['fields'] : [], 0, self::MAX_FIELDS) as $input) {
            $key = is_array($input) && is_string($input['key'] ?? null) ? $input['key'] : '';
            $current = $this->repository->fields()[$key] ?? null;
            if ($key === '') {
                continue;
            }
            if ($current !== null && ($current->groupId !== $groupId || $current->type !== ($input['type'] ?? null))) {
                $problems[] = sprintf('Feld „%s“ ist hier schon mit anderer Gruppe oder anderem Typ vergeben.', $key);
                continue;
            }
            $input['options'] = self::options($input['options'] ?? null);
            $result = $this->repository->saveField($current->id ?? 0, $groupId, $input);
            if (!$result['success']) {
                $problems[] = $key . ': ' . (string) ($result['error'] ?? '');
            }
        }

        return new ImportResult($existing !== null ? ImportResult::UPDATED : ImportResult::CREATED, $groupId, implode(' ', $problems));
    }

    /** @return array<string, string> Wert => Bezeichnung */
    private static function options(mixed $options): array
    {
        $parsed = [];
        foreach (is_array($options) ? $options : [] as $option) {
            if (is_array($option) && is_scalar($option['value'] ?? null)) {
                $parsed[(string) $option['value']] = is_scalar($option['label'] ?? null) ? (string) $option['label'] : '';
            }
        }

        return $parsed;
    }
}
