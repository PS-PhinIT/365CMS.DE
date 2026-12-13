# melbahja-seo

> **Stand:** 2026-12-13 | **Version:** 4.2.24 | **Status:** Stable
> **English summary:** melbahja/seo 3.0.3 (five files adapted locally) builds JSON-LD schema, sitemaps and the Google Indexing API requests. Details in German below.

## Kurzbeschreibung

`melbahja/seo` ist als Runtime-Bundle eingebunden und liefert die Bausteine für strukturierte Daten (Schema.org/JSON-LD), XML-Sitemaps und Anfragen an die Google Indexing API.

## Quellordner

- `CMS/assets/melbahja-seo/src/`
- Autoload über `CMS/assets/autoload.php` (Präfix `Melbahja\Seo\`), Diagnose über `CMS/core/VendorRegistry.php`

## Verwendung in 365CMS

- `CMS/core/Services/SEO/SeoSchemaRenderer.php`: Schema-Ausgabe (`Melbahja\Seo\Schema`)
- `CMS/core/Services/SitemapService.php`: Sitemaps (`Melbahja\Seo\Sitemap`)
- `CMS/core/Services/IndexingService.php`: Google Indexing API (`GoogleIndexer`)
- Admin: SEO-Suite (`CMS/admin/modules/seo/SeoSuiteModule.php`, View `admin/views/seo/schema.php`)

## Stand

- Version `3.0.3` mit fünf lokal angepassten Dateien (`src/Utils/Utils.php`, `src/Utils/HttpClient.php` ohne `curl_close()`, `src/Sitemap/LinksBuilder.php`, `src/Sitemap/IndexBuilder.php`, `src/Interfaces/SitemapBuilderInterface.php`); Abgleich und Upstream siehe [../README.md](../README.md)

## Website / GitHub

- Website: https://packagist.org/packages/melbahja/seo
- GitHub: https://github.com/melbahja/seo
