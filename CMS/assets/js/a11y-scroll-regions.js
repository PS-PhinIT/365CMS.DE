/**
 * Seitlich scrollbare Bereiche per Tastatur erreichbar machen (WCAG 2.1.1, axe scrollable-region-focusable).
 *
 * Tabellen in `.table-responsive`, Codeblöcke und Kalenderraster laufen in schmalen Fenstern über. Enthält ein solcher
 * Bereich kein fokussierbares Element, kann eine Tastaturnutzerin den verdeckten Teil nicht erreichen. Der Bereich
 * bekommt dann `tabindex="0"`, die Rolle `region` und einen Namen aus der nächsten Überschrift; die Pfeiltasten
 * scrollen ihn danach wie im Browser üblich. Bereiche ohne Überlauf bleiben unverändert (AP-14, Nachtrag 13.12.2026).
 */
(function () {
    'use strict';

    var SELECTOR = '.table-responsive, pre, .cms-ecal__grid-wrap';
    var FOCUSABLE = 'a[href], button:not([disabled]), input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"]), summary, iframe';
    var MARK = 'cmsScrollRegion';

    function regionName(el) {
        var lang = (document.documentElement.getAttribute('lang') || 'de').toLowerCase();
        var fallback = lang.indexOf('en') === 0 ? 'Scrollable area' : 'Scrollbarer Bereich';
        var scope = el.closest('.card, section, article, .modal-content, .page-body, main') || document.body;
        var heading = scope.querySelector('h1, h2, h3, h4, h5, h6, .card-title');
        var text = heading ? (heading.textContent || '').replace(/\s+/g, ' ').trim() : '';
        return text !== '' ? text + ' (' + fallback + ')' : fallback;
    }

    // Mehrere Bereiche unter derselben Überschrift brauchen unterscheidbare Namen (Landmarken eindeutig).
    function uniqueName(name) {
        var used = {};
        Array.prototype.forEach.call(document.querySelectorAll('[data-cms-scroll-region="1"][aria-label]'), function (other) {
            used[other.getAttribute('aria-label')] = true;
        });
        if (!used[name]) {
            return name;
        }
        for (var i = 2; ; i++) {
            if (!used[name + ' ' + i]) {
                return name + ' ' + i;
            }
        }
    }

    function update(el) {
        var overflows = el.scrollWidth > el.clientWidth + 1 || el.scrollHeight > el.clientHeight + 1;
        var ownFocusable = el.querySelector(FOCUSABLE) !== null;
        var managed = el.dataset[MARK] === '1';

        if (overflows && !ownFocusable && !el.hasAttribute('tabindex')) {
            el.setAttribute('tabindex', '0');
            if (!el.hasAttribute('role')) {
                el.setAttribute('role', 'region');
            }
            if (!el.hasAttribute('aria-label') && !el.hasAttribute('aria-labelledby')) {
                el.setAttribute('aria-label', uniqueName(regionName(el)));
            }
            el.dataset[MARK] = '1';
        } else if (managed && (!overflows || ownFocusable)) {
            el.removeAttribute('tabindex');
            el.removeAttribute('role');
            el.removeAttribute('aria-label');
            delete el.dataset[MARK];
        }
    }

    function scan() {
        Array.prototype.forEach.call(document.querySelectorAll(SELECTOR), function (el) {
            if (el.closest('.codex-editor, [contenteditable="true"]')) {
                return;
            }
            update(el);
        });
    }

    var timer = 0;
    function schedule() {
        window.clearTimeout(timer);
        timer = window.setTimeout(scan, 150);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', scan);
    } else {
        scan();
    }
    window.addEventListener('load', scan);
    window.addEventListener('resize', schedule);
}());
