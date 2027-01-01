<?php
/**
 * Aufräumen der Notizen, Freigabedurchläufe und Release-Pakete (4.5.1, Schema v32).
 *
 * Wird ein Inhalt oder eine Sprachfassung endgültig gelöscht, gehen ihre Notizen, Durchläufe und Einträge in noch nicht veröffentlichten
 * Paketen mit. Einträge veröffentlichter Pakete bleiben als Nachweis, der gespeicherte frühere Stand (`before_json`) wird geleert.
 * Dazu die Aufbewahrungsregel für `before_json`, das Entfernen verwaister Zeilen im Tageslauf und die Mitteilung, wenn ein geplantes Paket
 * wegen der Löschung eines Kontos auf Entwurf geht (Services\UserDataEraser).
 *
 * Typen sind hier immer die aus ContentWorkflow: `post`, `page` oder der Schlüssel eines Inhaltstyps. Jede fehlende Tabelle wird
 * übersprungen, solange das Datenbank-Update aussteht.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content;

use CMS\Database;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\NotificationService;
use CMS\Services\Retention\RetentionRule;

if (!defined('ABSPATH')) {
    exit;
}

final class CollaborationData
{
    /** So lange lässt sich ein Paket zurücknehmen; danach ist `before_json` leer. */
    public const UNDO_DAYS = 30;
    public const UNDO_RULE_KEY = 'content.release_undo';

    /** Tabellen mit `content_type`, `content_id` und `locale`. */
    private const CONTENT_TABLES = ['content_notes', 'content_approval_runs', 'content_release_items'];
    /** Tabelle => Spalte und Tabelle, zu der ihre Zeilen gehören. */
    private const CHILDREN = ['content_note_mentions' => ['note_id', 'content_notes'], 'content_approvals' => ['run_id', 'content_approval_runs']];
    private const PAGE_SIZE = 200;

    private function __construct()
    {
    }

    /**
     * Wert für `open_key` eines Durchlaufs oder Paketeintrags. Beide Tabellen haben einen eigenen eindeutigen Schlüssel.
     */
    public static function openKey(string $type, int $id, string $locale = '', int $siteId = 1): string
    {
        return hash('sha256', implode('|', [$siteId, $type, $id, $locale]));
    }

    /** @return array<string, int> Tabelle ohne Präfix => gelöschte Zeilen */
    public static function deleteContent(Database $db, string $type, int $id): array
    {
        return self::remove($db, 't.content_type = ? AND t.content_id = ?', [$type, $id]);
    }

    /** Nur was zu einer Sprachfassung gehört. @return array<string, int> */
    public static function deleteLocale(Database $db, string $type, int $id, string $locale): array
    {
        return $locale === '' ? [] : self::remove($db, 't.content_type = ? AND t.content_id = ? AND t.locale = ?', [$type, $id, $locale]);
    }

    /**
     * Alles zu Typen, deren Inhalte vollständig gelöscht wurden.
     *
     * @param list<string> $types
     * @return array<string, int>
     */
    public static function deleteTypes(Database $db, array $types): array
    {
        return $types === [] ? [] : self::remove($db, 't.content_type IN (' . implode(', ', array_fill(0, count($types), '?')) . ')', array_values($types));
    }

    /** Freigabestufen eines gelöschten Inhaltstyps; ein später gleich benannter Typ soll sie nicht erben. */
    public static function deleteStages(Database $db, string $type): int
    {
        return self::has($db, 'content_approval_stages')
            ? $db->execute("DELETE FROM {$db->getPrefix()}content_approval_stages WHERE content_type = ?", [$type])->rowCount()
            : 0;
    }

    /**
     * Tageslauf: Zeilen, deren Inhalt oder Sprachfassung es nicht mehr gibt, etwa nach direktem Löschen durch ein Plugin. Typen, die gerade
     * niemand anmeldet (ausgeschaltetes Plugin, inaktiver Inhaltstyp), bleiben unberührt.
     */
    public static function deleteOrphans(Database $db): int
    {
        if (array_filter(self::CONTENT_TABLES, static fn (string $table): bool => self::has($db, $table)) === []) {
            return 0;
        }
        $prefix = $db->getPrefix();
        $deleted = 0;
        foreach (ContentWorkflow::tables() as $type => $content) {
            if ($content !== '' && self::has($db, $content)) {
                $deleted += array_sum(self::remove($db, "t.content_type = ? AND NOT EXISTS (SELECT 1 FROM {$prefix}{$content} c WHERE c.id = t.content_id)", [$type]));
            }
        }
        if (self::has($db, TranslationRepository::TABLE)) {
            // Notizen nennen auch Deutsch und Englisch; diese Texte stehen am Inhalt selbst.
            $deleted += array_sum(self::remove(
                $db,
                "t.locale NOT IN ('', 'de', 'en') AND NOT EXISTS (SELECT 1 FROM {$prefix}" . TranslationRepository::TABLE . " c
                    WHERE c.entity_id = t.content_id AND c.locale = t.locale AND c.entity_type = CASE WHEN t.content_type IN ('post', 'page') THEN t.content_type ELSE 'content_entry' END)",
                []
            ));
        }

        return $deleted + array_sum(self::deleteChildren($db));
    }

    public static function undoRule(): RetentionRule
    {
        return new RetentionRule(
            self::UNDO_RULE_KEY,
            RetentionRule::text('retention.rule.content.release_undo', 'Rücknahme von Release-Paketen'),
            RetentionRule::text('retention.rule.content.release_undo_desc', 'Früherer Stand der Inhalte eines veröffentlichten Pakets. Danach lässt sich das Paket nicht mehr zurücknehmen.'),
            static fn (): int => self::UNDO_DAYS,
            static fn (): int => self::countUndoDue(Database::instance()),
            static fn (): int => self::pruneUndo(Database::instance()),
        );
    }

    public static function countUndoDue(Database $db): int
    {
        return self::hasReleases($db) ? (int) $db->get_var('SELECT COUNT(*) ' . self::undoDueSql($db), [self::undoCutoff()]) : 0;
    }

    /** @return int geleerte Einträge */
    public static function pruneUndo(Database $db): int
    {
        if (!self::hasReleases($db)) {
            return 0;
        }
        $pruned = 0;
        do {
            $ids = array_map(intval(...), $db->get_col('SELECT i.id ' . self::undoDueSql($db) . ' ORDER BY i.id LIMIT ' . self::PAGE_SIZE, [self::undoCutoff()]) ?: []);
            if ($ids !== []) {
                $pruned += $db->execute("UPDATE {$db->getPrefix()}content_release_items SET before_json = NULL WHERE id IN (" . implode(', ', $ids) . ')')->rowCount();
            }
        } while (count($ids) === self::PAGE_SIZE);

        return $pruned;
    }

    /**
     * Ein geplantes Paket steht wieder auf Entwurf, weil das planende Konto gelöscht wurde: Mitteilung an die Person, die es angelegt hat,
     * sonst an alle aktiven Admins. Nur der Titel, keine Inhalte und kein Name.
     *
     * @param array{id: int, title: string, scheduled_at: string, created_by: int} $release
     * @return int Zahl der Mitteilungen
     */
    public static function notifyUnscheduled(Database $db, array $release): int
    {
        $users = "SELECT id FROM {$db->getPrefix()}users WHERE status = 'active' AND ";
        $recipients = $release['created_by'] > 0 ? $db->get_col($users . 'id = ?', [$release['created_by']]) : [];
        $recipients = $recipients ?: $db->get_col($users . "role = 'admin' ORDER BY id");
        $sent = 0;
        foreach ($recipients ?: [] as $userId) {
            $sent += NotificationService::getInstance()->create(
                (int) $userId,
                'system',
                strtr((string) __('content_releases.unscheduled_title'), ['{title}' => $release['title']]),
                (string) __('content_releases.unscheduled_message'),
                '/admin/content-releases'
            ) > 0 ? 1 : 0;
        }

        return $sent;
    }

    // ── Bausteine ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param string $where Bedingung für die Tabelle mit dem Kürzel `t`
     * @param list<mixed> $params
     * @return array<string, int>
     */
    private static function remove(Database $db, string $where, array $params): array
    {
        $prefix = $db->getPrefix();
        $removed = [];
        foreach (self::CHILDREN as $table => [$column, $parent]) {
            if (self::has($db, $table) && self::has($db, $parent)) {
                $removed[$table] = $db->execute("DELETE x FROM {$prefix}{$table} x INNER JOIN {$prefix}{$parent} t ON t.id = x.{$column} WHERE {$where}", $params)->rowCount();
            }
        }
        foreach (['content_notes', 'content_approval_runs'] as $table) {
            if (self::has($db, $table)) {
                $removed[$table] = $db->execute("DELETE t FROM {$prefix}{$table} t WHERE {$where}", $params)->rowCount();
            }
        }
        if (self::hasReleases($db)) {
            $removed['content_release_items'] = $db->execute(
                "DELETE t FROM {$prefix}content_release_items t LEFT JOIN {$prefix}content_releases r ON r.id = t.release_id
                  WHERE (r.id IS NULL OR r.status NOT IN ('published', 'reverted')) AND {$where}",
                $params
            )->rowCount();
            $db->execute("UPDATE {$prefix}content_release_items t SET t.before_json = NULL WHERE t.before_json IS NOT NULL AND {$where}", $params);
        }

        return $removed;
    }

    /** Erwähnungen ohne Notiz, Entscheidungen ohne Durchlauf. @return array<string, int> */
    private static function deleteChildren(Database $db): array
    {
        $prefix = $db->getPrefix();
        $removed = [];
        foreach (self::CHILDREN as $table => [$column, $parent]) {
            if (self::has($db, $table) && self::has($db, $parent)) {
                $removed[$table] = $db->execute("DELETE x FROM {$prefix}{$table} x LEFT JOIN {$prefix}{$parent} t ON t.id = x.{$column} WHERE t.id IS NULL")->rowCount();
            }
        }

        return $removed;
    }

    /** Nach einer Rücknahme liegt dort der zurückgenommene Text, bis er zur Arbeitsfassung geworden ist; seine Frist beginnt neu. */
    private static function undoDueSql(Database $db): string
    {
        $prefix = $db->getPrefix();

        return "FROM {$prefix}content_release_items i INNER JOIN {$prefix}content_releases r ON r.id = i.release_id WHERE i.before_json IS NOT NULL
                  AND COALESCE(CASE WHEN r.status = 'reverted' THEN r.reverted_at END, r.published_at) < ?";
    }

    private static function undoCutoff(): string
    {
        return date('Y-m-d H:i:s', strtotime('-' . self::UNDO_DAYS . ' days') ?: 0);
    }

    private static function hasReleases(Database $db): bool
    {
        return self::has($db, 'content_releases') && self::has($db, 'content_release_items');
    }

    private static function has(Database $db, string $table): bool
    {
        return $db->tableExists($db->getPrefix() . $table);
    }
}
