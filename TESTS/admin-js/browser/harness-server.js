/**
 * Statischer Testserver für den Browser-Test der Suite `admin-js` (Audit 4.3.6, AP-436-19; ohne Datenbank).
 *
 * - /assets/*            liefert CMS/assets/* aus,
 * - /editor              Beitragseditor wie im Admin: Stylesheets (admin.css, Editor-Stylesheets aus
 *                        EditorJsAssetService, admin-post-editor.css), Editor.js-Bundles, Block-Skripte, editor-init.js,
 *                        admin-content-editor.js, Rückweg „Zurück zur Liste“ (#postBackToList), Kennzeichnung „Anzeige“
 *                        mit dem Hinweis „Beitrag als Anzeige kennzeichnen?“, den der Server-Dienst
 *                        (PostPublishChecklistService::containsSponsoredLinks, über render.php) sichtbar rendert oder nicht.
 *                        Parameter: `content` (Editor.js-JSON), `debug=1` (Schalter data-cms-debug wie bei CMS_DEBUG),
 *                        `min=1` (minifizierte Fassungen, soweit vorhanden),
 * - /icons               Admin-Kopf mit Icon-Teilmenge (AdminIconSubset::headTags()) und Seitenleiste mit den Symbolen
 *                        aus dem Parameter `options` (JSON `{"full":false,"nav":["dashboard"]}`), Bereich #dynamic,
 * - /member              Mitgliederprofil mit Editor-Feld „Biografie“ (render.php member: Stylesheets des Mitgliederbereichs
 *                        und die Ausgabe von EditorJsAssetService::render()),
 * - /exchange            System → Import/Export (admin-content-exchange.js) mit Attrappen für Batch-Runner und Toast,
 * - /exchange-api        Attrappe des Endpunkts (Start von Export/Import; `result` beantwortet der Test über page.route),
 * - /taxonomy            Kategorien-Panel (admin.js) mit Fehlerzustand `details` aus dem Parameter `details`,
 * - /taxonomy-submit     Antwort auf das Speichern im Panel: HTML-Seite mit Fehlerzustand (details aus dem Formularfeld),
 * - /bulk                Liste mit Mehrfachauswahl (render.php bulk: bulk-bar.php, admin-bulk.js),
 * - /bulk-submit         gesendete Felder der Mehrfachauswahl als JSON,
 * - /api/media           Attrappe der Mediathek (list_images) und des Bild-Uploads.
 */
'use strict';

const http = require('http');
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const ROOT = path.resolve(__dirname, '..', '..', '..');
const CMS = path.join(ROOT, 'CMS');
const MIME = { '.js': 'text/javascript', '.mjs': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.woff2': 'font/woff2', '.woff': 'font/woff', '.png': 'image/png', '.html': 'text/html' };
const PHP = process.env.CMS_TEST_PHP || 'php';

function escapeAttr(value) {
    return String(value).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

function render(mode, arg) {
    return execFileSync(PHP, [path.join(__dirname, 'render.php'), mode, arg || ''], { encoding: 'utf8' });
}

function editorJsFiles() {
    const source = fs.readFileSync(path.join(CMS, 'core/Services/EditorJs/EditorJsAssetService.php'), 'utf8');
    const match = source.match(/EDITOR_JS_FILES = \[([\s\S]*?)\];/);
    return match ? Array.from(match[1].matchAll(/'([^']+)'/g)).map((m) => m[1]) : [];
}

/** Minifizierte Fassung (x.min.js/x.min.css) verwenden, wenn `min` gesetzt ist und die Datei existiert. */
function asset(file, min) {
    if (min) {
        const minFile = file.replace(/\.(js|css)$/, '.min.$1');
        if (minFile !== file && fs.existsSync(path.join(CMS, 'assets', minFile))) {
            return '/assets/' + minFile;
        }
    }
    return '/assets/' + file;
}

function editorPage(params) {
    const min = params.get('min') === '1';
    const content = params.get('content') || '';
    const serverHint = content !== '' && render('sponsored', content).trim() === '1';
    const editorCss = render('css-urls').split('\n').map((line) => line.trim()).filter(Boolean)
        .map((url) => asset(url.replace(/^\/assets\//, '').replace(/\?.*$/, ''), min));
    const css = [asset('tabler/css/tabler.min.css', false), asset('css/admin-tabler.css', min), asset('css/admin.css', min)]
        .concat(editorCss, [asset('css/admin-post-editor.css', min)]);
    const scripts = editorJsFiles().map((file) => '/assets/editorjs/' + file)
        .concat(['js/editor-blocks/block-preview.js', 'js/editor-blocks/timeline-block.js', 'js/editor-blocks/incident-block.js',
            'js/editor-link-properties.js', 'js/editor-access-rules.js', 'js/editor-init.js', 'js/admin-content-editor.js'].map((file) => asset(file, min)));
    const editorConfig = {
        formId: 'postForm',
        mediaUploadUrl: '/api/media',
        csrfToken: 'test',
        themeTypography: {},
        editors: [{ key: 'de', holderId: 'editorjs', inputId: 'contentInput', lazy: false, plainTextareaId: 'postPlainEditorDe', plainWrapperId: 'postPlainEditorWrapDe' }]
    };
    const uiConfig = { formId: 'postForm', titleSelector: '#postEditorSaveState', backLinkId: 'postBackToList' };
    const boot = 'import { initSponsored } from ' + JSON.stringify(asset('js/post-editor/sponsored.js', min)) + ';'
        + 'window.__sponsored = initSponsored(document.getElementById("postForm"));';

    return '<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Beitrag bearbeiten (Test)</title>'
        + css.map((href) => '<link rel="stylesheet" href="' + escapeAttr(href) + '">').join('')
        + '</head><body class="layout-fluid admin-body"' + (params.get('debug') === '1' ? ' data-cms-debug="1"' : '') + '>'
        + '<div class="page-body"><div class="container-xl" style="max-width:1100px;padding:24px">'
        + '<header class="cms-editor-header"><a href="/back" class="btn" id="postBackToList">Zurück zur Liste</a>'
        + '<span id="postEditorSaveState" class="cms-editor-savestate"><span class="cms-editor-savestate__text">Entwurf</span></span>'
        + '<button type="button" class="btn" id="postPreviewButton">Vorschau</button></header>'
        + '<form id="postForm" method="post" action="#">'
        + '<input type="text" id="title" name="title" value="Testbeitrag" class="form-control mb-3">'
        + '<input type="hidden" id="contentInput" name="content" value="' + escapeAttr(content) + '">'
        + '<div class="cms-editor-plain-wrap" id="postPlainEditorWrapDe" hidden><textarea id="postPlainEditorDe" disabled></textarea></div>'
        + '<div class="editorjs-wrap" id="editorjs_wrap" data-editor-state="loading"><div id="editorjs" class="editorjs-holder"></div></div>'
        + '<p class="cms-editor-checklist__advice" id="postSponsoredLinkHint" role="status" data-sponsored-link-hint' + (serverHint ? '' : ' hidden') + '>'
        + 'Beitrag als Anzeige kennzeichnen? <button type="button" class="btn btn-link btn-sm p-0" data-sponsored-jump>Zur Kennzeichnung</button></p>'
        + '<details class="cms-editor-panel"><summary>Kennzeichnung</summary>'
        + '<fieldset id="postSponsoredGroup" data-sponsored-group><label class="form-check">'
        + '<input type="checkbox" class="form-check-input" id="sponsoredEnabled" name="sponsored_enabled" value="1"> Gesponserter Beitrag (Anzeige)</label>'
        + '<div id="sponsoredDetails" data-sponsored-details hidden><select id="sponsoredLabel"><option value="anzeige">Anzeige</option>'
        + '<option value="gesponsert">Gesponsert</option></select><div data-sponsored-warning hidden>Hinweis</div></div>'
        + '</fieldset></details>'
        + '</form>'
        + '<input type="hidden" id="contentEditorUiConfig" value="' + escapeAttr(JSON.stringify(uiConfig)) + '">'
        + '<input type="hidden" id="contentEditorEditorJsConfig" value="' + escapeAttr(JSON.stringify(editorConfig)) + '">'
        + '</div></div>'
        + scripts.map((src) => '<script src="' + escapeAttr(src) + '" defer></script>').join('\n')
        + '<script type="module">' + boot + '</script>'
        + '</body></html>';
}

function exchangePage(params) {
    const min = params.get('min') === '1';
    const config = {
        endpoint: '/exchange-api',
        token: 'csrf',
        importToken: 'import-token',
        labels: { error: 'Der Vorgang ist fehlgeschlagen.', exportDone: 'Export fertig.', download: 'Herunterladen', importDone: 'Import fertig.' },
        typeLabels: { posts: 'Beiträge' }
    };
    const stubs = 'window.__toasts = [];'
        + 'window.cmsToast = function (type, message) { window.__toasts.push([type, String(message)]); };'
        + 'window.cmsBatchRunner = { create: function (options) { return { start: function (id, job) {'
        + ' window.setTimeout(function () { options.onDone(job); }, 20); } }; } };';

    return '<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Import/Export (Test)</title></head><body>'
        + '<div id="content-exchange-root" data-content-exchange="' + escapeAttr(JSON.stringify(config)) + '">'
        + '<form data-exchange-export><button type="submit" data-exchange-export-start>Export starten</button>'
        + '<div data-exchange-export-progress hidden></div><div data-exchange-export-result hidden></div></form>'
        + '<form data-exchange-import><input type="hidden" name="source" value="x"><button type="submit" data-exchange-import-start>Import starten</button>'
        + '<div data-exchange-import-progress hidden></div><div data-exchange-import-result hidden></div></form>'
        + '</div><script>' + stubs + '</script>'
        + '<script src="' + escapeAttr(asset('js/admin-content-exchange.js', min)) + '"></script></body></html>';
}

function taxonomyState(details) {
    return { open: true, mode: 'create', values: {}, formError: { message: 'Speichern fehlgeschlagen.', details: details } };
}

function taxonomyPage(params) {
    const min = params.get('min') === '1';
    const details = params.has('details') ? [params.get('details')] : [];
    const state = details.length > 0 ? taxonomyState(details) : { open: false, mode: 'create', values: {} };

    return '<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Kategorien (Test)</title></head><body>'
        + '<button type="button" data-taxonomy-open>Neue Kategorie</button>'
        + '<div class="page-body" data-taxonomy-panel-root data-taxonomy-list-url="/admin/post-categories"></div>'
        + '<div class="taxonomy-slide-backdrop" data-taxonomy-backdrop></div>'
        + '<aside class="taxonomy-slide-panel" data-taxonomy-panel aria-hidden="true">'
        + '<form method="post" action="/taxonomy-submit" data-taxonomy-form novalidate>'
        + '<h3 data-taxonomy-title>Neue Kategorie anlegen</h3>'
        + '<button type="button" data-taxonomy-close aria-label="Schließen">×</button>'
        + '<div class="alert alert-danger taxonomy-form-error d-none" data-taxonomy-form-error role="alert"></div>'
        + '<input type="text" name="cat_name" value="Neu" data-taxonomy-field="cat_name" data-taxonomy-name>'
        + '<div class="d-none" data-taxonomy-error-for="cat_name"></div>'
        + '<input type="text" name="cat_slug" value="" data-taxonomy-field="cat_slug" data-taxonomy-slug>'
        + '<input type="hidden" name="details" value="">'
        + '<button type="button" data-taxonomy-cancel>Abbrechen</button><button type="submit" data-taxonomy-submit>Anlegen</button>'
        + '</form><div hidden data-taxonomy-panel-state="' + escapeAttr(JSON.stringify(state)) + '"></div></aside>'
        + '<script src="' + escapeAttr(asset('js/admin.js', min)) + '"></script></body></html>';
}

function readBody(request) {
    return new Promise((resolve) => {
        const chunks = [];
        request.on('data', (chunk) => chunks.push(chunk));
        request.on('end', () => resolve(Buffer.concat(chunks)));
    });
}

function multipartValue(buffer, name) {
    const text = buffer.toString('utf8');
    const marker = 'name="' + name + '"';
    const at = text.indexOf(marker);
    if (at === -1) {
        return '';
    }
    const start = text.indexOf('\r\n\r\n', at) + 4;
    const end = text.indexOf('\r\n--', start);
    return text.slice(start, end);
}

function create() {
    return http.createServer(async (request, response) => {
        const url = new URL(request.url, 'http://127.0.0.1');
        const html = (body) => {
            response.writeHead(200, { 'Content-Type': 'text/html; charset=UTF-8' });
            response.end(body);
        };
        const json = (status, payload) => {
            response.writeHead(status, { 'Content-Type': 'application/json; charset=UTF-8' });
            response.end(JSON.stringify(payload));
        };

        try {
            if (url.pathname === '/editor') {
                return html(editorPage(url.searchParams));
            }
            if (url.pathname === '/icons') {
                // Kopf und Seitenleiste aus PHP; mit `min=1` das minifizierte Rückfall-Skript.
                const page = render('icons', url.searchParams.get('options') || '{}');
                return html(page.replace('/assets/js/admin-icons.js', asset('js/admin-icons.js', url.searchParams.get('min') === '1')));
            }
            if (url.pathname === '/member') {
                return html(render('member', url.searchParams.get('content') || ''));
            }
            if (url.pathname === '/exchange') {
                return html(exchangePage(url.searchParams));
            }
            if (url.pathname === '/exchange-api') {
                const body = await readBody(request);
                const action = multipartValue(body, 'action');
                if (action === 'start_export' || action === 'start_import') {
                    return json(200, { success: true, job: { id: 'job-' + action } });
                }
                return json(400, { success: false, error: 'Unbekannte Aktion.' });
            }
            if (url.pathname === '/bulk') {
                return html(render('bulk', url.searchParams.get('liste') || '').replace('/assets/js/admin-bulk.js', asset('js/admin-bulk.js', url.searchParams.get('min') === '1')));
            }
            if (url.pathname === '/bulk-submit') {
                return json(200, Array.from(new URLSearchParams((await readBody(request)).toString('utf8'))));
            }
            if (url.pathname === '/taxonomy') {
                return html(taxonomyPage(url.searchParams));
            }
            if (url.pathname === '/taxonomy-submit') {
                const body = await readBody(request);
                const details = multipartValue(body, 'details');
                return html('<!doctype html><html><body><div hidden data-taxonomy-panel-state="'
                    + escapeAttr(JSON.stringify(taxonomyState([details]))) + '"></div></body></html>');
            }
            if (url.pathname === '/api/media') {
                const action = url.searchParams.get('action') || '';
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
                response.writeHead(200, { 'Content-Type': 'image/svg+xml' });
                response.end('<svg xmlns="http://www.w3.org/2000/svg" width="80" height="45"><rect width="80" height="45" fill="#2563eb"/></svg>');
                return;
            }
            if (url.pathname === '/admin/post-editor-api') {
                return json(200, { success: true, token: 'tok', html: '<div class="cms-preview">Vorschau</div>' });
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
        } catch (error) {
            response.writeHead(500, { 'Content-Type': 'text/plain' });
            response.end(String(error && error.stack ? error.stack : error));
        }
    });
}

module.exports = { create: create };
