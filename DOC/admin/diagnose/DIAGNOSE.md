# 365CMS Projektdokumentation | Admin: Diagnose & Protokolle

> **Stand:** 2027-01-01 | **Version:** 4.5.1 | **Status:** Stable
> **Routen:** `/admin/diagnose`, `/admin/monitor-assets`, `/admin/cms-logs`, `/admin/logs`, `/admin/logs/{operational,security-audit,php-errors,channels}` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_system_info`

## English (summary)

Diagnostic screens are rendered by `CMS/admin/system-monitor-page.php` (sections `diagnose`, `assets`, `logs`, …) and `CMS/admin/logs-page.php` (logs), both backed by `CMS/admin/modules/system/SystemInfoModule.php`. They show database/table state, runtime telemetry, vendor/asset inventory, error reports and log files, and offer maintenance actions (clear cache, optimise/repair/create tables, export a diagnostic report). Since 4.1.0 the table list on `/admin/diagnose` shows estimated row counts from `information_schema` and runs no `COUNT(*)` or `CHECK TABLE` on page load; the explicit "repair tables" action performs `CHECK TABLE`. Operational logs are daily files `CMS/logs/<channel>-YYYY-MM-DD.log` written by `CMS\Logger`; security/business events are stored in `cms_audit_log` by `CMS\AuditLogger`.

## Deutsch

### Diagnose: Datenbank (`/admin/diagnose`)

| Anzeige | Inhalt |
|---|---|
| Datenbankstatus | Verbindung, Server-Version, Größe, Zeichensatz |
| Tabellen | alle CMS-Tabellen mit geschätzter Zeilenzahl (≈, aus `information_schema`) und Größe; fehlende Tabellen werden markiert. Seit 4.1.0 läuft beim Öffnen der Seite kein `COUNT(*)` und kein `CHECK TABLE` mehr (Status „Nicht geprüft“), damit große Tabellen nicht gescannt oder gesperrt werden |
| Berechtigungen | Schreibrechte kritischer Verzeichnisse |
| Runtime-Telemetrie | PHP-Version, Speicherlimit, OPcache, Ausführungszeit |
| Fehlerreports | letzte 15 Einträge aus `cms_error_reports` |
| Veralteter Zugriff auf englische Texte | seit 4.5.0, nur bei Funden: Plugins und Themes, die Spalten wie `title_en` selbst abfragen, mit Datei, Zeile und letztem Tag. Die Spalten entfallen mit 5.0.0; aktualisiere die Erweiterung oder gib die Fundstelle an den Hersteller weiter. Höchstens 200 Stellen, nach 30 Tagen ohne Zugriff verschwinden sie |

| Aktion | Wirkung |
|---|---|
| `clear_cache` | Datei-/APCu-Cache leeren |
| `optimize_db` | `OPTIMIZE TABLE` für CMS-Tabellen; seit 4.3.4 unter der Sperre `schema` wie `create_tables` (während eines Datenbank-Updates oder einer Wiederherstellung „… läuft bereits seit …“). Seit 4.3.6 nur Tabellen mit exakt dem eigenen Präfix (vorher wirkte `_` im Präfix als Platzhalter) |
| `create_tables` | fehlende Tabellen aus `SchemaManager` anlegen; seit 4.3.3 unter der Sperre `schema` (läuft ein Datenbank-Update, eine Wiederherstellung oder eine andere Reparatur, meldet die Aktion „… läuft bereits seit …“ und ändert nichts; ist die Sperrdatei nicht anlegbar, auch bei einem für alle beschreibbaren Sperrverzeichnis, bricht sie mit Ursache und Abhilfe ab, `lock_unavailable`, statt wie die automatische Migration ohne Sperre zu laufen) |
| `repair_tables` | jede Tabelle mit `CHECK TABLE` prüfen und nur auffällige reparieren (ausdrückliche Tabellenprüfung; kann bei großen Tabellen dauern); seit 4.3.3 unter der Sperre `schema` wie `create_tables` |
| `export_diagnostic_report` | Diagnosebericht (System, Datenbank, letzte Logs) als Datei herunterladen: zum Weitergeben an den Support. Geheimnisse (Token, Passwörter, Schlüssel, `Authorization`, Cron-Token in URLs) sind redigiert; seit 4.2.18 sind E-Mail-Adressen auf die Domain (`***@example.org`) und IP-Adressen wie bei Seitenaufrufen gekürzt (IPv4 letztes Oktett, IPv6 48 Bit). Absolute Serverpfade und Hostname bleiben enthalten |
| `clear_error_reports` | Fehlerreports löschen |

### Diagnose: Assets (`/admin/monitor-assets`)

Eine Tabelle aller mitgelieferten Bibliotheken unter `CMS/assets/` und der eigenen Editor.js-Module: Name mit Zweck, Kategorie, Version in 365CMS, Lizenz, Pfad, Größe sowie GitHub- und Website-Link. Schriften sowie CSS und JS des CMS stehen nicht darin. Eigene Module stehen oben, tragen das Badge „Eigenes Modul“ (angepasste Pakete „Angepasst“) und verweisen auf das 365CMS-Repository. Dazu je Paket, welche Funktion es verwendet, der neueste Upstream-Stand (gepflegter Wert mit Prüfdatum, keine Live-Abfrage), bei angepassten Paketen die Art der Anpassung und bei PHP-Bibliotheken, ob sie sich auf diesem Server laden lassen. Suche und Kategoriefilter grenzen die Liste ein; fehlt die Datei, steht „Datei fehlt“ statt der Größe. Quelle ist `CMS\AssetInventory`; Details zu den Bibliotheken: [../../assets/README.md](../../assets/README.md). Seit 4.3.6 nennt die Spalte „Größe“ bei eigenen Modulen zusätzlich die Größe der ausgelieferten minifizierten Fassung (`.min`), sofern sie zur Quelle passt.

#### Stückliste (SBOM, seit 4.4.3)

„Stückliste (SBOM) herunterladen“ (`export_sbom`) liefert die mitgelieferten Fremdpakete als [CycloneDX 1.6](https://cyclonedx.org/) in JSON: Name, Version, Lizenz, Paketkennung (purl für npm oder Packagist), lokale Anpassungen und die Meldeadresse für Sicherheitslücken. Prüfwerkzeuge für bekannte Schwachstellen und die Dokumentation im Einkauf lesen dieses Format. Dieselbe Datei gibt `php CMS/cli.php sbom:export` aus, und zu jedem Release liegt sie unter `https://365cms.de/marketplace/core/365cms/sbom/365CMS-<version>-sbom.cdx.json`.

Enthalten ist nur, was mit dem Core kommt, dazu die Pakete innerhalb von Paketen (Bootstrap und Popper in Tabler, DejaVu in dompdf). Plugins, Themes, PHP, Datenbank und Webserver fehlen. Bei angepassten Paketen sagt eine Fundstelle zur Version nichts darüber, ob der betroffene Teil in 365CMS noch enthalten ist.

### Fehlerreports

Viele Admin-Fehlermeldungen bieten „Fehler melden“ an. Der Bericht wird über `POST /admin/error-report` (CSRF `admin_error_report`) mit Titel, Nachricht, Fehlercode, Quell-URL, Fehlerdaten und Kontext in `cms_error_reports` gespeichert und erscheint unter `/admin/diagnose`.

### Protokolle (`/admin/logs`)

| Menüpunkt | Route | Inhalt | Aktionen |
|---|---|---|---|
| Übersicht | `/admin/logs` | Kennzahlen, letzte Ereignisse aller Quellen. Das Badge `logs` zeigt neue Fehler auf der Kachel und summiert am Sidebar-Link *Website-Zustand* bzw. *Berichte*. | `clear_all_cms_logs`, `export_diagnostic_report`, `run_audit`, `clear_log` |
| Operativer Log | `/admin/logs/operational` | Einträge aus den Kanal-Logdateien (Warnung und höher) | `clear_all_cms_logs` |
| Sicherheits-Audit-Log | `/admin/logs/security-audit` | `cms_audit_log` (Anmeldungen, Rollen, Plugins, Themes, Einstellungen, Sicherheit) | `run_audit`, `clear_log` (älter als 30 Tage) |
| PHP-Fehlerlog | `/admin/logs/php-errors` | `CMS_ERROR_LOG` (Standard `CMS/logs/error.log`), Einträge seit dem letzten Tageslauf; ältere Tage als `error-JJJJ-MM-TT.log` unter *Kanal-Logs* | `clear_logs` |
| Kanal-Logs & Update-Historie | `/admin/logs/channels` | einzelne Logdateien je Kanal (`?log_file=`), Update-Historie | `clear_cms_log` |

`/admin/cms-logs` leitet auf `/admin/logs` um (Alias für alte Links).

### Logging im Code

| Komponente | Ziel | Hinweise |
|---|---|---|
| `CMS\Logger` | `CMS/logs/<kanal>-JJJJ-MM-TT.log` | Kanäle über `Logger::instance()->withChannel('admin.posts')`; Mindest-Level `WARNING`, mit `CMS_DEBUG` `DEBUG` oder per Konstante `LOG_LEVEL` (Groß-/Kleinschreibung egal; ein unbekannter Wert gilt als nicht gesetzt); ab `CRITICAL` zusätzlich ins Audit-Log. Seit 4.3.11 steht eine gleiche Warnung desselben Kanals höchstens einmal je Stunde und mindestens einmal je Tagesdatei; der nächste Eintrag nennt die Zahl der Wiederholungen. Konstante `LOG_REPEAT_SECONDS` ändert die Zeit, `0` schaltet das Zusammenfassen ab, ebenso `CMS_DEBUG`. Fehler (`ERROR` und höher) werden immer geschrieben |
| Editor-Skripte (Browser) | Browser-Konsole | Status-Meldungen von `editor-init.js` und `admin-content-editor.js` (`info`/`log`, z. B. `[EditorJS] [EJS-CHAIN-…]`) erscheinen seit 4.3.6 nur mit `CMS_DEBUG`: Admin- und Mitgliederbereich setzen dann `data-cms-debug="1"` am `<body>`. Warnungen und Fehler erscheinen immer |
| `CMS\AuditLogger` | `cms_audit_log` | Kategorien `auth`, `content`, `theme`, `plugin`, `user`, `setting`, `media`, `system`, `security` |
| Sicherheitsereignisse | `cms_security_log` | Firewall, Anti-Spam, Formulare, Community; volle IP-Adresse, seit 4.2.17 nach 7 Tagen gelöscht (Regel `security_log`) |
| Vorprüfung | `CMS/logs/preflight-JJJJ-MM-TT.log` | seit 4.3.2: Wirft eine Einzelprüfung von `Ops\Preflight` (Update-Seite, `cli.php check` und andere Befehle), steht hier Profil, Prüfung, Klasse, Meldung und Fundstelle der Ausnahme; die Zeile der Vorprüfung meldet nur „Prüfung fehlgeschlagen“ |
| PHP-Fehler | `CMS_ERROR_LOG` | per `ini_set('error_log', …)`; der Tageslauf der Datenaufbewahrung benennt eine nicht leere Datei im Log-Verzeichnis in `error-JJJJ-MM-TT.log` um, danach gilt die Frist der Tages-Logdateien (30 Tage) |

Geheimnisse, Tokens und vollständige Inhalte werden nicht protokolliert; Logtexte werden gekürzt und von Steuerzeichen bereinigt. Seit 4.2.20 maskiert `Logger` auch zusammengesetzte Namen (`client_secret=`, `access_token=`, `secret_key=`) und die JSON-Schreibweise (`"client_secret":"…"`). Seit 4.3.2 maskieren `Logger`, `AuditLogger` und die Konsole (`Ops\Redactor`) Zugangsdaten in Texten mit denselben Mustern (`Logger::maskCredentialsInText()`), darunter den Wert von `Authorization:` und `Proxy-Authorization:` (das Verfahren wie `Basic` bleibt sichtbar) und URLs mit leerem Benutzer (`redis://:***@cache:6379`). IP-Adressen in Meldungen der Ratenbegrenzung (Passwort-Reset, E-Mail-Bestätigung, E-Mail-Änderung) werden seit 4.2.15 gekürzt; volle Adressen stehen nur im Sicherheitsprotokoll und im Audit-Log. Die Log-Ansicht bleibt seit 4.2.15 auch bei ungültigem UTF-8 und angeschnittenen großen Dateien lesbar. Seit 4.3.4 maskieren Mail-Protokoll (`cms_mail_log`, auch die Mail-Warteschlange), Zahlungsereignisse (`payment_events.error`), Webhook-Protokoll und die Fehlertexte von Azure und Entra die Fehlermeldungen der Gegenstelle mit `Ops\Redactor::foreignText()`: Zugangsdaten, Token, PEM-Blöcke, E-Mail- und IP-Adressen erscheinen als `[entfernt]`, Steuerzeichen werden zu Leerzeichen, und gekürzt wird erst nach dem Maskieren. Audit-Beschreibungen maskieren Zugangsdaten wie die Metadaten (Benutzernamen und Adressen bleiben dort lesbar). Bestehende Einträge bleiben unverändert; die vollständige Ursache steht maskiert im Datei-Log.

### Verwandte Dokumente

[README.md](README.md) · [../info/INFO.md](../info/INFO.md) · [../system-settings/MONITORING.md](../system-settings/MONITORING.md) · [../../core/SERVICES.md](../../core/SERVICES.md)
