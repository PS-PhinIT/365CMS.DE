<?php
/**
 * Quelle einer Änderung an Inhalten (4.5.0): Mensch, Import, API, KI oder System.
 *
 * Der Ablauf setzt sie mit during(), z. B. der Import um jeden Datensatz. Ohne Angabe entscheidet der Kontext: angemeldete
 * Sitzung = Mensch, Zugriffstoken = API, sonst (Cron, Konsole, Aufrufe ohne Anmeldung) = System. Die Anfrage selbst wird nie
 * gelesen, ein mitgeschicktes Feld `source` bleibt also ohne Wirkung.
 *
 * @package CMSv2\Core\Services\Content
 */

declare(strict_types=1);

namespace CMS\Services\Content;

use CMS\Auth;
use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

final class ChangeSource
{
    public const HUMAN = 'human';
    public const IMPORT = 'import';
    public const API = 'api';
    public const AI = 'ai';
    public const SYSTEM = 'system';

    /** Quelle => Bezeichnung (Sprachdatei). */
    public const SOURCES = [
        self::HUMAN => 'change_source.human',
        self::IMPORT => 'change_source.import',
        self::API => 'change_source.api',
        self::AI => 'change_source.ai',
        self::SYSTEM => 'change_source.system',
    ];

    /** @var list<string> laufende Vorgänge, der innerste zuletzt */
    private static array $stack = [];

    private function __construct()
    {
    }

    /**
     * Führt $work mit dieser Quelle aus; danach gilt wieder die vorherige, auch nach einem Fehler.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function during(string $source, callable $work): mixed
    {
        if (!isset(self::SOURCES[$source])) {
            throw new \InvalidArgumentException('Unbekannte Quelle: ' . $source);
        }
        self::$stack[] = $source;
        try {
            return $work();
        } finally {
            array_pop(self::$stack);
        }
    }

    public static function current(): string
    {
        if (self::$stack !== []) {
            return self::$stack[array_key_last(self::$stack)];
        }
        if (in_array(PHP_SAPI, ['cli', 'phpdbg'], true) || defined('CMS_CRON_RUNNING') || defined('CMS_CLI_RUNNING')) {
            return self::SYSTEM;
        }
        if (Auth::instance()->isBearerAuthenticated()) {
            return self::API;
        }

        return Auth::isLoggedIn() ? self::HUMAN : self::SYSTEM;
    }

    /**
     * Spalte `source` für das Schreiben einer Version; leer, solange die Tabelle sie noch nicht hat (Update steht aus).
     *
     * @param string $table Tabelle ohne Präfix
     * @return array{source?: string}
     */
    public static function values(Database $db, string $table): array
    {
        return self::available($db, $table) ? ['source' => self::current()] : [];
    }

    /** Hat die Tabelle (ohne Präfix) die Spalte `source`? */
    public static function available(Database $db, string $table): bool
    {
        return $db->columnExists($db->getPrefix() . $table, 'source');
    }

    /**
     * Zusatz für die Versionsliste, leer bei „Mensch“ und bei Versionen vor 4.5.0.
     *
     * @param bool $replaced Die Version enthält den Stand vor dem Speichern: Die Quelle nennt, was ihn ersetzt hat.
     */
    public static function note(mixed $source, bool $replaced = false): string
    {
        $source = is_string($source) ? $source : '';
        if ($source === self::HUMAN || !isset(self::SOURCES[$source])) {
            return '';
        }

        return sprintf((string) __($replaced ? 'change_source.replaced_by' : 'change_source.source'), (string) __(self::SOURCES[$source]));
    }
}
