# 365CMS 4.3.5: Design und Datenfluss

> **Stand:** 2026-12-27 | **Basis:** 4.3.4 / Schema v28 (Fundstellen geprüft am 27.12.2026) | **Gilt für:** Pakete L-xx und S-xx in [CATALOG.md](CATALOG.md)

## 1. Ist-Stand: Weg eines Links

| Stufe | Stelle | Verhalten heute |
|---|---|---|
| Link anlegen (Beiträge, Seiten) | `CMS/assets/js/admin-content-editor.js:2880-2899` | `window.prompt` (`2888`), dann `execCommand('createLink')` |
| Attribute nach dem Anlegen | `admin-content-editor.js:2863-2878` | jede http(s)-URL: `target="_blank" rel="noopener noreferrer"`, vorhandenes `rel` wird überschrieben |
| Auswahl-Leiste | `admin-content-editor.js:2949-3012`, Bindung `3014-3068` | nur bei echter Auswahl; eingeklappter Cursor blendet aus (`3034`) |
| Kontexte mit Leiste | `CMS/admin/posts.php:500`, `CMS/admin/pages.php:383` | nur Beiträge und Seiten; Hub, Rechtstexte, Inline-Boot, Plugins ohne Link-UI |
| Inline-Toolbar | `CMS/assets/js/editor-init.js:5507` | global `false`; `hyperlink` registriert (`5515-5524`, Kürzel `CMD+L`), aber ohne Wirkung |
| KB-Editoren | `CMS/assets/js/admin-knowledgebase.js:87-96` | Inline-Toolbar wieder an, Core-Tool `link` statt `hyperlink`; dessen Regel `a: {href, target: "_blank", rel: "nofollow"}` (minifiziert in `CMS/assets/editorjs/editorjs.umd.js`, Editor.js 2.31.7) kann `rel` beim `save()` überschreiben |
| Client-Sanitizer (Laden, Einfügen) | `editor-init.js:500-656`, Link-Teil `575-621` | `href`, `title`, `target`, `rel`; `_blank` bei jeder http(s)-URL ohne `target` (`597-599`); `rel`-Liste ohne `sponsored`/`ugc` (`605`); Auswertung in einem inerten `<template>` (`658-665`) |
| Trusted Types beim Setzen von HTML | `CMS/assets/js/cms-csp-runtime.js:76ff.` (`default`-Policy mit DOMPurify 3.5.2) | `rel` steht in der Standard-Attributliste von DOMPurify und bleibt erhalten |
| Editor.js `save()` | `editor-init.js:679-722` (`getInlineSanitizeConfig`), genutzt von den CMS-Tools für Absatz und Überschrift (`2722`, `2773`) | `a: href, title, target, rel`; `rel` bleibt unverändert. Offizielle Tools ohne eigene Regel (`table` 2.4.6, `EditorjsList`) im Browser prüfen |
| Server beim Speichern | `CMS/core/Services/EditorJs/EditorJsSanitizer.php:93` | ruft `EditorJsHtmlSanitizer::sanitizeInline` |
| Server-Sanitizer | `CMS/core/Services/EditorJs/EditorJsHtmlSanitizer.php:238-266`, `429-449` | wie Client; Liste in `431` ohne `sponsored`/`ugc` |
| Server beim Rendern | `CMS/core/Services/EditorJsRenderer.php:1649-1652` | dieselbe Funktion für alle Inline-Felder |
| Block-URL-Felder | `EditorJsRenderer.php:702, 744, 760, 828-831, 1106-1107, 1710` | `rel` fest im Code |
| Seiten-/Beitragsausgabe | `CMS/core/Router.php:1045-1069` | Renderer, Shortcodes, TOC, dann Filter `content_render` (`1066`); Aufrufer für Beiträge `CMS/core/Routing/ThemeRouter.php:1338` (Einzelansicht, auch PDF) und `1395` (Vorschau-Link) |
| RSS-Volltext | `CMS/core/Services/FeedService.php:291-299` | Renderer + Purifier `default`, **ohne** `content_render` |
| Purifier | `CMS/core/Services/PurifierService.php:196` | erlaubt `sponsored` und `ugc` bereits |

Gemessen mit `EditorJsHtmlSanitizer::sanitizeInline` (Stand 4.3.4, PHP 8.5, 27.12.2026):

| Eingabe | Ausgabe heute |
|---|---|
| `<a href="https://ext.example/x" rel="sponsored nofollow">` | `target="_blank" rel="nofollow noopener noreferrer"` |
| `<a href="https://ext.example/x" rel="ugc">` | `target="_blank" rel="noopener noreferrer"` |
| `<a href="https://365cms.de/intern">` (eigene Domain) | `target="_blank" rel="noopener noreferrer"` |
| `<a href="/intern" target="_self" rel="nofollow">` | unverändert |
| `<a href="https://ext.example/x" rel="noopener noreferrer nofollow">` | unverändert (Reihenfolge der Eingabe bleibt) |
| `<a href="https://ext.example/x" data-x="1" class="c" rel="external nofollow">` | `target="_blank" rel="external nofollow noopener noreferrer"` (`data-*`, `class` entfernt) |
| `<a href="//ext.example/x">` (protokollrelativ) | unverändert, ohne `target` und `rel`; gilt im Client (`editor-init.js:437`) und im Server als relativ |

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
| `href` | `http`, `https`, `mailto`, `tel`, relativ, `#…` | unverändert über `sanitizeEditableUrl` (`editor-init.js:429-448`) und `EditorJsHtmlSanitizer::sanitizeUrl` |
| `title` | Text, höchstens 160 Zeichen | unverändert |
| `target` | `_blank`, `_self` | das Panel setzt es immer ausdrücklich; fehlt es, gilt der bisherige `_blank`-Zwang für http(s) |
| `rel` | Tokens aus `ALLOWED_REL` | klein, ohne Duplikate, Reihenfolge der Eingabe (siehe unten) |

`ALLOWED_REL` (eine Quelle, D435-03):

```text
nofollow sponsored ugc noopener noreferrer external author bookmark license tag
```

Reihenfolge bei der Ausgabe: erlaubte Tokens in der Reihenfolge der Eingabe, Dubletten entfernt, fehlende
Pflicht-Tokens (`noopener noreferrer` bei `_blank`, `sponsored` und `nofollow` aus der Beitragsregel) hinten
angehängt. Das ist das heutige Verhalten von Client, Server und Purifier (`EditorJsHtmlSanitizer.php:429-449`,
`PurifierService.php:517-529`), es ist idempotent und lässt die Ausgabe gespeicherter Inhalte byte-gleich. Eine
feste Sortierung (früherer Entwurf) hätte z. B. `noopener noreferrer nofollow` zu `nofollow noopener noreferrer`
umgestellt und die vom Purifier erzeugte Folge `nofollow noreferrer noopener ugc` verändert, die bestehende Tests
festhalten.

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
- Protokollrelative URLs (`//host/…`) gelten für die Beitragsregel und die Anzeige „extern“ als extern, wie im
  Purifier (`PurifierService.php:478-481`), obwohl die Sanitizer sie als relativ durchlassen.

## 4. Eigenschaftsbereich im Editor

### Einbindung

- Neues Modul `bindCmsLinkProperties(holder, editor)` in `CMS/assets/js/editor-link-properties.js` (ES5, IIFE,
  wie `editor-init.js`), registriert als `window.CmsEditorLinkProperties`.
- Anbinden in `createCmsEditor` (`editor-init.js:5829`) im `onReady` neben `bindCmsBlockClipboardBehavior`
  (`5952-5957`), nur bei `!readOnly`. Aufräumen in `editor.destroy` (`6003ff.`).
- `createCmsEditor` ist der gemeinsame Einstieg. Aufrufer heute: `admin-content-editor.js` (Beiträge, Seiten),
  `admin-hub-site-edit.js`, `admin-legal-sites.js`, `CMS/admin/legal-sites.php`,
  `CMS/admin/partials/editorjs-inline-boot.php:342` (auch KB) und das Inline-Skript von `EditorJsAssetService`.
  Nachtrag 4.3.6: `editorjs-inline-boot.php` wurde nie eingebunden und ist entfernt (REFS-11).
  Plugins, die `createCmsEditor` nutzen, bekommen das Panel ohne Zutun.
- Laden über `getEditorJsUrls()` in `CMS/core/Services/EditorJs/EditorJsAssetService.php:522-544`, direkt vor
  `js/editor-init.js` (`541`).

### Auslöser

| Weg | Auslöser | Verhalten |
|---|---|---|
| Maus | `mouseover` auf `a[href]` in `[contenteditable="true"]` im Holder | öffnet nach etwa 300 ms; schließt nach etwa 200 ms, wenn Zeiger weder auf Link noch auf Panel liegt |
| Tastatur | Cursor (eingeklappt) in einem `<a>` | kleiner Hinweis „Link-Eigenschaften (Strg+K)“ mit `aria-live="polite"`, ohne Fokus zu nehmen |
| Kürzel | Strg+K (macOS: Cmd+K) bei Cursor in einem Link oder bei markiertem Text | öffnet das Panel und fokussiert das URL-Feld; ohne Link und ohne Auswahl passiert nichts (D435-11) |
| Auswahl-Leiste | Knopf „Link“ in `admin-content-editor.js:2962-2965` | öffnet das Panel für die Auswahl statt `window.prompt` |
| Touch | Tippen auf einen Link im Editor setzt wie bisher den Cursor; der Hinweis aus der Tastatur-Zeile erscheint als Knopf „Link-Eigenschaften“ (mindestens 44 × 44 px) | Tippen auf den Knopf öffnet das Panel. Ein Öffnen bei jedem Tippen würde das Bearbeiten von Linktext auf Mobilgeräten blockieren |

### Panel

- `role="dialog"`, `aria-label` „Link-Eigenschaften“, `aria-modal="false"`.
- Öffnen per Hover nimmt keinen Fokus und lässt den Cursor im Text (WCAG 1.4.13: schließbar mit Escape ohne
  Zeigerbewegung, überfahrbar, bleibt offen). Öffnen per Kürzel oder Knopf setzt den Fokus in das URL-Feld.
- Felder: URL, Titel, „In neuem Tab öffnen“, Beziehung (Kontrollkästchen), „Erweitert“ (einklappbar).
- Anzeige „intern“ oder „extern“ über den Host-Vergleich mit `window.location.host` und den Hosts aus `SITE_URL`
  und `cms_runtime_base_url()`. Eine gemeinsame Editor-Konfiguration gibt es nicht (jeder Aufrufer übergibt eigene
  Optionen). Vorschlag: Attribut `data-cms-site-hosts` am `<body>` in `CMS/admin/partials/header.php`; fehlt es,
  zählt nur `window.location.host`. Nur Anzeige, keine Sicherheitsentscheidung. Bei internen Links Warnhinweis an
  `nofollow` und `sponsored`.
- Knöpfe: Übernehmen, Link entfernen (Inhalt bleibt, `<a>` wird aufgelöst), Öffnen (neuer Tab, `noopener`).
- Escape schließt, stellt den gesicherten `Range` wieder her und setzt den Fokus zurück an den Link.
- Nach „Übernehmen“ und „Entfernen“: `notifyToolChanged(editable)` (`editor-init.js:1904-1915`), damit
  `createCmsEditor` speichert und `onChange` auslöst. Das Undo-Plugin (`undo`, `editor-init.js:39`) muss die
  Änderung als eigenen Schritt aufnehmen; im Browser prüfen (Q-02).
- Das Panel hängt an `document.body` und trägt `data-cms-editor-ui="true"` und `data-mutation-free="true"`, wie
  die Auswahl-Leiste (`admin-content-editor.js:2981-2982`). `isEditorUiNode` erkennt UI-Knoten am Attribut
  `data-cms-editor-ui` (`admin-content-editor.js:1700-1714`).
- CSS in `CMS/assets/css/admin.css` neben `.cms-editor-selection-bubble` (`6325ff.`), mobil im Block ab `7027`.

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

- `post_meta_json` steht im Tabellenschema (`CMS/core/SchemaManager.php:578`) und wird für ältere Installationen
  zur Laufzeit ergänzt (`PostsModule.php:189`). Frontend-Abfragen laden sie über `SELECT p.*`
  (`CMS/core/Routing/ThemeRouter.php:744, 838, 1010, 1140, 1255, 1267, 1379`), der Feed ebenso
  (`CMS/core/Services/FeedService.php:238`).
- DE und EN liegen in derselben Zeile (`title_en`, `content_en`). Das Flag gilt deshalb für beide Sprachen.
- Der Inhaltsaustausch überträgt sie schon (`CMS/core/Services/Exchange/ContentRowExchangeProvider.php:43, 251`).
- Caches folgen ohne Zusatzarbeit: `posts.updated_at` hat `ON UPDATE CURRENT_TIMESTAMP`
  (`SchemaManager.php:586`), ETag und Last-Modified öffentlicher Seiten nutzen zusätzlich die seitenweite
  Inhaltsversion (`CMS/core/Router.php:914-948`), die nach `cms_after_post_save` und nach jeder schreibenden
  Admin-Anfrage steigt (`CMS/core/Bootstrap.php:978-1005`); damit sind auch Beitragslisten mit Badge und geänderte
  SEO-Einstellungen abgedeckt.
- `seo_meta` scheidet aus: eine neue Spalte dort wäre eine versteckte Schemaänderung
  (`CMS/core/Services/SEO/SeoMetaRepository.php:150-166`).

### Speicherpfad und Fallen

| Pfad | Stelle | Maßnahme |
|---|---|---|
| Formular speichern | `PostsModule.php:965` erzeugt `post_meta_json` neu aus der Vorlage; ohne Vorlagenfelder `null` (`3242-3244`) | `SponsoredContentHooks` am Filter `cms_prepare_post_save_payload` (`PostsModule.php:1153-1156`, Argumente `$savePayload, $post, $id, $userId`) führt `_cms` **nach** der Vorlage zusammen |
| Vorlagenfelder | `sanitizeTemplateIdentifier` lässt `_` zu (`PostsModule.php:3156-3162`) | Feldnamen mit `_`-Präfix ablehnen, damit `_cms` reserviert bleibt |
| Speichern ohne `sponsored_*` im Request (z. B. Mitglieder-Entwurf, Plugins, die `save()` aufrufen) | Filter läuft, Felder fehlen | vorhandenen `_cms`-Block aus der DB-Zeile (`$id`) übernehmen, nicht löschen. Ein verstecktes Feld `sponsored_present=1` im Adminformular unterscheidet „abgewählt“ von „nicht mitgeschickt“ |
| Bulk-Status, Revision wiederherstellen, Kalender | `PostsModule.php:1574-1579`, `2784-2787`, `CMS/core/Services/EditorialCalendarService.php:677` | rufen `save()` nicht auf und schreiben `post_meta_json` nicht; Test sichert das ab |
| Mitgliederbereich | `saveMemberDraft()` (`PostsModule.php:822-877`) flacht Arrays in `post_meta` ab (`850-860`) | `_cms` ist ein Objekt und ginge verloren; Erhalt über denselben DB-Fallback im Hook; Mitglieder können das Flag nicht ändern (Formular ohne Felder) |
| Entwurfsvorschau | `CMS/admin/posts.php:390-392` baut `post_meta_json` aus `post_meta` | Vorschau ruft `SponsoredContentService::mergeIntoMetaJson()` |
| Sprachkopie DE→EN | `PostsModule::copyGermanToEnglish()` (`PostsModule.php:1350-1403`) schreibt nur `title_en`, `content_en`, `excerpt_en` | keine Maßnahme; `ContentLanguageCopyService::buildPostGermanToEnglishPayload()` (`ContentLanguageCopyService.php:66-92`) wird im Kern nicht aufgerufen |
| Import (Exchange) | `ContentRowExchangeProvider.php:251` prüft nur gültiges JSON | `_cms.sponsored` über `SponsoredContentService::normalizeStored()` prüfen; unbekannte Schlüssel verwerfen; `set_by` stammt aus der Quellinstallation und wird auf das importierende Konto gesetzt |

### Admin-Oberfläche

- Neue Feldgruppe direkt unter „Aktualisierungsdatum (öffentlich sichtbar)“ in
  `CMS/admin/views/posts/edit.php:863-879`, gleiche Markup-Struktur (`fieldset.cms-editor-panel__group`). Die
  Texte der Nachbargruppe sind fest deutsch; die neue Gruppe nutzt `__()` wie `calendar.planned_at.*` (`851-860`).
- Felder: `sponsored_enabled` (Kontrollkästchen „Gesponserter Beitrag (Anzeige)“), `sponsored_label` (Auswahl),
  `sponsor_name`, `sponsor_url`, `sponsored_disclosure`. Die Zusatzfelder erscheinen erst bei aktivem Kästchen.
- Hinweistext: „Bezahlte oder mit Gegenleistung verbundene Beiträge sollten nach verbreiteter Auffassung schon am
  Anfang klar als ‚Anzeige‘ oder ‚Werbung‘ erkennbar sein. Ob die Kennzeichnung im Einzelfall genügt, prüft das CMS
  nicht. Information, keine Rechtsberatung.“
- Felder: ein verstecktes `sponsored_present=1`, damit ein abgewähltes Kästchen als „aus“ erkannt wird.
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
  (`CMS/core/AuditLogger.php:66-74`, Kategorie `AuditLogger::CAT_CONTENT`) mit Beitrags-ID, altem und neuem
  Zustand. Der Eintrag entsteht erst nach erfolgreichem Speichern in `cms_after_post_save`
  (`PostsModule.php:1258, 1312`); der Filter merkt sich dafür nur alt und neu. Keine Revision (D435-13).
- Die Wiederherstellung einer Revision lässt das Flag unverändert, weil `post_revisions` kein
  `post_meta_json` hat (`SchemaManager.php:612-641`, Spaltenlisten in
  `CMS/core/Services/PostRevisionService.php:200, 963`). Das steht in der Admin-Doku.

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
| `blog-single.php` Eyebrow (`127-132`) | nein (nur Meta-Zeile, „Aktualisiert“ in `159-161`) | ja, in der Eyebrow vor dem Titel |
| `blog-single.php` Inhaltsanfang (`207-208`) | nein | Hinweiskasten „Anzeige · in Zusammenarbeit mit {Sponsor}“ |
| „Neueste“ und „Verwandte“ (`functions.php:2163-2212`, Abfragen `2168`, `2198`) | nein, Spalten fehlen | Abfragen um `p.post_meta_json, p.content_updated_at` erweitern; beide Badges, wo die Vorlagen sie ausgeben (Seitenleisten in `blog.php:38`, `category.php:48`, `archive.php:33`, `author.php:38`, `404.php:16`; Verwandte in `blog-single.php:108-109`) |

- Theme-Funktion `meridian_post_sponsored_badge()` neben `meridian_post_update_badge()`
  (`functions.php:1434-1443`), ruft den Kernhelfer.
- Eigene Klasse `.meridian-sponsored-badge` in `style.css`. Nicht den Stil von `.meridian-update-badge`
  übernehmen (`style.css:2037`: 0,56 rem, Farbe `--ink-ghost` = `#6e6e68`, `style.css:24`), denn Werbung muss
  klar erkennbar sein. Mindestens 0,7 rem, fett, Kontrast ab 4,5:1, Text statt Icon. `cms-default` hat keinen
  dunklen Modus; geprüft wird der Kontrast gegen die tatsächlichen Hintergründe von Karte, Hero und Liste.
- Gleichzeitig `[UPDATE]` übersetzbar machen (`theme.post.update_badge`, heute fest in `functions.php:1441`). Der
  Standardtext bleibt `UPDATE`, damit sich die Ausgabe bestehender Seiten nicht ändert.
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

Admin-Texte der Feldgruppe unter `posts.sponsored.*` (ein Präfix `admin.` kennen die Sprachdateien nicht; Muster
`calendar.planned_at.*`). Die Panel-Texte stehen fest deutsch im JavaScript-Modul (D435-22).

### Linkregel bei gesponserten Beiträgen

- `CMS\Services\Content\SponsoredLinkPolicy::apply(string $html, LinkContext $ctx): string`, gebaut auf
  `LinkRelPolicy` (L-02).
- Aufruf in `Router::prepareRenderableContent` direkt **nach** `content_render` (`Router.php:1066`), für
  `$type === 'post'`. Der Kontext kommt über `$options['link_context']`; `ThemeRouter.php:1338` und `1395` haben
  die Zeile schon. Fehlt die Option, lädt ein Resolver das Flag per ID mit Cache pro Anfrage.
- In `FeedService` direkt nach `purify()` (`FeedService.php:293-294`) mit der Feed-Zeile (`p.*`, `238`).
- Technik: Die Regel parst das fertige HTML einmal und ändert nur `rel` an `<a>`. Vorschlag ist der HTML5-Parser
  `Dom\HTMLDocument` (PHP ab 8.4, Mindestversion des CMS 8.4.1 nach `CMS/config.php:30`). Gemessen am
  27.12.2026: Der libxml-Weg des Purifiers (`PurifierService.php:531-568`) schreibt SVG-Attribute klein
  (`viewBox` → `viewbox`) und löst `&nbsp;` auf, der HTML5-Parser behält `viewBox` und `&nbsp;`, ergänzt aber
  `=""` an booleschen Attributen. Beides ändert Bytes außerhalb der Links; deshalb läuft die Regel nur bei
  gesetztem Flag und vorhandenem `<a`, und Q-04 prüft alle Blocktypen (SVG, Mermaid, Code, Raw) auf gleiche
  Darstellung.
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
| extern | an | (leer) | `noopener noreferrer sponsored nofollow` (D435-06: `nofollow` per Einstellung, Standard an; angehängt in der Reihenfolge `sponsored`, `nofollow`) |
| extern | an | `ugc` | `ugc noopener noreferrer sponsored nofollow` |
| extern | an | „Standard (folgen)“ | wie „leer“: Flag gewinnt, `sponsored` wird ergänzt (D435-05) |
| intern (eigener Host, relativ, `#`) | an | (leer) | unverändert, Flag wirkt nie auf interne Links |
| intern | beliebig | `nofollow` | bleibt; das Panel hat beim Setzen gewarnt |
| `mailto:`, `tel:` | an | beliebig | unverändert |

Grundsätze: Die Regel fügt nur hinzu (Vereinigungsmenge, fehlende Tokens hinten), sie entfernt und sortiert
keine Tokens. Zweimal angewendet ergibt
dasselbe wie einmal. Das gespeicherte JSON wird nie umgeschrieben.

### SEO-Ausgabe

| Bereich | Stelle | Änderung |
|---|---|---|
| JSON-LD | `CMS/core/Services/SEO/SeoSchemaRenderer.php:175-185` (`buildArticleThing`), Daten über `content_source` (`SeoHeadRenderer.php:231`) | bei Sponsorname `sponsor: {@type: Organization, name, url}`; Typ bleibt (D435-15) |
| Meta robots | `SeoHeadRenderer.php:217-218` | unverändert, kein automatisches `noindex` |
| `og:title` | | unverändert |
| RSS | `FeedService.php:262-288` | Titelpräfix „Anzeige: “ (Sprache des Feeds) und `<category>` mit dem Label (D435-16) |
| News-Sitemap | `CMS/core/Services/SEO/SeoSitemapService.php:810-830` (Abfrage mit `LIMIT 1000`, Filter in PHP danach) | gesponserte Beiträge ausschließen, Einstellung `seo_sitemap_news_exclude_sponsored` in `CMS/admin/modules/seo/SeoSuiteModule.php` (neben `seo_sitemap_news_enabled`, Zeile 95), Standard an (D435-17) |
| Hauptsitemap | `SeoSitemapService.php:748, 776` | unverändert |
| SEO-Analyse | `CMS/core/Services/SeoAnalysisService.php:326-345` | unverändert (nicht in 4.3.5, siehe README.md, Abgrenzung) |

### Weitere Kanäle

| Kanal | Stand | 4.3.5 |
|---|---|---|
| Newsletter | `CMS/core/Services/Newsletter/` liest keine Beiträge | keine Änderung; künftige Beitragsausgabe muss `cms_post_sponsorship()` nutzen |
| API | `CMS/core/Routing/ApiRouter.php:351, 457` liefert weder `post_meta_json` noch gerenderten Inhalt | optional Feld `sponsored` (bool) und `sponsored_label` (S-11) |
| Suche | `SearchDocument` ohne Meta (`SearchDocument.php:23-31`) | kein Badge; Folgepunkt |
| Hub-Sites | `CMS/core/Services/SiteTable/SiteTableHubRenderer.php:241, 776` ohne Beitragskontext | prüfen, ob Beitrags-Teaser erscheinen; wenn ja, Folgepunkt |
| Seiten-Validatoren | `Router.php:914-948`, `Bootstrap.php:978-1005` | ETag/Last-Modified ändern sich beim Speichern und bei Einstellungsänderungen |
| Feed-Cache | `FeedService.php:73, 196-209` | `invalidatePublicFeedCache()` läuft schon nach `cms_after_post_save` (`CMS/core/Services/FeatureHooks/FeedHooks.php:41-46`); nach Änderung der SEO-Einstellung greift die Feed-Lebensdauer von 300 s (`FeedService.php:24`) |

## 7. Block-URL-Felder (optional, L-07)

- `button` und `linkTool` bekommen optional `data.rel` als String mit Tokens aus `nofollow sponsored ugc`.
- Speichern: Schlüssel-Allowlist in `EditorJsSanitizer.php:227-243` erweitern; JS-`ButtonTool.sanitize`
  (`editor-init.js:4309-4311`) um `rel` ergänzen; LinkTool-Konfiguration `editor-init.js:5631-5637`.
- Ausgabe: `EditorJsRenderer.php:760` und `1106-1107` hängen die Tokens über `LinkRelPolicy::normalizeRel` an.
- Fehlt `data.rel`, bleibt die Ausgabe wie heute. Alte JSON-Daten bleiben gültig.
- Alle anderen Block-URLs (Bildquelle, Anhänge, Embed-Link, Timeline, Vorfälle, Markdown-Links) erfasst nur die
  Beitragsregel.
