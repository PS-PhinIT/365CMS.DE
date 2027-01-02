<?php
/**
 * Interne Notizen und Aufgaben an Beiträgen, Seiten, eigenen Einträgen und ihren Sprachfassungen (4.5.1, V50-08).
 *
 * Eine Notiz hängt an einem Block der obersten Ebene oder am ganzen Inhalt und hat eine Ebene Antworten. Mit zuständiger Person und Frist
 * ist sie eine Aufgabe. Die Website, die Vorschau, Exporte und die API zeigen Notizen nie.
 *
 * Nach jedem Speichern sucht `reconcile()` die Blöcke wieder: über die Kennung, sonst über Art und Text. Findet sich keiner, behält die
 * Notiz ihre letzten Angaben und steht unter „Ohne Zuordnung“, bis der Block wieder da ist oder jemand einen anderen wählt.
 *
 * Der Dienst prüft das Recht am Inhalt selbst. `content` in den Parametern kommt immer aus ContentNoteAccess::content().
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Notes;

use CMS\Database;
use CMS\Hooks;
use CMS\Security;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsScope;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\EditorJs\EditorJsBlockIdentity;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentNoteService
{
    public const STATUS_OPEN = 'open';
    public const STATUS_DONE = 'done';

    public const BODY_MAX = 2000;
    public const EXCERPT_MAX = 300;
    public const MENTIONS_MAX = 10;
    public const BLOCK_JSON_MAX = 500_000;
    /** Notizen und Antworten eines Kontos je Zeitraum (Sekunden) */
    public const RATE_LIMIT = 30;
    public const RATE_WINDOW = 600;
    public const PEOPLE_MIN_CHARS = 2;
    public const PEOPLE_MAX = 10;

    /** Gesetzt ab der ersten Notiz. Ohne sie fragt das Speichern von Inhalten nicht nach Notizen. */
    public const USED_OPTION = 'content_notes_used';
    private const RATE_ACTION = 'content_note';

    private static ?self $instance = null;

    public readonly ContentNoteAccess $access;
    private readonly Database $db;
    private readonly ContentNoteRepository $notes;
    private readonly ContentNoteNotifier $notifier;

    public function __construct(?Database $db = null, ?ContentNoteAccess $access = null)
    {
        $this->db = $db ?? Database::instance();
        $this->access = $access ?? new ContentNoteAccess($this->db);
        $this->notes = new ContentNoteRepository($this->db);
        $this->notifier = new ContentNoteNotifier($this->db, $this->notes, $this->access);
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    /** Gibt es die Tabellen schon? Vor dem Datenbank-Update bleibt die Oberfläche ohne Notizen. */
    public function available(): bool
    {
        return ContentNoteRepository::available($this->db);
    }

    // ── Lesen ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Notizen eines Inhalts je Sprache, mit Antworten und der Stelle ihres Blocks. Ohne Notizen ist es genau eine Abfrage.
     *
     * @param array<string, list<array<string, mixed>>|null> $blocks Sprache => Blöcke (ContentNoteBlocks), null bei HTML
     * @return array<string, list<array<string, mixed>>>
     */
    public function notesOf(string $type, int $id, array $blocks, int $userId, string $role): array
    {
        $rows = $this->notes->ofContent($type, $id, array_map(strval(...), array_keys($blocks)));
        $mentions = $this->notes->mentions(array_map(static fn (object $row): int => (int) $row->id, $rows));
        $threads = $result = array_fill_keys(array_keys($blocks), []);
        foreach ($rows as $row) {
            $note = $this->present($row, $mentions[(int) $row->id] ?? [], $userId, $role);
            if ($row->parent_id !== null) {
                if (isset($threads[$row->locale][(int) $row->parent_id])) {
                    $threads[$row->locale][(int) $row->parent_id]['replies'][] = $note;
                }
                continue;
            }
            $position = $row->block_id !== null && $blocks[$row->locale] !== null ? EditorJsBlockIdentity::locate($blocks[$row->locale], (string) $row->block_id, (string) $row->block_hash) : null;
            $threads[$row->locale][(int) $row->id] = $note + [
                'block_id' => (string) $row->block_id,
                'block_type' => (string) $row->block_type,
                'excerpt' => (string) $row->excerpt,
                'position' => $position,
                'block_label' => match (true) {
                    $row->block_id === null => self::text('whole_content'),
                    $position !== null => ContentNoteBlocks::label($position, (string) ($blocks[$row->locale][$position]['type'] ?? ''), ContentNoteBlocks::excerpt($blocks[$row->locale][$position])),
                    default => self::text('unassigned') . ((string) $row->excerpt !== '' ? ': ' . mb_strimwidth((string) $row->excerpt, 0, 60, '…') : ''),
                },
                'replies' => [],
            ];
        }
        foreach ($threads as $locale => $notes) {
            // Offene zuerst, innerhalb nach der Stelle im Text; der ganze Inhalt steht vorn, „Ohne Zuordnung“ hinten.
            $order = static fn (array $note): array => [$note['status'] === self::STATUS_OPEN ? 0 : 1, $note['block_id'] === '' ? -1 : $note['position'] ?? PHP_INT_MAX, $note['id']];
            usort($notes, static fn (array $a, array $b): int => $order($a) <=> $order($b));
            $result[$locale] = $notes;
        }

        return $result;
    }

    /** @param list<array{id: int, name: string}> $mentions @return array<string, mixed> */
    private function present(object $row, array $mentions, int $userId, string $role): array
    {
        $own = $role === 'admin' || ($userId > 0 && (int) $row->author_id === $userId);
        $dueOn = (string) $row->due_on;

        return [
            'id' => (int) $row->id,
            'parent_id' => (int) $row->parent_id,
            'body' => (string) $row->body,
            'author' => ContentNoteAccess::name($row->author_display, $row->author_username, (int) $row->author_id),
            'created' => self::date((string) $row->created_at, true),
            'edited' => $row->edited_at !== null,
            'status' => (string) $row->status,
            'assignee' => $row->assignee_id !== null ? ['id' => (int) $row->assignee_id, 'name' => ContentNoteAccess::name($row->assignee_display, $row->assignee_username, (int) $row->assignee_id)] : null,
            'due_on' => $dueOn,
            'due' => self::date($dueOn),
            'overdue' => $dueOn !== '' && $dueOn < date('Y-m-d') && $row->status === self::STATUS_OPEN,
            'notify' => (int) $row->notify === 1,
            'notified' => self::date((string) $row->notified_at, true),
            'mentions' => $mentions,
            // Text, Erwähnungen und „Benachrichtigen“ ändert nur, wer die Notiz geschrieben hat; löschen ebenso. Admins dürfen beides.
            'can_edit' => $own,
        ];
    }

    /**
     * Aufgaben eines Kontos in allen Inhalten, die es jetzt öffnen darf: offene zuerst nach Frist (für die Arbeitsseite).
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function tasksFor(int $userId, int $page = 1, int $perPage = 20, bool $withDone = false): array
    {
        return $this->pageFor('tasks', $userId, $page, $perPage, $withDone);
    }

    /**
     * Notizen und Antworten, die ein Konto erwähnen, neueste zuerst; ohne `$withDone` nur aus offenen Notizen (für die Arbeitsseite).
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function mentionsFor(int $userId, int $page = 1, int $perPage = 20, bool $withDone = false): array
    {
        return $this->pageFor('mentions', $userId, $page, $perPage, $withDone);
    }

    /** @return array{items: list<array<string, mixed>>, total: int, page: int, pages: int} */
    private function pageFor(string $what, int $userId, int $page, int $perPage, bool $withDone): array
    {
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $role = $userId > 0 && $this->available() ? $this->db->get_var("SELECT role FROM {$this->db->getPrefix()}users WHERE id = ? AND status = 'active'", [$userId]) : null;
        $levels = [];
        foreach ($role === null ? [] : [ContentWorkflow::TYPE_POST => 0, ContentWorkflow::TYPE_PAGE => 0] + array_column(ContentTypeRepository::getInstance()->all(), 'id', 'key') as $type => $scope) {
            $main = $this->access->level((string) $role, (string) $type, 'de');
            if ($main !== ContentNoteAccess::NONE) {
                $levels[(string) $type] = ['main' => $main, 'other' => $this->access->level((string) $role, (string) $type, 'fr'), 'scope' => (int) $scope];
                // 4.6.1: nur Inhalte aus dem Bereich der Rolle.
                $actor = RightsActor::forRole((string) $role, $userId);
                if (ContentRights::restricts($actor, (string) $type)) {
                    $levels[(string) $type]['area'] = RightsScope::forType($actor, ContentRights::EDIT, (string) $type, ContentNoteRepository::alias((string) $type));
                }
            }
        }
        $found = $this->notes->ofUser($what, $userId, $levels, $withDone, ($page - 1) * $perPage, $perPage);
        $items = array_map(static fn (object $row): array => [
            'id' => (int) $row->id,
            'type' => (string) $row->content_type,
            'type_label' => ContentWorkflow::typeLabel((string) $row->content_type),
            'content_id' => (int) $row->content_id,
            'locale' => (string) $row->locale,
            'title' => (string) $row->content_title,
            'body' => (string) $row->body,
            'author' => ContentNoteAccess::name($row->author_display, $row->author_username, (int) $row->author_id),
            'is_reply' => $row->parent_id !== null,
            'status' => (string) $row->thread_status,
            'due_on' => (string) $row->due_on,
            'overdue' => $row->due_on !== null && (string) $row->due_on < date('Y-m-d') && $row->thread_status === self::STATUS_OPEN,
            'created_at' => (string) $row->created_at,
            'url' => self::editorUrl((string) $row->content_type, (int) $row->content_id, (string) $row->locale, (int) $row->id),
        ], $found['rows']);

        return ['items' => $items, 'total' => $found['total'], 'page' => $page, 'pages' => max(1, (int) ceil($found['total'] / $perPage))];
    }

    /** Notiz dieses Inhalts; null bei jeder anderen Nummer. @param array{type: string, id: int, locale: string} $content */
    public function noteOf(array $content, int $noteId): ?object
    {
        $note = $this->notes->find($noteId);

        return $note !== null && (string) $note->content_type === $content['type'] && (int) $note->content_id === $content['id'] && (string) $note->locale === $content['locale'] ? $note : null;
    }

    // ── Schreiben ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Notiz oder, mit `parent_id`, Antwort anlegen.
     *
     * @param array{type: string, id: int, locale: string, title: string, author_id: int} $content
     * @param array{body?: string, parent_id?: int, block?: string, block_json?: string, assignee?: int, due_on?: string, notify?: bool, mentions?: list<int>} $input
     * @return array{success: bool, message: string, note_id?: int, code?: string, notified?: int}
     */
    public function create(array $content, array $input, int $userId): array
    {
        $parentId = $input['parent_id'] ?? 0;
        $parent = $parentId > 0 ? $this->noteOf($content, $parentId) : null;
        if ($parentId !== 0 && ($parent === null || $parent->parent_id !== null)) {
            return self::fail('error_not_found', 'not_found');
        }
        $values = $this->clean($content, $input, $parent !== null, null, []);
        if (isset($values['error'])) {
            return $values['error'];
        }
        if (!Security::consumeDbIdentifierRateLimit('user:' . $userId, self::RATE_ACTION, self::RATE_LIMIT, self::RATE_WINDOW)) {
            return self::fail('error_rate', 'rate_limit');
        }
        $now = date('Y-m-d H:i:s');
        $row = $values['row'] + [
            'content_type' => $content['type'], 'content_id' => $content['id'], 'locale' => $content['locale'], 'parent_id' => $parent !== null ? (int) $parent->id : null,
            'author_id' => $userId, 'status' => self::STATUS_OPEN, 'created_at' => $now, 'updated_at' => $now,
        ];
        $noteId = Transaction::run($this->db, fn (): int => $this->notes->insert($row, $values['mentions']));
        if (get_option(self::USED_OPTION, '') !== '1') {
            update_option(self::USED_OPTION, '1');
        }
        Hooks::doAction('cms_content_note_created', $noteId, $content['type'], $content['id'], $content['locale'], $row['parent_id'] ?? 0);
        $assignee = $parent !== null ? (int) $parent->assignee_id : (int) ($row['assignee_id'] ?? 0);

        return ['success' => true, 'message' => self::text($parent !== null ? 'reply_created' : 'created'), 'note_id' => $noteId, 'notified' => $this->notifier->announce($noteId, $userId, [$assignee, ...$values['mentions']])];
    }

    /**
     * Notiz oder Antwort ändern. Wer sie nicht geschrieben hat, ändert nur Block, zuständige Person und Frist.
     *
     * @param array{type: string, id: int, locale: string, title: string, author_id: int} $content
     * @param array<string, mixed> $input wie bei `create()`; fehlt `block`, bleibt die Zuordnung
     * @return array{success: bool, message: string, note_id?: int, code?: string, notified?: int}
     */
    public function update(array $content, int $noteId, array $input, int $userId, string $role): array
    {
        $candidates = [];
        $result = Transaction::run($this->db, function () use ($content, $noteId, $input, $userId, $role, &$candidates): array {
            $known = $this->noteOf($content, $noteId);
            $note = $known !== null ? $this->notes->find($noteId, true) : null;
            if ($note === null) {
                return self::fail('error_not_found', 'not_found');
            }
            $isOwn = $role === 'admin' || (int) $note->author_id === $userId;
            if (!$isOwn && $note->parent_id !== null) {
                return self::fail('error_foreign', 'forbidden');
            }
            $before = $this->notes->mentionIds($noteId);
            if (!$isOwn) {
                $input = ['body' => (string) $note->body, 'notify' => (int) $note->notify === 1, 'mentions' => $before] + $input;
            }
            $values = $this->clean($content, $input, $note->parent_id !== null, $note, $before);
            if (isset($values['error'])) {
                return $values['error'];
            }
            $row = $values['row'];
            $changedText = $row['body'] !== (string) $note->body;
            if (($row['due_on'] ?? null) !== $note->due_on || (int) ($row['assignee_id'] ?? 0) !== (int) $note->assignee_id) {
                $row['reminded_at'] = null;
            }
            $now = date('Y-m-d H:i:s');
            $this->notes->update($noteId, $row + ['updated_at' => $now] + ($changedText ? ['edited_at' => $now] : []));
            $this->notes->setMentions($noteId, $values['mentions']);

            $old = [(int) $note->assignee_id, ...$before];
            $new = [(int) ($row['assignee_id'] ?? 0), ...$values['mentions']];
            // War „Benachrichtigen“ schon gesetzt, erfahren es nur neue Personen; sonst alle außer der, die sich selbst genannt hat.
            $candidates = array_values(array_diff($new, (int) $note->notify === 1 ? $old : array_intersect($old, [(int) $note->author_id])));
            if ($note->parent_id !== null && (int) $note->notify !== 1) {
                $candidates[] = (int) $this->notes->find((int) $note->parent_id)?->assignee_id;
            }

            return ['success' => true, 'message' => self::text('updated'), 'note_id' => $noteId];
        });

        return $result['success'] ? $result + ['notified' => $this->notifier->announce($noteId, $userId, $candidates)] : $result;
    }

    /** @param array{type: string, id: int, locale: string} $content @return array{success: bool, message: string, note_id?: int, code?: string} */
    public function setDone(array $content, int $noteId, bool $done, int $userId): array
    {
        $note = $this->noteOf($content, $noteId);
        if ($note === null || $note->parent_id !== null) {
            return self::fail('error_not_found', 'not_found');
        }
        if ((string) $note->status !== ($done ? self::STATUS_DONE : self::STATUS_OPEN)) {
            $now = date('Y-m-d H:i:s');
            $this->notes->update($noteId, ['status' => $done ? self::STATUS_DONE : self::STATUS_OPEN, 'resolved_by' => $done ? $userId : null, 'resolved_at' => $done ? $now : null, 'updated_at' => $now]);
            if ($done) {
                Hooks::doAction('cms_content_note_resolved', $noteId, $content['type'], $content['id'], $content['locale'], $userId);
            }
        }

        return ['success' => true, 'message' => self::text($done ? 'resolved' : 'reopened'), 'note_id' => $noteId];
    }

    /** @param array{type: string, id: int, locale: string} $content @return array{success: bool, message: string, code?: string} */
    public function delete(array $content, int $noteId, int $userId, string $role): array
    {
        $note = $this->noteOf($content, $noteId);
        if ($note === null) {
            return self::fail('error_not_found', 'not_found');
        }
        if ($role !== 'admin' && (int) $note->author_id !== $userId) {
            return self::fail('error_foreign', 'forbidden');
        }
        Transaction::run($this->db, function () use ($noteId): void {
            $this->notes->delete($noteId);
        });

        return ['success' => true, 'message' => self::text('deleted')];
    }

    /**
     * @param array{type: string, id: int, locale: string, author_id: int} $content
     * @param array<string, mixed> $input
     * @param list<int> $known bisher erwähnte Personen; sie bleiben auch ohne Recht erwähnt, bekommen dann aber nichts
     * @return array{row: array<string, mixed>, mentions: list<int>}|array{error: array{success: false, message: string, code: string}}
     */
    private function clean(array $content, array $input, bool $reply, ?object $note, array $known): array
    {
        $body = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', str_replace(["\r\n", "\r"], "\n", mb_scrub((string) ($input['body'] ?? '')))));
        if ($body === '') {
            return ['error' => self::fail('error_empty')];
        }
        if (mb_strlen($body) > self::BODY_MAX) {
            return ['error' => self::fail('error_too_long', args: [self::BODY_MAX])];
        }
        $mentions = array_values(array_unique(array_filter(array_map(intval(...), (array) ($input['mentions'] ?? [])), static fn (int $id): bool => $id > 0)));
        if (count($mentions) > self::MENTIONS_MAX) {
            return ['error' => self::fail('error_mentions', args: [self::MENTIONS_MAX])];
        }
        $row = ['body' => $body, 'notify' => empty($input['notify']) ? 0 : 1];
        $assignee = 0;
        if (!$reply) {
            $assignee = max(0, (int) ($input['assignee'] ?? 0));
            $dueOn = trim((string) ($input['due_on'] ?? ''));
            $date = $dueOn !== '' ? \DateTimeImmutable::createFromFormat('!Y-m-d', $dueOn) : null;
            if ($dueOn !== '' && ($date === false || $date->format('Y-m-d') !== $dueOn || $dueOn < '2000-01-01')) {
                return ['error' => self::fail('error_date')];
            }
            if ($dueOn !== '' && $assignee === 0) {
                return ['error' => self::fail('error_due_without_person')];
            }
            $row += ['assignee_id' => $assignee ?: null, 'due_on' => $dueOn !== '' ? $dueOn : null];
        }
        $new = array_values(array_diff([...$mentions, ...($assignee > 0 ? [$assignee] : [])], $known, [(int) $note?->assignee_id]));
        if (count($this->access->readers($new, $content)) !== count(array_unique($new))) {
            return ['error' => self::fail('error_person')];
        }
        if (!$reply && array_key_exists('block', $input)) {
            $anchor = $this->anchor($content, (string) $input['block'], (string) ($input['block_json'] ?? ''), $note);
            if ($anchor === null) {
                return ['error' => self::fail('error_block')];
            }
            $row += $anchor;
        }

        return ['row' => $row, 'mentions' => $mentions];
    }

    /**
     * Spalten für den gewählten Block. Der Block kommt aus dem offenen Editor und muss noch nicht gespeichert sein; ohne JavaScript
     * zählt der gespeicherte Text.
     *
     * @param array{type: string, id: int, locale: string} $content
     * @return array<string, string|null>|null null: Es gibt ihn nicht.
     */
    private function anchor(array $content, string $blockId, string $json, ?object $note): ?array
    {
        if ($blockId === '') {
            return ['block_id' => null, 'block_type' => null, 'block_hash' => null, 'excerpt' => ''];
        }
        if (!EditorJsBlockIdentity::isValid($blockId)) {
            return null;
        }
        // Unverändert gewählt, aber gerade nicht im Text: Die Zuordnung bleibt, wie sie ist.
        $kept = $note !== null && $blockId === (string) $note->block_id ? [] : null;
        $blocks = ContentNoteBlocks::stored($this->db, $content['type'], $content['id'], $content['locale']);
        if ($blocks === null) {
            return $kept;
        }
        $block = $json !== '' ? ContentNoteBlocks::fromEditor($json) : null;
        if ($block !== null && $block['id'] === $blockId) {
            return ContentNoteBlocks::anchor($block);
        }
        $position = EditorJsBlockIdentity::locate($blocks, $blockId);

        return $position !== null ? ContentNoteBlocks::anchor($blocks[$position]) : $kept;
    }

    // ── Zuordnung nach dem Speichern ────────────────────────────────────────────────────────────────────────────

    /**
     * Notizen eines Inhalts ihren Blöcken neu zuordnen. Ohne Notizen in der ganzen Installation stellt das keine Abfrage.
     *
     * Texte aus älteren Versionen und wiederhergestellte alte Stände haben Blöcke ohne Kennung. Der Editor vergibt sie beim Öffnen; unter
     * welcher er eine Notiz dort zeigt, sagt er beim Speichern (`$shown`). Eine hier erfundene Kennung merkt sich die Notiz nie: Im Editor
     * heißt der Block anders, und nach der nächsten Änderung am Text fände sie ihn nicht mehr.
     *
     * @param array<int, string> $shown Nummer der Notiz => Kennung ihres Blocks im Editor, der gerade speichert
     */
    public function reconcile(string $type, int $id, array $shown = []): void
    {
        if ($id <= 0 || get_option(self::USED_OPTION, '') !== '1' || !$this->available()) {
            return;
        }
        $blocks = [];
        foreach ($this->notes->anchored($type, $id) as $note) {
            $locale = (string) $note->locale;
            if (!array_key_exists($locale, $blocks)) {
                $blocks[$locale] = ContentNoteBlocks::stored($this->db, $type, $id, $locale, false);
            }
            $position = EditorJsBlockIdentity::locate($blocks[$locale] ?? [], (string) $note->block_id)
                ?? EditorJsBlockIdentity::locate($blocks[$locale] ?? [], $shown[(int) $note->id] ?? '', (string) $note->block_hash);
            if ($position === null) {
                continue;
            }
            $anchor = ContentNoteBlocks::anchor($blocks[$locale][$position] + ['id' => (string) $note->block_id]);
            if ($anchor !== ['block_id' => (string) $note->block_id, 'block_type' => (string) $note->block_type, 'block_hash' => (string) $note->block_hash, 'excerpt' => (string) $note->excerpt]) {
                $this->notes->update((int) $note->id, $anchor);
            }
        }
    }

    /** Erinnerungen an fällige Aufgaben mit „Benachrichtigen“. @return int Zahl der Erinnerungen */
    public function remindDue(): int
    {
        return get_option(self::USED_OPTION, '') === '1' && $this->available() ? $this->notifier->remindDue() : 0;
    }

    // ── Helfer ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** Editor, in dem die Notizen dieser Sprache stehen, mit Sprung zur Notiz. */
    public static function editorUrl(string $type, int $id, string $locale, int $noteId = 0): string
    {
        $url = in_array($locale, ContentNoteAccess::MAIN_LOCALES, true)
            ? ContentWorkflow::editUrl($type, $id) . ($locale === 'en' && in_array($type, [ContentWorkflow::TYPE_POST, ContentWorkflow::TYPE_PAGE], true) ? '&lang=en' : '')
            : '/admin/translations?action=edit&type=' . ContentWorkflow::draftEntity($type) . '&locale=' . rawurlencode($locale) . '&id=' . $id;

        return $url . ($noteId > 0 ? '#contentNote-' . $noteId : '#contentNotes-' . $locale);
    }

    public static function date(string $value, bool $withTime = false): string
    {
        $time = $value !== '' ? strtotime($value) : false;

        return $time !== false ? date($withTime ? 'd.m.Y H:i' : 'd.m.Y', $time) : '';
    }

    /** Text aus der Sprachdatei, Bereich `content_notes`. */
    public static function text(string $name, string|int ...$args): string
    {
        $text = (string) __('content_notes.' . $name);

        return $args === [] ? $text : vsprintf($text, $args);
    }

    /** @param list<string|int> $args @return array{success: false, message: string, code: string} */
    private static function fail(string $text, string $code = 'invalid', array $args = []): array
    {
        return ['success' => false, 'message' => self::text($text, ...$args), 'code' => $code];
    }
}
