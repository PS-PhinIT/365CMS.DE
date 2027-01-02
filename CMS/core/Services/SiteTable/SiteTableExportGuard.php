<?php
/**
 * Audit 4.3.6 (ACCESS-02): Darf eine Seitentabelle über `/site-table/export/<id>/<format>` anonym heruntergeladen werden?
 *
 * Öffentlich ist eine Tabelle, wenn sie als Shortcode (`[site-table id="…"]`, `[table id=… /]`, `[hub-site id="…"]`) in
 * mindestens einem öffentlich sichtbaren Inhalt steht:
 * - veröffentlichte Beiträge (`cms_post_publication_where()`, nicht im Papierkorb), Deutsch oder Englisch,
 * - veröffentlichte Seiten (Status `published`, `published_at` erreicht, nicht im Papierkorb),
 * - öffentliche Felder vom Typ „Tabelle“ an veröffentlichten Beiträgen, Seiten und Einträgen (4.4.0),
 * - aktive Wissensdatenbank-Einträge (nicht im Papierkorb),
 * - veröffentlichte Einträge aktiver eigener Inhaltstypen und veröffentlichte Fassungen eingeschalteter Sprachen (4.4.6),
 * - aktive wiederverwendbare Blöcke, die in einem dieser Inhalte stehen (4.4.6),
 * - eine Hub-Site (Hub-Sites sind über ihre Adresse immer öffentlich) oder eine andere Tabelle, die selbst öffentlich
 *   ist (Verschachtelung bis {@see self::MAX_DEPTH} Ebenen, Zyklen werden erkannt).
 * Mit Zugriffsregeln (4.6.1) zählt ein Inhalt nur, wenn die anfragende Person seinen Text lesen darf, und darin nur die Blöcke, die sie
 * sieht. Felder zählen, soweit der Teaser sie zeigt.
 * Eine Hub-Site selbst gilt als öffentlich. Entwürfe, geplante, private und gelöschte Inhalte zählen nicht.
 *
 * Die Prüfung läuft nur beim Export (selten) und filtert per `LIKE` vor; die genaue Erkennung macht derselbe Ausdruck wie
 * beim Rendern, nachdem JSON- und HTML-Maskierung der Anführungszeichen aufgelöst ist (Editor.js speichert `\"`).
 */

declare(strict_types=1);

namespace CMS\Services\SiteTable;

use CMS\Database;
use CMS\Json;
use CMS\Services\Access\ContentAccess;
use CMS\Services\Content\CustomFields\CustomFieldDefinition;
use CMS\Services\Content\CustomFields\CustomFieldDefinitionRepository;
use CMS\Services\Content\CustomFields\CustomFieldReferences;
use CMS\Services\Content\CustomFields\CustomFieldService;
use CMS\Services\Content\CustomFields\CustomFieldTypes;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ReusableBlocks\ReusableBlockService;

if (!defined('ABSPATH')) {
    exit;
}

final class SiteTableExportGuard
{
    /** Höchste Verschachtelungstiefe Tabelle in Tabelle, die noch verfolgt wird. */
    public const MAX_DEPTH = 5;

    private const SHORTCODE_PATTERN = '/\[(?:site-table|table|hub-site)\s+id\s*=\s*["\']?(\d+)["\']?\s*\/?\]/i';

    /** Textspalten je Inhaltsart (Schlüssel wie in TranslationRepository::TYPES). */
    private const TEXTS = [
        'post' => ['content', 'content_en'],
        'page' => ['content', 'content_en'],
        'content_entry' => ['content', 'content_en'],
        'kb_entry' => ['content', 'content_details', 'content_benefits', 'content_practice', 'content_notes', 'content_license', 'content_conclusion', 'content_links'],
    ];

    /** @var array<int, bool> Ergebnis je Tabellen-ID (Request-Cache). */
    private array $cache = [];

    public function __construct(
        private Database $db,
        private string $prefix,
    ) {
    }

    public function isPubliclyEmbedded(int $tableId): bool
    {
        if ($tableId <= 0) {
            return false;
        }

        if (!array_key_exists($tableId, $this->cache)) {
            $visited = [];
            $this->cache[$tableId] = $this->check($tableId, $visited, 0);
        }

        return $this->cache[$tableId];
    }

    /**
     * IDs aller in einem Text eingebetteten Tabellen (Shortcodes, auch in JSON- oder HTML-maskierter Form).
     *
     * @return list<int>
     */
    public static function embeddedIds(string $text): array
    {
        if ($text === '' || (stripos($text, 'table') === false && stripos($text, 'hub-site') === false)) {
            return [];
        }

        $text = str_replace(['\\"', "\\'", '\\/', '&quot;', '&#34;', '&#039;', '&#39;', '&apos;'], ['"', "'", '/', '"', '"', "'", "'", "'"], $text);
        preg_match_all(self::SHORTCODE_PATTERN, $text, $matches);
        $ids = [];
        foreach ($matches[1] ?? [] as $raw) {
            $id = (int) $raw;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /** @param array<int, true> $visited */
    private function check(int $tableId, array &$visited, int $depth): bool
    {
        if ($depth > self::MAX_DEPTH || isset($visited[$tableId])) {
            return false;
        }
        $visited[$tableId] = true;

        $own = $this->db->execute(
            "SELECT settings_json FROM {$this->prefix}site_tables WHERE id = ? AND trashed_at IS NULL LIMIT 1",
            [$tableId]
        )->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($own)) {
            return false;
        }
        if ($this->isHub((string) ($own['settings_json'] ?? ''))) {
            return true;
        }

        if ($this->embeddedInPublishedContent($tableId)) {
            return true;
        }

        foreach ($this->parentTables($tableId) as $parentId => $parentIsHub) {
            if ($parentIsHub || $this->check($parentId, $visited, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    private function embeddedInPublishedContent(int $tableId): bool
    {
        return $this->inPublicTexts(['%table%', '%' . $tableId . '%'], static fn (string $text): bool => in_array($tableId, self::embeddedIds($text), true))
            || $this->inPublicCustomField($tableId)
            || $this->inPublicBlock($tableId);
    }

    /** Bedingung „öffentlich sichtbar“ je Inhaltsart für die Ausgangszeile. */
    private function publicWhere(string $type): string
    {
        $published = \cms_post_publication_where() . ' AND trashed_at IS NULL';
        if ($type === 'content_entry') {
            $types = array_map(static fn ($definition): int => $definition->id, array_values(ContentTypeRepository::getInstance()->active()));
            if ($types === []) {
                return '1 = 0';
            }
            $published .= ' AND content_type_id IN (' . implode(',', $types) . ')';
        }

        if ($type === 'kb_entry') {
            return 'is_active = 1 AND trashed_at IS NULL';
        }
        $readable = ContentAccess::fullTextSql('', $type);

        return $readable === '1 = 1' ? $published : $published . ' AND ' . $readable;
    }

    /**
     * Sucht in allen Texten, die Besucher sehen: Beiträge, Seiten, Einträge eigener Inhaltstypen und Wissensdatenbank, dazu
     * deren veröffentlichte Fassungen in eingeschalteten Sprachen (4.4.6: Einträge und weitere Sprachen).
     *
     * @param list<string>           $likes  Vorfilter, alle müssen zutreffen
     * @param callable(string): bool $matches genaue Prüfung
     */
    private function inPublicTexts(array $likes, callable $matches): bool
    {
        $filter = static fn (string $column): string => '(' . implode(' AND ', array_fill(0, count($likes), "{$column} LIKE ?")) . ')';
        foreach (self::TEXTS as $type => $columns) {
            $table = $this->prefix . TranslationRepository::TYPES[$type]['table'];
            try {
                $where = $this->publicWhere($type);
                if ($this->anyRowMatches(
                    'SELECT ' . implode(', ', $columns) . " FROM {$table} WHERE {$where} AND (" . implode(' OR ', array_map($filter, $columns)) . ')',
                    array_merge(...array_fill(0, count($columns), $likes)),
                    $matches
                )) {
                    return true;
                }
                $locales = TranslationRepository::localesOf($type);
                if ($locales !== [] && $this->anyRowMatches(
                    "SELECT content_json FROM {$this->prefix}" . TranslationRepository::TABLE . '
                     WHERE site_id = ? AND entity_type = ? AND status = ? AND (published_at IS NULL OR published_at <= ?)
                       AND locale IN (' . implode(',', array_fill(0, count($locales), '?')) . ") AND {$filter('content_json')}
                       AND entity_id IN (SELECT id FROM {$table} WHERE {$where})",
                    [TranslationRepository::SITE_ID, $type, TranslationRepository::PUBLISHED, date('Y-m-d H:i:s'), ...$locales, ...$likes],
                    $matches
                )) {
                    return true;
                }
            } catch (\Throwable) {
                // Tabelle fehlt (sehr alte Installation, Datenbank-Update steht aus): kein öffentlicher Fundort.
            }
        }

        return false;
    }

    /** 4.4.6: Tabelle in einem aktiven wiederverwendbaren Block, der selbst in öffentlichem Inhalt steht. */
    private function inPublicBlock(int $tableId): bool
    {
        try {
            $rows = $this->db->execute(
                "SELECT id, content, content_en FROM {$this->prefix}reusable_blocks
                 WHERE status = 'active' AND (content LIKE '%table%' OR content_en LIKE '%table%' OR content LIKE '%reusableBlock%' OR content_en LIKE '%reusableBlock%')"
            )->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return false;
        }
        $wanted = [];
        $nested = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            foreach ([(string) $row['content'], (string) $row['content_en']] as $text) {
                $text = ContentAccess::filterBlocks($text);
                if (in_array($tableId, self::embeddedIds($text), true)) {
                    $wanted[$id] = $id;
                }
                foreach (ReusableBlockService::extractBlockIds($text) as $child) {
                    $nested[$child][$id] = $id;
                }
            }
        }
        // Blöcke in Blöcken: auch die umgebenden zählen, bis zur selben Tiefe wie bei Tabellen in Tabellen.
        $level = $wanted;
        for ($depth = 0; $depth < self::MAX_DEPTH && $level !== []; $depth++) {
            $parents = [];
            foreach ($level as $id) {
                $parents += $nested[$id] ?? [];
            }
            $level = array_diff_key($parents, $wanted);
            $wanted += $level;
        }

        return $wanted !== [] && $this->inPublicTexts(
            ['%' . ReusableBlockService::BLOCK_TYPE . '%'],
            static fn (string $text): bool => array_intersect($wanted, ReusableBlockService::extractBlockIds($text)) !== []
        );
    }

    /** 4.4.0 (V44-09): Tabelle in einem öffentlichen, sichtbaren Feld eines veröffentlichten Inhalts. */
    private function inPublicCustomField(int $tableId): bool
    {
        $keys = array_filter(
            CustomFieldDefinitionRepository::getInstance()->fields(),
            static fn (CustomFieldDefinition $field): bool => $field->type === CustomFieldTypes::TABLE && $field->active && $field->public
        );
        if ($keys === []) {
            return false;
        }
        $service = CustomFieldService::getInstance();
        foreach (['posts', 'pages', 'content_entries'] as $table) {
            $stmt = $this->db->execute(
                "SELECT * FROM {$this->prefix}{$table} WHERE status = 'published' AND (published_at IS NULL OR published_at <= ?) AND trashed_at IS NULL AND custom_fields_json LIKE '%\"table:%'",
                [date('Y-m-d H:i:s')]
            );
            while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
                $type = \cms_custom_fields_type($row) ?? 'content_entry';
                $row = ContentAccess::redact($row, $type);
                foreach (array_keys($keys) as $key) {
                    $value = $service->publicValue((string) $row['custom_fields_json'], (string) $key, $type, $row);
                    if (is_string($value) && CustomFieldReferences::getInstance()->id($value) === $tableId) {
                        $stmt->closeCursor();

                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param list<mixed>            $params
     * @param callable(string): bool $matches
     */
    private function anyRowMatches(string $sql, array $params, callable $matches): bool
    {
        $stmt = $this->db->execute($sql, $params);
        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            foreach ((array) $row as $value) {
                if (is_string($value) && $matches(ContentAccess::filterBlocks($value))) {
                    $stmt->closeCursor();

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Tabellen, deren Beschreibung, Zeilen, Spalten oder Einstellungen die Tabelle einbetten.
     *
     * @return array<int, bool> ID => ist Hub-Site
     */
    private function parentTables(int $tableId): array
    {
        $idLike = '%' . $tableId . '%';
        $stmt = $this->db->execute(
            "SELECT id, description, columns_json, rows_json, settings_json FROM {$this->prefix}site_tables
             WHERE trashed_at IS NULL AND id <> ?
               AND (description LIKE ? OR columns_json LIKE ? OR rows_json LIKE ? OR settings_json LIKE ?)",
            [$tableId, $idLike, $idLike, $idLike, $idLike]
        );

        $parents = [];
        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            foreach (['description', 'columns_json', 'rows_json', 'settings_json'] as $column) {
                if (in_array($tableId, self::embeddedIds((string) ($row[$column] ?? '')), true)) {
                    $parents[(int) $row['id']] = $this->isHub((string) ($row['settings_json'] ?? ''));
                    break;
                }
            }
        }

        return $parents;
    }

    private function isHub(string $settingsJson): bool
    {
        $settings = Json::decodeArray($settingsJson, []);

        return is_array($settings) && (string) ($settings['content_mode'] ?? 'table') === 'hub';
    }
}
