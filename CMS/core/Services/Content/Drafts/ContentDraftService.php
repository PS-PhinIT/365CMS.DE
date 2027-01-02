<?php
/**
 * Arbeitsfassungen veröffentlichter Inhalte (4.5.0): Änderungen liegen in `content_drafts`, bis jemand sie veröffentlicht. Die Zeile des
 * Inhalts bleibt solange, wie sie ist; Website, Suche, Feeds und API lesen nur sie.
 *
 * - Alles Schreiben läuft unter `ContentLock` mit demselben Schlüssel wie das direkte Speichern und zusätzlich nur, wenn die Fassung noch
 *   die gelesene Marke trägt. Die Bearbeitungssperre einer anderen Person (EditLockService) prüft, wer die Anfrage entgegennimmt.
 * - Verglichen wird je Einheit (Feld oder zusammengehörige Felder). Hat sich an der veröffentlichten Fassung etwas geändert, das die
 *   Arbeitsfassung nicht anfasst, übernimmt sie es still. Fragen entstehen nur, wenn beide Seiten dieselbe Einheit verschieden änderten.
 * - Veröffentlichen schreibt die Zeile und setzt die Fassung in derselben Transaktion auf „publishing“; gelöscht wird sie nach den
 *   Folgeaktionen. Bricht der Vorgang dazwischen ab, holen `find()`, das nächste Schreiben oder der tägliche Lauf sie nach.
 *
 * - Eingereicht (`submit`) bleibt die Fassung bearbeitbar. Freigeben (`approve`) gilt nur der genannten Version und ist allen verwehrt, die an
 *   ihr beteiligt waren; veröffentlicht wird über denselben Weg wie ohne Freigabe.
 *
 * @package CMSv2\Core\Services\Content\Drafts
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Access\AccessChange;
use CMS\Services\Access\BlockRules;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\FieldGroups;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RightsText;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\Approval\ReviewScope;
use CMS\Services\Content\ChangeSource;
use CMS\Services\Content\ContentLock;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\ContentEditPermission;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentDraftService
{
    /** Einmal je Anfrage: Hier melden sich weitere Inhaltstypen über `registerProvider()` an. */
    public const REGISTER_ACTION = 'cms_register_draft_providers';

    public const CODE_UNAVAILABLE = 'draft_unavailable';
    public const CODE_FORBIDDEN = 'draft_forbidden';
    public const CODE_INVALID = 'draft_invalid';
    public const CODE_UNCHANGED = 'draft_unchanged';
    /** Es gibt keine Arbeitsfassung (mehr), z. B. nach einer doppelten Anfrage */
    public const CODE_MISSING = 'draft_missing';
    /** Die Fassung ist nicht mehr die, die der Aufrufer genannt hat */
    public const CODE_CHANGED = 'draft_changed';
    /** Beide Seiten haben dasselbe Feld verschieden geändert; `conflicts` nennt sie */
    public const CODE_CONFLICT = 'draft_conflict';
    /** Die Fassung wartet auf eine Prüfung, oder sie tut es nicht (mehr) */
    public const CODE_REVIEW = 'draft_review';
    public const CODE_TOO_LARGE = 'draft_too_large';
    public const CODE_FAILED = 'draft_failed';

    /** So oft gleicht das Veröffentlichen neu ab, wenn jemand die Zeile zwischen Prüfen und Schreiben ändert. */
    private const PUBLISH_ATTEMPTS = 3;

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly PublishGate $gate;
    private ?ContentDraftRepository $repository = null;
    /** @var array<string, DraftProvider> */
    private array $providers = [];
    private bool $providersAnnounced = false;
    /** @var array<string, DraftProvider> die des CMS selbst; ein anderer für denselben Typ kümmert sich auch um dessen Sprachfassungen */
    private readonly array $core;
    /** @var array<string, true> Fassungen, deren Folgeaktionen gerade laufen; für Hooks darin gibt es sie nicht mehr */
    private array $finishing = [];
    /** Läuft gerade {@see reading()}? */
    private bool $reading = false;

    /** @param int|null $maxPacket `@@max_allowed_packet`, für Tests austauschbar */
    public function __construct(?Database $db = null, ?PublishGate $gate = null, private readonly ?int $maxPacket = null)
    {
        $this->db = $db ?? Database::instance();
        $this->gate = $gate ?? PublishGate::instance();
        $this->registerProvider(new PostDraftProvider($this->db, $this->gate));
        $this->registerProvider(new PageDraftProvider($this->db, $this->gate));
        $this->registerProvider(new EntryDraftProvider($this->db, $this->gate));
        $this->registerProvider(new KbEntryDraftProvider($this->db, $this->gate));
        $this->core = $this->providers;
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    /** Fehlt die Tabelle (Datenbank-Update steht aus), arbeitet der Editor wie in 4.4. */
    public function available(): bool
    {
        return ContentDraftRepository::available($this->db);
    }

    public function registerProvider(DraftProvider $provider): void
    {
        $this->providers[$provider->type()] = $provider;
    }

    public function provider(string $type): ?DraftProvider
    {
        if (!$this->providersAnnounced) {
            $this->providersAnnounced = true;
            Hooks::doActionIsolated(self::REGISTER_ACTION, static function (\Throwable $e): void {
                Logger::instance()->withChannel('content.drafts')->warning('Ein Inhaltstyp konnte sich nicht für Arbeitsfassungen anmelden.', ['exception' => $e->getMessage()]);
            }, $this);
        }

        return $this->providers[$type] ?? null;
    }

    /** Provider für einen Inhalt; dessen Felder können von Inhaltstyp und Sprache abhängen. */
    public function providerFor(DraftKey $key): ?DraftProvider
    {
        $provider = $this->provider($key->type);

        return $key->locale !== '' && $provider === ($this->core[$key->type] ?? null)
            ? new TranslationDraftProvider($this->db, $key, $this->gate)
            : $provider?->forKey($key);
    }

    // ── Lesen ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Arbeitsfassung laden; null ohne Fassung. Holt Folgeaktionen einer abgebrochenen Veröffentlichung nach und entfernt eine Fassung, die
     * sich vom veröffentlichten Stand nicht mehr unterscheidet.
     *
     * @internal Prüft keine Rechte; wer Inhalte ausgibt, muss das vorher tun.
     * @param DraftProvider|null $provider der dieses Inhalts, wenn der Aufrufer ihn schon hat
     * @param array<string, mixed>|(\Closure(): array<string, mixed>)|null $published veröffentlichter Stand, den der Aufrufer eben gelesen hat;
     *        als Closure, wenn er ihn erst lesen soll, sobald es eine Fassung gibt
     */
    public function find(DraftKey $key, ?DraftProvider $provider = null, array|\Closure|null $published = null): ?ContentDraft
    {
        $provider ??= $this->available() ? $this->providerFor($key) : null;
        $draft = $provider !== null && !isset($this->finishing[(string) $key]) ? $this->load($provider, $key) : null;
        if ($draft === null || !$draft->readable) {
            return $draft;
        }
        $published = $draft->isFinished() ? null : ($published instanceof \Closure ? $published() : $published ?? $provider->currentFields($key));
        if ($published === null || $this->changedUnits($provider, $draft->fields, $published) === []) {
            if ($this->reading) {
                return null;
            }
            // Ist die Sperre belegt, räumt der andere Vorgang selbst auf.
            return ContentLock::run($key->lockKey(), fn (): ?ContentDraft => $this->tidy($provider, $key), static fn (): ?ContentDraft => $draft->isFinished() ? null : $draft, 0);
        }

        return $draft;
    }

    /**
     * Nur ansehen (4.5.1): Solange `$read` läuft, räumt `find()` nichts auf. Was es sonst entfernen oder abschließen würde, gilt als nicht vorhanden.
     *
     * @template T
     * @param \Closure(): T $read
     * @return T
     */
    public function reading(\Closure $read): mixed
    {
        $before = $this->reading;
        $this->reading = true;
        try {
            return $read();
        } finally {
            $this->reading = $before;
        }
    }

    /**
     * Kennzeichen für Listen, ohne Inhalte und in einer Abfrage.
     *
     * @param list<int> $ids
     * @return array<int, array{status: string, updated_at: string, updated_by: int}> Nummer des Inhalts => Angaben
     */
    public function states(string $type, array $ids, string $locale = ''): array
    {
        return $this->available() ? $this->repository()->states($type, $ids, $locale) : [];
    }

    /** Inhalte mit einer Änderung in Prüfung, auch in einer weiteren eingeschalteten Sprache. @return list<int> */
    public function pendingIds(string $type, ?string $locale = null): array
    {
        return $this->available() ? $this->repository()->pendingIds($type, $locale) : [];
    }

    /** Eingereichtes in Sprachen, die gerade abgeschaltet werden. @param list<string> $locales */
    public function pendingInLocales(array $locales): int
    {
        return $this->available() ? $this->repository()->pendingInLocales($locales) : 0;
    }

    /** Dasselbe als SQL-Bedingung für eine Liste. @param string $column Spalte mit der Nummer des Inhalts, fest im Code */
    public function pendingCondition(string $type, string $column): string
    {
        return $this->available() ? $this->repository()->pendingCondition($type, $column) : '1 = 0';
    }

    /**
     * Anzahl der Arbeitsfassungen je Inhalt, über alle Sprachen, für Berichte von Import und Export.
     *
     * @param list<int> $ids
     * @return array<int, int> Nummer des Inhalts => Anzahl; Inhalte ohne Fassung fehlen
     */
    public function countFor(string $type, array $ids): array
    {
        return $ids !== [] && isset(TranslationRepository::TYPES[$type]) && $this->available() ? $this->repository()->countFor($type, $ids) : [];
    }

    /**
     * Hinweis für Vorgänge, die am Editor vorbei in den Inhalt schreiben; leer ohne Arbeitsfassung.
     *
     * @internal Prüft keine Rechte.
     */
    public function waitingNotice(string $type, int $id): string
    {
        return $this->countFor($type, [$id]) !== [] ? self::text('waiting') : '';
    }

    /**
     * Inhalte, deren Arbeitsfassung eigenen englischen Text enthält, für die Übersetzungsübersicht.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public function withEnglishText(string $type, array $ids): array
    {
        return $ids !== [] && $this->available() ? $this->repository()->withEnglishText($type, $ids) : [];
    }

    /**
     * Unterschiede zwischen Arbeitsfassung und veröffentlichter Fassung, nach dem stillen Abgleich.
     *
     * @param (\Closure(string): bool)|null $can Rechte des handelnden Kontos; ohne Angabe die des angemeldeten
     * @param DraftProvider|null $provider der dieses Inhalts, wenn der Aufrufer das Recht zum Bearbeiten schon geprüft hat
     * @param array<string, mixed>|null $published dazu der veröffentlichte Stand, den er eben gelesen hat
     * @return array{success: true, draft: ContentDraft, fields: array<string, mixed>, version: string, units: array<string, array{group: string, label: string, conflict: bool, published: array<string, mixed>, draft: array<string, mixed>, base: array<string, mixed>, shown: string}>, conflicts: list<string>}|array{success: false, code: string, error: string}
     */
    public function compare(DraftKey $key, int $userId, ?\Closure $can = null, ?DraftProvider $provider = null, ?array $published = null): array
    {
        $context = $provider === null ? $this->context($key, $userId, $can) : ['provider' => $provider];
        if (isset($context['error'])) {
            return $context;
        }
        ['provider' => $provider] = $context;
        $draft = $this->find($key, $provider, $published);
        if ($draft === null || !$draft->readable) {
            return $draft === null ? $this->failure(self::CODE_MISSING, 'missing') : $this->failure(self::CODE_INVALID, 'unreadable');
        }
        $published ??= (array) $provider->currentFields($key);
        $merged = $this->rebase($provider, $draft, $published);
        $units = [];
        foreach ($this->changedUnits($provider, $merged['fields'], $published) as $name => $unit) {
            $units[$name] = [
                'group' => $unit['group'],
                'label' => self::unitLabel($name, $key->type),
                'conflict' => in_array($name, $merged['conflicts'], true),
                'published' => DraftFields::pick($unit['fields'], $published, []),
                'draft' => DraftFields::pick($unit['fields'], $merged['fields'], []),
                'base' => DraftFields::pick($unit['fields'], $draft->base, []),
                'shown' => DraftFields::shown($provider, $key, $unit, $merged['fields'], $published),
            ];
        }

        return ['success' => true, 'draft' => $draft, 'fields' => $merged['fields'], 'version' => DraftFields::version($provider, $key, $merged['fields']), 'units' => $units, 'conflicts' => $merged['conflicts']];
    }

    // ── Speichern, Verwerfen, Abgleichen ────────────────────────────────────────────────────────────────────────

    /**
     * Änderungen in die Arbeitsfassung schreiben. Zählen nur bekannte Felder der bearbeiteten Sprache und die gemeinsamen; was fehlt,
     * bleibt unverändert.
     *
     * @param array<string, mixed> $fields Feldwerte, aus einem Formular über `DraftProvider::formFields()`
     * @param string $editedLocale `de` oder `en`: Texte der anderen Sprache in `$fields` zählen nicht; leer: beide Sprachen zählen
     * @param string $knownVersion Version, von der die Eingaben ausgehen (Arbeitsfassung oder veröffentlichter Stand). Leer: Die Eingaben
     *        nennen nur Änderungen am veröffentlichten Stand.
     * @param string $confirmedVersion nach einer Rückfrage die Version, die überschrieben werden darf
     * @param (\Closure(string): bool)|null $can
     * @param array<string, string>|null $read Prüfsummen der gelesenen Werte je Einheit (`DraftFields::checksums()`). Sie gelten statt
     *        `$knownVersion`: Nur was davon abweicht, zählt als eigene Änderung
     * @param array<string, array{string, string}> $choices Einheit => `draft` (Wert der Arbeitsfassung behalten) oder `published`
     *        (veröffentlichten übernehmen) und die Angabe `shown` aus `compare()`; gilt nur, wenn beide Werte noch dieselben sind
     * @param array<string, string> $own Prüfsummen der Werte, die diese Person zuletzt selbst gesichert hat
     * @param bool $keepSubmission Eine Einreichung bleibt bestehen; sonst zieht das Speichern ohne Freigaberecht sie zurück. Automatisches Speichern lässt sie immer
     * @return array<string, mixed> `success`, `message` oder `error` mit `code`; dazu `draft`, `version`, `created` und `conflicts`: beim
     *         Fehler `draft_conflict` oder `draft_missing` die Einheiten, die eine andere Person geändert hat, sonst
     *         offene Widersprüche zur veröffentlichten Fassung. Mit `$read` außerdem `read` (neue Prüfsummen für das Fenster) und `unseen` (Änderungen der Fassung, die es noch nicht gezeigt hat).
     *         `locked_notice`: Felder, die das Konto nur lesen darf (4.6.1); steht auch in `message`.
     *         `withdrawn`: Damit ist die Einreichung zurückgezogen. `message` sagt es schon, eine eigene Meldung muss es selbst sagen
     */
    public function save(DraftKey $key, array $fields, int $userId, string $editedLocale = 'de', string $knownVersion = '', bool $autosave = false, string $confirmedVersion = '', ?\Closure $can = null, ?array $read = null, array $choices = [], array $own = [], bool $keepSubmission = false): array
    {
        return $this->locked($key, $userId, $can, function (DraftProvider $provider, array $row, ?ContentDraft $draft) use ($key, $fields, $userId, $editedLocale, $knownVersion, $autosave, $confirmedVersion, $read, $choices, $own, $keepSubmission, $can): array {
            // Eine vorhandene Fassung lässt sich weiter bearbeiten, wenn der Inhalt inzwischen abgelaufen ist.
            if ($draft === null && !$provider->supports($key, $row)) {
                return $this->failure(self::CODE_UNAVAILABLE, self::inTrash($row) ? 'in_trash' : 'unsupported');
            }
            $published = ($provider instanceof AbstractDraftProvider ? $provider->rowFields($key, $row) : $provider->currentFields($key)) ?? [];
            $current = $draft !== null
                ? $this->rebase($provider, $draft, $published)
                : ['fields' => $published, 'base' => $published, 'conflicts' => []];
            $rebased = $current['fields'];
            $units = DraftFields::units($provider, $key->locale === '' && $editedLocale !== '' ? ($editedLocale === 'en' ? 'en' : 'de') : '');
            $guard = $this->guard($provider, $key, $row, $userId);
            $taken = [];
            if ($guard !== null) {
                $fields = $guard->strip($provider, $fields, $current['fields'], array_merge([], ...array_values(array_column($units, 'fields'))));
                $locked = array_filter(DraftFields::units($provider), static fn (array $unit): bool => $guard->locksUnit($unit['fields']));
                $choices = array_diff_key($choices, $locked);
                // Bei gesperrten Feldern gibt es nichts zu entscheiden: Im Widerspruch gilt der veröffentlichte Wert.
                foreach ($autosave ? [] : array_intersect($current['conflicts'], array_keys($locked)) as $name) {
                    $value = DraftFields::pick($locked[$name]['fields'], $published, []);
                    $current = ['fields' => array_replace($current['fields'], $value), 'base' => array_replace($current['base'], $value), 'conflicts' => array_values(array_diff($current['conflicts'], [$name]))];
                    $taken[] = $name;
                }
            }

            $dropped = [];
            foreach ($draft !== null ? array_intersect_key(DraftFields::units($provider), $choices) : [] as $name => $unit) {
                [$choice, $shown] = $choices[$name];
                // „Veröffentlichte Fassung“ verwirft die gezeigte Arbeitsfassung, nicht einen Text, der erst danach ins Feld kam.
                $input = DraftFields::pick($unit['fields'], $provider->completeInput($fields, $current['fields']), $current['fields']);
                $typed = $choice === 'published' && !DraftFields::same($provider, $unit['fields'], $input, $current['fields']) && !DraftFields::same($provider, $unit['fields'], $input, $published);
                if ($typed || !in_array($choice, ['draft', 'published'], true) || $shown !== DraftFields::shown($provider, $key, $unit, $current['fields'], $published)) {
                    $dropped[] = $name;
                    continue;
                }
                $value = DraftFields::pick($unit['fields'], $published, []);
                $current['base'] = array_replace($current['base'], $value);
                $current['conflicts'] = array_values(array_diff($current['conflicts'], [$name]));
                if ($choice === 'published') {
                    $current['fields'] = array_replace($current['fields'], $value);
                    $fields = array_diff_key($fields, $value);
                }
            }

            $fields = $provider->completeInput($fields, $current['fields']);
            $input = $read !== null
                ? DraftFields::mergeRead($provider, $key, $units, $current['fields'], $fields, $read, $published, $own)
                : $this->mergeInput($provider, $key, $units, $fields, $knownVersion, $current['fields'], array_filter([$draft?->fields, $draft?->base, $published]), $published);
            $version = DraftFields::version($provider, $key, $current['fields']);
            if ($input['conflicts'] !== [] && ($confirmedVersion === '' || !in_array($confirmedVersion, [$version, $draft?->version], true))) {
                return $this->inputConflict($input['conflicts'], $read ?? [], $version, $draft, $key->type);
            }
            foreach ($input['conflicts'] as $name) {
                $input['fields'] = array_replace($input['fields'], DraftFields::pick($units[$name]['fields'], $fields, $current['fields']));
            }

            $change = $provider->clean($key, $input['fields'], $userId, $draft !== null ? $current['fields'] : [], $autosave);
            if (!$change instanceof DraftChange) {
                return $change + ['code' => self::CODE_INVALID];
            }
            $refused = $guard !== null ? FieldGuard::targetRefusal($userId, $provider->workflowType($row), self::authorId($row), (int) ($current['fields']['category_id'] ?? 0), (int) ($change->fields['category_id'] ?? 0)) : null;
            if ($refused !== null) {
                return $refused + ['draft' => $draft];
            }

            // Was die Eingabe nicht ändert, bleibt auch dann stehen, wenn die Prüfung es umschriebe, etwa ein Slug aus alten Zeiten.
            $stored = $this->keepUnchanged($provider, $change->fields, $current['fields'], $input['fields']);
            $open = array_values(array_filter($current['conflicts'], static fn (string $name): bool => !DraftFields::same($provider, DraftFields::units($provider)[$name]['fields'], $stored, $published)));
            // Eine Auswahl, die nicht mehr gilt und keine neue Frage ergibt: Vor dem Veröffentlichen zeigt der Editor erst, was jetzt dasteht.
            $seen = array_diff($input['seen'] ?? [], array_diff($dropped, $open));
            $result = $this->store($provider, $key, $draft, $stored, DraftFields::keepOpen($provider, $current['base'], $current['fields'], $stored, $published), $open, $published, $userId, $autosave, $rebased);
            $saved = $result['draft'] ?? null;
            if ($result['success'] && $saved?->status === ContentDraft::STATUS_PENDING && !$autosave && !$keepSubmission && !$this->hasReviewRight($provider, $row, $saved, $userId, $can) && $this->closeSubmission($saved)) {
                $this->recordStep($provider, $row, $saved, ContentWorkflow::ACTION_DRAFT_WITHDRAWN, 'withdrawn', $userId);
                $result = ['draft' => $this->load($provider, $key), 'message' => $result['message'] . ' ' . self::text('saved_withdrawn'), 'withdrawn' => true] + $result;
            } elseif ($result['success'] && $saved?->status === ContentDraft::STATUS_PENDING && ApprovalStages::isActive($provider->workflowType($row))) {
                $runs = ApprovalRunService::getInstance();
                $runs->draftChanged($runs->draftSubject($provider, $row, $saved), $userId);
            }

            if ($guard !== null && $result['success']) {
                $notice = trim($guard->notice() . ($taken === [] ? '' : ' ' . RightsText::get('locked.published_kept', ['fields' => self::unitLabels($taken, $key->type)])));
                $result = ['message' => trim($result['message'] . ' ' . $notice), 'locked_notice' => $notice] + $result;
            }

            return $read !== null && $result['success'] ? $result + [
                'read' => array_replace($read, array_intersect_key(DraftFields::checksums($provider, $key, $stored, $published), array_flip($seen))),
                'unseen' => $result['draft'] !== null ? array_values(array_diff(array_keys($this->changedUnits($provider, $stored, $published)), $seen)) : [],
            ] : $result;
        });
    }

    /**
     * Freigabepflicht: Gehört eine Änderung dieses Kontos in die Arbeitsfassung, weil es den Inhalt nicht freigeben darf?
     *
     * @param array<string, mixed>|null $row aus `DraftProvider::row()`, wenn sie schon gelesen ist
     * @param (\Closure(string): bool)|null $can
     * @param string $locale Nur diese Sprache ändert sich (4.6.1, Bereichsregeln); leer: Deutsch und Englisch
     */
    public function isHeld(DraftKey $key, int $userId, ?DraftProvider $provider = null, ?array $row = null, ?\Closure $can = null, string $locale = ''): bool
    {
        return $this->heldByRules($key, $userId, $provider, $row, $locale) !== '' || $this->heldByGate($key, $userId, $provider, $row, $can);
    }

    /**
     * Bereichsregeln (4.6.1): Darf die Rolle den öffentlichen Inhalt bearbeiten, aber nicht veröffentlichen, kommt die Änderung in die
     * Arbeitsfassung.
     *
     * @param array<string, mixed>|null $row
     * @param string $locale wie bei `isHeld()`
     * @return string leer: nein; `all`: in jeder Sprache, die sie bearbeitet; `some`: in einer davon
     */
    public function heldByRules(DraftKey $key, int $userId, ?DraftProvider $provider = null, ?array $row = null, string $locale = ''): string
    {
        if (!RuleFlags::hasAreaRules()) {
            return '';
        }
        $row ??= ($provider ?? $this->providerFor($key))?->row($key);
        if ($row === null || !ContentStatus::isPublishing((string) ($row['status'] ?? ''))) {
            return '';
        }
        $locales = match (true) {
            $key->locale !== '' => [$key->locale],
            $locale !== '' => [$locale],
            default => [ContentRights::MAIN_LOCALE, 'en'],
        };
        ['held' => $held, 'free' => $free] = FieldGuard::unpublishable($userId, self::subject($key, $row), $locales);

        return $held === [] ? '' : ($free === [] ? 'all' : 'some');
    }

    /**
     * Freigabepflicht allein, ohne Bereichsregeln.
     *
     * @param array<string, mixed>|null $row
     * @param (\Closure(string): bool)|null $can
     */
    public function heldByGate(DraftKey $key, int $userId, ?DraftProvider $provider = null, ?array $row = null, ?\Closure $can = null): bool
    {
        // Ohne Pflicht keine Abfrage.
        if (!$this->gate->isActive()) {
            return false;
        }
        // Bei Beiträgen und Seiten steht der Typ fest: Mit Freigaberecht braucht es die Zeile nicht.
        if ($row === null && in_array($key->type, ['post', 'page'], true) && !$this->gate->holdsBack($key->type, ContentStatus::PUBLISHED, $userId, 0, $can)) {
            return false;
        }
        $provider ??= $this->providerFor($key);
        $row ??= $provider?->row($key);

        return $provider !== null && $row !== null && $this->gate->holdsBack($provider->workflowType($row), (string) ($row['status'] ?? ''), $userId, self::authorId($row), $can);
    }

    /**
     * Feldschutz für diesen Inhalt (4.6.1); null, wenn für die Rolle keine Bereichsregel gilt.
     *
     * @internal
     * @param array<string, mixed> $row aus `DraftProvider::row()`
     */
    public function guard(DraftProvider $provider, DraftKey $key, array $row, int $userId): ?FieldGuard
    {
        return RuleFlags::hasAreaRules() ? FieldGuard::of($userId, self::subject($key, $row), $key->locale) : null;
    }

    /**
     * Inhalt für die Bereichsregeln; bei einer Sprachfassung zählt der Inhalt selbst.
     *
     * @internal
     * @param array<string, mixed> $row aus `DraftProvider::row()`
     */
    public static function subject(DraftKey $key, array $row): RightsSubject
    {
        $row = is_array($row['entity'] ?? null) ? $row['entity'] : $row;

        return ($key->type === RightsSubject::TYPE_ENTRY && !isset($row['content_type_id']) ? RightsSubject::load($key->type, $key->id) : null) ?? RightsSubject::ofRow($key->type, $row);
    }

    /**
     * Änderung eines Wegs, der sonst sofort veröffentlicht, in die Arbeitsfassung schreiben; nach `isHeld()`.
     *
     * @param array<string, mixed> $fields wie bei `save()`
     * @param string $editedLocale wie bei `save()`
     * @param array<string, mixed> $post Formular; verlangt es einen anderen Status, sagt die Antwort, dass er nicht gilt
     * @return array{success: bool, id: int, status: string, message?: string, error?: string, code?: string, held: true, details?: list<string>, draft: ?true} `draft` ist null ohne Unterschied zur veröffentlichten Fassung
     */
    public function hold(DraftKey $key, array $fields, int $userId, string $editedLocale = '', array $post = []): array
    {
        $provider = $this->providerFor($key);
        $row = $provider?->row($key) ?? [];
        $status = (string) ($row['status'] ?? '');
        if ($row !== [] && $post !== [] && $key->locale === '') {
            $fields = $this->guard($provider, $key, $row, $userId)?->onlySent($fields, $post) ?? $fields;
        }
        $result = $this->save($key, $fields, $userId, $editedLocale);
        if ($result['success'] && !in_array($post['status'] ?? '', ['', $status], true)) {
            $result['details'] = [self::text('note_controls')];
        }
        if (($result['code'] ?? '') === self::CODE_CONFLICT) {
            $result['error'] = self::text('replace_filled', self::unitLabels($result['conflicts'], $key->type));
        }

        // Nur Meldungen: Manche Aufrufer geben die Antwort an den Browser, und die Fassung enthält auch Felder anderer Rollen.
        return ['held' => true, 'id' => $key->id, 'status' => $status, 'draft' => $result['success'] && $result['draft'] !== null ? true : null]
            + array_intersect_key(self::heldAnswer($result), array_flip(['success', 'code', 'type', 'message', 'error', 'details']));
    }

    /**
     * Ablehnung für Wege, die keine Arbeitsfassung schreiben, mit Verweis auf den Editor; null, wenn das Konto den Inhalt ändern darf.
     *
     * @return array{success: false, code: string, error: string, held: true}|null
     */
    public function refusal(DraftKey $key, int $userId): ?array
    {
        // Aus dem Papierkorb käme der Inhalt mit seinem früheren Status zurück.
        return $this->isHeld($key, $userId) || ($userId === ContentEditPermission::currentUserId() && PublishGate::instance()->heldIds($key->type, [$key->id], true) !== []) ? ['held' => true] + $this->failure(self::CODE_FORBIDDEN, 'held_refused') : null;
    }

    /** Satz für Sammelaktionen: So viele Inhalte blieben unverändert, weil ihre Änderung eine Freigabe braucht; leer bei 0. */
    public static function heldNote(int $count): string
    {
        return match (true) {
            $count <= 0 => '',
            $count === 1 => self::text('held_one'),
            default => self::text('held_many', $count),
        };
    }

    /**
     * Meldung nach dem Speichern, wenn das Konto nicht freigeben darf: Gespeichert ist gespeichert, und so geht es weiter.
     *
     * @param array<string, mixed> $result aus `save()`
     * @return array<string, mixed>
     */
    public static function heldAnswer(array $result): array
    {
        if (!$result['success'] || ($result['draft'] ?? null) === null) {
            return $result;
        }

        return ['message' => trim((($result['conflicts'] ?? []) === [] ? '' : $result['message'] . ' ') . self::text('held') . (empty($result['withdrawn']) ? '' : ' ' . self::text('saved_withdrawn'))
            . (($result['conflicts'] ?? []) === [] ? ' ' . ($result['locked_notice'] ?? '') : ''))] + $result;
    }

    /**
     * Rückfrage, weil Eingaben eines Fensters Werten widersprechen, die es nicht gelesen hat.
     *
     * @param list<string> $conflicts
     * @param array<string, string> $read
     * @param ContentDraft|null $draft null: Verglichen wurde mit dem veröffentlichten Stand
     * @param string $type Inhaltstyp für die Bezeichnung der Felder
     * @return array{success: false, code: string, error: string, conflicts: list<string>, version: string, draft: ?ContentDraft}
     */
    public function inputConflict(array $conflicts, array $read, string $version, ?ContentDraft $draft, string $type = ''): array
    {
        $gone = $draft === null && array_filter($read, static fn (string $value): bool => str_ends_with($value, DraftFields::MARK)) !== [];

        return $this->failure($gone ? self::CODE_MISSING : self::CODE_CONFLICT, $gone ? 'missing_input' : 'conflict_input', self::unitLabels($conflicts, $type)) + ['conflicts' => $conflicts, 'version' => $version, 'draft' => $draft];
    }

    /**
     * Arbeitsfassung verwerfen; die veröffentlichte Fassung bleibt, wie sie ist. Geht auch bei einer Fassung, die sich nicht mehr lesen lässt.
     *
     * @param string $version Version, die verworfen werden soll; leer ohne Prüfung
     * @param (\Closure(string): bool)|null $can
     * @return array<string, mixed>
     */
    public function discard(DraftKey $key, int $userId, string $version = '', ?\Closure $can = null): array
    {
        return $this->locked($key, $userId, $can, function (DraftProvider $provider, array $row, ?ContentDraft $draft) use ($key, $userId, $version): array {
            if ($draft === null) {
                return $this->failure(self::CODE_MISSING, 'missing');
            }
            if ($version !== '' && $draft->readable && !$this->isKnown($provider, $version, $draft, $this->rebase($provider, $draft, $provider->currentFields($key) ?? [])['fields'])) {
                return $this->failure(self::CODE_CHANGED, 'changed') + ['version' => $draft->version, 'draft' => $draft];
            }
            $refused = $this->discardRefusal($provider, $key, $row, $draft, $userId);
            if ($refused !== null) {
                return $refused;
            }
            if (!$this->deleteDraft($provider, $row, $draft)) {
                return $this->failure(self::CODE_CHANGED, 'changed');
            }
            $this->workflow($provider->workflowType($row), $key, ContentWorkflow::ACTION_DRAFT_DISCARDED, $userId);
            $this->audit('content.draft_discarded', 'Arbeitsfassung verworfen', $key, $userId);
            $this->emit('cms_content_draft_deleted', $key, ['reason' => 'discarded', 'user_id' => $userId, 'version' => $draft->version]);

            return ['success' => true, 'message' => self::text('discarded')];
        }, true);
    }

    /**
     * Bereichsregeln (4.6.1): Mit der Fassung verschwänden auch Änderungen an Feldern, die das Konto nur lesen darf.
     *
     * @param array<string, mixed> $row
     * @return array{success: false, code: string, error: string}|null
     */
    private function discardRefusal(DraftProvider $provider, DraftKey $key, array $row, ContentDraft $draft, int $userId): ?array
    {
        $guard = $this->guard($provider, $key, $row, $userId);
        if ($guard === null) {
            return null;
        }
        if ($draft->readable) {
            $published = $provider->currentFields($key) ?? [];
            $fields = $this->rebase($provider, $draft, $published)['fields'];
            $locked = array_filter($this->changedUnits($provider, $fields, $published), static fn (array $unit): bool => !$guard->writesChanges($provider, $unit['fields'], $published, $fields));
        } else {
            // Was eine unlesbare Fassung ändert, weiß niemand.
            $locked = array_filter(DraftFields::units($provider), static fn (array $unit): bool => $guard->locksUnit($unit['fields']));
        }

        return $locked === [] ? null : ['success' => false, 'code' => self::CODE_FORBIDDEN, 'error' => RightsText::get('locked.discard', ['fields' => self::unitLabels(array_keys($locked), $key->type)])];
    }

    // ── Veröffentlichen ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Bereichsregeln (4.6.1): Veröffentlichen verlangt das Recht dazu für jede geänderte Sprache und, wenn die Fassung den Inhalt
     * verschiebt, auch in der neuen Kategorie. Schreibrecht an den Feldern braucht es nicht: Wer freigibt, schreibt nicht.
     *
     * @param array<string, mixed>|null $row null: erst lesen, wenn es Regeln gibt
     * @param array<string, mixed> $fields was veröffentlicht würde
     * @param array<string, mixed> $published
     * @param array<string, string> $controls
     * @return array{success: false, code: string, error: string}|null
     */
    private function publishRefusal(DraftProvider $provider, DraftKey $key, ?array $row, array $fields, array $published, array $controls, int $userId): ?array
    {
        $loosened = $this->blockRefusal($provider, $key, $row, $fields, $published, $userId);
        if ($loosened !== null) {
            return $loosened;
        }
        $opened = $userId > 0 && RuleFlags::hasAccessRules() ? $this->openingRefusal($provider, $key, $row, $fields, $published, $userId) : null;
        if ($opened !== null) {
            return $opened;
        }
        // Ohne Konto veröffentlicht das CMS selbst.
        $row = $userId > 0 && RuleFlags::hasAreaRules() ? $row ?? $provider->row($key) : null;
        $guard = $row !== null ? $this->guard($provider, $key, $row, $userId) : null;
        if ($guard === null) {
            return null;
        }
        $locales = array_intersect_key($controls, array_flip(FieldGroups::PUBLISHING)) !== [] ? [ContentRights::MAIN_LOCALE] : [];
        $locales = array_unique([...$locales, ...$this->changedLocales($provider, $key, $fields, $published)]);
        $refused = array_filter($locales, static fn (string $locale): bool => !$guard->publishes($locale));
        if ($refused !== []) {
            return ['success' => false, 'code' => self::CODE_FORBIDDEN, 'error' => RightsText::get('locked.publish', ['locales' => implode(', ', array_map(LocaleRegistry::label(...), $refused))])];
        }

        return FieldGuard::targetRefusal($userId, $provider->workflowType($row), self::authorId($row), (int) ($published['category_id'] ?? 0), (int) ($fields['category_id'] ?? 0), actions: [ContentRights::PUBLISH]);
    }

    /**
     * Blockregeln (4.6.1, D46-50): Was die Arbeitsfassung lockert, prüft erst das Veröffentlichen.
     *
     * @param array<string, mixed>|null $row null: erst lesen, wenn der veröffentlichte Text Blockregeln hat
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $published
     * @return array{success: false, code: string, error: string}|null
     */
    private function blockRefusal(DraftProvider $provider, DraftKey $key, ?array $row, array $fields, array $published, int $userId): ?array
    {
        $names = array_flip($provider->documents());
        $before = array_filter(array_intersect_key($published, $names), is_string(...));
        $row = BlockRules::inUse(...array_values($before)) ? $row ?? $provider->row($key) : null;

        return $row === null ? null : BlockRules::refusal(self::subject($key, $row), true, $before, array_filter(array_intersect_key($fields, $names), is_string(...)), $userId, $key->locale);
    }

    /**
     * Die Arbeitsfassung nennt eine andere Hauptkategorie oder Adresse, und der Inhalt würde dadurch für mehr Personen lesbar (4.6.1, D46-50).
     *
     * @param array<string, mixed>|null $row
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $published
     * @return array{success: false, code: string, error: string}|null
     */
    private function openingRefusal(DraftProvider $provider, DraftKey $key, ?array $row, array $fields, array $published, int $userId): ?array
    {
        $category = (int) ($fields['category_id'] ?? $published['category_id'] ?? 0);
        $slug = (string) ($fields['slug'] ?? $published['slug'] ?? '');
        if ($key->locale !== '' || ($category === (int) ($published['category_id'] ?? 0) && $slug === (string) ($published['slug'] ?? ''))) {
            return null;
        }
        $row ??= $provider->row($key);

        return $row === null ? null : AccessChange::categoryRefusal($userId, $provider->workflowType($row), $key->id, $category, $slug);
    }

    /**
     * Sprachen, in denen sich die Felder vom veröffentlichten Stand unterscheiden.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $published
     * @return list<string>
     */
    private function changedLocales(DraftProvider $provider, DraftKey $key, array $fields, array $published): array
    {
        $locales = [];
        foreach ($this->changedUnits($provider, $fields, $published) as $unit) {
            foreach ($unit['fields'] as $field) {
                if (!DraftFields::same($provider, [$field], $fields, $published)) {
                    $locales[$key->locale !== '' ? $key->locale : FieldGroups::locale($field)] = true;
                }
            }
        }

        return array_keys($locales);
    }

    /**
     * Bereich einer eingereichten Fassung: Wer sie freigibt, braucht das Recht dazu für jede geänderte Sprache und für die neue Kategorie.
     *
     * @internal
     * @param array<string, mixed> $row aus `DraftProvider::row()`
     */
    public function reviewScope(DraftProvider $provider, array $row, ContentDraft $draft): ReviewScope
    {
        $subject = self::subject($draft->key, $row);

        return $draft->key->locale !== '' ? ReviewScope::content($subject, $draft->key->locale) : ReviewScope::draft($subject, fn (): ?array => $this->reviewChangesOf($provider, $draft));
    }

    /**
     * Was eingereichte Fassungen ändern, in einer Abfrage für alle.
     *
     * @internal für ReviewScope
     * @param list<DraftKey> $keys
     * @return array<string, array{locales: list<string>, category: int|null}|null> Schlüssel der Fassung => geänderte Sprachen und neue Kategorie; null: nicht lesbar
     */
    public function reviewChanges(array $keys): array
    {
        $changes = [];
        foreach ($this->repository()->findMany($keys) as $name => $found) {
            $provider = $this->providerFor($found->key);
            $draft = $provider !== null ? $this->complete($provider, $found) : null;
            $changes[$name] = $draft !== null ? $this->reviewChangesOf($provider, $draft) : null;
        }

        return $changes;
    }

    /** @return array{locales: list<string>, category: int|null}|null */
    private function reviewChangesOf(DraftProvider $provider, ContentDraft $draft): ?array
    {
        if (!$draft->readable) {
            return null;
        }
        [$from, $to] = [(int) ($draft->base['category_id'] ?? 0), (int) ($draft->fields['category_id'] ?? 0)];

        return ['locales' => $this->changedLocales($provider, $draft->key, $draft->fields, $draft->base), 'category' => $from !== $to ? $to : null];
    }

    /**
     * Arbeitsfassung veröffentlichen, über dieselben Phasen wie das direkte Speichern. Status und Termine des Inhalts bleiben, außer
     * `$controls` nennt neue; beides steht dann mit einem Schreibvorgang in der Zeile.
     *
     * @param string $version Version, die veröffentlicht werden soll; weicht sie ab, passiert nichts
     * @param (\Closure(string): bool)|null $can
     * @param array<string, string> $controls geänderte Angaben zu Status und Terminen, wie im Formular
     * @return array<string, mixed> Antwort des Speicherns oder `error` mit `code`
     */
    public function publish(DraftKey $key, int $userId, string $version, ?\Closure $can = null, array $controls = []): array
    {
        if (!$this->gate->sourceMayPublish()) {
            return $this->failure(self::CODE_FORBIDDEN, 'source_forbidden');
        }

        return $this->locked($key, $userId, $can, function (DraftProvider $provider, array $row, ?ContentDraft $draft) use ($key, $userId, $version, $can, $controls): array {
            if ($draft === null) {
                return $this->failure(self::CODE_MISSING, 'missing');
            }
            if ($this->gate->hasStages($provider->workflowType($row))) {
                return ['success' => false, 'code' => self::CODE_REVIEW, 'error' => ApprovalStages::text('publish_refused')] + ['version' => $draft->version, 'draft' => $draft];
            }
            if (!$provider->canPublish($row, $userId, $can)) {
                return $this->failure(self::CODE_FORBIDDEN, 'publish_forbidden');
            }
            // Sonst ließe sich die Prüfung über „Änderungen veröffentlichen“ umgehen.
            if ($draft->status === ContentDraft::STATUS_PENDING) {
                return $this->failure(self::CODE_REVIEW, 'publish_pending') + ['version' => $draft->version, 'draft' => $draft];
            }
            $inRelease = $this->inRelease($provider, $key, $row, $draft);
            if ($inRelease !== null) {
                return $inRelease;
            }

            $guard = $controls !== [] ? $this->guard($provider, $key, $row, $userId) : null;
            if ($guard === null) {
                return $this->publishAttempts($provider, $key, $draft, $userId, $version, $controls);
            }
            $controls = $guard->protectControls($provider, $controls, $provider->controls($row));
            // „Veröffentlichen“ an einem öffentlichen Inhalt ändert dessen Status nicht, und der Termin trägt schon den gespeicherten Wert.
            if (!$guard->publishes() && ContentStatus::isPublishing((string) ($row['status'] ?? '')) && in_array($controls['status'] ?? '', ['', (string) $row['status']], true)) {
                $controls = array_diff_key($controls, array_flip(FieldGroups::PUBLISHING));
            }
            $result = $this->publishAttempts($provider, $key, $draft, $userId, $version, array_keys($controls) === ['workflow_comment'] ? [] : $controls);

            return $result['success'] ? ['message' => $guard->withNotice((string) $result['message'])] + $result : $result;
        });
    }

    /**
     * Gehört der Inhalt zu einem offenen Release-Paket, erscheint seine Arbeitsfassung mit dem Paket (4.5.1).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function inRelease(DraftProvider $provider, DraftKey $key, array $row, ContentDraft $draft): ?array
    {
        $refusal = ReleaseService::getInstance()->refusal($provider->workflowType($row), $key->id, $key->locale);

        return $refusal !== null ? ['success' => false, 'code' => self::CODE_REVIEW, 'error' => $refusal, 'version' => $draft->version, 'draft' => $draft] : null;
    }

    /**
     * @param array<string, string> $controls
     * @return array<string, mixed>
     */
    private function publishAttempts(DraftProvider $provider, DraftKey $key, ContentDraft $draft, int $userId, string $version, array $controls = [], string $comment = ''): array
    {
        for ($attempt = 1; $attempt <= self::PUBLISH_ATTEMPTS; $attempt++) {
            try {
                return $this->publishOnce($provider, $key, $draft, $userId, $attempt === 1 ? $version : null, $controls, $comment);
            } catch (StaleContentException) {
                // Jemand hat die Zeile an der Speichersperre vorbei geändert, etwa eine Sammelaktion: neu lesen und abgleichen.
                $draft = $this->load($provider, $key);
                if ($draft === null || !$draft->readable) {
                    return $this->failure(self::CODE_CHANGED, 'changed');
                }
            }
        }

        return $this->failure(self::CODE_CHANGED, 'busy') + ['version' => $draft->version, 'draft' => $draft];
    }

    /**
     * @param string|null $version null beim erneuten Versuch: Die Fassung hat dann der eigene Lauf geändert
     * @param array<string, string> $controls
     * @param string $comment zur Freigabe
     * @return array<string, mixed>
     * @throws StaleContentException
     */
    private function publishOnce(DraftProvider $provider, DraftKey $key, ContentDraft $draft, int $userId, ?string $version, array $controls, string $comment = ''): array
    {
        $ready = $this->readyToPublish($provider, $key, $draft, $userId, $version, $controls);
        if (isset($ready['success'])) {
            return $ready;
        }
        ['change' => $change, 'draft' => $draft] = $ready;
        try {
            Transaction::run($this->db, fn () => $this->writePublished($ready, $userId));
        } catch (StaleContentException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->writeFailure($e, $key) + ['version' => $draft->version, 'draft' => $draft];
        }

        return $this->finish($provider, $key, $change, $draft, $userId, $comment);
    }

    /**
     * Alles vor der Transaktion: abgleichen, prüfen, vorbereiten.
     *
     * @param array<string, string> $controls
     * @return array<string, mixed> `provider`, `change`, `draft` und `published`; mit `success` eine fertige Antwort
     */
    private function readyToPublish(DraftProvider $provider, DraftKey $key, ContentDraft $draft, int $userId, ?string $version, array $controls): array
    {
        // Den Stand vor den Feldern lesen: Eine Änderung dazwischen fällt dann beim Schreiben auf.
        [$rowVersion, $published] = $provider instanceof AbstractDraftProvider ? $provider->snapshot($key) : [$provider->rowVersion($key), $provider->currentFields($key) ?? []];
        $merged = $this->rebase($provider, $draft, $published);
        if ($version !== null && !$this->isKnown($provider, $version, $draft, $merged['fields'])) {
            return $this->failure(self::CODE_CHANGED, 'changed') + ['version' => $draft->version, 'draft' => $draft];
        }
        if ($merged['conflicts'] !== []) {
            return $this->failure(self::CODE_CONFLICT, 'conflict_published', self::unitLabels($merged['conflicts'], $key->type)) + ['conflicts' => $merged['conflicts'], 'version' => $draft->version, 'draft' => $draft];
        }
        if ($this->changedUnits($provider, $merged['fields'], $published) === []) {
            if ($controls === []) {
                $this->removeUnchanged($provider, $draft, $userId);

                return ['success' => true, 'code' => self::CODE_UNCHANGED, 'message' => self::text('unchanged')];
            }
            $merged['fields'] = $published;
        }

        $refused = $this->publishRefusal($provider, $key, null, $merged['fields'], $published, $controls, $userId);
        if ($refused !== null) {
            return $refused + ['version' => $draft->version, 'draft' => $draft];
        }

        $change = $provider->clean($key, $merged['fields'], $userId, $merged['fields'], false, $controls);
        if (!$change instanceof DraftChange) {
            return $change + ['code' => self::CODE_INVALID, 'version' => $draft->version, 'draft' => $draft];
        }
        $change->rowVersion = $rowVersion;
        if ($draft->submittedAt !== '') {
            $change->savedMessage = self::text(self::audience($provider->row($key) ?? []) === 'public' ? 'approved_public' : 'approved');
        }
        $error = $provider->check($change);
        if ($error === null) {
            $error = $provider->prepare($change, function (array $media) use ($provider, &$draft, $change): void {
                $change->fields = array_replace($change->fields, $media);
                $draft = $this->storeMovedMedia($provider, $draft, $media);
            });
        }
        if ($error !== null) {
            return $error + ['code' => self::CODE_INVALID, 'version' => $draft->version, 'draft' => $draft];
        }

        return ['provider' => $provider, 'change' => $change, 'draft' => $draft, 'published' => $published];
    }

    /** In der Transaktion. @param array<string, mixed> $ready aus `readyToPublish()` */
    private function writePublished(array $ready, int $userId): void
    {
        $ready['provider']->apply($ready['change']);
        $this->markPublished($ready['provider'], $ready['change']->key, $ready['published'], $ready['draft'], $userId);
    }

    // ── Release-Pakete ──────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Was gegen das Veröffentlichen der Arbeitsfassung in einem Paket spricht. Ob die Freigabestufen frei sind, prüft ApprovalRunService.
     *
     * @internal für ReleaseDraftedContent, unter der Speichersperre; schreibt innerhalb von `reading()` nichts
     * @param (\Closure(string): bool)|null $can
     * @return array<string, mixed>|null Fehlerantwort oder null
     */
    public function releaseRefusal(DraftKey $key, int $userId, ?\Closure $can = null): ?array
    {
        $provider = $this->available() ? $this->providerFor($key) : null;
        $row = $provider?->row($key);
        $draft = $row !== null ? $this->find($key, $provider) : null;
        if ($draft === null || $draft->isFinished()) {
            return $this->failure(self::CODE_UNCHANGED, 'unchanged');
        }
        if (!$draft->readable) {
            return $this->failure(self::CODE_INVALID, 'unreadable');
        }
        $pending = $draft->status === ContentDraft::STATUS_PENDING;
        $refused = match (true) {
            $this->gate->hasStages($provider->workflowType($row)) => $this->hasReviewRight($provider, $row, $draft, $userId, $can) ? null : $this->failure(self::CODE_FORBIDDEN, 'publish_forbidden'),
            $pending && ($review = $this->reviewRefusal($provider, $row, $draft, $userId, $can)) !== null => $review,
            !$provider->canPublish($row, $userId, $can) => $this->failure(self::CODE_FORBIDDEN, 'publish_forbidden'),
            default => null,
        };
        if ($refused === null && (RuleFlags::hasAreaRules() || RuleFlags::hasAccessRules())) {
            $published = $provider->currentFields($key) ?? [];
            $refused = $this->publishRefusal($provider, $key, $row, $this->rebase($provider, $draft, $published)['fields'], $published, [], $userId);
        }

        return $refused ?? $this->publishBlocked($key, $userId);
    }

    /**
     * Arbeitsfassung für ein Paket vorbereiten.
     *
     * @internal für ReleaseDraftedContent, unter der Speichersperre und innerhalb von `PublishGate::exempt()`
     * @return array<string, mixed> Vorgang für `writeRelease()`; mit `success` eine Antwort, dann gibt es nichts zu schreiben
     */
    public function prepareRelease(DraftKey $key, int $userId): array
    {
        $provider = $this->providerFor($key);
        $draft = $provider !== null ? $this->load($provider, $key) : null;

        return $draft === null || !$draft->readable || $draft->isFinished()
            ? $this->failure(self::CODE_MISSING, 'missing')
            : $this->readyToPublish($provider, $key, $draft, $userId, $draft->version, []);
    }

    /**
     * Vorbereitete Arbeitsfassung in der Transaktion des Pakets schreiben. Danach holt `find()` die Folgeaktionen nach.
     *
     * @internal für ReleaseDraftedContent
     * @param array<string, mixed> $ready aus `prepareRelease()`
     * @return string bisheriger Stand der Felder als JSON, so wie eine Arbeitsfassung ihn speichert
     * @throws StaleContentException
     */
    public function writeRelease(array $ready, int $userId): string
    {
        $this->writePublished($ready, $userId);

        return $this->encode($ready['provider'], $ready['published']);
    }

    /**
     * Was dagegen spricht, den Stand vor einem Paket zurückzuschreiben, etwa eine inzwischen vergebene Adresse. Schreibt nichts.
     *
     * @internal für AbstractReleasable, innerhalb von `PublishGate::exempt()`
     * @param array<string, mixed> $fields aus `writeRelease()`
     * @return array<string, mixed>|null Fehlerantwort oder null
     */
    public function revertRefusal(DraftKey $key, array $fields, int $userId): ?array
    {
        $change = $this->revertChange($key, $fields, $userId);

        if (!$change instanceof DraftChange) {
            return $change;
        }
        $provider = $this->providerFor($key);

        return $provider === null ? null : (RuleFlags::hasAreaRules() || RuleFlags::hasAccessRules() ? $this->publishRefusal($provider, $key, null, $change->fields, $provider->currentFields($key) ?? [], [], $userId) : null) ?? $provider->check($change);
    }

    /**
     * Rücknahme eines Pakets vorbereiten: dieselben Phasen wie beim Veröffentlichen, mit dem Stand vor dem Paket.
     *
     * @internal für AbstractReleasable, unter der Speichersperre und innerhalb von `PublishGate::exempt()`
     * @param array<string, mixed> $fields aus `writeRelease()`
     * @return array<string, mixed> Vorgang für `writeRevert()`; mit `success` eine Fehlerantwort
     */
    public function prepareRevert(DraftKey $key, array $fields, int $userId): array
    {
        $change = $this->revertChange($key, $fields, $userId);
        if (!$change instanceof DraftChange) {
            return $change;
        }
        $provider = $this->providerFor($key) ?? throw new \LogicException('Ohne Anbieter keine Rücknahme.');
        $published = $provider->currentFields($key) ?? [];
        $error = $provider->check($change) ?? $provider->prepare($change, static function (array $media) use ($change): void {
            $change->fields = array_replace($change->fields, $media);
        });

        return $error !== null ? $error + ['success' => false] : ['provider' => $provider, 'change' => $change, 'published' => $published];
    }

    /** @param array<string, mixed> $fields @return DraftChange|array<string, mixed> */
    private function revertChange(DraftKey $key, array $fields, int $userId): DraftChange|array
    {
        $provider = $this->available() ? $this->providerFor($key) : null;
        if ($provider === null || $fields === []) {
            return $this->failure(self::CODE_UNAVAILABLE, 'unavailable');
        }
        // Wie beim Veröffentlichen: erst den Stand lesen, dann die Felder.
        $rowVersion = $provider->rowVersion($key);
        $fields = DraftFields::pick(array_merge(...array_values($provider->fields())), DraftFields::unpack($provider->dates(), $fields), $provider->currentFields($key) ?? []);
        $change = $provider->clean($key, $fields, $userId, $fields);
        if ($change instanceof DraftChange) {
            $change->rowVersion = $rowVersion;
        }

        return $change;
    }

    /**
     * Stand vor dem Paket in der Transaktion der Rücknahme schreiben. Danach holt `find()` die Folgeaktionen nach.
     *
     * @internal für AbstractReleasable
     * @param array<string, mixed> $ready aus `prepareRevert()`
     * @return string zurückgenommener Stand der Felder als JSON, für `keepReverted()`
     * @throws StaleContentException
     */
    public function writeRevert(array $ready, int $userId): string
    {
        ['provider' => $provider, 'change' => $change, 'published' => $published] = $ready;
        $provider->apply($change);
        $current = (array) $provider->currentFields($change->key);
        [$fields, $base] = [$this->encode($provider, $current), $this->encode($provider, $published)];
        if (!$this->repository()->fits($fields, $base)) {
            throw new \DomainException(self::text('too_large'));
        }
        // Der Vermerk einer laufenden Veröffentlichung: Bricht der Prozess nach dem Commit ab, schließt der nächste Aufruf sie ab.
        $this->repository()->insert($change->key, $this->title($current), $fields, $base, '', DraftFields::version($provider, $change->key, $current), ChangeSource::current(), $userId);
        $draft = $this->repository()->find($change->key);
        if ($draft === null || !$this->repository()->update($draft, ['status' => ContentDraft::STATUS_PUBLISHING])) {
            throw new StaleContentException('Der Inhalt wurde inzwischen geändert.');
        }

        return $base;
    }

    /**
     * Zurückgenommenen Text als Arbeitsfassung ablegen. Gibt es schon eine, bleibt sie: Dann war dieser Schritt fertig, oder jemand
     * bearbeitet den Inhalt schon wieder.
     *
     * @internal für AbstractReleasable, unter der Speichersperre nach `find()`
     * @param array<string, mixed> $fields aus `writeRevert()`
     */
    public function keepReverted(DraftKey $key, array $fields, int $userId): void
    {
        $provider = $this->providerFor($key);
        $row = $provider?->row($key);
        if ($row === null || $fields === [] || !$provider->supports($key, $row) || $this->repository()->find($key) !== null) {
            return;
        }
        $published = $provider->currentFields($key) ?? [];
        $fields = DraftFields::pick(array_merge(...array_values($provider->fields())), DraftFields::unpack($provider->dates(), $fields), $published);
        $result = $this->store($provider, $key, null, $fields, $published, [], $published, $userId, false, []);
        if (!$result['success']) {
            throw new \RuntimeException((string) ($result['error'] ?? ''));
        }
    }

    /** Verschobene Dateien sofort in der Fassung nachziehen: Scheitert das Veröffentlichen danach, zeigt sie sonst ins Leere. */
    private function storeMovedMedia(DraftProvider $provider, ContentDraft $draft, array $media): ContentDraft
    {
        $media = array_intersect_key($media, $draft->fields);
        $fields = array_replace($draft->fields, $media);
        if ($fields === $draft->fields) {
            return $draft;
        }
        $version = DraftFields::version($provider, $draft->key, $fields);
        // Nur der Ort der Datei ändert sich, geprüft ist sie schon.
        $row = ApprovalStages::types() !== [] ? $provider->row($draft->key) ?? [] : [];
        $type = $row !== [] ? $provider->workflowType($row) : '';
        $runs = ApprovalRunService::getInstance();
        $run = ApprovalStages::isActive($type) ? $runs->open($type, $draft->key->id, $draft->key->locale) : null;
        $run = $run !== null && $run['version'] === $runs->draftSubject($provider, $row, $draft)->version ? $run : null;
        if (!$this->repository()->update($draft, ['fields_json' => $this->encode($provider, $fields), 'version' => $version])) {
            throw new StaleContentException('Die Arbeitsfassung wurde inzwischen geändert.');
        }
        if ($run !== null) {
            $runs->keep($run);
        }

        return $this->load($provider, $draft->key) ?? throw new StaleContentException('Die Arbeitsfassung wurde inzwischen entfernt.');
    }

    /**
     * In der Transaktion des Schreibens: Ab dem Commit steht fest, dass die Zeile diese Fassung enthält, und was für die Folgeaktionen
     * noch gebraucht wird.
     *
     * @param array<string, mixed> $before veröffentlichter Stand davor
     */
    private function markPublished(DraftProvider $provider, DraftKey $key, array $before, ContentDraft $draft, int $userId): void
    {
        $marked = $this->repository()->update($draft, [
            'fields_json' => $this->encode($provider, (array) $provider->currentFields($key)),
            'base_json' => $this->encode($provider, $before),
            'status' => ContentDraft::STATUS_PUBLISHING,
            'updated_by' => $userId,
        ]);
        if (!$marked) {
            throw new StaleContentException('Die Arbeitsfassung wurde inzwischen geändert.');
        }
    }

    /**
     * Folgeaktionen, Verlauf und Aufräumen nach dem Commit.
     *
     * @return array<string, mixed> Antwort des Speicherns
     */
    private function finish(DraftProvider $provider, DraftKey $key, DraftChange $change, ContentDraft $draft, int $userId, string $comment = ''): array
    {
        $this->finishing[(string) $key] = true;
        try {
            $result = $this->gate->enforced(static fn (): array => $provider->announce($change));
        } catch (\Throwable $e) {
            // Veröffentlicht ist der Inhalt schon; eine Fehlermeldung wäre falsch.
            $this->log('Folgeaktion nach dem Veröffentlichen fehlgeschlagen.', $key, $e);
            $result = ['success' => true, 'message' => self::text('published_with_notice')];
        } finally {
            unset($this->finishing[(string) $key]);
        }
        $this->closePublished($provider, $key, $draft, $userId, $comment);

        return $result;
    }

    /** Veröffentlichte Fassung löschen und den Vorgang in Verlauf und Protokoll festhalten. */
    private function closePublished(DraftProvider $provider, DraftKey $key, ContentDraft $draft, int $userId, string $comment = ''): void
    {
        $row = $provider->row($key) ?? [];
        if ($row !== []) {
            ApprovalRunService::getInstance()->close($provider->workflowType($row), $key->id, $key->locale, ApprovalRunService::PUBLISHED);
        }
        $this->deleteDraft($provider, $row, $draft);
        // Zurückgezogenes und Zurückgegebenes hat keine Einreichung mehr: Steht noch eine da, war das eine Freigabe.
        if ($draft->submittedAt !== '') {
            $this->recordStep($provider, $row, $draft, ContentWorkflow::ACTION_DRAFT_APPROVED, 'approved', $userId, $comment);
        }
        $this->workflow($provider->workflowType($row), $key, ContentWorkflow::ACTION_DRAFT_PUBLISHED, $userId);
        $this->audit('content.draft_published', 'Arbeitsfassung veröffentlicht', $key, $userId);
        $this->emit('cms_content_draft_published', $key, ['user_id' => $userId, 'version' => $draft->version]);
    }

    // ── Freigabe ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Zur Prüfung einreichen; die veröffentlichte Fassung bleibt, wie sie ist. Dieselbe Anfrage ein zweites Mal ändert nichts, nach
     * weiteren Änderungen beginnt die Prüfung neu.
     *
     * @param string $version Version, die geprüft werden soll
     * @param (\Closure(string): bool)|null $can
     * @return array<string, mixed>
     */
    public function submit(DraftKey $key, int $userId, string $version, string $comment = '', ?\Closure $can = null): array
    {
        return $this->locked($key, $userId, $can, function (DraftProvider $provider, array $row, ?ContentDraft $draft) use ($key, $userId, $version, $comment): array {
            if ($provider->workflowType($row) === '') {
                return $this->failure(self::CODE_UNAVAILABLE, 'review_unavailable');
            }
            if ($draft === null) {
                return $this->failure(self::CODE_MISSING, 'missing');
            }
            if (!$provider->supports($key, $row)) {
                return $this->failure(self::CODE_REVIEW, $draft->status === ContentDraft::STATUS_PENDING ? 'review_expired_pending' : 'review_expired');
            }
            $merged = $this->rebase($provider, $draft, $provider->currentFields($key) ?? []);
            if (!$this->isKnown($provider, $version, $draft, $merged['fields'])) {
                return $this->failure(self::CODE_CHANGED, 'changed') + ['version' => $draft->version, 'draft' => $draft];
            }
            if ($draft->status === ContentDraft::STATUS_PENDING && $draft->updatedAt <= $draft->submittedAt) {
                return ['success' => true, 'message' => self::text('submitted')];
            }
            // Wer einreicht, weiß eher als die prüfende Person, welcher Text gilt.
            if ($merged['conflicts'] !== []) {
                return $this->failure(self::CODE_CONFLICT, 'conflict_published', self::unitLabels($merged['conflicts'], $key->type)) + ['conflicts' => $merged['conflicts']];
            }
            $change = $provider->clean($key, $merged['fields'], $userId, $merged['fields']);
            $error = $change instanceof DraftChange ? $provider->check($change) : $change;
            if ($error !== null) {
                return $error + ['code' => self::CODE_INVALID];
            }
            if (!$this->repository()->update($draft, ['status' => ContentDraft::STATUS_PENDING, 'submitted_by' => $userId, 'submitted_at' => date('Y-m-d H:i:s')])) {
                return $this->failure(self::CODE_CHANGED, 'changed');
            }
            $this->recordStep($provider, $row, $draft, ContentWorkflow::ACTION_DRAFT_SUBMITTED, 'submitted', $userId, $comment);

            return ['success' => true, 'message' => self::text('submitted')];
        });
    }

    /**
     * Freigeben und veröffentlichen, in einem Schritt und unter derselben Sperre. Mit Freigabestufen (4.5.1) gibt das die laufende frei;
     * erst die letzte veröffentlicht, `published` in der Antwort sagt es.
     *
     * @param string $version Version, die geprüft wurde
     * @param (\Closure(string): bool)|null $can
     * @return array<string, mixed> wie `publish()`
     */
    public function approve(DraftKey $key, int $userId, string $version, string $comment = '', ?\Closure $can = null): array
    {
        if (!$this->gate->sourceMayPublish()) {
            return $this->failure(self::CODE_FORBIDDEN, 'source_forbidden');
        }

        return $this->locked($key, $userId, $can, function (DraftProvider $provider, array $row, ?ContentDraft $draft) use ($key, $userId, $version, $comment, $can): array {
            if ($this->gate->hasStages($provider->workflowType($row))) {
                return $this->staged($provider, $row, $draft, $version, static fn (ApprovalRunService $runs, string $type, string $seen): array => $runs->approve($type, $key->id, $userId, $seen, $comment, $key->locale, $can));
            }
            $refused = $this->reviewRefusal($provider, $row, $draft, $userId, $can);
            if ($refused !== null || $draft === null) {
                return $refused ?? $this->failure(self::CODE_MISSING, 'missing');
            }
            if (!$provider->canPublish($row, $userId, $can)) {
                return $this->failure(self::CODE_FORBIDDEN, 'publish_forbidden');
            }
            if (!$provider->supports($key, $row)) {
                return $this->failure(self::CODE_REVIEW, 'review_expired_pending');
            }
            $inRelease = $this->inRelease($provider, $key, $row, $draft);
            if ($inRelease !== null) {
                return $inRelease;
            }

            return $this->publishAttempts($provider, $key, $draft, $userId, $version, [], $comment);
        });
    }

    /**
     * Zurückgeben: Die Arbeitsfassung bleibt, wartet aber nicht mehr auf eine Prüfung.
     *
     * @param string $comment Begründung, Pflicht
     * @param (\Closure(string): bool)|null $can
     * @return array<string, mixed>
     */
    public function returnToAuthor(DraftKey $key, int $userId, string $comment, ?\Closure $can = null): array
    {
        $comment = ContentWorkflow::cleanComment($comment);

        return $this->locked($key, $userId, $can, function (DraftProvider $provider, array $row, ?ContentDraft $draft) use ($key, $userId, $comment, $can): array {
            if ($draft !== null && $this->gate->hasStages($provider->workflowType($row))) {
                return ApprovalRunService::getInstance()->returnToAuthor($provider->workflowType($row), $key->id, $userId, $comment, $key->locale);
            }
            $refused = $this->reviewRefusal($provider, $row, $draft, $userId, $can);
            if ($refused !== null || $draft === null) {
                return $refused ?? $this->failure(self::CODE_MISSING, 'missing');
            }
            if ($comment === '') {
                return $this->failure(self::CODE_INVALID, 'return_comment');
            }

            return $this->endSubmission($provider, $row, $draft, ContentWorkflow::ACTION_DRAFT_RETURNED, 'returned', $userId, $comment);
        });
    }

    /**
     * Notfallfreigabe der Arbeitsfassung: überspringt die offenen Freigabestufen (4.5.1).
     *
     * @param string $version Version, die geprüft wurde
     * @param (\Closure(string): bool)|null $can
     * @return array<string, mixed>
     */
    public function approveEmergency(DraftKey $key, int $userId, string $version, string $reason, ?\Closure $can = null): array
    {
        return $this->locked($key, $userId, $can, fn (DraftProvider $provider, array $row, ?ContentDraft $draft): array => $this->staged($provider, $row, $draft, $version,
            static fn (ApprovalRunService $runs, string $type, string $seen): array => $runs->emergency($type, $key->id, $userId, $seen, $reason, $key->locale, $can)));
    }

    /**
     * „Jetzt veröffentlichen“: Alle Freigabestufen sind frei, die Fassung gehört zu keinem Paket mehr (4.5.1).
     *
     * @param string $version Version, die freigegeben wurde
     * @param (\Closure(string): bool)|null $can
     * @return array<string, mixed>
     */
    public function publishNow(DraftKey $key, int $userId, string $version, ?\Closure $can = null): array
    {
        return $this->locked($key, $userId, $can, fn (DraftProvider $provider, array $row, ?ContentDraft $draft): array => $this->staged($provider, $row, $draft, $version,
            static fn (ApprovalRunService $runs, string $type, string $seen): array => $runs->publishApproved($type, $key->id, $userId, $seen, $key->locale, $can)));
    }

    /**
     * Entscheidung bei Freigabestufen: Die genannte Version muss die heutige sein, dann gilt ihr Stand als gesehen.
     *
     * @param array<string, mixed> $row
     * @param \Closure(ApprovalRunService, string, string): array<string, mixed> $decide Typ und gesehener Stand
     * @return array<string, mixed>
     */
    private function staged(DraftProvider $provider, array $row, ?ContentDraft $draft, string $version, \Closure $decide): array
    {
        if ($draft === null || $draft->status !== ContentDraft::STATUS_PENDING) {
            return $draft === null ? $this->failure(self::CODE_MISSING, 'missing') : $this->failure(self::CODE_REVIEW, 'not_pending');
        }
        $runs = ApprovalRunService::getInstance();
        if (!$this->isKnown($provider, $version, $draft, $this->mergedFields($draft->key, $provider, $draft))) {
            return $this->failure(self::CODE_CHANGED, 'changed') + ['version' => $draft->version, 'draft' => $draft];
        }

        return $decide($runs, $provider->workflowType($row), $runs->draftSubject($provider, $row, $draft)->version);
    }

    /**
     * Felder, wie sie heute veröffentlicht würden: die Arbeitsfassung nach dem stillen Abgleich.
     *
     * @internal Prüft keine Rechte.
     * @return array<string, mixed>
     */
    public function mergedFields(DraftKey $key, DraftProvider $provider, ContentDraft $draft): array
    {
        return $this->rebase($provider, $draft, $provider->currentFields($key) ?? [])['fields'];
    }

    /**
     * Grund, aus dem sich die Arbeitsfassung so nicht veröffentlichen ließe.
     *
     * @internal für ApprovalRunService, unter der Speichersperre
     * @return array<string, mixed>|null
     */
    public function publishBlocked(DraftKey $key, int $userId): ?array
    {
        $provider = $this->providerFor($key);
        $row = $provider?->row($key);
        $draft = $row !== null ? $this->load($provider, $key) : null;
        if ($draft === null || !$draft->readable) {
            return $this->failure(self::CODE_MISSING, 'missing');
        }
        if (!$provider->supports($key, $row)) {
            return $this->failure(self::CODE_REVIEW, 'review_expired_pending');
        }
        $merged = $this->rebase($provider, $draft, $provider->currentFields($key) ?? []);
        if ($merged['conflicts'] !== []) {
            return $this->failure(self::CODE_CONFLICT, 'conflict_published', self::unitLabels($merged['conflicts'], $key->type)) + ['conflicts' => $merged['conflicts']];
        }
        $change = $provider->clean($key, $merged['fields'], $userId, $merged['fields']);

        return $change instanceof DraftChange ? $provider->check($change) : $change;
    }

    /**
     * Freigegebene Arbeitsfassung veröffentlichen.
     *
     * @internal ApprovalRunService hat unter der Speichersperre geprüft, dass alle Stufen für genau diesen Stand frei sind.
     * @param (\Closure(string): bool)|null $can
     * @return array<string, mixed>
     */
    public function publishApproved(DraftKey $key, int $userId, string $comment = '', ?\Closure $can = null): array
    {
        return $this->locked($key, $userId, $can, fn (DraftProvider $provider, array $row, ?ContentDraft $draft): array => $draft === null
            ? $this->failure(self::CODE_MISSING, 'missing')
            : $this->gate->exempt(fn (): array => $this->publishAttempts($provider, $key, $draft, $userId, $draft->version, [], $comment)));
    }

    /**
     * Zurückgegebene Arbeitsfassung wieder öffnen.
     *
     * @internal Recht und Begründung hat ApprovalRunService geprüft.
     * @return array<string, mixed>
     */
    public function endReview(DraftKey $key, int $userId, string $comment): array
    {
        $provider = $this->providerFor($key);
        $draft = $provider !== null ? $this->load($provider, $key) : null;

        return $draft === null ? $this->failure(self::CODE_MISSING, 'missing')
            : $this->endSubmission($provider, $provider->row($key) ?? [], $draft, ContentWorkflow::ACTION_DRAFT_RETURNED, 'returned', $userId, $comment);
    }

    /**
     * Einreichung zurückziehen; das kann jede beteiligte Person. Alle anderen geben zurück und begründen es.
     *
     * @param (\Closure(string): bool)|null $can
     * @return array<string, mixed>
     */
    public function withdraw(DraftKey $key, int $userId, ?\Closure $can = null): array
    {
        return $this->locked($key, $userId, $can, function (DraftProvider $provider, array $row, ?ContentDraft $draft) use ($userId, $can): array {
            if ($draft === null || $draft->status !== ContentDraft::STATUS_PENDING) {
                return $draft === null ? $this->failure(self::CODE_MISSING, 'missing') : $this->failure(self::CODE_REVIEW, 'not_pending');
            }
            if (!$this->mayWithdraw($provider, $row, $draft, $userId, $can)) {
                return $this->failure(self::CODE_FORBIDDEN, 'withdraw_forbidden');
            }

            return $this->endSubmission($provider, $row, $draft, ContentWorkflow::ACTION_DRAFT_WITHDRAWN, 'withdrawn', $userId);
        });
    }

    /**
     * Was das Konto mit der Arbeitsfassung im Freigabeablauf tun kann, für die Ansicht. null ohne Freigabe für diesen Inhalt.
     *
     * @param array<string, mixed> $row
     * @param (\Closure(string): bool)|null $can
     * @return array{type: string, pending: bool, expired: bool, can_review: bool, can_return: bool, can_withdraw: bool, can_submit: bool, involved: bool, alone: bool, right: bool, stages: array<string, mixed>|null}|null `alone`: beteiligt, und
     *         kein anderes Konto könnte freigeben; `stages`: Fortschritt der Freigabestufen wie aus `ApprovalRunService::state()` (4.5.1)
     */
    public function review(DraftProvider $provider, array $row, ?ContentDraft $draft, DraftKey $key, int $userId, ?\Closure $can = null): ?array
    {
        $type = $provider->workflowType($row);
        if ($type === '') {
            return null;
        }
        $pending = $draft?->status === ContentDraft::STATUS_PENDING;
        $supported = $provider->supports($key, $row);
        $involved = $draft !== null ? self::involved($row, $draft) : [];
        $right = $this->hasReviewRight($provider, $row, $draft, $userId, $can);
        $runs = ApprovalRunService::getInstance();
        $stages = $pending && $this->gate->hasStages($type) ? $runs->state($type, $key->id, $userId, $key->locale, $runs->draftSubject($provider, $row, $draft)) : null;
        if ($stages !== null) {
            return [
                'type' => $type,
                'pending' => true,
                'expired' => !$supported,
                'can_review' => $supported && $stages['can_approve'],
                'can_return' => $stages['can_return'],
                'can_withdraw' => $stages['can_withdraw'],
                'can_submit' => $supported && $draft->updatedAt > $draft->submittedAt && $stages['can_withdraw'],
                'involved' => in_array($userId, $involved, true),
                'alone' => false,
                'right' => $right,
                'stages' => ['can_emergency' => $supported && $stages['can_emergency'], 'can_publish' => $supported && $stages['can_publish']] + $stages,
            ];
        }
        // Zurückgeben geht immer: Ist der Inhalt nicht mehr veröffentlicht, wäre die Fassung sonst in der Prüfung gefangen.
        $reviews = $pending && $this->reviewRefusal($provider, $row, $draft, $userId, $can) === null;

        return [
            'type' => $type,
            'pending' => $pending,
            'expired' => $pending && !$supported,
            'can_review' => $reviews && $supported,
            'can_return' => $reviews,
            'can_withdraw' => $pending && $this->mayWithdraw($provider, $row, $draft, $userId, $can),
            'can_submit' => $supported && (!$pending || $draft->updatedAt > $draft->submittedAt),
            'involved' => in_array($userId, $involved, true),
            // Sonst steckte die Änderung fest: Diese Person darf sie nicht freigeben, und eine andere gibt es nicht.
            'alone' => $pending && $right && in_array($userId, $involved, true) && !ContentWorkflow::instance()->hasReviewer($type, $involved, $this->reviewScope($provider, $row, $draft)),
            'right' => $right,
            'stages' => null,
        ];
    }

    /**
     * Zeile der Arbeitsfassung für einen Vorschau-Link; null ohne Fassung oder ohne Vorschau für diesen Typ.
     *
     * @internal Prüft keine Rechte; das Token des Links hat der Aufrufer geprüft.
     * @return array<string, mixed>|null
     */
    public function previewRow(string $workflowType, int $id, string $locale): ?array
    {
        $key = self::previewKey($workflowType, $id, $locale);
        $provider = $this->available() ? $this->providerFor($key) : null;
        $row = $provider?->row($key);
        $draft = $row !== null && $provider->workflowType($row) === $workflowType ? $this->find($key, $provider) : null;

        return $draft !== null && $draft->readable && !$draft->isFinished()
            ? $provider->previewRow($key, $this->rebase($provider, $draft, $provider->currentFields($key) ?? [])['fields'], $locale)
            : null;
    }

    /** Fassung, die ein Vorschau-Link in dieser Sprache zeigt: Deutsch und Englisch stehen zusammen in einer. */
    public static function previewKey(string $workflowType, int $id, string $locale): DraftKey
    {
        return new DraftKey(ContentWorkflow::draftEntity($workflowType), $id, LocaleRegistry::isTableLocale($locale) ? $locale : '');
    }

    /**
     * Alle, die an der Fassung beteiligt waren. Keiner von ihnen gibt sie frei.
     *
     * @param array<string, mixed> $row
     * @return list<int>
     */
    private static function involved(array $row, ContentDraft $draft): array
    {
        return array_values(array_unique(array_filter([self::authorId($row), $draft->submittedBy, $draft->createdBy, ...$draft->editors])));
    }

    /** @param array<string, mixed> $row bei einer Sprachfassung steht der Autor am Inhalt selbst */
    private static function authorId(array $row): int
    {
        return (int) ($row['author_id'] ?? $row['entity']['author_id'] ?? 0);
    }

    /** @param array<string, mixed> $row bei einer Sprachfassung zählt auch der Inhalt selbst */
    private static function inTrash(array $row): bool
    {
        return in_array(ContentStatus::TRASH, [$row['status'] ?? '', $row['entity']['status'] ?? ''], true);
    }

    /** @param array<string, mixed> $row @param ContentDraft|null $draft null: noch keine Fassung, dann zählt das Recht in irgendeiner Sprache */
    private function hasReviewRight(DraftProvider $provider, array $row, ?ContentDraft $draft, int $userId, ?\Closure $can): bool
    {
        $type = $provider->workflowType($row);
        if ($type === '' || !$this->gate->hasRight($type, $userId, self::authorId($row), $can)) {
            return false;
        }
        $actor = FieldGuard::restrictedActor($userId, $type);
        if ($actor === null) {
            return true;
        }

        return $draft !== null ? $this->reviewScope($provider, $row, $draft)->allows($actor)
            : ContentRights::withinRules($actor, ContentRights::PUBLISH, RightsSubject::ofRow($type, is_array($row['entity'] ?? null) ? $row['entity'] : $row))->allowed;
    }

    /** @param array<string, mixed> $row */
    private function mayWithdraw(DraftProvider $provider, array $row, ContentDraft $draft, int $userId, ?\Closure $can): bool
    {
        return in_array($userId, self::involved($row, $draft), true) || !$this->hasReviewRight($provider, $row, $draft, $userId, $can);
    }

    /**
     * Grund, aus dem das Konto die Fassung weder freigeben noch zurückgeben kann.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function reviewRefusal(DraftProvider $provider, array $row, ?ContentDraft $draft, int $userId, ?\Closure $can): ?array
    {
        return match (true) {
            $provider->workflowType($row) === '' => $this->failure(self::CODE_UNAVAILABLE, 'review_unavailable'),
            $draft === null => $this->failure(self::CODE_MISSING, 'missing'),
            $draft->status !== ContentDraft::STATUS_PENDING => $this->failure(self::CODE_REVIEW, 'not_pending'),
            !$this->hasReviewRight($provider, $row, $draft, $userId, $can) => $this->failure(self::CODE_FORBIDDEN, 'review_forbidden'),
            in_array($userId, self::involved($row, $draft), true) => $this->failure(self::CODE_FORBIDDEN, 'review_involved'),
            default => null,
        };
    }

    private function closeSubmission(ContentDraft $draft): bool
    {
        return $this->repository()->update($draft, ['status' => ContentDraft::STATUS_DRAFT, 'submitted_by' => 0, 'submitted_at' => null]);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function endSubmission(DraftProvider $provider, array $row, ContentDraft $draft, string $action, string $step, int $userId, string $comment = ''): array
    {
        if (!$this->closeSubmission($draft)) {
            return $this->failure(self::CODE_CHANGED, 'changed');
        }
        $this->recordStep($provider, $row, $draft, $action, $step, $userId, $comment);

        return ['success' => true, 'message' => self::text($step)];
    }

    /**
     * Schritt in Verlauf und Protokoll, Mitteilung an die Beteiligten und Hook.
     *
     * @param array<string, mixed> $row
     * @param ContentDraft $draft Stand vor dem Schritt
     * @param string $step `submitted`, `approved`, `returned` oder `withdrawn`
     */
    private function recordStep(DraftProvider $provider, array $row, ContentDraft $draft, string $action, string $step, int $userId, string $comment = ''): void
    {
        $key = $draft->key;
        $type = $provider->workflowType($row);
        $deciders = ApprovalStages::isActive($type) ? $this->trackRun($provider, $row, $draft, $type, $step, $userId, $comment) : null;
        if ($type !== '') {
            ContentWorkflow::instance()->recordDraftEvent($type, $key->id, $action, $userId, $comment, $key->locale, [
                'title' => (string) ($row['entity']['title'] ?? $row['title'] ?? ''),
                'edit_url' => $provider->editUrl($key),
                'submitter_id' => $step === 'submitted' ? $userId : $draft->submittedBy,
                'editors' => $draft->editors,
                'scope' => RuleFlags::hasAreaRules() && $row !== [] ? $this->reviewScope($provider, $row, $step === 'submitted' ? $this->load($provider, $key) ?? $draft : $draft) : null,
            ] + ($deciders !== null ? ['deciders' => $deciders] : []));
        }
        $this->audit('content.draft_' . $step, ContentWorkflow::actionLabel($action), $key, $userId);
        $this->emit('cms_content_draft_' . $step, $key, ['user_id' => $userId, 'version' => $draft->version, 'submitted_by' => $step === 'submitted' ? $userId : $draft->submittedBy]);
    }

    /**
     * Durchlauf der Freigabestufen zum Schritt beginnen oder beenden (4.5.1).
     *
     * @param array<string, mixed> $row
     * @return list<int>|null Konten, die von einer Einreichung oder einem Rückzug erfahren; null: die üblichen
     */
    private function trackRun(DraftProvider $provider, array $row, ContentDraft $draft, string $type, string $step, int $userId, string $comment): ?array
    {
        $runs = ApprovalRunService::getInstance();
        $key = $draft->key;
        if ($step === 'submitted') {
            $subject = $runs->draftSubject($provider, $row, $this->load($provider, $key) ?? $draft);
            $runs->start($subject, $userId);

            return $runs->waitingFor($type, $key->id, $key->locale, $subject);
        }
        if ($step !== 'withdrawn') {
            $runs->close($type, $key->id, $key->locale, $step === 'returned' ? ApprovalRunService::RETURNED : ApprovalRunService::PUBLISHED, $userId, $comment);

            return null;
        }
        $deciders = $runs->waitingFor($type, $key->id, $key->locale, $runs->draftSubject($provider, $row, $draft));
        $runs->close($type, $key->id, $key->locale, ApprovalRunService::WITHDRAWN, $userId);

        return $deciders;
    }

    /** Fassung löschen. Ihre Vorschau-Links enden mit ihr. @param array<string, mixed> $row */
    private function deleteDraft(DraftProvider $provider, array $row, ContentDraft $draft): bool
    {
        if (!$this->repository()->delete($draft)) {
            return false;
        }
        $type = $provider->workflowType($row);
        if ($type !== '') {
            ContentWorkflow::instance()->deleteDraftLinks($type, $draft->key->id, $draft->key->locale);
            if ($draft->status === ContentDraft::STATUS_PENDING && !$draft->isFinished()) {
                ApprovalRunService::getInstance()->close($type, $draft->key->id, $draft->key->locale, ApprovalRunService::WITHDRAWN);
            }
        }

        return true;
    }

    // ── Aufräumen ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Täglicher Lauf: abgebrochene Veröffentlichungen abschließen und Fassungen gelöschter Inhalte entfernen. Alte Fassungen bleiben.
     *
     * @return array{resumed: int, orphans: int}
     */
    public function maintain(): array
    {
        if (!$this->available()) {
            return ['resumed' => 0, 'orphans' => 0];
        }
        $interrupted = $this->repository()->interrupted();
        array_map($this->find(...), $interrupted);

        return ['resumed' => count($interrupted), 'orphans' => $this->repository()->deleteOrphans()];
    }

    /** Unter der Sperre: Abgebrochenes abschließen, Fassung ohne Unterschied entfernen. */
    private function tidy(DraftProvider $provider, DraftKey $key): ?ContentDraft
    {
        $draft = $this->loadActive($provider, $key);
        $published = $draft !== null && $draft->readable ? $provider->currentFields($key) : null;
        if ($published !== null && $this->changedUnits($provider, $draft->fields, $published) === []) {
            $this->removeUnchanged($provider, $draft, 0);

            return null;
        }

        return $draft;
    }

    /** Fassung unter der Sperre laden; eine abgebrochene Veröffentlichung wird vorher abgeschlossen. */
    private function loadActive(DraftProvider $provider, DraftKey $key): ?ContentDraft
    {
        $draft = $this->load($provider, $key);
        if ($draft === null || !$draft->isFinished()) {
            return $draft;
        }
        if ($draft->status === ContentDraft::STATUS_RESUMING || !$this->repository()->update($draft, ['status' => ContentDraft::STATUS_RESUMING])) {
            $this->log('Folgeaktionen einer Veröffentlichung sind zweimal abgebrochen und werden nicht wiederholt.', $key);
            $this->closePublished($provider, $key, $draft, $draft->updatedBy);

            return null;
        }
        // Gilt die Zeile nicht mehr so, wie sie veröffentlicht wurde, hat danach jemand gespeichert und dabei alles Nötige ausgelöst.
        $published = $provider->currentFields($key) ?? [];
        $change = $published !== [] && $this->changedUnits($provider, $draft->fields, $published) === []
            ? $provider->resume($key, $draft->fields, $draft->base, $draft->updatedBy)
            : null;
        if ($change !== null) {
            ChangeSource::during(ChangeSource::HUMAN, fn (): array => $this->finish($provider, $key, $change, $draft, $draft->updatedBy));
        } else {
            $this->log('Folgeaktionen einer abgebrochenen Veröffentlichung entfallen, der Inhalt wurde inzwischen geändert.', $key);
            $this->closePublished($provider, $key, $draft, $draft->updatedBy);
        }

        return null;
    }

    private function removeUnchanged(DraftProvider $provider, ContentDraft $draft, int $userId): void
    {
        $row = $provider->row($draft->key) ?? [];
        if ($this->deleteDraft($provider, $row, $draft)) {
            if ($draft->status === ContentDraft::STATUS_PENDING) {
                $this->recordStep($provider, $row, $draft, ContentWorkflow::ACTION_DRAFT_WITHDRAWN, 'withdrawn', $userId);
            }
            $this->emit('cms_content_draft_deleted', $draft->key, ['reason' => 'unchanged', 'user_id' => $userId, 'version' => $draft->version]);
        }
    }

    // ── Bausteine ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Provider und Zeile samt Recht zum Bearbeiten.
     *
     * @return array{provider: DraftProvider, row: array<string, mixed>}|array{success: false, code: string, error: string}
     */
    private function context(DraftKey $key, int $userId, ?\Closure $can): array
    {
        $provider = $this->available() ? $this->providerFor($key) : null;
        if ($provider === null) {
            return $this->failure(self::CODE_UNAVAILABLE, 'unavailable');
        }
        $row = $provider->row($key);
        $editable = $row !== null && $provider->canEdit($row, $userId, $can);
        // Mit Bereichsregeln antworten fehlende Inhalte und solche außerhalb des Bereichs gleich (4.6.1).
        if (!$editable && FieldGuard::outOfReach($userId, $key->type, $key->id)) {
            return ['code' => self::CODE_UNAVAILABLE] + FieldGuard::unreachable();
        }
        if ($row === null) {
            $content = $key->locale !== '' ? new DraftKey($key->type, $key->id) : null;

            return $this->failure(self::CODE_UNAVAILABLE, match (true) {
                $content === null => 'content_missing',
                TranslationEditorService::getInstance()->entity($key->type, $key->id) !== null => 'translation_missing',
                $this->providerFor($content)?->row($content) !== null => 'in_trash',
                default => 'content_missing',
            });
        }

        return $editable ? ['provider' => $provider, 'row' => $row] : $this->failure(self::CODE_FORBIDDEN, 'forbidden');
    }

    /**
     * @param \Closure(DraftProvider, array<string, mixed>, ?ContentDraft): array<string, mixed> $work
     * @param bool $unreadable auch mit einer Fassung aufrufen, die sich nicht lesen lässt
     * @return array<string, mixed>
     */
    private function locked(DraftKey $key, int $userId, ?\Closure $can, \Closure $work, bool $unreadable = false): array
    {
        return ContentLock::run($key->lockKey(), function () use ($key, $userId, $can, $work, $unreadable): array {
            if (isset($this->finishing[(string) $key])) {
                return $this->failure(self::CODE_CHANGED, 'busy');
            }
            try {
                $context = $this->context($key, $userId, $can);
                if (isset($context['error'])) {
                    return $context;
                }
                $draft = $this->loadActive($context['provider'], $key);

                return $draft === null || $draft->readable || $unreadable
                    ? $work($context['provider'], $context['row'], $draft)
                    : $this->failure(self::CODE_INVALID, 'unreadable');
            } catch (\Throwable $e) {
                return $this->writeFailure($e, $key);
            }
        });
    }

    /** Fassung mit Ortszeiten und allen Feldern; was es beim Speichern noch nicht gab, kommt aus dem veröffentlichten Stand. */
    private function load(DraftProvider $provider, DraftKey $key): ?ContentDraft
    {
        $draft = $this->repository()->find($key);

        return $draft !== null ? $this->complete($provider, $draft) : null;
    }

    private function complete(DraftProvider $provider, ContentDraft $draft): ContentDraft
    {
        if (!$draft->readable) {
            return $draft;
        }
        $key = $draft->key;
        $names = array_merge(...array_values($provider->fields()));
        $base = DraftFields::unpack($provider->dates(), $draft->base);
        $fields = DraftFields::unpack($provider->dates(), $draft->fields);
        if (array_diff($names, array_keys($base), array_keys($fields)) !== [] || array_diff($names, array_keys($fields)) !== []) {
            $published = $provider->currentFields($key) ?? [];
            $base = DraftFields::pick($names, $base, $published);
            $fields = DraftFields::pick($names, $fields, $base);
        }
        $fields = array_intersect_key($fields, array_flip($names));

        return $draft->withContent($fields, array_intersect_key($base, array_flip($names)), DraftFields::version($provider, $key, $fields));
    }

    /**
     * Änderungen an der veröffentlichten Fassung seit dem Ausgangsstand übernehmen.
     *
     * @param array<string, mixed> $published
     * @return array{fields: array<string, mixed>, base: array<string, mixed>, conflicts: list<string>} `base` bleibt für offene Widersprüche der alte
     */
    private function rebase(DraftProvider $provider, ContentDraft $draft, array $published): array
    {
        $units = DraftFields::units($provider);
        [$fields, $ancestor] = $provider->carryOver($draft->fields, $draft->base, $published);
        $merged = DraftFields::merge($provider, $units, $ancestor, $fields, $published);
        $base = $published;
        foreach ($merged['conflicts'] as $name) {
            $base = array_replace($base, DraftFields::pick($units[$name]['fields'], $ancestor, []));
        }

        return $merged + ['base' => $base];
    }

    /**
     * Eingaben je Gruppe mit dem Stand zusammenführen, von dem sie ausgehen. Ist er nicht mehr bekannt, gilt jeder Unterschied als Widerspruch.
     *
     * @param array<string, array{group: string, fields: list<string>}> $units
     * @param array<string, mixed> $input
     * @param array<string, mixed> $current
     * @param array<int, array<string, mixed>> $ancestors weitere Stände, von denen die Eingaben ausgehen können
     * @param array<string, mixed> $published
     * @return array{fields: array<string, mixed>, conflicts: list<string>}
     */
    private function mergeInput(DraftProvider $provider, DraftKey $key, array $units, array $input, string $knownVersion, array $current, array $ancestors, array $published): array
    {
        $fields = $current;
        $conflicts = [];
        $known = explode('.', $knownVersion);
        foreach (array_keys($provider->fields()) as $index => $group) {
            $groupUnits = array_filter($units, static fn (array $unit): bool => $unit['group'] === $group);
            $ancestor = $knownVersion === '' ? $published : null;
            foreach ($knownVersion === '' ? [] : [$current, ...$ancestors] as $candidate) {
                if (($known[$index] ?? '') === explode('.', DraftFields::version($provider, $key, $candidate))[$index]) {
                    $ancestor = $candidate;
                    break;
                }
            }
            if ($ancestor === null) {
                foreach ($groupUnits as $name => $unit) {
                    if (!DraftFields::same($provider, $unit['fields'], DraftFields::pick($unit['fields'], $input, $current), $current)) {
                        $conflicts[] = $name;
                    }
                }
                continue;
            }
            $merged = DraftFields::merge($provider, $groupUnits, $ancestor, $fields, $input);
            $fields = $merged['fields'];
            array_push($conflicts, ...$merged['conflicts']);
        }

        return ['fields' => $fields, 'conflicts' => $conflicts];
    }

    /**
     * Unveränderte Einheiten behalten ihren bisherigen Wert samt Zeitstempel und Kennungen des Editors.
     *
     * @param array<string, mixed> $fields geprüfte Werte
     * @param array<string, mixed> $before
     * @param array<string, mixed> $input Werte vor der Prüfung
     * @return array<string, mixed>
     */
    private function keepUnchanged(DraftProvider $provider, array $fields, array $before, array $input): array
    {
        foreach (DraftFields::units($provider) as $unit) {
            if (DraftFields::same($provider, $unit['fields'], $input, $before) || DraftFields::same($provider, $unit['fields'], $fields, $before)) {
                $fields = array_replace($fields, array_intersect_key($before, array_flip($unit['fields'])));
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $published
     * @return array<string, array{group: string, fields: list<string>}>
     */
    private function changedUnits(DraftProvider $provider, array $fields, array $published): array
    {
        $changed = array_filter(DraftFields::units($provider), static fn (array $unit): bool => !DraftFields::same($provider, $unit['fields'], $fields, $published));

        return array_diff_key($changed, array_flip($provider->accompanying())) !== [] ? $changed : [];
    }

    /**
     * Ist das die Version, die der Aufrufer gesehen hat? Auch die nach dem stillen Abgleich gilt, `compare()` zeigt sie.
     *
     * @param array<string, mixed> $merged
     */
    private function isKnown(DraftProvider $provider, string $version, ContentDraft $draft, array $merged): bool
    {
        return $version !== '' && ($version === $draft->version || $version === DraftFields::version($provider, $draft->key, $merged));
    }

    /**
     * Fassung anlegen, ändern oder entfernen, je nachdem, was sie vom veröffentlichten Stand unterscheidet.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $base
     * @param list<string> $conflicts
     * @param array<string, mixed> $published
     * @param array<string, mixed> $rebased Fassung nach dem stillen Abgleich, vor den Eingaben
     * @return array<string, mixed>
     */
    private function store(DraftProvider $provider, DraftKey $key, ?ContentDraft $draft, array $fields, array $base, array $conflicts, array $published, int $userId, bool $autosave, array $rebased): array
    {
        $version = DraftFields::version($provider, $key, $fields);
        if ($this->changedUnits($provider, $fields, $published) === []) {
            if ($draft !== null) {
                $this->removeUnchanged($provider, $draft, $userId);
            }

            return ['success' => true, 'code' => self::CODE_UNCHANGED, 'message' => self::text('unchanged'), 'draft' => null, 'version' => $version, 'created' => false, 'conflicts' => []];
        }

        $sameFields = $draft !== null && $version === $draft->version;
        $changes = [];
        if ($draft === null || !$sameFields || $draft->storedVersion !== $draft->version) {
            $changes = ['title' => $this->title($fields), 'fields_json' => $this->encode($provider, $fields), 'version' => $version];
        }
        if ($draft === null || !DraftFields::same($provider, array_keys($base), $base, $draft->base)) {
            $changes += ['base_json' => $this->encode($provider, $base), 'base_version' => DraftFields::version($provider, $key, $base)];
        }
        // Ohne eigene Änderung bleiben Datum und Bearbeiter: Wer nur den Editor offen hat, war nicht beteiligt, auch wenn beim Speichern
        // Änderungen an der veröffentlichten Fassung dazukommen. Sonst dürfte die prüfende Person danach nicht mehr freigeben.
        if ($draft !== null && $version !== DraftFields::version($provider, $key, $rebased)) {
            $changes += ['source' => ChangeSource::current(), 'editors' => $userId > 0 ? [...$draft->editors, $userId] : $draft->editors, 'updated_by' => $userId, 'touch' => true];
        }
        if (isset($changes['fields_json']) || isset($changes['base_json'])) {
            if (!$this->repository()->fits($changes['fields_json'] ?? $this->encode($provider, $fields), $changes['base_json'] ?? $this->encode($provider, $base))) {
                return $this->failure(self::CODE_TOO_LARGE, 'too_large') + ['draft' => $draft];
            }
        }
        if ($draft === null) {
            $this->repository()->insert($key, $changes['title'], $changes['fields_json'], $changes['base_json'], $changes['base_version'], $version, ChangeSource::current(), $userId);
        } elseif ($changes !== [] && !$this->repository()->update($draft, $changes)) {
            return $this->failure(self::CODE_CHANGED, 'changed') + ['draft' => $draft];
        }

        if (!$sameFields) {
            if (!$autosave) {
                $this->audit('content.draft_saved', 'Arbeitsfassung gespeichert', $key, $userId);
            }
            $this->emit('cms_content_draft_saved', $key, ['created' => $draft === null, 'autosave' => $autosave, 'user_id' => $userId, 'version' => $version, 'source' => ChangeSource::current()]);
        }

        return ['success' => true, 'message' => self::text($conflicts === [] ? 'saved' : 'saved_with_conflicts', self::unitLabels($conflicts, $key->type)), 'draft' => $this->load($provider, $key),
            'version' => $version, 'created' => $draft === null, 'conflicts' => $conflicts];
    }

    /** @param array<string, mixed> $fields */
    private function title(array $fields): string
    {
        $title = trim((string) ($fields['title'] ?? ''));

        return mb_substr($title !== '' ? $title : trim((string) ($fields[DraftFields::english('title')] ?? '')), 0, 255);
    }

    /** @param array<string, mixed> $fields */
    private function encode(DraftProvider $provider, array $fields): string
    {
        return ContentDraftRepository::encode(DraftFields::pack($provider->dates(), $fields));
    }

    private function repository(): ContentDraftRepository
    {
        return $this->repository ??= new ContentDraftRepository($this->db, $this->maxPacket);
    }

    /**
     * Wer sieht die gespeicherte Fassung? `public`, `scheduled` (erst zum Termin), `private` oder `none` (nicht mehr veröffentlicht)
     *
     * @internal
     * @param array<string, mixed> $row bei einer Sprachfassung mit `audience`: Sie erscheint nur zusammen mit dem Inhalt selbst
     */
    public static function audience(array $row): string
    {
        if (isset($row['audience'])) {
            return (string) $row['audience'];
        }
        $status = (string) ($row['status'] ?? '');
        if ($status !== ContentStatus::PUBLISHED) {
            return ContentStatus::isPublishing($status) ? 'private' : 'none';
        }
        $publishedAt = strtotime((string) ($row['published_at'] ?? ''));

        return $publishedAt !== false && $publishedAt > time() ? 'scheduled' : 'public';
    }

    // ── Meldungen, Protokoll, Hooks ─────────────────────────────────────────────────────────────────────────────

    /** Text aus der Sprachdatei, Bereich `content_drafts`. @internal */
    public static function text(string $name, string|int ...$args): string
    {
        $text = (string) __('content_drafts.' . $name);

        return $args === [] || !str_contains($text, '%') ? $text : vsprintf($text, $args);
    }

    /** Bezeichnung einer Einheit; Felder eines Plugins ohne Eintrag in der Sprachdatei zeigen ihren Namen. */
    public static function unitLabel(string $unit, string $type = ''): string
    {
        // Die Bereiche der Wissensdatenbank heißen in ihren Sprachfassungen `section_…`, meinen aber dieselben Spalten.
        $name = str_starts_with($unit, TranslationDraftProvider::SECTION) ? substr($unit, strlen(TranslationDraftProvider::SECTION)) : $unit;
        foreach ([$type . '.' . $name, $name] as $entry) {
            $key = 'content_drafts.field.' . $entry;
            $label = (string) __($key);
            if ($label !== $key) {
                return $label;
            }
        }

        return $unit;
    }

    /** @param list<string> $units */
    public static function unitLabels(array $units, string $type = ''): string
    {
        return implode(', ', array_map(static fn (string $unit): string => self::unitLabel($unit, $type), $units));
    }

    /** @return array{success: false, code: string, error: string} */
    private function failure(string $code, string $text, string|int ...$args): array
    {
        return ['success' => false, 'code' => $code, 'error' => self::text($text, ...$args)];
    }

    /** @return array{success: false, code: string, error: string} */
    private function writeFailure(\Throwable $e, DraftKey $key): array
    {
        $this->log('Arbeitsfassung konnte nicht verarbeitet werden.', $key, $e);

        return $this->failure(self::CODE_FAILED, 'failed');
    }

    private function log(string $message, DraftKey $key, ?\Throwable $e = null): void
    {
        Logger::instance()->withChannel('content.drafts')->warning($message, ['draft' => (string) $key] + ($e !== null ? ['exception' => $e->getMessage()] : []));
    }

    private function workflow(string $workflowType, DraftKey $key, string $action, int $userId): void
    {
        if ($workflowType !== '') {
            ContentWorkflow::instance()->recordDraftEvent($workflowType, $key->id, $action, $userId, '', $key->locale);
        }
    }

    private function audit(string $action, string $description, DraftKey $key, int $userId): void
    {
        AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, $action, $description . ': ' . $key, $key->type, $key->id, ['locale' => $key->locale, 'user_id' => $userId, 'source' => ChangeSource::current()]);
    }

    /** @param array<string, mixed> $info Angaben ohne Inhalte */
    private function emit(string $hook, DraftKey $key, array $info): void
    {
        Hooks::doActionIsolated($hook, fn (\Throwable $e) => $this->log('Folgeaktion der Arbeitsfassung fehlgeschlagen (' . $hook . ').', $key, $e), $key->type, $key->id, $key->locale, $info);
    }
}
