<?php
declare(strict_types=1);

namespace CMS\Http;

use CMS\Database;
use CMS\Db\ReadOnlyException;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Anfrage, die nichts ändern darf („Als Benutzer ansehen“, 4.5.4).
 *
 * Gilt bis zum Ende der Anfrage und lässt sich nicht zurücknehmen. Fachcode fragt active(), bevor er zählt, protokolliert, Dateien
 * schreibt oder Nachrichten verschickt. Die Datenbankklasse lässt dann nur noch durch, was allows() erlaubt.
 */
final class ReadOnlyMode
{
    private static bool $active = false;

    private function __construct()
    {
    }

    public static function enable(): void
    {
        self::$active = true;
    }

    public static function active(): bool
    {
        return self::$active;
    }

    /** @throws ReadOnlyException in einer Anfrage, die nur lesen darf */
    public static function guard(string $what): void
    {
        if (self::$active) {
            throw new ReadOnlyException('In dieser Anfrage gesperrt: ' . $what);
        }
    }

    /**
     * Darf die Anweisung in einer lesenden Anfrage laufen? Positivliste: SELECT, SHOW, DESCRIBE, EXPLAIN, die Zeitgrenze von MariaDB vor
     * einem SELECT sowie Zeichensatz und Zeitzone der Sitzung. Alles andere ist gesperrt, auch eine Anweisung, die niemand kennt.
     */
    public static function allows(string $sql): bool
    {
        if (Database::isWriteStatement($sql)) {
            return false;
        }

        return match (Database::statementKeyword($sql)) {
            'SELECT' => preg_match('/\bINTO\s+@/i', $sql) !== 1,
            'SHOW', 'DESCRIBE', 'DESC' => true,
            'EXPLAIN' => preg_match('/^[\s(;]*EXPLAIN\s+(?:EXTENDED\s+|PARTITIONS\s+|FORMAT\s*=\s*\w+\s+)?\(*\s*SELECT\b/i', $sql) === 1,
            'SET' => preg_match('/^\s*SET\s+NAMES\s+[\w\'"]+(?:\s+COLLATE\s+[\w\'"]+)?\s*;?\s*$/i', $sql) === 1
                || preg_match('/^\s*SET\s+(?:SESSION\s+)?time_zone\s*=\s*\'[\w+:\/-]*\'\s*;?\s*$/i', $sql) === 1
                || preg_match('/^\s*SET\s+STATEMENT\s+max_statement_time\s*=\s*[\d.]+\s+FOR\s+\(*\s*SELECT\b/i', $sql) === 1,
            default => false,
        };
    }
}
