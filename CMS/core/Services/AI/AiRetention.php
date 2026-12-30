<?php
/**
 * Aufbewahrung der KI-Protokolle und -Kontingentzähler (4.4.4).
 *
 * Die Frist aus `/admin/ai-settings` („Aufbewahrung (Tage)“) wirkte nur beim Speichern der Seite. Jetzt ist sie eine
 * Aufbewahrungsregel und läuft mit dem täglichen Cron. Mindestens 31 Tage, weil die Zähler je Monat gebraucht werden.
 *
 * @package CMSv2\Core\Services\AI
 */

declare(strict_types=1);

namespace CMS\Services\AI;

use CMS\Database;
use CMS\Services\Retention\RetentionRule;

if (!defined('ABSPATH')) {
    exit;
}

final class AiRetention
{
    public const MIN_DAYS = 31;
    public const MAX_DAYS = 3650;

    private const ACTIONS = [
        'ai.editorjs.translate.processed',
        'ai.editorjs.translate.failed',
        'ai.editorjs.seo_metadata.processed',
        'ai.editorjs.seo_metadata.failed',
        'ai.content.creator.processed',
        'ai.content.creator.failed',
        'ai.media.alt_text.processed',
        'ai.media.alt_text.failed',
        'ai.provider.healthcheck.processed',
        'ai.provider.healthcheck.failed',
    ];

    public static function rule(): RetentionRule
    {
        return new RetentionRule(
            'ai_activity',
            RetentionRule::text('retention.rule.ai_activity', 'KI-Protokoll und Kontingentzähler'),
            RetentionRule::text('retention.rule.ai_activity_desc', 'Audit-Einträge zu KI-Anfragen und Zähler je Person und Anbieter.'),
            static fn (): int => self::days(),
            static fn (): int => self::countDue(self::days()),
            static fn (): int => self::prune(self::days()),
            '/admin/ai-settings'
        );
    }

    public static function days(): int
    {
        $configuration = AiSettingsService::getInstance()->getConfiguration();

        return max(self::MIN_DAYS, min(self::MAX_DAYS, (int) ($configuration['logging']['retention_days'] ?? self::MIN_DAYS)));
    }

    public static function countDue(int $days): int
    {
        $db = Database::instance();

        return (int) $db->get_var(
            "SELECT COUNT(*) FROM {$db->getPrefix()}audit_log WHERE action IN (" . self::placeholders() . ') AND created_at < ?',
            [...self::ACTIONS, self::cutoff($days)]
        );
    }

    public static function prune(int $days): int
    {
        $db = Database::instance();
        $deleted = $db->execute(
            "DELETE FROM {$db->getPrefix()}audit_log WHERE action IN (" . self::placeholders() . ') AND created_at < ?',
            [...self::ACTIONS, self::cutoff($days)]
        )->rowCount();
        (new AiQuotaService($db))->prune($days);

        return $deleted;
    }

    private static function placeholders(): string
    {
        return implode(', ', array_fill(0, count(self::ACTIONS), '?'));
    }

    /** `audit_log.created_at` steht in der Zeitzone der Datenbanksitzung, deshalb rechnet die Datenbank-Uhr. */
    private static function cutoff(int $days): string
    {
        return (string) Database::instance()->get_var('SELECT NOW() - INTERVAL ? DAY', [max(self::MIN_DAYS, min(self::MAX_DAYS, $days))]);
    }
}
