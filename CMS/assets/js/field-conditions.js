/**
 * Bedingte Anzeige von Feldern (4.4.0): wertet dieselben Regeln aus wie Services\FieldConditions (PHP). Der Server entscheidet
 * beim Speichern bzw. Absenden erneut; dieses Skript blendet nur ein und aus.
 */
(function () {
    'use strict';

    function number(text) {
        var normalized = text.replace(',', '.');
        return /^-?\d+(?:\.\d+)?$/.test(normalized) ? parseFloat(normalized) : null;
    }

    function matches(operator, value, expected) {
        var isList = Array.isArray(value);
        var entries = (isList ? value : [value]).map(function (entry) {
            return entry === true ? '1' : (entry === null || entry === undefined || entry === false ? '' : String(entry).trim());
        }).filter(function (entry) { return entry !== ''; });
        var expectedNumber = number(expected);

        function equals(entry) {
            return entry.toLowerCase() === expected.toLowerCase() || (number(entry) !== null && number(entry) === expectedNumber);
        }
        function contains(entry) {
            return isList ? equals(entry) : expected !== '' && entry.toLowerCase().indexOf(expected.toLowerCase()) !== -1;
        }
        function compare(entry) {
            var current = number(entry);
            if (current !== null && expectedNumber !== null) {
                return current - expectedNumber;
            }
            return entry < expected ? -1 : (entry > expected ? 1 : 0);
        }

        switch (operator) {
            case 'equals': return expected === '' ? entries.length === 0 : entries.some(equals);
            case 'not_equals': return expected === '' ? entries.length > 0 : !entries.some(equals);
            case 'contains': return entries.some(contains);
            case 'not_contains': return !entries.some(contains);
            case 'greater': return entries.some(function (entry) { return compare(entry) > 0; });
            case 'less': return entries.some(function (entry) { return compare(entry) < 0; });
            case 'empty': return entries.length === 0;
            case 'not_empty': return entries.length > 0;
            default: return false;
        }
    }

    /**
     * @param {Object} conditions Schlüssel => {match, rules} oder null
     * @param {function(string): *} valueOf liefert den aktuellen Wert eines Feldes
     * @returns {Object} Schlüssel => sichtbar
     */
    function visible(conditions, valueOf) {
        var result = {};
        function has(key) {
            return Object.prototype.hasOwnProperty.call(result, key);
        }
        function resolve(key) {
            if (has(key)) {
                return result[key];
            }
            var set = Object.prototype.hasOwnProperty.call(conditions, key) ? conditions[key] : null;
            result[key] = true;
            if (!set) {
                return true;
            }
            var state = set.match !== 'any';
            for (var i = 0; i < set.rules.length; i++) {
                var rule = set.rules[i];
                if (matches(rule.op, resolve(rule.field) ? valueOf(rule.field) : null, rule.value) !== state) {
                    state = !state;
                    break;
                }
            }
            result[key] = state;
            return state;
        }
        var shown = {};
        Object.keys(conditions).forEach(function (key) { shown[key] = resolve(key); });
        return shown;
    }

    /** Aktueller Wert der Bedienelemente eines Namens (Text, Ja/Nein oder Liste). */
    function readValue(controls, isList) {
        var values = [];
        controls.forEach(function (control) {
            if (control.type === 'hidden' && control.value === (isList ? '' : '0') && controls.length > 1) {
                return;
            }
            if ((control.type === 'checkbox' || control.type === 'radio') && !control.checked) {
                return;
            }
            if (control.multiple && control.options) {
                Array.prototype.forEach.call(control.selectedOptions, function (option) { values.push(option.value); });
                return;
            }
            values.push(control.value);
        });
        return isList ? values : (values.length ? values[values.length - 1] : '');
    }

    window.CMSFieldConditions = { visible: visible, matches: matches, readValue: readValue };
})();
