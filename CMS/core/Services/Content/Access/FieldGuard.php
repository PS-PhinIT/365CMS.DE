<?php
declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\Auth;
use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\CustomFields\CustomFieldValueBag;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\Drafts\DraftProvider;
use CMS\Services\Content\Translation\LocaleRegistry;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Feldschutz beim Speichern (4.6.1): Was die Bereichsregeln einer Rolle nur lesen lassen, behält seinen gespeicherten Wert, auch wenn das
 * Formular einen anderen schickt oder das Feld weglässt. Die übrigen Felder speichert das CMS; `notice()` nennt, was nicht geändert wurde.
 *
 * `of()` liefert null, wenn für die Rolle keine Regel gilt. Dann läuft alles wie ohne Bereichsregeln. Das Recht am Typ prüft der Aufrufer.
 */
final class FieldGuard
{
    /** `code` der Ablehnungen: Zielkategorie außerhalb des Bereichs, Feld oder Sprache gesperrt */
    public const CODE_TARGET = RightsDecision::TARGET;
    public const CODE_UNREACHABLE = 'rights_unreachable';
    public const CODE_LOCKED = RightsDecision::FIELD;

    /** Diese Felder bleiben gespeichert, wenn sie in der Eingabe fehlen; leer oder mit altem Wert schrieben die Dienste sie neu. */
    private const KEPT_WITHOUT_INPUT = [...ContentFormFields::SEO_FORM, ...FieldGroups::SPONSORED, 'expires_date', 'expires_time', 'review_due_date', ...FieldGroups::PLANNING, 'page_template', 'page_meta'];

    /** @var array<string, string> */
    private readonly array $groups;
    /** @var array<string, string>|null */
    private ?array $customGroups = null;
    /** @var array<string, list<string>|null> Sprache => schreibbare Gruppen; null = alle */
    private array $writable = [];
    /** @var array<string, array<string, true>> Gruppe => Sprachen, in denen die Eingabe abwich */
    private array $refused = [];
    /** @var list<string> Angaben der Aktion „veröffentlichen“, die abwichen */
    private array $refusedControls = [];

    private function __construct(private readonly RightsActor $actor, private readonly RightsSubject $subject, private readonly string $action, private readonly string $locale)
    {
        $this->groups = FieldGroups::map($subject->type);
    }

    /**
     * @param RightsSubject $subject gespeicherter Inhalt oder `RightsSubject::draft()` für einen neuen
     * @param string $locale Sprache einer weiteren Sprachfassung; leer: Deutsch und Englisch, je Feld
     */
    public static function of(int $userId, RightsSubject $subject, string $locale = ''): ?self
    {
        $actor = self::restrictedActor($userId, $subject->type);

        return $actor !== null ? new self($actor, $subject, $subject->isDraft ? ContentRights::CREATE : ContentRights::EDIT, $locale) : null;
    }

    /**
     * Das handelnde Konto, wenn für seine Rolle Regeln an diesem Typ gelten. Ohne Regeln auf der Website keine Abfrage.
     *
     * Das Recht am Typ gilt hier als geprüft. Ohne Konto handelt das CMS selbst, etwa im Cron.
     */
    public static function restrictedActor(int $userId, string $type): ?RightsActor
    {
        if (!RuleFlags::hasAreaRules()) {
            return null;
        }
        $userId = $userId > 0 ? $userId : (int) (Auth::instance()->currentUser()->id ?? 0);
        $actor = $userId > 0 ? RightsActor::forUser($userId, static fn (string $right): bool => true) : null;

        return $actor !== null && ContentRights::restricts($actor, $type) ? $actor : null;
    }

    /**
     * Gibt es den Inhalt aus Sicht des Kontos nicht? Mit Bereichsregeln gilt das für fehlende Inhalte ebenso wie für solche, die es nicht
     * ansehen darf. Beide bekommen dieselbe Antwort, sonst verriete eine Nummer, was außerhalb des Bereichs liegt.
     *
     * @param string $type `post`, `page`, Schlüssel eines Inhaltstyps oder `content_entry`
     * @return bool immer false, wenn für die Rolle keine Regeln gelten
     */
    public static function outOfReach(int $userId, string $type, int $id): bool
    {
        if (!RuleFlags::hasAreaRules()) {
            return false;
        }
        $current = RightsActor::current();
        $actor = $userId <= 0 || $userId === $current->userId ? $current : RightsActor::forUser($userId);
        if ($actor->userId <= 0 || !($type === RightsSubject::TYPE_ENTRY ? ContentRights::restrictsAny($actor) : ContentRights::restricts($actor, $type))) {
            return false;
        }
        $subject = RightsSubject::load($type, $id);

        return $subject === null || !ContentRights::decide($actor, ContentRights::VIEW, $subject)->allowed;
    }

    /** Antwort zu `outOfReach()`. @return array{success: false, code: string, error: string} */
    public static function unreachable(): array
    {
        return ['success' => false, 'code' => self::CODE_UNREACHABLE, 'error' => RightsText::get('unreachable')];
    }

    /**
     * In welchen Sprachen dürfte das Konto den Inhalt zwar bearbeiten, aber nicht veröffentlichen? Solche Änderungen gehören in die
     * Arbeitsfassung.
     *
     * @param list<string> $locales
     * @return array{held: list<string>, free: list<string>} `free`: Sprachen, in denen es beides darf
     */
    public static function unpublishable(int $userId, RightsSubject $subject, array $locales): array
    {
        $result = ['held' => [], 'free' => []];
        $actor = self::restrictedActor($userId, $subject->type);
        foreach ($actor !== null ? $locales : [] as $locale) {
            if (ContentRights::withinRules($actor, ContentRights::EDIT, $subject, $locale)->allowed) {
                $result[ContentRights::withinRules($actor, ContentRights::PUBLISH, $subject, $locale)->allowed ? 'free' : 'held'][] = $locale;
            }
        }

        return $result;
    }

    /**
     * Ablehnung, wenn ein Inhalt in einer Kategorie liegen soll, die nicht zum Bereich des Kontos gehört. Der Wechsel verlangt dort „anlegen“,
     * bei öffentlichen Inhalten auch „veröffentlichen“.
     *
     * @param int|null $from bisherige Hauptkategorie, 0 = keine; null: neuer Inhalt
     * @param int $to künftige Hauptkategorie, 0 = keine
     * @param string $status Status nach dem Speichern
     * @param list<string> $actions was das Konto dort dürfen muss
     * @return array{success: false, code: string, error: string}|null
     */
    public static function targetRefusal(int $userId, string $type, int $authorId, ?int $from, int $to, string $status = '', array $actions = [ContentRights::CREATE]): ?array
    {
        if (($from !== null && $from === $to) || !RightsSubject::hasCategories($type)) {
            return null;
        }
        $actor = self::restrictedActor($userId, $type);
        $target = RightsSubject::draft($type, $authorId, $to);
        foreach ($actor === null ? [] : array_unique([...$actions, ...(ContentStatus::isPublishing($status) ? [ContentRights::PUBLISH] : [])]) as $action) {
            $decision = ContentRights::withinRules($actor, $action, $target);
            if (!$decision->allowed) {
                $values = ['reason' => $decision->text()];

                return ['success' => false, 'code' => self::CODE_TARGET, 'error' => $actions === [ContentRights::PUBLISH] ? RightsText::get('locked.target_draft', $values) : RightsText::get('locked.target', $values)];
            }
        }

        return null;
    }

    /**
     * Erlauben die Bereichsregeln die Aktion? Das Recht am Typ prüft der Aufrufer daneben.
     *
     * @param string|null $locale Sprache der Änderung; null: irgendeine
     */
    public static function allows(int $userId, string $action, RightsSubject $subject, ?string $locale = null): bool
    {
        $actor = self::restrictedActor($userId, $subject->type);

        return $actor === null || ContentRights::withinRules($actor, $action, $subject, $locale)->allowed;
    }

    /** Warum mit diesen Rechten kein neuer Inhalt entsteht: Ohne Titel gibt es keinen. @return array{success: false, code: string, error: string}|null */
    public function createRefusal(): ?array
    {
        return $this->writes('title') || $this->writes('title_en') ? null : ['success' => false, 'code' => self::CODE_LOCKED, 'error' => RightsText::get('locked.title')];
    }

    /**
     * Ablehnung, wenn eine Aktion Felder ersetzt, die das Konto nicht alle schreiben darf, etwa „Deutsch nach Englisch kopieren“.
     *
     * @param list<string> $fields
     * @return array{success: false, code: string, error: string}|null
     */
    public function copyRefusal(array $fields): ?array
    {
        $locked = array_filter($fields, fn (string $field): bool => !$this->writes($field));

        return $locked === [] ? null : ['success' => false, 'code' => self::CODE_LOCKED, 'error' => RightsText::get('locked.copy', ['fields' => implode(', ', array_unique(array_map(fn (string $field): string => RightsText::fieldGroup($this->groups[$field] ?? ''), $locked)))])];
    }

    /**
     * Ging es bei einer Rückfrage nur um gesperrte Felder? Dann gilt ohne Frage der gespeicherte Stand.
     *
     * @param array<string, mixed> $result Konflikt aus `EditLockService::guardedSave()` zu einem Formular aus `protect()`
     */
    public static function nothingDisputed(array $result): bool
    {
        $comparison = $result['edit_conflict']['comparison'] ?? null;

        return ($result['code'] ?? '') === 'edit_conflict' && ($result['edit_conflict']['lock']['state'] ?? '') !== 'foreign' && is_array($comparison)
            && !empty($comparison['complete']) && $comparison['fields'] === [] && $comparison['content'] === null;
    }

    // ── Fragen ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** Darf das Konto dieses Formularfeld schreiben? Ein Feld, das niemand einer Gruppe zuordnet, nur mit Schreibrecht für alle Felder. */
    public function writes(string $field): bool
    {
        $group = $this->groups[$field] ?? null;

        return match ($group) {
            FieldGroups::SYSTEM => true,
            FieldGroups::PUBLISH => $this->publishes(),
            ContentRights::FIELD_CUSTOM => $this->writesAnyCustom(),
            default => $this->writesGroup($group, $this->localeOf($field)),
        };
    }

    /** @param string|null $group null: keiner Gruppe zugeordnet */
    public function writesGroup(?string $group, string $locale = ContentRights::MAIN_LOCALE): bool
    {
        $locale = $this->locale !== '' ? $this->locale : $locale;
        if (!array_key_exists($locale, $this->writable)) {
            $this->writable[$locale] = ContentRights::writableFields($this->actor, $this->subject, $locale, $this->action);
        }
        $groups = $this->writable[$locale];

        return $groups === null || ($group !== null && (in_array($group, $groups, true)
            || (str_starts_with($group, ContentRights::FIELD_CUSTOM . ':') && in_array(ContentRights::FIELD_CUSTOM, $groups, true))));
    }

    /** Darf das Konto dieses eigene Feld schreiben? Die Rollen seiner Feldgruppe prüft CustomFieldService daneben. */
    public function writesCustom(string $key): bool
    {
        return $this->writesGroup(ContentRights::FIELD_CUSTOM) || $this->writesGroup(($this->customGroups ??= FieldGroups::customFields())[$key] ?? null);
    }

    /** Darf das Konto den Inhalt in dieser Sprache veröffentlichen, also auch Status und Termin ändern? */
    public function publishes(?string $locale = ContentRights::MAIN_LOCALE, ?RightsSubject $at = null): bool
    {
        return ContentRights::withinRules($this->actor, ContentRights::PUBLISH, $at ?? $this->subject, $this->locale !== '' ? $this->locale : $locale)->allowed;
    }

    /**
     * Darf das Konto alles schreiben, worin sich zwei Stände einer Einheit unterscheiden?
     *
     * @param list<string> $names
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    public function writesChanges(DraftProvider $provider, array $names, array $a, array $b): bool
    {
        foreach ($names as $field) {
            if ($field === CustomFieldService::FIELD_VALUES) {
                [$old, $new] = array_map(static fn (mixed $values): array => (array) $provider->comparable($field, is_array($values) ? $values : []), [$a[$field] ?? null, $b[$field] ?? null]);
                foreach (array_keys($old + $new) as $key) {
                    if (($old[$key] ?? null) !== ($new[$key] ?? null) && !$this->writesCustom((string) $key)) {
                        return false;
                    }
                }
            } elseif (!$this->writes($field) && $provider->comparable($field, $a[$field] ?? null) !== $provider->comparable($field, $b[$field] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Was das Konto nicht schreiben darf, behält seinen bisherigen Wert; `notice()` nennt es, wenn die Eingabe abwich.
     *
     * @param array<string, mixed> $new Name => neuer Wert
     * @param array<string, mixed> $old dieselben Namen mit dem gespeicherten Wert
     * @param array<string, string> $groups Name => Feldgruppe
     * @return array<string, mixed>
     */
    public function keepLocked(array $new, array $old, array $groups): array
    {
        $locale = $this->locale !== '' ? $this->locale : ContentRights::MAIN_LOCALE;
        foreach (array_intersect_key($groups, $new) as $name => $group) {
            if (!$this->writesGroup($group)) {
                if ($new[$name] !== ($old[$name] ?? $new[$name])) {
                    $this->refuse($group, $locale);
                }
                $new[$name] = $old[$name] ?? (is_array($new[$name]) ? [] : '');
            }
        }

        return $new;
    }

    /** Wie `keepLocked()` für Formularfelder, etwa `title_en`. @param array<string, mixed> $new @param array<string, mixed> $old @return array<string, mixed> */
    public function keepLockedFields(array $new, array $old): array
    {
        foreach ($new as $field => $value) {
            $new[$field] = $this->writes((string) $field) ? $value : (string) ($old[$field] ?? '');
        }

        return $new;
    }

    /**
     * Alle Kategorien eines Inhalts nach einem Wechsel: Zusatzkategorien außerhalb des Bereichs bleiben, neue dort kommen nicht dazu.
     *
     * @param list<int> $selected
     * @param list<int> $stored
     * @param int $main künftige, $former bisherige Hauptkategorie
     * @return list<int>
     */
    public function categories(array $selected, array $stored, int $main, int $former): array
    {
        return $this->additionalCategories($selected, array_values(array_diff($stored, [$former])), $main);
    }

    /** Ist keine Angabe dieser Einheit schreibbar? @param list<string> $names */
    public function locksUnit(array $names): bool
    {
        return array_filter($names, $this->writes(...)) === [];
    }

    // ── Eingaben ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Feldwerte für eine Arbeitsfassung ohne das, was das Konto nicht schreiben darf; was fehlt, bleibt dort unverändert.
     *
     * @param array<string, mixed> $fields aus `DraftProvider::formFields()` oder einzelne neue Werte
     * @param array<string, mixed> $stored heutiger Stand der Fassung
     * @param list<string>|null $counting Felder, die überhaupt zählen; null: alle
     * @return array<string, mixed>
     */
    public function strip(DraftProvider $provider, array $fields, array $stored, ?array $counting = null): array
    {
        foreach ($fields as $field => $value) {
            if ($field === CustomFieldService::FIELD_VALUES && is_array($value)) {
                $fields[$field] = $this->writableCustom($provider, $value, (array) ($stored[$field] ?? []));
            } elseif (!$this->writes($field) && !($field === 'category_id' && $this->subject->isDraft)) {
                // Eine Hauptkategorie braucht jeder neue Inhalt; ob sie im Bereich liegt, prüft targetRefusal().
                if (isset($this->groups[$field]) && ($counting === null || in_array($field, $counting, true)) && array_key_exists($field, $stored) && $provider->comparable($field, $value) !== $provider->comparable($field, $stored[$field])) {
                    $this->refuse($this->groups[$field], $this->localeOf($field));
                }
                unset($fields[$field]);
            }
        }
        if (isset($fields['additional_category_ids'])) {
            $fields['additional_category_ids'] = $this->additionalCategories($fields['additional_category_ids'], (array) ($stored['additional_category_ids'] ?? []), (int) ($fields['category_id'] ?? 0));
        }

        return $fields;
    }

    /**
     * Gesperrte Felder, die das Formular gar nicht schickt, sind keine Eingabe. `formFields()` ergänzt etwa abgewählte Kästchen; ein Formular,
     * das sie nur anzeigt, meint damit nichts.
     *
     * @param array<string, mixed> $fields aus `DraftProvider::formFields()`
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function onlySent(array $fields, array $post): array
    {
        return array_filter($fields, fn (string $field): bool => array_key_exists($field, $post) || $this->writes($field), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Formular für das direkte Speichern: Gesperrtes trägt den gespeicherten Wert oder fehlt, wo das Speichern ihn dann stehen lässt.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $stored Feldwerte der Zeile, bei einem neuen Inhalt die eines leeren Formulars
     * @param array<string, string> $controls gespeicherter Status und Termine aus `DraftProvider::controls()`
     * @param list<string> $counting Felder, die das Formular in der bearbeiteten Sprache speichert; nur sie nennt die Meldung
     * @return array<string, mixed>
     */
    public function protect(DraftProvider $provider, array $post, array $stored, array $controls, array $counting): array
    {
        $new = $this->subject->isDraft;
        $input = $this->strip($provider, $this->onlySent(array_intersect_key($provider->formFields($post), $stored), $post), $stored, $counting);
        foreach ($stored as $field => $value) {
            if ($field === CustomFieldService::FIELD_VALUES) {
                // Felder, die das Formular nicht schickt, behalten ihren Wert.
                $post = isset($input[$field]) && is_array($input[$field]) ? [$field => $input[$field]] + $post : $post;
            } elseif ($field === 'additional_category_ids' && isset($input[$field])) {
                $post[$field] = $input[$field];
            } elseif (!$this->writes($field) && !($new && $field === 'category_id')) {
                unset($post[$field . '_original'], $post[$field . DraftEditor::UNTOUCHED]);
                $post[$field] = $value;
                if (!$new && in_array($field, self::KEPT_WITHOUT_INPUT, true)) {
                    unset($post[$field]);
                }
            }
        }
        $post = $this->protectControls($provider, $post, $controls);

        // Was niemand zuordnet, etwa das Feld eines Plugins, erreicht auch dessen Hook nicht.
        return array_filter($post, fn (int|string $field): bool => isset($this->groups[$field]) || $this->writes((string) $field), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Termine und Angaben zur Veröffentlichung, die das Konto nicht ändern darf.
     *
     * @param array<string, mixed> $post
     * @param array<string, string> $controls gespeicherte Werte
     * @return array<string, mixed>
     */
    public function protectControls(DraftProvider $provider, array $post, array $controls): array
    {
        $text = static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '';
        foreach ($provider->controlUnits() as $name => ['fields' => $fields]) {
            $first = $fields[0];
            if ($name === 'status' || !array_key_exists($first, $post) || $this->writes($first)) {
                continue;
            }
            // Ohne Uhrzeit gilt Mitternacht.
            $moment = static fn (array $values): string => $text($values[$first] ?? '') === '' ? '' : $text($values[$first]) . ' ' . (substr($text($values[$fields[1] ?? ''] ?? ''), 0, 5) ?: '00:00');
            if ($moment($post) !== $moment($controls)) {
                $this->groups[$first] === FieldGroups::PUBLISH ? $this->refusedControls[] = ContentDraftService::text('control.' . $name) : $this->refuse($this->groups[$first], ContentRights::MAIN_LOCALE);
            }
            $post = array_diff_key($post, array_flip($fields));
            if ($this->groups[$first] === FieldGroups::PUBLISH) {
                $post += array_intersect_key($controls, array_flip($fields));
            }
        }
        if (!$this->writes('review_done') && !empty($post['review_done'])) {
            $this->refuse('dates', ContentRights::MAIN_LOCALE);
            unset($post['review_done']);
        }
        if (!$this->publishes()) {
            if (!empty($post['treat_update_as_new'])) {
                $this->refusedControls[] = ContentDraftService::text('control.publish_date');
            }
            unset($post['treat_update_as_new']);
            // Aus „Planen“ wird eine Einreichung wie aus „Veröffentlichen“; der Termin dazu zählt nicht.
            $post = ($post['publish_intent'] ?? '') === 'schedule' ? ['publish_intent' => 'publish'] + $post : $post;
        }

        return $post;
    }

    /**
     * Spalten, die das Konto nicht schreiben darf, unverändert aus der gespeicherten Zeile: So bleibt ein gesperrter Text Byte für Byte gleich.
     *
     * @param array<string, mixed> $values zu schreibende Spalten
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function restoreColumns(array $values, array $row): array
    {
        foreach (array_intersect_key($row, $values) as $column => $value) {
            $group = FieldGroups::column($column);
            $keeps = match (true) {
                $group === FieldGroups::SYSTEM, $group === FieldGroups::EDIT, $column === 'status' => false,
                $group === FieldGroups::PUBLISH => !$this->publishes(),
                $column === CustomFieldService::COLUMN => !$this->writesAnyCustom(),
                default => !$this->writesGroup($group, $this->localeOf($column)),
            };
            if ($keeps) {
                // Dienste und Hooks erwarten Text; NULL stellt keepNull() vor dem Schreiben wieder her.
                $values[$column] = $value === null && is_string($values[$column]) ? '' : $value;
            }
        }

        return $values;
    }

    /**
     * Ein leeres Feld lässt NULL in der Zeile stehen. Sonst gälte ein Inhalt als geändert, an dem das Konto nichts ändern durfte.
     *
     * @param array<string, mixed> $values zu schreibende Spalten
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function keepNull(array $values, array $row): array
    {
        foreach ($values as $column => $value) {
            $values[$column] = $value === '' && array_key_exists($column, $row) && $row[$column] === null ? null : $value;
        }

        return $values;
    }

    /**
     * Felder einer früheren Version, die das Konto zurückholen darf. Eine Kategorie außerhalb seines Bereichs gehört nicht dazu.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $current heutige Werte
     * @return array<string, mixed>
     */
    public function restorable(DraftProvider $provider, array $fields, array $current, int $userId, string $status = ''): array
    {
        $fields = $this->strip($provider, $fields, $current);
        if (isset($fields['category_id']) && self::targetRefusal($userId, $this->subject->type, $this->subject->authorId, (int) ($current['category_id'] ?? 0), (int) $fields['category_id'], $status) !== null) {
            $this->refuse('category', ContentRights::MAIN_LOCALE);
            unset($fields['category_id'], $fields['additional_category_ids']);
        }

        return $fields;
    }

    /** Eigene Felder aus einem anderen Stand übernehmen, soweit das Konto sie schreiben darf; beides und das Ergebnis als gespeicherter Text. */
    public function mergeCustom(?string $current, ?string $other): ?string
    {
        [$bag, $source] = [CustomFieldValueBag::fromJson($current), CustomFieldValueBag::fromJson($other)];
        if (!$bag->readable() || !$source->readable()) {
            return $current;
        }
        foreach (array_keys($bag->all() + $source->all()) as $key) {
            if ($this->writesCustom((string) $key)) {
                $bag->set((string) $key, $source->get((string) $key));
            }
        }

        return $bag->toJson();
    }

    // ── Meldung ─────────────────────────────────────────────────────────────────────────────────────────────────

    /** „Nicht geändert, weil deine Rolle sie nur lesen darf: SEO, Kategorie.“ Leer, wenn keine gesperrte Angabe abwich. */
    public function notice(): string
    {
        $order = array_flip(ContentRights::FIELD_GROUPS);
        uksort($this->refused, static fn (string $a, string $b): int => ($order[explode(':', $a)[0]] ?? 99) <=> ($order[explode(':', $b)[0]] ?? 99));
        $labels = [];
        foreach ($this->refused as $group => $locales) {
            $label = RightsText::fieldGroup($group);
            foreach (array_keys($locales) as $locale) {
                // Die Sprache nennen, wenn die andere änderbar ist: Sonst widerspräche der Hinweis dem, was eben gespeichert wurde.
                $other = $locale === ContentRights::MAIN_LOCALE ? 'en' : ContentRights::MAIN_LOCALE;
                $labels[] = $label . ($this->locale === '' && isset($this->groups[$group === 'text' ? 'content_en' : $group . '_en']) && $this->writesGroup($group, $other) ? ' (' . LocaleRegistry::label($locale) . ')' : '');
            }
        }
        $labels = array_values(array_unique([...$labels, ...$this->refusedControls]));

        return $labels === [] ? '' : RightsText::get('locked.kept', ['fields' => implode(', ', $labels)]);
    }

    /** Meldung mit dem Hinweis dahinter. */
    public function withNotice(string $message): string
    {
        return trim($message . ' ' . $this->notice());
    }

    // ── Bausteine ───────────────────────────────────────────────────────────────────────────────────────────────

    private function localeOf(string $field): string
    {
        return $this->locale !== '' ? $this->locale : FieldGroups::locale($field);
    }

    private function refuse(string $group, string $locale): void
    {
        $this->refused[$group][$locale] = true;
    }

    private function writesAnyCustom(): bool
    {
        return $this->writesGroup(ContentRights::FIELD_CUSTOM)
            || array_filter(array_unique($this->customGroups ??= FieldGroups::customFields()), fn (string $group): bool => $this->writesGroup($group)) !== [];
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    private function writableCustom(DraftProvider $provider, array $values, array $stored): array
    {
        $locked = array_filter($values, fn (int|string $key): bool => !$this->writesCustom((string) $key), ARRAY_FILTER_USE_KEY);
        if ($locked === []) {
            return $values;
        }
        [$new, $old] = array_map(static fn (array $part): array => (array) $provider->comparable(CustomFieldService::FIELD_VALUES, $part), [$locked, array_intersect_key($stored, $locked)]);
        foreach (array_keys($new + $old) as $key) {
            if (($new[$key] ?? null) !== ($old[$key] ?? null)) {
                // Sind alle Gruppen gesperrt, genügt „Eigene Felder“.
                $this->refuse($this->writesAnyCustom() ? $this->customGroups[$key] ?? ContentRights::FIELD_CUSTOM : ContentRights::FIELD_CUSTOM, ContentRights::MAIN_LOCALE);
            }
        }

        return array_diff_key($values, $locked);
    }

    /**
     * Zusatzkategorien setzt und entfernt das Konto nur im eigenen Bereich; die übrigen bleiben, wie sie sind.
     *
     * @param array<array-key, mixed> $stored
     * @return list<int>
     */
    private function additionalCategories(mixed $input, array $stored, int $main): array
    {
        $ids = static fn (mixed $values): array => array_values(array_unique(array_filter(array_map(static fn (mixed $id): int => is_scalar($id) ? (int) $id : 0, (array) $values))));
        [$input, $stored] = [$ids($input), $ids($stored)];
        $mine = fn (int $id): bool => ContentRights::withinRules($this->actor, $this->action, RightsSubject::draft($this->subject->type, $this->subject->authorId, $id))->allowed;
        $added = array_filter(array_diff($input, $stored), static fn (int $id): bool => $id !== $main && !$mine($id));
        $removed = array_filter(array_diff($stored, $input), static fn (int $id): bool => $id !== $main && !$mine($id));
        if ($added !== [] || $removed !== []) {
            $this->refuse('category', ContentRights::MAIN_LOCALE);
        }

        return array_values(array_unique([...array_diff($input, $added), ...$removed]));
    }
}
