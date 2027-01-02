# 365CMS Projektdokumentation | Admin: API, AJAX und JSON-Endpunkte

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Status:** Stable

## English (summary)

Admin screens are classic server-rendered forms (Post/Redirect/Get). Asynchronous calls use a small set of JSON endpoints: the REST-style routes of `CMS/core/Routing/ApiRouter.php` (`/api/v1/…`, `/api/upload`, `/api/media`), the protected AI endpoints under `/admin/ai-*`, the admin shell endpoint `/admin/admin-ui` (sidebar preferences, site switch, system notices) and the post editor endpoint `/admin/post-editor-api` (autosave, revisions) added in 4.0.0, plugin AJAX calls to `/admin/plugins/<plugin>/<page>` and a few module-specific AJAX actions (media processing jobs, dashboard preferences). All of them rely on the session login, server-side capability checks and CSRF tokens; JavaScript is never an authorization boundary. API clients can optionally authenticate with `Authorization: Bearer <JWT>` when `JWT_SECRET` (at least 32 characters) is set; tokens are issued only to a logged-in session (`POST /api/v1/auth/token`, renewal via `POST /api/v1/auth/refresh`), see [../core/API-REFERENCE.md](../core/API-REFERENCE.md).

## Deutsch

### Endpunkte des `ApiRouter`

| Methode & Pfad | Zugriff | Zweck |
|---|---|---|
| `GET /api/v1/status` | öffentlich | `{"status":"ok"}`; die genaue Version (`"version"`) nur für angemeldete Administratoren |
| `GET /api/v1/pages` | angemeldet | Seitenliste/Suche (`CMS\Api`, Rate-Limit 60 Anfragen/60 s je IP) |
| `GET /api/v1/pages/:slug` | angemeldet | einzelne Seite |
| `POST /api/v1/analytics/web-vitals` | gleiche Herkunft | Core-Web-Vitals-Messung (Größen- und Rate-Limit, Antwort 204) |
| `GET /api/v1/admin/posts` | Admin + `edit_all_posts` | Beitragsliste: `page`, `limit` (5–100), `status` (`all`, `published`, `scheduled`, `draft`, `private`, `trash`), `sort` |
| `GET /api/v1/admin/pages` | Admin + `manage_pages` | Seitenliste: `page`, `limit`, `status`, `sort` |
| `GET /api/v1/admin/users` | Admin + `manage_users` | Benutzerliste: `page`, `limit`, `search`, `role`, `sort` |
| `GET /api/v1/admin/field-references` | Anmeldung + CSRF `custom_field_references` | Ziele für Verweisfelder im Editor: `field`, `q` |
| `GET /api/v1/admin/mail/logs` | Admin + `manage_settings` | Mail-Log: `page`, `limit` (10–200), `search`, `status` |
| `POST /api/v1/admin/mail/test` | Admin + CSRF `admin_mail_api` | Testmail |
| `POST /api/v1/admin/graph/test` | Admin + CSRF `admin_mail_api` | Microsoft-Graph-Verbindungstest |
| `POST /api/upload` | angemeldet + CSRF `media_action` (Feld `csrf_token` oder Header `X-CSRF-Token`) | allgemeiner Datei-Upload (`FileUploadService::handleUploadRequest()`); für Mitglieder mit Speicherkontingent (`CMS_MEMBER_UPLOAD_QUOTA_MB`, Standard 200 MB, seit 4.3.6 gemeinsam mit den Editor.js-Bildern unter `editorjs/user-<id>`, [media/MEDIA.md](media/MEDIA.md#upload-prüfung)) |
| `POST /api/v1/auth/token`, `POST /api/v1/auth/refresh` | angemeldete Session bzw. Refresh-Token, nur mit `JWT_SECRET` | JWT für API-Clients ([../core/API-REFERENCE.md](../core/API-REFERENCE.md)) |
| `GET\|POST /api/media` | Editor-Token `editorjs_media` | Editor.js-Bild-/Datei-Upload und Medienbibliothek (`EditorJsService::handleMediaApiRequest()`). Seit 4.3.1 (`EditorJsMediaPolicy`): Nicht-Admins (WYSIWYG-Profilfeld im Mitgliederbereich) nur `upload_image`/`fetch_image` bei eingeschalteten Mitglieder-Uploads, mit Typen und Größe der Mitglieder-Uploads, Ablage `uploads/editorjs/user-<id>/`, sowie `fetch_link`; `upload_file`, `upload_featured` und `list_images` nur Admins. Seit 4.6.1 laden auch Konten mit `content.editors` für `content_type` `post` oder `page` hoch, immer nach `<articles\|pages>/temp/user-<id>/`; `list_images` und `list_files` brauchen dort `manage_media`. Alle Editor.js-Uploads prüfen gegen *Medien → Einstellungen*. Seit 4.3.6: Bilder von Mitgliedern zählen zum Speicherkontingent (`code: upload.member_quota_exceeded`), `fetch_link` und `fetch_image` sind je Konto auf 30 Abrufe in 10 Minuten begrenzt (Administratoren 120, darüber 429), und Uploads liefern bei Datumsordnern den tatsächlichen Pfad |

Fehlerantworten sind JSON (`{"error":"…"}`) mit passendem HTTP-Status (401, 403, 404, 413, 422, 429, 500).

### Geschützte Admin-JSON-Endpunkte

| Pfad | CSRF-Aktion | Zweck |
|---|---|---|
| `POST /admin/ai-translate-editorjs` | `admin_ai_editorjs_translation` | KI-Übersetzung von Editor.js-Inhalten (blockweise) |
| `POST /admin/translation-service` | `admin_translation_service` | Übersetzungsdienst (DeepL, Google Translate) für die englische Ansicht; Antwort wie bei der KI-Übersetzung, gespeichert wird nichts |
| `POST /admin/link-suggestions` | `admin_link_suggestions` | Vorschläge für interne Links zum Text im Editor (4.4.2); nur mit Bearbeitungsrecht am Inhalt, gespeichert wird nichts |
| `POST /admin/content-notes-api` | `admin_content_notes` | Notizen und Aufgaben im Editor (4.5.1): `create`, `reply`, `update`, `resolve`, `reopen`, `delete`, `people`; nur mit Bearbeitungsrecht am Inhalt, sonst 404. JSON mit `Accept: application/json`, sonst 303 zurück in den Editor ([NOTES.md](pages-posts/NOTES.md)) |
| `POST /admin/accessibility-check` | `admin_accessibility_check` (Feld `accessibility_token`) | Text im Editor auf Barrieren prüfen (4.5.4), `accessibility_action`: `ignore`, `restore`; nur mit Bearbeitungsrecht am Inhalt, sonst 404. Gespeichert wird nur das Ausblenden ([ACCESSIBILITY-CHECK.md](pages-posts/ACCESSIBILITY-CHECK.md)) |
| `POST /admin/accessibility-report` | `admin_accessibility_check` | `action=step`: ein Schritt des Durchgangs über alle Inhalte, nur mit Adminrolle (4.5.4) |
| `POST /admin/list-views` | `admin_list_views` | Listenansichten (4.5.4): `columns`, `save`, `update`, `rename`, `share`, `unshare`, `delete`, `default`; nur für Listen, die das Konto öffnen darf, fremde Ansichten 404. Antwort 303 zurück in die Liste ([LIST-VIEWS.md](LIST-VIEWS.md)) |
| `POST /admin/ai-assist` | `admin_ai_assist` | KI-Hilfe im Editor eigener Inhaltstypen (4.4.3); auch für Rollen mit Recht und Kontingent, gespeichert wird nichts |
| `POST /admin/ai-generate-seo-metadata` | `admin_ai_seo_metadata` | KI-SEO-Metadaten |
| `POST /admin/media-edit-api` | `admin_media_edit` | Mediathek: `save` (Alternativtext, Fokuspunkt), `crop`, `replace`, `suggest_alt`; Capability `manage_media` |
| `POST /admin/error-report` | `admin_error_report` | Fehlerbericht speichern |
| `POST /admin/monitor-cron-runner` | `admin_system_cron_runner` | Cron direkt/Loopback aus dem Admin |

Diese Endpunkte senden `Cache-Control: private`, `X-Robots-Tag: noindex` und verlangen `POST`.

**Admin-Shell und Beitragseditor**, lesende Aktionen per `GET`, zustandsändernde nur per `POST` mit CSRF-Token (Feld `csrf_token`). Beide verlangen Anmeldung und `isAdmin()`, antworten mit JSON und `X-Robots-Tag: noindex, nofollow, noarchive`. Abgelaufene Tokens ergeben `403` mit `{"success":false,"code":"csrf"}`; das Frontend holt dann über `action=token` ein frisches Token und wiederholt den Aufruf einmal.

| Methode & Pfad | Zugriff / CSRF-Aktion | Zweck |
|---|---|---|
| `GET /admin/admin-ui?action=notices` | `read` + `manage_system` | Systemhinweise für den Sidebar-Footer (Cron-Fehler, Backup-Alter, Core-/Plugin-Updates, seit 4.3.0 unbestätigte Alarme); serverseitig 5 Minuten gecacht, Antwort mit `Cache-Control: private, max-age=300` |
| `GET /admin/admin-ui?action=token` | `read` | frisches Token für `admin_ui` |
| `GET /admin/admin-ui?action=commands` | Anmeldung und mindestens eine Seite der Verwaltung | seit 4.5.0: Seiten und Aktionen der Befehlspalette (`pages`, `actions`), auch für delegierte Rollen; `recent` = bis zu acht Kennungen wie `post:12` liefert deren aktuelle Titel. Nur Anfragen derselben Herkunft (`Sec-Fetch-Site`) |
| `GET /admin/admin-ui?action=command_search&q=…` | wie `commands` | seit 4.5.0: Beiträge, Seiten, eigene Einträge und Wissensdatenbank nach Titel, Adresse oder `#Nummer`; 2 bis 80 Zeichen, fünf Treffer je Typ, 60 Anfragen je Minute und Konto (danach 429) |
| `POST /admin/admin-ui` `action=prefs` | `read` + `admin_ui` | Sidebar-Zustand je Benutzer speichern: `sidebar_collapsed` (0/1) und/oder `groups` (JSON `{id: bool}`) |
| `POST /admin/admin-ui` `action=switch_site` | `read` + `admin_ui` | Site-Kontext wechseln (`site` = Schlüssel aus `AdminSiteContextService`) |
| `GET /admin/post-editor-api?action=revisions` | `posts.view` oder Bearbeiten-Capability | Revisionsliste eines Beitrags (`post_id`) |
| `GET /admin/post-editor-api?action=compare` | wie oben | Revision (`revision_id`) gegen ihre Vorgängerversion |
| `GET /admin/post-editor-api?action=draft_compare` | wie oben | Arbeitsfassung (`post_id` für Beiträge, sonst `content_type`, `content_id` und bei Sprachfassungen `content_locale`) gegen die veröffentlichte Fassung (4.5.0) |
| `POST /admin/post-editor-api` `action=draft_preview` | Recht am Inhalt | leitet mit 303 auf eine kurzlebige Vorschau der Arbeitsfassung um (4.5.0): `content_type`, `content_id`, `content_locale`, `locale` (`de` oder `en`); sonst 404 mit Text. Für Einträge eigener Inhaltstypen auch ohne Admin-Rolle |
| `GET /admin/post-editor-api?action=token` | wie oben oder `manage_pages`, nur gleiche Herkunft | frisches Token für `admin_post_editor` |
| `POST /admin/post-editor-api` `action=autosave` | `edit_all_posts`, `edit_own_posts` oder `posts.edit` + `admin_post_editor` | Autosave ([POSTS.md](pages-posts/POSTS.md#revisionen-und-autosave)) |
| `POST /admin/post-editor-api` `action=restore` | wie oben | Revision wiederherstellen (legt eine neue Revision an); mit `target=draft` in die Arbeitsfassung laden (4.5.0), dazu `draft_version`, `draft_read` und `edit_session` aus dem Formular |
| `POST /admin/post-editor-api` `action=lock_ping`, `lock_takeover`, `lock_release` | Bearbeiten-Recht für den Beitrag bzw. `manage_pages` + `admin_post_editor` | Bearbeitungssperre verlängern, übernehmen, freigeben ([POSTS.md](pages-posts/POSTS.md#gleichzeitiges-bearbeiten)) |
| `POST /admin/post-editor-api` `action=block_preview` | Bearbeiten-Capability für Beiträge oder `manage_pages` + `admin_post_editor` | Server-Vorschau eines Core-Blocks aus der `EditorJsBlockRegistry` (Felder `type`, `data` und `tunes` als JSON, höchstens 64 bzw. 8 KB): Der Server bereinigt die Daten mit dem Sanitizer des Blocks und rendert im Kontext `preview`, Antwort `{"success":true,"html":"…"}`. Unbekannter Typ `404`, zu groß `413`, kein gültiges JSON `422`. Im Browser über `window.CMSBlockPreview.render(type, data, tunes)` ([../assets/js/README.md](../assets/js/README.md)) |

Die Plugin-Zuweisung (`/admin/plugin-assignment`, `manage_settings`, CSRF `admin_plugin_assignment`) ist ein klassisches Formular mit PRG, kein JSON-Endpunkt.

### AJAX innerhalb von Admin-Seiten

- **Plugin-Seiten:** Requests mit `X-Requested-With: XMLHttpRequest` an `/admin/plugins/<plugin>/<seite>` rufen den Plugin-Callback ohne Layout auf; Exceptions ergeben `500` mit `{"success":false,"error":"…"}`.
- **Medien:** Verarbeitungsjobs (`start_/process_/cancel_media_processing_job`) werden per Fetch an `/admin/media` gesendet.
- **Editor:** Medienupload über `/api/media`, Übersetzung/SEO über die KI-Endpunkte; Token werden als Template-Variablen (`editorMediaToken`, `aiTranslationToken`, `aiSeoMetadataToken`) in die Seite gegeben. Der Beitragseditor nutzt zusätzlich `/admin/post-editor-api` (Token `postEditorApiToken`).

### Regeln für eigene Endpunkte

1. Zugriff serverseitig prüfen (`Auth::isAdmin()`, `hasCapability()`), nie nur im JavaScript.
2. Zustandsändernde Requests nur per `POST` und mit CSRF-Token (`Security::verifyToken($token, '<aktion>')`).
3. Eingaben normalisieren (Allowlists, Längen, Typen); keine Rohwerte in SQL, nur Prepared Statements.
4. Antworten als JSON mit `Content-Type: application/json; charset=utf-8`, Fehler mit sinnvollem Status.
5. Keine Secrets, Tokens oder personenbezogenen Daten in Antworten oder Logs.
6. JavaScript als externe Datei unter `CMS/assets/js/` (CSP); Daten über `data-*`-Attribute oder JSON-Skriptblöcke mit Nonce übergeben.

### Verwandte Dokumente

[PANEL-INTEGRATION.md](PANEL-INTEGRATION.md) · [../core/API-REFERENCE.md](../core/API-REFERENCE.md) · [../core/SECURITY.md](../core/SECURITY.md)
