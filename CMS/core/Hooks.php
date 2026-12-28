<?php
/**
 * Hooks System - WordPress-like Action/Filter System
 * 
 * Allows plugins to hook into CMS functionality
 * 
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS;

if (!defined('ABSPATH')) {
    exit;
}

class Hooks
{
    private static array $actions = [];
    private static array $filters = [];

    /**
     * Sortierte Prioritäten je Registry und Tag (aufsteigend). Sortiert wird nur, wenn eine neue Priorität hinzukommt –
     * addAction()/addFilter() verwerfen dann den Eintrag –, nicht bei jedem Aufruf von doAction()/applyFilters().
     *
     * @var array{action: array<string, list<int>>, filter: array<string, list<int>>}
     */
    private static array $sorted = ['action' => [], 'filter' => []];

    /**
     * Zählt jede Registrierung und jedes Entfernen (alle Tags). Ein laufender Hook vergleicht nach jeder Prioritätsgruppe nur
     * diese Zahl; hat sie sich geändert, liest er die restlichen Gruppen aus der aktuellen Registrierung (continueActions(),
     * continueFilters()). Ohne Änderung läuft er wie bis 4.3.5 über die sortierte Registrierung.
     */
    private static int $generation = 0;

    /** @var array<string, int> Anzahl der doAction()-Aufrufe je Tag im aktuellen Request */
    private static array $firedActions = [];

    /**
     * Dokument-Abschluss-Hooks, die pro Request nur einmal ausgeführt werden.
     *
     * Der Core feuert sie in ThemeManager::getFooter() rund um footer.php; viele Themes
     * rufen sie zusätzlich selbst im Footer auf. Ohne diese Sperre würden Scripts,
     * Cookie-Banner und Tracking doppelt ausgegeben.
     */
    private const ONCE_PER_REQUEST_ACTIONS = ['before_footer', 'body_end'];
    
    /**
     * Add action hook
     */
    public static function addAction(string $tag, callable $callback, int $priority = 10): void
    {
        if (!isset(self::$actions[$tag][$priority])) {
            unset(self::$sorted['action'][$tag]);
        }
        self::$actions[$tag][$priority][] = $callback;
        self::$generation++;
    }
    
    /**
     * Do action hook
     *
     * Registrierung während eines Laufs: Ein Callback, das während desselben Hooks weitere Callbacks registriert, sieht
     * diese im selben Lauf ausgeführt, wenn ihre Priorität höher (Zahl größer) ist als die gerade laufende. Callbacks mit
     * gleicher oder niedrigerer Priorität laufen erst beim nächsten Auslösen. Entfernte Callbacks einer späteren
     * Priorität laufen im selben Lauf nicht mehr.
     */
    public static function doAction(string $tag, ...$args): void
    {
        if (in_array($tag, self::ONCE_PER_REQUEST_ACTIONS, true) && isset(self::$firedActions[$tag])) {
            return;
        }
        self::$firedActions[$tag] = (self::$firedActions[$tag] ?? 0) + 1;

        if (!isset(self::$actions[$tag])) {
            return;
        }
        if (!isset(self::$sorted['action'][$tag])) {
            self::sortPriorities('action', $tag);
        }

        $generation = self::$generation;
        foreach (self::$actions[$tag] as $priority => $callbacks) {
            // Die Gruppe stammt aus dem Stand vor dem Lauf: ergänzte Callbacks gleicher Priorität warten auf den nächsten Aufruf.
            foreach ($callbacks as $callback) {
                call_user_func_array($callback, $args);
            }
            if ($generation !== self::$generation) {
                self::continueActions($tag, $priority, $args, false, null);

                return;
            }
        }
    }

    /**
     * Sortiert die Prioritäten eines Tags und merkt sich die Reihenfolge, bis eine neue Priorität hinzukommt.
     *
     * @param 'action'|'filter' $type
     * @return list<int>
     */
    private static function sortPriorities(string $type, string $tag): array
    {
        if ($type === 'action') {
            ksort(self::$actions[$tag]);
            $order = array_keys(self::$actions[$tag]);
        } else {
            ksort(self::$filters[$tag]);
            $order = array_keys(self::$filters[$tag]);
        }

        return self::$sorted[$type][$tag] = $order;
    }

    /**
     * Index vor der ersten Priorität oberhalb von `$current` in der aktuellen Reihenfolge (sortiert bei Bedarf neu).
     *
     * @param 'action'|'filter' $type
     * @return array{0: list<int>, 1: int}
     */
    private static function resumeAfter(string $type, string $tag, int $current): array
    {
        $order = self::$sorted[$type][$tag] ?? self::sortPriorities($type, $tag);
        foreach ($order as $index => $priority) {
            if ($priority > $current) {
                return [$order, $index - 1];
            }
        }

        return [$order, count($order) - 1];
    }

    /**
     * Rest eines Action-Laufs, nachdem sich die Registrierung geändert hat: liest jede weitere Gruppe aus der aktuellen
     * Registrierung. Neu registrierte höhere Prioritäten und Callbacks in noch nicht erreichten Gruppen laufen mit, entfernte
     * nicht; gleiche und niedrigere Prioritäten erst beim nächsten Auslösen.
     *
     * @param array<int, mixed> $args
     * @param (callable(\Throwable, callable): void)|null $onError
     */
    private static function continueActions(string $tag, int $current, array $args, bool $isolated, ?callable $onError): void
    {
        [$order, $i] = self::resumeAfter('action', $tag, $current);
        $generation = self::$generation;
        for ($i++, $n = count($order); $i < $n; $i++) {
            $priority = $order[$i];
            foreach (self::$actions[$tag][$priority] ?? [] as $callback) {
                if ($isolated) {
                    self::callIsolated($callback, $args, $onError);
                } else {
                    call_user_func_array($callback, $args);
                }
            }
            if ($generation !== self::$generation) {
                [$order, $i] = self::resumeAfter('action', $tag, $priority);
                $n = count($order);
                $generation = self::$generation;
            }
        }
    }

    /**
     * Rest eines Filter-Laufs nach einer Änderung der Registrierung (wie continueActions()).
     *
     * @param array<int, mixed> $args
     */
    private static function continueFilters(string $tag, int $current, mixed $value, array $args): mixed
    {
        [$order, $i] = self::resumeAfter('filter', $tag, $current);
        $generation = self::$generation;
        for ($i++, $n = count($order); $i < $n; $i++) {
            $priority = $order[$i];
            foreach (self::$filters[$tag][$priority] ?? [] as $callback) {
                $value = call_user_func_array($callback, array_merge([$value], $args));
            }
            if ($generation !== self::$generation) {
                [$order, $i] = self::resumeAfter('filter', $tag, $priority);
                $n = count($order);
                $generation = self::$generation;
            }
        }

        return $value;
    }

    /**
     * Ein Callback von doActionIsolated(): Ausnahmen gehen an `$onError` (falls gesetzt), nie weiter.
     *
     * @param array<int, mixed> $args
     * @param (callable(\Throwable, callable): void)|null $onError
     */
    private static function callIsolated(callable $callback, array $args, ?callable $onError): void
    {
        try {
            call_user_func_array($callback, $args);
        } catch (\Throwable $e) {
            if ($onError === null) {
                return;
            }
            try {
                $onError($e, $callback);
            } catch (\Throwable) {
                // Die Fehlerbehandlung selbst darf die übrigen Callbacks nicht verhindern.
            }
        }
    }

    /**
     * Wie `doAction()`, aber jeder Callback läuft einzeln abgesichert: wirft einer, wird `$onError($exception, $callback)`
     * aufgerufen (falls gesetzt) und die übrigen Callbacks laufen trotzdem. Zählt wie `doAction()` für `didAction()` und
     * beachtet die einmaligen Dokument-Abschluss-Hooks. Wirft nie (auch nicht, wenn `$onError` wirft).
     *
     * @param (callable(\Throwable, callable): void)|null $onError
     */
    public static function doActionIsolated(string $tag, ?callable $onError, ...$args): void
    {
        if (in_array($tag, self::ONCE_PER_REQUEST_ACTIONS, true) && isset(self::$firedActions[$tag])) {
            return;
        }
        self::$firedActions[$tag] = (self::$firedActions[$tag] ?? 0) + 1;

        if (!isset(self::$actions[$tag])) {
            return;
        }
        if (!isset(self::$sorted['action'][$tag])) {
            self::sortPriorities('action', $tag);
        }

        $generation = self::$generation;
        foreach (self::$actions[$tag] as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                self::callIsolated($callback, $args, $onError);
            }
            if ($generation !== self::$generation) {
                self::continueActions($tag, $priority, $args, true, $onError);

                return;
            }
        }
    }

    /**
     * Die registrierten Callbacks eines Tags in Ausführungsreihenfolge (Priorität aufsteigend, innerhalb einer Priorität in
     * der Reihenfolge der Registrierung), für Aufrufer, die eine Kette selbst durchlaufen (einzelne Callbacks absichern,
     * Zwischenergebnisse prüfen). Ändert nichts; `$type` ist `filter` oder `action`, sonst und für unbekannte Tags kommt eine
     * leere Liste.
     *
     * @return list<callable>
     */
    public static function getCallbacks(string $tag, string $type = 'filter'): array
    {
        $registry = match ($type) {
            'filter' => self::$filters[$tag] ?? [],
            'action' => self::$actions[$tag] ?? [],
            default => [],
        };
        ksort($registry);
        $callbacks = [];
        foreach ($registry as $group) {
            foreach ($group as $callback) {
                $callbacks[] = $callback;
            }
        }

        return $callbacks;
    }

    /**
     * Wie oft wurde ein Action-Tag im aktuellen Request bereits ausgelöst?
     */
    public static function didAction(string $tag): int
    {
        return self::$firedActions[$tag] ?? 0;
    }

    /**
     * Prüft, ob für einen Action-Tag bereits Callbacks registriert sind.
     *
     * Wird ein Callback angegeben, erfolgt ein exakter Abgleich auf Prioritätsebene.
     */
    public static function hasAction(string $tag, ?callable $callback = null, ?int $priority = null): bool
    {
        if (!isset(self::$actions[$tag])) {
            return false;
        }

        if ($callback === null) {
            if ($priority === null) {
                return self::$actions[$tag] !== [];
            }

            return !empty(self::$actions[$tag][$priority]);
        }

        if ($priority !== null) {
            if (!isset(self::$actions[$tag][$priority])) {
                return false;
            }

            return in_array($callback, self::$actions[$tag][$priority], true);
        }

        foreach (self::$actions[$tag] as $callbacks) {
            if (in_array($callback, $callbacks, true)) {
                return true;
            }
        }

        return false;
    }
    
    /**
     * Add filter hook
     */
    public static function addFilter(string $tag, callable $callback, int $priority = 10): void
    {
        if (!isset(self::$filters[$tag][$priority])) {
            unset(self::$sorted['filter'][$tag]);
        }
        self::$filters[$tag][$priority][] = $callback;
        self::$generation++;
    }
    
    /**
     * Apply filters
     *
     * Während eines Laufs registrierte Filter verhalten sich wie bei doAction(): höhere Prioritäten laufen noch im selben
     * Lauf, gleiche und niedrigere erst beim nächsten Aufruf.
     */
    public static function applyFilters(string $tag, $value, ...$args): mixed
    {
        if (!isset(self::$filters[$tag])) {
            return $value;
        }
        if (!isset(self::$sorted['filter'][$tag])) {
            self::sortPriorities('filter', $tag);
        }

        $generation = self::$generation;
        foreach (self::$filters[$tag] as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                $value = call_user_func_array($callback, array_merge([$value], $args));
            }
            if ($generation !== self::$generation) {
                return self::continueFilters($tag, $priority, $value, $args);
            }
        }

        return $value;
    }
    
    /**
     * Remove action
     */
    public static function removeAction(string $tag, callable $callback, int $priority = 10): bool
    {
        if (!isset(self::$actions[$tag][$priority])) {
            return false;
        }
        
        $key = array_search($callback, self::$actions[$tag][$priority], true);
        if ($key !== false) {
            unset(self::$actions[$tag][$priority][$key]);
            self::$generation++;
            return true;
        }
        
        return false;
    }
    
    /**
     * Remove filter
     */
    public static function removeFilter(string $tag, callable $callback, int $priority = 10): bool
    {
        if (!isset(self::$filters[$tag][$priority])) {
            return false;
        }
        
        $key = array_search($callback, self::$filters[$tag][$priority], true);
        if ($key !== false) {
            unset(self::$filters[$tag][$priority][$key]);
            self::$generation++;
            return true;
        }
        
        return false;
    }
}
