# 365CMS Projektdokumentation | Admin: SEO

> **Stand:** 2027-01-01 | **Version:** 4.5.2 | **Status:** Stable

## English (summary)

This folder documents the admin area **SEO**. The group is controlled by the core module `seo` (`/admin/modules`); all pages require `manage_settings` (analytics also accepts `view_analytics`).

## Deutsch

| Menüpunkt | Route | Dokument |
|---|---|---|
| SEO-Dashboard | `/admin/seo-dashboard` | [SEO.md](SEO.md) |
| Analysen | `/admin/analytics` | [ANALYTICS.md](ANALYTICS.md) |
| SEO-Prüfung | `/admin/seo-audit` | [SEO.md](SEO.md#seiten-und-aktionen) |
| Meta-Daten | `/admin/seo-meta` | [SEO.md](SEO.md#meta-daten-adminseo-meta) |
| Soziale Medien | `/admin/seo-social` | [SEO.md](SEO.md#social-adminseo-social) |
| Strukturierte Daten | `/admin/seo-schema` | [SEO.md](SEO.md#strukturierte-daten-adminseo-schema) |
| Sitemap & robots.txt | `/admin/seo-sitemap` | [SEO.md](SEO.md#sitemap-adminseo-sitemap) |
| Suchmaschinen (IndexNow, Google, Webmaster-Verifizierung) | `/admin/seo-search-engines` | [SEO.md](SEO.md#suchmaschinen-adminseo-search-engines) |
| Technisches SEO | `/admin/seo-technical` | [SEO.md](SEO.md#technisches-seo-adminseo-technical) |
| Broken Link Checker | `/admin/seo-broken-links` | [BROKEN-LINKS.md](BROKEN-LINKS.md) |
| Interne Links | `/admin/seo-internal-links` | [INTERNAL-LINKS.md](INTERNAL-LINKS.md) |
| Weiterleitungen | `/admin/redirect-manager` | [REDIRECTS.md](REDIRECTS.md) |
| 404-Monitor | `/admin/not-found-monitor` | [REDIRECTS.md](REDIRECTS.md#404-monitor-adminnot-found-monitor) |

Die Alt-Route `/admin/seo` leitet auf `/admin/seo-dashboard` um. Alle SEO-Seiten teilen sich die Unternavigation `views/seo/subnav.php`.

### Öffentliche SEO-Endpunkte

| URL | Inhalt |
|---|---|
| `/sitemap.xml` | XML-Sitemap (+ optional Bild-/News-Sitemap) |
| `/robots.txt` | aus der SEO-Suite gepflegt |
| `/llms.txt` | Übersicht für KI-Assistenten, ab Werk aus |
| `/sitemap` | HTML-Sitemap des Themes (Vorlage `sitemap.php`; `cms-default` listet Seiten, Kategorien, Schlagwörter und die neuesten 100 Beiträge in der Seitensprache) |
| `/feed` | RSS-Feed der Beiträge |
| `/<indexnow-key>.txt` | IndexNow-Schlüsseldatei (physisch im Web-Root oder dynamisch ausgeliefert) |
| `/security.txt`, `/.well-known/security.txt` | Sicherheitskontakt |

### Verwandte Dokumente

- KI-gestützte SEO-Texte: [../ai/AI-SERVICES.md](../ai/AI-SERVICES.md)
- SEO-Felder im Editor: [../pages-posts/PAGES.md](../pages-posts/PAGES.md)
- Cookie-Einwilligung für Tracking: [../legal/COOKIES.md](../legal/COOKIES.md)
