<?php
declare(strict_types=1);

namespace CMS\Services\Alerts;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Eine Zustellung an die Kanäle (4.3.0, W3.1): bereits geprüfter und redigierter Alarm mit dem Stand seiner Phase.
 * Zeiten in UTC (`Y-m-d H:i:s`).
 */
final class AlertDelivery
{
    public const RAISED = 'raised';
    public const RESOLVED = 'resolved';

    public function __construct(
        public readonly string $kind,
        public readonly Alert $alert,
        public readonly string $firstRaisedAt,
        public readonly int $occurrences,
        /** Unterdrückte Wiederholungen seit der letzten Zustellung („n× seit letzter Meldung“). */
        public readonly int $suppressedSinceLast,
        /** Text der Entwarnung (nur bei RESOLVED). */
        public readonly string $resolvedMessage = '',
    ) {
    }

    public function isResolved(): bool
    {
        return $this->kind === self::RESOLVED;
    }
}
