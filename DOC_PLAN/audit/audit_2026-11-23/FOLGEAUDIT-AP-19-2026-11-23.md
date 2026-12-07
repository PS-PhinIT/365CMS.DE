# AP-19 – KI-Funktionen (Version 4.2.19)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe
ohne Datenbank. Maßstab: [Audit-Katalog, AP-19](../AUDIT-KATALOG-4.2.0.md#ap-19-ki-funktionen). Der Bericht betrifft nur AP-19; er ist keine Freigabe des
gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Kein Befund in den gelesenen Teilen (Anbieter-Aufrufe). Prompt-Injection, Quoten und Richtlinie sind nicht geprüft.

**Nachtrag 07.12.2026:** 19.2 bis 19.4 geprüft, 19.3 zusätzlich mit parallelen Prozessen gegen MariaDB 10.11. Ein Befund (TMP-AP19-1, LOW, umgesetzt): gleichzeitige KI-Anfragen brachen mit Deadlock ab, statt reserviert oder mit der Limit-Meldung abgelehnt zu werden. Prompt-Injection und Richtlinie ohne Befund. AP-19 ist damit vollständig.

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 19.1 Schlüssel, Ziele, Limits | ja (Stichprobe) | Anbieter-Aufrufe laufen über `CMS\Http\Client` mit Zeitlimit (mindestens 5 s, Standard 25 s; `CMS/core/Services/AI/AiProviderFactory.php:44–75`). Standard-Endpunkte sind fest (`AiSettingsService.php:726–820`); nur der Ollama-Eintrag erlaubt standardmäßig `127.0.0.1` und `localhost` als interne Hosts (`:786`). Die Liste `allowed_internal_hosts` ist je Anbieter in den Einstellungen änderbar (`:490`, `:1152`), also eine Administrator-Entscheidung. Zum Schlüssel siehe AP-07.4. | Antwortgröße je Anbieter, Ablage der Schlüssel der KI-Anbieter. |
| 19.2 Prompt-Injection | ja (Nachtrag 07.12.2026) | Alle drei Prompts erklären Fremdinhalte ausdrücklich zu Daten, nicht zu Anweisungen (`AbstractPromptingAiProvider.php:69–71`, `SeoMetadataGenerationPipeline.php:71`, `ContentDraftGenerationPipeline.php:85`) und verlangen eine feste JSON-Form. Ausgaben werden bereinigt: Übersetzung durch den Editor.js-Sanitizer (`AiService.php:500–515`), SEO-Felder und Entwurf ohne Tags, auch ohne erst beim Dekodieren entstehende (`SeoMetadataGenerationPipeline.php:290–308`, `ContentDraftGenerationPipeline.php:201–215`), mit Längengrenzen. Keine automatische Schreibaktion: Übersetzung, SEO-Daten und Entwurf kommen als Vorschlag zurück und werden erst durch die Redaktion gespeichert (`AiService.php:228`; die KI-Module schreiben nur das Audit-Log). | – |
| 19.3 Quoten | ja (Nachtrag 07.12.2026) | Reservierung vor jedem Anbieteraufruf in einer Transaktion mit fester Sperrfolge (`AiQuotaService.php`, `reserveRows`), Anbieterzähler je Aufruf inklusive Wiederholung und Rückfall (`QuotaAwareAiProvider.php:49, 61`). Laufzeitprüfung: 8 Prozesse × 10 Anfragen gegen ein Tageslimit von 40 ergeben genau 40 Reservierungen und 40 Ablehnungen mit Limit-Meldung, die Zähler stimmen exakt; 8 Benutzer gleichzeitig auf derselben Anbieterzeile: 80 von 80 reserviert. Vorher siehe TMP-AP19-1. | – |
| 19.4 Richtlinie | ja (Nachtrag 07.12.2026) | Externe Datenweitergabe ist ein eigener Schalter, standardmäßig aus (`AiSettingsService.php:837`), in der Oberfläche benannt (`admin/views/system/ai-services.php:743`) und vor jedem Aufruf durchgesetzt (`AiProviderPolicyService.php:39`). Audit-Einträge der KI-Funktionen enthalten Zähler und Prüfsummen, keine Inhalte (`AiService.php:176–196`). KI-Schlüssel verschlüsselt gespeichert und in Logs, Diagnose und Sicherung nicht im Klartext (Laufzeitprüfung in AP-07.4). Nutzungszähler gehören zur Auskunft (AP-17). | – |

## Abweichungen

### TMP-AP19-1 · Gleichzeitige KI-Anfragen brechen mit Deadlock ab (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Services/AI/AiQuotaService.php`, Reservierung der Zählerzeilen.
- **Ablauf:** Jede Reservierung legte die Zählerzeile mit `INSERT IGNORE` an und las sie danach mit `SELECT … FOR UPDATE`. Ist die Zeile schon da, nimmt `INSERT IGNORE` in InnoDB eine geteilte Sperre; zwei Transaktionen mit geteilter Sperre auf derselben Zeile warten beim Hochstufen aufeinander, die Datenbank bricht eine davon ab. Die Anbieterzeile teilen sich alle Benutzer.
- **Wirkung:** Gemessen auf MariaDB 10.11: 8 Benutzer gleichzeitig, je 10 Anfragen, nur 18 bis 25 von 80 reserviert, der Rest scheiterte mit `SQLSTATE[40001]` (Deadlock). Die Zähler blieben richtig (nichts doppelt gezählt), aber die Anfragen schlugen fehl, obwohl das Kontingent frei war.
- **Umsetzung:** Zeile mit `INSERT … ON DUPLICATE KEY UPDATE id = id` anlegen; das sperrt eine vorhandene Zeile gleich exklusiv. Zusätzlich wird eine Reservierung nach einem Deadlock bis zu zweimal kurz wiederholt. `reserve()` nutzt jetzt denselben Reservierungsweg wie die beiden anderen Einstiege, statt eine Kopie der Schleife zu führen.
- **Nachweis:** Gleiche Messung danach: 80 von 80 reserviert; mit Limit 40 genau 40 angenommen und 40 mit Limit-Meldung abgelehnt; auch ohne Wiederholung kein Deadlock. Vertragsprüfung der KI-Suite schlägt an, wenn das alte Muster zurückkehrt.

## Hinweise ohne Änderung

- **INFO-1:** `allowed_internal_hosts` ist für jeden Anbieter einstellbar, nicht nur für Ollama. Ein Administrator kann so interne Ziele für KI-Aufrufe freigeben (z. B. ein internes Gateway); das ist beabsichtigt, aber in der Oberfläche nicht als Risiko erklärt.

## Testlauf und Übergabe

Quelltextlesung. Gesamtlauf aller Suiten grün (darunter die fünf `ai-*`-Suiten).

**Offen:** nichts aus AP-19. Ein Test mit echtem KI-Anbieter (Antwort mit eingeschleusten Anweisungen) bleibt der Abnahme mit Anbieter-Attrappe vorbehalten.
