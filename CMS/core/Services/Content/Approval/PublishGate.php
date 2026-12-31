<?php
/**
 * Eine Stelle für die Frage, ob ein Konto die öffentliche Fassung ändern darf (4.5.0): Freigaberecht, Freigabepflicht und Quelle.
 *
 * Die Freigabepflicht (`setting_content_draft_required`) gilt für einen Inhaltstyp erst, wenn jeder Weg, der seine öffentliche Fassung
 * ändert, hier fragt und die Oberfläche einen Ausweg bietet. Bis dahin fehlt der Typ in ENFORCED_TYPES, und Speichern wirkt wie in 4.4:
 * Eine Pflicht, die nur an einer Stelle greift, ließe sich über die anderen umgehen oder sperrte Konten ohne Freigaberecht aus.
 * Neuinstallationen speichern den Wert schon jetzt (an); fehlt er wie nach jedem Update, ist die Pflicht aus.
 *
 * @package CMSv2\Core\Services\Content\Approval
 */

declare(strict_types=1);

namespace CMS\Services\Content\Approval;

use CMS\Auth;
use CMS\Services\Content\ChangeSource;
use CMS\Services\Content\ContentWorkflow;

if (!defined('ABSPATH')) {
    exit;
}

final class PublishGate
{
    public const SETTING_DRAFT_REQUIRED = 'setting_content_draft_required';

    /** @var list<string> Typen aus ContentWorkflow, deren Schreibwege alle über diese Prüfung laufen */
    public const ENFORCED_TYPES = [];

    /** Quellen, die eine Arbeitsfassung anlegen, aber nie veröffentlichen. */
    private const DRAFT_ONLY_SOURCES = [ChangeSource::AI, ChangeSource::API, ChangeSource::IMPORT];

    private static ?self $instance = null;

    /** @var \Closure(string): bool */
    private readonly \Closure $required;

    /** @param (\Closure(string): bool)|null $required Freigabepflicht je Workflow-Typ, für Tests austauschbar */
    public function __construct(?\Closure $required = null)
    {
        $this->required = $required ?? static fn (string $workflowType): bool => in_array($workflowType, self::ENFORCED_TYPES, true)
            && function_exists('get_option') && (string) get_option(self::SETTING_DRAFT_REQUIRED, '0') === '1';
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /** Brauchen Änderungen an veröffentlichten Inhalten dieses Typs eine Freigabe? */
    public function isApprovalRequired(string $workflowType): bool
    {
        return ($this->required)($workflowType);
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
        return $userId > 0 && (!$this->isApprovalRequired($workflowType) || $this->hasRight($workflowType, $userId, $authorId, $can, $capability));
    }

    /** Darf aus diesem Ablauf eine Arbeitsfassung veröffentlicht werden? KI, API und Import nie, auch nicht mit Rechten eines Admins. */
    public function sourceMayPublish(?string $source = null): bool
    {
        return !in_array($source ?? ChangeSource::current(), self::DRAFT_ONLY_SOURCES, true);
    }
}
