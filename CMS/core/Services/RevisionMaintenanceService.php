<?php
/**
 * Zählt und bereinigt Revisionen von Beiträgen und Seiten (seit 4.3.9, Einstellungen → Performance → Datenbank).
 *
 * Beim Speichern bleiben je Beitrag und Seite höchstens 30 Revisionen erhalten (PostRevisionService, PageManager). Dieser
 * Dienst senkt den Bestand auf Wunsch auf weniger Revisionen je Inhalt. Es bleiben immer die neuesten.
 */

declare(strict_types=1);

namespace CMS\Services;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

final class RevisionMaintenanceService
{
    /** Wählbare Anzahl der Revisionen, die je Beitrag und Seite bleiben. */
    public const KEEP_OPTIONS = [20, 10, 5];

    /** Tabelle (ohne Präfix) => Spalte mit der ID des Inhalts */
    public const TABLES = ['post_revisions' => 'post_id', 'page_revisions' => 'page_id', 'content_entry_revisions' => 'entry_id'];

    private const DELETE_CHUNK = 200;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array{posts:int,pages:int,removable:array<int,int>} removable: Anzahl => Revisionen, die darüber liegen */
    public function counts(): array
    {
        $total = array_fill_keys(array_keys(self::TABLES), 0);
        $removable = array_fill_keys(self::KEEP_OPTIONS, 0);
        foreach (self::TABLES as $table => $column) {
            foreach ($this->perContent($table, $column, 0) as $count) {
                $total[$table] += $count;
                foreach (self::KEEP_OPTIONS as $keep) {
                    $removable[$keep] += max(0, $count - $keep);
                }
            }
        }

        return ['posts' => $total['post_revisions'], 'pages' => $total['page_revisions'], 'removable' => $removable];
    }

    /** Behält je Beitrag und Seite die neuesten `$keep` Revisionen. Liefert die Anzahl der gelöschten Zeilen. */
    public function prune(int $keep): int
    {
        if (!in_array($keep, self::KEEP_OPTIONS, true)) {
            throw new \InvalidArgumentException('Unzulässige Anzahl Revisionen.');
        }

        $deleted = 0;
        $prefix = $this->db->getPrefix();
        foreach (self::TABLES as $table => $column) {
            foreach (array_keys($this->perContent($table, $column, $keep)) as $contentId) {
                $ids = array_map('intval', $this->db->get_col(
                    "SELECT id FROM {$prefix}{$table} WHERE {$column} = ? ORDER BY id DESC LIMIT 1000000 OFFSET " . $keep,
                    [$contentId]
                ));
                foreach (array_chunk($ids, self::DELETE_CHUNK) as $chunk) {
                    $this->db->execute("DELETE FROM {$prefix}{$table} WHERE id IN (" . implode(',', $chunk) . ')');
                    $deleted += count($chunk);
                }
            }
        }

        return $deleted;
    }

    /** @return array<int,int> Inhalts-ID => Anzahl der Revisionen, nur Inhalte mit mehr als `$min` */
    private function perContent(string $table, string $column, int $min): array
    {
        // Tabellen neuer Versionen fehlen, solange das Datenbank-Update aussteht.
        if (!$this->db->tableExists($this->db->getPrefix() . $table)) {
            return [];
        }
        $rows = $this->db->get_results(
            "SELECT {$column} AS content_id, COUNT(*) AS revisions FROM {$this->db->getPrefix()}{$table} GROUP BY {$column} HAVING COUNT(*) > " . $min
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row->content_id] = (int) $row->revisions;
        }

        return $counts;
    }
}
