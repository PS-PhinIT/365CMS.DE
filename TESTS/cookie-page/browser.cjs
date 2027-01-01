/*
 * Browserteil der Gruppe cookie-page: node browser.cjs <Adresse>. Erwartet den Banner eingeschaltet, Google Analytics und zwei
 * weitere Dienste. Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const base = process.argv[2];
const shots = process.env.CMS_TEST_SHOTS || '';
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
    let external = [];
    const open = async (options = {}) => {
        const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 }, ...options });
        await context.route((url) => url.origin !== base, (route) => { external.push(route.request().url()); return route.abort(); });
        const page = await context.newPage();
        page.setDefaultTimeout(15000);
        page.on('pageerror', (error) => errors.push(error.message));
        page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text())) errors.push(message.text()); });
        return [context, page];
    };
    const signIn = async (page, name, password) => {
        await page.goto('/cms-login');
        await page.fill('input[name="username"]', name);
        await page.fill('input[type="password"]', password);
        const remember = page.locator('input[type="checkbox"][name*="remember"]');
        if (await remember.count()) await remember.first().check({ force: true });
        await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);
    };
    const listed = (page) => page.evaluate(() => [...document.querySelectorAll('[data-cms-consent-page] tbody tr')].map((row) => ({
        names: [...row.querySelectorAll('code')].map((code) => code.textContent),
        purpose: row.querySelector('[data-label="Zweck"]')?.textContent.trim() || '',
        duration: row.querySelector('[data-label="Dauer"]')?.textContent.trim() || '',
    })));
    const match = (name, rows) => rows.find((row) => row.names.some((pattern) => new RegExp('^' + pattern.split('*').map((part) => part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('.*') + '$').test(name)) && row.purpose && row.duration);
    const storage = async (context, page) => [...(await context.cookies()).map((cookie) => cookie.name), ...await page.evaluate(() => [...Object.keys(localStorage), ...Object.keys(sessionStorage)])];
    const documented = async (context, page, paths, label) => {
        const seen = new Set();
        for (const path of paths) {
            await page.goto(path);
            await page.waitForTimeout(150);
            (await storage(context, page)).forEach((name) => seen.add(name));
        }
        await page.goto('/cookies');
        const rows = await listed(page);
        same([], [...seen].filter((name) => !match(name, rows)), `${label}: jedes Cookie steht mit Zweck und Dauer da (${[...seen].join(', ')})`);
        return seen;
    };

    // T452-84: nichts gewählt, einzeln erlauben, widerrufen
    {
        const [context, page] = await open();
        await page.goto('/cookies');
        const buttons = () => page.locator('[data-cms-consent-page] [data-cms-consent-action]:visible').allTextContents();
        const status = () => page.locator('[data-cms-consent-page] [data-cms-consent-status-detail]').textContent();
        same(['Auswahl ändern'], (await buttons()).map((text) => text.trim()), 'ohne Auswahl: nur „Auswahl ändern“');
        same([], external, 'ohne Auswahl: kein fremder Dienst');
        await page.locator('[data-cms-consent-page] [data-cms-consent-action="preferences"]').click();
        await page.locator('[data-cms-consent-checkbox="analytics"]').check({ force: true });
        await page.locator('[data-cms-consent-button="save"]').first().click();
        await page.waitForTimeout(400);
        const today = new Date();
        const date = new RegExp(`0?${today.getDate()}\\.0?${today.getMonth() + 1}\\.${today.getFullYear()}`);
        const text = await status();
        check(date.test(text) && /Analytics|Statistik/.test(text), 'einzeln erlaubt: eigene Auswahl mit Datum', text);
        same(2, (await buttons()).length, 'einzeln erlaubt: auch „Einwilligung widerrufen“');
        check(external.some((url) => url.includes('googletagmanager')), 'einzeln erlaubt: der Dienst lädt', external);

        await page.evaluate(() => {
            document.cookie = '_ga=GA1.1.1; path=/';
            document.cookie = '_ga_ABCDE12345=x; path=/';
            document.cookie = 'zw_id=1; path=/';
            document.cookie = 'eigenes=1; path=/';
            document.cookie = 'schutz_id=1; path=/';
            localStorage.setItem('zw_speicher', '1');
            localStorage.setItem('anderes', '1');
        });
        external = [];
        await page.locator('[data-cms-consent-page] [data-cms-consent-action="revoke"]').click();
        await page.waitForTimeout(1200);
        same(['anderes', 'cc_cookie', 'eigenes', 'schutz_id'], (await storage(context, page)).filter((name) => !/^(PHPSESSID|cms_)/.test(name)).sort(), 'widerrufen: löschbare Cookies und Einträge sind weg, andere bleiben');
        same([], external, 'widerrufen: der Dienst lädt nicht mehr');
        same(['Auswahl ändern'], (await buttons()).map((entry) => entry.trim()), 'widerrufen: nichts mehr zu widerrufen');
        check(/Nicht erlaubt/.test(await status()), 'widerrufen: die Seite nennt, was nicht erlaubt ist', await status());
        check(!/Sicherheit|sicherheit/.test(await status()), 'widerrufen: eine nötige Kategorie gilt nicht als abgelehnt', await status());
        await page.goto('/');
        await page.waitForTimeout(300);
        same([], external, 'nächste Seite: weiter ohne Dienst');
        // Ein Cookie, das danach auftaucht, verschwindet beim nächsten Aufruf.
        await page.evaluate(() => { document.cookie = '_ga=GA1.1.2; path=/'; });
        await page.goto('/cookies');
        check(!(await storage(context, page)).includes('_ga'), 'später aufgetauchtes Cookie einer abgelehnten Kategorie verschwindet');
        await context.close();
    }
    // Alles erlauben und alles ablehnen über den Banner
    for (const [button, loads] of [['accept-all', true], ['essential', false]]) {
        external = [];
        const [context, page] = await open();
        await page.goto('/en/cookies');
        const target = page.locator(`[data-cms-consent-button="${button}"]`).first();
        if (!await target.count()) { check(false, `Banner: ${button} fehlt`, await page.locator('[data-cms-consent-button]').evaluateAll((items) => items.map((item) => item.dataset.cmsConsentButton))); continue; }
        await target.click();
        await page.waitForTimeout(500);
        same(loads, external.some((url) => url.includes('googletagmanager')), `${button}: Dienst lädt ${loads ? '' : 'nicht'}`);
        const text = await page.locator('[data-cms-consent-page] [data-cms-consent-status-detail]').textContent();
        check(/Your choice|choice|allowed/i.test(text) && !/Auswahl|erlaubt/.test(text), `${button}: englischer Stand`, text);
        await context.close();
    }

    // T452-83: Gast, angemeldet, gemerktes Gerät
    {
        const [context, page] = await open();
        const guest = await documented(context, page, ['/', '/blog/mit-video', '/contact', '/community', '/search?q=x', '/cms-login'], 'Gast');
        check(guest.has('PHPSESSID'), 'Gast: Sitzung entsteht mit dem Formular', [...guest]);
        await signIn(page, 'mitglied', 'Mitglied-Kennwort-7!');
        const member = await documented(context, page, ['/member', '/member/security', '/'], 'Mitglied mit gemerktem Gerät');
        check(member.has('cms_device') && !member.has('cms_known_device'), 'Mitglied: Gerätecookie ist da, das gemerkte Gerät wie angegeben nicht', [...member]);
        await context.close();
    }
    {
        const [context, page] = await open();
        await signIn(page, process.env.CP_ADMIN, process.env.CP_PASSWORD);
        const names = (await context.cookies()).map((cookie) => cookie.name);
        await page.goto('/cookies');
        const rows = await listed(page);
        check(names.includes('cms_known_device') && names.every((name) => match(name, rows)) && /nicht für Mitglieder/.test(match('cms_known_device', rows).purpose), 'Administrator: gemerktes Gerät steht mit Zweck und Dauer da', names);
        // Vorschau im Cookie-Manager öffnen und einen Dienst bearbeiten
        await page.goto('/admin/cookie-manager');
        const links = await page.locator('[aria-label="Vorschau der Seite"] a').evaluateAll((items) => items.map((item) => item.getAttribute('href')));
        same(['/cookies?cookie_preview=banner', '/cookies?cookie_preview=info', '/cookies?cookie_preview=basic'], links, 'Verwaltung: Vorschau je Zustand');
        const row = page.locator('tr', { hasText: 'Zählwerk' }).first();
        await row.locator('[data-bs-toggle="dropdown"]').click();
        await row.locator('.js-cookie-service-edit').click();
        await page.waitForTimeout(400);
        same(['Counter', '2 Jahre', '2 years', false], await page.evaluate(() => [document.getElementById('serviceNameEn').value, document.getElementById('serviceDuration').value, document.getElementById('serviceDurationEn').value, document.getElementById('serviceNoCookies').checked]), 'Verwaltung: Formular kennt Dauer und englischen Namen');
        for (const width of [1280, 390]) {
            await page.setViewportSize({ width, height: 900 });
            await page.goto('/admin/cookie-manager');
            if (shots) await page.screenshot({ path: `${shots}/admin-${width}.png`, fullPage: true });
            const wide = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
            same(0, Math.max(0, wide), `Verwaltung ${width}: nichts ragt über den Rand`);
            if (axe) {
                await page.evaluate(axe);
                const found = await page.evaluate(async () => (await window.axe.run(document.querySelector('#cms-main') || document)).violations.map((item) => item.id + ': ' + item.nodes.slice(0, 3).map((node) => node.html.slice(0, 120)).join(' | ')));
                same([], found, `Verwaltung ${width}: axe ohne Befund`);
            }
        }
        await context.close();
    }

    // T452-88: Breite, axe, Tastatur, ohne JavaScript
    for (const javaScriptEnabled of [true, false]) {
        for (const width of [1280, 390]) {
            const [context, page] = await open({ javaScriptEnabled, viewport: { width, height: 900 } });
            for (const path of ['/cookies', '/en/cookies']) {
                const label = `${path} ${width}${javaScriptEnabled ? '' : ' ohne JavaScript'}`;
                await page.goto(path);
                if (shots) await page.screenshot({ path: `${shots}/${path.replace(/\//g, '_')}-${width}${javaScriptEnabled ? '' : '-nojs'}.png`, fullPage: true });
                const buttons = await page.locator('[data-cms-consent-page] [data-cms-consent-action]:visible').count();
                const notice = await page.locator('[data-cms-consent-page] noscript').count();
                if (!javaScriptEnabled) {
                    same(0, buttons, `${label}: keine Knöpfe`);
                    check(/JavaScript/.test(await page.locator('[data-cms-consent-page]').innerText()) && await page.locator('[data-cms-consent-page] tbody tr').count() >= 5, `${label}: Hinweis und alle Angaben`, String(notice));
                    continue;
                }
                same(0, await page.evaluate(() => {
                    const limit = document.documentElement.clientWidth;
                    return [...document.querySelectorAll('[data-cms-consent-page] *')].filter((item) => item.getBoundingClientRect().right > limit + 1 && !item.closest('.visually-hidden')).length + Math.max(0, document.documentElement.scrollWidth - limit);
                }), `${label}: nichts ragt über den Rand`);
                if (axe) {
                    await page.evaluate(axe);
                    const found = await page.evaluate(async () => (await window.axe.run(document.querySelector('[data-cms-consent-page]'))).violations.map((item) => item.id + ': ' + item.nodes.slice(0, 3).map((node) => node.html.slice(0, 120)).join(' | ')));
                    same([], found, `${label}: axe ohne Befund`);
                }
                const tree = await page.locator('[data-cms-consent-page]').ariaSnapshot();
                check(/- table "/.test(tree) && /- columnheader/.test(tree) && /- rowheader/.test(tree), `${label}: Tabellen mit Köpfen für Screenreader`, tree.slice(0, 600));
            }
            if (javaScriptEnabled) {
                await page.goto('/cookies');
                await page.locator('[data-cms-consent-button="essential"]').first().click();
                const change = page.locator('[data-cms-consent-page] [data-cms-consent-action="preferences"]');
                await page.keyboard.press('Shift');
                await change.focus();
                const outline = await change.evaluate((item) => { const style = getComputedStyle(item); return style.outlineStyle !== 'none' || style.boxShadow !== 'none'; });
                check(outline, `${width}: Fokus ist sichtbar`);
                await page.keyboard.press('Enter');
                await page.waitForTimeout(300);
                check(await page.locator('[data-cms-consent-checkbox="analytics"]').count() > 0 && await page.evaluate(() => Boolean(document.activeElement.closest('[role="dialog"]'))), `${width}: Auswahl öffnet mit der Tastatur`);
                await page.keyboard.press('Escape');
                await page.waitForTimeout(300);
                check(await change.evaluate((item) => item === document.activeElement), `${width}: Escape führt zum Knopf zurück`);
            }
            await context.close();
        }
    }
    same([], errors, 'keine Fehler und keine Verstöße gegen die CSP');
    await browser.close();
    console.log('fertig');
})().catch((error) => { console.log(String(error && error.stack || error)); process.exit(1); });
