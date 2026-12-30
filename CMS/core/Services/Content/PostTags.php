<?php
/**
 * Schlagwörter von Beiträgen nach dem Namen zuordnen (4.4.6).
 *
 * Der Slug allein reicht nicht: „C“, „C#“ und „C++“ ergeben alle „c“, „.NET“ und „NET“ beide „net“. Reihenfolge der Suche: gleicher
 * Name ohne Groß- und Kleinschreibung, sonst gleicher Slug („Azure AD“ und „Azure-AD“ bleiben ein Schlagwort), außer die Namen
 * unterscheiden sich in +, # (außer am Anfang) oder einem führenden Punkt. Vorhandene Schlagwörter werden nie umbenannt.
 *
 * @package CMSv2\Core\Services\Content
 */

declare(strict_types=1);

namespace CMS\Services\Content;

use CMS\Database;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Slug;

if (!defined('ABSPATH')) {
    exit;
}

final class PostTags
{
    /** Spaltenbreite von post_tags.name und post_tags.slug */
    public const MAX_LENGTH = 100;

    /**
     * Eingabe zerlegen; je Schlagwort gilt die erste Schreibweise.
     *
     * @param string|array<array-key, mixed> $raw durch Komma oder Zeilenumbruch getrennt
     * @return list<array{name: string, slug: string}>
     */
    public static function parse(string|array $raw): array
    {
        $tags = [];
        foreach (is_array($raw) ? $raw : (preg_split('/[,\n]+/', $raw) ?: []) as $value) {
            $name = is_scalar($value) ? trim((string) $value) : '';
            // Gekürzter Slug vor der Duplikatprüfung
            $slug = Slug::fromText($name, self::MAX_LENGTH);
            if ($slug !== '') {
                $tags[self::identity($name, $slug)] ??= ['name' => self::cut($name), 'slug' => $slug];
            }
        }

        return array_values($tags);
    }

    /**
     * Vorhandene Schlagwörter zu Namen.
     *
     * @param list<string> $names
     * @return array<string, array<string, mixed>> Name => Zeile (id, name, slug, slug_en); unbekannte fehlen
     */
    public static function find(Database $db, array $names): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique(array_map('strval', $names))), 250) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $byName = $byIdentity = [];
            foreach ($db->get_results(
                "SELECT id, name, slug, slug_en FROM {$db->getPrefix()}post_tags WHERE name IN ({$marks}) OR slug IN ({$marks}) ORDER BY id",
                [...array_map(self::cut(...), $chunk), ...array_map(static fn (string $name): string => Slug::fromText($name, self::MAX_LENGTH), $chunk)]
            ) ?: [] as $row) {
                $row = (array) $row;
                // Vergleich in PHP: Die Sortierfolge der Datenbank setzt auch Akzente und Umlaute gleich.
                $byName[mb_strtolower((string) $row['name'])] ??= $row;
                $byIdentity[self::identity((string) $row['name'], (string) $row['slug'])] ??= $row;
            }
            foreach ($chunk as $name) {
                $row = $byName[mb_strtolower(self::cut($name))] ?? $byIdentity[self::identity($name, Slug::fromText($name, self::MAX_LENGTH))] ?? null;
                if ($row !== null) {
                    $found[$name] = $row;
                }
            }
        }

        return $found;
    }

    /**
     * IDs zu Namen; fehlende Schlagwörter werden angelegt.
     *
     * @param list<string> $names
     * @return array<string, int>
     */
    public static function ensure(Database $db, array $names): array
    {
        $names = array_values(array_unique(array_map('strval', $names)));
        $rows = self::find($db, $names);
        $created = [];
        foreach ($names as $name) {
            // Zwei Schreibweisen desselben neuen Schlagworts in einem Stapel („SharePoint“, „sharepoint“) legen nur eines an.
            $identity = self::identity($name, Slug::fromText($name, self::MAX_LENGTH));
            if (isset($rows[$name]) || isset($created[$identity])) {
                continue;
            }
            // Zweiter Versuch: Hat eine andere Anfrage den Slug gerade vergeben, bekommt ein anderer Begriff den nächsten freien.
            for ($try = 0; $try < 2 && ($slug = self::freeSlug($db, $name)) !== ''; $try++) {
                $created[$identity] = true;
                if ($db->execute("INSERT IGNORE INTO {$db->getPrefix()}post_tags (name, slug) VALUES (?, ?)", [self::cut($name), $slug])->rowCount() > 0
                    || self::find($db, [$name]) !== []) {
                    break;
                }
            }
        }
        if ($created !== []) {
            $rows += self::find($db, array_values(array_filter($names, static fn (string $name): bool => !isset($rows[$name]))));
        }

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * Freier Slug für ein neues Schlagwort: der übliche, sonst „c-sharp“, „c-plus-plus“, „dot-net“, sonst mit Zähler.
     *
     * @param list<string> $reserved zusätzlich vergebene Slugs
     */
    public static function freeSlug(Database $db, string $name, array $reserved = []): string
    {
        $base = Slug::fromText($name, self::MAX_LENGTH);
        if ($base === '') {
            return '';
        }
        $spelled = Slug::fromText((string) preg_replace('/^\./', 'dot ', strtr(trim($name), ['#' => ' sharp ', '+' => ' plus '])), self::MAX_LENGTH);
        $free = static fn (string $slug): bool => !in_array($slug, $reserved, true) && !self::slugTaken($db, $slug);
        foreach ([$base, $spelled] as $slug) {
            if ($free($slug)) {
                return $slug;
            }
        }
        for ($number = 2; ; $number++) {
            $slug = rtrim(substr($base, 0, self::MAX_LENGTH - 1 - strlen((string) $number)), '-') . '-' . $number;
            if ($free($slug)) {
                return $slug;
            }
        }
    }

    /** Slug und die Zeichen, die er verliert, aber einen anderen Begriff bedeuten. Ein # am Anfang ist nur Hashtag-Schreibweise. */
    private static function identity(string $name, string $slug): string
    {
        $name = ltrim(trim($name), '#');

        return $slug . "\0" . (str_starts_with($name, '.') ? '.' : '') . preg_replace('/[^+#]/', '', $name);
    }

    private static function cut(string $name): string
    {
        return mb_substr(trim($name), 0, self::MAX_LENGTH);
    }

    private static function slugTaken(Database $db, string $slug): bool
    {
        if ((int) $db->get_var("SELECT COUNT(*) FROM {$db->getPrefix()}post_tags WHERE slug = ? OR slug_en = ?", [$slug, $slug]) > 0) {
            return true;
        }

        // Nicht über TermTranslationService: Er holt sich die Datenbank selbst, und während eines Updates wird sie gerade aufgebaut.
        return (int) $db->get_var(
            'SELECT COUNT(*) FROM ' . $db->getPrefix() . TranslationRepository::TABLE . " WHERE site_id = ? AND entity_type = 'tag' AND slug = ?",
            [TranslationRepository::SITE_ID, $slug]
        ) > 0;
    }
}
