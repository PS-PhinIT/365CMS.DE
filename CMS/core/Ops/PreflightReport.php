<?php
declare(strict_types=1);

namespace CMS\Ops;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Ergebnis von {@see Preflight::run()} (4.3, W1.3): Zeilen mit `key`, `label`, `current`, `required`, `status`
 * (`ok`, `info`, `warning`, `blocked`), `instruction`, `code` und `path`.
 */
final class PreflightReport
{
    /** @param list<array<string, string>> $checks */
    public function __construct(public readonly string $profile, public readonly array $checks)
    {
    }

    public function blocked(): bool
    {
        return $this->blockingMessages() !== [];
    }

    /**
     * Sperrgründe als „Bezeichnung: Anweisung“, ohne Dubletten.
     *
     * @return list<string>
     */
    public function blockingMessages(): array
    {
        $messages = [];
        foreach ($this->rows('blocked') as $row) {
            $messages[] = $row['label'] . ': ' . ($row['instruction'] !== '' ? $row['instruction'] : 'Bitte prüfen.');
        }

        return array_values(array_unique($messages));
    }

    /** @return list<array<string, string>> */
    public function warnings(): array
    {
        return $this->rows('warning');
    }

    /**
     * Codes der sperrenden und warnenden Zeilen, sperrende zuerst (für Konsole und Alarme).
     *
     * @return list<string>
     */
    public function codes(): array
    {
        $codes = array_column([...$this->rows('blocked'), ...$this->rows('warning')], 'code');

        return array_values(array_unique(array_filter($codes, static fn (string $code): bool => $code !== '')));
    }

    /** @return array{profile: string, ready: bool, checks: list<array<string, string>>, blocking_messages: list<string>} */
    public function toArray(): array
    {
        return [
            'profile' => $this->profile,
            'ready' => !$this->blocked(),
            'checks' => $this->checks,
            'blocking_messages' => $this->blockingMessages(),
        ];
    }

    /** @return list<array<string, string>> */
    private function rows(string $status): array
    {
        return array_values(array_filter($this->checks, static fn (array $row): bool => ($row['status'] ?? '') === $status));
    }
}
