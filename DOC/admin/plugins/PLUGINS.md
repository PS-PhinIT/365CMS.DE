# 365CMS Projektdokumentation | Admin: Plugin-Verwaltung

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Routen:** `/admin/plugins`, `/admin/plugin-assignment` | **Capability:** `manage_settings` | **CSRF-Aktionen:** `admin_plugins`, `admin_plugin_assignment`

## English (summary)

Installed plugins are managed at `/admin/plugins` (`CMS/admin/plugins.php` → `CMS/admin/modules/plugins/PluginsModule.php` → `CMS/admin/views/plugins/list.php`, runtime `CMS\PluginManager`). Plugins live in `CMS/plugins/<slug>/<slug>.php`; their metadata comes from the file header (`Plugin Name`, `Description`, `Version`, `Author`, `Requires`, `Requires Plugins`, `Requires CMS`) and an optional `update.json`. Active slugs are stored in `cms_settings.option_name = 'active_plugins'`. Actions: `activate`, `deactivate`, `delete`. The shipped plugin `cms-importer` (3.2.6) is protected against deletion. There is no ZIP upload for plugins; `PluginManager::installPlugin(array)` only remains as a stub that rejects every call (since 4.3.4). Plugins are installed through the marketplace or by copying them to `CMS/plugins/<slug>/`. Since 3.2.0 (365CMS 4.3.0) its WXR import runs in time-limited steps (default 20 s, filter `cms_importer_step_seconds`) with progress stored in `import_log`; the admin UI sends the next step automatically and the import log offers "Fortsetzen" for interrupted imports. Since 3.2.2 (365CMS 4.3.3) every imported post, page, table, redirect and comment is stored together with its tags, SEO metadata and import mapping in one database transaction, so an interrupted step leaves nothing half-created and "Fortsetzen" creates the item exactly once; an item whose mapping cannot be stored is rolled back and counted as an error. Since 365CMS 4.3.6 (audit AIHUB-01, -03 to -07) the importer creates and migrates its tables only when the stored schema version (option `cms_importer_db_version`) differs, not on every request; a WXR export with inline SVG in an early post is accepted although libmagic reports `image/svg+xml` (a real SVG with the extension `.xml` is still rejected); an import step takes its lock before it reads the file and later steps read the parsed entries from a cache under `uploads/import/.step-cache/` instead of parsing the file again; "Nur importierte Tabellen löschen" removes only tables created by the importer and keeps hub sites as well as tables created or copied in the CMS, without resetting the table ID counter; "Nur Beiträge" and "Nur Seiten" remove the same dependent rows as the full content reset; every cleanup runs in one transaction and is refused while an import step is running, import steps wait while a cleanup runs, and a cleanup that deleted something ends open imports that have already processed entries (they must be restarted instead of continuing with stale state).

Plugin admin pages live at `/admin/plugins/<plugin>/<page>`. They appear in the collapsed sidebar section **"Aktive Plugins"** (active plugins) at the end of the sidebar, in every profile ([ADMIN-MENU.md](../ADMIN-MENU.md#4-plugin-menüs-im-abschnitt-aktive-plugins)). Only a custom layout can place them elsewhere.

The plugin registration (`cms_admin_menu`, `add_menu_page()`, `add_submenu_page()`) is unchanged.

Since 4.0.0, *Einstellungen › Plugins › Plugin-Zuweisung* (`/admin/plugin-assignment`) decides per site in which admin a plugin's menu entries are shown. The sites come from *Einstellungen › MultiSites*. The assignment is a display filter only: plugins without a stored assignment are shown on all sites, and plugin pages stay reachable. Opening one on a site it is not assigned to just shows an info banner.

## Deutsch

### Liste

Je Plugin: Name, Beschreibung, Version, Autor, Status (aktiv/inaktiv), Abhängigkeiten, verfügbares Update, Schutzstatus, seit 4.4.3 Pause und letzter Absturz.

| Aktion | Wirkung |
|---|---|
| `activate` | Prüft Abhängigkeiten (`Requires Plugins`) und Mindestversion (`Requires CMS` aus Header oder `update.json`), führt den Aktivierungs-Callback aus, löst `plugin_activated` aus und protokolliert im Audit-Log |
| `deactivate` | Entfernt das Plugin aus `active_plugins`, führt den Deaktivierungs-Callback aus |
| `pause` / `resume` | Seit 4.4.3: Plugin eingeschaltet lassen, aber nicht laden, und wieder laden ([Fehlerschutz](#fehlerschutz-und-abgesicherter-modus-seit-443)). Vor dem Fortsetzen prüft das CMS Syntax und gefährliche Funktionen wie beim Einschalten |
| `delete` | Löscht das Plugin-Verzeichnis: nur für inaktive Plugins; `cms-importer` ist geschützt |
| `bulk` | Seit 4.5.1: eine der Aktionen für mehrere Plugins ([Mehrfachauswahl](../BULK-ACTIONS.md)). Basis-Plugins werden zuerst eingeschaltet und zuletzt ausgeschaltet. Bricht ein Plugin dabei mit einem schweren Fehler ab, laufen die übrigen weiter und die Meldung nennt es |

### Bereitstellen

Ein Plugin ist ein Ordner `CMS/plugins/<slug>/` mit der Startdatei `<slug>.php`. Er kommt auf zwei Wegen ins CMS:

- **Dateisystem:** Ordner per SFTP/FTP oder Deployment nach `CMS/plugins/<slug>/` kopieren; das Plugin erscheint danach inaktiv in der Liste.
- **Marketplace:** Der *Plugin-Marktplatz* (`/admin/plugin-marketplace`) lädt das Paket von einem erlaubten Host, prüft die SHA-256-Prüfsumme und entpackt es mit Grenzen und Pfadprüfung ([MARKETPLACE.md](MARKETPLACE.md)).

Seit 4.3.4 gibt es keinen ZIP-Upload mehr: Der Weg hatte kein Formular mehr, und `PluginManager::installPlugin(array)` lehnt jeden Aufruf mit einer Fehlermeldung ab (Log-Kanal `plugins`). Der Hook `plugin_installed` wird deshalb nicht mehr ausgelöst.

### Laden zur Laufzeit

`PluginManager::loadPlugins()` bindet für jedes aktive Plugin `CMS/plugins/<slug>/<slug>.php` ein, löst je Plugin `plugin_loaded` und am Ende `plugins_loaded` aus. Fehlende Dateien werden protokolliert, ohne die Seite zu blockieren; Abstürze behandelt der [Fehlerschutz](#fehlerschutz-und-abgesicherter-modus-seit-443). Historische Slugs werden über Aliase umgeschrieben (z. B. `cms-companies` → `cms-365netcompanies`, `cms-events` → `cms-365neteventsandspeaker`).

### Fehlerschutz und abgesicherter Modus (seit 4.4.3)

Stürzt ein Plugin ab, ordnet `CMS\PluginGuard` den Fehler über die Datei oder den Aufrufweg zu und pausiert das Plugin, wenn es sonst die Website oder den Adminbereich sperrt. Ein pausiertes Plugin bleibt in `active_plugins`, behält seine Einstellungen und wird nicht geladen; `isPluginActive()` meldet es als nicht aktiv.

| Absturz | Folge |
|---|---|
| Beim Laden der Plugin-Datei: Syntax- oder Übersetzungsfehler | sofort pausiert |
| Beim Laden der Plugin-Datei: andere Ausnahme | dieselbe Anfrage läuft ohne das Plugin weiter. Der erste Aufruf eines Admins pausiert es, sonst drei Abstürze in Folge bei Besuchern ohne Cookies |
| Beim Laden durch Speicher- oder Zeitlimit oder Datenbankfehler | nach drei Abstürzen in Folge pausiert |
| `exit` beim Laden, auf der Anmeldung oder im Adminbereich | nach drei Abstürzen in Folge pausiert, sofern ein Admin angemeldet ist, sonst kommt der Notzugang per Mail. Antworten ab Status 300 und Weiterleitungen an Besucher zählen nicht, so arbeiten Firewall-Plugins |
| Nach dem Laden, vor dem Routing (`plugins_loaded`, `cms_init`, `cms_before_route` …), also auf jeder Seite | nach drei Abstürzen in Folge pausiert |
| Auf Adminseiten eines angemeldeten Admins | nach drei Abstürzen in Folge pausiert; der Admin sieht statt der allgemeinen Fehlerseite Plugin, Meldung und Stelle |
| Auf der Anmeldung oder einer einzelnen Seite | nur vermerkt |

„In Folge“ heißt ohne gelungenen Aufruf dazwischen und innerhalb von zehn Minuten. Damit niemand ein Plugin mit einer präparierten Anfrage abschaltet, zählen ohne Admin-Anmeldung nur Aufrufe von Startseite, Anmeldung und `/admin` ohne Parameter, und eine Folge muss mindestens 20 Sekunden dauern. Andere Abstürze beim Laden lassen das Plugin nur in der betroffenen Anfrage weg.

Eine Pause endet mit *Fortsetzen*, beim Aus- und Einschalten und mit der Installation einer neuen Fassung. Sie löst den Alarm `plugin.paused:<slug>` aus und steht im Audit-Log (`plugin.paused`, `plugin.resumed`). Die letzten 20 Abstürze liegen in der Einstellung `plugin_incidents`, ohne Serverpfade und Zugangsdaten. Bricht ein Plugin schon beim Einschalten ab, bleibt es ausgeschaltet.

**Abgesicherter Modus:** Für die eigene Sitzung lädt das CMS zwei Stunden lang keine Plugins, auf der Anmeldung auch kein Theme. Besucher merken nichts davon. Er meldet niemanden an. Wege hinein:

1. `/cms-emergency` als angemeldeter Admin, auch über *Plugins → Abgesicherter Modus*.
2. `/cms-emergency` ohne Anmeldung: *Link anfordern* schickt einen Einmal-Link an die E-Mail-Adresse der Website-Verwaltung (`admin_email`, sonst `ADMIN_EMAIL`). Er gilt zwei Stunden; eine Mail gibt es höchstens alle 30 Minuten. Der Link zeigt erst eine Bestätigung, damit ihn Vorschau und Virenscanner nicht verbrauchen.
3. Dieselbe Mail kommt von selbst, wenn ein Plugin die Anmeldung oder den Start der Website abbricht (höchstens alle sechs Stunden, abschaltbar).
4. `php cli.php plugin:emergency-link` gibt den Link auf der Konsole aus; `php cli.php --no-plugins plugin:pause <slug>` pausiert ohne Browser.
5. `define('CMS_SAFE_MODE', true);` in `config/app.php` schaltet alle Plugins für die ganze Website ab, bis die Zeile wieder entfernt ist. Dieser Weg braucht nur Dateizugriff.

`/cms-emergency` lädt nie Plugins oder Theme, antwortet auch im Wartungsmodus und ist je IP-Adresse auf zehn Versuche in 15 Minuten begrenzt. Selbsttätiges Pausieren nach Abstürzen auf dem Weg zur Seite und die Mail lassen sich unter *Einstellungen → Sicherheit → Fehlerschutz für Plugins* abschalten; Ladefehler pausieren immer.

### Plugin-Adminseiten

- Plugins registrieren Menüs im Hook `cms_admin_menu` (`add_menu_page()` / `add_submenu_page()`, WordPress-kompatibel).
- Aufruf: `/admin/plugins/<menü-slug>/<unterseiten-slug>` → `AdminRouter::renderPluginPage()`.
- Seiten aktiver Plugins stehen in jedem Sidebar-Profil gesammelt im letzten Abschnitt **„Aktive Plugins“** (Details: [ADMIN-MENU.md](../ADMIN-MENU.md#4-plugin-menüs-im-abschnitt-aktive-plugins)):
  - Der Abschnitt ist standardmäßig eingeklappt und zeigt die Zahl seiner Einträge; der Aufklappzustand wird je Benutzer gespeichert.
  - Ein Plugin mit **einer** Seite ist ein Link, ein Plugin mit **mehreren** Seiten eine Gruppe mit Menütitel und Icon, gemeinsam alphabetisch sortiert. Fehlt der Hauptpunkt unter den Unterseiten, steht „Übersicht“ als erster Eintrag.
  - Andere Plätze sind nur über ein eigenes Layout im Sidebar-Editor möglich. `cms_admin_menu_set_preferred_parent()` wirkt nicht mehr.
- Die Darstellung liest nur die bereits registrierten Menüs (`get_registered_admin_menus()`). `CMS\Services\AdminMenu\AdminMenuService` setzt sie in den Menübaum ein, `CMS\Services\AdminNavigationService` bereitet ihn für die Ausgabe auf. Registrierung, Hook-Namen, Signaturen und Aufrufreihenfolge sind unverändert; bestehende Plugins funktionieren ohne Anpassung.
- Gibt ein Plugin kein vollständiges Layout aus, bettet der Router die Ausgabe in die Admin-Shell ein und lädt `CMS/assets/css/admin-plugins.css` (einheitliches Plugin-Design). Stylesheets aus der Plugin-Ausgabe werden in den `<head>` verschoben.
- Exceptions im Plugin-Callback werden abgefangen, protokolliert (`error_log`) und als Fehlerkarte angezeigt, die Admin-Shell bleibt bedienbar. AJAX-Aufrufe (`X-Requested-With: XMLHttpRequest`) erhalten JSON-Fehler mit HTTP 500.

### Plugin-Zuweisung

*Einstellungen › Plugins › Plugin-Zuweisung*. Route `/admin/plugin-assignment` (`CMS/admin/plugin-assignment.php` → `CMS/admin/views/settings/plugin-assignment.php`, Logik `CMS\Services\PluginSiteAssignmentService`). Erreichbar über den Reiter „Plugins“ unter *Einstellungen* und in der Seitenleiste über *Plugins › Plugin-Zuweisung* (Profil *Klassisch*) bzw. *Erweitern › Plugin-Zuweisung* (Profil *Strukturiert*).

| Aspekt | Verhalten |
|---|---|
| Zugriff | `isAdmin()` und `manage_settings`; Speichern per POST mit CSRF-Aktion `admin_plugin_assignment`, danach Erfolgsmeldung und Audit-Eintrag `plugin.assignment.update` |
| Tabelle | Eine Zeile je installiertem Plugin (Name, Status aktiv/inaktiv, Anzahl registrierter Admin-Menüeinträge) und eine Checkbox-Spalte je Site; je Spalte die Buttons „Alle“ und „Keine“ |
| Speicherung | Option `admin_plugin_site_assignments` als JSON `{"<plugin-slug>": ["<site-key>", …]}`. Plugins, die allen Sites zugewiesen sind, werden nicht gespeichert. |
| Standard | Plugins ohne gespeicherte Zuweisung gelten für **alle** Sites: nach dem Update verschwindet nichts. Plugins, die nach dem Laden des Formulars installiert wurden, behalten beim Speichern ihren Stand. |
| Wirkung | Die Seitenleiste blendet in der Administration einer Site nur die Menüs der dort zugewiesenen Plugins ein. Bleibt dadurch kein Plugin-Eintrag übrig, zeigt der Abschnitt „Aktive Plugins“ den Hinweis „Für <Site> sind keine Plugins mit Menüeinträgen zugewiesen.“ mit Link hierher. |
| Direktaufruf | Wird eine Plugin-Seite in einer nicht zugewiesenen Site direkt geöffnet, erscheint das Info-Banner „Dieses Plugin ist für <Site> nicht zugewiesen.“ mit Link „Plugin-Zuweisung öffnen“. Die Seite wird nicht blockiert. |

Zuordnung Menü → Plugin (rein lesend): Liegt die Datei des registrierten Callbacks (Haupt- oder Unterpunkt) unter `CMS/plugins/<slug>/`, gehört der Menüeintrag zu diesem Plugin. Sonst wird der `menu_slug` verwendet: Er entspricht einem Plugin-Slug oder beginnt mit `<slug>-`, wobei der längste Treffer zählt. Menüs ohne Zuordnung bleiben immer sichtbar.

Die Site-Liste kommt aus `CMS\Services\AdminSiteContextService` (Option `admin_sites`, gepflegt unter [*Einstellungen › MultiSites*](../system-settings/MULTISITES.md)). Ohne gespeicherte Sites gibt es nur die Haupt-Site aus `SITE_URL`. Die aktive Site wählt der Site-Umschalter oben in der Seitenleiste.

### Mitgeliefertes Plugin

| Slug | Name | Version | Zweck |
|---|---|---|---|
| `cms-importer` | CMS WordPress Importer | 3.2.6 | Import von WordPress-WXR (Beiträge, Seiten, Kommentare, Tabellen, SEO-Metadaten, Bilder) und Rank-Math-Settings-JSON (SEO-Defaults, Weiterleitungen); unbekannte Meta-Felder als Markdown-Bericht |

#### WordPress-Import in Schritten (seit 3.2.0, 365CMS 4.3.0)

Der WXR-Import läuft nicht mehr in einer einzigen Anfrage. Eine Anfrage importiert so lange, bis das Zeitbudget
(Standard 20 Sekunden, Filter `cms_importer_step_seconds`) verbraucht ist, mindestens aber einen Eintrag. So bleibt jede
Antwort unter dem Timeout eines Proxys (nginx: 60 s).

| Teil | Verhalten |
|---|---|
| Reihenfolge | SEO-Einstellungen, Tabellen, Weiterleitungen, Beiträge, Seiten, weitere Inhaltstypen; die Position zählt in dieser Liste |
| Stand | nach jedem Eintrag in `import_log` (`position`, `items`, Zähler, `state_json`); die Datei muss im Import-Ordner bleiben |
| Lesen der Datei | Seit 365CMS 4.3.6 nimmt ein Schritt zuerst die Sperre des Imports und prüft und liest die Datei erst danach. Ein zweiter Schritt desselben Imports antwortet also sofort mit „läuft bereits“, ohne die bis zu 50 MB große Datei zu lesen. Die gelesenen Einträge legt der erste Schritt als JSON in `uploads/import/.step-cache/` ab (je Import und Dateistand, Ordner per `.htaccess` gesperrt); die folgenden Schritte lesen nur noch diese Datei. Ändert sich die Importdatei, passt der Zwischenspeicher nicht mehr, und der Schritt liest sie neu. Der Zwischenspeicher wird nach dem Abschluss, mit „Importer-Verlauf löschen“ und nach 7 Tagen ohne Fortsetzen entfernt (bis 4.3.5 las jeder Schritt die ganze Datei neu, vor der Sperre) |
| Oberfläche | „Importiere… X von Y Einträgen“; der nächste Schritt (`cms_action=cms_importer_import_step`) startet automatisch. Läuft noch ein Schritt desselben Imports (Doppelklick, zweiter Tab), wartet sie; Server- und Netzfehler wiederholt sie dreimal im Abstand von 3 s |
| Ohne JavaScript | Knopf „Import fortsetzen (X von Y)“ unter der Meldung |
| Unterbrochen | *Import-Protokoll*: „Bei X von Y“ und Knopf „Fortsetzen“. Der Eintrag, in dem abgebrochen wurde, wird wiederholt und als vorhanden übersprungen. Seit 3.2.1 (365CMS 4.3.2) auch ohne „Duplikate überspringen“: Erkannt wird er über die Zuordnung, die dieser Import angelegt hat (Grund „Bereits in diesem Import angelegt“). Seit 3.2.2 (365CMS 4.3.3) speichert der Import jeden Beitrag, jede Seite, Tabelle, Weiterleitung und jeden Kommentar zusammen mit Schlagwörtern, SEO-Metadaten und Zuordnung in einer Transaktion; ein Abbruch dazwischen hinterlässt nichts, „Fortsetzen“ legt den Eintrag genau einmal an. Lässt sich die Zuordnung nicht speichern, wird der Eintrag zurückgenommen und als Fehler gezählt (bis 3.2.1 blieb er ohne Zuordnung stehen und galt als importiert). Bereits geladene Bilder und neu angelegte Kategorien bleiben und werden beim Fortsetzen wiederverwendet. Voraussetzung: InnoDB-Tabellen (Standard des Schemas) |
| Geänderte Datei | Hat die Datei seit dem Start eine andere Zahl von Einträgen, bricht der Schritt mit Fehler ab |
| Bilder | Downloads laufen im Schritt; nach dem doppelten Zeitbudget bleiben weitere Bilder des laufenden Eintrags extern verlinkt (zusätzlich zum Budget `cms_importer_image_budget_seconds`) |
| Bericht | Unbekannte Meta-Felder werden je Schritt in `import_meta` gesammelt; der Bericht entsteht nach dem letzten Schritt |
| Zweiter Import | Derselben Datei mit „Duplikate überspringen“ (Standard): alle vorhandenen Einträge werden übersprungen; ohne die Option entstehen bewusst Kopien |
| Bereinigung | Während eine Bereinigung läuft, meldet ein Schritt „Eine Bereinigung im Importer läuft gerade; der Import wartet.“ und die Oberfläche wartet. Nach einer Bereinigung, die etwas gelöscht hat, ist ein offener Import, der schon Einträge verarbeitet hat, beendet: Jeder weitere Schritt und „Fortsetzen“ melden „Import N kann nach einer Bereinigung im Importer nicht fortgesetzt werden …“, das Protokoll zeigt „Abgebrochen … (Bereinigung), bitte neu starten“. Siehe unten |

Gemessen (Testsuite `importer-steps`, Abnahme hinter nginx): 5.600 Einträge (8,4 MB) in zwei Anfragen, die
längste 20,3 s, kein 504; der zweite Import überspringt alle 5.600 in einer Anfrage (6,7 s). Gegenprobe mit nginx 10 s:
der Import in einem Stück endet mit 504, schrittweise (Budget 4 s) laufen alle Anfragen durch.

#### Was der Import übernimmt (seit 3.2.4, 365CMS 4.4.6)

Vorschau und Import treffen dieselbe Entscheidung. Meldung und Bericht nennen, was nicht oder nur als Entwurf übernommen wurde.

| Fall | Verhalten |
|---|---|
| Passwortgeschützte Einträge | nur als Entwurf, weil 365CMS keinen Passwortschutz je Beitrag kennt; ohne „Entwürfe importieren“ übersprungen |
| Eigene Inhaltstypen | als Beitrag im Status Entwurf; nach Prüfung von Hand veröffentlichen. Ob ein Typ in WordPress öffentlich war, steht nicht im Export |
| Interne WordPress-Typen | Formulareingänge, Bestellungen, Vorlagen, Menüs, Revisionen und ähnliche werden nicht übernommen |
| Englische Fassungen | ergänzen den deutschen Beitrag. Ist dort schon eine englische Fassung vorhanden, bleibt sie („Duplikate überspringen“); ohne die Option wird sie vor dem Überschreiben als Revision gesichert. War die Fassung in WordPress nicht veröffentlicht, das Ziel aber schon, wird sie übersprungen |
| Mehrere WordPress-Websites | Die Zuordnung über WordPress-IDs gilt je Website, erkannt an `wp:base_blog_url` der Datei; eine eigene Domain je Sprache zählt zur selben Website. Neue WordPress-IDs bei gleicher Adresse (neu aufgesetztes WordPress) ergeben keine Dubletten. Belegt ein Beitrag einer anderen Website den Slug, wird der Eintrag mit eigenem Grund übersprungen und seine Kommentare bleiben draußen |
| Gleicher Slug in einer Website | Unterseiten erhalten den Slug aus ihrem Pfad (`/jobs/team/` → `jobs-team`), Beiträge anderer Typen den Typ davor (`standort-berlin`). Die alten Adressen leiten nicht von selbst weiter |
| Taxonomien | Nur `category` wird zur Kategorie; ein eigener Typ ohne Kategorie nimmt seine erste eigene Taxonomie. Andere Taxonomien stehen im Bericht |
| Canonical | Nur ausdrücklich gesetzte fremde Adressen. Bis 3.2.3 wurde die alte WordPress-Adresse gespeichert, der Beitrag fehlte dadurch in der Sitemap. Beim ersten Aufruf nach dem Update leert das Plugin diese Einträge einmalig |
| Upload-Grenze | die kleinste aus 50 MB, `upload_max_filesize` und `post_max_size`; größere Dateien per FTP in den Import-Ordner legen |

#### Dateiprüfung, Tabellen des Plugins und Bereinigung (seit 365CMS 4.3.6)

| Teil | Verhalten |
|---|---|
| Dateityp | Erlaubt sind `.xml` und `.json` mit passendem MIME-Typ. Erkennt libmagic eine `.xml`-Datei als `image/svg+xml` (WordPress-Export mit Inline-SVG in einem der ersten Beiträge), wird sie trotzdem angenommen, wenn ihr Wurzelelement `<rss>` mit WordPress-Export-Namensraum (`http://wordpress.org/export/…`) ist. Eine echte SVG-Datei mit Endung `.xml` bleibt abgewiesen. Das gilt für Upload und Ordner-Import |
| Tabellen des Plugins | `import_log`, `import_meta` und `import_items` legt das Plugin bei der Aktivierung an und ergänzt fehlende Spalten, sobald der gespeicherte Schemastand (Option `cms_importer_db_version`, autoload) vom Stand des Plugins abweicht, etwa nach einem Plugin-Update. In normalen Anfragen läuft dafür keine Abfrage und kein `CREATE TABLE` oder `SHOW COLUMNS` mehr (bis 4.3.5 drei `CREATE TABLE` und drei `SHOW COLUMNS` je Anfrage) |
| „Nur Beiträge löschen“ | Löscht alle Beiträge samt Kommentaren, Schlagwort- und Kategoriezuordnungen, SEO-Metadaten, Import-Zuordnungen und den abhängigen Zeilen ohne Fremdschlüssel: Medien-Verwendungen, Block-Verwendungen, Freigabeverlauf, Vorschau-Links, Übersetzungsstand, Download-Verwendungen und Revisionen (seit 4.3.6 wie „Alle Inhalte löschen“) |
| „Nur Seiten löschen“ | Ebenso für Seiten (Seiten-Revisionen statt Kommentaren) |
| „Nur SEO bereinigen“ | Setzt SEO-Einstellungen aus einem Rank-Math-Import auf den Wert vor dem Import zurück; gab es keinen, werden sie gelöscht (seit 3.2.4). Nach dem Import geänderte Einstellungen bleiben. Importe vor 3.2.4 haben den vorherigen Wert nicht vermerkt; dort werden die Einstellungen gelöscht, die der Rank-Math-Import schreiben kann. SEO-Metadaten werden nur für Beiträge und Seiten gelöscht, die der Importer angelegt hat. Bis 3.2.3 löschte die Aktion alle SEO-Einstellungen und -Metadaten, auch von Hand gesetzte |
| Cache und Sitemap | Jede Bereinigung leert den Cache; „Nur Beiträge“, „Nur Seiten“ und „Nur SEO“ verwerfen seit 3.2.4 auch die gespeicherten Sitemaps; „Nur Beiträge“ und „Nur Seiten“ lösen außerdem `cms_importer_content_reset` mit dem Umfang aus |
| „Nur importierte Tabellen löschen“ | Löscht nur Tabellen, die der Importer angelegt hat: erkannt an der Import-Zuordnung oder an der Herkunftsmarke `import_source` in den Tabelleneinstellungen (seit 4.3.6, an den Slug der Tabelle gebunden). Hub-Sites sowie im CMS angelegte oder kopierte Tabellen bleiben stehen. Eine Import-Zuordnung, die ein späterer Import über den Slug auf eine schon vorhandene, nicht vom Importer angelegte Tabelle umgebogen hat, zählt nicht. Der ID-Zähler von `site_tables` wird nie zurückgesetzt, auch nicht mit „Zähler zurücksetzen“, damit `[site-table id=…]` und `[hub-site id=…]` in Beiträgen nie auf eine neue Tabelle zeigen. Der Dialog nennt die Zahl der betroffenen Tabellen. Tabellen aus Importen vor 4.3.6, deren Import-Verlauf bereits gelöscht wurde, erkennt die Bereinigung nicht mehr; sie bleiben stehen (bis 4.3.5 löschte die Aktion jede Zeile von `site_tables` einschließlich der Hub-Sites und setzte den Zähler auf 1) |
| Sperre und Transaktion | Jede Bereinigung nimmt die Sperre `cms-importer-cleanup` und wird abgelehnt, solange ein Schritt eines offenen Imports läuft („Import N läuft gerade“). Ihre Löschanweisungen laufen in einer Transaktion: Scheitert eine, bleibt der Bereich vollständig erhalten |
| Offene Imports | Zwischen zwei Schritten, pausiert oder unterbrochen hält ein Import keine Sperre. Damit er nicht mit seinem gespeicherten Stand weiterläuft (etwa mit `[site-table id=…]` auf eine eben gelöschte Tabelle), beendet eine erfolgreiche Bereinigung noch unter ihrer Sperre alle offenen Imports, die schon Einträge verarbeitet haben; die Meldung der Bereinigung nennt sie. Sie lassen sich nicht fortsetzen und müssen neu gestartet werden. Imports, die noch keinen Eintrag verarbeitet haben (Position 0), laufen normal weiter. Eine Bereinigung, die nichts gelöscht oder einen Fehler gemeldet hat, beendet keinen Import |

### Verwandte Dokumente

[MARKETPLACE.md](MARKETPLACE.md) · [UPDATES.md](UPDATES.md) · [../../plugins/PLUGIN-DEVELOPMENT.md](../../plugins/PLUGIN-DEVELOPMENT.md) · [../PANEL-INTEGRATION.md](../PANEL-INTEGRATION.md)
