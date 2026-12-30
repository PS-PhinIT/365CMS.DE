<?php
/**
 * Verwaltete API (4.4.0, V44-04): Löschfrist der Nutzungszahlen und Bezug zu gelöschten Konten.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Hooks;
use CMS\Logger;
use CMS\Services\DataRetentionService;
use CMS\Services\PublicApi\ApiClientService;
use CMS\Services\Retention\RetentionRule;

if (!defined('ABSPATH')) {
    exit;
}

final class PublicApiHooks
{
    public const RETENTION_RULE = 'api.usage';

    public static function register(): void
    {
        Hooks::addAction(DataRetentionService::REGISTER_ACTION, [self::class, 'registerRetentionRule'], 20);
        foreach (['dsgvo_delete_data', 'cms_user_deleted'] as $hook) {
            Hooks::addAction($hook, static function (mixed $userId = 0): void {
                try {
                    ApiClientService::getInstance()->forgetUser(is_numeric($userId) ? (int) $userId : 0);
                } catch (\Throwable $e) {
                    Logger::instance()->withChannel('api')->warning('Bezug der API-Integrationen zu einem gelöschten Konto nicht entfernt.', ['exception' => $e::class]);
                }
            });
        }
    }

    public static function registerRetentionRule(): void
    {
        DataRetentionService::registerRule(new RetentionRule(
            self::RETENTION_RULE,
            RetentionRule::text('retention.rule.' . self::RETENTION_RULE, 'Nutzung der API-Integrationen'),
            RetentionRule::text('retention.rule.' . self::RETENTION_RULE . '_desc', 'Anfragen je Integration und Tag nach 365 Tagen löschen. IP-Adressen stehen dort nicht.'),
            static fn (): int => ApiClientService::USAGE_DAYS,
            static fn (): int => ApiClientService::getInstance()->countPurgeableUsage(),
            static fn (): int => ApiClientService::getInstance()->purgeUsage(),
            '/admin/api-integrations',
        ));
    }
}
