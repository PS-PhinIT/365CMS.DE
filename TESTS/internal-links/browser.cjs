// Klickt im Beitrags- und Seiteneditor alle Vorschläge an und speichert. Aufruf durch run.php.
const { chromium } = require('playwright');
const [, , base, user, password, post, page] = process.argv;

(async () => {
    const browser = await chromium.launch();
    const p = await (await browser.newContext({ viewport: { width: 1360, height: 1000 } })).newPage();
    const errors = [];
    p.setDefaultTimeout(20000);
    p.on('pageerror', (error) => errors.push(error.message));
    p.on('console', (message) => { if (message.type() === 'error' && /Content Security|TrustedHTML/.test(message.text())) { errors.push(message.text()); } });
    p.on('dialog', (dialog) => dialog.accept());
    await p.goto(base + '/cms-login');
    await p.fill('input[name="username"]', user);
    await p.fill('input[type="password"]', password);
    await Promise.all([p.waitForNavigation(), p.click('button[type="submit"]')]);

    for (const [url, count] of [[`/admin/posts?action=edit&id=${post}`, 2], [`/admin/pages?action=edit&id=${page}`, 1]]) {
        await p.goto(base + url);
        await p.waitForSelector('#editorjs_wrap [contenteditable="true"]');
        await p.evaluate(() => { document.querySelector('[data-link-suggestions]').open = true; });
        await p.click('[data-link-suggestions-run]');
        await p.waitForFunction((n) => document.querySelectorAll('[data-link-suggestions-list] li').length === n, count);
        for (let i = 0; i < count; i++) {
            await p.locator('[data-link-suggestions-list] button').first().click();
        }
        const status = await p.textContent('[data-link-suggestions-status]');
        if (!status.includes('gesetzt')) { throw new Error('Meldung: ' + status); }
        await p.waitForTimeout(800);
        await Promise.all([p.waitForNavigation(), p.evaluate(() => {
            const form = document.querySelector('[data-link-suggestions]').closest('form');
            form.requestSubmit(Array.from(form.elements).find((element) => element.type === 'submit' && !element.hasAttribute('form') && !['_action', 'draft_workflow'].includes(element.name)) || null);
        })]);
        await p.waitForLoadState();
    }
    await browser.close();
    if (errors.length) { throw new Error(errors.join('\n')); }
})().catch((error) => { console.log(error.message); process.exit(1); });
