<?php
/**
 * Abgeglichene Felder eines verbundenen Downloads (4.5.3, D45-70): Prüfsummen und die eine Feldprüfung für Abgleich und Editor.
 *
 * Gemerkt wird je Feld der SHA-256 des Werts, wie er in der Datenbank steht. Hat der heutige Wert dieselbe Prüfsumme, hat ihn niemand
 * geändert, und der Abgleich darf ihn ersetzen. Ein geleertes Feld gilt als geändert. Schlagwörter zählen als sortierte Menge ihrer Slugs.
 *
 * @package CMSv2\Core\Services\Downloads\Github
 */

declare(strict_types=1);

namespace CMS\Services\Downloads\Github;

if (!defined('ABSPATH')) {
    exit;
}

final class SourceFields
{
    /** Felder des Eintrags, die der Abgleich füllt. */
    public const ITEM = ['summary', 'license', 'tags'];
    /** Felder einer Version */
    public const VERSION = ['version', 'release_date', 'changelog', 'external_url'];
    /** Nur gemerkt, solange der Abgleich den Eintrag archiviert hat. */
    public const STATUS = 'status';
    /** Die vom Abgleich gesetzte aktuelle Version (Nummer der Zeile) */
    public const CURRENT = 'current';
    /** Steht anstelle einer Prüfsumme, wenn der Wert nie von GitHub kam: Das Feld gehört dem Betreiber. */
    public const OWN = '';

    private function __construct()
    {
    }

    public static function hash(string $field, mixed $value): string
    {
        if ($field === 'tags') {
            $slugs = array_values(array_unique(array_map('strval', is_array($value) ? $value : [])));
            sort($slugs, SORT_STRING);
            $value = implode("\n", $slugs);
        }

        return hash('sha256', is_scalar($value) ? (string) $value : '');
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    public static function hashes(array $values): array
    {
        $hashes = [];
        foreach ($values as $field => $value) {
            $hashes[$field] = self::hash($field, $value);
        }

        return $hashes;
    }

    /**
     * Heutige Werte des Eintrags
     *
     * @param array<string, mixed> $row Zeile aus `downloads_items`
     * @param list<string> $tags Slugs der Schlagwörter
     * @return array{summary: string, license: string, tags: list<string>, status: string}
     */
    public static function ofItem(array $row, array $tags): array
    {
        return ['summary' => (string) ($row['summary'] ?? ''), 'license' => (string) ($row['license'] ?? ''), 'tags' => $tags, self::STATUS => (string) ($row['status'] ?? '')];
    }

    /**
     * @param array<string, mixed> $row Zeile aus `downloads_versions`
     * @return array{version: string, release_date: string, changelog: string, external_url: string}
     */
    public static function ofVersion(array $row): array
    {
        return ['version' => (string) ($row['version'] ?? ''), 'release_date' => (string) ($row['release_date'] ?? ''), 'changelog' => (string) ($row['changelog'] ?? ''), 'external_url' => (string) ($row['external_url'] ?? '')];
    }

    /** Hat der Betreiber das Feld seit dem letzten Schreiben geändert? Ohne gemerkte Prüfsumme gehört es ihm. */
    public static function isOwn(string $field, mixed $current, ?string $written): bool
    {
        return $written === null || $written === self::OWN || !hash_equals($written, self::hash($field, $current));
    }

    /**
     * Was darf der Abgleich schreiben?
     *
     * @param array<string, string> $written gemerkte Prüfsummen
     * @param array<string, mixed> $current heutige Werte
     * @param array<string, mixed> $desired Werte von GitHub, bereinigt wie beim Speichern
     * @return array{write: list<string>, kept: list<string>, settled: list<string>} `kept`: eigene Änderung, `settled`: eigener Wert ist inzwischen gleich dem von GitHub
     */
    public static function diff(array $written, array $current, array $desired): array
    {
        $result = ['write' => [], 'kept' => [], 'settled' => []];
        foreach ($desired as $field => $value) {
            $same = self::hash($field, $value) === self::hash($field, $current[$field] ?? '');
            $own = self::isOwn($field, $current[$field] ?? '', $written[$field] ?? null);
            if (!$same) {
                $result[$own ? 'kept' : 'write'][] = $field;
            } elseif ($own) {
                $result['settled'][] = $field;
            }
        }

        return $result;
    }

    /**
     * Was darf der Editor schreiben? Verglichen wird nach der Bereinigung.
     *
     * @param array<string, mixed> $opened Feld => Prüfsumme beim Öffnen; Felder ohne Angabe schreibt der Editor wie bisher
     * @param array<string, mixed> $current heutige Werte
     * @param array<string, mixed> $input eingegebene Werte, bereinigt; nur mitgeschickte Felder
     * @return array{unchanged: list<string>, conflicts: array<string, array{yours: mixed, current: mixed, current_hash: string}>}
     */
    public static function edited(array $opened, array $current, array $input): array
    {
        $result = ['unchanged' => [], 'conflicts' => []];
        foreach ($input as $field => $value) {
            $before = $opened[$field] ?? null;
            if (!is_string($before) || preg_match('/^[0-9a-f]{64}\z/', $before) !== 1) {
                continue;
            }
            $now = self::hash($field, $current[$field] ?? '');
            $new = self::hash($field, $value);
            if ($new === $before || $new === $now) {
                $result['unchanged'][] = $field;
            } elseif ($now !== $before) {
                $result['conflicts'][$field] = ['yours' => $value, 'current' => $current[$field] ?? '', 'current_hash' => $now];
            }
        }

        return $result;
    }
}
