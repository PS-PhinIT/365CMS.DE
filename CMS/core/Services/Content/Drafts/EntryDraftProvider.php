<?php
/**
 * Arbeitsfassungen von Einträgen eigener Inhaltstypen (4.5.0) über die Phasen von `ContentEntryService`. Welche Felder es gibt und wer sie
 * bearbeiten darf, hängt vom Inhaltstyp ab; `forKey()` ermittelt ihn aus dem Eintrag.
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

use CMS\Auth;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\Content\Types\ContentTypeDefinition;
use CMS\Services\ContentMediaPlacementService;

if (!defined('ABSPATH')) {
    exit;
}

final class EntryDraftProvider extends AbstractDraftProvider
{
    protected const TEMP_FOLDER = 'pages/temp/';
    protected const MEDIA_FIELDS = ['featured_image', 'featured_image_temp_path'];

    private const IMAGE = ['featured_image', 'featured_image_temp_path'];
    private const CONTROLS = ['status', 'published_date', 'published_time'];

    private ?ContentTypeDefinition $definition = null;

    public function type(): string
    {
        return 'content_entry';
    }

    public function forKey(DraftKey $key): DraftProvider
    {
        $provider = clone $this;
        $provider->definition = ContentEntryRepository::getInstance()->knownTypeOf($key->id);

        return $provider;
    }

    /** Für einen neuen Eintrag, den es noch nicht gibt (4.6.1). */
    public function forType(ContentTypeDefinition $type): self
    {
        $provider = clone $this;
        $provider->definition = $type;

        return $provider;
    }

    protected function customFieldType(): string
    {
        return $this->definition->key ?? '';
    }

    /** Bilder der Einträge liegen bei denen der Seiten. */
    protected function mediaType(): string
    {
        return 'page';
    }

    public function workflowType(array $row): string
    {
        return $this->customFieldType();
    }

    public function fields(): array
    {
        $names = array_keys($this->definition !== null ? ContentEntryService::fields($this->definition) : ContentEntryService::FIELDS);
        $image = in_array('featured_image', $names, true) ? ['featured_image_temp_path'] : [];

        // Beide Sprachen stehen in einem Formular und werden zusammen gespeichert; nur die englischen SEO-Angaben fehlen darin.
        return EnglishSeo::withField(['de' => [], 'en' => [], 'shared' => [...array_values(array_diff($names, [CustomFieldService::COLUMN])), ...$image, ...ContentFormFields::CUSTOM]]);
    }

    public function units(): array
    {
        return ($this->definition?->hasImage === false ? [] : ['featured_image' => self::IMAGE]) + ['custom_fields' => ContentFormFields::CUSTOM];
    }

    public function documents(): array
    {
        return $this->definition?->hasContent === false ? [] : parent::documents();
    }

    public function dates(): array
    {
        return [];
    }

    public function comparable(string $field, mixed $value): mixed
    {
        return in_array($field, parent::documents(), true) ? $this->document($value) : parent::comparable($field, $value);
    }

    public function formFields(array $post): array
    {
        return $this->submittedFields($post, $this->fields()['shared']);
    }

    public function controls(array $row): array
    {
        [$date, $time] = ContentFormFields::splitDateTime($row['published_at'] ?? null);

        return ['status' => (string) ($row['status'] ?? ''), 'published_date' => $date, 'published_time' => $time];
    }

    public function controlUnits(): array
    {
        return ['status' => ['fields' => ['status'], 'clearable' => false], 'publish_date' => ['fields' => ['published_date', 'published_time'], 'clearable' => true]];
    }

    public function controlActions(): array
    {
        return ['publish_intent'];
    }

    public function row(DraftKey $key): ?array
    {
        return $this->definition !== null && $key->locale === '' ? ContentEntryRepository::getInstance()->stored($this->definition, $key->id) : null;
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
        return $this->columnFields($row) + [EnglishSeo::FIELD => EnglishSeo::current($this->type(), $key->id)];
    }

    public function editorFields(DraftKey $key, ?array $row = null): ?array
    {
        $row ??= $this->row($key);

        return $row !== null ? $this->columnFields($row) : null;
    }

    /**
     * Feldwerte, die allein aus der Zeile feststehen; für eine leere Zeile die eines neuen Eintrags.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function columnFields(array $row): array
    {
        $fields = [];
        foreach ($this->fields()['shared'] as $field) {
            $fields[$field] = (string) ($row[$field] ?? '');
        }

        return [
            CustomFieldService::FIELD_PRESENT => '1',
            CustomFieldService::FIELD_VALUES => CustomFieldService::getInstance()->formValues(isset($row[CustomFieldService::COLUMN]) ? (string) $row[CustomFieldService::COLUMN] : null),
        ] + $fields;
    }

    public function rowVersion(DraftKey $key): string
    {
        return EnglishSeo::withVersion($this->formVersion($key), $this->type(), $key->id);
    }

    public function formVersion(DraftKey $key): string
    {
        $row = $this->row($key);

        return $row !== null ? ContentEntryService::version($row) : '';
    }

    public function versionOf(DraftKey $key, array $row): string
    {
        return ContentEntryService::version($row);
    }

    public function snapshot(DraftKey $key): array
    {
        $row = $this->row($key);
        $fields = $row !== null ? $this->rowFields($key, $row) ?? [] : [];

        return [EnglishSeo::withVersion($row !== null ? $this->versionOf($key, $row) : '', $this->type(), $key->id, $fields[EnglishSeo::FIELD] ?? null), $fields];
    }

    public function clean(DraftKey $key, array $fields, int $userId, array $accepted = [], bool $autosave = false, array $controls = []): DraftChange|array
    {
        $row = $this->row($key);
        if ($this->definition === null || $row === null) {
            return ['success' => false, 'error' => ContentDraftService::text('unavailable')];
        }
        $current = $this->rowFields($key, $row) ?? [];
        // Das direkte Speichern prüft Verweise auf temporäre Dateien nicht, verschiebt sie aber auch nicht. Deshalb gilt nur, was schon in
        // der Fassung steht, oder ein Feld, das dem Eintrag gleicht.
        $changed = array_filter($fields, fn (mixed $value, string $field): bool => !DraftFields::same($this, [$field], $fields, $current), ARRAY_FILTER_USE_BOTH);
        $error = $this->temporaryFileError($changed, [$accepted]);
        if ($error !== null) {
            return ['success' => false, 'error' => $error];
        }
        $post = array_replace($current, array_intersect_key($fields, $current));
        $status = array_intersect_key($controls, array_flip(self::CONTROLS)) + $this->controls($row);
        $change = ContentEntryService::getInstance()->clean($this->definition, $row, $post + $controls + $status, $userId, $controls === [], $accepted);
        if ($change['error'] !== null) {
            return ['success' => false, 'error' => $change['error']];
        }
        $seo = EnglishSeo::clean($this->type(), $key->id, $post[EnglishSeo::FIELD], $current[EnglishSeo::FIELD] ?? null);
        if (isset($seo['error'])) {
            return ['success' => false, 'error' => $seo['error']];
        }
        $files = ContentMediaPlacementService::getInstance();
        $change['relocate'] = array_intersect($files->temporaryFiles($post, $this->mediaType()), $files->temporaryFiles($current, $this->mediaType())) === [];

        return new DraftChange($key, $this->cleaned($change, $accepted) + [EnglishSeo::FIELD => $seo['value']], (object) $change);
    }

    /**
     * Feldwerte nach der Bereinigung.
     *
     * @param array<string, mixed> $change
     * @param array<string, mixed> $accepted
     * @return array<string, mixed>
     */
    private function cleaned(array $change, array $accepted): array
    {
        $fields = [];
        foreach ($this->fields()['shared'] as $field) {
            $fields[$field] = (string) ($change['values'][$field] ?? '');
        }
        $custom = CustomFieldService::getInstance();
        $stored = $change['existing'][CustomFieldService::COLUMN] ?? null;
        $temporary = $change['post']['featured_image_temp_path'] ?? '';

        return [
            CustomFieldService::FIELD_PRESENT => '1',
            CustomFieldService::FIELD_VALUES => $custom->valuesWithBlanks($this->customFieldType(), $change['values'][CustomFieldService::COLUMN], self::customFields($change['post']) + self::customFields($accepted) + $custom->formValues($stored)),
        ] + (array_key_exists('featured_image_temp_path', $fields) ? ['featured_image_temp_path' => is_string($temporary) ? ContentEntryService::image($temporary) : ''] : []) + $fields;
    }

    public function previewRow(DraftKey $key, array $fields, string $locale = 'de'): ?array
    {
        $row = $this->row($key);

        return $row !== null ? array_replace($row, array_intersect_key($fields, $row), [
            CustomFieldService::COLUMN => CustomFieldService::getInstance()->withValues($row[CustomFieldService::COLUMN] ?? null, self::customFields($fields)),
        ]) : null;
    }

    public function canEdit(array $row, int $userId, ?\Closure $can = null): bool
    {
        $can ??= static fn (string $right): bool => Auth::instance()->hasCapability($right);

        return $this->definition !== null && $userId > 0
            && ($can($this->definition->manageCapability()) || ((int) ($row['author_id'] ?? 0) === $userId && $can($this->definition->editCapability())))
            && FieldGuard::allows($userId, ContentRights::EDIT, RightsSubject::ofRow($this->definition->key, $row));
    }

    public function canPublish(array $row, int $userId, ?\Closure $can = null): bool
    {
        if (!$this->canEdit($row, $userId, $can) || !FieldGuard::allows($userId, ContentRights::PUBLISH, RightsSubject::ofRow((string) $this->definition?->key, $row))) {
            return false;
        }
        $author = (int) ($row['author_id'] ?? 0);
        // Geplant heißt freigegeben, aber noch nicht erschienen: Wie beim direkten Speichern verlangt eine Änderung dann das Freigaberecht.
        if (ContentEntryService::isScheduled($row) && !ContentWorkflow::instance()->canPublish($this->workflowType($row), $userId, $author, $can)) {
            return false;
        }

        return !ContentStatus::isPublishing((string) ($row['status'] ?? '')) || $this->gate->mayChangePublished($this->workflowType($row), $userId, $author, $can);
    }

    public function check(DraftChange $change): ?array
    {
        $entry = (array) $change->save;
        if ($this->definition === null || (string) $entry['values']['status'] === ContentStatus::DRAFT) {
            return null;
        }
        $error = CustomFieldService::getInstance()->applyInput($this->definition->key, $entry['post'], $entry['values'][CustomFieldService::COLUMN], true)['error'];

        return $error !== null ? ['success' => false, 'error' => $error] : null;
    }

    public function prepare(DraftChange $change, \Closure $moved): ?array
    {
        $this->proceed($change, ContentEntryService::getInstance()->prepare($this->requireType(), (array) $change->save, static fn (array $media) => $moved($media + ['featured_image_temp_path' => ''])));

        return null;
    }

    public function apply(DraftChange $change): void
    {
        $this->whileUnchanged('content_entries', $change, function () use ($change): void {
            $this->proceed($change, ContentEntryService::getInstance()->apply($this->requireType(), (array) $change->save));
            EnglishSeo::apply($this->type(), $change->key->id, $change->fields[EnglishSeo::FIELD] ?? null);
        });
    }

    public function announce(DraftChange $change): array
    {
        $entry = (array) $change->save;

        $answer = ContentEntryService::answer($entry, ContentEntryService::getInstance()->announce($this->requireType(), $entry));

        return $change->savedMessage !== '' ? ['message' => $change->savedMessage] + $answer : $answer;
    }

    public function resume(DraftKey $key, array $fields, array $base, int $userId): ?DraftChange
    {
        $row = $this->row($key);
        if ($row === null) {
            return null;
        }
        // Bekanntgegeben wird, was in der Zeile steht. Die alten Adressen braucht die Weiterleitung.
        $columns = array_flip([...array_keys(ContentEntryService::FIELDS), 'status', 'published_at']);

        return new DraftChange($key, $fields, (object) [
            'id' => $key->id, 'existing' => ['slug' => (string) ($base['slug'] ?? ''), DraftFields::english('slug') => (string) ($base[DraftFields::english('slug')] ?? '')] + $row,
            'values' => array_intersect_key($row, $columns), 'post' => $fields, 'user_id' => $userId, 'downgraded' => false,
        ]);
    }

    public function editUrl(DraftKey $key): string
    {
        return ContentWorkflow::editUrl($this->customFieldType(), $key->id);
    }

    /** @param array<string, mixed> $entry nächster Stand des Vorgangs aus `ContentEntryService` */
    private function proceed(DraftChange $change, array $entry): void
    {
        foreach ($entry as $name => $value) {
            $change->save->{$name} = $value;
        }
    }

    private function requireType(): ContentTypeDefinition
    {
        return $this->definition ?? throw new \LogicException('Ohne Inhaltstyp lässt sich der Eintrag nicht speichern.');
    }
}
