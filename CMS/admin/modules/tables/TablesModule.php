<?php
declare(strict_types=1);

/**
 * Tables Module – CRUD-Logik für Site-Tabellen
 *
 * Arbeitet direkt mit der cms_site_tables Tabelle.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Database;
use CMS\Http\BulkAction;
use CMS\Logger;
use CMS\Services\Content\EditVersionGuard;
use CMS\Services\PurifierService;
use CMS\Services\SiteTable\SiteTableContentSource;
use CMS\Services\SiteTable\SiteTableDisplaySettings;
use CMS\Services\SiteTable\SiteTableLayouts;
use CMS\Services\SiteTable\SiteTableSql;

class TablesModule
{
    /**
     * FUN-410-32: Hub-Sites teilen sich die Tabelle site_tables. Diese Seite arbeitet nur mit Tabellen, die nicht im
     * Papierkorb liegen – sonst ließe sich eine Hub-Site über ihre ID endgültig löschen oder in eine Tabelle umwandeln.
     */
    private const TABLE_SCOPE = SiteTableSql::IS_TABLE . ' AND trashed_at IS NULL';

    private const LIST_ORDER = 'updated_at DESC, id DESC';
    private const MAX_TABLE_NAME_LENGTH = 150;
    private const MAX_DESCRIPTION_LENGTH = 1000;
    private const MAX_COLUMNS = 25;
    private const MAX_ROWS = 250;
    private const MAX_COLUMN_LABEL_LENGTH = 80;
    private const MAX_CELL_LENGTH = 5000;
    private const MAX_CSV_BYTES = 512 * 1024;
    /** wie CMS_ADMIN_SITE_TABLES_MAX_ROWS_JSON_LENGTH in admin/site-tables.php */
    private const MAX_ROWS_JSON_BYTES = 500000;

    private Database $db;
    private Logger $logger;
    private string $prefix;
    private ?bool $hasTableSlugColumn = null;

    /** @var list<string> */
    private const ALLOWED_STYLE_THEMES = ['default', 'stripe', 'hover', 'cell-border'];

    private const DEFAULT_SETTINGS = [
        'responsive'         => true,
        'style_theme'        => 'default',
        'caption'            => '',
        'aria_label'         => '',
        'allow_export_csv'   => false,
        'allow_export_json'  => false,
        'enable_search'      => true,
        'enable_sorting'     => true,
        'enable_pagination'  => true,
        'page_size'          => 10,
        'highlight_rows'     => false,
        'custom_css'         => '',
        'content_source_enabled' => false,
        'content_source_mode'    => 'items',
        'content_source_item_keys' => [],
        'content_source_category_id' => 0,
        // 4.4.0 (V44-12): leer = bisheriges Layout
        'layout_template'    => '',
        'source_note'        => '',
    ];

    private const SETTINGS_BOOL_FIELDS = [
        'show_meta_panel',
        'show_table_name',
        'show_description',
        'show_export_links',
        'show_caption',
        'responsive_default',
    ];

    public function __construct()
    {
        $this->db     = Database::instance();
        $this->logger = Logger::instance()->withChannel('admin.site-tables');
        $this->prefix = $this->db->getPrefix();
    }

    /**
     * Daten für die Listenansicht.
     *
     * Audit 4.3.6 (PERF-03): seitenweise (`$page`, `$perPage` aus CMS\Http\ListPagination) statt fest der 200 zuletzt
     * geänderten Tabellen.
     */
    public function getListData(string $search = '', int $page = 1, int $perPage = 0): array
    {
        $search = $this->sanitizeSearchTerm($search);

        $where  = 'WHERE ' . self::TABLE_SCOPE;
        $params = [];
        if ($search !== '') {
            $where   .= ' AND (table_name LIKE ? OR description LIKE ?)';
            $params[] = '%' . \cms_escape_like($search) . '%';
            $params[] = '%' . \cms_escape_like($search) . '%';
        }

        // TABLE_SCOPE schließt Hub-Sites schon in SQL aus; Zählung und Seite mit demselben WHERE.
        $total = (int) ($this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}site_tables {$where}", $params) ?? 0);
        $paging = \CMS\Http\ListPagination::resolve($total, $page, $perPage > 0 ? $perPage : \CMS\Http\ListPagination::PAGE_SIZES[0]);

        $tables = $this->db->get_results(
            "SELECT id, table_name, description,
                    settings_json,
                    " . SiteTableSql::length('columns_json') . " AS col_count,
                    " . SiteTableSql::length('rows_json') . " AS row_count,
                    created_at, updated_at
             FROM {$this->prefix}site_tables
             {$where}
             ORDER BY " . self::LIST_ORDER . "
             LIMIT " . $paging['per_page'] . ' OFFSET ' . $paging['offset'],
            $params
        ) ?: [];

        $tables = array_values(array_map(function ($table): array {
            $item = (array)$table;
            $settings = \CMS\Json::decodeArray($item['settings_json'] ?? null, []);
            $item['content_mode'] = (string)($settings['content_mode'] ?? 'table');
            return $this->normalizeListRow($item);
        }, $tables));

        return [
            'tables' => $tables,
            'total'  => $total,
            'pagination' => $paging,
            'search' => $search,
            'bulk' => self::bulkAction(),
        ];
    }

    /**
     * Daten für Edit/Create
     */
    public function getEditData(?int $id, array $formValues = []): array
    {
        $displaySettings = $this->loadDisplaySettings();
        $styleOptions = array_intersect_key(
            SiteTableDisplaySettings::styleOptions(),
            array_flip($displaySettings['enabled_styles'])
        );

        $table = null;
        $missing = false;
        $version = '';
        if ($id !== null) {
            $table = $this->db->get_row(
                "SELECT * FROM {$this->prefix}site_tables WHERE id = ? AND " . self::TABLE_SCOPE,
                [$id]
            );
            if ($table) {
                $table = (array)$table;
                $version = self::version($table);
                $storedSettings = \CMS\Json::decodeArray($table['settings_json'] ?? null, []);
                $normalizedColumns = $this->normalizeColumns(\CMS\Json::decodeArray($table['columns_json'] ?? null, []), SiteTableLayouts::get($storedSettings['layout_template'] ?? '') !== null);
                $table['columns'] = $normalizedColumns['columns'];
                $normalizedRows = $this->normalizeRows(\CMS\Json::decodeArray($table['rows_json'] ?? null, []), $table['columns'], $normalizedColumns['sources']);
                $table['rows'] = $normalizedRows['rows'];
                $table['settings'] = array_merge(
                    self::DEFAULT_SETTINGS,
                    $storedSettings
                );

                $selectedStyle = (string) ($table['settings']['style_theme'] ?? '');
                if (!isset($styleOptions[$selectedStyle])) {
                    $table['settings']['style_theme'] = $displaySettings['default_style'];
                }
            } else {
                $missing = true;
            }
        }

        if ($formValues !== []) {
            $table = $this->applyFormValuesToTable($table, $formValues);
            if ($table !== null) {
                $selectedStyle = (string) ($table['settings']['style_theme'] ?? '');
                if (!isset($styleOptions[$selectedStyle])) {
                    $table['settings']['style_theme'] = $displaySettings['default_style'];
                }
            }
        }

        $editorColumns = is_array($table['columns'] ?? null) ? $table['columns'] : [];
        $editorRows = is_array($table['rows'] ?? null) ? $table['rows'] : [];

        return [
            'table'            => $table,
            'isNew'            => $table === null,
            'missing'          => $missing,
            'editVersion'      => $version,
            'editForm'         => $formValues,
            'defaults'         => self::DEFAULT_SETTINGS,
            'displaySettings'  => $displaySettings,
            'styleOptions'     => $styleOptions,
            'editorSummary'    => $this->buildEditorSummary($editorColumns, $editorRows),
            'editorConfigJson' => $this->encodeEditorConfig($editorColumns, $editorRows),
            'layouts'          => SiteTableLayouts::all(),
            'contentSource'    => SiteTableContentSource::adminOptions($this->db, $this->prefix),
            'editorLimits'     => [
                'maxColumns' => self::MAX_COLUMNS,
                'maxRows' => self::MAX_ROWS,
                'maxColumnLabelLength' => self::MAX_COLUMN_LABEL_LENGTH,
                'maxCellLength' => self::MAX_CELL_LENGTH,
            ],
        ];
    }

    public function getSettingsData(): array
    {
        $settings = $this->loadDisplaySettings();

        $tableCount = (int) ($this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}site_tables WHERE " . SiteTableSql::IS_TABLE
        ) ?? 0);

        return [
            'settings' => $settings,
            'styleOptions' => SiteTableDisplaySettings::styleOptions(),
            'stats' => [
                'table_count' => $tableCount,
                'enabled_style_count' => count($settings['enabled_styles']),
            ],
        ];
    }

    public function saveDisplaySettings(array $post): array
    {
        $settings = [];

        foreach (self::SETTINGS_BOOL_FIELDS as $field) {
            $settings[$field] = isset($post[$field]);
        }

        $enabledStyles = $post['enabled_styles'] ?? [];
        $settings['enabled_styles'] = is_array($enabledStyles) ? $enabledStyles : [];
        $settings['default_style'] = trim((string) ($post['default_style'] ?? 'default'));
        $settings = SiteTableDisplaySettings::normalize($settings);

        try {
            $this->saveOption(SiteTableDisplaySettings::OPTION_KEY, json_encode($settings, JSON_UNESCAPED_UNICODE));
            return ['success' => true, 'message' => 'Tabellen-Einstellungen gespeichert.'];
        } catch (\Throwable $e) {
            return $this->failResult('Tabellen-Einstellungen konnten nicht gespeichert werden.', $e, [
                'context' => 'save_settings',
            ]);
        }
    }

    /** @param array<string, mixed> $row */
    private static function version(array $row): string
    {
        return EditVersionGuard::fingerprint(array_map(static fn (string $column): mixed => $row[$column] ?? null, ['table_name', 'description', 'columns_json', 'rows_json', 'settings_json']));
    }

    /**
     * Tabelle speichern
     */
    public function save(array $post): array
    {
        $id = (int) ($post['id'] ?? 0);

        return $id <= 0 ? $this->persist($post) : EditVersionGuard::guardedSave('table:' . $id, $post, function () use ($id): string {
            $row = $this->db->get_row("SELECT * FROM {$this->prefix}site_tables WHERE id = ? AND " . self::TABLE_SCOPE, [$id]);

            return $row ? self::version((array) $row) : '';
        }, fn (): array => $this->persist($post));
    }

    private function persist(array $post): array
    {
        $id          = (int)($post['id'] ?? 0);
        $tableName   = $this->sanitizeText((string)($post['table_name'] ?? ''), self::MAX_TABLE_NAME_LENGTH);
        $description = $this->sanitizeText((string)($post['description'] ?? ''), self::MAX_DESCRIPTION_LENGTH);
        $displaySettings = $this->loadDisplaySettings();

        if ($tableName === '') {
            return ['success' => false, 'error' => 'Tabellenname darf nicht leer sein.'];
        }

        // Settings zusammenstellen
        $settings = self::DEFAULT_SETTINGS;
        $settings['content_mode'] = 'table';
        foreach (self::DEFAULT_SETTINGS as $key => $default) {
            if (is_bool($default)) {
                $settings[$key] = isset($post['setting_' . $key]);
            } elseif (is_int($default)) {
                $settings[$key] = (int)($post['setting_' . $key] ?? $default);
            } elseif (is_array($default)) {
                $settings[$key] = $default;
            } else {
                $settings[$key] = trim((string)($post['setting_' . $key] ?? $default));
            }
        }

        $settings['style_theme'] = $this->normalizeStyleTheme((string) ($settings['style_theme'] ?? 'default'));
        $settings['caption'] = $this->sanitizeText((string) ($settings['caption'] ?? ''), 255);
        $settings['aria_label'] = $this->sanitizeText((string) ($settings['aria_label'] ?? ''), 255);
        $settings['page_size'] = $this->normalizeInteger((int) ($settings['page_size'] ?? 10), 5, 100, 10);
        $layout = SiteTableLayouts::get($settings['layout_template']);
        $settings['layout_template'] = $layout !== null ? $settings['layout_template'] : '';
        $settings['source_note'] = $layout !== null ? $this->sanitizeText($settings['source_note'], 255) : '';

        $contentSource = SiteTableContentSource::normalizeSettings(
            isset($post['setting_content_source_enabled']),
            $post['content_source_mode'] ?? '',
            $post['content_source_item_keys'] ?? [],
            $post['content_source_category_id'] ?? 0
        );
        if ($contentSource['error'] !== '') {
            return ['success' => false, 'error' => $contentSource['error']];
        }

        $selectionError = SiteTableContentSource::validateSelection($this->db, $this->prefix, $contentSource);
        if ($selectionError !== '') {
            return ['success' => false, 'error' => $selectionError];
        }

        $settings['content_source_enabled'] = $contentSource['enabled'];
        $settings['content_source_mode'] = $contentSource['mode'];
        $settings['content_source_item_keys'] = $contentSource['item_keys'];
        $settings['content_source_category_id'] = $contentSource['category_id'];

        if ($contentSource['enabled']) {
            $columns = SiteTableContentSource::buildColumns([
                'mode' => $contentSource['mode'],
                'item_keys' => $contentSource['item_keys'],
                'category_id' => $contentSource['category_id'],
            ]);
            $rows = SiteTableContentSource::buildRows($this->db, $this->prefix, [
                'mode' => $contentSource['mode'],
                'item_keys' => $contentSource['item_keys'],
                'category_id' => $contentSource['category_id'],
            ], self::MAX_ROWS);
        } else {
            // Spalten & Zeilen aus JSON-Feldern
            $columns = $this->decodeEditorArrayPayload($post['columns_json'] ?? null);
            if ($columns === null) {
                return ['success' => false, 'error' => 'Ungültige Spalten-Konfiguration. Bitte Editor neu laden und erneut versuchen.'];
            }

            $rows = $this->decodeEditorArrayPayload($post['rows_json'] ?? null);
            if ($rows === null) {
                return ['success' => false, 'error' => 'Ungültige Zeilen-Konfiguration. Bitte Editor neu laden und erneut versuchen.'];
            }

            $normalizedColumns = $this->normalizeColumns($columns, $layout !== null);
            if ($normalizedColumns['error'] !== '') {
                return ['success' => false, 'error' => $normalizedColumns['error']];
            }

            $normalizedRows = $this->normalizeRows($rows, $normalizedColumns['columns'], $normalizedColumns['sources']);
            if ($normalizedRows['error'] !== '') {
                return ['success' => false, 'error' => $normalizedRows['error']];
            }

            $columns = $normalizedColumns['columns'];
            $rows = $normalizedRows['rows'];
        }

        if (!in_array((string) $settings['style_theme'], $displaySettings['enabled_styles'], true)) {
            $settings['style_theme'] = $displaySettings['default_style'];
        }

        $columnsJson  = json_encode($columns, JSON_UNESCAPED_UNICODE);
        $rowsJson     = json_encode($rows, JSON_UNESCAPED_UNICODE);
        $settingsJson = json_encode($settings, JSON_UNESCAPED_UNICODE);
        $tableSlug    = $this->buildUniqueTableSlug($tableName, $id > 0 ? $id : null);

        try {
            if ($id > 0) {
                $params = [$tableName, $description, $columnsJson, $rowsJson, $settingsJson];
                $sql = "UPDATE {$this->prefix}site_tables 
                        SET table_name = ?, description = ?, columns_json = ?, rows_json = ?, settings_json = ?";
                if ($this->hasTableSlugColumn()) {
                    $sql .= ', table_slug = ?';
                    $params[] = $tableSlug;
                }
                $sql .= ', updated_at = NOW() WHERE id = ? AND ' . self::TABLE_SCOPE;
                $params[] = $id;
                if ($this->db->execute($sql, $params)->rowCount() < 1 && $this->db->get_var("SELECT id FROM {$this->prefix}site_tables WHERE id = ? AND " . self::TABLE_SCOPE, [$id]) === null) {
                    return ['success' => false, 'error' => 'Tabelle wurde nicht gefunden.'];
                }
                \CMS\Services\FeatureHooks\SaveHooks::fire('cms_after_site_table_save', $id);

                return ['success' => true, 'id' => $id, 'message' => 'Tabelle aktualisiert.'];
            } else {
                $columns = ['table_name', 'description', 'columns_json', 'rows_json', 'settings_json', 'created_at', 'updated_at'];
                $placeholders = ['?', '?', '?', '?', '?', 'NOW()', 'NOW()'];
                $params = [$tableName, $description, $columnsJson, $rowsJson, $settingsJson];
                if ($this->hasTableSlugColumn()) {
                    $columns[] = 'table_slug';
                    $placeholders[] = '?';
                    $params[] = $tableSlug;
                }
                $this->db->execute(
                    "INSERT INTO {$this->prefix}site_tables (" . implode(', ', $columns) . ")
                     VALUES (" . implode(', ', $placeholders) . ")",
                    $params
                );
                $newId = (int)$this->db->lastInsertId();
                \CMS\Services\FeatureHooks\SaveHooks::fire('cms_after_site_table_save', $newId);

                return ['success' => true, 'id' => $newId, 'message' => 'Tabelle erstellt.'];
            }
        } catch (\Throwable $e) {
            return $this->failResult('Tabelle konnte nicht gespeichert werden.', $e, [
                'context' => 'save',
                'table_id' => $id,
                'table_name' => $tableName,
            ]);
        }
    }

    /**
     * CSV-Datei in den Editor laden (V44-12). Gespeichert wird erst mit dem Formular.
     *
     * Die erste Zeile enthält die Spaltennamen. „Anhängen“ ordnet Spalten nach dem Namen zu und ergänzt neue.
     *
     * @return array{success: bool, message?: string, error?: string, values?: array<string, mixed>}
     */
    public function importCsv(array $post, mixed $file): array
    {
        try {
            [$header, $records] = \CMS\Services\CsvExchange::parseTable(\CMS\Services\CsvExchange::readUploadedFile($file, self::MAX_CSV_BYTES), self::MAX_COLUMNS, self::MAX_ROWS);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $append = ($post['csv_mode'] ?? '') === 'append';
        $columns = $this->decodeEditorArrayPayload($post['columns_json'] ?? null) ?? [];
        $rows = $append ? ($this->decodeEditorArrayPayload($post['rows_json'] ?? null) ?? []) : [];
        $types = array_column($columns, 'type', 'label');
        $imported = $this->normalizeColumns(array_map(static fn (string $label): array => ['label' => $label, 'type' => $types[trim($label)] ?? 'text'], $header), true);
        $known = $append ? $columns : [];
        foreach ($imported['columns'] as $column) {
            if (!in_array($column['label'], array_column($known, 'label'), true)) {
                $known[] = $column;
            }
        }
        foreach ($records as $record) {
            $rows[] = array_combine(array_column($imported['columns'], 'label'), $record);
        }
        $rowsJson = (string) json_encode($rows, JSON_UNESCAPED_UNICODE);
        if (strlen($rowsJson) > self::MAX_ROWS_JSON_BYTES) {
            return ['success' => false, 'error' => 'Die Daten der CSV-Datei sind zu groß für eine Tabelle.'];
        }
        if (count($known) > self::MAX_COLUMNS || count($rows) > self::MAX_ROWS) {
            return ['success' => false, 'error' => 'Mit dem Import hätte die Tabelle mehr als ' . self::MAX_COLUMNS . ' Spalten oder ' . self::MAX_ROWS . ' Zeilen.'];
        }

        return [
            'success' => true,
            'message' => count($records) . ' Zeilen aus der CSV-Datei geladen. Prüfe die Tabelle und speichere sie.',
            'values' => ['columns_json' => (string) json_encode($known, JSON_UNESCAPED_UNICODE), 'rows_json' => $rowsJson] + $post,
        ];
    }

    /**
     * Tabelle löschen
     */
    public function delete(int $id): array
    {
        if ($id <= 0) {
            return ['success' => false, 'error' => 'Ungültige Tabellen-ID.'];
        }

        $existingId = $this->db->get_var(
            "SELECT id FROM {$this->prefix}site_tables WHERE id = ? AND " . self::TABLE_SCOPE . " LIMIT 1",
            [$id]
        );

        if ($existingId === null) {
            return ['success' => false, 'error' => 'Tabelle wurde nicht gefunden.'];
        }

        try {
            $statement = $this->db->execute("DELETE FROM {$this->prefix}site_tables WHERE id = ? AND " . self::TABLE_SCOPE . " LIMIT 1", [$id]);
            if ($statement->rowCount() < 1) {
                return ['success' => false, 'error' => 'Tabelle wurde zwischenzeitlich entfernt. Bitte Liste neu laden.'];
            }

            \CMS\Services\FeatureHooks\SaveHooks::fire('cms_site_table_deleted', $id);

            return ['success' => true, 'message' => 'Tabelle gelöscht.'];
        } catch (\Throwable $e) {
            return $this->failResult('Tabelle konnte nicht gelöscht werden.', $e, [
                'context' => 'delete',
                'table_id' => $id,
            ]);
        }
    }

    /**
     * Tabelle duplizieren
     */
    public function duplicate(int $id): array
    {
        $source = $this->db->get_row(
            "SELECT * FROM {$this->prefix}site_tables WHERE id = ? AND " . self::TABLE_SCOPE,
            [$id]
        );

        if (!$source) {
            return ['success' => false, 'error' => 'Tabelle nicht gefunden.'];
        }

        $sourceData = (array)$source;

        try {
            $copyName = ($sourceData['table_name'] ?? 'Tabelle') . ' (Kopie)';
            $columns = ['table_name', 'description', 'columns_json', 'rows_json', 'settings_json', 'created_at', 'updated_at'];
            $placeholders = ['?', '?', '?', '?', '?', 'NOW()', 'NOW()'];
            $params = [
                $copyName,
                $sourceData['description'] ?? '',
                $sourceData['columns_json'] ?? '[]',
                $sourceData['rows_json'] ?? '[]',
                $sourceData['settings_json'] ?? '{}',
            ];
            if ($this->hasTableSlugColumn()) {
                $columns[] = 'table_slug';
                $placeholders[] = '?';
                $params[] = $this->buildUniqueTableSlug((string)$copyName, null);
            }
            $this->db->execute(
                "INSERT INTO {$this->prefix}site_tables (" . implode(', ', $columns) . ")
                 VALUES (" . implode(', ', $placeholders) . ")",
                $params
            );
            $newId = (int)$this->db->lastInsertId();
            \CMS\Services\FeatureHooks\SaveHooks::fire('cms_after_site_table_save', $newId);

            return ['success' => true, 'id' => $newId, 'message' => 'Tabelle dupliziert.'];
        } catch (\Throwable $e) {
            return $this->failResult('Tabelle konnte nicht dupliziert werden.', $e, [
                'context' => 'duplicate',
                'table_id' => $id,
            ]);
        }
    }

    /** 4.5.1: Mehrfachauswahl der Liste. */
    public static function bulkAction(): BulkAction
    {
        return new BulkAction('tablesBulk', [
            'duplicate' => ['label' => 'Duplizieren', 'done' => ['Eine Tabelle dupliziert.', '%d Tabellen dupliziert.'], 'max' => 20],
            'delete' => [
                'label' => 'Löschen', 'done' => ['Eine Tabelle gelöscht.', '%d Tabellen gelöscht.'], 'danger' => true,
                'question' => ['Eine Tabelle löschen?', '%d Tabellen löschen?'],
                'warning' => 'Wo eine Tabelle eingebunden ist, erscheint danach nichts mehr. Das lässt sich nicht rückgängig machen.',
            ],
        ]);
    }

    /** @param array<string, mixed> $post */
    public function bulk(array $post): array
    {
        return self::bulkAction()->handle($post, fn (string $id, string $action): array => match ($action) {
            'duplicate' => $this->duplicate((int) $id),
            'delete' => $this->delete((int) $id),
        }, ['name' => fn (string $id): string => (string) $this->db->get_var("SELECT table_name FROM {$this->prefix}site_tables WHERE id = ? AND " . self::TABLE_SCOPE, [(int) $id])]);
    }

    private function sanitizeSearchTerm(string $search): string
    {
        $search = preg_replace('/[\x00-\x1F\x7F]/u', '', $search) ?? '';

        return trim($search);
    }

    /**
     * @return array<int, mixed>|null
     */
    private function decodeEditorArrayPayload(mixed $payload): ?array
    {
        if ($payload === null) {
            return [];
        }

        if (is_string($payload)) {
            $payload = trim($payload);
        } elseif (is_scalar($payload)) {
            $payload = trim((string) $payload);
        } else {
            return null;
        }

        if ($payload === '') {
            return [];
        }

        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function sanitizeText(string $value, int $maxLength): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', trim(\CMS\PlainText::stripTags($value))) ?? '';

        return function_exists('mb_substr')
            ? mb_substr($value, 0, $maxLength)
            : substr($value, 0, $maxLength);
    }

    private function normalizeStyleTheme(string $value): string
    {
        return in_array($value, self::ALLOWED_STYLE_THEMES, true) ? $value : 'default';
    }

    private function normalizeInteger(int $value, int $min, int $max, int $fallback): int
    {
        if ($value < $min || $value > $max) {
            return $fallback;
        }

        return $value;
    }

    private function applyFormValuesToTable(?array $table, array $formValues): array
    {
        $table ??= [
            'id' => max(0, (int) ($formValues['id'] ?? 0)),
            'table_name' => '',
            'description' => '',
            'columns' => [],
            'rows' => [],
            'settings' => self::DEFAULT_SETTINGS,
        ];

        $table['table_name'] = (string) ($formValues['table_name'] ?? ($table['table_name'] ?? ''));
        $table['description'] = (string) ($formValues['description'] ?? ($table['description'] ?? ''));

        $columnSources = [];
        $columns = $this->decodeEditorArrayPayload($formValues['columns_json'] ?? null);
        if (is_array($columns)) {
            $normalizedColumns = $this->normalizeColumns($columns, SiteTableLayouts::get($formValues['setting_layout_template'] ?? '') !== null);
            $columnSources = $normalizedColumns['sources'];
            $table['columns'] = $normalizedColumns['columns'];
        }

        $rows = $this->decodeEditorArrayPayload($formValues['rows_json'] ?? null);
        if (is_array($rows)) {
            $normalizedRows = $this->normalizeRows($rows, is_array($table['columns'] ?? null) ? $table['columns'] : [], $columnSources);
            $table['rows'] = $normalizedRows['rows'];
        }

        $settings = array_merge(self::DEFAULT_SETTINGS, is_array($table['settings'] ?? null) ? $table['settings'] : []);
        foreach (self::DEFAULT_SETTINGS as $key => $default) {
            if ($key === 'content_source_item_keys') {
                $settings[$key] = is_array($formValues[$key] ?? null)
                    ? array_values(array_map('strval', $formValues[$key]))
                    : (is_array($settings[$key] ?? null) ? $settings[$key] : []);
                continue;
            }

            if ($key === 'content_source_category_id') {
                $settings[$key] = max(0, (int) ($formValues[$key] ?? ($settings[$key] ?? 0)));
                continue;
            }

            if (is_bool($default)) {
                $settings[$key] = !empty($formValues['setting_' . $key]);
            } elseif (is_int($default)) {
                $settings[$key] = (int) ($formValues['setting_' . $key] ?? $settings[$key] ?? $default);
            } elseif (is_array($default)) {
                $settings[$key] = is_array($settings[$key] ?? null) ? $settings[$key] : $default;
            } else {
                $settings[$key] = (string) ($formValues['setting_' . $key] ?? $settings[$key] ?? $default);
            }
        }

        $contentSource = SiteTableContentSource::normalizeSettings(
            isset($formValues['setting_content_source_enabled']),
            $formValues['content_source_mode'] ?? ($settings['content_source_mode'] ?? ''),
            $formValues['content_source_item_keys'] ?? ($settings['content_source_item_keys'] ?? []),
            $formValues['content_source_category_id'] ?? ($settings['content_source_category_id'] ?? 0)
        );

        $settings['style_theme'] = $this->normalizeStyleTheme((string) ($settings['style_theme'] ?? 'default'));
        $settings['caption'] = $this->sanitizeText((string) ($settings['caption'] ?? ''), 255);
        $settings['aria_label'] = $this->sanitizeText((string) ($settings['aria_label'] ?? ''), 255);
        $settings['page_size'] = $this->normalizeInteger((int) ($settings['page_size'] ?? 10), 5, 100, 10);
        $settings['content_source_enabled'] = $contentSource['enabled'];
        $settings['content_source_mode'] = $contentSource['mode'];
        $settings['content_source_item_keys'] = $contentSource['item_keys'];
        $settings['content_source_category_id'] = $contentSource['category_id'];

        $table['settings'] = $settings;

        return $table;
    }

    /**
     * @param array<int, mixed> $columns
     * @param bool $keepTypes Spaltentypen gibt es nur für Tabellen mit Vorlage
     * @return array{columns:array<int, array{label:string,type:string}>,error:string}
     */
    private function normalizeColumns(array $columns, bool $keepTypes = false): array
    {
        if (count($columns) > self::MAX_COLUMNS) {
            return [
                'columns' => [],
                'sources' => [],
                'error' => 'Es sind maximal ' . self::MAX_COLUMNS . ' Spalten erlaubt.',
            ];
        }

        $normalized = [];
        $sources = [];
        $seenLabels = [];

        foreach ($columns as $index => $column) {
            if (!is_array($column)) {
                return [
                    'columns' => [],
                    'sources' => [],
                    'error' => 'Ungültige Spaltendefinition in Zeile ' . ($index + 1) . '.',
                ];
            }

            $label = $this->sanitizeText((string)($column['label'] ?? ''), self::MAX_COLUMN_LABEL_LENGTH);
            if ($label === '') {
                $label = 'Spalte ' . ($index + 1);
            }

            $base = $label;
            for ($number = $index + 1; isset($seenLabels[$label]); $number++) {
                $suffix = ' ' . $number;
                $label = mb_substr($base, 0, self::MAX_COLUMN_LABEL_LENGTH - mb_strlen($suffix)) . $suffix;
            }

            $seenLabels[$label] = true;
            $sources[] = (string)($column['label'] ?? '');
            $normalized[] = [
                'label' => $label,
                'type' => $keepTypes ? SiteTableLayouts::type($column['type'] ?? '') : 'text',
            ];
        }

        return [
            'columns' => $normalized,
            'sources' => $sources,
            'error' => '',
        ];
    }

    /**
     * @param array<int, mixed> $rows
     * @param array<int, array{label:string,type:string}> $columns
     * @param list<string> $sources eingesandter Name je Spalte: Unter ihm stehen die Zellen, auch wenn der Server den Namen gekürzt,
     *                              bereinigt oder wegen eines Doppels ergänzt hat
     * @return array{rows:array<int, array<string, string>>,error:string}
     */
    private function normalizeRows(array $rows, array $columns, array $sources = []): array
    {
        if ($rows !== [] && $columns === []) {
            return [
                'rows' => [],
                'error' => 'Zeilen können nur gespeichert werden, wenn mindestens eine Spalte vorhanden ist.',
            ];
        }

        if (count($rows) > self::MAX_ROWS) {
            return [
                'rows' => [],
                'error' => 'Es sind maximal ' . self::MAX_ROWS . ' Zeilen erlaubt.',
            ];
        }

        $normalizedRows = [];
        $error = '';
        $columnLabels = array_map(static fn (array $column): string => (string)($column['label'] ?? ''), $columns);

        foreach ($rows as $rowIndex => $row) {
            if (!is_array($row)) {
                return [
                    'rows' => [],
                    'error' => 'Ungültige Zeile in Position ' . ($rowIndex + 1) . '.',
                ];
            }

            $normalizedRow = [];
            foreach ($columnLabels as $position => $label) {
                $cellValue = $row[$sources[$position] ?? $label] ?? $row[$label] ?? '';
                if (is_array($cellValue) || is_object($cellValue)) {
                    $cellValue = '';
                }

                $normalizedRow[$label] = $this->sanitizeTableCell((string)$cellValue);
                // Wie zu viele Zeilen ablehnen statt still zu kürzen (4.4.6).
                $length = mb_strlen($normalizedRow[$label]);
                if ($error === '' && $length > self::MAX_CELL_LENGTH) {
                    $error = 'Zeile ' . ($rowIndex + 1) . ', Spalte „' . $label . '“: Der Text ist mit ' . number_format($length, 0, ',', '.')
                        . ' Zeichen zu lang. Erlaubt sind ' . number_format(self::MAX_CELL_LENGTH, 0, ',', '.') . '.';
                }
            }

            $normalizedRows[] = $normalizedRow;
        }

        return [
            'rows' => $normalizedRows,
            'error' => $error,
        ];
    }

    /**
     * @param array<int, array{label:string,type:string}> $columns
     * @param array<int, array<string, string>> $rows
     * @return array{columns:int,rows:int,cells:int}
     */
    private function buildEditorSummary(array $columns, array $rows): array
    {
        return [
            'columns' => count($columns),
            'rows' => count($rows),
            'cells' => count($columns) * count($rows),
        ];
    }

    /**
     * @param array<int, array{label:string,type:string}> $columns
     * @param array<int, array<string, string>> $rows
     */
    private function encodeEditorConfig(array $columns, array $rows): string
    {
        return (string) json_encode([
            'columns' => $columns,
            'rows' => $rows,
            'limits' => [
                'maxColumns' => self::MAX_COLUMNS,
                'maxRows' => self::MAX_ROWS,
                'maxColumnLabelLength' => self::MAX_COLUMN_LABEL_LENGTH,
                'maxCellLength' => self::MAX_CELL_LENGTH,
            ],
            'contentSource' => [
                'enabled' => false,
            ],
            'layouts' => SiteTableLayouts::all(),
            'types' => SiteTableLayouts::TYPES,
            'typeHints' => SiteTableLayouts::TYPE_HINTS,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    private function sanitizeTableCell(string $value): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', trim($value)) ?? '';

        if ($value === '') {
            return '';
        }

        $value = $this->decodeAllowedTableCellHtmlEntities($value);

        if (preg_match('/<\s*\/?\s*[a-z][^>]*>/i', $value) !== 1) {
            return htmlspecialchars_decode(htmlspecialchars($value, ENT_NOQUOTES, 'UTF-8'), ENT_NOQUOTES);
        }

        return PurifierService::getInstance()->purify($value, 'table_cell');
    }

    private function decodeAllowedTableCellHtmlEntities(string $value): string
    {
        return preg_match('/&lt;\s*\/?\s*(?:a|strong|b|em|i|u)(?:\s|&gt;|>)/i', $value) === 1
            ? html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : $value;
    }

    /**
     * @param array<string, mixed> $table
     * @return array<string, mixed>
     */
    private function normalizeListRow(array $table): array
    {
        $updatedAt = (string) ($table['updated_at'] ?? $table['created_at'] ?? '');

        $table['id'] = (int) ($table['id'] ?? 0);
        $table['table_name'] = trim((string) ($table['table_name'] ?? ''));
        $table['description'] = trim((string) ($table['description'] ?? ''));
        $table['description_excerpt'] = cms_truncate_text($table['description'], 160);
        $table['col_count'] = (int) ($table['col_count'] ?? 0);
        $table['row_count'] = (int) ($table['row_count'] ?? 0);
        $table['updated_label'] = $this->formatDateLabel($updatedAt);

        return $table;
    }

    private function formatDateLabel(string $value): string
    {
        $timestamp = strtotime($value);

        return $timestamp !== false ? date('d.m.Y', $timestamp) : '–';
    }

    private function buildUniqueTableSlug(string $title, ?int $excludeId = null): string
    {
        $baseSlug = $this->sanitizeSlug($title);
        if ($baseSlug === '') {
            $baseSlug = 'tabelle';
        }

        $slug = $baseSlug;
        $suffix = 2;

        while ($this->tableSlugExists($slug, $excludeId)) {
            $slug = $baseSlug . '-' . $suffix;
            $suffix++;
        }

        return $slug;
    }

    private function tableSlugExists(string $slug, ?int $excludeId = null): bool
    {
        if (!$this->hasTableSlugColumn()) {
            return false;
        }

        $sql = "SELECT id FROM {$this->prefix}site_tables WHERE table_slug = ?";
        $params = [$slug];

        if ($excludeId !== null) {
            $sql .= ' AND id != ?';
            $params[] = $excludeId;
        }

        return $this->db->get_var($sql . ' LIMIT 1', $params) !== null;
    }

    private function sanitizeSlug(string $value): string
    {
        return \CMS\Slug::fromText(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 180);
    }

    private function hasTableSlugColumn(): bool
    {
        if ($this->hasTableSlugColumn !== null) {
            return $this->hasTableSlugColumn;
        }

        try {
            $column = $this->db->get_var("SHOW COLUMNS FROM {$this->prefix}site_tables LIKE 'table_slug'");
            $this->hasTableSlugColumn = $column !== null;
        } catch (\Throwable) {
            $this->hasTableSlugColumn = false;
        }

        return $this->hasTableSlugColumn;
    }

    /** @return array<string,mixed> */
    private function loadDisplaySettings(): array
    {
        $row = $this->db->get_row(
            "SELECT option_value FROM {$this->prefix}settings WHERE option_name = ? LIMIT 1",
            [SiteTableDisplaySettings::OPTION_KEY]
        );

        $saved = [];
        if ($row && !empty($row->option_value)) {
            $saved = \CMS\Json::decodeArray($row->option_value ?? null, []);
        }

        return SiteTableDisplaySettings::normalize(is_array($saved) ? $saved : []);
    }

    private function saveOption(string $key, string $value): void
    {
        $exists = (int) ($this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}settings WHERE option_name = ?",
            [$key]
        ) ?? 0);

        if ($exists > 0) {
            $this->db->execute(
                "UPDATE {$this->prefix}settings SET option_value = ? WHERE option_name = ?",
                [$value, $key]
            );
            return;
        }

        $this->db->execute(
            "INSERT INTO {$this->prefix}settings (option_name, option_value) VALUES (?, ?)",
            [$key, $value]
        );
    }

    /**
     * @param array<string, mixed> $context
     * @return array{success:false,error:string}
     */
    private function failResult(string $message, \Throwable $exception, array $context = []): array
    {
        $context['exception'] = $exception->getMessage();
        $this->logger->error($message, $context);

        return ['success' => false, 'error' => $message];
    }
}
