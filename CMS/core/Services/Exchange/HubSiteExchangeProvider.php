<?php
/**
 * Export/Import von Hub-Sites und Site-Tabellen (`site_tables`, Typ `hub_site`).
 *
 * Konfliktschlüssel ist die Adresse (`table_slug`). Domains werden nicht übernommen (sie gehören zur Ziel-Installation
 * und würden sonst Anfragen umleiten); der Import meldet entfernte Domains. Beim Überschreiben behält die bestehende
 * Hub-Site ihre Domains (AIHUB-02). Ungültige JSON-Felder im Paket lassen den Datensatz scheitern, das Ziel bleibt
 * unverändert. Medienadressen in Karten und Einstellungen werden umgeschrieben.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Exchange;

use CMS\Database;
use CMS\Json;
use CMS\Services\ContentTypes\ExchangeFilter;
use CMS\Services\ContentTypes\ExchangeProvider;
use CMS\Services\ContentTypes\ExportBatch;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\ContentTypes\ImportPreview;
use CMS\Services\ContentTypes\ImportResult;
use CMS\Services\ContentTypes\PreviewsInBatches;

if (!defined('ABSPATH')) {
    exit;
}

final class HubSiteExchangeProvider implements ExchangeProvider, PreviewsInBatches
{
    public const TYPE = 'hub_site';

    private Database $db;
    private string $table;
    private ?SlugPreload $preload = null;

    public function __construct()
    {
        $this->db = Database::instance();
        $this->table = $this->db->getPrefix() . 'site_tables';
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return (string) __('exchange.type.hub_site');
    }

    public function capability(): string
    {
        return 'manage_pages';
    }

    public function importPriority(): int
    {
        // Vor allen Inhalten, die Tabellen einbinden: Deren Texte brauchen die neuen Nummern (4.4.6, TableReferences).
        return 30;
    }

    public function countExport(ExchangeFilter $filter): int
    {
        return (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->table} WHERE trashed_at IS NULL");
    }

    public function exportBatch(ExchangeFilter $filter, int $cursor, int $limit): ExportBatch
    {
        $limit = max(1, min(200, $limit));
        $rows = $this->db->execute(
            "SELECT id, table_name, table_slug, description, columns_json, rows_json, settings_json FROM {$this->table}
             WHERE trashed_at IS NULL AND id > ? ORDER BY id ASC LIMIT ?",
            [$cursor, $limit + 1]
        )->fetchAll(\PDO::FETCH_ASSOC);
        $done = count($rows) <= $limit;
        $rows = array_slice($rows, 0, $limit);
        $next = $cursor;
        foreach ($rows as &$row) {
            $next = (int) $row['id'];
            $row['id'] = (int) $row['id'];
        }
        unset($row);

        return new ExportBatch($rows, [], $next, $done);
    }

    public function preparePreview(array $records): void
    {
        $this->preload = $records !== [] ? new SlugPreload() : null;
        $this->preload?->load($this->table, 'table_slug', array_map(static fn (array $record): string => ExchangeSupport::slug((string) ($record['table_slug'] ?? ''), ExchangeSupport::text($record['table_name'] ?? '', 255)), $records));
    }

    public function preview(array $record, ImportContext $context): ImportPreview
    {
        $name = ExchangeSupport::text($record['table_name'] ?? '', 255);
        $slug = ExchangeSupport::slug((string) ($record['table_slug'] ?? ''), $name);
        if ($name === '' || $slug === '') {
            return new ImportPreview(ImportPreview::ACTION_INVALID, $name !== '' ? $name : '#' . (int) ($record['id'] ?? 0), '', (string) __('exchange.error.invalid_record'));
        }

        return $this->idBySlug($slug) !== null
            ? new ImportPreview(ImportPreview::ACTION_CONFLICT, $name, $slug, (string) __('exchange.preview.slug_exists'))
            : new ImportPreview(ImportPreview::ACTION_CREATE, $name, $slug);
    }

    public function import(array $record, ImportContext $context): ImportResult
    {
        $preview = $this->preview($record, $context);
        if ($preview->action === ImportPreview::ACTION_INVALID) {
            return new ImportResult(ImportResult::FAILED, null, $preview->message);
        }

        $oldId = (int) ($record['id'] ?? 0);
        $slug = $preview->conflictKey;
        $status = ImportResult::CREATED;
        $targetId = 0;
        if ($preview->action === ImportPreview::ACTION_CONFLICT) {
            $existing = $this->idBySlug($slug);
            if ($existing !== null && $context->conflictStrategy === ImportContext::STRATEGY_SKIP) {
                $context->map(self::TYPE, $oldId, $existing);

                return new ImportResult(ImportResult::SKIPPED, $existing, $preview->message);
            }
            // Überschreiben nur bei gleicher Art (4.4.6): Eine Hub-Site ersetzt keine Tabelle und umgekehrt.
            if ($existing !== null && $context->conflictStrategy === ImportContext::STRATEGY_OVERWRITE
                && self::isHub($record['settings_json'] ?? null) === self::isHub($this->db->get_var("SELECT settings_json FROM {$this->table} WHERE id = ? LIMIT 1", [$existing]))) {
                $targetId = $existing;
                $status = ImportResult::UPDATED;
            } else {
                $slug = $this->freeSlug($slug);
                $status = ImportResult::RENAMED;
            }
        }

        // AIHUB-02: Ungültige JSON-Felder brechen den Datensatz ab, statt beim Überschreiben vorhandene Daten mit NULL zu
        // ersetzen. Fehlende Felder (NULL im Paket, so exportiert) bleiben NULL.
        foreach (['columns_json', 'rows_json', 'settings_json'] as $field) {
            if (!self::isValidJsonField($record[$field] ?? null)) {
                return new ImportResult(ImportResult::FAILED, null, (string) __('exchange.error.invalid_record') . ' (' . $field . ')');
            }
        }

        $settings = Json::decodeArray(is_string($record['settings_json'] ?? null) ? $record['settings_json'] : '', []);
        $droppedDomains = array_values(array_filter(array_map('strval', (array) ($settings['hub_domains'] ?? []))));
        // Domains gehören zur Ziel-Installation: neue Einträge bekommen keine, beim Überschreiben behält das Ziel seine.
        $settings['hub_domains'] = $targetId > 0 ? $this->targetDomains($targetId) : [];
        if (($settings['content_mode'] ?? '') === 'hub') {
            $settings['hub_slug'] = $slug;
        }
        $jsonField = static function (mixed $value) use ($context): ?string {
            return is_string($value) ? ExchangeSupport::rewriteMedia($value, $context) : null;
        };

        $values = [
            'table_name' => ExchangeSupport::text($record['table_name'] ?? '', 255),
            'table_slug' => $slug,
            'description' => ExchangeSupport::text($record['description'] ?? '', 5000, true),
            'columns_json' => $jsonField($record['columns_json'] ?? null),
            'rows_json' => $jsonField($record['rows_json'] ?? null),
            'settings_json' => ExchangeSupport::rewriteMedia((string) json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $context),
        ];

        if ($targetId > 0) {
            $ok = $this->db->update('site_tables', $values, ['id' => $targetId]);
            $newId = $ok ? $targetId : 0;
        } else {
            $inserted = $this->db->insert('site_tables', $values);
            $newId = is_int($inserted) ? $inserted : 0;
        }
        if ($newId <= 0) {
            return new ImportResult(ImportResult::FAILED, null, (string) __('exchange.error.save'));
        }
        $context->map(self::TYPE, $oldId, $newId);
        TableReferences::defer($record, $newId, $context);
        \CMS\Services\SiteTable\SiteTableRepository::forgetHubDomainMap($this->db);
        if (($settings['content_mode'] ?? '') === 'hub') {
            \CMS\Services\FeatureHooks\SaveHooks::fire('cms_after_hub_save', $newId, $settings, Json::decodeArray($values['rows_json'], []), []);
        } else {
            \CMS\Services\FeatureHooks\SaveHooks::fire('cms_after_site_table_save', $newId);
        }

        $messages = [];
        if ($status === ImportResult::RENAMED) {
            $messages[] = sprintf((string) __('exchange.result.renamed'), $slug);
        }
        if ($droppedDomains !== []) {
            $messages[] = sprintf((string) __('exchange.result.domains_dropped'), implode(', ', $droppedDomains));
        }

        return new ImportResult($status, $newId, implode(' ', $messages));
    }

    private static function isHub(mixed $settingsJson): bool
    {
        return (Json::decodeArray(is_string($settingsJson) ? $settingsJson : '', [])['content_mode'] ?? '') === 'hub';
    }

    /** NULL (nicht gesetzt) oder ein String mit einem JSON-Array/-Objekt. */
    private static function isValidJsonField(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        return is_string($value) && is_array(json_decode($value, true));
    }

    /**
     * Domains der bestehenden Zeile (Ziel-Installation), die beim Überschreiben erhalten bleiben.
     *
     * @return list<string>
     */
    private function targetDomains(int $targetId): array
    {
        $current = Json::decodeArray((string) ($this->db->get_var("SELECT settings_json FROM {$this->table} WHERE id = ? LIMIT 1", [$targetId]) ?? ''), []);

        return array_values(array_filter(array_map('strval', (array) ($current['hub_domains'] ?? []))));
    }

    private function idBySlug(string $slug): ?int
    {
        if ($this->preload?->knows($slug)) {
            return $this->preload->id($slug);
        }
        $id = $this->db->get_var("SELECT id FROM {$this->table} WHERE table_slug = ? LIMIT 1", [$slug]);

        return $id !== null ? (int) $id : null;
    }

    private function freeSlug(string $slug): string
    {
        for ($n = 2; $n < 1000; $n++) {
            $candidate = mb_substr($slug, 0, 180) . '-' . $n;
            if ($this->idBySlug($candidate) === null) {
                return $candidate;
            }
        }

        return $slug . '-' . bin2hex(random_bytes(3));
    }
}
