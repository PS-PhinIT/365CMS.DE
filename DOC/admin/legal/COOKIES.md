# 365CMS Projektdokumentation | Admin: Cookie-Manager & Einwilligung

> **Stand:** 2027-01-01 | **Version:** 4.5.1 | **Status:** Stable
> **Route:** `/admin/cookie-manager` (Alt-Route `/admin/cookies`) | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_cookies` | **Core-Modul:** `legal`

## English (summary)

The cookie manager (`CMS/admin/cookie-manager.php` → `CMS/admin/modules/legal/CookieManagerModule.php` → `CMS/admin/views/legal/cookies.php`) maintains consent categories (`cms_cookie_categories`), services (`cms_cookie_services`) and banner settings. The frontend banner is rendered by `CMS\Services\CookieConsentService::render()` with the CMS's own script `CMS/assets/js/cookieconsent-init.js`; the decision is stored in the first-party cookie `cc_cookie`. Visitors can change their choice at `/cookie-einstellungen`. Actions: `save_settings`, `save_category`, `delete_category`, `save_service`, `delete_service`, `import_curated_service`, `run_scan`.

## Deutsch

### Kategorien

| Slug | Name | Pflicht | Reihenfolge |
|---|---|---|---|
| `necessary` | Essenziell | ja (nicht abwählbar) | 0 |
| `functional` | Funktional | nein | 10 |
| `analytics` | Analytics | nein | 20 |
| `marketing` | Marketing | nein | 30 |
| `external_media` | Externe Medien | nein | 40 |

Eigene Kategorien: Name, Slug, Beschreibung, Pflicht, aktiv, Sortierung, optionale Skripte (`save_category` / `delete_category`).

### Dienste

Ein Dienst gehört zu einer Kategorie und beschreibt Anbieter, Zweck, gesetzte Cookies (`cookie_names`) und optional einen Code-Schnipsel (`code_snippet`), der erst nach Zustimmung ausgeführt wird.

**Kuratierte Dienste** (`import_curated_service`): Google Analytics, Google Tag Manager, Matomo (auch als selbst gehostete Variante), Facebook Pixel, LinkedIn Insight Tag, YouTube, Vimeo, Google Maps, HubSpot sowie „365CMS Kernfunktionen“ (essenziell).

Seit 4.5.1 löschst Du mehrere Kategorien (`bulk_categories`) oder Services (`bulk_services`) auf einmal ([Mehrfachauswahl](../BULK-ACTIONS.md)). Pflicht-Kategorien und essenzielle Services sind gesperrt, Kategorien mit Services bleiben stehen.

### Scanner (`run_scan`)

Durchsucht `CMS/themes/`, `CMS/includes/` und `CMS/assets/js/` sowie die Analytics-Einstellungen nach bekannten Mustern (z. B. `google-analytics.com`, `_paq`, `youtube.com/embed`) und schlägt passende kuratierte Dienste mit Fundstelle vor.

### Banner-Einstellungen (`save_settings`)

| Option | Bedeutung |
|---|---|
| `cookie_consent_enabled` (Fallback `cookie_banner_enabled`) | Consent-Banner aktiv |
| `cookie_banner_position`, `cookie_banner_theme` | Position und Darstellung (`light` oder `dark`; Standard hell) |
| `cookie_banner_text`, `cookie_essential_text` | Texte |
| `cookie_accept_text`, `cookie_reject_text` | Button-Beschriftungen |
| `cookie_banner_text_en`, `cookie_accept_text_en`, `cookie_reject_text_en`, `cookie_essential_text_en` | dieselben Texte für Seiten unter `/en` (seit 4.4.6). Leer: der eigene Text, sonst die englische Vorgabe |
| `cookie_policy_url` | Link zur Datenschutzerklärung. Seit 4.3.6 gilt er nur, wenn er extern ist (`https://…`) oder auf eine veröffentlichte Seite zeigt; sonst verlinkt der Banner die unter *Einstellungen → Rechtstexte* zugeordnete, veröffentlichte Datenschutzerklärung (`privacy_page_id`, `Legal\LegalPageLinks::privacyUrl()`) und ohne eine solche gar nicht (vorher fest `/datenschutz`, auf frischen Installationen eine 404-Seite). Ein leeres (oder ungültiges) Feld speichert seit 4.3.6 einen leeren Wert (= zugeordnete Datenschutzerklärung) statt `/datenschutz`. Die Zuordnung der Datenschutzerklärung setzt `cookie_policy_url` und seit 4.3.6 auch `forms.privacy_url` |
| `cookie_lifetime_days` | Gültigkeit der Entscheidung in Tagen (1–365, Standard 182); danach fragt der Banner erneut |
| `cookie_matomo_*` | Matomo-Details: selbst gehostete URL, Site-ID, Hosting-Region, IP-Anonymisierung, ohne Cookies, DNT, Log-Aufbewahrung, DSGVO-Hinweis |

### Ablauf im Frontend

1. `CookieConsentService::render()` gibt Stylesheet und `cookieconsent-init.js` aus (nur bei aktivem Modul `legal` und aktiviertem Consent; nie im Adminbereich).
2. Der Besucher wählt Kategorien; die Entscheidung wird als Cookie `cc_cookie` (Pfad `/`, `SameSite=Lax`, `Secure` unter HTTPS) gespeichert.
3. Server- und Clientseite fragen die Zustimmung ab: `CookieConsentService::hasConsentForCategory('analytics')` bzw. `hasConsentForService('youtube')`. `SeoAnalyticsRenderer` lädt GA4/Matomo/GTM/Pixel nur mit Zustimmung.
   Seit 4.4.2 erhalten GA4 und Tag Manager nach dem Laden den Stand der Einwilligung über den Google Consent Mode v2 ([ANALYTICS.md](../seo/ANALYTICS.md#google-consent-mode-v2)).
4. `/cookie-einstellungen` zeigt die Einstellungsseite zum Ändern oder Widerrufen.
5. Widerruf: Nimmt der Besucher eine Kategorie zurück, deren Anbieter auf der Seite schon geladen ist, löscht `cms-analytics.js` dessen Cookies (Matomo `_pk_*`, Google `_ga*`, `_gid`, `_gat*`, `_gcl_*`, Meta `_fbp`, `_fbc`) und lädt die Seite neu.

Im Dialog „Auswahl anpassen“ sind optionale Kategorien nicht vorausgewählt; „Auswahl speichern“ ohne Änderung speichert nur die notwendigen Cookies.

### Einbettungen mit Einwilligung (Externe Medien)

Editor.js-Einbettungen fremder Anbieter gibt der Server nie als `<iframe>` aus, sondern als Platzhalter mit Anbieterhinweis, Schaltfläche „Video laden“ bzw. „Karte laden“ und Link zum Anbieter (`CMS\Services\EditorJs\EmbedConsent`). Erst `CMS/assets/js/cms-embed-consent.js` setzt das `<iframe>`:

- nach einem Klick auf die Schaltfläche, nur für diese Einbettung und diesen Seitenaufruf,
- oder für alle Einbettungen, wenn im Banner die Kategorie `external_media` (bzw. der Dienst des Anbieters, z. B. `youtube`) gewählt ist. Bei aktivem Banner bietet der Platzhalter dafür „Externe Medien künftig ohne Rückfrage laden“ an; ein Widerruf entfernt die so geladenen Einbettungen wieder.

Eingebettet wird nur in der datensparsamen Form: YouTube über `www.youtube-nocookie.com`, Vimeo mit `dnt=1`, Google Maps über `www.google.com/maps/embed`. Seit 4.4.0 kommen Dailymotion, Twitch, Wistia, Loom, TikTok, Facebook-Videos und eingetragene PeerTube- und SharePoint-Server hinzu ([VIDEO.md](../pages-posts/VIDEO.md)). Die CSP erlaubt in `frame-src` genau die Hosts dieses Katalogs (`EditorJs\EmbedProviders`) neben der eigenen Website; der Cookie-Manager führt je Anbieter einen Dienst. Andere Dienste (CodePen, X, Instagram usw.) erscheinen als Link. Dasselbe gilt für `<iframe>` dieser Anbieter in einem HTML-Block. Ist der Consent-Banner aus, bleibt die Zwei-Klick-Lösung; ohne Kategorie `external_media` fehlt nur die Option „künftig ohne Rückfrage“.

### Plugin- und Theme-Integration

```php
$consent = \CMS\Services\CookieConsentService::getInstance();
if ($consent->hasConsentForService('google_maps', 'external_media')) {
    // Karte direkt einbetten
} else {
    // Platzhalter mit Hinweis „Externe Medien zulassen“
}
```

### Verwandte Dokumente

[README.md](README.md) · [LEGAL.md](LEGAL.md) · [../seo/ANALYTICS.md](../seo/ANALYTICS.md)
