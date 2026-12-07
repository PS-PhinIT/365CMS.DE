# AP-13 – Fehlende Funktionen, Verweise, Konsistenz (Version 4.2.13)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe
ohne Datenbank und ohne Browser. Maßstab: [Audit-Katalog, AP-13](../AUDIT-KATALOG-4.2.0.md#ap-13-fehlende-funktionen-verweise-konsistenz). Der Bericht betrifft nur AP-13; er ist keine Freigabe des
gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Kein Befund in Code und Sprachdateien. Beim Prüfen von 13.7 fehlten meine eigenen neuen Einträge in Inventaren und Konfigurationsdoku (AP-06); sie sind nachgetragen.

**Nachtrag 07.12.2026:** Verwaiste Hook-Listener geprüft: Jeder in der Hook-Referenz genannte Hook hat einen Auslöser. Tote Registrierungen gab es nur im Plugin `cms-importer` (fünf `admin_ajax_*`-Listener, die der Kern nie auslöst); sie sind entfernt (TMP-AP13-1, INFO). Außerdem 13.1, 13.3 und 13.6 per Skriptabgleich: Menü, Router und Rechte stimmen überein, alle Formularaktionen haben eine Auswertung. Eine gespeicherte, aber nie angezeigte Einstellung (Ursache des letzten Cron-Fehlschlags) steht jetzt auf der Cron-Statusseite (TMP-AP13-2, LOW).

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 13.1 Routen, Menüs | ja (Nachtrag 07.12.2026) | Alle 125 Einträge des Kern-Menüs (`CoreCatalog::rows()`) führen auf eine Seite, die `AdminRouter::renderAdminPage()` findet (`admin/<seite>.php` oder `admin/modules/<seite>/page.php`); die vier Einstellungs-Reiter (`?tab=feeds`, `security`, `sso`, `admin-menu`) lädt `admin/settings.php:27–37`. Jede Seite unter `admin/*.php` prüft Rechte selbst oder über den eingebundenen Seiten-Runner (`access_checker`, `*_can_access`), zusätzlich lässt der Router nur Admins und die vier delegierten Seiten zu (`AdminRouter.php:84`, `DelegatedAdminAccess::PAGES`). | – |
| 13.2 Hooks | ja (Nachtrag 07.12.2026) | 139 Hook-Namen als Zeichenkette im Code; alle bis auf 8 stehen in `DOC/core/HOOKS-REFERENCE.md`. Die 8: fünf `admin_ajax_cms_importer_*` (Plugin `cms-importer`, inzwischen entfernt, TMP-AP13-1), die dynamischen Präfixe `cms_init_<Modus>` (`Bootstrap.php:1030`) und `cms_localized_<Typ>_payload` (`ContentLocalizationService.php:324`) sowie `phinit_head_meta_data` (der Kern registriert einen Listener für diesen Filter des externen Themes, `SEOService.php:373`). Gegenrichtung per Skript: 59 registrierte Hook-Namen gegen alle Auslöser (`doAction`, `doActionIsolated`, `applyFilters`, Konstanten wie `Events::POST_DELETED`, `AbstractContentTrashProvider::deletedHook()`, `OffsiteBackupService::fire()`, `RolesModule::announceRole()`): ohne Auslöser im Repository nur die fünf Importer-Listener und `phinit_head_meta_data`. Alle 216 Namen der Referenz kommen im Code vor; die fünf ohne wörtliche Zeichenkette sind dynamisch gebildet (`cms_init_api/cli/web`, `cms_localized_page_payload`) oder ein Seitenschlüssel (`plugin_newsletter`). | – |
| 13.3 Einstellungen | ja (Teil, Nachtrag 07.12.2026) | Abgleich der `SettingsService`-Schreib- und Lesestellen mit festen Schlüsseln: zwei Schlüssel nur geschrieben. `header.logo_url` liest das Theme über `meridian_setting()` (kein Befund); `cron.last_error` las niemand (TMP-AP13-2, umgesetzt). | Einstellungen, die Module über eigene Speicherwege (`settings`-Tabelle mit Feldlisten) führen, sind nicht vollständig abgeglichen. |
| 13.4 Sprachschlüssel | ja | `CMS/lang/de.yaml` und `en.yaml`: je 3 950 Schlüssel, keine nur auf einer Seite, keine abweichenden Platzhalter, keine leeren englischen Werte. | 1 106 Schlüssel ohne wörtlichen Verweis im Code (INFO-1). |
| 13.5 Verweise | ja (Stichprobe) | Alle 1 963 `use CMS\…`-Anweisungen außerhalb von `vendor`, `assets`, `plugins`, `themes` zeigen auf vorhandene Dateien, bis auf 35: 34 gehören dem Bündel `CMS\Vendor\League\CommonMark` (zwei davon per `class_exists()` über den Autoloader geladen) und eine dem Mitglieder-Controller, der vor der `use`-Anweisung eingebunden wird (`member/dashboard.php`). | Verweise auf Funktionen und Methoden nicht geprüft. |
| 13.6 Formulare, Buttons | ja (Nachtrag 07.12.2026) | 370 Aktionswerte (`name="action"` u. ä.) in Admin-Ansichten, Einstellungs-Reitern und Mitgliederbereich: jeder hat eine Auswertung im Controller, Modul oder Skript. Statische Ziele von `for`, `data-bs-target`, `aria-controls`, `aria-labelledby` zeigen auf vorhandene IDs; die Treffer der Suche waren dynamisch erzeugte IDs oder eigene `data-*-for`-Attribute. | – |
| 13.7 Doku | ja (Teil) | Links in `DOC` wurden mit der Doku-Überarbeitung geprüft. Neu: `Media/ImagePixelLimit` in `DOC/FILELIST.md` und `DOC/CMSFILESTRUCTUR.md`, Konstante `CMS_MAX_IMAGE_PIXELS` in `DOC/INSTALLATION.md` nachgetragen. | Vollständigkeit der Inventare für die Dateien aus AP-17 (`UserDataEraser`) und die übrigen Berichte. |
| 13.8 Platzhalter | ja | Keine `TODO`, `FIXME`, `XXX`, `HACK` im ausgelieferten PHP und JS von Kern, Admin, Mitgliederbereich, Installer und Themes. | – |

## Abweichungen

### TMP-AP13-1 · Tote Hook-Registrierungen im Plugin `cms-importer` (INFO, umgesetzt)

- **Fundstelle:** `CMS/plugins/cms-importer/includes/class-admin.php:109–114` (bis 07.12.2026).
- **Ist-Stand:** Das Plugin meldete `handle_ajax_upload`, `handle_ajax_preview`, `handle_ajax_folder_import`, `handle_ajax_scan_folder` und `handle_download_report` an den Hooks `admin_ajax_cms_importer_*` an. Der Kern löst keine `admin_ajax_*`-Hooks aus (Skriptsuche, auch dynamisch). Erreicht werden die Methoden über `render_import_page()` (POST `cms_action`, GET `action=download_report`).
- **Auswirkung:** keine; toter Code, der eine zweite Einstiegsstelle vortäuscht.
- **Korrektur:** die fünf Registrierungen entfernt, Kommentar verweist auf die tatsächliche Verarbeitung. Verhalten unverändert. **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP13-2 · Ursache eines fehlgeschlagenen Cron-Laufs wird gespeichert, aber nie angezeigt (LOW, umgesetzt)

- **Fundstelle:** `CMS/core/Services/CronRunnerService.php:416–427` schreibt `cron.last_error`; `CMS/core/Services/AdminNoticeService.php:138–152` zeigt „Cron-Lauf fehlgeschlagen“ und verweist auf *Monitoring → Cron-Status*.
- **Ist-Stand:** Die Statusseite zeigte nur Zeitpunkt und Takt des letzten stündlichen Laufs. Die gespeicherte Ursache (fehlgeschlagene Schritte oder Ausnahmeklasse) stand nirgends; wer dem Hinweis folgte, fand keine Erklärung.
- **Korrektur:** `SystemInfoModule::getCronData()` übergibt bei Status `failed` Zeitpunkt, Aufgabe und Ursache; `admin/views/system/cron-status.php` zeigt sie unter „Letzter stündlicher Lauf“, escaped. Die Ursache enthält nie Meldungstexte (nur Schrittnamen oder Klassennamen), es wird also nichts Sensibles sichtbar.
- **Nachweis:** Ansicht mit Status `failed` und einer Ursache mit HTML-Zeichen gerendert: Block erscheint, Zeichen escaped; mit Status `ok` kein Block. **Status:** umgesetzt. **Konfidenz:** hoch.

Keine im Code. Die Doku-Lücke (Inventare, Konfigurationskonstante) ist geschlossen.

## Hinweise ohne Änderung

- **INFO-1:** 1 106 von 3 950 Sprachschlüsseln kommen als Zeichenkette nirgends im Code vor, vor allem Gruppen `feeds.` (313), `community.` (167), `forms.` (94), `cms_events.` (88), `cms_experts.` (80), `newsletter.` (80). Viele werden zur Laufzeit zusammengesetzt (`'feeds.' . $name`) oder gehören zu Plugins, die nicht im Paket liegen. Bereinigung nur nach Laufzeit-Protokoll der aufgerufenen Schlüssel.

## Testlauf und Übergabe

Skriptsuchen (Hooks, Sprachdateien mit PyYAML, `use`-Auflösung); Gesamtlauf aller Suiten grün.

**Offen:** 13.3 für Einstellungen mit modul-eigenem Speicherweg.
