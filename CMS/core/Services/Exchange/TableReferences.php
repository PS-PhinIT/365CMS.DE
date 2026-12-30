<?php
/**
 * Verweise auf Tabellen und Hub-Sites in importierten Texten (`[site-table id="5"]`), 4.4.6.
 *
 * Tabellen bekommen auf der Zielinstallation neue Nummern. Der Export gibt deshalb zu jeder Nummer im Text die Adresse der
 * Tabelle mit (`table_refs`), der Import setzt die Nummer dieser Installation ein. Tabellen laufen vor den Inhalten, die sie
 * einbinden (importPriority); nur Tabellen in Tabellen werden am Ende ihrer Inhaltsart nachgetragen.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Exchange;

use CMS\Database;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\SiteTable\SiteTableExportGuard;

if (!defined('ABSPATH')) {
    exit;
}

final class TableReferences
{
    /** ImportContext-Namensraum: importierte Tabellen, deren eigene Verweise noch offen sind. */
    public const PENDING = 'table_refs_pending';
    /** ImportContext-Namensraum: Nummer der Quelle => Adresse. */
    private const SLUGS = 'table_refs';
    /** Wie beim Rendern, dazu die in JSON und HTML maskierten Anführungszeichen. */
    private const PATTERN = '/(\[(?:site-table|table|hub-site)\s+id\s*=\s*(?:\\\\*["\']|&quot;|&#0?3[49];|&apos;)?)(\d+)(?=(?:\\\\*["\']|&quot;|&#0?3[49];|&apos;)?\s*(?:\\\\*\/)?\])/i';
    private const TABLE_COLUMNS = ['description', 'columns_json', 'rows_json', 'settings_json'];

    /**
     * Adressen der in Datensätzen eingebundenen Tabellen als Feld `table_refs` ergänzen.
     *
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    public static function export(array $records): array
    {
        $found = array_map(self::ids(...), $records);
        $ids = array_unique(array_merge([], ...$found));
        if ($ids === []) {
            return $records;
        }
        $db = Database::instance();
        $slugs = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $slugs += $db->execute(
                "SELECT id, table_slug FROM {$db->getPrefix()}site_tables WHERE trashed_at IS NULL AND id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')',
                $chunk
            )->fetchAll(\PDO::FETCH_KEY_PAIR) ?: [];
        }
        foreach ($found as $index => $own) {
            $refs = array_intersect_key($slugs, array_flip($own));
            if ($refs !== []) {
                $records[$index]['table_refs'] = $refs;
            }
        }

        return $records;
    }

    /**
     * Nummern in allen Texten eines Datensatzes ersetzen, in einem Durchgang (sonst würde aus 3 → 5 noch 5 → 9).
     *
     * @param array<string, mixed> $record
     * @return array{0:array<string, mixed>, 1:list<string>} Datensatz und nicht auflösbare Tabellen
     */
    public static function import(array $record, ImportContext $context): array
    {
        $ids = self::ids($record);
        if ($ids === []) {
            return [$record, []];
        }
        self::remember($record, $context);
        [$map, $missing] = self::targets($ids, $context);
        unset($record['table_refs']);
        array_walk_recursive($record, static function (mixed &$value) use ($map): void {
            if (is_string($value)) {
                $value = self::replace($value, $map);
            }
        });

        return [$record, $missing];
    }

    /** Importierte Tabelle vormerken, wenn sie andere Tabellen einbindet: Deren Nummer steht womöglich noch nicht fest. */
    public static function defer(array $record, int $tableId, ImportContext $context): void
    {
        if ($tableId > 0 && self::ids($record) !== []) {
            self::remember($record, $context);
            $context->map(self::PENDING, $tableId, ExchangeSupport::text($record['table_name'] ?? '', 80));
        }
    }

    /**
     * Vorgemerkte Tabellen nachtragen, sobald alle Tabellen importiert sind.
     *
     * @return list<string> Hinweise für den Bericht
     */
    public static function finishTables(ImportContext $context): array
    {
        $pending = $context->mapOf(self::PENDING);
        if ($pending === []) {
            return [];
        }
        $db = Database::instance();
        $notices = [];
        foreach ($pending as $tableId => $name) {
            $row = $db->execute(
                'SELECT ' . implode(', ', self::TABLE_COLUMNS) . ", updated_at FROM {$db->getPrefix()}site_tables WHERE id = ?",
                [(int) $tableId]
            )->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                continue;
            }
            [$map, $missing] = self::targets(self::ids($row), $context);
            foreach (self::TABLE_COLUMNS as $column) {
                $row[$column] = $row[$column] !== null ? self::replace((string) $row[$column], $map) : null;
            }
            $db->update('site_tables', $row, ['id' => (int) $tableId]);
            if ($missing !== []) {
                $notices[] = $name . ': ' . self::notice($missing);
            }
        }

        return $notices;
    }

    /** @param list<string> $missing */
    public static function notice(array $missing): string
    {
        return $missing !== [] ? sprintf((string) __('exchange.notice.tables_missing'), implode(', ', $missing)) : '';
    }

    // ── Intern ──────────────────────────────────────────────────────────────

    /** @return list<int> */
    private static function ids(array $record): array
    {
        $ids = [];
        array_walk_recursive($record, static function (mixed $value) use (&$ids): void {
            if (is_string($value) && stripos($value, 'id') !== false && str_contains($value, '[')) {
                foreach (SiteTableExportGuard::embeddedIds($value) as $id) {
                    $ids[$id] = $id;
                }
            }
        });

        return array_values($ids);
    }

    private static function remember(array $record, ImportContext $context): void
    {
        foreach (is_array($record['table_refs'] ?? null) ? $record['table_refs'] : [] as $id => $slug) {
            if ((int) $id > 0 && is_string($slug) && $slug !== '') {
                $context->map(self::SLUGS, (int) $id, mb_substr($slug, 0, 190));
            }
        }
    }

    /**
     * Ziel je Quellnummer: zuerst die in diesem Lauf importierte Tabelle, dann die mit derselben Adresse. Bleibt beides
     * erfolglos, wird die Nummer 0 (die Stelle bleibt leer), damit nicht eine fremde Tabelle erscheint.
     *
     * @param list<int> $ids
     * @return array{0:array<int, int>, 1:list<string>}
     */
    private static function targets(array $ids, ImportContext $context): array
    {
        $db = Database::instance();
        $sameSite = defined('SITE_URL') && rtrim((string) ($context->manifest['site_url'] ?? ''), '/') === rtrim((string) SITE_URL, '/');
        $map = [];
        $missing = [];
        foreach ($ids as $id) {
            $slug = (string) ($context->resolve(self::SLUGS, $id) ?? '');
            $target = (int) ($context->resolve(HubSiteExchangeProvider::TYPE, $id) ?? 0);
            if ($target <= 0 && $slug !== '') {
                $target = (int) $db->get_var("SELECT id FROM {$db->getPrefix()}site_tables WHERE table_slug = ? AND trashed_at IS NULL LIMIT 1", [$slug]);
            }
            // Ältere Pakete ohne Adressen: Auf derselben Installation stimmt die Nummer weiterhin.
            if ($target <= 0 && $sameSite) {
                $target = (int) $db->get_var("SELECT id FROM {$db->getPrefix()}site_tables WHERE id = ? AND trashed_at IS NULL", [$id]);
            }
            $map[$id] = $target;
            if ($target <= 0) {
                $missing[] = $slug !== '' ? $slug . ' (' . $id . ')' : (string) $id;
            }
        }

        return [$map, $missing];
    }

    /** @param array<int, int> $map */
    private static function replace(string $text, array $map): string
    {
        return preg_replace_callback(
            self::PATTERN,
            static fn (array $match): string => $match[1] . ($map[(int) $match[2]] ?? $match[2]),
            $text
        ) ?? $text;
    }
}
