<?php
/**
 * Revisionen der Einträge (`content_entry_revisions`, D44-03).
 *
 * Gesichert wird der Stand nach dem Speichern, höchstens MAX_REVISIONS je Eintrag. Ob sich etwas geändert hat, entscheidet
 * derselbe Fingerabdruck wie bei Beiträgen (PostRevisionService): Status, Datumswerte und Editor-Metadaten zählen nicht.
 *
 * @package CMSv2\Core\Services\Content\Types
 */

declare(strict_types=1);

namespace CMS\Services\Content\Types;

use CMS\Database;
use CMS\Logger;
use CMS\Services\Content\ChangeSource;
use CMS\Services\PostRevisionService;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentEntryRevisions
{
    public const MAX_REVISIONS = PostRevisionService::MAX_REVISIONS_PER_POST;
    /** Felder, die eine Wiederherstellung zurückschreibt. */
    public const FIELDS = ['title', 'title_en', 'slug', 'slug_en', 'content', 'content_en', 'excerpt', 'excerpt_en', 'featured_image', 'custom_fields_json'];

    private const LABELS = [
        PostRevisionService::TYPE_MANUAL => 'Gespeichert',
        PostRevisionService::TYPE_RESTORE => 'Wiederhergestellt',
        PostRevisionService::TYPE_BASELINE => 'Ausgangsstand',
    ];

    private Database $db;
    private string $table;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::instance();
        $this->table = $this->db->getPrefix() . 'content_entry_revisions';
    }

    /**
     * @param array<string, mixed> $entry gespeicherte Zeile aus `content_entries`
     * @return bool false = unverändert oder nicht speicherbar
     */
    public function record(array $entry, string $type, int $userId): bool
    {
        $entryId = (int) ($entry['id'] ?? 0);
        if ($entryId <= 0) {
            return false;
        }
        $inTransaction = $this->db->getPdo()->inTransaction();
        try {
            $fingerprint = PostRevisionService::getInstance()->computeFingerprint($entry);
            $latest = $this->db->get_row("SELECT fingerprint, status FROM {$this->table} WHERE entry_id = ? ORDER BY id DESC LIMIT 1", [$entryId]);
            if ($latest !== null && (string) $latest->fingerprint === $fingerprint
                && ($type === PostRevisionService::TYPE_BASELINE || !PostRevisionService::isStatusOnlyChange($type, (string) $latest->status, (string) ($entry['status'] ?? '')))) {
                return false;
            }
            $values = ['entry_id' => $entryId, 'revision_type' => $type, 'fingerprint' => $fingerprint, 'status' => $entry['status'] ?? null, 'created_by' => $userId > 0 ? $userId : null];
            foreach (self::FIELDS as $field) {
                $values[$field] = $entry[$field] ?? ($field === 'title' ? '' : null);
            }
            $values += ChangeSource::values($this->db, 'content_entry_revisions');
            // execute() statt insert(): Ein Deadlock muss hier ankommen, insert() meldete nur false (4.5.0).
            $this->db->execute(
                "INSERT INTO {$this->table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')',
                array_values($values)
            );
            $oldestKept = (int) $this->db->get_var("SELECT id FROM {$this->table} WHERE entry_id = ? ORDER BY id DESC LIMIT 1 OFFSET " . (self::MAX_REVISIONS - 1), [$entryId]);
            if ($oldestKept > 0) {
                $this->db->execute("DELETE FROM {$this->table} WHERE entry_id = ? AND id < ?", [$entryId, $oldestKept]);
            }

            return true;
        } catch (\Throwable $e) {
            PostRevisionService::rethrowInTransaction($e, $inTransaction);
            Logger::instance()->withChannel('content.types')->warning('Revision eines Eintrags konnte nicht gespeichert werden.', ['entry_id' => $entryId, 'exception' => $e->getMessage()]);

            return false;
        }
    }

    /** @return list<array{id:int, label:string, created_at:string, user_name:string, title:string, source_label:string}> neueste zuerst */
    public function list(int $entryId): array
    {
        $source = ChangeSource::available($this->db, 'content_entry_revisions') ? ', r.source' : '';

        return array_map(static fn (object $row): array => [
            'id' => (int) $row->id,
            'label' => self::LABELS[(string) $row->revision_type] ?? (string) $row->revision_type,
            'created_at' => (string) $row->created_at,
            'user_name' => (string) $row->user_name,
            'title' => (string) $row->title,
            'source_label' => ChangeSource::note($row->source ?? null, (string) $row->revision_type === PostRevisionService::TYPE_BASELINE),
        ], $this->db->get_results(
            "SELECT r.id, r.revision_type, r.created_at, r.title, COALESCE(NULLIF(u.display_name, ''), u.username, '') AS user_name{$source}
             FROM {$this->table} r LEFT JOIN {$this->db->getPrefix()}users u ON u.id = r.created_by
             WHERE r.entry_id = ? ORDER BY r.id DESC LIMIT " . self::MAX_REVISIONS,
            [$entryId]
        ) ?: []);
    }

    /** @return array<string, mixed>|null */
    public function find(int $entryId, int $revisionId): ?array
    {
        $row = $revisionId > 0 ? $this->db->get_row("SELECT * FROM {$this->table} WHERE id = ? AND entry_id = ? LIMIT 1", [$revisionId, $entryId]) : null;

        return $row !== null ? (array) $row : null;
    }
}
