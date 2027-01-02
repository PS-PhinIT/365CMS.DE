/*
 * Browserteil der Gruppe content-access-blocks: node browser.cjs <Adresse> <Editoren als JSON> [Ordner für Bilder]
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, list, shots] = process.argv.slice(2);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: ok ? '' : String(typeof detail === 'string' ? detail : JSON.stringify(detail)).slice(0, 900) }));
let axe = '';
try {
    axe = fs.readFileSync(process.env.CMS_TEST_AXE || require.resolve('axe-core/axe.min.js'), 'utf8');
} catch {
    console.log('axe-core fehlt (CMS_TEST_AXE setzen)');
}

(async () => {
    const [user, password] = JSON.parse(process.env.CMS_RIGHTS_ADMIN);
    const browser = await chromium.launch();
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 }, bypassCSP: false });
    const page = await context.newPage();
    const errors = [];
    page.setDefaultTimeout(15000);
    page.on('dialog', (dialog) => dialog.accept());
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text())) errors.push(message.text()); });
    await page.goto('/cms-login');
    await page.fill('input[name="username"]', user);
    await page.fill('input[type="password"]', password);
    await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);
    const ready = () => page.waitForFunction(() => document.querySelectorAll('#editorjs .ce-block').length === 2);
    const audit = async (label, scope) => {
        if (axe) {
            await page.evaluate(axe);
            const found = await page.evaluate(async (selector) => (await window.axe.run(document.querySelector(selector), { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] })).violations.map((one) => one.id + ': ' + one.nodes[0].html), scope);
            check(found.length === 0, `${label}: axe ohne Fund`, found);
        }
        if (shots) await page.screenshot({ path: `${shots}/block-${label.replace(/[^a-z0-9]+/gi, '-')}.png` });
    };

    for (const editor of JSON.parse(list)) {
        await page.goto(editor.url);
        await ready();
        await page.locator('#editorjs .ce-block').nth(1).locator('[contenteditable="true"]').click();
        await page.keyboard.press('Control+/');
        await page.waitForSelector('.ce-popover--opened .ce-popover-item[data-item-name="cmsAccess"]');
        check(/Sichtbar für: Alle/.test(await page.locator('.ce-popover--opened .ce-popover-item[data-item-name="cmsAccess"]').innerText()), `${editor.art}: Blockmenü nennt den Stand`);
        for (let step = 0; step < 40 && !await page.evaluate(() => !!document.querySelector('.ce-popover-item--focused[data-item-name="cmsAccess"]')); step++) {
            await page.keyboard.press('ArrowDown');
        }
        await page.keyboard.press('Enter');
        await page.waitForSelector('dialog.cms-access-dialog[open]');
        check(await page.evaluate(() => document.activeElement.tagName) === 'SELECT', `${editor.art}: Fokus auf der Auswahl`);
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Tab');
        await page.keyboard.press('ArrowDown');
        await audit(`${editor.art}-dialog`, 'dialog.cms-access-dialog');
        await page.setViewportSize({ width: 320, height: 700 });
        const box = await page.locator('dialog.cms-access-dialog').boundingBox();
        check(box.x >= 0 && box.x + box.width <= 320, `${editor.art}: Dialog passt auf 320 Pixel`, box);
        await page.setViewportSize({ width: 1280, height: 900 });
        await page.keyboard.press('Enter');
        await page.waitForSelector('dialog.cms-access-dialog', { state: 'detached' });
        const badge = page.locator('#editorjs .ce-block').nth(1).locator('.cms-access-badge');
        check(await badge.innerText() === 'Nicht für: Nur Premium', `${editor.art}: Schloss mit Regelname`, await badge.innerText());
        await audit(`${editor.art}-schloss`, '#editorjs .cms-access-badge:not([hidden])');
        await page.waitForTimeout(700);
        await Promise.all([page.waitForNavigation(), page.evaluate((id) => document.getElementById(id).requestSubmit(), editor.form)]);
        await page.goto(editor.url);
        await ready();
        check(await page.locator('#editorjs .ce-block').nth(1).locator('.cms-access-badge').innerText() === 'Nicht für: Nur Premium', `${editor.art}: nach dem Speichern wieder da`);
    }
    check(errors.length === 0, 'keine Skriptfehler, kein Verstoß gegen die CSP', errors);
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(JSON.stringify({ ok: false, label: 'Ablauf', detail: error.stack }));
    process.exit(1);
});
