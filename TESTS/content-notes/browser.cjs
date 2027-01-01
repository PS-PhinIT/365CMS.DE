/*
 * Browserteil der Gruppe content-notes: node browser.cjs <Adresse> <Nummern der Inhalte als JSON> [Ordner für Bilder]
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, numbers, shots] = process.argv.slice(2);
const ids = JSON.parse(numbers);
const say = (value) => console.log(JSON.stringify(value));
const check = (ok, label, detail = '') => say({ ok: Boolean(ok), label, detail: ok ? '' : String(typeof detail === 'string' ? detail : JSON.stringify(detail)).slice(0, 900) });
const same = (expected, actual, label) => check(JSON.stringify(expected) === JSON.stringify(actual), label, 'erwartet ' + JSON.stringify(expected) + ' | ist ' + JSON.stringify(actual));

function axeSource() {
    try {
        return fs.readFileSync(process.env.CMS_TEST_AXE || require.resolve('axe-core/axe.min.js'), 'utf8');
    } catch {
        return '';
    }
}

(async () => {
    const browser = await chromium.launch();
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1366, height: 900 } });
    const page = await context.newPage();
    page.setDefaultTimeout(12000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => { if (/Content Security Policy|TrustedHTML|konnte nicht initialisiert/.test(message.text())) errors.push(message.text()); });
    const dialogs = [];
    page.on('dialog', (dialog) => { dialogs.push(dialog.type()); dialog.accept(); });
    const shot = async (name) => { if (shots) await page.screenshot({ path: shots + '/' + name + '.png', fullPage: true }); };

    const panel = (locale = 'de') => page.locator('#contentNotes-' + locale);
    const open = async (url, editor) => {
        await page.goto(url);
        await page.waitForFunction((selector) => document.querySelector(selector + ' .editorjs-holder')?.cmsEditorInstance, editor);
        await page.waitForFunction((selector) => document.querySelector(selector + ' .cms-note-markers'), editor);
    };
    const block = (editor, index) => page.locator(editor + ' .ce-block').nth(index);
    const saved = (editor) => page.evaluate(async (selector) => (await document.querySelector(selector + ' .editorjs-holder').cmsEditorInstance.save()).blocks.map((item) => JSON.stringify(item)), editor);
    /** Blockmenü des Blocks öffnen und „Notiz“ wählen */
    const noteFor = async (editor, index) => {
        await block(editor, index).locator('[contenteditable="true"]').first().click();
        await page.locator(editor + ' .ce-toolbar__settings-btn').click();
        await page.locator('.ce-popover--opened [data-item-name="contentNote"], .ce-popover-item:visible:has-text("Notiz")').first().click();
        await page.waitForFunction(() => /^contentNoteBody-/.test(document.activeElement.id));
    };
    const markers = (editor) => page.locator(editor + ' .cms-note-marker').evaluateAll((list) => list.map((item) => item.getAttribute('aria-label')));
    const group = (name, locale = 'de') => panel(locale).locator(`[data-notes-group="${name}"] > ol > li`);
    const statusText = (text, locale = 'de') => page.waitForFunction(([id, wanted]) => document.querySelector(`#contentNotes-${id} [data-notes-status]`).textContent.includes(wanted), [locale, text]);

    await page.goto('/cms-login');
    await page.fill('input[name="username"]', 'admin');
    await page.fill('input[type="password"]', process.env.CMS_NOTES_PASSWORD);
    await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);

    // ── Blockmenü, Anlegen, Markierung ─────────────────────────────────────
    const post = '#editorjs_wrap';
    await open('/admin/posts?action=edit&id=' + ids.beitrag, post);
    await page.waitForTimeout(600);
    const before = await saved(post);
    same([], await markers(post), 'ohne Notiz keine Markierung');
    await noteFor(post, 1);
    same(['contentNoteBody-de', 'absatz_zwei', '2. Absatz: Zweiter Absatz'], await page.evaluate(() => { const select = document.getElementById('contentNoteBlock-de'); return [document.activeElement.id, select.value, select.selectedOptions[0].textContent]; }), 'Blockmenü „Notiz“ öffnet das Formular mit dem Block');
    await page.keyboard.type('Bitte <b>prüfen</b>');
    await page.fill('#contentNotePeople-de', 'bern');
    await page.waitForSelector(`#contentNotes-de [data-person="${ids.bernd}"]`);
    check(!(await panel().innerText()).includes('@'), 'Personensuche ohne Mailadressen');
    await page.fill('#contentNotePeople-de', 'redakt');
    const editorPerson = panel().locator('.cms-notes__persons [data-person]', { hasText: 'Redakteur' });
    await editorPerson.waitFor();
    same(0, await panel().locator(`.cms-notes__persons [data-person="${ids.bernd}"]`).count(), 'nicht gewählte Treffer weichen der nächsten Suche');
    await editorPerson.getByLabel(/Zuständig/).check();
    await page.fill('#contentNotePeople-de', 'bern');
    await page.waitForSelector(`#contentNotes-de [data-person="${ids.bernd}"]`);
    check(await editorPerson.getByLabel(/Zuständig/).isChecked(), 'gewählte Person bleibt bei der nächsten Suche stehen');
    await page.fill('#contentNoteDue-de', '2030-02-03');
    await shot('beitrag-formular');
    await panel().locator('[data-notes-submit]').click();
    await statusText('gespeichert');
    const note = group('open').first();
    same(['Bitte <b>prüfen</b>', 'Redakteur', '03.02.2030', 1], [await note.locator('[data-f="body"]').first().textContent(), await note.locator('[data-f="assignee"]').textContent(), await note.locator('[data-f="due"]').textContent(), await group('open').count()], 'angelegt ohne Seitenwechsel, Text bleibt Text');
    check(/^contentNote-\d+$/.test(await page.evaluate(() => document.activeElement.id)), 'Fokus steht auf der neuen Notiz');
    const labels = await markers(post);
    check(labels.length === 1 && labels[0].includes('2. Absatz'), 'Markierung am Rand mit Beschriftung', labels);
    const places = await page.evaluate((selector) => { const marker = document.querySelector(selector + ' .cms-note-marker').getBoundingClientRect(); const target = document.querySelectorAll(selector + ' .ce-block')[1].getBoundingClientRect(); return [marker.top, target.top, marker.right, document.documentElement.clientWidth]; }, post);
    check(Math.abs(places[0] - places[1]) < 12 && places[2] <= places[3], 'Markierung steht neben ihrem Block', places);
    same(before, await saved(post), 'Inhalt unverändert: Die Notiz steht nicht im Text');
    await shot('beitrag-notiz');

    // ── Springen, Antworten, Erledigen ─────────────────────────────────────
    await page.locator(post + ' .cms-note-marker').click();
    check(/^contentNote-\d+$/.test(await page.evaluate(() => document.activeElement.id)), 'Markierung führt zur Notiz');
    await note.locator('[data-f="jump"]').click();
    check(await page.evaluate((selector) => document.querySelectorAll(selector + ' .ce-block')[1].contains(document.activeElement), post), 'Verweis führt in den Block');
    await note.locator('[data-note-open="reply"]').first().click();
    check(await page.locator('#contentNoteDue-de').isHidden() && (await panel().locator('[data-notes-form-title]').textContent()).startsWith('Antwort auf die Notiz von'), 'Antwort: Formular ohne Aufgabe');
    await page.fill('#contentNoteBody-de', 'Mache ich');
    await panel().locator('[data-notes-submit]').click();
    await note.locator('.cms-note--reply').waitFor();
    same('Mache ich', await note.locator('.cms-note--reply [data-f="body"]').textContent(), 'Antwort steht unter der Notiz');
    await note.locator(':scope > .cms-note__actions [data-note-open="edit"]').click();
    same(['Bitte <b>prüfen</b>', 'absatz_zwei', '2030-02-03'], await page.evaluate(() => ['Body', 'Block', 'Due'].map((name) => document.getElementById('contentNote' + name + '-de').value)), 'Bearbeiten füllt das Formular');
    await panel().locator('[data-notes-cancel]').click();
    same(['', ''], await page.evaluate(() => ['Body', 'Block'].map((name) => document.getElementById('contentNote' + name + '-de').value)), 'Abbrechen leert es');
    await note.locator('[data-note-form="resolve"] button').click();
    await group('done').first().waitFor();
    same([0, 1, []], [await group('open').count(), await group('done').count(), await markers(post)], 'Erledigt: eigene Gruppe, keine Markierung');
    await group('done').first().locator('[data-note-form="reopen"] button').click();
    await group('open').first().waitFor();
    same(1, (await markers(post)).length, 'wieder offen: Markierung zurück');
    await panel().locator('[data-notes-submit]').click();
    await statusText('Schreib zuerst einen Text.');
    check(true, 'leerer Text wird mit Meldung abgelehnt');

    // ── Änderungen im Editor ───────────────────────────────────────────────
    const jump = () => group('open').first().locator('[data-f="jump"]').textContent();
    await page.evaluate((selector) => { document.querySelector(selector + ' .editorjs-holder').cmsEditorInstance.blocks.move(2, 1); }, post);
    await page.waitForFunction(() => document.querySelector('#contentNotes-de [data-notes-group="open"] [data-f="jump"]')?.textContent.startsWith('3.'));
    same('3. Absatz: Zweiter Absatz', await jump(), 'Verschieben: Die Notiz folgt dem Block');
    await page.evaluate((selector) => document.querySelector(selector + ' .editorjs-holder').cmsEditorInstance.blocks.delete(2), post);
    await group('unassigned').first().waitFor();
    same([0, []], [await group('open').count(), await markers(post)], 'Block gelöscht: „Ohne Zuordnung“');
    await shot('beitrag-ohne-zuordnung');
    await page.evaluate((selector) => document.querySelector(selector + ' .editorjs-holder').cmsEditorInstance.blocks.insert('paragraph', { text: 'Zweiter Absatz' }), post);
    await group('open').first().waitFor();
    same(0, await group('unassigned').count(), 'Block mit demselben Text wieder da: zugeordnet');

    // ── Ungespeicherter Block ──────────────────────────────────────────────
    const draft = '/admin/posts?action=edit&id=' + ids.entwurf;
    await open(draft, post);
    await block(post, 2).locator('[contenteditable="true"]').click();
    await page.keyboard.press('End');
    await page.keyboard.press('Enter');
    // Der Editor setzt den Cursor erst danach in den neuen Block.
    await page.waitForFunction((selector) => document.querySelectorAll(selector + ' .ce-block')[3]?.contains(document.activeElement), post);
    await page.waitForTimeout(150);
    await page.keyboard.type('Noch nicht gespeichert');
    await noteFor(post, 3);
    await page.keyboard.type('Zum neuen Block');
    await panel().locator('[data-notes-submit]').click();
    await statusText('gespeichert');
    same(4, (await saved(post)).length, 'der neue Block steht noch im Editor');
    const newLabels = await markers(post);
    check(newLabels.some((label) => label.includes('4. Absatz')), 'Notiz am noch nicht gespeicherten Block', newLabels);
    await Promise.all([page.waitForNavigation(), page.locator('#postForm button[type="submit"]:visible, button[form="postForm"][type="submit"]:visible').filter({ hasText: /^\s*Speichern\s*$/ }).first().click()]);
    await open(draft, post);
    const kept = [await saved(post), await panel().getAttribute('data-notes')];
    check((await panel().locator('[data-notes-group="open"] [data-f="jump"]').allTextContents()).includes('4. Absatz: Noch nicht gespeichert'), 'nach dem Speichern weiter zugeordnet', kept);

    // ── Ältere Inhalte ohne Kennungen ──────────────────────────────────────
    await open('/admin/posts?action=edit&id=' + ids.alt, post);
    await noteFor(post, 1);
    await page.keyboard.type('Zur Überschrift');
    await panel().locator('[data-notes-submit]').click();
    await statusText('gespeichert');
    await page.reload();
    await page.waitForSelector(post + ' .cms-note-marker');
    same('2. Überschrift: Alte Überschrift', await jump(), 'Block ohne gespeicherte Kennung: auch nach dem Neuladen zugeordnet');

    const submit = async () => {
        await page.waitForTimeout(300);
        await Promise.all([page.waitForNavigation(), page.locator('#postForm button[type="submit"]:visible, button[form="postForm"][type="submit"]:visible').filter({ hasText: /^\s*Speichern\s*$/ }).first().click()]);
    };
    const old = '/admin/posts?action=edit&id=' + ids.alt450;
    await open(old, post);
    await noteFor(post, 1);
    await page.keyboard.type('Zum zweiten Absatz');
    await panel().locator('[data-notes-submit]').click();
    await statusText('gespeichert');
    await submit();
    await open(old, post);
    await block(post, 1).locator('[contenteditable="true"]').click();
    await page.keyboard.press('End');
    await page.keyboard.type(', geändert');
    await submit();
    await open(old, post);
    same('2. Absatz: Zweiter Absatz, geändert', await jump(), 'Text aus 4.5.0 unverändert gespeichert, danach den Block geändert: Die Notiz bleibt');

    // ── Eingabetaste vor dem ersten Zeichen ────────────────────────────────
    await block(post, 1).locator('[contenteditable="true"]').click();
    await page.keyboard.press('Home');
    await page.keyboard.press('Enter');
    await page.waitForFunction((selector) => document.querySelectorAll(selector + ' .ce-block').length === 4, post);
    await page.waitForTimeout(150);
    await page.keyboard.type('Der ');
    await page.waitForFunction(() => document.querySelector('#contentNotes-de [data-notes-group="open"] [data-f="jump"]')?.textContent.startsWith('3.'));
    // Die Fundstelle folgt dem Tippen mit Verzögerung: den Stand nach dem letzten Zeichen abwarten.
    await page.waitForFunction(() => document.querySelector('#contentNotes-de [data-notes-group="open"] [data-f="jump"]')?.textContent.includes('Der Zweiter'), null, { timeout: 5000 }).catch(() => {});
    same('3. Absatz: Der Zweiter Absatz, geändert', await jump(), 'leerer Absatz davor: Notiz und Cursor bleiben beim Text');
    await submit();

    // ── Nur ansehen ändert nichts ──────────────────────────────────────────
    dialogs.length = 0;
    await open('/admin/posts?action=edit&id=' + ids.anderer, post);
    await page.waitForTimeout(500);
    await noteFor(post, 0);
    await page.keyboard.type('Nur eine Notiz');
    await panel().locator('[data-notes-submit]').click();
    await statusText('gespeichert');
    await page.goto('/admin/posts');
    same([], dialogs, 'eine Notiz gilt nicht als ungespeicherte Änderung');

    // ── Andere Editoren ────────────────────────────────────────────────────
    for (const [name, url, editor, locale] of [
        ['Seite', '/admin/pages?action=edit&id=' + ids.seite, post, 'de'], ['Eintrag', '/admin/content-entries?action=edit&id=' + ids.eintrag, '#entryContent', 'de'],
        ['Eintrag, englisch', '/admin/content-entries?action=edit&id=' + ids.eintrag + '&lang=en', '#entryContent_en', 'en'], ['Übersetzung', '/admin/translations?action=edit&type=post&locale=fr&id=' + ids.beitrag, '#trContent', 'fr'],
    ]) {
        await open(url, editor);
        await noteFor(editor, 1);
        await page.keyboard.type('Notiz: ' + name);
        await panel(locale).locator('[data-notes-submit]').click();
        await statusText('gespeichert', locale);
        same([1, 1], [(await markers(editor)).length, await group('open', locale).count()], name + ': Blockmenü, Notiz und Markierung');
        await shot(name.toLowerCase().replace(/[^a-z]+/g, '-'));
    }
    await page.goto('/admin/posts?action=edit');
    await page.waitForFunction(() => document.querySelector('#editorjs_wrap .editorjs-holder')?.cmsEditorInstance);
    await block(post, 0).locator('[contenteditable="true"]').first().click();
    await page.keyboard.type('Neuer Beitrag');
    await page.keyboard.press('Enter');
    await page.waitForTimeout(150);
    await page.keyboard.type('Zweiter Absatz');
    await block(post, 0).locator('[contenteditable="true"]').first().click();
    await page.locator(post + ' .ce-toolbar__settings-btn').click();
    await page.locator('.ce-popover--opened .ce-popover-item:visible').first().waitFor();
    same(0, await page.locator('[data-item-name="contentNote"], .ce-popover-item:visible:has-text("Notiz")').count(), 'noch nicht gespeicherter Beitrag: kein Eintrag im Blockmenü');

    // ── Schmal, Bedienhilfen ───────────────────────────────────────────────
    const axe = axeSource();
    for (const width of [390, 768]) {
        await page.setViewportSize({ width, height: 844 });
        await open('/admin/posts?action=edit&id=' + ids.beitrag, post);
        await page.waitForTimeout(300);
        const wide = await panel().evaluate((element) => [...element.querySelectorAll('*')].filter((item) => item.getClientRects().length && item.getBoundingClientRect().right > document.documentElement.clientWidth + 1).map((item) => item.className).slice(0, 5));
        same([], wide, width + ' px: Karte passt auf den Schirm');
        await shot('beitrag-' + width);
    }
    if (axe) {
        const axeContext = await browser.newContext({ baseURL: base, bypassCSP: true, storageState: await context.storageState() });
        const axePage = await axeContext.newPage();
        for (const scheme of ['light', 'dark']) {
            await axePage.emulateMedia({ colorScheme: scheme });
            await axePage.goto('/admin/posts?action=edit&id=' + ids.beitrag);
            await axePage.waitForSelector(post + ' .cms-note-marker, #contentNotes-de li');
            await axePage.addScriptTag({ content: axe });
            const found = await axePage.evaluate(async () => (await window.axe.run({ include: [['#contentNotes-de'], ['.cms-note-markers']] }, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'], resultTypes: ['violations'] })).violations.map((item) => item.id + ': ' + item.nodes[0].html.slice(0, 160)));
            same([], found, 'Bedienhilfen ohne Befund (' + scheme + ')');
        }
        await axeContext.close();
    }

    same([], errors, 'ohne Skriptfehler und CSP-Verstöße');
    await browser.close();
    console.log('fertig');
})().catch((error) => { console.error(error); process.exit(1); });
