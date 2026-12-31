/**
 * 365CMS Editor – Bearbeitungssperre und Konfliktwarnung (4.4.0, V50-07) für Beiträge und Seiten. Bei
 * Inhalten ohne Sperre (`data-ping-seconds="0"`) bleibt es beim Hinweis des Servers (4.5.0).
 *
 * Meldet das Fenster regelmäßig als „in Bearbeitung“ und zeigt, wenn ein anderes Konto den Inhalt hält oder inzwischen
 * gespeichert hat. Verhindert nichts allein: Ob ein Speichern etwas überschreiben würde, prüft immer der Server
 * (EditLockService::guardedSave()).
 */

function field(form, name) {
    const element = form.querySelector('input[name="' + name + '"]');

    return element instanceof HTMLInputElement ? element : null;
}

/** Texte aus der Sprachdatei des Servers; ohne sie bleibt der Hinweis leer. */
function readTexts(root) {
    try {
        return JSON.parse(root.dataset.texts || '{}') || {};
    } catch {
        return {};
    }
}

/** Setzt die Werte der Reihe nach für `%s` ein. */
function format(text, ...values) {
    return String(text || '').replace(/%s/g, () => String(values.shift() ?? ''));
}

/**
 * @param {HTMLFormElement} form
 * @param {{client: {post: Function, token: string}, endpoint: string, announce?: (message: string) => void}} options
 */
export function initEditGuard(form, { client, endpoint, announce = null }) {
    const root = document.getElementById('editGuard');
    if (!(root instanceof HTMLElement) || !client) {
        return null;
    }

    const type = String(root.dataset.contentType || '');
    const noun = String(root.dataset.contentNoun || '');
    const texts = readTexts(root);
    const locks = root.dataset.pingSeconds !== '0';
    const notice = root.querySelector('[data-edit-guard-notice]');
    const text = root.querySelector('[data-edit-guard-text]');
    const takeover = root.querySelector('[data-edit-guard-takeover]');
    const reload = root.querySelector('[data-edit-guard-reload]');
    const back = root.querySelector('[data-edit-guard-back]');
    const versionField = field(form, 'edit_base_version');
    const approvalForm = document.querySelector('form[data-workflow-form]');
    const approvalField = approvalForm instanceof HTMLFormElement ? field(approvalForm, 'edit_base_version') : null;
    const interval = Math.max(20, Number.parseInt(root.dataset.pingSeconds || '45', 10) || 45) * 1000;
    let foreign = root.dataset.lockState === 'foreign';
    let changed = root.querySelector('[data-edit-conflict]') !== null;
    let submitting = false;
    let submitTimer = 0;
    let pinging = false;
    let lastMessage = text ? String(text.textContent || '') : '';

    function payload() {
        return {
            content_type: type,
            content_id: root.dataset.contentId || '0',
            edit_base_version: versionField?.value || '',
            edit_session: field(form, 'edit_session')?.value || '',
            editor_locale: field(form, 'editor_locale')?.value || 'de',
        };
    }

    function show(message, { canTakeOver = false, canReload = false } = {}) {
        if (!notice || !text) {
            return;
        }
        notice.hidden = message === '';
        text.textContent = message;
        takeover?.toggleAttribute('hidden', !canTakeOver);
        reload?.toggleAttribute('hidden', !canReload);
        back?.toggleAttribute('hidden', !canTakeOver);
        if (message !== '' && message !== lastMessage) {
            announce?.(message);
        }
        lastMessage = message;
    }

    function apply(result) {
        const lock = result.lock || {};
        const wasForeign = foreign;
        foreign = lock.state === 'foreign';
        changed = result.changed === true;

        if (changed) {
            const who = String(result.changed_by || '');
            const when = String(result.changed_at || '');
            show(
                (who === '' ? texts.storedChanged + '.' : (when !== '' ? format(texts.savedAt, who, noun, when) : format(texts.saved, who, noun))) + ' ' + texts.changed,
                { canTakeOver: foreign, canReload: true }
            );
            return;
        }
        if (foreign) {
            show(
                (wasForeign
                    ? format(texts.editingSince, lock.name || texts.someone, noun, lock.since || '')
                    : format(texts.takenOver, lock.name || texts.someone, lock.since || '')) + ' ' + texts.paused,
                { canTakeOver: true }
            );
            return;
        }
        show('');
    }

    async function ping(action = 'lock_ping') {
        if (!locks || pinging || submitting) {
            return;
        }
        pinging = true;
        const result = await client.post(action, payload());
        pinging = false;
        // Netzfehler: nichts melden, die nächste Meldung klärt es; das Speichern prüft ohnehin der Server.
        if (result.success && !submitting) {
            apply(result);
        }
    }

    takeover?.addEventListener('click', async (event) => {
        // Ohne JavaScript übernimmt die Schaltfläche über das Formular.
        event.preventDefault();
        takeover.setAttribute('aria-busy', 'true');
        await ping('lock_takeover');
        takeover.removeAttribute('aria-busy');
        if (!foreign && !changed) {
            announce?.(format(texts.yours, noun));
            const title = form.querySelector('.cms-editor-title-input, input[name="title"]:not([type="hidden"]), input[name="title_en"]:not([type="hidden"])');
            title?.focus();
        }
    });

    form.addEventListener('submit', () => {
        submitting = true;
        window.clearTimeout(submitTimer);
        submitTimer = window.setTimeout(() => {
            submitting = false;
        }, 30000);
    });

    window.addEventListener('pagehide', () => {
        if (!locks || submitting || foreign || typeof navigator.sendBeacon !== 'function') {
            return;
        }
        const body = new FormData();
        Object.entries(payload()).forEach(([key, value]) => body.set(key, value));
        body.set('action', 'lock_release');
        body.set('csrf_token', client.token);
        navigator.sendBeacon(endpoint, body);
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            submitting = false;
            ping();
        }
    });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            ping();
        }
    });
    if (locks) {
        window.setInterval(ping, interval);
    }
    root.querySelector('[data-edit-conflict]')?.scrollIntoView({ block: 'nearest' });

    /**
     * „Freigeben“ nach einem Autosave: Die eigene Sprache und die gemeinsamen Angaben sind bekannt, die andere Sprache bleibt beim
     * geladenen Stand. Eine dort nicht gesehene Änderung verhindert die Freigabe also weiter.
     */
    function updateApproval(version) {
        const seen = approvalField ? approvalField.value.split('.') : [];
        const next = version.split('.');
        if (seen.length !== 3 || next.length !== 3) {
            return;
        }
        const own = field(form, 'editor_locale')?.value === 'en' ? 1 : 0;
        seen[own] = next[own];
        seen[2] = next[2];
        approvalField.value = seen.join('.');
    }

    return {
        /** Autosave nur, solange niemand sonst den Inhalt hält oder geändert hat. */
        canAutosave: () => !foreign && !changed,
        setVersion: (version) => {
            if (versionField && typeof version === 'string' && version !== '') {
                versionField.value = version;
                updateApproval(version);
            }
        },
        refresh: () => ping(),
    };
}
