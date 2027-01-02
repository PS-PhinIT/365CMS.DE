/*
 * Browserteil von content-access-theme: node browser.cjs <Adresse> <Theme> <Konto> <Passwort> <Nummern und Adressen als JSON> [Ordner für Bilder]
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, theme, user, password, idsJson, shots] = process.argv.slice(2);
const ids = JSON.parse(idsJson);
const say = (value) => console.log(JSON.stringify(value));
const check = (ok, label, detail = '') => say({ ok: Boolean(ok), label: theme + ': ' + label, detail: ok ? '' : String(typeof detail === 'string' ? detail : JSON.stringify(detail)).slice(0, 900) });

function axeSource() {
    try {
        return fs.readFileSync(process.env.CMS_TEST_AXE || require.resolve('axe-core/axe.min.js'), 'utf8');
    } catch {
        return '';
    }
}
const axe = axeSource();

(async () => {
    const browser = await chromium.launch();
    for (const width of [390, 1280]) {
        const context = await browser.newContext({ baseURL: base, viewport: { width, height: 850 }, bypassCSP: false });
        const page = await context.newPage();
        page.setDefaultTimeout(15000);
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        page.on('console', (message) => { if (/Content Security Policy/.test(message.text())) errors.push(message.text()); });
        const look = async (name, path, status = 200) => {
            const response = await page.goto(path);
            check(response.status() === status, `${width} px, ${name}: Status ${status}`, String(response.status()));
            const wide = await page.evaluate(() => [...document.querySelectorAll('.cms-access-notice, .cms-access-notice *, .cms-access-badge, .error-page *')].filter((element) => {
                const box = element.getBoundingClientRect();
                return box.width > 0 && (box.left < -1 || box.right > innerWidth + 1);
            }).map((element) => element.className));
            check(wide.length === 0 && await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `${width} px, ${name}: nichts ragt heraus`, wide);
            if (axe) {
                // Eigene Welt: Die Seite verbietet fremden Code.
                const client = await context.newCDPSession(page);
                const { frameTree } = await client.send('Page.getFrameTree');
                const { executionContextId } = await client.send('Page.createIsolatedWorld', { frameId: frameTree.frame.id, worldName: 'axe' });
                await client.send('Runtime.evaluate', { expression: axe, contextId: executionContextId });
                const { result } = await client.send('Runtime.evaluate', { contextId: executionContextId, awaitPromise: true, returnByValue: true, expression:
                    "axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] } }).then((r) => JSON.stringify(r.violations.map((v) => v.id + ': ' + v.nodes.slice(0, 3).map((n) => n.target + ' ' + n.html.slice(0, 120)).join(' | '))))" });
                check(result.value === '[]', `${width} px, ${name}: axe ohne Verstoß`, String(result.value));
            }
            if (shots) await page.screenshot({ path: `${shots}/${theme}-${width}-${name.replace(/[^a-zäöü0-9]+/gi, '-')}.png`, fullPage: true });
        };

        await look('Teaser', ids.url_paket_ziel);
        const button = await page.locator('.cms-access-notice__button').evaluateAll((links) => links.map((link) => ({ height: link.getBoundingClientRect().height, text: link.textContent, width: link.getBoundingClientRect().width })));
        check(button.length === 2 && button.every((box) => box.height >= 44 && box.width >= 44), `${width} px: Knöpfe mindestens 44 Pixel`, button);
        check(await page.locator('.cms-access-notice__icon').evaluate((icon) => icon.getBoundingClientRect().width > 12 && icon.getAttribute('aria-hidden') === 'true'), `${width} px: Schloss sichtbar und für Vorlesehilfen verborgen`);
        await page.locator('.cms-access-notice__button').first().focus();
        await page.keyboard.press('Shift+Tab');
        await page.keyboard.press('Tab');
        check(await page.evaluate(() => document.activeElement.matches('.cms-access-notice__button') && parseFloat(getComputedStyle(document.activeElement).outlineWidth) >= 2), `${width} px: Fokus am Knopf sichtbar`);
        await look('Blog', '/blog');
        check(await page.locator('.cms-access-badge').first().isVisible(), `${width} px: Kennzeichen sichtbar`);
        if (theme === 'cms-default') {
            await look('Startseite', '/');
            await look('Suche', '/search?q=Thema');
            await look('Seite', '/seite');
            await look('Eintrag', '/termine/termin');
            await look('Übersicht', '/termine');
            await look('verwandte Beiträge', ids.url_offen);
            // Anmelden über den Knopf, zurück zum Inhalt, danach die Seite 403.
            await page.goto(ids.url_angemeldet);
            await Promise.all([page.waitForNavigation(), page.locator('.cms-access-notice__button').first().click()]);
            await page.fill('input[name="username"]', user);
            await page.fill('input[type="password"]', password);
            await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);
            check(new URL(page.url()).pathname === ids.url_angemeldet && await page.locator('.cms-access-notice').count() === 0 && (await page.textContent('article')).includes('Geheimwort'), `${width} px: nach der Anmeldung steht der Text da`, page.url());
            await look('Teaser angemeldet', ids.url_paket);
            await look('403', '/verborgen', 403);
        }
        check(errors.length === 0, `${width} px: keine Fehler im Browser`, errors);
        await context.close();
    }
    if (!axe) say({ info: 'axe fehlt (CMS_TEST_AXE), nur Bedienung und Breite geprüft' });
    await browser.close();
    console.log('fertig');
})().catch((error) => { console.log(error.stack || String(error)); process.exit(1); });
