<?php
/**
 * Arbeitsfassungen von Beiträgen (4.5.0): Prüfen, Vorbereiten, Schreiben und Bekanntgeben über die Phasen von `PostsModule`, damit
 * Veröffentlichen und direktes Speichern dasselbe tun.
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

use CMS\Auth;
use CMS\Database;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentExpiryService;
use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\ContentSave;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\PostTags;
use CMS\Services\Content\SponsoredContentService;
use CMS\Services\ContentEditPermission;
use CMS\Services\ContentMediaPlacementService;
use CMS\Services\EditorialCalendarService;
use CMS\Services\FeatureHooks\SponsoredContentHooks;
use CMS\Services\SEO\SeoSchemaRenderer;
use CMS\Services\SEOService;

if (!defined('ABSPATH')) {
    exit;
}

final class PostDraftProvider implements DraftProvider
{
    private const TYPE = 'post';

    /** Ordner für noch nicht zugeordnete Beitragsbilder; hochladen darf dort nur die Verwaltung (EditorJsMediaPolicy). */
    private const TEMP_FOLDER = 'articles/temp/';
    /** Felder, in denen eine Datei stehen kann; reiner Text wie der Titel nennt höchstens einen Pfad. */
    private const MEDIA_FIELDS = ['content', 'featured_image', 'featured_image_temp_path', 'og_image', 'twitter_image', 'post_meta', CustomFieldService::FIELD_VALUES];

    private const CONTENT_UPDATED = ['content_updated_date', 'content_updated_time'];
    private const EXPIRES = ['expires_date', 'expires_time'];
    private const SPONSORED = [
        SponsoredContentService::FIELD_PRESENT, SponsoredContentService::FIELD_ENABLED, SponsoredContentService::FIELD_LABEL,
        SponsoredContentService::FIELD_SPONSOR_NAME, SponsoredContentService::FIELD_SPONSOR_URL, SponsoredContentService::FIELD_DISCLOSURE,
    ];

    private readonly PublishGate $gate;
    /** @var \Closure(): bool */
    private readonly \Closure $mayUpload;
    private ?\PostsModule $module = null;
    /** @var array<string, string> gespeicherte Vorlage => Vorlage, die dafür gilt */
    private array $templates = [];

    /** @param (\Closure(): bool)|null $mayUpload Darf das handelnde Konto Beitragsbilder hochladen? */
    public function __construct(private readonly Database $db, ?PublishGate $gate = null, ?\Closure $mayUpload = null)
    {
        $this->gate = $gate ?? PublishGate::instance();
        $this->mayUpload = $mayUpload ?? static fn (): bool => Auth::instance()->isAdmin();
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function workflowType(array $row): string
    {
        return ContentWorkflow::TYPE_POST;
    }

    public function fields(): array
    {
        $this->module();

        return \PostsModule::FIELDS;
    }

    public function units(): array
    {
        return [
            'content_updated' => self::CONTENT_UPDATED,
            'expires' => self::EXPIRES,
            'categories' => ['category_id', 'additional_category_ids'],
            'template' => ['post_template', 'post_meta'],
            'featured_image' => ['featured_image', 'featured_image_temp_path'],
            'sponsored' => self::SPONSORED,
            'custom_fields' => ContentFormFields::CUSTOM,
        ];
    }

    public function dates(): array
    {
        return ['content_updated_date' => 'content_updated_time', 'expires_date' => 'expires_time', 'review_due_date' => null];
    }

    public function comparable(string $field, mixed $value): mixed
    {
        return match ($field) {
            // Kennzeichen des Formulars, keine Inhalte.
            SEOService::FORM_COMPLETE_FIELD, SponsoredContentService::FIELD_PRESENT, CustomFieldService::FIELD_PRESENT => '',
            CustomFieldService::FIELD_VALUES => DraftFields::comparable(CustomFieldService::getInstance()->comparable(self::TYPE, is_array($value) ? $value : [])),
            'post_template' => $this->templates[$template = is_scalar($value) ? (string) $value : ''] ??= $this->module()->effectiveTemplate($template),
            // Das Eingabefeld ist einzeilig; ein Umbruch aus einem Import geht schon im Browser verloren.
            'title', DraftFields::english('title') => trim((string) preg_replace('/\s+/u', ' ', is_scalar($value) ? (string) $value : '')),
            'category_id' => (string) max(0, (int) (is_scalar($value) ? $value : 0)),
            'additional_category_ids' => self::sorted(array_filter(array_map(static fn (mixed $id): int => is_scalar($id) ? (int) $id : 0, is_array($value) ? $value : []), static fn (int $id): bool => $id > 0)),
            'tags' => self::sorted(array_filter(array_map(trim(...), explode(',', is_array($value) ? implode(',', array_filter($value, is_scalar(...))) : (string) $value)), static fn (string $tag): bool => $tag !== '')),
            'robots_index', 'robots_follow', SponsoredContentService::FIELD_ENABLED => empty($value) ? '0' : '1',
            // Nichts gespeichert heißt Standard; das Formular schickt ihn ausgeschrieben.
            'schema_type' => SeoSchemaRenderer::effectiveTypeFor(is_scalar($value) ? (string) $value : '', self::TYPE),
            'sitemap_changefreq' => DraftFields::comparable($value) ?: 'monthly',
            'twitter_card' => DraftFields::comparable($value) ?: 'summary_large_image',
            default => DraftFields::comparable($value),
        };
    }

    public function describe(string $unit, array $values, ?array $before = null): string
    {
        $text = static fn (string $field): string => is_scalar($values[$field] ?? null) ? trim((string) $values[$field]) : '';
        switch ($unit) {
            case 'categories':
                $ids = self::categoryIds($values);
                $names = $this->categoryNames($ids);

                return implode(', ', array_map(static fn (int $id): string => $names[$id] ?? ContentDraftService::text('category_missing', $id), $ids));
            case 'content_updated':
            case 'expires':
                $moment = strtotime(implode(' ', array_map($text, $unit === 'expires' ? self::EXPIRES : self::CONTENT_UPDATED)));

                return $text($unit . '_date') !== '' && $moment !== false ? date('d.m.Y H:i', $moment) : '';
            case 'review_due_date':
                return $text($unit) !== '' && strtotime($text($unit)) !== false ? date('d.m.Y', (int) strtotime($text($unit))) : '';
            case 'sponsored':
                return $text(SponsoredContentService::FIELD_ENABLED) === '1'
                    ? implode("\n", array_filter(array_map($text, [SponsoredContentService::FIELD_LABEL, SponsoredContentService::FIELD_SPONSOR_NAME, SponsoredContentService::FIELD_SPONSOR_URL, SponsoredContentService::FIELD_DISCLOSURE])))
                    : '';
            case 'custom_fields':
                $custom = CustomFieldService::getInstance();
                $lines = array_map(static fn (array $field): string => $field['label'] . ': ' . $field['text'], $custom->describe($custom->applyInput(self::TYPE, $values, null, false, true)['json']));
                $hidden = static fn (array $fields): array => $custom->comparable(self::TYPE, $custom->hiddenValues(self::TYPE, self::customFields($fields)));
                if ($before !== null && DraftFields::comparable($hidden($values)) !== DraftFields::comparable($hidden($before))) {
                    $lines[] = ContentDraftService::text('hidden_fields');
                }

                return implode("\n", $lines);
            case 'robots_index':
            case 'robots_follow':
                return ContentDraftService::text($text($unit) === '1' ? 'yes' : 'no');
            default:
                return DraftFields::readable($values);
        }
    }

    public function notes(array $fields): array
    {
        $ids = self::categoryIds($fields);
        $missing = array_diff($ids, array_keys($this->categoryNames($ids)));
        $tags = array_column(PostTags::parse(is_array($fields['tags'] ?? null) ? $fields['tags'] : (string) ($fields['tags'] ?? '')), 'name');
        $new = array_diff($tags, array_map(strval(...), array_keys(PostTags::find($this->db, $tags))));

        return array_values(array_filter([
            $missing !== [] ? ContentDraftService::text('note_categories', implode(', ', $missing)) : '',
            $new !== [] ? ContentDraftService::text('note_tags', implode(', ', $new)) : '',
        ]));
    }

    /**
     * @param array<string, mixed> $fields
     * @return list<int>
     */
    private static function categoryIds(array $fields): array
    {
        $ids = [$fields['category_id'] ?? 0, ...(is_array($fields['additional_category_ids'] ?? null) ? $fields['additional_category_ids'] : [])];

        return array_values(array_unique(array_filter(array_map(static fn (mixed $id): int => is_scalar($id) ? (int) $id : 0, $ids), static fn (int $id): bool => $id > 0)));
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

    public function formFields(array $post): array
    {
        $fields = $this->module()->formFields($post);
        if (is_array($fields[CustomFieldService::FIELD_VALUES] ?? null)) {
            $fields[CustomFieldService::FIELD_VALUES] = CustomFieldService::getInstance()->permittedInput(self::TYPE, $fields[CustomFieldService::FIELD_VALUES]);
        }

        return $fields;
    }

    public function completeInput(array $input, array $current): array
    {
        $field = CustomFieldService::FIELD_VALUES;
        if (is_array($input[$field] ?? null) && is_array($current[$field] ?? null)) {
            $input[$field] += $current[$field];
        }

        return $input;
    }

    public function carryOver(array $draft, array $base, array $published): array
    {
        [$own, $before, $now] = array_map(self::customFields(...), [$draft, $base, $published]);
        [$ownKey, $beforeKey, $nowKey] = array_map(fn (array $values): array => $this->comparable(CustomFieldService::FIELD_VALUES, $values), [$own, $before, $now]);
        foreach (array_keys($before + $now + $own) as $key) {
            if (($ownKey[$key] ?? null) !== ($beforeKey[$key] ?? null) || ($nowKey[$key] ?? null) === ($beforeKey[$key] ?? null)) {
                continue;
            }
            unset($own[$key], $before[$key]);
            if (array_key_exists($key, $now)) {
                $own[$key] = $before[$key] = $now[$key];
            }
        }

        return [[CustomFieldService::FIELD_VALUES => $own] + $draft, [CustomFieldService::FIELD_VALUES => $before] + $base];
    }

    public function controls(array $row): array
    {
        [$date, $time] = ContentFormFields::splitDateTime($row['published_at'] ?? null);
        $planned = EditorialCalendarService::getInstance()->getPlannedAtFieldValues($row);

        return ['status' => (string) ($row['status'] ?? ''), 'publish_date' => $date, 'publish_time' => $time, 'planned_date' => (string) $planned['date'], 'planned_time' => (string) $planned['time']];
    }

    public function row(DraftKey $key): ?array
    {
        $row = $key->locale === '' ? $this->db->get_row("SELECT * FROM {$this->db->getPrefix()}posts WHERE id = ? LIMIT 1", [$key->id]) : null;

        return $row !== null ? (array) $row : null;
    }

    public function supports(DraftKey $key, array $row): bool
    {
        return $key->locale === '' && ContentStatus::isPublishing((string) ($row['status'] ?? ''));
    }

    public function currentFields(DraftKey $key): ?array
    {
        SEOService::getInstance()->forgetContentMeta(self::TYPE, $key->id);

        return $this->module()->currentFields($key->id);
    }

    public function currentVersion(DraftKey $key): string
    {
        $fields = $this->currentFields($key);

        return $fields !== null ? DraftFields::version($this, $fields) : '';
    }

    public function rowVersion(DraftKey $key): string
    {
        return EditLockService::getInstance()->version(self::TYPE, $key->id);
    }

    public function clean(DraftKey $key, array $fields, int $userId, array $accepted = [], bool $autosave = false, array $controls = []): DraftChange|array
    {
        $current = $this->currentFields($key) ?? [];
        $error = $this->temporaryFileError($fields, [$accepted, $current]);
        if ($error !== null) {
            return ['success' => false, 'error' => $error];
        }
        $result = $this->module()->checkFields($key->id, $fields, $userId, $autosave, $controls, self::customFields($accepted));
        if (!$result['success']) {
            return $result;
        }
        $save = $result['save'];
        $cleaned = $result['fields'];
        // SEO-Angaben und Termine kommen aus der Prüfung wie eingegeben zurück; gespeichert wird, was auch in der Zeile stünde.
        foreach (array_intersect_key(SEOService::getInstance()->cleanValues(self::TYPE, $cleaned), array_flip(ContentFormFields::SEO)) as $field => $value) {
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
        return $userId > 0 && ContentEditPermission::canEdit(self::TYPE, (int) ($row['author_id'] ?? 0), $userId, $can ?? static fn (string $right): bool => Auth::instance()->hasCapability($right));
    }

    public function canPublish(array $row, int $userId, ?\Closure $can = null): bool
    {
        // Ist der Beitrag inzwischen kein öffentlicher mehr, etwa nach Ablauf, wird nichts öffentlich.
        return $this->canEdit($row, $userId, $can)
            && (!ContentStatus::isPublishing((string) ($row['status'] ?? '')) || $this->gate->mayChangePublished(ContentWorkflow::TYPE_POST, $userId, (int) ($row['author_id'] ?? 0), $can));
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
        Transaction::run($this->db, function () use ($change): void {
            // Zuerst sperren, dann lesen: So sieht der Vergleich, was ein anderer Prozess eben gespeichert hat.
            $this->db->get_var("SELECT id FROM {$this->db->getPrefix()}posts WHERE id = ? FOR UPDATE", [$change->key->id]);
            if ($change->rowVersion !== '' && $this->rowVersion($change->key) !== $change->rowVersion) {
                throw new StaleContentException('Der Beitrag wurde inzwischen geändert.');
            }
            $save = self::save($change);
            $this->module()->applySave($save);
            // Ablauf und Wiedervorlage schreibt sonst erst der Speicher-Hook nach dem Commit; ein Abbruch dazwischen ließe sie verfallen.
            $review = ContentExpiryService::normalizeInput((string) ($save->post['review_due_date'] ?? ''), '', '')['value'];
            ContentExpiryService::instance()->saveDates(self::TYPE, $change->key->id, $save->expiresAt ?: null, $review);
        });
    }

    public function announce(DraftChange $change): array
    {
        return $this->module()->announceSave(self::save($change));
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
        $save->publishedAt = $row['published_at'] !== null ? (string) $row['published_at'] : null;
        $save->existing = (object) (['slug' => (string) ($base['slug'] ?? ''), DraftFields::english('slug') => (string) ($base[DraftFields::english('slug')] ?? '')] + $row);

        $sponsored = SponsoredContentService::getInstance();
        SponsoredContentHooks::recordChange($key->id, $sponsored->normalizeInput($base)['value'], $sponsored->normalizeInput($fields)['value'], $userId);

        return new DraftChange($key, $fields, $save);
    }

    public function editUrl(DraftKey $key): string
    {
        return ContentWorkflow::editUrl(ContentWorkflow::TYPE_POST, $key->id);
    }

    /**
     * Neue Verweise auf temporäre Dateien verlangen das Recht, dort hochzuladen; sonst ließe sich eine fremde Datei in den eigenen Beitrag
     * ziehen. Was schon in der Fassung oder im Beitrag steht, wurde beim Eintragen geprüft.
     *
     * @param array<string, mixed> $fields
     * @param list<array<string, mixed>> $known
     */
    private function temporaryFileError(array $fields, array $known): ?string
    {
        $files = ContentMediaPlacementService::getInstance();
        $media = array_flip([...self::MEDIA_FIELDS, DraftFields::english('content')]);
        $known = array_map(static fn (array $values): array => array_intersect_key($values, $media), $known);
        foreach (array_diff($files->temporaryFiles(array_intersect_key($fields, $media), self::TYPE), $files->temporaryFiles($known, self::TYPE)) as $path) {
            if (!str_starts_with($path, self::TEMP_FOLDER) || !($this->mayUpload)()) {
                return ContentDraftService::text('temp_forbidden');
            }
        }

        return null;
    }

    /**
     * @param array<int, int|string> $values
     * @return list<int|string>
     */
    private static function sorted(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function customFields(array $fields): array
    {
        return is_array($fields[CustomFieldService::FIELD_VALUES] ?? null) ? $fields[CustomFieldService::FIELD_VALUES] : [];
    }

    private static function save(DraftChange $change): ContentSave
    {
        return $change->save instanceof ContentSave ? $change->save : throw new \LogicException('Der Vorgang gehört nicht zu einem Beitrag.');
    }

    /** Das Modul liegt bei der Verwaltung; außerhalb davon (Cron, API) lädt es niemand sonst. */
    private function module(): \PostsModule
    {
        if ($this->module === null) {
            require_once ABSPATH . 'admin/modules/posts/PostsModule.php';
            $this->module = new \PostsModule();
        }

        return $this->module;
    }
}
