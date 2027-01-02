<?php
/**
 * Hooks der eigenen Inhaltstypen (4.4.0, V44-01): Anbindung an Papierkorb, Suche, Austausch, Sitemap, Freigabe, Medienindex
 * und die öffentlichen Adressen. Die beteiligten Dienste kennen nur ihre Provider, nicht die Tabelle der Einträge.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\CacheManager;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Access\AccessNotice;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Types\ContentEntryController;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Access\ContentRuleRepository;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeDefinition;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\Content\Types\EntrySitemapProvider;
use CMS\Services\ContentTypes\ContentTypeRegistry;
use CMS\Services\Exchange\ContentEntryExchangeProvider;
use CMS\Services\Exchange\ContentTypeExchangeProvider;
use CMS\Services\Media\MediaUsageIndex;
use CMS\Services\Media\Usage\ContentTableReferenceExtractor;
use CMS\Services\Search\EntrySearchProvider;
use CMS\Services\Search\SearchIndexService;
use CMS\Services\Trash\EntryTrashProvider;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentTypeHooks
{
    public static function register(): void
    {
        // Nach Kern und Plugins (Standard 10): Bei gleichem Schlüssel behält deren Provider den Vorrang.
        Hooks::addAction(ContentTypeRegistry::REGISTER_ACTION, static function (ContentTypeRegistry $registry): void {
            $registry->register(new ContentTypeExchangeProvider());
            $registry->register(new ContentEntryExchangeProvider());
            foreach (ContentTypeRepository::getInstance()->all() as $type) {
                self::registerProviders($registry, $type);
            }
        }, 99);

        Hooks::addAction(ContentWorkflow::REGISTER_TYPES_ACTION, static function (): void {
            foreach (ContentTypeRepository::getInstance()->all() as $type) {
                self::registerWorkflow($type);
            }
        });

        Hooks::addAction(MediaUsageIndex::REGISTER_ACTION, static function (mixed $index = null): void {
            if ($index instanceof MediaUsageIndex && ContentTypeRepository::getInstance()->all() !== []) {
                $index->register(ContentTableReferenceExtractor::entries());
            }
        });

        // Vor den Beitragsrouten (die bei freier Permalinkstruktur jeden zweiteiligen Pfad annehmen).
        Hooks::addAction('register_routes', static function (mixed $router = null): void {
            if ($router instanceof \CMS\Router) {
                self::guard('Adressen anmelden', static fn () => ContentEntryController::instance()->registerRoutes($router));
            }
        }, 40);
        Hooks::addAction('head', [ContentEntryController::class, 'printStyles'], 10);
        Hooks::addAction('head', [AccessNotice::class, 'printStyles'], 10);

        // Speichern, Freigabe, Import und Wiederherstellen laufen alle über diesen Hook.
        Hooks::addAction(ContentEntryService::SAVE_HOOK, static function (mixed $id = 0): void {
            self::guard('Suchindex', static function () use ($id): void {
                $type = ContentEntryRepository::getInstance()->typeOf((int) $id);
                if ($type !== null) {
                    SearchIndexService::getInstance()->refresh($type->key, (int) $id);
                }
            });
            self::guard('Weiterleitungen', static function () use ($id): void {
                $type = ContentEntryRepository::getInstance()->typeOf((int) $id);
                if ($type !== null) {
                    ContentEntryService::getInstance()->releasePaths($type, (int) $id);
                }
            });
            self::clearPageCache();
        }, 60);
        Hooks::addAction(ContentEntryService::DELETED_HOOK, static function (mixed $id = 0): void {
            self::guard('Suchindex', static function () use ($id): void {
                // Die Zeile ist schon weg; die ID gibt es nur bei einem der Typen.
                foreach (ContentTypeRepository::getInstance()->all() as $type) {
                    SearchIndexService::getInstance()->remove($type->key, (int) $id);
                }
            });
            self::clearPageCache();
        }, 60);

        Hooks::addAction('cms_content_type_saved', static function (mixed $key = ''): void {
            $type = is_string($key) ? ContentTypeRepository::getInstance()->byKey($key) : null;
            if ($type === null) {
                return;
            }
            self::registerWorkflow($type);
            self::guard('Suchindex des Typs', static function () use ($type): void {
                $registry = ContentTypeRegistry::getInstance();
                // Die Anmeldung kann schon gelaufen sein (Import): mit der neuen Definition wiederholen.
                self::unregisterProviders($registry, $type->key);
                self::registerProviders($registry, $type);
                $index = SearchIndexService::getInstance();
                $type->active && $type->searchable ? $index->buildMissing($type->key) : $index->dropType($type->key);
            });
        }, 60);
        Hooks::addAction('cms_content_type_deleted', static function (mixed $key = ''): void {
            if (!is_string($key) || preg_match(ContentTypeDefinition::KEY_PATTERN, $key) !== 1) {
                return;
            }
            self::guard('Suchindex des Typs', static fn () => SearchIndexService::getInstance()->dropType($key));
            self::unregisterProviders(ContentTypeRegistry::getInstance(), $key);
            // Rechte mit entfernen: Ein später neu angelegter Typ mit demselben Schlüssel soll keine alten Freigaben erben.
            self::guard('Rechte des Typs', static function () use ($key): void {
                $db = Database::instance();
                $db->execute("DELETE FROM {$db->getPrefix()}role_permissions WHERE capability IN (?, ?)", ['edit_content_' . $key, 'manage_content_' . $key]);
            });
            self::guard('Bereichsregeln des Typs', static fn () => ContentRuleRepository::getInstance()->deleteType($key));
        }, 60);
    }

    private static function registerProviders(ContentTypeRegistry $registry, ContentTypeDefinition $type): void
    {
        // Papierkorb auch für inaktive Typen, damit Aufbewahrungsfrist und Wiederherstellen weiter gelten.
        $registry->register(new EntryTrashProvider($type));
        if ($type->active && $type->searchable) {
            $registry->register(new EntrySearchProvider($type));
        }
        if ($type->active && $type->inSitemap) {
            $registry->register(new EntrySitemapProvider($type));
        }
    }

    private static function unregisterProviders(ContentTypeRegistry $registry, string $key): void
    {
        $registry->unregister($key, [EntryTrashProvider::class, EntrySearchProvider::class, EntrySitemapProvider::class]);
    }

    private static function registerWorkflow(ContentTypeDefinition $type): void
    {
        ContentWorkflow::registerType($type->key, [
            'table' => 'content_entries',
            'capability' => $type->manageCapability(),
            'save_hook' => ContentEntryService::SAVE_HOOK,
            'edit_url' => '/admin/content-entries?action=edit&id=',
            'label' => $type->singular,
            'scope' => 'content_type_id = ' . $type->id,
        ]);
    }

    /** Übersicht und Einzelansicht zeigen jede Änderung sofort, auch nach Freigabe, Papierkorb und Import. */
    private static function clearPageCache(): void
    {
        self::guard('Seiten-Cache', static function (): void {
            $db = Database::instance();
            if ((string) ($db->get_var("SELECT option_value FROM {$db->getPrefix()}settings WHERE option_name = 'perf_auto_clear_content_cache' LIMIT 1") ?? '1') !== '0') {
                CacheManager::instance()->clear();
            }
        });
    }

    private static function guard(string $task, \Closure $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('content.types')->warning('Eigene Inhaltstypen: ' . $task . ' fehlgeschlagen.', ['exception' => $e->getMessage()]);
        }
    }
}
