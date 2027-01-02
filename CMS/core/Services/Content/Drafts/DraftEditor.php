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
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentFormFields;
use CMS\Services\Content\ContentLock;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\EditVersionGuard;
use CMS\Services\PostRevisionService;
use CMS\Services\ReusableBlocks\ReusableBlockService;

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
    /** Prüfsummen der fremden Werte, die eine Rückfrage zu den Eingaben zeigt; nur sie darf die Antwort überschreiben */
    public const FIELD_CONFIRM = 'draft_confirm';
    /** Je Feld `mine` oder `theirs`: eigene Eingabe gegen die Arbeitsfassung einer anderen Person */
    public const FIELD_INPUT_CHOICE = 'draft_input_choice';
    /** Dazu je Feld die Prüfsumme der gezeigten eigenen Eingabe; „theirs“ verwirft nur sie */
    public const FIELD_INPUT_SHOWN = 'draft_input_shown';
    /** Je Feld `draft` oder `published`: Arbeitsfassung gegen die veröffentlichte Fassung */
    public const FIELD_CHOICE = 'draft_choice';
    /** Dazu je Feld die Prüfsumme der beiden gezeigten Werte */
    public const FIELD_CHOICE_SHOWN = 'draft_choice_shown';

    /** Prüfsummen der Felder, die der Vergleich nach einem abgelehnten Verwerfen zeigt; das nächste Verwerfen darf sie treffen */
    public const FIELD_COMPARED = 'draft_compared';

    /** Prüfsummen der Werte, die das Fenster zeigt, je Einheit; mit `DraftFields::MARK`, was nur in der Arbeitsfassung steht */
    public const FIELD_READ = 'draft_read';
    /** Status und Termine beim Öffnen des Formulars; `{}`, wenn es sie nicht gemeldet hat und trotzdem weiter zeigt */
    public const FIELD_CONTROLS = 'draft_controls';
    /** Absicht hinter dem abgelehnten Speichern (`publish_intent`); sie gilt weiter, wenn die Antwort auf die Rückfrage selbst keine nennt */
    public const FIELD_INTENT = 'publish_intent_pending';
    /** Schaltfläche der Freigabe: `submit`, `approve`, `return`, `withdraw`, `preview_link` oder `preview_revoke`, bei Links mit Sprache (`preview_link:en`) */
    public const FIELD_WORKFLOW = 'draft_workflow';
    /** Kommentar für Einreichen, Freigeben und Zurückgeben */
    public const FIELD_COMMENT = 'draft_comment';
    /** Freigabepflicht: Stand der Vorlagen des Inhalts beim Öffnen */
    public const FIELD_TEMPLATES = 'reviewed_templates';
    /** Anhang an den Feldnamen eines Editor.js-Inhalts, z. B. `content_untouched`: Der Editor hat ihn geladen, aber niemand hat ihn bearbeitet */
    public const UNTOUCHED = '_untouched';

    public const FORM_FIELDS = [self::FIELD_VERSION, self::FIELD_TARGET, self::FIELD_PENDING, self::FIELD_CONFIRM, self::FIELD_INPUT_CHOICE, self::FIELD_INPUT_SHOWN, self::FIELD_CHOICE, self::FIELD_CHOICE_SHOWN, self::FIELD_COMPARED, self::FIELD_READ, self::FIELD_CONTROLS, self::FIELD_INTENT, self::FIELD_WORKFLOW, self::FIELD_COMMENT, self::FIELD_TEMPLATES];

    public const TARGET_DRAFT = 'draft';
    public const TARGET_PUBLISH = 'publish';

    /** Im Fenster stehen nicht alle Änderungen, die beim Veröffentlichen erscheinen würden */
    public const CODE_UNSEEN = 'draft_unseen';

    /** Eintrag neben den Prüfsummen der Einheiten in `draft_read`: Stand der eingebundenen Vorlagen */
    private const READ_TEMPLATES = 'reusable-blocks';
    private const WORKFLOW_STEPS = ['submit', 'approve', 'return', 'withdraw', 'emergency', 'publish', 'preview_link', 'preview_revoke'];
    /** So lange gilt der Link hinter „Vorschau“ im Editor; er ist nur für das neue Fenster gedacht */
    private const OWN_PREVIEW_SECONDS = 900;

    private const SESSION_KEY = 'content_draft_saves';
    /** Fenster, die mit einer Schaltfläche gespeichert oder verworfen haben => Antwort auf einen Autosave, der erst danach ankommt */
    private const CLOSED_KEY = 'content_draft_closed';
    /** Inhalt und Konto => Prüfsummen der Werte, die diese Person zuletzt selbst gesichert hat */
    private const OWN_KEY = 'content_draft_own';

    private readonly ContentDraftService $drafts;
    /** Stand der Vorlagen, den die Seite nach einer Ablehnung in `changedTemplates()` zeigt */
    private static ?string $shownTemplates = null;
    /** @var array<string, DraftProvider|null> Bei Einträgen und Sprachfassungen legt jede Anfrage beim Dienst einen neuen an */
    private array $providers = [];

    /** Entscheidet {@see decide()} ohne Editorformular? */
    private bool $formless = false;

    public function __construct(?ContentDraftService $drafts = null)
    {
        $this->drafts = $drafts ?? ContentDraftService::getInstance();
    }

    private function provider(DraftKey $key): ?DraftProvider
    {
        return $this->providers[(string) $key] ??= $this->drafts->providerFor($key);
    }

    /**
     * Veröffentlichter Stand aus der schon gelesenen Zeile.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function published(DraftProvider $provider, DraftKey $key, array $row): array
    {
        return ($provider instanceof AbstractDraftProvider ? $provider->rowFields($key, $row) : $provider->currentFields($key)) ?? [];
    }

    // ── Laden ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Angaben für die Editoransicht; null, wenn es für diesen Inhalt keine Arbeitsfassung geben kann.
     *
     * @param array<string, mixed>|null $post Formular beim erneuten Anzeigen
     * @param array<string, mixed>|null $result abgelehntes Ergebnis von `save()`; mit `draft_stored` zeigt der Editor die Fassung statt der Eingaben
     * @param bool $localeSwitch Das Formular zeigt jetzt die andere Sprache, frisch aus dem gespeicherten Stand
     * @param string $locale Sprache, die der Editor zeigt; der Hinweis nennt die Änderungen an der anderen
     * @param array<string, mixed>|null $row Zeile des Inhalts wie aus `DraftProvider::row()`, wenn die Ansicht sie eben gelesen hat
     * @return array{exists: bool, readable: bool, version: string, read: string, controls: string, fields: array<string, mixed>, changes: array<string, string>, can_publish: bool, held: bool, live: bool, scheduled: bool, expired: bool, info: string, updated_at: string, comparison: array<string, mixed>, compare_open: bool, compared: string, conflicts: array<string, array<string, mixed>>, shown: string, notes: list<string>, input_conflicts: array<string, array<string, mixed>>, confirm: string, input_shown: string, settings_confirm: string, answer_target: string, pending: string, review: array<string, mixed>|null, preview: bool, comment: string}|null
     */
    public function state(DraftKey $key, int $userId, ?array $post = null, ?array $result = null, bool $localeSwitch = false, string $locale = 'de', ?array $row = null): ?array
    {
        $provider = $this->drafts->available() ? $this->provider($key) : null;
        $row ??= $provider?->row($key);
        if ($provider === null || $row === null || !$provider->canEdit($row, $userId)) {
            return null;
        }
        // Den Stand vor den Daten lesen: Speichert dazwischen jemand, fällt das beim Speichern auf.
        $published = self::published($provider, $key, $row);
        $compared = $this->drafts->compare($key, $userId, null, $provider, $published);
        $draft = $compared['draft'] ?? null;
        $unreadable = $draft === null && ($compared['code'] ?? '') === ContentDraftService::CODE_INVALID;
        $fields = $compared['fields'] ?? $published;
        // „Gespeichert“ gilt nur, wenn der Editor den Stand zeigen kann. Sonst stehen die Eingaben da, und mit ihnen gilt, was das Fenster
        // gelesen hat. Ohne Unterschied bleibt keine Fassung übrig, der Stand ist dann der veröffentlichte.
        $input = empty($result['draft_stored']) || $unreadable ? $post : null;
        $input = $input !== null && isset($result['draft_read']) ? [self::FIELD_READ => $result['draft_read']] + $input : $input;
        $asked = $input === null || isset($result['draft_conflicts']) ? $result ?? [] : $this->openQuestions($provider, $key, $input, $fields, $published, $localeSwitch);
        $questions = $asked['draft_conflicts'] ?? [];
        $supported = $draft !== null || $provider->supports($key, $row);
        // Ein abgelehntes Formular mit Angaben zur Arbeitsfassung behält sie samt Schaltflächen: Sonst ginge das nächste Speichern, etwa
        // nach dem Wiederherstellen aus dem Papierkorb, unbemerkt an der Arbeitsfassung vorbei.
        if (!$supported && !$unreadable && $questions === [] && ($result === null || $post === null || self::text($post, self::FIELD_VERSION) === '')) {
            return null;
        }
        $status = (string) ($row['status'] ?? '');
        $open = array_filter($compared['units'] ?? [], static fn (array $unit): bool => $unit['conflict']);

        return [
            'type' => $key->type,
            'id' => $key->id,
            'locale' => $key->locale,
            'exists' => $draft !== null || $unreadable,
            'readable' => !$unreadable,
            'version' => ($input !== null ? self::text($input, self::FIELD_VERSION) : '') ?: DraftFields::version($provider, $key, $fields),
            'read' => self::encodeRead($this->shownChecksums($provider, $key, $fields, $published, $input, $localeSwitch) + self::templateState($provider, $row, $key)),
            // Status und Termine stehen nach jeder Ablehnung aus den Eingaben da. Der jetzige Stand ist dann nicht der gelesene.
            'controls' => $post !== null ? (self::text($post, self::FIELD_CONTROLS) ?: '{}') : (string) json_encode($provider->controls($row)),
            'fields' => $compared['fields'] ?? [],
            'changes' => array_column(self::named($compared['units'] ?? []), 'label', 'name'),
            'can_publish' => $provider->canPublish($row, $userId),
            'held' => $this->drafts->heldByGate($key, $userId, $provider, $row) || $this->drafts->heldByRules($key, $userId, $provider, $row) === 'all',
            'live' => ContentDraftService::audience($row) === 'public',
            'scheduled' => ContentDraftService::audience($row) === 'scheduled',
            'expired' => !ContentStatus::isPublishing($status),
            'info' => $this->info($draft, $row, $compared['units'] ?? [], $locale),
            'updated_at' => $draft->updatedAt ?? '',
            'comparison' => $this->comparison($provider, $compared['units'] ?? []),
            'compare_open' => ($result['code'] ?? '') === self::CODE_UNSEEN || !empty($result['draft_compare']),
            'compared' => !empty($result['draft_compare']) ? self::encodeRead(array_intersect_key(DraftFields::checksums($provider, $key, $fields, $published), $compared['units'] ?? [])) : '',
            'conflicts' => $this->describeUnits($provider, $open),
            'shown' => self::encodeRead(array_column(self::named($open), 'shown', 'name')),
            'notes' => $draft !== null ? $provider->notes($compared['fields']) : [],
            'input_conflicts' => $questions,
            'confirm' => (string) ($asked['draft_confirm'] ?? ''),
            'input_shown' => (string) ($asked['draft_input_shown'] ?? ''),
            // Die Antwort zu Status und Terminen gilt weiter, während noch andere Fragen offen sind.
            // Fragt die Ansicht selbst nach, zählt die Antwort ihrer Schaltfläche: Ein gleichnamiges Feld dahinter ersetzte sie.
            'settings_confirm' => $post !== null && empty($result['edit_conflict']) && !isset($result[EditVersionGuard::CONFLICT]) ? EditLockService::confirmedControls($post) : '',
            'answer_target' => $supported ? self::TARGET_DRAFT : self::TARGET_PUBLISH,
            // Nach einem abgelehnten Schritt der Freigabe meint „Auswahl speichern“ die Arbeitsfassung, nie die Veröffentlichung.
            'pending' => $result !== null && $post !== null && empty($result['draft_compare']) ? (isset($result['draft_step']) ? self::TARGET_DRAFT : self::target($post)) : '',
            'review' => $unreadable ? null : $this->drafts->review($provider, $row, $draft, $key, $userId),
            'preview' => $draft !== null && $provider->workflowType($row) !== '',
            'comment' => $post !== null ? self::text($post, self::FIELD_COMMENT) : '',
        ];
    }

    /**
     * Offene Rückfragen zu Eingaben, die das Formular weiter zeigt, ohne dass gespeichert wurde: nach einer anderen Ablehnung, einer
     * Übernahme oder beim Sprachwechsel. Danach zählen nur noch die Fragen, die auch in der neuen Ansicht gelten.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $current
     * @param array<string, mixed> $published
     * @return array<string, mixed> wie `withQuestions()`
     */
    private function openQuestions(DraftProvider $provider, DraftKey $key, array $post, array $current, array $published, bool $localeSwitch): array
    {
        if ($localeSwitch) {
            $units = DraftFields::units($provider, self::text($post, 'editor_locale') === 'en' ? 'de' : 'en');
            $post[self::FIELD_CONFIRM] = self::encodeRead(array_intersect_key(self::read($post, self::FIELD_CONFIRM), $units));
        }

        return $this->withQuestions($provider, $key, [], $post, $provider->formFields(array_diff_key($post, array_flip(self::FORM_FIELDS))), $current, $published);
    }

    /**
     * Prüfsummen der Werte, die das gezeigte Formular als gelesen meldet. Bleiben Eingaben stehen, bleiben es auch deren Prüfsummen; beim
     * Sprachwechsel kommt die andere Sprache frisch aus dem gespeicherten Stand.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $published
     * @param array<string, mixed>|null $input
     * @return array<string, string>
     */
    private function shownChecksums(DraftProvider $provider, DraftKey $key, array $fields, array $published, ?array $input, bool $localeSwitch): array
    {
        $current = DraftFields::checksums($provider, $key, $fields, $published);
        if ($input === null) {
            return $current;
        }
        $read = self::read($input);
        if ($localeSwitch) {
            $other = self::text($input, 'editor_locale') === 'en' ? 'de' : 'en';
            $read = array_replace($read, array_intersect_key($current, array_filter(DraftFields::units($provider), static fn (array $unit): bool => $unit['group'] === $other)));
        }

        return $read;
    }

    /**
     * Stand der Vorlagen, die der Inhalt oder seine Arbeitsfassung einbindet; leer ohne Freigabepflicht, denn dann darf sie jeder ändern.
     *
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private static function templateState(DraftProvider $provider, array $row, DraftKey $key): array
    {
        $state = $provider->workflowType($row) !== '' ? ReusableBlockService::getInstance()->reviewState($key->type, $key->id) : '';

        return $state !== '' ? [self::READ_TEMPLATES => $state] : [];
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
        $provider = $this->provider($key);
        $result = $this->drafts->compare($key, $userId);

        return $result['success'] && $provider !== null
            ? ['success' => true, 'comparison' => $this->comparison($provider, $result['units'])]
            : ['success' => false, 'code' => $result['code'] ?? '', 'error' => (string) ($result['error'] ?? '')];
    }

    /**
     * Alle ausgefüllten Felder eines Stands zum Lesen (4.5.1), für Inhalte, zu denen es noch keine veröffentlichte Fassung gibt.
     *
     * @param array<string, mixed> $fields wie aus `DraftProvider::currentFields()`; das Recht am Inhalt hat der Aufrufer geprüft
     * @return array{fields: list<array{field: string, label: string, text: string}>, content: list<array{field: string, label: string, blocks: list<array{type: string, text: string}>}>}
     */
    public static function overview(DraftProvider $provider, string $type, array $fields): array
    {
        $overview = ['fields' => [], 'content' => []];
        $documents = $provider->documents();
        foreach (DraftFields::units($provider) as $name => $unit) {
            $label = ContentDraftService::unitLabel($name, $type);
            if (!in_array($name, $documents, true)) {
                $text = trim($provider->describe($name, DraftFields::pick($unit['fields'], $fields, [])));
                if ($text !== '') {
                    $overview['fields'][] = ['field' => $name, 'label' => $label, 'text' => $text];
                }
                continue;
            }
            $blocks = [];
            foreach (PostRevisionService::getInstance()->diffEditorContent('', (string) ($fields[$name] ?? ''))['blocks'] as $block) {
                $blocks[] = ['type' => (string) ($block['type_label'] ?? $block['type'] ?? ''), 'text' => implode('', array_column((array) ($block['segments'] ?? []), 'text'))];
            }
            if ($blocks !== []) {
                $overview['content'][] = ['field' => $name, 'label' => $label, 'blocks' => $blocks];
            }
        }

        return $overview;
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
        $provider = $this->provider($key);
        $row = $provider?->row($key);
        $refused = $this->forbidden($key, $userId, $row) ?? $this->closed($post) ?? $this->conflict($key, $post, $userId, row: $row);
        if ($refused !== null) {
            return $refused;
        }
        // Läuft jede Minute: Zeile und veröffentlichter Stand werden hier einmal gelesen und danach nur noch unter der Sperre.
        $published = $provider !== null && $row !== null ? self::published($provider, $key, $row) : null;
        $result = $this->store($key, $post, $userId, true, false, $published);
        if (!$result['success']) {
            return array_diff_key($result, ['draft_conflicts' => true, 'draft_confirm' => true, 'draft_input_shown' => true]);
        }
        $units = $result['draft'] !== null ? $this->drafts->compare($key, $userId, null, $published !== null ? $provider : null, $published)['units'] ?? [] : [];

        return [
            'success' => true,
            'id' => $key->id,
            'mode' => 'draft',
            'draft_version' => $result['version'],
            'draft_read' => self::encodeRead($result['read']),
            'draft' => $result['draft'] !== null ? ['info' => $this->info($result['draft'], (array) $row, $units, self::text($post, 'editor_locale')), 'changes' => array_column(self::named($units), 'label', 'name')] : null,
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
        $post = self::withIntent($post);
        $result = $this->changedTemplates($key, $post, $userId) ?? $this->saveForm($key, $post, $userId, $direct);
        if (!empty($result['success'])) {
            $this->close($post, ContentDraftService::CODE_CHANGED);
        }

        return $result;
    }

    /**
     * Jeder Wechsel zu „Veröffentlicht“ oder „Privat“ ist auch eine Freigabe, gleich ob der Inhalt eingereicht ist, zurückgezogen wurde oder
     * nie eingereicht war: Es zählt der Text der Vorlagen, den das Fenster gezeigt hat. Nennt das Formular keinen, gilt er als nicht gelesen.
     * Bei öffentlichen Inhalten zählen nur Vorlagen, die mit diesem Speichern dazukommen; die übrigen ändert niemand ohne Freigaberecht.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>|null
     */
    private function changedTemplates(DraftKey $key, array $post, int $userId): ?array
    {
        $provider = PublishGate::instance()->isActive() && self::target($post) !== self::TARGET_DRAFT ? $this->provider($key) : null;
        $row = $provider?->row($key) ?? [];
        if ($provider === null || $row === []) {
            return null;
        }
        $entity = $key->locale !== '' ? (array) ($row['entity'] ?? []) : $row;
        $status = (string) ($entity['status'] ?? '');
        $public = ContentStatus::isPublishing($status);
        $target = array_key_exists('status', $post) || !$public ? EditLockService::targetStatus($post) : (string) ($row['status'] ?? '');
        // Sprachfassungen erscheinen erst mit dem Inhalt.
        if (!ContentStatus::isPublishing($target) || ($key->locale !== '' && !$public)) {
            return null;
        }
        // Ohne Freigaberecht wird der Inhalt nur eingereicht.
        $workflow = ContentWorkflow::instance();
        $type = $provider->workflowType($row);
        if ($type === '' || PublishGate::instance()->hasStages($type) || !($status === ContentStatus::PENDING ? $workflow->canReview($type, $key->id, $userId) : $workflow->canPublish($type, $userId, (int) ($entity['author_id'] ?? 0)))) {
            return null;
        }
        $published = $public ? self::documents(self::published($provider, $key, $row), $provider->documents()) : null;

        return self::refuseUnseen($key->type, $key->id, self::documents($post, $provider->documents()), $post, $userId, $published);
    }

    /**
     * Dasselbe für einen neuen Inhalt, der sofort erscheinen soll.
     *
     * @param string $type Art des Inhalts wie in `DraftKey`
     * @param string $workflowType Art wie in `ContentWorkflow`; bei eigenen Einträgen der Inhaltstyp
     * @param array<string, mixed> $post
     * @return array<string, mixed>|null Ablehnung
     */
    public static function refuseNew(string $type, string $workflowType, array $post, int $userId): ?array
    {
        return PublishGate::instance()->isActive() && ContentStatus::isPublishing(EditLockService::targetStatus($post)) && ContentWorkflow::instance()->canPublish($workflowType, $userId, $userId)
            ? self::refuseUnseen($type, 0, self::documents($post, ['content', DraftFields::english('content')]), $post, $userId, null)
            : null;
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $names
     * @return list<string>
     */
    private static function documents(array $values, array $names): array
    {
        return array_values(array_filter(array_intersect_key($values, array_flip($names)), is_string(...)));
    }

    /**
     * @param list<string> $contents Texte aus dem Formular
     * @param array<string, mixed> $post
     * @param list<string>|null $published Texte, die schon öffentlich sind
     * @return array<string, mixed>|null
     */
    private static function refuseUnseen(string $type, int $id, array $contents, array $post, int $userId, ?array $published): ?array
    {
        $templates = ReusableBlockService::getInstance();
        if (!$templates->unseen(self::text($post, self::FIELD_TEMPLATES), $type, $id, $contents, $userId, $published)) {
            return null;
        }
        self::$shownTemplates = $templates->shownState($type, $id, $contents);

        return ['success' => false, 'code' => ContentDraftService::CODE_CHANGED, 'type' => 'warning', 'error' => ContentDraftService::text('publish_template')];
    }

    /**
     * Verstecktes Feld dazu für das Editorformular, auch für neue Inhalte (Nummer 0). Nach einer anderen Ablehnung gilt weiter der Stand,
     * den das Fenster beim Öffnen gezeigt hat.
     *
     * @param array<array-key, mixed>|null $post abgelehntes Formular
     */
    public static function templatesField(string $type, int $id, ?array $post = null): string
    {
        if (!PublishGate::instance()->isActive()) {
            return '';
        }
        $read = is_string($post[self::FIELD_TEMPLATES] ?? null) ? $post[self::FIELD_TEMPLATES] : null;
        $state = self::$shownTemplates ?? $read ?? ReusableBlockService::getInstance()->shownState($type, $id, [], false);

        return '<input type="hidden" name="' . self::FIELD_TEMPLATES . '" value="' . htmlspecialchars($state, ENT_QUOTES, 'UTF-8') . '">';
    }

    /**
     * „Meine Fassung speichern“ nach einem abgelehnten „Veröffentlichen“ oder „Planen“ meint weiterhin das. Sonst nähme das Formular eines
     * alten Entwurfsfensters einen inzwischen veröffentlichten Inhalt offline.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private static function withIntent(array $post): array
    {
        $intent = self::text($post, self::FIELD_INTENT);
        $answers = self::text($post, EditLockService::FIELD_CONFIRM) !== '' && self::text($post, self::FIELD_TARGET) === '' && self::text($post, 'publish_intent') === '';

        return $answers && in_array($intent, ['publish', 'schedule', 'submit'], true) ? ['publish_intent' => $intent] + $post : $post;
    }

    /** @return array<string, mixed> */
    private function saveForm(DraftKey $key, array $post, int $userId, \Closure $direct): array
    {
        // Schritte der Freigabe führt `workflow()` aus; wer sie nicht dorthin gibt, hat keine.
        if (self::text($post, self::FIELD_WORKFLOW) !== '') {
            return ['success' => false, 'code' => ContentDraftService::CODE_UNAVAILABLE, 'error' => ContentDraftService::text('review_unavailable')];
        }
        $form = array_diff_key($post, array_flip(self::FORM_FIELDS));
        $known = self::text($post, self::FIELD_VERSION);
        $toDraft = self::target($post) === self::TARGET_DRAFT;
        if ($known === '' || !$this->drafts->available()) {
            return $toDraft ? ['success' => false, 'code' => ContentDraftService::CODE_UNAVAILABLE, 'error' => ContentDraftService::text('unavailable')] : $direct($form);
        }
        $provider = $this->provider($key);
        $row = $provider?->row($key);
        $refused = $this->forbidden($key, $userId, $row);
        if ($refused !== null) {
            return $refused;
        }
        // Freigabepflicht: Auch „Aktualisieren“ aus einem älteren Fenster landet dann in der Arbeitsfassung.
        $rules = !$toDraft && $provider !== null && $row !== null ? $this->drafts->heldByRules($key, $userId, $provider, $row) : '';
        $held = $rules === 'all' || (!$toDraft && $provider !== null && $row !== null && $this->drafts->heldByGate($key, $userId, $provider, $row));
        $toDraft = $toDraft || $held;
        // Zeile und veröffentlichter Stand werden hier einmal gelesen und danach nur noch unter der Sperre.
        $published = null;
        $read = static function () use ($provider, $key, $row, &$published): ?array {
            return $published ??= $provider !== null && $row !== null ? self::published($provider, $key, $row) : null;
        };
        if (!$toDraft) {
            $draft = $this->drafts->find($key, $provider, $row !== null ? $read : null);
            if ($draft !== null && !$draft->readable) {
                return $direct($form);
            }
            // Vor dem Speichern: Sonst zöge die Ablehnung eine Einreichung zurück oder machte die prüfende Person zur Mitbearbeiterin.
            if ($draft?->status === ContentDraft::STATUS_PENDING) {
                return ['success' => false, 'code' => ContentDraftService::CODE_REVIEW, 'type' => 'warning', 'error' => ContentDraftService::text('publish_pending')];
            }
            // 4.6.1: Darf die Rolle nur eine Sprache veröffentlichen, entscheidet erst die Arbeitsfassung, welche sich ändert.
            if ($draft === null && $rules === '') {
                return $this->saveDirect($key, $post, $form, $userId, $direct, $row);
            }
        }

        $controls = $this->changedControls($key, $post, $row ?? []);
        $refused = $this->conflict($key, $post, $userId, $toDraft ? [] : $controls['conflicts'], row: $row);
        if ($refused !== null) {
            return $provider !== null && $row !== null ? $this->withFieldQuestions($provider, $key, $refused, $post, $userId) : $refused;
        }
        $result = $this->store($key, $post, $userId, false, published: $read());
        if (!$result['success']) {
            return $result;
        }

        return $toDraft
            ? $this->savedAnswer($key, $held ? ContentDraftService::heldAnswer($result) : $result, $controls['changed'] !== [])
            : $this->publish($key, $form, $userId, $result, $controls['changed'], $direct);
    }

    /**
     * Wer zu Status und Terminen gefragt wird, soll die Fragen zu den Texten nicht erst nach der Antwort bekommen.
     *
     * @param array<string, mixed> $refused
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function withFieldQuestions(DraftProvider $provider, DraftKey $key, array $refused, array $post, int $userId): array
    {
        [$current, $published] = $this->currentFields($provider, $key, $userId);
        $input = $this->writable($provider, $key, $provider->row($key), $userId, $provider->formFields(array_diff_key($post, array_flip(self::FORM_FIELDS))), $current);
        [$fields, $read] = $this->answered($provider, $key, $post, $current, $input, $this->lastRead($key, $post)[1]);
        $merged = DraftFields::mergeRead($provider, $key, DraftFields::units($provider, self::editedLocale($key, $post)), $current, $provider->completeInput($fields, $current), $read, $published, $this->own($key, $userId));

        return $merged['conflicts'] === [] ? $refused : $this->withQuestions($provider, $key, $refused + ['conflicts' => $merged['conflicts']], $post, $input, $current, $published);
    }

    /**
     * Status und Termine, die dieses Fenster geändert hat. Was es unverändert zurückschickt, zählt nicht: Seit dem Öffnen kann jemand den
     * Inhalt zurückgezogen oder im Kalender verschoben haben.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $row
     * @return array{changed: array<string, string>, conflicts: list<array{label: string, stored: string, mine: string}>} `conflicts`: Angaben,
     *         die inzwischen auch jemand anders geändert hat
     */
    private function changedControls(DraftKey $key, array $post, array $row): array
    {
        $provider = $this->provider($key);
        $stored = $provider !== null ? $provider->controls($row) : [];
        $opened = json_decode(self::text($post, self::FIELD_CONTROLS), true);
        // Was sich nicht lesen lässt, hat das Fenster nicht gelesen: Jede Abweichung ist dann eine Rückfrage wert.
        $opened = is_array($opened) ? $opened : [];
        $changed = [];
        foreach ($provider?->controlActions() ?? [] as $field) {
            $changed += array_filter([$field => self::text($post, $field)], static fn (string $value): bool => $value !== '');
        }
        $post = array_key_exists('status', $post) ? ['status' => EditLockService::targetStatus($post)] + $post : $post;
        $conflicts = [];
        foreach ($provider?->controlUnits() ?? [] as $name => ['fields' => $fields, 'clearable' => $clearable]) {
            $first = $fields[0];
            $value = self::controlValues($fields, $post);
            if (!array_key_exists($first, $post) || (!$clearable && implode('', $value) === '')) {
                continue;
            }
            [$read, $current] = [self::controlValues($fields, $opened), self::controlValues($fields, $stored)];
            if ($value === $current || ($value === $read && array_key_exists($first, $opened))) {
                continue;
            }
            if ($read !== $current) {
                $conflicts[] = ['label' => ContentDraftService::text('control.' . $name), 'stored' => $provider->describeControl($name, $current), 'mine' => $provider->describeControl($name, $value)];
            }
            $changed += $value;
        }

        return ['changed' => $changed === [] ? [] : $changed + ['workflow_comment' => self::text($post, 'workflow_comment')], 'conflicts' => $conflicts];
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
            // Ohne Uhrzeit gilt Mitternacht. Eine Uhrzeit ohne Tag bleibt stehen, die Prüfung verlangt dann das Datum.
            $result[$fields[1]] = substr(self::text($values, $fields[1]) ?: ($first === '' ? '' : '00:00'), 0, 5);
        }

        return $result;
    }

    /**
     * Rückfrage, weil eine andere Person den Inhalt gerade bearbeitet oder Status und Termine auf beiden Seiten geändert sind.
     *
     * @param list<array{label: string, stored: string, mine: string}> $controls
     * @param bool $saving false beim Verwerfen und Ersetzen: Dort wollte niemand die Eingaben speichern
     * @param array<string, mixed>|null $row aus `DraftProvider::row()`, wenn sie eben gelesen ist
     * @return array<string, mixed>|null
     */
    private function conflict(DraftKey $key, array $post, int $userId, array $controls = [], bool $saving = true, ?array $row = null): ?array
    {
        $version = self::locks($key) ? null : self::formVersion($this->provider($key), $key, $row);

        return EditLockService::getInstance()->draftConflict($key->locale === '' ? $key->type : EditLockService::TYPE_TRANSLATION, $key->id, $post, $userId, $controls, $saving, $version);
    }

    /** Gibt es für diesen Inhalt eine Bearbeitungssperre? Eine Fassung aus `content_translations` steht nicht in der Zeile, für die sie gilt. */
    private static function locks(DraftKey $key): bool
    {
        return $key->locale === '' && EditLockService::supports($key->type);
    }

    /** Stand des Inhalts, wie ihn ein eben geöffnetes Formular ohne Bearbeitungssperre nennt. */
    private static function formVersion(?DraftProvider $provider, DraftKey $key, ?array $row = null): string
    {
        return (string) ($provider instanceof AbstractDraftProvider ? ($row !== null ? $provider->versionOf($key, $row) : $provider->formVersion($key)) : $provider?->rowVersion($key));
    }

    /** Sprache, zu der die Texte des Formulars zählen; leer, wenn die Fassung selbst nur eine hat. */
    private static function editedLocale(DraftKey $key, array $post): string
    {
        return $key->locale !== '' ? '' : (self::text($post, 'editor_locale') === 'en' ? 'en' : 'de');
    }

    /**
     * Ohne Arbeitsfassung direkt speichern wie in 4.4. Zeigt das Fenster noch Werte einer Fassung, die inzwischen verworfen oder
     * veröffentlicht wurde, kommt vorher die Rückfrage je Feld.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $form ohne die Angaben zur Arbeitsfassung
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    private function saveDirect(DraftKey $key, array $post, array $form, int $userId, \Closure $direct, ?array $row): array
    {
        $locale = self::editedLocale($key, $post);
        $provider = $this->provider($key);
        $published = $provider instanceof AbstractDraftProvider ? $provider->editorFields($key, $row) : $provider?->currentFields($key);
        if ($provider === null || $published === null) {
            return $direct($form);
        }
        $input = $provider->completeInput($this->writable($provider, $key, $row, $userId, $provider->formFields($form), $published), $published);
        [$fields, $read] = $this->answered($provider, $key, $post, $published, $input, $this->lastRead($key, $post)[1]);
        $units = array_filter(DraftFields::units($provider, $locale), static fn (array $unit): bool => array_intersect_key(array_flip($unit['fields']), $published) !== []);
        $merged = DraftFields::mergeRead($provider, $key, $units, $published, $fields, $read, $published);
        $others = array_filter($units, static fn (array $unit): bool => !DraftFields::same($provider, $unit['fields'], $merged['fields'], DraftFields::pick($unit['fields'], $input, $published)));
        // Hat sich der Inhalt selbst geändert, zeigt das direkte Speichern den genaueren Vergleich.
        $base = self::text($post, EditLockService::FIELD_VERSION);
        $changed = static fn (): bool => self::locks($key)
            ? EditLockService::getInstance()->changedSince($key->type, $key->id, $base, $locale)
            : $base !== '' && $base !== self::formVersion($provider, $key);
        if (($merged['conflicts'] === [] && $others === []) || $changed()) {
            return $direct($form);
        }
        if ($merged['conflicts'] !== []) {
            $published = $provider->currentFields($key) ?? $published;
            $refused = $this->conflict($key, $post, $userId) ?? $this->drafts->inputConflict($merged['conflicts'], $read, DraftFields::version($provider, $key, $published), null, $key->type);

            return $this->withQuestions($provider, $key, $refused, $post, $input, $published, $published);
        }
        foreach ($others as $unit) {
            $form = array_replace($form, DraftFields::pick($unit['fields'], $merged['fields'], []));
        }

        return $direct($form);
    }

    /**
     * Eingaben ohne Felder, die das Konto nur lesen darf (4.6.1): Dazu stellt das CMS keine Rückfrage.
     *
     * @param array<string, mixed>|null $row
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    private function writable(DraftProvider $provider, DraftKey $key, ?array $row, int $userId, array $fields, array $stored): array
    {
        return ($row !== null ? $this->drafts->guard($provider, $key, $row, $userId) : null)?->strip($provider, $fields, $stored) ?? $fields;
    }

    /**
     * Antworten auf die Rückfrage zu den Eingaben. Sie gelten nur für die gezeigten Werte: Der fremde muss noch dastehen, und „theirs“
     * verwirft keinen Text, der erst danach ins Feld kam.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $current
     * @param array<string, mixed> $fields Eingaben
     * @return array<string, string> Einheit => `mine` oder `theirs`
     */
    private function answers(DraftProvider $provider, DraftKey $key, array $post, array $current, array $fields): array
    {
        // Wer für dasselbe Feld die veröffentlichte Fassung wählt, will auch die eigene Eingabe nicht.
        $published = array_map(static fn (string $choice): string => 'theirs', self::choices($post, self::FIELD_CHOICE, ['published']));
        $choices = array_intersect_key(self::choices($post, self::FIELD_INPUT_CHOICE, ['mine', 'theirs']) + $published, DraftFields::units($provider));
        $theirs = $this->unitChecksums($provider, $key, $choices, $current);
        $mine = $this->unitChecksums($provider, $key, $choices, $provider->completeInput($fields, $current) + $current);
        [$shown, $own] = [self::read($post, self::FIELD_CONFIRM), self::read($post, self::FIELD_INPUT_SHOWN)];

        return array_filter($choices, static fn (string $choice, string $name): bool => rtrim($shown[$name] ?? '', DraftFields::MARK) === $theirs[$name] && ($choice === 'mine' || ($own[$name] ?? '') === $mine[$name]), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Mit einer gültigen Antwort zählt der fremde Wert als gelesen: Die eigene Eingabe ersetzt ihn, oder er bleibt. Ohne eine bleibt die
     * Frage offen, auch wenn die Eingabe dem gleicht, was das Fenster früher einmal gelesen hat.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $current
     * @param array<string, mixed> $fields Eingaben
     * @param array<string, string> $read
     * @return array{array<string, mixed>, array<string, string>} Eingaben und gelesene Prüfsummen
     */
    private function answered(DraftProvider $provider, DraftKey $key, array $post, array $current, array $fields, array $read, bool $autosave = false): array
    {
        $units = DraftFields::units($provider);
        $answers = $autosave ? [] : $this->answers($provider, $key, $post, $current, $fields);
        foreach (array_intersect_key(self::read($post, self::FIELD_CONFIRM), $units) as $name => $shown) {
            $read[$name] = isset($answers[$name]) ? $shown : (str_ends_with($read[$name] ?? '', DraftFields::MARK) ? DraftFields::MARK : '');
            if (($answers[$name] ?? '') === 'theirs') {
                $fields = array_diff_key($fields, array_flip($units[$name]['fields']));
            }
        }

        return [$fields, $read];
    }

    /**
     * Eingaben samt Antworten auf Rückfragen in die Fassung schreiben.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed> wie `ContentDraftService::save()`; bei einer Rückfrage dazu `draft_conflicts`, `draft_confirm` und `draft_input_shown`
     */
    private function store(DraftKey $key, array $post, int $userId, bool $autosave, bool $keepSubmission = false, ?array $published = null): array
    {
        $provider = $this->provider($key);
        if ($provider === null) {
            return ['success' => false, 'code' => ContentDraftService::CODE_UNAVAILABLE, 'error' => ContentDraftService::text('unavailable')];
        }
        $input = $fields = $provider->formFields(array_diff_key($post, array_flip(self::FORM_FIELDS)));
        $row = RuleFlags::hasAreaRules() ? $provider->row($key) : null;
        $fields = ($row !== null ? $this->drafts->guard($provider, $key, $row, $userId) : null)?->onlySent($fields, $post) ?? $fields;
        $current = $this->currentFields($provider, $key, $userId, $published)[0];
        [$known, $read] = $this->lastRead($key, $post);
        [$fields, $read] = $this->answered($provider, $key, $post, $current, $fields, $read, $autosave);
        $choices = [];
        if (!$autosave) {
            $shown = self::read($post, self::FIELD_CHOICE_SHOWN);
            foreach (self::choices($post, self::FIELD_CHOICE, ['draft', 'published']) as $name => $choice) {
                $choices[$name] = [$choice, $shown[$name] ?? ''];
            }
        }
        $locale = self::editedLocale($key, $post);
        $result = $this->drafts->save($key, $fields, $userId, $locale, $known, $autosave, '', null, $read, $choices, $this->own($key, $userId), $keepSubmission);
        if (!$result['success']) {
            return $this->withQuestions($provider, $key, $result, $post, $input, ...$this->currentFields($provider, $key, $userId));
        }
        $this->rememberOwn($provider, $key, $userId, $current, $result);
        if ($autosave) {
            $this->rememberRead($key, $post, $result);
        } else {
            // Nach einer Schaltfläche lädt das Fenster den gespeicherten Stand; der gemerkte ist damit überholt.
            unset($_SESSION[self::SESSION_KEY][(string) $key]);
        }

        return $result;
    }

    /**
     * Fragen für die Ansicht. Schon gezeigte stehen samt gültiger Antwort wieder da, solange die Eingabe noch abweicht;
     * sonst fragte das nächste Speichern erneut nach ihnen.
     *
     * @param array<string, mixed> $result Antwort `ContentDraftService::inputConflict()` oder eine andere Ablehnung
     * @param array<string, mixed> $post
     * @param array<string, mixed> $fields Eingaben
     * @param array<string, mixed> $current
     * @param array<string, mixed> $published
     * @return array<string, mixed>
     */
    private function withQuestions(DraftProvider $provider, DraftKey $key, array $result, array $post, array $fields, array $current, array $published): array
    {
        $asked = array_flip($result['conflicts'] ?? []);
        $answers = array_diff_key($this->answers($provider, $key, $post, $current, $fields), $asked);
        $shown = self::read($post, self::FIELD_CONFIRM);
        $fields = $provider->completeInput($fields, $current) + $current;
        $units = array_filter(DraftFields::units($provider), static fn (array $unit, string $name): bool => isset($asked[$name]) || (isset($shown[$name]) && !DraftFields::same($provider, $unit['fields'], $fields, $current)), ARRAY_FILTER_USE_BOTH);
        if ($units === []) {
            return $result;
        }
        $conflicts = [];
        foreach ($units as $name => $unit) {
            $conflicts[$name] = ['group' => $unit['group'], 'label' => ContentDraftService::unitLabel($name, $key->type), 'conflict' => true, 'published' => DraftFields::pick($unit['fields'], $current, []), 'draft' => DraftFields::pick($unit['fields'], $fields, $current)];
        }

        $questions = $this->describeUnits($provider, $conflicts);
        foreach (array_intersect_key($answers, $questions) as $name => $choice) {
            $questions[$name]['choice'] = $choice;
        }

        return $result + ['draft_conflicts' => $questions, 'draft_confirm' => self::encodeRead(array_intersect_key(DraftFields::checksums($provider, $key, $current, $published), $units)),
            'draft_input_shown' => self::encodeRead($this->unitChecksums($provider, $key, $units, $fields))];
    }

    /**
     * @param array<string, mixed> $units Namen der Einheiten als Schlüssel
     * @param array<string, mixed> $fields
     * @return array<string, string>
     */
    private function unitChecksums(DraftProvider $provider, DraftKey $key, array $units, array $fields): array
    {
        return array_map(static fn (array $unit): string => DraftFields::checksum($provider, $key, $unit, $fields), array_intersect_key(DraftFields::units($provider), $units));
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
     * @param array<string, mixed> $result Ergebnis des automatischen Speicherns
     */
    private function rememberRead(DraftKey $key, array $post, array $result): void
    {
        $session = self::text($post, EditLockService::FIELD_SESSION);
        if ($session === '' || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $saves = array_diff_key((array) ($_SESSION[self::SESSION_KEY] ?? []), [(string) $key => true]);
        $_SESSION[self::SESSION_KEY] = array_slice($saves, -19, null, true) + [(string) $key => ['session' => substr($session, 0, 32), 'version' => $result['version'], 'read' => self::encodeRead($result['read'])]];
    }

    /** @return array<string, string> */
    private function own(DraftKey $key, int $userId): array
    {
        return (array) ($_SESSION[self::OWN_KEY][$key . '@' . $userId] ?? []);
    }

    /**
     * Was diese Person eben selbst gesichert hat. Zeigt eines ihrer Fenster den Wert noch, während in der Arbeitsfassung ein anderer steht,
     * fragt das nächste Speichern nach, statt weiter „gespeichert“ zu melden.
     *
     * @param array<string, mixed> $before Stand vor dem Speichern
     * @param array<string, mixed> $result
     */
    private function rememberOwn(DraftProvider $provider, DraftKey $key, int $userId, array $before, array $result): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE || $result['draft'] === null) {
            return;
        }
        $units = DraftFields::units($provider);
        $changed = array_diff_assoc($this->unitChecksums($provider, $key, $units, $result['draft']->fields), $this->unitChecksums($provider, $key, $units, $before));
        $entry = $key . '@' . $userId;
        $_SESSION[self::OWN_KEY] = array_slice(array_diff_key((array) ($_SESSION[self::OWN_KEY] ?? []), [$entry => true]), -19, null, true) + [$entry => $changed + $this->own($key, $userId)];
    }

    /**
     * Das Fenster lädt nach einer Schaltfläche neu. Ein Autosave daraus, der erst danach ankommt, brächte Verworfenes oder
     * Zurückgenommenes wieder.
     *
     * @param array<string, mixed> $post
     */
    private function close(array $post, string $code): void
    {
        $session = substr(self::text($post, EditLockService::FIELD_SESSION), 0, 32);
        if ($session !== '' && session_status() === PHP_SESSION_ACTIVE) {
            // Mit Buchstabe davor bleibt der Schlüssel Text, auch wenn die Kennung nur aus Ziffern besteht.
            $_SESSION[self::CLOSED_KEY] = array_slice((array) ($_SESSION[self::CLOSED_KEY] ?? []), -49, null, true) + ['s' . $session => $code];
        }
    }

    /** @return array<string, mixed>|null */
    private function closed(array $post): ?array
    {
        $code = $_SESSION[self::CLOSED_KEY]['s' . substr(self::text($post, EditLockService::FIELD_SESSION), 0, 32)] ?? null;

        return $code === null ? null : ['success' => false, 'code' => $code, 'error' => ContentDraftService::text($code === ContentDraftService::CODE_MISSING ? 'missing' : 'changed')];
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
            $provider = $this->provider($key);
            $without = array_flip([EditLockService::FIELD_VERSION, EditLockService::FIELD_CONFIRM, ...array_map(static fn (string $field): string => $field . '_original', $provider?->documents() ?? [])]);

            return ($controls === [] || $provider === null ? $stored : $direct(array_replace(array_diff_key($form, $without), $provider->controls($provider->row($key) ?? []), $controls, (array) $provider->currentFields($key)))) + ['id' => $key->id];
        }
        // Die Eingaben sind schon in der Fassung; abgelehnt ist nur das Veröffentlichen.
        if ($stored['unseen'] !== []) {
            return self::kept(['success' => false, 'code' => self::CODE_UNSEEN, 'type' => 'warning', 'error' => ContentDraftService::text('unseen', ContentDraftService::unitLabels($stored['unseen'], $key->type))]);
        }
        $result = $this->drafts->publish($key, $userId, $draft->version, null, $controls);
        if ($result['success'] && ($stored['locked_notice'] ?? '') !== '') {
            $result['message'] = $result['message'] . ' ' . $stored['locked_notice'];
        }

        return ($result['success'] ? $result : self::kept($result)) + ['id' => $key->id];
    }

    /** @return array<string, mixed> */
    private function savedAnswer(DraftKey $key, array $result, bool $changesControls): array
    {
        $notes = $result['draft'] !== null ? (array) $this->provider($key)?->notes($result['draft']->fields) : [];
        if ($changesControls) {
            $notes[] = ContentDraftService::text('note_controls');
        }

        return ['success' => true, 'id' => $key->id, 'message' => (string) $result['message'], 'details' => $notes];
    }

    /**
     * @param array<string, mixed>|null $row wenn sie schon gelesen ist
     * @return array<string, mixed>|null Ablehnung, bevor irgendetwas belegt oder verglichen wird
     */
    private function forbidden(DraftKey $key, int $userId, ?array $row = null): ?array
    {
        $provider = $this->provider($key);
        $row ??= $provider?->row($key);

        if ($provider === null || ($row !== null && $provider->canEdit($row, $userId))) {
            return null;
        }
        if (FieldGuard::outOfReach($userId, $key->type, $key->id)) {
            return ['code' => ContentDraftService::CODE_UNAVAILABLE] + FieldGuard::unreachable();
        }

        return $row === null ? null : ['success' => false, 'code' => ContentDraftService::CODE_FORBIDDEN, 'error' => ContentDraftService::text('forbidden')];
    }

    /**
     * Nur nach `forbidden()`: Das Recht zum Bearbeiten ist hier schon geprüft.
     *
     * @param array<string, mixed>|null $published veröffentlichter Stand, wenn er schon gelesen ist
     * @return array{array<string, mixed>, array<string, mixed>} Felder, wie sie die Fassung jetzt enthält, ohne Fassung die veröffentlichten;
     *         dazu die veröffentlichten
     */
    private function currentFields(DraftProvider $provider, DraftKey $key, int $userId, ?array $published = null): array
    {
        $published ??= $provider->currentFields($key) ?? [];

        return [$this->drafts->compare($key, $userId, null, $provider, $published)['fields'] ?? $published, $published];
    }

    // ── Weitere Aktionen ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Arbeitsfassung verwerfen, aber nichts, was das Fenster nicht gezeigt hat. Sonst nennt die Antwort die Felder und der Editor zeigt den
     * Vergleich; damit sind sie gesehen.
     *
     * @return array<string, mixed>
     */
    public function discard(DraftKey $key, array $post, int $userId): array
    {
        $result = $this->forbidden($key, $userId) ?? $this->conflict($key, $post, $userId, saving: false);
        if ($result !== null) {
            return $result;
        }
        $provider = $this->provider($key);
        $compared = $this->drafts->compare($key, $userId);
        if ($provider !== null && $compared['success']) {
            // Die Version des Fensters reicht nicht: Ein automatisches Speichern liefert die neue auch dann, wenn andere mitgeschrieben haben.
            $seen = [$this->lastRead($key, $post)[1], self::read($post, self::FIELD_CONFIRM), self::read($post, self::FIELD_COMPARED)];
            $now = array_intersect_key(DraftFields::checksums($provider, $key, $compared['fields'], $provider->currentFields($key) ?? []), $compared['units']);
            $unseen = array_filter($now, static fn (string $checksum, string $name): bool => array_filter($seen, static fn (array $read): bool => DraftFields::knows($read[$name] ?? '', $checksum)) === [], ARRAY_FILTER_USE_BOTH);
            if ($unseen !== []) {
                return ['success' => false, 'code' => ContentDraftService::CODE_CHANGED, 'type' => 'warning', 'error' => ContentDraftService::text('discard_unseen', ContentDraftService::unitLabels(array_keys($unseen), $key->type)), 'draft_compare' => true];
            }
        }
        $result = $this->drafts->discard($key, $userId, $compared['version'] ?? '-');
        if ($result['success']) {
            $this->close($post, ContentDraftService::CODE_MISSING);
        }

        return $result;
    }

    // ── Freigabe und Vorschau ───────────────────────────────────────────────────────────────────────────────────

    /**
     * Schritt der Freigabe aus dem Formular; leer, wenn eine andere Schaltfläche gedrückt wurde.
     *
     * @param array<string, mixed> $post
     */
    public static function workflowStep(array $post): string
    {
        return explode(':', self::text($post, self::FIELD_WORKFLOW))[0];
    }

    /**
     * Einreichen, freigeben, zurückgeben, zurückziehen und Vorschau-Links aus dem Editor. Abgelehnt bleiben alle Eingaben stehen.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed> mit `draft_step`; bei `draft_stored` zeigt der Editor die Fassung statt der Eingaben
     */
    public function workflow(DraftKey $key, array $post, int $userId): array
    {
        [$step, $locale] = explode(':', self::text($post, self::FIELD_WORKFLOW)) + [1 => ''];
        $provider = $this->drafts->available() ? $this->provider($key) : null;
        $row = $provider?->row($key);
        // Fehlt der Inhalt oder liegt er außerhalb des Bereichs, antworten alle Schritte gleich, auch ohne passende Version.
        $unreachable = $provider !== null ? $this->forbidden($key, $userId, $row) : null;
        if ($unreachable !== null && $unreachable['code'] === ContentDraftService::CODE_UNAVAILABLE) {
            return ['draft_step' => $step] + $unreachable;
        }
        $refused = match (true) {
            $provider === null || $row === null || $provider->workflowType($row) === '' => 'review_unavailable',
            !in_array($step, self::WORKFLOW_STEPS, true) => 'failed',
            self::text($post, self::FIELD_VERSION) === '' => 'missing_reload',
            default => '',
        };
        $result = $refused !== '' ? ['success' => false, 'code' => ContentDraftService::CODE_UNAVAILABLE, 'error' => ContentDraftService::text($refused)] : $this->forbidden($key, $userId, $row) ?? match ($step) {
            'submit' => $this->submit($provider, $key, $row, $post, $userId),
            // „Jetzt veröffentlichen“ und die Notfallfreigabe (4.5.1) verlangen dieselben Prüfungen wie eine Freigabe.
            'approve', 'emergency', 'publish' => $this->approve($provider, $key, $row, $post, $userId, $step),
            'return' => $this->typed($provider, $key, $row, $post, $userId)
                ? ['success' => false, 'code' => ContentDraftService::CODE_REVIEW, 'type' => 'warning', 'error' => ContentDraftService::text('review_typed')]
                : $this->drafts->returnToAuthor($key, $userId, self::text($post, self::FIELD_COMMENT)),
            'withdraw' => $this->withdraw($provider, $key, $row, $post, $userId),
            default => $this->previewLinks($provider, $key, $row, $post, $userId, $step, $locale),
        };
        // Beim Widerrufen und nach unveränderten Fenstern lädt der Editor neu wie nach jedem Speichern.
        if ($result['success']) {
            // Gibt es nach einer Freigabestufe noch weitere, bleibt die Fassung.
            $gone = in_array($step, ['approve', 'emergency', 'publish'], true) && ($result['published'] ?? true);
            $this->close($post, $gone ? ContentDraftService::CODE_MISSING : ContentDraftService::CODE_CHANGED);
        }

        return ['draft_step' => $step] + $result;
    }

    /**
     * Freigeben, zurückgeben oder veröffentlichen von einer Ansicht aus, die keine Eingabefelder für den Inhalt hat (4.5.1, Arbeitsseite).
     * Es zählen dieselben Prüfungen wie im Editor; offene Rückfragen zu Feldern lassen sich nur dort beantworten.
     *
     * @param array<string, mixed> $post FIELD_VERSION, FIELD_READ, FIELD_CONTROLS und FIELD_COMMENT
     * @return array<string, mixed>
     */
    public function decide(DraftKey $key, string $step, array $post, int $userId): array
    {
        if (!in_array($step, ['approve', 'return', 'emergency', 'publish'], true)) {
            return ['success' => false, 'code' => ContentDraftService::CODE_UNAVAILABLE, 'error' => ContentDraftService::text('failed')];
        }
        $this->formless = true;
        try {
            return $this->workflow($key, [self::FIELD_WORKFLOW => $step] + array_intersect_key($post, array_flip([self::FIELD_VERSION, self::FIELD_READ, self::FIELD_CONTROLS, self::FIELD_COMMENT])), $userId);
        } finally {
            $this->formless = false;
        }
    }

    /**
     * Hat diese Person seit dem Laden selbst etwas eingegeben? Was andere geändert haben, zählt nicht.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $post
     */
    private function typed(DraftProvider $provider, DraftKey $key, array $row, array $post, int $userId): bool
    {
        if ($this->formless) {
            return false;
        }
        [$current] = $this->currentFields($provider, $key, $userId);
        $input = $provider->completeInput($this->writable($provider, $key, $row, $userId, $provider->formFields(array_diff_key($post, array_flip(self::FORM_FIELDS))), $current), $current);
        $read = $this->lastRead($key, $post)[1];
        foreach (DraftFields::units($provider, self::editedLocale($key, $post)) as $name => $unit) {
            if (array_intersect_key($input, array_flip($unit['fields'])) === []) {
                continue;
            }
            $mine = DraftFields::pick($unit['fields'], $input, $current);
            if (rtrim($read[$name] ?? '', DraftFields::MARK) !== DraftFields::checksum($provider, $key, $unit, $mine) && !DraftFields::same($provider, $unit['fields'], $mine, $current)) {
                return true;
            }
        }

        return $this->changedControls($key, $post, $row)['changed'] !== [];
    }

    /**
     * Eingaben zuerst sichern, dann einreichen. Wie beim Veröffentlichen gehört dazu nur, was das Fenster gezeigt hat.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function submit(DraftProvider $provider, DraftKey $key, array $row, array $post, int $userId): array
    {
        $controls = $this->changedControls($key, $post, $row);
        $typed = $this->typed($provider, $key, $row, $post, $userId);
        $stored = $this->conflict($key, $post, $userId) ?? $this->store($key, $post, $userId, false, true);
        if (!$stored['success']) {
            return $stored;
        }
        $draft = $stored['draft'];
        if ($draft === null) {
            return ['success' => false, 'code' => ContentDraftService::CODE_UNCHANGED, 'type' => 'info', 'draft_stored' => true, 'error' => ContentDraftService::text('submit_unchanged')];
        }
        if ($stored['unseen'] !== []) {
            return $this->keptUnsubmitted($key, $post, $userId, $typed, ['success' => false, 'code' => self::CODE_UNSEEN, 'type' => 'warning', 'error' => ContentDraftService::text('submit_unseen', ContentDraftService::unitLabels($stored['unseen'], $key->type))]);
        }
        $result = $this->drafts->submit($key, $userId, $draft->version, self::text($post, self::FIELD_COMMENT));

        return $result['success'] ? $result + ['details' => [...$provider->notes($draft->fields), ...($controls['changed'] !== [] ? [ContentDraftService::text('note_controls')] : []), ...array_filter([$stored['locked_notice'] ?? ''])]] : $this->keptUnsubmitted($key, $post, $userId, $typed, $result);
    }

    /**
     * Nicht eingereicht, aber gespeichert: Mit eigenen Änderungen endet eine frühere Einreichung wie bei jedem Speichern, denn geprüft
     * würde sonst ein Text, den niemand eingereicht hat.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $error
     * @return array<string, mixed>
     */
    private function keptUnsubmitted(DraftKey $key, array $post, int $userId, bool $typed, array $error): array
    {
        $withdrawn = $typed && !empty($this->store($key, $post, $userId, false)['withdrawn']);
        $kept = self::kept($error);

        return $withdrawn ? ['details' => [...$kept['details'], ContentDraftService::text('saved_withdrawn')]] + $kept : $kept;
    }

    /**
     * Freigeben, was das Fenster zeigt, und nur das. Eigene Eingaben würden sonst ungeprüft mit veröffentlicht oder gingen verloren.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $post
     * @param string $step `approve`, `emergency` oder `publish`
     * @return array<string, mixed>
     */
    private function approve(DraftProvider $provider, DraftKey $key, array $row, array $post, int $userId, string $step = 'approve'): array
    {
        $compared = $this->drafts->compare($key, $userId);
        if (!$compared['success']) {
            return $compared;
        }
        // Zuerst: Eigene Eingaben bleiben stehen, und dieses Fenster könnte auch den neuen Stand nicht freigeben.
        if ($this->typed($provider, $key, $row, $post, $userId)) {
            return ['success' => false, 'code' => ContentDraftService::CODE_REVIEW, 'type' => 'warning', 'error' => ContentDraftService::text('review_typed')];
        }
        $read = $this->lastRead($key, $post)[1];
        // Alle Einheiten, nicht nur die geänderten: Auch eine zurückgenommene Änderung ist ein anderer Stand als der geprüfte.
        $now = DraftFields::checksums($provider, $key, $compared['fields'], $provider->currentFields($key) ?? []);
        if (array_filter($now, static fn (string $checksum, string $name): bool => !DraftFields::knows($read[$name] ?? '', $checksum), ARRAY_FILTER_USE_BOTH) !== []) {
            return ['success' => false, 'code' => ContentDraftService::CODE_CHANGED, 'type' => 'warning', 'error' => ContentDraftService::text('approve_changed'), 'draft_compare' => true, 'draft_stored' => true];
        }
        // Die Vorlagen gehören zum geprüften Stand: Ihren Text veröffentlicht die Freigabe mit.
        if (array_intersect_key($read, [self::READ_TEMPLATES => 1]) !== self::templateState($provider, $row, $key)) {
            return ['success' => false, 'code' => ContentDraftService::CODE_CHANGED, 'type' => 'warning', 'error' => ContentDraftService::text('approve_template'), 'draft_stored' => true];
        }
        $choices = self::choices($post, self::FIELD_CHOICE, ['draft', 'published']);
        if (in_array('published', $choices, true)) {
            return ['success' => false, 'code' => ContentDraftService::CODE_REVIEW, 'type' => 'warning', 'error' => ContentDraftService::text('review_choice')];
        }
        $refused = $choices === [] ? null : $this->store($key, $post, $userId, false, true);
        $comment = self::text($post, self::FIELD_COMMENT);
        $result = $refused !== null && !$refused['success'] ? $refused : match ($step) {
            'emergency' => $this->drafts->approveEmergency($key, $userId, $compared['version'], $comment),
            'publish' => $this->drafts->publishNow($key, $userId, $compared['version']),
            default => $this->drafts->approve($key, $userId, $compared['version'], $comment),
        };

        return $result['success'] ? $result : $result + ['draft_stored' => true];
    }

    /**
     * Zurückziehen; Eingaben im Formular kommen vorher in die Fassung.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function withdraw(DraftProvider $provider, DraftKey $key, array $row, array $post, int $userId): array
    {
        // Hat inzwischen jemand entschieden, bleibt alles, wie es ist, und die Eingaben stehen weiter im Editor.
        if ($this->drafts->find($key, $provider)?->status !== ContentDraft::STATUS_PENDING) {
            return ['success' => false, 'code' => ContentDraftService::CODE_REVIEW, 'type' => 'warning', 'error' => ContentDraftService::text('not_pending')];
        }
        $typed = $this->typed($provider, $key, $row, $post, $userId);
        if ($typed) {
            $stored = $this->conflict($key, $post, $userId) ?? $this->store($key, $post, $userId, false, true);
            if (!$stored['success']) {
                return $stored;
            }
            if ($stored['draft'] === null) {
                return ['success' => true, 'message' => (string) $stored['message']];
            }
        }

        $result = $this->drafts->withdraw($key, $userId);

        return $result['success'] || !$typed ? $result : self::kept($result);
    }

    /**
     * Abgelehnt, nachdem die Eingaben schon in der Arbeitsfassung stehen: Die Antwort sagt das, und der Editor zeigt die Fassung.
     *
     * @param array<string, mixed> $error
     * @return array<string, mixed>
     */
    private static function kept(array $error): array
    {
        return ['details' => [...(array) ($error['details'] ?? []), ContentDraftService::text('kept')], 'draft_stored' => true] + $error;
    }

    /**
     * Vorschau-Link der Arbeitsfassung erstellen oder alle widerrufen. Eingaben kommen vorher in die Fassung, sonst fehlten sie in der
     * Vorschau und nach dem Neuladen im Editor. Das ist ein gewöhnliches Speichern, auch für eine Einreichung, und die Antwort nennt es.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function previewLinks(DraftProvider $provider, DraftKey $key, array $row, array $post, int $userId, string $step, string $locale): array
    {
        $details = [];
        if ($this->typed($provider, $key, $row, $post, $userId)) {
            $stored = $this->conflict($key, $post, $userId) ?? $this->store($key, $post, $userId, false);
            if (!$stored['success']) {
                return $stored;
            }
            $details = $stored['draft'] === null ? [] : [ContentDraftService::text('kept'), ...(!empty($stored['withdrawn']) ? [ContentDraftService::text('saved_withdrawn')] : [])];
        }
        if ($step === 'preview_revoke') {
            $count = ContentWorkflow::instance()->revokePreviewLinks($provider->workflowType($row), $key->id, $userId, $key->locale);

            return ['success' => true, 'message' => ContentDraftService::text('preview_revoked', $count), 'details' => $details];
        }
        $link = $this->previewLink($key, $locale, $userId, ContentWorkflow::PREVIEW_TTL_SECONDS);

        return $link['success']
            ? ['success' => true, 'message' => ContentDraftService::text('preview_created', date('d.m.Y H:i', (int) strtotime((string) $link['expires_at'])), (string) $link['url']), 'details' => $details]
            : ($details !== [] ? ['details' => $details, 'draft_stored' => true] : []) + $link;
    }

    /**
     * Kurzlebige Vorschau der gespeicherten Arbeitsfassung für die Person im Editor.
     *
     * @param string $locale `de` oder `en`; bei einer Sprachfassung gilt ihre Sprache
     * @return array<string, mixed> `url` oder `error`
     */
    public function preview(DraftKey $key, string $locale, int $userId): array
    {
        return $this->forbidden($key, $userId) ?? $this->previewLink($key, $locale, $userId, self::OWN_PREVIEW_SECONDS);
    }

    /** @return array<string, mixed> */
    private function previewLink(DraftKey $key, string $locale, int $userId, int $ttl): array
    {
        $provider = $this->drafts->available() ? $this->provider($key) : null;
        $row = $provider?->row($key);
        $type = $row !== null ? $provider->workflowType($row) : '';
        $locale = $key->locale !== '' ? $key->locale : ($locale === 'en' ? 'en' : 'de');
        if ($type === '' || $this->drafts->previewRow($type, $key->id, $locale) === null) {
            return ['success' => false, 'code' => ContentDraftService::CODE_MISSING, 'error' => ContentDraftService::text($type === '' ? 'preview_unavailable' : 'preview_missing')];
        }

        return ContentWorkflow::instance()->createPreviewLink($type, $key->id, $userId, true, $locale, $ttl);
    }

    // ── Ersetzen ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Einzelne Felder ersetzen, etwa aus einer früheren Version oder beim Übertragen in die andere Sprache. Alles andere bleibt. Ersetzt
     * wird nur, was das Fenster gezeigt hat, und nichts, wenn es noch eine Arbeitsfassung zeigt, die es nicht mehr gibt. Ohne Fenster bleibt
     * auch jeder Text stehen, den nur die Arbeitsfassung enthält. Mit `draft_removed`
     * in der Antwort gab es danach keinen Unterschied zum veröffentlichten Stand mehr, und die Arbeitsfassung ist entfernt.
     *
     * @param array<string, mixed>|null $post Formular oder die Angaben des Fensters; null ohne Fenster, etwa aus einer Liste
     * @param array<string, mixed>|\Closure(array<string, mixed>): ?array<string, mixed> $fields neue Werte, auch aus dem Stand, den der Editor zeigt
     * @param (\Closure(): array<string, mixed>)|null $direct Schreibt ohne Arbeitsfassung in den Inhalt selbst; ohne Angabe entsteht eine Fassung
     * @return array<string, mixed>
     */
    public function replace(DraftKey $key, ?array $post, array|\Closure $fields, int $userId, ?\Closure $direct = null): array
    {
        $provider = $this->drafts->available() ? $this->provider($key) : null;
        $known = $post !== null && self::text($post, self::FIELD_VERSION) !== '';
        if ($direct !== null && ($provider === null || (!$known && !($this->drafts->find($key)?->readable ?? false)))) {
            return $post === null ? $direct() : $this->replaceDirect($key, $post, $userId, $direct);
        }
        $refused = $this->forbidden($key, $userId) ?? $this->conflict($key, $post ?? [], $userId, saving: false);
        if ($refused !== null) {
            return $refused;
        }
        if ($provider === null) {
            return ['success' => false, 'code' => ContentDraftService::CODE_UNAVAILABLE, 'error' => ContentDraftService::text('unavailable')];
        }

        return ContentLock::run($key->lockKey(), fn (): array => $this->replaceShown($provider, $key, $post, $fields, $userId, $direct));
    }

    /**
     * Ersetzen im Inhalt selbst, aus einem Fenster ohne Angaben zur Arbeitsfassung. Welchen Stand es gelesen hat, sagt die Version der
     * Bearbeitungssperre.
     *
     * @param array<string, mixed> $post
     * @param \Closure(): array<string, mixed> $direct
     * @return array<string, mixed>
     */
    private function replaceDirect(DraftKey $key, array $post, int $userId, \Closure $direct): array
    {
        $refused = $this->conflict($key, $post, $userId, saving: false);
        if ($refused !== null) {
            return $refused;
        }
        if (!self::locks($key)) {
            $base = self::text($post, EditLockService::FIELD_VERSION);
            $provider = $this->provider($key);

            return ContentLock::run($key->lockKey(), static fn (): array => $base === '' || $provider === null || self::formVersion($provider, $key) === $base
                ? $direct()
                : ['success' => false, 'code' => ContentDraftService::CODE_CHANGED, 'error' => ContentDraftService::text('stale_direct')]);
        }
        $locks = EditLockService::getInstance();
        // Ersetzt werden nur englische Texte. Neuer deutscher Text oder andere Einstellungen sind kein Grund, die Kopie abzulehnen.
        [$read, $current] = [explode('.', self::text($post, EditLockService::FIELD_VERSION)), explode('.', $locks->version($key->type, $key->id))];
        $version = implode('.', count($read) === 3 && count($current) === 3 ? [$current[0], $read[1], $current[2]] : $read);
        $result = $locks->guardedSave($key->type, ['id' => $key->id, 'editor_locale' => 'en', EditLockService::FIELD_VERSION => $version, EditLockService::FIELD_SESSION => self::text($post, EditLockService::FIELD_SESSION)], $userId, $direct);

        return ($result['code'] ?? '') === 'edit_conflict' ? ['success' => false, 'code' => ContentDraftService::CODE_CHANGED, 'error' => ContentDraftService::text('stale_direct')] : $result;
    }

    /**
     * @param array<string, mixed>|null $post
     * @param array<string, mixed>|\Closure(array<string, mixed>): ?array<string, mixed> $fields
     * @param (\Closure(): array<string, mixed>)|null $direct
     * @return array<string, mixed>
     */
    private function replaceShown(DraftProvider $provider, DraftKey $key, ?array $post, array|\Closure $fields, int $userId, ?\Closure $direct): array
    {
        $compared = $this->drafts->compare($key, $userId);
        $published = $provider->currentFields($key) ?? [];
        $current = $compared['fields'] ?? $published;
        $fields = $fields instanceof \Closure ? $fields($current) : $fields;
        if ($fields === null) {
            return ['success' => false, 'code' => ContentDraftService::CODE_UNCHANGED, 'error' => ContentDraftService::text('nothing_to_copy')];
        }
        $replaced = array_filter(DraftFields::units($provider), static fn (array $unit): bool => array_intersect_key($fields, array_flip($unit['fields'])) !== []
            && !DraftFields::same($provider, $unit['fields'], DraftFields::pick($unit['fields'], $fields, $current), $current));
        if ($post === null) {
            // Ohne Fenster hat niemand die Arbeitsfassung vor sich. Was nur in ihr steht, gäbe es danach nirgends mehr.
            $lost = array_filter(array_intersect_key($replaced, $compared['units'] ?? []), static fn (array $unit): bool => !DraftFields::same($provider, $unit['fields'], $current, []));
            if ($lost !== []) {
                return ['success' => false, 'code' => ContentDraftService::CODE_CHANGED, 'type' => 'warning', 'error' => ContentDraftService::text('replace_filled', ContentDraftService::unitLabels(array_keys($lost), $key->type))];
            }
        } else {
            $read = $this->lastRead($key, $post)[1];
            if (($compared['code'] ?? '') === ContentDraftService::CODE_MISSING && array_filter($read, static fn (string $checksum): bool => str_ends_with($checksum, DraftFields::MARK)) !== []) {
                return ['success' => false, 'code' => ContentDraftService::CODE_MISSING, 'error' => ContentDraftService::text('missing_reload')];
            }
            $now = DraftFields::checksums($provider, $key, $current, $published);
            $unseen = array_filter($replaced, static fn (string $name): bool => !DraftFields::knows($read[$name] ?? '', $now[$name]), ARRAY_FILTER_USE_KEY);
            if ($unseen !== []) {
                return ['success' => false, 'code' => ContentDraftService::CODE_CHANGED, 'error' => ContentDraftService::text('stale', ContentDraftService::unitLabels(array_keys($unseen), $key->type))];
            }
        }
        if ($direct !== null && !$compared['success']) {
            $result = $direct();
            if ($result['success'] && $post !== null) {
                $this->close($post, ContentDraftService::CODE_CHANGED);
            }

            return $result;
        }
        $result = $this->drafts->save($key, $fields, $userId, '', DraftFields::version($provider, $key, $current));
        if (!$result['success']) {
            return $result;
        }
        $result['draft_removed'] = $result['draft'] === null && $compared['success'];
        // Hat sich nichts geändert, bleibt der Editor stehen, wie er ist, und muss weiter speichern können.
        if ($post !== null && ($result['draft'] !== null || $result['draft_removed'])) {
            $this->close($post, ContentDraftService::CODE_CHANGED);
        }

        return $result;
    }

    /**
     * Inhalte einer früheren Version in die Arbeitsfassung laden; alles andere bleibt.
     *
     * @param array<string, mixed> $post Formular oder `draft_version`, `draft_read` und `edit_session` daraus; ohne sie wird nichts ersetzt,
     *        was sich vom Inhalt der Version unterscheidet
     * @param array<string, mixed> $fields Felder, die die Version kennt
     * @param string $createdAt Zeitpunkt der Version aus der Datenbank
     * @param list<string> $notes Hinweise, was die Version nicht mitbringen konnte
     * @return array<string, mixed>
     */
    public function loadRevision(DraftKey $key, array $post, array $fields, int $userId, string $createdAt, array $notes = []): array
    {
        $result = $this->replace($key, $post, $fields, $userId);
        if (!$result['success']) {
            return $result;
        }
        $savedAt = strtotime($createdAt);

        return [
            'success' => true,
            'id' => $key->id,
            // Auch wenn die Arbeitsfassung dabei entfällt, zeigt der Editor noch ihren Text und muss neu laden.
            'unchanged' => $result['draft'] === null && !$result['draft_removed'],
            'message' => match (true) {
                $result['draft'] !== null => ContentDraftService::text('revision_loaded', $savedAt !== false ? date('d.m.Y H:i', $savedAt) : $createdAt),
                $result['draft_removed'] => ContentDraftService::text('revision_removed'),
                default => (string) $result['message'],
            },
            'details' => [...$notes, ...($result['draft'] !== null || $result['draft_removed'] ? array_filter([$result['locked_notice'] ?? '']) : []), ...(!empty($result['withdrawn']) ? [ContentDraftService::text('saved_withdrawn')] : [])],
        ];
    }

    /**
     * Rückfrage vor dem Laden einer Version. Sie nennt die Änderungen, die dabei wegfallen können.
     *
     * @param array<string, string> $changes Einheiten, die die Arbeitsfassung ändert, mit Bezeichnung (`state()['changes']`)
     * @param list<string> $units Einheiten, die eine Version mitbringt; Texte ohne Endung gelten für beide Sprachen
     */
    public static function revisionQuestion(array $changes, array $units): string
    {
        $replaced = array_filter($changes, static fn (string $name): bool => in_array(preg_replace('/_en$/', '', $name), $units, true), ARRAY_FILTER_USE_KEY);

        return ContentDraftService::text('revision_confirm') . ($replaced === [] ? '' : ' ' . ContentDraftService::text('revision_replaces', implode(', ', $replaced)));
    }

    // ── Formular ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Beschriftung der Schaltfläche, die eine Arbeitsfassung veröffentlicht. Bei privaten, geplanten und abgelaufenen Inhalten wird damit
     * nichts öffentlich.
     *
     * @param array<string, mixed> $state aus `state()`
     */
    public static function publishLabel(array $state): string
    {
        return ContentDraftService::text(($state['live'] ?? true) && empty($state['expired']) ? 'button.publish' : 'button.apply');
    }

    /**
     * Unsichtbare Schaltfläche, die eine Eingabetaste im Textfeld auslöst. Sie muss im Formular die erste vom Typ „submit“ sein, sonst träfe es
     * „Verwerfen“ oder „Bearbeitung übernehmen“. Mit Arbeitsfassung speichert sie diese, ohne wie die sichtbare Schaltfläche von 4.4.
     *
     * @param array<string, mixed>|null $state aus `state()`
     * @param bool $direct false: Ohne Freigaberecht gibt es auch ohne Arbeitsfassung kein direktes Speichern
     */
    public static function defaultButton(?array $state, bool $direct = true): string
    {
        $direct = $direct && empty($state['held']);
        $toDraft = $state !== null && $state['readable'] && ($state['exists'] || !$direct || $state['pending'] === self::TARGET_DRAFT);

        // Ohne Namen nennt sie kein Ziel; content-draft.js setzt ihn, sobald das automatische Speichern eine Fassung anlegt.
        return '<button type="submit"' . ($toDraft ? ' name="' . self::FIELD_TARGET . '"' : '') . ' value="' . self::TARGET_DRAFT . '" hidden tabindex="-1"' . ($state !== null ? ' data-draft-default' : '') . '>Speichern</button>';
    }

    /**
     * Eingaben für das erneute Anzeigen des Formulars. Vom Editor nur umgeschriebener Text gilt weiter als unbearbeitet, und mit
     * Arbeitsfassung kommen die Texte der anderen Sprache aus ihr statt aus der veröffentlichten Fassung.
     *
     * @param array<string, mixed> $post
     * @param string $locale Sprache der Eingaben
     * @param bool $stored Die Eingaben stehen schon in der Arbeitsfassung (`draft_stored`): Dann gilt sie samt den Änderungen anderer
     * @param array<string, mixed>|null $state aus `state()`, wenn es schon feststeht
     * @return array{array<string, mixed>, bool} Feldwerte und ob die Texte beider Sprachen daraus gelten
     */
    public function formInput(DraftKey $key, array $post, int $userId, string $locale = 'de', bool $stored = false, ?array $state = null): array
    {
        $provider = $this->provider($key);
        foreach ($provider?->documents() ?? [] as $field) {
            // Das Ergebnis ist null, wenn die Eingabe gilt oder das Feld fehlt.
            $post = array_replace($post, array_filter([$field => ContentFormFields::untouchedContent($post, $field)], is_string(...)));
        }
        $draft = null;
        if ($provider !== null && self::text($post, self::FIELD_VERSION) !== '') {
            $compared = $state === null ? $this->drafts->compare($key, $userId) : ['fields' => $state['fields'] ?: null, 'code' => $state['exists'] ? '' : ContentDraftService::CODE_MISSING];
            $draft = $compared['fields'] ?? ($stored && $compared['code'] === ContentDraftService::CODE_MISSING ? $provider->currentFields($key) : null);
        }
        if ($draft === null) {
            return [$post, false];
        }

        return [array_replace($post, $stored ? $draft : array_intersect_key($draft, array_flip($provider->fields()[$locale === 'en' ? 'de' : 'en'] ?? []))), true];
    }

    /** Nummer der Version aus dem Wert der Schaltfläche, z. B. `draft_revision:12`; 0, wenn es eine andere Aktion ist. */
    public static function revisionId(string $action): int
    {
        return preg_match('/^draft_revision:(\d{1,10})$/D', $action, $match) === 1 ? (int) $match[1] : 0;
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
        $documents = $provider->documents();
        foreach ($units as $name => $unit) {
            $isBlocks = in_array($name, $documents, true);
            [$before, $after] = $isBlocks ? ['', ''] : [$provider->describe($name, $unit['published']), $provider->describe($name, $unit['draft'], $unit['published'])];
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

    /**
     * @param array<string, array<string, mixed>> $units
     * @return list<array<string, mixed>> dieselben Einheiten mit ihrem Namen als `name`
     */
    private static function named(array $units): array
    {
        return array_map(static fn (string $name, array $unit): array => ['name' => $name] + $unit, array_keys($units), $units);
    }

    /**
     * Hinweis über dem Editor. Was die Fassung an der anderen Sprache ändert, steht in keinem Feld des Formulars, wird aber mit
     * veröffentlicht oder verworfen; deshalb nennt er es.
     *
     * @param array<string, mixed> $row
     * @param array<string, array<string, mixed>> $units Änderungen der Arbeitsfassung
     */
    private function info(?ContentDraft $draft, array $row, array $units, string $locale): string
    {
        $audience = ContentDraftService::audience($row);
        $sentences = [ContentDraftService::text('info'), $audience === 'none' ? '' : ContentDraftService::text($audience === 'public' ? 'info_public' : 'info_stored')];
        if ($draft !== null) {
            $time = strtotime($draft->updatedAt);
            $db = Database::instance();
            $user = $draft->updatedBy > 0 ? $db->get_row("SELECT display_name, username FROM {$db->getPrefix()}users WHERE id = ? LIMIT 1", [$draft->updatedBy]) : null;
            $name = trim((string) ($user->display_name ?? '')) ?: trim((string) ($user->username ?? ''));
            $sentences[] = ContentDraftService::text($name !== '' ? 'info_saved' : 'info_saved_anonymous', $time !== false ? date('d.m.Y H:i', $time) : $draft->updatedAt, $name);
        }
        $other = $locale === 'en' ? 'de' : 'en';
        $labels = array_column(array_filter($units, static fn (array $unit): bool => $unit['group'] === $other), 'label');
        if ($labels !== []) {
            $sentences[] = ContentDraftService::text('info_other_' . $other, implode(', ', $labels));
        }

        return implode(' ', array_filter($sentences, static fn (string $sentence): bool => $sentence !== ''));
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
    private static function read(array $post, string $field = self::FIELD_READ): array
    {
        preg_match_all('/([\w.-]+):([0-9a-f]{12}\+?)(?= |$)/', self::text($post, $field), $matches);

        return array_combine($matches[1], $matches[2]);
    }

    /** @param array<string, mixed> $post */
    private static function target(array $post): string
    {
        // „Planen“ und „Veröffentlichen“ nennen kein Ziel, meinen aber immer den Inhalt selbst.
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
