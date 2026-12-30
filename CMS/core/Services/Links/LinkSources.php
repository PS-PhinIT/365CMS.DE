<?php
/**
 * Inhalte, in denen der Broken Link Checker nach Links sucht (4.4.0, V44-15), je Sprachfassung. Papierkorb zählt nicht.
 *
 * @package CMSv2\Core\Services\Links
 */

declare(strict_types=1);

namespace CMS\Services\Links;

use CMS\Database;
use CMS\Services\Content\CustomFields\CustomFieldValueBag;
use CMS\Services\Content\Translation\TranslationRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type LinkSource array{title: string, status: string, edit_url: string, parts: list<array{locale: string, field: string, value: string, mode: string, status?: string}>} `status` der Teile nur bei weiteren Sprachfassungen
 */
final class LinkSources
{
    /** Ein Feld, das selbst eine Adresse ist. */
    public const URL = 'url';
    /** Freier Wert eines eigenen Feldes: nur vollständige Adressen, eigene Dateien und HTML. */
    public const LOOSE = 'loose';

    /** Art => [Bezeichnung, Tabelle, Bedingung] */
    public const TYPES = [
        'post' => ['Beitrag', 'posts', "status <> 'trash'"],
        'page' => ['Seite', 'pages', "status <> 'trash'"],
        'content_entry' => ['Eintrag', 'content_entries', "status <> 'trash'"],
        'reusable_block' => ['Vorlage', 'reusable_blocks', "status = 'active'"],
        'site_table' => ['Tabelle', 'site_tables', "trashed_at IS NULL AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(settings_json, '$.content_mode')), 'table') <> 'hub'"],
        'hub_site' => ['Hub-Site', 'site_tables', "trashed_at IS NULL AND JSON_UNQUOTE(JSON_EXTRACT(settings_json, '$.content_mode')) = 'hub'"],
        'menu_item' => ['Menüpunkt', 'menu_items', '1 = 1'],
        'kb_entry' => ['Glossareintrag', 'kb_entries', 'trashed_at IS NULL'],
        'download' => ['Download', 'downloads_items', "status <> 'trash'"],
        'landing_section' => ['Startseite', 'landing_sections', '1 = 1'],
        'redirect' => ['Weiterleitung', 'redirect_rules', 'is_active = 1'],
    ];

    /** Felder, in denen „Ersetzen“ schreiben darf: Art => Sprache => Spalten. */
    public const REPLACEABLE = [
        'post' => ['de' => ['content', 'excerpt'], 'en' => ['content_en', 'excerpt_en']],
        'page' => ['de' => ['content'], 'en' => ['content_en']],
        'content_entry' => ['de' => ['content'], 'en' => ['content_en']],
        'reusable_block' => ['de' => ['content'], 'en' => ['content_en']],
    ];

    private const KB_COLUMNS = ['excerpt', 'content', 'content_details', 'content_benefits', 'content_practice', 'content_notes', 'content_license', 'content_conclusion', 'content_links', 'tooltip_text'];

    private readonly Database $db;
    private readonly string $prefix;
    /** @var array<string, bool> */
    private array $available = [];

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    public static function label(string $type): string
    {
        return self::TYPES[$type][0] ?? $type;
    }

    public static function editUrl(string $type, int $id, int $menuId = 0): string
    {
        return match ($type) {
            'post' => '/admin/posts?action=edit&id=' . $id,
            'page' => '/admin/pages?action=edit&id=' . $id,
            'content_entry' => '/admin/content-entries?action=edit&id=' . $id,
            'reusable_block' => '/admin/reusable-blocks?action=edit&id=' . $id,
            'site_table' => '/admin/site-tables?action=edit&id=' . $id,
            'hub_site' => '/admin/hub-sites?action=edit&id=' . $id,
            'menu_item' => '/admin/menu-editor?menu=' . $menuId,
            'kb_entry' => '/admin/knowledgebase?section=edit&id=' . $id,
            'download' => '/admin/downloads?action=edit&id=' . $id,
            'landing_section' => '/admin/landing-page',
            default => '/admin/redirect-manager',
        };
    }

    /** @return list<int> */
    public function ids(string $type, int $afterId, int $limit): array
    {
        if (!$this->isAvailable($type)) {
            return [];
        }
        [, $table, $condition] = self::TYPES[$type];

        return array_map('intval', $this->db->get_col("SELECT id FROM {$this->prefix}{$table} WHERE id > ? AND {$condition} ORDER BY id LIMIT " . max(1, min(500, $limit)), [$afterId]) ?: []);
    }

    /** @return LinkSource|null null, wenn es den Inhalt nicht mehr gibt oder er im Papierkorb liegt */
    public function load(string $type, int $id): ?array
    {
        if ($id <= 0 || !$this->isAvailable($type)) {
            return null;
        }
        [$label, $table, $condition] = self::TYPES[$type];
        $row = $this->db->execute("SELECT * FROM {$this->prefix}{$table} WHERE id = ? AND {$condition}", [$id])->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $title = trim((string) ($row['title'] ?? $row['table_name'] ?? $row['source_path'] ?? $row['type'] ?? ''));
        $source = [
            'title' => mb_substr($title !== '' ? $title : $label . ' ' . $id, 0, 255),
            'status' => match (true) {
                $type === 'kb_entry' => (int) ($row['is_active'] ?? 1) === 1 ? 'published' : 'draft',
                default => (string) ($row['status'] ?? ''),
            },
            'edit_url' => self::editUrl($type, $id, (int) ($row['menu_id'] ?? 0)),
            'parts' => [],
        ];
        $add = static function (string $locale, string $field, mixed $value, string $mode = LinkWalker::CONTENT, ?string $status = null) use (&$source): void {
            if (is_string($value) && trim($value) !== '') {
                $source['parts'][] = ['locale' => $locale, 'field' => $field, 'value' => $value, 'mode' => $mode] + ($status !== null ? ['status' => $status] : []);
            }
        };

        // Eigene Felder und Sprachfassungen (4.4.0).
        $extras = function (string $locale) use ($add, $row, $type, $id): void {
            if (trim((string) ($row['custom_fields_json'] ?? '')) !== '') {
                $values = CustomFieldValueBag::fromJson((string) $row['custom_fields_json'])->all();
                array_walk_recursive($values, static fn (mixed $value) => $add($locale, 'custom_fields_json', $value, self::LOOSE));
            }
            foreach ($this->translations($type, $id) as $translation) {
                $add((string) $translation['locale'], 'content_json', $translation['content_json'], LinkWalker::CONTENT, (string) $translation['status']);
                $add((string) $translation['locale'], 'excerpt', $translation['excerpt'], LinkWalker::CONTENT, (string) $translation['status']);
            }
        };

        switch ($type) {
            case 'post':
            case 'page':
            case 'content_entry':
            case 'reusable_block':
                foreach (self::REPLACEABLE[$type] as $locale => $columns) {
                    foreach ($columns as $column) {
                        $add($locale, $column, $row[$column] ?? null);
                    }
                }
                if ($type === 'reusable_block') {
                    break;
                }
                $extras('de');
                break;
            case 'site_table':
                $types = [];
                foreach ((array) json_decode((string) ($row['columns_json'] ?? ''), true) as $column) {
                    if (is_array($column)) {
                        $types[(string) ($column['label'] ?? '')] = (string) ($column['type'] ?? 'text');
                    }
                }
                foreach ((array) json_decode((string) ($row['rows_json'] ?? ''), true) as $cells) {
                    foreach (is_array($cells) ? $cells : [] as $name => $cell) {
                        $add('', 'rows_json', $cell, in_array($types[$name] ?? '', ['link', 'image'], true) && !str_contains((string) $cell, '<') ? self::URL : LinkWalker::CONTENT);
                    }
                }
                $add('', 'description', $row['description'] ?? null);
                break;
            case 'hub_site':
                $add('', 'settings_json', $row['settings_json'] ?? null, LinkWalker::SETTINGS);
                $add('', 'rows_json', $row['rows_json'] ?? null, LinkWalker::SETTINGS);
                $add('', 'description', $row['description'] ?? null);
                break;
            case 'menu_item':
                $add('', 'url', $row['url'] ?? null, self::URL);
                foreach ((array) json_decode((string) ($row['i18n_json'] ?? ''), true) as $locale => $own) {
                    $add((string) $locale, 'i18n_json', is_array($own) ? ($own['url'] ?? null) : null, self::URL);
                }
                break;
            case 'kb_entry':
                foreach (self::KB_COLUMNS as $column) {
                    $add('', $column, $row[$column] ?? null);
                }
                $extras('');
                break;
            case 'download':
                $add('', 'summary', $row['summary'] ?? null);
                $add('', 'description', $row['description'] ?? null);
                $add('', 'external_links', $row['external_links'] ?? null, LinkWalker::SETTINGS);
                $extras('');
                break;
            case 'landing_section':
                $add('', 'data', $row['data'] ?? null, LinkWalker::SETTINGS);
                break;
            case 'redirect':
                $add('', 'target_url', $row['target_url'] ?? null, self::URL);
                break;
        }

        return $source;
    }

    /**
     * Links eines Feldes melden und auf Wunsch ersetzen.
     *
     * @param \Closure(string $url, string $text): ?string $visit neue Adresse oder null
     */
    public static function walk(string $value, string $mode, \Closure $visit): string
    {
        if ($mode === self::URL) {
            [$url, $text] = array_map('trim', explode('|', $value, 2) + [1 => '']);
            $visit($url, $text);

            return $value;
        }
        if ($mode === self::LOOSE && !str_contains($value, '<') && !str_starts_with(ltrim($value), '{')) {
            $url = trim($value);
            if (preg_match('#^https?://\S+$#i', $url) === 1 || LinkTarget::parse($url)?->kind === LinkTarget::FILE) {
                $visit($url, '');
            }

            return $value;
        }

        return LinkWalker::walk($value, $visit, $mode === LinkWalker::SETTINGS ? LinkWalker::SETTINGS : LinkWalker::CONTENT);
    }

    /** @return list<array<string, mixed>> je Fassung `locale`, `status`, `content_json`, `excerpt` */
    private function translations(string $type, int $id): array
    {
        if (!isset(TranslationRepository::TYPES[$type])) {
            return [];
        }
        try {
            return $this->db->execute(
                "SELECT locale, status, content_json, excerpt FROM {$this->prefix}content_translations WHERE site_id = ? AND entity_type = ? AND entity_id = ? AND locale NOT IN ('de', ?)",
                // Englisch steht bei Beiträgen, Seiten und Einträgen in den Spalten und ist hier nur gespiegelt.
                [TranslationRepository::SITE_ID, $type, $id, TranslationRepository::isTableOnly($type) ? 'de' : 'en']
            )->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function isAvailable(string $type): bool
    {
        return isset(self::TYPES[$type]) && ($this->available[$type] ??= $this->db->tableExists($this->prefix . self::TYPES[$type][1]));
    }
}
