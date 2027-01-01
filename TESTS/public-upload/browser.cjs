/*
 * Browserteil der Gruppe public-upload: node browser.cjs <Adresse> <Abschnitt> <Ordner mit Dateien> <Link und Nummer der Einladung als JSON>
 * Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“.
 */
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const [base, section, folder, json] = process.argv.slice(2);
const invitation = JSON.parse(json);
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

/** Ansicht bei beiden Breiten: kein Überlauf, keine Meldung von axe, Bedienelemente groß genug. */
async function look(page, name, root) {
    await page.waitForSelector(root);
    for (const width of [1280, 390]) {
        await page.setViewportSize({ width, height: 900 });
        // Übergänge der Verwaltung beim Umschalten der Breite abwarten.
        await page.waitForTimeout(400);
        const overflow = await page.evaluate((selector) => {
            const limit = document.documentElement.clientWidth;
            return [...document.querySelectorAll(selector + ' *')].filter((item) => item.getBoundingClientRect().right > limit + 1 && !item.closest('.table-responsive, .visually-hidden, .cms-upload__trap, [hidden]')).slice(0, 4).map((item) => item.tagName + '.' + item.className);
        }, root);
        same([], overflow, `${name} ${width}: nichts ragt über den Rand`);
        if (axe) {
            await page.evaluate(axe);
            const found = await page.evaluate(async (selector) => (await window.axe.run(selector, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] })).violations.map((item) => `${item.id}: ${item.nodes.slice(0, 2).map((node) => node.html.slice(0, 160)).join(' / ')}`), root);
            same([], found, `${name} ${width}: axe ohne Fund`);
        }
    }
    await page.setViewportSize({ width: 1280, height: 900 });
}

const view = (page) => page.locator('[data-upload-view]').getAttribute('data-upload-view');
const states = (page) => page.locator('.cms-upload__item').evaluateAll((rows) => rows.map((row) => row.dataset.state));
const reference = (page) => page.locator('[data-upload-reference]').textContent();

async function invited(browser, options) {
    const page = await open(browser, options);
    await page.goto('/');
    await page.goto('/upload?invitation=' + invitation.einladung);
    await page.waitForSelector('[data-upload-form]');
    return page;
}

async function fill(page) {
    await page.fill('#cms-upload-name', 'Gast aus dem Browser');
    await page.check('#cms-upload-consent');
    // Ein Mensch braucht länger als zwei Sekunden.
    await page.waitForTimeout(3100);
}

const sections = {
    async zugang(browser) {
        const page = await open(browser);
        await page.goto('/upload');
        await look(page, 'Zugang', '.cms-upload');
        await page.focus('#cms-upload-password');
        await page.keyboard.type('falsch');
        await page.keyboard.press('Enter');
        await page.waitForSelector('[role="alert"]');
        await look(page, 'falsches Passwort', '.cms-upload');
        same('true', await page.getAttribute('#cms-upload-password', 'aria-invalid'), 'Feld markiert');
        await page.fill('#cms-upload-password', 'Sesam öffne dich');
        await page.keyboard.press('Enter');
        await page.waitForSelector('[data-upload-form]');
        check(true, 'Passwort mit der Tastatur eingegeben, Formular offen');

        // Der Klick aus einem Mailprogramm oder einer fremden Website.
        const mail = await open(browser);
        const requests = [];
        mail.on('request', (request) => requests.push([request.url(), request.headers().referer || '']));
        await mail.route('http://mail.example/**', (route) => route.fulfill({ contentType: 'text/html', body: `<a id="link" href="${base}/upload?invitation=${invitation.einladung}">Einladung</a>` }));
        await mail.goto('http://mail.example/');
        await mail.click('#link');
        await mail.waitForSelector('[data-upload-form]');
        same(base + '/upload', mail.url(), 'Link aus einer Mail führt zum Formular, die Adresse nennt ihn nicht mehr');
        same([], requests.filter(([, referer]) => referer.includes('invitation')), 'kein Verweis mit dem Link');

        const english = await open(browser);
        await english.goto('/en/upload');
        await look(english, 'englisch', '.cms-upload');
        check((await english.textContent('.cms-upload')).includes('Password for this page'), 'englische Texte');
    },

    async hochladen(browser) {
        const page = await invited(browser);
        await look(page, 'Formular', '.cms-upload');
        same([false, true, false], await page.evaluate(() => [document.querySelector('#cms-upload-files').required, document.querySelector('[data-upload-cancel]').hidden, document.querySelector('.cms-upload [data-upload-script-only]').hidden]), 'Skript eingerichtet');

        // Leer absenden, dann Hineinziehen.
        await page.fill('#cms-upload-name', 'X');
        await page.check('#cms-upload-consent');
        await page.click('[data-upload-submit]');
        same([true, 'cms-upload-files'], await page.evaluate(() => [!document.querySelector('[data-upload-error]').hidden, document.activeElement.id]), 'ohne Datei: Meldung, Fokus im Feld');
        const transfer = await page.evaluateHandle(() => {
            const data = new DataTransfer();
            data.items.add(new File(['Hallo'], 'notiz.txt'));
            data.items.add(new File(['<?php'], 'boese.php'));
            return data;
        });
        await page.dispatchEvent('[data-upload-drop]', 'dragover', { dataTransfer: transfer });
        check(await page.evaluate(() => document.querySelector('[data-upload-drop]').classList.contains('is-over')), 'Ablagefläche zeigt das Hineinziehen');
        await page.dispatchEvent('[data-upload-drop]', 'drop', { dataTransfer: transfer });
        same(['waiting', 'rejected'], await states(page), 'hineingezogen, falsche Endung sofort abgelehnt');
        await look(page, 'Liste mit abgelehnter Datei', '.cms-upload');
        await page.focus('.cms-upload__item:nth-child(2) button');
        await page.keyboard.press('Enter');
        same([['waiting'], true], [await states(page), await page.evaluate(() => document.activeElement.classList.contains('cms-upload__remove'))], 'mit der Tastatur entfernt, Fokus bleibt in der Liste');
        await page.click('.cms-upload__item button');
        same([true, 'cms-upload-files'], await page.evaluate(() => [document.querySelector('[data-upload-list]').hidden, document.activeElement.id]), 'letzte entfernt: Fokus im Dateifeld');

        // Alles ab hier mit Dateien von der Platte; eine hat den falschen Inhalt.
        await page.setInputFiles('#cms-upload-files', [file('bild.png'), file('falsch.pdf'), file('notiz.txt')]);
        await fill(page);
        await page.focus('[data-upload-submit]');
        await page.keyboard.press('Enter');
        await page.waitForFunction(() => !document.querySelector('[data-upload-error]').hidden);
        same(['uploaded', 'rejected', 'uploaded'], await states(page), 'falscher Inhalt: nur diese Datei abgelehnt');
        same('Fortsetzen', await page.textContent('[data-upload-submit]'), 'Knopf heißt „Fortsetzen“');
        await look(page, 'nach der Ablehnung', '.cms-upload');
        await page.click('[data-upload-submit]');
        await page.waitForSelector('[data-upload-reference]');
        check(/^[A-Z0-9]{8,}$/.test(await reference(page)), 'Vorgangsnummer', await reference(page));
        same(['done', base + '/upload?done=' + await reference(page)], [await view(page), page.url()], 'Dank');
        await look(page, 'Dank', '.cms-upload');

        // Verbindung reißt ab, danach Neuladen und Fortsetzen.
        await page.goto('/upload');
        await page.setInputFiles('#cms-upload-files', [file('notiz.txt'), file('gross.txt')]);
        await fill(page);
        let parts = 0;
        const offsets = [];
        await page.route('**/upload', async (route) => {
            const body = route.request().postData() || '';
            if (body.includes('name="chunk"') && ++parts > 2) {
                await route.abort('connectionreset');
                return;
            }
            await route.continue();
        });
        await page.click('[data-upload-submit]');
        await page.waitForFunction(() => document.querySelector('[data-upload-status]').textContent.includes('unterbrochen'));
        check(true, 'Abriss: Seite sagt, dass sie es wieder versucht');
        check(await page.evaluate(() => { const bar = document.querySelectorAll('.cms-upload__item progress')[1]; return bar.value > 0 && bar.value < 100; }), 'Fortschritt je Datei');
        same([true, false, true], await page.evaluate(() => [document.querySelector('[data-upload-submit]').getAttribute('aria-disabled') === 'true', document.querySelector('[data-upload-cancel]').hidden, document.querySelector('#cms-upload-files').disabled]), 'währenddessen: „Abbrechen“ da, Rest gesperrt');
        await look(page, 'während des Hochladens', '.cms-upload');
        page.on('dialog', (dialog) => dialog.accept());
        await page.unroute('**/upload');
        await page.reload();
        same(['uploaded', 'missing'], await states(page), 'nach dem Neuladen: fertige Datei bleibt, unterbrochene will noch einmal gewählt werden');
        await page.route('**/upload', async (route) => {
            const match = /name="offset"\r\n\r\n(\d+)/.exec(route.request().postData() || '');
            if (match) offsets.push(Number(match[1]));
            await route.continue();
        });
        await fill(page);
        await page.click('[data-upload-submit]');
        check((await page.textContent('[data-upload-error]')).includes('gross.txt'), 'ohne sie geht es nicht weiter, mit Hinweis');
        await page.setInputFiles('#cms-upload-files', [file('gross.txt')]);
        await page.click('[data-upload-submit]');
        await page.waitForSelector('[data-upload-reference]');
        check(offsets.length > 0 && Math.min(...offsets) > 0, 'setzt an der alten Stelle fort', offsets);
        await page.unroute('**/upload');

        // Abbrechen mitten in der Datei.
        await page.goto('/upload');
        await page.setInputFiles('#cms-upload-files', [file('gross.txt')]);
        await fill(page);
        await page.route('**/upload', async (route) => {
            if ((route.request().postData() || '').includes('name="chunk"')) await new Promise((resolve) => setTimeout(resolve, 1500));
            await route.continue().catch(() => null);
        });
        await page.click('[data-upload-submit]');
        await page.waitForFunction(() => document.querySelector('.cms-upload__item').dataset.state === 'uploading');
        await page.waitForTimeout(300);
        const aborted = page.waitForResponse((response) => (response.request().postData() || '').includes('abort'));
        await page.focus('[data-upload-cancel]');
        await page.keyboard.press('Enter');
        same(200, (await aborted).status(), 'Abbrechen sagt dem Server Bescheid');
        same([['waiting'], 'Dateien hochladen', null, 'Abgebrochen. Es wurde nichts gesendet.'], [await states(page), await page.textContent('[data-upload-submit]'), await page.evaluate(() => window.sessionStorage.getItem('cms-upload')), await page.textContent('[data-upload-status]')], 'Liste bleibt, nichts gemerkt');
        await page.unroute('**/upload');
        await page.click('[data-upload-submit]');
        await page.waitForSelector('[data-upload-reference]');
        check(true, 'danach von vorn hochgeladen');

        // Zwei Fenster derselben Sitzung: Jedes zeigt seine eigene Vorgangsnummer.
        const second = await page.context().newPage();
        const numbers = [];
        await page.context().route(/\/upload(\?done=.*)?$/, async (route) => {
            if (route.request().method() === 'POST') {
                const response = await route.fetch();
                const answer = await response.json().catch(() => ({}));
                if (answer.reference) numbers.push(answer.reference);
                await route.fulfill({ response });
                return;
            }
            // Der Dank lädt erst, wenn beide Einsendungen fertig sind.
            for (let wait = 0; wait < 100 && route.request().url().includes('done=') && numbers.length < 2; wait++) await new Promise((resolve) => setTimeout(resolve, 100));
            await route.continue();
        });
        for (const tab of [page, second]) {
            await tab.goto('/upload');
            await tab.setInputFiles('#cms-upload-files', [file('notiz.txt')]);
            await fill(tab);
        }
        await Promise.all([page, second].map(async (tab) => {
            await tab.click('[data-upload-submit]');
            await tab.waitForSelector('[data-upload-reference]');
        }));
        const shown = [await reference(page), await reference(second)];
        check(new Set(numbers).size === 2 && shown[0] !== shown[1] && shown.every((number) => numbers.includes(number)), 'zwei Fenster zugleich: jedes mit seiner Vorgangsnummer', { shown, numbers });
        await page.context().unroute(/\/upload(\?done=.*)?$/);
        await second.close();

        // Ohne JavaScript, bei Handybreite und nur mit der Tastatur.
        const plain = await invited(browser, { javaScriptEnabled: false, viewport: { width: 390, height: 800 } });
        same([false, false], [await plain.isVisible('[data-upload-cancel]'), await plain.isVisible('[data-upload-script-only]')], 'ohne JavaScript nichts, was nicht geht');
        await plain.setInputFiles('#cms-upload-files', [file('bild.png'), file('notiz.txt')]);
        await plain.focus('#cms-upload-name');
        await plain.keyboard.type('Ohne Skript');
        // E-Mail-Adresse, Nachricht, Einwilligung
        for (let n = 0; n < 3; n++) await plain.keyboard.press('Tab');
        await plain.keyboard.press('Space');
        await plain.waitForTimeout(3100);
        await plain.keyboard.press('Tab');
        await plain.keyboard.press('Enter');
        await plain.waitForSelector('[data-upload-reference]');
        same('done', await view(plain), 'ohne JavaScript nur mit der Tastatur hochgeladen');
    },

    async offen(browser) {
        const page = await open(browser);
        await page.goto('/upload');
        await look(page, 'mit Captcha', '.cms-upload');
        await page.setInputFiles('#cms-upload-files', [file('notiz.txt')]);
        await page.check('#cms-upload-consent');
        await page.waitForTimeout(3100);
        // Der erste Versuch scheitert erst nach der Prüfung des Captchas; danach braucht es eine neue Aufgabe.
        await page.route('**/upload', async (route) => {
            if ((route.request().postData() || '').includes('"action"\r\n\r\nstart')) {
                await route.fulfill({ status: 403, contentType: 'application/json', body: JSON.stringify({ success: false, code: 'access', error: 'Der Zugang ist abgelaufen.' }) });
                return;
            }
            await route.continue();
        });
        const before = await page.getAttribute('[name="cms_captcha_id"]', 'value').catch(() => '');
        await page.click('[data-upload-submit]');
        await page.waitForFunction(() => document.querySelector('[data-upload-error]').textContent.includes('abgelaufen'));
        await page.waitForFunction((old) => document.querySelector('[data-upload-captcha] input[type="hidden"]').value !== old, before);
        check(true, 'nach dem Fehler eine neue Sicherheitsprüfung ohne Neuladen');
        same(1, (await states(page)).length, 'die Liste bleibt');
        await page.unroute('**/upload');
        await page.waitForTimeout(3100);
        await page.click('[data-upload-submit]');
        await page.waitForSelector('[data-upload-reference]');
        check(true, 'zweiter Versuch kommt an');
    },

    async verwaltung(browser) {
        const page = await open(browser);
        const [user, password] = process.env.CMS_UPLOAD_ADMIN.split('\n');
        await page.goto('/cms-login');
        await page.fill('input[name="username"]', user);
        await page.fill('input[type="password"]', password);
        await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);
        for (const [name, url] of Object.entries({ 'Einstellungen': '/admin/upload-page', 'Einladungen': '/admin/upload-page?tab=invitations', 'Einladung': '/admin/upload-page?tab=invitations&id=' + invitation.nummer })) {
            await page.goto(url);
            await look(page, name, '#cms-main');
        }
        await page.focus('[data-upload-revoke] button');
        await page.keyboard.press('Enter');
        await page.waitForSelector('.modal.show');
        check((await page.textContent('.modal.show')).includes('Der Link gilt sofort nicht mehr'), 'Widerrufen fragt nach');
        await page.waitForTimeout(400);
        await page.locator('.modal.show button', { hasText: 'Einladung widerrufen' }).click();
        await page.waitForSelector('.alert-success');
        same(0, await page.locator('[data-upload-revoke]').count(), 'widerrufen');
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
