# 365CMS Projektdokumentation | Admin: Mail & Azure OAuth2

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Route:** `/admin/mail-settings` (Tabs `transport`, `azure`, `graph`, `logs`, `queue`) | **Capability:** lesen `manage_settings` oder `manage_system`, schreiben `manage_settings` | **CSRF-Aktion:** `admin_mail_settings`

## English (summary)

Outgoing mail is configured at `/admin/mail-settings` (`CMS/admin/mail-settings.php` → `CMS/admin/modules/system/MailSettingsModule.php` → `CMS/admin/views/system/mail-settings.php`). Transport is PHP `mail()` or SMTP (Symfony Mailer under `CMS/assets/mailer/`), optionally with Microsoft 365 **Azure OAuth2 / XOAUTH2** (`AzureMailTokenProvider`). A separate Microsoft Graph app registration (`GraphApiService`) provides tokens for Graph-based features and plugins. Mail can be queued (`cms_mail_queue`, `MailQueueService`) and is processed by `cron.php`. All settings live in the `mail` settings group; secrets are stored with authenticated encryption (`SettingsService` → `CryptoService`, prefix `enc:v2:`, since 4.0.0; older `enc:` values are re-encrypted automatically). Since 4.0.0 `cms_mail()` honours a `Content-Type: text/plain` header, and the PHP `mail()` path encodes non-ASCII subjects and sender names (RFC 2047).

## Deutsch

### Tabs und Aktionen

| Tab | Aktionen |
|---|---|
| `transport` | `save_transport`, `send_test_email` |
| `azure` | `save_azure`, `clear_azure_cache` |
| `graph` | `save_graph`, `test_graph_connection`, `clear_graph_cache` |
| `logs` | `clear_logs` |
| `queue` | `save_queue`, `run_queue_now`, `release_queue_stale`, `enqueue_queue_test` |

### Transport

| Feld | Werte |
|---|---|
| Treiber (`driver`) | `mail` (PHP-`mail()`) oder `smtp` |
| SMTP-Host / Port / Verschlüsselung | z. B. `smtp.office365.com`, 587, `tls`. `tls` verlangt STARTTLS und bricht ohne TLS ab, `ssl` verbindet mit implizitem TLS (meist Port 465), leer bedeutet ohne Verschlüsselung und ohne automatisches STARTTLS. Zeitlimit je Verbindung und Lesevorgang 15 s |
| Authentifizierung (`auth_mode`) | `credentials` (Benutzername + Passwort) oder `oauth2` (Azure OAuth2 / XOAUTH2) |
| Benutzername / Passwort | Passwort verschlüsselt gespeichert (seit 4.0.0 authentifiziert über `CryptoService`, siehe [../../core/SECURITY.md](../../core/SECURITY.md)); „Passwort löschen“ entfernt es |
| Absender (`from_email`, `from_name`) | Fallback `SMTP_FROM_EMAIL` / `SMTP_FROM_NAME` aus `config/app.php` |

`send_test_email` verschickt eine Testmail an die angegebene Adresse und zeigt den verwendeten Transport an.

Seit 4.2.16 ist die mitgelieferte `symfony/mailer` auf 8.1.12 aktualisiert: Mit `tls` weicht der Mailer bei abgelehntem `EHLO` nicht mehr auf eine unverschlüsselte Verbindung aus (CVE-2026-133751, CVE-2026-133755).

Ohne gespeicherte Einstellungen gilt: ist `SMTP_HOST` in `config/app.php` gesetzt, wird SMTP verwendet, sonst `mail()`.

### Azure OAuth2 (SMTP mit Microsoft 365)

| Feld | Hinweis |
|---|---|
| Tenant-ID, Client-ID, Client-Secret | App-Registrierung in Entra ID; Secret verschlüsselt |
| Postfach (`azure_mailbox`) | Absenderpostfach für XOAUTH2 |
| Scope (`azure_scope`) | Standard `https://outlook.office365.com/.default` |
| Token-Endpunkt | optional, Standard `login.microsoftonline.com/<tenant>/oauth2/v2.0/token` |

Die App benötigt die Anwendungsberechtigung `SMTP.SendAsApp`, das Postfach muss für SMTP AUTH freigegeben und dem Dienstprinzipal zugeordnet sein. `clear_azure_cache` verwirft das zwischengespeicherte Token.

### Microsoft Graph

Eigene App-Registrierung (Client-Credentials) für Graph-Zugriffe, z. B. durch M365-Plugins: Tenant-ID, Client-ID, Secret, Scope (Standard `https://graph.microsoft.com/.default`), Basis-URL, Token-Endpunkt. `test_graph_connection` holt ein Token und meldet Erfolg/Fehler; `clear_graph_cache` leert den Token-Cache. API-Test auch per `POST /api/v1/admin/graph/test`.

### Mail-Log

`cms_mail_log` protokolliert jeden Versand (Empfänger, Betreff, Status, Fehler, Transport, Metadaten). `clear_logs` leert das Protokoll; einsehbar auch über `GET /api/v1/admin/mail/logs`. Seit 4.3.4 ist der Fehlertext maskiert (`Ops\Redactor::foreignText()`, höchstens 500 Zeichen): Zugangsdaten, Token, E-Mail- und IP-Adressen aus der Antwort des SMTP-Servers oder von Azure stehen als `[entfernt]`, Steuerzeichen werden zu Leerzeichen. Empfänger, Host und Port stehen weiter in eigenen Spalten bzw. in den Metadaten. Dieselbe Maske gilt für den Fehlertext der Mail-Warteschlange.

### Mail-Queue

| Option | Standard | Bereich |
|---|---|---|
| `queue_enabled` | an | – |
| `queue_batch_size` | 10 | 1–100 |
| `queue_max_attempts` | 5 | 1–20 |
| `queue_retry_delay_seconds` | 300 | 60–86400 |
| `queue_throttle_delay_seconds` | 900 | 60–86400 (bei Drosselung durch den Provider) |
| `queue_lock_timeout_seconds` | 900 | 60–86400 |
| `queue_rate_limit_per_minute` | 8 | 1–600 |

- **Verarbeitung:** `cron.php --task=mail-queue` (CLI) oder Web-Cron mit Token. Die Seite zeigt die fertige CLI-Zeile und die Web-Cron-URL; als Token-Header wird `X-CMS-Cron-Token` empfohlen. Die Option `regenerate_queue_cron_token` erzeugt beim Speichern (`save_queue`) einen neuen Token.
- `run_queue_now` verarbeitet fällige Jobs sofort, `release_queue_stale` gibt hängende Jobs (älter als Lock-Timeout) frei; Jobs, die ihre Versuche bereits aufgebraucht haben (der Versand hat den Worker wiederholt abgebrochen), werden dabei endgültig als fehlgeschlagen markiert (`error_category = stale_lock`). Dasselbe geschieht seit 4.2.20 automatisch zu Beginn jedes Queue-Laufs. `enqueue_queue_test` legt eine Test-Mail in die Queue. Seit 4.3.0 nimmt `run_queue_now` dieselbe Sperre wie der Cron-Worker (`mail-queue`); läuft der Worker gerade, meldet die Seite „Die Mail-Queue-Verarbeitung läuft bereits seit …“. Bis 4.2 startete der Knopf einen zweiten Durchgang neben einem laufenden Worker (jeder Job wurde dabei nur einmal übernommen).
- Fehlgeschlagene Jobs werden mit Fehlerkategorie erneut eingeplant, bis `queue_max_attempts` erreicht ist. Die Wartezeit verdoppelt sich seit 4.2.12 je Versuch, ausgehend von `queue_retry_delay_seconds` (Standard: 300, 600, 1.200, 2.400 s), höchstens ein Tag; eine vom Mailer empfohlene Wartezeit hat Vorrang, die Drosselung des Anbieters wartet fest `throttle_delay_seconds` und pausiert den Batch.
- Lehnt der Mail-Server die Anmeldung, die Absenderadresse oder den Server selbst ab (z. B. `553 Sender address rejected`, `5.7.60`, Sperrliste), endet der Lauf, und alle Mails bleiben ohne gezählten Versuch offen (Kategorie `configuration`, Absender und Sperrliste seit 4.4.6). Eine mehr als drei Tage alte Mail gilt als fehlgeschlagen, wenn ihr Absender erneut abgelehnt wird; bei der ersten Ablehnung bleibt sie immer offen. Ein unbekannter Empfänger oder ein fehlender Anhang betrifft nur die eine Mail.
- Seit 4.4.4 entscheidet der SMTP-Antwortcode: 4xx (etwa Greylisting) wird später erneut versucht, 5xx zum Empfänger ist endgültig. Lehnt der Server Anmeldung oder Absender ab, stoppt der Lauf; die Mails bleiben ohne gezählten Versuch in der Warteschlange.
- Seit 4.4.6: Hat die abgelehnte Mail eine eigene Absenderadresse (etwa die der Formulare), warten nur die Mails dieses Absenders; der Lauf geht mit den übrigen weiter. Abgelehnte Mails stehen in den nächsten Läufen hinter allen anderen, auch hinter Newslettern, und kommen dort reihum an die Reihe. Falsche Zugangsdaten ändern die Reihenfolge nicht.
- Endgültig fehlgeschlagene Mails lassen sich im Reiter *Warteschlange* einzeln oder alle erneut senden (`retry_failed`) oder löschen (`delete_failed`).
- **Mail-Server nicht erreichbar (seit 4.2.12):** Scheitert ein Job an Zeitüberschreitung oder abgelehnter Verbindung (Kategorie `network`), bricht der Batch nach diesem Job ab; die übrigen Jobs bleiben ohne gezählten Versuch fällig und laufen im nächsten Durchgang.
- **Reihenfolge (seit 4.1.0):** Fällige Jobs aus dem Massenversand (Quellen `newsletter`, `cms-feed-digest` seit 4.2.11 `community` und seit 4.6.2 `member-contents`, `MailQueueService::BULK_SOURCES`) werden erst nach allen anderen fälligen Jobs versendet. Passwort-Reset, Registrierung, E-Mail-Änderung und MFA-Hinweise warten so nicht hinter einer laufenden Kampagne; innerhalb jeder Gruppe gilt weiter die Reihenfolge nach Fälligkeit.
- **Aufbewahrung (seit 4.1.0):** Versendete und endgültig fehlgeschlagene Jobs werden nach 30 Tagen gelöscht (Regel `mail_queue`), Einträge des Mail-Protokolls nach 90 Tagen (Regel `mail_log`); offene Jobs bleiben. Fristen über den Filter `cms_mail_retention_days`, Übersicht unter Einstellungen → Löschfristen.
- **Cron-Sperre (seit 4.1.0):** Die Queue hat eine eigene Sperre (seit 4.3.0 `cache/locks/mail-queue.lock`, vorher `cache/.cron-mail.lock`). Läuft gerade eine lange stündliche oder tägliche Aufgabe (Sperre `cache/locks/cron.lock`), verarbeitet ein Aufruf mit `task=mail-queue` oder `task=all` trotzdem die Queue und überspringt den Rest. Eine Sperre gilt, solange der Prozess lebt, der sie hält; bricht ein Lauf ab, ist sie sofort wieder frei. Für den Übergang von 4.2 werden die alten Dateien unter `cache/` mitgeprüft und mitgehalten. Das Sperrverzeichnis lässt sich mit `CMS_LOCK_PATH` verlegen ([INSTALLATION.md](../../INSTALLATION.md)).

### Für Entwickler

```php
$mail = \CMS\Services\MailService::getInstance();
$result = $mail->sendDetailed('kunde@example.com', 'Betreff', '<p>HTML-Inhalt</p>');
// $result['success'], $result['error'], $result['transport']
```

Header-Injection wird verhindert (gesperrte Headernamen, Längenbegrenzung Betreff 255 / Body 200 000 Zeichen).

Der Helfer `cms_mail($to, $subject, $body, $headers)` versendet HTML (bzw. reiht es bei aktiver Queue ein). Seit 4.0.0 gilt ein Header `Content-Type: text/plain` als Wunsch nach reinem Text: Der Body wird dann über `sendPlain()` bzw. `enqueuePlain()` als reiner Text versendet, statt als HTML interpretiert zu werden. Beim Versand über PHP-`mail()` (Treiber `mail` oder Fallback ohne Symfony Mailer) werden Betreff und Absendername mit Umlauten seit 4.0.0 nach RFC 2047 kodiert.

### Verwandte Dokumente

[SYSTEM.md](SYSTEM.md) · [MONITORING.md](MONITORING.md) · [../../assets/mailer/README.md](../../assets/mailer/README.md)
