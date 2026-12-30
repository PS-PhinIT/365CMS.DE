/**
 * Rechte-Matrix (Rollen, Forenrechte): sendet nur geänderte Zellen als ein Feld `matrix_changes` (Gegenstück: CMS\\Http\\MatrixForm).
 * Zellen tragen `data-matrix-row` und `data-matrix-column`.
 */
(function () {
    'use strict';

    var CELLS = '[data-matrix-row][data-matrix-column]';

    function initialValue(cell) {
        if (cell.type === 'checkbox') {
            return cell.defaultChecked ? '1' : '0';
        }
        var selected = Array.from(cell.options).filter(function (option) {
            return option.defaultSelected;
        })[0] || cell.options[0];

        return selected ? selected.value : '';
    }

    function currentValue(cell) {
        return cell.type === 'checkbox' ? (cell.checked ? '1' : '0') : cell.value;
    }

    document.querySelectorAll('form[data-cms-matrix]').forEach(function (form) {
        var target = form.querySelector('input[name="matrix_changes"]');
        if (!target) {
            return;
        }

        // Beim Absenden erst nach allen anderen Prüfungen: formdata läuft nur für ein tatsächlich gesendetes Formular.
        form.addEventListener('formdata', function (event) {
            var changes = [];
            form.querySelectorAll(CELLS).forEach(function (cell) {
                var value = currentValue(cell);
                if (value !== initialValue(cell)) {
                    changes.push([cell.getAttribute('data-matrix-row'), cell.getAttribute('data-matrix-column'), value]);
                }
                event.formData.delete(cell.name);
            });
            event.formData.set('matrix_changes', JSON.stringify(changes));
        });
    });
})();
