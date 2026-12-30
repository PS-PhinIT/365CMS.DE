// Schriftbild des Seitentitels und Regeln von axe-core auf ausgewählten Adminseiten. Aufruf durch run.php.
const { chromium } = require('playwright');
const [, , base, user, password] = process.argv;
let axe = '';
try {
    axe = require('fs').readFileSync(process.env.CMS_TEST_AXE || require.resolve('axe-core/axe.min.js'), 'utf8');
} catch (error) { /* ohne axe-core bleibt es beim Schriftbild */ }
const PAGES = ['', '/posts', '/posts?action=edit&id=1', '/pages?action=edit&id=1', '/users', '/community', '/community-structure', '/legal-sites', '/knowledgebase?section=edit&id=1', '/settings?tab=security', '/theme-editor'];

(async () => {
    const browser = await chromium.launch();
    const page = await (await browser.newContext({ bypassCSP: true })).newPage();
    page.setDefaultTimeout(20000);
    await page.goto(base + '/cms-login');
    await page.fill('input[name="username"]', user);
    await page.fill('input[type="password"]', password);
    await Promise.all([page.waitForNavigation(), page.press('input[type="password"]', 'Enter')]);
    const result = { titles: [], axe: axe === '' ? null : [] };
    for (const path of PAGES) {
        await page.goto(base + '/admin' + path);
        const title = await page.evaluate(() => {
            const heading = document.querySelector('.page-header .page-title');
            const style = heading && getComputedStyle(heading);
            return style ? [heading.tagName, style.fontSize, style.fontWeight, style.marginTop, style.marginBottom].join(' ') : '';
        });
        if (title !== '' && !/^H1 22px 700 0px (0px|4px)$/.test(title)) {
            result.titles.push(path + ': ' + title);
        }
        if (axe !== '') {
            await page.addScriptTag({ content: axe });
            const found = await page.evaluate(async () => (await window.axe.run(document, { runOnly: { type: 'rule', values: ['page-has-heading-one', 'heading-order', 'landmark-unique'] } })).violations
                .map((violation) => violation.id + ' ' + violation.nodes[0].target.join(' ')));
            result.axe.push(...found.map((text) => path + ': ' + text));
        }
    }
    await browser.close();
    console.log(JSON.stringify(result));
})().catch((error) => { console.log(error.message); process.exit(1); });
