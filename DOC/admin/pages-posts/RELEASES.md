# Release-Pakete

Kurzbeschreibung: mehrere Inhalte zum selben Zeitpunkt veröffentlichen oder zurückziehen, sofort oder zu einem Termin, und das Ganze 30 Tage lang zurücknehmen (seit 4.5.1).

**English summary:** A release bundles posts, pages, custom entries, translations and working copies and publishes them in one database transaction. If one item fails, nothing is published. While an item belongs to an open release it cannot be published on its own. Managing releases needs the capability `content.releases`; the right on each item applies as well. A release can be scheduled: the next free cron run after that time publishes it with the permissions of the account that set the schedule. A published release can be taken back as a whole for 30 days.

## Zugang

Die Seite steht unter *Inhalte → Release-Pakete* (Menü „Strukturiert“: *Redaktion*), Adresse `/admin/content-releases`. Sie braucht das Recht `content.releases`. Admins und Redakteure haben es ab Werk; weitere Rollen bekommen es unter *Benutzer → Rollen*. Eine Adminrolle ist nicht nötig.

Das Recht am einzelnen Inhalt gilt zusätzlich: Aufnehmen kann ein Konto nur, was es bearbeiten darf, und veröffentlichen nur, was es auch einzeln veröffentlichen dürfte. Wer Pakete verwaltet, sieht die Titel aller Inhalte eines Pakets.

Mit Bereichsregeln oder dem Recht `content.editors` zeigt die Seite nur Inhalte, die das Konto ansehen darf. Enthält ein Paket weitere, sagt sie das ohne Titel, Nummer und Anzahl. Umbenennen, planen, veröffentlichen, zurücknehmen und löschen kann ein solches Paket nur, wer alle Inhalte sieht; eigene Inhalte lassen sich herausnehmen.

## Paket anlegen und füllen

1. Lege unter *Release-Pakete* ein Paket mit Namen an.
2. Nimm Inhalte auf. Im Editor für Beiträge, Seiten, eigene Einträge und Übersetzungen führt der Verweis **In ein Release-Paket aufnehmen** zur Auswahl, in den Listen für Beiträge, Seiten und Einträge die gleichnamige Aktion für mehrere. Verweis und Aktion erscheinen, sobald es auf der Website ein Paket gab.
3. Wähle **Veröffentlichen** oder **Zurückziehen** und das Paket.

| Aktion | Entwurf oder eingereichter Inhalt | Veröffentlichter Inhalt |
|---|---|---|
| Veröffentlichen | wird öffentlich | die Arbeitsfassung wird übernommen; ohne Arbeitsfassung gibt es nichts zu tun |
| Zurückziehen | gibt es nichts zu tun | wird wieder zum Entwurf; eine Arbeitsfassung bleibt erhalten |

Ein Paket fasst 100 Inhalte. Ein Inhalt gehört höchstens zu einem offenen Paket. Deutsch und Englisch gehören zusammen, jede weitere Sprache ist ein eigener Inhalt.

Solange das Paket ein Entwurf ist, lassen sich Inhalte herausnehmen. Bei einem geplanten hebst du vorher den Termin auf. Gelöscht wird nur das Paket, die Inhalte bleiben unverändert. Ein veröffentlichtes Paket bleibt als Nachweis stehen.

## Einzeln veröffentlichen ist gesperrt

Ein Inhalt in einem offenen Paket lässt sich weiter bearbeiten und als Entwurf speichern. Einzeln veröffentlichen lässt er sich nicht: Editor, Freigabe, Sammelaktion, Redaktionskalender, Übersetzungseditor und Inhaltsimport lehnen ab und nennen das Paket. Nach dem Herausnehmen, Löschen oder einem Fehlschlag ist er wieder frei.

Mit Freigabestufen bleibt ein freigegebener Inhalt in einem Paket auf „zur Prüfung“, bis das Paket erscheint ([REVIEW.md](REVIEW.md)).

## Prüfung

Die Seite eines Pakets prüft bei jedem Aufruf und ändert dabei nichts. Der Knopf **Jetzt veröffentlichen** erscheint erst, wenn nichts mehr im Weg steht. Direkt vor dem Schreiben läuft die Prüfung noch einmal.

Diese Gründe verhindern die Veröffentlichung des ganzen Pakets:

| Grund | Abhilfe |
|---|---|
| Inhalt gelöscht oder im Papierkorb | herausnehmen oder wiederherstellen |
| nichts zu veröffentlichen oder zurückzuziehen | herausnehmen |
| Recht fehlt dem Konto, das veröffentlicht | ein anderes Konto veröffentlicht |
| Freigabe fehlt oder gilt für einen älteren Stand | Freigabe einholen |
| Pflichtangaben, Checkliste, Ablaufdatum | im Editor ergänzen |
| Adresse doppelt (auch in einer anderen Sprache), noch vom anderen Inhalt belegt oder mit Weiterleitung | Adresse ändern oder Weiterleitung entfernen |
| eigener Termin nach dem Erscheinen des Pakets | Termin entfernen |
| veröffentlichter Stand und Arbeitsfassung ändern dasselbe Feld | im Editor abgleichen |
| eine beteiligte Tabelle verwendet nicht InnoDB | Tabelle umstellen |
| ein Plugin hat Einwände | siehe Meldung |

Drei Hinweise sperren nicht: Jemand bearbeitet den Inhalt gerade, ein interner Link führt nach dem Erscheinen ins Leere, oder der Inhalt hat sich seit der Planung geändert. Den letzten solltest du ernst nehmen: Zum Termin sperrt er ([Zeitplan](#zeitplan)). Der letzte sperrt nur den Lauf zum Termin (siehe [Zeitplan](#zeitplan)).

## Veröffentlichen

- Alle Änderungen laufen in einer Transaktion. Scheitert eine, bleibt alles, wie es war.
- Alle Inhalte bekommen denselben Zeitpunkt als Änderungsdatum. Entwürfe und eingereichte Inhalte bekommen ihn auch als Veröffentlichungsdatum. Schon veröffentlichte Inhalte behalten ihr Datum.
- Veröffentlicht wird der Stand, den die Seite gezeigt hat. Hat sich das Paket oder einer seiner Inhalte inzwischen geändert, zeigt sie zuerst den neuen.
- Danach folgen Verlauf, Suche, Benachrichtigungen, Webhooks und Cache für jeden Inhalt. Bricht der Server dabei ab, holt der stündliche Cron den Rest nach. Was schon erledigt ist, läuft nicht noch einmal.

| Zustand | Bedeutung |
|---|---|
| Entwurf | lässt sich ändern, planen und veröffentlichen |
| Geplant | erscheint zum Termin; die Auswahl ist gesperrt |
| Veröffentlicht | erschienen; 30 Tage lang lässt es sich zurücknehmen |
| Zurückgenommen | die Inhalte stehen öffentlich wie vor dem Paket |
| Fehlgeschlagen | nichts ist erschienen, der Grund steht dabei; **Wieder öffnen** macht das Paket zum Entwurf |

Trennt die Datenbank während des Schreibens die Verbindung, bleibt das Paket ein Entwurf. Nach drei abgebrochenen Läufen gilt es als fehlgeschlagen. Ein Inhalt, an dem gerade gespeichert wird, zählt nicht als Lauf: Versuche es kurz darauf erneut.

## Zeitplan

Ist die Prüfung bestanden, trägst du unter **Zeitplan** Datum und Uhrzeit ein. Es gilt die Zeitzone der Website; die Seite nennt sie. Geprüft wird mit dem Stand, den das Paket zu diesem Zeitpunkt hätte: Läuft ein Inhalt vorher ab, lässt sich das Paket nicht planen. Eine Uhrzeit, die es am Tag der Umstellung auf Sommerzeit nicht gibt, lehnt die Seite ab. Wechselt die Website die Zeitzone, bleibt der Zeitpunkt derselbe.

- **Termin ändern** setzt einen neuen Zeitpunkt. **Termin aufheben** macht das Paket wieder zum Entwurf.
- An den Inhalten selbst darfst du weiterarbeiten. Danach muss das Paket neu geplant werden: Zum Termin erscheint nur der Stand, der beim Planen geprüft wurde. Ist ein Inhalt seitdem geändert, erscheint nichts aus dem Paket. Der Editor und die Prüfung weisen darauf hin; **Termin ändern** mit demselben Zeitpunkt übernimmt den neuen Stand.
- Als Änderung zählen die deutschen und englischen Texte, Kategorien, Schlagwörter, SEO-Angaben, Ablaufdatum und eigene Felder, mit eingeschalteter Freigabepflicht auch der Text eingebundener Blockvorlagen. Ohne sie wirken Vorlagen überall sofort. Weitere Sprachfassungen zählen, wenn sie selbst im Paket stehen. Prüftermin, Autor und Aufrufzahlen zählen nicht.
- **Jetzt veröffentlichen** geht auch vor dem Termin.

Das Paket erscheint beim nächsten freien Cron-Lauf nach dem Zeitpunkt. Es hängt an der Mail-Warteschlange (üblich: alle paar Minuten) und an den stündlichen Aufgaben. Ein Lauf veröffentlicht höchstens ein Paket, das älteste zuerst. Läuft gerade ein anderer langer Cron-Lauf, erscheint es im nächsten.

Zum Termin gelten die Rechte des Kontos, das ihn zuletzt gesetzt hat, und zwar die von diesem Moment. Ist das Konto gesperrt, gelöscht oder fehlt ihm inzwischen ein Recht, erscheint nichts.

| Was passiert | Folge |
|---|---|
| An einem Inhalt wird gerade gespeichert | nächster Lauf, zählt nicht |
| Ein Inhalt wurde nach der Planung geändert, die Prüfung findet einen anderen Grund, oder dem Konto fehlt ein Recht | sofort fehlgeschlagen |
| Technischer Fehler oder Abbruch | nächster Lauf; nach drei Versuchen fehlgeschlagen |

Schlägt ein geplantes Paket fehl, löst es den Alarm `content.release_failed:<Nummer>` aus ([../system-settings/MONITORING.md](../system-settings/MONITORING.md)). Er nennt Name, Nummer und Verweis; die Gründe stehen am Paket. **Wieder öffnen** oder Löschen beendet ihn. Denselben Alarm gibt es, wenn die Folgeaktionen eines erschienenen Pakets fünfmal gescheitert sind. Dann steht am Paket der Knopf **Erneut versuchen**.

Der [Redaktionskalender](EDITORIAL-CALENDAR.md) zeigt geplante Pakete allen, die Pakete verwalten dürfen.

## Rücknahme

Ein veröffentlichtes Paket lässt sich 30 Tage lang zurücknehmen, immer nur als Ganzes und ebenfalls in einer Transaktion.

| Mit dem Paket | Nach der Rücknahme |
|---|---|
| neu erschienen | wieder ein Entwurf; eine Freigabe beginnt von vorn |
| Arbeitsfassung übernommen | der Text von vorher ist öffentlich, der zurückgenommene liegt als Arbeitsfassung bereit |
| zurückgezogen | wieder öffentlich, mit dem alten Veröffentlichungsdatum |

Die Rücknahme braucht `content.releases` und das Recht, jeden der Inhalte zu veröffentlichen. Sie ist gesperrt, wenn einer davon

- seit dem Paket geändert, gelöscht oder in den Papierkorb gelegt wurde,
- schon eine neue Arbeitsfassung hat,
- zu einem anderen offenen Paket gehört,
- in der früheren Form nicht mehr gespeichert werden kann, etwa weil seine Adresse vergeben ist.

Der Grund steht beim Inhalt. Keine Änderung sind die Umwandlung von Bildern nach WebP, ein anderer oder gelöschter Autor und eine neue Zeitzone. Ein neuer Autor bleibt eingetragen. Was Leser in der Zwischenzeit gesehen haben und verschickte Benachrichtigungen lassen sich nicht zurückholen.

Nach 30 Tagen löscht die Datenaufbewahrung den früheren Stand ([../legal/DATA-RETENTION.md](../legal/DATA-RETENTION.md)).

## Für Entwickler

| Aufgabe | Ort |
|---|---|
| Seite | `CMS/admin/content-releases.php`, `CMS/admin/modules/content/ContentReleasesModule.php`, Views `releases.php`, `release.php`, `release-add.php` unter `CMS/admin/views/content/` |
| Hinweis und Verweis im Editor | `CMS/admin/views/partials/content-release-hint.php` |
| Dienst | `CMS\Services\Content\Releases\ReleaseService`: anlegen, aufnehmen, prüfen, veröffentlichen, `schedule()`, `unschedule()`, `revert()`; `refusal()` und `saveRefusal()` sperren einzelnes Veröffentlichen |
| Prüfung | `ReleasePreflight::check()` und `revert()`, Gründe als Konstanten |
| Ausführung | `ReleaseRunner::run()`, `runDue()` für fällige Pakete, `revert()`, `catchUp()` für offene Folgeaktionen |
| Alarme | `ReleaseAlerts` |
| Inhalte | `ReleasableContent` mit `ReleasableEntity` und `ReleasableTranslation` |
| Cron | `CMS/core/Services/FeatureHooks/ContentReleaseHooks.php` |

Parameter der Seite: `id` für ein Paket, `add=typ:nummer[:sprache],…` für die Auswahl, `status` und `page` für die Liste. Aktionen gehen als `POST` mit `action` (`create`, `rename`, `add`, `remove`, `publish`, `schedule`, `unschedule`, `revert`, `retry`, `reopen`, `delete`), CSRF-Aktion `admin_content_releases`.

Ein Plugin verhindert ein Paket über den Filter `cms_release_preflight`; er kann Gründe ergänzen, aber keine entfernen. `cms_release_scheduled`, `cms_release_published`, `cms_release_reverted` und `cms_release_failed` melden den Ablauf ([../../core/HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)). Die Hooks der einzelnen Inhalte laufen wie beim einzelnen Veröffentlichen. Der Webhook `content.published` trägt dabei das Feld `operation` ([../system-settings/WEBHOOKS.md](../system-settings/WEBHOOKS.md)).

Solange es auf einer Website noch kein Paket gab, fragen Editoren, Listen und das Speichern die Tabellen nicht ab.
