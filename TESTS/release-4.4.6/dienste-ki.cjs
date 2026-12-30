/**
 * Übersetzen im Editor eigener Inhaltstypen ohne Browser: führt admin-ai-assist.js mit nachgebildetem Formular und Server aus.
 *
 *   node dienste-ki.cjs <script.js> <Fall als JSON>   {"blocks": 135, "fail": {"60": 1}, "code": "", "clicks": 1, "edit": 0, "skip": {"3": "raw"}}
 *
 * `fail`: Absatz => so viele Fehlversuche; `edit`: dieser Absatz ändert sich vor dem zweiten Klick; `skip`: Absatz => Blockart, die der Server
 * unverändert lässt. Ausgabe: JSON.
 */
'use strict';

const source = require('fs').readFileSync(process.argv[2], 'utf8');
const test = JSON.parse(process.argv[3]);
const blocks = Array.from({ length: test.blocks }, (_, i) => ({ id: 'b' + (i + 1), type: 'paragraph', data: { text: 'Absatz ' + (i + 1) } }));
const input = (value) => ({ value, dispatchEvent() {} });
const elements = { title: input('Titel'), excerpt: input('Kurz'), title_en: input(''), excerpt_en: input('') };
const asked = {};
const statuses = [];
let rendered = [];
let remaining = 0;
let sessions = 0;
let click = null;

const editors = {
    '': { save: async () => ({ blocks: JSON.parse(JSON.stringify(blocks)) }) },
    _en: { save: async () => ({ blocks: [] }), render: async (data) => { rendered = data.blocks.map((block) => block.data.text); }, clear() {} }
};
const status = { set textContent(text) { statuses.push(text); }, get textContent() { return statuses[statuses.length - 1]; } };
const group = { querySelector: (selector) => (selector.includes('status') ? status : {}) };
const button = {
    getAttribute: (name) => (name === 'data-ai-task' ? 'translate' : '_en'),
    closest: () => group,
    addEventListener: (event, handler) => { click = handler; },
    focus() {}
};
global.document = {
    querySelector: (selector) => (selector === '[data-ai-assist]'
        ? { form: { elements }, getAttribute: () => 'x' }
        : { cmsEditorInstance: selector.includes('_en') ? editors._en : editors[''] }),
    querySelectorAll: () => [button]
};
global.window = { confirm: () => true, setTimeout: (done) => setImmediate(done) };
global.Event = class {};

/** Regeln wie AiEditorJsTranslationModule::resolveChunkSession(). */
global.fetch = async (url, options) => {
    const body = options.body;
    const answer = (httpStatus, data) => ({ status: httpStatus, json: async () => data });
    const sent = JSON.parse(body.get('editor_data')).blocks;
    if (!body.get('chunk_session')) {
        const total = Math.min(Number(body.get('chunk_total')), 121);
        sessions++;
        remaining = total - 1 + Math.min(10, total);
    } else if (body.get('title') || remaining <= 0) {
        return answer(422, { success: false, error: 'Sitzung', error_code: 'chunk_session_invalid' });
    } else {
        remaining--;
    }
    const text = sent.length ? sent[0].data.text : 'Titel';
    asked[text] = (asked[text] || 0) + 1;
    const number = String(text).replace('Absatz ', '');
    if (test.fail && test.fail[number] > 0) {
        test.fail[number]--;
        return answer(422, { success: false, error: 'Störung.', error_code: test.code || '' });
    }

    const skipped = (test.skip || {})[number];

    return answer(200, {
        success: true,
        chunk: { session: 's' + sessions, remaining },
        stats: { translated_segments: skipped ? 0 : 1, skipped_block_types: skipped ? [skipped] : [] },
        warnings: skipped ? ['Keine unterstützten Textsegmente gefunden.'] : test.warn ? ['1 Textstelle(n) kamen leer zurück.'] : [],
        translation: { title: sent.length ? '' : 'Title', excerpt: '', content_data: { blocks: sent.map((block) => ({ ...block, data: { text: 'EN ' + block.data.text } })) } }
    });
};

const finished = () => new Promise((resolve) => {
    const seen = statuses.length;
    const wait = () => {
        const last = statuses[statuses.length - 1] || '';
        return statuses.length > seen && !/läuft|arbeitet/.test(last) ? resolve() : setImmediate(wait);
    };
    click();
    wait();
});

eval(source);
(async () => {
    for (let i = 0; i < (test.clicks || 1); i++) {
        if (i > 0 && test.edit) {
            blocks[test.edit - 1].data.text += ' neu';
        }
        await finished();
    }
    console.log(JSON.stringify({
        rendered: rendered.length,
        first: rendered[0] || '',
        requests: Object.values(asked).reduce((sum, count) => sum + count, 0),
        repeated: Object.keys(asked).filter((text) => asked[text] > 1).map((text) => text + ':' + asked[text]),
        sessions,
        title: elements.title_en.value,
        status: status.textContent
    }));
})();
