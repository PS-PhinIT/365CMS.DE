# Mehrfachauswahl in Listen

Kurzbeschreibung: mehrere Einträge einer Admin-Liste ankreuzen und eine Aktion auf alle anwenden (seit 4.5.1).

## Bedienung

Kreuze die Einträge an, wähle über der Liste eine Aktion und klicke auf *Anwenden*. Das Kästchen im Tabellenkopf wählt alle Einträge der Seite aus.
Alles geht auch ohne JavaScript, nur die Zahl der ausgewählten und *Alle auf dieser Seite auswählen* fehlen dann.

- Klappt ein Eintrag nicht, laufen die übrigen weiter. Die Meldung nennt ihn mit Grund.
- Löschen und Ersetzen fragen auf einer Zwischenseite nach. Ausgeführt wird erst danach.
- Filter, Suche und Seite der Liste bleiben erhalten.
- Blendet eine Suche im Browser (Schriften) angekreuzte Zeilen aus, verlieren sie ihr Häkchen. Die Aktion gilt nur für sichtbare Einträge.

| Seite | Aktionen | Höchstens je Aufruf |
|---|---|---|
| Plugins | Aktivieren, Deaktivieren, Pausieren, Fortsetzen | 50 |
| Plugins | Löschen | 10 |
| Themes | Löschen; das aktive Theme hat kein Kästchen | 10 |
| Broken Link Checker | Erneut prüfen, Ignorieren, Wieder melden | 100 |
| Broken Link Checker | Vorschlag übernehmen | 20 |
| Barrierefreiheit prüfen | Funde mit einem Grund ausblenden, Wieder anzeigen (4.5.4) | 100 |
| Weiterleitungen | Aktivieren, Deaktivieren, Löschen | 100 |
| Tabellen, Hub-Sites | Duplizieren | 20 |
| Tabellen | Löschen | 100 |
| Hub-Sites | In den Papierkorb | 100 |
| Hub-Sites: Templates | Kopieren | 20 |
| Hub-Sites: Templates | Löschen; Standard-Templates und benutzte bleiben stehen | 100 |
| EditorJS Block Vorlagen | Duplizieren | 20 |
| EditorJS Block Vorlagen | Löschen; die Rückfrage nennt die Verwendungen | 50 |
| Eigene Felder | Feldgruppen löschen, Felder einer Gruppe löschen | 100 |
| Formulare | Aktivieren, Deaktivieren, In den Papierkorb, Wiederherstellen | 100 |
| Formulare | Duplizieren, Endgültig löschen | 20 |
| Knowledgebase | Einträge in den Papierkorb, Kategorien löschen | 100 |
| Downloads: Kategorien | Löschen | 100 |
| Downloads: GitHub, Einträge einer Verbindung | Auswählen und anlegen, Nicht mehr melden, Wieder anbieten, Jetzt archivieren (mit Rückfrage), Wieder veröffentlichen, Nicht mehr abgleichen, Wieder abgleichen (4.5.3) | 100 |
| Eingegangene Dateien | In die Medienverwaltung, Als Download-Entwurf; jeweils nur mit dem Recht am Ziel, mit allen Dateien der Einsendung (4.5.2) | 25 |
| Eingegangene Dateien | Ablehnen, Löschen | 100 |
| Community | Beiträge freigeben, Sperren aufheben, Ränge löschen | 100 |
| Schriften | Neu laden, Löschen | 10 |
| Landingpage: Karten | Löschen | 100 |
| Medien: Kategorien | Löschen; System-Kategorien sind gesperrt | 50 |
| Newsletter: Kampagnen | Versand stoppen, Löschen; ein laufender Versand wird beim Löschen ausgelassen | 100 |
| Newsletter: Vorlagen | Löschen | 100 |
| Feeds: Digests | Test senden | 10 |
| Feeds: Digests, Mitglieder-Abos | Löschen | 100 |
| Updates | Plugins aktualisieren, streng nacheinander | 10 |
| Backups | Löschen | 10 |
| Webhooks | Test senden | 10 |
| Webhooks | Aktivieren, Deaktivieren, Löschen | 100 |
| Firewall | Aktivieren, Deaktivieren, Nur simulieren, Scharfschalten, Löschen | 100 |
| AntiSpam | Blacklist-Einträge löschen | 100 |
| Cookies | Kategorien löschen, Services löschen; Pflicht-Einträge sind gesperrt | 100 |
| Pakete | Aktivieren, Deaktivieren | 100 |
| Bestellungen | Stornieren, Als fehlgeschlagen markieren; bezahlte nur einzeln | 100 |
| Benutzer | neu: Alle Sitzungen beenden | keine |
| Benutzer | Dauerhaft löschen | 200 |
| Kommentare | Endgültig löschen | 200 |
| Feeds: Quellen, Artikel, Bereiche | Löschen | 200 |

Der 404-Monitor hat keine Auswahl: Jeder Pfad braucht beim Übernehmen ein eigenes Ziel. Ablehnen in der Community bleibt einzeln, weil jeder
Beitrag seinen Grund bekommt. Zahlungen, Erstattungen, Rechnungen, Löschen von Bestellungen und Paketen sowie neue Webhook-Geheimnisse gehen
ebenfalls nur einzeln.

Beiträge, Seiten, Downloads, Kommentare, Papierkorb und einige andere Listen hatten schon vorher eine eigene Mehrfachauswahl. Bei Benutzern,
Kommentaren und Feeds fragt ein Fenster vor dem endgültigen Löschen nach; ohne JavaScript erscheint stattdessen die Zwischenseite. Dasselbe gilt für
*Papierkorb leeren* bei den Kommentaren. Gefragt wird immer genau einmal.

## Baustein für weitere Listen

| Teil | Datei |
|---|---|
| Prüfen, ausführen, Teilergebnis, Kästchen | `CMS/core/Http/BulkAction.php` |
| Leiste | `CMS/admin/views/partials/bulk-bar.php` |
| Zwischenseite | `CMS/admin/views/partials/bulk-confirm.php` |
| Skript | `CMS/assets/js/admin-bulk.js` |

Die Seite muss über `admin/partials/section-page-shell.php` laufen. Seiten ohne sie geben nur `action=bulk` dorthin, siehe `CMS/admin/site-tables.php`.
Seiten ganz ohne diese Hülle binden die Zwischenseite selbst ein, siehe `CMS/admin/updates.php`.

1. Aktionen im Modul festlegen und `getData()` als `bulk` mitgeben:

```php
public static function bulkAction(): BulkAction
{
    return new BulkAction('menusBulk', [
        'archive' => ['label' => 'Archivieren', 'done' => ['Ein Menü archiviert.', '%d Menüs archiviert.']],
        'delete' => [
            'label' => 'Löschen', 'done' => ['Ein Menü gelöscht.', '%d Menüs gelöscht.'], 'max' => 50, 'danger' => true,
            'question' => ['Ein Menü löschen?', '%d Menüs löschen?'],   // mit Rückfrage
            'warning' => 'Das lässt sich nicht rückgängig machen.',
        ],
    ]);   // Ordnernamen statt Nummern: dritter Parameter BulkAction::SLUGS
}
```

2. Je Eintrag dieselbe Methode aufrufen wie der einzelne Knopf. Sie prüft Schutz und Abhängigkeiten und schreibt das Protokoll:

```php
public function bulk(array $post): array
{
    return self::bulkAction()->handle($post, fn (string $id, string $action): array => match ($action) {
        'archive' => $this->archive((int) $id),
        'delete' => $this->delete((int) $id),
    }, ['name' => fn (string $id): string => $this->titleOf((int) $id)]);
}
```

3. In der Seitendatei `bulk` als Aktion erlauben, erst nach der Rechteprüfung an `$module->bulk($post)` geben und `js/admin-bulk.js` laden. Braucht
   eine einzelne Aktion ein weiteres Recht, prüft es die Methode je Eintrag oder die Seitendatei vor dem Aufruf.
4. In der Ansicht über der Tabelle:

```php
$bulkBar = $data['bulk'];
$bulkUrl = '/admin/menus';
$bulkAll = 'd-md-none';   // nur bei table-mobile-md; bei Karten '' und ohne Tabellenkopf
require dirname(__DIR__) . '/partials/bulk-bar.php';
```

   Im Tabellenkopf `<?= $bulkBar->headCheckbox() ?>`, je Zeile `<?= $bulkBar->checkbox((string) $id, $name) ?>`. Der dritte Parameter sperrt das
   Kästchen und nennt den Grund. Die Spalte zählt beim `colspan` leerer Listen mit.

Weitere Angaben für `handle()`:

| Angabe | Zweck |
|---|---|
| `order` | Reihenfolge der Ausführung, etwa Basis-Plugins zuerst |
| `preview` | Tabelle der Zwischenseite statt der Namensliste; Zeilen mit `skip` stehen mit Grund da und gehen nicht mit |
| `back` | Adresse der Liste, wenn sie nur mit Parametern erreichbar ist, etwa `?tab=categories`; gilt für *Abbrechen* und den Rücksprung |
| `resume` | CSRF-Aktion der Seite. Bricht PHP bei einem Eintrag ganz ab, wiederholt der Browser die Anfrage ohne ihn (Status 307). Nur nötig, wo fremder Code läuft |

### Nur die Rückfrage, für Listen mit eigener Ausführung

Führt eine Liste ihre Auswahl in einem Zug aus und fragt ihr Skript schon selbst nach, genügt `ask()`:

```php
$question = $bulk->ask('delete', $post, fn (): array => ['columns' => [], 'rows' => $rows], ['back' => $url, 'fields' => ['return' => $url]]);
if ($question !== null) {
    return $question;   // Zwischenseite; gelöscht ist noch nichts
}
```

Das Formular trägt `<input type="hidden" name="bulk_confirmed" value="">`. Das Skript setzt das Feld erst nach seiner Rückfrage auf `1`, damit keine zweite
kommt. Ohne JavaScript bleibt es leer, und der Server fragt. Die Kästchen brauchen dafür `name="ids[]"` und `form`. `fields` sind weitere Felder, die beim
Bestätigen mitgehen, `total` die Anzahl für die Überschrift, wenn die Tabelle nur einen Teil zeigt. Zeilen mit `skip` gehen nicht mit. Alle Prüfungen
gehören in die Ausführung, denn zwischen Anzeige und Bestätigung kann sich etwas ändern.

Blendet erst ein Skript die Leiste ein, macht die Klasse `content-listing-bulkbar-nojs` sie ohne JavaScript sichtbar; `content-listing-js-only` blendet dort
aus, was nur ein Skript bedienen kann.

`seconds` begrenzt die Zeit einer Aktion (Standard 20). Was danach übrig ist, nennt die Meldung zum erneuten Auswählen.
Eine Aktion mit `report` zeigt auch die Erfolgsmeldung je Eintrag.
