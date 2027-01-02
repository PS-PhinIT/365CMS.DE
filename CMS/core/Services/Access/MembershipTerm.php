<?php
declare(strict_types=1);

namespace CMS\Services\Access;

if (!defined('ABSPATH')) {
    exit;
}

/** Eine geltende Mitgliedschaft (4.6.1): Paket, Gruppe oder das Konto selbst, mit Beginn, Ende und Zustand. */
final readonly class MembershipTerm
{
    public const PLAN = 'plan';
    public const GROUP = 'group';
    public const ACCOUNT = 'account';

    public const ACTIVE = 'active';
    /** Abbuchung beim Anbieter steht noch aus; der Zugang bleibt für `grace_period_days`. */
    public const GRACE = 'grace';
    public const TRIAL = 'trial';
    /** Pausiertes Abo. Steht in der Liste, gibt aber keinen Zugang. */
    public const PAUSED = 'paused';

    /**
     * @param string $kind PLAN, GROUP oder ACCOUNT
     * @param int $id Nummer des Pakets, der Gruppe oder des Kontos
     * @param string|null $since `Y-m-d H:i:s`; bei Paketen über eine Gruppe der Beitritt
     * @param string|null $until `Y-m-d H:i:s` oder null = ohne Ende; in der Karenz das Ende der Laufzeit, nicht das der Karenz
     * @param int $groupId Gruppe, über die das Paket kommt; 0 = eigenes Abo
     */
    public function __construct(
        public string $kind,
        public int $id,
        public ?string $since,
        public ?string $until,
        public string $state = self::ACTIVE,
        public int $groupId = 0,
    ) {
    }

    public function grantsAccess(): bool
    {
        return $this->state !== self::PAUSED;
    }
}
