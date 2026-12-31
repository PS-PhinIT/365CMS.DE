<?php
/**
 * Sprachfassungen von Downloads und Wissensdatenbank-Einträgen (4.4.0, V44-02, D44-30).
 *
 * Beide Tabellen haben nur deutsche Spalten. Jede weitere Sprache, auch Englisch, steht deshalb allein in
 * `content_translations`. Diese Klasse übersetzt zwischen den eigenen Spalten der Bereiche und den gemeinsamen Feldern Titel,
 * Slug, Kurztext, Inhalt und SEO-Angaben:
 *
 * - Download: `summary` ist der Kurztext, `description` der Inhalt, `seo_title` und `seo_description` sind SEO-Angaben.
 * - Wissensdatenbank: Die acht Inhaltsbereiche stehen als ein Editor.js-Dokument im Inhalt; `sections` nennt je Bereich die
 *   Zahl seiner Blöcke. So lesen Medien-, Link- und Übersetzungsdienste das Dokument wie jedes andere. `tooltip_text` steht bei
 *   den Angaben in `meta_json`. Keyword, Synonyme und Kategorie gelten für alle Sprachen.
 *
 * Ohne veröffentlichte Fassung zeigen die Bereiche in jeder Sprache den deutschen Text.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\Services\ContentLocalizationService;
use CMS\Services\Downloads\DownloadSecurity;
use CMS\Services\Downloads\DownloadService;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\Knowledgebase\Service\SectionContent;
use CMS\Services\Knowledgebase\Support\ContentSections;

if (!defined('ABSPATH')) {
    exit;
}

final class FeatureTranslation
{
    public const DOWNLOAD = 'download';
    public const KB_ENTRY = 'kb_entry';

    /** Zusätzliches Feld der Wissensdatenbank => Höchstlänge. */
    public const KB_META = ['tooltip_text' => 5000];

    /** SEO-Angaben, die beide Bereiche ausgeben. */
    private const META = ['meta_title', 'meta_description'];

    /** Recht, das der Bereich zum Bearbeiten und Veröffentlichen verlangt. */
    public const CAPABILITIES = [self::DOWNLOAD => 'manage_downloads', self::KB_ENTRY => 'manage_knowledgebase'];

    /** @return array<string, int> Felder in `meta_json` => Höchstlänge */
    public static function metaFields(string $type): array
    {
        $fields = TranslationEditorService::META_FIELDS;

        return !TranslationRepository::isTableOnly($type) ? $fields
            : array_intersect_key($fields, array_flip(self::META)) + ($type === self::KB_ENTRY ? self::KB_META : []);
    }

    /**
     * Deutsche Zeile mit den gemeinsamen Feldern `excerpt`, `content`, `status`, `author_id` und `source_meta`.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function source(string $type, array $row): array
    {
        if ($type === self::DOWNLOAD) {
            return [
                'excerpt' => (string) ($row['summary'] ?? ''),
                'content' => (string) ($row['description'] ?? ''),
                'author_id' => (int) ($row['created_by'] ?? 0),
                'source_meta' => ['meta_title' => (string) ($row['seo_title'] ?? ''), 'meta_description' => (string) ($row['seo_description'] ?? '')],
            ] + $row;
        }
        if ($type === self::KB_ENTRY) {
            return [
                'content' => self::join($row),
                'status' => (int) ($row['is_active'] ?? 0) === 1 ? 'published' : 'draft',
                'source_meta' => ['tooltip_text' => (string) ($row['tooltip_text'] ?? '')],
            ] + $row;
        }

        return $row;
    }

    /** Tabellenspalten, die `source()` braucht. @return list<string> */
    public static function sourceColumns(string $type): array
    {
        return $type === self::DOWNLOAD
            ? ['id', 'title', 'slug', 'summary', 'description', 'status', 'updated_at']
            : ['id', 'title', 'slug', 'excerpt', 'is_active', 'updated_at', ...ContentSections::columns()];
    }

    // ── Inhaltsbereiche der Wissensdatenbank ────────────────────────────────

    /**
     * Acht Bereiche zu einem Dokument verbinden; '' ohne Text.
     *
     * @param array<string, mixed> $row Spalte => Editor.js-JSON oder älteres HTML
     */
    public static function join(array $row): string
    {
        $blocks = [];
        $sections = [];
        foreach (ContentSections::columns() as $column) {
            $value = trim(is_string($row[$column] ?? null) ? $row[$column] : '');
            if ($value === '') {
                continue;
            }
            $document = json_decode($value, true, 64);
            if (!is_array($document) || !is_array($document['blocks'] ?? null)) {
                $document = EditorJsContentNormalizer::normalize($value);
            }
            $own = array_values(is_array($document['blocks'] ?? null) ? $document['blocks'] : []);
            if ($own !== []) {
                $sections[$column] = count($own);
                array_push($blocks, ...$own);
            }
        }

        return $blocks !== [] ? (string) json_encode(['blocks' => $blocks, 'sections' => $sections], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
    }

    /**
     * Gegenstück zu `join()`. Ein Dokument ohne Einteilung gehört ganz in den ersten Bereich.
     *
     * @return array<string, string> Spalte => Editor.js-JSON
     */
    public static function split(string $content): array
    {
        $columns = array_fill_keys(ContentSections::columns(), '');
        $document = trim($content) !== '' ? json_decode($content, true, 64) : null;
        if (!is_array($document) || !is_array($document['blocks'] ?? null)) {
            return [array_key_first($columns) => trim($content)] + $columns;
        }
        $blocks = array_values($document['blocks']);
        $counts = is_array($document['sections'] ?? null) ? $document['sections'] : [];
        $offset = 0;
        foreach (array_keys($columns) as $column) {
            $count = is_int($counts[$column] ?? null) ? max(0, $counts[$column]) : 0;
            if ($count > 0) {
                $columns[$column] = self::document(array_slice($blocks, $offset, $count));
                $offset += $count;
            }
        }
        if ($offset < count($blocks)) {
            // Blöcke ohne Zuordnung (Import, Handarbeit) gehen nicht verloren.
            $last = array_key_last(array_filter($columns, static fn (string $value): bool => $value !== '')) ?? array_key_first($columns);
            $own = json_decode($columns[$last], true);
            $columns[$last] = self::document([...(is_array($own['blocks'] ?? null) ? $own['blocks'] : []), ...array_slice($blocks, $offset)]);
        }

        return $columns;
    }

    /**
     * Dokument der Wissensdatenbank je Bereich bereinigen.
     *
     * @param list<string> $known bisherige Texte einer Arbeitsfassung, siehe `SectionContent::sanitizeForStorage()` (4.5.0)
     */
    public static function clean(string $content, array $known = []): string
    {
        return self::join(array_map(static fn (string $text): string => SectionContent::instance()->sanitizeForStorage($text, $known), self::split($content)));
    }

    /** @param list<mixed> $blocks */
    private static function document(array $blocks): string
    {
        return $blocks !== [] ? (string) json_encode(['blocks' => $blocks], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
    }

    // ── Ausgabe ─────────────────────────────────────────────────────────────

    /** Sprache der Anfrage: `de`, `en` oder eine eingeschaltete weitere Sprache. */
    public static function requestLocale(): string
    {
        return function_exists('cms_plugin_public_content_locale') ? cms_plugin_public_content_locale() : LocaleRegistry::SOURCE;
    }

    /**
     * Veröffentlichte Fassung über die deutschen Spalten legen. `translated_locale` nennt danach die Sprache.
     *
     * Die Adresse steht in `localized_slug`; bei Downloads bleibt `slug` die Kennung der Datei.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function localize(string $type, array $row, string $locale): array
    {
        if ($locale === LocaleRegistry::SOURCE || isset($row['translated_locale']) || !TranslationRepository::storesLocale($type, $locale)) {
            return $row;
        }
        try {
            $translation = TranslationRepository::getInstance()->published($type, (int) ($row['id'] ?? 0), $locale);
        } catch (\Throwable) {
            // Tabelle fehlt (Update noch nicht abgeschlossen): deutsche Fassung.
            return $row;
        }
        if ($translation === null) {
            return $row;
        }
        $slug = (string) ($translation['slug'] ?? '');
        $values = ['title' => (string) $translation['title'], 'localized_slug' => $slug !== '' ? $slug : (string) ($row['slug'] ?? ''), 'translated_locale' => $locale];
        if ($type === self::DOWNLOAD) {
            $values += [
                'summary' => (string) $translation['excerpt'],
                'description' => (string) $translation['content_json'],
                'seo_title' => (string) ($translation['meta']['meta_title'] ?? ''),
                'seo_description' => (string) ($translation['meta']['meta_description'] ?? ''),
            ];
        } else {
            $values += [
                'excerpt' => (string) $translation['excerpt'],
                'tooltip_text' => (string) ($translation['meta']['tooltip_text'] ?? ''),
                'meta_title' => (string) ($translation['meta']['meta_title'] ?? ''),
                'meta_description' => (string) ($translation['meta']['meta_description'] ?? ''),
            ] + (array_key_exists('content', $row) ? self::split((string) $translation['content_json']) : []);
        }

        return $values + $row;
    }

    /**
     * @template TKey of array-key
     * @param array<TKey, array<string, mixed>> $rows
     * @return array<TKey, array<string, mixed>>
     */
    public static function localizeMany(string $type, array $rows, string $locale): array
    {
        if ($rows === [] || $locale === LocaleRegistry::SOURCE || !TranslationRepository::storesLocale($type, $locale)) {
            return $rows;
        }
        try {
            TranslationRepository::getInstance()->prime($type, array_column($rows, 'id'), $locale);
        } catch (\Throwable) {
            return $rows;
        }

        return array_map(static fn (array $row): array => self::localize($type, $row, $locale), $rows);
    }

    /** Pfad der öffentlichen Seite in einer Sprache. */
    public static function path(string $type, string $slug, string $locale): string
    {
        return ContentLocalizationService::getInstance()->buildLocalizedPath(($type === self::DOWNLOAD ? '/downloads/' : '/kb/') . rawurlencode($slug), $locale);
    }

    /**
     * Adresse je Sprache für `hreflang`; leer, solange es nur die deutsche Fassung gibt.
     *
     * @param array<string, mixed> $row deutsche Zeile
     * @return array<string, string>
     */
    public static function alternates(string $type, array $row): array
    {
        $slugs = TranslationRepository::getInstance()->publishedSlugs($type, (int) ($row['id'] ?? 0));
        if ($slugs === []) {
            return [];
        }
        $source = (string) $row['slug'];
        $base = rtrim((string) SITE_URL, '/');
        $alternates = [LocaleRegistry::SOURCE => $base . self::path($type, $source, LocaleRegistry::SOURCE)];
        foreach ($slugs as $locale => $slug) {
            $alternates[$locale] = $base . self::path($type, $slug !== '' ? $slug : $source, $locale);
        }

        return $alternates;
    }

    /**
     * Zu welchem Inhalt gehört diese Adresse?
     *
     * Reihenfolge: Slug der Sprachfassung, deutscher Slug, Slug einer anderen Sprache (Sprachumschalter behalten den Pfad bei).
     * Der Aufrufer leitet weiter, wenn die Adresse nicht die der Sprache ist.
     *
     * @param callable(int): ?array<string, mixed> $byId
     * @param callable(string): ?array<string, mixed> $bySlug
     * @return array<string, mixed>|null deutsche Zeile
     */
    public static function resolve(string $type, string $slug, string $locale, callable $byId, callable $bySlug): ?array
    {
        $repository = TranslationRepository::getInstance();
        try {
            $id = TranslationRepository::storesLocale($type, $locale) ? $repository->findIdBySlug($type, $slug, $locale) : null;
            $row = $id !== null ? $byId($id) : null;
            if ($row === null && ($row = $bySlug($slug)) === null) {
                foreach (TranslationRepository::localesOf($type) as $other) {
                    $id = $other !== $locale ? $repository->findIdBySlug($type, $slug, $other) : null;
                    if ($id !== null && ($row = $byId($id)) !== null) {
                        break;
                    }
                }
            }

            return $row;
        } catch (\Throwable) {
            return $bySlug($slug);
        }
    }

    /** Darf die Sprachfassung diesen Slug tragen? Unter `/downloads` sind einige Pfade vergeben. */
    public static function slugAllowed(string $type, string $slug): bool
    {
        return $type !== self::DOWNLOAD || (DownloadSecurity::isValidSlug($slug) && !in_array($slug, DownloadService::RESERVED_SLUGS, true));
    }

    /**
     * SQL-Bedingung „Titel oder Kurztext der veröffentlichten Fassung enthält …“ mit zwei Platzhaltern für dasselbe Muster.
     *
     * Typ und Sprache stammen aus festen Listen. '' ohne eigene Fassungen dieser Sprache.
     */
    public static function searchSql(string $type, string $alias, string $locale, string $first = '?', string $second = '?'): string
    {
        if (!TranslationRepository::storesLocale($type, $locale)) {
            return '';
        }
        $available = TranslationRepository::availabilitySql($type, $alias, $locale);

        return str_ends_with($available, ')') ? substr($available, 0, -1) . " AND (ctl.title LIKE {$first} OR ctl.excerpt LIKE {$second}))" : '';
    }
}
