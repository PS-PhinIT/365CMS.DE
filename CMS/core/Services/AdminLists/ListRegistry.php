<?php
declare(strict_types=1);

namespace CMS\Services\AdminLists;

use CMS\Auth;
use CMS\Database;
use CMS\Hooks;
use CMS\Http\ListPagination;
use CMS\Logger;
use CMS\Services\Access\AccessSummary;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\CoreModuleService;
use CMS\Services\UserService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Die Listen mit Ansichten (4.5.4): Beiträge, Seiten, eigene Einträge, Benutzer, Kommentare, Bestellungen und Rechnungen.
 * Sortiert wird nur über die Schlüssel dieser Zuordnung; Angaben aus Adresse oder Datenbank gelangen nie ins SQL.
 */
final class ListRegistry
{
    /**
     * Filter für weitere wählbare Spalten: fn(array $columns, string $list): array. Je Spalte `schlüssel => ['label' => Text,
     * 'values' => fn(list<int> $ids): array<int, string>]`. `values` läuft einmal je Seite; die Werte erscheinen als Text, nicht als HTML.
     * Solange niemand die Spalte wählt, ändert sich die Liste nicht.
     */
    public const COLUMNS_FILTER = 'cms_admin_list_columns';

    public const CONTENT_ENTRIES = 'content-entries';
    public const KEYS = ['posts', 'pages', 'users', 'comments', 'orders', 'invoices'];

    private const USER_SIZES = [25, 50, 100, 200];
    private const ID_PATTERN = '/^[1-9][0-9]{0,9}$/D';

    /** @var array<string, array{label: string, values: \Closure}> */
    private static array $extraColumns = [];

    private function __construct()
    {
    }

    /** null = unbekannte Liste; ein gelöschter Inhaltstyp hat keine Liste mehr. */
    public static function get(string $key): ?ListDefinition
    {
        $status = static fn (string ...$values): array => ['values' => $values];
        $content = static fn (string $list, string $path, array $filters, \Closure $access): ListDefinition => new ListDefinition(
            $list, $path, [], $filters,
            ['created' => ['column' => 'p.created_at', 'type' => 'date'], 'updated' => ['column' => 'p.updated_at', 'type' => 'date'], 'title' => ['column' => 'p.title', 'type' => 'text'], 'status' => ['column' => 'p.status', 'type' => 'code']],
            'p.id', '-created', ['slug', 'category', 'status', 'author', 'updated'], ListPagination::PAGE_SIZES, 'p.trashed_at', $access,
        );
        $admin = static fn (string ...$capabilities): bool => Auth::instance()->isAdmin()
            && array_any($capabilities, static fn (string $capability): bool => Auth::instance()->hasCapability($capability));
        $category = ['pattern' => self::ID_PATTERN, 'known' => static fn (string $id): bool => Database::instance()->get_var('SELECT id FROM ' . Database::instance()->getPrefix() . 'post_categories WHERE id = ?', [(int) $id]) !== null];

        switch ($key) {
            case 'posts':
                return $content($key, '/admin/posts', [
                    'status' => $status('published', 'scheduled', 'pending', 'draft', 'private', 'trash'), 'category' => $category, 'sponsored' => $status('1'), 'access' => self::access(), 'q' => ['search' => 120],
                ], static fn (): bool => $admin('edit_all_posts', 'edit_own_posts', 'posts.view') || DelegatedAdminAccess::opensEditor('posts'));
            case 'pages':
                return $content($key, '/admin/pages', [
                    'status' => $status('published', 'pending', 'draft', 'private', 'trash'), 'category' => $category, 'access' => self::access(), 'q' => ['search' => 120],
                ], static fn (): bool => $admin('manage_pages') || DelegatedAdminAccess::opensEditor('pages'));
            case 'users':
                return new ListDefinition(
                    $key, '/admin/users', [],
                    [
                        // Unbekannte Werte der Adresse zeigen wie bisher eine leere Liste.
                        'role' => ['pattern' => '/^[^\x00-\x1F\x7F]{1,60}$/uD', 'known' => static fn (string $role): bool => isset(UserService::getInstance()->getAvailableRoles()[$role])],
                        'status' => ['pattern' => '/^[^\x00-\x1F\x7F]{1,60}$/uD', 'known' => static fn (string $value): bool => isset(UserService::getInstance()->getAvailableStatuses()[$value])],
                        'q' => ['search' => 200, 'private' => true],
                    ],
                    ['registered' => ['column' => 'u.created_at', 'type' => 'date'], 'name' => ['column' => 'u.username', 'type' => 'text'], 'email' => ['column' => 'u.email', 'type' => 'text'], 'role' => ['column' => 'u.role', 'type' => 'code'], 'status' => ['column' => 'u.status', 'type' => 'code']],
                    'u.id', '-registered', ['email', 'role', 'groups', 'support', 'status', 'registered'], self::USER_SIZES, '',
                    static fn (): bool => $admin('manage_users'),
                );
            case 'comments':
                return new ListDefinition(
                    $key, '/admin/comments', [],
                    [
                        'status' => ['values' => ['all', 'pending', 'approved', 'spam', 'trash'], 'default' => 'all'],
                        'q' => ['search' => 80, 'private' => true],
                        'author_scope' => ['values' => ['all', 'registered', 'guest', 'anonymous'], 'default' => 'all'],
                        'link_scope' => ['values' => ['all', 'linked', 'orphaned'], 'default' => 'all'],
                        'content_view' => ['values' => ['excerpt', 'full'], 'default' => 'excerpt'],
                    ],
                    ['date' => ['column' => 'c.post_date', 'type' => 'date']],
                    'c.id', '-date', ['post', 'status', 'date'], ListPagination::PAGE_SIZES, '',
                    static fn (): bool => $admin('comments.view'),
                );
            case 'orders':
                return new ListDefinition(
                    $key, '/admin/orders', [], ['status' => $status('pending', 'paid', 'cancelled', 'refunded', 'failed')],
                    ['created' => ['column' => 'o.created_at', 'type' => 'date'], 'amount' => ['column' => 'o.total_amount', 'type' => 'number'], 'status' => ['column' => 'o.status', 'type' => 'code']],
                    'o.id', '-created', ['customer', 'amount', 'status', 'payment', 'date'], ListPagination::PAGE_SIZES, '',
                    static fn (): bool => $admin('manage_settings') && CoreModuleService::getInstance()->isAdminPageEnabled('orders'),
                );
            case 'invoices':
                return new ListDefinition(
                    $key, '/admin/invoices', [], ['einvoice' => $status('pdf', 'zugferd', 'xrechnung'), 'q' => ['search' => 40, 'private' => true]],
                    ['date' => ['column' => 'issued_at', 'type' => 'date'], 'number' => ['column' => 'invoice_number', 'type' => 'text'], 'gross' => ['column' => 'gross_total', 'type' => 'number']],
                    'id', '-date', ['date', 'recipient', 'gross', 'status', 'format'], ListPagination::PAGE_SIZES, '',
                    static fn (): bool => DelegatedAdminAccess::canAccess('invoices', 'invoices.view') && CoreModuleService::getInstance()->isAdminPageEnabled('invoices'),
                );
        }

        [$kind, $typeKey] = explode(':', $key, 2) + ['', ''];
        $type = $kind === self::CONTENT_ENTRIES && $typeKey !== '' ? ContentTypeRepository::getInstance()->byKey($typeKey) : null;

        return $type === null ? null : self::entries($type->key, static fn (): bool => DelegatedAdminAccess::routerAllows(self::CONTENT_ENTRIES) && ContentEntryService::canCreate($type));
    }

    /** ORDER BY-Teil für einen Dienst, der eine dieser Listen lädt; ein unbekannter Wert ergibt die Vorgabe, der Papierkorb sortiert nach dem Löschen. */
    public static function orderSql(string $kind, string $sort, bool $trash = false): string
    {
        $definition = $kind === self::CONTENT_ENTRIES ? self::entries('', static fn (): bool => false) : self::get($kind);

        return $definition?->orderSql($sort, $trash) ?? throw new \InvalidArgumentException('Unbekannte Liste: ' . $kind);
    }

    /**
     * Zusätzliche Spalten aus Plugins. Ungültige Angaben fallen weg, ein Fehler im Plugin lässt die Liste stehen.
     *
     * @return array<string, array{label: string, values: \Closure}>
     */
    public static function extraColumns(ListDefinition $list): array
    {
        if (isset(self::$extraColumns[$list->key])) {
            return self::$extraColumns[$list->key];
        }
        $extra = [];
        try {
            $columns = Hooks::applyFilters(self::COLUMNS_FILTER, [], $list->key);
            foreach (is_array($columns) ? $columns : [] as $name => $column) {
                $label = is_array($column) && is_string($column['label'] ?? null) ? trim($column['label']) : '';
                if (is_string($name) && preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $name) === 1 && !in_array($name, [...$list->columns, 'none'], true)
                    && $label !== '' && is_callable($column['values'] ?? null) && count($extra) < 20) {
                    $extra[$name] = ['label' => mb_substr($label, 0, 60), 'values' => \Closure::fromCallable($column['values'])];
                }
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('admin.lists')->error('Spalten eines Plugins konnten nicht geladen werden.', ['list' => $list->key, 'exception' => $e]);
        }

        return self::$extraColumns[$list->key] = $extra;
    }

    public static function text(string $name, string|int ...$args): string
    {
        $text = (string) __('list_views.' . $name);

        return $args === [] ? $text : vsprintf($text, $args);
    }

    /** Filter „Zugriff“ (4.6.1): öffentlich, mit Regel oder eine bestimmte Regel. @return array<string, mixed> */
    private static function access(): array
    {
        return ['pattern' => AccessSummary::FILTER_PATTERN, 'known' => static fn (string $value): bool => isset(AccessSummary::filterOptions()[$value])];
    }

    /** @param \Closure(): bool $access */
    private static function entries(string $type, \Closure $access): ListDefinition
    {
        return new ListDefinition(
            self::CONTENT_ENTRIES . ':' . $type, '/admin/content-entries', ['type' => $type],
            ['status' => ['values' => [...ContentStatus::EDITABLE, ContentStatus::TRASH]], 'access' => self::access(), 'q' => ['search' => 100]],
            ['updated' => ['column' => 'e.updated_at', 'type' => 'date'], 'title' => ['column' => 'e.title', 'type' => 'text'], 'status' => ['column' => 'e.status', 'type' => 'code']],
            'e.id', '-updated', ['status', 'author', 'updated'], ListPagination::PAGE_SIZES, 'e.trashed_at', $access,
        );
    }
}
