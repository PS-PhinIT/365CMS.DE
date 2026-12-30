# 365CMS Projektdokumentation | Admin: Analysen & Tracking

> **Stand:** 2026-12-30 | **Version:** 4.4.3 | **Status:** Stable
> **Route:** `/admin/analytics` | **Capability:** `manage_settings` oder `view_analytics` | **CSRF-Aktion:** `admin_seo_suite` | **Core-Modul:** `seo`

## English (summary)

`/admin/analytics` is the analytics section of the SEO suite (`CMS/admin/seo-page.php` → `SeoSuiteModule` / `AnalyticsModule` → `CMS/admin/views/seo/analytics.php`). It shows first-party page views (`cms_page_views`, IP anonymised by `TrackingService`), top pages, visitors, Core Web Vitals (`cms_core_web_vitals`, collected via `POST /api/v1/analytics/web-vitals`) and feature usage. Action `save_analytics_settings` configures external tools (GA4, Matomo, Google Tag Manager, Meta Pixel) which `SeoAnalyticsRenderer` only loads after cookie consent. Since 3.5.6 the Google Search Console property and webmaster verification codes live in *SEO → Suchmaschinen* (`/admin/seo-search-engines`).

## Deutsch

### Kennzahlen

| Bereich | Quelle |
|---|---|
| Seitenaufrufe heute / gestern / Woche / Monat / gesamt | `cms_page_views` über `TrackingService` / `AnalyticsService::getVisitorStats()` |
| Verlauf nach Datum, Top-Seiten, eindeutige Besucher | `TrackingService::getPageViewsByDate()`, `getTopPages()`, `getUniqueVisitors()` |
| Core Web Vitals (LCP, CLS, INP u. a.) | `cms_core_web_vitals` über `CoreWebVitalsService::getDashboardSummary()` |
| Nutzung von Admin- und Mitglieder-Funktionen | `FeatureUsageService` (z. B. aufgerufene Admin-Seiten), nur mit Einwilligung in `analytics` |

Beiträge mit Veröffentlichungsdatum in der Zukunft werden in Auswertungen nicht als veröffentlicht gezählt.

### Erfassung im Frontend

- **Seitenaufrufe:** `TrackingService::trackPageView()` speichert Seite, Slug, Titel, Benutzer-ID, Session, Referrer, User-Agent und eine **anonymisierte IP** (IPv4: letztes Oktett genullt; IPv6: nur die ersten 48 Bit).
- **Web Vitals:** `CoreWebVitalsService::renderTrackingScript()` bindet ein kleines Skript ein, das Messwerte an `POST /api/v1/analytics/web-vitals` sendet. Stichprobenrate 1–100 % (`web_vitals_sample_rate`).
- **Einwilligung:** Beides läuft nur, wenn der Besucher im Consent-Banner die Kategorie `analytics` gewählt hat (`TrackingService::hasAnalyticsConsent()`, Cookie `cc_cookie`), für Gäste und Angemeldete gleich. Ist der Consent-Banner aus (*Recht & Datenschutz → Cookie-Manager*), wird nichts erfasst. Bis 4.2.0 galten Angemeldete pauschal als eingewilligt.
- **Funktionsnutzung:** `FeatureUsageService::trackFeatureUsage()` zählt aufgerufene Admin- und Mitglieder-Funktionen (Funktion, Bereich, Pfad, Datum, Anzahl, Sitzung, Benutzer-ID) ebenfalls nur mit Einwilligung in `analytics`, für Gäste und Angemeldete gleich. Bis 4.2.0 wurden Angemeldete ohne Einwilligung erfasst. Die Vorlage der Datenschutzerklärung (*Recht & Datenschutz → Rechtstexte*) enthält bei aktivem Consent-Banner den Abschnitt „9a. Statistik zur Nutzung von Funktionen“ mit der wirksamen Löschfrist (Standard 180 Tage, Filter `cms_feature_usage_retention_days`).

### Einstellungen (`save_analytics_settings`)

| Feld | Option | Validierung |
|---|---|---|
| Google Analytics 4 | `seo_analytics_ga4_id` | `G-…` |
| Matomo-URL / Site-ID | `seo_analytics_matomo_url`, `seo_analytics_matomo_site_id` | HTTPS-URL, Zahl |
| Google Tag Manager | `seo_analytics_gtm_id` | `GTM-…` |
| Meta-(Facebook-)Pixel | `seo_analytics_fb_pixel_id` | 5–20 Ziffern |
| Administratoren ausschließen | `seo_analytics_exclude_admins` | an/aus |
| „Do Not Track“ respektieren | `seo_analytics_respect_dnt` | an/aus |
| IP anonymisieren | `seo_analytics_anonymize_ip` | an/aus (GA4 `anonymize_ip`, Matomo ohne Cookies) |
| Google Consent Mode v2 | `seo_analytics_consent_mode` | an/aus, Standard an (seit 4.4.2) |
| Web Vitals erfassen / Stichprobe | `seo_analytics_web_vitals_enabled`, `seo_analytics_web_vitals_sample_rate` | an/aus, 1–100 |

Search-Console-Property (`seo_analytics_gsc_property`) und Verifizierungscodes der Webmaster-Tools werden seit 3.5.6 unter *SEO → Suchmaschinen* gepflegt ([SEO.md](SEO.md#suchmaschinen-adminseo-search-engines)); `save_analytics_settings` lässt sie unverändert.

### Google Consent Mode v2

Geladen werden GA4 und Tag Manager weiterhin erst nach der Einwilligung; vorher geht nichts an Google (bei Google „einfacher Modus“). Danach erfahren sie, welchen Kategorien der Besucher zugestimmt hat:

| Kategorie im Banner | Zwecke bei Google |
|---|---|
| Analyse | `analytics_storage` |
| Marketing | `ad_storage`, `ad_user_data`, `ad_personalization` |
| Funktional, Präferenzen | `functionality_storage`, `personalization_storage` |

`security_storage` ist immer erlaubt. Ohne Marketing ist `ads_data_redaction` gesetzt. Wer nur *Marketing* erlaubt, lädt den Tag Manager, `analytics_storage` bleibt dort aber verweigert: GA4-Tags im Container schreiben dann keine Cookies, melden Aufrufe aber weiter ohne Kennung an Google. Wer das nicht will, verlangt im Tag Manager bei diesen Tags unter *Einwilligungseinstellungen* zusätzlich `analytics_storage`.

### Datenschutz

- Externe Dienste werden von `SeoAnalyticsRenderer` **consent-gesteuert** und CSP-konform eingebunden: Matomo und GA4 gehören zur Kategorie *Analyse*, GTM und Meta-Pixel zur Kategorie *Marketing*. Ohne Zustimmung im Cookie-Banner wird nichts geladen (siehe [../legal/COOKIES.md](../legal/COOKIES.md)).
- Die interne Seitenaufruf-Statistik arbeitet mit anonymisierten IPs. Alte Einträge löscht der tägliche Löschlauf: Seitenaufrufe nach 365 Tagen, Web-Vitals nach 90 Tagen (Regeln `page_views` und `core_web_vitals`, *Recht & Datenschutz → Löschfristen*, [../legal/DATA-RETENTION.md](../legal/DATA-RETENTION.md)); zusätzlich bereinigt *Performance → Datenbank-Wartung* ([../performance/PERFORMANCE.md](../performance/PERFORMANCE.md)).
- Die Datenschutzerklärung muss die eingesetzten Dienste nennen ([../legal/LEGAL.md](../legal/LEGAL.md)).

### Verwandte Dokumente

[SEO.md](SEO.md) · [README.md](README.md) · [../dashboard/DASHBOARD.md](../dashboard/DASHBOARD.md)
