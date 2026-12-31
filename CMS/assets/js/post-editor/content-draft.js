/**
 * 365CMS Editor – Arbeitsfassung (4.5.0).
 *
 * Der Server zeigt Hinweis, Schaltflächen und Unterschiede; hier werden sie nur nachgezogen, wenn das automatische Speichern eine
 * Arbeitsfassung anlegt, ändert oder wieder entfernt. Ohne JavaScript fehlt allein diese Aktualisierung.
 */

import { clearChildren, createElement } from 'cms-editor/dialog.js';
import { appendComparison } from 'cms-editor/revisions.js';

/**
 * @param {HTMLFormElement} form
 * @param {{client: {get: Function}}} options
 */
export function initContentDraft(form, { client }) {
    const field = form.querySelector('input[name="draft_version"]');
    if (!(field instanceof HTMLInputElement) || !form.dataset.draftTexts || !client) {
        return null;
    }

    let texts = {};
    try {
        texts = JSON.parse(form.dataset.draftTexts);
    } catch {
        return null;
    }
    const read = form.querySelector('input[name="draft_read"]');
    const defaultButton = document.querySelector('[data-draft-default]');
    const preview = document.querySelector('[data-draft-hide]');
    const draftPreview = document.querySelectorAll('[data-draft-show]');
    const panel = document.getElementById('contentDraftPanel');
    const info = panel?.querySelector('[data-draft-info]');
    const revisionButton = document.querySelector('[data-draft-revision]');
    const compare = panel?.querySelector('[data-draft-compare]');
    const compareBody = panel?.querySelector('[data-draft-compare-body]');
    const labels = Array.from(document.querySelectorAll('[data-draft-label]'));
    labels.forEach((label) => {
        label.dataset.plainLabel = String(label.textContent || '');
    });
    let stale = false;

    async function refreshComparison() {
        if (!stale || !(compare instanceof HTMLDetailsElement) || !compare.open || !compareBody) {
            return;
        }
        stale = false;
        compareBody.setAttribute('aria-busy', 'true');
        clearChildren(compareBody);
        compareBody.appendChild(createElement('p', 'mb-0', texts.loading));
        const result = await client.get('draft_compare', {
            content_type: panel.dataset.contentType || '',
            content_id: panel.dataset.contentId || '0',
            content_locale: panel.dataset.contentLocale || '',
        });
        clearChildren(compareBody);
        compareBody.setAttribute('aria-busy', 'false');
        if (!result.success) {
            stale = true;
            compareBody.appendChild(createElement('p', 'mb-0', String(result.error || texts.failed)));
            return;
        }
        appendComparison(compareBody, result.comparison);
    }
    compare?.addEventListener('toggle', refreshComparison);

    return {
        texts,
        /** @param {{draft_version?: string, draft_read?: string, draft?: {info: string}|null, revision_question?: string}} result Antwort des automatischen Speicherns */
        update(result) {
            const version = String(result.draft_version || '');
            stale = stale || version !== field.value;
            field.value = version !== '' ? version : field.value;
            if (read && typeof result.draft_read === 'string') {
                read.value = result.draft_read;
            }
            if (revisionButton && result.revision_question) {
                revisionButton.dataset.confirmText = result.revision_question;
            }
            const exists = Boolean(result.draft);
            // Mit Arbeitsfassung speichert die Eingabetaste in sie, statt zu veröffentlichen.
            if (defaultButton?.dataset.draftDefault === 'optional') {
                defaultButton.setAttribute('type', exists ? 'submit' : 'button');
            } else if (defaultButton) {
                defaultButton.name = exists ? 'save_target' : '';
            }
            panel?.querySelector('[data-draft-discard]')?.toggleAttribute('disabled', !exists);
            preview?.toggleAttribute('hidden', exists);
            draftPreview.forEach((element) => {
                element.toggleAttribute('hidden', !exists);
            });
            if (panel) {
                panel.hidden = !exists;
            }
            if (info && exists) {
                info.textContent = String(result.draft.info || '');
            }
            labels.forEach((label) => {
                label.textContent = exists ? label.dataset.draftLabel : label.dataset.plainLabel;
            });
            if (exists) {
                refreshComparison();
            }
        },
    };
}
