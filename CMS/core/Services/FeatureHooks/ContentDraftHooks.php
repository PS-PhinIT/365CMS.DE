<?php
/**
 * Täglicher Lauf der Arbeitsfassungen (4.5.0): abgebrochene Veröffentlichungen abschließen, Fassungen gelöschter Inhalte entfernen.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Content\Drafts\ContentDraftService;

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
    }
}
