# 365CMS 4.3.5: Link-Eigenschaften im Editor und Kennzeichnung „Anzeige“

> **Stand:** 2026-12-27 | **Ausgangsbasis:** 4.3.4 / Schema v28 | **Zielversion:** 4.3.5 / Schema v28 | **Status:** ✅ mit 4.3.5 ausgeliefert (27.12.2026); Planung gegen den Code von 4.3.4 geprüft, Entscheidungen D435-01 … D435-22 angenommen

Dieser Ordner plant zwei zusammenhängende Funktionen für 4.3.5. Beide hängen an derselben Stelle: den
`rel`-Werten von Links in Editor.js-Inhalten. Die Spezifikation beschreibt den Soll-Stand. Maßgeblich für das
Verhalten bleiben Code und `DOC/`. Ausgeliefert mit 4.3.5 zusammen mit den Resten aus 4.3.4.

## Ziel

1. **L – Link-Eigenschaften im Editor.** Fährt man mit der Maus über einen Link im Editor, erscheint ein
   Eigenschaftsbereich. Dort lassen sich URL, Titel, Ziel (gleicher oder neuer Tab) und die Beziehung
   (`follow`, `nofollow`, `sponsored`, `ugc`) nachträglich ändern. Der Bereich ist auch per Tastatur und Touch
   erreichbar.
2. **S – Kennzeichnung „Anzeige“ für Beiträge.** Neben dem Aktualisierungsdatum bekommt der Beitrag eine
   Einstellung „Gesponsert / Anzeige“. Ist sie aktiv, erscheint ein Badge an denselben Stellen wie das
   Update-Badge, und alle ausgehenden Links im Beitrag erhalten beim Ausgeben `rel="sponsored"` (Vorschlag:
   zusätzlich `nofollow`).

### Abweichungen vom Wunsch (zur Freigabe)

- **„Alle Links“ heißt hier „alle externen Links“.** Interne Links, `mailto:`, `tel:` und Anker bleiben
  unverändert; `sponsored` auf eigene Seiten hätte keinen Nutzen und schwächt nur die interne Verlinkung
  (D435-05).
- **Badge-Text.** Gewünscht war „Sponsored“. Vorschlag ist „Anzeige“ als Standard mit Auswahl „Werbung“ oder
  „Gesponsert“, weil englische oder weiche Begriffe auf deutschsprachigen Seiten nach den in
  [SOURCES.md](SOURCES.md) zitierten Fachberichten als nicht deutlich genug gelten (D435-07).
- **Vorbild „(Aktualisiert)“.** Das heutige Update-Badge lautet fest `[UPDATE]` (Englisch, nicht übersetzt,
  `CMS/themes/cms-default/functions.php:1441`); „Aktualisiert“ steht nur als Beschriftung in der Meta-Zeile der
  Einzelansicht (`blog-single.php:159-161`). Das Anzeige-Badge übernimmt Form und Stellen, aber nicht den
  dezenten Stil (D435-08).

## Befund in Kürze

- Ein Link-Wert `sponsored` oder `ugc` geht heute an zwei Stellen verloren: im Client-Sanitizer beim Laden und
  Einfügen (`CMS/assets/js/editor-init.js:604-608`, Liste in Zeile 605) und in
  `EditorJsHtmlSanitizer::sanitizeRelAttribute` (`CMS/core/Services/EditorJs/EditorJsHtmlSanitizer.php:429-449`,
  Liste in Zeile 431), das beim Speichern und beim Rendern läuft. Ohne diese Korrektur wäre jede neue Oberfläche
  wirkungslos. Nachgemessen mit 4.3.4 unter PHP 8.5 (DESIGN.md, Abschnitt 1).
- Nicht betroffen sind der HTMLPurifier (`CMS/core/Services/PurifierService.php:196` erlaubt `sponsored` und
  `ugc` schon), DOMPurify 3.5.2 hinter der Trusted-Types-`default`-Policy (`rel` steht in dessen
  Standard-Attributliste) und `save()` von Absatz und Überschrift: Das CMS nutzt eigene Tools mit
  `getInlineSanitizeConfig()` (`editor-init.js:2722, 2773`, `a: {rel: true}` in `679-686`). Die in 4.3.4
  aktualisierten Pakete `header` 2.8.9 und `paragraph` 2.11.10 sind nur Rückfall (`editor-init.js:221-222`);
  `table` 2.4.6 hat keine eigene `sanitize`-Regel und muss im Browser geprüft werden (Q-02).
- Der heutige Link-Dialog in Beiträgen und Seiten ist `window.prompt`
  (`CMS/assets/js/admin-content-editor.js:2888`). Danach wird `rel` hart auf `noopener noreferrer` gesetzt
  (`admin-content-editor.js:2863-2878`). Steht der Cursor nur in einem Link, gibt es keine Oberfläche
  (`admin-content-editor.js:3034`).
- Das registrierte Inline-Tool `hyperlink` ist ohne Wirkung: Die Inline-Toolbar ist global aus
  (`editor-init.js:5507`), und das KB-Modul meidet das Tool, weil es unter Editor.js 2.31.7 keinen Link setzt
  (`CMS/assets/js/admin-knowledgebase.js:94`). Seit 4.3.4 führt es die Seite *Diagnose → Assets* als genutzt
  (`CMS/core/AssetInventory.php:165`).
- Das Update-Badge kommt aus `meridian_post_update_badge()` (`CMS/themes/cms-default/functions.php:1434-1443`),
  das Admin-Feld steht in `CMS/admin/views/posts/edit.php:863-879`.
- Es gibt keine generische Meta-Tabelle für Beiträge. Freies JSON trägt `posts.post_meta_json`
  (`CMS/core/SchemaManager.php:578`, für Altinstallationen zur Laufzeit ergänzt in
  `CMS/admin/modules/posts/PostsModule.php:189`). Kein Theme- oder Kern-Frontendcode liest die Spalte heute.

Details mit Fundstellen stehen in [DESIGN.md](DESIGN.md).

## Leitplanken

- **CSP, Trusted Types und Sanitizer bleiben verbindlich.** Das Panel baut sein DOM nur mit `createElement`,
  `textContent` und `setAttribute`. Kein `innerHTML` mit Fremdwerten, keine Inline-Styles im Markup, Position
  per CSSOM (`CMS/core/Security.php:317-325`, `CMS/assets/js/cms-csp-runtime.js:76-92`).
- **Keine Schemaänderung.** Schema bleibt v28. Das Beitragsflag liegt in `posts.post_meta_json` unter dem
  reservierten Schlüssel `_cms.sponsored` (D435-01). Eine Spalte wäre v29 und ist für einen 4.3.x-Patch nicht
  vorgesehen.
- **Gespeicherte Inhalte bleiben kompatibel.** Das Editor.js-JSON bekommt kein neues Format. `rel` und `target`
  stehen wie bisher im `<a>` des Inline-HTML. Die Beitragsregel wirkt nur beim Ausgeben und schreibt das JSON nie
  um. Abschalten wirkt rückwirkend. Eine Datenmigration gibt es nicht und braucht es nicht: Vor 4.3.5 gespeicherte
  Inhalte enthalten kein `sponsored`/`ugc`, weil beides beim Speichern entfernt wurde. Wer solche Links hatte,
  muss sie nach dem Update im Panel neu setzen (Hinweis im Changelog).
- **Ausgabe bestehender Inhalte bleibt byte-gleich.** Die Normalisierung behält die Reihenfolge der vorhandenen
  `rel`-Werte und hängt fehlende nur an, wie heute (DESIGN.md, Abschnitt 3). Eine feste Sortierung würde die
  Ausgabe gespeicherter Links und des Purifiers ändern.
- **Eine Quelle für erlaubte `rel`-Werte.** PHP-Konstante `LinkRelPolicy::ALLOWED_REL`, gleiche Liste im JS, ein
  Test prüft die Gleichheit.
- **Barrierefreiheit.** Hover allein reicht nicht. Das Panel öffnet sich auch über Tastenkürzel und Tippen,
  hat `role="dialog"`, Fokusführung und Escape (WCAG 2.1.1, 1.4.13). Das Badge ist echter Text mit Kontrast
  ab 4,5:1 (WCAG 1.4.1, 1.4.3).
- **Zweisprachige Oberfläche, wo es sie gibt.** Neue Texte in Theme und PHP-Adminformular stehen in
  `CMS/lang/de.yaml` und `CMS/lang/en.yaml` (Badge über `meridian_t()`, Admin über `__()` wie
  `calendar.planned_at.*` in `edit.php:851`). Die Editor-Oberfläche in JavaScript ist heute fest deutsch
  (`EDITOR_I18N_DE`, `editor-init.js:44ff.`; Auswahl-Leiste `admin-content-editor.js:2951-2975`); das Panel folgt
  dem (D435-22). Der Badge-Text richtet sich nach der Sprache der Anfrage.
- **Rechtliches ist Information, keine Rechtsberatung.** Die Vorgaben zur Werbekennzeichnung stehen mit Quellen
  in [SOURCES.md](SOURCES.md).

## Dokumente

| Dokument | Inhalt |
|---|---|
| [CATALOG.md](CATALOG.md) | Arbeitspakete L-01 … L-08 (L-09 entfällt), S-01 … S-12, Q-01 … Q-05 mit Dateien, Akzeptanz, Tests, Aufwand |
| [DESIGN.md](DESIGN.md) | Datenfluss Editor → JSON → Sanitizer → Renderer → Theme/Feed; Flag-Speicherung; Vorrangtabelle |
| [DECISIONS.md](DECISIONS.md) | Entscheidungen D435-01 … D435-22 mit Optionen und Vorschlag |
| [SECURITY.md](SECURITY.md) | XSS, Attribut-Einschleusung, URL-Schemata, CSP/Trusted Types, Rechte |
| [SOURCES.md](SOURCES.md) | Google, schema.org, Recht DE/EU, WCAG, lokale Evidenz |

## Lieferreihenfolge

| Welle | Pakete | Grund |
|---|---|---|
| W1 Grundlage | L-01, L-02, Q-01 | Allowlist und Host-Erkennung; ohne sie geht jeder neue Wert verloren |
| W2 Editor | L-03 … L-06, L-08 | Panel, Auswahl-Leiste, Aufräumen |
| W3 Beitragsflag | S-01 … S-05 | Speicherung, Oberfläche, Rechte, Audit |
| W4 Ausgabe | S-06 … S-10 | Linkregel, Badge, JSON-LD, Feed, Sitemap |
| W5 Optional | L-07, S-11, S-12 | Block-`rel`, API-Feld, Exchange-Lücke |
| W6 Abnahme | Q-02 … Q-05 | Browserläufe, Doku, Changelog |

## Abgrenzung (nicht in 4.3.5)

- **Seiten und Plugin-Inhaltstypen.** Der Dienst für das Flag ist typoffen gebaut, die Oberfläche gibt es in
  4.3.5 nur für Beiträge (D435-12). Seiten folgen später.
- **Revisionen des Flags.** `post_revisions` hat keine Spalte für `post_meta_json`
  (`CMS/core/SchemaManager.php:612-641`). Nachweis über das Audit-Log statt Revision (D435-13). Eine Revisionsspalte
  ist ein Kandidat für 4.4 (Custom Fields).
- **Ausnahmen pro Link im gesponserten Beitrag.** Kein `data-cms-link-exempt`; das Beitragsflag gewinnt für alle
  externen Links (D435-05).
- **Änderung des `_blank`-Zwangs** für absolute Links auf die eigene Domain
  (`EditorJsHtmlSanitizer.php:255-257`, `editor-init.js:597-599`). Das ändert die Ausgabe bestehender Inhalte
  und bleibt für 4.4 vorgemerkt (D435-09). Das Panel setzt `target` immer ausdrücklich, damit `_self` erhalten
  bleibt.
- **Interne Linksuche** (Beitrag auswählen statt URL tippen). Eigener Ausbau.
- **Badge in Suchergebnissen und Hub-Sites.** `SearchDocument` trägt keine Meta-Daten
  (`CMS/core/Services/ContentTypes/SearchDocument.php:23-31`). In 4.3.5 nur geprüft und dokumentiert; Ausbau
  danach (siehe DESIGN.md, Abschnitt 6).
- **Externes Theme `cms-phinit`.** Es braucht einen eigenen Badge-Patch im Theme-Repository, wie bei 42X-01. Der
  Kern liefert dafür den Helfer `cms_post_sponsorship()` und zwei Filter.
- **WordPress-Importer.** WordPress hat kein Kernfeld für Sponsoring; keine automatische Zuordnung.
- **SunEditor (ehemals L-09).** SunEditor 3.4.3 lädt nur im Mitgliederprofil bei Editor-Typ „SunEditor“
  (`CMS/member/profile.php:99`, `CMS/core/AssetInventory.php:170`). Das ist Nutzerinhalt; dort gehören keine
  Werbe-Beziehungen hin.
- **SEO-Analyse und Purifier umbauen.** `SeoAnalysisService::extractLinks` (`CMS/core/Services/SeoAnalysisService.php:326-345`)
  und die Hosterkennung des Purifiers (`PurifierService.php:466-489`) bleiben unverändert. Ein Umbau würde
  Analysewerte und die von Tests festgehaltene Purifier-Ausgabe ändern, ohne der Funktion zu dienen.
- **Inhaltsaustausch von `content_updated_at`.** Die bestehende Lücke
  (`CMS/core/Services/Exchange/ContentRowExchangeProvider.php:39-45`) ist als optionales Paket S-12 erfasst, kein
  Muss.
