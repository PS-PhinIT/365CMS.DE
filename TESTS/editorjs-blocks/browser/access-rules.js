/**
 * Zugriffsregeln am Block (4.6.1, editor-access-rules.js): Blockmenü und Dialog mit der Tastatur, Schloss mit Regelname, Kopieren und
 * Einfügen, Teilen, Verbinden, Umwandeln, Rückgängig, Akkordeon, Spalten, Vorlagen, Wissensdatenbank und Editor ohne Regeln.
 *
 * Allein: node TESTS/editorjs-blocks/browser/access-rules.js; sonst ruft run.js die Prüfungen auf.
 */
'use strict';

const paragraph = (id, text, access) => Object.assign({ id, type: 'paragraph', data: { text } }, access ? { tunes: { cmsAccess: access } } : {});
const document_ = (...blocks) => encodeURIComponent(JSON.stringify({ time: 1, version: '2.31.7', blocks }));
const PRO = { rule: 3, mode: 'only' };

async function saved(page, field) {
    await page.waitForTimeout(500);
    return page.evaluate((selector) => JSON.parse(document.querySelector(selector).value || '{}').blocks || [], field || '#contentInput');
}

const access = (block) => (block && block.tunes && block.tunes.cmsAccess ? block.tunes.cmsAccess.mode + ':' + block.tunes.cmsAccess.rule : '');
const badges = (page) => page.evaluate(() => Array.from(document.querySelectorAll('#editorjs .ce-block, #kbEditor .ce-block')).map((block) => {
    const badge = block.querySelector('.cms-access-badge');
    return badge && !badge.hidden ? badge.textContent : '';
}));

async function caret(page, id, atStart) {
    await page.locator('.ce-block[data-id="' + id + '"] [contenteditable="true"]').first().click();
    await page.keyboard.press(atStart ? 'Control+Home' : 'Control+End');
}

/** Blockmenü mit der Tastatur öffnen und „Sichtbar für“ wählen. */
async function openFromMenu(page, id) {
    await caret(page, id, false);
    await page.keyboard.press('Control+/');
    await page.waitForSelector('.ce-popover--opened .ce-popover-item[data-item-name="cmsAccess"]');
    for (let step = 0; step < 40; step++) {
        await page.keyboard.press('ArrowDown');
        if (await page.evaluate(() => !!document.querySelector('.ce-popover-item--focused[data-item-name="cmsAccess"]'))) {
            break;
        }
    }
    await page.keyboard.press('Enter');
    await page.waitForSelector('dialog.cms-access-dialog[open]');
}

module.exports = async function ({ browser, base, check, shot, openLinkEditor }) {
    console.log('\n== Zugriffsregeln am Block');
    const open = async (query, holder, path) => {
        const page = await openLinkEditor(browser, base, (path || '/editor') + '?' + query, holder);
        page.on('dialog', (dialog) => dialog.accept());
        return page;
    };
    const clean = (page, label) => check(page.errors.length === 0, 'keine JavaScript-Fehler (' + label + ')' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));

    // Blockmenü, Dialog, Schloss
    let page = await open('access=1&content=' + document_(paragraph('block-a1', 'Erster Absatz'), paragraph('block-a2', 'Zweiter Absatz')));
    await openFromMenu(page, 'block-a1');
    let dialog = page.locator('dialog.cms-access-dialog');
    check(await page.evaluate(() => document.activeElement.tagName === 'SELECT'), 'der Dialog öffnet mit der Tastatur, der Fokus steht auf der Regel');
    check(await dialog.getAttribute('aria-labelledby').then((id) => page.locator('#' + id).innerText()) === 'Wer sieht diesen Block?', 'der Dialog hat einen Namen');
    check((await dialog.locator('option').allInnerTexts()).join('|') === 'Alle|Paket Pro|Presse <b>&</b>', 'zur Wahl stehen „Alle“ und die gültigen Regeln, als Text');
    check(await dialog.locator('fieldset').evaluate((node) => node.disabled), 'ohne Regel gibt es keine Wirkung zu wählen');
    await page.keyboard.press('ArrowDown');
    await dialog.locator('select').selectOption('3');
    await page.keyboard.press('Tab');
    check(await page.evaluate(() => document.activeElement.type === 'radio'), 'Tab führt zur Wirkung');
    await shot(dialog, '06-zugriff-dialog');
    await page.keyboard.press('Enter');
    await page.waitForSelector('dialog.cms-access-dialog', { state: 'detached' });
    let blocks = await saved(page);
    check(access(blocks[0]) === 'only:3' && access(blocks[1]) === '', 'die Regel steht nur am gewählten Block');
    check((await badges(page)).join('|') === 'Nur für: Paket Pro|', 'das Schloss nennt die Regel als Text');
    check(await page.evaluate(() => !!document.activeElement.closest('.ce-block[data-id="block-a1"]')), 'der Fokus kehrt zum Block zurück');
    check(await page.locator('.cms-access-live').textContent() === 'Block sichtbar für: Nur für: Paket Pro', 'die Änderung wird angesagt');
    await shot(page.locator('#editorjs'), '06-zugriff-schloss');
    await page.locator('.ce-block[data-id="block-a1"] .cms-access-badge').focus();
    await page.keyboard.press('Enter');
    await page.waitForSelector('dialog.cms-access-dialog[open]');
    check(await dialog.locator('select').inputValue() === '3' && (await saved(page)).length === 2, 'Enter auf dem Schloss öffnet den Dialog und teilt den Block nicht');
    await dialog.locator('input[value="except"]').check();
    await dialog.locator('button[type="submit"]').click();
    check(access((await saved(page))[0]) === 'except:3' && (await badges(page))[0] === 'Nicht für: Paket Pro', '„Nicht für“ gespeichert und gezeigt');
    await page.locator('.ce-block[data-id="block-a1"] .cms-access-badge').click();
    await page.keyboard.press('Escape');
    await page.waitForSelector('dialog.cms-access-dialog', { state: 'detached' });
    check(access((await saved(page))[0]) === 'except:3', 'Escape ändert nichts');
    await page.locator('.ce-block[data-id="block-a1"] .cms-access-badge').click();
    await dialog.locator('select').selectOption('');
    await dialog.locator('button[type="submit"]').click();
    blocks = await saved(page);
    check(!blocks[0].tunes || !('cmsAccess' in blocks[0].tunes), '„Alle“ entfernt die Regel ohne Rest');
    clean(page, 'Blockmenü');
    await page.close();

    // Teilen, Verbinden, Umwandeln, Rückgängig
    page = await open('access=1&content=' + document_(paragraph('block-b1', 'Offen'), paragraph('block-b2', 'Geheimer Text', PRO), paragraph('block-b3', 'Auch offen')));
    await caret(page, 'block-b2', false);
    await page.keyboard.press('Enter');
    await page.waitForTimeout(50);
    await page.keyboard.type('geht weiter');
    blocks = await saved(page);
    check(blocks.length === 4 && access(blocks[2]) === 'only:3' && blocks[2].data.text === 'geht weiter' && access(blocks[3]) === '', 'Enter in einem Block mit Regel gibt sie an den neuen Block weiter');
    await page.evaluate((id) => document.querySelector('#editorjs').cmsEditorInstance.blocks.convert(id, 'header'), 'block-b2');
    blocks = await saved(page);
    check(blocks[1].type === 'header' && access(blocks[1]) === 'only:3', 'Umwandeln behält die Regel');
    await page.locator('.ce-block[data-id="block-b3"] [contenteditable="true"]').click();
    await openFromMenu(page, 'block-b3');
    await page.locator('dialog.cms-access-dialog select').selectOption('4');
    await page.locator('dialog.cms-access-dialog button[type="submit"]').click();
    check(access((await saved(page))[3]) === 'only:4', 'Regel gesetzt');
    await page.waitForTimeout(600);
    await page.evaluate(() => document.querySelector('#editorjs').cmsEditorInstance.cmsPlugins.undo.undo());
    await page.waitForTimeout(500);
    check(access((await saved(page))[3]) === '' && (await badges(page))[3] === '', 'Rückgängig nimmt sie zurück');
    await page.evaluate(() => document.querySelector('#editorjs').cmsEditorInstance.cmsPlugins.undo.redo());
    await page.waitForTimeout(500);
    check(access((await saved(page))[3]) === 'only:4' && (await badges(page))[3] === 'Nur für: Presse <b>&</b>', 'Wiederholen setzt sie wieder; der Name steht als Text da');
    clean(page, 'Teilen und Verbinden');
    await page.close();

    // Verbinden mit der Löschtaste: Nur Listen nehmen einen Nachbarn auf.
    const list = (id, text, rule) => Object.assign({ id, type: 'list', data: { style: 'unordered', meta: {}, items: [{ content: text, meta: {}, items: [] }] } }, rule ? { tunes: { cmsAccess: rule } } : {});
    page = await open('access=1&content=' + document_(list('block-l1', 'Offen'), paragraph('block-l2', 'Geheim', PRO), paragraph('block-l3', 'Dahinter')));
    await caret(page, 'block-l2', true);
    await page.keyboard.press('Backspace');
    await page.waitForTimeout(600);
    check((await saved(page)).length === 3, 'die Löschtaste hängt keinen gesperrten Absatz an eine offene Liste');
    check((await page.locator('.cms-access-live').textContent()).includes('lassen sich nicht verbinden'), 'und sagt, warum');
    await caret(page, 'block-l1', false);
    await page.keyboard.press('Delete');
    await page.waitForTimeout(600);
    check((await saved(page)).length === 3, 'Entfernen am Blockende ebenso');
    clean(page, 'Verbinden');
    await page.close();
    page = await open('access=1&content=' + document_(list('block-m1', 'Geheim', PRO), paragraph('block-m2', 'auch geheim', PRO), paragraph('block-m3', 'offen')));
    await caret(page, 'block-m2', true);
    await page.keyboard.press('Backspace');
    await page.waitForTimeout(600);
    blocks = await saved(page);
    check(blocks.length === 2 && access(blocks[0]) === 'only:3' && JSON.stringify(blocks[0].data).includes('auch geheim'), 'mit derselben Regel lassen sie sich verbinden');
    await caret(page, 'block-m1', false);
    await page.keyboard.press('Enter');
    await page.waitForTimeout(100);
    await page.keyboard.type('zweiter Punkt');
    await page.keyboard.press('Enter');
    await page.waitForTimeout(100);
    await page.keyboard.press('Enter');
    await page.waitForTimeout(100);
    blocks = await saved(page);
    check(blocks.length === 3 && access(blocks[0]) === 'only:3' && access(blocks[1]) === 'only:3' && access(blocks[2]) === '', 'ein Absatz, der aus der Liste entsteht, behält die Regel');
    await caret(page, 'block-m1', true);
    await page.keyboard.press('Backspace');
    blocks = await saved(page);
    check(blocks.filter((block) => block.data.text !== 'offen').every((block) => access(block) === 'only:3'), 'auch wenn die Löschtaste den ersten Punkt herauslöst');
    clean(page, 'Verbinden');
    await page.close();

    // Kopieren und einfügen, auch in den englischen Editor
    page = await open('access=1&en=1&content=' + document_(paragraph('block-c1', 'Geheim', PRO), paragraph('block-c2', '')));
    await page.evaluate(() => {
        const copied = 'CMS_EDITORJS_BLOCKS_V1:' + JSON.stringify({ format: '365cms-editorjs-blocks', version: 1, blocks: [{ type: 'paragraph', data: { text: 'Kopie' }, tunes: { cmsAccess: { rule: 3, mode: 'only' } } }, { type: 'paragraph', data: { text: 'Kaputt' }, tunes: { cmsAccess: { rule: '3', mode: 'alle' } } }] });
        const field = document.querySelector('.ce-block[data-id="block-c2"] [contenteditable="true"]');
        const data = new DataTransfer();
        field.focus();
        data.setData('text/plain', copied);
        field.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
    });
    blocks = (await saved(page)).filter((block) => ['Kopie', 'Kaputt'].includes(block.data.text));
    check(access(blocks[0]) === 'only:3', 'ein eingefügter Block bringt seine Regel mit');
    check(access(blocks[1]) === 'only:0' && (await badges(page)).some((text) => text.startsWith('Regel fehlt')), 'eine unlesbare Angabe bleibt gesperrt und wird gemeldet');
    await page.click('#copyToEnglish');
    await page.waitForTimeout(1200);
    const english = await saved(page, '#contentInputEn');
    check(english.length > 0 && access(english[0]) === 'only:3', 'die Kopie nach Englisch behält die Regeln');
    clean(page, 'Kopieren');
    await page.close();

    // Akkordeon und Spalten
    const columns = { id: 'block-d3', type: 'columns', data: { cols: [{ blocks: [paragraph('inner-d1', 'In der Spalte', PRO)] }, { blocks: [] }] }, tunes: { cmsAccess: { rule: 4, mode: 'only' } } };
    page = await open('access=1&content=' + document_({ id: 'block-d1', type: 'accordion', data: { title: 'Mehr', settings: { blockCount: 1, defaultExpanded: false } }, tunes: { cmsAccess: PRO } }, paragraph('block-d2', 'Im Akkordeon'), columns));
    await page.waitForTimeout(300);
    let shown = await badges(page);
    check(shown[0].startsWith('Nur für: Paket Pro') && shown[0].includes('auch für die Blöcke in diesem Behälter'), 'das Akkordeon sagt, dass die Regel für seinen Inhalt gilt');
    check(shown[2].startsWith('Nur für: Presse') && shown[2].includes('Enthält Blöcke mit Zugriffsregel'), 'Spalten zeigen ihre Regel und die der Blöcke darin');
    blocks = await saved(page);
    await page.evaluate(() => document.querySelector('#editorjs').cmsEditorInstance.blocks.getBlockByIndex(1).dispatchChange());
    blocks = await saved(page);
    check(access(blocks[2]) === 'only:4' && access(blocks[2].data.cols[0].blocks[0]) === 'only:3', 'beide Regeln überstehen das Speichern');
    await page.locator('.ce-block[data-id="block-d3"] .cms-access-badge').click();
    await page.locator('dialog.cms-access-dialog select').selectOption('3');
    await page.locator('dialog.cms-access-dialog button[type="submit"]').click();
    blocks = await saved(page);
    check(access(blocks[2]) === 'only:3' && access(blocks[2].data.cols[0].blocks[0]) === 'only:3', 'auch ein Block ohne Werkzeug bekommt eine andere Regel');
    await shot(page.locator('#editorjs'), '06-zugriff-behaelter');
    await page.locator('.ce-block[data-id="block-d3"] .cms-access-badge').click();
    await page.locator('dialog.cms-access-dialog select').selectOption('');
    await page.locator('dialog.cms-access-dialog button[type="submit"]').click();
    blocks = await saved(page);
    check(access(blocks[2]) === '' && access(blocks[2].data.cols[0].blocks[0]) === 'only:3', 'und verliert sie, ohne dass die innere fehlt');
    clean(page, 'Behälter');
    await page.close();

    // Vorlage in normale Blöcke umwandeln
    for (const [id, rule, expected, label] of [[7, PRO, 'only:3,only:3', 'umgewandelte Vorlagen behalten die Regel ihres Blocks'], [8, PRO, 'only:3', 'mit einer anderen Regel darin bleibt die Vorlage'], [8, null, 'except:4', 'ohne eigene Regel gelten die der Vorlage']]) {
        page = await open('access=1&content=' + document_(Object.assign({ id: 'block-e1', type: 'reusableBlock', data: { id } }, rule ? { tunes: { cmsAccess: rule } } : {})));
        await page.locator('button', { hasText: 'umwandeln' }).click();
        await page.waitForTimeout(500);
        blocks = await saved(page);
        check((id === 8 && rule ? blocks[0].type === 'reusableBlock' : blocks[0].type !== 'reusableBlock') && blocks.map(access).join(',') === expected, label);
        clean(page, 'Vorlage');
        await page.close();
    }

    // Editor ohne neue Regeln, ganz ohne Regeln, mit Regel im Text ohne Angaben am Rahmen
    page = await open('access=show&content=' + document_(paragraph('block-f1', 'Mit Regel', PRO), paragraph('block-f2', 'Ohne Regel')), '#kbEditor', '/kb');
    check((await badges(page))[0] === 'Nur für: Paket Pro', 'die Wissensdatenbank zeigt eine mitgebrachte Regel');
    await caret(page, 'block-f2', false);
    await page.keyboard.press('Control+/');
    await page.waitForSelector('.ce-popover--opened .ce-popover-item[data-item-name="delete"]');
    check(await page.locator('.ce-popover-item[data-item-name="cmsAccess"]').count() === 0, 'und bietet keine neue an');
    await page.keyboard.press('Escape');
    await page.locator('.ce-block[data-id="block-f1"] .cms-access-badge').click();
    check((await page.locator('dialog.cms-access-dialog option').allInnerTexts()).join('|') === 'Alle|Paket Pro', 'entfernen geht');
    clean(page, 'Wissensdatenbank');
    await page.close();

    page = await open('content=' + document_(paragraph('block-g1', 'Text')));
    check(await page.locator('.cms-access-block, .cms-access-badge').count() === 0, 'ohne Regeln bleibt der Editor, wie er war');
    await caret(page, 'block-g1', false);
    await page.keyboard.press('Control+/');
    await page.waitForSelector('.ce-popover--opened .ce-popover-item[data-item-name="delete"]');
    check(await page.locator('.ce-popover-item[data-item-name="cmsAccess"]').count() === 0, 'auch das Blockmenü');
    await page.close();

    page = await open('content=' + document_(paragraph('block-h1', 'Text', PRO)));
    await caret(page, 'block-h1', false);
    await page.keyboard.type('!');
    check((await badges(page))[0].startsWith('Regel fehlt') && access((await saved(page))[0]) === 'only:3', 'eine Regel, die der Editor nicht kennt, bleibt und wird gemeldet');
    clean(page, 'unbekannte Regel');
    await page.close();
};

if (require.main === module) {
    (async () => {
        const harness = require('./harness-server.js');
        const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
        const server = harness.create({});
        await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
        const base = 'http://127.0.0.1:' + server.address().port;
        const browser = await chromium.launch();
        const result = [0, 0];
        const check = (condition, label) => { result[condition ? 0 : 1]++; console.log('  ' + (condition ? 'ok  ' : 'FAIL') + ' ' + label); };
        const openLinkEditor = async (_browser, _base, url, holder) => {
            const page = await browser.newPage({ viewport: { width: 1280, height: 1100 } });
            page.errors = [];
            page.on('pageerror', (error) => page.errors.push(error.message));
            await page.goto(base + url);
            await page.waitForFunction((selector) => document.querySelectorAll(selector + ' .ce-block').length > 0, holder || '#editorjs');
            await page.waitForTimeout(700);
            return page;
        };
        const shot = async (target, name) => { if (process.argv[2]) { await target.screenshot({ path: require('path').join(process.argv[2], name + '.png') }); } };
        try {
            await module.exports({ browser, base, check, shot, openLinkEditor });
        } catch (error) {
            check(false, 'Abbruch: ' + error.message);
        }
        await browser.close();
        server.close();
        console.log('\n' + result[0] + ' bestanden, ' + result[1] + ' fehlgeschlagen');
        process.exit(result[1] === 0 ? 0 : 1);
    })();
}
