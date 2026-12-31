<?php
/**
 * Arbeitsfassungen von Beiträgen (4.5.0): zusätzlich zu `EditorDraftProvider` Kategorien, Schlagwörter, Kennzeichnung „Anzeige“, Vorlagen
 * und Veröffentlichungsdatum.
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\PostTags;
use CMS\Services\Content\SponsoredContentService;
use CMS\Services\FeatureHooks\SponsoredContentHooks;

if (!defined('ABSPATH')) {
    exit;
}

final class PostDraftProvider extends EditorDraftProvider
{
    protected const TABLE = 'posts';
    protected const TEMP_FOLDER = 'articles/temp/';
    protected const MEDIA_FIELDS = ['featured_image', 'featured_image_temp_path', 'og_image', 'twitter_image', 'post_meta'];

    private const SPONSORED = [
        SponsoredContentService::FIELD_PRESENT, SponsoredContentService::FIELD_ENABLED, SponsoredContentService::FIELD_LABEL,
        SponsoredContentService::FIELD_SPONSOR_NAME, SponsoredContentService::FIELD_SPONSOR_URL, SponsoredContentService::FIELD_DISCLOSURE,
    ];

    private ?\PostsModule $module = null;
    /** @var array<string, string> gespeicherte Vorlage => Vorlage, die dafür gilt */
    private array $templates = [];

    public function type(): string
    {
        return 'post';
    }

    public function fields(): array
    {
        $this->module();

        return EnglishSeo::withField(\PostsModule::FIELDS);
    }

    public function units(): array
    {
        return array_diff_key(parent::units(), ['custom_fields' => true]) + [
            'categories' => ['category_id', 'additional_category_ids'],
            'template' => ['post_template', 'post_meta'],
            'featured_image' => ['featured_image', 'featured_image_temp_path'],
            'sponsored' => self::SPONSORED,
        ] + parent::units();
    }

    public function controlUnits(): array
    {
        return array_slice(parent::controlUnits(), 0, 1) + ['publish_date' => ['fields' => ['publish_date', 'publish_time'], 'clearable' => false]] + parent::controlUnits();
    }

    public function controlActions(): array
    {
        return ['treat_update_as_new', ...parent::controlActions()];
    }

    public function comparable(string $field, mixed $value): mixed
    {
        return match ($field) {
            SponsoredContentService::FIELD_PRESENT => '',
            'post_template' => $this->templates[$template = is_scalar($value) ? (string) $value : ''] ??= $this->module()->effectiveTemplate($template),
            'additional_category_ids' => self::sorted(self::ids(is_array($value) ? $value : [])),
            'tags' => self::sorted(array_filter(array_map(trim(...), explode(',', is_array($value) ? implode(',', array_filter($value, is_scalar(...))) : (string) $value)), static fn (string $tag): bool => $tag !== '')),
            SponsoredContentService::FIELD_ENABLED => empty($value) ? '0' : '1',
            default => parent::comparable($field, $value),
        };
    }

    public function describe(string $unit, array $values, ?array $before = null): string
    {
        $text = static fn (string $field): string => is_scalar($values[$field] ?? null) ? trim((string) $values[$field]) : '';
        switch ($unit) {
            case 'categories':
                return $this->categoryText(self::categoryIds($values));
            case 'sponsored':
                return $text(SponsoredContentService::FIELD_ENABLED) === '1'
                    ? implode("\n", array_filter(array_map($text, [SponsoredContentService::FIELD_LABEL, SponsoredContentService::FIELD_SPONSOR_NAME, SponsoredContentService::FIELD_SPONSOR_URL, SponsoredContentService::FIELD_DISCLOSURE])))
                    : '';
            default:
                return parent::describe($unit, $values, $before);
        }
    }

    public function notes(array $fields): array
    {
        $tags = array_column(PostTags::parse(is_array($fields['tags'] ?? null) ? $fields['tags'] : (string) ($fields['tags'] ?? '')), 'name');
        $new = array_diff($tags, array_map(strval(...), array_keys(PostTags::find($this->db, $tags))));

        return [...$this->categoryNotes(self::categoryIds($fields)), ...($new !== [] ? [ContentDraftService::text('note_tags', implode(', ', $new))] : [])];
    }

    /**
     * @param array<string, mixed> $fields
     * @return list<int>
     */
    private static function categoryIds(array $fields): array
    {
        return self::ids([$fields['category_id'] ?? 0, ...(is_array($fields['additional_category_ids'] ?? null) ? $fields['additional_category_ids'] : [])]);
    }

    public function controls(array $row): array
    {
        [$date, $time] = ContentFormFields::splitDateTime($row['published_at'] ?? null);

        $controls = parent::controls($row);

        return ['status' => $controls['status'], 'publish_date' => $date, 'publish_time' => $time] + $controls;
    }

    public function resume(DraftKey $key, array $fields, array $base, int $userId): ?DraftChange
    {
        $change = parent::resume($key, $fields, $base, $userId);
        if ($change === null) {
            return null;
        }
        $sponsored = SponsoredContentService::getInstance();
        SponsoredContentHooks::recordChange($key->id, $sponsored->normalizeInput($base)['value'], $sponsored->normalizeInput($fields)['value'], $userId);

        return $change;
    }

    /** Das Modul liegt bei der Verwaltung; außerhalb davon (Cron, API) lädt es niemand sonst. */
    protected function module(): \PostsModule
    {
        if ($this->module === null) {
            require_once ABSPATH . 'admin/modules/posts/PostsModule.php';
            $this->module = new \PostsModule();
        }

        return $this->module;
    }
}
