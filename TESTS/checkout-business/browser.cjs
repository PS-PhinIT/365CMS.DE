/*
 * Browserteil der Gruppe checkout-business: node browser.cjs <Adresse> [spalten]
 * Mit „spalten“ nur die Breite von Formular und Übersicht, bei jeder Einstellung der E-Rechnung.
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const base = process.argv[2];
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: ok ? '' : String(typeof detail === 'string' ? detail : JSON.stringify(detail)).slice(0, 1500) }));
const same = (expected, actual, label) => check(JSON.stringify(expected) === JSON.stringify(actual), label, 'erwartet ' + JSON.stringify(expected) + ' | ist ' + JSON.stringify(actual));
const errors = [];
let axe = '';
try {
    axe = fs.readFileSync(process.env.CMS_TEST_AXE || require.resolve('axe-core/axe.min.js'), 'utf8');
} catch {
    console.log('axe-core fehlt (CMS_TEST_AXE setzen)');
}

async function open(browser, options = {}) {
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 }, ...options });
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text())) errors.push(message.text()); });
    await page.goto('/orders.php?plan=1');
    return page;
}

/** Kasse bei beiden Breiten: kein Überlauf, axe ohne Fund. */
async function look(page, name) {
    for (const width of [1280, 390]) {
        await page.setViewportSize({ width, height: 900 });
        await page.waitForTimeout(300);
        const overflow = await page.evaluate(() => {
            const limit = document.documentElement.clientWidth;
            return [...document.querySelectorAll('.checkout-container, .checkout-container *')].filter((item) => item.getBoundingClientRect().right > limit + 1).slice(0, 4).map((item) => item.tagName + '.' + item.className);
        });
        same([], overflow, `${name} ${width}: nichts ragt über den Rand`);
        const small = await page.evaluate(() => [...document.querySelectorAll('.checkout-fieldset label.checkout-choice, .checkout-field input.form-control')].filter((item) => item.offsetParent && item.getBoundingClientRect().height < 24).length);
        same(0, small, `${name} ${width}: Bedienelemente groß genug`);
        if (axe) {
            await page.evaluate(axe);
            const found = await page.evaluate(async () => (await window.axe.run('.checkout-container', { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] })).violations.map((item) => `${item.id}: ${item.nodes.slice(0, 2).map((node) => node.html.slice(0, 200)).join(' / ')}`));
            same([], found, `${name} ${width}: axe ohne Fund`);
        }
        if (process.env.CMS_TEST_SHOTS) {
            await page.screenshot({ path: `${process.env.CMS_TEST_SHOTS}/${name.replace(/\W+/g, '-')}-${width}.png`, fullPage: true });
        }
    }
    await page.setViewportSize({ width: 1280, height: 900 });
}

async function address(page) {
    for (const [name, value] of Object.entries({ first_name: 'Erika', last_name: 'Muster', address: 'Hauptstraße 1', zip: '12345', city: 'Musterstadt' })) {
        await page.fill(`[name="${name}"]`, value);
    }
    await page.fill('.checkout-container [name="email"]', 'browser@example.test');
}
/** Auswahl per Tastatur: Ohne JavaScript wartet Playwright beim Klicken vergeblich auf ein ruhendes Element. */
const choose = async (page, type) => { await page.focus(`[name="customer_type"][value="${type}"]`); await page.keyboard.press('Space'); };
const business = '[data-checkout-business]';
const submit = async (page) => { await page.focus('.checkout-form-section button[type="submit"]'); await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]); };
const thanks = async (page, label) => check((await page.textContent('.checkout-container')).includes('Vielen Dank für Ihre Bestellung'), label, await page.textContent('.checkout-container'));
const describedBy = (page, name) => page.evaluate((field) => {
    const item = document.querySelector(`[name="${field}"]`);
    return (item.getAttribute('aria-describedby') || '').split(' ').filter((id) => id.startsWith('checkout-error-')).map((id) => document.getElementById(id).textContent).join(' ');
}, name);

/** Breite von Formular und Übersicht, mit dem Standard-Theme, mit Regeln anderer Themes und in einem breiten Inhaltsbereich. */
async function columns(browser) {
    const themes = {
        'Standard-Theme': '',
        'Theme mit den alten Spalten': '.checkout-grid{display:grid;grid-template-columns:1fr 350px;gap:40px}',
        'Theme mit Breiten in Prozent': '.checkout-form-section{width:60%}.checkout-summary-section{width:40%}',
        'Theme mit eigener Spalte': '.checkout-grid{grid-template-columns:1fr !important}',
        'Theme mit Blöcken': '.checkout-grid{display:block !important}',
    };
    for (const [name, css] of Object.entries(themes)) {
        const page = await (await browser.newContext({ baseURL: base })).newPage();
        page.on('console', (message) => { if (/Content Security Policy/.test(message.text())) errors.push(message.text()); });
        await page.route('**/orders.php*', async (route) => {
            const response = await route.fetch();
            const body = await response.text();
            const nonce = (body.match(/nonce="([^"]+)"/) || [])[1];
            await route.fulfill({ response, body: body.replace('</head>', `<style nonce="${nonce}">${css}</style></head>`) });
        });
        for (const width of [390, 768, 1280, 1600]) {
            await page.setViewportSize({ width, height: 900 });
            await page.goto('/orders.php?plan=1');
            const seen = await page.evaluate(() => {
                const size = (selector) => Math.round(document.querySelector(selector).getBoundingClientRect().width);
                const limit = document.documentElement.clientWidth;
                return { form: size('.checkout-form-section'), zip: size('[name="zip"]'), over: [...document.querySelectorAll('.checkout-container *')].filter((item) => item.getBoundingClientRect().right > limit + 1).length };
            });
            check(seen.form >= (width < 400 ? 260 : 420) && seen.zip >= 60 && seen.over === 0, `${name} ${width}: Formular breit genug, nichts ragt über den Rand`, seen);
        }
        if (css === '') {
            // Gibt ein Theme dem Inhalt mehr Platz, stehen Formular und Übersicht nebeneinander.
            const wide = await page.evaluate(() => {
                for (let item = document.querySelector('.checkout-container').parentElement; item && item !== document.body; item = item.parentElement) { item.style.maxWidth = 'none'; item.style.display = 'block'; }
                const box = (selector) => document.querySelector(selector).getBoundingClientRect();
                return [Math.round(box('.checkout-form-section').top - box('.checkout-summary-section').top), box('.checkout-form-section').width >= 420, box('.checkout-summary-section').width >= 280, box('.checkout-form-section').width > box('.checkout-summary-section').width];
            });
            same([0, true, true, true], wide, 'breiter Inhaltsbereich: Übersicht neben dem Formular');
        }
        await page.context().close();
    }
    same([], errors, 'keine Meldung der CSP');
}

(async () => {
    const browser = await chromium.launch();
    try {
        if (process.argv[3] === 'spalten') {
            await columns(browser);
            console.log('fertig');
            return;
        }
        // Mit JavaScript: Unternehmen
        let page = await open(browser);
        same(false, await page.isVisible(business), 'mit JavaScript: Angaben zum Unternehmen zuerst ausgeblendet');
        await look(page, 'mit JavaScript, leer');
        await page.focus('[name="customer_type"][value="business"]');
        await page.keyboard.press('Space');
        same([true, true, false], [await page.isVisible(business), await page.evaluate(() => document.querySelector('[name="company"]').required), await page.isVisible('[data-checkout-business-note]')], 'Unternehmen per Tastatur gewählt: Felder sichtbar, Firma Pflicht, Hinweis für Privatpersonen entfällt');
        await address(page);
        await page.click('.checkout-form-section button[type="submit"]');
        same('company', await page.evaluate(() => document.activeElement.name), 'ohne Firma schickt der Browser nicht ab');
        await page.fill('[name="company"]', 'Muster GmbH');
        await page.fill('[name="vat_id"]', 'DE12');
        await page.check('[name="xrechnung"]');
        same(true, await page.evaluate(() => document.querySelector('[name="buyer_reference"]').required), 'XRechnung: Referenz Pflicht');
        await page.selectOption('[name="country"]', 'AT');
        same([false, false], [await page.isVisible('[name="xrechnung"]'), await page.evaluate(() => document.querySelector('[name="buyer_reference"]').required)], 'Österreich: kein Wunsch XRechnung, Referenz freiwillig');
        await page.selectOption('[name="country"]', 'DE');
        await page.check('[name="customer_type"][value="private"]');
        same(false, await page.isVisible(business), 'Privatperson: Angaben zum Unternehmen ausgeblendet');
        await page.check('[name="customer_type"][value="business"]');
        same(['Muster GmbH', 'DE12', true], [await page.inputValue('[name="company"]'), await page.inputValue('[name="vat_id"]'), await page.isChecked('[name="xrechnung"]')], 'Eingaben überstehen das Umschalten');
        await page.fill('[name="buyer_reference"]', '04011000-12345-34');
        await submit(page);
        same(['vat_id', 'true', true], [await page.evaluate(() => document.activeElement.name), await page.getAttribute('[name="vat_id"]', 'aria-invalid'), (await describedBy(page, 'vat_id')).startsWith('Diese USt-IdNr. ist nicht richtig geschrieben.')], 'falsche USt-IdNr.: Fokus und Meldung am Feld');
        same(['Muster GmbH', '04011000-12345-34', 'Musterstadt', true], [await page.inputValue('[name="company"]'), await page.inputValue('[name="buyer_reference"]'), await page.inputValue('[name="city"]'), await page.isVisible(business)], 'Eingaben bleiben nach dem Fehler');
        await look(page, 'mit JavaScript, Fehler');
        await page.fill('[name="vat_id"]', 'de 123 456 789');
        await submit(page);
        await thanks(page, 'Unternehmen mit JavaScript bestellt');

        // Mit JavaScript: Privatperson, nachdem schon Angaben zum Unternehmen eingetragen waren
        page = await open(browser);
        await page.check('[name="customer_type"][value="business"]');
        await page.fill('[name="company"]', 'Muster GmbH');
        await page.fill('[name="vat_id"]', 'falsch');
        await page.check('[name="customer_type"][value="private"]');
        await address(page);
        await submit(page);
        await thanks(page, 'Privatperson mit JavaScript bestellt');

        // Ohne JavaScript
        page = await open(browser, { javaScriptEnabled: false });
        same([true, true], [await page.isVisible(business), await page.isVisible('[data-checkout-business-note]')], 'ohne JavaScript: alle Felder und der Hinweis sichtbar');
        await address(page);
        await choose(page, 'business');
        await page.fill('[name="vat_id"]', 'ATU12345678');
        await page.selectOption('[name="country"]', 'AT');
        await submit(page);
        same(['Bitte geben Sie Ihre Firma an.', 'ATU12345678', 'AT', true], [await page.textContent('#checkout-error-company'), await page.inputValue('[name="vat_id"]'), await page.inputValue('[name="country"]'), await page.isChecked('[name="customer_type"][value="business"]')], 'ohne JavaScript: Firma fehlt, Eingaben bleiben');
        await page.fill('[name="company"]', 'Muster GmbH');
        await submit(page);
        await thanks(page, 'Unternehmen ohne JavaScript bestellt');
        page = await open(browser, { javaScriptEnabled: false });
        await address(page);
        await choose(page, 'private');
        await submit(page);
        await thanks(page, 'Privatperson ohne JavaScript bestellt');
        same([], errors, 'keine Skriptfehler, keine Meldung der CSP');
    } finally {
        await browser.close();
    }
    console.log('fertig');
})().catch((error) => { console.log(String(error.stack || error)); process.exit(1); });
