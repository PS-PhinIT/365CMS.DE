/**
 * Landingpage (4.5.1): Farbwahl neben den Textfeldern für Farben. Ein Farbfeld des Browsers kann nicht leer sein und zeigte sonst eine
 * Farbe, die niemand gewählt hat. Deshalb entsteht es erst beim Klick und trägt nur ein, was ausgewählt wird. Ohne Skript bleibt das
 * Textfeld nutzbar.
 */
(function () {
    'use strict';

    function init(field) {
        var button = document.createElement('button');
        var picker = null;

        button.type = 'button';
        button.className = 'btn';
        button.textContent = 'Wählen';
        button.setAttribute('aria-label', field.getAttribute('data-color-field') + ': Farbe wählen');
        button.addEventListener('click', function () {
            if (!picker) {
                picker = document.createElement('input');
                picker.type = 'color';
                picker.className = 'visually-hidden';
                picker.tabIndex = -1;
                picker.setAttribute('aria-hidden', 'true');
                picker.addEventListener('input', function () {
                    field.value = picker.value;
                    field.dispatchEvent(new Event('input', { bubbles: true }));
                });
                button.insertAdjacentElement('afterend', picker);
            }
            if (/^#[0-9a-f]{6}$/i.test(field.value)) {
                picker.value = field.value;
            }
            picker.click();
        });
        field.insertAdjacentElement('afterend', button);
    }

    document.querySelectorAll('input[data-color-field]').forEach(init);
})();
