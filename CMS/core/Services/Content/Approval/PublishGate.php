<?php
/**
 * Eine Stelle für die Frage, ob ein Konto die öffentliche Fassung ändern darf (4.5.0): Freigaberecht, Freigabepflicht und Quelle.
 *
 * Die Freigabepflicht (`setting_content_draft_required`) gilt für Beiträge, Seiten und eigene Einträge samt Sprachfassungen. Jeder Weg,
 * der deren öffentliche Fassung ändert, fragt `holdsBack()`, meist über ContentDraftService::isHeld(). Neuinstallationen schalten sie
 * ein; fehlt der Wert wie nach jedem Update, ist sie aus. Wissensdatenbank und Downloads kennen keine Freigabe: Wer sie verwaltet,
 * veröffentlicht auch.
 *
 * Mehrstufige Freigabe (4.5.1): Hat ein Typ Freigabestufen ({@see ApprovalStages}), gilt die Pflicht für jedes Konto, auch für Admins.
 * Änderungen laufen dann über {@see ApprovalRunService}. `exempt()` nimmt das Schreiben einer freigegebenen Fassung und die in der
 * Architektur genannten Verwaltungsvorgänge davon aus.
 *
 * @package CMSv2\Core\Services\Content\Approval
 */

declare(strict_types=1);

namespace CMS\Services\Content\Approval;

use CMS\Auth;
use CMS\Services\Content\ChangeSource;
use CMS\Services\Content\ContentStatus;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Types\ContentEntryRepository;
use CMS\Services\ContentEditPermission;

if (!defined('ABSPATH')) {
    exit;
}

final class PublishGate
{
    public const SETTING_DRAFT_REQUIRED = 'setting_content_draft_required';

    /** @var list<string> Arten aus ContentWorkflow::draftEntity(), deren Schreibwege alle über diese Prüfung laufen */
    public const ENFORCED_TYPES = ['post', 'page', 'content_entry'];

    /** Quellen, die eine Arbeitsfassung anlegen, aber nie veröffentlichen. */
    private const DRAFT_ONLY_SOURCES = [ChangeSource::AI, ChangeSource::API, ChangeSource::IMPORT];

    private static ?self $instance = null;

    /** @var \Closure(string): bool */
    private readonly \Closure $required;
    /** @var \Closure(string): bool */
    private readonly \Closure $staged;
    /** Tiefe der laufenden `exempt()`-Aufrufe */
    private int $exempt = 0;

    /**
     * @param (\Closure(string): bool)|null $required Freigabepflicht je Workflow-Typ, für Tests austauschbar
     * @param (\Closure(string): bool)|null $staged Hat der Workflow-Typ Freigabestufen? (4.5.1)
     */
    public function __construct(?\Closure $required = null, ?\Closure $staged = null)
    {
        $this->staged = $staged ?? ApprovalStages::isActive(...);
        $this->required = $required ?? static fn (string $workflowType): bool => function_exists('get_option') && (string) get_option(self::SETTING_DRAFT_REQUIRED, '0') === '1'
            && $workflowType !== '' && in_array(ContentWorkflow::draftEntity($workflowType), self::ENFORCED_TYPES, true);
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /** Brauchen Änderungen an veröffentlichten Inhalten dieses Typs eine Freigabe? */
    public function isApprovalRequired(string $workflowType): bool
    {
        return ($this->required)($workflowType) || $this->hasStages($workflowType);
    }

    /** Durchlaufen Inhalte dieses Typs Freigabestufen (4.5.1)? Innerhalb von `exempt()` nein. */
    public function hasStages(string $workflowType): bool
    {
        return $this->exempt === 0 && ($this->staged)($workflowType);
    }

    /**
     * Vorgang ohne Freigabestufen ausführen (4.5.1): das Veröffentlichen einer freigegebenen Fassung und Verwaltungsvorgänge, die alle
     * Inhalte betreffen. Rechte und die Freigabepflicht aus 4.5.0 gelten weiter.
     *
     * @internal Der Aufrufer hat die Freigabe geprüft oder protokolliert die Ausnahme.
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function exempt(\Closure $work): mixed
    {
        $this->exempt++;
        try {
            return $work();
        } finally {
            $this->exempt--;
        }
    }

    /**
     * Folgeaktionen innerhalb von `exempt()`: Hooks von Plugins bekommen keine Ausnahme.
     *
     * @internal
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function enforced(\Closure $work): mixed
    {
        [$depth, $this->exempt] = [$this->exempt, 0];
        try {
            return $work();
        } finally {
            $this->exempt = $depth;
        }
    }

    /**
     * Hat das Konto das Freigaberecht für diesen Inhalt?
     *
     * @param string $workflowType Typ aus ContentWorkflow; leer bei Inhalten ohne Freigabe, dann zählt `$capability`
     * @param (\Closure(string): bool)|null $can Rechte des handelnden Kontos; ohne Angabe die des angemeldeten
     */
    public function hasRight(string $workflowType, int $userId, int $authorId, ?\Closure $can = null, string $capability = ''): bool
    {
        $can ??= static fn (string $right): bool => Auth::instance()->hasCapability($right);

        return $workflowType !== ''
            ? ContentWorkflow::canChangePublished($workflowType, $userId, $authorId, $can)
            : $userId > 0 && $capability !== '' && $can($capability);
    }

    /**
     * Darf das Konto die öffentliche Fassung ändern? Ohne Freigabepflicht genügt das Recht zum Bearbeiten, das der Aufrufer prüft.
     *
     * @param (\Closure(string): bool)|null $can
     */
    public function mayChangePublished(string $workflowType, int $userId, int $authorId, ?\Closure $can = null, string $capability = ''): bool
    {
        return $userId > 0 && !$this->hasStages($workflowType) && (!$this->isApprovalRequired($workflowType) || $this->hasRight($workflowType, $userId, $authorId, $can, $capability));
    }

    /**
     * Muss eine Änderung an der öffentlichen Fassung erst freigegeben werden? Ohne Konto handelt das CMS selbst, etwa beim Ablauf im Cron.
     *
     * @param string $status Status des Inhalts; Entwürfe und Eingereichtes sind nicht öffentlich
     * @param (\Closure(string): bool)|null $can
     */
    public function holdsBack(string $workflowType, string $status, int $userId, int $authorId = 0, ?\Closure $can = null): bool
    {
        return ContentStatus::isPublishing($status) && $this->isApprovalRequired($workflowType)
            && ($userId > 0 || Auth::isLoggedIn()) && ($this->hasStages($workflowType) || !$this->hasRight($workflowType, $userId, $authorId, $can));
    }

    /** Gilt die Freigabepflicht überhaupt? Auch innerhalb von `exempt()`: Davon hängt der Stand ab, den Editoren von Vorlagen nennen. */
    public function isActive(): bool
    {
        return array_any(self::ENFORCED_TYPES, $this->required) || array_any([...ApprovalStages::types(), ...self::ENFORCED_TYPES], $this->staged);
    }

    /**
     * Wie `holdsBack()` für mehrere Inhalte und das angemeldete Konto, für Wege ohne Arbeitsfassung wie Sammelaktionen.
     *
     * @param string $workflowType Typ aus ContentWorkflow oder `content_entry` für Einträge gemischter Inhaltstypen
     * @param list<int> $ids
     * @param bool $withTrash auch Inhalte im Papierkorb, die beim Wiederherstellen wieder veröffentlicht wären
     * @return list<int> Inhalte, die das Konto nicht ändern darf
     */
    public function heldIds(string $workflowType, array $ids, bool $withTrash = false): array
    {
        if ($workflowType === 'content_entry') {
            $types = [];
            foreach ($this->isActive() ? $ids : [] as $id) {
                $types[ContentEntryRepository::getInstance()->typeOf($id)->key ?? ''][] = $id;
            }

            return array_merge([], ...array_map(fn (int|string $type, array $list): array => $this->heldIds((string) $type, $list, $withTrash), array_keys($types), array_values($types)));
        }
        if ($ids === [] || !$this->isApprovalRequired($workflowType) || !ContentWorkflow::isSupportedType($workflowType)) {
            return [];
        }

        // Mit Freigaberecht und ohne Stufen keine Abfrage; es hängt nicht vom Inhalt ab.
        return $this->holdsNew($workflowType) ? array_keys(array_filter(ContentWorkflow::instance()->statusMap($workflowType, $ids, $withTrash), ContentStatus::isPublishing(...))) : [];
    }

    /** Darf das angemeldete Konto neue Inhalte dieses Typs nur als Entwurf anlegen, etwa über einen Import? */
    public function holdsNew(string $workflowType): bool
    {
        return $this->holdsBack($workflowType, ContentStatus::PUBLISHED, ContentEditPermission::currentUserId());
    }

    /** Darf aus diesem Ablauf eine Arbeitsfassung veröffentlicht werden? KI, API und Import nie, auch nicht mit Rechten eines Admins. */
    public function sourceMayPublish(?string $source = null): bool
    {
        return !in_array($source ?? ChangeSource::current(), self::DRAFT_ONLY_SOURCES, true);
    }
}
