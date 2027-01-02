# 365CMS Projektdokumentation | Admin: Als Benutzer ansehen

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Routen:** `/admin/user-settings#view-as` (Schalter), `/admin/users?action=edit&id=<id>#view-as` (Start), `/admin/view-as-log` (Protokoll), `POST /view-as/end` (Ende) | **Recht:** `users.view_as` und Rolle `admin`

## English (summary)

Since 4.5.4 an administrator can view the website the way one member sees it, for example to follow up on a reported error.

- **Off by default.** Switch it on under *Users → Settings → Als Benutzer ansehen* and mention it in your privacy policy first. The page offers a suggested text.
- **Start:** *Ansehen* in the user list or *Als Benutzer ansehen* in an account. A reason and your own password are required, or a Microsoft sign-in from the last 10 minutes.
- **Read only, 15 minutes.** A bar at the top of every page names the account, shows the time left and ends the view. It works without JavaScript and in any theme.
- **Closed:** the administration, messages, profile, security, notifications, privacy, invoices, the member's files, all forms and every address not known to be safe.
- **Who can be viewed:** active accounts without extra rights. Administrators, editors, authors and moderators cannot be viewed.
- **Log:** `/admin/view-as-log` lists who viewed which account, when, why and which pages. Entries are deleted after 180 days (at least 90). Members find the views of their account in their data export.

## Deutsch

Ein Mitglied meldet einen Fehler, den du mit deinem Konto nicht siehst? Seit 4.5.4 kannst du die Website 15 Minuten lang so ansehen, wie das Mitglied sie sieht. Ändern kannst du dabei nichts.

### Einschalten

Die Funktion ist ab Werk aus. Ergänze zuerst deine [Datenschutzerklärung](#datenschutz). Dann öffnest du *Benutzer → Einstellungen*, setzt unter *Als Benutzer ansehen* den Haken und speicherst. Vorher muss das Datenbank-Update auf 4.5.4 gelaufen sein. Ein- und Ausschalten steht im Audit-Log (`view_as_enabled`, `view_as_disabled`). Ausschalten beendet laufende Ansichten beim nächsten Aufruf. Das Protokoll bleibt lesbar.

### Ansicht starten

1. Öffne in der Benutzerliste *Ansehen* oder im Konto *Als Benutzer ansehen*.
2. Gib einen Grund an, mindestens 10 Zeichen. Er steht im Protokoll und in der Selbstauskunft des Mitglieds.
3. Gib dein Passwort ein. Meldest du dich am Verzeichnisdienst an, ist es dessen Passwort. Hast du dich in den letzten 10 Minuten über Microsoft angemeldet, entfällt das Passwort.

Danach öffnet sich die Startseite mit dem Konto des Mitglieds. Das Mitglied bekommt keine Nachricht und bleibt angemeldet.

Fehlt das Formular, steht dort der Grund:

| Meldung betrifft | Ursache |
|---|---|
| zusätzliche Rechte | Das Konto darf mehr als ein Mitglied, etwa Beiträge schreiben oder ein Forum moderieren. |
| Zustand des Kontos | Das Konto ist inaktiv, gesperrt oder seine E-Mail-Adresse unbestätigt. |
| eigenes Konto | Dein eigenes Konto siehst du ohnehin; der Bereich fehlt dort. |

### Während der Ansicht

Oben auf jeder Seite steht ein Balken mit dem Namen, der Restzeit, der Uhrzeit des Endes und dem Knopf *Ansicht beenden*. Er schiebt die Seite nach unten, statt sie zu verdecken, und ist das erste Ziel der Tabulatortaste.

| Offen | Gesperrt |
|---|---|
| Startseite, Seiten, Beiträge, Archive, Suche, Übersicht und Einzelseiten der Downloads, Glossar, Community | Verwaltung, `update.php`, Schnittstellen, Vorschaulinks |
| Im Mitgliederbereich: Dashboard, Deine Inhalte, Favoriten, Abo | Nachrichten, Profil, Sicherheit, Benachrichtigungen, Datenschutz, Rechnungen, Dateien |
| Kacheln und Seiten von Plugins, die sich als sicher gemeldet haben | alle übrigen Seiten und Kacheln von Plugins |
| | alle Formulare, das Herunterladen von Dateien, die Upload-Seite |

Gesperrte Seiten sagen das und führen zur Startseite oder in den Mitgliederbereich. Der Aufruf zählt weder in der Statistik noch in Zählern von Beiträgen und Downloads. Matomo, Google und Meta laden in der Ansicht nicht.

Die Ansicht endet mit dem Knopf, nach 15 Minuten, beim Abmelden oder wenn du eine andere Ansicht startest. Danach bist du wieder mit deinem Konto unterwegs und siehst einmal eine Meldung dazu.

### Protokoll

`/admin/view-as-log` steht unter *Website-Zustand* (Profil *Strukturiert*: *Berichte*). Die Liste zeigt Beginn, Administrator, Mitglied, Grund, Ende und die Zahl der Aufrufe. Filtern kannst du nach Administrator, Mitglied, Zeitraum, Zustand und danach, ob gesperrte Seiten aufgerufen wurden.

Ein Klick auf den Beginn öffnet die einzelnen Aufrufe. Gespeichert ist nur der Pfad, ohne Angaben hinter dem Fragezeichen. Bei gesperrten und unbekannten Adressen steht nur der Anfang, weil dahinter ein Zugangsschlüssel stehen kann. Ändern oder löschen lässt sich hier nichts.

### Datenschutz

Mit der Funktion siehst du personenbezogene Daten eines Mitglieds. Prüfe deshalb vor dem Einschalten:

- **Datenschutzerklärung:** Nenne die Funktion, ihren Zweck und die Löschfrist. Ein Textvorschlag steht neben dem Schalter. Er ersetzt keine rechtliche Prüfung.
- **Rechtsgrundlage und Zweck:** Üblich ist das berechtigte Interesse an der Fehlersuche (Art. 6 Abs. 1 lit. f DSGVO). Sieh dir nur Konten an, zu denen es einen Anlass gibt, am besten eine Meldung des Mitglieds.
- **Verzeichnis der Verarbeitungstätigkeiten:** Nimm das Protokoll dort auf. Arbeiten bei dir Angestellte mit der Verwaltung, betrifft es auch deren Daten.
- **Löschfrist:** 180 Tage, einstellbar unter *Sicherheits-Audit → Aufbewahrung*, mindestens 90 Tage ([DATA-RETENTION.md](../legal/DATA-RETENTION.md)).
- **Auskunft:** Mitglieder finden Zeit, Grund und aufgerufene Seiten der Ansichten ihres Kontos in der [Selbstauskunft](../legal/DSGVO.md), aber nicht den Namen des Administrators.
- **Löschung:** Wird ein Konto endgültig gelöscht, bleibt der Eintrag bis zur Löschfrist ohne Bezug zum Mitglied stehen ([DELETION-REQUESTS.md](../legal/DELETION-REQUESTS.md)).

### Grenzen

- Plugins laufen mit allen Rechten von PHP. Öffnet ein Plugin eine eigene Datenbankverbindung oder schreibt es eigene Dateien, hält die Sperre das nicht auf.
- Lässt ein Theme seinen festen Kopf am oberen Rand kleben, ohne Platz dafür zu lassen, liegt der Balken zuerst darüber. Nach dem Scrollen ist der Kopf frei.
- Seitenteile, die ein Skript einzeln nachlädt, bekommen keinen eigenen Balken.

### Für Entwickler

| Datei | Aufgabe |
|---|---|
| `CMS/core/Services/ViewAs/ViewAsService.php` | Start, Prüfung jeder Anfrage, Ende |
| `CMS/core/Services/ViewAs/ViewAsPolicy.php` | Positivlisten für Konten und Wege |
| `CMS/core/Services/ViewAs/ViewAsBar.php` | Balken und Meldung nach dem Ende |
| `CMS/core/Services/ViewAs/ViewAsPage.php` | Texte und Seiten für gesperrte Aufrufe |
| `CMS/core/Services/ViewAs/ViewAsLog.php` | Protokoll |
| `CMS/admin/modules/users/ViewAsLogModule.php` | Protokollseite |

Plugins öffnen lesende Seiten über `cms_view_as_safe_routes` und Kacheln mit `view_as_safe` ([HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)). Der Balken braucht kein Zutun des Themes: Er kommt direkt hinter `<body>` in jede HTML-Seite.

### Verwandte Dokumente

[USERS.md](USERS.md) · [RBAC.md](RBAC.md) · [AUTH-SETTINGS.md](AUTH-SETTINGS.md) · [SECURITY.md](../../core/SECURITY.md)
