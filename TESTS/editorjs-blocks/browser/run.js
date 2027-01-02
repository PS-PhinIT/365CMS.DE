/**
 * Browser-Test (Playwright/Chromium, ohne Datenbank): Core-Blöcke „Download“ und „Formular“ im Beitrags- und
 * Seiteneditor – Blockauswahl, Einfügen, Auswahl-Tab mit Filtern, Upload-Tab mit Kategorie und Eigenschaften,
 * vier Templates; Link-Eigenschaften (4.3.5): Hover, Tastatur, Touch, Auswahl-Leiste, KB-Editor, rel in allen
 * Textblöcken nach Speichern und Neuladen, Linkbeziehung für Button und Link-Karte; Kennungen der Blöcke und Spalten ohne Werkzeug (4.5.1).
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis:
 *   node TESTS/editorjs-blocks/browser/run.js [Verzeichnis für Screenshots]
 * Playwright wird über NODE_PATH oder PLAYWRIGHT_MODULE (Pfad zum Paket) gefunden. Exit-Code 0 = alles grün.
 * Nicht Teil von `php TESTS/run-all.php` (braucht Node und Chromium).
 */
'use strict';

const fs = require('fs');
const os = require('os');
const path = require('path');
const harness = require('./harness-server.js');
const accessRules = require('./access-rules.js');

function loadPlaywright() {
    const candidates = [process.env.PLAYWRIGHT_MODULE, 'playwright', '/opt/node-tools/node_modules/playwright'].filter(Boolean);
    for (const candidate of candidates) {
        try {
            return require(candidate);
        } catch (error) {
            // nächster Kandidat
        }
    }
    console.error('Playwright nicht gefunden (NODE_PATH oder PLAYWRIGHT_MODULE setzen).');
    process.exit(2);
}

const { chromium } = loadPlaywright();
const screens = process.argv[2] ? path.resolve(process.argv[2]) : '';
let failed = 0;
let passed = 0;

function check(condition, label) {
    if (condition) {
        passed++;
        console.log('  ok   ' + label);
    } else {
        failed++;
        console.log('  FAIL ' + label);
    }
}

async function shot(target, name) {
    if (screens) {
        fs.mkdirSync(screens, { recursive: true });
        await target.screenshot({ path: path.join(screens, name + '.png') });
    }
}

async function openEditor(browser, base, query) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 1100 }, deviceScaleFactor: 2 });
    page.errors = [];
    page.on('pageerror', (error) => { page.errors.push(error.message); if (process.env.DEBUG_ERRORS) { console.log('  [pageerror nach ' + passed + ' Prüfungen] ' + error.stack); } });
    await page.goto(base + '/editor?' + query);
    await page.waitForSelector('#editorjs .codex-editor', { timeout: 20000 });
    await page.waitForSelector('#editorjs_wrap .cms-editor-commandbar', { timeout: 20000 });
    return page;
}

async function blockChoices(page) {
    return page.evaluate(() => ({
        panel: Array.from(document.querySelectorAll('.cms-editor-inserter-panel [data-block]')).map((b) => b.dataset.block),
        quick: Array.from(document.querySelectorAll('.cms-editor-toolbar-grouped [data-block]')).map((b) => b.dataset.block),
        registered: (window.CMS_EDITORJS_BLOCKS || []).map((b) => b.name)
    }));
}

// Die Blockauswahl bleibt nach dem Einfügen offen und überdeckt den Editor.
async function closeInserter(page) {
    if (await page.locator('.cms-editor-inserter-panel').isVisible()) {
        await page.click('.cms-editor-commandbar [data-role="inserter"]');
    }
}

// Klick nach mittigem Einrollen: oben überdeckt sonst die klebende Werkzeugleiste des Editors das Element.
async function tap(locator) {
    await locator.evaluate((node) => node.scrollIntoView({ block: 'center' }));
    await locator.click();
}

// Auswahlfeld über die sichtbare Beschriftung; der zugängliche Name enthält zusätzlich den gewählten Wert.
function fieldSelect(scope, text) {
    return scope.locator('label', { has: scope.page().locator('.cms-inc-editor__label', { hasText: new RegExp('^' + text + '$') }) }).locator('select').first();
}

async function savedBlocks(page) {
    await page.waitForTimeout(400);
    return page.evaluate(() => {
        const input = document.querySelector('#contentInput, #editorContent');
        try {
            return JSON.parse(input.value || '{}').blocks || [];
        } catch (error) {
            return [];
        }
    });
}

// Editor mit Beispiel-Links öffnen (Harness /editor?…&content=… bzw. /kb); fremde Hosts werden lokal beantwortet.
async function openLinkEditor(browser, base, url, holder, initScript) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 1100 } });
    page.errors = [];
    page.on('pageerror', (error) => page.errors.push(error.message));
    await page.route('https://partner.example/**', (route) => route.fulfill({ status: 204, body: '' }));
    if (initScript) {
        await page.addInitScript(initScript);
    }
    await page.goto(base + url);
    await page.waitForSelector((holder || '#editorjs') + ' .codex-editor', { timeout: 20000 });
    await page.waitForFunction((selector) => document.querySelectorAll(selector + ' .ce-block').length > 0, holder || '#editorjs');
    await page.waitForTimeout(700);
    return page;
}

(async () => {
    const state = {};
    const server = harness.create(state);
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const base = 'http://127.0.0.1:' + server.address().port;
    const browser = await chromium.launch();
    // Eigenes Verzeichnis mit zufälligem Namen (0700) statt einer vorhersagbaren Datei im gemeinsamen Temp-Verzeichnis.
    const uploadDir = fs.mkdtempSync(path.join(os.tmpdir(), 'cms-dl-block-'));
    const upload = path.join(uploadDir, 'cms-dl-block-test.pdf');
    fs.writeFileSync(upload, '%PDF-1.4 test');

    try {
        for (const type of ['post', 'page']) {
            console.log('\n== Editor: ' + (type === 'post' ? 'Beitrag' : 'Seite'));
            const page = await openEditor(browser, base, 'type=' + type);
            const choices = await blockChoices(page);
            check(choices.registered.includes('download') && choices.registered.includes('form'), 'Tool-Skripte haben sich angemeldet');
            check(choices.panel.includes('download') && choices.panel.includes('form'), '„+ Block hinzufügen“ enthält Download und Formular');
            check(choices.quick.includes('download'), 'Schnellleiste enthält Download');

            // Natives „+“-Menü von Editor.js
            await page.click('#editorjs .codex-editor__redactor');
            await page.click('#editorjs .ce-toolbar__plus', { force: true });
            await page.waitForSelector('.ce-popover--opened .ce-popover-item', { state: 'attached' });
            const native = await page.evaluate(() => Array.from(document.querySelectorAll('.ce-popover--opened .ce-popover-item')).map((i) => i.dataset.itemName));
            check(native.includes('download') && native.includes('form'), 'Editor.js-Toolbox enthält download und form');
            await page.keyboard.press('Escape');

            // Blockauswahl öffnen und Download einfügen
            await page.click('.cms-editor-commandbar [data-role="inserter"]');
            await page.waitForSelector('.cms-editor-inserter-panel:not([hidden]) [data-block="download"]');
            if (type === 'post') {
                await shot(page, '01-blockauswahl-beitrag');
            } else {
                await shot(page, '01-blockauswahl-seite');
            }
            await page.click('.cms-editor-inserter-panel [data-block="download"]');
            await closeInserter(page);
            await page.waitForSelector('.cms-editorjs-tool--download .cms-dl-block__results li');
            check(true, 'Download-Block eingefügt, Trefferliste geladen');
            const block = page.locator('.cms-editorjs-tool--download').first();

            // Auswahl-Tab: Suche, Kategorie, Dateityp
            const rows = () => block.locator('.cms-dl-block__results li').count();
            check(await rows() === 3, 'alle drei Beispiel-Downloads gelistet');
            await block.locator('select[aria-label="Kategorie"]').selectOption('5');
            await page.waitForFunction(() => document.querySelectorAll('.cms-dl-block__results li').length === 1);
            check((await block.locator('.cms-dl-block__results li').first().textContent()).includes('Installationspaket'), 'Kategorie-Filter wirkt');
            await block.locator('select[aria-label="Kategorie"]').selectOption('');
            await block.locator('select[aria-label="Dateityp"]').selectOption('pdf');
            await page.waitForFunction(() => document.querySelectorAll('.cms-dl-block__results li').length === 2);
            check(true, 'Dateityp-Filter wirkt');
            await block.locator('select[aria-label="Dateityp"]').selectOption('');
            await block.locator('input[type="search"]').fill('handbuch');
            await page.waitForFunction(() => document.querySelectorAll('.cms-dl-block__results li').length === 1);
            check(true, 'Suche wirkt');
            await block.locator('.cms-dl-block__results input').first().check();
            await page.waitForSelector('.cms-editorjs-download-block__preview .cms-dl--card');
            check(true, 'Auswahl rendert die Server-Vorschau (Karte)');
            if (type === 'post') {
                await shot(page, '02-auswahl-tab');
            }

            // Vier Templates
            const templates = await block.locator('select[aria-label="Template"] option').evaluateAll((options) => options.map((o) => o.value));
            check(JSON.stringify(templates) === JSON.stringify(['compact', 'card', 'featured', 'button']), 'vier Templates wählbar: ' + templates.join(', '));
            for (const template of ['compact', 'featured', 'button']) {
                await block.locator('select[aria-label="Template"]').selectOption(template);
                await page.waitForSelector('.cms-editorjs-download-block__preview .cms-dl--' + template);
                check(true, 'Vorschau im Template ' + template);
                if (type === 'post') {
                    await shot(block, '04-vorschau-im-editor-' + template);
                }
            }
            let blocks = await savedBlocks(page);
            let saved = blocks.find((b) => b.type === 'download');
            check(!!saved && saved.data.template === 'button' && JSON.stringify(saved.data.downloadIds) === '[11]', 'gespeicherte Blockdaten: Template button, Download 11');

            // Upload-Tab mit Kategorie und Eigenschaften
            await block.locator('button[role="tab"]', { hasText: 'Hochladen' }).click();
            const pane = block.locator('.cms-dl-block__pane').nth(1);
            await pane.locator('input[type="file"]').setInputFiles(upload);
            await pane.getByLabel('Titel').fill('Testdatei');
            await pane.getByLabel('Kurzbeschreibung').fill('Kurz beschrieben.');
            const categories = await pane.getByLabel('Kategorie').locator('option').allTextContents();
            check(categories.join('|') === 'Ohne Kategorie|Handbücher|Software', 'Kategorie-Auswahl im Upload: ' + categories.join(', '));
            await pane.getByLabel('Kategorie').selectOption('3');
            check(await pane.locator('.cms-dl-block__props .cms-dl-block__field').count() === 4, 'vier vorhandene Eigenschaftsfelder angeboten');
            await pane.getByLabel('Plattform').selectOption('Linux');
            await pane.getByLabel('Sprache').fill('Deutsch');
            await pane.locator('button', { hasText: 'Neue Eigenschaft' }).click();
            await pane.getByLabel('Bezeichnung').fill('Lizenznummer');
            await pane.getByLabel('Wert').fill('AB-123');
            if (type === 'post') {
                await shot(page, '03-upload-tab-kategorie-eigenschaften');
            }
            await pane.locator('button', { hasText: 'Hochladen und einfügen' }).click();
            await page.waitForFunction(() => /wurde angelegt/.test(document.querySelector('.cms-editorjs-tool--download').textContent));
            const sent = state.lastUpload || {};
            check(sent.title === 'Testdatei' && sent.summary === 'Kurz beschrieben.' && sent.category_id === '3', 'Upload sendet Titel, Kurzbeschreibung, Kategorie');
            check(sent['properties[plattform]'] === 'Linux' && sent['properties[sprache]'] === 'Deutsch' && sent['properties[geprueft]'] === undefined, 'Upload sendet nur ausgefüllte Eigenschaften');
            check(sent.new_properties === JSON.stringify([{ label: 'Lizenznummer', type: 'text', value: 'AB-123' }]), 'Upload sendet die neue Eigenschaft');
            check(!!sent.csrf_token && !!sent.file && sent.file.fileName === 'cms-dl-block-test.pdf', 'Upload sendet Datei und CSRF-Token');
            blocks = await savedBlocks(page);
            saved = blocks.find((b) => b.type === 'download');
            check(!!saved && saved.data.downloadIds[0] >= 100 && JSON.stringify(saved.data.options.showProperties) === '["plattform","sprache","lizenznummer"]', 'hochgeladener Download ist ausgewählt, Eigenschaften werden angezeigt');

            // Formular-Block
            await page.click('.cms-editor-commandbar [data-role="inserter"]');
            await page.click('.cms-editor-inserter-panel [data-block="form"]');
            await page.waitForSelector('.cms-editorjs-tool--form, [class*="form-block"]');
            check(true, 'Formular-Block eingefügt');
            // Bekannt und unabhängig von diesen Blöcken (tritt z. B. auch mit „Abstand“ auf): Editor.js ermittelt den
            // aktuellen Block über die DOM-Position; die „+“-Schaltflächen zwischen den Blöcken verschieben sie.
            const errors = page.errors.filter((message) => !/updateCurrentInput/.test(message));
            check(errors.length === 0, 'keine JavaScript-Fehler der Blöcke' + (errors.length ? ': ' + errors.join(' | ') : ''));
            await page.close();
        }

        console.log('\n== Sonderfälle');
        let page = await openEditor(browser, base, 'type=post&manage=0');
        await page.click('.cms-editor-commandbar [data-role="inserter"]');
        await page.click('.cms-editor-inserter-panel [data-block="download"]');
        await closeInserter(page);
        await page.waitForSelector('.cms-editorjs-tool--download .cms-dl-block__results li');
        await page.locator('.cms-editorjs-tool--download button[role="tab"]', { hasText: 'Hochladen' }).click();
        check(!(await page.locator('.cms-editorjs-tool--download button', { hasText: 'Neue Eigenschaft' }).isVisible()), 'ohne „Downloads verwalten“ kein Anlegen neuer Eigenschaften');
        await page.close();

        // 4.5.3: Ein früher gewählter Stand eines Downloads aus GitHub folgt dem heutigen; ein Release bleibt fest.
        const standBlock = (id, ids, version) => ({ id: id, type: 'download', data: { downloadIds: ids, version: version, template: 'card', options: {} } });
        page = await openEditor(browser, base, 'type=post&content=' + encodeURIComponent(JSON.stringify({ blocks: [standBlock('st1', [21], '2027-01-01'), standBlock('st2', [21], '1.0'), standBlock('st3', [11], '2026-01-01')] })));
        const standLabels = () => Array.from(document.querySelectorAll('.cms-editorjs-tool--download select[aria-label="Version"]')).map((select) => select.selectedOptions[0].textContent);
        await page.waitForFunction(() => /Folgt dem Stand/.test((document.querySelector('.cms-editorjs-tool--download select[aria-label="Version"]') || { textContent: '' }).textContent), null, { timeout: 5000 }).catch(() => {});
        const shown = (await page.evaluate(standLabels)).join('|');
        check(shown === 'Folgt dem Stand bei GitHub, gewählt war 2027-01-01|Fest: Version 1.0|Fest: Version 2026-01-01', 'Version im Block: früherer Stand folgt GitHub, Release und eigene Version bleiben fest (' + shown + ')');
        const standVersions = (await savedBlocks(page)).map((b) => b.data.version).join('|');
        check(standVersions === '2027-01-01|1.0|2026-01-01', 'die gespeicherte Auswahl bleibt unverändert');
        await page.close();

        page = await openEditor(browser, base, 'type=post&blocks=0');
        const without = await blockChoices(page);
        check(!without.panel.includes('download') && !without.panel.includes('form'), 'ohne Tool-Skripte bietet die Blockauswahl Download/Formular nicht an');
        await page.close();

        console.log('\n== Zeitleiste im Editor');
        page = await openEditor(browser, base, 'type=post');
        const timelineChoices = await blockChoices(page);
        check(timelineChoices.registered.includes('timeline') && timelineChoices.panel.includes('timeline'), 'Zeitleiste angemeldet und in der Blockauswahl');
        await page.click('.cms-editor-commandbar [data-role="inserter"]');
        await page.click('.cms-editor-inserter-panel [data-block="timeline"]');
        await closeInserter(page);
        await page.waitForSelector('.cms-tl-editor .cms-tl-editor__entry');
        const tl = page.locator('.cms-tl-editor').first();
        check(await tl.locator('.cms-tl-editor__entry').count() === 1, 'neuer Block startet mit einem Eintrag');
        const first = tl.locator('.cms-tl-editor__entry').first();
        await first.getByLabel('Jahr').fill('2019');
        await first.getByLabel('Monat').selectOption('3');
        await first.getByLabel('Titel').fill('Gründung');
        await first.getByLabel('Titel').press('Enter');
        // focus() statt click(): die klebende Werkzeugleiste des Editors kann das Feld im Testfenster überdecken.
        await first.locator('.cms-tl-editor__text').focus();
        await page.keyboard.type('Erste Zeile');
        await page.keyboard.press('Enter');
        await page.keyboard.type('Zweite Zeile');
        await tap(first.locator('label', { hasText: 'Bild' }).first());
        await tap(first.locator('button', { hasText: 'Aus Mediathek' }));
        await page.waitForSelector('.cms-editorjs-media-picker__item');
        await tap(page.locator('.cms-editorjs-media-picker__item').nth(1));
        // Einzelauswahl: der Klick übernimmt das Bild und schließt die Mediathek.
        await page.waitForSelector('.cms-tl-editor__media-preview img');
        await tl.locator('select').nth(0).selectOption('left');
        await tap(first.getByLabel('Als Ausblick (Zukunft) anzeigen'));
        check(/März 2019\+/.test(await first.locator('.cms-tl-editor__entry-summary').innerText()) && await first.evaluate((n) => n.classList.contains('is-outlook')), 'Ausblick im Editor: „März 2019+“ und markiert');
        if (screens) {
            await first.screenshot({ path: path.join(screens, '12-zeitleiste-editor-ausblick.png') });
        }
        let blocks = await savedBlocks(page);
        let timeline = blocks.find((b) => b.type === 'timeline');
        const savedItem = timeline && timeline.data.items[0];
        check(!!savedItem && savedItem.year === '2019' && savedItem.month === 3 && savedItem.title === 'Gründung', 'Jahr, Monat und Titel gespeichert');
        check(!!savedItem && /Erste Zeile<br>Zweite Zeile/.test(savedItem.text), 'Enter im Text erzeugt einen Zeilenumbruch: ' + (savedItem && savedItem.text));
        check(!!savedItem && savedItem.media.type === 'image' && savedItem.media.url === '/uploads/demo-2.svg' && savedItem.media.alt === 'Beispielbild 2', 'Bild aus der Mediathek mit Alternativtext');
        check(!!savedItem && savedItem.outlook === true && savedItem.highlight === false, 'Ausblick gespeichert');
        check(timeline.data.layout === 'left' && blocks.filter((b) => b.type !== 'timeline' && b.type !== 'paragraph').length === 0, 'Layout gespeichert, Enter legt keinen neuen Block an');
        if (screens) {
            await tl.screenshot({ path: path.join(screens, '06-zeitleiste-editor.png') });
        }

        for (let i = 1; i < 25; i++) {
            await tap(tl.locator('.cms-tl-editor__add'));
        }
        check(await tl.locator('.cms-tl-editor__entry').count() === 25, '25 Einträge möglich');
        check(await tl.locator('.cms-tl-editor__add').isDisabled() && /25 \/ 25/.test(await tl.locator('.cms-tl-editor__count').textContent()), 'danach ist „Eintrag hinzufügen“ gesperrt');
        await tl.locator('.cms-tl-editor__entry').nth(24).getByLabel('Jahr').fill('1990');
        await tap(tl.locator('button', { hasText: 'Nach Datum sortieren' }));
        blocks = await savedBlocks(page);
        timeline = blocks.find((b) => b.type === 'timeline');
        check(timeline.data.items.length === 25 && timeline.data.items[0].year === '1990' && timeline.data.items[1].title === 'Gründung', 'Sortierung nach Datum');
        page.once('dialog', (dialog) => dialog.accept());
        await tap(tl.locator('.cms-tl-editor__entry').nth(1).locator('button[aria-label="Eintrag löschen"]'));
        check(await tl.locator('.cms-tl-editor__entry').count() === 24 && !(await tl.locator('.cms-tl-editor__add').isDisabled()), 'Löschen gibt wieder Platz frei');

        await tap(tl.locator('.cms-tl-editor__preview-toggle'));
        await page.waitForSelector('.cms-tl-editor__preview .cms-timeline.cms-timeline--left');
        check(state.lastPreview && state.lastPreview.type === 'timeline', 'Vorschau rendert über den Server-Renderer');
        const timelineErrors = page.errors.filter((message) => !/updateCurrentInput/.test(message));
        check(timelineErrors.length === 0, 'keine JavaScript-Fehler der Zeitleiste' + (timelineErrors.length ? ': ' + timelineErrors.join(' | ') : ''));
        await page.close();

        console.log('\n== Zeitleiste im Frontend');
        page = await browser.newPage({ viewport: { width: 1200, height: 900 }, deviceScaleFactor: 2 });
        page.errors = [];
        page.on('pageerror', (error) => page.errors.push(error.message));
        await page.goto(base + '/timeline');
        await page.waitForSelector('.cms-timeline.is-enhanced');
        check(await page.locator('.cms-timeline').count() === 6, 'sechs Layouts gerendert');
        const horizontal = page.locator('.cms-timeline--horizontal');
        check(await horizontal.locator('[role="tab"]').count() === 6 && await horizontal.locator('.cms-timeline__item:not([hidden])').count() === 1, 'horizontal: Zeitachse mit Tabs, ein Eintrag sichtbar');
        await horizontal.scrollIntoViewIfNeeded();
        await horizontal.locator('[role="tab"]').nth(2).hover();
        await page.waitForFunction(() => document.querySelectorAll('.cms-timeline--horizontal [role="tab"]')[2].getAttribute('aria-selected') === 'true');
        check(true, 'Überfahren mit der Maus wählt den Eintrag');
        await horizontal.locator('[role="tab"]').nth(2).focus();
        await page.keyboard.press('ArrowRight');
        check(await horizontal.locator('[role="tab"]').nth(3).getAttribute('aria-selected') === 'true', 'Pfeiltaste wechselt den Eintrag');
        const alternating = page.locator('.cms-timeline--alternating');
        await alternating.locator('.cms-timeline__item').nth(2).scrollIntoViewIfNeeded();
        await alternating.locator('.cms-timeline__item').nth(2).locator('.cms-timeline__card').hover();
        await page.waitForTimeout(500);
        const dimmed = await alternating.locator('.cms-timeline__item').nth(1).evaluate((node) => parseFloat(getComputedStyle(node).opacity));
        check(dimmed < 0.9, 'Spotlight: übrige Einträge treten beim Überfahren zurück');
        if (screens) {
            await alternating.screenshot({ path: path.join(screens, '07-zeitleiste-hover.png') });
            await horizontal.screenshot({ path: path.join(screens, '08-zeitleiste-horizontal.png') });
        }
        const outlookItem = alternating.locator('.cms-timeline__item--outlook');
        check(await outlookItem.count() === 1 && (await outlookItem.locator('.cms-timeline__date').innerText()).trim() === '2028+', 'Ausblick zeigt „2028+“');
        check((await outlookItem.locator('.cms-timeline__badge--outlook').textContent()).trim() === 'Ausblick', 'Ausblick-Badge im Frontend');
        check(await outlookItem.locator('.cms-timeline__card').evaluate((n) => getComputedStyle(n).borderTopStyle) === 'dashed', 'Ausblick-Karte gestrichelt abgesetzt');
        check(await horizontal.locator('[role="tab"].is-outlook').count() === 1, 'horizontal: Ausblick-Tab markiert');
        if (screens) {
            await outlookItem.scrollIntoViewIfNeeded();
            await page.waitForTimeout(700);
            await alternating.screenshot({ path: path.join(screens, '09-zeitleiste-ausblick.png') });
            await horizontal.locator('[role="tab"].is-outlook').click();
            await page.waitForTimeout(400);
            await horizontal.screenshot({ path: path.join(screens, '10-zeitleiste-ausblick-horizontal.png') });
            const leftTl = page.locator('.cms-timeline--left');
            await leftTl.locator('.cms-timeline__item--outlook').scrollIntoViewIfNeeded();
            await page.waitForTimeout(700);
            await leftTl.locator('.cms-timeline__item--outlook').screenshot({ path: path.join(screens, '11-zeitleiste-ausblick-links.png') });
        }
        // Weitere Designs: Kompakt, Kacheln, Großformat
        const compact = page.locator('.cms-timeline--compact');
        const compactBoxes = await compact.locator('.cms-timeline__item').nth(1).evaluate((node) => {
            const date = node.querySelector('.cms-timeline__date').getBoundingClientRect();
            const card = node.querySelector('.cms-timeline__card').getBoundingClientRect();
            return { dateRight: date.right, cardLeft: card.left, sameRow: Math.abs(date.top - card.top) < 20 };
        });
        check(compactBoxes.dateRight < compactBoxes.cardLeft && compactBoxes.sameRow, 'Kompakt: Datum in eigener Spalte links neben dem Eintrag');
        const cards = page.locator('.cms-timeline--cards');
        const cardTops = await cards.locator('.cms-timeline__item').evaluateAll((nodes) => nodes.map((n) => Math.round(n.getBoundingClientRect().top)));
        check(cardTops[0] === cardTops[1] && cardTops[1] === cardTops[2], 'Kacheln: Einträge im Raster nebeneinander');
        const counterContent = await cards.locator('.cms-timeline__date').first().evaluate((n) => getComputedStyle(n, '::after').content.replace(/\s/g, ''));
        check(counterContent.indexOf('counter(cms-timeline,decimal-leading-zero)') === 0, 'Kacheln: laufende Nummer im Datumskopf');
        const story = page.locator('.cms-timeline--story');
        const storyLayout = await story.locator('.cms-timeline__item--has-media').evaluateAll((nodes) => nodes.map((node) => {
            const media = node.querySelector('.cms-timeline__media').getBoundingClientRect();
            const date = node.querySelector('.cms-timeline__date').getBoundingClientRect();
            const heading = node.querySelector('.cms-timeline__heading').getBoundingClientRect();
            return { mediaLeft: media.left < date.left, aligned: Math.abs(date.left - heading.left) < 2, end: node.classList.contains('cms-timeline__item--end') };
        }));
        check(storyLayout.every((row) => row.aligned), 'Großformat: Jahreszahl bündig mit dem Text');
        check(storyLayout.some((row) => row.mediaLeft && !row.end) && storyLayout.some((row) => !row.mediaLeft && row.end), 'Großformat: Bild wechselt die Seite');
        if (screens) {
            for (const layout of ['compact', 'cards', 'story']) {
                await page.evaluate((name) => document.querySelectorAll('.cms-timeline--' + name + ' .cms-timeline__item').forEach((n) => n.classList.add('is-visible')), layout);
                await page.waitForTimeout(700);
                await page.locator('.cms-timeline--' + layout).screenshot({ path: path.join(screens, '13-zeitleiste-' + layout + '.png') });
            }
        }
        check(page.errors.length === 0, 'keine JavaScript-Fehler im Frontend');
        await page.close();

        console.log('\n== Vorfallsanzeige im Editor');
        page = await openEditor(browser, base, 'type=page');
        const incidentChoices = await blockChoices(page);
        check(incidentChoices.registered.includes('incidents') && incidentChoices.panel.includes('incidents'), 'Vorfallsanzeige angemeldet und in der Blockauswahl');
        await page.click('.cms-editor-commandbar [data-role="inserter"]');
        await page.click('.cms-editor-inserter-panel [data-block="incidents"]');
        await closeInserter(page);
        await page.waitForSelector('.cms-inc-editor .cms-inc-editor__entry');
        const inc = page.locator('.cms-inc-editor').first();
        check(await inc.locator('.cms-inc-editor__entry').count() === 1, 'neuer Block startet mit einem Vorfall');
        const incident = inc.locator('.cms-inc-editor__entry').first();
        await inc.getByLabel('Anbieter / Hersteller (optional)').fill('Microsoft 365');
        await incident.getByLabel('Name des Vorfalls').fill('Exchange Online: Zustellung verzögert');
        await incident.getByLabel('Name des Vorfalls').press('Enter');
        await fieldSelect(incident, 'Art').selectOption('vulnerability');
        await fieldSelect(incident, 'Schweregrad').selectOption('critical');
        await fieldSelect(incident, 'Status').selectOption('identified');
        await fieldSelect(incident, 'Betrieb').selectOption('onprem');
        await incident.getByLabel('Beginn (von)', { exact: true }).fill('2026-12-13');
        await incident.getByLabel('Beginn (von) – Uhrzeit').fill('08:30');
        await incident.getByLabel('Ende (bis)', { exact: true }).fill('2026-12-13');
        await incident.getByLabel('Ende (bis) – Uhrzeit').fill('11:45');
        await incident.getByLabel('Betroffene Dienste').fill('Exchange Online, Outlook');
        await incident.locator('.cms-inc-editor__text').first().focus();
        await page.keyboard.type('Erste Zeile');
        await page.keyboard.press('Enter');
        await page.keyboard.type('Zweite Zeile');
        await incident.getByLabel('Behörde (optional)').fill('BSI');
        await incident.getByLabel('CVE-Kennungen').fill('cve-2026-12345, CVE-26-1');
        check(/CVE-26-1/.test(await incident.locator('.cms-inc-editor__hint[role="status"]').innerText()), 'ungültige CVE-Kennung wird gemeldet');
        await incident.getByLabel('CVSS-Basiswert (0–10)').fill('9,8');
        await tap(incident.getByLabel('Wird aktiv ausgenutzt'));
        await tap(incident.locator('button', { hasText: '+ Meldung hinzufügen' }));
        await incident.locator('.cms-inc-editor__subitem .cms-inc-editor__text').first().focus();
        await page.keyboard.type('Ursache gefunden');
        await tap(incident.locator('button', { hasText: '+ Link hinzufügen' }));
        await incident.getByLabel('Bezeichnung').fill('Statusseite');
        await incident.getByLabel('URL', { exact: true }).fill('https://status.example.org');
        let incBlocks = await savedBlocks(page);
        let incidentsBlock = incBlocks.find((b) => b.type === 'incidents');
        const savedIncident = incidentsBlock && incidentsBlock.data.items[0];
        check(!!savedIncident && savedIncident.title === 'Exchange Online: Zustellung verzögert' && incidentsBlock.data.provider === 'Microsoft 365', 'Name und Anbieter gespeichert');
        check(!!savedIncident && savedIncident.type === 'vulnerability' && savedIncident.severity === 'critical' && savedIncident.status === 'identified' && savedIncident.environment === 'onprem', 'Art, Schweregrad, Status und Betrieb gespeichert');
        check(!!savedIncident && savedIncident.start === '2026-12-13T08:30' && savedIncident.end === '2026-12-13T11:45', 'Beginn und Ende mit Uhrzeit gespeichert: ' + (savedIncident && savedIncident.start + ' / ' + savedIncident.end));
        check(!!savedIncident && savedIncident.services.join('|') === 'Exchange Online|Outlook' && /Erste Zeile<br>Zweite Zeile/.test(savedIncident.impact), 'Dienste als Liste, Auswirkung mit Zeilenumbruch');
        check(!!savedIncident && savedIncident.cves.join('|') === 'CVE-2026-12345' && savedIncident.cvss === '9.8' && savedIncident.exploited === true && savedIncident.authority === 'BSI', 'CVE (nur gültige), CVSS, Ausnutzung und Behörde gespeichert');
        check(!!savedIncident && savedIncident.updates.length === 1 && savedIncident.updates[0].text === 'Ursache gefunden' && savedIncident.links[0].url === 'https://status.example.org', 'Verlauf und Link gespeichert');
        check(incBlocks.filter((b) => b.type !== 'incidents' && b.type !== 'paragraph').length === 0, 'Enter legt keinen neuen Block an');
        if (screens) {
            await inc.screenshot({ path: path.join(screens, '14-vorfallsanzeige-editor.png') });
        }
        await tap(inc.locator('.cms-inc-editor__add'));
        await inc.locator('.cms-inc-editor__entry').nth(1).getByLabel('Name des Vorfalls').fill('Älter');
        await inc.locator('.cms-inc-editor__entry').nth(1).getByLabel('Beginn (von)', { exact: true }).fill('2026-01-05');
        await tap(inc.locator('button', { hasText: 'Nach Beginn sortieren' }));
        incBlocks = await savedBlocks(page);
        incidentsBlock = incBlocks.find((b) => b.type === 'incidents');
        check(incidentsBlock.data.items.length === 2 && incidentsBlock.data.items[0].title === 'Exchange Online: Zustellung verzögert' && incidentsBlock.data.items[1].title === 'Älter', 'Sortierung: neueste zuerst');
        await tap(inc.locator('.cms-inc-editor__preview-toggle'));
        await page.waitForSelector('.cms-inc-editor__preview .cms-incidents.is-enhanced');
        check(state.lastPreview && state.lastPreview.type === 'incidents', 'Vorschau rendert über den Server-Renderer');
        check(await inc.locator('.cms-inc-editor__preview .cms-incidents__filter').count() === 1, 'Vorschau zeigt den Filter');
        const incidentErrors = page.errors.filter((message) => !/updateCurrentInput/.test(message));
        check(incidentErrors.length === 0, 'keine JavaScript-Fehler der Vorfallsanzeige' + (incidentErrors.length ? ': ' + incidentErrors.join(' | ') : ''));
        await page.close();

        // Audit 4.2 AP-16.3 INFO-6: Enter in der Bildunterschrift eines Embeds (Kernfehler in Editor.js 2.31.7, umgangen in editor-init.js).
        console.log('\n== Embed-Bildunterschrift: Enter');
        const embedBlocks = (p) => p.evaluate(() => Array.from(document.querySelectorAll('#editorjs .ce-block')).map((node) => {
            const caption = node.querySelector('.embed-tool__caption');
            if (caption) {
                return 'embed:' + caption.textContent;
            }
            const editable = node.querySelector('[contenteditable="true"]');
            return 'p:' + (editable ? editable.textContent : '');
        }));
        const freshEmbed = async () => {
            const p = await openEditor(browser, base, 'type=post');
            // Ohne Netz: der eingebettete Rahmen bekommt eine leere Seite.
            await p.route(/youtube(-nocookie)?\.com/, (route) => route.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><title>Embed</title>' }));
            await p.click('#editorjs .codex-editor__redactor');
            await p.locator('#editorjs .cms-editorjs-paragraph, #editorjs .ce-paragraph').first().click();
            await p.evaluate(() => {
                const data = new DataTransfer();
                data.setData('text/plain', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ');
                document.activeElement.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
            });
            await p.waitForSelector('#editorjs .embed-tool__caption', { timeout: 10000 });
            await p.waitForTimeout(300);
            p.errors = [];
            return p;
        };
        page = await freshEmbed();
        await page.locator('.embed-tool__caption').first().click();
        await page.keyboard.press('Enter');
        await page.waitForTimeout(400);
        let embedState = await embedBlocks(page);
        check(page.errors.length === 0, 'leere Bildunterschrift + Enter: kein JavaScript-Fehler' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
        check(JSON.stringify(embedState) === JSON.stringify(['embed:', 'p:']), 'leere Bildunterschrift + Enter: genau ein leerer Absatz hinter dem Embed: ' + JSON.stringify(embedState));
        await page.keyboard.type('Weiter');
        embedState = await embedBlocks(page);
        check(embedState[1] === 'p:Weiter', 'Schreibmarke steht im neuen Absatz: ' + JSON.stringify(embedState));
        await page.close();

        page = await freshEmbed();
        await page.locator('.embed-tool__caption').first().click();
        await page.keyboard.type('Bildunterschrift');
        for (let i = 0; i < 10; i++) {
            await page.keyboard.press('ArrowLeft');
        }
        await page.keyboard.press('Enter');
        await page.waitForTimeout(400);
        embedState = await embedBlocks(page);
        check(page.errors.length === 0 && JSON.stringify(embedState) === JSON.stringify(['embed:Bildunterschrift', 'p:']), 'Enter mitten in der Bildunterschrift teilt sie nicht: ' + JSON.stringify(embedState) + (page.errors.length ? ' ' + page.errors.join(' | ') : ''));
        await page.locator('.embed-tool__caption').first().click();
        await page.keyboard.press('End');
        await page.keyboard.press('Shift+Home');
        await page.keyboard.press('Enter');
        await page.waitForTimeout(400);
        embedState = await embedBlocks(page);
        check(page.errors.length === 0 && embedState[0] === 'embed:Bildunterschrift', 'markierte Bildunterschrift + Enter: Text bleibt erhalten: ' + JSON.stringify(embedState));
        const savedEmbed = (await savedBlocks(page)).find((b) => b.type === 'embed');
        check(!!savedEmbed && savedEmbed.data.caption === 'Bildunterschrift', 'gespeicherte Bildunterschrift vollständig');
        await page.close();

        page = await freshEmbed();
        await page.locator('.embed-tool__caption').first().click();
        await page.keyboard.type('Bild');
        await page.keyboard.press('Shift+Enter');
        await page.waitForTimeout(400);
        embedState = await embedBlocks(page);
        check(page.errors.length === 0 && embedState.length === 1 && embedState[0].startsWith('embed:Bild'), 'Shift+Enter bleibt beim Editor (kein neuer Block, kein Fehler): ' + JSON.stringify(embedState));
        await page.close();

        // Audit 4.2 AP-15 (CodeQL js/xss): eingefügtes HTML wird in einem inerten Dokument geparst, Handler fremder Bilder laufen nicht.
        console.log('\n== Einfügen von HTML: inert geparst');
        page = await openEditor(browser, base, 'type=post');
        await page.click('#editorjs .codex-editor__redactor');
        await page.locator('#editorjs .cms-editorjs-paragraph, #editorjs .ce-paragraph').first().click();
        await page.evaluate(() => {
            const data = new DataTransfer();
            data.setData('text/html', '<h2>Eingefügter Titel</h2><p>Absatz <b>fett</b></p><img src="/cms-paste-probe.png" onerror="window.__cmsPasteProbe = (window.__cmsPasteProbe || 0) + 1">');
            data.setData('text/plain', 'Eingefügter Titel Absatz fett');
            document.activeElement.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
        });
        await page.waitForTimeout(1200);
        const pasted = await savedBlocks(page);
        check(pasted.some((b) => b.type === 'header' && /Eingefügter Titel/.test(b.data.text || '')) && pasted.some((b) => b.type === 'paragraph' && /Absatz/.test(b.data.text || '')), 'Überschrift, Absatz und Bild aus dem eingefügten HTML: ' + JSON.stringify(pasted.map((b) => b.type)));
        check(await page.evaluate(() => window.__cmsPasteProbe === undefined), 'onerror des eingefügten Bildes läuft beim Umwandeln nicht (der Bildblock übernimmt nur die Adresse)');
        await page.close();

        console.log('\n== Vorfallsanzeige im Frontend');
        page = await browser.newPage({ viewport: { width: 1200, height: 900 }, deviceScaleFactor: 2 });
        page.errors = [];
        page.on('pageerror', (error) => page.errors.push(error.message));
        await page.goto(base + '/incidents');
        await page.waitForSelector('.cms-incidents.is-enhanced');
        check(await page.locator('.cms-incidents').count() === 3, 'drei Layouts gerendert');
        const incTimeline = page.locator('.cms-incidents--timeline');
        check(await incTimeline.locator('.cms-incidents__item').count() === 4 && /4 Vorfälle/.test(await incTimeline.locator('.cms-incidents__count').innerText()), 'vier Vorfälle, Zähler');
        const filterSeverity = incTimeline.locator('.cms-incidents__filter select').first();
        await filterSeverity.selectOption('critical');
        check(await incTimeline.locator('.cms-incidents__item:not([hidden])').count() === 1 && /1 von 4/.test(await incTimeline.locator('.cms-incidents__count').innerText()), 'Filter Schweregrad „Kritisch“: ein Vorfall');
        check(await incTimeline.locator('.cms-incidents__item[hidden]').first().evaluate((n) => getComputedStyle(n).display) === 'none', 'gefilterte Vorfälle ausgeblendet');
        await incTimeline.locator('.cms-incidents__filter-reset').click();
        await incTimeline.getByLabel('Nur offene Vorfälle').check();
        check(await incTimeline.locator('.cms-incidents__item:not([hidden])').count() === 1, 'nur offene Vorfälle: einer');
        await incTimeline.locator('.cms-incidents__filter-reset').click();
        check(await incTimeline.locator('.cms-incidents__item:not([hidden])').count() === 4, 'Filter zurückgesetzt');
        const markerColor = await incTimeline.locator('.cms-incidents__item--severity-critical .cms-incidents__dot').evaluate((n) => getComputedStyle(n).backgroundColor);
        check(markerColor === 'rgb(185, 28, 28)', 'Marker in der Farbe des Schweregrads: ' + markerColor);
        const cardsTops = await page.locator('.cms-incidents--cards .cms-incidents__item').evaluateAll((nodes) => nodes.map((n) => Math.round(n.getBoundingClientRect().top)));
        check(cardsTops[0] === cardsTops[1], 'Kacheln: Vorfälle im Raster nebeneinander');
        await incTimeline.locator('.cms-incidents__updates-summary').first().click();
        check(await incTimeline.locator('.cms-incidents__updates[open] .cms-incidents__update').count() === 2, 'Verlauf aufklappbar');
        if (screens) {
            for (const layout of ['timeline', 'compact', 'cards']) {
                await page.locator('.cms-incidents--' + layout).screenshot({ path: path.join(screens, '15-vorfallsanzeige-' + layout + '.png') });
            }
        }
        check(page.errors.length === 0, 'keine JavaScript-Fehler im Frontend der Vorfallsanzeige' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
        await page.close();

        // ---------------------------------------------------------------------------------------------------------
        // Link-Eigenschaften (4.3.5, L-03 … L-08, Q-02): Panel für URL, Ziel und Beziehung (rel)
        // ---------------------------------------------------------------------------------------------------------
        console.log('\n== Link-Eigenschaften: Maus (Beitrag)');
        page = await openLinkEditor(browser, base, '/editor?type=post&content=links');
        const panel = page.locator('.cms-link-props');
        const partner = page.locator('#editorjs a', { hasText: 'Partnerlink' });
        check(await page.evaluate(() => typeof window.CmsEditorLinkProperties === 'object' && typeof window.CmsLinkInlineTool === 'function' && typeof window.Hyperlink === 'undefined'), 'Modul geladen, Plugin „hyperlink“ nicht mehr im Bundle');
        await partner.hover();
        await page.waitForTimeout(120);
        check(!(await panel.isVisible()), 'kurzes Überfahren öffnet noch nicht (Verzögerung)');
        await page.waitForTimeout(400);
        check(await panel.isVisible(), 'Hover über einen Link öffnet das Panel');
        check(await panel.getAttribute('role') === 'dialog' && await panel.getAttribute('aria-modal') === 'false' && /Link-Eigenschaften/.test(await panel.locator('#' + (await panel.getAttribute('aria-labelledby'))).textContent()), 'Panel: role=dialog, aria-modal=false, Name „Link-Eigenschaften“');
        check(await page.evaluate(() => !document.querySelector('.cms-link-props').contains(document.activeElement)), 'Hover nimmt keinen Fokus');
        check(await panel.locator('.cms-link-props__url').inputValue() === 'https://partner.example/p' && await panel.locator('.cms-link-props__blank').isChecked(), 'URL und „In neuem Tab öffnen“ aus dem Link übernommen');
        check((await panel.locator('.cms-link-props__scope').textContent()) === 'Externer Link', 'Anzeige „Externer Link“');
        await page.mouse.move(5, 5);
        await page.waitForTimeout(450);
        check(!(await panel.isVisible()), 'Panel schließt, wenn der Zeiger Link und Panel verlässt');
        await partner.hover();
        await page.waitForTimeout(450);
        await panel.hover();
        await page.waitForTimeout(450);
        check(await panel.isVisible(), 'Panel bleibt offen, solange der Zeiger darüber ist');
        await page.keyboard.press('Escape');
        check(!(await panel.isVisible()), 'Escape schließt das Panel ohne Zeigerbewegung');
        await page.mouse.move(5, 5);
        await page.waitForTimeout(450);
        // Schreiben in einem anderen Block, Zeiger ruht auf einem Link: Escape schließt das Hover-Panel, der Cursor bleibt.
        const writing = page.locator('#editorjs .ce-block').last().locator('[contenteditable="true"]');
        await writing.evaluate((node) => {
            const range = document.createRange();
            node.focus();
            range.setStart(node.firstChild, 3);
            range.collapse(true);
            window.getSelection().removeAllRanges();
            window.getSelection().addRange(range);
        });
        await partner.hover();
        await page.waitForTimeout(450);
        check(await panel.isVisible() && await page.evaluate(() => document.activeElement.isContentEditable), 'Hover-Panel offen, Fokus bleibt im schreibenden Block');
        await page.keyboard.press('Escape');
        const caret = await writing.evaluate((node) => {
            const selection = window.getSelection();
            return { inBlock: node.contains(selection.anchorNode), offset: selection.anchorOffset, focused: document.activeElement === node, collapsed: selection.isCollapsed };
        });
        check(!(await panel.isVisible()) && caret.inBlock && caret.offset === 3 && caret.collapsed && caret.focused, 'Escape schließt das Hover-Panel, der Cursor bleibt im schreibenden Block (springt nicht an den Link)');
        await writing.evaluate((node) => { node.blur(); window.getSelection().removeAllRanges(); });
        await page.mouse.move(5, 5);
        await page.waitForTimeout(450);
        await partner.hover();
        await page.waitForTimeout(450);
        await panel.locator('[data-preset="sponsored"]').click();
        check(await panel.locator('[data-rel-token="sponsored"]').isChecked() && !(await panel.locator('[data-rel-token="nofollow"]').isChecked()), 'Schnellwahl „Bezahlt / Werbung“ setzt sponsored');
        check(await panel.locator('[data-rel-token="noopener"]').isChecked() && await panel.locator('[data-rel-token="noopener"]').isDisabled(), 'bei neuem Tab ist noopener gesetzt und gesperrt');
        await panel.locator('.cms-link-props__apply').click();
        check(await partner.getAttribute('rel') === 'sponsored noopener noreferrer' && await partner.getAttribute('target') === '_blank', 'Übernehmen: rel="sponsored noopener noreferrer", target="_blank"');
        let linkBlocks = await savedBlocks(page);
        check(/rel=\"sponsored noopener noreferrer\"/.test(linkBlocks[0].data.text), 'sponsored steht im gespeicherten JSON (Absatz)');
        await page.keyboard.press('Control+z');
        await page.waitForTimeout(900);
        check(await page.locator('#editorjs a', { hasText: 'Partnerlink' }).getAttribute('rel') === 'noopener noreferrer', 'Strg+Z nimmt die Änderung als eigenen Schritt zurück (Undo)');
        await page.keyboard.press('Control+Shift+z');
        await page.waitForTimeout(900);
        await page.mouse.move(5, 5);
        const intern = page.locator('#editorjs a', { hasText: /^intern$/ });
        await intern.hover();
        await page.waitForTimeout(450);
        check((await panel.locator('.cms-link-props__scope').textContent()) === 'Interner Link' && !(await panel.locator('.cms-link-props__blank').isChecked()), 'interner Link: Anzeige „Interner Link“, gleicher Tab');
        await panel.locator('[data-rel-token="nofollow"]').check();
        check(/interne Verlinkung/.test(await panel.locator('.cms-link-props__notice').textContent()), 'Warnhinweis bei nofollow an einem internen Link (erlaubt)');
        await panel.locator('.cms-link-props__url').fill('javascript:alert(1)');
        check(await panel.locator('.cms-link-props__url').getAttribute('aria-invalid') === 'true' && await panel.locator('.cms-link-props__apply').isDisabled(), 'ungültige URL: aria-invalid, Übernehmen gesperrt');
        await panel.locator('.cms-link-props__url').fill('/intern');
        await panel.locator('.cms-link-props__remove').click();
        check(!(await page.locator('#editorjs a', { hasText: /^intern$/ }).count()) && /und intern\./.test(await page.locator('#editorjs .ce-block').first().innerText()), 'Link entfernen: <a> aufgelöst, Text bleibt');
        check(await page.evaluate(() => document.activeElement !== document.body && !!document.activeElement.closest('#editorjs')), 'nach dem Entfernen liegt der Fokus wieder im Editor');
        linkBlocks = await savedBlocks(page);
        check(!/href=\"\/intern\"/.test(linkBlocks[0].data.text), 'entfernter Link fehlt im gespeicherten JSON');
        check(page.errors.length === 0, 'keine JavaScript-Fehler (Maus)' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
        await page.close();

        console.log('\n== Link-Eigenschaften: Tastatur, alle Textblöcke, Neuladen (Seite)');
        page = await openLinkEditor(browser, base, '/editor?type=page&content=links');
        const kPanel = page.locator('.cms-link-props');
        const cases = [['paragraph', 'Partnerlink'], ['header', 'Link'], ['list', 'Listenlink'], ['table', 'Tabellenlink'], ['quote', 'Zitatlink'], ['mediaText', 'Medienlink']];
        let hintChecked = false;
        for (const [type, text] of cases) {
            const anchorLink = page.locator('#editorjs a', { hasText: new RegExp('^' + text + '$') }).first();
            await anchorLink.evaluate((node) => node.scrollIntoView({ block: 'center' }));
            if (!hintChecked) {
                await anchorLink.click();
            } else {
                // Cursor per Tastatur-Fokus in den Link setzen (der Hinweis des vorigen Links kann die Zeile verdecken).
                await anchorLink.evaluate((node) => {
                    const editable = node.closest('[contenteditable="true"]');
                    const range = document.createRange();
                    editable.focus();
                    range.setStart(node.firstChild, 2);
                    range.collapse(true);
                    window.getSelection().removeAllRanges();
                    window.getSelection().addRange(range);
                });
            }
            await page.waitForTimeout(150);
            if (!hintChecked) {
                hintChecked = true;
                const hint = page.locator('.cms-link-props-hint');
                check(await hint.isVisible() && /Strg\+K|Cmd\+K/.test(await hint.innerText()), 'Cursor im Link: Hinweis „Link-Eigenschaften (Strg+K)“');
                check(/Link-Eigenschaften mit (Strg|Cmd)\+K/.test(await page.locator('.cms-link-props-live').textContent()) && await page.locator('.cms-link-props-live').getAttribute('aria-live') === 'polite', 'Ansage über aria-live="polite"');
                check(await page.evaluate(() => document.activeElement.isContentEditable), 'der Hinweis nimmt keinen Fokus');
                await page.keyboard.press('Escape');
                check(await hint.isHidden() && await page.evaluate(() => document.activeElement.isContentEditable), 'Escape blendet den Hinweis aus, Fokus bleibt im Text');
            }
            await page.keyboard.press('Control+k');
            await page.waitForTimeout(100);
            const focusOk = await page.evaluate(() => document.activeElement && document.activeElement.classList.contains('cms-link-props__url'));
            if (type === 'paragraph') {
                check(await kPanel.isVisible() && focusOk, 'Strg+K öffnet das Panel, Fokus im URL-Feld');
                await page.keyboard.press('Shift+Tab');
                check(await page.evaluate(() => document.activeElement.classList.contains('cms-link-props__close')), 'Shift+Tab vom URL-Feld führt zu „Schließen“ (erstes Element)');
                await page.keyboard.press('Shift+Tab');
                check(await page.evaluate(() => document.activeElement.classList.contains('cms-link-props__open')), 'Shift+Tab vom ersten Element springt zum letzten Element im Panel');
                await page.keyboard.press('Tab');
                check(await page.evaluate(() => document.activeElement.classList.contains('cms-link-props__close')), 'Tab vom letzten Element springt zurück zum ersten');
                await page.keyboard.press('Escape');
                const back = await page.evaluate(() => {
                    const selection = window.getSelection();
                    const node = selection.anchorNode && (selection.anchorNode.nodeType === 1 ? selection.anchorNode : selection.anchorNode.parentElement);
                    return { hidden: document.querySelector('.cms-link-props').hidden, inLink: !!(node && node.closest('a')), editable: document.activeElement.isContentEditable };
                });
                check(back.hidden && back.inLink && back.editable, 'Escape schließt, Cursor und Fokus wieder am Link');
                await page.keyboard.press('Control+k');
            } else {
                check(await kPanel.isVisible() && focusOk, type + ': Strg+K öffnet das Panel');
            }
            await kPanel.locator('[data-rel-token="nofollow"]').check();
            await kPanel.locator('[data-rel-token="sponsored"]').check();
            await kPanel.locator('.cms-link-props__url').press('Enter');
            check(!(await kPanel.isVisible()) && await page.evaluate(() => document.activeElement !== document.body), type + ': Enter übernimmt, Fokus zurück im Editor');
        }
        const before = await page.evaluate(() => document.activeElement.isContentEditable);
        const plain = page.locator('#editorjs .ce-block').last().locator('[contenteditable="true"]');
        await plain.click();
        const prevented = await page.evaluate(() => {
            const event = new KeyboardEvent('keydown', { key: 'k', ctrlKey: true, bubbles: true, cancelable: true });
            document.activeElement.dispatchEvent(event);
            return event.defaultPrevented;
        });
        check(before && !prevented && !(await kPanel.isVisible()), 'Strg+K ohne Link und ohne Auswahl bleibt unberührt');
        linkBlocks = await savedBlocks(page);
        const relOf = (blocks, type) => {
            const block = blocks.find((b) => b.type === type);
            const match = block ? JSON.stringify(block.data).match(/<a [^>]*rel=\\"([^"\\]*)\\"/) : null;
            return match ? match[1] : '';
        };
        for (const [type] of cases) {
            check(/\bnofollow\b/.test(relOf(linkBlocks, type)) && /\bsponsored\b/.test(relOf(linkBlocks, type)), type + ': rel mit nofollow und sponsored gespeichert (' + relOf(linkBlocks, type) + ')');
        }
        check(page.errors.length === 0, 'keine JavaScript-Fehler (Tastatur)' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
        const savedJson = await page.evaluate(() => document.querySelector('#editorContent').value);
        await page.close();
        page = await openLinkEditor(browser, base, '/editor?type=page&content=' + encodeURIComponent(savedJson));
        const reloaded = await page.evaluate(() => Array.from(document.querySelectorAll('#editorjs a')).map((a) => a.getAttribute('rel') || ''));
        check(reloaded.length >= 6 && reloaded.filter((rel) => /nofollow/.test(rel) && /sponsored/.test(rel)).length === 6, 'nach dem Neuladen tragen alle sechs Links weiter nofollow und sponsored');
        await page.locator('#editorjs .ce-block').last().locator('[contenteditable="true"]').click();
        await page.keyboard.type(' ');
        linkBlocks = await savedBlocks(page);
        check(cases.every(([type]) => /sponsored/.test(relOf(linkBlocks, type))), 'erneutes Speichern behält rel in allen Blöcken');
        await page.close();

        console.log('\n== Link-Eigenschaften: Auswahl-Leiste (Beitrag)');
        page = await openLinkEditor(browser, base, '/editor?type=post&content=links');
        const sPanel = page.locator('.cms-link-props');
        const target = page.locator('#editorjs .ce-block').last().locator('[contenteditable="true"]');
        await target.click();
        await target.evaluate((node) => {
            const range = document.createRange();
            range.setStart(node.firstChild, 0);
            range.setEnd(node.firstChild, 10);
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
        });
        await target.dispatchEvent('mouseup');
        await page.waitForSelector('.cms-editor-selection-bubble:not([hidden])');
        let prompted = false;
        page.once('dialog', (dialog) => { prompted = true; dialog.dismiss(); });
        await page.locator('.cms-editor-selection-bubble button[aria-label="Link setzen"]').click();
        check(await sPanel.isVisible() && !prompted, 'Knopf „Link“ der Auswahl-Leiste öffnet das Panel statt window.prompt');
        check(/Ohne Link:/.test(await sPanel.locator('.cms-link-props__text').textContent()) && await sPanel.locator('.cms-link-props__remove').isHidden(), 'Panel zeigt die Auswahl, ohne „Link entfernen“');
        check(!(await sPanel.locator('[data-rel-token="nofollow"]').isChecked()) && await sPanel.locator('[data-preset="follow"]').getAttribute('aria-pressed') === 'true', 'neuer Link: „Folgen“ vorausgewählt (4.5.0)');
        await sPanel.locator('.cms-link-props__url').fill('example.org/angebot');
        await sPanel.locator('[data-preset="ugc"]').click();
        await sPanel.locator('.cms-link-props__blank').uncheck();
        await sPanel.locator('.cms-link-props__title-input').fill('Angebot');
        await sPanel.locator('.cms-link-props__apply').click();
        const created = await target.innerHTML();
        check(created.includes('<a href="https://example.org/angebot" title="Angebot" target="_self" rel="ugc">Ohne Link:</a>'), 'neuer Link mit https://, Titel, target="_self", rel="ugc": ' + created);
        linkBlocks = await savedBlocks(page);
        check(/rel=\\"ugc\\"/.test(JSON.stringify(linkBlocks[linkBlocks.length - 1].data)), 'neuer Link mit ugc gespeichert');
        // 4.5.0: ohne weitere Auswahl folgen Suchmaschinen dem Link; vorhandene Links behalten ihren Wert.
        const linkLastText = async (preset, url) => {
            await target.evaluate((node) => {
                const range = document.createRange();
                node.focus();
                range.setStart(node.lastChild, node.lastChild.length - 5);
                range.setEnd(node.lastChild, node.lastChild.length - 1);
                window.getSelection().removeAllRanges();
                window.getSelection().addRange(range);
            });
            await page.keyboard.press('Control+k');
            await sPanel.locator('.cms-link-props__url').fill(url);
            if (preset) {
                await sPanel.locator('[data-preset="' + preset + '"]').click();
            }
            await sPanel.locator('.cms-link-props__apply').click();
            const rel = await target.locator('a[href="' + url + '"]').getAttribute('rel');
            await target.locator('a[href="' + url + '"]').evaluate((node) => { node.replaceWith(node.textContent); });
            await target.evaluate((node) => node.normalize());
            return rel;
        };
        check(await linkLastText('', 'https://example.org/std') === 'noopener noreferrer', 'neuer Link ohne Auswahl: rel="noopener noreferrer"');
        check(await linkLastText('nofollow', 'https://example.org/nicht') === 'nofollow noopener noreferrer', '„Nicht folgen“: neuer Link mit nofollow');
        await page.locator('#editorjs a', { hasText: 'Partnerlink' }).click();
        await page.keyboard.press('Control+k');
        check(!(await sPanel.locator('[data-rel-token="nofollow"]').isChecked()), 'vorhandener Link ohne nofollow: keine Vorauswahl');
        await page.keyboard.press('Escape');
        check(page.errors.length === 0, 'keine JavaScript-Fehler (Auswahl-Leiste)' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
        await page.close();

        console.log('\n== Link-Eigenschaften: Touch');
        const touch = await browser.newContext({ viewport: { width: 820, height: 1000 }, hasTouch: true });
        page = await touch.newPage();
        page.errors = [];
        page.on('pageerror', (error) => page.errors.push(error.message));
        await page.route('https://partner.example/**', (route) => route.fulfill({ status: 204, body: '' }));
        await page.goto(base + '/editor?type=post&content=links');
        await page.waitForSelector('#editorjs .codex-editor');
        await page.waitForTimeout(800);
        await page.locator('#editorjs a', { hasText: 'Partnerlink' }).tap();
        await page.waitForTimeout(250);
        const hintBox = await page.locator('.cms-link-props-hint__button').boundingBox();
        check(!!hintBox && hintBox.width >= 44 && hintBox.height >= 44, 'Tippen auf einen Link zeigt den Knopf „Link-Eigenschaften“ (≥ 44 × 44 px)');
        check(!(await page.locator('.cms-link-props').isVisible()), 'Tippen allein öffnet das Panel nicht (Linktext bleibt bearbeitbar)');
        await page.waitForTimeout(600);
        check(!(await page.locator('.cms-link-props').isVisible()) && await page.locator('.cms-link-props-hint__button').isVisible(), 'auch nach der Hover-Verzögerung öffnet ein Tippen kein Panel (nur der Knopf ist sichtbar)');
        await page.locator('#editorjs a', { hasText: /^intern$/ }).tap();
        await page.waitForTimeout(600);
        check(!(await page.locator('.cms-link-props').isVisible()), 'Tippen auf einen zweiten Link öffnet ebenfalls kein Panel');
        // Mobile Browser: Touch-Zeigerereignisse, danach nachgebildetes mouseover, :hover bleibt am Link (hier über den
        // ruhenden Mauszeiger nachgestellt). Der Hover-Weg darf dabei kein Panel öffnen.
        const tapped = page.locator('#editorjs a', { hasText: 'Partnerlink' });
        await tapped.hover();
        await tapped.evaluate((node) => {
            const init = { bubbles: true, cancelable: true, composed: true, pointerType: 'touch', isPrimary: true, pointerId: 7 };
            node.dispatchEvent(new PointerEvent('pointerover', init));
            node.dispatchEvent(new PointerEvent('pointerdown', init));
            node.dispatchEvent(new MouseEvent('mouseover', { bubbles: true, cancelable: true, composed: true }));
        });
        await page.waitForTimeout(600);
        check(!(await page.locator('.cms-link-props').isVisible()), 'nachgebildetes mouseover nach Touch-Eingabe (:hover bleibt) öffnet kein Hover-Panel');
        await page.mouse.move(2, 2);
        await tapped.hover();
        await page.waitForTimeout(600);
        check(await page.locator('.cms-link-props').isVisible(), 'eine echte Mausbewegung danach öffnet das Hover-Panel wieder (Geräte mit Touch und Maus)');
        await page.keyboard.press('Escape');
        await page.mouse.move(2, 2);
        await page.waitForTimeout(450);
        await page.locator('#editorjs a', { hasText: 'Partnerlink' }).tap();
        await page.waitForTimeout(250);
        await page.locator('.cms-link-props-hint__button').tap();
        check(await page.locator('.cms-link-props').isVisible() && await page.evaluate(() => document.activeElement.classList.contains('cms-link-props__url')), 'Tippen auf den Knopf öffnet das Panel, Fokus im URL-Feld');
        check(page.errors.length === 0, 'keine JavaScript-Fehler (Touch)');
        await touch.close();

        console.log('\n== Link-Eigenschaften: Wissensdatenbank (L-06)');
        page = await openLinkEditor(browser, base, '/kb', '#kbEditor');
        await page.locator('#kbEditor .ce-block').last().locator('[contenteditable="true"]').click({ clickCount: 3 });
        await page.waitForTimeout(400);
        const inlineTools = await page.evaluate(() => Array.from(document.querySelectorAll('.ce-popover--opened [data-item-name]')).map((n) => n.dataset.itemName));
        check(inlineTools.includes('cmsLink') && !inlineTools.includes('link'), 'Inline-Toolbar der KB: „cmsLink“ statt des Core-Werkzeugs „link“ (' + inlineTools.join(', ') + ')');
        await page.locator('.ce-popover--opened [data-item-name="cmsLink"]').click();
        check(await page.locator('.cms-link-props').isVisible(), 'Inline-Werkzeug öffnet das Panel für die Auswahl');
        await page.keyboard.press('Escape');
        const kbTable = page.locator('#kbEditor a', { hasText: 'Tabellenlink' });
        await kbTable.click();
        await page.keyboard.press('Control+k');
        check(await page.locator('.cms-link-props').isVisible(), 'Strg+K im KB-Editor öffnet das Panel (nur eines reagiert)');
        await page.locator('.cms-link-props [data-preset="sponsored"]').click();
        await page.locator('.cms-link-props__blank').uncheck();
        await page.locator('.cms-link-props__apply').click();
        await page.waitForTimeout(700);
        let kbBlocks = await page.evaluate(() => JSON.parse(document.getElementById('kbContent').value || '{}').blocks || []);
        check(relOf(kbBlocks, 'table') === 'sponsored' && /target=\\"_self\\"/.test(JSON.stringify(kbBlocks.find((b) => b.type === 'table').data)), 'KB-Tabelle: rel="sponsored" und target="_self" überstehen das Speichern');
        check(page.errors.length === 0, 'keine JavaScript-Fehler (KB)' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
        await page.close();
        // Gegenprobe zur Entscheidung L-06: Mit dem Core-Werkzeug „link“ (Modul ohne Inline-Werkzeug) entfernt Editor.js
        // beim Speichern der Tabelle rel und target. Bricht diese Prüfung, hat sich das Core-Verhalten geändert.
        page = await openLinkEditor(browser, base, '/kb', '#kbEditor', () => {
            Object.defineProperty(window, 'CmsLinkInlineTool', { configurable: false, get: () => undefined, set: () => {} });
        });
        await page.locator('#kbEditor a', { hasText: 'Tabellenlink' }).click();
        await page.keyboard.press('Control+k');
        await page.locator('.cms-link-props [data-preset="sponsored"]').click();
        await page.locator('.cms-link-props__apply').click();
        await page.waitForTimeout(700);
        kbBlocks = await page.evaluate(() => JSON.parse(document.getElementById('kbContent').value || '{}').blocks || []);
        check(relOf(kbBlocks, 'table') === '', 'Gegenprobe: mit dem Core-Werkzeug „link“ geht rel in der KB-Tabelle verloren');
        await page.close();

        console.log('\n== Linkbeziehung für Button und Link-Karte (L-07)');
        const blockContent = JSON.stringify({ blocks: [
            { type: 'button', data: { url: 'https://partner.example/b', text: 'Kaufen', align: 'left', color: 'primary', size: 'medium' } },
            { type: 'linkTool', data: { link: 'https://partner.example/k', meta: { title: 'Karte' } } },
            { type: 'linkTool', data: { link: 'https://partner.example/k2', meta: { title: 'Karte 2' }, rel: 'ugc' } }
        ] });
        page = await openLinkEditor(browser, base, '/editor?type=post&content=' + encodeURIComponent(blockContent));
        let relBlocks = await savedBlocks(page);
        if (!relBlocks.length) {
            await page.locator('.cms-editorjs-tool--button input').first().press('End');
            relBlocks = await savedBlocks(page);
        }
        await page.locator('.cms-editorjs-tool--button').hover();
        await page.locator('.cms-editorjs-tool--button [data-block-rel="sponsored"]').check({ force: true });
        relBlocks = await savedBlocks(page);
        check(relBlocks[0].data.rel === 'sponsored' && relBlocks[1].data.rel === undefined && relBlocks[2].data.rel === 'ugc', 'Button: Linkbeziehung gespeichert; Link-Karte ohne Auswahl ohne rel, vorhandenes rel bleibt');
        await page.locator('#editorjs .ce-block').nth(1).click();
        await page.locator('.ce-toolbar__settings-btn').click({ force: true });
        await page.waitForSelector('.ce-popover--opened .ce-popover-item');
        await page.locator('.ce-popover--opened .ce-popover-item', { hasText: 'Linkbeziehung: sponsored' }).click();
        for (let attempt = 0; attempt < 10; attempt++) {
            relBlocks = await savedBlocks(page);
            if (relBlocks[1] && relBlocks[1].data.rel) {
                break;
            }
        }
        check(relBlocks[1].data.rel === 'sponsored', 'Link-Karte: Schalter im Block-Menü speichert data.rel');
        check(await page.locator('#editorjs .ce-block').nth(1).locator('[data-cms-block-rel="sponsored"]').count() === 1, 'Link-Karte: Linkbeziehung als data-cms-block-rel am Block (Hinweis „Anzeige“)');
        // 4.5.0: neue Blöcke beginnen ohne Linkbeziehung, wählbar.
        const addBlock = async (name) => {
            await page.locator('#editorjs .ce-block').last().hover();
            await page.locator('.ce-toolbar__plus').click({ force: true });
            await page.waitForSelector('.ce-popover--opened .ce-popover-item');
            await page.locator('.ce-popover--opened .ce-popover-item[data-item-name="' + name + '"]').click();
        };
        await addBlock('button');
        const newButton = page.locator('.cms-editorjs-tool--button').last();
        check(await page.locator('.cms-editorjs-tool--button').count() === 2 && !(await newButton.locator('[data-block-rel="nofollow"]').isChecked()), 'neuer Button: ohne nofollow');
        await newButton.locator('input[type="text"]').first().fill('Neu', { force: true });
        await newButton.locator('input[inputmode="url"]').first().fill('https://partner.example/neu', { force: true });
        const newData = async () => (await savedBlocks(page)).find((block) => block.type === 'button' && block.data.text === 'Neu');
        check((await newData()).data.rel === undefined, 'neuer Button: ohne rel gespeichert');
        await newButton.locator('[data-block-rel="nofollow"]').check({ force: true });
        check((await newData()).data.rel === 'nofollow', 'neuer Button: nofollow wählbar');
        await addBlock('linkTool');
        check(await page.locator('#editorjs [data-cms-block-rel="nofollow"]').count() === 0, 'neue Link-Karte: ohne nofollow');
        check(page.errors.length === 0, 'keine JavaScript-Fehler (Blöcke)' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
        await page.close();

        {
            console.log('\n== Kennungen der Blöcke (4.5.1)');
            const paragraph = (text, id) => Object.assign(id === undefined ? {} : { id: id }, { type: 'paragraph', data: { text: text } });
            const foreign = (place, id) => Object.assign(id === undefined ? {} : { id: id }, { type: 'wetterPlugin', data: { ort: place } });
            const columns = (id, ...cols) => ({ id: id, type: 'columns', data: { cols: cols.map((blocks) => ({ blocks: blocks })) } });
            const url = (blocks, more) => '/editor?type=post' + (more || '') + '&content=' + encodeURIComponent(JSON.stringify({ time: 1, blocks: blocks }));
            const kbUrl = (blocks, known) => '/kb?content=' + encodeURIComponent(JSON.stringify({ time: 1, blocks: blocks })) + (known ? '&known=' + encodeURIComponent(JSON.stringify(known)) : '');
            const typeInto = async (target, index, text) => {
                await target.locator('.ce-block [contenteditable="true"]').nth(index).click();
                await target.keyboard.press('End');
                await target.keyboard.type(text);
                await target.waitForTimeout(500);
            };
            const fieldBlocks = (target, selector) => target.evaluate((name) => (JSON.parse(document.querySelector(name).value || '{}').blocks || []), selector);
            const valid = /^[A-Za-z0-9_-]{6,32}$/;
            const mixed = [
                paragraph('Erster', 'kennung-01'), paragraph('Doppelt', 'kennung-01'), paragraph('Ungültig', '<b>'), paragraph('Ohne'),
                { id: 'kennung-05', type: 'checklist', data: { items: [{ text: 'Punkt', checked: true }] } }, foreign('Köln', 'kennung-06'), columns('kennung-07', [paragraph('links', 'kennung-08')])
            ];
            page = await openLinkEditor(browser, base, url(mixed));
            await typeInto(page, 0, ' Absatz');
            let blocks = await fieldBlocks(page, '#contentInput');
            const firstIds = blocks.map((block) => block.id);
            check(blocks[0].data.text === 'Erster Absatz' && firstIds[0] === 'kennung-01' && firstIds[4] === 'kennung-05' && firstIds[5] === 'kennung-06' && firstIds[6] === 'kennung-07', 'vorhandene Kennungen bleiben, auch bei geändertem Text, umgewandelter Liste und fehlendem Plugin: ' + firstIds.join(', '));
            check(blocks[6].data.cols[0].blocks[0].id === 'kennung-08', 'Kennung in einer Spalte bleibt');
            check(new Set(firstIds).size === firstIds.length && firstIds.every((id) => valid.test(id)), 'doppelte, ungültige und fehlende Kennungen ersetzt');
            check(JSON.stringify(await page.evaluate(() => Array.from(document.querySelectorAll('#editorjs .ce-block')).map((block) => block.dataset.id))) === JSON.stringify(firstIds), 'Editor und Formular nennen dieselben Kennungen');
            // Blöcke teilen: Der erste Teil behält die Kennung.
            await page.locator('#editorjs .ce-block [contenteditable="true"]').nth(0).click();
            await page.keyboard.press('Home');
            await page.keyboard.press('ArrowRight');
            await page.keyboard.press('Enter');
            await page.waitForTimeout(600);
            blocks = await fieldBlocks(page, '#contentInput');
            check(blocks.length === mixed.length + 1 && blocks[0].id === 'kennung-01' && blocks[0].data.text === 'E' && !firstIds.includes(blocks[1].id) && valid.test(blocks[1].id), 'geteilter Block: Kennung bleibt am ersten Teil');
            check(page.errors.length === 0, 'keine JavaScript-Fehler (Kennungen)' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
            await page.close();

            page = await openLinkEditor(browser, base, url(mixed));
            await typeInto(page, 0, ' anders');
            check(JSON.stringify((await fieldBlocks(page, '#contentInput')).map((block) => block.id)) === JSON.stringify(firstIds), 'erneutes Öffnen desselben Textes ergibt dieselben Kennungen');
            // Kopieren und Einfügen: neue Kennungen, auch in Spalten und bei einem fehlenden Plugin.
            const pasteBlocks = (target, holder, list) => target.evaluate(([selector, payload]) => {
                const data = new DataTransfer();
                data.setData('text/plain', 'CMS_EDITORJS_BLOCKS_V1:' + JSON.stringify({ format: '365cms-editorjs-blocks', version: 1, blocks: payload }));
                document.querySelector(selector + ' .ce-block [contenteditable="true"]').dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
            }, [holder, list]);
            const notice = (target) => target.evaluate(() => Array.from(document.querySelectorAll('.cdx-notify')).map((entry) => entry.textContent).pop() || '');
            await pasteBlocks(page, '#editorjs', [mixed[0], mixed[5], mixed[6]]);
            await page.waitForTimeout(700);
            blocks = await fieldBlocks(page, '#contentInput');
            const pasted = blocks.slice(1, 4);
            check(pasted.map((block) => block.type).join() === 'paragraph,wetterPlugin,columns' && pasted.every((block) => valid.test(block.id) && !firstIds.includes(block.id)), 'eingefügte Blöcke haben neue Kennungen');
            check(pasted[2].data.cols[0].blocks[0].id === undefined, 'auch die in einer Spalte');
            check(JSON.stringify(await page.evaluate(() => Array.from(document.querySelectorAll('#editorjs .ce-block')).map((block) => block.dataset.id))) === JSON.stringify(blocks.map((block) => block.id)), 'eingefügter Platzhalter trägt im Editor dieselbe Kennung wie im Formular');
            await page.close();

            page = await openLinkEditor(browser, base, url([paragraph('Deutsch', 'kennung-01'), columns('kennung-02', [paragraph('links', 'kennung-03')]), paragraph('Zwei')], '&en=1'));
            await page.waitForSelector('#editorjsEn .codex-editor');
            await page.click('#copyToEnglish');
            await page.waitForFunction(() => document.querySelectorAll('#editorjsEn .ce-block').length === 3);
            await page.waitForTimeout(400);
            await typeInto(page.locator('#editorjs').page(), 0, ' eins');
            await page.locator('#editorjsEn .ce-block [contenteditable="true"]').first().click();
            await page.keyboard.press('End');
            await page.keyboard.type(' copy');
            await page.waitForTimeout(500);
            const german = await fieldBlocks(page, '#contentInput');
            const english = await fieldBlocks(page, '#contentInputEn');
            check(english.length === 3 && english[0].data.text === 'Deutsch copy' && german[0].id === 'kennung-01', 'Englisch aus Deutsch kopiert');
            check(english.every((block) => valid.test(block.id) && !german.some((other) => other.id === block.id)) && !JSON.stringify(english).includes('kennung-'), 'die Kopie hat eigene Kennungen');
            check(page.errors.length === 0, 'keine JavaScript-Fehler (Kopie)' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
            await page.close();

            console.log('\n== Spalten ohne Werkzeug (A45-0-Z2-01, A45-0-Z2-02)');
            page = await openLinkEditor(browser, base, kbUrl([paragraph('Anfang', 'kennung-01'), columns('kennung-02', [paragraph('links'), foreign('Köln')], [{ type: 'wetterPlugin', data: { text: 'Regen' } }]), foreign('Bonn', 'kennung-03')]), '#kbEditor');
            await typeInto(page, 0, '!');
            blocks = await fieldBlocks(page, '#kbContent');
            check(blocks[1].type === 'columns' && blocks[1].id === 'kennung-02' && blocks[1].data.cols[0].blocks[0].data.text === 'links', 'Editor ohne unbekannte Blöcke: Spalten bleiben Spalten');
            check(blocks[1].data.cols[0].blocks.length === 1 && blocks[1].data.cols[1].blocks[0].type === 'paragraph' && blocks[1].data.cols[1].blocks[0].data.text === 'Regen', 'vom Block eines fehlenden Plugins darin bleibt der Text, wie auf der obersten Ebene');
            check(blocks[2].type === 'paragraph', 'auf der obersten Ebene wie bisher');
            await pasteBlocks(page, '#kbEditor', [columns('kennung-09', [foreign('Ulm'), foreign('Jena'), paragraph('bleibt')])]);
            await page.waitForTimeout(700);
            blocks = await fieldBlocks(page, '#kbContent');
            check(blocks[1].type === 'columns' && blocks[1].data.cols[0].blocks.length === 1, 'Spalte eingefügt, ohne die beiden Blöcke');
            check(/2 Blöcke fehlen/.test(await notice(page)), 'die Meldung zählt beide: ' + await notice(page));
            await page.close();

            // Wie Einträge und Sprachfassungen: Bekannte Blöcke nimmt das Speichern an, andere nicht.
            page = await openLinkEditor(browser, base, kbUrl([paragraph('Anfang', 'kennung-01'), foreign('Köln', 'kennung-02')], [foreign('Köln', 'kennung-02')]), '#kbEditor');
            await pasteBlocks(page, '#kbEditor', [foreign('Ulm'), columns('kennung-09', [foreign('Köln'), foreign('Ulm'), columns('kennung-10', [{ type: 'wetterPlugin', data: { text: 'Schnee' } }])])]);
            await page.waitForTimeout(700);
            blocks = await fieldBlocks(page, '#kbContent');
            const inside = blocks[1].data.cols[0].blocks;
            check(blocks[1].type === 'columns' && inside.length === 2 && inside[0].type === 'wetterPlugin' && inside[0].data.ort === 'Köln', 'Spalte: der bekannte Block bleibt, der fremde entfällt');
            check(inside[1].type === 'columns' && inside[1].data.cols[0].blocks[0].type === 'paragraph' && inside[1].data.cols[0].blocks[0].data.text === 'Schnee', 'in der tieferen Ebene bleibt der Text');
            check(/3 Blöcke fehlen/.test(await notice(page)), 'die Meldung zählt alle Ebenen: ' + await notice(page));
            check(blocks.some((block) => block.id === 'kennung-02' && block.type === 'wetterPlugin'), 'der vorhandene Block bleibt samt Kennung');
            check(page.errors.length === 0, 'keine JavaScript-Fehler (Spalten)' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
            await page.close();

            console.log('\n== Alternativtext bei Bild und Karussell (4.5.4)');
            const picture = (data, id) => ({ id, type: 'image', data: Object.assign({ file: { url: '/uploads/demo-1.svg' } }, data) });
            const slides = [{ url: '/uploads/demo-1.svg', caption: 'Erstes <b>Bild</b>', alt: 'Alt & gut' }, { url: '/uploads/demo-2.svg', caption: '' }];
            page = await openLinkEditor(browser, base, url([paragraph('Text', 'kennung-01'), picture({ caption: 'Unterschrift' }, 'kennung-02'), picture({ caption: 'Zweite', alt: 'Hund & Katze' }, 'kennung-03'), { id: 'kennung-04', type: 'carousel', data: slides }]));
            const imageAlt = page.locator('.cms-editorjs-tool--image .cms-editorjs-image-alt');
            const slideAlt = page.locator('.cms-editorjs-carousel .cms-editorjs-image-alt');
            check(await imageAlt.count() === 2 && await imageAlt.nth(0).inputValue() === '' && await imageAlt.nth(1).inputValue() === 'Hund & Katze', 'Bilder zeigen ihr Feld für den Alternativtext');
            check(await page.getByLabel('Alternativtext').count() === 4, 'alle Felder haben eine Beschriftung');
            check(await slideAlt.count() === 2 && await slideAlt.nth(0).inputValue() === 'Alt & gut' && await page.locator('.cms-editorjs-carousel .form-hint').innerText() === 'Erstes Bild', 'Karussell zeigt Bilder, Unterschrift und Alternativtexte');
            check(!(await blockChoices(page)).panel.includes('carousel'), 'das Karussell steht nicht in der Blockauswahl');
            await typeInto(page, 0, '!');
            blocks = await fieldBlocks(page, '#contentInput');
            check(blocks[1].data.caption === 'Unterschrift' && !('alt' in blocks[1].data), 'ohne Angabe fehlt das Feld im Gespeicherten');
            check(blocks[2].data.alt === 'Hund & Katze', 'Sonderzeichen bleiben im Alternativtext');
            check(blocks[3].id === 'kennung-04' && JSON.stringify(blocks[3].data) === JSON.stringify(slides), 'Karussell bleibt unverändert');
            await imageAlt.nth(0).fill('Ein Sofa');
            await slideAlt.nth(1).fill('Zweites Bild');
            await slideAlt.nth(0).fill('');
            await page.waitForTimeout(700);
            blocks = await fieldBlocks(page, '#contentInput');
            check(blocks[1].data.alt === 'Ein Sofa' && blocks[1].data.caption === 'Unterschrift', 'Alternativtext des Bildes gespeichert');
            check(blocks[3].data[1].alt === 'Zweites Bild' && !('alt' in blocks[3].data[0]) && blocks[3].data[0].caption === slides[0].caption, 'Alternativtexte des Karussells gespeichert');
            await shot(page.locator('.cms-editorjs-carousel'), '04-karussell-alternativtext');
            await shot(page.locator('.cms-editorjs-tool--image').first(), '04-bild-alternativtext');
            await page.locator('.cms-editorjs-tool--image').nth(1).locator('input[type="file"]').setInputFiles({ name: 'neu.svg', mimeType: 'image/png', buffer: Buffer.from('x') });
            await page.waitForFunction(() => document.querySelectorAll('.cms-editorjs-tool--image input[type="hidden"]')[1].value.includes('demo-2'));
            check(await imageAlt.nth(1).inputValue() === '', 'ein anderes Bild übernimmt den alten Alternativtext nicht');
            check(page.errors.length === 0, 'keine JavaScript-Fehler (Alternativtext)' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
            await page.close();
        }

        await accessRules({ browser, base, check, shot, openLinkEditor, closeInserter });

        console.log('\n== Layouts');
        page = await browser.newPage({ viewport: { width: 900, height: 1200 }, deviceScaleFactor: 2 });
        await page.goto(base + '/layouts');
        for (const template of ['compact', 'card', 'featured', 'button']) {
            const section = page.locator('section[data-template="' + template + '"]');
            check(await section.locator('.cms-dl--' + template).count() === 1, 'Template ' + template + ' gerendert');
            await shot(section, '05-layout-' + template);
        }
        const buttonBox = await page.locator('.cms-dl--button .cms-dl__button').boundingBox();
        const buttonText = await page.locator('.cms-dl--button .cms-dl__button').innerText();
        check(/Herunterladen/.test(buttonText) && /benutzerhandbuch-2\.1\.pdf/.test(buttonText) && /1,4 MB/.test(buttonText), 'Schaltfläche zeigt Beschriftung, Dateiname und Größe');
        check(!!buttonBox && buttonBox.height < 80 && await page.locator('.cms-dl--button .cms-dl__title, .cms-dl--button .cms-dl__meta').count() === 0, 'Schaltfläche besteht nur aus dem Button');
        if (screens) {
            await page.screenshot({ path: path.join(screens, '05-layouts-alle.png'), fullPage: true });
        }
        await page.close();
    } catch (error) {
        failed++;
        console.log('  FAIL Abbruch: ' + (process.env.DEBUG_ERRORS ? error.message : error.message.split('\n')[0]));
    } finally {
        await browser.close();
        server.close();
        fs.rmSync(uploadDir, { recursive: true, force: true });
    }

    console.log('\n' + passed + ' bestanden, ' + failed + ' fehlgeschlagen');
    process.exit(failed === 0 ? 0 : 1);
})();
