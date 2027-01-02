# 365CMS Projektdokumentation | Theme-Entwicklung (Referenz)

> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Referenz-Theme:** `cms-default` 1.3.0 | **Status:** Stable

## English (summary)

A theme is a directory `CMS/themes/<slug>/` with at least `style.css` (header comment) and `index.php` or `functions.php`; `theme.json` declares templates, partials, menu locations and customizer sections, `update.json` the version metadata. `ThemeManager::render($template, $data)` includes `header.php`, `<template>.php` (fallback `index.php`) and `footer.php`; templates receive their data as local variables. Themes must be CSP-compatible (nonce on every inline `<script>`/`<style>`, no inline handlers, no `style` attributes in own markup), fire `head`, `body_start` and `body_end`, escape all output and respect the privacy settings (local fonts, external consent banner).

Content images may be wrapped in `<picture>` (AVIF/WebP `<source>` before the original `<img>`; `display: contents`, so child selectors like `figure > img` no longer match, use `figure img`). When registration captcha is enabled, legacy and modern auth templates must render `cms_captcha_field('register', 'pow')` and `cms_captcha_asset_tags()`. Posts and pages have the extra status `pending` (never public, treat as "not public" in own status lists); plugin admin pages use the workspace partial `admin/partials/plugin-workspace.php` (`CMS_PLUGIN_WORKSPACE_VERSION`), see [section 9](#9-änderungen-für-themes-in-420). Community templates (`/forum`) may be overridden per view in `themes/<slug>/community/<view>.php`; the override keeps the `data-cc-*` script anchors, reads only documented variables and limits its own community queries to forums the viewer may read, see [section 10](#10-community-vorlagen-core-modul-ab-420). Since `cms-default` 1.2.0 (4.3.6) `meridian_excerpt()` returns unescaped plain text: child themes must escape it on output (`esc_html()`), and author names never fall back to the login name (`cms_post_author_name_sql()`), see [section 11](#11-änderungen-für-themes-in-436-cms-default-120).

## Deutsch

### 1. Mindestaufbau

```text
CMS/themes/mein-theme/
├── style.css          # Pflicht: Header-Kommentar (Theme Name, Version, Author, Description)
├── functions.php      # Theme-Bootstrap (Hooks, Helfer, Assets) – oder index.php
├── theme.json         # Metadaten, Templates, Partials, Menüpositionen, Customizer-Bereiche
├── update.json        # Version, min_cms_version, Changelog (für Marketplace/Updates)
├── header.php  footer.php
├── index.php          # Fallback für alle Templates
├── home.php  page.php  blog.php  blog-single.php  category.php  tag.php
├── author.php  archive.php  search.php  contact.php  404.php  error.php
├── login.php  register.php  forgot-password.php   # nur für Auth-Modus „legacy“
├── partials/          # wiederverwendbare Bausteine
├── includes/          # optional: PHP-Helfer, die functions.php selbst einbindet (cms-default hat seit 4.2.13 keine)
├── js/  …             # Theme-Skripte (extern, CSP)
├── admin/customizer.php (+ admin/customizer/)     # optional: eigener Customizer
└── member/<seite>.php                              # optional: Overrides des Mitgliederbereichs
```

Health-Check beim Aktivieren (`ThemeManager::healthCheckTheme()`): `style.css` vorhanden, `index.php` oder `functions.php` vorhanden, alle PHP-Dateien syntaktisch gültig.

### 2. `theme.json`

```json
{
  "name": "Mein Theme",
  "slug": "mein-theme",
  "version": "1.0.0",
  "author": "Firma",
  "description": "…",
  "tags": ["blog", "responsive"],
  "supports": ["custom-logo", "sticky-header", "custom-css", "categories"],
  "menus": { "primary": "Hauptmenü", "footer": "Footer" },
  "templates": { "home": "home.php", "page": "page.php", "blog-single": "blog-single.php", "404": "404.php" },
  "partials": { "header": "header.php", "footer": "footer.php", "sidebar": "partials/sidebar.php" },
  "customization": { "colors": { … } },
  "post_templates": [
    { "id": "default", "label": "Standard", "description": "", "file": "blog-single.php", "meta_fields": [] }
  ],
  "page_templates": [
    { "id": "default", "label": "Standard", "file": "page.php" },
    { "id": "landing", "label": "Landing Page", "file": "page-landing.php",
      "meta_fields": {
        "hero_subtitle": { "label": "Hero-Untertitel", "type": "textarea" },
        "hero_cta_url": { "label": "CTA-URL", "type": "url" },
        "features": { "label": "Feature-Cards", "type": "array-of-objects", "fields": ["icon", "title", "text", "url"] }
      } }
  ]
}
```

- `menus` registriert Menüpositionen (zusätzlich Filter `register_menu_locations`).
- `post_templates` (optional) bietet im Beitragseditor eine Template-Auswahl mit eigenen Metafeldern an; ohne Angabe gibt es nur „Standard“. `cms-default` definiert keine Beitrags-Templates.
- `page_templates` (optional, ab 3.4.20) bietet im Seiteneditor die Auswahl „Seitenvorlage“ mit Zusatzfeldern an (`CMS\Services\PageTemplateService`). Registriert werden nur IDs `[a-z0-9_-]`, deren `file` als PHP-Datei im Theme-Hauptverzeichnis existiert. Feldtypen: `text`, `textarea`, `url` (nur `/pfad`, `#anker`, `http(s)://`, `mailto:`, `tel:`), `array-of-objects` (JSON-Liste, höchstens 20 Einträge, nur die in `fields` genannten Schlüssel; leere Einträge entfallen). HTML wird zu Klartext. Gespeichert wird in `pages.page_template` und `pages.page_meta_json`; `ThemeManager::render('page', …)` lädt dann die Vorlagendatei statt `page.php` und stellt die Felder als `$page['meta']` bereit. Unbekannte gespeicherte Vorlagen und beschädigtes JSON fallen protokolliert auf `page.php` bzw. `[]` zurück.

### 3. Rendering-Vertrag

- **Rahmen:** `ThemeManager::render()` bindet `header.php`, das Template und `footer.php` ein und zählt den Seitenaufruf (`TrackingService`). Templates rufen den Rahmen nicht selbst auf; nur `error.php` im eigenständigen Modus (Fatal-Handler, Wartungsmodus) gibt ein vollständiges Dokument aus.
- **Fehlerseiten (ab 3.4.16):** `Router::renderError(int $status, string $title = '', string $message = '')` rendert für jeden Status außer 404 das Theme-Template `<status>.php` (z. B. `403.php`), sonst `error.php`; fehlt beides, die eingebaute Core-Seite. 404 läuft weiter über `render404()` → `404.php`. Der Router nutzt das für CSRF-Fehler (403), Methoden ohne Route (405 mit `Allow`-Header), Webserver-Fehler per `ErrorDocument` (`REDIRECT_STATUS` 400–599) und den Wartungsmodus (503). Bei 429/503 setzt er `Retry-After`, bei allen Fehlern `Cache-Control: no-store`.
- **Template-Hierarchie:** `<template>.php` → `index.php`. Der Filter `template_name` kann umleiten. `authors` (Routen `/authors`, `/autoren`) und `sitemap` (Route `/sitemap`) rendert der Router ohne Daten; ohne eigenes Template greift `index.php`. `cms-default` bringt seit 1.2.0 eigene Vorlagen `authors.php` und `sitemap.php` mit (Theme-Helfer `meridian_authors_index()`, `meridian_html_sitemap_pages()`, `meridian_html_sitemap_posts()`). Auch `index.php` bindet `header.php` und `footer.php` nicht selbst ein; die Theme-Prüfung meldet `require`/`include` dieser Dateien in Templates.
- **Daten je Template** (als Variablen verfügbar):

| Template | Variablen |
|---|---|
| `home` | keine (die Startseite liest selbst: Customizer-Modus `posts` oder `landing`) |
| `page` | `$page` (Array, `content` = gerendertes, bereinigtes HTML; auch Hub-Sites; ab 3.4.20 zusätzlich `meta` aus der Seitenvorlage), `$contentLocale`. Mit gewählter Seitenvorlage wird deren Datei (z. B. `page-landing.php`) statt `page.php` gerendert. |
| `blog` | `$posts` (Objekte), `$total`, `$currentPage`, `$totalPages`, `$perPage` (Paginierung `?page=N`, ältere Links mit `?p=N` werden weiter gelesen; hinter der letzten Seite 404) |
| `blog-single` | `$post` (Objekt), `$contentLocale` |
| `category` | `$category` (Array), `$posts`, `$query`, `$total`, `$currentPage`, `$totalPages`, `$perPage`; Übersicht `/kategorie` mit `$overviewItems` |
| `tag` | `$tag` (`name`, `slug`, `slug_de`, `slug_en`, seit 4.3.6 `description` aus der Schlagwort-Verwaltung), `$posts`, `$query`, … ; Übersicht `/tag` mit `$overviewItems` |
| `author` | `$author`, `$posts`, `$total`, `$currentPage`, `$totalPages`, `$perPage` |
| `search` | `$results` (Arrays mit `_type`, `_type_label`, `slug`, `title`, `meta_description`; Plugin-Treffer zusätzlich `url`, optional `date`; unter `/en` sind `title`, `excerpt`, `content` von Beiträgen und Seiten bereits lokalisiert, `_type_label` übersetzt und `slug` von Kategorien/Tags enthält das Präfix, z. B. `en/category/technology`), `$query`, `$type`, `$sort` (`relevance`/`date`), `$total`, `$location`, `$filter` |
| `contact`, `404` | – |
| `error` (und `<status>.php`) | `$error_code` (int), `$error_title`, `$error_message` (leer = Theme-Standardtext), `$title` (nur wenn ein Titel übergeben wurde). Eigenständiger Modus zusätzlich `$error_standalone = true` und bei 503 `$error_retry_after` (Sekunden): ohne Header/Footer, ohne Datenbankzugriff, das Template gibt das ganze HTML-Dokument aus. |
| `login`, `register`, `forgot-password` | nur im Auth-Modus `legacy` ([../admin/themes-design/CMS-LOGINPAGE.md](../admin/themes-design/CMS-LOGINPAGE.md)) |

- **Reihenfolge der Listen (ab 4.3.6):** Blog, Kategorie-, Tag- und Autorenarchiv, Startseite und Feed sortieren nach `published_at` absteigend, bei gleichem Zeitpunkt nach `id` absteigend, damit kein Beitrag beim Blättern doppelt erscheint oder fehlt. Ein veröffentlichter Beitrag ohne `published_at` (ältere Daten vor dem Datenbank-Update, ein Import mit leerem Datum) wird nach `created_at` einsortiert; der tägliche Cron trägt `created_at` als Veröffentlichungsdatum nach. Im Standard-Theme gilt das auch für „Neueste Artikel“ der Landing-Page sowie „Neueste Beiträge“ und „Ähnliche Beiträge“ (`meridian_post_sort_order()`). Eigene Beitragsabfragen eines Themes sollten dieselbe Regel nutzen: `(new \CMS\Routing\ThemeArchiveRepository())->postSortKey('p') . ' DESC, p.id DESC'`.
- **Schlagwortwolke (ab 4.3.6):** `getPublishedTagOverview($locale, $ausdruck, 20)` liefert die 20 meistverwendeten Schlagwörter, bei gleicher Zahl natürlich nach Name sortiert. Haben an der Grenze mehr als 200 Schlagwörter dieselbe Zahl (z. B. Tausende einmal verwendete aus einem Import), kommen nur die ersten 200 nach Name in der Sortierfolge der Datenbank in die Auswahl.
- **Suche:** Treffer sind bereits gefiltert (jedes Suchwort im sichtbaren Text) und sortiert; ohne Suchbegriff keine Treffer. Formulare senden `q`, `type`, `sort`.
- **Links:** Beitrags-URLs mit `PermalinkService::buildPostUrl()`, Archive mit `cms_get_archive_url()`, lokalisierte Pfade mit `ContentLocalizationService::buildLocalizedPath()`.
- **Aktueller Inhalt im Header (ab 3.4.20):** `ThemeManager::render()` setzt vor `header.php` `$GLOBALS['post']` bzw. `$GLOBALS['page']` (bei `404`/`error` werden beide entfernt). Darauf bauen die Core-SEO-Ausgabe (`SEOService::renderCurrentHeadTags()`: Beschreibung, Robots, Canonical, hreflang, Open Graph, Twitter, JSON-LD) und `SEOService::getCurrentSeoPayload()` auf. Themes müssen die Variablen nicht mehr selbst setzen. Seit 4.3.6 setzt es für die Templates `category` und `tag` zusätzlich `$GLOBALS['cms_current_archive']` (`type`, `slug` des Archivs); daraus bildet die SEO-Ausgabe den Canonical mit der eingestellten Archiv-Basis.
- **SEO im Theme:** Entweder `SEOService::renderCurrentHeadTags()` im `head`-Hook ausgeben (so `cms-default`) oder die Werte aus `getCurrentSeoPayload()` selbst rendern. Der Dokumenttitel steht in `payload['title']` (Meta-Titel inkl. Titel-Template).
- **Kennzeichnung „Anzeige“ (ab 4.3.5):** Als Anzeige gekennzeichnete Beiträge muss ein Theme in Listen und über dem Titel erkennbar machen. Dafür gibt es die Kernhelfer `cms_post_sponsorship()` und `cms_post_sponsored_badge()` ([COMPONENTS.md](COMPONENTS.md#kennzeichnung-anzeige)). `rel="sponsored"` an Links, JSON-LD, RSS und Sitemap erledigt der Core. Eigene Beitragsabfragen brauchen dafür die Spalte `post_meta_json`.
- **Zugriffsregeln (ab 4.6.1):** In der Einzelansicht steht der Hinweis zum Zugang schon in `content`, das Stylesheet dazu lädt der Hook `head`. Eigene Beitragslisten fragen mit `cms_content_access_list_sql()` ab, geben die Zeilen durch `cms_content_access_rows()` und zeigen `cms_content_access_badge($zeile)`. Sonst erscheint gesperrter Text. `/admin/access-rules` nennt Stellen, an denen ein Theme die Regeln umgeht; was die Prüfung nicht erkennt, steht in [CONTENT-ACCESS.md](../core/CONTENT-ACCESS.md#themes-und-plugins).
- Es gibt **keine** Klassen `\CMS\CMS`, `PageService`, `PostService`, `ContentHelper` und keine Methode `ThemeManager::registerMenuLocation()`.

### 4. Hooks im Theme

| Pflicht/Empfehlung | Hook | Wo |
|---|---|---|
| Pflicht | `Hooks::doAction('head')` | im `<head>` von `header.php` (CSP-Runtime, SEO-Meta, Analytics, `editorjs-content.css`, Styles der Editor.js-Blöcke wie Zeitleiste und Vorfallsanzeige) |
| Empfohlen | `Hooks::doAction('body_start')` | direkt nach `<body>` in `header.php` (Skip-Links, `<noscript>`-Hinweise von Plugins); `cms-default` löst ihn aus |
| Pflicht | `Hooks::doAction('body_end')` | vor `</body>` in `footer.php` (Consent-Banner, Zwei-Klick-Einbettungen, Web Vitals, PhotoSwipe, Skripte der Editor.js-Blöcke) |
| Empfohlen | `Hooks::applyFilters('page_title', $titel)` | `<title>` |
| Optional | `before_header`, `after_header`, `before_footer`, `after_footer` | löst der Core aus |

`before_footer` und `body_end` laufen je Request nur einmal. Eigene Theme-Aktionen meldet man in `functions.php` an, z. B. `Hooks::addAction('head', [$this, 'enqueueStyles'], 10)`.

### 5. Sicherheit & CSP

- `header.php` gibt `cms_csp_runtime_tags()` als erstes Skript aus (der Core ergänzt es zur Sicherheit als erste `head`-Aktion).
- Jedes Inline-`<style>`/`<script>` trägt `Security::instance()->nonceAttr()`. Inline-Eventhandler (`onclick=`), `javascript:`-URLs, `eval()` und Fremdskripte ohne `Security::allowCspSources()` werden blockiert.
- **Keine Inline-Styles.** `style-src` enthält kein `'unsafe-inline'`; `style="…"`-Attribute blockiert der Browser (`style-src-attr`). `Http\InlineStyleRewriter` rettet serverseitig ausgegebene Attribute vollständiger HTML-Seiten in Nonce-Klassen, aber nicht in JSON-/AJAX-Antworten, nicht in Antworten über 4 MB und nicht bei Werten mit `{`, `}`, `<`, `>`, `@` oder `\`; per JavaScript gesetzte `style`-Attribute (`setAttribute('style', …)`, `innerHTML`) blockiert der Browser immer. Gestaltung daher über Klassen und CSS-Variablen im Stylesheet; Werte aus PHP als `data-…`-Attribut übergeben und im externen Skript per CSSOM setzen (`el.style.setProperty('--wert', …)`). So arbeiten auch die Core-Blöcke (Editor.js-Ausgabe seit 4.1.0 ohne `style`-Attribute).
- Alle Ausgaben escapen (`htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`, `esc_html()`, `esc_url()`, `esc_attr()`); `$page['content']` / `$post`-Inhalt ist bereits bereinigtes HTML.
- Formulare (Kontakt, Newsletter, Favoriten) brauchen ein CSRF-Token: öffentliche POSTs prüft der Router global mit der Aktion `form_guard` (`Security::instance()->generateToken('form_guard')`), Logout mit `logout`.
- Keine Zugangsdaten oder Deployment-Daten im Theme-Verzeichnis.

### 6. Datenschutz

- Bei `privacy_use_local_fonts = 1` keine Google-Fonts laden; lokale Schriften kommen aus der Schriftverwaltung ([../admin/themes-design/FONTS.md](../admin/themes-design/FONTS.md)).
- Eigene Cookie-Banner nur ausgeben, wenn `CookieConsentService::getInstance()->isManagedExternally()` **false** ist. Was er im Browser speichert, meldest du über den Filter `cms_cookie_entries`.
- Im Seitenfuß auf „Cookies und Dienste“ verlinken: `CookieConsentService::getInstance()->pageUrl()` liefert die gültige Adresse je Sprache (4.5.2). Eine eigene Vorlage bekommt fertige Daten ([../admin/legal/COOKIES.md](../admin/legal/COOKIES.md)).
- Externe Einbettungen (YouTube, Karten) nur nach `hasConsentForService()`. Editor.js-Einbettungen erledigt der Core seit 4.2.17 selbst: Er gibt nur einen Platzhalter mit Schaltfläche aus, `js/cms-embed-consent.js` setzt das `<iframe>` erst nach Klick oder Einwilligung in die Kategorie „Externe Medien“ (`external_media`). Erlaubt sind nur die Anbieter aus `EditorJs\EmbedProviders` (CSP `frame-src`).

### 7. Customizer, Menüs, Mitgliederbereich

- **Customizer:** `admin/customizer.php` wird unter `/admin/theme-editor` eingebunden ([../admin/themes-design/CUSTOMIZER.md](../admin/themes-design/CUSTOMIZER.md)). Werte über `ThemeCustomizer::instance()->get($bereich, $schluessel, $standard)` lesen, als CSS-Variablen ausgeben.
- **Menüs:** `ThemeManager::instance()->getLocalizedMenu('primary', $locale)` (seit 4.4.0, sonst `getMenu('primary')`) liefert die Einträge (`title`, `url`, `target`, `icon`, `parent_id`).
- **Mitgliederbereich:** `member/<seite>.php` im Theme überschreibt die Core-Seite; `member/dashboard.php` aktiviert zusätzlich die Route `/dashboard`.

### 8. Versionierung & Auslieferung

- `theme.json`, `update.json` (`min_cms_version` muss zum verwendeten Kern passen; `cms-default` 1.2.0 verlangt `4.3.6`), `style.css`, die Versionskonstante in `functions.php` (bei `cms-default`: `MERIDIAN_THEME_VERSION`) und das `@version` im Dateikopf von `functions.php` tragen dieselbe Version.
- Auslieferung als ZIP mit dem Theme-Ordner auf oberster Ebene; für den Marketplace mit SHA-256-Prüfsumme ([../admin/themes-design/MARKETPLACE.md](../admin/themes-design/MARKETPLACE.md)).
- Die automatischen Prüfungen des Repositories prüfen jedes Theme unter `CMS/themes/` auf diesen Vertrag (CSP-Runtime im Header, `body_end` vor `</body>`, kein eigener Seitenrahmen in Templates (weder `get_header()` noch `require`/`include` von `header.php`/`footer.php`), jede in `theme.json` unter `templates` genannte Datei vorhanden, Vorlagen `sitemap` und `authors` bei Themes mit Vorlagenliste, Verweise auf `CMS/assets/…` nur auf vorhandene Dateien, Nonces, keine Inline-Handler, `javascript:`-URLs oder `eval()`, gleiche Version in `theme.json`, `update.json`, `style.css` und `functions.php`).

### 9. Änderungen für Themes in 4.2.0

- **`<picture>`-Ausgabe.** Editor.js-Bild, Galerie und Medien-Text geben `<picture>` aus, sobald eine AVIF- oder WebP-Fassung existiert (`<source type="image/avif">`, dann `<source type="image/webp">`, danach das ursprüngliche `<img>`). Der Core setzt dafür `display: contents` (`editorjs-content.css`, Selektoren `.editorjs-image picture`, `.editorjs-gallery picture`, `.editorjs-media-text__media picture`), damit das Layout unverändert bleibt. **Eigene Regeln mit Kindselektor `figure > img` greifen nicht mehr**, `<img>` ist jetzt ein Kind von `<picture>`; Nachfahren-Selektoren (`figure img`) wirken weiter. Das gilt auch für bestehende WebP-Fassungen (`auto_webp` ist standardmäßig an). Eigene Vorlagen gehen wie `cms-default` vor: `<source type="image/avif">` nur, wenn die AVIF-Datei existiert (`avif_url` aus `meridian_get_picture_sources()` in `cms-default/functions.php`), dann WebP, dann `<img>` mit `width`/`height`/`alt`; auf `<picture>` selbst keine Layout-Regeln setzen.
- **Status `pending`.** Beiträge und Seiten kennen den Status `pending` („Zur Prüfung“, [Vier-Augen-Prinzip](../admin/pages-posts/REVIEW.md)). Er ist nie öffentlich; das Frontend liefert weiter nur `status = 'published'` aus. Themes, die eigene Statuslisten, Badges oder Abfragen führen, behandeln `pending` als „nicht öffentlich“. Vorschau-Links (`/preview/<token>`) rendern Entwürfe und eingereichte Inhalte mit den normalen Theme-Vorlagen, ein Theme braucht dafür keinen Sonderfall.
- **Abgelaufene Inhalte.** Zurückgestufte Beiträge und Seiten liefern 404 oder (Einstellung) 410 über die normale Fehlerseite des Themes (`error.php`/`404.php`).
- **EditorJS Block Vorlagen.** Der Block „Vorlagen“ wird serverseitig zu normalem Block-HTML aufgelöst; Themes stylen keine eigene Wrapper-Klasse, sondern die enthaltenen Blöcke.
- **Plugin-Adminseiten** nutzen den Layout-Vertrag aus `admin/partials/plugin-workspace.php` (`CMS_PLUGIN_WORKSPACE_VERSION`, Container `.cms-plugin-admin-content`, Kurzadresse `/admin/plugins/<plugin>`); das betrifft das Admin-Layout, nicht das Frontend-Theme. Details in [../plugins/PLUGIN-DEVELOPMENT.md](../plugins/PLUGIN-DEVELOPMENT.md#plugin-layout-vertrag).
- **Captcha bei Registrierung.** Ist unter *Anmeldeseite → Registrierung* `register_captcha` aktiv, muss jede Registrierungsseite innerhalb des `<form>` das Fragment `cms_captcha_field('register', 'pow')` ausgeben. Die Assets werden durch `cms_captcha_asset_tags()` geladen. Das Standard-Theme (`register.php`) und die CMS-Anmeldeseite erfüllen das. Der Browser löst den selbst gehosteten Proof-of-Work; ohne JavaScript/Web Crypto bleibt eine Rechenaufgabe. `PublicRouter` prüft den Kontext `register` vor dem Konto-Anlegen; ohne die Felder kann ein eigenes Theme die Registrierungsanfrage nicht erfolgreich senden.
- **Kommentarformular.** Neben `post_id`, `csrf_token`, `author`, `email` und `comment` gehören die Lockfelder `comment_hp` und `url` (unsichtbar, `aria-hidden`, `tabindex="-1"`) und `comment_started_at` mit `FormSpamGuard::timestampToken('comment-post|' . $postId)` ins Formular. Eine unsignierte Zahl (`time()`) als Startzeit wird seit 4.2.12 nicht mehr anerkannt; ohne gültige Startzeit lehnt die Mindestzeit-Prüfung angemeldete Nutzer ab, Gäste nutzen ersatzweise ihr signiertes `csrf_token`. Die Klasse `visually-hidden` muss das Theme definieren (`cms-default`: gleiche Regel wie `.sr-only`). Details: [../admin/security/ANTISPAM.md](../admin/security/ANTISPAM.md#kommentare).
- **Captcha in eigenen Formularen.** Für beliebige Formulare gilt derselbe Vertrag: zuerst ein stabiler, eindeutiger Kontext, dann im Formular `cms_captcha_field($context, $provider)` und serverseitig `CaptchaService::instance()->verify($_POST, $context)`. Verfahren: `pow`, `image` oder `math`; nicht verfügbare Auswahl fällt auf `math`. Details: [../admin/security/ANTISPAM.md](../admin/security/ANTISPAM.md).
- **Fokuspunkt (4.4.1).** Bilder mit Fokuspunkt tragen `--cms-focus: X% Y%`. Ergänze bei `object-fit: cover` die Zeile `object-position: var(--cms-focus, 50% 50%);` ([Mediathek](../admin/media/MEDIA.md#bild-bearbeiten)).
- **Editor.js-Blöcke „Zeitleiste“ (4.2.21) und „Vorfallsanzeige“ (4.2.23).** Der Core lädt `css/timeline.css` bzw. `css/incidents.css` im `head` und `js/timeline.js` bzw. `js/incidents.js` in `body_end`, nur auf Seiten mit dem Block; ein Theme ohne diese Hooks zeigt die Blöcke ungestaltet. Farben folgen den Theme-Variablen (`--color-primary` bzw. `--accent`, `--color-text` bzw. `--ink`, `--color-border` bzw. `--rule`, `--color-surface` bzw. `--surface`); gezielt anpassen lassen sie sich über `--cms-tl-*` an `.cms-timeline` und `--cms-inc-*` an `.cms-incidents` ([../admin/pages-posts/TIMELINE.md](../admin/pages-posts/TIMELINE.md), [../admin/pages-posts/INCIDENTS.md](../admin/pages-posts/INCIDENTS.md)).
- **Bilder in eigenen Vorlagen.** Der Core entfernt Metadaten erhaltener Originale ohne Reencode. Für eigene GD-Verarbeitung gilt: JPEG-EXIF wird nur aus JPEG gelesen, alle acht Orientierungen vor dem Speichern auf Pixel anwenden (`ImageOrientation::orient()`) und `imagesavealpha(true)` setzen. PNG-`eXIf`/WebP-EXIF wird nicht über diesen GD-Leser ausgewertet.

### 10. Community-Vorlagen (Core-Modul, ab 4.2.0)

Die Community (`/forum`) rendert der Core über `PublicController::render()`: `ThemeManager::getHeader(['title' => …, 'error_code' => 404|null])`, dann die Vorlage, dann `getFooter()`. Abgenommen gegen `cms-default` und das externe Theme `cms-phinit` 4.2.11 ([Nachweis 42X-01](../../DOC_PLAN/v4/4.2-NACHWEIS-42X-01-2026-12-08.md)).

**Was ein Theme überschreiben darf**

| Bereich | Zulässig | Vertrag |
|---|---|---|
| Ansichten | `themes/<slug>/community/<ansicht>.php` für `index`, `forum`, `topic`, `compose`, `listing`, `search`, `member`, `not-found` | Liegt die Datei im aktiven Theme, ersetzt sie `CMS/views/community/<ansicht>.php` vollständig; andere Namen lädt der Core nicht. Teilvorlagen des Cores (`views/community/partials/nav.php`) bindet nur die Core-Ansicht über `__DIR__` ein; ein Override bringt eigene Teilvorlagen mit (z. B. `themes/<slug>/community/partials/`). |
| Variablen | lesen, nicht voraussetzen, was nicht dokumentiert ist | Der Kopfkommentar jeder Core-Ansicht ist die Liste. Jede dort genannte Variable ist in jedem Modus gesetzt (ab 4.2.11 auch im Schreibformular: `$topic`, `$forum`, `$post` sind `null`, wo sie nicht gelten). Für Kerne bis 4.2.10 im Override `$topic ??= null;` usw. setzen. `$e` maskiert für HTML. |
| Seitenrahmen | nur über `header.php`/`footer.php` | Die Vorlage gibt kein `<main>`, keinen Kopf und keinen Fuß aus (der Rahmen des Themes hat sie) und genau eine `<h1>`. Fehlseiten (`not-found`, Status 404) laufen durch denselben Rahmen; `header.php` erhält `error_code` = 404. |
| Skript-Anker | Markup frei, Anker behalten | Die Core-Skripte binden sich an `data-cc-*`: `data-cc-api`, `data-cc-token`, `data-cc-action` (mit `data-op`, `data-id`, `data-type`, `data-post-id`, `data-topic-id`, `data-reaction`, `data-target-key`, `data-target-id`, `data-label-on`, `data-label-off`), `data-cc-messages`, `data-cc-fields`, `data-cc-title`, `data-cc-reasons`, `data-cc-reason-required`, `data-cc-reactions`; im Schreibformular `data-cc-compose`, `data-cc-editor`, `data-cc-draft-*`, `data-cc-local-draft`, `data-cc-texts`, `data-cc-upload-key`/`-id`, `data-cc-attachment*`, `data-cc-file-input`, `data-cc-live-preview` und die IDs `cc-title`, `cc-body`, `cc-preview`, `cc-status`, `cc-dialog`. Ohne diese Anker funktionieren Reaktion, Abo, Melden, Moderation, Vorschau, Entwürfe und Anhänge nicht. |
| Gestaltung | eigene Klassen und eigenes CSS; Core-Klassen `.cms-community*` über CSS-Variablen | `community.css` ist vollständig auf `.cms-community*` begrenzt und liest `--cc-border`, `--cc-muted`, `--cc-bg`, `--cc-accent` mit Rückfall auf die Theme-Variablen `--border-color`, `--text-muted`, `--card-bg`, `--primary`; das Captcha liest `--cms-border-color`, `--cms-danger-color`, `--cms-focus-color`, `--cms-muted-color`. Dunkelmodus: das Theme setzt diese Variablen in seinem Dunkelmodus, der Core bringt keine eigenen dunklen Rückfallflächen. |

**Was der Core immer lädt** (Hook `head`, Priorität 5; ein Theme entfernt das nicht, eigenes CSS danach ist zulässig): `css/community.css` auf jeder Community-Seite, `js/community/community.js` für angemeldete Mitglieder, `js/community/editor.js` (SunEditor, lokal) im Schreibformular mit Editor, Captcha-Stil und -Skript nur, wenn das Formular eine Aufgabe enthält. Dazu `Cache-Control: private, no-store`. Alles läuft unter der CSP des CMS: kein Inline-Skript ohne Nonce, keine Inline-Handler.

**Regeln, die ein Override nicht aufweichen darf**

- **Rechte.** `CommunityAccess` ist die einzige Rechte-Entscheidung; nicht lesbare Foren und Themen sind 404, nicht 403. Eigene Abfragen auf `community_*` (Kennzahlen, „Aktive Themen“, Seitenleisten) beschränkt ein Theme auf `CommunityAccess::instance()->readableForumIds($userId)` (Gast: `null`; leere Liste heißt: nichts zeigen) oder filtert mit `filterReadable()`. Ungefilterte Zählungen geben Titel und Umfang interner Foren preis (Befund T1 in 42X-01).
- **Element-Selektoren.** Themes dürfen `header`, `footer` usw. global gestalten; die Kopf- und Fußzeilen der Beiträge (`.cms-community-post__head`, `.cms-community-post__actions`) setzen ab 4.2.11 Fläche und Textfarbe selbst. Eigene Overrides mit `<header>`/`<footer>` im Inhalt tun das ebenso.
- **Vorschau.** Verbindlich ist die Vorschau des Servers (`data-cc-action="preview"`, Ausgabe in `#cc-preview`, gleicher Renderer wie beim Speichern). Eine eigene Live-Vorschau des Themes zeigt der Override nicht zusätzlich daneben an, wenn sie Markdown anders darstellt.
- **Mitgliederbereich.** Der Reiter `/member/plugin/community` kommt vom Core (`CommunityMemberSection`) mit Bootstrap-Klassen: `nav nav-tabs`, `nav-item`, `nav-link active`, `table table-responsive table-vcenter`, `card card-body`, `list-group list-group-item`, `h4`, `alert alert-*`, `btn btn-*`, `form-*`, `visually-hidden` und Hilfsklassen (`d-flex`, `d-inline`, `flex-wrap`, `gap-2`, `gap-3`, `vstack`, `w-auto`, `text-end`, `text-nowrap`, `text-wrap`, `text-secondary`, `overflow-auto`, `bg-body-tertiary`, `rounded`, `p-2`, `my-2`, `mt-2`, `mt-4`, `mb-0`, `mb-3`). Ein Theme ohne Bootstrap gestaltet sie innerhalb seines Rahmens für Plugin-Bereiche (`member/plugin-section.php`), sonst erscheinen die Reiter als Aufzählung.

**Prüfen.** Die automatischen Prüfungen des Repositories wenden die statischen Regeln aus §8 auch auf ein externes Theme an, wenn man ihnen dessen Ordner übergibt (der Ordner `tests/` eines Themes zählt nicht als Vorlage), und stellen sicher, dass die Core-Ansichten jede dokumentierte Variable in jedem Modus erhalten und Kontraste der Community im Standard-Theme und in einem Theme mit Dunkelmodus halten.

### 11. Änderungen für Themes in 4.3.6 (`cms-default` 1.2.0)

- **`meridian_excerpt()` liefert unescapten Klartext.** Bis `cms-default` 1.1.1 gab die Funktion bereits maskierten Text zurück; Vorlagen, die ihn noch einmal maskierten, zeigten `&amp;quot;`. Seit 1.2.0 rendert sie Editor.js-Inhalt, entfernt Tags und dekodiert Entitäten (`&lt;img …&gt;` aus dem Inhalt wird dabei zu echtem `<img …>`-Text). **Child-Themes und eigene Vorlagen, die das Ergebnis direkt mit `echo meridian_excerpt(…)` ausgeben, müssen es jetzt mit `htmlspecialchars(…, ENT_QUOTES, 'UTF-8')` oder `esc_html(…)` maskieren**; sonst kann Inhalt eines Autors als HTML im Auszug landen (gespeichertes XSS). Vorlagen, die bisher schon maskierten, brauchen keine Änderung und zeigen jetzt die richtigen Zeichen.
- **Autorname nie der Login-Name.** `author_name` in den Daten des Routers (Blog, Kategorie, Schlagwort, Einzelbeitrag, Vorschau), im Feed und `display_name` im öffentlichen Autorenprofil (`MemberService::getPublicAuthorProfile()`, Autorenseite) fallen ohne eigenen Autorennamen am Beitrag und ohne Anzeigenamen des Kontos auf „Redaktion“ bzw. „Editorial team“ zurück (`cms_default_author_label()`, Sprachschlüssel `theme.post.default_author`), nicht mehr auf den Login-Namen. Eigene Abfragen verwenden `cms_post_author_name_sql($locale)` als Spalte (`… , ' . cms_post_author_name_sql($locale) . ' AS author_name`) statt `users.username`; der Schlüssel `username` des Autorenprofils ist kein Anzeigename.
- **Pfade relativ zur Website.** Wer in Vorlagen den aufgerufenen Pfad mit festen Pfaden vergleicht (`/sitemap`, `/blog`), nimmt `meridian_site_relative_path()` statt `$_SERVER['REQUEST_URI']`: Bei einer Installation im Unterordner (`SITE_URL` `https://host/cms`) beginnt der Pfad mit `/cms`.
- **`<time>` mit `datetime`.** Jedes `<time>` des Standard-Themes trägt das Datum im ISO-8601-Format (`meridian_time_datetime_attribute($rohdatum)`), auch bei relativen Angaben („vor 3 Tagen“). Eigene Vorlagen sollten das übernehmen.

### 12. Änderungen für Themes in 4.5.0

- **Englische Texte über den Kern.** `title_en`, `slug_en`, `content_en` und `excerpt_en` von Beiträgen, Seiten und Einträgen entfallen mit 5.0.0. Eigene Abfragen holen die Spalten mit `EnglishTextReader::columns('post', 'p', ['title', 'slug'])`, filtern mit `buildPostAvailabilitySql()` bzw. `buildPageAvailabilitySql()` und blenden die Texte mit `ContentLocalizationService::localizePost()` bzw. `localizePage()` ein. Beispiele: [../plugins/PLUGIN-DEVELOPMENT.md](../plugins/PLUGIN-DEVELOPMENT.md#englische-texte-seit-450).
- **Meldung.** Nennt eine Abfrage des Themes die Spalten selbst, steht die Fundstelle unter `/admin/diagnose` und einmal am Tag im Protokollkanal `schema.deprecated`.
- **`cms-default`:** `meridian_build_base_post_content_expression()`, `meridian_build_localized_post_content_expression()` und `meridian_build_legacy_english_only_post_expression()` sind entfallen; sie dienten nur Versionen vor 3.5.0. `meridian_post_locale_availability_expression()` bleibt.

### Verwandte Dokumente

[README.md](README.md) · [DEVELOPMENT.md](DEVELOPMENT.md) · [COMPONENTS.md](COMPONENTS.md) · [DESIGN-SYSTEM.md](DESIGN-SYSTEM.md) · [JAVASCRIPT.md](JAVASCRIPT.md) · [../core/HOOKS-REFERENCE.md](../core/HOOKS-REFERENCE.md)
