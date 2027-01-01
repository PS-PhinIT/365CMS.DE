/* Browserteil von website.php: node website.cjs <Adresse> <Slug> <Ordner für Bilder>. Gibt je Prüfung eine JSON-Zeile aus, am Ende „fertig“. */
const fs = require('fs');
const { chromium } = require('playwright');

const [base, slug, folder] = process.argv.slice(2);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: ok ? '' : JSON.stringify(detail).slice(0, 900) }));
/* Aus 4.5.2: Die Titel der Kästen sind h3, und die Knöpfe zum Herunterladen heißen für Screenreader anders als sichtbar. */
const KNOWN = ['heading-order', 'label-content-name-mismatch'];
let axe = '';
try {
    axe = fs.readFileSync(process.env.CMS_TEST_AXE || require.resolve('axe-core/axe.min.js'), 'utf8');
} catch {
    console.log('axe-core fehlt (CMS_TEST_AXE setzen)');
}

(async () => {
    const browser = await chromium.launch();
    try {
        const errors = [];
        const foreign = [];
        const page = await (await browser.newContext({ baseURL: base })).newPage();
        page.on('pageerror', (error) => errors.push(error.message));
        page.on('console', (message) => { if (/Content Security Policy|TrustedHTML/.test(message.text())) errors.push(message.text()); });
        page.on('request', (request) => { if (!request.url().startsWith(base) && !request.url().startsWith('data:')) foreign.push(request.url()); });
        for (const [name, path, root] of [['Übersicht', '/downloads', '.cms-dl-archive'], ['Einzelseite', '/downloads/' + slug, '.cms-dl-single'], ['Blöcke', '/gemischt', '.cms-dl']]) {
            for (const width of [1280, 390]) {
                await page.setViewportSize({ width, height: 900 });
                await page.goto(path);
                const state = await page.evaluate((selector) => {
                    const limit = document.documentElement.clientWidth;
                    const sources = [...document.querySelectorAll('.cms-dl__source')];
                    return {
                        over: [...document.querySelectorAll(selector + ', ' + selector + ' *')].filter((item) => item.getBoundingClientRect().right > limit + 1 && !item.closest('.cms-dl__sr')).slice(0, 4).map((item) => item.className),
                        visible: sources.length > 0 && sources.every((item) => item.getBoundingClientRect().height > 10 && /^Quelle: GitHub, anna\//.test(item.textContent)),
                    };
                }, root);
                check(state.over.length === 0 && state.visible, `${name} ${width}: Quelle sichtbar, nichts ragt über den Rand`, state);
                if (axe) {
                    await page.evaluate(axe);
                    const found = await page.evaluate(async ([selector, known]) => (await window.axe.run(selector, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] })).violations.filter((item) => !known.includes(item.id)).map((item) => item.id + ': ' + item.nodes[0].html.slice(0, 200)), [root, KNOWN]);
                    check(found.length === 0, `${name} ${width}: axe ohne Fund`, found);
                }
                await page.screenshot({ path: `${folder}/website-${root.slice(1)}-${width}.png`, fullPage: true });
            }
        }
        await page.goto('/downloads/' + slug);
        const link = page.getByRole('link', { name: 'anna/werkzeuge', exact: true });
        await link.focus();
        check(await link.evaluate((item) => item === document.activeElement && getComputedStyle(item).outlineStyle !== 'none'), 'Quelle mit der Tastatur erreichbar, Fokus sichtbar');
        check(errors.length === 0, 'keine Fehler in der Konsole', errors);
        check(foreign.length === 0, 'der Browser fragt keinen fremden Server ab', foreign);
        console.log('fertig');
    } finally {
        await browser.close();
    }
})().catch((error) => { console.log(String(error)); process.exit(1); });
