# E-Rechnung: Muster und Prüfstand

Geprüft wird das XML aus `CMS\Services\Payments\EInvoice\CiiBuilder`. PDF/A-3 und der Anhang im PDF haben eine eigene Gruppe (`TESTS/einvoice-pdf`).

| Datei | Inhalt |
|---|---|
| `run.php` | normaler Testlauf: Muster Byte für Byte, CII-Schema, Regeln des CMS; ohne Java, Internet und Datenbank |
| `cases.php` | alle Lagen als Snapshot und die Gegenproben, nur erfundene Daten |
| `muster.php` | schreibt `fixtures/` neu |
| `abnahme.php` | prüft `fixtures/` mit dem KoSIT-Prüfer und den amtlichen Regeln |
| `fixtures/zugferd`, `fixtures/xrechnung` | gültige Muster |
| `fixtures/ungueltig` | Gegenproben, jede muss an einer bestimmten Regel scheitern |
| `schema/d16b` | CII-Schema D16B |
| `kosit/` | Szenarien und Bericht für den KoSIT-Prüfer |
| `werkzeuge.json` | Prüfwerkzeuge mit Bezug und SHA-256 |

## Ändert sich ein Muster

1. `php TESTS/einvoice/muster.php`
2. `php TESTS/einvoice/abnahme.php <Werkzeugordner> --mustang`
3. Unterschiede in `fixtures/` ansehen und erst dann übernehmen.

Ohne Schritt 2 belegen die Muster nur, dass sich nichts geändert hat.

## Prüfwerkzeuge

Sie gehören nicht ins Projekt. `abnahme.php` sucht sie im übergebenen Ordner und bricht bei falscher Prüfsumme ab. Nötig ist Java, geprüft mit Version 21.
Alle Dateien stammen aus Maven Central (`https://repo1.maven.org/maven2/`), die genauen Adressen stehen in `werkzeuge.json`.

| Datei | Zweck | Lizenz | SHA-256 |
|---|---|---|---|
| `validator-1.6.3-standalone.jar` | KoSIT-Prüfer | Apache-2.0 | `799e64befca97d4080e03608c80b85dd5a5ecc5f4ae4f35d1116ec2855b9a7c9` |
| `phive-rules-en16931-5.1.4.jar` | CEN-Regeln 1.3.16 und 1.3.17 | Paket Apache-2.0, Regeln EUPL-1.2 | `1c11721e2318ccbeac914573afc4c66f25ee038761ba25ba28e9b3f3d79b68c6` |
| `phive-rules-xrechnung-5.1.4.jar` | XRechnung 3.0.2, Schematron 2.6.0 | Apache-2.0 | `714938b8bc23271ff5c83e4a780edb79c1da94099fe98a02d81a687289c1ed93` |
| `phive-rules-zugferd-5.1.4.jar` | ZUGFeRD 2.6: Regeln und Schema des Profils EN 16931 | Paket Apache-2.0, Regeln von FeRD und FNFE-MPE | `38f7cb83a80577ef1a0565e7f88383c4a2154cf12acde9c3360d7fa0a0d93df3` |
| `ph-cii-d16b-10.1.0.jar` | Quelle des Schemas unter `schema/` | Apache-2.0, Schema UN/CEFACT | `96de61ced70a5ceb1bcc97dc54f5bb102c3527d7bc27abd1e6a507ed6ade64d5` |
| `Mustang-CLI-2.27.0.jar` | zweite Meinung, nur mit `--mustang` | Apache-2.0 | `b1e6b4acc5ff0ea9458d3c57f21291f2614560a10e9ac9bb47df826b5b7641b0` |

## Stand der Abnahme

Lauf am 02.01.2027: KoSIT-Prüfer 1.6.3 mit Java 21, CEN-Regeln 1.3.16 und 1.3.17, XRechnung-Regeln 2.6.0, ZUGFeRD-Regeln 2.6, Mustang 2.27.0.

- Alle 64 Muster bestehen ohne Fehler, XRechnung auch ohne Warnung.
- 408 weitere Rechnungen mit Beträgen zwischen 1,00 und 1.000,00 Euro bestehen, darunter die mit der größten Rundungsabweichung.
- Alle 25 Gegenproben scheitern an der erwarteten Regel.
- **Eine Warnung ist hingenommen:** ZUGFeRD 2.6 bemängelt das leere Element `ApplicableHeaderTradeDelivery` (PEPPOL-EN16931-R008, Stufe Warnung). Das CII-Schema
  verlangt das Element auch ohne Inhalt, und bei einem Leistungszeitraum gibt es kein Lieferdatum. Die Regeln der XRechnung nehmen es aus.
- **USt-IdNr. aus Griechenland:** Die CEN-Regeln 1.3.17 und Mustang 2.27.0 lehnen den Vorsatz `EL` ab (BR-CO-09), obwohl der Text der Regel ihn erlaubt. Mit 1.3.16, dem Stand
  der XRechnung-Prüfkonfiguration, und den ZUGFeRD-Regeln 2.6 besteht die Rechnung. Das CMS gibt deshalb weiter `EL` aus. Ein Muster dazu gibt es nicht.
- Mustang nimmt alle 64 Muster an. Es rechnet die Steuer nach und meldet bei 10 Mustern mit gerundetem Bruttopreis einen Cent Unterschied als Warnung.

Grenzen:

- Die **Prüfkonfiguration der KoSIT** (`validator-configuration-xrechnung`) gibt es nur auf GitHub, sie lief hier nicht. Benutzt wurden derselbe Prüfer und dieselben
  Regelstände, aber eigene Szenarien (`kosit/scenarios.xml`). Die Regeln stammen aus den phive-Paketen und sind dort aus den amtlichen Schematron-Quellen übersetzt.
- Die Toleranz der CEN-Regeln für den Steuerbetrag (BR-CO-17, BR-S-09) beträgt einen Euro. `EInvoiceRules` ist strenger und lässt zwei Cent zu.
- BR-AE-02 begnügt sich bei Reverse Charge mit der Steuernummer des Absenders. Das CMS verlangt dessen USt-IdNr.
- Kein Prüfer beurteilt die steuerliche Einordnung.

## Lizenz des Schemas

Die Dateien unter `schema/d16b` sind unverändert aus `ph-cii-d16b-10.1.0.jar` übernommen. Copyright (C) UN/CEFACT (2016). All Rights Reserved. Der Hinweis in jeder Datei
erlaubt das Kopieren und Weitergeben, solange er erhalten bleibt und die Dateien nicht verändert werden. `abnahme.php` vergleicht sie mit dem Paket.
