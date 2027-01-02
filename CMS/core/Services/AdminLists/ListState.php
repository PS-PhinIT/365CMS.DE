<?php
declare(strict_types=1);

namespace CMS\Services\AdminLists;

use CMS\Logger;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Geprüfter Stand einer Liste (4.5.4): Filter, Sortierung, Seitengröße und Spalten aus Adresse, Ansicht und eigenen Vorgaben.
 * Alle Adressen der Liste entstehen hier; sie nennen nur, was von der Ansicht oder der Vorgabe abweicht.
 */
final readonly class ListState
{
    /**
     * @param array<string, string> $filters je Filter der Wert, '' = ohne diesen Filter
     * @param list<string>|null $columns sichtbare Spalten; null = Vorgabe der Liste
     * @param int|null $view aktive Ansicht, 0 = ausdrücklich die Vorgabe, null = keine Angabe
     * @param list<array{id: int, name: string, shared: bool, own: bool, orphan: bool}> $views eigene und geteilte Ansichten
     * @param list<string> $notices Hinweise über der Liste
     * @param self|null $base Stand ohne die Angaben der Adresse
     */
    public function __construct(
        public ListDefinition $list,
        public array $filters,
        public string $sort,
        public int $perPage,
        public ?array $columns,
        public ?int $view = null,
        public array $views = [],
        public int $defaultView = 0,
        public array $notices = [],
        public ?self $base = null,
    ) {
    }

    public function filter(string $name): string
    {
        return $this->filters[$name] ?? '';
    }

    /** Der Papierkorb sortiert immer nach dem Zeitpunkt des Löschens. */
    public function inTrash(): bool
    {
        return $this->list->trashColumn !== '' && $this->filter('status') === 'trash';
    }

    public function orderSql(): string
    {
        return $this->list->orderSql($this->sort, $this->inTrash());
    }

    /** Ist die Spalte sichtbar? $default gilt, solange niemand Spalten gewählt hat. */
    public function shows(string $column, bool $default = true): bool
    {
        return $this->columns === null ? $default : in_array($column, $this->columns, true);
    }

    /**
     * Gewählte Spalten aus Plugins mit den Werten der sichtbaren Zeilen.
     *
     * @param array<int, mixed> $ids
     * @return list<array{label: string, values: array<int|string, mixed>}>
     */
    public function extraColumns(array $ids): array
    {
        if ($this->columns === null || array_diff($this->columns, $this->list->columns) === []) {
            return [];
        }
        $columns = [];
        foreach (ListRegistry::extraColumns($this->list) as $name => $column) {
            if (!in_array($name, $this->columns, true)) {
                continue;
            }
            try {
                $values = $ids === [] ? [] : ($column['values'])(array_values(array_map(intval(...), $ids)));
            } catch (\Throwable $e) {
                $values = [];
                Logger::instance()->withChannel('admin.lists')->error('Werte einer Spalte konnten nicht geladen werden.', ['list' => $this->list->key, 'column' => $name, 'exception' => $e]);
            }
            $columns[] = ['label' => $column['label'], 'values' => is_array($values) ? $values : []];
        }

        return $columns;
    }

    /** @param list<array{label: string, values: array<int|string, mixed>}> $extra aus extraColumns() */
    public static function extraHeaders(array $extra): string
    {
        return implode('', array_map(static fn (array $column): string => '<th scope="col" class="text-nowrap">' . htmlspecialchars($column['label'], ENT_QUOTES) . '</th>', $extra));
    }

    /** @param list<array{label: string, values: array<int|string, mixed>}> $extra aus extraColumns() */
    public static function extraCells(array $extra, int $id): string
    {
        return implode('', array_map(static function (array $column) use ($id): string {
            $value = $column['values'][$id] ?? '';

            return '<td class="text-secondary">' . htmlspecialchars(is_scalar($value) && (string) $value !== '' ? (string) $value : '–', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</td>';
        }, $extra));
    }

    /** Aktive Ansicht. @return array{id: int, name: string, shared: bool, own: bool, orphan: bool}|null */
    public function activeView(): ?array
    {
        return array_find($this->views, fn (array $view): bool => $view['id'] === $this->view);
    }

    /** Weicht die Liste von der aktiven Ansicht ab? */
    public function changed(): bool
    {
        $private = array_filter($this->list->filters, static fn (array $rule): bool => $rule['private'] ?? false);

        return $this->activeView() !== null && array_diff_key($this->query(), $this->list->fixed + $private + ['view' => 1]) !== [];
    }

    /**
     * Abfrage der aktuellen Liste ohne Seitennummer. Leere Werte stehen nur neben `view` und heißen „ohne diesen Filter“.
     *
     * @param array<string, string|int|null> $changes andere Werte; ein anderer Wert für `view` beginnt ohne Abweichungen
     * @return array<string, string|int>
     */
    public function query(array $changes = []): array
    {
        $fixed = $this->list->fixed;
        if (array_key_exists('view', $changes)) {
            $view = (int) $changes['view'];

            return $fixed + ($view > 0 || $this->defaultView > 0 ? ['view' => $view] : []);
        }
        $base = $this->base ?? $this;
        // Mit einer Startansicht steht auch „ohne Ansicht“ in der Adresse; sonst öffnete ein Link ohne weitere Angaben die Startansicht.
        $query = $fixed + (($this->view ?? 0) > 0 || $this->defaultView > 0 ? ['view' => $this->view ?? 0] : []);
        foreach ($this->list->filters as $name => $rule) {
            $value = array_key_exists($name, $changes) ? (string) $changes[$name] : $this->filter($name);
            if ($value !== $base->filter($name) && ($value !== '' || isset($query['view']))) {
                $query[$name] = $value;
            }
        }
        $values = [
            'sort' => [(string) ($changes['sort'] ?? $this->sort), $base->sort],
            'per_page' => [(int) ($changes['per_page'] ?? $this->perPage), $base->perPage],
            'cols' => [(string) ($changes['cols'] ?? self::columnList($this->columns)), self::columnList($base->columns)],
        ];
        foreach ($values as $name => [$value, $default]) {
            if ($value !== $default) {
                $query[$name] = $value;
            }
        }

        return $query;
    }

    /** @param array<string, string|int|null> $changes siehe query(); andere Angaben (z. B. `page`) hängen daran */
    public function url(array $changes = []): string
    {
        $known = $this->list->filters + ['sort' => 1, 'per_page' => 1, 'cols' => 1, 'view' => 1];
        $query = $this->query(array_intersect_key($changes, $known)) + array_diff_key($changes, $known);

        return $this->list->path . ($query !== [] ? '?' . http_build_query($query) : '');
    }

    /**
     * Für `list-pagination.php`; die Seitengröße ergänzt die Seitenleiste selbst.
     *
     * @return array<string, string|int>
     */
    public function paginationQuery(): array
    {
        return array_diff_key($this->query(), ['per_page' => 1]);
    }

    public function defaultPerPage(): int
    {
        return ($this->base ?? $this)->perPage;
    }

    /**
     * Versteckte Felder eines Filterformulars.
     *
     * @param list<string> $own Felder, die das Formular selbst hat
     */
    public function hiddenFields(array $own = []): string
    {
        $html = '';
        foreach (array_diff_key($this->query(), array_flip($own)) as $name => $value) {
            $html .= '<input type="hidden" name="' . htmlspecialchars($name, ENT_QUOTES) . '" value="' . htmlspecialchars((string) $value, ENT_QUOTES) . '">';
        }

        return $html;
    }

    /**
     * Feld `list_query` für ein Formular der Liste, solange die Startansicht nicht in der Adresse steht: Nach der Aktion geht es damit zu ihr
     * zurück. Sonst legt admin.js die Abfrage der Seite dazu.
     */
    public function returnField(): string
    {
        return ($this->view ?? 0) > 0 && !isset($_GET['view'])
            ? '<input type="hidden" name="list_query" value="' . htmlspecialchars(http_build_query($this->query()), ENT_QUOTES) . '">' : '';
    }

    /**
     * Spaltenkopf mit Link zum Sortieren; ohne JavaScript, mit `aria-sort`.
     *
     * @param string $key Sortierschlüssel der Liste
     */
    public function header(string $key, string $label, string $class = ''): string
    {
        $class = $class !== '' ? ' class="' . htmlspecialchars($class, ENT_QUOTES) . '"' : '';
        $label = htmlspecialchars($label, ENT_QUOTES);
        if ($this->inTrash() || !isset($this->list->sorts[$key])) {
            return "<th scope=\"col\"{$class}>{$label}</th>";
        }
        $current = ltrim($this->sort, '-') === $key;
        $descending = $current && str_starts_with($this->sort, '-');
        // Erster Klick: Datum und Beträge absteigend, Texte aufsteigend.
        $next = $current ? ($descending ? $key : '-' . $key) : (in_array($this->list->sorts[$key]['type'], ['date', 'number'], true) ? '-' . $key : $key);
        $icon = !$current ? 'ti-arrows-sort' : ($descending ? 'ti-sort-descending' : 'ti-sort-ascending');

        return "<th scope=\"col\"{$class}" . ($current ? ' aria-sort="' . ($descending ? 'descending' : 'ascending') . '"' : '') . '>'
            . '<a class="content-listing-sort' . ($current ? ' is-active' : '') . '" href="' . htmlspecialchars($this->url(['sort' => $next]), ENT_QUOTES) . '">'
            . $label . ' <i class="ti ' . $icon . '" aria-hidden="true"></i></a></th>';
    }

    /**
     * Inhalt einer gespeicherten Ansicht. Suchbegriffe mit möglichem Personenbezug bleiben draußen.
     *
     * @return array{filters: array<string, string>, sort: string, per_page: int, columns?: list<string>}
     */
    public function stored(): array
    {
        $filters = array_filter($this->filters, fn (string $value, string $name): bool => $value !== '' && !($this->list->filters[$name]['private'] ?? false), ARRAY_FILTER_USE_BOTH);

        return ['filters' => $filters, 'sort' => $this->sort, 'per_page' => $this->perPage] + ($this->columns !== null ? ['columns' => $this->columns] : []);
    }

    /** @param list<string>|null $columns */
    public static function columnList(?array $columns): string
    {
        return $columns === null ? 'default' : ($columns === [] ? 'none' : implode(',', $columns));
    }
}
