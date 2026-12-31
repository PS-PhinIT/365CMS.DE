/**
 * Browserteil von content-drafts-forms: Text neben einem Block bearbeiten, den der Editor nicht kennt. bloecke.php startet ihn und prüft danach, was gespeichert ist.
 *
 * Aufruf: node browser.cjs <Basis-URL> <Name> <Kennwort> <draft|publish> <JSON: Liste aus Art, Nummer, Adresse>
 */
'use strict';

const { chromium } = require('playwright');

const [base, user, password, target, contents] = process.argv.slice(2);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: String(detail) }));
const submit = (page, action) => Promise.all([page.waitForNavigation({ timeout: 20000 }), action()]);

(async () => {
    const browser = await chromium.launch();
    const page = await (await browser.newContext({ viewport: { width: 1400, height: 1000 }, locale: 'de-DE', reducedMotion: 'reduce' })).newPage();
    await page.goto(base + '/cms-login');
    await page.fill('input[name=username]', user);
    await page.fill('#cms-login-password', password);
    await submit(page, () => page.press('#cms-login-password', 'Enter'));
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('dialog', (dialog) => dialog.accept());

    for (const [kind, , url] of JSON.parse(contents)) {
        await page.goto(base + url);
        const paragraph = page.locator('.cms-editorjs-paragraph', { hasText: 'Davor' }).first();
        await paragraph.waitFor({ timeout: 20000 });
        const stub = page.locator('.ce-stub').first();
        check(await stub.isVisible() && (await stub.innerText()).includes('bleibt unverändert erhalten'), `${kind}: Platzhalter sagt, dass der Block bleibt`);
        await paragraph.click();
        await page.keyboard.press('End');
        await page.keyboard.type(` bearbeitet-${target}`);
        await submit(page, () => page.locator(`button[name="save_target"][value="${target}"]:visible`).first().click());
    }
    check(errors.length === 0, 'keine Fehler im Browser', errors.join('; '));
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(String(error && error.stack || error));
    process.exit(1);
});
