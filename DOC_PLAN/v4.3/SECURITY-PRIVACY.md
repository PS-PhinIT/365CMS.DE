# 365CMS 4.3: Sicherheit und Datenschutz

> **Stand:** 2026-12-07 | **Katalog:** V43-01, V43-02, V43-05 | **Status:** Spezifikation | **Ausgeliefert:** 4.3.0 (14.12.2026)

## Bedrohungen und Maßnahmen: Konsole

| # | Bedrohung | Maßnahme | Prüfung |
|---|---|---|---|
| C1 | `cli.php` wird über den Webserver aufgerufen | SAPI-Prüfung als erste Anweisung (404, keine Ausgabe), `.htaccess`-Regel `^cli\.php$ [F]`, nginx `location = /cli.php { return 404; }`; das Releasepaket prüft beide Regeln | Web-Aufruf liefert 404 ohne Inhalt, auch mit `?help` und POST |
| C2 | Passwort in Prozessliste oder Shell-Verlauf | keine Passwort-Optionen; nur `--password-stdin` | Parser lehnt `--password=` ab (Exit 2) |
| C3 | Lauf als root legt Dateien an, die PHP-FPM nicht schreiben kann | Abbruch mit Exit 4 ohne `--allow-root`; `check` meldet Besitzer von `cache/`, `uploads/`, `backups/` | Test mit simuliertem `posix_geteuid() === 0` |
| C4 | Plugin-Befehl überschreibt Core-Befehl oder umgeht Audit | reservierte Namensräume, Audit und Sperre im `Application`-Rahmen statt im Befehl | Plugin registriert `cache:clear` → verworfen, Meldung auf STDERR |
| C5 | Defektes oder bösartiges Plugin verhindert jeden Rettungsweg | `--no-plugins` | `status` mit werfendem Plugin: Exit 0 mit `--no-plugins` |
| C6 | Secrets in JSON-Ausgabe, Diagnose oder Logs | `Redactor` auf `data`, `context`, Diagnosebericht; Ausnahmen nur als Klasse und Code | Prüfung mit präparierten Werten (SMTP-Passwort, S3-Schlüssel, Cron-Token, JWT, Datenbank-DSN) |
| C7 | Zerstörende Befehle in Skripten ohne Absicht | `--yes` Pflicht ohne Terminal; im Terminal Rückfrage mit Eingabe des Ziels (z. B. Sicherungsname) | Exit 2 ohne `--yes` |
| C8 | Konsolenzugang = Vollzugriff ohne Spur | Audit mit `source=cli`, `os_user`, Befehl; Logger-Kanal `cli` | jeder S/Z-Befehl erzeugt genau einen Eintrag |
| C9 | Gleichzeitige Läufe zerstören Daten (Wiederherstellung während Sicherung, doppelter Mailversand) | `JobLock` für alle schreibenden Wege, auch Admin | Abnahme in [WORKER-PREFLIGHT.md](WORKER-PREFLIGHT.md#abnahme) |
| C10 | OPcache-Reset aus der Konsole wirkt nicht und wiegt in falscher Sicherheit | Reset-Marke für den Web-Prozess; `status` zeigt offene Marke | Marke wird beim nächsten Web-Request entfernt |

Die Konsole hat keine eigene Anmeldung: Wer PHP-Code als Besitzer der Installation ausführen kann, kann ohnehin
`config/app.php` lesen. Die Maßnahmen zielen deshalb auf Nachvollziehbarkeit, Fehlbedienung und den Webzugriff,
nicht auf Zugriffskontrolle gegen den Dateibesitzer.

## Bedrohungen und Maßnahmen: Alarme

| # | Bedrohung | Maßnahme | Prüfung |
|---|---|---|---|
| A1 | Alarm-Mail oder Webhook enthält Secrets, Mail-Adressen oder IP-Adressen | Kontext-Positivliste, Schlüssel- und Mustersperren ([ALERTING.md, Kontext](ALERTING.md#kontext)); keine `getMessage()`-Texte | Prüfung mit Ausnahme, deren Meldung ein Passwort und eine Adresse enthält |
| A2 | Alarmflut (Angriff erzeugt tausende Firewall-Treffer → tausende Mails) | Cooldown je Schlüssel, globales Mail-Budget je Stunde, Zusammenfassung statt Einzelmail | 1 000 `raise()` in einer Minute → höchstens eine Mail je Schlüssel, Zähler 999 |
| A3 | Schleife: Mail-Ausfall → Alarm per Mail → Mail-Ausfall | Rekursionsschutz je Kanal, Tiefe 1 in Hooks | Mail-Kanal wirft → kein zweiter Versuch über die Warteschlange für `mail.*` |
| A4 | Angreifer setzt Alarmempfänger auf eigene Adresse | Änderung nur mit `manage_alerts`, CSRF, Audit `alerts.settings_changed`; Bestätigungsmail an die bisherige Adresse | Änderung ohne Recht → 403 |
| A5 | Webhook-Ziel im internen Netz (SSRF) | vorhandene Prüfung von `WebhookService` (Host-Auflösung, private Netze) gilt unverändert | – |
| A6 | Gefälschter Webhook beim Empfänger | Signatur `v1=` HMAC-SHA256 über `timestamp.body` wie alle Webhooks; Zeitstempel im Kopf | – |
| A7 | Plugin löst massenhaft Alarme mit eigenen Schlüsseln aus und füllt die Tabelle | Obergrenze 1 000 Zeilen, `plugin:*`-Schlüssel zuerst verworfen | – |
| A8 | Bestätigen per GET-Link (CSRF) | Bestätigen nur per POST mit CSRF-Token `admin_alerts` | – |

## Datenschutz

- `alert_state` speichert keine personenbezogenen Daten außer der Konto-ID der bestätigenden Person
  (`acknowledged_by`), die beim endgültigen Löschen des Kontos auf `NULL` gesetzt wird.
- Sicherheitsalarme nennen Anzahlen und Zeitfenster, keine IP-Adressen oder Benutzernamen. Wer Details braucht,
  folgt dem Link in das Sicherheitsprotokoll (Rechteprüfung dort).
- Alarm-Mails gehen nur an Adressen aus `monitor_alert_email`. Der Betreiber dokumentiert sie im Verzeichnis der
  Verarbeitungstätigkeiten (Zweck: Betriebssicherheit). Webhook-Empfänger sind Auftragsverarbeiter, wenn sie extern
  betrieben werden; die Admin-Seite weist darauf hin.
- Die Konsole schreibt den OS-Benutzernamen ins Audit-Log. Das ist ein Kontobezeichner des Servers, kein Merkmal
  einer Person außerhalb des Betriebs.
- Aufbewahrung: `alert_state` 90 Tage nach Entwarnung, Logger-Kanäle `cli` und `alerts` wie alle Logdateien
  (Regel `log_files`, Standard 30 Tage), Audit-Log nach Einstellung.

## Webserver-Regeln (Releasepaket)

```apache
# .htaccess, Abschnitt „Block access to sensitive files“
RewriteRule ^cli\.php$ - [F,L,NC]
```

```nginx
location = /cli.php { return 404; }
location ^~ /cache/ { deny all; }
```

Das nginx-Beispiel in `DOC/INSTALLATION.md` erhält beide Blöcke; AP-18 (nginx gegen einen laufenden Server) prüft
sie mit.
