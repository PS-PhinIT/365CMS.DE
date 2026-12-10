/*
 * Browser-Prüfung des Community-Editors (Playwright, Chromium): Markdown-Brücke, visueller Editor (SunEditor), Moduswechsel,
 * Zitat-Präfix, Absenden. Die Seite stammt aus der echten Vorlage `views/community/compose.php` (von run.php gerendert) und wird mit
 * dem CSP des CMS ausgeliefert (script-src/style-src mit Nonce, Trusted Types mit der Default-Policy aus cms-csp-runtime.js).
 *
 *   node TESTS/community-editor/browser.cjs <Verzeichnis der gerenderten Seiten>
 */
const http = require('http');
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const pagesDir = process.argv[2];
const assets = path.resolve(__dirname, '../../CMS/assets');
const types = { '.js': 'text/javascript', '.css': 'text/css', '.html': 'text/html; charset=utf-8', '.json': 'application/json', '.woff2': 'font/woff2', '.svg': 'image/svg+xml' };

let failures = 0;
let checks = 0;
const results = [];
function check(ok, label, detail) {
    checks++;
    if (!ok) {
        failures++;
        results.push('  FAIL  ' + label + (detail !== undefined ? '\n        ' + detail : ''));
    }
}

/** Minimaler Ersatz für die Vorschau des Servers: nur die Fälle der Prüfung. */
function previewFor(markdown) {
    const map = { 'Hallo **Welt**': '<p>Hallo <strong>Welt</strong></p>', 'Erste Zeile\n\nZweite *Zeile*': '<p>Erste Zeile</p><p>Zweite <em>Zeile</em></p>' };
    if (map[markdown] !== undefined) {
        return map[markdown];
    }
    if (!markdown.includes('](attachment:')) {
        return '<p>' + markdown.replace(/[<>&]/g, '') + '</p>';
    }
    // 42X-05, wie der ContentRenderer: eigene Anhänge (hier IDs unter 100) als Bild, fremde (ab 100) nur als Alternativtext.
    return markdown.split(/\n{2,}/).map((block) => '<p>' + block.replace(/[<>&]/g, '').replace(/!\[([^\]]*)\]\(attachment:(\d+)\)/g, (all, alt, id) => (Number(id) < 100 ? `<img src="/forum/anhang/${id}" alt="${alt}" width="64" height="48" loading="lazy">` : alt)) + '</p>').join('');
}

/** 42X-05: Upload-Attrappe (`/forum/api/anhang`) mit fortlaufenden IDs ab 50, Antwort wie ApiController::upload(). */
let nextAttachment = 50;
function uploadFor(body) {
    const name = (/filename="([^"]*)"/.exec(body) || [])[1] || 'datei';
    const id = nextAttachment++;
    const image = /\.(png|jpe?g|gif|webp)$/i.test(name);
    return { success: true, attachment: { id, name, is_image: image }, markdown: (image ? '!' : '') + `[${name}](attachment:${id})` };
}

/**
 * SunEditor setzt für sein Fokus-Hilfsfeld ein style-Attribut; das CSP des CMS (style-src mit Nonce) blockiert es und meldet es in der
 * Konsole. Die Meldung ist bekannt (auch im Admin) und folgenlos (community.css versteckt das Feld); jeder andere Fehler zählt.
 */
const realErrors = (errors) => errors.filter((text) => !/Applying inline style violates/.test(text));

const posted = [];
const server = http.createServer((req, res) => {
    const url = new URL(req.url, 'http://127.0.0.1');
    if (req.method === 'POST') {
        let body = '';
        req.on('data', (chunk) => { body += chunk; });
        req.on('end', () => {
            const params = new URLSearchParams(body);
            if (/\/(anhang|anhang-entfernen|entwurf)$/.test(url.pathname)) {
                res.writeHead(200, { 'Content-Type': 'application/json' });
                res.end(JSON.stringify(url.pathname.endsWith('/anhang') ? uploadFor(body) : { success: true }));
                return;
            }
            if (url.pathname.endsWith('/vorschau')) {
                res.writeHead(200, { 'Content-Type': 'application/json' });
                res.end(JSON.stringify({ success: true, html: previewFor(params.get('body') || '') }));
                return;
            }
            posted.push(Object.fromEntries(params));
            res.writeHead(200, { 'Content-Type': 'text/plain; charset=utf-8' });
            res.end('gespeichert');
        });
        return;
    }
    if (/^\/forum\/anhang\/\d+$/.test(url.pathname)) {
        // 42X-05: Anhangsbild (1×1 PNG) für die Bilder im visuellen Editor
        res.writeHead(200, { 'Content-Type': 'image/png' });
        res.end(Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64'));
        return;
    }
    if (url.pathname.startsWith('/assets/')) {
        const file = path.join(assets, url.pathname.slice('/assets/'.length));
        if (!file.startsWith(assets) || !fs.existsSync(file)) {
            res.writeHead(404);
            res.end();
            return;
        }
        res.writeHead(200, { 'Content-Type': types[path.extname(file)] || 'application/octet-stream' });
        fs.createReadStream(file).pipe(res);
        return;
    }
    const name = url.pathname.replace(/^\//, '') || 'new.html';
    const file = path.join(pagesDir, path.basename(name));
    if (!fs.existsSync(file)) {
        res.writeHead(404);
        res.end();
        return;
    }
    const nonce = require('crypto').randomBytes(12).toString('base64');
    const csp = [
        "default-src 'self'", `script-src 'self' 'nonce-${nonce}'`, `style-src 'self' 'nonce-${nonce}'`, "img-src 'self' data: blob:", "connect-src 'self'",
        "object-src 'none'", "base-uri 'self'", "form-action 'self'",
        'trusted-types cms365 default sanitize-html dompurify', "require-trusted-types-for 'script'",
    ].join('; ');
    const head = `<link rel="stylesheet" href="/assets/css/community.css">
<script src="/assets/dompurify/purify.min.js" nonce="${nonce}"></script>
<script src="/assets/js/cms-csp-runtime.js" nonce="${nonce}"></script>
<script type="module" src="/assets/js/community/community.js"></script>
<script type="module" src="/assets/js/community/editor.js"></script>` + (name === 'upload.html' ? '\n<script type="module" src="/assets/js/community/compose.js"></script>' : '');
    const html = '<!doctype html><html lang="de"><head><meta charset="utf-8">' + head + '</head><body>' + fs.readFileSync(file, 'utf8') + '</body></html>';
    res.writeHead(200, { 'Content-Type': types['.html'], 'Content-Security-Policy': csp });
    res.end(html);
});

async function newPage(browser, name, errors) {
    const page = await browser.newPage();
    page.on('console', (m) => { if (m.type() === 'error') { errors.push(m.text()); } });
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    await page.addInitScript(() => {
        window.__violations = [];
        document.addEventListener('securitypolicyviolation', (e) => window.__violations.push(e.violatedDirective + ' ' + e.blockedURI));
    });
    await page.goto(server.url + '/' + name);
    return page;
}

(async () => {
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    server.url = 'http://127.0.0.1:' + server.address().port;
    const browser = await chromium.launch();

    // ── Markdown-Brücke (reine Funktionen im Browser) ──
    {
        const errors = [];
        const page = await newPage(browser, 'new.html', errors);
        const cases = await page.evaluate(async () => {
            const { htmlToMarkdown, splitQuotePrefix, isVisualSafe, escapeText, attachmentRefs } = await import('/assets/js/community/md-bridge.js');
            const t = (html) => htmlToMarkdown(html);
            return {
                bold: t('<p>Hallo <strong>Welt</strong> und <em>du</em> <s>nicht</s></p>'),
                para: t('<p>Eins</p><p>Zwei</p>'),
                br: t('<p>A<br>B</p>'),
                heading: t('<h1>Titel</h1><h3>Klein</h3><h6>Winzig</h6>'),
                list: t('<ul><li>a</li><li>b<ul><li>c</li></ul></li></ul><ol><li>x</li><li>y</li></ol>'),
                quote: t('<blockquote><p>Zitat</p><p>Zwei</p></blockquote><p>danach</p>'),
                pre: t('<pre>a\n  b ``` c</pre>'),
                code: t('<p>nutze <code>x &lt; y</code> hier</p>'),
                hr: t('<p>a</p><hr><p>b</p>'),
                link: t('<p><a href="https://example.org/a_b(1)" title="T">Seite</a> <a href="javascript:alert(1)">böse</a> <a href="/forum/neu">rel</a> <a href="//evil.example">proto</a></p>'),
                escape: t('<p>1 * 2 = [x] _a_ `b` <i>c</i> a~b | # kein</p>'),
                lineStart: t('<p># nicht\n- Liste\n1. eins\n&gt; zitat</p>'),
                url: t('<p>siehe https://example.org/x_y_z bitte</p>'),
                drop: t('<p>vor<script>alert(1)</script><style>p{}</style><img src=x onerror=alert(1)><iframe src="//x"></iframe>nach</p>'),
                unwrap: t('<p><span style="color:red">rot</span> <u>unterstrichen</u> <font>f</font></p>'),
                table: t('<table><tr><td>a</td><td>b</td></tr></table>'),
                nbsp: t('<p>a&nbsp;&nbsp;b</p>'),
                empty: t('<p><br></p><p></p>'),
                nested: t('<div><div><p>x</p></div><p>y</p></div>'),
                strongEmpty: t('<p>a<strong> </strong>b</p>'),
                split1: splitQuotePrefix('> [quote=post:5]\n> Text\n> mehr\n\nAntwort hier'),
                split2: splitQuotePrefix('Kein Zitat\n> [quote=post:5]'),
                split3: splitQuotePrefix('> normales Zitat\n\nAntwort'),
                safe: [isVisualSafe('Einfacher *Text*\n\n- a\n- b'), isVisualSafe('| a | b |\n|---|---|'), isVisualSafe('![bild](x)'), isVisualSafe('- [ ] todo'), isVisualSafe('<b>x</b>'), isVisualSafe('    code'), isVisualSafe('Text [quote=post:3]'), isVisualSafe('Satz mit 3 < 4 und a > b')],
                esc: escapeText('a_b *c* https://x.y/a_b'),
                // 42X-05: Anhänge (Bild, Vorschau-Adresse, Datei-Link) werden wieder attachment:ID, alles andere entfällt
                attach: htmlToMarkdown('<p>a <img src="/forum/anhang/12" alt="b[1]"> <img src="/forum/anhang/13/vorschau" alt="c"></p><p><img src="https://evil.example/forum/anhang/9" alt="x"><img src="data:image/png;base64,AA" alt="d"><img src="/forum/anhang/16?x=1" alt="q"> <a href="/forum/anhang/14">datei.pdf</a> <a href="https://x.example/"><img src="/forum/anhang/15" alt="im Link"></a></p>', { attachmentBase: '/forum/anhang/' }),
                noBase: htmlToMarkdown('<p><img src="/forum/anhang/12" alt="b"></p>'),
                altEscape: htmlToMarkdown('<p><img src="/forum/anhang/7" alt="a\\b `c` <d>"></p>', { attachmentBase: '/forum/anhang/' }),
                safeAttach: [isVisualSafe('Text\n\n![bild.png](attachment:12)'), isVisualSafe('[![a](attachment:1)](https://x.y)'), isVisualSafe('![a](attachment:1) ![b](https://x.y/b.png)'), isVisualSafe('[mehr ![a](attachment:1)](x)')],
                refs: attachmentRefs('![a](attachment:3) [b](attachment:1) ![c](attachment:3) [d](attachment:0)'),
            };
        });
        check(cases.bold === 'Hallo **Welt** und *du* ~~nicht~~', 'bold/italic/strike', cases.bold);
        check(cases.para === 'Eins\n\nZwei', 'Absätze', JSON.stringify(cases.para));
        check(cases.br === 'A\\\nB', 'Zeilenumbruch (Backslash)', JSON.stringify(cases.br));
        check(cases.heading === '## Titel\n\n### Klein\n\n#### Winzig', 'Überschriften auf Ebene 2 bis 4 geklemmt', JSON.stringify(cases.heading));
        check(cases.list === '- a\n- b\n  - c\n\n1. x\n2. y', 'Listen mit Verschachtelung', JSON.stringify(cases.list));
        check(cases.quote === '> Zitat\n>\n> Zwei\n\ndanach', 'Zitat', JSON.stringify(cases.quote));
        check(cases.pre === '````\na\n  b ``` c\n````', 'Codeblock mit längerem Zaun', JSON.stringify(cases.pre));
        check(cases.code === 'nutze `x < y` hier', 'Inline-Code', JSON.stringify(cases.code));
        check(cases.hr === 'a\n\n---\n\nb', 'Trennlinie', JSON.stringify(cases.hr));
        check(cases.link.includes('[Seite](https://example.org/a_b%281%29 "T")') && cases.link.includes('[rel](/forum/neu)') && !cases.link.includes('javascript') && !cases.link.includes('evil') && cases.link.includes('böse') && cases.link.includes('proto'), 'Links: nur http/https/mailto/relativ, Klammern kodiert, böse Adressen nur als Text', JSON.stringify(cases.link));
        check(cases.escape === '1 \\* 2 = \\[x\\] \\_a\\_ \\`b\\` *c* a\\~b \\| # kein', 'Sonderzeichen maskiert', JSON.stringify(cases.escape));
        check(cases.lineStart === '\\# nicht\n\\- Liste\n\\1. eins\n\\> zitat' || cases.lineStart.split('\n').every((l) => /^\\/.test(l)), 'Zeilenanfänge maskiert', JSON.stringify(cases.lineStart));
        check(cases.url === 'siehe https://example.org/x_y_z bitte', 'Web-Adressen bleiben unmaskiert', JSON.stringify(cases.url));
        check(cases.drop === 'vornach', 'Skript, Stil, Bild und Frame entfallen', JSON.stringify(cases.drop));
        check(cases.unwrap === 'rot unterstrichen f', 'Unbekannte Inline-Tags werden entfaltet', JSON.stringify(cases.unwrap));
        check(cases.table === 'a b' || cases.table === 'a\n\nb' || (cases.table.includes('a') && cases.table.includes('b') && !cases.table.includes('|')), 'Tabellen werden zu Text', JSON.stringify(cases.table));
        check(cases.nbsp === 'a b', 'geschützte Leerzeichen', JSON.stringify(cases.nbsp));
        check(cases.empty === '', 'leere Absätze ergeben nichts', JSON.stringify(cases.empty));
        check(cases.nested === 'x\n\ny', 'verschachtelte Blöcke', JSON.stringify(cases.nested));
        check(cases.strongEmpty === 'a b', 'leeres Fett ohne Markierung', JSON.stringify(cases.strongEmpty));
        check(cases.split1.prefix === '> [quote=post:5]\n> Text\n> mehr' && cases.split1.rest === 'Antwort hier', 'Zitat-Präfix wird abgetrennt', JSON.stringify(cases.split1));
        check(cases.split2.prefix === '' && cases.split2.rest.startsWith('Kein Zitat'), 'Zitatmarker mitten im Text ist kein Präfix', JSON.stringify(cases.split2));
        check(cases.split3.prefix === '', 'normales Zitat ohne Marker bleibt im Text', JSON.stringify(cases.split3));
        check(JSON.stringify(cases.safe) === JSON.stringify([true, false, false, false, false, false, false, true]), 'isVisualSafe', JSON.stringify(cases.safe));
        check(cases.esc === 'a\\_b \\*c\\* https://x.y/a_b', 'escapeText', cases.esc);
        check(cases.attach === 'a ![b(1)](attachment:12) ![c](attachment:13)\n\n[datei.pdf](attachment:14) ![im Link](attachment:15)', '42X-05: Anhangsbilder und -links werden attachment:ID; fremde Hosts, data:, Abfrageteile und der Link um ein Bild entfallen', JSON.stringify(cases.attach));
        check(cases.noBase === '', '42X-05: ohne Anhangspfad entfallen Bilder wie bisher', JSON.stringify(cases.noBase));
        check(cases.altEscape === '![a\\\\b \\`c\\` \\<d\\>](attachment:7)', '42X-05: Alternativtext ohne Zeichen, die das Bild-Markdown aufbrechen', JSON.stringify(cases.altEscape));
        check(JSON.stringify(cases.safeAttach) === JSON.stringify([true, false, false, false]), '42X-05: isVisualSafe erlaubt nur eigene Anhangsbilder (nicht im Link, keine fremden Bilder)', JSON.stringify(cases.safeAttach));
        check(JSON.stringify(cases.refs) === JSON.stringify([1, 3]), '42X-05: attachmentRefs', JSON.stringify(cases.refs));
        // Die Fälle „drop“ füttern absichtlich feindliches HTML: DOMPurify parst es in einem inerten Dokument, dabei meldet der Browser die
        // blockierten Handler und Stile des CSP. Das ist Rauschen des Tests, kein Verhalten der Seite.
        const bridgeErrors = realErrors(errors).filter((text) => !/Executing inline event handler violates/.test(text));
        check(bridgeErrors.length === 0, 'Brücke: keine Konsolenfehler', bridgeErrors.join(' | '));
        await page.close();
    }

    // ── Visueller Editor: neues Thema ──
    {
        const errors = [];
        const page = await newPage(browser, 'new.html', errors);
        await page.waitForSelector('.cms-community-editor__visual .sun-editor', { timeout: 15000 });
        check(await page.locator('#cc-body').isHidden(), 'visuell: Markdown-Textfeld ist verborgen');
        check((await page.locator('.cms-community-editor__tabs button[aria-pressed="true"]').textContent()) === 'Visuell', 'visuell: Reiter „Visuell“ aktiv');
        check(await page.locator('#cc-body').evaluate((el) => el.required) === false, 'visuell: verborgenes Textfeld ist nicht required (sonst blockiert die Formularprüfung)');
        await page.fill('input[name="title"]', 'Mein Titel');
        check(await page.evaluate(() => { const el = document.querySelector('.__se__focus__temp__'); return !el || getComputedStyle(el).opacity === '0'; }), 'visuell: das Fokus-Hilfsfeld von SunEditor ist unsichtbar (trotz blockiertem style-Attribut)');
        await page.click('.se-wrapper-wysiwyg');
        await page.keyboard.type('Erster Absatz');
        await page.keyboard.press('Enter');
        await page.keyboard.type('Zweiter a_b ');
        await page.keyboard.press('Control+b');
        await page.keyboard.type('fett');
        await page.waitForTimeout(400);
        const value = (await page.locator('#cc-body').inputValue()).replace(/\r\n/g, '\n');
        check(value === 'Erster Absatz\n\nZweiter a\\_b **fett**', 'visuell: Eingabe landet als Markdown im Textfeld', JSON.stringify(value));
        // Wechsel in die Markdown-Ansicht
        await page.click('.cms-community-editor__tabs button[data-mode="markdown"]');
        check(await page.locator('#cc-body').isVisible(), 'Markdown-Ansicht zeigt das Textfeld');
        check(await page.locator('.cms-community-editor__visual .sun-editor').isHidden(), 'Markdown-Ansicht blendet den Editor aus');
        check(await page.locator('#cc-body').evaluate((el) => el.required) === true, 'Markdown-Ansicht: required wieder gesetzt');
        await page.fill('#cc-body', 'Hallo **Welt**');
        await page.click('.cms-community-editor__tabs button[data-mode="visual"]');
        await page.waitForSelector('.cms-community-editor__visual .sun-editor', { state: 'visible' });
        const html = await page.locator('.se-wrapper-wysiwyg').innerHTML();
        check(/<strong>Welt<\/strong>/.test(html), 'Zurück zu Visuell: Markdown wird über die Vorschau des Servers geladen', html);
        // Absenden
        await page.click('.se-wrapper-wysiwyg');
        await page.keyboard.press('Control+Home');
        await page.keyboard.type('Vorab ');
        posted.length = 0;
        await page.click('button[type="submit"]');
        await page.waitForLoadState('load');
        check(posted.length === 1 && posted[0].body.replace(/\r\n/g, '\n') === 'Vorab Hallo **Welt**' && posted[0].title === 'Mein Titel' && typeof posted[0].csrf_token === 'string', 'Absenden schickt Titel, Token und den Markdown-Text', JSON.stringify(posted));
        // Außer dem bekannten style-Attribut von SunEditor darf das CSP nichts blockieren (Skripte, Trusted Types, Verbindungen).
        const violations = await page.evaluate(() => window.__violations || []);
        const foreign = violations.filter((entry) => !/^style-src/.test(entry));
        check(foreign.length === 0, 'visuell: keine CSP-Verletzung außer dem style-Attribut von SunEditor', foreign.join(' | '));
        check(realErrors(errors).length === 0, 'visuell: keine Konsolenfehler (inklusive Trusted Types)', realErrors(errors).join(' | '));
        await page.close();
    }

    // ── 42X-05: Anhänge im visuellen Editor (Upload, vorhandener Anhang, Verwerfen, Moduswechsel, fremder Anhang) ──
    {
        const errors = [];
        const page = await newPage(browser, 'upload.html', errors);
        await page.waitForSelector('.cms-community-editor__visual .sun-editor', { timeout: 15000 });
        const area = '.cms-community-editor__visual [contenteditable="true"]';
        const images = () => page.locator(area + ' img').count();
        // 42X-04: die Pfeilknöpfe neben Liste und Codeblock haben einen zugänglichen Namen (axe button-name)
        const arrows = await page.locator('.sun-editor .se-sub-arrow-btn').evaluateAll((list) => list.map((btn) => btn.getAttribute('aria-label') || ''));
        check(arrows.length >= 3 && arrows.every((label) => label.trim() !== ''), '42X-04: Pfeilknöpfe der Werkzeugleiste mit aria-label', JSON.stringify(arrows));
        const png = Buffer.from('89504e470d0a1a0a', 'hex');
        await page.setInputFiles('#cc-files', { name: 'a.png', mimeType: 'image/png', buffer: png });
        await page.waitForFunction((sel) => document.querySelectorAll(sel + ' img').length === 1, area, { timeout: 5000 }).catch(() => undefined);
        await page.setInputFiles('#cc-files', { name: 'b.png', mimeType: 'image/png', buffer: png });
        await page.waitForFunction((sel) => document.querySelectorAll(sel + ' img').length === 2, area, { timeout: 5000 }).catch(() => undefined);
        let value = await page.locator('#cc-body').inputValue();
        const first = /attachment:(\d+)/.exec(value);
        check(/^!\[a\.png\]\(attachment:\d+\)\n\n!\[b\.png\]\(attachment:\d+\)$/.test(value), '42X-05: zwei Uploads im visuellen Modus stehen nacheinander im Text (der zweite ersetzt den ersten nicht)', JSON.stringify(value));
        const sources = await page.locator(area + ' img').evaluateAll((list) => list.map((img) => img.getAttribute('src')));
        check(sources.length === 2 && sources.every((src) => /^\/forum\/anhang\/\d+$/.test(src)), '42X-05: Bilder im Editor zeigen auf die Anhangsadresse', JSON.stringify(sources));
        check(!/Markdown-Ansicht/.test(await page.locator('#cc-status').textContent()), '42X-05: kein Verweis auf die Markdown-Ansicht nach dem Upload');
        await page.click('[data-cc-attachment="41"] [data-cc-attachment-insert]');
        await page.waitForFunction((sel) => document.querySelectorAll(sel + ' img').length === 3, area, { timeout: 3000 }).catch(() => undefined);
        value = await page.locator('#cc-body').inputValue();
        check(value.endsWith('![vorhanden.png](attachment:41)') && (await images()) === 3, '42X-05: „Einfügen“ eines vorhandenen Anhangs im visuellen Modus', JSON.stringify(value));
        await page.click(`[data-cc-attachment="${first ? first[1] : 0}"] [data-cc-attachment-discard]`);
        await page.waitForFunction((sel) => document.querySelectorAll(sel + ' img').length === 2, area, { timeout: 3000 }).catch(() => undefined);
        value = await page.locator('#cc-body').inputValue();
        check(!value.includes('a.png') && (await images()) === 2, '42X-05: „Verwerfen“ entfernt das Bild auch im visuellen Editor', JSON.stringify(value));
        await page.click('.cms-community-editor__tabs button[data-mode="markdown"]');
        const source = await page.locator('#cc-body').inputValue();
        await page.click('.cms-community-editor__tabs button[data-mode="visual"]');
        await page.waitForFunction(() => document.getElementById('cc-body').hidden, null, { timeout: 5000 }).catch(() => undefined);
        check(!(await page.locator('#cc-body').isVisible()) && (await images()) === 2, '42X-05: Quelle mit eigenen Anhangsbildern öffnet im visuellen Editor');
        await page.click('.cms-community-editor__tabs button[data-mode="markdown"]');
        check((await page.locator('#cc-body').inputValue()) === source, '42X-05: Markdown → Visuell → Markdown ohne Verlust', JSON.stringify([source, await page.locator('#cc-body').inputValue()]));
        await page.fill('#cc-body', 'Fremd: ![x](attachment:120)');
        await page.click('.cms-community-editor__tabs button[data-mode="visual"]');
        await page.waitForTimeout(800);
        check(await page.locator('#cc-body').isVisible() && (await page.locator('#cc-body').inputValue()) === 'Fremd: ![x](attachment:120)', '42X-05: Anhang, den die Vorschau nicht einbettet, bleibt in der Markdown-Ansicht (Verweis geht nicht verloren)');
        check(realErrors(errors).length === 0, '42X-05: keine Konsolenfehler', realErrors(errors).join(' | '));
        await page.close();
    }

    // ── Leeres Absenden im visuellen Modus ──
    {
        const errors = [];
        const page = await newPage(browser, 'new.html', errors);
        await page.waitForSelector('.cms-community-editor__visual .sun-editor', { timeout: 15000 });
        await page.fill('input[name="title"]', 'Nur Titel');
        posted.length = 0;
        await page.click('button[type="submit"]');
        await page.waitForTimeout(300);
        check(posted.length === 0, 'leerer Text wird nicht abgeschickt');
        check(await page.locator('#cc-status').isVisible(), 'leerer Text: Hinweis erscheint');
        check(realErrors(errors).length === 0, 'leer: keine Konsolenfehler', realErrors(errors).join(' | '));
        await page.close();
    }

    // ── Antwort mit Zitat-Präfix ──
    {
        const errors = [];
        const page = await newPage(browser, 'reply.html', errors);
        await page.waitForSelector('.cms-community-editor__visual .sun-editor', { timeout: 15000 });
        check(await page.locator('.cms-community-editor__prefix').isVisible(), 'Antwort: Zitat wird über dem Editor angezeigt');
        const shown = await page.locator('.cms-community-editor__prefix').textContent();
        check(!shown.includes('[quote=post:') && shown.includes('Zitierter Text'), 'Antwort: Markerzeile ist nicht sichtbar, Text schon', shown);
        await page.click('.se-wrapper-wysiwyg');
        await page.keyboard.type('Meine Antwort');
        posted.length = 0;
        await page.click('button[type="submit"]');
        await page.waitForLoadState('load');
        const body = posted[0] && posted[0].body.replace(/\r\n/g, '\n');
        check(body === '> [quote=post:5]\n> Zitierter Text\n\nMeine Antwort', 'Antwort: Zitat-Marker bleibt unverändert vor der Antwort', JSON.stringify(body));
        check(posted[0] && posted[0].quote_of_post_id === '5' && posted[0].seen_last_post_id === '9', 'Antwort: quote_of_post_id und seen_last_post_id bleiben erhalten', JSON.stringify(posted[0]));
        check(realErrors(errors).length === 0, 'Antwort: keine Konsolenfehler', realErrors(errors).join(' | '));
        await page.close();
    }

    // ── Bearbeiten: startet in Markdown, komplexe Quelle bleibt unangetastet ──
    {
        const errors = [];
        const page = await newPage(browser, 'edit.html', errors);
        await page.waitForSelector('.cms-community-editor__tabs');
        check(await page.locator('#cc-body').isVisible(), 'Bearbeiten: startet mit der Markdown-Quelle');
        check((await page.locator('#cc-body').inputValue()).includes('| a | b |'), 'Bearbeiten: Quelle unverändert (Tabelle)');
        await page.click('.cms-community-editor__tabs button[data-mode="visual"]');
        await page.waitForTimeout(500);
        check(await page.locator('#cc-body').isVisible(), 'Bearbeiten: Quelle mit Tabelle wechselt nicht in den visuellen Editor');
        check(await page.locator('#cc-status').isVisible() && (await page.locator('#cc-status').textContent()).includes('Markdown-Ansicht'), 'Bearbeiten: Hinweis auf die Markdown-Ansicht');
        check((await page.locator('#cc-body').inputValue()).includes('| a | b |'), 'Bearbeiten: Text nach dem Versuch unverändert');
        check(realErrors(errors).length === 0, 'Bearbeiten: keine Konsolenfehler', realErrors(errors).join(' | '));
        await page.close();
    }

    // ── Ausfall von SunEditor: Textfeld bleibt bedienbar ──
    {
        const errors = [];
        const page = await browser.newPage();
        await page.route('**/suneditor.min.js', (route) => route.abort());
        page.on('pageerror', (e) => errors.push(e.message));
        await page.goto(server.url + '/new.html');
        await page.waitForSelector('#cc-status:not([hidden])', { timeout: 15000 });
        check(await page.locator('#cc-body').isVisible() && (await page.locator('#cc-body').evaluate((el) => el.required)) === true, 'Ausfall: Markdown-Textfeld bleibt sichtbar und required');
        await page.fill('#cc-body', 'trotzdem');
        posted.length = 0;
        await page.fill('input[name="title"]', 'T');
        await page.click('button[type="submit"]');
        await page.waitForLoadState('load');
        check(posted.length === 1 && posted[0].body === 'trotzdem', 'Ausfall: Absenden funktioniert mit dem Textfeld', JSON.stringify(posted));
        await page.close();
    }

    await browser.close();
    server.close();
    console.log(results.join('\n'));
    console.log(`Prüfungen: ${checks} | Fehlgeschlagen: ${failures}`);
    process.exit(failures === 0 ? 0 : 1);
})().catch((error) => {
    console.error('Abbruch: ' + (error && error.stack ? error.stack : error));
    process.exit(2);
});
