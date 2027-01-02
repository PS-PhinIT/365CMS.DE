/**
 * Karte „Zugriff“ (4.6.2): Vorschau zur Zeitangabe für ein frei gewähltes Datum „Mitglied seit“. Ohne dieses Skript nennt die Karte die
 * gespeicherte Angabe für ein Mitglied seit heute. Texte und Datumsformat stehen am Element.
 */
(function () {
    'use strict';

    const box = document.getElementById('contentAccessSchedule');
    const after = document.getElementById('contentAccessAfter');
    const length = document.getElementById('contentAccessFor');
    const since = document.getElementById('contentAccessSince');
    const example = box?.querySelector('[data-access-example]');
    if (!box || !after || !length || !since || !example) {
        return;
    }

    /** Ganze Zahl im erlaubten Bereich; null = leer, undefined = ungültig. */
    function days(field, min) {
        const value = field.value.trim();
        if (value === '') {
            return field.validity.badInput ? undefined : null;
        }
        const number = Number(value);

        return Number.isInteger(number) && number >= min && number <= Number(box.dataset.max) ? number : undefined;
    }

    /** Kalendertag plus Tage; in UTC, damit keine Zeitumstellung stört. */
    function format(date, offset) {
        const day = new Date(date.getTime() + offset * 86400000);
        const parts = { d: String(day.getUTCDate()).padStart(2, '0'), m: String(day.getUTCMonth() + 1).padStart(2, '0'), Y: String(day.getUTCFullYear()) };

        return box.dataset.dateFormat.replace(/[dmY]/g, (letter) => parts[letter]);
    }

    function render() {
        const from = days(after, 0);
        const count = days(length, 1);
        const date = new Date(since.value + 'T00:00:00Z');
        if (from === undefined || count === undefined || Number.isNaN(date.getTime()) || (!from && count === null)) {
            example.textContent = '';
            return;
        }
        example.textContent = (count === null ? box.dataset.example : box.dataset.exampleUntil)
            .replace('{since}', format(date, 0))
            .replace('{from}', format(date, from ?? 0))
            .replace('{until}', format(date, (from ?? 0) + (count ?? 0) - 1));
    }

    box.querySelector('[data-access-since]').hidden = false;
    after.addEventListener('input', render);
    length.addEventListener('input', render);
    // Das Datum gehört nicht zum Inhalt und gilt nicht als ungespeicherte Änderung.
    ['input', 'change'].forEach((type) => since.addEventListener(type, (event) => {
        event.stopPropagation();
        render();
    }));
}());
