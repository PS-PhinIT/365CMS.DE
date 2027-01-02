<?php
/**
 * Sprachfassungen anlegen, bearbeiten und veröffentlichen (4.4.0, V44-02, V44-11).
 *
 * Gilt für die weiteren Sprachen. Titel und Text der englischen Fassung stehen in den Inhaltsspalten und werden im Editor des
 * Inhalts gepflegt; hier lassen sich für Englisch nur die SEO-Angaben ändern. Downloads und Wissensdatenbank haben keine
 * englischen Spalten: Dort ist Englisch eine Sprachfassung wie jede andere (FeatureTranslation).
 *
 * Regeln: Veröffentlichen braucht das Freigaberecht des Typs, einen Titel und einen Inhalt, sofern die deutsche Fassung einen hat.
 * Ohne Freigaberecht bleibt die Änderung ein Entwurf; eine öffentliche Fassung lässt sich dann nicht ändern. Vor jeder Änderung
 * wird der alte Stand als Version abgelegt, nach einer neuen Adresse entsteht eine Weiterleitung.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\Auth;
use CMS\AuditLogger;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\PlainText;
use CMS\Services\Access\BlockRules;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\EnglishSeo;
use CMS\Services\Content\Drafts\TranslationDraftProvider;
use CMS\Services\Content\EditVersionGuard;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\ContentLocalizationService;
use CMS\Services\Content\Access\RightsText;
use CMS\Services\EditorJs\EditorJsBlockIdentity;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\EditorJs\EditorJsSanitizer;
use CMS\Services\EditorJsService;
use CMS\Services\PermalinkService;
use CMS\Services\RedirectService;
use CMS\Services\TranslationStatusService;
use CMS\Slug;

if (!defined('ABSPATH')) {
    exit;
}

final class TranslationEditorService
{
    /** Nach jeder Änderung einer Sprachfassung: Typ, ID, Sprache. */
    public const SAVE_HOOK = 'cms_after_translation_save';

    /** SEO-Felder je Sprache => Höchstlänge. */
    public const META_FIELDS = [
        'meta_title' => 255, 'meta_description' => 2000, 'canonical_url' => 500,
        'og_title' => 255, 'og_description' => 1000, 'og_image' => 500,
        'twitter_title' => 255, 'twitter_description' => 1000, 'twitter_image' => 500,
    ];

    private const SLUG_MAX = 190;
    public const EMPTY_CONTENT = 'Zum Veröffentlichen fehlt der übersetzte Inhalt.';
    public const NO_ENGLISH = 'Es gibt noch keine englische Fassung.';

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly TranslationRepository $repository;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
        $this->repository = TranslationRepository::getInstance();
    }

    // ── Rechte ──────────────────────────────────────────────────────────────

    /**
     * Darf das Konto Übersetzungen dieses Inhalts bearbeiten?
     *
     * Mit Nummer zählen auch die Bereichsregeln des angemeldeten Kontos (4.6.1): „bearbeiten“ in dieser Sprache. Wer `$can` angibt, prüft sie
     * selbst für das handelnde Konto.
     *
     * @param (\Closure(string): bool)|null $can Rechte des handelnden Kontos (4.5.0); ohne Angabe die des angemeldeten
     * @param string|null $locale Sprache der Fassung; null: irgendeine
     * @param RightsSubject|null $subject Inhalt, wenn er schon gelesen ist
     */
    public static function canEdit(string $type, int $id = 0, ?\Closure $can = null, ?string $locale = null, ?RightsSubject $subject = null): bool
    {
        if (!self::hasCapability($type, $id, $can)) {
            return false;
        }
        if ($can !== null || $id <= 0 || !RuleFlags::hasAreaRules() || isset(FeatureTranslation::CAPABILITIES[$type])) {
            return true;
        }
        $subject ??= RightsSubject::load($type, $id);

        return $subject === null ? !ContentRights::restrictsAny(RightsActor::current()) : ContentRights::withinRules(RightsActor::current(), ContentRights::EDIT, $subject, $locale)->allowed;
    }

    /** Recht an Übersetzungen dieses Typs, ohne Bereichsregeln. @param (\Closure(string): bool)|null $can */
    private static function hasCapability(string $type, int $id, ?\Closure $can): bool
    {
        $can ??= static fn (string $right): bool => Auth::instance()->hasCapability($right);
        if (!$can('manage_translations')) {
            return false;
        }
        if ($type === 'content_entry') {
            $entryType = $id > 0 ? ContentEntryRepository::getInstance()->typeOf($id) : null;

            return $entryType !== null && $can($entryType->manageCapability());
        }

        return match ($type) {
            'post' => $can('edit_all_posts'),
            'page' => $can('manage_pages'),
            FeatureTranslation::DOWNLOAD, FeatureTranslation::KB_ENTRY => $can(FeatureTranslation::CAPABILITIES[$type]),
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $entity
     * @param (\Closure(string): bool)|null $can wie bei `canEdit()`
     * @param string|null $locale Sprache der Fassung (4.6.1); null: irgendeine
     */
    public function canPublish(string $type, array $entity, int $userId, ?\Closure $can = null, ?string $locale = null): bool
    {
        if (isset(FeatureTranslation::CAPABILITIES[$type])) {
            // Diese Bereiche kennen keinen Freigabeablauf: Wer sie verwaltet, veröffentlicht auch.
            return $userId > 0 && ($can !== null ? $can(FeatureTranslation::CAPABILITIES[$type]) : Auth::instance()->hasCapability(FeatureTranslation::CAPABILITIES[$type]));
        }

        return ContentWorkflow::instance()->canPublish(self::workflowType($type, (int) $entity['id']), $userId, (int) ($entity['author_id'] ?? 0), $can)
            && (!RuleFlags::hasAreaRules() || FieldGuard::allows($userId, ContentRights::PUBLISH, self::subject($type, $entity), $locale));
    }

    /** @param array<string, mixed> $entity */
    private static function subject(string $type, array $entity): RightsSubject
    {
        return RightsSubject::ofRow(self::workflowType($type, (int) $entity['id']), $entity);
    }

    /** Bereichsregeln des Kontos an dieser Sprachfassung (4.6.1); null ohne Regeln. @param array<string, mixed>|null $entity */
    public function guard(string $type, ?array $entity, string $locale, int $userId): ?FieldGuard
    {
        return $entity !== null && RuleFlags::hasAreaRules() && !isset(FeatureTranslation::CAPABILITIES[$type]) ? FieldGuard::of($userId, self::subject($type, $entity), $locale) : null;
    }

    /** Typ in ContentWorkflow; leer bei Bereichen ohne Freigabe und ohne Inhalt (4.5.1). */
    public static function workflowType(string $type, int $id): string
    {
        return match (true) {
            isset(FeatureTranslation::CAPABILITIES[$type]) => '',
            $type === 'content_entry' => ContentEntryRepository::getInstance()->typeOf($id)?->key ?? '',
            default => $type,
        };
    }

    // ── Lesen ───────────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null Inhalt (deutsche Fassung) außerhalb des Papierkorbs */
    public function entity(string $type, int $id): ?array
    {
        $source = TranslationRepository::TYPES[$type] ?? null;
        if ($source === null || $id <= 0) {
            return null;
        }
        $row = $this->db->execute("SELECT * FROM {$this->db->getPrefix()}{$source['table']} WHERE id = ? AND trashed_at IS NULL", [$id])->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? FeatureTranslation::source($type, $row) : null;
    }

    /**
     * Fingerabdruck der gespeicherten Fassung für die Konfliktprüfung (4.4.6). Auch eine noch fehlende hat einen: Legen zwei Konten
     * dieselbe Sprache an, ersetzt sonst das zweite die erste. Englisch zählt nur mit den SEO-Angaben, mehr hat das Formular nicht.
     *
     * @param array<string, mixed>|null $row
     */
    public static function version(string $type, string $locale, ?array $row): string
    {
        $values = $row === null ? [] : self::snapshot($row);
        unset($values['source_version']);

        return EditVersionGuard::fingerprint($locale === 'en' && !TranslationRepository::isTableOnly($type) ? ['meta' => $values['meta'] ?? []] : $values);
    }

    /** Öffentlicher Pfad des Inhalts in einer Sprache. `$slug` '' = wie im Deutschen. */
    public function path(string $type, array $entity, string $locale, string $slug): string
    {
        $row = array_merge($entity, ['slug_' . $locale => $slug]);
        if ($type === 'post') {
            return PermalinkService::getInstance()->buildPostPath($row, $locale);
        }
        if ($type === 'content_entry') {
            return ContentEntryRepository::getInstance()->typeOf((int) $entity['id'])?->entryPath($row, $locale) ?? '';
        }
        if (TranslationRepository::isTableOnly($type)) {
            return FeatureTranslation::path($type, $slug !== '' ? $slug : (string) $entity['slug'], $locale);
        }

        return ContentLocalizationService::getInstance()->buildLocalizedPath('/' . ltrim($slug !== '' ? $slug : (string) $entity['slug'], '/'), $locale);
    }

    // ── Schreiben ───────────────────────────────────────────────────────────

    /**
     * Formular speichern: `clean()`, `prepare()`, `apply()` und `announce()` nacheinander.
     *
     * @param array<string, mixed> $input title, slug, excerpt, content, status, meta (Feld => Wert)
     * @param string|null $sourceVersion Stand der deutschen Fassung, zu dem der Text passt; null = der heutige
     * @return array{success: bool, error?: string, message?: string, status?: string}
     */
    public function save(string $type, int $id, string $locale, array $input, int $userId, string $method = 'edit', ?string $sourceVersion = null): array
    {
        // Die englischen SEO-Angaben gehören zum Inhalt selbst.
        $contents = TranslationRepository::storesLocale($type, $locale) ? [['type' => $type, 'id' => $id, 'locale' => $locale]] : [['type' => $type, 'id' => $id]];

        return ApprovalRunService::exclusive($contents, fn (): array => $this->write($type, $id, $locale, $input, $userId, $method, $sourceVersion));
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function write(string $type, int $id, string $locale, array $input, int $userId, string $method, ?string $sourceVersion): array
    {
        $guard = RuleFlags::hasAreaRules() ? $this->guard($type, $this->entity($type, $id), $locale, $userId) : null;
        if ($guard !== null) {
            $input = $this->protect($guard, $type, $id, $locale, $input, $userId);
            if (isset($input['error'])) {
                return self::error($input['error']);
            }
        }
        $held = $this->hold($type, $id, $locale, $input, $userId, $sourceVersion);
        if ($held !== null) {
            return $held;
        }
        $change = $this->clean($type, $id, $locale, $input, $userId, $method, $sourceVersion);
        if ($change['error'] !== null) {
            return self::error($change['error']);
        }
        if (!$change['meta_only'] && $change['values']['status'] === TranslationRepository::PUBLISHED && ($change['existing']['status'] ?? '') !== TranslationRepository::PUBLISHED && ReleaseService::isUsed()) {
            // Release-Paket (4.5.1): Solange die Fassung dort steht, erscheint sie mit dem Paket.
            $inRelease = ReleaseService::getInstance()->refusal(self::workflowType($type, $id), $id, $locale);
            if ($inRelease !== null) {
                return self::error($inRelease);
            }
        }
        // Blockregeln (4.6.1, D46-50)
        $stored = $change['meta_only'] || $change['existing'] === null ? '' : (string) (self::snapshot($change['existing'])['content'] ?? '');
        $refused = BlockRules::inUse($stored)
            ? BlockRules::refusal(self::subject($type, $change['entity']), $change['existing']['status'] === TranslationRepository::PUBLISHED, ['content' => $stored], ['content' => (string) $change['values']['content']], $userId, $locale)
            : null;
        if ($refused !== null) {
            return $refused;
        }
        $change = $this->prepare($change);
        try {
            $change = $this->apply($change);
        } catch (\DomainException $e) {
            return self::error($e->getMessage());
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('translations')->error('Übersetzung konnte nicht gespeichert werden.', ['type' => $type, 'id' => $id, 'locale' => $locale, 'exception' => $e->getMessage()]);

            return self::error('Speichern fehlgeschlagen. Bitte erneut versuchen.');
        }
        $this->announce($change);

        return $change['meta_only']
            ? ['success' => true, 'message' => 'SEO-Angaben gespeichert.']
            : ['success' => true, 'status' => $change['values']['status'], 'message' => trim('Übersetzung gespeichert.' . $change['notice'] . ' ' . $guard?->notice())];
    }

    /** Feldgruppen einer Sprachfassung (4.6.1) */
    public const RIGHT_GROUPS = ['title' => 'title', 'slug' => 'slug', 'excerpt' => 'excerpt', 'content' => 'text', 'meta' => 'seo'];

    /**
     * Eingaben, in denen gesperrte Felder ihren gespeicherten Wert tragen (4.6.1).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed> mit `error`, wenn das Konto diese Fassung gar nicht speichern darf
     */
    private function protect(FieldGuard $guard, string $type, int $id, string $locale, array $input, int $userId): array
    {
        $entity = $this->entity($type, $id);
        if ($entity === null || !FieldGuard::allows($userId, ContentRights::EDIT, self::subject($type, $entity), $locale)) {
            return ['error' => 'Diesen Inhalt gibt es nicht mehr.'];
        }
        $groups = $locale === 'en' && !TranslationRepository::isTableOnly($type) ? ['meta' => 'seo'] : self::RIGHT_GROUPS;
        $writable = array_filter($groups, static fn (string $group): bool => $guard->writesGroup($group));
        if ($writable === []) {
            return ['error' => RightsText::get('locked.kept', ['fields' => implode(', ', array_map(RightsText::fieldGroup(...), $groups))])];
        }
        $row = $this->repository->find($type, $id, $locale);
        if ($row === null && isset($groups['title']) && !isset($writable['title'])) {
            return ['error' => RightsText::get('locked.title')];
        }
        $stored = $row !== null ? self::snapshot($row) : ['meta' => []] + array_fill_keys(array_keys($groups), '');

        return $guard->keepLocked($input, $stored, $groups);
    }

    /**
     * Freigabepflicht (4.5.0): Darf das Konto die veröffentlichte Fassung nicht selbst ändern, kommt die Eingabe in die Arbeitsfassung, bei
     * den englischen SEO-Angaben in die des Inhalts. null: Es gelten die Regeln von `clean()`.
     *
     * @param array<string, mixed> $input wie bei `save()`
     * @return array<string, mixed>|null
     */
    private function hold(string $type, int $id, string $locale, array $input, int $userId, ?string $sourceVersion): ?array
    {
        $columns = $locale === 'en' && !TranslationRepository::isTableOnly($type);
        if ($id <= 0 || !isset(TranslationRepository::TYPES[$type]) || (!$columns && !TranslationRepository::storesLocale($type, $locale))) {
            return null;
        }
        $key = new DraftKey($type, $id, $columns ? '' : $locale);
        $drafts = ContentDraftService::getInstance();
        if (!$drafts->isHeld($key, $userId, locale: $columns ? 'en' : '')) {
            return null;
        }
        if (!$columns) {
            $source = $sourceVersion === null ? [] : [TranslationDraftProvider::SOURCE => $sourceVersion ?: TranslationDraftProvider::SOURCE_UNKNOWN];

            return $drafts->hold($key, $source + TranslationDraftProvider::fromSnapshot($type, $input), $userId, '', $input);
        }
        $change = $this->clean($type, $id, $locale, $input, $userId, fieldsOnly: true);

        return $change['error'] !== null ? self::error($change['error']) : $drafts->hold($key, [EnglishSeo::FIELD => EnglishSeo::encode($change['values']['meta'])], $userId, 'en');
    }

    /**
     * Felder der Arbeitsfassung und ihre Gruppe (4.5.0). Eine Sprachfassung hat nur eine Gruppe, `shared`; bei der englischen Fassung
     * mit eigenen Inhaltsspalten gehören die SEO-Angaben zu `en`. Der Status fehlt, er gilt immer sofort.
     *
     * @return array<string, string>
     */
    public static function fields(string $type, string $locale): array
    {
        return $locale === 'en' && !TranslationRepository::isTableOnly($type)
            ? ['meta' => 'en']
            : array_fill_keys(['title', 'slug', 'excerpt', 'content', 'meta'], 'shared');
    }

    /**
     * Phase 1: Eingaben prüfen und bereinigen, ohne etwas zu schreiben. Das Recht am Inhalt prüft der Aufrufer (`canEdit()`).
     *
     * Die Rückgabe durchläuft `prepare()`, `apply()` und `announce()`. `values` enthält die bereinigten Felder.
     *
     * @param array<string, mixed> $input wie bei `save()`
     * @param bool $fieldsOnly nur Felder der Arbeitsfassung: Der Status bleibt, Freigaberecht und fehlenden Inhalt prüft erst die Veröffentlichung
     * @param string|null $draftContent bisheriger Text der Arbeitsfassung, wenn die Eingaben zu einer gehören: Blöcke, deren Plugin gerade fehlt, bleiben
     * @return array{error:?string, type:string, id:int, locale:string, entity:array<string, mixed>, existing:?array<string, mixed>,
     *     values:array<string, mixed>, meta_only:bool, notice:string, old_path:string, path:string, user_id:int}
     */
    public function clean(string $type, int $id, string $locale, array $input, int $userId, string $method = 'edit', ?string $sourceVersion = null, bool $fieldsOnly = false, ?string $draftContent = null): array
    {
        $entity = $this->entity($type, $id);
        if ($entity === null) {
            return self::rejected('Diesen Inhalt gibt es nicht mehr.');
        }
        $text = static fn (string $key): string => is_string($input[$key] ?? null) ? $input[$key] : '';
        $meta = $this->cleanMeta($type, is_array($input['meta'] ?? null) ? $input['meta'] : []);
        if (isset($meta['error'])) {
            return self::rejected($meta['error']);
        }
        if ($locale === 'en' && !TranslationRepository::isTableOnly($type)) {
            return $this->cleanEnglishMeta($type, $id, $entity, $meta['values'], $userId, $fieldsOnly);
        }
        if (!TranslationRepository::storesLocale($type, $locale)) {
            return self::rejected('Diese Sprache ist nicht eingeschaltet.');
        }

        $existing = $this->repository->find($type, $id, $locale);
        $canPublish = $fieldsOnly || $this->canPublish($type, $entity, $userId, locale: $locale);
        if (!$canPublish && ($existing['status'] ?? '') === TranslationRepository::PUBLISHED) {
            return self::rejected('Diese Fassung ist veröffentlicht. Zum Ändern fehlt dir das Freigaberecht.');
        }

        $title = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', PlainText::stripTags($text('title')))), 0, 255);
        if ($title === '') {
            return self::rejected('Bitte einen Titel angeben.');
        }
        $content = $this->cleanContent($type, $text('content'), (string) ($existing['content_json'] ?? ''), $draftContent);
        $status = ($fieldsOnly ? (string) ($existing['status'] ?? '') : $text('status')) === TranslationRepository::PUBLISHED ? TranslationRepository::PUBLISHED : TranslationRepository::DRAFT;
        $notice = '';
        if ($status === TranslationRepository::PUBLISHED && !$canPublish) {
            $status = TranslationRepository::DRAFT;
            $notice = ApprovalStages::types() !== [] && PublishGate::instance()->hasStages(self::workflowType($type, $id)) ? ' ' . ApprovalStages::text('translation_kept')
                : ' Veröffentlichen braucht das Freigaberecht, die Fassung bleibt ein Entwurf.';
        }
        if (!$fieldsOnly && $status === TranslationRepository::PUBLISHED && $content === '' && TranslationStatusService::hasBody((string) ($entity['content'] ?? ''))) {
            return self::rejected(self::EMPTY_CONTENT);
        }

        $scope = TranslationRepository::TYPES[$type]['scope'];
        $scopeId = $scope !== '' ? (int) $entity[$scope] : 0;
        $slugInput = trim($text('slug'));
        // Schriften, die sich nicht umschreiben lassen, ergeben keinen Slug: Es gilt die deutsche Adresse.
        $slug = self::slug($slugInput !== '' ? $slugInput : $title);
        if ($slugInput !== '' && $slug === '') {
            return self::rejected('Der Slug darf nur Buchstaben von a bis z, Ziffern und Bindestriche enthalten.');
        }
        if ($slugInput !== '' && !FeatureTranslation::slugAllowed($type, $slug)) {
            return self::rejected(sprintf('Den Slug „%s“ braucht das CMS selbst. Bitte einen anderen wählen.', $slug));
        }
        if ($slugInput === '') {
            $slug = $this->freeSlug($type, $slug, $id, $locale, $scopeId);
        } elseif ($this->slugInUse($type, $slug, $id, $locale, $scopeId)) {
            return self::rejected(sprintf('Den Slug „%s“ verwendet auf %s schon ein anderer Inhalt.', $slug, LocaleRegistry::label($locale)) . $this->repository->trashNote($type, $slug, $id, $scopeId));
        }
        $path = $this->path($type, $entity, $locale, $slug);
        $oldPath = $existing !== null ? $this->path($type, $entity, $locale, (string) ($existing['slug'] ?? '')) : '';
        if ($path !== $oldPath && RedirectService::getInstance()->hasManualRule($path)) {
            return self::rejected(sprintf('Für „%s“ ist eine Weiterleitung eingerichtet. Bitte einen anderen Slug wählen.', $path));
        }

        $values = [
            'scope_id' => $scopeId,
            'slug' => $slug,
            'title' => $title,
            'content' => $content,
            'excerpt' => mb_substr(trim(str_replace(["\r\n", "\r"], "\n", PlainText::stripTags($text('excerpt')))), 0, 5000),
            'status' => $status,
            'meta' => $meta['values'],
            'source_locale' => LocaleRegistry::SOURCE,
            // Wer die Übersetzung speichert, hat sie mit dem heutigen Stand der deutschen Fassung vor Augen.
            'source_version' => $sourceVersion ?? TranslationStatusService::sourceHash($entity),
            'method' => $method,
            'updated_by' => $userId,
        ];

        return [
            'error' => null, 'type' => $type, 'id' => $id, 'locale' => $locale, 'entity' => $entity, 'existing' => $existing, 'values' => $values,
            'meta_only' => false, 'notice' => $notice, 'old_path' => $oldPath, 'path' => $path, 'user_id' => $userId,
        ];
    }

    /**
     * Phase 2, vor einer Transaktion: Dienste mit eigenem Tabellenaufbau erzeugen.
     *
     * @param array<string, mixed> $change aus `clean()`
     * @return array<string, mixed>
     */
    public function prepare(array $change): array
    {
        RedirectService::getInstance();

        return $change;
    }

    /**
     * Phase 3: Fassung und Version schreiben. Nur Datenbank, läuft auch in einer äußeren Transaktion.
     *
     * @param array<string, mixed> $change aus `prepare()`
     * @return array<string, mixed>
     * @throws \DomainException wenn es die englische Fassung inzwischen nicht mehr gibt (Meldung für die Oberfläche)
     * @throws \Throwable bei einem Fehler der Datenbank
     */
    public function apply(array $change): array
    {
        ['type' => $type, 'id' => $id, 'locale' => $locale, 'existing' => $existing, 'values' => $values] = $change;
        if ($change['meta_only']) {
            TranslationMirror::getInstance()->sync($type, $id);
            if ($this->repository->find($type, $id, $locale) === null) {
                throw new \DomainException(self::NO_ENGLISH);
            }
            $this->repository->saveMeta($type, $id, $locale, $values['meta']);

            return $change;
        }
        if ($existing !== null) {
            if (self::unchanged($existing, $values)) {
                // Derselbe Text, höchstens mit neuen Block-Kennungen: keine Version, das Änderungsdatum bleibt. Der Stand der
                // deutschen Fassung wird trotzdem übernommen, sonst bliebe die Übersetzung „veraltet“.
                $values['updated_at'] = (string) $existing['updated_at'];
            } else {
                $this->repository->addRevision($type, $id, $locale, self::snapshot($existing), $change['user_id']);
            }
        }
        $this->repository->save($type, $id, $locale, $values);

        return $change;
    }

    /**
     * Phase 4, nach dem Commit: Weiterleitungen, `cms_after_translation_save` (Suchindex, Cache) und Audit.
     *
     * @param array<string, mixed> $change aus `apply()`
     */
    public function announce(array $change): void
    {
        ['type' => $type, 'id' => $id, 'locale' => $locale, 'existing' => $existing, 'user_id' => $userId] = $change;
        if (ApprovalStages::types() !== []) {
            // Die englischen SEO-Angaben gehören zum Inhalt selbst, jede andere Fassung hat ihre eigene Freigabe.
            ApprovalRunService::getInstance()->afterEdit(self::workflowType($type, $id), $id, $userId, $change['meta_only'] ? '' : $locale);
        }
        if ($change['meta_only']) {
            $this->finish($type, $id, $locale, 'translations.saved', 'SEO-Angaben gespeichert', $userId);

            return;
        }
        $this->syncRedirects($change['entity'], $existing, $change['values']['status'], $change['old_path'], $change['path']);
        $this->finish($type, $id, $locale, $existing === null ? 'translations.created' : 'translations.saved', $existing === null ? 'Übersetzung angelegt' : 'Übersetzung gespeichert', $userId);
    }

    /**
     * Entwurf aus der deutschen Fassung anlegen. Vorhandene Fassungen bleiben unverändert.
     *
     * @return array{success: bool, error?: string, message?: string}
     */
    public function createFromSource(string $type, int $id, string $locale, int $userId): array
    {
        $entity = $this->entity($type, $id);
        if ($entity === null) {
            return self::error('Diesen Inhalt gibt es nicht mehr.');
        }
        if ($this->repository->find($type, $id, $locale) !== null) {
            return self::error('Diese Sprachfassung gibt es schon.');
        }

        return $this->save($type, $id, $locale, [
            'title' => (string) $entity['title'],
            'slug' => '',
            'excerpt' => (string) ($entity['excerpt'] ?? ''),
            'content' => self::withoutBlockIds((string) ($entity['content'] ?? '')),
            'status' => TranslationRepository::DRAFT,
            'meta' => is_array($entity['source_meta'] ?? null) ? $entity['source_meta'] : [],
        ], $userId, 'copy');
    }

    /** @return array{success: bool, error?: string, message?: string} */
    public function restoreRevision(string $type, int $id, string $locale, int $revisionId, int $userId): array
    {
        $snapshot = $this->repository->revision($revisionId, $type, $id, $locale);
        $existing = $this->repository->find($type, $id, $locale);
        if ($snapshot === null || $existing === null) {
            return self::error('Diese Version gibt es nicht mehr.');
        }
        // Der Status bleibt: Eine alte Version darf nichts veröffentlichen. Sie passt zum deutschen Text von damals (4.4.6); ältere
        // Versionen nennen ihn nicht und gelten als veraltet.
        $result = $this->save($type, $id, $locale, ['status' => $existing['status']] + $snapshot, $userId, 'restore', (string) ($snapshot['source_version'] ?? ''));
        if ($result['success'] && empty($result['held'])) {
            $result['message'] = 'Version wiederhergestellt.';
        }
        $notice = $result['success'] ? BlockRules::restoreNotice(self::snapshot($existing), ['content' => $snapshot['content'] ?? '']) : '';
        if ($notice !== '') {
            $result['message'] = trim(($result['message'] ?? '') . ' ' . $notice);
        }

        return $result;
    }

    /** @return array{success: bool, error?: string, message?: string} */
    public function delete(string $type, int $id, string $locale, int $userId): array
    {
        $entity = $this->entity($type, $id);
        $existing = TranslationRepository::storesLocale($type, $locale) ? $this->repository->find($type, $id, $locale) : null;
        if ($entity === null || $existing === null) {
            return self::error('Diese Sprachfassung gibt es nicht.');
        }
        // Löschen prüft keinen Text, deshalb genügt auch mit Freigabestufen das Freigaberecht.
        $guard = $this->guard($type, $entity, $locale, $userId);
        if ($guard !== null && !$guard->writesGroup(null)) {
            return self::error(RightsText::get('locked.delete'));
        }
        if ($existing['status'] === TranslationRepository::PUBLISHED && !PublishGate::instance()->exempt(fn (): bool => $this->canPublish($type, $entity, $userId, locale: $locale))) {
            return self::error('Diese Fassung ist veröffentlicht. Zum Löschen fehlt dir das Freigaberecht.');
        }
        $this->repository->addRevision($type, $id, $locale, self::snapshot($existing), $userId);
        if (ApprovalStages::types() !== []) {
            ApprovalRunService::getInstance()->close(self::workflowType($type, $id), $id, $locale, ApprovalRunService::WITHDRAWN);
        }
        $this->repository->delete($type, $id, $locale);
        $this->finish($type, $id, $locale, 'translations.deleted', 'Übersetzung gelöscht', $userId);

        return ['success' => true, 'message' => 'Übersetzung gelöscht.'];
    }

    // ── Freigabestufen (4.5.1) ──────────────────────────────────────────────

    /**
     * Grund, aus dem sich eine unveröffentlichte Fassung so nicht veröffentlichen ließe.
     *
     * @internal für ApprovalRunService
     * @return array{success: false, error: string}|null
     */
    public function publishBlocked(string $type, int $id, string $locale, int $userId): ?array
    {
        $change = $this->publishChange($type, $id, $locale, $userId);

        return $change['error'] !== null ? ['success' => false, 'error' => $change['error']] : null;
    }

    /**
     * Freigegebene Fassung veröffentlichen.
     *
     * @internal ApprovalRunService hat unter der Speichersperre geprüft, dass alle Stufen für genau diesen Stand frei sind.
     * @return array{success: bool, error?: string, message?: string}
     */
    public function publishApproved(string $type, int $id, string $locale, int $userId): array
    {
        $change = $this->publishChange($type, $id, $locale, $userId);
        if ($change['error'] !== null) {
            return self::error($change['error']);
        }
        try {
            $change = $this->apply($this->prepare($change));
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('translations')->error('Freigegebene Übersetzung konnte nicht veröffentlicht werden.', ['type' => $type, 'id' => $id, 'locale' => $locale, 'exception' => $e->getMessage()]);

            return self::error('Speichern fehlgeschlagen. Bitte erneut versuchen.');
        }
        $this->announce($change);

        return ['success' => true, 'message' => ApprovalStages::text('translation_published')];
    }

    /**
     * Gespeicherte Fassung in der Transaktion eines Release-Pakets veröffentlichen oder zurückziehen (4.5.1).
     *
     * @internal für ReleasableTranslation, das Rechte und Freigabe geprüft hat
     * @param string $moment gemeinsamer Zeitpunkt des Pakets
     * @throws \DomainException wenn sich die Fassung so nicht veröffentlichen lässt
     */
    public function writeRelease(string $type, int $id, string $locale, bool $publish, string $moment, int $userId): void
    {
        $existing = $this->repository->find($type, $id, $locale);
        if ($publish) {
            $change = $this->publishChange($type, $id, $locale, $userId);
            if ($change['error'] !== null) {
                throw new \DomainException($change['error']);
            }
            $this->apply($change);
        } elseif ($existing !== null) {
            $this->repository->addRevision($type, $id, $locale, self::snapshot($existing), $userId);
        }
        $this->repository->setStatus($type, $id, $locale, $publish ? TranslationRepository::PUBLISHED : TranslationRepository::DRAFT, $moment);
    }

    /**
     * Folgeaktionen zu `writeRelease()`; darf ein zweites Mal laufen.
     *
     * @internal für ReleasableTranslation, nach dem Commit
     */
    public function announceRelease(string $type, int $id, string $locale, int $userId): void
    {
        $entity = $this->entity($type, $id);
        $row = $entity !== null ? $this->repository->find($type, $id, $locale) : null;
        if ($row === null) {
            return;
        }
        $published = $row['status'] === TranslationRepository::PUBLISHED;
        $this->syncRedirects($entity, null, (string) $row['status'], '', $this->path($type, $entity, $locale, (string) ($row['slug'] ?? '')));
        $this->finish($type, $id, $locale, 'translations.saved', $published ? 'Übersetzung mit einem Release-Paket veröffentlicht' : 'Übersetzung mit einem Release-Paket zurückgezogen', $userId);
    }

    /** @return array<string, mixed> wie `clean()`, mit dem gespeicherten Text und dem Status „veröffentlicht“ */
    private function publishChange(string $type, int $id, string $locale, int $userId): array
    {
        $existing = $this->repository->find($type, $id, $locale);
        if ($existing === null) {
            return self::rejected('Diese Sprachfassung gibt es nicht.');
        }
        // Der Stand der deutschen Fassung bleibt: Eine Freigabe sagt nicht, dass der Text noch zu ihr passt.
        $change = $this->clean($type, $id, $locale, self::snapshot($existing), $userId, sourceVersion: (string) ($existing['source_version'] ?? ''), fieldsOnly: true);
        if ($change['error'] === null && $change['values']['content'] === '' && TranslationStatusService::hasBody((string) ($change['entity']['content'] ?? ''))) {
            return self::rejected(self::EMPTY_CONTENT);
        }
        if ($change['error'] === null) {
            $change['values']['status'] = TranslationRepository::PUBLISHED;
            $change['values']['method'] = (string) ($existing['method'] ?? 'edit');
        }

        return $change;
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /**
     * Englisch mit eigenen Inhaltsspalten: nur die SEO-Angaben. Die Zeile dafür gleicht `apply()` an die Spalten an; hier zählt, was
     * danach dort stünde.
     *
     * @param array<string, mixed> $entity
     * @param array<string, string> $meta
     * @return array<string, mixed>
     */
    private function cleanEnglishMeta(string $type, int $id, array $entity, array $meta, int $userId, bool $fieldsOnly): array
    {
        if (trim((string) ($entity['title_en'] ?? '')) === '' && trim((string) ($entity['content_en'] ?? '')) === '') {
            return self::rejected(self::NO_ENGLISH);
        }
        // Wie bei den übrigen Sprachen: noindex und Canonical einer öffentlichen Fassung ändert nur, wer veröffentlichen darf (4.4.6).
        // Englische Spalten gelten immer als veröffentlicht.
        // Mit Freigabestufen kommen Änderungen an öffentlichen Inhalten schon in die Arbeitsfassung (`hold()`); hier geht es um Entwürfe.
        if (!$fieldsOnly && !(ApprovalStages::types() !== [] && PublishGate::instance()->hasStages(self::workflowType($type, $id))) && !$this->canPublish($type, $entity, $userId, locale: 'en')) {
            return self::rejected('Diese Fassung ist veröffentlicht. Zum Ändern fehlt dir das Freigaberecht.');
        }

        return [
            'error' => null, 'type' => $type, 'id' => $id, 'locale' => 'en', 'entity' => $entity, 'existing' => $this->repository->find($type, $id, 'en'),
            'values' => ['meta' => $meta], 'meta_only' => true, 'notice' => '', 'old_path' => '', 'path' => '', 'user_id' => $userId,
        ];
    }

    /**
     * Unterscheiden sich die neuen Angaben höchstens in Block-Kennungen vom gespeicherten Stand (4.5.0)?
     *
     * @param array<string, mixed> $existing @param array<string, mixed> $values
     */
    private static function unchanged(array $existing, array $values): bool
    {
        $before = self::snapshot($existing);
        foreach (['title', 'slug', 'excerpt', 'status'] as $field) {
            if ($before[$field] !== (string) $values[$field]) {
                return false;
            }
        }

        // Reihenfolge der Angaben egal, Werte genau: „1000“ und „1e3“ gelten bei == als gleich.
        [$old, $new] = [(array) $before['meta'], (array) $values['meta']];
        ksort($old);
        ksort($new);

        return $old === $new && EditorJsBlockIdentity::same($before['content'], $values['content']);
    }

    /**
     * @param array<mixed> $input
     * @return array{values: array<string, string>, error?: string}
     */
    public function cleanMeta(string $type, array $input): array
    {
        $values = [];
        foreach (FeatureTranslation::metaFields($type) as $field => $max) {
            $value = is_string($input[$field] ?? null) ? trim(PlainText::stripTags($input[$field])) : '';
            if ($value === '') {
                continue;
            }
            if (in_array($field, ['canonical_url', 'og_image', 'twitter_image'], true) && ($value = self::url($value)) === '') {
                return ['values' => [], 'error' => sprintf('Bitte für „%s“ eine vollständige Adresse oder einen Pfad dieser Website angeben.', ['canonical_url' => 'Canonical', 'og_image' => 'Bild für soziale Netzwerke', 'twitter_image' => 'Bild für X'][$field])];
            }
            $values[$field] = mb_substr($value, 0, $max);
        }

        return ['values' => $values];
    }

    /** Vollständige Adresse oder Pfad dieser Website, sonst ''. */
    public static function url(string $value): string
    {
        if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
            return preg_match('/[\s"\'<>\\\\]/', $value) === 1 ? '' : $value;
        }

        return preg_match('#^https?://#i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false ? $value : '';
    }

    private function cleanContent(string $type, string $submitted, string $stored, ?string $draft = null): string
    {
        $submitted = trim($submitted);
        if ($submitted === '' || $submitted === $stored || $submitted === $draft) {
            return $submitted;
        }
        // Ein Block, dessen Plugin gerade fehlt, bleibt auch beim direkten Speichern.
        $known = array_values(array_filter([$stored, $draft], static fn (?string $text): bool => (string) $text !== ''));
        if ($type === FeatureTranslation::KB_ENTRY) {
            return FeatureTranslation::clean($submitted, $known);
        }
        if (!is_array(json_decode($submitted, true, 64))) {
            // Inhalt aus dem Klassischen Editor: in Blöcke überführen.
            $submitted = (string) json_encode(EditorJsContentNormalizer::normalize($submitted), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $clean = $known !== [] ? (new EditorJsSanitizer())->sanitizeKeeping($submitted, $known) : EditorJsService::getInstance()->sanitize($submitted);
        $decoded = json_decode($clean, true, 64);

        return is_array($decoded) && !empty($decoded['blocks']) ? $clean : '';
    }

    private static function slug(string $value): string
    {
        return trim($value) !== '' ? trim(mb_substr(Slug::fromText($value), 0, self::SLUG_MAX), '-') : '';
    }

    /** `/fr/<slug>` findet auch deutsche Slugs; die Adresse eines anderen Inhalts ist deshalb in beiden Listen gesperrt. */
    private function slugInUse(string $type, string $slug, int $id, string $locale, int $scopeId): bool
    {
        return !FeatureTranslation::slugAllowed($type, $slug) || $this->repository->slugTaken($type, $slug, $id, $locale, $scopeId)
            || $this->repository->sourceSlugTaken($type, $slug, $id, $scopeId);
    }

    private function freeSlug(string $type, string $slug, int $id, string $locale, int $scopeId): string
    {
        $candidate = $slug;
        for ($n = 2; $slug !== '' && $n < 1000 && $this->slugInUse($type, $candidate, $id, $locale, $scopeId); $n++) {
            $candidate = mb_substr($slug, 0, self::SLUG_MAX - 5) . '-' . $n;
        }

        return $candidate;
    }

    /**
     * @param array<string, mixed> $entity
     * @param array<string, mixed>|null $existing
     */
    private function syncRedirects(array $entity, ?array $existing, string $status, string $oldPath, string $path): void
    {
        if ((string) ($entity['status'] ?? '') !== 'published') {
            return;
        }
        try {
            if ($status === TranslationRepository::PUBLISHED) {
                RedirectService::getInstance()->releaseAutomaticRules([$path]);
            }
            if ($oldPath !== '' && $oldPath !== $path && ($existing['status'] ?? '') === TranslationRepository::PUBLISHED
                && (!function_exists('get_option') || (string) get_option('seo_technical_auto_redirect_slug', '1') !== '0')) {
                RedirectService::getInstance()->createAutomaticRedirect($oldPath, $path, RedirectService::AUTOMATIC_NOTE . ' einer Übersetzung angelegt');
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('translations')->warning('Weiterleitung nach Slug-Änderung konnte nicht angelegt werden.', ['exception' => $e->getMessage()]);
        }
    }

    private function finish(string $type, int $id, string $locale, string $action, string $label, int $userId): void
    {
        Hooks::doAction(self::SAVE_HOOK, $type, $id, $locale);
        try {
            AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, $action, sprintf('%s (%s).', $label, strtoupper($locale)), TranslationRepository::TYPES[$type]['table'], $id, ['user_id' => $userId]);
        } catch (\Throwable) {
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function snapshot(array $row): array
    {
        return [
            'title' => (string) $row['title'],
            'slug' => (string) ($row['slug'] ?? ''),
            'excerpt' => (string) ($row['excerpt'] ?? ''),
            'content' => (string) ($row['content_json'] ?? ''),
            'status' => (string) $row['status'],
            'meta' => $row['meta'],
            'source_version' => (string) ($row['source_version'] ?? ''),
        ];
    }

    /** Kopierte Blöcke bekommen im Editor neue Kennungen. */
    public static function withoutBlockIds(string $content): string
    {
        return EditorJsBlockIdentity::stripJson($content);
    }

    /** @return array{error: string} */
    private static function rejected(string $message): array
    {
        return ['error' => $message];
    }

    /** @return array{success: false, error: string} */
    private static function error(string $message): array
    {
        return ['success' => false, 'error' => $message];
    }
}
