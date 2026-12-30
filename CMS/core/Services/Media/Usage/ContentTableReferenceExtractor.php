<?php
/**
 * Extraktor des Cores für den Verwendungsindex (4.1.0, Bereich 2b). Nur lesende Abfragen mit gebundenen Parametern.
 *
 * @package CMSv2\Core\Services\Media\Usage
 */

declare(strict_types=1);

namespace CMS\Services\Media\Usage;

use CMS\Database;
use CMS\Services\Content\CustomFields\CustomFieldValueBag;
use CMS\Services\Content\Drafts\ContentDraftRepository;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Media\MediaReferenceExtractor;
use CMS\Services\Media\MediaReferenceTitles;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Beiträge, Seiten und Einträge eigener Inhaltstypen: Beitragsbild, Social-Bilder, Inhalt (DE/EN, Editor.js oder HTML), Auszug.
 */
final class ContentTableReferenceExtractor implements MediaReferenceExtractor, MediaReferenceTitles
{
    public function __construct(
        private readonly string $type,
        private readonly string $label,
        private readonly string $table,
        private readonly string $editUrl,
        /** @var list<string> Auszugsspalten (Seiten haben kein `excerpt_en`) */
        private readonly array $excerptColumns = ['excerpt'],
    ) {
    }

    public static function posts(): self
    {
        return new self('post', 'Beitrag', 'posts', '/admin/posts?action=edit&id=', ['excerpt', 'excerpt_en']);
    }

    public static function pages(): self
    {
        return new self('page', 'Seite', 'pages', '/admin/pages?action=edit&id=', ['excerpt']);
    }

    /** 4.4.0: Einträge aller eigenen Inhaltstypen (eine Tabelle, IDs über alle Typen eindeutig). */
    public static function entries(): self
    {
        return new self('content_entry', 'Eintrag', 'content_entries', '/admin/content-entries?action=edit&id=', ['excerpt', 'excerpt_en']);
    }

    public function contentType(): string
    {
        return $this->type;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function ids(int $afterId, int $limit): array
    {
        $db = Database::instance();

        return array_map('intval', $db->get_col(
            "SELECT id FROM {$db->getPrefix()}{$this->table} WHERE id > ? ORDER BY id ASC LIMIT " . max(1, min(1000, $limit)),
            [$afterId]
        ));
    }

    public function load(int $id): ?array
    {
        $db = Database::instance();
        $excerpts = array_values(array_intersect($this->excerptColumns, ['excerpt', 'excerpt_en']));
        $row = $db->get_row(
            "SELECT id, title, slug, featured_image, content, content_en, custom_fields_json" . ($excerpts !== [] ? ', ' . implode(', ', $excerpts) : '')
                . " FROM {$db->getPrefix()}{$this->table} WHERE id = ? LIMIT 1",
            [$id]
        );
        if ($row === null) {
            return null;
        }

        // 4.4.6: Vorschaubilder für soziale Netzwerke; seo_meta kennt nur Beiträge und Seiten.
        $social = in_array($this->type, ['post', 'page'], true)
            ? $db->get_row("SELECT og_image, twitter_image FROM {$db->getPrefix()}seo_meta WHERE content_type = ? AND content_id = ? LIMIT 1", [$this->type, $id])
            : null;

        return [
            'title' => self::title((string) ($row->title ?? ''), (string) ($row->slug ?? ''), $this->label, $id),
            'edit_url' => $this->editUrl . $id,
            'values' => [
                ['context' => 'setting', 'value' => (string) ($social->og_image ?? '')],
                ['context' => 'setting', 'value' => (string) ($social->twitter_image ?? '')],
                ['context' => 'featured', 'value' => (string) ($row->featured_image ?? '')],
                ['context' => 'content', 'value' => (string) ($row->content ?? '')],
                ['context' => 'content', 'value' => (string) ($row->excerpt ?? '')],
                ['context' => 'content_en', 'value' => (string) ($row->content_en ?? '')],
                ['context' => 'content_en', 'value' => (string) ($row->excerpt_en ?? '')],
                // 4.4.0 (V44-01): Bilder und Links in eigenen Feldern.
                ['context' => 'content', 'value' => array_values(CustomFieldValueBag::fromJson(isset($row->custom_fields_json) ? (string) $row->custom_fields_json : null)->all())],
                // 4.4.0 (V44-02): Texte und Vorschaubilder weiterer Sprachen.
                ...array_map(static fn (string $text): array => ['context' => 'content', 'value' => $text], TranslationRepository::getInstance()->texts($this->type, $id)),
                // 4.5.0: Ein Bild, das bisher nur in der Arbeitsfassung steht, wird gebraucht.
                ...(ContentDraftRepository::available($db) ? (new ContentDraftRepository($db))->mediaValues($this->type, $id) : []),
            ],
        ];
    }

    /**
     * Audit 4.2.0 (AP-12.1): nur Titel und Slug vieler Inhalte in einer Abfrage, ohne Inhaltsspalten.
     *
     * @param list<int> $ids
     * @return array<int, array{title:string, edit_url:string}>
     */
    public function describeMany(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $db = Database::instance();
        $described = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $db->get_results(
                "SELECT id, title, slug FROM {$db->getPrefix()}{$this->table} WHERE id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')',
                $chunk
            ) ?: [];
            foreach ($rows as $row) {
                $id = (int) $row->id;
                $described[$id] = [
                    'title' => self::title((string) ($row->title ?? ''), (string) ($row->slug ?? ''), $this->label, $id),
                    'edit_url' => $this->editUrl . $id,
                ];
            }
        }

        return $described;
    }

    public static function title(string $title, string $slug, string $label, int $id): string
    {
        $title = trim($title);
        if ($title !== '') {
            return $title;
        }

        return trim($slug) !== '' ? trim($slug) : $label . ' #' . $id;
    }
}
