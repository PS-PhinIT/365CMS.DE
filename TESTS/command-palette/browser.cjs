/*
 * Browserteil der Suite command-palette: node browser.cjs <Adresse> <Konto> <Passwort> <Beitrag für den Editor> <Beitrag> <Seite> [Ordner für Bilder]
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, user, password, editorPost, alphaPost, samplePage, shots] = process.argv.slice(2);
const say = (value) => console.log(JSON.stringify(value));
const check = (ok, label, detail = '') => say({ ok: Boolean(ok), label, detail: ok ? '' : String(typeof detail === 'string' ? detail : JSON.stringify(detail)).slice(0, 900) });
const same = (expected, actual, label) => check(JSON.stringify(expected) === JSON.stringify(actual), label, 'erwartet ' + JSON.stringify(expected) + ' | ist ' + JSON.stringify(actual));

function axeSource() {
    try {
        return fs.readFileSync(process.env.CMS_TEST_AXE || require.resolve('axe-core/axe.min.js'), 'utf8');
    } catch {
        return '';
    }
}

(async () => {
    const browser = await chromium.launch();
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1366, height: 850 } });
    const page = await context.newPage();
    page.setDefaultTimeout(12000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => { if (/Content Security Policy|konnte nicht initialisiert/.test(message.text())) errors.push(message.text()); });

    const dialog = page.locator('#cms-command');
    const input = page.locator('#cms-command-input');
    const status = page.locator('[data-cms-command-status]');
    const isOpen = () => dialog.evaluate((element) => element.open);
    const active = () => page.evaluate(() => {
        const field = document.getElementById('cms-command-input');
        const option = document.getElementById(field.getAttribute('aria-activedescendant') || '-');
        return option && option.getAttribute('aria-selected') === 'true' ? option.querySelector('.cms-command__label').textContent : null;
    });
    const labels = (group) => page.locator('#cms-command-list [role="group"]').evaluateAll((nodes, name) => nodes
        .filter((node) => document.getElementById(node.getAttribute('aria-labelledby')).textContent === name)
        .flatMap((node) => [...node.querySelectorAll('.cms-command__label')].map((label) => label.textContent)), group);
    const groups = () => page.locator('.cms-command__group').allTextContents();
    const focus = () => page.evaluate(() => document.activeElement?.id || document.activeElement?.className || document.activeElement?.tagName);
    const catalogLoaded = () => page.waitForSelector('#cms-command-list [data-command^="page:"], #cms-command-list [data-command^="nav:"]');
    const statusText = (pattern) => page.waitForFunction((source) => new RegExp(source).test(document.querySelector('[data-cms-command-status]').textContent), pattern.source, { timeout: 8000 });
    const shot = async (name) => { if (shots) await page.screenshot({ path: shots + '/' + name + '.png' }); };

    await page.goto('/cms-login');
    await page.fill('input[name="username"]', user);
    await page.fill('input[type="password"]', password);
    await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);

    // ── Öffnen, Aufbau, Fokus ──────────────────────────────────────────────
    await page.goto('/admin/media');
    const button = page.getByRole('button', { name: 'Suchen', exact: true }).and(page.locator('[data-cms-command-open]'));
    await button.click();
    await catalogLoaded();
    same([true, 'cms-command-input'], [await isOpen(), await focus()], 'Knopf „Suchen“ öffnet den Dialog, Fokus im Suchfeld');
    same(['Aktionen', 'Seiten der Verwaltung'], await groups(), 'Gruppen ohne Eingabe und ohne Verlauf');
    same(await page.locator('#cms-command-list [role="option"] .cms-command__label').first().textContent(), await active(), 'erster Eintrag ist gewählt und per aria-activedescendant gemeldet');
    await shot('desktop-leer');
    await page.keyboard.press('Escape');
    same([false, true], [await isOpen(), await button.evaluate((element) => element === document.activeElement)], 'Esc schließt, Fokus zurück auf dem Knopf');

    await page.keyboard.press('Control+k');
    await catalogLoaded();
    same(true, await isOpen(), 'Strg+K öffnet');
    const second = await page.locator('#cms-command-list .cms-command__label').nth(1).textContent();
    const last = await page.locator('#cms-command-list .cms-command__label').last().textContent();
    await page.keyboard.press('ArrowDown');
    same(second, await active(), 'Pfeil nach unten wählt den nächsten Eintrag');
    await page.keyboard.press('ArrowUp');
    await page.keyboard.press('ArrowUp');
    same(last, await active(), 'Pfeil nach oben läuft am Anfang ans Ende');
    check(await page.evaluate(() => {
        const box = document.getElementById(document.getElementById('cms-command-input').getAttribute('aria-activedescendant')).getBoundingClientRect();
        const list = document.getElementById('cms-command-list').getBoundingClientRect();
        return box.top >= list.top - 1 && box.bottom <= list.bottom + 1;
    }), 'gewählter Eintrag ist im sichtbaren Bereich');
    const trail = [];
    for (let i = 0; i < 3; i++) {
        await page.keyboard.press(i === 2 ? 'Shift+Tab' : 'Tab');
        trail.push(await focus());
    }
    same(['cms-command__close', 'cms-command-input', 'cms-command__close'], trail, 'Tab bleibt im Dialog');
    await page.keyboard.press('Control+k');
    same(false, await isOpen(), 'Strg+K schließt wieder');

    // ── Suchen ─────────────────────────────────────────────────────────────
    await page.keyboard.press('Control+k');
    await catalogLoaded();
    await input.pressSequentially('beitrage', { delay: 15 });
    await statusText(/Treffer/);
    same('Alle Beiträge', (await labels('Seiten der Verwaltung'))[0], 'Seite ohne Umlaut gefunden, bester Treffer zuerst');
    await input.fill('Palettenprobe');
    await statusText(/Treffer/);
    same(['Inhalte'], await groups(), 'Inhalte erscheinen als eigene Gruppe');
    same(6, (await labels('Inhalte')).length, 'Beiträge, Seite, Einträge und Wissensdatenbank');
    same('6 Treffer', await status.textContent(), 'Live-Region nennt die Zahl');
    same('status', await status.getAttribute('role'), 'Live-Region ist eine Statusmeldung');
    await shot('desktop-suche');
    await input.fill('auf_alles');
    await statusText(/^1 Treffer/);
    same(['Rabatt 50% auf_alles <b>fett</b>', 0], [(await labels('Inhalte'))[0], await page.locator('#cms-command-list b').count()], 'Titel mit HTML erscheint als Text');
    await input.fill('qqqqzzzz');
    await statusText(/Nichts gefunden/);
    same(['Nichts gefunden. Prüf die Schreibweise.', 'false', true, null], [await status.textContent(), await input.getAttribute('aria-expanded'), await page.locator('#cms-command-list').isHidden(), await input.getAttribute('aria-activedescendant')], 'nichts gefunden: Meldung, Liste zu');
    await input.fill('#' + alphaPost);
    await statusText(/Treffer/);
    check((await labels('Inhalte')).includes('Palettenprobe Alpha') && (await groups()).length === 1, '#Nummer findet den Beitrag', await groups());

    // Eintrag mit Enter öffnen, danach „Zuletzt genutzt“.
    await input.fill('Palettenprobe Alpha');
    await statusText(/Treffer/);
    await Promise.all([page.waitForURL('**/admin/posts?action=edit&id=' + alphaPost), page.keyboard.press('Enter')]);
    check(true, 'Enter öffnet den gewählten Eintrag');
    await page.goto('/admin/media');
    const stored = await page.evaluate(() => Object.entries(localStorage).filter(([key]) => key.startsWith('cms365-admin-commands-')));
    same([1, true, false], [stored.length, stored[0]?.[1].includes('post:' + alphaPost), JSON.stringify(stored).includes('Palettenprobe')], 'Verlauf im Browser: nur die Kennung, kein Titel');
    await page.keyboard.press('Control+k');
    await catalogLoaded();
    same([['Zuletzt genutzt', 'Aktionen', 'Seiten der Verwaltung'], ['Palettenprobe Alpha']], [await groups(), await labels('Zuletzt genutzt')], 'zuletzt Genutztes steht oben mit aktuellem Titel');
    // Kennungen von Inhaltsseiten (`page:3`) sehen den Menüeinträgen (`page:content.pages`) ähnlich.
    await input.fill('Palettenprobe Seite');
    await statusText(/Treffer/);
    await Promise.all([page.waitForURL('**/admin/pages?action=edit&id=' + samplePage), page.keyboard.press('Enter')]);
    await page.goto('/admin/media');
    await page.keyboard.press('Control+k');
    await catalogLoaded();
    same(['Palettenprobe Seite', 'Palettenprobe Alpha'], await labels('Zuletzt genutzt'), 'zuletzt Genutztes nennt auch Seiten, Neuestes zuerst');
    await input.fill('mediathek');
    await statusText(/Treffer/);
    const [popup] = await Promise.all([context.waitForEvent('page'), page.keyboard.press('Control+Enter')]);
    same([true, true], [popup.url().includes('/admin/media'), await isOpen()], 'Strg+Enter öffnet in neuem Tab, der Dialog bleibt');
    await popup.close();
    await page.locator('.cms-command__label', { hasText: 'Mediathek' }).first().click();
    await page.waitForURL('**/admin/media');
    check(true, 'Mausklick öffnet den Eintrag');

    // ── Server nicht erreichbar ────────────────────────────────────────────
    await page.keyboard.press('Control+k');
    await catalogLoaded();
    await page.route('**/admin/admin-ui?action=command_search*', (route) => route.abort());
    await input.fill('seiten');
    await statusText(/Inhalte konnten nicht geladen werden/);
    check((await labels('Seiten der Verwaltung')).includes('Alle Seiten'), 'Suche ausgefallen: Meldung, Seiten bleiben', await status.textContent());
    await page.keyboard.press('Escape');
    await page.route('**/admin/admin-ui?action=commands*', (route) => route.fulfill({ status: 500, body: 'kaputt' }));
    await page.reload();
    await page.keyboard.press('Control+k');
    await catalogLoaded();
    await input.fill('mediathek');
    await statusText(/Inhalte konnten nicht geladen werden/);
    same(['Mediathek'], await labels('Seiten der Verwaltung'), 'Verwaltung antwortet nicht: Links der Seitenleiste bleiben');
    await page.unrouteAll();
    await page.keyboard.press('Escape');

    // Offener Bestätigungsdialog behält den Vorrang.
    await page.evaluate(() => { window.cmsConfirm({ message: 'Test' }); });
    await page.waitForSelector('#confirmModal.show');
    await page.keyboard.press('Control+k');
    same(false, await isOpen(), 'über einem offenen Dialog öffnet sich nichts');

    // ── T450-72: Vorrang des Linkfelds ─────────────────────────────────────
    page.on('dialog', (event) => event.accept());
    await page.goto('/admin/posts?action=edit&id=' + editorPost);
    const paragraph = page.locator('#editorjs_wrap [contenteditable="true"]', { hasText: 'Absatz' }).first();
    await paragraph.waitFor();
    await page.waitForTimeout(600);
    const place = (start, end) => paragraph.evaluate((element, [from, to]) => {
        element.focus();
        const range = document.createRange();
        range.setStart(element.firstChild, from);
        range.setEnd(element.firstChild, to);
        const selection = getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
    }, [start, end]);
    const linkPanel = page.locator('.cms-link-props:visible');
    await place(4, 10);
    await page.keyboard.press('Control+k');
    await linkPanel.waitFor({ timeout: 3000 }).catch(() => {});
    same([1, false], [await linkPanel.count(), await isOpen()], 'Editor mit Auswahl: Linkfeld');
    await page.keyboard.press('Control+k');
    same(false, await isOpen(), 'im geöffneten Linkfeld bleibt die Palette zu');
    await page.keyboard.press('Escape');
    await linkPanel.waitFor({ state: 'hidden', timeout: 3000 }).catch(() => {});
    await place(4, 4);
    await page.keyboard.press('Control+k');
    same([0, true], [await linkPanel.count(), await isOpen()], 'Editor ohne Auswahl: Palette');
    await page.keyboard.press('Escape');
    await page.keyboard.type('XY');
    same('Ein XYAbsatz', (await paragraph.textContent()).slice(0, 12), 'nach dem Schließen steht der Cursor wieder an seiner Stelle');
    await page.locator('input[name="slug"]:visible, textarea:visible, input[type="text"]:visible').first().focus();
    await page.keyboard.press('Control+k');
    same([0, true], [await linkPanel.count(), await isOpen()], 'außerhalb des Editors im Eingabefeld: Palette');
    await page.keyboard.press('Escape');

    // ── Darstellung: Kopfzeile, mobil, dunkel, axe ─────────────────────────
    const plain = await context.newPage();
    await plain.goto('/admin/posts');
    const bar = async () => plain.evaluate(() => {
        const box = document.querySelector('.cms-topbar').getBoundingClientRect();
        const actions = [...document.querySelectorAll('.cms-topbar__actions > *')].map((element) => element.getBoundingClientRect());
        const range = document.createRange();
        range.selectNodeContents(document.querySelector('.cms-topbar__crumb--current'));
        const crumb = range.getBoundingClientRect();
        return { bar: Math.round(box.height), right: Math.round(Math.max(...actions.map((rect) => rect.right)) - box.right), small: Math.round(Math.min(...actions.map((rect) => Math.min(rect.width, rect.height)))),
            lines: Math.round(crumb.height / 20), gap: Math.round(actions[0].left - crumb.right) };
    });
    for (const width of [360, 390, 576, 700, 768, 992, 1200, 1366]) {
        await plain.setViewportSize({ width, height: 800 });
        await plain.waitForTimeout(250);
        const now = await bar();
        check(now.bar <= 62 && now.right <= 0 && now.small >= 44 && now.lines <= 2 && now.gap >= 0, 'Kopfzeile bei ' + width + ' px: eine Leiste, nichts überlappt, Knöpfe mindestens 44 px', now);
        if (shots) await plain.screenshot({ path: shots + '/kopf-' + width + '.png', clip: { x: 0, y: 0, width, height: 140 } });
    }
    await plain.goto('/admin/info');
    await plain.setViewportSize({ width: 320, height: 800 });
    await plain.waitForTimeout(250);
    const narrow = await bar();
    check(narrow.right <= 0 && narrow.small >= 44 && narrow.gap >= 0, 'Kopfzeile bei 320 px: nichts überlappt, Knöpfe mindestens 44 px', narrow);
    if (shots) await plain.screenshot({ path: shots + '/kopf-320.png', clip: { x: 0, y: 0, width: 320, height: 140 } });
    await plain.close();

    const axe = axeSource();
    if (axe === '') {
        say({ info: 'axe-core nicht gefunden, Prüfung damit übersprungen' });
    }
    const audit = await browser.newContext({ baseURL: base, bypassCSP: true, storageState: await context.storageState(), viewport: { width: 375, height: 700 }, hasTouch: true, isMobile: true });
    const small = await audit.newPage();
    await small.goto('/admin/posts');
    await small.locator('[data-cms-command-open]').tap();
    await small.waitForSelector('#cms-command-list [data-command^="page:"]');
    // Während des Einblendens misst der Browser verschobene, gerundete Werte.
    await small.waitForFunction(() => document.getElementById('cms-command').getAnimations().length === 0);
    const box = await small.locator('#cms-command').boundingBox();
    check(box.x >= 0 && box.x + box.width <= 375 && box.y >= 0 && box.y + box.height <= 700, 'mobil: Dialog ganz im Bild', box);
    check(await small.locator('#cms-command-list').evaluate((element) => element.scrollHeight > element.clientHeight && element.scrollWidth <= element.clientWidth), 'mobil: Liste rollt nur senkrecht');
    check((await small.locator('.cms-command__option').first().boundingBox()).height >= 44, 'mobil: Einträge sind groß genug zum Tippen');
    if (shots) await small.screenshot({ path: shots + '/mobil.png' });
    const runAxe = async (label) => {
        if (axe === '') return;
        await small.addScriptTag({ content: axe });
        const found = await small.evaluate(async () => (await window.axe.run(document, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'], resultTypes: ['violations'] }))
            .violations.map((violation) => violation.id + ': ' + violation.nodes.slice(0, 2).map((node) => node.target.join(' ')).join(', ')));
        same([], found, 'axe ohne Fund: ' + label);
    };
    await runAxe('mobil, hell, Liste');
    await small.fill('#cms-command-input', 'Palettenprobe');
    await small.waitForFunction(() => /Treffer/.test(document.querySelector('[data-cms-command-status]').textContent));
    await runAxe('mit Inhalten');
    await small.evaluate(() => document.documentElement.setAttribute('data-bs-theme', 'dark'));
    await small.setViewportSize({ width: 1280, height: 800 });
    if (shots) await small.screenshot({ path: shots + '/dunkel.png' });
    await runAxe('dunkel');
    const dark = await small.locator('#cms-command').evaluate((element) => getComputedStyle(element).backgroundColor);
    same('rgb(28, 25, 23)', dark, 'dunkle Farben greifen');
    await small.fill('#cms-command-input', 'qqqqzzzz');
    await small.waitForFunction(() => /Nichts/.test(document.querySelector('[data-cms-command-status]').textContent));
    await runAxe('ohne Treffer');
    await small.close();

    same([], errors, 'keine Skript- oder CSP-Fehler');
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log('Abbruch: ' + error.stack);
    process.exit(1);
});
