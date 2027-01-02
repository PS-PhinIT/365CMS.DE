/*
 * Browserteil der Gruppe invoice-admin: node browser.cjs <Adresse> <Benutzer> <Passwort> <Bestellung mit fehlendem Land> <Mitglied> <dessen Passwort>
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, user, password, order, member, memberPassword] = process.argv.slice(2);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: ok ? '' : String(typeof detail === 'string' ? detail : JSON.stringify(detail)).slice(0, 1500) }));
const same = (expected, actual, label) => check(JSON.stringify(expected) === JSON.stringify(actual), label, 'erwartet ' + JSON.stringify(expected) + ' | ist ' + JSON.stringify(actual));
const errors = [];
let axe = '';
try {
    axe = fs.readFileSync(process.env.CMS_TEST_AXE || require.resolve('axe-core/axe.min.js'), 'utf8');
} catch {
    console.log('axe-core fehlt (CMS_TEST_AXE setzen)');
}

/** Seite bei beiden Breiten: kein Überlauf, axe ohne Fund. */
async function look(page, name, root) {
    for (const width of [1280, 390]) {
        await page.setViewportSize({ width, height: 900 });
        await page.waitForTimeout(300);
        same(0, await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth)), `${name} ${width}: Seite scrollt nicht seitlich`);
        if (axe) {
            await page.evaluate(axe);
            const found = await page.evaluate(async (selector) => (await window.axe.run(selector, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] })).violations.map((item) => `${item.id}: ${item.nodes.slice(0, 3).map((node) => node.html.slice(0, 200)).join(' / ')}`), root);
            same([], found, `${name} ${width}: axe ohne Fund`);
        }
        if (process.env.CMS_TEST_SHOTS) {
            await page.screenshot({ path: `${process.env.CMS_TEST_SHOTS}/${name.replace(/\W+/g, '-')}-${width}.png`, fullPage: true });
        }
    }
    await page.setViewportSize({ width: 1280, height: 900 });
}
const press = async (page, selector) => { await page.focus(selector); await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]); };

(async () => {
    const browser = await chromium.launch();
    try {
        const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 } });
        const page = await context.newPage();
        page.setDefaultTimeout(20000);
        page.on('pageerror', (error) => errors.push(error.message));
        page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text())) errors.push(message.text()); });
        const login = async (name, secret) => {
            await page.goto('/cms-login');
            await page.fill('form input[type="text"], form input[type="email"]', name);
            await page.fill('form input[type="password"]', secret);
            await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
        };
        await login(user, password);

        await page.goto('/admin/invoices');
        await look(page, 'Rechnungen', '.page-body');
        await press(page, '#e-rechnung button[value="einvoice_check"]');
        check((await page.textContent('.page-body')).includes('Alle Angaben sind da'), 'Angaben prüfen per Tastatur', await page.textContent('.page-body'));
        await page.selectOption('#invEinvoiceMode', 'business');
        await press(page, '#e-rechnung button.btn-primary');
        check((await page.textContent('.page-body')).includes('Gespeichert. E-Rechnungen'), 'eingeschaltet per Tastatur');

        await page.goto(`/admin/invoices?create=${order}`);
        await look(page, 'Formular', '.page-body');
        same('invCustomer_country', await page.evaluate(() => { const link = document.querySelector('#rechnung-angaben .alert a'); return link && link.hash.slice(1); }), 'fehlende Angabe verweist auf ihr Feld');
        await page.fill('#invCustomer_country', 'Deutschland');
        await press(page, '#rechnung-angaben button[value="preview"]');
        same(['Deutschland', true], [await page.inputValue('#invCustomer_country'), (await page.textContent('.page-body')).includes('Die Angaben sind vollständig.')], 'geprüft, Eingabe bleibt');
        await press(page, '#rechnung-angaben .card-footer .btn-primary');
        same([null, false], [new URL(page.url()).searchParams.get('create'), await page.isVisible('#rechnung-angaben')], 'nach dem Erstellen ist das Formular zu');
        check((await page.textContent('.page-body')).includes('Rechnung erstellt: '), 'Rechnung erstellt', await page.textContent('.page-body'));

        await page.selectOption('#invFormatFilter', 'zugferd');
        await press(page, '[role="search"] button[type="submit"]');
        same('zugferd', new URL(page.url()).searchParams.get('einvoice'), 'gefiltert');
        await page.click('details summary:has-text("Stornieren")');
        await page.click('a[href*="reissue="]');
        await page.waitForSelector('#invFormReason');
        await look(page, 'Neu ausstellen', '.page-body');
        await page.fill('#invFormReason', 'Testgrund');
        await press(page, '#rechnung-angaben .btn-danger');
        check((await page.textContent('.page-body')).includes('neu ausgestellt: ') && !page.url().includes('reissue='), 'neu ausgestellt, Formular zu', page.url());
        await context.clearCookies();
        await login(member, memberPassword);
        await page.goto('/member/invoices');
        check((await page.textContent('body')).includes('ZUGFeRD'), 'Mitgliederseite zeigt E-Rechnungen');
        await look(page, 'Mitgliederseite', 'section[aria-labelledby="member-invoices-title"]');
        same([], errors, 'keine Fehler im Browser');
    } finally {
        await browser.close();
    }
    console.log('fertig');
})().catch((error) => { console.error(error); process.exit(1); });
