# AP-15 – Best Practice und Codequalität (Version 4.2.15)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe; Maßstab: [Audit-Katalog, AP-15](../AUDIT-KATALOG-4.2.0.md#ap-15-best-practice-und-codequalitaet). Der Bericht betrifft nur AP-15; er ist keine Freigabe des gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Kein Befund in den gelesenen Teilen. Drei leere, versteckte Dateien wurden entfernt. Die meisten Punkte brauchen eine größere Durchsicht.

**Nachtrag 07.12.2026:** Leere `catch`-Blöcke an Schreib- und Löschpfaden durchgesehen (INFO-1). Ein Befund (TMP-AP15-2, LOW, umgesetzt): Scheiterte beim Zahlungs-Webhook das Entfernen des Ereignisses nach einem internen Fehler, blieb das unbemerkt, und die Wiederholung des Anbieters wurde als Duplikat verworfen. Dazu 15.3 (Logging): sechs Rate-Limit-Meldungen schrieben die volle Client-IP in Logdateien (TMP-AP15-3, LOW, umgesetzt).

**Nachtrag 08.12.2026:** 15.2 bis 15.4 für Router, Vorlagen, Logger und Kopien von Sicherheitslogik geprüft. Sechs Befunde, alle umgesetzt: Die Log-Ansicht blieb bei ungültigem UTF-8 leer (TMP-AP15-5, LOW), das PHP-Fehlerlog wuchs ohne Rotation und Frist (TMP-AP15-6, LOW), `LOG_LEVEL` in Großbuchstaben schaltete alles bis `debug` ein (TMP-AP15-7, LOW), die Seiten-Bearbeitung warnte bei Tabellenblöcken (TMP-AP15-8, LOW), zwei kopierte IP-Kürzungen zeigten IPv6-Adressen in verkürzter Schreibweise vollständig (TMP-AP15-9, LOW), und die Download-Statistik schützte CSV-Zellen doppelt (TMP-AP15-10, INFO). Die 36 leeren `catch`-Blöcke in Router, Vorlagen und Theme sind Rückfälle der Darstellung ohne Fehlverhalten (INFO-6).

**Nachtrag 13.12.2026:** Semgrep ist blockierend (`--error` in `.github/workflows/security.yml`). Die 55 Funde des CI-Laufs wurden lokal mit Semgrep 1.186.0 und denselben Regeln (Pakete `p/php`, `p/javascript`, `p/secrets` aus dem Regel-Repository, Regel-IDs im Registry-Format) reproduziert: 30 × `echoed-request`, 14 × `tainted-filename`, 10 × `tainted-sql-string`, 1 × `detected-bcrypt-hash`, an denselben 28 Stellen. Keiner ist echt (Ausgabe über `htmlspecialchars`/`$e()`, Ganzzahl, Pfad gegen festes Muster geprüft, Tabellenname aus Präfix und Konstante, Beispiel-Hash in einer Prüfung); jede Zeile trägt `nosemgrep: <Regel> -- <Begründung>`. Danach lokal 0 Funde, Exit-Code 0. PHP 8.4/8.5 bestätigt: CI-Lauf auf `main` (Stand d8fc6e06) mit PHP 8.4.28 (Lint 3 929 Dateien, 69 Suiten ohne Fehlschlag) und PHP 8.5.13 (Lint 3 931 Dateien, 69 Suiten ohne Fehlschlag), keine Deprecated- oder Warning-Meldung von PHP in der Testausgabe; die Datenbank-Jobs MariaDB 10.11 und MySQL 8.0 grün.

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 15.1 PHP 8.4/8.5 | ja (Nachtrag 13.12.2026) | 992 PHP-Dateien außerhalb von `vendor`, `assets`, Laufzeitordnern (989 nach dem Entfernen der drei leeren Dateien, siehe unten): 0 implizit nullable Parameter (Skript über die Token-Liste); `declare(strict_types=1)` steht bei allen bis auf die Vorlage `themes/cms-default/index.php` und die Plugin-Seiten `plugins/cms-importer/admin/log.php` und `page.php` in den ersten 3 000 Zeichen; drei Community-Dateien (`PostService`, `TopicService`, `CommunityAccess`) haben die Zeile erst hinter einem langen Kopfkommentar (Zeile 36 bis 88). **Nachtrag 13.12.2026:** CI-Lauf mit PHP 8.4.28 und 8.5.13 grün (Lint und 69 Suiten), ohne Deprecated-Meldung. | keine. |
| 15.2 Fehlerbehandlung | ja (Nachtrag 07.12.2026, 08.12.2026) | 1 792 `catch`-Blöcke, davon 210 ohne jede Anweisung und ohne Kommentar, 79 nur mit Kommentar (Nachzählung 07.12.2026: 288 ohne Behandlung, 209 davon ohne Kommentar; 279 fangen `\Throwable`). Durchgesehen: alle leeren Blöcke in Zahlungen, Rechnungen, Anmeldung, Konten, Community-Transaktionen, Webhooks, Offsite-Sicherung und Warteschlangen. Sie schützen Aufräumarbeiten nach einem bereits gemeldeten Fehler (Rollback, Savepoint), Protokollierung, Sitzungsregister beim Abmelden, Bestätigungsmail und Ratenzähler. Ausnahme TMP-AP15-2. **Nachtrag 08.12.2026:** `core/Router.php`, `core/Routing/*`, `views/`, `themes/cms-default/`, `admin/views/` per Token-Skript: 116 `catch`-Blöcke, 36 ohne Anweisung, alle Rückfälle der Darstellung (INFO-6). `file_get_contents`/`fopen`/`json_decode` im Bereich prüfen ihr Ergebnis (`ApiRouter.php:128, 197, 212, 631, 645`, `PaymentRouter.php:51`, `admin/views/performance/media.php:55`, `posts/edit.php:53`, `pages/edit.php:41, 57`); `preg_*` auf Fremdtext fallen auf `?? ''` bzw. `is_string()` zurück (`AdminRouter.php:503–569`). Fehler: Log-Ansicht (TMP-AP15-5) und Seiten-Bearbeitung (TMP-AP15-8). | Übersetzungs-Rückfälle (`lang`) nicht einzeln durchgesehen. |
| 15.3 Logging | ja (Nachtrag 07.12.2026, 08.12.2026) | Geheimnisse: `Logger` maskiert Schlüssel (`SENSITIVE_KEY_PATTERN`) und Werte in Nachricht und Ausnahmetext, Laufzeitprüfung in AP-07 (Nachtrag) ohne Klartext-Treffer. Log-Injection: `sanitizeLogLine` ersetzt Steuerzeichen und ungültiges UTF-8 (`Logger.php:307–316`). IP-Adressen: sechs Meldungen der Ratenbegrenzung (Passwort-Reset, E-Mail-Bestätigung, E-Mail-Änderung) schrieben die volle Client-IP in Logdateien (30 Tage), jetzt gekürzt (TMP-AP15-3). Volle Adressen bleiben im Sicherheitsprotokoll (7 Tage) und im Audit-Log (Zweck Sicherheit, AP-17). Aufgelöste Server-Adressen bei SSRF-Sperren (`Http/Client.php:475`, `UpdateService.php:1039`) sind keine Personendaten. **Nachtrag 08.12.2026:** Stufen: Mindest-Level `warning` (mit `CMS_DEBUG` `debug`), `LOG_LEVEL` ist in keiner ausgelieferten Konfiguration gesetzt; 478 `warning`, 157 `error`, 3 `critical`, 24 `info`, 2 `notice`, 4 `debug` – `info`/`debug` nur für Betriebsmeldungen (Knowledgebase, Newsletter, KI, Aufbewahrung), keine Sicherheitsereignisse. Ein Wert in Großbuchstaben schaltete alles ein (TMP-AP15-7). Rotation: Kanal-Logs tageweise (`Logger.php:184`), Löschung nach 30 Tagen (`DataRetentionService::pruneLogFiles`); das PHP-Fehlerlog lag außerhalb (TMP-AP15-6). Log-Injection: Nachricht, Ausnahmetext, Dateipfad und Kontext-Strings über `sanitizeLogLine`, Kontext als JSON (Zeilenumbrüche maskiert), Kanal über `sanitizeChannel`; `Debug::log` bereinigt ebenso (`Debug.php:84`). C1-Steuerzeichen bleiben (INFO-7). | – |
| 15.4 Struktur | ja (Nachtrag 08.12.2026) | IP-Ermittlung: `REMOTE_ADDR` und Weiterleitungs-Header wertet nur `TrustedProxyService` aus; außerhalb nur die Anzeige in der Firewall-Ansicht und ein Cron-Protokolleintrag (INFO-8). CSRF: nur `Security` und der Installer (eigener Token, weil der Kern dort noch nicht läuft, `InstallerController.php:529–540`). Escape-Helfer (`LegalSitesModule`, `CookieConsentService`, `RenderService`, `AggregatorFrontendController`, `CaptchaText`) sind gleichwertige `htmlspecialchars`-Hüllen. IP-Kürzung: sieben Varianten; `SecurityAlertService` und `PerformanceModule` zeigten verkürztes IPv6 vollständig (TMP-AP15-9), die übrigen kürzen gleich oder stärker (INFO-9). CSV: `DownloadStatsService::csvCell()` lief zusätzlich zur zentralen Prüfung (TMP-AP15-10); `OrdersModule::sanitizeCsvCell()` entspricht `CsvExchange::sanitizeCell()`. Struktur: vier nie eingebundene Hilfsdateien im Standard-Theme (INFO-10). | Globale Zustände und Testbarkeit nur so weit, wie die Korrekturen es brauchten. |
| 15.5 CDN, Laufzeit-Netz | ja (Teil) | Skriptsuche über Kern, Themes, Ansichten, Admin, Mitglieder, Installer: Fremdhosts nur für Google Fonts, im Theme nur bei Einstellung `google_fonts` (Standard aus) und ohne lokale Schriften (`themes/cms-default/functions.php:100–125, 185–205`); Admin-Schriftverwaltung erlaubt nur `fonts.googleapis.com` und `fonts.gstatic.com` (`FontManagerModule.php:26`). Die CSP erlaubt beide Hosts immer (`Security.php:115–117`, siehe AP-04). | Lizenzen der Bündel (AP-16). |
| 15.6 Tests | ja (Teil) | Alle in diesem Audit neu angelegten Regelprüfungen haben eine Gegenprobe (Mutante, ohne Korrektur rot). Alle 66 Suiten laufen ohne Netz; die Suiten mit Datenbank überspringen sich ohne Variablen. | Zeit- und Zufallsabhängigkeit: `community-performance` war einmal in der CI rot und lokal nie reproduzierbar (Ursache offen). |
| 15.7 CI-Befunde | ja (Nachtrag 07.12.2026, 13.12.2026) | Trivy: Spiegel-Manifeste `composer.lock` und `package-lock.json` ohne Schwachstelle ab HIGH (blockierend) und ohne Schwachstelle in den übrigen Stufen, Geheimnis-Suche ohne Treffer. Semgrep lief nicht (TMP-AP15-4, umgesetzt); erster Lauf des erneuerten Jobs: 128 Regeln, 1 313 Dateien, 55 Funde an 28 Stellen, alle bewertet, keiner echt (INFO-5). CodeQL (JavaScript, Actions) grün; einzelne Warnungen sind mit den Rechten dieser Prüfung nicht abrufbar. **Nachtrag 13.12.2026:** Semgrep blockierend (`--error`), alle 55 Funde lokal reproduziert und mit `nosemgrep` samt Begründung markiert. | CodeQL-Warnungen in der Repository-Ansicht durchsehen (Rechte der Prüfung reichen nicht). |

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

### TMP-AP15-5 · Log-Ansicht leer bei ungültigem UTF-8 (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Services/SystemService.php:981` (`readLastLogLines`), genutzt von PHP-Fehlerlog, Kanal-Logs, Übersicht und Diagnosebericht.
- **Ablauf:** Die Methode liest die letzten 2 MB und teilt sie mit `preg_split('/\R/u', …) ?: []`. Enthält der Ausschnitt ein ungültiges UTF-8-Byte, liefert `preg_split` `false` und die Ansicht keine einzige Zeile. Zwei Wege dorthin: PHP schreibt Warnungen mit Fremdtext ungeprüft ins Fehlerlog (z. B. ein Latin-1-Dateiname), und bei Dateien über 2 MB beginnt der Ausschnitt oft mitten in einem Mehrbyte-Zeichen.
- **Auswirkung:** Gerade bei einem großen oder auffälligen Fehlerlog zeigten *Protokolle → PHP-Fehlerlog* und der Diagnosebericht keine Einträge.
- **Korrektur:** Ausschnitt mit `mb_scrub()` bereinigen, bei Fehlschlag ohne `/u` teilen, die angeschnittene erste Zeile verwerfen.
- **Regression:** `TESTS/security/logging-errors.php` (Latin-1-Byte; Schnitt in „ä“ bei 2 MB); ohne Korrektur 0 statt 2 bzw. 1 Zeile. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP15-6 · PHP-Fehlerlog ohne Rotation und Frist (LOW, umgesetzt)

- **Fundstelle:** `CMS/config/app.php:68, 88–93` (`ini_set('error_log', CMS_ERROR_LOG)`, Standard `logs/error.log`); `CMS/core/Services/DataRetentionService.php:558` löscht nur `<kanal>-JJJJ-MM-TT.log`.
- **Ablauf:** PHP hängt jede Warnung an dieselbe Datei an. Kein Code benennt sie um oder kürzt sie; die Löschregel `log_files` (30 Tage) greift wegen des Namensmusters nicht. Nur „Log leeren“ von Hand verkleinert sie.
- **Auswirkung:** Unbegrenztes Wachstum (unter PHP 8.4 zusätzlich Veraltungshinweise) und Einträge mit Anfragedaten ohne Frist.
- **Korrektur:** `DataRetentionService::rotateErrorLog()` (Zeile 596) benennt im Tageslauf eine nicht leere Datei direkt im Log-Verzeichnis in `error-JJJJ-MM-TT.log` um (einmal je Tag, keine Symlinks, nicht im Trockenlauf, Aufruf Zeile 567); danach gilt die 30-Tage-Frist. PHP legt die Datei beim nächsten Eintrag neu an. *Protokolle → PHP-Fehlerlog* zeigt damit die Einträge seit dem letzten Tageslauf, ältere Tage stehen unter *Kanal-Logs*. Doku: `DOC/admin/diagnose/DIAGNOSE.md`, `DOC/admin/legal/DATA-RETENTION.md`.
- **Regression:** `TESTS/security/logging-errors.php` (Umbenennung, kein Überschreiben am selben Tag, leere Datei, fremdes Verzeichnis, ungültiges Datum, Aufruf in `pruneLogFiles`). **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP15-7 · `LOG_LEVEL` in Großbuchstaben schaltet alle Stufen ein (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Logger.php:90` (bis 08.12.2026 `defined('LOG_LEVEL') ? LOG_LEVEL : …`) mit `isAboveOrEqual()` (`LEVEL_WEIGHT[$minLevel] ?? 0`).
- **Ablauf:** `define('LOG_LEVEL', 'WARNING')` – so steht die Stufe in jeder Logzeile – oder ein Tippfehler ergibt das Gewicht 0, also `debug`.
- **Auswirkung:** Statt weniger wird alles protokolliert, auch `debug`-Meldungen mit Kontext: mehr Volumen und mehr Personendaten in den Logs.
- **Korrektur:** `Logger::resolveMinLevel()` (Zeile 240): Groß-/Kleinschreibung und Leerraum egal, unbekannter Wert → Standard (`warning`, mit `CMS_DEBUG` `debug`). Doku in `DIAGNOSE.md`.
- **Regression:** `TESTS/security/logging-errors.php`; eine Mutante ohne Prüfung auf bekannte Stufen fällt mit vier Fehlern. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP15-8 · Seiten-Bearbeitung: „Array to string conversion“ bei Tabellenblöcken (LOW, umgesetzt)

- **Fundstelle:** `CMS/admin/views/pages/edit.php:150–175` (`$extractEditorPlainText`, Zeile 167).
- **Ablauf:** Die Hilfsfunktion sucht im Editor.js-JSON den ersten Textschlüssel und castet ihn mit `(string)`. Ein Tabellenblock führt `data.content` als Array (`EditorJsSanitizer.php:170`). Öffnen einer Seite mit Tabelle → Warnung im Fehlerlog und „Array“ im Klartextfeld der Seite. Die Beitrags-Bearbeitung prüft bereits `is_scalar()` (`posts/edit.php:156–157`).
- **Korrektur:** gleiche Prüfung in der Seiten-Bearbeitung.
- **Regression:** `TESTS/security/logging-errors.php` (Hilfsfunktion aus der Vorlage ausgeführt; Tabelle plus Absatz: keine Warnung, Text „Absatz“). **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP15-9 · Kopierte IP-Kürzung zeigte verkürztes IPv6 vollständig (LOW, umgesetzt)

- **Fundstellen:** `CMS/core/Services/SecurityAlertService.php:775` (Top-IPs in den Warnmails zu Brute-Force, Spam und Firewall), `CMS/admin/modules/seo/PerformanceModule.php:2207` (Sitzungsliste unter Performance).
- **Ablauf:** Beide Kopien zerlegen IPv6 an `:` und behalten die ersten vier Teile. In der üblichen verkürzten Schreibweise steht `::` vorn: `2001:db8::1` → `2001:db8::1::x`, `2a01:4f8::abcd` → `2a01:4f8::abcd::x`. Die Adresse stand vollständig in der Warnmail.
- **Auswirkung:** Gekürzte Anzeige versprochen, volle Adresse per Mail an das Alarmpostfach (gegebenenfalls bei einem externen Anbieter).
- **Korrektur:** Beide rufen `TrackingService::anonymizeIp()` (IPv4 letztes Oktett `0`, IPv6 48 Bit) wie Seitenaufrufe und Logs; ungültige Werte wie bisher „unbekannt“ bzw. gekürzter Text.
- **Regression:** `TESTS/security/logging-errors.php`; ohne Korrektur fünf Fehler. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP15-10 · Download-Statistik schützte CSV-Zellen doppelt (INFO, umgesetzt)

- **Fundstelle:** `CMS/core/Services/Downloads/DownloadStatsService.php:442` (`csvRows`), `:505` (`csvCell`); `CMS/admin/modules/downloads/DownloadsModule.php:783`.
- **Ablauf:** `csvRows()` setzte mit der eigenen Kopie `csvCell()` ein `'` vor Titel, die mit `=`, `+`, `-`, `@` beginnen; der Export wendet seit TMP-AP20-2 zusätzlich `CsvExchange::sanitizeCell()` an. Ein Download „-Rabatt“ stand als `'-Rabatt` in der Datei, sichtbar im Tabellenprogramm.
- **Korrektur:** `csvRows()` liefert Rohwerte, geschützt wird einmal beim Schreiben; `csvCell()` verweist auf die zentrale Funktion (`@deprecated`).
- **Regression:** `TESTS/security/logging-errors.php`. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP15-11 · Ein werfender Cron-Listener hält alle übrigen auf (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Services/CronRunnerService.php`, `runHourlyHooks()` und `runDailyHooks()` (bis 07.12.2026 `Hooks::doAction()`).
- **Ist-Stand:** Warf ein Listener von `cms_cron_hourly`, lief kein weiterer Listener, und die Ausnahme brach den ganzen Lauf ab, also auch die Mail-Warteschlange nach dem stündlichen Teil und den Feed-Abruf. Bei `cms_cron_daily` fing ein `try` um den ganzen Hook die Ausnahme, die übrigen Listener (Aufbewahrung, Sicherung, Wiedervorlagen) liefen trotzdem nicht. Ein einziges fehlerhaftes Plugin legte so Kernaufgaben still.
- **Korrektur:** Beide Hooks laufen über `Hooks::doActionIsolated()`: wirft ein Listener, wird er im Kanal `cron` protokolliert (Hook, Ausnahmeklasse), die übrigen laufen weiter, der Schritt meldet `success: false` mit Anzahl. Damit greifen Lauf-Status und Admin-Hinweis wie bisher. Zeitstempel weiter vor den Listenern.
- **Nachweis:** Auf MariaDB mit zwei Listenern je Hook, der erste wirft: beide zweiten Listener liefen, beide Schritte meldeten einen gescheiterten Listener, zwei Warnungen im Log. Vertragsprüfung der Cron-Reihenfolge angepasst, mit Gegenprobe (Rückbau auf `doAction` wird rot). **Status:** umgesetzt. **Konfidenz:** hoch.

## Hinweise ohne Änderung

- **INFO-1:** 289 `catch`-Blöcke ohne Behandlung (210 leer, 79 nur Kommentar) sind viele; die meisten schützen Nebenwirkungen (Protokoll, Cache) und sind bewusst leise. Eine Durchsicht sollte die Blöcke um Schreib- und Löschpfade zuerst nehmen.
- **INFO-5 (07.12.2026, Semgrep-Funde):** 55 Funde, keiner ausnutzbar. `tainted-sql-string` (6 Stellen in `ApiRouter`, `ThemeRouter`, `FeedService`, `InstallerController`): `LIMIT`/`OFFSET` als Ganzzahl, Sortierspalte und Richtung aus festen Listen, Werte über Platzhalter, Sprachfilter nur nach `^[a-z]{2}(-[a-z]{2})?$` (`ContentLocalizationService.php:68–100`); die Installer-Stelle ist eine Fehlermeldung, kein SQL. `tainted-filename` (8): Exporte nur über Dateinamensmuster im privaten Speicher (`InvoicePrivacy::exportPath`, `AccountPrivacyExport`, `ContentExchangeService::exportFile`), Medien über `realpath` im Upload-Verzeichnis, Feed-Cache über Hash, Einstellungs-Reiter über feste Liste, Importer-Bericht über `validate_report_path`. `echoed-request` (13): JSON-Antworten mit `Content-Type: application/json`, Ausgaben über `$e()`/`htmlspecialchars`, Ganzzahlen und `number_format`. `detected-bcrypt-hash` (1): absichtlicher Vergleichs-Hash gegen Zeitmessung bei unbekanntem Benutzer (`Auth.php:27`).
- **INFO-6 (08.12.2026, leere `catch` in Router und Vorlagen):** 36 Blöcke ohne Anweisung: `Router.php:423, 645, 840` (Login-Pfade im Wartungsmodus, www-Umleitung bei Hub-Domains, Anmeldestatus), `ThemeRouter.php:262–365` (Suche in Plugin-Tabellen, die fehlen dürfen), `MemberRouter.php:95`, `PublicRouter.php:82, 270, 1007`, `ThemeArchiveRepository.php:47, 95` (Cache), `views/auth/cms-auth.php:83`, `views/downloads/single.php:27`, `views/knowledgebase/single.php:45, 69` und 21 im Theme (Favicon, Titel, Menü, URL-Bildung, Customizer-Code). Jeder hat einen sinnvollen Rückfallwert; keiner verschluckt einen Schreibfehler.
- **INFO-7 (08.12.2026):** `Logger::sanitizeLogLine()` entfernt C0-Steuerzeichen und DEL, nicht C1 (U+0080–U+009F). Zeilenumbrüche lassen sich damit nicht einschleusen; Terminal-Sequenzen über U+009B wirken nur in Terminals, die 8-Bit-C1 in UTF-8 auswerten. Je Tagesdatei gibt es keine Größengrenze; eine Flut von Warnungen bremsen die Ratenbegrenzungen, nicht der Logger.
- **INFO-8 (08.12.2026):** `cron.php:275` schreibt beim Web-Cron mit Query-Token ohne HTTPS `REMOTE_ADDR` voll ins Cron-Log (Aufrufer ist in der Regel ein Server-Dienst, hinter einem Proxy dessen Adresse); nicht über `Security::getClientIp()`, aber ohne Entscheidungswirkung. `AnalyticsService::getErrorLogSummary()` liest das Fehlerlog komplett mit `file()`, wird aber nirgends aufgerufen.
- **INFO-9 (08.12.2026):** IP-Kürzung gibt es außerdem in `TrackingService::anonymizeIp()`, `CommentService::anonymizeIpAddress()`, `TrustedProxyService::anonymizeIp()` (alle 24/48 Bit über `inet_pton`) und `SecurityAuditModule::maskIpAddress()` (zeigt nur 16/32 Bit). Zusammenführen ginge ohne Verhaltensänderung, ist aber kein Fehler.
- **INFO-10 (08.12.2026):** `CMS/themes/cms-default/includes/theme-{auth,data,runtime,utility}-helpers.php` werden nirgends eingebunden; sie enthalten ältere Fassungen von Funktionen aus `functions.php` (z. B. `meridian_setting`, `meridian_nav_menu`), teils ohne `function_exists`-Schutz. Würde eine davon eingebunden, bräche das Theme mit „Cannot redeclare“. Entfernen gehört zu AP-13.5 (tote Dateien) und betrifft das Theme-Paket.

## Testlauf und Übergabe

Skriptsuchen (`token_get_all`, reguläre Ausdrücke); Gesamtlauf aller Suiten grün, auch mit MariaDB 10.11. Nachtrag 08.12.2026: `php TESTS/run-all.php` grün (66 Suiten, PHP 8.3); die neuen Prüfungen in `TESTS/security/logging-errors.php` sind ohne die Korrekturen rot.

Nachtrag 13.12.2026: Semgrep lokal (1.186.0, Regeln wie in der CI) vor und nach der Markierung: 55 Funde, danach 0. Neue Prüfung `TESTS/security/ci-semgrep.php` (Semgrep-Job mit `--error`, Image per Digest, kein `continue-on-error`, die drei Regelpakete; jedes `nosemgrep` mit Regel-ID und Begründung); ohne `--error` rot. `php TESTS/run-all.php` grün (69 Suiten).

**Offen:** CodeQL-Warnungen in der Repository-Ansicht durchsehen (braucht Lesezugriff auf die Code-Scanning-Ergebnisse); INFO-10 (tote Theme-Dateien) an AP-13.5. Semgrep blockierend und PHP 8.4/8.5 erledigt (13.12.2026).
