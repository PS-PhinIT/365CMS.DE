# 365CMS Projektdokumentation | Theme: Komponenten & Helfer

> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Referenz-Theme:** `cms-default` 1.3.0

## English (summary)

Building blocks of the reference theme `CMS/themes/cms-default/`: page templates, partials in `partials/`, PHP helpers in `functions.php` (prefix `meridian_`), plus core-provided components that any theme can reuse (rendered content with TOC and shortcodes, menus, site tables/hub sites, SEO head output, consent banner, search). Only document or rely on components that exist in the runtime theme.

## Deutsch

### Templates von `cms-default`

| Datei | Zweck |
|---|---|
| `header.php` / `footer.php` | Rahmen: Logo, Navigation (Positionen `primary`, `secondary`, `mobile`), Suche, Anmelde-/Konto-Links, Logout (POST mit Token), Footer-Spalten (`footer_topics`, `footer_resources`, `footer_about`, `footer_legal`) |
| `home.php` | Startseite: Modus `posts` (Blog-Startseite direkt in `home.php`; Datenabfragen nur in diesem Modus) oder `landing` (`partials/home-landing.php`) |
| `page.php` | Seiten und Hub-Sites |
| `blog.php`, `blog-single.php` | Beitragsliste und Einzelbeitrag (Autorbox, Tags, verwandte Beiträge, Lesezeit, Aktualisierungs-Badge, Kommentare) |
| `category.php`, `tag.php`, `archive.php`, `author.php` | Archive und Übersichten (`partials/archive-overview.php`) |
| `search.php` | Suche mit Typ- und Sortierauswahl |
| `contact.php` | Kontaktformular |
| `login.php`, `register.php`, `forgot-password.php` | Theme-Auth-Seiten (nur Modus `legacy`) |
| `404.php`, `error.php` | Fehlerseiten (`error.php` mit eigenem Rahmen) |
| `index.php` | Fallback |

### Partials

| Partial | Inhalt |
|---|---|
| `partials/home-landing.php` | Landingpage aus `LandingPageService` |
| `partials/blog-list-cards.php` / `blog-grid-cards.php` | Beitragskarten als Liste bzw. Raster |
| `partials/archive-overview.php` | Übersicht aller Kategorien/Tags mit Anzahl und Paginierung |
| `partials/sidebar.php` | Seitenleiste (neueste Beiträge, Kategorien, Tags) |
| `partials/newsletter.php` | Newsletter-Box (Texte aus dem Customizer-Bereich `newsletter`); seit 1.2.0 ein Link auf die Anmeldeseite des Newsletter-Moduls (`meridian_newsletter_url()`, `/newsletter` bzw. `/en/newsletter`) statt eines Formulars, das an die Registrierung ging. Startseite, `index.php` und Seitenleiste binden dieselbe Box ein. |

### Helfer (`functions.php`)

| Gruppe | Funktionen (Auszug) |
|---|---|
| Einstellungen | `meridian_setting($bereich, $schluessel, $standard)`: Customizer-Wert lesen; `meridian_setting_text($bereich, $schluessel, $sprachschluessel)`: Customizer-Text, die unveränderte deutsche Vorgabe in der Seitensprache |
| Inhalte | `meridian_get_posts()` (Autor: Anzeigename des Beitrags oder Benutzers, sonst `theme.post.default_author`, nie der Login-Name; ebenso `author_name` aus dem Router und dem Feed über `cms_post_author_name_sql()`), `meridian_get_recent_posts()`, `meridian_get_related_posts()`, `meridian_get_categories()`, `meridian_get_tags()`, `meridian_post_tags()`, `meridian_excerpt()` (seit 1.2.0 reiner, nicht escapter Text: Editor.js-JSON wird gerendert, Tags entfernt, Entitäten dekodiert; Vorlagen escapen einmal bei der Ausgabe), `meridian_reading_time()`, `meridian_post_update_badge()`, `meridian_post_sponsored_badge()`, `meridian_post_sponsored_class()`, `meridian_format_date()`, `meridian_time_datetime_attribute()` (ISO-8601 für `<time datetime>`), `meridian_html_sitemap_pages()`, `meridian_html_sitemap_posts()`, `meridian_authors_index()` |
| Bilder | `meridian_get_picture_sources()` (WebP), `meridian_get_responsive_picture_sources()` (Breiten-srcset aus erzeugten Größen), `meridian_hero_picture($bild, $sizes)` (Titelbild von Beitrag, Seite und Startseite mit srcset, AVIF/WebP, festen Maßen und `fetchpriority="high"`), `meridian_media_alt_text()` (Alternativtext aus der Mediathek, sonst `alt=""`), `meridian_image_loading_attributes()` (lazy/eager), `meridian_image_dimension_attributes()`, `meridian_safe_public_media_url()` |
| Navigation | `meridian_nav_menu()`, `meridian_menu_url()` (seit 1.2.0: nur relative Pfade bekommen die Website-Adresse; `mailto:`, `tel:`, `#…`, `//…` und absolute Adressen bleiben, `javascript:` wird `#`), `theme_get_menu()`, `meridian_published_page_available()` (optionale Seiten wie Impressum und Datenschutz, eine zwischengespeicherte Abfrage je Anfrage), `meridian_menu_item_localize($eintrag, ?$sprache)` |
| Konto | `meridian_is_logged_in()`, `meridian_auth_url()`, `meridian_account_path()`, `meridian_get_flash()` |
| Sicherheit/URLs | `meridian_site_relative_path(?$adresse)` (Pfad relativ zur Website, ohne den Unterordner aus `SITE_URL`; seit 1.2.0 Grundlage für Seitentitel von `/sitemap`, `/authors`, Suche und Blog), `meridian_safe_public_url()`, `meridian_localized_url($pfad, ?$sprache)` (`/blog` → `/en/blog` auf englischen Seiten), `meridian_localized_page_url($pfad)` (optionale Seite in ihrer Sprachfassung, sonst die deutsche Seite, `null` ohne veröffentlichte Seite), `meridian_feed_url()` (`null` bei abgeschaltetem Feed), `meridian_safe_link_url()` (Links aus Einstellungen: http(s), `mailto:`, `tel:`, Pfad), `meridian_css_color()`, `meridian_css_length()`, `meridian_css_font_stack()` (Werte für den `<style>`-Block) |
| Ausgabe | `meridian_output_fonts()`, `meridian_output_custom_styles()`, `meridian_copyright()`, `meridian_author_initials()`, `meridian_cat_gradient()` |
| Archiv-SEO | `meridian_archive_head()`, `meridian_archive_head_tags()`: Beschreibung, `og:locale`, hreflang und `rel="prev/next"` der Archive (siehe unten) |
| Sprache | `meridian_localize_post_rows($zeilen, ?$sprache)`: Beitragszeilen in der Seitensprache (englischer Titel, Auszug, Slug), seit 4.6.1 ohne gesperrten Text; `meridian_post_list_where($alias)`: Bedingung für Listen samt verborgener Beiträge, die die Person lesen darf; `meridian_post_access_columns($alias)`: Spalten für die Regeln hinter einer eigenen Spaltenliste; `meridian_post_list_from($filter, $reihenfolge, $zahl)`: `FROM`-Quelle für Listen, die nicht nach Datum sortieren; `meridian_access_badge($post)`: Schloss mit „Für Mitglieder“ an Karten und Listen, leer mit Zugang ([CONTENT-ACCESS.md](../core/CONTENT-ACCESS.md)); `meridian_current_request_locale()` (`/en/…` → `en`), `meridian_t($schluessel, $platzhalter, ?$sprache)`: Theme-Text aus `CMS/lang/<sprache>.yaml` (Schlüssel `theme.*`), `meridian_format_date($datum, $kurz, ?$sprache)`, `meridian_number($zahl, ?$sprache)` |

**Sprachformate (seit 4.3.4):** Datum, relative Zeit, Zahlen und die festen Bedientexte der Listen-, Archiv- und Suchseiten folgen der Sprache der Seite. Auf `/en/…` zeigt das Theme „Mar 10, 2026“, „2 minutes ago“ und „1,234“, auf deutschen Seiten wie bisher „10. März 2026“ und „vor 2 Minuten“, Zahlen jetzt mit Tausenderpunkt („1.234“; bis 4.3.3 stand dort „1,234“). Wer das alte Format braucht, definiert `meridian_number()` in einem Child-Theme oder Plugin, bevor das Theme lädt (die Funktion ist mit `function_exists` geschützt). Die Texte (Paginierung, Suche, leere Listen, Newsletter-Kasten, Zähler) liegen als Schlüssel `theme.list.*`, `theme.pagination.*`, `theme.search.*`, `theme.archive.*`, `theme.category.*`, `theme.tag.*`, `theme.author.*`, `theme.widget.*` und `theme.newsletter.*` in `CMS/lang/de.yaml` und `CMS/lang/en.yaml`. Die globale Funktion `time_ago($zeit, ?$sprache)` hat einen optionalen zweiten Parameter; ohne ihn bleibt die Ausgabe deutsch, das Theme übergibt `meridian_current_request_locale()`. Ein Child-Theme, das `meridian_format_date()` selbst definiert, behält seine Ausgabe. Die unveränderte Customizer-Vorgabe „© {year} … Alle Rechte vorbehalten.“ erscheint auf englischen Seiten als „All rights reserved.“; ein eigener Text bleibt unverändert.

Seit 4.3.5 gilt das auch für die Brotkrumen („Startseite“/„Home“), die Links „Lesen →“, die Seitenzahl im Seitentitel („– Seite 2“/„– Page 2“), die Kennzeichnungen „Übersicht“, „Kategorie“ und „Tag-Archiv“, die Seitenleiste (`partials/sidebar.php`), die Hinweise der Landing Page und die Schwerpunkt-Kästen in `index.php` (Schlüssel zusätzlich `theme.feature.*` und `theme.landing.*`).

**Was nicht übersetzt wird:** Texte, die jemand eingibt, bleiben so, wie sie eingegeben wurden, in jeder Sprache: Customizer-Texte (Newsletter-Kasten, Copyright, Landing Page), Widget-Inhalte, Menüeinträge sowie Texte aus Plugins. Nur solange im Customizer noch die deutsche Vorgabe steht, zeigt das Theme auf englischen Seiten den englischen Text des Sprachschlüssels (`meridian_setting_text()`, z. B. Titel, Text und Button des Newsletter-Kastens in `partials/newsletter.php`). Plugins bringen ihre Texte selbst mit; ob sie der Seitensprache folgen, entscheidet das Plugin.

### Englische Seiten (`/en/…`)

Seit 4.3.6 bleibt die Website unter `/en/…` in der englischen Sprachfassung:

- **Beiträge:** Startseite (auch im Modus „Landing Page“ mit Beitragsliste), Blog, Kategorie-, Tag- und Autorenarchive, „Neueste Beiträge“, „Verwandte Beiträge“ und die Rückfallvorlage `index.php` (`meridian_get_posts()`) zeigen unter `/en` nur Beiträge mit englischer Fassung, mit englischem Titel, Auszug und Link. „Verwandte Beiträge“ berücksichtigen Haupt- und Zusatzkategorien. Kategorielinks in Seitenleiste und Footer führen unter `/en` zur englischen Archivadresse (`/en/category/<englischer Slug>`). Deutsche Seiten zeigen alle Beiträge wie bisher.
- **Suche:** `/en/search` zeigt Beiträge und Seiten mit englischem Titel, Auszug und Inhalt (`ContentLocalizationService`; ohne englischen Auszug ein Ausschnitt aus dem englischen Inhalt statt des deutschen Auszugs), die Typ-Bezeichnungen aus dem Sprachkatalog (`search.type.post`, `search.type.page`, `search.type.category`, `search.type.tag`: „Post“, „Page“, „Category“, „Tag“) und verlinkt Kategorie- und Tag-Treffer auf das englische Archiv (`/en/category/<englischer Slug>`, `/en/tag/<Slug>`). Kategorien und Tags behalten ihren (einzigen) Namen.
- **Interne Ziele:** Logo, Brotkrumen (Beiträge, Seiten, Archive), Suchformulare (Kopf, Blog-Seitenleiste, Suchseite samt Seitenlinks), Blog-Links („Alle Artikel“, „Blog durchsuchen“), Footer-Links und die Schaltflächen der Fehlerseite führen auf englischen Seiten zu `/en/…` (`meridian_localized_url()`). Impressum, Datenschutz, „Über uns“ und die Nutzungsbedingungen (`/agb`, Registrierungsformular) verlinkt das Theme in der englischen Fassung, wenn es eine gibt, sonst die deutsche Seite; ohne veröffentlichte Seite entfällt der Link (im Registrierungsformular bleibt der Text „Nutzungsbedingungen“ ohne Link stehen).
- **Menüs:** Die Standardmenüs neuer Installationen markieren ihre Einträge mit `locale_prefix` (Ziel bekommt auf englischen Seiten das Präfix `/en`) und `label_key` (Text aus dem Sprachkatalog, z. B. `theme.nav.blog`). Im Menü-Editor gespeicherte Menüs bleiben unverändert: Ihre Ziele und Texte erscheinen so, wie sie eingegeben wurden. Das mobile Standardmenü enthält keinen Eintrag „Anmelden“ mehr, weil der Kopf Anmelden/Registrieren bzw. Mein Bereich/Abmelden selbst ausgibt; ein gespeicherter Anmelde- oder Registrieren-Eintrag erscheint nicht doppelt neben diesen Schaltflächen und für angemeldete Besucher gar nicht. Neue Installationen erhalten kein allgemeines Menü `footer` mehr; die Footer-Spalte „Rubriken“ zeigt ohne eigenes Menü `footer_topics` die Kategorien. Bestehende Installationen behalten ihre gespeicherten Menüs.
- **Feste Texte:** Footer-Beschreibung und Spaltentitel (unveränderte Customizer-Vorgaben), „Blog“, „Abmelden“, die Kennzeichnung „Tag: …“, der Cookie-Banner des Themes und die Theme-Anmeldeseiten (`login.php`, `register.php`, `forgot-password.php`, Modus `legacy`) samt ihren Fehlermeldungen kommen aus dem Sprachkatalog (`theme.nav.*`, `theme.footer.*`, `theme.header.logout`, `theme.tag.breadcrumb`, `theme.cookie.*`, `theme.auth.*`). Die Schaltfläche „Passwort anzeigen“ liest ihre Beschriftung aus `data-label-show`/`data-label-hide`.
- **RSS-Symbol im Footer:** erscheint nur, wenn der Feed eingeschaltet ist, und verlinkt unter `/en` den englischen Feed (`/feed?lang=en`), sofern Sprach-Feeds aktiv sind.
- **Beiträge ohne Kategorie** zeigen keinen Link auf `/kategorie/blog` mehr; Brotkrume und Badge der Kategorie entfallen.

**Archive (SEO):** Kategorie-, Tag-, Autoren-, Blog- und Startseitenarchive setzen eine Beschreibung (Beschreibung der Kategorie, des Tags oder Autoren-Bio, sonst ein Sprachtext; Blog und Startseite behalten die Beschreibung aus den SEO-Einstellungen), `og:locale` (`de_DE`/`en_US`) und auf der ersten Seite die hreflang-Links `de`/`en`/`x-default`, sofern hreflang in *SEO → Technisches SEO* eingeschaltet ist und es die Gegenseite gibt (Kategorien und Tags nur mit Beiträgen in der anderen Sprache). Paginierte Archive geben `rel="prev"`/`rel="next"` aus, solange „Pagination-SEO“ an ist. Der Dokumenttitel „Blog“ folgt der Seitensprache.

**Seitenfuß:** Der Link „Cookies und Dienste“ steht seit 4.5.2 immer da, außer das Rechtsmenü enthält ihn schon.

**Cookie-Banner des Themes** (nur ohne Rechtsmodul des Core): Der Banner steht mit `hidden` im HTML und wird erst per Skript eingeblendet, wenn noch keine Wahl gespeichert ist; ohne JavaScript bleibt er unsichtbar.

### Eigene Felder (seit 4.4.0)

Kernhelfer in `CMS/includes/functions/custom-fields.php` ([CUSTOM-FIELDS.md](../admin/pages-posts/CUSTOM-FIELDS.md)). Sie liefern nur aktive, öffentliche Felder; `$inhalt` ist die Beitrags- oder Seitenzeile mit `custom_fields_json`:

- `cms_custom_field_html($inhalt, $schluessel, ?$sprache = null)`: ausgabefertiges HTML eines Feldes oder `''`.
- `cms_custom_field($inhalt, $schluessel, $standard = null)`: roher, geprüfter Wert; vor der Ausgabe escapen.
- `cms_custom_fields($inhalt, ?$sprache = null)`: alle Felder mit `label`, `type`, `value`, `html`.
- `cms_custom_fields_html($inhalt, ?$sprache = null)`: `<dl class="cms-custom-fields">` der Gruppen mit *Automatisch unter dem Inhalt*. `cms-default` gibt sie in `blog-single.php` und `page.php` unter dem Inhalt aus.

### Upload-Seite (seit 4.5.2)

Liegt im aktiven Theme `upload/access.php` (Zugang), `upload/form.php` (Formular) oder `upload/done.php` (Dank), ersetzt die Datei die Vorlage aus `CMS/views/upload/`. Kopf, Überschrift und Fuß gibt der Core aus. Der Kopfkommentar jeder Vorlage nennt ihre Variablen. `$upload` enthält rohe Werte; gib sie mit `$e()` aus. `$t()` liefert den Text in der Sprache der Seite. Behalte Feldnamen und `data-upload-*`, sonst arbeitet `upload-page.js` nicht.

### Eigene Inhaltstypen (seit 4.4.0)

Ein Theme kann Übersicht und Eintrag eigener Typen ([CONTENT-TYPES.md](../admin/pages-posts/CONTENT-TYPES.md)) mit `content-types/<schlüssel>/archive.php` und `single.php` gestalten, für alle Typen mit `content-types/archive.php` und `content-types/single.php`. Sonst gelten die Core-Vorlagen in `CMS/views/content-types/`. Kopf und Fuß des Themes gibt der Core aus. Werte sind roh und vor der Ausgabe zu escapen, außer `$entry['content']`.

| Variable | Vorlage | Inhalt |
|---|---|---|
| `$type` | beide | `ContentTypeDefinition`, z. B. `labelFor($contentLocale)`, `singularFor($contentLocale)` |
| `$title`, `$contentLocale`, `$texts`, `$homeUrl`, `$archiveUrl` | beide | Überschrift, Sprache, feste Texte, Adressen |
| `$entries`, `$total`, `$currentPage`, `$totalPages` | `archive.php` | Einträge der Seite (Datenbankzeile in der Sprache, dazu `url`) |
| `$entry`, `$isPreview` | `single.php` | Eintrag; `content` ist fertiges HTML. Die Helfer für eigene Felder nehmen `$entry` entgegen |

### Abstand zwischen Blöcken

Seit 4.5.0. Ist unter *Seiten & Beiträge → Einstellungen* ein Abstand gewählt, trägt jeder Block (`.editorjs-block`), auch in eingebundenen Vorlagen, Spalten und Akkordeons, eine der Klassen `cms-block-gap--tight` (0,5 rem), `cms-block-gap--normal` (1,1 rem) oder `cms-block-gap--wide` (2,2 rem). Die Regeln stehen in `editorjs-content.css`. Mit „Vorgabe des Themes“ fehlt die Klasse, und das Theme bestimmt den Abstand wie bisher.

### Kennzeichnung „Anzeige“

Seit 4.3.5 ([POSTS.md](../admin/pages-posts/POSTS.md#kennzeichnung-anzeige)). Kernhelfer für jedes Theme (`CMS/includes/functions/sponsored-content.php`):

- `cms_post_sponsorship($post)`: Kennzeichnung als Array (`label`, `sponsor_name`, `sponsor_url`, `disclosure`, …) oder `null`. `$post` ist die Beitragszeile mit `post_meta_json`.
- `cms_post_sponsored_badge($post, $kontext = 'list', ?$sprache = null)`: escaptes HTML, leer ohne Kennzeichnung. Kontext `notice` liefert den Hinweiskasten (`<p class="cms-sponsored-notice">` mit Label, Text und Link auf den Auftraggeber mit `rel="sponsored noopener nofollow"`), jeder andere Kontext ein `<span class="cms-sponsored-badge cms-sponsored-badge--<kontext>">` mit dem Label in der Sprache der Seite.

`cms-default` nutzt dafür:

| Helfer | Ausgabe |
|---|---|
| `meridian_post_sponsored_badge($post, $kontext = 'list')` | Badge mit zusätzlicher Klasse `meridian-sponsored-badge` (bzw. `meridian-sponsored-notice` für `notice`), Sprache aus `meridian_current_request_locale()` |
| `meridian_post_sponsored_class($post)` | `' meridian-sponsored-teaser'` für Karten und Listenzeilen gekennzeichneter Beiträge, sonst `''` |

Stellen: vor jedem Update-Badge (`partials/blog-list-cards.php`, `partials/blog-grid-cards.php`, `partials/home-landing.php`, viermal in `home.php`), in der Einzelansicht vor der Kategorie über dem Titel (`single`) und als Hinweiskasten vor dem Inhalt (`notice`), kompakt (`compact`) in Seitenleiste, verwandten Beiträgen, der Liste neuer Beiträge der Startseite und auf der 404-Seite. Die Aufrufe stehen in bestehenden Zeilen, damit die Ausgabe nicht gekennzeichneter Beiträge byte-gleich bleibt.

Gestaltung (`style.css`): Badge weiß auf `#9a3412` (Kontrast 7,3:1), mindestens 0,72 rem, fett, in Großbuchstaben, Text statt Farbe allein; Teaser mit Rahmenlinie links in derselben Farbe und hellem Hintergrund `#fff7ed`; Hinweiskasten `#7c2d12` auf `#fff7ed`. Der optionale Werbehinweis an Links (`.cms-ad-marker`, *SEO → Technisches SEO*) erscheint in gedämpfter Textfarbe. Eigene Themes gestalten `.cms-sponsored-badge`, `.cms-sponsored-notice` und `.cms-ad-marker` selbst; ohne eigene Regeln stehen die Texte ungestaltet, bleiben aber lesbar.

Das Update-Badge (`meridian_post_update_badge()`) übersetzt seinen Text seit 4.3.5 über `theme.post.update_badge` (Englisch ebenfalls „UPDATE“).

Formulare in `blog.php` und `blog-single.php` (seit 4.3.6): Die Felder des Kommentarformulars tragen IDs mit der Beitrags-ID (`comment-author-<id>`, `comment-email-<id>`, `comment-text-<id>`), ihre `<label for>` verweisen darauf; das Sternchen der Pflichtfelder ist für Screenreader verborgen (`aria-hidden`), die Pflicht kündigt `required` an. Das Suchfeld der Blog-Sidebar hat ein `aria-label` (Text aus `theme.search.articles_placeholder`). Eigene Vorlagen, die diese Formulare überschreiben, sollten die Verknüpfung beibehalten.

Die Theme-Klasse `MeridianCMSDefaultTheme` registriert: Preconnect/Fonts/Styles/Meta/Custom-Styles/Custom-Header-Code im `head` (Prioritäten 1–99), Skripte und Theme-Cookie-Banner in `before_footer`, Menüpositionen über `register_menu_locations` und Standardmenüs in `cms_init`.

### Wiederverwendbare Core-Komponenten

| Komponente | Nutzung im Theme |
|---|---|
| Gerenderter Inhalt | `$page['content']` / Beitragsinhalt: Editor.js-HTML inkl. Inhaltsverzeichnis, Tabellen-/Hub-Shortcodes, Lazy Loading |
| Inhaltsverzeichnis | automatisch nach TOC-Einstellungen ([../admin/pages-posts/TOC.md](../admin/pages-posts/TOC.md)) |
| Menüs | `ThemeManager::instance()->getMenu('<position>')` |
| Tabellen & Hub-Sites | Shortcodes `[site-table id="…"]`, `[hub-site id="…"]` |
| SEO-Head | über `head` (Meta, Open Graph, Twitter, Canonical, Hreflang, JSON-LD) |
| Kommentare | Formular an `POST /comments/post` mit Token `comment_<postId>`; freigegebene Kommentare über `CommentService::getApprovedForPost()`; ist `edited_at` gesetzt, zeigt das Theme „Bearbeitet vom Administrator“ |
| Favoriten und andere Formulare mit dauerhaftem Token | Das Theme meldet das Formular über den Filter `cms_public_form_persistent_token` an (Rückgabe `['action' => …, 'token' => …]`), der Router prüft das Token dann mit `verifyPersistentToken()`. Den festen Sonderweg für die PHINIT-Favoriten (`phinit_toggle_favorite`, Token `phinit_favorite_<typ>_<id>`) gibt es seit 4.3.6 nicht mehr |
| Logout | `<form method="post" action="/logout">` mit `csrf_token` aus `Security::generateToken('logout')` |
| Consent | `CookieConsentService`: eigener Banner nur, wenn nicht extern verwaltet |
| Editor.js-Blöcke | Zeitleiste (`.cms-timeline`) und Vorfallsanzeige (`.cms-incidents`) kommen als fertiges HTML im Inhalt; Styles und Skripte lädt der Core über `head`/`body_end`, Farben über Theme-Variablen ([THEME-DEVELOPMENT.md §9](THEME-DEVELOPMENT.md#9-änderungen-für-themes-in-420)) |
| Einbettungen | Videos und Embeds fremder Anbieter als Zwei-Klick-Platzhalter; `iframe` erst nach Klick oder Einwilligung „Externe Medien“ |
| PDF-Export | `?pdf=1` an einer Seiten- oder Beitrags-URL liefert die Seite als PDF (`Router::streamContentAsPdf()`, Dompdf): im Theme als „PDF“-Link anbieten. Höchstens zwei Erzeugungen laufen gleichzeitig; weitere Aufrufe erhalten 503 mit `Retry-After: 10` |

### Regeln

- Nur Komponenten verwenden bzw. dokumentieren, deren Template, Stylesheet oder Skript im Runtime-Theme existiert.
- Dynamische Ausgaben escapen; Partials über `require __DIR__ . '/partials/…'` einbinden.
- Barrierefreiheit: Überschriftenhierarchie, `alt`-Texte, Fokuszustände, Tastaturbedienung der Navigation.

### Verwandte Dokumente

[THEME-DEVELOPMENT.md](THEME-DEVELOPMENT.md) · [DESIGN-SYSTEM.md](DESIGN-SYSTEM.md) · [JAVASCRIPT.md](JAVASCRIPT.md)
