/**
 * Gesperrte Felder im Editor (4.6.1, FieldLocks.php): Jede Übertragung enthält ihren Stand beim Laden.
 *
 * Abgeschaltete Felder fehlen sonst in Vorschau und automatischem Speichern, und was ein Skript in ein schreibgeschütztes Feld schreibt,
 * etwa eine Adresse aus dem Titel, sähe wie eine Eingabe aus. Der Schutz selbst liegt auf dem Server.
 */
(function () {
    'use strict';

    function initialValues(control) {
        if (control.tagName === 'SELECT') {
            var options = Array.prototype.filter.call(control.options, function (option) { return option.defaultSelected; });
            if (!options.length && !control.multiple && control.options.length) {
                options = [control.options[0]];
            }
            return options.map(function (option) { return option.value; });
        }
        if (control.type === 'checkbox' || control.type === 'radio') {
            return control.defaultChecked ? [control.value] : [];
        }
        return [control.defaultValue];
    }

    document.addEventListener('formdata', function (event) {
        var cleared = {};
        Array.prototype.forEach.call(event.target.querySelectorAll('[data-cms-locked][name]'), function (control) {
            // Zusatzfelder einer nicht gewählten Vorlage gehören nicht zum Inhalt.
            if (control.closest('[data-post-template-meta-panel][hidden], [data-page-template-meta-panel][hidden]')) {
                return;
            }
            if (!cleared[control.name]) {
                event.formData.delete(control.name);
                cleared[control.name] = true;
            }
            initialValues(control).forEach(function (value) { event.formData.append(control.name, value); });
        });
    });
}());
