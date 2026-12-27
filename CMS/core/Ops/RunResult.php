<?php
declare(strict_types=1);

namespace CMS\Ops;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Einheitliches Laufergebnis für Konsole, Cron und Admin (4.3, W1.4).
 *
 * Status und Exitcode wie in der Konsole: `ok` 0, `error` 1, `usage` 2, `blocked` 3, `denied` 4, `busy` 75
 * (`EX_TEMPFAIL`, wie `cron.php`). `code` ist ein stabiler Code (`lock_active`, `disk_low`, …), `message` eine Zeile
 * für Menschen. `toArray()` gibt `data` und `warnings` nur durch den {@see Redactor} heraus.
 *
 * Bestehende Rückgaben (`CronRunnerService::run()`, `DatabaseUpdateRunner::run()`, `BackupService::create*()`) bleiben
 * für ihre Aufrufer unverändert; {@see fromLegacy()} übersetzt sie.
 */
final class RunResult
{
    public const OK = 'ok';
    public const ERROR = 'error';
    public const USAGE = 'usage';
    public const BLOCKED = 'blocked';
    public const DENIED = 'denied';
    public const BUSY = 'busy';

    private const EXIT_CODES = [self::OK => 0, self::ERROR => 1, self::USAGE => 2, self::BLOCKED => 3, self::DENIED => 4, self::BUSY => 75];

    /** Codes, die „später erneut versuchen“ bedeuten. */
    private const BUSY_CODES = ['lock_active', 'maintenance', 'update_in_progress'];

    /** Schlüssel alter Rückgaben, die nicht in `data` gehören. */
    private const LEGACY_META_KEYS = ['success', 'error', 'error_code', 'message', 'warnings'];

    /**
     * @param array<string, mixed> $data
     * @param list<string> $warnings
     */
    public function __construct(
        public readonly string $status,
        public readonly string $code = '',
        public readonly string $message = '',
        public readonly array $data = [],
        public readonly array $warnings = [],
        public readonly int $durationMs = 0,
        public readonly ?int $exitOverride = null
    ) {
        if (!isset(self::EXIT_CODES[$status])) {
            throw new \InvalidArgumentException('Unbekannter Laufstatus: ' . $status);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $warnings
     */
    public static function ok(string $message = '', array $data = [], array $warnings = []): self
    {
        return new self(self::OK, '', $message, $data, $warnings);
    }

    /** @param array<string, mixed> $data */
    public static function failure(string $status, string $code, string $message, array $data = []): self
    {
        return new self($status, $code, $message, $data);
    }

    /**
     * Übersetzt eine Rückgabe im Format `['success' => bool, 'error_code' => …, 'error'|'message' => …]`.
     *
     * @param array<string, mixed> $result
     */
    public static function fromLegacy(array $result, int $durationMs = 0): self
    {
        $code = is_string($result['error_code'] ?? null) ? $result['error_code'] : '';
        $error = is_string($result['error'] ?? null) ? $result['error'] : '';
        $message = is_string($result['message'] ?? null) && $result['message'] !== '' ? $result['message'] : $error;
        $warnings = array_values(array_filter((array) ($result['warnings'] ?? []), 'is_string'));
        $data = array_diff_key($result, array_flip(self::LEGACY_META_KEYS));

        if (!empty($result['success'])) {
            return new self(self::OK, '', $message, $data, $warnings, $durationMs);
        }

        // Wartungsantwort von cron.php: {"success":false,"error":"maintenance"}
        if ($code === '' && $error === 'maintenance') {
            $code = 'maintenance';
        }

        return new self(
            in_array($code, self::BUSY_CODES, true) ? self::BUSY : self::ERROR,
            $code !== '' ? $code : 'failed',
            $message !== '' ? $message : 'Lauf fehlgeschlagen.',
            $data,
            $warnings,
            $durationMs
        );
    }

    /**
     * Sperrt die Vorprüfung, ergibt `blocked` mit dem ersten Code; sperrt sie wegen eines Codes „später erneut
     * versuchen“ (`update_in_progress`), `busy` mit diesem Code (Exit 75 wie `cli.php`). Sonst `ok` mit den Hinweisen.
     */
    public static function fromPreflight(PreflightReport $report): self
    {
        $warnings = array_map(static fn (array $row): string => $row['label'] . ': ' . $row['instruction'], $report->warnings());
        if (!$report->blocked()) {
            return new self(self::OK, '', 'Vorprüfung ohne Befund.', [], $warnings);
        }

        // Audit 4.3 OPS-11: Ein laufendes Core-Update ist kein dauerhafter Sperrgrund. Nur sperrende Zeilen zählen; die
        // Meldung nennt weiter alle Sperrgründe, ein bleibendes Problem zeigt der nächste Lauf mit Exit 3.
        $busyCode = '';
        foreach ($report->checks as $row) {
            if (($row['status'] ?? '') === 'blocked' && in_array($row['code'] ?? '', self::BUSY_CODES, true)) {
                $busyCode = (string) $row['code'];
                break;
            }
        }

        return new self(
            $busyCode !== '' ? self::BUSY : self::BLOCKED,
            $busyCode !== '' ? $busyCode : ($report->codes()[0] ?? 'preflight_blocked'),
            implode(' | ', $report->blockingMessages()),
            [],
            $warnings
        );
    }

    public function withDuration(int $durationMs): self
    {
        return new self($this->status, $this->code, $this->message, $this->data, $this->warnings, max(0, $durationMs), $this->exitOverride);
    }

    /**
     * Audit 4.3 F7-3: zusätzliche Daten (vorhandene Felder gehen vor) und Warnungen; Status, Exitcode und Dauer bleiben.
     *
     * @param array<string, mixed> $data
     * @param list<string> $warnings
     */
    public function withExtra(array $data, array $warnings): self
    {
        return new self($this->status, $this->code, $this->message, $this->data + $data, [...$this->warnings, ...$warnings], $this->durationMs, $this->exitOverride);
    }

        /** Ampel als Exitcode (0 grün, 1 gelb, 2 rot) für `status` und `check` mit `--exit-on`; der Status bleibt. */
    public function withExitCode(int $exitCode): self
    {
        if (!in_array($exitCode, [0, 1, 2], true)) {
            throw new \InvalidArgumentException('Ampel-Exitcode nur 0, 1 oder 2.');
        }

        return new self($this->status, $this->code, $this->message, $this->data, $this->warnings, $this->durationMs, $exitCode);
    }

    public function succeeded(): bool
    {
        return $this->status === self::OK;
    }

    public function exitCode(): int
    {
        return $this->exitOverride ?? self::EXIT_CODES[$this->status];
    }

    /**
     * Ausgabeform der Konsole (JSON), redigiert.
     *
     * @return array{status: string, code: string, message: string, data: array<string, mixed>, warnings: list<string>, errors: list<array{code: string, message: string}>, duration_ms: int}
     */
    public function toArray(): array
    {
        $message = Redactor::redactText($this->message);

        return [
            'status' => $this->status,
            'code' => $this->code,
            'message' => $message,
            'data' => (array) Redactor::redact($this->data),
            'warnings' => array_map(Redactor::redactText(...), $this->warnings),
            'errors' => $this->status === self::OK ? [] : [['code' => $this->code, 'message' => $message]],
            'duration_ms' => $this->durationMs,
        ];
    }
}
