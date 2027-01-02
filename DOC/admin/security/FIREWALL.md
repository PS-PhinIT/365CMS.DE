# 365CMS Projektdokumentation | Admin: Firewall

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Route:** `/admin/firewall` (Alt-Route `/admin/cms-firewall` leitet um) | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_firewall` | **Core-Modul:** `security`

## English (summary)

The application firewall runs on every web request (`Bootstrap` → `CMS\Services\SecurityRuntimeService::handleRequest()`). It evaluates rules from `cms_firewall_rules` (types `block_ip`, `block_range`, `allow_ip`, `block_ua`, `block_country`; mode `enforce` or `simulate`), applies an IP rate limit and logs events to `cms_security_log`. IPs with an `allow_ip` rule and signed-in accounts with `manage_settings` are exempt from the rate limit and its automatic blocks; manual block rules still apply to them. Admin page: `CMS/admin/firewall.php` → `CMS/admin/modules/security/FirewallModule.php` → `CMS/admin/views/security/firewall.php`. Actions: `save_settings`, `apply_baseline_profile`, `add_rule`, `delete_rule`, `toggle_rule`, `set_rule_mode`.

The firewall limits requests per IP and minute; it does not inspect content. Comment and form spam is handled by [ANTISPAM.md](ANTISPAM.md).

## Deutsch

### Einstellungen

| Option | Bedeutung | Laufzeit-Standard |
|---|---|---|
| `firewall_enabled` | Firewall aktiv | aus |
| `firewall_rate_limit` | max. Anfragen je IP im Zeitfenster (Ausnahmen siehe *Ablauf je Anfrage*) | 60 |
| `firewall_rate_window` | Zeitfenster in Sekunden | 60 |
| `firewall_block_duration` | Sperrdauer nach Überschreitung (s) | 3600 |
| `firewall_log_enabled` | auch erlaubte Treffer von Allow-Regeln protokollieren | aus |
| `firewall_simulation_preview_hours` | Zeitraum der Simulationsauswertung | 24 |

### Basisprofile (`apply_baseline_profile`)

| Profil | Rate-Limit / Fenster | Sperrdauer | Logging | Simulation |
|---|---|---|---|---|
| Entwicklung | 300 / 60 s | 5 min | an | 12 h |
| Staging | 120 / 60 s | 30 min | an | 24 h |
| Produktion | 60 / 60 s | 60 min | an | 48 h |

### Regeln (`add_rule`)

| Typ | Wert | Wirkung |
|---|---|---|
| `allow_ip` | einzelne IP | hat Vorrang: Request wird weder durch Regeln noch durch das Rate-Limit blockiert |
| `block_ip` | einzelne IP | 403 |
| `block_range` | CIDR, z. B. `198.51.100.0/24` | 403 |
| `block_ua` | Teilstring des User-Agents (min. 3 Zeichen) | 403 |
| `block_country` | ISO-Ländercode (2 Buchstaben) | 403: nur wirksam, wenn ein vorgelagerter Dienst den Header `CF-IPCountry` (Cloudflare) oder `X-AppEngine-Country` setzt |

Jede Regel hat optional Grund und Ablaufdatum (`expires_at`) und kann aktiviert/deaktiviert (`toggle_rule`) werden.

**Schreibweise (seit 4.4.6):** Adressen werden einheitlich gespeichert und verglichen. `2001:DB8::1` und `2001:db8:0:0:0:0:0:1` sind dieselbe Adresse, `::ffff:198.51.100.7` gilt wie `198.51.100.7`. Eine Obergrenze für die Zahl der ausgewerteten Regeln gibt es nicht mehr (vorher 500).

**Schutz vor Selbstsperre (seit 4.4.6):** Eine scharfe Regel, die auf Deine eigene Adresse, Deinen Browser oder Dein Land zutrifft, lehnt das CMS beim Anlegen, Einschalten und Scharfschalten ab. Sie ist erst möglich, wenn eine Erlaubnisregel ohne Ablauf für Deine Adresse besteht. Solange eine scharfe Regel auf Dich zutrifft, lässt sich auch diese Erlaubnisregel weder löschen noch ausschalten, und ohne sie lässt sich die Firewall nicht einschalten (auch nicht über ein Härtungsprofil).

**Modus (`set_rule_mode`):**
- `enforce`: Regel blockiert.
- `simulate`: Regel blockiert **nicht**, Treffer werden als `simulated` protokolliert. So lassen sich neue Regeln gefahrlos testen; eine scharfe Regel, die ebenfalls passt, sperrt seit 4.4.6 trotzdem (vorher hebelte eine ältere Simulationsregel sie aus); die Auswertung zeigt die Treffer der letzten `firewall_simulation_preview_hours` Stunden.

Seit 4.5.1 lassen sich mehrere Regeln auf einmal schalten, scharfschalten, simulieren und löschen (`bulk`, [Mehrfachauswahl](../BULK-ACTIONS.md)). Erlaubnisregeln werden zuerst ein- und zuletzt ausgeschaltet, damit der Schutz vor der eigenen Aussperrung greift.

### Ablauf je Anfrage

1. Abgelaufene Laufzeitsperren entfernen.
2. Regeln auswerten (`allow_ip` vor Block-Regeln; automatische Sperren werden für Administratoren übersprungen, siehe unten).
3. Bei Block-Treffer: HTTP 403 und Log-Eintrag.
4. Bei `allow_ip`-Treffer endet die Prüfung hier; die IP unterliegt keinem Rate-Limit.
5. Rate-Limit prüfen; bei Überschreitung HTTP 429 und eine temporäre Sperre (`firewall_block_duration`, Regel `block_ip` mit Grund „Automatisches Rate-Limit“).
6. Fehler in der Firewall selbst blockieren die Seite nicht (Warnung im Logger-Kanal `security.runtime`).

**Administratoren:** Anfragen angemeldeter Konten mit `manage_settings` zählen nicht zum Rate-Limit, und automatische Sperren gelten für sie nicht. Vorher sperrte zügiges Arbeiten im Backend mit den Standardwerten (60 Anfragen je Minute) die eigene IP für eine Stunde aus, einschließlich der Firewall-Seite. Manuell angelegte Block-Regeln gelten auch für Administratoren, auch wenn für dieselbe IP zusätzlich eine automatische Sperre besteht. Vor der Anmeldung zählen Anfragen wie die jedes anderen Besuchers; für feste Büro-IPs empfiehlt sich eine Regel „IP erlauben“.

Die Client-IP ermittelt `Security::getClientIp()`; hinter Proxys/CDN muss die Weitergabe der echten IP korrekt konfiguriert sein, sonst wird die Proxy-IP gesperrt.

### Tabellen

- `cms_firewall_rules` (`rule_type`, `rule_mode`, `value`, `reason`, `is_active`, `expires_at`)
- `cms_security_log` (`action` z. B. `blocked`, `simulated`, `allowed`, `ip_address`, `request_uri`, `user_agent`, `rule_matched`, `user_id`, `extra`). Das Protokoll enthält volle IP-Adressen und Browserkennungen, auch von Abweisungen durch Antispam, Formulare und Community. Seit 4.2.17 löscht der tägliche Löschlauf Einträge nach 7 Tagen (Regel `security_log`, Filter `cms_data_retention_days`, sichtbar unter *Einstellungen → Löschfristen*), unabhängig davon, ob die Firewall eingeschaltet ist. Die Zählzeilen des Rate-Limits (`allowed` ohne Regel, eine je Seitenaufruf) löscht die Firewall seit 4.3.9 schon nach 2 Stunden; das größte Zeitfenster ist eine Stunde.

Auswertung im Admin über die Kachel *Sicherheits-Audit-Log* (Kategorie Protokolle) auf *Website-Zustand* bzw. *Berichte* (`/admin/logs/security-audit`, siehe [../diagnose/DIAGNOSE.md](../diagnose/DIAGNOSE.md#protokolle-adminlogs)).

### Verwandte Dokumente

[ANTISPAM.md](ANTISPAM.md) · [SECURITY-AUDIT.md](SECURITY-AUDIT.md) · [../../core/SECURITY.md](../../core/SECURITY.md)
