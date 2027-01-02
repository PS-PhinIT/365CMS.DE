# 365CMS: Admin: Löschfristen

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable

## English (summary)

*Settings → Retention periods* (`/admin/data-retention`) lists every automatic deletion rule in one place: period,
action (delete or anonymise), a dry run showing how many entries the next run would affect, and the last run. Rules
run daily with the cron and can be run manually per rule or all at once (with confirmation). Periods are configured
where the data lives; comment IP retention is configured on this page.

## Deutsch

### Regeln im Core

| Regel | Schlüssel | Frist (Standard) | Aktion | Einstellung |
|---|---|---|---|---|
| Seitenaufrufe | `page_views` | 365 Tage | Löschen | Filter `cms_data_retention_days` |
| Core Web Vitals | `core_web_vitals` | 90 Tage | Löschen | Filter |
| 404-Monitor | `not_found_logs` | 90 Tage | Löschen | Filter |
| Tages-Logdateien (auch das PHP-Fehlerlog, das der Tageslauf als `error-JJJJ-MM-TT.log` ablegt) | `log_files` | 30 Tage | Löschen | Filter |
| Freie Sperrdateien (`cache/locks/*.lock` bzw. `CMS_LOCK_PATH`, etwa `cms-importer-<id>.lock`; seit 4.3.2). Seit 4.3.3 nur Sperrdateien von 365CMS: leer mit bekanntem Namen aus Core oder angemeldetem Plugin, oder mit gültiger Sperrinfo einer abgebrochenen Sperre (dann unabhängig vom Namen). Andere Dateien bleiben liegen; die Regel meldet sie im Protokoll `retention` als Warnung („fremde Dateien im Sperrverzeichnis nicht gelöscht“). Ein eigenes `CMS_LOCK_PATH` trotzdem nur für 365CMS nutzen, nie `/run/lock`, `/var/lock` oder `/tmp` | `lock_files` | 30 Tage unbenutzt | Löschen (gehaltene Sperren bleiben) | Filter |
| Aktivitäts-/Audit-Protokoll | `activity_log`, `audit_log` | nie | Löschen | Website-Zustand → Sicherheits-Audit |
| Protokoll „Als Benutzer ansehen“ (4.5.4) | `view_as_sessions` | 180 Tage, mindestens 90 (0 = nie) | Löschen der Ansichten samt ihren Aufrufen (`view_as_requests`) | Website-Zustand → Sicherheits-Audit |
| Sicherheitsprotokoll (Abweisungen von Firewall, Antispam, Formularen und Community mit IP und Browserkennung) | `security_log` | 7 Tage; Zählzeilen des Rate-Limits 2 Stunden (seit 4.3.9, durch die Firewall) | Löschen, auch bei ausgeschalteter Firewall | Filter |
| Abgelaufene Sitzungen (Sitzungsregister mit IP und Browserkennung; seit 4.3.6) | `sessions` | 1 Tag nach Ablauf der Sitzung; Altzeilen ohne Ablaufzeit 1 Jahr plus Frist nach der letzten Aktivität | Löschen | Filter (mindestens 1 Tag) |
| Abgelaufene Passwort-Links (mit E-Mail-Adresse; seit 4.3.6) | `password_resets` | 1 Tag nach Ablauf des Links | Löschen | Filter (mindestens 1 Tag) |
| Anmeldeversuche und Ratenlimits (Kennung, IP; seit 4.3.6) | `login_attempts` | 2 Tage nach dem Versuch, länger als jede Sperre (längstes Fenster: 1 Tag) | Löschen | Filter (mindestens 2 Tage) |
| Abgelaufene E-Mail-Bestätigungen (offene E-Mail-Änderungen `pending_email*` und Bestätigungs-Links `email_verification_token`/`_expires` im Benutzerkonto; seit 4.3.6) | `email_tokens` | 1 Tag nach Ablauf des Links | Löschen; der Bestätigungsstatus `email_verified_at` bleibt | Filter (mindestens 1 Tag) |
| Suchbegriff-Statistik | `search_terms` | 365 Tage | Löschen | Suchindex → Einstellungen |
| Download-Abrufe (Rohdaten) | `downloads.events` | 90 Tage | Löschen | Downloads → Einstellungen |
| Berichte der GitHub-Abgleiche (4.5.3) | `downloads.source_runs` | 90 Tage (0 = nie) | Löschen; Verbindungen und Downloads bleiben | Downloads → Einstellungen |
| Formulareingänge | `forms.submissions` | 365 Tage (je Formular änderbar) | Löschen samt Dateien | Formulare → Einstellungen |
| Papierkorb | `trash` | 30 Tage | Endgültig löschen (verwendete Medien bleiben) | Papierkorb |
| Kommentar-IP-Adressen | `comment_ips` | nie | Kürzen (letzter Block 0) oder entfernen | diese Seite |
| Revisionen (4.4.0) | `revisions` | aus | Löschen; behält je Inhalt die neuesten 20, 10 oder 5, einstellbar unter *Einstellungen → Performance → Datenbank* |
| Abgelaufener Cache (4.4.0) | `cache_files` | aus | Löschen (Cache-Dateien, die seit mindestens einem Tag abgelaufen sind) |
| Mail-Queue (erledigte Jobs) | `mail_queue` | 30 Tage | Löschen (nur versendet oder endgültig fehlgeschlagen, offene Jobs bleiben) | Filter `cms_mail_retention_days` |
| Mail-Protokoll | `mail_log` | 90 Tage | Löschen | Filter `cms_mail_retention_days` |
| Funktionsnutzung (Telemetrie) | `feature_usage` | 180 Tage | Löschen | Filter `cms_feature_usage_retention_days` |
| KI-Protokoll und Kontingentzähler (4.4.4) | `ai_activity` | 31 Tage | Löschen (Audit-Einträge zu KI-Anfragen, Zähler je Person und Anbieter) | *KI-Einstellungen → Aufbewahrung* |
| Erledigte DSGVO-Anträge (4.4.4) | `privacy_requests` | 3 Jahre nach Abschluss | Anonymisieren; Art und Zeitpunkte bleiben als Nachweis | fest |
| Fehlerberichte (4.4.5) | `error_reports` | 90 Tage | Löschen (Meldungen aus dem Adminbereich mit Adresse, Kontext und meldendem Konto) | fest |
| Rücknahme von Release-Paketen (4.5.1) | `content.release_undo` | 30 Tage nach der Veröffentlichung; nach einer Rücknahme sofort, sobald ihre Folgeaktionen erledigt sind | Leeren des früheren Stands der Inhalte (`content_release_items.before_json`); der Eintrag bleibt, das Paket lässt sich nicht mehr zurücknehmen | fest |
| Einsendungen der Upload-Seite (4.5.2) | `public_uploads.submissions` | 90 Tage, einstellbar an der Upload-Seite (0 = nie) | Löschen nicht bearbeiteter Einsendungen samt Dateien, abgelehnter Einträge (ab der Ablehnung) und abgelaufener Einladungen ohne Einsendung; bei übernommenen Einsendungen Leeren von Konto, Name, E-Mail und Nachricht, bei den übrigen abgelaufenen Einladungen der E-Mail |
| Webhook-Zustellprotokoll | `webhooks.deliveries` | 30 Tage | Löschen (zugestellte, aufgegebene und seit 4.3.4 nach 30 Tagen noch offene Zustellungen; offene werden dabei zuerst aufgegeben) | fest |
| Nutzung der API-Integrationen (4.4.0) | `api.usage` | 365 Tage | Löschen (Anfragen je Integration und Tag, ohne IP-Adressen) | fest |
| Newsletter: unbestätigte Anmeldungen | `newsletter.pending` | 14 Tage | Löschen | Newsletter → Einstellungen |
| Rechnungen | `invoices.archive` | keine automatische Löschung (8 Jahre Aufbewahrung, § 147 AO, § 14b UStG) | DSGVO-Löschungen setzen einen Sperrvermerk | nur Anzeige |
| Nie bezahlte Bestellungen (4.4.6) | `orders.unpaid` | aus; mindestens 14 Tage | Löschen: storniert, fehlgeschlagen oder als Online-Zahlung abgebrochen, ohne Zahlung und ohne Rechnung; offene Käufe auf Rechnung bleiben | *Abos → Pakete* |
| Testphasen gelöschter Konten (4.6.2) | `membership.person_key` | 12 Monate ab dem Löschen des Kontos, einstellbar 0 bis 60; 0 = sofort mit dem Konto | Anonymisieren: Der Prüfwert der E-Mail-Adresse (`trial_uses.person_key`) wird geleert, Paket und Zeitraum bleiben ohne Bezug zur Person. Bestehende Konten sind nicht betroffen ([MEMBERSHIP.md](../subscription/MEMBERSHIP.md#daten-und-fristen)) | *Abos → Pakete* |
| Community: IP-Kennung | `community.ip_hash` | `ip_hash_days`, Standard 30 | Anonymisieren (`ip_hash = NULL`) | Community-Verwaltung → Einstellungen |
| Community: Lesestatus | `community.read_states` | 180 Tage | Löschen | Community |
| Community: verwaiste Uploads | `community.orphan_uploads` | 24 Stunden | Zeile und Datei löschen | Community |
| Community: Server-Entwürfe | `community.drafts` | 30 Tage | Löschen | Community |
| Community: erledigte Meldungen | `community.reports` | 365 Tage | Löschen | Community |
| Community: Moderationsprotokoll | `community.moderation_log` | 365 Tage | Löschen | Community |
| Community: Verwarnungen | `community.warnings` | 730 Tage nach Ablauf; ohne Ablauf 1825 Tage nach Anlage | Löschen | Community |
| Community: Sperren | `community.bans` | 365 Tage nach Aufheben/Ablauf; dauerhaft bis zur Aufhebung | Löschen | Community |
| Community: Bearbeitungsverlauf | `community.revisions` | 365 Tage | Löschen, jüngste Fassung bleibt | Community |

Die Regeln `sessions`, `password_resets`, `login_attempts` und `email_tokens` (seit 4.3.6) zählen die Frist ab dem
Ablauf bzw. ab dem Versuch. Vorher blieben diese Daten unbegrenzt liegen oder wurden nur zufällig bei einer Anmeldung
bereinigt.

Bezeichnungen und Beschreibungen der eingebauten Regeln (Core, Mail, Webhooks, Rechnungen, Community) kommen seit 4.3.6
aus den Sprachschlüsseln `retention.rule.<schlüssel>` und `retention.rule.<schlüssel>_desc` (`CMS/lang/de.yaml`,
`en.yaml`); der Hinweis „Frist per Filter …“ aus `retention.rule.filter_hint`. Die englische Oberfläche zeigt sie damit
auf Englisch. Plugins übergeben ihre Texte weiter selbst; `RetentionRule::text($schlüssel, $rückfall)` liefert die
Übersetzung oder den Rückfalltext.

Gelöscht wird in Blöcken zu 5 000 Zeilen: je Tabelle und Lauf mindestens 40 Blöcke, danach weiter, solange das
Zeitbudget von 20 Sekunden reicht (höchstens 2 000 Blöcke). Große Rückstände werden so in wenigen Läufen abgebaut.

Die Community-Regeln registriert `CommunityRetention::registerAll()` unabhängig vom aktuellen Modulschalter: Das Abschalten hält Datenzugriff und -löschung auseinander, daher laufen Fristen weiter. Ihre Verarbeitung nutzt eigene Blöcke (`500` Zeilen, höchstens `20` Durchgänge) und UTC-Grenzen. `0` deaktiviert eine betroffene Community-Regel; Werte aus `cms_community_retention_days` werden auf 7–3650 Tage begrenzt, `orphan_uploads` bleibt fest bei 24 Stunden. Lesemarken der Foren, Abos, Reaktionen, Stimmen, Ignorierliste und Abzeichen haben keine eigene Frist, sondern werden mit dem Konto gelöscht. Das Thema im zentralen Papierkorb folgt seiner Core-Frist; offene Meldungen verhindern das automatische endgültige Löschen.

### Seite `/admin/data-retention`

- Kopf: Anzahl Regeln, aktive Regeln, fällige Einträge; *Alle Regeln jetzt ausführen*.
- Je Regel: Frist, Aktion, **Probelauf** (Anzahl, die der nächste Lauf betreffen würde), letzter Lauf mit Anzahl,
  Links zu den Einstellungen, *Jetzt ausführen* (nur bei Frist > 0, mit Bestätigung).
- Cron-Lauf, *Alle Regeln jetzt ausführen* und *Jetzt ausführen* teilen sich seit 4.3.0 die Sperre `retention`.
  Läuft bereits ein Durchgang, meldet die Seite „Die Datenaufbewahrung läuft bereits“; der Cron überspringt den Lauf
  und versucht es am nächsten Tag erneut. Lässt sich die Sperrdatei nicht anlegen (seit 4.3.2), meldet die Seite
  „Die Sperrdatei der Datenaufbewahrung konnte nicht angelegt werden“ (Details im Log-Kanal `retention`); der Cron
  überspringt den Lauf.
- Abschnitt *IP-Adressen in Kommentaren*: Frist in Tagen (0 = nie) und Vorgehen (kürzen oder entfernen). Die
  Kommentare selbst bleiben erhalten.
- **Konsole (seit 4.3.0):** `php CMS/cli.php retention:run` führt alle Regeln aus, `--rule=<schlüssel>` eine,
  `--dry-run` zeigt nur die fälligen Einträge wie der Probelauf. Dieselbe Sperre `retention`: läuft schon ein
  Durchgang, endet der Befehl mit Exit-Code 75; ist die Sperrdatei nicht anlegbar, mit Exit-Code 1
  (`lock_unavailable`, seit 4.3.2) ([../../core/CLI.md](../../core/CLI.md#datenaufbewahrung)).


### Erweiterung

Bereiche melden eigene Regeln mit `DataRetentionService::registerRule(new RetentionRule(...))` an (Schlüssel,
Bezeichnung, Frist, Zähl- und Lösch-Callback); sie erscheinen automatisch auf dieser Seite.

### Dateien

`CMS/admin/data-retention.php`, `CMS/admin/modules/legal/DataRetentionModule.php`,
`CMS/admin/views/legal/data-retention.php`, `CMS/core/Services/DataRetentionService.php`,
`CMS/core/Services/Retention/*`
