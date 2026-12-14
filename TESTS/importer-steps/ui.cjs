/**
 * Browserteil der Suite `importer-steps` (4.3.0, W4.1): `importer.js` sendet nach einem Importschritt mit `done: false`
 * selbst weiter (`cms_importer_import_step`), wartet bei `busy`, wiederholt Server- und Netzfehler bis zu dreimal und
 * zeigt am Ende die Zusammenfassung. Der Server ist simuliert (Playwright `page.route`), die Zeit läuft über
 * `page.clock`. Aufruf: node TESTS/importer-steps/ui.cjs <importer.js>; Ausgabe JSON (Ergebnisse je Fall).
 */
'use strict';

const fs = require('fs');
const { chromium } = require('playwright');

const script = fs.readFileSync(process.argv[2], 'utf8');
const html = `<!doctype html><html><head><meta charset="utf-8"></head><body>
<form id="js-import-form"><input type="hidden" name="_nonce" value="N-UP"><input type="file" id="wxr_file" name="wxr_file"></form>
<div id="js-import-notice" hidden></div>
<div id="js-progress" hidden><div id="js-prog-fill"></div><p id="js-prog-label"></p></div>
<div id="js-folder-notice" hidden></div>
<form class="js-folder-import-form" method="POST">
  <input type="hidden" name="_nonce" value="N-123">
  <input type="hidden" name="cms_action" value="cms_importer_folder_import">
  <input type="hidden" name="import_file" value="gross.xml">
  <button type="submit" class="js-folder-import-btn">Importieren</button>
</form>
<script>${script}</script></body></html>`;

/** Antworten der Schritte in Reihenfolge: {status, body} oder 'abort' (Netzfehler). */
async function scenario(browser, steps) {
  const page = await browser.newPage();
  await page.clock.install();
  const requests = [];
  const labels = [];
  const consoleLines = [];
  const notices = [];
  let loads = 0;
  let stepIndex = 0;
  page.on('console', (msg) => consoleLines.push(msg.text()));
  await page.route('http://importer.test/**', async (route) => {
    const req = route.request();
    if (req.method() === 'GET') {
      loads++;
      return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: html });
    }
    const data = req.postData() || '';
    const field = (name) => {
      const m = data.match(new RegExp('name="' + name + '"\\r\\n\\r\\n([^\\r]*)'));
      return m ? m[1] : null;
    };
    const action = field('cms_action');
    requests.push({ action, nonce: field('_nonce'), log_id: field('log_id'), at: await page.evaluate(() => Date.now()) });
    if (action === 'cms_importer_folder_import') {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, message: 'läuft', result: { done: false, log_id: 7, position: 0, total: 30 } }) });
    }
    const answer = steps[stepIndex++] || { status: 500, body: {} };
    if (answer === 'abort') {
      return route.abort('failed');
    }
    return route.fulfill({ status: answer.status, contentType: 'application/json', body: JSON.stringify(answer.body) });
  });
  await page.goto('http://importer.test/admin/plugins/cms-importer/cms-importer-import');
  await page.exposeFunction('recordLabel', (t) => labels.push(t));
  await page.evaluate(() => {
    const el = document.getElementById('js-prog-label');
    new MutationObserver(() => window.recordLabel(el.textContent)).observe(el, { childList: true, characterData: true, subtree: true });
  });
  await page.click('.js-folder-import-btn');
  // Bis zur Zusammenfassung (vor dem Neuladen nach 1,8 s) in kleinen Takten; Hinweis und Fortschritt je Takt festhalten.
  let progressHidden = null;
  for (let i = 0; i < 120 && loads === 1; i++) {
    await page.waitForTimeout(20);
    await page.clock.runFor(250);
    if (loads !== 1) {
      break;
    }
    const state = await page.evaluate(() => {
      const el = document.getElementById('js-folder-notice');
      return { text: el.textContent.trim(), hidden: el.hidden, className: el.className, progressHidden: document.getElementById('js-progress').hidden };
    }).catch(() => null);
    if (state && !state.hidden && state.text !== '' && (notices.length === 0 || notices[notices.length - 1].text !== state.text)) {
      notices.push({ text: state.text, className: state.className });
    }
    if (state) {
      progressHidden = state.progressHidden;
    }
  }
  await page.close();
  return { requests: requests.map((r) => ({ action: r.action, nonce: r.nonce, log_id: r.log_id })), gaps: requests.slice(1).map((r, i) => r.at - requests[i].at), labels: [...new Set(labels)], notices, progressHidden, reloaded: loads > 1, console: consoleLines };
}

const progress = (position, extra = {}) => ({ status: 200, body: { success: true, message: 'läuft', result: Object.assign({ done: false, log_id: 7, position, total: 30, imported: position, skipped: 0, errors: 0 }, extra) } });
const done = { status: 200, body: { success: true, message: 'Import abgeschlossen: 30 importiert, 0 übersprungen, 0 Fehler.', result: { done: true, log_id: 7, total: 30, imported: 30, skipped: 0, errors: 0, images_downloaded: 0, meta_keys: 0 } } };

(async () => {
  const browser = await chromium.launch();
  const out = {};
  out.ok = await scenario(browser, [
    { status: 200, body: { success: false, error: 'Ein Schritt dieses Imports läuft bereits.', busy: true } },
    { status: 502, body: {} },
    'abort',
    progress(10),
    { status: 503, body: {} },
    'abort',
    progress(20),
    done,
  ]);
  out.fail = await scenario(browser, [{ status: 502, body: {} }, { status: 502, body: {} }, 'abort', { status: 504, body: {} }]);
  out.error = await scenario(browser, [progress(10), { status: 200, body: { success: false, error: 'Die Importdatei hat sich seit dem Start geändert (31 statt 30 Einträge).' } }]);
  await browser.close();
  process.stdout.write(JSON.stringify(out));
})().catch((e) => {
  process.stdout.write(JSON.stringify({ exception: String(e && e.stack || e) }));
  process.exit(1);
});
