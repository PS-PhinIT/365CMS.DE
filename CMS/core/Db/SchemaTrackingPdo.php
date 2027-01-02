<?php
/**
 * PDO-Verbindung von CMS\Database, die Schemaänderungen meldet.
 *
 * Audit 4.3.6 (PERF-08): Viele Stellen legen Tabellen, Spalten und Indizes über Database::getPdo()->exec() an, an
 * Database::noteWrite() vorbei. Diese Klasse meldet CREATE/ALTER/DROP/RENAME aus exec(), query() und prepare() an die
 * Datenbankschicht, damit deren Existenz-Cache (tableExists()/columnExists(), auch über Requests hinweg) nichts Veraltetes
 * liefert. Alles andere verhält sich wie PDO.
 *
 * @package CMS\Db
 */

declare(strict_types=1);

namespace CMS\Db;

use PDO;
use PDOStatement;

if (!defined('ABSPATH')) {
    exit;
}

final class SchemaTrackingPdo extends PDO
{
    /** Der Server öffnet danach jede Transaktion dieser Verbindung nur lesend, auch einzelne Anweisungen. */
    public const READ_ONLY_SESSION = 'SET SESSION TRANSACTION READ ONLY';

    private bool $readOnly = false;

    /** @var (\Closure(string): void)|null */
    private ?\Closure $ddlListener = null;

    /** @param \Closure(string): void $listener */
    public function onSchemaChange(\Closure $listener): void
    {
        $this->ddlListener = $listener;
    }

    /**
     * 4.5.4: Verbindung nur noch lesend, auch für Code, der sie über Database::getPdo() bekommt ({@see \CMS\Http\ReadOnlyMode}).
     *
     * @throws \PDOException wenn der Server die Nur-Lese-Sitzung ablehnt
     */
    public function enterReadOnly(): void
    {
        if (!$this->readOnly) {
            parent::exec(self::READ_ONLY_SESSION);
            $this->readOnly = true;
        }
    }

    public function exec(string $statement): int|false
    {
        $this->notice($statement);

        return parent::exec($statement);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->notice($query);

        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->notice($query);

        return parent::prepare($query, $options);
    }

    private function notice(string $sql): void
    {
        if ($this->readOnly && !\CMS\Http\ReadOnlyMode::allows($sql)) {
            throw new ReadOnlyException('In dieser Anfrage gesperrt: ' . (\CMS\Database::statementKeyword($sql) ?: 'unbekannte Anweisung'));
        }
        if ($this->ddlListener === null) {
            return;
        }
        $head = strtoupper(substr(ltrim($sql), 0, 7));
        if (str_starts_with($head, 'CREATE') || str_starts_with($head, 'ALTER') || str_starts_with($head, 'DROP')
            || str_starts_with($head, 'RENAME')) {
            ($this->ddlListener)($sql);
        }
    }
}
