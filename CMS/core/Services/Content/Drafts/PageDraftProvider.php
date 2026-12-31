<?php
/**
 * Arbeitsfassungen von Seiten (4.5.0): zusätzlich zu `EditorDraftProvider` Seitenvorlage samt Zusatzfeldern, Seitenbild und die Schalter für
 * Titel und Inhaltsverzeichnis. Rechtstexte sind über die Nummer der Seite zugeordnet; Weiterleitung, Sitemap und
 * Suchindex laufen wie beim direkten Speichern über `PagesModule::announceSave()`.
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

use CMS\Services\Content\ContentSave;

if (!defined('ABSPATH')) {
    exit;
}

final class PageDraftProvider extends EditorDraftProvider
{
    protected const TABLE = 'pages';
    protected const SEO_DEFAULTS = ['sitemap_changefreq' => 'weekly'] + parent::SEO_DEFAULTS;
    protected const TEMP_FOLDER = 'pages/temp/';
    protected const MEDIA_FIELDS = ['featured_image', 'featured_image_temp_path', 'og_image', 'twitter_image', 'page_meta'];

    private ?\PagesModule $module = null;
    /** @var array<string, string> gespeicherte Vorlage => Vorlage, die dafür gilt */
    private array $templates = [];

    public function type(): string
    {
        return 'page';
    }

    public function fields(): array
    {
        $this->module();

        return EnglishSeo::withField(\PagesModule::FIELDS);
    }

    public function units(): array
    {
        return array_diff_key(parent::units(), ['custom_fields' => true]) + [
            'category' => ['category_id'],
            'template' => ['page_template', 'page_meta'],
            'page_image' => ['featured_image', 'featured_image_temp_path'],
        ] + parent::units();
    }

    public function comparable(string $field, mixed $value): mixed
    {
        return match ($field) {
            'page_template' => $this->templates[$template = is_scalar($value) ? trim((string) $value) : ''] ??= $this->module()->effectiveTemplate($template),
            'page_meta' => DraftFields::comparable(array_map(self::entry(...), is_array($value) ? $value : [])),
            'hide_title', 'show_title_toc' => empty($value) ? '0' : '1',
            default => parent::comparable($field, $value),
        };
    }

    public function describe(string $unit, array $values, ?array $before = null): string
    {
        return match ($unit) {
            'category' => $this->categoryText(self::ids([$values['category_id'] ?? 0])),
            'template' => $this->templateText($values),
            'hide_title', 'show_title_toc' => ContentDraftService::text(empty($values[$unit]) ? 'no' : 'yes'),
            default => parent::describe($unit, $values, $before),
        };
    }

    public function notes(array $fields): array
    {
        return $this->categoryNotes(self::ids([$fields['category_id'] ?? 0]));
    }

    protected function write(ContentSave $save): void
    {
        if (!$this->module()->applySave($save)) {
            throw new \RuntimeException('Die Seite konnte nicht geschrieben werden.');
        }
    }

    /** Listen eines Vorlagenfelds stehen als JSON-Text im Formular; Einrückung und Reihenfolge der Schlüssel zählen nicht. */
    private static function entry(mixed $value): mixed
    {
        $decoded = is_string($value) && preg_match('/^\s*[\[{]/', $value) === 1 ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : $value;
    }

    /** @param array<string, mixed> $values */
    private function templateText(array $values): string
    {
        $template = is_scalar($values['page_template'] ?? null) ? $this->comparable('page_template', $values['page_template']) : '';
        $definition = array_column($this->module()->getPageTemplateDefinitions(), null, 'id')[$template] ?? [];
        $lines = [(string) ($definition['label'] ?? $template)];
        foreach (is_array($values['page_meta'] ?? null) ? $values['page_meta'] : [] as $field => $value) {
            $value = self::entry($value);
            $text = is_array($value)
                ? implode('; ', array_map(static fn (mixed $item): string => is_array($item) ? implode(', ', array_filter($item, is_scalar(...))) : (is_scalar($item) ? (string) $item : ''), $value))
                : trim(is_scalar($value) ? (string) $value : '');
            if ($text !== '') {
                $lines[] = ($definition['meta_fields'][$field]['label'] ?? $field) . ': ' . $text;
            }
        }

        return implode("\n", $lines);
    }

    /** Das Modul liegt bei der Verwaltung; außerhalb davon (Cron, API) lädt es niemand sonst. */
    protected function module(): \PagesModule
    {
        if ($this->module === null) {
            require_once ABSPATH . 'admin/modules/pages/PagesModule.php';
            $this->module = new \PagesModule();
        }

        return $this->module;
    }
}
