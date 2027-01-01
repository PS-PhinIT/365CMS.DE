# 365CMS Projektdokumentation | Theme: JavaScript

> **Stand:** 2027-01-01 | **Version:** 4.5.1 | **Referenz-Theme:** `cms-default` 1.3.0

## English (summary)

Theme JavaScript must be external, deferred and compatible with the strict CSP (nonce-based `script-src`, Trusted Types, no inline handlers, no `eval`). `cms-default` ships one file, `js/theme.js` (vanilla JS, no dependencies), loaded in `before_footer` with a version query (`?v=1.2.0`) or through `AssetOptimizerService` when minification is enabled. Core scripts for consent, analytics, web vitals, PhotoSwipe and site tables are injected by the core via `head`/`body_end`.

## Deutsch

### Einbindung

```php
// functions.php (vereinfacht)
\CMS\Hooks::addAction('before_footer', static function (): void {
    $src = MERIDIAN_THEME_URL . '/js/theme.js?v=' . MERIDIAN_THEME_VERSION;
    echo '<script src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" defer></script>';
}, 10);
```

- Externe Dateien brauchen kein Nonce (Quelle `'self'`), Inline-Skripte schon: `<script <?= \CMS\Security::instance()->nonceAttr() ?>>`.
- *Einstellungen → Performance → Einstellungen → Ladeverhalten* kann Skripte verzögern (4.4.0): Sie laden erst nach einer Eingabe oder einer Wartezeit, also oft nach `DOMContentLoaded`. Ein Skript, das dafür taugen soll, prüft `document.readyState`, statt nur auf das Ereignis zu warten.
- Mit `perf_minify_js = 1` liefert `AssetOptimizerService::getAssetUrl()` eine minifizierte Variante.
- Daten an Skripte über `data-*`-Attribute oder JSON in `<script type="application/json" …nonce>` übergeben, nicht über Inline-Code.

### Funktionen von `cms-default/js/theme.js`

| Bereich | Verhalten | Auslöser im Markup |
|---|---|---|
| Suche | Typ- und Sortierauswahl schicken das Formular sofort ab | `data-search-autosubmit` |
| Mobile Navigation | Öffnen/Schließen, Escape, Fokus; der Rest der Seite ist bei offenem Menü `inert` | `#navToggle`, `#mobileNavPanel` |
| Untermenüs | setzt `aria-haspopup="true"` und `aria-expanded` am Link des Menüpunkts (offen bei Zeiger oder Tastaturfokus); Escape schließt das Untermenü und setzt den Fokus auf den Menüpunkt. Ohne Skript öffnet CSS das Untermenü bei `:hover` und `:focus-within` | `.nav-group` mit `.nav-dropdown` im Header |
| Escape | schließt nur, was offen ist (Mobilmenü bzw. Header-Suche); den Fokus setzt es nur dann auf den Menü- bzw. Suchknopf, wenn er im geschlossenen Menü bzw. in der Suche war. In Formularfeldern bleibt der Fokus, wo er ist, auch wenn die Header-Suche noch offen war (sie schließt dann) (seit 4.3.6) | – |
| Header-Suche | Suchleiste ein-/ausblenden | `#searchToggle`, `#headerSearch` |
| Passwort-Anzeige | Sichtbarkeit umschalten (Theme-Loginseiten) | `.form-password-toggle` |
| Nach oben | Button nach Scrollen einblenden; weiches Scrollen nur ohne `prefers-reduced-motion: reduce` | `#scrollTop` |
| Sprunglink und Anker | scrollt unter den Header, setzt den Fokus auf das Ziel (ohne Fokusreihenfolge: `tabindex="-1"`) und den Hash per `history.replaceState`; weiches Scrollen nur ohne `prefers-reduced-motion: reduce` (seit 4.3.6, WCAG 2.4.1) | `.skip-link`, interne Anker `a[href^="#"]` |

Seit 4.3.6 enthält `theme.js` keinen Code mehr für Markup, das das Theme nicht ausgibt (Dropdowns `.nav-item.has-dropdown`, `#site-header`, Teilen-Knopf `.share-btn--copy`, eigener Cookie-Banner `#cookieBanner`, `data-src`-Nachladen, Lesefortschritt `#readingProgress`). Den Cookie-Hinweis des Themes (`#cms-cookie-bar`) steuert sein eigenes Inline-Skript in `functions.php`, den zentralen Consent der Core.

### Skripte des Cores im Frontend

| Skript | Zweck | Bedingung |
|---|---|---|
| `assets/dompurify/purify.min.js` + `assets/js/cms-csp-runtime.js` (über `cms_csp_runtime_tags()`) | DOMPurify und Trusted-Types-Policies, erlaubte Skript-Ursprünge | immer, als erste Skripte |
| `assets/js/cookieconsent-init.js` | Consent-Banner, Cookie `cc_cookie` | Modul `legal` + Consent aktiv |
| `assets/js/cms-analytics.js` | consent-gesteuertes Laden von Matomo/GA4/GTM/Pixel, Google Consent Mode v2 | Analytics konfiguriert |
| `assets/js/web-vitals.js` | Core Web Vitals an `/api/v1/analytics/web-vitals` | Web Vitals aktiv |
| `assets/js/photoswipe-init.js` | Lightbox für Galerien/Hub-Seiten | Inhalt mit Galerie |
| `assets/js/site-tables.js` | Suche/Sortierung/Paginierung von Tabellen | Seite mit `[site-table]` |
| `assets/js/cms-embed-consent.js` | setzt das `iframe` der Editor.js-Einbettungen nach Klick oder Einwilligung „Externe Medien“ (seit 4.2.17) | Seite mit Einbettung |
| `assets/js/timeline.js`, `assets/js/incidents.js` | Einblenden, Fortschrittslinie bzw. Filter der Blöcke „Zeitleiste“ und „Vorfallsanzeige“; Laufzeitwerte über das CSSOM, ohne `style`-Attribute | Seite mit dem Block |

### Regeln

1. Keine `style`-Attribute per `setAttribute('style', …)` oder `innerHTML` (CSP `style-src-attr`); Laufzeitwerte über `element.style.setProperty()` oder Klassen setzen.
2. Kein `innerHTML` mit ungeprüften Daten: DOM-APIs (`textContent`, `createElement`) oder Trusted-Types-Policies (`cms365`, `sanitize-html`, `dompurify`) nutzen.
3. Keine `onclick=`-Attribute; Ereignisse per `addEventListener`.
4. Keine externen CDNs ohne Freigabe (`Security::allowCspSources()`) und Consent.
5. Fetch-Aufrufe mit `credentials: 'same-origin'`; schreibende Requests mit CSRF-Token.
6. Progressive Enhancement: Seiten müssen ohne JavaScript benutzbar bleiben (Navigation, Formulare).

### Verwandte Dokumente

[THEME-DEVELOPMENT.md](THEME-DEVELOPMENT.md) · [../core/SECURITY.md](../core/SECURITY.md) · [../assets/js/README.md](../assets/js/README.md)
