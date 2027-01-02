# 365CMS Projektdokumentation | Admin: Eigene Felder

> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Status:** Stable
> **Route:** `/admin/custom-fields` | **Capability:** `manage_settings` (nur Administratoren) | **CSRF-Aktion:** `admin_custom_fields`

## English (summary)

*Eigene Felder* (custom fields) add structured values to posts, pages, entries of your own content types, downloads and knowledge base entries. A field group bundles fields and defines the types they appear for. Values are stored as versioned JSON in `custom_fields_json` next to the content and in every revision, so saving, autosave, restoring a post revision, the recycle bin, search and import/export keep them. There are 32 field types. Fields can have a default value, placeholder, prefix, suffix and width, and can depend on other fields; groups can be limited to categories, templates and roles. Every value is checked against its definition when it is saved, imported and read. References to content that is not public produce no output. Only active, public fields reach the website. Deleting a definition never deletes values. Themes read fields through `cms_custom_field()`, `cms_custom_field_html()`, `cms_custom_fields()` and `cms_custom_fields_html()`. Values currently apply to all languages of a content item.

## Deutsch

### Feldgruppe und Felder

Eine Feldgruppe hat einen Namen, die Inhaltstypen (Beiträge, Seiten, [eigene Typen](CONTENT-TYPES.md), Downloads, Wissensdatenbank), eine Reihenfolge und die Ausgabe: *Nur über das Theme* oder *Automatisch unter dem Inhalt*. Jedes Feld hat Bezeichnung, Schlüssel und Typ. **Schlüssel und Typ stehen nach dem Anlegen fest**, weil gespeicherte Werte am Schlüssel hängen. Schlüssel sind über alle Gruppen eindeutig; Spaltennamen wie `title` sind gesperrt.

| Gruppe | Typen | Wert und Prüfung |
|---|---|---|
| Text | einzeilig, mehrzeilig, formatiert | höchstens 500, 20 000 bzw. 50 000 Zeichen, eigene Höchstlänge möglich; formatierter Text wird über HTMLPurifier bereinigt |
| Kontakt | E-Mail-Adresse, Telefonnummer, Webadresse | gültige Adresse; Telefon aus Ziffern, Leerzeichen und `+ ( ) / -`; Webadressen nur `http`/`https` |
| Zahl | Zahl, Bereich (Schieberegler) | Komma oder Punkt; Mindest-, Höchstwert und Schrittweite; der Schieberegler braucht beide Grenzen |
| Zeit | Datum, Uhrzeit, Datum mit Uhrzeit | `JJJJ-MM-TT`, `HH:MM`, `JJJJ-MM-TTTHH:MM` |
| Auswahl | Ja/Nein, Auswahl (ein oder mehrere Werte), Optionsfelder, Schaltergruppe | nur Werte der Liste (`wert\|Bezeichnung`, höchstens 100); Ja/Nein kann kein Pflichtfeld sein |
| Gestaltung | Farbe, Symbol | `#rrggbb`; Symbol aus einer festen Liste |
| Medien | Bild, Galerie, Datei, Einbettung | Pfad dieser Website oder `http`/`https`; Galerie bis 100 Bilder; YouTube und Vimeo laden erst nach Zustimmung, andere Adressen erscheinen als Link |
| Verweise | Inhalt, Seitenlink, Verknüpfung, Kategorie/Schlagwort, Benutzer, Formular, Tabelle | Ziel aus der Suche im Editor; Art der Ziele je Feld einschränkbar |
| Gliederung | Hinweis, Reiter, Akkordeon | ohne Wert; Reiter und Akkordeon fassen die folgenden Felder bis zum nächsten Gliederungsfeld zusammen |

**Weitere Angaben je nach Typ:** Standardwert (nur bei neuen Inhalten), Platzhalter, Vor- und Nachsatz (auch auf der Website), Breite im Editor.

**Bedingte Anzeige:** Ein Feld erscheint nur, wenn alle oder mindestens eine von bis zu zehn Regeln zutreffen, zum Beispiel *Art ist gleich haus*. Ein ausgeblendetes Feld ist nie Pflicht, behält seinen gespeicherten Wert, erscheint weder auf der Website noch in der Suche und zählt für andere Regeln als leer. Der Server entscheidet; das Skript im Editor zeigt nur das Ergebnis.

**Orte:** Eine Gruppe gilt auf Wunsch nur für bestimmte Kategorien, Vorlagen des Themes oder Rollen. Kategorie und Vorlage wirken im Editor und auf der Website. Die Rolle blendet die Gruppe nur im Editor aus und ist kein Zugriffsschutz.

**Verweise:** Auf der Website erscheinen nur veröffentlichte Ziele. Benutzerfelder zeigen den Anzeigenamen aktiver Konten, deren Profil nicht privat ist, nie die E-Mail-Adresse oder den Anmeldenamen. Einen Link gibt es nur, wenn das Konto eine öffentliche Autorenseite hat. Konten ohne Administratorrolle finden in der Suche nur Veröffentlichtes.

Ein Passwortfeld gibt es nicht: Der Wert stünde lesbar in Revisionen und Exporten.

| Eigenschaft | Wirkung |
|---|---|
| Pflichtfeld | gilt beim Speichern mit einem anderen Status als *Entwurf*, beim Einreichen und Freigeben und bei der Mehrfachaktion *Veröffentlichen*; geprüft werden die Felder, die das handelnde Konto sieht |
| Öffentlich | ohne Haken erscheint der Wert weder auf der Website noch in der Suche |
| In der Suche | nur zusammen mit *Öffentlich*; Ja/Nein, Farbe, Symbol, Bilder, Einbettungen und Formulare zählen nicht. Nach einer Änderung den Suchindex neu aufbauen |
| Im Teaser zeigen (4.6.1) | nur zusammen mit *Öffentlich*; der Wert erscheint auch dann, wenn eine [Zugriffsregel](ACCESS-RULES.md) den Text sperrt |
| Im Export | ohne Haken fehlt der Wert in Exportpaketen |
| Aktiv | inaktive Felder und Gruppen fehlen im Editor und auf der Website, ihre Werte bleiben |

### Im Editor

Beiträge, Seiten und Einträge eigener Typen zeigen die Karte *Eigene Felder*, sobald es aktive Felder für den Typ gibt. Eine ungültige Eingabe lehnt das Speichern mit Meldung ab, die Eingaben bleiben im Formular. Der Autosave überspringt ungültige Werte. *Auswählen* öffnet die Mediathek; ohne Administratorrolle lässt sich die Adresse eintragen. Die Werte gelten für alle Sprachfassungen. Bei Downloads steht die Karte im Abschnitt *Allgemein*. Downloads und Einträge der Wissensdatenbank lassen sich nicht als Ziel einer Verknüpfung wählen.

### Was mit Werten passiert

- **Revisionen** enthalten die Werte; der Vergleich zeigt Unterschiede je Feld. Das Wiederherstellen einer Beitragsrevision setzt sie zurück. Revisionen aus Versionen vor 4.4.0 kennen keine Werte und lassen den aktuellen Stand stehen.
- **Definition geändert:** Strengere Grenzen (Höchstlänge, Mindest- und Höchstwert) gelten beim nächsten Speichern, vorhandene Werte bleiben sichtbar. Eine entfernte Auswahlmöglichkeit blendet nur diesen Wert aus. Gilt eine Gruppe nicht mehr für einen Inhaltstyp, erscheinen ihre Werte dort nicht mehr.
- **Größe:** Alle Werte eines Inhalts zusammen dürfen höchstens 1 MB groß sein.
- **Definition gelöscht:** Die Werte bleiben gespeichert und werden nicht ausgegeben. Der Editor nennt die Schlüssel. Ein neues Feld mit demselben Schlüssel zeigt sie wieder, soweit sie zum Typ passen.
- **Export/Import:** Der Typ *Eigene Felder (Definitionen)* überträgt Gruppen und Felder und läuft vor Seiten und Beiträgen. Vorhandene Gruppen werden bei *Überschreiben* ergänzt, nie gekürzt; *Umbenennen* wirkt wie *Überspringen*. Importierte Werte prüft das CMS gegen die Definition dieser Installation. Verweise stehen im Paket mit dem Slug des Ziels und wirken, sobald es das Ziel hier gibt. Benutzer folgen der Zuordnung der Autoren, ohne Zuordnung entfallen sie.
- **Tabellen:** Eine Tabelle in einem öffentlichen Feld eines veröffentlichten Inhalts bietet ihren Export an, wenn er für sie eingeschaltet ist.
- **Medien:** Bilder, Galerien und Dateien in eigenen Feldern zählen im Verwendungsindex, Umbenennen und Verschieben passt sie an.

### Im Theme

```php
echo cms_custom_field_html($post, 'produkt_version');   // ein Feld, ausgabefertig
$version = cms_custom_field($post, 'produkt_version');  // roher Wert: vor der Ausgabe escapen
echo cms_custom_fields_html($post);                     // Gruppen mit automatischer Ausgabe als <dl>
foreach (cms_custom_fields($post)['verwandt']['links'] ?? [] as $link) { // öffentliche Ziele eines Verweisfelds
    echo '<a href="' . htmlspecialchars($link['url']) . '">' . htmlspecialchars($link['title']) . '</a>';
}
```

Mit Reitern oder Akkordeons ist die Ausgabe ein `<div class="cms-custom-fields">` mit einem Abschnitt je Gliederungsfeld. `cms_custom_field()` liefert bei *Seitenlink* die Adresse, bei anderen Verweisen den gespeicherten Verweis (`post:12`).

`$post` bzw. `$page` ist die Zeile aus dem Router mit `custom_fields_json`. `cms-default` gibt Gruppen mit *Automatisch unter dem Inhalt* bei Beiträgen und Seiten aus.

## Verwandte Dokumente

[POSTS.md](POSTS.md) · [PAGES.md](PAGES.md) · [../../theme/COMPONENTS.md](../../theme/COMPONENTS.md) · [../../core/DATABASE-SCHEMA.md](../../core/DATABASE-SCHEMA.md)
