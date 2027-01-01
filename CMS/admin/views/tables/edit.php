<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Tables – Edit / Create View
 *
 * Erwartet: $data (aus TablesModule::getEditData())
 *           $csrfToken
 */

$table    = $data['table'] ?? null;
$isNew    = $data['isNew'] ?? true;
$defaults = $data['defaults'] ?? [];
$editorSummary = is_array($data['editorSummary'] ?? null) ? $data['editorSummary'] : ['columns' => 0, 'rows' => 0, 'cells' => 0];
$editorConfigJson = (string) ($data['editorConfigJson'] ?? '{"columns":[],"rows":[],"limits":{}}');
$editorLimits = is_array($data['editorLimits'] ?? null) ? $data['editorLimits'] : [];

$tableName   = htmlspecialchars($table['table_name'] ?? '');
$description = htmlspecialchars($table['description'] ?? '');
$columns     = $table['columns'] ?? [];
$rows        = $table['rows'] ?? [];
$settings    = $table['settings'] ?? $defaults;
$contentSource = is_array($data['contentSource'] ?? null) ? $data['contentSource'] : ['modeOptions' => [], 'itemOptions' => ['pages' => [], 'posts' => []], 'categoryOptions' => [], 'fixedColumns' => []];
$contentSourceEnabled = !empty($settings['content_source_enabled']);
$contentSourceMode = is_scalar($settings['content_source_mode'] ?? null) ? (string) $settings['content_source_mode'] : 'items';
$contentSourceItemKeys = is_array($settings['content_source_item_keys'] ?? null) ? $settings['content_source_item_keys'] : [];
$contentSourceCategoryId = (int) ($settings['content_source_category_id'] ?? 0);
$siteTablesBaseUrl = '/admin/site-tables';
$siteTablesSettingsUrl = $siteTablesBaseUrl . '?action=settings';
$encodeTableJson = static function (mixed $value): string {
    return (string) json_encode(
        $value,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
};
?>

<div class="page-header d-print-none">
    <div class="container-xl">
        <div class="content-listing-header">
            <div class="d-flex align-items-center gap-2">
                <a href="<?php echo htmlspecialchars($siteTablesBaseUrl); ?>" class="btn btn-ghost-secondary btn-sm">
                    <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M15 6l-6 6l6 6"/></svg>
                    Zurück
                </a>
                <div>
                    <div class="page-pretitle">Seiten &amp; Beiträge</div>
                    <h1 class="page-title mb-1"><?php echo $isNew ? 'Neue Tabelle' : 'Tabelle bearbeiten'; ?></h1>
                    <?php if (!$isNew): ?>
                        <div class="content-listing-header__meta">
                            <span>Shortcodes: <code>[site-table id="<?php echo (int)$table['id']; ?>"]</code></span>
                            <span><code>[table id=<?php echo (int)$table['id']; ?> /]</code></span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <a href="<?php echo htmlspecialchars($siteTablesSettingsUrl); ?>" class="btn btn-outline-secondary btn-sm">
                Einstellungen
            </a>
        </div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php
        $alertData = $alert ?? [];
        $alertDismissible = true;
        $alertMarginClass = 'mb-3';
        require __DIR__ . '/../partials/flash-alert.php';
        ?>

        <form method="post" id="tableForm" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
            <input type="hidden" name="action" value="save">
            <?php if (!$isNew): ?>
                <input type="hidden" name="id" value="<?php echo (int)$table['id']; ?>">
                <?php echo \CMS\Services\Content\EditVersionGuard::fields((string) ($data['editVersion'] ?? ''), (array) ($data['editForm'] ?? []), $siteTablesBaseUrl . '?action=edit&id=' . (int) $table['id']); ?>
            <?php endif; ?>

            <div class="row">
                <!-- Hauptbereich -->
                <div class="col-lg-8">

                    <!-- Name & Beschreibung -->
                    <div class="card mb-3">
                        <div class="card-body">
                            <div class="mb-3">
                                <label class="form-label required" for="table_name">Tabellenname</label>
                                <input type="text" class="form-control" id="table_name" name="table_name" value="<?php echo $tableName; ?>" maxlength="150" required>
                            </div>
                            <div class="mb-0">
                                <label class="form-label" for="description">Beschreibung</label>
                                <textarea class="form-control" id="description" name="description" rows="2" maxlength="1000"><?php echo $description; ?></textarea>
                            </div>
                            <div class="form-hint mt-2">
                                <?php echo (int) ($editorSummary['columns'] ?? 0); ?> Spalten · <?php echo (int) ($editorSummary['rows'] ?? 0); ?> Zeilen · <?php echo (int) ($editorSummary['cells'] ?? 0); ?> Zellen im aktuellen Editorzustand
                            </div>
                        </div>
                    </div>

                    <!-- Spalten-Editor -->
                    <div class="card mb-3" data-manual-table-editor>
                        <div class="card-header">
                            <h2 class="card-title">Spalten</h2>
                            <div class="card-actions">
                                <button type="button" class="btn btn-outline-primary btn-sm" id="addColumn">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 5l0 14"/><path d="M5 12l14 0"/></svg>
                                    Spalte hinzufügen
                                </button>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="form-hint px-3 pt-3">Ziehe eine Spalte am Griff-Symbol, um die Reihenfolge zu ändern. Namen wie „Spalte 1“ sind Platzhalter und erscheinen nicht auf der Website.</div>
                            <div class="table-responsive">
                                <table class="table table-vcenter card-table mb-0" id="columnsTable">
                                    <thead>
                                        <tr>
                                            <th class="w-1"><span class="visually-hidden">Auswahl</span></th>
                                            <th>Label</th>
                                            <th class="d-none" data-column-type-head>Typ</th>
                                            <th class="w-1"><span class="visually-hidden">Aktionen</span></th>
                                        </tr>
                                    </thead>
                                    <tbody id="columnsBody">
                                    <!-- JS-befüllt -->
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <!-- Zeilen-Editor -->
                    <div class="card mb-3" data-manual-table-editor>
                        <div class="card-header">
                            <h2 class="card-title">Daten</h2>
                            <div class="card-actions">
                                <button type="button" class="btn btn-outline-primary btn-sm" id="addRow">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 5l0 14"/><path d="M5 12l14 0"/></svg>
                                    Zeile hinzufügen
                                </button>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="form-hint px-3 pt-3">Ziehe eine Zeile am Griff-Symbol, um die Reihenfolge zu ändern.</div>
                            <div class="table-responsive">
                                <table class="table table-vcenter card-table mb-0" id="rowsTable">
                                    <thead id="rowsHead">
                                        <tr></tr>
                                    </thead>
                                    <tbody id="rowsBody">
                                    <!-- JS-befüllt -->
                                    </tbody>
                                </table>
                            </div>
                            <div class="text-center py-3 text-secondary d-none" id="noRowsHint">
                                Keine Zeilen. Füge zuerst Spalten hinzu, dann Zeilen.
                            </div>
                        </div>
                    </div>

                </div>

                <!-- Sidebar (Einstellungen) -->
                <div class="col-lg-4">

                    <!-- Darstellung -->
                    <div class="card mb-3">
                        <div class="card-header">
                            <h2 class="card-title">Einstellungen</h2>
                        </div>
                        <div class="card-body">
                            <div class="mb-3 pb-3 border-bottom">
                                <label class="form-check form-switch mb-2">
                                    <input class="form-check-input" type="checkbox" id="contentSourceEnabled" name="setting_content_source_enabled" value="1" <?php echo $contentSourceEnabled ? 'checked' : ''; ?>>
                                    <span class="form-check-label">Als Site Table aus Seiten/Beiträgen verwenden</span>
                                </label>
                                <div class="form-hint mb-3">
                                    Aktiviert eine dynamische Tabelle. Dann wählst du entweder einzelne Seiten/Beiträge oder einen Kategorie-Filter; freie Spalten- und Zelleneingaben sind deaktiviert.
                                </div>

                                <div id="contentSourceOptions" class="<?php echo $contentSourceEnabled ? '' : 'd-none'; ?>">
                                    <div class="mb-3">
                                        <label class="form-label" for="contentSourceMode">Zeilenquelle</label>
                                        <select class="form-select" id="contentSourceMode" name="content_source_mode">
                                            <?php foreach (($contentSource['modeOptions'] ?? []) as $modeKey => $modeLabel): ?>
                                                <option value="<?php echo htmlspecialchars((string) $modeKey, ENT_QUOTES); ?>" <?php echo $contentSourceMode === (string) $modeKey ? 'selected' : ''; ?>><?php echo htmlspecialchars((string) $modeLabel); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <div class="mb-3" id="contentSourceItemsBlock">
                                        <label class="form-label">Zeilen aus bestehenden Seiten/Beiträgen</label>
                                        <div class="form-hint mb-2">Sortierung erfolgt automatisch als Seiten A–Z, danach Beiträge A–Z.</div>

                                        <div class="mb-3">
                                            <div class="fw-semibold small text-secondary text-uppercase mb-2">Seiten</div>
                                            <div class="border rounded p-2" style="max-height: 220px; overflow:auto;">
                                                <?php foreach (($contentSource['itemOptions']['pages'] ?? []) as $item): ?>
                                                    <?php $itemKey = (string) ($item['key'] ?? ''); ?>
                                                    <label class="form-check mb-2">
                                                        <input class="form-check-input" type="checkbox" name="content_source_item_keys[]" value="<?php echo htmlspecialchars($itemKey, ENT_QUOTES); ?>" <?php echo in_array($itemKey, $contentSourceItemKeys, true) ? 'checked' : ''; ?>>
                                                        <span class="form-check-label d-block">
                                                            <span><?php echo htmlspecialchars((string) ($item['label'] ?? $itemKey)); ?></span>
                                                            <?php if (!empty($item['meta'])): ?><span class="form-hint d-block"><?php echo htmlspecialchars((string) $item['meta']); ?></span><?php endif; ?>
                                                        </span>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>

                                        <div class="mb-0">
                                            <div class="fw-semibold small text-secondary text-uppercase mb-2">Beiträge</div>
                                            <div class="border rounded p-2" style="max-height: 220px; overflow:auto;">
                                                <?php foreach (($contentSource['itemOptions']['posts'] ?? []) as $item): ?>
                                                    <?php $itemKey = (string) ($item['key'] ?? ''); ?>
                                                    <label class="form-check mb-2">
                                                        <input class="form-check-input" type="checkbox" name="content_source_item_keys[]" value="<?php echo htmlspecialchars($itemKey, ENT_QUOTES); ?>" <?php echo in_array($itemKey, $contentSourceItemKeys, true) ? 'checked' : ''; ?>>
                                                        <span class="form-check-label d-block">
                                                            <span><?php echo htmlspecialchars((string) ($item['label'] ?? $itemKey)); ?></span>
                                                            <?php if (!empty($item['meta'])): ?><span class="form-hint d-block"><?php echo htmlspecialchars((string) $item['meta']); ?></span><?php endif; ?>
                                                        </span>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="mb-3 d-none" id="contentSourceCategoryBlock">
                                        <label class="form-label" for="contentSourceCategoryId">Kategorie-Filter</label>
                                        <select class="form-select" id="contentSourceCategoryId" name="content_source_category_id">
                                            <option value="0">Bitte Kategorie wählen</option>
                                            <?php foreach (($contentSource['categoryOptions'] ?? []) as $category): ?>
                                                <option value="<?php echo (int) ($category['id'] ?? 0); ?>" <?php echo $contentSourceCategoryId === (int) ($category['id'] ?? 0) ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars((string) ($category['label'] ?? 'Kategorie')); ?><?php echo !empty($category['slug']) ? ' (' . htmlspecialchars((string) $category['slug']) . ')' : ''; ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div class="form-hint mt-2">Zeigt alle veröffentlichten Seiten und Beiträge aus der gewählten Kategorie.</div>
                                    </div>

                                    <div class="mb-0">
                                        <label class="form-label">Feste Spalten</label>
                                        <div class="form-hint">Die Ausgabe enthält nur diese Spalten:</div>
                                        <div class="d-flex flex-wrap gap-2 mt-2">
                                            <?php foreach (($contentSource['fixedColumns'] ?? []) as $columnLabel): ?>
                                                <span class="badge bg-azure-lt"><?php echo htmlspecialchars((string) $columnLabel); ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label" for="setting_layout_template">Vorlage</label>
                                <select class="form-select" id="setting_layout_template" name="setting_layout_template" aria-describedby="layoutTemplateHint">
                                    <option value="">Bisheriges Layout</option>
                                    <?php foreach (($data['layouts'] ?? []) as $layoutKey => $layout): ?>
                                        <option value="<?php echo htmlspecialchars((string) $layoutKey, ENT_QUOTES); ?>" <?php echo ($settings['layout_template'] ?? '') === $layoutKey ? 'selected' : ''; ?>><?php echo htmlspecialchars((string) $layout['label']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="form-hint" id="layoutTemplateHint">Eine Vorlage bringt Spaltentypen, passende Sortierung und ein eigenes Aussehen. In einer leeren Tabelle legt sie Startspalten an.</span>
                            </div>
                            <div class="mb-3 d-none" data-layout-only>
                                <label class="form-label" for="setting_source_note">Quelle</label>
                                <input type="text" class="form-control" id="setting_source_note" name="setting_source_note" value="<?php echo htmlspecialchars((string) ($settings['source_note'] ?? '')); ?>" maxlength="255" aria-describedby="sourceNoteHint">
                                <span class="form-hint" id="sourceNoteHint">Steht als Quellenzeile unter der Tabelle.</span>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="setting_style_theme">Stil</label>
                                <select class="form-select" id="setting_style_theme" name="setting_style_theme">
                                    <?php foreach (($data['styleOptions'] ?? []) as $val => $style): ?>
                                        <option value="<?php echo htmlspecialchars((string)$val); ?>" <?php echo ($settings['style_theme'] ?? '') === $val ? 'selected' : ''; ?>><?php echo htmlspecialchars((string)($style['label'] ?? $val)); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="form-hint">Verfügbare Stile werden zentral unter Tabellen → Einstellungen gesteuert.</span>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="setting_page_size">Zeilen pro Seite</label>
                                <input type="number" class="form-control" id="setting_page_size" name="setting_page_size" min="5" max="100" value="<?php echo (int)($settings['page_size'] ?? 10); ?>">
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="setting_caption">Tabellenunterschrift</label>
                                <input type="text" class="form-control" id="setting_caption" name="setting_caption" value="<?php echo htmlspecialchars($settings['caption'] ?? ''); ?>" maxlength="255">
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="setting_aria_label">ARIA Label</label>
                                <input type="text" class="form-control" id="setting_aria_label" name="setting_aria_label" value="<?php echo htmlspecialchars($settings['aria_label'] ?? ''); ?>" maxlength="255">
                            </div>
                            <div class="form-hint mb-3">
                                Editor-Limits: max. <?php echo (int) ($editorLimits['maxColumns'] ?? 25); ?> Spalten, <?php echo (int) ($editorLimits['maxRows'] ?? 250); ?> Zeilen und <?php echo (int) ($editorLimits['maxCellLength'] ?? 5000); ?> Zeichen pro Zelle.
                            </div>

                            <?php
                            $boolSettings = [
                                'responsive'       => 'Responsive',
                                'enable_search'    => 'Suche aktivieren',
                                'enable_sorting'   => 'Sortierung aktivieren',
                                'enable_pagination' => 'Paginierung aktivieren',
                                'highlight_rows'   => 'Zeilen hervorheben',
                            ];
                            foreach ($boolSettings as $key => $label): ?>
                                <label class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" name="setting_<?php echo $key; ?>" value="1"
                                        <?php echo !empty($settings[$key]) ? 'checked' : ''; ?>>
                                    <span class="form-check-label"><?php echo $label; ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Export -->
                    <div class="card mb-3">
                        <div class="card-header">
                            <h2 class="card-title">Export</h2>
                        </div>
                        <div class="card-body">
                            <?php
                            $exportSettings = [
                                'allow_export_csv'   => 'CSV-Export erlauben',
                                'allow_export_json'  => 'JSON-Export erlauben',
                            ];
                            foreach ($exportSettings as $key => $label): ?>
                                <label class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" name="setting_<?php echo $key; ?>" value="1"
                                        <?php echo !empty($settings[$key]) ? 'checked' : ''; ?>>
                                    <span class="form-check-label"><?php echo $label; ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Speichern -->
                    <div class="card mb-3">
                        <div class="card-body">
                            <button type="submit" class="btn btn-primary w-100">
                                <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M6 4h10l4 4v10a2 2 0 0 1 -2 2h-12a2 2 0 0 1 -2 -2v-12a2 2 0 0 1 2 -2"/><path d="M12 14m-2 0a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"/><path d="M14 4l0 4l-6 0l0 -4"/></svg>
                                <?php echo $isNew ? 'Erstellen' : 'Aktualisieren'; ?>
                            </button>
                        </div>
                    </div>

                    <!-- CSV-Import -->
                    <div class="card mb-3" data-manual-table-editor>
                        <div class="card-header">
                            <h2 class="card-title">CSV-Import</h2>
                        </div>
                        <div class="card-body">
                            <div class="mb-3">
                                <label class="form-label" for="csvFile">CSV-Datei</label>
                                <input type="file" class="form-control" id="csvFile" name="csv_file" accept=".csv,text/csv" aria-describedby="csvFileHint">
                                <span class="form-hint" id="csvFileHint">Die erste Zeile enthält die Spaltennamen. Höchstens 512 KB.</span>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="csvMode">Vorhandene Zeilen</label>
                                <select class="form-select" id="csvMode" name="csv_mode">
                                    <option value="replace">Ersetzen</option>
                                    <option value="append">Behalten und neue anhängen</option>
                                </select>
                            </div>
                            <button type="submit" class="btn btn-outline-primary w-100" name="action" value="import_csv" formnovalidate>In den Editor laden</button>
                            <span class="form-hint">Gespeichert wird erst mit „<?php echo $isNew ? 'Erstellen' : 'Aktualisieren'; ?>“.</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Hidden JSON-Felder (werden bei Submit befüllt) -->
            <input type="hidden" name="columns_json" id="columnsJsonInput" value="<?php echo htmlspecialchars($encodeTableJson($columns)); ?>">
            <input type="hidden" name="rows_json" id="rowsJsonInput" value="<?php echo htmlspecialchars($encodeTableJson($rows)); ?>">
        </form>
    </div>
</div>
<script type="application/json" id="site-tables-editor-config"><?php echo $editorConfigJson; ?></script>
