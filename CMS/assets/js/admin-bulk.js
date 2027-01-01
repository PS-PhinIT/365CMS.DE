/**
 * Mehrfachauswahl in Admin-Listen (4.5.1): „Alle auf dieser Seite auswählen“ mit Zwischenzustand, Zahl der ausgewählten und Schutz
 * vor doppeltem Absenden. Ohne dieses Skript bleiben Kästchen, Auswahl und „Anwenden“ bedienbar; geprüft wird auf dem Server.
 */
(function () {
    'use strict';

    function init(form) {
        var select = form.querySelector('select[name="bulk_action"]');
        var button = form.querySelector('button[type="submit"]');
        var count = form.querySelector('[data-bulk-count]');
        var alls = Array.prototype.slice.call(document.querySelectorAll('input[data-bulk-all="' + form.id + '"]'));
        var boxes = Array.prototype.filter.call(form.elements, function (field) {
            return field.name === 'ids[]' && field.type === 'checkbox' && !field.disabled;
        });
        if (!select || !button || !count || !boxes.length) {
            return;
        }

        // Eine Suche im Browser (Schriften) blendet Zeilen aus. „Alle auswählen“ meint nur die sichtbaren.
        function visible() {
            return boxes.filter(function (box) { return box.getClientRects().length > 0; });
        }

        function sync() {
            var shown = visible();
            var chosenShown = shown.filter(function (box) { return box.checked; }).length;
            var chosen = boxes.filter(function (box) { return box.checked; }).length;
            var option = select.options[select.selectedIndex];
            var max = option ? parseInt(option.getAttribute('data-max') || '0', 10) : 0;
            var tooMany = max > 0 && chosen > max;
            var text = chosen === 0 ? 'Nichts ausgewählt' : chosen + ' ausgewählt';

            alls.forEach(function (all) {
                all.checked = shown.length > 0 && chosenShown === shown.length;
                all.indeterminate = chosen > 0 && !all.checked;
            });
            if (tooMany) {
                text += ', auf einmal gehen höchstens ' + max;
            }
            if (count.textContent !== text) {
                count.textContent = text;
            }
            button.disabled = chosen === 0 || tooMany;
        }

        alls.forEach(function (all) {
            all.hidden = false;
            all.addEventListener('change', function () {
                var shown = visible();
                var checked = !shown.every(function (box) { return box.checked; });
                shown.forEach(function (box) { box.checked = checked; });
                sync();
            });
        });
        form.querySelectorAll('[data-bulk-script]').forEach(function (element) { element.hidden = false; });
        boxes.concat(select).forEach(function (field) { field.addEventListener('change', sync); });
        // Was die Suche ausblendet, verliert sein Häkchen: Sonst liefe die Aktion auch für Zeilen, die niemand mehr sieht.
        // Am Dokument, damit die Liste beim Aufruf schon gefiltert ist.
        document.addEventListener('input', function () {
            var shown = visible();
            if (form.getClientRects().length > 0 && boxes.some(function (box) { return box.checked && shown.indexOf(box) === -1; })) {
                boxes.forEach(function (box) { box.checked = box.checked && shown.indexOf(box) !== -1; });
            }
            sync();
        });
        lockOnSubmit(form, button);
        // Zurück-Taste: Der Browser stellt Häkchen wieder her, ohne „change“ auszulösen.
        window.addEventListener('pageshow', sync);
        sync();
    }

    function lockOnSubmit(form, button) {
        form.addEventListener('submit', function (event) {
            window.setTimeout(function () {
                if (!event.defaultPrevented) {
                    button.disabled = true;
                }
            }, 0);
        });
        window.addEventListener('pageshow', function () { button.disabled = false; });
    }

    document.querySelectorAll('form[data-bulk]').forEach(init);
    document.querySelectorAll('form[data-bulk-confirm]').forEach(function (form) {
        var button = form.querySelector('button[type="submit"]');
        if (button) {
            lockOnSubmit(form, button);
        }
    });
}());
