/*
 * Browserteil der Gruppe accessibility-check: node browser.cjs <Adresse> <Nummern der Inhalte als JSON> <Konto> [Ordner für Bilder]
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, numbers, account, shots] = process.argv.slice(2);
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
    page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text())) errors.push(message.text()); });
    page.on('dialog', (dialog) => dialog.accept());

    const look = async (name, area) => {
        const overflow = await page.evaluate((selector) => {
            const limit = document.documentElement.clientWidth;
            const wide = [...document.querySelectorAll(selector + ' *')].filter((item) => item.getBoundingClientRect().right > limit + 1 && !item.closest('.table-responsive, .visually-hidden')).slice(0, 4);
            return [document.documentElement.scrollWidth - limit, wide.map((item) => item.tagName + '.' + item.className)];
        }, area);
        same([0, []], overflow, name + ': nichts ragt über den Rand');
        if (axe) {
            await page.evaluate(axe);
            const found = await page.evaluate(async (selector) => (await window.axe.run({ include: [[selector]] }, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] })).violations.map((item) => item.id + ': ' + item.nodes.slice(0, 2).map((node) => node.target.join(' ') + ' ' + node.failureSummary).join(' | ')), area);
            same([], found, name + ': axe ohne Befund');
        }
        if (shots) await page.screenshot({ path: `${shots}/a11y-${name.replace(/\W+/g, '-')}.png`, fullPage: true });
    };
    const card = page.locator('#accessibilityCheck');
    const status = (text) => page.waitForFunction((wanted) => document.querySelector('#accessibilityCheck [data-accessibility-status]').textContent.includes(wanted), text);
    const rows = card.locator('[data-accessibility-list] > li');

    await page.goto('/cms-login');
    await page.fill('input[name="username"]', account);
    await page.fill('input[type="password"]', process.env.CMS_A11Y_PASSWORD);
    await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);

    // ── Bericht ────────────────────────────────────────────────────────────
    for (const width of [1280, 390]) {
        await page.setViewportSize({ width, height: 900 });
        for (const [name, query] of Object.entries({ bericht: '', alle: '?state=all', leer: '?q=gibtesnicht' })) {
            await page.goto('/admin/accessibility-report' + query);
            await look(`${name} ${width}`, '#cms-main');
        }
    }
    const run = page.locator('[data-accessibility-run] button');
    await page.goto('/admin/accessibility-report');
    await run.focus();
    await Promise.all([page.waitForEvent('load'), page.keyboard.press('Enter')]);
    await page.waitForLoadState('networkidle');
    check(await run.isEnabled() && !(await page.locator('#cms-main .alert-danger').count()), 'Lauf mit Fortschritt endet mit neuer Liste');

    // ── Aus dem Bericht in den Editor ──────────────────────────────────────
    for (const width of [1280, 390]) {
        await page.setViewportSize({ width, height: 900 });
        for (const [name, count, text] of [['post', 3, '1 Fehler, 2 Hinweise.'], ['page', 0, 'Nichts gefunden.'], ['entry', 1, '1 Fehler.']]) {
            const url = { post: '/admin/posts', page: '/admin/pages', entry: '/admin/content-entries' }[name];
            await page.goto('about:blank');
            await page.goto(`${url}?action=edit&id=${ids[name]}#accessibilityCheck`);
            await status(text);
            same([count, true], [await rows.count(), await card.evaluate((item) => item.open)], `${name} ${width}: Karte offen und geprüft`);
            await look(`${name} ${width}`, '#accessibilityCheck');
        }
    }

    // ── Ungespeichertes, Sprung, Ausblenden mit der Tastatur ───────────────
    await page.goto('about:blank');
    await page.goto('/admin/posts?action=edit&id=' + ids.post);
    await page.waitForFunction(() => document.querySelector('#editorjs_wrap .editorjs-holder')?.cmsEditorInstance);
    same(false, await card.evaluate((item) => item.open), 'ohne Sprungziel bleibt die Karte zu');
    await page.waitForTimeout(500);
    await page.evaluate(() => {
        const editor = document.querySelector('#editorjs_wrap .editorjs-holder').cmsEditorInstance;
        editor.blocks.insert('paragraph', { text: 'Ein neuer Absatz davor' }, undefined, 0, false);
        editor.blocks.insert('table', { withHeadings: false, content: [['a', 'b'], ['c', 'd']] }, undefined, editor.blocks.getBlocksCount(), false);
    });
    await card.locator('summary').focus();
    await page.keyboard.press('Enter');
    await card.locator('[data-accessibility-check]').focus();
    await page.keyboard.press('Enter');
    await status('2 Fehler, 2 Hinweise.');
    const all = await rows.allInnerTexts();
    check(all.length === 4 && all[1].includes('Bild ohne Alternativtext') && all[1].includes('Block 3'), 'ungespeicherter Stand mit neuer Stelle', all);
    check(all.some((row) => row.includes('Tabelle ohne Kopfzeile') && row.includes('sobald dieser Stand gespeichert ist')), 'neuer Fund: Ausblenden erst nach dem Speichern', all);
    for (const [name, id] of [['Nichtssagender Linktext', 'absatz_hi1'], ['Bild ohne Alternativtext', 'bild_sofa1']]) {
        await rows.filter({ hasText: name }).first().locator('[data-accessibility-jump]').focus();
        await page.keyboard.press('Enter');
        const place = await page.evaluate((wanted) => {
            const block = document.activeElement.closest('.ce-block');
            const box = block && block.getBoundingClientRect();
            return Boolean(block) && block.getAttribute('data-id') === wanted && box.bottom > 0 && box.top < window.innerHeight;
        }, id);
        check(place, 'Sprung zum Block: ' + name, await page.evaluate(() => document.activeElement.outerHTML.slice(0, 300)));
    }
    await page.evaluate(() => document.querySelector('#editorjs_wrap .editorjs-holder').cmsEditorInstance.blocks.delete(2));
    await rows.filter({ hasText: 'Bild ohne Alternativtext' }).locator('[data-accessibility-jump]').click();
    await status('Die Stelle gibt es nicht mehr.');
    check(true, 'gelöschter Block: Meldung statt falscher Stelle');

    const link = rows.filter({ hasText: 'hier' }).first();
    await link.locator('select').selectOption('false_alarm');
    await link.locator('[data-accessibility-mark="ignore"]').focus();
    await page.keyboard.press('Enter');
    await status('1 Fund ist ausgeblendet.');
    const hidden = rows.last();
    check((await hidden.innerText()).includes('Ausgeblendet als „Fehlalarm“.'), 'ausgeblendet steht am Ende mit Grund', await hidden.innerText());
    check(await page.evaluate(() => document.activeElement.matches('[data-accessibility-status]')), 'Fokus auf der Meldung');
    await hidden.locator('[data-accessibility-mark="restore"]').click();
    await status('Fund wird wieder angezeigt.');
    check(true, 'wieder angezeigt');

    same([], errors, 'keine Skriptfehler, keine CSP-Verstöße');
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(String(error && error.stack || error));
    process.exit(1);
});
