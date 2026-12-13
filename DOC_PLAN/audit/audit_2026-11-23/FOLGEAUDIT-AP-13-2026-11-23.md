# AP-13 – Fehlende Funktionen, Verweise, Konsistenz (Version 4.2.13)

**Stand 24.11.2026.** Geprüft wurde `main` nach `12701b8` (Version 4.2.0, Schema v27), statisch durch Quelltextlesung, Skriptsuchen und Funktionsaufrufe
ohne Datenbank und ohne Browser. Maßstab: [Audit-Katalog, AP-13](../AUDIT-KATALOG-4.2.0.md#ap-13-fehlende-funktionen-verweise-konsistenz). Der Bericht betrifft nur AP-13; er ist keine Freigabe des
gesamten Bereichs. Es wurden keine Browser, Konten oder Produktivsysteme verwendet. Fundstellen sind relativ zur Repository-Wurzel.

**Ergebnis:** Kein Befund in Code und Sprachdateien. Beim Prüfen von 13.7 fehlten meine eigenen neuen Einträge in Inventaren und Konfigurationsdoku (AP-06); sie sind nachgetragen.

**Nachtrag 07.12.2026:** Verwaiste Hook-Listener geprüft: Jeder in der Hook-Referenz genannte Hook hat einen Auslöser. Tote Registrierungen gab es nur im Plugin `cms-importer` (fünf `admin_ajax_*`-Listener, die der Kern nie auslöst); sie sind entfernt (TMP-AP13-1, INFO). Außerdem 13.1, 13.3 und 13.6 per Skriptabgleich: Menü, Router und Rechte stimmen überein, alle Formularaktionen haben eine Auswertung. Eine gespeicherte, aber nie angezeigte Einstellung (Ursache des letzten Cron-Fehlschlags) steht jetzt auf der Cron-Statusseite (TMP-AP13-2, LOW).

**Nachtrag 08.12.2026:** 13.3 für Einstellungen mit modul-eigenem Speicherweg abgeschlossen: 15 Module mit eigener Tabelle, JSON-Datei oder eigenen Zeilen in `settings` (rund 330 Schlüssel) per Skript und Lesen abgeglichen. Ein Befund (TMP-AP13-3, LOW, umgesetzt): Die Performance-Seite zeigte WebP und EXIF-Entfernung aus einem veralteten Spiegel und schrieb ihn beim nächsten Speichern in die Medien-Einstellungen zurück. Zwei tote Optionen sind entfernt (TMP-AP13-4, INFO): `allow_export_excel` der Site-Tabellen (es gibt keinen Excel-Export) und `layout.show_category_bar` in `theme.json`. Fünf Kontaktangaben des Standard-Themes und weitere Optionen ohne Oberfläche stehen als INFO-2 bis INFO-4 (nicht entfernt, Leser oder Schreiber außerhalb des Repositorys möglich).

**Nachtrag 13.12.2026:** 13.5 um tote Dateien des Standard-Themes ergänzt (Hinweis INFO-10 aus AP-15). `CMS/themes/cms-default/includes/theme-{auth,data,runtime,utility}-helpers.php` (843 Zeilen) wurden nirgends eingebunden: `functions.php` bindet nichts ein, `ThemeManager` und `ThemeRouter` laden nur Vorlagen, und 14 der Funktionen stehen ungeschützt auch in `functions.php`, ein gemeinsames Laden endete also im Fatal. Die Dateien sind entfernt (TMP-AP13-5, INFO); sechs nur dort definierte Funktionen hatten keinen Aufrufer. `DOC/theme/COMPONENTS.md` nachgezogen.

## Prüfpunktmatrix

| ID | Status | Nachweis | Fehlender Nachweis / Folgeschritt |
|---|---|---|---|
| 13.1 Routen, Menüs | ja (Nachtrag 07.12.2026) | Alle 125 Einträge des Kern-Menüs (`CoreCatalog::rows()`) führen auf eine Seite, die `AdminRouter::renderAdminPage()` findet (`admin/<seite>.php` oder `admin/modules/<seite>/page.php`); die vier Einstellungs-Reiter (`?tab=feeds`, `security`, `sso`, `admin-menu`) lädt `admin/settings.php:27–37`. Jede Seite unter `admin/*.php` prüft Rechte selbst oder über den eingebundenen Seiten-Runner (`access_checker`, `*_can_access`), zusätzlich lässt der Router nur Admins und die vier delegierten Seiten zu (`AdminRouter.php:84`, `DelegatedAdminAccess::PAGES`). | – |
| 13.2 Hooks | ja (Nachtrag 07.12.2026) | 139 Hook-Namen als Zeichenkette im Code; alle bis auf 8 stehen in `DOC/core/HOOKS-REFERENCE.md`. Die 8: fünf `admin_ajax_cms_importer_*` (Plugin `cms-importer`, inzwischen entfernt, TMP-AP13-1), die dynamischen Präfixe `cms_init_<Modus>` (`Bootstrap.php:1030`) und `cms_localized_<Typ>_payload` (`ContentLocalizationService.php:324`) sowie `phinit_head_meta_data` (der Kern registriert einen Listener für diesen Filter des externen Themes, `SEOService.php:373`). Gegenrichtung per Skript: 59 registrierte Hook-Namen gegen alle Auslöser (`doAction`, `doActionIsolated`, `applyFilters`, Konstanten wie `Events::POST_DELETED`, `AbstractContentTrashProvider::deletedHook()`, `OffsiteBackupService::fire()`, `RolesModule::announceRole()`): ohne Auslöser im Repository nur die fünf Importer-Listener und `phinit_head_meta_data`. Alle 216 Namen der Referenz kommen im Code vor; die fünf ohne wörtliche Zeichenkette sind dynamisch gebildet (`cms_init_api/cli/web`, `cms_localized_page_payload`) oder ein Seitenschlüssel (`plugin_newsletter`). | – |
| 13.3 Einstellungen | ja (Nachtrag 07.12.2026, 08.12.2026) | Abgleich der `SettingsService`-Schreib- und Lesestellen mit festen Schlüsseln: zwei Schlüssel nur geschrieben. `header.logo_url` liest das Theme über `meridian_setting()` (kein Befund); `cron.last_error` las niemand (TMP-AP13-2, umgesetzt). **Nachtrag 08.12.2026:** Speicherwege außerhalb von `SettingsService` inventarisiert (Liste unter „Inventar 13.3“), je Schlüssel Schreiber, Leser und Oberfläche per Skript (Schlüssel aus den Standardlisten, Fundstellen getrennt nach Ansicht und Code) und Nachlesen. Befund TMP-AP13-3 (umgesetzt), tote Optionen TMP-AP13-4 (entfernt), Leser ohne Oberfläche INFO-2 bis INFO-4. Gegenrichtung: von 51 Optionsnamen, die über `get_option`/`OptionStore`/`meridian_option` mit festem Namen gelesen werden, haben alle bis auf `contact_email` (INFO-2) einen Schreiber. | – |
| 13.4 Sprachschlüssel | ja | `CMS/lang/de.yaml` und `en.yaml`: je 3 950 Schlüssel, keine nur auf einer Seite, keine abweichenden Platzhalter, keine leeren englischen Werte. | 1 106 Schlüssel ohne wörtlichen Verweis im Code (INFO-1). |
| 13.5 Verweise | ja (Stichprobe, Nachtrag 13.12.2026) | Nachtrag 13.12.2026: nie eingebundene Hilfsdateien des Standard-Themes entfernt (TMP-AP13-5); `theme-contract` prüft ungeschützt doppelt definierte Funktionen je Theme. Zuvor: Alle 1 963 `use CMS\…`-Anweisungen außerhalb von `vendor`, `assets`, `plugins`, `themes` zeigen auf vorhandene Dateien, bis auf 35: 34 gehören dem Bündel `CMS\Vendor\League\CommonMark` (zwei davon per `class_exists()` über den Autoloader geladen) und eine dem Mitglieder-Controller, der vor der `use`-Anweisung eingebunden wird (`member/dashboard.php`). | Verweise auf Funktionen und Methoden nicht geprüft. |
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

### TMP-AP13-3 · Performance-Seite zeigte WebP/EXIF aus veraltetem Spiegel und schrieb ihn zurück (LOW, umgesetzt)

- **Fundstelle:** `CMS/admin/modules/seo/PerformanceModule.php:584–630` (`getSettings`, neu `applyMediaUploadFlags`), Speichern `:1896–1906`; Wirkung nur über `config/media-settings.json` (`auto_webp`, `strip_exif`; `MediaService.php:101`, `UploadHandler`).
- **Ablauf:** *Performance → Medien* speichert `perf_webp_uploads`/`perf_strip_exif` als eigene Zeilen in `settings` und spiegelt sie in die Medien-Einstellungen. Gelesen wurde der Medienwert nur, solange der Spiegel noch nie gespeichert war. 1) Performance: WebP an, speichern. 2) *Medien → Einstellungen*: WebP aus. 3) Performance zeigt weiter „an“, Uploads erzeugen kein WebP. 4) Wer auf der Performance-Seite z. B. nur Lazy Loading ändert und speichert, schaltet WebP (und EXIF-Entfernung) in den Medien-Einstellungen still wieder ein bzw. aus.
- **Auswirkung:** Anzeige widerspricht der wirksamen Einstellung; eine bewusst ausgeschaltete EXIF-Entfernung oder WebP-Erzeugung kehrt unbemerkt zurück (oder umgekehrt: GPS-Daten bleiben in Uploads, obwohl die Medienseite „entfernen“ zeigte, bis zum nächsten Speichern dort).
- **Korrektur:** Die Performance-Seite liest beide Schalter immer aus den Medien-Einstellungen (`applyMediaUploadFlags`); die gespeicherten Spiegelzeilen gelten nur noch, wenn die Medien-Einstellungen nicht lesbar sind. Speichern unverändert.
- **Regression:** `TESTS/security/settings-storage.php` (Spiegel „an“, Medien „aus“ → Anzeige „aus“; `getSettings()` ohne Bedingung auf gespeicherte Spiegel). **Status:** umgesetzt. **Konfidenz:** hoch.

### TMP-AP13-4 · Tote Optionen ohne Leser (INFO, umgesetzt)

- **Fundstellen:** `allow_export_excel` in `CMS/admin/modules/tables/TablesModule.php` (Standardliste, zweimal fest auf `false` gesetzt) und `CMS/core/Services/SiteTable/SiteTableTemplateRegistry.php` (Standardliste); `layout.show_category_bar` in `CMS/themes/cms-default/theme.json`.
- **Ist-Stand:** `allow_export_excel` wurde in jede Tabelle als `false` geschrieben, nie gelesen und hatte keine Oberfläche; der Export kennt nur `csv` und `json` (`SiteTableTableRenderer.php:169`). Die Doku versprach `/site-table/export/<id>/excel`. `layout.show_category_bar` stand nur in `theme.json`: kein Leser, nicht im Customizer (`admin/customizer/config.php`); die Leiste steuert `navigation.header_bar_mode` (`header.php:31`).
- **Korrektur:** beide Optionen entfernt, `DOC/admin/pages-posts/TABLES.md` korrigiert. Gespeicherte Werte bleiben in `settings_json` bzw. `theme_customizations` liegen und stören nicht. Das Plugin `cms-importer` setzt `allow_export_excel` beim Tabellen-Import weiter (`class-xml-parser.php:1234`, ohne Wirkung); die Zeile entfällt mit der nächsten Plugin-Version.
- **Regression:** `TESTS/security/settings-storage.php` (kein `allow_export_excel` in Kern und Renderer, Doku ohne Excel-Export; jede Customizer-Option in `theme.json` hat einen Leser im Theme). **Status:** umgesetzt. **Konfidenz:** hoch.

Keine im Code. Die Doku-Lücke (Inventare, Konfigurationskonstante) ist geschlossen.

### TMP-AP13-5 · Nie eingebundene Hilfsdateien im Standard-Theme (INFO, umgesetzt)

- **Fundstelle:** `CMS/themes/cms-default/includes/theme-auth-helpers.php`, `theme-data-helpers.php`, `theme-runtime-helpers.php`, `theme-utility-helpers.php` (Stand d8fc6e06).
- **Ablauf:** Kein `include`/`require` im Repository verweist auf die Dateien; nur ein Kommentar in `TESTS/security/settings-storage.php` nahm sie von einer Prüfung aus. 14 Funktionen (`theme_is_logged_in()`, `meridian_get_categories()`, `meridian_setting()` u. a.) stehen ohne `function_exists()`-Schutz auch in `functions.php`.
- **Auswirkung:** Toter Code im ausgelieferten Theme; wer die Dateien einbindet, erhält „Cannot redeclare“. `DOC/theme/COMPONENTS.md` nannte sechs Funktionen, die es nur dort gab.
- **Korrektur:** Dateien und Ordner entfernt (wie `includes/theme-class.php` mit Theme 1.0.5); Dokumentation und die Ausnahme in `settings-storage.php` angepasst. Theme-Version unverändert, weil sich kein Verhalten ändert.
- **Regression:** `TESTS/theme-contract/run.php`: je Theme darf eine Funktion ohne `function_exists()`-Schutz nur in einer Datei stehen. Mit den Dateien 15 Verstöße.
- **Status:** umgesetzt. **Konfidenz:** hoch.

## Hinweise ohne Änderung

- **INFO-1:** 1 106 von 3 950 Sprachschlüsseln kommen als Zeichenkette nirgends im Code vor, vor allem Gruppen `feeds.` (313), `community.` (167), `forms.` (94), `cms_events.` (88), `cms_experts.` (80), `newsletter.` (80). Viele werden zur Laufzeit zusammengesetzt (`'feeds.' . $name`) oder gehören zu Plugins, die nicht im Paket liegen. Bereinigung nur nach Laufzeit-Protokoll der aufgerufenen Schlüssel.

- **INFO-2 (08.12.2026, Kontaktangaben ohne Schreiber):** Die Kontaktseite des Standard-Themes liest `contact_address`, `contact_phone`, `contact_email_display`, `contact_hours` und `contact_email` als Zeilen der Tabelle `settings` (`themes/cms-default/contact.php:39, 48`); `contact_email` lesen auch `Forms/FormMailer.php:53` (Empfängerkette) und `Community/Service/NotificationDispatcher.php:178` (Sperrhinweis). Im Repository schreibt keine Stelle diese Optionen, und keine Oberfläche bietet sie an. `theme.json` führt sie im Abschnitt `contact` als Customizer-Optionen, die aber in `theme_customizations` landen würden und die Theme-Oberfläche (`admin/customizer/config.php`) nicht anzeigt. Folge: Der Kontaktblock bleibt leer, die Empfängerkette überspringt die Stufe. Die Kommentare sprechen von einer „Theme-Option“; vermutlich schreibt das externe Theme (siehe 13.2, `phinit_head_meta_data`) die Zeilen. Nicht entfernt. Prüfvorgehen: im externen Theme nach `contact_email` suchen; für das Standard-Theme entweder einen Customizer-Abschnitt „Kontakt“ mit Rückfall auf die `settings`-Zeilen ergänzen oder die Felder aus `theme.json` streichen.
- **INFO-3 (08.12.2026, Leser ohne Oberfläche):** `enable_structured_data` der Knowledgebase (`Knowledgebase/Http/PublicController.php:259`, Standard an, in `kb_settings` nie geschrieben); `footer.show_footer_menu_area` (`themes/cms-default/footer.php:16`) und `newsletter.widget_title`/`widget_desc`/`widget_btn_text` (`partials/newsletter.php:16–18`) stehen nur in `theme.json`, nicht in der Customizer-Oberfläche, und wirken daher immer mit ihrem Standard; `layout.show_sidebar` ist bewusst nur noch Rückfall für früher gespeicherte Werte (`functions.php:1897–1903`). `require_login_for_upload` der Medien ist absichtlich fest an (`MediaModule.php:1858`).
- **INFO-4 (08.12.2026, Hub-Sites):** `hub_links_json` und `hub_sections_json` je Hub-Site haben keine Oberfläche (das Formular sendet sie nicht, gespeichert wird `[]`, `HubSitesModule.php:249–254`) und keinen Leser in der Ausgabe (`SiteTableTemplateRegistry::resolveHubLinks()` nimmt die Links der Vorlage); nur `HubTemplateProfileManager.php:716` setzt sie beim Vorlagenwechsel zurück. `hub_show_author_box` hat eine Oberfläche (`admin/views/hub/edit.php:364`), aber keinen Leser im Repository; der Hinweistext verweist auf den Beitragsbereich des externen Themes. Nicht entfernt, weil ein externes Theme die Werte lesen kann.

### Inventar 13.3: Einstellungen außerhalb von `SettingsService` (Nachtrag 08.12.2026)

Abgleich je Schlüssel: Schreiber (Speichern im Modul), Leser (Ausgabe oder Dienst), Oberfläche (Formularfeld). Module, die über `SettingsService` speichern (Downloads, Feeds, Community, Rechnungen, Barrierefreiheitserklärung, Formulare), waren bereits im ersten Nachtrag enthalten.

| Modul | Speicherweg | Schlüssel | Ergebnis |
|---|---|---|---|
| Newsletter (`Newsletter/NewsletterSettings.php:21`) | Tabelle `newsletter_settings` | 27 | vollständig (Leser über `get`/`flag`/`int`/`localized`, `views/newsletter/page.php:26`) |
| Knowledgebase (`Knowledgebase/Support/Defaults.php:16`, `EntryRepository::saveSettings`) | Tabelle `kb_settings` | 47 | `enable_structured_data` ohne Oberfläche (INFO-3) |
| Standard-Theme (`themes/cms-default/theme.json:63`, Oberfläche `admin/customizer/config.php`) | Tabelle `theme_customizations` (`ThemeCustomizer`) | 81 in 11 Abschnitten | `layout.show_category_bar` tot (TMP-AP13-4); sieben nur in `theme.json` (INFO-3); Abschnitt `contact` ohne Wirkung (INFO-2) |
| Medien (`MediaService.php:101`, `MediaModule::saveSettings`) | Datei `config/media-settings.json` | 31 | vollständig; Formularnamen weichen ab (`sanitize_filename` → `sanitize_filenames`, `thumbnail_*` → `thumb_*`), Zuordnung in `MediaModule.php:1808–1851` |
| Site-Tabellen (`TablesModule.php:45`) | Spalte `site_tables.settings_json` | 17 | `allow_export_excel` tot (TMP-AP13-4) |
| Site-Tabellen-Darstellung (`SiteTable/SiteTableDisplaySettings.php:12`) | Zeile `site_table_display_settings` | 8 | vollständig |
| Hub-Sites (`HubSitesModule.php:37`) | Spalte `site_tables.settings_json` | 38 | drei ohne Leser bzw. Oberfläche (INFO-4) |
| Inhaltsverzeichnis (`TocModule.php:30`, `TableOfContents.php`) | Zeile `toc_settings` (JSON) | 29 | vollständig |
| Performance (`PerformanceModule.php:36`) | eigene Zeilen `perf_*` | 13 | Spiegel der Medien-Schalter veraltet (TMP-AP13-3) |
| SEO-Suite (`SeoSuiteModule.php:26–93`) | eigene Zeilen `seo_*` | 53 | vollständig (Leser über `SeoSettingsStore`/`SeoHeadRenderer`, Verifizierungsfelder per Schleife) |
| Monitoring (`SystemInfoModule.php:68`) | eigene Zeilen `monitor_*` | 12 | vollständig |
| Warnmails (`SecurityAlertService.php:31`) | eigene Zeilen | 8 | vollständig |
| Core Web Vitals (`CoreWebVitalsService.php:24`) | eigene Zeilen | 4 | vollständig |
| Marketplace-Endpunkte (`MarketplaceEndpoints.php:36`) | eigene Zeilen | 7 | vollständig |
| Anmeldeseiten (`CmsAuthPageService.php:65`) | eigene Zeilen | 5 | vollständig |
| Kontaktangaben (`themes/cms-default/contact.php:39, 48`) | Zeilen `contact_*` (nur gelesen) | 5 | kein Schreiber, keine Oberfläche (INFO-2) |

Nicht als Einstellung gezählt: Löschfristen der Community (`CommunityRetention::DEFAULTS`, nur per Filter), interne Zustände wie `sitemap_scheduled_check_at` und `wp_compat_role_registry` (Schreiber vorhanden).

## Testlauf und Übergabe

Skriptsuchen (Hooks, Sprachdateien mit PyYAML, `use`-Auflösung); Gesamtlauf aller Suiten grün. Nachtrag 08.12.2026: Skriptabgleich der Einstellungsschlüssel, `TESTS/security/settings-storage.php` (ohne die Korrekturen rot), `php TESTS/run-all.php` grün (66 Suiten, PHP 8.3).

Nachtrag 13.12.2026: `php TESTS/theme-contract/run.php` und `php TESTS/security/run.php` grün, `php TESTS/run-all.php`: 69 Suiten; der Lauf fand drei Quelltext-Wächter (doppelter Suchtext einer Mutante und das Wort `OFFSET` in einem Kommentar von `PostRepository.php`), danach `community-mutants`, `community-repositories` und `community-settings` einzeln grün.

**Offen:** keine Prüfpunkte; Rest aus 13.3 (Nachtrag 08.12.2026): Kontaktangaben des Standard-Themes ohne Schreiber (INFO-2) und Optionen ohne Oberfläche (INFO-3, INFO-4) brauchen eine Produktentscheidung; `allow_export_excel` entfällt im Plugin `cms-importer` mit dessen nächster Version.
