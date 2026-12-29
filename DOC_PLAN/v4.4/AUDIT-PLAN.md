# 365CMS 4.4: Audit-Läufe

> **Stand:** 2026-12-29 | **Grundlage:** 4.3.9 und der Entwicklungsstand 4.4

Je Thema ein eigener Lauf. Das Audit 4.3.6 mit 179 Befunden ist umgesetzt; die Läufe suchen, was dort fehlte, ob Korrekturen
sich umgehen lassen und was seither dazukam. Jeder Befund wird nachgestellt, bevor er behoben wird, und bekommt einen Test, der
vorher fehlschlägt.

**Wohin die Korrektur geht:** Fehler und Lücken, die schon in 4.3.9 stecken, kommen als Zwischen-Release 4.3.x mit Changelog. Nur
was neue Funktionen von 4.4 betrifft, bleibt im 4.4-Zweig. Damit gehört auch Welle E1 (V44-06) zu 4.3.x, soweit sie Fehler behebt.

| Lauf | Thema | Umfang | Wann | Stand |
|---|---|---|---|---|
| A1 | Sicherheit | ohne Anmeldung erreichbare Wege; Rechte angemeldeter Konten; Installer, Update, Import | vor E2 | läuft |
| A2 | Bugs und Fehlerhaftes | V44-06, Randfälle beim Speichern, Nebenläufigkeit, Zeitzonen, Fehlerwege | mit E1 | begonnen |
| A3 | Funktionen | jede Admin-Seite und jeder öffentliche Weg einmal vollständig bedient | nach A2 | offen |
| A4 | Lücken und Fehlendes | Bedienwege ohne Abschluss, Einstellungen ohne Wirkung, fehlende Löschwege, DE/EN-Texte | nach A3 | offen |
| A5 | Verweise | Links, Hilfetexte, Doku, Menüs, Weiterleitungen, Assets, tote Dateien | nach A3 | offen |
| A6 | Variablen und Konfiguration | ungenutzte oder nie gesetzte Variablen, Konstanten, Optionen, Übersetzungsschlüssel, Spalten | nach A2 | offen |
| A7 | Performance | Abfragen, Indizes, Speicher, Assets, große Datenmengen | mit E2 | offen |
| A8 | Best Practice | Barrierefreiheit, Datenschutz, HTTP, PHP 8.4, Fehlerbehandlung, doppelter Code | nach E3 | offen |
| A9 | Abnahme 4.4.0 | Sicherheit und Performance aller Wellen, Update von 4.3.x, PHP 8.4 und MySQL 8 | mit W6 | offen |
