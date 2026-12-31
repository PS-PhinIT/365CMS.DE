/**
 * Browserteil von content-drafts-translations: Sprachfassungen mit JavaScript. editor.php startet ihn und wertet die Ausgabe aus.
 *
 * Aufruf: node browser.cjs <Basis-URL> <Name> <Kennwort> <Beitrag> <Beitrag mit älterem HTML> <Begriff> [Ordner für Bilder]
 */
'use strict';

const { chromium } = require('playwright');
const fs = require('fs');

const [base, user, password, first, old, term, shots] = process.argv.slice(2);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: String(detail) }));
const TITLE = '#translationForm [name="title"]';
const PUBLISH = '#translationForm button.btn-primary[name="save_target"][value="publish"]';
const DRAFT = '#translationForm button.btn-outline-primary.w-100[name="save_target"][value="draft"]';
const submit = (page, action) => Promise.all([page.waitForNavigation({ timeout: 20000 }), action()]);
const ready = (page) => page.locator('#translationForm .codex-editor .ce-block').first().waitFor({ timeout: 20000 });
const open = async (page, id, type = 'post') => {
    await page.goto(`${base}/admin/translations?action=edit&type=${type}&id=${id}&locale=fr`);
    await ready(page);
    await page.waitForTimeout(700);
};
const shot = async (page, name) => {
    if (shots) {
        fs.mkdirSync(shots, { recursive: true });
        await page.screenshot({ path: `${shots}/${name}.png`, fullPage: true });
    }
};

(async () => {
    const browser = await chromium.launch();
    const context = await browser.newContext({ viewport: { width: 1400, height: 1000 }, locale: 'de-DE', reducedMotion: 'reduce' });
    const page = await context.newPage();
    await page.goto(base + '/cms-login');
    await page.fill('input[name=username]', user);
    await page.fill('#cms-login-password', password);
    await submit(page, () => page.press('#cms-login-password', 'Enter'));
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => message.type() === 'error' && !message.location().url.includes('/uploads/') && errors.push(`${message.text()} ${message.location().url}`));
    page.on('dialog', (dialog) => dialog.accept());

    await open(page, first);
    check(await page.locator('#contentDraftPanel').isHidden(), 'ohne Arbeitsfassung kein Hinweis');
    await shot(page, 'sprachfassung-ohne');
    await page.fill(TITLE, 'Titre du navigateur');
    await page.locator('#translationForm .cms-editorjs-paragraph').first().click();
    await page.keyboard.press('End');
    await page.keyboard.type(' et la suite');
    await submit(page, () => page.click(DRAFT));
    await ready(page);
    check(await page.inputValue(TITLE) === 'Titre du navigateur' && (await page.innerText('#translationForm')).includes('et la suite'), 'Editor zeigt die Arbeitsfassung');
    await page.click('[data-draft-compare] > summary');
    check(await page.locator('[data-draft-compare-body] ins', { hasText: 'suite' }).count() > 0, 'Unterschied im Text');
    await shot(page, 'sprachfassung-arbeitsfassung');
    for (const width of [1400, 768, 390, 320]) {
        await page.setViewportSize({ width, height: 900 });
        const problems = await page.evaluate(() => [...document.querySelectorAll('#translationForm button[name="save_target"], #contentDraftPanel .btn')].filter((button) => button.checkVisibility()).map((button) => [button.textContent.trim(), button.getBoundingClientRect()])
            .filter(([, box]) => box.left < 0 || box.right > window.innerWidth + 1 || box.height < 24).map(([name]) => name).concat(document.documentElement.scrollWidth > window.innerWidth ? ['Seite scrollt waagrecht'] : []));
        check(problems.length === 0, `Schaltflächen bei ${width} Pixeln`, problems.join('; '));
    }
    await shot(page, 'sprachfassung-arbeitsfassung-320');
    await page.setViewportSize({ width: 1400, height: 1000 });
    await page.locator(TITLE).focus();
    await submit(page, () => page.keyboard.press('Enter'));
    await ready(page);
    check(await page.locator('#contentDraftPanel').isVisible(), 'Eingabetaste veröffentlicht nichts');
    await page.locator('#contentDraftPanel .cms-draft-discard > summary').focus();
    await page.keyboard.press('Enter');
    await page.keyboard.press('Tab');
    await submit(page, () => page.keyboard.press('Enter'));
    await ready(page);
    check(await page.locator('#contentDraftPanel').isHidden() && await page.inputValue(TITLE) !== 'Titre du navigateur', 'mit der Tastatur verworfen');

    // Editor.js schreibt älteren Text beim Laden um; das ist keine Änderung.
    await open(page, old);
    await page.fill(TITLE, 'Seulement le titre');
    await submit(page, () => page.click(DRAFT));
    await ready(page);
    await page.click('[data-draft-compare] > summary');
    const compared = await page.innerText('[data-draft-compare-body]');
    check(compared.includes('Titel') && !/Chapitre|importe/.test(compared), 'älterer Text gilt nicht als geändert', compared);
    await submit(page, () => page.click(PUBLISH));
    await ready(page);
    check(await page.locator('#contentDraftPanel').isHidden() && await page.inputValue(TITLE) === 'Seulement le titre', 'veröffentlicht');

    // Wissensdatenbank: je Bereich ein eigener Editor.
    await open(page, term, 'kb_entry');
    await page.locator('#translationForm .cms-editorjs-paragraph').first().click();
    await page.keyboard.press('End');
    await page.keyboard.type(' complété');
    await submit(page, () => page.click(DRAFT));
    await ready(page);
    await page.click('[data-draft-compare] > summary');
    const sections = await page.innerText('[data-draft-compare-body]');
    check(sections.includes('Allgemeine Infos') && !sections.includes('Fazit'), 'nur der bearbeitete Bereich ist geändert', sections);
    await shot(page, 'sprachfassung-wissensdatenbank');
    check(errors.length === 0, 'keine Fehler in der Konsole', errors.join('; '));
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(error.stack || String(error));
    process.exit(1);
});
