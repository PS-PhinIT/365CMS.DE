<?php
/**
 * Versionierte Werte der eigenen Felder eines Inhalts (`custom_fields_json`): `{"v":1,"fields":{"schluessel":wert}}`.
 *
 * Einzige Stelle, die das Format liest und schreibt. Werte ohne (aktive) Definition bleiben erhalten. Ein Format mit
 * unbekannter Version oder beschädigtes JSON liest sich als leer; `readable()` ist dann false, und der gespeicherte Text
 * darf nicht überschrieben werden (CustomFieldService prüft das).
 *
 * @package CMSv2\Core\Services\Content\CustomFields
 */

declare(strict_types=1);

namespace CMS\Services\Content\CustomFields;

if (!defined('ABSPATH')) {
    exit;
}

final class CustomFieldValueBag
{
    public const VERSION = 1;
    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,59}$/D';
    private const MAX_FIELDS = 500;
    private const MAX_BYTES = 1048576;

    /** @param array<string, string|int|float|bool|list<string>> $values */
    private function __construct(private array $values, private readonly bool $readable)
    {
    }

    public static function fromJson(?string $json): self
    {
        if ($json === null || trim($json) === '') {
            return new self([], true);
        }
        $decoded = strlen($json) <= self::MAX_BYTES ? json_decode($json, true, 8) : null;
        if (!is_array($decoded) || ($decoded['v'] ?? null) !== self::VERSION || !is_array($decoded['fields'] ?? null)) {
            return new self([], false);
        }

        $values = [];
        foreach ($decoded['fields'] as $key => $value) {
            if (count($values) < self::MAX_FIELDS && is_string($key) && self::isStorable($key, $value)) {
                $values[$key] = $value;
            }
        }

        return new self($values, true);
    }

    public function readable(): bool
    {
        return $this->readable;
    }

    /** @return array<string, string|int|float|bool|list<string>> Rohwerte, für die Ausgabe immer erst normalisieren */
    public function all(): array
    {
        return $this->values;
    }

    public function get(string $key): string|int|float|bool|array|null
    {
        return $this->values[$key] ?? null;
    }

    /** `null` entfernt den Wert. */
    public function set(string $key, string|int|float|bool|array|null $value): void
    {
        if ($value === null) {
            unset($this->values[$key]);
        } elseif (self::isStorable($key, $value)) {
            $this->values[$key] = $value;
        }
    }

    /** Passt der Stand in die Größe, die fromJson() wieder liest? */
    public function fits(): bool
    {
        return strlen((string) $this->toJson()) <= self::MAX_BYTES;
    }

    /** Kanonisches JSON (Schlüssel sortiert, damit gleiche Werte denselben Text ergeben) oder null ohne Werte. */
    public function toJson(): ?string
    {
        if ($this->values === []) {
            return null;
        }
        $values = $this->values;
        ksort($values, SORT_STRING);

        return json_encode(
            ['v' => self::VERSION, 'fields' => $values],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    private static function isStorable(string $key, mixed $value): bool
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            return false;
        }
        if (!is_array($value)) {
            return is_scalar($value);
        }

        return array_is_list($value) && array_filter($value, static fn (mixed $entry): bool => !is_string($entry)) === [];
    }
}
