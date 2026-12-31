/**
 * Browserteil von content-drafts-entries: Eintragseditor und Wissensdatenbank mit JavaScript. editor.php startet ihn und wertet die Ausgabe aus (eine JSON-Zeile je Prüfung).
 *
 * Aufruf: node browser.cjs <Basis-URL> <Name> <Kennwort> <Eintrag> <älterer Eintrag mit HTML> <Begriff> <älterer Begriff mit HTML> [Ordner für Bilder]
 */
'use strict';

const { chromium } = require('playwright');
const fs = require('fs');

const [base, user, password, entry, oldEntry, term, oldTerm, shots] = process.argv.slice(2);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: String(detail) }));
const submit = (page, action) => Promise.all([page.waitForNavigation({ timeout: 20000 }), action()]);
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
    for (const [name, form, url, first, old] of [
        ['Eintrag', '#entryForm', `${base}/admin/content-entries?type=notiz&action=edit&id=`, entry, oldEntry],
        ['Wissensdatenbank', '#kbEntryForm', `${base}/admin/knowledgebase?section=edit&id=`, term, oldTerm],
    ]) {
        const title = `${form} [name="title"]`;
        const draft = page.locator(`${form} button[name="save_target"][value="draft"]:not([hidden])`);
        const publish = page.locator(`${form} button[name="save_target"][value="publish"]`);
        const ready = () => page.locator(`${form} .cms-editorjs-paragraph`).first().waitFor({ timeout: 20000 });
        const open = async (id) => {
            await page.goto(url + id);
            await ready();
        };
        const label = async () => `${(await publish.innerText()).trim()}|${(await draft.innerText()).trim()}`;

        await open(first);
        check(await label() === 'Aktualisieren|Als Arbeitsfassung speichern' && await page.locator('#contentDraftPanel').isHidden(), `${name}: ohne Arbeitsfassung`, await label());
        await page.fill(title, 'Titel im Browser');
        await page.locator(`${form} .cms-editorjs-paragraph`).first().click();
        await page.keyboard.press('End');
        await page.keyboard.type(' weitergeschrieben');
        await page.clock.fastForward(76000);
        await page.waitForTimeout(500);
        check(autosaves.length === 0, `${name}: nicht automatisch gespeichert`, autosaves.join(' '));
        await submit(page, () => draft.click());
        await ready();
        check(await label() === 'Änderungen veröffentlichen|Arbeitsfassung speichern', `${name}: mit Arbeitsfassung`, await label());
        check(await page.inputValue(title) === 'Titel im Browser' && (await page.innerText(form)).includes('weitergeschrieben'), `${name}: Editor zeigt sie`);
        await page.click('[data-draft-compare] > summary');
        check(await page.locator('[data-draft-compare-body] ins', { hasText: 'weitergeschrieben' }).isVisible(), `${name}: Unterschiede ansehen`);
        await shot(page, `${name}-arbeitsfassung`);
        for (const width of [1400, 768, 390, 320]) {
            await page.setViewportSize({ width, height: 900 });
            const problems = await page.evaluate((selector) => [...document.querySelectorAll(`${selector} button[name="save_target"]:not([hidden]), #contentDraftPanel .btn`)].filter((button) => button.checkVisibility()).map((button) => [button.textContent.trim(), button.getBoundingClientRect()])
                .filter(([, box]) => box.left < 0 || box.right > window.innerWidth + 1 || box.height < 24).map(([text]) => text).concat(document.documentElement.scrollWidth > window.innerWidth ? ['Seite scrollt waagrecht'] : []), form);
            check(problems.length === 0, `${name}: Schaltflächen bei ${width} Pixeln`, problems.join('; '));
        }
        await shot(page, `${name}-arbeitsfassung-320`);
        await page.setViewportSize({ width: 1400, height: 1000 });

        // Eingabetaste im Titel speichert die Fassung, sie veröffentlicht nichts.
        await page.fill(title, 'Mit der Eingabetaste');
        await submit(page, () => page.press(title, 'Enter'));
        await ready();
        check(await page.locator('#contentDraftPanel').isVisible() && await page.inputValue(title) === 'Mit der Eingabetaste', `${name}: Eingabetaste behält die Arbeitsfassung`);

        // Verwerfen nur mit der Tastatur.
        await page.locator('#contentDraftPanel .cms-draft-discard > summary').focus();
        await page.keyboard.press('Enter');
        await page.keyboard.press('Tab');
        await submit(page, () => page.keyboard.press('Enter'));
        await ready();
        check(await page.locator('#contentDraftPanel').isHidden() && await page.inputValue(title) !== 'Mit der Eingabetaste', `${name}: mit der Tastatur verworfen`);

        // Editor.js schreibt älteren Text beim Laden um; das ist keine Änderung.
        await open(old);
        await page.waitForTimeout(500);
        await page.fill(title, 'Nur der Titel');
        await submit(page, () => draft.click());
        await ready();
        await page.click('[data-draft-compare] > summary');
        const compared = await page.innerText('[data-draft-compare-body]');
        check(compared.includes('Titel') && !/Kapitel|importiert/.test(compared), `${name}: älterer Text gilt nicht als geändert`, compared);
        await submit(page, () => publish.click());
        await ready();
        check(await page.locator('#contentDraftPanel').isHidden() && await page.inputValue(title) === 'Nur der Titel', `${name}: veröffentlicht`);
    }

    // Version laden: Die Rückfrage steht außerhalb des Formulars und schickt es trotzdem mit.
    await page.goto(`${base}/admin/content-entries?type=notiz&action=edit&id=${oldEntry}`);
    const load = page.locator('#entryRevisions .cms-draft-discard').first();
    await load.locator('summary').click();
    await shot(page, 'Eintrag-version-laden');
    await submit(page, () => load.locator('button').click());
    check(await page.locator('#contentDraftPanel').isVisible() && await page.inputValue('#entryForm [name="title"]') !== 'Nur der Titel', 'Eintrag: frühere Version in der Arbeitsfassung');
    await page.goto(`${base}/admin/content-entries?type=notiz`);
    check(await page.locator('.badge', { hasText: 'Arbeitsfassung' }).count() > 0, 'Eintrag: Kennzeichen in der Liste');
    await shot(page, 'Eintrag-liste');
    check(errors.length === 0, 'keine Fehler in der Konsole', errors.join('; '));

    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(error.stack);
    process.exit(1);
});
