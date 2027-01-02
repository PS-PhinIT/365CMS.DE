<?php
declare(strict_types=1);

namespace CMS\Services\Schema;

use CMS\Database;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Schema v36 (4.6.0): Format, Regelstand und XML-Datei der E-Rechnung an `invoices`. Keine neue Tabelle.
 *
 * Vorhandene Rechnungen behalten NULL und bleiben einfache PDF. Fehlen die Spalten, arbeitet InvoiceService wie in 4.5.4 und lehnt das
 * Einschalten ab (InvoiceService::einvoiceAvailable()).
 */
final class SchemaV36
{
    /** @var array<string, array<string, string>> Tabelle => Spalte => Definition wie im CREATE, immer am Tabellenende */
    public const COLUMNS = [
        'invoices' => [
            'einvoice_format' => 'VARCHAR(20) NULL',
            'einvoice_version' => 'VARCHAR(20) NULL',
            'xml_path' => 'VARCHAR(255) NULL',
            'xml_sha256' => 'CHAR(64) NULL',
        ],
    ];

    /** Filter der Rechnungsliste nach Format. */
    public const INDEX = ['idx_invoices_einvoice', 'einvoice_format, issued_at'];

    /** Beschreibung der Tabelle wie im CREATE; bis v35 nannte sie zehn Jahre. */
    public const COMMENT = 'Rechnungen und Storno-Rechnungen (unveränderlich, 8 Jahre)';

    private function __construct()
    {
    }

    /**
     * Fehlende Spalten und den Index ergänzen. Wiederholbar; ohne die Tabelle geschieht nichts.
     *
     * @return array<string, string> `invoices.<Spalte, Index oder comment>` => `done`, `deferred` oder `failed: …` (vorhandene fehlen)
     */
    public static function migrate(Database $db, bool $explicit): array
    {
        $result = SchemaV31::addColumns($db, self::COLUMNS, $explicit);
        if (array_diff($result, ['done']) !== []) {
            return $result; // Der Index folgt den Spalten.
        }
        $table = $db->getPrefix() . 'invoices';
        [$index, $columns] = self::INDEX;
        // Direkt aus information_schema wie in SchemaV31::addColumns(), nicht über den Existenz-Cache.
        $state = $db->get_results(
            'SELECT TABLE_COMMENT AS comment, (SELECT COUNT(*) FROM information_schema.STATISTICS s WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA AND s.TABLE_NAME = t.TABLE_NAME AND s.INDEX_NAME = ?) AS indexed
             FROM information_schema.TABLES t WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = ?',
            [$index, $table]
        )[0] ?? null;
        if ($state === null) {
            return $result;
        }
        $pdo = $db->getPdo();
        $steps = [];
        if ((int) $state->indexed === 0) {
            if ($explicit || SchemaV29::fitsInRequest($db, 'invoices')) {
                $steps[$index] = "ADD INDEX {$index} ({$columns})";
            } else {
                $result['invoices.' . $index] = 'deferred';
            }
        }
        if (str_contains((string) $state->comment, '10 Jahre')) {
            $steps['comment'] = 'COMMENT = ' . $pdo->quote(self::COMMENT);
        }
        foreach ($steps as $name => $sql) {
            try {
                $pdo->exec("ALTER TABLE {$table} {$sql}");
                $result['invoices.' . $name] = 'done';
            } catch (\Throwable $e) {
                // 1061: Ein gleichzeitiger Aufruf war schneller.
                $result['invoices.' . $name] = $e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1061
                    ? 'done'
                    : 'failed: ' . mb_substr(trim((string) preg_replace('/\s+/', ' ', $e->getMessage())), 0, 300);
            }
        }

        return $result;
    }
}
