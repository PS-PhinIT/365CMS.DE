# Notizen und Aufgaben

Kurzbeschreibung: interne Hinweise und Aufgaben direkt am Inhalt, im Beitrags-, Seiten-, Eintrags- und Übersetzungseditor (seit 4.5.1).

**English summary:** Editors can attach internal notes to a whole item or to one top-level block, reply once, mention people and turn a note into a task with an assignee and a due date. Notes never appear on the website, in previews, in the API or in exports. Nothing is sent unless *Benachrichtigen* (notify) is ticked.

## Bedienung

Die Karte **Notizen** steht unter dem Editor, je Sprache eine. Ein neuer Inhalt muss einmal gespeichert sein.

1. Öffne im Editor das Blockmenü und wähle **Notiz**. Der Block ist im Formular dann schon gewählt. Ohne Blockmenü wählst du ihn unter *Gehört zu*; *Ganzer Inhalt* gilt ohne Block.
2. Schreib den Text, höchstens 2.000 Zeichen ohne Formatierung.
3. Wahlweise suchst du Personen und setzt **Erwähnen** oder **Zuständig**, dazu **Fällig am**. Eine Frist braucht eine zuständige Person.
4. Speichere mit **Notiz hinzufügen**. Ungespeicherte Änderungen am Inhalt bleiben im Editor stehen.

Blöcke mit offenen Notizen haben am Rand eine Markierung mit der Anzahl; ein Klick führt zur Notiz, der Verweis in der Notiz zurück zum Block. **Erledigt** schiebt die Notiz in eine eigene Liste, **Wieder öffnen** holt sie zurück. Zu jeder Notiz gibt es eine Ebene Antworten.

Inhalte im HTML-Format haben keine Blöcke; dort gilt eine Notiz für den ganzen Inhalt. Ohne JavaScript arbeitet die Karte mit Seitenwechsel: Speichere dann zuerst den Inhalt. Blockmenü und Markierungen brauchen JavaScript.

Keine Notizen gibt es in der Wissensdatenbank, bei Downloads und für die englischen SEO-Angaben.

## Was mit einer Notiz geschieht

| Änderung | Notiz |
|---|---|
| Text ändern, Block verschieben | bleibt am Block |
| Block teilen | bleibt am ersten Teil |
| Eingabetaste vor dem ersten Zeichen | bleibt beim Text, der leere Absatz darüber hat keine Notiz |
| Blöcke verbinden, in eine andere Art umwandeln | bleibt, wenn Art und Text eindeutig passen, sonst **Ohne Zuordnung** |
| Block löschen und zurückholen, ausschneiden und einfügen | wird über Art und Text wiedergefunden, wenn es den Text genau einmal gibt |
| Block oder Inhalt kopieren, Englisch aus Deutsch übernehmen | die Kopie hat keine Notiz |
| Frühere Version wiederherstellen | wird neu zugeordnet |
| Arbeitsfassung veröffentlichen | bleibt |
| Export, Übersetzungsdatei (XLIFF) | nicht enthalten |
| Papierkorb | bleibt gespeichert, bis der Inhalt endgültig gelöscht wird |

Notizen unter **Ohne Zuordnung** gehen nicht verloren. Unter *Bearbeiten* wählst du einen anderen Block.

## Benachrichtigen

**Benachrichtigen (Mail mit Text der Notiz)** ist ab Werk aus. Ohne die Wahl geht nichts hinaus, auch nicht zur Frist.

Mit der Wahl bekommen zuständige und erwähnte Personen einmal eine Mitteilung und eine Mail mit dem Text der Notiz. Eine Antwort mit *Benachrichtigen* geht an die Beteiligten der Notiz. Zur Frist erinnert der tägliche Cron-Lauf die zuständige Person einmal; eine neue Frist löst eine neue Erinnerung aus. Wer schreibt, bekommt selbst nichts. Wer den Inhalt inzwischen nicht mehr bearbeiten darf, auch nicht.

Die Mails laufen über die Mail-Warteschlange (Quelle `content_notes`).

## Rechte und Grenzen

- Notizen sieht und schreibt, wer den Inhalt bearbeiten darf: bei Beiträgen alle oder nur die eigenen, bei eigenen Einträgen nach den Rechten des Typs, bei weiteren Sprachen mit `manage_translations`.
- Nur solche Konten lassen sich erwähnen oder zuweisen. Die Suche braucht 2 Zeichen, zeigt höchstens 10 Namen und nie Mailadressen.
- Text, Erwähnungen und *Benachrichtigen* ändert nur, wer die Notiz geschrieben hat, oder ein Admin; dasselbe gilt fürs Löschen. Block, zuständige Person, Frist und Erledigt ändern alle mit Zugang zum Inhalt.
- Höchstens 10 Erwähnungen je Notiz und 30 neue Notizen oder Antworten je Konto in 10 Minuten.
- Der Editor für Beiträge und Seiten steht nur Admins offen. Andere Rollen mit Recht am Inhalt lesen und beantworten Notizen unter *Freigaben und Aufgaben*, wenn sie das Recht `content.review` haben ([REVIEWS.md](REVIEWS.md)); der Verweis in Mitteilung und Mail führt dann dorthin.

## Datenschutz

Notizen stehen in den Tabellen `content_notes` und `content_note_mentions`. Auskunft und Kontolöschung berücksichtigen sie ([../legal/DSGVO.md](../legal/DSGVO.md)). Namen im freien Text erkennt die Löschung nicht: Schreib keine personenbezogenen Angaben hinein, die du später entfernen musst.

## Für Entwickler

| Aufgabe | Ort |
|---|---|
| Dienst | `CMS/core/Services/Content/Notes/ContentNoteService.php` mit `ContentNoteRepository`, `ContentNoteAccess`, `ContentNoteBlocks`, `ContentNoteNotifier` |
| Anbindung an Speichern und Cron | `CMS/core/Services/FeatureHooks/ContentNoteHooks.php` |
| Endpunkt | `CMS/admin/content-notes-api.php` ([../ADMIN-API-AJAX.md](../ADMIN-API-AJAX.md)) |
| Karte | `CMS/admin/views/partials/content-notes.php`, `CMS/assets/js/admin-content-notes.js`, `CMS/assets/css/admin-content-notes.css` |

`tasksFor(int $userId, int $page = 1, int $perPage = 20, bool $withDone = false)` und `mentionsFor(…)` liefern die Aufgaben und Erwähnungen eines Kontos mit `items`, `total`, `page` und `pages`. Enthalten sind nur Inhalte, die das Konto bearbeiten darf und die nicht im Papierkorb liegen. Hooks: `cms_content_note_created` und `cms_content_note_resolved` ([../../core/HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)).

Solange es auf einer Website noch nie eine Notiz gab, fragt das Speichern von Inhalten die Tabelle nicht ab.
