# 365CMS Projektdokumentation | Admin: Eigene Felder

> **Stand:** 2026-12-29 | **Version:** 4.4.0 (in Entwicklung) | **Status:** noch nicht veröffentlicht
> **Route:** `/admin/custom-fields` | **Capability:** `manage_settings` (nur Administratoren) | **CSRF-Aktion:** `admin_custom_fields`

## English (summary)

*Eigene Felder* (custom fields) add structured values to posts, pages and entries of your own content types. A field group bundles fields and defines the types they appear for. Values are stored as versioned JSON in `custom_fields_json` next to the content and in every revision, so saving, autosave, restoring a post revision, the recycle bin, search and import/export keep them. Every value is checked against its definition when it is saved, imported and read. Only active, public fields reach the website. Deleting a definition never deletes values. Themes read fields through `cms_custom_field()`, `cms_custom_field_html()`, `cms_custom_fields()` and `cms_custom_fields_html()`. Values currently apply to all languages of a content item.

## Deutsch

### Feldgruppe und Felder

Eine Feldgruppe hat einen Namen, die Inhaltstypen (Beiträge, Seiten, [eigene Typen](CONTENT-TYPES.md)), eine Reihenfolge und die Ausgabe: *Nur über das Theme* oder *Automatisch unter dem Inhalt*. Jedes Feld hat Bezeichnung, Schlüssel und Typ. **Schlüssel und Typ stehen nach dem Anlegen fest**, weil gespeicherte Werte am Schlüssel hängen. Schlüssel sind über alle Gruppen eindeutig; Spaltennamen wie `title` sind gesperrt.

| Typ | Wert | Prüfung |
|---|---|---|
| Text (einzeilig, mehrzeilig) | Text | höchstens 500 bzw. 20 000 Zeichen, eigene Höchstlänge möglich |
| Formatierter Text | HTML | durch HTMLPurifier bereinigt, höchstens 50 000 Zeichen ohne Tags |
| Zahl | Zahl | Komma oder Punkt, Mindest- und Höchstwert |
| Ja/Nein | `true` oder kein Wert | kann kein Pflichtfeld sein |
| Datum | `JJJJ-MM-TT` | gültiges Kalenderdatum |
| Webadresse, E-Mail-Adresse | Text | nur `http`/`https` bzw. gültige Adresse |
| Auswahl (ein oder mehrere Werte) | hinterlegter Wert | nur Werte der Liste (`wert\|Bezeichnung`, höchstens 100) |
| Bild | Adresse | Pfad dieser Website oder `http`/`https` |

| Eigenschaft | Wirkung |
|---|---|
| Pflichtfeld | gilt beim Speichern mit einem anderen Status als *Entwurf*; nicht bei der Mehrfachaktion *Veröffentlichen* und der Freigabe eines schon eingereichten Inhalts |
| Öffentlich | ohne Haken erscheint der Wert weder auf der Website noch in der Suche |
| In der Suche | nur zusammen mit *Öffentlich*; Ja/Nein und Bild zählen nicht. Nach einer Änderung den Suchindex neu aufbauen |
| Im Export | ohne Haken fehlt der Wert in Exportpaketen |
| Aktiv | inaktive Felder und Gruppen fehlen im Editor und auf der Website, ihre Werte bleiben |

### Im Editor

Beiträge, Seiten und Einträge eigener Typen zeigen die Karte *Eigene Felder*, sobald es aktive Felder für den Typ gibt. Eine ungültige Eingabe lehnt das Speichern mit Meldung ab, die Eingaben bleiben im Formular. Der Autosave überspringt ungültige Werte. Die Werte gelten für alle Sprachfassungen.

### Was mit Werten passiert

- **Revisionen** enthalten die Werte; der Vergleich zeigt Unterschiede je Feld. Das Wiederherstellen einer Beitragsrevision setzt sie zurück. Revisionen aus Versionen vor 4.4.0 kennen keine Werte und lassen den aktuellen Stand stehen.
- **Definition geändert:** Strengere Grenzen (Höchstlänge, Mindest- und Höchstwert) gelten beim nächsten Speichern, vorhandene Werte bleiben sichtbar. Eine entfernte Auswahlmöglichkeit blendet nur diesen Wert aus. Gilt eine Gruppe nicht mehr für einen Inhaltstyp, erscheinen ihre Werte dort nicht mehr.
- **Größe:** Alle Werte eines Inhalts zusammen dürfen höchstens 1 MB groß sein.
- **Definition gelöscht:** Die Werte bleiben gespeichert und werden nicht ausgegeben. Der Editor nennt die Schlüssel. Ein neues Feld mit demselben Schlüssel zeigt sie wieder, soweit sie zum Typ passen.
- **Export/Import:** Der Typ *Eigene Felder (Definitionen)* überträgt Gruppen und Felder und läuft vor Seiten und Beiträgen. Vorhandene Gruppen werden bei *Überschreiben* ergänzt, nie gekürzt; *Umbenennen* wirkt wie *Überspringen*. Importierte Werte prüft das CMS gegen die Definition dieser Installation.
- **Medien:** Bilder in eigenen Feldern zählen im Verwendungsindex, Umbenennen und Verschieben passt sie an.

### Im Theme

```php
echo cms_custom_field_html($post, 'produkt_version');   // ein Feld, ausgabefertig
$version = cms_custom_field($post, 'produkt_version');  // roher Wert: vor der Ausgabe escapen
echo cms_custom_fields_html($post);                     // Gruppen mit automatischer Ausgabe als <dl>
```

`$post` bzw. `$page` ist die Zeile aus dem Router mit `custom_fields_json`. `cms-default` gibt Gruppen mit *Automatisch unter dem Inhalt* bei Beiträgen und Seiten aus.

## Verwandte Dokumente

[POSTS.md](POSTS.md) · [PAGES.md](PAGES.md) · [../../theme/COMPONENTS.md](../../theme/COMPONENTS.md) · [../../core/DATABASE-SCHEMA.md](../../core/DATABASE-SCHEMA.md)
