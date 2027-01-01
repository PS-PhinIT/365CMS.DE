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
    private const TABLES = ['post' => 'posts', 'page' => 'pages', 'content_entry' => 'content_entries', ReusableBlockService::CONTENT_TYPE => 'reusable_blocks', 'download' => 'downloads_items'];
    /** Spalten mit Blöcken, wo sie nicht wie bei den übrigen Arten heißen */
    private const COLUMNS = ['download' => ['description']];
    private const DEFAULT_COLUMNS = ['content', 'content_en'];
    /** Bis 4.4 fehlten im Nutzungsindex Vorlagen, die ein Inhalt in alter Schreibweise einbindet, bis 4.5.0 die in Downloads. */
    private const INDEX_OPTION = 'reusable_block_usage_rebuilt';
    private const INDEX_REVISION = '4.5.1';
    /** Stand eines Index, dem nur noch die Arten ab der genannten fehlen */
    private const INDEX_UPGRADES = ['4.5.0' => 'download'];
    /** Inhalte je Schritt: Ihre Texte liegen gleichzeitig im Speicher. */
    private const INDEX_PORTION = 100;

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

        // 4.5.1: Downloads, deren Sprachfassungen und Arbeitsfassungen.
        foreach (['cms_after_download_save', 'cms_download_trashed'] as $hook) {
            Hooks::addAction($hook, static function (mixed $id = 0): void {
                self::sync('download', (int) $id);
            }, 30);
        }
        Hooks::addAction('download_deleted', static function (mixed $id = 0): void {
            self::guard(static fn () => ReusableBlockService::getInstance()->removeUsage('download', (int) $id));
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
     * Baut den Nutzungsindex nach dem Update einmal neu auf (4.5.0): im täglichen Lauf, spätestens bevor die Freigabepflicht oder „Verwendet
     * in“ sich auf ihn verlässt. Die Option merkt sich nach jeder Portion Art und letzte Nummer; ein abgebrochener Lauf macht dort weiter.
     */
    public static function ensureIndexed(): void
    {
        $state = function_exists('get_option') ? (string) get_option(self::INDEX_OPTION, '') : self::INDEX_REVISION;
        if ($state === self::INDEX_REVISION) {
            return;
        }
        [$current, $last] = explode(':', self::INDEX_UPGRADES[$state] ?? $state) + ['', '0'];
        $types = array_keys(self::TABLES);
        foreach (array_slice($types, (int) array_search($current, $types, true)) as $type) {
            $last = $type === $current ? (int) $last : 0;
            while (($ids = self::idsWithBlocks($type, $last)) !== []) {
                try {
                    self::index($type, $ids);
                } catch (\PDOException) {
                    // Ein zweiter Aufruf hat dieselben Zeilen gerade angelegt; jetzt sind sie bekannt.
                    self::index($type, $ids);
                }
                $last = max($ids);
                update_option(self::INDEX_OPTION, $type . ':' . $last);
            }
        }
        update_option(self::INDEX_OPTION, self::INDEX_REVISION);
    }

    /** @return list<int> die nächsten Inhalte ab einer Nummer, in denen irgendwo eine Vorlage steht */
    private static function idsWithBlocks(string $type, int $after): array
    {
        $db = Database::instance();
        $uses = '%' . ReusableBlockService::BLOCK_TYPE . '%';
        $limit = self::INDEX_PORTION;
        $columns = self::COLUMNS[$type] ?? self::DEFAULT_COLUMNS;
        $table = $db->getPrefix() . self::TABLES[$type];
        // Fehlt die Tabelle eines Moduls, gibt es dort nichts zu suchen.
        if (isset(self::COLUMNS[$type]) && !$db->tableExists($table)) {
            return [];
        }
        $ids = $db->get_col("SELECT id FROM {$table} WHERE id > ? AND (" . implode(' OR ', array_map(static fn (string $column): string => $column . ' LIKE ?', $columns)) . ") ORDER BY id LIMIT {$limit}", [$after, ...array_fill(0, count($columns), $uses)]) ?: [];
        foreach ($type !== ReusableBlockService::CONTENT_TYPE ? ['content_translations' => 'content_json', 'content_drafts' => 'fields_json'] : [] as $side => $column) {
            if ($db->tableExists($db->getPrefix() . $side)) {
                array_push($ids, ...$db->get_col("SELECT DISTINCT entity_id FROM {$db->getPrefix()}{$side} WHERE entity_type = ? AND entity_id > ? AND {$column} LIKE ? ORDER BY entity_id LIMIT {$limit}", [$type, $after, $uses]) ?: []);
            }
        }
        $ids = array_values(array_unique(array_map(intval(...), $ids)));
        sort($ids);

        return array_slice($ids, 0, $limit);
    }

    private static function sync(string $type, int $id): void
    {
        self::guard(static fn () => $id > 0 ? self::index($type, [$id]) : null);
    }

    /** @param list<int> $ids */
    private static function index(string $type, array $ids): void
    {
        $db = Database::instance();
        $service = ReusableBlockService::getInstance();
        $texts = [];
        foreach ($db->get_results('SELECT id, ' . implode(', ', self::COLUMNS[$type] ?? self::DEFAULT_COLUMNS) . ' FROM ' . $db->getPrefix() . self::TABLES[$type] . ' WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', $ids) ?: [] as $row) {
            $texts[(int) $row->id] = array_map(strval(...), array_slice(array_values((array) $row), 1));
        }
        foreach (array_diff($ids, array_keys($texts)) as $gone) {
            $service->removeUsage($type, $gone);
        }
        if ($type !== ReusableBlockService::CONTENT_TYPE) {
            $drafts = ContentDraftRepository::available($db) ? new ContentDraftRepository($db) : null;
            foreach ([$db->tableExists($db->getPrefix() . 'content_translations') ? TranslationRepository::getInstance()->textsOf($type, array_keys($texts)) : [], $drafts?->textsOf($type, array_keys($texts)) ?? []] as $more) {
                foreach ($more as $id => $list) {
                    array_push($texts[$id], ...$list);
                }
            }
        }
        $service->syncUsages($type, $texts);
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
