<?php
/**
 * Arbeitsfassung im Editor (4.5.0): lädt sie ins Formular, speichert aus dem Formular und bereitet die Vergleiche auf.
 *
 * Unabhängig vom Inhaltstyp. Ansicht: views/partials/content-draft.php; geschrieben wird allein über ContentDraftService. Formulare ohne
 * `draft_version` (vor dem Update geöffnet, andere Aufrufer) speichern wie in 4.4.
 *
 * @package CMSv2\Core\Services\Content\Drafts
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

use CMS\Database;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\EditLockService;
use CMS\Services\PostRevisionService;

if (!defined('ABSPATH')) {
    exit;
}

final class DraftEditor
{
    /** Stand, von dem das Formular ausgeht: Arbeitsfassung oder, ohne Fassung, der veröffentlichte */
    public const FIELD_VERSION = 'draft_version';
    /** Schaltfläche: `draft` oder `publish` */
    public const FIELD_TARGET = 'save_target';
    /** Ziel des abgelehnten Speicherns für Schaltflächen, die selbst keines nennen, z. B. „Trotzdem speichern“ */
    public const FIELD_PENDING = 'save_target_pending';
    /** Nach einer Rückfrage die Version, die überschrieben werden darf */
    public const FIELD_CONFIRM = 'draft_confirm';
    /** Je Feld `mine` oder `theirs`: eigene Eingabe gegen die Arbeitsfassung einer anderen Person */
    public const FIELD_INPUT_CHOICE = 'draft_input_choice';
    /** Je Feld `draft` oder `published`: Arbeitsfassung gegen die veröffentlichte Fassung */
    public const FIELD_CHOICE = 'draft_choice';

    /** Prüfsummen der Werte, die das Fenster zeigt, je Einheit */
    public const FIELD_READ = 'draft_read';
    /** Status und Termine beim Öffnen des Formulars */
    public const FIELD_CONTROLS = 'draft_controls';
    /** Anhang an den Feldnamen eines Editor.js-Inhalts, z. B. `content_untouched`: Der Editor hat ihn geladen, aber niemand hat ihn bearbeitet */
    public const UNTOUCHED = '_untouched';

    public const FORM_FIELDS = [self::FIELD_VERSION, self::FIELD_TARGET, self::FIELD_PENDING, self::FIELD_CONFIRM, self::FIELD_INPUT_CHOICE, self::FIELD_CHOICE, self::FIELD_READ, self::FIELD_CONTROLS];

    public const TARGET_DRAFT = 'draft';
    public const TARGET_PUBLISH = 'publish';

    /** Im Fenster stehen nicht alle Änderungen, die beim Veröffentlichen erscheinen würden */
    public const CODE_UNSEEN = 'draft_unseen';

    private const SESSION_KEY = 'content_draft_saves';
    private const CONTROL_GROUPS = [['status'], ['publish_date', 'publish_time'], ['planned_date', 'planned_time']];
    /** Angaben, die es nur im Formular gibt; steht etwas darin, soll es wirken */
    private const CONTROL_ACTIONS = ['publish_intent', 'treat_update_as_new', 'review_done'];

    private readonly ContentDraftService $drafts;

    public function __construct(?ContentDraftService $drafts = null)
    {
        $this->drafts = $drafts ?? ContentDraftService::getInstance();
    }

    // ── Laden ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Angaben für die Editoransicht; null, wenn es für diesen Inhalt keine Arbeitsfassung geben kann.
     *
     * @param array<string, mixed>|null $post Formular beim erneuten Anzeigen
     * @param array<string, mixed>|null $result abgelehntes Ergebnis von `save()`; mit `draft_stored` zeigt der Editor die Fassung statt der Eingaben
     * @return array{exists: bool, readable: bool, version: string, read: string, controls: string, fields: array<string, mixed>, can_publish: bool, live: bool, scheduled: bool, expired: bool, info: string, updated_at: string, comparison: array<string, mixed>, compare_open: bool, conflicts: array<string, array<string, mixed>>, notes: list<string>, input_conflicts: array<string, array<string, mixed>>, confirm: string, pending: string}|null
     */
    public function state(DraftKey $key, int $userId, ?array $post = null, ?array $result = null): ?array
    {
        $provider = $this->drafts->available() ? $this->drafts->provider($key->type) : null;
        $row = $provider?->row($key);
        if ($provider === null || $row === null || !$provider->canEdit($row, $userId)) {
            return null;
        }
        // Den Stand vor den Daten lesen: Speichert dazwischen jemand, fällt das beim Speichern auf.
        $published = $provider->currentFields($key) ?? [];
        $compared = $this->drafts->compare($key, $userId);
        $draft = $compared['draft'] ?? null;
        $unreadable = $draft === null && ($compared['code'] ?? '') === ContentDraftService::CODE_INVALID;
        if ($draft === null && !$unreadable && !$provider->supports($key, $row)) {
            return null;
        }
        $status = (string) ($row['status'] ?? '');
        $fields = $compared['fields'] ?? $published;
        $input = empty($result['draft_stored']) ? $post : null;

        return [
            'exists' => $draft !== null || $unreadable,
            'readable' => !$unreadable,
            'version' => ($input !== null ? (string) ($result['draft_version'] ?? self::text($input, self::FIELD_VERSION)) : '') ?: DraftFields::version($provider, $fields),
            'read' => self::encodeRead($this->shownChecksums($provider, $fields, $input, $result)),
            'controls' => $post !== null && self::text($post, self::FIELD_CONTROLS) !== '' ? self::text($post, self::FIELD_CONTROLS) : (string) json_encode($provider->controls($row)),
            'fields' => $compared['fields'] ?? [],
            'can_publish' => $provider->canPublish($row, $userId),
            'live' => self::audience($row) === 'public',
            'scheduled' => self::audience($row) === 'scheduled',
            'expired' => !ContentStatus::isPublishing($status),
            'info' => $this->info($draft, $row),
            'updated_at' => $draft->updatedAt ?? '',
            'comparison' => $this->comparison($provider, $compared['units'] ?? []),
            'compare_open' => ($result['code'] ?? '') === self::CODE_UNSEEN,
            'conflicts' => array_filter($this->describeUnits($provider, $compared['units'] ?? []), static fn (array $unit): bool => $unit['conflict']),
            'notes' => $draft !== null ? $provider->notes($compared['fields']) : [],
            'input_conflicts' => is_array($result['draft_conflicts'] ?? null) ? $result['draft_conflicts'] : [],
            'confirm' => (string) ($result['draft_confirm'] ?? ''),
            'pending' => $result !== null && $post !== null ? self::target($post) : '',
        ];
    }

    /**
     * Prüfsummen der Werte, die das gezeigte Formular als gelesen meldet. Bleiben Eingaben stehen, bleiben es auch deren Prüfsummen; beim
     * Sprachwechsel kommt die andere Sprache frisch aus dem gespeicherten Stand.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed>|null $input
     * @param array<string, mixed>|null $result
     * @return array<string, string>
     */
    private function shownChecksums(DraftProvider $provider, array $fields, ?array $input, ?array $result): array
    {
        $current = DraftFields::checksums($provider, $fields);
        if ($input === null) {
            return $current;
        }
        if (is_array($result['draft_read'] ?? null)) {
            return $result['draft_read'];
        }
        $read = self::read($input);
        if ($result === null) {
            $other = self::text($input, 'editor_locale') === 'en' ? 'de' : 'en';
            $read = array_replace($read, array_intersect_key($current, array_filter(DraftFields::units($provider), static fn (array $unit): bool => $unit['group'] === $other)));
        }

        return $read;
    }

    /**
     * Felder der Arbeitsfassung, wie der Editor sie zeigt; null ohne lesbare Fassung oder ohne das Recht, den Inhalt zu bearbeiten.
     *
     * @return array<string, mixed>|null
     */
    public function fields(DraftKey $key, int $userId): ?array
    {
        return $this->drafts->compare($key, $userId)['fields'] ?? null;
    }

    /**
     * Unterschiede für die Vergleichsansicht, in der Form von `PostRevisionService::compare()`.
     *
     * @return array<string, mixed>
     */
    public function compare(DraftKey $key, int $userId): array
    {
        $provider = $this->drafts->provider($key->type);
        $result = $this->drafts->compare($key, $userId);

        return $result['success'] && $provider !== null
            ? ['success' => true, 'comparison' => $this->comparison($provider, $result['units'])]
            : ['success' => false, 'code' => $result['code'] ?? '', 'error' => (string) ($result['error'] ?? '')];
    }

    // ── Speichern ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Automatisches Speichern in die Arbeitsfassung; ohne Unterschied zum veröffentlichten Stand entsteht keine.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function autosave(DraftKey $key, array $post, int $userId): array
    {
        $refused = $this->forbidden($key, $userId) ?? $this->lockConflict($key, $post, $userId);
        if ($refused !== null) {
            return $refused;
        }
        $result = $this->store($key, $post, $userId, true);
        if (!$result['success']) {
            return array_diff_key($result, ['draft_conflicts' => true, 'draft_read' => true]);
        }

        return [
            'success' => true,
            'id' => $key->id,
            'mode' => 'draft',
            'draft_version' => $result['version'],
            'draft_read' => self::encodeRead($result['read']),
            'draft' => $result['draft'] !== null ? ['info' => $this->info($result['draft'], (array) $this->drafts->provider($key->type)?->row($key))] : null,
            'message' => (string) $result['message'],
        ];
    }

    /**
     * Formular speichern: in die Arbeitsfassung oder in die veröffentlichte Fassung.
     *
     * @param array<string, mixed> $post
     * @param \Closure(array<string, mixed>): array<string, mixed> $direct speichert den Inhalt selbst wie in 4.4
     * @return array<string, mixed>
     */
    public function save(DraftKey $key, array $post, int $userId, \Closure $direct): array
    {
        $form = array_diff_key($post, array_flip(self::FORM_FIELDS));
        $known = self::text($post, self::FIELD_VERSION);
        $toDraft = self::target($post) === self::TARGET_DRAFT;
        if ($known === '' || !$this->drafts->available()) {
            return $toDraft ? ['success' => false, 'code' => ContentDraftService::CODE_UNAVAILABLE, 'error' => ContentDraftService::text('unavailable')] : $direct($form);
        }
        $refused = $this->forbidden($key, $userId);
        if ($refused !== null) {
            return $refused;
        }
        if (!$toDraft) {
            $draft = $this->drafts->find($key);
            if ($draft !== null && !$draft->readable) {
                return $direct($form);
            }
            if ($draft === null) {
                return $this->draftIsGone($key, $post, $known) ?? $direct($form);
            }
        }

        $controls = $this->changedControls($key, $post);
        $refused = $this->lockConflict($key, $post, $userId) ?? ($toDraft || !$controls['conflict'] ? null : $this->controlConflict($key, $post, $userId));
        if ($refused !== null) {
            return $refused;
        }
        $result = $this->store($key, $post, $userId, false);
        if (!$result['success']) {
            return $result;
        }

        return $toDraft
            ? $this->savedAnswer($key, $result, $controls['changed'] !== [])
            : $this->publish($key, $form, $userId, $result, $controls['changed'], $direct);
    }

    /**
     * Status und Termine, die dieses Fenster geändert hat. Was es unverändert zurückschickt, zählt nicht: Seit dem Öffnen kann jemand den
     * Beitrag zurückgezogen oder im Kalender verschoben haben.
     *
     * @param array<string, mixed> $post
     * @return array{changed: array<string, string>, conflict: bool} `conflict`: Dieselbe Angabe hat inzwischen auch jemand anders geändert
     */
    private function changedControls(DraftKey $key, array $post): array
    {
        $provider = $this->drafts->provider($key->type);
        $stored = $provider !== null ? $provider->controls($provider->row($key) ?? []) : [];
        $opened = json_decode(self::text($post, self::FIELD_CONTROLS), true);
        $opened = is_array($opened) ? $opened : $stored;
        $changed = array_filter(array_combine(self::CONTROL_ACTIONS, array_map(static fn (string $field): string => self::text($post, $field), self::CONTROL_ACTIONS)), static fn (string $value): bool => $value !== '');
        $conflict = false;
        foreach (self::CONTROL_GROUPS as $fields) {
            $first = $fields[0];
            // Leer heißt bei Status und Veröffentlichung „unverändert“, beim geplanten Datum „keins“.
            if (!array_key_exists($first, $post) || ($first !== 'planned_date' && self::text($post, $first) === '')) {
                continue;
            }
            $value = self::controlValues($fields, $post);
            if ($value === self::controlValues($fields, $opened) || $value === self::controlValues($fields, $stored)) {
                continue;
            }
            $conflict = $conflict || self::controlValues($fields, $opened) !== self::controlValues($fields, $stored);
            $changed += $value;
        }

        return ['changed' => $changed === [] ? [] : $changed + ['workflow_comment' => self::text($post, 'workflow_comment')], 'conflict' => $conflict];
    }

    /**
     * @param list<string> $fields Datum und Uhrzeit oder ein einzelnes Feld
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    private static function controlValues(array $fields, array $values): array
    {
        $first = self::text($values, $fields[0]);
        $result = [$fields[0] => $first];
        if (isset($fields[1])) {
            // Ohne Uhrzeit gilt Mitternacht.
            $result[$fields[1]] = $first === '' ? '' : substr(self::text($values, $fields[1]) ?: '00:00', 0, 5);
        }

        return $result;
    }

    /** @return array<string, mixed>|null Rückfrage, weil Status oder Termine auf beiden Seiten geändert sind; null, wenn schon bestätigt */
    private function controlConflict(DraftKey $key, array $post, int $userId): ?array
    {
        return EditLockService::supports($key->type)
            ? EditLockService::getInstance()->changeConflict($key->type, $key->id, $post, $userId)
            : ['success' => false, 'code' => ContentDraftService::CODE_CHANGED, 'error' => ContentDraftService::text('busy')];
    }

    /**
     * Eingaben samt Antworten auf Rückfragen in die Fassung schreiben.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed> wie `ContentDraftService::save()`; bei einer Rückfrage dazu `draft_conflicts` und `draft_confirm`
     */
    private function store(DraftKey $key, array $post, int $userId, bool $autosave): array
    {
        $provider = $this->drafts->provider($key->type);
        if ($provider === null) {
            return ['success' => false, 'code' => ContentDraftService::CODE_UNAVAILABLE, 'error' => ContentDraftService::text('unavailable')];
        }
        $fields = $provider->formFields(array_diff_key($post, array_flip(self::FORM_FIELDS)));
        $units = DraftFields::units($provider);
        $compared = $this->drafts->compare($key, $userId);
        $current = $compared['fields'] ?? $provider->currentFields($key) ?? [];
        [$known, $read] = $this->lastRead($key, $post);
        if (($compared['code'] ?? '') === ContentDraftService::CODE_MISSING && $this->losesInput($provider, $current, $fields, $known, $read, $post)) {
            if (!$autosave) {
                $this->rememberRead($key, $post, null);
            }

            return $this->goneAnswer($provider, $current);
        }
        if (!$autosave && self::text($post, self::FIELD_CONFIRM) === DraftFields::version($provider, $current)) {
            foreach (array_intersect_key(self::choices($post, self::FIELD_INPUT_CHOICE, ['mine', 'theirs']), $units) as $name => $choice) {
                // Der Wert der anderen Person ist jetzt gelesen: Die eigene Eingabe ersetzt ihn, oder er bleibt.
                $read[$name] = DraftFields::checksum($provider, $units[$name], $current);
                $fields = $choice === 'theirs' ? array_diff_key($fields, array_flip($units[$name]['fields'])) : $fields;
            }
        }
        $locale = self::text($post, 'editor_locale') === 'en' ? 'en' : 'de';
        $result = $this->drafts->save($key, $fields, $userId, $locale, $known, $autosave, '', null, $read);
        if (!$result['success']) {
            return $result['code'] === ContentDraftService::CODE_CONFLICT ? $this->withQuestions($provider, $result, $fields, $this->currentFields($provider, $key, $userId)) : $result;
        }
        $this->rememberRead($key, $post, $autosave ? $result : null);

        $choices = $autosave ? [] : self::choices($post, self::FIELD_CHOICE, ['draft', 'published']);
        if ($choices !== [] && $result['draft'] !== null) {
            $merged = $this->drafts->merge($key, $userId, $result['version'], array_intersect_key($choices, array_flip($result['conflicts'])));

            return $merged + ['draft_stored' => true] + array_intersect_key($result, ['read' => 1, 'unseen' => 1]);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $result Antwort `draft_conflict` des Dienstes
     * @param array<string, mixed> $fields Eingaben
     * @param array<string, mixed> $current
     * @return array<string, mixed>
     */
    private function withQuestions(DraftProvider $provider, array $result, array $fields, array $current): array
    {
        $units = DraftFields::units($provider);
        $conflicts = [];
        foreach ($result['conflicts'] as $name) {
            $names = $units[$name]['fields'];
            $conflicts[$name] = ['group' => $units[$name]['group'], 'label' => ContentDraftService::unitLabel($name), 'conflict' => true, 'published' => DraftFields::pick($names, $current, []), 'draft' => DraftFields::pick($names, $fields, $current)];
        }

        return $result + ['draft_conflicts' => $this->describeUnits($provider, $conflicts), 'draft_confirm' => $result['version']];
    }

    /**
     * Version und Prüfsummen, von denen das Fenster ausgeht. Kam die Antwort des letzten automatischen Speicherns nicht an, gelten die
     * gemerkten: Sonst hielte das Fenster seine eigene Fassung für eine fremde.
     *
     * @param array<string, mixed> $post
     * @return array{string, array<string, string>}
     */
    private function lastRead(DraftKey $key, array $post): array
    {
        $known = self::text($post, self::FIELD_VERSION);
        $saved = $_SESSION[self::SESSION_KEY][(string) $key] ?? null;
        $session = self::text($post, EditLockService::FIELD_SESSION);
        if (is_array($saved) && $session !== '' && ($saved['session'] ?? '') === $session && $saved['version'] !== $known) {
            return [(string) $saved['version'], self::read([self::FIELD_READ => $saved['read']])];
        }

        return [$known, self::read($post)];
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed>|null $result Ergebnis des automatischen Speicherns. null nach einer Schaltfläche: Das Fenster lädt neu, und
     *        ein Autosave, der erst danach ankommt, darf sich nicht mehr auf die eigene Fassung berufen.
     */
    private function rememberRead(DraftKey $key, array $post, ?array $result): void
    {
        $session = self::text($post, EditLockService::FIELD_SESSION);
        if ($session === '' || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $saves = array_diff_key((array) ($_SESSION[self::SESSION_KEY] ?? []), [(string) $key => true]);
        $_SESSION[self::SESSION_KEY] = $result === null
            ? $saves
            : array_slice($saves, -19, null, true) + [(string) $key => ['session' => substr($session, 0, 32), 'version' => $result['version'], 'read' => self::encodeRead($result['read'])]];
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, mixed> $stored Ergebnis des Speicherns in die Fassung
     * @param array<string, string> $controls geänderte Angaben zu Status und Terminen
     * @return array<string, mixed>
     */
    private function publish(DraftKey $key, array $form, int $userId, array $stored, array $controls, \Closure $direct): array
    {
        $draft = $stored['draft'];
        if ($draft === null) {
            // Die Eingaben entsprechen dem veröffentlichten Stand; zu speichern bleiben höchstens Status und Termine.
            $provider = $this->drafts->provider($key->type);
            $without = array_flip([EditLockService::FIELD_VERSION, EditLockService::FIELD_CONFIRM, 'content_original', DraftFields::english('content') . '_original']);

            return ($controls === [] || $provider === null ? $stored : $direct(array_replace(array_diff_key($form, $without), $provider->controls($provider->row($key) ?? []), $controls, (array) $provider->currentFields($key)))) + ['id' => $key->id];
        }
        // Die Eingaben sind schon in der Fassung; abgelehnt ist nur das Veröffentlichen.
        $kept = static fn (array $error): array => ['details' => [...(array) ($error['details'] ?? []), ContentDraftService::text('kept')], 'draft_stored' => true] + $error;
        if ($stored['unseen'] !== []) {
            return $kept(['success' => false, 'code' => self::CODE_UNSEEN, 'type' => 'warning', 'error' => ContentDraftService::text('unseen', implode(', ', array_map(ContentDraftService::unitLabel(...), $stored['unseen'])))]);
        }
        $result = $this->drafts->publish($key, $userId, $draft->version, null, $controls);

        return ($result['success'] ? $result : $kept($result)) + ['id' => $key->id];
    }

    /** @return array<string, mixed> */
    private function savedAnswer(DraftKey $key, array $result, bool $changesControls): array
    {
        $notes = $result['draft'] !== null ? (array) $this->drafts->provider($key->type)?->notes($result['draft']->fields) : [];
        if ($changesControls) {
            $notes[] = ContentDraftService::text('note_controls');
        }

        return ['success' => true, 'id' => $key->id, 'message' => (string) $result['message'], 'details' => $notes];
    }

    /** @return array<string, mixed>|null Fehlerantwort, wenn das Formular von einer Fassung ausgeht, die inzwischen verworfen wurde */
    private function draftIsGone(DraftKey $key, array $post, string $known): ?array
    {
        $locale = self::text($post, 'editor_locale') === 'en' ? 'en' : 'de';
        $provider = $this->drafts->provider($key->type);
        $published = $provider?->currentFields($key);
        if ($provider === null || $published === null || !EditLockService::differs($known, DraftFields::version($provider, $published), $locale)) {
            return null;
        }
        // Hat sich auch die veröffentlichte Fassung geändert, zeigt das direkte Speichern den genaueren Vergleich.
        $base = self::text($post, EditLockService::FIELD_VERSION);
        if ($base !== '' && EditLockService::supports($key->type) && EditLockService::differs($base, EditLockService::getInstance()->version($key->type, $key->id), $locale)) {
            return null;
        }

        $this->rememberRead($key, $post, null);

        return $this->goneAnswer($provider, $published);
    }

    /**
     * Ist die Fassung weg, von der das Fenster ausgeht, und stünden Eingaben daraus nirgends mehr?
     *
     * @param array<string, mixed> $published
     * @param array<string, mixed> $input
     * @param array<string, string> $read
     * @param array<string, mixed> $post
     */
    private function losesInput(DraftProvider $provider, array $published, array $input, string $known, array $read, array $post): bool
    {
        $locale = self::text($post, 'editor_locale') === 'en' ? 'en' : 'de';
        if (!EditLockService::differs($known, DraftFields::version($provider, $published), $locale)) {
            return false;
        }
        $input = $provider->completeInput($input, $published);
        foreach (DraftFields::units($provider) as $name => $unit) {
            $mine = DraftFields::pick($unit['fields'], $input, $published);
            if (in_array($unit['group'], [$locale, 'shared'], true) && !DraftFields::same($provider, $unit['fields'], $mine, $published) && ($read[$name] ?? '') === DraftFields::checksum($provider, $unit, $mine)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $published
     * @return array<string, mixed> Das nächste Speichern vergleicht mit dem veröffentlichten Stand und übernimmt damit alle Eingaben.
     */
    private function goneAnswer(DraftProvider $provider, array $published): array
    {
        return ['success' => false, 'code' => ContentDraftService::CODE_MISSING, 'error' => ContentDraftService::text('missing_input'),
            'draft_version' => DraftFields::version($provider, $published), 'draft_read' => DraftFields::checksums($provider, $published)];
    }

    /** @return array<string, mixed>|null Ablehnung, bevor irgendetwas belegt oder verglichen wird */
    private function forbidden(DraftKey $key, int $userId): ?array
    {
        $provider = $this->drafts->provider($key->type);
        $row = $provider?->row($key);

        return $provider === null || $row === null || $provider->canEdit($row, $userId) ? null : ['success' => false, 'code' => ContentDraftService::CODE_FORBIDDEN, 'error' => ContentDraftService::text('forbidden')];
    }

    /** @return array<string, mixed>|null Konflikt, wenn eine andere Person den Inhalt gerade bearbeitet */
    private function lockConflict(DraftKey $key, array $post, int $userId): ?array
    {
        return EditLockService::supports($key->type) ? EditLockService::getInstance()->lockConflict($key->type, $key->id, $post, $userId) : null;
    }

    /** @return array<string, mixed> Felder, wie sie die Fassung jetzt enthält; ohne Fassung die veröffentlichten */
    private function currentFields(DraftProvider $provider, DraftKey $key, int $userId): array
    {
        return $this->drafts->compare($key, $userId)['fields'] ?? $provider->currentFields($key) ?? [];
    }

    // ── Weitere Aktionen ────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function discard(DraftKey $key, array $post, int $userId): array
    {
        return $this->forbidden($key, $userId) ?? $this->lockConflict($key, $post, $userId) ?? $this->drafts->discard($key, $userId, self::text($post, self::FIELD_VERSION));
    }

    /**
     * Einzelne Felder ersetzen, etwa aus einer früheren Version oder beim Übertragen in die andere Sprache. Alles andere bleibt.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public function replace(DraftKey $key, array $post, array $fields, int $userId): array
    {
        $refused = $this->forbidden($key, $userId) ?? $this->lockConflict($key, $post, $userId);
        if ($refused !== null) {
            return $refused;
        }
        $provider = $this->drafts->available() ? $this->drafts->provider($key->type) : null;
        if ($provider === null) {
            return ['success' => false, 'code' => ContentDraftService::CODE_UNAVAILABLE, 'error' => ContentDraftService::text('unavailable')];
        }
        $compared = $this->drafts->compare($key, $userId);

        return $this->drafts->save($key, $fields, $userId, '', $compared['version'] ?? $provider->currentVersion($key));
    }

    // ── Aufbereitung ────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string, array<string, mixed>> $units
     * @return array<string, array{group: string, label: string, conflict: bool, segments: list<array{op: string, text: string}>|null, blocks: array<string, mixed>|null}> `published` → `draft`
     */
    private function describeUnits(DraftProvider $provider, array $units): array
    {
        $diff = PostRevisionService::getInstance();
        $described = [];
        foreach ($units as $name => $unit) {
            $isBlocks = in_array($name, ['content', DraftFields::english('content')], true);
            [$before, $after] = $isBlocks ? ['', ''] : [$provider->describe($name, $unit['published']), $provider->describe($name, $unit['draft'])];
            $blocks = $isBlocks ? $diff->diffEditorContent((string) ($unit['published'][$name] ?? ''), (string) ($unit['draft'][$name] ?? '')) : null;
            // Ein leerer Vergleich ließe rätseln, was sich geändert hat.
            $formal = $blocks !== null ? $blocks['stats']['added'] + $blocks['stats']['removed'] + $blocks['stats']['changed'] === 0 : $before === $after;
            $described[$name] = [
                'group' => (string) $unit['group'],
                'label' => (string) $unit['label'],
                'conflict' => (bool) $unit['conflict'],
                'segments' => $isBlocks ? null : ($formal ? [['op' => 'eq', 'text' => ContentDraftService::text('diff.formal')]] : $diff->diffText($before, $after)),
                'blocks' => $blocks !== null && $formal ? ['blocks' => [], 'note' => ContentDraftService::text('diff.formal')] + $blocks : $blocks,
            ];
        }

        return $described;
    }

    /**
     * @param array<string, array<string, mixed>> $units
     * @return array{fields: list<array<string, mixed>>, content: list<array<string, mixed>>, has_changes: bool}
     */
    private function comparison(DraftProvider $provider, array $units): array
    {
        $comparison = ['fields' => [], 'content' => [], 'has_changes' => $units !== []];
        foreach ($this->describeUnits($provider, $units) as $name => $unit) {
            if ($unit['blocks'] !== null) {
                $comparison['content'][] = ['field' => $name, 'label' => $unit['label']] + $unit['blocks'];
            } else {
                $comparison['fields'][] = ['field' => $name, 'label' => $unit['label'], 'segments' => $unit['segments']];
            }
        }

        return $comparison;
    }

    /** @param array<string, mixed> $row */
    private function info(?ContentDraft $draft, array $row): string
    {
        $audience = self::audience($row);
        $sentences = [ContentDraftService::text('info'), $audience === 'none' ? '' : ContentDraftService::text($audience === 'public' ? 'info_public' : 'info_stored')];
        if ($draft !== null) {
            $time = strtotime($draft->updatedAt);
            $db = Database::instance();
            $user = $draft->updatedBy > 0 ? $db->get_row("SELECT display_name, username FROM {$db->getPrefix()}users WHERE id = ? LIMIT 1", [$draft->updatedBy]) : null;
            $name = trim((string) ($user->display_name ?? '')) ?: trim((string) ($user->username ?? ''));
            $sentences[] = ContentDraftService::text($name !== '' ? 'info_saved' : 'info_saved_anonymous', $time !== false ? date('d.m.Y H:i', $time) : $draft->updatedAt, $name);
        }

        return implode(' ', array_filter($sentences, static fn (string $sentence): bool => $sentence !== ''));
    }

    /**
     * Wer sieht die gespeicherte Fassung? `public`, `scheduled` (erst zum Termin), `private` oder `none` (nicht mehr veröffentlicht)
     *
     * @param array<string, mixed> $row
     */
    private static function audience(array $row): string
    {
        $status = (string) ($row['status'] ?? '');
        if ($status !== ContentStatus::PUBLISHED) {
            return ContentStatus::isPublishing($status) ? 'private' : 'none';
        }
        $publishedAt = strtotime((string) ($row['published_at'] ?? ''));

        return $publishedAt !== false && $publishedAt > time() ? 'scheduled' : 'public';
    }

    /** @param array<string, string> $checksums */
    private static function encodeRead(array $checksums): string
    {
        return implode(' ', array_map(static fn (string $name, string $checksum): string => $name . ':' . $checksum, array_keys($checksums), $checksums));
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, string>
     */
    private static function read(array $post): array
    {
        preg_match_all('/([\w.-]+):([0-9a-f]{12})(?= |$)/', self::text($post, self::FIELD_READ), $matches);

        return array_combine($matches[1], $matches[2]);
    }

    /** @param array<string, mixed> $post */
    private static function target(array $post): string
    {
        // „Planen“ und „Veröffentlichen“ nennen kein Ziel, meinen aber immer den Beitrag selbst.
        $target = self::text($post, self::FIELD_TARGET) ?: (self::text($post, 'publish_intent') !== '' ? self::TARGET_PUBLISH : self::text($post, self::FIELD_PENDING));

        return $target === self::TARGET_DRAFT ? self::TARGET_DRAFT : self::TARGET_PUBLISH;
    }

    /**
     * @param array<string, mixed> $post
     * @param list<string> $allowed
     * @return array<string, string>
     */
    private static function choices(array $post, string $field, array $allowed): array
    {
        return array_filter(is_array($post[$field] ?? null) ? $post[$field] : [], static fn (mixed $choice): bool => in_array($choice, $allowed, true));
    }

    /** @param array<string, mixed> $post */
    private static function text(array $post, string $field): string
    {
        return is_scalar($post[$field] ?? null) ? trim((string) $post[$field]) : '';
    }
}
