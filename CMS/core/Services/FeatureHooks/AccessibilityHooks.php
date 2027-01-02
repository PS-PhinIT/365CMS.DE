<?php
/**
 * Prüfer für Barrierefreiheit (4.5.4, V50-13): täglicher Durchgang im stündlichen Cron und Prüfung nach dem Speichern.
 *
 * Gespeicherte Inhalte werden gesammelt und am Ende der Anfrage einmal geprüft. Die Website selbst fragt hier nichts ab.
 *
 * @package CMSv2\Core\Services\FeatureHooks
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Accessibility\AccessibilityReportService;
use CMS\Services\Content\ContentWorkflow;

if (!defined('ABSPATH')) {
    exit;
}

final class AccessibilityHooks
{
    /** Nach der Link-Prüfung (58), vor den Medienaufgaben (ab 60). */
    public const CRON_PRIORITY = 59;

    private const SAVED = [
        'cms_after_post_save' => 'post',
        'cms_after_post_copy_de_to_en' => 'post',
        'cms_after_page_save' => 'page',
        'cms_after_page_copy_de_to_en' => 'page',
        'cms_after_content_entry_save' => 'content_entry',
        'cms_reusable_block_saved' => 'reusable_block',
        'cms_after_download_save' => 'download',
        'cms_download_trashed' => 'download',
        'cms_knowledgebase_entry_saved' => 'kb_entry',
        'cms_knowledgebase_entry_trashed' => 'kb_entry',
    ];

    private const DELETED = [
        'post_deleted' => 'post',
        'page_deleted' => 'page',
        'content_entry_deleted' => 'content_entry',
        'cms_reusable_block_deleted' => 'reusable_block',
        'download_deleted' => 'download',
        'cms_knowledgebase_entry_deleted' => 'kb_entry',
    ];

    /** Mehr Inhalte je Anfrage (Import, Sammelaktionen) übernimmt der nächste Durchgang. */
    private const MAX_PER_REQUEST = 20;
    private const SECONDS_PER_REQUEST = 4.0;

    /** @var array<string, array{string, int}> */
    private static array $queue = [];
    private static bool $scheduled = false;

    public static function register(): void
    {
        Hooks::addAction('cms_cron_hourly', static function (): void {
            self::flush();
            self::guard(static fn () => AccessibilityReportService::getInstance()->runScheduled(), ['cron' => 'hourly']);
        }, self::CRON_PRIORITY);
        foreach (self::SAVED as $hook => $type) {
            Hooks::addAction($hook, static fn (mixed $id = 0) => self::later($type, (int) $id), 85);
        }
        foreach (self::DELETED as $hook => $type) {
            Hooks::addAction($hook, static function (mixed $id = 0) use ($type): void {
                unset(self::$queue[$type . ':' . (int) $id]);
                self::guard(static fn () => AccessibilityReportService::getInstance()->removeSource($type, (int) $id), ['type' => $type, 'id' => (int) $id]);
            }, 85);
        }
        Hooks::addAction('cms_after_translation_save', static fn (mixed $type = '', mixed $id = 0) => self::later((string) $type, (int) $id), 85);
        Hooks::addAction('cms_content_status_changed', static fn (mixed $type = '', mixed $id = 0) => self::later(ContentWorkflow::draftEntity((string) $type), (int) $id), 85);
    }

    /** Gesammelte Inhalte jetzt prüfen; sonst geschieht das am Ende der Anfrage. */
    public static function flush(): void
    {
        [$queue, self::$queue] = [self::$queue, []];
        $deadline = microtime(true) + self::SECONDS_PER_REQUEST;
        foreach (array_slice($queue, 0, self::MAX_PER_REQUEST) as [$type, $id]) {
            if (microtime(true) >= $deadline) {
                return;
            }
            self::guard(static function () use ($type, $id): void {
                if (AccessibilityReportService::isEnabled()) {
                    AccessibilityReportService::getInstance()->checkSource($type, $id);
                }
            }, ['type' => $type, 'id' => $id]);
        }
    }

    private static function later(string $type, int $id): void
    {
        if ($id <= 0 || !isset(AccessibilityReportService::TYPES[$type])) {
            return;
        }
        self::$queue[$type . ':' . $id] = [$type, $id];
        if (!self::$scheduled) {
            self::$scheduled = true;
            register_shutdown_function(static function (): void {
                self::$scheduled = false;
                self::flush();
            });
        }
    }

    /**
     * Die Prüfung darf weder das Speichern noch den Cron aufhalten.
     *
     * @param array<string, int|string> $context welcher Inhalt betroffen ist
     */
    private static function guard(\Closure $run, array $context): void
    {
        try {
            $run();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('accessibility')->warning('Prüfung auf Barrieren übersprungen.', $context + ['exception' => $e->getMessage()]);
        }
    }
}
