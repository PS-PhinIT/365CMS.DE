# 365CMS Audit 4.3.x (Sicherheit, Fehler, Best Practice)

> **Stand:** 2026-12-15 | **Prüfstand:** 4.3.0 / Schema v28 / `main` = `d9afc7d68`
> **Vorgänger:** Audit-Katalog 4.2.0 (`git show 7070b4eaf^:DOC_PLAN/audit/AUDIT-KATALOG-4.2.0.md`)
> **Umsetzung:** Arbeitspakete in Abschnitt 5; die sechs Befunde der Schwere „mittel“ sind umgesetzt (AP-431-01 … 06) und mit 4.3.1 ausgeliefert (20.12.2026, PR #216). Die Befunde „niedrig“ und die Hinweise sind mit 4.3.2 umgesetzt (AP-432-01 … 04, 22.12.2026, PR #220); die dabei für 4.4 vorgemerkten Teile, die offenen Fragen aus Abschnitt 7 und die fehlenden Testfälle sind mit 4.3.3 umgesetzt (AP-433-01 … 04, 27.12.2026)

## English (summary)

Read-only audit of 365CMS 4.3.0 in five areas: alerting (ALERT), console commands (CLI), the ops/console framework
(OPS), the 4.2 carry-over features implemented in 4.3.0 (REST) and a cross-cutting sweep of the existing code base
(QUER). 47 findings, of which 2 are duplicates: no critical or high finding, 6 medium, 23 low, 18 notes. Every medium
finding was re-checked against the code; all six hold. They are scheduled for 4.3.1 (work packages AP-431-01 …
AP-431-06), each with a regression test; all six packages are implemented (status 2026-12-15). Low findings and notes
are grouped into 4.3.2 packages. 4.3.3 (2026-12-27) implements the parts that 4.3.2 had deferred to 4.4, answers the open questions of section 7 and adds the missing tests (AP-433-01 … AP-433-04), still without a schema change.

## Deutsch

### 1. Auftrag und Vorgehen

Prüfung von 365CMS 4.3.0 auf **Sicherheit**, **Fehler** und **Best Practice**. Fünf Prüfbereiche liefen unabhängig
voneinander und nur lesend, ohne Datenbank und ohne Netz. Proben liefen als einzelne PHP-Skripte außerhalb des
Repositorys.

| Bereich | Umfang |
|---|---|
| ALERT | `Services/Alerts/*` (AlertService, Kanäle, Prüfer, Quellen), Seite *Monitoring → Alarme*, `alerts:*`, Plugin-Alarmtypen, Schema v28 `alert_state` |
| CLI | `CMS/cli.php`, `core/Cli/*`, alle 34 Befehle unter `core/Cli/Commands/` und die aufgerufenen Dienste |
| OPS | `core/Ops/*` (JobLock, Redactor, Preflight, RunResult, OpsContext), `Cli/Application`, `Cli/Output`, `Bootstrap` (OPcache-Marke), `update.php` |
| REST | in 4.3.0 umgesetzte Reste aus 4.2: LDAP an `/cms-login`, Zahlungen (W4.2/W4.3), Webhook-Ziele (W4.4), WXR-Import in Schritten, Community-Zähler |
| QUER | Bestandscode ohne die Bereiche oben: CSRF-Guard, SQL, XSS, Uploads, Member-IDOR, öffentliche Routen, Redirects, Sitzung, SSRF |

Grundlage für ALERT, CLI, OPS und REST war `git diff e96a19cb3 bc991d7fc -- CMS` (133 Dateien).

**Format eines Befunds:**
- ID `<BEREICH>-NN`;
- Schwere `kritisch | hoch | mittel | niedrig | Hinweis`;
- Art `Sicherheit | Fehler | Best Practice | Doku`;
- Fundstelle `Datei:Zeile`;
- Ablauf (Eingabe → Wirkung);
- Beleg;
- Vorschlag mit Regressionstest.

**Gegenprüfung:** Jeder Befund ab „mittel“ wurde am Code nachvollzogen; Abschnitt 3 nennt jeweils den Beleg. Nicht
gemeldet wurden die bewussten Entscheidungen D43-01 … D43-14 ([DECISIONS.md](DECISIONS.md)). Dazu gehören:
- Konsolenrecht = Betriebssystembenutzer;
- Passwörter nur über STDIN;
- unsignierte Pakete;
- kein Core-Update per Konsole;
- LDAP an `/cms-login`.

### 2. Ergebnis

| Bereich | kritisch | hoch | mittel | niedrig | Hinweis | Summe |
|---|---:|---:|---:|---:|---:|---:|
| ALERT | 0 | 0 | 1 | 4 | 3 | 8 |
| CLI | 0 | 0 | 1 | 7 | 4 | 12 |
| OPS | 0 | 0 | 0 | 6 | 7 | 13 |
| REST | 0 | 0 | 2 | 4 | 3 | 9 |
| QUER | 0 | 0 | 2 | 2 | 1 | 5 |
| **Summe** | **0** | **0** | **6** | **23** | **18** | **47** |

**Doppelt gemeldet:**
- CLI-08 = OPS-09: root-Sperre ohne POSIX.
- CLI-11 ≈ OPS-12: Echo bei der Passworteingabe.

Umgesetzt werden beide je einmal, unter der CLI-ID.

Verworfen wurde kein Befund. Zwei Einstufungen sind angepasst:
- QUER-02 bleibt „mittel“. Ein aktiviertes WYSIWYG-Profilfeld macht es zu „hoch“, deshalb kommt es trotzdem in 4.3.1.
- REST-01 bleibt „mittel“: Es braucht LDAP, offene Registrierung und eine abgeschaltete E-Mail-Bestätigung zugleich. Die Folge ist aber eine Kontoübernahme, deshalb steht es in 4.3.1 an erster Stelle.

### 3. Befunde der Schwere „mittel“ (gegengeprüft)

#### REST-01 · LDAP-Erstanmeldung übernimmt ein unbestätigtes lokales Konto über die E-Mail-Adresse

- **Art:** Sicherheit
- **Fundstelle:**
  - `CMS/core/Auth/LDAP/LdapAuthProvider.php:185-213`, `:514-518` (`mayAdoptByEmail`)
  - `CMS/core/Auth/AuthManager.php:270-281`
  - zum Vergleich `CMS/core/Auth/SSO/IdentityLinker.php:273-280`
- **Ablauf:**
  1. Voraussetzungen: LDAP ist eingerichtet, die Registrierung ist offen, die E-Mail-Bestätigung ist aus (Standard).
  2. Ein Angreifer registriert sich mit der Adresse eines Mitarbeiters und einem eigenen Passwort.
  3. Meldet sich der Mitarbeiter zum ersten Mal per LDAP an, findet `findExistingUser()` das Konto über die E-Mail. `mayAdoptByEmail()` prüft nur die Rolle und einen schon gesetzten DN.
  4. Das Konto wird übernommen: `ldap_dn` wird gesetzt, das Passwort des Angreifers bleibt gültig, und beide teilen sich das Konto.
- **Beleg:**
  - `return $linkedDn === '' && !in_array(… PRIVILEGED_ROLES …)`: Status, Bestätigung der Adresse und MFA-Rollen werden nicht geprüft.
  - Entra-SSO prüft in `IdentityLinker` `status = 'active'`, `isEmailVerified()` und die MFA-Rollen.
- **Umsetzung (AP-431-01):**
  - Übernahme nur bei aktivem Konto mit bestätigter Adresse, ohne privilegierte Rolle und ohne Rolle mit MFA-Zwang.
  - Bei einer Übernahme das lokale Passwort durch ein zufälliges ersetzen, damit andere Sitzungen enden.
  - Test: Ein unbestätigtes lokales Konto mit gleicher Adresse wird nicht zugeordnet und bekommt keinen `ldap_dn`. Ein bestätigtes wird übernommen, und sein altes Passwort gilt danach nicht mehr.
- **Stand:** umgesetzt (`25a460c88`). `mayAdoptByEmail()` verlangt leeren DN, Status `active`, bestätigte Adresse, keine privilegierte Rolle und keine Rolle mit MFA-Zwang. Bei der Übernahme wird das Passwort ersetzt; der Passwort-Fingerabdruck der Sitzung beendet bestehende Sitzungen. Tests: Suite `ldap-login` (OpenLDAP, Konten `frank` unbestätigt und `gina` bestätigt) und `security/login-flow.php`.

#### QUER-02 · `/api/media` (Editor.js) erlaubt jedem Mitglied mit `can_post` Datei-Uploads in öffentliche Ordner

- **Art:** Sicherheit
- **Fundstelle:**
  - `CMS/core/Services/EditorJs/EditorJsRequestGuard.php:17-44`
  - `CMS/core/Services/EditorJs/EditorJsMediaService.php:47-71`
  - `CMS/core/Services/EditorJs/EditorJsUploadService.php:47-92`, `:105-119`
  - `CMS/core/Services/MemberService.php:940` (`can_post` ist Standard)
- **Ablauf:**
  1. Ist im Mitgliederprofil ein WYSIWYG-Feld aktiv (etwa `bio`), enthält `/member/profile` ein Token `editorjs_media`.
  2. Mit diesem Token kann jedes Mitglied über `upload_file` PDF-, Office-, Archiv- und Videodateien bis 64M hochladen. Zulässig ist alles, was die Werkseinstellungen erlauben (siehe QUER-03).
  3. Als Ziel ist `editorjs/` oder ein frei gewählter Ordner `articles/<slug>/` möglich, beide direkt öffentlich abrufbar.
  4. `list_images` liefert die ganze Bildbibliothek, auch `import/` und Entwurfsordner.
  5. Die Mitgliederregeln aus `FileUploadService` (`member_uploads_enabled`, eigener Ordner, 5M, `member_allowed_types`) greifen hier nicht.
- **Beleg:**
  - Nach `isLoggedIn()` ist `empty($permissions['can_post'])` die einzige Hürde.
  - Delegierte Admin-Seiten (`DelegatedAdminAccess::PAGES`) nutzen Editor.js nicht. Konten, die kein Admin sind, sind damit stets Mitglieder.
- **Umsetzung (AP-431-02):**
  - Für Nicht-Admins nur `upload_image`, `fetch_image` und `fetch_link` zulassen.
  - Diese Uploads immer nach `editorjs/` legen, ohne `content_type`/`content_slug`, und nach den Mitgliederregeln prüfen: Bildtypen aus `member_allowed_types`, Größe `member_max_upload_size`.
  - `upload_file`, `upload_featured` und `list_images` nur für Admins.
  - Test: Ein Mitglied mit gültigem Token erhält bei `upload_file`, `upload_featured` und `list_images` 403. Bei `upload_image` mit `content_type=post` liegt die Datei unter `editorjs/`.
- **Stand:** umgesetzt (`f06f442ca`), neue Klasse `EditorJsMediaPolicy`. Abweichend vom Vorschlag: Uploads von Mitgliedern (`upload_image`, `fetch_image`) verlangen zusätzlich `member_uploads_enabled` und landen im eigenen Ordner `editorjs/user-<id>`; `fetch_link` bleibt erlaubt. Editor.js prüft gegen die gespeicherten Medien-Einstellungen (QUER-03). Test: `security/editorjs-media-access.php`.

#### QUER-01 · Wissensdatenbank zeigt geplante Beiträge öffentlich in „Verwandte Artikel“

- **Art:** Sicherheit (Vertraulichkeit vor Veröffentlichung)
- **Fundstelle:**
  - `CMS/core/Services/Knowledgebase/Repository/EntryRepository.php:316` (`getRelatedPosts()`)
  - `CMS/core/Services/Knowledgebase/Repository/EntryRepository.php:1657` (`getFallbackRelatedPosts()`)
  - Ausgabe `CMS/views/knowledgebase/single.php:127-163`
- **Ablauf:**
  - Ein geplanter Beitrag hat `status = 'published'` mit `published_at` in der Zukunft.
  - Beide Abfragen filtern nur auf den Status.
  - Der Rückfallzweig sortiert nach Datum absteigend, geplante Beiträge stehen also oben.
  - Anonyme Besucher sehen dadurch Titel, Slug, Kategorie und Datum.
- **Beleg:** Alle anderen öffentlichen Beitragsabfragen nutzen `cms_post_publication_where()`, etwa `ThemeRouter`, `SeoSitemapService`, `SearchService` und die Theme-Funktionen.
- **Umsetzung (AP-431-03):**
  - `cms_post_publication_where('p')` an beiden Stellen verwenden.
  - Ebenso in `MemberContentService` (QUER-04, gleiche Ursache).
  - Test: Ein geplanter Beitrag erscheint weder in `getRelatedPosts()` noch im Rückfallzweig noch in der Merkliste.
- **Stand:** umgesetzt (`6d9b37342`). Tests: neue Suite `content-visibility` (MariaDB, beide Abfragen der Wissensdatenbank) und Suite `member-area` (Merkliste).

#### CLI-01 · `backup:restore` verliert den Wartungsmodus mit dem Datenbank-Import

- **Art:** Fehler
- **Fundstelle:**
  - `CMS/core/Cli/Commands/BackupRestoreCommand.php:94-111`
  - `CMS/core/Services/BackupService.php:1100-1121` (Import vor Datei-Archiv)
  - `:394-396` (`DROP TABLE` je Tabelle)
- **Ablauf:**
  - Der Befehl setzt `maintenance_mode = 1` in `cms_settings`.
  - Der Dump löscht `cms_settings` und legt die Tabelle mit dem Stand der Sicherung neu an, meist `maintenance_mode = 0`.
  - Ab da laufen Website und `cron.php` wieder, während die Dateien noch eingespielt werden. Bei großen Uploads dauert das Minuten.
  - Besucher und Cron schreiben in diesem Fenster in einen Bestand, der als eingefroren gilt.
- **Beleg:** `AdminToolbarService::maintenanceActive()` liest `OptionStore` → `cms_settings`. Der Schalter wird erst nach `restoreBackup()` wieder geschrieben.
- **Umsetzung (AP-431-04):**
  - `BackupService::restoreBackup()` setzt nach dem Datenbank-Import den Schalter `maintenance_mode` wieder, wenn er vorher an war. Der Zustand wird vor dem Import gelesen.
  - Der Wartungszustand gilt damit lückenlos für Konsole und Admin-Seite.
  - Test: Vollsicherung mit `maintenance_mode = 0`, Wartung an, Wiederherstellung. Unmittelbar nach dem Import (Hook vor dem Datei-Archiv) ist der Schalter 1, nach dem Befehl der Ausgangszustand.
- **Stand:** umgesetzt (`53b6f3f09`). Zusätzlich hält `restoreBackup()` während des Datenbank-Imports die Update-Sperre `cache/.update.lock` (höchstens eine Stunde), damit Web, Cron und Konsole nicht in die halb importierte Datenbank schreiben. Neuer Hook `cms_backup_database_restored` nach dem Import, vor dem Datei-Archiv. Test: Suite `cli` (`backup:restore` mit Vollsicherung).

#### ALERT-01 · Eskalation nach Bestätigung bleibt bestätigt

- **Art:** Fehler
- **Fundstelle:**
  - `CMS/core/Services/Alerts/AlertService.php:545-551` (UPDATE der offenen Phase)
  - `:254-263` (`acknowledge()` verlangt `acknowledged_at IS NULL`)
  - Admin-Hinweis-Abfrage `WHERE acknowledged_at IS NULL`
- **Ablauf:**
  1. `disk.low` steht als `warning` an, ein Admin bestätigt ihn.
  2. Der Wert verschlechtert sich, der Alarm eskaliert auf `critical`.
  3. Die Eskalation stellt per Mail und Webhook zu, aber `acknowledged_at` bleibt gesetzt.
  4. Der kritische Alarm erscheint deshalb nicht als Admin-Hinweis und lässt sich nicht erneut bestätigen.
- **Umsetzung (AP-431-05):**
  - Das Eskalations-UPDATE setzt auch `acknowledged_at = NULL, acknowledged_by = NULL`.
  - Test: warning → bestätigen → critical: offen, unbestätigt, als Admin-Hinweis sichtbar, erneut bestätigbar.
- **Stand:** umgesetzt (`25a460c88`). Test: Suite `alerting`.

#### REST-02 · Zahlung nach Storno: Stripe-Abo läuft weiter, Folgeabbuchungen ohne Alarm

- **Art:** Fehler
- **Fundstelle:**
  - `CMS/core/Services/Payments/PaymentService.php:764-776` (`paidAfterCancel`)
  - `:613-617` (`renew` bei unbekanntem Abo)
  - `CMS/core/Services/Payments/StripeGateway.php:179-193`
- **Ablauf:**
  1. Ein Abo-Checkout mit asynchroner Zahlung (z. B. SEPA) legt bei Stripe schon das Abo an.
  2. Die Bestellung wird lokal storniert, und die Zahlung kommt danach an.
  3. `paidAfterCancel()` merkt nur Bestellung und Betrag vor; das Abo `sub_…` wird weder gespeichert noch beendet.
  4. Jede Folgeabbuchung endet in `renew()` als „Abo unbekannt.“, ohne Alarm. Der Kunde zahlt monatlich ohne Leistung.
- **Beleg:** Die Vormerkung enthält `order_id, order_number, provider, amount_cents, currency`, nicht `subscription_id`.
- **Umsetzung (AP-431-06):**
  - `subscription_id` vormerken und nach dem Commit beim Anbieter sofort beenden (`cancelRecurring`).
  - Ergebnis und Abo-ID in Alarmtext und Kontext aufnehmen.
  - Eine Verlängerung für ein unbekanntes Abo löst einen Alarm (warning) aus.
  - Test mit der Anbieter-Attrappe: Eine Zahlung mit `sub_X` für eine stornierte Bestellung führt zu genau einem Aufruf `cancelRecurring('sub_X')`. `invoice.paid` für ein unbekanntes Abo löst den Alarm aus.
- **Stand:** umgesetzt (`e3718fee5`). Der Alarm heißt `payment.unexpected_renewal:<abo>` (Abo-ID in Kleinbuchstaben) und gilt auch für gekündigte Abos; Bestätigen entwarnt ihn. Gehört die Abo-ID zu einem aktiven Abo hier, wird sie nicht beendet. Tests: Suiten `payments` und `alerting`.

### 4. Befunde „niedrig“ und Hinweise

Fundstellen beziehen sich auf `d9afc7d68`. Die Spalte *Paket* verweist auf Abschnitt 5.

#### 4.1 ALERT

| ID | Schwere | Fundstelle | Befund | Vorschlag | Paket |
|---|---|---|---|---|---|
| ALERT-02 | niedrig | `AlertService.php` (Titelprüfung vor Redaktion) | Die Längenprüfung des Titels läuft vor der Redaktion. Die Redaktion kann ihn über VARCHAR(150) verlängern; unter striktem `sql_mode` geht der Alarm dann verloren. | Erst redigieren, dann auf 150 Zeichen kürzen | AP-432-01 |
| ALERT-03 | niedrig | `AlertService::raise()` / `deliverDue` | Die Zustellung eines kritischen Alarms in `raise()` kann einen Webhook abschalten. Der verschachtelte Alarm `webhook.endpoint_disabled` wird dann vom Rekursionsschutz verworfen. | Nach `depth--` zustellen oder Core-Alarme in eine Warteschlange legen | AP-432-01 |
| ALERT-04 | niedrig | `SecurityAlertService::getConfiguration()` | Die Empfängerliste wird als Ganzes mit `FILTER_VALIDATE_EMAIL` geprüft. Ab zwei Adressen zeigt die Seite „Inaktiv“. | Normalisierte Empfängerliste prüfen | AP-432-01 |
| ALERT-05 | niedrig | `PluginManager::loadPlugins()` | Die automatische Deaktivierung eines Plugins löst `plugin:<slug>:*`-Alarme nicht auf. Verwaiste Alarme bleiben offen, die Aufbewahrung löscht sie nie. | Bei Auto-Deaktivierung auflösen; Aktion „Auflösen“ bzw. `alerts:resolve` | AP-432-01 |
| ALERT-06 | Hinweis | Mail-Budget | Das Budget wird nach dem Claim geprüft. Verworfene Mails werden nicht nachgeholt, und `critical` hat kein reserviertes Budget. | Budget vor dem Claim; Reserve für `critical` | AP-432-01 |
| ALERT-07 | Hinweis | `CMS_ADMIN_SYSTEM_MONITOR_ACTION_CAPABILITIES` | `save_monitoring_alerts` fehlt dort. `manage_alerts` wirkt praktisch nicht, weil die Seite `admin` verlangt. | Aktion eintragen, Doku angleichen | AP-432-01 |
| ALERT-08 | Hinweis/Doku | DATA-MODEL.md | Die Obergrenze von 1000 Zeilen (`alerts.state_full`) ist nicht umgesetzt. | Umsetzen oder aus der Doku streichen | AP-432-01 |

#### 4.2 CLI

| ID | Schwere | Fundstelle | Befund | Vorschlag | Paket |
|---|---|---|---|---|---|
| CLI-02 | niedrig | `BackupService.php:1092-1101`, `:1427-1446`, `:2990-3027` | Symlink-Teile einer Sicherung bestehen die Vorprüfung und scheitern erst nach dem Snapshot (halber Restore). Ein verschlüsselter Teil wird ungeprüft gelesen. | Eingrenzung per `realpath`/`is_link` vor der Prüfsumme; `readBackupRecord()` meldet `incomplete` | AP-432-02 |
| CLI-03 | niedrig | `Cli/Commands/UserLookup.php:38-42` | `--user=1001` gilt immer als ID. Ein numerischer Benutzername trifft dadurch ein anderes Konto, auch bei `user:mfa-reset`. | Beide Spalten abfragen; bei zwei Treffern Exit 2 `ambiguous_user` | AP-432-02 |
| CLI-04 | niedrig | `LoginLockoutService.php:34-55`, `UserUnlockCommand.php:139` | `user:unlock` löscht auch die IP-bezogenen Fehlversuche eines Angreifers gegen dieses Konto. | Standardmäßig nur kontobezogene Zeilen; IP-Zeilen nur mit `--ip` | AP-432-02 |
| CLI-05 | niedrig | `UserMfaResetCommand.php:58-64` | `user:mfa-reset` lässt Passkeys bestehen. Ein Passkey ohne UV meldet danach allein an. | Passkeys melden; `--revoke-passkeys`, `--end-sessions` | AP-432-02 |
| CLI-06 | niedrig | `StatusCommand.php:140-153` | `status` meldet `version_update_required` und einen Core-Downgrade bei gleichem Schema nicht. | `SchemaStatusCommand::describe()` mitnutzen | AP-432-02 |
| CLI-07 | niedrig | `DataRetentionService.php:256-269`, `RetentionRunCommand.php:65-77` | Eine nicht anlegbare Sperrdatei meldet Exit 75 `lock_active`. Automatisierungen wiederholen dann endlos. | `lock_unavailable` mit Exit 1 | AP-432-02 |
| CLI-08 (= OPS-09) | niedrig | `Cli/Application.php:665-669`, `Ops/OpsContext.php:81-88` | Ohne POSIX entfällt die root-Sperre still, und `os_user` nennt den Besitzer der Datei statt des ausführenden Benutzers. | Ohne POSIX Exit 4 ohne `--allow-root`; `os_user = unknown` | AP-432-03 |
| CLI-09 | Hinweis | `BackupRestoreCommand.php:94-142`, `BackupOffsiteHooks.php:24-26` | Die Wartung wird vor der Sperrprüfung eingeschaltet (kurzes Flackern). Der Rollback-Snapshot löst Offsite-Upload und Aufbewahrung aus. | Sperre vorher prüfen; Snapshot ohne Folgeaktionen | AP-432-02 |
| CLI-10 | Hinweis | `DiagnoseCommand.php:37-46` | `diagnose --output` schreibt auch in den Webroot; `chmod` erst nach dem Schreiben. | `umask(077)`; Ziele unter ABSPATH ablehnen | AP-432-02 |
| CLI-11 (≈ OPS-12) | Hinweis | `Cli/SecretInput.php:57-68`, `:397-409` | Ohne `shell_exec`/`stty` bleibt das Echo an, ohne Hinweis. Nach Strg+C bleibt das Terminal stumm. | Abbruch mit Exit 2 und Verweis auf `--password-stdin`; SIGINT-Handler | AP-432-03 |
| CLI-12 | Hinweis | `BackupCreateCommand.php:114-121`, `:262-267` | `backup:create --offsite` bei belegter Sperre meldet `offsite_failed`/1 statt `lock_active`/75. | Fehlercode durchreichen | AP-432-02 |

#### 4.3 OPS

| ID | Schwere | Fundstelle | Befund | Vorschlag | Paket |
|---|---|---|---|---|---|
| OPS-01 | niedrig | `Ops/JobLock.php:229-249`, `:298-301` | `JobLock` folgt Symlinks im Sperrverzeichnis: `acquire()`/`release()` überschreiben bzw. leeren das Ziel. Leserecht reicht, um eine Sperre per `LOCK_SH` zu blockieren. | `is_link` ablehnen, `fstat`/`lstat` vergleichen; fremde oder weltbeschreibbare Verzeichnisse ablehnen | AP-432-03 |
| OPS-02 | niedrig | `Ops/Redactor.php:167-169` | Der Redactor fällt hinter `Logger::maskInlineSecrets()` zurück: Unverändert bleiben `db_password=`, `client_secret=`, `?access_token=`, JSON-Schlüssel, `Authorization: Basic`, `redis://:pw@`. | Gemeinsame Musterfunktion; Regressionstest mit genau diesen Zeichenketten | AP-432-03 |
| OPS-03 | niedrig | `Cli/Output.php:136-188`, `UpdateCheckCommand.php:52` | Meldungen, Warnungen und Schlüssel gehen mit ANSI-/OSC-Escapes ins Terminal. `latest_version` aus der Update-Quelle wird ungeprüft angezeigt. | `Output::clean()` für alle Textkanäle; Version per Regex prüfen | AP-432-03 |
| OPS-04 | niedrig | `Cli/Application.php:405-413` | Ein unbekanntes `preflightProfile()` eines Plugin-Befehls führt zu Fatal 255, ohne JSON und ohne Audit. | Profil in `PluginCommands::validate()` prüfen; Vorprüfung und Audit-Metadaten ins `try` | AP-432-03 |
| OPS-05 | niedrig | `CMS/cli.php:13-16` | Mit einem Nicht-CLI-Binary (`php-cgi` im Cron) endet `cli.php` stumm mit Exit 0. | Ohne `REQUEST_METHOD` STDERR-Zeile und Exit 1 | AP-432-03 |
| OPS-06 | niedrig | `Bootstrap.php:116-125` | Die OPcache-Marke wird gelöscht, bevor ein Reset möglich ist. Ohne OPcache oder mit `restrict_api` gilt sie als erledigt. | Ergebnis von `opcache_reset()` auswerten und in `status` zeigen | AP-432-03 |
| OPS-07 | Hinweis/Doku | WORKER-PREFLIGHT, SECURITY-PRIVACY C3, D43-06 | `check` prüft Gruppe und Rechte von `cache/locks/` und die Besitzer von `cache/`, `uploads/`, `backups/` nicht. Es fehlen außerdem die NFS-Warnung und der Alarm `ops.lock_overdue`. | Prüfungen ergänzen oder Spezifikation angleichen | AP-432-03 |
| OPS-08 | Hinweis | `Ops/Preflight.php:77-80` | Die Meldung sagt „Fehlerprotokoll prüfen“, die Ausnahme wird aber nicht protokolliert. | Ausnahme protokollieren | AP-432-03 |
| OPS-10 | Hinweis/Doku | `update.php:29-57` | Der Alias `php update.php` prüft weder `.update.lock` noch root noch die Vorprüfung `schema`. | Schutz angleichen oder Doku „Alias“ präzisieren | AP-432-03 |
| OPS-11 | Hinweis | `Ops/RunResult.php:304-312` | `update_in_progress` aus der Vorprüfung ergibt Exit 3 statt 75. | Auf `BUSY` abbilden | AP-432-03 |
| OPS-13 | Hinweis | `Ops/JobLock.php` | Sperrdateien mit dynamischen Namen (`cms-importer-<log_id>`) sammeln sich in `cache/locks/`. | Aufräumen alter, freier Sperrdateien in der Aufbewahrung | AP-432-03 |

#### 4.4 REST

| ID | Schwere | Fundstelle | Befund | Vorschlag | Paket |
|---|---|---|---|---|---|
| REST-03 | niedrig | `LdapAuthProvider.php:187-226` | (a) Ein gleicher lokaler Benutzername lässt den INSERT mit Fehler 500 scheitern, ohne Audit. (b) Ein im AD verschobener DN sperrt das Konto aus. | (a) eindeutiger Benutzername wie `IdentityLinker::uniqueUsername()`; (b) Zuordnung über `objectGUID`/`entryUUID` | AP-432-04 |
| REST-04 | niedrig | `LdapAuthProvider.php:91-108` | Bekannte Verzeichnisnamen sind an der Antwortzeit erkennbar (zwei zusätzliche Binds). | Dummy-Bind oder Mindestdauer | AP-432-04 |
| REST-05 | niedrig | `Auth.php:446-471`, `:1311-1372` | Dritte können über `/cms-login` Verzeichniskonten in die AD-Sperre treiben. | Harte, IP-unabhängige Grenze je LDAP-Konto; Doku-Hinweis | AP-432-04 |
| REST-06 | niedrig | `plugins/cms-importer/includes/class-importer.php:365-377` | Eintrag und Position werden nicht atomar gespeichert. Ohne „Duplikate überspringen“ entsteht bei Abbruch eine Dublette. | Gemeinsame Transaktion oder Quellzuordnung immer prüfen | AP-432-04 |
| REST-07 | Hinweis | `Payments/InvoiceService.php:1285` | Der Leistungszeitraum zieht 86400 s statt eines Kalendertags ab und ist zu Beginn der Sommerzeit einen Tag zu kurz. | `->modify('-1 day')` | AP-432-04 |
| REST-08 | Hinweis | `Http/Client.php:386-423` | `fec0::/10` (IPv6 site-local) gilt als öffentlich. | Bereich ergänzen | AP-432-04 |
| REST-09 | Hinweis | `plugins/cms-importer/includes/class-admin.php:1189-1197` | Die DOCTYPE-Sperre prüft nur die ersten 256 KiB; das lässt sich umgehen, ist aber ohne Auswirkung. | DOCTYPE strukturell prüfen | AP-432-04 |

#### 4.5 QUER

| ID | Schwere | Fundstelle | Befund | Vorschlag | Paket |
|---|---|---|---|---|---|
| QUER-03 | niedrig | `EditorJsUploadService.php:114-119`, `MediaService.php:314-336`, `:616-622` | Editor.js-Uploads prüfen gegen die Werkseinstellungen statt gegen die gespeicherten Medien-Einstellungen (Typen, Größe). | Gespeicherte Einstellungen einmischen | AP-431-02 |
| QUER-04 | niedrig | `MemberContentService.php:56`, `:130`, `:214-219` | Die Merkliste nimmt geplante Beiträge auf und zeigt Titel und Permalink. | `cms_post_publication_where()` | AP-431-03 |
| QUER-05 | Hinweis | `Services/ElfinderService.php:31-85` | Ungenutzter elFinder-Connector ohne Zugriffs-, CSRF- und Upload-Prüfung. | Entfernen oder absichern | AP-432-04 |

### 5. Arbeitspakete

#### 4.3.1 (Befunde „mittel“ und gleiche Ursachen)

| Paket | Befunde | Inhalt | Test | Stand |
|---|---|---|---|---|
| AP-431-01 | REST-01 | LDAP-Übernahme über E-Mail nur für aktive, bestätigte, unprivilegierte Konten ohne MFA-Zwang; Passwort bei Übernahme ersetzen | Suiten `ldap-login`, `security` | umgesetzt |
| AP-431-02 | QUER-02, QUER-03 | `/api/media` für Nicht-Admins nur Bilder nach `editorjs/` mit Mitgliederregeln; `upload_file`, `upload_featured`, `list_images` nur Admins; gespeicherte Medien-Einstellungen für Editor.js | Suite `security` (`editorjs-media-access.php`) | umgesetzt |
| AP-431-03 | QUER-01, QUER-04 | Veröffentlichungsfilter in Wissensdatenbank und Merkliste | Suiten `content-visibility`, `member-area` | umgesetzt |
| AP-431-04 | CLI-01 | Wartungsschalter nach dem Datenbank-Import wiederherstellen | Suite `cli` (`backup:restore`) | umgesetzt |
| AP-431-05 | ALERT-01 | Eskalation setzt die Bestätigung zurück | Suite `alerting` | umgesetzt |
| AP-431-06 | REST-02 | Abo nach Zahlung trotz Storno beim Anbieter beenden; Alarm für Verlängerung eines unbekannten Abos | Suiten `payments`, `alerting` | umgesetzt |

#### 4.3.2 (Sammelpakete „niedrig“ und Hinweise)

Vor der Umsetzung wurde jeder Befund am Stand `184d8ca6b` erneut geprüft; alle 37 bestehen. Jeder Befund hat einen Regressionstest, der ohne die Änderung scheitert.

| Paket | Befunde | Inhalt | Test | Stand |
|---|---|---|---|---|
| AP-432-01 | ALERT-02 … ALERT-08 | Titel und Text nach der Redaktion kürzen; sofortige Webhook-Zustellung nach dem Alarm (`AlertService::afterDispatch()`, intern); Empfängerliste der Security-Alarmierung; Entwarnung bei automatischer Plugin-Deaktivierung; Reserve für `critical` (ein Viertel des Budgets, innerhalb der Grenze); `manage_alerts` für „E-Mail und Schwellen“; Obergrenze 1 000 Zeilen für neue `plugin:*`-Schlüssel | Suite `alerting` | umgesetzt |
| AP-432-02 | CLI-02 … CLI-07, CLI-09, CLI-10, CLI-12 | Symlink-Teile einer Sicherung unvollständig; `--user` sucht ID und Benutzernamen (`ambiguous_user`); `user:unlock --ip=<adresse>`, Feld `per_address_attempts_kept`; `user:mfa-reset` mit `--revoke-passkeys`, `--end-sessions`; `status` mit Versionsstand und Downgrade; `lock_unavailable` bei der Aufbewahrung; Restore prüft die Sperre vor der Wartung, Rollback-Snapshot ohne Offsite (`rollback_for`); `diagnose --output` außerhalb des CMS, 0600, Inode-Prüfung; `lock_active` bei `backup:create --offsite` | Suiten `cli`, `ops`, `backup-restore`, `s3-backup` | umgesetzt |
| AP-432-03 | CLI-08/OPS-09, CLI-11/OPS-12, OPS-01 … OPS-08, OPS-10, OPS-11, OPS-13 | root-Erkennung ohne posix über `/proc`, sonst `root_unknown`; Passworteingabe im Terminal ohne Echo, nach Strg+C ohne stummes Terminal (`input_aborted`), ohne abschaltbares Echo kein Passwort (`echo_unavailable`, Exit 2); JobLock lehnt Symlinks, harte Links und Nicht-Dateien ab, 0660; gemeinsame Maskierung (`Logger::maskCredentialsInText()`); `Output::clean()`, Versionsprüfung in `update:check`; Profilprüfung bei Plugin-Befehlen; `cli.php` unter falscher SAPI Exit 1; Ergebnis des OPcache-Resets; `check` mit Sperrverzeichnis (blockiert bei `lock_dir_unusable`), Rechten, NFS, Besitzern; Log-Kanal `preflight`; `update.php` prüft die Update-Sperre; `busy` bei laufendem Update; Löschfrist `lock_files` | Suiten `cli`, `ops`, `security` | umgesetzt; OPS-10 teilweise (Rest in AP-433-02) |
| AP-432-04 | REST-03 … REST-09, QUER-05 | eindeutiger lokaler Benutzername bei LDAP, abgefangene Kontoanlage; Ausgleichs-Bind für unbekannte Namen; Sperre je Verzeichniskonto (`LDAP_LOCKOUT_THRESHOLD`, `LDAP_LOCKOUT_WINDOW`), gesperrte Versuche zählen im IP-Limit; Importer prüft die Zuordnung auch ohne „Duplikate überspringen“ (cms-importer 3.2.1); Leistungszeitraum kalendarisch; `fec0::/10` privat; DOCTYPE strukturell; elFinder-Connector entfernt | Suiten `ldap-login` (OpenLDAP-Teil in CI), `security`, `importer-steps`, `invoices`, `cli` | umgesetzt; REST-03 und REST-06 teilweise (Rest in AP-433-03) |

Entscheidungen in 4.3.2:

- ALERT-06: Die Reserve liegt innerhalb von `alerts.max_mails_per_hour`. „Budget vor dem Claim“ abgelehnt, weil sonst Admin-Hinweis und Webhook ausfielen. Verworfene Mails werden nicht nachgeholt.
- CLI-04: nur die Wert-Option `--ip=<adresse>`, kein Schalter, der alle Adressen freigäbe.
- CLI-05: Passkeys werden nur auf Wunsch entfernt, standardmäßig gemeldet (in 4.3.3 geändert: standardmäßig entfernt).
- CLI-08: Unter Linux ohne posix liest die Konsole die Benutzerkennung aus `/proc/self/status`; `root_unknown` nur, wenn auch das nicht geht.
- OPS-01: Ein für alle beschreibbares Sperrverzeichnis meldet `check` als Hinweis `lock_permissions`; abgelehnt wird es nicht (in 4.3.3 geändert: abgelehnt, `lock_dir_insecure`).
- OPS-07: kein Alarm `ops.lock_overdue`; `check` meldet überfällige Sperren als Hinweis `lock_overdue` (in 4.3.3 ergänzt: Alarm `ops.lock_overdue:<name>`).
- REST-05: Die Sperre je Verzeichniskonto ist standardmäßig an (3 Fehlversuche, 30 Minuten). Sie ersetzt „bewusst keine harte Sperre“. Restkanäle: Schreibweisen teilen sich bei bekannten Einträgen einen Zähler; Dritte können die CMS-Anmeldung eines Kontos mit 3 Anfragen je 30 Minuten blockiert halten; `user:unlock` erreicht nur Verzeichniskonten mit lokalem Konto (in 4.3.3 behoben: `user:unlock --ldap`).

Für 4.4 vorgemerkt, mit 4.3.3 umgesetzt:

- ~~ALERT-05: `alerts:resolve` bzw. „Entwarnen“ für Alarme, die vor 4.3.2 verwaist sind~~ (AP-433-01);
- ~~CLI-05: Passkeys bei `user:mfa-reset` standardmäßig entfernen (`--keep-passkeys`)~~ (AP-433-01);
- ~~CLI-06: Prüfer `schema.pending` meldet auch einen offenen Versionsstand~~ (AP-433-01);
- ~~OPS-01: harte Ablehnung eines für alle beschreibbaren Sperrverzeichnisses, mit Ankündigung~~ (AP-433-02);
- ~~OPS-07: Alarm `ops.lock_overdue:<name>`~~ (AP-433-02);
- ~~OPS-10: root-Sperre und Vorprüfung `schema` in `update.php`, mit Ankündigung~~ (AP-433-02);
- ~~OPS-13: Sperrdateien nur löschen, wenn sie von 365CMS stammen~~ (AP-433-02);
- ~~REST-03 (b): Zuordnung über objectGUID/entryUUID statt DN~~ (AP-433-03);
- ~~REST-05: `user:unlock --ldap=<name|DN>` für gesperrte erste Anmeldungen~~ (AP-433-03);
- ~~REST-06 (B): Inhalt und Zuordnung des Imports atomar speichern~~ (AP-433-03).

#### 4.3.3 (restliche Punkte, offene Fragen, fehlende Tests)

Vor der Umsetzung wurde jeder Punkt am Stand `0e497c80a` (4.3.2) erneut geprüft; alle bestehen. Je Punkt gab es einen Entwurf und eine Gegenprüfung, nach der Umsetzung je Paket eine Prüfung mit Gegenproben (Test scheitert ohne die Änderung). Kein Schema-Update (v28).

| Paket | Punkte | Inhalt | Test | Stand |
|---|---|---|---|---|
| AP-433-01 | ALERT-05, CLI-05, CLI-06, F7-3 | `alerts:resolve` und „Entwarnen“ (entwarnt und bestätigt, Audit `alerts.resolved_manually`, `resolve()` liefert `bool`); `user:mfa-reset` entfernt Passkeys standardmäßig, `--keep-passkeys`; `schema.pending` über `DatabaseUpdateRunner::updateState()` (Versionsstand, unvollständiges Schema, Downgrade); `Cli\OutputCapture` fängt Ausgaben neben `Output` ab (`data.captured_output`, `CMS_CLI_STRAY_OUTPUT`) | Suiten `alerting`, `cli` | umgesetzt |
| AP-433-02 | OPS-01, OPS-07, OPS-10, OPS-13, F7-1, F7-2 | für alle beschreibbares Sperrverzeichnis abgelehnt (`lock_dir_insecure`, `CMS_LOCK_ALLOW_WORLD_WRITABLE`), an allen Aufrufstellen von `JobLock::acquire()` abgefangen; Alarm `ops.lock_overdue:<name>` (`alerts.lock_overdue_percent`); `update.php` mit root-Sperre vor dem Öffnen der Datenbank und Vorprüfung `schema`; Löschfrist `lock_files` nur für erkennbare Sperrdateien (`JobLock::registerName()`); Wiederherstellung nimmt die Sperre `schema`; Start-Migration und Reparatur in *System → Diagnose (Datenbank)* unter `schema` (`CMS_SCHEMA_BOOTSTRAP_LOCK`) | Suiten `ops`, `cli`, `alerting`, `schema-upgrade`, `backup-restore` | umgesetzt |
| AP-433-03 | REST-03 (b), REST-05, REST-06 (B), F7-7 | Zuordnung über `objectGUID`/`entryUUID` (`user_meta.ldap_guid`, `LDAP_UID_ATTRIBUTE`), wiederverwendeter DN wird vom alten Konto gelöst; `user:unlock --ldap=<name|DN>`; eine Transaktion je Importeintrag (cms-importer 3.2.2); Erstattung und Folgebestellung nach `paid_at`, `paid_at` bei manuellem „bezahlt“ | Suiten `ldap-login` (OpenLDAP-Teil), `cli`, `importer-steps`, `payments` | umgesetzt |
| AP-433-04 | F7-4, F7-8, Testfälle | Arbeitsverzeichnisse der Datei-Wiederherstellung versteckt, 0700, `.htaccess`/`index.html` ab dem Anlegen, Apache- und nginx-Regel, Aufräumen ohne Löschen von Live-Daten, Meldung im Admin und im Sicherheits-Audit; Hinweis „Community-Zähler neu berechnen“ nach Update von < 4.3.0 (`CMS_COMMUNITY_RECOUNT_HINT`); Tests `search:reindex`-Wiederaufnahme und `webhooks:deliver` ∥ `cron:run` gegen MariaDB | Suiten `backup-restore`, `security`, `community-db`, `community-admin`, `cli` | umgesetzt |

Entscheidungen in 4.3.3:

- Jede Verhaltensänderung hat eine Upgrade-Notiz in `RELEASE/README-4.3.3.md` (seit 47c15ed05 nicht mehr unter `RELEASE/`: `git show 47c15ed05^:RELEASE/README-4.3.3.md`); einen Notausgang (Option oder Konstante) haben alle außer `schema.pending` (die Warnung endet mit dem Datenbank-Update), der Vorprüfung `schema` in `update.php` (wie bei `cli.php schema:update`) und der engeren Löschfrist `lock_files`.
- REST-03 (b): Der Sperrschlüssel je Verzeichniskonto bleibt DN-basiert (Rückfall auf den Namen), damit `user:unlock --ldap` ihn ohne Kennung findet. Teil 6 des Entwurfs (Schlüssel über die Kennung) entfällt.
- ALERT-05: Die Entwarnungsmail folgt der bestehenden Regel (`alerts.send_resolved`), keine neue Option.
- F7-3: Grenzen dokumentiert (Plugin schließt den Puffer selbst, `fwrite(STDOUT)`, `exit`).
- F7-2: Ist die Sperrdatei nicht anlegbar, migriert der Start ohne Sperre wie bis 4.3.2 (Verfügbarkeit vor Ausschluss).

Restpunkte nach 4.3.3 (bewusst offen oder Sache des Betriebs):

- ~~REPAIR/OPTIMIZE TABLE im *Performance*-Modul (`SystemService`) laufen weiter ohne Sperre `schema`.~~ Erledigt mit 4.3.4 (AP-434-05): Performance-Modul (Sperre vor Vorschau und Snapshot), *Diagnose → Datenbank optimieren* (NEW-UM-01), `SystemService` und `StatusService` unter `schema`; gemeinsamer Helfer `MigrationManager::acquireSchemaLockForAction()`.
- Der Abgleich über die E-Mail-Adresse bleibt für Konten ohne LDAP-Verknüpfung; Betreiber sollten Benutzern das Ändern des eigenen Attributs `mail` per ACL verwehren.
- Importer auf MyISAM-Tabellen: keine Rücknahme; ein Eintrag ohne Zuordnung zählt als Fehler.
- ~~Neu gefunden, außerhalb des Audits: Starten zwei Prozesse gleichzeitig gegen eine frische Datenbank, legt `SchemaManager::createDefaultAdmin()` zweimal einen Admin an und überschreibt `admin-credentials.txt`.~~ Richtiggestellt und erledigt mit 4.3.4 (AP-434-05): Zwei Boots legen wegen UNIQUE(`username`) nie zwei Admins an, aber der unterlegene Prozess schrieb trotzdem eine `admin-credentials.txt` mit einem Passwort ohne Konto; jetzt schreibt nur der Prozess mit gelungenem `INSERT` (atomar, 0600). Zwei Admins entstanden nur über den Installer (Schritt 5 schrieb `config/app.php` vor Tabellen und Admin, ein gleichzeitiger Request legte `admin` an, NEW-UM-03); Schritt 5 hält jetzt die Sperre `schema`.
- Neu gefunden, außerhalb des Audits: Die Systemhinweise der Admin-Seitenleiste (`AdminNoticeService`) liegen 5 Minuten unter einem gemeinsamen Cache-Schlüssel für alle Konten. Prüfungen mit Rechteabfrage (Community-Warteschlange, Community-Zähler) gelten daher für das Konto, das die Liste zuerst aufbaut: Ein Konto ohne das Recht kann den Hinweis sehen, eines mit Recht ihn bis zu 5 Minuten nicht. Die Wirkung ist begrenzt, weil der Abruf selbst `manage_system` verlangt. **Erledigt mit 4.3.5:** Rechteprüfung außerhalb des Caches (Filter je Hinweis bei der Ausgabe), Test mit zwei Konten in der Suite `community-admin`.

#### Fehlende Testfälle

Diese Testfälle fehlen bisher; sie gehören in die jeweiligen Pakete.

- **Sicherung:**
  - ~~`backup:restore` mit Vollsicherung inklusive Datei-Archiv~~ (mit AP-431-04 ergänzt);
  - ~~Symlink- und verschlüsselte Teile~~ (AP-432-02);
  - ~~Wiederherstellung bei belegter Sperre~~ (AP-432-02).
- **Konten und Status:**
  - ~~numerischer Benutzername~~ (AP-432-02);
  - ~~`user:unlock` mit Zeilen fremder IPs~~ (AP-432-02);
  - ~~`user:mfa-reset` mit Passkey~~ (AP-432-02);
  - ~~`status` bei ausstehender Version~~ (AP-432-02).
- **Nebenläufigkeit und Wiederaufnahme:**
  - ~~`community:recount` parallel zu Antworten~~ (schon seit 4.3.0 durch den Abschnitt `counters-recount-race` der Suite `community-db` abgedeckt, in AP-433-04 bestätigt);
  - ~~`webhooks:deliver` parallel zu `cron:run`~~ (AP-433-04);
  - ~~Wiederaufnahme von `search:reindex` auf MariaDB~~ (AP-433-04).
- ~~**Redactor:** Muster aus OPS-02~~ (AP-432-03).

### 6. Geprüft ohne Befund (Auszug)

- **Konsole:**
  - Die SAPI-Sperre in `cli.php` steht vor Update-Sperre und Konfiguration; Web-SAPIs, `cli-server` und `phpdbg` erhalten 404 ohne Inhalt.
  - Einen Konsolenkontext kann das Web nicht vortäuschen.
  - Die root-Prüfung läuft vor Bestätigung und Boot, auch für Plugin-Befehle.
  - Das Audit wird genau einmal geschrieben, sensible Optionen erscheinen als `[entfernt]`.
  - Optionsprüfung: Unbekanntes und Negatives wird abgewiesen, Grenzen, Muster und Sicherungsnamen sind ohne Traversal.
- **Sicherung und Schema:**
  - Prüfsumme und Entschlüsselung laufen vor dem Snapshot, mit Rückfall bei gescheitertem Import.
  - `schema:update`: Doppellauf 75, Downgrade 3, nach Fehlern wiederholbar.
- **Benutzer und Zähler:**
  - Passwörter nur über STDIN, mit Passwort-Richtlinie und Verlauf; andere Sitzungen enden über den Passwort-Fingerprint.
  - `community:recount`: Sperrreihenfolge wie in den Diensten, Deadlock-Wiederholung, `--dry-run` schreibt nichts.
- **JobLock und Redactor:**
  - JobLock ohne `unlink` (kein Inode-Wettlauf), nach SIGKILL frei; Sperrnamen nicht aus Eingaben.
  - Redactor ohne ReDoS bis 4 MB.
- **Alarme:** Entprellung, Eskalation per bedingtem UPDATE, Rekursionsschutz, Redaktion von Titel und Text, Mail- und Webhook-Kanal, Plugin-Alarmtypen und Aufbewahrung.
- **LDAP:**
  - Filter-Maskierung nach RFC 4515, keine DN-Injection, leeres Passwort und anonymer Bind abgewiesen.
  - Gleiche Meldung für unbekannten Namen und falsches Passwort, gemeinsames IP-Limit, Zeitlimits.
  - Deaktivierte Konten vor MFA abgewiesen, Session-ID wird neu erzeugt.
- **Webhooks und Zahlungen:**
  - Webhook-SSRF: nur HTTPS, DNS-Pinning, keine Weiterleitungen; private, mapped, NAT64 und 6to4 abgewiesen.
  - Stripe `livemode`, Idempotenz über `provider_event_id`, `BillingCycle` an Monatsende und im Schaltjahr.
  - dompdf-Umbruch.
- **Importer:** nur für Admins, `realpath`-Prüfung, JobLock, Zeitbudget, Bildabruf mit SSRF-Schutz.
- **Bestand (QUER):**
  - Zentraler CSRF-Guard und Ausnahmeliste.
  - SQL: Sortierung und Limit aus Whitelists, Platzhalter in `IN (…)`.
  - XSS im Theme und in den Mitgliedervorlagen, JSON mit `JSON_HEX_TAG`.
  - Uploads: Endungs-Whitelist, SVG-Sperre, MIME-Prüfung; `MediaDeliveryService` mit `realpath`.
  - Member-IDOR, öffentliche Routen, Redirects und Host.
  - Passwort-Reset (256 Bit, gehasht, atomar).
  - `Http\Client`-SSRF, kein `eval`, `unserialize` nur ohne Klassen.
  - `ABSPATH`-Sperre in direkt aufrufbaren Dateien.

### 7. Offene Fragen

Bis auf die Sperrrichtlinie im Verzeichnis sind die Fragen mit 4.3.3 beantwortet. Code, Tests und Changelog nennen sie in der Reihenfolge dieses Abschnitts F7-1 … F7-8 (F7-5 ist die Frage zu REST-01, F7-6 die zur Sperrrichtlinie).

- **Nebenläufigkeit:**
  - ~~`backup:restore` (Sperre `backup`) und `schema:update` (Sperre `schema`) schließen sich nicht aus. Soll ein Schema-Update während eines Imports ausgeschlossen werden?~~ Ja: Die Wiederherstellung nimmt seit 4.3.3 auch die Sperre `schema` (F7-1, AP-433-02).
  - ~~`MigrationManager::run()` aus dem Bootstrap und die Tabellenreparatur in *System → Info* laufen ohne die Sperre `schema`.~~ Seit 4.3.3 unter `schema` (F7-2, AP-433-02); REPAIR/OPTIMIZE im *Performance*-Modul seit 4.3.4 ebenfalls.
- **Konsole:**
  - ~~Geben Plugins im Modus `cli` etwas auf STDOUT aus? Dann wäre `--json` nicht mehr genau ein Objekt.~~ Seit 4.3.3 fängt `Cli\OutputCapture` solche Ausgaben ab (F7-3, AP-433-01).
- **Sicherung:**
  - ~~`restoreFilesArchive()` entpackt nach `ABSPATH/365cms_restore_stage_<zufall>` im Webroot. Sperrt der Webserver diesen Ordner?~~ Nein, bis 4.3.2 nicht. Seit 4.3.3 versteckt, 0700, `.htaccess`/`index.html` ab dem Anlegen, Apache- und nginx-Regel, Reste werden aufgeräumt bzw. gemeldet (F7-4, AP-433-04).
- **Benutzer und LDAP:**
  - ~~REST-01 über das Verzeichnis: Dürfen Benutzer ihr `mail`-Attribut selbst ändern?~~ Mit der Zuordnung über `objectGUID`/`entryUUID` (REST-03 b, AP-433-03) übernimmt ein Verzeichniseintrag kein Konto mehr, das schon mit einem anderen Eintrag verknüpft ist. Für noch nicht verknüpfte Konten bleibt der Abgleich über die Adresse; Empfehlung an die Betreiber: Schreibrecht auf `mail` nur für Administratoren.
  - Welche Sperrrichtlinie im Verzeichnis erwarten die Betreiber (REST-05)? Bleibt Frage an den Betrieb; die CMS-Schwelle (`LDAP_LOCKOUT_THRESHOLD`) soll unter der Sperrschwelle des Verzeichnisses liegen.
- **Zahlungen:**
  - ~~Erstattung: Eine Bestellung gilt nach der ID als „neuer“, nicht nach `paid_at`.~~ Ja, das war möglich; seit 4.3.3 zählt die Zahlungszeit (F7-7, AP-433-03).
- **Community:**
  - ~~Wird nach dem Update auf `community:recount` hingewiesen?~~ Seit 4.3.3 in `status`, als Systemhinweis und in der Community-Übersicht nach einem Update von < 4.3.0 (F7-8, AP-433-04).
