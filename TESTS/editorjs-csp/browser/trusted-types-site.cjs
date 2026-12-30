/**
 * Browser-Prüfung (Playwright/Chromium) einer laufenden Testinstallation unter erzwungener CSP mit Trusted Types
 * (Audit 4.2.0 AP-16, Prüfpunkt 16.3, Nachtrag 13.12.2026).
 *
 * Ablauf:
 *   1. Öffentliche Seiten als Gast, Mitgliederbereich als Mitglied, alle Admin-Seiten aus der Seitenleiste als Admin aufrufen.
 *   2. Im Beitrags- und Seiten-Editor tippen, HTML mit Tabelle, `<img onerror>` und `<script>` einfügen, einen YouTube-Link
 *      einfügen (wird ein Video-Block, dessen Vorschau keinen Anbieter kontaktiert).
 *   3. Je Seite `securitypolicyviolation`-Ereignisse, Seitenfehler und CSP-/Trusted-Types-Meldungen der Konsole sammeln.
 * Fremde Hosts werden abgebrochen und nur gezählt.
 *
 * Voraussetzungen: Installation mit `CMS_DEBUG = false` (sonst ist die CSP nur Report-Only), Consent-Banner aktiv,
 * ein Admin- und ein Mitgliedskonto. Kein Teil von `php TESTS/run-all.php` (braucht Installation, Node und Chromium).
 *
 * Aufruf:
 *   CMS_TT_ADMIN=admin:Passwort CMS_TT_MEMBER=mitglied:Passwort \
 *     node TESTS/editorjs-csp/browser/trusted-types-site.cjs http://127.0.0.1:8191 [weitere öffentliche Pfade …]
 * Playwright wird über NODE_PATH oder PLAYWRIGHT_MODULE gefunden.
 *
 * Ausgabe: JSON mit allen Funden; Exit-Code 1 bei einem Verstoß gegen `require-trusted-types-for`/`trusted-types`, einem
 * Seitenfehler oder einer anderen, nicht als bekannt eingestuften CSP-Meldung. Bekannt und harmlos:
 *   - `script-src-attr` mit Fundstelle `purify.min.js`: DOMPurify parst Inhalte mit `on…`-Attributen, Chromium meldet den
 *     blockierten Handler, DOMPurify entfernt ihn danach.
 *   - `style-src-attr` aus SunEditor (Community-Editor, bekannt aus 42X-01 und AP-11 INFO-1).
 */
'use strict';

const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const base = (process.argv[2] || 'http://127.0.0.1:8191').replace(/\/+$/, '');
const extraPublic = process.argv.slice(3);
const account = (value) => {
  const i = (value || '').indexOf(':');
  return i > 0 ? [value.slice(0, i), value.slice(i + 1)] : null;
};
const admin = account(process.env.CMS_TT_ADMIN);
const member = account(process.env.CMS_TT_MEMBER);

const PUBLIC = ['/', '/blog', '/search?q=Test', '/kontakt', '/forum', '/cms-login', '/cms-register', '/cms-password-forgot',
  '/cookie-einstellungen', '/gibt-es-nicht', '/newsletter'].concat(extraPublic);
const MEMBER = ['/member', '/member/profile', '/member/security', '/member/privacy', '/member/notifications', '/member/messages',
  '/member/favorites', '/member/subscription', '/member/media', '/forum'];

const known = (v) => (v.dir === 'script-src-attr' && /purify(\.min)?\.js/.test(v.src || ''))
  || (v.dir === 'style-src-attr' && /suneditor/i.test(v.src || ''));
const trustedTypes = (v) => /trusted-types/.test(v.dir);

(async () => {
  // Ein nicht erreichbarer Proxy hält Vorverbindungen des Browsers zu fremden Hosts vom Netz fern.
  const browser = await chromium.launch({ proxy: { server: 'http://127.0.0.1:9', bypass: new URL(base).hostname } });
  const origin = new URL(base).origin;
  const external = new Set();
  const report = { base, pages: [], problems: [] };

  const session = async (role, creds) => {
    const context = await browser.newContext({ viewport: { width: 1366, height: 900 } });
    await context.route('**/*', (route) => {
      const url = new URL(route.request().url());
      if (url.origin !== origin && url.protocol !== 'data:' && url.protocol !== 'blob:') {
        external.add(url.host);
        return route.abort();
      }
      return route.continue();
    });
    await context.addInitScript(() => {
      window.__cspv = [];
      document.addEventListener('securitypolicyviolation', (e) => {
        window.__cspv.push({ dir: e.violatedDirective, blocked: e.blockedURI, src: (e.sourceFile || '').replace(location.origin, ''),
          line: e.lineNumber, col: e.columnNumber, sample: e.sample });
      }, true);
    });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('pageerror: ' + String(e.message).slice(0, 300)));
    page.on('console', (m) => {
      if (m.type() === 'error' && /Trusted|Content Security Policy|Maximum call stack/i.test(m.text())) {
        errors.push('console: ' + m.text().slice(0, 300));
      }
    });
    if (creds) {
      await page.goto(base + '/cms-login');
      await page.fill('input[name="username"]', creds[0]);
      await page.fill('input[name="password"]', creds[1]);
      await Promise.all([page.waitForLoadState('load'), page.locator('form button[type="submit"]').first().click()]);
    }
    const record = async (name) => {
      let violations = [];
      try { violations = await page.evaluate(() => window.__cspv.splice(0)); } catch (e) { /* Seite wechselt gerade */ }
      const entry = { role, name, violations, errors: errors.splice(0) };
      report.pages.push(entry);
      const bad = entry.violations.filter((v) => trustedTypes(v) || !known(v));
      // Konsolenmeldungen zu CSP spiegeln die Ereignisse; ein Problem sind nur Seitenfehler und Meldungen ohne bekanntes Ereignis.
      const unexplained = entry.errors.filter((text) => text.startsWith('pageerror') || entry.violations.length === 0 || /Trusted/.test(text));
      if (bad.length || unexplained.length) {
        report.problems.push({ role, name, violations: bad, errors: unexplained });
      }
    };
    const visit = async (path) => {
      try {
        await page.goto(base + path, { waitUntil: 'load', timeout: 30000 });
        await page.waitForTimeout(700);
      } catch (e) {
        errors.push('pageerror: Navigation ' + String(e.message).slice(0, 160));
      }
      await record(path);
    };
    return { context, page, record, visit };
  };

  const guest = await session('gast', null);
  for (const path of PUBLIC) { await guest.visit(path); }
  await guest.context.close();

  if (member) {
    const m = await session('mitglied', member);
    for (const path of MEMBER) { await m.visit(path); }
    await m.context.close();
  }

  if (admin) {
    const a = await session('admin', admin);
    await a.visit('/admin');
    const adminPaths = [...new Set(await a.page.locator('a[href^="/admin/"], a[href^="' + origin + '/admin/"]').evaluateAll((links) => links
      .map((l) => new URL(l.getAttribute('href'), location.origin))
      .filter((u) => !/logout|action=delete|[?&]delete/.test(u.pathname + u.search))
      .map((u) => u.pathname + u.search)))].sort();
    for (const path of adminPaths) { await a.visit(path); }

    const paste = (data) => a.page.evaluate((d) => {
      const dt = new DataTransfer();
      Object.entries(d).forEach(([k, v]) => dt.setData(k, v));
      document.activeElement.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true }));
    }, data);
    const newBlock = async () => {
      await a.page.locator('#editorjs .ce-block [contenteditable="true"]').last().click();
      await a.page.keyboard.press('End');
      await a.page.keyboard.press('Enter');
      await a.page.waitForTimeout(200);
    };
    for (const kind of ['posts', 'pages']) {
      await a.page.goto(base + '/admin/' + kind + '?action=edit');
      await a.page.waitForSelector('#editorjs .codex-editor', { timeout: 20000 });
      await a.page.waitForTimeout(800);
      await a.page.locator('#editorjs [contenteditable="true"]').first().click();
      await a.page.keyboard.type('Getippter Text unter Trusted Types.');
      await newBlock();
      await paste({ 'text/html': '<p>Eingefügt <b>fett</b></p><table><tr><td>A1</td><td>B1</td></tr></table>'
        + '<img src="/gibt-es-nicht.png" onerror="window.__xss=1"><script>window.__xss=2</script><ul><li>Punkt</li></ul>',
      'text/plain': 'Eingefügt fett' });
      await a.page.waitForTimeout(800);
      // Neuer Absatz über die Werkzeugkarte: nach dem Einfügen steht der Cursor in Tabelle oder Liste.
      await newBlock();
      const card = a.page.locator('.cms-editor-inserter-card[data-block="paragraph"]').first();
      if (await card.count()) {
        if (!(await card.isVisible())) { await a.page.locator('.cms-editor-commandbar__primary').first().click(); await a.page.waitForTimeout(300); }
        await card.click({ timeout: 5000 }).catch(() => {});
        await a.page.waitForTimeout(400);
      }
      await a.page.locator('#editorjs .ce-block [contenteditable="true"]').last().click();
      await paste({ 'text/plain': 'https://www.youtube.com/watch?v=aqz-KE-bpKQ' });
      await a.page.waitForTimeout(1500);
      const embeds = await a.page.locator('#editorjs .cms-video-block__preview [data-cms-embed]').evaluateAll((els) => els.map((e) => e.getAttribute('data-cms-embed-src')));
      const frames = await a.page.locator('#editorjs iframe').count();
      const xss = await a.page.evaluate(() => window.__xss || 0);
      await a.record('/admin/' + kind + '?action=edit (Editor: Tippen, HTML einfügen, YouTube-Link)');
      if (xss !== 0) {
        report.problems.push({ role: 'admin', name: kind + ': eingefügtes Skript ausgeführt', xss });
      }
      if (frames > 0 || !embeds.some((src) => /^https:\/\/www\.youtube-nocookie\.com\/embed\/aqz-KE-bpKQ/.test(src || ''))) {
        report.problems.push({ role: 'admin', name: kind + ': YouTube-Link ergibt keinen Video-Block mit youtube-nocookie.com ohne iframe', embeds, frames });
      }
    }
    await a.context.close();
  }

  report.external = [...external].sort();
  report.summary = { pages: report.pages.length, problems: report.problems.length,
    known: report.pages.reduce((n, p) => n + p.violations.filter(known).length, 0) };
  console.log(JSON.stringify(report, null, 1));
  await browser.close();
  process.exit(report.problems.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
