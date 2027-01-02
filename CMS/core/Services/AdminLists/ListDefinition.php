<?php
declare(strict_types=1);

namespace CMS\Services\AdminLists;

if (!defined('ABSPATH')) {
    exit;
}

/** Beschreibung einer Verwaltungsliste (4.5.4): Filter, Sortierfelder, wählbare Spalten und Seitengrößen. Die Werte stehen in {@see ListRegistry}. */
final readonly class ListDefinition
{
    /**
     * @param string $key Schlüssel der Liste, z. B. `posts` oder `content-entries:projekt`
     * @param string $path Adresse der Liste ohne Abfrage
     * @param array<string, string> $fixed feste Angaben der Adresse, z. B. der Inhaltstyp
     * @param array<string, array{values?: list<string>, default?: string, pattern?: string, search?: int, private?: bool, known?: \Closure(string): bool}> $filters
     *        je Parameter der Adresse: `values` erlaubte Werte, `default` Wert für „ohne Filter“, `pattern` Prüfmuster, `search` Länge eines Suchbegriffs,
     *        `private` wird nie gespeichert, `known` gibt es den Wert noch? (nur für Angaben aus gespeicherten Ansichten gefragt)
     * @param array<string, array{column: string, type: string}> $sorts Sortierschlüssel => Spalte im SQL und Art (`date`, `text`, `number`, `code` für Kennungen)
     * @param string $idColumn Nummer, letztes Feld jeder Sortierung
     * @param string $sort Vorgabe; ein Minus davor heißt absteigend
     * @param list<string> $columns wählbare Spalten in fester Reihenfolge
     * @param non-empty-list<int> $sizes Seitengrößen, die erste ist die Vorgabe
     * @param string $trashColumn Zeitpunkt des Löschens; danach sortiert der Papierkorb (`status=trash`)
     * @param \Closure(): bool $access darf das angemeldete Konto die Liste öffnen?
     */
    public function __construct(
        public string $key,
        public string $path,
        public array $fixed,
        public array $filters,
        public array $sorts,
        public string $idColumn,
        public string $sort,
        public array $columns,
        public array $sizes,
        public string $trashColumn,
        private \Closure $access,
    ) {
    }

    public function allowed(): bool
    {
        return ($this->access)();
    }

    /** Art der Liste ohne Inhaltstyp: `content-entries:projekt` => `content-entries`. */
    public function kind(): string
    {
        return explode(':', $this->key, 2)[0];
    }

    /** Wert eines Filters aus Adresse oder Ansicht; '' = ohne diesen Filter. */
    public function cleanFilter(string $name, mixed $value): string
    {
        $rule = $this->filters[$name] ?? null;
        if ($rule === null || (!is_string($value) && !is_int($value))) {
            return '';
        }
        $value = trim((string) $value);
        if (isset($rule['search'])) {
            return mb_substr(mb_scrub($value, 'UTF-8'), 0, $rule['search']);
        }
        if (isset($rule['values'])) {
            $value = strtolower($value);

            return in_array($value, $rule['values'], true) && $value !== ($rule['default'] ?? '') ? $value : '';
        }

        return preg_match($rule['pattern'] ?? '/^$/D', $value) === 1 ? $value : '';
    }

    /** Sortierung aus Adresse oder Ansicht, z. B. `-created`; '' = unbekannt. */
    public function cleanSort(mixed $value): string
    {
        return is_string($value) && isset($this->sorts[ltrim($value, '-')]) && !str_starts_with($value, '--') ? $value : '';
    }

    /** ORDER BY-Teil; die Nummer hält Seiten bei gleichen Werten stabil. Ein unbekannter Wert ergibt die Vorgabe, der Papierkorb sortiert nach dem Löschen. */
    public function orderSql(string $sort, bool $trash = false): string
    {
        if ($trash && $this->trashColumn !== '') {
            return "{$this->trashColumn} DESC, {$this->idColumn} DESC";
        }
        $sort = $this->cleanSort($sort) ?: $this->sort;
        $direction = str_starts_with($sort, '-') ? 'DESC' : 'ASC';

        return $this->sorts[ltrim($sort, '-')]['column'] . " {$direction}, {$this->idColumn} {$direction}";
    }
}
