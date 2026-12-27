# 365CMS Projektdokumentation | Admin: Webhooks

> **Stand:** 2026-12-27 | **Version:** 4.3.3 | **Status:** veröffentlicht
> **Route:** `/admin/webhooks` | **Capability:** `webhooks.manage` | **CSRF-Aktion:** `admin_webhooks`

## English (summary)

Outgoing webhooks notify external services (Zapier, Make, n8n, own endpoints) about CMS events. Admins create receivers with an HTTPS URL, a set of events and a 32-byte secret (stored encrypted, shown once). Since 4.3.0 a new or changed URL is resolved on save like on delivery; hosts that do not resolve or point to a private or local address are rejected right away. Events are queued in `cms_webhook_deliveries` and delivered by cron (`cms_cron_mail_queue`, otherwise hourly) as signed JSON `POST`s: `X-365CMS-Signature: v1=<hex HMAC-SHA256(secret, timestamp + "." + body)>`. Retries after 1, 5, 30, 120 and 720 minutes; HTTP 410 or 20 consecutive failures disable the receiver. Delivery goes through `Http\Client` (SSRF protection, 10 s timeout, response capped at 64 KB, only the status is used). Payloads carry IDs instead of personal data. Since 4.3.0 the event `alert.raised` reports delivered alerts (redacted texts and context). Delivery logs are deleted after 30 days (retention rule `webhooks.deliveries`). Since 4.3.4 receiver secrets are re-encrypted after a key rotation like encrypted settings and TOTP secrets, so receivers keep their secret as long as the old key stays in `CMS_ENCRYPTION_KEYS_PREVIOUS` until the first request.

## Deutsch

### Empfänger verwalten

Menü *Einstellungen → Webhooks* (Kacheln) bzw. `/admin/webhooks`:

- **Neuer Empfänger:** Name, URL (nur **HTTPS**, keine internen Hosts, keine privaten IP-Adressen, keine Zugangsdaten in der URL), Ereignisse. Seit 4.3.0 wird der Host beim Speichern aufgelöst wie bei der Zustellung: nicht auflösbare Hosts und Hosts, die auf eine private oder lokale Adresse zeigen, werden sofort abgelehnt. Das gilt auch, wenn die URL eines Empfängers geändert wird; Umbenennen oder Abschalten mit unveränderter URL fragt kein DNS ab. Nach dem Anlegen erscheint das **Geheimnis einmal** in der Erfolgsmeldung, sofort beim Empfänger hinterlegen.
- Je Empfänger: Ändern, **Aktiv**-Schalter (Aktivieren setzt Fehlerzähler und Deaktivierungsgrund zurück), **Test senden** (Ereignis `webhook.test`, sofort zugestellt), **Geheimnis neu erzeugen**, Löschen (samt Zustellungen).
- **Schlüsselwechsel (seit 4.3.4):** Nach einem Wechsel von `CMS_ENCRYPTION_KEY` bringt der erste Request die Geheimnisse der Empfänger wie Einstellungen und TOTP auf den neuen Schlüssel; Empfänger müssen kein neues Geheimnis hinterlegen, sofern der alte Schlüssel bis dahin in `CMS_ENCRYPTION_KEYS_PREVIOUS` stand. Vorher blieben sie auf dem alten Schlüssel, und nach dem Leeren von PREVIOUS wurden Zustellungen mit „Geheimnis nicht lesbar – bitte neu erzeugen.“ aufgegeben. Ablauf: [../../core/SECURITY.md](../../core/SECURITY.md).
- **Zustellprotokoll:** die letzten 50 Zustellungen mit Ereignis, Status (ausstehend, zugestellt, aufgegeben), HTTP-Status, Versuchen und Fehlergrund, ohne Antwortinhalt und ohne Geheimnis.

### Ereignisse

| Ereignis | Auslöser | Daten |
|---|---|---|
| `backup.offsite_uploaded` | Offsite-Kopie erfolgreich | `backup`, `bytes` |
| `backup.offsite_failed` | Offsite-Kopie fehlgeschlagen | `backup`, `error` |
| `content.published` | Beitrag/Seite wechselt nach „veröffentlicht“ (Speichern, Freigabe, Sammelaktion; bei Datum in der Zukunft schon beim Planen) | `type`, `id` |
| `content.submitted` | Beitrag/Seite zur Prüfung eingereicht | `type`, `id`, `user_id` |
| `user.registered` | Registrierung | `user_id` |
| `invoice.created` | Rechnung oder Storno-Rechnung erstellt (Bereich 5b) | `invoice_id`, `type`, `order_id` |
| `order.paid`, `order.failed`, `subscription.renewed` | Zahlung bestätigt, fehlgeschlagen, Abo verlängert (Bereich 5a) | `order_id`, `provider` bzw. `subscription_id`, `order_id`, `period_end` |
| `alert.raised` | Alarm zugestellt (seit 4.3.0, ab `alerts.webhook_min_severity`; nicht für Alarme der Quelle `webhook`) | `alert` (`key`, `source`, `severity`, `title`, `message`, `first_raised_at`, `occurrences`, `suppressed_since_last`, `context`), `site` (`url`, `cms_version`); Texte und Kontext redigiert |

`alert.raised` meldet die Alarmierung ([MONITORING.md](MONITORING.md#alarmierung-seit-430)); ein `critical`-Alarm im Cron oder auf der Konsole wird direkt nach dem Alarm zugestellt, sonst im nächsten Cron-Lauf. Ein Test-Ereignis `webhook.test` sendet der Knopf „Test senden“.

Weitere Ereignisse liefern Plugins über den Filter `cms_webhook_event` (`['bereich.aktion' => 'Bezeichnung']`) und lösen sie mit `WebhookService::getInstance()->dispatch('bereich.aktion', [...])` aus.

### Zustellung und Signatur

`POST` mit JSON `{"id": "<uuid>", "event": "…", "created_at": "…", "data": {…}}` und den Kopfzeilen `Content-Type: application/json`, `User-Agent: 365CMS-Webhooks/1.0`, `X-365CMS-Event`, `X-365CMS-Delivery` (UUID), `X-365CMS-Timestamp` (Unix-Zeit) und `X-365CMS-Signature: v1=<hex>`.

Empfänger prüfen: `hex(HMAC-SHA256(geheimnis, timestamp + "." + body)) == signatur` (zeitkonstant vergleichen) und den Zeitstempel auf höchstens 5 Minuten Abweichung. Die `X-365CMS-Delivery`-ID eignet sich zum Erkennen von Wiederholungen.

- **2xx** = zugestellt. Sonst bis zu 5 Wiederholungen nach 1, 5, 30, 120 und 720 Minuten, danach „aufgegeben“.
- **410 Gone** deaktiviert den Empfänger sofort; **20 Fehlschläge in Folge** ebenfalls (Hook `cms_webhook_endpoint_disabled`). Seit 4.3.0 folgt der Alarm `webhook.endpoint_disabled:<id>` (warning, als Admin-Hinweis und Mail, nie per Webhook); Wiedereinschalten oder Löschen des Empfängers entwarnt ihn. Seit 4.3.2 folgt er auch, wenn die sofortige Zustellung eines `critical`-Alarms den Empfänger abschaltet; bis 4.3.1 ging er in diesem Fall verloren.
- Zugestellt wird nur im Cron (`cms_cron_mail_queue` minütlich, sonst `cms_cron_hourly`), nie während einer Seitenanfrage. Seit 4.2.12 übernimmt ein Lauf die Zustellung vor dem Senden; „Test senden“, `webhooks:deliver` und ein gleichzeitiger Cron-Lauf (`cron.php`, `cron:run`) senden dieselbe Zustellung nicht doppelt.
- **Konsole (seit 4.3.0):** `php CMS/cli.php webhooks:deliver [--max-seconds=<s>]` sendet fällige Zustellungen wie der Cron, bis nichts mehr fällig ist; fehlgeschlagene und aufgegebene Zustellungen erscheinen als Warnung ([../../core/CLI.md](../../core/CLI.md#suche-sitemap-und-webhooks)).

### Technik

`CMS\Services\Webhooks\WebhookService`, `FeatureHooks\WebhookHooks`, Tabellen `cms_webhook_endpoints`, `cms_webhook_deliveries` ([DATABASE-SCHEMA.md](../../core/DATABASE-SCHEMA.md)), Löschfrist `webhooks.deliveries` (30 Tage, nur zugestellte und aufgegebene).

### Verwandte Dokumente

[BACKUP.md](BACKUP.md) · [../pages-posts/REVIEW.md](../pages-posts/REVIEW.md) · [../../core/HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)
