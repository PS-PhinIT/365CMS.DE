/**
 * 365CMS Editor – Live-Vorschau neben dem Editor (4.4.0, V44-03) für Beiträge und Seiten.
 *
 * Jede Vorschau ist eine eigene Formularanfrage in ein neues, verborgenes iframe. Erst wenn die Seite vollständig da ist, ersetzt es
 * das sichtbare; schlägt sie fehl, bleibt die letzte Vorschau stehen und der Fehler steht als Text darüber. Der Editor schreibt
 * selbst kein HTML in die Vorschau. Das iframe führt keine Skripte aus (`sandbox="allow-same-origin"`).
 */

const DEBOUNCE_MS = 500;
const TIMEOUT_MS = 25000;
const STORAGE_KEY = 'cms-live-preview';
const SKIPPED_FIELDS = new Set(['csrf_token', '_action', 'publish_intent', 'edit_base_version', 'edit_session', 'edit_conflict_confirm', 'content_type', 'save_target', 'save_target_pending']);

function storageGet(key) {
    try {
        return window.sessionStorage.getItem(key);
    } catch {
        return null;
    }
}

function storageSet(key, value) {
    try {
        window.sessionStorage.setItem(key, value);
    } catch {
        // Ohne Speicher merkt sich der Editor den Zustand nur bis zum Neuladen.
    }
}

/**
 * @param {HTMLFormElement} form
 * @param {{client: {token: string, refreshToken: () => Promise<boolean>}, toggle: HTMLElement|null, announce?: (message: string) => void, onOpen?: () => void}} options
 */
export function initLivePreview(form, { client, toggle, announce = null, onOpen = null }) {
    const panel = document.getElementById('livePreview');
    const layout = panel?.closest('[data-live-preview-layout]');
    const viewport = panel?.querySelector('[data-live-preview-viewport]');
    if (!(panel instanceof HTMLElement) || !(layout instanceof HTMLElement) || !(viewport instanceof HTMLElement) || !(toggle instanceof HTMLElement) || !client) {
        return null;
    }

    const status = panel.querySelector('[data-live-preview-status]');
    const error = panel.querySelector('[data-live-preview-error]');
    const width = panel.querySelector('[data-live-preview-width]');
    // Ansicht als Redaktion, Gast oder Person mit Zugang (4.6.1); fehlt ohne Zugriffsregeln.
    const access = panel.querySelector('[data-live-preview-access]');
    let open = false;
    let timer = 0;
    let run = 0;
    let current = null;
    let pending = null;
    let lastFingerprint = '';
    let lastError = '';

    toggle.hidden = false;

    function setError(message) {
        if (error) {
            error.hidden = message === '';
            error.textContent = message;
        }
        if (message !== '' && message !== lastError) {
            announce?.('Live-Vorschau: ' + message);
        }
        lastError = message;
    }

    function setBusy(busy) {
        panel.classList.toggle('is-loading', busy);
        viewport.setAttribute('aria-busy', busy ? 'true' : 'false');
    }

    function dropPending() {
        if (pending) {
            window.clearTimeout(pending.timeout);
            pending.frame.remove();
            pending = null;
        }
    }

    function fit() {
        const chosen = Number.parseInt(width?.value || '', 10);
        [current, pending?.frame].forEach((frame) => {
            if (!frame) {
                return;
            }
            const scale = chosen > 0 ? Math.min(1, viewport.clientWidth / chosen) : 1;
            frame.style.setProperty('width', chosen > 0 ? chosen + 'px' : '100%');
            frame.style.setProperty('height', (100 / scale) + '%');
            frame.style.setProperty('transform', scale < 1 ? 'scale(' + scale + ')' : 'none');
        });
        viewport.classList.toggle('is-narrow', chosen > 0 && chosen < viewport.clientWidth);
    }

    function collect() {
        const entries = access instanceof HTMLSelectElement ? [['access_view', access.value]] : [];
        new FormData(form).forEach((value, name) => {
            if (typeof value === 'string' && !SKIPPED_FIELDS.has(name) && !name.startsWith('draft_')) {
                entries.push([name, value]);
            }
        });

        return entries;
    }

    function finish(frame) {
        window.clearTimeout(pending?.timeout);
        const previous = current;
        let scroll = 0;
        try {
            scroll = previous?.contentWindow?.scrollY || 0;
        } catch {
            scroll = 0;
        }
        pending = null;
        current = frame;
        frame.classList.remove('is-pending');
        frame.removeAttribute('aria-hidden');
        frame.removeAttribute('tabindex');
        fit();
        frame.contentWindow?.scrollTo(0, scroll);
        previous?.remove();
        setBusy(false);
        setError('');
        if (status) {
            status.textContent = 'Stand ' + new Date().toLocaleTimeString('de-DE');
        }
    }

    function giveUp(message) {
        dropPending();
        setBusy(false);
        // Dieselben Eingaben beim nächsten Anlass erneut versuchen.
        lastFingerprint = '';
        setError(message);
    }

    async function render({ force = false, retried = false } = {}) {
        if (!open) {
            return;
        }
        window.clearTimeout(timer);
        const own = ++run;
        try {
            await window.cmsContentEditor?.syncAll?.();
        } catch {
            // Dann gilt der zuletzt übernommene Stand der Formularfelder.
        }
        if (own !== run || !open) {
            return;
        }
        const entries = collect();
        // EditorJS vergibt bei jedem Auslesen einen neuen Zeitstempel; er allein ist keine Änderung.
        const fingerprint = JSON.stringify(entries).replace(/\\"time\\":\d+/g, '');
        if (!force && fingerprint === lastFingerprint) {
            return;
        }
        lastFingerprint = fingerprint;
        dropPending();
        setBusy(true);

        const frame = document.createElement('iframe');
        frame.name = 'cms-live-preview-' + own;
        frame.title = 'Live-Vorschau';
        frame.className = 'cms-live-preview__frame is-pending';
        frame.setAttribute('sandbox', 'allow-same-origin');
        frame.setAttribute('referrerpolicy', 'no-referrer');
        frame.setAttribute('aria-hidden', 'true');
        frame.setAttribute('tabindex', '-1');
        viewport.append(frame);

        const request = document.createElement('form');
        request.method = 'post';
        request.action = String(panel.dataset.previewUrl || '');
        request.target = frame.name;
        request.enctype = 'multipart/form-data';
        request.hidden = true;
        [...entries, ['content_type', panel.dataset.contentType || 'post'], ['csrf_token', client.token]].forEach(([name, value]) => {
            const input = document.createElement('textarea');
            input.name = name;
            input.value = value;
            request.append(input);
        });

        pending = {
            frame,
            timeout: window.setTimeout(() => {
                if (pending?.frame === frame) {
                    giveUp('Die Vorschau hat zu lange gedauert. Sie versucht es bei der nächsten Änderung erneut.');
                }
            }, TIMEOUT_MS),
        };
        frame.addEventListener('load', async () => {
            let doc = null;
            try {
                doc = frame.contentDocument;
            } catch {
                doc = null;
            }
            if (pending?.frame !== frame || (doc && doc.URL === 'about:blank')) {
                return;
            }
            const marker = doc?.querySelector('meta[name="cms-live-preview"]');
            if (marker?.getAttribute('content') === 'ok') {
                finish(frame);
                return;
            }
            if (marker?.getAttribute('data-code') === 'csrf' && !retried && await client.refreshToken()) {
                if (pending?.frame === frame) {
                    render({ force: true, retried: true });
                }
                return;
            }
            if (pending?.frame === frame) {
                giveUp(marker ? String(doc?.body?.textContent || '').trim() : 'Die Vorschau konnte nicht geladen werden. Dein Text im Editor ist davon nicht betroffen.');
            }
        });
        fit();
        document.body.append(request);
        request.submit();
        request.remove();
    }

    function schedule() {
        if (!open) {
            return;
        }
        window.clearTimeout(timer);
        timer = window.setTimeout(render, DEBOUNCE_MS);
    }

    function setOpen(next, { silent = false } = {}) {
        if (next === open) {
            return;
        }
        open = next;
        panel.hidden = !open;
        layout.classList.toggle('is-live-preview', open);
        document.documentElement.classList.toggle('cms-live-preview-open', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        storageSet(STORAGE_KEY, open ? '1' : '0');
        if (open) {
            onOpen?.();
            render({ force: true });
            if (!silent) {
                announce?.('Live-Vorschau geöffnet.');
                panel.scrollIntoView({ block: 'nearest' });
            }
            return;
        }
        run += 1;
        window.clearTimeout(timer);
        dropPending();
        setBusy(false);
        if (!silent) {
            announce?.('Live-Vorschau geschlossen.');
        }
    }

    toggle.addEventListener('click', () => setOpen(!open));
    panel.querySelector('[data-live-preview-close]')?.addEventListener('click', () => {
        setOpen(false);
        toggle.focus();
    });
    panel.querySelector('[data-live-preview-refresh]')?.addEventListener('click', () => render({ force: true }));
    if (width instanceof HTMLSelectElement) {
        width.value = storageGet(STORAGE_KEY + '-width') || 'fit';
        if (width.selectedIndex < 0) {
            width.value = 'fit';
        }
        width.addEventListener('change', () => {
            storageSet(STORAGE_KEY + '-width', width.value);
            fit();
        });
    }

    if (access instanceof HTMLSelectElement) {
        // Nach einem Neuladen stellt Firefox die Auswahl wieder her; die Vorschau beginnt immer mit der Redaktion.
        access.selectedIndex = 0;
        access.addEventListener('change', () => render({ force: true }));
    }

    form.addEventListener('input', schedule);
    form.addEventListener('change', schedule);
    // Blöcke verschieben, löschen oder umwandeln löst kein `input` aus.
    if ('MutationObserver' in window) {
        const observer = new MutationObserver(schedule);
        form.querySelectorAll('.editorjs-holder').forEach((holder) => observer.observe(holder, { childList: true, subtree: true }));
    }
    if ('ResizeObserver' in window) {
        new ResizeObserver(fit).observe(viewport);
    }

    if (storageGet(STORAGE_KEY) === '1') {
        setOpen(true, { silent: true });
    }

    return { close: () => setOpen(false), isOpen: () => open, refresh: () => render({ force: true }) };
}
