<?php
declare(strict_types=1);

namespace CMS\Services\AdminLists;

use CMS\Auth;
use CMS\Json;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Stand einer Liste aus Adresse, Ansicht und eigenen Vorgaben (4.5.4). Die Adresse geht vor, dann die Ansicht, dann die eigenen Vorgaben.
 * Jeder Wert wird gegen {@see ListDefinition} geprüft; was nicht passt, fällt weg.
 */
final class ListStateResolver
{
    private function __construct()
    {
    }

    /** Stand der aufgerufenen Seite für das angemeldete Konto. */
    public static function fromRequest(string $listKey): ListState
    {
        $list = ListRegistry::get($listKey) ?? throw new \InvalidArgumentException('Unbekannte Liste: ' . $listKey);

        return self::resolve($list, $_GET, (int) (Auth::instance()->currentUser()->id ?? 0));
    }

    /** @param array<mixed> $params Angaben der Adresse */
    public static function resolve(ListDefinition $list, array $params, int $userId): ListState
    {
        $requested = is_string($params['view'] ?? null) && preg_match('/^[0-9]{1,10}$/D', $params['view']) === 1 ? (int) $params['view'] : null;
        $service = ListViewService::getInstance();
        $prefs = $service->preferences($list, $userId);
        $views = $userId > 0 && ($service->used() || ($requested ?? 0) > 0) ? $service->views($list, $userId) : [];
        $notices = [];
        $defaultView = (int) ($prefs['view'] ?? 0);
        if ($defaultView > 0 && !isset($views[$defaultView])) {
            $defaultView = 0;
        }

        $view = $requested;
        if (($view ?? 0) > 0 && !isset($views[$view])) {
            $notices[] = ListRegistry::text('notice_view_gone');
            $view = $defaultView > 0 ? 0 : null;
        }
        $address = array_intersect_key($params, $list->filters + ['sort' => 1, 'per_page' => 1, 'cols' => 1]);
        if ($view === null && $defaultView > 0 && $requested === null && $address === []) {
            $view = $defaultView;
        }

        // Grundlage: Vorgabe der Liste, eigene Vorgaben, Ansicht
        $filters = array_fill_keys(array_keys($list->filters), '');
        $sort = $list->sort;
        $perPage = self::size($list, $prefs['per_page'] ?? null) ?? $list->sizes[0];
        $columns = self::columns($list, $prefs['columns'] ?? null);
        if (($view ?? 0) > 0) {
            $state = Json::decodeArray($views[$view]['state_json'], []);
            $valid = $state !== [];
            foreach (is_array($state['filters'] ?? null) ? $state['filters'] : [] as $name => $value) {
                $clean = is_string($name) && !($list->filters[$name]['private'] ?? false) ? $list->cleanFilter($name, $value) : '';
                if ($clean !== '' && isset($list->filters[$name]['known']) && !($list->filters[$name]['known'])($clean)) {
                    $notices[] = ListRegistry::text($name === 'category' ? 'notice_category_gone' : 'notice_value_gone');
                    continue;
                }
                $valid = $valid && $clean !== '';
                if ($clean !== '') {
                    $filters[$name] = $clean;
                }
            }
            $valid = $valid && (!isset($state['filters']) || is_array($state['filters']));
            if (isset($state['sort'])) {
                $valid = $valid && $list->cleanSort($state['sort']) !== '';
                $sort = $list->cleanSort($state['sort']) ?: $sort;
            }
            if (isset($state['per_page'])) {
                $valid = $valid && self::size($list, $state['per_page']) !== null;
                $perPage = self::size($list, $state['per_page']) ?? $perPage;
            }
            if (isset($state['columns'])) {
                $stored = self::columns($list, $state['columns']);
                $valid = $valid && $stored !== null && count($stored) === count($state['columns']);
                $columns = $stored ?? $columns;
            }
            if (!$valid) {
                $notices[] = ListRegistry::text('notice_state_invalid');
            }
        }
        $views = array_values(array_map(static fn (array $row): array => array_diff_key($row, ['state_json' => 1]), $views));
        $base = new ListState($list, $filters, $sort, $perPage, $columns, $view, $views, $defaultView);

        foreach (array_intersect_key($params, $list->filters) as $name => $value) {
            $filters[$name] = $list->cleanFilter($name, $value);
        }
        $sort = $list->cleanSort($params['sort'] ?? null) ?: $sort;
        $perPage = self::size($list, $params['per_page'] ?? null) ?? $perPage;
        if (is_string($params['cols'] ?? null)) {
            $columns = match ($params['cols']) {
                '', 'default' => null,
                'none' => [],
                default => self::columns($list, explode(',', substr($params['cols'], 0, 1000))) ?? $columns,
            };
        }

        return new ListState($list, $filters, $sort, $perPage, $columns, $view, $views, $defaultView, array_values(array_unique($notices)), $base);
    }

    /**
     * Gewählte Spalten in der festen Reihenfolge der Liste; Unbekanntes fällt weg, null = keine Auswahl.
     *
     * @return list<string>|null
     */
    public static function columns(ListDefinition $list, mixed $columns): ?array
    {
        if (!is_array($columns)) {
            return null;
        }
        $known = $list->columns;
        // Plugins nur fragen, wenn eine Spalte nicht aus der Liste selbst stammt.
        if (array_any($columns, static fn (mixed $column): bool => !in_array($column, $known, true))) {
            $known = [...$known, ...array_keys(ListRegistry::extraColumns($list))];
        }

        $clean = array_values(array_filter($known, static fn (string $column): bool => in_array($column, $columns, true)));

        return $clean === [] && $columns !== [] ? null : $clean;
    }

    private static function size(ListDefinition $list, mixed $size): ?int
    {
        return (is_int($size) || (is_string($size) && ctype_digit($size) && strlen($size) < 6)) && in_array((int) $size, $list->sizes, true) ? (int) $size : null;
    }
}
