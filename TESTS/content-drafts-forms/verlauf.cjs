/**
 * Browserteil von content-drafts-forms: Löschen, Verschieben, Rückgängig, Wiederholen, Ausschneiden und Einfügen mit Blöcken, die der Editor nicht kennt,
 * dazu die Breite der Editoren auf schmalen Bildschirmen. bloecke.php startet ihn und prüft danach, was gespeichert ist.
 *
 * Aufruf: node verlauf.cjs <Basis-URL> <Name> <Kennwort> <JSON: Liste aus Art, Nummer, Adresse, Ablauf, Adresse zum Einfügen> <JSON: Liste aus Art und Adresse>
 */
'use strict';

const { chromium } = require('playwright');

const [base, user, password, contents, narrow] = process.argv.slice(2);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: String(detail) }));
const submit = (page, action) => Promise.all([page.waitForNavigation({ timeout: 20000 }), action()]);
/** Blöcke im Formular, kurz: Art, Text oder Nummer, Farbe aus den Zusatzangaben des Plugins */
const blocks = (page) => page.evaluate(() => {
    const field = [...document.querySelectorAll('input[type=hidden], textarea')].find((element) => /^(content|section_content)$/.test(element.name) && element.value.includes('"blocks"'));
    return JSON.parse(field.value).blocks.map((block) => [block.type, block.data.text || block.data.n || '', block.tunes && block.tunes.pluginTune ? block.tunes.pluginTune.farbe : ''].join(':')).join(' ');
});
const expectBlocks = async (page, expected, label) => {
    let now = '';
    for (let i = 0; i < 40 && now !== expected; i += 1) {
        await page.waitForTimeout(100);
        now = await blocks(page);
    }
    check(now === expected, label, `${now} statt ${expected}`);
};

(async () => {
    const browser = await chromium.launch();
    const context = await browser.newContext({ viewport: { width: 1400, height: 1000 }, locale: 'de-DE', reducedMotion: 'reduce' });
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    const page = await context.newPage();
    await page.goto(base + '/cms-login');
    await page.fill('input[name=username]', user);
    await page.fill('#cms-login-password', password);
    await submit(page, () => page.press('#cms-login-password', 'Enter'));
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('dialog', (dialog) => dialog.accept());

    for (const [kind, , url, way, target] of JSON.parse(contents)) {
        await page.goto(base + url);
        const paragraph = page.locator('.cms-editorjs-paragraph', { hasText: 'Davor' }).first();
        await paragraph.waitFor({ timeout: 20000 });
        await page.waitForTimeout(500);
        await paragraph.click();
        await page.keyboard.press('End');
        await page.keyboard.type(' x');
        const rest = way === 'spalten' ? 'columns:: terminal:: paragraph:Danach:' : 'header:Eins: pluginblock:7:rot pluginblock:7:blau pluginblock:7: paragraph:Danach:';
        await expectBlocks(page, `paragraph:Davor x: ${rest}`, `${kind}: gleiche Blöcke behalten jeder seine Zusatzangaben`);
        // Der Verlauf des Editors nimmt Änderungen verzögert auf.
        await page.waitForTimeout(500);
        if (way === 'loeschen') {
            for (const [index, name, after] of [[2, 'unbekannten Block', rest.replace('pluginblock:7:rot ', '')], [1, 'Überschrift', rest.replace('header:Eins: ', '')]]) {
                await page.locator('.ce-block').nth(index).hover();
                await page.locator('.ce-toolbar__settings-btn').first().click();
                const remove = page.locator('.ce-popover--opened .ce-popover-item', { hasText: 'Löschen' }).first();
                await remove.click();
                await remove.click();
                await expectBlocks(page, `paragraph:Davor x: ${after}`, `${kind}: ${name} gelöscht`);
                await page.waitForTimeout(500);
                await paragraph.click();
                await page.keyboard.press('Control+z');
                await expectBlocks(page, `paragraph:Davor x: ${rest}`, `${kind}: Rückgängig bringt ${name} zurück`);
                await page.waitForTimeout(500);
                await page.keyboard.press('Control+Shift+z');
                await expectBlocks(page, `paragraph:Davor x: ${after}`, `${kind}: Wiederholen, ${name}`);
                await page.waitForTimeout(500);
                await page.keyboard.press('Control+z');
                await expectBlocks(page, `paragraph:Davor x: ${rest}`, `${kind}: wieder rückgängig, ${name}`);
                await page.waitForTimeout(500);
            }
        } else if (way === 'verschieben') {
            const moved = 'pluginblock:7:rot header:Eins: pluginblock:7:blau pluginblock:7: paragraph:Danach:';
            await page.locator('.ce-block').nth(2).hover();
            await page.locator('.ce-toolbar__settings-btn').first().click();
            await page.locator('.ce-popover--opened .ce-popover-item', { hasText: 'Nach oben' }).first().click();
            await expectBlocks(page, `paragraph:Davor x: ${moved}`, `${kind}: unbekannten Block nach oben verschoben`);
            await page.keyboard.press('Escape');
            await page.waitForTimeout(800);
            await paragraph.click();
            await page.keyboard.press('End');
            await page.keyboard.type(' y');
            await expectBlocks(page, `paragraph:Davor x y: ${moved}`, `${kind}: danach getippt`);
            await page.waitForTimeout(800);
            await page.keyboard.press('Control+z');
            await expectBlocks(page, `paragraph:Davor x: ${moved}`, `${kind}: Rückgängig nimmt nur das Getippte zurück`);
            await page.waitForTimeout(500);
            await paragraph.click();
            await page.keyboard.press('Control+Shift+z');
            await expectBlocks(page, `paragraph:Davor x y: ${moved}`, `${kind}: Wiederholen nach dem Verschieben`);
        } else if (['ausgetauscht', 'anderswo', 'zwischengespeichert', 'spalten'].includes(way)) {
            // Zwischen Ausschneiden und Einfügen liegt ein Speichern oder ein anderer Inhalt: Die Seite hat die Blöcke nicht mehr geladen.
            await page.keyboard.press('Control+a');
            await page.keyboard.press('Control+a');
            await page.waitForTimeout(300);
            await page.keyboard.press('Control+x');
            await expectBlocks(page, 'paragraph::', `${kind}, ${way}: ausgeschnitten`);
            await page.locator('.cms-editorjs-paragraph').first().click();
            await page.keyboard.type('Rest');
            await expectBlocks(page, 'paragraph:Rest:', `${kind}, ${way}: neuer Text`);
            await submit(page, () => page.locator(`button[name="save_target"][value="${way === 'zwischengespeichert' ? 'draft' : 'publish'}"]:visible`).first().click());
            await page.goto(base + target);
            const last = page.locator('.cms-editorjs-paragraph').first();
            await last.waitFor({ timeout: 20000 });
            await page.waitForTimeout(800);
            await last.click();
            await page.keyboard.press('End');
            await page.keyboard.press('Control+v');
            for (let i = 0; i < 40 && !(await blocks(page)).includes('Danach'); i += 1) {
                await page.waitForTimeout(100);
            }
            // Was noch veröffentlicht ist, nimmt jeder Editor wieder an.
            const all = ['zwischengespeichert', 'spalten'].includes(way) || ['post', 'page'].includes(kind);
            const now = await blocks(page);
            const notice = await page.locator('.cdx-notify').last().innerText().catch(() => '');
            check(now.endsWith(`paragraph:Davor x: ${all ? rest : 'header:Eins: paragraph:Danach:'}`) && !now.includes('paragraph:: '), `${kind}, ${way}: eingefügt, was das Speichern annimmt, ohne leere Absätze`, now);
            check(all ? notice.includes(`${way === 'spalten' ? 4 : 6} Blöcke eingefügt.`) && !notice.includes('Plugin') : notice.includes('3 Blöcke fehlen oder stehen nur als Text da'), `${kind}, ${way}: die Meldung nennt fehlende Blöcke`, notice);
        } else {
            await page.keyboard.press('Control+a');
            await page.keyboard.press('Control+a');
            await page.waitForTimeout(300);
            await page.keyboard.press('Control+x');
            await expectBlocks(page, 'paragraph::', `${kind}: ausgeschnitten`);
            await page.locator('.cms-editorjs-paragraph').first().click();
            await page.keyboard.press('Control+v');
            for (let i = 0; i < 40 && !(await blocks(page)).includes('Danach'); i += 1) {
                await page.waitForTimeout(100);
            }
            const now = (await blocks(page)).replace(/^paragraph:: /, '');
            check(now === `paragraph:Davor x: ${rest}`, `${kind}: Einfügen bringt alle Blöcke mit Art und Zusatzangaben`, now);
        }
        await submit(page, () => page.locator('button[name="save_target"][value="draft"]:visible').first().click());
    }
    for (const [kind, url] of JSON.parse(narrow)) {
        for (const width of [390, 320]) {
            await page.setViewportSize({ width, height: 900 });
            await page.goto(base + url);
            await page.locator('.ce-block').first().waitFor({ timeout: 20000 });
            const wide = await page.evaluate(() => document.documentElement.scrollWidth);
            check(wide <= width, `${kind}, ${width} Pixel: kein waagrechtes Scrollen`, wide);
        }
    }
    check(errors.length === 0, 'Verlauf und Zwischenablage: keine Fehler im Browser', errors.join('; '));
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(String(error && error.stack || error));
    process.exit(1);
});
