/*
 * Sammellöschen im echten Browser: zählt die Rückfragen mit und ohne JavaScript. Ob gelöscht wurde, prüft loeschfrage.php.
 *
 *   node loeschfrage.cjs <Basis-URL> <Benutzer> <Passwort> <Modus> <Pfad> <Formular-ID> <Aktion> <IDs mit Komma> <Name>
 *
 * Modus: js-abbrechen, js-bestaetigen, ohne-js-abbrechen, ohne-js-bestaetigen. Mit CMS_TEST_SHOTS=<Ordner> entstehen Aufnahmen.
 * Ausgabe: eine JSON-Zeile {asked: [Dialoge, Zwischenseiten], url, errors} oder {abort}.
 */
const { chromium } = require('playwright');

const [base, user, password, mode, path, form, action, ids, name] = process.argv.slice(2);
const script = mode.startsWith('js');
const accept = mode.endsWith('bestaetigen');

async function main() {
    const browser = await chromium.launch({ args: ['--no-sandbox', '--disable-dev-shm-usage'] });
    try {
        const context = await browser.newContext({ javaScriptEnabled: script, viewport: { width: 1280, height: 900 } });
        const page = await context.newPage();
        const errors = [];
        let dialogs = 0;
        page.on('pageerror', (error) => errors.push(String(error)));
        page.on('dialog', (dialog) => {
            dialogs++;
            return accept ? dialog.accept() : dialog.dismiss();
        });
        const shot = async (step) => {
            if (process.env.CMS_TEST_SHOTS) {
                await page.screenshot({ path: `${process.env.CMS_TEST_SHOTS}/${name}-${script ? 'js' : 'ohne-js'}-${step}.png` });
            }
        };
        await page.goto(base + '/cms-login');
        await page.fill('input[name="username"]', user);
        await page.fill('input[name="password"]', password);
        await Promise.all([page.waitForNavigation(), page.locator('input[name="password"]').press('Enter')]);
        await page.goto(base + path, { waitUntil: 'load' });

        if (action !== '') {
            for (const id of ids.split(',')) {
                await page.check(`input[name="ids[]"][form="${form}"][value="${id}"]`);
            }
            await page.selectOption(`#${form} select[name="bulk_action"]`, action);
        }
        await shot('liste');
        await page.click(`#${form} button[type="submit"]`);

        // Fenster der Verwaltung statt window.confirm (Benutzer, Kommentare, Papierkorb).
        const accepts = '#adminDeleteConfirmModal.show #adminDeleteConfirmAccept, #confirmModal.show #confirmModalBtn';
        const settle = async () => {
            await page.waitForTimeout(700);
            await page.waitForLoadState('load');
        };
        await settle();
        if (script && await page.locator(accepts).count() > 0) {
            dialogs++;
            await shot('frage');
            await page.click(accept ? accepts : '.modal.show [data-bs-dismiss="modal"]:not(.btn-close)');
            await settle();
            if (await page.locator(accepts).count() > 0) {
                dialogs++;
            }
        }
        let pages = 0;
        while (pages < 3 && await page.locator('form[data-bulk-confirm]').count() > 0) {
            pages++;
            await shot('frage');
            await page.click(accept ? 'form[data-bulk-confirm] button[type="submit"]' : 'form[data-bulk-confirm] a.btn');
            await settle();
        }
        await shot(accept ? 'danach' : 'abgebrochen');
        console.log(JSON.stringify({ asked: [dialogs, pages], url: page.url(), errors }));
    } finally {
        await browser.close();
    }
}

main().catch((error) => {
    console.log(JSON.stringify({ abort: String(error && error.message ? error.message : error).slice(0, 1500) }));
    process.exitCode = 1;
});
