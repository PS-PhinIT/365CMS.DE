/**
 * Browserteil von `teile/importer.php`: Meldungen beim Upload (importer.js) und Platzhalter in der SEO-Vorschau
 * (admin-seo-meta.js). Der Server ist simuliert. Aufruf: node importer-ui.cjs <importer.js> <admin-seo-meta.js>; Ausgabe JSON.
 */
'use strict';

const fs = require('fs');
const { chromium } = require('playwright');

const importer = `<!doctype html><meta charset="utf-8"><form id="js-import-form" data-max-upload-bytes="1000"><input type="file" id="wxr_file" name="wxr_file"></form>
<button id="js-btn-upload" disabled></button><div id="js-import-notice" hidden></div><script>${fs.readFileSync(process.argv[2], 'utf8')}</script>`;
const config = JSON.stringify({ siteName: 'Firma', titleSeparator: '|', contexts: [{ key: 'homepage', title: 'Firma', description: '', url: '/' }] });
const seo = `<!doctype html><meta charset="utf-8"><textarea id="seoMetaPreviewConfig">${config}</textarea>
<input id="seoHomepageTitle" value="%sitename% %page% %sep% %sitedesc%"><input id="seoHomepageDescription" value="%sitedesc% 100 % %sitename%">
<input id="seoSiteTitleFormat" value="%title% %sep% Ende"><input id="seoTitleSeparator" value="|">
<b data-seo-preview-bind="serp-title"></b><i data-seo-preview-bind="serp-description"></i><script>${fs.readFileSync(process.argv[3], 'utf8')}</script>`;

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage();
  let answer = {};
  let posts = 0;
  await page.route('http://importer.test/**', (route) => {
    if (route.request().method() === 'POST') {
      posts++;
      return route.fulfill(answer);
    }
    return route.fulfill({ status: 200, contentType: 'text/html', body: route.request().url().endsWith('/seo') ? seo : importer });
  });
  const upload = async (size, response) => {
    answer = response;
    await page.goto('http://importer.test/');
    await page.setInputFiles('#wxr_file', { name: 'a.xml', mimeType: 'text/xml', buffer: Buffer.alloc(size, 'x') });
    await page.click('#js-btn-upload');
    await page.waitForSelector('#js-import-notice:not([hidden])');
    return page.textContent('#js-import-notice');
  };
  const out = {
    json: await upload(10, { status: 413, contentType: 'application/json', body: JSON.stringify({ success: false, error: 'Grenze <b>8 MB</b>' }) }),
    html: await upload(10, { status: 413, contentType: 'text/html', body: '<h1>413</h1>' }),
  };
  posts = 0;
  out.local = await upload(2000, {});
  out.sent = posts;
  await page.goto('http://importer.test/seo');
  out.title = await page.textContent('[data-seo-preview-bind="serp-title"]');
  out.description = await page.textContent('[data-seo-preview-bind="serp-description"]');
  await browser.close();
  process.stdout.write(JSON.stringify(out));
})().catch((e) => {
  process.stdout.write(JSON.stringify({ exception: String((e && e.stack) || e) }));
  process.exit(1);
});
