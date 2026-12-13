/**
 * Editor.js-Block „Vorfallsanzeige“ (Frontend und Editor-Vorschau): Filter nach Schweregrad, Art und Status.
 *
 * Das Markup kommt vollständig vom Server (IncidentBlock.php); ohne JavaScript bleibt die Liste lesbar und vollständig.
 * Mit `data-cms-incidents-filter="1"` erhält die Anzeige eine Filterleiste (nur Werte, die vorkommen) und einen
 * Zähler mit aria-live. Ausgeblendet wird über das hidden-Attribut, nie über style-Attribute (CSP).
 * Öffentliche API: window.CmsIncidents.init([wurzelElement]).
 */
(function () {
    'use strict';

    var uid = 0;
    var STRINGS = {
        de: {
            filter: 'Vorfälle filtern', severity: 'Schweregrad', type: 'Art', status: 'Status', all: 'Alle',
            active: 'Nur offene Vorfälle', reset: 'Filter zurücksetzen', none: 'Kein Vorfall entspricht dem Filter.',
            count: function (shown, total) { return shown === total ? total + (total === 1 ? ' Vorfall' : ' Vorfälle') : shown + ' von ' + total + ' Vorfällen'; }
        },
        en: {
            filter: 'Filter incidents', severity: 'Severity', type: 'Type', status: 'Status', all: 'All',
            active: 'Open incidents only', reset: 'Reset filter', none: 'No incident matches the filter.',
            count: function (shown, total) { return shown === total ? total + (total === 1 ? ' incident' : ' incidents') : shown + ' of ' + total + ' incidents'; }
        }
    };

    function lang() {
        return String(document.documentElement.getAttribute('lang') || '').toLowerCase().indexOf('en') === 0 ? 'en' : 'de';
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    function items(root) {
        var list = root.querySelector('.cms-incidents__list');
        return list ? Array.prototype.filter.call(list.children, function (child) {
            return child.classList && child.classList.contains('cms-incidents__item');
        }) : [];
    }

    /** Werte eines Merkmals in Reihenfolge des ersten Auftretens, mit der Beschriftung aus dem Badge. */
    function options(entries, key, badgeSelector) {
        var seen = {};
        var result = [];
        entries.forEach(function (entry) {
            var value = entry.getAttribute('data-' + key) || '';
            if (value === '' || seen[value]) {
                return;
            }
            seen[value] = true;
            var badge = entry.querySelector(badgeSelector);
            result.push([value, badge ? badge.textContent.trim() : value]);
        });
        return result;
    }

    function select(labelText, values, t) {
        var id = 'cmsIncidentsFilter' + (++uid);
        var wrap = el('div', 'cms-incidents__filter-field');
        var label = el('label', 'cms-incidents__filter-label', labelText);
        var control = el('select', 'cms-incidents__filter-select');
        label.htmlFor = id;
        control.id = id;
        control.appendChild(new Option(t.all, ''));
        values.forEach(function (value) {
            control.appendChild(new Option(value[1], value[0]));
        });
        wrap.appendChild(label);
        wrap.appendChild(control);
        return { wrap: wrap, control: control };
    }

    function initFilter(root) {
        var entries = items(root);
        var list = root.querySelector('.cms-incidents__list');
        if (!list || entries.length < 2 || root.querySelector('.cms-incidents__filter')) {
            return;
        }
        var t = STRINGS[lang()];
        var bar = el('div', 'cms-incidents__filter');
        var count = el('p', 'cms-incidents__count');
        var empty = el('p', 'cms-incidents__empty', t.none);
        var fields = [];

        bar.setAttribute('role', 'group');
        bar.setAttribute('aria-label', t.filter);
        count.setAttribute('aria-live', 'polite');
        empty.hidden = true;

        [['severity', t.severity, '.cms-incidents__badge--severity'], ['type', t.type, '.cms-incidents__badge--type'], ['status', t.status, '.cms-incidents__badge--status']].forEach(function (def) {
            var values = options(entries, def[0], def[2]);
            if (values.length < 2) {
                return;
            }
            var field = select(def[1], values, t);
            field.key = def[0];
            fields.push(field);
            bar.appendChild(field.wrap);
        });

        var activeLabel = el('label', 'cms-incidents__filter-check');
        var active = el('input');
        active.type = 'checkbox';
        activeLabel.appendChild(active);
        activeLabel.appendChild(el('span', '', ' ' + t.active));
        var hasActive = entries.some(function (entry) { return entry.getAttribute('data-active') === '1'; });
        var hasClosed = entries.some(function (entry) { return entry.getAttribute('data-active') !== '1'; });
        if (hasActive && hasClosed) {
            bar.appendChild(activeLabel);
        }

        var reset = el('button', 'cms-incidents__filter-reset', t.reset);
        reset.type = 'button';
        reset.hidden = true;
        bar.appendChild(reset);

        if (fields.length === 0 && !(hasActive && hasClosed)) {
            return;
        }

        function apply() {
            var shown = 0;
            var filtered = active.checked;
            entries.forEach(function (entry) {
                var visible = fields.every(function (field) {
                    var value = field.control.value;
                    if (value !== '') {
                        filtered = true;
                    }
                    return value === '' || entry.getAttribute('data-' + field.key) === value;
                }) && (!active.checked || entry.getAttribute('data-active') === '1');
                entry.hidden = !visible;
                if (visible) {
                    shown++;
                }
            });
            count.textContent = t.count(shown, entries.length);
            empty.hidden = shown > 0;
            reset.hidden = !filtered;
            root.classList.toggle('is-filtered', filtered);
        }

        fields.forEach(function (field) {
            field.control.addEventListener('change', apply);
        });
        active.addEventListener('change', apply);
        reset.addEventListener('click', function () {
            fields.forEach(function (field) {
                field.control.value = '';
            });
            active.checked = false;
            apply();
            (fields[0] ? fields[0].control : active).focus();
        });

        list.parentNode.insertBefore(bar, list);
        list.parentNode.insertBefore(count, list);
        list.parentNode.insertBefore(empty, list.nextSibling);
        apply();
    }

    function init(scope) {
        var base = scope && scope.querySelectorAll ? scope : document;
        var roots = base.matches && base.matches('.cms-incidents') ? [base] : Array.prototype.slice.call(base.querySelectorAll('.cms-incidents'));
        roots.forEach(function (root) {
            if (root.getAttribute('data-cms-incidents-filter') === '1') {
                initFilter(root);
            }
            root.classList.add('is-enhanced');
        });
    }

    window.CmsIncidents = { init: init };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { init(document); });
    } else {
        init(document);
    }
}());
