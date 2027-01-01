<?php
/**
 * Arbeitsfassungen aktiver Einträge der Wissensdatenbank (4.5.0) über die Phasen von `EntryEditorService`. Es gibt keine Freigabe und keine
 * Vorschau; „Aktiv“ ist der Status und gehört nicht zur Fassung. Weitere Sprachen stehen in `content_translations`.
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

use CMS\Auth;
use CMS\Services\Content\ContentExpiryService;
use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Knowledgebase\Repository\EntryRepository;
use CMS\Services\Knowledgebase\Service\EntryEditorService;
use CMS\Services\Knowledgebase\Support\ContentSections;

if (!defined('ABSPATH')) {
    exit;
}

final class KbEntryDraftProvider extends AbstractDraftProvider
{
    private const CAPABILITY = 'manage_knowledgebase';
    /** Spalten, die im Formular anders heißen */
    private const COLUMNS = [CustomFieldService::COLUMN, 'expires_at', 'review_due_at'];
    private const DATES = ['expires_date', 'expires_time', 'review_due_date'];

    public function type(): string
    {
        return 'kb_entry';
    }

    public function workflowType(array $row): string
    {
        return '';
    }

    public function fields(): array
    {
        $groups = ['de' => [], 'en' => [], 'shared' => []];
        foreach (array_diff_key(EntryEditorService::fields(), array_flip(self::COLUMNS)) as $field => $group) {
            $groups[$group][] = $field;
        }
        $groups['shared'] = [...$groups['shared'], ...self::DATES, ...ContentFormFields::CUSTOM];

        return $groups;
    }

    public function units(): array
    {
        return array_diff_key(parent::units(), ['content_updated' => true]);
    }

    public function dates(): array
    {
        return array_diff_key(parent::dates(), ['content_updated_date' => true]);
    }

    public function documents(): array
    {
        return ContentSections::columns();
    }

    public function comparable(string $field, mixed $value): mixed
    {
        return match (true) {
            in_array($field, $this->documents(), true) => $this->document($value),
            in_array($field, ['is_case_sensitive', 'is_whole_word'], true) => empty($value) ? '0' : '1',
            default => parent::comparable($field, $value),
        };
    }

    public function describe(string $unit, array $values, ?array $before = null): string
    {
        return in_array($unit, ['is_case_sensitive', 'is_whole_word'], true)
            ? ContentDraftService::text(empty($values[$unit]) ? 'no' : 'yes')
            : parent::describe($unit, $values, $before);
    }

    public function notes(array $fields): array
    {
        $category = is_scalar($fields['category'] ?? null) ? trim((string) $fields['category']) : '';

        return $category !== '' && !in_array($category, array_column(EntryRepository::instance()->getCategories(), 'category'), true)
            ? [ContentDraftService::text('note_categories', $category)] : [];
    }

    public function formFields(array $post): array
    {
        return $this->submittedFields($post, array_merge(...array_values($this->fields())));
    }

    public function controls(array $row): array
    {
        return ['is_active' => empty($row['is_active']) ? '0' : '1'];
    }

    public function controlUnits(): array
    {
        return ['is_active' => ['fields' => ['is_active'], 'clearable' => false]];
    }

    public function controlActions(): array
    {
        return ['review_done'];
    }

    public function describeControl(string $unit, array $values): string
    {
        return ContentDraftService::text(empty($values['is_active']) ? 'no' : 'yes');
    }

    /** Die Zeile mit `status`: Einträge kennen nur „Aktiv“. */
    public function row(DraftKey $key): ?array
    {
        $row = $key->locale === '' ? EntryRepository::instance()->getEntry($key->id) : null;

        return $row !== null ? self::withStatus($row) : null;
    }

    /**
     * @param array<string, mixed> $row aus `EntryRepository::getEntry()`
     * @return array<string, mixed>
     */
    public static function withStatus(array $row): array
    {
        return ['status' => match (true) {
            !empty($row['trashed_at']) => ContentStatus::TRASH,
            !empty($row['is_active']) => ContentStatus::PUBLISHED,
            default => ContentStatus::DRAFT,
        }] + $row;
    }

    public function supports(DraftKey $key, array $row): bool
    {
        return $key->locale === '' && ($row['status'] ?? '') === ContentStatus::PUBLISHED;
    }

    public function currentFields(DraftKey $key): ?array
    {
        $row = $this->row($key);

        return $row !== null ? $this->rowFields($key, $row) : null;
    }

    public function rowFields(DraftKey $key, array $row): ?array
    {
        $fields = [];
        foreach (array_merge(...array_values($this->fields())) as $field) {
            $fields[$field] = (string) ($row[$field] ?? '');
        }

        return array_replace($fields, self::dateFields($row['expires_at'] ?? null, $row['review_due_at'] ?? null), [
            CustomFieldService::FIELD_PRESENT => '1',
            CustomFieldService::FIELD_VALUES => CustomFieldService::getInstance()->formValues(isset($row[CustomFieldService::COLUMN]) ? (string) $row[CustomFieldService::COLUMN] : null),
        ]);
    }

    /** @return array<string, string> */
    private static function dateFields(mixed $expiresAt, mixed $reviewDueAt): array
    {
        return array_combine(self::DATES, [...ContentFormFields::splitDateTime($expiresAt), ContentFormFields::splitDateTime($reviewDueAt)[0]]);
    }

    public function rowVersion(DraftKey $key): string
    {
        $row = $key->locale === '' ? EntryRepository::instance()->getEntry($key->id) : null;

        return $row !== null ? EntryEditorService::version($row) : '';
    }

    public function versionOf(DraftKey $key, array $row): string
    {
        // `status` stammt aus `withStatus()` und gehört nicht zum Stand.
        return EntryEditorService::version(array_diff_key($row, ['status' => 1]));
    }

    public function snapshot(DraftKey $key): array
    {
        $row = $this->row($key);

        return $row !== null ? [$this->versionOf($key, $row), $this->rowFields($key, $row) ?? []] : ['', []];
    }

    public function clean(DraftKey $key, array $fields, int $userId, array $accepted = [], bool $autosave = false, array $controls = []): DraftChange|array
    {
        $row = $this->row($key);
        if ($row === null) {
            return ['success' => false, 'error' => ContentDraftService::text('unavailable')];
        }
        $current = $this->rowFields($key, $row) ?? [];
        $post = array_replace($current, array_intersect_key($fields, $current)) + $controls + $this->controls($row) + ['entry_id' => $key->id];
        if ($this->notes($post) !== [] && $post['category'] === ($accepted['category'] ?? null)) {
            // Seit dem Eintragen gelöscht: Beim Veröffentlichen fällt die Kategorie weg, wie es der Hinweis sagt.
            $post['category'] = '';
        }
        $change = EntryEditorService::getInstance()->clean($post, $controls === [], $accepted);
        if ($change['error'] !== null) {
            return ['success' => false, 'error' => $change['error']];
        }
        $custom = CustomFieldService::getInstance();
        $stored = isset($row[CustomFieldService::COLUMN]) ? (string) $row[CustomFieldService::COLUMN] : null;
        $json = array_key_exists(CustomFieldService::COLUMN, $change['values']) ? $change['values'][CustomFieldService::COLUMN] : $stored;
        $cleaned = array_map(strval(...), array_intersect_key($change['values'], $current));

        return new DraftChange($key, array_replace($current, $cleaned, self::dateFields($change['dates']['expires_at'] ?? null, $change['dates']['review_due_at'] ?? null), [
            CustomFieldService::FIELD_VALUES => $custom->valuesWithBlanks($this->customFieldType(), $json, self::customFields($post) + self::customFields($accepted) + $custom->formValues($stored)),
        ]), (object) ($change + ['post' => $post, 'json' => $json]));
    }

    public function previewRow(DraftKey $key, array $fields, string $locale = 'de'): ?array
    {
        return null;
    }

    public function canEdit(array $row, int $userId, ?\Closure $can = null): bool
    {
        // Der Bereich verlangt neben dem Recht ein Administratorkonto.
        return $userId > 0 && ($can !== null ? $can(self::CAPABILITY) : Auth::instance()->isAdmin() && Auth::instance()->hasCapability(self::CAPABILITY));
    }

    public function canPublish(array $row, int $userId, ?\Closure $can = null): bool
    {
        return $this->canEdit($row, $userId, $can)
            && (($row['status'] ?? '') !== ContentStatus::PUBLISHED || $this->gate->mayChangePublished('', $userId, 0, $can, self::CAPABILITY));
    }

    public function check(DraftChange $change): ?array
    {
        $entry = (array) $change->save;
        if (empty($entry['values']['is_active'])) {
            return null;
        }
        $error = CustomFieldService::getInstance()->applyInput($this->customFieldType(), $entry['post'], $entry['json'], true)['error']
            ?? ContentExpiryService::instance()->publishError(ContentStatus::PUBLISHED, $entry['dates']['expires_at'] ?? '');

        return $error !== null ? ['success' => false, 'error' => $error] : null;
    }

    public function prepare(DraftChange $change, \Closure $moved): ?array
    {
        EntryEditorService::getInstance()->prepare((array) $change->save);

        return null;
    }

    public function apply(DraftChange $change): void
    {
        $this->whileUnchanged('kb_entries', $change, static function () use ($change): void {
            EntryEditorService::getInstance()->apply((array) $change->save);
        });
    }

    public function announce(DraftChange $change): array
    {
        $entry = (array) $change->save;
        EntryEditorService::getInstance()->announce($entry);

        return EntryEditorService::answer($entry);
    }

    public function resume(DraftKey $key, array $fields, array $base, int $userId): ?DraftChange
    {
        $row = $this->row($key);

        return $row !== null ? new DraftChange($key, $fields, (object) ['id' => $key->id, 'values' => ['slug' => (string) $row['slug']], 'created' => false]) : null;
    }

    public function editUrl(DraftKey $key): string
    {
        return '/admin/knowledgebase?section=edit&id=' . $key->id;
    }
}
