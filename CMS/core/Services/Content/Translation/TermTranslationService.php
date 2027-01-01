<?php
/**
 * Namen, Beschreibungen und Adressen von Kategorien und Schlagwörtern je Sprache (4.4.0, V44-11).
 *
 * Gespeichert in `content_translations` mit den Typen `category` und `tag`: `title` = Name, `excerpt` = Beschreibung. Der
 * englische Slug bleibt in der Spalte `slug_en`. Ohne Übersetzung gilt der deutsche Name.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Logger;
use CMS\Routing\ThemeArchiveRepository;
use CMS\Services\FeedService;
use CMS\Services\RedirectService;
use CMS\Slug;

if (!defined('ABSPATH')) {
    exit;
}

final class TermTranslationService
{
    /** Typ => Tabelle; die Typen heißen wie die Archive (`cms_get_archive_path()`). */
    public const TYPES = ['category' => 'post_categories', 'tag' => 'post_tags'];

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly string $table;

    /** @var array<string, array<int, array{name: string, slug: string, description: string}>> */
    private array $loaded = [];

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
        $this->table = $this->db->getPrefix() . TranslationRepository::TABLE;
    }

    /**
     * Alle Übersetzungen einer Sprache, eine Abfrage je Anfrage.
     *
     * @return array<int, array{name: string, slug: string, description: string}>
     */
    public function all(string $type, string $locale): array
    {
        if (!isset(self::TYPES[$type]) || ($locale !== 'en' && !LocaleRegistry::isTableLocale($locale))) {
            return [];
        }
        $key = $type . ':' . $locale;
        if (!isset($this->loaded[$key])) {
            $this->loaded[$key] = [];
            try {
                $rows = $this->db->get_results(
                    "SELECT entity_id, title, slug, excerpt FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND scope_id = 0 AND locale = ?",
                    [TranslationRepository::SITE_ID, $type, $locale]
                ) ?: [];
            } catch (\Throwable) {
                // Tabelle fehlt (Update noch nicht abgeschlossen): deutsche Namen.
                return [];
            }
            foreach ($rows as $row) {
                $this->loaded[$key][(int) $row->entity_id] = [
                    'name' => trim((string) $row->title),
                    'slug' => trim((string) ($row->slug ?? '')),
                    'description' => trim((string) ($row->excerpt ?? '')),
                ];
            }
        }

        return $this->loaded[$key];
    }

    /**
     * Zeile einer Kategorie oder eines Schlagworts (`id`, `name`, `slug`, `slug_en`, `description`) in der Sprache.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function localize(string $type, array $row, string $locale): array
    {
        if ($locale === '' || $locale === 'de') {
            return $row;
        }
        $term = $this->all($type, $locale)[(int) ($row['id'] ?? 0)] ?? null;
        foreach (['name', 'description'] as $field) {
            if (($term[$field] ?? '') !== '' && array_key_exists($field, $row)) {
                $row[$field] = $term[$field];
            }
        }
        $slug = $locale === 'en' ? trim((string) ($row['slug_en'] ?? '')) : (string) ($term['slug'] ?? '');
        if ($slug !== '') {
            $row['slug'] = $slug;
        }

        return $row;
    }

    /**
     * Kategorie einer Beitragszeile (`category_id`, `category_name`, `category_slug`) in der Sprache.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function localizePostCategory(array $post, string $locale): array
    {
        $id = (int) ($post['category_id'] ?? 0);
        if ($id <= 0 || $locale === '' || $locale === 'de' || !array_key_exists('category_name', $post)) {
            return $post;
        }
        $term = $this->all('category', $locale)[$id] ?? null;
        if (($term['name'] ?? '') !== '') {
            $post['category_name'] = $term['name'];
        }
        if (($term['slug'] ?? '') !== '' && array_key_exists('category_slug', $post)) {
            $post['category_slug'] = $term['slug'];
        }

        return $post;
    }

    /** ID zum Slug einer weiteren Sprache, 0 = kein Treffer (dann gelten der deutsche und der englische Slug). */
    public function idBySlug(string $type, string $slug, string $locale): int
    {
        if ($slug === '' || !LocaleRegistry::isTableLocale($locale)) {
            return 0;
        }
        foreach ($this->all($type, $locale) as $id => $term) {
            if ($term['slug'] === $slug) {
                return $id;
            }
        }

        return 0;
    }

    /** Slug eines Archivs in der Sprache. */
    public function slug(string $type, int $id, string $locale, string $german, string $english = ''): string
    {
        return (string) $this->localize($type, ['id' => $id, 'slug' => $german, 'slug_en' => $english], $locale)['slug'];
    }

    /** Ob ein Slug bei einem anderen Begriff in einer weiteren Sprache steht. */
    public function slugTaken(string $type, string $slug, int $ignoreId): bool
    {
        try {
            return $slug !== '' && (int) $this->db->get_var(
                "SELECT COUNT(*) FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND slug = ? AND entity_id <> ?",
                [TranslationRepository::SITE_ID, $type, $slug, $ignoreId]
            ) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Übersetzungen einer Sprache speichern. Alles oder nichts; ein leerer Name entfernt die Übersetzung.
     *
     * @param array<int|string, mixed> $terms ID => ['name', 'slug', 'description']
     * @return array{success: bool, message?: string, error?: string}
     */
    public function save(string $type, string $locale, array $terms, int $userId, string $method = 'edit'): array
    {
        if (!isset(self::TYPES[$type]) || ($locale !== 'en' && !LocaleRegistry::isTableLocale($locale))) {
            return ['success' => false, 'error' => 'Unbekannte Sprache.'];
        }
        $sourceTable = $this->db->getPrefix() . self::TYPES[$type];
        $sources = [];
        $ids = array_values(array_filter(array_map('intval', array_keys($terms)), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return ['success' => false, 'error' => 'Keine Angaben zum Speichern.'];
        }
        foreach ($this->db->get_results("SELECT id, name, slug FROM {$sourceTable} WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) ?: [] as $row) {
            $sources[(int) $row->id] = $row;
        }

        $before = $this->all($type, $locale);
        $changes = [];
        foreach ($terms as $id => $input) {
            $id = (int) $id;
            if (!isset($sources[$id]) || !is_array($input)) {
                continue;
            }
            $text = static fn (string $field, int $length): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ',
                \CMS\PlainText::stripTags(is_string($input[$field] ?? null) ? $input[$field] : ''))), 0, $length);
            $name = $text('name', 100);
            $slug = '';
            if ($name !== '' && $locale !== 'en') {
                $wanted = $text('slug', 100);
                $slug = Slug::fromText($wanted !== '' ? $wanted : $name, 100);
                if ($slug === '' || $this->occupied($sourceTable, $type, $slug, $id)) {
                    if ($wanted !== '') {
                        return ['success' => false, 'error' => sprintf('Den Slug „%s“ verwendet schon ein anderer Begriff.', $wanted)];
                    }
                    $slug = '';
                }
            }
            $new = ['name' => $name, 'slug' => $slug, 'description' => $name !== '' ? $text('description', 2000) : ''];
            if ($new !== ($before[$id] ?? ['name' => '', 'slug' => '', 'description' => ''])) {
                $changes[$id] = $new;
            }
        }
        if ($changes === []) {
            return ['success' => true, 'message' => 'Keine Änderungen.'];
        }
        $slugs = array_filter(array_column($changes, 'slug'));
        if (count($slugs) !== count(array_unique($slugs))) {
            return ['success' => false, 'error' => 'Zwei Begriffe haben denselben Slug.'];
        }

        $pdo = $this->db->getPdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $now = date('Y-m-d H:i:s');
            foreach ($changes as $id => $term) {
                // Erst löschen, damit zwei Begriffe ihre Slugs tauschen können.
                $this->db->execute("DELETE FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND entity_id = ? AND locale = ?", [TranslationRepository::SITE_ID, $type, $id, $locale]);
            }
            foreach ($changes as $id => $term) {
                if ($term['name'] === '') {
                    continue;
                }
                $this->db->execute(
                    "INSERT INTO {$this->table} (site_id, entity_type, entity_id, scope_id, locale, slug, title, excerpt, status, source_locale, method, updated_by, created_at, updated_at, published_at)
                     VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?, 'de', ?, ?, ?, ?, ?)",
                    [TranslationRepository::SITE_ID, $type, $id, $locale, $term['slug'] !== '' ? $term['slug'] : null, $term['name'], $term['description'] !== '' ? $term['description'] : null,
                        TranslationRepository::PUBLISHED, $method, $userId > 0 ? $userId : null, $now, $now, $now]
                );
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::instance()->withChannel('translations')->error('Übersetzte Begriffe konnten nicht gespeichert werden.', ['type' => $type, 'locale' => $locale, 'exception' => $e->getMessage()]);

            return ['success' => false, 'error' => 'Speichern fehlgeschlagen. Bitte erneut versuchen.'];
        }
        $this->loaded = [];
        $this->redirect($type, $locale, $sources, $before, $changes);
        foreach (array_keys($changes) as $id) {
            \CMS\Services\FeatureHooks\SaveHooks::fire('cms_after_term_save', $type, (int) $id);
        }
        // Übersichten und Feeds nennen die Begriffe; Database verwirft sie nur bei Änderungen an den Begriffen selbst.
        ThemeArchiveRepository::invalidateOverviewCache();
        FeedService::invalidatePublicFeedCache();
        AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, 'translations.terms', sprintf('%d Begriffe übersetzt (%s).', count($changes), $locale), $type, null, ['ids' => array_slice(array_keys($changes), 0, 50)], 'info');

        return ['success' => true, 'message' => count($changes) === 1 ? 'Ein Begriff gespeichert.' : count($changes) . ' Begriffe gespeichert.'];
    }

    /** @return list<array<string, string>> Übersetzungen eines Begriffs für den Export */
    public function export(string $type, int $id): array
    {
        $records = [];
        foreach (['en', ...LocaleRegistry::additional()] as $locale) {
            $term = $this->all($type, $locale)[$id] ?? null;
            if ($term !== null) {
                $records[] = ['locale' => $locale] + $term;
            }
        }

        return $records;
    }

    /** Übersetzungen aus einem Import; ein schon belegter Slug entfällt. */
    public function import(string $type, int $id, mixed $records, int $userId): void
    {
        foreach (is_array($records) ? array_slice($records, 0, count(LocaleRegistry::KNOWN)) : [] as $record) {
            $locale = is_array($record) && is_string($record['locale'] ?? null) ? $record['locale'] : '';
            if ($locale !== '' && !$this->save($type, $locale, [$id => $record], $userId, 'import')['success']) {
                $this->save($type, $locale, [$id => ['slug' => ''] + $record], $userId, 'import');
            }
        }
    }

    /** Begriff gelöscht: seine Übersetzungen entfernen. */
    public function delete(string $type, int $id): void
    {
        try {
            $this->db->execute("DELETE FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND entity_id = ?", [TranslationRepository::SITE_ID, $type, $id]);
            $this->loaded = [];
        } catch (\Throwable) {
        }
    }

    private function occupied(string $sourceTable, string $type, string $slug, int $id): bool
    {
        return $this->slugTaken($type, $slug, $id)
            || (int) $this->db->get_var("SELECT COUNT(*) FROM {$sourceTable} WHERE (slug = ? OR slug_en = ?) AND id <> ?", [$slug, $slug, $id]) > 0;
    }

    /**
     * Weiterleitung von der bisherigen Archivadresse.
     *
     * @param array<int, object> $sources
     * @param array<int, array<string, string>> $before
     * @param array<int, array<string, string>> $changes
     */
    private function redirect(string $type, string $locale, array $sources, array $before, array $changes): void
    {
        if ($locale === 'en' || (string) get_option('seo_technical_auto_redirect_slug', '1') === '0') {
            return;
        }
        foreach ($changes as $id => $term) {
            $german = (string) $sources[$id]->slug;
            $old = ($before[$id]['slug'] ?? '') !== '' ? $before[$id]['slug'] : $german;
            $new = $term['slug'] !== '' ? $term['slug'] : $german;
            if ($old === $new) {
                continue;
            }
            try {
                RedirectService::getInstance()->releaseAutomaticRules([\cms_get_archive_path($type, $new, $locale)]);
                RedirectService::getInstance()->createAutomaticRedirect(\cms_get_archive_path($type, $old, $locale), \cms_get_archive_path($type, $new, $locale), RedirectService::AUTOMATIC_NOTE . ' eines Begriffs angelegt');
            } catch (\Throwable) {
            }
        }
    }
}
