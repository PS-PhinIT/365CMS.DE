// Browserteil von teile/anmeldung.php: abgelaufenes Token mit echtem Editor, Größenprüfung vor dem Absenden, Forum-Meldungen.
const { chromium } = require('playwright');
const fs = require('fs');

const [base, user, password, communityScript, sessions] = process.argv.slice(2);
const check = (ok, label) => console.log((ok ? 'ok ' : 'FEHLER ') + label);

(async () => {
    const browser = await chromium.launch();
    const context = await browser.newContext({ viewport: { width: 1300, height: 1000 }, locale: 'de-DE' });
    const page = await context.newPage();
    page.on('dialog', (dialog) => dialog.accept());
    await page.goto(base + '/cms-login');
    await page.fill('input[name=username]', user);
    await page.fill('#cms-login-password', password);
    await Promise.all([page.waitForNavigation(), page.press('#cms-login-password', 'Enter')]);

    // Beitrag schreiben, Token altern, speichern, erneut absenden.
    await page.goto(base + '/admin/posts?action=edit');
    const paragraph = page.locator('#editorjs_wrap .cms-editorjs-paragraph').first();
    await paragraph.waitFor({ timeout: 15000 });
    await page.locator('.cms-editor-title-input, input[name="title"]').first().fill('Im Browser');
    await paragraph.click();
    await page.keyboard.type('Getippter Absatz');
    const id = (await context.cookies()).find((cookie) => cookie.name === 'PHPSESSID').value;
    const file = `${sessions}/sess_${id}`;
    fs.writeFileSync(file, fs.readFileSync(file, 'utf8').replace(/(s:5:"token";s:64:"[a-f0-9]+";s:4:"time";i:)(\d+)/g, (match, head, time) => head + (Number(time) - 3700)));
    await Promise.all([
        page.waitForNavigation({ timeout: 15000 }),
        page.click('#postSaveButton'),
    ]);
    const again = page.locator('form[data-cms-resubmit]');
    check(await again.count() === 1, 'abgelaufenes Token: Zwischenseite statt Liste');
    check((await again.locator('input[name="content"]').inputValue()).includes('Getippter Absatz'), 'Editortext in der Zwischenseite');
    await Promise.all([page.waitForNavigation(), again.locator('button').click()]);

    // Zu groß: nicht absenden, Eingaben stehen lassen.
    await page.goto(base + '/admin/post-tags');
    const blocked = await page.evaluate(() => {
        const form = document.createElement('form');
        form.method = 'post';
        form.innerHTML = '';
        const field = document.createElement('input');
        field.type = 'hidden';
        field.name = 'content';
        // Drei Millionen Anführungszeichen: 3 MB Text, gesendet aber 9 MB.
        field.value = '"'.repeat(3000000);
        form.append(field);
        document.body.append(form);
        const event = new SubmitEvent('submit', { bubbles: true, cancelable: true });
        form.dispatchEvent(event);
        return { prevented: event.defaultPrevented, text: document.getElementById('cms-toast-region')?.textContent || '' };
    });
    check(blocked.prevented && blocked.text.includes('8,6 MB') && blocked.text.includes('höchstens 8 MB'), `Größe nach Kodierung gemessen und Versand gestoppt: ${blocked.text}`);

    // Forum: Antworten nachgebildet, das echte Skript ausgeführt.
    const forum = await context.newPage();
    await forum.setContent('<div id="fall"></div>');
    const source = fs.readFileSync(communityScript, 'utf8');
    const start = source.indexOf('const call = async');
    const body = source.slice(start, source.indexOf('\n    };', start) + 7);
    const messages = await forum.evaluate(async (code) => {
        const run = async (payload) => {
            window.fetch = async () => ({ status: 403, json: async () => payload });
            return new Function('api', 'token', 'msg', `${code}; return call('x', {});`)('/api/', 't', (key) => key);
        };
        return [(await run({ error: 'email_unverified', message: 'Bitte bestätige zuerst deine E-Mail-Adresse.' })).message, (await run({ success: false, error: 'CSRF' })).message];
    }, body);
    check(messages[0] === 'Bitte bestätige zuerst deine E-Mail-Adresse.', 'Forum zeigt den Grund der Ablehnung');
    check(messages[1] === 'expired', 'Forum ohne Text: Hinweis zur abgelaufenen Sitzung');
    await browser.close();
})().catch((error) => {
    console.log('FEHLER Ausnahme: ' + String(error.message).split('\n')[0]);
    process.exit(1);
});
