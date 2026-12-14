<?php
declare(strict_types=1);

namespace CMS\Cli;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Zerlegte Kommandozeile der Konsole (4.3, W2.0).
 *
 * Regeln: Vor dem Befehl stehen nur globale Schalter; Optionen des Befehls folgen ihm. Optionen als `--name=wert` oder
 * `--name wert`, Kurzform nur `-h`. `--` beendet die Optionen. Unbekannte Optionen, Werte an Schaltern, fehlende Werte und
 * Werte außerhalb von `choices` sind Benutzungsfehler ({@see UsageException}).
 */
final class Input
{
    /** Globale Schalter (ohne Wert) mit Hilfetext. */
    public const GLOBAL_FLAGS = [
        'json' => 'genau ein JSON-Objekt auf STDOUT, Hinweise nur auf STDERR',
        'quiet' => 'keine Ausgabe bei Erfolg, Fehler weiter auf STDERR',
        'yes' => 'zerstörende Befehle ohne Rückfrage bestätigen',
        'no-plugins' => 'keine Plugins laden',
        'allow-root' => 'Lauf als root erlauben',
        'help' => 'Hilfe zum Befehl (Kurzform -h)',
        'version' => 'Version und Schema ausgeben',
    ];

    /**
     * @param array<string, string|true> $options Optionen des Befehls
     * @param list<string> $arguments
     * @param array<string, true> $globals
     */
    private function __construct(
        public readonly string $command,
        private readonly array $options,
        private readonly array $arguments,
        private readonly array $globals
    ) {
    }

    /**
     * @param list<string> $args Kommandozeile ohne Skriptnamen
     * @param \Closure(string): ?array<string, array{value?: bool, choices?: list<string>, sensitive?: bool, description?: string}> $definitions
     *        Optionen eines Befehls; null = unbekannter Befehl
     * @throws UsageException
     */
    public static function parse(array $args, \Closure $definitions): self
    {
        $command = '';
        $commandOptions = [];
        $options = [];
        $arguments = [];
        $globals = [];
        $optionsEnded = false;
        $count = count($args);

        for ($i = 0; $i < $count; $i++) {
            $token = (string) $args[$i];

            if ($optionsEnded || $token === '-' || !str_starts_with($token, '-')) {
                if ($command === '') {
                    $known = $definitions($token);
                    if ($known === null) {
                        throw new UsageException('unknown_command', 'Unbekannter Befehl „' . self::shown($token) . '“; die Übersicht zeigt der Befehl help.');
                    }
                    $command = $token;
                    $commandOptions = $known;
                    continue;
                }
                $arguments[] = $token;
                continue;
            }
            if ($token === '--') {
                $optionsEnded = true;
                continue;
            }
            if ($token === '-h') {
                $globals['help'] = true;
                continue;
            }
            if (!str_starts_with($token, '--')) {
                throw new UsageException('invalid_option', 'Unbekannte Option „' . self::shown($token) . '“; Kurzformen gibt es nur für -h.');
            }

            $hasValue = str_contains($token, '=');
            [$name, $value] = $hasValue ? explode('=', substr($token, 2), 2) : [substr($token, 2), null];
            if (preg_match('/^[a-z][a-z0-9-]*\z/', $name) !== 1) {
                throw new UsageException('invalid_option', 'Ungültige Option „' . self::shown($token) . '“.');
            }

            if (isset(self::GLOBAL_FLAGS[$name])) {
                if ($hasValue) {
                    throw new UsageException('invalid_value', 'Die Option --' . $name . ' nimmt keinen Wert.');
                }
                $globals[$name] = true;
                continue;
            }
            if ($command === '') {
                throw new UsageException('invalid_option', 'Unbekannte Option --' . $name . '; Optionen eines Befehls stehen nach dem Befehl.');
            }
            $definition = $commandOptions[$name] ?? null;
            if (!is_array($definition)) {
                throw new UsageException('invalid_option', 'Unbekannte Option --' . $name . ' für „' . $command . '“; Hilfe: help ' . $command);
            }

            if (empty($definition['value'])) {
                if ($hasValue) {
                    throw new UsageException('invalid_value', 'Die Option --' . $name . ' nimmt keinen Wert.');
                }
                $options[$name] = true;
                continue;
            }

            if (!$hasValue) {
                $next = $args[$i + 1] ?? null;
                if ($next === null || str_starts_with((string) $next, '--')) {
                    throw new UsageException('missing_value', 'Die Option --' . $name . ' braucht einen Wert.');
                }
                $value = (string) $next;
                $i++;
            }
            if ($value === '') {
                throw new UsageException('missing_value', 'Die Option --' . $name . ' braucht einen Wert.');
            }
            $choices = $definition['choices'] ?? null;
            if (is_array($choices) && !in_array($value, $choices, true)) {
                throw new UsageException('invalid_value', 'Ungültiger Wert für --' . $name . '; erlaubt: ' . implode(', ', $choices) . '.');
            }
            $options[$name] = $value;
        }

        return new self($command, $options, $arguments, $globals);
    }

    /** Wert einer Option mit Wert; null, wenn nicht angegeben. */
    public function option(string $name, ?string $default = null): ?string
    {
        $value = $this->options[$name] ?? null;

        return is_string($value) ? $value : $default;
    }

    /** Schalter des Befehls oder globaler Schalter. */
    public function flag(string $name): bool
    {
        return ($this->options[$name] ?? null) === true || isset($this->globals[$name]);
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->options);
    }

    /** @return array<string, string|true> Optionen des Befehls (ohne globale Schalter) */
    public function options(): array
    {
        return $this->options;
    }

    /** @return list<string> */
    public function arguments(): array
    {
        return $this->arguments;
    }

    public function argument(int $index, ?string $default = null): ?string
    {
        return $this->arguments[$index] ?? $default;
    }

    public function global(string $name): bool
    {
        return isset($this->globals[$name]);
    }

    /** Eingaben in Meldungen nur gekürzt und ohne Steuerzeichen zeigen. */
    private static function shown(string $value): string
    {
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
        if (strlen($value) <= 60) {
            return $value;
        }

        return (preg_match('/^.{0,60}/su', $value, $match) === 1 ? $match[0] : substr($value, 0, 60)) . '…';
    }
}
