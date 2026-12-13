# Audit-Zusammenfassung: aktuelle Prüfserie

> **Stand:** 2026-12-13 | **Aktuelle Baseline:** 4.2.21 / Schema v27

## Zeitlinie

| Prüfung | Ergebnis | Heutige Bedeutung |
|---|---|---|
| Audit 2026-10-14 / Folgeaudit | 3.5.0-Sicherheits-, Performance-, Funktions-, Referenz- und GUI-Prüfung | historische Befund- und Fixbasis; OFFEN-14 … 19 umgesetzt |
| Folgeaudit 2026-11-08 | Prüfstand 3.5.6 → 4.0.0 | Vor-Umsetzungs-Snapshot; Hauptbefunde in 4.0.0 behoben |
| Folgeaudit 2026-11-09 | OFFEN-20 … OFFEN-26 nachgeprüft | umgesetzt; nur OFFEN-27 blieb offen |
| Folgeaudit 2026-11-12 | historisches Code-/Changelog-/Dokumentationsprotokoll 4.0 | PR-bezogene Evidenz, kein aktueller Backlog |
| Release-Audit 4.1.0 | Abschluss 4.1-Linie | 1 historisch offener Importpunkt: PERF-410-49 |
| Release 4.2.0 | Schema v27, Community und 4.2-Kernänderungen | Grundlage des Audits 4.2.0 |
| Audit 4.2.0 (AP-01 … AP-20), 23.11. bis 13.12.2026 | alle Prüfpunkte statisch und zur Laufzeit (MariaDB 10.11, MySQL 8.0, Browser, Attrappen) | Befunde in 4.2.1 bis 4.2.20 behoben, ausgeliefert mit 4.2.21 (13.12.2026); Reste in [CARRYOVER-4.2X](../v4.3/CARRYOVER-4.2X.md) |

## Wirklich offen

1. **PERF-410-49:** WXR-Import als Web-Request; am 13.12.2026 reproduziert (5600 Einträge, 504 nach 60 s
   hinter nginx). Lösung: Import in zeitbegrenzte Schritte teilen.

OFFEN-27 (Signatur für Core-Updatepakete) ist seit 4.2.9 umgesetzt (42X-06) und wird mit dem
Ed25519-Schlüssel des Betreibers wirksam; 4.2.21 ist nach Entscheidung vom 13.12.2026 unsigniert.

Alle weiteren alten Aufgaben bleiben nur als Evidenz sichtbar. Details:
[Offene Befunde](README.md#offene-befunde).

## 4.2-Prüfschwerpunkt

- Community-Modul: Access, Gate, Counter, Privacy, Queue, Attachments, Keyset-Listen.
- Schema v27: Neuinstallation, Upgrade, Repair, REQUIRED_*-Vertrag.
- lokales Captcha und Form-/Register-/Community-Integration.
- Medien: metadata stripping, EXIF-Orientierung und Alpha.
- Redirect-Manager und Payments/Refund/Zeitzonen.
- Rollen, SSO-Systemrolle `moderator` und neue Hooks.

Die operative Prüfliste ist
[AUDIT-KATALOG-4.2.0.md](AUDIT-KATALOG-4.2.0.md).
