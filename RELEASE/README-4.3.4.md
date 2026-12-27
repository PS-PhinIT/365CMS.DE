# 365CMS – Release-Pakete 4.3.4

Stand 27.12.2026, Datenbankschema `v28`, PHP ab 8.4.1. Die Pakete sind nicht signiert; geprüft wird die SHA-256-Prüfsumme.

## Update von 4.3.3

1. `php cli.php check` als Benutzer des Webservers ausführen.
2. Wartungsmodus einschalten (`php cli.php maintenance:on`).
3. Dateien durch das Update-Paket ersetzen oder unter *Admin → Updates* installieren. Beim Ersetzen von Hand den Ordner `vendor/` löschen.
4. `php cli.php schema:update --backup`, dann `php cli.php check`.
5. Wartungsmodus ausschalten.

## Vorher prüfen

- Eigene Plugins oder Themes, die `vendor/dompdf/autoload.php` oder Klassen der entfernten Pakete (zum Beispiel `Symfony\AI\Platform`) direkt verwenden, müssen angepasst werden.
- Eigene nginx-Konfigurationen sperren `update-recover.php` wie `cli.php`.

Restpunkte aus dem Audit von 4.2.0, Aktualisierung und Bereinigung der mitgelieferten Bibliotheken; alle liegen jetzt unter `CMS/assets/`. Schema unverändert v28.

## Hinzugefügt
- `CMS/update-recover.php` (nur Konsole): setzt einen abgebrochenen Core-Tausch mit `--status`, `--rollback` oder `--forward` fort. Der Tausch führt dafür ein Journal; solange es liegt, antworten Web, Cron und Konsole mit 503 bzw. Exit 75.
- Sicherheits-Audit: Prüfung „Gespeicherte Geheimnisse und Schlüsselring“.
- Konstante `CMS_PAYMENT_WEBHOOK_SLOTS` (Standard 4) begrenzt gleichzeitige Mollie-Webhooks.

## Geändert
- PHP-Bibliotheken: `symfony/mailer`, `mime`, `translation`, `yaml` 8.2.2; `symfony/event-dispatcher` 8.2.1; `symfony/clock` 8.2.0; `symfony/contracts` 3.8.1; `symfony/polyfill-mbstring` 1.44.1; `nesbot/carbon` 3.17.0; `league/commonmark` 2.11.5 mit `nette/utils` 4.1.7; `masterminds/html5` 2.13.0 (Dompdf); `directorytree/ldaprecord` 4.1.4; `firebase/php-jwt` 7.3.1; `melbahja/seo` 3.1.0; `poliander/cron` 3.4.0; `teamtnt/tntsearch` 5.4.0; `ezyang/htmlpurifier` 4.19.1; `egulias/email-validator` 4.0.5. Lokale Anpassungen bleiben erhalten.
- JavaScript/CSS: Tabler 1.8.6, Tabler Icons 3.62.0 (Schrift jetzt in Teildateien je Kategorie), DOMPurify 3.5.2, Editor.js `header` 2.8.9, `paragraph` 2.11.10, `table` 2.4.6.
- Community: `ContentRenderer::VERSION` 2 wegen des neuen CommonMark-Bündels.
- Bibliotheksdokumentation und Drittanbieter-Hinweise auf die neuen Stände gebracht.
- Webhooks: Empfänger ohne Fehlschläge werden zuerst bedient, das Zeitbudget des Laufs wird eingehalten, 30 Tage offene Zustellungen werden aufgegeben.
- Zahlungen: Mollie wird im Webhook mit 8 s abgefragt; bei Störung oder ohne freien Platz antwortet der Webhook mit 503.
- Löschfristen: `retention:run` kennt alle Regeln der Seite Löschfristen.
- Theme `cms-default`: Datum, Zahlen und Bedientexte folgen der Sprache der Seite.
- KI: keine Robots-Vorschläge mehr; übersetzter Titel und Kurzfassung sind reiner Text.
- *Diagnose → Assets* zeigt nur noch eine Tabelle der mitgelieferten Bibliotheken (ohne Schriften, CSS und JS des CMS) und der eigenen Editor.js-Module: Zweck, Verwendung, Version, Upstream-Stand, Lizenz, Pfad, Größe, PHP-Ladeprüfung und Links, mit Suche, Kategoriefilter und Badges für eigene und angepasste Einträge.

## Entfernt
- Ungenutzte Pakete: `symfony/ai-platform` und die nur dafür mitgelieferten `symfony/serializer`, `property-info`, `property-access`, `type-info`, `uid`, `string`, `polyfill-uuid`, `polyfill-intl-grapheme`, `oskarstark/enum-helper`, die drei `phpdocumentor`-Pakete, `phpstan/phpdoc-parser`, `webmozart/assert` und `doctrine/deprecations`. Plugins, die diese Klassen nutzen, müssen sie selbst mitbringen.
- Verzeichnis `CMS/vendor/`: Dompdf und seine vier Abhängigkeiten liegen unter `CMS/assets/` und laden über den zentralen Autoloader; `vendor/dompdf/autoload.php` gibt es nicht mehr.
- Dateien unter `CMS/assets/`, die nichts lädt (unter anderem `css/main.css`, `css/admin-sidebar.css` und mehrere Logo-Varianten).
- Der ungenutzte Weg für den Plugin-ZIP-Upload (`PluginManager::installPlugin()` lehnt jeden Aufruf ab).

## Behoben
- Nach einem Schlüsselwechsel oder einer Wiederherstellung werden gespeicherte Geheimnisse, auch die der Webhooks, auf den aktuellen Schlüssel gebracht.
- Abgebrochene Plugin- und Theme-Updates hinterlassen keine Reste mehr, fehlende Ordner werden zurückgeschoben.
- Standard-Admin und Installer: keine Zugangsdatei ohne angelegtes Konto, gleichzeitige Aufrufe legen kein zweites Konto an.
- Tabellen reparieren und optimieren läuft nur unter der Sperre `schema`.
- CSV-Importe: Zeichensätze, Dubletten und wiederholter Import; Weiterleitungen mit Umlauten.
- Feeds: RSS 1.0, fehlerhafte Feeds, internationale Adressen, keine Dubletten ohne `guid`.
- Medien: keine leeren WebP-Dateien ab 16384 px; leere Dateien werden mit `Content-Length: 0` ausgeliefert.
- Community: Löschungen durch die Moderation stehen im Moderationsprotokoll; Rollen- und SSO-Hooks sind gegen werfende Plugins abgesichert.
- Editor: Enter in der Bildunterschrift eines Embeds legt einen Absatz an.
- Barrierefreiheit: Reiter der Rechtstexte, Textabstände im Mitgliederbereich und im Admin.

## Sicherheit
- `symfony/mime` und `mailer`: unter anderem SMTP-Kommando-Einschleusung über nackte Zeilenumbrüche (CVE-2026-149610), Versand an eine andere Domain (CVE-2026-149607) und mehrere Dienstblockaden.
- `league/commonmark`: Dienstblockaden durch präpariertes Markdown (u. a. CVE-2026-149507, CVE-2026-147646).
- `masterminds/html5`: Attribute mit Seitenvorschub-Zeichen konnten beim Parsen gefährlich werden; quadratische Laufzeit.
- `nesbot/carbon`: quadratische Laufzeit beim Parsen langer Datums- und Dauerangaben.
- Fehlertexte von Gegenstellen werden vor dem Speichern maskiert.
- Editor: eingefügtes Fremd-HTML wird in einem inerten Dokument ausgewertet.
- Entpacken von Archiven lehnt doppelte Einträge und Kollisionen ab.
