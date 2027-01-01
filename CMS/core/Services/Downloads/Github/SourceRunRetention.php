<?php
/**
 * Aufbewahrung der Berichte des Abgleichs mit GitHub (4.5.3), Regel `downloads.source_runs`. Die Frist steht unter Downloads → Einstellungen,
 * 0 heißt unbegrenzt.
 *
 * @package CMSv2\Core\Services\Downloads
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

use CMS\Database;
use CMS\Services\Downloads\DownloadSettings;
use CMS\Services\Retention\RetentionRule;

if (!defined('ABSPATH')) {
    exit;
}

final class SourceRunRetention
{
    public const RULE_KEY = 'downloads.source_runs';

    private const TABLE = 'downloads_source_runs';
    private const BATCH = 500;

    private function __construct()
    {
    }

    public static function rule(): RetentionRule
    {
        return new RetentionRule(
            self::RULE_KEY,
            RetentionRule::text('downloads.retention.source_runs_label', 'Berichte der GitHub-Abgleiche'),
            RetentionRule::text('downloads.retention.source_runs_description', 'Verlauf der Abgleiche je Verbindung. Verbindungen und Downloads bleiben.'),
            static fn (): int => self::days(),
            static fn (): int => self::countDue(Database::instance(), self::days()),
            static fn (): int => self::prune(Database::instance(), self::days()),
            '/admin/downloads?tab=settings',
        );
    }

    public static function days(): int
    {
        return DownloadSettings::getInstance()->int('source_run_retention_days');
    }

    public static function countDue(Database $db, int $days): int
    {
        return $days > 0 && self::isAvailable($db)
            ? (int) $db->get_var('SELECT COUNT(*) FROM ' . $db->getPrefix() . self::TABLE . ' WHERE started_at < ?', [self::cutoff($days)])
            : 0;
    }

    /** @return int gelöschte Berichte */
    public static function prune(Database $db, int $days): int
    {
        if ($days <= 0 || !self::isAvailable($db)) {
            return 0;
        }
        $deleted = 0;
        $cutoff = self::cutoff($days);
        do {
            $count = $db->execute('DELETE FROM ' . $db->getPrefix() . self::TABLE . ' WHERE started_at < ? ORDER BY id LIMIT ' . self::BATCH, [$cutoff])->rowCount();
            $deleted += $count;
        } while ($count === self::BATCH);

        return $deleted;
    }

    /** Die Tabelle fehlt, solange das Datenbank-Update aussteht. */
    private static function isAvailable(Database $db): bool
    {
        return $db->tableExists($db->getPrefix() . self::TABLE);
    }

    private static function cutoff(int $days): string
    {
        return date('Y-m-d H:i:s', (int) strtotime('-' . $days . ' days'));
    }
}
