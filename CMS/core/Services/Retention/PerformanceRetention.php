<?php
declare(strict_types=1);

namespace CMS\Services\Retention;

use CMS\CacheManager;
use CMS\Database;
use CMS\Services\OptionStore;
use CMS\Services\RevisionMaintenanceService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Aufbewahrungsregeln „Revisionen“ und „Abgelaufener Cache“ (4.4.0, V44-08), ab Werk aus. Einstellbar unter Performance →
 * Datenbank-Wartung; der tägliche Lauf führt sie wie alle Regeln aus.
 */
final class PerformanceRetention
{
    public const REVISIONS_OPTION = 'perf_retention_revisions';
    public const CACHE_OPTION = 'perf_retention_cache';
    public const SETTINGS_URL = '/admin/performance-database';

    /** Revisionen, die je Inhalt bleiben; 0 = aus. */
    public static function keepRevisions(): int
    {
        $keep = (int) OptionStore::getInstance()->get(self::REVISIONS_OPTION, '0');

        return in_array($keep, RevisionMaintenanceService::KEEP_OPTIONS, true) ? $keep : 0;
    }

    /** @return list<RetentionRule> */
    public static function rules(): array
    {
        return [
            new RetentionRule(
                'revisions',
                RetentionRule::text('retention.rule.revisions', 'Revisionen'),
                RetentionRule::text('retention.rule.revisions_desc', 'Ältere Fassungen von Beiträgen, Seiten und Einträgen eigener Inhaltstypen; die neuesten bleiben.'),
                static fn (): int => self::keepRevisions(),
                static fn (): int => (new RevisionMaintenanceService(Database::instance()))->counts()['removable'][self::keepRevisions()] ?? 0,
                static fn (): int => (new RevisionMaintenanceService(Database::instance()))->prune(self::keepRevisions()),
                self::SETTINGS_URL,
                RetentionRule::ACTION_DELETE,
                static fn (): string => sprintf(RetentionRule::text('retention.keep_latest', 'die neuesten %d je Inhalt'), self::keepRevisions()),
            ),
            new RetentionRule(
                'cache_files',
                RetentionRule::text('retention.rule.cache_files', 'Abgelaufener Cache'),
                RetentionRule::text('retention.rule.cache_files_desc', 'Cache-Dateien, deren Laufzeit seit mindestens einem Tag vorbei ist. Gültige Einträge bleiben.'),
                static fn (): int => OptionStore::getInstance()->get(self::CACHE_OPTION, '0') === '1' ? 1 : 0,
                static fn (): int => CacheManager::instance()->pruneExpired(86400, true),
                static fn (): int => CacheManager::instance()->pruneExpired(86400),
                self::SETTINGS_URL,
            ),
        ];
    }
}
