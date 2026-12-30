<?php
/**
 * Sperre für das Speichern eines Inhalts (4.5.0), gemeinsam für EditLockService, EditVersionGuard, Arbeitsfassungen und Pakete.
 *
 * Schlüssel: Beiträge und Seiten Typ und ID ohne Trenner („post12“), sonst mit Doppelpunkt („entry:5“, „kb:7“,
 * „translation:<typ>:<id>:<sprache>“). Die Sperre verhindert nur gleichzeitiges Schreiben. Ob sich der Inhalt seit dem Laden
 * geändert hat, prüft der Aufrufer innerhalb der Sperre.
 *
 * @package CMSv2\Core\Services\Content
 */

declare(strict_types=1);

namespace CMS\Services\Content;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentLock
{
    public const WAIT_SECONDS = 10;

    private function __construct()
    {
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @param (\Closure(): T)|null $busy Ergebnis, wenn die Sperre belegt bleibt; ohne Angabe die übliche Fehlermeldung
     * @return T|array{success: false, error: string}
     */
    public static function run(string $key, \Closure $work, ?\Closure $busy = null, int $waitSeconds = self::WAIT_SECONDS): mixed
    {
        return self::runMany([$key], $work, $busy, $waitSeconds);
    }

    /**
     * Mehrere Sperren auf einmal. Sie werden immer in derselben Reihenfolge belegt, damit zwei Vorgänge mit gemeinsamen Inhalten
     * nicht aufeinander warten. Ist eine belegt, werden die übrigen wieder frei und $work läuft nicht.
     *
     * @template T
     * @param list<string> $keys
     * @param \Closure(): T $work
     * @param (\Closure(): T)|null $busy
     * @param int $waitSeconds Wartezeit für alle Sperren zusammen
     * @return T|array{success: false, error: string}
     */
    public static function runMany(array $keys, \Closure $work, ?\Closure $busy = null, int $waitSeconds = self::WAIT_SECONDS): mixed
    {
        $db = Database::instance();
        $names = array_values(array_unique(array_map(self::name(...), $keys)));
        sort($names, SORT_STRING);
        $deadline = microtime(true) + max(0, $waitSeconds);
        $held = [];
        try {
            foreach ($names as $name) {
                $wait = max(0, (int) ceil($deadline - microtime(true)));
                if ((int) $db->get_var('SELECT GET_LOCK(?, ?)', [$name, $wait]) !== 1) {
                    return $busy !== null ? $busy() : [
                        'success' => false,
                        'error' => 'Der Inhalt wird gerade von einer anderen Anfrage gespeichert. Bitte gleich noch einmal versuchen. Deine Eingaben sind noch da.',
                    ];
                }
                $held[] = $name;
            }

            return $work();
        } finally {
            foreach (array_reverse($held) as $name) {
                $db->get_var('SELECT RELEASE_LOCK(?)', [$name]);
            }
        }
    }

    /** Name der Datenbanksperre. Unverändert seit 4.4.0, damit während eines Updates alter und neuer Code dieselbe Sperre nehmen. */
    public static function name(string $key): string
    {
        return substr('365cms_edit_' . hash('sha256', DB_NAME . Database::instance()->getPrefix() . $key), 0, 60);
    }
}
