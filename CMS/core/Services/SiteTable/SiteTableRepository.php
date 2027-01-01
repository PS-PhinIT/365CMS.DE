<?php
declare(strict_types=1);

namespace CMS\Services\SiteTable;

use CMS\Database;
use CMS\Json;

if (!defined('ABSPATH')) {
    exit;
}

final class SiteTableRepository
{
    /**
     * Audit 4.3.6 (AIHUB-13): Zuordnung Domain → Hub-Site-ID als Autoload-Option. Jede Anfrage mit fremdem Host
     * (Bots, Scanner) prüft, ob der Host eine Hub-Domain ist; ohne Zuordnung las das je Anfrage alle Hub-Zeilen samt
     * `columns_json`/`rows_json`. Die Option kostet keine eigene Abfrage (OptionStore lädt Autoload-Werte gesammelt).
     */
    public const HUB_DOMAIN_MAP_OPTION = 'site_table_hub_domain_map';

    /**
     * Höchstalter der Zuordnung in Sekunden. Zusätzlich gilt sie nur zur aktuellen seitenweiten Inhaltsversion
     * (`CacheManager::siteContentVersion()`, nach jeder schreibenden Admin-Anfrage neu); schreibende Dienste verwerfen
     * sie direkt ({@see self::forgetHubDomainMap()}). Das Höchstalter fängt Änderungen ab, die keinen der Wege nehmen
     * (z. B. direkte SQL-Änderungen).
     */
    public const HUB_DOMAIN_MAP_TTL = 300;

    /** @var array<string, int>|null Host => Hub-Site-ID (Request-Cache). */
    private ?array $hubDomainMap = null;

    /** @var array<int, array<string, mixed>|null> Hub-Tabellen je ID (Request-Cache, auch Fehltreffer). */
    private array $hubByIdCache = [];

    /** @var array<string, array<string, mixed>|null> Hub-Tabellen je Slug (Request-Cache, auch Fehltreffer). */
    private array $hubBySlugCache = [];

    public function __construct(
        private Database $db,
        private string $prefix,
    ) {
    }

    public function getTableById(int $tableId): ?array
    {
        if ($tableId <= 0) {
            return null;
        }

        $row = $this->db->fetchOne(
            "SELECT id, table_name, description, columns_json, rows_json, settings_json, updated_at, table_slug
             FROM {$this->prefix}site_tables
             WHERE id = ? AND trashed_at IS NULL LIMIT 1",
            [$tableId]
        );

        return is_array($row) ? $this->hydrateTable($row) : null;
    }

    public function getHubTableBySlug(string $slug): ?array
    {
        if ($slug === '') {
            return null;
        }

        if (array_key_exists($slug, $this->hubBySlugCache)) {
            return $this->hubBySlugCache[$slug];
        }

        // table_slug ist im Schema garantiert, indiziert und wird mit hub_slug abgeglichen
        // (SchemaManager::ensureSiteTableSlugs()); Suche daher über den Index statt JSON_EXTRACT.
        $row = $this->db->fetchOne(
            "SELECT id, table_name, description, columns_json, rows_json, settings_json, updated_at, table_slug
             FROM {$this->prefix}site_tables
             WHERE table_slug = ?
               AND " . SiteTableSql::IS_HUB . "
               AND trashed_at IS NULL
             LIMIT 1",
            [$slug]
        );

        return $this->hubBySlugCache[$slug] = is_array($row) ? $this->hydrateTable($row) : null;
    }

    /**
     * Hub-Sites zu mehreren Slugs in einer Abfrage, sonst wie {@see self::getHubTableBySlug()}. Slugs ohne Hub-Site fehlen im Ergebnis.
     *
     * @param list<string> $slugs
     * @return array<string, array<string, mixed>>
     */
    public function getHubTablesBySlugs(array $slugs): array
    {
        $slugs = array_values(array_unique(array_filter($slugs, static fn (string $slug): bool => $slug !== '')));
        $open = array_values(array_filter($slugs, fn (string $slug): bool => !array_key_exists($slug, $this->hubBySlugCache)));
        if ($open !== []) {
            $rows = [];
            foreach ($this->db->fetchAll(
                "SELECT id, table_name, description, columns_json, rows_json, settings_json, updated_at, table_slug
                 FROM {$this->prefix}site_tables
                 WHERE table_slug IN (" . implode(',', array_fill(0, count($open), '?')) . ")
                   AND " . SiteTableSql::IS_HUB . "
                   AND trashed_at IS NULL",
                $open
            ) as $row) {
                $rows[(string) $row['table_slug']] ??= $row;
            }
            // Die Datenbank vergleicht ohne Groß-/Kleinschreibung und Akzente. Was sich hier nicht sicher zuordnen lässt, klärt die Einzelabfrage.
            $folded = array_change_key_case($rows);
            $loose = array_diff_key($folded, array_change_key_case(array_flip($open))) !== [];
            foreach ($open as $slug) {
                $row = $rows[$slug] ?? $folded[strtolower($slug)] ?? null;
                if ($row !== null) {
                    $this->hubBySlugCache[$slug] = $this->hydrateTable($row);
                } elseif (!$loose && preg_match('/[^\x20-\x7E]/', $slug) !== 1) {
                    $this->hubBySlugCache[$slug] = null;
                }
            }
        }

        $hubs = [];
        foreach ($slugs as $slug) {
            $hubs[$slug] = $this->getHubTableBySlug($slug);
        }

        return array_filter($hubs, 'is_array');
    }

    /**
     * ID der Hub-Site, die unter dieser Domain ausgeliefert wird, ohne die Zeile zu laden (AIHUB-13).
     */
    public function getHubTableIdByDomain(string $domain): ?int
    {
        $domain = $this->assignedHubDomain($domain);

        return $domain === null ? null : $this->hubDomainMap()[$domain];
    }

    /**
     * Eingetragene Hub-Domain zu einem Aufruf (4.5.1): zuerst genau dieser Name, sonst derselbe mit oder ohne `www.`. Wer nur
     * `beispiel.de` einträgt, erreicht die Hub-Site damit auch unter `www.beispiel.de`. Für die Hauptdomain gilt das nicht: Ein
     * eigens als Hub-Domain eingetragenes `www.haupt.de` macht `haupt.de` nicht zur Hub-Site.
     */
    private function assignedHubDomain(string $domain): ?string
    {
        $domain = $this->normalizeDomainHost($domain);
        $map = $domain === '' ? [] : $this->hubDomainMap();
        if (isset($map[$domain])) {
            return $domain;
        }
        $variant = str_starts_with($domain, 'www.') ? substr($domain, 4) : 'www.' . $domain;
        $mainHost = defined('SITE_URL') ? $this->normalizeDomainHost((string) SITE_URL) : '';

        return isset($map[$variant]) && $domain !== $mainHost && $variant !== $mainHost ? $variant : null;
    }

    public function getHubTableByDomain(string $domain): ?array
    {
        $domain = $this->assignedHubDomain($domain);
        $tableId = $domain !== null ? $this->hubDomainMap()[$domain] : null;
        if ($tableId === null) {
            return null;
        }

        if (!array_key_exists($tableId, $this->hubByIdCache)) {
            $row = $this->db->execute(
                "SELECT id, table_name, description, columns_json, rows_json, settings_json, updated_at, table_slug
                 FROM {$this->prefix}site_tables
                 WHERE id = ?
                   AND " . SiteTableSql::IS_HUB . "
                   AND trashed_at IS NULL
                 LIMIT 1",
                [$tableId]
            )->fetch(\PDO::FETCH_ASSOC);
            $this->hubByIdCache[$tableId] = is_array($row) ? $this->hydrateTable($row) : null;
        }

        $table = $this->hubByIdCache[$tableId];
        if ($table === null) {
            return null;
        }

        // Gegen eine veraltete Zuordnung: die Domain muss in der geladenen Zeile noch eingetragen sein.
        foreach ((array) ($table['settings']['hub_domains'] ?? []) as $candidate) {
            if ($this->normalizeDomainHost((string) $candidate) === $domain) {
                return $table;
            }
        }

        return null;
    }

    /**
     * Verwirft die gespeicherte Zuordnung Domain → Hub-Site (nach Änderungen an Hub-Sites).
     */
    public static function forgetHubDomainMap(?Database $db = null): void
    {
        try {
            $db ??= Database::instance();
            $db->execute("DELETE FROM {$db->getPrefix()}settings WHERE option_name = ?", [self::HUB_DOMAIN_MAP_OPTION]);
        } catch (\Throwable) {
            // Ohne Datenbank gibt es nichts zu verwerfen; das Höchstalter greift.
        }
    }

    /**
     * @return array<string, int>
     */
    private function hubDomainMap(): array
    {
        if ($this->hubDomainMap !== null) {
            return $this->hubDomainMap;
        }

        $version = class_exists(\CMS\CacheManager::class) ? \CMS\CacheManager::siteContentVersion() : 0;
        try {
            $stored = Json::decodeArray(\CMS\Services\OptionStore::getInstance()->get(self::HUB_DOMAIN_MAP_OPTION, ''), []);
        } catch (\Throwable) {
            $stored = [];
        }
        $builtAt = (int) ($stored['built_at'] ?? 0);
        if (is_array($stored['map'] ?? null)
            && (int) ($stored['version'] ?? -1) === $version
            && $builtAt <= time()
            && time() - $builtAt < self::HUB_DOMAIN_MAP_TTL
        ) {
            $map = [];
            foreach ($stored['map'] as $host => $id) {
                if (is_string($host) && (int) $id > 0) {
                    $map[$host] = (int) $id;
                }
            }

            return $this->hubDomainMap = $map;
        }

        // Nur ID und Einstellungen, nicht die großen JSON-Spalten.
        $rows = $this->db->execute(
            "SELECT id, settings_json
             FROM {$this->prefix}site_tables
             WHERE " . SiteTableSql::IS_HUB . " AND trashed_at IS NULL
             ORDER BY id ASC"
        )->fetchAll(\PDO::FETCH_ASSOC);

        $map = [];
        foreach ($rows as $row) {
            $settings = Json::decodeArray($row['settings_json'] ?? null, []);
            foreach ((array) ($settings['hub_domains'] ?? []) as $candidate) {
                $host = $this->normalizeDomainHost((string) $candidate);
                // Wie bisher gewinnt bei doppelt eingetragener Domain die zuerst gefundene (kleinste) ID.
                if ($host !== '' && !isset($map[$host])) {
                    $map[$host] = (int) $row['id'];
                }
            }
        }

        try {
            $payload = (string) json_encode(['version' => $version, 'built_at' => time(), 'map' => (object) $map], JSON_UNESCAPED_SLASHES);
            $this->db->execute(
                "INSERT INTO {$this->prefix}settings (option_name, option_value, autoload) VALUES (?, ?, 1)
                 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 1",
                [self::HUB_DOMAIN_MAP_OPTION, $payload]
            );
        } catch (\Throwable) {
            // Nicht gespeichert: die nächste Anfrage baut die Zuordnung erneut auf.
        }

        return $this->hubDomainMap = $map;
    }

    public function getStoredTemplateProfiles(string $settingKey): array
    {
        $row = $this->db->fetchOne(
            "SELECT option_value FROM {$this->prefix}settings WHERE option_name = ? LIMIT 1",
            [$settingKey]
        );

        if (!is_array($row) || empty($row['option_value'])) {
            return [];
        }

        $stored = Json::decodeArray($row['option_value'] ?? null, []);

        return is_array($stored) ? $stored : [];
    }

    private function hydrateTable(array $row): array
    {
        $tableSlug = trim((string) ($row['table_slug'] ?? ''));
        $settings = Json::decodeArray($row['settings_json'] ?? null, []);
        if (!is_array($settings)) {
            $settings = [];
        }

        if ($tableSlug !== '' && trim((string) ($settings['hub_slug'] ?? '')) === '') {
            $settings['hub_slug'] = $tableSlug;
        }

        return [
            'id' => (int) ($row['id'] ?? 0),
            'name' => (string) ($row['table_name'] ?? 'Tabelle'),
            'description' => trim((string) ($row['description'] ?? '')),
            'columns' => Json::decodeArray($row['columns_json'] ?? null, []),
            'rows' => Json::decodeArray($row['rows_json'] ?? null, []),
            'settings' => $settings,
            'table_slug' => $tableSlug,
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    private function normalizeDomainHost(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $candidate = preg_match('#^https?://#i', $value) === 1 ? $value : 'https://' . ltrim($value, '/');
        $parts = parse_url($candidate);
        if ($parts === false) {
            return '';
        }

        $host = strtolower(trim((string)($parts['host'] ?? ''), '.'));
        if ($host === '') {
            return '';
        }

        return $host;
    }
}
