# Broken Link Checker

Kurzbeschreibung: findet defekte Links in allen Inhalten und ändert sie an einer Stelle (seit 4.4.0).

> **Route:** `/admin/seo-broken-links` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_seo_suite` | **Core-Modul:** `seo`

## Was geprüft wird

| Quelle | Umfang |
|---|---|
| Beiträge, Seiten, Einträge eigener Inhaltstypen | alle Sprachfassungen, auch Entwürfe; eigene Felder mit Adressen, eigenen Dateien oder HTML |
| Vorlagen, Tabellen, Hub-Sites, Menüs | bei Tabellen Spalten vom Typ Link und Bild sowie HTML in Zellen; bei Menüs auch die Adressen je Sprache |
| Glossar, Downloads, Startseite, Weiterleitungen | Texte, externe Links, Ziele aktiver Regeln |

Inhalte im Papierkorb zählen nicht. Adressen von Videos und fremden Bildern sind keine Links.

Der stündliche Cron-Lauf arbeitet in kleinen Schritten und beginnt einmal am Tag von vorn. Beim Speichern wird ein Inhalt sofort neu erfasst.
*Jetzt prüfen* startet einen Durchgang von Hand und macht dort weiter, wo der letzte aufgehört hat.

## Eigene Adressen

Sie werden in Routen, Datenbank und Dateisystem nachgeschlagen, ohne Abruf der Website. Maßstab ist ein Besucher ohne Anmeldung:

- defekt: Inhalt fehlt, ist Entwurf, geplant, wartet auf Freigabe oder liegt im Papierkorb; Sprachfassung fehlt; Datei fehlt in `uploads/`; Kategorie oder Schlagwort ohne veröffentlichten Beitrag;
- in Ordnung: private Inhalte (führen zur Anmeldung) und Adressen mit aktiver Weiterleitung;
- in Ordnung ohne nähere Prüfung: Adressen von Plugins, Community, Kontobereich, Autorenseiten und Formularen, sobald es die Route gibt.

Plugins ohne eigene Route melden ihre Ziele mit dem Filter `cms_link_is_reachable` ([HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)).

## Fremde Adressen

Ab Werk aus. Eingeschaltet ruft der Server die verlinkten Adressen ab und überträgt dabei seine IP-Adresse:

- höchstens 40 Abrufe je Stunde, drei Sekunden Abstand je Server, nach einer Antwort 429 einen Tag Pause für diesen Server;
- zuerst `HEAD`, bei einer Ablehnung `GET` mit wenigen Bytes, höchstens fünf Weiterleitungen; jeder Sprung läuft durch den Schutz vor internen Zielen;
- defekt erst nach drei Fehlschlägen in mindestens 24 Stunden, bis dahin „Auffällig“;
- 401, 402, 403, 407, 423, 429, 451 und 999 heißen „Nicht prüfbar“, weil sie nichts über den Link sagen;
- „Umgezogen“: Das Ziel antwortet nur noch mit einer dauerhaften Weiterleitung (301, 308).

Erreichbare Adressen kommen nach sieben Tagen wieder dran, auffällige nach zwölf Stunden, defekte täglich, nicht prüfbare nach zwei Wochen.

## Aktionen

| Aktion | Wirkung |
|---|---|
| Ändern | zeigt alle Fundstellen. Nach Eingabe der neuen Adresse folgt eine Vorschau, erst danach wird ersetzt |
| Ersetzen | in Beiträgen, Seiten, Einträgen und Vorlagen, in allen Sprachfassungen; jeder Inhalt bekommt eine Revision. Ein Anker (`#teil`) bleibt erhalten. Arbeitsfassungen ziehen mit (4.5.0), auch wenn nur sie den Link enthalten; die Vorschau zeigt sie als eigene Zeile |
| Weiterleitung anlegen | 301 vom defekten eigenen Pfad auf die neue Adresse |
| Prüfen | prüft das Ziel sofort |
| Ignorieren | meldet das Ziel nicht mehr; unter *Ignoriert* rückgängig zu machen |

Tabellen, Hub-Sites, Menüs, Glossar und eigene Felder ändert man im jeweiligen Editor; die Vorschau verlinkt ihn.
Die Ignorierliste des früheren Berichts wird beim ersten Durchgang übernommen.

## Interne Links

Der nächtliche Bestand der Links speist auch die Seite [Interne Links](INTERNAL-LINKS.md).

## Technik

| Bereich | Datei |
|---|---|
| Ablauf und Befunde | `CMS/core/Services/Links/LinkCheckService.php` |
| Quellen, Suche, Adressen | `LinkSources.php`, `LinkWalker.php`, `LinkTarget.php` |
| Prüfung eigener und fremder Ziele | `InternalLinkResolver.php`, `ExternalLinkProbe.php` |
| Ersetzen | `LinkReplacer.php` |
| Cron und Speicher-Hooks | `CMS/core/Services/FeatureHooks/LinkCheckHooks.php` |
| Tabellen | `link_targets`, `link_usages` ([DATABASE-SCHEMA.md](../../core/DATABASE-SCHEMA.md)) |
| Einstellungen | `seo_technical_broken_link_scan` (täglich prüfen, Standard an), `seo_link_check_external` (Standard aus) |
