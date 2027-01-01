<?php
/**
 * Prüfung eines Release-Pakets (4.5.1): was das Veröffentlichen sperrt und worauf die Redaktion achten sollte.
 *
 * Sie läuft beim Öffnen, beim Planen und bei jedem Lauf, dort ein zweites Mal in der Transaktion und hinter den Zeilensperren. Sie schreibt
 * nichts. Plugins ergänzen über den Filter `cms_release_preflight` weitere Gründe, können aber keinen wegnehmen.
 *
 * @package CMSv2\Core\Services\Content\Releases
 */

declare(strict_types=1);

namespace CMS\Services\Content\Releases;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Links\InternalLinkResolver;
use CMS\Services\Links\LinkTarget;
use CMS\Services\Links\LinkWalker;
use CMS\Services\RedirectService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type ReleaseItem from ReleaseRepository
 * @phpstan-import-type Reason from ReleasableContent
 * @phpstan-type Report array{ok: bool, blocked: int, general: list<Reason>, items: array<int, array{blocks: list<Reason>, warnings: list<Reason>}>}
 */
final class ReleasePreflight
{
    public const FILTER = 'cms_release_preflight';

    // Gründe, die sperren
    public const EMPTY = 'empty';
    public const MISSING = 'missing';
    public const NOTHING = 'nothing';
    public const RIGHT = 'right';
    public const APPROVAL = 'approval';
    public const INVALID = 'invalid';
    public const SLUG = 'slug';
    public const DATE = 'date';
    public const CONFLICT = 'conflict';
    public const ENGINE = 'engine';
    public const PLUGIN = 'plugin';
    /** Nur im Lauf zum Termin: Den geänderten Stand hat beim Planen niemand gesehen. */
    public const CHANGED = 'changed';
    // Hinweise
    public const EDITING = 'editing';
    public const PLANNED = 'planned';
    public const LINK = 'link';

    /** So viele verschiedene Links schlägt eine Prüfung höchstens nach. */
    private const MAX_LINKS = 500;
    /** Tabellen, die ein Lauf neben denen der Inhalte beschreibt. */
    private const TABLES = ['content_releases', 'content_release_items', 'content_drafts', 'content_approval_runs', 'seo_meta', TranslationRepository::TABLE,
        'content_translation_revisions', 'content_entry_revisions', 'post_category_rel', 'post_tag_rel', 'page_revisions'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $release Zeile des Pakets
     * @param list<ReleaseItem> $items
     * @param (\Closure(string): bool)|null $can Rechte des handelnden Kontos; ohne Angabe die des angemeldeten
     * @param int|null $at Zeitpunkt, zu dem das Paket erscheint; ohne Angabe jetzt
     * @param bool $again zweite Prüfung in der Transaktion: ohne Plugins, Hinweise und das Format der Tabellen
     * @param bool $due Lauf zum Termin: Seit der Planung geänderte Inhalte sperren, statt nur aufzufallen
     * @return Report
     */
    public function check(array $release, array $items, int $userId, ?\Closure $can = null, ?int $at = null, bool $again = false, bool $due = false): array
    {
        $report = ['ok' => true, 'blocked' => 0, 'general' => [], 'items' => array_fill_keys(array_column($items, 'id'), ['blocks' => [], 'warnings' => []])];
        if ($items === []) {
            $report['general'][] = self::reason(self::EMPTY, ReleaseService::text('empty'));
        }
        if (!$again) {
            // Vor den eigenen Prüfungen: Ändert ein Plugin dabei etwas, sehen sie es.
            $report = $this->fromPlugins($report, $release, $items, $userId);
            $tables = $this->otherEngines($items);
            if ($tables !== []) {
                $report['general'][] = self::reason(self::ENGINE, ReleaseService::text('engine', implode(', ', $tables)));
            }
        }

        // Nur lesen: Abgebrochene Veröffentlichungen schließt der Lauf vorher ab.
        $report = ContentDraftService::getInstance()->reading(fn (): array => $this->contents($report, $items, $userId, $can, $at ?? time(), !$again, $due));
        $report['blocked'] = count(array_filter($report['items'], static fn (array $item): bool => $item['blocks'] !== []));
        $report['ok'] = $report['general'] === [] && $report['blocked'] === 0;

        return $report;
    }

    /**
     * Was gegen die Rücknahme spricht, je Eintrag. Schreibt nichts.
     *
     * @param array<string, mixed> $release
     * @param list<ReleaseItem> $items
     * @param (\Closure(string): bool)|null $can
     * @param bool $again zweite Prüfung in der Transaktion
     * @return Report
     */
    public function revert(array $release, array $items, int $userId, ?\Closure $can = null, bool $again = false): array
    {
        $report = ['ok' => true, 'blocked' => 0, 'general' => [], 'items' => array_fill_keys(array_column($items, 'id'), ['blocks' => [], 'warnings' => []])];
        $tables = $again ? [] : $this->otherEngines($items);
        if ($items === [] || $tables !== []) {
            $report['general'][] = $items === [] ? self::reason(self::EMPTY, ReleaseService::text('empty')) : self::reason(self::ENGINE, ReleaseService::text('engine', implode(', ', $tables)));
        }
        $report = ContentDraftService::getInstance()->reading(function () use ($report, $items, $userId, $can): array {
            foreach ($items as $item) {
                $content = ContentWorkflow::isSupportedType($item['type']) ? AbstractReleasable::of($this->db, $item['type'], $item['content_id'], $item['locale']) : null;
                $row = $content?->row();
                $report['items'][$item['id']]['blocks'] = $row === null ? [self::reason(self::MISSING, ReleaseService::text('revert_missing'))] : $content->revertRefusals($row, $item, $userId, $can);
            }

            return $report;
        });
        $report['blocked'] = count(array_filter($report['items'], static fn (array $item): bool => $item['blocks'] !== []));
        $report['ok'] = $report['general'] === [] && $report['blocked'] === 0;

        return $report;
    }

    /**
     * @param Report $report
     * @param list<ReleaseItem> $items
     * @return Report
     */
    private function contents(array $report, array $items, int $userId, ?\Closure $can, int $at, bool $hints, bool $due): array
    {
        $found = [];
        foreach ($items as $item) {
            $content = ContentWorkflow::isSupportedType($item['type']) ? AbstractReleasable::of($this->db, $item['type'], $item['content_id'], $item['locale']) : null;
            $row = $content?->row();
            if ($row === null) {
                $report['items'][$item['id']]['blocks'][] = self::reason(self::MISSING, ReleaseService::text('missing'));
                continue;
            }
            array_push($report['items'][$item['id']]['blocks'], ...$content->refusals($row, $item['action'], $userId, $can, $at));
            $fields = $item['action'] === ReleaseRepository::PUBLISH ? $content->targetFields($row) : [];
            $found[$item['id']] = ['item' => $item, 'content' => $content, 'fields' => $fields, 'addresses' => $content->addresses($row, $fields, $at)];
        }
        foreach ($this->addressConflicts($found) as $id => $reasons) {
            array_push($report['items'][$id]['blocks'], ...$reasons);
        }
        foreach ($hints || $due ? $found : [] as $id => $entry) {
            if ($entry['item']['action'] === ReleaseRepository::PUBLISH && $entry['item']['planned_version'] !== ''
                && $entry['content']->targetVersion($entry['content']->row() ?? []) !== $entry['item']['planned_version']) {
                $due
                    ? $report['items'][$id]['blocks'][] = self::reason(self::CHANGED, ReleaseService::text('changed_blocked'))
                    : $report['items'][$id]['warnings'][] = self::reason(self::PLANNED, ReleaseService::text('changed_since_planned'));
            }
        }
        if ($hints) {
            foreach ($this->editing($found, $userId) as $id => $name) {
                $report['items'][$id]['warnings'][] = self::reason(self::EDITING, ReleaseService::text('editing', $name));
            }
            foreach ($this->deadLinks($found) as $id => $urls) {
                foreach ($urls as $url) {
                    $report['items'][$id]['warnings'][] = self::reason(self::LINK, ReleaseService::text('dead_link', $url));
                }
            }
        }

        return $report;
    }

    /**
     * Adressen, die doppelt vergeben, getauscht oder von einer Weiterleitung belegt sind.
     *
     * @param array<int, array<string, mixed>> $found
     * @return array<int, list<Reason>>
     */
    private function addressConflicts(array $found): array
    {
        $wanted = $current = $reasons = [];
        foreach ($found as $entry) {
            foreach ($entry['addresses'] as $address) {
                $use = ['content' => $entry['item']['content_id'], 'locale' => $address['locale']];
                $current[$address['scope'] . mb_strtolower($address['current'])][] = $use;
                if ($entry['item']['action'] === ReleaseRepository::PUBLISH) {
                    $wanted[$address['scope'] . mb_strtolower($address['slug'])][] = $use;
                }
            }
        }
        foreach ($found as $id => $entry) {
            foreach ($entry['item']['action'] === ReleaseRepository::PUBLISH ? $entry['addresses'] : [] as $address) {
                $key = $address['scope'] . mb_strtolower($address['slug']);
                // Wie beim Speichern: Deutsche Adressen gelten in jeder Sprache, Deutsch und Englisch teilen sich eine Liste.
                $meets = static fn (array $other): bool => $other['content'] !== $entry['item']['content_id']
                    && ($other['locale'] === $address['locale'] || in_array('de', [$other['locale'], $address['locale']], true));
                if (array_any($wanted[$key], $meets)) {
                    $reasons[$id][] = self::reason(self::SLUG, ReleaseService::text('slug_twice', $address['slug']));
                } elseif ($address['slug'] !== $address['current'] && array_any($current[$key] ?? [], $meets)) {
                    $reasons[$id][] = self::reason(self::SLUG, ReleaseService::text('slug_swapped', $address['slug']));
                }
                if ($address['new'] && RedirectService::getInstance()->hasManualRule($address['path'])) {
                    $reasons[$id][] = self::reason(self::SLUG, ReleaseService::text('slug_redirect', $address['path']));
                }
            }
        }

        return $reasons;
    }

    /**
     * Wer außer diesem Konto hat den Inhalt gerade im Editor offen?
     *
     * @param array<int, array<string, mixed>> $found
     * @return array<int, string> Eintrag => Name
     */
    private function editing(array $found, int $userId): array
    {
        $contents = $names = [];
        foreach ($found as $id => ['item' => $item]) {
            if ($item['locale'] === '' && EditLockService::supports($item['type'])) {
                $contents[$item['type']][$item['content_id']] = $id;
            }
        }
        foreach ($contents as $type => $ids) {
            foreach (EditLockService::getInstance()->activeEditors((string) $type, array_keys($ids), $userId) as $contentId => $name) {
                $names[$ids[$contentId]] = $name;
            }
        }

        return $names;
    }

    /**
     * Interne Links auf Inhalte, die Besucher nach dem Paket nicht sehen.
     *
     * @param array<int, array<string, mixed>> $found
     * @return array<int, list<string>> Eintrag => Adressen
     */
    private function deadLinks(array $found): array
    {
        $public = $withdrawn = $links = [];
        foreach ($found as $entry) {
            foreach ($entry['addresses'] as $address) {
                $entry['item']['action'] === ReleaseRepository::PUBLISH ? $public[self::path($address['path'])] = true : $withdrawn[self::path($address['path'])] = true;
            }
        }
        $resolver = new InternalLinkResolver();
        $known = [];
        foreach ($found as $id => $entry) {
            if ($entry['item']['action'] !== ReleaseRepository::PUBLISH) {
                continue;
            }
            foreach ($entry['content']->documents() as $field) {
                $value = $entry['fields'][$field] ?? '';
                LinkWalker::walk(is_string($value) ? $value : '', static function (string $url) use (&$links, &$known, $id, $public, $withdrawn, $resolver): ?string {
                    $target = LinkTarget::parse($url);
                    if ($target === null || $target->kind !== LinkTarget::INTERNAL) {
                        return null;
                    }
                    $path = self::path($target->url);
                    if (!isset($known[$path]) && count($known) < self::MAX_LINKS) {
                        $known[$path] = isset($withdrawn[$path]) || (!isset($public[$path]) && $resolver->problem($target) !== '') ? 'dead' : 'ok';
                    }
                    if (($known[$path] ?? '') === 'dead') {
                        $links[$id][$path] = $target->url;
                    }

                    return null;
                });
            }
        }

        return array_map(array_values(...), $links);
    }

    private static function path(string $url): string
    {
        return mb_strtolower(trim(rawurldecode((string) strtok($url, '?')), '/'));
    }

    /**
     * Tabellen, bei denen ein Abbruch Hälften hinterließe.
     *
     * @param list<ReleaseItem> $items
     * @return list<string>
     */
    private function otherEngines(array $items): array
    {
        $tables = self::TABLES;
        foreach ($items as $item) {
            if (ContentWorkflow::isSupportedType($item['type'])) {
                $tables[] = ContentWorkflow::source($item['type'])[0];
                array_push($tables, ...($item['type'] === ContentWorkflow::TYPE_POST ? ['post_revisions'] : []));
            }
        }
        $tables = array_map(fn (string $table): string => $this->db->getPrefix() . $table, array_values(array_unique($tables)));

        // MySQL 8 liefert die Spalten von information_schema großgeschrieben, deshalb mit eigenem Namen.
        return array_map(strval(...), $this->db->get_col(
            "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND ENGINE <> 'InnoDB'
             AND TABLE_NAME IN (" . implode(', ', array_fill(0, count($tables), '?')) . ') ORDER BY TABLE_NAME',
            $tables
        ) ?: []);
    }

    /**
     * Gründe aus Plugins: Liste aus `item` (Nummer des Eintrags, 0 für das ganze Paket) und `text`.
     *
     * @param Report $report
     * @param array<string, mixed> $release
     * @param list<ReleaseItem> $items
     * @return Report
     */
    private function fromPlugins(array $report, array $release, array $items, int $userId): array
    {
        $contents = array_map(static fn (array $item): array => ['item' => $item['id'], 'type' => $item['type'], 'id' => $item['content_id'], 'locale' => $item['locale'], 'action' => $item['action']], $items);
        try {
            $reasons = Hooks::applyFilters(self::FILTER, [], $contents, (int) ($release['id'] ?? 0), $userId);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('content.releases')->warning('Ein Plugin konnte das Release-Paket nicht prüfen.', ['exception' => $e->getMessage()]);
            $reasons = [['item' => 0, 'text' => ReleaseService::text('plugin_failed')]];
        }
        foreach (is_array($reasons) ? $reasons : [] as $reason) {
            $text = is_array($reason) && is_string($reason['text'] ?? null) ? mb_substr(trim(strip_tags($reason['text'])), 0, 300) : '';
            $id = is_array($reason) && is_numeric($reason['item'] ?? null) ? (int) $reason['item'] : 0;
            if ($text !== '') {
                isset($report['items'][$id]) ? $report['items'][$id]['blocks'][] = self::reason(self::PLUGIN, $text) : $report['general'][] = self::reason(self::PLUGIN, $text);
            }
        }

        return $report;
    }

    /** @return Reason */
    private static function reason(string $code, string $text): array
    {
        return ['code' => $code, 'text' => $text];
    }

    /**
     * Alle Gründe als Sätze, mit dem Titel des Inhalts davor.
     *
     * @param Report $report
     * @param array<int, string> $titles Eintrag => Titel
     * @return list<string>
     */
    public static function sentences(array $report, array $titles): array
    {
        $sentences = array_column($report['general'], 'text');
        foreach ($report['items'] as $id => $item) {
            foreach ($item['blocks'] as $reason) {
                $sentences[] = ReleaseService::text('reason_named', $titles[$id] ?? '#' . $id, $reason['text']);
            }
        }

        return $sentences;
    }

    /** @param Report $report @return array<string, int> Grund => Zahl, für `result_json` */
    public static function codes(array $report): array
    {
        return array_count_values([...array_column($report['general'], 'code'), ...array_merge([], ...array_map(static fn (array $item): array => array_column($item['blocks'], 'code'), array_values($report['items'])))]);
    }
}
