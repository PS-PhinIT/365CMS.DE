<?php
/**
 * Durchläufe der mehrstufigen Freigabe (4.5.1).
 *
 * Übernimmt von ContentWorkflow und ContentDraftService, sobald für einen Typ Stufen eingerichtet sind ({@see ApprovalStages}). Ohne Stufen
 * tut kein Aufruf etwas, auch keine Abfrage.
 *
 * Regeln:
 * - Je Inhalt und Sprachfassung gibt es höchstens einen offenen Durchlauf (`open_key`). Er behält die Stufen, mit denen er begonnen hat.
 * - Nicht entscheiden dürfen Autor (bei der Einreichung und heute), einreichende Person und alle Bearbeiter dieses Stands. Jede andere
 *   Person gibt je Durchlauf höchstens einmal frei, auch ein Admin, der zu jeder Stufe gehört.
 * - Maßgeblich ist allein der Vergleich des geprüften Stands mit dem heutigen ({@see ApprovalFingerprint}), unter der Speichersperre. Welcher
 *   Weg den Inhalt geändert hat, spielt deshalb keine Rolle: Die Freigabe beginnt wieder bei Stufe 1.
 * - Die letzte Freigabe veröffentlicht. Gehört der Inhalt zu einem offenen Release-Paket, wird er nur freigegeben.
 * - Ansehen schreibt nichts. Fehlt der Durchlauf oder passt sein Stand nicht mehr, zeigt `state()` Stufe 1; die nächste Entscheidung legt
 *   ihn an.
 *
 * Status eines Durchlaufs: `pending`, `approved` (alle Stufen frei, noch nicht veröffentlicht), dann `published`, `returned`, `withdrawn`
 * oder `superseded` (Inhalt geändert, Stufen abgeschaltet).
 *
 * @package CMSv2\Core\Services\Content\Approval
 */

declare(strict_types=1);

namespace CMS\Services\Content\Approval;

use CMS\AuditLogger;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\CollaborationData;
use CMS\Services\Content\ContentLock;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraft;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Drafts\DraftProvider;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class ApprovalRunService
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const PUBLISHED = 'published';
    public const RETURNED = 'returned';
    public const WITHDRAWN = 'withdrawn';
    public const SUPERSEDED = 'superseded';

    public const DECISION_APPROVED = 'approved';
    public const DECISION_RETURNED = 'returned';
    public const DECISION_EMERGENCY = 'emergency';

    public const CAPABILITY_EMERGENCY = 'content.approve_emergency';
    public const REASON_MIN = 10;
    /** So viele Inhalte bekommen beim Einschalten sofort einen Durchlauf, den Rest holt der Cron in gleich großen Blöcken nach. */
    public const BLOCK = 200;

    public const CODE_CHANGED = 'approval_changed';
    public const CODE_FORBIDDEN = 'approval_forbidden';
    public const CODE_STATE = 'approval_state';
    public const CODE_BLOCKED = 'approval_blocked';

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly string $runs;
    private readonly string $approvals;
    /** @var array<string, true> Inhalte, deren freigegebener Stand gerade geschrieben wird */
    private array $publishing = [];

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::instance();
        $this->runs = $this->db->getPrefix() . 'content_approval_runs';
        $this->approvals = $this->db->getPrefix() . 'content_approvals';
    }

    /** Fehlt noch das Datenbank-Update, gibt es keine Stufen. */
    public static function available(): bool
    {
        $db = Database::instance();

        return $db->tableExists($db->getPrefix() . 'content_approval_runs') && $db->tableExists($db->getPrefix() . 'content_approval_stages');
    }

    // ── Gegenstand ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Was von diesem Inhalt zu prüfen wäre, frisch gelesen; null ohne Inhalt oder ohne Freigabe für den Typ.
     *
     * @param string $locale leer für Deutsch, Englisch und gemeinsame Angaben, sonst eine Sprache aus `content_translations`
     */
    public function subject(string $type, int $id, string $locale = ''): ?ApprovalSubject
    {
        if ($id <= 0 || !ContentWorkflow::isSupportedType($type)) {
            return null;
        }
        $drafts = ContentDraftService::getInstance();
        $key = new DraftKey(ContentWorkflow::draftEntity($type), $id, $locale);
        $provider = $drafts->available() ? $drafts->providerFor($key) : null;
        $row = $provider?->row($key);
        if ($provider === null || $row === null || $provider->workflowType($row) !== $type) {
            return null;
        }
        $live = $provider->supports($key, $row);
        $content = !$live && $locale === '' ? $this->contentSubject($provider, $key, $type, $row) : null;
        if ($content?->waiting) {
            return $content;
        }
        $draft = $drafts->find($key, $provider);
        $draft = $draft !== null && $draft->readable && !$draft->isFinished() ? $draft : null;
        // Ist der Inhalt inzwischen abgelaufen, bleibt eine eingereichte Arbeitsfassung in der Prüfung und lässt sich zurückgeben.
        if ($draft !== null && ($live || $draft->status === ContentDraft::STATUS_PENDING)) {
            return $this->draftSubject($provider, $row, $draft);
        }

        return $live ? null : $content ?? $this->translationSubject($provider, $key, $type, $row);
    }

    /** @param array<string, mixed> $row */
    public function draftSubject(DraftProvider $provider, array $row, ContentDraft $draft): ApprovalSubject
    {
        $key = $draft->key;

        return new ApprovalSubject(
            ApprovalSubject::DRAFT,
            $provider->workflowType($row),
            $key,
            ApprovalFingerprint::of($provider, $key, ContentDraftService::getInstance()->mergedFields($key, $provider, $draft)),
            $draft->status === ContentDraft::STATUS_PENDING,
            (string) ($row['entity']['title'] ?? $row['title'] ?? ''),
            (int) ($row['author_id'] ?? $row['entity']['author_id'] ?? 0),
            $draft->submittedBy,
            $draft->submittedAt,
            self::ids([$draft->createdBy, ...$draft->editors]),
            $provider->editUrl($key),
            scope: RuleFlags::hasAreaRules() ? ContentDraftService::getInstance()->reviewScope($provider, $row, $draft) : null
        );
    }

    /** @param array<string, mixed> $row */
    private function contentSubject(DraftProvider $provider, DraftKey $key, string $type, array $row): ApprovalSubject
    {
        $submission = ContentWorkflow::instance()->submission($type, $key->id);
        $publishAt = (string) ($row['published_at'] ?? '');

        return new ApprovalSubject(
            ApprovalSubject::CONTENT,
            $type,
            $key,
            ApprovalFingerprint::of($provider, $key, (array) $provider->currentFields($key), $publishAt),
            ($row['status'] ?? '') === ContentStatus::PENDING,
            (string) ($row['title'] ?? ''),
            (int) ($row['author_id'] ?? 0),
            $submission['user_id'],
            $submission['created_at'],
            $this->editors($type, $key->id, ''),
            ContentWorkflow::editUrl($type, $key->id),
            $publishAt,
            RuleFlags::hasAreaRules() ? ReviewScope::content(ContentDraftService::subject($key, $row)) : null
        );
    }

    /**
     * Unveröffentlichte Sprachfassung. Sie kennt keinen Status „Zur Prüfung“: Eingereicht ist sie, solange ihr Durchlauf offen ist.
     *
     * @param array<string, mixed> $row
     */
    private function translationSubject(DraftProvider $provider, DraftKey $key, string $type, array $row): ApprovalSubject
    {
        $open = $this->open($type, $key->id, $key->locale);

        return new ApprovalSubject(
            ApprovalSubject::TRANSLATION,
            $type,
            $key,
            ApprovalFingerprint::of($provider, $key, (array) $provider->currentFields($key)),
            $open !== null,
            (string) ($row['entity']['title'] ?? ''),
            (int) ($row['entity']['author_id'] ?? 0),
            $open['submitted_by'] ?? 0,
            $open['submitted_at'] ?? '',
            self::ids([(int) ($row['updated_by'] ?? 0), ...$this->editors($type, $key->id, $key->locale)]),
            $provider->editUrl($key),
            scope: RuleFlags::hasAreaRules() ? ReviewScope::content(ContentDraftService::subject($key, $row), $key->locale) : null
        );
    }

    /**
     * Wer den Inhalt seit der letzten Veröffentlichung gespeichert hat, aus `draft_edited` im Verlauf.
     *
     * @return list<int>
     */
    private function editors(string $type, int $id, string $locale): array
    {
        $events = $this->db->getPrefix() . 'content_workflow_events';
        $last = (int) $this->db->get_var(
            "SELECT MAX(id) FROM {$events} WHERE content_type = ? AND content_id = ? AND locale = ? AND action = ?",
            [$type, $id, $locale, ContentWorkflow::ACTION_APPROVED]
        );

        return self::ids($this->db->get_col(
            "SELECT DISTINCT user_id FROM {$events} WHERE content_type = ? AND content_id = ? AND locale = ? AND action = ? AND id > {$last}",
            [$type, $id, $locale, ContentWorkflow::ACTION_EDITED]
        ));
    }

    // ── Durchlauf lesen ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Offener Durchlauf, wie er gespeichert ist.
     *
     * @return array{id: int, type: string, content_id: int, locale: string, version: string, stages: list<array{position: int, name: string, roles: list<string>, min_approvals: int}>, editors: list<int>, position: int, stage_since: string, status: string, author_id: int, submitted_by: int, submitted_at: string}|null
     */
    public function open(string $type, int $id, string $locale = ''): ?array
    {
        $row = $this->db->get_row("SELECT * FROM {$this->runs} WHERE open_key = ?", [CollaborationData::openKey($type, $id, $locale)]);

        return $row !== null ? self::run($row) : null;
    }

    /** @internal @return array<string, mixed> */
    public static function run(object $row): array
    {
        $stages = [];
        foreach ((array) json_decode((string) $row->stages_json, true) as $stage) {
            if (is_array($stage)) {
                $stages[] = ApprovalStages::stage(count($stages) + 1, (string) ($stage['name'] ?? ''), (array) ($stage['roles'] ?? []), (int) ($stage['min_approvals'] ?? 1));
            }
        }

        return [
            'id' => (int) $row->id,
            'type' => (string) $row->content_type,
            'content_id' => (int) $row->content_id,
            'locale' => (string) $row->locale,
            'version' => (string) $row->version,
            'stages' => $stages !== [] ? $stages : [ApprovalStages::stage(1, ApprovalStages::text('stage_default'), [ApprovalStages::ROLE_ADMIN], 1)],
            'editors' => self::ids((array) json_decode((string) $row->editors_json, true)),
            'position' => (int) $row->current_position,
            'stage_since' => (string) $row->stage_since,
            'status' => (string) $row->status,
            'author_id' => (int) $row->author_id,
            'submitted_by' => (int) $row->submitted_by,
            'submitted_at' => (string) $row->submitted_at,
        ];
    }

    /**
     * Durchlauf, der für den heutigen Stand gilt. Fehlt er oder gehört er zu einem anderen Stand, einer mit `id` 0 bei Stufe 1.
     *
     * @return array<string, mixed> wie `open()`
     */
    public function effective(ApprovalSubject $subject): array
    {
        $run = $this->open($subject->type, $subject->key->id, $subject->key->locale);

        return $run !== null && $run['version'] === $subject->version ? $run : [
            'id' => 0,
            'type' => $subject->type,
            'content_id' => $subject->key->id,
            'locale' => $subject->key->locale,
            'version' => $subject->version,
            'stages' => ApprovalStages::of($subject->type),
            'editors' => self::ids([...$subject->editors, ...($run['editors'] ?? [])]),
            'position' => 1,
            'stage_since' => $subject->submittedAt,
            'status' => self::PENDING,
            'author_id' => $run['author_id'] ?? $subject->authorId,
            'submitted_by' => $subject->submittedBy ?: ($run['submitted_by'] ?? 0),
            'submitted_at' => $subject->submittedAt,
        ];
    }

    /**
     * Freigaben je Durchlauf.
     *
     * @param list<int> $runIds
     * @return array<int, list<array{position: int, user_id: int, name: string, created_at: string, decision: string}>>
     */
    public function decisions(array $runIds): array
    {
        $runIds = self::ids($runIds);
        if ($runIds === []) {
            return [];
        }
        $found = [];
        foreach ($this->db->get_results(
            "SELECT a.run_id, a.position, a.user_id, a.decision, a.created_at, COALESCE(NULLIF(u.display_name, ''), u.username, '') AS user_name
             FROM {$this->approvals} a LEFT JOIN {$this->db->getPrefix()}users u ON u.id = a.user_id
             WHERE a.run_id IN (" . implode(',', $runIds) . ') ORDER BY a.id'
        ) ?: [] as $row) {
            $found[(int) $row->run_id][] = ['position' => (int) $row->position, 'user_id' => (int) $row->user_id, 'name' => (string) $row->user_name, 'created_at' => (string) $row->created_at, 'decision' => (string) $row->decision];
        }

        return $found;
    }

    /** Stand, den eine Freigabe prüft. Der Editor nennt ihn beim Entscheiden wieder; leer, wenn nichts auf eine Prüfung wartet. */
    public function version(string $type, int $id, string $locale = ''): string
    {
        $subject = ApprovalStages::isActive($type) ? $this->subject($type, $id, $locale) : null;

        return $subject?->waiting ? $subject->version : '';
    }

    /**
     * Fortschritt und Möglichkeiten eines Kontos, für die Ansicht. null, solange der Typ keine Stufen hat oder nichts wartet.
     *
     * @return array{version: string, position: int, approved: bool, release: array{id: int, title: string}|null, stages: list<array{position: int, name: string, min_approvals: int, state: string, approvals: list<array{name: string, created_at: string}>}>, can_approve: bool, can_return: bool, can_emergency: bool, can_publish: bool, can_withdraw: bool, last: bool, refusal: string, stuck: bool, submitted_by: int, submitted_at: string}|null
     */
    public function state(string $type, int $id, int $userId, string $locale = '', ?ApprovalSubject $subject = null): ?array
    {
        $subject ??= ApprovalStages::isActive($type) ? $this->subject($type, $id, $locale) : null;
        if ($subject === null || !$subject->waiting || !ApprovalStages::isActive($type)) {
            return null;
        }
        $run = $this->effective($subject);
        $given = array_values(array_filter($this->decisions([$run['id']])[$run['id']] ?? [], static fn (array $entry): bool => $entry['decision'] === self::DECISION_APPROVED));
        $approved = $run['status'] === self::APPROVED;
        $role = $this->role($userId);
        $refusal = $this->refusal($run, $subject, $userId, $role, $given);
        $last = $run['position'] >= count($run['stages']);
        $missing = $run['stages'][$run['position'] - 1]['min_approvals'] - count(array_filter($given, static fn (array $entry): bool => $entry['position'] === $run['position']));
        $release = $this->release($type, $id, $locale);
        $stages = [];
        foreach ($run['stages'] as $stage) {
            $stages[] = [
                'state' => $approved || $stage['position'] < $run['position'] ? 'done' : ($stage['position'] === $run['position'] ? 'current' : 'open'),
                'approvals' => array_values(array_map(
                    static fn (array $entry): array => ['name' => $entry['name'], 'created_at' => $entry['created_at']],
                    array_filter($given, static fn (array $entry): bool => $entry['position'] === $stage['position'])
                )),
            ] + array_diff_key($stage, ['roles' => 1]);
        }

        return [
            'version' => $subject->version,
            'position' => $run['position'],
            'approved' => $approved,
            'release' => $release,
            'stages' => $stages,
            'can_approve' => !$approved && $refusal === null,
            'can_return' => $this->returnRefusal($run, $subject, $userId, $role) === null,
            'can_emergency' => !$approved && $this->mayEmergency($role),
            'can_publish' => $approved && $release === null && $refusal === null,
            'can_withdraw' => in_array($userId, $this->involved($run, $subject), true),
            // Veröffentlicht diese Freigabe, sofern der Inhalt in keinem Paket steckt?
            'last' => $last && $missing <= 1,
            'refusal' => !$approved && $refusal !== null ? self::text($refusal) : '',
            'stuck' => !$approved && count($this->deciderIds($run, $subject, $given)) < $missing,
            'submitted_by' => $run['submitted_by'],
            'submitted_at' => $run['submitted_at'],
        ];
    }

    // ── Wer entscheiden darf ────────────────────────────────────────────────────────────────────────────────────

    /**
     * Alle, die an diesem Stand beteiligt waren. Keiner von ihnen gibt ihn frei.
     *
     * @param array<string, mixed> $run
     * @return list<int>
     */
    public function involved(array $run, ApprovalSubject $subject): array
    {
        return self::ids([$run['author_id'], $subject->authorId, $run['submitted_by'], $subject->submittedBy, ...$run['editors'], ...$subject->editors]);
    }

    /** Rolle eines aktiven Kontos, frisch gelesen: Eine entzogene Rolle gilt sofort, auch in einer laufenden Sitzung. */
    private function role(int $userId): string
    {
        return $userId > 0 ? (string) $this->db->get_var("SELECT role FROM {$this->db->getPrefix()}users WHERE id = ? AND status = 'active'", [$userId]) : '';
    }

    /**
     * Textname des Grunds, aus dem das Konto die laufende Stufe nicht freigeben darf; null, wenn es darf. Bei einem freigegebenen Durchlauf
     * gilt die letzte Stufe, für „Jetzt veröffentlichen“.
     *
     * @param array<string, mixed> $run
     * @param list<array{position: int, user_id: int, decision: string}> $given
     */
    private function refusal(array $run, ApprovalSubject $subject, int $userId, string $role, array $given): ?string
    {
        $stage = $run['stages'][min($run['position'], count($run['stages'])) - 1];

        return match (true) {
            in_array($userId, $this->involved($run, $subject), true) => 'refused_involved',
            !ApprovalStages::roleDecides($run['type'], $role, $stage['roles'], $stage['position'] === count($run['stages']), $run['locale'], null, $userId, $subject->scope) => 'refused_role',
            $run['status'] === self::PENDING && in_array($userId, array_column($given, 'user_id'), true) => 'refused_twice',
            default => null,
        };
    }

    /**
     * Zurückgeben darf, wer zu irgendeiner Stufe des Durchlaufs gehört und nicht beteiligt war, auch nach der eigenen Freigabe.
     *
     * @param array<string, mixed> $run
     */
    private function returnRefusal(array $run, ApprovalSubject $subject, int $userId, string $role): ?string
    {
        return match (true) {
            in_array($userId, $this->involved($run, $subject), true) => 'refused_involved',
            !ApprovalStages::roleDecides($run['type'], $role, array_merge(...array_column($run['stages'], 'roles')), false, $run['locale'], null, $userId, $subject->scope) => 'refused_role',
            default => null,
        };
    }

    private function mayEmergency(string $role): bool
    {
        return $role === ApprovalStages::ROLE_ADMIN && ApprovalStages::roleCan($role, self::CAPABILITY_EMERGENCY);
    }

    /**
     * Aktive Konten, die die laufende Stufe noch entscheiden können.
     *
     * @param array<string, mixed> $run
     * @param list<array{position: int, user_id: int, decision: string}> $given
     * @return list<int>
     */
    private function deciderIds(array $run, ApprovalSubject $subject, array $given): array
    {
        $ids = [];
        $roles = [];
        foreach ($this->db->get_results("SELECT id, role FROM {$this->db->getPrefix()}users WHERE status = 'active'") ?: [] as $user) {
            $role = (string) $user->role;
            $stage = $run['stages'][min($run['position'], count($run['stages'])) - 1];
            // Mit Bereichsregeln zählt auch das Konto: Eine Regel kann auf eigene Inhalte beschränken.
            $name = $subject->scope !== null && $role !== ApprovalStages::ROLE_ADMIN ? $role . ':' . $user->id : $role;
            $roles[$name] ??= ApprovalStages::roleDecides($run['type'], $role, $stage['roles'], $stage['position'] === count($run['stages']), $run['locale'], null, (int) $user->id, $subject->scope);
            if ($roles[$name]) {
                $ids[] = (int) $user->id;
            }
        }

        return array_values(array_diff($ids, $this->involved($run, $subject), array_column($given, 'user_id')));
    }

    /**
     * Konten, auf deren Entscheidung dieser Inhalt gerade wartet, für Mitteilungen; ohne ein solches Konto die Admins.
     *
     * @return list<int>
     */
    public function waitingFor(string $type, int $id, string $locale = '', ?ApprovalSubject $subject = null): array
    {
        $subject ??= $this->subject($type, $id, $locale);
        if ($subject === null) {
            return [];
        }
        $run = $this->effective($subject);

        return $this->deciderIds($run, $subject, $this->decisions([$run['id']])[$run['id']] ?? []) ?: $this->admins();
    }

    /** @return list<int> */
    private function admins(): array
    {
        return self::ids($this->db->get_col("SELECT id FROM {$this->db->getPrefix()}users WHERE status = 'active' AND role = 'admin'"));
    }

    // ── Beginn, Änderung, Ende ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Durchlauf für eine Einreichung beginnen. Ein offener zu demselben Stand läuft weiter.
     *
     * @return array<string, mixed>|null Durchlauf wie aus `open()`; null ohne Stufen
     */
    public function start(ApprovalSubject $subject, int $userId): ?array
    {
        if (!ApprovalStages::isActive($subject->type)) {
            return null;
        }
        $run = $this->open($subject->type, $subject->key->id, $subject->key->locale);
        if ($run !== null && $run['version'] === $subject->version) {
            return $run;
        }

        return $this->begin($subject, $run, $userId, $userId);
    }

    /**
     * Nach einer Änderung am Inhalt: Bearbeiter festhalten und die Freigabe bei Stufe 1 neu beginnen, wenn der geprüfte Stand nicht mehr
     * gilt. Hat noch niemand entschieden, zieht nur der Stand nach. Reicht der Inhalt gerade nicht ein, bleibt es beim Nachweis.
     *
     * @param int $userId 0 für Änderungen des CMS selbst
     */
    public function afterEdit(string $type, int $id, int $userId, string $locale = ''): void
    {
        if ($id <= 0 || !ApprovalStages::isActive($type) || isset($this->publishing[CollaborationData::openKey($type, $id, $locale)])) {
            return;
        }
        try {
            ContentLock::run((new DraftKey(ContentWorkflow::draftEntity($type), $id, $locale))->lockKey(), function () use ($type, $id, $userId, $locale): void {
                $subject = $this->subject($type, $id, $locale);
                // Arbeitsfassungen nennen ihre Bearbeiter selbst.
                if ($subject === null || $subject->kind === ApprovalSubject::DRAFT) {
                    return;
                }
                $run = $subject->waiting ? $this->open($type, $id, $locale) : null;
                // Speichern ohne Änderung macht niemanden zum Bearbeiter des eingereichten Stands.
                if ($run !== null && $run['version'] === $subject->version) {
                    return;
                }
                if ($userId > 0 && !in_array($userId, $this->editors($type, $id, $locale), true)) {
                    ContentWorkflow::instance()->recordDraftEvent($type, $id, ContentWorkflow::ACTION_EDITED, $userId, '', $locale);
                    $subject = $this->subject($type, $id, $locale) ?? $subject;
                }
                if ($run !== null) {
                    $this->begin($subject, $run, $userId);
                }
            }, static fn () => null);
        } catch (\Throwable $e) {
            // Gespeichert ist der Inhalt schon. Die nächste Entscheidung vergleicht den Stand ohnehin.
            $this->log('Änderung am eingereichten Inhalt konnte nicht festgehalten werden.', $type, $id, $e);
        }
    }

    /**
     * Nach einem Import, der am Editor vorbei schreibt: Das Konto zählt als Bearbeiter. Macht er aus etwas Eingereichtem wieder einen
     * Entwurf, endet der Durchlauf.
     */
    public function afterImport(string $type, int $id, int $userId, string $locale = ''): void
    {
        if (!ApprovalStages::isActive($type)) {
            return;
        }
        $this->afterEdit($type, $id, $userId, $locale);
        if ($this->open($type, $id, $locale) !== null && $this->subject($type, $id, $locale)?->waiting !== true) {
            $this->close($type, $id, $locale, self::WITHDRAWN, $userId);
        }
    }

    /**
     * Der Text einer Blockvorlage gehört zum geprüften Stand: Wer sie ändert oder löscht, hat alle Inhalte bearbeitet, in denen sie steht.
     * Für Inhalte, die schon öffentlich sind, lehnt ReusableBlockService die Änderung vorher ab.
     *
     * @param list<array{type: string, id: int}> $contents aus `ReusableBlockService::linkedContent()`
     */
    public static function templateChanged(array $contents, int $userId): void
    {
        if (ApprovalStages::types() === []) {
            return;
        }
        $runs = self::getInstance();
        foreach ($contents as ['type' => $entity, 'id' => $id]) {
            $type = TranslationEditorService::workflowType($entity, $id);
            if (!ApprovalStages::isActive($type)) {
                continue;
            }
            foreach (['', ...$runs->openLocales($type, $id)] as $locale) {
                $runs->afterEdit($type, $id, $userId, $locale);
            }
        }
    }

    /**
     * Schreibt unter der Sperre, unter der auch freigegeben wird: Sonst landete eine gleichzeitige Änderung ungeprüft im gerade
     * veröffentlichten Inhalt. $work prüft Status und Freigaberecht selbst, also mit dem Stand nach dem Warten. Ohne Stufen läuft $work direkt.
     *
     * @template T
     * @param list<array{type: string, id: int, locale?: string}> $contents Arten wie in `DraftKey`
     * @param \Closure(): T $work
     * @param (\Closure(): T)|null $busy Ergebnis, wenn die Sperre belegt bleibt, wie bei `ContentLock::run()`
     * @return T|array{success: false, error: string}
     */
    public static function exclusive(array $contents, \Closure $work, ?\Closure $busy = null): mixed
    {
        $contents = array_filter($contents, static fn (array $content): bool => $content['id'] > 0 && isset(TranslationRepository::TYPES[$content['type']]));
        if ($contents === [] || ApprovalStages::types() === []) {
            return $work();
        }

        return ContentLock::runMany(array_values(array_map(
            static fn (array $content): string => (new DraftKey($content['type'], $content['id'], $content['locale'] ?? ''))->lockKey(),
            $contents
        )), $work, $busy);
    }

    /**
     * `exclusive()` für eine Blockvorlage: alle Inhalte, in denen sie steht, samt eingereichten Sprachfassungen.
     *
     * @param \Closure(): list<array{type: string, id: int}> $contents erst mit eingerichteten Stufen gefragt
     * @param \Closure(): array<string, mixed> $work
     * @return array<string, mixed>
     */
    public static function exclusiveTemplate(\Closure $contents, \Closure $work): array
    {
        $all = [];
        foreach (ApprovalStages::types() !== [] ? $contents() : [] as $content) {
            $all[] = $content;
            foreach (self::getInstance()->openLocales(TranslationEditorService::workflowType($content['type'], $content['id']), $content['id']) as $locale) {
                $all[] = $content + ['locale' => $locale];
            }
        }

        return self::exclusive($all, $work);
    }

    /** @return list<string> eingereichte Sprachfassungen neben dem Inhalt selbst */
    private function openLocales(string $type, int $id): array
    {
        return array_map(strval(...), $this->db->get_col("SELECT locale FROM {$this->runs} WHERE content_type = ? AND content_id = ? AND locale <> '' AND open_key IS NOT NULL", [$type, $id]) ?: []);
    }

    /** Wie `afterEdit()` für die Arbeitsfassung eines veröffentlichten Inhalts, in der Sperre des Speicherns. */
    public function draftChanged(ApprovalSubject $subject, int $userId): void
    {
        $run = ApprovalStages::isActive($subject->type) ? $this->open($subject->type, $subject->key->id, $subject->key->locale) : null;
        if ($run !== null && $run['version'] !== $subject->version) {
            $this->begin($subject, $run, $userId);
        }
    }

    /**
     * Durchlauf für den heutigen Stand anlegen. Der offene endet, wenn darin schon jemand entschieden hat.
     *
     * @param array<string, mixed>|null $run offener Durchlauf
     * @return array<string, mixed>
     */
    private function begin(ApprovalSubject $subject, ?array $run, int $userId, int $submitter = 0): array
    {
        $decided = $run !== null ? array_filter($this->decisions([$run['id']])[$run['id']] ?? [], static fn (array $entry): bool => $entry['decision'] === self::DECISION_APPROVED) : [];
        // Der Durchlauf nennt danach den heutigen Autor; der bei der Einreichung bleibt beteiligt (S451-08).
        $formerAuthor = $run !== null && $run['author_id'] !== $subject->authorId ? [$run['author_id']] : [];
        $editors = self::ids([...$subject->editors, ...($run['editors'] ?? []), ...$formerAuthor]);
        $now = date('Y-m-d H:i:s');
        if ($run !== null && $decided === [] && $run['status'] === self::PENDING) {
            $this->db->execute("UPDATE {$this->runs} SET version = ?, editors_json = ?, author_id = ? WHERE id = ?", [$subject->version, json_encode($editors), $subject->authorId ?: null, $run['id']]);

            return ['version' => $subject->version, 'editors' => $editors, 'author_id' => $subject->authorId] + $run;
        }
        $submitter = $subject->submittedBy ?: ($run['submitted_by'] ?? 0) ?: $submitter;
        $open = CollaborationData::openKey($subject->type, $subject->key->id, $subject->key->locale);
        Transaction::run($this->db, function () use ($subject, $run, $editors, $now, $submitter, $open): void {
            if ($run !== null) {
                $this->finish($run['id'], self::SUPERSEDED);
            }
            $this->db->execute(
                "INSERT IGNORE INTO {$this->runs} (site_id, content_type, content_id, locale, version, stages_json, editors_json, current_position, stage_since, status, author_id, submitted_by, submitted_at, open_key)
                 VALUES (1, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?)",
                [
                    $subject->type, $subject->key->id, $subject->key->locale, $subject->version, json_encode(ApprovalStages::of($subject->type), JSON_UNESCAPED_UNICODE), json_encode($editors),
                    $now, self::PENDING, $subject->authorId ?: null, $submitter ?: null, $subject->submittedAt ?: ($run['submitted_at'] ?? $now), $open,
                ]
            );
        });
        ContentWorkflow::instance()->forgetPending();
        $new = $this->open($subject->type, $subject->key->id, $subject->key->locale) ?? throw new \RuntimeException('Der Durchlauf der Freigabe konnte nicht angelegt werden.');
        if ($run !== null) {
            $this->restarted($subject, $run, $new, $userId);
        }

        return $new;
    }

    /** @param array<string, mixed> $old @param array<string, mixed> $new */
    private function restarted(ApprovalSubject $subject, array $old, array $new, int $userId): void
    {
        $key = $subject->key;
        $workflow = ContentWorkflow::instance();
        $workflow->recordDraftEvent($subject->type, $key->id, ContentWorkflow::ACTION_RESTARTED, $userId, '', $key->locale);
        $this->audit('content.approval_restarted', 'Freigabe beginnt nach einer Änderung neu', $subject, $userId, ['run_id' => $new['id'], 'previous_run_id' => $old['id'], 'previous_position' => $old['position'], 'previous_version' => $old['version'], 'version' => $new['version']]);
        $this->emit('cms_content_approval_restarted', $subject, ['run_id' => $new['id'], 'previous_run_id' => $old['id'], 'user_id' => $userId]);
        $this->notice([$subject->authorId, $new['submitted_by'], ...$this->waitingFor($subject->type, $key->id, $key->locale, $subject)], $userId, $subject, 'notify_restarted');
    }

    /**
     * Offenen Durchlauf beenden: Der Inhalt ist veröffentlicht, zurückgegeben oder zurückgezogen.
     *
     * @param string $status PUBLISHED, RETURNED, WITHDRAWN oder SUPERSEDED
     */
    public function close(string $type, int $id, string $locale, string $status, int $userId = 0, string $comment = ''): void
    {
        if (!ApprovalStages::isActive($type)) {
            return;
        }
        $run = $this->open($type, $id, $locale);
        if ($run !== null && $this->finish($run['id'], $status) && $status === self::RETURNED) {
            $this->decide($run, $userId, self::DECISION_RETURNED, $comment);
        }
    }

    private function finish(int $runId, string $status): bool
    {
        return $this->db->execute("UPDATE {$this->runs} SET status = ?, finished_at = ?, open_key = NULL WHERE id = ? AND open_key IS NOT NULL", [$status, date('Y-m-d H:i:s'), $runId])->rowCount() > 0;
    }

    /** @param array<string, mixed> $run */
    private function decide(array $run, int $userId, string $decision, string $comment): void
    {
        $this->db->execute(
            "INSERT INTO {$this->approvals} (run_id, position, stage_name, user_id, approval_key, decision, comment, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $run['id'], $run['position'], $run['stages'][min($run['position'], count($run['stages'])) - 1]['name'], $userId > 0 ? $userId : null,
                $decision === self::DECISION_APPROVED ? $userId : null, $decision, ContentWorkflow::cleanComment($comment) ?: null, date('Y-m-d H:i:s'),
            ]
        );
    }

    // ── Entscheiden ─────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Laufende Stufe freigeben. Die letzte Freigabe veröffentlicht, außer der Inhalt steckt in einem offenen Paket.
     *
     * @param string $seen Stand, den die prüfende Person vor sich hatte, aus `state()`; ohne ihn gibt es keine Freigabe
     * @param (\Closure(string): bool)|null $can Rechte des handelnden Kontos; ohne Angabe die des angemeldeten
     * @return array{success: bool, message?: string, error?: string, code?: string, published?: bool, approved?: bool}
     */
    public function approve(string $type, int $id, int $userId, string $seen, string $comment = '', string $locale = '', ?\Closure $can = null): array
    {
        return $this->locked($type, $id, $locale, $userId, $seen, function (ApprovalSubject $subject, array $run) use ($userId, $comment, $can): array {
            $given = $this->decisions([$run['id']])[$run['id']] ?? [];
            $refusal = $run['status'] !== self::PENDING ? 'already_approved' : $this->refusal($run, $subject, $userId, $this->role($userId), $given);
            if ($refusal !== null) {
                return self::failure($refusal === 'already_approved' ? self::CODE_STATE : self::CODE_FORBIDDEN, $refusal);
            }
            // Fehlt etwas zum Veröffentlichen, soll das nicht erst nach der letzten Freigabe auffallen.
            $blocked = $this->blocked($subject, $userId);
            if ($blocked !== null) {
                return $blocked;
            }
            $stage = $run['stages'][$run['position'] - 1];
            try {
                $count = Transaction::run($this->db, function () use ($run, $userId, $comment, $stage): ?int {
                    $fresh = $this->db->get_row("SELECT current_position, status FROM {$this->runs} WHERE id = ? AND open_key IS NOT NULL FOR UPDATE", [$run['id']]);
                    if ($fresh === null || (string) $fresh->status !== self::PENDING || (int) $fresh->current_position !== $run['position']) {
                        return null;
                    }
                    $this->decide($run, $userId, self::DECISION_APPROVED, $comment);
                    $count = (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->approvals} WHERE run_id = ? AND position = ? AND decision = ?", [$run['id'], $run['position'], self::DECISION_APPROVED]);
                    if ($count >= $stage['min_approvals']) {
                        $last = $run['position'] >= count($run['stages']);
                        $this->db->execute(
                            "UPDATE {$this->runs} SET current_position = ?, status = ?, stage_since = ?, reminded_at = NULL WHERE id = ?",
                            [$last ? $run['position'] : $run['position'] + 1, $last ? self::APPROVED : self::PENDING, date('Y-m-d H:i:s'), $run['id']]
                        );
                    }

                    return $count;
                });
            } catch (\PDOException $e) {
                if ((string) $e->getCode() === '23000') {
                    return self::failure(self::CODE_FORBIDDEN, 'refused_twice');
                }
                throw $e;
            }
            if ($count === null) {
                return self::failure(self::CODE_STATE, 'changed');
            }
            $completed = $count >= $stage['min_approvals'];
            $done = $completed && $run['position'] >= count($run['stages']);
            $this->stageApproved($subject, $run, $stage, $count, $completed, $userId, $comment);
            if (!$done) {
                if ($completed) {
                    $this->notice($this->waitingFor($subject->type, $subject->key->id, $subject->key->locale, $subject), $userId, $subject, 'notify_stage');
                }

                return ['success' => true, 'published' => false, 'approved' => false, 'message' => $completed
                    ? self::text('stage_done', $stage['name'], $run['stages'][$run['position']]['name'])
                    : self::text('stage_counted', $stage['name'], $count, $stage['min_approvals'])];
            }

            return $this->complete($subject, $run, $userId, $comment, $can);
        });
    }

    /**
     * Mit Begründung an den Autor zurückgeben, auch wenn schon alle Stufen frei sind.
     *
     * @return array{success: bool, message?: string, error?: string, code?: string}
     */
    public function returnToAuthor(string $type, int $id, int $userId, string $comment, string $locale = ''): array
    {
        $comment = ContentWorkflow::cleanComment($comment);
        if ($comment === '') {
            return self::failure(self::CODE_BLOCKED, 'return_reason');
        }

        return $this->locked($type, $id, $locale, $userId, null, function (ApprovalSubject $subject, array $run) use ($userId, $comment): array {
            $refusal = $this->returnRefusal($run, $subject, $userId, $this->role($userId));
            if ($refusal !== null) {
                return self::failure(self::CODE_FORBIDDEN, $refusal);
            }
            $key = $subject->key;
            $result = match ($subject->kind) {
                ApprovalSubject::DRAFT => ContentDraftService::getInstance()->endReview($key, $userId, $comment),
                ApprovalSubject::CONTENT => ContentWorkflow::instance()->endReview($subject->type, $key->id, $userId, $comment),
                default => $this->endTranslation($subject, self::RETURNED, $userId, $comment),
            };
            if ($result['success']) {
                $this->audit('content.approval_returned', 'Zur Überarbeitung zurückgegeben', $subject, $userId, ['run_id' => $run['id'], 'position' => $run['position'], 'version' => $subject->version]);
            }

            return $result;
        });
    }

    /**
     * Notfallfreigabe: überspringt die offenen Stufen. Nur Admins mit eigenem Recht, mit Begründung; Autor, einreichende Person und alle
     * Admins erfahren davon.
     *
     * @return array{success: bool, message?: string, error?: string, code?: string, published?: bool}
     */
    public function emergency(string $type, int $id, int $userId, string $seen, string $reason, string $locale = '', ?\Closure $can = null): array
    {
        $reason = ContentWorkflow::cleanComment($reason);
        if (!$this->mayEmergency($this->role($userId)) || ($can !== null && !$can(self::CAPABILITY_EMERGENCY))) {
            return self::failure(self::CODE_FORBIDDEN, 'emergency_forbidden');
        }
        if (mb_strlen($reason) < self::REASON_MIN) {
            return self::failure(self::CODE_BLOCKED, 'emergency_reason', self::REASON_MIN);
        }

        return $this->locked($type, $id, $locale, $userId, $seen, function (ApprovalSubject $subject, array $run) use ($userId, $reason, $can): array {
            if ($run['status'] !== self::PENDING) {
                return self::failure(self::CODE_STATE, 'already_approved');
            }
            $blocked = $this->blocked($subject, $userId);
            if ($blocked !== null) {
                return $blocked;
            }
            Transaction::run($this->db, function () use ($run, $userId, $reason): void {
                $this->decide($run, $userId, self::DECISION_EMERGENCY, $reason);
                $this->db->execute("UPDATE {$this->runs} SET status = ?, is_emergency = 1, stage_since = ?, reminded_at = NULL WHERE id = ? AND open_key IS NOT NULL", [self::APPROVED, date('Y-m-d H:i:s'), $run['id']]);
            });
            $key = $subject->key;
            ContentWorkflow::instance()->recordDraftEvent($subject->type, $key->id, ContentWorkflow::ACTION_EMERGENCY, $userId, $reason, $key->locale);
            $skipped = array_column(array_slice($run['stages'], $run['position'] - 1), 'name');
            $this->audit('content.approval_emergency', 'Notfallfreigabe', $subject, $userId, ['run_id' => $run['id'], 'position' => $run['position'], 'skipped_stages' => $skipped, 'reason' => $reason, 'version' => $subject->version], 'warning');
            $this->notice([$subject->authorId, $run['submitted_by'], ...$this->admins()], $userId, $subject, 'notify_emergency');

            return $this->complete($subject, $run, $userId, $reason, $can);
        });
    }

    /**
     * „Jetzt veröffentlichen“: Alle Stufen sind frei, das Paket gibt es nicht mehr. Das darf, wer die letzte Stufe entscheiden dürfte.
     *
     * @return array{success: bool, message?: string, error?: string, code?: string, published?: bool}
     */
    public function publishApproved(string $type, int $id, int $userId, string $seen, string $locale = '', ?\Closure $can = null): array
    {
        return $this->locked($type, $id, $locale, $userId, $seen, function (ApprovalSubject $subject, array $run) use ($userId, $can): array {
            if ($run['status'] !== self::APPROVED) {
                return self::failure(self::CODE_STATE, 'not_approved');
            }
            $refusal = $this->refusal($run, $subject, $userId, $this->role($userId), []);
            if ($refusal !== null) {
                return self::failure(self::CODE_FORBIDDEN, $refusal);
            }
            $release = $this->release($subject->type, $subject->key->id, $subject->key->locale);

            return $release !== null
                ? self::failure(self::CODE_STATE, 'in_release', $release['title'])
                : $this->blocked($subject, $userId) ?? $this->complete($subject, $run, $userId, '', $can);
        });
    }

    /**
     * Unter der Speichersperre, mit dem heutigen Stand und einem Durchlauf, der dazu passt.
     *
     * @param string|null $seen Stand, den das Konto gesehen hat; null, wenn er keine Rolle spielt
     * @param \Closure(ApprovalSubject, array<string, mixed>): array<string, mixed> $work
     * @return array<string, mixed>
     */
    private function locked(string $type, int $id, string $locale, int $userId, ?string $seen, \Closure $work): array
    {
        // KI, API und Import entscheiden nie, auch nicht mit Rechten eines Admins.
        if (!PublishGate::instance()->sourceMayPublish()) {
            return self::failure(self::CODE_FORBIDDEN, 'source_forbidden');
        }
        if ($id <= 0 || !ApprovalStages::isActive($type)) {
            return self::failure(self::CODE_STATE, 'no_stages');
        }

        return ContentLock::run((new DraftKey(ContentWorkflow::draftEntity($type), $id, $locale))->lockKey(), function () use ($type, $id, $locale, $userId, $seen, $work): array {
            try {
                $subject = $this->subject($type, $id, $locale);
                if ($subject === null || !$subject->waiting) {
                    return self::failure(self::CODE_STATE, 'not_waiting');
                }
                $run = $this->open($type, $id, $locale);
                $valid = $run !== null && $run['version'] === $subject->version;
                if (!$valid) {
                    $run = $this->begin($subject, $run, $userId);
                }
                if ($seen !== null && ($seen === '' || $seen !== $subject->version)) {
                    return self::failure(self::CODE_CHANGED, $seen === '' ? 'unseen' : 'restarted');
                }

                return $work($subject, $run);
            } catch (\Throwable $e) {
                $this->log('Freigabe konnte nicht verarbeitet werden.', $type, $id, $e);

                return self::failure(self::CODE_BLOCKED, 'failed');
            }
        });
    }

    /** Grund, aus dem sich der Inhalt so nicht veröffentlichen ließe. @return array<string, mixed>|null */
    private function blocked(ApprovalSubject $subject, int $userId): ?array
    {
        $key = $subject->key;
        $error = match ($subject->kind) {
            ApprovalSubject::DRAFT => ContentDraftService::getInstance()->publishBlocked($key, $userId),
            ApprovalSubject::CONTENT => ContentWorkflow::instance()->publishBlocked($subject->type, $key->id, $subject->type === ContentWorkflow::TYPE_PAGE ? null : $subject->publishAt),
            default => TranslationEditorService::getInstance()->publishBlocked($key->type, $key->id, $key->locale, $userId),
        };

        return $error !== null ? ['success' => false] + $error + ['code' => self::CODE_BLOCKED] : null;
    }

    /**
     * Alle Stufen sind frei: veröffentlichen oder auf das Paket warten.
     *
     * @param array<string, mixed> $run
     * @return array<string, mixed>
     */
    private function complete(ApprovalSubject $subject, array $run, int $userId, string $comment, ?\Closure $can): array
    {
        $key = $subject->key;
        $release = $this->release($subject->type, $key->id, $key->locale);
        if ($release !== null) {
            $this->notice([$subject->authorId, $run['submitted_by']], $userId, $subject, 'notify_approved');

            return ['success' => true, 'published' => false, 'approved' => true, 'message' => self::text('approved_for_release', $release['title'])];
        }
        $result = $this->publish($subject, $userId, $comment, $can);

        // Scheitert nur das Veröffentlichen, bleibt die Freigabe gültig; „Jetzt veröffentlichen“ holt es nach.
        return $result['success'] ? ['published' => true, 'approved' => true] + $result
            : ['success' => false, 'published' => false, 'approved' => true, 'error' => self::text('approved_not_published', (string) ($result['error'] ?? ''))] + $result;
    }

    /** @return array<string, mixed> */
    private function publish(ApprovalSubject $subject, int $userId, string $comment, ?\Closure $can): array
    {
        $key = $subject->key;
        $result = $this->whilePublishing($subject->type, $key->id, $key->locale, fn (): array => match ($subject->kind) {
            ApprovalSubject::DRAFT => ContentDraftService::getInstance()->publishApproved($key, $userId, $comment, $can),
            ApprovalSubject::CONTENT => ContentWorkflow::instance()->publishApproved($subject->type, $key->id, $userId, $comment),
            default => TranslationEditorService::getInstance()->publishApproved($key->type, $key->id, $key->locale, $userId),
        });
        if (!$result['success']) {
            return $result;
        }
        if ($subject->kind === ApprovalSubject::TRANSLATION) {
            ContentWorkflow::instance()->recordDraftEvent($subject->type, $key->id, ContentWorkflow::ACTION_APPROVED, $userId, $comment, $key->locale);
            $this->notice([$subject->authorId, $subject->submittedBy], $userId, $subject, 'notify_published');
        }
        $this->close($subject->type, $key->id, $key->locale, self::PUBLISHED);
        $this->audit('content.approval_published', 'Nach der letzten Freigabe veröffentlicht', $subject, $userId, ['version' => $subject->version]);

        return $result;
    }

    /**
     * Das Übernehmen des freigegebenen Stands ist keine Bearbeitung. Ohne diesen Vermerk läse `afterEdit()` mitten im Schreiben die
     * Arbeitsfassung und gliche sie ab; das Veröffentlichen hielte sie dann für geändert.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function whilePublishing(string $type, int $id, string $locale, \Closure $work): mixed
    {
        $key = CollaborationData::openKey($type, $id, $locale);
        $this->publishing[$key] = true;
        try {
            return $work();
        } finally {
            unset($this->publishing[$key]);
        }
    }

    /** @param array<string, mixed> $run @param array{position: int, name: string, min_approvals: int} $stage */
    private function stageApproved(ApprovalSubject $subject, array $run, array $stage, int $count, bool $completed, int $userId, string $comment): void
    {
        $key = $subject->key;
        $workflow = ContentWorkflow::instance();
        $workflow->forgetPending();
        $workflow->recordDraftEvent($subject->type, $key->id, ContentWorkflow::ACTION_STAGE_APPROVED, $userId, trim(self::text('event_stage', $stage['position'], $stage['name'], $count, $stage['min_approvals']) . "\n" . $comment), $key->locale);
        $info = ['run_id' => $run['id'], 'position' => $stage['position'], 'stage' => $stage['name'], 'approvals' => $count, 'min_approvals' => $stage['min_approvals'], 'completed' => $completed];
        $this->audit('content.approval_stage_approved', 'Freigabestufe entschieden', $subject, $userId, $info + ['version' => $subject->version]);
        $this->emit('cms_content_stage_approved', $subject, $info + ['user_id' => $userId]);
    }

    // ── Unveröffentlichte Sprachfassungen ───────────────────────────────────────────────────────────────────────

    /** Noch nicht veröffentlichte Sprachfassung zur Prüfung einreichen. Den Status behält sie. @return array<string, mixed> */
    public function submitTranslation(string $type, int $id, string $locale, int $userId, string $comment = ''): array
    {
        if ($locale === '' || !ApprovalStages::isActive($type)) {
            return self::failure(self::CODE_STATE, 'no_stages');
        }

        return ContentLock::run((new DraftKey(ContentWorkflow::draftEntity($type), $id, $locale))->lockKey(), function () use ($type, $id, $locale, $userId, $comment): array {
            $subject = $this->subject($type, $id, $locale);
            if ($subject === null || $subject->kind !== ApprovalSubject::TRANSLATION) {
                return self::failure(self::CODE_STATE, 'not_submittable');
            }
            if ($subject->waiting) {
                return ['success' => true, 'message' => self::text('submitted')];
            }
            $blocked = $this->blocked($subject, $userId);
            if ($blocked !== null) {
                return $blocked;
            }
            $this->start($subject, $userId);
            ContentWorkflow::instance()->recordDraftEvent($type, $id, ContentWorkflow::ACTION_SUBMITTED, $userId, $comment, $locale);
            $this->notice($this->waitingFor($type, $id, $locale), $userId, $subject, 'notify_stage');

            return ['success' => true, 'message' => self::text('submitted')];
        });
    }

    /** @return array<string, mixed> */
    public function withdrawTranslation(string $type, int $id, string $locale, int $userId): array
    {
        return $this->locked($type, $id, $locale, $userId, null, fn (ApprovalSubject $subject, array $run): array => match (true) {
            $subject->kind !== ApprovalSubject::TRANSLATION => self::failure(self::CODE_STATE, 'not_waiting'),
            !in_array($userId, $this->involved($run, $subject), true) => self::failure(self::CODE_FORBIDDEN, 'withdraw_forbidden'),
            default => $this->endTranslation($subject, self::WITHDRAWN, $userId),
        });
    }

    /** @return array{success: true, message: string} */
    private function endTranslation(ApprovalSubject $subject, string $status, int $userId, string $comment = ''): array
    {
        $key = $subject->key;
        $this->close($subject->type, $key->id, $key->locale, $status, $userId, $comment);
        ContentWorkflow::instance()->recordDraftEvent($subject->type, $key->id, $status === self::RETURNED ? ContentWorkflow::ACTION_RETURNED : ContentWorkflow::ACTION_WITHDRAWN, $userId, $comment, $key->locale);
        if ($status === self::RETURNED) {
            $this->notice([$subject->authorId, $subject->submittedBy], $userId, $subject, 'notify_returned', $comment);
        }

        return ['success' => true, 'message' => self::text($status)];
    }

    // ── Release-Pakete ──────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Offenes Paket, zu dem der Inhalt gehört. Die Tabellen der Pakete werden hier nur gelesen.
     *
     * @return array{id: int, title: string}|null
     */
    public function release(string $type, int $id, string $locale = ''): ?array
    {
        $prefix = $this->db->getPrefix();
        $row = $this->db->get_row(
            "SELECT r.id, r.title FROM {$prefix}content_release_items i INNER JOIN {$prefix}content_releases r ON r.id = i.release_id WHERE i.open_key = ?",
            [CollaborationData::openKey($type, $id, $locale)]
        );

        return $row !== null ? ['id' => (int) $row->id, 'title' => (string) $row->title] : null;
    }

    /**
     * Ist der heutige Stand in allen Stufen freigegeben, aber noch nicht veröffentlicht?
     */
    public function isApproved(string $type, int $id, string $locale = ''): bool
    {
        $subject = ApprovalStages::isActive($type) ? $this->subject($type, $id, $locale) : null;

        return $subject !== null && $subject->waiting && $this->effective($subject)['status'] === self::APPROVED;
    }

    /**
     * Grund, aus dem ein Paket diesen Inhalt nicht veröffentlichen darf; null, wenn er freigegeben ist oder der Typ keine Stufen hat.
     */
    public function releaseRefusal(string $type, int $id, string $locale = ''): ?string
    {
        return !ApprovalStages::isActive($type) || $this->isApproved($type, $id, $locale) ? null : self::text('release_not_approved');
    }

    /**
     * Einen Eintrag eines Pakets schreiben: prüft die Freigabe, führt `$work` ohne Freigabestufen aus und beendet den Durchlauf. Läuft in
     * der Transaktion des Pakets, unter dessen Sperre am Inhalt. Hooks gehören nicht hinein.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     * @throws \DomainException ohne Freigabe (Meldung für die Oberfläche)
     */
    public function forRelease(string $type, int $id, string $locale, \Closure $work): mixed
    {
        $refusal = $this->releaseRefusal($type, $id, $locale);
        if ($refusal !== null) {
            throw new \DomainException($refusal);
        }
        $result = $this->whilePublishing($type, $id, $locale, static fn (): mixed => PublishGate::instance()->exempt($work));
        $this->close($type, $id, $locale, self::PUBLISHED);

        return $result;
    }

    // ── Dateien umbenennen ──────────────────────────────────────────────────────────────────────────────────────

    /**
     * Vorgang, der nur Verweise auf Dateien umschreibt, etwa die Umwandlung nach WebP (T451-33): Was vorher dem geprüften Stand entsprach,
     * gilt danach weiter als geprüft. Ohne offene Durchläufe keine zusätzliche Arbeit.
     *
     * @template T
     * @param \Closure(): T $work
     * @param \Closure(): ?list<array{0: string, 1: int}> $contents betroffene Inhalte als Art (wie in `content_drafts`) und ID; null: alle
     * @return T
     */
    public function keepDuring(\Closure $work, \Closure $contents): mixed
    {
        $valid = [];
        if (ApprovalStages::types() !== []) {
            $affected = $contents();
            foreach ($affected !== [] ? $this->db->get_results("SELECT * FROM {$this->runs} WHERE open_key IS NOT NULL") ?: [] : [] as $row) {
                $run = self::run($row);
                if (($affected === null || in_array([ContentWorkflow::draftEntity($run['type']), $run['content_id']], $affected, true))
                    && $this->subject($run['type'], $run['content_id'], $run['locale'])?->version === $run['version']) {
                    $valid[] = $run;
                }
            }
        }
        try {
            return $work();
        } finally {
            foreach ($valid as $run) {
                $this->keep($run);
            }
        }
    }

    /** @param array<string, mixed> $run dessen Stand unmittelbar davor galt */
    public function keep(array $run): void
    {
        $version = $this->subject($run['type'], $run['content_id'], $run['locale'])->version ?? $run['version'];
        if ($version !== $run['version']) {
            $this->db->execute("UPDATE {$this->runs} SET version = ? WHERE id = ? AND version = ?", [$version, $run['id'], $run['version']]);
        }
    }

    // ── Ein- und Ausschalten ────────────────────────────────────────────────────────────────────────────────────

    /**
     * Schon eingereichten Inhalten einen Durchlauf geben, höchstens `$limit` je Aufruf. Bis dahin zeigt der Editor Stufe 1, und die erste
     * Entscheidung legt ihn an; der Durchlauf zählt vor allem für den Alarm bei Überfälligkeit.
     *
     * @return int Zahl der angelegten Durchläufe
     */
    public function backfill(int $limit = self::BLOCK): int
    {
        $started = 0;
        foreach (ApprovalStages::types() as $type) {
            foreach ($started < $limit ? $this->withoutRun($type, $limit - $started) : [] as [$id, $locale]) {
                $subject = $this->subject($type, $id, $locale);
                if ($subject?->waiting) {
                    $this->start($subject, $subject->submittedBy);
                    $started++;
                }
            }
        }

        return $started;
    }

    /** @return list<array{int, string}> eingereichte Inhalte und Arbeitsfassungen ohne offenen Durchlauf */
    private function withoutRun(string $type, int $limit): array
    {
        $prefix = $this->db->getPrefix();
        $open = "NOT EXISTS (SELECT 1 FROM {$this->runs} r WHERE r.content_type = ? AND r.content_id = %s AND r.locale = %s AND r.open_key IS NOT NULL)";
        [$table, $scope] = ContentWorkflow::source($type);
        $found = array_map(static fn (object $row): array => [(int) $row->id, ''], $this->db->get_results(
            "SELECT c.id FROM {$prefix}{$table} c WHERE c.status = ?{$scope} AND " . sprintf($open, 'c.id', "''") . ' ORDER BY c.id LIMIT ' . $limit,
            [ContentStatus::PENDING, $type]
        ) ?: []);
        if (count($found) < $limit) {
            array_push($found, ...array_map(static fn (object $row): array => [(int) $row->entity_id, (string) $row->locale], $this->db->get_results(
                "SELECT d.entity_id, d.locale FROM {$prefix}content_drafts d INNER JOIN {$prefix}{$table} c ON c.id = d.entity_id{$scope}
                 WHERE d.site_id = 1 AND d.entity_type = ? AND d.status = ? AND " . sprintf($open, 'd.entity_id', 'd.locale') . ' ORDER BY d.id LIMIT ' . ($limit - count($found)),
                [ContentWorkflow::draftEntity($type), ContentDraft::STATUS_PENDING, $type]
            ) ?: []));
        }

        return $found;
    }

    /** Stufen abgeschaltet: offene Durchläufe beenden, in Blöcken. Die Inhalte bleiben eingereicht und brauchen wieder eine Freigabe. */
    public function closeType(string $type): int
    {
        $closed = 0;
        do {
            $changed = $this->db->execute(
                "UPDATE {$this->runs} SET status = ?, finished_at = ?, open_key = NULL WHERE content_type = ? AND open_key IS NOT NULL LIMIT " . self::BLOCK,
                [self::SUPERSEDED, date('Y-m-d H:i:s'), $type]
            )->rowCount();
            $closed += $changed;
        } while ($changed === self::BLOCK);

        return $closed;
    }

    // ── Meldungen, Protokoll, Hooks ─────────────────────────────────────────────────────────────────────────────

    private static function text(string $name, string|int ...$args): string
    {
        return ApprovalStages::text($name, ...$args);
    }

    /** @return array{success: false, code: string, error: string} */
    private static function failure(string $code, string $text, string|int ...$args): array
    {
        return ['success' => false, 'code' => $code, 'error' => self::text($text, ...$args)];
    }

    /** @param list<int> $userIds */
    private function notice(array $userIds, int $actorId, ApprovalSubject $subject, string $text, string $comment = ''): void
    {
        $label = ContentWorkflow::typeLabel($subject->type) . ($subject->key->locale !== '' ? ' (' . LocaleRegistry::label($subject->key->locale) . ')' : '');
        $title = $subject->title !== '' ? $subject->title : '#' . $subject->key->id;
        ContentWorkflow::instance()->sendNotice(
            array_values(array_diff(self::ids($userIds), [$actorId])),
            self::text($text . '_subject', $label, $title),
            self::text($text, $label, $title) . ($comment !== '' ? "\n\n" . self::text('notify_comment', $comment) : ''),
            $subject->editUrl
        );
    }

    /** @param array<string, mixed> $context */
    private function audit(string $action, string $description, ApprovalSubject $subject, int $userId, array $context, string $severity = 'info'): void
    {
        AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, $action, $description . ': ' . $subject->key, $subject->type, $subject->key->id, ['locale' => $subject->key->locale, 'user_id' => $userId] + $context, $severity);
    }

    /** @param array<string, mixed> $info Angaben ohne Inhalte */
    private function emit(string $hook, ApprovalSubject $subject, array $info): void
    {
        Hooks::doActionIsolated($hook, fn (\Throwable $e) => $this->log('Folgeaktion der Freigabe fehlgeschlagen (' . $hook . ').', $subject->type, $subject->key->id, $e), $subject->type, $subject->key->id, $subject->key->locale, $info);
    }

    private function log(string $message, string $type, int $id, \Throwable $e): void
    {
        Logger::instance()->withChannel('content.workflow')->warning($message, ['type' => $type, 'id' => $id, 'exception' => $e->getMessage()]);
    }

    /** @param array<mixed> $values @return list<int> */
    private static function ids(array $values): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (mixed $value): int => is_scalar($value) ? (int) $value : 0, $values), static fn (int $id): bool => $id > 0)));
    }
}
