<?php
/**
 * Arbeitsfassungen von Beiträgen und Seiten (4.5.0): Prüfen, Vorbereiten, Schreiben und Bekanntgeben über die Phasen des Moduls, damit
 * Veröffentlichen und direktes Speichern dasselbe tun.
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

use CMS\Auth;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\ContentExpiryService;
use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\ContentSave;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\EditLockService;
use CMS\Services\ContentEditPermission;
use CMS\Services\EditorialCalendarService;
use CMS\Services\SEOService;

if (!defined('ABSPATH')) {
    exit;
}

abstract class EditorDraftProvider extends AbstractDraftProvider
{
    /** Tabelle ohne Präfix */
    protected const TABLE = '';

    abstract protected function module(): \PostsModule|\PagesModule;

    public function workflowType(array $row): string
    {
        return $this->type();
    }

    public function formFields(array $post): array
    {
        return $this->permittedInput($this->module()->formFields($post));
    }

    public function controls(array $row): array
    {
        $planned = EditorialCalendarService::getInstance()->getPlannedAtFieldValues($row);

        return ['status' => (string) ($row['status'] ?? ''), 'planned_date' => (string) $planned['date'], 'planned_time' => (string) $planned['time']];
    }

    public function row(DraftKey $key): ?array
    {
        $row = $key->locale === '' ? $this->db->get_row("SELECT * FROM {$this->db->getPrefix()}" . static::TABLE . ' WHERE id = ? LIMIT 1', [$key->id]) : null;

        return $row !== null ? (array) $row : null;
    }

    public function supports(DraftKey $key, array $row): bool
    {
        return $key->locale === '' && ContentStatus::isPublishing((string) ($row['status'] ?? ''));
    }

    public function currentFields(DraftKey $key): ?array
    {
        $row = $this->row($key);

        return $row !== null ? $this->rowFields($key, $row) : null;
    }

    public function rowFields(DraftKey $key, array $row): ?array
    {
        SEOService::getInstance()->forgetContentMeta($this->type(), $key->id);

        return (array) $this->editorFields($key, $row) + [EnglishSeo::FIELD => EnglishSeo::current($this->type(), $key->id)];
    }

    public function editorFields(DraftKey $key, ?array $row = null): ?array
    {
        return $this->module()->currentFields($key->id, $row);
    }

    public function rowVersion(DraftKey $key): string
    {
        return EnglishSeo::withVersion($this->formVersion($key), $this->type(), $key->id);
    }

    public function formVersion(DraftKey $key): string
    {
        return EditLockService::getInstance()->version($this->type(), $key->id);
    }

    public function snapshot(DraftKey $key): array
    {
        $version = $this->formVersion($key);
        $fields = $this->currentFields($key) ?? [];

        return [EnglishSeo::withVersion($version, $this->type(), $key->id, $fields[EnglishSeo::FIELD] ?? null), $fields];
    }

    public function clean(DraftKey $key, array $fields, int $userId, array $accepted = [], bool $autosave = false, array $controls = []): DraftChange|array
    {
        $error = $this->temporaryFileError($fields, [$accepted]);
        // Den Inhalt nur lesen, wenn die Eingabe temporäre Dateien nennt, die nicht schon in der Fassung stehen.
        $error = $error !== null ? $this->temporaryFileError($fields, [$accepted, $this->currentFields($key) ?? []]) : null;
        if ($error !== null) {
            return ['success' => false, 'error' => $error];
        }
        $result = $this->module()->checkFields($key->id, $fields, $userId, $autosave, $controls, self::customFields($accepted));
        if (!$result['success']) {
            return $result;
        }
        $seo = EnglishSeo::clean($this->type(), $key->id, $fields[EnglishSeo::FIELD] ?? '');
        if (isset($seo['error'])) {
            return ['success' => false, 'error' => $seo['error']];
        }
        $save = $result['save'];
        $cleaned = $result['fields'] + [EnglishSeo::FIELD => $seo['value']];
        // SEO-Angaben und Termine kommen aus der Prüfung wie eingegeben zurück; gespeichert wird, was auch in der Zeile stünde.
        foreach (array_intersect_key(SEOService::getInstance()->cleanValues($this->type(), $cleaned), array_flip(ContentFormFields::SEO)) as $field => $value) {
            $cleaned[$field] = (string) $value;
        }
        [$cleaned['content_updated_date'], $cleaned['content_updated_time']] = ContentFormFields::splitDateTime($save->payload['content_updated_at']);
        [$cleaned['expires_date'], $cleaned['expires_time']] = ContentFormFields::splitDateTime($save->expiresAt);
        $cleaned['review_due_date'] = ContentFormFields::splitDateTime(ContentExpiryService::normalizeInput((string) ($cleaned['review_due_date'] ?? ''), '', '')['value'])[0];

        return new DraftChange($key, $cleaned, $save);
    }

    public function previewRow(DraftKey $key, array $fields, string $locale = 'de'): ?array
    {
        return $key->locale === '' ? $this->module()->previewFields($key->id, $fields) : null;
    }

    public function canEdit(array $row, int $userId, ?\Closure $can = null): bool
    {
        return $userId > 0 && ContentEditPermission::canEdit($this->type(), (int) ($row['author_id'] ?? 0), $userId, $can ?? static fn (string $right): bool => Auth::instance()->hasCapability($right), RightsSubject::ofRow($this->type(), $row));
    }

    public function canPublish(array $row, int $userId, ?\Closure $can = null): bool
    {
        // Ist der Inhalt inzwischen nicht mehr öffentlich, etwa nach Ablauf, wird auch nichts öffentlich.
        return $this->canEdit($row, $userId, $can)
            && FieldGuard::allows($userId, ContentRights::PUBLISH, RightsSubject::ofRow($this->type(), $row))
            && (!ContentStatus::isPublishing((string) ($row['status'] ?? '')) || $this->gate->mayChangePublished($this->type(), $userId, (int) ($row['author_id'] ?? 0), $can));
    }

    public function check(DraftChange $change): ?array
    {
        return $this->module()->checkPublish(self::save($change), true);
    }

    public function prepare(DraftChange $change, \Closure $moved): ?array
    {
        $save = self::save($change);
        $save->mediaMoved = static fn (array $media) => $moved($media + ['featured_image_temp_path' => '']);

        return $this->module()->prepareSave($save);
    }

    public function apply(DraftChange $change): void
    {
        $this->whileUnchanged(static::TABLE, $change, function () use ($change): void {
            $save = self::save($change);
            $this->write($save);
            EnglishSeo::apply($this->type(), $change->key->id, $change->fields[EnglishSeo::FIELD] ?? null);
            // Ablauf und Wiedervorlage schreibt sonst erst der Speicher-Hook nach dem Commit; ein Abbruch dazwischen ließe sie verfallen.
            $review = ContentExpiryService::normalizeInput((string) ($save->post['review_due_date'] ?? ''), '', '')['value'];
            ContentExpiryService::instance()->saveDates($this->type(), $change->key->id, $save->expiresAt ?: null, $review);
        });
    }

    protected function write(ContentSave $save): void
    {
        $this->module()->applySave($save);
    }

    public function announce(DraftChange $change): array
    {
        $save = self::save($change);
        $save->savedMessage = $change->savedMessage;

        return $this->module()->announceSave($save);
    }

    public function resume(DraftKey $key, array $fields, array $base, int $userId): ?DraftChange
    {
        // Die eigenen Felder stehen schon geprüft in der Zeile. Passt ein Wert inzwischen nicht mehr zu seinem Feld, laufen die Folgeaktionen trotzdem.
        $result = $this->module()->checkFields($key->id, [CustomFieldService::FIELD_PRESENT => ''] + $fields, $userId);
        $row = $this->row($key);
        if (!$result['success'] || $row === null) {
            return null;
        }
        $save = $result['save'];
        // Bekanntgegeben wird, was in der Zeile steht. Die alten Adressen braucht die Weiterleitung.
        $save->payload = array_replace($save->payload, array_intersect_key($row, $save->payload));
        $save->publishedAt = isset($row['published_at']) ? (string) $row['published_at'] : null;
        $save->existing = (object) (['slug' => (string) ($base['slug'] ?? ''), DraftFields::english('slug') => (string) ($base[DraftFields::english('slug')] ?? '')] + $row);

        return new DraftChange($key, $fields, $save);
    }

    public function editUrl(DraftKey $key): string
    {
        return ContentWorkflow::editUrl($this->type(), $key->id);
    }

    /**
     * @param list<int> $ids Kategorien; Beiträge und Seiten teilen sich dieselbe Liste
     */
    protected function categoryText(array $ids): string
    {
        $names = $this->categoryNames($ids);

        return implode(', ', array_map(static fn (int $id): string => $names[$id] ?? ContentDraftService::text('category_missing', $id), $ids));
    }

    /**
     * @param list<int> $ids
     * @return list<string> Hinweis, wenn eine Kategorie inzwischen fehlt
     */
    protected function categoryNotes(array $ids): array
    {
        $missing = array_diff($ids, array_keys($this->categoryNames($ids)));

        return $missing !== [] ? [ContentDraftService::text('note_categories', implode(', ', $missing))] : [];
    }

    /**
     * @param list<int> $ids
     * @return array<int, string> nur vorhandene Kategorien
     */
    private function categoryNames(array $ids): array
    {
        $names = [];
        $rows = $ids !== [] ? $this->db->get_results("SELECT id, name FROM {$this->db->getPrefix()}post_categories WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) : [];
        foreach ($rows ?: [] as $row) {
            $names[(int) $row->id] = (string) $row->name;
        }

        return $names;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return list<int>
     */
    protected static function ids(array $values): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (mixed $id): int => is_scalar($id) ? (int) $id : 0, $values), static fn (int $id): bool => $id > 0)));
    }

    private static function save(DraftChange $change): ContentSave
    {
        return $change->save instanceof ContentSave ? $change->save : throw new \LogicException('Der Vorgang gehört nicht zu diesem Inhaltstyp.');
    }
}
