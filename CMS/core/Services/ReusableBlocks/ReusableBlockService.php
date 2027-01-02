<?php
/**
 * Wiederverwendbare Editor.js-Blöcke (4.1.0, Bereich 3b – „Synced Snippets“), in der Oberfläche „EditorJS Block
 * Vorlagen“ (Verwaltung) und Block „Vorlagen“ (Editor).
 *
 * Ein Block hat einen Titel und Editor.js-Inhalt je Sprache (`content`, `content_en`). Beiträge, Seiten und andere
 * Blöcke binden ihn über den Editor.js-Block `reusableBlock` mit den Daten `{ "id": 12 }` ein; gerendert wird immer
 * der aktuelle Stand. Der Nutzungsindex (`reusable_block_usage`) wird beim Speichern der Inhalte gepflegt und dient
 * für „Verwendet in“, die Löschwarnung und das Aktualisieren verknüpfter Inhalte (Cache, Suchindex) nach einer
 * Änderung am Block.
 *
 * Rekursionsschutz: Ein Block, der (direkt oder über andere Blöcke) sich selbst einbindet, wird beim Speichern
 * abgelehnt; beim Rendern bricht der Dienst zusätzlich bei Wiederholung oder ab Tiefe 3 ab (Frontend: nichts,
 * Editor-Vorschau: Hinweis).
 *
 * Datenbank, Uhr, Sanitizer, Renderer und die Folgeaktion nach Änderungen lassen sich für Tests ersetzen.
 *
 * @package CMSv2\Core\Services\ReusableBlocks
 */

declare(strict_types=1);

namespace CMS\Services\ReusableBlocks;

use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Access\BlockRules;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\ContentEditPermission;
use CMS\Services\EditorJs\EditorJsBlockIdentity;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\EditorJs\EditorJsSanitizer;
use CMS\Services\FeatureHooks\ReusableBlockHooks;

if (!defined('ABSPATH')) {
    exit;
}

final class ReusableBlockService
{
    public const BLOCK_TYPE = 'reusableBlock';
    public const CONTENT_TYPE = 'reusable_block';
    public const STATUS_ACTIVE = 'active';
    public const MAX_DEPTH = 3;
    public const REVISION_LIMIT = 20;
    public const TITLE_MAX = 150;
    /** Größte Nummer, die Tabelle und Nutzungsindex aufnehmen (INT UNSIGNED) */
    private const MAX_ID = 4294967295;

    /** Inhaltsarten, deren Verwendungen „Verwendet in“ auflöst. */
    private const USAGE_TABLES = [
        'post' => ['table' => 'posts', 'edit' => '/admin/posts?action=edit&id=', 'label' => 'Beitrag'],
        'page' => ['table' => 'pages', 'edit' => '/admin/pages?action=edit&id=', 'label' => 'Seite'],
        'content_entry' => ['table' => 'content_entries', 'edit' => '/admin/content-entries?action=edit&id=', 'label' => 'Eintrag'],
        'download' => ['table' => 'downloads_items', 'edit' => '/admin/downloads?action=edit&id=', 'label' => 'Download'],
        self::CONTENT_TYPE => ['table' => 'reusable_blocks', 'edit' => '/admin/reusable-blocks?action=edit&id=', 'label' => 'Vorlage'],
    ];

    private const SAVE_HOOKS = ['post' => 'cms_after_post_save', 'page' => 'cms_after_page_save', 'content_entry' => 'cms_after_content_entry_save'];

    private static ?self $instance = null;

    /** @var array<string, array<int, object|null>> zuletzt ermittelte Vorlagen je Inhalt, siehe `includedBlocks()` */
    private array $included = [];
    /** @var array<int, array<string, mixed>|null>|null Vorlagen der laufenden Ausgabe, siehe `preload()`; null außerhalb */
    private ?array $preloaded = null;

    /** @var list<int> IDs der gerade gerenderten Blöcke (Rekursionsschutz) */
    private static array $renderStack = [];

    private Database $db;
    private string $prefix;
    /** @var \Closure(): int */
    private \Closure $clock;
    /** @var \Closure(string, list<string>=): string Editor.js-JSON bereinigen, dazu die bisherigen Texte */
    private \Closure $sanitizer;
    /** @var \Closure(string): string Editor.js-JSON → HTML */
    private \Closure $renderer;
    /** @var \Closure(int, list<array{type:string,id:int}>): void nach Änderung/Löschen eines Blocks */
    private \Closure $onChanged;

    public function __construct(
        ?Database $db = null,
        ?\Closure $clock = null,
        ?\Closure $sanitizer = null,
        ?\Closure $renderer = null,
        ?\Closure $onChanged = null
    ) {
        $this->db = $db ?? Database::instance();
        $this->prefix = $this->db->getPrefix();
        $this->clock = $clock ?? static fn (): int => time();
        $this->sanitizer = $sanitizer ?? static fn (string $json, array $known = []): string => EditorJsBlockIdentity::stripJson((new EditorJsSanitizer())->sanitizeKeeping($json, $known));
        $this->renderer = $renderer ?? static fn (string $json): string => \CMS\Services\EditorService::getInstance()->renderContent($json);
        $this->onChanged = $onChanged ?? \Closure::fromCallable([self::class, 'refreshLinkedContent']);
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    // ── Reine Hilfen ────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * IDs aller eingebundenen Blöcke in einem Editor.js-Inhalt (auch in verschachtelten Blöcken, z. B. Spalten).
     *
     * @param string|array<mixed> $content
     * @return list<int>
     */
    public static function extractBlockIds(string|array $content): array
    {
        if (is_string($content)) {
            $content = trim($content);
            if ($content === '' || ($content[0] !== '{' && $content[0] !== '[')) {
                return [];
            }
            $decoded = json_decode($content, true);
            if (!is_array($decoded)) {
                return [];
            }
            $content = $decoded;
        }
        $ids = [];
        self::collectIds($content, $ids);

        return array_keys($ids);
    }

    /**
     * In jeder Tiefe und Schreibweise, denn die Website zeigt eine Vorlage auch ganz innen und in alter Schreibweise. Begrenzt ist die Tiefe durch das Lesen des JSON.
     *
     * @param array<mixed> $node
     * @param array<int, true> $ids
     */
    private static function collectIds(array $node, array &$ids): void
    {
        if (EditorJsContentNormalizer::blockType($node) === self::BLOCK_TYPE && is_array($node['data'] ?? null)) {
            $id = self::normalizeId($node['data']['id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        foreach ($node as $value) {
            if (is_array($value)) {
                self::collectIds($value, $ids);
            } elseif (is_string($value) && $value !== '' && ($value[0] === '{' || $value[0] === '[') && str_contains($value, self::BLOCK_TYPE)) {
                // Verschachtelte Editor.js-Inhalte, die als JSON-Zeichenkette gespeichert sind (z. B. Spalten-Blöcke).
                $decoded = json_decode($value, true);
                if (is_array($decoded)) {
                    self::collectIds($decoded, $ids);
                }
            }
        }
    }

    public static function normalizeId(mixed $value): int
    {
        $id = is_string($value) && preg_match('/^\d{1,10}$/', trim($value)) === 1 ? (int) trim($value) : $value;

        return is_int($id) && $id > 0 && $id <= self::MAX_ID ? $id : 0;
    }

    /**
     * Sanitizer des Editor.js-Blocks: nur die ID bleibt erhalten.
     *
     * @param array<string, mixed> $data
     * @return array{id: int}
     */
    public static function sanitizeBlockData(array $data): array
    {
        return ['id' => self::normalizeId($data['id'] ?? 0)];
    }

    /**
     * Würde Block $blockId einen Kreis bilden, wenn er $includedIds einbindet? $contentOf liefert den Inhalt
     * (beide Sprachen zusammen) eines anderen Blocks.
     *
     * @param list<int> $includedIds
     * @param callable(int): string $contentOf
     */
    public static function createsCycle(int $blockId, array $includedIds, callable $contentOf, int $maxNodes = 500): bool
    {
        $queue = $includedIds;
        $seen = [];
        while ($queue !== [] && count($seen) < $maxNodes) {
            $current = (int) array_shift($queue);
            if ($current === $blockId && $blockId > 0) {
                return true;
            }
            if ($current <= 0 || isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            foreach (self::extractBlockIds($contentOf($current)) as $next) {
                $queue[] = $next;
            }
        }

        return false;
    }

    /**
     * Längste Kette eingebundener Vorlagen ab $ids (jede Vorlage zählt eine Ebene). Zyklen sind vorher ausgeschlossen;
     * $guard begrenzt die Rekursion trotzdem.
     *
     * @param list<int> $ids
     */
    public static function chainDepth(array $ids, callable $contentOf, int $guard = 10): int
    {
        $max = 0;
        foreach (array_unique($ids) as $id) {
            if ((int) $id <= 0 || $guard <= 0) {
                continue;
            }
            $max = max($max, 1 + self::chainDepth(self::extractBlockIds($contentOf((int) $id)), $contentOf, $guard - 1));
        }

        return $max;
    }

    public static function hasBlocks(?string $json): bool
    {
        $json = trim((string) $json);
        if ($json === '') {
            return false;
        }
        $decoded = json_decode($json, true);

        return is_array($decoded) && is_array($decoded['blocks'] ?? null) && $decoded['blocks'] !== [];
    }

    // ── Rendern ─────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * HTML eines Blocks in der gewünschten Sprache (EN fällt auf DE zurück, wenn `content_en` leer ist).
     *
     * @param string $mode `frontend` oder `preview` (Editor-Vorschau mit Hinweisen statt leerer Ausgabe)
     */
    public function render(int $id, string $locale = 'de', string $mode = 'frontend'): string
    {
        $preview = $mode === 'preview';
        if ($id <= 0) {
            return $preview ? self::notice('Bitte eine Vorlage auswählen.') : '';
        }
        if (in_array($id, self::$renderStack, true) || count(self::$renderStack) >= self::MAX_DEPTH) {
            $this->logWarning('Wiederverwendbarer Block wurde wegen Rekursion nicht gerendert.', ['block_id' => $id, 'stack' => self::$renderStack]);

            return $preview ? self::notice(sprintf('Vorlage #%d bindet sich selbst ein oder ist zu tief verschachtelt (höchstens %d Ebenen) und wird nicht angezeigt.', $id, self::MAX_DEPTH)) : '';
        }

        $block = $this->preloaded($id);
        if ($block === null) {
            return $preview ? self::notice(sprintf('Vorlage #%d existiert nicht mehr. Im Frontend erscheint an dieser Stelle nichts.', $id)) : '';
        }

        // Die Regel am einbindenden Block hat filterBlocks() im Text schon ausgewertet; hier gelten die Regeln innerhalb der Vorlage.
        $content = self::contentFor($block, $locale);
        $content = $preview ? $content : ContentAccess::filterBlocks($content);
        self::$renderStack[] = $id;
        try {
            $html = ($this->renderer)($content);
        } catch (\Throwable $e) {
            $this->logWarning('Wiederverwendbarer Block konnte nicht gerendert werden.', ['block_id' => $id, 'exception' => $e->getMessage()]);
            $html = '';
        } finally {
            array_pop(self::$renderStack);
        }
        if (trim($html) === '') {
            return $preview ? self::notice(sprintf('Vorlage „%s“ ist leer.', $block['title'])) : '';
        }

        return '<div class="cms-reusable-block" data-reusable-block="' . $id . '">' . $html . '</div>';
    }

    /**
     * Editor.js-Inhalt einer Vorlage für den Suchindex (EN fällt auf DE zurück). Verschachtelte Vorlagen löst
     * SiteSearchService::plainText() rekursiv auf; Wiederholung und Tiefe > MAX_DEPTH ergeben leeren Text.
     *
     * @param array<string, mixed> $data Blockdaten `{ id }`
     */
    public function searchContent(array $data, string $locale = 'de'): string
    {
        $id = self::normalizeId($data['id'] ?? 0);
        if ($id <= 0 || in_array($id, self::$renderStack, true) || count(self::$renderStack) >= self::MAX_DEPTH) {
            return '';
        }
        $block = $this->find($id);
        if ($block === null) {
            return '';
        }
        // Der Suchindex ist für alle derselbe.
        $content = ContentAccess::withoutRuledBlocks(self::contentFor($block, $locale));
        self::$renderStack[] = $id;
        try {
            return \CMS\Services\SiteSearchService::plainText($content, $locale);
        } finally {
            array_pop(self::$renderStack);
        }
    }

    /** @param array{content: string, content_en: ?string} $block Inhalt in der Sprache, ohne englische Fassung der deutsche */
    private static function contentFor(array $block, string $locale): string
    {
        return $locale === 'en' && self::hasBlocks($block['content_en']) ? (string) $block['content_en'] : $block['content'];
    }

    private static function notice(string $text): string
    {
        return '<div class="cms-reusable-block cms-reusable-block--notice"><p class="text-secondary mb-0">'
            . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p></div>';
    }

    // ── Lesen ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @return array{id:int,title:string,content:string,content_en:?string,status:string,created_by:int,updated_by:int,created_at:string,updated_at:string}|null
     */
    public function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        try {
            $row = $this->db->get_row(
                "SELECT * FROM {$this->prefix}reusable_blocks WHERE id = ? AND status = ? LIMIT 1",
                [$id, self::STATUS_ACTIVE]
            );
        } catch (\Throwable $e) {
            $this->logWarning('Wiederverwendbarer Block konnte nicht geladen werden.', ['block_id' => $id, 'exception' => $e->getMessage()]);

            return null;
        }

        return $row !== null ? self::fromRow($row) : null;
    }

    /** @return array{id:int,title:string,content:string,content_en:?string,status:string,created_by:int,updated_by:int,created_at:string,updated_at:string} */
    private static function fromRow(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'title' => (string) ($row->title ?? ''),
            'content' => (string) ($row->content ?? ''),
            'content_en' => isset($row->content_en) ? (string) $row->content_en : null,
            'status' => (string) ($row->status ?? self::STATUS_ACTIVE),
            'created_by' => (int) ($row->created_by ?? 0),
            'updated_by' => (int) ($row->updated_by ?? 0),
            'created_at' => (string) ($row->created_at ?? ''),
            'updated_at' => (string) ($row->updated_at ?? ''),
        ];
    }

    /**
     * Lädt die Vorlagen eines Dokuments vor der Ausgabe zusammen, statt jede einzeln (4.5.0). Eingebundene folgen beim ersten Bedarf, eine
     * Abfrage je Ebene. Nach der Ausgabe `forgetPreloaded()` aufrufen: Danach liest jeder Zugriff wieder den gespeicherten Stand.
     *
     * @param list<int> $ids
     */
    public function preload(array $ids): void
    {
        $this->preloaded = [];
        $this->loadMissing($ids);
    }

    public function forgetPreloaded(): void
    {
        $this->preloaded = null;
    }

    /** @return array<string, mixed>|null wie `find()` */
    private function preloaded(int $id): ?array
    {
        if ($this->preloaded !== null && !array_key_exists($id, $this->preloaded)) {
            $this->loadMissing([$id, ...self::extractBlockIds(array_map(static fn (?array $block): array => [$block['content'] ?? '', $block['content_en'] ?? ''], $this->preloaded))]);
        }

        return $this->preloaded !== null && array_key_exists($id, $this->preloaded) ? $this->preloaded[$id] : $this->find($id);
    }

    /** @param list<int> $ids */
    private function loadMissing(array $ids): void
    {
        foreach (array_chunk(array_values(array_diff(array_unique($ids), array_keys($this->preloaded ?? []))), 500) as $list) {
            try {
                $rows = $this->db->get_results("SELECT * FROM {$this->prefix}reusable_blocks WHERE id IN (" . implode(',', array_fill(0, count($list), '?')) . ') AND status = ?', [...$list, self::STATUS_ACTIVE]) ?: [];
            } catch (\Throwable $e) {
                $this->logWarning('Wiederverwendbare Blöcke konnten nicht geladen werden.', ['exception' => $e->getMessage()]);

                return;
            }
            $this->preloaded = array_fill_keys($list, null) + ($this->preloaded ?? []);
            foreach ($rows as $row) {
                $this->preloaded[(int) $row->id] = self::fromRow($row);
            }
        }
    }

    /**
     * Alle aktiven Blöcke mit Zahl der Verwendungen, optional gefiltert.
     *
     * @return list<array{id:int,title:string,updated_at:string,usage_count:int,has_en:bool}>
     */
    public function all(string $search = ''): array
    {
        $where = 'b.status = ?';
        $params = [self::STATUS_ACTIVE];
        $search = trim($search);
        if ($search !== '') {
            $where .= ' AND b.title LIKE ?';
            $params[] = '%' . addcslashes($search, '%_\\') . '%';
        }
        try {
            $rows = $this->db->get_results(
                "SELECT b.id, b.title, b.updated_at, b.content_en,
                        (SELECT COUNT(*) FROM {$this->prefix}reusable_block_usage u WHERE u.block_id = b.id) AS usage_count
                 FROM {$this->prefix}reusable_blocks b
                 WHERE {$where}
                 ORDER BY b.title ASC, b.id ASC
                 LIMIT 500",
                $params
            ) ?: [];
        } catch (\Throwable $e) {
            $this->logWarning('Liste der wiederverwendbaren Blöcke konnte nicht geladen werden.', ['exception' => $e->getMessage()]);

            return [];
        }

        return array_map(static fn (object $row): array => [
            'id' => (int) $row->id,
            'title' => (string) ($row->title ?? ''),
            'updated_at' => (string) ($row->updated_at ?? ''),
            'usage_count' => (int) ($row->usage_count ?? 0),
            'has_en' => self::hasBlocks(isset($row->content_en) ? (string) $row->content_en : ''),
        ], $rows);
    }

    /**
     * Auswahl im Editor (ID, Titel).
     *
     * @return list<array{id:int,title:string}>
     */
    public function choices(string $search = ''): array
    {
        return array_map(static fn (array $block): array => ['id' => $block['id'], 'title' => $block['title']], $this->all($search));
    }

    /**
     * Wo wird der Block verwendet?
     *
     * @return list<array{type:string,id:int,title:string,edit_url:string,label:string}>
     */
    public function usages(int $blockId): array
    {
        if ($blockId <= 0) {
            return [];
        }
        // Nach dem Update fehlen ältere Fundorte, bis der Index einmal neu aufgebaut ist (4.5.1).
        try {
            ReusableBlockHooks::ensureIndexed();
        } catch (\Throwable $e) {
            $this->logWarning('Nutzungsindex konnte nicht neu aufgebaut werden.', ['block_id' => $blockId, 'exception' => $e->getMessage()]);
        }
        try {
            $rows = $this->db->get_results(
                "SELECT content_type, content_id FROM {$this->prefix}reusable_block_usage WHERE block_id = ? ORDER BY content_type, content_id",
                [$blockId]
            ) ?: [];
        } catch (\Throwable $e) {
            $this->logWarning('Verwendungen konnten nicht gelesen werden.', ['block_id' => $blockId, 'exception' => $e->getMessage()]);

            return [];
        }
        $result = [];
        foreach ($rows as $row) {
            $type = (string) $row->content_type;
            $id = (int) $row->content_id;
            $meta = self::USAGE_TABLES[$type] ?? null;
            $title = '';
            if ($meta !== null) {
                try {
                    $title = (string) ($this->db->get_var("SELECT title FROM {$this->prefix}{$meta['table']} WHERE id = ? LIMIT 1", [$id]) ?? '');
                } catch (\Throwable) {
                    $title = '';
                }
            }
            $result[] = [
                'type' => $type,
                'id' => $id,
                'title' => $title !== '' ? $title : '#' . $id,
                'edit_url' => $meta !== null ? $meta['edit'] . $id : '',
                'label' => $meta['label'] ?? $type,
            ];
        }

        return $result;
    }

    /**
     * Editor.js-Blöcke eines Blocks für „In normale Blöcke umwandeln“ (ohne Block-IDs, damit Editor.js neue vergibt).
     *
     * @return list<array<string, mixed>>
     */
    public function blocksForConversion(int $id, string $locale = 'de'): array
    {
        $block = $this->find($id);
        if ($block === null) {
            return [];
        }
        $json = self::contentFor($block, $locale);
        $decoded = json_decode($json, true);
        $blocks = is_array($decoded) && is_array($decoded['blocks'] ?? null) ? $decoded['blocks'] : [];
        $result = [];
        foreach ($blocks as $item) {
            if (!is_array($item) || !is_string($item['type'] ?? null)) {
                continue;
            }
            unset($item['id']);
            $result[] = $item;
        }

        return $result;
    }

    // ── Schreiben ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Texte beider Sprachen einer Vorlage oder Fassung (4.5.1).
     *
     * @param array<string,mixed> $block
     * @return array{string, string}
     */
    public static function texts(array $block): array
    {
        return [(string) ($block['content'] ?? ''), (string) ($block['content_en'] ?? '')];
    }

    /**
     * Anlegen ($id = 0) oder Ändern. Vor einer Änderung wird der bisherige Stand als Revision gesichert.
     *
     * @param list<string> $known weitere Texte, deren Blöcke ohne Plugin bleiben, etwa die einer Fassung (4.5.1); der bisherige Stand zählt immer
     * @return array{success: bool, id?: int, error?: string, message?: string}
     */
    public function save(int $id, string $title, string $content, ?string $contentEn, int $userId, array $known = []): array
    {
        return ApprovalRunService::exclusiveTemplate(
            fn (): array => $id > 0 ? $this->linkedContent($id) : [],
            fn (): array => $this->write($id, $title, $content, $contentEn, $userId, $known)
        );
    }

    /** @param list<string|null> $known @return array{success: bool, id?: int, error?: string, message?: string} */
    private function write(int $id, string $title, string $content, ?string $contentEn, int $userId, array $known): array
    {
        $title = self::cleanTitle($title);
        if ($title === '') {
            return ['success' => false, 'error' => 'Bitte einen Titel angeben.'];
        }
        $existing = $id > 0 ? $this->find($id) : null;
        if ($id > 0 && $existing === null) {
            return ['success' => false, 'error' => 'Die Vorlage existiert nicht mehr.'];
        }
        // Blöcke, deren Plugin gerade fehlt, bleiben wie bei Einträgen und Sprachfassungen (4.5.1).
        $known = [...$known, ...self::texts($existing ?? [])];
        $content = ($this->sanitizer)($content !== '' ? $content : '{"blocks":[]}', $known);
        $contentEn = $contentEn !== null && trim($contentEn) !== '' ? ($this->sanitizer)($contentEn, $known) : null;
        if ($contentEn !== null && !self::hasBlocks($contentEn)) {
            $contentEn = null;
        }

        $included = array_values(array_unique(array_merge(self::extractBlockIds($content), self::extractBlockIds((string) $contentEn))));
        if ($id > 0 && in_array($id, $included, true)) {
            return ['success' => false, 'error' => 'Eine Vorlage kann sich nicht selbst einbinden.'];
        }
        if ($id > 0 && self::createsCycle($id, $included, fn (int $other): string => $this->combinedContent($other))) {
            return ['success' => false, 'error' => 'Die Vorlage würde sich über eine eingebundene Vorlage selbst einbinden.'];
        }
        // FUN-410-05: Die Tiefe wird schon beim Speichern geprüft – sonst fehlen tiefere Ebenen im Frontend still.
        $depth = ($id > 0 ? $this->ancestorDepth($id) : 0) + 1 + self::chainDepth($included, fn (int $other): string => $this->combinedContent($other));
        if ($depth > self::MAX_DEPTH) {
            return ['success' => false, 'error' => sprintf('Die Vorlage wäre zu tief verschachtelt (%d Ebenen, höchstens %d). Bitte eine Ebene entfernen.', $depth, self::MAX_DEPTH)];
        }

        $now = $this->now();
        try {
            if ($existing === null) {
                $id = $this->insertUnused([$title, $content, $contentEn, self::STATUS_ACTIVE, $userId ?: null, $userId ?: null, $now, $now]);
                $this->syncUsage(self::CONTENT_TYPE, $id, [$content, (string) $contentEn]);
                $this->fireHook('cms_reusable_block_saved', $id);

                return ['success' => true, 'id' => $id, 'message' => 'Vorlage angelegt.'];
            }

            $sameText = $existing['content'] === $content && ($existing['content_en'] ?? null) === $contentEn;
            if ($sameText && $existing['title'] === $title) {
                return ['success' => true, 'id' => $id, 'message' => 'Keine Änderungen.'];
            }
            $refused = $sameText ? null : BlockRules::templateRefusal(self::texts($existing), [$content, (string) $contentEn], $userId);
            if ($refused !== null) {
                return $refused;
            }
            if (!$sameText && $this->heldContents($id) > 0) {
                return ['success' => false, 'error' => ContentDraftService::text('held_block')];
            }
            $this->addRevision($existing, $userId);
            $this->db->execute(
                "UPDATE {$this->prefix}reusable_blocks SET title = ?, content = ?, content_en = ?, updated_by = ?, updated_at = ? WHERE id = ?",
                [$title, $content, $contentEn, $userId ?: null, $now, $id]
            );
            $this->syncUsage(self::CONTENT_TYPE, $id, [$content, (string) $contentEn]);
        } catch (\Throwable $e) {
            $this->logWarning('Wiederverwendbarer Block konnte nicht gespeichert werden.', ['block_id' => $id, 'exception' => $e->getMessage()]);

            return ['success' => false, 'error' => 'Die Vorlage konnte nicht gespeichert werden.'];
        }

        if (!$sameText) {
            ApprovalRunService::templateChanged($this->linkedContent($id), $userId);
        }
        $this->fireHook('cms_reusable_block_saved', $id);
        $this->notifyChanged($id);

        return ['success' => true, 'id' => $id, 'message' => 'Vorlage gespeichert. Beiträge und Seiten, die sie nutzen, zeigen sofort den neuen Stand.'];
    }

    /**
     * @return array{success: bool, id?: int, error?: string, message?: string}
     */
    public function duplicate(int $id, int $userId): array
    {
        $block = $this->find($id);
        if ($block === null) {
            return ['success' => false, 'error' => 'Die Vorlage existiert nicht mehr.'];
        }
        $title = self::cleanTitle($block['title'] . ' (Kopie)');
        $result = $this->save(0, $title, $block['content'], $block['content_en'], $userId, self::texts($block));
        if (!empty($result['success'])) {
            $result['message'] = 'Kopie angelegt.';
        }

        return $result;
    }

    /**
     * Löschen. Wird der Block noch verwendet, ist eine Bestätigung nötig; die Inhalte zeigen danach an der Stelle
     * nichts mehr (Editor: Hinweis).
     *
     * @return array{success: bool, error?: string, message?: string, needs_confirmation?: bool, usages?: list<array<string, mixed>>}
     */
    public function delete(int $id, bool $confirmed): array
    {
        return ApprovalRunService::exclusiveTemplate(fn (): array => $this->linkedContent($id), fn (): array => $this->remove($id, $confirmed));
    }

    /** @return array{success: bool, error?: string, message?: string, needs_confirmation?: bool, usages?: list<array<string, mixed>>} */
    private function remove(int $id, bool $confirmed): array
    {
        if ($this->find($id) === null) {
            return ['success' => false, 'error' => 'Die Vorlage existiert nicht mehr.'];
        }
        if ($this->heldContents($id) > 0) {
            return ['success' => false, 'error' => ContentDraftService::text('held_block_delete')];
        }
        $usages = $this->usages($id);
        if ($usages !== [] && !$confirmed) {
            return [
                'success' => false,
                'needs_confirmation' => true,
                'usages' => $usages,
                'error' => sprintf('Die Vorlage wird an %d Stelle(n) verwendet. Bitte das Löschen bestätigen – dort erscheint danach nichts mehr.', count($usages)),
            ];
        }
        // FUN-410-06: auch mittelbar verknüpfte Inhalte (Beitrag → Vorlage B → diese Vorlage) neu indizieren.
        $linked = $this->linkedContent($id);
        try {
            $this->db->execute("DELETE FROM {$this->prefix}reusable_block_revisions WHERE block_id = ?", [$id]);
            $this->db->execute("DELETE FROM {$this->prefix}reusable_blocks WHERE id = ?", [$id]);
            // Einbindungen durch den gelöschten Block und Verweise auf ihn (IDs werden nie neu vergeben).
            $this->db->execute("DELETE FROM {$this->prefix}reusable_block_usage WHERE content_type = ? AND content_id = ?", [self::CONTENT_TYPE, $id]);
            $this->db->execute("DELETE FROM {$this->prefix}reusable_block_usage WHERE block_id = ?", [$id]);
        } catch (\Throwable $e) {
            $this->logWarning('Wiederverwendbarer Block konnte nicht gelöscht werden.', ['block_id' => $id, 'exception' => $e->getMessage()]);

            return ['success' => false, 'error' => 'Die Vorlage konnte nicht gelöscht werden.'];
        }
        ApprovalRunService::templateChanged($linked, ContentEditPermission::currentUserId());
        $this->fireHook('cms_reusable_block_deleted', $id);
        try {
            ($this->onChanged)($id, $linked);
        } catch (\Throwable $e) {
            $this->logWarning('Verknüpfte Inhalte konnten nach dem Löschen nicht aktualisiert werden.', ['block_id' => $id, 'exception' => $e->getMessage()]);
        }

        return ['success' => true, 'message' => 'Vorlage gelöscht.'];
    }

    // ── Verlauf ─────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @return list<array{id:int,title:string,created_at:string,created_by_name:string}>
     */
    public function revisions(int $blockId): array
    {
        try {
            $rows = $this->db->get_results(
                "SELECT r.id, r.title, r.created_at, COALESCE(NULLIF(u.display_name, ''), u.username, '') AS created_by_name
                 FROM {$this->prefix}reusable_block_revisions r
                 LEFT JOIN {$this->prefix}users u ON u.id = r.created_by
                 WHERE r.block_id = ?
                 ORDER BY r.created_at DESC, r.id DESC
                 LIMIT " . self::REVISION_LIMIT,
                [$blockId]
            ) ?: [];
        } catch (\Throwable $e) {
            $this->logWarning('Verlauf konnte nicht gelesen werden.', ['block_id' => $blockId, 'exception' => $e->getMessage()]);

            return [];
        }

        return array_map(static fn (object $row): array => [
            'id' => (int) $row->id,
            'title' => (string) ($row->title ?? ''),
            'created_at' => (string) ($row->created_at ?? ''),
            'created_by_name' => (string) ($row->created_by_name ?? ''),
        ], $rows);
    }

    /**
     * Stellt eine Fassung wieder her (der aktuelle Stand wird vorher selbst zur Revision).
     *
     * @return array{success: bool, id?: int, error?: string, message?: string}
     */
    public function restoreRevision(int $blockId, int $revisionId, int $userId): array
    {
        try {
            $row = $this->db->get_row(
                "SELECT title, content, content_en FROM {$this->prefix}reusable_block_revisions WHERE id = ? AND block_id = ? LIMIT 1",
                [$revisionId, $blockId]
            );
        } catch (\Throwable) {
            $row = null;
        }
        if ($row === null) {
            return ['success' => false, 'error' => 'Diese Fassung gibt es nicht mehr.'];
        }
        $current = $this->find($blockId);
        if ($current === null) {
            return ['success' => false, 'error' => 'Die Vorlage existiert nicht mehr.'];
        }
        $result = $this->save($blockId, (string) ($row->title ?: $current['title']), (string) $row->content, isset($row->content_en) ? (string) $row->content_en : null, $userId, self::texts((array) $row));
        if (!empty($result['success'])) {
            $result['message'] = trim('Fassung wiederhergestellt. ' . BlockRules::restoreNotice(self::texts($current), [(string) $row->content, (string) $row->content_en]));
        }

        return $result;
    }

    // ── Nutzungsindex ───────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Verwendungen eines Inhalts neu schreiben (nach dem Speichern).
     *
     * @param list<string> $contents Editor.js-Inhalte des Inhalts (z. B. DE und EN)
     */
    public function syncUsage(string $contentType, int $contentId, array $contents): void
    {
        if ($contentId <= 0 || preg_match('/^[a-z_]{1,30}$/', $contentType) !== 1) {
            return;
        }
        try {
            $this->syncUsages($contentType, [$contentId => $contents]);
        } catch (\Throwable $e) {
            $this->logWarning('Nutzungsindex konnte nicht aktualisiert werden.', ['type' => $contentType, 'id' => $contentId, 'exception' => $e->getMessage()]);
        }
    }

    /**
     * Wie `syncUsage()` für viele Inhalte einer Art, mit gleich wenigen Abfragen (4.5.0). Fehler kommen beim Aufrufer an.
     *
     * @param array<int, list<string>> $contents Nummer des Inhalts => Texte
     */
    public function syncUsages(string $contentType, array $contents): void
    {
        if ($contents === []) {
            return;
        }
        $known = [];
        foreach ($this->db->get_results("SELECT content_id, block_id FROM {$this->prefix}reusable_block_usage WHERE content_type = ? AND content_id IN (" . implode(', ', array_fill(0, count($contents), '?')) . ')', [$contentType, ...array_keys($contents)]) ?: [] as $row) {
            $known[(int) $row->content_id][] = (int) $row->block_id;
        }
        $added = $gone = [];
        foreach ($contents as $contentId => $texts) {
            $ids = array_unique(array_merge(...array_map(self::extractBlockIds(...), array_values($texts)), ...[[]]));
            array_push($added, ...array_map(static fn (int $blockId): array => [$blockId, $contentType, $contentId], array_values(array_diff($ids, $known[$contentId] ?? []))));
            $gone[$contentId] = array_values(array_diff($known[$contentId] ?? [], $ids));
        }
        // Erst ergänzen, dann entfernen: Fehlte eine Zeile, gälte die Vorlage als unbenutzt und ließe sich ohne Freigabe ändern (4.5.0).
        foreach (array_chunk($added, 500) as $list) {
            $this->db->execute("INSERT INTO {$this->prefix}reusable_block_usage (block_id, content_type, content_id) VALUES " . implode(', ', array_fill(0, count($list), '(?, ?, ?)')), array_merge(...$list));
        }
        foreach ($gone as $contentId => $ids) {
            foreach (array_chunk($ids, 500) as $list) {
                $this->db->execute("DELETE FROM {$this->prefix}reusable_block_usage WHERE content_type = ? AND content_id = ? AND block_id IN (" . implode(', ', array_fill(0, count($list), '?')) . ')', [$contentType, $contentId, ...$list]);
            }
        }
    }

    public function removeUsage(string $contentType, int $contentId): void
    {
        try {
            $this->db->execute(
                "DELETE FROM {$this->prefix}reusable_block_usage WHERE content_type = ? AND content_id = ?",
                [$contentType, $contentId]
            );
        } catch (\Throwable $e) {
            $this->logWarning('Nutzungsindex konnte nicht bereinigt werden.', ['type' => $contentType, 'id' => $contentId, 'exception' => $e->getMessage()]);
        }
    }

    /**
     * Wie viele Vorlagen-Ebenen liegen über $blockId (Vorlagen, die ihn – auch mittelbar – einbinden)?
     */
    private function ancestorDepth(int $blockId, int $guard = 10): int
    {
        if ($guard <= 0) {
            return 0;
        }
        try {
            $parents = array_map('intval', $this->db->get_col(
                "SELECT DISTINCT content_id FROM {$this->prefix}reusable_block_usage WHERE content_type = ? AND block_id = ?",
                [self::CONTENT_TYPE, $blockId]
            ) ?: []);
        } catch (\Throwable) {
            return 0;
        }
        $max = 0;
        foreach ($parents as $parent) {
            if ($parent > 0 && $parent !== $blockId) {
                $max = max($max, 1 + $this->ancestorDepth($parent, $guard - 1));
            }
        }

        return $max;
    }

    /**
     * Vorlage unter einer Nummer anlegen, auf die noch nichts verweist (4.5.0). Sonst erschiene sie in einem fremden Inhalt, der die
     * Nummer schon vorher nannte, auch in einem veröffentlichten und ohne Freigabe.
     *
     * @param array{string, string, ?string, string, ?int, ?int, string, string} $values
     */
    private function insertUnused(array $values): int
    {
        $insert = function (?int $id) use ($values): int {
            $this->db->execute(
                "INSERT INTO {$this->prefix}reusable_blocks (id, title, content, content_en, status, created_by, updated_by, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$id, ...$values]
            );

            return (int) $this->db->lastInsertId();
        };
        $id = $insert(null);
        $usage = "{$this->prefix}reusable_block_usage";
        if ((int) $this->db->get_var("SELECT COUNT(*) FROM {$usage} WHERE block_id = ?", [$id]) === 0) {
            return $id;
        }
        $free = (int) $this->db->get_var("SELECT MIN(u.block_id) + 1 FROM {$usage} u LEFT JOIN {$usage} n ON n.block_id = u.block_id + 1 WHERE u.block_id >= ? AND n.block_id IS NULL", [$id]);
        $this->db->execute("DELETE FROM {$this->prefix}reusable_blocks WHERE id = ?", [$id]);

        return $insert($free) ?: $free;
    }

    /**
     * Freigabepflicht (4.5.0): Stand aller Vorlagen, die ein Inhalt oder seine Arbeitsfassung einbindet, auch mittelbar. Eine Freigabe
     * veröffentlicht ihren Text mit, deshalb gehört er zu dem, was geprüft wurde.
     *
     * @param bool $fresh false: Der Stand, den dieselbe Anfrage schon ermittelt hat, genügt. Nur zum Anzeigen, nie zum Vergleichen.
     * @return string 12 Zeichen; leer ohne Freigabepflicht oder ohne Vorlagen
     */
    public function reviewState(string $contentType, int $contentId, bool $fresh = true): string
    {
        $texts = array_map(self::fingerprint(...), PublishGate::instance()->isActive() ? $this->includedBlocks($contentType, $contentId, [], $fresh) : []);
        ksort($texts);

        return $texts === [] ? '' : substr(md5((string) json_encode($texts)), 0, 12);
    }

    /** Prüfsumme über den Text einer Vorlage in beiden Sprachen; leer, wenn es sie nicht gibt. */
    private static function fingerprint(?object $row): string
    {
        return $row === null ? '' : md5(self::bothLanguages((array) $row));
    }

    /**
     * Freigabepflicht (4.5.0): Was ein Editorfenster beim Öffnen von den Vorlagen des Inhalts zeigt, je Vorlage, für `unseen()`.
     *
     * @param list<string> $contents Texte aus dem Formular, die noch nicht gespeichert sind
     * @param bool $fresh wie bei `reviewState()`
     */
    public function shownState(string $contentType, int $contentId, array $contents = [], bool $fresh = true): string
    {
        $blocks = array_map(static fn (?object $row): string => substr(self::fingerprint($row), 0, 12), $this->includedBlocks($contentType, $contentId, $contents, $fresh));

        return (string) json_encode(['at' => $this->now(), 'blocks' => (object) $blocks]);
    }

    /**
     * Enthält der Inhalt eine Vorlage, deren jetzigen Text dieses Fenster nicht gezeigt hat (4.5.0)? Vorlagen, die erst im Fenster dazukamen,
     * zählen, wenn sie danach geändert wurden. Eigene Änderungen kennt das Konto; ohne Angabe gilt alles Fremde als nicht gelesen.
     *
     * @param string $shown Wert aus `shownState()`
     * @param list<string> $contents wie bei `shownState()`
     * @param list<string>|null $published Texte eines öffentlichen Inhalts: Nur Vorlagen, die darin noch fehlen, zählen
     */
    public function unseen(string $shown, string $contentType, int $contentId, array $contents, int $userId, ?array $published = null): bool
    {
        $state = json_decode($shown, true);
        $opened = is_string($state['at'] ?? null) ? $state['at'] : '';
        $known = is_array($state['blocks'] ?? null) ? $state['blocks'] : [];
        $blocks = $this->includedBlocks($contentType, $published === null ? $contentId : 0, $contents);
        if ($published !== null && $blocks !== []) {
            $blocks = array_diff_key($blocks, $this->includedBlocks($contentType, 0, $published));
        }
        foreach ($blocks as $id => $row) {
            $own = $row !== null && (int) ($row->updated_by ?? 0) === $userId;
            $changed = isset($known[$id]) ? $known[$id] !== substr(self::fingerprint($row), 0, 12) : $opened === '' || ($row !== null && (string) $row->updated_at >= $opened);
            if ($changed && !$own) {
                return true;
            }
        }

        return false;
    }

    /** Version eines eingereichten Inhalts für „Freigeben“, samt dem Stand seiner Vorlagen (4.5.0). `$fresh` wie bei `reviewState()`. */
    public function reviewVersion(string $version, string $contentType, int $contentId, bool $fresh = true): string
    {
        $state = $version !== '' ? $this->reviewState($contentType, $contentId, $fresh) : '';

        return $version . ($state !== '' ? '~' . $state : '');
    }

    /**
     * Wurde seit `$since` eine Vorlage geändert oder gelöscht, die der Inhalt einbindet (4.5.0)? Für Wege, die den Inhalt nicht zeigen.
     *
     * @param string $since Zeitpunkt wie in der Datenbank
     */
    public function changedSince(string $contentType, int $contentId, string $since): bool
    {
        return array_any($this->includedBlocks($contentType, $contentId), static fn (?object $row): bool => $row === null || (string) $row->updated_at >= $since);
    }

    /**
     * Vorlagen, die ein Inhalt oder seine Arbeitsfassung einbindet, auch mittelbar. Zwei Abfragen je Ebene, gleich wie viele es sind.
     *
     * @param list<string> $contents weitere Texte, etwa aus dem Formular
     * @param bool $fresh false: Was dieselbe Anfrage schon ermittelt hat, genügt.
     * @return array<int, object|null> Nummer => Zeile; null, wenn es die Vorlage nicht gibt
     */
    private function includedBlocks(string $contentType, int $contentId, array $contents = [], bool $fresh = true): array
    {
        $key = $contentType . ':' . $contentId;
        if (!$fresh && $contents === [] && isset($this->included[$key])) {
            return $this->included[$key];
        }
        ReusableBlockHooks::ensureIndexed();
        $usage = "SELECT DISTINCT block_id FROM {$this->prefix}reusable_block_usage WHERE content_type = ? AND content_id";
        $level = array_values(array_unique(array_merge(array_map(intval(...), $this->db->get_col("{$usage} = ?", [$contentType, $contentId]) ?: []), ...array_map(self::extractBlockIds(...), $contents))));
        $blocks = [];
        while ($level !== []) {
            $blocks += array_fill_keys($level, null);
            $marks = implode(',', array_fill(0, count($level), '?'));
            foreach ($this->db->get_results("SELECT * FROM {$this->prefix}reusable_blocks WHERE id IN ({$marks})", $level) ?: [] as $row) {
                $blocks[(int) $row->id] = $row;
            }
            $level = array_values(array_diff(array_map(intval(...), $this->db->get_col("{$usage} IN ({$marks})", [self::CONTENT_TYPE, ...$level]) ?: []), array_keys($blocks)));
        }

        return $contents === [] ? $this->included[$key] = $blocks : $blocks;
    }

    /**
     * Freigabepflicht (4.5.0): Veröffentlichte Inhalte, die mit dieser Vorlage ihren Text änderten, ohne dass das angemeldete Konto sie
     * freigeben darf. Auch aus dem Papierkorb kämen sie mit dem neuen Text zurück.
     */
    private function heldContents(int $blockId): int
    {
        $gate = PublishGate::instance();
        if (!$gate->isActive()) {
            return 0;
        }
        ReusableBlockHooks::ensureIndexed();
        $ids = [];
        foreach ($this->linkedContent($blockId) as $linked) {
            $ids[$linked['type']][] = $linked['id'];
        }

        return array_sum(array_map(static fn (string $type, array $list): int => count($gate->heldIds($type, $list, true)), array_keys($ids), $ids));
    }

    /**
     * Alle Inhalte, die den Block direkt oder über andere Blöcke einbinden (ohne die Blöcke selbst).
     *
     * @return list<array{type:string,id:int}>
     */
    public function linkedContent(int $blockId): array
    {
        $result = [];
        $queue = [$blockId];
        $seenBlocks = [];
        while ($queue !== [] && count($seenBlocks) < 500) {
            $current = (int) array_shift($queue);
            if (isset($seenBlocks[$current])) {
                continue;
            }
            $seenBlocks[$current] = true;
            try {
                $rows = $this->db->get_results(
                    "SELECT content_type, content_id FROM {$this->prefix}reusable_block_usage WHERE block_id = ?",
                    [$current]
                ) ?: [];
            } catch (\Throwable) {
                $rows = [];
            }
            foreach ($rows as $row) {
                $type = (string) $row->content_type;
                $id = (int) $row->content_id;
                if ($type === self::CONTENT_TYPE) {
                    $queue[] = $id;
                    continue;
                }
                $result[$type . ':' . $id] = ['type' => $type, 'id' => $id];
            }
        }

        return array_values($result);
    }

    // ── Intern ──────────────────────────────────────────────────────────────────────────────────────────────────

    private function notifyChanged(int $blockId): void
    {
        try {
            ($this->onChanged)($blockId, $this->linkedContent($blockId));
        } catch (\Throwable $e) {
            $this->logWarning('Verknüpfte Inhalte konnten nach der Blockänderung nicht aktualisiert werden.', ['block_id' => $blockId, 'exception' => $e->getMessage()]);
        }
    }

    /**
     * Standard-Folgeaktion: Seiten-Cache leeren und für jeden verknüpften Beitrag bzw. jede Seite die Speicher-Hooks
     * auslösen (Suchindex, Sitemap, Medien-Verwendung rendern den Block dann aufgelöst neu).
     *
     * @param list<array{type:string,id:int}> $linked
     */
    private static function refreshLinkedContent(int $blockId, array $linked): void
    {
        try {
            \CMS\CacheManager::instance()->clear();
        } catch (\Throwable) {
        }
        foreach ($linked as $item) {
            $hook = self::SAVE_HOOKS[$item['type']] ?? '';
            if ($hook === '') {
                continue;
            }
            try {
                Hooks::doAction($hook, (int) $item['id'], ['reusable_block' => $blockId], []);
            } catch (\Throwable) {
            }
        }
        Hooks::doAction('cms_reusable_block_changed', $blockId, $linked);
    }

    private function fireHook(string $hook, int $blockId): void
    {
        try {
            Hooks::doAction($hook, $blockId);
        } catch (\Throwable $e) {
            $this->logWarning('Folgeaktion nach Blockänderung fehlgeschlagen.', ['hook' => $hook, 'block_id' => $blockId, 'exception' => $e->getMessage()]);
        }
    }

    /**
     * @param array{id:int,title:string,content:string,content_en:?string} $block
     */
    private function addRevision(array $block, int $userId): void
    {
        $this->db->execute(
            "INSERT INTO {$this->prefix}reusable_block_revisions (block_id, title, content, content_en, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)",
            [$block['id'], $block['title'], $block['content'], $block['content_en'], $userId ?: null, $this->now()]
        );
        $keep = $this->db->get_results(
            "SELECT id FROM {$this->prefix}reusable_block_revisions WHERE block_id = ? ORDER BY created_at DESC, id DESC LIMIT " . self::REVISION_LIMIT,
            [$block['id']]
        ) ?: [];
        $keepIds = array_map(static fn (object $row): int => (int) $row->id, $keep);
        if (count($keepIds) >= self::REVISION_LIMIT) {
            $placeholders = implode(',', array_fill(0, count($keepIds), '?'));
            $this->db->execute(
                "DELETE FROM {$this->prefix}reusable_block_revisions WHERE block_id = ? AND id NOT IN ({$placeholders})",
                array_merge([$block['id']], $keepIds)
            );
        }
    }

    /** Beide Sprachfassungen als ein JSON-Dokument (für die Kreisprüfung). */
    private function combinedContent(int $id): string
    {
        $block = $this->find($id);

        return $block !== null ? self::bothLanguages($block) : '';
    }

    /** @param array<string, mixed> $block */
    private static function bothLanguages(array $block): string
    {
        // Als Zeichenketten: Neu verschachtelt läge ein sehr tiefer Inhalt jenseits dessen, was sich wieder lesen lässt.
        return (string) json_encode(self::texts($block), JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function cleanTitle(string $title): string
    {
        $title = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', \CMS\PlainText::stripTags($title)));

        return function_exists('mb_substr') ? mb_substr($title, 0, self::TITLE_MAX, 'UTF-8') : substr($title, 0, self::TITLE_MAX);
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s', ($this->clock)());
    }

    /**
     * @param array<string, mixed> $context
     */
    private function logWarning(string $message, array $context): void
    {
        try {
            Logger::instance()->withChannel('content.reusable_blocks')->warning($message, $context);
        } catch (\Throwable) {
        }
    }
}
