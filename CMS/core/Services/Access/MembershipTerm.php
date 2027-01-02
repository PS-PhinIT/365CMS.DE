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
    /** Das angemeldete Konto seit seiner Registrierung (4.6.2), nur über `Membership::account()`. */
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
     * @param string|null $since `Y-m-d H:i:s` in Ortszeit, null = unbekannt. Beim eigenen Abo die Uhr der Mitgliedschaft
     *                           (`MembershipClock`), bei Gruppen der Beitritt, bei Paketen über eine Gruppe der spätere Zeitpunkt aus
     *                           Beitritt und Zuordnung des Pakets, beim Konto die Registrierung
     * @param string|null $until `Y-m-d H:i:s` oder null = ohne Ende; in der Karenz das Ende der Laufzeit, nicht das der Karenz
     * @param int $groupId Gruppe, über die das Paket kommt; 0 = eigenes Abo
     * @param int $subscriptionId Nummer der Zeile in `user_subscriptions`; 0 = kein eigenes Abo (4.6.2)
     * @param string|null $pausedAt Beginn der Pause, nur bei PAUSED und nur, wenn er bekannt ist (4.6.2)
     */
    public function __construct(
        public string $kind,
        public int $id,
        public ?string $since,
        public ?string $until,
        public string $state = self::ACTIVE,
        public int $groupId = 0,
        public int $subscriptionId = 0,
        public ?string $pausedAt = null,
    ) {
    }

    public function grantsAccess(): bool
    {
        return $this->state !== self::PAUSED;
    }

    /**
     * Tag der Mitgliedschaft in Kalendertagen (4.6.2): 0 am Tag des Beginns, der nächste Tag beginnt um 0:00 Uhr Ortszeit. In einer Pause
     * bleibt der Tag stehen. Null ohne bekannten Beginn, negativ vor einem künftigen.
     *
     * @param string|null $now `Y-m-d H:i:s` in Ortszeit
     */
    public function day(?string $now = null): ?int
    {
        return $this->since === null ? null : MembershipClock::days($this->since, $this->pausedAt ?? $now ?? date('Y-m-d H:i:s'));
    }

    /** Datum (`Y-m-d`), an dem dieser Tag der Mitgliedschaft beginnt (4.6.2). In einer Pause ohne die weiteren Tage der Pause. */
    public function dateOfDay(int $day): ?string
    {
        return $this->since === null ? null : gmdate('Y-m-d', (int) strtotime(substr($this->since, 0, 10) . ' UTC') + $day * 86400);
    }
}
