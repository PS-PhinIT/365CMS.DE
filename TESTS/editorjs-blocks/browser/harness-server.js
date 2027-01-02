/**
 * Statischer Testserver für den Browser-Test der Core-Blöcke „Download“ und „Formular“ (ohne Datenbank).
 *
 * - /assets/*                liefert CMS/assets/* aus,
 * - /editor?type=post|page   Seite mit denselben Skripten in derselben Reihenfolge wie im Admin
 *                            (EditorJsAssetService::EDITOR_JS_FILES, Block-Skripte, editor-init.js,
 *                            admin-content-editor.js; alle per defer) und den Konfigurationsfeldern der Editor-Views,
 *                            `&blocks=0` lässt die Block-Skripte weg, `&cap=0` simuliert fehlende Download-Rechte,
 *                            `&manage=0` das fehlende Recht „Downloads verwalten“, `&content=links` lädt Beispiel-
 *                            inhalte mit Links (Absatz, Überschrift, Liste, Tabelle, Zitat, Bild + Text), `&content={…}`
 *                            ein gespeichertes Editor.js-JSON (Neuladen nach dem Speichern),
 * - /kb?content=…            KB-Editor wie in der Wissensdatenbank (admin-knowledgebase.js: Inline-Toolbar an), `&known=[…]` mit bekannten
 *                            Blöcken fehlender Plugins; `/editor?…&en=1` zeigt zusätzlich den englischen Editor samt Kopierknopf,
 * - /layouts                 die vier Download-Templates mit Beispieldaten,
 * - /timeline                die drei Zeitleisten-Layouts (Frontend-Renderer, timeline.css/.js),
 * - /incidents               die drei Layouts der Vorfallsanzeige (Frontend-Renderer, incidents.css/.js),
 * - /api/media               Attrappe für Mediathek (list_images) und Bild-Upload (upload_image),
 * - /uploads/demo-N.svg      Beispielbilder,
 * - /admin/post-editor-api   Attrappe der Editor-API (Token, Suche, Upload, Formularliste, Vorschau).
 *
 * Die Vorschau rendert die echten Partials über render-partials.php mit Beispieldaten.
 */
'use strict';

const http = require('http');
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const ROOT = path.resolve(__dirname, '..', '..', '..');
const CMS = path.join(ROOT, 'CMS');
const MIME = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.woff2': 'font/woff2', '.woff': 'font/woff', '.png': 'image/png', '.html': 'text/html' };

function editorJsFiles() {
    const source = fs.readFileSync(path.join(CMS, 'core/Services/EditorJs/EditorJsAssetService.php'), 'utf8');
    const match = source.match(/EDITOR_JS_FILES = \[([\s\S]*?)\];/);
    return match ? Array.from(match[1].matchAll(/'([^']+)'/g)).map((m) => m[1]) : [];
}

function escapeAttr(value) {
    return String(value).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
}

// Beispielinhalte mit Links für die Link-Eigenschaften (L-03 … L-06).
const LINK_FIXTURE = {
    time: 1,
    version: '2.31.7',
    blocks: [
        { id: 'p1', type: 'paragraph', data: { text: 'Text mit <a href="https://partner.example/p" target="_blank" rel="noopener noreferrer">Partnerlink</a> und <a href="/intern">intern</a>.' } },
        { id: 'h1', type: 'header', data: { text: 'Titel mit <a href="https://partner.example/h">Link</a>', level: 2 } },
        { id: 'l1', type: 'list', data: { style: 'unordered', meta: {}, items: [{ content: 'Punkt mit <a href="https://partner.example/l">Listenlink</a>', meta: {}, items: [] }] } },
        { id: 't1', type: 'table', data: { withHeadings: false, content: [['Zelle mit <a href="https://partner.example/t">Tabellenlink</a>', 'B']] } },
        { id: 'q1', type: 'quote', data: { text: 'Zitat mit <a href="https://partner.example/q">Zitatlink</a>', caption: '', alignment: 'left' } },
        { id: 'm1', type: 'mediaText', data: { file: { url: '/uploads/demo-1.svg' }, alt: 'Bild', heading: '', text: '<p>Bild-Text mit <a href="https://partner.example/m">Medienlink</a></p>' } },
        { id: 'p2', type: 'paragraph', data: { text: 'Ohne Link: hier wird ein neuer Link gesetzt.' } }
    ]
};

function initialContent(value) {
    if (value === 'links') {
        return JSON.stringify(LINK_FIXTURE);
    }
    return value && value.charAt(0) === '{' ? value : '';
}

// Rahmen mit Zugriffsregeln wie aus CMS\Services\Access\BlockRules::editorAttributes(); '' = ohne Regeln, 'show' = nur vorhandene.
function accessAttribute(mode) {
    const rules = [{ id: 3, name: 'Paket Pro', valid: true }, { id: 4, name: 'Presse <b>&</b>', valid: true }, { id: 5, name: 'Ohne Bedingung', valid: false }];
    return mode ? ' data-editorjs-access-rules="' + escapeAttr(JSON.stringify({ rules: rules, assign: mode !== 'show', texts: {} })) + '"' : '';
}

function kbPage(content, known, access) {
    const scripts = editorJsFiles().map((file) => 'editorjs/' + file).concat(['js/editor-link-properties.js', 'js/editor-access-rules.js', 'js/editor-init.js', 'js/admin-knowledgebase.js']);
    // Editor-Oberfläche seit 4.3.6 in editor-ui.css (EditorJsAssetService, AJS-02).
    const css = ['tabler/css/tabler.min.css', 'css/admin-tabler.css', 'css/admin.css', 'css/editor-ui.css'];
    // Wie die Editor-Einbindung im Admin: createCmsEditor() nach dem Laden, Speichern in ein verstecktes Feld.
    const boot = 'document.addEventListener("DOMContentLoaded",function(){var input=document.getElementById("kbContent");'
        + 'var data={};try{data=JSON.parse(input.value||"{}");}catch(e){}'
        // `known`: bisherige Blöcke fehlender Plugins; damit verhält sich der Editor wie bei Einträgen und Sprachfassungen (keep_unknown_blocks).
        + 'window.kbEditor=window.createCmsEditor("kbEditor",data,"/api/media","test",{' + (known ? 'keepUnknownBlocks:true,knownBlocks:' + JSON.stringify(JSON.parse(known)).replace(/</g, '\\u003c') + ',' : '') + 'onChange:function(output){input.value=JSON.stringify(output);}});});';

    return '<!doctype html><html lang="de"><head><meta charset="utf-8"><title>KB-Editor</title>'
        + css.map((file) => '<link rel="stylesheet" href="/assets/' + file + '">').join('')
        + '</head><body><div class="page-body"><div class="container-xl admin-knowledgebase-editor" style="max-width:1100px;padding:24px">'
        + '<input type="hidden" id="kbContent" value="' + escapeAttr(content) + '">'
        + '<div class="editorjs-wrap"' + accessAttribute(access) + '><div id="kbEditor" class="editorjs-holder"></div></div>'
        + '</div></div>'
        + scripts.map((file) => '<script src="/assets/' + file + '" defer></script>').join('\n')
        + '<script>' + boot + '</script>'
        + '</body></html>';
}

function editorPage(type, withBlocks, content, english, access) {
    const page = type === 'page';
    const ids = page
        ? { form: 'pageForm', input: 'editorContent', plain: 'pagePlainEditorDe', wrap: 'pagePlainEditorWrapDe' }
        : { form: 'postForm', input: 'contentInput', plain: 'postPlainEditorDe', wrap: 'postPlainEditorWrapDe' };
    const scripts = editorJsFiles().map((file) => 'editorjs/' + file);
    if (withBlocks) {
        scripts.push('js/editor-blocks/block-preview.js', 'js/editor-blocks/download-block.js', 'js/editor-blocks/form-block.js', 'js/editor-blocks/timeline-block.js', 'js/editor-blocks/incident-block.js');
    }
    if (access) {
        scripts.push('js/editor-blocks/reusable-block.js');
    }
    scripts.push('js/editor-link-properties.js', 'js/editor-access-rules.js', 'js/editor-init.js', 'js/admin-content-editor.js');
    const editorConfig = {
        formId: ids.form,
        mediaUploadUrl: '/api/media',
        csrfToken: 'test',
        themeTypography: {},
        editors: [{ key: 'de', holderId: 'editorjs', inputId: ids.input, lazy: false, plainTextareaId: ids.plain, plainWrapperId: ids.wrap }]
    };
    if (english) {
        editorConfig.editors.push({ key: 'en', holderId: 'editorjsEn', inputId: 'contentInputEn', lazy: false });
        editorConfig.copyAction = { buttonId: 'copyToEnglish', sourceEditorKey: 'de', targetEditorKey: 'en' };
    }
    const css = ['tabler/css/tabler.min.css', 'css/admin-tabler.css', 'css/admin.css', 'css/editor-ui.css', 'css/admin-post-editor.css'];

    return '<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Editor-Test (' + type + ')</title>'
        + css.map((file) => '<link rel="stylesheet" href="/assets/' + file + '">').join('')
        + '</head><body><div class="page-body"><div class="container-xl" style="max-width:1100px;padding:24px">'
        + '<form id="' + ids.form + '" method="post" action="#">'
        + '<input type="text" id="title" name="title" value="Testinhalt" class="form-control mb-3">'
        + '<input type="hidden" id="' + ids.input + '" name="content" value="' + escapeAttr(content || '') + '">'
        + '<div class="cms-editor-plain-wrap" id="' + ids.wrap + '" hidden><textarea id="' + ids.plain + '" disabled></textarea></div>'
        + '<div class="editorjs-wrap" id="editorjs_wrap"' + accessAttribute(access) + ' data-editor-state="loading"><div id="editorjs" class="editorjs-holder"></div></div>'
        + (english ? '<button type="button" id="copyToEnglish">Englisch</button><input type="hidden" id="contentInputEn" name="content_en" value=""><div class="editorjs-wrap" id="editorjsEn_wrap"' + accessAttribute(access) + '><div id="editorjsEn" class="editorjs-holder"></div></div>' : '')
        + '</form>'
        + '<input type="hidden" id="contentEditorUiConfig" value="' + escapeAttr(JSON.stringify({ formId: ids.form })) + '">'
        + '<input type="hidden" id="contentEditorEditorJsConfig" value="' + escapeAttr(JSON.stringify(editorConfig)) + '">'
        + '</div></div>'
        + scripts.map((file) => '<script src="/assets/' + file + '" defer></script>').join('\n')
        + '</body></html>';
}

const CATEGORIES = [{ id: 3, name: 'Handbücher' }, { id: 5, name: 'Software' }];
const PROPERTY_FIELDS = [
    { key: 'plattform', label: 'Plattform', type: 'select', options: ['Windows', 'macOS', 'Linux'], required: false },
    { key: 'sprache', label: 'Sprache', type: 'text', options: [], required: false },
    { key: 'geprueft', label: 'Geprüft', type: 'boolean', options: [], required: false },
    { key: 'stand', label: 'Stand', type: 'date', options: [], required: false }
];
const ITEMS = [
    { id: 11, title: 'Benutzerhandbuch', status: 'published', access: 'public', type: 'pdf', version: '2.1', size: '1,4 MB', count: 128, versions: ['2.1', '2.0'], category: 3, edit_url: '/admin/downloads?action=edit&id=11' },
    { id: 12, title: 'Installationspaket', status: 'published', access: 'public', type: 'zip', version: '4.0.0', size: '18,2 MB', count: 947, versions: ['4.0.0'], category: 5, edit_url: '/admin/downloads?action=edit&id=12' },
    { id: 13, title: 'Preisliste', status: 'draft', access: 'logged_in', type: 'pdf', version: '', size: '', count: 0, versions: [], category: 0, edit_url: '/admin/downloads?action=edit&id=13' }
];
// Nur über die Nummer zu finden: ein Download aus GitHub, dessen Version der Abgleich fortschreibt.
const LINKED_ITEMS = [
    { id: 21, title: 'Aus GitHub', status: 'published', access: 'public', type: 'link', version: '2027-03-02', size: '', count: 0, versions: ['1.0'], moving: true, category: 0, edit_url: '/admin/downloads?action=edit&id=21' }
];

function renderPreview(data) {
    try {
        return execFileSync('php', [path.join(__dirname, 'render-partials.php'), 'block', JSON.stringify(data)], { encoding: 'utf8' });
    } catch (error) {
        return '<div class="cms-dl-notice cms-dl-notice--warning">Vorschau-Attrappe fehlgeschlagen: ' + escapeAttr(error.message) + '</div>';
    }
}

function readBody(request) {
    return new Promise((resolve) => {
        const chunks = [];
        request.on('data', (chunk) => chunks.push(chunk));
        request.on('end', () => resolve(Buffer.concat(chunks)));
    });
}

function multipartFields(buffer, contentType) {
    // Ohne regulären Ausdruck: der Header kommt aus der Anfrage.
    const marker = 'boundary=';
    const markerAt = String(contentType || '').indexOf(marker);
    const boundary = markerAt === -1 ? '' : String(contentType).slice(markerAt + marker.length).split(';')[0].trim().replace(/^"|"$/g, '');
    const fields = {};
    if (!boundary) {
        return fields;
    }
    buffer.toString('latin1').split('--' + boundary).forEach((part) => {
        const name = (part.match(/name="([^"]+)"/) || [])[1];
        if (!name) {
            return;
        }
        const value = Buffer.from(part.split('\r\n\r\n').slice(1).join('\r\n\r\n').replace(/\r\n$/, ''), 'latin1').toString('utf8');
        const fileName = (part.match(/filename="([^"]*)"/) || [])[1];
        fields[name] = fileName !== undefined ? { fileName: fileName, size: value.length } : value;
    });
    return fields;
}

function create(state) {
    state = state || {};
    state.uploads = [];
    state.fields = PROPERTY_FIELDS.slice();
    state.requests = [];

    return http.createServer(async (request, response) => {
        const url = new URL(request.url, 'http://127.0.0.1');
        const json = (status, payload) => {
            response.writeHead(status, { 'Content-Type': 'application/json; charset=UTF-8' });
            response.end(JSON.stringify(payload));
        };

        if (url.pathname === '/editor') {
            state.cap = url.searchParams.get('cap') !== '0';
            state.manage = url.searchParams.get('manage') !== '0';
            state.uploads = [];
            state.fields = PROPERTY_FIELDS.slice();
            response.writeHead(200, { 'Content-Type': 'text/html; charset=UTF-8' });
            response.end(editorPage(url.searchParams.get('type') === 'page' ? 'page' : 'post', url.searchParams.get('blocks') !== '0', initialContent(url.searchParams.get('content') || ''), url.searchParams.get('en') === '1', url.searchParams.get('access') || ''));
            return;
        }
        if (url.pathname === '/kb') {
            response.writeHead(200, { 'Content-Type': 'text/html; charset=UTF-8' });
            response.end(kbPage(initialContent(url.searchParams.get('content') || 'links'), url.searchParams.get('known') || '', url.searchParams.get('access') || ''));
            return;
        }
        if (url.pathname === '/timeline') {
            response.writeHead(200, { 'Content-Type': 'text/html; charset=UTF-8' });
            response.end(execFileSync('php', [path.join(__dirname, 'render-partials.php'), 'timeline-page'], { encoding: 'utf8' }));
            return;
        }
        if (url.pathname === '/incidents') {
            response.writeHead(200, { 'Content-Type': 'text/html; charset=UTF-8' });
            response.end(execFileSync('php', [path.join(__dirname, 'render-partials.php'), 'incidents-page'], { encoding: 'utf8' }));
            return;
        }
        if (url.pathname === '/api/media') {
            const action = url.searchParams.get('action') || '';
            state.requests.push('media ' + action);
            if (action === 'list_images') {
                return json(200, { success: true, items: [1, 2, 3].map((n) => ({ url: '/uploads/demo-' + n + '.svg', name: 'demo-' + n + '.svg', caption: 'Beispielbild ' + n })) });
            }
            if (action === 'upload_image' && request.method === 'POST') {
                await readBody(request);
                return json(200, { success: 1, file: { url: '/uploads/demo-2.svg' } });
            }
            return json(400, { success: false, message: 'Unbekannte Aktion.' });
        }
        const demo = url.pathname.match(/^\/uploads\/demo-([1-3])\.svg$/);
        if (demo) {
            const colors = { 1: ['#c0862a', '#7c3aed'], 2: ['#2563eb', '#16a34a'], 3: ['#dc2626', '#f59f00'] }[demo[1]];
            response.writeHead(200, { 'Content-Type': 'image/svg+xml' });
            response.end('<svg xmlns="http://www.w3.org/2000/svg" width="800" height="450" viewBox="0 0 800 450"><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="' + colors[0] + '"/><stop offset="1" stop-color="' + colors[1] + '"/></linearGradient></defs><rect width="800" height="450" fill="url(#g)"/><circle cx="620" cy="120" r="90" fill="#fff" opacity=".18"/><circle cx="180" cy="360" r="140" fill="#fff" opacity=".12"/><text x="60" y="400" font-family="sans-serif" font-size="64" font-weight="700" fill="#fff">Bild ' + demo[1] + '</text></svg>');
            return;
        }
        if (url.pathname === '/layouts') {
            response.writeHead(200, { 'Content-Type': 'text/html; charset=UTF-8' });
            response.end(execFileSync('php', [path.join(__dirname, 'render-partials.php'), 'page'], { encoding: 'utf8' }));
            return;
        }
        if (url.pathname === '/admin/post-editor-api') {
            const action = url.searchParams.get('action') || '';
            state.requests.push(request.method + ' ' + (action || 'POST'));
            if (request.method === 'GET' && action === 'token') {
                return json(200, { success: true, token: 'tok' });
            }
            if (request.method === 'GET' && action === 'form_choices') {
                return json(200, { success: true, forms: [{ key: 'kontakt', title: 'Kontaktformular' }], manage_url: '/admin/forms' });
            }
            if (request.method === 'GET' && action === 'reusable_block_choices') {
                return json(200, { success: true, blocks: [{ id: 7, title: 'Hinweis' }, { id: 8, title: 'Mit eigener Regel' }], manage_url: '/admin/reusable-blocks' });
            }
            if (request.method === 'GET' && action === 'reusable_block_content') {
                const inner = [{ type: 'header', data: { text: 'Aus der Vorlage', level: 2 } }, { type: 'paragraph', data: { text: 'Text der Vorlage' } }];
                return json(200, { success: true, blocks: url.searchParams.get('id') === '8' ? [Object.assign({ tunes: { cmsAccess: { rule: 4, mode: 'except' } } }, inner[1])] : inner });
            }
            if (request.method === 'GET' && action === 'download_search') {
                if (!state.cap) {
                    return json(403, { success: false, error: 'Keine Berechtigung für Downloads.' });
                }
                const q = (url.searchParams.get('q') || '').toLowerCase();
                const category = Number(url.searchParams.get('category') || 0);
                const type = url.searchParams.get('type') || '';
                const ids = url.searchParams.get('ids');
                const all = ITEMS.concat(state.uploads, ids ? LINKED_ITEMS : []);
                const items = all.filter((item) => (ids ? ids.split(',').map(Number).includes(item.id)
                    : (!q || item.title.toLowerCase().includes(q)) && (!category || item.category === category) && (!type || item.type === type)));
                return json(200, { success: true, items: items, total: items.length, categories: CATEGORIES, file_types: ['pdf', 'zip'], can_manage: state.manage, property_fields: state.fields, allowed_types: ['pdf', 'zip'], max_size: '64 MB' });
            }
            if (request.method === 'POST') {
                const body = await readBody(request);
                const contentType = String(request.headers['content-type'] || '');
                if (contentType.startsWith('multipart/form-data')) {
                    const fields = multipartFields(body, contentType);
                    state.lastUpload = fields;
                    const id = 100 + state.uploads.length;
                    const fileName = fields.file && fields.file.fileName ? fields.file.fileName : 'datei.bin';
                    const item = { id: id, title: fields.title || fileName, status: 'published', access: 'public', type: fileName.split('.').pop(), version: fields.version || '1.0', size: '1 KB', count: 0, versions: [fields.version || '1.0'], category: Number(fields.category_id || 0), edit_url: '/admin/downloads?action=edit&id=' + id };
                    const keys = Object.keys(fields).map((name) => (name.match(/^properties\[([a-z0-9_]+)\]$/) || [])[1]).filter(Boolean);
                    JSON.parse(fields.new_properties || '[]').forEach((entry) => {
                        const key = String(entry.label).toLowerCase().replace(/[^a-z0-9]+/g, '_');
                        state.fields.push({ key: key, label: entry.label, type: entry.type, options: [] });
                        keys.push(key);
                    });
                    item.property_keys = keys;
                    state.uploads.push(item);
                    return json(200, { success: true, item: item, property_fields: state.fields });
                }
                const params = new URLSearchParams(body.toString('utf8'));
                if (params.get('action') === 'block_preview') {
                    const type = params.get('type');
                    const data = JSON.parse(params.get('data') || '{}');
                    state.lastPreview = { type: type, data: data };
                    if (type === 'incidents') {
                        return json(200, { success: true, html: execFileSync('php', [path.join(__dirname, 'render-partials.php'), 'incidents', JSON.stringify(data)], { encoding: 'utf8' }) });
                    }
                    if (type === 'timeline') {
                        return json(200, { success: true, html: execFileSync('php', [path.join(__dirname, 'render-partials.php'), 'timeline', JSON.stringify(data)], { encoding: 'utf8' }) });
                    }
                    return json(200, { success: true, html: type === 'download' ? renderPreview(data) : '<div class="cms-form-preview">Formular: ' + escapeAttr(data.formKey || '') + '</div>' });
                }
            }
            return json(400, { success: false, error: 'Unbekannte Aktion.' });
        }
        if (url.pathname.startsWith('/assets/')) {
            const file = path.normalize(path.join(CMS, decodeURIComponent(url.pathname)));
            if (file.startsWith(path.join(CMS, 'assets')) && fs.existsSync(file) && fs.statSync(file).isFile()) {
                response.writeHead(200, { 'Content-Type': MIME[path.extname(file)] || 'application/octet-stream' });
                fs.createReadStream(file).pipe(response);
                return;
            }
        }
        response.writeHead(404, { 'Content-Type': 'text/plain' });
        response.end('not found');
    });
}

module.exports = { create: create, LINK_FIXTURE: LINK_FIXTURE };
