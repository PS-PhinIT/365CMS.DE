# 365CMS Projektdokumentation | Admin: Hub-Sites

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable
> **Route:** `/admin/hub-sites` | **Capability:** `manage_settings` | **CSRF-Aktion:** `admin_hub_sites`

## English (summary)

Hub sites are curated landing/overview pages built from cards, links and sections. They are stored as special rows in `cms_site_tables` (`content_mode = hub`) and managed at `/admin/hub-sites` (`CMS/admin/hub-sites.php` → `CMS/admin/modules/hub/HubSitesModule.php`, template profiles in `HubTemplateProfileCatalog.php` / `HubTemplateProfileManager.php`). Rendering is done by `CMS\Services\SiteTableService` and `SiteTable\SiteTableHubRenderer`.

- Views: `list`, `edit`, `templates`, `template-edit`.
- Actions: `save`, `delete`, `duplicate`, `save-template`, `duplicate-template`, `delete-template`.
- Delivery: under `/<hub_slug>`, optionally on a dedicated domain (`hub_domains`), or embedded via shortcode `[hub-site id="…"]`. On a hub domain, `/` redirects (302) to `/<hub_slug>`; since 4.3.6 login, registration, password, MFA, `/admin…`, `/member…` and `/dashboard…` redirect permanently (301, other methods 308) to the same path on `SITE_URL`, so sessions and cookies live on the main domain only. Other paths are served unchanged.

## Deutsch

### Überblick

Eine Hub-Site ist eine kuratierte Übersichtsseite (z. B. „Microsoft 365“, „PowerShell“, „Datenschutz“) mit Hero-Bereich, Metadaten-Leiste, Schnelllinks, Abschnitten und Karten. Technisch ist sie ein Datensatz in `cms_site_tables`, dessen `settings_json` den Modus `content_mode = hub` trägt.

| Bestandteil | Datei |
|---|---|
| Einstieg | `CMS/admin/hub-sites.php` |
| Modul | `CMS/admin/modules/hub/HubSitesModule.php` |
| Template-Profile | `HubTemplateProfileCatalog.php`, `HubTemplateProfileManager.php` |
| Views | `CMS/admin/views/hub/list.php`, `edit.php`, `templates.php`, `template-edit.php` (+ `template-edit/main-column.php`, `sidebar-column.php`) |
| Rendering | `CMS/core/Services/SiteTableService.php`, `CMS/core/Services/SiteTable/SiteTableHubRenderer.php`, `SiteTableTemplateRegistry.php`, `SiteTableRepository.php` |

### Ansichten

| URL | Inhalt |
|---|---|
| `/admin/hub-sites` | Liste mit Name, Slug, Anzahl Karten, Änderungsdatum; seit 4.3.6 seitenweise (50 je Seite, `?per_page=100` oder `200`, `?page=<n>`, Suche `?q=` bleibt beim Blättern erhalten), sortiert nach Änderungsdatum und ID. Bis 4.3.5 höchstens die 200 zuletzt geänderten Hub-Sites |
| `/admin/hub-sites?action=edit[&id=…]` | Hub-Site anlegen/bearbeiten |
| `/admin/hub-sites?action=templates` | Template-Profile verwalten |
| `/admin/hub-sites?action=template-edit&key=…` | Template-Profil bearbeiten |

### Mitgelieferte Templates

`general-it` (IT Themen Allgemein, Standard), `services` (Dienstleistungen / Landing Hub), `general-table`, `microsoft-365`, `m365-table`, `powershell-table`, `datenschutz`, `compliance`, `datenschutz-compliance-table`, `linux`, `linux-table`. Eigene Profile werden in `cms_settings` unter `hub_site_templates` gespeichert und können dupliziert oder gelöscht werden.

### Felder einer Hub-Site

| Gruppe | Felder (jeweils DE und `_en`) |
|---|---|
| Grunddaten | Name, `hub_slug`, `hub_domains` (eigene Domains), `hub_template` |
| Hero | `hub_badge` (max. 80), `hub_hero_title` (160), `hub_hero_text` (Rich-Text, 4000), `hub_cta_label` (60), `hub_cta_url` |
| Meta-Leiste | `hub_meta_audience`, `hub_meta_owner`, `hub_meta_update_cycle`, `hub_meta_focus`, `hub_meta_kpi` |
| Navigation & Struktur | Schnelllinks und Abschnitte kommen aus dem gewählten Template-Profil (Felder `links`/`sections` je Sprache, *Hub-Sites › Templates*). Die Felder `hub_links_json` und `hub_sections_json` je Hub-Site sind ein reservierter Speicherplatz für Themes: Das Formular bietet sie nicht an, die Ausgabe des Kerns liest sie nicht (`SiteTableTemplateRegistry::resolveHubLinks()`/`resolveHubSections()`), beim Wechsel des Templates werden sie geleert |
| Karten | Kartenliste (`rows_json`), `hub_feature_cards_json` + `hub_feature_card_interval` (Feature-Karten zwischen normalen Karten, nur bei unterstützenden Templates) |
| Kartendesign | `hub_card_layout` (`standard`, `feature`, `compact`), `hub_card_image_position` (`top`, `left`, `right`), `hub_card_image_fit` (`cover`, `contain`), `hub_card_image_ratio` (`wide`, `square`, `portrait`), `hub_card_meta_layout` (`split`, `stacked`), Radius, Zeilenabstand, Feature-Bildbreite/-höhe |
| Sonstiges | `hub_show_author_box`: wirkt nur mit einem Theme, das unter Hub-Sites eine Autorenbox ausgibt (z. B. das externe PHINIT-Theme). Das Standard-Theme `cms-default` liest die Option nicht; der Schalter bleibt dort ohne Wirkung |

Leere Design-Felder übernehmen die Werte des gewählten Template-Profils. Mit „Nach dem Speichern öffentlich öffnen“ springt der Editor direkt auf die Live-Seite.

### Auslieferung im Frontend

1. **Slug:** `Router`/`ThemeRouter` lösen `/<hub_slug>` über `SiteTableService::getHubPageBySlug()` auf (DE und EN).
2. **Eigene Domain:** Ist der aufgerufene Host in `hub_domains` eingetragen, leitet `Router` die Startseite `/` dieser Domain mit 302 auf `/<hub_slug>` (unter `/en/` auf den EN-Pfad) weiter (`getHubPageByDomain()`). Die Domain muss per DNS/Vhost auf die 365CMS-Installation zeigen. Seit 4.3.6 liegt die Zuordnung Domain → Hub-Site als Autoload-Option `site_table_hub_domain_map` vor: Anfragen mit fremdem Host (Bots, Scanner) und die Erkennung der Hub-Domain fragen `site_tables` nicht mehr ab, eine Hub-Seite lädt nur ihre eigene Zeile. Die Zuordnung wird nach dem Speichern, Löschen, Verschieben in den Papierkorb, Wiederherstellen und Importieren von Hub-Sites sowie nach jeder schreibenden Admin-Anfrage (seitenweite Inhaltsversion) neu aufgebaut, spätestens nach 5 Minuten.
   - **Konto und Administration nur auf der Hauptdomain (seit 4.3.6):** Login (`/cms-login…`, `/login`), Registrierung, Passwort vergessen, E-Mail-Bestätigung, Logout, MFA (`/mfa-…`), `/admin…`, `/member…` und `/dashboard…` (Alias des Mitgliederbereichs) leiten unter einer Hub-Domain dauerhaft auf denselben Pfad samt Query unter `SITE_URL` weiter: 301 für GET und HEAD, 308 für andere Methoden (die Methode bleibt). Sitzung und Cookies entstehen so nur auf der Hauptdomain; ein Login auf der Hub-Domain würde dort sonst eine zweite, getrennte Sitzung anlegen. Das gilt auch mit `/en/`-Präfix. Liegt die Installation in einem Unterordner, steht dessen Pfad nur einmal im Ziel (`https://haupt.example/cms/admin`, nicht `…/cms/cms/admin`); dasselbe gilt für die Weiterleitung vom `www`-Alias.
   - **Mit und ohne `www.` (seit 4.5.1):** Ein Eintrag `beispiel.de` gilt auch für `www.beispiel.de` und umgekehrt. Ist die andere Form eigens bei einer weiteren Hub-Site eingetragen, gilt dieser Eintrag. Beide Namen brauchen DNS und ein Zertifikat.
   - **Styles, Skripte, Bilder und Formulare (seit 4.5.1):** Auf jeder anderen Domain als `SITE_URL`, auch ohne Hub-Site, lädt die Seite ihre Dateien von der aufgerufenen Domain (`Http\AliasHostRewriter`). Canonical, Sprachverweise und gewöhnliche Links zeigen weiter auf die Hauptdomain.
   - Alle übrigen Pfade der Hub-Domain (Seiten, Beiträge, Medien, Feeds) werden ausgeliefert wie auf der Hauptdomain.
3. **Shortcode:** `[hub-site id="12"]` in Seiten- oder Beitragsinhalt.

### Hinweise

- Tabellen und Hub-Sites teilen sich die Slugs. Heißt eine Tabelle schon `azure`, bekommt die Hub-Site `azure-2`.
- Hat jemand anderes die Hub-Site oder das Template inzwischen geändert, fragt das Speichern nach, siehe [POSTS.md](POSTS.md#gleichzeitiges-bearbeiten).
- Hub-Sites erscheinen nicht in der Tabellenliste unter `/admin/site-tables`.
- Beim Löschen einer Hub-Site sollten verweisende Menüs und Weiterleitungen geprüft werden (`/admin/redirect-manager`).

### Verwandte Dokumente

[TABLES.md](TABLES.md) · [PAGES.md](PAGES.md) · [../seo/REDIRECTS.md](../seo/REDIRECTS.md)
