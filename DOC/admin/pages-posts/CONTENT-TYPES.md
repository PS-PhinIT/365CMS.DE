# 365CMS Projektdokumentation | Admin: Inhaltstypen

> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Status:** Stable
> **Routen:** `/admin/content-types` (Recht `manage_settings`, nur Administratoren), `/admin/content-entries?type=<schlüssel>` (Rechte je Typ) | **CSRF-Aktionen:** `admin_content_types`, `admin_content_entries`

## English (summary)

*Inhaltstypen* (content types) add your own collections next to posts and pages, for example references or events. Each type has a fixed key, a URL prefix, its own menu entry, two capabilities (`edit_content_<key>`, `manage_content_<key>`), an optional archive and optional parts (block editor content, excerpt, image). Entries share the lifecycle of core content: review workflow with preview links, revisions, recycle bin, search, sitemap, media index, custom fields and import/export. The shared services know nothing about custom types; each type registers its own providers in `ContentTypeRegistry`. Themes can override the output with `content-types/<key>/archive.php` and `single.php`. Definitions are data only and never contain PHP, SQL or templates. Since 4.5.0, changes to published entries can be kept as a working copy, as for posts ([POSTS.md](POSTS.md#arbeitsfassung)).

## Deutsch

### Typ anlegen

| Angabe | Regel |
|---|---|
| Mehrzahl, Einzahl (DE/EN) | Mehrzahl ist Pflicht und steht im Menü und über der Übersicht |
| Schlüssel | Kleinbuchstaben, Ziffern, `_` (nicht am Ende); **steht nach dem Anlegen fest**, weil Rechte, eigene Felder, Vorlagen und Exportpakete darauf verweisen. Schlüssel vorhandener Typen wie `post` sind gesperrt |
| Adressanfang | Einträge liegen unter `/<adressanfang>/<slug>`, englisch unter `/en/…`. Belegte Adressen (Core-Routen, Plugins, Sprachkürzel, Ordner, vorhandene Seiten und Hub-Sites, andere Typen, reine Zahlen) lehnt das CMS ab. Umgekehrt nehmen Seiten und Hub-Sites die Adresse einer aktiven Übersicht nicht an |
| Bereiche | Inhalt, Kurztext, Beitragsbild, Übersichtsseite, Suche, Sitemap, aktiv. Abschalten löscht keine Werte |
| Darstellung | Einleitung der Übersicht (DE/EN), Einträge je Seite, Symbol im Adminmenü |

Ein abgeschalteter Typ hat keine öffentlichen Adressen, keine Suchtreffer und keine Sitemap-Einträge; seine Einträge bleiben im Admin bearbeitbar. Löschen lässt sich ein Typ erst, wenn er keine Einträge mehr hat, auch nicht im Papierkorb. Dabei entfernt das CMS auch die vergebenen Rechte des Typs.

### Rechte

| Recht | Erlaubt |
|---|---|
| `edit_content_<schlüssel>` | eigene Einträge schreiben, zur Prüfung einreichen, in den Papierkorb legen und wiederherstellen |
| `manage_content_<schlüssel>` | alle Einträge des Typs bearbeiten, veröffentlichen, freigeben und endgültig löschen |

Für Konten mit nur `edit_content_<schlüssel>` gilt:

- Änderungen an einem eigenen, schon erschienenen Eintrag gehen ohne neue Freigabe online, ebenso eine frühere Fassung. Das ist dieselbe Regel wie bei Beiträgen ([REVIEW.md](REVIEW.md)).
- Ein geplanter Eintrag ist noch nicht erschienen: Jede Änderung daran geht wieder in die Freigabe.
- Aus dem Papierkorb holen sie nur Einträge zurück, die sie selbst hineingelegt haben.

Beide stehen unter *Benutzer → Rollen & Rechte*. Administratoren haben sie immer. Bilder kann im Block-Editor hochladen, wer Administrator ist oder Beiträge schreiben darf; andere Konten wählen aus der Mediathek.

### Einträge

- **Liste** mit Status, Suche nach Titel und Slug, Mehrfachaktionen für den Papierkorb.
- **Editor** mit deutscher und englischer Fassung, Block-Editor, Beitragsbild, Status und Datum, Karte *Eigene Felder*, Freigabe mit Kommentar und Vorschau-Link ([REVIEW.md](REVIEW.md)). Vorschau-Links gelten bis zum Ablauf oder Widerruf, auch wenn der Typ abgeschaltet oder dem Ersteller das Recht entzogen wird.
- **Fassungen:** Jedes Speichern mit Änderungen legt den vorherigen Stand ab, höchstens 50 je Eintrag. Wiederherstellen setzt Texte, Slugs, Bild und eigene Felder zurück; Status und Datum bleiben.
- **Arbeitsfassung (4.5.0):** Änderungen an veröffentlichten, geplanten und privaten Einträgen kannst du mit **Als Arbeitsfassung speichern** ablegen, ohne dass Besucher sie sehen; **Änderungen veröffentlichen** übernimmt sie. Schaltflächen, Rückfragen und Vergleich arbeiten wie bei Beiträgen, siehe [POSTS.md](POSTS.md#arbeitsfassung). Zur Arbeitsfassung gehören die Texte beider Sprachen, Slugs, Beitragsbild, eigene Felder und die englischen SEO-Angaben, nicht aber Status und Datum. Automatisch gespeichert wird nicht. Statt **Wiederherstellen** steht bei früheren Fassungen **In die Arbeitsfassung laden**; Slug, Status und Datum bleiben dabei. Die Liste zeigt das Kennzeichen „Arbeitsfassung“. Bearbeiten darf sie, wer den Eintrag bearbeiten darf; an freigegebenen, noch nicht erschienenen Einträgen veröffentlicht sie nur, wer das Freigaberecht hat. Vorschau und Freigabe der Arbeitsfassung beschreibt [REVIEW.md](REVIEW.md#änderungen-prüfen-lassen).
- **Notizen und Aufgaben (4.5.1):** Je Sprache steht eine Karte **Notizen** unter dem Formular, siehe [NOTES.md](NOTES.md).
- **Fremde Änderungen:** Hat jemand den Eintrag inzwischen gespeichert, fragt der Editor nach, siehe [POSTS.md](POSTS.md#gleichzeitiges-bearbeiten). Mehrfachaktionen nennen, wie viele Einträge mangels Berechtigung übergangen wurden.
- **Slugwechsel** eines veröffentlichten Eintrags legt eine Weiterleitung an. Ein geänderter *Adressanfang* des Typs leitet alte Adressen nicht weiter. Wird eine frühere Adresse neu vergeben, schaltet das CMS die automatische Weiterleitung ab, sobald der neue Eintrag veröffentlicht ist. Eine von Hand eingerichtete Weiterleitung bleibt: Der Editor lehnt den Slug dann ab.
- **Slugs** gelten für beide Sprachen zusammen; der deutsche Slug eines Eintrags kann nicht der englische eines anderen sein.
- **Geplant:** Ein Datum in der Zukunft hält den Eintrag bis dahin zurück.
- **Papierkorb:** in der Liste des Typs und unter *Papierkorb*; der Slug ist dort frei und kommt beim Wiederherstellen zurück, solange er nicht neu vergeben ist.
- **Export/Import:** Typ *Inhaltstypen (Definitionen)* und *Einträge eigener Inhaltstypen*. Definitionen laufen zuerst; Einträge eines unbekannten Typs lehnt der Import mit Meldung ab. Beim Überschreiben bleiben Schlüssel und Adressanfang dieser Installation.
- **Eigene Felder:** Jeder Typ steht bei Feldgruppen als Ziel zur Wahl ([CUSTOM-FIELDS.md](CUSTOM-FIELDS.md)).

### Strukturierte Daten

*Inhaltstypen → Typ → Strukturierte Daten* legt fest, als was Suchmaschinen die Einträge lesen (seit 4.4.2). Titel, Kurztext und Beitragsbild kommen aus dem Eintrag, alles andere aus eigenen Feldern oder einem festen Wert.

| Art | Ausgabe | Pflichtangaben |
|---|---|---|
| Standort | `LocalBusiness` | Straße, Ort |
| Termin | `Event` | Beginn; Ort oder Adresse der Online-Teilnahme |
| Stelle | `JobPosting` | Beschreibung; Ort und Land oder Homeoffice mit Land |
| Produkt | `Product` mit `Offer` | Preis, Währung |

- Zur Auswahl stehen nur öffentliche Felder des Typs mit passender Feldart. Private Felder gelangen nie in die Ausgabe.
- Fehlt eine Pflichtangabe oder ist sie ungültig, bleibt der Eintrag eine allgemeine Seite. Der Editor des Eintrags zeigt, was fehlt.
- Auswahlwerte dürfen deutsch sein: „Vollzeit“, „Monat“, „auf Lager“ oder „abgesagt“ übersetzt das CMS.
- Öffnungszeiten stehen je Zeile, zum Beispiel „Mo–Fr 9:00–12:00, 13:00–17:00“.
- Export und Import der Inhaltstypen nehmen die Zuordnung mit.
- Plugins ändern die Ausgabe über den Filter `cms_entry_schema` ([HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)).

Geprüft ist die Gültigkeit gegen das Vokabular von schema.org. Ob Google ein Rich-Suchergebnis zeigt, entscheidet Google; der *Test für Rich-Suchergebnisse* sagt, ob die Seite dafür in Frage kommt.

### Öffentliche Ansicht

Übersicht und Eintrag setzen Titel, Beschreibung, `canonical` und bei vorhandener englischer Fassung `hreflang`. Ohne englische Fassung zeigt `/en/…` den deutschen Text und verweist per `canonical` auf die deutsche Adresse. Vorlagen sucht das CMS in dieser Reihenfolge: Theme `content-types/<schlüssel>/<archive|single>.php`, Theme `content-types/<archive|single>.php`, Core `CMS/views/content-types/`. Variablen: [COMPONENTS.md](../../theme/COMPONENTS.md#eigene-inhaltstypen-seit-440).

### Grenzen

Eigene Typen haben in dieser Ausbaustufe keine Kategorien und Tags, Kommentare, Ablaufdaten, Einträge im Redaktionskalender, SEO-Felder je Eintrag, Feeds, IndexNow-Meldung, automatische Zwischenspeicherung und keinen Fassungsvergleich.

## Verwandte Dokumente

[CUSTOM-FIELDS.md](CUSTOM-FIELDS.md) · [REVIEW.md](REVIEW.md) · [../../theme/COMPONENTS.md](../../theme/COMPONENTS.md) · [../../core/DATABASE-SCHEMA.md](../../core/DATABASE-SCHEMA.md) · [../../core/HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)
