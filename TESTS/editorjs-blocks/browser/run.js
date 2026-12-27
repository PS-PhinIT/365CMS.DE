/**
 * Browser-Test (Playwright/Chromium, ohne Datenbank): Core-Blöcke „Download“ und „Formular“ im Beitrags- und
 * Seiteneditor – Blockauswahl, Einfügen, Auswahl-Tab mit Filtern, Upload-Tab mit Kategorie und Eigenschaften,
 * vier Templates.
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
