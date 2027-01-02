<?php
/**
 * Inhaltssuche der Befehlspalette (4.5.0, V50-11): Beiträge, Seiten, Einträge eigener Inhaltstypen und Wissensdatenbank.
 *
 * Sucht direkt in Titel und Adresse, weil der Suchindex nur öffentliche Inhalte kennt (D45-21). Es erscheinen nur Typen, deren
 * Bearbeitungsseite das Konto öffnen darf, und ohne Recht auf alle Inhalte eines Typs nur die eigenen, wie in den Listen.
 * Übersetzte Titel stehen in `content_translations` (Englisch als Spiegel); die englischen Spalten bleiben deshalb ungenutzt.
 *
 * @package CMSv2\Core\Services\AdminMenu
 */

declare(strict_types=1);

namespace CMS\Services\AdminMenu;

use CMS\Auth;
use CMS\Database;
use CMS\Logger;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentEditPermission;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsScope;
use CMS\Services\CoreModuleService;
use CMS\Services\TranslationService;

if (!defined('ABSPATH')) {
    exit;
}

final class CommandSearchService
{
    public const MIN_LENGTH = 2;
    public const MAX_LENGTH = 80;
    public const PER_TYPE = 5;
    public const MAX_RECENT = 8;
    public const RATE_ACTION = 'command_search';
    public const RATE_LIMIT = 60;
    public const RATE_WINDOW = 60;

    private readonly Database $db;
    /** @var \Closure(string): bool */
    private readonly \Closure $can;
    /** @var \Closure(string): bool */
    private readonly \Closure $canOpen;
    private readonly int $userId;

    /**
     * @param (callable(string): bool)|null $can     Rechteabfrage, Vorgabe: angemeldetes Konto
     * @param (callable(string): bool)|null $canOpen darf das Konto die Adresse öffnen, Vorgabe: CommandCatalog::canOpen()
     */
    public function __construct(?callable $can = null, ?callable $canOpen = null, ?int $userId = null)
    {
        $this->db = Database::instance();
        $this->can = \Closure::fromCallable($can ?? static fn (string $capability): bool => Auth::instance()->hasCapability($capability));
        $this->canOpen = \Closure::fromCallable($canOpen ?? CommandCatalog::canOpen(...));
        $this->userId = $userId ?? ContentEditPermission::currentUserId();
    }

    /** Eingabe auf eine Zeile mit höchstens 80 Zeichen kürzen; '' bei weniger als zwei Zeichen. */
    public static function normalize(mixed $query): string
    {
        $query = is_string($query) ? trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', mb_scrub($query, 'UTF-8'))) : '';
        $query = trim(mb_substr($query, 0, self::MAX_LENGTH));

        return mb_strlen($query) >= self::MIN_LENGTH ? $query : '';
    }

    /** @return list<array<string, string>> höchstens fünf Treffer je Typ */
    public function search(mixed $query): array
    {
        $query = self::normalize($query);
        if ($query === '') {
            return [];
        }
        $id = preg_match('/^#\s?(\d{1,10})$/', $query, $match) === 1 ? (int) $match[1] : 0;

        $results = [];
        foreach ($this->sources() as $source) {
            $rows = $this->guarded($source, fn (): array => $id > 0 ? $this->byId($source, $id) : $this->byText($source, $query));
            array_push($results, ...array_map(fn (array $row): array => $this->present($source, $row), $rows));
        }

        return $results;
    }

    /**
     * Aktuelle Titel zu Kennungen wie `post:12` („Zuletzt genutzt“). Der Browser merkt sich nur die Kennung; Titel und Rechte prüft jede
     * Abfrage neu. Unbekanntes, Gelöschtes und fremde Inhalte fehlen in der Antwort.
     *
     * @return list<array<string, string>>
     */
    public function recent(mixed $references): array
    {
        $sources = null;
        $results = [];
        foreach (is_string($references) ? array_slice(array_unique(explode(',', substr($references, 0, 1000))), 0, self::MAX_RECENT) : [] as $reference) {
            if (preg_match('/^([a-z0-9_.-]{1,60}):(\d{1,10})$/', $reference, $match) !== 1) {
                continue;
            }
            $sources ??= array_column($this->sources(), null, 'key');
            $source = $sources[$match[1]] ?? null;
            foreach ($source !== null ? $this->guarded($source, fn (): array => $this->byId($source, (int) $match[2])) : [] as $row) {
                $results[] = $this->present($source, $row);
            }
        }

        return $results;
    }

    /**
     * Typen, die dieses Konto in der Verwaltung sehen darf.
     *
     * @return list<array{key: string, table: string, entity: string, label: string, icon: string, route: string, where: string, params: list<int>, status: string}>
     */
    private function sources(): array
    {
        $modules = CoreModuleService::getInstance();
        $sources = [];
        $contentStatus = "CASE WHEN c.status = 'published' AND c.published_at > ? THEN 'scheduled' ELSE c.status END";
        $visible = "c.status <> 'trash' AND c.trashed_at IS NULL";
        $own = static fn (bool $all): string => $all ? '' : ' AND c.author_id = ?';
        // 4.6.1: Mit Bereichsregeln dieselbe Menge wie die Liste.
        $actor = RightsActor::forUser($this->userId, $this->can);
        $area = static function (string $type, array $source) use ($actor): array {
            if (ContentRights::restricts($actor, $type)) {
                $scope = RightsScope::forType($actor, ContentRights::VIEW, $type, 'c');
                $source['where'] .= ' AND ' . $scope->sql;
                array_push($source['params'], ...$scope->params);
            }

            return $source;
        };

        if ($modules->isAdminPageEnabled('posts') && ($this->canOpen)('/admin/posts') && array_any(['edit_all_posts', 'edit_own_posts', 'posts.view'], $this->can)) {
            $all = ($this->can)('edit_all_posts');
            $sources[] = $area('post', ['key' => 'post', 'table' => 'posts', 'entity' => 'post', 'label' => (string) __('command_palette.type.post'), 'icon' => 'article', 'route' => '/admin/posts?action=edit&id=',
                'where' => $visible . $own($all), 'params' => $all ? [] : [$this->userId], 'status' => $contentStatus]);
        }
        if ($modules->isAdminPageEnabled('pages') && ($this->canOpen)('/admin/pages') && ($this->can)('manage_pages')) {
            $sources[] = $area('page', ['key' => 'page', 'table' => 'pages', 'entity' => 'page', 'label' => (string) __('command_palette.type.page'), 'icon' => 'file', 'route' => '/admin/pages?action=edit&id=',
                'where' => $visible, 'params' => [], 'status' => $contentStatus]);
        }
        $locale = TranslationService::getInstance()->getLocale();
        foreach (ContentTypeRepository::getInstance()->active() as $type) {
            $all = ($this->can)($type->manageCapability());
            if (($all || ($this->can)($type->editCapability())) && ($this->canOpen)($type->adminUrl())) {
                $sources[] = $area($type->key, ['key' => 'entry.' . $type->key, 'table' => 'content_entries', 'entity' => 'content_entry', 'label' => $type->singularFor($locale), 'icon' => $type->icon,
                    'route' => $type->adminUrl(['action' => 'edit']) . '&id=', 'where' => $visible . ' AND c.content_type_id = ?' . $own($all), 'params' => $all ? [$type->id] : [$type->id, $this->userId], 'status' => $contentStatus]);
            }
        }
        if ($modules->isAdminPageEnabled('knowledgebase') && ($this->canOpen)('/admin/knowledgebase') && ($this->can)('manage_knowledgebase')) {
            $sources[] = ['key' => 'kb', 'table' => 'kb_entries', 'entity' => 'kb_entry', 'label' => (string) __('command_palette.type.kb'), 'icon' => 'book-2', 'route' => '/admin/knowledgebase?section=edit&id=',
                'where' => 'c.trashed_at IS NULL', 'params' => [], 'status' => "CASE WHEN c.is_active = 1 THEN 'published' ELSE 'draft' END"];
        }

        return $sources;
    }

    /**
     * Fehlt die Tabelle oder Spalte einer Art, bleiben die übrigen Arten und die Seiten der Verwaltung nutzbar.
     *
     * @param \Closure(): list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function guarded(array $source, \Closure $rows): array
    {
        try {
            return $rows();
        } catch (\Throwable $e) {
            // 42S02 = Tabelle fehlt, 42S22 = Spalte fehlt (`Database::prepare()` verpackt den Fehler); alles andere meldet der Endpunkt.
            if (!in_array((string) ($e->getPrevious() ?? $e)->getCode(), ['42S02', '42S22'], true)) {
                throw $e;
            }
            Logger::instance()->withChannel('admin.ui')->warning('Eine Inhaltsart fehlt in der Befehlspalette.', ['table' => $source['table'], 'exception' => $e->getMessage()]);

            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    private function byId(array $source, int $id): array
    {
        return $this->rows($source, 'c.id = ?', [$id], '', [], 1);
    }

    /** @return list<array<string, mixed>> */
    private function byText(array $source, string $query): array
    {
        $escaped = addcslashes($query, '%_\\');
        $like = '%' . $escaped . '%';
        $match = '(c.title LIKE ? OR c.slug LIKE ?';
        // Titelanfang vor Treffern mittendrin, danach zuletzt Geändertes.
        $order = 'c.title LIKE ? DESC, c.updated_at DESC, ';
        try {
            return $this->rows(
                $source,
                $match . " OR c.id IN (SELECT t.entity_id FROM {$this->db->getPrefix()}" . TranslationRepository::TABLE . ' t WHERE t.site_id = ? AND t.entity_type = ? AND (t.title LIKE ? OR t.slug LIKE ?)))',
                [$like, $like, TranslationRepository::SITE_ID, $source['entity'], $like, $like],
                $order,
                [$escaped . '%'],
                self::PER_TYPE
            );
        } catch (\Throwable) {
            // Ohne Tabelle der Sprachfassungen bleibt die Suche in den Ausgangstexten.
            return $this->rows($source, $match . ')', [$like, $like], $order, [$escaped . '%'], self::PER_TYPE);
        }
    }

    /**
     * @param list<int|string> $matchParams
     * @param list<string> $orderParams
     * @return list<array<string, mixed>>
     */
    private function rows(array $source, string $match, array $matchParams, string $order, array $orderParams, int $limit): array
    {
        $statusParams = str_contains($source['status'], '?') ? [date('Y-m-d H:i:s')] : [];

        return $this->db->execute(
            "SELECT c.id, c.title, c.slug, {$source['status']} AS display_status FROM {$this->db->getPrefix()}{$source['table']} c WHERE {$source['where']} AND {$match} ORDER BY {$order}c.id DESC LIMIT {$limit}",
            [...$statusParams, ...$source['params'], ...$matchParams, ...$orderParams]
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string, string> */
    private function present(array $source, array $row): array
    {
        $title = trim((string) $row['title']);
        $status = (string) $row['display_status'];
        $statusKey = 'content_changes.status.' . $status;
        $statusLabel = (string) __($statusKey);
        $hint = [$source['label'], '#' . (int) $row['id']];
        if ($status !== ContentStatus::PUBLISHED) {
            $hint[] = $statusLabel !== $statusKey ? $statusLabel : ContentStatus::label($status);
        }

        return [
            'id' => $source['key'] . ':' . (int) $row['id'],
            'label' => $title !== '' ? $title : (string) __('command_palette.untitled'),
            'hint' => implode(' · ', $hint),
            'url' => (string) CommandCatalog::ownUrl($source['route'] . (int) $row['id']),
            'icon' => CommandCatalog::iconName($source['icon']),
        ];
    }
}
