/**
 * Gleichwertigkeit der minifizierten Admin-Assets (Audit 4.3.6, PERF-15), ohne Datenbank.
 *
 *   node TESTS/admin-js/browser/minified.js
 *
 * Für jede Quelle aus AdminAssetMinifier::PATTERNS mit `.min`-Fassung:
 *   - Skripte: Syntaxbaum (acorn, klassisches Skript) von Quelle und .min ohne Positionsangaben identisch,
 *   - Stylesheets: CSSOM in Chromium (Selektoren, Deklarationen, @media/@supports) identisch; Leerraum an Kommata
 *     in Werten (var()-Rückfallwerte, eigene Eigenschaften) zählt nicht.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const acorn = require('/opt/node-tools/node_modules/acorn');
const { chromium } = require('/opt/node-tools/node_modules/playwright');

const ROOT = path.resolve(__dirname, '..', '..', '..');
const ASSETS = path.join(ROOT, 'CMS', 'assets');
const PHP = process.env.PHP_BIN || 'php';

// Quellenliste aus dem PHP-Code (dieselbe Liste wie cms_asset_url()).
const sources = execFileSync(PHP, ['-r', 'define("ABSPATH", ' + JSON.stringify(path.join(ROOT, 'CMS') + '/') + '); require ABSPATH . "core/Services/AdminAssetMinifier.php";'
    + ' echo implode("\\n", \\CMS\\Services\\AdminAssetMinifier::sources(ABSPATH . "assets"));'], { encoding: 'utf8' }).split('\n').filter(Boolean);

const strip = (key, value) => (key === 'start' || key === 'end' || key === 'loc' || key === 'range') ? undefined : value;
const parse = (file) => JSON.stringify(acorn.parse(fs.readFileSync(file, 'utf8'), { ecmaVersion: 'latest', sourceType: 'script' }), strip);
let ok = 0;
let failed = 0;
const report = (pass, label, detail) => {
    if (pass) {
        ok++;
        if (process.argv.includes('-v')) console.log('  ok   ' + label);
    } else {
        failed++;
        console.log('  FAIL ' + label + (detail ? '\n       ' + detail : ''));
    }
};

(async () => {
    const browser = await chromium.launch();
    const page = await browser.newPage();
    for (const relative of sources) {
        const source = path.join(ASSETS, relative);
        const minified = source.replace(/\.(js|css)$/, '.min.$1');
        if (!fs.existsSync(minified)) {
            report(false, relative + ': .min fehlt');
            continue;
        }
        if (relative.endsWith('.js')) {
            let a = '';
            let b = '';
            try {
                a = parse(source);
                b = parse(minified);
            } catch (error) {
                report(false, relative + ': Syntax', error.message);
                continue;
            }
            let i = 0;
            while (i < a.length && a[i] === b[i]) i++;
            report(a === b, relative + ': gleicher Syntaxbaum', a === b ? '' : 'Quelle …' + a.slice(Math.max(0, i - 120), i + 120) + '\n       .min   …' + b.slice(Math.max(0, i - 120), i + 120));
            continue;
        }
        const diff = await page.evaluate(([a, b]) => {
            const dump = (text) => {
                const sheet = new CSSStyleSheet();
                sheet.replaceSync(text);
                const out = [];
                (function walk(rules) {
                    for (const rule of rules) {
                        if (rule.cssRules && rule.cssRules.length > 0) {
                            out.push(rule.cssText.split('{')[0]);
                            if (rule.style) out.push(rule.style.cssText);
                            walk(rule.cssRules);
                        } else {
                            out.push(rule.cssText);
                        }
                    }
                })(sheet.cssRules);
                return out.map((entry) => entry.replace(/\s*,\s*/g, ','));
            };
            const x = dump(a);
            const y = dump(b);
            if (x.length !== y.length) return 'Regeln ' + x.length + ' / ' + y.length;
            for (let i = 0; i < x.length; i++) {
                if (x[i] !== y[i]) return 'Regel ' + i + ': ' + x[i] + '  ≠  ' + y[i];
            }
            return x.length > 0 ? '' : 'keine Regeln';
        }, [fs.readFileSync(source, 'utf8'), fs.readFileSync(minified, 'utf8')]);
        report(diff === '', relative + ': gleiches CSSOM', diff);
    }
    await browser.close();
    console.log('\n' + ok + ' ok, ' + failed + ' fehlgeschlagen (' + sources.length + ' Dateien)');
    process.exit(failed > 0 ? 1 : 0);
})().catch((error) => {
    console.error(error);
    process.exit(1);
});
