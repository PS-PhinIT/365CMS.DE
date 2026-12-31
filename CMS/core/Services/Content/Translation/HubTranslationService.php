<?php
/**
 * Hub-Sites in weiteren Sprachen (4.4.0, V44-11).
 *
 * Deutsch und Englisch stehen in der Hub-Site selbst. Für jede weitere Sprache hält `content_translations` (Typ `hub_site`) eine
 * Zuordnung deutscher Text => Übersetzung. Umsortierte oder kopierte Kacheln behalten so ihre Übersetzung; ein geänderter deutscher
 * Text gilt als noch nicht übersetzt und erscheint auf Deutsch.
 *
 * @package CMSv2\Core\Services
 */

declare(strict_types=1);

namespace CMS\Services\Content\Translation;

use CMS\AuditLogger;
use CMS\Database;
use CMS\PlainText;
use CMS\Services\EditorService;
use CMS\Services\PurifierService;

if (!defined('ABSPATH')) {
    exit;
}

final class HubTranslationService
{
    public const TYPE = 'hub_site';

    private const SETTINGS = [
        'hub_badge' => 'Themen-Badge', 'hub_hero_title' => 'Hero-Titel', 'hub_hero_text' => 'Hero-Text', 'hub_description' => 'Beschreibung',
        'hub_cta_label' => 'Button', 'hub_meta_audience' => 'Zielgruppe', 'hub_meta_owner' => 'Verantwortlich',
        'hub_meta_update_cycle' => 'Aktualisierung', 'hub_meta_focus' => 'Fokus', 'hub_meta_kpi' => 'KPI',
    ];
    private const CARD = [
        'title' => 'Titel', 'summary' => 'Text', 'badge' => 'Badge', 'meta' => 'Meta', 'meta_left' => 'Meta links', 'meta_right' => 'Meta rechts',
        'image_alt' => 'Alternativtext', 'button_text' => 'Button',
    ];
    private const FEATURE = ['title' => 'Titel', 'text' => 'Text', 'image_alt' => 'Alternativtext'];
    private const RICH = ['hub_description', 'hub_hero_text', 'summary', 'text'];

    private static ?self $instance = null;

    private readonly Database $db;
    private readonly string $table;

    /** @var array<string, array<string, string>> */
    private array $maps = [];

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->db = Database::instance();
        $this->table = $this->db->getPrefix() . TranslationRepository::TABLE;
    }

    /**
     * Alle übersetzbaren Texte einer Hub-Site, jeder nur einmal.
     *
     * @param array<string, mixed> $hub Zeile aus SiteTableRepository (`name`, `settings`, `rows`)
     * @return array<string, array{group: string, label: string, text: string, rich: bool}> Schlüssel => Text
     */
    public static function texts(array $hub): array
    {
        $texts = [];
        $add = static function (string $group, array $source, array $fields) use (&$texts): void {
            foreach ($fields as $field => $label) {
                $text = is_scalar($source[$field] ?? null) ? trim((string) $source[$field]) : '';
                if ($text !== '' && !isset($texts[self::key($text)])) {
                    $texts[self::key($text)] = ['group' => $group, 'label' => $label, 'text' => $text, 'rich' => in_array($field, self::RICH, true)];
                }
            }
        };
        $settings = is_array($hub['settings'] ?? null) ? $hub['settings'] : [];
        if (trim((string) ($settings['hub_hero_title'] ?? '')) === '') {
            $add('Kopfbereich', ['name' => $hub['name'] ?? ''], ['name' => 'Name']);
        }
        $add('Kopfbereich', $settings, self::SETTINGS);
        foreach (array_values(array_filter((array) ($hub['rows'] ?? []), 'is_array')) as $index => $card) {
            $add('Kachel ' . ($index + 1), $card, self::CARD);
        }
        $features = $settings['hub_feature_cards_json'] ?? [];
        $features = is_string($features) ? json_decode($features, true) : $features;
        foreach (array_values(array_filter(is_array($features) ? $features : [], 'is_array')) as $index => $card) {
            $add('Feature-Kachel ' . ($index + 1), $card, self::FEATURE);
        }

        return $texts;
    }

    public static function key(string $text): string
    {
        return sha1(trim($text));
    }

    /** @return array<string, string> Schlüssel des deutschen Texts => Übersetzung */
    public function map(int $hubId, string $locale): array
    {
        if ($hubId <= 0 || !LocaleRegistry::isTableLocale($locale)) {
            return [];
        }
        $cacheKey = $hubId . ':' . $locale;
        if (!isset($this->maps[$cacheKey])) {
            $map = null;
            try {
                $map = json_decode((string) $this->db->get_var(
                    "SELECT content_json FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND entity_id = ? AND locale = ?",
                    [TranslationRepository::SITE_ID, self::TYPE, $hubId, $locale]
                ), true);
            } catch (\Throwable) {
            }
            $this->maps[$cacheKey] = is_array($map) ? array_filter($map, 'is_string') : [];
        }

        return $this->maps[$cacheKey];
    }

    /**
     * Übersetzungen mehrerer Hub-Sites in einer Abfrage laden; {@see self::map()} liest sie danach aus dem Speicher.
     *
     * @param list<int> $hubIds
     */
    public function prime(array $hubIds, string $locale): void
    {
        $open = array_values(array_unique(array_filter($hubIds, fn (int $id): bool => $id > 0 && !isset($this->maps[$id . ':' . $locale]))));
        if (count($open) < 2 || !LocaleRegistry::isTableLocale($locale)) {
            return;
        }
        try {
            $rows = $this->db->get_results(
                "SELECT entity_id, content_json FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND locale = ? AND entity_id IN (" . implode(',', array_fill(0, count($open), '?')) . ')',
                [TranslationRepository::SITE_ID, self::TYPE, $locale, ...$open]
            ) ?: [];
        } catch (\Throwable) {
            return;
        }
        $stored = array_column($rows, 'content_json', 'entity_id');
        foreach ($open as $id) {
            $map = json_decode((string) ($stored[$id] ?? ''), true);
            $this->maps[$id . ':' . $locale] = is_array($map) ? array_filter($map, 'is_string') : [];
        }
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    public function localize(array $values, array $fields, int $hubId, string $locale): array
    {
        $map = $this->map($hubId, $locale);
        foreach ($map !== [] ? $fields : [] as $field) {
            $text = is_scalar($values[$field] ?? null) ? trim((string) $values[$field]) : '';
            if ($text !== '' && ($map[self::key($text)] ?? '') !== '') {
                $values[$field] = $map[self::key($text)];
            }
        }

        return $values;
    }

    /** Gibt es mindestens einen übersetzten Text? Sonst zeigt die Adresse der Sprache nur den deutschen Inhalt. */
    public function isTranslated(array $hub, string $locale): bool
    {
        if ($locale === LocaleRegistry::SOURCE) {
            return true;
        }
        if ($locale !== 'en') {
            return array_intersect_key($this->map((int) ($hub['id'] ?? 0), $locale), self::texts($hub)) !== [];
        }
        $features = $hub['settings']['hub_feature_cards_json'] ?? [];
        $features = is_string($features) ? json_decode($features, true) : $features;
        foreach ([$hub['settings'] ?? [], ...array_values((array) ($hub['rows'] ?? [])), ...array_values(is_array($features) ? $features : [])] as $values) {
            foreach (is_array($values) ? $values : [] as $field => $value) {
                if (str_ends_with((string) $field, '_en') && is_scalar($value) && trim((string) $value) !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /** Deutscher Text zum Lesen: Editor.js-Inhalt als HTML. */
    public static function sourceHtml(string $text, bool $rich): string
    {
        if (!$rich) {
            return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        }

        return PurifierService::getInstance()->purify(str_starts_with($text, '{') ? EditorService::getInstance()->renderContent($text) : $text, 'table');
    }

    /**
     * @param array<string, mixed> $hub
     * @param array<string, mixed> $input Schlüssel => Übersetzung
     * @return array{success: bool, message?: string, error?: string}
     */
    public function save(array $hub, string $locale, array $input, int $userId, string $method = 'edit'): array
    {
        $id = (int) ($hub['id'] ?? 0);
        if ($id <= 0 || !LocaleRegistry::isTableLocale($locale)) {
            return ['success' => false, 'error' => 'Unbekannte Sprache.'];
        }
        $map = [];
        foreach (self::texts($hub) as $key => $text) {
            $value = is_string($input[$key] ?? null) ? trim($input[$key]) : '';
            if ($value === '') {
                continue;
            }
            if ($text['rich']) {
                if (!str_contains($value, '<')) {
                    $value = '<p>' . implode('</p><p>', array_map(static fn (string $part): string => nl2br(htmlspecialchars($part, ENT_NOQUOTES, 'UTF-8'), false), preg_split('/\R{2,}/', $value) ?: [])) . '</p>';
                }
                $value = PurifierService::getInstance()->purify(mb_substr($value, 0, 8000), 'table');
            } else {
                $value = mb_substr((string) preg_replace('/\s+/u', ' ', PlainText::stripTags($value)), 0, 200);
            }
            if (trim($value) !== '') {
                $map[$key] = $value;
            }
        }
        $now = date('Y-m-d H:i:s');
        try {
            if ($map === []) {
                $this->db->execute("DELETE FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND entity_id = ? AND locale = ?", [TranslationRepository::SITE_ID, self::TYPE, $id, $locale]);
            } else {
                $this->db->execute(
                    "INSERT INTO {$this->table} (site_id, entity_type, entity_id, scope_id, locale, title, content_json, status, source_locale, method, updated_by, created_at, updated_at, published_at)
                     VALUES (?, ?, ?, 0, ?, ?, ?, ?, 'de', ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE title = VALUES(title), content_json = VALUES(content_json), method = VALUES(method), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)",
                    [TranslationRepository::SITE_ID, self::TYPE, $id, $locale, mb_substr((string) ($hub['name'] ?? ''), 0, 255), (string) json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        TranslationRepository::PUBLISHED, $method, $userId > 0 ? $userId : null, $now, $now, $now]
                );
            }
            // Änderungsdatum der Hub-Site: Browser und Zwischenspeicher holen die Seite neu.
            $this->db->execute("UPDATE {$this->db->getPrefix()}site_tables SET updated_at = ? WHERE id = ?", [$now, $id]);
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('translations')->error('Übersetzung der Hub-Site konnte nicht gespeichert werden.', ['id' => $id, 'locale' => $locale, 'exception' => $e->getMessage()]);

            return ['success' => false, 'error' => 'Speichern fehlgeschlagen. Bitte erneut versuchen.'];
        }
        $this->maps = [];
        AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, 'translations.hub', sprintf('Hub-Site übersetzt (%s).', $locale), 'site_tables', $id);

        return ['success' => true, 'message' => sprintf('%d Texte gespeichert.', count($map))];
    }

    /** Übersetzungen einer duplizierten Hub-Site mitnehmen. */
    public function copy(int $from, int $to): void
    {
        if ($from <= 0 || $to <= 0) {
            return;
        }
        try {
            $this->db->execute(
                "INSERT IGNORE INTO {$this->table} (site_id, entity_type, entity_id, scope_id, locale, title, content_json, status, source_locale, method, updated_by, created_at, updated_at, published_at)
                 SELECT site_id, entity_type, ?, scope_id, locale, title, content_json, status, source_locale, method, updated_by, created_at, updated_at, published_at
                 FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND entity_id = ?",
                [$to, TranslationRepository::SITE_ID, self::TYPE, $from]
            );
        } catch (\Throwable) {
        }
    }

    public function delete(int $id): void
    {
        try {
            $this->db->execute("DELETE FROM {$this->table} WHERE site_id = ? AND entity_type = ? AND entity_id = ?", [TranslationRepository::SITE_ID, self::TYPE, $id]);
            $this->maps = [];
        } catch (\Throwable) {
        }
    }
}
