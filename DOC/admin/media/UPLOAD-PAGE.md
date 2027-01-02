# 365CMS: Admin: Upload-Seite

> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Status:** Stable

Kurzbeschreibung: Besucher senden Dateien über `/upload` und `/en/upload`; Zugänge, Einladungen, Grenzen und Texte einstellen (seit 4.5.2).

**English summary:** The upload page (`/upload`, `/en/upload`) is off by default and then answers 404. Turn it on under `/admin/upload-page` (capability `uploads.settings`). Access is possible with an account, a password, an invitation link or for everyone (always with a CAPTCHA and smaller limits). Invitations need `uploads.invite`. Files never get a public address; they arrive in the [inbox](UPLOAD-INBOX.md). The page works without JavaScript; with it, uploads show progress and can be cancelled and resumed.

Was mit den Dateien nach dem Hochladen geschieht, steht in [UPLOAD-INBOX.md](UPLOAD-INBOX.md).

## Einschalten

Die Einstellungen stehen unter *Formulare → Upload-Seite* (Menü „Strukturiert“: *Medien*), Adresse `/admin/upload-page`. Nach der Installation und nach einem Update ist die Seite aus.

1. Wähle mindestens einen Zugang.
2. Prüfe Dateiarten und Grenzen.
3. Schalte die Seite ein und speichere.

Belegt schon etwas die Adresse `/upload` oder `/en/upload`, nennt die Seite es und lässt sich nicht einschalten. Geprüft werden Seiten, Beiträge, Hub-Sites, Weiterleitungen, die Startseite und Plugins. Entsteht der Konflikt später, warnt die Verwaltung; die Upload-Seite bleibt an.

Solange die Seite aus ist, funktioniert eine eigene Seite unter `/upload` wie bisher.

## Rechte

| Aktion | Recht |
|---|---|
| Einstellungen ändern | `uploads.settings` |
| Einladungen anlegen, erneut senden, widerrufen | `uploads.invite` |
| Eingang öffnen | `uploads.inbox` |

Ab Werk haben nur Admins diese Rechte. Eine Adminrolle ist nicht nötig. Wer nur `uploads.invite` hat, sieht bei einer Einladung Vorgangsnummer und Status der Einsendungen, aber keine Absender.

## Zugänge

Mehrere Zugänge können zugleich an sein. Es genügt, wenn einer passt. Gilt eine Einladung, zählt die Einsendung zu ihr.

| Zugang | Wer hochladen darf |
|---|---|
| Mit Konto | angemeldete Konten, auf Wunsch nur bestimmte Rollen |
| Mit Passwort | wer das gemeinsame Passwort kennt (mindestens 8 Zeichen). Ein neues Passwort beendet alle bisherigen Zugänge damit |
| Mit Einladung | wer einen gültigen Einladungslink geöffnet hat |
| Offen für alle | jeder, immer mit CAPTCHA und mit eigenen, kleineren Grenzen. Das Einschalten verlangt eine ausdrückliche Bestätigung |

Ohne verfügbares CAPTCHA lässt sich „Offen für alle“ nicht einschalten. Das CMS bringt eines mit; es braucht funktionierende PHP-Sitzungen.

## Einladungen

Eine Einladung hat eine interne Bezeichnung, eine Laufzeit und eine Zahl von Einsendungen, auf Wunsch auch eigene Grenzen. Mit E-Mail-Adresse geht der Link sofort hinaus, auf Deutsch oder Englisch. Ohne Adresse gibst du ihn selbst weiter.

- Den Link zeigt die Verwaltung nur einmal. In der Datenbank steht nur sein Hash.
- **Erneut senden** legt einen neuen Link an. Der alte gilt danach nicht mehr.
- **Einladung widerrufen** wirkt sofort und bricht laufende Uploads ab. Angekommene Einsendungen bleiben.

Die E-Mail geht direkt an den Mailserver und nicht in die Warteschlange, weil der Link dort im Klartext stünde. Scheitert der Versand, steht das in der Meldung, und der Link gilt trotzdem.

Öffnet jemand den Link, merkt sich das CMS den Zugang in der Sitzung und leitet auf die Adresse ohne Link um. In Protokollen und Statistik des CMS erscheint er nicht. Der Webserver schreibt jede aufgerufene Adresse in sein eigenes Zugriffsprotokoll, auch diese. Der Link muss die Adresse enthalten, unter der die Website antwortet: Leitet der Server erst von einer anderen Domain um, kann er verloren gehen.

## Dateiarten und Grenzen

Ganze Gruppen sind schaltbar, einzelne Endungen abwählbar. Weitere Endungen trägst du mit Komma getrennt ein. Programme, Skripte, HTML, SVG, XML, Serverdateien wie `.htaccess` und Office-Dateien mit Makros sind immer gesperrt; die Seite nennt den Grund. Der Inhalt muss zur Endung passen.

Besucher sehen die erlaubten Endungen und Grenzen im Formular. Ohne JavaScript geht alles in einer Anfrage; dann gelten zusätzlich `upload_max_filesize`, `post_max_size` und `max_file_uploads` des Servers, und das Formular nennt die kleineren Werte.

Ist der Speicher für den Eingang voll, nimmt die Seite nichts mehr an. Nicht bearbeitete Einsendungen löscht das CMS nach der eingestellten Zeit ([DATA-RETENTION.md](../legal/DATA-RETENTION.md)).

## Formular

Name, E-Mail-Adresse und Nachricht sind je Feld aus, freiwillig oder Pflicht. Die Einwilligung lässt sich verlangen. Überschrift, Einleitung, Dank, Hinweis zum Datenschutz und Text der Einwilligung gibt es auf Deutsch und Englisch. HTML erscheint als Text.

Mit JavaScript lassen sich Dateien hineinziehen. Jede Datei zeigt ihren Fortschritt. Reißt die Verbindung ab, versucht es der Browser von selbst wieder; danach geht es mit „Fortsetzen“ an derselben Stelle weiter, 24 Stunden lang auch nach dem Neuladen im selben Tab. Dafür muss der Besucher die unterbrochene Datei noch einmal wählen.

Nach dem Hochladen steht eine Vorgangsnummer auf der Seite, nie eine Adresse der Datei.

## Meldung bei neuen Einsendungen

Gewählte Konten bekommen eine Mitteilung in der Verwaltung und eine E-Mail, höchstens einmal je Viertelstunde und für alle inzwischen eingegangenen Einsendungen zusammen. Sie nennt nur Zahlen. Aufgeschobene Meldungen verschickt der Cron. Wählbar sind aktive Konten mit dem Recht `uploads.inbox`; fehlt es später, geht nichts mehr an sie.

## Aufbau

| Teil | Ort |
|---|---|
| Öffentliche Seite | `CMS\Services\PublicUpload\UploadPageController`, Vorlagen `CMS/views/upload/{access,form,done}.php` |
| Skript und Stil | `CMS/assets/js/upload-page.js`, `CMS/assets/css/upload-page.css` |
| Adresse und Konflikt | `CMS\Services\PublicUpload\UploadPage` |
| Verwaltung | `CMS/admin/upload-page.php`, `CMS/admin/modules/uploads/UploadPageModule.php`, Views `page-*.php` unter `CMS/admin/views/uploads/` |
| Einladungen, Zugang | `UploadInvitationService`, `UploadAccess`, `InvitationLink` |
| Meldung, Einladungsmail | `UploadNotifier`, `UploadInvitationMailer` |

Die Seite sendet `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex, nofollow` und `Cache-Control: private, no-store`. In der Sitemap steht sie nicht. Ein Menüpunkt auf `/upload` führt auf englischen Seiten nach `/en/upload`.

Ein Theme ersetzt die Vorlagen unter `upload/` ([COMPONENTS.md](../../theme/COMPONENTS.md)). Hooks: `cms_public_upload_received` und `cms_public_upload_scan` ([HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)).
