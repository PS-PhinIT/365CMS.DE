/**
 * 365CMS Seiteneditor – Einstiegsmodul (4.4.0): Bearbeitungssperre und Live-Vorschau.
 * Inhalte, Validierung und Absenden bleiben bei admin-content-editor.js.
 */

import { createJsonClient } from 'cms-admin/api.js';
import { createAnnouncer } from 'cms-editor/announcer.js';
import { initEditGuard } from 'cms-editor/edit-guard.js';
import { initLivePreview } from 'cms-editor/live-preview.js';

const form = document.getElementById('pageForm');
const endpoint = form instanceof HTMLFormElement ? String(form.dataset.apiUrl || '') : '';

if (form instanceof HTMLFormElement && endpoint !== '') {
    const announce = createAnnouncer();
    const client = createJsonClient({ endpoint, token: String(form.dataset.apiToken || '') });
    initEditGuard(form, { client, endpoint, announce });
    initLivePreview(form, { client, toggle: document.getElementById('livePreviewToggle'), announce });
}
