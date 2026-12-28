/**
 * Rückfall für die Teilmenge der Tabler-Icon-Klassen im Admin (Audit 4.3.6, PERF-15).
 *
 * Der Kopf lädt `tabler-icons.admin.css` mit den Symbolen, die der Code statisch nennt, und gibt die Adresse der
 * vollständigen Datei in `data-cms-icons-full` an. Zeigt die Seite ein Symbol, für das die Teilmenge keine Glyphe hat
 * (Plugin-Inhalte, gespeicherte Symbolnamen, später eingefügte Elemente), lädt dieses Skript die vollständige Datei
 * einmal nach.
 */
(function () {
    'use strict';

    var subset = document.querySelector('link[data-cms-icons-full]');
    if (!subset) {
        return;
    }
    var fullHref = subset.getAttribute('data-cms-icons-full') || '';
    var loaded = !fullHref || !!document.querySelector('link[data-cms-icons-full-loaded]');
    var observer = null;
    var pending = [];
    var scheduled = false;

    function loadFull() {
        if (loaded) {
            return;
        }
        loaded = true;
        if (observer) {
            observer.disconnect();
        }
        var link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = fullHref;
        link.setAttribute('data-cms-icons-full-loaded', '');
        subset.parentNode.insertBefore(link, subset.nextSibling);
    }

    /** Symbol-Element (`.ti` mit einer Klasse `ti-<name>`) ohne Glyphe in der Teilmenge? */
    function missing(element) {
        var named = false;
        for (var i = 0; i < element.classList.length; i++) {
            if (element.classList[i].indexOf('ti-') === 0) {
                named = true;
                break;
            }
        }
        if (!named) {
            return false;
        }
        var content = window.getComputedStyle(element, '::before').content;

        return !content || content === 'none' || content === 'normal';
    }

    function scan(root) {
        if (loaded || !root || root.nodeType !== 1) {
            return;
        }
        if (root.classList.contains('ti') && missing(root)) {
            loadFull();
            return;
        }
        var icons = root.getElementsByClassName('ti');
        for (var i = 0; i < icons.length; i++) {
            if (missing(icons[i])) {
                loadFull();
                return;
            }
        }
    }

    function flush() {
        scheduled = false;
        var roots = pending;
        pending = [];
        for (var i = 0; i < roots.length && !loaded; i++) {
            if (roots[i].isConnected) {
                scan(roots[i]);
            }
        }
    }

    function start() {
        scan(document.body);
        if (loaded || typeof MutationObserver !== 'function') {
            return;
        }
        observer = new MutationObserver(function (records) {
            records.forEach(function (record) {
                if (record.type === 'attributes') {
                    // Nur Symbole selbst, deren Klasse wechselt (z. B. Auf-/Zuklappen); sonst ganze Bereiche neu prüfen.
                    if (record.target.classList && record.target.classList.contains('ti')) {
                        pending.push(record.target);
                    }
                    return;
                }
                Array.prototype.forEach.call(record.addedNodes, function (node) {
                    if (node.nodeType === 1) {
                        pending.push(node);
                    }
                });
            });
            if (!scheduled && pending.length) {
                scheduled = true;
                window.requestAnimationFrame(flush);
            }
        });
        observer.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
    }

    if (loaded) {
        return;
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
