/*
 * Browserteil der Gruppe membership-admin: node browser.cjs <Adresse> <verwaltung|mitglied> <Nummern als JSON> [Ordner für Bilder]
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
        if (shots) await page.screenshot({ path: `${shots}/membership-${label.replace(/[^a-z0-9]+/gi, '-')}.png`, fullPage: true });
    };

    if (part === 'verwaltung') {
        const page = await login(...JSON.parse(process.env.CMS_RIGHTS_ADMIN));
        const edit = `/admin/users?action=edit&id=${ids.ida}`;
        for (const width of [1280, 390]) {
            await page.setViewportSize({ width, height: 900 });
            await page.goto('/admin/orders');
            same([1, 1], [await page.locator(`button[form="pauseSubscriptionForm"][value="${ids.aboIda}"]`).count(), await page.locator(`button[form="resumeSubscriptionForm"][value="${ids.aboPia}"]`).count()], `Pausieren und Fortsetzen ${width}`);
            check((await page.locator('body').innerText()).includes('Keine Pause möglich: Der Zahlungsanbieter bucht ab.'), `Hinweis zum Zahlungsanbieter ${width}`);
            await audit(page, `bestellungen ${width}`, '.page-body');
            await page.goto(edit);
            await page.locator('#membership-begin').scrollIntoViewIfNeeded();
            same(1, await page.locator('#membership-begin form').count(), `Formular nur am eigenen Abo ${width}`);
            await audit(page, `beginn ${width}`, '#membership-begin');
            await page.goto('/admin/subscription-settings');
            same(2, await page.locator('input[name="subscription_clock_restart_on_change"], input[name="member_contents_digest"]').count(), `Einstellungen ${width}`);
            await audit(page, `einstellungen ${width}`, '.page-body');
        }

        await page.setViewportSize({ width: 1280, height: 900 });
        await page.goto('/admin/orders');
        await page.locator(`button[form="pauseSubscriptionForm"][value="${ids.aboIda}"]`).focus();
        await page.keyboard.press('Enter');
        const dialog = page.locator('.modal.show, dialog[open]');
        await dialog.waitFor();
        check((await dialog.innerText()).includes('paus'), 'Rückfrage vor der Pause', await dialog.innerText());
        await page.waitForTimeout(400);
        await audit(page, 'rueckfrage', '.modal.show, dialog[open]');
        await Promise.all([page.waitForNavigation(), dialog.getByRole('button', { name: /pausieren|bestätigen/i }).click()]);
        check((await page.locator('body').innerText()).includes('Das Abo ist pausiert.'), 'mit der Tastatur pausiert');

        await page.goto(edit);
        await page.fill(`#beginDate${ids.aboIda}`, '2026-12-01');
        await page.locator(`#beginReason${ids.aboIda}`).focus();
        await page.keyboard.type('War schon vorher Mitglied');
        await page.keyboard.press('Tab');
        await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
        check((await page.locator('body').innerText()).includes('Der Beginn ist jetzt der 01.12.2026.'), 'Beginn mit der Tastatur geändert');

        const plain = await login(...JSON.parse(process.env.CMS_RIGHTS_ADMIN), false);
        await plain.goto('/admin/orders');
        await Promise.all([plain.waitForNavigation(), plain.locator(`button[form="resumeSubscriptionForm"][value="${ids.aboIda}"]`).click()]);
        check((await plain.locator('body').innerText()).includes('Das Abo läuft weiter'), 'ohne Skript: fortgesetzt');
        await Promise.all([plain.waitForNavigation(), plain.locator(`button[form="pauseSubscriptionForm"][value="${ids.aboIda}"]`).click()]);
        check((await plain.locator('body').innerText()).includes('Das Abo ist pausiert.'), 'ohne Skript: pausiert');
        await Promise.all([plain.waitForNavigation(), plain.locator(`button[form="resumeSubscriptionForm"][value="${ids.aboIda}"]`).click()]);
    }

    if (part === 'mitglied') {
        const page = await login(...JSON.parse(process.env.CMS_RIGHTS_MEMBER));
        for (const width of [1280, 390]) {
            await page.setViewportSize({ width, height: 900 });
            await page.goto('/member/subscription');
            check(/Pausiert seit 24\.12\.2026/i.test(await page.locator('[data-member-paused]').innerText()), `„Pausiert seit“ ${width}`);
            await audit(page, `abo ${width}`, 'main');
            await page.goto('/member/notifications');
            same(2, await page.locator('input[name="email_contents"], input[name="notify_contents"]').count(), `Schalter ${width}`);
            await audit(page, `benachrichtigungen ${width}`, 'main');
        }
        const plain = await login(...JSON.parse(process.env.CMS_RIGHTS_MEMBER), false);
        await plain.goto('/member/subscription');
        check(await plain.locator('[data-member-paused]').isVisible(), 'ohne Skript lesbar');

        const guest = await (await browser.newContext({ baseURL: base })).newPage();
        for (const width of [1280, 390]) {
            await guest.setViewportSize({ width, height: 900 });
            await guest.goto('/cms-contents-unsubscribe/' + ids.token);
            await audit(guest, `abmelden ${width}`, 'main');
        }
        await guest.locator('main form button[type="submit"]').focus();
        await Promise.all([guest.waitForNavigation(), guest.keyboard.press('Enter')]);
        check((await guest.locator('main').innerText()).includes('Du bekommst keine E-Mails über neu freie Inhalte mehr.'), 'mit der Tastatur abbestellt');
        await audit(guest, 'abgemeldet', 'main');
        await guest.goto('/cms-contents-unsubscribe/1-falsch');
        await audit(guest, 'link ungueltig', 'main');
    }

    same([], [...new Set(errors)], `${part}: keine Skriptfehler`);
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(error.stack);
    process.exit(1);
});
