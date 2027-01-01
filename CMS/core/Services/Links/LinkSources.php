<?php
/**
 * Inhalte, in denen der Broken Link Checker nach Links sucht (4.4.0, V44-15), je Sprachfassung. Papierkorb zählt nicht.
 *
 * Profile zählen nur, soweit Besucher ohne Anmeldung sie sehen, Theme-Einstellungen nur beim aktiven Theme, Hub-Vorlagen nur, wenn eine
 * Hub-Site sie verwendet (4.5.1).
 *
 * @package CMSv2\Core\Services\Links
 */

declare(strict_types=1);

namespace CMS\Services\Links;

use CMS\Database;
use CMS\Services\Content\CustomFields\CustomFieldValueBag;
use CMS\Services\Content\SponsoredContentService;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Forms\FormCases;
use CMS\Services\MemberService;
use CMS\Services\SiteTable\SiteTableRepository;
use CMS\Services\SiteTable\SiteTableSql;
use CMS\Services\SiteTable\SiteTableTemplateRegistry;
use CMS\Services\ThemeCustomizer;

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
    /** Einfacher Text mit ausgeschriebenen Adressen, auch HTML aus einem Import (4.5.1). */
    public const TEXT = 'text';
    /** Formulartext mit Links der Form `[Text](/seite)` (4.5.1). */
    public const MARKDOWN = 'markdown';

    /** Art => [Bezeichnung, Tabelle, Bedingung] */
    public const TYPES = [
        'post' => ['Beitrag', 'posts', "status <> 'trash'"],
        'page' => ['Seite', 'pages', "status <> 'trash'"],
        'content_entry' => ['Eintrag', 'content_entries', "status <> 'trash'"],
        'reusable_block' => ['Vorlage', 'reusable_blocks', "status = 'active'"],
        'site_table' => ['Tabelle', 'site_tables', 'trashed_at IS NULL AND ' . SiteTableSql::IS_TABLE],
        'hub_site' => ['Hub-Site', 'site_tables', 'trashed_at IS NULL AND ' . SiteTableSql::IS_HUB],
        'menu_item' => ['Menüpunkt', 'menu_items', '1 = 1'],
        'kb_entry' => ['Glossareintrag', 'kb_entries', 'trashed_at IS NULL'],
        'download' => ['Download', 'downloads_items', "status <> 'trash'"],
        'landing_section' => ['Startseite', 'landing_sections', '1 = 1'],
        'redirect' => ['Weiterleitung', 'redirect_rules', 'is_active = 1'],
        'category' => ['Kategorie', 'post_categories', '1 = 1'],
        'tag' => ['Schlagwort', 'post_tags', '1 = 1'],
        'form' => ['Formular', 'form_forms', "status = 'active' AND trashed_at IS NULL"],
        'theme_setting' => ['Theme-Einstellung', 'theme_customizations', 'user_id IS NULL'],
        // Die Nummer ist die der ersten Hub-Site mit dieser Vorlage; Vorlagen selbst haben keine.
        'hub_template' => ['Hub-Vorlage', 'site_tables', 'trashed_at IS NULL AND ' . SiteTableSql::IS_HUB],
        // Welche Profile öffentlich sind, entscheidet MemberService in load().
        'user_profile' => ['Profil', 'users', '1 = 1'],
    ];

    /** Felder, in denen „Ersetzen“ schreiben darf: Art => Sprache => Spalten. */
    public const REPLACEABLE = [
        'post' => ['de' => ['content', 'excerpt'], 'en' => ['content_en', 'excerpt_en']],
        'page' => ['de' => ['content'], 'en' => ['content_en']],
        'content_entry' => ['de' => ['content'], 'en' => ['content_en']],
        'reusable_block' => ['de' => ['content'], 'en' => ['content_en']],
    ];

    private const KB_COLUMNS = ['excerpt', 'content', 'content_details', 'content_benefits', 'content_practice', 'content_notes', 'content_license', 'content_conclusion', 'content_links', 'tooltip_text'];

    /** Theme-Einstellungen mit diesen Namen nennen eine Datei und keinen Link. */
    private const ASSET_SETTING = '/image|img|logo|icon|background|banner|photo|avatar|poster|video|font|javascript|css/i';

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
            'category' => '/admin/post-categories?edit=' . $id,
            'tag' => '/admin/post-tags?edit=' . $id,
            'form' => '/admin/forms?action=edit&id=' . $id,
            'theme_setting' => '/admin/theme-editor',
            'hub_template' => '/admin/hub-sites?action=templates',
            'user_profile' => '/admin/users?action=edit&id=' . $id,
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
        $limit = max(1, min(500, $limit));
        if ($type === 'user_profile') {
            return array_map('intval', $this->db->get_col(
                "SELECT user_id FROM {$this->prefix}user_meta WHERE meta_key = 'privacy_settings' AND user_id > ? AND meta_value LIKE '%\"public\"%' ORDER BY user_id LIMIT {$limit}",
                [$afterId]
            ) ?: []);
        }
        if ($type === 'hub_template') {
            return array_slice(array_values(array_filter(array_keys($this->hubTemplates()), static fn (int $id): bool => $id > $afterId)), 0, $limit);
        }
        $params = [$afterId];
        if ($type === 'theme_setting') {
            $condition .= ' AND theme_slug = ?';
            $params[] = ThemeCustomizer::instance()->getTheme();
        }

        return array_map('intval', $this->db->get_col("SELECT id FROM {$this->prefix}{$table} WHERE id > ? AND {$condition} ORDER BY id LIMIT {$limit}", $params) ?: []);
    }

    /**
     * Fundstellen von Inhalten entfernen, die es nicht mehr gibt, die im Papierkorb liegen oder die Besucher nicht mehr sehen (4.5.1).
     * Fehlt die Tabelle einer Quelle, bleibt ihr Bestand stehen.
     */
    public function removeVanished(string $type): void
    {
        if (!$this->isAvailable($type)) {
            return;
        }
        [, $table, $condition] = self::TYPES[$type];
        if (!in_array($type, ['user_profile', 'hub_template', 'theme_setting'], true)) {
            $this->db->execute("DELETE FROM {$this->prefix}link_usages WHERE source_type = ? AND source_id NOT IN (SELECT id FROM {$this->prefix}{$table} WHERE {$condition})", [$type]);

            return;
        }
        foreach ($this->db->get_col("SELECT DISTINCT source_id FROM {$this->prefix}link_usages WHERE source_type = ?", [$type]) ?: [] as $id) {
            if ($this->load($type, (int) $id) === null) {
                $this->db->execute("DELETE FROM {$this->prefix}link_usages WHERE source_type = ? AND source_id = ?", [$type, (int) $id]);
            }
        }
    }

    /** @return LinkSource|null null, wenn es den Inhalt nicht mehr gibt oder er im Papierkorb liegt */
    public function load(string $type, int $id): ?array
    {
        if ($id <= 0 || !$this->isAvailable($type)) {
            return null;
        }
        if ($type === 'user_profile') {
            return $this->loadProfile($id);
        }
        if ($type === 'hub_template') {
            return $this->loadHubTemplate($id);
        }
        [$label, $table, $condition] = self::TYPES[$type];
        $row = $this->db->execute("SELECT * FROM {$this->prefix}{$table} WHERE id = ? AND {$condition}", [$id])->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        if ($type === 'theme_setting') {
            return $this->themeSetting($row);
        }
        $title = trim((string) ($row['title'] ?? $row['table_name'] ?? $row['source_path'] ?? $row['name'] ?? $row['type'] ?? ''));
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
            // Ein unbekanntes Kürzel zeigt die Website nicht an; ein überlanges passt nicht in die Spalte (4.5.1).
            if (is_string($value) && trim($value) !== '' && ($locale === '' || isset(LocaleRegistry::KNOWN[$locale]))) {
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
                if ($type === 'post') {
                    $add('de', 'post_meta_json', SponsoredContentService::getInstance()->fromMetaJson($row['post_meta_json'] ?? null)['sponsor_url'] ?? null, self::LOOSE);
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
                $add('', 'settings_json', self::hubSettings((string) ($row['settings_json'] ?? '')), LinkWalker::SETTINGS);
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
            case 'category':
            case 'tag':
                $add('de', 'description', $row['description'] ?? null, self::TEXT);
                foreach ($this->termDescriptions($type, $id) as $locale => $description) {
                    $add($locale, 'description', $description, self::TEXT);
                }
                break;
            case 'form':
                $this->addFormParts($row, $add);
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

        if ($mode === self::MARKDOWN) {
            return LinkWalker::walkMarkdown($value, $visit, true);
        }
        if ($mode === self::TEXT && !str_contains($value, '<')) {
            preg_match_all('~https?://[^\s<>"\'\])]+~i', $value, $matches);
            foreach ($matches[0] as $url) {
                $visit(rtrim($url, '.,;:!?'), '');
            }

            return $value;
        }

        return LinkWalker::walk($value, $visit, $mode === LinkWalker::SETTINGS ? LinkWalker::SETTINGS : LinkWalker::CONTENT);
    }

    /** @return array<string, string> Beschreibung eines Begriffs je Sprache außer Deutsch; Englisch steht hier ebenfalls in der Tabelle */
    private function termDescriptions(string $type, int $id): array
    {
        try {
            return $this->db->execute(
                "SELECT locale, excerpt FROM {$this->prefix}" . TranslationRepository::TABLE . " WHERE site_id = ? AND entity_type = ? AND entity_id = ? AND locale <> 'de' AND excerpt IS NOT NULL",
                [TranslationRepository::SITE_ID, $type, $id]
            )->fetchAll(\PDO::FETCH_KEY_PAIR) ?: [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Texte eines Formulars, die als Link erscheinen: Einleitung, Fußtext und Absätze, dazu die Datenschutzerklärung und das Ziel nach dem
     * Absenden. Beschriftungen und Mailtexte gibt das Formular als reinen Text aus.
     *
     * @param array<string, mixed> $row
     * @param \Closure(string, string, mixed, string=): void $add
     */
    private function addFormParts(array $row, \Closure $add): void
    {
        $settings = json_decode((string) ($row['settings_json'] ?? ''), true);
        $settings = is_array($settings) ? $settings : [];
        $text = static function (string $field, mixed $value) use ($add): void {
            foreach (is_array($value) ? $value : ['' => $value] as $locale => $own) {
                $add((string) $locale, $field, $own, is_string($own) && str_starts_with(ltrim($own), '{') ? LinkWalker::CONTENT : self::MARKDOWN);
            }
        };
        $text('settings_json', $settings['intro'] ?? null);
        $text('settings_json', $settings['footer'] ?? null);
        // Widerruf und Kündigung zeigen immer die Bestätigung, nie ein eigenes Ziel.
        if (FormCases::type(['settings' => $settings]) === '') {
            $add('', 'settings_json', $settings['redirect_url'] ?? null, self::URL);
        }
        foreach ((array) json_decode((string) ($row['fields_json'] ?? ''), true) as $field) {
            if (!is_array($field)) {
                continue;
            }
            if (($field['type'] ?? '') === 'paragraph') {
                $text('fields_json', $field['content'] ?? null);
            } elseif (($field['type'] ?? '') === 'consent') {
                $add('', 'fields_json', $field['privacy_url'] ?? null, self::URL);
            }
        }
    }

    /** Einstellungen einer Hub-Site ohne die Links und Abschnitte, die seit den Vorlagen niemand mehr sieht. */
    private static function hubSettings(string $json): string
    {
        $settings = json_decode($json, true);

        return is_array($settings) ? (string) json_encode(array_diff_key($settings, ['hub_links_json' => 1, 'hub_sections_json' => 1]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
    }

    /** @return array<int, string> Vorlagen, die eine Hub-Site verwendet: kleinste Nummer der Hub-Sites => Vorlage */
    private function hubTemplates(): array
    {
        [, $table, $condition] = self::TYPES['hub_template'];

        return array_map('strval', $this->db->execute(
            "SELECT MIN(id), template FROM (SELECT id, COALESCE(NULLIF(" . SiteTableSql::setting('hub_template') . ", ''), 'general-it') AS template FROM {$this->prefix}{$table} WHERE {$condition}) hubs GROUP BY template ORDER BY MIN(id)"
        )->fetchAll(\PDO::FETCH_KEY_PAIR) ?: []);
    }

    /** @return LinkSource|null Schnelllinks und Abschnitte einer Hub-Vorlage, wie die Hub-Site sie zeigt */
    private function loadHubTemplate(int $id): ?array
    {
        $key = $this->hubTemplates()[$id] ?? '';
        if ($key === '') {
            return null;
        }
        $registry = new SiteTableTemplateRegistry(new SiteTableRepository($this->db, $this->prefix));
        $profile = $registry->getTemplateProfile($key);
        $parts = [];
        foreach (['de', 'en'] as $locale) {
            if ($locale === 'en' && !isset($profile['links_en']) && !isset($profile['sections_en'])) {
                break;
            }
            // Mit Inhaltsverzeichnis zeigt die Hub-Site keine Schnelllinks.
            $links = empty($profile['navigation']['toc_enabled']) ? $registry->resolveHubLinks([], $profile, $key, $locale) : [];
            $sections = array_filter($registry->resolveHubSections([], $profile, $key, $locale), static fn (array $section): bool => $section['actionLabel'] !== '');
            $parts[] = [
                'locale' => $locale,
                'field' => 'hub_site_templates',
                'value' => (string) json_encode(['links' => $links, 'sections' => array_values($sections)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'mode' => LinkWalker::SETTINGS,
            ];
        }

        return [
            'title' => mb_substr((string) ($profile['label'] ?? $key), 0, 255),
            'status' => 'published',
            'edit_url' => '/admin/hub-sites?action=template-edit&key=' . rawurlencode($key),
            'parts' => $parts,
        ];
    }

    /** @return LinkSource|null null, wenn Besucher ohne Anmeldung das Profil nicht sehen */
    private function loadProfile(int $id): ?array
    {
        $profile = MemberService::getInstance()->getPublicAuthorProfile('user-' . $id);
        if ($profile === null) {
            return null;
        }
        $parts = [];
        if ($profile['bio'] !== '') {
            $parts[] = ['locale' => '', 'field' => 'bio', 'value' => (string) $profile['bio'], 'mode' => LinkWalker::CONTENT];
        }
        foreach ($profile['details'] as $detail) {
            if ($detail['type'] === 'url') {
                $parts[] = ['locale' => '', 'field' => (string) $detail['key'], 'value' => (string) $detail['value'], 'mode' => self::LOOSE];
            }
        }

        return ['title' => mb_substr((string) $profile['display_name'], 0, 255), 'status' => 'published', 'edit_url' => self::editUrl('user_profile', $id), 'parts' => $parts];
    }

    /**
     * @param array<string, mixed> $row
     * @return LinkSource|null null bei anderen Themes und bei älteren Zeilen derselben Einstellung
     */
    private function themeSetting(array $row): ?array
    {
        $theme = ThemeCustomizer::instance()->getTheme();
        [$category, $key, $value] = [(string) $row['setting_category'], (string) $row['setting_key'], trim((string) $row['setting_value'])];
        $current = (int) $this->db->get_var(
            "SELECT id FROM {$this->prefix}theme_customizations WHERE theme_slug = ? AND setting_category = ? AND setting_key = ? AND user_id IS NULL ORDER BY updated_at DESC, id DESC LIMIT 1",
            [$theme, $category, $key]
        );
        if ((string) $row['theme_slug'] !== $theme || $current !== (int) $row['id']) {
            return null;
        }
        $isAsset = preg_match(self::ASSET_SETTING, $key) === 1;
        $mode = match (true) {
            str_contains($value, '<') => LinkWalker::CONTENT,
            preg_match('/^[\[{]/', $value) === 1 => LinkWalker::SETTINGS,
            !$isAsset && preg_match('/(?:^|_)(?:url|link|href)$|^social_/', $key) === 1 && preg_match('#[/.]#', $value) === 1 => self::URL,
            // Fremde Bilder und Schriften sind keine Links, eigene Dateien schon.
            $isAsset && LinkTarget::parse($value)?->kind !== LinkTarget::FILE => '',
            default => self::LOOSE,
        };
        $option = ThemeCustomizer::instance()->getCustomizationOptions()[$category]['settings'][$key]['label'] ?? '';

        return [
            'title' => mb_substr(is_string($option) && $option !== '' ? $option : $category . ' / ' . $key, 0, 255),
            'status' => 'published',
            'edit_url' => self::editUrl('theme_setting', (int) $row['id']),
            'parts' => $value !== '' && $mode !== '' ? [['locale' => '', 'field' => 'setting_value', 'value' => $value, 'mode' => $mode]] : [],
        ];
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
