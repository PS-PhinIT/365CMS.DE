# 365CMS Projektdokumentation | Admin: Webhooks

> **Stand:** 2027-01-01 | **Version:** 4.5.1 | **Status:** veröffentlicht
> **Route:** `/admin/webhooks` | **Capability:** `webhooks.manage` | **CSRF-Aktion:** `admin_webhooks`

## English (summary)

Outgoing webhooks notify external services (Zapier, Make, n8n, own endpoints) about CMS events. Admins create receivers with an HTTPS URL, a set of events and a 32-byte secret (stored encrypted, shown once). Since 4.3.0 a new or changed URL is resolved on save like on delivery; hosts that do not resolve or point to a private or local address are rejected right away. Events are queued in `cms_webhook_deliveries` and delivered by cron (`cms_cron_mail_queue`, otherwise hourly) as signed JSON `POST`s: `X-365CMS-Signature: v1=<hex HMAC-SHA256(secret, timestamp + "." + body)>`. Retries after 1, 5, 30, 120 and 720 minutes; HTTP 410 disables the receiver, as do 20 consecutive failures over at least 24 hours (since 4.4.6). Delivery goes through `Http\Client` (SSRF protection, 10 s timeout, response capped at 64 KB, only the status is used). Payloads carry IDs instead of personal data. Since 4.3.0 the event `alert.raised` reports delivered alerts (redacted texts and context). Delivery logs are deleted after 30 days (retention rule `webhooks.deliveries`). Since 4.3.4 a run keeps its time budget: healthy receivers are served first, a receiver that does not answer (since 4.4.6: that fails in any way) gets at most one failed attempt per run (its other deliveries wait without a counted attempt), and the timeout of a delivery is at most the remaining budget (at least 1 s). Deliveries still pending 30 days after the event are given up instead of being sent late, and re-enabling a receiver no longer sends deliveries from its inactive period. Error texts from receivers are stored masked (credentials, tokens, e-mail and IP addresses as `[entfernt]`). Since 4.3.4 receiver secrets are re-encrypted after a key rotation like encrypted settings and TOTP secrets, so receivers keep their secret as long as the old key stays in `CMS_ENCRYPTION_KEYS_PREVIOUS` until the first request.

## Deutsch

### Empfänger verwalten

Menü *Einstellungen → Webhooks* (Kacheln) bzw. `/admin/webhooks`:

- **Neuer Empfänger:** Name, URL (nur **HTTPS**, keine internen Hosts, keine privaten IP-Adressen, keine Zugangsdaten in der URL), Ereignisse. Seit 4.3.0 wird der Host beim Speichern aufgelöst wie bei der Zustellung: nicht auflösbare Hosts und Hosts, die auf eine private oder lokale Adresse zeigen, werden sofort abgelehnt. Das gilt auch, wenn die URL eines Empfängers geändert wird; Umbenennen oder Abschalten mit unveränderter URL fragt kein DNS ab. Nach dem Anlegen erscheint das **Geheimnis einmal** in der Erfolgsmeldung, sofort beim Empfänger hinterlegen.
- Je Empfänger: Ändern, **Aktiv**-Schalter (Aktivieren setzt Fehlerzähler und Deaktivierungsgrund zurück; seit 4.3.4 werden dabei noch offene Zustellungen aus der inaktiven Zeit mit „Vor dem Wiedereinschalten angelegt.“ aufgegeben statt nachträglich gesendet), **Test senden** (Ereignis `webhook.test`, sofort zugestellt), **Geheimnis neu erzeugen**, Löschen (samt Zustellungen).
- **Schlüsselwechsel (seit 4.3.4):** Nach einem Wechsel von `CMS_ENCRYPTION_KEY` bringt der erste Request die Geheimnisse der Empfänger wie Einstellungen und TOTP auf den neuen Schlüssel; Empfänger müssen kein neues Geheimnis hinterlegen, sofern der alte Schlüssel bis dahin in `CMS_ENCRYPTION_KEYS_PREVIOUS` stand. Vorher blieben sie auf dem alten Schlüssel, und nach dem Leeren von PREVIOUS wurden Zustellungen mit „Geheimnis nicht lesbar – bitte neu erzeugen.“ aufgegeben. Ablauf: [../../core/SECURITY.md](../../core/SECURITY.md).
- **Zustellprotokoll:** die letzten 50 Zustellungen mit Ereignis, Status (ausstehend, zugestellt, aufgegeben), HTTP-Status, Versuchen und Fehlergrund, ohne Antwortinhalt und ohne Geheimnis. Seit 4.3.4 ist der Fehlergrund maskiert (`Ops\Redactor::foreignText()`, höchstens 300 Zeichen): Zugangsdaten, Token, E-Mail- und IP-Adressen aus der Fehlermeldung des Transports erscheinen als `[entfernt]`.

Seit 4.5.1 kannst Du mehrere Empfänger auswählen und testen, aktivieren, deaktivieren oder löschen ([Mehrfachauswahl](../BULK-ACTIONS.md)). Ein neues Geheimnis gibt es nur einzeln.

### Ereignisse

| Ereignis | Auslöser | Daten |
|---|---|---|
| `backup.offsite_uploaded` | Offsite-Kopie erfolgreich | `backup`, `bytes` |
| `backup.offsite_failed` | Offsite-Kopie fehlgeschlagen | `backup`, `error` |
| `content.published` | Beitrag/Seite wechselt nach „veröffentlicht“ (Speichern, Freigabe, Sammelaktion; bei Datum in der Zukunft schon beim Planen) | `type`, `id`; aus einem Release-Paket zusätzlich `operation` (`release:<Paket>:<Eintrag>`, seit 4.5.1) |
| `content.submitted` | Beitrag/Seite zur Prüfung eingereicht | `type`, `id`, `user_id` |
| `user.registered` | Registrierung | `user_id` |
| `invoice.created` | Rechnung oder Storno-Rechnung erstellt (Bereich 5b) | `invoice_id`, `type`, `order_id` |
| `order.paid`, `order.failed`, `subscription.renewed` | Zahlung bestätigt, fehlgeschlagen, Abo verlängert (Bereich 5a) | `order_id`, `provider` bzw. `subscription_id`, `order_id`, `period_end` |
| `alert.raised` | Alarm zugestellt (seit 4.3.0, ab `alerts.webhook_min_severity`; nicht für Alarme der Quelle `webhook`) | `alert` (`key`, `source`, `severity`, `title`, `message`, `first_raised_at`, `occurrences`, `suppressed_since_last`, `context`), `site` (`url`, `cms_version`); Texte und Kontext redigiert |

Holt das CMS die Folgeaktionen eines abgebrochenen Release-Pakets nach, kann ein `content.published` doppelt ankommen. Beide tragen dieselbe `operation` ([RELEASES.md](../pages-posts/RELEASES.md)).

`alert.raised` meldet die Alarmierung ([MONITORING.md](MONITORING.md#alarmierung-seit-430)); ein `critical`-Alarm im Cron oder auf der Konsole wird direkt nach dem Alarm zugestellt, sonst im nächsten Cron-Lauf. Ein Test-Ereignis `webhook.test` sendet der Knopf „Test senden“.

Weitere Ereignisse liefern Plugins über den Filter `cms_webhook_event` (`['bereich.aktion' => 'Bezeichnung']`) und lösen sie mit `WebhookService::getInstance()->dispatch('bereich.aktion', [...])` aus. Ungültiges UTF-8 in den Daten kommt seit 4.4.6 als Ersatzzeichen an; Daten, die sich nicht als JSON darstellen lassen, werden nicht eingereiht und im Log-Kanal `webhooks` vermerkt.

### Zustellung und Signatur

`POST` mit JSON `{"id": "<uuid>", "event": "…", "created_at": "…", "data": {…}}` und den Kopfzeilen `Content-Type: application/json`, `User-Agent: 365CMS-Webhooks/1.0`, `X-365CMS-Event`, `X-365CMS-Delivery` (UUID), `X-365CMS-Timestamp` (Unix-Zeit) und `X-365CMS-Signature: v1=<hex>`.

Empfänger prüfen: `hex(HMAC-SHA256(geheimnis, timestamp + "." + body)) == signatur` (zeitkonstant vergleichen) und den Zeitstempel auf höchstens 5 Minuten Abweichung. Die `X-365CMS-Delivery`-ID eignet sich zum Erkennen von Wiederholungen.

- **2xx** = zugestellt. Sonst bis zu 5 Wiederholungen nach 1, 5, 30, 120 und 720 Minuten, danach „aufgegeben“. Seit 4.3.4 gibt der Cron Zustellungen, die 30 Tage nach dem Ereignis noch offen sind (etwa nach einem längeren Cron-Ausfall oder ohne Termin aus Altbeständen), mit „Nicht innerhalb von 30 Tagen zugestellt – aufgegeben.“ auf, statt sie verspätet zu senden; die Löschfrist entfernt sie danach. Wer verpasste Ereignisse braucht, zieht sie beim Empfänger nach; bis zur Löschung stehen sie als „aufgegeben“ im Protokoll.
- **410 Gone** deaktiviert den Empfänger sofort; **20 Fehlschläge in Folge** ebenfalls, seit 4.4.6 aber frühestens **24 Stunden** nach dem ersten Fehlschlag der Reihe und nur ohne gelungene Zustellung in dieser Zeit (Hook `cms_webhook_endpoint_disabled`). Bis 4.4.5 genügte eine kurze Störung bei vielen Ereignissen: Der Empfänger wurde nach Minuten abgeschaltet, und alle offenen Zustellungen gingen verloren. Ändern des Empfängers oder ein neues Geheimnis beginnt die 24 Stunden neu. Seit 4.3.0 folgt der Alarm `webhook.endpoint_disabled:<id>` (warning, als Admin-Hinweis und Mail, nie per Webhook); Wiedereinschalten oder Löschen des Empfängers entwarnt ihn. Seit 4.3.2 folgt er auch, wenn die sofortige Zustellung eines `critical`-Alarms den Empfänger abschaltet; bis 4.3.1 ging er in diesem Fall verloren.
- Zugestellt wird nur im Cron (`cms_cron_mail_queue` minütlich, sonst `cms_cron_hourly`), nie während einer Seitenanfrage. Seit 4.2.12 übernimmt ein Lauf die Zustellung vor dem Senden; „Test senden“, `webhooks:deliver` und ein gleichzeitiger Cron-Lauf (`cron.php`, `cron:run`) senden dieselbe Zustellung nicht doppelt.
- **Zeitbudget und hängende Empfänger (seit 4.3.4):** Ein Lauf stellt höchstens 50 Zustellungen in höchstens 20 Sekunden zu (im Cron höchstens die Restzeit des Cron-Laufs) und hält das Budget bis auf etwa 1 Sekunde ein. Empfänger ohne Fehlschläge kommen zuerst, gestörte danach. Antwortet ein Empfänger nicht (Zeitüberschreitung, Verbindungsfehler) oder seit 4.4.6 mit einem Fehler (alles außer 2xx), bekommt er in diesem Lauf keinen weiteren Versuch; seine übrigen Zustellungen bleiben ohne gezählten Versuch fällig und kommen im nächsten Lauf. Das Zeitlimit einer Zustellung ist höchstens das Restbudget des Laufs (mindestens 1 s, höchstens 10 s); bekommt ein langsamer Empfänger dadurch einen Fehlversuch, wird wie gewohnt erneut zugestellt (Dubletten über `X-365CMS-Delivery` erkennbar). Bis 4.3.3 überzog ein Lauf sein Budget um bis zu 10 Sekunden je Empfänger, und mehrere hängende Empfänger verdrängten Zustellungen an funktionierende Ziele.
- **Konsole (seit 4.3.0):** `php CMS/cli.php webhooks:deliver [--max-seconds=<s>]` sendet fällige Zustellungen wie der Cron, bis nichts mehr fällig ist; fehlgeschlagene und aufgegebene Zustellungen erscheinen als Warnung ([../../core/CLI.md](../../core/CLI.md#suche-sitemap-und-webhooks)).

### Technik

`CMS\Services\Webhooks\WebhookService`, `FeatureHooks\WebhookHooks`, Tabellen `cms_webhook_endpoints`, `cms_webhook_deliveries` ([DATABASE-SCHEMA.md](../../core/DATABASE-SCHEMA.md)), Löschfrist `webhooks.deliveries` (30 Tage; zugestellte, aufgegebene und seit 4.3.4 nach 30 Tagen noch offene Zustellungen, die dabei zuerst aufgegeben werden).

### Verwandte Dokumente

[BACKUP.md](BACKUP.md) · [../pages-posts/REVIEW.md](../pages-posts/REVIEW.md) · [../../core/HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)
