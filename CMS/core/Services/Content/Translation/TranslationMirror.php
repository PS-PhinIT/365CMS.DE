<?php
/**
 * Spiegel der deutschen und englischen Spalten in `content_translations` (4.4.0, V44-02, D44-05).
 *
 * Maßgeblich bleiben in 4.4 die Spalten der Inhaltstabellen. Der Spiegel folgt nach jedem Speichern (`sync()`); was ohne Hook
 * geschrieben wurde (Import, direkte Datenbankänderung, Bestand vor dem Update), holt `catchUp()` blockweise nach. Beides ist
 * wiederholbar: Eine gespiegelte Zeile trägt das `updated_at` ihres Inhalts, gleiche Stände werden übersprungen.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\Database;
use CMS\Logger;
use CMS\Services\TranslationStatusService;

if (!defined('ABSPATH')) {
    exit;
}

final class TranslationMirror
{
    public const BATCH = 500;

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly string $prefix;
    private readonly TranslationRepository $repository;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
        $this->prefix = $this->db->getPrefix();
        $this->repository = TranslationRepository::getInstance();
    }

    /** Deutsche und englische Zeile eines Inhalts an die Spalten angleichen. */
    public function sync(string $type, int $id): void
    {
        $source = TranslationRepository::TYPES[$type] ?? null;
        if ($source === null || !$source['columns'] || $id <= 0) {
            return;
        }
        $row = $this->db->execute('SELECT ' . $this->columns($type) . " FROM {$this->prefix}{$source['table']} WHERE id = ?", [$id])->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return;
        }
        // Im Papierkorb tragen Beiträge und Seiten eine Ersatzadresse; der Spiegel gibt die Adresse frei.
        $trashed = ($row['trashed_at'] ?? null) !== null;
        $sourceVersion = TranslationStatusService::sourceHash($row);
        foreach (LocaleRegistry::COLUMN_LOCALES as $locale) {
            $suffix = $locale === LocaleRegistry::SOURCE ? '' : '_' . $locale;
            $title = (string) ($row['title' . $suffix] ?? '');
            $content = (string) ($row['content' . $suffix] ?? '');
            if (trim($title) === '' && trim($content) === '') {
                $this->keepMeta($type, $id, $locale);
                $this->repository->delete($type, $id, $locale);
                continue;
            }
            $values = [
                'scope_id' => (int) ($row['scope_id'] ?? 0),
                'slug' => $trashed ? null : (string) ($row['slug' . $suffix] ?? ''),
                'title' => $title,
                'content' => $content,
                'excerpt' => (string) ($row['excerpt' . $suffix] ?? ''),
                'status' => TranslationRepository::PUBLISHED,
                'source_locale' => $suffix === '' ? null : LocaleRegistry::SOURCE,
                'source_version' => $suffix === '' ? $sourceVersion : ($this->syncedSource($type, $id, $locale) ?? $sourceVersion),
                'method' => 'mirror',
                'updated_at' => (string) $row['updated_at'],
            ];
            if ($suffix !== '' && $this->repository->find($type, $id, $locale) === null) {
                $kept = $this->repository->latestRevision($type, $id, $locale)['meta'] ?? null;
                if (is_array($kept) && $kept !== []) {
                    $values['meta'] = array_filter($kept, 'is_string');
                }
            }
            $this->releaseSlug($type, $id, $locale, $values['scope_id'], (string) $values['slug']);
            $this->repository->save($type, $id, $locale, $values);
        }
    }

    /**
     * Die SEO-Angaben der englischen Fassung stehen nur in der Spiegelzeile (4.4.6). Leert jemand Titel und Text für kurze Zeit,
     * sichert eine Version sie; `sync()` übernimmt sie, sobald es wieder eine englische Fassung gibt.
     */
    private function keepMeta(string $type, int $id, string $locale): void
    {
        $row = $locale !== LocaleRegistry::SOURCE ? $this->repository->find($type, $id, $locale) : null;
        // Auch leere Angaben sichern, wenn es ältere gibt: Sonst kämen bewusst entfernte zurück.
        if ($row !== null && ($row['meta'] !== [] || $this->repository->latestRevision($type, $id, $locale) !== null)) {
            $this->repository->addRevision($type, $id, $locale, TranslationEditorService::snapshot($row), 0);
        }
    }

    /**
     * Inhalte ohne oder mit veraltetem Spiegel nachholen.
     *
     * @return int Anzahl der angeglichenen Inhalte
     */
    public function catchUp(int $limit = self::BATCH): int
    {
        $done = 0;
        foreach (TranslationRepository::TYPES as $type => $source) {
            if ($done >= $limit) {
                break;
            }
            if (!$source['columns']) {
                continue;
            }
            foreach ($this->pending($type, $source['table'], $limit - $done) as $id) {
                try {
                    $this->sync($type, $id);
                    $done++;
                } catch (\Throwable $e) {
                    Logger::instance()->withChannel('translations')->warning('Sprachfassung konnte nicht gespiegelt werden.', ['type' => $type, 'id' => $id, 'exception' => $e->getMessage()]);
                }
            }
        }

        return $done;
    }

    /** @return list<int> */
    private function pending(string $type, string $table, int $limit): array
    {
        $translations = $this->prefix . TranslationRepository::TABLE;
        $conditions = [];
        $joins = '';
        foreach (['de' => '', 'en' => '_en'] as $locale => $suffix) {
            $alias = 'm_' . $locale;
            $joins .= " LEFT JOIN {$translations} {$alias} ON {$alias}.site_id = " . TranslationRepository::SITE_ID
                . " AND {$alias}.entity_type = '{$type}' AND {$alias}.entity_id = c.id AND {$alias}.locale = '{$locale}'";
            $filled = "(TRIM(COALESCE(c.title{$suffix}, '')) <> '' OR TRIM(COALESCE(c.content{$suffix}, '')) <> '')";
            $conditions[] = "({$filled} AND ({$alias}.id IS NULL OR {$alias}.updated_at <> c.updated_at))";
            $conditions[] = "({$alias}.id IS NOT NULL AND NOT {$filled})";
        }

        return array_values(array_map('intval', $this->db->get_col(
            "SELECT c.id FROM {$this->prefix}{$table} c{$joins} WHERE " . implode(' OR ', $conditions) . ' ORDER BY c.id LIMIT ' . max(1, $limit)
        )));
    }

    private function columns(string $type): string
    {
        // Seiten führen keinen englischen Kurztext in einer eigenen Spalte.
        $excerptEn = $type === 'page' ? "'' AS excerpt_en" : 'excerpt_en';
        $scope = TranslationRepository::TYPES[$type]['scope'];

        return "id, title, content, excerpt, slug, title_en, content_en, {$excerptEn}, slug_en, updated_at, trashed_at" . ($scope !== '' ? ", {$scope} AS scope_id" : '');
    }

    /** Stand der Quelle beim letzten Abgleich der englischen Fassung (`translation_sync`). */
    private function syncedSource(string $type, int $id, string $locale): ?string
    {
        try {
            $hash = $this->db->get_var("SELECT source_hash FROM {$this->prefix}translation_sync WHERE content_type = ? AND content_id = ? AND locale = ?", [$type, $id, $locale]);
        } catch (\Throwable) {
            return null;
        }

        return is_string($hash) && $hash !== '' ? $hash : null;
    }

    /**
     * Die Spalten dürfen doppelte englische Adressen enthalten (Altbestand) und Adressen können zwischen zwei Inhalten wechseln.
     * Der Spiegel gibt dann in der anderen Zeile nach, statt am eindeutigen Schlüssel zu scheitern.
     */
    private function releaseSlug(string $type, int $id, string $locale, int $scopeId, string $slug): void
    {
        if ($slug === '') {
            return;
        }
        $this->db->execute(
            "UPDATE {$this->prefix}" . TranslationRepository::TABLE . ' SET slug = NULL WHERE site_id = ? AND entity_type = ? AND scope_id = ? AND locale = ? AND slug = ? AND entity_id <> ?',
            [TranslationRepository::SITE_ID, $type, $scopeId, $locale, $slug, $id]
        );
    }
}
