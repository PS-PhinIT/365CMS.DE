<?php
/**
 * Notizen (4.5.1): nach jedem Speichern die Blöcke wiederfinden, im täglichen Lauf an fällige Aufgaben erinnern.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Content\Notes\ContentNoteService;
use CMS\Services\Content\Types\ContentEntryRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentNoteHooks
{
    public static function register(): void
    {
        // Nach den Folgeaktionen der Module: Der Text steht dann in der Datenbank.
        foreach (['cms_after_post_save' => 'post', 'cms_after_page_save' => 'page', 'cms_after_content_entry_save' => 'content_entry'] as $hook => $entity) {
            Hooks::addAction($hook, static function (mixed $id = 0) use ($entity): void {
                self::reconcile($entity, $id);
            }, 30);
        }
        foreach (['cms_after_translation_save', 'cms_content_draft_saved', 'cms_content_draft_deleted', 'cms_content_draft_published'] as $hook) {
            Hooks::addAction($hook, static function (mixed $entity = '', mixed $id = 0): void {
                self::reconcile($entity, $id);
            }, 30);
        }
        Hooks::addAction('cms_cron_daily', static function (): void {
            self::guard('Erinnerungen an fällige Aufgaben', static fn () => ContentNoteService::getInstance()->remindDue());
        });
    }

    private static function reconcile(mixed $entity, mixed $id): void
    {
        $id = is_numeric($id) ? (int) $id : 0;
        if ($id <= 0 || !in_array($entity, ['post', 'page', 'content_entry'], true) || get_option(ContentNoteService::USED_OPTION, '') !== '1') {
            return;
        }
        self::guard('Zuordnung der Notizen', static function () use ($entity, $id): void {
            $type = $entity === 'content_entry' ? ContentEntryRepository::getInstance()->knownTypeOf($id)?->key : $entity;
            if ($type !== null) {
                ContentNoteService::getInstance()->reconcile($type, $id, self::shownBlocks());
            }
        });
    }

    /** Angaben des Editors, der gerade speichert (`js/admin-content-notes.js`): „Notiz:Kennung“ je Sprache. @return array<int, string> */
    private static function shownBlocks(): array
    {
        $shown = [];
        foreach ($_POST as $name => $value) {
            if (str_starts_with((string) $name, 'content_note_blocks_') && is_string($value)) {
                preg_match_all('/(?:^|,)([1-9][0-9]{0,9}):([A-Za-z0-9_-]{6,32})(?=,|$)/D', $value, $pairs);
                $shown += array_combine(array_map(intval(...), $pairs[1]), $pairs[2]);
            }
        }

        return $shown;
    }

    private static function guard(string $task, \Closure $run): void
    {
        try {
            $run();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('content.notes')->warning($task . ' fehlgeschlagen.', ['exception' => $e::class]);
        }
    }
}
