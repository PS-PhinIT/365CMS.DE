/*
 * Browserteil der Gruppe content-reviews: node browser.cjs <Adresse> <Nummern der Inhalte als JSON> [Ordner für Bilder]
 * Angemeldet ist ein Konto ohne Adminrolle. Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, numbers, shots] = process.argv.slice(2);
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
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 } });
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    // Skripte, die das Theme in die Vorschau schreibt, soll die Richtlinie dort sperren.
    page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text()) && !message.location().url.includes('/preview/review')) errors.push(message.text()); });

    await page.goto('/cms-login');
    await page.fill('input[name="username"]', 'chef');
    await page.fill('input[type="password"]', process.env.CMS_REVIEWS_PASSWORD);
    await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);

    const views = {
        'zu-pruefen': '/admin/content-reviews',
        'eingereicht': '/admin/content-reviews?tab=submitted',
        'aufgaben': '/admin/content-reviews?tab=tasks',
        'erwaehnungen': '/admin/content-reviews?tab=mentions',
        'fassung': '/admin/content-reviews?type=post&id=' + ids.fassung,
        'seite': '/admin/content-reviews?type=page&id=' + ids.seite,
    };
    for (const width of [1280, 390]) {
        await page.setViewportSize({ width, height: 900 });
        for (const [name, url] of Object.entries(views)) {
            await page.goto(url);
            const overflow = await page.evaluate(() => {
                const limit = document.documentElement.clientWidth;
                const wide = [...document.querySelectorAll('#cms-main *')].filter((item) => item.getBoundingClientRect().right > limit + 1 && !item.closest('.cms-review__scroll, .table-responsive, .visually-hidden')).slice(0, 4);
                return [document.documentElement.scrollWidth - limit, wide.map((item) => item.tagName + '.' + item.className)];
            });
            same([0, []], overflow, `${name} ${width}: nichts ragt über den Rand`);
            if (axe) {
                // Die Vorschau zeigt das Theme; geprüft wird hier die Seite der Verwaltung.
                await page.evaluate(axe);
                const found = await page.evaluate(async () => (await window.axe.run({ include: [['#cms-main']], exclude: [['iframe']] }, { iframes: false, runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] })).violations.map((item) => item.id + ': ' + item.nodes.slice(0, 2).map((node) => node.target.join(' ') + ' ' + node.failureSummary).join(' | ')));
                same([], found, `${name} ${width}: axe ohne Befund`);
            }
            if (shots) await page.screenshot({ path: `${shots}/reviews-${name}-${width}.png`, fullPage: true });
        }
    }

    // ── Ansehen, antworten, freigeben auf dem Handy ────────────────────────
    await page.goto('/admin/content-reviews?tab=tasks');
    await Promise.all([page.waitForURL(/#contentNote-\d+$/), page.locator('[data-review-item] a').first().click()]);
    const note = page.locator('#contentNote-' + ids.notiz);
    check(await note.isVisible() && (await note.innerText()).includes('Bitte prüfen'), 'Aufgabe führt zur Notiz');
    await page.waitForLoadState('load');
    await page.waitForTimeout(300);
    const place = await note.evaluate((item) => { const box = item.getBoundingClientRect(); return [Math.round(box.top), Math.round(box.bottom), window.innerHeight]; });
    check(place[0] < place[2] && place[1] > 0, 'Notiz steht im Bild', place);
    await note.locator('[data-note-open="reply"]').first().click();
    await page.fill('#contentNoteBody-de', 'Ist geprüft');
    await page.locator('#contentNotes-de [data-notes-submit]').click();
    await note.locator('.cms-note--reply').waitFor();
    check(page.url().includes('/admin/content-reviews'), 'Antwort ohne Seitenwechsel');

    const frame = page.locator('.cms-review__preview').first();
    await frame.scrollIntoViewIfNeeded();
    const inner = page.frameLocator('.cms-review__preview').first();
    await inner.getByText('Neuer zweiter Absatz').first().waitFor({ state: 'attached' });
    check(true, 'Vorschau zeigt die Arbeitsfassung');
    same(0, await inner.locator('script:not([type="application/ld+json"])').count(), 'Vorschau ohne Skripte');
    const diff = page.locator('[data-review-diff]');
    check((await diff.locator('ins').allInnerTexts()).join(' ').includes('Neuer') && (await diff.locator('del').count()) > 0, 'Unterschiede: neu und entfernt');

    await page.locator('#reviewComment').focus();
    await page.keyboard.type('Gut so');
    const approve = page.locator('[data-review-form] button[value="approve"]').first();
    await approve.focus();
    await Promise.all([page.waitForURL(/\/admin\/content-reviews$/), page.keyboard.press('Enter')]);
    check((await page.locator('.alert').first().innerText()).length > 5, 'mit der Tastatur freigegeben, Meldung auf der Liste');

    same([], errors, 'keine Skriptfehler, keine CSP-Verstöße');
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(String(error && error.stack || error));
    process.exit(1);
});
