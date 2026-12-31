/**
 * Browserteil von content-drafts-editor: der ganze Weg einer Arbeitsfassung mit JavaScript, dazu Tastatur, schmale Breiten,
 * helles und dunkles Design und ohne JavaScript. run.php startet die Installation und wertet die Ausgabe aus (eine JSON-Zeile je Prüfung).
 *
 * Aufruf: node browser.cjs <Basis-URL> <Name> <Kennwort> <Beitrag> <zweiter Beitrag> <Beitrag mit Rückfrage> <älterer Beitrag mit HTML> <von anderem Konto geöffneter Beitrag> [Ordner für Bilder]
 * CMS_TEST_AXE: Pfad zu axe.min.js; ohne ihn entfällt die Prüfung der Barrierefreiheit.
 */
'use strict';

const { chromium } = require('playwright');
const fs = require('fs');

const [base, user, password, first, second, conflicted, old, locked, shots] = process.argv.slice(2);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: String(detail) }));
const axePath = process.env.CMS_TEST_AXE || '';
const axeSource = axePath && fs.existsSync(axePath) ? fs.readFileSync(axePath, 'utf8') : '';
const edit = (id, query = '') => `${base}/admin/posts?action=edit&id=${id}${query}`;
// Je nach Ansicht Eingabefeld oder mehrzeiliges Feld.
const TITLE = '#postForm [name="title"]';
const AXE_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

async function login(context) {
    const page = await context.newPage();
    await page.goto(base + '/cms-login');
    await page.fill('input[name=username]', user);
    await page.fill('#cms-login-password', password);
    await Promise.all([page.waitForNavigation(), page.press('#cms-login-password', 'Enter')]);
    return page;
}

async function shot(page, name) {
    if (shots) {
        fs.mkdirSync(shots, { recursive: true });
        await page.screenshot({ path: `${shots}/${name}.png` });
    }
}

/** Nur die Bereiche der Arbeitsfassung und die Kopfzeile. */
async function axe(page, label) {
    if (!axeSource) {
        return;
    }
    await page.evaluate(axeSource);
    const found = await page.evaluate(async (tags) => {
        const targets = ['#postEditorHeader', '#contentDraftPanel', '[data-draft-question]', '#postRevisionDialog[open]'].filter((selector) => document.querySelector(selector)?.checkVisibility());
        const result = await window.axe.run({ include: targets.map((selector) => [selector]) }, { runOnly: { type: 'tag', values: tags } });
        return result.violations.map((violation) => `${violation.id}: ${violation.nodes.slice(0, 3).map((node) => node.target.join(' ')).join(', ')}`);
    }, AXE_TAGS);
    check(found.length === 0, `axe: ${label}`, found.join('; '));
}

/** Kopfzeile: nichts ragt aus dem Bild, keine Schaltfläche bricht ihren Text um, alle Ziele groß genug. */
async function header(page, label) {
    const problems = await page.evaluate(() => {
        const list = [];
        if (document.documentElement.scrollWidth > window.innerWidth) {
            list.push(`Seite scrollt waagrecht: ${document.documentElement.scrollWidth} > ${window.innerWidth}`);
        }
        const title = document.querySelector('.cms-editor-header__title');
        if (window.innerWidth >= 1200 && title.getBoundingClientRect().height > 30) {
            list.push('Überschrift bricht um');
        }
        const boxes = [...document.querySelectorAll('#postEditorHeader .btn, #contentDraftPanel .btn')].filter((button) => button.checkVisibility()).map((button) => [button, button.getBoundingClientRect()]);
        boxes.forEach(([button, box]) => {
            const name = button.textContent.trim();
            if (box.left < 0 || box.right > window.innerWidth + 1) {
                list.push(`${name} außerhalb`);
            }
            if (box.height < 24 || box.width < 24 || box.height > 48) {
                list.push(`${name} ${Math.round(box.width)}x${Math.round(box.height)}`);
            }
            boxes.forEach(([other, area]) => {
                if (other !== button && box.left < area.right - 1 && area.left < box.right - 1 && box.top < area.bottom - 1 && area.top < box.bottom - 1) {
                    list.push(`${name} überdeckt ${other.textContent.trim()}`);
                }
            });
        });
        return list;
    });
    check(problems.length === 0, `Schaltflächen bei ${label}`, problems.join('; '));
}

const labels = (page) => page.locator('#postSaveButton, #postDraftButton').allInnerTexts().then((texts) => texts.map((text) => text.trim()).join('|'));
const submit = (page, action) => Promise.all([page.waitForNavigation({ timeout: 20000 }), action()]);
const editorReady = (page) => page.locator('#editorjs_wrap .cms-editorjs-paragraph').first().waitFor({ timeout: 20000 });

(async () => {
    const browser = await chromium.launch();
    const context = await browser.newContext({ viewport: { width: 1400, height: 1000 }, locale: 'de-DE', bypassCSP: true, reducedMotion: 'reduce' });
    const page = await login(context);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    // Der Rahmen der Live-Vorschau lässt absichtlich keine Skripte zu, und die Bilder der Testbeiträge gibt es nicht.
    page.on('console', (message) => message.type() === 'error' && !/frame is sandboxed/.test(message.text()) && !message.location().url.includes('/uploads/') && errors.push(`${message.text()} ${message.location().url}`));
    page.on('dialog', (dialog) => dialog.accept());

    // Automatisches Speichern: Hinweis, Beschriftungen und Vergleich folgen ohne Neuladen.
    await page.clock.install();
    await page.goto(edit(first));
    await editorReady(page);
    check(await labels(page) === 'Aktualisieren|Als Arbeitsfassung speichern' && await page.locator('#contentDraftPanel').isHidden(), 'ohne Arbeitsfassung', await labels(page));
    await page.fill(TITLE, 'Titel aus dem Autosave');
    const paragraph = page.locator('#editorjs_wrap .cms-editorjs-paragraph').first();
    await paragraph.click();
    await page.keyboard.press('End');
    await page.keyboard.type(' weitergeschrieben');
    const saved = page.waitForResponse((response) => response.url().includes('post-editor-api') && (response.request().postData() || '').includes('autosave'), { timeout: 20000 });
    await page.clock.fastForward(76000);
    const answer = await (await saved).json();
    check(answer.mode === 'draft' && answer.draft, 'Autosave geht in die Arbeitsfassung', JSON.stringify(answer).slice(0, 300));
    await page.locator('#contentDraftPanel').waitFor();
    check(await labels(page) === 'Änderungen veröffentlichen|Arbeitsfassung speichern', 'Beschriftungen nach dem Autosave', await labels(page));
    check((await page.innerText('[data-draft-info]')).startsWith('Du bearbeitest die Arbeitsfassung.'), 'Hinweis nach dem Autosave');
    check(/^Arbeitsfassung gesichert um \d\d:\d\d$/.test(await page.innerText('#postEditorSaveStatus')), 'Statuszeile', await page.innerText('#postEditorSaveStatus'));
    await page.click('[data-draft-compare] > summary');
    await page.locator('[data-draft-compare-body] ins', { hasText: 'weitergeschrieben' }).waitFor();
    check(await page.locator('[data-draft-compare-body] ins', { hasText: 'Autosave' }).count() > 0, 'Unterschiede ansehen');
    await shot(page, 'arbeitsfassung-hell');
    await axe(page, 'Hinweis und Vergleich, hell');

    // Live-Vorschau zeigt weiter die Eingaben.
    await page.click('#livePreviewToggle');
    await page.fill(TITLE, 'Eingabe für die Vorschau');
    await page.clock.fastForward(5000);
    const inPreview = await page.waitForFunction(() => [...document.querySelectorAll('iframe')].some((frame) => frame.contentDocument?.body?.innerText.includes('Eingabe für die Vorschau')), null, { timeout: 15000 }).then(() => true, () => false);
    check(inPreview, 'Live-Vorschau zeigt die Eingaben');
    await header(page, '1400 Pixel mit Live-Vorschau');
    await page.click('#livePreviewToggle');

    await submit(page, () => page.click('#postDraftButton'));
    await editorReady(page);
    check(await page.inputValue(TITLE) === 'Eingabe für die Vorschau' && (await page.innerText('#editorjs_wrap')).includes('weitergeschrieben'), 'Neu geladen: der Editor zeigt die Arbeitsfassung');
    const visitor = await context.request.get(await page.locator('#postPreviewButton').getAttribute('href'));
    const visitorText = await visitor.text();
    check(visitor.status() === 200 && !visitorText.includes('Eingabe für die Vorschau') && !visitorText.includes('weitergeschrieben'), 'veröffentlichte Seite unverändert');

    for (const width of [1400, 1200, 1024, 768, 390, 320]) {
        await page.setViewportSize({ width, height: 900 });
        await header(page, `${width} Pixel`);
        if (width === 390) {
            await shot(page, 'arbeitsfassung-390');
            await axe(page, '390 Pixel');
        }
    }
    await page.setViewportSize({ width: 1400, height: 1000 });

    // Eingabetaste in einem Textfeld speichert die Arbeitsfassung und veröffentlicht nicht.
    await page.fill(TITLE, 'Mit der Eingabetaste');
    await page.evaluate(() => { document.querySelector('#postForm input[name="slug"]').closest('details')?.setAttribute('open', ''); });
    await submit(page, () => page.press('#postForm input[name="slug"]', 'Enter'));
    await editorReady(page);
    check(await page.locator('#contentDraftPanel').isVisible() && await page.inputValue(TITLE) === 'Mit der Eingabetaste', 'Eingabetaste speichert die Arbeitsfassung');

    // Älterer Beitrag mit HTML: Editor.js schreibt ihn beim Laden um, das ist keine Änderung.
    await page.goto(edit(old));
    await editorReady(page);
    await page.waitForTimeout(500);
    const visitorUrl = await page.locator('#postPreviewButton').getAttribute('href');
    const before = await (await context.request.get(visitorUrl)).text();
    const oldTitle = await page.inputValue(TITLE);
    const autosave = async () => {
        const response = page.waitForResponse((candidate) => candidate.url().includes('post-editor-api') && (candidate.request().postData() || '').includes('autosave'), { timeout: 20000 });
        await page.clock.fastForward(76000);
        return (await response).json();
    };
    await page.fill(TITLE, 'Kurz anders');
    const changed = await autosave();
    check(changed.success && changed.draft, 'älterer Beitrag: Autosave mit neuem Titel', JSON.stringify(changed).slice(0, 300));
    await page.locator('#contentDraftPanel').waitFor();
    check(await page.locator('#postPreviewButton').isHidden(), 'mit Arbeitsfassung keine Vorschau der veröffentlichten Fassung');
    await page.click('[data-draft-compare] > summary');
    await page.locator('[data-draft-compare-body] ins', { hasText: 'anders' }).waitFor();
    check(!/Kapitel|Alt importiert/.test(await page.innerText('[data-draft-compare-body]')), 'nur der Titel gilt als geändert', await page.innerText('[data-draft-compare-body]'));
    await page.fill(TITLE, oldTitle);
    const reverted = await autosave();
    check(reverted.success && reverted.draft === null, 'Titel zurückgesetzt: keine Arbeitsfassung mehr', JSON.stringify(reverted).slice(0, 300));
    check(await page.locator('#contentDraftPanel').isHidden() && await page.locator('#postPreviewButton').isVisible(), 'Hinweis weg, Vorschau wieder da');

    // Nach dem ersten Autosave speichert die Eingabetaste in die Arbeitsfassung, ohne neu zu laden wie mit.
    await page.locator('#editorjs_wrap .cms-editorjs-paragraph').first().click();
    await page.keyboard.press('End');
    await page.keyboard.type(' noch geheim');
    check((await autosave()).draft, 'geänderter Text kommt in die Arbeitsfassung');
    await page.evaluate(() => { document.querySelector('#postForm input[name="slug"]').closest('details')?.setAttribute('open', ''); });
    await submit(page, () => page.press('#postForm input[name="slug"]', 'Enter'));
    await editorReady(page);
    check(await page.locator('#contentDraftPanel').isVisible() && (await page.innerText('#editorjs_wrap')).includes('noch geheim'), 'Eingabetaste nach dem Autosave speichert die Arbeitsfassung');
    check(before.includes('importiert') && !(await (await context.request.get(visitorUrl)).text()).includes('noch geheim'), 'und veröffentlicht nichts');
    await page.goto(edit(first));
    await editorReady(page);

    // Verwerfen nur mit der Tastatur.
    const discard = page.locator('.cms-draft-discard > summary');
    await discard.focus();
    await page.keyboard.press('Enter');
    check(await page.locator('.cms-draft-discard__confirm').isVisible(), 'Tastatur öffnet die Rückfrage zum Verwerfen');
    await axe(page, 'Rückfrage zum Verwerfen');
    await page.keyboard.press('Tab');
    check(await page.evaluate(() => document.activeElement.value) === 'draft_discard', 'nächster Schritt mit Tab erreichbar');
    await submit(page, () => page.keyboard.press('Enter'));
    await editorReady(page);
    check(await page.locator('#contentDraftPanel').isHidden() && await page.inputValue(TITLE) !== 'Mit der Eingabetaste', 'verworfen');

    // Veröffentlichen.
    await page.fill(TITLE, 'Neuer Stand');
    await submit(page, () => page.click('#postDraftButton'));
    await editorReady(page);
    await submit(page, () => page.click('#postSaveButton'));
    await editorReady(page);
    check(await page.locator('#contentDraftPanel').isHidden() && (await (await context.request.get(await page.locator('#postPreviewButton').getAttribute('href'))).text()).includes('Neuer Stand'), 'Änderungen veröffentlicht');

    // Frühere Version in die Arbeitsfassung laden.
    await page.goto(edit(first));
    await editorReady(page);
    const chooseRevision = async (which) => {
        await page.evaluate(() => document.querySelectorAll('details').forEach((details) => { details.open = details.open || details.querySelector('[data-revision-compare]') !== null; }));
        await page.locator('[data-revision-compare]')[which]().click();
        await page.locator('#postRevisionDraftButton:not([disabled])').click();
    };
    // Die neueste Version ist der veröffentlichte Stand: Ohne Arbeitsfassung bleibt der Editor stehen und sichert weiter, mit einer lädt er neu.
    await chooseRevision('first');
    await page.click('#postRevisionRestoreConfirmButton');
    await page.waitForFunction(() => document.getElementById('postRevisionDialog').innerText.includes('Keine Änderungen gegenüber'), null, { timeout: 20000 });
    await page.keyboard.press('Escape');
    await page.fill(TITLE, 'Weitergetippt');
    check((await autosave()).success && await page.locator('#contentDraftPanel').isVisible(), 'nach dem Laden ohne Unterschied sichert der Editor weiter');
    // Die Arbeitsfassung entstand erst durch das automatische Speichern; die Rückfrage zum direkten Wiederherstellen nennt sie trotzdem.
    await chooseRevision('first');
    check(await page.locator('#postRevisionRestoreDraftNote').isHidden(), 'Laden in die Arbeitsfassung: kein Hinweis, dass sie bleibt');
    await page.click('#postRevisionRestoreCancel');
    await page.click('#postRevisionRestoreButton');
    check(await page.locator('#postRevisionRestoreDraftNote').isVisible(), 'direkt wiederherstellen: Die Arbeitsfassung bleibt bestehen');
    await page.keyboard.press('Escape');
    await chooseRevision('first');
    await submit(page, () => page.click('#postRevisionRestoreConfirmButton'));
    await editorReady(page);
    check(await page.locator('#contentDraftPanel').isHidden() && await page.inputValue(TITLE) === 'Neuer Stand', 'entfällt die Arbeitsfassung, zeigt der Editor den Beitrag', await page.inputValue(TITLE));
    // Alle Texte der Rückfrage kommen von der Schaltfläche, also in der Sprache der Verwaltung.
    await page.evaluate(() => Object.assign(document.getElementById('postRevisionDraftButton').dataset, { confirmUnsaved: 'unsaved-text', confirmCancel: 'cancel-text' }));
    await chooseRevision('last');
    check(await page.evaluate(() => document.getElementById('postRevisionRestoreDirtyWarning').textContent + '|' + document.getElementById('postRevisionRestoreCancel').textContent) === 'unsaved-text|cancel-text', 'Warnung und Abbrechen folgen der Verwaltungssprache');
    check((await page.innerText('#postRevisionRestoreConfirmText')).includes('Arbeitsfassung'), 'Rückfrage beim Laden einer Version', await page.innerText('#postRevisionRestoreConfirmText'));
    await axe(page, 'Versionsvergleich');
    await submit(page, () => page.click('#postRevisionRestoreConfirmButton'));
    await editorReady(page);
    check(await page.locator('#contentDraftPanel').isVisible() && await page.inputValue(TITLE) !== 'Neuer Stand', 'Version steht in der Arbeitsfassung');

    // Rückfrage zu einem Feld: ohne Auswahl wird nicht veröffentlicht.
    await page.goto(edit(conflicted));
    await editorReady(page);
    check(await page.locator('[data-draft-question] fieldset').count() === 1, 'Rückfrage nur zum betroffenen Feld');
    await shot(page, 'rueckfrage-hell');
    await axe(page, 'Rückfrage, hell');
    await page.evaluate(() => document.documentElement.setAttribute('data-bs-theme', 'dark'));
    await page.waitForTimeout(100);
    await shot(page, 'rueckfrage-dunkel');
    await axe(page, 'Rückfrage, dunkel');
    await page.click('[data-draft-compare] > summary');
    await axe(page, 'Vergleich, dunkel');
    await page.setViewportSize({ width: 390, height: 900 });
    await header(page, '390 Pixel mit Rückfrage');
    await page.setViewportSize({ width: 1400, height: 1000 });
    await page.locator('[data-draft-question] input[value="draft"]').focus();
    await page.keyboard.press('Space');
    await submit(page, () => page.click('#postSaveButton'));
    await editorReady(page);
    check(await page.locator('#contentDraftPanel').isHidden() && await page.inputValue(TITLE) === 'Titel der Fassung', 'Auswahl und Veröffentlichen in einem Schritt', await page.inputValue(TITLE));

    // Übernehmen geht mit JavaScript ohne Neuladen, die Schaltfläche schickt das Formular nicht ab.
    await page.goto(edit(locked));
    await editorReady(page);
    await page.fill(TITLE, 'Vor der Übernahme getippt');
    await page.click('[data-edit-guard-takeover]');
    await page.waitForFunction(() => document.querySelector('[data-edit-guard-notice]').hidden, null, { timeout: 20000 });
    check(await page.inputValue(TITLE) === 'Vor der Übernahme getippt' && await page.getAttribute('#postForm', 'data-inline-render') === '0', 'Bearbeitung übernommen, ohne das Formular abzuschicken');
    await page.fill(TITLE, await page.evaluate(() => document.querySelector('#postForm [name="title"]').defaultValue));

    await page.goto(base + '/admin/posts');
    await axe(page, 'Liste');
    check(errors.length === 0, 'keine Fehler in der Konsole', [...new Set(errors)].join('; '));

    // Ohne JavaScript bleibt alles bedienbar.
    const plain = await browser.newContext({ viewport: { width: 1200, height: 900 }, locale: 'de-DE', javaScriptEnabled: false });
    const quiet = await login(plain);
    await quiet.goto(edit(second));
    await quiet.fill(TITLE, 'Ohne Skript');
    await submit(quiet, () => quiet.click('#postDraftButton'));
    check(await quiet.locator('#contentDraftPanel').isVisible(), 'ohne JavaScript: Arbeitsfassung gespeichert');
    await quiet.click('[data-draft-compare] > summary');
    check(await quiet.locator('[data-draft-compare-body] ins').first().isVisible(), 'ohne JavaScript: Unterschiede');
    await submit(quiet, () => quiet.click('#postSaveButton'));
    check(await quiet.locator('#contentDraftPanel').isHidden() && await quiet.inputValue(TITLE) === 'Ohne Skript', 'ohne JavaScript: veröffentlicht');
    await quiet.click('#postRevisionPanel > summary');
    const revision = quiet.locator('#postRevisionList .cms-draft-discard').last();
    await revision.locator('summary').click();
    check((await revision.innerText()).includes('Ungespeicherte Änderungen'), 'ohne JavaScript: Rückfrage vor dem Laden einer Version', await revision.innerText());
    await submit(quiet, () => revision.locator('button').click());
    check(await quiet.locator('#contentDraftPanel').isVisible() && await quiet.inputValue(TITLE) !== 'Ohne Skript', 'ohne JavaScript: Version geladen');

    if (!axeSource) {
        console.log(JSON.stringify({ info: 'axe übersprungen: CMS_TEST_AXE nicht gesetzt' }));
    }
    console.log('fertig');
    await browser.close();
})().catch((error) => {
    console.log(JSON.stringify({ ok: false, label: 'Ablauf im Browser', detail: error.stack }));
    process.exit(1);
});
