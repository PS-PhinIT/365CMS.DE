# Barrierefreiheit prüfen

Kurzbeschreibung: Mögliche Barrieren in Inhalten finden, im Editor auf Knopfdruck und in einem Bericht über alles Veröffentlichte (seit 4.5.4).

**English summary:** A checking aid for content. The editor card checks the text as it is in the form, the report at `/admin/accessibility-report`
lists findings in published content. It blocks nothing, gives no score, loads nothing from other servers and does not prove legal compliance.

Das ist eine Prüfhilfe für Inhalte. Sie findet nur einen Teil möglicher Barrieren und ist kein Nachweis, dass deine Website gesetzliche
Vorgaben erfüllt. Farben, Menüs und Formulare des Themes prüft sie nicht. Die Erklärung zur Barrierefreiheit ist ein eigener Bereich:
[legal/ACCESSIBILITY.md](../legal/ACCESSIBILITY.md).

## Im Editor

Unter dem Editor von Beiträgen, Seiten und eigenen Einträgen steht die Karte *Barrierefreiheit*.

- *Text prüfen* prüft den Stand im Formular, auch ungespeichert oder als [Arbeitsfassung](POSTS.md#arbeitsfassung). Gespeichert wird nichts.
- Beiträge und Seiten prüft die Karte in der geöffneten Sprache, Einträge in Deutsch und Englisch. Im Deutschen zählen eigene Felder mit formatiertem Text mit.
- *Zur Stelle* springt zum Block oder zu den eigenen Feldern.
- *Ausblenden* geht, sobald der Fund gespeichert ist, bei einer Arbeitsfassung nach dem Veröffentlichen.

Ohne JavaScript öffnet sich das Ergebnis in einem neuen Fenster; der Text im Editor bleibt stehen.

## Der Bericht

*Barrierefreiheit prüfen* steht im Menü unter *Inhalte*, im Menüprofil *Strukturiert* unter *Berichte*. Der Bericht zeigt nur die veröffentlichte Fassung von
Beiträgen, Seiten, Einträgen, Vorlagen, Glossareinträgen und Downloads, je Sprache eine Zeile. Die meisten Fehler stehen oben.

- **Filter:** offene oder ausgeblendete Funde, nicht vollständig geprüfte Inhalte, Inhaltsart, Sprache, Gewicht, Regel, Titel.
- **Titel anklicken:** öffnet den Editor in der richtigen Sprache. Bei Beiträgen, Seiten und Einträgen prüft die Karte dort sofort.
- **Ausblenden:** Funde ankreuzen und einen Grund wählen: *Schmuckbild*, *Anders gelöst* oder *Fehlalarm*. Unter *Ausgeblendete Funde* stehen Grund, Zeit und Konto; dort lassen sie sich wieder anzeigen.
- Ein ausgeblendeter Fund bleibt ausgeblendet, wenn der Block umzieht. Mit einem anderen Bild oder Text an der Stelle ist er ein neuer Fund.
- Blöcke aus Plugins prüft das CMS nicht. Der Bericht nennt ihre Anzahl.

## Wann geprüft wird

Nach dem Speichern und einmal am Tag mit dem Cron, in Etappen. *Jetzt prüfen* startet einen Durchgang mit Fortschrittsanzeige. Ohne
JavaScript arbeitet jeder Klick bis zu 20 Sekunden, *Weiter prüfen* setzt fort. Es läuft immer nur ein Durchgang.

Die Einstellung *Inhalte selbsttätig prüfen* (`accessibility_check_enabled`, Vorgabe an) schaltet die Prüfung nach dem Speichern und den
täglichen Durchgang ab. *Jetzt prüfen* und die Karte im Editor gehen weiter.

## Rechte

| Aktion | Recht |
|---|---|
| Karte im Editor | Bearbeitungsrecht am Inhalt |
| Bericht ansehen, Funde ausblenden | Bearbeitungsrecht; es erscheinen nur Inhalte, die das Konto bearbeiten darf, auch ohne Adminrolle |
| Jetzt prüfen | Adminrolle |
| Einstellung | Adminrolle mit `manage_settings` |

Rollen, die nur Einträge eigener Inhaltstypen bearbeiten, haben keinen Menüpunkt. Sie öffnen den Bericht über die Karte im Editor.

## Technik

| Datei | Aufgabe |
|---|---|
| `CMS/admin/accessibility-report.php` | Bericht, `action`: `bulk`, `run`, `settings`, `step` (JSON für die Fortschrittsanzeige) |
| `CMS/admin/accessibility-check.php` | Endpunkt der Karte, nur POST; JSON mit `Accept: application/json`, sonst Ergebnisseite |
| `CMS/admin/modules/content/AccessibilityModule.php` | Daten, Aktionen, Rechte und Texte beider Seiten |
| `CMS/admin/views/partials/accessibility-card.php`, `CMS/assets/js/admin-accessibility.js` | Karte im Editor |
| `CMS/core/Services/Accessibility/` | Regeln, Prüfung, gespeicherte Ergebnisse ([SERVICES.md](../../core/SERVICES.md)) |

Plugins reagieren auf den Hook `cms_accessibility_checked` ([HOOKS-REFERENCE.md](../../core/HOOKS-REFERENCE.md)).
