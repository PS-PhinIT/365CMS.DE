/**
 * Browserteil von content-drafts-review: Freigabe und Vorschau mit JavaScript, zwei Konten. editor.php startet ihn und wertet die Ausgabe aus.
 *
 * Aufruf: node browser.cjs <Basis-URL> <Kennwort 1> <Kennwort 2> <Beitrag> <Seite> <Eintrag> <Beitrag mit Sprachfassung> [Ordner für Bilder]
 */
'use strict';

const { chromium } = require('playwright');
const fs = require('fs');

const [base, first, second, post, pageId, entry, translated, shots] = process.argv.slice(2);
const check = (ok, label, detail = '') => console.log(JSON.stringify({ ok: Boolean(ok), label, detail: String(detail) }));
const EDITORS = {
    post: ['/admin/posts?action=edit&id=' + post, '#postForm', 'title'],
    page: ['/admin/pages?action=edit&id=' + pageId, '#pageForm', 'title'],
    entry: ['/admin/content-entries?type=notiz&action=edit&id=' + entry, '#entryForm', 'title'],
    translation: ['/admin/translations?action=edit&type=post&locale=fr&id=' + translated, '#translationForm', 'title'],
};
const errors = [];
const watch = (page) => {
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => message.type() === 'error' && !message.location().url.includes('/uploads/') && errors.push(`${message.text()} ${message.location().url}`));
    page.on('dialog', (dialog) => dialog.accept());

    return page;
};
const login = async (browser, user, password) => {
    const context = await browser.newContext({ viewport: { width: 1400, height: 1000 }, locale: 'de-DE', reducedMotion: 'reduce' });
    const page = await context.newPage();
    await page.goto(base + '/cms-login');
    await page.fill('input[name=username]', user);
    await page.fill('#cms-login-password', password);
    await Promise.all([page.waitForNavigation({ timeout: 20000 }), page.press('#cms-login-password', 'Enter')]);

    return watch(page);
};
const open = async (page, name) => {
    await page.goto(base + EDITORS[name][0]);
    await page.locator(EDITORS[name][1] + ' .codex-editor .ce-block').first().waitFor({ timeout: 20000 });
    await page.waitForTimeout(700);
};
const press = (page, locator) => Promise.all([page.waitForNavigation({ timeout: 20000 }), locator.click()]);
const step = (page, value) => page.locator(`#contentDraftPanel button[name="draft_workflow"][value="${value}"]`);
const shot = async (page, name) => {
    if (shots) {
        fs.mkdirSync(shots, { recursive: true });
        await page.screenshot({ path: `${shots}/${name}.png`, fullPage: true });
    }
};

(async () => {
    const browser = await chromium.launch();
    const writer = await login(browser, 'clara', first);
    const reviewer = await login(browser, 'bernd', second);
    // Je Editor eigene Fenster derselben beiden Konten, nebeneinander.
    const walk = async (writer, reviewer, name) => {
        const [, form, title] = EDITORS[name];
        await open(writer, name);
        await writer.fill(`${form} [name="${title}"]`, 'Neu im Browser ' + name);
        await writer.locator(form + ' .codex-editor .ce-paragraph, ' + form + ' .cms-editorjs-paragraph').first().click();
        await writer.keyboard.press('End');
        await writer.keyboard.type(' ergänzt');
        await press(writer, writer.locator(`${form} button[name="save_target"][value="draft"]:visible, button[form="${form.slice(1)}"][name="save_target"][value="draft"]:visible`).first());
        await writer.locator(form + ' .codex-editor .ce-block').first().waitFor({ timeout: 20000 });
        await writer.fill('#draftReviewComment', 'Bitte prüfen');
        await press(writer, step(writer, 'submit'));
        check(await step(writer, 'withdraw').count() === 1 && (await writer.innerText('#contentDraftPanel')).includes('Bitte prüfen'), `${name}: eingereicht`, await writer.innerText('#contentDraftPanel').catch(() => ''));
        await shot(writer, `${name}-eingereicht`);
        await writer.goto(base + '/admin');

        await open(reviewer, name);
        await shot(reviewer, `${name}-pruefen`);
        const [preview] = await Promise.all([reviewer.waitForEvent('popup'), reviewer.locator('#contentDraftPanel button[form="draftPreviewForm"]').first().click()]);
        await preview.waitForLoadState();
        const text = await preview.innerText('body');
        check(text.includes('Neu im Browser ' + name) && text.includes('ergänzt'), `${name}: Vorschau zeigt die Arbeitsfassung`, preview.url());
        await shot(preview, `${name}-vorschau`);
        await preview.close();
        check(await step(reviewer, 'approve').isVisible(), `${name}: Editor steht nach der Vorschau noch da`);
        for (const width of [1400, 390, 320]) {
            await reviewer.setViewportSize({ width, height: 900 });
            const problems = await reviewer.evaluate(() => [...document.querySelectorAll('#contentDraftPanel .btn')].filter((button) => button.checkVisibility()).map((button) => [button.textContent.trim(), button.getBoundingClientRect()])
                .filter(([, box]) => box.left < 0 || box.right > window.innerWidth + 1 || box.height < 24).map(([label]) => label).concat(((panel) => panel.scrollWidth > panel.clientWidth)(document.getElementById('contentDraftPanel')) ? ['Hinweis scrollt waagrecht'] : []));
            check(problems.length === 0, `${name}: Schaltflächen bei ${width} Pixeln`, problems.join('; '));
        }
        await shot(reviewer, `${name}-schmal`);
        await reviewer.setViewportSize({ width: 1400, height: 1000 });
        await reviewer.fill('#draftReviewComment', 'Gut so');
        await step(reviewer, 'approve').focus();
        await Promise.all([reviewer.waitForNavigation({ timeout: 20000 }), reviewer.keyboard.press('Enter')]);
        check(await reviewer.locator('#contentDraftPanel').isHidden() && await reviewer.inputValue(`${form} [name="${title}"]`) === 'Neu im Browser ' + name, `${name}: ohne Rückfrage mit der Tastatur freigegeben`, await reviewer.innerText('#contentDraftPanel').catch(() => ''));
        await reviewer.goto(base + '/admin');
    };
    const extra = async (page) => watch(await page.context().newPage());
    const [writer2, reviewer2] = [await extra(writer), await extra(reviewer)];
    await Promise.all([['post', 'page'], ['translation', 'entry']].map(async (names, lane) => {
        for (const name of names) {
            await walk(lane === 0 ? writer : writer2, lane === 0 ? reviewer : reviewer2, name);
        }
    }));

    // Automatisch angelegte Arbeitsfassung: Die Schaltfläche „Vorschau“ wechselt mit.
    await open(writer, 'post');
    check(await writer.locator('#postPreviewButton').isVisible() && await writer.locator('#postDraftPreviewButton').isHidden(), 'ohne Arbeitsfassung die bisherige Vorschau');
    await writer.fill('#postForm [name="title"]', 'Automatisch');
    await writer.locator('#postDraftPreviewButton').waitFor({ state: 'visible', timeout: 60000 }).catch(() => {});
    check(await writer.locator('#postDraftPreviewButton').isVisible() && await writer.locator('#postPreviewButton').isHidden(), 'nach dem automatischen Speichern die der Arbeitsfassung');
    // Zweites Konto am selben Beitrag: Texte kommen aus der Sprachdatei.
    await reviewer.goto(base + EDITORS.post[0]);
    const notice = await reviewer.innerText('[data-edit-guard-text]');
    check(/^Clara bearbeitet diesen Beitrag seit \d\d:\d\d Uhr\. Automatisches Speichern ist bei dir pausiert\.$/.test(notice.trim()), 'Hinweis auf die Bearbeitung', notice);
    await shot(reviewer, 'bearbeitungssperre');
    await reviewer.locator('[data-edit-guard-takeover]').click();
    await reviewer.locator('[data-edit-guard-notice]').waitFor({ state: 'hidden', timeout: 20000 });
    await writer.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await writer.waitForFunction(() => document.querySelector('[data-edit-guard-text]').textContent !== '', null, { timeout: 20000 });
    const taken = await writer.innerText('[data-edit-guard-text]');
    check(/^Bernd hat die Bearbeitung um \d\d:\d\d Uhr übernommen\. Dein Text bleibt im Editor\. Automatisches Speichern ist bei dir pausiert\.$/.test(taken.trim()), 'Hinweis nach der Übernahme', taken);

    check(errors.length === 0, 'keine Fehler in der Konsole', errors.slice(0, 5).join(' | '));
    await browser.close();
    console.log('fertig');
})().catch((error) => {
    console.log(JSON.stringify({ ok: false, label: 'Ablauf', detail: error.stack }));
    process.exit(1);
});
