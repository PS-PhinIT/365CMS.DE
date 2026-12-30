/*
 * Bedienung der Redaktionsformulare im Browser, aufgerufen aus teile/redaktion.php.
 *
 *   node TESTS/release-4.4.6/redaktion-browser.cjs <Basis-URL> <Konto> <Kennwort> <Seiten-ID> <Hub-ID>
 */
const { chromium } = require('playwright');

const [base, user, password, pageId, hubId] = process.argv.slice(2);
const steps = [];
const check = (name, ok, detail = '') => steps.push({ name, ok: Boolean(ok), detail: String(detail) });

/** Sichtbare Felder in `scope` ohne zugänglichen Namen */
const unnamed = (page, scope) => page.evaluate((selector) => Array.from(document.querySelectorAll(selector + ' input:not([type=hidden]), ' + selector + ' textarea, ' + selector + ' select'))
    .filter((field) => field.offsetParent !== null && !field.closest('.codex-editor')
        && !(field.labels && field.labels.length) && !field.getAttribute('aria-label') && !field.getAttribute('aria-labelledby') && !field.title)
    .map((field) => field.name || field.outerHTML.slice(0, 90)), scope);

(async () => {
    const browser = await chromium.launch();
    const context = await browser.newContext({ viewport: { width: 1400, height: 1000 } });
    // Quellen statt verkleinerter Kopien: Die entstehen erst beim Release.
    await context.route(/\/assets\/(js|css)\/admin[^?]*\.min\.(js|css)/, async (route) => {
        const response = await route.fetch({ url: route.request().url().replace('.min.', '.') });
        await route.fulfill({ response });
    });
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    try {
        await page.goto(base + '/cms-login');
        await page.fill('input[type=password]', password);
        await page.fill('input[type=text], input[name=username], input[type=email]', user);
        await Promise.all([page.waitForNavigation(), page.press('input[type=password]', 'Enter')]);

        for (const [name, how] of [['Hub per Klick', 'click'], ['Hub per Enter', 'enter']]) {
            await page.goto(base + '/admin/hub-sites?action=edit');
            const field = page.locator('input[name=site_name]');
            await field.fill(name);
            const navigation = page.waitForNavigation({ timeout: 8000 }).then(() => true, () => false);
            await (how === 'click' ? page.locator('form:has(input[name=site_name]) button[type=submit]:visible').first().click() : field.press('Enter'));
            check(name + ': Formular wird gesendet', await navigation);
        }

        await page.goto(base + '/admin/hub-sites?action=edit');
        const add = page.locator('#addHubCard, [id*=add][id*=ard], button:has-text("Kachel hinzufügen")').first();
        await add.click();
        await add.click();
        const cards = await page.locator('[data-key=url]').count();
        check('Hub-Site: Kacheln angelegt', cards >= 2, cards);
        const missing = await unnamed(page, 'form:has(input[name=site_name])');
        check('Hub-Site: jedes Feld hat einen Namen', missing.length === 0, missing.join(' | '));
        check('Hub-Site: IDs eindeutig', await page.evaluate(() => { const ids = Array.from(document.querySelectorAll('[id]')).map((e) => e.id); return new Set(ids).size === ids.length; }));

        // Rückfrage nach fremder Änderung: Der Wert von „Trotzdem speichern“ muss den Umweg über den Editor überstehen.
        const other = await context.newPage();
        const hubUrl = base + '/admin/hub-sites?action=edit&id=' + hubId;
        await Promise.all([page.goto(hubUrl), other.goto(hubUrl)]);
        await other.fill('input[name=site_name]', 'Name aus dem anderen Fenster');
        await Promise.all([other.waitForNavigation(), other.press('input[name=site_name]', 'Enter')]);
        await other.close();
        await page.fill('input[name=site_name]', 'Hub trotzdem');
        await Promise.all([page.waitForNavigation(), page.press('input[name=site_name]', 'Enter')]);
        const force = page.locator('[data-edit-conflict] button[name=edit_conflict_confirm]');
        check('Hub-Site: Rückfrage erscheint', await force.count() === 1);
        await Promise.all([page.waitForNavigation(), force.click()]);
        await page.goto(hubUrl);
        check('Hub-Site: „Trotzdem speichern“ speichert', await page.inputValue('input[name=site_name]') === 'Hub trotzdem');

        await page.goto(base + '/admin/hub-sites?action=templates');
        await page.goto(new URL(await page.locator('a[href*="action=template-edit"][href*="key="]').first().getAttribute('href'), base).href);
        const templateMissing = await unnamed(page, 'form:has([name=template_label])');
        check('Hub-Vorlage: jedes Feld hat einen Namen', templateMissing.length === 0, templateMissing.join(' | '));

        for (const path of ['/admin/posts?action=edit', '/admin/pages?action=edit&id=' + pageId, '/admin/content-entries?type=projekt&action=edit']) {
            await page.goto(base + path);
            const modal = page.locator('.modal:has([data-role=featured-picker-grid])');
            const id = await modal.getAttribute('id');
            const opener = await page.evaluate((modalId) => Array.from(document.querySelectorAll('button')).filter((b) => /^Bild (aus)?wählen/i.test(b.textContent.trim()) && !b.closest('#' + modalId)).map((b) => b.id)[0], id);
            // <details> um den Knopf öffnen
            await page.evaluate((buttonId) => { for (let e = document.getElementById(buttonId); e; e = e.parentElement) { if (e.tagName === 'DETAILS') { e.open = true; } } }, opener);
            await page.locator('#' + opener).focus();
            await page.keyboard.press('Enter');
            await page.waitForFunction((modalId) => document.getElementById(modalId).contains(document.activeElement), id).catch(() => {});
            await page.waitForTimeout(400);
            const state = await modal.evaluate((e) => ({ focus: e.contains(document.activeElement), role: e.getAttribute('role'), name: (document.getElementById(e.getAttribute('aria-labelledby')) || {}).textContent }));
            check(path + ': Dialog mit Rolle, Name und Fokus', state.focus && state.role === 'dialog' && state.name, JSON.stringify(state));
            // <body> ist die Stelle, an der die Tabfolge über die Browserleiste umläuft.
            let outside = 0;
            for (let i = 0; i < 21; i++) {
                await page.keyboard.press('Tab');
                outside += await modal.evaluate((e) => (e.contains(document.activeElement) || document.activeElement === document.body ? 0 : 1));
            }
            check(path + ': Tab bleibt im Dialog', outside === 0, outside);
            await page.keyboard.press('Escape');
            await page.waitForTimeout(500);
            const after = await page.evaluate(() => ({ focus: document.activeElement.id, open: document.querySelectorAll('.modal.show, .modal-backdrop').length }));
            check(path + ': Escape schließt, Fokus zurück', after.open === 0 && after.focus === opener, JSON.stringify(after) + ' ' + opener);
            await page.locator('#' + opener).click();
            await page.waitForTimeout(500);
            await modal.locator('.btn-close').click();
            await page.waitForTimeout(500);
            check(path + ': erneutes Öffnen und Schließen', await page.locator('.modal.show, .modal-backdrop').count() === 0);
        }

        // Zu lange Tabellenzelle: Das Skript darf sie nicht vor dem Absenden kürzen.
        await page.goto(base + '/admin/site-tables?action=edit');
        await page.fill('input[name=table_name]', 'Lange Zelle');
        if (await page.locator('#columnsBody tr').count() === 0) {
            await page.click('#addColumn');
        }
        await page.click('#addRow');
        const cell = page.locator('#rowsBody input[type=text]').first();
        await cell.fill('x'.repeat(5001));
        await cell.dispatchEvent('change');
        await Promise.all([page.waitForNavigation(), page.press('input[name=table_name]', 'Enter')]);
        check('Tabelle: zu lange Zelle wird gemeldet', (await page.textContent('body')).includes('Zeichen zu lang'));
        check('Tabelle: Eingabe ungekürzt im Formular', (await page.locator('#rowsBody input[type=text]').first().inputValue()).length === 5001);

        // Absenden, bevor Editor.js bereit ist
        const dialogs = [];
        page.on('dialog', (dialog) => { dialogs.push(dialog.message()); dialog.accept().catch(() => {}); });
        await page.goto(base + '/admin/knowledgebase?section=edit', { waitUntil: 'commit' });
        await page.evaluate(() => new Promise((resolve) => {
            const attempt = () => {
                const title = document.querySelector('input[name=title]');
                const form = title && title.form;
                if (form && form.cmsEditorJsSaveStates) {
                    title.value = 'Früh gespeichert';
                    form.querySelector('[name=keyword]').value = 'Früh';
                    form.querySelector('button[type=submit]').click();
                    resolve();
                    return;
                }
                setTimeout(attempt, 0);
            };
            attempt();
        }));
        await page.waitForNavigation({ timeout: 10000 }).catch(() => {});
        check('Wissensdatenbank: sofortiges Speichern ohne Fehlermeldung', dialogs.length === 0, dialogs.join(' | '));
    } catch (error) {
        check('Ablauf ohne Abbruch', false, error.message);
    }
    check('keine Skriptfehler', errors.length === 0, errors.join(' | '));
    console.log(JSON.stringify({ steps }));
    await browser.close();
})();
