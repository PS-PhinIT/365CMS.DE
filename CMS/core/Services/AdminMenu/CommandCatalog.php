<?php
/**
 * Einträge der Befehlspalette (4.5.0, V50-11): Seiten der Verwaltung und Aktionen für das angemeldete Konto.
 *
 * Quelle ist der Menübaum (`AdminMenuService::tree()`), damit Rechte, Module und neue Seiten ohne zweite Liste stimmen. Der Baum kennt nur
 * Rechte; ob ein Konto ohne Admin-Rolle die Seite wirklich öffnen darf, entscheidet `DelegatedAdminAccess::routerAllows()` wie im Router.
 * Jeder Eintrag öffnet eine Adresse der eigenen Website, keiner führt etwas aus.
 *
 * @package CMSv2\Core\Services\AdminMenu
 */

declare(strict_types=1);

namespace CMS\Services\AdminMenu;

use CMS\Auth;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\AdminSiteContextService;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\TranslationService;

if (!defined('ABSPATH')) {
    exit;
}

final class CommandCatalog
{
    public const FILTER = 'cms_admin_commands';
    public const MAX_PLUGIN_COMMANDS = 100;

    private const GROUP_ACTIONS = 'actions';
    private const GROUP_PAGES = 'pages';

    /** Aktion => [Menüeintrag, ohne den sie fehlt, Adresse, Symbol, Suchwörter] */
    private const ACTIONS = [
        'new_post' => ['content.posts', '/admin/posts?action=edit', 'plus', 'post article'],
        'new_page' => ['content.pages', '/admin/pages?action=edit', 'plus', 'page'],
        'new_kb' => ['content.knowledgebase', '/admin/knowledgebase?section=edit', 'plus', 'knowledgebase faq glossar'],
        'upload' => ['media.library', '/admin/media?action=upload', 'upload', 'media upload'],
        'new_user' => ['people.users', '/admin/users?action=edit', 'user-plus', 'user'],
    ];

    /**
     * @return array{actions: list<array<string, string>>, pages: list<array<string, string>>} beide leer, wenn das Konto keine
     *         Seite der Verwaltung öffnen darf
     */
    public function commands(): array
    {
        $menu = AdminMenuService::getInstance();
        $siteUrl = self::siteUrl();
        $tree = $menu->tree($menu->registeredPluginMenus(), $this->siteKey(), $siteUrl)['tree'];

        $visible = [];
        $pages = [];
        foreach ((array) ($tree['sections'] ?? []) as $section) {
            foreach ((array) ($section['nodes'] ?? []) as $node) {
                $isGroup = ($node['kind'] ?? '') === 'group';
                if ($isGroup && (string) ($node['route'] ?? '') !== '') {
                    $pages['group:' . $node['id']] = $this->page('group:' . $node['id'], $node, (string) ($section['label'] ?? ''));
                }
                foreach ($isGroup ? (array) ($node['items'] ?? []) : [$node] as $item) {
                    $visible[(string) $item['id']] = true;
                    $pages[(string) $item['id']] ??= $this->page((string) $item['id'], $item, (string) ($isGroup ? $node['label'] : ($section['label'] ?? '')));
                }
            }
        }

        $pages = array_values(array_filter($pages, static fn (?array $page): bool => $page !== null));
        if (!array_any($pages, static fn (array $page): bool => str_starts_with($page['url'], $siteUrl . '/admin'))) {
            return [self::GROUP_ACTIONS => [], self::GROUP_PAGES => []];
        }

        return $this->withPluginCommands([self::GROUP_ACTIONS => $this->actions($visible), self::GROUP_PAGES => $pages]);
    }

    /** Darf das angemeldete Konto diese Adresse der Verwaltung öffnen? Gleiche Regel wie der Router, ohne die Seite aufzurufen. */
    public static function canOpen(string $route): bool
    {
        if (Auth::instance()->isAdmin()) {
            return true;
        }
        ['path' => $path, 'query' => $query] = AdminMenuItem::splitRoute($route);
        if (preg_match('#^/admin(?:/|$)#i', $path) !== 1) {
            return true;
        }
        if (preg_match('#^/admin/?$#i', $path) === 1) {
            return DelegatedAdminAccess::opensStart();
        }
        if (preg_match('#^/admin/([a-zA-Z0-9_-]+)$#', $path, $match) !== 1 || $match[1] === DelegatedAdminAccess::ADMIN_UI_PAGE || !DelegatedAdminAccess::routerAllows($match[1])) {
            return false;
        }
        if ($match[1] === DelegatedAdminAccess::CONTENT_ENTRIES_PAGE) {
            $type = ContentTypeRepository::getInstance()->byKey($query['type'] ?? '');

            return $type !== null && ContentEntryService::canCreate($type);
        }

        return true;
    }

    /** Vollständige Adresse auf der eigenen Website, sonst null (fremde Hosts, andere Schemata, Pfadtricks). */
    public static function ownUrl(string $url): ?string
    {
        $url = trim($url);
        $siteUrl = self::siteUrl();
        if ($url === '' || strlen($url) > 1000 || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            return null;
        }
        if ($siteUrl !== '' && ($url === $siteUrl || preg_match('#^' . preg_quote($siteUrl, '#') . '[/?\#]#i', $url) === 1)) {
            $url = substr($url, strlen($siteUrl));
            $url = str_starts_with($url, '/') ? $url : '/' . $url;
        }
        // Punktsegmente löst der Browser erst nach unserer Rechteprüfung auf; deshalb gar nicht erst annehmen.
        $path = preg_split('/[?#]/', $url, 2)[0];
        if (!str_starts_with($url, '/') || str_starts_with($url, '//') || preg_match('#/(?:\.|%2e){1,2}(?:/|$)#i', $path) === 1) {
            return null;
        }

        return $siteUrl . $url;
    }

    public static function iconName(mixed $icon): string
    {
        $name = is_array($icon) ? (($icon['type'] ?? '') === 'tabler' ? ($icon['name'] ?? '') : '') : $icon;
        $name = is_string($name) ? (string) preg_replace('/^(?:ti )?ti-/', '', trim($name)) : '';

        return preg_match('/^[a-z0-9-]{1,60}$/', $name) === 1 ? $name : MenuRegistry::DEFAULT_PLUGIN_ICON;
    }

    /**
     * @param array<string, mixed> $node Eintrag aus MenuBuilder::build()
     * @return array<string, string>|null
     */
    private function page(string $id, array $node, string $group): ?array
    {
        $route = (string) ($node['route'] ?? '');
        $url = self::ownUrl($route);
        if ($url === null || !self::canOpen($route)) {
            return null;
        }
        $label = (string) ($node['label'] ?? '');

        return [
            'id' => 'page:' . $id,
            'label' => $label,
            'hint' => $group !== $label ? $group : '',
            'url' => $url,
            'icon' => self::iconName($node['icon'] ?? null),
            'keywords' => trim(str_replace(['/admin', '/', '-'], ' ', AdminMenuItem::splitRoute($route)['path']) . ' ' . (string) ($node['description'] ?? '')),
        ];
    }

    /**
     * @param array<string, true> $visible sichtbare Menüeinträge
     * @return list<array<string, string>>
     */
    private function actions(array $visible): array
    {
        $actions = [];
        $add = static function (string $key, string $label, string $route, string $icon, string $keywords) use (&$actions): void {
            $url = self::ownUrl($route);
            if ($url !== null && self::canOpen($route)) {
                $actions[] = ['id' => 'action:' . $key, 'label' => $label, 'hint' => '', 'url' => $url, 'icon' => $icon, 'keywords' => $keywords];
            }
        };
        foreach (self::ACTIONS as $key => [$item, $route, $icon, $keywords]) {
            if (isset($visible[$item])) {
                $add($key, (string) __('command_palette.action.' . $key), $route, $icon, $keywords);
            }
        }
        $locale = TranslationService::getInstance()->getLocale();
        foreach (ContentTypeRepository::getInstance()->active() as $type) {
            if (isset($visible[CoreCatalog::CONTENT_TYPE_PREFIX . $type->key])) {
                $add('new_entry.' . $type->key, sprintf((string) __('command_palette.action.new_entry'), $type->singularFor($locale)), $type->adminUrl(['action' => 'edit']), 'plus', $type->key);
            }
        }
        $add('view_site', (string) __('command_palette.action.view_site'), '/', 'external-link', 'website frontend');

        return $actions;
    }

    /**
     * Plugins ergänzen nur: Der Filter beginnt mit einer leeren Liste, Einträge des Core kann er weder ändern noch entfernen.
     *
     * @param array{actions: list<array<string, string>>, pages: list<array<string, string>>} $commands
     * @return array{actions: list<array<string, string>>, pages: list<array<string, string>>}
     */
    private function withPluginCommands(array $commands): array
    {
        try {
            $added = Hooks::applyFilters(self::FILTER, [], ['user_id' => (int) (Auth::getCurrentUser()->id ?? 0), 'locale' => TranslationService::getInstance()->getLocale()]);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.ui')->warning('Einträge eines Plugins für die Befehlspalette sind ausgefallen.', ['exception' => $e->getMessage()]);

            return $commands;
        }

        $seen = [];
        foreach (is_array($added) ? array_slice($added, 0, self::MAX_PLUGIN_COMMANDS) : [] as $entry) {
            $text = static fn (string $key, int $max): string => is_array($entry) && is_scalar($entry[$key] ?? null)
                ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', mb_scrub(strip_tags((string) $entry[$key]), 'UTF-8'))), 0, $max)
                : '';
            $id = strtolower($text('id', 80));
            $label = $text('label', 120);
            $url = is_array($entry) && is_string($entry['url'] ?? null) ? self::ownUrl($entry['url']) : null;
            if ($label === '' || $url === null || preg_match('/^[a-z0-9][a-z0-9._:-]*$/', $id) !== 1 || isset($seen[$id]) || !self::canOpen(substr($url, strlen(self::siteUrl())))) {
                continue;
            }
            $seen[$id] = true;
            $commands[($entry['group'] ?? '') === self::GROUP_PAGES ? self::GROUP_PAGES : self::GROUP_ACTIONS][] = [
                'id' => 'plugin:' . $id,
                'label' => $label,
                'hint' => $text('hint', 80),
                'url' => $url,
                'icon' => self::iconName($entry['icon'] ?? ''),
                'keywords' => $text('keywords', 200),
            ];
        }

        return $commands;
    }

    private static function siteUrl(): string
    {
        return rtrim(defined('SITE_URL') ? (string) SITE_URL : '', '/');
    }

    private function siteKey(): string
    {
        try {
            return (string) (AdminSiteContextService::getInstance()->getCurrentSite()['key'] ?? '');
        } catch (\Throwable) {
            return '';
        }
    }
}
