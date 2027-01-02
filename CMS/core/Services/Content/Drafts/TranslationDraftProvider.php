<?php
/**
 * Arbeitsfassungen weiterer Sprachfassungen (4.5.0): Titel, Slug, Kurztext, Text und SEO-Angaben einer Zeile aus `content_translations`, für
 * alle Typen aus `TranslationRepository::TYPES`. Prüfen, Schreiben und Bekanntgeben sind die Phasen von TranslationEditorService, damit
 * Veröffentlichen und direktes Speichern dasselbe tun.
 *
 * Deutsch und Englisch mit eigenen Inhaltsspalten gehören zur Arbeitsfassung des Inhalts (EditorDraftProvider).
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

use CMS\Database;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\Translation\FeatureTranslation;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\Knowledgebase\Support\ContentSections;
use CMS\Services\TranslationStatusService;

if (!defined('ABSPATH')) {
    exit;
}

final class TranslationDraftProvider extends AbstractDraftProvider
{
    protected const MEDIA_FIELDS = ['og_image', 'twitter_image'];

    private const TEXTS = ['title', 'slug', 'excerpt'];
    /** Die Wissensdatenbank hat statt eines Inhalts mehrere Bereiche mit je einem Editor. */
    public const SECTION = 'section_';
    /** Stand der deutschen Fassung, zu dem eine geladene ältere Version gehört; leer: Es gilt der heutige. Im Formular steht das Feld nicht. */
    public const SOURCE = 'source_state';
    /** Bis 4.4.5 nannten Versionen den Stand nicht. */
    public const SOURCE_UNKNOWN = 'unknown';

    private readonly TranslationEditorService $editor;
    private readonly TranslationRepository $repository;

    public function __construct(Database $db, private readonly DraftKey $key, ?PublishGate $gate = null, ?\Closure $mayUpload = null)
    {
        parent::__construct($db, $gate, $mayUpload);
        $this->editor = TranslationEditorService::getInstance();
        $this->repository = TranslationRepository::getInstance();
    }

    public function type(): string
    {
        return $this->key->type;
    }

    public function forKey(DraftKey $key): DraftProvider
    {
        return $key == $this->key ? $this : new self($this->db, $key, $this->gate);
    }

    public function workflowType(array $row): string
    {
        return match ($this->key->type) {
            'post', 'page' => $this->key->type,
            'content_entry' => (isset($row['entity']['content_type_id']) ? ContentTypeRepository::getInstance()->find((int) $row['entity']['content_type_id']) : ContentEntryRepository::getInstance()->typeOf($this->key->id))?->key ?? '',
            default => '',
        };
    }

    // ── Felder ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function fields(): array
    {
        return ['de' => [], 'en' => [], 'shared' => [...self::names($this->key->type), self::SOURCE]];
    }

    /** @return list<string> */
    private static function names(string $type): array
    {
        return [...self::TEXTS, ...self::documentFields($type), ...array_keys(FeatureTranslation::metaFields($type))];
    }

    /**
     * Feldwerte einer früheren Version für die Arbeitsfassung, ohne Adresse. Passt sie zu einem älteren deutschen Text, merkt sich die
     * Fassung dessen Stand; ihre Veröffentlichung gilt dann wie beim Wiederherstellen als veraltet.
     *
     * @param array<string, mixed> $version aus `TranslationRepository::revision()`
     * @param array<string, mixed>|null $row gespeicherte Sprachfassung
     * @param array<string, mixed>|null $entity deutscher Inhalt
     * @return array<string, string>
     */
    public static function fromRevision(string $type, array $version, ?array $row = null, ?array $entity = null): array
    {
        $fields = array_diff_key(self::fromSnapshot($type, $version), ['slug' => 1]);
        $source = (string) ($version['source_version'] ?? '');
        $isStored = $row !== null && array_intersect_key(self::fromSnapshot($type, TranslationEditorService::snapshot($row)), $fields) === $fields;

        return $fields + [self::SOURCE => $entity === null || $isStored || TranslationStatusService::matchesSource($source, $entity) ? '' : ($source ?: self::SOURCE_UNKNOWN)];
    }

    /** @return list<string> */
    private static function documentFields(string $type): array
    {
        return $type === FeatureTranslation::KB_ENTRY ? array_map(static fn (string $column): string => self::SECTION . $column, ContentSections::columns()) : ['content'];
    }

    public function units(): array
    {
        return [];
    }

    public function accompanying(): array
    {
        // Steht wieder der veröffentlichte Text da, gilt auch wieder, wozu er gehört.
        return [self::SOURCE];
    }

    public function describe(string $unit, array $values, ?array $before = null): string
    {
        return $unit === self::SOURCE ? ContentDraftService::text(($values[$unit] ?? '') === '' ? 'source_current' : 'source_older') : parent::describe($unit, $values, $before);
    }

    public function notes(array $fields): array
    {
        return ($fields[self::SOURCE] ?? '') === '' ? [] : [ContentDraftService::text('note_source')];
    }

    public function dates(): array
    {
        return [];
    }

    public function documents(): array
    {
        return self::documentFields($this->key->type);
    }

    public function controlUnits(): array
    {
        return ['status' => ['fields' => ['status'], 'clearable' => false]];
    }

    public function controlActions(): array
    {
        return [];
    }

    public function controls(array $row): array
    {
        return ['status' => (string) ($row['status'] ?? '')];
    }

    /**
     * Feldwerte aus einem Stand, wie ihn `TranslationEditorService::snapshot()` und eine Version nennen.
     *
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    public static function fromSnapshot(string $type, array $values): array
    {
        $text = static fn (mixed $value): string => is_scalar($value) ? (string) $value : '';
        $content = $text($values['content'] ?? '');
        $documents = $type === FeatureTranslation::KB_ENTRY ? array_values(FeatureTranslation::split($content)) : [$content];
        $meta = is_array($values['meta'] ?? null) ? $values['meta'] : [];
        $fields = [];
        foreach (self::TEXTS as $field) {
            $fields[$field] = $text($values[$field] ?? '');
        }
        $fields += array_combine(self::documentFields($type), array_map(strval(...), $documents));
        foreach (array_keys(FeatureTranslation::metaFields($type)) as $field) {
            $fields[$field] = $text($meta[$field] ?? '');
        }

        return $fields;
    }

    /**
     * Gegenstück zu `fromSnapshot()`: Eingabe für TranslationEditorService.
     *
     * @param array<string, mixed> $fields fehlende Felder zählen als leer
     * @return array{title: string, slug: string, excerpt: string, content: string, meta: array<string, string>}
     */
    public static function toInput(string $type, array $fields): array
    {
        $text = static fn (string $field): string => is_string($fields[$field] ?? null) ? $fields[$field] : '';
        $meta = array_keys(FeatureTranslation::metaFields($type));

        return [
            'title' => $text('title'), 'slug' => $text('slug'), 'excerpt' => $text('excerpt'),
            'content' => $type === FeatureTranslation::KB_ENTRY
                ? FeatureTranslation::join(array_combine(ContentSections::columns(), array_map($text, self::documentFields($type))))
                : $text('content'),
            'meta' => array_combine($meta, array_map($text, $meta)),
        ];
    }

    /**
     * Felder aus dem abgeschickten Formular. SEO-Angaben stehen dort unter `meta[…]`; ein Feld mit eigenem Namen geht vor, so gibt
     * `DraftEditor` Werte weiter.
     *
     * @param array<string, mixed> $post
     * @return array<string, string> nur, was das Formular enthält
     */
    public static function fromForm(string $type, array $post): array
    {
        $post += is_array($post['meta'] ?? null) ? array_intersect_key($post['meta'], FeatureTranslation::metaFields($type)) : [];
        if ($type === FeatureTranslation::KB_ENTRY && is_string($post['content'] ?? null)) {
            // Ein verbundenes Dokument, wie es die Datei-Übersetzung liefert
            $post += array_combine(self::documentFields($type), array_values(FeatureTranslation::split($post['content'])));
        }
        $fields = array_filter(array_intersect_key($post, array_flip(self::names($type))), is_string(...));
        foreach (array_intersect(self::documentFields($type), array_keys($fields)) as $field) {
            $fields[$field] = ContentFormFields::untouchedContent($post, $field) ?? $fields[$field];
        }

        return $fields;
    }

    public function formFields(array $post): array
    {
        return self::fromForm($this->key->type, $post);
    }

    // ── Lesen ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function row(DraftKey $key): ?array
    {
        $row = TranslationRepository::storesLocale($key->type, $key->locale) ? $this->repository->find($key->type, $key->id, $key->locale) : null;
        $entity = $row !== null ? $this->editor->entity($key->type, $key->id) : null;

        return $row !== null && $entity !== null ? ['entity' => $entity, 'audience' => self::audience($row, $entity)] + $row : null;
    }

    /**
     * Sichtbar ist eine Fassung nur, solange es auch der Inhalt ist.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $entity
     */
    private static function audience(array $row, array $entity): string
    {
        $publishedAt = strtotime((string) ($entity['published_at'] ?? ''));

        return match (true) {
            $row['status'] !== TranslationRepository::PUBLISHED => 'none',
            \cms_post_is_publicly_visible($entity) => 'public',
            ($entity['status'] ?? '') === 'published' && $publishedAt !== false && $publishedAt > time() => 'scheduled',
            default => 'private',
        };
    }

    public function supports(DraftKey $key, array $row): bool
    {
        return ($row['status'] ?? '') === TranslationRepository::PUBLISHED && ($row['entity']['status'] ?? '') !== 'trash';
    }

    public function currentFields(DraftKey $key): ?array
    {
        $row = $this->repository->find($key->type, $key->id, $key->locale);

        return $row !== null ? $this->rowFields($key, $row) : null;
    }

    public function rowFields(DraftKey $key, array $row): ?array
    {
        return self::fromSnapshot($key->type, TranslationEditorService::snapshot($row)) + [self::SOURCE => ''];
    }

    public function rowVersion(DraftKey $key): string
    {
        return TranslationEditorService::version($key->type, $key->locale, $this->repository->find($key->type, $key->id, $key->locale));
    }

    public function versionOf(DraftKey $key, array $row): string
    {
        return TranslationEditorService::version($key->type, $key->locale, $row);
    }

    public function snapshot(DraftKey $key): array
    {
        $row = $this->repository->find($key->type, $key->id, $key->locale);

        return [TranslationEditorService::version($key->type, $key->locale, $row), $row !== null ? $this->rowFields($key, $row) ?? [] : []];
    }

    public function previewRow(DraftKey $key, array $fields, string $locale = 'de'): ?array
    {
        $entity = $this->row($key)['entity'] ?? null;
        // Wissensdatenbank und Downloads haben keine Vorschau.
        if ($entity === null || !in_array($key->type, ['post', 'page', 'content_entry'], true)) {
            return null;
        }
        $input = self::toInput($key->type, $fields);
        // Wie `TranslationRepository::hydrate()`, das eine so vorbelegte Zeile nicht mehr anfasst.
        foreach (self::TEXTS as $field) {
            $entity[$field . '_' . $key->locale] = $input[$field];
        }
        $entity['content_' . $key->locale] = $input['content'];

        return ['_translation_' . $key->locale => 1, '_translation_meta' => $input['meta']] + array_replace($entity, array_intersect_key(['excerpt' => '', 'meta_title' => '', 'meta_description' => ''], $entity));
    }

    public function canEdit(array $row, int $userId, ?\Closure $can = null): bool
    {
        return $userId > 0 && TranslationEditorService::canEdit($this->key->type, $this->key->id, $can)
            && FieldGuard::allows($userId, ContentRights::EDIT, ContentDraftService::subject($this->key, $row), $this->key->locale);
    }

    public function canPublish(array $row, int $userId, ?\Closure $can = null): bool
    {
        // Wie beim direkten Speichern: Eine öffentliche Fassung ändert nur, wer veröffentlichen darf.
        return $this->canEdit($row, $userId, $can)
            && FieldGuard::allows($userId, ContentRights::PUBLISH, ContentDraftService::subject($this->key, $row), $this->key->locale)
            && (($row['status'] ?? '') !== TranslationRepository::PUBLISHED || $this->editor->canPublish($this->key->type, (array) ($row['entity'] ?? []), $userId, $can));
    }

    // ── Schreiben ───────────────────────────────────────────────────────────────────────────────────────────────

    public function clean(DraftKey $key, array $fields, int $userId, array $accepted = [], bool $autosave = false, array $controls = []): DraftChange|array
    {
        $current = $this->currentFields($key);
        if ($current === null) {
            return ['success' => false, 'error' => ContentDraftService::text('translation_missing')];
        }
        $error = $this->temporaryFileError($fields, [$accepted, $current]);
        if ($error !== null) {
            return ['success' => false, 'error' => $error];
        }
        $source = is_string($fields[self::SOURCE] ?? null) ? $fields[self::SOURCE] : '';
        $change = $this->editor->clean($key->type, $key->id, $key->locale, self::toInput($key->type, $fields), $userId, sourceVersion: match ($source) {
            '' => null,
            self::SOURCE_UNKNOWN => '',
            default => $source,
        }, fieldsOnly: true, draftContent: self::toInput($key->type, $accepted + $current)['content']);
        if ($change['error'] !== null) {
            return ['success' => false, 'error' => $change['error']];
        }
        if (($controls['status'] ?? '') !== '') {
            $change['values']['status'] = $controls['status'] === TranslationRepository::PUBLISHED ? TranslationRepository::PUBLISHED : TranslationRepository::DRAFT;
        }

        return new DraftChange($key, self::fromSnapshot($key->type, $change['values']) + [self::SOURCE => $source], new \ArrayObject($change));
    }

    public function check(DraftChange $change): ?array
    {
        $values = self::changeOf($change);
        if ($values['values']['status'] !== TranslationRepository::PUBLISHED) {
            return null;
        }
        // Bei einer veröffentlichten Fassung hat `canPublish()` das Recht schon geprüft; einreichen darf sie auch, wer es nicht hat.
        if (($values['existing']['status'] ?? '') !== TranslationRepository::PUBLISHED && !$this->editor->canPublish($change->key->type, $values['entity'], $values['user_id'], locale: $change->key->locale)) {
            return ['success' => false, 'error' => ContentDraftService::text('publish_forbidden')];
        }

        return $values['values']['content'] === '' && TranslationStatusService::hasBody((string) ($values['entity']['content'] ?? ''))
            ? ['success' => false, 'error' => TranslationEditorService::EMPTY_CONTENT]
            : null;
    }

    public function prepare(DraftChange $change, \Closure $moved): ?array
    {
        self::save($change)->exchangeArray($this->editor->prepare(self::changeOf($change)));

        return null;
    }

    public function apply(DraftChange $change): void
    {
        $key = $change->key;
        // Nicht `whileUnchanged()`: Die Zeile hat statt einer Nummer Typ, Inhalt und Sprache.
        Transaction::run($this->db, function () use ($change, $key): void {
            // Zuerst sperren, dann lesen: So sieht der Vergleich, was ein anderer Prozess eben gespeichert hat.
            $this->db->get_var(
                "SELECT id FROM {$this->db->getPrefix()}" . TranslationRepository::TABLE . ' WHERE site_id = ? AND entity_type = ? AND entity_id = ? AND locale = ? FOR UPDATE',
                [TranslationRepository::SITE_ID, $key->type, $key->id, $key->locale]
            );
            $row = $this->repository->find($key->type, $key->id, $key->locale);
            if ($row === null || ($change->rowVersion !== '' && TranslationEditorService::version($key->type, $key->locale, $row) !== $change->rowVersion)) {
                throw new StaleContentException('Die Sprachfassung wurde inzwischen geändert.');
            }
            self::save($change)->exchangeArray($this->editor->apply(['existing' => $row] + self::changeOf($change)));
        });
    }

    public function announce(DraftChange $change): array
    {
        $values = self::changeOf($change);
        $this->editor->announce($values);

        return ['success' => true, 'status' => $values['values']['status'], 'message' => $change->savedMessage ?: ContentDraftService::text('translation_saved')];
    }

    public function resume(DraftKey $key, array $fields, array $base, int $userId): ?DraftChange
    {
        $row = $this->row($key);
        if ($row === null) {
            return null;
        }
        // Bekanntgegeben wird, was in der Zeile steht. Die alte Adresse braucht die Weiterleitung.
        $path = fn (string $slug): string => $this->editor->path($key->type, $row['entity'], $key->locale, $slug);

        return new DraftChange($key, $fields, new \ArrayObject([
            'error' => null, 'type' => $key->type, 'id' => $key->id, 'locale' => $key->locale, 'entity' => $row['entity'],
            'existing' => array_diff_key($row, ['entity' => 1, 'audience' => 1]), 'values' => TranslationEditorService::snapshot($row), 'meta_only' => false, 'notice' => '',
            'old_path' => $path((string) ($base['slug'] ?? '')), 'path' => $path((string) ($row['slug'] ?? '')), 'user_id' => $userId,
        ]));
    }

    public function editUrl(DraftKey $key): string
    {
        return '/admin/translations?' . http_build_query(['action' => 'edit', 'type' => $key->type, 'id' => $key->id, 'locale' => $key->locale]);
    }

    /** @return \ArrayObject<string, mixed> */
    private static function save(DraftChange $change): \ArrayObject
    {
        return $change->save instanceof \ArrayObject ? $change->save : throw new \LogicException('Der Vorgang gehört nicht zu einer Sprachfassung.');
    }

    /** @return array<string, mixed> Vorgang aus `TranslationEditorService::clean()` */
    private static function changeOf(DraftChange $change): array
    {
        return self::save($change)->getArrayCopy();
    }
}
