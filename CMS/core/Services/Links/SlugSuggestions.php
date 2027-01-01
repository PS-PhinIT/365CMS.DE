<?php
/**
 * Findet zu einer unbekannten Adresse den einen Inhalt derselben Art und Sprache, dessen Slug fast gleich heißt (4.5.1, V45-LINK).
 *
 * Vorgeschlagen wird nur ein eindeutiger Treffer: Unterscheiden sich zwei Slugs in einer Zahl (`teil-1`, `teil-2`), sind es verschiedene
 * Inhalte. Je Art und Sprache liest ein Lauf nur die Spalte `slug`, und das höchstens einmal.
 *
 * @package CMSv2\Core\Services\Links
 */

declare(strict_types=1);

namespace CMS\Services\Links;

use CMS\Database;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Translation\TermTranslationService;
use CMS\Services\Content\Translation\TranslationRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class SlugSuggestions
{
    /** Art => Tabelle und Bedingung für veröffentlichte Inhalte */
    private const SOURCES = [
        'post' => ['posts', "status = 'published'"],
        'page' => ['pages', "status = 'published'"],
        'content_entry' => ['content_entries', "status = 'published'"],
        'category' => ['post_categories', '1 = 1'],
        'tag' => ['post_tags', '1 = 1'],
        'kb_entry' => ['kb_entries', 'is_active = 1 AND trashed_at IS NULL'],
        'download' => ['downloads_items', "status = 'published'"],
    ];
    private const MAX_SLUGS = 100000;

    /** @var array<string, array{exact: array<string, list<string>>, lengths: array<int, list<string>>}> */
    private array $loaded = [];

    /**
     * @param string $type Schlüssel aus SOURCES
     * @param int $scope ID des Inhaltstyps bei `content_entry`
     * @return string Slug oder '' ohne eindeutigen Treffer
     */
    public function nearest(string $type, string $slug, string $locale, int $scope = 0): string
    {
        $wanted = self::normalize($slug);
        if ($wanted === '' || strlen($wanted) > 190 || !isset(self::SOURCES[$type])) {
            return '';
        }
        try {
            $slugs = $this->slugs($type, $locale, $scope);
        } catch (\Throwable) {
            return '';
        }
        // Gleicher Name in anderer Schreibweise: Großbuchstaben, Umlaute, Unterstriche, `.html`.
        if (isset($slugs['exact'][$wanted])) {
            return count($slugs['exact'][$wanted]) === 1 ? $slugs['exact'][$wanted][0] : '';
        }

        $length = strlen($wanted);
        $allowed = match (true) {
            $length < 5 => 0,
            $length < 10 => 1,
            default => 2,
        };
        $digits = self::digits($wanted);
        $match = '';
        for ($size = $length - $allowed; $allowed > 0 && $size <= $length + $allowed; $size++) {
            foreach ($slugs['lengths'][$size] ?? [] as $candidate) {
                if (levenshtein($wanted, $candidate) <= $allowed && self::digits($candidate) === $digits) {
                    if ($match !== '') {
                        return '';
                    }
                    $match = $candidate;
                }
            }
        }

        return $match !== '' && count($slugs['exact'][$match]) === 1 ? $slugs['exact'][$match][0] : '';
    }

    /** Vergleichsform eines Slugs; `/` in Seitenadressen bleibt. */
    public static function normalize(string $slug): string
    {
        $slug = rawurldecode($slug);
        if (preg_match('//u', $slug) !== 1) {
            return '';
        }
        $slug = strtr(mb_strtolower($slug, 'UTF-8'), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        $slug = (string) preg_replace('/\.(?:html?|php|aspx?)$/', '', $slug);

        return trim((string) preg_replace('#[^a-z0-9/]+#', '-', $slug), '-/');
    }

    private static function digits(string $slug): string
    {
        return trim((string) preg_replace('/\D+/', '-', $slug), '-');
    }

    /** @return array{exact: array<string, list<string>>, lengths: array<int, list<string>>} */
    private function slugs(string $type, string $locale, int $scope): array
    {
        $key = $type . '|' . $scope . '|' . $locale;
        if (isset($this->loaded[$key])) {
            return $this->loaded[$key];
        }
        $this->loaded[$key] = ['exact' => [], 'lengths' => []];

        $db = Database::instance();
        [$table, $where] = self::SOURCES[$type];
        $isTerm = isset(TermTranslationService::TYPES[$type]);
        $hasEnglishColumn = $isTerm || (TranslationRepository::TYPES[$type]['columns'] ?? false);
        $english = DraftFields::english('slug');
        $column = $locale === 'en' && $hasEnglishColumn ? "COALESCE(NULLIF({$english}, ''), slug)" : 'slug';
        $slugs = $db->execute(
            "SELECT {$column} AS slug FROM {$db->getPrefix()}{$table} WHERE {$where}" . ($type === 'content_entry' ? ' AND content_type_id = ?' : '') . ' LIMIT ' . (self::MAX_SLUGS + 1),
            $type === 'content_entry' ? [$scope] : []
        )->fetchAll(\PDO::FETCH_COLUMN);
        if (count($slugs) > self::MAX_SLUGS) {
            return $this->loaded[$key];
        }
        if ($isTerm) {
            array_push($slugs, ...array_column(TermTranslationService::getInstance()->all($type, $locale), 'slug'));
        } elseif (TranslationRepository::storesLocale($type, $locale)) {
            array_push($slugs, ...$db->execute(
                "SELECT slug FROM {$db->getPrefix()}" . TranslationRepository::TABLE . ' WHERE site_id = ? AND entity_type = ? AND scope_id = ? AND locale = ? AND status = ?',
                [TranslationRepository::SITE_ID, $type, $scope, $locale, TranslationRepository::PUBLISHED]
            )->fetchAll(\PDO::FETCH_COLUMN));
        }
        foreach (array_unique(array_filter(array_map(strval(...), $slugs))) as $slug) {
            $normalized = self::normalize($slug);
            if ($normalized !== '') {
                if (!isset($this->loaded[$key]['exact'][$normalized])) {
                    $this->loaded[$key]['lengths'][strlen($normalized)][] = $normalized;
                }
                $this->loaded[$key]['exact'][$normalized][] = $slug;
            }
        }

        return $this->loaded[$key];
    }
}
