/*
 * Browserteil der Gruppe content-access-admin: node browser.cjs <Adresse> <seiten|tastatur|englisch> <Nummern als JSON> [Ordner für Bilder]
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
    const audit = async (page, label, scope = '.page-body') => {
        same(0, await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth)), `${label}: nichts ragt über den Rand`);
        if (axe) {
            await page.evaluate(axe);
            same([], await page.evaluate(async (selector) => (await window.axe.run(document.querySelector(selector) || document.body, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] })).violations.map((item) => item.id + ': ' + item.nodes.map((node) => node.target.join(' ')).slice(0, 4).join(' | ')), scope), `${label}: axe ohne Befund`);
        }
        if (shots) await page.screenshot({ path: `${shots}/access-${label.replace(/[^a-z0-9]+/gi, '-')}.png`, fullPage: true });
    };
    const admin = JSON.parse(process.env.CMS_RIGHTS_ADMIN);
    const pages = {
        liste: '/admin/access-rules', formular: '/admin/access-rules?new=plan', regel: `/admin/access-rules?rule=${ids.regel}`, loeschen: `/admin/access-rules?delete=${ids.regel}`,
        kategorie: `/admin/access-rules?category=${ids.kategorie}`, typ: '/admin/access-rules?type=post',
    };
    const editors = { post: `/admin/posts?action=edit&id=${ids.post}`, page: `/admin/pages?action=edit&id=${ids.page}`, projekt: `/admin/content-entries?type=projekt&action=edit&id=${ids.projekt}` };

    if (part === 'seiten') {
        const page = await login(...admin);
        for (const width of [1280, 390]) {
            await page.setViewportSize({ width, height: 900 });
            for (const [name, url] of Object.entries(pages)) {
                await page.goto(url);
                await audit(page, `${name} ${width}`);
            }
            await page.goto(pages.regel);
            await page.check('input[name="logged_in"]');
            await Promise.all([page.waitForNavigation(), page.click('#accessRuleForm button[type="submit"]')]);
            check(/3 Inhalte werden für mehr Personen lesbar/.test(await page.locator('#accessConfirm').innerText()), `Rückfrage ${width}`);
            await audit(page, `rueckfrage ${width}`);
            for (const [type, url] of Object.entries(editors)) {
                await page.goto(url);
                await page.locator('#contentAccessCard > summary').scrollIntoViewIfNeeded();
                check(/Nur Premium/.test(await page.locator('#contentAccessCard > summary').innerText()), `${type} ${width}: Karte zugeklappt nennt die Regel`);
                await page.locator('#contentAccessCard > summary').click();
                await page.locator('#contentAccessCard details summary').click();
                await page.waitForTimeout(400);
                await audit(page, `karte ${type} ${width}`, '#contentAccessCard');
            }
            await page.goto('/admin/posts?access=rules');
            await audit(page, `filter ${width}`, '.content-listing-filters');
        }
    }

    if (part === 'tastatur') {
        const page = await login(...admin);
        const tabTo = async (selector) => { for (let i = 0; i < 80 && !(await page.locator(selector).evaluate((item) => item === document.activeElement)); i++) await page.keyboard.press('Tab'); return page.locator(selector).evaluate((item) => item === document.activeElement); };
        await page.goto('/admin/access-rules?new=empty');
        await page.locator('#accessName').focus();
        await page.keyboard.type('Mit der Tastatur');
        check(await tabTo('input[name="logged_in"]'), 'Bedingung mit Tab erreicht');
        await page.keyboard.press('Space');
        check(await page.locator('input[name="logged_in"]').evaluate((input) => { const style = getComputedStyle(input); return style.outlineStyle !== 'none' || style.boxShadow !== 'none'; }), 'Fokus sichtbar');
        check(await tabTo('#accessRuleForm button[type="submit"]'), 'Speichern mit Tab erreicht');
        await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
        check(/Mit der Tastatur/.test(await page.locator('.page-body').innerText()), 'Regel steht in der Liste');

        // Karte im Beitragseditor: aufklappen, wählen, speichern.
        await page.goto(editors.post);
        await page.locator('#contentAccessCard > summary').focus();
        await page.keyboard.press('Enter');
        same(true, await page.locator('#contentAccessCard').evaluate((card) => card.open), 'Karte mit Enter geöffnet');
        check(await tabTo('#contentAccessRule'), 'Auswahl mit Tab erreicht');
        await page.keyboard.type('Angem');
        same(String(ids.offen), await page.locator('#contentAccessRule').inputValue(), 'Regel mit der Tastatur gewählt');
        await page.locator('#postSaveButton').focus();
        await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
        check(/Zugriff: Angemeldete/.test(await page.locator('.page-body').innerText()), 'Meldung nennt die Regel');

        // Sammelaktion der Seitenliste mit den Skripten der Liste.
        await page.goto('/admin/pages');
        await page.locator(`input[name="ids[]"][value="${ids.page}"]`).check();
        await page.locator('select[name="bulk_action"]').selectOption('set_access');
        const submit = page.locator('#bulkFormPages button[type="submit"], button[form="bulkFormPages"][type="submit"]').first();
        await Promise.all([page.waitForNavigation(), submit.click()]);
        same(1, await page.locator('#accessAssign').count(), 'Auswahlseite nach der Sammelaktion');
        await audit(page, 'auswahl 1280');
        await page.locator('#accessAssign input[value="0"][type="radio"]').focus();
        await page.keyboard.press('Space');
        await Promise.all([page.waitForNavigation(), page.locator('#accessAssign button[type="submit"]').click()]);
        check(/Zugriff geändert an 1 Inhalt/.test(await page.locator('.page-body').innerText()), 'Sammelaktion gemeldet');

        // Ohne Skript: Karte und Regelseite.
        const plain = await login(...admin, false);
        await plain.goto(editors.projekt);
        await plain.locator('#contentAccessCard > summary').click();
        same(true, await plain.locator('#contentAccessRule').isVisible(), 'ohne Skript: Karte bedienbar');
        await plain.goto(pages.regel);
        await plain.check('input[name="logged_in"]');
        await Promise.all([plain.waitForNavigation(), plain.click('#accessRuleForm button[type="submit"]')]);
        same(1, await plain.locator('#accessConfirm').count(), 'ohne Skript: Rückfrage');
    }

    if (part === 'englisch') {
        const page = await login(...admin);
        for (const [name, url] of Object.entries({ ...pages, ...editors })) {
            await page.goto(url);
            const scope = name in editors ? '#contentAccessCard' : '.page-body';
            const text = await page.locator(scope).evaluate((item) => item.textContent);
            check(!/content_access\.|\{[a-z]+\}/.test(text), `${name} englisch: kein Schlüssel, kein Platzhalter`, text.slice(0, 600));
            check(!/Regel(?!team| )|Zugriff|Lesen dürfen|Speichern|Abbrechen/.test(text.replaceAll('Inhalt mit Regel', '')), `${name} englisch: Texte übersetzt`, text.replace(/\s+/g, ' ').slice(0, 600));
        }
    }

    same([], [...new Set(errors)], `${part}: keine Skriptfehler`);
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(error.stack);
    process.exit(1);
});
