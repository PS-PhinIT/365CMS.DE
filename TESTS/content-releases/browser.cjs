/*
 * Browserteil der Gruppe content-releases: node browser.cjs <Adresse> <Nummern der Pakete als JSON>
 * Angemeldet ist ein Konto ohne Adminrolle. Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, numbers] = process.argv.slice(2);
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

async function signIn(browser, javaScriptEnabled) {
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 }, javaScriptEnabled });
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    await page.goto('/cms-login');
    await page.fill('input[name="username"]', 'lena');
    await page.fill('input[type="password"]', process.env.CMS_RELEASES_PASSWORD);
    await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);
    return page;
}

(async () => {
    const axe = axeSource();
    if (!axe) console.log('axe-core fehlt (CMS_TEST_AXE setzen)');
    const browser = await chromium.launch();
    const page = await signIn(browser, true);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text())) errors.push(message.text()); });

    const route = '/admin/content-releases';
    const views = {
        'liste': route,
        'bereit': `${route}?id=${ids.bereit}`,
        'gesperrt': `${route}?id=${ids.gesperrt}`,
        'geplant': `${route}?id=${ids.geplant}`,
        'aufnehmen': `${route}?add=post:${ids.neu}`,
    };
    for (const width of [1280, 390]) {
        await page.setViewportSize({ width, height: 900 });
        for (const [name, url] of Object.entries(views)) {
            await page.goto(url);
            const overflow = await page.evaluate(() => {
                const limit = document.documentElement.clientWidth;
                const wide = [...document.querySelectorAll('#cms-main *')].filter((item) => item.getBoundingClientRect().right > limit + 1 && !item.closest('.table-responsive, .visually-hidden')).slice(0, 4);
                return [document.documentElement.scrollWidth - limit, wide.map((item) => item.tagName + '.' + item.className)];
            });
            same([0, []], overflow, `${name} ${width}: nichts ragt über den Rand`);
            if (axe) {
                await page.evaluate(axe);
                const found = await page.evaluate(async () => (await window.axe.run({ include: [['#cms-main']] }, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] })).violations.map((item) => item.id + ': ' + item.nodes.slice(0, 2).map((node) => node.target.join(' ') + ' ' + node.failureSummary).join(' | ')));
                same([], found, `${name} ${width}: axe ohne Befund`);
            }
        }
    }

    // ── Mit der Tastatur veröffentlichen, auf dem Handy ────────────────────
    await page.goto(views.bereit);
    await page.locator('[data-release-publish] button').focus();
    await page.keyboard.press('Enter');
    const dialog = page.locator('#confirmModal.show');
    await dialog.waitFor();
    check((await dialog.innerText()).includes('5'), 'Rückfrage nennt die Zahl der Inhalte', await dialog.innerText());
    await Promise.all([page.waitForNavigation(), dialog.locator('.btn-primary').click()]);
    same('published', await page.locator('[data-release-status]').getAttribute('data-release-status'), 'veröffentlicht');
    same([], errors, 'keine Skriptfehler, keine CSP-Verstöße');

    // ── Ohne JavaScript zurücknehmen und umplanen ──────────────────────────
    const plain = await signIn(browser, false);
    await plain.goto(views.bereit);
    await Promise.all([plain.waitForNavigation(), plain.click('[data-release-revert] button')]);
    same('reverted', await plain.locator('[data-release-status]').getAttribute('data-release-status'), 'ohne JavaScript zurückgenommen');
    await plain.goto(views.geplant);
    await plain.fill('#releaseDate', '2030-08-01');
    await Promise.all([plain.waitForNavigation(), plain.locator('[data-release-schedule] button').first().click()]);
    check((await plain.locator('[data-release-at]').getAttribute('data-release-at')).startsWith('2030-08-01T08:00'), 'ohne JavaScript umgeplant');

    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(String(error && error.stack || error));
    process.exit(1);
});
