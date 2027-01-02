<?php
declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\Auth;
use CMS\Security;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\CustomFields\CustomFieldService;
use Dom\Element;
use Dom\HTMLDocument;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Gesperrte Felder in den Editoren (4.6.1): sichtbar, schreibgeschützt und mit Hinweis samt „Warum?“. Geschützt ist ein Feld durch FieldGuard
 * beim Speichern; diese Klasse zeigt dasselbe Ergebnis nur an.
 *
 *   $fieldLocks = FieldLocks::forEditor('post', $id);
 *   $fieldLocks?->begin();
 *   ?><form> … </form><?php
 *   $fieldLocks?->end();
 *
 * Ohne Bereichsregel für die Rolle ist das Ergebnis null, und der Editor bleibt, wie er ist.
 */
final class FieldLocks
{
    /** Hier endet die Suche nach einer gemeinsamen Umgebung für mehrere gleich gesperrte Felder. */
    private const BOUNDARY = 'form, fieldset, details, aside, .card, .card-body, .cms-editor-panel__body, .cms-editor-main, .cms-editor-extras, .cms-editor-writing';

    private const CONTROLS = 'input:not([type="hidden"]):not([type="submit"]):not([type="button"]), select, textarea';

    private readonly FieldGuard $guard;
    private readonly RightsActor $actor;
    /** @var array<string, string> */
    private readonly array $groups;
    /** @var array<string, string> Kürzel eines eigenen Felds => Feldgruppe */
    private ?array $customGroups = null;
    private int $hints = 0;

    private function __construct(FieldGuard $guard, RightsActor $actor, private readonly RightsSubject $subject, private readonly string $locale)
    {
        $this->guard = $guard;
        $this->actor = $actor;
        $this->groups = FieldGroups::map($subject->type);
    }

    /**
     * Für das angemeldete Konto; null, wenn für seine Rolle keine Regel an diesem Typ gilt.
     *
     * @param int $id 0 für einen neuen Inhalt
     * @param int $categoryId bei einem neuen Inhalt die schon gewählte Hauptkategorie
     * @param string $locale Sprache einer weiteren Sprachfassung, sonst leer
     */
    public static function forEditor(string $type, int $id, int $categoryId = 0, string $locale = ''): ?self
    {
        if (!RuleFlags::hasAreaRules()) {
            return null;
        }
        $userId = (int) (Auth::instance()->currentUser()->id ?? 0);
        $subject = $id > 0 ? RightsSubject::load($type, $id) : RightsSubject::draft($type, $userId, $categoryId);
        $actor = $subject !== null ? FieldGuard::restrictedActor($userId, $subject->type) : null;
        $guard = $actor !== null ? FieldGuard::of($userId, $subject, $locale) : null;

        return $guard !== null ? new self($guard, $actor, $subject, $locale) : null;
    }

    /** Ist dieses Formularfeld schreibgeschützt? Auch `name[schlüssel]`. */
    public function locks(string $name): bool
    {
        [$field, $key] = $this->split($name);
        if ($field === CustomFieldService::FIELD_VALUES && $key !== '') {
            $group = ($this->customGroups ??= FieldGroups::customFields())[$key] ?? null;

            return $this->anyArea() ? !$this->allowsAnywhere(ContentRights::FIELD_CUSTOM, ContentRights::MAIN_LOCALE) && !$this->allowsAnywhere($group, ContentRights::MAIN_LOCALE) : !$this->guard->writesCustom($key);
        }
        $group = $this->groups[$field] ?? null;
        if ($group === FieldGroups::SYSTEM || ($field === 'category_id' && $this->subject->isDraft)) {
            return false;
        }
        if ($field === 'status') {
            // Entwürfe lassen sich weiter einreichen. Was schon öffentlich ist, ändert nur, wer veröffentlichen darf.
            return ContentStatus::isPublishing($this->subject->status) && $this->locale === '' && !$this->guard->publishes();
        }

        return $this->anyArea() ? !$this->allowsAnywhere($group, FieldGroups::locale($field)) : !$this->guard->writes($field);
    }

    /** Ausgabe des Formulars auffangen. */
    public function begin(): void
    {
        ob_start();
    }

    public function end(): void
    {
        $html = (string) ob_get_clean();
        echo $this->apply($html);
        echo '<script src="' . self::escape(cms_asset_url('js/admin-field-locks.js')) . '" ' . Security::instance()->nonceAttr() . '></script>';
    }

    /** Gesperrte Felder eines Formulars kennzeichnen. */
    public function apply(string $html): string
    {
        $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR, 'UTF-8');
        $body = $document->body;
        $this->limitCategories($document);

        $locked = [];
        foreach ($body->querySelectorAll(self::CONTROLS) as $control) {
            $name = (string) $control->getAttribute('name');
            $custom = $control->closest('[data-cf-field]');
            $field = $custom !== null ? CustomFieldService::FIELD_VALUES . '[' . $custom->getAttribute('data-cf-field') . ']' : $name;
            if ($field !== '' && !$this->isControl($field) && $this->locks($field)) {
                $this->lock($control);
                $locked[] = [$control, $this->reason($field)];
            }
        }
        // Das versteckte „0“ vor einem Kästchen meldete sonst „abgewählt“.
        foreach ($body->querySelectorAll('input[type="hidden"][name]') as $hidden) {
            if (!$this->isControl($name = (string) $hidden->getAttribute('name')) && $this->locks($name) && $body->querySelector('input[type="checkbox"][data-cms-locked][name="' . $name . '"]') !== null) {
                $this->lock($hidden);
            }
        }
        foreach ($body->querySelectorAll('[data-cf-field]') as $field) {
            if ($this->locks(CustomFieldService::FIELD_VALUES . '[' . $field->getAttribute('data-cf-field') . ']')) {
                // Die versteckten Begleitfelder dürfen ohne ihr sichtbares Feld nichts melden.
                $field->setAttribute('data-cms-field-locked', '');
                foreach ($field->querySelectorAll('input[type="hidden"], button') as $part) {
                    $this->lock($part);
                }
            }
        }
        // Block-Editoren aus EditorJsService: Das Feld ist versteckt, sichtbar ist der Rahmen daneben.
        foreach ($body->querySelectorAll('input[type="hidden"] + .editorjs-wrap') as $editor) {
            $name = (string) $editor->previousElementSibling->getAttribute('name');
            if ($this->locks($name)) {
                $locked[] = [$editor, $this->reason($name)];
            }
        }
        $image = $body->querySelector('input[type="hidden"][name="featured_image"]');
        if ($image !== null && $this->locks('featured_image')) {
            for ($box = $image->parentElement; $box !== null && $box->querySelector('button') === null; $box = $box->parentElement) {
            }
            foreach ($box?->querySelectorAll('button') ?? [] as $button) {
                $this->lock($button);
                $locked[] = [$button, $this->reason('featured_image')];
            }
        }
        foreach ($body->querySelectorAll('button[value="copy_de_to_en"], button[data-ai-task]') as $button) {
            $suffix = (string) $button->getAttribute('data-suffix');
            $fields = in_array($button->getAttribute('data-ai-task'), ['summary', 'rewrite'], true) ? ['excerpt' . $suffix] : ['title_en', 'content_en'];
            if (array_filter($fields, $this->locks(...)) !== []) {
                $this->lock($button);
            }
        }
        $this->addHints($document, $locked);

        // Der Browser verwirft den ersten Zeilenumbruch eines Textfelds; beim Lesen ging er schon verloren.
        foreach ($body->querySelectorAll('textarea') as $textarea) {
            if (str_starts_with($textarea->textContent, "\n")) {
                $textarea->textContent = "\n" . $textarea->textContent;
            }
        }

        return $body->innerHTML;
    }

    /** Warum das Feld gesperrt ist und was die Regel erlaubt. @return list<string> */
    public function reason(string $name): array
    {
        [$field, $key] = $this->split($name);
        $group = $field === CustomFieldService::FIELD_VALUES && $key !== '' ? (($this->customGroups ??= FieldGroups::customFields())[$key] ?? null) : $this->groups[$field] ?? null;
        if ($group === null) {
            return [RightsText::get('locked.unassigned')];
        }
        $locale = $this->locale !== '' ? $this->locale : FieldGroups::locale($field);
        $publish = $group === FieldGroups::PUBLISH;
        $decision = ContentRights::withinRules($this->actor, $publish ? ContentRights::PUBLISH : ($this->subject->isDraft ? ContentRights::CREATE : ContentRights::EDIT), $this->subject, $locale, $publish ? null : $group);
        if ($decision->allowed || $this->anyArea()) {
            return [RightsText::get('locked.nowhere', ['field' => $publish ? RightsText::action(ContentRights::PUBLISH) : RightsText::fieldGroup($group)])];
        }

        return RuleSummary::explain($decision, $this->actor->role(), $this->subject->type);
    }

    // ── Kennzeichnen ────────────────────────────────────────────────────────────────────────────────────────────

    private function lock(Element $control): void
    {
        $tag = strtolower($control->tagName);
        $type = strtolower((string) $control->getAttribute('type'));
        // Schreibgeschützte Textfelder bleiben lesbar, kopierbar und mit der Tastatur erreichbar.
        $readable = $tag === 'textarea' || ($tag === 'input' && !in_array($type, ['checkbox', 'radio', 'file', 'range', 'color', 'hidden', 'search'], true));
        $control->setAttribute($readable ? 'readonly' : 'disabled', '');
        if ($control->hasAttribute('name')) {
            $control->setAttribute('data-cms-locked', '');
        }
        if ($control->getAttribute('name') === 'status') {
            // Ohne Status gälte der Inhalt als Entwurf.
            $selected = $control->querySelector('option[selected]');
            $hidden = $control->ownerDocument->createElement('input');
            foreach (['type' => 'hidden', 'name' => 'status', 'value' => $selected?->getAttribute('value') ?? $this->subject->status] as $attribute => $value) {
                $hidden->setAttribute($attribute, (string) $value);
            }
            $control->removeAttribute('data-cms-locked');
            $control->after($hidden);
        }
    }

    /** @param list<array{Element, list<string>}> $locked */
    private function addHints(HTMLDocument $document, array $locked): void
    {
        $keys = new \SplObjectStorage();
        foreach ($locked as [$control, $reason]) {
            $keys[$control] = implode("\n", $reason);
        }
        $places = new \SplObjectStorage();
        foreach ($locked as [$control, $reason]) {
            $place = $this->place($control, $keys);
            $entry = $places->offsetExists($place) ? $places[$place] : ['reason' => $reason, 'controls' => []];
            $entry['controls'][] = $control;
            $places[$place] = $entry;
        }
        foreach (iterator_to_array($places, false) as $place) {
            ['reason' => $reason, 'controls' => $controls] = $places[$place];
            $id = 'cmsFieldLock' . ++$this->hints;
            $hint = $this->hint($document, $id, $reason);
            // Bei mehreren Feldern steht der Hinweis davor, bei einem einzelnen dahinter. Hinter dem versteckten Textfeld eines Block-Editors sähe ihn niemand.
            count($controls) > 1 || $place->hasAttribute('hidden') || $place->classList->contains('editorjs-wrap') ? $place->before($hint) : $place->after($hint);
            foreach ($controls as $control) {
                $target = $control->classList->contains('editorjs-wrap') ? $control->querySelector('.editorjs-holder') ?? $control : $control;
                $target->setAttribute('aria-describedby', trim($target->getAttribute('aria-describedby') . ' ' . $id));
            }
        }
    }

    /**
     * Das größte Element um das Feld, in dem alle Felder aus demselben Grund gesperrt sind. Es bekommt einen gemeinsamen Hinweis.
     *
     * @param \SplObjectStorage<Element, string> $keys
     */
    private function place(Element $control, \SplObjectStorage $keys): Element
    {
        $place = $control->closest('label, .input-group') ?? $control;
        for ($parent = $place->parentElement; $parent !== null && !$parent->matches(self::BOUNDARY) && strtolower($parent->tagName) !== 'body'; $parent = $parent->parentElement) {
            foreach ($parent->querySelectorAll(self::CONTROLS . ', .editorjs-wrap') as $other) {
                if (!$keys->offsetExists($other) || $keys[$other] !== $keys[$control]) {
                    return $place;
                }
            }
            // Zeile und Spalten eines Rasters bleiben unter sich.
            $place = $parent;
        }

        return $place;
    }

    /** @param list<string> $reason */
    private function hint(HTMLDocument $document, string $id, array $reason): Element
    {
        $hint = $document->createElement('div');
        $hint->className = 'cms-field-lock';
        $hint->innerHTML = '<span class="cms-field-lock__text" id="' . $id . '"><i class="ti ti-lock" aria-hidden="true"></i> ' . self::escape(RightsText::get('locked.hint')) . '</span>'
            . '<details class="cms-field-lock__why"><summary>' . self::escape(RightsText::get('locked.why')) . '</summary>'
            . implode('', array_map(static fn (string $line): string => '<p>' . self::escape($line) . '</p>', $reason)) . '</details>';

        return $hint;
    }

    // ── Kategorien ──────────────────────────────────────────────────────────────────────────────────────────────

    /** Zur Wahl stehen nur Kategorien aus dem Bereich. Was schon gesetzt ist, bleibt sichtbar. */
    private function limitCategories(HTMLDocument $document): void
    {
        $select = $document->querySelector('select[name="category_id"]');
        $current = $this->subject->isDraft ? null : (int) $this->subject->categoryId;
        if ($select !== null && !$this->locks('category_id')) {
            $open = [];
            foreach ($select->querySelectorAll('option') as $option) {
                $id = (int) $option->getAttribute('value');
                if ($id === $current || FieldGuard::targetRefusal($this->actor->userId, $this->subject->type, $this->subject->authorId, $current, $id, $this->subject->status) === null) {
                    $open[] = $option;
                } elseif ($id === 0 && $this->subject->isDraft) {
                    $option->textContent = RightsText::get('locked.choose_category');
                } else {
                    $option->remove();
                }
            }
            if ($this->subject->isDraft && count($open) === 1 && $this->subject->categoryId === null) {
                $select->querySelector('option[selected]')?->removeAttribute('selected');
                $open[0]->setAttribute('selected', '');
            }
        }
        $additional = $document->querySelector('select[name="additional_category_ids[]"]');
        if ($additional === null || $this->locks('additional_category_ids')) {
            return;
        }
        $kept = [];
        foreach ($additional->querySelectorAll('option') as $option) {
            $id = (int) $option->getAttribute('value');
            if (ContentRights::withinRules($this->actor, $this->subject->isDraft ? ContentRights::CREATE : ContentRights::EDIT, RightsSubject::draft($this->subject->type, $this->subject->authorId, $id))->allowed) {
                continue;
            }
            if ($option->hasAttribute('selected')) {
                $kept[] = (string) ($option->getAttribute('data-category-name') ?: trim($option->textContent));
                $hidden = $document->createElement('input');
                foreach (['type' => 'hidden', 'name' => 'additional_category_ids[]', 'value' => (string) $id] as $attribute => $value) {
                    $hidden->setAttribute($attribute, $value);
                }
                $additional->after($hidden);
            }
            $option->remove();
        }
        if ($kept !== []) {
            $note = $document->createElement('p');
            $note->className = 'form-hint';
            $note->textContent = RightsText::get('locked.kept_categories', ['names' => implode(', ', $kept)]);
            $additional->after($note);
        }
    }

    // ── Fragen ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** Neuer Inhalt ohne Kategorie aus dem Bereich: Gesperrt ist dann nur, was keine Regel freigibt. */
    private function anyArea(): bool
    {
        return $this->subject->isDraft && !ContentRights::withinRules($this->actor, ContentRights::CREATE, $this->subject)->allowed;
    }

    private function allowsAnywhere(?string $group, string $locale): bool
    {
        return $group === FieldGroups::PUBLISH
            ? ContentRights::allowsAny($this->actor, ContentRights::PUBLISH, $this->subject->type, $locale)
            : ContentRights::allowsAny($this->actor, ContentRights::CREATE, $this->subject->type, $locale, $group ?? '');
    }

    /** Bedienelemente des Formulars, die kein Feld des Inhalts sind. */
    private function isControl(string $name): bool
    {
        [$field] = $this->split($name);

        return str_starts_with($field, '_') || $field === 'locale' || ($this->groups[$field] ?? '') === FieldGroups::SYSTEM || (!isset($this->groups[$field]) && preg_match('/^(?:workflow|approval|release|draft|edit)_/', $field) === 1);
    }

    /** @return array{string, string} Feld und Schlüssel in Klammern; die SEO-Angaben einer Sprachfassung stehen unter `meta[…]` */
    private function split(string $name): array
    {
        preg_match('/^([^\[]*)(?:\[([^\]]*)\])?/', $name, $match);

        return ($match[1] ?? '') === 'meta' && ($match[2] ?? '') !== '' ? [$match[2], ''] : [$match[1] ?? '', $match[2] ?? ''];
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
