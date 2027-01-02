/*
 * Browserteil der Gruppe content-editors: node browser.cjs <Adresse> <Beitrag> [Ordner für Bilder]
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, post, shots] = process.argv.slice(2);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: ok ? '' : String(typeof detail === 'string' ? detail : JSON.stringify(detail)).slice(0, 900) }));
const same = (expected, actual, label) => check(JSON.stringify(expected) === JSON.stringify(actual), label, 'erwartet ' + JSON.stringify(expected) + ' | ist ' + JSON.stringify(actual));
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');

function axeSource() {
    try {
        return fs.readFileSync(process.env.CMS_TEST_AXE || require.resolve('axe-core/axe.min.js'), 'utf8');
    } catch {
        return '';
    }
}

(async () => {
    const axe = axeSource();
    if (!axe) console.log('axe-core fehlt (CMS_TEST_AXE setzen)');
    const browser = await chromium.launch();
    const errors = [];
    for (const [user, library] of [['rita', false], ['mara', true]]) {
        const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 } });
        const page = await context.newPage();
        page.setDefaultTimeout(15000);
        page.on('pageerror', (error) => errors.push(error.message));
        page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text())) errors.push(message.text()); });
        await page.goto('/cms-login');
        await page.fill('input[name="username"]', user);
        await page.fill('input[type="password"]', process.env.CMS_EDITORS_PASSWORD);
        await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);

        for (const width of library ? [] : [1280, 390]) {
            await page.setViewportSize({ width, height: 900 });
            await page.goto('/admin');
            check(await page.locator('[data-start-item]').count() > 4, `Startseite ${width}: Kacheln`);
            same(0, await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth)), `Startseite ${width}: nichts ragt über den Rand`);
            if (axe) {
                await page.evaluate(axe);
                same([], await page.evaluate(async () => (await window.axe.run(document.querySelector('.page-body') || document.body, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] })).violations.map((item) => item.id + ': ' + item.nodes[0].target.join(' '))), `Startseite ${width}: axe ohne Befund`);
            }
            if (shots) await page.screenshot({ path: `${shots}/content-editors-start-${width}.png` });
        }
        await page.setViewportSize({ width: 1280, height: 900 });

        await page.goto(`/admin/posts?action=edit&id=${library ? Number(post) + 1 : post}`);
        await page.locator('#editorjs_wrap .ce-block').nth(2).waitFor();
        const buttons = page.locator('#editorjs_wrap .cms-editorjs-library-button');
        check(await buttons.count() >= 2, `${user}: Blöcke mit Knopf zur Mediathek geladen`);
        same(library, await page.evaluate(() => [...document.querySelectorAll('#editorjs_wrap .cms-editorjs-library-button')].some((button) => getComputedStyle(button).display !== 'none')), `${user}: Knopf zur Mediathek ${library ? 'da' : 'weg'}`);

        // Einfügemenü des Editors
        await page.locator('#editorjs_wrap .ce-block [contenteditable="true"]').first().click();
        await page.locator('#editorjs_wrap .ce-toolbar__plus').click();
        await page.locator('.ce-popover--opened .ce-popover-item').first().waitFor({ state: 'attached' });
        const names = await page.evaluate(() => [...document.querySelectorAll('.ce-popover--opened [data-item-name]')].map((item) => item.dataset.itemName));
        same([library, true], [names.includes('download'), names.includes('reusableBlock')], `${user}: Download-Block ${library ? 'einfügbar' : 'nicht einfügbar'}, Vorlagen einfügbar`);
        await page.keyboard.press('Escape');

        if (!library) {
            const answer = page.waitForResponse((response) => response.url().includes('/api/media'));
            await page.locator('#editorjs_wrap input[type="file"][accept="image/*"]').first().setInputFiles({ name: 'browser.png', mimeType: 'image/png', buffer: PNG });
            const response = await answer;
            const body = await response.text();
            check(response.status() === 200 && /temp(?:\\?\/|%2F)user-/.test(body), 'Hochladen aus dem Bild-Block', body);
            await page.waitForTimeout(500);
            await Promise.all([page.waitForNavigation(), page.locator('#postSaveButton').click()]);
            const text = await page.locator('.page-body').innerText();
            check(/gespeichert|aktualisiert/i.test(text), 'Beitrag gespeichert', text.slice(0, 400));
        }
        if (shots) await page.screenshot({ path: `${shots}/content-editors-${user}.png` });
        await context.close();
    }
    same([], errors, 'keine Skriptfehler');
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(error.stack);
    process.exit(1);
});
