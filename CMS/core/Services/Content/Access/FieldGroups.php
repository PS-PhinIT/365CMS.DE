<?php
declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\Hooks;
use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Drafts\EnglishSeo;
use CMS\Services\Content\Drafts\TranslationDraftProvider;
use CMS\Services\Content\SponsoredContentService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Feldgruppen der Bereichsregeln (4.6.1): welches Formularfeld und welche Spalte zu welcher Gruppe gehört. Status und Termin der
 * Veröffentlichung gehören zu keiner Gruppe, sondern zur Aktion „veröffentlichen“.
 */
final class FieldGroups
{
    /** Filter, mit dem Plugins ihre Formularfelder einer Gruppe zuordnen */
    public const FILTER = 'cms_content_field_groups';

    /** Statt einer Gruppe: Angabe der Aktion „veröffentlichen“, der Aktion „bearbeiten“ oder des CMS selbst */
    public const PUBLISH = '@publish';
    public const EDIT = '@edit';
    public const SYSTEM = '@system';

    /** Termine, die im Formular bei Status und Aktionen stehen und trotzdem zur Gruppe „Termine“ gehören */
    public const PLANNING = ['planned_date', 'planned_time', 'review_done'];

    public const PUBLISHING = ['status', 'publish_intent', 'publish_date', 'publish_time', 'published_date', 'published_time', 'treat_update_as_new'];

    public const SPONSORED = [
        SponsoredContentService::FIELD_PRESENT, SponsoredContentService::FIELD_ENABLED, SponsoredContentService::FIELD_LABEL,
        SponsoredContentService::FIELD_SPONSOR_NAME, SponsoredContentService::FIELD_SPONSOR_URL, SponsoredContentService::FIELD_DISCLOSURE,
    ];

    /** @var array<string, string> Spalte von `posts`, `pages` und `content_entries` => Gruppe oder Aktion */
    private const COLUMNS = [
        'title' => 'title', 'title_en' => 'title', 'hide_title' => 'title',
        'slug' => 'slug', 'slug_en' => 'slug',
        'content' => 'text', 'content_en' => 'text', 'show_title_toc' => 'text',
        'excerpt' => 'excerpt', 'excerpt_en' => 'excerpt',
        'featured_image' => 'image',
        'meta_title' => 'seo', 'meta_description' => 'seo',
        'category_id' => 'category',
        'tags' => 'tags',
        'post_template' => 'template', 'page_template' => 'template', 'page_meta_json' => 'template',
        // Dazu die Kennzeichnung „Anzeige“ im Block `_cms`; die übernimmt SponsoredContentHooks einzeln.
        'post_meta_json' => 'template',
        'author_display_name' => 'byline', 'author_display_url' => 'byline',
        'custom_fields_json' => 'custom',
        'content_updated_at' => 'dates', 'planned_at' => 'dates', 'expires_at' => 'dates', 'review_due_at' => 'dates',
        'status' => self::PUBLISH, 'published_at' => self::PUBLISH, 'access_rule_id' => self::PUBLISH,
        'access_after_days' => self::PUBLISH, 'access_for_days' => self::PUBLISH,
        'allow_comments' => self::EDIT,
    ];

    private function __construct()
    {
    }

    /**
     * Gruppe je Formularfeld. Der Kern geht vor: Ein Plugin ordnet nur eigene Felder zu.
     *
     * @param string $type `post`, `page` oder Schlüssel eines Inhaltstyps
     * @return array<string, string> Feld => Gruppe, PUBLISH oder SYSTEM
     */
    public static function map(string $type): array
    {
        $core = self::core($type);
        $added = Hooks::applyFilters(self::FILTER, $core, $type);

        return $core + array_filter(is_array($added) ? $added : [], static fn (mixed $group, int|string $field): bool => is_string($field) && is_string($group) && self::isGroup($group), ARRAY_FILTER_USE_BOTH);
    }

    public static function isGroup(string $group): bool
    {
        return in_array($group, ContentRights::FIELD_GROUPS, true) || preg_match('/^' . ContentRights::FIELD_CUSTOM . ':[a-z0-9][a-z0-9_-]{0,98}$/D', $group) === 1;
    }

    /** Sprache eines Formularfelds: Nur Felder mit der Endung `_en` sind englisch, gemeinsame Angaben gehören zu Deutsch. */
    public static function locale(string $field): string
    {
        return DraftFields::isEnglish($field) ? 'en' : ContentRights::MAIN_LOCALE;
    }

    /** Gruppe oder Aktion einer Spalte; alles Übrige schreibt nur das CMS. */
    public static function column(string $column): string
    {
        return self::COLUMNS[$column] ?? self::SYSTEM;
    }

    /** @return array<string, string> Kürzel eines eigenen Felds => `custom:<slug>` seiner Feldgruppe */
    public static function customFields(): array
    {
        $groups = [];
        foreach (CustomFieldDefinitionRepository::getInstance()->groups() as $group) {
            foreach ($group['fields'] as $field) {
                $groups[$field->key] = ContentRights::FIELD_CUSTOM . ':' . $group['slug'];
            }
        }

        return $groups;
    }

    /** @return array<string, string> */
    private static function core(string $type): array
    {
        $texts = ['title' => 'title', 'slug' => 'slug', 'content' => 'text', 'excerpt' => 'excerpt'];
        $fields = [];
        foreach ($texts as $field => $group) {
            $fields += [$field => $group, DraftFields::english($field) => $group];
        }
        $fields += ['featured_image' => 'image', 'featured_image_temp_path' => 'image', EnglishSeo::FIELD => 'seo']
            + array_fill_keys(ContentFormFields::SEO_FORM, 'seo')
            + array_fill_keys(ContentFormFields::CUSTOM, 'custom')
            + array_fill_keys(self::PUBLISHING, self::PUBLISH);
        if (RightsSubject::hasCategories($type)) {
            $fields += ['category_id' => 'category'] + array_fill_keys([...ContentFormFields::DATES, ...self::PLANNING], 'dates');
        }
        $fields += match ($type) {
            ContentWorkflow::TYPE_POST => [
                'additional_category_ids' => 'category', 'tags' => 'tags', 'post_template' => 'template', 'post_meta' => 'template',
                'author_display_name' => 'byline', 'author_display_url' => 'byline',
            ] + array_fill_keys(self::SPONSORED, 'sponsored'),
            ContentWorkflow::TYPE_PAGE => ['hide_title' => 'title', 'show_title_toc' => 'text', 'page_template' => 'template', 'page_meta' => 'template'],
            default => [],
        };

        // Zu welchem deutschen Text eine weitere Sprachfassung gehört, vermerkt das CMS.
        $fields += [TranslationDraftProvider::SOURCE => self::SYSTEM];

        // Lockert jemand damit den Zugriff, verlangt das „veröffentlichen“; das prüft der Dienst der Zugriffsregeln.
        return $fields + ['access_rule_id' => self::SYSTEM, 'access_after_days' => self::SYSTEM, 'access_for_days' => self::SYSTEM] + array_fill_keys([...ContentFormFields::CONTROL, CustomFieldService::FIELD_TEMPLATE], self::SYSTEM);
    }
}
