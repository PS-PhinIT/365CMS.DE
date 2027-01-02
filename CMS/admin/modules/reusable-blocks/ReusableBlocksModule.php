<?php
declare(strict_types=1);

/**
 * EditorJS Block Vorlagen – Admin-Modul (4.1.0, Bereich 3b): Liste, Anlegen/Bearbeiten (Editor.js DE/EN),
 * „Verwendet in“, Duplizieren, Löschen mit Warnung, Verlauf (die letzten 20 Fassungen).
 *
 * Datenzugriff ausschließlich über `CMS\Services\ReusableBlocks\ReusableBlockService`.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Http\BulkAction;
use CMS\Services\Content\EditVersionGuard;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\ContentEditPermission;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\ReusableBlocks\ReusableBlockService;

final class ReusableBlocksModule
{
    public const ROUTE = '/admin/reusable-blocks';
    public const ACTIONS = ['save', 'duplicate', 'delete', 'restore_revision', 'bulk'];

    private ReusableBlockService $service;

    public function __construct(?ReusableBlockService $service = null)
    {
        $this->service = $service ?? ReusableBlockService::getInstance();
    }

    /**
     * @param array<string, string|int|null> $query
     */
    public static function url(array $query = []): string
    {
        $query = array_filter($query, static fn ($value): bool => $value !== null && $value !== '' && $value !== 0);

        return self::ROUTE . ($query !== [] ? '?' . http_build_query($query) : '');
    }

    /**
     * @return array<string, mixed>
     */
    public function getListData(string $search): array
    {
        return [
            'view' => 'list',
            'search' => $search,
            'blocks' => $this->service->all($search),
            'bulk' => self::bulkAction(),
        ];
    }

    /**
     * @return array<string, mixed>|null null = Block existiert nicht
     */
    public function getEditData(int $id): ?array
    {
        if ($id <= 0) {
            return [
                'view' => 'edit',
                'is_new' => true,
                'block' => ['id' => 0, 'title' => '', 'content' => '', 'content_en' => null, 'updated_at' => ''],
                'usages' => [],
                'foreign_usages' => 0,
                'revisions' => [],
            ];
        }
        $block = $this->service->find($id);
        if ($block === null) {
            return null;
        }

        return [
            'view' => 'edit',
            'is_new' => false,
            'block' => $block,
            'edit_version' => self::version($block),
            ...$this->visibleUsages($this->service->usages($id)),
            'revisions' => $this->service->revisions($id),
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function handlePost(array $post, int $userId): array
    {
        $action = is_string($post['action'] ?? null) ? (string) $post['action'] : '';
        if (!in_array($action, self::ACTIONS, true)) {
            return ['success' => false, 'error' => 'Unbekannte Aktion.'];
        }
        if ($action === 'bulk') {
            return $this->bulk($post, $userId);
        }
        $id = ReusableBlockService::normalizeId($post['block_id'] ?? 0);
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? (string) $post[$key] : '';

        switch ($action) {
            case 'save':
                $save = fn (): array => $this->service->save($id, $text('title'), $text('content'), $text('content_en'), $userId);
                $result = $id <= 0 ? $save() : EditVersionGuard::guardedSave('block:' . $id, $post, function () use ($id): string {
                    $block = $this->service->find($id);

                    return $block !== null ? self::version($block) : '';
                }, $save);
                if (!empty($result['success'])) {
                    $this->audit($id > 0 ? 'reusable_block.update' : 'reusable_block.create', (int) $result['id'], $text('title'));
                    $result['__redirect'] = self::url(['action' => 'edit', 'id' => (int) $result['id']]);
                } else {
                    // Eingaben nicht verlieren: Editor mit den gesendeten Werten erneut anzeigen.
                    $data = $this->getEditData($id) ?? $this->getEditData(0);
                    $data['edit_form'] = EditVersionGuard::rejectedForm($post, $result);
                    $data['block']['title'] = $text('title');
                    $data['block']['content'] = $text('content');
                    $data['block']['content_en'] = $text('content_en');
                    $result['render_inline'] = true;
                    $result['runtime_context'] = ['section' => 'edit', 'data' => $data];
                }

                return $result;

            case 'duplicate':
                $result = $this->service->duplicate($id, $userId);
                if (!empty($result['success'])) {
                    $this->audit('reusable_block.duplicate', (int) $result['id'], '#' . $id);
                    $result['__redirect'] = self::url(['action' => 'edit', 'id' => (int) $result['id']]);
                }

                return $result;

            case 'delete':
                $result = $this->service->delete($id, $text('confirmed') === '1');
                if (!empty($result['success'])) {
                    $this->audit('reusable_block.delete', $id, '#' . $id);
                    $result['__redirect'] = self::url();
                } elseif (!empty($result['needs_confirmation'])) {
                    $result['type'] = 'warning';
                    $visible = $this->visibleUsages((array) ($result['usages'] ?? []));
                    $result['details'] = [
                        ...array_map(static fn (array $usage): string => $usage['label'] . ': ' . $usage['title'], $visible['usages']),
                        ...($visible['foreign_usages'] > 0 ? [self::foreignNote($visible['foreign_usages'])] : []),
                    ];
                    $result['__redirect'] = self::url(['action' => 'edit', 'id' => $id, 'confirm_delete' => 1]);
                }

                return $result;

            case 'restore_revision':
                $result = $this->service->restoreRevision($id, ReusableBlockService::normalizeId($post['revision_id'] ?? 0), $userId);
                if (!empty($result['success'])) {
                    $this->audit('reusable_block.restore', $id, '#' . $id);
                }
                $result['__redirect'] = self::url(['action' => 'edit', 'id' => $id]);

                return $result;
        }

        return ['success' => false, 'error' => 'Unbekannte Aktion.'];
    }

    /** 4.5.1: Mehrfachauswahl der Liste. */
    public static function bulkAction(): BulkAction
    {
        return new BulkAction('blocksBulk', [
            'duplicate' => ['label' => 'Duplizieren', 'done' => ['Eine Vorlage dupliziert.', '%d Vorlagen dupliziert.'], 'max' => 20],
            'delete' => [
                'label' => 'Löschen', 'done' => ['Eine Vorlage gelöscht.', '%d Vorlagen gelöscht.'], 'max' => 50, 'danger' => true,
                'question' => ['Eine Vorlage löschen?', '%d Vorlagen löschen?'],
                'warning' => 'Wo eine Vorlage verwendet wird, erscheint danach nichts mehr. Das lässt sich nicht rückgängig machen.',
            ],
        ]);
    }

    /**
     * Die Rückfrage nennt die Verwendungen und schickt ihre Zahl mit. Kommt danach eine dazu, lehnt das Löschen diese Vorlage ab.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function bulk(array $post, int $userId): array
    {
        $seen = is_array($post['usages'] ?? null) ? $post['usages'] : [];

        return self::bulkAction()->handle($post, fn (string $id, string $action): array => $this->handlePost([
            'action' => $action,
            'block_id' => $id,
            // Weniger als gezeigt ist in Ordnung: Eine Vorlage aus derselben Auswahl kann die Verwendung gewesen sein.
            'confirmed' => $action === 'delete' && is_string($seen[$id] ?? null) && ctype_digit($seen[$id]) && count($this->service->usages((int) $id)) <= (int) $seen[$id] ? '1' : '',
        ], $userId), [
            'name' => fn (string $id): string => (string) ($this->service->find((int) $id)['title'] ?? ''),
            'preview' => fn (array $ids): array => ['columns' => [], 'rows' => array_map(function (string $id): array {
                $block = $this->service->find((int) $id);
                $usages = $this->service->usages((int) $id);
                $visible = $this->visibleUsages($usages);
                $notes = array_map(static fn (array $usage): string => $usage['label'] . ': ' . $usage['title'], array_slice($visible['usages'], 0, 5));
                $more = count($visible['usages']) - count($notes);

                return [
                    'id' => $id,
                    'cells' => [(string) ($block['title'] ?? $id)],
                    'skip' => $block === null ? 'nicht mehr vorhanden.' : '',
                    'notes' => [
                        $usages === [] ? 'Nicht verwendet.' : (count($usages) === 1 ? 'An einer Stelle verwendet.' : 'An ' . count($usages) . ' Stellen verwendet.'),
                        ...$notes,
                        ...($more > 0 ? ['und ' . $more . ' weitere'] : []),
                        ...($visible['foreign_usages'] > 0 ? [self::foreignNote($visible['foreign_usages'])] : []),
                    ],
                    'fields' => ['usages[' . $id . ']' => (string) count($usages)],
                ];
            }, $ids)],
        ]);
    }

    /**
     * Titel und Link nur bei Inhalten, die das Konto bearbeiten darf; von den übrigen nur die Anzahl (4.5.0). Sie können unveröffentlicht
     * sein. Vorlagen selbst sieht jedes Konto mit Zugang zu dieser Seite.
     *
     * @param list<array<string, mixed>> $usages
     * @return array{usages: list<array<string, mixed>>, foreign_usages: int}
     */
    private function visibleUsages(array $usages): array
    {
        $visible = array_values(array_filter($usages, static function (array $usage): bool {
            if ($usage['type'] === ReusableBlockService::CONTENT_TYPE) {
                return true;
            }
            if ($usage['type'] === 'content_entry') {
                $type = ContentEntryRepository::getInstance()->typeOf($usage['id']);
                $entry = $type !== null ? ContentEntryRepository::getInstance()->stored($type, $usage['id']) : null;

                return $type !== null && $entry !== null && ContentEntryService::canEdit($type, $entry, ContentEditPermission::currentUserId());
            }
            if ($usage['type'] === 'download') {
                return Auth::instance()->isAdmin() && Auth::instance()->hasCapability('manage_downloads');
            }
            $subject = in_array($usage['type'], [ContentEditPermission::TYPE_POST, ContentEditPermission::TYPE_PAGE], true) ? RightsSubject::load($usage['type'], (int) $usage['id']) : null;

            return $subject !== null && ContentEditPermission::currentUserCanEdit($usage['type'], $subject->authorId, $subject);
        }));

        return ['usages' => $visible, 'foreign_usages' => count($usages) - count($visible)];
    }

    public static function foreignNote(int $count): string
    {
        return $count === 1 ? (string) __('reusable_blocks.usage.foreign_one') : sprintf((string) __('reusable_blocks.usage.foreign_many'), $count);
    }

    /** @param array<string, mixed> $block */
    private static function version(array $block): string
    {
        return EditVersionGuard::fingerprint([$block['title'], $block['content'], $block['content_en']]);
    }

    private function audit(string $action, int $id, string $title): void
    {
        try {
            AuditLogger::instance()->log(
                AuditLogger::CAT_CONTENT,
                $action,
                sprintf('EditorJS Block Vorlage #%d %s', $id, $title),
                'reusable_blocks',
                $id,
                [],
                'info'
            );
        } catch (\Throwable) {
        }
    }
}
