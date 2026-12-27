# 365CMS 4.3.5: Design und Datenfluss

> **Stand:** 2026-12-27 | **Basis:** 4.3.3 / Schema v28 | **Gilt für:** Pakete L-xx und S-xx in [CATALOG.md](CATALOG.md)

## 1. Ist-Stand: Weg eines Links

| Stufe | Stelle | Verhalten heute |
|---|---|---|
| Link anlegen (Beiträge, Seiten) | `CMS/assets/js/admin-content-editor.js:2880-2899` | `window.prompt`, dann `execCommand('createLink')` |
| Attribute nach dem Anlegen | `admin-content-editor.js:2863-2878` | jede http(s)-URL: `target="_blank" rel="noopener noreferrer"`, vorhandenes `rel` wird überschrieben |
| Auswahl-Leiste | `admin-content-editor.js:2949-3012`, Bindung `3014-3068` | nur bei echter Auswahl; eingeklappter Cursor blendet aus (`3034`) |
| Kontexte mit Leiste | `CMS/admin/posts.php:500`, `CMS/admin/pages.php:383` | nur Beiträge und Seiten; Hub, Rechtstexte, Inline-Boot, Plugins ohne Link-UI |
| Inline-Toolbar | `CMS/assets/js/editor-init.js:5492` | global `false`; `hyperlink` registriert (`5500-5509`), aber ohne Wirkung |
| KB-Editoren | `CMS/assets/js/admin-knowledgebase.js:87-96` | Core-Tool `link` statt `hyperlink` |
| Client-Sanitizer (Laden, Einfügen) | `editor-init.js:485-641`, Link-Teil `575-605` | nur `href`, `title`, `target`; `_blank` bei jeder http(s)-URL ohne `target` (`582-584`); `rel`-Liste ohne `sponsored`/`ugc` (`590`) |
| Editor.js `save()` | `editor-init.js:664-707` (`getInlineSanitizeConfig`) | `a: href, title, target, rel`; `rel` bleibt unverändert |
| Server beim Speichern | `CMS/core/Services/EditorJs/EditorJsSanitizer.php:93` | ruft `EditorJsHtmlSanitizer::sanitizeInline` |
| Server-Sanitizer | `CMS/core/Services/EditorJs/EditorJsHtmlSanitizer.php:238-266`, `429-449` | wie Client; Liste in `431` ohne `sponsored`/`ugc` |
| Server beim Rendern | `CMS/core/Services/EditorJsRenderer.php:1649-1652` | dieselbe Funktion für alle Inline-Felder |
| Block-URL-Felder | `EditorJsRenderer.php:702, 744, 760, 828-831, 1106-1107, 1710` | `rel` fest im Code |
| Seiten-/Beitragsausgabe | `CMS/core/Router.php:1045-1069` | Renderer, Shortcodes, TOC, dann Filter `content_render` (`1066`) |
| RSS-Volltext | `CMS/core/Services/FeedService.php:291-299` | Renderer + Purifier `default`, **ohne** `content_render` |
| Purifier | `CMS/core/Services/PurifierService.php:196` | erlaubt `sponsored` und `ugc` bereits |

Gemessen mit `EditorJsHtmlSanitizer::sanitizeInline`:

| Eingabe | Ausgabe heute |
|---|---|
| `<a href="https://ext.example/x" rel="sponsored nofollow">` | `target="_blank" rel="nofollow noopener noreferrer"` |
| `<a href="https://ext.example/x" rel="ugc">` | `target="_blank" rel="noopener noreferrer"` |
| `<a href="https://365cms.de/intern">` (eigene Domain) | `target="_blank" rel="noopener noreferrer"` |
| `<a href="/intern" target="_self" rel="nofollow">` | unverändert |

## 2. Soll-Datenfluss

```text
Editor (Panel L-03)                 JSON (unverändertes Format)
  <a href title target rel>   ──►   Inline-HTML-String im Block
        │                                   │
        ▼                                   ▼
Client-Sanitizer (L-01)          Server-Sanitizer beim Speichern (L-01)
  ALLOWED_REL (JS-Kopie)            LinkRelPolicy::ALLOWED_REL
                                            │
                                            ▼
                              EditorJsRenderer → EditorJsHtmlSanitizer (L-01)
                                            │
                                            ▼
                Router::prepareRenderableContent → content_render (Plugins)
                                            │
                                            ▼
                SponsoredLinkPolicy::apply (S-06)  ◄── Kontext: _cms.sponsored des Beitrags
                                            │
                   ┌────────────────────────┼───────────────────────┐
                   ▼                        ▼                       ▼
           Theme (Badge S-07)        PDF/Vorschau (dasselbe   FeedService (S-09):
                                     vorbereitete HTML)       Policy nach purify()
```

- Das JSON bleibt unverändert. Neue `rel`-Werte stehen im vorhandenen `rel`-Attribut.
- Die Beitragsregel läuft **nach** `content_render`, damit auch Links aus Plugin-Filtern erfasst werden.
- Feeds umgehen `content_render`. Deshalb ruft `FeedService` die Policy direkt auf.

## 3. Link-Datenmodell (pro Link)

### Attribute

| Attribut | Erlaubte Werte | Regel |
|---|---|---|
| `href` | `http`, `https`, `mailto`, `tel`, relativ, `#…` | unverändert über `sanitizeEditableUrl` (`editor-init.js:414-433`) und `EditorJsHtmlSanitizer::sanitizeUrl` |
| `title` | Text, höchstens 160 Zeichen | unverändert |
| `target` | `_blank`, `_self` | das Panel setzt es immer ausdrücklich; fehlt es, gilt der bisherige `_blank`-Zwang für http(s) |
| `rel` | Tokens aus `ALLOWED_REL` | klein, ohne Duplikate, feste Reihenfolge (siehe unten) |

`ALLOWED_REL` (eine Quelle, D435-03):

```text
nofollow sponsored ugc noopener noreferrer external author bookmark license tag
```

Feste Reihenfolge bei der Ausgabe: zuerst `nofollow sponsored ugc`, dann `noopener noreferrer`, dann der Rest in
der Reihenfolge der Liste. Damit ist die Ausgabe idempotent und erzeugt keine Diffs zwischen Speichern und Rendern.

### Bedeutung im Panel

| Panel-Auswahl | `rel` (SEO-Teil) | Hinweis |
|---|---|---|
| Standard (folgen) | keiner der Werte `nofollow`, `sponsored`, `ugc` | `follow` und `dofollow` sind keine Tokens und werden nie geschrieben |
| Nicht folgen | `nofollow` | |
| Bezahlt / Werbung / Affiliate | `sponsored` | Google: bevorzugter Wert für bezahlte Links |
| Nutzerinhalt | `ugc` | |

- `nofollow`, `sponsored` und `ugc` sind Kontrollkästchen und kombinierbar. Eine Schnellwahl „Standard / Nicht
  folgen / Bezahlt / Nutzerinhalt“ setzt die Kästchen.
- `noopener noreferrer`: bei `target="_blank"` immer gesetzt und im Panel nur angezeigt. Bei `_self` wählbar.
- `external`, `author`, `bookmark`, `license`, `tag`: unter „Erweitert“.
- Unbekannte Tokens fallen beim Speichern weg. Das Panel zeigt sie vorher als Hinweis an.

## 4. Eigenschaftsbereich im Editor

### Einbindung

- Neues Modul `bindCmsLinkProperties(holder, editor)` in `CMS/assets/js/editor-link-properties.js` (ES5, IIFE,
  wie `editor-init.js`), registriert als `window.CmsEditorLinkProperties`.
- Anbinden in `createCmsEditor` (`editor-init.js:5760`) im `onReady` neben `bindCmsBlockClipboardBehavior`
  (`5885-5887`), nur bei `!readOnly`. Aufräumen in `editor.destroy` (Muster `5928-5936`).
- `createCmsEditor` ist der gemeinsame Einstieg. Damit gilt das Panel in Beiträgen, Seiten, KB, Hub-Sites,
  Rechtstexten, Inline-Boot und Plugin-Editoren.
- Laden über die Asset-Liste in `CMS/core/Services/EditorJs/EditorJsAssetService.php` (vor `editor-init.js`).

### Auslöser

| Weg | Auslöser | Verhalten |
|---|---|---|
| Maus | `mouseover` auf `a[href]` in `[contenteditable="true"]` im Holder | öffnet nach etwa 300 ms; schließt nach etwa 200 ms, wenn Zeiger weder auf Link noch auf Panel liegt |
| Tastatur | Cursor (eingeklappt) in einem `<a>` | kleiner Hinweis „Link-Eigenschaften (Strg+K)“ mit `aria-live="polite"`, ohne Fokus zu nehmen |
| Kürzel | Strg+K (macOS: Cmd+K) bei Cursor in einem Link oder bei markiertem Text | öffnet das Panel und fokussiert das URL-Feld; ohne Link und ohne Auswahl passiert nichts (D435-11) |
| Auswahl-Leiste | Knopf „Link“ in `admin-content-editor.js:2962-2965` | öffnet das Panel für die Auswahl statt `window.prompt` |
| Touch | Tippen auf einen Link im Editor | öffnet das Panel unter dem Link |

### Panel

- `role="dialog"`, `aria-label` „Link-Eigenschaften“ / „Link properties“, `aria-modal="false"`.
- Felder: URL, Titel, „In neuem Tab öffnen“, Beziehung (Kontrollkästchen), „Erweitert“ (einklappbar).
- Anzeige „intern“ oder „extern“ über den Host-Vergleich mit `window.location.host` und einer neuen Option `siteHosts` (aus `SITE_URL` und `cms_runtime_base_url()`), die der Server in die Editor-Konfiguration schreibt.
  Bei internen Links Warnhinweis an `nofollow` und `sponsored`.
- Knöpfe: Übernehmen, Link entfernen (Inhalt bleibt, `<a>` wird aufgelöst), Öffnen (neuer Tab, `noopener`).
- Escape schließt, stellt den gesicherten `Range` wieder her und setzt den Fokus zurück an den Link.
- Nach „Übernehmen“ und „Entfernen“: `notifyToolChanged(editable)` (`editor-init.js:1889-1900`), damit
  `createCmsEditor` speichert und `onChange` auslöst.
- Das Panel hängt an `document.body`, trägt `data-cms-editor-ui="true"` und `data-mutation-free="true"`. Damit
  ignoriert der Mutation-Beobachter es (`admin-content-editor.js:1717`).
- CSS in `CMS/assets/css/admin.css` neben `.cms-editor-selection-bubble` (`6315ff.`).

## 5. Beitragsflag „Gesponsert / Anzeige“

### Speicherung (D435-01)

Reservierter Schlüssel in `posts.post_meta_json`:

```json
{
  "_cms": {
    "sponsored": {
      "v": 1,
      "enabled": true,
      "label": "anzeige",
      "sponsor_name": "Beispiel GmbH",
      "sponsor_url": "https://beispiel.example/",
      "disclosure": "",
      "set_by": 12,
      "set_at": "2026-12-27T10:15:00+01:00"
    }
  }
}
```

| Schlüssel | Typ | Erlaubte Werte |
|---|---|---|
| `v` | int | `1` |
| `enabled` | bool | |
| `label` | string | `anzeige`, `werbung`, `gesponsert` (D435-07) |
| `sponsor_name` | string | höchstens 150 Zeichen, reiner Text |
| `sponsor_url` | string | nur `http`/`https`, höchstens 500 Zeichen, sonst leer |
| `disclosure` | string | höchstens 300 Zeichen, reiner Text; leer = Standardtext |
| `set_by`, `set_at` | int, string | vom Server gesetzt, nie aus dem Formular |

Ist `enabled` falsch, wird der ganze Block `_cms.sponsored` entfernt. Andere Schlüssel unter `_cms` bleiben
unberührt; der Namensraum ist für künftige Kernfelder reserviert.

### Warum diese Spalte

- `post_meta_json` gibt es seit Schema v21 (`CMS/core/SchemaManager.php:578`). Frontend-Abfragen laden sie über
  `SELECT p.*` (`CMS/core/Routing/ThemeRouter.php:744, 838, 1010, 1140, 1255, 1379`).
- Der Inhaltsaustausch überträgt sie schon (`CMS/core/Services/Exchange/ContentRowExchangeProvider.php:43, 251`).
- `posts.updated_at` steigt bei jeder Änderung (`ON UPDATE CURRENT_TIMESTAMP`, `SchemaManager.php:585`). Caches
  und ETags (`CMS/core/Router.php:913-935`) folgen ohne Zusatzarbeit.
- `seo_meta` scheidet aus: eine neue Spalte dort wäre eine versteckte Schemaänderung
  (`CMS/core/Services/SEO/SeoMetaRepository.php:150-166`).

### Speicherpfad und Fallen

| Pfad | Stelle | Maßnahme |
|---|---|---|
| Formular speichern | `PostsModule.php:964-966` erzeugt `post_meta_json` neu aus der Vorlage; ohne Vorlagenfelder `null` (`3242-3244`) | `SponsoredContentHooks` am Filter `cms_prepare_post_save_payload` (`PostsModule.php:1152-1155`) führt `_cms` **nach** der Vorlage zusammen |
| Vorlagenfelder | `sanitizeTemplateIdentifier` lässt `_` zu (`PostsModule.php:3156-3162`) | Feldnamen mit `_`-Präfix ablehnen, damit `_cms` reserviert bleibt |
| Formularfelder fehlen (Bulk, Workflow, Papierkorb, Restore) | Filter läuft ohne `sponsored_*` im Request | vorhandenen `_cms`-Block aus der DB-Zeile übernehmen, nicht löschen |
| Mitgliederbereich | `saveMemberDraft()` (`PostsModule.php:839-877`) flacht Arrays in `post_meta` ab (`851-858`) | `_cms` ist ein Objekt und ginge verloren; Erhalt über denselben DB-Fallback im Hook; Mitglieder können das Flag nicht ändern (Formular ohne Felder) |
| Entwurfsvorschau | `CMS/admin/posts.php:390-392` baut `post_meta_json` aus `post_meta` | Vorschau ruft `SponsoredContentService::mergeIntoMetaJson()` |
| Sprachkopie DE→EN | `CMS/core/Services/ContentLanguageCopyService.php:89` | `normalizeJsonObject` behält `_cms`; Test |
| Import (Exchange) | `ContentRowExchangeProvider.php:251` prüft nur gültiges JSON | `_cms.sponsored` über `SponsoredContentService::normalizeStored()` prüfen; unbekannte Schlüssel verwerfen |

### Admin-Oberfläche

- Neue Feldgruppe direkt unter „Aktualisierungsdatum (öffentlich sichtbar)“ in
  `CMS/admin/views/posts/edit.php:862-880`, gleiche Markup-Struktur (`fieldset.cms-editor-panel__group`).
- Felder: `sponsored_enabled` (Kontrollkästchen „Gesponserter Beitrag (Anzeige)“), `sponsored_label` (Auswahl),
  `sponsor_name`, `sponsor_url`, `sponsored_disclosure`. Die Zusatzfelder erscheinen erst bei aktivem Kästchen.
- Hinweistext: „Bezahlte oder mit Gegenleistung verbundene Beiträge müssen am Anfang klar als ‚Anzeige‘ oder
  ‚Werbung‘ erkennbar sein. Information, keine Rechtsberatung.“
- Feldnamen bewusst nicht `post_meta[...]`, damit die Vorlagenlogik sie nicht verarbeitet.
- Beitragsliste: kleines Kennzeichen in der Titelspalte und Filter „Nur Anzeigen“.

### Rechte (D435-14)

| Aktion | Recht |
|---|---|
| Flag setzen oder Felder ändern | Bearbeitungsrecht am Beitrag (`posts.edit` bzw. `edit_own_posts`) |
| Flag bei veröffentlichtem Beitrag entfernen | zusätzlich Veröffentlichungsrecht über `ContentWorkflow::canPublishWith` (`CMS/core/Services/Content/ContentWorkflow.php:117`) |
| Ohne Recht | Server behält den alten Zustand und meldet es, Muster SEC-410-28 (`PostsModule.php:1080-1088`) |

### Nachweis

- Jede Änderung (an, aus, Kennzeichnung, Sponsor) schreibt einen Eintrag über `CMS\AuditLogger::log`
  (`CMS/core/AuditLogger.php:66`) mit Beitrags-ID, altem und neuem Zustand. Keine Revision (D435-13).
- Die Wiederherstellung einer Revision lässt das Flag unverändert, weil `post_revisions` kein
  `post_meta_json` hat (`CMS/core/Services/PostRevisionService.php:200, 963`). Das steht in der Admin-Doku.

## 6. Ausgabe

### Helfer im Kern

- `cms_post_sponsorship(array|object $post): ?array` in `CMS/includes/functions/` (neben
  `cms_post_publication_where`, `options-runtime.php:384`). Liest `post_meta_json`, gibt normalisierte Daten oder
  `null` zurück. Filter `cms_post_sponsorship`.
- `cms_post_sponsored_badge(array|object $post, string $context = 'list'): string` liefert escaptes HTML.
  Filter `cms_sponsored_badge_html`. Externe Themes wie `cms-phinit` nutzen nur diese beiden Funktionen.

### Badge-Parität mit „Aktualisiert“

| Ausgabestelle | Update-Badge heute | Sponsored-Badge |
|---|---|---|
| `CMS/themes/cms-default/partials/blog-list-cards.php:85` | ja | ja, **vor** dem Titel bzw. vor dem Update-Badge |
| `partials/blog-grid-cards.php:102` | ja | ja |
| `partials/home-landing.php:475` | ja | ja |
| `home.php:193, 251, 303, 324` | ja | ja |
| `blog-single.php` Eyebrow (`126-132`) | nein (nur Meta-Zeile `29-30`) | ja, in der Eyebrow vor dem Titel |
| `blog-single.php` Inhaltsanfang | nein | Hinweiskasten „Anzeige · in Zusammenarbeit mit {Sponsor}“ |
| „Neueste“ und „Verwandte“ (`functions.php:2148, 2178`) | nein, Spalten fehlen | Abfragen um `p.post_meta_json, p.content_updated_at` erweitern; beide Badges |

- Theme-Funktion `meridian_post_sponsored_badge()` neben `meridian_post_update_badge()`
  (`functions.php:1414-1422`), ruft den Kernhelfer.
- Eigene Klasse `.meridian-sponsored-badge` in `style.css`. Nicht den Stil von `.meridian-update-badge`
  übernehmen (`style.css:2037`: 0,56 rem, Farbe `--ink-ghost`), denn Werbung muss klar erkennbar sein.
  Mindestens 0,7 rem, fett, Kontrast ab 4,5:1, Text statt Icon.
- Gleichzeitig `[UPDATE]` übersetzbar machen (`theme.post.update_badge`).
- Sind beide gesetzt, erscheinen beide Badges, das Anzeige-Badge zuerst.

### i18n-Schlüssel

| Schlüssel | de | en |
|---|---|---|
| `theme.post.sponsored.anzeige` | Anzeige | Advertisement |
| `theme.post.sponsored.werbung` | Werbung | Advertising |
| `theme.post.sponsored.gesponsert` | Gesponsert | Sponsored |
| `theme.post.sponsored.disclosure` | Dieser Beitrag entstand in Zusammenarbeit mit {sponsor}. | This post was created in cooperation with {sponsor}. |
| `theme.post.sponsored.disclosure_generic` | Dieser Beitrag ist eine bezahlte Kooperation. | This post is a paid partnership. |
| `theme.post.update_badge` | UPDATE | UPDATE |

Admin-Texte (Feldgruppe, Panel) unter `admin.posts.sponsored.*` und `admin.editor.link_properties.*`.

### Linkregel bei gesponserten Beiträgen

- `CMS\Services\Content\SponsoredLinkPolicy::apply(string $html, LinkContext $ctx): string`, gebaut auf
  `LinkRelPolicy` (L-02).
- Aufruf in `Router::prepareRenderableContent` direkt **nach** `content_render` (`Router.php:1066`), für
  `$type === 'post'`. Der Kontext kommt über `$options['link_context']`; `ThemeRouter.php:1338` und `1395` haben
  die Zeile schon. Fehlt die Option, lädt ein Resolver das Flag per ID mit Cache pro Anfrage.
- In `FeedService` direkt nach `purify()` (`FeedService.php:292-293`) mit der Feed-Zeile (`p.*`).
- Abgedeckt ohne Zusatzarbeit: Vorschau, PDF (`ThemeRouter.php:1340-1346` nutzt den vorbereiteten Inhalt),
  wiederverwendbare Blöcke (`CMS/core/Services/ReusableBlocks/ReusableBlockService.php:78`), Columns, Accordion,
  SiteTable-Shortcodes, alle Block-URL-Felder aus Abschnitt 1, weil die Regel auf dem fertigen HTML arbeitet.
- Nicht nötig: Auszüge (`functions.php:1426-1440`, `strip_tags`), Feed-Beschreibung, Suchindex, Newsletter
  (liest keine Beiträge).

### Vorrangtabelle

| Link | Beitragsflag | `rel` gespeichert | `rel` ausgegeben |
|---|---|---|---|
| extern | aus | (leer) | `noopener noreferrer` bei `_blank`, sonst leer (wie heute) |
| extern | aus | `nofollow` | `nofollow noopener noreferrer` |
| extern | aus | `sponsored` | `sponsored noopener noreferrer` (+ optional sichtbarer Werbehinweis, S-10, D435-18) |
| extern | an | (leer) | `nofollow sponsored noopener noreferrer` (D435-06: `nofollow` per Einstellung, Standard an) |
| extern | an | `ugc` | `nofollow sponsored ugc noopener noreferrer` |
| extern | an | „Standard (folgen)“ | wie „leer“: Flag gewinnt, `sponsored` wird ergänzt (D435-05) |
| intern (eigener Host, relativ, `#`) | an | (leer) | unverändert, Flag wirkt nie auf interne Links |
| intern | beliebig | `nofollow` | bleibt; das Panel hat beim Setzen gewarnt |
| `mailto:`, `tel:` | an | beliebig | unverändert |

Grundsätze: Die Regel fügt nur hinzu (Vereinigungsmenge), sie entfernt keine Tokens. Zweimal angewendet ergibt
dasselbe wie einmal. Das gespeicherte JSON wird nie umgeschrieben.

### SEO-Ausgabe

| Bereich | Stelle | Änderung |
|---|---|---|
| JSON-LD | `CMS/core/Services/SEO/SeoSchemaRenderer.php:175-185` (`buildArticleThing`), Daten über `content_source` (`SeoHeadRenderer.php:231`) | bei Sponsorname `sponsor: {@type: Organization, name, url}`; Typ bleibt (D435-15) |
| Meta robots | `SeoHeadRenderer.php:217-218` | unverändert, kein automatisches `noindex` |
| `og:title` | | unverändert |
| RSS | `FeedService.php:262-288` | Titelpräfix „Anzeige: “ (Sprache des Feeds) und `<category>` mit dem Label (D435-16) |
| News-Sitemap | `CMS/core/Services/SEO/SeoSitemapService.php:809-822` | gesponserte Beiträge ausschließen, Einstellung `seo_sitemap_news_exclude_sponsored` in `CMS/admin/modules/seo/SeoSuiteModule.php` (neben `seo_sitemap_news_enabled`, Zeile 95), Standard an (D435-17) |
| Hauptsitemap | `SeoSitemapService.php:748, 776` | unverändert |
| SEO-Analyse | `CMS/core/Services/SeoAnalysisService.php:326-345` | Hosterkennung auf `LinkRelPolicy::isExternal` umstellen (L-02) |

### Weitere Kanäle

| Kanal | Stand | 4.3.5 |
|---|---|---|
| Newsletter | `CMS/core/Services/Newsletter/` liest keine Beiträge | keine Änderung; künftige Beitragsausgabe muss `cms_post_sponsorship()` nutzen |
| API | `CMS/core/Routing/ApiRouter.php:351, 457` liefert weder `post_meta_json` noch gerenderten Inhalt | optional Feld `sponsored` (bool) und `sponsored_label` (S-11) |
| Suche | `SearchDocument` ohne Meta (`SearchDocument.php:23-31`) | kein Badge; Folgepunkt |
| Hub-Sites | `CMS/core/Services/SiteTable/SiteTableHubRenderer.php:241, 776` ohne Beitragskontext | prüfen, ob Beitrags-Teaser erscheinen; wenn ja, Folgepunkt |
| Seitencache | `Router.php:890-911` | `updated_at` steigt, Cache verfällt beim Speichern |
| Feed-Cache | `FeedService.php:73, 196-209` | prüfen, dass `invalidatePublicFeedCache()` nach `cms_after_post_save` läuft |

## 7. Block-URL-Felder (optional, L-07)

- `button` und `linkTool` bekommen optional `data.rel` als String mit Tokens aus `nofollow sponsored ugc`.
- Speichern: Schlüssel-Allowlist in `EditorJsSanitizer.php:227-243` erweitern; JS-`ButtonTool.sanitize`
  (`editor-init.js:4294`) um `rel` ergänzen.
- Ausgabe: `EditorJsRenderer.php:760` und `1106-1107` hängen die Tokens über `LinkRelPolicy::normalizeRel` an.
- Fehlt `data.rel`, bleibt die Ausgabe wie heute. Alte JSON-Daten bleiben gültig.
- Alle anderen Block-URLs (Bildquelle, Anhänge, Embed-Link, Timeline, Vorfälle, Markdown-Links) erfasst nur die
  Beitragsregel.
