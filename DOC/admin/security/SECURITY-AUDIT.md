# 365CMS Projektdokumentation | Admin: Sicherheits-Audit

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Route:** `/admin/security-audit` | **Capability:** `manage_settings` | **Core-Modul:** `security`

## English (summary)

`/admin/security-audit` (`CMS/admin/security-audit.php` → `CMS/admin/modules/security/SecurityAuditModule.php` → `CMS/admin/views/security/audit.php`) runs an on-demand configuration check of the installation (`run_audit`) and lists the latest 50 audit-log entries. `clear_log` deletes security audit entries older than 30 days. Each check reports `ok`, `warning` or `critical`. Since 4.0.0 the backup check recognises the backup directories written by *Werkzeuge → Backups* (before, it only looked for `backups/*.sql*` and reported existing backups as missing), `install.php` counts as safe while `config/install.lock` locks it, and file permissions are judged by the group/world write bits. Since 4.0.0 the check *Backup-Speicherort & Verschlüsselung* warns when backups lie unencrypted inside the web root (`CMS_BACKUP_PATH` unset), when encryption runs without a real key, and when old backups are still unencrypted or left behind in `CMS/backups/`. Since 4.3.3 it also warns about working directories of an aborted file restore in the CMS directory (`.365cms_restore_*`, `365cms_restore_*`). Since 4.3.4 the check *Gespeicherte Geheimnisse und Schlüsselring* counts the encrypted values (settings, TOTP secrets, webhook secrets) per key ID: warning while values still use a previous key, critical when a key is missing or (since 4.3.6) when no secure key is configured (no `CMS_ENCRYPTION_KEY` and placeholder `AUTH_KEY`/`SECURE_AUTH_KEY`; new secrets are then refused), OK (with the hint that `CMS_ENCRYPTION_KEYS_PREVIOUS` may be emptied) when everything uses the current key. Since 4.3.5 the check *Reste abgebrochener Updates* reports leftovers of aborted updates, rated like the preflight row `update_swap`: critical while the swap journal of a core update interrupted mid-swap exists (recover with `php CMS/update-recover.php`), warning for working directories `365cms_upd_stage_*` and `365cms_upd_backup_*` older than 6 hours (the next update cleans up staging leftovers; check rollback directories with content, then delete them). The check *Proxy/CDN vor dem Server* warns when the admin's own request came through an untrusted forwarding network (e.g. a hoster CDN), so that visitors would share rate limits and bans. Since 4.3.6 a leftover `.elfinder` folder in the upload directory (`CMS/uploads/` or a differently configured `UPLOAD_PATH`; thumbnails of the removed elFinder file manager, no longer delivered) is reported as a warning.

## Deutsch

### Prüfpunkte (`run_audit`)

| Prüfpunkt | Was geprüft wird |
|---|---|
| HTTPS aktiv | Aktuelle Anfrage über HTTPS (`HTTPS`, Port 443 oder die Proxy-Header `X-Forwarded-Proto`, `X-Forwarded-SSL`, `Front-End-Https`). Dashboard und `StatusService` verwenden seit 4.0.0 dieselbe Erkennung |
| PHP-Version | Seit 3.4.12 `ok` ab `Version::minimumPhp()` (8.4.1), `warning` ab 8.2 bis darunter, sonst `critical`. |
| `install.php` entfernt / gesperrt | OK, wenn der Installer gelöscht ist oder `config/install.lock` ihn sperrt (nur angemeldete Admins mit `manage_settings`, seit 4.3.6 mit MFA-Zwang und Passwortabfrage vor einer Neuinstallation); Warnung, wenn `install.php` ohne Sperrdatei vorhanden ist. Updates liefern `install.php` wieder mit aus |
| Debug-Modus | `CMS_DEBUG` in Produktion aus |
| Uploads-Schutz (.htaccess) | `CMS/uploads/.htaccess` vorhanden (siehe [../media/MEDIA.md](../media/MEDIA.md)) |
| Altbestand uploads/.elfinder | seit 4.3.6: Warnung, solange der Ordner `.elfinder` im Upload-Verzeichnis (`CMS/uploads/` oder ein abweichend gesetztes `UPLOAD_PATH`; Vorschaubilder des entfernten Dateimanagers elFinder) existiert. Die Meldung nennt den gefundenen Pfad. Die Dateien werden seit 4.3.6 nicht mehr ausgeliefert; der Ordner kann gelöscht werden |
| Passwort-Policy | Mindestlänge und Zeichenklassen aktiv |
| CSRF-Token-System | Token-Erzeugung und -Prüfung funktionsfähig |
| Content-Security-Policy | CSP-Header gesetzt |
| Trusted Types | CSP-Direktive für Trusted Types |
| Strict-Transport-Security | HSTS gemäß `CMS_HSTS_MODE` / `CMS_HSTS_MAX_AGE` |
| `.htaccess`-Sicherheits-Fallback | Schutzregeln im Webroot (max. 128 KB gelesen); seit 4.5.1 Warnung, wenn LiteSpeed eine `.htaccess` mit `setifempty` ohne eigenen Abschnitt auswertet |
| Letztes Backup | Jüngstes **vollständiges** lokales Backup im Backup-Verzeichnis (`backups/` bzw. `CMS_BACKUP_PATH`; Voll- und Datenbank-Backups mit Manifest, ältere Einzel-Dumps `database_*.sql[.gz]`): bis 7 Tage OK, bis 30 Tage Warnung, älter oder keines kritisch. Unvollständige Backups werden genannt, zählen aber nicht. Externe Hoster-Backups erkennt die Prüfung nicht |
| Backup-Speicherort & Verschlüsselung | Warnung, wenn Backups unverschlüsselt im Webroot liegen (nur `.htaccess`-Schutz, nginx/IIS ignorieren ihn), wenn die Verschlüsselung ohne echten Schlüssel läuft (Platzhalter in `config/app.php`), wenn bei aktiver Verschlüsselung ältere Backups unverschlüsselt im Webroot liegen oder nach dem Umstellen auf `CMS_BACKUP_PATH` noch Alt-Backups in `CMS/backups/` liegen; seit 4.3.3 auch, wenn im CMS-Verzeichnis Arbeitsverzeichnisse einer abgebrochenen Datei-Wiederherstellung liegen (alte Staging-Verzeichnisse, Rückfall-Verzeichnisse mit Inhalt); ist das Verzeichnis nicht nutzbar, ebenfalls Warnung. OK bei Speicherort außerhalb des Webroots oder verschlüsselten Backups (mit Hinweis, den Schlüssel getrennt zu sichern). Details: [../system-settings/BACKUP.md](../system-settings/BACKUP.md) |
| Gespeicherte Geheimnisse und Schlüsselring | Seit 4.3.4. Zählt die verschlüsselten Werte in der Datenbank (Einstellungen, TOTP-Secrets, Webhook-Geheimnisse) je Schlüssel-ID (`Security\StoredSecretKeyReport`, nur lesend). Warnung, solange Werte noch auf einem früheren Schlüssel liegen (`CMS_ENCRYPTION_KEYS_PREVIOUS` bzw. `AUTH_KEY`/`SECURE_AUTH_KEY` dann nicht ändern; die Umschlüsselung läuft beim nächsten Seitenaufruf); kritisch, wenn Werte einen Schlüssel brauchen, der nicht mehr konfiguriert ist; seit 4.3.6 ebenfalls kritisch (und damit auch im Systemstatus), wenn kein sicherer Schlüssel konfiguriert ist (kein `CMS_ENCRYPTION_KEY`, `AUTH_KEY`/`SECURE_AUTH_KEY` leer oder Platzhalter der Vorlage): Dann werden keine neuen Geheimnisse gespeichert; OK, wenn alles auf dem aktuellen Schlüssel liegt, mit dem Hinweis, dass PREVIOUS geleert werden kann, ältere verschlüsselte Backups den alten Schlüssel aber weiter brauchen. Ablauf: [../../core/SECURITY.md](../../core/SECURITY.md) |
| Reste abgebrochener Updates | Seit 4.3.5. Bewertung wie die Zeile `update_swap` der Vorprüfung: **kritisch**, solange das Tauschjournal `cache/.update-swap.json` eines mitten im Tausch abgebrochenen Core-Updates liegt (Behebung auf der Konsole mit `php CMS/update-recover.php`, erst Status, dann `--rollback` oder `--forward`); **Warnung** bei Arbeitsverzeichnissen abgebrochener Updates (`365cms_upd_stage_*`, `365cms_upd_backup_*` neben dem CMS-Verzeichnis bzw. unter `plugins/` und `themes/`), die älter als 6 Stunden sind und zu keinem Journal gehören. Das nächste Update räumt Staging-Reste auf und schiebt fehlende Plugins oder Themes zurück; Rollback-Verzeichnisse mit Inhalt nach Prüfung löschen. OK ohne Journal und ohne solche Reste. Ablauf: [../system-settings/UPDATES.md](../system-settings/UPDATES.md#abbruch-und-wiederherstellung) |
| Admin-Passwort-Hashes | Administratoren mit aktuellem Hash-Verfahren |
| Firewall Runtime aktiv | Kritisch, wenn `SecurityRuntimeService` nicht im Bootstrap verdrahtet ist; Warnung, solange `firewall_enabled` nicht `1` ist (Regeln und Request-Rate-Limit greifen dann nicht, Login-Sperren schon); sonst OK |
| AntiSpam Runtime aktiv | Kritisch bei fehlender Anbindung der Kommentare oder der integrierten Formulare (Formularmodul samt Kontaktformular: `FormSpamGuard` → zentrale AntiSpam-Auswertung). Warnung, solange `antispam_enabled` nicht `1` ist und Kommentare oder aktive Formulare Einsendungen annehmen. Das eingebaute Kontaktformular (`/kontakt`, `/contact`) zählt dabei als aktiv, auch wenn es noch nicht angelegt ist (das passiert erst beim ersten Aufruf der Seite oder der Formularverwaltung); das Audit legt es nicht an. Warnung auch, wenn ein aktives Formular schwach geschützt ist (Schutzstufe „niedrig“ = nur Honeypot, oder Rate-Limit 0); die Zeile nennt bis zu drei solche Formulare. OK mit Liste der aktiven Einzelprüfungen und der Zahl der Formulare mit eigenem Schutz (Honeypot, Mindestzeit, Rate-Limit). Sind schwach geschützte Formulare dabei, nennt die Zeile den Schutz je Formularzahl („Honeypot bei allen, Mindestzeit 3 s bei 2, Rate-Limit bei 1“) und schreibt die zentrale AntiSpam-Auswertung nur Formularen ab Stufe standard zu: Formulare mit Stufe „niedrig“ prüft `FormSpamGuard` nur per Honeypot, sie erreichen Mindestzeit, Rate-Limit und zentrale Auswertung nicht. Ein deaktivierter AntiSpam ist nur OK, wenn Kommentare global aus sind und kein Formular aktiv ist. Bis 4.3.5 prüfte die Zeile stattdessen ein Kontakt-Plugin, das seit 4.0 nicht mehr geladen wird, und meldete deshalb auch bei aktiven Formularen OK |
| Unerwartete Runtime-Fremdassets | Keine unbekannten externen Skripte/Styles |
| Editor.js Alt-Embeds gehärtet | Alte Embed-Blöcke ohne unsichere iframes |
| Proxy/CDN vor dem Server | Warnung, wenn die eigene Admin-Anfrage über ein nicht vertrauenswürdiges Weiterleitungs-Netz kam (z. B. das CDN eines Hosters): Dann teilen sich Besucher hinter derselben Edge-Adresse Rate-Limits und Sperren. Behebung: das Netz unter *Einstellungen → Firewall* („Proxy / CDN & Client-IP“) übernehmen oder `CMS_TRUSTED_PROXIES` setzen. OK, wenn die Anfrage direkt oder über einen vertrauenswürdigen Proxy kam; weitere protokollierte Netze werden nur gezählt (Header fremder Anfragen sind fälschbar). Details: [../../core/SECURITY.md](../../core/SECURITY.md#7a-client-ip-hinter-proxy-oder-cdn-trustedproxyservice-seit-350) |
| Dateien vorhanden / Berechtigungen | `config.php` (Pflicht) und `config/app.php`: Warnung, wenn Gruppe oder alle schreiben dürfen; der Modus wird angezeigt (z. B. `0644`). Schreibgeschützte Modi wie `0444` oder `0400` gelten als sicher |

Das Ergebnis zeigt Zähler (bestanden / Warnung / kritisch) und je Prüfpunkt einen Hinweis zur Behebung. Der Lauf selbst wird im Audit-Log festgehalten.

### Dateien gegen das Release prüfen (seit 4.4.3)

Jedes Paket enthält ab 4.4.3 die Datei `core/checksums.sha256` mit der Prüfsumme jeder ausgelieferten Datei. Die Karte „Dateien gegen das Release prüfen“ vergleicht die Installation damit, auf Knopfdruck (`verify_files`), täglich über den Cron und auf der Konsole mit `files:verify`.

| Befund | Bedeutung |
|---|---|
| Geändert | Inhalt weicht vom Release ab |
| Fehlt | Datei des Release ist nicht vorhanden; `install.php` und der Ordner `install/` dürfen fehlen |
| Gehört nicht zum Release | ausführbare Datei, `.htaccess` oder `.user.ini` in den Ordnern des Cores oder auf der obersten Ebene, die das Paket nicht enthält, oder eine Verknüpfung auf einen Ordner |
| Ausführbar im Upload-Ordner | PHP- oder andere Skriptdatei zwischen den Medien, eine `.user.ini`, eine `.htaccess`, die Dateien ausführbar macht, oder eine Verknüpfung auf einen Ordner |

Abweichungen erscheinen auch als Alarm `security.files_changed` ([MONITORING.md](../system-settings/MONITORING.md)), bei fremden ausführbaren Dateien als kritisch. Wer eine Datei bewusst angepasst hat, etwa die `.htaccess`, wählt sie aus und übernimmt sie (`accept_files`). Die Übernahme gilt für genau diesen Inhalt: Ändert sich die Datei erneut, meldet die Prüfung sie wieder. `reset_files` verwirft alle Übernahmen.

- **Nicht verglichen** werden mitgelieferte Plugins und Themes, die in einer anderen Version installiert oder gelöscht sind; die Karte nennt sie. Steht dort ein Plugin, das Du nicht selbst aktualisiert hast, prüfe es von Hand. Eigene Plugins und Themes, `config/`, `cache/`, `logs/` und `backups/` gehören nicht zum Release und werden nicht geprüft.
- **Keine Prüfsummenliste** haben Installationen aus dem Git. Dort zeigt `git status` Abweichungen.
- **Die Liste selbst** wird beim Prüfen auf Knopfdruck und mit `files:verify --online` mit dem Wert verglichen, den 365cms.de zu dieser Version veröffentlicht (`marketplace/core/365cms/checksums/<version>.txt`). Weicht sie ab, bleiben Befund und Alarm auch bei den täglichen Läufen stehen, bis die Liste ersetzt ist.
- **Grenze:** Wer Dateien des CMS ändern kann, kann auch die Prüfung selbst ändern. Bei einem Verdacht deshalb von außen prüfen: `core/checksums.sha256` aus dem Release-Paket in das CMS-Verzeichnis eines schreibgeschützten Abbilds legen und dort `sha256sum -c --quiet core/checksums.sha256` ausführen.

### Audit-Log

- Anzeige der letzten **50** Einträge aus dem Sicherheits-Audit-Log (`cms_audit_log`, Kategorie Sicherheit).
- Nennt ein Eintrag den alten und neuen Stand, zeigt ihn „Vorher und nachher“ (seit 4.6.1), etwa bei Zugriffsregeln.
- `clear_log` löscht Einträge älter als **30 Tage**.
- Vollständige Auswertung mit Filtern: `/admin/logs/security-audit`.

### Empfehlungen

1. Audit nach jeder Installation, jedem Update und jeder Server-Änderung ausführen.
2. Kritische Punkte sofort beheben (z. B. Backup erstellen, Debug aus, HTTPS erzwingen, `install.php` löschen, falls keine Sperrdatei existiert).
3. Warnungen bewerten und dokumentieren, falls bewusst akzeptiert.

### Verwandte Dokumente

[FIREWALL.md](FIREWALL.md) · [ANTISPAM.md](ANTISPAM.md) · [../system-settings/BACKUP.md](../system-settings/BACKUP.md) · [../../core/SECURITY.md](../../core/SECURITY.md) · [../PRUEF-CHECKLISTE.md](../PRUEF-CHECKLISTE.md)
