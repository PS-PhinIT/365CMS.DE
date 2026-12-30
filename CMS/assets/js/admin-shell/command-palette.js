/**
 * 365CMS Admin – Befehlspalette (4.5.0): Strg/Befehl+K oder der Knopf „Suchen“ in der Kopfzeile.
 *
 * - Seiten und Aktionen kommen einmal je Seitenaufruf von `admin-ui?action=commands` und werden hier gefiltert; Inhalte sucht
 *   `action=command_search` ab zwei Zeichen. Fällt der Server aus, bleiben die Links der Seitenleiste.
 * - Der Fokus bleibt im Eingabefeld (Combobox), die Auswahl meldet `aria-activedescendant`.
 * - Jeder Eintrag ist ein normaler Link: Strg+Klick, mittlere Maustaste und die Warnung vor ungespeicherten Änderungen gelten.
 * - „Zuletzt genutzt“ liegt je Konto im localStorage und enthält nur Kennungen (`page:…`, `post:12`), nie Titel.
 */

import { focusableWithin } from 'cms-admin/dom.js';

const RECENT_KEY = 'cms365-admin-commands-';
const RECENT_LIMIT = 5;
const SEARCH_DELAY = 300;
const SEARCH_MIN = 2;
/** Höchstzahl je Gruppe, sobald gesucht wird; ohne Eingabe erscheinen alle Seiten. */
const MATCH_LIMIT = { actions: 5, pages: 8 };
/** Kennungen aus dem Katalog selbst (`page:content.posts`); `page:12` ist dagegen eine Inhaltsseite, deren Titel der Server nennt. */
const LOCAL_ID = /^(?:action:|plugin:|page:(?!\d+$))/;
const IS_MAC = /mac|iphone|ipad/i.test(navigator.userAgentData?.platform || navigator.platform || '');

/** Kleinschreibung ohne Akzente: „Beitrage“ findet „Beiträge“. */
function fold(text) {
    return String(text || '').normalize('NFD').replace(/\p{M}/gu, '').replace(/ß/g, 'ss').toLowerCase().trim();
}

/** Rang eines Eintrags: 0 Anfang, 1 Wortanfang, 2 im Namen, 3 nur in Gruppe oder Suchwörtern, -1 kein Treffer. */
function rank(entry, terms) {
    const label = fold(entry.label);
    const haystack = label + ' ' + fold(entry.hint) + ' ' + fold(entry.keywords);
    if (!terms.every((term) => haystack.includes(term))) {
        return -1;
    }
    const query = terms.join(' ');
    if (label.startsWith(query)) {
        return 0;
    }
    if (label.split(/[^\p{L}\p{N}]+/u).some((word) => word.startsWith(terms[0]))) {
        return 1;
    }

    return terms.every((term) => label.includes(term)) ? 2 : 3;
}

function filterEntries(entries, query, limit) {
    const terms = fold(query).split(/\s+/).filter(Boolean);
    if (terms.length === 0) {
        return entries;
    }

    return entries
        .map((entry, index) => ({ entry, index, rank: rank(entry, terms) }))
        .filter((match) => match.rank >= 0)
        .sort((a, b) => a.rank - b.rank || a.index - b.index)
        .slice(0, limit)
        .map((match) => match.entry);
}

/** Ersatz, wenn der Server nicht antwortet: die Links der Seitenleiste. */
function sidebarPages() {
    const seen = new Set();

    return Array.from(document.querySelectorAll('[data-cms-nav] a[href]')).flatMap((link) => {
        const label = (link.querySelector('.cms-nav__label') || link).textContent.replace(/\s+/g, ' ').trim();
        if (label === '' || seen.has(link.href)) {
            return [];
        }
        seen.add(link.href);

        return [{ id: 'nav:' + link.href, label, hint: '', url: link.href, icon: 'file', keywords: '' }];
    });
}

function createRecentStore(userId) {
    const key = RECENT_KEY + userId;

    function read() {
        try {
            const ids = JSON.parse(window.localStorage.getItem(key) || '[]');

            return Array.isArray(ids) ? ids.filter((id) => typeof id === 'string' && /^[a-z0-9_.:-]{1,120}$/i.test(id)).slice(0, RECENT_LIMIT) : [];
        } catch {
            return [];
        }
    }

    return {
        read,
        add(id) {
            if (id.startsWith('nav:')) {
                return;
            }
            try {
                window.localStorage.setItem(key, JSON.stringify([id, ...read().filter((entry) => entry !== id)].slice(0, RECENT_LIMIT)));
            } catch {
                // Speicher voll oder gesperrt: „Zuletzt genutzt“ ist entbehrlich.
            }
        },
    };
}

/**
 * @param {HTMLDialogElement|null} dialog
 * @param {{get: Function}} client JSON-Client für /admin/admin-ui
 */
export function initCommandPalette(dialog, client) {
    if (!dialog || typeof dialog.showModal !== 'function') {
        return;
    }

    const labels = dialog.dataset;
    const input = dialog.querySelector('[role="combobox"]');
    const list = dialog.querySelector('[role="listbox"]');
    const status = dialog.querySelector('[data-cms-command-status]');
    const recentStore = createRecentStore(labels.user || '0');
    const state = { catalog: null, loading: false, content: [], contentFor: '', failed: false, active: null, controller: null, timer: 0, restore: null, backdrop: false };

    function options() {
        return Array.from(list.querySelectorAll('[role="option"]'));
    }

    function setActive(option, { scroll = true } = {}) {
        state.active?.setAttribute('aria-selected', 'false');
        state.active = option || null;
        if (!state.active) {
            input.removeAttribute('aria-activedescendant');
            return;
        }
        state.active.setAttribute('aria-selected', 'true');
        input.setAttribute('aria-activedescendant', state.active.id);
        if (scroll) {
            // Der erste Eintrag zeigt auch die Überschrift seiner Gruppe.
            (state.active === options()[0] ? list.firstElementChild : state.active)?.scrollIntoView({ block: 'nearest' });
        }
    }

    function groups() {
        const query = input.value.trim();
        const catalog = state.catalog || { actions: [], pages: [], recent: [] };
        const known = new Map([...catalog.actions, ...catalog.pages, ...catalog.recent].map((entry) => [entry.id, entry]));

        return [
            ['recent', query === '' ? recentStore.read().map((id) => known.get(id)).filter(Boolean) : []],
            // „#12“ ist immer eine Nummer, nie ein Seitenname.
            ['actions', query.startsWith('#') ? [] : filterEntries(catalog.actions, query, MATCH_LIMIT.actions)],
            ['pages', query.startsWith('#') ? [] : filterEntries(catalog.pages, query, MATCH_LIMIT.pages)],
            ['content', query.length >= SEARCH_MIN ? state.content : []],
        ].filter(([, entries]) => entries.length > 0);
    }

    function buildOption(entry, group, index) {
        const option = document.createElement('a');
        option.id = 'cms-command-' + group + '-' + index;
        option.className = 'cms-command__option';
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', 'false');
        option.tabIndex = -1;
        option.href = entry.url;
        option.dataset.command = entry.id;
        const icon = document.createElement('i');
        icon.className = 'ti ti-' + entry.icon;
        icon.setAttribute('aria-hidden', 'true');
        const label = document.createElement('span');
        label.className = 'cms-command__label';
        label.textContent = entry.label;
        option.append(icon, label);
        if (entry.hint) {
            const hint = document.createElement('span');
            hint.className = 'cms-command__hint';
            hint.textContent = entry.hint;
            option.append(' ', hint);
        }

        return option;
    }

    /** Liste neu aufbauen. `keep`: Auswahl behalten, wenn nur Inhalte dazukommen. */
    function render({ keep = false } = {}) {
        const previous = keep ? state.active?.id + '|' + state.active?.dataset.command : '';
        const scrollTop = list.scrollTop;
        list.replaceChildren(...groups().map(([name, entries]) => {
            const group = document.createElement('div');
            const heading = document.createElement('div');
            heading.id = 'cms-command-group-' + name;
            heading.className = 'cms-command__group';
            heading.setAttribute('role', 'presentation');
            heading.textContent = labels['label' + name[0].toUpperCase() + name.slice(1)] || '';
            group.setAttribute('role', 'group');
            group.setAttribute('aria-labelledby', heading.id);
            group.append(heading, ...entries.map((entry, index) => buildOption(entry, name, index)));

            return group;
        }));

        const all = options();
        const kept = all.find((option) => option.id + '|' + option.dataset.command === previous);
        list.hidden = all.length === 0;
        input.setAttribute('aria-expanded', all.length > 0 ? 'true' : 'false');
        list.scrollTop = kept ? scrollTop : 0;
        setActive(kept || all[0], { scroll: false });
    }

    /** Meldung für alle sichtbar und als Live-Region; erst wenn das Ergebnis feststeht, sonst spricht jeder Tastendruck. */
    function announce() {
        const query = input.value.trim();
        const count = options().length;
        let text = '';
        if (query !== '' && state.catalog && (query.length < SEARCH_MIN || state.contentFor === query)) {
            text = count === 0 ? labels.labelEmpty : (count === 1 ? labels.labelOne : labels.labelMany.replace('%d', String(count)));
            if (state.failed) {
                text = labels.labelError;
            }
        }
        status.textContent = text;
    }

    async function loadCatalog() {
        if (state.catalog || state.loading) {
            return;
        }
        state.loading = true;
        const recent = recentStore.read().filter((id) => !LOCAL_ID.test(id)).join(',');
        const result = await client.get('commands', { recent });
        state.loading = false;
        const usable = result.success && Array.isArray(result.pages);
        const catalog = usable ? { actions: result.actions || [], pages: result.pages, recent: result.recent || [] } : { actions: [], pages: sidebarPages(), recent: [] };
        state.catalog = catalog;
        render();
        announce();
        if (!usable) {
            // Beim nächsten Öffnen noch einmal versuchen; bis dahin gelten die Links der Seitenleiste.
            dialog.addEventListener('close', () => { state.catalog = state.catalog === catalog ? null : state.catalog; }, { once: true });
        }
    }

    async function searchContent(query) {
        const controller = new AbortController();
        state.controller = controller;
        const result = await client.get('command_search', { q: query }, { signal: controller.signal });
        if (controller.signal.aborted || state.controller !== controller) {
            return;
        }
        state.failed = !result.success;
        state.content = result.success && Array.isArray(result.results) ? result.results : [];
        state.contentFor = query;
        render({ keep: true });
        announce();
    }

    function cancelSearch() {
        window.clearTimeout(state.timer);
        state.controller?.abort();
        state.controller = null;
    }

    function handleInput() {
        const query = input.value.trim();
        cancelSearch();
        state.failed = false;
        if (query !== state.contentFor) {
            state.content = [];
            state.contentFor = '';
        }
        render();
        if (query.length < SEARCH_MIN) {
            state.timer = window.setTimeout(announce, SEARCH_DELAY);
            return;
        }
        status.textContent = '';
        state.timer = window.setTimeout(() => searchContent(query), SEARCH_DELAY);
    }

    function open() {
        if (dialog.open || document.querySelector('.modal.show, dialog[open]')) {
            return;
        }
        const selection = window.getSelection();
        const active = document.activeElement;
        state.restore = {
            element: active instanceof HTMLElement && active !== document.body ? active : null,
            range: active instanceof HTMLElement && active.isContentEditable && selection?.rangeCount ? selection.getRangeAt(0).cloneRange() : null,
        };
        input.value = '';
        handleInput();
        status.textContent = '';
        dialog.showModal();
        input.focus();
        loadCatalog();
    }

    dialog.addEventListener('close', () => {
        cancelSearch();
        const { element, range } = state.restore || {};
        state.restore = null;
        if (!element?.isConnected) {
            return;
        }
        element.focus({ preventScroll: true });
        if (range) {
            // Im Editor den Cursor zurücksetzen: focus() allein springt an den Anfang des Blocks.
            const selection = window.getSelection();
            selection?.removeAllRanges();
            selection?.addRange(range);
        }
    });

    dialog.addEventListener('keydown', (event) => {
        // Tasten im Dialog erreichen keine Kürzel der Seite darunter.
        event.stopPropagation();
        if (event.isComposing) {
            return;
        }
        if (event.key === 'Escape' || isShortcut(event)) {
            event.preventDefault();
            dialog.close();
            return;
        }
        if (event.key === 'Tab') {
            // Die Einträge selbst (tabindex -1) erreicht man mit den Pfeiltasten.
            const items = focusableWithin(dialog, { exclude: '[role="listbox"]' });
            const index = items.indexOf(document.activeElement);
            event.preventDefault();
            items[(index + (event.shiftKey ? -1 : 1) + items.length) % items.length]?.focus();
            return;
        }
        if (event.target !== input) {
            return;
        }
        if (event.key === 'Enter') {
            event.preventDefault();
            state.active?.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, ctrlKey: event.ctrlKey, metaKey: event.metaKey, shiftKey: event.shiftKey }));
            return;
        }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            const all = options();
            event.preventDefault();
            if (all.length > 0) {
                setActive(all[(all.indexOf(state.active) + (event.key === 'ArrowDown' ? 1 : -1) + all.length) % all.length]);
            }
        }
    });

    input.addEventListener('input', handleInput);
    dialog.querySelector('[data-cms-command-close]')?.addEventListener('click', () => dialog.close());
    // Mausklick auf einen Eintrag lässt den Fokus im Eingabefeld.
    list.addEventListener('mousedown', (event) => event.preventDefault());
    list.addEventListener('pointermove', (event) => {
        const option = event.target instanceof Element ? event.target.closest('[role="option"]') : null;
        if (option && option !== state.active && event.pointerType === 'mouse') {
            setActive(option, { scroll: false });
        }
    });
    list.addEventListener('click', (event) => {
        const option = event.target instanceof Element ? event.target.closest('[role="option"]') : null;
        if (!option) {
            return;
        }
        recentStore.add(option.dataset.command || '');
        if (!event.ctrlKey && !event.metaKey && !event.shiftKey) {
            dialog.close();
        }
    });
    dialog.addEventListener('pointerdown', (event) => {
        state.backdrop = event.target === dialog;
    });
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog && state.backdrop) {
            dialog.close();
        }
    });

    document.querySelectorAll('[data-cms-command-open]').forEach((button) => button.addEventListener('click', open));
    if (IS_MAC) {
        document.querySelectorAll('[data-cms-command-keys]').forEach((keys) => { keys.textContent = '⌘K'; });
    }

    // Bubble-Phase am Dokument: Das Linkfeld des Editors fängt die Taste bei Link oder Auswahl vorher ab (D45-22).
    document.addEventListener('keydown', (event) => {
        if (!event.defaultPrevented && !event.isComposing && isShortcut(event)) {
            event.preventDefault();
            open();
        }
    });
}

function isShortcut(event) {
    return (event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey && String(event.key || '').toLowerCase() === 'k';
}
