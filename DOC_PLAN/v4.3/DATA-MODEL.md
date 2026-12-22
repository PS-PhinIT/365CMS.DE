# 365CMS 4.3: Datenmodell und Migration (Schema v28)

> **Stand:** 2026-12-07 | **Basis:** Schema v27 (118 Tabellendefinitionen) | **Ziel:** v28 (119) | **Status:** Spezifikation | **Ausgeliefert:** 4.3.0 (14.12.2026)

4.3 braucht genau **eine** neue Tabelle, **ein** neues Recht und neue Einstellungsschlüssel. Keine bestehende Tabelle
ändert Spalten oder Indizes. Keine 4.4-Vorarbeit ([D43-07](DECISIONS.md#d43-07--44-grenze)).

## Neue Tabelle `{prefix}alert_state`

```sql
CREATE TABLE IF NOT EXISTS {prefix}alert_state (
    alert_key        VARCHAR(120) NOT NULL,
    source           VARCHAR(40)  NOT NULL DEFAULT 'system',
    severity         VARCHAR(10)  NOT NULL DEFAULT 'warning',
    title            VARCHAR(150) NOT NULL DEFAULT '',
    message          TEXT         NULL,
    context_json     LONGTEXT     NULL,
    first_raised_at  DATETIME     NOT NULL,
    last_raised_at   DATETIME     NOT NULL,
    last_sent_at     DATETIME     NULL,
    last_channels    VARCHAR(60)  NULL,
    occurrences      INT UNSIGNED NOT NULL DEFAULT 1,
    suppressed_count INT UNSIGNED NOT NULL DEFAULT 0,
    acknowledged_at  DATETIME     NULL,
    acknowledged_by  INT UNSIGNED NULL,
    resolved_at      DATETIME     NULL,
    PRIMARY KEY (alert_key),
    INDEX idx_open (resolved_at, severity, last_raised_at),
    INDEX idx_source (source, last_raised_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

| Regel | Festlegung |
|---|---|
| Zeitwerte | UTC, `Y-m-d H:i:s` (wie Community-Tabellen); Anzeige in der Zeitzone der Installation |
| Personenbezug | keiner: `context_json` ist redigiert, `acknowledged_by` ist eine Konto-ID ohne Fremdschlüssel. Beim endgültigen Löschen eines Kontos setzt `UserDataEraser` `acknowledged_by` auf `NULL` (Erweiterung um eine Update-Regel, kein Löschen) |
| Größe | eine Zeile je Schlüssel; Schlüssel mit variablem Teil (`:<task>`, `:<id>`) sind begrenzt (Tasks, Endpunkte). Obergrenze 1 000 Zeilen; ab 1 000 Zeilen (gezählt wird die ganze Tabelle) verwirft `raise()` neue Schlüssel der Quelle `plugin:*`: Log-Grund `state_full`, Audit `alerts.state_full` höchstens einmal je Stunde (umgesetzt in 4.3.2) |
| Aufbewahrung | entwarnte Zeilen nach 90 Tagen löschen (Regel `alert_state`, Datumsspalte `resolved_at`) |
| Keine Historie | Einzelne Vorkommen stehen im Audit-Log (`alerts.raised`) und im Logger-Kanal `alerts`; eine eigene Verlaufstabelle ist nicht vorgesehen ([D43-04](DECISIONS.md#d43-04--alarmereignis)) |

## Recht `manage_alerts`

- Schritt `capabilities_v28` nach dem Muster von `capabilities_v27`: einmalig (Marker in `settings`), vorhandene
  Einträge in `role_permissions` werden nie überschrieben. Standard: nur Rolle `admin`.
- Ansehen der Alarmübersicht bleibt bei `manage_system`.
- Die Benennung folgt den Core-Rechten (`manage_settings`, `manage_system`); `alerts.manage` aus der 4.1-Spezifikation
  entfällt.

## Einstellungen

Alle Werte in `settings`, Gruppe `alerts`, nicht verschlüsselt, `autoload = 0`. Liste und Standards:
[ALERTING.md, Einstellungen](ALERTING.md#einstellungen). Vorhandene Schlüssel `monitor_alert_email`,
`monitor_email_notifications_enabled`, `security_email_notifications_enabled` und `security_alert_*` bleiben.

## Sperrdateien

Keine Datenbankänderung. Neues Verzeichnis `cache/locks/` (wird bei Bedarf angelegt), optional `CMS_LOCK_PATH` in
`config/app.php`. `cache/` ist im Web bereits gesperrt (`.htaccess`, `RewriteRule ^(?:config|core|logs|backups|cache|private)`).

## Audit ohne Schemaänderung

`audit_log` erhält keine Spalte `source`. Konsole und Cron schreiben `source`, `os_user`, `command` und
`exit_code` in `metadata` ([D43-02](DECISIONS.md#d43-02--konsolenrechte-und-audit)). Begründung: `audit_log` ist groß;
ein `ALTER TABLE` mit Standardwert würde bei großen Installationen das Update verlängern, und die Filter der
Protokollansicht arbeiten bereits über Kategorie, Aktion und Zeit.

## Migration v27 → v28

| Schritt | Ort | Inhalt |
|---|---|---|
| 1 | `SchemaManager::getSchemaQueries()` | Tabelle `alert_state` (Neuinstallation) |
| 2 | `MigrationManager` Schritt `v28` | `CREATE TABLE IF NOT EXISTS alert_state`; `capabilities_v28`; Übernahme von `security_alerts.last_sent` in `alert_state` (`last_sent_at` der drei Sicherheitsschlüssel, `resolved_at = last_sent_at`) |
| 3 | `SchemaManager::ensureFeatureSchema()` | Laufzeitprüfung wie bei v27 (idempotent) |
| 4 | `REQUIRED_COLUMNS`, `REQUIRED_INDEXES` | Spalten und Indizes von `alert_state` in den Integritätsvertrag |
| 5 | `SCHEMA_VERSION` | `v28` in `SchemaManager` und `MigrationManager` (beide Konstanten zusammen) |
| 6 | Doku | `DOC/core/DATABASE-SCHEMA.md`: 119 Tabellendefinitionen, Abschnitt v28 |

Rückweg: Ein 4.2-Code-Stand läuft gegen ein v28-Schema weiter (zusätzliche Tabelle und Einstellungen werden
ignoriert). Ein Zurücksetzen der Datenbank auf v27 ist nicht vorgesehen und nicht nötig.

## Prüfungen

- Neuinstallation und Upgrade v26 → v28, v27 → v28 auf MariaDB 10.11 und MySQL 8.0 (siehe [TEST-PLAN.md](TEST-PLAN.md)).
- Zweiter Migrationslauf ändert nichts (Idempotenz), auch wenn `capabilities_v28` von Hand entfernt wurde und das
  Recht in `role_permissions` schon besteht.
- `DatabaseUpdateRunner::missingSchemaElements()` meldet eine fehlende `alert_state`.
