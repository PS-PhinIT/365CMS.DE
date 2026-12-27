# 365CMS 4.3.5: Arbeitspakete

> **Stand:** 2026-12-27 | **Ziel:** 4.3.5 / Schema v28 | **Basis:** 4.3.4 | **Status:** ✅ mit 4.3.5 ausgeliefert (27.12.2026); Fundstellen gegen 4.3.4 geprüft

Aufwand: **S** bis 1 Tag, **M** 1 bis 3 Tage, **L** mehr als 3 Tage. Priorität: `MUST` gehört zum Release,
`SHOULD` ist geplant, `COULD` fällt bei Zeitmangel weg. Datenformate und Vorrangregeln stehen in
[DESIGN.md](DESIGN.md), Entscheidungen in [DECISIONS.md](DECISIONS.md).

## Übersicht

| ID | Paket | Prio | Aufwand | Abhängig von |
|---|---|---|---|---|
| L-01 | Eine `rel`-Allowlist für Client, Server und Purifier | MUST | S | – |
| L-02 | `LinkRelPolicy`: Normalisierung, Hosterkennung, HTML-Helfer | MUST | M | L-01 |
| L-03 | Eigenschaftsbereich (Panel) im gemeinsamen Editor | MUST | L | L-01 |
| L-04 | Tastatur, Touch, Fokus, Screenreader | MUST | M | L-03 |
| L-05 | Auswahl-Leiste: `window.prompt` ersetzen, `rel` nicht mehr überschreiben | MUST | S | L-03 |
| L-06 | KB-Editoren: Zusammenspiel mit dem Core-Tool `link` | SHOULD | S | L-03 |
| L-07 | `rel` für die Blöcke `button` und `linkTool` | COULD | M | L-02 |
| L-08 | Totes Inline-Tool `hyperlink` entfernen | SHOULD | S | L-03 |
| L-09 | ~~SunEditor: `rel`-Auswahl konfigurieren~~ entfällt (nur Mitgliederprofil) | – | – | – |
| S-01 | `SponsoredContentService` und Speicherung in `_cms.sponsored` | MUST | M | – |
| S-02 | Admin-Feldgruppe, Beitragsliste, Filter | MUST | M | S-01 |
| S-03 | Rechte beim Entfernen und Audit-Log | MUST | S | S-01 |
| S-04 | Erhalt in Nebenpfaden (Mitglieder, Vorschau, Bulk, Sprachkopie, Import) | MUST | M | S-01 |
| S-05 | Kernhelfer, Filter und i18n | MUST | S | S-01 |
| S-06 | Linkregel für gesponserte Beiträge (Router und Feed) | MUST | M | L-02, S-01 |
| S-07 | Badge im Theme `cms-default` | MUST | M | S-05 |
| S-08 | JSON-LD `sponsor` | SHOULD | S | S-01 |
| S-09 | RSS-Kennzeichnung und News-Sitemap | SHOULD | S | S-01 |
| S-10 | Redaktionshilfe: Hinweis bei Werbelinks, sichtbarer Werbehinweis | SHOULD | M | L-01, S-01 |
| S-11 | API-Feld `sponsored` | COULD | S | S-01 |
| S-12 | Lücke `content_updated_at` im Inhaltsaustausch schließen | COULD | S | – |
| Q-01 | Test-Suite `TESTS/link-rel` | MUST | M | L-01, L-02 |
| Q-02 | Editor-Browserläufe (Playwright) | MUST | M | L-03 … L-05 |
| Q-03 | CSP- und Trusted-Types-Lauf für das Panel | MUST | S | L-03 |
| Q-04 | Test-Suite `TESTS/sponsored-content` | MUST | M | S-01 … S-09 |
| Q-05 | Doku, Changelog, Planungsstand | MUST | S | alle |

---

## L-01 – Eine `rel`-Allowlist

- **Ziel:** `sponsored` und `ugc` überstehen Einfügen, Laden, Speichern und Rendern.
- **Dateien:**
  - `CMS/core/Services/Content/LinkRelPolicy.php` (neu): `public const ALLOWED_REL`, `public const SEO_TOKENS`.
  - `CMS/core/Services/EditorJs/EditorJsHtmlSanitizer.php:429-449`: Liste in `431` durch
    `LinkRelPolicy::ALLOWED_REL` ersetzen, Ausgabe über `LinkRelPolicy::normalizeRel`.
  - `CMS/assets/js/editor-init.js:604-608`: Konstante `CMS_ALLOWED_REL` am Modulanfang, identisch zur PHP-Liste.
  - `CMS/core/Services/PurifierService.php:196`: `Attr.AllowedRel` aus `LinkRelPolicy::ALLOWED_REL` (Liste ist
    heute schon gleich; nur die Quelle wird eine).
- **Datenformat:** `ALLOWED_REL = nofollow sponsored ugc noopener noreferrer external author bookmark license tag`.
  `follow`, `dofollow` und alle anderen Tokens fallen weg. Reihenfolge der Eingabe bleibt, Dubletten fallen weg.
  Bei `target="_blank"` werden `noopener noreferrer` hinten ergänzt (wie `EditorJsHtmlSanitizer.php:440-446`, `editor-init.js:609-616`).
- **Serverseitig:** Der Server-Sanitizer bleibt die verbindliche Grenze. Der Client-Sanitizer ist Komfort.
- **Akzeptanz:**
  - `<a href="https://ext.example" rel="sponsored nofollow">` ergibt
    `rel="sponsored nofollow noopener noreferrer"` in Client, Speichern und Rendern.
  - Gespeicherte Links ohne `sponsored`/`ugc` rendern byte-gleich wie in 4.3.4 (bestehende Suiten
    `editorjs-blocks`, `community-render`, `comments` unverändert grün).
  - `rel="follow foo"` ergibt leeres `rel` (bzw. nur `noopener noreferrer` bei `_blank`).
  - Zweimal sanitisieren ergibt dasselbe wie einmal.
  - Ein WXR-Import mit `rel="sponsored"` (`EditorJsContentNormalizer`) behält das Token.
- **Tests:** Q-01 (PHP), Gleichheitstest PHP-Konstante gegen JS-Konstante (Regex über `editor-init.js`).
- **Doku:** `DOC/core/SECURITY.md` (Sanitizer-Abschnitt), `DOC/assets/editorjs/README.md`.
- **Aufwand:** M.

## L-02 – `LinkRelPolicy`

- **Ziel:** Eine Stelle für „ist der Link extern?“ und für das Ändern von `rel` im fertigen HTML.
- **Dateien:**
  - `CMS/core/Services/Content/LinkRelPolicy.php` (neu, `final`, statisch):
    `normalizeRel(string): string`, `isExternal(string $href): bool`,
    `ensureTokens(string $rel, array $tokens): string`, `transformAnchors(string $html, callable $fn): string`
    (HTML5-Parser `Dom\HTMLDocument`, siehe DESIGN.md, Abschnitt 6).
  - `PurifierService` (`466-568`) und `SeoAnalysisService::extractLinks` (`326-345`) bleiben unverändert. Ein
    Umbau würde die von `community-render` festgehaltene Purifier-Ausgabe und die Analysewerte bestehender
    Beiträge berühren (README.md, Abgrenzung).
- **Regeln für `isExternal`:** nur `http`, `https` und protokollrelativ `//`. `mailto:`, `tel:`, `#…`, `/…`, `./…`
  sind nie extern. Host (mit Port) gegen `SITE_URL` und `cms_runtime_base_url()`
  (`CMS/includes/functions/options-runtime.php:597`) vergleichen, Logik wie
  `CMS/core/Services/SeoBrokenLinkService.php:816-863`. Entities vorher auflösen (wie `PurifierService.php:478`).
  `www.` wird nicht gleichgesetzt, außer beide Adressen sind konfiguriert.
- **Akzeptanz:** `isExternal` stimmt für alle Fälle aus Q-01 mit `PurifierService::isForeignUrl`
  (`PurifierService.php:476-489`) überein, soweit nur `SITE_URL` konfiguriert ist (`www.<Site>` gilt wie dort als
  fremd). Leistungsgrenze: schneller Ausstieg ohne `<a`.
- **Tests:** Q-01; vorhandene Suiten `comments`, `community-render`, `security/embed-consent.php` bleiben grün.
- **Doku:** `DOC/core/SERVICES.md`.
- **Aufwand:** M.

## L-03 – Eigenschaftsbereich im Editor

- **Ziel:** Hover über einen Link zeigt ein Panel zum Ändern von URL, Titel, Ziel und Beziehung.
- **Dateien:**
  - `CMS/assets/js/editor-link-properties.js` (neu): `bindCmsLinkProperties(holder, editor, config)` gibt eine
    Aufräumfunktion zurück.
  - `CMS/assets/js/editor-init.js:5952-5957`: Aufruf im `onReady` bei `!readOnly`; Aufräumen in
    `editor.destroy` (`6003ff.`).
  - `CMS/core/Services/EditorJs/EditorJsAssetService.php:541`: `js/editor-link-properties.js` direkt vor
    `js/editor-init.js` in `getEditorJsUrls()` (nicht in `EDITOR_JS_FILES`, die nur `editorjs/` enthält).
  - `CMS/admin/partials/header.php`: Attribut `data-cms-site-hosts` am `<body>` (Anzeige intern/extern).
  - `CMS/assets/css/admin.css` (bei `6325ff.`): `.cms-link-props`, mobil im Block ab `7027`.
  - Texte fest deutsch im Modul, wie `EDITOR_I18N_DE` (D435-22).
- **Datenformat:** schreibt nur `href`, `title`, `target`, `rel` am `<a>` (siehe DESIGN.md, Abschnitt 3).
  `target` wird immer ausdrücklich gesetzt.
- **Oberfläche:**
  - Maus: Öffnen nach etwa 300 ms Hover, Schließen nach etwa 200 ms außerhalb von Link und Panel.
  - Inhalt: URL, Titel, „In neuem Tab öffnen“, Beziehung (Kontrollkästchen `nofollow`, `sponsored`, `ugc`,
    Schnellwahl), „Erweitert“, Hinweis intern/extern, Knöpfe Übernehmen, Link entfernen, Öffnen.
  - Ungültige URL: Feld markiert, `aria-invalid="true"`, Übernehmen gesperrt.
  - Interner Link mit `nofollow` oder `sponsored`: Warnhinweis, aber erlaubt.
- **Serverseitig:** keine neue Prüfung; L-01 sanitisiert.
- **Akzeptanz:**
  - Panel erscheint in Beiträgen, Seiten, KB, Hub-Sites, Rechtstexten und im Inline-Boot
    (`CMS/admin/partials/editorjs-inline-boot.php:342`). Nachtrag 4.3.6: Das Partial wurde nie eingebunden und ist als toter Code entfernt (REFS-11); der Akzeptanzpunkt „Inline-Boot“ ist gegenstandslos.
  - Änderung löst Speichern aus (`notifyToolChanged`, `editor-init.js:1904-1915`) und übersteht Neuladen.
  - Keine Konsole-Fehler, keine CSP- oder TT-Meldung.
  - Strg+Z über das Undo-Plugin (`undo`, `editor-init.js:39`) macht die Änderung rückgängig oder ist dokumentiert
    nicht möglich (im Browser prüfen).
- **Tests:** Q-02, Q-03.
- **Doku:** `DOC/admin/pages-posts/POSTS.md`, `DOC/admin/pages-posts/PAGES.md`, `DOC/assets/editorjs/README.md`.
- **Aufwand:** L.

## L-04 – Tastatur, Touch, Fokus

- **Ziel:** Das Panel ist ohne Maus voll bedienbar (WCAG 2.1.1, 1.4.13, 2.4.3).
- **Dateien:** `CMS/assets/js/editor-link-properties.js`, `CMS/assets/css/admin.css`.
- **Oberfläche:**
  - Cursor in einem Link: Hinweis „Link-Eigenschaften (Strg+K)“ mit `aria-live="polite"`, ohne Fokuswechsel.
  - Strg+K / Cmd+K: Panel öffnet, Fokus auf URL. Ohne Link und ohne Auswahl keine Wirkung (D435-11).
  - Tab-Reihenfolge innerhalb des Panels; Tab vom letzten Element zurück zum ersten.
  - Escape: schließt, stellt den gesicherten `Range` wieder her, Fokus zurück an den Link.
  - Touch: Tippen auf einen Link setzt den Cursor und zeigt den Knopf „Link-Eigenschaften“; Tippen darauf öffnet
    das Panel. Ziele ab 44 × 44 px (WCAG 2.5.8 verlangt 24 × 24 px; 44 px als eigene Vorgabe).
  - Hover öffnet ohne Fokuswechsel; Escape schließt ohne Zeigerbewegung (1.4.13 „dismissible“).
  - Panel bleibt offen, solange Zeiger oder Fokus darin sind (1.4.13 „hoverable“, „persistent“).
- **Akzeptanz:** Alle Aktionen mit Tastatur erreichbar; Fokus geht nie an `document.body` verloren.
- **Tests:** Q-02 (Playwright: Kürzel, Escape, Fokus), Stichprobe mit NVDA (Protokoll wie 42X-04).
- **Aufwand:** M.

## L-05 – Auswahl-Leiste in Beiträgen und Seiten

- **Ziel:** Der Knopf „Link“ öffnet das Panel; vorhandenes `rel` bleibt erhalten.
- **Dateien:** `CMS/assets/js/admin-content-editor.js:2863-2878` (`applySafeSelectionLinkAttributes`),
  `2880-2899` (`runTextSelectionCommand`), `3034` (Ausblenden bei eingeklapptem Cursor).
- **Verhalten:**
  - `window.prompt` (`2888`) entfällt; „Link“ ruft `CmsEditorLinkProperties.openForSelection(holder)`.
  - `applySafeSelectionLinkAttributes` ergänzt nur fehlende `noopener noreferrer` bei `_blank` und überschreibt
    kein `rel` mehr.
  - „×Link“ bleibt.
- **Akzeptanz:** Link anlegen mit `sponsored` über die Leiste übersteht Speichern und Neuladen.
- **Tests:** Q-02.
- **Aufwand:** S.

## L-06 – KB-Editoren

- **Ziel:** Kein doppelter Link-Dialog in der KB.
- **Dateien:** `CMS/assets/js/admin-knowledgebase.js:87-96`.
- **Verhalten:** Das Core-Tool `link` bleibt für das Anlegen. Das Panel bearbeitet vorhandene Links. Im Browser
  prüfen, ob die Core-Regel `sanitize: {a: {href, target: "_blank", rel: "nofollow"}}`
  (`CMS/assets/editorjs/editorjs.umd.js`, Editor.js 2.31.7, minifiziert) beim `save()` `rel` und `target`
  überschreibt. Wenn ja, das Core-Tool in `KB_INLINE_TOOL_ORDER` (`96`) durch den Panel-Einstieg ersetzen. Das
  Core-Tool belegt dasselbe Kürzel `CMD+K` (D435-11): In der KB darf nur einer der beiden reagieren.
- **Akzeptanz:** `rel="sponsored"` übersteht Speichern im KB-Editor.
- **Tests:** Q-02 mit KB-Kontext.
- **Aufwand:** S.

## L-07 – `rel` für `button` und `linkTool` (optional)

- **Ziel:** Block-Links mit eigener URL bekommen eine Beziehung.
- **Dateien:** `CMS/assets/js/editor-init.js:4309-4311` (`ButtonTool.sanitize`), LinkTool-Konfiguration
  (`editor-init.js:5631-5637`), `CMS/core/Services/EditorJs/EditorJsSanitizer.php:227-243`,
  `CMS/core/Services/EditorJsRenderer.php:760`, `1106-1107`.
- **Datenformat:** `data.rel`: String, nur Tokens aus `nofollow sponsored ugc`, leer erlaubt. Fehlt das Feld, gilt
  das bisherige Verhalten.
- **Oberfläche:** Block-Einstellung (Tune) „Linkbeziehung“ mit denselben drei Kontrollkästchen.
- **Akzeptanz:** Altes JSON ohne `rel` rendert byte-gleich wie in 4.3.4.
- **Tests:** `TESTS/editorjs-blocks/run.php` (neue Fälle neben den `rel`-Prüfungen in `203, 351, 356`; diese
  bleiben unverändert).
- **Aufwand:** M.

## L-08 – Inline-Tool `hyperlink` entfernen

- **Ziel:** Kein totes, fehlerhaftes Tool im Bundle (D435-19).
- **Dateien:** `CMS/assets/js/editor-init.js:37, 107-111, 243, 5515-5524`,
  `CMS/core/Services/EditorJs/EditorJsAssetService.php:41`, `CMS/assets/editorjs/hyperlink.umd.js`,
  `CMS/core/AssetInventory.php:83, 116, 165, 316` (Seite *Diagnose → Assets*, in 4.3.4 als „genutzt“ ergänzt),
  `CMS/THIRD-PARTY-NOTICES.md:107`, `CMS/licenses/editorjs-plugins.txt` (Abschnitt prüfen),
  `DOC/assets/editorjs/README.md`, `DOC/assets/ASSET.md`, `DOC/assets/README.md`; Test
  `TESTS/security/dependencies.php:232` (Liste lokaler Builds) anpassen, nicht abschwächen.
- **Akzeptanz:** Kein Verweis mehr auf `hyperlink`; vorhandene Inhalte unverändert (das Tool speichert nur `<a>`).
  Auf bestehenden Installationen bleibt die Datei nach dem Update ggf. liegen; sie wird nicht mehr geladen.
- **Aufwand:** S.

## L-09 – SunEditor (entfällt)

- **Befund:** SunEditor 3.4.3 lädt nur im Mitgliederprofil, wenn der Editor-Typ „SunEditor“ gewählt ist
  (`CMS/member/profile.php:99`, `CMS/core/AssetInventory.php:170`, `CMS/core/Services/EditorService.php:186`).
  Beiträge nutzen ihn nicht. Profiltext ist Nutzerinhalt; Werbe-Beziehungen gehören dort nicht hin.
- **Folge:** kein Paket in 4.3.5.

---

## S-01 – Dienst und Speicherung

- **Ziel:** Das Flag wird zuverlässig in `posts.post_meta_json` unter `_cms.sponsored` gespeichert. Gilt für DE
  und EN, weil beide Sprachen in derselben Zeile liegen.
- **Dateien:**
  - `CMS/core/Services/Content/SponsoredContentService.php` (neu, Singleton): `fromRow(array|object): ?array`,
    `normalizeInput(array $post): array{value: ?array, error: ?string}`, `normalizeStored(mixed): ?array`,
    `mergeIntoMetaJson(?string $json, ?array $sponsorship): ?string`, `label(array, string $locale): string`.
  - `CMS/core/Services/FeatureHooks/SponsoredContentHooks.php` (neu), registriert in
    `CMS/core/Services/FeatureHooks/Registry.php`.
  - Filter `cms_prepare_post_save_payload` (`CMS/admin/modules/posts/PostsModule.php:1153-1156`), Priorität 40;
    Muster `CMS/core/Services/FeatureHooks/DownloadHooks.php:84-101`. Audit-Eintrag in `cms_after_post_save`
    (`PostsModule.php:1258, 1312`).
- **Datenformat:** siehe DESIGN.md, Abschnitt 5. `set_by` und `set_at` setzt der Server.
- **Verhalten:** Fehlt `sponsored_present` im Request (nicht das Adminformular), übernimmt der Hook den
  `_cms`-Block aus der DB-Zeile (`$id`). Ein nicht angehaktes Kästchen schickt keinen Wert; nur mit
  `sponsored_present=1` bedeutet das „aus“.
  Ist `post_meta_json` danach leer, wird `null` gespeichert.
- **Akzeptanz:** An, aus, Vorlage wechseln, Vorlage mit Meta-Feldern: `_cms` bleibt korrekt; Vorlagenfelder bleiben
  unberührt.
- **Tests:** Q-04.
- **Aufwand:** M.

## S-02 – Admin-Oberfläche

- **Ziel:** Einstellung direkt unter dem Aktualisierungsdatum.
- **Dateien:** `CMS/admin/views/posts/edit.php:863-879` (neue Gruppe danach), Vorbelegung bei `edit.php:189`,
  Beitragsliste in `CMS/admin/views/posts/` (Kennzeichen, Filter „Nur Anzeigen“), Checkliste
  `CMS/assets/js/post-editor/checklist.js` (Hinweis S-10; Felder des Update-Datums dort in `157-159, 276-279`),
  `CMS/lang/*.yaml` (Schlüssel `posts.sponsored.*`; ein Präfix `admin.` gibt es in den Sprachdateien nicht).
- **Felder:** `sponsored_enabled`, `sponsored_label` (`anzeige|werbung|gesponsert`, Standard `anzeige`),
  `sponsor_name`, `sponsor_url`, `sponsored_disclosure`.
- **Oberfläche:** Zusatzfelder erscheinen bei aktivem Kästchen (Klassen statt Inline-Style). Hinweistext zur
  Rechtslage mit „Information, keine Rechtsberatung“. Bei `gesponsert` zusätzlicher Hinweis, dass der Begriff auf
  deutschsprachigen Seiten oft nicht genügt.
- **Akzeptanz:** Formular speichert und lädt alle Felder; Fehlertexte bei ungültiger Sponsor-URL.
- **Doku:** `DOC/admin/pages-posts/POSTS.md`.
- **Aufwand:** M.

## S-03 – Rechte und Audit

- **Ziel:** Die Kennzeichnung verschwindet nicht still.
- **Dateien:** `SponsoredContentHooks`, `CMS/core/Services/Content/ContentWorkflow.php:117`
  (`canPublishWith`), `CMS/core/AuditLogger.php:66`.
- **Regel:** Entfernen bei Status `published` nur mit Veröffentlichungsrecht; sonst bleibt der alte Zustand und
  eine Meldung erscheint. Jede Änderung erzeugt einen Audit-Eintrag (Kategorie `content`, Aktion
  `post.sponsored_changed`, Metadaten alt/neu).
- **Akzeptanz:** Autor ohne `posts.publish` kann das Flag eines veröffentlichten Beitrags nicht entfernen.
- **Tests:** Q-04.
- **Aufwand:** S.

## S-04 – Erhalt in Nebenpfaden

- **Ziel:** Kein Pfad löscht das Flag versehentlich.
- **Dateien und Maßnahmen:**

| Pfad | Datei | Maßnahme |
|---|---|---|
| Mitglieder-Entwurf | `CMS/admin/modules/posts/PostsModule.php:822-877` | DB-Fallback im Hook greift; Test |
| Vorlagenfelder mit `_` | `PostsModule.php:3156-3162` | Präfix `_` bei Feld-IDs ablehnen |
| Entwurfsvorschau | `CMS/admin/posts.php:390-392` | `mergeIntoMetaJson()` |
| Bulk-Status, Revision wiederherstellen, Kalender | `PostsModule.php:1574-1579, 2784-2787`, `CMS/core/Services/EditorialCalendarService.php:677` | schreiben `post_meta_json` nicht; Test sichert das ab |
| Sprachkopie | `PostsModule::copyGermanToEnglish()` (`PostsModule.php:1350-1403`) | schreibt nur `*_en`; Test, dass `_cms` bleibt |
| Exchange-Import | `CMS/core/Services/Exchange/ContentRowExchangeProvider.php:251` | `_cms.sponsored` über `normalizeStored()`; `set_by` auf das importierende Konto |

- **Aufwand:** M.

## S-05 – Kernhelfer und i18n

- **Ziel:** Themes und Plugins lesen das Flag einheitlich.
- **Dateien:** `CMS/includes/functions/` (neue Datei `sponsored-content.php` oder neben
  `options-runtime.php:384`), `CMS/lang/de.yaml` und `en.yaml` (bei `theme.post.*`, Zeilen `2943-2952`),
  `DOC/core/HOOKS-REFERENCE.md`, `DOC/theme/THEME-DEVELOPMENT.md`.
- **API:** `cms_post_sponsorship($post): ?array`, `cms_post_sponsored_badge($post, $context): string`, Filter
  `cms_post_sponsorship`, `cms_sponsored_badge_html`.
- **Aufwand:** S.

## S-06 – Linkregel für gesponserte Beiträge

- **Ziel:** Alle externen Links eines gesponserten Beitrags tragen `sponsored` (und nach Einstellung `nofollow`).
- **Dateien:**
  - `CMS/core/Services/Content/SponsoredLinkPolicy.php` (neu).
  - `CMS/core/Router.php:1045-1069`: Aufruf nach `content_render` (`1066`) bei `$type === 'post'`.
  - `CMS/core/Routing/ThemeRouter.php:1338, 1395`: Zeile als `$options['link_context']` übergeben.
  - `CMS/core/Services/FeedService.php:293-294`: Aufruf nach `purify()`.
  - `CMS/admin/modules/seo/SeoSuiteModule.php:95`: Einstellung `seo_sponsored_add_nofollow` (Standard `1`).
- **Regeln:** Vorrangtabelle in DESIGN.md, Abschnitt 6. Nur hinzufügen, nie entfernen; interne Links,
  `mailto:`, `tel:` und Anker bleiben unverändert; JSON wird nicht umgeschrieben.
- **Akzeptanz:** Inline-Links, `linkTool`, `button`, Bildquelle, Anhänge, Embed-Link, Timeline-, Vorfall- und
  Markdown-Links eines gesponserten Beitrags tragen `sponsored`. Flag aus: Ausgabe byte-gleich wie ohne Paket.
- **Tests:** Q-04.
- **Aufwand:** M.

## S-07 – Badge im Theme

- **Ziel:** Das Anzeige-Badge erscheint überall dort, wo das Update-Badge steht, und in der Einzelansicht vorn.
- **Dateien:** `CMS/themes/cms-default/functions.php:1434-1443` (neue Funktion
  `meridian_post_sponsored_badge`), `2168`, `2198` (Spalten ergänzen), `partials/blog-list-cards.php:85`,
  `partials/blog-grid-cards.php:102`, `partials/home-landing.php:475`, `home.php:193, 251, 303, 324`,
  `blog-single.php:127-132` (Eyebrow) und Hinweiskasten vor dem Inhalt (`207-208`), `style.css` (neue Klasse
  neben `2037`).
- **Akzeptanz:** Badge ist Text, Kontrast ab 4,5:1 gegen die tatsächlichen Hintergründe (das Theme hat keinen
  dunklen Modus), mindestens 0,7 rem. Teaser eines gesponserten Beitrags sind sichtbar abgesetzt (Rahmen oder
  Hintergrund). Ohne Flag ist die Ausgabe aller Vorlagen byte-gleich wie in 4.3.4.
- **Tests:** Q-04 (Render aller sieben Stellen), `TESTS/theme-contract`.
- **Doku:** `DOC/theme/COMPONENTS.md`.
- **Aufwand:** M.

## S-08 – JSON-LD

- **Dateien:** `CMS/core/Services/SEO/SeoSchemaRenderer.php:175-185`, Daten aus `SeoHeadRenderer.php:231`.
- **Ausgabe:** bei `sponsor_name`: `"sponsor": {"@type": "Organization", "name": …, "url": …}`. Typ bleibt.
- **Akzeptanz:** JSON-LD gültig (Schema.org-Validator); ohne Flag unverändert.
- **Aufwand:** S.

## S-09 – RSS und News-Sitemap

- **Dateien:** `CMS/core/Services/FeedService.php:261-290`,
  `CMS/core/Services/SEO/SeoSitemapService.php:810-830`, `CMS/admin/modules/seo/SeoSuiteModule.php:95, 623`,
  `CMS/admin/views/seo/sitemap.php:22`.
- **Verhalten:** Titelpräfix „Anzeige: “ bzw. Label in Feed-Sprache, `<category>` mit dem Label. News-Sitemap
  schließt gesponserte Beiträge aus, wenn `seo_sitemap_news_exclude_sponsored` an ist (Standard an).
- **Umsetzungshinweis:** Die News-Abfrage lädt heute nur `slug, title, updated_at, published_at, created_at`
  (`SeoSitemapService.php:813`); `post_meta_json` ergänzen und in PHP filtern (kein JSON-SQL,
  MySQL/MariaDB-neutral). Das Filtern nach `LIMIT 1000` kann die Liste verkürzen; bei zwei Tagen Zeitraum
  hinnehmbar.
- **Aufwand:** S.

## S-10 – Redaktionshilfe

- **Ziel:** Werbelinks ohne Beitragskennzeichnung fallen auf.
- **Dateien:** `CMS/assets/js/post-editor/checklist.js`, `CMS/core/Services/PostPublishChecklistService.php`
  (Prüfpunkt), `EditorJsRenderer`-Nachlauf bzw. `SponsoredLinkPolicy`.
- **Verhalten:**
  1. Checkliste: Enthält der Beitrag einen Link mit `sponsored`, aber kein Flag, erscheint der Hinweis
     „Dieser Beitrag enthält Werbelinks. Beitrag als Anzeige kennzeichnen?“ Kein Blocker.
  2. Optional (D435-18): Einstellung `seo_sponsored_link_marker`. Ist sie an, rendert der Server hinter jedem
     Link mit `sponsored` in einem **nicht** gekennzeichneten Beitrag `<span class="cms-ad-marker">(Werbung)</span>`.
- **Aufwand:** M.

## S-11 – API-Feld (optional)

- **Dateien:** `CMS/core/Routing/ApiRouter.php:351, 457`.
- **Ausgabe:** `sponsored: bool`, `sponsored_label: string|null`. Additiv, keine Änderung bestehender Felder.
- **Doku:** `DOC/core/API-REFERENCE.md`.
- **Aufwand:** S.

## S-12 – `content_updated_at` im Inhaltsaustausch (optional)

- **Dateien:** `CMS/core/Services/Exchange/ContentRowExchangeProvider.php:39-45, 246-256`.
- **Ziel:** Update-Datum (und damit das Update-Badge) übersteht Export und Import, wie das neue Flag.
- **Aufwand:** S.

---

## Q-01 – Test-Suite `TESTS/link-rel`

- **Datei:** `TESTS/link-rel/run.php` (wird über `TESTS/run-all.php:11` automatisch gefunden).
- **Fälle:**
  - `sponsored`, `ugc` bleiben nach `sanitizeInline`; `follow`, `foo`, `data-*`, `class` fallen weg.
  - `_blank` ergänzt `noopener noreferrer` hinten; Reihenfolge der Eingabe bleibt; idempotent; gespeicherte
    Altinhalte rendern byte-gleich.
  - `isExternal`: protokollrelativ, Großschreibung, eigene Domain mit Port, `mailto:`, `tel:`, `#`, relativ,
    `javascript:` (wird vorher entfernt), Entities im Host.
  - PHP-Liste gleich JS-Liste.
  - UGC-Profile des Purifiers unverändert.
- **Aufwand:** M.

## Q-02 – Editor-Browserläufe

- **Dateien:** `TESTS/editorjs-blocks/browser/run.js` (Playwright, Harness `harness-server.js`).
- **Fälle:** Hover öffnet, Hover-Pause schließt, Strg+K öffnet, Escape schließt, Fokus zurück am Link; Touch-Emulation;
  Link anlegen über Auswahl-Leiste; `rel` bleibt nach Speichern und Neuladen in `paragraph`, `list`, `table`,
  `quote`, `header`, `mediaText`; Prüfung der offiziellen Tools `EditorjsList` und `Table` 2.4.6 ohne eigene
  `sanitize` (`editor-init.js:223, 227`); Undo-Schritt; KB mit Core-Tool `link`.
- **Hinweis:** Die Browserläufe laufen lokal (Playwright); seit 4.3.4 fehlen die CI-Dateien, ein CI-Lauf ist
  deshalb nicht Teil der Abnahme.
- **Aufwand:** M.

## Q-03 – CSP und Trusted Types

- **Dateien:** `TESTS/editorjs-csp/browser/run.js`, `trusted-types-site.cjs`.
- **Fälle:** Panel öffnen und übernehmen ohne `securitypolicyviolation` und ohne TT-Fehler bei erzwungener CSP
  (Produktivmodus, nicht Report-Only).
- **Aufwand:** S.

## Q-04 – Test-Suite `TESTS/sponsored-content`

- **Datei:** `TESTS/sponsored-content/run.php`.
- **Fälle:** Speichern an/aus; Kästchen abgewählt mit `sponsored_present`; Vorlagenwechsel; Mitglieder-Entwurf;
  Bulk und Restore; Entfernen ohne Recht wird abgelehnt; Audit-Eintrag; Import mit gültigem und ungültigem `_cms`;
  Sprachkopie; Linkregel für alle Block-URLs; interne Links unverändert; Flag aus byte-gleich; Flag an: Blöcke mit
  SVG, Mermaid, Code und Raw werden außerhalb der Links gleich dargestellt; RSS-Volltext enthält `sponsored`; Feed-Titel mit Präfix;
  News-Sitemap ohne gesponserte Beiträge; JSON-LD `sponsor`; Badge in allen sieben Theme-Stellen und in der
  Einzelansicht; i18n DE/EN.
- **Aufwand:** M.

## Q-05 – Doku, Changelog, Status

- **Dateien:** `Changelog.md` (Abschnitt 4.3.5), `DOC/admin/pages-posts/POSTS.md`, `DOC/admin/seo/SEO.md`
  (neue Einstellungen), `DOC/core/HOOKS-REFERENCE.md` (Filter `cms_post_sponsorship`, `cms_sponsored_badge_html`,
  `cms_link_rel_policy`), `DOC/core/SERVICES.md`, `DOC/core/SECURITY.md`, `DOC/assets/editorjs/README.md`,
  `DOC/theme/THEME-DEVELOPMENT.md`, `DOC_PLAN/STATUS.md`.
- **Hinweis im Changelog:** `rel="sponsored"`/`ugc` werden ab 4.3.5 nicht mehr entfernt; vorher gespeicherte
  Inhalte enthalten sie nicht, weil sie beim Speichern entfernt wurden, und müssen bei Bedarf neu gesetzt werden.
- **Regel für `DOC/`:** keine Pfade unter `TESTS/` in der Doku; Testverweise bleiben in `DOC_PLAN/` und im
  Changelog. Kopfzeilen (Stand/Version) der Doku ändert erst das Release.
- **Aufwand:** S.

## Abnahme

- Gesamtlauf `php TESTS/run-all.php` grün (PHP 8.5, MariaDB 10.11 und MySQL 8.0), dazu die Browserläufe Q-02
  und Q-03.
- Bestehende Suiten `editorjs-blocks`, `editorjs-csp`, `comments`, `community-render`, `feeds-design`,
  `theme-contract`, `security` bleiben grün.
- Schema-Version bleibt v28 (`TESTS/schema-v28`).
