/*
 * Lighthouse-Messung der Kernseiten im Standard-Theme (Audit 4.2.0, AP-12.8): Startseite, Beitrag, Seite, Kategorie und Forum der
 * Testinstallation aus run.php, als Mobilgerät mit der Standarddrosselung von Lighthouse (langsames 4G, vierfach gedrosselte CPU).
 * Gefordert: Leistung mindestens `min` Punkte und CLS höchstens 0,1. Ausgegeben werden außerdem LCP, TBT, Gewicht nach Art und
 * die Zahl der blockierenden Stylesheets. Der eingebaute PHP-Server komprimiert nicht; die Gewichte sind daher unkomprimiert.
 *
 *   node TESTS/core-performance/browser.cjs <Basis-URL> <Mindestpunkte> <Pfad>...
 */
const path = require('path');
const { chromium } = require('playwright');
const chromeLauncher = require('chrome-launcher');

const base = process.argv[2];
const min = Number(process.argv[3] || 90);
const pages = process.argv.slice(4);

async function main() {
    const lighthouse = (await import(require('url').pathToFileURL(path.join(path.dirname(require.resolve('lighthouse/package.json')), 'core/index.js')).href)).default;
    const chrome = await chromeLauncher.launch({ chromePath: chromium.executablePath(), chromeFlags: ['--headless=new', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage'] });
    const rows = [];
    try {
        for (const p of pages) {
            // Ein Laufzeitfehler von Lighthouse selbst (z. B. NO_NAVSTART unter Last) ist kein Messwert: bis zu zwei weitere Versuche.
            let lhr;
            for (let attempt = 0; attempt < 3; attempt++) {
                lhr = (await lighthouse(base + p, { port: chrome.port, output: 'json', logLevel: 'error', onlyCategories: ['performance'] })).lhr;
                if (!lhr.runtimeError) {
                    break;
                }
            }
            const audit = (id) => lhr.audits[id] || {};
            const weights = {};
            for (const item of ((audit('network-requests').details || {}).items || [])) {
                const kind = item.resourceType || 'Other';
                weights[kind] = (weights[kind] || 0) + (item.resourceSize || 0);
            }
            const blocking = ((audit('render-blocking-resources').details || {}).items || []).length;
            rows.push({
                path: p,
                score: Math.round((lhr.categories.performance.score || 0) * 100),
                cls: Number(audit('cumulative-layout-shift').numericValue || 0),
                lcp: audit('largest-contentful-paint').displayValue || '–',
                tbt: audit('total-blocking-time').displayValue || '–',
                weights: Object.fromEntries(Object.entries(weights).map(([k, v]) => [k, Math.round(v / 1024)])),
                blocking,
                error: lhr.runtimeError ? lhr.runtimeError.message : '',
            });
        }
    } finally {
        await chrome.kill();
    }
    console.log(JSON.stringify({ min, rows }));
}

main().catch((error) => {
    console.log(JSON.stringify({ abort: String(error && error.stack ? error.stack : error) }));
    process.exit(2);
});
