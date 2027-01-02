/*
 * Browserteil der Gruppe content-rights-admin: node browser.cjs <Adresse> <regeln|editoren|englisch> <Nummern als JSON> [Ordner für Bilder]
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
    const login = async (user, password) => {
        const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 } });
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
        if (shots) await page.screenshot({ path: `${shots}/rights-${label.replace(/[^a-z0-9]+/gi, '-')}.png`, fullPage: true });
    };
    const admin = JSON.parse(process.env.CMS_RIGHTS_ADMIN);
    const pages = { karten: '/admin/roles?tab=areas&role=seo_team', formular: '/admin/roles?tab=areas&role=seo_team&new=post&template=department', pruefen: `/admin/roles?tab=check&account=nina&type=post&content=${ids.post}`, matrix: '/admin/roles?compare_from=seo_team&compare_to=nachrichten' };

    if (part === 'regeln') {
        const page = await login(...admin);
        for (const width of [1280, 390]) {
            await page.setViewportSize({ width, height: 900 });
            for (const [name, url] of Object.entries(pages)) {
                await page.goto(url);
                // Die Matrix selbst gab es schon; geprüft werden ihre neuen Teile.
                await audit(page, `${name} ${width}`, name === 'matrix' ? '#roleAreaComparison' : '.page-body');
            }
            await page.goto(pages.karten);
            await page.locator('a[href*="delete="]').first().click();
            await audit(page, `loeschen ${width}`);
        }

        // Nur mit der Tastatur: Reiter öffnen, Regel anlegen, Kategorie im Baum wählen, speichern.
        await page.setViewportSize({ width: 1280, height: 900 });
        await page.goto('/admin/roles');
        await page.locator('.nav-tabs a[href*="tab=areas"]').focus();
        await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
        same('page', await page.locator('.nav-tabs a[href*="tab=areas"]').getAttribute('aria-current'), 'Reiter aktiv');
        await page.goto('/admin/roles?tab=areas&role=ohne_regel');
        await page.locator('a[href*="new=post"]').focus();
        await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
        same(false, await page.locator('.cms-rule-tree').isVisible(), 'Baum zu, solange alle Kategorien gelten');
        await page.locator('#ruleName').focus();
        await page.keyboard.type('Mit der Tastatur');
        await page.keyboard.press('Tab');
        await page.keyboard.press('ArrowDown');
        same(true, await page.locator('.cms-rule-tree').isVisible(), 'Baum offen nach der Wahl');
        const target = `.cms-rule-tree input[value="${ids.regional}"]`;
        for (let i = 0; i < 60 && !(await page.locator(target).evaluate((input) => input === document.activeElement)); i++) await page.keyboard.press('Tab');
        await page.keyboard.press('Space');
        same(true, await page.locator(target).isChecked(), 'Unterkategorie mit der Leertaste gewählt');
        check(await page.locator(target).evaluate((input) => { const style = getComputedStyle(input); return style.outlineStyle !== 'none' || style.boxShadow !== 'none'; }), 'Fokus sichtbar');
        await page.locator('#areaRuleForm button[type="submit"]').focus();
        await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
        check(/Mit der Tastatur/.test(await page.locator('[data-area-type="post"]').innerText()), 'Regel steht in der Karte');
    }

    if (part === 'editoren') {
        const page = await login('sven', process.env.CMS_RIGHTS_PASSWORD);
        for (const [type, url, form] of [['post', '/admin/posts?', 'postForm'], ['page', '/admin/pages?', 'pageForm'], ['projekt', '/admin/content-entries?type=projekt&', 'entryForm']]) {
            await page.setViewportSize({ width: 1280, height: 900 });
            await page.goto(`${url}action=edit&id=${ids[type]}`);
            const block = page.locator('.editorjs-wrap .ce-block, #editorjs_wrap .ce-block');
            await block.first().waitFor();
            await page.waitForTimeout(600);
            check(await block.count() >= 5, `${type}: alle Blöcke sichtbar`, String(await block.count()));
            same([0, 0], await page.evaluate(() => { const box = document.querySelector('.editorjs-wrap, #editorjs_wrap'); return [box.querySelectorAll('.ce-block [contenteditable="true"]').length, [...box.querySelectorAll('.ce-toolbar__plus')].filter((button) => button.offsetParent !== null).length]; }), `${type}: Editor schreibgeschützt`);
            check(await page.locator('.cms-field-lock').filter({ visible: true }).count() > 0, `${type}: Hinweis sichtbar`);
            await page.locator('.cms-field-lock__why summary').filter({ visible: true }).first().focus();
            await page.keyboard.press('Enter');
            check(/Nur (SEO|Titel)/.test(await page.locator('.cms-field-lock__why[open]').first().innerText()), `${type}: „Warum?“ mit der Tastatur geöffnet`);
            for (const width of [1280, 390]) {
                await page.setViewportSize({ width, height: 900 });
                await page.waitForTimeout(600); // Seitenleiste fährt ein
                await audit(page, `${type} ${width}`, `#${form} .cms-field-lock`);
            }
            same([], await page.evaluate((id) => [...document.querySelectorAll(`#${id} [data-cms-locked]`)].filter((field) => !field.readOnly && !field.disabled).map((field) => field.name), form), `${type}: kein Skript gibt ein gesperrtes Feld frei`);
        }

        // Speichern mit allen Skripten der Seite: Nur das freie Feld ändert sich.
        await page.setViewportSize({ width: 1280, height: 900 });
        await page.goto(`/admin/posts?action=edit&id=${ids.post}`);
        await page.locator('#editorjs_wrap .ce-block').first().waitFor();
        await page.locator('#postForm [name="meta_title"]').evaluate((field) => { field.closest('details')?.setAttribute('open', ''); field.value = 'Neue Meta'; field.dispatchEvent(new Event('input', { bubbles: true })); });
        await Promise.all([page.waitForNavigation(), page.locator('#postSaveButton').click()]);
        const text = await page.locator('.page-body').innerText();
        check(/Beitrag aktualisiert/.test(text) && !/Nicht geändert/.test(text), 'gespeichert ohne falsche Meldung', text.slice(0, 500));

        await page.goto(`/admin/content-entries?type=projekt&action=edit&id=${ids.projekt}`);
        await page.locator('.editorjs-wrap .ce-block').first().waitFor();
        await page.fill('#entryForm [name="title"]', 'Neuer Eintrag');
        await Promise.all([page.waitForNavigation(), page.locator('#entryForm button[type="submit"]').filter({ visible: true }).first().click()]);

        // Umgekehrt: Text frei, alles andere gesperrt.
        const writer = await login('nina', process.env.CMS_RIGHTS_PASSWORD);
        await writer.goto(`/admin/posts?action=edit&id=${ids.post}`);
        await writer.locator('#editorjs_wrap .ce-block').first().waitFor();
        check(await writer.locator('#editorjs_wrap .ce-block [contenteditable="true"]').count() > 0, 'Text frei: Editor beschreibbar');
        same(true, await writer.locator('#postForm [name="title"]').evaluate((field) => field.readOnly), 'Titel gesperrt');
        await writer.goto('/admin/posts');
    }

    if (part === 'englisch') {
        const page = await login(...admin);
        for (const name of ['karten', 'formular', 'pruefen']) {
            await page.goto(pages[name]);
            const text = await page.locator('.page-body').innerText();
            check(!/content_rights\.|\{[a-z]+\}/.test(text), `${name} englisch: kein Schlüssel, kein Platzhalter`, text.slice(0, 600));
            check(/\b(Areas|Check rights|Check|Rule)\b/i.test(text) && !/Regel |Kategorien|erlaubt/.test(text), `${name} englisch: Texte übersetzt`, text.slice(0, 600));
            await audit(page, `${name} englisch`);
        }
    }

    same([], [...new Set(errors)], `${part}: keine Skriptfehler`);
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(error.stack);
    process.exit(1);
});
