# Zwischenaudit je Version

> **Stand:** 2027-01-02 | **Gilt für:** jede Version ab 4.4 | **Zweck:** fester Prüfablauf vor jeder Veröffentlichung

Jede Version bekommt vor der Veröffentlichung dieselben Prüfläufe, jeden für sich. Eine Version erscheint erst, wenn alle Läufe
abgeschlossen sind.

## Läufe

| Lauf | Thema | Was geprüft wird | Fertig, wenn |
|---|---|---|---|
| Z1 | Sicherheit und ausnutzbare Wege | jeder neue oder geänderte Eingang ohne Anmeldung, mit einfachem Konto und mit eingeschränkter Admin-Rolle: Rechte, CSRF, XSS, SQL, Pfade, Abrufe fremder Adressen, Massenaufrufe, Preisgabe von Konten; dazu Ketten aus mehreren kleinen Schwächen | jeder Weg im Protokoll steht und jeder Fund nachgestellt oder widerlegt ist |
| Z2 | Bugs und Fehlerhaftes | Randwerte, leere und sehr große Eingaben, gleichzeitige Zugriffe, Abbruch mitten im Vorgang, Zeitzonen, Zweitsprache | jeder Fehler einen Test hat, der vorher fehlschlägt |
| Z3 | Lücken und Fehlendes | Abläufe ohne Abschluss, fehlende Löschwege, fehlender Export für Datenauskünfte, Einstellungen ohne Wirkung, fehlende Texte DE/EN | jede neue Funktion angelegt, geändert, gelöscht und exportiert wurde |
| Z4 | Best Practice | Barrierefreiheit (WCAG 2.2 AA), Datenschutz, HTTP, Fehlerbehandlung, doppelter Code, abgekündigte PHP-Funktionen | Abweichungen behoben oder begründet sind |
| Z5 | Performance | Abfragen und Laufzeit mit 20.000 Beiträgen, 5.000 Medien und 10.000 Konten; Speicher; Gewicht der Seite | kein Messwert gegenüber der Vorversion um mehr als 10 % schlechter ist |
| Z6 | Funktionen | jede neue und jede berührte Seite im Browser bedient, mit und ohne JavaScript, mobil und Desktop | jede Zeile des Funktionskatalogs einen Nachweis hat |
| Z7 | Verweise | Links, Hilfetexte, Doku, Menüs, Weiterleitungen, Assets, tote Dateien | die Prüfung der Verweise ohne Fund läuft |
| Z8 | Variablen und Konfiguration | nie gesetzte oder ungenutzte Variablen, Konstanten, Optionen, Übersetzungsschlüssel, Spalten | jeder Fund entfernt oder als gewollt vermerkt ist |
| Z9 | Bibliotheken | Sicherheitsmeldungen, Versionen und Lizenzen aller mitgelieferten Pakete | keine offene Meldung mit Betroffenheit übrig ist |
| Z10 | Abnahme | Neuinstallation, Update von der letzten und der ältesten unterstützten Version, volle Testreihe auf allen unterstützten PHP- und Datenbankversionen | alles bestanden oder jede Ausnahme benannt ist |

## Regeln

- Z1 bis Z9 beginnen, sobald eine Stufe fertig programmiert ist, nicht erst am Ende der Version. Z10 kommt zuletzt.
- Fehler, die schon veröffentlichte Versionen betreffen, erscheinen als Patch-Release der laufenden Linie mit eigenem Changelog.
  Sicherheitsfehler warten nicht auf die nächste Version.
- Jede Version führt ihr Protokoll in `v<Hauptversion>/<Version>-AUDIT.md`: Lauf, Datum, geprüfter Umfang, Funde mit Schwere und
  Korrektur, nicht Geprüftes. Ein Lauf ohne Fund steht ebenfalls darin.
- Patch-Releases brauchen Z1, Z2 und Z10 für die geänderten Stellen und Z9 für alle Bibliotheken.
- Vor jeder Hauptversion (5.0.0, 6.0.0) laufen alle Themen über das gesamte CMS, nicht nur über die Änderungen.

## Übersicht

| Version | Schwerpunkt der Prüfung | Protokoll | Stand |
|---|---|---|---|
| 4.4 | Feldtypen, Sprachen, Vorschau, öffentliche API, Backups | [4.4-AUDIT-PLAN.md](v4/4.4-AUDIT-PLAN.md) | abgeschlossen mit 4.4.6 (30.12.2026); MySQL 5.7 nicht geprüft |
| 4.5 | Arbeitsfassungen, Freigaben, gespeicherte Ansichten, Ansehen als anderer Benutzer | [4.5-AUDIT.md](v4/4.5-AUDIT.md) | abgeschlossen mit 4.5.4 (02.01.2027) |
| 4.6 | E-Rechnung, Rechte der Redaktion, Zugriffsregeln in allen Ausgabewegen, Zahlungen | [4.6-AUDIT.md](v4/4.6-AUDIT.md) | 4.6.0 abgeschlossen (02.01.2027), Rechtslage nicht an den Originalen geprüft; 4.6.1 mit Z1 bis Z8 geprüft, Z9 und Z10 offen; 4.6.2 und 4.6.3 offen |
| 4.7 | Formulare mit Zahlung, Bewerbungsdaten, Karten, Rezepte | `v4/4.7-AUDIT.md` | offen |
| 4.8 | Automationen, eingehende Webhooks, Statistik ohne Cookies | `v4/4.8-AUDIT.md` | offen |
| 4.9 | Trennung der Websites, Seiten-Cache, automatische Updates, MCP | `v4/4.9-AUDIT.md` | offen |
| 5.0 | Baukasten: Ausgabe, Rechte je Element; **Gesamtaudit** | `v5/5.0-AUDIT.md` | offen |
| 5.1 bis 5.3 | die jeweilige Stufe des Baukastens | `v5/<Version>-AUDIT.md` | offen |
| 6.0 | Erweiterungsmodell und Rechte der Erweiterungen; **Gesamtaudit** | `v6/6.0-AUDIT.md` | offen |
| 6.1 bis 6.5 | die jeweilige Stufe ([Plan 6.x](v6/README.md)) | `v6/<Version>-AUDIT.md` | offen |
