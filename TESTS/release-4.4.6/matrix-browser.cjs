// Entzieht in der Rollenmatrix ein Recht und gibt aus, was der Browser gesendet hat. Aufruf durch teile/schutz.php.
const { chromium } = require('playwright');
const [, , base, user, password] = process.argv;

(async () => {
    const browser = await chromium.launch();
    const page = await (await browser.newContext()).newPage();
    page.setDefaultTimeout(20000);
    await page.goto(base + '/cms-login');
    await page.fill('input[name="username"]', user);
    await page.fill('input[type="password"]', password);
    await Promise.all([page.waitForNavigation(), page.click('button[type="submit"]')]);
    await page.goto(base + '/admin/roles');
    await page.locator('[data-matrix-row="editor"][data-matrix-column="posts.view"]').evaluate((cell) => { cell.checked = false; });
    // Auf die Antwort warten: Wer vorher schließt, bricht das Speichern ab.
    const answered = page.waitForResponse((response) => response.request().method() === 'POST' && response.url().includes('/admin/roles'));
    await page.evaluate(() => {
        const form = document.querySelector('form[data-cms-matrix]');
        form.requestSubmit(form.querySelector('button[type="submit"]:not([name])'));
    });
    const response = await answered;
    const body = new URLSearchParams(response.request().postData());
    await page.waitForLoadState();
    await browser.close();
    console.log(JSON.stringify({ changes: body.get('matrix_changes'), cells: Array.from(body.keys()).filter((key) => key.startsWith('permissions[')).length }));
})().catch((error) => { console.log(error.message); process.exit(1); });
