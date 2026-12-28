/*
 * Browser-Prüfung des Standard-Themes cms-default (Audit 4.3.6, AP-436-11): Playwright, Chromium, axe-core.
 * Die Seiten stammen aus der Testinstallation von run.php (manifest.json mit Seiten, Stylesheets und Skripten); alle Anfragen an
 * http://127.0.0.1 beantwortet die Request-Interception aus diesem Verzeichnis, andere Adressen werden abgebrochen.
 *
 * Geprüft:
 *  - THEME-03: Tab, Enter auf dem Sprunglink: Fokus im <main>, Hash gesetzt, bei reduzierter Bewegung kein weiches Scrollen,
 *    der nächste Tab bleibt im Inhalt.
 *  - THEME-04: Escape im Kommentarfeld lässt den Fokus im Feld, auch wenn die Header-Suche noch offen ist (sie schließt, der Fokus
 *    bleibt); Escape in der offenen Suche schließt sie und gibt den Fokus an den Suchknopf zurück; Escape im offenen Mobilmenü schließt es.
 *  - THEME-23: Untermenü: aria-haspopup, aria-expanded folgt Fokus/Zeiger, Escape schließt und fokussiert den Menüpunkt.
 *  - THEME-05/-09: jedes sichtbare Formularfeld hat einen Namen, die Felder des Kommentarformulars ein <label>.
 *  - THEME-08: Rahmen der Eingabefelder gegen Feld und Umgebung mindestens 3:1 (berechnete Farben).
 *  - THEME-14: Badge „UPDATE“ mindestens 4,5:1 (Text gegen die zusammengesetzte Fläche).
 *  - THEME-13: bei 320 px kein waagrechter Überlauf (Start, Blog, Kategorie, Schlagwort, Suche, Beitrag mit langem Titel, Schlagwort,
 *    Kategorie und Autorennamen, Beitrag mit Kommentar mit langer Adresse).
 *  - THEME-24: Druckansicht ohne Kopf, Sidebar, Fuß und Kommentarformular, Linkziele hinter externen Links.
 *  - THEME-29: color-scheme: light.
 *  - axe-core (WCAG 2.0/2.1/2.2 A und AA): keine Verstöße gegen label, color-contrast und ARIA-Regeln; übrige Treffer als Hinweis.
 *
 *   node TESTS/theme-a11y/browser.cjs <Verzeichnis mit manifest.json>
 */
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');
const axeSource = fs.readFileSync(require.resolve('axe-core/axe.min.js'), 'utf8');

const dir = process.argv[2];
const manifest = JSON.parse(fs.readFileSync(path.join(dir, 'manifest.json'), 'utf8'));
const origin = manifest.origin;
const AXE_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
// Regeln dieses Pakets: Beschriftungen, Kontrast und ARIA-Zustände. Andere Treffer stehen als Hinweis in der Ausgabe.
const AXE_BLOCKING = ['label', 'color-contrast', 'aria-allowed-attr', 'aria-valid-attr-value', 'aria-required-attr', 'skip-link', 'nested-interactive', 'select-name'];

let checks = 0;
let failures = 0;
const lines = [];
const notes = [];
function check(ok, label, detail) {
    checks++;
    if (!ok) {
        failures++;
        lines.push('  FAIL  ' + label + (detail !== undefined ? '\n        ' + detail : ''));
    } else {
        lines.push('  ok    ' + label);
    }
}

function url(key) {
    for (const [p, entry] of Object.entries(manifest.pages)) {
        if (entry.key === key) {
            return origin + p;
        }
    }
    throw new Error('Seite fehlt: ' + key);
}

async function route(context) {
    await context.route('**/*', async (r) => {
        const u = new URL(r.request().url());
        if (u.hostname !== '127.0.0.1') {
            return r.abort();
        }
        const local = u.pathname + u.search;
        const page = manifest.pages[local];
        if (page) {
            return r.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: fs.readFileSync(path.join(dir, page.file)) });
        }
        const file = manifest.files[local] || manifest.files[u.pathname];
        if (file) {
            return r.fulfill({ status: 200, contentType: file[1] || 'application/octet-stream', body: fs.readFileSync(path.join(dir, file[0])) });
        }
        return r.fulfill({ status: 404, body: '' });
    });
}

/** Berechnete Kontraste im Browser: Farbe gegen die zusammengesetzte Hintergrundfläche (Vorfahren mit Deckkraft). */
const COLOR_HELPERS = `
window.__a11y = {
  parse(c) { const m = c.match(/rgba?\\(([^)]+)\\)/); if (!m) return [0,0,0,0]; const p = m[1].split(/[ ,\\/]+/).filter(Boolean).map(Number); return [p[0], p[1], p[2], p.length > 3 ? p[3] : 1]; },
  over(top, bottom) { const a = top[3]; return [top[0]*a + bottom[0]*(1-a), top[1]*a + bottom[1]*(1-a), top[2]*a + bottom[2]*(1-a), 1]; },
  lum(c) { const ch = c.slice(0,3).map(v => { v /= 255; return v <= 0.03928 ? v/12.92 : Math.pow((v+0.055)/1.055, 2.4); }); return 0.2126*ch[0] + 0.7152*ch[1] + 0.0722*ch[2]; },
  ratio(a, b) { const x = this.lum(a), y = this.lum(b); return (Math.max(x,y)+0.05)/(Math.min(x,y)+0.05); },
  background(el) { const layers = []; for (let n = el; n; n = n.parentElement) { const bg = this.parse(getComputedStyle(n).backgroundColor); if (bg[3] > 0) layers.push(bg); if (bg[3] >= 1) break; } let c = [255,255,255,1]; for (let i = layers.length - 1; i >= 0; i--) c = this.over(layers[i], c); return c; },
};`;

async function axe(page, label) {
    await page.evaluate(axeSource);
    const result = await page.evaluate((tags) => window.axe.run(document, { runOnly: { type: 'tag', values: tags } }), AXE_TAGS);
    const blocking = result.violations.filter((v) => AXE_BLOCKING.includes(v.id));
    check(blocking.length === 0, label + ': axe ohne Verstöße gegen ' + AXE_BLOCKING.join(', '),
        blocking.map((v) => v.id + ' (' + v.nodes.length + '): ' + v.nodes.slice(0, 3).map((n) => (n.target || []).join(' ') + ' – ' + (n.failureSummary || '').split('\n').slice(0, 2).join(' ')).join(' | ')).join('\n        '));
    for (const v of result.violations.filter((x) => !AXE_BLOCKING.includes(x.id))) {
        notes.push(label + ': ' + v.id + ' (' + v.impact + ', ' + v.nodes.length + ' Knoten) ' + (v.nodes[0].target || []).join(' '));
    }
}

async function run() {
    const browser = await chromium.launch();
    try {
        // ── Sprunglink, reduzierte Bewegung (THEME-03) ───────────────────────────────────────────────────────────
        for (const motion of ['reduce', 'no-preference']) {
            const context = await browser.newContext({ viewport: { width: 1280, height: 800 }, reducedMotion: motion });
            await route(context);
            const page = await context.newPage();
            await page.addInitScript(() => {
                window.__scrolls = [];
                const original = window.scrollTo.bind(window);
                window.scrollTo = function (...args) { window.__scrolls.push(args[0]); return original(...args); };
            });
            await page.goto(url('blog'), { waitUntil: 'load' });
            await page.keyboard.press('Tab');
            const first = await page.evaluate(() => document.activeElement.className);
            check(first.includes('skip-link'), '[' + motion + '] erster Tab erreicht den Sprunglink (' + first + ')');
            await page.keyboard.press('Enter');
            const state = await page.evaluate(() => ({ id: document.activeElement.id, hash: location.hash, scrolls: window.__scrolls }));
            check(state.id === 'main-content', '[' + motion + '] Enter auf dem Sprunglink: Fokus auf <main id="main-content"> (' + state.id + ')');
            check(state.hash === '#main-content', '[' + motion + '] Hash #main-content gesetzt (' + state.hash + ')');
            const smooth = state.scrolls.some((s) => s && typeof s === 'object' && s.behavior === 'smooth');
            if (motion === 'reduce') {
                check(state.scrolls.length > 0 && !smooth, '[reduce] kein weiches Scrollen bei reduzierter Bewegung', JSON.stringify(state.scrolls));
            } else {
                check(smooth, '[no-preference] weiches Scrollen ohne reduzierte Bewegung', JSON.stringify(state.scrolls));
            }
            await page.keyboard.press('Tab');
            const next = await page.evaluate(() => !!document.activeElement.closest('main') && document.activeElement.tagName !== 'MAIN');
            check(next, '[' + motion + '] der nächste Tab landet im Inhalt (nicht wieder im Header)');
            await context.close();
        }

        // ── Escape (THEME-04), Untermenü (THEME-23) ────────────────────────────────────────────────────────────────
        {
            const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
            await route(context);
            const page = await context.newPage();
            await page.goto(url('beitrag'), { waitUntil: 'load' });
            await page.focus('textarea[name="comment"]');
            await page.keyboard.type('Hallo');
            await page.keyboard.press('Escape');
            const active = await page.evaluate(() => document.activeElement.getAttribute('name') || document.activeElement.id);
            check(active === 'comment', 'Escape im Kommentarfeld: der Fokus bleibt im Feld (' + active + ')');
            await page.focus('input[name="author"]');
            await page.keyboard.press('Escape');
            check(await page.evaluate(() => document.activeElement.getAttribute('name')) === 'author', 'Escape im Namensfeld: der Fokus bleibt im Feld');
            // Suche geöffnet und offen gelassen, dann ins Kommentarfeld: Escape darf den Fokus nicht in den Suchknopf holen.
            await page.click('#searchToggle');
            await page.waitForFunction(() => document.activeElement && document.activeElement.id === 'headerSearchInput');
            await page.click('textarea[name="comment"]');
            await page.keyboard.type(' Welt');
            // Die geschlossene Suchleiste macht den Kopf niedriger; scrollY folgt dem (Scroll-Anker), das Feld bleibt an seiner Stelle.
            const topBefore = await page.evaluate(() => Math.round(document.querySelector('textarea[name="comment"]').getBoundingClientRect().top));
            await page.keyboard.press('Escape');
            const openSearch = await page.evaluate(() => ({ focus: document.activeElement.getAttribute('name') || document.activeElement.id, top: Math.round(document.querySelector('textarea[name="comment"]').getBoundingClientRect().top), open: document.getElementById('headerSearch').classList.contains('is-open'), expanded: document.getElementById('searchToggle').getAttribute('aria-expanded') }));
            check(openSearch.focus === 'comment' && Math.abs(openSearch.top - topBefore) <= 1, 'Escape im Kommentarfeld bei offener Header-Suche: der Fokus bleibt im Feld, das Feld bleibt an seiner Stelle', JSON.stringify(openSearch) + ' vorher top ' + topBefore);
            check(!openSearch.open && openSearch.expanded === 'false', 'Escape im Kommentarfeld bei offener Header-Suche: die Suche schließt (aria-expanded="false")', JSON.stringify(openSearch));
            // Offene Suche: Escape schließt sie und gibt den Fokus zurück
            await page.click('#searchToggle');
            await page.waitForFunction(() => document.activeElement && document.activeElement.id === 'headerSearchInput');
            await page.keyboard.press('Escape');
            const search = await page.evaluate(() => ({ open: document.getElementById('headerSearch').classList.contains('is-open'), focus: document.activeElement.id, expanded: document.getElementById('searchToggle').getAttribute('aria-expanded') }));
            check(!search.open && search.focus === 'searchToggle' && search.expanded === 'false', 'Escape in der offenen Suche: geschlossen, Fokus auf dem Suchknopf', JSON.stringify(search));

            // Untermenü
            const group = page.locator('header .nav-group').first();
            const link = group.locator('> a');
            check(await link.getAttribute('aria-haspopup') === 'true', 'Untermenü: Menüpunkt mit aria-haspopup="true"');
            check(await link.getAttribute('aria-expanded') === 'false', 'Untermenü: geschlossen aria-expanded="false"');
            await link.focus();
            check(await link.getAttribute('aria-expanded') === 'true' && await group.locator('.nav-dropdown').isVisible(), 'Fokus auf dem Menüpunkt: Untermenü offen, aria-expanded="true"');
            await page.keyboard.press('Tab');
            check(await page.evaluate(() => !!document.activeElement.closest('.nav-dropdown')), 'Tab führt in das Untermenü');
            await page.keyboard.press('Escape');
            const closed = await page.evaluate(() => {
                const g = document.querySelector('header .nav-group');
                return { expanded: g.querySelector(':scope > a').getAttribute('aria-expanded'), visible: getComputedStyle(g.querySelector('.nav-dropdown')).display !== 'none', focusOnParent: document.activeElement === g.querySelector(':scope > a') };
            });
            check(closed.expanded === 'false' && !closed.visible && closed.focusOnParent, 'Escape im Untermenü: geschlossen, Fokus auf dem Menüpunkt', JSON.stringify(closed));
            await page.keyboard.press('Shift+Tab');
            await page.keyboard.press('Tab');
            check(await link.getAttribute('aria-expanded') === 'true' && await group.locator('.nav-dropdown').isVisible(), 'erneuter Fokus öffnet das Untermenü wieder');
            await page.mouse.move(5, 700);
            await page.locator('textarea[name="comment"]').focus();
            check(await link.getAttribute('aria-expanded') === 'false', 'Fokus verlässt das Untermenü: aria-expanded="false"');
            await group.hover();
            check(await link.getAttribute('aria-expanded') === 'true', 'Zeiger über dem Menüpunkt: aria-expanded="true"');
            await page.mouse.move(5, 700);
            await page.waitForTimeout(250);
            check(await link.getAttribute('aria-expanded') === 'false', 'Zeiger verlässt das Menü: aria-expanded="false"');
            await context.close();

            // Mobilmenü: Escape schließt es, Fokus zurück auf den Menüknopf
            const mobile = await browser.newContext({ viewport: { width: 375, height: 700 } });
            await route(mobile);
            const m = await mobile.newPage();
            await m.goto(url('blog'), { waitUntil: 'load' });
            await m.click('#navToggle');
            await m.keyboard.press('Escape');
            const nav = await m.evaluate(() => ({ open: document.getElementById('mobileNavPanel').classList.contains('is-open'), focus: document.activeElement.id }));
            check(!nav.open && nav.focus === 'navToggle', 'Escape im Mobilmenü: geschlossen, Fokus auf dem Menüknopf', JSON.stringify(nav));
            await mobile.close();
        }

        // ── Formulare, Kontraste, color-scheme, axe (THEME-05, -08, -09, -14, -29) ──────────────────────────────────────
        {
            const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
            await route(context);
            await context.addInitScript(COLOR_HELPERS);
            for (const key of ['blog', 'beitrag', 'kategorie', 'suche']) {
                const page = await context.newPage();
                await page.goto(url(key), { waitUntil: 'load' });
                const fields = await page.evaluate(() => Array.from(document.querySelectorAll('input:not([type=hidden]):not([type=submit]), textarea, select'))
                    .filter((f) => f.offsetParent !== null && f.getAttribute('aria-hidden') !== 'true' && !f.closest('[aria-hidden="true"]') && f.getBoundingClientRect().width > 2)
                    .map((f) => ({ name: f.name, labels: f.labels ? f.labels.length : 0, aria: (f.getAttribute('aria-label') || '').trim() })));
                const unnamed = fields.filter((f) => f.labels === 0 && f.aria === '');
                check(unnamed.length === 0, key + ': jedes sichtbare Formularfeld hat einen Namen', JSON.stringify(unnamed));
                if (key === 'beitrag') {
                    const comment = fields.filter((f) => ['author', 'email', 'comment'].includes(f.name));
                    check(comment.length === 3 && comment.every((f) => f.labels >= 1), 'beitrag: Name, E-Mail und Kommentar mit labels.length ≥ 1', JSON.stringify(comment));
                }
                const borders = await page.evaluate(() => Array.from(document.querySelectorAll('input.form-control, .form-field input, .form-field textarea, .sidebar input[type=search]'))
                    .filter((f) => f.offsetParent !== null && f.getBoundingClientRect().width > 2)
                    .map((f) => {
                        const style = getComputedStyle(f);
                        const border = window.__a11y.parse(style.borderTopColor);
                        const inside = window.__a11y.background(f);
                        const outside = window.__a11y.background(f.parentElement);
                        return { name: f.name || f.className, color: style.borderTopColor, inside: window.__a11y.ratio(border, inside), outside: window.__a11y.ratio(border, outside) };
                    }));
                const weak = borders.filter((b) => b.inside < 3 || b.outside < 3);
                check(borders.length > 0 && weak.length === 0, key + ': Rahmen der Eingabefelder mindestens 3:1 gegen Feld und Umgebung (' + borders.length + ' Felder)', JSON.stringify(weak));
                check(await page.evaluate(() => getComputedStyle(document.documentElement).colorScheme) === 'light', key + ': color-scheme: light');
                if (key === 'blog') {
                    const badges = await page.evaluate(() => Array.from(document.querySelectorAll('.meridian-update-badge')).map((b) => {
                        const style = getComputedStyle(b);
                        return { ratio: window.__a11y.ratio(window.__a11y.parse(style.color), window.__a11y.background(b)), size: parseFloat(style.fontSize) };
                    }));
                    check(badges.length > 0 && badges.every((b) => b.ratio >= 4.5), 'blog: Badge „UPDATE“ mindestens 4,5:1', JSON.stringify(badges));
                    check(badges.length > 0 && badges.every((b) => b.size >= 0.7 * 15 - 0.01), 'blog: Badge mindestens .7rem groß', JSON.stringify(badges));
                }
                await axe(page, key);
                await page.close();
            }
            await context.close();
        }

        // ── 320 px (THEME-13) ───────────────────────────────────────────────────────────────────────────────────
        {
            const context = await browser.newContext({ viewport: { width: 320, height: 640 } });
            await route(context);
            for (const key of ['blog', 'kategorie', 'tag', 'suche', 'beitrag', 'beitrag-lang', 'start', 'seite', 'autor']) {
                const page = await context.newPage();
                await page.goto(url(key), { waitUntil: 'load' });
                const result = await page.evaluate(() => ({
                    width: document.documentElement.scrollWidth,
                    // Elemente, die über den rechten Rand reichen (die äußersten zuerst), als Hinweis bei einem Fehler.
                    wide: Array.from(document.body.querySelectorAll('*')).filter((el) => {
                        if (el.getBoundingClientRect().right <= 321 || el.getClientRects().length === 0) return false;
                        for (let n = el; n && n !== document.body; n = n.parentElement) {
                            const style = getComputedStyle(n);
                            if (style.position === 'fixed' || (n !== el && style.overflowX !== 'visible')) return false;
                        }
                        return true;
                    }).slice(0, 6).map((el) => el.tagName.toLowerCase() + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/).join('.') : '') + ' ' + Math.round(el.getBoundingClientRect().right)),
                }));
                check(result.width <= 320, key + ': bei 320 px kein waagrechter Überlauf (scrollWidth ' + result.width + ')', result.wide.join(' | '));
                if (key === 'beitrag') {
                    // Kurze Glieder der Brotkrumen bleiben ganz (overflow-wrap: anywhere darf sie nicht mitten im Wort trennen).
                    const crumbs = await page.evaluate(() => Array.from(document.querySelectorAll('.breadcrumb-inner > a')).map((a) => {
                        const range = document.createRange();
                        range.selectNodeContents(a);
                        return { text: a.textContent.trim(), lines: new Set(Array.from(range.getClientRects()).map((r) => Math.round(r.top))).size };
                    }));
                    const split = crumbs.filter((c) => c.text.split(/\s+/).length === 1 && c.lines > 1);
                    check(crumbs.length >= 2 && split.length === 0, 'beitrag: bei 320 px keine Brotkrume aus einem Wort mitten im Wort getrennt', JSON.stringify(crumbs));
                }
                await page.close();
            }
            await context.close();
        }

        // ── Druckansicht (THEME-24) ──────────────────────────────────────────────────────────────────────────────
        {
            const context = await browser.newContext({ viewport: { width: 1000, height: 1200 } });
            await route(context);
            const page = await context.newPage();
            await page.goto(url('beitrag'), { waitUntil: 'load' });
            await page.emulateMedia({ media: 'print' });
            const print = await page.evaluate(() => {
                const shown = (sel) => Array.from(document.querySelectorAll(sel)).some((el) => getComputedStyle(el).display !== 'none' && el.getClientRects().length > 0);
                const body = document.querySelector('.post-body') || document.querySelector('main');
                const external = document.createElement('a');
                external.href = 'https://example.org/quelle';
                external.textContent = 'Quelle';
                body.appendChild(external);
                return {
                    header: shown('.site-header'), footer: shown('.site-footer'), sidebar: shown('.sidebar'), form: shown('.comment-form-wrap'), scroll: shown('.scroll-top'),
                    body: getComputedStyle(document.body).color + ' / ' + getComputedStyle(document.body).backgroundColor,
                    after: getComputedStyle(external, '::after').content,
                    title: shown('h1'),
                };
            });
            check(!print.header && !print.footer && !print.sidebar && !print.form && !print.scroll, 'Druck: Kopf, Fuß, Sidebar, Kommentarformular und Nach-oben-Knopf ausgeblendet', JSON.stringify(print));
            check(print.title, 'Druck: der Titel bleibt');
            check(print.body === 'rgb(0, 0, 0) / rgb(255, 255, 255)', 'Druck: schwarz auf weiß (' + print.body + ')');
            check(String(print.after).includes('https://example.org/quelle'), 'Druck: externe Links mit Ziel hinter dem Linktext (' + print.after + ')');
            await context.close();
        }
    } finally {
        await browser.close();
    }
    console.log(lines.join('\n'));
    if (notes.length > 0) {
        console.log('Hinweise (nicht blockierend, andere Pakete): ' + notes.length + '\n  ' + notes.join('\n  '));
    }
    console.log('Browser-Prüfung: ' + checks + ' Prüfungen, ' + failures + ' fehlgeschlagen');
    process.exit(failures === 0 ? 0 : 1);
}

run().catch((error) => {
    console.log(lines.join('\n'));
    console.log('Abbruch: ' + (error && error.stack ? error.stack : error));
    process.exit(2);
});
