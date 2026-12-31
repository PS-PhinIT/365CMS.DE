<?php
/**
 * Vergleichen, Abgleichen und Ablegen von Feldwerten einer Arbeitsfassung (4.5.0). Rechnet nur, ohne Datenbank.
 */

declare(strict_types=1);

namespace CMS\Services\Content\Drafts;

use CMS\Services\Content\EditVersionGuard;
use CMS\Services\EditorJs\EditorJsBlockIdentity;

if (!defined('ABSPATH')) {
    exit;
}

final class DraftFields
{
    private const STORED_DATE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/D';

    private const ENGLISH = '_en';

    /** Anhang an der Prüfsumme eines Werts, den es nur in der Arbeitsfassung gibt */
    public const MARK = '+';

    private function __construct()
    {
    }

    /** Name des englischen Feldes im Formular und in der Fassung; mit den Spalten der Inhaltstabelle hat er nichts zu tun. */
    public static function english(string $field): string
    {
        return $field . self::ENGLISH;
    }

    public static function isEnglish(string $field): bool
    {
        return str_ends_with($field, self::ENGLISH);
    }

    /** Wert ohne das, was Browser und Editor bei jedem Speichern anders schreiben; leere Einträge zählen wie fehlende. */
    public static function comparable(mixed $value): mixed
    {
        if (is_array($value)) {
            $entries = array_filter(array_map(self::comparable(...), $value), static fn (mixed $entry): bool => $entry !== '' && $entry !== []);
            if (array_is_list($value)) {
                return array_values($entries);
            }
            ksort($entries);

            return $entries;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        $text = trim(str_replace("\r\n", "\n", is_scalar($value) ? (string) $value : ''));

        $document = str_starts_with($text, '{') ? EditorJsBlockIdentity::content($text) : null;

        // Ein leerer Editor schickt ein Dokument ohne Blöcke.
        return $document === null ? $text : ($document['blocks'] === [] ? '' : $document);
    }

    /**
     * Werte als Text, je Zeile einer; Vorlagenfelder mit ihrem Namen.
     *
     * @param array<array-key, mixed> $values
     */
    public static function readable(array $values): string
    {
        $lines = [];
        foreach ($values as $name => $value) {
            if (is_array($value)) {
                foreach ($value as $key => $entry) {
                    $entry = is_array($entry) ? implode(', ', array_filter($entry, is_scalar(...))) : trim((string) (is_scalar($entry) ? $entry : ''));
                    $lines[] = $entry === '' ? '' : (is_int($key) ? $entry : $key . ': ' . $entry);
                }
            } else {
                $lines[] = trim((string) (is_scalar($value) ? $value : ''));
            }
        }

        return implode("\n", array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    /**
     * Alle Felder in Einheiten: die des Providers, dazu jedes übrige Feld für sich.
     *
     * @param string $locale `de` oder `en`: nur Einheiten dieser Sprache und gemeinsame
     * @return array<string, array{group: string, fields: list<string>}>
     */
    public static function units(DraftProvider $provider, string $locale = ''): array
    {
        $groups = [];
        foreach ($provider->fields() as $group => $fields) {
            $groups += array_fill_keys($fields, $group);
        }
        $units = [];
        foreach ($provider->units() as $name => $fields) {
            $units[$name] = ['group' => $groups[$fields[0]], 'fields' => $fields];
            $groups = array_diff_key($groups, array_flip($fields));
        }
        foreach ($groups as $field => $group) {
            $units[$field] = ['group' => $group, 'fields' => [$field]];
        }

        return $locale === '' ? $units : array_filter($units, static fn (array $unit): bool => in_array($unit['group'], [$locale, 'shared'], true));
    }

    /**
     * @param list<string> $names
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    public static function same(DraftProvider $provider, array $names, array $a, array $b): bool
    {
        foreach ($names as $field) {
            if ($provider->comparable($field, $a[$field] ?? null) !== $provider->comparable($field, $b[$field] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $fields */
    public static function version(DraftProvider $provider, DraftKey $key, array $fields): string
    {
        $parts = [];
        foreach ($provider->fields() as $names) {
            $values = [];
            foreach ($names as $field) {
                $values[$field] = $provider->comparable($field, $fields[$field] ?? null);
            }
            $parts[] = EditVersionGuard::fingerprint($values, (string) $key);
        }

        return implode('.', $parts);
    }

    /** Kurze Prüfsumme einer Einheit; daran erkennt der Server, welchen Wert ein Editorfenster zuletzt gelesen hat. */
    public static function checksum(DraftProvider $provider, DraftKey $key, array $unit, array $fields): string
    {
        $values = [];
        foreach ($unit['fields'] as $field) {
            $values[$field] = $provider->comparable($field, $fields[$field] ?? null);
        }

        return substr(EditVersionGuard::fingerprint($values, (string) $key), 0, 12);
    }

    /**
     * Prüfsummen aller Einheiten, wie das Fenster sie als gelesen meldet. Werte, die nur in der Arbeitsfassung stehen, tragen `MARK`.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $published
     * @return array<string, string>
     */
    public static function checksums(DraftProvider $provider, DraftKey $key, array $fields, array $published): array
    {
        return array_map(static fn (array $unit): string => self::checksum($provider, $key, $unit, $fields) . (self::same($provider, $unit['fields'], $fields, $published) ? '' : self::MARK), self::units($provider));
    }

    /**
     * Kennt das Fenster diesen Wert? Steht er nur in der Arbeitsfassung, muss es ihn auch als deren Änderung gelesen haben: Dass er früher
     * einmal veröffentlicht war, sagt nicht, dass er wieder erscheinen soll.
     *
     * @param string $read was das Fenster gelesen hat; leer: nichts
     * @param string $now Prüfsumme aus `checksums()`
     */
    public static function knows(string $read, string $now): bool
    {
        return $read === $now || $read === $now . self::MARK;
    }

    /** Prüfsumme beider Werte einer Frage „Arbeitsfassung oder veröffentlichte Fassung“; die Antwort gilt nur, solange sie noch stimmt. */
    public static function shown(DraftProvider $provider, DraftKey $key, array $unit, array $draft, array $published): string
    {
        return substr(hash('sha256', self::checksum($provider, $key, $unit, $draft) . self::checksum($provider, $key, $unit, $published)), 0, 12);
    }

    /**
     * Eingaben eines Editorfensters übernehmen, das je Einheit den gelesenen Stand nennt. Eine Einheit gilt nur dann als eigene Änderung,
     * wenn ihr Wert von dem abweicht, was das Fenster gelesen hat; sonst bleibt der gespeicherte. Zeigt das Fenster einen Wert, den es nur
     * in der Arbeitsfassung gab, und gilt dort inzwischen der veröffentlichte, stünde er danach nirgends mehr: Auch das ist ein Widerspruch.
     * Dasselbe gilt für einen Wert, den die Person selbst gesichert hat, egal welcher jetzt dort steht.
     * Welche Werte das Fenster kennt, sagt `knows()`; dazu kommen die, die jemand darin selbst eingegeben hat.
     *
     * @param array<string, array{group: string, fields: list<string>}> $units Einheiten, zu denen die Eingaben zählen
     * @param array<string, mixed> $current gespeicherter Stand
     * @param array<string, mixed> $input
     * @param array<string, string> $read
     * @param array<string, mixed> $published veröffentlichter Stand; ohne Arbeitsfassung derselbe wie `$current`
     * @param array<string, string> $own Prüfsummen der Werte, die diese Person zuletzt selbst gesichert hat
     * @return array{fields: array<string, mixed>, conflicts: list<string>, seen: list<string>} `seen`: Einheiten, deren neuer Wert dem Fenster bekannt ist
     */
    public static function mergeRead(DraftProvider $provider, DraftKey $key, array $units, array $current, array $input, array $read, array $published, array $own = []): array
    {
        $fields = $current;
        $conflicts = [];
        $seen = [];
        $now = self::checksums($provider, $key, $current, $published);
        foreach (self::units($provider) as $name => $unit) {
            $value = rtrim($read[$name] ?? '', self::MARK);
            $known = self::knows($read[$name] ?? '', $now[$name]);
            $mine = isset($units[$name]) && array_intersect_key($input, array_flip($unit['fields'])) !== [] ? self::pick($unit['fields'], $input, $current) : null;
            $same = $mine !== null && self::same($provider, $unit['fields'], $mine, $current);
            $lost = $value !== ($read[$name] ?? '') && $mine !== null && (($own[$name] ?? null) === $value || self::withdrawn($provider, $unit['fields'], $mine, $current, $published));
            $typed = $mine !== null && $value !== self::checksum($provider, $key, $unit, $mine);
            if ($mine !== null && !$same && ($lost || $typed)) {
                if (!$known) {
                    $conflicts[] = $name;
                    continue;
                }
                $fields = array_replace($fields, $mine);
            }
            if ($known || ($same && $typed)) {
                $seen[] = $name;
            }
        }

        return ['fields' => $fields, 'conflicts' => $conflicts, 'seen' => $seen];
    }

    /**
     * Weicht ein Wert des Fensters von dem ab, was jetzt gilt, und das ist der veröffentlichte? Eigene Felder zählen einzeln: Eine Änderung
     * an einem sagt nichts über die anderen.
     *
     * @param list<string> $names
     * @param array<string, mixed> $mine
     * @param array<string, mixed> $current
     * @param array<string, mixed> $published
     */
    private static function withdrawn(DraftProvider $provider, array $names, array $mine, array $current, array $published): bool
    {
        if (self::same($provider, $names, $current, $published)) {
            return true;
        }
        foreach ($names as $field) {
            [$own, $now, $live] = self::entries($provider, $field, $mine, $current, $published);
            foreach (array_keys($own + $now) as $entry) {
                if (($own[$entry] ?? null) !== ($now[$entry] ?? null) && ($now[$entry] ?? null) === ($live[$entry] ?? null)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Ausgangsstand nach dem Speichern. Ist ein Wert wieder der von damals, obwohl der veröffentlichte inzwischen ein anderer ist, gälte er
     * beim nächsten Abgleich als nicht angefasst und ginge verloren. Ausgangsstand ist dann der Wert, den die Eingabe ersetzt hat; damit
     * bleibt es bei der Frage.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $before Fassung vor der Eingabe
     * @param array<string, mixed> $fields Fassung danach
     * @param array<string, mixed> $published
     * @return array<string, mixed>
     */
    public static function keepOpen(DraftProvider $provider, array $base, array $before, array $fields, array $published): array
    {
        foreach (self::units($provider) as ['fields' => $names]) {
            if (self::same($provider, $names, $fields, $published)) {
                continue;
            }
            if (self::same($provider, $names, $fields, $base)) {
                $base = array_replace($base, self::pick($names, $before, $base));
                continue;
            }
            foreach ($names as $field) {
                [$own, $start, $live] = self::entries($provider, $field, $fields, $base, $published);
                foreach (array_keys($live + $start) as $entry) {
                    if (($own[$entry] ?? null) === ($start[$entry] ?? null) && ($own[$entry] ?? null) !== ($live[$entry] ?? null)) {
                        $base[$field] = [$entry => $before[$field][$entry] ?? ''] + (is_array($base[$field] ?? null) ? $base[$field] : []);
                    }
                }
            }
        }

        return $base;
    }

    /**
     * Vergleichswerte eines Felds, das selbst aus benannten Werten besteht (eigene Felder, Vorlagenfelder); leer bei allen anderen.
     *
     * @param array<string, mixed> ...$stands
     * @return list<array<string, mixed>> je Stand Name => Wert
     */
    private static function entries(DraftProvider $provider, string $field, array ...$stands): array
    {
        $values = array_map(static fn (array $fields): mixed => $provider->comparable($field, $fields[$field] ?? null), $stands);
        $named = array_filter($values, static fn (mixed $value): bool => is_array($value) && !array_is_list($value)) !== [];

        return array_map(static fn (mixed $value): array => $named && is_array($value) ? $value : [], $values);
    }

    /**
     * Zwei Änderungen am selben Ausgangsstand zusammenführen. Haben beide Seiten dieselbe Einheit verschieden geändert, bleibt „ours“
     * stehen und die Einheit gilt als Konflikt. Felder, die „theirs“ nicht nennt, hat es nicht geändert.
     *
     * @param array<string, array{group: string, fields: list<string>}> $units
     * @param array<string, mixed> $ancestor
     * @param array<string, mixed> $ours
     * @param array<string, mixed> $theirs
     * @return array{fields: array<string, mixed>, conflicts: list<string>}
     */
    public static function merge(DraftProvider $provider, array $units, array $ancestor, array $ours, array $theirs): array
    {
        $fields = $ours;
        $conflicts = [];
        foreach ($units as $name => $unit) {
            $other = self::pick($unit['fields'], $theirs, $ancestor);
            if (self::same($provider, $unit['fields'], $other, $ancestor) || self::same($provider, $unit['fields'], $other, $ours)) {
                continue;
            }
            if (self::same($provider, $unit['fields'], $ours, $ancestor)) {
                $fields = array_replace($fields, $other);
            } else {
                $conflicts[] = $name;
            }
        }

        return ['fields' => $fields, 'conflicts' => $conflicts];
    }

    /**
     * Werte dieser Felder, fehlende aus dem Rückfall.
     *
     * @param list<string> $names
     * @param array<string, mixed> $values
     * @param array<string, mixed> $fallback
     * @return array<string, mixed>
     */
    public static function pick(array $names, array $values, array $fallback): array
    {
        $picked = [];
        foreach ($names as $field) {
            $picked[$field] = array_key_exists($field, $values) ? $values[$field] : ($fallback[$field] ?? '');
        }

        return $picked;
    }

    /**
     * Zeitpunkte mit Zonenabstand ablegen: Wechselt die Website die Zeitzone, bleibt es derselbe Zeitpunkt. Was sich nicht als Datum
     * lesen lässt, bleibt stehen.
     *
     * @param array<string, ?string> $dates Datumsfeld => Uhrzeitfeld
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public static function pack(array $dates, array $fields): array
    {
        foreach ($dates as $day => $time) {
            $text = static fn (?string $field): string => $field !== null && is_scalar($fields[$field] ?? null) ? trim((string) $fields[$field]) : '';
            $clock = $text($time) !== '' ? substr($text($time), 0, 5) : '00:00';
            $moment = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $text($day) . ' ' . $clock);
            if ($moment === false || $moment->format('Y-m-d H:i') !== $text($day) . ' ' . $clock) {
                continue;
            }
            $fields[$day] = $moment->format(DATE_ATOM);
            unset($fields[$time ?? '']);
        }

        return $fields;
    }

    /**
     * @param array<string, ?string> $dates
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public static function unpack(array $dates, array $fields): array
    {
        $zone = new \DateTimeZone(date_default_timezone_get());
        foreach ($dates as $day => $time) {
            $stored = $fields[$day] ?? null;
            if (!is_string($stored) || preg_match(self::STORED_DATE, $stored) !== 1) {
                continue;
            }
            $moment = (new \DateTimeImmutable($stored))->setTimezone($zone);
            $fields[$day] = $moment->format('Y-m-d');
            if ($time !== null) {
                $fields[$time] = $moment->format('H:i');
            }
        }

        return $fields;
    }
}
