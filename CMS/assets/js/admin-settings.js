(function () {
    'use strict';

    // Voreinstellungen für den Block-Editor (4.5.0): nur bei gewähltem Block-Editor sichtbar. Ausgeblendete Felder bleiben im
    // Formular und behalten ihre Werte.
    document.addEventListener('DOMContentLoaded', function () {
        var editorType = document.getElementById('settingsEditorType');
        var defaults = document.querySelector('[data-settings-editor-defaults]');
        var note = document.querySelector('[data-settings-editor-defaults-note]');

        if (!editorType || !defaults) {
            return;
        }
        editorType.addEventListener('change', function () {
            defaults.hidden = editorType.value !== 'editorjs';
            if (note) {
                note.hidden = !defaults.hidden;
            }
        });
    });

    document.addEventListener('DOMContentLoaded', function () {
        var presetSelect = document.querySelector('[data-settings-permalink-preset]');
        var customGroup = document.querySelector('[data-settings-permalink-custom-group]');
        var customInput = document.querySelector('[data-settings-permalink-custom-input]');

        if (!presetSelect || !customGroup || !customInput) {
            return;
        }

        var syncCustomPermalinkState = function () {
            var isCustom = presetSelect.value === 'custom';

            customGroup.hidden = !isCustom;
            customGroup.setAttribute('aria-hidden', isCustom ? 'false' : 'true');
            customInput.disabled = !isCustom;
            customInput.required = isCustom;

            if (isCustom && document.activeElement === presetSelect) {
                customInput.focus();
            }
        };

        presetSelect.addEventListener('change', syncCustomPermalinkState, { passive: true });
        syncCustomPermalinkState();
    });
})();
