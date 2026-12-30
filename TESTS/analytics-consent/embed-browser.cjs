// Browser-Teil der Suite analytics-consent (Audit 4.2.0, AP-17 INFO-4 und AP-16.3): Einbettungen mit Einwilligung in Chromium.
// Aufruf: node embed-browser.cjs <CMS-Verzeichnis> <JSON-Datei>. Die JSON-Datei erzeugt run.php: Platzhalter-HTML aus
// EmbedConsent::placeholder() und die frame-src-Quellen. Ausgeliefert wird unter http://consent.test/ mit erzwungener CSP samt
// Trusted Types (wie Security::getBaseCspDirectives()), DOMPurify, cms-csp-runtime.js, cookieconsent-init.js und
// cms-embed-consent.js. Anfragen an fremde Hosts werden gezählt und abgebrochen. Ausgabe: eine JSON-Zeile je Schritt.
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const cms = process.argv[2];
const input = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
const ORIGIN = 'http://consent.test';
const NONCE = 'embedtestnonce';
const csp = [
  "default-src 'self'",
  `script-src 'self' 'nonce-${NONCE}'`,
  `style-src 'self' 'nonce-${NONCE}'`,
  "img-src 'self' data:",
  "frame-src 'self' " + input.frameSources.join(' '),
  "object-src 'none'",
  "base-uri 'self'",
  'trusted-types cms365 default sanitize-html dompurify',
  "require-trusted-types-for 'script'",
].join('; ');
const consentConfig = {
  position: 'bottom', primaryColor: '#3b82f6', bannerText: 'Test', acceptText: 'Akzeptieren', rejectText: 'Ablehnen',
  essentialText: 'Nur Essenzielle', policyUrl: '/datenschutz', imprintUrl: '/impressum', preferencesUrl: ORIGIN + '/cookie-einstellungen',
  categories: {
    necessary: { enabled: true, readOnly: true, services: [] },
    analytics: { enabled: false, readOnly: false, services: [] },
    external_media: { enabled: false, readOnly: false, services: [] },
  },
  sections: [
    { title: 'Essenzielle Cookies', description: 'immer aktiv' },
    { title: 'Analytics', description: 'Statistik', linkedCategory: 'analytics' },
    { title: 'Externe Medien', description: 'Videos und Karten', linkedCategory: 'external_media' },
  ],
};
const page = (body) => '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><title>Einbettungen</title>'
  + `<script src="/assets/dompurify/purify.min.js" nonce="${NONCE}"></script>`
  + `<script src="/assets/js/cms-csp-runtime.js" nonce="${NONCE}"></script>`
  + `<script nonce="${NONCE}">window.CMS_COOKIECONSENT_CONFIG=` + JSON.stringify(consentConfig) + ';</script>'
  + `<script src="/assets/js/cookieconsent-init.js" nonce="${NONCE}" defer></script>`
  + `<script src="/assets/js/cms-embed-consent.js" data-cms-embed-allowed="${JSON.stringify(input.allowed).replace(/&/g, '&amp;').replace(/"/g, '&quot;')}" nonce="${NONCE}" defer></script>`
  + '<link rel="stylesheet" href="/assets/css/editorjs-content.css">'
  + '</head><body><main>' + body + '</main></body></html>';

(async () => {
  // Ein nicht erreichbarer Proxy hält Vorverbindungen des Browsers vom Netz fern; Anfragen beantwortet context.route().
  const browser = await chromium.launch({ proxy: { server: 'http://127.0.0.1:9' } });
  const context = await browser.newContext();
  const external = [];
  await context.addInitScript(() => {
    window.__violations = [];
    document.addEventListener('securitypolicyviolation', (e) => {
      window.__violations.push(e.violatedDirective + ' ' + (e.blockedURI || ''));
    });
  });
  await context.route('**/*', (route) => {
    const url = new URL(route.request().url());
    if (url.origin !== ORIGIN) {
      external.push(url.host + url.pathname);
      return route.abort();
    }
    if (url.pathname.startsWith('/assets/')) {
      const file = path.join(cms, path.normalize(url.pathname).replace(/^[/\\]+/, ''));
      const type = file.endsWith('.css') ? 'text/css' : 'application/javascript';
      return route.fulfill({ contentType: type, body: fs.readFileSync(file) });
    }
    const body = url.pathname === '/kontrolle' ? input.control : input.placeholders;
    return route.fulfill({ contentType: 'text/html; charset=utf-8', headers: { 'Content-Security-Policy': csp }, body: page(body) });
  });
  const tab = await context.newPage();
  const errors = [];
  tab.on('pageerror', (e) => errors.push(String(e.message || e)));
  tab.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()); });
  const settle = () => tab.waitForTimeout(400);
  const cc = async () => {
    const c = (await context.cookies(ORIGIN)).find((x) => x.name === 'cc_cookie');
    return c ? JSON.parse(decodeURIComponent(c.value)).categories : null;
  };
  // Abgebrochene Anfragen an fremde Hosts melden sich in der Konsole als Ladefehler; das ist gewollt und kein Seitenfehler.
  const pageErrors = () => errors.splice(0).filter((m) => !/Failed to load resource|ERR_FAILED/.test(m));
  const frames = () => tab.locator('iframe').evaluateAll((els) => els.map((e) => ({ src: e.getAttribute('src'), via: e.getAttribute('data-cms-embed-frame') })));
  const state = async () => ({
    external: external.splice(0).sort(),
    frames: await frames(),
    placeholders: await tab.locator('[data-cms-embed]:not([hidden])').count(),
    violations: await tab.evaluate(() => window.__violations.splice(0)),
    errors: pageErrors(),
    cookie: await cc(),
  });
  const out = {};

  await tab.goto(ORIGIN + '/');
  await settle();
  out.vorher = await state();
  out.vorher.remember = await tab.locator('[data-cms-embed-remember]').count();
  out.vorher.prefs = await tab.evaluate(() => (window.CookieConsent && typeof window.CookieConsent.getUserPreferences === 'function'
    ? window.CookieConsent.getUserPreferences() : 'keine API'));

  await tab.locator('[data-cms-embed-service="youtube"] [data-cms-embed-load]').click();
  await settle();
  out.klick = await state();

  await tab.reload();
  await settle();
  out.neu = await state();

  await tab.locator('[data-cms-embed-service="vimeo"] [data-cms-embed-remember]').check();
  await tab.locator('[data-cms-embed-service="vimeo"] [data-cms-embed-load]').click();
  await settle();
  out.einwilligung = await state();

  await tab.reload();
  await settle();
  out.automatisch = await state();

  await tab.evaluate(() => window.CookieConsent.acceptCategory('necessary'));
  await settle();
  out.widerruf = await state();

  // Kontrolle der Messung: ein iframe im Server-HTML lädt schon ohne Klick beim Anbieter.
  await tab.goto(ORIGIN + '/kontrolle');
  await settle();
  out.kontrolle = await state();

  console.log(JSON.stringify(out));
  await browser.close();
})().catch((e) => { console.error(String(e && e.stack || e)); process.exit(1); });
