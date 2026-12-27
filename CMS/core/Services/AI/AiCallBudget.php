<?php
declare(strict_types=1);

namespace CMS\Services\AI;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Obergrenze der Provider-Aufrufe einer logischen KI-Anfrage (Audit 4.3.6, AIHUB-08).
 *
 * AiExecutionService legt je Anfrage ein Budget an und teilt es zwischen primärem Provider, Wiederholungen der ganzen
 * Operation und Fallback-Provider. Jeder echte Aufruf (Batch, Halbierung, Wiederholung, Completion) verbraucht einen
 * Platz; ist das Budget erschöpft, scheitert der nächste Aufruf, ohne den Provider zu erreichen. Vorher konnte eine
 * einzelne Übersetzung über 200 kostenpflichtige Aufrufe auslösen.
 */
final class AiCallBudget
{
    /** Höchstzahl der Provider-Aufrufe je logischer KI-Anfrage (inklusive Wiederholungen und Fallback). */
    public const int MAX_CALLS_PER_OPERATION = 40;

    private int $used = 0;
    private readonly int $limit;

    public function __construct(int $limit = self::MAX_CALLS_PER_OPERATION)
    {
        $this->limit = max(1, $limit);
    }

    /** Verbraucht einen Aufruf; wirft, wenn die Obergrenze bereits erreicht ist. */
    public function consume(): void
    {
        if ($this->used >= $this->limit) {
            throw new \RuntimeException(sprintf('Die Obergrenze von %d Provider-Aufrufen für diese KI-Anfrage ist erreicht.', $this->limit));
        }

        ++$this->used;
    }

    public function getUsed(): int
    {
        return $this->used;
    }

    public function getRemaining(): int
    {
        return max(0, $this->limit - $this->used);
    }

    public function getLimit(): int
    {
        return $this->limit;
    }
}
