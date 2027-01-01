# Freigaben und Aufgaben

Kurzbeschreibung: eine Seite für alles, was auf dich wartet: eingereichte Inhalte, eigene Einreichungen, Aufgaben und Erwähnungen (seit 4.5.1).

**English summary:** */admin/content-reviews* lists submitted content, your own submissions, tasks and mentions. Each item opens with its differences, a preview, the history and the notes, so that reviewers without the admin role can approve, return and reply without opening an editor.

## Zugang

Die Seite steht unter *Inhalte → Freigaben und Aufgaben* (Menü „Strukturiert“: *Redaktion*) und braucht das Recht `content.review`. Admins und Redakteure haben es ab Werk; weitere Rollen bekommen es unter *Benutzer → Rollen*. Eine Adminrolle ist nicht nötig.

Zu sehen sind nur Inhalte, die das Konto bearbeiten darf: Beiträge mit `edit_all_posts` oder den eigenen, Seiten mit `manage_pages`, eigene Einträge nach den Rechten des Typs, weitere Sprachen mit `manage_translations`. Geprüft wird bei jedem Aufruf. Ohne Recht erscheint kein Titel. Ansehen ändert nichts am Inhalt.

Die Editoren für Beiträge, Seiten und Übersetzungen bleiben Admins vorbehalten. Wer hier prüft, kann den Text nicht ändern.

## Listen

| Reiter | Inhalt |
|---|---|
| Zu prüfen | eingereichte Inhalte, über die du jetzt entscheiden darfst; mit Freigabestufen nur die deiner Stufe |
| Von mir eingereicht | deine Einreichungen mit ihrem Stand |
| Meine Aufgaben | offene Notizen, für die du zuständig bist, mit Frist |
| Erwähnungen | offene Notizen, die dich erwähnen |

Jede Seite zeigt 25 Einträge. Erledigte Notizen blendest du mit **Erledigte mit anzeigen** ein.

## Ein Inhalt

1. Bei einer Änderung an einem veröffentlichten Inhalt stehen oben die Unterschiede zur veröffentlichten Fassung.
2. Die Vorschau zeigt den Inhalt im Theme der Website, je Sprache einmal. Links, Formulare und Skripte sind darin abgeschaltet. *Alle Angaben als Text* listet jedes Feld auf.
3. Unter **Entscheidung** gibst du frei oder gibst zurück. Zum Zurückgeben gehört ein Kommentar. Mit Freigabestufen stehen hier auch der Fortschritt und für Admins die Notfallfreigabe ([REVIEW.md](REVIEW.md)).
4. **Verlauf** zeigt alle Schritte mit Kommentar.
5. Unter **Notizen** liest und beantwortest du Notizen wie im Editor ([NOTES.md](NOTES.md)).

Freigegeben wird nur der Stand, den die Seite gezeigt hat. Hat sich der Inhalt inzwischen geändert, zeigt sie den neuen Stand, und dein Kommentar bleibt im Feld.

Hat sich auch die veröffentlichte Fassung geändert und betreffen beide dieselben Felder, kannst du hier nur zurückgeben. Abgeglichen wird im Editor.

## Mitteilungen, Menü und Dashboard

- Mitteilungen und Mails zu Freigaben und Notizen führen Konten ohne Adminrolle auf diese Seite, Admins in den Editor. Bei eigenen Einträgen führen sie alle in den Editor, weil ihn auch andere Rollen öffnen.
- Die Zahl am Menüpunkt nennt wartende Inhalte und offene Aufgaben zusammen. Sie erscheint erst, wenn Freigabestufen eingerichtet sind oder es schon eine Notiz gab. Davor zählen nur *Beiträge* und *Seiten* wie bisher, und es läuft keine zusätzliche Abfrage.
- Das Dashboard nennt unter *Ausstehende Prüfungen* die Gesamtzahl und zeigt bis zu fünf eigene Aufgaben.

## Für Entwickler

| Aufgabe | Ort |
|---|---|
| Seite | `CMS/admin/content-reviews.php`, `CMS/admin/modules/content/ContentReviewsModule.php` |
| Ansichten | `CMS/admin/views/content/reviews.php` (Listen), `review.php` (ein Inhalt), `CMS/assets/css/admin-content-reviews.css` |
| Dienst | `CMS\Services\Content\Approval\ContentReviews`: `url()`, `urlFor()` (Adresse je Rolle), `find()`, `describe()`, `waiting()`, `previewRow()` |
| Listen der Freigaben | `CMS\Services\Content\Approval\ApprovalInbox` |
| Vorschau | `GET /preview/review?type=…&id=…`, weitere Sprachen mit Präfix (`/en/preview/review`); nur angemeldet und mit Recht, sonst 404 |
| Entscheidung an einer Arbeitsfassung ohne Editorformular | `CMS\Services\Content\Drafts\DraftEditor::decide()` |

Parameter der Seite: `tab` (`review`, `submitted`, `tasks`, `mentions`), `page`, `done=1`; für einen Inhalt `type`, `id` und bei weiteren Sprachen `locale`. Eine Entscheidung ist `POST` mit `decision` (`approve`, `return`, `publish`, `emergency`), CSRF-Aktion `admin_content_reviews`.
