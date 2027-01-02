/*
 * Browserteil der Gruppe view-as: node browser.cjs <Adresse> <Admin> <Nummer des Mitglieds>
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“. CMS_TEST_SHOTS: Ordner für Bildschirmfotos.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, admin, member] = process.argv.slice(2);
const password = process.env.CMS_VIEW_AS_PASSWORD;
const account = `/admin/users?action=edit&id=${member}`;
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: ok ? '' : String(typeof detail === 'string' ? detail : JSON.stringify(detail)).slice(0, 900) }));
const same = (expected, actual, label) => check(JSON.stringify(expected) === JSON.stringify(actual), label, 'erwartet ' + JSON.stringify(expected) + ' | ist ' + JSON.stringify(actual));

function axeSource() {
    try {
        return fs.readFileSync(process.env.CMS_TEST_AXE || require.resolve('axe-core/axe.min.js'), 'utf8');
    } catch {
        return '';
    }
}

async function signIn(browser, options = {}) {
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 }, ...options });
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    await page.goto('/cms-login');
    await page.fill('input[name="username"]', admin);
    await page.fill('input[type="password"]', password);
    await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);
    return page;
}

async function start(page) {
    await page.goto('/admin/users');
    await Promise.all([page.waitForURL(/#view-as$/), page.click(`a[data-view-as][href*="id=${member}#"]`)]);
    await page.fill('#viewAsReason', 'Mitglied meldet eine leere Seite');
    await page.fill('#viewAsPassword', password);
    await Promise.all([page.waitForURL(base + '/'), page.press('#viewAsPassword', 'Enter')]);
}

(async () => {
    const axe = axeSource();
    if (!axe) console.log('axe-core fehlt (CMS_TEST_AXE setzen)');
    const browser = await chromium.launch();
    const page = await signIn(browser);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text())) errors.push(message.text()); });

    const shot = async (name, width) => {
        if (process.env.CMS_TEST_SHOTS) await page.screenshot({ path: `${process.env.CMS_TEST_SHOTS}/ansicht-${name}-${width}.png` });
    };
    const clean = async (selector, label) => {
        if (!axe) return;
        await page.evaluate(axe);
        const found = await page.evaluate(async (include) => (await window.axe.run({ include: [[include]] }, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] })).violations.map((item) => item.id + ': ' + item.nodes.slice(0, 2).map((node) => node.target.join(' ') + ' ' + node.failureSummary).join(' | ')), selector);
        same([], found, `${label}: axe ohne Befund`);
    };
    const wide = () => page.evaluate(() => {
        const limit = document.documentElement.clientWidth;
        return [document.documentElement.scrollWidth - limit, [...document.querySelectorAll('#view-as *, #cms-main *')].filter((item) => item.getBoundingClientRect().right > limit + 1 && !item.closest('.table-responsive, .visually-hidden')).slice(0, 4).map((item) => item.tagName + '.' + item.className)];
    });
    // Liegt etwas über dem Balken oder der Balken über etwas? Gemessen an einem Raster über seiner Fläche, mit und ohne ihn.
    const overlaps = () => page.evaluate(() => {
        const bar = document.getElementById('cms-view-as');
        const rect = bar.getBoundingClientRect();
        const points = [];
        for (const x of [.02, .2, .5, .8, .98]) for (const y of [.1, .5, .9]) points.push([rect.left + rect.width * x, rect.top + rect.height * y]);
        const name = (item) => item.tagName + '.' + item.className;
        const above = points.map(([x, y]) => document.elementFromPoint(x, y)).filter((item) => item && !bar.contains(item)).map(name);
        const below = points.flatMap(([x, y]) => document.elementsFromPoint(x, y)).filter((item) => !bar.contains(item) && !item.contains(bar)).map(name);
        return { top: Math.round(rect.top), above: [...new Set(above)], below: [...new Set(below)], wide: rect.right > document.documentElement.clientWidth + 1 || bar.scrollWidth > bar.clientWidth + 1 };
    });

    for (const width of [1280, 390]) {
        await page.setViewportSize({ width, height: 844 });
        for (const [name, url] of Object.entries({ einstellung: '/admin/user-settings#view-as', konto: account + '#view-as' })) {
            await page.goto(url);
            if (name === 'einstellung') await page.click('#view-as summary');
            await page.evaluate(() => document.getElementById('view-as').scrollIntoView({ block: 'center', behavior: 'instant' }));
            await shot(name, width);
            same([0, []], await wide(), `${name} ${width}: nichts ragt über den Rand`);
            await clean('#view-as', `${name} ${width}`);
        }
        await start(page);
        for (const [name, url] of Object.entries({ start: '/', beitrag: '/blog', dashboard: '/member/dashboard', favoriten: '/member/favorites', gesperrt: '/member/messages', kopf: '/fester-kopf' })) {
            await page.goto(url);
            const at = `${name} ${width}`;
            const state = await overlaps();
            // Ein Theme, das oben Platz für seinen festen Kopf lässt, behält ihn: Der Balken steht darunter.
            same([name === 'kopf' ? 80 : 0, [], false], [state.top, state.above, state.wide], `${at}: Balken steht am Anfang der Seite, nichts liegt darüber, nichts ragt hinaus`);
            if (name === 'kopf') {
                check((await page.evaluate(() => { scrollTo(0, 300); return document.elementFromPoint(20, 20).tagName; })) === 'HEADER', `${at}: nach dem Scrollen gibt der Balken den festen Kopf frei`);
                await page.evaluate(() => scrollTo(0, 0));
            } else {
                same([], state.below, `${at}: der Balken verdeckt nichts`);
            }
            same(['16px', 'rgb(255, 255, 255)', 'visible'], await page.$eval('#cms-view-as p', (item) => [getComputedStyle(item).fontSize, getComputedStyle(item).color, getComputedStyle(item).visibility]), `${at}: eigenes Aussehen trotz Theme`);
            check((await page.$eval('#cms-view-as button', (item) => item.getBoundingClientRect().height)) >= 44, `${at}: Knopf groß genug für Finger`);
            await shot(name, width);
            await clean('#cms-view-as', at);
        }
        // Tastatur: Der erste Tabulator landet auf „Ansicht beenden“, Enter beendet.
        await page.goto('/blog');
        await page.keyboard.press('Tab');
        same('Ansicht beenden', await page.evaluate(() => document.activeElement.textContent), `${width}: erster Halt der Tastatur ist der Knopf`);
        check(await page.evaluate(() => parseFloat(getComputedStyle(document.activeElement).outlineWidth) >= 2), `${width}: Fokus sichtbar`);
        const region = await page.locator('#cms-view-as').ariaSnapshot();
        check(/region "Als Benutzer ansehen"/.test(region) && /button "Ansicht beenden"/.test(region), `${width}: benannter Bereich für Screenreader`, region);
        await Promise.all([page.waitForURL(/\/admin\/users/), page.keyboard.press('Enter')]);
        check(/Die Ansicht ist beendet/.test(await page.locator('#cms-main').innerText()), `${width}: Meldung nach dem Ende`);
        for (const [name, url] of Object.entries({ protokoll: '/admin/view-as-log', filter: '/admin/view-as-log?state=running&target=x' })) {
            await page.goto(url);
            same([0, []], await wide(), `${name} ${width}: nichts ragt über den Rand`);
            await shot(name, width);
            await clean('#cms-main', `${name} ${width}`);
        }
        await page.goto('/admin/view-as-log');
        await Promise.all([page.waitForNavigation(), page.click('tr[data-view] a')]);
        check(await page.locator('tr[data-result="blocked"]').count() > 0, `${width}: Einzelansicht nennt gesperrte Aufrufe`);
        same([0, []], await wide(), `einzeln ${width}: nichts ragt über den Rand`);
        await shot('einzeln', width);
        await clean('#cms-main', `einzeln ${width}`);
    }

    // ── Menü des Themes liegt auf dem Handy über dem Balken, die Uhr läuft ────
    await start(page);
    check(await page.evaluate(() => document.getElementById('cms-view-as').classList.contains('is-low')), 'ohne festen Kopf gibt der Balken die oberste Ebene frei');
    await page.clock.install();
    await page.goto('/blog');
    await page.clock.runFor(14 * 60000);
    check(/Noch [12] Minuten?/.test(await page.locator('#cms-view-as').innerText()), 'Restzeit zählt herunter', await page.locator('#cms-view-as').innerText());
    await page.clock.runFor(2 * 60000);
    same([1, 0], [await page.locator('#cms-view-as [role="status"]').count(), await page.locator('#cms-view-as [data-until]').count()], 'Ablauf wird angesagt');
    await Promise.all([page.waitForURL(/\/admin\/users/), page.click('#cms-view-as button')]);
    same([], errors, 'keine Skriptfehler, keine CSP-Verstöße');

    // ── Ohne JavaScript ─────────────────────────────────────────────────────
    const plain = await signIn(browser, { javaScriptEnabled: false, viewport: { width: 390, height: 844 } });
    await start(plain);
    check(/Noch 15 Minuten \(bis \d\d:\d\d Uhr\)/.test(await plain.locator('#cms-view-as').innerText()), 'ohne JavaScript: Restzeit mit Uhrzeit');
    await plain.goto('/fester-kopf');
    await Promise.all([plain.waitForURL(/\/admin\/users/), plain.click('#cms-view-as button')]);
    check(/Die Ansicht ist beendet/.test(await plain.locator('#cms-main').innerText()), 'ohne JavaScript, mit festem Kopf des Themes: beendet');

    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(String(error && error.stack || error));
    process.exit(1);
});
