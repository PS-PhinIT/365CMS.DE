<?php
/**
 * Orte einer Feldgruppe (V44-09): Kategorie, Vorlage und Rolle zusätzlich zum Inhaltstyp.
 *
 * Kategorie und Vorlage gelten im Editor und auf der Website, die Rolle nur im Editor. Mehrere Angaben einer Art sind
 * Alternativen, die drei Arten müssen gemeinsam zutreffen. Ohne Angabe gilt die Gruppe überall. Kategorien stehen als Verweis
 * (`category:12` oder `category:@slug` nach einem Import).
 *
 * @package CMSv2\Core\Services\Content\CustomFields
 */

declare(strict_types=1);

namespace CMS\Services\Content\CustomFields;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

final class CustomFieldLocation
{
    public const EMPTY = ['categories' => [], 'templates' => [], 'roles' => []];
    private const MAX_ENTRIES = 100;

    /** @return array{categories: list<string>, templates: list<string>, roles: list<string>} */
    public static function normalize(mixed $raw): array
    {
        $list = static function (string $key, string $pattern) use ($raw): array {
            $values = is_array($raw) && is_array($raw[$key] ?? null) ? array_filter($raw[$key], static fn (mixed $value): bool => is_string($value) && preg_match($pattern, $value) === 1) : [];

            return array_slice(array_values(array_unique($values)), 0, self::MAX_ENTRIES);
        };

        return [
            'categories' => $list('categories', '/^category:(?:[1-9]\d{0,9}|@[^\s:<>"\']{1,100})$/uD'),
            'templates' => $list('templates', '/^[A-Za-z0-9_-]{1,80}$/D'),
            'roles' => $list('roles', '/^[A-Za-z0-9_-]{1,60}$/D'),
        ];
    }

    /**
     * @param array{categories: list<string>, templates: list<string>, roles: list<string>} $location
     * @param array{categories: ?list<int>, template: ?string} $context null = unbekannt, schränkt nicht ein
     * @param ?string $role Rolle des bearbeitenden Kontos; null = nicht prüfen (Website, Suche, Import)
     */
    public static function matches(array $location, array $context, ?string $role = null): bool
    {
        if ($role !== null && $location['roles'] !== [] && !in_array($role, $location['roles'], true)) {
            return false;
        }
        if ($context['template'] !== null && $location['templates'] !== [] && !in_array($context['template'], $location['templates'], true)) {
            return false;
        }
        if ($context['categories'] === null || $location['categories'] === []) {
            return true;
        }
        $references = CustomFieldReferences::getInstance();
        foreach ($location['categories'] as $reference) {
            if (in_array($references->id($reference), $context['categories'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Kategorie und Vorlage eines Inhalts aus Formulardaten oder einer Datenbankzeile.
     *
     * @param array<string, mixed> $row
     * @return array{categories: ?list<int>, template: ?string}
     */
    public static function context(?string $contentType, array $row): array
    {
        if ($contentType !== null && !isset(CustomFieldDefinitionRepository::TARGETS[$contentType])) {
            // Einträge eigener Inhaltstypen haben weder Kategorie noch Vorlage.
            return ['categories' => [], 'template' => ''];
        }

        $template = null;
        foreach (['post_template', 'page_template'] as $column) {
            if (array_key_exists($column, $row)) {
                $template = is_scalar($row[$column]) && trim((string) $row[$column]) !== '' ? trim((string) $row[$column]) : 'default';
            }
        }
        $categories = null;
        if (array_key_exists('category_id', $row)) {
            $additional = is_array($row['additional_category_ids'] ?? null) ? $row['additional_category_ids'] : [];
            $categories = [];
            foreach ([$row['category_id'], ...$additional] as $id) {
                if (is_scalar($id) && (int) $id > 0) {
                    $categories[] = (int) $id;
                }
            }
            if ($contentType === 'post' && !array_key_exists('additional_category_ids', $row) && (int) ($row['id'] ?? 0) > 0) {
                $categories = [...$categories, ...self::assignedCategories((int) $row['id'])];
            }
        }

        return ['categories' => $categories, 'template' => $template];
    }

    /** @return list<int> */
    private static function assignedCategories(int $postId): array
    {
        // Nur nachsehen, wenn überhaupt eine Gruppe nach Kategorie unterscheidet.
        $needed = false;
        foreach (CustomFieldDefinitionRepository::getInstance()->groups() as $group) {
            $needed = $needed || $group['locations']['categories'] !== [];
        }
        if (!$needed) {
            return [];
        }
        $db = Database::instance();

        return array_map('intval', $db->get_col("SELECT category_id FROM {$db->getPrefix()}post_category_rel WHERE post_id = ?", [$postId]) ?: []);
    }
}
