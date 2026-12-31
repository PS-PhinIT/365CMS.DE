<?php
/**
 * Hooks der wiederverwendbaren Editor.js-Blöcke (4.1.0, Bereich 3b): Block `reusableBlock` registrieren (Editor,
 * Sanitizer, Renderer), Nutzungsindex beim Speichern und Löschen von Beiträgen und Seiten pflegen und den
 * Verwendungsnachweis der Medien um die Blöcke erweitern.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Content\Drafts\ContentDraftRepository;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\EditorJs\EditorJsBlockRegistry;
use CMS\Services\Media\MediaUsageIndex;
use CMS\Services\ReusableBlocks\ReusableBlock;
use CMS\Services\ReusableBlocks\ReusableBlockMediaExtractor;
use CMS\Services\ReusableBlocks\ReusableBlockService;

if (!defined('ABSPATH')) {
    exit;
}

final class ReusableBlockHooks
{
    private const TABLES = ['post' => 'posts', 'page' => 'pages', 'content_entry' => 'content_entries'];
    /** Bis 4.4 fehlten im Nutzungsindex Vorlagen, die ein Inhalt in alter Schreibweise einbindet. */
    private const INDEX_OPTION = 'reusable_block_usage_rebuilt';
    private const INDEX_REVISION = '4.5.0';

    public static function register(): void
    {
        EditorJsBlockRegistry::register(
            ReusableBlock::TYPE,
            'Vorlagen',
            ReusableBlock::SCRIPT,
            [ReusableBlock::class, 'sanitize'],
            [ReusableBlock::class, 'render']
        );

        // Suche: Text der Vorlage statt des bloßen Verweises indizieren.
        \CMS\Services\SiteSearchService::registerBlockTextResolver(
            ReusableBlock::TYPE,
            static fn (array $data, string $locale): string => ReusableBlockService::getInstance()->searchContent($data, $locale)
        );

        // Nach den eigenen Folgeaktionen der Module (Priorität 30): Inhalte aus der Datenbank lesen, nicht aus dem Formular.
        Hooks::addAction('cms_after_post_save', static function (mixed $id = 0): void {
            self::sync('post', (int) $id);
        }, 30);
        Hooks::addAction('cms_after_page_save', static function (mixed $id = 0): void {
            self::sync('page', (int) $id);
        }, 30);
        Hooks::addAction('cms_after_content_entry_save', static function (mixed $id = 0): void {
            self::sync('content_entry', (int) $id);
        }, 30);
        Hooks::addAction('cms_after_translation_save', static function (mixed $type = '', mixed $id = 0): void {
            if (isset(self::TABLES[$type])) {
                self::sync($type, (int) $id);
            }
        }, 30);
        // 4.5.0: Eine Vorlage, die nur in einer Arbeitsfassung vorkommt, ist in Gebrauch.
        foreach (['cms_content_draft_saved', 'cms_content_draft_deleted', 'cms_content_draft_published'] as $hook) {
            Hooks::addAction($hook, static function (mixed $type = '', mixed $id = 0): void {
                if (isset(self::TABLES[$type])) {
                    self::sync($type, (int) $id);
                }
            }, 30);
        }
        Hooks::addAction('post_deleted', static function (mixed $id = 0): void {
            self::guard(static fn () => ReusableBlockService::getInstance()->removeUsage('post', (int) $id));
        });
        Hooks::addAction('page_deleted', static function (mixed $id = 0): void {
            self::guard(static fn () => ReusableBlockService::getInstance()->removeUsage('page', (int) $id));
        });

        Hooks::addAction('content_entry_deleted', static function (mixed $id = 0): void {
            self::guard(static fn () => ReusableBlockService::getInstance()->removeUsage('content_entry', (int) $id));
        });

        Hooks::addAction('cms_cron_daily', static function (): void {
            self::guard(self::ensureIndexed(...));
        });

        Hooks::addAction(MediaUsageIndex::REGISTER_ACTION, static function (mixed $index = null): void {
            if ($index instanceof MediaUsageIndex) {
                $index->register(new ReusableBlockMediaExtractor());
            }
        });
    }

    /**
     * Baut den Nutzungsindex nach dem Update einmal neu auf (4.5.0): im täglichen Lauf, spätestens bevor die Freigabepflicht sich auf ihn
     * verlässt. Bricht es ab, beginnt der nächste Aufruf von vorn.
     */
    public static function ensureIndexed(): void
    {
        if (!function_exists('get_option') || (string) get_option(self::INDEX_OPTION, '') === self::INDEX_REVISION) {
            return;
        }
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $uses = '%' . ReusableBlockService::BLOCK_TYPE . '%';
        foreach (self::TABLES as $type => $table) {
            $queries = ["SELECT id FROM {$prefix}{$table} WHERE content LIKE ? OR content_en LIKE ?" => [$uses, $uses]];
            foreach (['content_translations' => 'content_json', 'content_drafts' => 'fields_json'] as $side => $column) {
                if ($db->tableExists($prefix . $side)) {
                    $queries["SELECT DISTINCT entity_id FROM {$prefix}{$side} WHERE entity_type = ? AND {$column} LIKE ?"] = [$type, $uses];
                }
            }
            $ids = array_map(static fn (string $query): array => array_map(intval(...), $db->get_col($query, $queries[$query]) ?: []), array_keys($queries));
            foreach (array_unique(array_merge(...$ids)) as $id) {
                self::index($type, $id);
            }
        }
        foreach ($db->get_results("SELECT id, content, content_en FROM {$prefix}reusable_blocks WHERE content LIKE ? OR content_en LIKE ?", [$uses, $uses]) ?: [] as $row) {
            ReusableBlockService::getInstance()->syncUsage(ReusableBlockService::CONTENT_TYPE, (int) $row->id, [(string) $row->content, (string) ($row->content_en ?? '')]);
        }
        update_option(self::INDEX_OPTION, self::INDEX_REVISION);
    }

    private static function sync(string $type, int $id): void
    {
        self::guard(static fn () => self::index($type, $id));
    }

    private static function index(string $type, int $id): void
    {
        if ($id <= 0) {
            return;
        }
        $db = Database::instance();
        $row = $db->get_row(
            'SELECT content, content_en FROM ' . $db->getPrefix() . self::TABLES[$type] . ' WHERE id = ? LIMIT 1',
            [$id]
        );
        if ($row === null) {
            ReusableBlockService::getInstance()->removeUsage($type, $id);

            return;
        }
        ReusableBlockService::getInstance()->syncUsage($type, $id, [
            (string) ($row->content ?? ''), (string) ($row->content_en ?? ''), ...TranslationRepository::getInstance()->texts($type, $id),
            ...(ContentDraftRepository::available($db) ? (new ContentDraftRepository($db))->texts($type, $id) : []),
        ]);
    }

    private static function guard(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('content.reusable_blocks')->warning('Nutzungsindex der Blöcke konnte nicht aktualisiert werden.', [
                'exception' => $e->getMessage(),
            ]);
        }
    }
}
