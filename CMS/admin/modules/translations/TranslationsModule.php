<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Database;
use CMS\Logger;
use CMS\Security;
use CMS\Services\AdminMenu\DelegatedAdminAccess;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\ChangeSource;
use CMS\Services\Content\ContentLock;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\EnglishSeo;
use CMS\Services\Content\Drafts\TranslationDraftProvider;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\EditVersionGuard;
use CMS\Services\Content\Translation\ContentTexts;
use CMS\Services\Content\Translation\FeatureTranslation;
use CMS\Services\Content\Translation\HubTranslationService;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\MachineTranslationService;
use CMS\Services\Content\Translation\Provider\TranslationProviderException;
use CMS\Services\Content\Translation\TermTranslationService;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationGlossary;
use CMS\Services\Content\Translation\TranslationMirror;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Translation\XliffExchangeService;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\CsvExchange;
use CMS\Services\Downloads\DownloadPage;
use CMS\Services\Search\SearchIndexService;
use CMS\Services\SEOService;
use CMS\Services\SiteTable\SiteTableRepository;
use CMS\Services\TranslationStatusService;

/**
 * Übersetzungen (4.4.0, V44-02): Editor der Sprachfassungen und Auswahl der Inhaltssprachen.
 */
final class TranslationsModule
{
    public const ROUTE = '/admin/translations';
    public const LOCALE_CAPABILITY = 'manage_settings';
    /** Anfang des Stands englischer SEO-Angaben, die aus einer Arbeitsfassung kommen */
    private const FROM_DRAFT = 'draft-';

    private readonly TranslationEditorService $editor;
    private readonly TranslationRepository $repository;
    private readonly int $userId;

    public function __construct()
    {
        $this->editor = TranslationEditorService::getInstance();
        $this->repository = TranslationRepository::getInstance();
        $this->userId = (int) (Auth::instance()->currentUser()->id ?? 0);
    }

    public static function editUrl(string $type, int $id, string $locale): string
    {
        return self::ROUTE . '?' . http_build_query(['action' => 'edit', 'type' => $type, 'id' => $id, 'locale' => $locale]);
    }

    /** Öffnet das Konto den Editor des Ausgangstexts? Ohne Administratorrolle fehlen sonst die Links dorthin (4.6.1). */
    public static function opensSource(string $type): bool
    {
        return Auth::instance()->isAdmin() || match ($type) {
            'post' => DelegatedAdminAccess::opensEditor('posts'),
            'page' => DelegatedAdminAccess::opensEditor('pages'),
            'content_entry' => DelegatedAdminAccess::routerAllows(DelegatedAdminAccess::CONTENT_ENTRIES_PAGE),
            default => false,
        };
    }

    public static function canManageLocales(): bool
    {
        return Auth::instance()->hasCapability(self::LOCALE_CAPABILITY);
    }

    /**
     * @param array<string, mixed>|null $form anzuzeigende Werte statt der gespeicherten: title, slug, excerpt, content, status, meta
     * @param array<string, mixed> $posted abgesendetes Formular: Sein geladener Stand gilt weiter
     * @param array<string, mixed>|null $result Ablehnung, zu der die Ansicht Rückfragen zeigt (4.5.0)
     * @return array<string, mixed>|null Kontext der Bearbeitung; null = Übersicht
     */
    public function editContext(string $type, int $id, string $locale, ?array $form = null, array $posted = [], ?array $result = null): ?array
    {
        if (!isset(TranslationRepository::TYPES[$type]) || !TranslationEditorService::canEdit($type, $id, locale: $locale)
            || ($locale !== 'en' && !TranslationRepository::storesLocale($type, $locale))) {
            return null;
        }
        $entity = $this->editor->entity($type, $id);
        if ($entity === null) {
            return null;
        }
        $seoOnly = self::seoOnly($type, $locale);
        if ($seoOnly) {
            // Titel und Text pflegt der Editor des Inhalts; der Spiegel nimmt hier nur die SEO-Angaben auf.
            TranslationMirror::getInstance()->sync($type, $id);
        }
        $row = $this->repository->find($type, $id, $locale);
        $englishDraft = $seoOnly ? $this->englishDraft($type, $id) : null;
        // Ist die englische Fassung während der Bearbeitung verschwunden, bleiben die abgelehnten Eingaben stehen.
        if ($seoOnly && $form === null && $row === null && ($englishDraft === null || !self::hasEnglish($englishDraft['fields']))) {
            return null;
        }
        $draftState = $seoOnly || $row === null ? null : (new DraftEditor())->state(new DraftKey($type, $id, $locale), $this->userId, $posted !== [] ? $posted : null, $result);
        $stored = $row !== null ? TranslationEditorService::snapshot($row) : [];
        $values = $draftState !== null && $draftState['fields'] !== []
            ? TranslationDraftProvider::toInput($type, $draftState['fields'])
            : ['title' => (string) ($stored['title'] ?? ''), 'slug' => (string) ($stored['slug'] ?? ''), 'excerpt' => (string) ($stored['excerpt'] ?? ''), 'content' => (string) ($stored['content'] ?? ''),
                'meta' => $englishDraft !== null ? self::draftMeta($englishDraft) : (is_array($stored['meta'] ?? null) ? $stored['meta'] : [])];
        $values['status'] = (string) ($stored['status'] ?? TranslationRepository::DRAFT);
        foreach ($form ?? [] as $field => $value) {
            if (array_key_exists($field, $values) && ($field === 'meta' ? is_array($value) : is_string($value))) {
                $values[$field] = $field === 'meta' ? array_filter($value, 'is_string') : $value;
            }
        }
        $public = $row !== null && $row['status'] === TranslationRepository::PUBLISHED && \cms_post_is_publicly_visible($entity)
            && ($type !== FeatureTranslation::DOWNLOAD || DownloadPage::isEnabled());

        return [
            'section' => 'edit',
            'view_file' => dirname(__DIR__, 2) . '/views/content/translation-edit.php',
            'page_title' => 'Übersetzung bearbeiten',
            'page_assets' => ['js' => [cms_asset_url('js/admin-content-editor.js'), cms_asset_url('js/admin-content-notes.js')], 'css' => [...($draftState !== null ? [cms_asset_url('css/admin-editor-tools.css')] : []), cms_asset_url('css/admin-content-notes.css')]],
            'template_vars' => ['editorMediaToken' => Security::instance()->generateToken('editorjs_media')],
            'data' => [
                'type' => $type,
                'id' => $id,
                'locale' => $locale,
                'seo_only' => $seoOnly,
                'seo_draft' => $englishDraft !== null,
                'draft' => $draftState,
                'edit_guard' => $draftState !== null && is_array($result['edit_conflict'] ?? null)
                    ? EditLockService::getInstance()->editorState(EditLockService::TYPE_TRANSLATION, $id, $this->userId, $posted, $result['edit_conflict'], TranslationEditorService::version($type, $locale, $row)) : null,
                'meta_fields' => FeatureTranslation::metaFields($type),
                'entity' => $entity,
                'exists' => $row !== null,
                'stored_content' => (string) ($row['content_json'] ?? ''),
                'edit_version' => $seoOnly ? $this->englishVersion($type, $id) : TranslationEditorService::version($type, $locale, $row),
                'edit_form' => $posted,
                'status_notice' => $row !== null && !$seoOnly ? EditVersionGuard::statusNotice(ContentStatus::label((string) $row['status']), ContentStatus::label((string) $values['status'])) : '',
                'values' => $values,
                'outdated' => $row !== null && !$seoOnly && !TranslationStatusService::matchesSource((string) ($row['source_version'] ?? ''), $entity),
                'updated_at' => (string) ($row['updated_at'] ?? ''),
                'can_publish' => $this->editor->canPublish($type, $entity, $this->userId, locale: $locale),
                'approval' => $seoOnly || $row === null ? null : $this->approvalState($type, $id, $locale, (string) $row['status']),
                'glossary' => !$seoOnly ? $this->glossaryMatches($entity, $locale) : [],
                'revisions' => !$seoOnly ? $this->repository->revisions($type, $id, $locale) : [],
                'public_url' => $public ? rtrim((string) SITE_URL, '/') . $this->editor->path($type, $entity, $locale, (string) ($row['slug'] ?? '')) : '',
            ],
        ];
    }

    /** Titel und Text stehen in den Spalten des Inhalts; hier gibt es nur die SEO-Angaben. */
    private static function seoOnly(string $type, string $locale): bool
    {
        return $locale === 'en' && !TranslationRepository::isTableOnly($type);
    }

    /** @return array<string, mixed>|null lesbare Arbeitsfassung des Inhalts selbst: Seine englischen SEO-Angaben gehören dazu (4.5.0) */
    private function englishDraft(string $type, int $id): ?array
    {
        $compared = ContentDraftService::getInstance()->compare(new DraftKey($type, $id), $this->userId);

        return $compared['success'] && array_key_exists(EnglishSeo::FIELD, $compared['fields']) ? $compared : null;
    }

    /** @param array<string, mixed> $draft aus `englishDraft()` @return array<string, string> */
    private static function draftMeta(array $draft): array
    {
        return EnglishSeo::decode($draft['fields'][EnglishSeo::FIELD]);
    }

    /** @param array<string, mixed> $fields */
    private static function hasEnglish(array $fields): bool
    {
        return trim((string) ($fields[DraftFields::english('title')] ?? '')) !== '' || TranslationStatusService::hasBody((string) ($fields[DraftFields::english('content')] ?? ''));
    }

    /**
     * Stand der englischen SEO-Angaben, den das Formular zeigt: aus der Arbeitsfassung des Inhalts, sonst der veröffentlichte. Er nennt auch,
     * woher sie kamen: Gibt es die Fassung nicht mehr, gingen die Eingaben sofort online statt mit ihr.
     *
     * @param bool $plain nur die Angaben
     */
    private function englishVersion(string $type, int $id, bool $plain = false): string
    {
        $draft = $this->englishDraft($type, $id);

        $meta = $draft !== null ? self::draftMeta($draft) : ($this->repository->find($type, $id, 'en')['meta'] ?? []);

        return ($draft !== null && !$plain ? self::FROM_DRAFT : '') . EditVersionGuard::fingerprint(['meta' => $meta]);
    }

    /** Warum sich diese Sprachfassung hier nicht ändern lässt; leer, wenn doch. Die Sprache zuerst: Das Recht hat, wer sie nur abgeschaltet findet. */
    private static function refusal(string $type, int $id, string $locale): string
    {
        return match (true) {
            !TranslationRepository::storesLocale($type, $locale) => ContentDraftService::text('locale_off'),
            !TranslationEditorService::canEdit($type, $id, locale: $locale) => 'Dafür fehlt die Berechtigung.',
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function save(string $type, int $id, string $locale, array $post): array
    {
        if (!TranslationEditorService::canEdit($type, $id, locale: $locale)) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        if (self::seoOnly($type, $locale)) {
            return $this->saveEnglishMeta($type, $id, $post);
        }
        if (!TranslationRepository::storesLocale($type, $locale)) {
            return ['success' => false, 'error' => ContentDraftService::text('locale_off')];
        }
        $direct = fn (array $form): array => EditVersionGuard::guardedSave(
            'translation:' . $type . ':' . $id . ':' . $locale,
            $form,
            fn (): string => TranslationEditorService::version($type, $locale, $this->repository->find($type, $id, $locale)),
            fn (): array => $this->editor->save($type, $id, $locale, self::input($type, $form), $this->userId)
        );
        $result = (new DraftEditor())->save(new DraftKey($type, $id, $locale), $post, $this->userId, $direct);

        if ($result['success'] && !empty($post['approval_submit'])) {
            // „Zur Prüfung einreichen“ speichert zuerst, wie im Editor des Inhalts (4.5.1).
            $comment = is_string($post['approval_comment'] ?? null) ? $post['approval_comment'] : '';
            $result = ApprovalRunService::getInstance()->submitTranslation(TranslationEditorService::workflowType($type, $id), $id, $locale, $this->userId, ContentWorkflow::cleanComment($comment)) + $result;
        }

        return $result['success'] || !empty($post['approval_submit']) && isset($result['message']) ? $result + ['__redirect' => self::editUrl($type, $id, $locale)] : $this->rejected($type, $id, $locale, $post, $result);
    }

    /**
     * Freigabestufen einer Sprachfassung, die noch ein Entwurf ist (4.5.1). Bei veröffentlichten prüft die Arbeitsfassung.
     *
     * @return array{state: array<string, mixed>|null, type: string, returned: array{created_at: string, user_name: string, comment: string}|null}|null null ohne Stufen
     */
    private function approvalState(string $type, int $id, string $locale, string $status): ?array
    {
        $workflowType = ApprovalStages::types() !== [] && $status !== TranslationRepository::PUBLISHED ? TranslationEditorService::workflowType($type, $id) : '';
        if (!ApprovalStages::isActive($workflowType)) {
            return null;
        }
        $state = ApprovalRunService::getInstance()->state($workflowType, $id, $this->userId, $locale);
        $last = $state === null ? array_find(
            ContentWorkflow::instance()->history($workflowType, $id, 20, $locale),
            static fn (array $event): bool => in_array($event['action'], [ContentWorkflow::ACTION_RETURNED, ContentWorkflow::ACTION_SUBMITTED, ContentWorkflow::ACTION_WITHDRAWN], true)
        ) : null;

        return ['state' => $state, 'type' => $workflowType, 'returned' => $last !== null && $last['action'] === ContentWorkflow::ACTION_RETURNED ? $last : null];
    }

    /**
     * Entscheidung über eine eingereichte Sprachfassung, die noch ein Entwurf ist (4.5.1).
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function approval(string $type, int $id, string $locale, array $post): array
    {
        $refused = self::refusal($type, $id, $locale);
        if ($refused !== '') {
            return ['success' => false, 'error' => $refused];
        }
        $text = static fn (string $name): string => is_string($post[$name] ?? null) ? $post[$name] : '';
        $runs = ApprovalRunService::getInstance();
        $workflowType = TranslationEditorService::workflowType($type, $id);
        $comment = ContentWorkflow::cleanComment($text('approval_comment'));
        $seen = $text('approval_version');

        return match ($text('approval_step')) {
            'approve' => $runs->approve($workflowType, $id, $this->userId, $seen, $comment, $locale),
            'emergency' => $runs->emergency($workflowType, $id, $this->userId, $seen, $comment, $locale),
            'publish' => $runs->publishApproved($workflowType, $id, $this->userId, $seen, $locale),
            'return' => $runs->returnToAuthor($workflowType, $id, $this->userId, $comment, $locale),
            'withdraw' => $runs->withdrawTranslation($workflowType, $id, $locale, $this->userId),
            default => ['success' => false, 'error' => 'Unbekannte Freigabe-Aktion.'],
        } + ['__redirect' => self::editUrl($type, $id, $locale)];
    }

    /**
     * Zeigt das Fenster eine Sprachfassung, die inzwischen jemand gelöscht hat? Vom Inhalt selbst gibt es sie dann noch.
     *
     * @param array<string, mixed> $post
     */
    private function deleted(string $type, int $id, string $locale, array $post): bool
    {
        $base = $post[EditVersionGuard::FIELD_VERSION] ?? '';

        return is_string($base) && $base !== '' && $base !== TranslationEditorService::version($type, $locale, null)
            && $this->repository->find($type, $id, $locale) === null && $this->editor->entity($type, $id) !== null;
    }

    /**
     * Eingaben nach einem abgelehnten Vorgang behalten.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $result
     * @param bool $saving false nach Verwerfen und Laden einer Version: Nur der Vergleich gehört dann in die Ansicht
     * @return array<string, mixed>
     */
    private function rejected(string $type, int $id, string $locale, array $post, array $result, bool $saving = true): array
    {
        if ($this->deleted($type, $id, $locale, $post)) {
            // Ab hier ist es eine neue Fassung. Wer nur eine Arbeitsfassung sichern wollte, soll damit nichts veröffentlichen.
            $result = ['success' => false, 'error' => ContentDraftService::text('translation_deleted')];
            $post = ['status' => TranslationRepository::DRAFT] + array_diff_key($post, array_flip([EditVersionGuard::FIELD_VERSION, EditVersionGuard::FIELD_CONFIRM, ...DraftEditor::FORM_FIELDS]));
        }
        [$shown] = (new DraftEditor())->formInput(new DraftKey($type, $id, $locale), $post, $this->userId, 'de', !empty($result['draft_stored']));
        // Eine schon gegebene Antwort zum Status gilt weiter, solange andere Fragen offen sind.
        $confirmed = array_intersect_key($post, [EditVersionGuard::FIELD_CONFIRM => 1]);
        $context = $this->editContext($type, $id, $locale, self::input($type, $shown), EditVersionGuard::rejectedForm($post, $result) + $confirmed, $saving || !empty($result['draft_compare']) ? $result : null);

        return $context !== null ? array_diff_key($result, ['draft' => 1]) + ['render_inline' => true, 'runtime_context' => $context] : $result;
    }

    /**
     * Englische SEO-Angaben: in die Arbeitsfassung des Inhalts, wenn es eine gibt, sonst sofort wie bisher.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function saveEnglishMeta(string $type, int $id, array $post): array
    {
        $post = array_diff_key($post, array_flip(DraftEditor::FORM_FIELDS));
        $input = ['meta' => is_array($post['meta'] ?? null) ? $post['meta'] : []];
        $fromDraft = str_starts_with(is_string($post[EditVersionGuard::FIELD_VERSION] ?? null) ? $post[EditVersionGuard::FIELD_VERSION] : '', self::FROM_DRAFT);
        $result = EditVersionGuard::guardedSave('translation:' . $type . ':' . $id . ':en', $post, fn (): string => $this->englishVersion($type, $id), function () use ($type, $id, $input): array {
            $draft = $this->englishDraft($type, $id);
            if ($draft === null) {
                return $this->editor->save($type, $id, 'en', $input, $this->userId);
            }
            TranslationMirror::getInstance()->sync($type, $id);
            if (!self::hasEnglish($draft['fields']) && $this->repository->find($type, $id, 'en') === null) {
                return ['success' => false, 'error' => TranslationEditorService::NO_ENGLISH];
            }
            $meta = $this->editor->cleanMeta($type, $input['meta']);
            if (isset($meta['error'])) {
                return ['success' => false, 'error' => $meta['error']];
            }
            $saved = ContentDraftService::getInstance()->save(new DraftKey($type, $id), [EnglishSeo::FIELD => EnglishSeo::encode($meta['values'])], $this->userId, 'en', $draft['version']);

            return $saved['success'] ? ['success' => true, 'message' => $saved['draft'] !== null ? ContentDraftService::text('seo_saved') . (!empty($saved['withdrawn']) ? ' ' . ContentDraftService::text('saved_withdrawn') : '') : (string) $saved['message']] : [
                'success' => false,
                // Geprüft ist die ganze Fassung. Ein Fehler darin steht in keinem Feld dieser Seite.
                'error' => ($saved['code'] ?? '') === ContentDraftService::CODE_INVALID ? ContentDraftService::text('seo_draft_invalid', (string) $saved['error']) : (string) $saved['error'],
            ];
        }, fn (): string => $this->englishVersion($type, $id, true)); // Eine neue Fassung mit denselben Angaben ist keine Frage wert.
        if ($fromDraft && isset($result[EditVersionGuard::CONFLICT]) && !str_starts_with($result[EditVersionGuard::CONFLICT], self::FROM_DRAFT)) {
            $result['error'] = ContentDraftService::text('seo_draft_gone');
        }
        if ($result['success']) {
            return $result + ['__redirect' => self::editUrl($type, $id, 'en')];
        }
        $context = $this->editContext($type, $id, 'en', $input, EditVersionGuard::rejectedForm($post, $result));

        return $context !== null ? $result + ['render_inline' => true, 'runtime_context' => $context] : $result;
    }

    /** @param array<string, mixed> $post @return array<string, mixed> Eingabe für TranslationEditorService samt Status */
    private static function input(string $type, array $post): array
    {
        return TranslationDraftProvider::toInput($type, TranslationDraftProvider::fromForm($type, $post)) + ['status' => is_string($post['status'] ?? null) ? $post['status'] : ''];
    }

    /** @return array<string, mixed> */
    public function createFromSource(string $type, int $id, string $locale): array
    {
        if (!TranslationEditorService::canEdit($type, $id, locale: $locale)) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        $result = $this->editor->createFromSource($type, $id, $locale, $this->userId);
        if ($result['success']) {
            $result['message'] = 'Entwurf mit dem deutschen Text angelegt. Öffentlich wird die Fassung erst mit dem Status „Veröffentlicht“.';
            $result['__redirect'] = self::editUrl($type, $id, $locale);
        }

        return $result;
    }

    /**
     * Version wiederherstellen. Gibt es eine Arbeitsfassung, kommen die Texte dort hinein, sofern das Fenster sie gezeigt hat (4.5.0).
     *
     * @param array<string, mixed> $post Angaben des Fensters
     * @return array<string, mixed>
     */
    public function restore(string $type, int $id, string $locale, int $revisionId, array $post = []): array
    {
        $refused = self::refusal($type, $id, $locale);
        if ($refused !== '') {
            return ['success' => false, 'error' => $refused, '__redirect' => self::editUrl($type, $id, $locale)];
        }
        $version = $this->repository->revision($revisionId, $type, $id, $locale);
        $direct = fn (): array => $this->editor->restoreRevision($type, $id, $locale, $revisionId, $this->userId);
        $result = $version !== null ? (new DraftEditor())->replace(new DraftKey($type, $id, $locale), $post, $this->revisionFields($type, $id, $locale, $version), $this->userId, $direct) : $direct();

        return array_diff_key($result, ['draft' => 1]) + ['__redirect' => self::editUrl($type, $id, $locale)];
    }

    /** @param array<string, mixed> $version @return array<string, string> Texte und SEO-Angaben; die Adresse bleibt wie beim Laden in Beiträgen und Seiten */
    private function revisionFields(string $type, int $id, string $locale, array $version): array
    {
        return TranslationDraftProvider::fromRevision($type, $version, $this->repository->find($type, $id, $locale), $this->editor->entity($type, $id));
    }

    /** Rückfrage vor dem Laden einer Version in die Arbeitsfassung (4.5.0). @param array<string, string> $changes aus `DraftEditor::state()` */
    public static function revisionQuestion(string $type, array $changes): string
    {
        return DraftEditor::revisionQuestion($changes, array_keys(array_diff_key(TranslationDraftProvider::fromRevision($type, []), [TranslationDraftProvider::SOURCE => 1])));
    }

    /**
     * Arbeitsfassung verwerfen oder eine frühere Version hineinladen (4.5.0).
     *
     * @param int $revisionId 0 = verwerfen
     * @param array<string, mixed> $post Formular des Editors
     * @return array<string, mixed>
     */
    public function changeDraft(string $type, int $id, string $locale, int $revisionId, array $post): array
    {
        $refused = self::refusal($type, $id, $locale);
        if ($refused !== '') {
            return ['success' => false, 'error' => $refused];
        }
        $key = new DraftKey($type, $id, $locale);
        $version = $revisionId > 0 ? $this->repository->revision($revisionId, $type, $id, $locale) : null;
        if ($revisionId === 0) {
            $result = (new DraftEditor())->discard($key, $post, $this->userId);
        } elseif ($version === null) {
            $result = ['success' => false, 'error' => ContentDraftService::text('revision_missing')];
        } else {
            $created = array_column($this->repository->revisions($type, $id, $locale), 'created_at', 'id')[$revisionId] ?? '';
            $slug = (string) ($version['slug'] ?? '');
            $notes = $slug !== '' && $slug !== (string) ($this->repository->find($type, $id, $locale)['slug'] ?? '') ? [ContentDraftService::text('revision_slug', $slug)] : [];
            $result = (new DraftEditor())->loadRevision($key, $post, $this->revisionFields($type, $id, $locale, $version), $this->userId, (string) $created, $notes);
        }

        return $result['success'] ? array_diff_key($result, ['draft' => 1]) + ['__redirect' => self::editUrl($type, $id, $locale)] : $this->rejected($type, $id, $locale, $post, $result, false);
    }

    /**
     * Freigabe und Vorschau-Links der Arbeitsfassung (4.5.0).
     *
     * @param array<string, mixed> $post Formular des Editors
     * @return array<string, mixed>
     */
    public function draftWorkflow(string $type, int $id, string $locale, array $post): array
    {
        $refused = self::refusal($type, $id, $locale);
        if ($refused !== '') {
            return ['success' => false, 'error' => $refused];
        }
        $result = (new DraftEditor())->workflow(new DraftKey($type, $id, $locale), $post, $this->userId);

        return $result['success'] ? array_diff_key($result, ['draft' => 1]) + ['__redirect' => self::editUrl($type, $id, $locale)] : $this->rejected($type, $id, $locale, $post, $result);
    }

    /**
     * @param array<string, mixed> $post nennt mit `draft_version` die Arbeitsfassung, die das Fenster gezeigt hat (4.5.0)
     * @return array<string, mixed>
     */
    public function delete(string $type, int $id, string $locale, array $post = []): array
    {
        if (!TranslationEditorService::canEdit($type, $id, locale: $locale)) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        $delete = fn (): array => $this->editor->delete($type, $id, $locale, $this->userId);
        $result = !TranslationRepository::storesLocale($type, $locale) ? $delete() : ContentLock::run(($key = new DraftKey($type, $id, $locale))->lockKey(), function () use ($key, $post, $delete): array {
            $state = (new DraftEditor())->state($key, $this->userId);

            return $state !== null && $state['exists'] && ($post[DraftEditor::FIELD_VERSION] ?? '') !== $state['version']
                ? ['success' => false, 'type' => 'warning', 'error' => ContentDraftService::text('translation_delete_unseen')]
                : $delete();
        });

        return $result + ['__redirect' => $result['success'] ? self::ROUTE : self::editUrl($type, $id, $locale)];
    }

    // ── Kategorien, Schlagwörter und Hub-Sites ──────────────────────────────

    public const TERMS_PER_PAGE = 50;

    public static function canEditTexts(string $type): bool
    {
        $auth = Auth::instance();

        return $auth->hasCapability('manage_translations') && match ($type) {
            'category', 'tag' => $auth->hasCapability('edit_all_posts'),
            HubTranslationService::TYPE => $auth->hasCapability('manage_settings'),
            default => false,
        };
    }

    /** @return list<string> Sprachen, in denen ein Text dieser Art hier bearbeitet wird */
    public static function textLocales(string $type): array
    {
        // Englische Hub-Texte stehen im Editor der Hub-Site.
        return $type === HubTranslationService::TYPE ? LocaleRegistry::additional() : ['en', ...LocaleRegistry::additional()];
    }

    public static function termsUrl(string $type, string $locale, string $search = '', int $page = 1): string
    {
        return self::ROUTE . '?' . http_build_query(array_filter(['action' => 'terms', 'type' => $type, 'locale' => $locale, 'q' => $search, 'page' => $page > 1 ? $page : null], static fn (mixed $value): bool => $value !== null && $value !== ''));
    }

    public static function hubUrl(int $id, string $locale): string
    {
        return self::ROUTE . '?' . http_build_query(['action' => 'hub', 'id' => $id, 'locale' => $locale]);
    }

    /** @return array<string, array{label: string, total: int, done: array<string, int>}> Stand je Art und Sprache */
    public function textOverview(): array
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $overview = [];
        foreach (TermTranslationService::TYPES as $type => $table) {
            $total = self::canEditTexts($type) ? (int) $db->get_var("SELECT COUNT(*) FROM {$prefix}{$table}") : 0;
            if ($total > 0) {
                $overview[$type] = ['label' => $type === 'category' ? 'Kategorien' : 'Schlagwörter', 'total' => $total, 'done' => []];
                foreach (self::textLocales($type) as $locale) {
                    $overview[$type]['done'][$locale] = count(TermTranslationService::getInstance()->all($type, $locale));
                }
            }
        }

        return $overview;
    }

    /** @return list<object> Hub-Sites für die Liste */
    public function hubs(): array
    {
        if (!self::canEditTexts(HubTranslationService::TYPE) || self::textLocales(HubTranslationService::TYPE) === []) {
            return [];
        }
        $db = Database::instance();

        return $db->get_results("SELECT id, table_name FROM {$db->getPrefix()}site_tables WHERE " . \CMS\Services\SiteTable\SiteTableSql::IS_HUB . " AND trashed_at IS NULL ORDER BY table_name ASC LIMIT 200") ?: [];
    }

    /** @param list<int> $ids angezeigte Begriffe: Änderungen an anderen stören nicht */
    private static function termsVersion(string $type, string $locale, array $ids): string
    {
        sort($ids);
        $stored = TermTranslationService::getInstance()->all($type, $locale);

        return EditVersionGuard::fingerprint(array_map(static fn (int $id): array => ['id' => $id] + ($stored[$id] ?? []), $ids));
    }

    /**
     * @param array<string, mixed> $posted abgesendetes Formular: Sein geladener Stand gilt weiter
     * @return array<string, mixed>|null
     */
    public function termsContext(string $type, string $locale, string $search, int $page, ?array $form = null, array $posted = []): ?array
    {
        if (!isset(TermTranslationService::TYPES[$type]) || !self::canEditTexts($type) || !in_array($locale, self::textLocales($type), true)) {
            return null;
        }
        $db = Database::instance();
        $table = $db->getPrefix() . TermTranslationService::TYPES[$type];
        $search = mb_substr(trim($search), 0, 100);
        $where = $search !== '' ? 'WHERE name LIKE ?' : '';
        $params = $search !== '' ? ['%' . \cms_escape_like($search) . '%'] : [];
        $total = (int) $db->get_var("SELECT COUNT(*) FROM {$table} {$where}", $params);
        $pages = max(1, (int) ceil($total / self::TERMS_PER_PAGE));
        $page = max(1, min($pages, $page));
        $translations = TermTranslationService::getInstance()->all($type, $locale);
        $items = [];
        foreach ($db->get_results("SELECT id, name, slug, slug_en, description FROM {$table} {$where} ORDER BY name ASC, id ASC LIMIT " . self::TERMS_PER_PAGE . ' OFFSET ' . (($page - 1) * self::TERMS_PER_PAGE), $params) ?: [] as $row) {
            $values = $translations[(int) $row->id] ?? ['name' => '', 'slug' => '', 'description' => ''];
            foreach (is_array($form[(int) $row->id] ?? null) ? $form[(int) $row->id] : [] as $field => $value) {
                if (isset($values[$field]) && is_string($value)) {
                    $values[$field] = $value;
                }
            }
            $items[] = ['id' => (int) $row->id, 'source' => (array) $row, 'values' => $values];
        }

        return [
            'section' => 'terms',
            'view_file' => dirname(__DIR__, 2) . '/views/content/translation-terms.php',
            'page_title' => 'Begriffe übersetzen',
            'data' => ['type' => $type, 'locale' => $locale, 'locales' => self::textLocales($type), 'search' => $search, 'page' => $page, 'pages' => $pages, 'total' => $total, 'items' => $items,
                'edit_version' => self::termsVersion($type, $locale, array_column($items, 'id')), 'edit_form' => $posted],
        ];
    }

    /** @return array<string, mixed> */
    public function saveTerms(string $type, string $locale, array $post): array
    {
        if (!self::canEditTexts($type)) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        $terms = is_array($post['terms'] ?? null) ? array_slice($post['terms'], 0, self::TERMS_PER_PAGE, true) : [];
        $search = is_string($post['q'] ?? null) ? $post['q'] : '';
        $page = is_scalar($post['page'] ?? null) ? (int) $post['page'] : 1;
        $result = EditVersionGuard::guardedSave(
            'terms:' . $type . ':' . $locale,
            $post,
            static fn (): string => self::termsVersion($type, $locale, array_map('intval', array_keys($terms))),
            fn (): array => TermTranslationService::getInstance()->save($type, $locale, $terms, $this->userId)
        );
        if ($result['success']) {
            return $result + ['__redirect' => self::termsUrl($type, $locale, $search, $page)];
        }
        $context = $this->termsContext($type, $locale, $search, $page, $terms, EditVersionGuard::rejectedForm($post, $result));

        return $context !== null ? $result + ['render_inline' => true, 'runtime_context' => $context] : $result;
    }

    /**
     * @param array<string, mixed>|null $form abgelehnte Eingaben (Schlüssel => Text)
     * @param array<string, mixed> $posted abgesendetes Formular: Sein geladener Stand gilt weiter
     * @return array<string, mixed>|null
     */
    public function hubContext(int $id, string $locale, ?array $form = null, array $posted = []): ?array
    {
        $hub = $this->hub($id);
        if ($hub === null || !self::canEditTexts(HubTranslationService::TYPE) || !LocaleRegistry::isTableLocale($locale)) {
            return null;
        }

        return [
            'section' => 'hub',
            'view_file' => dirname(__DIR__, 2) . '/views/content/translation-hub.php',
            'page_title' => 'Hub-Site übersetzen',
            'data' => [
                'id' => $id,
                'name' => (string) $hub['name'],
                'locale' => $locale,
                'locales' => self::textLocales(HubTranslationService::TYPE),
                'texts' => HubTranslationService::texts($hub),
                'values' => ($form !== null ? array_filter($form, 'is_string') : []) + HubTranslationService::getInstance()->map($id, $locale),
                'edit_version' => EditVersionGuard::fingerprint(HubTranslationService::getInstance()->map($id, $locale)),
                'edit_form' => $posted,
                'public_url' => trim((string) ($hub['settings']['hub_slug'] ?? '')) !== ''
                    ? rtrim((string) SITE_URL, '/') . \CMS\Services\ContentLocalizationService::getInstance()->buildLocalizedPath('/' . $hub['settings']['hub_slug'], $locale) : '',
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function saveHub(int $id, string $locale, array $post): array
    {
        $hub = $this->hub($id);
        if ($hub === null || !self::canEditTexts(HubTranslationService::TYPE)) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }

        $texts = is_array($post['texts'] ?? null) ? $post['texts'] : [];
        $result = EditVersionGuard::guardedSave(
            'hub-translation:' . $id . ':' . $locale,
            $post,
            static fn (): string => EditVersionGuard::fingerprint(HubTranslationService::getInstance()->map($id, $locale)),
            fn (): array => HubTranslationService::getInstance()->save($hub, $locale, $texts, $this->userId)
        );
        if ($result['success']) {
            return $result + ['__redirect' => self::hubUrl($id, $locale)];
        }
        $context = $this->hubContext($id, $locale, $texts, EditVersionGuard::rejectedForm($post, $result));

        return $context !== null ? $result + ['render_inline' => true, 'runtime_context' => $context] : $result;
    }

    /** @return array<string, mixed>|null */
    private function hub(int $id): ?array
    {
        $db = Database::instance();
        $hub = $id > 0 ? (new SiteTableRepository($db, $db->getPrefix()))->getTableById($id) : null;

        return $hub !== null && ($hub['settings']['content_mode'] ?? '') === 'hub' ? $hub : null;
    }

    // ── Übersetzungsdienst ──────────────────────────────────────────────────

    /** Beiträge, Seiten und Einträge je Stapel; der Rest folgt mit dem nächsten Aufruf. */
    public const BATCH_ITEMS = 10;
    private const BATCH_SECONDS = 40;

    /** @return array<string, mixed> */
    public function serviceData(): array
    {
        return MachineTranslationService::getInstance()->status() + [
            'providers' => array_map(static fn ($provider): string => $provider->label(), MachineTranslationService::providers()),
            'can_manage' => self::canManageLocales(),
            'locales' => LocaleRegistry::additional(),
        ];
    }

    /** Name des einsatzbereiten Dienstes, sonst ''. */
    public static function serviceLabel(): string
    {
        $status = MachineTranslationService::getInstance()->status();

        return $status['ready'] ? $status['label'] : '';
    }

    /** @return array<string, mixed> */
    public function saveService(array $post): array
    {
        if (!self::canManageLocales()) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        $result = MachineTranslationService::getInstance()->saveSettings($post);
        if ($result['success']) {
            $status = MachineTranslationService::getInstance()->status();
            AuditLogger::instance()->log(AuditLogger::CAT_SETTING, 'translations.service', 'Übersetzungsdienst gespeichert.', 'settings', null, [
                'provider' => $status['provider'], 'allow_external' => $status['enabled'], 'limit' => $status['limit'],
            ]);
        }

        return $result;
    }

    /** Fehlende Fassung übersetzen und als Entwurf speichern. @return array<string, mixed> */
    public function translate(string $type, int $id, string $locale): array
    {
        $refused = self::refusal($type, $id, $locale);
        if ($refused !== '') {
            return ['success' => false, 'error' => $refused];
        }
        try {
            $result = $this->translateToDraft($type, $id, $locale);
        } catch (TranslationProviderException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        return $result['success']
            ? ['success' => true, 'message' => 'Entwurf übersetzt. Bitte prüfen, bevor er veröffentlicht wird.', '__redirect' => self::editUrl($type, $id, $locale)]
            : $result;
    }

    /** @return array{success: bool, error?: string, message?: string} */
    private function translateToDraft(string $type, int $id, string $locale): array
    {
        $entity = $this->editor->entity($type, $id);
        if ($entity === null) {
            return ['success' => false, 'error' => 'Diesen Inhalt gibt es nicht mehr.'];
        }
        if ($this->repository->find($type, $id, $locale) !== null) {
            return ['success' => false, 'error' => 'Diese Sprachfassung gibt es schon.'];
        }
        $translated = MachineTranslationService::getInstance()->translateContent($entity, $locale);
        if ($this->repository->find($type, $id, $locale) !== null) {
            // Während der Übersetzung von jemand anderem angelegt.
            return ['success' => false, 'error' => 'Diese Sprachfassung gibt es schon.'];
        }

        return ChangeSource::during(ChangeSource::AI, fn (): array => $this->editor->save($type, $id, $locale, $translated + ['slug' => '', 'status' => TranslationRepository::DRAFT], $this->userId, MachineTranslationService::METHOD));
    }

    /**
     * Die nächsten fehlenden Fassungen als Entwürfe anlegen.
     *
     * @param list<string> $types Arten, die das Konto bearbeiten darf
     * @param list<int> $entryTypes
     * @return array<string, mixed>
     */
    public function translateBatch(string $type, string $locale, array $types, array $entryTypes): array
    {
        if (!in_array($type, $types, true) || !TranslationRepository::storesLocale($type, $locale)) {
            return ['success' => false, 'error' => 'Bitte Inhalt und Sprache wählen.'];
        }
        set_time_limit(180);
        $started = microtime(true);
        $result = TranslationStatusService::getInstance()->matrix(['types' => [$type], 'type' => $type, 'entry_types' => $entryTypes, 'locale' => $locale, 'status' => 'missing']);
        $done = 0;
        $error = '';
        foreach ($result['items'] as $item) {
            if ($done >= self::BATCH_ITEMS || microtime(true) - $started > self::BATCH_SECONDS) {
                break;
            }
            if (!TranslationEditorService::canEdit($type, (int) $item['id'], locale: $locale)) {
                continue;
            }
            try {
                $saved = $this->translateToDraft($type, (int) $item['id'], $locale);
            } catch (TranslationProviderException $e) {
                $error = $e->getMessage();
                break;
            }
            if ($saved['success']) {
                $done++;
            } else {
                $error = sprintf('„%s“: %s', $item['title'], $saved['error'] ?? '');
            }
        }
        $left = max(0, (int) $result['total'] - $done);
        $message = $done > 0
            ? sprintf('%s angelegt. %s', $done === 1 ? 'Ein Entwurf' : $done . ' Entwürfe', $left > 0 ? sprintf('Es fehlen noch %d.', $left) : 'Es fehlt keiner mehr.')
            : ($error === '' ? 'Es fehlt keine Fassung.' : '');

        return $error !== '' ? ['success' => false, 'error' => trim($message . ' ' . $error)] : ['success' => true, 'message' => $message];
    }

    /** Vorschlag im Formular, ohne zu speichern. @return array<string, mixed> */
    public function suggest(string $type, int $id, string $locale, array $post): array
    {
        $refused = self::refusal($type, $id, $locale);
        $entity = $refused === '' ? $this->editor->entity($type, $id) : null;
        if ($entity === null) {
            return ['success' => false, 'error' => $refused ?: 'Dafür fehlt die Berechtigung.'];
        }
        [$shown] = (new DraftEditor())->formInput(new DraftKey($type, $id, $locale), $post, $this->userId);
        $form = self::input($type, $shown);
        try {
            $translated = MachineTranslationService::getInstance()->translateContent($entity, $locale);
            if (isset($translated['meta'])) {
                $translated['meta'] += $form['meta'];
            }
            $form = $translated + $form;
            $result = ['success' => true, 'message' => 'Titel, Kurztext und Inhalt sind neu übersetzt, aber noch nicht gespeichert.'];
        } catch (TranslationProviderException $e) {
            $result = ['success' => false, 'error' => $e->getMessage()];
        }

        return $result + ['render_inline' => true, 'runtime_context' => $this->editContext($type, $id, $locale, $form, EditVersionGuard::rejectedForm($post, []))];
    }

    /** Leere Felder der angezeigten Begriffe füllen, ohne zu speichern. @return array<string, mixed> */
    public function suggestTerms(string $type, string $locale, array $post): array
    {
        $form = is_array($post['terms'] ?? null) ? array_slice($post['terms'], 0, self::TERMS_PER_PAGE, true) : [];
        $context = $this->termsContext($type, $locale, is_string($post['q'] ?? null) ? $post['q'] : '', is_scalar($post['page'] ?? null) ? (int) $post['page'] : 1, $form, EditVersionGuard::rejectedForm($post, []));
        if ($context === null) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        $texts = [];
        foreach ($context['data']['items'] as $index => $item) {
            foreach (['name', 'description'] as $field) {
                if (trim($item['values'][$field]) === '' && trim((string) $item['source'][$field]) !== '') {
                    $texts[$index . ':' . $field] = [(string) $item['source'][$field], false];
                }
            }
        }

        return $this->fill($texts, $locale, $context, static function (string $key, string $text) use (&$context): void {
            [$index, $field] = explode(':', $key);
            $context['data']['items'][(int) $index]['values'][$field] = $text;
        });
    }

    /** Leere Felder einer Hub-Site füllen, ohne zu speichern. @return array<string, mixed> */
    public function suggestHub(int $id, string $locale, array $post): array
    {
        $context = $this->hubContext($id, $locale, null, EditVersionGuard::rejectedForm($post, []));
        if ($context === null) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        $texts = [];
        foreach ($context['data']['texts'] as $key => $text) {
            $value = is_array($post['texts'] ?? null) && is_string($post['texts'][$key] ?? null) ? trim($post['texts'][$key]) : '';
            $context['data']['values'][$key] = $value;
            if ($value === '') {
                $texts[$key] = [$text['text'], $text['rich'] && strip_tags($text['text']) !== $text['text']];
            }
        }

        return $this->fill($texts, $locale, $context, static function (string $key, string $text) use (&$context): void {
            $context['data']['values'][$key] = $text;
        });
    }

    /**
     * @param array<string, array{0: string, 1: bool}> $texts
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function fill(array $texts, string $locale, array &$context, callable $apply): array
    {
        $result = ['success' => true, 'message' => 'Es gibt keine leeren Felder zu übersetzen.'];
        if ($texts !== []) {
            try {
                foreach (MachineTranslationService::getInstance()->translate($texts, $locale) as $key => $text) {
                    $apply((string) $key, $text);
                }
                $result['message'] = 'Leere Felder sind übersetzt, aber noch nicht gespeichert.';
            } catch (TranslationProviderException $e) {
                $result = ['success' => false, 'error' => $e->getMessage()];
            }
        }

        return $result + ['render_inline' => true, 'runtime_context' => $context];
    }

    // ── Fachglossar ─────────────────────────────────────────────────────────

    public const GLOSSARY_PER_PAGE = 50;
    private const GLOSSARY_CSV_MAX_BYTES = 2 * 1024 * 1024;

    /** @param array<string, scalar> $query */
    public static function glossaryUrl(array $query = []): string
    {
        return self::ROUTE . '?' . http_build_query(['action' => 'glossary'] + $query);
    }

    /**
     * @param array<string, mixed> $posted abgesendetes Formular: Sein geladener Stand gilt weiter
     * @return array<string, mixed>
     */
    public function glossaryContext(string $id, string $search, int $page, ?array $form = null, array $posted = []): array
    {
        $all = TranslationGlossary::getInstance()->terms();
        $search = mb_substr(trim($search), 0, 100);
        $needle = mb_strtolower($search);
        $terms = $needle === '' ? $all : array_filter($all, static fn (array $term): bool => str_contains(mb_strtolower($term['source'] . "\n" . $term['note'] . "\n" . implode("\n", $term['targets'])), $needle));
        $pages = max(1, (int) ceil(count($terms) / self::GLOSSARY_PER_PAGE));
        $page = max(1, min($pages, $page));
        $id = isset($all[$id]) ? $id : '';

        return [
            'section' => 'glossary',
            'view_file' => dirname(__DIR__, 2) . '/views/content/translation-glossary.php',
            'page_title' => 'Fachglossar',
            'data' => [
                'id' => $id,
                'edit_version' => $id !== '' ? EditVersionGuard::fingerprint($all[$id]) : '',
                'edit_form' => $posted,
                'term' => $form ?? $all[$id] ?? ['source' => '', 'case' => false, 'keep' => false, 'note' => '', 'targets' => []],
                'terms' => array_slice($terms, ($page - 1) * self::GLOSSARY_PER_PAGE, self::GLOSSARY_PER_PAGE, true),
                'total' => count($all),
                'found' => count($terms),
                'page' => $page,
                'pages' => $pages,
                'search' => $search,
                'locales' => TranslationGlossary::locales(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function saveGlossaryTerm(array $post): array
    {
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? $post[$key] : '';
        $input = [
            'source' => $text('source'), 'case' => $text('case') === '1', 'keep' => $text('keep') === '1', 'note' => $text('note'),
            'targets' => array_filter(is_array($post['targets'] ?? null) ? $post['targets'] : [], 'is_string'),
        ];
        $id = $text('term');
        $result = EditVersionGuard::guardedSave('glossary:' . $id, $post, static function () use ($id): string {
            $term = TranslationGlossary::getInstance()->refresh()[$id] ?? null;

            return $term !== null ? EditVersionGuard::fingerprint($term) : '';
        }, fn (): array => TranslationGlossary::getInstance()->save($id, $input, $this->userId));

        return $result['success']
            ? $result + ['__redirect' => self::glossaryUrl()]
            : $result + ['render_inline' => true, 'runtime_context' => $this->glossaryContext($id, '', 1, $input, EditVersionGuard::rejectedForm($post, $result))];
    }

    /** @return array<string, mixed> */
    public function deleteGlossaryTerm(string $id): array
    {
        return TranslationGlossary::getInstance()->delete($id, $this->userId) + ['__redirect' => self::glossaryUrl()];
    }

    /** @return array<string, mixed> */
    public function importGlossary(mixed $file): array
    {
        try {
            $columns = [
                'source' => ['begriff', 'deutsch', 'de', 'source'], 'case' => ['schreibweise_beachten', 'case_sensitive'],
                'keep' => ['nicht_uebersetzen', 'nicht_übersetzen', 'do_not_translate'], 'note' => ['hinweis', 'note'],
            ];
            foreach (TranslationGlossary::locales() as $locale) {
                $columns[$locale] = [$locale, str_replace('-', '_', $locale), mb_strtolower(LocaleRegistry::label($locale))];
            }
            $rows = CsvExchange::parse(CsvExchange::readUploadedFile($file, self::GLOSSARY_CSV_MAX_BYTES), $columns, ['source'], TranslationGlossary::MAX_TERMS, 'begriff, nicht_uebersetzen, schreibweise_beachten, hinweis, en, …');
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'error' => $e->getMessage(), '__redirect' => self::glossaryUrl()];
        }

        return TranslationGlossary::getInstance()->import($rows, $this->userId) + ['__redirect' => self::glossaryUrl()];
    }

    public function streamGlossary(): never
    {
        $locales = TranslationGlossary::locales();
        $rows = array_map(static fn (array $term): array => [
            'begriff' => $term['source'], 'nicht_uebersetzen' => $term['keep'] ? 'ja' : '', 'schreibweise_beachten' => $term['case'] ? 'ja' : '', 'hinweis' => $term['note'],
        ] + $term['targets'], TranslationGlossary::getInstance()->terms());
        CsvExchange::stream('fachglossar', ['begriff', 'nicht_uebersetzen', 'schreibweise_beachten', 'hinweis', ...$locales], $rows);
    }

    /**
     * Begriffe des Glossars, die im deutschen Text vorkommen.
     *
     * @param array<string, mixed> $entity
     * @return list<array{source: string, target: string, case: bool, note: string}>
     */
    private function glossaryMatches(array $entity, string $locale): array
    {
        $rules = TranslationGlossary::getInstance()->rules($locale);
        if ($rules === []) {
            return [];
        }
        $plain = implode("\n", array_map(static fn (array $text): string => $text[1] ? html_entity_decode(strip_tags($text[0]), ENT_QUOTES | ENT_HTML5, 'UTF-8') : $text[0], ContentTexts::fromSource($entity)->texts));

        return TranslationGlossary::matching($rules, $plain);
    }

    // ── XLIFF ───────────────────────────────────────────────────────────────

    /**
     * Datei für Übersetzungsbüros ausgeben: ein Inhalt (`$id`) oder alle passenden.
     *
     * @param list<string> $types Arten, die das Konto bearbeiten darf
     * @param list<int> $entryTypes
     * @return string Fehlertext, wenn es nichts auszugeben gibt
     */
    public function streamXliff(string $type, int $id, string $locale, string $scope, string $search, array $types, array $entryTypes): string
    {
        if (!in_array($type, $types, true) || !XliffExchangeService::supports($type, $locale)) {
            return 'Bitte Inhalt und Sprache wählen.';
        }
        $contents = $id > 0 ? [[$type, $id]] : [];
        if ($id <= 0) {
            foreach ($scope === 'all' ? [''] : ['missing', 'outdated'] as $status) {
                $result = TranslationStatusService::getInstance()->matrix(
                    ['types' => [$type], 'type' => $type, 'entry_types' => $entryTypes, 'locale' => $locale, 'status' => $status, 'search' => $search],
                    1,
                    XliffExchangeService::MAX_CONTENTS
                );
                foreach ($result['items'] as $item) {
                    $contents[] = [$type, (int) $item['id']];
                }
            }
        }
        $export = (new XliffExchangeService())->export($contents, $locale);
        if ($export['count'] === 0) {
            return $export['locked'] > 0 ? \CMS\Services\Content\Access\RightsText::get('xliff.export_locked') : 'Dazu gibt es keine Texte.';
        }
        AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, 'translations.xliff.export', 'XLIFF-Datei ausgegeben.', 'content_translations', null, ['type' => $type, 'locale' => $locale, 'contents' => $export['count'], 'user_id' => $this->userId]);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/x-xliff+xml; charset=UTF-8');
        header('Content-Disposition: attachment; filename="365cms-' . str_replace('_', '-', $type) . ($id > 0 ? '-' . $id : '') . '-de-' . $locale . '-' . date('Ymd-His') . '.xlf"');
        header('Content-Length: ' . strlen($export['xml']));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        echo $export['xml']; // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- Download als XML-Anhang, Texte über DOM maskiert
        exit;
    }

    /** @return array<string, mixed> */
    public function importXliff(mixed $file, bool $live): array
    {
        $error = is_array($file) && is_int($file['error'] ?? null) ? $file['error'] : UPLOAD_ERR_NO_FILE;
        $path = is_array($file) && is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($error === UPLOAD_ERR_OK && is_uploaded_file($path) && filesize($path) > XliffExchangeService::MAX_BYTES)) {
            return ['success' => false, 'error' => sprintf('Die Datei ist zu groß (höchstens %d MB).', intdiv(XliffExchangeService::MAX_BYTES, 1024 * 1024))];
        }
        $extension = strtolower(pathinfo(is_array($file) && is_string($file['name'] ?? null) ? $file['name'] : '', PATHINFO_EXTENSION));
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($path) || !in_array($extension, ['xlf', 'xliff', 'xml'], true)) {
            return ['success' => false, 'error' => 'Bitte eine XLIFF-Datei (.xlf, .xliff oder .xml) auswählen.'];
        }
        require_once dirname(__DIR__) . '/posts/PostsModule.php';
        require_once dirname(__DIR__) . '/pages/PagesModule.php';
        set_time_limit(180);
        try {
            $result = (new XliffExchangeService())->import((string) file_get_contents($path), $live, [
                'post' => static fn (int $id, array $texts, int $userId): array => (new \PostsModule())->saveEnglishTexts($id, $texts, $userId),
                'page' => static fn (int $id, array $texts, int $userId): array => (new \PagesModule())->saveEnglishTexts($id, $texts, $userId),
            ], $this->userId);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
        $messages = $result['messages'];
        $details = count($messages) > 30 ? [...array_slice($messages, 0, 30), sprintf('… und %d weitere Hinweise.', count($messages) - 30)] : $messages;
        $message = match ($result['saved']) {
            0 => 'Keine Übersetzung übernommen.',
            1 => 'Eine Übersetzung übernommen.',
            default => $result['saved'] . ' Übersetzungen übernommen.',
        };
        if ($result['drafts'] > 0) {
            $message .= match (true) {
                $result['drafts'] < $result['saved'] => $result['drafts'] === 1 ? ' Eine davon steht in der Arbeitsfassung.' : ' ' . $result['drafts'] . ' davon stehen in der Arbeitsfassung.',
                default => $result['drafts'] === 1 ? ' Sie steht in der Arbeitsfassung.' : ' Sie stehen in den Arbeitsfassungen.',
            } . ' Besucher sehen weiter den bisherigen Text, bis Du sie veröffentlichst.';
        }

        return ['success' => $result['saved'] > 0, $result['saved'] > 0 ? 'message' : 'error' => $message, 'details' => $details]
            + ($result['saved'] > 0 && $messages !== [] ? ['type' => 'warning'] : []);
    }

    // ── Sprachen ────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function localeData(): array
    {
        $counts = [];
        $db = Database::instance();
        try {
            foreach ($db->get_results("SELECT locale, COUNT(*) AS n FROM {$db->getPrefix()}" . TranslationRepository::TABLE . " WHERE locale NOT IN ('de', 'en') AND entity_type IN ('" . implode("', '", array_keys(TranslationRepository::TYPES)) . "') GROUP BY locale") as $row) {
                $counts[(string) $row->locale] = (int) $row->n;
            }
        } catch (\Throwable) {
        }

        return [
            'can_manage' => self::canManageLocales(),
            'active' => LocaleRegistry::additional(),
            'counts' => $counts,
            'fallbacks' => array_combine(LocaleRegistry::FALLBACK_TYPES, array_map(LocaleRegistry::fallbackFor(...), LocaleRegistry::FALLBACK_TYPES)),
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function saveLocales(array $post): array
    {
        if (!self::canManageLocales()) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        $before = LocaleRegistry::additional();
        $locales = LocaleRegistry::clean(is_array($post['locales'] ?? null) ? $post['locales'] : []);
        foreach (array_diff($locales, $before) as $locale) {
            $conflict = $this->localeConflict($locale);
            if ($conflict !== null) {
                return ['success' => false, 'error' => sprintf('%s lässt sich nicht einschalten: %s', LocaleRegistry::label($locale), $conflict)];
            }
        }
        $fallbacks = [];
        foreach (LocaleRegistry::FALLBACK_TYPES as $type) {
            $value = is_array($post['fallback'] ?? null) ? ($post['fallback'][$type] ?? '') : '';
            $fallbacks[$type] = in_array($value, LocaleRegistry::FALLBACKS, true) ? $value : LocaleRegistry::FALLBACKS[0];
        }
        if (!update_option(LocaleRegistry::OPTION, (string) json_encode($locales)) || !update_option(LocaleRegistry::FALLBACK_OPTION, (string) json_encode($fallbacks))) {
            return ['success' => false, 'error' => 'Speichern fehlgeschlagen. Bitte erneut versuchen.'];
        }
        LocaleRegistry::flush();
        try {
            SEOService::getInstance()->invalidateSavedSitemaps();
        } catch (\Throwable) {
        }
        $added = array_values(array_diff($locales, $before));
        try {
            SearchIndexService::getInstance()->localesAdded($added);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('translations')->warning('Suchindex der neuen Sprachen konnte nicht angelegt werden.', ['exception' => $e->getMessage()]);
        }
        AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, 'translations.locales', 'Inhaltssprachen geändert: ' . implode(', ', ['de', 'en', ...$locales]) . '.', 'settings', null, ['before' => $before, 'after' => $locales]);

        $waiting = ContentDraftService::getInstance()->pendingInLocales(array_values(array_diff($before, $locales)));

        return ['success' => true, 'message' => 'Sprachen gespeichert.'] + ($waiting > 0 ? ['type' => 'warning', 'details' => [ContentDraftService::text($waiting === 1 ? 'locale_off_one' : 'locale_off_many', $waiting)]] : []);
    }

    /** Unter `/<kürzel>` darf nichts anderes liegen. */
    private function localeConflict(string $locale): ?string
    {
        $db = Database::instance();
        $prefix = $db->getPrefix();
        $title = $db->get_var("SELECT title FROM {$prefix}pages WHERE slug = ? OR slug_en = ? LIMIT 1", [$locale, $locale]);
        if ($title !== null && $title !== false) {
            return sprintf('Unter „/%s“ liegt schon die Seite „%s“.', $locale, (string) $title);
        }
        if ((int) $db->get_var("SELECT COUNT(*) FROM {$prefix}posts WHERE slug = ? OR slug_en = ?", [$locale, $locale]) > 0) {
            return sprintf('Den Slug „%s“ verwendet schon ein Beitrag.', $locale);
        }
        foreach (ContentTypeRepository::getInstance()->all() as $type) {
            if ($type->routePrefix === $locale) {
                return sprintf('Den Adressanfang „/%s“ nutzt der Inhaltstyp „%s“.', $locale, $type->label);
            }
        }
        if ((new SiteTableRepository($db, $prefix))->getHubTableBySlug($locale) !== null) {
            return sprintf('Unter „/%s“ liegt schon eine Hub-Site.', $locale);
        }

        return file_exists(ABSPATH . $locale) ? sprintf('Auf dem Server gibt es schon den Ordner „%s“.', $locale) : null;
    }
}
