<?php
/**
 * Arbeitsseite „Freigaben und Aufgaben“ (4.5.1): was ein Konto an einem Inhalt sieht, auch wenn es dessen Editor nicht öffnen darf.
 *
 * Alles hier liest nur. Einen Inhalt bekommt, wer `content.review` hat und ihn bearbeiten darf; sonst gibt es ihn für dieses Konto nicht.
 * Entschieden wird über dieselben Wege wie in den Editoren, siehe admin/modules/content/ContentReviewsModule.php.
 *
 * @package CMSv2\Core\Services\Content\Approval
 */

declare(strict_types=1);

namespace CMS\Services\Content\Approval;

use CMS\Auth;
use CMS\Database;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraft;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\DraftProvider;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\Notes\ContentNoteService;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\ContentLocalizationService;
use CMS\Services\ReusableBlocks\ReusableBlockService;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentReviews
{
    public const ROUTE = '/admin/content-reviews';
    public const CAPABILITY = 'content.review';
    /** Vorschau für das iframe der Arbeitsseite; die Sprache steht wie bei Vorschau-Links am Anfang der Adresse. */
    public const PREVIEW_ROUTE = '/preview/review';

    private const MAIN_LOCALES = ['de', 'en'];

    private function __construct()
    {
    }

    /** Text `content_reviews.<name>` aus der Sprachdatei. */
    public static function text(string $name, string|int ...$args): string
    {
        $text = (string) __('content_reviews.' . $name);

        return $args === [] ? $text : vsprintf($text, $args);
    }

    public static function canAccess(): bool
    {
        return Auth::instance()->hasCapability(self::CAPABILITY) && DelegatedAdminAccess::canAccess('content-reviews', self::CAPABILITY);
    }

    // ── Adressen ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param string $type Typ aus ContentWorkflow oder `content_entry` */
    public static function url(string $type, int $id, string $locale = ''): string
    {
        return self::ROUTE . '?' . http_build_query(['type' => $type, 'id' => $id] + ($locale !== '' && !in_array($locale, self::MAIN_LOCALES, true) ? ['locale' => $locale] : []));
    }

    /**
     * Adresse für Mitteilungen und Mails: Wer den genannten Editor nicht öffnen darf, kommt auf die Arbeitsseite. Ohne `content.review`
     * bleibt es beim Editor.
     *
     * @param string $role Rolle der Person, die den Link bekommt
     * @param string $editorUrl Adresse eines Editors in der Verwaltung, auch mit Sprungziel
     */
    public static function urlFor(string $role, string $editorUrl): string
    {
        if ($role === ApprovalStages::ROLE_ADMIN || !ApprovalStages::roleCan($role, self::CAPABILITY)) {
            return $editorUrl;
        }
        $parts = parse_url($editorUrl);
        parse_str((string) ($parts['query'] ?? ''), $query);
        $type = match ($parts['path'] ?? '') {
            '/admin/posts' => ContentWorkflow::TYPE_POST,
            '/admin/pages' => ContentWorkflow::TYPE_PAGE,
            '/admin/translations' => is_string($query['type'] ?? null) ? $query['type'] : '',
            // Den Editor eigener Inhaltstypen öffnen auch andere Rollen.
            default => '',
        };
        $id = is_string($query['id'] ?? null) ? (int) $query['id'] : 0;
        if (!in_array($type, [ContentWorkflow::TYPE_POST, ContentWorkflow::TYPE_PAGE, 'content_entry'], true) || $id <= 0) {
            return $editorUrl;
        }

        return self::url($type, $id, is_string($query['locale'] ?? null) ? $query['locale'] : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    /** Editor eines Inhalts für das angemeldete Konto; leer, wenn es ihn nicht öffnen darf. */
    public static function editorUrl(string $type, string $locale, string $editUrl): string
    {
        $opens = Auth::instance()->isAdmin()
            || ($locale === '' && DelegatedAdminAccess::opensEditor(match ($type) { ContentWorkflow::TYPE_POST => 'posts', ContentWorkflow::TYPE_PAGE => 'pages', default => '' }))
            || ($locale !== '' && DelegatedAdminAccess::opensEditor('translations'))
            || ($locale === '' && ContentWorkflow::draftEntity($type) === 'content_entry' && DelegatedAdminAccess::routerAllows(DelegatedAdminAccess::CONTENT_ENTRIES_PAGE));

        return $opens ? $editUrl : '';
    }

    // ── Zähler ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Was auf ein Konto wartet, für das Menü: Inhalte zur Prüfung und offene Aufgaben. Ohne Freigabestufen und ohne Notizen 0 und keine
     * Abfrage; dann zeigen wie bisher „Beiträge“ und „Seiten“, was wartet.
     */
    public static function waiting(int $userId): int
    {
        $notes = self::usesNotes();
        if ($userId <= 0 || (!$notes && ApprovalStages::types() === [])) {
            return 0;
        }

        return ContentWorkflow::instance()->pendingCount($userId) + ($notes ? ContentNoteService::getInstance()->tasksFor($userId, 1, 1)['total'] : 0);
    }

    /** Gab es auf dieser Website schon einmal eine Notiz? */
    public static function usesNotes(): bool
    {
        return get_option(ContentNoteService::USED_OPTION, '') === '1';
    }

    // ── Ein Inhalt ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Ein Inhalt mit dem Stand, der geprüft wird: die Arbeitsfassung, sonst der Inhalt oder die Sprachfassung selbst.
     *
     * @return array{type: string, entity: string, id: int, locale: string, key: DraftKey, provider: DraftProvider, row: array<string, mixed>, kind: string, draft: ContentDraft|null, fields: array<string, mixed>, title: string, author_id: int, status: string}|null
     *         null, wenn es ihn nicht gibt, er im Papierkorb liegt oder das Konto kein Recht daran hat
     */
    public static function find(string $type, int $id, string $locale, int $userId): ?array
    {
        $locale = in_array($locale, self::MAIN_LOCALES, true) ? '' : $locale;
        if ($userId <= 0 || $id <= 0 || ($locale !== '' && !LocaleRegistry::isTableLocale($locale))) {
            return null;
        }
        if ($type === 'content_entry') {
            $type = ContentEntryRepository::getInstance()->typeOf($id)?->key ?? '';
        }
        if (!ContentWorkflow::isSupportedType($type)) {
            return null;
        }

        return ContentDraftService::getInstance()->reading(static function () use ($type, $id, $locale, $userId): ?array {
            $drafts = ContentDraftService::getInstance();
            $key = new DraftKey(ContentWorkflow::draftEntity($type), $id, $locale);
            $provider = $drafts->providerFor($key);
            $row = $provider?->row($key);
            if ($provider === null || $row === null || $provider->workflowType($row) !== $type || in_array(ContentStatus::TRASH, [$row['status'] ?? '', $row['entity']['status'] ?? ''], true)) {
                return null;
            }
            $authorId = (int) ($row['author_id'] ?? $row['entity']['author_id'] ?? 0);
            if (!ApprovalInbox::getInstance()->mayOpen($type, $id, $authorId, $locale, $userId, RuleFlags::hasAreaRules() ? ContentDraftService::subject($key, $row) : null)) {
                return null;
            }
            $live = $provider->supports($key, $row);
            $pending = !$live && $locale === '' && ($row['status'] ?? '') === ContentStatus::PENDING;
            $draft = $pending || !$drafts->available() ? null : $drafts->find($key, $provider);
            $draft = $draft !== null && $draft->readable && !$draft->isFinished() ? $draft : null;

            return [
                'type' => $type,
                'entity' => $key->type,
                'id' => $id,
                'locale' => $locale,
                'key' => $key,
                'provider' => $provider,
                'row' => $row,
                'kind' => $draft !== null ? ApprovalSubject::DRAFT : ($locale !== '' && !$live ? ApprovalSubject::TRANSLATION : ApprovalSubject::CONTENT),
                'draft' => $draft,
                'fields' => $draft !== null ? $drafts->mergedFields($key, $provider, $draft) : (array) $provider->currentFields($key),
                'title' => trim((string) ($row['title'] ?? '')) ?: (string) ($row['entity']['title'] ?? ''),
                'author_id' => $authorId,
                'status' => (string) ($row['status'] ?? ''),
            ];
        });
    }

    /**
     * Alles für die Ansicht eines Inhalts: Unterschiede oder Text, Verlauf und was das Konto entscheiden darf.
     *
     * @param array<string, mixed> $content aus `find()`
     * @return array<string, mixed>
     */
    public static function describe(array $content, int $userId): array
    {
        return ContentDraftService::getInstance()->reading(static function () use ($content, $userId): array {
            ['type' => $type, 'id' => $id, 'locale' => $locale, 'kind' => $kind, 'provider' => $provider, 'key' => $key] = $content;
            $history = ContentWorkflow::instance()->history($type, $id, 50, $locale);
            $state = $kind === ApprovalSubject::DRAFT ? (new DraftEditor())->state($key, $userId, row: $content['row']) : null;
            $decision = self::decision($content, $state, $userId);
            // Nach dem Kennzeichen lesen: Speichert dazwischen jemand, passt der gezeigte Text nicht mehr dazu, und die Freigabe wird abgelehnt.
            $content['fields'] = $state !== null && $state['fields'] !== [] ? $state['fields'] : ($kind === ApprovalSubject::DRAFT ? $content['fields'] : (array) $provider->currentFields($key));
            $submitted = $decision['waiting'] ? array_find($history, static fn (array $event): bool => in_array($event['action'], [ContentWorkflow::ACTION_SUBMITTED, ContentWorkflow::ACTION_DRAFT_SUBMITTED], true)) : null;
            $db = Database::instance();
            $author = $content['author_id'] > 0 ? $db->get_var("SELECT COALESCE(NULLIF(display_name, ''), username) FROM {$db->getPrefix()}users WHERE id = ?", [$content['author_id']]) : null;

            return [
                'type' => $type,
                'id' => $id,
                'locale' => $locale,
                'kind' => $kind,
                'title' => $content['title'] !== '' ? $content['title'] : self::text('untitled', $id),
                'type_label' => ContentWorkflow::typeLabel($type) . ($locale !== '' ? ' (' . LocaleRegistry::label($locale) . ')' : ''),
                'status' => $content['status'],
                'author' => (string) $author,
                'author_id' => $content['author_id'],
                'submitted' => $submitted,
                'decision' => $decision,
                'comparison' => $state['comparison'] ?? null,
                'hints' => $state['notes'] ?? [],
                'conflicts' => array_column($state['conflicts'] ?? [], 'label'),
                'overview' => DraftEditor::overview($provider, $key->type, $content['fields']),
                'history' => $history,
                'previews' => self::previews($content),
                'notes' => self::noteTexts($content),
                'url' => self::url($type, $id, $locale),
                'editor_url' => self::editorUrl($type, $locale, $provider->editUrl($key)),
            ];
        });
    }

    /**
     * Was wartet und was dieses Konto entscheiden darf. `seen` nennt den gezeigten Stand; das Formular schickt ihn mit.
     *
     * @param array<string, mixed> $content
     * @param array<string, mixed>|null $state aus `DraftEditor::state()`
     * @return array{waiting: bool, stages: array<string, mixed>|null, can_approve: bool, can_return: bool, reason: string, live: bool, seen: array<string, string>}
     */
    private static function decision(array $content, ?array $state, int $userId): array
    {
        ['type' => $type, 'id' => $id, 'locale' => $locale, 'kind' => $kind] = $content;
        $decision = ['waiting' => false, 'stages' => null, 'can_approve' => false, 'can_return' => false, 'reason' => '', 'live' => false, 'seen' => []];
        if ($kind === ApprovalSubject::DRAFT) {
            $review = $state['review'] ?? null;
            if ($review === null || !$review['pending']) {
                return $decision;
            }
            $blocked = $state['conflicts'] !== [];
            $stages = $review['stages'];
            if ($stages !== null && $blocked) {
                $stages = ['can_approve' => false, 'can_publish' => false, 'can_emergency' => false] + $stages;
            }

            return [
                'waiting' => true,
                'stages' => $stages,
                'can_approve' => $review['can_review'] && !$blocked,
                'can_return' => $review['can_return'],
                'reason' => match (true) {
                    $blocked => self::text('blocked_conflict', implode(', ', array_column($state['conflicts'], 'label'))),
                    $review['expired'] => ContentDraftService::text('review_expired_pending'),
                    $stages !== null || $review['can_review'] => '',
                    $review['alone'] => ContentDraftService::text('review.alone'),
                    $review['involved'] => ContentDraftService::text('review.involved'),
                    default => ContentDraftService::text('review.waiting'),
                },
                'live' => $state['live'],
                'seen' => [DraftEditor::FIELD_VERSION => $state['version'], DraftEditor::FIELD_READ => $state['read'], DraftEditor::FIELD_CONTROLS => $state['controls']],
            ];
        }
        if ($kind === ApprovalSubject::CONTENT && ($locale !== '' || $content['status'] !== ContentStatus::PENDING)) {
            return $decision;
        }
        $stages = ApprovalRunService::getInstance()->state($type, $id, $userId, $locale);
        if ($kind === ApprovalSubject::TRANSLATION) {
            return $stages === null ? $decision : ['waiting' => true, 'stages' => $stages, 'can_approve' => $stages['can_approve'], 'can_return' => $stages['can_return'], 'seen' => ['approval_version' => $stages['version']]] + $decision;
        }
        $reviews = $stages === null && ContentWorkflow::instance()->canReview($type, $id, $userId);
        $version = $content['entity'] === 'content_entry' ? ContentEntryService::version($content['row']) : EditLockService::getInstance()->version($type, $id);

        return [
            'waiting' => true,
            'stages' => $stages,
            'can_approve' => $stages['can_approve'] ?? $reviews,
            'can_return' => $stages['can_return'] ?? $reviews,
            'reason' => $stages !== null || $reviews ? '' : self::text('waiting_other'),
            'live' => true,
            'seen' => [EditLockService::FIELD_VERSION => ReusableBlockService::getInstance()->reviewVersion($version, $content['entity'], $id), 'approval_version' => (string) ($stages['version'] ?? '')],
        ];
    }

    /** Text je Sprache, zu dem Notizen gehören. @param array<string, mixed> $content @return array<string, string> */
    private static function noteTexts(array $content): array
    {
        $text = static fn (string $name): string => is_scalar($content['fields'][$name] ?? null) ? (string) $content['fields'][$name] : '';

        return $content['locale'] !== '' ? [$content['locale'] => $text('content')] : ['de' => $text('content'), 'en' => $text('content' . self::suffix('en'))];
    }

    /** Vorschauen je Sprache; Englisch nur, wenn es einen englischen Titel oder Text gibt. @param array<string, mixed> $content @return array<string, string> Sprache => Adresse */
    private static function previews(array $content): array
    {
        $filled = static fn (string $name): bool => trim((string) (is_scalar($content['fields'][$name] ?? null) ? $content['fields'][$name] : '')) !== '';
        $locales = $content['locale'] !== '' ? [$content['locale']] : ['de', ...($filled('title' . self::suffix('en')) || $filled('content' . self::suffix('en')) ? ['en'] : [])];
        $query = '?' . http_build_query(['type' => $content['type'], 'id' => $content['id']]);

        return array_combine($locales, array_map(static fn (string $locale): string => ContentLocalizationService::getInstance()->buildLocalizedPath(self::PREVIEW_ROUTE, $locale) . $query, $locales));
    }

    private static function suffix(string $locale): string
    {
        return $locale === 'de' ? '' : '_' . $locale;
    }

    /**
     * Zeile für die Vorschau auf der Arbeitsseite, in der Form des Vorschau-Links; null ohne Recht.
     *
     * @return array{type: string, row: array<string, mixed>}|null
     */
    public static function previewRow(string $type, int $id, string $locale, int $userId): ?array
    {
        $content = self::canAccess() ? self::find($type, $id, $locale, $userId) : null;
        $row = $content !== null ? $content['provider']->previewRow($content['key'], $content['fields'], $locale) : null;

        return $row !== null ? ['type' => $content['type'], 'row' => $row] : null;
    }
}
