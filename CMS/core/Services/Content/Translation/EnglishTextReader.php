<?php
/**
 * Englische Texte für Plugins und Themes lesen (4.5.0, V45-EN).
 *
 * Englisch steht bis 5.0.0 in Spalten wie `title_en`. Wer diese Klasse nutzt, braucht die Spalten nicht zu kennen und muss
 * bei ihrem Wegfall nichts ändern. Listen für die Website holen mit `columns()` die Texte in der eigenen Abfrage und blenden
 * sie mit `ContentLocalizationService::localizePost()` bzw. `localizePage()` ein; ob ein Inhalt auf Englisch erscheint, sagen
 * `buildPostAvailabilitySql()` und `buildPageAvailabilitySql()`. Geschrieben wird mit {@see EnglishTextWriter}.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\Database;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Access\ContentColumnWatch;
use CMS\Services\ContentLocalizationService;
use CMS\Services\Schema\LocaleColumnWatch;

if (!defined('ABSPATH')) {
    exit;
}

final class EnglishTextReader
{
    /** Texte mit englischer Fassung je Typ. Seiten führen keinen englischen Kurztext, Kategorien und Schlagwörter nur die Adresse. */
    public const FIELDS = [
        'post' => ['title', 'slug', 'content', 'excerpt'],
        'page' => ['title', 'slug', 'content'],
        'content_entry' => ['title', 'slug', 'content', 'excerpt'],
        'category' => ['slug'],
        'tag' => ['slug'],
    ];

    /**
     * SQL-Spaltenliste mit deutscher und englischer Fassung, z. B. für eine Beitragsliste:
     * `'SELECT p.id, ' . EnglishTextReader::columns('post', 'p', ['title', 'slug']) . ' FROM …'`.
     *
     * Die Zeilen versteht `ContentLocalizationService` (bei Kategorien und Schlagwörtern `TermTranslationService::localize()`).
     *
     * @param string $alias Alias der Inhaltstabelle, '' ohne
     * @param list<string> $fields
     */
    public static function columns(string $type, string $alias, array $fields = ['title', 'slug']): string
    {
        $prefix = $alias !== '' ? self::identifier($alias) . '.' : '';
        $columns = [];
        foreach ($fields as $field) {
            $columns[] = $prefix . self::identifier($field);
            if (in_array($field, self::fields($type), true)) {
                $columns[] = $prefix . $field . '_en';
            }
        }

        return LocaleColumnWatch::mark(implode(', ', $columns));
    }

    /**
     * SQL-Bedingung „Seite hat in dieser Sprache Titel oder Inhalt“ (Sitemaps). Anders als bei `buildPageAvailabilitySql()`
     * genügt eine englische Adresse allein nicht.
     */
    public static function pageTextSql(string $alias, string $locale): string
    {
        if ($locale !== 'en') {
            return ContentLocalizationService::getInstance()->buildPageAvailabilitySql($alias, $locale);
        }
        $alias = self::identifier($alias);

        return LocaleColumnWatch::mark("(CHAR_LENGTH(TRIM(COALESCE({$alias}.title_en, ''))) > 0 OR CHAR_LENGTH(TRIM(COALESCE({$alias}.content_en, ''))) > 0)");
    }

    /**
     * Englische Texte eines Inhalts, sonst null. `$with` nennt weitere Spalten der Zeile, etwa `status`. Mit Zugriffsregeln (4.6.1) fehlt
     * gesperrter Text wie nach ContentAccess::redact().
     *
     * @param list<string> $fields
     * @param list<string> $with
     * @return array{id: int, english: array<string, string>}|null zusätzlich die Spalten aus `$with`
     */
    public static function find(string $type, int $id, array $fields = ['title', 'slug', 'content', 'excerpt'], array $with = []): ?array
    {
        return $id > 0 ? self::readable($type, ContentColumnWatch::within(static fn (): array => self::rows($type, 'id = ?', [$id], $fields, $with, 1)))[0] ?? null : null;
    }

    /**
     * Wie find() mit dem ganzen gespeicherten Text, nur für den Kern.
     *
     * @param list<string> $fields
     * @return array{id: int, english: array<string, string>}|null
     */
    public static function stored(string $type, int $id, array $fields): ?array
    {
        return $id > 0 ? self::rows($type, 'id = ?', [$id], $fields, [], 1)[0] ?? null : null;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function readable(string $type, array $rows): array
    {
        if (in_array($type, ['category', 'tag'], true)) {
            return $rows;
        }

        return array_map(static function (array $row) use ($type): array {
            $english = [];
            foreach ($row['english'] as $field => $text) {
                $english[$field . '_en'] = $text;
            }
            $shown = ContentAccess::delivered($english + array_diff_key($row, ['english' => true]), $type);
            foreach ($row['english'] as $field => $text) {
                $row['english'][$field] = (string) $shown[$field . '_en'];
            }

            return array_replace($row, array_intersect_key($shown, $row));
        }, $rows);
    }

    /**
     * Inhalte, deren deutscher oder englischer Text genau `$value` lautet, etwa um eine Adresse oder einen Titel wiederzufinden.
     *
     * @param 'title'|'slug' $field
     * @param list<string> $with weitere Spalten der Zeile
     * @return list<array{id: int, english: array<string, string>}> nach ID geordnet, wenn `$limit` größer als 1 ist
     */
    public static function match(string $type, string $field, string $value, array $with = [], int $limit = 1): array
    {
        if (!in_array($field, ['title', 'slug'], true) || !in_array($field, self::fields($type), true)) {
            throw new \InvalidArgumentException('Feld ohne Suche: ' . $field);
        }

        return $value !== '' ? self::readable($type, ContentColumnWatch::within(static fn (): array => self::rows($type, "{$field} = ? OR {$field}_en = ?", [$value, $value], [$field], $with, $limit))) : [];
    }

    /**
     * Welche dieser Adressen gehören zu veröffentlichten Seiten? Englische Anfragen finden eine Seite auch über ihre deutsche
     * Adresse, wie `PageManager::getPageBySlug()`. Eine Abfrage ohne Seiteninhalt.
     *
     * @param list<string> $slugs
     * @return array{de: array<string, true>, en: array<string, true>}
     */
    public static function publishedPageSlugs(array $slugs): array
    {
        $found = ['de' => [], 'en' => []];
        $slugs = array_values(array_filter($slugs, static fn (string $slug): bool => $slug !== ''));
        if ($slugs === []) {
            return $found;
        }
        $db = Database::instance();
        $marks = implode(', ', array_fill(0, count($slugs), '?'));
        $rows = $db->get_results(
            "SELECT slug, slug_en FROM {$db->getPrefix()}pages WHERE " . \cms_post_publication_where() . " AND (slug IN ({$marks}) OR slug_en IN ({$marks}))",
            [...$slugs, ...$slugs]
        );
        foreach ($rows as $row) {
            if (in_array((string) $row->slug, $slugs, true)) {
                $found['de'][(string) $row->slug] = true;
                $found['en'][(string) $row->slug] = true;
            }
            if (in_array((string) $row->slug_en, $slugs, true)) {
                $found['en'][(string) $row->slug_en] = true;
            }
        }

        return $found;
    }

    /**
     * @param list<mixed> $params
     * @param list<string> $fields
     * @param list<string> $with
     * @return list<array<string, mixed>>
     */
    private static function rows(string $type, string $where, array $params, array $fields, array $with, int $limit): array
    {
        $table = TranslationRepository::TYPES[$type]['table'] ?? TermTranslationService::TYPES[$type] ?? '';
        $fields = array_values(array_intersect(self::fields($type), $fields));
        $columns = ['id', ...array_map(self::identifier(...), $with), ...array_map(static fn (string $field): string => $field . '_en', $fields)];
        $db = Database::instance();
        $rows = $db->get_results(
            'SELECT ' . implode(', ', array_unique($columns)) . " FROM {$db->getPrefix()}{$table} WHERE {$where}" . ($limit > 1 ? ' ORDER BY id' : '') . ' LIMIT ' . max(1, $limit),
            $params
        );

        return array_map(static function (object $row) use ($fields): array {
            $row = (array) $row;
            $english = [];
            foreach ($fields as $field) {
                $english[$field] = (string) ($row[$field . '_en'] ?? '');
                unset($row[$field . '_en']);
            }

            return ['id' => (int) $row['id'], 'english' => $english] + $row;
        }, $rows);
    }

    /** @return list<string> */
    private static function fields(string $type): array
    {
        return self::FIELDS[$type] ?? throw new \InvalidArgumentException('Typ ohne englische Spalten: ' . $type);
    }

    private static function identifier(string $name): string
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1 ? $name : throw new \InvalidArgumentException('Ungültiger Bezeichner: ' . substr($name, 0, 50));
    }
}
