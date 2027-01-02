<?php
/**
 * Lesezugriff der verwalteten API auf Inhalte (4.4.0, V44-04): nur Öffentliches, in genau benannten Feldern.
 *
 * Zugriffsregeln (4.6.1) wirken wie für Gäste: Ein Client der API ist keine Person mit Leserecht. ApiController ruft alles in
 * `ContentAccess::asGuest()` auf. Gesperrte Inhalte kommen ohne Text, `access` nennt den Zustand.
 *
 * @package CMSv2\Core\Services\PublicApi
 */

declare(strict_types=1);

namespace CMS\Services\PublicApi;

use CMS\Database;
use CMS\Router;
use CMS\Routing\ThemeArchiveRepository;
use CMS\Services\Access\AccessDecision;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Content\CustomFields\CustomFieldReferences;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\CustomFields\CustomFieldTypes;
use CMS\Services\Content\LinkContext;
use CMS\Services\Content\SponsoredContentService;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TermTranslationService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\ContentLocalizationService;
use CMS\Services\PermalinkService;

if (!defined('ABSPATH')) {
    exit;
}

final class ApiContentReader
{
    /** Spalten für Listen: ohne die Inhaltsspalten, die nur der Einzelabruf braucht. */
    private const LIST_COLUMNS = [
        'post' => ['id', 'title', 'title_en', 'slug', 'slug_en', 'excerpt', 'excerpt_en', 'featured_image', 'category_id', 'post_meta_json', 'published_at', 'created_at', 'updated_at', 'status'],
        'page' => ['id', 'title', 'title_en', 'slug', 'slug_en', 'excerpt', 'featured_image', 'published_at', 'created_at', 'updated_at', 'status'],
        'content_entry' => ['id', 'content_type_id', 'title', 'title_en', 'slug', 'slug_en', 'excerpt', 'excerpt_en', 'featured_image', 'published_at', 'created_at', 'updated_at', 'status'],
    ];

    private readonly Database $db;
    private readonly string $prefix;

    public function __construct(private readonly Router $router)
    {
        $this->db = Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    /**
     * @param array{page: int, per_page: int, slug?: ?string, category?: ?int, tag?: ?int, updated_since?: ?int, order?: ?string} $filter
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function page(ApiContentSource $source, string $locale, bool $fallback, array $filter): array
    {
        $where = [$source->visibleSql(), $this->languageSql($source, $locale, $fallback)];
        $params = [];
        if (($filter['slug'] ?? null) !== null) {
            $slugs = ['e.slug = ?', ...($locale === 'en' ? ['e.slug_en = ?'] : [])];
            $params = array_fill(0, count($slugs), $filter['slug']);
            $translated = LocaleRegistry::isTableLocale($locale)
                ? TranslationRepository::getInstance()->findIdBySlug($source->kind, (string) $filter['slug'], $locale, $source->definition->id ?? 0) : null;
            if ($translated !== null) {
                $slugs[] = 'e.id = ?';
                $params[] = $translated;
            }
            $where[] = '(' . implode(' OR ', $slugs) . ')';
        }
        if (($filter['category'] ?? null) !== null) {
            // Wie im Archiv der Website: mit Unterkategorien, über Haupt- und Zusatzkategorie.
            $ids = implode(',', (new ThemeArchiveRepository())->getCategoryArchiveIds((int) $filter['category']) ?: [0]);
            $where[] = "(e.category_id IN ({$ids}) OR EXISTS (SELECT 1 FROM {$this->prefix}post_category_rel cr WHERE cr.post_id = e.id AND cr.category_id IN ({$ids})))";
        }
        if (($filter['tag'] ?? null) !== null) {
            $where[] = "EXISTS (SELECT 1 FROM {$this->prefix}post_tag_rel tr WHERE tr.post_id = e.id AND tr.tag_id = ?)";
            $params[] = $filter['tag'];
        }
        if (($filter['updated_since'] ?? null) !== null) {
            $where[] = self::changedSql($source, $locale, $this->prefix) . ' >= ?';
            $params[] = date('Y-m-d H:i:s', $filter['updated_since']);
        }
        $sql = implode(' AND ', $where);
        $total = (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}{$source->table} e WHERE {$sql}", $params);
        $order = ($filter['order'] ?? 'newest') === 'updated' ? 'changed_at DESC, e.id DESC' : 'COALESCE(e.published_at, e.created_at) DESC, e.id DESC';
        $offset = ($filter['page'] - 1) * $filter['per_page'];
        $rows = $offset < $total ? $this->rows($source, $locale, $sql . " ORDER BY {$order} LIMIT {$filter['per_page']} OFFSET {$offset}", $params) : [];

        return ['data' => $this->items($source, $rows, $locale), 'total' => $total];
    }

    /**
     * @param \Closure(string): bool $allowsType Inhaltstypen, die der Client lesen darf (für Verweise in Feldern)
     * @return array<string, mixed>|null Inhalt mit Text, Feldern und Angaben für Suchmaschinen
     */
    public function single(ApiContentSource $source, int $id, string $locale, bool $fallback, \Closure $allowsType): ?array
    {
        $rows = $this->rows($source, $locale, $source->visibleSql() . ' AND ' . $this->languageSql($source, $locale, $fallback) . ' AND e.id = ? LIMIT 1', [$id], true);
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        $item = $this->items($source, $rows, $locale)[0];
        $delivered = $item['locale'];
        $localized = $this->localize($source, $row, $delivered);
        $meta = $delivered === 'de' ? $row : TranslationRepository::getInstance()->meta($source->kind, $id, $delivered);
        $content = $source->definition === null || $source->definition->hasContent ? trim(ContentAccess::filterBlocks((string) ($localized['content'] ?? ''))) : '';

        return $item + [
            'content' => $content === '' ? '' : $this->render($source, $row, $content, (string) $item['url']),
            'meta_title' => trim((string) ($meta['meta_title'] ?? '')),
            'meta_description' => trim((string) ($meta['meta_description'] ?? '')),
            'fields' => $this->fields($source, $row, $delivered, $allowsType),
        ];
    }

    /**
     * Inhalte mit diesen IDs in der gegebenen Reihenfolge; nicht (mehr) Sichtbares fehlt.
     *
     * @param list<int> $ids
     * @return array<int, array<string, mixed>> ID => Inhalt
     */
    public function byIds(ApiContentSource $source, array $ids, string $locale, bool $fallback): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->rows($source, $locale, $source->visibleSql() . ' AND ' . $this->languageSql($source, $locale, $fallback)
            . ' AND e.id IN (' . implode(',', array_map('intval', $ids)) . ')', []);

        return array_column($this->items($source, $rows, $locale), null, 'id');
    }

    /** @return array{data: list<array{type: string, id: int, url: string, updated_at: string}>, total: int} Adressen für eine Sitemap, ohne „noindex“ */
    public function addresses(ApiContentSource $source, string $locale, int $page, int $perPage): array
    {
        if ($source->definition !== null && !$source->definition->inSitemap) {
            return ['data' => [], 'total' => 0];
        }
        $where = $source->visibleSql() . ' AND ' . $source->availableSql($locale)
            . " AND NOT EXISTS (SELECT 1 FROM {$this->prefix}seo_meta sm WHERE sm.content_type = '{$source->contentType()}' AND sm.content_id = e.id AND sm.robots_index = 0)";
        $indexed = ContentAccess::indexedSql('e', $source->contentType());
        $where .= $indexed === '1 = 1' ? '' : ' AND ' . $indexed;
        $total = (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}{$source->table} e WHERE {$where}");
        $offset = ($page - 1) * $perPage;
        $rows = $offset < $total ? $this->rows($source, $locale, $where . " ORDER BY e.id ASC LIMIT {$perPage} OFFSET {$offset}", []) : [];

        return ['data' => array_map(fn (array $row): array => [
            'type' => $source->key,
            'id' => (int) $row['id'],
            'url' => $this->url($source, $this->localize($source, $row, $locale), $locale),
            'updated_at' => (string) self::iso($row['changed_at']),
        ], $rows), 'total' => $total];
    }

    /** @return list<array<string, mixed>> Kategorien mit veröffentlichten Beiträgen; andere gibt die API nicht preis */
    public function categories(string $locale): array
    {
        $counts = (new ThemeArchiveRepository())->getPublishedCategoryPostCounts($locale, ContentLocalizationService::getInstance()->buildPostAvailabilitySql('p', $locale));
        $items = [];
        foreach ($counts !== [] ? $this->db->get_results("SELECT id, name, slug, slug_en, description, parent_id FROM {$this->prefix}post_categories ORDER BY name, id") ?: [] : [] as $row) {
            if (($counts[(int) $row->id] ?? 0) > 0) {
                $parent = (int) ($row->parent_id ?? 0);
                $items[] = $this->term('category', (array) $row, $locale) + ['parent_id' => ($counts[$parent] ?? 0) > 0 ? $parent : null, 'count' => $counts[(int) $row->id]];
            }
        }

        return $items;
    }

    /** @return array{data: list<array<string, mixed>>, total: int} Schlagwörter mit veröffentlichten Beiträgen */
    public function tags(string $locale, int $page, int $perPage): array
    {
        $source = ApiContentSource::find('posts') ?? throw ApiException::notFound();
        $from = "FROM {$this->prefix}post_tag_rel ptr INNER JOIN {$this->prefix}posts e ON e.id = ptr.post_id INNER JOIN {$this->prefix}post_tags t ON t.id = ptr.tag_id
            WHERE " . $source->visibleSql() . ' AND ' . $source->availableSql($locale);
        $total = (int) $this->db->get_var("SELECT COUNT(DISTINCT t.id) {$from}");
        $rows = $this->db->get_results("SELECT t.id, t.name, t.slug, t.slug_en, COUNT(DISTINCT ptr.post_id) AS post_count {$from}
            GROUP BY t.id, t.name, t.slug, t.slug_en ORDER BY t.name, t.id LIMIT {$perPage} OFFSET " . (($page - 1) * $perPage)) ?: [];

        return ['data' => array_map(fn (object $row): array => $this->term('tag', (array) $row, $locale) + ['count' => (int) $row->post_count], $rows), 'total' => $total];
    }

    /**
     * Fassungen je Sprache, die der Client sehen darf.
     *
     * @param list<string> $locales
     * @return list<string>
     */
    public function availableLocales(ApiContentSource $source, int $id, array $locales): array
    {
        $columns = [];
        foreach ($locales as $index => $locale) {
            $columns[] = '(' . $source->availableSql($locale) . ") AS l{$index}";
        }
        $row = $columns !== [] ? (array) $this->db->get_row('SELECT ' . implode(', ', $columns) . " FROM {$this->prefix}{$source->table} e WHERE e.id = ?", [$id]) : [];

        return array_values(array_filter($locales, static fn (string $locale): bool => (int) ($row['l' . array_search($locale, $locales, true)] ?? 0) === 1));
    }

    private function languageSql(ApiContentSource $source, string $locale, bool $fallback): string
    {
        $available = $source->availableSql($locale);

        return $fallback && $locale !== 'de' ? "({$available} OR " . $source->availableSql('de') . ')' : $available;
    }

    /** Letzte Änderung aus Sicht der Leser: Auch ein erreichter Termin und eine geänderte Übersetzung zählen. */
    private static function changedSql(ApiContentSource $source, string $locale, string $prefix): string
    {
        $changed = 'GREATEST(e.updated_at, COALESCE(e.published_at, e.updated_at))';

        return LocaleRegistry::isTableLocale($locale)
            ? "GREATEST({$changed}, COALESCE((SELECT ct.updated_at FROM {$prefix}" . TranslationRepository::TABLE . ' ct WHERE ct.site_id = ' . TranslationRepository::SITE_ID
                . " AND ct.entity_type = '{$source->kind}' AND ct.entity_id = e.id AND ct.locale = '{$locale}' AND ct.status = '" . TranslationRepository::PUBLISHED . "'), e.updated_at))"
            : $changed;
    }

    /**
     * @param string $tail Bedingung samt Sortierung
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rows(ApiContentSource $source, string $locale, string $tail, array $params, bool $full = false): array
    {
        $columns = $full ? 'e.*' : 'e.' . implode(', e.', self::LIST_COLUMNS[$source->kind]) . ContentAccess::columnsSql('e', $source->contentType());
        $author = $source->kind === 'post' ? ', ' . \cms_post_author_name_sql($locale, 'e', 'u') . ' AS author_name' : '';
        $rows = $this->db->get_results(
            "SELECT {$columns}{$author}, (" . $source->availableSql($locale) . ') AS in_locale, ' . self::changedSql($source, $locale, $this->prefix) . " AS changed_at
             FROM {$this->prefix}{$source->table} e" . ($author !== '' ? " LEFT JOIN {$this->prefix}users u ON u.id = e.author_id" : '') . " WHERE {$tail}",
            $params
        ) ?: [];
        $rows = array_values(array_filter(array_map(static fn (object $row): array => (array) $row, $rows), \cms_post_is_publicly_visible(...)));
        $rows = ContentAccess::redactRows($rows, $source->contentType());
        ContentLocalizationService::getInstance()->primeTranslations($source->kind, array_column($rows, 'id'), $locale);

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function items(ApiContentSource $source, array $rows, string $locale): array
    {
        $terms = $source->kind === 'post' ? $this->termsOf(array_map('intval', array_column($rows, 'id')), $locale) : [];
        $items = [];
        foreach ($rows as $row) {
            $delivered = (int) $row['in_locale'] === 1 ? $locale : 'de';
            $localized = $this->localize($source, $row, $delivered);
            $image = trim((string) ($row['featured_image'] ?? ''));
            $item = [
                'type' => $source->key,
                'id' => (int) $row['id'],
                'locale' => $delivered,
                'title' => trim((string) $localized['title']),
                'slug' => (string) $localized['slug'],
                'url' => $this->url($source, $localized, $delivered),
                'excerpt' => $source->definition === null || $source->definition->hasExcerpt ? trim((string) ($localized['excerpt'] ?? '')) : '',
                'featured_image' => $image !== '' && ($source->definition === null || $source->definition->hasImage) ? self::absolute($image) : null,
                'published_at' => self::iso($row['published_at'] ?? null) ?? self::iso($row['created_at']),
                'updated_at' => self::iso($row['changed_at']),
            ];
            // Nur auf Websites mit Zugriffsregeln, sonst bleibt die Antwort wie vor 4.6.1.
            if (isset($localized[ContentAccess::KEY_STATE])) {
                $item['access'] = $localized[ContentAccess::KEY_STATE] === AccessDecision::FULL ? 'full' : 'teaser';
            }
            if ($source->kind === 'post') {
                $sponsorship = SponsoredContentService::getInstance()->fromRow($row, 'post');
                $item += [
                    'author' => (string) $row['author_name'],
                    'categories' => $terms['category'][(int) $row['id']] ?? [],
                    'tags' => $terms['tag'][(int) $row['id']] ?? [],
                    // Die Kennzeichnung muss auch dort sichtbar sein, wo der Beitrag übernommen wird.
                    'sponsored' => $sponsorship !== null ? SponsoredContentService::getInstance()->label($sponsorship, $delivered) : null,
                ];
            }
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function localize(ApiContentSource $source, array $row, string $locale): array
    {
        $localization = ContentLocalizationService::getInstance();

        $localized = match ($source->kind) {
            'post' => $localization->localizePost($row, $locale),
            'page' => $localization->localizePage($row, $locale),
            default => $localization->localizeEntry($row, $locale),
        };
        // Die Website füllt Lücken einer Fassung mit dem deutschen Text. Die API lässt sie leer: Der Aufrufer bekäme sonst Deutsch
        // unter anderer Sprachangabe, auch wenn er Deutsch gar nicht lesen darf.
        foreach ($locale !== 'de' ? ['title', 'excerpt', 'content'] : [] as $field) {
            if (trim((string) ($localized[$field . '_' . $locale] ?? '')) === '') {
                $localized[$field] = '';
            }
        }

        // Die Sprachfassung bringt ihren Text mit.
        return ContentAccess::redact($localized, $source->contentType());
    }

    /** @param array<string, mixed> $localized */
    private function url(ApiContentSource $source, array $localized, string $locale): string
    {
        return match ($source->kind) {
            'post' => PermalinkService::getInstance()->buildPostUrl($localized, $locale),
            'page' => self::absolute(ContentLocalizationService::getInstance()->buildLocalizedPath('/' . ltrim((string) $localized['slug'], '/'), $locale)),
            default => self::absolute($source->definition?->entryPath($localized, $locale) ?? '/'),
        };
    }

    /** Text wie auf der Seite des Inhalts, ohne Skripte und mit vollständigen Adressen. */
    private function render(ApiContentSource $source, array $row, string $content, string $url): string
    {
        // Regel und Blöcke hat single() schon ausgewertet.
        $options = ['skip_toc' => true, 'access' => 'checked'] + ($source->kind === 'post' ? ['link_context' => LinkContext::fromRow('post', $row)] : []);
        $html = $this->router->withRequestPath(
            (string) (parse_url($url, PHP_URL_PATH) ?? '/'),
            fn (): string => $this->router->prepareRenderableContent($content, $source->contentType(), (int) $row['id'], $options)
        );
        $html = (string) preg_replace('#<script\b[^>]*>.*?</script\s*>#is', '', $html);
        $origin = self::origin();
        $html = (string) preg_replace('#(\s(?:href|src|poster|action|data-src)=")/(?!/)#i', '$1' . $origin . '/', $html);

        return trim((string) preg_replace_callback(
            '#(\ssrcset=")([^"]*)#i',
            static fn (array $match): string => $match[1] . preg_replace('#(^|,\s*)/(?!/)#', '$1' . $origin . '/', $match[2]),
            $html
        ));
    }

    /**
     * Öffentliche eigene Felder. Verweise nennen nur Ziele, die selbst öffentlich sind und deren Typ der Client lesen darf.
     *
     * @param array<string, mixed> $row
     * @param \Closure(string): bool $allowsType
     * @return list<array<string, mixed>>
     */
    private function fields(ApiContentSource $source, array $row, string $locale, \Closure $allowsType): array
    {
        $service = CustomFieldService::getInstance();
        $fields = [];
        foreach ($service->publicValues(isset($row['custom_fields_json']) ? (string) $row['custom_fields_json'] : null, $source->contentType(), $row, $locale) as $key => ['field' => $field, 'value' => $value]) {
            if (CustomFieldTypes::isReference($field->type)) {
                $allowed = array_values(array_filter((array) $value, static fn (mixed $reference): bool => match ($kind = (string) strstr((string) $reference, ':', true)) {
                    'post', 'category', 'tag' => $allowsType('posts'),
                    'page' => $allowsType('pages'),
                    'user', 'table' => true,
                    default => $allowsType($kind),
                }));
                if ($allowed === []) {
                    continue;
                }
                $value = is_array($value) ? $allowed : $allowed[0];
            }
            $links = CustomFieldTypes::isReference($field->type) ? array_values(CustomFieldReferences::getInstance()->links((array) $value, $locale)) : [];
            $fields[] = [
                'key' => (string) $key,
                'label' => $field->name,
                'type' => $field->type,
                'value' => $field->type === CustomFieldTypes::PAGE_LINK ? ($links[0]['url'] ?? '') !== '' ? self::absolute((string) $links[0]['url']) : null : $value,
                'links' => array_map(static fn (array $link): array => ['title' => (string) $link['title'], 'url' => self::absolute((string) $link['url'])], $links),
            ];
        }

        return $fields;
    }

    /**
     * Kategorien und Schlagwörter mehrerer Beiträge in zwei Abfragen.
     *
     * @param list<int> $ids
     * @return array{category?: array<int, list<array<string, mixed>>>, tag?: array<int, list<array<string, mixed>>>}
     */
    private function termsOf(array $ids, string $locale): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', $ids);
        $terms = [];
        foreach ($this->db->get_results(
            "SELECT DISTINCT e.id AS post_id, c.id, c.name, c.slug, c.slug_en, (c.id = e.category_id) AS is_main FROM {$this->prefix}posts e
             LEFT JOIN {$this->prefix}post_category_rel r ON r.post_id = e.id
             INNER JOIN {$this->prefix}post_categories c ON c.id = e.category_id OR c.id = r.category_id
             WHERE e.id IN ({$in}) ORDER BY is_main DESC, c.name, c.id"
        ) ?: [] as $row) {
            $terms['category'][(int) $row->post_id][] = $this->term('category', (array) $row, $locale);
        }
        foreach ($this->db->get_results(
            "SELECT r.post_id, t.id, t.name, t.slug, t.slug_en FROM {$this->prefix}post_tag_rel r INNER JOIN {$this->prefix}post_tags t ON t.id = r.tag_id
             WHERE r.post_id IN ({$in}) ORDER BY t.name, t.id"
        ) ?: [] as $row) {
            $terms['tag'][(int) $row->post_id][] = $this->term('tag', (array) $row, $locale);
        }

        return $terms;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, name: string, slug: string, url: string}
     */
    private function term(string $type, array $row, string $locale): array
    {
        $row = TermTranslationService::getInstance()->localize($type, $row, $locale);

        return ['id' => (int) $row['id'], 'name' => trim((string) $row['name']), 'slug' => (string) $row['slug'], 'url' => \cms_get_archive_url($type, (string) $row['slug'], $locale)]
            + (array_key_exists('description', $row) ? ['description' => trim((string) $row['description'])] : []);
    }

    public static function absolute(string $path): string
    {
        return preg_match('#^https?://#i', $path) === 1 ? $path : rtrim((string) SITE_URL, '/') . '/' . ltrim($path, '/');
    }

    /** Schema und Host: Adressen im Text enthalten den Unterordner der Installation schon. */
    private static function origin(): string
    {
        $parts = parse_url((string) SITE_URL);

        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    private static function iso(mixed $value): ?string
    {
        $time = is_string($value) && $value !== '' ? strtotime($value) : false;

        return $time !== false ? date(DATE_ATOM, $time) : null;
    }
}
