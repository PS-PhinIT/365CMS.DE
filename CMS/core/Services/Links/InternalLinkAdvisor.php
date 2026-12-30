<?php
/**
 * Vorschläge für interne Links und Inhalte ohne eingehenden Link (4.4.2, V50-39).
 *
 * Eigene Tabellen gibt es nicht: Vorschläge entstehen aus Titeln und Fokus-Keyphrasen der veröffentlichten Inhalte,
 * eingehende Links stehen im Bestand des Broken Link Checkers (`link_targets`, `link_usages`).
 *
 * @package CMSv2\Core\Services\Links
 */

declare(strict_types=1);

namespace CMS\Services\Links;

use CMS\Database;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentLocalizationService;
use CMS\Services\Legal\LegalPageLinks;
use CMS\Services\OptionStore;
use CMS\Services\PermalinkService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type LinkableContent array{type: string, id: int, title: string, phrase: string, path: string, aliases: list<string>, edit_url: string}
 */
final class InternalLinkAdvisor
{
    public const array TYPES = ['post', 'page', 'content_entry'];
    private const int MAX_SUGGESTIONS = 10;
    private const int MAX_PLACES = 20;
    private const int BATCH = 50;

    private readonly Database $db;
    private readonly string $prefix;
    /** @var array<string, array<string, LinkableContent>> */
    private array $contents = [];
    /** @var array<string, string>|null alter Pfad => Ziel */
    private ?array $redirects = null;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    /** @return list<string> Sprachen, für die es Inhalte geben kann */
    public static function locales(): array
    {
        return ['de', 'en', ...LocaleRegistry::additional()];
    }

    /**
     * Passende Ziele für einen Text, auch einen noch nicht gespeicherten.
     *
     * @param list<string> $segments Absätze ohne schon verlinkte Stellen, siehe LinkSuggestionMatcher::segments()
     * @param list<string> $links Adressen, auf die der Text schon verweist
     * @return list<array{title: string, type: string, path: string, anchor: string, context: string, score: int}>
     */
    public function suggest(string $type, int $id, string $locale, array $segments, array $links = []): array
    {
        $contents = $this->contents($locale);
        $linked = $this->resolve($links, $contents);
        $matches = $this->matcher($locale)->match($segments, array_keys(array_diff_key($contents, $linked, [$type . ':' . $id => true])));

        return array_map(static fn (array $match): array => [
            'title' => $contents[$match['id']]['title'],
            'type' => LinkSources::label($contents[$match['id']]['type']),
            'path' => $contents[$match['id']]['path'],
            'anchor' => $match['anchor'],
            'context' => $match['context'],
            'score' => $match['score'],
        ], array_slice($matches, 0, self::MAX_SUGGESTIONS));
    }

    /**
     * Veröffentlichte Inhalte, auf die kein anderer Inhalt und kein Menü verweist. Rechtliche Seiten stehen im Fuß jeder Seite und fehlen hier.
     *
     * @return list<LinkableContent>
     */
    public function orphans(string $locale): array
    {
        $contents = $this->contents($locale);
        $linked = [];
        // Weiterleitungen sind selbst kein Link; Entwürfe sieht niemand.
        $rows = $this->db->execute(
            "SELECT DISTINCT t.url, u.source_type, u.source_id FROM {$this->prefix}link_targets t
             INNER JOIN {$this->prefix}link_usages u ON u.target_id = t.id
             WHERE t.kind = ? AND u.source_type <> 'redirect' AND u.source_status NOT IN ('draft', 'pending', 'private', 'trash', 'archived')",
            [LinkTarget::INTERNAL]
        );
        $paths = $this->paths($contents);
        while (is_array($row = $rows->fetch(\PDO::FETCH_ASSOC))) {
            $key = $this->keyOf((string) $row['url'], $paths);
            if ($key !== null && $key !== $row['source_type'] . ':' . $row['source_id']) {
                $linked[$key] = true;
            }
        }
        foreach (array_keys(LegalPageLinks::PAGE_OPTIONS) as $option) {
            $linked['page:' . (int) OptionStore::getInstance()->get($option, '0')] = true;
        }

        return array_values(array_diff_key($contents, $linked));
    }

    /**
     * Stellen in anderen Inhalten, die auf diesen Inhalt verweisen könnten.
     *
     * @return array{content: LinkableContent, places: list<array{title: string, type: string, edit_url: string, anchor: string, context: string, score: int}>, complete: bool}|null
     */
    public function places(string $type, int $id, string $locale, float $seconds = 5.0): ?array
    {
        $key = $type . ':' . $id;
        $contents = $this->contents($locale);
        if (!isset($contents[$key])) {
            return null;
        }
        $deadline = microtime(true) + $seconds;
        $matcher = $this->matcher($locale);
        $paths = $this->paths([$key => $contents[$key]]);
        $places = [];
        $complete = true;
        foreach (self::TYPES as $sourceType) {
            $ids = array_values(array_map(static fn (array $content): int => $content['id'], array_filter($contents, static fn (array $content): bool => $content['type'] === $sourceType && ($sourceType !== $type || $content['id'] !== $id))));
            foreach (array_chunk($ids, self::BATCH) as $chunk) {
                if (microtime(true) >= $deadline) {
                    $complete = false;
                    break 2;
                }
                foreach ($this->bodies($sourceType, $chunk, $locale) as $sourceId => $body) {
                    $hit = $this->linksTo($body, $paths) ? [] : $matcher->match(LinkSuggestionMatcher::segments($body), [$key]);
                    if ($hit !== []) {
                        $source = $contents[$sourceType . ':' . $sourceId];
                        $places[] = ['title' => $source['title'], 'type' => LinkSources::label($sourceType), 'edit_url' => $source['edit_url'], 'anchor' => $hit[0]['anchor'], 'context' => $hit[0]['context'], 'score' => $hit[0]['score']];
                    }
                }
            }
        }
        usort($places, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return ['content' => $contents[$key], 'places' => array_slice($places, 0, self::MAX_PLACES), 'complete' => $complete];
    }

    /**
     * Alle öffentlich sichtbaren Inhalte einer Sprache außer denen mit „noindex“: Auf Danke- und Testseiten soll nichts verweisen.
     *
     * @return array<string, LinkableContent> `art:id` => Inhalt
     */
    public function contents(string $locale): array
    {
        if (isset($this->contents[$locale])) {
            return $this->contents[$locale];
        }
        $contents = [];
        $types = [];
        foreach (ContentTypeRepository::getInstance()->active() as $type) {
            $types[$type->id] = $type;
        }
        // Auch `seo_meta` entsteht erst mit der ersten Nutzung.
        $hasMeta = $this->db->tableExists($this->prefix . 'seo_meta');
        foreach (self::TYPES as $type) {
            [$from, $title, $slug, $where, $params] = $this->source($type, $locale);
            $extra = match ($type) {
                'post' => ', p.created_at',
                'content_entry' => ', p.content_type_id',
                default => '',
            };
            $rows = $this->db->execute(
                "SELECT p.id, p.slug, p.published_at{$extra}, {$title} AS own_title, {$slug} AS own_slug, " . ($hasMeta ? 'm.focus_keyphrase' : "''") . " AS focus_keyphrase FROM {$from}"
                . ($hasMeta ? " LEFT JOIN {$this->prefix}seo_meta m ON m.content_type = ? AND m.content_id = p.id" : '')
                . " WHERE {$where}" . ($hasMeta ? ' AND COALESCE(m.robots_index, 1) = 1' : '') . ' ORDER BY p.id',
                $hasMeta ? [...$params, $type] : $params
            );
            while (is_array($row = $rows->fetch(\PDO::FETCH_ASSOC))) {
                $own = trim((string) $row['own_slug']);
                $slugs = array_values(array_unique(array_filter([$own, trim((string) $row['slug'])], static fn (string $value): bool => $value !== '')));
                $titleText = trim((string) $row['own_title']);
                $entryType = $type === 'content_entry' ? ($types[(int) $row['content_type_id']] ?? null) : null;
                if ($slugs === [] || $titleText === '' || ($type === 'content_entry' && $entryType === null)) {
                    continue;
                }
                $paths = array_map(fn (string $value): string => $this->path($type, $row, $value, $locale, $entryType?->routePrefix ?? ''), $slugs);
                if ($type === 'post') {
                    // `/blog/<slug>` gilt bei jeder Permalink-Struktur.
                    $paths = [...$paths, ...array_map(static fn (string $value): string => ContentLocalizationService::getInstance()->buildLocalizedPath('/blog/' . $value, $locale), $slugs)];
                }
                $contents[$type . ':' . $row['id']] = [
                    'type' => $type,
                    'id' => (int) $row['id'],
                    'title' => $titleText,
                    // Die Fokus-Keyphrase gehört zur deutschen Fassung.
                    'phrase' => $locale === 'de' ? trim((string) $row['focus_keyphrase']) : '',
                    'path' => $paths[0],
                    'aliases' => array_values(array_unique(array_slice($paths, 1))),
                    'edit_url' => LinkSources::editUrl($type, (int) $row['id']),
                ];
            }
        }

        return $this->contents[$locale] = $contents;
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    private function matcher(string $locale): LinkSuggestionMatcher
    {
        return new LinkSuggestionMatcher($locale, array_map(static fn (array $content): array => ['title' => $content['title'], 'phrase' => $content['phrase']], $this->contents($locale)));
    }

    /** @return array{0: string, 1: string, 2: string, 3: string, 4: list<string>} FROM, Titel, Slug, Bedingung, Parameter der Verknüpfung */
    private function source(string $type, string $locale): array
    {
        $from = $this->prefix . LinkSources::TYPES[$type][1] . ' p';
        $where = \cms_post_publication_where('p');
        if (LocaleRegistry::isTableLocale($locale)) {
            return [
                $from . " INNER JOIN {$this->prefix}content_translations t ON t.site_id = ? AND t.entity_type = ? AND t.entity_id = p.id AND t.locale = ?",
                't.title', 't.slug', $where . " AND t.status = 'published'", [TranslationRepository::SITE_ID, $type, $locale],
            ];
        }
        $suffix = $locale === 'en' ? '_en' : '';
        if ($type === 'post') {
            $where .= ' AND ' . ContentLocalizationService::getInstance()->buildPostAvailabilitySql('p', $locale);
        }

        return [$from, 'p.title' . $suffix, 'p.slug' . $suffix, $where . " AND COALESCE(p.title{$suffix}, '') <> ''", []];
    }

    /** @param array<string, mixed> $row */
    private function path(string $type, array $row, string $slug, string $locale, string $routePrefix): string
    {
        return match ($type) {
            'post' => PermalinkService::getInstance()->buildPostPathFromValues($slug, $row['published_at'], $row['created_at'], $locale),
            'page' => ContentLocalizationService::getInstance()->buildLocalizedPath('/' . ltrim($slug, '/'), $locale),
            default => ContentLocalizationService::getInstance()->buildLocalizedPath('/' . $routePrefix . '/' . $slug, $locale),
        };
    }

    /**
     * @param list<int> $ids
     * @return array<int, string> ID => gespeicherter Inhalt
     */
    private function bodies(string $type, array $ids, string $locale): array
    {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        [$sql, $params] = LocaleRegistry::isTableLocale($locale)
            ? ["SELECT entity_id, content_json FROM {$this->prefix}content_translations WHERE site_id = ? AND entity_type = ? AND locale = ? AND entity_id IN ({$marks})", [TranslationRepository::SITE_ID, $type, $locale, ...$ids]]
            : ['SELECT id, content' . ($locale === 'en' ? '_en' : '') . " FROM {$this->prefix}" . LinkSources::TYPES[$type][1] . " WHERE id IN ({$marks})", $ids];

        return array_map('strval', $this->db->execute($sql, $params)->fetchAll(\PDO::FETCH_KEY_PAIR) ?: []);
    }

    /** @param array<string, string> $paths */
    private function linksTo(string $body, array $paths): bool
    {
        $found = false;
        LinkWalker::walk($body, function (string $url) use (&$found, $paths): ?string {
            $found = $found || $this->keyOf(LinkCheckService::target($url)?->url ?? '', $paths) !== null;

            return null;
        });

        return $found;
    }

    /**
     * @param list<string> $links
     * @param array<string, LinkableContent> $contents
     * @return array<string, true>
     */
    private function resolve(array $links, array $contents): array
    {
        $paths = $this->paths($contents);
        $keys = [];
        foreach ($links as $link) {
            $key = $this->keyOf(LinkCheckService::target($link)?->url ?? '', $paths);
            if ($key !== null) {
                $keys[$key] = true;
            }
        }

        return $keys;
    }

    /** @param array<string, LinkableContent> $contents @return array<string, string> Pfad => `art:id` */
    private function paths(array $contents): array
    {
        $paths = [];
        foreach (['aliases', 'path'] as $field) {
            foreach ($contents as $key => $content) {
                foreach ((array) $content[$field] as $path) {
                    $paths[self::normalize($path)] = $key;
                }
            }
        }

        return $paths;
    }

    /** @param array<string, string> $paths */
    private function keyOf(string $url, array $paths): ?string
    {
        if ($url === '' || $url[0] !== '/') {
            return null;
        }
        $path = self::normalize($url);

        return $paths[$path] ?? $paths[$this->redirects()[$path] ?? ''] ?? null;
    }

    /** @return array<string, string> */
    private function redirects(): array
    {
        if ($this->redirects === null) {
            $this->redirects = [];
            // Die Tabelle entsteht erst mit der ersten Nutzung der Weiterleitungen.
            $rules = $this->db->tableExists($this->prefix . 'redirect_rules')
                ? $this->db->execute("SELECT source_path, target_url FROM {$this->prefix}redirect_rules WHERE is_active = 1")->fetchAll(\PDO::FETCH_NUM) : [];
            foreach ($rules as [$source, $target]) {
                $parsed = LinkCheckService::target((string) $target);
                if ($parsed?->kind === LinkTarget::INTERNAL) {
                    $this->redirects[self::normalize((string) $source)] = self::normalize($parsed->url);
                }
            }
        }

        return $this->redirects;
    }

    private static function normalize(string $path): string
    {
        return mb_strtolower('/' . trim(LinkTarget::decode($path), '/'));
    }
}
