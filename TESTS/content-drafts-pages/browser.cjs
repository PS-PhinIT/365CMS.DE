/**
 * Browserteil von content-drafts-pages: Seiteneditor mit JavaScript. editor.php startet ihn und wertet die Ausgabe aus (eine JSON-Zeile je Prüfung).
 *
 * Aufruf: node browser.cjs <Basis-URL> <Name> <Kennwort> <Seite> <ältere Seite mit HTML> [Ordner für Bilder]
 */
'use strict';

const { chromium } = require('playwright');
const fs = require('fs');

const [base, user, password, first, old, shots] = process.argv.slice(2);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: String(detail) }));
const TITLE = '#pageForm [name="title"]';
const labels = (page) => page.locator('#pageSaveButton, #pageDraftButton').allInnerTexts().then((texts) => texts.map((text) => text.trim()).join('|'));
const submit = (page, action) => Promise.all([page.waitForNavigation({ timeout: 20000 }), action()]);
const open = async (page, id) => {
    await page.goto(`${base}/admin/pages?action=edit&id=${id}`);
    await ready(page);
};
const ready = (page) => page.locator('#pageForm .cms-editorjs-paragraph').first().waitFor({ timeout: 20000 });
const shot = async (page, name) => {
    if (shots) {
        fs.mkdirSync(shots, { recursive: true });
        await page.screenshot({ path: `${shots}/${name}.png` });
    }
};

(async () => {
    const browser = await chromium.launch();
    const context = await browser.newContext({ viewport: { width: 1400, height: 1000 }, locale: 'de-DE', reducedMotion: 'reduce' });
    const page = await context.newPage();
    await page.goto(base + '/cms-login');
    await page.fill('input[name=username]', user);
    await page.fill('#cms-login-password', password);
    await submit(page, () => page.press('#cms-login-password', 'Enter'));
    const errors = [];
    const autosaves = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => message.type() === 'error' && !message.location().url.includes('/uploads/') && errors.push(`${message.text()} ${message.location().url}`));
    page.on('dialog', (dialog) => dialog.accept());
    page.on('request', (request) => (request.postData() || '').includes('autosave') && autosaves.push(request.url()));

    await page.clock.install();
    await open(page, first);
    check(await labels(page) === 'Aktualisieren|Als Arbeitsfassung speichern' && await page.locator('#contentDraftPanel').isHidden(), 'ohne Arbeitsfassung', await labels(page));
    await page.fill(TITLE, 'Titel im Browser');
    await page.locator('#pageForm .cms-editorjs-paragraph').first().click();
    await page.keyboard.press('End');
    await page.keyboard.type(' weitergeschrieben');
    await page.clock.fastForward(76000);
    await page.waitForTimeout(500);
    check(autosaves.length === 0, 'Seiten werden nicht automatisch gespeichert', autosaves.join(' '));
    await submit(page, () => page.click('#pageDraftButton'));
    await ready(page);
    check(await labels(page) === 'Änderungen veröffentlichen|Arbeitsfassung speichern', 'mit Arbeitsfassung', await labels(page));
    check(await page.inputValue(TITLE) === 'Titel im Browser' && (await page.innerText('#pageForm')).includes('weitergeschrieben'), 'Editor zeigt sie');
    await page.click('[data-draft-compare] > summary');
    await page.locator('[data-draft-compare-body] ins', { hasText: 'weitergeschrieben' }).waitFor();
    check(true, 'Unterschiede ansehen');
    await shot(page, 'seite-arbeitsfassung');
    for (const width of [1400, 768, 390, 320]) {
        await page.setViewportSize({ width, height: 900 });
        const problems = await page.evaluate(() => [...document.querySelectorAll('#pageSaveButton, #pageDraftButton, #contentDraftPanel .btn')].filter((button) => button.checkVisibility()).map((button) => [button.textContent.trim(), button.getBoundingClientRect()])
            .filter(([, box]) => box.left < 0 || box.right > window.innerWidth + 1 || box.height < 24).map(([name]) => name).concat(document.documentElement.scrollWidth > window.innerWidth ? ['Seite scrollt waagrecht'] : []));
        check(problems.length === 0, `Schaltflächen bei ${width} Pixeln`, problems.join('; '));
    }
    await shot(page, 'seite-arbeitsfassung-320');
    await page.setViewportSize({ width: 1400, height: 1000 });

    // Verwerfen nur mit der Tastatur.
    await page.locator('.cms-draft-discard > summary').focus();
    await page.keyboard.press('Enter');
    await page.keyboard.press('Tab');
    await submit(page, () => page.keyboard.press('Enter'));
    await ready(page);
    check(await page.locator('#contentDraftPanel').isHidden() && await page.inputValue(TITLE) !== 'Titel im Browser', 'mit der Tastatur verworfen');

    // Editor.js schreibt älteren Text beim Laden um; das ist keine Änderung.
    await open(page, old);
    await page.waitForTimeout(500);
    await page.fill(TITLE, 'Nur der Titel');
    await submit(page, () => page.click('#pageDraftButton'));
    await ready(page);
    await page.click('[data-draft-compare] > summary');
    const compared = await page.innerText('[data-draft-compare-body]');
    check(compared.includes('Titel') && !/Kapitel|importiert/.test(compared), 'älterer Text gilt nicht als geändert', compared);
    await submit(page, () => page.click('#pageSaveButton'));
    await ready(page);
    check(await page.locator('#contentDraftPanel').isHidden() && await page.inputValue(TITLE) === 'Nur der Titel', 'veröffentlicht');
    check(errors.length === 0, 'keine Fehler in der Konsole', errors.join('; '));

    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(error.stack);
    process.exit(1);
});
