# Broken Link Checker

Kurzbeschreibung: findet defekte Links in allen Inhalten und ändert sie an einer Stelle (seit 4.4.0).

> **Route:** `/admin/seo-broken-links` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_seo_suite` | **Core-Modul:** `seo`

## Was geprüft wird

| Quelle | Umfang |
|---|---|
| Beiträge, Seiten, Einträge eigener Inhaltstypen | alle Sprachfassungen, auch Entwürfe; eigene Felder mit Adressen, eigenen Dateien oder HTML |
| Block-Vorlagen, Glossar, Downloads | Texte und externe Links |
| Kategorien und Schlagwörter (4.5.1) | Beschreibungen je Sprache |
| Tabellen, Hub-Sites, Hub-Vorlagen, Menüs | bei Tabellen Spalten vom Typ Link und Bild sowie HTML in Zellen; bei Menüs auch die Adressen je Sprache; Hub-Vorlagen nur, wenn eine Hub-Site sie verwendet (4.5.1) |
| Startseite, Weiterleitungen | Bausteine, Ziele aktiver Regeln |
| Autorenprofile, Formulare, Theme (4.5.1) | öffentliche Profile mit den freigegebenen Feldern; Texte, Datenschutz-Adresse und Ziel aktiver Formulare; Einstellungen des aktiven Themes |

Inhalte im Papierkorb zählen nicht.

Nicht erfasst werden:

- Links, die ein Theme fest in seine Vorlagen schreibt oder ein Plugin zur Laufzeit ausgibt;
- Links, die nur in einer Arbeitsfassung stehen, bis zur Veröffentlichung;
- Adressen von Videos und fremden Bildern.

## Ablauf

Der stündliche Cron-Lauf arbeitet in kleinen Schritten und beginnt einmal am Tag von vorn.
*Jetzt prüfen* startet einen Durchgang von Hand und macht dort weiter, wo der letzte aufgehört hat.

Beim Speichern wird ein Inhalt sofort neu erfasst, seit 4.5.1 auch bei Tabellen, Menüs, Startseite, Weiterleitungen, Kategorien, Schlagwörtern,
Profilen, Formularen und Theme-Einstellungen. Erscheint, ändert oder verschwindet ein Inhalt, bewertet der nächste stündliche Lauf die Links dorthin neu.
Nach einem großen CSV-Import von Weiterleitungen übernimmt der tägliche Durchgang den Rest.

Der Abschnitt *Letzter Durchgang* zeigt Beginn, letzten vollständigen Durchgang, die geprüften Inhalte je Quelle und den letzten Fehler, während eines Durchgangs auch
den Fortschritt. Ein Hinweis erscheint, wenn

- die tägliche Prüfung ausgeschaltet ist;
- der Durchgang seit drei Stunden nicht weiterkommt oder seit zwei Tagen keiner fertig wurde. Dann läuft meist der Cron nicht;
- sich Inhalte nicht lesen ließen. Sie stehen mit Grund unter *Übersprungene Inhalte*, der übrige Bestand wird trotzdem geprüft;
- ein Plugin beim Nachschlagen seiner Adressen ausgefallen ist.

## Befunde

| Befund | Bedeutung |
|---|---|
| Defekt | Besucher erreichen das Ziel nicht |
| Umgezogen | Der Link führt nur über eine Weiterleitung ans Ziel. Bei eigenen Adressen ist er veraltet, vorgeschlagen wird die heutige Adresse |
| Abweichend (4.5.1) | Das eigene Ziel öffnet, die Adresse nennt aber eine falsche Sprache, einen falschen Archivpfad oder ein falsches Datum |
| Auffällig | Eine fremde Adresse ist ausgefallen, aber noch nicht oft genug für „Defekt“ |
| Nicht prüfbar | Das CMS kann es nicht entscheiden; der Grund steht dabei |
| Noch nicht geprüft | erfasst, aber noch ohne Ergebnis. Fremde Adressen bleiben hier, solange der Abruf ausgeschaltet ist |

Die Startansicht zeigt nur *Defekt*. Darunter steht, was die Zahl nicht enthält: ungeprüfte fremde Adressen, auffällige, nicht prüfbare und
ignorierte Ziele sowie offene Einträge im 404-Monitor.

Der frühere Bericht (vor 4.4.0) zählte auch den 404-Monitor mit. Seit 4.4.0 meldet diese Seite nur Links aus deinen eigenen Inhalten. Adressen, die Besucher
vergeblich aufgerufen haben, stehen im [404-Monitor](REDIRECTS.md#404-monitor-adminnot-found-monitor).

## Eigene Adressen

Sie werden in Routen, Datenbank und Dateisystem nachgeschlagen, ohne Abruf der Website. Maßstab ist ein Besucher ohne Anmeldung:

- defekt: Inhalt fehlt, ist Entwurf, geplant, wartet auf Freigabe oder liegt im Papierkorb; Sprachfassung fehlt; Datei fehlt in `uploads/`; Kategorie oder Schlagwort ohne veröffentlichten Beitrag;
- defekt: Adresse unvollständig geschrieben, zum Beispiel `www.example.com` ohne `https://` oder `htp://`;
- nicht prüfbar: Adresse ohne `/` am Anfang (`seite`, `./seite`, `../seite`). Sie führt je nach Seite woandershin;
- defekt: Seite eines ausgeschalteten Moduls (`/order`, `/cookie-einstellungen`);
- in Ordnung: private Inhalte (führen zur Anmeldung);
- immer in Ordnung: Themen und Beiträge im Forum, Detailseiten von Plugins, `/api`, Vorschau-Links und Newsletter-Ausgaben. Ob es den Inhalt dort gibt, beurteilt
  der Prüfer nicht; Plugins können es über den Filter unten melden.

Nicht erfasst werden Links in Forenbeiträgen und Links, die ein Theme erst bei der Ausgabe bildet, etwa ein Menüziel mit vorangestelltem Sprachkürzel.

Gibt es zu einem defekten Slug genau einen ähnlichen, steht er als Vorschlag dabei. *Ändern* übernimmt den Vorschlag in das Feld für die neue Adresse; von selbst
ändert der Prüfer nichts.

Plugins ohne eigene Route melden ihre Ziele mit dem Filter `cms_link_is_reachable` ([HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)).

## Fremde Adressen

Ab Werk aus. Eingeschaltet ruft der Server die verlinkten Adressen ab und überträgt dabei seine IP-Adresse:

- höchstens 40 Abrufe je Stunde, drei Sekunden Abstand je Server, nach einer Antwort 429 einen Tag Pause für diesen Server;
- zuerst `HEAD`, bei einer Ablehnung `GET` mit wenigen Bytes, höchstens fünf Weiterleitungen; jeder Sprung läuft durch den Schutz vor internen Zielen;
- defekt erst nach drei Fehlschlägen in mindestens 24 Stunden, bis dahin „Auffällig“;
- 401, 402, 403, 407, 423, 429, 451 und 999 heißen „Nicht prüfbar“, weil sie nichts über den Link sagen;
- umgezogen, wenn das Ziel nur noch mit einer dauerhaften Weiterleitung antwortet (301, 308).

Erreichbare Adressen kommen nach sieben Tagen wieder dran, auffällige nach zwölf Stunden, defekte täglich, nicht prüfbare nach zwei Wochen.

## Aktionen

| Aktion | Wirkung |
|---|---|
| Ändern | zeigt alle Fundstellen. Nach Eingabe der neuen Adresse folgt eine Vorschau, erst danach wird ersetzt |
| Ersetzen | in Beiträgen, Seiten, Einträgen und Vorlagen, in allen Sprachfassungen; jeder Inhalt bekommt eine Revision. Ein Anker (`#teil`) bleibt erhalten, bei eigenen Seiten auch die Abfrage (`?betreff=x`), wenn die neue Adresse keine eigene hat (4.5.1). Arbeitsfassungen ziehen mit (4.5.0), auch wenn nur sie den Link enthalten; die Vorschau zeigt sie als eigene Zeile |
| Weiterleitung anlegen | 301 vom defekten eigenen Pfad auf die neue Adresse |
| Prüfen | prüft das Ziel sofort |
| Ignorieren | meldet das Ziel nicht mehr; unter *Ignoriert* rückgängig zu machen |

Mehrere Ziele auf einmal (4.5.1): ankreuzen und über der Liste *Erneut prüfen*, *Ignorieren*, *Wieder melden* oder *Vorschlag übernehmen* wählen.

- *Vorschlag übernehmen* ersetzt nur Adressen mit genau einem Vorschlag. Vorher zeigt eine Zwischenseite alte und neue Adresse und die Zahl der Fundstellen.
- *Erneut prüfen* läuft höchstens 25 Sekunden und hält zwischen zwei Abrufen desselben fremden Servers die übliche Pause ein. Was übrig bleibt, nennt die Meldung.

Alles Weitere zur [Mehrfachauswahl](../BULK-ACTIONS.md).

Alle übrigen Quellen und eigene Felder ändert man im jeweiligen Editor; die Vorschau verlinkt ihn.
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
