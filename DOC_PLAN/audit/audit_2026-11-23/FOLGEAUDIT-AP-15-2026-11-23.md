# AP-15 – Best Practice und Codequalität (Version 4.2.15)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe; Maßstab: [Audit-Katalog, AP-15](../AUDIT-KATALOG-4.2.0.md#ap-15-best-practice-und-codequalitaet). Der Bericht betrifft nur AP-15; er ist keine Freigabe des gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Kein Befund in den gelesenen Teilen. Drei leere, versteckte Dateien wurden entfernt. Die meisten Punkte brauchen eine größere Durchsicht.

**Nachtrag 07.12.2026:** Leere `catch`-Blöcke an Schreib- und Löschpfaden durchgesehen (INFO-1). Ein Befund (TMP-AP15-2, LOW, umgesetzt): Scheiterte beim Zahlungs-Webhook das Entfernen des Ereignisses nach einem internen Fehler, blieb das unbemerkt, und die Wiederholung des Anbieters wurde als Duplikat verworfen. Dazu 15.3 (Logging): sechs Rate-Limit-Meldungen schrieben die volle Client-IP in Logdateien (TMP-AP15-3, LOW, umgesetzt).

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 15.1 PHP 8.4/8.5 | ja (Teil) | 992 PHP-Dateien außerhalb von `vendor`, `assets`, Laufzeitordnern (989 nach dem Entfernen der drei leeren Dateien, siehe unten): 0 implizit nullable Parameter (Skript über die Token-Liste); `declare(strict_types=1)` steht bei allen bis auf die Vorlage `themes/cms-default/index.php` und die Plugin-Seiten `plugins/cms-importer/admin/log.php` und `page.php` in den ersten 3 000 Zeichen; drei Community-Dateien (`PostService`, `TopicService`, `CommunityAccess`) haben die Zeile erst hinter einem langen Kopfkommentar (Zeile 36 bis 88). | Dynamische Eigenschaften und weitere Veraltungen unter PHP 8.4/8.5 (lokal läuft PHP 8.3). |
| 15.2 Fehlerbehandlung | ja (Teil, Nachtrag 07.12.2026) | 1 792 `catch`-Blöcke, davon 210 ohne jede Anweisung und ohne Kommentar, 79 nur mit Kommentar (Nachzählung 07.12.2026: 288 ohne Behandlung, 209 davon ohne Kommentar; 279 fangen `\Throwable`). Durchgesehen: alle leeren Blöcke in Zahlungen, Rechnungen, Anmeldung, Konten, Community-Transaktionen, Webhooks, Offsite-Sicherung und Warteschlangen. Sie schützen Aufräumarbeiten nach einem bereits gemeldeten Fehler (Rollback, Savepoint), Protokollierung, Sitzungsregister beim Abmelden, Bestätigungsmail und Ratenzähler. Ausnahme TMP-AP15-2. | Leere Blöcke in Vorlagen, Routern und Übersetzung (Fallback-Darstellung); ungeprüfte `false`-Rückgaben. |
| 15.3 Logging | ja (Nachtrag 07.12.2026) | Geheimnisse: `Logger` maskiert Schlüssel (`SENSITIVE_KEY_PATTERN`) und Werte in Nachricht und Ausnahmetext, Laufzeitprüfung in AP-07 (Nachtrag) ohne Klartext-Treffer. Log-Injection: `sanitizeLogLine` ersetzt Steuerzeichen und ungültiges UTF-8 (`Logger.php:307–316`). IP-Adressen: sechs Meldungen der Ratenbegrenzung (Passwort-Reset, E-Mail-Bestätigung, E-Mail-Änderung) schrieben die volle Client-IP in Logdateien (30 Tage), jetzt gekürzt (TMP-AP15-3). Volle Adressen bleiben im Sicherheitsprotokoll (7 Tage) und im Audit-Log (Zweck Sicherheit, AP-17). Aufgelöste Server-Adressen bei SSRF-Sperren (`Http/Client.php:475`, `UpdateService.php:1039`) sind keine Personendaten. | Stufen und Rotation im Einzelnen. |
| 15.4 Struktur | offen | Nicht geprüft. | Mehrfach vorhandene Sicherheitslogik (siehe AP-20, INFO-2: fünf CSV-Schutzfunktionen). |
| 15.5 CDN, Laufzeit-Netz | ja (Teil) | Skriptsuche über Kern, Themes, Ansichten, Admin, Mitglieder, Installer: Fremdhosts nur für Google Fonts, im Theme nur bei Einstellung `google_fonts` (Standard aus) und ohne lokale Schriften (`themes/cms-default/functions.php:100–125, 185–205`); Admin-Schriftverwaltung erlaubt nur `fonts.googleapis.com` und `fonts.gstatic.com` (`FontManagerModule.php:26`). Die CSP erlaubt beide Hosts immer (`Security.php:115–117`, siehe AP-04). | Lizenzen der Bündel (AP-16). |
| 15.6 Tests | ja (Teil) | Alle in diesem Audit neu angelegten Regelprüfungen haben eine Gegenprobe (Mutante, ohne Korrektur rot). Alle 66 Suiten laufen ohne Netz; die Suiten mit Datenbank überspringen sich ohne Variablen. | Zeit- und Zufallsabhängigkeit: `community-performance` war einmal in der CI rot und lokal nie reproduzierbar (Ursache offen). |
| 15.7 CI-Befunde | ja (Nachtrag 07.12.2026) | Trivy: Spiegel-Manifeste `composer.lock` und `package-lock.json` ohne Schwachstelle ab HIGH (blockierend) und ohne Schwachstelle in den übrigen Stufen, Geheimnis-Suche ohne Treffer. Semgrep lief nicht (TMP-AP15-4, umgesetzt); erster Lauf des erneuerten Jobs: 128 Regeln, 1 313 Dateien, 55 Funde an 28 Stellen, alle bewertet, keiner echt (INFO-5). CodeQL (JavaScript, Actions) grün; einzelne Warnungen sind mit den Rechten dieser Prüfung nicht abrufbar. | Semgrep blockierend schalten, sobald die bewerteten Stellen mit `nosemgrep` und Begründung markiert sind oder nur neue Funde eines Pull Requests zählen; CodeQL-Warnungen in der Repository-Ansicht durchsehen. |

## Abweichungen

### TMP-AP15-1 · Drei leere, versteckte Dateien im Auslieferungsstand (INFO, umgesetzt)

- **Fundstelle:** `CMS/admin/views/security/.in.audit.php`, `CMS/admin/views/seo/.in.analytics.php`, `CMS/admin/views/system/.in.info.php`: je 0 Bytes, von keinem Code eingebunden (Suche nach `.in.`), seit der Zusammenführung #136 versioniert und im Paket ausgeliefert.
- **Korrektur:** Die drei Dateien sind entfernt. Eine Prüfung ist nicht nötig (leere Dateien ohne Verweis).

### TMP-AP15-2 · Zahlungs-Webhook: gescheitertes Aufräumen bleibt still (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Services/Payments/PaymentService.php` (`handleWebhook`, Zweig nach internem Fehler, SEC-410-04).
- **Ablauf:** Nach einem internen Fehler wird die Transaktion zurückgerollt und der Eintrag in `payment_events` gelöscht, damit die Wiederholung des Anbieters das Ereignis erneut verarbeitet. Scheiterte dieses Löschen (Datenbank weiterhin gestört), fing ein leerer `catch` den Fehler. Der Eintrag blieb, die Wiederholung galt als Duplikat, und eine bezahlte Bestellung konnte offen bleiben, ohne dass ein Protokoll darauf hinwies (nur der ursprüngliche Fehler stand im Kanal `payments`).
- **Korrektur:** Der Fall wird als `critical` im Kanal `payments` protokolliert (Anbieter, Ereignis-ID, Zeile, Ausnahmeklasse); `critical` landet zusätzlich im Audit-Log. Mit dem Alarmdienst aus 4.3 wird daraus ein Alarm.
- **Regression:** `TESTS/payments/run.php` (Quelltextvertrag im Block SEC-410-04); die Mutante mit leerem Block lässt die Prüfung fehlschlagen. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP15-3 · Volle Client-IP in Rate-Limit-Meldungen (LOW, umgesetzt)

- **Fundstellen:** `CMS/core/Services/CmsAuthPageService.php` (vier Meldungen bei Passwort-Reset-Anfrage und -Ausführung), `CMS/core/Services/EmailChangeService.php:223`, `CMS/core/Services/EmailVerificationService.php:274`.
- **Ablauf:** Bei Überschreiten der Ratenbegrenzung stand die volle Client-IP im Kontext der Warnung und damit in `logs/auth.*-YYYY-MM-DD.log` (Löschung nach 30 Tagen über die Regel `log_files`). Für die Abwehr genügt die Ratenbegrenzung selbst; Nachweise führt das Sicherheitsprotokoll.
- **Korrektur:** Die Adresse wird wie bei Seitenaufrufen gekürzt (`TrackingService::anonymizeIp`, IPv4 letztes Oktett, IPv6 48 Bit).
- **Regression:** `TESTS/security/log-ip.php` (Anzahl und Form der sechs Meldungen, Kürzung); Mutante mit voller IP schlägt fehl. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP15-4 · Semgrep-Job in der CI prüfte nichts und meldete Erfolg (MEDIUM, umgesetzt)

- **Fundstelle:** `.github/workflows/security.yml`, Job `semgrep` (bis 07.12.2026: `returntocorp/semgrep-action`, Konfiguration `auto`).
- **Ist-Stand:** Die Aktion ist eingestellt und startet Semgrep 1.36.0 (2023). Beim Laden der aktuellen Registerregeln bricht diese Version mit `ValueError: invalid rule severity value: MEDIUM` ab; der Job endet trotzdem grün. Im Protokoll des Laufs vom 07.12.2026 steht der Abbruch, ein Ergebnis gibt es nicht.
- **Auswirkung:** Die statische Sicherheitsprüfung für PHP und JavaScript war wirkungslos, während die Prüfliste sie als bestanden zeigte. Wie lange schon, ist aus dem Repository nicht ablesbar.
- **Korrektur:** Job läuft im offiziellen Image `semgrep/semgrep:1.186.0` (per Digest festgelegt) mit festen Regelpaketen `p/php`, `p/javascript`, `p/secrets`, ohne Metrik-Übertragung; gebündelte Fremdbibliotheken und Testcode ausgenommen. Ein Abbruch von Semgrep lässt den Job jetzt scheitern. Funde blockieren vorerst nicht, bis sie bewertet sind (siehe 15.7).
- **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP15-5 · Ein werfender Cron-Listener hält alle übrigen auf (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Services/CronRunnerService.php`, `runHourlyHooks()` und `runDailyHooks()` (bis 07.12.2026 `Hooks::doAction()`).
- **Ist-Stand:** Warf ein Listener von `cms_cron_hourly`, lief kein weiterer Listener, und die Ausnahme brach den ganzen Lauf ab, also auch die Mail-Warteschlange nach dem stündlichen Teil und den Feed-Abruf. Bei `cms_cron_daily` fing ein `try` um den ganzen Hook die Ausnahme, die übrigen Listener (Aufbewahrung, Sicherung, Wiedervorlagen) liefen trotzdem nicht. Ein einziges fehlerhaftes Plugin legte so Kernaufgaben still.
- **Korrektur:** Beide Hooks laufen über `Hooks::doActionIsolated()`: wirft ein Listener, wird er im Kanal `cron` protokolliert (Hook, Ausnahmeklasse), die übrigen laufen weiter, der Schritt meldet `success: false` mit Anzahl. Damit greifen Lauf-Status und Admin-Hinweis wie bisher. Zeitstempel weiter vor den Listenern.
- **Nachweis:** Auf MariaDB mit zwei Listenern je Hook, der erste wirft: beide zweiten Listener liefen, beide Schritte meldeten einen gescheiterten Listener, zwei Warnungen im Log. Vertragsprüfung der Cron-Reihenfolge angepasst, mit Gegenprobe (Rückbau auf `doAction` wird rot). **Status:** umgesetzt. **Konfidenz:** hoch.

## Hinweise ohne Änderung

- **INFO-1:** 289 `catch`-Blöcke ohne Behandlung (210 leer, 79 nur Kommentar) sind viele; die meisten schützen Nebenwirkungen (Protokoll, Cache) und sind bewusst leise. Eine Durchsicht sollte die Blöcke um Schreib- und Löschpfade zuerst nehmen.
- **INFO-5 (07.12.2026, Semgrep-Funde):** 55 Funde, keiner ausnutzbar. `tainted-sql-string` (6 Stellen in `ApiRouter`, `ThemeRouter`, `FeedService`, `InstallerController`): `LIMIT`/`OFFSET` als Ganzzahl, Sortierspalte und Richtung aus festen Listen, Werte über Platzhalter, Sprachfilter nur nach `^[a-z]{2}(-[a-z]{2})?$` (`ContentLocalizationService.php:68–100`); die Installer-Stelle ist eine Fehlermeldung, kein SQL. `tainted-filename` (8): Exporte nur über Dateinamensmuster im privaten Speicher (`InvoicePrivacy::exportPath`, `AccountPrivacyExport`, `ContentExchangeService::exportFile`), Medien über `realpath` im Upload-Verzeichnis, Feed-Cache über Hash, Einstellungs-Reiter über feste Liste, Importer-Bericht über `validate_report_path`. `echoed-request` (13): JSON-Antworten mit `Content-Type: application/json`, Ausgaben über `$e()`/`htmlspecialchars`, Ganzzahlen und `number_format`. `detected-bcrypt-hash` (1): absichtlicher Vergleichs-Hash gegen Zeitmessung bei unbekanntem Benutzer (`Auth.php:27`).

## Testlauf und Übergabe

Skriptsuchen (`token_get_all`, reguläre Ausdrücke); Gesamtlauf aller Suiten grün, auch mit MariaDB 10.11.

**Offen:** 15.2 (Vorlagen, Router, `false`-Rückgaben), 15.3 (Stufen, Rotation), 15.4; Semgrep blockierend schalten (15.7); PHP 8.4/8.5-Lauf (CI hat 8.4 und 8.5).
