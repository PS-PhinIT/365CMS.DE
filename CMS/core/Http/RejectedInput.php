<?php
/**
 * Ungültige Formulareingaben beim Speichern von Einstellungen (4.4.4).
 *
 * Eine nicht verwertbare Eingabe ersetzt keinen gültigen gespeicherten Wert mehr: `keep()` behält den bisherigen Wert, und
 * `note()` nennt die betroffenen Felder in der Erfolgsmeldung. Vorher wurde der Wert still geleert und „gespeichert“ gemeldet.
 *
 * @package CMSv2\Core\Http
 */

declare(strict_types=1);

namespace CMS\Http;

if (!defined('ABSPATH')) {
    exit;
}

final class RejectedInput
{
    /** @var list<string> */
    private array $labels = [];

    /** Bereinigter Wert; blieb von einer nicht leeren Eingabe nichts übrig, der bisherige Wert. */
    public function keep(string $label, mixed $raw, string $clean, string $previous): string
    {
        if ($clean !== '' || trim(is_scalar($raw) ? (string) $raw : '') === '') {
            return $clean;
        }
        $this->reject($label);

        return $previous;
    }

    /**
     * Ganzzahl aus einem Zahlenfeld, auf den erlaubten Bereich begrenzt (4.4.6). Leer oder keine Zahl: der bisherige Wert, und
     * das Feld steht in der Meldung; vorher galt ein geleertes Feld als 0 und damit als Untergrenze. Fehlt das Feld ganz (null),
     * bleibt der bisherige Wert ohne Hinweis.
     */
    public function number(string $label, mixed $raw, int $min, int $max, int $previous): int
    {
        if ($raw === null) {
            return $previous;
        }
        $text = is_scalar($raw) ? trim((string) $raw) : '';
        if (preg_match('/^[+-]?\d+$/D', $text) !== 1) {
            $this->reject($label);

            return $previous;
        }

        return max($min, min($max, (int) $text));
    }

    /**
     * Dasselbe für rohe Formulardaten, deren Grenzen erst der Empfänger setzt (4.4.6): Ein geleertes oder unbrauchbares Zahlenfeld
     * bekommt den bisherigen Wert.
     *
     * @param array<string, mixed>  $input
     * @param array<string, mixed>  $previous bisherige Werte unter denselben Namen
     * @param array<string, string> $labels   Feldname => Beschriftung in der Meldung
     * @return array<string, mixed>
     */
    public function numbers(array $input, array $previous, array $labels): array
    {
        foreach ($labels as $name => $label) {
            if (isset($input[$name])) {
                $input[$name] = (string) $this->number($label, $input[$name], PHP_INT_MIN, PHP_INT_MAX, (int) ($previous[$name] ?? 0));
            }
        }

        return $input;
    }

    /** Farbe `#rrggbb`, klein geschrieben; alles andere (auch ein leeres Feld) behält den bisherigen Wert (4.4.6). */
    public function color(string $label, mixed $raw, string $previous): string
    {
        if ($raw === null) {
            return $previous;
        }
        $text = is_scalar($raw) ? trim((string) $raw) : '';
        if (preg_match('/^#[0-9a-f]{6}$/iD', $text) === 1) {
            return strtolower($text);
        }
        $this->reject($label);

        return $previous;
    }

    public function reject(string $label): void
    {
        if (!in_array($label, $this->labels, true)) {
            $this->labels[] = $label;
        }
    }

    public function isEmpty(): bool
    {
        return $this->labels === [];
    }

    /** Hinweis für die Meldung, mit führendem Leerzeichen; leer, wenn alles übernommen wurde. */
    public function note(): string
    {
        return $this->labels === []
            ? ''
            : ' ' . str_replace('{fields}', implode(', ', $this->labels), (string) __('admin.settings.rejected_input'));
    }

    /** @return array{success: true, type: string, message: string} */
    public function result(string $message): array
    {
        return ['success' => true, 'type' => $this->isEmpty() ? 'success' : 'warning', 'message' => $message . $this->note()];
    }
}
