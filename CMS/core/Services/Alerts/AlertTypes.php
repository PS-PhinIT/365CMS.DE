<?php
declare(strict_types=1);

namespace CMS\Services\Alerts;

use CMS\Hooks;
use CMS\Logger;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Alarmtypen der Plugins (4.3.0, W3.7, D43-09): Plugins melden sie über den Filter `cms_alert_types` an.
 *
 * Eintrag je Typ (Liste oder Schlüssel → Eintrag):
 * - `key`: `plugin:<slug>:<typ>` (Slug wie die Quelle `plugin:<slug>`, Typ `[a-z][a-z0-9_]{0,40}`),
 * - `label`: Bezeichnung (Pflicht, höchstens 80 Zeichen), `description` optional (300),
 * - `severity`: Standard-Schwere (Standard `warning`),
 * - `thresholds`: optional bis zu fünf Schwellen `name` → `label`, `unit`, `default`, `min`, `max` (ganze Zahlen
 *   0 bis 10 000 000, `min` ≤ `default` ≤ `max`).
 *
 * Ungültige Einträge werden verworfen und einmal je Anfrage im Log-Kanal `alerts` vermerkt. Ein deaktiviertes Plugin
 * meldet nichts mehr an; seine Typen verschwinden aus der Oberfläche, `raise()` lehnt sie ab.
 */
final class AlertTypes
{
    public const FILTER = 'cms_alert_types';
    public const KEY_PATTERN = '/^plugin:([a-z0-9][a-z0-9_-]{0,32}):([a-z][a-z0-9_]{0,40})\z/';
    public const THRESHOLD_PATTERN = '/^[a-z][a-z0-9_]{0,40}\z/';
    public const MAX_TYPES = 100;
    public const MAX_THRESHOLDS = 5;
    public const MAX_VALUE = 10000000;

    /** @var array<string, array{key: string, slug: string, type: string, label: string, description: string, severity: string, thresholds: array<string, array{label: string, unit: string, default: int, min: int, max: int}>}>|null */
    private ?array $types = null;
    /** @var array<string, string> Eintrag → Grund */
    private array $rejected = [];

    /**
     * @param (\Closure(): mixed)|null $source Tests; Standard: Filter `cms_alert_types`
     * @param (\Closure(array<string, string>): void)|null $logger Tests; Standard: Log-Kanal `alerts`
     */
    public function __construct(private readonly ?\Closure $source = null, private readonly ?\Closure $logger = null)
    {
    }

    /** Typen nach Schlüssel, sortiert nach Slug und Bezeichnung. */
    public function all(): array
    {
        if ($this->types !== null) {
            return $this->types;
        }
        $this->types = [];
        try {
            $raw = $this->source !== null ? ($this->source)() : Hooks::applyFilters(self::FILTER, []);
        } catch (\Throwable $e) {
            $this->rejected['filter'] = 'filter_failed';
            $this->log(['filter' => 'filter_failed (' . $e::class . ')']);

            return $this->types;
        }
        if (!is_array($raw)) {
            $this->rejected['filter'] = 'not_an_array';
            $this->log($this->rejected);

            return $this->types;
        }
        foreach ($raw as $index => $entry) {
            if (count($this->types) >= self::MAX_TYPES) {
                $this->rejected[(string) $index] = 'too_many';
                continue;
            }
            if (is_array($entry) && !isset($entry['key']) && is_string($index)) {
                $entry['key'] = $index;
            }
            $type = is_array($entry) ? self::normalize($entry) : 'not_an_array';
            $label = is_array($entry) && is_string($entry['key'] ?? null) ? substr($entry['key'], 0, 120) : (string) $index;
            if (is_string($type)) {
                $this->rejected[$label] = $type;
                continue;
            }
            if (isset($this->types[$type['key']])) {
                $this->rejected[$label] = 'duplicate';
                continue;
            }
            $this->types[$type['key']] = $type;
        }
        uasort($this->types, static fn (array $a, array $b): int => [$a['slug'], $a['label'], $a['key']] <=> [$b['slug'], $b['label'], $b['key']]);
        if ($this->rejected !== []) {
            $this->log($this->rejected);
        }

        return $this->types;
    }

    /** Typ zum Schlüssel (auch mit Zusatz `:<teil>` hinter dem Typ) oder null. */
    public function get(string $key): ?array
    {
        $base = self::baseKey($key);

        return $base !== null ? ($this->all()[$base] ?? null) : null;
    }

    /** @return array<string, string> verworfene Einträge mit Grund */
    public function rejected(): array
    {
        $this->all();

        return $this->rejected;
    }

    /** `plugin:<slug>:<typ>` aus einem Alarmschlüssel (ohne Zusatz) oder null. */
    public static function baseKey(string $key): ?string
    {
        if (!str_starts_with($key, 'plugin:')) {
            return null;
        }
        $parts = explode(':', $key, 4);
        if (count($parts) < 3) {
            return null;
        }
        $base = $parts[0] . ':' . $parts[1] . ':' . $parts[2];

        return preg_match(self::KEY_PATTERN, $base) === 1 ? $base : null;
    }

    /** Präfix der Einstellungen eines Typs: `alerts.plugin.<slug>.<typ>.` */
    public static function optionPrefix(string $baseKey): string
    {
        [, $slug, $type] = explode(':', $baseKey, 3);

        return 'alerts.plugin.' . $slug . '.' . $type . '.';
    }

    /**
     * Formular `plugin_alert[<schlüssel>][enabled|severity|threshold][…]` → zu speichernde Optionen, nur für
     * angemeldete Typen; Schwellen in ihre Grenzen gesetzt.
     *
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    public function sanitize(array $input): array
    {
        $posted = is_array($input['plugin_alert'] ?? null) ? $input['plugin_alert'] : [];
        $values = [];
        foreach ($this->all() as $key => $type) {
            $entry = is_array($posted[$key] ?? null) ? $posted[$key] : [];
            $prefix = self::optionPrefix($key);
            $values[$prefix . 'enabled'] = !empty($entry['enabled']) ? '1' : '0';
            $severity = $entry['severity'] ?? null;
            $values[$prefix . 'severity'] = is_string($severity) && in_array($severity, AlertService::SEVERITIES, true) ? $severity : $type['severity'];
            $thresholds = is_array($entry['threshold'] ?? null) ? $entry['threshold'] : [];
            foreach ($type['thresholds'] as $name => $threshold) {
                $value = $thresholds[$name] ?? null;
                $values[$prefix . 'threshold.' . $name] = (string) (is_scalar($value) && preg_match('/^\d{1,8}\z/', trim((string) $value)) === 1
                    ? max($threshold['min'], min($threshold['max'], (int) trim((string) $value)))
                    : $threshold['default']);
            }
        }

        return $values;
    }

    /** @return array{key: string, slug: string, type: string, label: string, description: string, severity: string, thresholds: array<string, array{label: string, unit: string, default: int, min: int, max: int}>}|string */
    private static function normalize(array $entry): array|string
    {
        $key = $entry['key'] ?? null;
        if (!is_string($key) || preg_match(self::KEY_PATTERN, $key, $match) !== 1) {
            return 'invalid_key';
        }
        $label = self::text($entry['label'] ?? null, 80);
        if ($label === '') {
            return 'missing_label';
        }
        $severity = $entry['severity'] ?? 'warning';
        if (!is_string($severity) || !in_array($severity, AlertService::SEVERITIES, true)) {
            return 'invalid_severity';
        }
        $thresholds = [];
        $raw = $entry['thresholds'] ?? [];
        if (!is_array($raw) || count($raw) > self::MAX_THRESHOLDS) {
            return 'invalid_thresholds';
        }
        foreach ($raw as $name => $threshold) {
            if (!is_string($name) || preg_match(self::THRESHOLD_PATTERN, $name) !== 1 || !is_array($threshold)) {
                return 'invalid_threshold';
            }
            $thresholdLabel = self::text($threshold['label'] ?? null, 80);
            [$default, $min, $max] = [$threshold['default'] ?? null, $threshold['min'] ?? 0, $threshold['max'] ?? self::MAX_VALUE];
            if ($thresholdLabel === '' || !is_int($default) || !is_int($min) || !is_int($max)
                || $min < 0 || $max > self::MAX_VALUE || $min > $default || $default > $max) {
                return 'invalid_threshold';
            }
            $thresholds[$name] = ['label' => $thresholdLabel, 'unit' => self::text($threshold['unit'] ?? '', 20), 'default' => $default, 'min' => $min, 'max' => $max];
        }

        return [
            'key' => $key,
            'slug' => $match[1],
            'type' => $match[2],
            'label' => $label,
            'description' => self::text($entry['description'] ?? '', 300),
            'severity' => $severity,
            'thresholds' => $thresholds,
        ];
    }

    private static function text(mixed $value, int $max): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = trim((string) preg_replace('/\s+/u', ' ', strip_tags($value)));

        return mb_strlen($value) > $max ? '' : $value;
    }

    /** @param array<string, string> $rejected */
    private function log(array $rejected): void
    {
        try {
            if ($this->logger !== null) {
                ($this->logger)($rejected);

                return;
            }
            Logger::instance()->withChannel('alerts')->warning('Plugin-Alarmtypen verworfen.', ['rejected' => $rejected]);
        } catch (\Throwable) {
            // Protokollierung darf die Anmeldung nicht aufhalten.
        }
    }
}
