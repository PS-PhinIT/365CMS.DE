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
