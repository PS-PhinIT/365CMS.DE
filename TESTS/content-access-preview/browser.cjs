/*
 * Browserteil der Gruppe content-access-preview: node browser.cjs <Adresse> <Konto als JSON> <Nummern als JSON> [Ordner für Bilder]
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, account, numbers, shots] = process.argv.slice(2);
const ids = JSON.parse(numbers);
const same = (expected, actual, label) => console.log(JSON.stringify({ ok: JSON.stringify(expected) === JSON.stringify(actual), label, detail: 'erwartet ' + JSON.stringify(expected) + ' | ist ' + JSON.stringify(actual) }));

(async () => {
    const browser = await chromium.launch();
    const page = await (await browser.newContext({ baseURL: base, viewport: { width: 1400, height: 900 } })).newPage();
    page.setDefaultTimeout(20000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const [user, password] = JSON.parse(account);
    await page.goto('/cms-login');
    await page.fill('input[name="username"]', user);
    await page.fill('input[type="password"]', password);
    await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);

    await page.goto(`/admin/posts?action=edit&id=${ids.zu.post}`);
    await page.click('#livePreviewToggle');
    const shown = async (text, missing) => {
        await page.waitForFunction(([want, not]) => {
            const frames = [...document.querySelectorAll('.cms-live-preview__frame:not(.is-pending)')];
            const body = frames.length === 1 ? frames[0].contentDocument?.body?.textContent || '' : '';
            return body.includes(want) && (not === '' || !body.includes(not));
        }, [text, missing]).catch(() => null);
        return page.evaluate(() => document.querySelector('.cms-live-preview__frame:not(.is-pending)')?.contentDocument?.body?.textContent || '');
    };
    same(true, (await shown('Nichtfuer', '')).includes('Nurfuer'), 'beginnt mit der Ansicht der Redaktion');
    // Nur Tastatur: Auswahl ansteuern und mit Pfeil nach unten wechseln.
    await page.focus('#livePreviewAccess');
    await page.keyboard.press('ArrowDown');
    same(false, (await shown('Vorschau als Gast', 'Haupttext')).includes('Haupttext'), 'Gast: Text gesperrt');
    await page.keyboard.press('ArrowDown');
    const member = await shown('Vorschau als Person mit Zugang', 'Nichtfuer');
    same([true, false], [member.includes('Nurfuer'), member.includes('Nichtfuer')], 'Person mit Zugang: nur ihre Blöcke');
    same('Ansicht', await page.evaluate(() => document.querySelector('label[for="livePreviewAccess"]')?.textContent), 'Auswahl ist beschriftet');
    let axe = '';
    try {
        axe = fs.readFileSync(process.env.CMS_TEST_AXE || require.resolve('axe-core/axe.min.js'), 'utf8');
    } catch {
        axe = '';
    }
    for (const width of [1400, 390]) {
        await page.setViewportSize({ width, height: 900 });
        // Die Verwaltung blendet beim Wechsel der Breite ihre Seitenleiste um; erst danach messen.
        await page.waitForTimeout(700);
        if (axe) {
            await page.evaluate(axe);
            same([], await page.evaluate(async () => (await window.axe.run(document.querySelector('.cms-live-preview__head'), { runOnly: ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'] })).violations.map((item) => item.id)), `axe ohne Befund bei ${width}`);
        }
        const outside = () => { const head = document.querySelector('.cms-live-preview__head'); const edge = head.getBoundingClientRect().right + 1; return [...head.querySelectorAll('h2, select, button')].filter((item) => item.getBoundingClientRect().right > edge).map((item) => (item.id || item.title) + ' ' + Math.round(item.getBoundingClientRect().right) + '/' + Math.round(edge)); };
        same([], await page.evaluate(outside), `Kopf der Vorschau passt bei ${width}`);
        if (shots) await page.screenshot({ path: `${shots}/access-preview-${width}.png` });
    }
    same([], errors, 'keine Skriptfehler');
    await browser.close();
    console.log('fertig');
})().catch((error) => { console.log(String(error.stack || error)); process.exit(1); });
