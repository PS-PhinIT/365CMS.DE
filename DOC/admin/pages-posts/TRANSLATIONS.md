# 365CMS: Admin: Übersetzungen

> **Stand:** 2026-12-29 | **Version:** 4.4.0 (in development) | **Status:** Beta

## English (summary)

*Content → Translations* (`/admin/translations`, capability `manage_translations`) shows a matrix of posts and pages with the
status of each content language: **missing**, **current** or **outdated** (the German source changed after the last sync).

German and English are always on; their texts stay in the content columns. *Content languages* switches on further languages
(`manage_settings`), each with its own URLs (`/fr/…`), sitemap files, search index and feed. Their versions are stored in
`content_translations` with title, slug, excerpt, content, SEO data, status (draft/published) and revisions. If a version is
missing, posts and pages answer 404 or redirect (302) to the German version, as configured per type; entries of custom content
types show the German text with the German canonical. Theme and form texts of further languages appear in English.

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

### SEO je Sprache

- Leere Angaben bildet das CMS aus Titel, Kurztext und Text derselben Sprache, nie aus den deutschen Angaben.
- Ein Canonical gilt nur für die Fassung, bei der er steht.
- hreflang und Sitemap folgen derselben Bedingung: Die Fassung ist veröffentlicht und hat Titel oder Inhalt.
- `og:locale` nennt die Sprache der Seite, `og:locale:alternate` die übrigen vorhandenen.

### Rechte

`manage_translations` für die Seite; zusätzlich `edit_all_posts` (Beiträge), `manage_pages` (Seiten) bzw. das Recht des
Inhaltstyps. Veröffentlichen und Ändern veröffentlichter Fassungen folgen dem Freigaberecht des Inhalts. Sprachen ein- und
ausschalten verlangt `manage_settings`. Alle Aktionen sind per CSRF geschützt und stehen im Audit-Log.

### Dateien

`CMS/admin/translations.php`, `CMS/admin/modules/translations/TranslationsModule.php`,
`CMS/admin/views/content/{translations,translation-edit,translation-languages}.php`, `CMS/core/Services/Content/Translation/`,
`CMS/core/Services/TranslationStatusService.php`, `CMS/core/Services/FeatureHooks/{TranslationHooks,ContentOverviewHooks}.php`
