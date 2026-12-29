# 365CMS 4.5 bis 4.9: Weg bis 5.0

> **Stand:** 2026-12-29 | **Voraussetzung:** 4.4.0 | **Status:** geplant | **Nummern:** [FUNKTIONEN.md](../v5.0/FUNKTIONEN.md)

Festgelegt am 29.12.2026: Die Funktionen aus der Liste für 5.0 erscheinen schrittweise in 4.4.x bis 4.9.x, sobald ihre Grundlage steht.
5.0.0 bis 5.x gehört dem [visuellen Seiten-Baukasten](../v5.0/BAUKASTEN.md), der auf diesen Funktionen aufbaut.

## Überblick

| Version | Schwerpunkt | Punkte | Warum hier |
|---|---|---|---|
| 4.4.0 | Vorgriffe in laufenden Wellen | V50-07, V50-41, V50-64; Widerrufs- und Kündigungsfunktion | klein, oder das Gesetz gilt schon |
| 4.4.1 | Medien | V50-16 bis V50-19 | hängt von keiner anderen Welle ab |
| 4.4.2 | SEO und Sprachen | V50-29, V50-39, V50-40, V50-44 | baut auf Linkprüfung, Feldtypen und Sprachmodell aus 4.4.0 auf |
| 4.4.3 | Sicherheit | V50-54, V50-55, V50-56, V50-61 | Schutz vor den größeren Umbauten |
| 4.5.x | Redaktion und Zusammenarbeit | V50-04, V50-08 bis V50-14 | die Arbeitsfassung ist Grundlage für Release-Pakete und den Baukasten |
| 4.6.x | Zugriff, Mitglieder, Verkauf | V50-02, V50-03, V50-21, V50-22, V50-23 | zeitversetzte Freigabe braucht die Zugriffsregeln |
| 4.7.x | Formulare, Bereiche, Vorlagen | V50-28, V50-35, V50-36, V50-47 bis V50-50, V50-60 | spätere Elemente des Baukastens, hier schon als Block |
| 4.8.x | Automation, Newsletter, Statistik | V50-05, V50-30 bis V50-34, V50-51 | Regeln nutzen Ereignisse aus 4.6 und 4.7 |
| 4.9.x | Suche, Daten, Betrieb, Plattform | V50-01, V50-06, V50-42, V50-43, V50-45, V50-57, V50-58, V50-62 | größte Eingriffe, mit Zugriffsregeln und Aktionsregister als Grundlage |
| 5.0.0 bis 5.x | Baukasten | [BAUKASTEN.md](../v5.0/BAUKASTEN.md); mit 5.0.0 entfallen die alten `*_en`-Spalten und abgekündigte Schnittstellen | neues Inhaltsformat und Bruch der Kompatibilität, deshalb Hauptversion |
| daneben | Ausbau | alles mit *5.x*, danach die Module | Shop, Kurse, Helpdesk, CRM, Buchung |

## Stufen und Abnahme

Die Stufen von 4.4.x stehen in [v4.4/ROADMAP.md](../v4.4/ROADMAP.md#vorgriffe-auf-50).

| Version | Inhalt | Gate |
|---|---|---|
| 4.5.0 | Arbeitsfassung, Befehlspalette (V50-04, V50-11) | Besucher sehen bis zur Veröffentlichung die alte Fassung |
| 4.5.1 | Notizen, Release-Pakete, mehrstufige Freigabe (V50-08 bis V50-10) | ein Paket erscheint ganz oder gar nicht |
| 4.5.2 | Listenansichten, Barrierefreiheits-Prüfer, Als Benutzer ansehen (V50-12 bis V50-14) | in der fremden Ansicht ist kein Schreiben möglich, jeder Aufruf steht im Protokoll |
| 4.6.0 | Rechte je Bereich und Feld, Zugriffsregeln (V50-02, V50-03) | gesperrter Inhalt erscheint weder in Suche, Feed, Sitemap noch API |
| 4.6.1 | Zeitversetzte Freigabe, Gutscheine, Testphasen (V50-21, V50-22) | nach Ablauf ist der Inhalt auf allen Wegen gesperrt |
| 4.6.2 | E-Rechnung (V50-23) | besteht die Prüfung nach EN 16931; Fristen ab 2027/2028 vorher prüfen, notfalls vorziehen |
| 4.7.0 | Formulare mit Fortsetzen, Berechnung, Zahlung; Umfragen (V50-35, V50-36) | der Betrag wird nur auf dem Server berechnet |
| 4.7.1 | Einwilligungsnachweis, Karte, Teilen, QR-Codes, PDF (V50-28, V50-49, V50-50) | keine Verbindung zu Kartendiensten vor der Einwilligung |
| 4.7.2 | iCal, Karriereseite, Einstellungen als Dateien, Rezepte (V50-47, V50-48, V50-60) | ein Rezept ergibt eine vollständige Website |
| 4.8.0 | Aktionsregister, Regeln, Webhooks (V50-05, V50-30, V50-31) | jede Aktion prüft ihr Recht, Regeln laufen nicht im Kreis |
| 4.8.1 | Newsletter-Serien, Rückläufer (V50-32, V50-33) | keine Mail an Abgemeldete |
| 4.8.2 | Statistik, Mastodon und Bluesky (V50-34, V50-51) | Statistik ohne Cookies und ohne Personenbezug |
| 4.9.0 | Filtersuche, Livesuche, Tabellenimporte (V50-42, V50-43, V50-45) | Suche bleibt bei 50.000 Inhalten im Zeitbudget |
| 4.9.1 | Seiten-Cache, automatische Updates, Umzug (V50-06, V50-57, V50-58) | kein Token und kein Inhalt Angemeldeter im Cache; ein fehlgeschlagenes Update stellt sich selbst zurück |
| 4.9.2 | Multisite, MCP-Server (V50-01, V50-62), beide ab Werk aus | keine Daten einer Website in der anderen; eine einzelne Website verhält sich wie vorher |

Verschiebungen innerhalb einer Linie sind möglich, die Abhängigkeiten bleiben. Der Seiten-Cache (V50-06) kann früher kommen, wenn die
Messung zu V44-08 zeigt, dass er mehr bringt als die übrigen Maßnahmen. Automatische Updates setzen signierte Pakete voraus (D50-03).

## Was 4.4 schon vorbereitet

Diese Festlegungen kosten jetzt wenig und ersparen später einen Umbau:

| Vorbereitung | In | Für |
|---|---|---|
| Neue Tabellen mit Adressen erhalten `site_id` (Standard 1), auch in den eindeutigen Schlüsseln | W3 | V50-01 |
| Eine gemeinsame Prüfung „darf diese Person diesen Inhalt sehen?“ für Website, Suche, Feed, Sitemap, Vorschau und API | W4, W5 | V50-03 |
| Rechte über eine Funktion mit Typ, Datensatz und Feld prüfen, nicht mit verstreuten Rollenabfragen | W5 | V50-02 |
| Endpunkte mit Name, Eingabeschema und Recht registrieren; daraus entsteht OpenAPI und später das Aktionsregister | W5 | V50-05, V50-62 |
| Cache-Regeln je Antwort an einer Stelle; Token und Einwilligung liegen nicht fest im HTML | E2 | V50-06 |
| Vorschau rendert über denselben Weg wie die Website und nimmt auch andere Inhaltsformate an | W4 | Baukasten |
| Lesen nur noch über das Übersetzungsmodell; ab 4.5 warnt das Protokoll bei direktem Zugriff auf `*_en` | W3 | Wegfall der Altspalten in 5.0.0 |
