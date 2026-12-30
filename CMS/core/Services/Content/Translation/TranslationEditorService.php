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
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\ContentLocalizationService;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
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

    /** Darf das angemeldete Konto Übersetzungen dieses Inhalts bearbeiten? */
    public static function canEdit(string $type, int $id = 0): bool
    {
        $auth = Auth::instance();
        if (!$auth->hasCapability('manage_translations')) {
            return false;
        }
        if ($type === 'content_entry') {
            $entryType = $id > 0 ? ContentEntryRepository::getInstance()->typeOf($id) : null;

            return $entryType !== null && ContentEntryService::canManage($entryType);
        }

        return match ($type) {
            'post' => $auth->hasCapability('edit_all_posts'),
            'page' => $auth->hasCapability('manage_pages'),
            FeatureTranslation::DOWNLOAD, FeatureTranslation::KB_ENTRY => $auth->hasCapability(FeatureTranslation::CAPABILITIES[$type]),
            default => false,
        };
    }

    /** @param array<string, mixed> $entity */
    public function canPublish(string $type, array $entity, int $userId): bool
    {
        if (isset(FeatureTranslation::CAPABILITIES[$type])) {
            // Diese Bereiche kennen keinen Freigabeablauf: Wer sie verwaltet, veröffentlicht auch.
            return $userId > 0 && Auth::instance()->hasCapability(FeatureTranslation::CAPABILITIES[$type]);
        }
        $workflowType = $type;
        if ($type === 'content_entry') {
            $workflowType = ContentEntryRepository::getInstance()->typeOf((int) $entity['id'])?->key ?? '';
        }

        return ContentWorkflow::instance()->canPublish($workflowType, $userId, (int) ($entity['author_id'] ?? 0));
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
     * Formular speichern.
     *
     * @param array<string, mixed> $input title, slug, excerpt, content, status, meta (Feld => Wert)
     * @param string|null $sourceVersion Stand der deutschen Fassung, zu dem der Text passt; null = der heutige
     * @return array{success: bool, error?: string, message?: string, status?: string}
     */
    public function save(string $type, int $id, string $locale, array $input, int $userId, string $method = 'edit', ?string $sourceVersion = null): array
    {
        $entity = $this->entity($type, $id);
        if ($entity === null) {
            return self::error('Diesen Inhalt gibt es nicht mehr.');
        }
        $text = static fn (string $key): string => is_string($input[$key] ?? null) ? $input[$key] : '';
        $meta = $this->cleanMeta($type, is_array($input['meta'] ?? null) ? $input['meta'] : []);
        if (isset($meta['error'])) {
            return self::error($meta['error']);
        }
        if ($locale === 'en' && !TranslationRepository::isTableOnly($type)) {
            return $this->saveEnglishMeta($type, $id, $entity, $meta['values'], $userId);
        }
        if (!TranslationRepository::storesLocale($type, $locale)) {
            return self::error('Diese Sprache ist nicht eingeschaltet.');
        }

        $existing = $this->repository->find($type, $id, $locale);
        $canPublish = $this->canPublish($type, $entity, $userId);
        if (!$canPublish && ($existing['status'] ?? '') === TranslationRepository::PUBLISHED) {
            return self::error('Diese Fassung ist veröffentlicht. Zum Ändern fehlt dir das Freigaberecht.');
        }

        $title = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', PlainText::stripTags($text('title')))), 0, 255);
        if ($title === '') {
            return self::error('Bitte einen Titel angeben.');
        }
        $content = $this->cleanContent($type, $text('content'), (string) ($existing['content_json'] ?? ''));
        $status = $text('status') === TranslationRepository::PUBLISHED ? TranslationRepository::PUBLISHED : TranslationRepository::DRAFT;
        $notice = '';
        if ($status === TranslationRepository::PUBLISHED && !$canPublish) {
            $status = TranslationRepository::DRAFT;
            $notice = ' Veröffentlichen braucht das Freigaberecht, die Fassung bleibt ein Entwurf.';
        }
        if ($status === TranslationRepository::PUBLISHED && $content === '' && TranslationStatusService::hasBody((string) ($entity['content'] ?? ''))) {
            return self::error('Zum Veröffentlichen fehlt der übersetzte Inhalt.');
        }

        $scope = TranslationRepository::TYPES[$type]['scope'];
        $scopeId = $scope !== '' ? (int) $entity[$scope] : 0;
        $slugInput = trim($text('slug'));
        // Schriften, die sich nicht umschreiben lassen, ergeben keinen Slug: Es gilt die deutsche Adresse.
        $slug = self::slug($slugInput !== '' ? $slugInput : $title);
        if ($slugInput !== '' && $slug === '') {
            return self::error('Der Slug darf nur Buchstaben von a bis z, Ziffern und Bindestriche enthalten.');
        }
        if ($slugInput !== '' && !FeatureTranslation::slugAllowed($type, $slug)) {
            return self::error(sprintf('Den Slug „%s“ braucht das CMS selbst. Bitte einen anderen wählen.', $slug));
        }
        if ($slugInput === '') {
            $slug = $this->freeSlug($type, $slug, $id, $locale, $scopeId);
        } elseif ($this->slugInUse($type, $slug, $id, $locale, $scopeId)) {
            return self::error(sprintf('Den Slug „%s“ verwendet auf %s schon ein anderer Inhalt.', $slug, LocaleRegistry::label($locale)) . $this->repository->trashNote($type, $slug, $id, $scopeId));
        }
        $path = $this->path($type, $entity, $locale, $slug);
        $oldPath = $existing !== null ? $this->path($type, $entity, $locale, (string) ($existing['slug'] ?? '')) : '';
        if ($path !== $oldPath && RedirectService::getInstance()->hasManualRule($path)) {
            return self::error(sprintf('Für „%s“ ist eine Weiterleitung eingerichtet. Bitte einen anderen Slug wählen.', $path));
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
        try {
            if ($existing !== null) {
                $this->repository->addRevision($type, $id, $locale, self::snapshot($existing), $userId);
            }
            $this->repository->save($type, $id, $locale, $values);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('translations')->error('Übersetzung konnte nicht gespeichert werden.', ['type' => $type, 'id' => $id, 'locale' => $locale, 'exception' => $e->getMessage()]);

            return self::error('Speichern fehlgeschlagen. Bitte erneut versuchen.');
        }

        $this->syncRedirects($entity, $existing, $status, $oldPath, $path);
        $this->finish($type, $id, $locale, $existing === null ? 'translations.created' : 'translations.saved', $existing === null ? 'Übersetzung angelegt' : 'Übersetzung gespeichert', $userId);

        return ['success' => true, 'status' => $status, 'message' => 'Übersetzung gespeichert.' . $notice];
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
        if ($result['success']) {
            $result['message'] = 'Version wiederhergestellt.';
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
        if ($existing['status'] === TranslationRepository::PUBLISHED && !$this->canPublish($type, $entity, $userId)) {
            return self::error('Diese Fassung ist veröffentlicht. Zum Löschen fehlt dir das Freigaberecht.');
        }
        $this->repository->addRevision($type, $id, $locale, self::snapshot($existing), $userId);
        $this->repository->delete($type, $id, $locale);
        $this->finish($type, $id, $locale, 'translations.deleted', 'Übersetzung gelöscht', $userId);

        return ['success' => true, 'message' => 'Übersetzung gelöscht.'];
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /**
     * @param array<string, string> $meta
     * @return array{success: bool, error?: string, message?: string}
     */
    private function saveEnglishMeta(string $type, int $id, array $entity, array $meta, int $userId): array
    {
        TranslationMirror::getInstance()->sync($type, $id);
        $existing = $this->repository->find($type, $id, 'en');
        if ($existing === null) {
            return self::error('Es gibt noch keine englische Fassung.');
        }
        // Wie bei den übrigen Sprachen: noindex und Canonical einer öffentlichen Fassung ändert nur, wer veröffentlichen darf (4.4.6).
        if ($existing['status'] === TranslationRepository::PUBLISHED && !$this->canPublish($type, $entity, $userId)) {
            return self::error('Diese Fassung ist veröffentlicht. Zum Ändern fehlt dir das Freigaberecht.');
        }
        $this->repository->saveMeta($type, $id, 'en', $meta);
        $this->finish($type, $id, 'en', 'translations.saved', 'SEO-Angaben gespeichert', $userId);

        return ['success' => true, 'message' => 'SEO-Angaben gespeichert.'];
    }

    /**
     * @param array<mixed> $input
     * @return array{values: array<string, string>, error?: string}
     */
    private function cleanMeta(string $type, array $input): array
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

    private function cleanContent(string $type, string $submitted, string $stored): string
    {
        $submitted = trim($submitted);
        if ($submitted === '' || $submitted === $stored) {
            return $submitted;
        }
        if ($type === FeatureTranslation::KB_ENTRY) {
            return FeatureTranslation::clean($submitted);
        }
        if (!is_array(json_decode($submitted, true, 64))) {
            // Inhalt aus dem Klassischen Editor: in Blöcke überführen.
            $submitted = (string) json_encode(EditorJsContentNormalizer::normalize($submitted), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $clean = EditorJsService::getInstance()->sanitize($submitted);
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
        $decoded = json_decode($content, true);
        if (!is_array($decoded) || !is_array($decoded['blocks'] ?? null)) {
            return $content;
        }
        $strip = static function (array $blocks) use (&$strip): array {
            foreach ($blocks as $index => $block) {
                if (!is_array($block)) {
                    continue;
                }
                unset($block['id']);
                if (is_array($block['data']['blocks'] ?? null)) {
                    $block['data']['blocks'] = $strip($block['data']['blocks']);
                }
                $blocks[$index] = $block;
            }

            return $blocks;
        };
        $decoded['blocks'] = $strip($decoded['blocks']);

        return (string) json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array{success: false, error: string} */
    private static function error(string $message): array
    {
        return ['success' => false, 'error' => $message];
    }
}
