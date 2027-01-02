/*
 * Browserteil der Gruppe list-views: node browser.cjs <Adresse> <Listen als JSON> [Ordner für Bilder]
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, lists, shots] = process.argv.slice(2);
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
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 } });
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text())) errors.push(message.text()); });

    await page.goto('/cms-login');
    await page.fill('input[name="username"]', 'admin');
    await page.fill('input[type="password"]', process.env.CMS_LISTS_PASSWORD);
    await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);

    const inspect = async (name, width, full = true) => {
        same([0, []], await page.evaluate(() => {
            const limit = document.documentElement.clientWidth;
            const wide = [...document.querySelectorAll('#listViews, #listViews *')].filter((item) => {
                const box = item.getBoundingClientRect();
                return box.width > 0 && (box.right > limit + 1 || box.left < -1) && !item.closest('.visually-hidden');
            }).slice(0, 4);
            return [Math.max(0, document.documentElement.scrollWidth - limit), wide.map((item) => item.tagName + '.' + item.className)];
        }), `${name} ${width}: nichts ragt über den Rand`);
        if (axe && full) {
            // Am Seitenanfang, sonst verdeckt die feste Kopfleiste Teile der Liste.
            await page.evaluate(() => window.scrollTo(0, 0));
            await page.evaluate(axe);
            same([], await page.evaluate(async () => (await window.axe.run(document.querySelector('#listViews').parentElement, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] })).violations.map((item) => item.id + ': ' + item.nodes.slice(0, 2).map((node) => node.target.join(' ') + ' ' + node.failureSummary).join(' | '))), `${name} ${width}: axe ohne Befund`);
        }
        if (shots) await page.evaluate(() => document.querySelector('#listViews').scrollIntoView());
        if (shots) await page.screenshot({ path: `${shots}/lists-${name}-${width}.png` });
    };
    for (const width of [1280, 390]) {
        await page.setViewportSize({ width, height: 900 });
        for (const [key, url] of Object.entries(JSON.parse(lists))) {
            const name = key.replace(':', '-');
            const join = url.includes('?') ? '&' : '?';
            await page.goto(url);
            const menus = page.locator('#listViews .list-views__bar > details');
            await page.evaluate(() => document.querySelector('#listViews').scrollIntoView());
            for (let index = 0; index < await menus.count(); index++) {
                await menus.nth(index).locator('summary').first().click();
                same(1, await page.locator('#listViews .list-views__bar > details[open]').count(), `${name} ${width}: nur ein Menü offen (${index + 1})`);
                // Die Menüs sind überall gleich gebaut: axe bei den Beiträgen für jedes, sonst für das letzte.
                await inspect(`${name}-menue${index + 1}`, width, key === 'posts' || index === await menus.count() - 1);
            }
            await page.goto(url + join + 'views=manage');
            await page.evaluate(() => document.querySelector('#listViews').scrollIntoView());
            await inspect(`${name}-verwalten`, width);
        }
    }

    // ── Nur mit der Tastatur: speichern, sortieren, Spalten wählen ─────────
    await page.goto('/admin/posts?status=draft');
    await page.locator('#listViews summary').first().focus();
    await page.keyboard.press('Enter');
    for (let step = 0; step < 12 && !(await page.evaluate(() => document.activeElement.id === 'listViewsName')); step++) await page.keyboard.press('Tab');
    await page.keyboard.type('Per Tastatur');
    await Promise.all([page.waitForURL(/view=\d+/), page.keyboard.press('Enter')]);
    check((await page.locator('#listViews [role="status"]').first().innerText()).includes('Per Tastatur'), 'Ansicht mit der Tastatur gespeichert, Meldung steht da');
    const head = page.locator('#postsListingTable thead a').first();
    await head.focus();
    same(true, await head.evaluate((item) => { const style = getComputedStyle(item); return item.matches(':focus-visible') && (style.outlineStyle !== 'none' || style.boxShadow !== 'none'); }), 'Fokus am Tabellenkopf sichtbar');
    await Promise.all([page.waitForURL(/sort=title/), page.keyboard.press('Enter')]);
    same('ascending', await page.locator('#postsListingTable th[aria-sort]').getAttribute('aria-sort'), 'Kopf sortiert mit der Eingabetaste');

    // ── Filter und Mehrfachauswahl mit Skript behalten die Ansicht ─────────
    const view = new URL(page.url()).searchParams.get('view');
    await Promise.all([page.waitForURL((url) => url.searchParams.get('status') === ''), page.selectOption('#statusFilter', '')]);
    same(view, new URL(page.url()).searchParams.get('view'), 'Filter „alle“ neben der Ansicht');
    await page.locator('#postsListingTable tbody input[type="checkbox"]').first().check();
    await page.locator('#postsListingTable tbody input[type="checkbox"]').nth(1).check();
    check(await page.locator('#bulkFormPosts').evaluate((form) => new FormData(form).getAll('ids[]').length === 2 || document.querySelectorAll('#postsListingTable tbody input:checked').length === 2), 'zwei Zeilen ausgewählt');

    await page.goto('/admin/users?sort=name');
    await Promise.all([page.waitForURL((url) => url.searchParams.get('role') === 'author'), page.selectOption('select[name="role"]', 'author')]);
    same('name', new URL(page.url()).searchParams.get('sort'), 'Benutzer: Filter behält die Sortierung');

    same([], errors, 'keine Skriptfehler, keine CSP-Verstöße');
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(String(error && error.stack || error));
    process.exit(1);
});
