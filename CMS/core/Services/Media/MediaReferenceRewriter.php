<?php
/**
 * Verweise auf ein Bild auf eine andere Endung umstellen (4.3.7, WebP-Konvertierung mit Ersetzen der Originale).
 *
 * - Einmaliger Durchlauf je Auftrag statt einer Tabellensuche je Bild: `buildIndex()` merkt sich, welche Zeilen einen
 *   Bildnamen enthalten, `rewrite()` lädt nur noch diese Zeilen.
 * - Umgestellt werden nur Adressen dieser Installation (`/uploads/…`, `https://<eigener Host>/uploads/…`,
 *   `/media-file?path=…`), auch in JSON mit `\/`. Gleichnamige Bilder anderer Ordner und fremder Websites bleiben.
 * - Verweise, die nicht umgestellt werden können (serialisierte Werte, Tabellen außerhalb von TARGETS wie Einstellungen,
 *   Benutzerprofile, Newsletter oder Plugins), melden `leftover` bzw. stehen in `protected`: Das Original muss dann bleiben.
 * - `updated_at` der Inhalte bleibt unverändert.
 *
 * @package CMSv2\Core\Services\Media
 */

declare(strict_types=1);

namespace CMS\Services\Media;

use CMS\Database;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Drafts\ContentDraftRepository;
use CMS\Services\Content\Releases\ReleaseRepository;
use CMS\Services\Content\Releases\ReleaseService;

if (!defined('ABSPATH')) {
    exit;
}

final class MediaReferenceRewriter
{
    /**
     * Tabellen, in denen umgestellt wird: Spalten und (für den Verwendungsindex) die Inhaltsart (`@entity`: steht in der Zeile,
     * `@download`: Zeile eines Downloads, dessen ID in `download_id` steht).
     *
     * @var array<string, array{columns: list<string>, type: string}>
     */
    public const TARGETS = [
        'posts' => ['columns' => ['featured_image', 'content', 'content_en', 'excerpt', 'excerpt_en', 'post_meta_json', 'custom_fields_json'], 'type' => 'post'],
        'pages' => ['columns' => ['featured_image', 'content', 'content_en', 'excerpt', 'page_meta_json', 'custom_fields_json'], 'type' => 'page'],
        'post_revisions' => ['columns' => ['featured_image', 'content', 'content_en', 'excerpt', 'excerpt_en', 'custom_fields_json'], 'type' => ''],
        'page_revisions' => ['columns' => ['content', 'content_en', 'excerpt', 'page_meta_json', 'custom_fields_json'], 'type' => ''],
        'content_entries' => ['columns' => ['featured_image', 'content', 'content_en', 'excerpt', 'excerpt_en', 'custom_fields_json'], 'type' => 'content_entry'],
        'content_entry_revisions' => ['columns' => ['featured_image', 'content', 'content_en', 'excerpt', 'excerpt_en', 'custom_fields_json'], 'type' => ''],
        'content_translations' => ['columns' => ['content_json', 'excerpt', 'meta_json'], 'type' => '@entity'],
        'content_translation_revisions' => ['columns' => ['snapshot_json'], 'type' => ''],
        // 4.5.0: Arbeitsfassungen; umgestellt wird je Text über ContentDraftRepository::rewriteTexts().
        'content_drafts' => ['columns' => ['fields_json', 'base_json'], 'type' => '@entity'],
        // 4.5.1: Stand vor einem Release-Paket; nach der Rücknahme müssen die Pfade stimmen. Umgestellt wird je Text (rewriteJson()).
        'content_release_items' => ['columns' => ['before_json'], 'type' => ''],
        'seo_meta' => ['columns' => ['og_image', 'twitter_image'], 'type' => ''],
        'site_tables' => ['columns' => ['description', 'rows_json', 'settings_json'], 'type' => 'hub_site'],
        'landing_sections' => ['columns' => ['data'], 'type' => ''],
        // 4.5.3: Die Herkunft eines Bildes nennt dessen Namen bei GitHub; ohne sie hier hielte sie jedes gleichnamige Original fest.
        'downloads_items' => ['columns' => ['cover_media', 'summary', 'description', 'custom_fields_json', 'cover_texts_json', 'cover_source_url'], 'type' => 'download'],
        'downloads_images' => ['columns' => ['path', 'texts_json', 'source_url'], 'type' => '@download'],
        'downloads_terms' => ['columns' => ['image_media'], 'type' => 'download_category'],
        'form_forms' => ['columns' => ['fields_json', 'settings_json'], 'type' => 'form'],
        'reusable_blocks' => ['columns' => ['content', 'content_en'], 'type' => 'reusable_block'],
        'reusable_block_revisions' => ['columns' => ['content', 'content_en'], 'type' => ''],
        'kb_entries' => ['columns' => ['excerpt', 'content', 'content_details', 'content_benefits', 'content_practice', 'content_notes', 'content_license', 'content_conclusion', 'content_links', 'tooltip_text', 'custom_fields_json'], 'type' => 'kb_entry'],
        'theme_customizations' => ['columns' => ['setting_value'], 'type' => 'theme'],
    ];

    /** Protokolle, Caches, Verzeichnisse der Mediathek selbst und fremde Inhalte: Ein Treffer dort schützt kein Original. */
    private const IGNORED_TABLES = [
        'media', 'media_usage', 'trash_media', 'batch_jobs', 'cache', 'sessions', 'audit_log', 'activity_log', 'security_log',
        'mail_log', 'page_views', 'search_queries', 'search_term_daily', 'login_attempts', 'failed_logins', 'webhook_deliveries',
        'core_web_vitals', 'monitoring_trends', 'alert_state', 'feeds_items', 'feeds_fetch_queue', 'downloads_events',
        'community_moderation_log', 'content_workflow_events', 'backup_offsite_uploads',
        'content_notes', 'content_approval_stages', 'content_approval_runs', 'content_approvals', 'content_releases',
        'upload_invitations', 'upload_submissions', 'upload_files',
        'downloads_sources', 'downloads_source_items', 'downloads_source_releases', 'downloads_source_runs',
        'admin_list_views', 'accessibility_checks', 'accessibility_findings', 'view_as_sessions', 'view_as_requests',
        'role_content_rules', 'role_content_rule_categories', 'access_rules', 'access_rule_conditions', 'trial_uses',
    ];

    private const IMAGE_NAME = '/[A-Za-z0-9._\-]+\.(?:jpe?g|png|gif|webp)(?![A-Za-z0-9])/i';
    private const PAGE_SIZE = 200;

    /** @var list<string> */
    private array $hosts;
    private string $sitePath;

    public function __construct(private readonly Database $db, ?string $siteUrl = null, ?string $uploadUrl = null)
    {
        $siteUrl ??= defined('SITE_URL') ? (string) SITE_URL : '';
        $uploadUrl ??= defined('UPLOAD_URL') ? (string) UPLOAD_URL : $siteUrl . '/uploads';
        $this->hosts = array_values(array_unique(array_filter([
            strtolower((string) (parse_url($siteUrl, PHP_URL_HOST) ?? '')),
            strtolower((string) (parse_url($uploadUrl, PHP_URL_HOST) ?? '')),
        ])));
        $this->sitePath = trim((string) (parse_url($siteUrl, PHP_URL_PATH) ?? ''), '/');
    }

    /**
     * Alle Bildnamen der Datenbank in einem Durchlauf.
     *
     * @return array{rows: array<string, list<array{0:string, 1:int}>>, protected: array<string, string>}
     *   rows: Dateiname (klein) → Zeilen in TARGETS; protected: Dateiname (klein) → Tabelle außerhalb von TARGETS
     */
    public function buildIndex(): array
    {
        $rows = [];
        $protected = [];
        foreach ($this->textColumns() as $table => $columns) {
            if (isset(self::TARGETS[$table])) {
                $known = array_values(array_intersect(self::TARGETS[$table]['columns'], $columns));
                $this->scan($table, $known, static function (string $name, int $id) use (&$rows, $table): void {
                    $rows[$name][$table . ':' . $id] = [$table, $id];
                });
                $columns = array_values(array_diff($columns, $known));
            }
            if (!in_array($table, self::IGNORED_TABLES, true)) {
                $this->scan($table, $columns, static function (string $name) use (&$protected, $table): void {
                    $protected[$name] = $table;
                });
            }
        }

        return ['rows' => array_map('array_values', $rows), 'protected' => $protected];
    }

    /**
     * Verweise auf `$oldRelative` (Pfad in uploads/) auf `$newRelative` (gleicher Ordner) umstellen.
     *
     * @param list<array{0:string, 1:int}> $rows Zeilen aus buildIndex() für den Dateinamen von `$oldRelative`
     * @return array{updated: int, leftover: string, changed: list<array{0:string, 1:int}>}
     *   leftover: Tabelle mit einem Verweis, der nicht umgestellt werden konnte, sonst ''; changed: Inhaltsart und ID
     */
    public function rewrite(string $oldRelative, string $newRelative, array $rows): array
    {
        // Ein neuer Dateiname ist keine Änderung am Inhalt: Eine laufende Freigabe gilt weiter, ein Release-Paket erscheint weiter zum
        // Termin und lässt sich weiter zurücknehmen (4.5.1).
        $write = fn (): array => $this->rewriteRows($oldRelative, $newRelative, $rows);
        $contents = fn (): ?array => $this->contentsOf($rows);
        if (ReleaseService::isUsed()) {
            $write = fn (): array => (new ReleaseRepository($this->db))->keepDuring(fn (): array => $this->rewriteRows($oldRelative, $newRelative, $rows), $contents);
        }

        return ApprovalRunService::getInstance()->keepDuring($write, $contents);
    }

    /**
     * Inhalte, deren Stand sich mit diesen Zeilen ändert; null, wenn es beliebige sein können (Vorlagen, SEO-Angaben).
     *
     * @param list<array{0:string, 1:int}> $rows
     * @return list<array{0:string, 1:int}>|null Inhaltsart und ID
     */
    private function contentsOf(array $rows): ?array
    {
        $contents = [];
        foreach ($rows as [$table, $id]) {
            if (in_array($table, ['reusable_blocks', 'seo_meta'], true)) {
                return null;
            }
            $type = self::TARGETS[$table]['type'] ?? '';
            if ($type !== '') {
                $contents[] = $type[0] === '@' ? $this->entity($table, $id) : [$type, $id];
            }
        }

        return $contents;
    }

    /**
     * @param list<array{0:string, 1:int}> $rows
     * @return array{updated: int, leftover: string, changed: list<array{0:string, 1:int}>}
     */
    private function rewriteRows(string $oldRelative, string $newRelative, array $rows): array
    {
        $updated = 0;
        $leftover = '';
        $changed = [];
        $prefix = $this->db->getPrefix();
        foreach ($rows as [$table, $id]) {
            $target = self::TARGETS[$table] ?? null;
            if ($target === null) {
                continue;
            }
            $columns = $this->existingColumns($table, $target['columns']);
            if ($columns === []) {
                continue;
            }
            if ($table === ContentDraftRepository::TABLE) {
                $result = (new ContentDraftRepository($this->db))->rewriteTexts($id, fn (string $value): array => $this->rewriteValue($value, $oldRelative, $newRelative));
                $updated += $result['count'];
                $leftover = $result['leftover'] ? $table : $leftover;
                if ($result['count'] > 0) {
                    $changed[] = $this->entity($table, $id);
                }
                continue;
            }
            $row = $this->db->get_row('SELECT ' . implode(', ', $columns) . " FROM {$prefix}{$table} WHERE id = ? LIMIT 1", [$id]);
            if ($row === null) {
                continue;
            }
            $set = [];
            $params = [];
            foreach ($columns as $column) {
                $value = (string) ($row->{$column} ?? '');
                if ($value === '') {
                    continue;
                }
                $result = $column === 'before_json' ? $this->rewriteJson($value, $oldRelative, $newRelative) : $this->rewriteValue($value, $oldRelative, $newRelative);
                if ($result['leftover']) {
                    $leftover = $table;
                }
                if ($result['count'] > 0) {
                    $set[] = $column . ' = ?';
                    $params[] = $result['value'];
                    $updated += $result['count'];
                }
            }
            if ($set === []) {
                continue;
            }
            if ($this->db->columnExists($prefix . $table, 'updated_at')) {
                $set[] = 'updated_at = updated_at';
            }
            $params[] = $id;
            $this->db->execute("UPDATE {$prefix}{$table} SET " . implode(', ', $set) . ' WHERE id = ?', $params);
            if (str_starts_with($target['type'], '@')) {
                $changed[] = $this->entity($table, $id);
            } elseif ($target['type'] !== '') {
                $changed[] = [$target['type'], $target['type'] === 'theme' ? 0 : $id];
            }
        }

        return ['updated' => $updated, 'leftover' => $leftover, 'changed' => $changed];
    }

    /** @return array{0: string, 1: int} Inhaltsart und ID, zu denen die Zeile gehört */
    private function entity(string $table, int $id): array
    {
        if (self::TARGETS[$table]['type'] === '@download') {
            return ['download', (int) $this->db->get_var("SELECT download_id FROM {$this->db->getPrefix()}{$table} WHERE id = ? LIMIT 1", [$id])];
        }
        $entity = $this->db->get_row("SELECT entity_type, entity_id FROM {$this->db->getPrefix()}{$table} WHERE id = ? LIMIT 1", [$id]);

        return [(string) ($entity->entity_type ?? ''), (int) ($entity->entity_id ?? 0)];
    }

    /**
     * Ein Feldwert. Ersetzt wird nur der Dateiname im selben Ordner; Schreibweise und Trennzeichen (`/`, `\/`, `%2F`) bleiben.
     *
     * @return array{value: string, count: int, leftover: bool}
     */
    public function rewriteValue(string $value, string $oldRelative, string $newRelative): array
    {
        $unchanged = ['value' => $value, 'count' => 0, 'leftover' => false];
        $oldExtension = (string) pathinfo($oldRelative, PATHINFO_EXTENSION);
        $newExtension = (string) pathinfo($newRelative, PATHINFO_EXTENSION);
        if ($oldExtension === '' || $newExtension === '' || dirname($oldRelative) !== dirname($newRelative) || !str_contains($value, basename($oldRelative))) {
            return $unchanged;
        }
        $path = implode('(?:\\\\?/|%2[Ff])', array_map(static fn (string $part): string => preg_quote($part, '~'), explode('/', $oldRelative)));
        $pattern = '~([^\s"\'<>(),;|\[\]{}]*)(' . $path . ')(?![A-Za-z0-9_\-]|\.[A-Za-z0-9])~';
        // PHP-serialisierte Werte tragen Längenangaben; eine andere Endung machte sie unlesbar.
        $serialized = preg_match('/^(?:[aOC]:\d+:|s:\d+:")/', $value) === 1;
        $count = 0;
        $leftover = false;
        $result = preg_replace_callback($pattern, function (array $match) use ($value, $oldRelative, $newRelative, $serialized, &$count, &$leftover): string {
            $kind = $this->classify($match[1]);
            if ($kind === 'own' && !$serialized) {
                $count++;

                return $match[1] . substr($match[2], 0, -strlen(basename($oldRelative))) . basename($newRelative);
            }
            // Bloßer Pfad ohne uploads/ als ganzer Feld- oder JSON-Wert: Bedeutung unklar, Original behalten.
            if ($kind === 'own' || ($kind === 'bare' && (trim($value) === $oldRelative || str_contains($value, '"' . $match[2])))) {
                $leftover = true;
            }

            return $match[0];
        }, $value);
        if (!is_string($result)) {
            return ['value' => $value, 'count' => 0, 'leftover' => true];
        }

        return ['value' => $result, 'count' => $count, 'leftover' => $leftover];
    }

    /**
     * JSON, dessen Texte selbst wieder JSON sein können (Editor-Inhalt): jeder Text einzeln, damit die doppelte Maskierung keinen Pfad verdeckt.
     *
     * @return array{value: string, count: int, leftover: bool}
     */
    private function rewriteJson(string $value, string $oldRelative, string $newRelative): array
    {
        $data = json_decode($value, true);
        if (!is_array($data)) {
            return $this->rewriteValue($value, $oldRelative, $newRelative);
        }
        $count = 0;
        $leftover = false;
        array_walk_recursive($data, function (mixed &$text) use ($oldRelative, $newRelative, &$count, &$leftover): void {
            if (is_string($text) && $text !== '') {
                $result = $this->rewriteValue($text, $oldRelative, $newRelative);
                $text = $result['value'];
                $count += $result['count'];
                $leftover = $leftover || $result['leftover'];
            }
        });

        return ['value' => $count > 0 ? ContentDraftRepository::encode($data) : $value, 'count' => $count, 'leftover' => $leftover];
    }

    /** Text vor dem Pfad einordnen: `own` (Adresse dieser Installation), `bare` (nichts davor) oder `other`. */
    private function classify(string $before): string
    {
        $before = html_entity_decode(str_replace('\\/', '/', $before), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $before = (string) preg_replace('/%2F/i', '/', $before);
        if (preg_match('~^(.*?)media-file\?(?:[^?]*&)?path=(?:uploads/)?$~s', $before, $delivery) === 1) {
            $base = self::lastToken($delivery[1]);
        } else {
            $before = self::lastToken($before);
            if ($before === '') {
                return 'bare';
            }
            if (preg_match('~^(.*/|)uploads/$~', $before, $upload) !== 1) {
                return 'other';
            }
            $base = $upload[1];
        }
        if (preg_match('~^(?:https?:)?//([^/:]+)(?::\d+)?(/.*)$~i', $base, $absolute) === 1) {
            if (!in_array(strtolower($absolute[1]), $this->hosts, true)) {
                return 'other';
            }
            $base = $absolute[2];
        }
        $base = (string) preg_replace('~^(?:\./|(?:\.\./)+)~', '', $base);
        $base = trim($base, '/');

        return $base === '' || $base === $this->sitePath ? 'own' : 'other';
    }

    /** Beginn der Adresse: nach JSON-Escapes (`\n`, `\u003c`) und nach Trennzeichen wie `src=` oder `"`. */
    private static function lastToken(string $before): string
    {
        $before = (string) preg_replace('~^.*\\\\(?:[bfnrt"]|u[0-9A-Fa-f]{4})~s', '', $before);

        return (string) preg_replace('~^.*[\s"\'<>(),;=]~s', '', $before);
    }

    /**
     * @param list<string> $columns
     * @param callable(string, int): void $found
     */
    private function scan(string $table, array $columns, callable $found): void
    {
        if ($columns === []) {
            return;
        }
        $columns = array_map(static fn (string $column): string => '`' . str_replace('`', '', $column) . '`', $columns);
        $hasId = $this->db->columnExists($this->db->getPrefix() . $table, 'id');
        $where = implode(' OR ', array_map(static fn (string $column): string => $column . " LIKE '%.jp%' OR " . $column . " LIKE '%.png%' OR " . $column . " LIKE '%.gif%' OR " . $column . " LIKE '%.webp%'", $columns));
        $select = 'SELECT ' . ($hasId ? 'id AS cms_scan_id, ' : '') . implode(', ', $columns) . " FROM `{$this->db->getPrefix()}{$table}` WHERE ";
        $last = null;
        $offset = 0;
        do {
            $rows = $hasId && $last !== null
                ? $this->db->get_results($select . "id > ? AND ({$where}) ORDER BY id LIMIT " . self::PAGE_SIZE, [$last])
                : $this->db->get_results($select . "({$where})" . ($hasId ? ' ORDER BY id' : '') . ' LIMIT ' . self::PAGE_SIZE . ($hasId ? '' : ' OFFSET ' . $offset));
            foreach ($rows as $row) {
                $values = get_object_vars($row);
                $id = (int) ($values['cms_scan_id'] ?? 0);
                $last = $values['cms_scan_id'] ?? null;
                unset($values['cms_scan_id']);
                foreach ($values as $value) {
                    // `%2F` zuerst auflösen, sonst hinge das „2F“ am Dateinamen.
                    $text = str_ireplace('%2F', '/', (string) $value);
                    if (preg_match_all(self::IMAGE_NAME, $text, $matches) > 0) {
                        foreach (array_unique($matches[0]) as $name) {
                            $found(strtolower($name), $id);
                        }
                    }
                }
            }
            $offset += self::PAGE_SIZE;
        } while (count($rows) === self::PAGE_SIZE);
    }

    /** @return array<string, list<string>> Tabelle ohne Präfix → Textspalten */
    private function textColumns(): array
    {
        $prefix = $this->db->getPrefix();
        $own = array_flip($this->db->prefixedTableNames());
        $result = [];
        foreach ($this->db->get_results(
            "SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND (DATA_TYPE IN ('tinytext', 'text', 'mediumtext', 'longtext', 'json') OR (DATA_TYPE = 'varchar' AND CHARACTER_MAXIMUM_LENGTH >= 100))"
        ) as $row) {
            $table = (string) $row->table_name;
            if (isset($own[$table])) {
                $result[substr($table, strlen($prefix))][] = (string) $row->column_name;
            }
        }

        return $result;
    }

    /**
     * @param list<string> $columns
     * @return list<string>
     */
    private function existingColumns(string $table, array $columns): array
    {
        static $known = [];
        $key = $this->db->getPrefix() . $table;

        return $known[$key] ??= array_values(array_filter($columns, fn (string $column): bool => $this->db->columnExists($key, $column)));
    }
}
