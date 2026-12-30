<?php
/**
 * Bedingte Anzeige von Feldern (4.4.0, V44-09 und V44-10): „Feld zeigen, wenn …“ für eigene Felder und Kontaktformulare.
 *
 * Format: `{"match":"all"|"any","rules":[{"field":"schluessel","op":"equals","value":"…"}]}`.
 * Der Server entscheidet; `js/field-conditions.js` wertet dieselben Regeln für die Anzeige aus (gleiche Fälle in der Suite
 * `custom-fields`). Ein ausgeblendetes Feld zählt für andere Regeln als leer. Verweisen Felder im Kreis aufeinander, gilt das
 * Feld, bei dem sich der Kreis schließt, als sichtbar.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services;

if (!defined('ABSPATH')) {
    exit;
}

final class FieldConditions
{
    public const MAX_RULES = 10;

    /** @var array<string, string> Kennung => Bezeichnung im Admin */
    public const OPERATORS = [
        'equals' => 'ist gleich',
        'not_equals' => 'ist nicht gleich',
        'contains' => 'enthält',
        'not_contains' => 'enthält nicht',
        'greater' => 'ist größer als',
        'less' => 'ist kleiner als',
        'not_empty' => 'ist ausgefüllt',
        'empty' => 'ist leer',
    ];

    /**
     * Regeln in die gespeicherte Form bringen. Unvollständige Regeln entfallen; ohne Regel null (immer sichtbar).
     *
     * @param mixed $raw Zuordnung wie im Format oder deren JSON
     * @return array{match: string, rules: list<array{field: string, op: string, value: string}>}|null
     */
    public static function normalize(mixed $raw): ?array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true, 6);
        }
        if (!is_array($raw) || !is_array($raw['rules'] ?? null)) {
            return null;
        }

        $rules = [];
        foreach ($raw['rules'] as $rule) {
            $field = is_array($rule) && is_string($rule['field'] ?? null) ? trim($rule['field']) : '';
            $operator = is_array($rule) && is_string($rule['op'] ?? null) ? $rule['op'] : '';
            if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $field) !== 1 || !isset(self::OPERATORS[$operator])) {
                continue;
            }
            $value = is_scalar($rule['value'] ?? null) ? (string) $rule['value'] : '';
            $value = in_array($operator, ['empty', 'not_empty'], true) ? '' : mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value)), 0, 200);
            $rules[] = ['field' => $field, 'op' => $operator, 'value' => $value];
            if (count($rules) >= self::MAX_RULES) {
                break;
            }
        }

        return $rules !== [] ? ['match' => ($raw['match'] ?? '') === 'any' ? 'any' : 'all', 'rules' => $rules] : null;
    }

    /**
     * Sichtbarkeit aller Felder.
     *
     * @param array<string, array{match: string, rules: list<array{field: string, op: string, value: string}>}|null> $conditions Schlüssel => Regeln
     * @param array<string, mixed> $values Schlüssel => Wert (Text, Zahl, Ja/Nein oder Liste)
     * @return array<string, bool>
     */
    public static function visible(array $conditions, array $values): array
    {
        $visible = [];
        $resolve = static function (string $key) use (&$resolve, &$visible, $conditions, $values): bool {
            if (isset($visible[$key])) {
                return $visible[$key];
            }
            $set = $conditions[$key] ?? null;
            // Vorläufig sichtbar: Kommt die Auswertung im Kreis zurück, endet sie hier.
            $visible[$key] = true;
            if ($set === null) {
                return true;
            }
            $result = $set['match'] !== 'any';
            foreach ($set['rules'] as $rule) {
                $value = $resolve($rule['field']) ? ($values[$rule['field']] ?? null) : null;
                if (self::matches($rule['op'], $value, $rule['value']) !== $result) {
                    $result = !$result;
                    break;
                }
            }

            return $visible[$key] = $result;
        };
        foreach (array_keys($conditions) as $key) {
            $resolve((string) $key);
        }

        return array_intersect_key($visible, $conditions);
    }

    private static function matches(string $operator, mixed $value, string $expected): bool
    {
        $entries = [];
        foreach (is_array($value) ? $value : [$value] as $entry) {
            $text = $entry === true ? '1' : (is_scalar($entry) && $entry !== false ? trim((string) $entry) : '');
            if ($text !== '') {
                $entries[] = $text;
            }
        }
        $fold = static fn (string $text): string => mb_strtolower($text, 'UTF-8');
        $number = static function (string $text): ?float {
            $text = str_replace(',', '.', $text);

            return preg_match('/^-?\d+(?:\.\d+)?$/', $text) === 1 ? (float) $text : null;
        };
        $any = static function (callable $test) use ($entries): bool {
            foreach ($entries as $entry) {
                if ($test($entry)) {
                    return true;
                }
            }

            return false;
        };
        $equals = static fn (string $entry): bool => $fold($entry) === $fold($expected)
            || ($number($entry) !== null && $number($entry) === $number($expected));
        $contains = static fn (string $entry): bool => is_array($value) ? $equals($entry) : ($expected !== '' && str_contains($fold($entry), $fold($expected)));
        // Datum und Uhrzeit (JJJJ-MM-TT, HH:MM) lassen sich als Text vergleichen.
        $compare = static fn (string $entry): int => $number($entry) !== null && $number($expected) !== null
            ? $number($entry) <=> $number($expected)
            : strcmp($entry, $expected);

        return match ($operator) {
            'equals' => $expected === '' ? $entries === [] : $any($equals),
            'not_equals' => $expected === '' ? $entries !== [] : !$any($equals),
            'contains' => $any($contains),
            'not_contains' => !$any($contains),
            'greater' => $any(static fn (string $entry): bool => $compare($entry) > 0),
            'less' => $any(static fn (string $entry): bool => $compare($entry) < 0),
            'empty' => $entries === [],
            'not_empty' => $entries !== [],
            default => false,
        };
    }
}
