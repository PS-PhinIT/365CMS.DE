<?php
declare(strict_types=1);

namespace CMS\Cli;

use CMS\Ops\RunResult;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Ausgabe der Konsole (4.3, W2.0) in drei Modi:
 *
 * - `text`: Meldung und Daten auf STDOUT, Hinweise und Fehler auf STDERR;
 * - `json` (`--json`): genau ein JSON-Objekt auf STDOUT, Fortschritt und Hinweise nur auf STDERR;
 * - `quiet` (`--quiet`): nichts bei Erfolg, Fehler weiter auf STDERR.
 *
 * Ergebnisse laufen über {@see RunResult::toArray()} und damit durch den Redactor. Farben gibt es nicht.
 */
final class Output
{
    public const TEXT = 'text';
    public const JSON = 'json';
    public const QUIET = 'quiet';

    /** @var resource */
    private $stdout;
    /** @var resource */
    private $stderr;

    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(public readonly string $mode, $stdout, $stderr)
    {
        if (!in_array($mode, [self::TEXT, self::JSON, self::QUIET], true)) {
            throw new \InvalidArgumentException('Unbekannter Ausgabemodus: ' . $mode);
        }
        $this->stdout = $stdout;
        $this->stderr = $stderr;
    }

    /**
     * Modus aus der rohen Kommandozeile, damit auch Benutzungsfehler im richtigen Format erscheinen. `--json` geht vor
     * `--quiet`; nach `--` zählt nichts mehr.
     *
     * @param list<string> $args
     */
    public static function modeFromArguments(array $args): string
    {
        $mode = self::TEXT;
        foreach ($args as $arg) {
            if ($arg === '--') {
                break;
            }
            if ($arg === '--json') {
                return self::JSON;
            }
            if ($arg === '--quiet') {
                $mode = self::QUIET;
            }
        }

        return $mode;
    }

    public function isJson(): bool
    {
        return $this->mode === self::JSON;
    }

    /** Textzeile auf STDOUT, nur im Textmodus. */
    public function line(string $text = ''): void
    {
        if ($this->mode === self::TEXT) {
            fwrite($this->stdout, $text . PHP_EOL);
        }
    }

    /** Fortschritt auf STDERR (Text- und JSON-Modus). */
    public function progress(string $text): void
    {
        if ($this->mode !== self::QUIET) {
            fwrite($this->stderr, $text . PHP_EOL);
        }
    }

    /** Hinweis auf STDERR (`Hinweis: …`), nicht bei `--quiet`; auch im JSON-Modus, STDOUT bleibt ein Objekt. */
    public function notice(string $text): void
    {
        if ($this->mode !== self::QUIET) {
            fwrite($this->stderr, 'Hinweis: ' . $text . PHP_EOL);
        }
    }

    /** Fehlerzeile auf STDERR, in jedem Modus. */
    public function error(string $text): void
    {
        fwrite($this->stderr, $text . PHP_EOL);
    }

    public function result(string $command, RunResult $result, string $cmsVersion, string $schemaVersion): void
    {
        $array = $result->toArray();

        if ($this->mode === self::JSON) {
            $frame = [
                'command' => $command,
                'status' => $array['status'],
                'exit_code' => $result->exitCode(),
                'message' => $array['message'],
                'data' => $array['data'] === [] ? new \stdClass() : $array['data'],
                'warnings' => $array['warnings'],
                'errors' => $array['errors'],
                'duration_ms' => $array['duration_ms'],
                'cms_version' => $cmsVersion,
                'schema_version' => $schemaVersion,
            ];
            $json = json_encode($frame, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
            if (!is_string($json)) {
                $frame['data'] = new \stdClass();
                $frame['warnings'][] = 'Daten nicht als JSON darstellbar.';
                $json = (string) json_encode($frame, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
            }
            fwrite($this->stdout, $json . PHP_EOL);

            return;
        }

        if ($result->succeeded()) {
            if ($this->mode === self::QUIET) {
                return;
            }
            if ($array['message'] !== '') {
                $this->line($array['message']);
            }
            $this->renderData($array['data'], '');
            foreach ($array['warnings'] as $warning) {
                $this->error('Warnung: ' . $warning);
            }

            return;
        }

        if ($this->mode === self::TEXT) {
            $this->renderData($array['data'], '');
            foreach ($array['warnings'] as $warning) {
                $this->error('Warnung: ' . $warning);
            }
        }
        $this->error('Fehler (' . $array['code'] . '): ' . $array['message']);
    }

    /** @param array<array-key, mixed> $data */
    private function renderData(array $data, string $indent): void
    {
        foreach ($data as $key => $value) {
            $label = is_int($key) ? '-' : $key . ':';
            if (!is_array($value)) {
                $this->line($indent . $label . ' ' . self::scalar($value));
                continue;
            }
            if ($value === []) {
                $this->line($indent . $label . ' –');
                continue;
            }
            $scalars = array_filter($value, static fn (mixed $item): bool => !is_array($item));
            if (count($scalars) === count($value)) {
                $parts = [];
                foreach ($value as $itemKey => $item) {
                    $parts[] = array_is_list($value) ? self::scalar($item) : $itemKey . '=' . self::scalar($item);
                }
                $this->line($indent . $label . ' ' . implode(', ', $parts));
                continue;
            }
            $this->line($indent . $label);
            $this->renderData($value, $indent . '  ');
        }
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            $value === null => '–',
            is_bool($value) => $value ? 'ja' : 'nein',
            is_scalar($value) => (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/', ' ', (string) $value),
            default => get_debug_type($value),
        };
    }
}
