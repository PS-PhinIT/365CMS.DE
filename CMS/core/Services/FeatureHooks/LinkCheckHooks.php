<?php
/**
 * Broken Link Checker (4.4.0, V44-15): stündlicher Lauf und Nachführen nach dem Speichern.
 *
 * @package CMSv2\Core\Services\FeatureHooks
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Logger;
use CMS\Services\Links\LinkCheckService;

if (!defined('ABSPATH')) {
    exit;
}

final class LinkCheckHooks
{
    /** Hook => [Art, gelöscht] */
    private const SOURCES = [
        'cms_after_post_save' => ['post', false],
        'cms_after_post_copy_de_to_en' => ['post', false],
        'post_deleted' => ['post', true],
        'cms_after_page_save' => ['page', false],
        'cms_after_page_copy_de_to_en' => ['page', false],
        'page_deleted' => ['page', true],
        'cms_after_content_entry_save' => ['content_entry', false],
        'content_entry_deleted' => ['content_entry', true],
        'cms_after_hub_save' => ['hub_site', false],
        'hub_deleted' => ['hub_site', true],
        'cms_after_download_save' => ['download', false],
        'cms_download_trashed' => ['download', false],
        'download_deleted' => ['download', true],
        'cms_reusable_block_saved' => ['reusable_block', false],
        'cms_reusable_block_deleted' => ['reusable_block', true],
        'cms_knowledgebase_entry_saved' => ['kb_entry', false],
        'cms_knowledgebase_entry_deleted' => ['kb_entry', true],
    ];

    public static function register(): void
    {
        \CMS\Hooks::addAction('cms_cron_hourly', static fn () => self::guard(static fn () => LinkCheckService::getInstance()->runScheduled()), 64);
        foreach (self::SOURCES as $hook => [$type, $deleted]) {
            \CMS\Hooks::addAction($hook, static fn (mixed $id = 0) => self::update($type, (int) $id, $deleted), 80);
        }
        \CMS\Hooks::addAction('cms_after_translation_save', static fn (mixed $type = '', mixed $id = 0) => self::update((string) $type, (int) $id, false), 80);
    }

    private static function update(string $type, int $id, bool $deleted): void
    {
        self::guard(static function () use ($type, $id, $deleted): void {
            if (LinkCheckService::isEnabled()) {
                $deleted ? LinkCheckService::getInstance()->removeSource($type, $id) : LinkCheckService::getInstance()->indexSource($type, $id, true);
            }
        });
    }

    /** Die Prüfung darf weder das Speichern noch den Cron aufhalten. */
    private static function guard(\Closure $run): void
    {
        try {
            $run();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('seo')->warning('Link-Prüfung übersprungen.', ['exception' => $e->getMessage()]);
        }
    }
}
