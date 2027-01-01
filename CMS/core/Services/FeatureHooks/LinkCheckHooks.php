<?php
/**
 * Broken Link Checker (4.4.0, V44-15): stündlicher Lauf und Nachführen nach dem Speichern.
 *
 * Inhalte mit einem Datensatz je Speichern werden sofort neu erfasst. Alles, was in einer Anfrage mehrfach oder in Gruppen
 * geschrieben wird (Menüs, Weiterleitungen, Theme-Einstellungen …), sammelt `later()` und erfasst es einmal am Ende der Anfrage (4.5.1).
 *
 * @package CMSv2\Core\Services\FeatureHooks
 */

declare(strict_types=1);

namespace CMS\Services\FeatureHooks;

use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Links\LinkCheckService;
use CMS\Services\Links\LinkSources;

if (!defined('ABSPATH')) {
    exit;
}

final class LinkCheckHooks
{
    /** Vor den Medienaufgaben (ab 60): Bricht dort ein zu großes Bild den Prozess ab, ist die Prüfung schon gelaufen. */
    public const CRON_PRIORITY = 58;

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
        'cms_after_site_table_save' => ['site_table', false],
        'cms_site_table_deleted' => ['site_table', true],
        'cms_after_download_save' => ['download', false],
        'cms_download_trashed' => ['download', false],
        'download_deleted' => ['download', true],
        'cms_reusable_block_saved' => ['reusable_block', false],
        'cms_reusable_block_deleted' => ['reusable_block', true],
        'cms_knowledgebase_entry_saved' => ['kb_entry', false],
        'cms_knowledgebase_entry_trashed' => ['kb_entry', false],
        'cms_knowledgebase_entry_deleted' => ['kb_entry', true],
        'cms_after_form_save' => ['form', false],
        'cms_form_deleted' => ['form', true],
    ];

    /** Hook => Arten, deren Datensätze am Ende der Anfrage alle neu erfasst werden */
    private const WHOLE_TYPES = [
        // Ein Menü bekommt bei jedem Speichern neue Zeilen-IDs.
        'cms_menu_items_changed' => ['menu_item'],
        'cms_landing_changed' => ['landing_section'],
        'cms_theme_customizer_saved' => ['theme_setting'],
        // Neue Vorlagen ändern auch Hub-Sites, die deren Vorgaben übernommen haben.
        'cms_hub_templates_saved' => ['hub_template', 'hub_site'],
        // Welche Vorlagen zählen, hängt davon ab, welche Hub-Sites sie verwenden.
        'cms_after_hub_save' => ['hub_template'],
        'hub_deleted' => ['hub_template'],
    ];

    /** Diese Arten enthalten nur Links und sind selbst kein Ziel. */
    private const NO_TARGET = ['site_table', 'reusable_block', 'menu_item', 'landing_section', 'theme_setting', 'hub_template'];

    /** Was sonst noch ändert, welche Adressen es gibt. */
    private const TARGET_HOOKS = ['cms_content_type_saved', 'cms_content_type_deleted', 'plugin_activated', 'plugin_deactivated', 'cms_download_page_changed'];

    /** So viele Datensätze einer Art erfasst eine Anfrage; mehr (z. B. ein CSV-Import) übernimmt der tägliche Durchgang. */
    private const MAX_PER_REQUEST = 300;
    private const SECONDS_PER_REQUEST = 8.0;

    /** @var array<string, array<int, true>|true> Art => IDs oder true für alle */
    private static array $queue = [];
    private static bool $targetsChanged = false;
    private static bool $scheduled = false;

    public static function register(): void
    {
        Hooks::addAction('cms_cron_hourly', static function (): void {
            self::flush();
            self::guard(static fn () => LinkCheckService::getInstance()->runScheduled(), ['cron' => 'hourly']);
        }, self::CRON_PRIORITY);
        foreach (self::SOURCES as $hook => [$type, $deleted]) {
            Hooks::addAction($hook, static fn (mixed $id = 0) => self::update($type, (int) $id, $deleted), 80);
        }
        foreach (self::WHOLE_TYPES as $hook => $types) {
            Hooks::addAction($hook, static fn () => array_map(static fn (string $type) => self::later($type), $types), 80);
        }
        foreach (self::TARGET_HOOKS as $hook) {
            Hooks::addAction($hook, static fn () => self::later(''), 80);
        }
        Hooks::addAction('cms_after_translation_save', static fn (mixed $type = '', mixed $id = 0) => self::update((string) $type, (int) $id, false), 80);
        Hooks::addAction('cms_redirects_changed', static fn (mixed $ids = []) => self::later('redirect', array_map('intval', (array) $ids)), 80);
        Hooks::addAction('cms_after_term_save', static fn (mixed $type = '', mixed $id = 0) => self::later((string) $type, [(int) $id]), 80);
        Hooks::addAction('cms_term_deleted', static fn (mixed $type = '', mixed $id = 0) => self::later((string) $type, [(int) $id]), 80);
        foreach (['cms_after_profile_save', 'cms_user_deleted'] as $hook) {
            Hooks::addAction($hook, static fn (mixed $id = 0) => self::later('user_profile', [(int) $id]), 80);
        }
    }

    /** Gesammelte Änderungen jetzt erfassen; sonst geschieht das am Ende der Anfrage. */
    public static function flush(): void
    {
        [$queue, self::$queue] = [self::$queue, []];
        [$targetsChanged, self::$targetsChanged] = [self::$targetsChanged, false];
        if ($queue === [] && !$targetsChanged) {
            return;
        }
        if (!self::isEnabled()) {
            // Auch ohne Prüfung darf von einem gelöschten oder zurückgezogenen Profil nichts stehen bleiben.
            foreach (is_array($queue['user_profile'] ?? null) ? array_keys($queue['user_profile']) : [] as $id) {
                self::guard(static fn () => LinkCheckService::getInstance()->removeSource('user_profile', $id), ['type' => 'user_profile', 'id' => $id]);
            }

            return;
        }
        // Zuerst vormerken: Was danach neu erfasst wird, ist schon geprüft.
        if ($targetsChanged) {
            self::guard(static fn () => LinkCheckService::getInstance()->dueInternal(), []);
        }
        $deadline = microtime(true) + self::SECONDS_PER_REQUEST;
        foreach ($queue as $type => $ids) {
            if ($ids === true) {
                self::guard(static function () use ($type, &$ids): void {
                    $sources = new LinkSources();
                    $sources->removeVanished($type);
                    $ids = array_fill_keys($sources->ids($type, 0, self::MAX_PER_REQUEST), true);
                }, ['type' => $type]);
            }
            foreach (is_array($ids) ? array_slice(array_keys($ids), 0, self::MAX_PER_REQUEST) : [] as $id) {
                if (microtime(true) >= $deadline) {
                    return;
                }
                self::guard(static fn () => LinkCheckService::getInstance()->indexSource($type, $id, true), ['type' => $type, 'id' => $id]);
            }
        }
    }

    private static function update(string $type, int $id, bool $deleted): void
    {
        self::guard(static function () use ($type, $id, $deleted): void {
            if (LinkCheckService::isEnabled()) {
                $deleted ? LinkCheckService::getInstance()->removeSource($type, $id) : LinkCheckService::getInstance()->indexSource($type, $id, true);
            }
        }, ['type' => $type, 'id' => $id]);
        if (!in_array($type, self::NO_TARGET, true)) {
            self::later('');
        }
    }

    /** @param list<int>|null $ids null = alle Datensätze dieser Art; eine leere Art meldet nur geänderte Ziele */
    private static function later(string $type, ?array $ids = null): void
    {
        if (isset(LinkSources::TYPES[$type])) {
            if ($ids === null) {
                self::$queue[$type] = true;
            } elseif ((self::$queue[$type] ?? []) !== true) {
                self::$queue[$type] = (self::$queue[$type] ?? []) + array_fill_keys(array_filter($ids, static fn (int $id): bool => $id > 0), true);
            }
        }
        self::$targetsChanged = self::$targetsChanged || !in_array($type, self::NO_TARGET, true);
        if (!self::$scheduled) {
            self::$scheduled = true;
            register_shutdown_function(static function (): void {
                self::$scheduled = false;
                self::flush();
            });
        }
    }

    private static function isEnabled(): bool
    {
        try {
            return LinkCheckService::isEnabled();
        } catch (\Throwable) {
            return false;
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
            Logger::instance()->withChannel('seo')->warning('Link-Prüfung übersprungen.', $context + ['exception' => $e->getMessage()]);
        }
    }
}
