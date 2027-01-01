/**
 * Browser-Test (Playwright/Chromium, ohne Datenbank) der Suite `admin-js` (Audit 4.3.6, AP-436-19):
 *
 *  - AJS-02  Link-Eigenschaften und Schnellleiste im Mitgliederprofil gestylt (Panel am Link, deckend, über dem Inhalt)
 *  - AJS-11  Kontrollkästchen der Linkbeziehung: Zielfläche bzw. Abstand mindestens 24 px (WCAG 2.5.8)
 *  - AJS-03  Hinweis „Beitrag als Anzeige kennzeichnen?“ bleibt nach dem Laden, wenn der sponsored-Link in einem HTML-Block steht
 *  - AJS-04  Mediathek-Auswahl: Fokusfalle, Escape, Fokus-Rückgabe an „Aus Mediathek wählen“
 *  - AJS-05  Enter auf „Aus Mediathek wählen“ in Bild, Galerie und Bild + Text öffnet die Auswahl, kein neuer Block
 *  - AJS-06  Dialog „Änderungen verwerfen?“: Fokus im Dialog, Tab bleibt im Dialog, Escape schließt, Fokus zurück
 *  - AJS-07  Import/Export: Fehler beim Ergebnisabruf (HTTP 500 mit HTML, success:false) zeigen eine Meldung und geben frei
 *  - AJS-01  Zeitleiste und Vorfallsanzeige: Handler aus Blockdaten (Laden und Block-Zwischenablage) laufen nicht
 *  - AJS-08  Link-Panel: host:port, E-Mail-Adresse, Text mit Leerzeichen
 *  - AJS-09  Link-Panel: `/\host` gilt wie auf dem Server als extern
 *  - AJS-10  ohne Debug-Schalter keine Konsolenmeldungen der Typen log/info auf der Editor-Seite
 *  - AJS-12  Taxonomie-Panel: Fehlermeldungen als Text, nicht als HTML
 *  - PERF-15 Zeitleiste und Vorfallsanzeige finden ihre Stylesheets und Vorschau-Skripte auch als .min-Skript
 *  - AJS-01  wirft normalize() eines Blocks, bleibt der Inhalt als Text-Absatz erhalten (Warnung in der Konsole)
 *  - AJS-09  Rückfall-Bereinigung im Link-Panel (ohne editor-init.js) gleich sanitizeEditableUrl()
 *  - PERF-15 Icon-Teilmenge: vollständige Datei nur bei Symbolen außerhalb der Teilmenge (Seitenleiste, später eingefügt)
 *  - 4.5.1   Mehrfachauswahl: „Alle auf dieser Seite“ mit Zwischenzustand, Zahl, Obergrenze, schmaler Bildschirm, ohne JavaScript
 *  - PERF-15 mit `--min` (oder CMS_TEST_MIN=1) laufen alle Prüfungen gegen die minifizierten Fassungen
 *
 * Aufruf aus dem Repository-Wurzelverzeichnis:
 *   node TESTS/admin-js/browser/run.js [--min] [Verzeichnis für Screenshots]
 * Playwright wird über NODE_PATH oder PLAYWRIGHT_MODULE (Pfad zum Paket) gefunden. Exit-Code 0 = alles grün.
 * Nicht Teil von `php TESTS/run-all.php` (braucht Node und Chromium); run.php der Suite prüft die Dateien statisch.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const harness = require('./harness-server.js');

function loadPlaywright() {
    const candidates = [process.env.PLAYWRIGHT_MODULE, 'playwright', '/opt/node-tools/node_modules/playwright'].filter(Boolean);
    for (const candidate of candidates) {
        try {
            return require(candidate);
        } catch (error) {
            // nächster Kandidat
        }
    }
    console.error('Playwright nicht gefunden (NODE_PATH oder PLAYWRIGHT_MODULE setzen).');
    process.exit(2);
}

const { chromium } = loadPlaywright();
const args = process.argv.slice(2);
const MIN = args.includes('--min') || process.env.CMS_TEST_MIN === '1';
const screens = (args.find((arg) => !arg.startsWith('--')) || '') ? path.resolve(args.find((arg) => !arg.startsWith('--'))) : '';
let failed = 0;
let passed = 0;

function check(condition, label) {
    if (condition) {
        passed++;
        console.log('  ok   ' + label);
    } else {
        failed++;
        console.log('  FAIL ' + label);
    }
}

async function shot(page, name) {
    if (screens) {
        fs.mkdirSync(screens, { recursive: true });
        await page.screenshot({ path: path.join(screens, name + (MIN ? '-min' : '') + '.png') });
    }
}

function query(params) {
    const search = new URLSearchParams(params);
    if (MIN) {
        search.set('min', '1');
    }
    return search.toString();
}

async function newPage(browser) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 1000 } });
    page.errors = [];
    page.consoleMessages = [];
    page.on('pageerror', (error) => page.errors.push(error.message));
    page.on('console', (message) => page.consoleMessages.push({ type: message.type(), text: message.text() }));
    return page;
}

async function openEditor(browser, base, params) {
    const page = await newPage(browser);
    await page.goto(base + '/editor?' + query(params || {}));
    await page.waitForSelector('#editorjs .codex-editor', { timeout: 20000 });
    await page.waitForSelector('#editorjs .ce-block', { timeout: 20000 });
    await page.waitForTimeout(300);
    return page;
}

async function savedBlocks(page) {
    await page.waitForTimeout(300);
    return page.evaluate(async () => {
        if (window.cmsContentEditor && typeof window.cmsContentEditor.syncAll === 'function') {
            await window.cmsContentEditor.syncAll();
        }
        try {
            return JSON.parse(document.getElementById('contentInput').value || '{}').blocks || [];
        } catch (error) {
            return [];
        }
    });
}

function doc(blocks) {
    return JSON.stringify({ time: 1, version: '2.31.7', blocks: blocks });
}

const XSS = (label) => '<img src="/xss-probe-' + label + '.png" onerror="window.__xss=(window.__xss||[]).concat(\'' + label + '\')">';

/** Panel über Strg+K für die Auswahl im ersten Absatz öffnen (neuer Link bzw. vorhandener Link). */
async function openPanelForSelection(page, holderSelector) {
    await page.evaluate((selector) => {
        const editable = document.querySelector(selector + ' .ce-paragraph, ' + selector + ' .cms-editorjs-paragraph');
        const link = editable.querySelector('a');
        const range = document.createRange();
        editable.focus();
        if (link) {
            range.setStart(link.firstChild, 1);
            range.collapse(true);
        } else {
            range.setStart(editable.firstChild, 0);
            range.setEnd(editable.firstChild, 5);
        }
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
    }, holderSelector);
    await page.waitForTimeout(150);
    await page.keyboard.press('Control+k');
    await page.waitForTimeout(200);
}

async function main() {
    const server = harness.create();
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const base = 'http://127.0.0.1:' + server.address().port;
    const browser = await chromium.launch({ args: ['--no-sandbox'] });
    let page;

    try {
        console.log('Basis ' + base + (MIN ? ' (minifizierte Fassungen)' : ''));

        // ── AJS-02 / AJS-11: Mitgliederprofil ─────────────────────────────────────────────────────────────────────────────
        console.log('\n== AJS-02/AJS-11: Link-Eigenschaften im Mitgliederprofil');
        page = await newPage(browser);
        await page.goto(base + '/member?' + query({ content: doc([{ type: 'paragraph', data: { text: 'Hallo Welt, hier steht mein Profiltext.' } }]) }));
        await page.waitForSelector('.editorjs-holder .ce-block', { timeout: 20000 });
        await page.waitForTimeout(300);
        const toolbar = await page.evaluate(() => {
            const bar = document.querySelector('.editorjs-toolbar');
            const button = bar ? bar.querySelector('button') : null;
            const style = bar ? getComputedStyle(bar) : null;
            const buttonStyle = button ? getComputedStyle(button) : null;
            return bar ? { display: style.display, buttonBg: buttonStyle.backgroundColor, buttonBorder: buttonStyle.borderTopStyle, wrapBorder: getComputedStyle(document.querySelector('.editorjs-wrap')).borderTopStyle } : null;
        });
        check(toolbar && toolbar.display === 'flex', 'Schnellleiste als Leiste gestaltet (display ' + (toolbar && toolbar.display) + ')');
        check(toolbar && toolbar.wrapBorder !== 'none', 'Editor-Rahmen gestaltet (border ' + (toolbar && toolbar.wrapBorder) + ')');
        await openPanelForSelection(page, '.editorjs-holder');
        const panel = await page.evaluate(() => {
            const node = document.querySelector('.cms-link-props');
            if (!node) {
                return null;
            }
            const style = getComputedStyle(node);
            const rect = node.getBoundingClientRect();
            const selection = window.getSelection();
            const anchor = selection.rangeCount > 0 ? selection.getRangeAt(0).getBoundingClientRect() : null;
            const editable = document.querySelector('.editorjs-holder .ce-paragraph, .editorjs-holder .cms-editorjs-paragraph').getBoundingClientRect();
            return {
                hidden: node.hidden,
                position: style.position,
                zIndex: Number(style.zIndex) || 0,
                bg: style.backgroundColor,
                top: rect.top + window.scrollY,
                editableBottom: editable.bottom + window.scrollY,
                anchorBottom: anchor ? anchor.bottom + window.scrollY : 0,
                docH: document.documentElement.scrollHeight
            };
        });
        check(panel && !panel.hidden, 'Strg+K öffnet das Panel im Mitgliederprofil');
        check(panel && panel.position === 'absolute', 'Panel ist absolut positioniert (position ' + (panel && panel.position) + ')');
        check(panel && panel.zIndex >= 1000, 'Panel liegt über dem Inhalt (z-index ' + (panel && panel.zIndex) + ')');
        check(panel && /^rgb\(255, 255, 255\)$|^rgba\(255, 255, 255, 1\)$/.test(panel.bg), 'Panel hat einen deckenden Hintergrund (' + (panel && panel.bg) + ')');
        check(panel && panel.top >= panel.anchorBottom - 2 && panel.top <= panel.editableBottom + 80, 'Panel steht unter dem Text, nicht am Seitenende (top ' + (panel && Math.round(panel.top)) + ', Text bis ' + (panel && Math.round(panel.editableBottom)) + ', Seite ' + (panel && panel.docH) + ')');
        await shot(page, 'member-link-panel');

        // AJS-11: Zielgröße der Kontrollkästchen (WCAG 2.5.8: 24 × 24 px oder 24 px Abstand der Mittelpunkte).
        const targets = await page.evaluate(() => Array.from(document.querySelectorAll('.cms-link-props__rel .cms-link-props__check')).map((row) => {
            const input = row.querySelector('input').getBoundingClientRect();
            const box = row.getBoundingClientRect();
            return { id: row.querySelector('input').id, rowHeight: box.height, w: input.width, h: input.height, cy: input.top + input.height / 2 };
        }));
        check(targets.length >= 3, 'Linkbeziehung: mindestens drei Kontrollkästchen sichtbar (' + targets.length + ')');
        const spacingOk = targets.every((t, i) => (t.w >= 24 && t.h >= 24) || i === 0 || Math.abs(t.cy - targets[i - 1].cy) >= 24);
        check(spacingOk, 'Kontrollkästchen: mindestens 24 px groß oder 24 px Abstand (' + targets.map((t) => Math.round(t.w) + '×' + Math.round(t.h) + '@' + Math.round(t.cy)).join(', ') + ')');
        check(targets.every((t) => t.rowHeight >= 24), 'jede Zeile der Linkbeziehung ist mindestens 24 px hoch (' + targets.map((t) => Math.round(t.rowHeight)).join(', ') + ')');
        check(page.errors.length === 0, 'Mitgliederprofil ohne JavaScript-Fehler' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
        check(page.consoleMessages.filter((m) => m.type === 'log' || m.type === 'info' || m.type === 'debug').length === 0, 'AJS-10: Mitgliederprofil ohne log/info-Ausgaben in der Konsole (' + page.consoleMessages.filter((m) => m.type === 'log' || m.type === 'info').map((m) => m.text.slice(0, 60)).join(' | ') + ')');
        await page.close();

        // ── AJS-03: Hinweis „Beitrag als Anzeige kennzeichnen?“ ────────────────────────────────────────────────────────────
        console.log('\n== AJS-03: Anzeige-Hinweis bei sponsored-Link im HTML-Block');
        const rawContent = doc([
            { id: 'r1', type: 'raw', data: { html: '<p>Partner: <a href="https://ex.example" rel="sponsored">Angebot</a></p>' } },
            { id: 'p1', type: 'paragraph', data: { text: 'Normaler Absatz ohne Link.' } }
        ]);
        page = await openEditor(browser, base, { content: rawContent });
        const hint = page.locator('[data-sponsored-link-hint]');
        await page.waitForTimeout(700);
        check(await hint.isVisible(), 'Hinweis bleibt nach dem Rendern des Editors sichtbar (raw-Block mit rel="sponsored")');
        await page.evaluate(() => { const box = document.getElementById('sponsoredEnabled'); box.closest('details').open = true; box.click(); });
        await page.waitForTimeout(100);
        check(await hint.isHidden(), 'nach dem Ankreuzen der Kennzeichnung ist der Hinweis weg');
        await page.evaluate(() => document.getElementById('sponsoredEnabled').click());
        await page.waitForTimeout(100);
        check(await hint.isVisible(), 'Kennzeichnung wieder entfernt: Hinweis erscheint wieder');
        await page.locator('.ce-rawtool__textarea').first().fill('<p>Partner: <a href="https://ex.example">Angebot</a></p>');
        await page.waitForTimeout(600);
        check(await hint.isHidden(), 'sponsored im HTML-Block entfernt: Hinweis verschwindet');
        await page.locator('.ce-rawtool__textarea').first().fill('<a rel="nofollow sponsored" href="https://ex.example">x</a>');
        await page.waitForTimeout(600);
        check(await hint.isVisible(), 'sponsored im HTML-Block ergänzt: Hinweis erscheint');
        check(page.errors.length === 0, 'keine JavaScript-Fehler' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
        await page.close();

        page = await openEditor(browser, base, { content: doc([{ id: 'p1', type: 'paragraph', data: { text: 'Kein Hinweis auf <a href="https://ex.example" rel="nofollow">Partner</a>.' } }]) });
        await page.waitForTimeout(600);
        check(await page.locator('[data-sponsored-link-hint]').isHidden(), 'ohne sponsored kein Hinweis (Gegenprobe)');
        await page.close();

        // ── AJS-04 / AJS-05: Mediathek-Auswahl ─────────────────────────────────────────────────────────────────────────────
        console.log('\n== AJS-04/AJS-05: Mediathek-Auswahl per Tastatur');
        const mediaContent = doc([
            { id: 'i1', type: 'image', data: { file: { url: '/uploads/demo-1.svg' }, caption: 'Bild' } },
            { id: 'g1', type: 'imageGallery', data: { images: [{ url: '/uploads/demo-2.svg' }], columns: 3 } },
            { id: 'm1', type: 'mediaText', data: { file: { url: '/uploads/demo-3.svg' }, text: '<p>Text</p>' } },
            { id: 'p1', type: 'paragraph', data: { text: 'Absatz' } }
        ]);
        page = await openEditor(browser, base, { content: mediaContent });
        const blockCount = () => page.evaluate(() => document.querySelectorAll('#editorjs .ce-block').length);
        const pickerOpen = () => page.evaluate(() => !!document.querySelector('.cms-editorjs-media-picker'));
        const toolSelectors = [['Bild', '.cms-editorjs-tool--image'], ['Galerie', '.cms-editorjs-tool--gallery'], ['Bild + Text', '.cms-editorjs-tool--media-text']];
        for (const [label, selector] of toolSelectors) {
            const before = await blockCount();
            const button = page.locator(selector + ' button', { hasText: 'Aus Mediathek wählen' }).first();
            // Wie mit der Tastatur: Klick in den Block (aktueller Block in Editor.js), dann Fokus auf den Knopf.
            await button.evaluate((node) => node.scrollIntoView({ block: 'center' }));
            await page.locator(selector).first().click({ position: { x: 4, y: 4 } });
            await button.evaluate((node) => node.focus());
            await page.keyboard.press('Enter');
            await page.waitForTimeout(400);
            const open = await pickerOpen();
            const after = await blockCount();
            check(open && after === before, label + ': Enter auf „Aus Mediathek wählen“ öffnet die Auswahl, Blockzahl bleibt ' + before + ' (jetzt ' + after + ', offen ' + open + ')');
            if (!open) {
                continue;
            }
            await page.waitForSelector('.cms-editorjs-media-picker__item', { timeout: 5000 });
            let inside = true;
            const trail = [];
            for (let i = 0; i < 10; i++) {
                await page.keyboard.press('Tab');
                const state = await page.evaluate(() => ({ inside: !!(document.activeElement && document.activeElement.closest('.cms-editorjs-media-picker__dialog')), name: (document.activeElement && (document.activeElement.className || document.activeElement.tagName)) || '' }));
                inside = inside && state.inside;
                trail.push((state.inside ? 'IN:' : 'OUT:') + String(state.name).slice(0, 30));
            }
            for (let i = 0; i < 4; i++) {
                await page.keyboard.press('Shift+Tab');
                inside = inside && await page.evaluate(() => !!(document.activeElement && document.activeElement.closest('.cms-editorjs-media-picker__dialog')));
            }
            check(inside, label + ': Tab und Shift+Tab bleiben im Dialog (' + trail.slice(0, 5).join(', ') + ' …)');
            await page.keyboard.press('Escape');
            await page.waitForTimeout(150);
            const back = await page.evaluate((sel) => {
                const active = document.activeElement;
                return { open: !!document.querySelector('.cms-editorjs-media-picker'), onTrigger: !!(active && active.tagName === 'BUTTON' && /Aus Mediathek wählen/.test(active.textContent) && active.closest(sel)) };
            }, selector);
            check(!back.open && back.onTrigger, label + ': Escape schließt, Fokus wieder auf „Aus Mediathek wählen“');
            check(await blockCount() === before, label + ': Escape legt keinen Block an und löscht keinen');
        }
        // Schließen-Knopf und Ladefehler: Fokus bleibt im Dialog bzw. geht zurück.
        await page.route('**/api/media?action=list_images*', (route) => route.fulfill({ status: 500, contentType: 'text/html', body: '<html>Fehler</html>' }));
        const imageButton = page.locator('.cms-editorjs-tool--image button', { hasText: 'Aus Mediathek wählen' }).first();
        await imageButton.evaluate((node) => node.focus());
        await page.keyboard.press('Enter');
        await page.waitForTimeout(500);
        check(await page.evaluate(() => !!(document.activeElement && document.activeElement.closest('.cms-editorjs-media-picker__dialog'))), 'Ladefehler der Mediathek: Fokus liegt im Dialog, nicht dahinter');
        await page.keyboard.press('Enter');
        await page.waitForTimeout(150);
        check(await page.evaluate(() => !document.querySelector('.cms-editorjs-media-picker') && /Aus Mediathek wählen/.test(document.activeElement.textContent || '')), '„Schließen“ gibt den Fokus an den Auslöser zurück');
        await page.unroute('**/api/media?action=list_images*');
        check(page.errors.length === 0, 'keine JavaScript-Fehler' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
        await page.close();

        // ── AJS-06: Dialog „Änderungen verwerfen?“ ────────────────────────────────────────────────────────────────────────
        console.log('\n== AJS-06: Dialog „Änderungen verwerfen?“');
        page = await openEditor(browser, base, { content: doc([{ id: 'p1', type: 'paragraph', data: { text: 'Text' } }]) });
        await page.fill('#title', 'Geänderter Titel');
        await page.focus('#postBackToList');
        await page.keyboard.press('Enter');
        await page.waitForTimeout(200);
        const dialogState = () => page.evaluate(() => {
            const modal = document.querySelector('.cms-unsaved-modal');
            const active = document.activeElement;
            const open = !!modal && (modal.open === true || modal.classList.contains('is-open'));
            return { open: open, inside: !!(modal && active && modal.contains(active)), active: active ? (active.id || active.getAttribute('data-role') || active.tagName) : '' };
        });
        let state = await dialogState();
        check(state.open && state.inside, 'Dialog offen, Fokus im Dialog (' + state.active + ')');
        check(state.active === 'cancel', 'Fokus startet auf „Abbrechen“ (' + state.active + ')');
        let stays = true;
        const tabTrail = [];
        for (let i = 0; i < 5; i++) {
            await page.keyboard.press(i % 2 ? 'Shift+Tab' : 'Tab');
            state = await dialogState();
            stays = stays && state.inside;
            tabTrail.push(state.active);
        }
        check(stays, 'Tab und Shift+Tab bleiben im Dialog (' + tabTrail.join(', ') + ')');
        await page.keyboard.press('Escape');
        await page.waitForTimeout(150);
        state = await dialogState();
        check(!state.open && state.active === 'postBackToList', 'Escape schließt, Fokus zurück auf „Zurück zur Liste“ (' + state.active + ')');
        check(page.url().indexOf('/editor') !== -1, 'Escape verlässt die Seite nicht');
        await page.keyboard.press('Enter');
        await page.waitForTimeout(150);
        if (await page.locator('.cms-unsaved-modal [data-role="cancel"]').isVisible()) {
            await page.click('.cms-unsaved-modal [data-role="cancel"]');
        }
        await page.waitForTimeout(150);
        state = await dialogState();
        check(!state.open && state.active === 'postBackToList', '„Abbrechen“ schließt, Fokus zurück auf „Zurück zur Liste“');
        await page.keyboard.press('Enter');
        await page.waitForTimeout(150);
        if (await page.locator('.cms-unsaved-modal [data-role="discard"]').isVisible()) {
            await Promise.all([page.waitForURL(/\/back$/, { timeout: 5000 }).catch(() => null), page.click('.cms-unsaved-modal [data-role="discard"]')]);
        }
        check(/\/back$/.test(page.url()), '„Verwerfen“ verlässt die Seite');
        await page.close();

        // ── AJS-07: Import/Export ─────────────────────────────────────────────────────────────────────────────────────────
        console.log('\n== AJS-07: Import/Export – Fehler beim Ergebnisabruf');
        const exchangeCase = async (label, fulfill) => {
            const p = await newPage(browser);
            await p.route('**/exchange-api', async (route) => {
                const body = route.request().postData() || '';
                if (/name="action"\r\n\r\nresult/.test(body)) {
                    return route.fulfill(fulfill);
                }
                return route.continue();
            });
            await p.goto(base + '/exchange?' + query({}));
            await p.click('[data-exchange-export-start]');
            await p.waitForTimeout(500);
            const exportState = await p.evaluate(() => ({ disabled: document.querySelector('[data-exchange-export-start]').disabled, toasts: window.__toasts.slice() }));
            await p.evaluate(() => { window.__toasts = []; });
            await p.click('[data-exchange-import-start]');
            await p.waitForTimeout(500);
            const importState = await p.evaluate(() => ({ disabled: document.querySelector('[data-exchange-import-start]').disabled, toasts: window.__toasts.slice() }));
            check(!exportState.disabled, label + ': Export-Knopf ist wieder aktiv');
            check(exportState.toasts.some((t) => t[0] === 'danger'), label + ': Export zeigt eine Fehlermeldung (' + JSON.stringify(exportState.toasts) + ')');
            check(!importState.disabled, label + ': Import-Knopf ist wieder aktiv');
            check(importState.toasts.some((t) => t[0] === 'danger'), label + ': Import zeigt eine Fehlermeldung (' + JSON.stringify(importState.toasts) + ')');
            check(p.errors.length === 0, label + ': keine unbehandelte Ablehnung/kein Seitenfehler' + (p.errors.length ? ': ' + p.errors.join(' | ') : ''));
            await p.close();
            return [exportState, importState];
        };
        await exchangeCase('HTTP 500 mit HTML (abgelaufene Sitzung)', { status: 500, contentType: 'text/html', body: '<!doctype html><title>Anmeldung</title><p>Bitte anmelden</p>' });
        const failure = await exchangeCase('success:false', { status: 200, contentType: 'application/json', body: JSON.stringify({ success: false, error: 'Auftrag abgelaufen.' }) });
        check(failure[0].toasts.some((t) => t[1] === 'Auftrag abgelaufen.') && failure[1].toasts.some((t) => t[1] === 'Auftrag abgelaufen.'), 'success:false: die Meldung des Servers wird angezeigt');
        await exchangeCase('Netzfehler', { status: 200, contentType: 'application/json', body: '{"success":tr' });

        // ── AJS-01: Zeitleiste und Vorfallsanzeige ─────────────────────────────────────────────────────────────────────────
        console.log('\n== AJS-01: Blockdaten von Zeitleiste und Vorfallsanzeige');
        const xssContent = doc([
            { id: 't1', type: 'timeline', data: { title: 'Geschichte', items: [{ year: '2020', title: 'Start', text: '<b>fett</b> ' + XSS('timeline-load') }] } },
            { id: 'v1', type: 'incidents', data: { title: 'Störungen', items: [{ title: 'Ausfall', start: '2026-12-13T08:30', impact: '<i>kursiv</i>' + XSS('incident-impact'), workaround: XSS('incident-workaround'), causeVendor: XSS('incident-cause'), updates: [{ time: '2026-12-13T09:00', status: 'identified', text: 'Ursache ' + XSS('incident-update') }] }] } },
            { id: 'p1', type: 'paragraph', data: { text: 'Absatz' } }
        ]);
        page = await openEditor(browser, base, { content: xssContent });
        await page.waitForTimeout(1200);
        let xss = await page.evaluate(() => window.__xss || []);
        check(xss.length === 0, 'Laden: keine Handler aus Blockdaten ausgeführt (' + JSON.stringify(xss) + ')');
        let blocks = await savedBlocks(page);
        let json = JSON.stringify(blocks.filter((b) => b.type === 'timeline' || b.type === 'incidents'));
        check(blocks.some((b) => b.type === 'timeline') && blocks.some((b) => b.type === 'incidents'), 'Zeitleiste und Vorfallsanzeige gespeichert');
        check(!/onerror|<img/i.test(json), 'gespeichertes JSON ohne Bild und on*-Attribut');
        check(/<b>fett<\/b>/.test(json) && /<i>kursiv<\/i>/.test(json), 'Inline-Formatierung bleibt erhalten');
        // Block-Zwischenablage einer fremden Seite
        await page.locator('#editorjs .ce-paragraph, #editorjs .cms-editorjs-paragraph').last().click();
        const clip = 'CMS_EDITORJS_BLOCKS_V1:' + JSON.stringify({ format: '365cms-editorjs-blocks', version: 1, blocks: [
            { type: 'timeline', data: { items: [{ year: '2021', title: 'Paste', text: XSS('timeline-paste') }] } },
            { type: 'incidents', data: { items: [{ title: 'Paste', impact: XSS('incident-paste'), updates: [{ time: '2026-12-13T09:00', text: XSS('incident-paste-update') }] }] } }
        ] });
        await page.evaluate((text) => {
            const data = new DataTransfer();
            data.setData('text/plain', text);
            document.activeElement.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
        }, clip);
        await page.waitForTimeout(1500);
        xss = await page.evaluate(() => window.__xss || []);
        blocks = await savedBlocks(page);
        check(blocks.filter((b) => b.type === 'timeline').length === 2 && blocks.filter((b) => b.type === 'incidents').length === 2, 'Block-Zwischenablage fügt Zeitleiste und Vorfallsanzeige ein (' + blocks.map((b) => b.type).join(',') + ')');
        check(xss.length === 0, 'Einfügen: keine Handler ausgeführt (' + JSON.stringify(xss) + ')');
        json = JSON.stringify(blocks);
        check(!/onerror/i.test(json), 'gespeichertes JSON nach dem Einfügen ohne on*-Attribut');
        check(await page.evaluate(() => document.querySelectorAll('#editorjs img[onerror]').length === 0), 'kein <img onerror> im Editor-DOM');
        check(page.errors.length === 0, 'keine JavaScript-Fehler' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
        // isEmptyHtml parst inert: Normalisierung direkt aufrufen.
        const inert = await page.evaluate(() => {
            window.__xss = [];
            const tool = window.CMS_EDITORJS_BLOCKS.find((b) => b.name === 'timeline');
            const normalize = tool && (tool.normalize || (tool.definition && tool.definition.normalize));
            const result = normalize ? normalize({ items: [{ year: '2022', text: '<img src="/x.png" onerror="window.__xss.push(1)">' }] }) : null;
            return { hasNormalize: typeof normalize === 'function', text: result ? result.items[0].text : null };
        });
        await page.waitForTimeout(400);
        check(inert.hasNormalize && inert.text === '', 'Zeitleiste meldet normalize() an, das HTML-Felder bereinigt (Ergebnis ' + JSON.stringify(inert.text) + ')');
        check((await page.evaluate(() => window.__xss.length)) === 0, 'Bereinigung parst inert (kein Handler)');
        await page.close();

        // ── AJS-08 / AJS-09: Adressen im Link-Panel ────────────────────────────────────────────────────────────────────────
        console.log('\n== AJS-08/AJS-09: Adressen im Link-Panel');
        page = await openEditor(browser, base, { content: doc([{ id: 'p1', type: 'paragraph', data: { text: 'Linktext für das Panel und weiterer Text.' } }]) });
        const cases = [
            ['example.com:8080/x', 'https://example.com:8080/x', 'external'],
            ['localhost:3000', 'https://localhost:3000', 'internal-or-external'],
            ['user@example.com', 'mailto:user@example.com', 'mail'],
            ['foo bar', null, ''],
            ['seite', null, ''],
            ['/kontakt', '/kontakt', 'internal'],
            ['./a', './a', 'internal'],
            ['?seite=2', '?seite=2', 'internal'],
            ['#abschnitt', '#abschnitt', 'anchor'],
            ['example.com/seite', 'https://example.com/seite', 'external'],
            ['https://example.com/a b', null, ''],
            ['mailto:team@example.com', 'mailto:team@example.com', 'mail'],
            ['/\\evil.example/x', '//evil.example/x', 'external']
        ];
        for (const [input, expected, scope] of cases) {
            await openPanelForSelection(page, '#editorjs');
            const url = page.locator('.cms-link-props:not([hidden]) .cms-link-props__url');
            await url.fill(input);
            await page.waitForTimeout(80);
            const result = await page.evaluate(() => {
                const panelNode = document.querySelector('.cms-link-props:not([hidden])');
                return {
                    invalid: panelNode.querySelector('.cms-link-props__url').getAttribute('aria-invalid') === 'true',
                    scope: panelNode.querySelector('.cms-link-props__scope').getAttribute('data-scope')
                };
            });
            if (expected === null) {
                check(result.invalid, '„' + input + '“ wird abgelehnt');
                await page.keyboard.press('Escape');
                continue;
            }
            check(!result.invalid, '„' + input + '“ ist gültig');
            if (result.invalid) {
                await page.keyboard.press('Escape');
                continue;
            }
            if (scope !== 'internal-or-external') {
                check(result.scope === scope, '„' + input + '“ wird als ' + scope + ' angezeigt (' + result.scope + ')');
            }
            await page.click('.cms-link-props:not([hidden]) .cms-link-props__apply');
            await page.waitForTimeout(150);
            const href = await page.evaluate(() => {
                const link = document.querySelector('#editorjs .ce-paragraph a, #editorjs .cms-editorjs-paragraph a');
                return link ? link.getAttribute('href') : null;
            });
            check(href === expected, '„' + input + '“ wird zu „' + expected + '“ (' + href + ')');
            await page.evaluate(() => {
                const link = document.querySelector('#editorjs .ce-paragraph a, #editorjs .cms-editorjs-paragraph a');
                if (link) {
                    link.replaceWith(document.createTextNode(link.textContent));
                }
            });
        }
        const scopes = await page.evaluate(() => {
            const api = window.CmsEditorLinkProperties;
            return ['/\\evil.example', '/\t/evil.example', '\\\\evil.example', '/ \\evil.example', '/intern', '//' + location.host + '/x'].map((v) => api.linkScope(v));
        });
        check(scopes[0] === 'external' && scopes[1] === 'external' && scopes[2] === 'external', 'linkScope: `/\\host`, `/<Tab>/host` und `\\\\host` gelten als extern (' + scopes.slice(0, 3).join(', ') + ')');
        check(scopes[4] === 'internal' && scopes[5] === 'internal', 'linkScope: interne Pfade und der eigene Host bleiben intern (' + scopes.slice(4).join(', ') + ')');
        // Rückfall ohne editor-init.js (window.CmsEditorLinkRel fehlt): dieselben Regeln wie sanitizeEditableUrl().
        const parity = await page.evaluate(() => {
            const api = window.CmsEditorLinkProperties;
            const inputs = ['/\t/evil.example', '\t//evil.example', '/\\evil.example', '\\\\evil.example', ' /intern ', '/in\tt', 'https://example.com/a\tb',
                'javascript:alert(1)', 'java\tscript:alert(1)', 'mailto:a@example.com', 'tel:+49', '#anker', '?seite=2', 'data:text/html,x', '/x"y'];
            const shared = inputs.map((v) => window.CmsEditorLinkRel.sanitizeUrl(v));
            const viaApi = inputs.map((v) => (typeof api.sanitizeUrl === 'function' ? api.sanitizeUrl(v) : '(fehlt)'));
            const saved = window.CmsEditorLinkRel;
            window.CmsEditorLinkRel = undefined;
            let fallback;
            try {
                fallback = inputs.map((v) => (typeof api.sanitizeUrl === 'function' ? api.sanitizeUrl(v) : '(fehlt)'));
            } finally {
                window.CmsEditorLinkRel = saved;
            }
            return { inputs, shared, viaApi, fallback };
        });
        check(JSON.stringify(parity.viaApi) === JSON.stringify(parity.shared), 'CmsEditorLinkProperties.sanitizeUrl() nutzt die Regel aus editor-init.js');
        check(parity.fallback[0] === '//evil.example', 'Rückfall-Bereinigung: `/<Tab>/host` wird zu `//host` (' + JSON.stringify(parity.fallback[0]) + ')');
        const differing = parity.inputs.filter((v, i) => parity.fallback[i] !== parity.shared[i]).map((v, i) => JSON.stringify(v));
        check(differing.length === 0, 'Rückfall-Bereinigung und sanitizeEditableUrl() liefern für alle Proben dasselbe' + (differing.length ? ' (abweichend: ' + differing.join(', ') + ')' : ''));
        check(page.errors.length === 0, 'keine JavaScript-Fehler' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
        await page.close();

        // ── AJS-10: Konsolenausgaben ───────────────────────────────────────────────────────────────────────────────────────
        console.log('\n== AJS-10: Konsolenausgaben des Editors');
        page = await openEditor(browser, base, { content: doc([{ id: 'p1', type: 'paragraph', data: { text: 'Text' } }]) });
        await page.waitForTimeout(800);
        const quiet = page.consoleMessages.filter((m) => m.type === 'log' || m.type === 'info' || m.type === 'debug');
        check(quiet.length === 0, 'ohne Debug-Schalter keine log/info-Meldungen (' + quiet.length + ': ' + quiet.slice(0, 3).map((m) => m.text.slice(0, 50)).join(' | ') + ')');
        await page.close();
        page = await openEditor(browser, base, { content: doc([{ id: 'p1', type: 'paragraph', data: { text: 'Text' } }]), debug: '1' });
        await page.waitForTimeout(800);
        const loud = page.consoleMessages.filter((m) => m.type === 'log' || m.type === 'info');
        check(loud.length > 0, 'mit data-cms-debug (CMS_DEBUG) erscheinen die Meldungen weiterhin (' + loud.length + ')');
        await page.close();

        // ── AJS-12: Taxonomie-Panel ────────────────────────────────────────────────────────────────────────────────────────
        console.log('\n== AJS-12: Fehlermeldungen im Taxonomie-Panel');
        const payload = '<img src="/tax-probe.png" onerror="window.__taxXss=1">Slug „<b>x</b>“ ist vergeben';
        page = await newPage(browser);
        await page.goto(base + '/taxonomy?' + query({ details: payload }));
        await page.waitForTimeout(400);
        let taxonomy = await page.evaluate(() => {
            const node = document.querySelector('[data-taxonomy-form-error]');
            return { text: node.textContent, images: node.querySelectorAll('img, b').length, breaks: node.querySelectorAll('br').length, xss: window.__taxXss === 1, visible: !node.classList.contains('d-none') };
        });
        check(taxonomy.visible && taxonomy.text.indexOf('<img src="/tax-probe.png"') !== -1, 'Startzustand: Detailzeile erscheint als Text');
        check(taxonomy.images === 0 && !taxonomy.xss, 'Startzustand: kein HTML aus den Details, kein Handler');
        check(taxonomy.breaks === 1 && taxonomy.text.indexOf('Speichern fehlgeschlagen.') === 0, 'Startzustand: Meldung und Detail in getrennten Zeilen');
        await page.evaluate((value) => { document.querySelector('input[name="details"]').value = value; }, payload.replace('tax-probe', 'tax-probe-2'));
        await page.click('[data-taxonomy-submit]');
        await page.waitForTimeout(600);
        taxonomy = await page.evaluate(() => {
            const node = document.querySelector('[data-taxonomy-form-error]');
            return { text: node.textContent, images: node.querySelectorAll('img, b').length, xss: window.__taxXss === 1 };
        });
        check(taxonomy.text.indexOf('tax-probe-2') !== -1 && taxonomy.images === 0 && !taxonomy.xss, 'nach dem Speichern: Details aus der Antwort als Text, kein Handler');
        await page.close();

        // ── PERF-15: Asset-Basis der Block-Skripte (auch als .min) ─────────────────────────────────────────────────────────
        console.log('\n== PERF-15: Zeitleiste und Vorfallsanzeige laden ihre Stylesheets und Vorschau-Skripte');
        page = await newPage(browser);
        const failedResponses = [];
        const blockAssets = [];
        page.on('response', (response) => {
            if (response.status() >= 400) {
                failedResponses.push(response.status() + ' ' + response.url());
            }
        });
        page.on('requestfailed', (request) => failedResponses.push('abgebrochen ' + request.url()));
        await page.goto(base + '/editor?' + query({ content: doc([
            { id: 't1', type: 'timeline', data: { title: 'Geschichte', items: [{ year: '2020', title: 'Start', text: 'Text' }] } },
            { id: 'v1', type: 'incidents', data: { title: 'Störungen', items: [{ title: 'Ausfall', start: '2026-12-13T08:30' }] } }
        ]) }));
        await page.waitForSelector('#editorjs .cms-tl-editor__preview-toggle', { timeout: 20000 });
        await page.waitForSelector('#editorjs .cms-inc-editor__preview-toggle', { timeout: 20000 });
        // „Vorschau anzeigen“ lädt die Frontend-Stylesheets und -Skripte der Blöcke nach.
        await page.click('#editorjs .cms-tl-editor__preview-toggle');
        await page.click('#editorjs .cms-inc-editor__preview-toggle');
        await page.waitForTimeout(1500);
        Object.assign(blockAssets, await page.evaluate(() => {
            const href = (selector) => { const node = document.querySelector(selector); return node ? new URL(node.getAttribute('href') || node.getAttribute('src'), location.href).pathname : null; };
            const scripts = Array.from(document.querySelectorAll('script[src*="editor-blocks/"]')).map((node) => new URL(node.src).pathname);
            return {
                scripts: scripts,
                timelineEditor: href('link[data-cms-timeline-editor-styles]'),
                timelinePreviewCss: href('link[data-cms-timeline-styles]'),
                timelinePreviewJs: href('script[data-cms-timeline-script]'),
                incidentsEditor: href('link[data-cms-incidents-editor-styles]'),
                incidentsPreviewCss: href('link[data-cms-incidents-styles]'),
                incidentsPreviewJs: href('script[data-cms-incidents-script]')
            };
        }));
        if (MIN) {
            check(blockAssets.scripts.includes('/assets/js/editor-blocks/timeline-block.min.js') && blockAssets.scripts.includes('/assets/js/editor-blocks/incident-block.min.js'), 'Block-Skripte als .min geladen (' + blockAssets.scripts.join(', ') + ')');
        }
        check(blockAssets.timelineEditor === '/assets/css/timeline-editor.css', 'Zeitleiste: Editor-Stylesheet /assets/css/timeline-editor.css (' + blockAssets.timelineEditor + ')');
        check(blockAssets.incidentsEditor === '/assets/css/incidents-editor.css', 'Vorfallsanzeige: Editor-Stylesheet /assets/css/incidents-editor.css (' + blockAssets.incidentsEditor + ')');
        check(blockAssets.timelinePreviewCss === '/assets/css/timeline.css' && blockAssets.timelinePreviewJs === '/assets/js/timeline.js', 'Zeitleiste: Vorschau lädt css/timeline.css und js/timeline.js (' + blockAssets.timelinePreviewCss + ', ' + blockAssets.timelinePreviewJs + ')');
        check(blockAssets.incidentsPreviewCss === '/assets/css/incidents.css' && blockAssets.incidentsPreviewJs === '/assets/js/incidents.js', 'Vorfallsanzeige: Vorschau lädt css/incidents.css und js/incidents.js (' + blockAssets.incidentsPreviewCss + ', ' + blockAssets.incidentsPreviewJs + ')');
        check(failedResponses.length === 0, 'keine Antwort mit Status >= 400 und kein abgebrochener Abruf' + (failedResponses.length ? ': ' + failedResponses.join(' | ') : ''));
        await page.close();

        // ── AJS-01: gescheiterte Normalisierung eines Blocks ───────────────────────────────────────────────────────────────
        console.log('\n== AJS-01: normalize() eines Blocks wirft – Inhalt bleibt sichtbar, Warnung in der Konsole');
        page = await newPage(browser);
        await page.addInitScript(() => {
            // Vor den Block-Skripten: normalize() der Zeitleiste wirft (wie ein fehlerhaftes Plugin).
            const blocks = [];
            const push = Array.prototype.push;
            blocks.push = function () {
                Array.prototype.forEach.call(arguments, (entry) => {
                    if (entry && entry.name === 'timeline') {
                        entry.normalize = () => { throw new Error('normalize-probe'); };
                    }
                });
                return push.apply(this, arguments);
            };
            window.CMS_EDITORJS_BLOCKS = blocks;
        });
        await page.goto(base + '/editor?' + query({ content: doc([
            { id: 't1', type: 'timeline', data: { title: 'Geschichte <img src="/broken-probe.png" onerror="window.__brokenXss=1">', items: [{ year: '2020', title: 'Gründung', text: '<b>Erster</b> Eintrag' }] } },
            { id: 'p1', type: 'paragraph', data: { text: 'Absatz' } }
        ]) }));
        await page.waitForSelector('#editorjs .ce-block', { timeout: 20000 });
        await page.waitForTimeout(1200);
        blocks = await savedBlocks(page);
        const broken = blocks[0] || {};
        const brokenText = broken.data && typeof broken.data.text === 'string' ? broken.data.text : '';
        check(broken.type === 'paragraph' && /Geschichte/.test(brokenText) && /Gründung/.test(brokenText) && /Erster Eintrag/.test(brokenText), 'Inhalt des Blocks bleibt als Text-Absatz erhalten (' + broken.type + ': ' + JSON.stringify(brokenText) + ')');
        check(!/<img|<b>|onerror/i.test(brokenText) && (await page.evaluate(() => window.__brokenXss !== 1)), 'übernommener Text ohne HTML, kein Handler');
        const warnings = page.consoleMessages.filter((m) => m.type === 'warning' && /timeline/.test(m.text) && /Normalisierung/.test(m.text));
        check(warnings.length > 0, 'Warnung mit Blocktyp in der Konsole (' + warnings.map((m) => m.text.slice(0, 90)).join(' | ') + ')');
        check(page.errors.length === 0, 'keine JavaScript-Fehler' + (page.errors.length ? ': ' + page.errors.join(' | ') : ''));
        await page.close();

        // ── PERF-15: Teilmenge der Icon-Klassen ────────────────────────────────────────────────────────────────────────────
        console.log('\n== PERF-15: Icon-Teilmenge im Admin-Kopf, vollständige Datei nur bei Bedarf');
        const OUTSIDE = 'mood-crazy-happy';
        const iconPage = async (options) => {
            const p = await newPage(browser);
            p.iconRequests = [];
            p.failed = [];
            p.on('request', (request) => { if (/tabler-icons\/tabler-icons\.(?:admin|min)\.css/.test(request.url())) { p.iconRequests.push(new URL(request.url()).pathname); } });
            p.on('response', (response) => { if (response.status() >= 400) { p.failed.push(response.status() + ' ' + response.url()); } });
            await p.goto(base + '/icons?' + query({ options: JSON.stringify(options) }));
            await p.waitForLoadState('load');
            await p.waitForTimeout(500);
            return p;
        };
        const glyphs = (p, selector) => p.evaluate((sel) => Array.from(document.querySelectorAll(sel)).map((node) => {
            const content = getComputedStyle(node, '::before').content;
            return content && content !== 'none' && content !== 'normal';
        }), selector);
        const subsetText = await (await fetch(base + '/assets/tabler-icons/tabler-icons.admin.css')).text();
        const fullText = await (await fetch(base + '/assets/tabler-icons/tabler-icons.min.css')).text();
        check(subsetText.length > 0 && subsetText.length * 4 < fullText.length, 'Teilmenge deutlich kleiner als die vollständige Datei (' + subsetText.length + ' statt ' + fullText.length + ' Byte)');
        check(!subsetText.includes('.ti-' + OUTSIDE + ':before') && fullText.includes('.ti-' + OUTSIDE + ':before'), 'Probe-Symbol „' + OUTSIDE + '“ liegt nur in der vollständigen Datei');

        page = await iconPage({ nav: ['dashboard', 'puzzle', 'settings', 'chevron-down'] });
        let iconState = await page.evaluate(() => ({ full: document.querySelectorAll('link[data-cms-icons-full-loaded]').length }));
        check(page.iconRequests.length === 1 && page.iconRequests[0] === '/assets/tabler-icons/tabler-icons.admin.css', 'nur Symbole der Teilmenge: nur tabler-icons.admin.css geladen (' + page.iconRequests.join(', ') + ')');
        check(iconState.full === 0, 'keine vollständige Datei nachgeladen');
        check((await glyphs(page, '#nav .ti')).every(Boolean), 'alle Symbole der Seitenleiste haben eine Glyphe');
        // Später eingefügtes Symbol außerhalb der Teilmenge (z. B. von einem Plugin-Skript)
        await page.evaluate((name) => { const i = document.createElement('i'); i.className = 'ti ti-' + name; i.id = 'late'; document.getElementById('dynamic').appendChild(i); }, OUTSIDE);
        await page.waitForTimeout(800);
        iconState = await page.evaluate(() => ({ full: document.querySelectorAll('link[data-cms-icons-full-loaded]').length }));
        check(iconState.full === 1 && page.iconRequests.includes('/assets/tabler-icons/tabler-icons.min.css'), 'eingefügtes Symbol außerhalb der Teilmenge: vollständige Datei einmal nachgeladen');
        check((await glyphs(page, '#late'))[0] === true, 'eingefügtes Symbol hat danach eine Glyphe');
        check(page.errors.length === 0 && page.failed.length === 0, 'keine Fehler und keine Antwort >= 400' + (page.errors.concat(page.failed).length ? ': ' + page.errors.concat(page.failed).join(' | ') : ''));
        await page.close();

        // Klassenwechsel an einem vorhandenen Symbol
        page = await iconPage({ nav: ['dashboard'] });
        await page.evaluate((name) => { document.querySelector('#nav .ti').className = 'ti ti-' + name; }, OUTSIDE);
        await page.waitForTimeout(800);
        check((await page.evaluate(() => document.querySelectorAll('link[data-cms-icons-full-loaded]').length)) === 1 && (await glyphs(page, '#nav .ti'))[0] === true, 'Klassenwechsel auf ein Symbol außerhalb der Teilmenge lädt die vollständige Datei');
        await page.close();

        // Seitenleiste mit einem Symbol außerhalb der Teilmenge (Plugin-Menü, im Menü-Editor gewählt): Server gibt den Link vor dem Symbol aus
        page = await iconPage({ nav: ['dashboard', OUTSIDE, 'brand-github'] });
        iconState = await page.evaluate(() => {
            const link = document.querySelector('link[data-cms-icons-full-loaded]');
            const icon = document.querySelectorAll('#nav .ti')[1];
            return { full: document.querySelectorAll('link[data-cms-icons-full-loaded]').length, before: !!(link && icon && (link.compareDocumentPosition(icon) & Node.DOCUMENT_POSITION_FOLLOWING)) };
        });
        check(iconState.full === 1 && iconState.before, 'Seitenleiste: ein <link> auf die vollständige Datei vor dem ersten Symbol außerhalb der Teilmenge (' + JSON.stringify(iconState) + ')');
        check((await glyphs(page, '#nav .ti')).every(Boolean), 'Seitenleiste: alle Symbole mit Glyphe');
        check(page.iconRequests.filter((u) => /tabler-icons\.min\.css$/.test(u)).length === 1, 'vollständige Datei nur einmal abgerufen');
        await page.close();

        // ── 4.5.1: Mehrfachauswahl ────────────────────────────────────────────────────────────────────────────────────────
        console.log('\n== 4.5.1: Mehrfachauswahl in Listen');
        page = await newPage(browser);
        await page.goto(base + '/bulk?' + query({}));
        const bulkState = (p) => p.evaluate(() => {
            const shown = (node) => !!node && node.getClientRects().length > 0;
            const head = document.querySelector('th input[data-bulk-all]');
            const bar = document.querySelector('form input[data-bulk-all]');
            return {
                head: shown(head), bar: shown(bar), all: head.checked, mixed: head.indeterminate, barMixed: !!bar && bar.indeterminate,
                checked: Array.from(document.querySelectorAll('td input:checked')).map((box) => box.value).join(','),
                count: document.querySelector('[data-bulk-count]').textContent, disabled: document.querySelector('form button').disabled,
                wide: document.documentElement.scrollWidth <= window.innerWidth
            };
        });
        let bulk = await bulkState(page);
        check(bulk.head && !bulk.bar && bulk.count === 'Nichts ausgewählt' && bulk.disabled, 'Kästchen im Kopf, noch nichts ausgewählt, „Anwenden“ gesperrt');
        await page.getByRole('checkbox', { name: 'Eintrag 1 auswählen' }).focus();
        await page.keyboard.press('Space');
        bulk = await bulkState(page);
        check(bulk.mixed && bulk.barMixed && !bulk.all && bulk.count === '1 ausgewählt' && !bulk.disabled, 'mit der Leertaste ausgewählt: Zwischenzustand und Zahl');
        await page.locator('th input').check();
        bulk = await bulkState(page);
        check(bulk.checked === '1,2,3' && bulk.all && !bulk.mixed && bulk.count === '3 ausgewählt', 'alle auf dieser Seite, ohne die gesperrte Zeile');
        await page.selectOption('select', 'delete');
        bulk = await bulkState(page);
        check(bulk.disabled && bulk.count === '3 ausgewählt, auf einmal gehen höchstens 2', 'über der Obergrenze der Aktion: Grund statt Absenden');
        await page.selectOption('select', 'on');
        await shot(page, 'bulk-desktop');
        await page.setViewportSize({ width: 375, height: 800 });
        bulk = await bulkState(page);
        check(!bulk.head && bulk.bar && bulk.wide, 'schmal: „Alle auf dieser Seite auswählen“ in der Leiste, kein Querscrollen');
        await shot(page, 'bulk-mobile');
        await page.goto(base + '/bulk?' + query({ liste: 'breit' }));
        bulk = await bulkState(page);
        check(bulk.head && !bulk.bar && bulk.wide, 'schmal rollende Liste: Kästchen bleibt im Kopf, die Seite rollt nicht seitlich');
        await page.getByRole('checkbox', { name: 'Alle auf dieser Seite auswählen' }).check();
        check((await bulkState(page)).count === '3 ausgewählt', 'auch dort alle auswählen');
        await page.goto(base + '/bulk?' + query({}));
        await page.selectOption('select', 'on');
        await page.getByRole('checkbox', { name: 'Alle auf dieser Seite auswählen' }).check();
        await page.getByRole('checkbox', { name: 'Alle auf dieser Seite auswählen' }).uncheck();
        check((await bulkState(page)).count === 'Nichts ausgewählt', 'alle abwählen');
        await page.evaluate(() => { document.querySelector('td input[value="1"]').closest('tr').hidden = true; });
        await page.getByRole('checkbox', { name: 'Alle auf dieser Seite auswählen' }).check();
        bulk = await bulkState(page);
        check(bulk.checked === '2,3' && bulk.count === '2 ausgewählt', 'per Suche ausgeblendete Zeilen bleiben unberührt');
        await page.evaluate(() => {
            const search = document.createElement('input');
            search.id = 'probe-search';
            search.addEventListener('input', () => { document.querySelector('td input[value="2"]').closest('tr').hidden = search.value !== ''; });
            document.body.append(search);
        });
        await page.fill('#probe-search', 'Eintrag 3');
        bulk = await bulkState(page);
        check(bulk.checked === '3' && bulk.count === '1 ausgewählt', 'Suche nach dem Ankreuzen: ausgeblendete Zeilen verlieren ihr Häkchen');
        await page.fill('#probe-search', '');
        bulk = await bulkState(page);
        check(bulk.checked === '3' && bulk.count === '1 ausgewählt', 'Suche geleert: die sichtbare Auswahl bleibt, die ausgeblendete kommt nicht zurück');
        await page.getByRole('checkbox', { name: 'Eintrag 3 auswählen' }).uncheck();
        await page.evaluate(() => { document.querySelector('td input[value="1"]').closest('tr').hidden = false; });
        await page.getByRole('checkbox', { name: 'Eintrag 2 auswählen' }).check();
        await page.selectOption('select', 'on');
        await Promise.all([page.waitForURL('**/bulk-submit'), page.getByRole('button', { name: 'Anwenden' }).click()]);
        const sent = JSON.parse(await page.evaluate(() => document.body.textContent));
        check(JSON.stringify(sent) === JSON.stringify([['csrf_token', 'test-token'], ['action', 'bulk'], ['list_query', 'status=broken&page=2'], ['bulk_action', 'on'], ['ids[]', '2']]), 'gesendet: ' + JSON.stringify(sent));
        await page.goBack();
        bulk = await bulkState(page);
        check(bulk.disabled === (bulk.checked === ''), 'Zurück-Taste: „Anwenden“ passt zur Auswahl');
        check(page.errors.length === 0, 'keine Skriptfehler');
        await page.close();
        const plain = await browser.newContext({ javaScriptEnabled: false });
        page = await plain.newPage();
        await page.goto(base + '/bulk');
        check(await page.locator('input[data-bulk-all]:visible').count() === 0, 'ohne JavaScript kein wirkungsloses „Alle auswählen“');
        await page.getByRole('checkbox', { name: 'Eintrag 3 auswählen' }).check();
        await page.selectOption('select', 'on');
        await Promise.all([page.waitForURL('**/bulk-submit'), page.getByRole('button', { name: 'Anwenden' }).click()]);
        check((await page.content()).includes('["ids[]","3"]'), 'ohne JavaScript absenden');
        await plain.close();

        // Seiten mit Symbolauswahl ($pageAssets['icons_full']): nur die vollständige Datei, kein Rückfall-Skript
        page = await iconPage({ full: true, nav: ['dashboard', OUTSIDE] });
        iconState = await page.evaluate(() => ({ script: !!document.querySelector('script[src*="admin-icons"]'), extra: document.querySelectorAll('link[data-cms-icons-full-loaded]').length }));
        check(page.iconRequests.length === 1 && page.iconRequests[0] === '/assets/tabler-icons/tabler-icons.min.css' && !iconState.script && iconState.extra === 0, 'icons_full: nur tabler-icons.min.css, kein Rückfall-Skript (' + page.iconRequests.join(', ') + ')');
        await page.close();
    } finally {
        await browser.close();
        server.close();
    }

    console.log('\n' + passed + ' ok, ' + failed + ' fehlgeschlagen' + (MIN ? ' (minifizierte Fassungen)' : ''));
    process.exit(failed === 0 ? 0 : 1);
}

main().catch((error) => {
    console.error(error);
    process.exit(2);
});
