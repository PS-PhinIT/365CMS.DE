<?php
/**
 * Täglicher Lauf der Arbeitsfassungen (4.5.0): abgebrochene Veröffentlichungen abschließen, Fassungen gelöschter Inhalte entfernen.
 * Seit 4.5.1 auch für Notizen, Freigabedurchläufe und Paketeinträge, samt Resten gelöschter Konten.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\CollaborationData;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\UserDataEraser;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentDraftHooks
{
    public static function register(): void
    {
        Hooks::addAction('cms_cron_daily', static function (): void {
            try {
                ContentDraftService::getInstance()->maintain();
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('content.drafts')->warning('Arbeitsfassungen konnten nicht aufgeräumt werden.', ['exception' => $e->getMessage()]);
            }
        });
        Hooks::addAction('cms_cron_daily', static function (): void {
            self::guard('Reste gelöschter Inhalte', static fn () => CollaborationData::deleteOrphans(Database::instance()));
            self::guard('Reste gelöschter Konten', static function (): void {
                $db = Database::instance();
                UserDataEraser::eraseRemovedAccounts($db->getPdo(), $db->getPrefix(), static fn (array $release): int => CollaborationData::notifyUnscheduled($db, $release));
            });
        });
        Hooks::addAction('cms_content_type_deleted', static function (mixed $key = ''): void {
            self::guard('Freigabestufen des Inhaltstyps', static fn () => is_string($key) && $key !== '' ? ApprovalStages::forget($key) : null);
        });
        // Beim Einschalten schon eingereichte Inhalte bekommen ihren Durchlauf in Blöcken (4.5.1).
        Hooks::addAction('cms_cron_hourly', static function (): void {
            if (ApprovalStages::types() !== []) {
                self::guard('Freigabestufen eingereichter Inhalte', static fn () => ApprovalRunService::getInstance()->backfill(ApprovalRunService::BLOCK));
            }
        });
    }

    private static function guard(string $task, \Closure $run): void
    {
        try {
            $run();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('content.workflow')->warning($task . ' konnten nicht aufgeräumt werden.', ['exception' => $e->getMessage()]);
        }
    }
}
