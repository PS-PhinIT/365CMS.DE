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
     * Tags, deren Prioritäten seit der letzten Sortierung unverändert sind (je Registry). Sortiert wird nur, wenn eine
     * neue Priorität hinzukommt – nicht bei jedem Aufruf von doAction()/applyFilters().
     *
     * @var array{action: array<string, true>, filter: array<string, true>}
     */
    private static array $sorted = ['action' => [], 'filter' => []];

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

        $current = null;
        while (($priority = self::nextPriority('action', $tag, $current)) !== null) {
            // foreach über eine Kopie der Gruppe: während des Laufs ergänzte Callbacks gleicher Priorität warten auf den nächsten Aufruf.
            foreach (self::$actions[$tag][$priority] as $callback) {
                call_user_func_array($callback, $args);
            }
            $current = $priority;
        }
    }

    /**
     * Nächste Priorität eines Tags oberhalb von `$after` (null = kleinste). Sortiert nur, wenn sich die Prioritäten seit der
     * letzten Sortierung geändert haben; während eines Laufs neu hinzugekommene höhere Prioritäten werden so noch erreicht.
     *
     * @param 'action'|'filter' $type
     */
    private static function nextPriority(string $type, string $tag, ?int $after): ?int
    {
        if ($type === 'action') {
            if (!isset(self::$actions[$tag])) {
                return null;
            }
            if (!isset(self::$sorted['action'][$tag])) {
                ksort(self::$actions[$tag]);
                self::$sorted['action'][$tag] = true;
            }
            $priorities = self::$actions[$tag];
        } else {
            if (!isset(self::$filters[$tag])) {
                return null;
            }
            if (!isset(self::$sorted['filter'][$tag])) {
                ksort(self::$filters[$tag]);
                self::$sorted['filter'][$tag] = true;
            }
            $priorities = self::$filters[$tag];
        }

        foreach ($priorities as $priority => $_callbacks) {
            if ($after === null || $priority > $after) {
                return (int) $priority;
            }
        }

        return null;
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

        $current = null;
        while (($priority = self::nextPriority('action', $tag, $current)) !== null) {
            foreach (self::$actions[$tag][$priority] as $callback) {
                try {
                    call_user_func_array($callback, $args);
                } catch (\Throwable $e) {
                    if ($onError === null) {
                        continue;
                    }
                    try {
                        $onError($e, $callback);
                    } catch (\Throwable) {
                        // Die Fehlerbehandlung selbst darf die übrigen Callbacks nicht verhindern.
                    }
                }
            }
            $current = $priority;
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
    }
    
    /**
     * Apply filters
     *
     * Während eines Laufs registrierte Filter verhalten sich wie bei doAction(): höhere Prioritäten laufen noch im selben
     * Lauf, gleiche und niedrigere erst beim nächsten Aufruf.
     */
    public static function applyFilters(string $tag, $value, ...$args): mixed
    {
        $current = null;
        while (($priority = self::nextPriority('filter', $tag, $current)) !== null) {
            foreach (self::$filters[$tag][$priority] as $callback) {
                $value = call_user_func_array($callback, array_merge([$value], $args));
            }
            $current = $priority;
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
            return true;
        }
        
        return false;
    }
}
