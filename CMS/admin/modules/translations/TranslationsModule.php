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
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationMirror;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentTypeRepository;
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

    public static function canManageLocales(): bool
    {
        return Auth::instance()->hasCapability(self::LOCALE_CAPABILITY);
    }

    /** @return array<string, mixed>|null Kontext der Bearbeitung; null = Übersicht */
    public function editContext(string $type, int $id, string $locale, ?array $form = null): ?array
    {
        if (!isset(TranslationRepository::TYPES[$type]) || !TranslationEditorService::canEdit($type, $id)
            || ($locale !== 'en' && !LocaleRegistry::isTableLocale($locale))) {
            return null;
        }
        $entity = $this->editor->entity($type, $id);
        if ($entity === null) {
            return null;
        }
        if ($locale === 'en') {
            // Titel und Text pflegt der Editor des Inhalts; der Spiegel nimmt hier nur die SEO-Angaben auf.
            TranslationMirror::getInstance()->sync($type, $id);
        }
        $row = $this->repository->find($type, $id, $locale);
        if ($locale === 'en' && $row === null) {
            return null;
        }
        $values = [
            'title' => (string) ($row['title'] ?? ''),
            'slug' => (string) ($row['slug'] ?? ''),
            'excerpt' => (string) ($row['excerpt'] ?? ''),
            'content' => (string) ($row['content_json'] ?? ''),
            'status' => (string) ($row['status'] ?? TranslationRepository::DRAFT),
            'meta' => is_array($row['meta'] ?? null) ? $row['meta'] : [],
        ];
        foreach ($form ?? [] as $field => $value) {
            if (array_key_exists($field, $values) && ($field === 'meta' ? is_array($value) : is_string($value))) {
                $values[$field] = $field === 'meta' ? array_filter($value, 'is_string') : $value;
            }
        }
        $public = $row !== null && $row['status'] === TranslationRepository::PUBLISHED && \cms_post_is_publicly_visible($entity);

        return [
            'section' => 'edit',
            'view_file' => dirname(__DIR__, 2) . '/views/content/translation-edit.php',
            'page_title' => 'Übersetzung bearbeiten',
            'page_assets' => ['js' => [cms_asset_url('js/admin-content-editor.js')]],
            'template_vars' => ['editorMediaToken' => Security::instance()->generateToken('editorjs_media')],
            'data' => [
                'type' => $type,
                'id' => $id,
                'locale' => $locale,
                'entity' => $entity,
                'exists' => $row !== null,
                'values' => $values,
                'outdated' => $row !== null && $locale !== 'en' && (string) ($row['source_version'] ?? '') !== TranslationStatusService::sourceHash($entity),
                'updated_at' => (string) ($row['updated_at'] ?? ''),
                'can_publish' => $this->editor->canPublish($type, $entity, $this->userId),
                'revisions' => $locale !== 'en' ? $this->repository->revisions($type, $id, $locale) : [],
                'public_url' => $public ? rtrim((string) SITE_URL, '/') . $this->editor->path($type, $entity, $locale, (string) ($row['slug'] ?? '')) : '',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function save(string $type, int $id, string $locale, array $post): array
    {
        if (!TranslationEditorService::canEdit($type, $id)) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        $input = [];
        foreach (['title', 'slug', 'excerpt', 'content', 'status'] as $field) {
            $input[$field] = is_string($post[$field] ?? null) ? $post[$field] : '';
        }
        $input['meta'] = is_array($post['meta'] ?? null) ? $post['meta'] : [];
        $result = $this->editor->save($type, $id, $locale, $input, $this->userId);
        if ($result['success']) {
            return $result + ['__redirect' => self::editUrl($type, $id, $locale)];
        }
        // Eingaben nach einem abgelehnten Speichern behalten.
        $context = $this->editContext($type, $id, $locale, $input);

        return $context !== null ? $result + ['render_inline' => true, 'runtime_context' => $context] : $result;
    }

    /** @return array<string, mixed> */
    public function createFromSource(string $type, int $id, string $locale): array
    {
        if (!TranslationEditorService::canEdit($type, $id)) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        $result = $this->editor->createFromSource($type, $id, $locale, $this->userId);
        if ($result['success']) {
            $result['message'] = 'Entwurf mit dem deutschen Text angelegt. Öffentlich wird die Fassung erst mit dem Status „Veröffentlicht“.';
            $result['__redirect'] = self::editUrl($type, $id, $locale);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function restore(string $type, int $id, string $locale, int $revisionId): array
    {
        return (TranslationEditorService::canEdit($type, $id) && LocaleRegistry::isTableLocale($locale)
            ? $this->editor->restoreRevision($type, $id, $locale, $revisionId, $this->userId)
            : ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'])
            + ['__redirect' => self::editUrl($type, $id, $locale)];
    }

    /** @return array<string, mixed> */
    public function delete(string $type, int $id, string $locale): array
    {
        if (!TranslationEditorService::canEdit($type, $id)) {
            return ['success' => false, 'error' => 'Dafür fehlt die Berechtigung.'];
        }
        $result = $this->editor->delete($type, $id, $locale, $this->userId);

        return $result + ['__redirect' => $result['success'] ? self::ROUTE : self::editUrl($type, $id, $locale)];
    }

    // ── Sprachen ────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function localeData(): array
    {
        $counts = [];
        $db = Database::instance();
        try {
            foreach ($db->get_results("SELECT locale, COUNT(*) AS n FROM {$db->getPrefix()}" . TranslationRepository::TABLE . " WHERE locale NOT IN ('de', 'en') GROUP BY locale") as $row) {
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

        return ['success' => true, 'message' => 'Sprachen gespeichert.'];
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
