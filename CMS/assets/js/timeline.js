/**
 * Editor.js-Block „Zeitleiste“ (Frontend und Editor-Vorschau), Fortschreibung des serverseitigen Markups.
 *
 * - Vertikal (abwechselnd/linksbündig): Einträge blenden beim Scrollen ein, die Linie füllt sich bis zur
 *   Bildschirmmitte, durchlaufene Marker werden gefüllt.
 * - Horizontal: aus der Liste wird eine Zeitachse (Tabs) mit Detailansicht. Überfahren mit der Maus, Fokus,
 *   Antippen sowie Pfeiltasten/Pos1/Ende wählen einen Eintrag; Vor/Zurück-Schaltflächen für Touch.
 *
 * Ohne JavaScript bleibt die Zeitleiste vollständig lesbar (Liste bzw. waagerechte Kartenreihe).
 * Laufzeitwerte (Fortschritt) werden über das CSSOM gesetzt, nie als style-Attribut im Markup (CSP).
 * Öffentliche API: window.CmsTimeline.init([wurzelElement]).
 */
(function () {
    'use strict';

    var HOVER_DELAY = 110;
    var instances = [];
    var scheduled = false;
    var uid = 0;

    function lang() {
        return String(document.documentElement.getAttribute('lang') || '').toLowerCase().indexOf('en') === 0 ? 'en' : 'de';
    }

    function t(key) {
        var strings = {
            de: { prev: 'Vorheriger Eintrag', next: 'Nächster Eintrag', axis: 'Zeitleiste' },
            en: { prev: 'Previous entry', next: 'Next entry', axis: 'Timeline' }
        };
        return strings[lang()][key];
    }

    function reducedMotion() {
        return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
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
        var list = root.querySelector('.cms-timeline__list');
        return list ? Array.prototype.filter.call(list.children, function (child) {
            return child.classList && child.classList.contains('cms-timeline__item');
        }) : [];
    }

    /* ── Vertikal ─────────────────────────────────────────────────────────────────────────────── */

    function initVertical(root) {
        var entries = items(root);
        var list = root.querySelector('.cms-timeline__list');
        if (!list || entries.length === 0) {
            return;
        }

        root.classList.add('is-enhanced');

        if (!reducedMotion() && 'IntersectionObserver' in window) {
            root.classList.add('is-reveal');
            var observer = new IntersectionObserver(function (records) {
                records.forEach(function (record) {
                    if (record.isIntersecting) {
                        record.target.classList.add('is-visible');
                        observer.unobserve(record.target);
                    }
                });
            }, { rootMargin: '0px 0px -8% 0px', threshold: 0.08 });
            entries.forEach(function (entry) {
                observer.observe(entry);
            });
        }

        instances.push({
            update: function () {
                var rect = list.getBoundingClientRect();
                var center = window.innerHeight * 0.55;
                var progress = rect.height > 0 ? (center - rect.top) / rect.height : 0;
                progress = Math.max(0, Math.min(1, progress));
                root.style.setProperty('--cms-tl-progress', progress.toFixed(4));
                entries.forEach(function (entry) {
                    var marker = entry.querySelector('.cms-timeline__marker');
                    var top = (marker || entry).getBoundingClientRect().top;
                    entry.classList.toggle('is-passed', top < center);
                });
            }
        });
    }

    /* ── Horizontal ───────────────────────────────────────────────────────────────────────────── */

    function initHorizontal(root) {
        var entries = items(root);
        var list = root.querySelector('.cms-timeline__list');
        if (!list || entries.length === 0) {
            return;
        }

        var base = root.id || ('cms-timeline-js-' + (++uid));
        var wrap = el('div', 'cms-timeline__axis-wrap');
        var prev = el('button', 'cms-timeline__nav cms-timeline__nav--prev', '‹');
        var next = el('button', 'cms-timeline__nav cms-timeline__nav--next', '›');
        var axis = el('div', 'cms-timeline__axis');
        var track = el('div', 'cms-timeline__axis-track');
        var tabs = [];
        var active = -1;
        var hoverTimer = 0;

        prev.type = 'button';
        next.type = 'button';
        prev.setAttribute('aria-label', t('prev'));
        next.setAttribute('aria-label', t('next'));
        track.setAttribute('role', 'tablist');
        track.setAttribute('aria-label', (root.querySelector('.cms-timeline__title') || {}).textContent || t('axis'));

        entries.forEach(function (entry, index) {
            var date = entry.getAttribute('data-timeline-date') || '';
            var title = entry.getAttribute('data-timeline-title') || '';
            var tab = el('button', 'cms-timeline__tab');
            var panelId = entry.id || (base + '-panel-' + (index + 1));
            var tabId = panelId + '-tab';
            var card = entry.querySelector('.cms-timeline__card');

            entry.id = panelId;
            tab.type = 'button';
            tab.id = tabId;
            tab.setAttribute('role', 'tab');
            tab.setAttribute('aria-controls', panelId);
            tab.setAttribute('aria-selected', 'false');
            tab.tabIndex = -1;
            if (entry.classList.contains('cms-timeline__item--highlight')) {
                tab.classList.add('is-milestone');
            }
            if (entry.classList.contains('cms-timeline__item--outlook')) {
                tab.classList.add('is-outlook');
            }
            tab.appendChild(el('span', 'cms-timeline__tab-dot'));
            tab.appendChild(el('span', 'cms-timeline__tab-date', date || String(index + 1)));
            if (title) {
                tab.appendChild(el('span', 'cms-timeline__tab-title', title));
            }

            entry.setAttribute('role', 'tabpanel');
            entry.setAttribute('aria-labelledby', tabId);
            entry.tabIndex = 0;
            entry.hidden = true;
            if (card && date) {
                var stageDate = el('span', 'cms-timeline__stage-date', date);
                stageDate.setAttribute('aria-hidden', 'true');
                card.insertBefore(stageDate, card.firstChild);
            }

            tab.addEventListener('click', function () {
                activate(index, false);
            });
            tab.addEventListener('focus', function () {
                activate(index, false);
            });
            tab.addEventListener('pointerenter', function (event) {
                if (event.pointerType !== 'mouse') {
                    return;
                }
                window.clearTimeout(hoverTimer);
                hoverTimer = window.setTimeout(function () {
                    activate(index, false);
                }, HOVER_DELAY);
            });
            tab.addEventListener('pointerleave', function () {
                window.clearTimeout(hoverTimer);
            });
            tab.addEventListener('keydown', function (event) {
                var target = -1;
                if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
                    target = Math.min(tabs.length - 1, index + 1);
                } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
                    target = Math.max(0, index - 1);
                } else if (event.key === 'Home') {
                    target = 0;
                } else if (event.key === 'End') {
                    target = tabs.length - 1;
                }
                if (target !== -1) {
                    event.preventDefault();
                    activate(target, true);
                }
            });

            tabs.push(tab);
            track.appendChild(tab);
        });

        prev.addEventListener('click', function () {
            activate(Math.max(0, active - 1), false);
        });
        next.addEventListener('click', function () {
            activate(Math.min(tabs.length - 1, active + 1), false);
        });

        axis.appendChild(track);
        wrap.appendChild(prev);
        wrap.appendChild(axis);
        wrap.appendChild(next);
        root.insertBefore(wrap, list);
        root.classList.add('is-enhanced');

        function updateFill() {
            var tab = tabs[active];
            if (!tab) {
                return;
            }
            var dot = tab.querySelector('.cms-timeline__tab-dot');
            var trackRect = track.getBoundingClientRect();
            var dotRect = (dot || tab).getBoundingClientRect();
            track.style.setProperty('--cms-tl-axis-fill', Math.max(0, Math.round(dotRect.left + dotRect.width / 2 - trackRect.left)) + 'px');
        }

        function scrollTabIntoView(tab) {
            var target = tab.offsetLeft + tab.offsetWidth / 2 - axis.clientWidth / 2;
            if (typeof axis.scrollTo === 'function') {
                axis.scrollTo({ left: Math.max(0, target), behavior: reducedMotion() ? 'auto' : 'smooth' });
            } else {
                axis.scrollLeft = Math.max(0, target);
            }
        }

        function activate(index, moveFocus) {
            if (index < 0 || index >= tabs.length) {
                return;
            }
            if (index !== active) {
                tabs.forEach(function (tab, i) {
                    var selected = i === index;
                    tab.setAttribute('aria-selected', selected ? 'true' : 'false');
                    tab.tabIndex = selected ? 0 : -1;
                    tab.classList.toggle('is-passed', i < index);
                    entries[i].hidden = !selected;
                    entries[i].classList.toggle('is-active', selected);
                    if (!selected) {
                        Array.prototype.forEach.call(entries[i].querySelectorAll('video'), function (video) {
                            if (!video.paused) {
                                video.pause();
                            }
                        });
                    }
                });
                active = index;
                prev.disabled = index === 0;
                next.disabled = index === tabs.length - 1;
                scrollTabIntoView(tabs[index]);
                updateFill();
            }
            if (moveFocus && document.activeElement !== tabs[index]) {
                tabs[index].focus();
            }
        }

        activate(0, false);
        instances.push({ update: updateFill, resizeOnly: true });
    }

    /* ── Gemeinsam ────────────────────────────────────────────────────────────────────────────── */

    function updateAll(resize) {
        scheduled = false;
        instances.forEach(function (instance) {
            if (resize || !instance.resizeOnly) {
                instance.update();
            }
        });
    }

    function schedule(resize) {
        if (scheduled && !resize) {
            return;
        }
        scheduled = true;
        (window.requestAnimationFrame || window.setTimeout)(function () {
            updateAll(resize);
        });
    }

    function init(scope) {
        var container = scope && scope.querySelectorAll ? scope : document;
        var roots = Array.prototype.slice.call(container.querySelectorAll('[data-cms-timeline]'));
        if (container.matches && container.matches('[data-cms-timeline]')) {
            roots.unshift(container);
        }
        roots.forEach(function (root) {
            if (root.dataset.cmsTimelineReady === '1') {
                return;
            }
            root.dataset.cmsTimelineReady = '1';
            if (root.getAttribute('data-cms-timeline') === 'horizontal') {
                initHorizontal(root);
            } else {
                initVertical(root);
            }
        });
        schedule(true);
    }

    window.addEventListener('scroll', function () {
        schedule(false);
    }, { passive: true });
    window.addEventListener('resize', function () {
        schedule(true);
    });

    window.CmsTimeline = { init: init };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            init(document);
        });
    } else {
        init(document);
    }
}());
