<?php
/**
 * Vorhandene Adressen gesammelt nachschlagen (4.4.6): Die Import-Vorschau fragte sonst je Datensatz einmal die Datenbank.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Exchange;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

final class SlugPreload
{
    /** @var array<string, int|null> */
    private array $ids = [];

    /**
     * @param list<string> $slugs
     * @param string       $scope Bedingung mit festen Werten (z. B. `content_type_id = 3`), zugleich Teil des Schlüssels
     */
    public function load(string $table, string $column, array $slugs, string $scope = ''): void
    {
        $slugs = array_values(array_unique(array_filter($slugs, static fn (string $slug): bool => $slug !== '')));
        foreach (array_chunk($slugs, 500) as $chunk) {
            $found = [];
            $rows = Database::instance()->execute(
                "SELECT id, {$column} AS slug FROM {$table} WHERE {$column} IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')'
                . ($scope !== '' ? " AND {$scope}" : ''),
                $chunk
            )->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $found[(string) $row['slug']] ??= (int) $row['id'];
            }
            // Die Datenbank vergleicht großzügiger als PHP (Groß/klein, Akzente). Traf sie eine andere Schreibweise, gelten nur
            // die genauen Treffer; alles Übrige wird einzeln nachgefragt.
            $exact = array_diff(array_keys($found), $chunk) === [];
            foreach ($chunk as $slug) {
                if (isset($found[$slug]) || $exact) {
                    $this->ids[$scope . '|' . $slug] = $found[$slug] ?? null;
                }
            }
        }
    }

    public function knows(string $slug, string $scope = ''): bool
    {
        return array_key_exists($scope . '|' . $slug, $this->ids);
    }

    public function id(string $slug, string $scope = ''): ?int
    {
        return $this->ids[$scope . '|' . $slug] ?? null;
    }
}
