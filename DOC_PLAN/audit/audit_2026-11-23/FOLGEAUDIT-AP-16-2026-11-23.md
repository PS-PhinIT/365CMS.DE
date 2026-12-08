# AP-16 – Drittbibliotheken und Lieferkette (Version 4.2.16)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe
ohne Datenbank. Maßstab: [Audit-Katalog, AP-16](../AUDIT-KATALOG-4.2.0.md#ap-16-drittbibliotheken-und-lieferkette). Der Bericht betrifft nur AP-16; er ist keine Freigabe des
gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Kein Befund in den gelesenen Teilen (Workflow, externe Aufrufe der Bundles). Inventar, Abgleich mit Upstream und Parser-Bibliotheken sind nicht geprüft.

**Nachtrag 06.12.2026:** Trivy meldete neue Lücken in zwei mitgelieferten Bibliotheken, `composer audit` eine weitere. Alle drei wurden aktualisiert (Abschnitt „Abweichungen“). Davon trifft die Mailer-Lücke das CMS direkt: Mit „TLS“ im Mail-Setup ließ sich die Verschlüsselung aushebeln.

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 16.1 Inventar | ja (Teil) | Trivy (CI) und `composer audit --locked` über `.github/deps/`: nach dem Nachtrag ohne bekannte Lücke. SunEditor wird in der Suite `security` gegen die dokumentierte SHA-256 geprüft (`DOC/assets/suneditor/README.md`). | Herkunft, Lizenz und Prüfsumme der übrigen Bibliotheken. |
| 16.2 Bundles | offen | Nicht geprüft. | Abgleich gegen Upstream. |
| 16.3 Browser-Bibliotheken | ja (Stichprobe) | Skriptsuche über `CMS/assets/` (JS, CSS): keine festen Aufrufe externer Hosts; die einzigen Treffer sind URL-Muster der Editor.js-Einbettung (`editorjs/embed.umd.js`) und Sprachtexte von SunEditor. | Verhalten unter Trusted Types im Browser. |
| 16.4 Parser | ja | XML: WordPress-Import, Feeds und OPML lösen keine externen Entitäten auf (kein `LIBXML_NOENT`/`LIBXML_DTDLOAD`, `LIBXML_NONET`); Entity-Vervielfachung bricht libxml 2.9.14 ab, mit präparierten Dateien nachgestellt; OPML lehnt `DOCTYPE` ab. YAML: nur mitgelieferte Sprachdateien über `Yaml::parseFile()` ohne Objekt-Flags (`TranslationService.php:213`). Markdown (Community): `html_input = escape`, `allow_unsafe_links = false`, Verschachtelungs- und Begrenzerlimits (`ContentRenderer.php:124–127`). PDF (Dompdf 3.1.6): kein Fernzugriff, kein PHP, kein JavaScript, `chroot` auf das CMS-Verzeichnis (`PdfService.php:183–188`). Archive siehe AP-03 und AP-06. Neue Schutzprüfung `xml-parsers` (Mutante mit `LIBXML_NOENT` in Feed und Import fällt auf). | – |
| 16.5 Workflow | ja (Teil) | `.github/workflows/security.yml`: `permissions: contents: read`, alle vier Actions auf Commit-SHA gepinnt, kein `pull_request_target`, keine Secrets, keine Einbindung von Anfrage-Text in `run:`; Trivy bricht bei HIGH/CRITICAL ohne Korrektur ab (`exit-code: '1'`, `ignore-unfixed: true`), LOW/MEDIUM nur als Bericht. | Abgleich Manifest ↔ Bundle ↔ Doku über SunEditor hinaus. |

## Abweichungen

Nachtrag 06.12.2026, gefunden über Trivy (CI, rote Prüfung) und `composer audit --locked`:

| ID | Bibliothek | Meldung | Bewertung für das CMS | Korrektur |
|---|---|---|---|---|
| AP16-1 | `symfony/mailer` 8.1.7 | CVE-2026-133751 („require_tls“ lässt sich durch einen Angreifer in der Leitung umgehen), CVE-2026-133755 (eingeschobene Server-Antworten); bei Trivy noch nicht gelistet | **MEDIUM.** `MailService::createTransport()` setzt bei Verschlüsselung „tls“ `setRequireTls(true)`. Lehnt ein Angreifer zwischen Webserver und SMTP-Server `EHLO` ab, wich der Transport auf `HELO` aus und verband sich ohne TLS; SMTP-Passwort und Mails liefen dann im Klartext. Daten, die er hinter die STARTTLS-Antwort schob, wurden nicht verworfen. Beides mit einem Schein-SMTP-Server nachgestellt. Voraussetzung ist eine Position im Netz zwischen den beiden Servern. | 8.1.12 (drei Dateien unter `Transport/Smtp/`) |
| AP16-2 | `symfony/serializer` 8.1.11 | CVE-2026-133761 (HIGH, Denial of Service über tief verschachtelte CSV-Köpfe), CVE-2026-133752 (MEDIUM) | **LOW.** Nur transitiv über die AI-Plattform genutzt, kein CSV-Import fremder Daten über den Serializer. | 8.1.12 (zehn Dateien) |
| AP16-3 | DOMPurify 3.4.17 | CVE-2026-144292 (HIGH, behoben in 3.5.0), CVE-2026-140391 (MEDIUM, `SAFE_FOR_TEMPLATES`, behoben in 3.4.18) | Herstellerangabe hoch; ob die Konfiguration in `js/cms-csp-runtime.js` betroffen war, wurde nicht einzeln nachgestellt (`SAFE_FOR_TEMPLATES` nutzt sie nicht). Vorsorglich aktualisiert. | 3.5.0 |

Vorgehen nach `DOC/assets/README.md`: Upstream-Pakete von Packagist und npm geladen, Unterschiede zwischen alter und neuer Version auf die im Repository liegenden Dateien übertragen (die Bundles waren bis auf weggelassene Ordner und die projekteigenen `README.md`/`CHANGELOG.md` des Mailers deckungsgleich mit Upstream), DOMPurify als `dist/purify.min.js` ohne Sourcemap-Zeile. Manifeste und Lockfiles in `.github/deps/` sowie die Versionsangaben in `DOC/assets/README.md`, `DOC/assets/ASSET.md` und `DOC/assets/mailer/README.md` nachgezogen.

## Hinweise ohne Änderung

- **INFO-1:** Der Semgrep-Schritt nutzt `returntocorp/semgrep-action` (gepinnt). Die Action wurde vom Anbieter umbenannt und gilt als veraltet; der Wechsel auf den Container-Aufruf ist eine spätere Wartungsaufgabe.
- **INFO-2:** Das Vollpaket enthält einen Test einer Fremdbibliothek (siehe AP-09, INFO-2).
- **INFO-3:** Dompdf darf Dateien im ganzen CMS-Verzeichnis öffnen (`setChroot(ABSPATH)`), gebraucht werden nur `uploads/` und `assets/`. Ein Inhalt kann so etwa `config/app.php` als Bild angeben; Dompdf liest die Datei, sie erscheint aber nicht im PDF (kein gültiges Bild). Engere `chroot`-Liste als spätere Härtung.

## Testlauf und Übergabe

Skriptsuchen, keine Ausführung des Workflows. Gesamtlauf aller Suiten grün.

Nachtrag 06.12.2026:

- Neue Prüfung in der Suite `security` (`smtp-tls`): Ein Schein-SMTP-Server als eigener PHP-Prozess lehnt `EHLO` ab bzw. schiebt Daten hinter die STARTTLS-Antwort; der Transport wird wie in `MailService` gebaut. Mit den alten Mailer-Dateien (8.1.7) rot (Verbindung ohne TLS aufgebaut; Handshake-Fehler statt Erkennung der eingeschobenen Daten), mit 8.1.12 grün.
- DOMPurify 3.5.0 im Browser (Playwright, PHP-Entwicklungsserver, MariaDB 10.11): Startseite, Dashboard sowie Beitrags- und Seiten-Editor laden die Version 3.5.0 als Trusted-Types-Policy; Handler, `<script>` und `javascript:` werden entfernt, Tabellenfragmente bleiben erhalten, Editor.js startet. Die Konsolenmeldungen entsprechen dem Lauf mit 3.4.17.
- `composer audit --locked` in `.github/deps/`: keine Meldung.

**Offen:** 16.2, Herkunft und Prüfsummen der übrigen Bundles.
