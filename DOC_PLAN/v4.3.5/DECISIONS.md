# 365CMS 4.3.5: Entscheidungen

> **Stand:** 2026-12-27 | **Status:** alle Entscheidungen angenommen (27.12.2026) und mit 4.3.5 ausgeliefert; Vorschläge gegen 4.3.4 geprüft

Jede Entscheidung hat Optionen und einen Vorschlag mit Begründung. Rechtliche und SEO-Begründungen sind
Information aus den in [SOURCES.md](SOURCES.md) genannten Quellen, keine Rechtsberatung; die Google-Seiten konnten
weder bei der Recherche noch bei der Prüfung am 27.12.2026 direkt abgerufen werden. Freigabe heißt: Vorschlag übernehmen oder
Alternative wählen und hier unter **Beschluss** vermerken. Fundstellen stehen in [DESIGN.md](DESIGN.md), Quellen
in [SOURCES.md](SOURCES.md).

| ID | Thema | Vorschlag (Kurzform) | Status |
|---|---|---|---|
| D435-01 | Speicherort des Beitragsflags | `posts.post_meta_json` → `_cms.sponsored`, keine Schemaänderung | angenommen |
| D435-02 | Speicherort von `rel` pro Link | `rel`/`target` am `<a>` im Inline-HTML, kein `data-*` | angenommen |
| D435-03 | Erlaubte `rel`-Werte | eine Liste `LinkRelPolicy::ALLOWED_REL` mit `sponsored` und `ugc` | angenommen |
| D435-04 | „Follow“ im Panel | Zustand ohne SEO-Token, Beschriftung „Standard (folgen)“ | angenommen |
| D435-05 | Vorrang Link gegen Beitrag | Beitragsflag ergänzt `sponsored` an allen **externen** Links (Wunsch: „alle Links“); keine Ausnahmen | angenommen |
| D435-06 | `sponsored` plus `nofollow` | Einstellung `seo_sponsored_add_nofollow`, Standard an | angenommen |
| D435-07 | Badge-Text | Standard „Anzeige“ (Wunsch: „Sponsored“); Auswahl „Werbung“, „Gesponsert“ je Beitrag | angenommen |
| D435-08 | Badge-Position und Stil | an allen Update-Badge-Stellen plus Einzelansicht vor dem Titel; eigener deutlicher Stil | angenommen |
| D435-09 | `_blank`-Zwang für eigene absolute URLs | in 4.3.5 unverändert; Panel setzt `target` ausdrücklich | angenommen |
| D435-10 | Technik des Panels | eigenes Modul an `createCmsEditor`, nicht das Plugin `hyperlink` | angenommen |
| D435-11 | Tastenkürzel | Strg+K / Cmd+K, nur bei Cursor im Link oder bei Auswahl | angenommen |
| D435-12 | Umfang des Flags | nur Beiträge; Dienst typoffen | angenommen |
| D435-13 | Revisionen | kein Snapshot; Nachweis über Audit-Log | angenommen |
| D435-14 | Recht zum Entfernen | bei veröffentlichten Beiträgen nur mit Veröffentlichungsrecht | angenommen |
| D435-15 | JSON-LD | `sponsor` ergänzen, Typ beibehalten | angenommen |
| D435-16 | RSS | Titelpräfix mit Label und `<category>` | angenommen |
| D435-17 | News-Sitemap | gesponserte Beiträge ausschließen, Einstellung, Standard an | angenommen |
| D435-18 | Sichtbarer Werbehinweis am Link | Einstellung, Standard aus; nur außerhalb gekennzeichneter Beiträge | angenommen |
| D435-19 | Plugin `hyperlink.umd.js` | entfernen (samt Eintrag auf *Diagnose → Assets*) | angenommen |
| D435-20 | `rel` für Block-URLs | `button` und `linkTool` mit `data.rel` (COULD); Rest über Beitragsregel | angenommen |
| D435-21 | Ort der Durchsetzung | nach `content_render` im Router, zusätzlich direkt im Feed | angenommen |
| D435-22 | Sprache der Panel-Texte | fest deutsch wie die übrige Editor-Oberfläche | angenommen |
| D435-23 | Import ohne Kennzeichnung | entfernt sie nach der Regel aus D435-14 | entschieden |

## D435-01 · Speicherort des Beitragsflags

- **Frage:** Wo liegt „gesponsert“ samt Label und Sponsor, ohne Schema v29?
- **Optionen:**
  (a) neue Spalte `posts.is_sponsored` (Schema v29);
  (b) neue Spalte in `seo_meta` (legt sich zur Laufzeit selbst an, `SeoMetaRepository.php:150-166`, also versteckte
  Schemaänderung);
  (c) reservierter Schlüssel `_cms.sponsored` in `posts.post_meta_json`;
  (d) Tag oder Kategorie „Anzeige“.
- **Vorschlag:** (c). Die Spalte existiert, wird überall per `SELECT p.*` geladen, geht in den Austausch, kein
  Frontendcode liest sie bisher (kein Konflikt mit Vorlagenfeldern), und `updated_at` steigt mit. (a) widerspricht der 4.3.x-Linie. (d) ist leicht zu entfernen, lässt keinen
  Sponsornamen zu und mischt Taxonomie mit Rechtspflicht.
- **Folge:** Zusammenführung nach `sanitizePostTemplateMeta` (`PostsModule.php:965`, `3242-3244`); Vorlagen dürfen
  keine `_`-Felder mehr deklarieren. Plugins, die `post_meta_json` selbst lesen, sehen den Schlüssel `_cms`.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-02 · Speicherort von `rel` pro Link

- **Optionen:** (a) `rel` und `target` am `<a>` im Inline-HTML; (b) zusätzliche Markierung `data-cms-rel`;
  (c) eigene Linktabelle.
- **Vorschlag:** (a). Das ist HTML-Standard, wird schon von allen Sanitizern als Attribut behandelt
  (`EditorJsHtmlSanitizer.php:238-266`, `editor-init.js:575-621` und `679-722`, DOMPurify-Standardliste) und
  braucht kein neues JSON-Format. `data-*`
  überlebt heute keine der drei Ketten und müsste überall freigeschaltet werden.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-03 · Erlaubte `rel`-Werte

- **Vorschlag:** `nofollow sponsored ugc noopener noreferrer external author bookmark license tag` als
  `LinkRelPolicy::ALLOWED_REL`; JS-Konstante gleichlautend; Test vergleicht beide. Der Purifier nutzt dieselbe
  Liste (heute schon identisch, `PurifierService.php:196`). Reihenfolge der Eingabe bleibt, fehlende Tokens werden
  angehängt; keine feste Sortierung, damit gespeicherte Inhalte und Purifier-Ausgabe byte-gleich bleiben.
- **Begründung:** Ohne `sponsored` und `ugc` (fehlen in `EditorJsHtmlSanitizer.php:431`, `editor-init.js:605`) wäre
  jede neue Oberfläche wirkungslos.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-04 · „Follow“ im Panel

- **Optionen:** (a) Wert `follow`/`dofollow` schreiben; (b) „folgen“ = kein SEO-Token.
- **Vorschlag:** (b). `follow` ist kein Linktyp im HTML-Standard und steht nicht in `Attr.AllowedRel`
  (`PurifierService.php:196`), der Purifier entfernt ihn also; Google nennt ihn nach den zitierten Quellen nicht. Das Panel
  beschriftet den Zustand „Standard (folgen)“ / „Default (follow)“.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-05 · Vorrang Link gegen Beitrag

- **Optionen:** (a) Beitragsflag gewinnt, ergänzt `sponsored` an allen externen Links; (b) pro Link „ausnehmen“
  (z. B. redaktionelle Quellen) über eine Markierung; (c) nur Links ohne eigenes `rel` ändern.
- **Vorschlag:** (a). Nach Googles Spam-Richtlinien sollen Links in bezahlten Beiträgen keine Rankingsignale
  weitergeben; ein überflüssiges `sponsored` hat laut Google-Blog 2019 höchstens zur Folge, dass der Link nicht
  gewertet wird. (b) bräuchte ein `data-*`-Attribut durch alle Sanitizer und schafft eine Umgehung.
- **Abweichung vom Wunsch:** Gewünscht war „alle Links des Beitrags“. Interne Links (eigener Host, relativ, `#`),
  `mailto:` und `tel:` bleiben unverändert: `sponsored` auf eigene Seiten bewirkt nichts Gutes und schwächt nur
  die interne Verlinkung. Wer auch interne Links markieren will, wählt diese Entscheidung ab.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-06 · `sponsored` plus `nofollow`

- **Optionen:** (a) nur `sponsored`; (b) fest `sponsored nofollow`; (c) Einstellung.
- **Vorschlag:** (c), Standard an. Google akzeptiert nach den zitierten Quellen `sponsored`, `nofollow` oder
  beides für bezahlte Links. Ob andere Suchmaschinen `sponsored` auswerten, belegen die Quellen dieses Plans nicht;
  `nofollow` ist älter und verbreiteter. Die Einstellung ändert nur gekennzeichnete Beiträge.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-07 · Badge-Text

- **Optionen:** (a) fest „Sponsored“; (b) fest „Anzeige“; (c) Auswahl je Beitrag mit Standard „Anzeige“;
  (d) globale Einstellung.
- **Vorschlag:** (c) mit `anzeige` (Standard), `werbung`, `gesponsert`. Nach Fachberichten hielt der BGH („GOOD
  NEWS II“) „sponsored by“ bei einem bezahlten redaktionell gestalteten Beitrag nicht für ausreichend, und die
  Medienanstalten halten englische Begriffe auf deutschsprachigen Seiten nicht für deutlich genug. Ob eine
  Kennzeichnung im Einzelfall genügt, beurteilt das CMS nicht.
- **Abweichung vom Wunsch:** Gewünscht war eine Einstellung „Sponsored“. Die Einstellung heißt im Admin
  „Gesponserter Beitrag (Anzeige)“, das sichtbare Badge zeigt standardmäßig „Anzeige“.
  „Gesponsert“ bleibt wählbar, mit Warnhinweis im Formular. Die englische Ausgabe übersetzt das Label
  (Advertisement, Advertising, Sponsored). Intern heißt die Funktion weiter „sponsored“.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-08 · Badge-Position und Stil

- **Vorschlag:** an allen sieben Stellen des Update-Badges, dazu in der Einzelansicht in der Eyebrow vor dem
  Titel und als Hinweiskasten am Inhaltsanfang. Gleiche Pillenform wie das Update-Badge, aber eigener Stil mit
  Kontrast ab 4,5:1, mindestens 0,7 rem, Text ohne eckige Klammern. Teaser gesponserter Beiträge sichtbar abgesetzt
  (MStV § 22 Abs. 1 verlangt, dass Werbung klar erkennbar und eindeutig getrennt ist). Beide Badges, wenn auch ein
  Update-Datum gesetzt ist; „Anzeige“ zuerst.
- **Begründung:** Das Update-Badge ist bewusst dezent (Kommentar `functions.php:1430`, `style.css:2037`) und lautet
  fest `[UPDATE]` (`functions.php:1441`), nicht „(Aktualisiert)“. Nach einem Fachbericht zu OLG München
  29 U 2633/24 muss schon der Teaser als Werbung erkennbar sein.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-09 · `_blank`-Zwang für eigene absolute URLs

- **Optionen:** (a) unverändert; (b) `_blank` nur noch für externe Hosts.
- **Vorschlag:** (a) in 4.3.5. (b) ändert die Ausgabe bestehender Inhalte und gehört nicht in ein Patch-Release.
  Weil der Zwang nur bei fehlendem `target` greift (`EditorJsHtmlSanitizer.php:255-257`), setzt das Panel `target`
  immer ausdrücklich; `_self` bleibt dann erhalten. Für 4.4 vormerken.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-10 · Technik des Panels

- **Optionen:** (a) `hyperlink.umd.js` reparieren und die Inline-Toolbar einschalten; (b) eigenes Modul an
  `createCmsEditor`; (c) nur die Auswahl-Leiste in `admin-content-editor.js` erweitern.
- **Vorschlag:** (b). (a): Das Plugin setzt unter 2.31 keinen Link (`admin-knowledgebase.js:94`) und hat ein
  einwertiges `rel`-Select, das Mehrfachwerte löscht (`hyperlink.umd.js:730, 883-887`). (c) erreicht nur Beiträge
  und Seiten (`posts.php:500`, `pages.php:383`).
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-11 · Tastenkürzel

- **Optionen:** (a) Alt+K; (b) Strg+K / Cmd+K; (c) CMD+L wie das alte Plugin.
- **Vorschlag:** (b). Gängig für Links in Textprogrammen und im Editor.js-Core-Tool `link`. Alt+K erzeugt auf macOS
  ein Zeichen. Das Panel reagiert nur, wenn der Cursor im Link steht oder Text markiert ist; sonst bleibt das
  Ereignis unberührt (Browser-Suchleiste). In der KB im Browser prüfen, ob Core-Tool und Panel kollidieren (L-06).
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-12 · Umfang des Flags

- **Optionen:** (a) nur Beiträge; (b) Beiträge und Seiten; (c) alle Inhaltstypen über `ContentTypeRegistry`.
- **Vorschlag:** (a), wie angefragt. Der Dienst nimmt einen Typ entgegen, damit Seiten (`page_meta_json`) später
  ohne Umbau folgen. `ContentTypeRegistry` hat keinen Vertrag für Editor-Seitenleiste oder Rendering
  (`ContentTypeRegistry.php:35-39`); Plugins nutzen die Helfer freiwillig.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-13 · Revisionen

- **Optionen:** (a) Spalte `post_meta_json` in `post_revisions` (Schemaänderung); (b) kein Snapshot, Audit-Log.
- **Vorschlag:** (b). `post_revisions` hat die Spalte nicht (`SchemaManager.php:612-641`). Das Audit-Log
  dokumentiert wer, wann, alt, neu. Eine Wiederherstellung lässt das Flag stehen. Revisionsspalte als Kandidat für
  4.4 (Custom Fields).
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-14 · Recht zum Entfernen

- **Vorschlag:** Setzen mit Bearbeitungsrecht. Entfernen bei veröffentlichten Beiträgen nur mit
  Veröffentlichungsrecht (`ContentWorkflow::canPublishWith`, `ContentWorkflow.php:117`), sonst bleibt der alte
  Zustand. Muster wie SEC-410-28 (`PostsModule.php:1080-1088`).
- **Begründung:** Eine Kennzeichnung darf nicht still verschwinden.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-15 · JSON-LD

- **Optionen:** (a) nur `sponsor` ergänzen; (b) Typ `AdvertiserContentArticle`; (c) nichts.
- **Vorschlag:** (a). `sponsor` ist auf `CreativeWork` definiert. Googles Doku zu Article-Strukturdaten nennt nach
  den zitierten Quellen keine Eigenschaft für gesponserte Inhalte; ein Typwechsel bringt also nach heutigem Stand
  nichts und müsste `SUPPORTED_TYPES` (`SeoSchemaRenderer.php:18`) und die Zuordnung
  (`141`) ändern. Kein selbst erfundenes `isSponsored`.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-16 · RSS

- **Optionen:** (a) Titelpräfix „Anzeige: “; (b) nur `<category>`; (c) beides; (d) nichts.
- **Vorschlag:** (c). Feedreader zeigen kein Badge; der Titel ist das, was Leser sehen. `<category>` hilft beim
  Filtern.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-17 · News-Sitemap

- **Vorschlag:** gesponserte Beiträge standardmäßig aus `news.xml` ausschließen, Einstellung
  `seo_sitemap_news_exclude_sponsored`. Die Hauptsitemap bleibt unverändert.
- **Begründung:** Die Google-News-Richtlinien verlangen nach den zitierten Quellen, dass Sponsoring klar offengelegt
  wird; einen Ausschluss aus `news.xml` verlangen sie nicht. Der Ausschluss ist eine vorsichtige Voreinstellung, weil
  Werbebeiträge keine Nachrichten sind; wer gekennzeichnete Beiträge in Google News will, schaltet sie ab.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-18 · Sichtbarer Werbehinweis am Link

- **Optionen:** (a) nichts; (b) Einstellung: Server hängt „(Werbung)“ hinter Links mit `sponsored`; (c) Text im JSON.
- **Vorschlag:** (b), Standard aus, nur in nicht gekennzeichneten Beiträgen. Nach Kanzleiberichten hielten Gerichte
  Symbole oder Sternchen allein für unzureichend (OLG Köln 6 W 102/20, LG Berlin II 102 O 27/24); OLG Hamburg
  15 U 124/19 sah es in einem anderen Fall anders. Erzeugt beim Rendern, damit der Text
  einheitlich und abschaltbar bleibt. Standard aus, weil das die Ausgabe bestehender Inhalte nicht ändert.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-19 · Plugin `hyperlink.umd.js`

- **Optionen:** (a) behalten; (b) entfernen.
- **Vorschlag:** (b). Registriert, aber ohne Wirkung (`editor-init.js:5507, 5515-5524`), unter 2.31.7 defekt. Das
  Tool speichert nur `<a>`; vorhandene Inhalte sind nicht betroffen. Mit dem Tool verschwinden die Einträge auf
  *Diagnose → Assets* (`AssetInventory.php:83, 116, 165, 316`) und in `CMS/THIRD-PARTY-NOTICES.md:107`.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-20 · `rel` für Block-URLs

- **Optionen:** (a) nur Beitragsregel; (b) `data.rel` für `button` und `linkTool`; (c) für alle URL-Blöcke.
- **Vorschlag:** (b) als COULD. Button und Link-Karte sind die typischen Affiliate-Ziele. Fehlt `data.rel`, bleibt
  die Ausgabe gleich. Alle anderen Blöcke deckt die Beitragsregel ab.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-21 · Ort der Durchsetzung

- **Optionen:** (a) Filter an `content_render` mit Priorität; (b) Aufruf im Router nach `content_render`;
  (c) im `EditorJsRenderer`.
- **Vorschlag:** (b), dazu ein direkter Aufruf im `FeedService`. (a) würde Links späterer Plugin-Filter verpassen.
  (c) scheidet aus: Der Renderer ist ein Singleton ohne Beitragskontext (`EditorJsRenderer.php:40-77`) und
  einige Block-URLs entstehen außerhalb (`TimelineBlock`, `IncidentBlock`). Der Feed umgeht `content_render`
  (`FeedService.php:292-299`). Ein Filter `cms_link_rel_policy` erlaubt Plugins eigene Regeln.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-22 · Sprache der Panel-Texte

- **Optionen:** (a) fest deutsch im Modul, wie `EDITOR_I18N_DE` (`editor-init.js:44ff.`) und die Auswahl-Leiste
  (`admin-content-editor.js:2951-2975`); (b) Texte aus `CMS/lang/*.yaml` über einen neuen Übergabeweg an alle
  Aufrufer von `createCmsEditor`.
- **Vorschlag:** (a). Die Editor-Oberfläche ist heute durchgehend deutsch; ein einzelnes zweisprachiges Panel wäre
  uneinheitlich, und für (b) gibt es keinen gemeinsamen Konfigurationsweg. Die Übersetzung der ganzen
  Editor-Oberfläche gehört zu „Mehrsprachigkeit (Inhaltsplattform C)“ in 4.4. Adminformular (PHP) und Theme
  nutzen dagegen die Sprachdateien.
- **Beschluss:** angenommen wie vorgeschlagen (27.12.2026), umgesetzt in 4.3.5.

## D435-23 · Import ohne Kennzeichnung

- **Frage:** Darf ein Import mit „Überschreiben“ die Kennzeichnung „Anzeige“ eines vorhandenen Beitrags entfernen, wenn
  der Datensatz keine enthält?
- **Optionen:** (a) nie, Entfernen nur im Editor; (b) nach derselben Regel wie im Editor (D435-14): bei veröffentlichten
  Beiträgen nur mit Veröffentlichungsrecht des importierenden Kontos.
- **Beschluss:** (b), Entscheidung des Betreibers (27.12.2026), umgesetzt in 4.3.5. Ungültiges Meta-JSON und Datensätze
  ohne `post_meta_json` lassen die Kennzeichnung stehen; jede Änderung schreibt `post.sponsored_changed` mit
  `source` = `import`.
