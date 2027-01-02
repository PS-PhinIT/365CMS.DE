# 365CMS Projektdokumentation | Admin: Monitoring, Cron & Alarme

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Routen:** `/admin/monitor-response-time`, `/admin/monitor-cron-status`, `/admin/monitor-disk-usage`, `/admin/monitor-scheduled-tasks`, `/admin/monitor-health-check`, `/admin/monitor-email-alerts`, `/admin/monitor-warnings` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_system_info`

## English (summary)

The monitoring pages are tiles in the category *Monitore*: on the **Website-Zustand** tile page in the *Classic* sidebar profile and on **Berichte** in *Structured* ([../ADMIN-MENU.md](../ADMIN-MENU.md)). They are rendered by `CMS/admin/system-monitor-page.php` with `CMS/admin/modules/system/SystemInfoModule.php` (views in `CMS/admin/views/system/`). Trend data is collected hourly by `MonitoringTrendService`; the page formerly called *E-Mail-Benachrichtigungen* is *Website-Zustand → Alarme* since 4.3.0; security alerts by `SecurityAlertService` (since 4.3.0 reported as alerts `security.*`). Scheduled work runs through `CMS/cron.php` → `CronRunnerService` with the tasks `all`, `mail-queue`, `hourly`, `daily`, `feeds` (and generic `cms_cron_*` hooks). Web cron requires the token shown under *Settings → E-Mail & OAuth2 → Queue*. Since 4.3.0 the central `AlertService` keeps one state row per alert key in `alert_state` (UTC), debounces repeats with a cooldown per severity (30/60/240/1440 min, `security.*` keeps `security_alert_cooldown_minutes`), caps alert mails at `alerts.max_mails_per_hour` (20, a quarter of it reserved for `critical` since 4.3.2) and sends an hourly summary of suppressed repeats. Since 4.3.2 `alert_state` takes no new `plugin:*` keys once it holds 1,000 rows.

## Deutsch

### Seiten

| Route | Inhalt | Aktionen |
|---|---|---|
| `/admin/monitor-response-time` | Antwortzeit der Startseite und Verlauf, Schwellwert `monitor_response_threshold_ms` (Standard 800 ms). Seit 4.1.0 ohne Loopback bei jedem Aufruf: Wert aus dem Cache (10 min), sonst aus dem stündlichen Snapshot (max. 2 h), sonst einmal live gemessen. Auf `php -S` ohne `PHP_CLI_SERVER_WORKERS` „nicht messbar“ | „Jetzt messen“ (`?measure=now`) |
| `/admin/monitor-cron-status` | Letzte Läufe je Task, Ursache des letzten Fehlschlags (Aufgabe, fehlgeschlagene Schritte oder Ausnahmeklasse), Cron-URL/CLI-Befehl, Verlauf | `run_cron_direct`, `run_cron_loopback` |
| `/admin/monitor-disk-usage` | Belegung von Uploads, Cache, Logs, Backups, Datenbank; Schwellwert `monitor_disk_threshold_percent` (85 %) | – |
| `/admin/monitor-scheduled-tasks` | Registrierte `cms_cron_*`-Hooks und Zeitpläne | – |
| `/admin/monitor-health-check` | Gesamtprüfung (Datenbankverbindung, Schreibrechte für `cache`, `uploads` und `logs`, Antwortzeit, Speicherbelegung), optional Abfrage eines externen Health-Endpunkts. Antwortzeit und Health-Endpunkt nutzen dieselben Cache-Werte (10 min) wie die Warnzentrale | „Jetzt prüfen“ (`?measure=now`) |
| `/admin/monitor-email-alerts` | *Website-Zustand → Alarme* (bis 4.2 „E-Mail-Benachrichtigungen“): offene Alarme, Alarm-Einstellungen, Testalarm, Empfänger und Schwellen ([Seite](#seite-website-zustand--alarme)) | `send_monitoring_test_email`; mit `manage_alerts` zusätzlich `save_monitoring_alerts` (seit 4.3.2), `save_alert_settings`, `acknowledge_alert`, `resolve_alert` (Entwarnen, seit 4.3.3), `send_test_alert`, `save_plugin_alert_types` |
| `/admin/monitor-warnings` | **Warnzentrale**: gesammelte Warnungen aus allen Bereichen. Update-Warnungen lesen seit 4.1.0 nur die zwischengespeicherten Update-Prüfungen (kein Remote-Abruf), der Medien-Scan gilt 30 min | `ignore_warning_center_warning`, `snooze_warning_center_warning` (1/3/7/14/30 Tage), `restore_warning_center_warning` |

### Empfänger, Schwellen und Sicherheitsalarme

Bis 4.2 hieß die Seite *E-Mail-Benachrichtigungen*; die Optionen gelten weiter und steuern seit 4.3.0 den Mail-Kanal der [Alarme](#alarmierung-seit-430).

| Option | Standard | Bedeutung |
|---|---|---|
| `monitor_email_notifications_enabled` | aus | Alarm-Mails des Betriebs versenden (seit 4.3.0 der Mail-Kanal der Alarme) |
| `monitor_alert_email` | leer (Admin-E-Mail) | Empfänger, seit 4.3.0 bis zu fünf Adressen (Komma, Semikolon oder Leerzeichen; beim Speichern geprüft und mit „, “ abgelegt). Die Test-E-Mail geht an die erste |
| `monitor_response_threshold_ms` | 800 | Alarm bei langsamer Antwort |
| `monitor_disk_threshold_percent` | 85 | Alarm bei Speicherbelegung |
| `monitor_health_endpoint_enabled` / `_path` | aus / `/health` | Health-Endpunkt mitprüfen. Seit 3.4.12 stellt der Core `GET /health` bereit (JSON `status`/`database` mit den Werten `ok` oder `error`, HTTP 200 bzw. 503; bei abgeschalteter Option 404, außer die Datenbank ist nicht erreichbar); ein abweichender Pfad muss vom Webserver oder einem Plugin bereitgestellt werden |
| `security_email_notifications_enabled` | aus | Sicherheitsalarme |
| `security_alert_bruteforce_threshold` | 15 | fehlgeschlagene Logins im Fenster |
| `security_alert_antispam_threshold` | 10 | Anti-Spam-Ablehnungen im Fenster |
| `security_alert_firewall_threshold` | 10 | Firewall-Blockaden im Fenster |
| `security_alert_window_minutes` | 60 | Betrachtungsfenster |
| `security_alert_cooldown_minutes` | 180 | Mindestabstand zwischen gleichen Alarmen |

Seit 4.3.0 meldet der stündliche Sicherheits-Scan jede überschrittene Schwelle als Alarm `security.bruteforce`, `security.antispam` oder `security.firewall` (siehe [Quellen](#quellen)); Schwellen, Fenster und Cooldown bleiben die Werte oben. Der Text nennt Anzahl, Schwelle, Fenster und bis zu fünf Beispiele je Art mit Grund bzw. Regel und Pfad ohne Query-String; keine IP-Adressen (auch nicht gekürzt), Tokens, Formulardaten oder Konten. Die Mail geht nur mit beiden Schaltern hinaus; Admin-Hinweis und Webhook melden auch ohne Mail. Das Badge der Security-Alarmierung zeigt „Aktiv“, wenn beide Schalter an sind und `monitor_alert_email` mindestens eine gültige Adresse enthält; bis 4.3.1 zeigte es bei mehreren Adressen fälschlich „Inaktiv“. Die gekürzten Adressen (IPv4 `203.0.113.0`, IPv6 die ersten 48 Bit, `2001:db8:85a3::`; `TrackingService::anonymizeIp()`) zeigt weiterhin die Übersicht in der Warnzentrale. Seit 4.4.3 meldet die tägliche [Dateiprüfung](../security/SECURITY-AUDIT.md#dateien-gegen-das-release-prüfen-seit-443) Abweichungen vom Release als `security.files_changed`.

### Alarmierung (seit 4.3.0)

Der `AlertService` (`CMS/core/Services/Alerts/`) ist der gemeinsame Weg für Alarme aus Cron, Sicherung, Update, Datenbank-Update, Mail-Warteschlange, Sicherheits-Scan und Plugins. Angeschlossen sind die [Quellen mit Ereignis](#quellen) und die stündlichen [Prüfer](#prüfer); verwaltet werden die Alarme auf der [Seite *Website-Zustand → Alarme*](#seite-website-zustand--alarme).

Kanäle in fester Reihenfolge; scheitert einer, laufen die anderen weiter:

| Kanal | Wann | Wie |
|---|---|---|
| Admin-Hinweis | ab `warning` | Hinweis „Alarme“ in der Seitenleiste mit der Schwere als Text („Kritisch“, „Fehler“, „Warnung“). `warning` bis zur Bestätigung oder Entwarnung (gelb), `error`/`critical` bis zur Bestätigung, auch nach der Entwarnung (rot) |
| Webhook | ab `alerts.webhook_min_severity`, nur wenn ein aktiver Empfänger `alert.raised` abonniert hat | Ereignis `alert.raised` mit Schlüssel, Quelle, Schwere, Titel, Text, Beginn der Phase, Anzahl, unterdrückten Wiederholungen und Kontext ([WEBHOOKS.md](WEBHOOKS.md#ereignisse)). Bei `critical` im Cron oder auf der Konsole wird direkt nach dem Alarm zugestellt (5 s Budget, bei der stündlichen Zusammenfassung einmal je Lauf; seit 4.3.4 hält die Zustellung das Budget bis auf etwa 1 s ein, auch wenn Empfänger nicht antworten); schaltet diese Zustellung einen Empfänger ab, folgt seit 4.3.2 auch dabei der Alarm `webhook.endpoint_disabled:<id>`. Alarme der Quelle `webhook` gehen nie per Webhook |
| Mail | `monitor_email_notifications_enabled` an (für `security.*` zusätzlich `security_email_notifications_enabled`), ab `alerts.mail_min_severity` | Klartext an bis zu fünf Adressen aus `monitor_alert_email` (Komma-getrennt), Betreff `[365CMS][<Schwere>] <Titel> – <Site-Name>`, Link zur Alarmübersicht. `critical`, `error` und Entwarnungen gehen direkt hinaus (scheitert das, einmal über die Warteschlange, seit 4.4.6 nur, wenn sie eingeschaltet ist), `warning` über die Warteschlange. Alarme `mail.*` der Mail-Warteschlange gehen nur direkt |


- **Schlüssel:** Jeder Alarm hat einen festen Schlüssel wie `cron.failed:daily` oder `backup.failed:full`; gleiche Ursache, gleicher Schlüssel. `alert_state` hält je Schlüssel die laufende Phase: zuerst und zuletzt ausgelöst, Anzahl, letzte Zustellung, unterdrückte Wiederholungen, Bestätigung und Entwarnung (alle Zeiten in UTC).
- **Zustellung:** Der erste Alarm einer Phase wird zugestellt. Wiederholungen im Cooldown der Schwere werden nur gezählt; steigt die Schwere (`warning` → `error`), geht der Alarm sofort hinaus. Nach Ablauf des Cooldowns stellt der stündliche Cron eine Zusammenfassung zu („n× seit letzter Meldung“).
- **Entwarnung und neue Phase:** Meldet die Quelle das Ende, ist der Alarm entwarnt; nach einer Zustellung mit `error` oder `critical` geht eine Entwarnungsmail hinaus (abschaltbar über `alerts.send_resolved`). Tritt der Zustand wieder auf, beginnt eine neue Phase. Ab `error` wird sie sofort zugestellt; eine neue Phase mit `warning` oder `info` innerhalb des Cooldowns der letzten Zustellung wird nur gezählt, damit ein flatternder Zustand nicht jede Stunde mailt.
- **Mail-Budget:** Höchstens `alerts.max_mails_per_hour` Alarm-Mails je Stunde (UTC), auch für Entwarnungen. Seit 4.3.2 bleibt ein Viertel davon (abgerundet, bei 20 also 5) `critical`-Alarmen vorbehalten: `warning`, `error` und Entwarnungen gehen höchstens bis zum Rest (bei 20 also 15), `critical` bis zum vollen Budget; unter 4 Mails je Stunde gibt es keine Reserve. Darüber werden Mails gezählt (`alerts.mail_budget_dropped`) und im Log-Kanal `alerts` vermerkt; Admin-Hinweis und Webhook laufen weiter. Eine verworfene Mail wird nicht nachgeholt, auch nicht mit der stündlichen Zusammenfassung; `error` und `critical` bleiben bis zur Bestätigung als Admin-Hinweis stehen.
- **Gescheiterte Mail (seit 4.4.6):** Lässt sich eine Alarm-Mail weder senden noch einreihen, holt der stündliche Cron sie einmal nach, solange der Alarm offen und unbestätigt ist, nur per Mail und im Rahmen des Budgets (Audit `alerts.mail_retried`). Die Alarmseite zeigt bis dahin „Mail nicht zugestellt“. Erreicht ein Alarm keinen Kanal, steht im Audit-Log „Alarm nicht zugestellt“; gescheiterte Kanäle nennt `failed_channels`.
- **Obergrenze:** Seit 4.3.2 hält `alert_state` für neue Plugin-Schlüssel höchstens 1 000 Zeilen (gezählt werden alle, auch Core-Alarme und entwarnte). Ab dieser Zahl nimmt die Alarmierung keine neuen Schlüssel der Quelle `plugin:*` mehr an (Grund `state_full` im Log-Kanal `alerts`, Audit `alerts.state_full` höchstens einmal je Stunde). Die Grenze gilt für die ganze Tabelle: Füllt ein Plugin sie, nehmen auch andere Plugins keine neuen Schlüssel mehr an, bis die Aufbewahrung entwarnte Zeilen löscht. Vorhandene Schlüssel und Core-Alarme laufen weiter.
- **Datenschutz:** Titel, Text und Kontext durchlaufen vor dem Speichern den Redactor; danach werden Titel und Text auf 150 bzw. 2 000 Zeichen gekürzt (seit 4.3.2, weil `[entfernt]` länger sein kann als das Ersetzte). Zugangsdaten, Token, Schlüssel, Cookies, Sitzungen, E-Mail- und IP-Adressen werden durch `[entfernt]` ersetzt; Ausnahmen erscheinen nur mit Klassennamen und Fehlercode. Seit 4.3.4 nutzen Mail-Protokoll, Zahlungsereignisse, Webhook-Protokoll und die Azure-Fehlertexte dieselben Muster für gespeicherte Fehlertexte von Gegenstellen (`Ops\Redactor::foreignText()`, siehe [../diagnose/DIAGNOSE.md](../diagnose/DIAGNOSE.md)).
- **Aufbewahrung:** Entwarnte Alarme werden nach 90 Tagen gelöscht (Regel „Entwarnte Alarme“ unter *Datenaufbewahrung*), offene bleiben.

| Einstellung (`settings`) | Standard | Bedeutung |
|---|---|---|
| `alerts.cooldown_minutes.critical` / `.error` / `.warning` / `.info` | 30 / 60 / 240 / 1440 | Cooldown je Schwere in Minuten (5 bis 10 080) |
| `security_alert_cooldown_minutes` | 180 | Cooldown der Schlüssel `security.*` (15 bis 10 080, wie bisher) |
| `alerts.mail_min_severity` / `alerts.webhook_min_severity` | `warning` | Mindestschwere je Kanal |
| `alerts.max_mails_per_hour` | 20 | Mail-Budget je Stunde (1 bis 500), davon ein Viertel (abgerundet) nur für `critical` (seit 4.3.2) |
| `alerts.send_resolved` | `1` | Entwarnungsmail nach zugestellten `error`/`critical` |
| `monitor_alert_email` | leer | Empfänger der Alarm-Mails, bis zu fünf Adressen (Komma, Semikolon oder Leerzeichen) |
| `alerts.backup_max_age_hours` | 26 | `backup.stale`: höchstes Alter der letzten Sicherung in Stunden (1 bis 720) |
| `alerts.mail_queue_max_age_minutes` | 30 | `mail.queue_stale`: so lange darf eine fällige Mail warten (5 bis 1 440) |
| `alerts.lock_overdue_percent` | 200 | seit 4.3.3, `ops.lock_overdue:<name>`: Grenze in Prozent der vorgesehenen Laufzeit einer Sperre (100 bis 1 000, `0` = Prüfung aus; Feld *Sperre überfällig ab*) |

#### Quellen

Quellen mit Ereignis melden über Hooks an den `AlertService` (`Alerts\Sources\EventSources`). Vor dem Datenbank-Update auf Schema v28 (ohne `alert_state`) tun sie nichts.

| Schlüssel | Schwere | Auslöser | Entwarnung |
|---|---|---|---|
| `cron.failed:<task>` | error | Cron-Lauf der Task endet mit Fehler (`cms_cron_run_finished`) | nächster erfolgreicher Lauf derselben Task |
| `cron.as_root` | warning | seit 4.3.6: Cron-Lauf als root (`cms_cron_ran_as_root`); Text nennt die Crontab des Webserver-Benutzers und die Sperre auf der Konsole seit 4.4.0 (Ausnahme `CMS_CRON_ALLOW_ROOT`) | nächster Lauf als anderer Benutzer (`cms_cron_ran_as_user`) |
| `cron.callback_failed:<hook>` | warning | ein Listener eines Cron-Hooks wirft (`cms_cron_callback_failed`); Hook-Name klein, nur `a-z0-9_.-` | nächster Lauf des Hooks ohne Fehler (`cms_cron_hook_finished`) |
| `backup.failed:<typ>` | error | volle oder Datenbank-Sicherung gescheitert (`cms_backup_failed`, Fehlercode im Kontext); eine belegte Sperre zählt nicht | nächste Sicherung desselben Typs (`cms_backup_created`, nicht der Rollback-Snapshot einer Wiederherstellung) |
| `backup.verify_failed` | error | seit 4.4.0: wöchentliche Prüfung einer geplanten Sicherung gescheitert (`cms_backup_verified`) | nächste bestandene Prüfung |
| `offsite.failed` | error | Offsite-Kopie gescheitert (`cms_backup_offsite_failed`); der Fehlertext des Ziels bleibt im Log | nächster erfolgreicher Upload |
| `update.critical` | critical | frische Prüfung meldet ein als kritisch markiertes Core-Update (`cms_update_core_checked`) | Prüfung ohne kritisches Update (installiert ≥ angeboten oder nicht mehr kritisch) |
| `update.failed` | error | Installation eines Updates gescheitert (`cms_update_install_failed`, Audit-Aktion und Typ im Kontext); eine belegte Installationssperre zählt nicht | nächste gelungene Installation |
| `schema.failed` | critical | Datenbank-Update gescheitert (`cms_schema_update_failed`) | nächstes gelungenes Datenbank-Update |
| `webhook.endpoint_disabled:<id>` | warning | Empfänger nach 410 oder 20 Fehlschlägen abgeschaltet (`cms_webhook_endpoint_disabled`) | Empfänger wieder eingeschaltet oder gelöscht |
| `api.client:<id>` | warning | seit 4.4.0: widerrufene, abgelaufene oder abgeschaltete API-Integration wird weiter benutzt, Aufruf von nicht erlaubter IP-Adresse, oder zehn Ablehnungen am Tag mit falschem Geheimnis (`cms_api_client_rejected`) | Integration geändert, erneuert, widerrufen oder gelöscht |
| `api.login_failures` | warning | seit 4.4.0: eine IP-Adresse hat 20 fehlgeschlagene Anmeldungen an der API in 15 Minuten erreicht | von Hand |
| `security.bruteforce`, `security.antispam`, `security.firewall` | warning | stündlicher Sicherheits-Scan, Schwelle erreicht | Scan ohne Überschreitung |
| `payment.after_cancel:<bestellung>` | warning | Zahlungsanbieter meldet eine Zahlung für eine stornierte Bestellung (seit 4.3.0); die Bestellung bleibt storniert | Bestätigen durch den Admin nach der Erstattung beim Anbieter |
| `payment.unexpected_renewal:<abo>` | warning | Zahlungsanbieter bucht eine Verlängerung für ein Abo ab, das hier unbekannt oder gekündigt ist (seit 4.3.1); `<abo>` ist die Abo-ID in Kleinbuchstaben | Bestätigen durch den Admin, nachdem das Abo beim Anbieter beendet und die Zahlung erstattet ist |
| `payment.recurring_open:<abo>` | warning | seit 4.4.6: Ein hier beendetes Abo (Paketwechsel, Erstattung, Kontolöschung, Kündigung) ließ sich beim Zahlungsanbieter nicht beenden oder ist dort unter keinem Kunden des Kontos zu finden | Bestätigen durch den Admin, nachdem das Abo beim Anbieter geprüft ist |
| `payment.refund_unmatched:<zahlung>` | warning | seit 4.4.6: vollständige Erstattung oder Rückbuchung zu einem hier geführten Abo ohne auffindbare Bestellung; `:access`, wenn der Stripe-Schlüssel die Zuordnung nicht lesen darf | Bestätigen durch den Admin, nachdem Rechnung und Abo geprüft sind |
| `payment.invoice_failed:<bestellung>` | warning | seit 4.6.0, nur bei eingeschalteter E-Rechnung: Zu einer Zahlung oder Verlängerung ist keine Rechnung entstanden; nennt die fehlenden Angaben, keine Kundendaten | Rechnung erstellt oder Zahlung erstattet |
| `payment.cancellation_failed:<bestellung>` | warning | seit 4.6.0: Zahlung erstattet, aber die Storno-Rechnung ist nicht entstanden | Storno-Rechnung erstellt |
| `downloads.github_token` | warning | GitHub lehnt den gespeicherten Zugangsschlüssel ab oder er ist nicht lesbar (seit 4.5.3) | nächster Abruf gelingt |
| `downloads.source_question:<id>` | warning | Abgleich mit GitHub: auffällig viele Einträge fehlen, oder der gewählte Branch oder Ordner ist weg; bis zu einer Entscheidung wird nichts archiviert (seit 4.5.3) | Lauf ohne offene Frage |
| `downloads.source_unreachable:<id>` | warning | drei Läufe hintereinander sind gescheitert, zum Beispiel weil das Repository gelöscht oder privat ist (seit 4.5.3) | nächster gelungener Lauf |

#### Prüfer

Prüfer sehen nach einem Zustand statt auf ein Ereignis zu warten (`Alerts\Sources\AlertChecks`). Sie laufen stündlich im Cron (`cms_cron_hourly`, Priorität 55, vor der Zusammenfassung) und auf Abruf mit `php cli.php alerts:check` ([CLI.md](../../core/CLI.md)). Ein gescheiterter Prüfer hält die übrigen nicht auf; er erscheint im Log-Kanal `alerts` nur mit Klassennamen der Ausnahme. Ist der Zustand wieder in Ordnung, entwarnt der nächste Lauf.

| Schlüssel | Schwere | Auslöser | Entwarnung |
|---|---|---|---|
| `cron.stale` | error | letzter Cron-Lauf (`cron.last_run_at`) älter als das doppelte Intervall des Stundenplans `cron.hourly_expression`, mindestens 2 h; wird zusätzlich bei Admin-Aufrufen geprüft, weil ein stehender Cron sich nicht selbst meldet. Nie gelaufen: kein Alarm | jeder Cron-Lauf |
| `backup.stale` | warning | letzte Sicherung älter als `alerts.backup_max_age_hours`; ohne Sicherung kein Alarm. Gilt nur ohne Zeitplan | jede neue Sicherung |
| `backup.stale:<typ>` | warning | seit 4.4.0 mit Zeitplan: sechs Stunden nach dem Termin fehlt die Sicherung (`full` oder `database`), auch wenn noch nie eine lief | jede neue Sicherung dieser Art; eine Vollsicherung entwarnt auch `database` |
| `mail.queue_stale` | error | fällige Mails (`pending`) warten länger als `alerts.mail_queue_max_age_minutes`; Text mit Anzahl und Alter der ältesten | keine fällige Mail mehr über der Grenze |
| `mail.queue_poisoned` | warning | Mails der letzten 7 Tage endgültig aufgegeben, weil ihr Versand den Worker mehrfach abgebrochen hat (`error_category = stale_lock`) | keine solche Mail mehr im Fenster |
| `disk.low` | warning / critical | weniger als 2 GB bzw. 1 GB frei auf dem CMS-Volume oder dem Volume der Sicherungen (das knappere zählt; Grenzen wie die Vorprüfung des Updates) | wieder mindestens 2 GB frei |
| `schema.pending` | warning | Datenbank-Update steht seit mehr als 1 h aus; der Beginn steht in `alerts.schema_pending_since`. Seit 4.3.3 gleiche Bewertung wie `php cli.php status`, `schema:status` und die Vorprüfung: gespeicherter Schema-Stand oder Installationsversion (`installed_cms_version`) hinter dem Code oder Schema unvollständig. Damit meldet der Prüfer auch ein Core-Update ohne Schemaänderung, nach dem das Datenbank-Update unter *Updates* nicht ausgeführt wurde. Eine Datenbank, die neuer ist als der Core (Downgrade), meldet er nach 1 h mit dem Titel „Datenbank neuer als der Code“ | Schema und Installationsversion aktuell, also ein gelungenes Datenbank-Update (`php cli.php schema:update`, *Updates* oder `update.php`) |
| `ops.lock_overdue:<name>` | warning | seit 4.3.3 (Prüfer `locks`): ein Lauf hält die Sperre `<name>` (z. B. `backup`, `schema`, `retention`) länger als `alerts.lock_overdue_percent` Prozent ihrer vorgesehenen Laufzeit (Standard das Doppelte). Titel „Sperre „<name>“ überfällig“, Text mit Quelle (z. B. `cron`, `cli`, `backup:restore`, `bootstrap:fpm-fcgi`), PID, Host und Startzeit; Hinweis auf `php CMS/cli.php check`. Gebrochen wird die Sperre nie. Sperren aus 4.2 ohne Laufzeit zählen nicht; Namen über 60 Zeichen werden im Schlüssel mit Prüfsumme gekürzt. Hängt der stündliche Cron selbst, meldet das nur ein `alerts:check` von außen (und `cron.stale`) | Sperre frei, neuer Lauf nicht überfällig oder Prüfung ausgeschaltet (`0`) |
| `content.approval_overdue` | warning | seit 4.5.1 (Prüfer `content_approvals`): Mindestens eine [Freigabestufe](../pages-posts/REVIEW.md#freigabestufen-seit-451) wartet länger als `setting_content_approval_overdue_days` Tage (Vorgabe 3, `0` = aus). Der Text nennt die Zahl und die fünf ältesten Inhalte mit Titel, Nummer und Link, nie Text oder Kommentare | keine überfällige Stufe mehr oder Prüfung ausgeschaltet |
| `content.rule_flags` | critical | seit 4.6.1 (Prüfer `content_rules`): Der Merker, ob es [Bereichsregeln](../users-groups/RBAC.md#bereichsregeln-seit-461) oder Zugriffsregeln gibt, passt nicht zu den Tabellen, etwa nach einem Eingriff in die Datenbank. Steht er fälschlich auf aus, wirken die Regeln nicht | Merker stimmen wieder; das Datenbank-Update setzt sie neu |
| `membership.run_failed:trials`, `membership.run_failed:contents` | warning | seit 4.6.2 (Prüfer `membership_runs`): Der letzte Lauf der Testphasen oder der Nachricht über neu freie Inhalte hatte Fehler, oder die Nachricht ist seit mindestens drei Tagen im Rückstand. Nur auf Websites, die diese Funktionen nutzen ([MEMBERSHIP.md](../subscription/MEMBERSHIP.md#läufe-und-alarm)) | ein Lauf ohne Fehler |
| `content.release_failed:<Nummer>` | error | seit 4.5.1: Ein geplantes [Release-Paket](../pages-posts/RELEASES.md#zeitplan) ist nicht erschienen, oder Folgeaktionen eines Pakets sind fünfmal gescheitert. Der Text nennt Name, Nummer und Link, keine Inhalte und keine Konten | Paket wieder geöffnet oder gelöscht, Folgeaktionen nachgeholt |

**Schonfrist nach dem Upgrade:** In den ersten 24 Stunden nach dem Datenbank-Update auf v28 (Zeitpunkt des Schritts `capabilities_v28`) gehen `cron.stale`, `backup.stale`, `mail.queue_*` und `schema.pending` nur an den Admin-Hinweis, auch Zusammenfassungen und Entwarnungen. So mailt ein frisch aktualisiertes System nicht wegen Zuständen, die schon vor dem Upgrade bestanden. `disk.low` und die Quellen mit Ereignis sind ausgenommen.

#### Seite Website-Zustand → Alarme

Die Seite `/admin/monitor-email-alerts` (bisher *E-Mail-Benachrichtigungen*, Route unverändert) zeigt oben die **offenen Alarme**: alle nicht entwarnten und dazu entwarnte `error`/`critical`, die noch niemand bestätigt hat (genau die, für die der Admin-Hinweis steht). Je Alarm: Schwere, Titel, Schlüssel, Quelle, Text, erste und letzte Auslösung (UTC), Anzahl und unterdrückte Wiederholungen, Entwarnung und Bestätigung. In der Schonfrist nach dem Upgrade nennt die Seite deren Ende.

- **Bestätigen** (`acknowledge_alert`, POST mit CSRF-Token): beendet den Admin-Hinweis für den Alarm; Audit `alerts.acknowledged` mit dem Konto. Die Zeile bleibt dabei offen.
- **Entwarnen** (`resolve_alert`, seit 4.3.3, POST mit CSRF-Token und Rückfrage, nur bei offenen Alarmen): entwarnt den Alarm von Hand und bestätigt ihn zugleich (eine bestehende Bestätigung bleibt). Der Zustand wird dabei nicht geprüft: Besteht er weiter, meldet ihn die Quelle beim nächsten Lauf als neuen Alarm, ab `error` sofort mit Mail. War zu dem Alarm in dieser Phase schon eine Mail mit `error` oder `critical` zugestellt, geht wie bei der automatischen Entwarnung eine Entwarnungsmail mit dem Text „Von Hand entwarnt …“ hinaus (abschaltbar mit der Entwarnungsmail in den Alarm-Einstellungen, `alerts.send_resolved`); der Webhook meldet keine Entwarnung. Audit `alerts.resolved_manually` (`warning`) mit Schlüssel und Herkunft. Auf der Konsole: `php cli.php alerts:resolve <schlüssel>` bzw. `--source=plugin:<slug>` ([CLI.md](../../core/CLI.md)).
- **Alarm-Einstellungen** (`save_alert_settings`): Mindestschwere für Mail und Webhook, Cooldown je Schwere, Mail-Budget, Entwarnungsmail sowie die Grenzen von `backup.stale` und `mail.queue_stale` (Tabelle oben). Werte außerhalb der Grenzen werden auf die Grenze gesetzt; Audit `alerts.settings_saved`.
- **Testalarm** (`send_test_alert`): löst `system.test` in der gewählten Schwere aus und entwarnt ihn sofort. Er läuft über alle Kanäle wie ein echter Alarm (Mindestschwere, Mail-Budget) und beginnt immer eine neue Phase, damit ein zweiter Test nicht im Cooldown hängen bleibt. Bei `error` und `critical` folgt eine Entwarnungsmail, der Admin-Hinweis bleibt bis zur Bestätigung. Die Meldung nennt die Kanäle, über die er zugestellt wurde.
- **Plugin-Alarmtypen** (`save_plugin_alert_types`): je aktivem Plugin, das über `cms_alert_types` Typen anmeldet, eine Tabelle mit Ein/Aus, Schwere (Standard des Plugins markiert) und den Schwellen mit ihren Grenzen. Ausgeschaltete Typen nimmt die Alarmierung nicht an; die Schwere ersetzt die des Plugins. Werte unter `alerts.plugin.<slug>.<typ>.*`; Audit `alerts.plugin_types_saved`. Ohne angemeldete Typen steht dort nur ein Hinweis. Beim Deaktivieren oder Löschen eines Plugins werden seine offenen Alarme entwarnt, seit 4.3.2 auch, wenn das CMS ein Plugin beim Laden selbst deaktiviert (Startdatei fehlt, Ladefehler). Alarme, die bis 4.3.1 bei einer solchen Deaktivierung offen blieben, schließt seit 4.3.3 „Entwarnen“ bzw. `php cli.php alerts:resolve --source=plugin:<slug>` (anzeigen mit `php cli.php alerts:list --open --source=plugin:<slug>`).
- Darunter wie bisher Empfänger, Mail-Schalter, Monitoring-Schwellen und Security-Alarmierung (`save_monitoring_alerts`) sowie die Test-E-Mail (`send_monitoring_test_email`).

Vor dem Datenbank-Update auf v28 zeigt die Seite statt der Alarme einen Hinweis.

Bestätigen, Entwarnen (seit 4.3.3) und Ändern (seit 4.3.2 auch Empfänger, Mail-Schalter und Schwellen) erfordern das Recht `manage_alerts`, die Test-E-Mail nicht ([RBAC.md](../users-groups/RBAC.md#alarm-recht-manage_alerts-seit-430)). Weil die Monitoring-Seiten nur der Rolle `admin` offenstehen und `admin` jedes Recht hat, sperrt das Recht derzeit kein Konto. Hooks für Plugins: `cms_alert_types`, `cms_alert_raised` und `cms_alert_resolved` ([HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md#alarme-seit-430)).

### Cron

`CMS/cron.php` ist der einzige Einstieg für geplante Aufgaben.

**CLI (empfohlen):**

```bash
# alle fälligen Aufgaben, z. B. jede Minute bzw. alle 5 Minuten
php /pfad/zu/CMS/cron.php --task=all --quiet
# nur Mail-Queue mit Limit
php /pfad/zu/CMS/cron.php --task=mail-queue --limit=10 --quiet
```

Optionen: `--task=<all|mail-queue|hourly|daily|feeds|cms_cron_…>`, `--limit=1..100`, `--force`, Ausgabe `--json`/`--verbose`, `--text`, `--quiet`.

Seit 4.3.0 führt `php CMS/cli.php cron:run` denselben Lauf aus (gleiche Optionen, Sperre und Exitcodes, belegt → 75); bestehende Crontab-Zeilen mit `cron.php` laufen unverändert. Für Monitoring-Agenten liefern `php CMS/cli.php status --exit-on=warning` und `check --exit-on=error` eine Ampel als Exitcode, `alerts:check` lässt die Prüfer sofort laufen ([../../core/CLI.md](../../core/CLI.md)). Die Konsole als Benutzer des Webservers starten (`sudo -u www-data …`), sonst gehören neu angelegte Dateien root.

**Web-Cron:** `https://<domain>/cron.php?task=all` mit Header `X-CMS-Cron-Token: <token>` (alternativ `?token=`, nur über HTTPS, sonst Warnung im Log). Ohne gültigen Token: HTTP 403. Token anzeigen/erneuern unter `/admin/mail-settings` → Tab *Queue*.

**Aufgaben und Hooks:**

| Task | Hook | Was passiert (Core) |
|---|---|---|
| `mail-queue` | `cms_cron_mail_queue` | fällige Mails versenden; stößt standardmäßig auch fällige Hourly-/Daily-Läufe an (`cron.mail_queue_triggers_hourly/daily`) |
| `hourly` | `cms_cron_hourly` (Zeitplan `0 * * * *`) | Broken-Link-Scan, SEO-Trend-Snapshot, Monitoring-Trend-Snapshot, Sicherheitsalarm-Scan, Alarm-Prüfer und Alarm-Zusammenfassung, IndexNow-Übermittlung, Sitemap-Prüfung für live gegangene geplante Beiträge; dazu die Listener der Funktionsbereiche (u. a. Feed-Abruf, Newsletter, Suchindex, Webhook-Zustellung, Ablauf von Inhalten, Medien, Community-Benachrichtigungen) |
| `daily` | `cms_cron_daily` (Zeitplan `15 2 * * *`) | Sitemap-Bundle neu erzeugen, Löschfristen (`DataRetentionService`), Offsite-Nachholung der Backups, seit 4.3.6 veröffentlichten Beiträgen ohne `published_at` (z. B. aus einem Inhaltsaustausch mit leerem Datum) `created_at` als Veröffentlichungsdatum geben und fehlende Sortierschlüssel `post_tag_rel.sort_at` nachtragen, seit 4.6.2 Testphasen abschließen, an ihr Ende erinnern und die Nachricht über neu freie Inhalte verschicken, und weitere Tagesaufgaben der Funktionsbereiche |
| `feeds` | `cms_cron_feeds` | Feed-Aktualisierung durch Plugins (der Core-Feed-Abruf hängt an `cms_cron_mail_queue`/`cms_cron_hourly`) |
| `cms_cron_<name>` | beliebig | eigene Plugin-Hooks |

`run_cron_direct` führt den Lauf im aktuellen Request aus, `run_cron_loopback` ruft `cron.php` per HTTP mit Token auf (prüft damit auch die Erreichbarkeit).

Seit 4.0.0 hält `CronRunnerService` den letzten Lauf in der Einstellungsgruppe `cron` fest: `last_run_at` (Unix-Zeit), `last_run_status` (`ok`/`failed`), `last_run_task` und `last_error` (fehlgeschlagene Schritte bzw. Ausnahmeklasse, max. 300 Zeichen). Ein Lauf gilt als fehlgeschlagen, wenn ein Schritt `success: false` meldet oder eine Ausnahme auftritt. Seit 4.2.15 läuft jeder Listener von `cms_cron_hourly` und `cms_cron_daily` einzeln abgesichert: Wirft einer, laufen die übrigen Listener sowie Mail-Warteschlange und Feed-Abruf weiter; der Fehler steht im Log-Kanal `cron`, und der Lauf wird als fehlgeschlagen gemeldet. Seit 4.2.13 zeigt `/admin/monitor-cron-status` die Ursache an, und der Admin-Hinweis „Cron-Lauf fehlgeschlagen“ verlinkt dorthin. Seit 4.6.2 zeigt die Seite den letzten Lauf der Testphasen und der Nachricht über neu freie Inhalte, sobald es ihn gibt; der Health-Check nennt dasselbe.

### Systemhinweise in der Seitenleiste

Administratoren mit `manage_system` sehen am Avatar im Fußbereich der Seitenleiste einen Hinweispunkt, sobald mindestens ein Hinweis vorliegt; ein Klick öffnet die Liste mit Links. Ohne Hinweise wird kein Punkt angezeigt. Die Daten liefert `AdminNoticeService` über `GET /admin/admin-ui?action=notices` (5 Minuten gecacht, das Ergebnis der Plugin-Update-Prüfung 1 Stunde; siehe [../ADMIN-API-AJAX.md](../ADMIN-API-AJAX.md)). Ein behobener Zustand, etwa nach einem neuen Backup, verschwindet daher erst nach Ablauf des Caches.

| Hinweis | Bedingung | Link |
|---|---|---|
| `cron_failed` | `last_run_status` = `failed` | `/admin/monitor-cron-status` |
| `backup_missing` / `backup_outdated` | kein vollständiges Backup bzw. letztes älter als 24 Stunden | `/admin/backups` |
| `core_update` | Core-Update verfügbar | `/admin/updates` |
| `plugin_updates` | Plugin-Updates verfügbar (Abfrage zusätzlich 1 Stunde gecacht) | `/admin/updates` |
| `alerts` | unbestätigte Alarme (seit 4.3.0), siehe [Seite Website-Zustand → Alarme](#seite-website-zustand--alarme) | `/admin/monitor-email-alerts` |
| `community-recount` | seit 4.3.3, nur mit eingeschaltetem Community-Modul und `community.manage`: Beiträge aus einer Version vor 4.3.0 und noch kein vollständiger `community:recount`, Hinweis nicht ausgeblendet und `CMS_COMMUNITY_RECOUNT_HINT` nicht `false` ([../community/README.md](../community/README.md)). Der Cache gilt für alle Konten: Wer die Liste zuerst aufbaut, bestimmt sie für 5 Minuten | `/admin/community` |

### Verwandte Dokumente

[../diagnose/DIAGNOSE.md](../diagnose/DIAGNOSE.md) · [../../core/CLI.md](../../core/CLI.md) · [MAIL.md](MAIL.md) · [../../assets/cron/README.md](../../assets/cron/README.md) · [../../core/HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)
