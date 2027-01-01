# 365CMS: Admin: Downloads aus GitHub

> **Stand:** 2027-01-01 | **Version:** 4.5.3 | **Status:** Stable

## English (summary)

Since 4.5.3 a download category can be connected to a public repository on GitHub (*Media → Downloads → GitHub*, `/admin/downloads?tab=connections`, capability `manage_downloads`). A **collection** turns folders and files into one download each, **one project** turns the whole repository into one download, with its releases if you like. Files stay on GitHub, the download links to them.

- Select up to 200 folders and files, check the preview, then create them as drafts or published. If an entry already has the same link, connect to it, skip it or create a second one.
- *Sync now* updates texts, versions and releases and reports new and missing targets. Automatic sync (daily or weekly) is off until you confirm the warning: anyone with write access to the repository can then make entries appear on your website.
- Fields you changed are marked *Changed by you* and stay. *Use GitHub again* gives a field back. If you and the sync changed the same field, the editor shows both versions.
- Image suggestions are loaded through your server. Only images you select are copied, never SVG.
- An access key is optional. Use one without any permissions. It is stored encrypted and never shown.
- Public does not mean free to use: check the license. Mention GitHub in your privacy policy.

## Deutsch

### Verbinden

1. Unter **Medien → Downloads → Kategorien** bei der Kategorie auf **Mit GitHub verbinden** klicken, oder im Reiter **GitHub** neu anlegen.
2. Die Adresse aus dem Browser eintragen: ein Repository, ein Ordner oder eine Datei. Das Repository muss öffentlich sein.
3. Die Art wählen:
   - **Sammlung:** Jeder Ordner und jede gewählte Datei wird ein eigener Download.
   - **Ein Projekt:** Das ganze Repository wird ein Download, auf Wunsch mit allen Releases als Versionen.

Dieselbe Adresse lässt sich je Kategorie nur einmal verbinden.

### Auswählen und anlegen

Die Auswahl zeigt einen Ordner nach dem anderen. Suche und Filter nach Endung gelten für den geöffneten Ordner, die Suche auch für alles darunter. Haken bleiben beim Wechsel des Ordners erhalten, höchstens 200 auf einmal. Nicht wählbar sind symbolische Links, Submodule, Adressen mit mehr als 500 Zeichen und alles, solange `github.com` in den erlaubten Zieldomains der Download-Einstellungen fehlt. Der Grund steht jeweils dabei.

Die Vorschau zeigt Titel, Kurzname, Zugriff, Version und Link. Gibt es schon einen Eintrag mit demselben Ziel, stehen **Mit vorhandenem Eintrag verbinden**, **Überspringen** und **Trotzdem anlegen** zur Wahl. Gleicht eine andere Verbindung den Eintrag schon ab, entfällt das Verbinden. Angelegt wird in Etappen, als Entwurf oder gleich veröffentlicht. Ohne JavaScript geht es mit **Weiter** zur nächsten Etappe.

### Abgleichen

**Jetzt abgleichen** prüft Branch, Ordner und Releases und zeigt danach einen Bericht. Die Verbindung nennt, wann zuletzt geprüft wurde.

| Einstellung | Wirkung |
|---|---|
| Neue Ordner und Dateien | Nur melden (Vorgabe), als Entwurf anlegen oder veröffentlichen. Je Abgleich entstehen höchstens 20 Einträge, der Rest kommt in den nächsten Läufen dran. |
| Änderungen an veröffentlichten Einträgen | Übernehmen oder nur melden. Gemeldete Änderungen bleiben offen, bis du sie mit **Übernehmen** annimmst. |
| Dateiendungen im Abgleich | Neue Dateien werden nur mit diesen Endungen gemeldet. Leer heißt: nur Ordner. |
| Automatischer Abgleich | Aus (Vorgabe), täglich oder wöchentlich über den stündlichen Cron. |

Vor dem automatischen Abgleich und vor **Veröffentlichen** verlangt die Verwaltung eine Bestätigung: Jeder mit Schreibrecht in diesem Repository kann dann ohne Prüfung Einträge, Texte und Releases auf deiner Website erscheinen lassen. Für Repositorys anderer ist „nur melden“ die sichere Wahl. Ist das Konto, das bestätigt hat, nicht mehr aktiv oder fehlt ihm `manage_downloads`, entstehen nur noch Entwürfe.

Fehlen viele Einträge auf einmal, ein Branch oder ein Ordner, ändert der Abgleich nichts und fragt nach. **Jetzt archivieren** nimmt fehlende Einträge von der Website, ohne sie zu löschen. **Behalten und nicht mehr abgleichen** lässt sie stehen.

Für mehrere Einträge gibt es Sammelaktionen: auswählen und anlegen, **Nicht mehr melden**, **Wieder anbieten**, **Jetzt archivieren**, **Wieder veröffentlichen**, Abgleich beenden oder fortsetzen. Endgültig gelöschte Downloads stehen als **Von dir entfernt** in der Liste und entstehen nicht von selbst neu.

### Im Editor

- Oben steht, woher der Download stammt, wann zuletzt geprüft wurde und ob er noch abgeglichen wird.
- Felder, die du geändert hast, tragen **Von dir geändert**. Der Abgleich lässt sie stehen, bis du **Wieder von GitHub übernehmen** wählst. Es wirkt ab dem nächsten Abgleich.
- Ändert der Abgleich etwas, während der Editor offen ist, gehen deine übrigen Eingaben nicht verloren. Habt ihr dasselbe Feld geändert, zeigt der Editor beide Fassungen, und du entscheidest. Bis dahin ist nichts gespeichert.

### Bildvorschläge

Im Abschnitt **Bilder** lädt **Vorschläge laden** Bilder aus der README und dem Ordner. Die Vorschau berechnet dein Server neu, dein Browser ruft GitHub dafür nicht auf. Kopiert wird nur, was du als Download-Bild oder Screenshot auswählst. SVG, falsche Prüfsummen und Dateien mit anderem Inhalt werden abgelehnt. Dafür braucht das Konto zusätzlich `media.upload`.

### Löschen

- **Verbindung löschen:** Die Downloads bleiben und werden nicht mehr abgeglichen. Eine neue Verbindung zum selben Repository kann sie wieder übernehmen: in der Auswahl ankreuzen und in der Vorschau **Mit vorhandenem Eintrag verbinden** wählen.
- **Kategorie löschen:** Die Rückfrage nennt die Zahl der Verbindungen. Sie halten an, bis du ihnen eine andere Kategorie gibst.

### Zugangsschlüssel

Ohne Schlüssel erlaubt GitHub 60 Abfragen je Stunde und Serveradresse, mit Schlüssel 5 000. Nimm einen Schlüssel **ohne jede Berechtigung**: Öffentliche Repositorys lassen sich damit lesen, und geht er verloren, kann niemand etwas ändern. Das CMS speichert ihn verschlüsselt, sendet ihn nur an `api.github.com` und zeigt ihn nie wieder an. Lässt er sich nach einem Wechsel des Verschlüsselungsschlüssels nicht lesen, ruht der Abgleich, bis du ihn neu einträgst oder entfernst.

### Lizenz

Öffentlich heißt nicht frei nutzbar. Prüfe die Lizenz, bevor du Texte oder Bilder übernimmst. Erkennt GitHub keine Lizenz, weist die Verwaltung darauf hin, und der Kurztext bleibt leer.

### Datenschutz

- Abfragen an GitHub stellt nur dein Server. Übermittelt werden die Adresse des Repositorys, ein allgemeiner Programmname und der Schlüssel, falls hinterlegt. Der Name deiner Website gehört nicht dazu.
- Namen und E-Mail-Adressen aus Commits werden nicht gespeichert.
- Besucher erreichen GitHub erst mit dem Klick auf einen Download. Nenne GitHub als Empfänger in deiner Datenschutzerklärung.
- Die Dateien bleiben bei GitHub öffentlich, auch wenn der Download hier nur für Mitglieder sichtbar ist.
- Berichte der Abgleiche werden nach 90 Tagen gelöscht. Die Dauer steht in den Download-Einstellungen, 0 heißt unbegrenzt.

### Für Entwickler

| Baustein | Aufgabe |
|---|---|
| `CMS/admin/modules/downloads/DownloadSourcesModule.php` | Daten und Aktionen des Reiters, Herkunft im Editor |
| `CMS/admin/views/downloads/connections/` | Ansichten der Verbindungen |
| `CMS/admin/views/downloads/edit-source.php` | Herkunft, Vergleich und Bildvorschläge im Editor |
| `CMS\Services\Downloads\Github\ImageSuggestions` | Bildvorschläge, Vorschau und Übernahme |
| `POST /admin/downloads?source_job=1` | Nächste Etappe beim Anlegen (JSON) |

Die Dienste beschreibt [SERVICES.md](../../core/SERVICES.md), die Hooks [HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md).
