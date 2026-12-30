(function () {
    'use strict';

    function parseConfig(id) {
        var element = document.getElementById(id);
        if (!element) {
            return null;
        }

        try {
            return JSON.parse(element.textContent || '{}');
        } catch (error) {
            console.error('admin-site-tables: Konfiguration konnte nicht gelesen werden.', error);
            return null;
        }
    }

    function submitHiddenForm(inputElement, formElement, value) {
        if (!inputElement || !formElement) {
            return;
        }

        inputElement.value = value;

        if (typeof formElement.requestSubmit === 'function') {
            formElement.requestSubmit();
            return;
        }

        if (typeof formElement.reportValidity === 'function' && !formElement.reportValidity()) {
            return;
        }

        var fallbackSubmitter = document.createElement('button');
        fallbackSubmitter.type = 'submit';
        fallbackSubmitter.hidden = true;
        formElement.appendChild(fallbackSubmitter);
        fallbackSubmitter.click();
        fallbackSubmitter.remove();
    }

    function showToast(message, type) {
        if (typeof cmsShowTopToast === 'function') {
            cmsShowTopToast(message);
            return;
        }
        if (typeof cmsAlert === 'function') {
            cmsAlert(type || 'info', message);
        }
    }

    function clearElement(element) {
        if (!element) {
            return;
        }

        while (element.firstChild) {
            element.removeChild(element.firstChild);
        }
    }

    function initListInteractions() {
        var deleteIdInput = document.getElementById('deleteId');
        var deleteForm = document.getElementById('deleteForm');
        var duplicateIdInput = document.getElementById('duplicateId');
        var duplicateForm = document.getElementById('duplicateForm');

        document.querySelectorAll('.js-site-tables-search-input').forEach(function (input) {
            input.addEventListener('keydown', function (event) {
                if (event.key !== 'Enter') {
                    return;
                }

                event.preventDefault();
                var query = input.value.trim();
                var baseUrl = input.getAttribute('data-search-url') || window.location.pathname;
                window.location.href = baseUrl + (query !== '' ? '?q=' + encodeURIComponent(query) : '');
            });
        });

        document.querySelectorAll('.js-copy-table-shortcode').forEach(function (button) {
            button.addEventListener('click', function () {
                var text = button.getAttribute('data-copy-text') || '';
                if (!navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
                    showToast('Kopieren wird von diesem Browser leider nicht unterstützt.', 'warning');
                    return;
                }
                navigator.clipboard.writeText(text).then(function () {
                    showToast('Shortcode wurde in die Zwischenablage kopiert.', 'success');
                }).catch(function () {
                    showToast('Shortcode konnte nicht kopiert werden.', 'danger');
                });
            });
        });

        document.querySelectorAll('.js-site-table-duplicate').forEach(function (button) {
            button.addEventListener('click', function () {
                submitHiddenForm(duplicateIdInput, duplicateForm, button.getAttribute('data-table-id') || '0');
            });
        });

        document.querySelectorAll('.js-site-table-delete').forEach(function (button) {
            button.addEventListener('click', function () {
                var tableId = button.getAttribute('data-table-id') || '0';
                var tableName = button.getAttribute('data-table-name') || '';
                var submitDelete = function () {
                    submitHiddenForm(deleteIdInput, deleteForm, tableId);
                };

                if (typeof cmsConfirm === 'function') {
                    cmsConfirm({
                        title: 'Tabelle löschen',
                        message: 'Tabelle ' + tableName + ' wirklich löschen?',
                        confirmText: 'Löschen',
                        confirmClass: 'btn-danger',
                        onConfirm: submitDelete,
                    });
                    return;
                }

                if (window.confirm('Tabelle ' + tableName + ' wirklich löschen?')) {
                    submitDelete();
                }
            });
        });
    }

    function createIconButton(className, title, label) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = className;
        button.title = title;
        button.textContent = label;
        return button;
    }

    function createDragHandleCell(tagName, label) {
        var cell = document.createElement(tagName);
        var handle = document.createElement('span');
        cell.className = 'w-1 text-center';
        handle.className = 'table-drag-handle';
        handle.textContent = '⇅';
        handle.setAttribute('data-drag-handle', '1');
        handle.setAttribute('draggable', 'true');
        handle.setAttribute('role', 'button');
        handle.setAttribute('tabindex', '0');
        handle.setAttribute('title', 'Zum Sortieren ziehen oder mit Pfeil hoch/runter verschieben');
        handle.setAttribute('aria-keyshortcuts', 'ArrowUp ArrowDown');
        handle.setAttribute('aria-label', label);
        cell.appendChild(handle);
        return cell;
    }

    function makeRowsReorderable(tbody, isDisabled, onReorder) {
        var dragRow = null;

        function items() {
            return Array.prototype.slice.call(tbody.children);
        }

        function clearDropTargets() {
            items().forEach(function (row) {
                row.classList.remove('is-drop-target');
            });
        }

        tbody.addEventListener('dragstart', function (event) {
            var handle = event.target.closest('[data-drag-handle]');
            var row = handle ? handle.closest('tr') : null;

            if (!handle || !row || (typeof isDisabled === 'function' && isDisabled())) {
                event.preventDefault();
                return;
            }

            dragRow = row;
            row.classList.add('is-dragging');

            if (event.dataTransfer) {
                event.dataTransfer.clearData();
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', '1');
            }
        });

        // Tastatur statt Ziehen (WCAG 2.1.1 und 2.5.7, AP-14): Der Griff ist ein fokussierbarer Button; Pfeil hoch und runter
        // verschieben die Zeile um eine Position, danach bleibt der Fokus auf dem Griff der verschobenen Zeile.
        tbody.addEventListener('keydown', function (event) {
            var handle = event.target instanceof Element ? event.target.closest('[data-drag-handle]') : null;
            var row = handle ? handle.closest('tr') : null;
            var rows;
            var fromIndex;
            var toIndex;
            var moved;

            if (!handle || !row || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) {
                return;
            }
            event.preventDefault();
            if (typeof isDisabled === 'function' && isDisabled()) {
                return;
            }

            rows = items();
            fromIndex = rows.indexOf(row);
            toIndex = fromIndex + (event.key === 'ArrowUp' ? -1 : 1);
            if (fromIndex < 0 || toIndex < 0 || toIndex >= rows.length) {
                return;
            }

            onReorder(fromIndex, toIndex);
            moved = tbody.children[toIndex];
            moved = moved ? moved.querySelector('[data-drag-handle]') : null;
            if (moved) {
                moved.focus();
            }
        });

        tbody.addEventListener('dragend', function () {
            if (dragRow) {
                dragRow.classList.remove('is-dragging');
            }
            clearDropTargets();
            dragRow = null;
        });

        tbody.addEventListener('dragover', function (event) {
            var row = event.target.closest('tr');
            if (!dragRow || !row || row === dragRow || row.parentNode !== tbody) {
                return;
            }

            event.preventDefault();
            clearDropTargets();
            row.classList.add('is-drop-target');

            if (event.dataTransfer) {
                event.dataTransfer.dropEffect = 'move';
            }
        });

        tbody.addEventListener('drop', function (event) {
            var row = event.target.closest('tr');
            var rows;
            var fromIndex;
            var toIndex;

            event.preventDefault();
            clearDropTargets();

            if (!dragRow || !row || row === dragRow || row.parentNode !== tbody) {
                dragRow = null;
                return;
            }

            rows = items();
            fromIndex = rows.indexOf(dragRow);
            toIndex = rows.indexOf(row);
            dragRow = null;

            if (fromIndex < 0 || toIndex < 0 || fromIndex === toIndex) {
                return;
            }

            onReorder(fromIndex, toIndex);
        });
    }

    function initEditor() {
        var config = parseConfig('site-tables-editor-config');
        if (!config) {
            return;
        }

        var columns = Array.isArray(config.columns) ? config.columns.slice() : [];
        var rows = Array.isArray(config.rows) ? config.rows.slice() : [];
        var limits = config.limits || {};
        var maxColumns = Number(limits.maxColumns || 25);
        var maxRows = Number(limits.maxRows || 250);
        var maxColumnLabelLength = Number(limits.maxColumnLabelLength || 80);
        var maxCellLength = Number(limits.maxCellLength || 5000);
        var columnsBody = document.getElementById('columnsBody');
        var rowsHeadContainer = document.querySelector('#rowsHead tr');
        var rowsBody = document.getElementById('rowsBody');
        var noRowsHint = document.getElementById('noRowsHint');
        var addColumnButton = document.getElementById('addColumn');
        var addRowButton = document.getElementById('addRow');
        var tableForm = document.getElementById('tableForm');
        var columnsJsonInput = document.getElementById('columnsJsonInput');
        var rowsJsonInput = document.getElementById('rowsJsonInput');
        var contentSourceEnabledInput = document.getElementById('contentSourceEnabled');
        var contentSourceOptions = document.getElementById('contentSourceOptions');
        var contentSourceModeInput = document.getElementById('contentSourceMode');
        var contentSourceItemsBlock = document.getElementById('contentSourceItemsBlock');
        var contentSourceCategoryBlock = document.getElementById('contentSourceCategoryBlock');
        var layoutInput = document.getElementById('setting_layout_template');
        var layouts = config.layouts || {};
        var columnTypes = config.types || {};
        var typeHints = config.typeHints || {};
        var manualEditorBlocks = document.querySelectorAll('[data-manual-table-editor]');

        if (!columnsBody || !rowsHeadContainer || !rowsBody || !tableForm || !columnsJsonInput || !rowsJsonInput) {
            return;
        }

        function syncHiddenInputs() {
            columnsJsonInput.value = JSON.stringify(columns);
            rowsJsonInput.value = JSON.stringify(rows);
        }

        function sanitizeText(value, maxLength) {
            return Array.from(String(value || '')
                .replace(/[\x00-\x1F\x7F]/g, '')
                .trim())
                .slice(0, maxLength)
                .join('');
        }

        // Die Zellen einer Zeile stehen unter dem Spaltennamen: Zwei gleiche Namen überschrieben sich gegenseitig.
        function uniqueColumnLabel(label, ignoreIndex) {
            var candidate = label;
            var number = 2;
            var taken = function (value) {
                return columns.some(function (column, index) {
                    return index !== ignoreIndex && column.label === value;
                });
            };
            while (taken(candidate)) {
                var suffix = ' ' + number;
                candidate = Array.from(label).slice(0, maxColumnLabelLength - suffix.length).join('') + suffix;
                number += 1;
            }
            return candidate;
        }

        function showValidationMessage(message) {
            if (typeof cmsAlert === 'function') {
                cmsAlert('danger', message);
                return;
            }

            window.alert(message);
        }

        function isContentSourceEnabled() {
            return Boolean(contentSourceEnabledInput && contentSourceEnabledInput.checked);
        }

        function getContentSourceMode() {
            if (!contentSourceModeInput) {
                return 'items';
            }

            return String(contentSourceModeInput.value || 'items');
        }

        function updateContentSourceMode() {
            var enabled = isContentSourceEnabled();
            var mode = getContentSourceMode();

            if (contentSourceOptions) {
                contentSourceOptions.classList.toggle('d-none', !enabled);
            }

            if (contentSourceItemsBlock) {
                contentSourceItemsBlock.classList.toggle('d-none', !enabled || mode !== 'items');
                contentSourceItemsBlock.querySelectorAll('input, select, textarea, button').forEach(function (control) {
                    control.disabled = !enabled || mode !== 'items';
                });
            }

            if (contentSourceCategoryBlock) {
                contentSourceCategoryBlock.classList.toggle('d-none', !enabled || mode !== 'category');
                contentSourceCategoryBlock.querySelectorAll('input, select, textarea, button').forEach(function (control) {
                    control.disabled = !enabled || mode !== 'category';
                });
            }

            manualEditorBlocks.forEach(function (block) {
                block.classList.toggle('d-none', enabled);
                block.querySelectorAll('input, button, textarea, select').forEach(function (control) {
                    control.disabled = enabled;
                });
            });

            if (enabled) {
                columnsJsonInput.value = '[]';
                rowsJsonInput.value = '[]';
            } else {
                syncHiddenInputs();
            }
        }

        function currentLayout() {
            return layoutInput && layouts[layoutInput.value] ? layouts[layoutInput.value] : null;
        }

        // Startspalten und Schalter nur in eine leere Tabelle: vorhandene Spalten und Einstellungen bleiben.
        function applyLayout() {
            var layout = currentLayout();
            var untouched = rows.length === 0 && (columns.length === 0 || Object.keys(layouts).some(function (key) {
                return JSON.stringify(layouts[key].columns) === JSON.stringify(columns);
            }));

            if (layout && untouched && !isContentSourceEnabled()) {
                columns = layout.columns.map(function (column) {
                    return { label: column.label, type: column.type };
                });
                Object.keys(layout.settings).forEach(function (name) {
                    var control = tableForm.querySelector('[name="setting_' + name + '"]');
                    if (control && control.type === 'checkbox') {
                        control.checked = Boolean(layout.settings[name]);
                    } else if (control) {
                        control.value = layout.settings[name];
                    }
                });
            }
            updateLayoutControls();
            renderColumns();
            updateContentSourceMode();
        }

        function updateLayoutControls() {
            var hasLayout = currentLayout() !== null;
            document.querySelectorAll('[data-layout-only], [data-column-type-head]').forEach(function (element) {
                element.classList.toggle('d-none', !hasLayout);
            });
        }

        function createTypeCell(column) {
            var cell = document.createElement('td');
            var select = document.createElement('select');
            select.className = 'form-select form-select-sm';
            select.setAttribute('aria-label', 'Typ der Spalte ' + (column.label || ''));
            Object.keys(columnTypes).forEach(function (type) {
                select.add(new Option(columnTypes[type], type, false, type === (column.type || 'text')));
            });
            select.addEventListener('change', function () {
                column.type = select.value;
                renderRows();
            });
            cell.appendChild(select);
            return cell;
        }

        function renderRowsHead() {
            clearElement(rowsHeadContainer);
            var handleTh = document.createElement('th');
            handleTh.className = 'w-1';
            rowsHeadContainer.appendChild(handleTh);
            columns.forEach(function (column) {
                var th = document.createElement('th');
                th.textContent = column.label || '—';
                rowsHeadContainer.appendChild(th);
            });
            var actionTh = document.createElement('th');
            actionTh.className = 'w-1';
            rowsHeadContainer.appendChild(actionTh);
        }

        function renderRows() {
            clearElement(rowsBody);
            if (columns.length === 0 || rows.length === 0) {
                if (noRowsHint) {
                    noRowsHint.classList.toggle('d-none', rows.length > 0);
                }
                syncHiddenInputs();
                return;
            }

            if (noRowsHint) {
                noRowsHint.classList.add('d-none');
            }

            rows.forEach(function (row, rowIndex) {
                var tr = document.createElement('tr');
                tr.appendChild(createDragHandleCell('td', 'Zeile ' + (rowIndex + 1) + ' zum Sortieren ziehen'));
                columns.forEach(function (column) {
                    var td = document.createElement('td');
                    var input = document.createElement('input');
                    input.type = 'text';
                    input.className = 'form-control form-control-sm';
                    input.value = row[column.label] || '';
                    input.maxLength = maxCellLength;
                    input.setAttribute('aria-label', (column.label || '') + ', Zeile ' + (rowIndex + 1));
                    if (currentLayout() && typeHints[column.type]) {
                        input.placeholder = typeHints[column.type];
                    }
                    input.addEventListener('change', function () {
                        rows[rowIndex][column.label] = sanitizeText(input.value, maxCellLength);
                        input.value = rows[rowIndex][column.label];
                        syncHiddenInputs();
                    });
                    td.appendChild(input);
                    tr.appendChild(td);
                });

                var actionTd = document.createElement('td');
                var removeButton = createIconButton('btn btn-ghost-danger btn-icon btn-sm', 'Zeile entfernen', '×');
                removeButton.addEventListener('click', function () {
                    rows.splice(rowIndex, 1);
                    renderRows();
                });
                actionTd.appendChild(removeButton);
                tr.appendChild(actionTd);
                rowsBody.appendChild(tr);
            });

            syncHiddenInputs();
        }

        function renderColumns() {
            clearElement(columnsBody);
            columns.forEach(function (column, columnIndex) {
                var tr = document.createElement('tr');
                tr.appendChild(createDragHandleCell('td', 'Spalte ' + (columnIndex + 1) + ' zum Sortieren ziehen'));
                var labelTd = document.createElement('td');
                var labelInput = document.createElement('input');
                labelInput.type = 'text';
                labelInput.className = 'form-control form-control-sm';
                labelInput.value = column.label || '';
                labelInput.maxLength = maxColumnLabelLength;
                labelInput.addEventListener('change', function () {
                    var oldLabel = columns[columnIndex].label;
                    var newLabel = uniqueColumnLabel(sanitizeText(labelInput.value, maxColumnLabelLength) || ('Spalte ' + (columnIndex + 1)), columnIndex);
                    columns[columnIndex].label = newLabel;
                    labelInput.value = newLabel;
                    rows.forEach(function (row) {
                        if (oldLabel !== newLabel && Object.prototype.hasOwnProperty.call(row, oldLabel)) {
                            row[newLabel] = row[oldLabel];
                            delete row[oldLabel];
                        }
                    });
                    renderColumns();
                });
                labelTd.appendChild(labelInput);
                tr.appendChild(labelTd);
                if (currentLayout()) {
                    tr.appendChild(createTypeCell(column));
                }

                var actionTd = document.createElement('td');
                var removeButton = createIconButton('btn btn-ghost-danger btn-icon btn-sm', 'Spalte entfernen', '×');
                removeButton.addEventListener('click', function () {
                    var label = columns[columnIndex].label;
                    columns.splice(columnIndex, 1);
                    rows.forEach(function (row) {
                        delete row[label];
                    });
                    renderColumns();
                });
                actionTd.appendChild(removeButton);
                tr.appendChild(actionTd);
                columnsBody.appendChild(tr);
            });

            renderRowsHead();
            renderRows();
        }

        if (addColumnButton) {
            addColumnButton.addEventListener('click', function () {
                if (isContentSourceEnabled()) {
                    showValidationMessage('Bei aktivierter Site-Table-Quelle sind nur die auswählbaren Seiten-/Beitrags-Spalten erlaubt.');
                    return;
                }

                if (columns.length >= maxColumns) {
                    showValidationMessage('Es sind maximal ' + maxColumns + ' Spalten erlaubt.');
                    return;
                }

                columns.push({ label: uniqueColumnLabel('Spalte ' + (columns.length + 1), -1), type: 'text' });
                renderColumns();
            });
        }

        if (addRowButton) {
            addRowButton.addEventListener('click', function () {
                if (isContentSourceEnabled()) {
                    showValidationMessage('Bei aktivierter Site-Table-Quelle werden Zeilen automatisch aus Seiten/Beiträgen erzeugt.');
                    return;
                }

                if (columns.length === 0) {
                    showValidationMessage('Bitte zuerst mindestens eine Spalte anlegen.');
                    return;
                }

                if (rows.length >= maxRows) {
                    showValidationMessage('Es sind maximal ' + maxRows + ' Zeilen erlaubt.');
                    return;
                }

                var row = {};
                columns.forEach(function (column) {
                    row[column.label] = '';
                });
                rows.push(row);
                renderRows();
            });
        }

        tableForm.addEventListener('submit', function (event) {
            if (isContentSourceEnabled()) {
                columnsJsonInput.value = '[]';
                rowsJsonInput.value = '[]';
                return;
            }

            if (columns.length > maxColumns) {
                event.preventDefault();
                showValidationMessage('Es sind maximal ' + maxColumns + ' Spalten erlaubt.');
                return;
            }

            if (rows.length > maxRows) {
                event.preventDefault();
                showValidationMessage('Es sind maximal ' + maxRows + ' Zeilen erlaubt.');
                return;
            }

            syncHiddenInputs();
        });

        if (layoutInput) {
            layoutInput.addEventListener('change', applyLayout);
        }
        updateLayoutControls();

        makeRowsReorderable(columnsBody, isContentSourceEnabled, function (fromIndex, toIndex) {
            var moved = columns.splice(fromIndex, 1)[0];
            columns.splice(toIndex, 0, moved);
            renderColumns();
        });

        makeRowsReorderable(rowsBody, isContentSourceEnabled, function (fromIndex, toIndex) {
            var moved = rows.splice(fromIndex, 1)[0];
            rows.splice(toIndex, 0, moved);
            renderRows();
        });

        renderColumns();
        if (contentSourceEnabledInput) {
            contentSourceEnabledInput.addEventListener('change', updateContentSourceMode);
        }
        if (contentSourceModeInput) {
            contentSourceModeInput.addEventListener('change', updateContentSourceMode);
        }
        updateContentSourceMode();
    }

    document.addEventListener('DOMContentLoaded', function () {
        initListInteractions();
        initEditor();
    });
})();