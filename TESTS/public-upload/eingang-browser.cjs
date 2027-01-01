/*
 * Browserteil „Eingegangene Dateien“ der Gruppe public-upload: node eingang-browser.cjs <Adresse> <Nummern der Einsendungen als JSON>
 * Angemeldet ist ein Konto ohne Adminrolle. Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“. CMS_TEST_SHOTS: Ordner für Bildschirmfotos.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, numbers] = process.argv.slice(2);
const ids = JSON.parse(numbers);
const route = '/admin/upload-inbox';
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: ok ? '' : String(typeof detail === 'string' ? detail : JSON.stringify(detail)).slice(0, 900) }));
const same = (expected, actual, label) => check(JSON.stringify(expected) === JSON.stringify(actual), label, 'erwartet ' + JSON.stringify(expected) + ' | ist ' + JSON.stringify(actual));

function axeSource() {
    try {
        return fs.readFileSync(process.env.CMS_TEST_AXE || require.resolve('axe-core/axe.min.js'), 'utf8');
    } catch {
        return '';
    }
}

async function signIn(browser, javaScriptEnabled) {
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 }, javaScriptEnabled });
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    await page.goto('/cms-login');
    await page.fill('input[name="username"]', 'vera');
    await page.fill('input[type="password"]', process.env.CMS_UPLOAD_PASSWORD);
    await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);
    return page;
}

(async () => {
    const axe = axeSource();
    if (!axe) console.log('axe-core fehlt (CMS_TEST_AXE setzen)');
    const browser = await chromium.launch();
    const page = await signIn(browser, true);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text())) errors.push(message.text()); });

    const look = async (name, width) => {
        const overflow = await page.evaluate(() => {
            const limit = document.documentElement.clientWidth;
            const wide = [...document.querySelectorAll('#cms-main *')].filter((item) => item.getBoundingClientRect().right > limit + 1 && !item.closest('.table-responsive, .visually-hidden')).slice(0, 4);
            return [document.documentElement.scrollWidth - limit, wide.map((item) => item.tagName + '.' + item.className)];
        });
        same([0, []], overflow, `${name} ${width}: nichts ragt über den Rand`);
        if (axe) {
            await page.evaluate(axe);
            const found = await page.evaluate(async () => (await window.axe.run({ include: [['#cms-main']] }, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] })).violations.map((item) => item.id + ': ' + item.nodes.slice(0, 2).map((node) => node.target.join(' ') + ' ' + node.failureSummary).join(' | ')));
            same([], found, `${name} ${width}: axe ohne Befund`);
        }
        if (process.env.CMS_TEST_SHOTS) {
            await page.screenshot({ path: `${process.env.CMS_TEST_SHOTS}/eingang-${name}-${width}.png`, fullPage: true });
        }
    };

    for (const width of [1280, 390]) {
        await page.setViewportSize({ width, height: 900 });
        for (const [name, url] of Object.entries({ liste: route, leer: `${route}?q=gibtesnicht`, einsendung: `${route}?id=${ids.viele}` })) {
            await page.goto(url);
            if (name === 'einsendung') {
                const image = page.locator('img[src*="preview="]').first();
                await image.scrollIntoViewIfNeeded();
                await page.waitForFunction(() => { const shown = document.querySelector('img[src*="preview="]'); return shown && shown.complete; });
                check(await image.evaluate((item) => item.naturalWidth > 0), `${width}: Vorschau erscheint`);
            }
            await look(name, width);
        }
        await page.goto(`${route}?id=${ids.viele}`);
        await Promise.all([page.waitForNavigation(), page.click('[data-upload-close] button[value="delete"]')]);
        check(await page.locator('[data-bulk-confirm]').count() === 1, `${width}: Löschen fragt auf einer eigenen Seite`);
        await look('rueckfrage', width);
        await Promise.all([page.waitForNavigation(), page.click('[data-bulk-confirm] a.btn')]);
        check(page.url().endsWith(`?id=${ids.viele}`), `${width}: Abbrechen führt zurück`, page.url());
    }

    // ── Auf dem Handy: eine Datei mit der Tastatur übernehmen ──────────────
    const boxes = page.locator('input[name="ids[]"][form]');
    const count = await boxes.count();
    for (let index = 1; index < count; index++) await boxes.nth(index).uncheck();
    await page.selectOption('#uploadFolder', 'eingang');
    await page.locator('[data-upload-take] button[value="media"]').focus();
    await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
    same([1, count - 1], [await page.locator('[data-upload-target="media"]').count(), await page.locator('input[name="ids[]"][form]:not([disabled])').count()], 'nur die gewählte Datei ist übernommen');

    // ── Mehrfachauswahl in der Liste ───────────────────────────────────────
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto(route);
    const apply = page.locator('#uploadInboxBulk button[type="submit"]');
    check(await apply.isDisabled(), 'ohne Auswahl kein Anwenden');
    for (const id of ids.zwei) await page.check(`input[name="ids[]"][value="${id}"]`);
    same('2 ausgewählt', await page.locator('[data-bulk-count]').innerText(), 'Zahl der Auswahl');
    await page.selectOption('#uploadInboxBulk-action', 'reject');
    await Promise.all([page.waitForNavigation(), apply.click()]);
    await Promise.all([page.waitForNavigation(), page.click('[data-bulk-confirm] button[type="submit"]')]);
    same(['Abgelehnt', 'Abgelehnt'], await Promise.all(ids.zwei.map((id) => page.locator(`[data-submission="${id}"] .badge`).innerText())), 'zwei Einsendungen abgelehnt');
    same([], errors, 'keine Skriptfehler, keine CSP-Verstöße');

    const plain = await signIn(browser, false);
    await plain.goto(`${route}?id=${ids.viele}`);
    await Promise.all([plain.waitForNavigation(), plain.click('[data-upload-take] button[value="download"]')]);
    same('accepted', await plain.locator('[data-upload-status]').getAttribute('data-upload-status'), 'ohne JavaScript: den Rest als Download-Entwürfe übernommen');

    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(String(error && error.stack || error));
    process.exit(1);
});
