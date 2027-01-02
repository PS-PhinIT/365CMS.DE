# Listenansichten

Kurzbeschreibung: Filter, Sortierung, Spalten und Seitengröße einer Admin-Liste wählen und als Ansicht speichern (seit 4.5.4).

**English summary:** The bar above seven admin lists sorts the list, chooses its columns and page size, and saves the result as a named view.
Views are private or, with the capability `lists.share`, shared with everyone who may open the list. A shared view never grants access.
Plugins add columns with the filter `cms_admin_list_columns`.

## Bedienung

Über der Liste stehen drei Menüs: *Ansichten*, *Sortierung* und *Spalten*. Alles geht mit der Tastatur und ohne JavaScript.

- **Sortieren:** im Menü *Sortierung* oder über den Tabellenkopf. Ein zweiter Klick dreht die Richtung um. Der Papierkorb zeigt immer das zuletzt Gelöschte zuerst, nur Kommentare bleiben nach Datum sortiert.
- **Spalten und Seitengröße:** im Menü *Spalten* wählen und *Anwenden*. Mit *Für mich merken* gilt die Auswahl bei jedem Aufruf der Liste, *Standard* stellt alles zurück.
- **Ansicht speichern:** Liste einstellen, im Menü *Ansichten* einen Namen eingeben und *Speichern*.
- **Ansicht ändern:** Ansicht öffnen, Filter oder Spalten ändern. Die Liste trägt dann den Hinweis *Geändert*; du kannst die Änderungen speichern oder zurücksetzen.
- **Verwalten:** *Ansichten verwalten* öffnet unter der Leiste alle Ansichten: umbenennen, teilen, löschen und mit *Zuerst öffnen* als Startansicht festlegen.
- *Alle (Standard)* zeigt die Liste ohne Ansicht.

Ansicht, Filter und Sortierung bleiben beim Blättern und nach Aktionen mit der Mehrfachauswahl erhalten.

| Liste | Filter in der Ansicht | Sortierung (Vorgabe zuerst) | Wählbare Spalten |
|---|---|---|---|
| Beiträge | Status, Kategorie, Anzeige, Suche | angelegt, geändert, Titel, Status | Slug, Kategorie, Status, Autor, Aktualisiert |
| Seiten | Status, Kategorie, Suche | angelegt, geändert, Titel, Status | wie Beiträge |
| Eigene Einträge, je Inhaltstyp | Status, Suche | geändert, Titel, Status | Status, Autor, Geändert |
| Benutzer | Rolle, Status | registriert, Name, E-Mail, Rolle, Status | E-Mail, Rolle, Gruppen, Support-Kontext, Status, Registriert |
| Kommentare | Status, Autor, Links, Inhalt | Datum | Beitrag, Status, Datum |
| Bestellungen | Status | angelegt, Betrag, Status | Kunde, Betrag, Status, Zahlung, Datum |
| Rechnungen | Format (seit 4.6.0, sobald es E-Rechnungen gibt) | Datum, Nummer, Bruttobetrag | Datum, Empfänger, Brutto, Status, Format (wie der Filter) |

Auswahl, Titel und Aktionen sind immer sichtbar. Die Spalte *Autor* erscheint bei Beiträgen und Seiten ohne eigene Auswahl nur, wenn die Seite
Inhalte mehrerer Autoren zeigt.

## Datenschutz und Rechte

- Suchbegriffe speichert eine Ansicht nur bei Beiträgen, Seiten und eigenen Einträgen. Bei Benutzern, Kommentaren, Bestellungen und Rechnungen
  können sie Personendaten enthalten; dort steht ein Hinweis neben dem Formular.
- Teilen braucht das Recht `lists.share`, ab Werk hat es nur die Rolle *Administrator*. Eine geteilte Ansicht sehen alle, die die Liste öffnen dürfen. Sie gibt niemandem neue Rechte.
- Ändern, umbenennen und löschen kann nur, wer die Ansicht angelegt hat. Ohne `lists.share` lässt sich eine eigene geteilte Ansicht noch zurückziehen und löschen.
- Wird ein Konto gelöscht, verschwinden seine privaten Ansichten. Geteilte bleiben stehen, verwalten kann sie dann jedes Konto mit `lists.share`.
- Grenzen: 30 eigene und 30 geteilte Ansichten je Liste, Name bis 80 Zeichen.

Zeigt eine Ansicht auf eine gelöschte Kategorie oder eine Rolle, die es nicht mehr gibt, öffnet die Liste ohne diesen Filter und nennt den Grund.

## Adressen

| Angabe | Bedeutung |
|---|---|
| `view=12` | öffnet die Ansicht 12; `view=0` die Liste ohne Ansicht |
| `sort=title`, `sort=-title` | auf- und absteigend |
| `per_page=100` | Seitengröße aus der Liste der erlaubten Werte |
| `cols=slug,status` | sichtbare Spalten; `default` für die Vorgabe, `none` für keine |
| `views=manage` | klappt die Verwaltung auf |

Angaben in der Adresse gehen vor der Ansicht, ein leerer Wert neben `view` schaltet einen Filter der Ansicht ab. Unbekannte Werte fallen weg.
Nennt die Adresse einen Filter und keine Ansicht, gilt die Startansicht nicht; Verweise aus anderen Seiten zeigen also, was sie ankündigen.
Ist eine Startansicht festgelegt, tragen die Links der Liste ohne Ansicht `view=0`. Formulare der Liste, die nach der Aktion zurückspringen, geben `ListState::returnField()` aus; damit führt der Rücksprung wieder in die Startansicht.

## Technik

| Teil | Datei |
|---|---|
| Listen, Filter, Sortierungen und Spalten | `CMS/core/Services/AdminLists/ListRegistry.php`, `ListDefinition.php` |
| Stand einer Liste aus Adresse, Ansicht und Vorlieben | `CMS/core/Services/AdminLists/ListStateResolver.php`, `ListState.php` |
| Ansichten und Vorlieben speichern | `CMS/core/Services/AdminLists/ListViewService.php` |
| Endpunkt (nur POST) | `CMS/admin/list-views.php` |
| Leiste und Verwaltung | `CMS/admin/views/partials/list-views.php` |
| Tabelle | `cms_admin_list_views`, Vorlieben je Konto in `cms_user_meta` unter `admin_list_prefs` |

- SQL für die Sortierung stammt nur aus der festen Zuordnung in `ListRegistry`. Jede Sortierung endet mit der Nummer, damit beim Blättern keine Zeile fehlt oder doppelt erscheint.
- Solange niemand etwas gespeichert hat, kostet die Leiste keine Abfrage. Der Merker dafür ist die Option `admin_list_views_used`.
- Vor dem Datenbank-Update auf 4.5.4 fehlt die Tabelle. Sortierung und Spalten gehen dann schon, das Speichern von Ansichten erscheint danach.

### Spalten aus Plugins

```php
CMS\Hooks::addFilter('cms_admin_list_columns', static function (array $columns, string $list): array {
    if ($list === 'posts') {
        $columns['word_count'] = [
            'label' => 'Wörter',
            // Ein Aufruf je Seite der Liste; Rückgabe: Nummer => Text
            'values' => static fn (array $ids): array => my_plugin_word_counts($ids),
        ];
    }

    return $columns;
}, 10);
```

`$list` ist `posts`, `pages`, `users`, `comments`, `orders`, `invoices` oder `content-entries:<typ>`. Der Schlüssel besteht aus Kleinbuchstaben, Ziffern und `_`
und darf keine vorhandene Spalte ersetzen. Die Spalte ist wählbar und ab Werk aus. Werte gibt der Core als Text aus; wirft das Plugin einen Fehler,
bleibt die Spalte leer und der Fehler steht im Protokoll.
