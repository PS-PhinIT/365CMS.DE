# 365CMS: Admin: Übersetzungen

> **Stand:** 2027-01-02 | **Version:** 4.5.4 | **Status:** Stable

## English (summary)

*Tools → Translations* (`/admin/translations`, capability `manage_translations`) shows a matrix of posts, pages, entries of
custom content types, downloads and knowledge base entries with the status of each content language: **missing**, **current** or **outdated** (the German source changed after the last sync).

German and English are always on; their texts stay in the content columns. *Content languages* switches on further languages
(`manage_settings`), each with its own URLs (`/fr/…`), sitemap files, search index and feed. Their versions are stored in
`content_translations` with title, slug, excerpt, content, SEO data, status (draft/published) and revisions. If a version is
missing, posts and pages answer 404 or redirect (302) to the German version, as configured per type; entries of custom content
types, downloads and knowledge base entries show the German text with the German canonical. Theme and form texts of further languages appear in English.

Categories, tags and hub sites are translated on their own pages, menu items in the menu editor. Without a translation they
appear in German. An internal menu link leads to the version in the visitor's language if there is one.

*Translation service* connects DeepL or Google Translate. It is off by default, needs an API key and explicit consent to send texts,
and stops at a monthly character limit. Results are drafts or unsaved suggestions; existing versions are never overwritten.

The *glossary* fixes the translation of terms for the translation service and the AI translation. Texts can be exported as XLIFF 1.2
for translation agencies and imported again; new versions become drafts. Translations of live texts go to the working copy (4.5.0); visitors see them only after publishing or when
replacing live versions is explicitly chosen.

## Deutsch

### Inhaltssprachen

Deutsch und Englisch sind immer eingeschaltet. Unter *Inhaltssprachen* am Ende der Übersicht kommen weitere dazu. Jede bekommt
eigene Adressen (`/fr/…`), eigene Sitemap-Dateien (`fr-pages.xml`, `fr-posts.xml`), einen Suchindex und einen Feed
(`/feed?lang=fr`). Eine Sprache lässt sich nicht einschalten, wenn unter ihrem Kürzel schon eine Seite, ein Beitrag, ein
Inhaltstyp, eine Hub-Site oder ein Ordner liegt. Beim Abschalten bleiben die Übersetzungen gespeichert.

| Was | Ohne Fassung in der Sprache |
|---|---|
| Beiträge, Seiten | 404 oder Weiterleitung (302) zur deutschen Fassung, einstellbar je Typ; gilt auch für Englisch |
| Einträge eigener Inhaltstypen | deutscher Text, Canonical zeigt auf die deutsche Adresse |
| Downloads, Wissensdatenbank | deutscher Text, Canonical zeigt auf die deutsche Adresse; gilt auch für Englisch |
| Kategorien, Schlagwörter | deutscher Name; das Archiv gibt es nur, wenn es Beiträge in der Sprache enthält |
| Menüs | deutscher Text; das Ziel ist die Fassung der Sprache, sonst die deutsche Seite |
| Hub-Sites | deutscher Text; ohne einen übersetzten Text zeigt der Canonical auf die deutsche Adresse |
| Theme, Formulare, Feed-Texte, Plugins | Englisch |
| Wiederverwendbare Blöcke | Deutsch |

### Status

| Status | Bedeutung |
|---|---|
| Fehlt | Titel und Inhalt der Sprache sind leer |
| Aktuell | Die deutsche Fassung ist seit dem letzten Abgleich unverändert |
| Veraltet | Die deutsche Fassung (Titel, Inhalt oder Auszug) wurde nach dem letzten Abgleich geändert. Block-Kennungen des Editors zählen nicht, auch nicht in Spalten |

Verglichen wird ein Fingerabdruck aus Titel, Editor.js-Blöcken (ohne Zeitstempel und Versionsangabe) und Auszug. Für Englisch
steht der Abgleich in `translation_sync`, für weitere Sprachen in `content_translations.source_version`. Als abgeglichen gilt
eine Fassung, wenn sie gespeichert, aus dem Deutschen angelegt oder als aktuell markiert wurde. Eine Änderung am deutschen Text
ändert nie eine Übersetzung.

### Aktionen

| Aktion | Wirkung |
|---|---|
| Bearbeiten | Englisch: Editor des Inhalts in der EN-Ansicht; weitere Sprachen: Übersetzungseditor |
| SEO | SEO-Angaben der englischen Fassung |
| Übersetzung anlegen | Englisch: kopiert die deutsche Fassung nach EN, bei Beiträgen und Seiten mit [Arbeitsfassung](POSTS.md#arbeitsfassung) in diese; sind Titel oder Text schon englisch vorhanden, ersetzt sie nichts, und ein vorhandener englischer Auszug bleibt. Steht er schon in der Arbeitsfassung, zeigt die Übersicht „In Arbeitsfassung“ und **Bearbeiten**. Weitere Sprachen: Entwurf mit dem deutschen Text |
| Als aktuell markieren | übernimmt den aktuellen Stand der Quelle, ohne Text zu ändern |

### Übersetzungseditor

Titel, Slug, Kurztext, Inhalt und SEO-Angaben (Titel, Beschreibung, Canonical, Vorschau für soziale Netzwerke), daneben der
deutsche Text zum Vergleich. Öffentlich ist eine Fassung nur mit dem Status *Veröffentlicht* und solange der Inhalt selbst
öffentlich ist. Ein neuer Slug legt eine Weiterleitung von der alten Adresse an. Die letzten 20 Versionen lassen sich
wiederherstellen. Eine wiederhergestellte Version trägt den Stand der deutschen Fassung von damals: Wurde der deutsche Text
seitdem geändert, steht sie auf *Veraltet* (Versionen aus der Zeit vor 4.4.6 immer).

Hat jemand anderes die Fassung inzwischen gespeichert, fragt das Speichern nach, siehe
[POSTS.md](POSTS.md#gleichzeitiges-bearbeiten). Das gilt seit 4.4.6 auch für die englischen SEO-Angaben, Begriffe, Hub-Texte und
das Fachglossar.

Die englischen SEO-Angaben bleiben erhalten, wenn Titel und Text der englischen Fassung geleert werden (seit 4.4.6): Sobald es
wieder eine englische Fassung gibt, gelten sie wieder.

### Notizen je Sprachfassung (4.5.1)

Beiträge, Seiten und eigene Einträge haben im Übersetzungseditor die Karte **Notizen**. Jede Sprache hat ihre eigenen, siehe [NOTES.md](NOTES.md). Bei Wissensdatenbank und Downloads gibt es keine.

### Arbeitsfassung je Sprachfassung

Seit 4.5.0 kannst du Änderungen an veröffentlichten Sprachfassungen von Beiträgen, Seiten, eigenen Einträgen, Wissensdatenbank und
Downloads mit **Als Arbeitsfassung speichern** ablegen. Besucher sehen bis **Änderungen veröffentlichen** die bisherige Fassung. Die Regeln
sind dieselben wie bei [Beiträgen](POSTS.md#arbeitsfassung), mit diesen Unterschieden:

- Jede Sprache hat ihre eigene Arbeitsfassung. Dazu gehören Titel, Slug, Kurztext, Text und SEO-Angaben, in der Wissensdatenbank jeder Bereich
  einzeln. Der Status gehört nicht dazu.
- Es gibt weder automatisches Speichern noch Bearbeitungssperre. Haben zwei Personen dieselbe Angabe geändert, fragt der Editor nach.
- Ohne Freigaberecht lässt sich eine veröffentlichte Fassung nur als Arbeitsfassung ändern. Mit [Freigabepflicht](REVIEW.md#freigabepflicht-seit-450) gilt das auch für englische Texte und SEO-Angaben von Beiträgen und Seiten sowie für XLIFF-Dateien mit „Auch öffentliche Fassungen ersetzen“.
- **In die Arbeitsfassung laden** ersetzt bei veröffentlichten Fassungen **Wiederherstellen**. Der Slug bleibt, ein Hinweis nennt den damaligen. Gehört die Version zu einem älteren deutschen Text, sagt das ein Hinweis; veröffentlicht steht die Übersetzung dann wie beim Wiederherstellen auf *Veraltet*.
- Steht danach wieder der veröffentlichte Text da, entfällt die Arbeitsfassung und die Übersetzung bleibt aktuell.
- Blöcke eines Plugins, das gerade fehlt, bleiben in der Arbeitsfassung, beim Veröffentlichen und beim direkten Speichern erhalten.
- Mit der Sprachfassung oder dem Inhalt verschwindet auch die Arbeitsfassung. Hat dein Fenster sie nicht gezeigt, lehnt der Server das Löschen ab.
- **Inzwischen gelöscht:** Löscht jemand die Sprachfassung, während du sie bearbeitest, bleiben deine Eingaben stehen und der Status springt auf *Entwurf*. Das nächste Speichern legt sie neu an.
- **Veraltet** verschwindet erst mit dem Veröffentlichen. Die Übersicht zeigt „In Arbeitsfassung“, nach dem Einreichen „Änderung in Prüfung“.
- Vorschau und Freigabe gibt es je Sprachfassung von Beiträgen, Seiten und eigenen Einträgen, siehe [REVIEW.md](REVIEW.md#änderungen-prüfen-lassen); Wissensdatenbank und Downloads haben beides nicht.
- **Englische SEO-Angaben** von Beiträgen, Seiten und eigenen Einträgen gehören zur Arbeitsfassung des Inhalts. Gibt es eine, landen sie dort und erscheinen, wenn
  sie im Editor des Inhalts veröffentlicht wird.

Aktionen: `_action=draft_discard` und `_action=draft_revision:<id>`; `delete` nimmt `draft_version` entgegen.

### Downloads und Wissensdatenbank

Beide Bereiche haben nur deutsche Felder. Jede andere Sprache, auch Englisch, entsteht im Übersetzungseditor.

- **Downloads:** Titel, Slug, Kurzbeschreibung, Beschreibung, SEO-Titel und SEO-Beschreibung. Die Adresse der Datei
  (`/download/<slug>`), Versionen, Änderungsprotokoll, Eigenschaften und Kategorien sind für alle Sprachen gleich.
- **Wissensdatenbank:** Titel, Slug, Kurzbeschreibung, Tooltip-Text und die acht Inhaltsbereiche. Fokusbegriff, Synonyme und
  Kategorie gelten für alle Sprachen. Automatische Links führen auf fremdsprachigen Seiten zur Fassung dieser Sprache, wenn es
  sie gibt.
- Der deutsche Slug unter `/en/…` oder `/fr/…` leitet (301) zum Slug der Sprache weiter, ebenso der Slug einer anderen Sprache.
- In weiteren Sprachen nennt die Glossar-Sitemap nur übersetzte Einträge.

### Kategorien, Schlagwörter und Hub-Sites

Die Karte *Kategorien, Schlagwörter und Hub-Sites* zeigt je Sprache, wie viele Begriffe übersetzt sind.

- **Begriffe:** Name, Slug und Beschreibung. Ohne Namen gibt es keine Übersetzung. Ein leerer Slug entsteht aus dem Namen; die
  alte Archivadresse leitet weiter. Den englischen Slug trägt man beim Begriff selbst ein.
- **Hub-Sites:** alle Texte einer Hub-Site mit dem deutschen Text daneben. Gespeichert wird je deutschem Text: Beim Umsortieren
  der Kacheln bleibt die Übersetzung, nach einer Änderung am deutschen Text ist er neu zu übersetzen. Englisch steht weiter im
  Editor der Hub-Site.

Menüs: siehe [MENUS.md](../themes-design/MENUS.md).

### Übersetzungsdienst

*Übersetzungsdienst* bindet DeepL oder Google Translate an, unabhängig von den KI-Diensten. Ab Werk ist er aus. Zum Einrichten
gehören Dienst, API-Schlüssel, Zeichenlimit je Monat und die Zustimmung *Texte an den gewählten Dienst senden*.

| Wo | Ergebnis |
|---|---|
| Übersicht, *Mit … übersetzen* | neuer Entwurf für eine fehlende Fassung |
| Übersicht, *Bis zu 10 fehlende übersetzen* | Entwürfe für die nächsten zehn fehlenden Fassungen einer Sprache |
| Übersetzungseditor | Titel, Kurztext und Inhalt im Formular, ungespeichert |
| Kategorien, Schlagwörter, Hub-Sites | leere Felder im Formular gefüllt, ungespeichert |
| Editor von Beiträgen und Seiten, englische Ansicht | Vorschau wie bei der KI-Übersetzung |

- Vorhandene Fassungen überschreibt der Dienst nie von selbst.
- Programmcode im Text bleibt unverändert, Code-Blöcke werden nicht gesendet.
- Gezählt werden die gesendeten Zeichen samt HTML, also etwas mehr, als der Anbieter berechnet. Reicht das Limit nicht, geht
  nichts hinaus; seit 4.4.6 gilt das auch für lange Texte, die in mehreren Teilen gesendet werden. Das Limit gilt je Dienst für die ganze Website und beginnt mit jedem Monat (UTC) neu.
- Bricht ein langer Text (über 20.000 Zeichen oder 40 Textstellen) mittendrin ab, bleiben die fertigen Teile seit 4.4.6
  verschlüsselt höchstens eine Stunde im Cache. Ein neuer Versuch setzt dort fort und zählt sie nicht noch einmal. Danach oder
  nach *Cache leeren* beginnt er von vorn; ist der ganze Text übersetzt, werden sie gelöscht.
- Die Schlüssel sind verschlüsselt gespeichert. DeepL-Schlüssel mit der Endung `:fx` nutzen den kostenlosen Tarif; bei Google
  muss im Projekt die Cloud Translation API eingeschaltet sein.
- Gesendet wird auch der Text von Entwürfen. Enthält er personenbezogene Daten, ist ein Vertrag zur Auftragsverarbeitung mit dem
  Anbieter nötig.

### Fachglossar

*Übersetzungen → Fachglossar* hält fest, wie Begriffe übersetzt werden (seit 4.4.2). Übersetzungsdienst und KI-Übersetzung
halten sich daran, in XLIFF-Dateien und im Übersetzungseditor stehen passende Begriffe als Hinweis.

| Angabe | Wirkung |
|---|---|
| Übersetzung je Sprache | ersetzt den Begriff; ohne Eintrag wird er frei übersetzt |
| Nicht übersetzen | der Begriff bleibt, wie er ist, etwa ein Produktname |
| Groß- und Kleinschreibung beachten | „Teams“ gilt dann nicht für „teams“ |
| Hinweis | steht für Übersetzer dabei |

- Gesucht wird das ganze Wort in genau dieser Form. Mehrzahl und gebeugte Formen sind eigene Begriffe. Bei mehreren Treffern gilt
  der längste.
- In Webadressen, E-Mail-Adressen, Domains und Shortcodes (`[site-table id="4"]`) ersetzt das CMS seit 4.4.6 nichts und zählt
  Begriffe dort nicht als Treffer, außer der Begriff ist selbst die ganze Adresse oder enthält sie („Booking.com Partner“).
- Beim Übersetzungsdienst setzt das CMS die Begriffe selbst ein. Bei der KI-Übersetzung stehen sie als Vorgabe in der Anfrage; das
  Ergebnis bitte prüfen.
- Höchstens 1000 Begriffe. CSV-Spalten: `begriff`, `nicht_uebersetzen` (`ja`), `schreibweise_beachten` (`ja`), `hinweis` und eine
  je Sprachkürzel. Der Import ändert vorhandene Begriffe und löscht
  keine; eine leere Sprachzelle lässt die gespeicherte Übersetzung stehen.

### Übersetzungsbüros (XLIFF)

*Übersetzungsbüros (XLIFF)* gibt Texte als XLIFF 1.2 aus und liest die übersetzte Datei wieder ein (seit 4.4.2). Das Format lesen die
gängigen Übersetzungsprogramme.

- **Ausgeben:** je Inhaltsart und Sprache fehlende und veraltete oder alle Fassungen, höchstens 100 Inhalte je Datei. Im
  Übersetzungseditor gibt *Als XLIFF laden* einen einzelnen Inhalt aus. Enthalten sind Titel, Kurztext, Inhalt und SEO-Texte, ohne
  Programmcode, Adressen und Slugs.
- **Einlesen:** Neue Fassungen werden Entwürfe. Bei öffentlichen Fassungen und englischen Texten veröffentlichter Inhalte kommt die
  Übersetzung in die [Arbeitsfassung](#arbeitsfassung-je-sprachfassung) (4.5.0), auch ohne Freigaberecht; Besucher sehen weiter den
  bisherigen Text. Hat dort schon jemand dieselben Felder geändert, bleibt deren Text stehen und die Meldung nennt die Felder. Eine
  erneut eingelesene Datei ersetzt den vorigen Import.
- **Sofort öffentlich** wird ein Text nur mit *Auch öffentliche Fassungen ersetzen* und dem Recht, den Inhalt zu veröffentlichen. Eine
  wartende Arbeitsfassung bleibt dabei erhalten.
- Wurde der deutsche Text nach der Ausgabe geändert, werden diese Stellen gemeldet und die bisherige Übersetzung bleibt dort stehen.
  Die Fassung gilt dann weiter als veraltet. Blieben Texte dadurch deutsch, übernimmt der Import den Inhalt nur als neuen Entwurf,
  nie in eine vorhandene oder öffentliche Fassung.
- Bei veralteten Fassungen steht die alte Übersetzung mit dem Status `needs-review-translation` in der Datei. Kommt sie unverändert
  mit diesem Status zurück, gilt sie nicht als neu.
- Formatierung kommt immer aus dem Original. Eine Datei kann weder HTML noch Skripte einschleusen.
- Dateien bis 20 MB, XLIFF 1.2 in UTF-8. XLIFF 2.x wird abgelehnt.
- Entwürfe stehen ebenfalls in der Datei. Vor der Weitergabe prüfen, ob sie vertrauliche Texte enthält.
- Bei englischen Texten von Beiträgen und Seiten laufen die Hooks `cms_after_post_copy_de_to_en` und `cms_after_page_copy_de_to_en`
  auch beim Einlesen.

### SEO je Sprache

- Leere Angaben bildet das CMS aus Titel, Kurztext und Text derselben Sprache, nie aus den deutschen Angaben.
- Ein Canonical gilt nur für die Fassung, bei der er steht.
- hreflang und Sitemap folgen derselben Bedingung: Die Fassung ist veröffentlicht und hat Titel oder Inhalt.
- `og:locale` nennt die Sprache der Seite, `og:locale:alternate` die übrigen vorhandenen.

### Rechte

`manage_translations` für die Seite; zusätzlich `edit_all_posts` (Beiträge), `manage_pages` (Seiten) bzw. das Recht des
Inhaltstyps, bei Kategorien und Schlagwörtern `edit_all_posts`, bei Hub-Sites `manage_settings`, bei Downloads `manage_downloads` und bei der Wissensdatenbank `manage_knowledgebase`. Veröffentlichen und Ändern veröffentlichter Fassungen folgen dem Freigaberecht des Inhalts. Sprachen ein- und
ausschalten und den Übersetzungsdienst einrichten verlangt `manage_settings`. Alle Aktionen sind per CSRF geschützt und stehen im Audit-Log.

### Dateien

`CMS/admin/translations.php`, `CMS/admin/modules/translations/TranslationsModule.php`,
`CMS/admin/views/content/{translations,translation-edit,translation-languages,translation-texts,translation-terms,translation-hub,translation-service,translation-exchange,translation-glossary}.php`, `CMS/core/Services/Content/Translation/`,
`CMS/core/Services/TranslationStatusService.php`, `CMS/core/Services/FeatureHooks/{TranslationHooks,ContentOverviewHooks}.php`
