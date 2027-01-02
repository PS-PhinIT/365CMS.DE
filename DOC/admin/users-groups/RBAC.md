# 365CMS Projektdokumentation | Admin: Rollen & Rechte (RBAC)

> **Stand:** 2027-01-02 | **Version:** 4.5.4, Schema v32 | **Rolle:** `moderator` (Community-Systemrolle) | **Status:** Stable
> **Route:** `/admin/roles` (Alt-Route `/admin/rbac` leitet um) | **Capability:** `manage_users` | **CSRF-Aktion:** `admin_roles`

## English (summary)

Roles and capabilities are managed at `/admin/roles` (`CMS/admin/roles.php` → `CMS/admin/modules/users/RolesModule.php` → `CMS/admin/views/users/roles.php`). Default role definitions live in `CMS/includes/functions/roles.php` (`cms_get_default_role_definitions()`); overrides are stored in `cms_role_permissions`. `Auth::hasCapability()` grants every capability to role `admin`; other roles are resolved via `cms_load_role_capabilities()`.

**Important:** the admin area itself requires role `admin` (`Auth::isAdmin()` in `AdminRouter`). Capabilities of other roles therefore apply to the member area, the API, plugins and frontend features, not to `/admin`; the only exception are the few pages listed in `DelegatedAdminAccess::PAGES` (payments, invoices, reusable blocks, webhooks, API integrations, since 4.5.1 approvals and tasks and release packages), which the role `moderator` cannot open. Since 4.3.6 `invoices.view` is read-only; creating, cancelling and re-sending invoices needs `invoices.manage`, the invoice settings need `manage_settings`.

The AI capabilities `use_ai_translation`, `use_ai_rewrite` and `use_ai_summary` take effect for non-admin roles once an administrator sets a daily quota for the role under *AI settings* (since 4.4.3); `use_ai_seo_meta` still takes effect for admins only.

## Deutsch

### Rollenmodell

| Rolle | Anzeigename | Kernrechte (Standard) |
|---|---|---|
| `admin` | Administrator | **alle** Capabilities (fest in `Auth::hasCapability()`) |
| `editor` | Editor | `manage_pages`, `edit_all_posts`, `delete_all_posts`, `manage_media`, alle `pages.*`/`posts.*`/`media.*`, `use_ai_*` (nur mit Kontingent, siehe unten), `comments.*`, zusätzlich `manage_trash`, `view_editorial_calendar`, `manage_translations`, `upload_downloads`, `view_form_submissions`, `posts.publish`, `pages.publish` (Veröffentlichungsrecht, siehe unten), `blocks.reusable` sowie `content.review` und `content.releases` (seit 4.5.1) |
| `author` | Autor | `edit_own_posts`, `pages.view/create/edit`, `posts.view/create/edit`, `media.view/upload`, `comments.view`, `posts.publish` |
| `member` | Mitglied | `read`, `edit_profile`, `view_content`, `*.view`, `community.view`, `community.participate` |
| `moderator` | Moderator (seit 4.2.0, Systemrolle) | wie `member`, zusätzlich `community.moderate`; kein Zugang zu `/admin` |
| `subscriber`, `contributor` | WordPress-kompatible Zusatzrollen | minimale Leserechte bzw. Beitragsentwürfe; kein `community.*` (siehe [Community-Rechte](#community-rechte-und-rolle-moderator-seit-420)) |

Alle Rollen besitzen `read`, `edit_profile` und `view_content`. Der Alias `administrator` wird auf `admin` normalisiert.

### Capabilities nach Bereich

| Bereich | Capabilities |
|---|---|
| Seiten | `pages.view`, `pages.create`, `pages.edit`, `pages.delete`, `pages.publish`, `manage_pages` |
| Beiträge | `posts.view`, `posts.create`, `posts.edit`, `posts.delete`, `posts.publish`, `edit_all_posts`, `delete_all_posts`, `edit_own_posts` |
| Medien | `media.view`, `media.upload`, `media.delete`, `media.settings`, `manage_media` |
| Benutzer | `users.view`, `users.create`, `users.edit`, `users.delete`, `users.roles`, `manage_users` |
| Themes | `themes.view`, `themes.activate`, `themes.customize`, `themes.install` |
| Plugins | `plugins.view`, `plugins.activate`, `plugins.install`, `plugins.settings` |
| Einstellungen | `settings.view`, `settings.edit`, `settings.system`, `manage_settings`, `manage_system`, `manage_alerts` (seit 4.3.0) |
| KI | `manage_ai_services`, `use_ai_translation`, `use_ai_rewrite`, `use_ai_summary`, `use_ai_seo_meta` (die `use_ai_*` wirken erst mit Kontingent, `use_ai_seo_meta` derzeit nur für Admins, siehe unten) |
| Analyse | `view_analytics` |
| Kommentare | `comments.view`, `comments.moderate`, `comments.delete` |
| Inhalte & Redaktion | `manage_trash`, `view_editorial_calendar`, `manage_translations`, `import_export` |
| Formulare | `manage_forms`, `view_form_submissions` |
| Downloads | `manage_downloads`, `upload_downloads`, `view_download_stats` |
| System & Werkzeuge | `manage_search_index`, `manage_feeds`, `manage_admin_menu` (Sidebar-Editor, [../ADMIN-MENU.md](../ADMIN-MENU.md)) |
| Wissensdatenbank, Newsletter | `manage_knowledgebase`, `manage_newsletter` |
| Freigaben und Pakete (seit 4.5.1) | `content.review`: Arbeitsseite „Freigaben und Aufgaben“ öffnen, sichtbar sind nur Inhalte, die das Konto bearbeiten oder freigeben darf; `content.releases`: Release-Pakete anlegen, planen, veröffentlichen und zurücknehmen, das Recht am einzelnen Inhalt gilt zusätzlich; `content.approve_emergency`: offene Freigabestufen mit Begründung überspringen. Standard: Admin alle drei, Editor ohne Notfallfreigabe |
| Upload-Seite (seit 4.5.2) | `uploads.inbox`: eingegangene Dateien ansehen, herunterladen und ablehnen, zum Übernehmen gilt das Recht für Medien oder Downloads zusätzlich; `uploads.invite`: Einladungslinks anlegen, erneut senden und widerrufen; `uploads.settings`: Seite einschalten, Zugänge, Dateiarten und Grenzen festlegen. Standard: nur Admin |
| Listen und fremde Ansicht (seit 4.5.4) | `lists.share`: gespeicherte Listenansichten für andere freigeben, eine geteilte Ansicht gibt niemandem mehr Rechte; `users.view_as`: die Website als ein Mitglied ansehen, ohne etwas ändern zu können, verlangt zusätzlich die Rolle `admin` ([VIEW-AS.md](VIEW-AS.md)). Standard: nur Admin |
| Bausteine | `blocks.reusable`: *EditorJS Block Vorlagen* verwalten (`/admin/reusable-blocks`) und im Editor einfügen; Standard: Editor (Admin immer) |
| Identität | `security.sso`: Tab *Einstellungen → SSO* (Microsoft Entra ID, [../security/SSO-ENTRA.md](../security/SSO-ENTRA.md)); Admin über die Rolle, weitere Rollen nur per Matrix |
| Backups | `backups.offsite`: *Backup-Einstellungen* mit S3-Offsite-Ziel ([../system-settings/BACKUP.md](../system-settings/BACKUP.md)) |
| Webhooks | `webhooks.manage`: ausgehende Webhooks ([../system-settings/WEBHOOKS.md](../system-settings/WEBHOOKS.md)) |
| API | `api.manage` (4.4.0): Integrationen der verwalteten API ([../system-settings/API-INTEGRATIONS.md](../system-settings/API-INTEGRATIONS.md)); wer das Recht hat, kann Zugänge zu allen veröffentlichten Inhalten ausstellen |
| Community (seit 4.2.0) | `community.view` (Community sehen), `community.participate` (schreiben), `community.moderate` (globale Moderation: Warteschlange, Meldungen, Verwarnungen, befristete Sperren), `community.ban` (dauerhafte Sperren), `community.manage` (Struktur, Rechte, Einstellungen), `community.view_private_data` (gekürzte IP-Kennung, Verlauf gelöschter Beiträge); Standard: siehe [Community-Rechte](#community-rechte-und-rolle-moderator-seit-420) |
| Zahlungen | `payments.manage`: Stripe/Mollie-Einstellungen und Zahlungsübersicht ([../subscription/PAYMENTS.md](../subscription/PAYMENTS.md)); `invoices.view`, Rechnungen aller Kunden ansehen und herunterladen (nur lesend); `invoices.manage` (seit 4.3.6), Rechnungen für Bestellungen erstellen, Storno-Rechnungen erstellen und Rechnungsmails erneut senden; die Rechnungseinstellungen (Nummernkreis, Absender) verlangen `manage_settings` ([../subscription/INVOICES.md](../subscription/INVOICES.md)) |

Capability-Namen werden normalisiert (Kleinschreibung, `/`, `\` und `:` werden zu `.`).

### Oberfläche und Aktionen

- **Rechte-Matrix:** Rollen × Capabilities als Checkboxen, gruppiert nach Bereich; Rollenvergleich nebeneinander.
- Aktionen (`action`):

| Aktion | Wirkung |
|---|---|
| `save_permissions` | geänderte Rechte speichern → `cms_role_permissions (role, capability, granted)`. Seit 4.4.6 sendet die Seite nur die Änderungen; Rechte anderer, inzwischen angelegter Rollen bleiben unberührt. Ohne JavaScript kommt die ganze Matrix; kürzt PHP sie (`max_input_vars`), wird sie abgelehnt statt lückenhaft gespeichert |
| `reset_permissions` | schreibt die Standardrechte der Rollen (`getDefaultPermissions()`) als ausdrückliche Zeilen (`granted` 0/1) neu; weicht in Einzelfällen von den Code-Standards in `roles.php` ab |
| `add_role` / `update_role` / `delete_role` | Eigene Rollen verwalten (Standardrollen sind geschützt). Umbenennen und Löschen lösen `cms_role_renamed` bzw. `cms_role_deleted` aus; seit 4.2.2 läuft jeder Verbraucher einzeln abgesichert, ein fehlerhaftes Plugin lässt keine Forenrechte am alten Rollen-Slug stehen. Seit 4.4.6 ziehen MFA-Pflicht, SSO-Zuordnung und -Standardrolle, Registrierungsrolle, KI-Kontingente, Downloads, Feldgruppen und seit 4.5.1 Freigabestufen samt laufender Durchläufe mit (`RoleReferences`); beim Löschen entfallen die Einträge, eine Standardrolle wird `member`, Downloads bleiben gesperrt. `LDAP_DEFAULT_ROLE` steht in der Konfigurationsdatei und muss dort angepasst werden |
| `add_capability` / `update_capability` / `delete_capability` | Eigene Capabilities (z. B. für Plugins) verwalten |

### Veröffentlichungsrechte

`posts.publish` und `pages.publish` werden tatsächlich geprüft: Wer das Recht nicht besitzt, kann „Veröffentlichen“, „Planen“ und „Privat“ nur als Einreichung (Status `pending`, „Zur Prüfung“) speichern ([../pages-posts/REVIEW.md](../pages-posts/REVIEW.md)). Damit sich für bestehende Rollen nichts ändert, vergibt der Update-Schritt `ContentWorkflow::migrateCapabilities()` einmalig `posts.publish` und `pages.publish` an *Editor* sowie `posts.publish` an *Autor*, nur, wenn für die Rolle und die Capability noch kein Eintrag in `cms_role_permissions` steht; ein bewusst entzogenes Recht bleibt entzogen. Admins sind nicht betroffen. Mit der Einstellung „Veröffentlichung braucht eine zweite Person“ kann zusätzlich niemand mehr den eigenen oder selbst eingereichten Inhalt freigeben, auch kein Admin.

### Community-Rechte und Rolle `moderator` (seit 4.2.0)

Das Community-Modul bringt sechs Capabilities (Gruppe „Community“ in `RolesModule::CAPABILITIES`) und die Systemrolle `moderator` mit (nicht umbenenn- oder löschbar, nie als Registrierungsrolle wählbar, keine automatische Entra-Verknüpfung per E-Mail). Ein einmaliger Update-Schritt (`capabilities_v27`, Marker `capabilities_v27` in `settings`) trägt die Standards als Zeilen in `cms_role_permissions` ein:

| Capability | Standard |
|---|---|
| `community.view`, `community.participate` | `member`, `editor`, `author`, `moderator` |
| `community.moderate` | `moderator` |
| `community.ban`, `community.manage`, `community.view_private_data` | nur `admin` (über die Rolle) |

Der Schritt überschreibt nie eine vorhandene Zeile: Ein ausdrücklich entzogenes Recht (`granted = 0`) bleibt entzogen, ein zweiter Lauf ändert nichts. Die Grundrechte der Rolle `moderator` (wie `member`: `read`, `edit_profile`, `view_content`, `pages.view`, `posts.view`, `media.view`, `comments.view`) stehen nur in den Code-Standards (`cms_get_default_role_definitions()`), nicht als Zeilen: Zeilen für Rechte außerhalb des Katalogs erschienen im Rollen-Editor als „eigene Rechte“, und das Speichern der Matrix entzöge sie anderen Rollen. **Eine schon vorhandene eigene Rolle `moderator`** wird mit diesen Standards zur Systemrolle: Die Standards gelten zusätzlich zu ihren gespeicherten Zeilen (ein ausdrücklicher Entzug mit `granted = 0` bleibt wirksam); wer eine solche Rolle angelegt hat, prüft ihre Rechte vor dem Update. Schlägt der Schritt fehl, meldet *Updates → Datenbank-Update* den fehlenden Marker (`option:capabilities_v27`) und wiederholt ihn. Moderation für Nicht-Admins läuft im Frontend und Mitgliederbereich, nicht in `/admin` (siehe Hinweis oben). Die Implementierung liegt in `CMS/core/Services/Community/Support/CommunityCapabilities.php` und wird automatisch geprüft.

**Übrige Rollen (Entscheidung):** `subscriber`, `contributor` und eigene Rollen, die vor dem Update auf 4.2.0 bestehen, erhalten `community.view` und `community.participate` **nicht automatisch**. Konten dieser Rollen sehen die Community nicht, auch wenn Gäste sie lesen dürfen, und die Rechte je Forum ändern daran nichts. Wer sie beteiligen will, setzt im Rollen-Editor (Gruppe „Community“) die Haken bei `community.view` und gegebenenfalls `community.participate`. Eine nach dem Update angelegte Rolle übernimmt die Rechte ihrer Vorlage („Rechte übernehmen von“, Standard Mitglied), also auch die Community-Rechte.

**SSO-Standardrolle:** War in *Einstellungen → SSO* eine eigene Rolle `moderator` als Standardrolle eingetragen, gilt ab 4.2.0 `member`; mit „Rollen synchronisieren“ fallen über SSO angelegte Konten mit der Rolle `moderator` ohne Mapping-Treffer bei der nächsten Anmeldung auf `member` zurück. Details: [../security/SSO-ENTRA.md](../security/SSO-ENTRA.md).

### Alarm-Recht `manage_alerts` (seit 4.3.0)

`manage_alerts` erlaubt auf der Seite *Website-Zustand → Alarme* (`/admin/monitor-email-alerts`), die Alarm-Einstellungen zu ändern, Alarme zu bestätigen, (seit 4.3.3) offene Alarme von Hand zu entwarnen, einen Testalarm auszulösen, Plugin-Alarmtypen einzustellen und (seit 4.3.2) Empfänger, Mail-Schalter und Schwellen zu speichern; zusätzlich zum Zugang der Monitoring-Seiten (Admin mit `manage_settings`), der auch zum Ansehen genügt. Die Test-E-Mail braucht das Recht nicht. Ohne das Recht sind diese Formulare gesperrt. Da die Monitoring-Seiten nur die Rolle `admin` erreicht und `admin` jedes Recht besitzt (auch bei `granted = 0` in der Matrix), wirkt die Sperre im Backend derzeit nicht; das Recht ist für eine spätere Öffnung der Seite vorgesehen. Den einmaligen Schritt `capabilities_v28` führt das Datenbank-Update auf Schema v28 aus. Er trägt das Recht nur für `admin` ein und überschreibt keine vorhandene Zeile. Andere Rollen erhalten es nur ausdrücklich in der Matrix. Über die Registrierung ist es nie vergebbar (`UserService::REGISTRATION_BLOCKED_CAPABILITIES`).

### KI-Rechte `use_ai_*` (für weitere Rollen seit 4.4.3)

| Recht | Funktion | andere Rollen als `admin` |
|---|---|---|
| `use_ai_summary` | Kurztext aus dem Inhalt vorschlagen | mit Kontingent |
| `use_ai_rewrite` | Kurztext überarbeiten | mit Kontingent |
| `use_ai_translation` | Eintrag aus dem Deutschen ins Englische übersetzen | mit Kontingent |
| `use_ai_seo_meta` | SEO-Metadaten im Beitrags- und Seiteneditor | Kontingent hilft nicht, derzeit nur Admin: Diese Editoren öffnen nur Admins |

Das Recht allein genügt nicht. Unter *KI-Einstellungen → Quotas & technische Limits → KI für weitere Rollen* braucht die Rolle ein Tageskontingent (`Services\AI\AiRoleAccess`). Ohne Eintrag bleibt die KI für sie zu, auch für die Standardrolle Redakteur, die diese Rechte schon lange besitzt: Ein Update schaltet also nichts von selbst frei. Die Funktionen erscheinen im Editor [eigener Inhaltstypen](../pages-posts/CONTENT-TYPES.md), dem einzigen Editor, den andere Rollen öffnen. Einzelheiten: [AI-SERVICES.md](../ai/AI-SERVICES.md#ki-für-weitere-rollen-seit-443).

### Auflösung zur Laufzeit

1. `Auth::hasCapability($cap)` → nicht angemeldet: `false`.
2. Rolle `admin`: immer `true`.
3. Sonst `cms_load_role_capabilities($role)`: Standarddefinition + Overrides aus `cms_role_permissions`.
4. Plugins prüfen über `current_user_can('…')` (WordPress-kompatibler Wrapper) dieselbe Logik.

### Wichtig: Adminbereich nur für `admin`

`AdminRouter::renderAdminPage()` lässt nur `Auth::isAdmin()` (Rolle exakt `admin`) zu. Ein Editor oder Autor wird, unabhängig von seinen Capabilities, direkt auf die Startseite des Mitgliederbereichs umgeleitet (`/member/dashboard` bzw. `/member/profile`, `MemberRouter::memberHomePath()`). Ausnahme seit 4.1.6: die Seiten in `DelegatedAdminAccess::PAGES` (*Zahlungen* `payments.manage`, *Rechnungen* `invoices.view`, *EditorJS Block Vorlagen* `blocks.reusable`, *Webhooks* `webhooks.manage`, seit 4.4.0 *API-Integrationen* `api.manage`, seit 4.5.1 *Freigaben und Aufgaben* `content.review` und *Release-Pakete* `content.releases`) und die Einträge eigener Inhaltstypen (`edit_content_<typ>`, `manage_content_<typ>`) öffnen auch Rollen mit der jeweiligen Capability. Auf *Rechnungen* verlangen die Schreibaktionen seit 4.3.6 zusätzlich `invoices.manage` bzw. `manage_settings`. Feingranulare Rechte wirken daher auf:

- Member-Bereich und Plugin-Bereiche im Member-Dashboard,
- JSON-API (`/api/v1/…`, z. B. `/api/v1/admin/posts`) und Upload-Endpunkte (`/api/upload`, `/api/media`),
- Plugin-Funktionen, die `current_user_can()` (`CMS/includes/functions/redirects-auth.php`) verwenden.

Für Benutzer mit der Rolle `admin` kann kein Recht entzogen werden, `hasCapability()` liefert für `admin` immer `true`. Die Capability-Prüfungen in den Admin-Einstiegen (z. B. `manage_pages`, `edit_own_posts`) sind damit eine zusätzliche Absicherung für künftige oder angepasste Rollenmodelle.

### Verwandte Dokumente

[USERS.md](USERS.md) · [GROUPS.md](GROUPS.md) · [VIEW-AS.md](VIEW-AS.md) · [../../core/SECURITY.md](../../core/SECURITY.md) · [../../plugins/PLUGIN-DEVELOPMENT.md](../../plugins/PLUGIN-DEVELOPMENT.md)
