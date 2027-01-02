<?php
/**
 * Zeitangabe an einem Inhalt mit Zugriffsregel (4.6.2, D46-53): frei ab Tag X der Mitgliedschaft, für Y Tage. Die Regel sagt, wer liest;
 * die Zeitangabe sagt, wann.
 *
 *   $schedule = AccessSchedule::ofRow($post);
 *   $schedule->isOpen($term->day());
 *   $schedule->state($terms);      // offen? sonst das früheste Datum; bei mehreren Mitgliedschaften genügt eine offene
 *
 * Tag 0 ist der Tag des Beginns, ein Tag beginnt um 0:00 Uhr in der Zeitzone der Website. „Für 30 Tage“ heißt: am 30. Tag noch offen, am
 * 31. um 0:00 Uhr zu. Ab Tag 0 ohne Ende heißt: keine Zeitangabe. Ist der Beginn der Mitgliedschaft unbekannt, bleibt ein Inhalt mit
 * Zeitangabe gesperrt. Gespeichert wird keine Freigabe, gerechnet wird bei jedem Aufruf (D46-54).
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Access;

use CMS\Services\OptionStore;

if (!defined('ABSPATH')) {
    exit;
}

final readonly class AccessSchedule
{
    /** Spalten in `posts`, `pages` und `content_entries` */
    public const AFTER = 'access_after_days';
    public const FOR = 'access_for_days';

    /** Größter Wert beider Angaben, zehn Jahre */
    public const MAX_DAYS = 3650;

    public function __construct(
        /** Frei ab diesem Tag */
        public int $after = 0,
        /** Frei für so viele Tage; null = ohne Ende */
        public ?int $for = null,
    ) {
    }

    /** @param array<string, mixed> $row Zeile mit den beiden Spalten; fehlen sie, gibt es keine Zeitangabe */
    public static function ofRow(array $row): self
    {
        return new self(max(0, (int) ($row[self::AFTER] ?? 0)), ($row[self::FOR] ?? null) === null ? null : max(0, (int) $row[self::FOR]));
    }

    /**
     * Formularwerte lesen. Leer heißt beim ersten „sofort“, beim zweiten „ohne Ende“.
     *
     * @return self|null null: kein gültiger Wert
     */
    public static function parse(mixed $after, mixed $for): ?self
    {
        $numbers = [];
        foreach ([[$after, 0], [$for, 1]] as [$value, $min]) {
            $value = is_scalar($value) || $value === null ? trim((string) $value) : '-';
            if ($value === '') {
                $numbers[] = null;
            } elseif (preg_match('/^\d{1,4}$/D', $value) === 1 && (int) $value >= $min && (int) $value <= self::MAX_DAYS) {
                $numbers[] = (int) $value;
            } else {
                return null;
            }
        }

        return new self($numbers[0] ?? 0, $numbers[1]);
    }

    /**
     * Werte für die Spalten; ohne Zeitangabe beide NULL.
     *
     * @return array{access_after_days: int|null, access_for_days: int|null}
     */
    public function columns(): array
    {
        return [self::AFTER => $this->after > 0 ? $this->after : null, self::FOR => $this->for];
    }

    /** Ab Tag 0 ohne Ende ist keine Zeitangabe: Dann entscheidet nur die Regel. */
    public function isSet(): bool
    {
        return $this->after > 0 || $this->for !== null;
    }

    public function equals(self $other): bool
    {
        return $this->after === $other->after && $this->for === $other->for;
    }

    /** Ist der Inhalt an diesem Tag der Mitgliedschaft frei? null = Beginn unbekannt */
    public function isOpen(?int $day): bool
    {
        return !$this->isSet() || ($day !== null && $day >= $this->after && ($this->for === null || $day < $this->after + $this->for));
    }

    /**
     * Öffnet diese Angabe an irgendeinem Tag, an dem die andere noch oder wieder geschlossen ist?
     */
    public function isLooserThan(self $other): bool
    {
        if (!$other->isSet()) {
            return false;
        }

        return !$this->isSet() || $this->after < $other->after || ($other->for !== null && ($this->for === null || $this->after + $this->for > $other->after + $other->for));
    }

    /**
     * Stand für mehrere Mitgliedschaften; eine offene genügt.
     *
     * @param list<MembershipTerm> $terms erfüllte Bedingungen
     * @param string|null $now `Y-m-d H:i:s` in Ortszeit
     * @return array{open: bool, opens: string, closes: string} Daten als `Y-m-d`, '' = keins: `opens` das früheste künftige, `closes` der
     *     erste Tag, an dem der Inhalt zu ist (offen) oder war (abgelaufen)
     */
    public function state(array $terms, ?string $now = null): array
    {
        $open = false;
        $opens = [];
        $windows = [];
        foreach ($terms as $term) {
            $day = $term->day($now);
            if ($day === null) {
                $open = $open || $this->isOpen(null);
                continue;
            }
            $window = [(string) $term->dateOfDay($this->after), $this->for === null ? null : (string) $term->dateOfDay($this->after + $this->for)];
            $windows[] = [...$window, $this->isOpen($day)];
            $open = $open || $this->isOpen($day);
            if ($day < $this->after) {
                $opens[] = $window[0];
            }
        }
        if (!$open) {
            $ends = array_filter(array_column($windows, 1), is_string(...));

            return ['open' => false, 'opens' => $opens === [] ? '' : min($opens), 'closes' => $opens === [] && $ends !== [] ? max($ends) : ''];
        }

        return ['open' => true, 'opens' => '', 'closes' => $this->isSet() ? self::end($windows) : ''];
    }

    /**
     * Ende des offenen Zeitraums. Schließt eine andere Mitgliedschaft lückenlos an, zählt ihr Ende.
     *
     * @param list<array{0: string, 1: string|null, 2: bool}> $windows
     */
    private static function end(array $windows): string
    {
        $end = '';
        foreach ($windows as [, $closes, $open]) {
            if ($open) {
                if ($closes === null) {
                    return '';
                }
                $end = max($end, $closes);
            }
        }
        do {
            $before = $end;
            foreach ($windows as [$opens, $closes]) {
                if ($opens <= $end) {
                    $end = max($end, (string) $closes);
                }
            }
        } while ($end !== $before);

        return $end;
    }

    /**
     * Bedingung „an einem dieser Tage der Mitgliedschaft frei“, ohne Platzhalter.
     *
     * @param string $column Alias mit Punkt oder ''
     * @param list<int> $days
     */
    public static function sql(string $column, array $days): string
    {
        $after = "COALESCE({$column}" . self::AFTER . ', 0)';
        $for = $column . self::FOR;
        $parts = ["({$after} = 0 AND {$for} IS NULL)"];
        foreach ($days as $day) {
            if ($day >= 0) {
                $parts[] = "({$after} <= {$day} AND ({$for} IS NULL OR {$after} + {$for} > {$day}))";
            }
        }

        return count($parts) === 1 ? $parts[0] : '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * Bedingung „geht für eine dieser Mitgliedschaften später auf“.
     *
     * @param list<int> $days
     */
    public static function laterSql(string $column, array $days): string
    {
        return 'CAST(COALESCE(' . $column . self::AFTER . ', 0) AS SIGNED) > ' . min($days);
    }

    /**
     * Ausdruck für die Tage bis zur frühesten Freigabe; gilt, wo laterSql() zutrifft.
     *
     * @param list<int> $days
     */
    public static function waitSql(string $column, array $days): string
    {
        $after = 'CAST(COALESCE(' . $column . self::AFTER . ', 0) AS SIGNED)';
        rsort($days);
        $cases = '';
        foreach ($days as $day) {
            $cases .= " WHEN {$after} > {$day} THEN {$after} - ({$day})";
        }

        return "CASE{$cases} ELSE 0 END";
    }

    /** „ab Tag 7, für 30 Tage“; leer ohne Zeitangabe. */
    public function label(?string $locale = null): string
    {
        $parts = [];
        if ($this->after > 0) {
            $parts[] = AccessText::get('schedule.label_after', ['day' => $this->after], $locale);
        }
        if ($this->for !== null) {
            $parts[] = AccessText::get($this->for === 1 ? 'schedule.label_for_one' : 'schedule.label_for', ['count' => $this->for], $locale);
        }

        return implode(', ', $parts);
    }

    /** Datum aus `Y-m-d` in der Schreibweise der Website; der Tag allein braucht keine Zeitzone. */
    public static function date(string $date, int $offset = 0, ?string $locale = null): string
    {
        if ($date === '') {
            return '';
        }

        return gmdate(self::dateFormat($locale), (int) strtotime($date . ' UTC') + $offset * 86400);
    }

    /** Schreibweise der Website, sonst die der Sprache; immer aus d, m und Y. Weitere Sprachen zeigen die deutschen Texte, also auch deren Datum. */
    public static function dateFormat(?string $locale = null): string
    {
        $format = (string) OptionStore::getInstance()->get('date_format', '');

        return in_array($format, ['d.m.Y', 'Y-m-d', 'm/d/Y', 'd/m/Y'], true) ? $format : ($locale === 'en' ? 'Y-m-d' : 'd.m.Y');
    }
}
