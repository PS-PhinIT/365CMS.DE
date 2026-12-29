<?php
/**
 * Offsite-Backups (4.1.0, Bereich 4a): nach jedem erfolgreichen Backup kopieren (`cms_backup_created`), täglich
 * fehlgeschlagene Uploads nachholen und die Aufbewahrung anwenden. Seit 4.4.0 stündlich der Zeitplan der Sicherungen.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Backup\BackupScheduleService;
use CMS\Services\Backup\OffsiteBackupService;

if (!defined('ABSPATH')) {
    exit;
}

final class BackupOffsiteHooks
{
    public static function register(): void
    {
        Hooks::addAction('cms_backup_created', static function (mixed $backupName = ''): void {
            self::guard(static fn () => OffsiteBackupService::getInstance()->handleBackupCreated((string) $backupName));
        });
        Hooks::addAction('cms_cron_daily', static function (): void {
            self::guard(static fn () => OffsiteBackupService::getInstance()->retryPending());
        });
        // Zuletzt: Eine große Sicherung darf die übrigen stündlichen Aufgaben nicht aufhalten.
        Hooks::addAction('cms_cron_hourly', static function (): void {
            self::guard(static fn () => BackupScheduleService::getInstance()->runDue());
        }, 90);
    }

    private static function guard(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('backup.offsite')->warning('Backup: Folgeaktion fehlgeschlagen.', ['exception' => $e->getMessage()]);
        }
    }
}
