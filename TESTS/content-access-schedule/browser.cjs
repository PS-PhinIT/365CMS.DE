/*
 * Browserteil der Gruppe content-access-schedule: node browser.cjs <Adresse> <verwaltung|mitglied> <Nummern als JSON> [Ordner für Bilder]
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, part, numbers, shots] = process.argv.slice(2);
const ids = JSON.parse(numbers);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: ok ? '' : String(typeof detail === 'string' ? detail : JSON.stringify(detail)).slice(0, 900) }));
const same = (expected, actual, label) => check(JSON.stringify(expected) === JSON.stringify(actual), label, 'erwartet ' + JSON.stringify(expected) + ' | ist ' + JSON.stringify(actual));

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
    const login = async (user, password, javaScriptEnabled = true) => {
        const context = await browser.newContext({ baseURL: base, javaScriptEnabled, viewport: { width: 1280, height: 900 } });
        const page = await context.newPage();
        page.setDefaultTimeout(15000);
        page.on('pageerror', (error) => errors.push(error.message));
        page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text())) errors.push(message.text()); });
        await page.goto('/cms-login');
        await page.fill('input[name="username"]', user);
        await page.fill('input[type="password"]', password);
        await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);
        return page;
    };
    const audit = async (page, label, scope) => {
        same(0, await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth)), `${label}: nichts ragt über den Rand`);
        if (axe) {
            await page.evaluate(axe);
            same([], await page.evaluate(async (selector) => (await window.axe.run(document.querySelector(selector) || document.body, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] })).violations.map((item) => item.id + ': ' + item.nodes.map((node) => node.target.join(' ')).slice(0, 4).join(' | ')), scope), `${label}: axe ohne Befund`);
        }
        if (shots) await page.screenshot({ path: `${shots}/schedule-${label.replace(/[^a-z0-9]+/gi, '-')}.png`, fullPage: true });
    };

    if (part === 'verwaltung') {
        const page = await login(...JSON.parse(process.env.CMS_RIGHTS_ADMIN));
        const editors = { post: `/admin/posts?action=edit&id=${ids.post}`, page: `/admin/pages?action=edit&id=${ids.page}`, rezept: `/admin/content-entries?type=rezept&action=edit&id=${ids.rezept}` };
        for (const width of [1280, 390]) {
            await page.setViewportSize({ width, height: 900 });
            for (const [type, url] of Object.entries(editors)) {
                await page.goto(url);
                await page.locator('#contentAccessCard > summary').scrollIntoViewIfNeeded();
                await page.locator('#contentAccessCard > summary').click();
                await page.fill('#contentAccessAfter', '7');
                await page.fill('#contentAccessFor', '30');
                await page.fill('#contentAccessSince', '2026-03-01');
                same(`Mitglied seit 01.03.2026: frei ab 08.03.2026, frei bis 06.04.2026.`, await page.locator('[data-access-example]').innerText(), `${type} ${width}: Beispiel rechnet mit`);
                await page.fill('#contentAccessFor', '');
                same('Mitglied seit 01.03.2026: frei ab 08.03.2026, ohne Ende.', await page.locator('[data-access-example]').innerText(), `${type} ${width}: ohne Ende`);
                await page.fill('#contentAccessAfter', '');
                same('', await page.locator('[data-access-example]').innerText(), `${type} ${width}: ohne Angabe kein Beispiel`);
                await page.fill('#contentAccessAfter', '9999');
                same('', await page.locator('[data-access-example]').innerText(), `${type} ${width}: ungültig kein Beispiel`);
                await page.fill('#contentAccessAfter', '7');
                await page.waitForTimeout(300);
                await audit(page, `karte ${type} ${width}`, '#contentAccessCard');
            }
            await page.goto('/admin/pages');
            await page.locator(`input[name="ids[]"][value="${ids.page}"]`).check();
            await page.locator('select[name="bulk_action"]').selectOption('set_access');
            await Promise.all([page.waitForNavigation(), page.locator('#bulkFormPages button[type="submit"], button[form="bulkFormPages"][type="submit"]').first().click()]);
            same(1, await page.locator('#accessAssign #accessAssignAfter').count(), `Auswahlseite ${width}`);
            await audit(page, `auswahl ${width}`, '.page-body');
        }

        await page.setViewportSize({ width: 1280, height: 900 });
        const tabTo = async (selector) => { for (let i = 0; i < 80 && !(await page.locator(selector).evaluate((item) => item === document.activeElement)); i++) await page.keyboard.press('Tab'); return page.locator(selector).evaluate((item) => item === document.activeElement); };
        await page.goto(editors.post);
        await page.locator('#contentAccessCard > summary').focus();
        await page.keyboard.press('Enter');
        check(await tabTo('#contentAccessAfter'), 'Feld mit Tab erreicht');
        await page.keyboard.press('Control+A');
        await page.keyboard.type('7');
        await page.locator('#postSaveButton').focus();
        await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
        check(/ab Tag 7/.test(await page.locator('.page-body').innerText()), 'Meldung nennt die Zeitangabe');

        const plain = await login(...JSON.parse(process.env.CMS_RIGHTS_ADMIN), false);
        await plain.goto(editors.rezept);
        await plain.locator('#contentAccessCard > summary').click();
        same([true, false], [await plain.locator('#contentAccessAfter').isVisible(), await plain.locator('#contentAccessSince').isVisible()], 'ohne Skript: Felder da, das Datum zum Ausprobieren nicht');
    }

    if (part === 'mitglied') {
        const page = await login(...JSON.parse(process.env.CMS_RIGHTS_MEMBER));
        for (const width of [1280, 390]) {
            await page.setViewportSize({ width, height: 900 });
            await page.goto('/member/contents');
            same(2, await page.locator('#memberContentsList li').count(), `jetzt frei ${width}`);
            await audit(page, `frei ${width}`, 'main');
            await page.goto('/member/contents?view=upcoming');
            same(20, await page.locator('#memberContentsList li').count(), `demnaechst ${width}`);
            await audit(page, `demnaechst ${width}`, 'main');
            await page.goto(ids.url);
            check(/Für dich ab \d\d\.\d\d\.\d{4}\./.test(await page.locator('.cms-access-notice').innerText()), `Hinweis ${width}`);
            same(0, await page.locator('.cms-access-notice a').count(), `Hinweis ${width}: kein Knopf`);
            await audit(page, `hinweis ${width}`, '.cms-access-notice');
        }
        await page.goto('/member/contents');
        await page.locator('a[href*="view=upcoming"]').focus();
        await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
        same('page', await page.locator('.card-header-tabs a[href*="view=upcoming"]').getAttribute('aria-current'), 'Ansicht mit der Tastatur gewechselt');
        await page.locator('a[rel="next"]').focus();
        await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
        same(6, await page.locator('#memberContentsList li').count(), 'zweite Seite');
        const plain = await login(...JSON.parse(process.env.CMS_RIGHTS_MEMBER), false);
        await plain.goto('/member/contents');
        same(2, await plain.locator('#memberContentsList li').count(), 'ohne Skript lesbar');
    }

    same([], [...new Set(errors)], `${part}: keine Skriptfehler`);
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(error.stack);
    process.exit(1);
});
