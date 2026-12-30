/*
 * „Freigeben“ nach einem Autosave im selben Fenster, aufgerufen aus teile/freigabe.php.
 *
 *   node TESTS/release-4.4.6/freigabe-browser.cjs <Basis-URL> <Konto> <Kennwort> <Beitrags-ID>
 */
const { chromium } = require('playwright');

const [base, user, password, postId] = process.argv.slice(2);

(async () => {
    const browser = await chromium.launch();
    const page = await browser.newPage();
    const result = {};
    try {
        await page.goto(base + '/cms-login');
        await page.fill('input[type=password]', password);
        await page.fill('input[type=text], input[name=username], input[type=email]', user);
        await Promise.all([page.waitForNavigation(), page.press('input[type=password]', 'Enter')]);
        for (const locale of ['de', 'en']) {
            await page.goto(base + '/admin/posts?action=edit&id=' + postId + '&lang=' + locale);
            // Quelle statt verkleinerter Kopie: Die entsteht erst beim Release.
            result[locale] = await page.evaluate(async () => {
                const { initEditGuard } = await import('/assets/js/post-editor/edit-guard.js');
                const approval = document.querySelector('form[data-workflow-form] input[name="edit_base_version"]');
                const form = document.querySelector('input[name="edit_session"]').form;
                const loaded = approval.value.split('.');
                initEditGuard(form, { client: { post: async () => ({}), token: '' }, endpoint: '' }).setVersion('neu-de.neu-en.neu-gemeinsam');
                return { locale: form.querySelector('input[name="editor_locale"]')?.value, loaded, now: approval.value.split('.') };
            });
        }
    } catch (error) {
        result.error = String(error.message || error);
    }
    console.log(JSON.stringify(result));
    await browser.close();
})();
