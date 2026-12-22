# 365CMS – Projektdokumentation | Abschnitt: Release-Pakete 4.3.1

## English

This release directory documents the distributable `4.3.1` packages (release date 2026-12-20, database schema `v28`, unchanged). Both packages contain deployable code only; installation-specific runtime data is never part of a package.

4.3.1 fixes the six medium findings of the audit of 4.3.0:

- **LDAP sign-in:** the first LDAP sign-in adopts a local account with the same e-mail address only if the account is active, its address is verified and it has neither an elevated role nor a role with mandatory MFA. On adoption the local password is replaced, which ends existing sessions. Other accounts are skipped and logged in the `ldap` channel.
- **Editor.js media (`/api/media`):** members may only upload images or fetch them by URL, only with member uploads enabled, under the member rules (types, size) and into their own folder `editorjs/user-<id>`. File uploads, featured images and the image list are for administrators only. Editor.js now checks uploads against the saved media settings instead of the defaults.
- **Scheduled posts:** they no longer appear before their date in “Related articles” of the knowledge base or in the member’s saved list.
- **Restoring a backup:** maintenance mode is restored right after the database import, and the update lock is held during the import (at most one hour), so web, cron and console do not write into a half-imported database. New hook `cms_backup_database_restored`.
- **Alerts:** an acknowledged alert that escalates to a higher severity is unacknowledged again and shows up as an admin notice.
- **Payments:** if the payment of a subscription checkout arrives after the order was cancelled, the subscription at the provider is cancelled at once; the alert `payment.after_cancel` names the subscription and the result. A renewal for an unknown or cancelled subscription raises the new alert `payment.unexpected_renewal:<subscription>`.

**Update notes:**

1. Turn on maintenance mode (*Settings → General* or `php cli.php maintenance:on`).
2. Replace the files with the update package or let *Admin → Updates* install it.
3. As the web server user, in the installation's `CMS/` folder: `php cli.php check`. No database update is needed; `php cli.php schema:status` shows `v28`.
4. Turn maintenance mode off.

If members use Editor.js in their profile and should keep uploading images, turn on member uploads under *Media → Settings*. Local accounts with an unverified address are no longer linked on the first LDAP sign-in; that sign-in fails until the address is verified.

The package is not signed; the SHA-256 checksum is verified.

Contents: `365CMS-4.3.1-update.zip`, `365CMS-4.3.1-full.zip`, `365CMS-4.3.1-update.json`, `365CMS-4.3.1-SHA256SUMS.txt`.

## Deutsch

Dieses Verzeichnis dokumentiert die auslieferbaren Pakete `4.3.1` (Release 20.12.2026, Datenbankschema `v28`, unverändert). Update- und Vollpaket enthalten ausschließlich auslieferbaren Code; installationsspezifische Laufzeitdaten gehören nie in ein Paket.

4.3.1 behebt die sechs Befunde der Schwere „mittel“ aus dem Audit von 4.3.0:

- **LDAP-Anmeldung:** Die erste LDAP-Anmeldung übernimmt ein lokales Konto mit gleicher E-Mail-Adresse nur, wenn es aktiv ist, die Adresse bestätigt ist und es weder eine erweiterte Rolle noch eine Rolle mit MFA-Pflicht hat. Bei der Übernahme wird das lokale Passwort ersetzt, bestehende Sitzungen enden. Andere Konten werden übersprungen und im Kanal `ldap` protokolliert.
- **Editor.js-Medien (`/api/media`):** Mitglieder dürfen nur noch Bilder hochladen oder per Adresse laden, nur bei eingeschalteten Mitglieder-Uploads, nach den Mitgliederregeln (Typen, Größe) und in den eigenen Ordner `editorjs/user-<id>`. Datei-Uploads, Beitragsbilder und die Bildliste bleiben Administratoren vorbehalten. Editor.js prüft Uploads jetzt gegen die gespeicherten Medien-Einstellungen statt gegen die Werkseinstellungen.
- **Geplante Beiträge:** Sie erscheinen vor ihrem Datum nicht mehr unter „Verwandte Artikel“ der Wissensdatenbank und nicht in der Merkliste.
- **Wiederherstellung einer Sicherung:** Der Wartungsmodus gilt direkt nach dem Datenbank-Import wieder, und während des Imports hält die Wiederherstellung die Update-Sperre (höchstens eine Stunde). Web, Cron und Konsole schreiben so nicht in die halb importierte Datenbank. Neuer Hook `cms_backup_database_restored`.
- **Alarme:** Ein bestätigter Alarm, der auf eine höhere Schwere eskaliert, ist wieder unbestätigt und erscheint als Admin-Hinweis.
- **Zahlungen:** Kommt die Zahlung eines Abo-Checkouts erst nach dem Storno der Bestellung an, wird das Abo beim Anbieter sofort beendet; der Alarm `payment.after_cancel` nennt Abo und Ergebnis. Eine Verlängerung für ein unbekanntes oder gekündigtes Abo löst den neuen Alarm `payment.unexpected_renewal:<abo>` aus.

**Hinweise zum Update:**

1. Wartungsmodus einschalten (*Einstellungen → Allgemein* oder `php cli.php maintenance:on`).
2. Dateien mit dem Update-Paket tauschen oder über *Admin → Updates* installieren.
3. Als Benutzer des Webservers im Ordner `CMS/` der Installation: `php cli.php check`. Ein Datenbank-Update ist nicht nötig; `php cli.php schema:status` zeigt `v28`.
4. Wartungsmodus ausschalten.

Nutzen Mitglieder Editor.js im Profil und sollen weiter Bilder hochladen, unter *Medien → Einstellungen* die Mitglieder-Uploads einschalten. Lokale Konten mit unbestätigter Adresse werden bei der ersten LDAP-Anmeldung nicht mehr zugeordnet; diese Anmeldung schlägt fehl, bis die Adresse bestätigt ist.

Das Paket ist nicht signiert; geprüft wird die SHA-256-Prüfsumme.

Inhalt: `365CMS-4.3.1-update.zip`, `365CMS-4.3.1-full.zip`, `365CMS-4.3.1-update.json`, `365CMS-4.3.1-SHA256SUMS.txt`.
