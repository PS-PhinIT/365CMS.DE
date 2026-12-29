# 365CMS: Admin: Übersetzungen

> **Stand:** 2026-12-29 | **Version:** 4.4.0 (in development) | **Status:** Beta

## English (summary)

*Content → Translations* (`/admin/translations`, capability `manage_translations`) shows a matrix of posts, pages, entries of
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
| Veraltet | Die deutsche Fassung (Titel, Inhalt oder Auszug) wurde nach dem letzten Abgleich geändert |

Verglichen wird ein Fingerabdruck aus Titel, Editor.js-Blöcken (ohne Zeitstempel und Versionsangabe) und Auszug. Für Englisch
steht der Abgleich in `translation_sync`, für weitere Sprachen in `content_translations.source_version`. Als abgeglichen gilt
eine Fassung, wenn sie gespeichert, aus dem Deutschen angelegt oder als aktuell markiert wurde. Eine Änderung am deutschen Text
ändert nie eine Übersetzung.

### Aktionen

| Aktion | Wirkung |
|---|---|
| Bearbeiten | Englisch: Editor des Inhalts in der EN-Ansicht; weitere Sprachen: Übersetzungseditor |
| SEO | SEO-Angaben der englischen Fassung |
| Übersetzung anlegen | Englisch: kopiert die deutsche Fassung nach EN; weitere Sprachen: Entwurf mit dem deutschen Text |
| Als aktuell markieren | übernimmt den aktuellen Stand der Quelle, ohne Text zu ändern |

### Übersetzungseditor

Titel, Slug, Kurztext, Inhalt und SEO-Angaben (Titel, Beschreibung, Canonical, Vorschau für soziale Netzwerke), daneben der
deutsche Text zum Vergleich. Öffentlich ist eine Fassung nur mit dem Status *Veröffentlicht* und solange der Inhalt selbst
öffentlich ist. Ein neuer Slug legt eine Weiterleitung von der alten Adresse an. Die letzten 20 Versionen lassen sich
wiederherstellen.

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
  nichts hinaus. Das Limit gilt je Dienst für die ganze Website und beginnt mit jedem Monat (UTC) neu.
- Die Schlüssel sind verschlüsselt gespeichert. DeepL-Schlüssel mit der Endung `:fx` nutzen den kostenlosen Tarif; bei Google
  muss im Projekt die Cloud Translation API eingeschaltet sein.
- Gesendet wird auch der Text von Entwürfen. Enthält er personenbezogene Daten, ist ein Vertrag zur Auftragsverarbeitung mit dem
  Anbieter nötig.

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
`CMS/admin/views/content/{translations,translation-edit,translation-languages,translation-texts,translation-terms,translation-hub,translation-service}.php`, `CMS/core/Services/Content/Translation/`,
`CMS/core/Services/TranslationStatusService.php`, `CMS/core/Services/FeatureHooks/{TranslationHooks,ContentOverviewHooks}.php`
