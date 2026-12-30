<?php
/**
 * Rechte-Matrizen (Rollen, Forenrechte): nur geänderte Zellen übernehmen (4.4.6).
 *
 * Vorher schickte das Formular jede Zelle als eigenes Feld, und das Modul schrieb die ganze Matrix neu. Ab `max_input_vars` (Standard
 * 1000) schnitt PHP den Rest ohne Meldung ab und die fehlenden Rechte gingen verloren; ein länger offener Tab nahm außerdem
 * inzwischen angelegten Rollen alle Rechte.
 *
 * - Mit JavaScript (`assets/js/admin-matrix-form.js`) kommen nur die Änderungen, als ein Feld `matrix_changes`:
 *   JSON-Liste aus [Zeile, Spalte, Wert].
 * - Ohne JavaScript kommen alle Zellen. Vor der Matrix stehen `matrix_rows` und `matrix_columns` (was die Seite gezeigt hat), nach ihr
 *   `matrix_end`. Fehlt dieses letzte Feld, kam das Formular gekürzt an und wird abgelehnt.
 *
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS\Http;

use CMS\Json;

if (!defined('ABSPATH')) {
    exit;
}

final class MatrixForm
{
    /**
     * @param array<string, mixed> $post
     * @param string               $field Name der Zellen: `$field[Zeile][Spalte]`
     * @return list<array{0: string, 1: string, 2: string}>|null Zeile, Spalte, Wert ('' = nicht gesendet); null = unvollständig
     */
    public static function cells(array $post, string $field): ?array
    {
        $json = $post['matrix_changes'] ?? null;
        $cells = [];
        if (is_string($json) && $json !== '') {
            $changes = json_decode($json, true);
            if (!is_array($changes)) {
                return null;
            }
            foreach ($changes as $change) {
                if (is_array($change) && is_string($change[0] ?? null) && is_string($change[1] ?? null) && is_string($change[2] ?? null)) {
                    $cells[] = [$change[0], $change[1], $change[2]];
                }
            }

            return $cells;
        }

        if (!isset($post['matrix_end'])) {
            return null;
        }
        $names = static fn (string $key): array => array_filter(Json::decodeArray((string) ($post[$key] ?? ''), []), is_string(...));
        $columns = $names('matrix_columns');
        foreach ($names('matrix_rows') as $row) {
            foreach ($columns as $column) {
                $value = $post[$field][$row][$column] ?? '';
                $cells[] = [$row, $column, is_string($value) ? $value : ''];
            }
        }

        return $cells;
    }

    /**
     * Felder vor der Matrix.
     *
     * @param list<string> $rows
     * @param list<string> $columns
     */
    public static function head(array $rows, array $columns): string
    {
        $input = static fn (string $name, string $value): string => '<input type="hidden" name="' . $name . '" value="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '">';

        return $input('matrix_changes', '')
            . $input('matrix_rows', (string) json_encode($rows, JSON_UNESCAPED_UNICODE))
            . $input('matrix_columns', (string) json_encode($columns, JSON_UNESCAPED_UNICODE));
    }

    /** Letztes Feld des Formulars. */
    public static function tail(): string
    {
        return '<input type="hidden" name="matrix_end" value="1">';
    }

    /** Meldung zu `cells() === null`. */
    public static function incompleteMessage(): string
    {
        return (string) __('admin.matrix.error.incomplete');
    }
}
