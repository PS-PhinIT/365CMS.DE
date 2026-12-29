<?php
/**
 * Hooks der Sprachfassungen (4.4.0, V44-02): Spiegel der deutschen und englischen Spalten nach dem Speichern, stündliches
 * Nachholen und Aufräumen nach dem endgültigen Löschen.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Content\Translation\TranslationMirror;
use CMS\Services\Content\Translation\TranslationRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class TranslationHooks
{
    public static function register(): void
    {
        $saved = [
            'cms_after_post_save' => 'post', 'cms_after_post_copy_de_to_en' => 'post',
            'cms_after_page_save' => 'page', 'cms_after_page_copy_de_to_en' => 'page',
            'cms_after_content_entry_save' => 'content_entry',
        ];
        // Nach dem Abgleich des Übersetzungsstatus (Priorität 80), damit der Spiegel dessen Stand der Quelle übernimmt.
        foreach ($saved as $hook => $type) {
            Hooks::addAction($hook, static function (mixed $id = 0) use ($type): void {
                self::guard('Spiegel', static fn () => TranslationMirror::getInstance()->sync($type, (int) $id));
            }, 85);
        }
        foreach (['post_deleted' => 'post', 'page_deleted' => 'page', 'content_entry_deleted' => 'content_entry',
            'download_deleted' => 'download', 'cms_knowledgebase_entry_deleted' => 'kb_entry'] as $hook => $type) {
            Hooks::addAction($hook, static function (mixed $id = 0) use ($type): void {
                self::guard('Aufräumen', static fn () => TranslationRepository::getInstance()->deleteEntity($type, (int) $id));
            }, 85);
        }
        Hooks::addAction('cms_cron_hourly', static function (): void {
            self::guard('Nachholen', static fn () => TranslationMirror::getInstance()->catchUp());
        }, 45);
    }

    private static function guard(string $operation, callable $run): void
    {
        try {
            $run();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('translations')->warning('Sprachfassungen: ' . $operation . ' fehlgeschlagen.', ['exception' => $e->getMessage()]);
        }
    }
}
