// Browser-Teil der Suite analytics-consent (Audit 4.2.0, AP-17.2): echtes cookieconsent-init.js und cms-analytics.js in Chromium.
// Aufruf: node browser.cjs <CMS-Verzeichnis>. Die Seite wird unter http://consent.test/ aus dem Speicher ausgeliefert; Anfragen an
// fremde Hosts werden gezählt und abgebrochen. Ausgabe: eine JSON-Zeile mit den Messwerten je Schritt.
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const cms = process.argv[2];
const ORIGIN = 'http://consent.test';
const consentConfig = {
  position: 'bottom', primaryColor: '#3b82f6', bannerText: 'Test', acceptText: 'Akzeptieren', rejectText: 'Ablehnen',
  essentialText: 'Nur Essenzielle', policyUrl: '/datenschutz', imprintUrl: '/impressum', preferencesUrl: ORIGIN + '/cookie-einstellungen',
  categories: {
    necessary: { enabled: true, readOnly: true, services: [] },
    analytics: { enabled: false, readOnly: false, services: [] },
    marketing: { enabled: false, readOnly: false, services: [] },
  },
  sections: [
    { title: 'Essenzielle Cookies', description: 'immer aktiv' },
    { title: 'Analytics', description: 'Statistik', linkedCategory: 'analytics' },
    { title: 'Marketing', description: 'Werbung', linkedCategory: 'marketing' },
  ],
};
const analyticsConfig = { respectDnt: false, providers: {
  matomo: { category: 'analytics', url: 'https://stats.example.org/', siteId: '1', disableCookies: true },
  metaPixel: { category: 'marketing', id: '123456789' },
} };
// 4.4.2 (V50-29): dieselbe Seite mit Google-Anbietern unter /google (Consent Mode an) und /google-aus.
const google = (consentMode) => ({ respectDnt: false, consentMode, providers: { ga4: { category: 'analytics', id: 'G-ABC12345' }, gtm: { category: 'marketing', id: 'GTM-XY12Z' } } });
const html = (analyticsConfig) => '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><title>Consent</title>'
  + '<script type="application/json" id="cms-analytics-config">' + JSON.stringify(analyticsConfig) + '</script>'
  + '<script>window.CMS_COOKIECONSENT_CONFIG=' + JSON.stringify(consentConfig) + ';</script>'
  + '<script src="/cookieconsent-init.js" defer></script><script src="/cms-analytics.js" defer></script>'
  + '</head><body><main><p>Inhalt</p></main></body></html>';

(async () => {
  const browser = await chromium.launch();
  const context = await browser.newContext();
  const external = [];
  await context.route('**/*', (route) => {
    const url = new URL(route.request().url());
    if (url.origin !== ORIGIN) {
      external.push(url.host + url.pathname);
      return route.abort();
    }
    if (url.pathname.endsWith('.js')) {
      return route.fulfill({ contentType: 'application/javascript', body: fs.readFileSync(path.join(cms, 'assets/js', path.basename(url.pathname))) });
    }
    return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html(url.pathname === '/google' ? google(true) : (url.pathname === '/google-aus' ? google(false) : analyticsConfig)) });
  });
  const page = await context.newPage();
  // AP-16.3: Seitenfehler (vorher „Maximum call stack size exceeded“ ohne gespeicherte Entscheidung).
  const pageErrors = [];
  page.on('pageerror', (e) => pageErrors.push(String(e.message || e)));
  const cc = async () => {
    const c = (await context.cookies(ORIGIN)).find((x) => x.name === 'cc_cookie');
    return c ? JSON.parse(decodeURIComponent(c.value)).categories : null;
  };
  const names = async () => (await context.cookies(ORIGIN)).map((c) => c.name).sort();
  const settle = () => page.waitForTimeout(400);
  const out = {};

  await page.goto(ORIGIN + '/');
  await settle();
  out.ohne = { external: external.splice(0), banner: await page.locator('[data-cms-consent-button="accept-all"]').first().isVisible() };
  out.ohne.fehler = pageErrors.splice(0);
  out.ohne.prefs = await page.evaluate(() => window.CookieConsent.getUserPreferences());
  out.banner_links = await page.locator('.cmp-cookie-banner a[href]').evaluateAll((as) => as.map((a) => a.getAttribute('href')));

  await page.locator('[data-cms-consent-button="preferences"]').first().click();
  out.dialog = await page.locator('[data-cms-consent-checkbox]').evaluateAll((els) => els.map((e) => ({ slug: e.getAttribute('data-cms-consent-checkbox'), checked: e.checked, disabled: e.disabled })));
  out.dialog_links = await page.locator('.cmp-cookie-modal__meta a[href]').evaluateAll((as) => as.map((a) => a.getAttribute('href')));
  await page.locator('[data-cms-consent-button="save"]').first().click();
  await settle();
  out.speichern_ohne_aenderung = { cookie: await cc(), external: external.splice(0) };

  await page.locator('[data-cms-consent-button="preferences"]').first().click().catch(() => {});
  if (!(await page.locator('[data-cms-consent-checkbox="analytics"]').isVisible())) {
    await page.evaluate(() => window.CookieConsent.showPreferences());
  }
  const box = page.locator('[data-cms-consent-checkbox="analytics"]');
  out.statistik_waehlbar = await box.isEnabled();
  if (out.statistik_waehlbar) {
    await box.check();
    await page.locator('[data-cms-consent-button="save"]').first().click();
  } else {
    await page.evaluate(() => window.CookieConsent.acceptCategory(['necessary', 'analytics']));
  }
  await settle();
  out.statistik = { cookie: await cc(), external: external.splice(0) };

  await page.evaluate(() => { document.cookie = '_pk_id.1.abcd=x; path=/'; document.cookie = '_fbp=fb.1.2; path=/'; document.cookie = 'eigenes=1; path=/'; });
  let reloads = 0;
  page.on('framenavigated', (frame) => { if (frame === page.mainFrame()) reloads++; });
  await page.evaluate(() => window.CookieConsent.acceptCategory('necessary'));
  await page.waitForTimeout(1200);
  out.widerruf = { cookie: await cc(), cookies: await names(), neu_geladen: reloads, external: external.splice(0) };

  // Consent Mode: Reihenfolge und Inhalt der Befehle in dataLayer, je Schritt.
  const layer = () => page.evaluate(() => (window.dataLayer || []).map((e) => (e && typeof e.length === 'number' ? Array.from(e).map((v) => (v instanceof Date ? 'Date' : v)) : Object.keys(e))));
  await context.clearCookies();
  await page.goto(ORIGIN + '/google');
  await settle();
  out.cm_ohne = { layer: await page.evaluate(() => typeof window.dataLayer), external: external.splice(0) };
  await page.evaluate(() => window.CookieConsent.acceptCategory(['necessary', 'analytics']));
  await settle();
  out.cm_statistik = { layer: await layer(), external: external.splice(0) };
  await page.evaluate(() => window.CookieConsent.acceptCategory(['necessary', 'analytics', 'marketing']));
  await settle();
  out.cm_beides = { layer: await layer(), external: external.splice(0) };
  await page.goto(ORIGIN + '/google-aus');
  await settle();
  out.cm_aus = { layer: await layer(), external: external.splice(0) };
  await context.clearCookies();
  await page.goto(ORIGIN + '/google');
  await page.evaluate(() => window.CookieConsent.acceptCategory(['necessary', 'marketing']));
  await settle();
  out.cm_marketing = { layer: await layer(), external: external.splice(0) };

  console.log(JSON.stringify(out));
  await browser.close();
})().catch((e) => { console.error(String(e && e.stack || e)); process.exit(1); });
