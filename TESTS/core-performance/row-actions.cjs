/*
 * Zeilenaktionen der Admin-Listen im echten Browser (Audit 4.3.6, PERF-03/PERF-13, Nachprüfung).
 *
 * Beitrags-, Seiten- und Kommentarliste teilen sich je ein verstecktes Formular für alle Zeilenaktionen (#postsRowActionForm,
 * #pagesRowActionForm, #commentRowActionForm). Aktion und ID kommen erst beim Klick per JavaScript aus data-Attributen in das
 * Formular. Dieser Schritt klickt wie ein Mensch (Zeile N, Bestätigungsdialog) und meldet, welche ID er angeklickt hat; ob in der
 * Datenbank genau dieser Eintrag geändert wurde, prüft run.php.
 *
 *   node TESTS/core-performance/row-actions.cjs <Basis-URL> <Benutzer> <Passwort> <Schritt> [ID]
 *
 * Schritte:
 *   posts-trash            /admin/posts?page=2, Zeile 3 in den Papierkorb (Bestätigung)
 *   posts-restore <ID>     Papierkorb der Beiträge, Eintrag <ID> wiederherstellen
 *   posts-delete <ID>      Papierkorb der Beiträge, Eintrag <ID> endgültig löschen (Bestätigung)
 *   pages-trash            /admin/pages?page=2, Zeile 2 in den Papierkorb (Bestätigung)
 *   comments-status        /admin/comments?page=2, Zeile 3: erste Statusaktion im Zeilenmenü
 *   comments-delete        /admin/comments?page=2, Zeile 4: Löschen (Bestätigung)
 *   filters-per-page       Beiträge und Seiten mit ?per_page=100: Statusfilter wechseln, Adresse danach
 *
 * Ausgabe: eine JSON-Zeile ({step, target, ...} oder {abort}).
 */
const { chromium } = require('playwright');

const [base, user, password, step, idArg] = process.argv.slice(2);

async function login(page) {
    await page.goto(base + '/cms-login');
    await page.fill('input[name="username"]', user);
    await page.fill('input[name="password"]', password);
    await Promise.all([page.waitForNavigation(), page.locator('input[name="password"]').press('Enter')]);
}

async function rowIds(page) {
    return page.$$eval('input[name="ids[]"]', (inputs) => inputs.map((input) => Number(input.value)));
}

async function confirmModal(page) {
    await page.waitForSelector('#confirmModal.show #confirmModalBtn', { state: 'visible', timeout: 10000 });
    await Promise.all([page.waitForNavigation(), page.click('#confirmModal #confirmModalBtn')]);
}

async function rowAction(page, form, action, id, confirm) {
    const selector = `button[form="${form}"][data-row-action="${action}"][data-row-id="${id}"]`;
    if (confirm) {
        await page.click(selector);
        await confirmModal(page);
    } else {
        await Promise.all([page.waitForNavigation(), page.click(selector)]);
    }
}

async function commentMenuItem(page, id, selector) {
    const row = page.locator('tr', { has: page.locator(`input[name="ids[]"][value="${id}"]`) });
    await row.locator('.comment-row-menu-trigger').click();
    const item = row.locator(selector).first();
    await item.waitFor({ state: 'visible', timeout: 10000 });

    return item;
}

async function main() {
    const browser = await chromium.launch({ args: ['--no-sandbox', '--disable-dev-shm-usage'] });
    const out = { step, errors: [] };
    try {
        const page = await (await browser.newContext()).newPage();
        page.on('pageerror', (error) => out.errors.push(String(error)));
        await login(page);

        if (step === 'posts-trash' || step === 'pages-trash') {
            const list = step === 'posts-trash' ? '/admin/posts' : '/admin/pages';
            const form = step === 'posts-trash' ? 'postsRowActionForm' : 'pagesRowActionForm';
            await page.goto(base + list + '?page=2');
            out.ids = await rowIds(page);
            out.target = out.ids[step === 'posts-trash' ? 2 : 1];
            await rowAction(page, form, 'trash', out.target, true);
        } else if (step === 'posts-restore' || step === 'posts-delete') {
            out.target = Number(idArg);
            await page.goto(base + '/admin/posts?status=trash');
            out.ids = await rowIds(page);
            await rowAction(page, 'postsRowActionForm', step === 'posts-restore' ? 'restore' : 'delete_permanently', out.target, step === 'posts-delete');
        } else if (step === 'comments-status' || step === 'comments-delete') {
            await page.goto(base + '/admin/comments?page=2');
            out.ids = await rowIds(page);
            out.target = out.ids[step === 'comments-status' ? 2 : 3];
            if (step === 'comments-status') {
                const item = await commentMenuItem(page, out.target, '.js-comment-row-action[data-comment-action="status"]');
                out.status = await item.getAttribute('data-comment-status');
                await Promise.all([page.waitForNavigation(), item.click()]);
            } else {
                const item = await commentMenuItem(page, out.target, '.js-comment-row-action[data-comment-action="delete"]');
                await item.click();
                await confirmModal(page);
            }
        } else if (step === 'filters-per-page') {
            await page.goto(base + '/admin/posts?per_page=100');
            await Promise.all([page.waitForNavigation(), page.selectOption('#statusFilter', 'draft')]);
            out.posts = page.url();
            await page.goto(base + '/admin/pages?per_page=100');
            await Promise.all([page.waitForNavigation(), page.selectOption('#pagesStatusFilter', 'draft')]);
            out.pages = page.url();
        } else {
            throw new Error('Unbekannter Schritt: ' + step);
        }
        out.url = page.url();
    } finally {
        await browser.close();
    }
    console.log(JSON.stringify(out));
}

main().catch((error) => {
    console.log(JSON.stringify({ step, abort: String(error && error.stack ? error.stack : error) }));
    process.exit(2);
});
