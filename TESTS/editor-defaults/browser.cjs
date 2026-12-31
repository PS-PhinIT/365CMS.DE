/**
 * Browserteil von editor-defaults: Einstellungsseite bedienen, dann Links, Einfügen, Button, Link-Karte und neue Blöcke im Editor.
 * run.php startet die Installation und wertet die Ausgabe aus (eine JSON-Zeile je Prüfung).
 *
 * Aufruf: node browser.cjs <Basis-URL> <Name> <Kennwort> <Beitrag> [Ordner für Bilder]
 */
'use strict';

const { chromium } = require('playwright');
const fs = require('fs');

const [base, user, password, post, shots] = process.argv.slice(2);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: String(detail) }));
const same = (expected, actual, label) => check(JSON.stringify(expected) === JSON.stringify(actual), label, `erwartet ${JSON.stringify(expected)}, erhalten ${JSON.stringify(actual)}`);
const settings = `${base}/admin/settings?tab=content`;

async function shot(page, name, selector) {
    if (shots) {
        fs.mkdirSync(shots, { recursive: true });
        await (selector ? page.locator(selector) : page).screenshot({ path: `${shots}/${name}.png` });
    }
}

async function saveSettings(page) {
    await Promise.all([page.waitForNavigation(), page.locator('.cms-settings-actions-bottom button[value="save"]').click()]);
    check((await page.locator('#settings-alert-region').textContent()).includes('gespeichert'), 'Einstellungen gespeichert');
}

async function openEditor(page, path) {
    await page.goto(base + path);
    await page.waitForSelector('.codex-editor .ce-block', { timeout: 20000 });
    await page.waitForTimeout(600);
}

const block = (page, index) => page.locator('.editorjs-holder:visible .ce-block').nth(index);
const inserted = (page, type, data) => page.evaluate(async ([name, values]) => {
    // Über dieselbe Schnittstelle wie Menü und Schnellleisten; ohne Daten, wie Editor.js selbst neue Blöcke anlegt.
    const editor = window.cmsTestEditor;
    const index = editor.blocks.getBlocksCount();
    editor.blocks.insert(name, values || {}, undefined, index, true);
    await new Promise((resolve) => setTimeout(resolve, 150));
    return (await editor.blocks.getBlockByIndex(index).save()).data;
}, [type, data]);

/** Merkt sich die Editor-Instanz der Seite. */
const hookEditor = () => {
    let original;
    Object.defineProperty(window, 'createCmsEditor', {
        configurable: true,
        get: () => original && function (...args) { const editor = original.apply(this, args); window.cmsTestEditor = window.cmsTestEditor || editor; return editor; },
        set: (value) => { original = value; }
    });
};

async function selectAll(page, editable) {
    await editable.click();
    await editable.evaluate((node) => {
        const range = document.createRange();
        range.selectNodeContents(node);
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
    });
}

async function paste(page, editable, html, text) {
    await editable.click();
    await page.keyboard.press('End');
    await editable.evaluate((node, [markup, plain]) => {
        const data = new DataTransfer();
        data.setData('text/html', markup);
        data.setData('text/plain', plain);
        node.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
    }, [html, text]);
    await page.waitForTimeout(750);
}

/** Vorgaben der geöffneten Seite ändern, ohne sie zu speichern; Links lesen sie bei jedem Schritt neu. */
const pageDefaults = (page, values) => page.evaluate((patch) => {
    const node = document.querySelector('[data-cms-editor-defaults]') || document.body;
    node.setAttribute('data-cms-editor-defaults', JSON.stringify(Object.assign(JSON.parse(node.getAttribute('data-cms-editor-defaults') || '{}'), patch)));
}, values);

/** Alle Links der Absätze im Editor als [Adresse, rel, target]. */
const linksOf = (page) => page.evaluate(async () => (await window.cmsTestEditor.save()).blocks.flatMap((entry) => {
    const holder = new DOMParser().parseFromString(String(entry.data.text || ''), 'text/html');
    return Array.from(holder.querySelectorAll('a[href]')).map((link) => [link.getAttribute('href'), link.getAttribute('rel') || '', link.getAttribute('target') || '']);
}));

const relOf = (page, href) => page.locator(`.codex-editor a[href="${href}"]`).last().getAttribute('rel');

(async () => {
    const browser = await chromium.launch();
    const context = await browser.newContext({ viewport: { width: 1366, height: 1000 } });
    await context.addInitScript(hookEditor);
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    // Echte Zwischenablage: Der Browser legt style-Attribute hinein, die CSP verwirft sie beim Lesen des HTML. Das ist gewollt.
    let clipboard = false;
    page.on('console', (message) => { if (clipboard && /^Applying inline style/.test(message.text())) { return; } if (/Content Security Policy|TrustedHTML/i.test(message.text())) { errors.push(message.text()); } });
    page.on('dialog', (dialog) => dialog.accept());
    try {
        await page.goto(base + '/cms-login');
        await page.fill('input[name=username]', user);
        await page.fill('#cms-login-password', password);
        await Promise.all([page.waitForNavigation(), page.press('#cms-login-password', 'Enter')]);

        // Werkseinstellung: neuer Beitrag
        await openEditor(page, '/admin/posts?action=edit');
        same([2, 'unordered', 'normal', 3, 40, 'primary', 'info', 'bar', false], [
            (await inserted(page, 'header')).level, (await inserted(page, 'list')).style, (await inserted(page, 'image')).size, (await inserted(page, 'imageGallery')).columns,
            (await inserted(page, 'spacer')).height, (await inserted(page, 'button')).color, (await inserted(page, 'warning')).variant, (await inserted(page, 'quote')).design, (await inserted(page, 'table')).withHeadings
        ], 'Werkseinstellung: neue Blöcke wie bisher');
        same(['', '', ''], await page.evaluate(() => ['https://fremd.example/', '/intern', location.origin + '/x'].map((href) => window.CmsEditorLinkProperties.defaultRel(href))), 'Werkseinstellung: neue Links folgen');

        // Einstellungsseite
        await page.goto(settings);
        const area = page.locator('#settingsEditorDefaults');
        await area.locator('[name="editor_link_sponsored_domains"]').fill('https://www.partner.example/aktion\nbücher.example');
        await page.selectOption('#settingsEditorType', 'suneditor');
        check(await area.isHidden() && await page.locator('[data-settings-editor-defaults-note]').isVisible(), 'klassischer Editor gewählt: Bereich ausgeblendet, Hinweis sichtbar');
        await page.selectOption('#settingsEditorType', 'editorjs');
        check(await area.isVisible() && (await area.locator('[name="editor_link_sponsored_domains"]').inputValue()).includes('partner.example'), 'zurückgeschaltet: Eingaben erhalten');
        await area.locator('[name="editor_link_untrusted_domains"]').fill('fragwuerdig.example');
        for (const [name, value] of Object.entries({
            editor_block_gap: 'wide', editor_spacer_height: '100', editor_delimiter_thickness: '4', editor_heading_level: '3', editor_list_style: 'ordered', editor_quote_design: 'card',
            editor_notice_type: 'warning', editor_image_size: 'full', editor_image_alignment: 'left', editor_image_border: 'thin', editor_gallery_columns: '4', editor_button_color: 'success', editor_button_align: 'center'
        })) {
            await area.locator(`[name="${name}"]`).selectOption(value);
        }
        await area.locator('[name="editor_table_headings"]').check();
        await area.locator('[name="editor_link_new_tab"]').uncheck();
        await area.locator('summary').first().click();
        await shot(page, '01-voreinstellungen', '#settingsEditorDefaults');
        await saveSettings(page);
        await page.setViewportSize({ width: 390, height: 900 });
        await page.reload();
        same(0, await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - window.innerWidth)), 'schmal: Seite läuft nicht über');
        await shot(page, '02-voreinstellungen-schmal', '#settingsEditorDefaults');
        await page.setViewportSize({ width: 1366, height: 1000 });

        // Neuer Beitrag mit Vorgaben
        await openEditor(page, '/admin/posts?action=edit');
        same({ level: 3 }, { level: (await inserted(page, 'header')).level }, 'neue Überschrift H3');
        same('ordered', (await inserted(page, 'list')).style, 'neue Liste nummeriert');
        const image = await inserted(page, 'image');
        same(['full', 'left', 'thin'], [image.size, image.alignment, image.borderStyle], 'neues Bild: Breite, Ausrichtung, Rahmen');
        same(4, (await inserted(page, 'imageGallery')).columns, 'neue Galerie mit 4 Spalten');
        same([100, '100px'], await inserted(page, 'spacer').then((data) => [data.height, data.preset]), 'neuer Abstand 100 px');
        same(['line', 4], await inserted(page, 'delimiter').then((data) => [data.style, data.lineThickness]), 'neuer Trenner mit 4 px');
        same(['success', 'center'], await inserted(page, 'button').then((data) => [data.color, data.align]), 'neuer Button: Farbe, Ausrichtung');
        same('card', (await inserted(page, 'quote')).design, 'neues Zitat als Karte');
        same(['warning', 'warning'], [(await inserted(page, 'warning')).variant, (await inserted(page, 'alert')).type], 'neue Hinweise als Warnung');
        same(true, (await inserted(page, 'table')).withHeadings, 'neue Tabelle mit Kopfzeile');
        same([2, 40, 'primary'], [(await inserted(page, 'header', { text: 'x', level: 2 })).level, (await inserted(page, 'spacer', { height: 40 })).height, (await inserted(page, 'button', { url: '', text: '', color: 'primary' })).color], 'Blöcke mit eigenen Werten behalten sie');
        const converted = await page.evaluate(async () => {
            const editor = window.cmsTestEditor;
            const index = editor.blocks.getBlocksCount();
            const source = editor.blocks.insert('paragraph', { text: 'Wird umgewandelt' }, undefined, index, true);
            await editor.blocks.convert(source.id, 'header');
            const quote = editor.blocks.insert('paragraph', { text: 'Wird Zitat' }, undefined, index + 1, true);
            await editor.blocks.convert(quote.id, 'quote');
            const saved = await Promise.all([index, index + 1].map((at) => editor.blocks.getBlockByIndex(at).save()));
            return [saved[0].data.level, saved[0].data.text, saved[1].data.design, saved[1].data.text];
        });
        same([3, 'Wird umgewandelt', 'card', 'Wird Zitat'], converted, 'Umwandeln nutzt die Vorgaben');
        check((await page.locator('.cms-editor-inserter-panel [data-block="header"], .cms-editor-toolbar-grouped [data-block="header"]').first().textContent()).includes('H3'), 'Blockauswahl nennt H3');
        check(await page.locator('.cms-editor-gap--wide').count() > 0, 'Editor zeigt den weiten Abstand');

        // Link-Panel
        await openEditor(page, '/admin/posts?action=edit');
        const text = page.locator('.codex-editor .ce-paragraph, .codex-editor .cms-editorjs-tool--paragraph [contenteditable="true"]').first();
        await text.click();
        await page.keyboard.type('Ein Text mit Verweis');
        await selectAll(page, text);
        await page.keyboard.press('Control+k');
        const panel = page.locator('.cms-link-props');
        const pressed = () => panel.locator('[data-preset][aria-pressed="true"]').evaluateAll((nodes) => nodes.map((node) => node.dataset.preset));
        const url = panel.locator('.cms-link-props__url');
        same(['follow'], await pressed(), 'Panel: „Folgen“ vorausgewählt');
        check(!(await panel.locator('.cms-link-props__blank').isChecked()), 'Panel: neuer Tab nach Vorgabe aus');
        await url.fill('https://go.partner.example/x');
        same(['sponsored'], await pressed(), 'Unterdomain der bezahlten Domain: Bezahlt');
        await page.waitForTimeout(shots ? 400 : 0);
        await shot(page, '03-link-panel');
        await url.fill('https://nichtpartner.example/x');
        same(['follow'], await pressed(), 'ähnliche Domain zählt nicht');
        await url.fill('https://bücher.example/');
        same(['sponsored'], await pressed(), 'Domain mit Umlaut erkannt');
        await url.fill('https://fragwuerdig.example/');
        same(['nofollow'], await pressed(), 'nicht vertraute Domain: Nicht folgen');
        await url.fill('/kontakt');
        same(['follow'], await pressed(), 'interner Link: Folgen');
        await panel.locator('[data-preset="ugc"]').click();
        await url.fill('https://partner.example/selbst');
        same(['ugc'], await pressed(), 'eigene Wahl bleibt bei neuer Adresse');
        check((await panel.locator('.cms-link-props__notice').textContent()).includes('Bezahlt / Werbung'), 'Hinweis auf die Domainliste');
        await page.keyboard.press('Escape');
        await selectAll(page, text);
        await page.keyboard.press('Control+k');
        await url.fill('https://partner.example/neu');
        await panel.locator('.cms-link-props__apply').click();
        same('sponsored', await relOf(page, 'https://partner.example/neu'), 'übernommen mit rel="sponsored"');

        // Einfügen
        await page.keyboard.press('End');
        await paste(page, text, '<p>und <a href="https://partner.example/ein">P</a> <a href="https://fremd.example/ein" rel="noopener">F</a> <a href="https://fragwuerdig.example/ein" rel="ugc">U</a> <a href="/intern-ein">I</a> <a href="https://fremd.example/tab" target="_blank">T</a></p>', 'und P F U I');
        same(['sponsored', null, 'ugc', null], [await relOf(page, 'https://partner.example/ein'), await relOf(page, 'https://fremd.example/ein'), await relOf(page, 'https://fragwuerdig.example/ein'), await relOf(page, '/intern-ein')], 'Einfügen: Domainliste greift, Angabe der Quelle und interne Links bleiben');
        same('_self', await page.locator('.codex-editor a[href="https://fremd.example/ein"]').first().getAttribute('target'), 'Einfügen: kein neuer Tab');
        same('_blank', await page.locator('.codex-editor a[href="https://fremd.example/tab"]').first().getAttribute('target'), 'Einfügen: neuer Tab der Quelle bleibt');

        // Eigene Website: absolute Adressen folgen dem Schalter „neuer Tab“, `www.` zählt für die Vorauswahl nicht.
        await openEditor(page, '/admin/posts?action=edit');
        await pageDefaults(page, { rel: 'nofollow' });
        await paste(page, block(page, 0).locator('[contenteditable="true"]').first(), `<p>Von hier <a href="${base}/in">innen</a> und <a href="https://frei.example/f">außen</a></p>`, 'Von hier innen und außen');
        same([[`${base}/in`, '', '_self'], ['https://frei.example/f', 'nofollow', '_self']], await linksOf(page), 'Einfügen ohne neuen Tab: eigene absolute Adresse wie externe im selben Tab');
        same(['', '', 'nofollow', ''], await page.evaluate(() => {
            const before = document.body.getAttribute('data-cms-site-hosts');
            const rel = window.CmsEditorLinkProperties.defaultRel;
            document.body.setAttribute('data-cms-site-hosts', 'www.meine.example');
            const result = [rel('https://www.meine.example/a'), rel('https://meine.example/a'), rel('https://shop.meine.example/a')];
            document.body.setAttribute('data-cms-site-hosts', 'meine.example');
            result.push(rel('https://www.meine.example/a'));
            document.body.setAttribute('data-cms-site-hosts', before || '');
            return result;
        }), 'eigene Domain mit und ohne www.: Folgen');

        // Echte Zwischenablage: ausgeschnittene Blöcke und Kopien behalten Beziehung und Ziel ihrer Links.
        const own = [
            ['https://partner.example/a', 'noopener noreferrer', '_blank'],
            ['https://frei.example/b', 'noopener noreferrer', '_blank'],
            ['https://frei.example/c', 'sponsored', '_self']
        ];
        const markup = own.map(([href, rel, target]) => `<a href="${href}" target="${target}" rel="${rel}">Ziel ${href.slice(-1)}</a>`);
        const fill = async () => {
            await openEditor(page, '/admin/posts?action=edit');
            await pageDefaults(page, { rel: 'nofollow' });
            await page.evaluate((texts) => window.cmsTestEditor.render({ blocks: texts.map((value) => ({ type: 'paragraph', data: { text: value } })) }), [`Eins ${markup[0]} und ${markup[1]} Ende`, `Zwei ${markup[2]} Ende`]);
            await page.waitForTimeout(400);
        };
        const pasteKeys = async (index) => {
            await page.locator('.codex-editor .ce-block [contenteditable="true"]').nth(index).click();
            await page.keyboard.press('Control+V');
            await page.waitForTimeout(900);
        };
        const cutBlocks = async (label) => {
            same(2, await page.locator('.ce-block--selected').count(), `${label}: beide Blöcke markiert`);
            await page.keyboard.press('Control+X');
            await page.waitForTimeout(400);
            same([], await linksOf(page), `${label}: ausgeschnitten`);
            await pasteKeys(0);
            same(own, await linksOf(page), `${label}: Beziehung und Ziel wie zuvor`);
        };
        clipboard = true;
        await fill();
        await block(page, 0).locator('[contenteditable="true"]').first().click();
        await page.keyboard.press('Control+A');
        await page.keyboard.press('Control+A');
        await cutBlocks('Strg+A, Strg+X');
        await fill();
        await block(page, 0).locator('[contenteditable="true"]').first().click();
        await page.keyboard.press('Home');
        for (const key of ['Shift+ArrowDown', 'Shift+ArrowDown']) { await page.keyboard.press(key); }
        await cutBlocks('Umschalt-Auswahl, Strg+X');
        await fill();
        await selectAll(page, block(page, 0).locator('[contenteditable="true"]').first());
        await page.keyboard.press('Control+C');
        await openEditor(page, '/admin/posts?action=edit');
        await pageDefaults(page, { rel: 'nofollow' });
        await pasteKeys(0);
        same(own.slice(0, 2), await linksOf(page), 'Kopie in einen anderen Beitrag: Links unverändert');
        clipboard = false;
        check(!/example|Ziel/.test(await page.evaluate(() => JSON.stringify(localStorage.getItem('cmsEditorCopiedLinks')))), 'gemerkte Kopie enthält weder Adressen noch Texte');
        await openEditor(page, '/admin/posts?action=edit');
        await paste(page, block(page, 0).locator('[contenteditable="true"]').first(), '<p>Von <a href="https://partner.example/a">anderswo</a></p>', 'Von anderswo');
        same([['https://partner.example/a', 'sponsored', '_self']], await linksOf(page), 'gleiche Adresse aus fremder Quelle: neuer Link');

        // Blöcke aus eingefügtem HTML beginnen mit den Vorgaben, geladenes HTML nicht.
        await openEditor(page, '/admin/posts?action=edit');
        await paste(page, block(page, 0).locator('[contenteditable="true"]').first(), '<h2>Titel</h2><p>Text</p><blockquote>Zitat</blockquote><hr><img src="/assets/bild.png" alt="Bild">', 'Titel Text Zitat');
        same({ header: 2, quote: 'card', delimiter: 4, image: ['full', 'left', 'thin'] }, await page.evaluate(async () => {
            const data = Object.fromEntries((await window.cmsTestEditor.save()).blocks.map((entry) => [entry.type, entry.data]));
            return { header: data.header?.level, quote: data.quote?.design, delimiter: data.delimiter?.lineThickness, image: [data.image?.size, data.image?.alignment, data.image?.borderStyle] };
        }), 'Einfügen: Zitat, Trenner und Bild nach Vorgabe, Ebene aus der Quelle');
        same(['bar', 2, null], await page.evaluate(() => {
            const blocks = window.cmsNormalizeEditorJsData('<blockquote>Alt</blockquote><hr><img src="/a.png">').blocks;
            return [blocks[0].data.design, blocks[1].data.lineThickness, blocks[2].data.size || null];
        }), 'vorhandener HTML-Inhalt: ohne Vorgaben');

        // Linkvorschläge
        same('', await page.evaluate(() => window.CmsEditorLinkProperties.defaultRel('/vorschlag')), 'interner Vorschlag: Folgen');

        // Button und Link-Karte
        const blockData = (type) => page.evaluate(async (name) => (await window.cmsTestEditor.save()).blocks.filter((entry) => entry.type === name).pop()?.data || {}, type);
        await inserted(page, 'button');
        const button = page.locator('.cms-editorjs-tool--button').last();
        const checked = () => button.locator('[data-block-rel]:checked').evaluateAll((nodes) => nodes.map((node) => node.dataset.blockRel));
        const address = button.locator('input[inputmode="url"]').first();
        same([], await checked(), 'Button ohne Adresse: keine Beziehung');
        await address.fill('https://partner.example/b', { force: true });
        same(['sponsored'], await checked(), 'Button: Bezahlt');
        await address.fill('/intern', { force: true });
        same([], await checked(), 'Button mit interner Adresse: Folgen');
        await button.locator('[data-block-rel="ugc"]').check({ force: true });
        await address.fill('https://fragwuerdig.example/b', { force: true });
        same(['ugc'], await checked(), 'Button: eigene Wahl bleibt');
        await button.locator('input[type="text"]').first().fill('Knopf', { force: true });
        same('_self', (await blockData('button')).target, 'neuer Button: selber Tab nach Vorgabe');
        await shot(page, '05-button', '.cms-editorjs-button-options >> nth=-1');
        await button.locator('[data-block-new-tab]').check({ force: true });
        same(undefined, (await blockData('button')).target, 'Button: neuer Tab gewählt, kein Feld gespeichert');
        same(undefined, (await inserted(page, 'button', { url: 'https://frei.example/alt', text: 'Alt' })).target, 'vorhandener Button ohne Feld: unverändert');
        same('_self', (await inserted(page, 'button', { url: 'https://frei.example/alt', text: 'Alt', target: '_self' })).target, 'vorhandener Button mit Feld: bleibt');
        await context.route('**/api/media**', (route) => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: 1, link: 'https://fragwuerdig.example/k', meta: { title: 'Karte', description: 'Text' } }) }));
        await inserted(page, 'linkTool');
        const card = page.locator('.codex-editor .link-tool').last();
        await card.locator('.link-tool__input').click();
        await page.keyboard.type('https://fragwuerdig.example/k');
        await page.keyboard.press('Enter');
        await page.waitForTimeout(900);
        same({ link: 'https://fragwuerdig.example/k', rel: 'nofollow', target: '_self' }, await page.evaluate(async () => {
            const output = await window.cmsTestEditor.save();
            const data = output.blocks.filter((entry) => entry.type === 'linkTool').pop()?.data || {};
            return { link: data.link, rel: data.rel, target: data.target };
        }), 'Link-Karte: Nicht folgen, sobald die Adresse feststeht; selber Tab nach Vorgabe');
        same(undefined, (await inserted(page, 'linkTool', { link: 'https://frei.example/k', meta: { title: 'Alt' } })).target, 'vorhandene Link-Karte: unverändert');
        await context.unroute('**/api/media**');

        // Schnellleiste und Vorgaben im gemeinsamen Editor (render()).
        await openEditor(page, '/admin/knowledgebase?section=edit').then(async () => {
            same(['3', '4', '100'], await page.evaluate(() => ['header', 'imageGallery', 'spacer'].map((type) => {
                const data = document.querySelector(`.editorjs-toolbar [data-block="${type}"]`)?.dataset || {};
                return data.level || data.columns || data.height || '';
            })), 'Wissensdatenbank: Schnellleiste nach Vorgabe');
            same('ordered', (await inserted(page, 'list')).style, 'Wissensdatenbank: neue Liste nummeriert');
        }).catch((error) => check(false, 'Wissensdatenbank geöffnet', error.message));

        // Bestand: öffnen, ein Wort ergänzen und speichern.
        await openEditor(page, `/admin/posts?action=edit&id=${post}`);
        same('noopener noreferrer', await relOf(page, 'https://partner.example/alt'), 'vorhandener Link zur gelisteten Domain: unverändert');
        await page.locator('.codex-editor a[href="https://partner.example/alt"]').first().click();
        await page.keyboard.press('Control+k');
        same(['follow'], await pressed(), 'vorhandener Link: Panel zeigt seinen Stand');
        check((await panel.locator('.cms-link-props__notice').textContent()).includes('Voreinstellungen'), 'vorhandener Link: Hinweis statt Änderung');
        await page.keyboard.press('Escape');
        await page.locator('#postForm [name="title"]').fill('Alt, geändert');
        await page.locator('#postForm [name="title"]').blur();
        await Promise.all([page.waitForNavigation(), page.evaluate(() => {
            const form = document.getElementById('postForm');
            const buttons = Array.from(document.querySelectorAll('button[type="submit"], button:not([type])')).filter((node) => node.form === form && node.checkVisibility() && !/Fassung|verwerfen|Papierkorb|Vorschau/i.test(node.textContent));
            (buttons.find((node) => /Speichern|Aktualisieren|Veröffentlich/i.test(node.textContent)) || buttons[0]).click();
        })]);

        // Website: weiter Abstand wirksam, eigener Abstand und letzter Block bleiben.
        const visitor = await browser.newPage();
        await visitor.goto(base + '/blog/alter-beitrag');
        const gaps = await visitor.locator('.editorjs-block.cms-block-gap--wide').evaluateAll((nodes) => nodes.map((node) => Math.round(parseFloat(getComputedStyle(node).marginBottom))));
        const rem = await visitor.evaluate(() => parseFloat(getComputedStyle(document.documentElement).fontSize));
        same([2.2, 2.2, 1.6, 0, 2.2, 0].map((value) => Math.round(value * rem)), gaps, 'Website: weiter Abstand, Ausnahmen behalten ihren Wert');
        await visitor.close();

        // Zurücksetzen mit Rückfrage
        await page.goto(settings);
        const reset = page.locator('[data-settings-editor-reset]');
        check(await reset.locator('button').isHidden(), 'Zurücksetzen erst nach Rückfrage');
        await reset.locator('summary').click();
        await shot(page, '04-zuruecksetzen', '[data-settings-editor-reset]');
        await Promise.all([page.waitForNavigation(), reset.locator('button').click()]);
        same(['follow', '', 'theme', true], await page.evaluate(() => ['editor_link_rel', 'editor_link_sponsored_domains', 'editor_block_gap'].map((name) => document.querySelector(`[name="${name}"]`).value).concat(document.querySelector('[name="editor_link_new_tab"]').checked)), 'Werkseinstellung wiederhergestellt');
        // Eingabetaste in einem Feld speichert und löst keine Wartungsaktion aus.
        await page.locator('#settingsPostEditorWidth').fill('800');
        await Promise.all([page.waitForNavigation(), page.press('#settingsPostEditorWidth', 'Enter')]);
        check((await page.locator('#settings-alert-region').textContent()).includes('Einstellungen für Beiträge'), 'Eingabetaste speichert');
        same([], errors, 'keine Skriptfehler, keine CSP-Verstöße');
        console.log('fertig');
    } catch (error) {
        console.log(String(error && error.stack || error));
        if (shots) { await shot(page, 'fehler'); }
        process.exitCode = 1;
    } finally {
        await browser.close();
    }
})();
