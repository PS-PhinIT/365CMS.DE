# 365CMS: Admin: Eingegangene Dateien

> **Stand:** 2027-01-01 | **Version:** 4.5.3 | **Status:** Stable

Kurzbeschreibung: Einsendungen der Upload-Seite ansehen, herunterladen und in die Medienverwaltung oder die Downloads übernehmen (seit 4.5.2).

**English summary:** Submissions from the upload page arrive under `/admin/upload-inbox` (capability `uploads.inbox`, no admin role needed). Files stay in private storage and are never public. They are downloaded as attachments only; previews are recomputed images. Accepting a file moves it to the media library (`manage_media`) or creates a download draft (`manage_downloads`). A file can be accepted only once, even after two simultaneous clicks or an aborted request. If a plugin scans files, only clean ones can be accepted.

Wer einsenden darf, welche Dateiarten und Grenzen gelten und wie Einladungen funktionieren, steht in [UPLOAD-PAGE.md](UPLOAD-PAGE.md).

## Zugang

Die Seite steht unter *Formulare → Eingegangene Dateien* (Menü „Strukturiert“: *Redaktion*), Adresse `/admin/upload-inbox`. Sie braucht das Recht `uploads.inbox`. Ab Werk haben es nur Admins; weitere Rollen bekommen es unter *Benutzer → Rollen*. Eine Adminrolle ist nicht nötig.

| Aktion | Recht |
|---|---|
| Ansehen, herunterladen, ablehnen, löschen | `uploads.inbox` |
| In die Medienverwaltung übernehmen | zusätzlich `manage_media` |
| Als Download-Entwurf übernehmen | zusätzlich `manage_downloads` |

Das Menü zeigt die Zahl neuer Einsendungen, das Dashboard einen Hinweis. Liegt nichts vor, kostet beides keine Abfrage.

## Einsendungen ansehen

Die Liste zeigt 25 Einsendungen je Seite, die neueste zuerst. Filtern kannst du nach Status, Zugang und Einladung. Die Suche findet Vorgangsnummer, Name, E-Mail und Dateiname.

Eine Einsendung zeigt Absender, Nachricht und je Datei Größe, Art, Prüfsumme und Prüfergebnis. JPG, PNG, GIF und WebP haben eine Vorschau. Das CMS berechnet sie neu und gibt nie die eingesandte Datei aus. Bilder über der Pixelgrenze der Medienverwaltung und Dateien mit einem Fund haben keine.

**Herunterladen** liefert jede Datei nur als Anhang, auch Bilder und PDF. Jeder Abruf steht im Protokoll.

## Übernehmen

Wähle in der Einsendung die Dateien und das Ziel. In der Liste übernimmst du mit der Mehrfachauswahl alle Dateien von bis zu 25 Einsendungen.

- **In die Medienverwaltung:** Der Zielordner ist wählbar. Ist dort „Nach Datum ordnen“ eingeschaltet, kommt der Datumsordner dazu. Es gelten Dateiarten und Größengrenze der Medienverwaltung.
- **Als Download-Entwurf:** Je Datei entsteht ein Download im Status Entwurf. Es gelten Dateiarten und Größengrenze der Downloads.

Aus JPG, PNG und WebP entfernt das CMS vorher Standort, Kameradaten und andere Metadaten, unabhängig von den Einstellungen der Medienverwaltung. Gelingt das bei einer Datei nicht, bleibt sie im Eingang. Videos, GIF und Dokumente behalten ihre Metadaten.

Eine übernommene Datei liegt nicht mehr im Eingang. Sind alle Dateien übernommen, gilt die Einsendung als übernommen. Lehnt das Ziel eine Datei ab, bleibt sie im Eingang, und die Meldung nennt den Grund.

Jede Datei kommt höchstens einmal an. Klicken zwei Personen zugleich, übernimmt eine, die andere sieht das Ergebnis. Bricht der Vorgang ab, findet der nächste Versuch die schon abgelegte Datei und legt sie nicht noch einmal an.

## Ablehnen und löschen

Beides fragt auf einer eigenen Seite nach.

- **Ablehnen** löscht die Dateien im Eingang. Der Eintrag bleibt bis zum Ende der Aufbewahrungsfrist stehen.
- **Löschen** entfernt Eintrag, Nachricht und Dateien.

Schon übernommene Dateien bleiben in beiden Fällen erhalten. Wie lange unbearbeitete Einsendungen bleiben, legst du in den Einstellungen der Upload-Seite fest ([DATA-RETENTION.md](../legal/DATA-RETENTION.md)).

## Prüfung auf Schadsoftware

Das CMS bringt keinen Virenscanner mit. Ein Plugin kann eingehende Dateien über den Filter `cms_public_upload_scan` prüfen ([HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)).

| Prüfergebnis | Mit Plugin | Ohne Plugin |
|---|---|---|
| Sauber | übernehmbar | übernehmbar |
| Nicht geprüft, Prüfung läuft, Prüfung fehlgeschlagen | gesperrt | übernehmbar, die Seite weist auf die fehlende Prüfung hin |
| Schadsoftware gefunden | gesperrt | gesperrt |

**Erneut prüfen** startet die Prüfung einer neuen Einsendung noch einmal, etwa nachdem du das Plugin eingeschaltet hast.

## Aufbau

| Teil | Ort |
|---|---|
| Seite | `CMS/admin/upload-inbox.php`, `CMS/admin/modules/uploads/UploadInboxModule.php`, Views `inbox.php`, `inbox-detail.php` unter `CMS/admin/views/uploads/` |
| Übernehmen, Ausgabe, Zähler | `CMS\Services\PublicUpload\UploadInbox` |
| Einsendungen | `CMS\Services\PublicUpload\UploadRepository`, Tabellen `upload_submissions` und `upload_files` |
| Dateien | `public-uploads/<Vorgang>/` im privaten Speicher |

Beim Übernehmen entsteht neben der Datei eine Arbeitskopie (`.take`) und vor dem Ablegen am Ziel ein Vermerk (`.adopt`). Beide verschwinden danach. Der Zähler liest zuerst die Option `public_uploads_open`; nur bei `1` zählt er in der Datenbank.
