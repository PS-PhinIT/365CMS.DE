<?php
declare(strict_types=1);

namespace CMS\Services\AI;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Counts every actual provider invocation, including batches, retries and fallback calls.
 *
 * Audit 4.3.6 (AIHUB-08): Jeder Aufruf zählt gegen das Monatskontingent des Providers und, mit Benutzer-ID, gegen das
 * Tageskontingent „Provider-Aufrufe pro Nutzer“. Ein optionales AiCallBudget begrenzt die Aufrufe der ganzen Anfrage.
 * reserveCalls() bucht geplante Aufrufe vor dem Start in einem Schritt (scheitert also, bevor der erste Aufruf Kosten
 * verursacht); die folgenden Aufrufe verbrauchen zuerst diese Reservierung, releaseReservedCalls() gibt den Rest frei.
 */
final class QuotaAwareAiProvider implements AiProviderInterface
{
    private int $reservedCalls = 0;

    /** @param array<string, mixed> $quotaConfig */
    public function __construct(
        private readonly AiProviderInterface $provider,
        private readonly AiQuotaService $quotaService,
        private readonly array $quotaConfig,
        private readonly int $userId = 0,
        private readonly ?AiCallBudget $callBudget = null
    ) {
    }

    public function getSlug(): string
    {
        return $this->provider->getSlug();
    }

    public function getLabel(): string
    {
        return $this->provider->getLabel();
    }

    public function isMock(): bool
    {
        return $this->provider->isMock();
    }

    public function getDefaultModel(): string
    {
        return $this->provider->getDefaultModel();
    }

    /**
     * @param list<array{role:string,content:string}> $messages
     * @param array<string, mixed> $options
     */
    public function complete(array $messages, array $options = []): string
    {
        $this->reserveProviderCall();

        return $this->provider->complete($messages, $options);
    }

    /**
     * @param list<string> $segments
     * @param array<string, mixed> $context
     * @return list<string>
     */
    public function translateBatch(array $segments, array $context = []): array
    {
        $this->reserveProviderCall();

        return $this->provider->translateBatch($segments, $context);
    }

    /** Noch erlaubte Provider-Aufrufe dieser Anfrage (ohne Budget: unbegrenzt). */
    public function getRemainingCalls(): int
    {
        return $this->callBudget?->getRemaining() ?? PHP_INT_MAX;
    }

    /**
     * Reserviert `$count` geplante Aufrufe vor dem Start gegen Provider- und Benutzerkontingent.
     * Reicht das Budget der Anfrage oder ein Kontingent nicht, scheitert die Reservierung, ohne den Provider anzufragen.
     */
    public function reserveCalls(int $count): void
    {
        $count = max(0, $count);
        if ($count === 0) {
            return;
        }

        if ($this->callBudget !== null && $this->callBudget->getRemaining() < $count) {
            throw new \RuntimeException(sprintf('Die Obergrenze von %d Provider-Aufrufen für diese KI-Anfrage ist erreicht.', $this->callBudget->getLimit()));
        }

        $this->quotaService->reserveProviderCall($this->provider->getSlug(), $this->quotaConfig, $this->userId, $count);
        $this->reservedCalls += $count;
    }

    /** Gibt nicht verbrauchte Reservierungen frei (z. B. nach einem Abbruch); Fehler beim Freigeben lassen den Zähler höher. */
    public function releaseReservedCalls(): void
    {
        if ($this->reservedCalls <= 0) {
            return;
        }

        $count = $this->reservedCalls;
        $this->reservedCalls = 0;
        try {
            $this->quotaService->releaseProviderCalls($this->provider->getSlug(), $this->userId, $count);
        } catch (\Throwable) {
            // Konservativ: die Reservierung bleibt gezählt.
        }
    }

    private function reserveProviderCall(): void
    {
        $this->callBudget?->consume();

        if ($this->reservedCalls > 0) {
            --$this->reservedCalls;

            return;
        }

        $this->quotaService->reserveProviderCall($this->provider->getSlug(), $this->quotaConfig, $this->userId);
    }
}
