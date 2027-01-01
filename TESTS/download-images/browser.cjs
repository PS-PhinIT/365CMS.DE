/*
 * Browserteil der Gruppe download-images: node browser.cjs <Adresse> <Abschnitt> <Ordner mit Dateien> <Angaben als JSON>
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const [base, section, folder, json] = process.argv.slice(2);
const data = JSON.parse(json);
const file = (name) => path.join(folder, name);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label: `${section}: ${label}`, detail: ok ? '' : String(typeof detail === 'string' ? detail : JSON.stringify(detail)).slice(0, 900) }));
const same = (expected, actual, label) => check(JSON.stringify(expected) === JSON.stringify(actual), label, 'erwartet ' + JSON.stringify(expected) + ' | ist ' + JSON.stringify(actual));
const errors = [];

function axeSource() {
    try {
        return fs.readFileSync(process.env.CMS_TEST_AXE || require.resolve('axe-core/axe.min.js'), 'utf8');
    } catch {
        console.log('axe-core fehlt (CMS_TEST_AXE setzen)');
        return '';
    }
}
const axe = axeSource();

async function open(browser, options = {}) {
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1280, height: 900 }, ...options });
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text())) errors.push(message.text()); });
    return page;
}

/* Aus 4.5.2, nicht Teil dieser Gruppe: Die Titel der Kästen sind h3, und die Knöpfe zum Herunterladen heißen für Screenreader anders als sichtbar. */
const KNOWN = ['heading-order', 'label-content-name-mismatch'];

async function look(page, name, root, known = []) {
    await page.waitForSelector(root);
    for (const width of [1280, 390]) {
        await page.setViewportSize({ width, height: 900 });
        await page.waitForTimeout(400);
        const overflow = await page.evaluate((selector) => {
            const limit = document.documentElement.clientWidth;
            return [...document.querySelectorAll(selector + ' *')].filter((item) => item.getBoundingClientRect().right > limit + 1 && !item.closest('.table-responsive, .visually-hidden, [hidden]')).slice(0, 4).map((item) => item.tagName + '.' + item.className);
        }, root);
        same([], overflow, `${name} ${width}: nichts ragt über den Rand`);
        if (axe) {
            await page.evaluate(axe);
            const found = await page.evaluate(async ([selector, known]) => (await window.axe.run(selector, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] })).violations.filter((item) => !known.includes(item.id)).map((item) => `${item.id}: ${item.nodes.slice(0, 2).map((node) => node.html.slice(0, 160)).join(' / ')}`), [root, known]);
            same([], found, `${name} ${width}: axe ohne Fund`);
        }
    }
    await page.setViewportSize({ width: 1280, height: 900 });
}

const viewer = {
    async opened(page) {
        await page.waitForSelector('.pswp--open');
        await page.waitForTimeout(600);
    },
    async closed(page) {
        await page.waitForSelector('.pswp', { state: 'detached' });
    },
    caption: (page) => page.locator('.pswp__cms-caption-text').textContent(),
    spoken: (page) => page.locator('.pswp__cms-caption-position').textContent(),
};
const focused = (page) => page.evaluate(() => [...document.querySelectorAll('.cms-dl-gallery__link')].indexOf(document.activeElement));

const sections = {
    async galerie(browser) {
        const page = await open(browser);
        await page.goto('/downloads/galerie');
        await look(page, 'Einzelseite', '.cms-dl-single', KNOWN);
        const links = page.locator('.cms-dl-gallery__link');
        same(3, await links.count(), 'drei Vorschauen');
        same(data.bilder.map((item) => base + item), await links.evaluateAll((items) => items.map((item) => item.href)), 'jede Vorschau führt zum großen Bild');
        check(await page.getByRole('link', { name: 'Liste der Regeln' }).count() === 1, 'Link heißt wie der Alternativtext');
        check(await page.getByRole('link', { name: 'Screenshot 2 von 3 vergrößern' }).count() === 1, 'Link ohne Alternativtext hat einen Namen');

        // Maus
        await links.nth(0).click();
        await viewer.opened(page);
        same('Alle Regeln auf einen Blick', await viewer.caption(page), 'Bildunterschrift sichtbar');
        check(await page.locator('.pswp__cms-caption-text').isVisible(), 'und im Bild');
        same('Bild 1 von 3: Liste der Regeln. ', await viewer.spoken(page), 'Vorlesetext mit Stelle und Alternativtext');
        same(['polite', 'dialog', 'Screenshots'], await page.evaluate(() => [document.querySelector('.pswp__cms-caption').getAttribute('aria-live'), document.querySelector('.pswp').getAttribute('role'), document.querySelector('.pswp').getAttribute('aria-label')]), 'Dialog mit Namen, Wechsel wird vorgelesen');
        same('1 / 3', (await page.locator('.pswp__counter').textContent()).trim(), 'eigene Galerie nur mit den Screenshots');
        check(await page.evaluate(() => { const box = document.querySelector('.pswp__cms-caption').getBoundingClientRect(); return box.top >= 0 && box.bottom <= window.innerHeight + 1; }), 'Bildunterschrift innerhalb des Fensters');
        same([1, 1], await page.evaluate(() => ['prev', 'next'].map((side) => document.querySelectorAll(`.pswp__button--arrow--${side} svg path`).length)), 'beide Pfeile haben ein Zeichen');
        if (axe) {
            await page.evaluate(axe);
            same([], await page.evaluate(async () => (await window.axe.run('.pswp', { runOnly: ['wcag2a', 'wcag2aa', 'wcag21aa'] })).violations.map((item) => item.id + ': ' + item.nodes[0].html.slice(0, 200))), 'Großansicht: axe ohne Fund');
        }
        await page.click('.pswp__button--close');
        await viewer.closed(page);
        same(0, await focused(page), 'Schließen mit der Maus: Fokus auf der Vorschau');

        // Tastatur
        await links.nth(0).focus();
        await page.keyboard.press('Enter');
        await viewer.opened(page);
        check(await page.evaluate(() => document.querySelector('.pswp').contains(document.activeElement)), 'Fokus in der Großansicht');
        await page.keyboard.press('ArrowRight');
        await page.waitForTimeout(600);
        same(['Hohes Bild ohne Alternativtext', 'Bild 2 von 3. '], [await viewer.caption(page), await viewer.spoken(page)], 'Pfeiltaste zeigt das nächste Bild');
        await page.keyboard.press('ArrowRight');
        await page.waitForTimeout(600);
        check(!(await page.locator('.pswp__cms-caption-text').isVisible()), 'ohne Bildunterschrift bleibt das Feld weg');
        for (let i = 0; i < 6; i++) {
            await page.keyboard.press('Tab');
        }
        check(await page.evaluate(() => document.querySelector('.pswp').contains(document.activeElement)), 'Tab bleibt in der Großansicht');
        await page.keyboard.press('Escape');
        await viewer.closed(page);
        same(2, await focused(page), 'Esc: Fokus auf der Vorschau des zuletzt gezeigten Bildes');

        // Schmales Fenster
        await page.setViewportSize({ width: 390, height: 800 });
        await links.nth(1).click();
        await viewer.opened(page);
        check(await page.evaluate(() => { const box = document.querySelector('.pswp__cms-caption').getBoundingClientRect(); const close = document.querySelector('.pswp__button--close').getBoundingClientRect(); return box.left >= 0 && box.right <= innerWidth && close.width >= 24 && close.right <= innerWidth; }), '390: Unterschrift und Schließen im Bild');
        await page.keyboard.press('Escape');
        await viewer.closed(page);

        // Das Download-Bild gehört nicht zur Galerie.
        await page.setViewportSize({ width: 1280, height: 900 });
        await page.goto('/downloads/mit-titel');
        await look(page, 'mit Download-Bild', '.cms-dl-single', KNOWN);
        await page.locator('.cms-dl-gallery__link').click();
        await viewer.opened(page);
        same(1, await page.evaluate(() => document.querySelectorAll('.cms-dl-gallery__link').length), 'Galerie mit einem Bild');
        check(!(await page.locator('.pswp__counter').isVisible()) || (await page.locator('.pswp__counter').textContent()).trim() === '1 / 1', 'Download-Bild zählt nicht mit');
        await page.keyboard.press('Escape');
        await viewer.closed(page);

        await page.goto('/en/downloads/target');
        check(await page.getByRole('link', { name: 'Enlarge screenshot 2 of 3' }).count() === 1, 'englische Seite: Name des Links');
        await page.locator('.cms-dl-gallery__link').nth(0).click();
        await viewer.opened(page);
        same('de', await page.getAttribute('.pswp__cms-caption-text', 'lang'), 'deutsche Unterschrift trägt ihre Sprache');
        same('Close (Esc)', await page.getAttribute('.pswp__button--close', 'title'), 'Knöpfe auf Englisch');

        // Karten mit Bildern
        await page.goto('/downloads');
        await look(page, 'Übersicht mit Bildern auf Karten', 'main', KNOWN);

        const plain = await open(browser, { javaScriptEnabled: false });
        await plain.goto('/downloads/galerie');
        await plain.locator('.cms-dl-gallery__link').nth(1).click();
        same(base + data.bilder[1], plain.url(), 'ohne JavaScript öffnet der Link das Bild');
    },

    async verwaltung(browser) {
        const login = async (page) => {
            const [user, password] = process.env.CMS_IMAGES_ADMIN.split('\n');
            await page.goto('/cms-login');
            await page.fill('input[name="username"]', user);
            await page.fill('input[type="password"]', password);
            await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);
        };
        const page = await open(browser);
        await login(page);
        const url = '/admin/downloads?action=edit&section=images&id=';
        await page.goto(url + data.galerie);
        await look(page, 'Bilder', '#cms-main');
        await page.goto(url + data.leer);
        await look(page, 'Bilder, noch leer', '#cms-main');

        // Auswahl aus der Medienverwaltung mit der Tastatur
        await page.focus('#dlCoverPick');
        await page.keyboard.press('Enter');
        await page.waitForSelector('#dlCoverModal.show');
        const pick = page.locator('#dlCoverModal button[data-path="browser/karte.png"]');
        await pick.waitFor();
        await page.waitForTimeout(400);
        same(0, await page.locator('#dlCoverModal input[type="file"]').count(), 'Dialog nur zum Auswählen');
        await pick.focus();
        await page.keyboard.press('Enter');
        await page.waitForSelector('#dlCoverModal', { state: 'hidden' });
        same('/uploads/browser/karte.png', await page.inputValue('#dlCoverPath'), 'Pfad übernommen');
        check(await page.locator('#dlCoverPreview img').isVisible() && !(await page.locator('#dlCoverEmpty').isVisible()), 'Vorschau vor dem Speichern');

        // Zwei Screenshots aus Medien, einer hochgeladen
        for (const name of ['browser/gross.jpg', 'browser/hoch.png']) {
            await page.click('#dlShotPick');
            await page.waitForSelector('#dlShotModal.show');
            await page.waitForTimeout(400);
            await page.locator(`#dlShotModal button[data-path="${name}"]`).click();
            await page.waitForSelector('#dlShotModal', { state: 'hidden' });
            await page.waitForTimeout(300);
        }
        same('/uploads/browser/gross.jpg\n/uploads/browser/hoch.png\n', await page.inputValue('#dlShotPaths'), 'Auswahl hängt je eine Zeile an');
        await page.setInputFiles('#dlShotFiles', file('eins.png'));
        await page.fill('#dlCoverAlt_de', 'Karte der Regeln');
        await page.locator('form:has(#dlCoverPath) button[type="submit"]').click();
        await page.waitForSelector('.alert-success');
        check((await page.textContent('.alert-success')).includes('3 Screenshots sind dazugekommen'), 'gespeichert', await page.textContent('.alert-success'));
        same('Karte der Regeln', await page.inputValue('#dlCoverAlt_de'), 'Alternativtext bleibt');

        // PHP nimmt 20 Dateien je Formular an: Das Skript nennt dem Server die Zahl, sonst fiele das 21. Bild ohne Meldung weg.
        await page.setInputFiles('#dlCoverFile', file('zwei.jpg'));
        await page.setInputFiles('#dlShotFiles', Array.from({ length: 20 }, (_, i) => ({ name: `viele-${i}.png`, mimeType: 'image/png', buffer: fs.readFileSync(file('eins.png')) })));
        await page.fill('#dlCoverAlt_en', 'Map of the rules');
        await page.locator('form:has(#dlCoverPath) button[type="submit"]').click();
        await page.waitForSelector('.alert-danger');
        check((await page.textContent('.alert-danger')).includes('Höchstens 20 Screenshots'), 'zu viele Dateien abgewiesen', await page.textContent('.alert-danger'));
        same('Map of the rules', await page.inputValue('#dlCoverAlt_en'), 'Texte bleiben im Formular');
        await page.goto(url + data.leer);

        // Datei vor dem Hochladen zeigen
        await page.setInputFiles('#dlCoverFile', file('zwei.jpg'));
        await page.waitForFunction(() => { const image = document.querySelector('#dlCoverPreview img'); return image && image.naturalWidth === 200; });
        check(true, 'Vorschau der gewählten Datei');
        await page.setInputFiles('#dlCoverFile', []);

        // Reihenfolge mit der Tastatur: zweites nach oben und wieder nach unten, drittes an zweite Stelle
        const names = () => page.locator('[data-dl-shot] code').allTextContents();
        const before = await names();
        await page.locator('[data-dl-shot]').nth(1).locator('[data-dl-shot-move="-1"]').focus();
        await page.keyboard.press('Enter');
        same([before[1], before[0], before[2]], await names(), 'nach oben');
        check(await page.evaluate(() => document.activeElement.getAttribute('data-dl-shot-move') === '-1'), 'Fokus bleibt auf dem Knopf');
        same('Jetzt an Position 1 von 3.', await page.textContent('[data-dl-shot-status]'), 'Stelle wird vorgelesen');
        await page.locator('[data-dl-shot]').nth(0).locator('[data-dl-shot-move="1"]').click();
        same(before, await names(), 'nach unten');
        await page.locator('[data-dl-shot]').nth(2).locator('[data-dl-shot-move="-1"]').click();
        same(['1', '2', '3'], await page.locator('[data-dl-shot-sort]').evaluateAll((items) => items.map((item) => item.value)), 'Nummern folgen');
        await page.locator('form:has(#dlCoverPath) button[type="submit"]').click();
        await page.waitForSelector('.alert-success');
        same([before[0], before[2], before[1]], await names(), 'gespeicherte Reihenfolge');
        await look(page, 'Bilder, gefüllt', '#cms-main');

        for (const [name, address] of Object.entries({ 'Kategorien': '/admin/downloads?tab=categories', 'Einstellungen': '/admin/downloads?tab=settings' })) {
            await page.goto(address);
            await look(page, name, '#cms-main');
        }

        // Ohne JavaScript: Nummer, Kästchen, Pfad und Datei
        const plain = await open(browser, { javaScriptEnabled: false });
        await login(plain);
        await plain.goto(url + data.leer);
        check(!(await plain.locator('#dlCoverPick').isVisible()) && !(await plain.locator('[data-dl-shot-move]').first().isVisible()), 'ohne JavaScript keine Knöpfe ohne Wirkung');
        await plain.locator('[data-dl-shot-sort]').nth(2).fill('1');
        await plain.locator('input[name$="[remove]"]').nth(1).focus();
        await plain.keyboard.press('Space');
        await plain.setInputFiles('#dlShotFiles', [file('zwei.jpg')]);
        await plain.locator('form:has(#dlCoverPath) button[type="submit"]').focus();
        await plain.keyboard.press('Enter');
        await plain.waitForSelector('.alert-success');
        const after = await plain.locator('[data-dl-shot] code').allTextContents();
        same([before[1], before[0], 3], [after[0], after[1], after.length], 'ohne JavaScript sortiert, entfernt und hochgeladen');
        await plain.goto(url + data.leer);
        await plain.locator('[data-dl-shot-sort]').nth(1).fill('1');
        await plain.locator('form:has(#dlCoverPath) button[type="submit"]').focus();
        await plain.keyboard.press('Enter');
        await plain.waitForSelector('.alert-success');
        same([before[0], before[1]], (await plain.locator('[data-dl-shot] code').allTextContents()).slice(0, 2), 'Nummer 1 vor dem bisherigen Ersten');
    },
};

(async () => {
    const browser = await chromium.launch();
    await sections[section](browser);
    same([], errors, 'keine Skriptfehler, CSP hält');
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(String(error && error.stack ? error.stack : error));
    process.exit(1);
});
