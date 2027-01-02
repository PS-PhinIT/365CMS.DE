<?php
/**
 * Beiträge für Kampagnen aus Beiträgen (4.5.1).
 *
 * Es gilt dieselbe Sichtbarkeit wie in Blog, Archiven und Feed (`cms_post_publication_where()` und die Sprachbedingung aus
 * ContentLocalizationService). Abgelaufene Beiträge fehlen auch dann, wenn die Website sie nur kennzeichnet. Zwei Abfragen für Anzahl
 * und Nummern, dann die Zeilen in Blöcken; der Umfang der Tabelle spielt dabei über die Indizes von `posts` kaum eine Rolle.
 * Beiträge mit Zugriffsregel erscheinen mit Titel und eigenem Auszug, nie mit Text, egal wer die Kampagne anlegt (4.6.1).
 *
 * Filter: `cms_newsletter_digest_posts` (Liste der Beiträge, Auswahl).
 *
 * @package CMS\Services\Newsletter
 */

declare(strict_types=1);

namespace CMS\Services\Newsletter;

use CMS\Database;
use CMS\Hooks;
use CMS\Routing\ThemeArchiveRepository;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Content\SponsoredContentService;
use CMS\Services\ContentLocalizationService;
use CMS\Services\PermalinkService;
use CMS\Services\SiteSearchService;

if (!defined('ABSPATH')) {
    exit;
}

final class NewsletterDigestPosts
{
    private const CHUNK = 50;
    private const EXCERPT_LENGTH = 220;

    private Database $db;
    private string $p;
    private ContentLocalizationService $localization;
    private ThemeArchiveRepository $archives;

    public function __construct()
    {
        $this->db = Database::instance();
        $this->p = $this->db->getPrefix();
        $this->localization = ContentLocalizationService::getInstance();
        $this->archives = new ThemeArchiveRepository();
    }

    /**
     * @param array<string, mixed> $config aus NewsletterDigest::normalize()
     * @param array{from: ?string, to: string} $period
     * @param bool $withExcluded abgewählte Beiträge mitliefern (`excluded` = true), für die Vorschau
     * @return array{posts: list<array<string, mixed>>, total: int}
     */
    public function find(array $config, array $period, bool $withExcluded = false): array
    {
        $chosen = $config['template'] === 'selected';
        if ($chosen && $config['ids'] === []) {
            return ['posts' => [], 'total' => 0];
        }
        [$where, $params] = $chosen ? $this->chosenWhere($config) : $this->where($config, $period);
        $total = (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->p}posts p WHERE {$where}", $params);
        $ids = $total > 0 ? $this->pick($where, $params, $config, (int) $config['max']) : [];
        $excluded = $chosen ? [] : array_values(array_intersect($ids, $config['exclude']));
        $posts = $this->load($withExcluded ? $ids : array_values(array_diff($ids, $excluded)), $config);
        foreach ($posts as $index => $post) {
            $posts[$index]['excluded'] = in_array($post['id'], $excluded, true);
        }
        $filtered = Hooks::applyFilters('cms_newsletter_digest_posts', $posts, $config);

        $own = array_column($posts, 'url', 'id');
        $posts = is_array($filtered) ? $this->clean($filtered) : $posts;
        foreach ($posts as $index => $post) {
            // Einträge eines Filters sind keine Beiträge dieser Website, auch wenn sie eine Nummer tragen.
            $posts[$index]['own'] = ($own[(int) $post['id']] ?? null) === $post['url'];
        }

        return [
            'posts' => $posts,
            'total' => max(0, $total - count($excluded)),
        ];
    }

    /**
     * Beiträge zum Ankreuzen, neueste zuerst.
     *
     * @param array<string, mixed> $config
     * @param array{from: ?string, to: string} $period
     * @return list<array<string, mixed>>
     */
    public function candidates(array $config, array $period, string $search, int $limit = 50): array
    {
        [$where, $params] = $this->where($config, $period);
        if ($search !== '') {
            $like = '%' . addcslashes($search, '\\%_') . '%';
            // Andere Sprachen suchen zusätzlich im deutschen Titel, falls die Fassung keinen eigenen hat.
            $columns = $config['lang'] === 'de' ? ['p.title'] : ['p.title', 'p.title_' . $config['lang']];
            $where .= ' AND (' . implode(' OR ', array_map(static fn (string $column): string => $column . ' LIKE ?', $columns)) . ')';
            array_push($params, ...array_fill(0, count($columns), $like));
        }

        return $this->load($this->pick($where, $params, $config, $limit), $config);
    }

    /**
     * Welche dieser Beiträge sieht ein Besucher in der gewählten Sprache nicht (mehr)?
     *
     * @param list<int> $ids
     * @param array<string, mixed> $config
     * @return array<int, string> Nummer => Titel, bei gelöschten Beiträgen „#Nummer“
     */
    public function unavailable(array $ids, array $config): array
    {
        if ($ids === []) {
            return [];
        }
        [$where, $params] = $this->visible($config);
        $marks = self::marks($ids);
        $gone = array_diff($ids, array_map('intval', $this->db->get_col("SELECT p.id FROM {$this->p}posts p WHERE {$where} AND p.id IN ({$marks})", [...$params, ...$ids])));
        $titles = [];
        foreach ($this->db->execute("SELECT id, title FROM {$this->p}posts WHERE id IN ({$marks})", $ids)->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
            $titles[(int) $row['id']] = trim((string) $row['title']);
        }
        $result = [];
        foreach ($gone as $id) {
            $result[$id] = ($titles[$id] ?? '') !== '' ? $titles[$id] : '#' . $id;
        }

        return $result;
    }

    /** Gibt es Aufrufzahlen, nach denen sich sortieren lässt? */
    public function hasViews(): bool
    {
        return $this->db->get_var("SELECT 1 FROM {$this->p}posts WHERE status = 'published' AND views > 0 LIMIT 1") !== null;
    }

    /**
     * Was ein Besucher ohne Anmeldung sehen darf, in der gewählten Sprache.
     *
     * @param array<string, mixed> $config
     * @return array{0: string, 1: list<mixed>}
     */
    private function visible(array $config): array
    {
        $where = \cms_post_publication_where('p') . ' AND p.trashed_at IS NULL AND (p.expires_at IS NULL OR p.expires_at > ?) AND '
            . ($config['other'] ? '(' . implode(' OR ', array_map(fn (string $locale): string => $this->localization->buildPostAvailabilitySql('p', $locale), $this->languageOrder($config))) . ')'
                : $this->localization->buildPostAvailabilitySql('p', (string) $config['lang']));

        return [$where, [date('Y-m-d H:i:s')]];
    }

    /** @return list<string> gewünschte Sprache zuerst */
    private function languageOrder(array $config): array
    {
        return array_values(array_unique([(string) $config['lang'], ...NewsletterDigest::languages()]));
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function chosenWhere(array $config): array
    {
        [$where, $params] = $this->visible($config);

        return [$where . ' AND p.id IN (' . self::marks($config['ids']) . ')', [...$params, ...$config['ids']]];
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function where(array $config, array $period): array
    {
        [$where, $params] = $this->visible($config);
        $published = $this->archives->postSortKey('p');
        $column = $config['template'] === 'updated' ? 'p.content_updated_at' : $published;
        $where .= " AND {$column} <= ?";
        $params[] = $period['to'];
        if ($period['from'] !== null) {
            $where .= " AND {$column} >= ?";
            $params[] = $period['from'];
        }
        if ($config['template'] === 'updated') {
            // Erst in diesem Zeitraum erschienene Beiträge sind neu, nicht aktualisiert.
            $where .= " AND {$published} < " . ($period['from'] !== null ? '?' : 'p.content_updated_at');
            if ($period['from'] !== null) {
                $params[] = $period['from'];
            }
        }
        if ($config['template'] === 'popular') {
            $where .= ' AND p.views > 0';
        }
        $categories = $config['cats'];
        if ($categories !== []) {
            if ($config['sub']) {
                $categories = array_values(array_unique(array_merge($categories, ...array_map($this->archives->getCategoryArchiveIds(...), $categories))));
            }
            $marks = self::marks($categories);
            $where .= " AND (p.category_id IN ({$marks}) OR EXISTS (SELECT 1 FROM {$this->p}post_category_rel cr WHERE cr.post_id = p.id AND cr.category_id IN ({$marks})))";
            array_push($params, ...$categories, ...$categories);
        }
        if ($config['tags'] !== []) {
            $where .= " AND EXISTS (SELECT 1 FROM {$this->p}post_tag_rel tr WHERE tr.post_id = p.id AND tr.tag_id IN (" . self::marks($config['tags']) . '))';
            array_push($params, ...$config['tags']);
        }

        return [$where, $params];
    }

    /**
     * @param list<mixed> $params
     * @return list<int>
     */
    private function pick(string $where, array $params, array $config, int $limit): array
    {
        $date = $config['template'] === 'updated' ? 'p.content_updated_at' : $this->archives->postSortKey('p');
        $order = match ($config['sort']) {
            'oldest' => "{$date} ASC, p.id ASC",
            'title' => 'p.title ASC, p.id ASC',
            'views' => "p.views DESC, {$date} DESC, p.id DESC",
            default => "{$date} DESC, p.id DESC",
        };

        return array_map('intval', $this->db->get_col("SELECT p.id FROM {$this->p}posts p WHERE {$where} ORDER BY {$order} LIMIT " . max(1, $limit), $params));
    }

    /**
     * Zeilen in der Reihenfolge von `$ids`, in der gewählten Sprache. Fehlt diese Fassung, gilt die vorhandene, samt ihrer Adresse.
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private function load(array $ids, array $config): array
    {
        $locales = $config['other'] ? $this->languageOrder($config) : [(string) $config['lang']];
        $flags = implode(', ', array_map(fn (string $locale): string => $this->localization->buildPostAvailabilitySql('p', $locale) . ' AS in_' . $locale, $locales));
        $posts = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = $this->db->execute(
                "SELECT p.*, c.name AS category_name, c.sort_order AS category_order, {$flags} FROM {$this->p}posts p LEFT JOIN {$this->p}post_categories c ON c.id = p.category_id WHERE p.id IN (" . self::marks($chunk) . ')',
                $chunk
            )->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            // Der Text einer Kampagne geht an alle Empfänger und gilt deshalb wie für Gäste.
            ContentAccess::asGuest(function () use ($rows, $locales, $config, &$posts): void {
                foreach (ContentAccess::redactRows($rows, 'post') as $row) {
                    $locale = array_values(array_filter($locales, static fn (string $candidate): bool => (int) $row['in_' . $candidate] === 1))[0] ?? $locales[0];
                    $posts[(int) $row['id']] = $this->item($row, $locale, $config);
                }
            });
        }
        $posts = array_values(array_filter(array_map(static fn (int $id): ?array => $posts[$id] ?? null, $ids)));

        return $this->withAltTexts($posts);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function item(array $row, string $locale, array $config): array
    {
        // Die Sprachfassung bringt ihren Text mit.
        $post = ContentAccess::redact($this->localization->localizePost($row, $locale), 'post');
        $excerpt = $config['mode'] === 'excerpt' ? $this->excerpt($row, $post, $locale) : '';
        $title = trim((string) $post['title']);
        $sponsorship = SponsoredContentService::getInstance()->fromRow($row, 'post');
        if ($sponsorship !== null) {
            $title = SponsoredContentService::getInstance()->label($sponsorship, $locale) . ': ' . $title;
        }

        return [
            'id' => (int) $row['id'],
            'title' => $title !== '' ? $title : '#' . (int) $row['id'],
            'url' => PermalinkService::getInstance()->buildPostUrl($post, $locale),
            'excerpt' => $excerpt,
            'image' => trim((string) ($row['featured_image'] ?? '')),
            'image_alt' => '',
            'date' => (string) ($config['template'] === 'updated' ? $row['content_updated_at'] : ($row['published_at'] ?? $row['created_at'])),
            'category_id' => (int) ($row['category_id'] ?? 0),
            'category' => trim((string) ($post['category_name'] ?? '')),
            'category_order' => (int) ($row['category_order'] ?? 0),
            'views' => (int) ($row['views'] ?? 0),
            'locale' => $locale,
        ];
    }

    /** Auszug der Sprachfassung, sonst der Anfang ihres Inhalts; nie ein deutscher Auszug unter einem englischen Titel. */
    private function excerpt(array $row, array $post, string $locale): string
    {
        $suffix = $locale === 'de' ? '' : '_' . $locale;
        $own = [$row['excerpt' . $suffix] ?? '', $row['content' . $suffix] ?? ''];
        if (trim(implode('', $own)) === '') {
            $own = [$post['excerpt'] ?? '', $post['content'] ?? ''];
        }
        foreach ($own as $source) {
            $text = trim((string) preg_replace('/\s+/u', ' ', SiteSearchService::plainText(ContentAccess::filterBlocks((string) $source), $locale)));
            if ($text !== '') {
                return NewsletterDigest::shorten($text, self::EXCERPT_LENGTH);
            }
        }

        return '';
    }

    /**
     * Alternativtexte der Beitragsbilder aus der Mediathek, in einer Abfrage.
     *
     * @param list<array<string, mixed>> $posts
     * @return list<array<string, mixed>>
     */
    private function withAltTexts(array $posts): array
    {
        $paths = [];
        foreach ($posts as $index => $post) {
            $path = NewsletterDigestRenderer::uploadPath((string) $post['image']);
            if ($path !== '') {
                $paths[$index] = $path;
            }
        }
        if ($paths === []) {
            return $posts;
        }
        $unique = array_values(array_unique($paths));
        $alt = [];
        foreach ($this->db->execute("SELECT filepath, alt_text FROM {$this->p}media WHERE filepath IN (" . self::marks($unique) . ") AND alt_text <> ''", $unique)->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
            $alt[(string) $row['filepath']] = trim((string) $row['alt_text']);
        }
        foreach ($paths as $index => $path) {
            $posts[$index]['image_alt'] = $alt[$path] ?? '';
        }

        return $posts;
    }

    /**
     * Ergebnis des Filters: nur Einträge mit Titel und Webadresse, fehlende Angaben leer.
     *
     * @param array<mixed> $posts
     * @return list<array<string, mixed>>
     */
    private function clean(array $posts): array
    {
        $empty = ['id' => 0, 'title' => '', 'url' => '', 'excerpt' => '', 'image' => '', 'image_alt' => '', 'date' => '', 'category_id' => 0, 'category' => '', 'category_order' => 0, 'views' => 0, 'locale' => 'de', 'excluded' => false];
        $clean = [];
        foreach ($posts as $post) {
            $post = is_array($post) ? array_filter($post, static fn (mixed $value): bool => is_scalar($value)) + $empty : $empty;
            if (trim((string) $post['title']) !== '' && preg_match('#^https?://#i', (string) $post['url']) === 1) {
                $clean[] = $post;
            }
        }

        return array_slice($clean, 0, NewsletterDigest::MAX_POSTS);
    }

    /** @param array<mixed> $values */
    private static function marks(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
