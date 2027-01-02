<?php
/**
 * Freigabe-Ablauf für Beiträge und Seiten (4.1.0, Bereich 3a – Vier-Augen-Prinzip).
 *
 * Regeln:
 * - Veröffentlichen (Status `published` – auch geplant – oder `private`) verlangt `posts.publish` bzw. `pages.publish`.
 * - Ist die Einstellung „Veröffentlichung braucht eine zweite Person“ an, darf zusätzlich niemand eigene Inhalte
 *   freigeben: Autor und Einreichende Person sind von der Freigabe ausgeschlossen – das gilt auch für Admins.
 * - Wer nicht veröffentlichen darf, speichert einen gewünschten Veröffentlichungsstatus als `pending` (Zur Prüfung).
 *   Bereits veröffentlichte Inhalte bleiben beim Bearbeiten veröffentlicht (die Freigabe gilt für die
 *   Veröffentlichung, nicht für jede spätere Änderung).
 * - Freigeben setzt `published` (ein Datum in der Zukunft bleibt erhalten → geplant), Zurückgeben setzt `draft` und
 *   verlangt eine Begründung. Jeder Schritt landet in `content_workflow_events` und benachrichtigt die Beteiligten.
 *
 * Änderungen an veröffentlichten Inhalten (4.5.0) warten als Arbeitsfassung; ihre Schritte führt ContentDraftService aus. Verlauf, Zähler,
 * Mitteilungen und Vorschau-Links stehen auch dafür hier, je Sprachfassung getrennt.
 *
 * Hat ein Typ Freigabestufen (4.5.1), veröffentlicht kein Konto mehr allein. Einreichen, Freigeben und Zurückgeben gehen dann an
 * ApprovalRunService; diese Klasse bleibt der Einstieg und führt Status, Verlauf und Mitteilungen.
 *
 * Vorschau-Links: `/preview/<token>`; gespeichert wird nur der SHA-256-Hash des Tokens, Ablauf 7 Tage, widerrufbar.
 *
 * Die Regeln selbst sind reine statische Funktionen (ohne Datenbank testbar); Datenbank, Einstellung, Rechte der
 * Rollen, Uhr und Versand der Benachrichtigungen lassen sich über den Konstruktor ersetzen.
 *
 * @package CMSv2\Core\Services\Content
 */

declare(strict_types=1);

namespace CMS\Services\Content;

use CMS\Auth;
use CMS\Database;
use CMS\Hooks;
use CMS\Logger;
use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\FieldGuard;
use CMS\Services\Content\Access\RightsActor;
use CMS\Services\Content\Access\RightsScope;
use CMS\Services\Content\Access\RightsSubject;
use CMS\Services\Content\Access\RightsText;
use CMS\Services\Content\Access\RuleFlags;
use CMS\Services\Content\Approval\ApprovalInbox;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\Approval\ContentReviews;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\Approval\ReviewScope;
use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\Drafts\ContentDraftRepository;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Releases\ReleaseService;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\ContentLocalizationService;
use CMS\Services\ReusableBlocks\ReusableBlockService;

if (!defined('ABSPATH')) {
    exit;
}

final class ContentWorkflow
{
    public const TYPE_POST = 'post';
    public const TYPE_PAGE = 'page';

    public const SETTING_SECOND_PERSON = 'setting_content_review_second_person';

    public const ACTION_SUBMITTED = 'submitted';
    public const ACTION_APPROVED = 'approved';
    public const ACTION_RETURNED = 'returned';
    public const ACTION_WITHDRAWN = 'withdrawn';
    public const ACTION_COMMENT = 'comment';
    public const ACTION_PREVIEW_CREATED = 'preview_created';
    public const ACTION_PREVIEW_REVOKED = 'preview_revoked';
    // 4.5.0: Arbeitsfassung veröffentlichter Inhalte
    public const ACTION_DRAFT_SUBMITTED = 'draft_submitted';
    public const ACTION_DRAFT_APPROVED = 'draft_approved';
    public const ACTION_DRAFT_RETURNED = 'draft_returned';
    public const ACTION_DRAFT_WITHDRAWN = 'draft_withdrawn';
    public const ACTION_DRAFT_PUBLISHED = 'draft_published';
    public const ACTION_DRAFT_DISCARDED = 'draft_discarded';
    // 4.5.1: mehrstufige Freigabe
    /** Entwurf gespeichert, je Person einmal seit der letzten Freigabe; nur bei Typen mit Freigabestufen */
    public const ACTION_EDITED = 'draft_edited';
    public const ACTION_STAGE_APPROVED = 'stage_approved';
    public const ACTION_RESTARTED = 'approval_restarted';
    public const ACTION_EMERGENCY = 'approval_emergency';

    public const PREVIEW_TTL_SECONDS = 7 * 86400;
    public const COMMENT_MAX = 2000;

    private const CORE_TYPES = [
        self::TYPE_POST => ['table' => 'posts', 'capability' => 'posts.publish', 'save_hook' => 'cms_after_post_save', 'edit_url' => '/admin/posts?action=edit&id=', 'label' => 'Beitrag', 'scope' => ''],
        self::TYPE_PAGE => ['table' => 'pages', 'capability' => 'pages.publish', 'save_hook' => 'cms_after_page_save', 'edit_url' => '/admin/pages?action=edit&id=', 'label' => 'Seite', 'scope' => ''],
    ];

    /** @var array<string, array{table:string, capability:string, save_hook:string, edit_url:string, label:string, scope:string}> 4.4.0: eigene Inhaltstypen */
    private static array $registeredTypes = [];
    private static bool $typesAnnounced = false;
    /** Einmal je Anfrage vor dem ersten Zugriff auf die Typen: Hier melden sich weitere Typen über registerType() an. */
    public const REGISTER_TYPES_ACTION = 'cms_register_workflow_types';

    private static ?self $instance = null;

    private Database $db;
    private string $prefix;
    private ?CustomFieldService $customFields = null;
    /** @var \Closure(): bool */
    private \Closure $secondPersonSetting;
    /** @var \Closure(string, string): bool Rolle, Capability */
    private \Closure $roleCan;
    /** @var \Closure(): int */
    private \Closure $clock;
    /** @var \Closure(list<object>, string, string, string): void Empfänger (id, email, display_name), Betreff, Text, Link */
    private \Closure $notifier;
    /**
     * Audit 4.3.6 (PERF-08): wartende Inhalte je Typ für diesen Request (Dashboard-Widget und Admin-Badges lesen dieselben
     * Zeilen). Schritte dieses Dienstes verwerfen den Stand; in langen Prozessen gilt er höchstens PENDING_MEMO_SECONDS.
     *
     * @var array<string, array{rows: list<array<string, mixed>>, complete: bool, at: int}>
     */
    private array $pendingMemo = [];
    /** @var array{items: list<array<string, mixed>>, complete: bool, at: int}|null wartende Arbeitsfassungen aller Typen */
    private ?array $pendingDrafts = null;
    /** @var array<int, array{counts: array<string, int>, at: int}> prüfendes Konto => Anzahl je Typ */
    private array $pendingDraftCounts = [];
    /** @var array<string, array<int, array{items: list<array<string, mixed>>, at: int}>> Typ mit Freigabestufen => prüfendes Konto => Liste */
    private array $staged = [];
    private const PENDING_MEMO_SECONDS = 10;
    /** Höchstzahl gelesener Zeilen je Typ für die Liste wartender Inhalte. */
    private const PENDING_ROW_LIMIT = 200;
    /** Dasselbe für eingereichte Arbeitsfassungen, über alle Typen. */
    private const PENDING_DRAFT_LIMIT = 1000;

    public function __construct(
        ?Database $db = null,
        ?\Closure $secondPersonSetting = null,
        ?\Closure $roleCan = null,
        ?\Closure $clock = null,
        ?\Closure $notifier = null
    ) {
        $this->db = $db ?? Database::instance();
        $this->prefix = $this->db->getPrefix();
        $this->secondPersonSetting = $secondPersonSetting ?? static fn (): bool => function_exists('get_option')
            && (string) get_option(self::SETTING_SECOND_PERSON, '0') === '1';
        $this->roleCan = $roleCan ?? static function (string $role, string $capability): bool {
            if ($role === 'admin') {
                return true;
            }

            return function_exists('cms_load_role_capabilities') && !empty(cms_load_role_capabilities($role)[$capability]);
        };
        $this->clock = $clock ?? static fn (): int => time();
        $this->notifier = $notifier ?? \Closure::fromCallable([self::class, 'deliverNotifications']);
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    // ── Inhaltstypen ────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Meldet einen weiteren Inhaltstyp für Freigabe, Verlauf und Vorschau-Links an (4.4.0, eigene Inhaltstypen). Beiträge und
     * Seiten lassen sich nicht überschreiben.
     *
     * @param array{table:string, capability:string, save_hook:string, edit_url:string, label:string, scope?:string} $config
     *        table ohne Präfix mit id, title, status, author_id, published_at, updated_at; edit_url endet vor der ID; scope ist
     *        eine feste Bedingung für geteilte Tabellen, z. B. `content_type_id = 3`
     */
    public static function registerType(string $type, array $config): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $type) === 1 && preg_match('/^[a-z0-9_]+$/', $config['table']) === 1 && !isset(self::CORE_TYPES[$type])) {
            self::$registeredTypes[$type] = $config + ['scope' => ''];
        }
    }

    /** @return array<string, array{table:string, capability:string, save_hook:string, edit_url:string, label:string, scope:string}> */
    private static function types(): array
    {
        if (!self::$typesAnnounced) {
            self::$typesAnnounced = true;
            try {
                Hooks::doAction(self::REGISTER_TYPES_ACTION);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('content.workflow')->warning('Weitere Inhaltstypen für die Freigabe konnten nicht angemeldet werden.', ['exception' => $e->getMessage()]);
            }
        }

        return self::CORE_TYPES + self::$registeredTypes;
    }

    /** @internal @return array<string, string> angemeldeter Typ => Tabelle seiner Inhalte ohne Präfix (4.5.1) */
    public static function tables(): array
    {
        return array_map(static fn (array $config): string => $config['table'], self::types());
    }

    /** @internal @return array{string, string} Tabelle ohne Präfix und Bedingung ` AND …` für geteilte Tabellen (4.5.1) */
    public static function source(string $type): array
    {
        return [self::types()[$type]['table'], self::scope($type)];
    }

    public static function typeLabel(string $type): string
    {
        return self::types()[$type]['label'] ?? $type;
    }

    /** Art des Inhalts in `content_drafts` und `content_translations`: Eigene Inhaltstypen heißen dort alle `content_entry`. */
    public static function draftEntity(string $type): string
    {
        return isset(self::CORE_TYPES[$type]) ? $type : 'content_entry';
    }

    private static function scope(string $type): string
    {
        $scope = self::types()[$type]['scope'] ?? '';

        return $scope !== '' ? ' AND ' . $scope : '';
    }

    // ── Reine Regeln ────────────────────────────────────────────────────────────────────────────────────────────

    public static function isSupportedType(string $type): bool
    {
        return isset(self::types()[$type]);
    }

    public static function capabilityFor(string $type): string
    {
        return self::types()[$type]['capability'] ?? '';
    }

    /**
     * Darf $userId Inhalte von $authorId veröffentlichen bzw. freigeben?
     *
     * @param callable(string): bool $can Capability-Abfrage des handelnden Kontos
     * @param int $submitterId wer den Inhalt zur Prüfung eingereicht hat (0 = unbekannt/nicht eingereicht)
     */
    public static function canPublishWith(string $type, int $userId, int $authorId, callable $can, bool $secondPerson, int $submitterId = 0): bool
    {
        $capability = self::capabilityFor($type);
        if ($capability === '' || $userId <= 0 || !$can($capability)) {
            return false;
        }
        if (!$secondPerson) {
            return true;
        }

        return $authorId !== $userId && $submitterId !== $userId;
    }

    /**
     * Darf $userId an einem freigegebenen Inhalt ändern, was die Website zeigt, etwa den Termin einer geplanten Veröffentlichung?
     * Verlangt das Freigaberecht, aber keine zweite Person: Freigegeben ist der Inhalt schon (4.5.0, eine Stelle für Editor und Kalender).
     *
     * @param callable(string): bool|null $can Standard: Capability-Abfrage des angemeldeten Kontos
     */
    public static function canChangePublished(string $type, int $userId, int $authorId, ?callable $can = null): bool
    {
        return self::canPublishWith($type, $userId, $authorId, $can ?? static fn (string $capability): bool => Auth::instance()->hasCapability($capability), false);
    }

    /**
     * Status, der beim Speichern tatsächlich geschrieben wird.
     *
     * @param string $type Inhaltstyp (4.5.1): Mit Freigabestufen wird „Privat“ zum Entwurf statt zur Einreichung, denn die letzte
     *     Freigabe veröffentlicht für alle. `private_held` sagt es der Oberfläche.
     * @return array{status: string, downgraded: bool, private_held?: true}
     */
    public static function resolveSaveStatus(string $requested, string $current, bool $canPublish, string $type = ''): array
    {
        // SEC-410-13: Nur ein bereits öffentlicher Inhalt (bzw. unveränderter Status) braucht keine neue Freigabe.
        // privat → veröffentlicht macht den Inhalt erstmals öffentlich und verlangt das Freigaberecht.
        if (!ContentStatus::isPublishing($requested) || $current === ContentStatus::PUBLISHED || $requested === $current || $canPublish) {
            return ['status' => $requested, 'downgraded' => false];
        }
        if ($requested === ContentStatus::PRIVATE && $type !== '' && ApprovalStages::isActive($type)) {
            return ['status' => ContentStatus::DRAFT, 'downgraded' => false, 'private_held' => true];
        }

        return ['status' => ContentStatus::PENDING, 'downgraded' => true];
    }

    /**
     * Welcher Schritt des Freigabe-Ablaufs ist ein Statuswechsel? null = keiner.
     */
    public static function transitionAction(string $from, string $to, bool $actorIsAuthor): ?string
    {
        if ($from === $to) {
            return null;
        }
        if ($to === ContentStatus::PENDING) {
            return self::ACTION_SUBMITTED;
        }
        if ($from !== ContentStatus::PENDING) {
            return null;
        }
        if (ContentStatus::isPublishing($to)) {
            return self::ACTION_APPROVED;
        }
        if ($to === ContentStatus::DRAFT) {
            return $actorIsAuthor ? self::ACTION_WITHDRAWN : self::ACTION_RETURNED;
        }

        return null;
    }

    /**
     * Wer erhält eine Benachrichtigung? Eingereicht → alle, die freigeben dürften (ohne Autor und Handelnden);
     * Freigegeben/Zurückgegeben → Autor und einreichende Person (ohne Handelnden).
     *
     * @param list<object> $users aktive Konten mit id und role
     * @param callable(string, string): bool $roleCan
     * @param ReviewScope|null $scope Bereich des Inhalts (4.6.1): Mit Bereichsregeln erhält eine Bitte um Prüfung nur, wer hier entscheiden darf
     * @return list<int>
     */
    public static function recipientIds(string $action, string $type, array $users, callable $roleCan, int $actorId, int $authorId, int $submitterId, ?ReviewScope $scope = null): array
    {
        $ids = [];
        if ($action === self::ACTION_SUBMITTED || $action === self::ACTION_WITHDRAWN) {
            $capability = self::capabilityFor($type);
            foreach ($users as $user) {
                $id = (int) ($user->id ?? 0);
                if ($id > 0 && $id !== $actorId && $id !== $authorId && $roleCan((string) ($user->role ?? ''), $capability)
                    && ($scope === null || $scope->allows(RightsActor::forRole((string) ($user->role ?? ''), $id)))) {
                    $ids[$id] = true;
                }
            }
        } elseif (in_array($action, [self::ACTION_APPROVED, self::ACTION_RETURNED], true)) {
            foreach ([$authorId, $submitterId] as $id) {
                if ($id > 0 && $id !== $actorId) {
                    $ids[$id] = true;
                }
            }
        }

        return array_keys($ids);
    }

    public static function hashPreviewToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function isWellFormedPreviewToken(string $token): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', $token) === 1;
    }

    public static function editUrl(string $type, int $id): string
    {
        return (self::types()[$type]['edit_url'] ?? '/admin') . $id;
    }

    // ── Rechte des aktuellen Kontos ─────────────────────────────────────────────────────────────────────────────

    public function isSecondPersonRequired(): bool
    {
        return ($this->secondPersonSetting)();
    }

    /**
     * Darf das Konto allein veröffentlichen? Mit Freigabestufen niemand, auch kein Admin.
     *
     * @param callable(string): bool|null $can Standard: Capability-Abfrage des angemeldeten Kontos
     */
    public function canPublish(string $type, int $userId, int $authorId, ?callable $can = null, int $submitterId = 0): bool
    {
        if ($can === null) {
            $auth = Auth::instance();
            $can = static fn (string $capability): bool => $auth->hasCapability($capability);
        }

        return !PublishGate::instance()->hasStages($type) && self::canPublishWith($type, $userId, $authorId, $can, $this->isSecondPersonRequired(), $submitterId);
    }

    /**
     * Darf $userId den eingereichten Inhalt freigeben bzw. zurückgeben (berücksichtigt die einreichende Person)?
     *
     * @param callable(string): bool|null $can
     */
    public function canReview(string $type, int $id, int $userId, ?callable $can = null): bool
    {
        if (PublishGate::instance()->hasStages($type)) {
            return ApprovalRunService::getInstance()->state($type, $id, $userId)['can_approve'] ?? false;
        }
        $row = $this->loadContent($type, $id);
        if ($row === null) {
            return false;
        }

        return $this->canPublish($type, $userId, (int) ($row->author_id ?? 0), $can, $this->lastSubmitterId($type, $id)) && self::withinArea($type, $row, $userId);
    }

    /** Bereichsregeln (4.6.1): Darf das Konto diesen Inhalt freigeben? Ohne Regeln keine Abfrage. */
    private static function withinArea(string $type, object $row, int $userId): bool
    {
        $actor = FieldGuard::restrictedActor($userId, $type);

        return $actor === null || ReviewScope::content(RightsSubject::ofRow($type, $row))->allows($actor);
    }

    /**
     * Sammelaktion „Veröffentlichen“: Welche Einträge darf $userId veröffentlichen, welche Entwürfe kann es nur
     * einreichen? Bereits veröffentlichte/private Einträge zählen als erlaubt (keine Freigabe nötig); eingereichte
     * Einträge ohne Recht fallen aus beiden Listen.
     *
     * @param list<int> $ids
     * @param callable(string): bool|null $can
     * @return array{0: list<int>, 1: list<int>}
     */
    public function partitionByPublishRight(string $type, array $ids, int $userId, ?callable $can = null): array
    {
        $allowed = [];
        $submit = [];
        $actor = FieldGuard::restrictedActor($userId, $type);
        foreach ($this->loadContentRows($type, $ids, $actor !== null && RightsSubject::hasCategories($type) ? ', category_id' : '') as $row) {
            $id = (int) $row->id;
            $status = (string) ($row->status ?? '');
            $submitter = $status === ContentStatus::PENDING ? $this->lastSubmitterId($type, $id) : 0;
            // SEC-410-13: „Veröffentlichen“ eines privaten Inhalts ist eine neue Freigabe.
            $within = $actor === null || ReviewScope::content(RightsSubject::ofRow($type, $row))->allows($actor);
            if ($within && ($status === ContentStatus::PUBLISHED || $this->canPublish($type, $userId, (int) ($row->author_id ?? 0), $can, $submitter))) {
                $allowed[] = $id;
            } elseif ($status === ContentStatus::DRAFT) {
                $submit[] = $id;
            }
        }

        return [$allowed, $submit];
    }

    /**
     * Freigabepflicht (4.5.0): Eingereichte Inhalte, in denen seit der Einreichung eine Vorlage geändert oder gelöscht wurde. Die
     * Sammelaktion „Veröffentlichen“ zeigt ihren Text nicht; wer sie freigeben darf, öffnet sie deshalb im Editor.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public function withChangedTemplates(string $type, array $ids, int $userId): array
    {
        if (!PublishGate::instance()->isApprovalRequired($type)) {
            return [];
        }
        $pending = array_keys($this->statusMap($type, $ids), ContentStatus::PENDING, true);
        $submitted = $this->lastSubmissions($type, $pending);

        return array_values(array_filter($pending, fn (int $id): bool => isset($submitted[$id])
            && ReusableBlockService::getInstance()->changedSince(self::draftEntity($type), $id, $submitted[$id]['created_at']) && $this->canReview($type, $id, $userId)));
    }

    /**
     * @param list<int> $ids
     * @param bool $restored Inhalte im Papierkorb mit dem Status, den sie beim Wiederherstellen bekommen (4.5.0)
     * @return array<int, string> id → Status
     */
    public function statusMap(string $type, array $ids, bool $restored = false): array
    {
        $map = [];
        foreach ($this->loadContentRows($type, $ids, $restored ? ', previous_status' : '') as $row) {
            $map[(int) $row->id] = (string) ($restored && $row->status === ContentStatus::TRASH ? $row->previous_status ?? '' : $row->status ?? '');
        }

        return $map;
    }

    /**
     * Sammelaktion: Statuswechsel in den Verlauf übernehmen (Freigabe, Rückgabe, Einreichung).
     *
     * @param array<int, string> $previousStatuses id → Status vor der Aktion
     */
    public function recordBulkTransitions(string $type, array $previousStatuses, string $to, int $userId): void
    {
        foreach ($previousStatuses as $id => $from) {
            // FUN-410-04: Eine Rückgabe verlangt eine Begründung; die Sammelaktion hat keine – das steht im Verlauf.
            $comment = $from === ContentStatus::PENDING && $to === ContentStatus::DRAFT
                ? 'Über die Sammelaktion „Entwurf“ zurückgesetzt (ohne Begründung).'
                : '';
            $this->recordTransition($type, (int) $id, $from, $to, $userId, $comment);
        }
    }

    /**
     * @param list<int> $ids Entwürfe
     * @param array<int, string>|null $incomplete Titel der wegen eines leeren Pflichtfelds übergangenen Inhalte
     */
    public function submitMany(string $type, array $ids, int $userId, ?array &$incomplete = null): int
    {
        $count = 0;
        $incomplete = [];
        foreach ($ids as $id) {
            $result = $this->submit($type, (int) $id, $userId);
            if (!empty($result['success'])) {
                $count++;
            } elseif (isset($result['incomplete'])) {
                $incomplete[(int) $id] = (string) $result['incomplete'];
            }
        }

        return $count;
    }

    /** @param array<int, string>|null $titles aus submitMany() */
    public static function incompleteNote(?array $titles): string
    {
        return empty($titles) ? '' : ' Nicht eingereicht, weil ein Pflichtfeld leer ist: '
            . implode(', ', array_map(static fn (string $title): string => '„' . $title . '“', array_slice($titles, 0, 5))) . (count($titles) > 5 ? ' …' : '') . '.';
    }

    /**
     * Pflichtfelder wie im Editor (4.4.6): Liste, Freigabe und API reichen ohne Formular ein.
     *
     * @return array{success: false, error: string, incomplete: string}|null
     */
    private function requiredFieldError(string $type, int $id): ?array
    {
        $row = (array) ($this->db->get_row("SELECT * FROM {$this->prefix}" . self::types()[$type]['table'] . ' WHERE id = ? LIMIT 1', [$id]) ?: []);
        $this->customFields ??= new CustomFieldService(new CustomFieldDefinitionRepository($this->db));
        $field = $this->customFields->missingRequired($type, $row);

        return $field === null ? null : [
            'success' => false,
            'error' => sprintf('Bitte das Pflichtfeld „%s“ ausfüllen.', $field),
            'incomplete' => trim((string) ($row['title'] ?? '')),
        ];
    }

    /** Beiträge und Seiten mit einem Ablaufdatum vor der Veröffentlichung (4.4.6); Einträge eigener Inhaltstypen haben keines. */
    private function expiryError(string $type, int $id, mixed $publishedAt): ?string
    {
        if (!in_array($type, [self::TYPE_POST, self::TYPE_PAGE], true)) {
            return null;
        }
        $row = (array) ($this->db->get_row("SELECT * FROM {$this->prefix}" . self::types()[$type]['table'] . ' WHERE id = ? LIMIT 1', [$id]) ?: []);
        $expiresAt = (string) ($row['expires_at'] ?? '');

        return $expiresAt === '' ? null
            : (new ContentExpiryService($this->db, $this->clock))->publishError(ContentStatus::PUBLISHED, $expiresAt, is_string($publishedAt) ? $publishedAt : null);
    }

    // ── Schritte ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Nach einem Speichern mit Statuswechsel: Verlauf schreiben, Hook feuern, Beteiligte benachrichtigen.
     * Gibt die erkannte Aktion zurück (oder null, wenn der Wechsel kein Schritt des Ablaufs ist).
     */
    public function recordTransition(string $type, int $id, string $from, string $to, int $userId, string $comment = '', string $locale = ''): ?string
    {
        if (!self::isSupportedType($type) || $id <= 0) {
            return null;
        }
        $row = $this->loadContent($type, $id);
        $authorId = (int) ($row->author_id ?? 0);
        if ($from !== $to) {
            // Allgemeiner Statuswechsel (Webhooks `content.published` u. a.), seit 4.1.0.
            try {
                Hooks::doAction('cms_content_status_changed', $type, $id, $from, $to, $userId);
            } catch (\Throwable) {
            }
        }
        $action = self::transitionAction($from, $to, $authorId > 0 && $authorId === $userId);
        $staged = ApprovalStages::isActive($type);
        if ($action === null) {
            if ($staged && $from === ContentStatus::PENDING && $from !== $to) {
                // Etwa in den Papierkorb.
                ApprovalRunService::getInstance()->close($type, $id, $locale, ApprovalRunService::WITHDRAWN, $userId);
            }

            return null;
        }
        $submitterId = $action === self::ACTION_SUBMITTED ? $userId : $this->lastSubmission($type, $id, $locale)['user_id'];
        $this->addEvent($type, $id, $action, $from, $to, $userId, $comment, $locale);
        $deciders = $staged ? $this->trackRun($type, $id, $locale, $action, $userId, $comment) : null;

        $hook = match ($action) {
            self::ACTION_SUBMITTED => 'cms_content_submitted',
            self::ACTION_APPROVED => 'cms_content_approved',
            self::ACTION_RETURNED => 'cms_content_returned',
            // Release-Prüfung 4.1.0 (FUN-410-10): Zurückziehen hat einen eigenen Hook und benachrichtigt die Prüfenden.
            self::ACTION_WITHDRAWN => 'cms_content_withdrawn',
            default => '',
        };
        if ($hook !== '') {
            Hooks::doAction($hook, $type, $id, $userId, $comment);
        }
        $this->notify($action, $type, $id, (string) ($row->title ?? ''), $userId, $authorId, $submitterId, $comment, null, $deciders);

        return $action;
    }

    /**
     * Durchlauf der mehrstufigen Freigabe zum Schritt beginnen oder beenden (4.5.1).
     *
     * @return list<int>|null Konten, die von einer Einreichung oder einem Rückzug erfahren; null: die üblichen
     */
    private function trackRun(string $type, int $id, string $locale, string $action, int $userId, string $comment): ?array
    {
        $runs = ApprovalRunService::getInstance();
        try {
            if ($action === self::ACTION_SUBMITTED) {
                $subject = $runs->subject($type, $id, $locale);
                if ($subject !== null) {
                    $runs->start($subject, $userId);
                }

                return $runs->waitingFor($type, $id, $locale, $subject);
            }
            $deciders = $action === self::ACTION_WITHDRAWN ? $runs->waitingFor($type, $id, $locale) : null;
            $runs->close($type, $id, $locale, match ($action) {
                self::ACTION_APPROVED => ApprovalRunService::PUBLISHED,
                self::ACTION_RETURNED => ApprovalRunService::RETURNED,
                default => ApprovalRunService::WITHDRAWN,
            }, $userId, $comment);

            return $deciders;
        } catch (\Throwable $e) {
            // Der Status steht schon. Fehlt der Durchlauf, beginnt die nächste Entscheidung bei Stufe 1.
            $this->logWarning('Durchlauf der Freigabe konnte nicht geschrieben werden.', $e);

            return null;
        }
    }

    /**
     * Freigeben: `pending` → `published` (ein künftiges Datum bleibt bei Beiträgen und Einträgen erhalten, sonst jetzt). Mit Freigabestufen gibt das die laufende frei;
     * erst die letzte veröffentlicht.
     *
     * @param string $approvalVersion Stand, den die prüfende Person vor sich hatte (`ApprovalRunService::state()`), Pflicht bei Freigabestufen (4.5.1)
     * @return array{success: bool, error?: string, message?: string, published?: bool}
     */
    public function approve(string $type, int $id, int $userId, string $comment = '', ?callable $can = null, string $approvalVersion = ''): array
    {
        if (PublishGate::instance()->hasStages($type)) {
            return ApprovalRunService::getInstance()->approve($type, $id, $userId, $approvalVersion, $comment, '', $can !== null ? $can(...) : null);
        }
        $row = $this->loadContent($type, $id);
        if ($row === null) {
            return ['success' => false, 'error' => 'Der Inhalt existiert nicht mehr.'];
        }
        if ((string) ($row->status ?? '') !== ContentStatus::PENDING) {
            return ['success' => false, 'error' => 'Der Inhalt wartet nicht auf eine Prüfung.'];
        }
        if (!$this->canPublish($type, $userId, (int) ($row->author_id ?? 0), $can, $this->lastSubmitterId($type, $id))) {
            return ['success' => false, 'error' => $this->isSecondPersonRequired()
                ? 'Eigene oder selbst eingereichte Inhalte muss eine zweite Person freigeben.'
                : 'Ihnen fehlt das Recht zum Veröffentlichen.'];
        }
        if (!self::withinArea($type, $row, $userId)) {
            return ['success' => false, 'error' => RightsText::get('review.outside')];
        }

        $held = ReleaseService::isUsed() ? ReleaseService::getInstance()->refusal($type, $id) : null;
        if ($held !== null) {
            return ['success' => false, 'error' => $held];
        }

        return $this->publishBlocked($type, $id, $type === self::TYPE_PAGE ? null : $row->published_at ?? null) ?? $this->publishPending($type, $id, $userId, $comment, $row);
    }

    /**
     * Was eine Freigabe verhindert, obwohl das Konto sie erteilen dürfte: ein leeres Pflichtfeld oder ein abgelaufenes Ablaufdatum.
     *
     * @internal
     * @return array{success: false, error: string, incomplete?: string}|null
     */
    public function publishBlocked(string $type, int $id, ?string $publishedAt): ?array
    {
        $incomplete = $this->requiredFieldError($type, $id);
        if ($incomplete !== null) {
            return $incomplete;
        }
        $expired = $this->expiryError($type, $id, $publishedAt);

        return $expired !== null ? ['success' => false, 'error' => 'Nicht freigegeben: ' . $expired] : null;
    }

    /**
     * Nach der letzten Freigabestufe veröffentlichen (4.5.1).
     *
     * @internal ApprovalRunService hat unter der Speichersperre geprüft, dass alle Stufen für genau diesen Stand frei sind.
     * @return array{success: bool, error?: string, message?: string}
     */
    public function publishApproved(string $type, int $id, int $userId, string $comment = ''): array
    {
        $row = $this->loadContent($type, $id);

        return $row !== null ? $this->publishPending($type, $id, $userId, $comment, $row) : ['success' => false, 'error' => 'Der Inhalt existiert nicht mehr.'];
    }

    /**
     * Folgeaktionen eines Statuswechsels, den ein Release-Paket geschrieben hat: Verlauf, Hooks und Mitteilung (4.5.1).
     *
     * @internal für ReleaseStatusContent, nach dem Commit
     */
    public function announceStatus(string $type, int $id, string $from, string $to, int $userId, string $comment = ''): void
    {
        $this->recordTransition($type, $id, $from, $to, $userId, $comment);
        $this->runSaveHook($type, $id, $to);
    }

    /** @return array{success: bool, error?: string, message?: string} */
    private function publishPending(string $type, int $id, int $userId, string $comment, object $row): array
    {
        $table = $this->prefix . self::types()[$type]['table'];
        $now = $this->now();
        // 4.6.1 (B46-05): Seiten kennen im Editor keinen Termin. Die Freigabe heißt dort wie „Veröffentlichen“ sofort.
        $immediate = $type === self::TYPE_PAGE;
        $statement = $this->db->execute(
            "UPDATE {$table} SET status = ?, published_at = " . ($immediate ? 'LEAST(COALESCE(published_at, ?), ?)' : 'COALESCE(published_at, ?)') . ', updated_at = ? WHERE id = ? AND status = ?',
            [ContentStatus::PUBLISHED, $now, ...($immediate ? [$now] : []), $now, $id, ContentStatus::PENDING]
        );
        if ($statement->rowCount() < 1) {
            return ['success' => false, 'error' => 'Der Inhalt wurde zwischenzeitlich geändert. Bitte neu laden.'];
        }

        $this->recordTransition($type, $id, ContentStatus::PENDING, ContentStatus::PUBLISHED, $userId, $comment);
        $this->runSaveHook($type, $id, ContentStatus::PUBLISHED);

        $publishedAt = strtotime((string) ($row->published_at ?? ''));

        return ['success' => true, 'message' => !$immediate && $publishedAt !== false && $publishedAt > ($this->clock)()
            ? 'Freigegeben – der Inhalt erscheint zum geplanten Termin.'
            : 'Freigegeben und veröffentlicht.'];
    }

    /**
     * Zurückgeben: `pending` → `draft`, Begründung ist Pflicht.
     *
     * @return array{success: bool, error?: string, message?: string}
     */
    public function returnToAuthor(string $type, int $id, int $userId, string $comment, ?callable $can = null): array
    {
        if (PublishGate::instance()->hasStages($type)) {
            return ApprovalRunService::getInstance()->returnToAuthor($type, $id, $userId, $comment);
        }
        $comment = self::cleanComment($comment);
        if ($comment === '') {
            return ['success' => false, 'error' => 'Bitte eine Begründung für die Rückgabe angeben.'];
        }
        $row = $this->loadContent($type, $id);
        if ($row === null) {
            return ['success' => false, 'error' => 'Der Inhalt existiert nicht mehr.'];
        }
        if ((string) ($row->status ?? '') !== ContentStatus::PENDING) {
            return ['success' => false, 'error' => 'Der Inhalt wartet nicht auf eine Prüfung.'];
        }
        if (!$this->canPublish($type, $userId, (int) ($row->author_id ?? 0), $can, $this->lastSubmitterId($type, $id))) {
            return ['success' => false, 'error' => 'Zurückgeben darf nur, wer den Inhalt auch freigeben dürfte.'];
        }
        if (!self::withinArea($type, $row, $userId)) {
            return ['success' => false, 'error' => RightsText::get('review.outside')];
        }

        return $this->endReview($type, $id, $userId, $comment);
    }

    /**
     * Eingereichten Inhalt wieder zum Entwurf machen.
     *
     * @internal Recht und Begründung hat der Aufrufer geprüft.
     * @return array{success: bool, error?: string, message?: string}
     */
    public function endReview(string $type, int $id, int $userId, string $comment): array
    {
        $table = $this->prefix . self::types()[$type]['table'];
        $statement = $this->db->execute(
            "UPDATE {$table} SET status = ?, updated_at = ? WHERE id = ? AND status = ?",
            [ContentStatus::DRAFT, $this->now(), $id, ContentStatus::PENDING]
        );
        if ($statement->rowCount() < 1) {
            return ['success' => false, 'error' => 'Der Inhalt wurde zwischenzeitlich geändert. Bitte neu laden.'];
        }

        $this->recordTransition($type, $id, ContentStatus::PENDING, ContentStatus::DRAFT, $userId, $comment);
        $this->runSaveHook($type, $id, ContentStatus::DRAFT);

        return ['success' => true, 'message' => 'Zurückgegeben – der Inhalt ist wieder ein Entwurf.'];
    }

    /**
     * Einreichen ohne Speichern (z. B. aus der Liste): `draft` → `pending`.
     *
     * @return array{success: bool, error?: string, message?: string}
     */
    public function submit(string $type, int $id, int $userId, string $comment = ''): array
    {
        $row = $this->loadContent($type, $id);
        if ($row === null) {
            return ['success' => false, 'error' => 'Der Inhalt existiert nicht mehr.'];
        }
        $from = (string) ($row->status ?? '');
        if ($from !== ContentStatus::DRAFT) {
            return ['success' => false, 'error' => 'Nur Entwürfe können zur Prüfung eingereicht werden.'];
        }
        $incomplete = $this->requiredFieldError($type, $id);
        if ($incomplete !== null) {
            return $incomplete;
        }
        $table = $this->prefix . self::types()[$type]['table'];
        $changed = $this->db->execute(
            "UPDATE {$table} SET status = ?, updated_at = ? WHERE id = ? AND status = ?",
            [ContentStatus::PENDING, $this->now(), $id, ContentStatus::DRAFT]
        )->rowCount();
        // FUN-410-11: Status inzwischen geändert (parallele Bearbeitung) → kein Verlauf, keine Benachrichtigung.
        if ($changed < 1) {
            return ['success' => false, 'error' => 'Der Status wurde inzwischen geändert. Bitte die Seite neu laden.'];
        }
        $this->recordTransition($type, $id, $from, ContentStatus::PENDING, $userId, $comment);

        return ['success' => true, 'message' => 'Zur Prüfung eingereicht.'];
    }

    /**
     * @return array{success: bool, error?: string, message?: string}
     */
    public function addComment(string $type, int $id, int $userId, string $comment): array
    {
        $comment = self::cleanComment($comment);
        if ($comment === '') {
            return ['success' => false, 'error' => 'Der Kommentar ist leer.'];
        }
        $row = $this->loadContent($type, $id);
        if ($row === null) {
            return ['success' => false, 'error' => 'Der Inhalt existiert nicht mehr.'];
        }
        $status = (string) ($row->status ?? '');
        $this->addEvent($type, $id, self::ACTION_COMMENT, $status, $status, $userId, $comment);

        return ['success' => true, 'message' => 'Kommentar gespeichert.'];
    }

    /**
     * Schritt einer Arbeitsfassung (4.5.0) im Verlauf festhalten; der Status des Inhalts bleibt gleich, deshalb ohne die Hooks oben.
     *
     * @param string $locale Sprachfassung; leer für Deutsch, Englisch und gemeinsame Angaben
     * @param array{title: string, edit_url: string, submitter_id: int, editors: list<int>, scope?: ReviewScope|null, deciders?: list<int>}|null $notice Angaben für die Mitteilung an die Beteiligten; null: keine
     */
    public function recordDraftEvent(string $type, int $id, string $action, int $userId, string $comment = '', string $locale = '', ?array $notice = null): void
    {
        if (!self::isSupportedType($type) || $id <= 0) {
            return;
        }
        $row = $this->loadContent($type, $id);
        $status = (string) ($row->status ?? '');
        $this->addEvent($type, $id, $action, $status, $status, $userId, $comment, $locale);
        if ($notice !== null) {
            $this->notify($action, $type, $id, $notice['title'], $userId, (int) ($row->author_id ?? 0), $notice['submitter_id'], $comment, ['locale' => $locale] + $notice, $notice['deciders'] ?? null);
        }
    }

    // ── Lesen ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Verlauf eines Inhalts, neueste zuerst.
     *
     * @param string $locale Sprachfassung; leer für Deutsch, Englisch und gemeinsame Angaben
     * @return list<array{action: string, from_status: string, to_status: string, user_id: int, user_name: string, comment: string, created_at: string}>
     */
    public function history(string $type, int $id, int $limit = 50, string $locale = ''): array
    {
        if (!self::isSupportedType($type) || $id <= 0) {
            return [];
        }
        try {
            $rows = $this->db->get_results(
                "SELECT e.action, e.from_status, e.to_status, e.user_id, e.comment, e.created_at,
                        COALESCE(NULLIF(u.display_name, ''), u.username, '') AS user_name
                 FROM {$this->prefix}content_workflow_events e
                 LEFT JOIN {$this->prefix}users u ON u.id = e.user_id
                 WHERE e.content_type = ? AND e.content_id = ? AND e.locale = ?
                 ORDER BY e.created_at DESC, e.id DESC
                 LIMIT " . max(1, min(200, $limit)),
                [$type, $id, $locale]
            ) ?: [];
        } catch (\Throwable $e) {
            $this->logWarning('Freigabe-Verlauf konnte nicht gelesen werden.', $e);

            return [];
        }

        return array_map(static fn (object $row): array => [
            'action' => (string) ($row->action ?? ''),
            'from_status' => (string) ($row->from_status ?? ''),
            'to_status' => (string) ($row->to_status ?? ''),
            'user_id' => (int) ($row->user_id ?? 0),
            'user_name' => (string) ($row->user_name ?? ''),
            'comment' => (string) ($row->comment ?? ''),
            'created_at' => (string) ($row->created_at ?? ''),
        ], $rows);
    }

    public static function actionLabel(string $action): string
    {
        return match ($action) {
            self::ACTION_SUBMITTED => 'Zur Prüfung eingereicht',
            self::ACTION_APPROVED => 'Freigegeben',
            self::ACTION_RETURNED => 'Zurückgegeben',
            self::ACTION_WITHDRAWN => 'Einreichung zurückgezogen',
            self::ACTION_COMMENT => 'Kommentar',
            self::ACTION_PREVIEW_CREATED => 'Vorschau-Link erstellt',
            self::ACTION_PREVIEW_REVOKED => 'Vorschau-Links widerrufen',
            self::ACTION_DRAFT_SUBMITTED, self::ACTION_DRAFT_APPROVED, self::ACTION_DRAFT_RETURNED, self::ACTION_DRAFT_WITHDRAWN => ContentDraftService::text('action.' . substr($action, 6)),
            self::ACTION_DRAFT_PUBLISHED => 'Arbeitsfassung veröffentlicht',
            self::ACTION_DRAFT_DISCARDED => 'Arbeitsfassung verworfen',
            self::ACTION_EDITED, self::ACTION_STAGE_APPROVED, self::ACTION_RESTARTED, self::ACTION_EMERGENCY => ApprovalStages::text('action_' . $action),
            default => $action,
        };
    }

    /**
     * Wartende Inhalte aller Typen, älteste Einreichung zuerst. Mit $reviewerId nur solche, die dieses Konto
     * freigeben dürfte (Einstellung „zweite Person“: keine eigenen und keine selbst eingereichten). Seit 4.5.0 stehen auch eingereichte
     * Arbeitsfassungen veröffentlichter Inhalte darin, erkennbar an `draft` und `locale`; sie gibt nie frei, wer daran beteiligt war.
     *
     * @param callable(string): bool|null $can
     * @return list<array{type: string, id: int, title: string, author_id: int, author_name: string, submitted_at: string, submitted_by: int, edit_url: string, draft: bool, locale: string}>
     */
    public function pendingItems(int $limit = 10, int $reviewerId = 0, ?callable $can = null, string $onlyType = ''): array
    {
        $items = [];
        $actor = self::reviewActor($reviewerId, $can);
        foreach (array_keys(self::types()) as $type) {
            if ($onlyType !== '' && $onlyType !== $type) {
                continue;
            }
            if ($reviewerId > 0 && PublishGate::instance()->hasStages($type)) {
                array_push($items, ...$this->stagedItems($type, $reviewerId));
                continue;
            }
            foreach ($this->pendingRows($type, $actor)['rows'] as $item) {
                if ($reviewerId > 0 && !$this->canPublish($type, $reviewerId, $item['author_id'], $can, $item['submitted_by'])) {
                    continue;
                }
                $items[] = $item + ['draft' => false, 'locale' => ''];
            }
            array_push($items, ...$this->pendingDraftsOf($type, $reviewerId, $can, $actor));
        }
        usort($items, static fn (array $a, array $b): int => strcmp($a['submitted_at'], $b['submitted_at']));

        return array_slice($items, 0, max(1, $limit));
    }

    /**
     * Anzahl wartender Inhalte, die $reviewerId freigeben dürfte (0 = alle).
     *
     * Audit 4.3.6 (PERF-08): ohne Obergrenze (vorher höchstens 500 über pendingItems()); solange je Typ weniger als
     * PENDING_ROW_LIMIT Einträge warten, zählt die Methode die schon gelesenen Zeilen, sonst per COUNT in der Datenbank.
     *
     * @param callable(string): bool|null $can
     */
    public function pendingCount(int $reviewerId = 0, ?callable $can = null, string $onlyType = ''): int
    {
        if ($reviewerId > 0 && $can === null) {
            $auth = Auth::instance();
            $can = static fn (string $capability): bool => $auth->hasCapability($capability);
        }
        $total = 0;
        $actor = self::reviewActor($reviewerId, $can);
        foreach (self::types() as $type => ['table' => $table]) {
            if ($onlyType !== '' && $onlyType !== $type) {
                continue;
            }
            if ($reviewerId > 0 && PublishGate::instance()->hasStages($type)) {
                // Eine Stufe entscheidet auch, wer nicht veröffentlichen darf.
                $total += count($this->stagedItems($type, $reviewerId));
                continue;
            }
            if ($reviewerId > 0 && !self::canPublishWith($type, $reviewerId, 0, $can, false)) {
                continue;
            }
            $restricted = $actor !== null && ContentRights::restricts($actor, $type);
            $total += $restricted ? count($this->pendingDraftsOf($type, $reviewerId, $can, $actor)) : $this->pendingDraftCounts($reviewerId)[$type] ?? 0;
            $pending = $this->pendingRows($type, $actor);
            if ($pending['complete']) {
                foreach ($pending['rows'] as $item) {
                    if ($reviewerId <= 0 || $this->canPublish($type, $reviewerId, $item['author_id'], $can, $item['submitted_by'])) {
                        $total++;
                    }
                }
                continue;
            }
            $total += $this->countPendingInDatabase($type, $table, $reviewerId > 0 && $this->isSecondPersonRequired() ? $reviewerId : 0, $restricted ? self::reviewCondition($actor, $type) : null);
        }

        return $total;
    }

    /**
     * Das prüfende Konto, wenn es auf der Website Bereichsregeln gibt (4.6.1).
     *
     * @param callable(string): bool|null $can
     */
    private static function reviewActor(int $reviewerId, ?callable $can): ?RightsActor
    {
        return $reviewerId > 0 && RuleFlags::hasAreaRules()
            ? RightsActor::forUser($reviewerId, $can !== null ? $can(...) : static fn (string $right): bool => Auth::instance()->hasCapability($right)) : null;
    }

    /**
     * Inhalte, die das Konto nach seinen Bereichsregeln freigeben dürfte; dieselbe Frage wie ReviewScope, als SQL.
     *
     * @return array{string, list<int>}
     */
    private static function reviewCondition(RightsActor $actor, string $type): array
    {
        $publish = RightsScope::forType($actor, ContentRights::PUBLISH, $type, 'c', ContentRights::MAIN_LOCALE);
        $edit = RightsScope::forType($actor, ContentRights::EDIT, $type, 'c');

        return ["{$publish->sql} AND {$edit->sql}", [...$publish->params, ...$edit->params]];
    }

    /**
     * Was bei einem Typ mit Freigabestufen auf dieses Konto wartet (4.5.1).
     *
     * @return list<array<string, mixed>>
     */
    private function stagedItems(string $type, int $reviewerId): array
    {
        $memo = $this->staged[$type][$reviewerId] ?? null;
        if ($memo === null || time() - $memo['at'] > self::PENDING_MEMO_SECONDS) {
            $waiting = array_map(static fn (array $item): array => $item + ['draft' => false, 'locale' => '', 'involved' => self::involvedIn($item)], $this->pendingRows($type)['rows']);
            $drafts = array_values(array_filter($this->pendingDrafts(), static fn (array $item): bool => $item['type'] === $type));
            try {
                $items = ApprovalInbox::getInstance()->waitingFor($type, $reviewerId, [...$waiting, ...$drafts]);
            } catch (\Throwable $e) {
                $this->logWarning('Offene Freigabestufen konnten nicht gelesen werden.', $e);
                $items = [];
            }
            $this->staged[$type][$reviewerId] = $memo = ['items' => $items, 'at' => time()];
        }

        return $memo['items'];
    }

    /** @param array{author_id: int, submitted_by: int} $item @return list<int> */
    private static function involvedIn(array $item): array
    {
        return array_values(array_filter([$item['author_id'], $item['submitted_by']]));
    }

    /**
     * Eingereichte Arbeitsfassungen eines Typs, die $reviewerId freigeben dürfte (0 = alle).
     *
     * @param callable(string): bool|null $can
     * @param RightsActor|null $actor aus `reviewActor()`
     * @return list<array<string, mixed>>
     */
    private function pendingDraftsOf(string $type, int $reviewerId, ?callable $can, ?RightsActor $actor = null): array
    {
        $items = array_filter($this->pendingDrafts(), static fn (array $item): bool => $item['type'] === $type && !in_array($reviewerId, $item['involved'], true));
        if ($items === [] || ($reviewerId > 0 && !self::canPublishWith($type, $reviewerId, 0, $can ?? static fn (string $capability): bool => Auth::instance()->hasCapability($capability), false))) {
            return [];
        }
        if ($actor !== null && ContentRights::restricts($actor, $type)) {
            $scopes = ReviewScope::many($items);
            $items = array_filter($items, static fn (array $item, int $name): bool => ($item['locale'] === '' || $actor->can('manage_translations'))
                && ContentRights::decide($actor, ContentRights::EDIT, ReviewScope::subject($item))->allowed && $scopes[$name]->allows($actor), ARRAY_FILTER_USE_BOTH);
        }

        return array_map(static fn (array $item): array => array_diff_key($item, ['involved' => 1]), array_values($items));
    }

    /** Typ einer Arbeitsfassung; eigene Inhaltstypen teilen sich eine Tabelle. */
    private static function draftType(string $entityType, int $contentTypeId): string
    {
        return $entityType !== 'content_entry' ? $entityType
            : (string) array_find_key(self::$registeredTypes, static fn (array $config): bool => $config['table'] === 'content_entries' && $config['scope'] === 'content_type_id = ' . $contentTypeId);
    }

    /**
     * Anzahl eingereichter Arbeitsfassungen je Typ, an denen $reviewerId nicht beteiligt ist (0 = alle).
     *
     * @return array<string, int>
     */
    private function pendingDraftCounts(int $reviewerId): array
    {
        $now = time();
        $memo = $this->pendingDraftCounts[$reviewerId] ?? null;
        if ($memo !== null && $now - $memo['at'] <= self::PENDING_MEMO_SECONDS) {
            return $memo['counts'];
        }
        if (($this->pendingDrafts['complete'] ?? false) && $now - $this->pendingDrafts['at'] <= self::PENDING_MEMO_SECONDS) {
            // Das Widget im Dashboard hat schon alle gelesen.
            return array_count_values(array_column(array_filter($this->pendingDrafts['items'], static fn (array $item): bool => !in_array($reviewerId, $item['involved'], true)), 'type'));
        }
        $counts = [];
        try {
            foreach (ContentDraftRepository::available($this->db) ? (new ContentDraftRepository($this->db))->pendingCounts($reviewerId) : [] as $row) {
                $counts[self::draftType($row['entity_type'], $row['content_type_id'])] = $row['count'];
            }
        } catch (\Throwable $e) {
            $this->logWarning('Eingereichte Arbeitsfassungen konnten nicht gezählt werden.', $e);
        }
        $this->pendingDraftCounts[$reviewerId] = ['counts' => $counts, 'at' => $now];

        return $counts;
    }

    /**
     * Eingereichte Arbeitsfassungen aller Typen in einer Abfrage; eigene Inhaltstypen teilen sich eine Tabelle.
     *
     * @return list<array<string, mixed>>
     */
    private function pendingDrafts(): array
    {
        $now = time();
        if ($this->pendingDrafts !== null && $now - $this->pendingDrafts['at'] <= self::PENDING_MEMO_SECONDS) {
            return $this->pendingDrafts['items'];
        }
        $items = [];
        $complete = true;
        try {
            $rows = ContentDraftRepository::available($this->db) ? (new ContentDraftRepository($this->db))->pending(self::PENDING_DRAFT_LIMIT) : [];
            $complete = count($rows) < self::PENDING_DRAFT_LIMIT;
            foreach ($rows as $row) {
                $type = self::draftType($row['entity_type'], $row['content_type_id']);
                if (!isset(self::types()[$type])) {
                    continue;
                }
                $items[] = [
                    'type' => $type,
                    'id' => $row['entity_id'],
                    'title' => $row['title'],
                    'author_id' => $row['author_id'],
                    'category_id' => $row['category_id'],
                    'author_name' => $row['author_name'],
                    'submitted_at' => $row['submitted_at'],
                    'submitted_by' => $row['submitted_by'],
                    'edit_url' => $row['locale'] === '' ? self::editUrl($type, $row['entity_id'])
                        : '/admin/translations?' . http_build_query(['action' => 'edit', 'type' => $row['entity_type'], 'id' => $row['entity_id'], 'locale' => $row['locale']]),
                    'draft' => true,
                    'locale' => $row['locale'],
                    'involved' => array_values(array_filter([$row['author_id'], $row['submitted_by'], $row['created_by'], ...$row['editors']])),
                ];
            }
        } catch (\Throwable $e) {
            $this->logWarning('Eingereichte Arbeitsfassungen konnten nicht gelesen werden.', $e);
        }
        $this->pendingDrafts = ['items' => $items, 'complete' => $complete, 'at' => $now];

        return $items;
    }

    /**
     * Wartende Zeilen eines Typs, älteste Änderung zuerst (höchstens PENDING_ROW_LIMIT), mit letzter Einreichung.
     *
     * @param RightsActor|null $actor aus `reviewActor()`: nur, was es nach seinen Bereichsregeln freigeben dürfte
     * @return array{rows: list<array{type: string, id: int, title: string, author_id: int, category_id: int, author_name: string, submitted_at: string, submitted_by: int, edit_url: string}>, complete: bool, at: int}
     */
    private function pendingRows(string $type, ?RightsActor $actor = null): array
    {
        $now = time();
        // Je Konto getrennt gemerkt, wenn es für einen der gemeinsam gelesenen Typen Regeln gibt.
        $types = isset(self::CORE_TYPES[$type]) ? array_keys(self::CORE_TYPES) : [$type];
        $actor = $actor !== null && array_any($types, static fn (string $name): bool => ContentRights::restricts($actor, $name)) ? $actor : null;
        $suffix = $actor !== null ? '|' . $actor->userId : '';
        $memo = $this->pendingMemo[$type . $suffix] ?? null;
        if ($memo !== null && $now - $memo['at'] <= self::PENDING_MEMO_SECONDS) {
            return $memo;
        }
        // Beiträge und Seiten zählt das Menü auf jeder Seite der Verwaltung, deshalb beide in einer Abfrage (4.5.0).
        $params = [];
        $parts = [];
        foreach ($types as $name) {
            [$area, $values] = $actor !== null && ContentRights::restricts($actor, $name) ? self::reviewCondition($actor, $name) : ['', []];
            $parts[$name] = $area !== '' ? ' AND ' . $area : '';
            array_push($params, ContentStatus::PENDING, ...$values);
        }
        try {
            $found = $this->db->get_results(implode(' UNION ALL ', array_map(fn (string $name): string => "SELECT * FROM (
                 SELECT '{$name}' AS content_type, c.id, c.title, c.author_id, " . (RuleFlags::hasAreaRules() && RightsSubject::hasCategories($name) ? 'c.category_id' : '0 AS category_id') . ", c.updated_at,
                        COALESCE(NULLIF(u.display_name, ''), u.username, '') AS author_name
                 FROM {$this->prefix}" . self::types()[$name]['table'] . " c
                 LEFT JOIN {$this->prefix}users u ON u.id = c.author_id
                 WHERE c.status = ?" . $parts[$name] . self::scope($name) . "
                 ORDER BY c.updated_at ASC
                 LIMIT " . self::PENDING_ROW_LIMIT . ") pending", $types)), $params) ?: [];
        } catch (\Throwable $e) {
            $this->logWarning('Wartende Inhalte konnten nicht gelesen werden.', $e);

            return ['rows' => [], 'complete' => true, 'at' => $now];
        }
        foreach ($types as $name) {
            $this->pendingMemo[$name . $suffix] = $this->pendingMemoOf($name, array_values(array_filter($found, static fn (object $row): bool => $row->content_type === $name)), $now);
        }

        return $this->pendingMemo[$type . $suffix];
    }

    /**
     * @param list<object> $rows
     * @return array{rows: list<array<string, mixed>>, complete: bool, at: int}
     */
    private function pendingMemoOf(string $type, array $rows, int $now): array
    {
        // Release-Prüfung 4.1.0 (PERF, db:3): letzte Einreichungen aller wartenden Inhalte in einer Abfrage
        // statt einer Abfrage je Inhalt (Admin-Badges laufen bei jedem Admin-Aufruf).
        $submissions = $this->lastSubmissions($type, array_map(static fn (object $row): int => (int) ($row->id ?? 0), $rows));
        $items = [];
        foreach ($rows as $row) {
            $id = (int) ($row->id ?? 0);
            $submission = $submissions[$id] ?? ['user_id' => 0, 'created_at' => ''];
            $items[] = [
                'type' => $type,
                'id' => $id,
                'title' => (string) ($row->title ?? ''),
                'author_id' => (int) ($row->author_id ?? 0),
                'category_id' => (int) ($row->category_id ?? 0),
                'author_name' => (string) ($row->author_name ?? ''),
                'submitted_at' => $submission['created_at'] !== '' ? $submission['created_at'] : (string) ($row->updated_at ?? ''),
                'submitted_by' => $submission['user_id'],
                'edit_url' => self::editUrl($type, $id),
            ];
        }

        return ['rows' => $items, 'complete' => count($rows) < self::PENDING_ROW_LIMIT, 'at' => $now];
    }

    /**
     * Wartende Inhalte eines Typs in der Datenbank zählen; mit $excludeReviewerId (Einstellung „zweite Person“) ohne eigene
     * und ohne zuletzt selbst eingereichte Inhalte (dieselbe Regel wie canPublishWith()).
     *
     * @param array{string, list<int>}|null $area aus `reviewCondition()`
     */
    private function countPendingInDatabase(string $type, string $table, int $excludeReviewerId, ?array $area = null): int
    {
        [$condition, $values] = $area !== null ? [' AND ' . $area[0], $area[1]] : ['', []];
        try {
            if ($excludeReviewerId <= 0) {
                return (int) ($this->db->get_var(
                    "SELECT COUNT(*) FROM {$this->prefix}{$table} c WHERE c.status = ?{$condition}" . self::scope($type),
                    [ContentStatus::PENDING, ...$values]
                ) ?? 0);
            }

            // Konto-ID als Ganzzahl in der Anweisung: als Platzhalter-Text verglichen manche Treiber sie nicht numerisch.
            $reviewer = (int) $excludeReviewerId;

            return (int) ($this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}{$table} c
                 WHERE c.status = ? AND COALESCE(c.author_id, 0) <> {$reviewer}
                   AND COALESCE((SELECT e.user_id FROM {$this->prefix}content_workflow_events e
                                 WHERE e.content_type = ? AND e.action = ? AND e.content_id = c.id AND e.locale = ''
                                 ORDER BY e.created_at DESC, e.id DESC LIMIT 1), 0) <> {$reviewer}{$condition}" . self::scope($type),
                [ContentStatus::PENDING, $type, self::ACTION_SUBMITTED, ...$values]
            ) ?? 0);
        } catch (\Throwable $e) {
            $this->logWarning('Wartende Inhalte konnten nicht gezählt werden.', $e);

            return 0;
        }
    }

    /** Verwirft die gemerkten wartenden Inhalte (nach Statuswechseln außerhalb dieses Dienstes). */
    public function forgetPending(): void
    {
        $this->pendingMemo = [];
        $this->pendingDrafts = null;
        $this->pendingDraftCounts = [];
        $this->staged = [];
    }

    // ── Vorschau-Links ──────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param bool $draft Der Link zeigt die Arbeitsfassung (4.5.0) und endet mit ihr; sonst immer den gespeicherten Inhalt
     * @param string $locale Sprache der Arbeitsfassung
     * @param int $ttl Gültigkeit in Sekunden, höchstens die übliche
     * @return array{success: bool, error?: string, token?: string, url?: string, expires_at?: string}
     */
    public function createPreviewLink(string $type, int $id, int $userId, bool $draft = false, string $locale = '', int $ttl = self::PREVIEW_TTL_SECONDS): array
    {
        $row = $this->loadContent($type, $id);
        if ($row === null || (string) ($row->status ?? '') === ContentStatus::TRASH) {
            return ['success' => false, 'error' => 'Für diesen Inhalt kann kein Vorschau-Link erstellt werden.'];
        }
        $now = ($this->clock)();
        // FUN-410-12: Bereits öffentliche Inhalte brauchen keinen Vorschau-Link (REVIEW.md); geplante schon.
        $publishedAt = (string) ($row->published_at ?? '');
        if (!$draft && (string) ($row->status ?? '') === ContentStatus::PUBLISHED && ($publishedAt === '' || strtotime($publishedAt) <= $now)) {
            return ['success' => false, 'error' => 'Der Inhalt ist bereits öffentlich – ein Vorschau-Link ist nicht nötig.'];
        }
        $token = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', $now + max(1, min(self::PREVIEW_TTL_SECONDS, $ttl)));
        try {
            // Die beiden Spalten gibt es erst mit dem Datenbank-Update; ein gewöhnlicher Link braucht sie nicht.
            $this->db->execute(
                "INSERT INTO {$this->prefix}content_preview_links (content_type, content_id, token_hash, expires_at, created_by, created_at" . ($draft ? ', draft, locale' : '') . ')
                 VALUES (?, ?, ?, ?, ?, ?' . ($draft ? ', 1, ?' : '') . ')',
                [$type, $id, self::hashPreviewToken($token), $expiresAt, $userId > 0 ? $userId : null, date('Y-m-d H:i:s', $now), ...($draft ? [$locale] : [])]
            );
        } catch (\Throwable $e) {
            if (!$draft) {
                throw $e;
            }
            $this->logWarning('Vorschau-Link der Arbeitsfassung konnte nicht erstellt werden.', $e);

            return ['success' => false, 'error' => ContentDraftService::text('preview_failed')];
        }
        // Die eigene Vorschau aus dem Editor gibt niemand weiter; im Verlauf stünde sie nur im Weg.
        if ($ttl === self::PREVIEW_TTL_SECONDS) {
            $status = (string) ($row->status ?? '');
            $this->addEvent($type, $id, self::ACTION_PREVIEW_CREATED, $status, $status, $userId, 'gültig bis ' . $expiresAt, $draft && LocaleRegistry::isTableLocale($locale) ? $locale : '');
        }

        return ['success' => true, 'token' => $token, 'url' => self::previewPath($token, $draft ? $locale : ''), 'expires_at' => $expiresAt];
    }

    public static function previewPath(string $token, string $locale = ''): string
    {
        $base = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
        $path = '/preview/' . $token;

        return $base . ($locale !== '' ? ContentLocalizationService::getInstance()->buildLocalizedPath($path, $locale) : $path);
    }

    /**
     * Gültiger Token → Inhalt; abgelaufen, widerrufen, unbekannt oder Inhalt im Papierkorb → null.
     *
     * @return array{type: string, id: int, draft?: true, locale?: string}|null `draft` und `locale` nur bei einem Link auf die Arbeitsfassung
     */
    public function resolvePreviewToken(string $token): ?array
    {
        if (!self::isWellFormedPreviewToken($token)) {
            return null;
        }
        try {
            $link = $this->db->get_row(
                "SELECT * FROM {$this->prefix}content_preview_links WHERE token_hash = ? AND expires_at > ? LIMIT 1",
                [self::hashPreviewToken($token), $this->now()]
            );
        } catch (\Throwable $e) {
            $this->logWarning('Vorschau-Link konnte nicht geprüft werden.', $e);

            return null;
        }
        if ($link === null) {
            return null;
        }
        $type = (string) ($link->content_type ?? '');
        $id = (int) ($link->content_id ?? 0);
        $row = $this->loadContent($type, $id);
        if ($row === null || (string) ($row->status ?? '') === ContentStatus::TRASH) {
            return null;
        }

        return ['type' => $type, 'id' => $id] + ((int) ($link->draft ?? 0) === 1 ? ['draft' => true, 'locale' => (string) ($link->locale ?? '')] : []);
    }

    /** Bedingung für die Links der Arbeitsfassung einer Sprache; Deutsch und Englisch stehen zusammen in einer. */
    private static function draftLinks(string $locale): string
    {
        return ' AND draft = 1 AND locale ' . (LocaleRegistry::isTableLocale($locale) ? '= ?' : "IN ('', 'de', 'en', ?)");
    }

    /** Links der Arbeitsfassung entfernen: Sie ist veröffentlicht oder verworfen. */
    public function deleteDraftLinks(string $type, int $id, string $locale = ''): int
    {
        try {
            return $this->db->execute("DELETE FROM {$this->prefix}content_preview_links WHERE content_type = ? AND content_id = ?" . self::draftLinks($locale), [$type, $id, $locale])->rowCount();
        } catch (\Throwable) {
            // Ohne die Spalten gibt es keine solchen Links.
            return 0;
        }
    }

    /**
     * Aktive Vorschau-Links eines Inhalts (ohne Token – der ist nur beim Erstellen bekannt).
     *
     * @param string|null $draftLocale nur die Links der Arbeitsfassung in dieser Sprache
     * @return list<array{id: int, expires_at: string, created_at: string, created_by_name: string}>
     */
    public function activePreviewLinks(string $type, int $id, ?string $draftLocale = null): array
    {
        if (!self::isSupportedType($type) || $id <= 0) {
            return [];
        }
        try {
            $rows = $this->db->get_results(
                "SELECT l.id, l.expires_at, l.created_at, COALESCE(NULLIF(u.display_name, ''), u.username, '') AS created_by_name
                 FROM {$this->prefix}content_preview_links l
                 LEFT JOIN {$this->prefix}users u ON u.id = l.created_by
                 WHERE l.content_type = ? AND l.content_id = ? AND l.expires_at > ?" . ($draftLocale !== null ? self::draftLinks($draftLocale) : '') . '
                 ORDER BY l.created_at DESC',
                [$type, $id, $this->now(), ...($draftLocale !== null ? [$draftLocale] : [])]
            ) ?: [];
        } catch (\Throwable $e) {
            $this->logWarning('Vorschau-Links konnten nicht gelesen werden.', $e);

            return [];
        }
        // Die Vorschau aus dem Editor gilt nur Minuten und gehört nicht in die Liste weitergegebener Links.
        $rows = array_values(array_filter($rows, static fn (object $row): bool => strtotime((string) $row->expires_at) - strtotime((string) $row->created_at) > 86400));

        return array_map(static fn (object $row): array => [
            'id' => (int) ($row->id ?? 0),
            'expires_at' => (string) ($row->expires_at ?? ''),
            'created_at' => (string) ($row->created_at ?? ''),
            'created_by_name' => (string) ($row->created_by_name ?? ''),
        ], $rows);
    }

    /**
     * Widerruft alle Vorschau-Links eines Inhalts; gibt die Zahl der widerrufenen Links zurück.
     *
     * @param string|null $draftLocale nur die Links der Arbeitsfassung in dieser Sprache
     */
    public function revokePreviewLinks(string $type, int $id, int $userId, ?string $draftLocale = null): int
    {
        if (!self::isSupportedType($type) || $id <= 0) {
            return 0;
        }
        $count = $draftLocale !== null ? $this->deleteDraftLinks($type, $id, $draftLocale) : $this->db->execute(
            "DELETE FROM {$this->prefix}content_preview_links WHERE content_type = ? AND content_id = ?",
            [$type, $id]
        )->rowCount();
        if ($count > 0) {
            $row = $this->loadContent($type, $id);
            $status = (string) ($row->status ?? '');
            $this->addEvent($type, $id, self::ACTION_PREVIEW_REVOKED, $status, $status, $userId, (string) $count, $draftLocale !== null && LocaleRegistry::isTableLocale($draftLocale) ? $draftLocale : '');
        }

        return $count;
    }

    /** Abgelaufene Vorschau-Links entfernen (Cron). */
    public function purgeExpiredPreviewLinks(): int
    {
        try {
            return $this->db->execute(
                "DELETE FROM {$this->prefix}content_preview_links WHERE expires_at <= ?",
                [$this->now()]
            )->rowCount();
        } catch (\Throwable $e) {
            $this->logWarning('Abgelaufene Vorschau-Links konnten nicht entfernt werden.', $e);

            return 0;
        }
    }

    // ── Rechte-Migration ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Update-Schritt v26: `posts.publish` und `pages.publish` werden ab 4.1.0 geprüft. Damit Rollen, die heute
     * veröffentlichen können, das auch weiter dürfen, erhalten sie das Recht – nur dort, wo die Rolle dazu noch
     * keinen gespeicherten Eintrag hat (ein bewusst entzogenes Recht bleibt entzogen).
     *
     * @return list<array{0: string, 1: string}> die neu vergebenen [Rolle, Capability]
     */
    public static function migrateCapabilities(Database $db): array
    {
        $grants = [['editor', 'posts.publish'], ['editor', 'pages.publish'], ['author', 'posts.publish']];
        $table = $db->getPrefix() . 'role_permissions';
        $granted = [];
        foreach ($grants as [$role, $capability]) {
            $existing = $db->get_var("SELECT COUNT(*) FROM {$table} WHERE role = ? AND capability = ?", [$role, $capability]);
            if ((int) $existing > 0) {
                continue;
            }
            $db->execute("INSERT INTO {$table} (role, capability, granted) VALUES (?, ?, 1)", [$role, $capability]);
            $granted[] = [$role, $capability];
        }

        return $granted;
    }

    // ── Intern ──────────────────────────────────────────────────────────────────────────────────────────────────

    private function loadContent(string $type, int $id): ?object
    {
        if (!self::isSupportedType($type) || $id <= 0) {
            return null;
        }
        try {
            return $this->db->get_row(
                "SELECT id, title, status, author_id, published_at FROM {$this->prefix}" . self::types()[$type]['table'] . ' WHERE id = ?' . self::scope($type) . ' LIMIT 1',
                [$id]
            );
        } catch (\Throwable $e) {
            $this->logWarning('Inhalt konnte nicht geladen werden.', $e);

            return null;
        }
    }

    /**
     * @param list<int> $ids
     * @return list<object>
     */
    private function loadContentRows(string $type, array $ids, string $columns = ''): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        if (!self::isSupportedType($type) || $ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        return $this->db->get_results(
            "SELECT id, status, author_id{$columns} FROM {$this->prefix}" . self::types()[$type]['table'] . " WHERE id IN ({$placeholders})" . self::scope($type),
            $ids
        ) ?: [];
    }

    /**
     * @return array{user_id: int, created_at: string}
     */
    private function lastSubmission(string $type, int $id, string $locale = ''): array
    {
        try {
            $row = $this->db->get_row(
                "SELECT user_id, created_at FROM {$this->prefix}content_workflow_events
                 WHERE content_type = ? AND content_id = ? AND action = ? AND locale = ?
                 ORDER BY created_at DESC, id DESC LIMIT 1",
                [$type, $id, self::ACTION_SUBMITTED, $locale]
            );
        } catch (\Throwable) {
            $row = null;
        }

        return ['user_id' => (int) ($row->user_id ?? 0), 'created_at' => (string) ($row->created_at ?? '')];
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, db:3): letzte Einreichung je Inhalt für viele Inhalte eines Typs, gleiche
     * Reihenfolge wie lastSubmission() (neueste zuerst, bei Gleichstand höchste ID). Fehlende Inhalte fehlen im
     * Ergebnis; bei einem Datenbankfehler ist das Ergebnis leer.
     *
     * @param list<int> $ids
     * @return array<int, array{user_id: int, created_at: string}>
     */
    private function lastSubmissions(string $type, array $ids, string $locale = ''): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        try {
            $rows = $this->db->get_results(
                "SELECT content_id, user_id, created_at FROM {$this->prefix}content_workflow_events
                 WHERE content_type = ? AND action = ? AND locale = ? AND content_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                 ORDER BY created_at DESC, id DESC",
                array_merge([$type, self::ACTION_SUBMITTED, $locale], $ids)
            ) ?: [];
        } catch (\Throwable) {
            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $contentId = (int) ($row->content_id ?? 0);
            if ($contentId > 0 && !isset($result[$contentId])) {
                $result[$contentId] = ['user_id' => (int) ($row->user_id ?? 0), 'created_at' => (string) ($row->created_at ?? '')];
            }
        }

        return $result;
    }

    /** @internal Letzte Einreichung des Inhalts selbst (4.5.1). @return array{user_id: int, created_at: string} */
    public function submission(string $type, int $id): array
    {
        return $this->lastSubmission($type, $id);
    }

    /** Wer hat den Inhalt zuletzt zur Prüfung eingereicht? 0 = nie eingereicht. */
    public function lastSubmitterId(string $type, int $id): int
    {
        return $this->lastSubmission($type, $id)['user_id'];
    }

    private function addEvent(string $type, int $id, string $action, string $from, string $to, int $userId, string $comment, string $locale = ''): void
    {
        $this->forgetPending();
        try {
            $this->db->execute(
                "INSERT INTO {$this->prefix}content_workflow_events
                 (content_type, content_id, locale, action, from_status, to_status, user_id, comment, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$type, $id, $locale, $action, $from !== '' ? $from : null, $to !== '' ? $to : null, $userId > 0 ? $userId : null, self::cleanComment($comment) ?: null, $this->now()]
            );
        } catch (\Throwable $e) {
            $this->logWarning('Freigabe-Schritt konnte nicht gespeichert werden.', $e);
        }
    }

    /**
     * @param array{locale: string, edit_url: string, editors: list<int>, scope?: ReviewScope|null}|null $draft Angaben zur Arbeitsfassung, wenn der Schritt ihr gilt
     * @param list<int>|null $deciders Empfänger statt aller mit Freigaberecht, bei Freigabestufen die der laufenden (4.5.1)
     */
    private function notify(string $action, string $type, int $id, string $title, int $actorId, int $authorId, int $submitterId, string $comment, ?array $draft = null, ?array $deciders = null): void
    {
        $action = $draft !== null ? substr($action, 6) : $action;
        if (!in_array($action, [self::ACTION_SUBMITTED, self::ACTION_APPROVED, self::ACTION_RETURNED, self::ACTION_WITHDRAWN], true)) {
            return;
        }
        try {
            $users = $this->db->get_results(
                "SELECT id, role, email, display_name, username FROM {$this->prefix}users WHERE status = 'active'"
            ) ?: [];
            $scope = $draft['scope'] ?? null;
            if ($scope === null && RuleFlags::hasAreaRules() && in_array($action, [self::ACTION_SUBMITTED, self::ACTION_WITHDRAWN], true)) {
                $subject = RightsSubject::load($type, $id);
                $scope = $subject !== null ? ReviewScope::content($subject, $draft['locale'] ?? '') : null;
            }
            $ids = self::recipientIds($action, $type, $users, $this->roleCan, $actorId, $authorId, $submitterId, $scope);
            // Mitbearbeiter dürfen die Fassung nicht freigeben; eine Bitte um Prüfung ginge ins Leere.
            $review = $draft !== null && in_array($action, [self::ACTION_SUBMITTED, self::ACTION_WITHDRAWN], true);
            $ids = $review ? array_values(array_diff($ids, $draft['editors'])) : $ids;
            if ($review && $ids === []) {
                // Freigeben könnten nur Beteiligte: Wer das Recht hat, veröffentlicht die Änderung dann selbst und muss davon wissen.
                $ids = array_values(array_diff(self::recipientIds($action, $type, $users, $this->roleCan, $actorId, 0, 0, $scope), [$actorId]));
            }
            $ids = $deciders !== null ? array_values(array_diff($deciders, [$actorId])) : $ids;
            if ($ids === []) {
                return;
            }
            $recipients = array_values(array_filter($users, static fn (object $user): bool => in_array((int) ($user->id ?? 0), $ids, true)));
            $label = self::typeLabel($type);
            $title = $title !== '' ? $title : '#' . $id;
            $subject = match ($action) {
                self::ACTION_SUBMITTED => sprintf('Zur Prüfung: %s „%s“', $label, $title),
                self::ACTION_APPROVED => sprintf('Freigegeben: %s „%s“', $label, $title),
                self::ACTION_WITHDRAWN => sprintf('Zurückgezogen: %s „%s“', $label, $title),
                default => sprintf('Zurückgegeben: %s „%s“', $label, $title),
            };
            $message = match ($action) {
                self::ACTION_SUBMITTED => sprintf('%s „%s“ wartet auf eine Prüfung.', $label, $title),
                self::ACTION_APPROVED => sprintf('%s „%s“ wurde freigegeben.', $label, $title),
                self::ACTION_WITHDRAWN => sprintf('%s „%s“ wurde zurückgezogen und wartet nicht mehr auf eine Prüfung.', $label, $title),
                default => sprintf('%s „%s“ wurde zur Überarbeitung zurückgegeben.', $label, $title),
            };
            if ($draft !== null) {
                $label .= $draft['locale'] !== '' ? ' (' . LocaleRegistry::label($draft['locale']) . ')' : '';
                $subject = ContentDraftService::text('notify.' . $action . '_subject', $label, $title);
                $message = ContentDraftService::text('notify.' . $action, $label, $title);
            }
            $comment = self::cleanComment($comment);
            if ($comment !== '') {
                $message .= "\n\nKommentar: " . $comment;
            }
            ($this->notifier)($recipients, $subject, $message, $draft['edit_url'] ?? self::editUrl($type, $id));
        } catch (\Throwable $e) {
            $this->logWarning('Benachrichtigung zum Freigabe-Ablauf fehlgeschlagen.', $e);
        }
    }

    /**
     * Mitteilung und Mail zu einem Schritt der mehrstufigen Freigabe (4.5.1). Nur Titel, Stand und Link, nie Inhalte.
     *
     * @internal
     * @param list<int> $userIds
     */
    public function sendNotice(array $userIds, string $subject, string $message, string $url): void
    {
        if ($userIds === []) {
            return;
        }
        try {
            $recipients = $this->db->get_results(
                "SELECT id, role, email, display_name, username FROM {$this->prefix}users WHERE status = 'active' AND id IN (" . implode(',', array_map(intval(...), $userIds)) . ')'
            ) ?: [];
            if ($recipients !== []) {
                ($this->notifier)($recipients, $subject, $message, $url);
            }
        } catch (\Throwable $e) {
            $this->logWarning('Benachrichtigung zum Freigabe-Ablauf fehlgeschlagen.', $e);
        }
    }

    /**
     * Gibt es ein aktives Konto mit Freigaberecht außer den genannten?
     *
     * @param list<int> $involved
     * @param ReviewScope|null $scope Bereich des Inhalts (4.6.1)
     */
    public function hasReviewer(string $type, array $involved, ?ReviewScope $scope = null): bool
    {
        $users = $this->db->get_results("SELECT id, role FROM {$this->prefix}users WHERE status = 'active'") ?: [];

        return array_diff(self::recipientIds(self::ACTION_SUBMITTED, $type, $users, $this->roleCan, 0, 0, 0, $scope), $involved) !== [];
    }

    /**
     * Standard-Versand: In-App-Hinweis (NotificationService) und Mail über die Mail-Warteschlange.
     *
     * @param list<object> $recipients
     */
    private static function deliverNotifications(array $recipients, string $subject, string $message, string $url): void
    {
        $siteUrl = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
        foreach ($recipients as $recipient) {
            $userId = (int) ($recipient->id ?? 0);
            // Prüfende ohne Adminrolle kommen nicht in den Editor, sie entscheiden auf der Arbeitsseite (4.5.1).
            $link = ContentReviews::urlFor((string) ($recipient->role ?? ''), $url);
            try {
                \CMS\Services\NotificationService::getInstance()->create($userId, 'system', $subject, $message, $link);
            } catch (\Throwable) {
            }
            $email = trim((string) ($recipient->email ?? ''));
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            try {
                \CMS\Services\MailQueueService::getInstance()->enqueuePlain(
                    $email,
                    $subject,
                    $message . "\n\nZum Inhalt: " . $siteUrl . $link,
                    [],
                    null,
                    'content_workflow'
                );
            } catch (\Throwable) {
            }
        }
    }

    private function runSaveHook(string $type, int $id, string $status): void
    {
        try {
            Hooks::doAction(self::types()[$type]['save_hook'], $id, ['status' => $status, 'workflow' => true], []);
        } catch (\Throwable $e) {
            $this->logWarning('Folgeaktionen nach Freigabe-Schritt fehlgeschlagen.', $e);
        }
    }

    public static function cleanComment(string $comment): string
    {
        $comment = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $comment));

        return function_exists('mb_substr') ? mb_substr($comment, 0, self::COMMENT_MAX, 'UTF-8') : substr($comment, 0, self::COMMENT_MAX);
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s', ($this->clock)());
    }

    private function logWarning(string $message, \Throwable $e): void
    {
        try {
            Logger::instance()->withChannel('content.workflow')->warning($message, ['exception' => $e->getMessage()]);
        } catch (\Throwable) {
        }
    }
}
