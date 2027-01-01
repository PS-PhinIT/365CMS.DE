# 365CMS Projektdokumentation | Admin: Cookie-Manager & Einwilligung

> **Stand:** 2027-01-01 | **Version:** 4.5.2 | **Status:** Stable
> **Route:** `/admin/cookie-manager` (Alt-Route `/admin/cookies`) | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_cookies` | **Core-Modul:** `legal`

## English (summary)

The cookie manager (`CMS/admin/cookie-manager.php` → `CMS/admin/modules/legal/CookieManagerModule.php` → `CMS/admin/views/legal/cookies.php`) maintains consent categories (`cms_cookie_categories`), services (`cms_cookie_services`) and banner settings. The frontend banner is rendered by `CMS\Services\CookieConsentService::render()` with the CMS's own script `CMS/assets/js/cookieconsent-init.js`; the decision is stored in the first-party cookie `cc_cookie`. The public page “Cookies and services” lives at `/cookies` and `/en/cookies` (4.5.2); `/cookie-einstellungen` and `/en/cookie-settings` redirect there. It lists the cookies set by the CMS itself (`Services\Cookies\CoreCookies`), the configured services and, with the banner on, the visitor's own choice. If a page, hub site, post, redirect or plugin already uses `/cookies`, it keeps that address and the cookie page stays at `/cookie-einstellungen`; the cookie manager says so. Plugins and themes report their own cookies through the filter `cms_cookie_entries`. Themes with their own template still receive the slug `cookie-einstellungen` and `consent_overview`; with the banner off, the core removes their buttons. The page states facts from the code and the settings, it makes no legal promise. Actions: `save_settings`, `save_category`, `delete_category`, `save_service`, `delete_service`, `import_curated_service`, `run_scan`.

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
| `cookie_matomo_*` | Matomo-Details: selbst gehostete URL, Site-ID, Hosting-Region, IP-Anonymisierung, ohne Cookies, DNT, Log-Aufbewahrung, DSGVO-Hinweis. `cookie_matomo_hosting_region_en` und `cookie_matomo_dsgvo_note_en` gelten für englische Seiten (4.5.2). Die Site-ID steht nicht mehr auf der öffentlichen Seite |
| `cookie_texts` | 4.5.2: Angaben zu Kategorien und Diensten, für die es keine eigene Spalte gibt (englischer Name und Beschreibung, Dauer, „Setzt keine Cookies“), als JSON |

### Ablauf im Frontend

1. `CookieConsentService::render()` gibt Stylesheet und `cookieconsent-init.js` aus (nur bei aktivem Modul `legal` und aktiviertem Consent; nie im Adminbereich).
2. Der Besucher wählt Kategorien; die Entscheidung wird als Cookie `cc_cookie` (Pfad `/`, `SameSite=Lax`, `Secure` unter HTTPS) gespeichert.
3. Server- und Clientseite fragen die Zustimmung ab: `CookieConsentService::hasConsentForCategory('analytics')` bzw. `hasConsentForService('youtube')`. `SeoAnalyticsRenderer` lädt GA4/Matomo/GTM/Pixel nur mit Zustimmung.
   Seit 4.4.2 erhalten GA4 und Tag Manager nach dem Laden den Stand der Einwilligung über den Google Consent Mode v2 ([ANALYTICS.md](../seo/ANALYTICS.md#google-consent-mode-v2)).
4. `/cookies` zeigt die Seite „Cookies und Dienste“ zum Ändern oder Widerrufen (siehe unten).
5. Widerruf: Nimmt der Besucher eine Kategorie zurück, deren Anbieter auf der Seite schon geladen ist, löscht `cms-analytics.js` dessen Cookies (Matomo `_pk_*`, Google `_ga*`, `_gid`, `_gat*`, `_gcl_*`, Meta `_fbp`, `_fbc`) und lädt die Seite neu. Seit 4.5.2 löscht `cookieconsent-init.js` außerdem alle Cookies und Einträge im Speicher des Browsers, die bei Diensten der abgelehnten Kategorien eingetragen sind, sofort und bei jedem weiteren Aufruf. Cookies fremder Domains und solche mit `HttpOnly` kann ein Skript nicht löschen. Cookies aus Kategorien, die als nötig markiert sind, bleiben.

Im Dialog „Auswahl anpassen“ sind optionale Kategorien nicht vorausgewählt; „Auswahl speichern“ ohne Änderung speichert nur die notwendigen Cookies.

### Seite „Cookies und Dienste“ (4.5.2)

Adresse: `/cookies`, englisch `/en/cookies`. Die Seite ist immer da, auch bei ausgeschaltetem Modul „Recht“.

| Zustand | Was Besucher sehen |
|---|---|
| Banner an | Eigene Auswahl mit Datum, „Auswahl ändern“ und „Einwilligung widerrufen“, alle Cookies, Dienste und Kategorien |
| Banner aus | Den Satz, dass es nichts auszuwählen gibt, dazu Dienste und Cookies. Keine Knöpfe |
| Modul „Recht“ aus oder Cookie-Manager nie geöffnet | Nur die Cookies des CMS und den Link zur Datenschutzerklärung, wenn eine veröffentlicht ist |
| Ohne JavaScript | Alle Angaben; statt der Knöpfe ein Hinweis, dass die Auswahl JavaScript braucht |

Zeigt das Standard-Theme ohne den Cookie-Banner des CMS seinen eigenen Hinweis, steht statt des Satzes da, dass er keine Dienste schaltet und sich nur merkt, dass er gesehen wurde.

Jede Zeile nennt Name, Zweck, wer das Cookie setzt, Dauer und ob es nötig oder freiwillig ist. Leere Kategorien, Kürzel und die Nummer der Matomo-Website stehen nicht auf der Seite. Die Angaben kommen aus dem Code und aus deinen Einträgen. Sie sind keine rechtliche Zusage, und fremde Cookies erkennt das CMS nicht sicher.

**Cookies des CMS** stehen in `Services\Cookies\CoreCookies`:

| Name | Zweck | Dauer |
|---|---|---|
| `PHPSESSID` | Sitzung für Anmeldung und Formulare | bis der Browser schließt; mit „Angemeldet bleiben“ nach Einstellung, Vorgabe 30 Tage |
| `cms_device` | bindet die Anmeldung an den Browser | 2 Stunden, verlängert sich |
| `cms_known_device` | erkennt Geräte für die Nachricht bei neuen Geräten; entfällt, wenn das ausgeschaltet ist | 1 Jahr |
| `cc_cookie` | Auswahl im Banner; nur mit Banner | `cookie_lifetime_days`, Vorgabe 182 Tage |
| `cc-draft:*` (Speicher des Browsers) | angefangene Texte im Forum; nur mit Forum | 30 Tage |
| `cms-upload` (Speicher des Browsers) | Stand eines laufenden Uploads; nur bei eingeschalteter Upload-Seite | bis der Tab geschlossen wird |

Einträge, die nur in der Verwaltung und in den Editoren entstehen, stehen nicht auf der Seite. Die Testgruppe `cookie-page` vergleicht die Liste mit dem Quelltext: Ein neues `setcookie()` oder ein neuer Zugriff auf `localStorage` ohne Eintrag lässt sie scheitern.

**Adressen.** `/cookie-einstellungen`, `/en/cookie-einstellungen`, `/cookie-settings` und `/en/cookie-settings` leiten mit 301 um. Links auf die frühere Adresse in Menüs bekommen beim Anzeigen die gültige. Liegt unter `/cookies` schon etwas Eigenes (Seite, Hub-Site, Beitrag ohne Ordner, Weiterleitung, Startseite, Plugin), bleibt es dort, und „Cookies und Dienste“ steht in allen Sprachen weiter unter `/cookie-einstellungen`. Der Cookie-Manager meldet das. Wird die Adresse frei, zieht die Seite um. Die Option `cookie_page_conflict` merkt sich den Stand, damit Menüs und Seitenfuß keine Abfrage brauchen; sie wird beim Speichern und Löschen von Inhalten, beim Umschalten von Plugins und täglich im Cron erneuert. Ob `/cookies` belegt ist, prüft der Aufruf selbst immer frisch.

**Mehrere Domains.** Die Auswahl gilt für den Browser und die aufgerufene Domain. Die Seite sagt das, und Links auf sie bleiben auf dieser Domain.

**Im Cookie-Manager** öffnest du unter „Seite ‚Cookies und Dienste‘“ je Zustand eine Vorschau (`?cookie_preview=banner`, `info` oder `basic`; nur mit `manage_settings`). Gewarnt wird bei freiwilligen Diensten ohne Banner, Diensten ohne Angaben zu Cookies, Diensten, die unter SEO → Analytics laufen, aber nicht in der Liste stehen, und wenn die letzte Suche fehlt oder älter als 90 Tage ist. Besucher sehen diese Warnungen nicht.

**Eigene Texte je Sprache.** Kategorien und Dienste haben Felder für Name und Beschreibung auf Englisch, Dienste dazu die Dauer. Ohne englischen Text steht auf `/en/cookies` der deutsche.

**Themes.** Ohne eigene Vorlage zeigt das Theme die Seite wie jede andere. Eine Vorlage erkennt sie wie bisher an `content_type` `cookie_consent` und `slug` `cookie-einstellungen` und bekommt in `consent_overview` fertige Daten: `state` (`banner`, `info` oder `basic`), `enabled`, `categories` (je mit `services`, seit 4.5.2 auch `cookies` und `lang`), `cookies`, `service_count`, `policy_url`, `preferences_url`, `updated_at` (leer, wenn die letzte Suche älter als 90 Tage ist) und `matomo`. Ist der Banner aus, entfernt der Core Knöpfe mit `data-cms-consent-action` und ersetzt den Text in `data-cms-consent-status-text`, `data-cms-consent-status-detail` und `data-cms-consent-category-status`.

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

Eigene Cookies meldest du über den Filter `cms_cookie_entries` ([HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)):

```php
\CMS\Hooks::addFilter('cms_cookie_entries', static function (array $entries, string $locale): array {
    $entries[] = [
        'name' => 'shop_cart',
        'purpose' => $locale === 'en' ? 'Keeps your cart.' : 'Merkt sich deinen Warenkorb.',
        'provider' => 'Shop',
        'duration' => $locale === 'en' ? '7 days' : '7 Tage',
        'required' => true,
    ];

    return $entries;
}, 10, 2);
```

### Verwandte Dokumente

[README.md](README.md) · [LEGAL.md](LEGAL.md) · [../seo/ANALYTICS.md](../seo/ANALYTICS.md)
