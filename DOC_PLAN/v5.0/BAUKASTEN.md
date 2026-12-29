# 365CMS 5.0: visueller Seiten-Baukasten

> **Stand:** 2026-12-29 | **Ziel:** 5.0.0 bis 5.x | **Status:** vorgemerkt, Umsetzung nach 4.9 | **Arbeitsname:** Layout Studio (DBK-01)

Ein Baukasten, mit dem sich Seiten, Vorlagen und Popups direkt in der Ansicht gestalten lassen. Maßstab ist der
Funktionsumfang des WordPress-Plugins Elementor samt der Pro-Funktionen. Übernommen werden Funktionen, nicht Code, Texte, Symbole,
Vorlagen, Oberflächendesign oder Marke; die Umsetzung entsteht eigenständig für 365CMS.

## Funktionsumfang

| ID | Bereich | Umfang | Grundlage in 365CMS |
|---|---|---|---|
| BK-01 | Editor | Bearbeiten in der Seite, Ziehen und Ablegen, Strukturbaum, Rückgängig, Kopieren von Element und Stil, Tastatur, Rechtsklickmenü, Autosave, Fassungen | Live-Vorschau (4.4 W4), Revisionen |
| BK-02 | Aufbau | Bereiche mit Flexbox und Raster, Verschachtelung, freie Breiten, Abstände, Überlagerung | – |
| BK-03 | Responsive | Werte je Gerät, eigene Umbruchpunkte, Ausblenden je Gerät | – |
| BK-04 | Gestaltungssystem | globale Farben, Schriften, Variablen und wiederverwendbare Klassen, Zustände wie Hover | Theme-Customizer, Font-Manager |
| BK-05 | Grundelemente | Überschrift, Text, Bild, Video, Schaltfläche, Symbol, Trenner, Abstand, Liste, Reiter, Akkordeon, Zähler, Fortschritt, Sterne, Hinweis, Karte, HTML | Blöcke des Block Editors, Video (V44-14) |
| BK-06 | Erweiterte Elemente | Galerie, Karussell, Bildvergleich, Preistabelle, Preisliste, Countdown, Flip-Karte, Animierte Überschrift, Zitat, Kundenstimmen, Teilen-Leiste, Inhaltsverzeichnis, Suche, Anmeldung, Menü, Mega-Menü, Brotkrumen | Tabellen (V44-12), Menüs, TOC |
| BK-07 | Dynamische Inhalte | Werte aus Beitrag, Seite, eigenem Typ und eigenen Feldern; Schleifen-Raster und -Karussell mit Filter und Seiten | Custom Fields und Inhaltstypen (4.4 W1/W2, V44-09) |
| BK-08 | Theme-Baukasten | Kopf, Fuß, Einzelansicht, Archiv, Suche, 404; Regeln, wo eine Vorlage gilt | `ThemeManager`, Vorlagen eigener Typen |
| BK-09 | Popups | Modal, Leiste, Vollbild, Einschub; Auslöser und Häufigkeit | Cookie-Manager hat Vorrang |
| BK-10 | Formulare | Einbetten und Gestalten, mehrere Schritte, bedingte Felder, Aktionen nach dem Absenden | Formularmodul (V44-10), Webhooks |
| BK-11 | Bewegung | Einblenden, Hover, Scroll-Effekte, haftende Elemente; achtet auf `prefers-reduced-motion` | – |
| BK-12 | Vorlagen | Bibliothek für Seiten, Abschnitte und Bausteine, global verknüpfte Bausteine mit Abweichung je Einsatz, Export und Import, fertige Websites als Paket | Blockvorlagen, Content Exchange, Marketplace |
| BK-13 | Rechte | Rollen dürfen alles, nur Inhalte oder nichts ändern; eigenes CSS nur mit eigenem Recht | Rollen und Rechte |
| BK-14 | KI | Texte, Übersetzung und Abschnitte vorschlagen | KI-Dienste, V44-11 |
| BK-15 | Shop-Elemente | nur, falls 365CMS ein Shop-Modul bekommt | nicht vorhanden |
| BK-16 | Schnittstelle für Plugins | eigene Elemente mit Schema, Renderer und Bedienfeldern | Block-Registry |

Betriebsangebote des Anbieters (Hosting, Mailversand, Seitenverwaltung als Dienst) gehören nicht dazu. Der genaue Abgleich
Element für Element erfolgt vor dem Start am dann aktuellen Stand; Elementor hat 2026 seinen Editor neu aufgebaut
(einfaches HTML je Element, Klassen, Variablen, Komponenten), das ist auch hier die passende Richtung.

## Leitplanken

- Gespeichert wird geprüftes, versioniertes JSON, nie freies PHP, JavaScript oder Ereignis-Attribute.
- Ausgabe auf dem Server als schlankes HTML ohne unnötige Hüllen; CSS je Seite als Datei oder mit Nonce, vereinbar mit CSP,
  Trusted Types und kritischem CSS (V44-08).
- Beiträge und Seiten im Block Editor bleiben unverändert. Der Baukasten ist eine Wahl je Seite, der Wechsel zeigt vorher, was
  verloren ginge.
- Lebenszyklus wie bei jedem Inhalt: Freigabe, Papierkorb, Suche, Sprachen, Austausch, Medienindex.
- Oberfläche per Tastatur bedienbar, Ausgabe barrierefrei.

## Stufen

| Stufe | Inhalt | Gate |
|---|---|---|
| 5.0.0 | BK-01 bis BK-05, BK-13, BK-16 | eine Startseite entsteht ohne Code; Vorschau und Website stimmen überein; keine CSP-Verstöße |
| 5.1.0 | BK-07, BK-08 | Kopf, Fuß, Archiv und Einzelansicht eines eigenen Typs kommen aus dem Baukasten |
| 5.2.0 | BK-06, BK-10, BK-11 | alle Elemente bestehen Tastatur- und Screenreader-Prüfung |
| 5.3.0 | BK-09, BK-12, BK-14 | eine Website lässt sich als Paket exportieren und woanders einspielen |

Aus 4.5 bis 4.9 stehen dann bereit und werden genutzt statt neu gebaut: Arbeitsfassung (V50-04) und Befehlspalette (V50-11) für den
Editor, Zugriffsregeln (V50-03) für die Sichtbarkeit je Element, Filtersuche (V50-42) für Schleifen, Formulare und Umfragen
(V50-35, V50-36), Karte (V50-49) und Teilen-Leiste (V50-50) als Elemente, Einstellungen als Dateien (V50-60) für fertige Websites.
Nummern: [FUNKTIONEN.md](FUNKTIONEN.md).

## Entscheidungen

| ID | Frage | Empfehlung |
|---|---|---|
| DBK-01 | Name | „Layout Studio“ als Arbeitsname; vor Veröffentlichung Markenrecherche |
| DBK-02 | Datenformat | eigenes JSON-Baumformat, nicht Editor.js; Blöcke lassen sich als Element einbetten |
| DBK-03 | Import von Elementor-Vorlagen | nicht in 5.0; Struktur und Lizenz der Vorlagen wären gesondert zu klären |
| DBK-04 | Geltungsbereich zuerst | Seiten und eigene Inhaltstypen, Beiträge später |
| DBK-05 | Technik der Oberfläche | ES-Module ohne Framework wie im übrigen Admin; Prototyp entscheidet |
| DBK-06 | Themes | `cms-default` zuerst, andere Themes über einen dokumentierten Vertrag |

## Quellen

Abgerufen am 29.12.2026: [Free und Pro im Vergleich](https://elementor.com/help/elementor-pro-vs-free/),
[Popup Builder](https://elementor.com/features/popup-builder/), [Theme Builder](https://elementor.com/old/features/theme-builder-ed/),
[Editor 4.0](https://elementor.com/blog/editor-40-atomic-forms-pro-interactions/),
[Editor 4.2 für Entwickler](https://developers.elementor.com/elementor-editor-4-2-developers-update/). Ausgewertet wurden
Suchzusammenfassungen dieser Seiten, dazu Fachwissen; die Elementliste ist daher nicht abschließend.
