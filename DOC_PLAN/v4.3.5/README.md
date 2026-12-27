# 365CMS 4.3.5: Link-Eigenschaften im Editor und Kennzeichnung „Anzeige“

> **Stand:** 2026-12-27 | **Ausgangsbasis:** 4.3.3 / Schema v28 (4.3.4 in Arbeit) | **Zielversion:** 4.3.5 / Schema v28 | **Status:** Planung, Entscheidungen offen

Dieser Ordner plant zwei zusammenhängende Funktionen für 4.3.5. Beide hängen an derselben Stelle: den
`rel`-Werten von Links in Editor.js-Inhalten. Die Spezifikation beschreibt den Soll-Stand. Maßgeblich für das
Verhalten bleiben Code und `DOC/`. 4.3.5 ist ein eigener PR nach 4.3.4.

## Ziel

1. **L – Link-Eigenschaften im Editor.** Fährt man mit der Maus über einen Link im Editor, erscheint ein
   Eigenschaftsbereich. Dort lassen sich URL, Titel, Ziel (gleicher oder neuer Tab) und die Beziehung
   (`follow`, `nofollow`, `sponsored`, `ugc`) nachträglich ändern. Der Bereich ist auch per Tastatur und Touch
   erreichbar.
2. **S – Kennzeichnung „Anzeige“ für Beiträge.** Neben dem Aktualisierungsdatum bekommt der Beitrag eine
   Einstellung „Gesponsert / Anzeige“. Ist sie aktiv, erscheint ein Badge wie beim Update-Badge, und alle
   ausgehenden Links im Beitrag erhalten beim Ausgeben `rel="sponsored"` (Vorschlag: zusätzlich `nofollow`).

## Befund in Kürze

- Ein Link-Wert `sponsored` oder `ugc` geht heute an drei Stellen verloren: im Client-Sanitizer
  (`CMS/assets/js/editor-init.js:589-593`), beim Speichern und beim Rendern
  (`CMS/core/Services/EditorJs/EditorJsHtmlSanitizer.php:429-449`, Liste in Zeile 431). Ohne diese Korrektur
  wäre jede neue Oberfläche wirkungslos.
- Der heutige Link-Dialog in Beiträgen und Seiten ist `window.prompt`
  (`CMS/assets/js/admin-content-editor.js:2887`). Danach wird `rel` hart auf `noopener noreferrer` gesetzt
  (`admin-content-editor.js:2863-2878`). Steht der Cursor nur in einem Link, gibt es keine Oberfläche
  (`admin-content-editor.js:3034`).
- Das registrierte Inline-Tool `hyperlink` ist ohne Wirkung: Die Inline-Toolbar ist global aus
  (`editor-init.js:5492`), und das KB-Modul meidet das Tool, weil es unter Editor.js 2.31 keinen Link setzt
  (`CMS/assets/js/admin-knowledgebase.js:93`).
- Das Update-Badge kommt aus `meridian_post_update_badge()` (`CMS/themes/cms-default/functions.php:1414-1422`),
  das Admin-Feld steht in `CMS/admin/views/posts/edit.php:862-880`.
- Es gibt keine generische Meta-Tabelle für Beiträge. Freies JSON trägt `posts.post_meta_json`
  (`CMS/core/SchemaManager.php:578`).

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
  um. Abschalten wirkt rückwirkend.
- **Eine Quelle für erlaubte `rel`-Werte.** PHP-Konstante `LinkRelPolicy::ALLOWED_REL`, gleiche Liste im JS, ein
  Test prüft die Gleichheit.
- **Barrierefreiheit.** Hover allein reicht nicht. Das Panel öffnet sich auch über Tastenkürzel und Tippen,
  hat `role="dialog"`, Fokusführung und Escape (WCAG 2.1.1, 1.4.13). Das Badge ist echter Text mit Kontrast
  ab 4,5:1 (WCAG 1.4.1, 1.4.3).
- **Zweisprachige Oberfläche.** Alle neuen Texte in Admin und Theme stehen in `CMS/lang/de.yaml` und
  `CMS/lang/en.yaml`. Der Badge-Text richtet sich nach der Inhaltssprache.
- **Rechtliches ist Information, keine Rechtsberatung.** Die Vorgaben zur Werbekennzeichnung stehen mit Quellen
  in [SOURCES.md](SOURCES.md).

## Dokumente

| Dokument | Inhalt |
|---|---|
| [CATALOG.md](CATALOG.md) | Arbeitspakete L-01 … L-09, S-01 … S-12, Q-01 … Q-05 mit Dateien, Akzeptanz, Tests, Aufwand |
| [DESIGN.md](DESIGN.md) | Datenfluss Editor → JSON → Sanitizer → Renderer → Theme/Feed; Flag-Speicherung; Vorrangtabelle |
| [DECISIONS.md](DECISIONS.md) | Entscheidungen D435-01 … D435-21 mit Optionen und Vorschlag |
| [SECURITY.md](SECURITY.md) | XSS, Attribut-Einschleusung, URL-Schemata, CSP/Trusted Types, Rechte |
| [SOURCES.md](SOURCES.md) | Google, schema.org, Recht DE/EU, WCAG, lokale Evidenz |

## Lieferreihenfolge

| Welle | Pakete | Grund |
|---|---|---|
| W1 Grundlage | L-01, L-02, Q-01 | Allowlist und Host-Erkennung; ohne sie geht jeder neue Wert verloren |
| W2 Editor | L-03 … L-06, L-08 | Panel, Auswahl-Leiste, Aufräumen |
| W3 Beitragsflag | S-01 … S-05 | Speicherung, Oberfläche, Rechte, Audit |
| W4 Ausgabe | S-06 … S-10 | Linkregel, Badge, JSON-LD, Feed, Sitemap |
| W5 Optional | L-07, L-09, S-11, S-12 | Block-`rel`, SunEditor, API-Feld, Exchange-Lücke |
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
  (`EditorJsHtmlSanitizer.php:254-256`, `editor-init.js:582-584`). Das ändert die Ausgabe bestehender Inhalte
  und bleibt für 4.4 vorgemerkt (D435-09). Das Panel setzt `target` immer ausdrücklich, damit `_self` erhalten
  bleibt.
- **Interne Linksuche** (Beitrag auswählen statt URL tippen). Eigener Ausbau.
- **Badge in Suchergebnissen und Hub-Sites.** `SearchDocument` trägt keine Meta-Daten
  (`CMS/core/Services/ContentTypes/SearchDocument.php:23-31`). In 4.3.5 nur geprüft und dokumentiert; Ausbau
  danach (siehe DESIGN.md, Abschnitt 6).
- **Externes Theme `cms-phinit`.** Es braucht einen eigenen Badge-Patch im Theme-Repository, wie bei 42X-01. Der
  Kern liefert dafür den Helfer `cms_post_sponsorship()` und zwei Filter.
- **WordPress-Importer.** WordPress hat kein Kernfeld für Sponsoring; keine automatische Zuordnung.
- **Inhaltsaustausch von `content_updated_at`.** Die bestehende Lücke
  (`CMS/core/Services/Exchange/ContentRowExchangeProvider.php:39-45`) ist als optionales Paket S-12 erfasst, kein
  Muss.
