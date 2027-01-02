<?php
/**
 * Gemeinsame Grundlage der Provider für Arbeitsfassungen (4.5.0): eigene Felder, Termine, SEO-Vorgaben, temporäre Dateien und die Angaben zu
 * Status und Terminen. Ein weiterer Inhaltstyp nennt seine Felder und führt die Phasen seines Moduls aus; siehe `DraftProvider`.
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

use CMS\Database;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\ContentMediaPlacementService;
use CMS\Services\EditorJs\EditorJsContentNormalizer;
use CMS\Services\Media\TemporaryUploads;
use CMS\Services\SEO\SeoSchemaRenderer;
use CMS\Services\SEOService;

if (!defined('ABSPATH')) {
    exit;
}

abstract class AbstractDraftProvider implements DraftProvider
{
    protected const CONTENT_UPDATED = ['content_updated_date', 'content_updated_time'];
    protected const EXPIRES = ['expires_date', 'expires_time'];

    /** Vorgaben für SEO-Angaben, die das Formular ausgeschrieben schickt, obwohl nichts gespeichert ist */
    protected const SEO_DEFAULTS = ['sitemap_changefreq' => 'monthly', 'twitter_card' => 'summary_large_image'];
    /** Ordner für noch nicht zugeordnete Bilder dieses Typs; leer, wenn er keine annimmt. Was ein Konto daraus verwenden darf, entscheidet TemporaryUploads. */
    protected const TEMP_FOLDER = '';
    /** Weitere Felder außer den Editor.js-Inhalten, in denen eine Datei stehen kann; reiner Text wie der Titel nennt höchstens einen Pfad */
    protected const MEDIA_FIELDS = [];

    protected readonly PublishGate $gate;
    /** @var array<string, mixed> Prüfsumme eines Texts => Vergleichswert */
    private array $documents = [];
    /** @var \Closure(string): bool */
    private readonly \Closure $mayUpload;

    /** @param (\Closure(string): bool)|null $mayUpload Darf das handelnde Konto diese temporäre Datei verwenden (Pfad relativ zu uploads/)? */
    public function __construct(protected readonly Database $db, ?PublishGate $gate = null, ?\Closure $mayUpload = null)
    {
        $this->gate = $gate ?? PublishGate::instance();
        $this->mayUpload = $mayUpload ?? TemporaryUploads::mayUse(...);
    }

    public function forKey(DraftKey $key): DraftProvider
    {
        return $this;
    }

    /** Ort der eigenen Felder in `CustomFieldService`; bei Einträgen der Schlüssel des Inhaltstyps. */
    protected function customFieldType(): string
    {
        return $this->type();
    }

    /** Bereich, in dessen Ordnern temporäre Dateien dieses Typs liegen. */
    protected function mediaType(): string
    {
        return $this->type();
    }

    public function units(): array
    {
        return ['content_updated' => self::CONTENT_UPDATED, 'expires' => self::EXPIRES, 'custom_fields' => ContentFormFields::CUSTOM];
    }

    public function accompanying(): array
    {
        return [];
    }

    public function dates(): array
    {
        return ['content_updated_date' => 'content_updated_time', 'expires_date' => 'expires_time', 'review_due_date' => null];
    }

    public function documents(): array
    {
        return ['content', DraftFields::english('content')];
    }

    public function controlUnits(): array
    {
        return ['status' => ['fields' => ['status'], 'clearable' => false], 'planned_date' => ['fields' => ['planned_date', 'planned_time'], 'clearable' => true]];
    }

    public function controlActions(): array
    {
        return ['publish_intent', 'review_done'];
    }

    public function comparable(string $field, mixed $value): mixed
    {
        return match ($field) {
            // Kennzeichen des Formulars, keine Inhalte.
            SEOService::FORM_COMPLETE_FIELD, CustomFieldService::FIELD_PRESENT => '',
            CustomFieldService::FIELD_VALUES => DraftFields::comparable(CustomFieldService::getInstance()->comparable($this->customFieldType(), is_array($value) ? $value : [])),
            // Das Eingabefeld ist einzeilig; ein Umbruch aus einem Import geht schon im Browser verloren.
            'title', DraftFields::english('title') => trim((string) preg_replace('/\s+/u', ' ', is_scalar($value) ? (string) $value : '')),
            'category_id' => (string) max(0, (int) (is_scalar($value) ? $value : 0)),
            'robots_index', 'robots_follow' => empty($value) ? '0' : '1',
            // Nichts gespeichert heißt Standard; das Formular schickt ihn ausgeschrieben.
            'schema_type' => SeoSchemaRenderer::effectiveTypeFor(is_scalar($value) ? (string) $value : '', $this->type()),
            default => DraftFields::comparable($value) ?: (static::SEO_DEFAULTS[$field] ?? DraftFields::comparable($value)),
        };
    }

    public function describe(string $unit, array $values, ?array $before = null): string
    {
        $text = static fn (string $field): string => is_scalar($values[$field] ?? null) ? trim((string) $values[$field]) : '';
        switch ($unit) {
            case 'content_updated':
            case 'expires':
                $moment = strtotime(implode(' ', array_map($text, $unit === 'expires' ? self::EXPIRES : self::CONTENT_UPDATED)));

                return $text($unit . '_date') !== '' && $moment !== false ? date('d.m.Y H:i', $moment) : '';
            case 'review_due_date':
                return $text($unit) !== '' && strtotime($text($unit)) !== false ? date('d.m.Y', (int) strtotime($text($unit))) : '';
            case 'custom_fields':
                $custom = CustomFieldService::getInstance();
                $describe = fn (array $fields): array => $custom->describe($custom->applyInput($this->customFieldType(), $fields, null, false, true)['json']);
                $described = $describe($values);
                $lines = array_map(static fn (array $field): string => $field['label'] . ': ' . $field['text'], $described);
                if ($before !== null) {
                    // Auch neben anderen Änderungen soll keine fehlen, die der Text nicht zeigt.
                    [$old, $new] = array_map(static fn (array $fields): array => array_diff_key(self::customFields($fields), $custom->hiddenValues(self::customFields($fields))), [$before, $values]);
                    foreach ($custom->formalChanges($this->customFieldType(), $old, $new, $describe($before), $described) as $label) {
                        $lines[] = $label . ': ' . ContentDraftService::text('diff.formal');
                    }
                }
                $hidden = fn (array $fields): array => $custom->comparable($this->customFieldType(), $custom->hiddenValues(self::customFields($fields)));
                if ($before !== null && DraftFields::comparable($hidden($values)) !== DraftFields::comparable($hidden($before))) {
                    $lines[] = ContentDraftService::text('hidden_fields');
                }

                return implode("\n", $lines);
            case EnglishSeo::FIELD:
                return EnglishSeo::describe($values[$unit] ?? '');
            case 'robots_index':
            case 'robots_follow':
                return ContentDraftService::text($text($unit) === '1' ? 'yes' : 'no');
            default:
                return DraftFields::readable($values);
        }
    }

    public function describeControl(string $unit, array $values): string
    {
        if ($unit === 'status') {
            return ContentStatus::label((string) ($values['status'] ?? ''));
        }
        [$date, $time] = array_pad(array_values($values), 2, '');
        $moment = $date !== '' ? strtotime($date . ' ' . $time) : false;

        return $moment !== false ? date('d.m.Y H:i', $moment) : trim($date . ' ' . $time);
    }

    public function notes(array $fields): array
    {
        return [];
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
        // Ein Typ oder eine Sprachfassung ohne eigene Felder soll hier keine bekommen.
        if (!isset($draft[CustomFieldService::FIELD_VALUES])) {
            return [$draft, $base];
        }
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

    /**
     * Veröffentlichte Werte für das direkte Speichern ohne Arbeitsfassung. Was der Editor nicht zeigt, darf fehlen und spart so Abfragen.
     *
     * @param array<string, mixed>|null $row aus `row()`, wenn sie schon gelesen ist
     * @return array<string, mixed>|null
     */
    public function editorFields(DraftKey $key, ?array $row = null): ?array
    {
        return $row !== null ? $this->rowFields($key, $row) : $this->currentFields($key);
    }

    /**
     * Wie `currentFields()`, aber aus einer eben mit `row()` gelesenen Zeile, wo sie dafür reicht.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    public function rowFields(DraftKey $key, array $row): ?array
    {
        return $this->currentFields($key);
    }

    /** Stand der Zeile, den das Formular beim Speichern wieder nennt. Er weicht ab, wenn `rowVersion()` mehr umfasst, als das Formular zeigt. */
    public function formVersion(DraftKey $key): string
    {
        return $this->rowVersion($key);
    }

    /**
     * Wie `formVersion()`, aber aus einer eben mit `row()` gelesenen Zeile, wo sie dafür reicht.
     *
     * @param array<string, mixed> $row
     */
    public function versionOf(DraftKey $key, array $row): string
    {
        return $this->formVersion($key);
    }

    /**
     * `rowVersion()` und `currentFields()` zusammen. Der Stand ist nie neuer als die Felder, sonst fiele eine Änderung dazwischen beim
     * Schreiben nicht auf.
     *
     * @return array{string, array<string, mixed>}
     */
    public function snapshot(DraftKey $key): array
    {
        return [$this->rowVersion($key), $this->currentFields($key) ?? []];
    }

    public function currentVersion(DraftKey $key): string
    {
        $fields = $this->currentFields($key);

        return $fields !== null ? DraftFields::version($this, $key, $fields) : '';
    }

    /**
     * Eigene Felder, die das Konto nicht bearbeiten darf, aus der Eingabe nehmen.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    protected function permittedInput(array $fields): array
    {
        if (is_array($fields[CustomFieldService::FIELD_VALUES] ?? null)) {
            $fields[CustomFieldService::FIELD_VALUES] = CustomFieldService::getInstance()->permittedInput($this->customFieldType(), $fields[CustomFieldService::FIELD_VALUES]);
        }

        return $fields;
    }

    /**
     * Neue Verweise auf temporäre Dateien verlangen das Recht, dort hochzuladen; sonst ließe sich eine fremde Datei in den eigenen Inhalt
     * ziehen. Was schon in der Fassung oder im Inhalt steht, wurde beim Eintragen geprüft.
     *
     * @param array<string, mixed> $fields
     * @param list<array<string, mixed>> $known
     */
    protected function temporaryFileError(array $fields, array $known): ?string
    {
        $files = ContentMediaPlacementService::getInstance();
        $media = array_flip([...$this->documents(), ...static::MEDIA_FIELDS, CustomFieldService::FIELD_VALUES]);
        $known = array_map(static fn (array $values): array => array_intersect_key($values, $media), $known);
        foreach (array_diff($files->temporaryFiles(array_intersect_key($fields, $media), $this->mediaType()), $files->temporaryFiles($known, $this->mediaType())) as $path) {
            if (static::TEMP_FOLDER === '' || !str_starts_with($path, static::TEMP_FOLDER) || !($this->mayUpload)($path)) {
                return ContentDraftService::text('temp_forbidden');
            }
        }

        return null;
    }

    /**
     * Schreiben in einer Transaktion, sofern die Zeile noch dem geprüften Stand entspricht.
     *
     * @param string $table Tabelle ohne Präfix
     * @param \Closure(): void $write
     * @throws StaleContentException wenn sie inzwischen jemand geändert hat
     */
    protected function whileUnchanged(string $table, DraftChange $change, \Closure $write): void
    {
        Transaction::run($this->db, function () use ($table, $change, $write): void {
            // Zuerst sperren, dann lesen: So sieht der Vergleich, was ein anderer Prozess eben gespeichert hat.
            $this->db->get_var("SELECT id FROM {$this->db->getPrefix()}{$table} WHERE id = ? FOR UPDATE", [$change->key->id]);
            if ($change->rowVersion !== '' && $this->rowVersion($change->key) !== $change->rowVersion) {
                throw new StaleContentException('Der Inhalt wurde inzwischen geändert.');
            }
            $write();
        });
    }

    /**
     * Vergleichswert eines Texts, den die Ansicht schon beim Ausliefern in die aktuelle Schreibweise umwandelt: Ältere Blöcke und HTML
     * gelten dann nicht als geändert, nur weil jemand den Editor geöffnet hat.
     */
    protected function document(mixed $value): mixed
    {
        $text = is_scalar($value) ? trim((string) $value) : '';
        if ($text === '') {
            return '';
        }
        $key = hash('xxh128', $text);
        if (!array_key_exists($key, $this->documents)) {
            $this->documents = array_slice($this->documents, -31, null, true) + [$key => DraftFields::comparable(json_encode(EditorJsContentNormalizer::normalize($text), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE))];
        }

        return $this->documents[$key];
    }

    /**
     * Text eines Editorfelds aus dem Formular: Hat ihn niemand bearbeitet, gilt der geladene samt Block-Kennungen.
     *
     * @param array<string, mixed> $post
     * @param list<string> $names
     * @return array<string, mixed>
     */
    protected function submittedFields(array $post, array $names): array
    {
        $fields = array_intersect_key($post, array_flip($names));
        foreach (array_intersect($this->documents(), array_keys($fields)) as $field) {
            $fields[$field] = ContentFormFields::untouchedContent($post, $field) ?? $fields[$field];
        }

        return $this->permittedInput($fields);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    protected static function customFields(array $fields): array
    {
        return is_array($fields[CustomFieldService::FIELD_VALUES] ?? null) ? $fields[CustomFieldService::FIELD_VALUES] : [];
    }

    /**
     * @param array<int, int|string> $values
     * @return list<int|string>
     */
    protected static function sorted(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }
}
