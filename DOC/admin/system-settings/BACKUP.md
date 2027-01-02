# 365CMS Projektdokumentation | Admin: Backup & Restore

> **Stand:** 2027-01-02 | **Version:** 4.6.0 | **Status:** Stable
> **Route:** `/admin/backups` (Alt-Route `/admin/backup` leitet um) | **Capability:** `manage_settings` oder `manage_system` | **CSRF-Aktion:** `admin_backups`

## English (summary)

Backups are created, validated, downloaded, restored and deleted at `/admin/backups` (`CMS/admin/backups.php` → `CMS/admin/modules/system/BackupsModule.php` → `CMS\Services\BackupService`, view `CMS/admin/views/system/backups.php`). Backups are stored in `CMS/backups/` or, since 4.0.0, in the directory set by `CMS_BACKUP_PATH` in `config/app.php` (recommended: outside the web root), one directory per backup with a `manifest.json` (SHA-256 hashes). Since 4.0.0 new backups can be encrypted (XChaCha20-Poly1305, key `CMS_ENCRYPTION_KEY`); encrypted parts end in `.enc` and are decrypted only temporarily for validation and restore. A **full backup** contains a database dump plus a ZIP of `uploads/`, `themes/` and `plugins/` (since 4.0.0 without the core-owned `assets/`) and, since 4.4.6, a separate ZIP of the user data in private storage (protected downloads, invoices, form and community attachments, media trash); a **database backup** contains a (gzip-compressed) SQL dump. Older single-file dumps `database_*.sql[.gz]` are still listed. Backups without a valid manifest or with missing or symlinked parts are shown as *incomplete*, cannot be restored and do not count in the security audit. Before a restore, the dump and the archive are checked against the manifest hashes. Since 4.2.18 dumps are written and restored in UTC (`TIMESTAMP` values no longer shift after a DST change or server move), tables with any name are included, and a dump that fails half-way (or an own dump without its closing line) triggers an immediate rollback to the snapshot taken before the restore. Since 4.3.3 the working directories of a file restore are hidden (`.365cms_restore_stage_*`, `.365cms_restore_rollback_*`), mode 0700 and protected by `.htaccess` from the start; leftovers of an aborted restore are removed under the backup lock (staging after 6 hours), a rollback directory that still holds `uploads/`, `themes/` or `plugins/` is never deleted but locked and reported on the backup page and in the security audit. Since 4.3.6 the dump contains only tables with the installation's prefix (`DB_PREFIX`); other applications or installations in the same database are neither backed up nor touched by a restore. Older backups that still contain foreign tables remain restorable: statements for those tables are skipped and reported (restore result, admin message, `backup:restore` warning, dry run as warning). Also since 4.3.6, a symlinked `uploads/`, `themes/` or `plugins/` stays a symlink after a restore (the content inside the link target is swapped), and the archive check treats names that differ only in case or Unicode form as duplicates and verifies size and CRC32 of every extracted entry. Actions: `create_full`, `create_db`, `validate`, `download`, `restore`, `delete`, `set_encryption`.

## Deutsch

### Backup-Arten

| Art | Aktion | Inhalt | Name |
|---|---|---|---|
| Vollständig | `create_full` | SQL-Dump aller CMS-Tabellen (Präfix `DB_PREFIX`) + ZIP der Verzeichnisse `uploads`, `themes`, `plugins` + ZIP der privaten Dateien (seit 4.4.6) + `manifest.json` (Datum, CMS-Version, Größe, SHA-256) | `full_backup_JJJJ-MM-TT_HH-MM-SS/` |
| Datenbank | `create_db` | SQL-Dump (wenn möglich gzip-komprimiert) + `manifest.json` | `database_backup_JJJJ-MM-TT_HH-MM-SS/` |

- Entstehen zwei Backups in derselben Sekunde, erhält das zweite die Endung `-2` (bis `-50`); vorhandene Backups werden nie überschrieben.
- Bricht die Erstellung ab, wird das angefangene Verzeichnis entfernt.
- `assets/` gehört zum Core und kommt mit jedem Update neu; es ist seit 4.0.0 nicht mehr im Datei-Archiv. Ältere Archive mit `assets/` bleiben wiederherstellbar, der Ordner wird dabei übersprungen.
- **Nur Tabellen dieser Installation (seit 4.3.6, INJECT-01):** Der Dump enthält nur Tabellen, deren Name mit `DB_PREFIX` beginnt (exakter Vergleich, Groß-/Kleinschreibung zählt nicht). Bis 4.3.5 sicherte er jede Tabelle der Datenbank samt `DROP TABLE`: Daten anderer Anwendungen oder einer zweiten Installation (z. B. `cms2_…`) gelangten so in Sicherungen und Offsite-Ziele, und eine Wiederherstellung setzte deren Tabellen auf den alten Stand zurück. Ohne Präfix (`DB_PREFIX` leer) gehören alle Tabellen dazu.
- Einzelne Dumps `database_JJJJ-MM-TT_HH-MM-SS.sql[.gz]` direkt in `backups/` (ältere Versionen) werden weiter angezeigt, heruntergeladen und wiederhergestellt. Fremde Ordner wie `performance-rollbacks/` gelten nicht als Backup.

**Private Dateien (seit 4.4.6):** Eine Vollsicherung enthält als eigenen Teil `private_<Zeitstempel>.zip` die Nutzdaten des privaten Speichers (`CMS/private/` bzw. `CMS_PRIVATE_PATH`): geschützte Downloads, Rechnungen, Anhänge aus Formularen und Community, Medien-Papierkorb. Nicht enthalten sind Arbeitsdateien (Import/Export, angefangene Uploads, Suchindex, Zwischenspeicher der GitHub-Verbindungen), kurzlebige Datenauskünfte und Ordner, die ein Plugin selbst im privaten Speicher anlegt; diese getrennt sichern. Diese Dateien sind oft personenbezogen: Ohne Verschlüsselung liegen sie lesbar im Backup-Verzeichnis. Sicherungen aus älteren Versionen haben den Teil nicht; die Übersicht kennzeichnet sie mit *Ohne private Dateien*, die Prüfung warnt. Ein 365CMS vor 4.4.6 ignoriert den Teil beim Einspielen.

**Symbolische Links** innerhalb der gesicherten Ordner werden nicht verfolgt. Seit 4.4.6 nennen Meldung, Manifest (`skipped_links`) und Prüfung die ausgelassenen Links; der Inhalt dahinter ist getrennt zu sichern.

`config/` (Zugangsdaten, Schlüssel) ist bewusst **nicht** enthalten, `CMS/config/app.php` und `CMS/config.php` separat und sicher aufbewahren.

### Speicherort (`CMS_BACKUP_PATH`)

Ohne Angabe liegen Backups wie bisher in `CMS/backups/`. Dieses Verzeichnis liegt im Webroot und ist nur per `.htaccess` (Apache) bzw. eigener Serverregel (nginx) vor direktem Abruf geschützt. Empfohlen ist ein Verzeichnis **außerhalb des Webroots**, eingetragen in `CMS/config/app.php`:

```php
defined('CMS_BACKUP_PATH') || define('CMS_BACKUP_PATH', '/var/backups/365cms');   // absolut
defined('CMS_BACKUP_PATH') || define('CMS_BACKUP_PATH', '../365cms-backups');     // relativ zu CMS/
```

- Das Verzeichnis wird bei Bedarf mit den Rechten `0750` angelegt; der PHP-Benutzer braucht Schreibrechte.
- Abgelehnt werden die Dateisystem-Wurzel, das CMS-Verzeichnis und alle übergeordneten Verzeichnisse. Innerhalb des CMS-Verzeichnisses ist nur `backups/` oder ein Unterordner davon zulässig, weil der Datei-Restore `uploads/`, `themes/` und `plugins/` und ein Core-Update die übrigen Verzeichnisse ersetzt. Ein unzulässiger Pfad wird nicht angelegt; *Werkzeuge → Backups* zeigt dann die Ursache an.
- Die Karte *Speicherort & Verschlüsselung* zeigt den aktiven Pfad, ob er im Webroot liegt, und wie viele Backups noch im bisherigen Verzeichnis `CMS/backups/` liegen. Diese Altbestände erscheinen nach dem Umstellen nicht mehr in der Liste; bei Bedarf per SFTP/SSH in das neue Verzeichnis verschieben oder löschen.
- Die Update-Vorprüfung unter *Updates* prüft die Schreibrechte des konfigurierten Verzeichnisses. Die Rollback-Snapshots der Performance-Wartung bleiben unter `CMS/backups/performance-rollbacks/`.

### Verschlüsselung

Unter *Einstellungen → Backup-Einstellungen → Speicherort & Verschlüsselung* lässt sich die Verschlüsselung neuer Backups einschalten (Option `backup_encryption`, Aktion `set_encryption`, Audit-Ereignisse `backup.encryption.enabled`/`backup.encryption.disabled`).

- **Verfahren:** libsodium secretstream (XChaCha20-Poly1305) in Blöcken zu 64 KiB. Dump und Datei-Archiv werden nach `<datei>.enc` verschlüsselt, der Klartext wird danach gelöscht. Das Manifest erhält einen Block `encryption` (Format `cmsenc2`, Schlüssel-ID); die Prüfsummen beziehen sich auf die verschlüsselten Dateien.
- **Schlüssel:** `CMS_ENCRYPTION_KEY` aus `config/app.php` (ohne eigenen Schlüssel aus `AUTH_KEY`/`SECURE_AUTH_KEY` abgeleitet). Der Schlüssel liegt nie im Backup. **Ohne Schlüssel ist ein verschlüsseltes Backup nicht wiederherstellbar**, `config/app.php` bzw. den Schlüssel getrennt von den Backups sichern (Passwortmanager, Tresor).
- **Schlüsselwechsel:** Den bisherigen Schlüssel in `CMS_ENCRYPTION_KEYS_PREVIOUS` eintragen (mehrere durch Komma getrennt). Ältere Backups bleiben damit lesbar; `validate` nennt je verschlüsseltem Teil die verwendete Schlüssel-ID. Ob die gespeicherten Geheimnisse der Datenbank den alten Schlüssel noch brauchen, zeigt seit 4.3.4 das Sicherheits-Audit (*Gespeicherte Geheimnisse und Schlüsselring*); Ablauf in [../../core/SECURITY.md](../../core/SECURITY.md). Ältere verschlüsselte Backups brauchen den alten Schlüssel auch danach: ihn getrennt aufbewahren.
- **Ohne sodium:** Das Einschalten wird abgelehnt. Fehlt die Erweiterung bei aktiver Option, entsteht **kein** Backup statt eines unverschlüsselten.
- **Prüfen und Wiederherstellen:** Die Dateien werden zuerst gegen das Manifest geprüft und dann in ein temporäres Arbeitsverzeichnis (`.decrypt-*`, Rechte `0700`) entschlüsselt, das danach gelöscht wird. Manipulierte Dateien scheitern an der Prüfsumme bzw. an der Authentifizierung. Fehlt der Schlüssel, bricht die Wiederherstellung vor jeder Änderung ab und nennt die fehlende Schlüssel-ID. Der Sicherungs-Snapshot vor einer Wiederherstellung ist ein normales Voll-Backup und wird bei aktiver Option ebenfalls verschlüsselt. Seit 4.3.4 bringt der erste Request nach einer Wiederherstellung die eingespielten Geheimnisse (Einstellungen, TOTP, Webhook-Geheimnisse) wieder auf den aktuellen Schlüssel, auch wenn die Sicherung von vor einem Schlüsselwechsel stammt (einmaliger Mehraufwand beim ersten Request).
- **Download:** Verschlüsselte Teile werden verschlüsselt heruntergeladen. Entschlüsseln außerhalb der Oberfläche, im CMS-Verzeichnis einer Installation mit derselben `config/app.php` (gleicher Schlüssel):

```bash
cd /pfad/zu/CMS
php -r 'require "config.php"; require "core/autoload.php"; \CMS\Services\CryptoService::getInstance()->decryptFile($argv[1], $argv[2]);' /pfad/database_….sql.gz.enc /tmp/database.sql.gz
```

- Das Ausschalten wirkt nur auf neue Backups; vorhandene bleiben verschlüsselt. Bei aktiver Option zeigt die Karte, wie viele ältere Backups noch unverschlüsselt sind.

### Status in der Übersicht

| Status | Bedeutung | Mögliche Aktionen |
|---|---|---|
| OK | Manifest lesbar, alle darin genannten Dateien vorhanden; verschlüsselte Backups tragen zusätzlich das Kennzeichen „Verschlüsselt“ | alle |
| Unvollständig | `manifest.json` fehlt oder ist beschädigt bzw. ein genannter Dump oder ein Archiv fehlt (z. B. Abbruch durch Zeitlimit oder vollen Speicher). Der Grund steht im Fehlerprotokoll des Eintrags | `validate`, Trockenlauf, `delete` |
| In Arbeit | Eigenes Backup-Verzeichnis ohne Manifest, jünger als eine Stunde (Erstellung läuft oder wurde gerade abgebrochen); danach „Unvollständig“ | `validate`, Trockenlauf, `delete` |

Unvollständige Backups zählen im Sicherheits-Audit nicht als Sicherung.

### Aktionen

| Aktion | Wirkung |
|---|---|
| `validate` | Prüft Vollständigkeit, Manifest, Hashes, Lesbarkeit und kritische Tabellen (`users`, `settings`, `pages`, `posts`); optional Trockenlauf der Wiederherstellung. Bei unvollständigen Backups meldet die Prüfung „Backup-Vollständigkeit: Blockiert“ |
| `download` | Einmaliger, sessiongebundener Download-Token je Datei und Teil (`database`, `files` oder seit 4.4.6 `private`); nur für vorhandene Teile; verschlüsselte Teile bleiben verschlüsselt |
| `restore` | Spielt Datenbank-Dump und: falls vorhanden, Datei-Archiv zurück; nur bei Status OK |
| `delete` | Löscht das Backup |
| `save_schedule` | Speichert den [Zeitplan](#zeitplan) (Seite *Backup-Einstellungen*, seit 4.4.0) |
| `set_encryption` | Schaltet die Verschlüsselung neuer Backups ein oder aus (siehe oben) |

Die Übersicht zeigt bis zu 25 Backups und die letzten 15 Backup-Vorgänge (Historie).

**Sperre (seit 4.3.0):** Backup-Erstellung (Vollbackup und reine Datenbank), Wiederherstellung und das Nachholen offener Offsite-Kopien im Cron teilen sich die Sperre `backup`. Läuft bereits einer dieser Vorgänge, bricht ein zweiter mit „Ein Backup oder eine Wiederherstellung läuft bereits seit …“ ab, statt in dasselbe Verzeichnis zu schreiben oder während einer Wiederherstellung zu sichern; der Cron holt die Offsite-Kopien im nächsten Lauf nach. Die Rückfallsicherung vor einer Wiederherstellung entsteht innerhalb derselben Sperre. Seit 4.3.3 nimmt die Wiederherstellung (Admin, `backup:restore`, Rückfall unter *Performance*) zusätzlich die Sperre `schema` des Datenbank-Updates: Läuft ein Datenbank-Update, beginnt sie nicht („Ein Datenbank-Update läuft bereits seit …“, nichts geändert); umgekehrt meldet ein Datenbank-Update während einer Wiederherstellung „Eine Wiederherstellung läuft bereits seit …“. Ist die Sperrdatei nicht anlegbar (Schreibrechte, seit 4.3.3 auch ein für alle beschreibbares Sperrverzeichnis), nennt die Meldung die Ursache und die Abhilfe.

**Konsole (seit 4.3.0):** `php CMS/cli.php backup:create [--type=full|database] [--offsite]`, `backup:list`, `backup:verify <name>` (Prüfung wie `validate`, mit Probe-Wiederherstellung), `backup:offsite-retry` und `backup:restore <name> --yes` (Wiederherstellung mit Wartungsmodus und Rollback-Snapshot, als Notfallweg ohne Web) nutzen dieselben Dienste und dieselbe Sperre; belegt endet ein Befehl mit Exit-Code 75. Vor dem Sichern prüft die Konsole freien Speicher und Schreibrechte im Sicherungsverzeichnis (unter 1 GB: Exit-Code 3). Einzelheiten in [../../core/CLI.md](../../core/CLI.md#sicherung).

Seit 4.5.1 löscht `bulk` bis zu 10 ausgewählte Backups nach einer Rückfrage ([Mehrfachauswahl](../BULK-ACTIONS.md)).

### Wiederherstellung

1. Vorher `validate` ausführen.
2. Wartungsfenster einplanen; die Datenbank wird überschrieben.
3. `restore`: vor dem Rollback-Snapshot und vor jeder Änderung prüft das CMS:
   - SHA-256 von Dump und Archiv gegen das Manifest; bei Abweichung wird abgebrochen.
   - das Datei-Archiv vollständig: keine absoluten Pfade, kein `..`, keine Symlinks, keine doppelten Einträge und keine Datei und keinen Ordner gleichen Namens (seit 4.3.5), nur `uploads/`, `themes/`, `plugins/` (und übersprungenes `assets/`); max. 250.000 Einträge, 4 GiB je Datei, 32 GiB entpackt. Seit 4.3.6 (FILES-07) gelten Namen, die sich nur in Groß-/Kleinschreibung oder in der Unicode-Form unterscheiden (`Bild.txt`/`bild.txt`, `ä` als NFC oder NFD), ebenfalls als doppelt, seit 4.4.6 nur noch, wenn das Zieldateisystem sie nicht unterscheidet (macOS APFS, Windows, casefold-ext4): Dort überschriebe sonst ein Eintrag still den anderen. Die Vorprüfung probiert das mit zwei Dateien aus.
   - symlinkte Zielverzeichnisse (seit 4.3.6): Ist `uploads/`, `themes/` oder `plugins/` ein symbolischer Link, muss sein Ziel ein beschreibbares Verzeichnis sein und Platz für das 1,1-Fache des entpackten Inhalts dieses Verzeichnisses haben (Größe laut Archiv); sonst bricht die Wiederherstellung vor Snapshot und Datenbank ab („symbolischer Link ohne gültiges Verzeichnis“ bzw. „Nicht genug freier Speicherplatz im Linkziel“).
   - freien Speicherplatz: mindestens das 1,1-Fache der entpackten Größe.
   - Dump und Archiv müssen echte Dateien im Sicherungsverzeichnis sein; ein symbolischer Link (auch auf eine verschlüsselte Datei) macht die Sicherung unvollständig (seit 4.3.2), `validate` blockiert, `restore` bricht vor dem Snapshot ab. Abhilfe: die Datei zurück in das Verzeichnis der Sicherung kopieren.
4. Danach anmelden, Inhalte stichprobenartig prüfen, Cache leeren (`/admin/performance-cache`).

**Gemeinsame Datenbank (seit 4.3.6, INJECT-01):** Die Wiederherstellung führt nur Anweisungen für Tabellen mit dem Präfix dieser Installation aus. Ältere Sicherungen (bis 4.3.5), die noch Tabellen anderer Anwendungen enthalten, bleiben wiederherstellbar: `DROP TABLE`, `CREATE TABLE`, `INSERT` und weitere Anweisungen auf fremde Tabellen (auch `andere_db.tabelle`) werden übersprungen, die fremden Tabellen bleiben unverändert.

Ausgeführt werden nur die Anweisungsformen, die Dumps dieses CMS und übliche `mysqldump`-/`mariadb-dump`-Dumps schreiben: `SET` (ohne `GLOBAL`, `PERSIST`, `PASSWORD`, `ROLE`, `STATEMENT`), `DROP`/`CREATE TABLE` und `VIEW`, `INSERT`, `REPLACE`, `ALTER TABLE`, `TRUNCATE`, `RENAME TABLE`, `LOCK`/`UNLOCK TABLES`, `UPDATE`, `DELETE` und Transaktionsbefehle. Dabei zählt jede betroffene Tabelle, auch hinter `JOIN`, in Mehrtabellenformen von `UPDATE`/`DELETE`, bei `ALTER TABLE … RENAME TO` und in Kommentaren wie `/*!40000 … */`. Alles andere, etwa `USE andere_db` (schreibt `mysqldump --databases`), `CREATE`/`DROP`/`ALTER DATABASE`, Trigger, Routinen oder `LOAD DATA`, wird übersprungen und mit Namen gemeldet (`USE andere_db`, `DROP DATABASE x`, `CREATE TRIGGER`). Ein Dump aus einem anderen Werkzeug spielt so höchstens die eigenen Tabellen ein; Trigger und Routinen daraus legt man bei Bedarf von Hand an.

Die übersprungenen Tabellen und Anweisungen nennt die Erfolgsmeldung im Admin, die Warnung von `backup:restore` (Feld `skipped_tables` in `--json`), das Protokoll (Kanal `backup`) und der Trockenlauf von `validate` (Status „Warnung“). Wer eine solche Sicherung absichtlich für eine fremde Tabelle braucht, spielt diesen Teil des Dumps von Hand ein.

Der Rollback-Snapshot vor einer Wiederherstellung (seit 4.3.2 mit dem Manifest-Feld `rollback_for`, Name der eingespielten Sicherung) löst keinen Hook `cms_backup_created` aus: Er wird weder sofort noch beim täglichen Nachholen offsite kopiert, zählt nicht für die Offsite-Aufbewahrung und entwarnt keinen Alarm `backup.failed:full`. Er ist oft der fehlerhafte Stand und würde sonst ein gutes Offsite-Backup verdrängen. „Jetzt offsite kopieren“ bleibt möglich.

Seit 4.2.18 (Audit AP-18.4, gegen MariaDB 10.11 erprobt):

- **Zeitstempel:** Der Dump wird in UTC gelesen und beginnt mit `SET time_zone = '+00:00'`. Ältere Dumps ohne diese Zeile übernahmen die Sitzungszone (`date('P')`); nach einer Zeitumstellung oder auf einem Server mit anderer Zone verschoben sich alle `TIMESTAMP`-Werte um die Differenz. Solche älteren Dumps spielt das CMS weiter wie bisher ein.
- **Bezeichner:** Tabellen mit Zeichen außer `A–Z`, `a–z`, `0–9`, `_` (z. B. Bindestrich) werden mitgesichert; Spaltennamen mit `'`, `"` oder `;` lassen die Wiederherstellung nicht mehr scheitern.
- **Gesperrt während des Imports (seit 4.3.1):** Solange der Dump eingespielt wird, antworten Website und Cron mit 503 (`cache/.update.lock`, wie beim Core-Update; höchstens eine Stunde). Danach gilt der Wartungsmodus von vorher wieder, auch wenn die Sicherung ihn aus hatte, bis das Datei-Archiv eingespielt ist.
- **Kein Teil-Restore:** Scheitert das Einspielen des Dumps mittendrin (z. B. gekürzter Dump im Altformat ohne Prüfsumme, zu kleines `max_allowed_packet` auf dem Zielserver), spielt das CMS den Rollback-Snapshot sofort zurück und meldet beides. Ein Dump des CMS ohne Abschlusszeile `SET FOREIGN_KEY_CHECKS=1` gilt als gekürzt. Scheitert auch der Rückfall, nennt die Meldung den Snapshot zur manuellen Wiederherstellung. Tabellen, die nur das gescheiterte Backup kannte, bleiben bestehen.
- **Trockenlauf:** Lässt sich der Dump in der temporären Datenbank nicht einspielen, meldet die Prüfung „Blockiert“ statt nur einer Warnung. Fehlt das Recht `CREATE DATABASE`, bleibt es bei einer Warnung.
- **MySQL 8.0:** Spalten mit `DEFAULT CURRENT_TIMESTAMP` (von MySQL 8.0 als `DEFAULT_GENERATED` markiert) hielt der Dump bis 4.2.18 für berechnete Spalten und ließ sie weg; nach einer Wiederherstellung trugen Beiträge, Benutzer, Bestellungen und Protokolle den Zeitpunkt des Einspielens. Berechnete Spalten werden jetzt über ihren Ausdruck erkannt.
- Nach der Wiederherstellung gelten für den Rest des Requests wieder Zeitzone, `sql_mode` und Fremdschlüsselprüfung der Sitzung.

Vor 4.0.0 lagen die Grenzen bei 5000 Einträgen und 512 MB; größere Archive, die das CMS selbst erstellt hatte, ließen sich nicht zurückspielen.

**Arbeitsverzeichnisse (seit 4.3.3, Audit 4.3 F7-4):** Der Datei-Restore entpackt das Archiv in ein Staging-Verzeichnis und schiebt die bisherigen `uploads/`, `themes/` und `plugins/` in ein Rückfall-Verzeichnis. Beide liegen im CMS-Verzeichnis, weil das Verschieben nur auf demselben Dateisystem ohne Kopie geht. Sie heißen `.365cms_restore_stage_<16 Hex>` und `.365cms_restore_rollback_<16 Hex>` (bis 4.3.2 ohne Punkt), haben die Rechte 0700 und enthalten ab dem Anlegen eine `.htaccess`, die jeden Zugriff verweigert, sowie eine leere `index.html`. Bis 4.3.2 waren sie 0755 und ohne Schutz, unter Apache wie unter nginx also während des Restores abrufbar, auch private Mitglieder-Uploads.

- Lässt sich das Archiv nicht entpacken, entfernt das CMS beide Verzeichnisse sofort; die Live-Verzeichnisse bleiben unberührt. Seit 4.3.6 (FILES-07) prüft das CMS nach dem Entpacken jeden Eintrag gegen das Archiv (vorhanden, kein Link, Größe und CRC32, wie beim Core-Update); eine Abweichung bricht ebenso vor jeder Änderung ab.
- Scheitert das Verschieben, schiebt das CMS die bisherigen Verzeichnisse zurück. Bleibt dabei etwas im Rückfall-Verzeichnis liegen, löscht das CMS es nicht: Die Meldung und das Protokoll (Kanal `backup`) nennen das Verzeichnis, es bleibt gesperrt.
- Reste abgebrochener Läufe (Zeitlimit, beendeter Prozess) räumt jede Sicherung und jede Wiederherstellung unter der Sperre `backup` auf: Staging-Verzeichnisse ab 6 Stunden werden gelöscht, ebenso leere Rückfall-Verzeichnisse. Ein Rückfall-Verzeichnis mit `uploads/`, `themes/` oder `plugins/` kann die einzige Kopie sein und wird nie gelöscht; das CMS ergänzt `.htaccess`, `index.html` und 0700 und meldet es unter *Speicherort & Verschlüsselung* und im Sicherheits-Audit. Dann den Inhalt prüfen, fehlende Verzeichnisse zurückverschieben und das Verzeichnis von Hand löschen. Ein Rückfall-Verzeichnis, das der Webserver-Benutzer nicht lesen kann, gilt immer als belegt und wird gemeldet, nie gelöscht. Eine Wiederherstellung auf der Konsole deshalb als Webserver-Benutzer starten (`sudo -u www-data php CMS/cli.php backup:restore …`), nicht als root.
- Andere Namen (z. B. `365cms_restore_notizen`) und symbolische Links fasst das CMS nicht an.

**Symlinkte Verzeichnisse (seit 4.3.6, FILES-02):** Liegt `uploads/` (oder `themes/`, `plugins/`) über einen symbolischen Link auf einem anderen Speicher, bleibt der Link bei der Wiederherstellung bestehen; getauscht wird der Inhalt im Linkziel. Bis 4.3.5 wanderte der Link in das Rückfall-Verzeichnis, an seine Stelle trat ein lokaler Ordner mit dem Stand der Sicherung, und der externe Speicher hing nicht mehr am CMS (später dort angelegte Dateien fehlten, die lokale Partition konnte volllaufen).

- Staging- und Rückfall-Verzeichnis für diesen Teil liegen im Linkziel selbst (`<ziel>/.365cms_restore_stage_…`, `<ziel>/.365cms_restore_rollback_…`, 0700, `.htaccess` und `index.html` wie oben), damit jedes Verschieben auf demselben Dateisystem bleibt. Liegt der entpackte Stand auf einem anderen Dateisystem, wird er dorthin kopiert. Ob im Linkziel das 1,1-Fache seiner Größe frei ist, prüft das CMS schon vor Snapshot und Datenbank (Größe laut Archiv) und vor dem Tausch noch einmal.
- Scheitert ein Schritt, gilt wieder der vorherige Inhalt im Linkziel. Bleibt dabei etwas im Rückfall-Verzeichnis im Linkziel liegen, nennt die Meldung es; es bleibt gesperrt liegen und wird nicht gelöscht. Reste im Linkziel räumt das CMS nicht automatisch auf (die Aufräumprüfung sieht nur das CMS-Verzeichnis); neue Sicherungen lassen diese Verzeichnisse aus, und eine spätere Wiederherstellung lässt sie im Linkziel liegen (sie werden weder getauscht noch gelöscht).
- Ein Link ohne gültiges Ziel oder auf ein nicht beschreibbares Verzeichnis führt zum Abbruch vor jeder Änderung.

**Private Dateien (seit 4.4.6):** Enthält die Sicherung den Teil, ersetzt die Wiederherstellung den Inhalt der darin enthaltenen Bereiche und lässt alle anderen stehen. Fehlt er, bleibt der private Speicher unverändert.

**Symbolische Links (seit 4.4.6):** Links in `uploads/`, `themes/`, `plugins/` und in den privaten Bereichen legt die Wiederherstellung wieder an, sofern an ihrer Stelle nichts aus dem Archiv liegt; sonst nennt sie sie.

**Abgebrochener Datenbank-Import (seit 4.4.6):** Vor dem Import entsteht `cache/.restore-journal.json`, nach Erfolg oder Rückfall verschwindet die Datei. Endet der Prozess dazwischen, bleibt sie liegen, und Website, Cron und Konsole sind ohne Ablauf gesperrt (503 bzw. Exit 75), weil die Datenbank unvollständig ist. `php CMS/cli.php status` nennt den Abbruch und den Snapshot vom Stand davor. Abhilfe ist ein erneutes `backup:restore` mit der Sicherung oder dem Snapshot; ein neuer Snapshot vom halben Stand entsteht dabei nicht. Ohne Konsole: `cache/.restore-journal.json` und `cache/.update.lock` per SFTP löschen, im Adminbereich anmelden (sofern die Konten schon eingespielt sind) und die Wiederherstellung sofort wiederholen, oder den Dump des Snapshots mit dem Datenbankwerkzeug des Hosters einspielen.

### Zeitplan

Seit 4.4.0 erstellt 365CMS Sicherungen selbst. Die Karte *Zeitplan* unter **Backup-Einstellungen** hat je einen Plan für die Datenbank und für die Vollsicherung: aus (Standard), täglich, wöchentlich oder monatlich, mit Uhrzeit und Tag. Tag 31 meint in kürzeren Monaten den letzten Tag.

- **Start:** Der stündliche Cron startet eine Sicherung beim ersten Lauf nach der Uhrzeit. Waren mehrere Termine ausgefallen, holt er einen Lauf nach. Beim Einschalten oder Ändern eines Plans zählt erst der nächste Termin.
- **Fehler:** Scheitert ein Lauf oder bricht er ab, folgen höchstens zwei weitere Versuche im Stundentakt, danach erst der nächste Termin.
- **Prüfung:** Jede geplante Sicherung wird sofort geprüft (Manifest, SHA-256, Entschlüsselung, wichtige Tabellen im Dump). Einmal pro Woche folgt eine Probe-Wiederherstellung der jüngsten in eine temporäre Datenbank; dafür braucht der Datenbankbenutzer das Recht `CREATE DATABASE`, sonst bleibt es bei den Dateien.
- **Aufbewahrung:** „letzte N“ und „nicht älter als D Tage“ (0 = aus). Gelöscht wird erst nach einer bestandenen Prüfung und nur, was der Zeitplan selbst erstellt hat (`origin` = `schedule` im Manifest). Die eben geprüfte Sicherung bleibt immer.
- **Überwachung:** Fehlt eine Sicherung sechs Stunden nach dem Termin, melden das der Alarm `backup.stale:<typ>`, der Hinweis im Admin und `cli.php status`. Die feste Grenze `alerts.backup_max_age_hours` gilt nur ohne Zeitplan.
- **Große Websites:** Ein Cron über eine Webadresse kann am Zeitlimit abbrechen. Dann „Vollsicherung nur über die Konsole starten“ einschalten und stündlich `php cli.php backup:run-due` als Benutzer des Webservers in die Crontab eintragen.

Eine Vollsicherung enthält `uploads/`, `themes/`, `plugins/` und seit 4.4.6 die privaten Dateien, nicht `config/`. Die Konfiguration mit dem Schlüssel getrennt sichern.

### Backup-Einstellungen und Offsite-Ziel

Seite **Backup-Einstellungen** (`/admin/backup-settings`, Menü *Einstellungen*; Link auch auf `/admin/backups`):

- **Verschlüsselung** neuer Backups (derselbe Schalter wie auf der Backup-Seite, mit Audit-Eintrag).
- **Offsite-Ziel (S3-kompatibel):** AWS S3, Cloudflare R2, Hetzner Object Storage, MinIO u. a. Felder: Endpunkt (nur Host), Region, Bucket, Präfix, Zugangsschlüssel, geheimer Schlüssel (verschlüsselt gespeichert, nur schreibbar, leer lassen behält ihn), Path-Style, Teilgröße (5–64 MB), Speicherklasse, Aufbewahrung offsite („letzte N“ und/oder „nicht älter als D Tage“, 0 = aus). Für MinIO im eigenen Netz lassen sich genau dieser private Host und nur dann auch HTTP freigeben. Die Aufbewahrung richtet sich nach dem Zeitpunkt im Backup-Namen; ein später nachgeholtes älteres Backup verdrängt deshalb nicht das neueste. Seit 4.4.6 zählen nur vollständige Kopien (mit `manifest.json`); Reste gescheiterter Uploads werden getrennt gelöscht, sobald alle Versuche verbraucht sind (nach einem mittendrin abgebrochenen letzten Versuch sieben Tage später), und verdrängen keine gute Kopie.
- **Verbindung prüfen:** schreibt, liest (HEAD) und löscht ein Testobjekt. Das Zeitlimit je Anfrage richtet sich seit 4.2.20 nach der Nutzlast (30 s plus 1 s je 64 KB, höchstens 300 s, Verbindungsaufbau 10 s); Verbindungstest und kleine Anfragen hängen nicht mehr bis zu 300 s.
- **Offsite-Status** je Backup (gesichert, läuft, fehlgeschlagen mit Grund, entfernt) und „Jetzt offsite kopieren“.
- Recht: Lesen mit `manage_settings`/`manage_system`, Ändern, Prüfen und Hochladen zusätzlich `backups.offsite` (Admins haben es).

Ablauf: Nach jedem erfolgreichen Backup (Hook `cms_backup_created`, seit 4.3.0 mit dem Typ als zweitem Argument; seit 4.3.2 außer dem Rollback-Snapshot einer Wiederherstellung) werden die **verschlüsselten** Dateien nach `{präfix}{backup-name}/{datei}` kopiert, `manifest.json` zuletzt, danach HEAD-Prüfung; seit 4.4.6 vergleicht das CMS vor `manifest.json` die Größen der abgelegten Dateien mit den lokalen und meldet eine Abweichung als Fehlschlag mit Dateiname und beiden Größen (nennt der Speicher keine Größe oder ist Auflisten nicht erlaubt, entfällt der Vergleich); Dateien über der Teilgröße laufen als Multipart-Upload (bei Fehler Abbruch). Unverschlüsselte Backups werden nie offsite kopiert: Kopiert wird nur, wenn das Manifest `encryption` ausweist und jede Datei mit dem Magic `CMSENC2\0` beginnt (`OffsiteBackupService`; dasselbe Format wie die Backup-Verschlüsselung oben). Die Anfragen signiert `Backup\SigV4Signer` (AWS Signature Version 4, ohne SDK) über `Backup\S3Client` mit `Http\Client`; Hooks `cms_backup_created`, `cms_backup_offsite_uploaded`, `cms_backup_offsite_failed`. Fehlgeschlagene Uploads und Backups ohne Statuszeile holt der tägliche Cron nach (höchstens 3 Versuche; Rollback-Snapshots einer Wiederherstellung nicht), danach greift die Aufbewahrung; das zuletzt erfolgreich hochgeladene Backup und das neueste vollständige werden nie gelöscht. Fehlt die lokale Sicherung inzwischen, meldet der Cron das seit 4.4.6 einmal und versucht es nicht weiter (sind gar keine lokalen Sicherungen zu sehen, etwa weil ein Laufwerk nicht eingehängt ist, bis zu dreimal). Technik: `Backup\OffsiteBackupService`, `Backup\S3Client`, `Backup\SigV4Signer` (ohne SDK), Tabelle `cms_backup_offsite_uploads`, Hooks `cms_backup_offsite_uploaded`/`cms_backup_offsite_failed`. Seit 4.3.0 melden gescheiterte Sicherungen den Alarm `backup.failed:<typ>` und gescheiterte Offsite-Kopien `offsite.failed` (beide `error`); die nächste gelungene Sicherung bzw. Kopie entwarnt ([MONITORING.md](MONITORING.md#quellen)).

### Externe Ziele (Service-API, älter)

`BackupService` bietet weiterhin `uploadToS3($pfad, $s3Config)` (REST, max. 25 MB), ohne Oberfläche und ohne Cron. Für Offsite-Kopien dient der oben beschriebene Weg. Die frühere Methode `emailDatabaseBackup($email)` ist seit 4.2.12 entfernt: Ein Datenbank-Dump per E-Mail läge unverschlüsselt in einem fremden Postfach, überschreitet schnell die Anhanggrenzen der Mailserver, und bei aktiver Mail-Warteschlange wurde die Sicherung vor dem Versand gelöscht.

### Empfehlungen

- Vor jedem Core-, Plugin- oder Theme-Update sowie vor Site-URL-Migration und Sammel-Löschungen ein Backup erstellen.
- Einen [Zeitplan](#zeitplan) einschalten oder nächtlich per Crontab sichern, z. B. `php CMS/cli.php backup:create --json` als Benutzer des Webservers; Exit-Code 75 heißt „belegt, später erneut“. Bei `backup:create --offsite` besteht die lokale Sicherung bei Exit 75 schon (seit 4.3.2, `lock_active`); dann nur `backup:offsite-retry` wiederholen, nicht `backup:create`. Eine wöchentliche Prüfung mit `backup:verify` zeigt, ob die Sicherungen einspielbar sind.
- `CMS_BACKUP_PATH` auf ein Verzeichnis außerhalb des Webroots setzen. Solange Backups in `CMS/backups/` liegen, ist der Ordner per `.htaccess` gesperrt (Apache 2.2 und 2.4); eine ältere Datei mit nur `deny from all` ersetzt das CMS beim nächsten Backup. Unter nginx den Ordner in der Serverkonfiguration sperren.
- Unter nginx zusätzlich die Arbeitsverzeichnisse des Datei-Restores sperren: `location ~ ^/\.?365cms_restore_ { return 403; }` (seit 4.3.3 im Beispiel in [../../INSTALLATION.md](../../INSTALLATION.md)). Die mitgelieferte `.htaccess` sperrt sie unter Apache.
- Verschlüsselung einschalten, wenn Backups im Webroot liegen oder extern abgelegt werden; den Schlüssel getrennt sichern.
- Backups regelmäßig außerhalb des Servers sichern.
- Das Sicherheits-Audit bewertet das jüngste vollständige Backup (bis 7 Tage OK, bis 30 Tage Warnung, älter oder keines kritisch) und seit 4.0.0 Speicherort und Verschlüsselung (*Backup-Speicherort & Verschlüsselung*). Externe Hoster-Backups kann es nicht erkennen.

### Verwandte Dokumente

[UPDATES.md](UPDATES.md) · [../security/SECURITY-AUDIT.md](../security/SECURITY-AUDIT.md)
