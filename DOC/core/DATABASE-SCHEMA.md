# 365CMS Projektdokumentation | Core: Datenbank & Schema

> **Stand:** 2027-01-02 | **Version:** 4.6.1 | **Schema:** `v38` | **Status:** Stable

## English (summary)

365CMS stores its data in MySQL 5.7 or later or in MariaDB, accessed through the PDO wrapper `CMS\Database`. Every table name starts with `DB_PREFIX` (default `cms_`); tables use InnoDB and `utf8mb4_unicode_ci`. The base schema (159 tables) is defined once in `SchemaManager::getSchemaQueries()`: 44 core tables, 2 admin tables and the 30 feature tables of `SchemaManager::FEATURE_TABLES` (v25), 14 tables of v26, 28 Community tables of v27, the alert table `alert_state` of v28 (4.3.0) and, since v29 (4.3.6), `spam_blacklist` and `monitoring_trends`, which were previously only created on demand, and since v30 (4.4.0) `custom_field_groups`, `custom_fields`, `content_types`, `content_entries`, `content_entry_revisions`, `content_translations`, `content_translation_revisions`, `link_targets`, `link_usages`, `content_edit_locks`, `api_clients` and `api_client_usage`, since v31 (4.5.0) `content_drafts`, since v32 (4.5.1) `content_notes`, `content_note_mentions`, `content_approval_stages`, `content_approval_runs`, `content_approvals`, `content_releases` and `content_release_items`, since v33 (4.5.2) `upload_invitations`, `upload_submissions` and `upload_files`, since v34 (4.5.3) `downloads_images`, `downloads_sources`, `downloads_source_items`, `downloads_source_releases` and `downloads_source_runs`, since v35 (4.5.4) `admin_list_views`, `accessibility_checks`, `accessibility_findings`, `view_as_sessions` and `view_as_requests`, since v37 (4.6.1) `role_content_rules`, `role_content_rule_categories`, `access_rules` and `access_rule_conditions`, and since v38 (4.6.2) `trial_uses`. Schema v30 also adds the column `custom_fields_json` to `posts`, `pages`, their revision tables, `downloads_items` and `kb_entries`; schema v31 adds `source` to the four revision tables and `draft` and `locale` to `content_preview_links`; schema v34 adds `cover_texts_json` and `cover_source_url` to `downloads_items` and `image_media` to `downloads_terms`; schema v36 (4.6.0) adds no table but `einvoice_format`, `einvoice_version`, `xml_path` and `xml_sha256` to `invoices`; schema v37 (4.6.1) adds `access_rule_id` to `posts`, `pages`, `content_entries` and `post_categories`; schema v38 (4.6.2) adds `access_after_days` and `access_for_days` to `posts`, `pages` and `content_entries`, `access_since` and `paused_at` to `user_subscriptions`, `plan_since` to `user_groups` and `trial_days` to `subscription_plans`. The one-time step `capabilities_v28` grants the right `manage_alerts` to `admin` and copies `security_alerts.last_sent` into `alert_state`, so the security mail cooldown survives the update. Schema v29 adds three indexes (author archive, comment list, tag archive), the column `post_tag_rel.sort_at` and four one-time data steps: `published_at` for published posts, tags from the free-text column `posts.tags` into `post_tags`/`post_tag_rel`, `sort_at`, and replacing raw PHP session IDs in `page_views` and `core_web_vitals` with a keyed hash. On tables above 5,000 rows these indexes and steps run only in the explicit database update, never in a web request. A fresh installation creates every table from that list. Existing installations are brought up to date by `MigrationManager` (once per schema version) and by an idempotent runtime check. The database update (*Updates* or `update.php`) repairs the schema, verifies it against the integrity lists `REQUIRED_COLUMNS`, `REQUIRED_COLUMN_DEFINITIONS` and `REQUIRED_INDEXES`, and only then records the new version. Since 4.3.0 it runs under the job lock `schema` and writes an audit entry. Since 4.3.3 the automatic migration on first open, a restore and the repair actions under *Website-Zustand → Diagnose (Datenbank)* use the same lock, so they never run at the same time; an automatic migration that finds the lock held is skipped and a later request catches up. A few tables (redirects, menus, cookie consent and others) are created on demand by their services. None of these steps deletes content.

## Deutsch

### Auf einen Blick

| Thema | Festlegung |
|---|---|
| Datenbank | MySQL ab 5.7 oder MariaDB; die Vorprüfung vor Updates sperrt ältere Versionen |
| Zugriff | `CMS\Database`: PDO mit nativen Prepared Statements, Fehler als Exception |
| Tabellen | 159 im Schema `v38`, dazu einige bedarfsweise angelegte Tabellen |
| Präfix | `DB_PREFIX` aus `config/app.php`, Standard `cms_`. Diese Seite nennt Tabellen ohne Präfix |
| Engine und Zeichensatz | InnoDB, `utf8mb4` mit der festen Kollation `utf8mb4_unicode_ci` (nicht der Standard des Servers) |
| Zeitwerte | `DATETIME` in Ortszeit der Website, `TIMESTAMP` rechnet die Datenbank um. Welche Spalten Ortszeit und welche UTC enthalten, steht in `SiteTimeZone::LOCAL_COLUMNS` und `OTHER_COLUMNS`; UTC schreiben unter anderem Community, `alert_state` und `payment_events` |
| Schemastand | Code: `SchemaManager::SCHEMA_VERSION` und `MigrationManager::SCHEMA_VERSION` (beide `v38`); Datenbank: Option `db_schema_version` |

### Datenbankschicht (`CMS\Database`)

| Methode | Zweck |
|---|---|
| `Database::instance()`, `get_instance()` | Singleton. Verbindet sich mit `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` und `DB_CHARSET` und ruft danach `SchemaManager::createTables()` auf |
| `prepare($sql)`, `execute($sql, $params)` | parametrisierte Abfragen; `LIMIT` und `OFFSET` werden als Ganzzahl gebunden |
| `query($sql)` | nur für vertrauenswürdiges SQL ohne Parameter |
| `get_row()`, `get_var()`, `get_results()`, `get_col()` | Lesehelfer im Stil von WordPress, Zeilen als Objekte |
| `fetchAll()`, `fetchOne()`, `exec()` | statische Kurzformen, Zeilen als Array |
| `insert($table, $data)`, `update($table, $data, $where)`, `delete($table, $where)` | Schreibhelfer; Tabellenname ohne Präfix, Bezeichner werden geprüft |
| `insert_id()`, `lastInsertId()` | ID der zuletzt eingefügten Zeile |
| `affected_rows()` | Zeilenzahl der letzten über `execute()`, `query()`, `insert()`, `update()` oder `delete()` (auch `Database::exec()`) ausgeführten Anweisung; läuft ein `SELECT` über `execute()` oder `query()`, gilt danach dessen `rowCount()`. Seit 4.3.6 auch nach `execute()`, `query()` und `delete()`; bis 4.3.5 galt dort noch der Wert des letzten `insert()`/`update()`. `get_row()`, `get_var()`, `get_results()`, `get_col()`, `fetchAll()` und `fetchOne()` ändern den Wert nicht. Für Statements aus `prepare()` das `rowCount()` des Statements verwenden |
| `getPrefix()`, `prefix($table)` | Präfix bzw. vollständiger Tabellenname |
| `prefixedTableNames()`, `Database::prefixLikePattern()`, `Database::hasTablePrefix()` | seit 4.3.6: Tabellen dieser Installation. Das LIKE-Muster maskiert `_` und `%` im Präfix (für `LIKE ? ESCAPE '!'`), jede Zeile wird zusätzlich exakt geprüft. Ein unmaskiertes `cms_%` traf auch `cms2_posts` oder `cmsold_users` einer anderen Installation |
| `Database::escapeLike($wert)` | seit 4.3.6: maskiert `!`, `%` und `_` für `LIKE ? ESCAPE '!'`; wirkt unabhängig vom `sql_mode` |
| `tableExists()`, `columnExists()`, `flushSchemaCache()` | Schemaprüfungen. Positive Ergebnisse bleiben für den Request im Speicher; `CREATE`, `ALTER`, `DROP` und `RENAME` über diese Klasse leeren ihn. Seit 4.3.6 merkt sich der Web-Request die Ergebnisse zusätzlich in `cache/db_runtime_exists_<präfix><hash>.flag` (je Datenbank, Präfix und Schemastand): Treffer eine Stunde, Fehlanzeigen fünf Minuten. DDL über diese Klasse verwirft die Einträge der betroffenen Tabelle und alle Fehlanzeigen, `flushSchemaCache()` und die Schemareparatur (`SchemaManager::clearFlag()`) die ganze Datei. Die Verbindung ist ein `CMS\Db\SchemaTrackingPdo`: `CREATE`/`ALTER`/`DROP`/`RENAME` über `getPdo()->exec()`, `query()` oder `prepare()` verwerfen die Einträge genauso. Das gilt auch auf der Konsole und im Cron: Dort wird der Cache nie gelesen (Konsole und Cron fragen immer `information_schema`), aber DDL und `flushSchemaCache()` bereinigen dieselbe Datei, die Web-Requests lesen. `backup:restore` bzw. jede Wiederherstellung über `BackupService` und eine Neuinstallation (Installer, auch `cache/db_runtime_*.flag`) verwerfen den Cache ebenfalls. Fehlanzeigen eines Requests gelten erst ab dem nächsten; ein Request, dessen `information_schema`-Abfrage vor einer Bereinigung durch einen anderen Prozess begann, schreibt sein Ergebnis nicht zurück (Zeitpunkt `_flushed` in der Datei). Nach Schemaänderungen über eine eigene Verbindung oder außerhalb des CMS (z. B. phpMyAdmin) `Database::flushSchemaCache()` aufrufen – im Web-Request wie auf der Konsole – oder `cli.php schema:update` bzw. die Schemareparatur (`SchemaManager::clearFlag()`) ausführen. „Cache leeren“ (`cache:clear`, Admin-Leiste) leert nur den Seiten- und Objekt-Cache, nicht `cache/db_*.flag`; ohne einen der genannten Schritte gilt der alte Stand höchstens eine Stunde (vorhandene) bzw. fünf Minuten (fehlende Tabellen und Spalten) |
| `runSchemaOnce($key, $sourceFile, $callback, $variant)` | Schemaprüfung eines Dienstes nur einmal je Codestand: Die Flag-Datei unter `cache/` enthält einen Hash der Quelldatei. Wirft der Callback oder liefert er `false`, läuft die Prüfung beim nächsten Request erneut. `forgetSchemaOnce($key)` (seit 4.3.4) löscht die Flags eines Schlüssels, z. B. nach einer Wiederherstellung (`stored_secrets`) |
| `repairTables()` | Reparatur für das Datenbank-Update: Flag-Dateien löschen, Tabellen anlegen, Migrationen erzwingen; Rückgabe sind die fehlgeschlagenen Schritte |
| `sessionTimeZoneDeviation()` | Abweichung von `NOW()` gegenüber der Uhrzeit von PHP in Minuten (0 = exakt) |
| `isConnectionLost($e)` | erkennt eine abgerissene Verbindung (Fehler 2006, 2013, 4031, 1927) |
| `getPdo()`, `getConnection()` | direkter PDO-Zugriff für Sonderfälle |

**`sql_mode` und LIKE (seit 4.3.6).** Der Init-Befehl jeder Verbindung (`Database::sessionInitCommand()`) setzt den Zeichensatz und nimmt `NO_BACKSLASH_ESCAPES` aus dem `sql_mode` der Sitzung; die übrigen Modi (z. B. strikte Modi des Servers) bleiben. Grund: `cms_escape_like()`, `PDO::quote()` und die Dumps der Sicherung maskieren mit Backslash. Steht `NO_BACKSLASH_ESCAPES` in der Serverkonfiguration, wirkte unter MySQL ein Suchbegriff mit `%` oder `_` sonst als Platzhalter. Eigene Verbindungen (Plugins mit eigenem PDO) und Abfragen, die unabhängig vom Modus gleich wirken sollen, nutzen `cms_escape_like($wert, '!')` bzw. `Database::escapeLike($wert)` mit `LIKE ? ESCAPE '!'`; `cms_escape_like($wert)` ohne zweites Argument maskiert wie bisher mit Backslash.

**Fehler.** Scheitert die Verbindung, wirft `Database` eine `RuntimeException` ohne Zugangsdaten und schreibt den bereinigten Grund ins Fehlerprotokoll. Im Debug-Modus erfasst `Debug::query()` jede Abfrage mit ihrer Laufzeit.

**Zeitzone der Website (seit 4.4.0).** `Services\SiteTimeZone::apply()` setzt am Anfang jedes Requests die Zone aus der Einstellung `timezone`; ist sie ungültig, gilt die Zone aus `config/app.php`. Die Option `timezone_applied` nennt die Zone, in der die `DATETIME`-Spalten gespeichert sind (fehlt sie: `config/app.php`). Weicht die Einstellung davon ab, rechnet das CMS die Spalten unter einer Sperre in einer Transaktion um, damit alle Zeitpunkte gleich bleiben; gelingt das nicht, gilt die bisherige Zone weiter. Rechnungsdaten bleiben unverändert.

**Zeitzone.** Jede Verbindung setzt `time_zone` auf den Versatz von PHP (`date('P')`), damit `NOW()` und `CURRENT_TIMESTAMP` zu den Zeitvergleichen in PHP passen (Rate-Limits, Firewall, Mail-Warteschlange). Ändert sich der Versatz während eines langen Laufs (Zeitumstellung in Cron oder Warteschlange), setzt die nächste Anweisung die Zone neu. Eine Zone, die eine andere Stelle bewusst gesetzt hat (die Datenbank-Sicherung schreibt mit `+00:00`), bleibt. MariaDB nimmt Versätze nur von −12:59 bis +13:00 an. Für Zonen darüber (Pacific/Kiritimati, Pacific/Chatham im Südsommer) nutzt die Verbindung die benannte Zone, wenn die Zeitzonentabellen des Servers geladen sind (`mariadb-tzinfo-to-sql`), sonst den nächsten zulässigen Versatz. Die verbleibende Abweichung nennen das Fehlerprotokoll und die Systeminformation im Admin.

**Verbindungsabbruch.** War die Verbindung mindestens 5 Sekunden ungenutzt, prüft `Database` sie vor der nächsten Anweisung und baut sie bei Bedarf neu auf. Bricht eine Anweisung mit „server has gone away“ ab, läuft sie einmal auf einer neuen Verbindung. Beides gilt nur außerhalb einer Transaktion: Eine abgerissene Transaktion hat der Server verworfen, der Fehler geht an den Aufrufer. Wer `getPdo()` lange in einer Eigenschaft hält, behält nach einem Neuaufbau die alte Verbindung; die Verbindung deshalb je Arbeitsschritt neu holen.

### Wie das Schema entsteht und aktuell bleibt

Die Definition jeder Tabelle steht nur einmal in `SchemaManager::getSchemaQueries()`. Neuinstallation, Migration, Laufzeitprüfung und Datenbank-Update verwenden dieselben Anweisungen (`CREATE TABLE IF NOT EXISTS`, `ALTER TABLE … ADD`) und ändern keine vorhandenen Inhalte.

| Weg | Auslöser | Ablauf |
|---|---|---|
| Neuinstallation und erster Request | Flag-Datei `cache/db_schema_v38.flag` fehlt | `createTables()`: alle Anweisungen aus `getSchemaQueries()`, danach `MigrationManager::run()`, Laufzeitprüfung und Standard-Admin, zuletzt die Flag-Datei |
| Jeder weitere Request | Flag-Datei vorhanden | nur die Laufzeitprüfung, und die nur, wenn `cache/db_runtime_schema_v38_<hash>.flag` fehlt. Der Hash stammt aus `SchemaManager.php`, ein neuer Codestand löst also genau einen Lauf aus |
| Migration | `db_schema_version` liegt unter der Zielversion | `MigrationManager::run()` führt die `ALTER`-Schritte bis zur Zielversion aus und speichert danach die Version |
| Datenbank-Update | *Updates* oder `update.php` | Reparatur, Integritätsprüfung, Versionsstände schreiben (siehe unten) |

**Standard-Admin.** Gibt es kein Konto mit der Rolle `admin`, legt `createTables()` den Benutzer `admin` mit einem Zufallspasswort an und schreibt es nach `logs/admin-credentials.txt` (Rechte 0600). Die Datei nach der ersten Anmeldung löschen. Seit 4.3.4 schreibt nur der Prozess die Datei, dessen `INSERT` gelungen ist; die UNIQUE-Schlüssel auf `username` und `email` schließen gleichzeitige Prozesse auch über mehrere Knoten aus. Scheitert das `INSERT` (Konto existiert schon), steht im PHP-Fehlerprotokoll „Default admin not created“, und es entsteht keine Datei. Die Datei wird atomar geschrieben (Temp-Datei mit 0600, dann `rename()`). Der Installer hält in Schritt 5 die Sperre `schema`, damit gleichzeitige Requests hier keinen zweiten Admin anlegen.

**Migration.** `MigrationManager` vergleicht `db_schema_version` mit `MigrationManager::SCHEMA_VERSION`. Einen höheren oder unbekannten Stand überschreibt er nie, denselben Stand nur bei einer ausdrücklichen Reparatur. Die Version wird auch nach einem gescheiterten Schritt gespeichert, sonst liefe der ganze Durchlauf bei jedem Request erneut. Die Fehler stehen dann in der Option `db_migration_failures`, bis ein fehlerfreier Lauf sie löscht; das Datenbank-Update meldet sie.

**Sperre (seit 4.3.3).** Migration, Tabellenanlage (`createTables()`) und Laufzeitprüfung laufen nur unter der Betriebssperre `schema` (`MigrationManager::runUnderSchemaLock()`), dieselbe wie Datenbank-Update und Wiederherstellung. Ohne ausstehende Migration bleibt es bei einem `SELECT` ohne Sperrdatei. Hält ein anderer Prozess die Sperre, überspringt die automatische Migration diesen Request (keine Flag-Datei; ein späterer holt sie nach), eine ausdrückliche Reparatur meldet „läuft bereits“. Hält der eigene Prozess sie schon (Datenbank-Update, Diagnose), läuft sie direkt. Ist die Sperrdatei nicht anlegbar, läuft die Migration wie bis 4.3.2 ohne Sperre und schreibt eine Zeile ins PHP-Fehlerprotokoll. `CMS_SCHEMA_BOOTSTRAP_LOCK` = false in `config/app.php` schaltet die Sperre nur für die automatische Migration ab. Seit 4.3.4 nehmen auch `OPTIMIZE TABLE` und `REPAIR TABLE` die Sperre (*Einstellungen → Performance → Datenbank*, *Website-Zustand → Diagnose (Datenbank)*, `SystemService::optimizeTables()`/`repairTables()`, `StatusService::repairDatabase()`/`cleanupOverhead()`, gemeinsamer Helfer `MigrationManager::acquireSchemaLockForAction()`), ebenso Schritt 5 des Installers.

**Laufzeitprüfung** (`ensureRuntimeSchema()`). Sie gleicht ältere Installationen an:

- legt fehlende Tabellen an, die frühere Versionen erst bei Bedarf erzeugten (`password_resets`, `site_tables`, `ai_quota_usage`, `orders`), und alle Tabellen aus `FEATURE_TABLES`, `FEATURE_TABLES_V26`, `FEATURE_TABLES_V27`, `FEATURE_TABLES_V28`, `FEATURE_TABLES_V29` und `FEATURE_TABLES_V30`; führt die einmaligen Rechte-Schritte `capabilities_v27` und `capabilities_v28` aus, falls ihr Marker fehlt, und die Datenübernahmen von v29, soweit die Tabellen klein genug sind (siehe Schema v29);
- ergänzt Spalten, die der Code liest, aber ältere Schemawege nicht anlegten (u. a. Slugs und Beschreibungen der Kategorien und Schlagwörter, Bearbeitung von Kommentaren, Papierkorb-Spalten, Spalten der Bestellungen und des Audit-Protokolls);
- stellt `posts.status` von einem `ENUM` auf `VARCHAR(20)` um und Schlagwörter in Beiträgen und Revisionen auf `TEXT`;
- legt die generierten Sprachspalten von `posts` an (Option `posts_locale_columns`);
- gleicht `REQUIRED_COLUMN_DEFINITIONS` und `REQUIRED_INDEXES` an: fehlende Indizes werden angelegt, ein gleichnamiger Index mit anderen Spalten ersetzt. Ausnahme seit v29: Die Indizes aus `Services\Schema\SchemaV29::DEFERRED_INDEXES` entstehen im Web-Request nur auf Tabellen bis 5 000 Zeilen, sonst erst im Datenbank-Update;
- entfernt doppelte Indizes, aber nur, wenn ein anderer vollständiger Index dieselben führenden Spalten abdeckt.

#### Datenbank-Update (`DatabaseUpdateRunner`)

`getStatus()` liefert installierte und Zielversion von Core und Schema, ob ein Update nötig ist, ob ein Downgrade vorliegt und die Liste der fehlenden Schemateile. `run()` arbeitet in dieser Reihenfolge:

1. Ist die Datenbank neuer als der Code (Core- oder Schemaversion), bricht der Lauf ohne Änderung ab.
2. Seit 4.3.0 läuft das Update unter der Sperre `schema`. Admin, `update.php` und Konsole migrieren so nie gleichzeitig; seit 4.3.3 auch nicht neben einer Wiederherstellung (Meldung „Eine Wiederherstellung läuft bereits seit …“), der automatischen Migration oder einer Tabellenreparatur der Diagnose. Bei belegter Sperre endet der Lauf mit `error_code` `lock_active`, bei einer nicht anlegbaren Sperrdatei mit `lock_unavailable`.
3. `Database::repairTables()` löscht die Flag-Dateien und führt Tabellenanlage, Migration und Laufzeitprüfung erneut aus. Ein gescheiterter Migrationsschritt lässt das Update scheitern. Dieser Weg baut seit v29 auch die Indizes auf großen Tabellen und führt die zurückgestellten Datenübernahmen aus, in Stapeln und ohne PHP-Zeitlimit (`set_time_limit(0)`); auf großen Installationen kann das einige Minuten dauern. Dafür am besten die Konsole nutzen (`schema:update --backup`).
4. `missingSchemaElements()` muss danach leer sein.
5. Erst dann schreibt der Lauf `installed_cms_version`, `installed_cms_updated_at`, `installed_cms_schema_version` und `db_schema_version`, trägt das Update in die Update-Historie ein und schreibt den Audit-Eintrag `system.schema.updated` (`info`).

Scheitert ein Schritt, bleibt die Installationsversion unverändert und das Update ausstehend. Seit 4.3.0 schreibt der Lauf dann einen Fehler in den Log-Kanal `schema`, den Audit-Eintrag `system.schema.update_failed` (`critical`) und löst den Hook `cms_schema_update_failed` mit dem Klassennamen der Exception aus (Alarm `schema.failed`, `critical`); ein gelungener Lauf löst `cms_schema_updated` aus und entwarnt den Alarm. Der stündliche Prüfer `schema.pending` bewertet seit 4.3.3 `getStatus()` mit derselben Regel wie `status`, `schema:status` und die Vorprüfung (`DatabaseUpdateRunner::updateState()`: `downgrade`, `pending` oder `current`). Er meldet also auch eine Installationsversion hinter dem Code bei aktuellem Schema, ein unvollständiges Schema und einen Downgrade ([MONITORING.md](../admin/system-settings/MONITORING.md#prüfer)).

**Integritätsprüfung** (`missingSchemaElements()`, drei Abfragen auf `information_schema`):

| Meldung | Bedeutung |
|---|---|
| `table:<tabelle>` | eine Tabelle aus `FEATURE_TABLES`, `FEATURE_TABLES_V26`, `FEATURE_TABLES_V27`, `FEATURE_TABLES_V28`, `FEATURE_TABLES_V29` oder `REQUIRED_COLUMNS` fehlt |
| `column:<tabelle>.<spalte>` | eine Pflichtspalte aus `REQUIRED_COLUMNS` fehlt |
| `column:<tabelle>.<spalte> (Kommentar/Kollation)` | Kommentar oder Kollation weicht von `REQUIRED_COLUMN_DEFINITIONS` ab (derzeit `notifications.group_key` und `notifications.event_count`) |
| `index:<tabelle>.<index>` | ein Index aus `REQUIRED_INDEXES` fehlt oder hat andere Spalten |
| `column:posts.status (VARCHAR(20))` | die Statusspalte der Beiträge ist noch ein `ENUM` |
| `option:capabilities_v27` | der einmalige Rechte-Schritt der Community fehlt |
| `option:capabilities_v28` | der einmalige Schritt von v28 fehlt (Recht `manage_alerts`, Übernahme von `security_alerts.last_sent`) |
| `datetime:posts.published_at` und weitere aus `SchemaV30::COLUMNS` | die Umstellung auf `DATETIME` steht aus, weil die Tabelle mehr als 5 000 Zeilen hat, oder ist abgebrochen; das Datenbank-Update holt sie nach |
| `option:content_area_rules_used`, `option:content_access_rules_used` (v37), `option:content_access_schedules_used` (v38) | der Merker passt nicht zu den Regeln in den Tabellen; das Datenbank-Update setzt ihn neu |
| `option:schema_v29_published_at`, `option:schema_v29_legacy_tags`, `option:schema_v29_tag_sort_at`, `option:schema_v29_visitor_keys` | eine Datenübernahme von v29 steht noch aus (beim ersten Request zurückgestellt, weil die Tabelle mehr als 5 000 Zeilen hat, oder gescheitert); das Datenbank-Update holt sie nach |
| `migration:<n> Schritt(e) fehlgeschlagen` | der letzte Migrationslauf hatte Fehler (`db_migration_failures`) |
| `schema:unreadable` | `information_schema` war nicht lesbar |

`REQUIRED_INDEXES` enthält derzeit `notifications.idx_user_group`, `community_topics.idx_community_topics_unanswered_all` und `idx_community_topics_solved`, `posts.idx_posts_status_views` und `idx_posts_created`, `users.idx_users_status`, `idx_users_created` und `idx_users_last_login`, `form_submissions.idx_form_submissions_created`, seit v28 `alert_state.idx_open` und `idx_source` sowie seit v29 `posts.idx_posts_author_status_published`, `comments.idx_comments_post_status_date`, `post_tag_rel.idx_post_tag_rel_tag_sort` und `media.idx_media_filepath`. Präfixlängen langer Textspalten (`media.filepath(191)`) stehen in `SchemaManager::INDEX_PREFIX_LENGTHS`; verglichen wird nur der Spaltenname. Dazu meldet die Integritätsprüfung die beiden Indizes je Sprache aus `SchemaV29::LOCALE_INDEXES` (`index:posts.idx_posts_author_locale_de`, `…_en`), sobald die generierten Spalten `has_locale_de` und `has_locale_en` existieren; sie stehen nicht im CREATE, weil die Laufzeitprüfung diese Spalten erst nachträgt.

### Tabellen

Die Spalten stehen in der Reihenfolge der Definition. Typen, Standardwerte und Indizes stehen in `SchemaManager::getSchemaQueries()`. Spalte „Schema“: *Basis* = schon vor v25 vorhanden, sonst die Schema-Version, mit der die Tabelle kam.

#### Benutzer, Rollen und Anmeldung

| Tabelle | Spalten | Zweck | Schema |
|---|---|---|---|
| `users` | id, username, email, password, display_name, role, status, created_at, updated_at, last_login, password_changed_at | Konten: Anmeldename, E-Mail, bcrypt-Hash, Rolle, Status. `password_changed_at` misst das Passwort-Alter für die Richtlinie (`NULL` = ab `created_at`) | Basis |
| `user_meta` | id, user_id, meta_key, meta_value | Zusatzwerte je Konto, eindeutig je `user_id` und `meta_key`; sicherheitsrelevante Schlüssel siehe unten | Basis |
| `roles` | id, name, display_name, description, capabilities, member_dashboard_access, sort_order, created_at, updated_at | Rollen mit Capabilities (JSON), Zugang zum Mitgliederbereich und Reihenfolge; Abweichungen je Recht stehen in `role_permissions` | Basis |
| `sessions` | id, user_id, ip_address, user_agent, payload, created_at, last_activity, expires_at | Serverseitige Sitzungen. `id` ist der SHA-256-Hash der Session-ID, nie die ID selbst; `Auth` legt die Zeile bei der Anmeldung an, aktualisiert sie höchstens alle 5 Minuten und entfernt sie bei Abmeldung und Passwortwechsel | Basis |
| `passkey_credentials` | id, user_id, credential_id, public_key, sign_count, aaguid, attestation_fmt, name, created_at, last_used_at, user_verified | Passkeys (WebAuthn) je Konto, `credential_id` eindeutig. `user_verified` = 1 zählt beim MFA-Zwang | Basis |
| `password_resets` | id, email, token, expires_at, created_at | Token zum Zurücksetzen des Passworts (eindeutig) mit Ablaufzeit | Basis |
| `password_history` | id, user_id, password_hash, created_at | Frühere bcrypt-Hashes für die Wiederverwendungssperre der Passwort-Richtlinie | v26 |
| `user_identities` | id, user_id, provider, tenant_id, subject, email_at_link, provisioned, linked_at, last_login_at | SSO-Bindungen (Entra ID): eindeutig über `provider`, `tenant_id` und `subject` (`oid`), nie über Benutzername oder E-Mail; keine Tokens | v26 |
| `login_attempts` | id, username, ip_address, action, attempted_at | Versuche für die Rate-Limits (Anmeldung, Verzögerung je Konto, Registrierung, E-Mail-Änderung). Längere Aktionen und Kennungen werden gekürzt bzw. gehasht | Basis |
| `failed_logins` | id, username, ip_address, attempted_at, user_agent | Derzeit ungenutzt; Fehlversuche stehen in `login_attempts`, Alarme lesen das Audit-Log | Basis |
| `blocked_ips` | id, ip_address, reason, expires_at, permanent, created_at, updated_at | Derzeit ungenutzt; Sperren stehen in den Firewall-Regeln | Basis |
| `user_groups` | id, name, slug, description, role_id, plan_id, is_active, created_at, updated_at, plan_since | Benutzergruppen mit zugeordneter Rolle und zugeordnetem Paket; `plan_since` (v38) nennt, seit wann das Paket zugeordnet ist, NULL heißt unbekannt | Basis |
| `user_group_members` | id, user_id, group_id, joined_at | Gruppenmitgliedschaften, eindeutig je Konto und Gruppe | Basis |
| `admin_list_views` | id, site_id, user_id, list_key, name, is_shared, state_json, created_at, updated_at | Gespeicherte Listenansichten (4.5.4), je Website, Konto, Liste und Name eine. `state_json` enthält Filter, Sortierung und Spalten; eine Ansicht gibt keine Rechte. Geteilte Ansichten (`is_shared`) bleiben ohne `user_id`, wenn das Konto gelöscht wird | v35 |
| `view_as_sessions` | id, admin_id, admin_name, target_id, reason, started_at, expires_at, ended_at, end_reason | Protokoll „Als Benutzer ansehen“: wer (`admin_id`, `admin_name`) wann welches Konto mit welchem Grund angesehen hat. `ended_at` leer: bis `expires_at` offen. Alte Ansichten löscht die Aufbewahrungsregel `view_as_sessions` | v35 |
| `view_as_requests` | id, view_id, requested_at, method, path, result | Aufrufe je Ansicht; `path` ohne Abfragewerte, bei gesperrten Wegen nur der erste Teil, `result`: `allowed`, `blocked` | v35 |
| `role_content_rules` | id, site_id, role, content_type, name, category_mode, include_children, include_uncategorized, own_only, actions, locales_json, fields_json, version, created_at, updated_at | Bereiche einer Rolle (4.6.1), je Zeile eine Regel für einen Inhaltstyp. `category_mode`: `all` oder `selected`; `actions`, `locales_json` und `fields_json` begrenzen Aktionen, Sprachen und Feldgruppen, NULL heißt alle. Die Regeln einer Rolle addieren sich; ohne Regel gilt das Recht allein | v37 |
| `role_content_rule_categories` | rule_id, category_id | Kategorien einer Regel mit `selected`. Ohne Zeile deckt die Regel nichts ab, nie alles | v37 |
| `access_rules` | id, site_id, name, notice_de, notice_en, button_url, settings_json, version, created_at, updated_at | Zugriffsregeln für Inhalte der Website mit Hinweistext; der Name ist je Website eindeutig | v37 |
| `access_rule_conditions` | id, rule_id, kind, value | Bedingungen einer Zugriffsregel; eine erfüllte genügt | v37 |
| `trial_uses` | id, person_key, user_id, plan_id, subscription_id, order_id, with_payment, started_at, ends_at, reminded_at, converted_at, closed_at | Genutzte Testphasen, eine Zeile je Person. `person_key` ist ein HMAC des Postfachs, nie die Adresse; er bleibt nach dem Löschen des Kontos bis zur Frist und wird dann geleert. Je Konto und je Postfach eindeutig; `closed_at` beendet die Testphase | v38 |

#### Inhalte

| Tabelle | Spalten | Zweck | Schema |
|---|---|---|---|
| `pages` | id, slug, slug_en, title, title_en, content, content_en, excerpt, status, hide_title, show_title_toc, featured_image, meta_title, meta_description, page_template, page_meta_json, author_id, category_id, created_at, updated_at, published_at, content_updated_at, planned_at, expires_at, review_due_at, expiry_notified_at, review_notified_at, previous_status, trash_slug, trash_slug_en, trashed_at, trashed_by, custom_fields_json, access_rule_id, access_after_days, access_for_days | Seiten auf Deutsch und Englisch. `status`: `draft`, `published`, `pending` („Zur Prüfung“) u. a.; Papierkorb über `previous_status`, `trash_slug`/`trash_slug_en` (freigegebener Slug) und `trashed_*`; `planned_at` für den Redaktionskalender; Ablauf und Prüfung über `expires_at`, `review_due_at` und `*_notified_at`. `access_rule_id`: NULL erbt, 0 ist öffentlich, sonst die Nummer der Zugriffsregel (v37). `access_after_days` und `access_for_days` (v38): Tage ab Beginn der Mitgliedschaft und Dauer der Freigabe, NULL ohne Angabe | Basis |
| `page_revisions` | id, page_id, title, title_en, slug, slug_en, content, content_en, excerpt, status, author_id, content_updated_at, page_template, page_meta_json, created_by, created_at, custom_fields_json, source | Stände einer Seite; `created_by` = Konto, das die Revision ausgelöst hat; `source` = Quelle der Änderung (`human`, `import`, `api`, `ai`, `system`, `NULL` vor 4.5.0) | Basis |
| `posts` | id, title, title_en, slug, slug_en, content, content_en, excerpt, excerpt_en, featured_image, status, author_id, author_display_name, author_display_url, post_template, post_meta_json, category_id, tags, views, allow_comments, meta_title, meta_description, created_at, updated_at, published_at, content_updated_at, planned_at, expires_at, review_due_at, expiry_notified_at, review_notified_at, previous_status, trash_slug, trash_slug_en, trashed_at, trashed_by, custom_fields_json, access_rule_id, access_after_days, access_for_days | Beiträge auf Deutsch und Englisch mit denselben Status-, Papierkorb-, Planungs- und Ablaufspalten wie `pages`. Die Laufzeitprüfung ergänzt die generierten Spalten `has_locale_de` und `has_locale_en` (Sprachverfügbarkeit) mit den Indizes `idx_status_locale_de/_en`. `access_rule_id`: NULL erbt, 0 ist öffentlich, sonst die Nummer der Zugriffsregel (v37). `access_after_days` und `access_for_days` (v38): Tage ab Beginn der Mitgliedschaft und Dauer der Freigabe, NULL ohne Angabe | Basis |
| `post_revisions` | id, post_id, title, title_en, slug, slug_en, content, content_en, excerpt, excerpt_en, status, category_id, category_name, tags, author_id, author_display_name, author_display_url, published_at, content_updated_at, revision_type, created_by, featured_image, meta_title, meta_description, fingerprint, created_at, custom_fields_json, source | Stände eines Beitrags, `source` = Quelle der Änderung: `revision_type` (`manual`, `autosave`, `restore`, `baseline`, Altzeilen `legacy`), `fingerprint` (SHA-1 des Inhalts) gegen doppelte Stände; je Beitrag bleiben die letzten 30 | Basis |
| `post_categories` | id, name, slug, slug_en, description, parent_id, sort_order, replacement_category_id, created_at, access_rule_id | Beitragskategorien als Baum (`parent_id`); `replacement_category_id` nimmt die Beiträge einer gelöschten Kategorie auf. `access_rule_id` (v37) gilt für die Beiträge der Kategorie | Basis |
| `post_tags` | id, name, slug, slug_en, description, post_count, created_at | Schlagwörter mit Zähler `post_count` | Basis |
| `post_tag_rel` | id, post_id, tag_id, sort_at | Zuordnung Beitrag zu Schlagwort. `sort_at` (seit v29) = `COALESCE(published_at, created_at)` des Beitrags, damit Tag-Archiv und Tag-Feed über den Index `idx_post_tag_rel_tag_sort (tag_id, sort_at, post_id)` sortieren, ohne alle Beiträge des Schlagworts zu lesen. Wer Schlagwörter, `published_at` oder `created_at` eines Beitrags ändert, ruft `SchemaV29::refreshTagSortAt()` auf; nach `cms_after_post_save` erledigt das `FeatureHooks\FeedHooks`, Zuordnungen ohne Wert (Importe, Zusammenführen von Schlagwörtern) füllt `cms_cron_daily` nach. Solange ein Schlagwort Zuordnungen ohne `sort_at` hat, sortieren Tag-Archiv und Tag-Feed über die Beiträge (richtig, nur langsamer) | Basis |
| `post_category_rel` | id, post_id, category_id | Zuordnung Beitrag zu weiteren Kategorien | Basis |
| `comments` | id, post_id, user_id, author, author_email, author_ip, content, status, post_date, modified_at, edited_at, edited_by | Kommentare; `status`: `pending`, `approved`, `spam`, `trash`; `edited_at`/`edited_by` bei Bearbeitung durch die Moderation | Basis |
| `landing_sections` | id, type, data, sort_order, created_at, updated_at | Abschnitte der Landing-Page (`data` als JSON) | Basis |
| `site_tables` | id, table_name, table_slug, description, columns_json, rows_json, settings_json, created_at, updated_at, trashed_at, trashed_by | Tabellen und Hub-Sites (Spalten, Zeilen und Einstellungen als JSON); ohne Status-Spalte, `trashed_at IS NOT NULL` bedeutet „im Papierkorb“ | Basis |
| `media` | id, filename, filepath, filetype, filesize, title, alt_text, caption, uploaded_by, uploaded_at | Metadaten der Medienbibliothek; die Datei liegt unter `uploads/`. Seit v29 Index `idx_media_filepath (filepath(191))` für die Suche nach Pfad (Alternativtext der Titelbilder im Standard-Theme) | Basis |
| `media_usage` | media_path, content_type, content_id, context, updated_at | Verwendungsnachweis je Originaldatei, Inhalt und Kontext (`content`, `content_en`, `featured`, `gallery`, `attachment`, `setting`); Primärschlüssel mit Präfix `media_path(191)` | v26 |
| `trash_media` | id, original_path, storage_name, title, filetype, filesize, payload_json, trashed_at, trashed_by | Medien im Papierkorb; die Datei liegt im privaten Speicher unter `trash/media/` | v25 |
| `custom_fonts` | id, name, slug, format, file_path, css_path, source, created_at | Selbst gehostete Schriften (`source`: `upload` oder `google-fonts-local`) | Basis |
| `content_workflow_events` | id, content_type, content_id, locale, action, from_status, to_status, user_id, comment, created_at | Freigabe-Verlauf: `submitted`, `approved`, `returned`, `withdrawn`, `comment`, `preview_created`, `preview_revoked`; seit 4.5.0 für Arbeitsfassungen `draft_submitted`, `draft_approved`, `draft_returned`, `draft_withdrawn`, `draft_published`, `draft_discarded` mit `locale` der Sprachfassung | v26 |
| `content_preview_links` | id, content_type, content_id, token_hash, expires_at, created_by, created_at, draft, locale | Vorschau-Links `/preview/<token>`: nur der SHA-256-Hash des Tokens (eindeutig), 7 Tage gültig (die Vorschau aus dem Editor kürzer); `draft` = 1 zeigt die Arbeitsfassung in der Sprache `locale` und endet mit ihr; widerrufbar; abgelaufene entfernt der tägliche Cron | v26 |
| `reusable_blocks` | id, title, content, content_en, status, created_by, updated_by, created_at, updated_at | Vorlagen für Editor.js-Blöcke je Sprache, eingebunden über den Block „Vorlagen“ | v26 |
| `reusable_block_usage` | block_id, content_type, content_id | Wo eine Vorlage eingebunden ist (`post`, `page`, `reusable_block`): „Verwendet in“, Löschwarnung, Aktualisieren | v26 |
| `reusable_block_revisions` | id, block_id, title, content, content_en, created_by, created_at | Verlauf je Vorlage, die letzten 20 Fassungen | v26 |
| `translation_sync` | content_type, content_id, locale, source_hash, target_hash, method, synced_by, synced_at | Übersetzungsstatus je Inhalt und Sprache (Hash von Quelle und Ziel, Methode, Zeitpunkt) | v25 |

Den Papierkorb von Seiten, Beiträgen und Hub-Sites beschreibt [CONTENT-TYPE-PROVIDERS.md](CONTENT-TYPE-PROVIDERS.md#papierkorb-trashprovider). Beim Verschieben gibt ein Inhalt seinen Slug frei: Der alte Wert wandert nach `trash_slug` bzw. `trash_slug_en`, der Slug wird zu `__trashed-<id>`.

#### Mitglieder und Kommunikation

| Tabelle | Spalten | Zweck | Schema |
|---|---|---|---|
| `messages` | id, sender_id, recipient_id, subject, body, is_read, read_at, parent_id, deleted_by_sender, deleted_by_recipient, created_at | Private Nachrichten zwischen Mitgliedern, Löschen getrennt für Absender und Empfänger | Basis |
| `notifications` | id, user_id, type, title, message, url, group_key, event_count, is_read, read_at, created_at | Hinweise im Mitgliederbereich; `group_key` und `event_count` bündeln gleichartige Hinweise („3 neue Antworten in …“) | Basis |
| `favorites` | id, user_id, post_id, created_at | Gemerkte Beiträge je Mitglied | Basis |

#### Abos, Bestellungen und Rechnungen

| Tabelle | Spalten | Zweck | Schema |
|---|---|---|---|
| `subscription_plans` | id, name, slug, description, price_monthly, price_yearly, limit_experts, limit_companies, limit_events, limit_speakers, limit_storage_mb, plugin_experts, plugin_companies, plugin_events, plugin_speakers, feature_analytics, feature_advanced_search, feature_api_access, feature_custom_branding, feature_priority_support, feature_export_data, feature_integrations, feature_custom_domains, is_active, is_featured, sort_order, created_at, updated_at, trial_days | Abo-Pakete: Preise, Limits (`limit_*`), Plugin-Freigaben (`plugin_*`) und Funktionen (`feature_*`); `trial_days` (v38): Dauer der Testphase, 0 bietet keine an | Basis |
| `user_subscriptions` | id, user_id, plan_id, status, billing_cycle, start_date, end_date, next_billing_date, cancelled_at, provider, provider_subscription_id, current_period_end, created_at, updated_at, access_since, paused_at | Abos je Konto mit Laufzeit; `provider`, `provider_subscription_id` und `current_period_end` ordnen sie Stripe bzw. Mollie zu. `access_since` (v38) ist der Beginn der Mitgliedschaft nach Abzug der Lücken, NULL wird beim Lesen berechnet; `paused_at` (v38) der Beginn einer Pause | Basis |
| `subscription_usage` | id, user_id, resource_type, current_count, last_updated | Verbrauch je Konto und Ressource (eindeutig) | Basis |
| `orders` | id, order_number, user_id, plan_id, customer_name, customer_email, amount, tax_amount, total_amount, currency, status, payment_method, billing_cycle, payment_ref, notes, contact_data, forename, lastname, company, email, phone, street, zip, city, country, provider, provider_checkout_id, paid_at, created_at, updated_at | Bestellungen mit Beträgen, Kontakt- und Adressdaten; `provider`, `provider_checkout_id` und `paid_at` für die Zahlungsanbieter | Basis |
| `payment_events` | id, provider, provider_event_id, type, order_id, status, payload_hash, error, received_at, processed_at | Eingehende Ereignisse der Zahlungsanbieter, eindeutig je `provider` und `provider_event_id` (Idempotenz) | v26 |
| `invoice_sequences` | sequence_key, next_number, updated_at | Rechnungs-Nummernkreise; `next_number` läuft nie rückwärts | v26 |
| `invoices` | id, invoice_number, sequence_key, sequence_number, type, order_id, user_id, cancels_invoice_id, issued_at, service_period_start, service_period_end, currency, net_total, tax_total, gross_total, tax_mode, snapshot_json, pdf_path, pdf_sha256, created_by, restricted_at, created_at, einvoice_format, einvoice_version, xml_path, xml_sha256 | Rechnungen und Storno-Rechnungen, unveränderlich, Aufbewahrung 8 Jahre; PDF mit SHA-256-Prüfsumme. E-Rechnung (v36): `einvoice_format` ist `zugferd` oder `xrechnung`, NULL bedeutet einfaches PDF; `einvoice_version` nennt den Regelstand beim Erstellen, `xml_path` liegt relativ zum Rechnungsordner | v26 |

#### System und Betrieb

| Tabelle | Spalten | Zweck | Schema |
|---|---|---|---|
| `settings` | id, option_name, option_value, autoload | Optionen (`option_name` eindeutig). Werte mit `autoload = 1` liest `OptionStore` in einer Abfrage je Request; wichtige Optionen siehe unten | Basis |
| `plugins` | id, name, slug, version, author, description, plugin_path, is_active, auto_update, settings, installed_at, updated_at, activated_at | Plugin-Registry; die aktiven Plugins stehen zusätzlich in der Option `active_plugins` | Basis |
| `plugin_meta` | id, plugin_id, meta_key, meta_value | Metadaten je Plugin | Basis |
| `theme_customizations` | id, theme_slug, setting_category, setting_key, setting_value, user_id, created_at, updated_at | Theme-Einstellungen, eindeutig je Theme, Kategorie, Schlüssel und Konto | Basis |
| `cache` | id, cache_key, cache_value, expires_at, created_at | Datenbank-Cache mit Ablaufzeit | Basis |
| `activity_log` | id, user_id, action, entity_type, entity_id, description, ip_address, user_agent, metadata, created_at | Aktivitätsprotokoll der Benutzeraktionen | Basis |
| `audit_log` | id, user_id, category, action, entity_type, entity_id, description, ip_address, user_agent, metadata, severity, created_at | Audit-Protokoll mit Kategorie, Aktion und Schweregrad (`severity`: `info`, `warning`, `critical`) | Basis |
| `security_log` | id, action, ip_address, request_uri, user_agent, rule_matched, user_id, extra, created_at | Sicherheitsereignisse (Firewall, Regeltreffer) | Basis |
| `page_views` | id, page_id, page_slug, page_title, user_id, session_id, ip_address, user_agent, referrer, visited_at | Seitenaufrufe, IP-Adresse anonymisiert. `session_id` enthält seit v29 keinen Sitzungsschlüssel mehr, sondern einen Besucherschlüssel `vk1:` + 32 Hex-Zeichen (`Services\VisitorKey`, HMAC der Sitzungskennung); Bestandszeilen stellt die Datenübernahme `schema_v29_visitor_keys` um | Basis |
| `core_web_vitals` | id, page_path, page_title, user_id, session_id, ip_address, user_agent, device_type, effective_connection, navigation_type, viewport_width, viewport_height, ttfb_ms, lcp_ms, inp_ms, cls, recorded_at | Messwerte TTFB, LCP, INP und CLS je Seite, Gerät und Verbindung; `session_id` wie bei `page_views` seit v29 ein Besucherschlüssel | Basis |
| `mail_log` | id, recipient, subject, status, transport, provider, message_id, error_message, meta, source, created_at | Versandprotokoll der E-Mails | Basis |
| `mail_queue` | id, recipient, subject, body, headers, content_type, source, status, attempts, max_attempts, available_at, sent_at, locked_at, last_attempt_at, attachment_path, attachment_name, attachment_mime, error_category, last_error, created_at, updated_at | Mail-Warteschlange mit Wiederholungen (`attempts`, `available_at`), Sperre (`locked_at`), Fehlerkategorie und Anhang | Basis |
| `ai_quota_usage` | id, scope_name, period_key, user_id, provider_id, request_count, character_count, updated_at, created_at | Kontingente der KI-Funktionen, eindeutig je Bereich, Zeitraum, Konto und Anbieter | Basis |
| `admin_menu_layouts` | id, site_key, layout_json, version, updated_by, created_at, updated_at | Eigene Layouts der Admin-Seitenleiste: eine Zeile global (`site_key` = `''`) und höchstens eine je Site. Zurücksetzen leert `layout_json` und erhöht `version`, die Zeile bleibt | v25 |
| `batch_jobs` | id, job_type, scope_key, status, total, processed, failed, state_json, errors_json, message, lock_token, locked_until, created_by, created_at, updated_at, finished_at | Lange Admin-Aufgaben in Schritten (Suchindex, Thumbnails, Import): je Typ und Bereich höchstens ein aktiver Auftrag, jeder Schritt unter einer Sperre mit Ablauf (120 s); erledigte Aufträge werden nach 30 Tagen entfernt | v25 |
| `backup_offsite_uploads` | id, backup_name, target, object_prefix, status, bytes, files, attempts, last_error, uploaded_at, created_at, updated_at | Offsite-Status je Sicherung und Ziel (S3-kompatibel), eindeutig je `backup_name` und `target` | v26 |
| `webhook_endpoints` | id, name, url, events_json, secret_encrypted, is_active, consecutive_failures, disabled_reason, created_by, created_at, updated_at | Empfänger ausgehender Webhooks; das Geheimnis ist über `CryptoService` verschlüsselt | v26 |
| `spam_blacklist` | id, type, value, created_at | Sperrliste des Antispam-Schutzes (`type` `word`, `email` oder `ip`), eindeutig je Typ und Wert (`uniq_type_value`). Bis 4.3.5 nur bedarfsweise von der Antispam-Seite angelegt | v29 |
| `monitoring_trends` | id, captured_hour, captured_at, response_time_ms, response_status_code, response_has_error, disk_used_percent, disk_free_bytes, disk_total_bytes, cron_last_run_at, cron_lag_minutes, created_at, updated_at | stündliche Trend-Snapshots für Monitoring und Systeminfo (Antwortzeit, Speicher, Cron), eine Zeile je Stunde (`uniq_captured_hour`). Bis 4.3.5 nur bedarfsweise vom Cron-Snapshot angelegt | v29 |
| `custom_field_groups` | id, name, slug, target_types_json, settings_json, sort_order, is_active, created_at, updated_at | Gruppen eigener Felder: Inhaltstypen (`target_types_json`), Ausgabe (`settings_json.display`), Slug eindeutig | v30 |
| `custom_fields` | id, group_id, name, field_key, type, help_text, rules_json, options_json, settings_json, parent_id, sort_order, is_public, is_searchable, is_exportable, is_active, created_at, updated_at | Definitionen eigener Felder; `field_key` über alle Gruppen eindeutig, Typen fest in `CustomFieldTypes`; `settings_json`: Breite, Standardwert, Vor- und Nachsatz, Quellen, Bedingungen; `parent_id` ist für Unterfelder vorgesehen und noch ohne Funktion | v30 |
| `content_types` | id, slug, label, settings_json, route_prefix, field_schema_version, is_active, created_at, updated_at | Eigene Inhaltstypen: `slug` ist der feste Schlüssel, `route_prefix` der Adressanfang (beide eindeutig), `settings_json` Bezeichnungen und Bereiche | v30 |
| `content_entries` | id, content_type_id, title, title_en, slug, slug_en, content, content_en, excerpt, excerpt_en, featured_image, status, author_id, custom_fields_json, published_at, previous_status, trash_slug, trash_slug_en, trashed_at, trashed_by, created_at, updated_at, access_rule_id, access_after_days, access_for_days | Einträge eigener Inhaltstypen; Slugs je Typ eindeutig, Papierkorbfelder wie bei Seiten. `access_rule_id`: NULL erbt, 0 ist öffentlich, sonst die Nummer der Zugriffsregel (v37). `access_after_days` und `access_for_days` (v38): Tage ab Beginn der Mitgliedschaft und Dauer der Freigabe, NULL ohne Angabe | v30 |
| `content_entry_revisions` | id, entry_id, revision_type, fingerprint, title, title_en, slug, slug_en, content, content_en, excerpt, excerpt_en, featured_image, status, custom_fields_json, created_by, created_at, source | Frühere Stände eines Eintrags; `fingerprint` verhindert doppelte Fassungen, `source` = Quelle der Änderung | v30 |
| `content_translations` | id, site_id, entity_type, entity_id, scope_id, locale, slug, title, content_json, excerpt, status, meta_json, source_locale, source_version, method, updated_by, created_at, updated_at, published_at | Sprachfassungen von Beiträgen, Seiten und Einträgen, dazu übersetzte Kategorien (`category`), Schlagwörter (`tag`) und Hub-Sites (`hub_site`); Deutsch und Englisch sind Spiegel der Inhaltsspalten, weitere Sprachen stehen nur hier ([TRANSLATIONS.md](../admin/pages-posts/TRANSLATIONS.md)) | v30 |
| `content_translation_revisions` | id, entity_type, entity_id, locale, snapshot_json, created_by, created_at, source | Frühere Versionen der Sprachfassungen (je Inhalt und Sprache die letzten 20); `source` = Quelle der Änderung | v30 |
| `link_targets` | id, url_hash, kind, url, host, status, http_status, reason, final_url, fail_count, first_failed_at, checked_at, next_check_at, ignored_at, created_at | Broken Link Checker: je Linkziel eine Zeile mit Prüfstand; `url_hash` eindeutig, `kind` `internal`, `file` oder `external` | v30 |
| `link_usages` | id, target_id, source_type, source_id, locale, source_title, source_status, edit_url, link_text, occurrences, seen_at | Fundstellen je Ziel, Inhalt und Sprache; jederzeit neu aufbaubar | v30 |
| `content_edit_locks` | id, content_type, content_id, user_id, locked_at, heartbeat_at, saved_by, saved_at, saved_version, saved_session | Bearbeitungssperre je Beitrag oder Seite (`content_type` + `content_id` eindeutig): wer den Editor offen hat, wer zuletzt gespeichert hat; Zeiten als Unix-Zeit | v30 |
| `api_clients` | id, client_id, name, description, kind, secret_hash, secret_version, scopes_json, types_json, locales_json, allowed_ips_json, rate_limit, window_start, window_count, status, expires_at, last_used_at, last_failed_at, last_failure, created_by, created_at, updated_at, rotated_at, revoked_at | Integrationen der verwalteten API: Kennung, Hash des Geheimnisses, Scopes, Grenzen, Status und letzter Zugriff; Zeiten als Unix-Zeit, 0 = nie | v30 |
| `api_client_usage` | id, api_client_id, day, request_count, rejected_count | Anfragen und Ablehnungen je Integration und Tag, ohne IP-Adressen | v30 |
| `content_drafts` | id, site_id, entity_type, entity_id, locale, format, title, fields_json, base_json, base_version, version, status, source, editors_json, created_by, updated_by, submitted_by, created_at, updated_at, submitted_at | Arbeitsfassungen neben der veröffentlichten Fassung, je Inhalt und Sprache höchstens eine (`site_id` + `entity_type` + `entity_id` + `locale` eindeutig; `locale` leer = Deutsch, Englisch und gemeinsame Angaben): `fields_json` der Entwurf, `base_json`/`base_version` der veröffentlichte Stand, aus dem er entstand, `status` `draft` oder `pending`, für die Dauer der Folgeaktionen nach dem Veröffentlichen `publishing` (beim Nachholen nach einem Abbruch `resuming`), `editors_json` die Kontonummern aller Bearbeiter | v31 |
| `content_notes` | id, site_id, content_type, content_id, locale, parent_id, block_id, block_type, block_hash, excerpt, body, author_id, assignee_id, due_on, notify, notified_at, status, resolved_by, resolved_at, reminded_at, edited_at, created_at, updated_at | Interne Notizen und Aufgaben an Inhalten, nie öffentlich und nie in der API; Antworten nennen ihre Notiz in `parent_id`. `locale` nennt die Sprache immer, auch `de` und `en`. `block_id`, `block_type`, `block_hash` und `excerpt` beschreiben den Block; `assignee_id` und `due_on` machen die Notiz zur Aufgabe. `status`: `open` oder `done` | v32 |
| `content_note_mentions` | id, note_id, user_id | Erwähnte Konten, je Notiz einmal (`note_id` + `user_id` eindeutig) | v32 |
| `content_approval_stages` | id, site_id, content_type, position, name, roles_json, min_approvals, created_at, updated_at | Freigabestufen je Inhaltstyp (`site_id` + `content_type` + `position` eindeutig); `roles_json`: Liste der Rollen-Slugs. Ohne Zeilen gilt die einstufige Freigabe | v32 |
| `content_approval_runs` | id, site_id, content_type, content_id, locale, version, stages_json, editors_json, current_position, stage_since, reminded_at, status, is_emergency, author_id, submitted_by, submitted_at, finished_at, open_key | Durchläufe der Freigabe; `stages_json` hält die Stufen vom Beginn (`[{"position":1,"name":"…","roles":["editor"],"min_approvals":1}]`), `editors_json` die Nummern der Bearbeiter, `version` den Stand des Inhalts. `status`: `pending`, `approved`, `returned`, `withdrawn`, `superseded`, `cancelled`. `open_key` (eindeutig) steht nur bei `pending` und sichert höchstens einen offenen Durchlauf je Inhalt und Sprache | v32 |
| `content_approvals` | id, run_id, position, stage_name, user_id, approval_key, decision, comment, created_at | Entscheidungen je Durchlauf und Stufe; `approval_key` ist bei `approved` die Kontonummer (`run_id` + `approval_key` eindeutig, je Durchlauf höchstens eine Freigabe je Person) | v32 |
| `content_releases` | id, site_id, title, description, status, scheduled_at, scheduled_by, published_at, published_by, reverted_at, reverted_by, attempts, announce_attempts, last_error, result_json, created_by, created_at, updated_at | Release-Pakete; `status`: `draft`, `scheduled`, `publishing`, `published`, `failed`, `reverting`, `reverted`. `result_json` enthält Nummern von Inhalten und Codes, keine Texte oder Konten | v32 |
| `content_release_items` | id, release_id, content_type, content_id, locale, action, sort_order, planned_version, before_json, after_version, announced_at, open_key | Inhalte eines Pakets (`release_id` + `content_type` + `content_id` + `locale` eindeutig); `open_key` (eindeutig) hält den Inhalt, solange das Paket nicht veröffentlicht ist. `before_json`: Stand vor der Veröffentlichung für die Rücknahme, nach 30 Tagen leer | v32 |
| `upload_invitations` | id, site_id, label, token_hash, email, max_submissions, used_submissions, limits_json, expires_at, revoked_at, created_by, created_at, updated_at | Einladungen der Upload-Seite (4.5.2). `token_hash` ist der SHA-256 des Links (eindeutig), der Link selbst steht nirgends. `used_submissions` zählt beim Abschluss einer Einsendung unter Zeilensperre, `limits_json` enthält eigene Grenzen, leer = Grenzen der Einstellungen | v33 |
| `upload_submissions` | id, site_id, reference, access_mode, invitation_id, user_id, sender_name, sender_email, message, consent_text_hash, status, handled_by, handled_at, created_at, updated_at | Einsendungen. `reference` ist die Vorgangsnummer (eindeutig) und der Name des Ordners unter `private/public-uploads/`; `access_mode`: `login`, `password`, `invitation`, `open`; `status`: `new`, `accepted`, `rejected`. `consent_text_hash`: SHA-256 des bestätigten Einwilligungstexts. Ohne IP-Adresse | v33 |
| `upload_files` | id, submission_id, original_name, stored_name, extension, mime, size_bytes, sha256, scan_result, target_type, target_ref | Dateien einer Einsendung. `stored_name` ist zufällig und ohne Endung, der ursprüngliche Name steht nur in `original_name`. `scan_result`: `unchecked`, `clean`, `infected`, `pending`, `error`; `target_type` und `target_ref` nennen nach der Übernahme das Ziel | v33 |
| `accessibility_checks` | id, source_type, source_id, locale, source_title, source_status, content_hash, rules_version, error_count, hint_count, unchecked_blocks, checked_at, seen_at | Stand des Prüfers für Barrierefreiheit je Inhalt und Sprache (`source_type` + `source_id` + `locale` eindeutig). `content_hash` ist der SHA-1 des geprüften Inhalts, `unchecked_blocks` zählt Blöcke aus Plugins, `seen_at` nennt den letzten Lauf, der den Inhalt gesehen hat | v35 |
| `accessibility_findings` | id, check_id, rule_key, severity, fingerprint, field, block_index, excerpt, first_seen_at, ignored_at, ignored_by, ignore_reason | Funde je Prüfung (`check_id` + `fingerprint` eindeutig). `severity`: `error`, `hint`; der Fingerabdruck enthält keine Blockposition, damit „Ausblenden“ (`ignored_at`, `ignore_reason`) ein Verschieben übersteht | v35 |
| `alert_state` | alert_key, source, severity, title, message, context_json, first_raised_at, last_raised_at, last_sent_at, last_channels, occurrences, suppressed_count, acknowledged_at, acknowledged_by, resolved_at | Zustand der Alarme (seit 4.3.0): eine Zeile je Schlüssel (`cron.failed:daily`), Zeiten in UTC, `context_json` redigiert; `acknowledged_by` ist eine Konto-ID ohne Fremdschlüssel, beim Löschen des Kontos setzt `UserDataEraser` sie auf NULL. Entwarnte Zeilen löscht die Aufbewahrung nach 90 Tagen (Regel `alert_state`, Spalte `resolved_at`); einzelne Vorkommen stehen im Audit-Log, nicht hier. Seit 4.3.2 Obergrenze 1 000 Zeilen für neue Plugin-Schlüssel (`plugin:*`) | v28 |
| `webhook_deliveries` | id, endpoint_id, delivery_uuid, event, payload_json, status, attempts, next_attempt_at, response_status, last_error, created_at, delivered_at | Zustell-Warteschlange der Webhooks mit Wiederholungen; `delivery_uuid` eindeutig | v26 |

#### Formulare

| Tabelle | Spalten | Zweck | Schema |
|---|---|---|---|
| `form_forms` | id, form_key, title, status, is_builtin, fields_json, settings_json, legacy_id, previous_status, trashed_at, trashed_by, created_by, created_at, updated_at | Formulare mit Feldern und Einstellungen (JSON) | v25 |
| `form_submissions` | id, form_id, status, previous_status, trashed_at, trashed_by, user_id, sender_name, sender_email, subject, data_json, meta_json, locale, source_url, consent_at, read_at, done_at, legacy_id, created_at, updated_at | Eingänge (`status`: `new`, `read`, `done`, `trash`), ohne IP-Adresse und User-Agent | v25 |
| `form_submission_files` | id, submission_id, field_name, original_name, stored_name, mime_type, size_bytes, created_at | Hochgeladene Dateien eines Eingangs; die Datei liegt im privaten Speicher unter `forms/uploads/` | v25 |

#### Downloads

| Tabelle | Spalten | Zweck | Schema |
|---|---|---|---|
| `downloads_terms` | id, term_type, name, slug, description, icon, status, sort_order, legacy_id, created_at, image_media | Kategorien und Schlagwörter der Downloads (`term_type`); `image_media` (v34): Bild der Kategorie | v25 |
| `downloads_items` | id, title, slug, summary, description, category_id, cover_media, file_type, author_name, license, requirements, external_links, is_signed, signature_info, access_level, access_roles, access_plans, status, previous_status, trashed_at, trashed_by, is_featured, sort_order, seo_title, seo_description, seo_noindex, download_count, download_count_base, legacy_id, created_by, updated_by, published_at, created_at, updated_at, custom_fields_json, cover_texts_json, cover_source_url | Downloads mit Zugriffsregeln (`access_level`, `access_roles`, `access_plans`), SEO-Feldern und Papierkorb; `cover_texts_json` und `cover_source_url` (v34): Alternativtext je Sprache und Herkunft des Download-Bilds `cover_media` | v25 |
| `downloads_versions` | id, download_id, version, status, current_flag, file_area, file_path, file_name, file_ext, mime_type, file_size, sha256, external_url, release_date, changelog, download_count, legacy_id, legacy_path, created_by, created_at | Versionen und Dateien je Download; höchstens eine aktuelle Version (`current_flag`) | v25 |
| `downloads_item_terms` | download_id, term_id | Zuordnung Download zu Kategorie bzw. Schlagwort | v25 |
| `downloads_property_values` | download_id, field_key, value | Eigene Eigenschaften je Download | v25 |
| `downloads_usage` | download_id, content_type, content_id | Verwendung eines Downloads in Inhalten (Editor-Block) | v25 |
| `downloads_events` | id, download_id, version_id, source_type, source_id, dedupe_hash, aggregated, created_at | Einzelne Abrufe ohne Personendaten; werden täglich verdichtet | v25 |
| `downloads_stats_daily` | stat_date, download_id, version_id, source_type, source_id, hits | Abrufe je Tag, Download, Version und Quelle | v25 |
| `downloads_rate_limits` | key_hash, request_count, window_started_at | Grenzwert für Abrufe je Schlüssel-Hash und Zeitfenster | v25 |
| `downloads_images` | id, download_id, path, width, height, is_decorative, texts_json, source_url, sort_order, created_by, created_at | Screenshots eines Downloads (4.5.3). `path` steht wie `cover_media` als `/uploads/…`; `texts_json` enthält Alternativtext und Unterschrift je Sprache, `source_url` die Herkunft eines von GitHub übernommenen Bilds | v34 |
| `downloads_sources` | id, site_id, category_id, provider, repo_id, owner, repo, ref_name, follow_default, sub_path, target_hash, kind, settings_json, sync_interval, status, status_reason, commit_sha, tree_sha, commit_date, repo_json, next_run_at, last_run_at, last_success_at, error_count, created_by, publish_confirmed_by, created_at, updated_at | Verbindungen zu GitHub je Kategorie (4.5.3); `site_id` + `category_id` + `target_hash` eindeutig. `kind`: `collection`, `project`; `sync_interval`: `off`, `daily`, `weekly`; `status`: `active`, `paused`, `question`, `error`. `commit_sha` und `tree_sha` nennen den zuletzt vollständig verarbeiteten Stand, ein leeres `tree_sha` heißt: neu einlesen. Ohne `publish_confirmed_by` entstehen neue Einträge nur als Entwurf | v34 |
| `downloads_source_items` | id, source_id, download_id, version_id, repo_id, repo_name, kind, path, target_hash, object_sha, readme_sha, state, previous_status, written_json, missing_since, created_at, updated_at | Ziele einer Verbindung (`kind`: `folder`, `file`, `repository`) und ihr Download; je Download höchstens eine Zeile. `target_hash` ist der SHA-256 aus Kennung des Repositorys, Branch, Art und Pfad und unterscheidet Groß- und Kleinschreibung. `state`: `seen`, `new`, `linked`, `archived`, `detached`, `ignored`, `removed`. `written_json`: SHA-256 je abgeglichenem Feld, wie zuletzt geschrieben | v34 |
| `downloads_source_releases` | id, item_id, release_id, tag, version_id, state, written_json, published_at, created_at | Releases eines Projekts und ihre Versionen (`item_id` + `release_id` eindeutig). `state`: `linked`, `waiting`, `skipped`, `withdrawn`; `linked` ohne `version_id`: Die Version wurde von Hand gelöscht | v34 |
| `downloads_source_runs` | id, source_id, mode, user_id, result, commit_sha, requests, counts_json, details_json, started_at, finished_at | Berichte der Abgleiche; `mode`: `manual`, `cron`. `details_json` enthält höchstens 200 Zeilen. Alte Berichte löscht die Aufbewahrungsregel `downloads.source_runs` | v34 |

#### Feed-Aggregator

| Tabelle | Spalten | Zweck | Schema |
|---|---|---|---|
| `feeds_categories` | id, name, name_en, slug, description, description_en, icon, is_public, sort_order, layout, items_per_page, legacy_id, created_at, updated_at | Bereiche des Feed-Aggregators (Name und Beschreibung DE/EN, Layout) | v25 |
| `feeds_sources` | id, category_id, name, feed_url, site_url, description, icon_url, is_active, fetch_interval, max_items, last_fetched_at, last_error, last_error_at, error_count, item_count, legacy_id, created_at, updated_at | Feed-Quellen mit Abrufintervall und Fehlerzähler | v25 |
| `feeds_items` | id, source_id, category_id, guid, title, link, description, content, author, image_url, pub_date, is_featured, is_hidden, legacy_id, created_at | Abgerufene Artikel, eindeutig je Quelle und `guid` | v25 |
| `feeds_digests` | id, name, email, category_ids, frequency, language, is_active, last_sent_at, legacy_id, created_at, updated_at | E-Mail-Zusammenfassungen an feste Empfänger | v25 |
| `feeds_subscriptions` | id, user_id, source_ids, frequency, daily_mode, weekly_day, weekly_time, language, is_active, last_sent_at, created_at, updated_at | Abos von Mitgliedern (Quellen, Rhythmus, Sprache), eines je Konto | v25 |
| `feeds_fetch_queue` | id, source_id, status, trigger_type, attempts, items_new, error, claim_token, created_at, started_at, processed_at | Abruf-Warteschlange des Cron mit `claim_token` | v25 |

#### Knowledgebase

| Tabelle | Spalten | Zweck | Schema |
|---|---|---|---|
| `kb_entries` | id, title, keyword, slug, excerpt, content, content_details, content_benefits, content_practice, content_notes, content_license, content_conclusion, content_links, tooltip_text, synonyms, category, priority, is_active, is_case_sensitive, is_whole_word, max_links_per_page, trashed_at, trashed_by, created_at, expires_at, review_due_at, expiry_notified_at, review_notified_at, updated_at, custom_fields_json | Knowledgebase-Einträge mit Begriff, Synonymen, Textbausteinen und Verlinkungsregeln; Ablauf und Prüfung wie bei `posts` | v25 |
| `kb_categories` | id, name, slug, sort_order, created_at, updated_at | Kategorien der Knowledgebase | v25 |
| `kb_settings` | id, setting_key, setting_value, updated_at | Einstellungen der Knowledgebase | v25 |

Den Stand dieser Tabellen führt die Option `cms_knowledgebase_version`.

#### Newsletter

| Tabelle | Spalten | Zweck | Schema |
|---|---|---|---|
| `newsletter_subscribers` | id, email, first_name, last_name, status, source, segment_slug, locale, user_id, optin_token, optin_sent_at, consent_at, consent_text, confirmed_at, unsubscribed_at, last_sent_at, created_at, updated_at | Abonnenten mit Double-Opt-in (`optin_token`, `consent_*`, `confirmed_at`), E-Mail eindeutig | v25 |
| `newsletter_templates` | id, name, subject, content_html, content_text, status, created_at, updated_at | Vorlagen (HTML und Text) | v25 |
| `newsletter_campaigns` | id, template_id, name, subject, preview_text, content_html, content_text, digest_json, segment_slug, locale, status, is_public, layout, accent, scheduled_at, started_at, sent_at, recipient_count, sent_count, failed_count, created_by, created_at, updated_at | Kampagnen mit Segment, Sprache, Zeitplan und Zählern; `digest_json`: Auswahl einer Kampagne aus Beiträgen (v32); `layout`, `accent`: Aussehen, beim Versandstart festgehalten (4.5.1, `NewsletterInstaller`) | v25 |
| `newsletter_sends` | id, campaign_id, subscriber_id, status, sent_at, opened_at, clicked_at, last_error, created_at | Versand je Empfänger, eindeutig je Kampagne und Abonnent (`queued`, `sent`, `failed`, `skipped`) | v25 |
| `newsletter_settings` | id, setting_key, setting_value | Einstellungen des Newsletters | v25 |

Den Stand dieser Tabellen führt die Option `cms_newsletter_version`.

#### Suche

| Tabelle | Spalten | Zweck | Schema |
|---|---|---|---|
| `search_queries` | id, term, locale, result_count, created_at | Suchbegriffe der Frontend-Suche ohne IP, Konto und Sitzung; werden täglich verdichtet und gelöscht | v25 |
| `search_term_daily` | day, locale, term, searches, zero_hits, result_sum | Tageswerte je Begriff und Sprache (Suchen, Treffer null, Summe der Treffer) | v25 |

Der Volltextindex der Frontend-Suche liegt nicht in MySQL, sondern als SQLite-Datei unter `cache/search/` (PHP-Erweiterung `pdo_sqlite`).

#### Community (28 Tabellen)

Eigenschaften aller Community-Tabellen: InnoDB, `utf8mb4_unicode_ci`, keine Fremdschlüssel (Dienste und Transaktionen halten die Daten konsistent), Zeitwerte als `DATETIME` in UTC, Strukturwerte als `LONGTEXT` in `*_json`, keine `NOT NULL`-Spalte ohne Standardwert (Strict Mode), keine Klar-IP und keine `legacy_*`-Spalten. Listen blättern über Schlüssel (Keyset), nicht über `OFFSET`. Die Einstellungen liegen in `settings` (Gruppe `community`).

| Tabelle | Spalten | Zweck | Schema |
|---|---|---|---|
| `community_categories` | id, title, title_en, slug, slug_en, description, description_en, sort_order, is_visible, created_at, updated_at | Oberste Gliederung der Startseite | v27 |
| `community_forums` | id, category_id, parent_id, depth, path, title, title_en, slug, slug_en, description, description_en, icon, color, type, link_url, status, require_approval, slow_mode_seconds, auto_close_days, inherit_permissions, sort_order, topic_count, post_count, last_post_id, last_post_at, last_topic_id, last_poster_id, version, created_at, updated_at | Foren und Unterforen als Baum (`parent_id`, `depth`, `path` = `/3/17/` für Unterbaum-Abfragen) | v27 |
| `community_forum_permissions` | id, forum_id, subject_type, subject_key, permissions_json, updated_at | Rechte-Matrix je Forum und Subjekt | v27 |
| `community_forum_moderators` | forum_id, subject_type, subject_id, include_children | Forum-Moderatoren: `subject_type` `user` oder `group`; `include_children = 1` gilt auch für Unterforen | v27 |
| `community_topics` | id, forum_id, user_id, title, slug, status, moved_to_topic_id, moved_expires_at, is_pinned, pinned_until, is_announcement, is_locked, locked_until, slow_mode_seconds, prefix, first_post_id, solution_post_id, solved_at, solved_by, has_poll, has_attachments, reply_count, view_count, reaction_count, last_post_id, last_post_at, last_poster_id, version, trashed_at, trashed_by, previous_status, created_at, updated_at | `status`: `published`, `pending`, `hidden`, `deleted` (Papierkorb), `moved` (Verweis) | v27 |
| `community_posts` | id, topic_id, forum_id, user_id, is_first_post, status, status_reason, format, body, body_html, rendered_version, quote_of_post_id, edit_count, edited_at, edited_by, edit_reason, reaction_count, ip_hash, deleted_at, created_at, updated_at | `status`: `published`, `pending`, `hidden`, `deleted`, `rejected`; `deleted_at` markiert zusätzlich das Löschen des Inhalts bei der DSGVO-Anonymisierung; `ip_hash` ist ein HMAC, keine Klar-IP | v27 |
| `community_post_revisions` | id, post_id, title, body, format, edited_by, edit_reason, created_at | Bearbeitungsverlauf; `title` nur beim ersten Beitrag eines Themas | v27 |
| `community_attachments` | id, post_id, user_id, storage_path, original_name, mime_type, extension, file_size, sha256, width, height, has_preview, download_count, upload_token, created_at | Anhänge; die Datei liegt im privaten Speicher (Bereich `community`), `storage_path` ist relativ | v27 |
| `community_drafts` | user_id, target_type, target_id, title, body, updated_at | Server-Entwürfe, einer je Ziel (`target_type` `forum` = neues Thema, `topic` = Antwort) | v27 |
| `community_reactions` | post_id, user_id, reaction, created_at | Eine Reaktion je Mitglied und Beitrag (`reaction` = Schlüssel aus der Admin-Auswahl, Standard `like`) | v27 |
| `community_subscriptions` | user_id, target_type, target_id, mode, notified_at, created_at | `target_type` `topic` oder `forum`; `mode`: `instant`, `daily`, `weekly`, `none` (nur In-App) | v27 |
| `community_read_states` | user_id, topic_id, last_read_post_id, updated_at | Letzter gelesener Beitrag je Mitglied und Thema (`last_read_post_id` steigt nur) | v27 |
| `community_forum_read_marks` | user_id, forum_id, marked_at | „Alles bis hier gelesen“ je Forum; `forum_id = 0` gilt global | v27 |
| `community_polls` | id, topic_id, question, max_choices, results_visibility, allow_change, is_public_voters, ends_at, voter_count, created_at | Höchstens eine Umfrage je Thema | v27 |
| `community_poll_options` | id, poll_id, label, vote_count, sort_order | Antwortoptionen; `vote_count` ändert sich in derselben Transaktion wie die Stimme | v27 |
| `community_poll_votes` | poll_id, option_id, user_id, created_at | Stimmen; bei Mehrfachauswahl eine Zeile je Option | v27 |
| `community_ignores` | user_id, ignored_user_id, created_at | Ignorierte Mitglieder; Benachrichtigungen beachten sie, die DSGVO-Löschung entfernt beide Seiten | v27 |
| `community_user_stats` | user_id, topic_count, post_count, reactions_received, reactions_given, solutions_count, reputation, trust_level, trust_level_locked, topics_read, days_visited, rank_id, custom_title, signature, signature_html, settings_json, last_post_at, last_seen_at, updated_at | Zähler, Vertrauensstufe (`trust_level` 0–4, `trust_level_locked` = von der Moderation festgesetzt), Rang, Signatur und Einstellungen (`settings_json`) | v27 |
| `community_ranks` | id, title, title_en, min_posts, color, icon, sort_order | Ränge nach Beitragszahl (`min_posts`) oder manuell (`min_posts` NULL) | v27 |
| `community_badges` | id, slug, title, title_en, description, description_en, icon, tier, rule_json, is_active | Abzeichen; `rule_json` NULL = nur manuell vergeben | v27 |
| `community_user_badges` | user_id, badge_id, granted_by, reason, granted_at | Vergebene Abzeichen | v27 |
| `community_reports` | id, target_type, target_id, forum_id, reporter_id, reason, message, status, resolution_note, notify_reporter, handled_by, handled_at, created_at | Meldungen; `target_type`: `post`, `topic`, `user` | v27 |
| `community_warnings` | id, user_id, issued_by, post_id, reason, points, expires_at, revoked_at, revoked_by, created_at | Verwarnungen mit 1–10 Punkten, Ablauf und Widerruf | v27 |
| `community_bans` | id, user_id, scope, reason, internal_note, issued_by, starts_at, ends_at, lifted_at, lifted_by, created_at | Sperren: `scope` `write` (nur lesen) oder `full` (kein Zugriff); `ends_at` NULL = dauerhaft | v27 |
| `community_moderation_log` | id, actor_id, action, target_type, target_id, forum_id, reason, details_json, created_at | Moderationsprotokoll ohne IP-Adressen, z. B. `topic.lock`, `topic.move`, `post.hide`, `user.ban`, `report.resolve` | v27 |
| `community_stats_daily` | day, forum_id, topics, posts, active_members, new_members, solved, median_first_reply_minutes | Tageswerte je Forum; `forum_id = 0` = gesamt | v27 |
| `community_redirects` | source_type, source_key, target_type, target_id, created_at | Weiterleitungen nach Zusammenführen oder Umbenennen (`source_key` = alte ID bzw. alter Slug) | v27 |
| `community_notify_queue` | id, kind, topic_id, post_id, actor_id, detail, phase, cursor_user_id, attempts, steps, lease_token, locked_until, created_at, updated_at | Zustellaufträge der Benachrichtigungen: ein Auftrag je Ereignis, Cursor und Lease des Cron-Laufs; erledigte Aufträge werden gelöscht | v27 |

**Rechte und Rolle (`capabilities_v27`).** Die Community bringt sechs Capabilities mit (`community.view`, `community.participate`, `community.moderate`, `community.ban`, `community.manage`, `community.view_private_data`) und die Systemrolle `moderator`. Den Katalog führt `RolesModule::CAPABILITIES['community']`, Namen und Standards `CMS\Services\Community\Support\CommunityCapabilities`. Der Update-Schritt trägt die Standardrechte einmalig in `role_permissions` ein (Marker: Option `capabilities_v27`). Er überschreibt nie eine vorhandene Zeile, ein ausdrücklicher Entzug bleibt also wirksam, und legt `role_permissions` bei Bedarf selbst an. Fehlt der Marker, meldet das Datenbank-Update `option:capabilities_v27` und wiederholt den Schritt.

### Fremdschlüssel

Mit dem Präfix `cms_` tragen elf ältere Fremdschlüssel feste Namen (`fk_…`), alle übrigen vergibt der Server. Seit 4.5.3 gilt das bei einem anderen Präfix für alle, damit sich zwei neue Installationen eine Datenbank teilen können. Vorhandene Tabellen behalten ihre Namen.

Nur die folgenden 32 Beziehungen sind als Fremdschlüssel angelegt. Alle anderen Bezüge, darunter sämtliche Tabellen aus v26 und v27, sichern die Dienste. Wer Zeilen aus solchen Tabellen löscht, entfernt abhängige Zeilen selbst; die DSGVO-Löschung (`dsgvo_delete_data`) tut das für personenbezogene Daten.

| Tabelle.Spalte | verweist auf | beim Löschen |
|---|---|---|
| `user_meta.user_id` | `users.id` | mitlöschen |
| `plugin_meta.plugin_id` | `plugins.id` | mitlöschen |
| `messages.sender_id` | `users.id` | mitlöschen |
| `messages.recipient_id` | `users.id` | mitlöschen |
| `favorites.user_id` | `users.id` | mitlöschen |
| `favorites.post_id` | `posts.id` | mitlöschen |
| `notifications.user_id` | `users.id` | mitlöschen |
| `post_tag_rel.post_id` | `posts.id` | mitlöschen |
| `post_tag_rel.tag_id` | `post_tags.id` | mitlöschen |
| `post_category_rel.post_id` | `posts.id` | mitlöschen |
| `post_category_rel.category_id` | `post_categories.id` | mitlöschen |
| `form_submissions.form_id` | `form_forms.id` | mitlöschen |
| `form_submission_files.submission_id` | `form_submissions.id` | mitlöschen |
| `downloads_items.category_id` | `downloads_terms.id` | auf NULL setzen |
| `downloads_versions.download_id` | `downloads_items.id` | mitlöschen |
| `downloads_item_terms.download_id` | `downloads_items.id` | mitlöschen |
| `downloads_item_terms.term_id` | `downloads_terms.id` | mitlöschen |
| `downloads_property_values.download_id` | `downloads_items.id` | mitlöschen |
| `downloads_usage.download_id` | `downloads_items.id` | mitlöschen |
| `downloads_images.download_id` | `downloads_items.id` | mitlöschen |
| `downloads_sources.category_id` | `downloads_terms.id` | auf NULL setzen |
| `downloads_source_items.source_id` | `downloads_sources.id` | auf NULL setzen |
| `downloads_source_items.download_id` | `downloads_items.id` | auf NULL setzen |
| `downloads_source_items.version_id` | `downloads_versions.id` | auf NULL setzen |
| `downloads_source_releases.item_id` | `downloads_source_items.id` | mitlöschen |
| `downloads_source_releases.version_id` | `downloads_versions.id` | auf NULL setzen |
| `downloads_source_runs.source_id` | `downloads_sources.id` | mitlöschen |
| `accessibility_findings.check_id` | `accessibility_checks.id` | mitlöschen |
| `view_as_requests.view_id` | `view_as_sessions.id` | mitlöschen |
| `feeds_sources.category_id` | `feeds_categories.id` | mitlöschen |
| `feeds_items.source_id` | `feeds_sources.id` | mitlöschen |
| `feeds_fetch_queue.source_id` | `feeds_sources.id` | mitlöschen |

### Bedarfsweise angelegte Tabellen

Diese Tabellen stehen nicht in `getSchemaQueries()`. Der jeweilige Dienst legt sie beim ersten Zugriff mit `CREATE TABLE IF NOT EXISTS` an; das Datenbank-Update prüft sie nicht.

| Tabelle | Angelegt von | Zweck |
|---|---|---|
| `seo_meta` | `SEO\SeoMetaRepository` | SEO-Felder je Seite und Beitrag |
| `seo_dashboard_trends` | `SeoTrendService` | Verlauf der SEO-Kennzahlen |
| `redirect_rules`, `not_found_logs` | `RedirectService` (Weiterleitungen auch Plugin `cms-importer`) | Weiterleitungen und 404-Protokoll |
| `firewall_rules` | `SecurityRuntimeService`, `FirewallModule` | Regeln der Firewall |
| `cookie_categories`, `cookie_services` | `CookieManagerModule` | Kategorien und Dienste der Einwilligung |
| `privacy_requests` | `MemberService`, `PrivacyRequestsModule`, `DeletionRequestsModule` | DSGVO-Anfragen (Auskunft, Löschung) |
| `role_permissions` | `RolesModule`, `cms_ensure_role_permissions_table()`, `CommunityCapabilities` | Abweichungen je Rolle und Recht (`granted` 1 oder 0) |
| `menus`, `menu_items` | `MenuEditorModule` | Navigationsmenüs |
| `error_reports` | `ErrorReportService` | Fehlerberichte aus dem Admin |
| `feature_usage` | `FeatureUsageService` | Nutzung von Admin- und Mitgliederfunktionen je Tag, Funktion und Besucher (nur mit Statistik-Einwilligung). `session_id` enthält seit 4.3.6 den Besucherschlüssel `vk1:…` (`Services\VisitorKey`) bzw. ohne Sitzung eine Ersatzkennung `fallback-…`; Bestandszeilen stellt die Datenübernahme `schema_v29_visitor_keys` um. `user_id` wird beim Löschen des Kontos geleert. Frist 180 Tage |
| `import_log`, `import_meta`, `import_items` | Plugin `cms-importer` (`import_items` auch `SettingsModule`) | WordPress-Import; `import_log` seit Plugin 3.2.0 (365CMS 4.3.0) mit `position`, `items` und `state_json` (Stand eines schrittweisen Imports). Seit 365CMS 4.3.6 legt das Plugin die Tabellen bei der Aktivierung an und ergänzt Spalten nur, wenn der gespeicherte Schemastand (Option `cms_importer_db_version`) abweicht, nicht mehr in jeder Anfrage |

Einige Dienste legen außerdem Tabellen des Basisschemas vorsorglich selbst an, falls sie fehlen (z. B. `TrackingService`, `ThemeCustomizer`, `SubscriptionManager`, `InvoiceService`). Maßgeblich für Neuinstallation und Update ist immer `getSchemaQueries()`.

### Schema-Verlauf

#### Schema v23 (3.4.13)

- `posts`: Index `idx_status_published (status, published_at)` für Blog-, Archiv- und Feed-Listen.
- `posts`: `title_en`, `content_en` und `excerpt_en` stehen im Basisschema. Vorher ergänzte sie nur der Admin, frische Installationen lieferten bis dahin auf `/blog` einen Fehler 500.
- `settings`: Index `idx_key` entfernt; er doppelte den eindeutigen Schlüssel auf `option_name`.

#### Schema v24

- `post_revisions`: `revision_type` (Standard `legacy` für Bestandszeilen), `created_by` (Auslöser; `author_id` bleibt der Beitragsautor), `featured_image`, `meta_title`, `meta_description` (`NULL` = nicht erfasst, die Wiederherstellung behält dann den aktuellen Wert) und `fingerprint`.
- Präferenzen der Admin-Oberfläche liegen in bestehenden Tabellen: `user_meta` (`admin_ui_prefs`) und `settings` (`admin_plugin_site_assignments`, `admin_sites`, `admin_menu_profile`).

#### Schema v25

- neue Tabellen `admin_menu_layouts` und `batch_jobs`;
- Papierkorb für Seiten, Beiträge und Hub-Sites: `previous_status`, `trash_slug`, `trash_slug_en`, `trashed_at`, `trashed_by` und Index `idx_trashed_at` (Hub-Sites nur `trashed_*`);
- `planned_at` in `posts` und `pages` für den Redaktionskalender (veröffentlicht nichts);
- `page_revisions.created_by`;
- die 30 Tabellen aus `FEATURE_TABLES` für die in den Core übernommenen Funktionen (Formulare, Downloads, Feed-Aggregator, Knowledgebase, Newsletter, Übersetzungsstatus, Suchstatistik, Medien-Papierkorb).

Stand nach v25: 76 Tabellen.

#### Schema v26 (4.1.0)

- die 14 Tabellen aus `FEATURE_TABLES_V26` (Passwort-Historie, SSO, Medien-Verwendung, Freigabe-Workflow, Vorlagen, Offsite-Sicherung, Webhooks, Zahlungen, Rechnungen);
- `users.password_changed_at`, `passkey_credentials.user_verified`;
- Ablauf und Prüfung in `posts`, `pages` und `kb_entries` (`expires_at`, `review_due_at`, `expiry_notified_at`, `review_notified_at`) mit den Indizes `idx_expires`/`idx_review_due` bzw. `idx_kb_expires`/`idx_kb_review_due`;
- Zahlungsanbieter in `orders` (`provider`, `provider_checkout_id`, `paid_at`, Index `idx_provider_checkout`) und `user_subscriptions` (`provider`, `provider_subscription_id`, `current_period_end`, Index `idx_provider_sub`);
- neuer Status `pending` („Zur Prüfung“) für Seiten und Beiträge, ohne Schemawechsel; öffentliche Abfragen bleiben bei `status = 'published'`.

#### Schema v27 (4.2.0)

- die 28 Tabellen aus `FEATURE_TABLES_V27` (Community);
- `notifications`: `group_key`, `event_count` und Index `idx_user_group`;
- einmaliger Rechte-Schritt `capabilities_v27`.

Innerhalb von v27 kamen ohne neue Versionsnummer hinzu: `community_notify_queue`, `community_badges.description_en`, die Indizes `idx_community_topics_unanswered_all` und `idx_community_topics_solved` und seit 4.2.12 die Indizes für die Startseite „Beliebt“ und die Admin-Listen (`posts`, `users`, `form_submissions`). Bestehende Installationen erhalten sie über die Laufzeitprüfung; das Datenbank-Update prüft sie über die Integritätslisten.

#### Schema v28 (4.3.0)

- die Tabelle `alert_state` (`FEATURE_TABLES_V28`) mit den Indizes `idx_open` (`resolved_at`, `severity`, `last_raised_at`) und `idx_source` (`source`, `last_raised_at`); keine bestehende Tabelle ändert Spalten oder Indizes;
- einmaliger Schritt `capabilities_v28` (`Services\Alerts\AlertSchema`): Recht `manage_alerts` für `admin` (Alarme ändern und bestätigen; ansehen bleibt bei `manage_system`), vorhandene Zeilen in `role_permissions` werden nie überschrieben; danach Übernahme von `security_alerts.last_sent` in `alert_state`. Je Sicherheitsart mit gültigem Zeitpunkt entsteht eine entwarnte Zeile `security.bruteforce`, `security.antispam` oder `security.firewall` mit `last_sent_at` = Zeitpunkt der letzten Mail, umgerechnet von der Zeitzone der Installation in UTC. So gilt der Cooldown der Sicherheitsalarme nach dem Update weiter, und es kommen nicht sofort alle Sicherheitsmails erneut. Vorhandene Zeilen bleiben unverändert (`INSERT IGNORE`), die Einstellung aus 4.2 bleibt stehen. Der Marker entsteht erst, wenn beides geschrieben ist;
- Rückweg: Ein Code-Stand von 4.2 läuft gegen ein v28-Schema weiter (die zusätzliche Tabelle wird ignoriert); sein Datenbank-Update verweigert den Schema-Downgrade.

#### Schema v29 (4.3.6)

Nur hinzufügend: keine Spalte und kein Index wird entfernt oder umgebaut.

- Tabellen `spam_blacklist` und `monitoring_trends` (`FEATURE_TABLES_V29`). Beide legten bisher nur ihre Dienste bei Bedarf an; auf einer frischen Installation fehlten sie, und jede anonyme Kommentar- oder Formulareinsendung bzw. jeder Aufruf von Systeminfo und Monitoring schrieb einen Datenbankfehler ins Fehlerprotokoll. Leser prüfen seitdem vorher, ob die Tabelle existiert (`AntispamService`, `MonitoringTrendService::hasTrendTable()`). Eine vorhandene `spam_blacklist` ohne eindeutigen Schlüssel verliert beim Update exakte Duplikate (gleicher Typ und Wert, die älteste Zeile bleibt) und erhält `uniq_type_value`;
- Indizes `posts.idx_posts_author_status_published (author_id, status, published_at)` für das Autorenarchiv, `comments.idx_comments_post_status_date (post_id, status, post_date)` für die Kommentarliste eines Beitrags, `post_tag_rel.idx_post_tag_rel_tag_sort (tag_id, sort_at, post_id)` für Tag-Archiv und Tag-Feed und `media.idx_media_filepath (filepath(191))` für den Alternativtext eines Bildes nach Dateipfad (Titelbilder im Standard-Theme; ohne Index las jede Abfrage die ganze Mediathek);
- Indizes je Sprache `posts.idx_posts_author_locale_de (author_id, status, has_locale_de, published_at)` und `idx_posts_author_locale_en` (`SchemaV29::LOCALE_INDEXES`): Liste und Gesamtzahl des Autorenarchivs kommen ganz aus dem Index, auch auf der letzten Seite. Über `(author_id, status, published_at)` musste die Datenbank für jeden übersprungenen Beitrag die Zeile lesen, um die Sprache zu prüfen (ein Autor mit 54 000 Beiträgen, letzte Seite: rund 0,8 s). Sie entstehen, sobald die generierten Spalten `has_locale_*` existieren: in der Laufzeitprüfung (`ensurePostLocaleColumns()`) bis 5 000 Beiträge, sonst im Datenbank-Update;
- Spalte `post_tag_rel.sort_at` (seit v30 `DATETIME`), angehängt; auf MySQL 8 und MariaDB ab 10.3 ohne Tabellenumbau;
- Datenübernahmen (`Services\Schema\SchemaV29`), je mit Marke in `settings`, in Stapeln von 500 bis 5 000 Zeilen und wiederholbar:
  - `schema_v29_published_at`: Veröffentlichte Beiträge ohne `published_at` erhalten `created_at`. `updated_at` bleibt unverändert. Der frühere Schritt von v12 lief bei jedem Migrationslauf ungebremst über die ganze Tabelle; er ist durch diesen ersetzt. Derselbe Abgleich läuft danach täglich im Cron (`cms_cron_daily`), weil Schreiber ohne Datum (z. B. ein Inhaltsaustausch mit leerem `published_at`) solche Beiträge wieder anlegen können; solange es einen gibt, sortieren die öffentlichen Listen nach `COALESCE(published_at, created_at)` ohne Index;
  - `schema_v29_legacy_tags`: Schlagwörter aus der Freitextspalte `posts.tags` (kommagetrennt aus älteren Versionen und Importen) werden zu Einträgen in `post_tags` und `post_tag_rel`. Zerlegung und Slug wie im Beitragseditor (Komma oder Zeilenumbruch, Slug mit höchstens 100 Zeichen). Ein vorhandenes Schlagwort mit demselben Slug wird verwendet und nicht umbenannt, vorhandene Zuordnungen bleiben, `post_count` wird für berührte Schlagwörter neu gezählt. `posts.tags` selbst bleibt stehen. Bis die Marke gesetzt ist, sucht das Tag-Archiv einen unbekannten Slug noch im Freitext und merkt sich Fehltreffer je Slug (höchstens 500, bis zur nächsten Veröffentlichung); danach antwortet es ohne diese Suche mit 404. Slugs mit mehr als 200 Zeichen (aus einem Namen mit höchstens 100 Zeichen nicht möglich) sind immer sofort 404 und kommen nicht in den Merker. Alte Adressen eines Freitext-Schlagworts mit Akzent (vorher `/tag/caf` für „Café“) zeigen nach der Übernahme auf nichts mehr, das Schlagwort heißt dann wie im Beitragseditor `/tag/cafe`; eine Umleitung dafür gibt es nicht. Schlagwort-Übersicht und Schlagwortwolke zählen nur noch über `post_tag_rel`;
  - `schema_v29_tag_sort_at`: füllt `post_tag_rel.sort_at`; danach halten das Speichern eines Beitrags und der tägliche Cron-Lauf die Spalte aktuell;
  - `schema_v29_visitor_keys`: ersetzt die rohen PHP-Sitzungskennungen in `page_views.session_id`, `core_web_vitals.session_id` und `feature_usage.session_id` (Tabelle nur vorhanden, wenn die Funktionsnutzung schon erfasst wurde) durch Besucherschlüssel (`vk1:` + 32 Hex-Zeichen, HMAC-SHA256 mit einem aus `AUTH_KEY` und `SECURE_AUTH_KEY` abgeleiteten Schlüssel). Wer bisher die Tabellen lesen konnte (Sicherung, Datenbankabzug), konnte mit der Kennung eine noch laufende Sitzung übernehmen. Dieselbe Sitzung ergibt denselben Schlüssel, die Besucherzählung bleibt gleich. Schon umgestellte Werte erkennt der Schritt am Präfix und hasht sie nicht erneut. In `feature_usage` bleiben Ersatzkennungen `fallback-…` (keine Sitzung), `last_used_at` bleibt unverändert, und hat dieselbe Sitzung die Funktion am selben Tag nach dem Update schon mit Besucherschlüssel genutzt, wird die Altzeile in diese übernommen (Zähler addiert) und gelöscht;
- Laufzeit: Die automatische Migration beim ersten Request und die Laufzeitprüfung bauen die Indizes und führen die Übernahmen nur aus, wenn die betroffene Tabelle höchstens 5 000 Zeilen hat (`SchemaV29::REQUEST_ROW_LIMIT`). Sonst bleiben Index bzw. Marke offen; die Integritätsprüfung meldet sie (`index:…`, `option:schema_v29_…`), die Updates-Seite bietet das Datenbank-Update an, und der Prüfer `schema.pending` meldet es. Bis dahin arbeitet der Code ohne die neuen Indizes weiter, nur langsamer. Das Datenbank-Update (`schema:update --backup` oder *Updates*) holt alles nach;
- Rückweg: Ein Code-Stand von 4.3.5 läuft gegen ein v29-Schema weiter (zusätzliche Tabellen, Spalte und Indizes werden ignoriert); sein Datenbank-Update verweigert den Schema-Downgrade. Besucherschlüssel und übernommene Schlagwörter lassen sich nicht zurückverwandeln. Neue Aufrufe schreibt der alte Code wieder mit roher Sitzungskennung, bis der neue Code wieder läuft.

#### Schema v30 (4.4.0)

Nur hinzufügend:

- Tabellen `custom_field_groups` und `custom_fields` (`FEATURE_TABLES_V30`): Definitionen der eigenen Felder ([CUSTOM-FIELDS.md](../admin/pages-posts/CUSTOM-FIELDS.md));
- Tabellen `content_types`, `content_entries` und `content_entry_revisions` (ebenfalls `FEATURE_TABLES_V30`): eigene Inhaltstypen, ihre Einträge und Fassungen ([CONTENT-TYPES.md](../admin/pages-posts/CONTENT-TYPES.md));
- Tabellen `content_translations` und `content_translation_revisions` (ebenfalls `FEATURE_TABLES_V30`): Sprachfassungen aller Inhalte und ihre Versionen ([TRANSLATIONS.md](../admin/pages-posts/TRANSLATIONS.md)); den Spiegel der deutschen und englischen Spalten füllt der stündliche Cron-Lauf nach;
- Tabellen `link_targets` und `link_usages` (ebenfalls `FEATURE_TABLES_V30`): Links der Inhalte und ihr Prüfstand ([BROKEN-LINKS.md](../admin/seo/BROKEN-LINKS.md)); der erste Cron-Lauf füllt sie;
- Tabelle `content_edit_locks` (ebenfalls `FEATURE_TABLES_V30`): Bearbeitungssperre für Beiträge und Seiten ([POSTS.md](../admin/pages-posts/POSTS.md#gleichzeitiges-bearbeiten)); sie enthält nur flüchtige Angaben und darf jederzeit geleert werden;
- Tabellen `api_clients` und `api_client_usage` (ebenfalls `FEATURE_TABLES_V30`): Integrationen der verwalteten API und ihre Nutzung je Tag ([API-INTEGRATIONS.md](../admin/system-settings/API-INTEGRATIONS.md));
- Spalte `custom_fields_json` (`LONGTEXT NULL`), angehängt an `posts`, `pages`, `post_revisions`, `page_revisions`, `downloads_items` und `kb_entries` (`SchemaManager::CUSTOM_FIELD_VALUE_TABLES`), Format `{"v":1,"fields":{"schluessel":wert}}`. `NULL` am Inhalt: keine Werte; `NULL` in `post_revisions`: vor 4.4.0 nicht erfasst, die Wiederherstellung behält dann die aktuellen Werte;
- keine Datenübernahme.
- Rückweg: Ein Code-Stand von 4.3 läuft gegen ein v30-Schema weiter und ignoriert Tabellen und Spalte; sein Datenbank-Update verweigert den Schema-Downgrade. Im alten Code gespeicherte Revisionen enthalten keine Feldwerte.

#### Schema v31 (4.5.0)

Nur hinzufügend (`Services/Schema/SchemaV31.php`):

- Tabelle `content_drafts` (`SchemaManager::FEATURE_TABLES_V31`): Arbeitsfassungen neben der veröffentlichten Fassung;
- Spalte `source` (`VARCHAR(20) NULL`), angehängt an `post_revisions`, `page_revisions`, `content_entry_revisions` und `content_translation_revisions`: Quelle der Änderung (`CMS\Services\Content\ChangeSource`). `NULL`: Version vor 4.5.0;
- Spalten `draft` und `locale` an `content_preview_links`: Vorschau-Links auf eine Arbeitsfassung und auf eine Sprachfassung;
- in Tabellen mit mehr als 5 000 Zeilen entstehen die Spalten erst im Datenbank-Update (`php CMS/cli.php schema:update --backup`), nicht beim ersten Aufruf der Website. Bis dahin entstehen Versionen ohne Quelle, und die Integritätsprüfung meldet die fehlende Spalte;
- Rückweg: Ein Code-Stand von 4.4 läuft gegen ein v31-Schema weiter und ignoriert Tabelle und Spalten; sein Datenbank-Update verweigert den Schema-Downgrade. Arbeitsfassungen bleiben in der Datenbank und sind im alten Code nicht sichtbar.

#### Schema v32 (4.5.1)

Nur hinzufügend (`Services/Schema/SchemaV32.php`):

- Tabellen `content_notes` und `content_note_mentions` (`SchemaManager::FEATURE_TABLES_V32`): interne Notizen, Aufgaben und Erwähnungen;
- Tabellen `content_approval_stages`, `content_approval_runs` und `content_approvals`: Freigabestufen, Durchläufe und Entscheidungen;
- Tabellen `content_releases` und `content_release_items`: Release-Pakete und ihre Inhalte;
- Spalte `newsletter_campaigns.digest_json`: Auswahl einer Kampagne aus Beiträgen (`Services\Newsletter\NewsletterDigest`), `NULL` bei allen anderen;
- Spalten `newsletter_campaigns.layout` und `accent`: Aussehen einer Kampagne, leer = wie in den Einstellungen; bereits versendete Ausgaben stellt `NewsletterInstaller` auf `klar`;
- keine Datenübernahme, keine angelegten Stufen: Ohne Einrichtung bleibt die Freigabe einstufig;
- endgültiges Löschen eines Inhalts entfernt Notizen, Durchläufe und Einträge noch nicht veröffentlichter Pakete (`Services\Content\CollaborationData`), der Tageslauf holt Reste nach;
- Rückweg: Ein Code-Stand von 4.5.0 läuft gegen ein v32-Schema weiter und ignoriert die Tabellen; sein Datenbank-Update verweigert den Schema-Downgrade. Geplante Pakete erscheinen dort nicht.

#### Schema v33 (4.5.2)

Nur hinzufügend (`Services/Schema/SchemaV33.php`):

- Tabellen `upload_invitations`, `upload_submissions` und `upload_files` (`SchemaManager::FEATURE_TABLES_V33`): öffentliche Upload-Seite mit Einladungen, Einsendungen und ihren Dateien;
- keine Datenübernahme. Die Seite ist ab Werk aus, ihre Einstellungen stehen in der Gruppe `public_uploads`;
- Rückweg: Ein Code-Stand von 4.5.1 läuft gegen ein v33-Schema weiter und ignoriert die Tabellen; sein Datenbank-Update verweigert den Schema-Downgrade. Eingegangene Dateien bleiben unter `private/public-uploads/` liegen.

#### Schema v34 (4.5.3)

Nur hinzufügend (`Services/Schema/SchemaV34.php`):

- Tabelle `downloads_images` (`SchemaManager::FEATURE_TABLES_V34`): Screenshots der Downloads;
- Tabellen `downloads_sources`, `downloads_source_items`, `downloads_source_releases` und `downloads_source_runs`: Verbindungen zu GitHub, ihre Ziele, Releases und Berichte. Wird ein Download, eine Version oder eine Kategorie gelöscht, leert die Datenbank den Verweis; so bleibt bekannt, dass ein Ziel schon einmal übernommen war;
- Spalten `cover_texts_json` und `cover_source_url` an `downloads_items` und `image_media` an `downloads_terms`, angehängt am Tabellenende;
- keine Datenübernahme. Einstellungen in der Gruppe `downloads`: `show_card_images` (`0`, auch bei Neuinstallationen) und `source_run_retention_days` (`90`, `0` = unbegrenzt); der Zugangsschlüssel für GitHub steht verschlüsselt in `downloads_github.token`;
- der Zwischenspeicher unter `private/download-sources/` gehört nicht in die Sicherung, der nächste Abgleich lädt ihn neu;
- Rückweg: Ein Code-Stand von 4.5.2 läuft gegen ein v34-Schema weiter und ignoriert Tabellen und Spalten; sein Datenbank-Update verweigert den Schema-Downgrade. Übernommene Downloads bleiben erhalten.

#### Schema v35 (4.5.4)

Nur hinzufügend (`Services/Schema/SchemaV35.php`):

- Tabelle `admin_list_views` (`SchemaManager::FEATURE_TABLES_V35`): gespeicherte Ansichten der Listen in der Verwaltung. Die persönlichen Vorlieben eines Kontos stehen in `user_meta` unter `admin_list_prefs`;
- Tabellen `accessibility_checks` und `accessibility_findings`: geprüfte Inhalte und Funde des Prüfers für Barrierefreiheit;
- Tabellen `view_as_sessions` und `view_as_requests`: Protokoll der Funktion „Als Benutzer ansehen“;
- keine Datenübernahme und keine neuen Einträge in `settings`. Ohne Eintrag gelten: `view_as_enabled` = `0`, `accessibility_check_enabled` = `1`, `data_retention_view_as_days` = `180` (mindestens 90, `0` = unbegrenzt);
- neue Rechte `lists.share` und `users.view_as`, ab Werk nur für die Rolle `admin`;
- nach dem Einspielen einer Sicherung von vor v35 bleiben die Tabellen stehen. Die Migration entfernt dann Ansichten, Kontobezüge und Prüfstände, deren Konto oder Inhalt es nicht mehr gibt, weil die Datenbank diese Nummern neu vergibt;
- Rückweg: Ein Code-Stand von 4.5.3 läuft gegen ein v35-Schema weiter und ignoriert die Tabellen; sein Datenbank-Update verweigert den Schema-Downgrade.

#### Schema v36 (4.6.0)

Nur hinzufügend (`Services/Schema/SchemaV36.php`), keine neue Tabelle:

- Spalten `einvoice_format`, `einvoice_version`, `xml_path` und `xml_sha256` am Ende von `invoices`, dazu der Index `idx_invoices_einvoice` (`einvoice_format, issued_at`) für den Filter der Rechnungsliste. Über 5 000 Rechnungen entstehen sie erst im Datenbank-Update;
- keine Datenübernahme: Vorhandene Rechnungen behalten NULL und bleiben einfache PDF;
- fehlen die Spalten, entstehen Rechnungen wie in 4.5.4, und die E-Rechnung lässt sich nicht einschalten;
- keine neuen Einträge in `settings`. Ohne Eintrag gelten in der Gruppe `invoices`: `einvoice_mode` = `off`, `einvoice_allow_xrechnung` = `0`, `sender_country_code`, `sender_contact` und `sender_phone` leer;
- die Beschreibung der Tabelle nennt acht statt zehn Jahre Aufbewahrung;
- nach dem Einspielen einer Sicherung von vor v36 ergänzt die Migration Spalten und Index wieder;
- Rückweg: Ein Code-Stand von 4.5.4 läuft gegen ein v36-Schema weiter und ignoriert die Spalten; sein Datenbank-Update verweigert den Schema-Downgrade.

#### Schema v37 (4.6.1)

Nur hinzufügend (`Services/Schema/SchemaV37.php`):

- Tabellen `role_content_rules` und `role_content_rule_categories` (Bereiche der Rollen) sowie `access_rules` und `access_rule_conditions` (Zugriffsregeln), zusammen `SchemaManager::FEATURE_TABLES_V37`. Ab Werk sind alle leer, und die Rechte gelten wie in 4.6.0;
- Spalte `access_rule_id` am Ende von `posts`, `pages`, `content_entries` und `post_categories` mit je einem Index (`idx_posts_access_rule`, `idx_pages_access_rule`, `idx_content_entries_access_rule`, `idx_post_categories_access_rule`). Über 5 000 Zeilen entstehen Spalte und Index erst im Datenbank-Update;
- zwei Merker in `settings`, sobald es Regeln gibt: `content_area_rules_used` und `content_access_rules_used`. Fehlt der Eintrag oder steht er auf `0`, fragt das CMS die Regeln nicht ab. Jeder Lauf des Datenbank-Updates vergleicht die Merker mit den Tabellen und setzt sie neu;
- neues Recht `content.editors`, ab Werk nur für die Rolle `admin`;
- eine Sicherung von vor v37 enthält die Tabellen nicht, sie bleiben beim Einspielen stehen. Die Migration entfernt danach Regeln für Rollen und Inhaltstypen, die es nicht mehr gibt, und Zuordnungen zu fehlenden Kategorien, weil die Datenbank deren Nummern neu vergibt;
- Rückweg: Ein Code-Stand von 4.6.0 läuft gegen ein v37-Schema weiter, beachtet aber weder Bereiche noch Zugriffsregeln. Geschützte Inhalte sind dann öffentlich; sein Datenbank-Update verweigert den Schema-Downgrade.

#### Schema v38 (4.6.2)

Nur hinzufügend (`Services/Schema/SchemaV38.php`), ohne Übernahme von Daten:

- Tabelle `trial_uses` (`SchemaManager::FEATURE_TABLES_V38`), ab Werk leer;
- Spalten `access_after_days` und `access_for_days` am Ende von `posts`, `pages` und `content_entries`. NULL heißt ohne Zeitangabe, der Inhalt ist dann wie in 4.6.1 sofort und ohne Ablauf freigegeben;
- Spalten `access_since` und `paused_at` am Ende von `user_subscriptions` mit dem Index `idx_plan_since` (`plan_id, status, access_since`). Vorhandene Abos behalten NULL; den Beginn rechnet `Membership` aus den früheren Abos des Kontos;
- Spalte `plan_since` am Ende von `user_groups`. NULL heißt unbekannt, dann zählt der Beitritt des Mitglieds;
- Spalte `trial_days` am Ende von `subscription_plans`, überall 0;
- über 5 000 Zeilen entstehen Spalten und Index erst im Datenbank-Update. Bis dahin gilt alles wie in 4.6.1;
- `SubscriptionManager::createTables()` ergänzt die Spalten ebenfalls, falls seine Tabellen erst dort entstehen;
- eine Sicherung von vor v38 enthält `trial_uses` nicht, die Zeilen bleiben beim Einspielen stehen. Die Migration löst danach Verweise auf fehlende Konten und Abos, weil die Datenbank deren Nummern neu vergibt; der Prüfwert des Postfachs bleibt;
- Rückweg: Ein Code-Stand von 4.6.1 läuft gegen ein v38-Schema weiter, beachtet aber weder Zeitangabe noch Pause. Inhalte mit Wartezeit sind dann für alle Berechtigten offen; sein Datenbank-Update verweigert den Schema-Downgrade.

### Wichtige Optionen in `settings`

| Option | Inhalt |
|---|---|
| `db_schema_version` | Schemastand der Datenbank (Migration) |
| `installed_cms_version`, `installed_cms_schema_version`, `installed_cms_updated_at` | Stand nach dem letzten erfolgreichen Datenbank-Update |
| `db_migration_failures` | Fehler des letzten Migrationslaufs (JSON); leer nach einem fehlerfreien Lauf |
| `capabilities_v27` | Marker des einmaligen Rechte-Schritts der Community |
| `capabilities_v28` | Marker des einmaligen Schritts von v28 (Recht `manage_alerts`, Übernahme von `security_alerts.last_sent`) |
| `content_area_rules_used`, `content_access_rules_used`, `content_access_schedules_used` | Merker (4.6.1, der dritte 4.6.2): Es gibt Bereichsregeln, Zugriffsregeln oder Zeitangaben an Inhalten. Nicht von Hand ändern: Ein falsches `0` schaltet die Regeln ab; beim dritten fehlen Inhalte mit Zeitangabe in Listen. Der Alarm `content.rule_flags` meldet das, das Datenbank-Update behebt es |
| `timezone_applied` | Zone, in der die `DATETIME`-Spalten gespeichert sind (seit 4.4.0) |
| `schema_v30_utc_<tabelle>` | Umstellung von `published_at` bzw. `sort_at` auf `DATETIME` läuft oder ist abgebrochen; verschwindet mit ihrem Abschluss |
| `schema_v30_date_format` | das Datumsformat ab Werk ist auf `long` umgestellt |
| `schema_v29_published_at`, `schema_v29_legacy_tags`, `schema_v29_tag_sort_at`, `schema_v29_visitor_keys` | Marken der Datenübernahmen von v29 (Wert: Zeitpunkt in UTC); erst gesetzt, wenn der Schritt vollständig gelaufen ist |
| `security_alerts.last_sent` | Zeitpunkt der letzten Sicherheitsmail je Art (`bruteforce`, `antispam`, `firewall`), JSON aus 4.2; bleibt nach dem Update stehen |
| `posts_locale_columns` | `1`, sobald die generierten Sprachspalten von `posts` nutzbar sind |
| `cms_knowledgebase_version`, `cms_newsletter_version` | Stand der Tabellen von Knowledgebase und Newsletter |
| `active_plugins` | JSON-Liste der aktiven Plugin-Slugs |
| `active_theme` | aktives Theme |
| `admin_plugin_site_assignments` | Plugin-Zuweisung je Site: JSON `{"<plugin-slug>": ["<site-key>", …]}`; Plugins ohne Eintrag gelten für alle Sites ([../admin/plugins/PLUGINS.md](../admin/plugins/PLUGINS.md#plugin-zuweisung)) |
| `admin_menu_profile` | Profil der Admin-Seitenleiste: `classic` (Standard), `structured` oder `custom` ([../admin/ADMIN-MENU.md](../admin/ADMIN-MENU.md)) |
| `admin_sites` | Site-Liste der Admin-Oberfläche (JSON mit `key`, `label`, `url`, `accent`, `accent_soft`, `accent_strong`, `hosts`); ohne Option gilt `SITE_URL` als einzige Site ([../admin/system-settings/MULTISITES.md](../admin/system-settings/MULTISITES.md)) |
| `site_name`, `site_url`, `language`, … | allgemeine Einstellungen ([../admin/system-settings/SYSTEM.md](../admin/system-settings/SYSTEM.md)) |
| `seo_*`, `perf_*`, `firewall_*`, `antispam_*`, `cookie_*`, `member_*`, `legal_*`, `cms_loginpage_*` | Einstellungen der jeweiligen Bereiche |
| Gruppen über `SettingsService` (`mail`, `core_modules`, `ai.*`, `cron`, `community`, …) | gruppierte, teils verschlüsselte Werte. Geheimnisse liegen als `enc:v2:<alg>:<Schlüssel-ID>:<Daten>` vor (`CryptoService`); ältere `enc:`-Werte werden automatisch neu verschlüsselt. Die Gruppe `cron` enthält `last_run_at`, `last_run_status` (`ok`/`failed`), `last_run_task` und `last_error` des letzten Laufs |

### Sicherheitsrelevante Schlüssel in `user_meta`

| Schlüssel | Inhalt |
|---|---|
| `mfa_enabled`, `mfa_secret`, `mfa_pending_secret` | Status und Geheimnisse der TOTP-Anmeldung; die Geheimnisse verschlüsselt (`enc:v2:…`, Kontext Konto und Feld), Klartext älterer Versionen wird beim Lesen bzw. beim Start umgestellt |
| `auth_token_version` | Zähler für „Überall abmelden“; fließt in den Fingerabdruck der Sitzung und den `pwf`-Claim der API-Tokens ein |
| `email_verification_token`, `email_verification_expires`, `email_verified_at` | Bestätigung neuer Konten (Token als SHA-256-Hash) bzw. Zeitpunkt der letzten Bestätigung |
| `pending_email`, `pending_email_token`, `pending_email_expires` | ausstehende Änderung der E-Mail-Adresse; Token als SHA-256-Hash über Token und neue Adresse, 48 Stunden gültig |

Ebenfalls je Konto, aber nicht sicherheitsrelevant: `admin_ui_prefs` (`AdminUiPreferenceService`) speichert als JSON den eingeklappten Zustand der Seitenleiste (`sidebar_collapsed`), auf- oder zugeklappte Gruppen und Plugin-Einträge (`groups`, höchstens 200 Schlüssel) und den gewählten Site-Kontext (`site`).

### Hinweise für Entwickler

- Tabellennamen immer über `getPrefix()` bzw. `prefix()` bilden, nie fest schreiben.
- Werte nie in SQL einsetzen, sondern Platzhalter `?` verwenden.
- Eine neue Core-Tabelle bekommt ihre Definition nur in `getSchemaQueries()`, einen Eintrag in der passenden Liste (`FEATURE_TABLES…`), einen Migrationsschritt und eine höhere `SCHEMA_VERSION` in `SchemaManager` und `MigrationManager`.
- Ein nachträglicher Index braucht nur die Zeile im `CREATE` von `getSchemaQueries()` und einen Eintrag in `REQUIRED_INDEXES`; Laufzeitprüfung und Datenbank-Update legen ihn bei Bestandsinstallationen an. Kann die Tabelle groß werden (Beiträge, Kommentare, Statistik), gehört er zusätzlich in `SchemaV29::DEFERRED_INDEXES` (bzw. die Liste einer späteren Version), damit er nicht im Web-Request entsteht.
- Code, der einen Index oder eine Datenübernahme von v29 braucht, muss auch ohne sie korrekt arbeiten (das Update kann ausstehen). `SchemaV29::isDone($db, SchemaV29::MARKER_…)` sagt, ob eine Übernahme gelaufen ist.
- Sitzungsbezogene Statistik speichert nie `session_id()` selbst, sondern `VisitorKey::forCurrentSession()`.
- Spalten nur nach `columnExists()` ergänzen (`ALTER TABLE … ADD COLUMN`).
- Plugin-Tabellen idempotent mit `CREATE TABLE IF NOT EXISTS` anlegen, am besten über `Database::runSchemaOnce()`, und personenbezogene Daten bei `dsgvo_delete_data` löschen.
- Ohne Fremdschlüssel muss der Dienst, der löscht, abhängige Zeilen selbst entfernen.

### Verwandte Dokumente

[ARCHITECTURE.md](ARCHITECTURE.md) · [CORE-CLASSES.md](CORE-CLASSES.md) · [CONTENT-TYPE-PROVIDERS.md](CONTENT-TYPE-PROVIDERS.md) · [../admin/system-settings/UPDATES.md](../admin/system-settings/UPDATES.md) · [../admin/system-settings/BACKUP.md](../admin/system-settings/BACKUP.md)
