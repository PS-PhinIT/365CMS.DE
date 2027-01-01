/*
 * Browserteil der Verwaltung in der Gruppe download-github: node verwaltung.cjs <Adresse> <Angaben als JSON>
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, json] = process.argv.slice(2);
const data = JSON.parse(json);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: ok ? '' : String(typeof detail === 'string' ? detail : JSON.stringify(detail)).slice(0, 900) }));
const same = (expected, actual, label) => check(JSON.stringify(expected) === JSON.stringify(actual), label, 'erwartet ' + JSON.stringify(expected) + ' | ist ' + JSON.stringify(actual));
const errors = [];
const foreign = [];

function axeSource() {
    try {
        return fs.readFileSync(process.env.CMS_TEST_AXE || require.resolve('axe-core/axe.min.js'), 'utf8');
    } catch {
        console.log('axe-core fehlt (CMS_TEST_AXE setzen)');
        return '';
    }
}
const axe = axeSource();

async function open(browser, options = {}) {
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 }, ...options });
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text())) errors.push(message.text()); });
    page.on('request', (request) => { if (/^https?:/.test(request.url()) && !request.url().startsWith(base)) foreign.push(request.url()); });
    const [user, password] = process.env.CMS_GITHUB_ADMIN.split('\n');
    await page.goto('/cms-login');
    await page.fill('input[name="username"]', user);
    await page.fill('input[type="password"]', password);
    await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);
    return page;
}

async function look(page, name) {
    await page.waitForSelector('#cms-main');
    for (const width of [1280, 390]) {
        await page.setViewportSize({ width, height: 900 });
        await page.waitForTimeout(400);
        const overflow = await page.evaluate(() => {
            const limit = document.documentElement.clientWidth;
            return [...document.querySelectorAll('#cms-main *')].filter((item) => item.getBoundingClientRect().right > limit + 1 && !item.closest('.table-responsive, .visually-hidden, [hidden]')).slice(0, 4).map((item) => item.tagName + '.' + item.className);
        });
        same([], overflow, `${name} ${width}: nichts ragt über den Rand`);
        if (axe) {
            await page.evaluate(axe);
            const found = await page.evaluate(async () => (await window.axe.run('#cms-main', { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] })).violations.map((item) => `${item.id}: ${item.nodes.slice(0, 2).map((node) => node.html.slice(0, 160)).join(' / ')}`));
            same([], found, `${name} ${width}: axe ohne Fund`);
        }
    }
    await page.setViewportSize({ width: 1280, height: 900 });
}

(async () => {
    const browser = await chromium.launch();
    const page = await open(browser);
    const tab = '/admin/downloads?tab=connections';
    const count = () => page.locator('[data-dl-select-count]').textContent();

    for (const [name, address] of Object.entries({
        'Übersicht': tab,
        'Verbinden': `${tab}&action=connect&category=${data.kategorie}`,
        'Verbindung': `${tab}&source=${data.quelle}`,
        'Bericht': `${tab}&source=${data.quelle}&run=${data.lauf}`,
        'Kategorien': '/admin/downloads?tab=categories',
        'Editor': `/admin/downloads?action=edit&id=${data.download}`,
        'Versionen': `/admin/downloads?action=edit&id=${data.download}&section=versions`,
        'Bildvorschläge': `/admin/downloads?action=edit&id=${data.download}&section=images&suggest=1`,
        'Einstellungen': '/admin/downloads?tab=settings',
    })) {
        await page.goto(address);
        await look(page, name);
    }

    // Verbinden mit der Tastatur
    await page.goto(`${tab}&action=connect&category=${data.kategorie}`);
    await page.fill('input[name="address"]', 'https://github.com/anna/browser');
    await page.keyboard.press('Enter');
    await page.waitForSelector('[data-dl-select]');
    await look(page, 'Auswahl');

    // Auswahl: Leertaste, Ordner öffnen, Fokus, Zahl wird vorgelesen
    await page.locator('input[name="paths[]"][value="a"]').focus();
    await page.keyboard.press('Space');
    same('1 von höchstens 200 ausgewählt', await count(), 'Zahl folgt ohne Neuladen');
    same('status', await page.getAttribute('[data-dl-select-count]', 'role'), 'und wird vorgelesen');
    await page.locator('button[name="go"][value="viele"]').focus();
    await page.keyboard.press('Enter');
    await page.waitForURL(/folder=viele/);
    await page.waitForSelector('[data-dl-select-all]');
    same('dlFolder', await page.evaluate(() => document.activeElement.id), 'Fokus auf der Überschrift des Ordners');
    same('1 von höchstens 200 ausgewählt', await count(), 'Auswahl bleibt beim Öffnen');
    await page.locator('[data-dl-select-all]').focus();
    await page.keyboard.press('Space');
    same('32 von höchstens 200 ausgewählt', await count(), 'alle auf dieser Seite');
    await page.locator('input[name="paths[]"][value="viele/x"]').click();
    check(await page.evaluate(() => document.querySelector('[data-dl-select-all]').indeterminate), 'teilweise ausgewählt');
    await page.fill('#dsSearch', 'datei01');
    await page.keyboard.press('Enter');
    await page.waitForURL(/q=datei01/);
    same([1, '31 von höchstens 200 ausgewählt'], [await page.locator('input[name="paths[]"]:checked').count(), await count()], 'Eingabetaste in der Suche sucht');
    await page.locator('button[name="next"]').click();
    await page.waitForURL(/step=preview/);
    await look(page, 'Vorschau');

    // Die Eingabetaste im Titel entfernt nichts.
    await page.locator('input[name$="[title]"]').first().fill('Aus dem Browser');
    await page.keyboard.press('Enter');
    await page.waitForLoadState('load');
    await page.waitForTimeout(300);
    same(['Aus dem Browser', 'Einträge: 31'], [await page.locator('input[name$="[title]"]').first().inputValue(), (await page.locator('.card-header .badge').textContent()).trim()], 'Eingabetaste im Titel behält alle Zeilen');
    await page.locator('button[name="create"]').click();
    await page.waitForURL(/step=create/);
    await page.waitForSelector('text=Angelegt', { timeout: 60000 });
    await page.waitForFunction(() => !document.querySelector('[data-dl-job]'), null, { timeout: 60000 });
    check((await page.textContent('#cms-main')).includes('31 von 31 Einträgen bearbeitet.'), 'Etappen laufen von selbst bis zum Ende', await page.textContent('#cms-main'));
    await look(page, 'Anlage');

    // „Jetzt abgleichen“ und gemeldete Änderung übernehmen
    await page.goto(`${tab}&source=${data.quelle}`);
    await page.locator('input[name^="accept["]').first().focus();
    await page.keyboard.press('Space');
    await page.locator('form:has(input[name="accepting"]) button[type="submit"]').focus();
    await page.keyboard.press('Enter');
    await page.waitForURL(/run=/);
    check((await page.textContent('#cms-main')).includes('Aktualisiert'), 'Änderung übernommen');
    await page.goto(`/admin/downloads?action=edit&id=${data.download}`);
    await page.fill('textarea[name="summary"]', 'Mein Text');
    await page.locator('form:has(textarea[name="summary"]) button[type="submit"]').last().click();
    await page.waitForSelector('button[form="dlFollow_summary"]');
    await look(page, 'Editor mit eigener Änderung');
    await page.locator('button[form="dlFollow_summary"]').focus();
    await page.keyboard.press('Enter');
    await page.waitForSelector('button[form="dlFollow_summary"]', { state: 'detached' });
    check(true, '„Wieder von GitHub übernehmen“ mit der Tastatur');

    // Bildvorschlag übernehmen
    await page.goto(`/admin/downloads?action=edit&id=${data.download}&section=images&suggest=1`);
    await page.locator('input[name="cover"][value="a/eins.png"]').check();
    await page.waitForFunction(() => { const image = document.querySelector('.cms-dl-suggestions img'); image.scrollIntoView(); return image.complete && image.naturalWidth > 0; });
    await page.locator('form:has(input[name="shots[]"]) button[type="submit"]').click();
    await page.waitForSelector('#dlCoverPreview img');
    check(/^\/uploads\//.test(await page.inputValue('#dlCoverPath')), 'Bildvorschlag als Download-Bild übernommen');

    // Kategorie mit Verbindung löschen: Rückfrage vom Server
    await page.goto('/admin/downloads?tab=categories');
    await page.locator(`form:has(input[name="action"][value="delete_category"]):has(input[name="category_id"][value="${data.kategorie}"]) button`).click();
    await page.waitForSelector('[data-bulk-confirm]');
    await look(page, 'Rückfrage zur Kategorie');

    // Ohne JavaScript
    const plain = await open(browser, { javaScriptEnabled: false });
    await plain.goto(`${tab}&source=${data.quelle}&step=select`);
    check(!(await plain.locator('[data-dl-select-all]').isVisible()), 'ohne JavaScript kein Kästchen ohne Wirkung');
    await plain.locator('input[name="paths[]"][value="c"]').focus();
    await plain.keyboard.press('Space');
    await plain.locator('button[name="go"][value="d"]').focus();
    await plain.keyboard.press('Enter');
    await plain.waitForURL(/folder=d/);
    same('1 von höchstens 200 ausgewählt', await plain.locator('[data-dl-select-count]').textContent(), 'ohne JavaScript bleibt die Auswahl beim Öffnen');
    await plain.locator('button[name="next"]').click();
    await plain.waitForURL(/step=preview/);
    await plain.locator('button[name="create"]').click();
    await plain.waitForURL(/step=create/);
    check((await plain.textContent('#cms-main')).includes('1 von 1 Einträgen bearbeitet.'), 'ohne JavaScript angelegt');

    same([], foreign, 'kein Aufruf außerhalb des eigenen Servers');
    same([], errors, 'keine Skriptfehler, CSP hält');
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(String(error && error.stack ? error.stack : error));
    process.exit(1);
});
