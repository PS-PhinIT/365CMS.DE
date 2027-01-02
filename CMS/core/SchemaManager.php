<?php
/**
 * SchemaManager – DB-Schema-Erstell-Klasse (H-10)
 *
 * Verantwortlich für:
 * - Erstellung aller CMS-Tabellen (CREATE TABLE IF NOT EXISTS)
 * - Anlegen des Standard-Admin-Accounts beim Erst-Setup
 *
 * Ausgelagert aus Database.php, um die God-Klasse aufzuteilen.
 * Wird von Database::__construct() und Database::repairTables() aufgerufen.
 *
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS;

use PDO;
use PDOException;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists(__NAMESPACE__ . '\\SchemaManager', false)) {
    if (!defined('CMS_SCHEMA_MANAGER_LOADED')) {
        define('CMS_SCHEMA_MANAGER_LOADED', true);
    }

class SchemaManager
{
    /**
     * Flag-Datei-Version – erhöhen wenn Schema geändert wird.
     *
     * v26 (Release 4.1.0): Tabellen FEATURE_TABLES_V26 und die Spalten der Bereiche 1–5. Neuinstallationen legen sie
     * über getSchemaQueries() an, Updates über MigrationManager (Schritt v26) und zusätzlich die Laufzeitprüfung
     * ensureFeatureSchema() (DOC_PLAN/v4/4.1-SCHEMA-v26.md §1).
     *
     * v27 (Release 4.2.0, Entwicklungsstand): die 28 Tabellen FEATURE_TABLES_V27 des Community-Moduls und der
     * einmalige Update-Schritt `capabilities_v27` (Rechte `community.*`, Rolle `moderator`); gleicher Aufbau wie v26
     * (DOC_PLAN/v4/4.2-DATA-MODEL.md; HANDOFF-PR2-PR5.md archiviert: `git show 7070b4eaf^:DOC_PLAN/v4.2/HANDOFF-PR2-PR5.md`).
     *
     * v28 (Release 4.3.0): Tabelle FEATURE_TABLES_V28 (`alert_state`, Zustand der Alarme) und der einmalige Update-Schritt
     * `capabilities_v28` (Recht `manage_alerts`, Übernahme von `security_alerts.last_sent`; Services\Alerts\AlertSchema);
     * keine bestehende Tabelle ändert Spalten oder Indizes (DOC_PLAN/v4/4.3-DATA-MODEL.md).
     *
     * v29 (Release 4.3.6, AP-436-23, nur hinzufügend): Tabellen FEATURE_TABLES_V29 (`spam_blacklist`, `monitoring_trends`, bisher
     * nur zur Laufzeit angelegt), Spalte `post_tag_rel.sort_at`, die Indizes aus Services\Schema\SchemaV29::DEFERRED_INDEXES und die
     * Datenübernahmen aus Services\Schema\SchemaV29 (`published_at`, Legacy-Schlagwörter, gehashte Sitzungskennungen). Indexaufbau
     * und Übernahmen auf großen Tabellen laufen nur im Datenbank-Update, nicht im Web-Request (DOC_PLAN/v4/4.3.6-AUDIT.md F8-1).
     *
     * v30 (Release 4.4.0, Entwicklungsstand, nur hinzufügend): Tabellen FEATURE_TABLES_V30 (eigene Felder und Inhaltstypen) und die Spalte
     * `custom_fields_json` an `posts`, `pages`, `post_revisions`, `page_revisions`, `downloads_items` und `kb_entries` (Services\Content\CustomFields, V44-01).
     *
     * v31 (Release 4.5.0, nur hinzufügend): Tabelle `content_drafts` (Arbeitsfassungen, FEATURE_TABLES_V31) und die Spalten aus
     * Services\Schema\SchemaV31::COLUMNS (Quelle einer Version, Vorschau-Links auf Arbeitsfassungen).
     *
     * v32 (Release 4.5.1, nur hinzufügend): Tabellen FEATURE_TABLES_V32 (Notizen, Freigabestufen, Release-Pakete) und die
     * Spalte `newsletter_campaigns.digest_json` (Kampagnen aus Beiträgen). Es werden keine Daten übernommen.
     *
     * v33 (Release 4.5.2, nur hinzufügend): Tabellen FEATURE_TABLES_V33 (öffentliche Upload-Seite). Es werden keine Daten übernommen.
     *
     * v34 (Release 4.5.3, nur hinzufügend): Tabellen FEATURE_TABLES_V34 (Screenshots der Downloads, Verbindungen zu GitHub) und die Spalten
     * aus Services\Schema\SchemaV34::COLUMNS. Es werden keine Daten übernommen.
     *
     * v35 (Release 4.5.4, nur hinzufügend): Tabellen FEATURE_TABLES_V35 (Listenansichten, Prüfer für Barrierefreiheit, Als Benutzer
     * ansehen). Es werden keine Daten übernommen.
     *
     * v36 (Release 4.6.0, nur hinzufügend): Spalten und Index der E-Rechnung an `invoices` (Services\Schema\SchemaV36). Keine neue
     * Tabelle, es werden keine Daten übernommen.
     *
     * v37 (Release 4.6.1, nur hinzufügend): Tabellen FEATURE_TABLES_V37 (Bereiche der Rollen, Zugriffsregeln) und die Spalte
     * `access_rule_id` samt Index an Beiträgen, Seiten, Einträgen und Kategorien (Services\Schema\SchemaV37). Ab Werk gibt es keine Regeln.
     *
     * v38 (Release 4.6.2, nur hinzufügend): Tabelle FEATURE_TABLES_V38 (genutzte Testphasen), Zeitangabe an Beiträgen, Seiten und
     * Einträgen, Beginn und Pause an Abos, Zuordnung des Pakets an Gruppen, Testtage an Paketen (Services\Schema\SchemaV38). Es werden
     * keine Daten übernommen.
     */
    public const SCHEMA_VERSION = 'v38';

    /**
     * Tabellen der Core-Funktionen seit v25 (Formulare, Downloads, Feed-Aggregator) in Abhängigkeitsreihenfolge.
     * Neuinstallation, Update (MigrationManager) und Laufzeit-Absicherung nutzen dieselbe Liste.
     *
     * @var list<string>
     */
    public const FEATURE_TABLES = [
        'form_forms', 'form_submissions', 'form_submission_files',
        'downloads_terms', 'downloads_items', 'downloads_versions', 'downloads_item_terms',
        'downloads_property_values', 'downloads_usage', 'downloads_events', 'downloads_stats_daily',
        'downloads_rate_limits',
        'feeds_categories', 'feeds_sources', 'feeds_items', 'feeds_digests', 'feeds_subscriptions',
        'feeds_fetch_queue',
        'search_queries', 'search_term_daily', 'trash_media',
        'translation_sync',
        'kb_entries', 'kb_categories', 'kb_settings',
        'newsletter_subscribers', 'newsletter_templates', 'newsletter_campaigns', 'newsletter_sends', 'newsletter_settings',
    ];

    /** Kollation neuer Tabellen; auf MySQL 5.7/8 und MariaDB 10.x/11.x vorhanden. */
    public const DEFAULT_COLLATION = 'utf8mb4_unicode_ci';

    /**
     * v26 (Release 4.1.0): Tabellen für Passwort-Historie, SSO-Bindungen, Offsite-Backups und ausgehende Webhooks
     * (DOC_PLAN/v4/4.1-SCHEMA-v26.md). Neuinstallation, Update und Laufzeitprüfung nutzen dieselbe Liste.
     *
     * @var list<string>
     */
    public const FEATURE_TABLES_V26 = [
        'password_history', 'user_identities',
        'media_usage',
        'content_workflow_events', 'content_preview_links',
        'reusable_blocks', 'reusable_block_usage', 'reusable_block_revisions',
        'backup_offsite_uploads', 'webhook_endpoints', 'webhook_deliveries',
        'payment_events', 'invoice_sequences', 'invoices',
    ];

    /**
     * v27 (Release 4.2.0): Tabellen des Community-Moduls (Präfix community_), in der Reihenfolge von DATA-MODEL.md §2.
     * Neuinstallation, Update (MigrationManager) und Laufzeitprüfung nutzen dieselbe Liste und dieselben Definitionen.
     * `community_notify_queue` kam nach PR #1 hinzu (PR #2b, Zustellaufträge der Benachrichtigungen; HANDOFF §2 Nr. 6): Bestehende
     * v27-Installationen erhalten sie über ensureFeatureSchema() (`CREATE TABLE IF NOT EXISTS`), ohne neue Marke.
     *
     * @var list<string>
     */
    public const FEATURE_TABLES_V27 = [
        'community_categories', 'community_forums', 'community_forum_permissions', 'community_forum_moderators',
        'community_topics', 'community_posts', 'community_post_revisions', 'community_attachments', 'community_drafts',
        'community_reactions', 'community_subscriptions', 'community_read_states', 'community_forum_read_marks',
        'community_polls', 'community_poll_options', 'community_poll_votes', 'community_ignores',
        'community_user_stats', 'community_ranks', 'community_badges', 'community_user_badges',
        'community_reports', 'community_warnings', 'community_bans', 'community_moderation_log',
        'community_stats_daily', 'community_redirects', 'community_notify_queue',
    ];

    /**
     * v28 (Release 4.3.0): Zustand der Alarme, eine Zeile je Schlüssel (DOC_PLAN/v4/4.3-DATA-MODEL.md). Neuinstallation,
     * Update (MigrationManager) und Laufzeitprüfung nutzen dieselbe Liste und dieselbe Definition.
     *
     * @var list<string>
     */
    public const FEATURE_TABLES_V28 = ['alert_state'];

    /**
     * v29 (Release 4.3.6): Tabellen, die bis 4.3.5 nur zur Laufzeit entstanden (`spam_blacklist` beim ersten Öffnen von
     * Einstellungen → Anti-Spam, `monitoring_trends` beim ersten Cron-Snapshot). Auf frischen Installationen fehlten sie, und jede
     * Kommentar- und Formulareinsendung bzw. jeder Aufruf der Monitor-Seiten schrieb einen Datenbankfehler ins Protokoll
     * (RACE-06, REFS-25). Neuinstallation, Update und Laufzeitprüfung nutzen dieselbe Liste und dieselben Definitionen.
     *
     * @var list<string>
     */
    public const FEATURE_TABLES_V29 = ['spam_blacklist', 'monitoring_trends'];

    /**
     * v30 (Release 4.4.0): Definitionen der eigenen Felder; die Werte stehen als versioniertes JSON in `custom_fields_json` am
     * Inhalt (D44-01). Dazu eigene Inhaltstypen, ihre Einträge und deren Revisionen (D44-02, eine Tabelle für alle Typen;
     * Services\Content\Types), die Sprachfassungen aller Inhalte und deren Versionen (D44-04; Services\Content\Translation) sowie
     * die Links der Inhalte mit ihrem Prüfstand (V44-15; Services\Links), die Bearbeitungssperren (V50-07;
     * Services\Content\EditLockService) und die Clients der verwalteten API (V44-04; Services\PublicApi). Neuinstallation, Update und Laufzeitprüfung nutzen dieselbe Liste und dieselben Definitionen.
     *
     * @var list<string>
     */
    public const FEATURE_TABLES_V30 = ['custom_field_groups', 'custom_fields', 'content_types', 'content_entries', 'content_entry_revisions',
        'content_translations', 'content_translation_revisions', 'link_targets', 'link_usages', 'content_edit_locks', 'api_clients', 'api_client_usage'];

    /**
     * v31 (Release 4.5.0): Arbeitsfassungen neben der veröffentlichten Fassung. Neuinstallation, Update und Laufzeitprüfung nutzen
     * dieselbe Liste und dieselbe Definition.
     *
     * @var list<string>
     */
    public const FEATURE_TABLES_V31 = ['content_drafts'];

    /**
     * v32 (Release 4.5.1): Notizen mit Erwähnungen, Freigabestufen mit Durchläufen und Entscheidungen, Release-Pakete mit ihren Einträgen.
     * Neuinstallation, Update und Laufzeitprüfung nutzen dieselbe Liste und dieselben Definitionen.
     *
     * @var list<string>
     */
    public const FEATURE_TABLES_V32 = ['content_notes', 'content_note_mentions', 'content_approval_stages', 'content_approval_runs', 'content_approvals',
        'content_releases', 'content_release_items'];

    /**
     * v33 (Release 4.5.2): Einladungen, Einsendungen und Dateien der öffentlichen Upload-Seite (Services\PublicUpload). Neuinstallation,
     * Update und Laufzeitprüfung nutzen dieselbe Liste und dieselben Definitionen.
     *
     * @var list<string>
     */
    public const FEATURE_TABLES_V33 = ['upload_invitations', 'upload_submissions', 'upload_files'];

    /**
     * v34 (Release 4.5.3): Screenshots der Downloads, Verbindungen zu GitHub mit ihren Zielen, Releases und Berichten, in
     * Abhängigkeitsreihenfolge. Neuinstallation, Update und Laufzeitprüfung nutzen dieselbe Liste und dieselben Definitionen.
     *
     * @var list<string>
     */
    public const FEATURE_TABLES_V34 = ['downloads_images', 'downloads_sources', 'downloads_source_items', 'downloads_source_releases', 'downloads_source_runs'];

    /**
     * v35 (Release 4.5.4): gespeicherte Listenansichten, geprüfte Inhalte mit ihren Funden zur Barrierefreiheit, Protokoll der fremden
     * Ansicht, in Abhängigkeitsreihenfolge. Neuinstallation, Update und Laufzeitprüfung nutzen dieselbe Liste und dieselben Definitionen.
     *
     * @var list<string>
     */
    public const FEATURE_TABLES_V35 = ['admin_list_views', 'accessibility_checks', 'accessibility_findings', 'view_as_sessions', 'view_as_requests'];

    /** Schema v37 (4.6.1): Bereichsregeln der Rollen und Zugriffsregeln für Inhalte. @var list<string> */
    public const FEATURE_TABLES_V37 = ['role_content_rules', 'role_content_rule_categories', 'access_rules', 'access_rule_conditions'];

    /** Schema v38 (4.6.2): eine Zeile je Person, die eine Testphase genutzt hat. @var list<string> */
    public const FEATURE_TABLES_V38 = ['trial_uses'];

    /** v30: Tabellen mit der Spalte `custom_fields_json` (angehängt, damit `ADD COLUMN` ohne Tabellenumbau auskommt). */
    public const CUSTOM_FIELD_VALUE_TABLES = ['posts', 'pages', 'post_revisions', 'page_revisions', 'downloads_items', 'kb_entries'];

    /**
     * Spalten, die das Zielschema mindestens braucht (zusätzlich zu den Tabellen aus FEATURE_TABLES, FEATURE_TABLES_V26,
     * FEATURE_TABLES_V27, FEATURE_TABLES_V28 und FEATURE_TABLES_V29). v29 verlangt alle Spalten von `spam_blacklist` und
     * `monitoring_trends` sowie `post_tag_rel.sort_at`. v28 verlangt alle Spalten von `alert_state`. v27 ergänzt `notifications.group_key` und `notifications.event_count` sowie die nach PR #1
     * hinzugekommene Spalte `community_badges.description_en` (Entwicklungsinstallationen aus PR #1 erhalten sie über
     * ensureFeatureSchema()).
     * Grundlage der Integritätsprüfung im Datenbank-Update (DatabaseUpdateRunner, DB-410-04).
     *
     * @var array<string, list<string>>
     */
    public const REQUIRED_COLUMNS = [
        'users' => ['password_changed_at'],
        'passkey_credentials' => ['user_verified'],
        'posts' => ['title_en', 'content_updated_at', 'author_display_url', 'previous_status', 'trash_slug', 'trashed_at', 'planned_at', 'expires_at', 'review_due_at', 'expiry_notified_at', 'review_notified_at', 'has_locale_de', 'has_locale_en', 'custom_fields_json', 'access_rule_id', 'access_after_days', 'access_for_days'],
        'pages' => ['content_updated_at', 'previous_status', 'trash_slug', 'trashed_at', 'planned_at', 'expires_at', 'review_due_at', 'expiry_notified_at', 'review_notified_at', 'custom_fields_json', 'access_rule_id', 'access_after_days', 'access_for_days'],
        'post_categories' => ['access_rule_id'],
        'kb_entries' => ['expires_at', 'review_due_at', 'custom_fields_json'],
        'downloads_items' => ['custom_fields_json', 'cover_texts_json', 'cover_source_url'],
        'invoices' => ['einvoice_format', 'einvoice_version', 'xml_path', 'xml_sha256'],
        'downloads_terms' => ['image_media'],
        'orders' => ['provider', 'provider_checkout_id', 'paid_at'],
        'user_subscriptions' => ['provider', 'provider_subscription_id', 'current_period_end', 'access_since', 'paused_at'],
        'user_groups' => ['plan_since'],
        'subscription_plans' => ['trial_days'],
        'login_attempts' => ['action'],
        'notifications' => ['group_key', 'event_count'],
        'community_badges' => ['description_en'],
        'community_posts' => ['deleted_at'],
        'mail_queue' => ['content_type', 'source', 'max_attempts', 'locked_at', 'last_attempt_at', 'error_category'],
        'post_revisions' => ['revision_type', 'created_by', 'fingerprint', 'custom_fields_json', 'source'],
        'page_revisions' => ['created_by', 'custom_fields_json', 'source'],
        'content_preview_links' => ['draft', 'locale'],
        'roles' => ['member_dashboard_access', 'sort_order'],
        'ai_quota_usage' => ['scope_name', 'period_key', 'user_id', 'provider_id', 'request_count', 'character_count'],
        'alert_state' => ['alert_key', 'source', 'severity', 'title', 'message', 'context_json', 'first_raised_at', 'last_raised_at', 'last_sent_at', 'last_channels', 'occurrences', 'suppressed_count', 'acknowledged_at', 'acknowledged_by', 'resolved_at'],
        'post_tag_rel' => ['sort_at'],
        'spam_blacklist' => ['id', 'type', 'value', 'created_at'],
        'monitoring_trends' => ['id', 'captured_hour', 'captured_at', 'response_time_ms', 'response_status_code', 'response_has_error', 'disk_used_percent', 'disk_free_bytes', 'disk_total_bytes', 'cron_last_run_at', 'cron_lag_minutes', 'created_at', 'updated_at'],
        'custom_field_groups' => ['id', 'name', 'slug', 'target_types_json', 'settings_json', 'sort_order', 'is_active', 'created_at', 'updated_at'],
        'custom_fields' => ['id', 'group_id', 'name', 'field_key', 'type', 'help_text', 'rules_json', 'options_json', 'settings_json', 'parent_id', 'sort_order', 'is_public', 'is_searchable', 'is_exportable', 'is_active', 'created_at', 'updated_at'],
        'content_types' => ['id', 'slug', 'label', 'settings_json', 'route_prefix', 'field_schema_version', 'is_active', 'created_at', 'updated_at'],
        'content_entries' => ['id', 'content_type_id', 'title', 'title_en', 'slug', 'slug_en', 'content', 'content_en', 'excerpt', 'excerpt_en', 'featured_image', 'status', 'author_id', 'custom_fields_json', 'published_at', 'previous_status', 'trash_slug', 'trash_slug_en', 'trashed_at', 'trashed_by', 'created_at', 'updated_at', 'access_rule_id', 'access_after_days', 'access_for_days'],
        'content_entry_revisions' => ['id', 'entry_id', 'revision_type', 'fingerprint', 'title', 'title_en', 'slug', 'slug_en', 'content', 'content_en', 'excerpt', 'excerpt_en', 'featured_image', 'status', 'custom_fields_json', 'created_by', 'created_at', 'source'],
        'content_translations' => ['id', 'site_id', 'entity_type', 'entity_id', 'scope_id', 'locale', 'slug', 'title', 'content_json', 'excerpt', 'status', 'meta_json', 'source_locale', 'source_version', 'method', 'updated_by', 'created_at', 'updated_at', 'published_at'],
        'content_translation_revisions' => ['id', 'entity_type', 'entity_id', 'locale', 'snapshot_json', 'created_by', 'created_at', 'source'],
        'link_targets' => ['id', 'url_hash', 'kind', 'url', 'host', 'status', 'http_status', 'reason', 'final_url', 'fail_count', 'first_failed_at', 'checked_at', 'next_check_at', 'ignored_at', 'created_at'],
        'link_usages' => ['id', 'target_id', 'source_type', 'source_id', 'locale', 'source_title', 'source_status', 'edit_url', 'link_text', 'occurrences', 'seen_at'],
        'content_edit_locks' => ['id', 'content_type', 'content_id', 'user_id', 'locked_at', 'heartbeat_at', 'saved_by', 'saved_at', 'saved_version', 'saved_session'],
        'api_clients' => ['id', 'client_id', 'name', 'description', 'kind', 'secret_hash', 'secret_version', 'scopes_json', 'types_json', 'locales_json', 'allowed_ips_json', 'rate_limit', 'window_start', 'window_count', 'status', 'expires_at', 'last_used_at', 'last_failed_at', 'last_failure', 'created_by', 'created_at', 'updated_at', 'rotated_at', 'revoked_at'],
        'api_client_usage' => ['id', 'api_client_id', 'day', 'request_count', 'rejected_count'],
        'content_drafts' => ['id', 'site_id', 'entity_type', 'entity_id', 'locale', 'format', 'title', 'fields_json', 'base_json', 'base_version', 'version', 'status', 'source', 'editors_json', 'created_by', 'updated_by', 'submitted_by', 'created_at', 'updated_at', 'submitted_at'],
        'newsletter_campaigns' => ['digest_json', 'layout', 'accent'],
        'content_notes' => ['id', 'site_id', 'content_type', 'content_id', 'locale', 'parent_id', 'block_id', 'block_type', 'block_hash', 'excerpt', 'body', 'author_id', 'assignee_id', 'due_on', 'notify', 'notified_at', 'status', 'resolved_by', 'resolved_at', 'reminded_at', 'edited_at', 'created_at', 'updated_at'],
        'content_note_mentions' => ['id', 'note_id', 'user_id'],
        'content_approval_stages' => ['id', 'site_id', 'content_type', 'position', 'name', 'roles_json', 'min_approvals', 'created_at', 'updated_at'],
        'content_approval_runs' => ['id', 'site_id', 'content_type', 'content_id', 'locale', 'version', 'stages_json', 'editors_json', 'current_position', 'stage_since', 'reminded_at', 'status', 'is_emergency', 'author_id', 'submitted_by', 'submitted_at', 'finished_at', 'open_key'],
        'content_approvals' => ['id', 'run_id', 'position', 'stage_name', 'user_id', 'approval_key', 'decision', 'comment', 'created_at'],
        'content_releases' => ['id', 'site_id', 'title', 'description', 'status', 'scheduled_at', 'scheduled_by', 'published_at', 'published_by', 'reverted_at', 'reverted_by', 'attempts', 'announce_attempts', 'last_error', 'result_json', 'created_by', 'created_at', 'updated_at'],
        'content_release_items' => ['id', 'release_id', 'content_type', 'content_id', 'locale', 'action', 'sort_order', 'planned_version', 'before_json', 'after_version', 'announced_at', 'open_key'],
        'upload_invitations' => ['id', 'site_id', 'label', 'token_hash', 'email', 'max_submissions', 'used_submissions', 'limits_json', 'expires_at', 'revoked_at', 'created_by', 'created_at', 'updated_at'],
        'upload_submissions' => ['id', 'site_id', 'reference', 'access_mode', 'invitation_id', 'user_id', 'sender_name', 'sender_email', 'message', 'consent_text_hash', 'status', 'handled_by', 'handled_at', 'created_at', 'updated_at'],
        'upload_files' => ['id', 'submission_id', 'original_name', 'stored_name', 'extension', 'mime', 'size_bytes', 'sha256', 'scan_result', 'target_type', 'target_ref'],
        'downloads_images' => ['id', 'download_id', 'path', 'width', 'height', 'is_decorative', 'texts_json', 'source_url', 'sort_order', 'created_by', 'created_at'],
        'downloads_sources' => ['id', 'site_id', 'category_id', 'provider', 'repo_id', 'owner', 'repo', 'ref_name', 'follow_default', 'sub_path', 'target_hash', 'kind', 'settings_json', 'sync_interval', 'status', 'status_reason', 'commit_sha', 'tree_sha', 'commit_date', 'repo_json', 'next_run_at', 'last_run_at', 'last_success_at', 'error_count', 'created_by', 'publish_confirmed_by', 'created_at', 'updated_at'],
        'downloads_source_items' => ['id', 'source_id', 'download_id', 'version_id', 'repo_id', 'repo_name', 'kind', 'path', 'target_hash', 'object_sha', 'readme_sha', 'state', 'previous_status', 'written_json', 'missing_since', 'created_at', 'updated_at'],
        'downloads_source_releases' => ['id', 'item_id', 'release_id', 'tag', 'version_id', 'state', 'written_json', 'published_at', 'created_at'],
        'downloads_source_runs' => ['id', 'source_id', 'mode', 'user_id', 'result', 'commit_sha', 'requests', 'counts_json', 'details_json', 'started_at', 'finished_at'],
        'admin_list_views' => ['id', 'site_id', 'user_id', 'list_key', 'name', 'is_shared', 'state_json', 'created_at', 'updated_at'],
        'accessibility_checks' => ['id', 'source_type', 'source_id', 'locale', 'source_title', 'source_status', 'content_hash', 'rules_version', 'error_count', 'hint_count', 'unchecked_blocks', 'checked_at', 'seen_at'],
        'accessibility_findings' => ['id', 'check_id', 'rule_key', 'severity', 'fingerprint', 'field', 'block_index', 'excerpt', 'first_seen_at', 'ignored_at', 'ignored_by', 'ignore_reason'],
        'view_as_sessions' => ['id', 'admin_id', 'admin_name', 'target_id', 'reason', 'started_at', 'expires_at', 'ended_at', 'end_reason'],
        'view_as_requests' => ['id', 'view_id', 'requested_at', 'method', 'path', 'result'],
        'role_content_rules' => ['id', 'site_id', 'role', 'content_type', 'name', 'category_mode', 'include_children', 'include_uncategorized', 'own_only', 'actions', 'locales_json', 'fields_json', 'version', 'created_at', 'updated_at'],
        'role_content_rule_categories' => ['rule_id', 'category_id'],
        'access_rules' => ['id', 'site_id', 'name', 'notice_de', 'notice_en', 'button_url', 'settings_json', 'version', 'created_at', 'updated_at'],
        'access_rule_conditions' => ['id', 'rule_id', 'kind', 'value'],
        'trial_uses' => ['id', 'person_key', 'user_id', 'plan_id', 'subscription_id', 'order_id', 'with_payment', 'started_at', 'ends_at', 'reminded_at', 'converted_at', 'closed_at'],
    ];

    /**
     * Spaltendefinitionen (Text nach `ADD COLUMN <spalte>`), deren Kommentar und Kollation das Datenbank-Update zusätzlich prüft.
     * Gilt nur für `notifications` (`group_key`, `event_count`): `ensureFeatureSchema()` liest ausdrücklich diesen Schlüssel, legt
     * die Spalten damit an und gleicht abweichende per `MODIFY COLUMN` an (`alignColumnDefinitions()`); der MigrationManager nutzt
     * denselben Text. Eine weitere Tabelle braucht einen eigenen `ensureColumnExists()`/`alignColumnDefinitions()`-Aufruf in
     * `ensureFeatureSchema()` und einen Eintrag in REQUIRED_COLUMNS (nur für diese Tabellen liest das Datenbank-Update Kommentar
     * und Kollation); TESTS/schema-v27 verlangt deshalb genau den Schlüssel `notifications`. `group_key` mit ausdrücklicher
     * Kollation, weil `ADD COLUMN` sonst die der Tabelle erbt (aus 4.0.0 die Standardkollation des Servers).
     *
     * @var array<string, array<string, string>>
     */
    public const REQUIRED_COLUMN_DEFINITIONS = [
        'notifications' => [
            'group_key' => "VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Bündelung gleichartiger Hinweise, z. B. community:topic:12'",
            'event_count' => "INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Anzahl gebündelter Ereignisse'",
        ],
    ];

    /**
     * Indizes (Name => Spalten in Indexreihenfolge), die das Datenbank-Update zusätzlich prüft: `notifications.idx_user_group`
     * (entsteht beim Update per ALTER), die nach PR #1 ergänzten Indizes an `community_topics` (HANDOFF §2 Nr. 9) und seit 4.2.12
     * (AP-12.2) die Indizes für Startseite „Beliebt“ (`posts.status, views`) und die Admin-Listen und -Zähler (`posts.created_at`,
     * `users.status`, `users.created_at`, `users.last_login`, `form_submissions.created_at`); ohne sie lasen diese Abfragen die ganze
     * Tabelle und sortierten sie (EXPLAIN auf MariaDB 10.11 und MySQL 8.0). v29 (4.3.6) ergänzt das Autorenarchiv
     * (`posts.author_id, status, published_at`), die Kommentarliste eines Beitrags (`comments.post_id, status, post_date`) und
     * Tag-Archiv/-Feed (`post_tag_rel.tag_id, sort_at, post_id`) sowie den Alternativtext eines Bildes nach Dateipfad
     * (`media.filepath`, Theme-Titelbilder, THEME-15). Diese vier liegen auf potenziell großen Tabellen und stehen deshalb
     * zusätzlich in Services\Schema\SchemaV29::DEFERRED_INDEXES: Im Web-Request entstehen sie nur bei kleinen Tabellen, sonst im
     * Datenbank-Update (bis dahin meldet die Integritätsprüfung sie als fehlend).
     * `ensureFeatureSchema()` behandelt jede Tabelle dieser Liste (nach seinen Spaltennachträgen; eine fehlende Tabelle wird
     * übersprungen): Es legt fehlende Indizes an und ersetzt einen gleichnamigen Index mit anderen Spalten. Ein nachträglicher Index
     * braucht deshalb nur diesen Eintrag und die Zeile im CREATE von getSchemaQueries() (gewöhnlicher Index, Spaltennamen in
     * Kleinschreibung; TESTS/schema-v27 prüft beides). Eine Präfixlänge (lange VARCHAR-Spalten, höchstens 767 Byte je Indexspalte)
     * steht nicht hier, sondern in INDEX_PREFIX_LENGTHS: information_schema nennt den Spaltennamen ohne Länge.
     *
     * @var array<string, array<string, list<string>>>
     */
    public const REQUIRED_INDEXES = [
        'notifications' => ['idx_user_group' => ['user_id', 'group_key', 'is_read']],
        'community_topics' => [
            'idx_community_topics_unanswered_all' => ['status', 'reply_count', 'created_at'],
            'idx_community_topics_solved' => ['solved_at', 'forum_id', 'status', 'is_pinned', 'last_post_at'],
        ],
        'posts' => [
            'idx_posts_status_views' => ['status', 'views'],
            'idx_posts_created' => ['created_at'],
            'idx_posts_author_status_published' => ['author_id', 'status', 'published_at'],
            'idx_posts_access_rule' => ['access_rule_id'],
        ],
        'comments' => [
            'idx_comments_post_status_date' => ['post_id', 'status', 'post_date'],
        ],
        'post_tag_rel' => [
            'idx_post_tag_rel_tag_sort' => ['tag_id', 'sort_at', 'post_id'],
        ],
        'media' => [
            'idx_media_filepath' => ['filepath'],
        ],
        'users' => [
            'idx_users_status' => ['status'],
            'idx_users_created' => ['created_at'],
            'idx_users_last_login' => ['last_login'],
        ],
        'form_submissions' => [
            'idx_form_submissions_created' => ['created_at'],
        ],
        'alert_state' => [
            'idx_open' => ['resolved_at', 'severity', 'last_raised_at'],
            'idx_source' => ['source', 'last_raised_at'],
        ],
        'content_drafts' => [
            'idx_content_draft_status' => ['status', 'submitted_at'],
            'idx_content_draft_updated' => ['updated_at'],
        ],
        // v32 (4.5.1): Nur gewöhnliche Indizes; die eindeutigen Schlüssel kommen mit dem CREATE.
        'content_notes' => [
            'idx_content_note_content' => ['content_type', 'content_id', 'locale'],
            'idx_content_note_parent' => ['parent_id'],
            'idx_content_note_assignee' => ['assignee_id', 'status', 'due_on'],
            'idx_content_note_author' => ['author_id'],
            'idx_content_note_due' => ['status', 'due_on'],
        ],
        'content_note_mentions' => ['idx_content_note_mention_user' => ['user_id']],
        'content_approval_runs' => [
            'idx_content_approval_run_content' => ['content_type', 'content_id', 'locale'],
            'idx_content_approval_run_stage' => ['status', 'stage_since'],
            'idx_content_approval_run_submitter' => ['submitted_by', 'submitted_at'],
        ],
        'content_approvals' => ['idx_content_approval_user' => ['user_id', 'created_at']],
        'content_releases' => ['idx_content_release_due' => ['status', 'scheduled_at']],
        'content_release_items' => ['idx_content_release_item_content' => ['content_type', 'content_id']],
        // v33 (4.5.2): ebenso nur gewöhnliche Indizes.
        'upload_invitations' => ['idx_upload_invitation_expires' => ['expires_at']],
        'upload_submissions' => [
            'idx_upload_submission_status' => ['status', 'created_at'],
            'idx_upload_submission_invitation' => ['invitation_id'],
            'idx_upload_submission_user' => ['user_id'],
            'idx_upload_submission_email' => ['sender_email'],
        ],
        'upload_files' => ['idx_upload_file_submission' => ['submission_id']],
        // v34 (4.5.3): ebenso.
        'downloads_images' => ['idx_downloads_image_item' => ['download_id', 'sort_order']],
        'downloads_sources' => [
            'idx_downloads_source_due' => ['status', 'next_run_at'],
            'idx_downloads_source_category' => ['category_id'],
        ],
        'downloads_source_items' => [
            'idx_downloads_source_item_target' => ['target_hash'],
            'idx_downloads_source_item_version' => ['version_id'],
        ],
        'downloads_source_releases' => ['idx_downloads_source_release_version' => ['version_id']],
        'downloads_source_runs' => ['idx_downloads_source_run_source' => ['source_id', 'started_at']],
        // v36 (4.6.0): Filter der Rechnungsliste nach Format.
        'invoices' => ['idx_invoices_einvoice' => ['einvoice_format', 'issued_at']],
        // v35 (4.5.4): ebenso.
        'admin_list_views' => [
            'idx_admin_list_view_shared' => ['site_id', 'list_key', 'is_shared'],
            'idx_admin_list_view_user' => ['user_id'],
        ],
        'accessibility_checks' => [
            'idx_accessibility_check_due' => ['checked_at'],
            'idx_accessibility_check_seen' => ['seen_at'],
        ],
        'accessibility_findings' => ['idx_accessibility_finding_rule' => ['rule_key']],
        'view_as_sessions' => [
            'idx_view_as_session_admin' => ['admin_id', 'started_at'],
            'idx_view_as_session_target' => ['target_id', 'started_at'],
            'idx_view_as_session_started' => ['started_at'],
        ],
        'view_as_requests' => ['idx_view_as_request_view' => ['view_id', 'requested_at']],
        // v37 (4.6.1): Inhalte einer Zugriffsregel; über 5 000 Zeilen erst im Datenbank-Update (SchemaV37::INDEXES).
        'pages' => ['idx_pages_access_rule' => ['access_rule_id']],
        'content_entries' => ['idx_content_entries_access_rule' => ['access_rule_id']],
        'post_categories' => ['idx_post_categories_access_rule' => ['access_rule_id']],
        'role_content_rule_categories' => ['idx_rule_category' => ['category_id']],
        'access_rule_conditions' => ['idx_access_condition_value' => ['kind', 'value']],
        // v38 (4.6.2): Abos eines Pakets nach Beginn, für die Nachricht über neu freigegebene Inhalte (SchemaV38::INDEXES).
        'user_subscriptions' => ['idx_plan_since' => ['plan_id', 'status', 'access_since']],
        'trial_uses' => ['idx_trial_uses_open' => ['closed_at', 'ends_at']],
    ];

    /**
     * Präfixlängen (Zeichen) einzelner Spalten der Indizes aus REQUIRED_INDEXES, wie im CREATE: `media.filepath` ist VARCHAR(500),
     * ganz indiziert 2.000 Byte (utf8mb4), über der Grenze von 767 Byte ohne DYNAMIC-Zeilenformat. Für den Vergleich mit
     * information_schema zählt nur der Spaltenname (REQUIRED_INDEXES).
     *
     * @var array<string, array<string, array<string, int>>>
     */
    public const INDEX_PREFIX_LENGTHS = [
        'media' => ['idx_media_filepath' => ['filepath' => 191]],
    ];

    /** Spaltenliste für `ADD INDEX name (…)` mit den Präfixlängen aus INDEX_PREFIX_LENGTHS, z. B. `filepath(191)`. */
    public static function indexColumnsSql(string $table, string $indexName, array $columns): string
    {
        $prefixes = self::INDEX_PREFIX_LENGTHS[$table][$indexName] ?? [];

        return implode(', ', array_map(
            static fn (string $column): string => isset($prefixes[$column]) ? $column . '(' . (int) $prefixes[$column] . ')' : $column,
            $columns
        ));
    }

    private Database $db;
    private string $prefix;
    private string $charset;

    public function __construct(Database $db)
    {
        $this->db     = $db;
        $this->prefix = $db->getPrefix();
        $this->charset = defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4';
    }

    public static function getSchemaQueries(string $prefix, string $charset): array
    {
        $p = $prefix;
        // Feste Kollation statt Server-Standard (MySQL 8: utf8mb4_0900_ai_ci, MariaDB: utf8mb4_general_ci),
        // wie die übrigen Tabellen; greift nur beim Anlegen, bestehende Tabellen bleiben unverändert.
        $c = strtolower($charset) === 'utf8mb4' ? $charset . ' COLLATE=' . self::DEFAULT_COLLATION : $charset;

        // Namen von Fremdschlüsseln gelten je Datenbank. Nur das Standard-Präfix behält die festen; bei einem anderen vergibt der Server eigene,
        // sonst fehlten einer zweiten Installation in derselben Datenbank diese Tabellen. Vorhandene Tabellen bleiben, wie sie sind.
        $fk = static fn (string $name): string => $p === 'cms_' ? "CONSTRAINT {$name} " : '';

        return [
            'users' => "CREATE TABLE IF NOT EXISTS {$p}users (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(60) NOT NULL UNIQUE,
                email VARCHAR(100) NOT NULL UNIQUE,
                password VARCHAR(255) NOT NULL,
                display_name VARCHAR(100) NOT NULL,
                role VARCHAR(20) NOT NULL DEFAULT 'member',
                status VARCHAR(20) NOT NULL DEFAULT 'active',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                last_login TIMESTAMP NULL,
                password_changed_at DATETIME NULL DEFAULT NULL,
                INDEX idx_role (role),
                INDEX idx_users_status (status),
                INDEX idx_users_created (created_at),
                INDEX idx_users_last_login (last_login)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'user_meta' => "CREATE TABLE IF NOT EXISTS {$p}user_meta (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                meta_key VARCHAR(255) NOT NULL,
                meta_value LONGTEXT,
                UNIQUE KEY uq_user_meta (user_id, meta_key),
                INDEX idx_meta_key (meta_key),
                FOREIGN KEY (user_id) REFERENCES {$p}users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'roles' => "CREATE TABLE IF NOT EXISTS {$p}roles (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(50) NOT NULL UNIQUE,
                display_name VARCHAR(100) NOT NULL,
                description TEXT,
                capabilities TEXT COMMENT 'JSON-Array mit Berechtigungen',
                member_dashboard_access TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Zugriff auf Member-Dashboard',
                sort_order INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'settings' => "CREATE TABLE IF NOT EXISTS {$p}settings (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                option_name VARCHAR(255) NOT NULL UNIQUE,
                option_value LONGTEXT,
                autoload TINYINT(1) DEFAULT 1
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'sessions' => "CREATE TABLE IF NOT EXISTS {$p}sessions (
                id VARCHAR(128) PRIMARY KEY,
                user_id INT UNSIGNED,
                ip_address VARCHAR(45),
                user_agent VARCHAR(255),
                payload TEXT,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                last_activity TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                expires_at TIMESTAMP NULL,
                INDEX idx_user_id (user_id),
                INDEX idx_last_activity (last_activity),
                INDEX idx_expires (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'passkey_credentials' => "CREATE TABLE IF NOT EXISTS {$p}passkey_credentials (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                credential_id VARCHAR(512) NOT NULL,
                public_key TEXT NOT NULL,
                sign_count INT UNSIGNED NOT NULL DEFAULT 0,
                aaguid VARCHAR(64) DEFAULT NULL,
                attestation_fmt VARCHAR(32) DEFAULT NULL,
                name VARCHAR(128) DEFAULT '',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                last_used_at TIMESTAMP NULL DEFAULT NULL,
                user_verified TINYINT(1) NULL DEFAULT NULL,
                INDEX idx_user (user_id),
                UNIQUE INDEX idx_cred_id (credential_id(255))
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'password_resets' => "CREATE TABLE IF NOT EXISTS {$p}password_resets (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(190) NOT NULL,
                token CHAR(64) NOT NULL,
                expires_at DATETIME NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY idx_token (token),
                INDEX idx_email (email),
                INDEX idx_expires_at (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'pages' => "CREATE TABLE IF NOT EXISTS {$p}pages (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                slug VARCHAR(200) NOT NULL UNIQUE,
                slug_en VARCHAR(200) DEFAULT NULL,
                title VARCHAR(255) NOT NULL,
                title_en VARCHAR(255) DEFAULT NULL,
                content LONGTEXT,
                content_en LONGTEXT DEFAULT NULL,
                excerpt TEXT,
                status VARCHAR(20) DEFAULT 'draft',
                hide_title TINYINT(1) NOT NULL DEFAULT 0,
                show_title_toc TINYINT(1) NOT NULL DEFAULT 0,
                featured_image VARCHAR(500) DEFAULT NULL,
                meta_title VARCHAR(255) DEFAULT NULL,
                meta_description TEXT DEFAULT NULL,
                page_template VARCHAR(80) DEFAULT NULL,
                page_meta_json TEXT DEFAULT NULL,
                author_id INT UNSIGNED,
                category_id INT UNSIGNED DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                published_at DATETIME DEFAULT NULL,
                content_updated_at DATETIME DEFAULT NULL,
                planned_at DATETIME DEFAULT NULL,
                expires_at DATETIME DEFAULT NULL,
                review_due_at DATETIME DEFAULT NULL,
                expiry_notified_at DATETIME DEFAULT NULL,
                review_notified_at DATETIME DEFAULT NULL,
                previous_status VARCHAR(20) DEFAULT NULL,
                trash_slug VARCHAR(200) DEFAULT NULL,
                trash_slug_en VARCHAR(200) DEFAULT NULL,
                trashed_at DATETIME DEFAULT NULL,
                trashed_by INT UNSIGNED DEFAULT NULL,
                custom_fields_json LONGTEXT DEFAULT NULL,
                access_rule_id INT UNSIGNED NULL,
                access_after_days SMALLINT UNSIGNED NULL,
                access_for_days SMALLINT UNSIGNED NULL,
                INDEX idx_slug_en (slug_en),
                INDEX idx_status (status),
                INDEX idx_author (author_id),
                INDEX idx_category (category_id),
                INDEX idx_trashed_at (trashed_at),
                INDEX idx_planned_at (planned_at),
                INDEX idx_expires (status, expires_at),
                INDEX idx_review_due (review_due_at),
                INDEX idx_pages_access_rule (access_rule_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'page_revisions' => "CREATE TABLE IF NOT EXISTS {$p}page_revisions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                page_id INT UNSIGNED NOT NULL,
                title VARCHAR(255) NOT NULL,
                title_en VARCHAR(255) DEFAULT NULL,
                slug VARCHAR(200) DEFAULT NULL,
                slug_en VARCHAR(200) DEFAULT NULL,
                content LONGTEXT,
                content_en LONGTEXT,
                excerpt TEXT,
                status VARCHAR(20) DEFAULT NULL,
                author_id INT UNSIGNED,
                    content_updated_at DATETIME DEFAULT NULL,
                page_template VARCHAR(80) DEFAULT NULL,
                page_meta_json TEXT DEFAULT NULL,
                created_by INT UNSIGNED DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                custom_fields_json LONGTEXT DEFAULT NULL,
                source VARCHAR(20) DEFAULT NULL,
                INDEX idx_page_id (page_id),
                INDEX idx_author (author_id),
                INDEX idx_created_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'landing_sections' => "CREATE TABLE IF NOT EXISTS {$p}landing_sections (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                type VARCHAR(50) NOT NULL,
                data TEXT,
                sort_order INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_type (type),
                INDEX idx_order (sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'activity_log' => "CREATE TABLE IF NOT EXISTS {$p}activity_log (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED,
                action VARCHAR(100) NOT NULL,
                entity_type VARCHAR(100),
                entity_id BIGINT UNSIGNED,
                description TEXT,
                ip_address VARCHAR(45),
                user_agent VARCHAR(500),
                metadata LONGTEXT COMMENT 'JSON-Daten',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user_id (user_id),
                INDEX idx_action (action),
                INDEX idx_entity_type (entity_type),
                INDEX idx_entity_id (entity_id),
                INDEX idx_created_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'cache' => "CREATE TABLE IF NOT EXISTS {$p}cache (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                cache_key VARCHAR(191) NOT NULL UNIQUE,
                cache_value LONGTEXT,
                expires_at TIMESTAMP NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_expires (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'login_attempts' => "CREATE TABLE IF NOT EXISTS {$p}login_attempts (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(60),
                ip_address VARCHAR(45),
                action VARCHAR(30) NOT NULL DEFAULT 'login',
                attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_username (username),
                INDEX idx_action (action),
                INDEX idx_ip_action (ip_address, action),
                INDEX idx_time (attempted_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'plugins' => "CREATE TABLE IF NOT EXISTS {$p}plugins (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL UNIQUE,
                slug VARCHAR(100) NOT NULL UNIQUE,
                version VARCHAR(20) NOT NULL,
                author VARCHAR(100),
                description TEXT,
                plugin_path VARCHAR(255) NOT NULL,
                is_active TINYINT(1) DEFAULT 0,
                auto_update TINYINT(1) DEFAULT 0,
                settings LONGTEXT COMMENT 'JSON-Daten für Plugin-Einstellungen',
                installed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                activated_at TIMESTAMP NULL,
                INDEX idx_active (is_active)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'plugin_meta' => "CREATE TABLE IF NOT EXISTS {$p}plugin_meta (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                plugin_id INT UNSIGNED NOT NULL,
                meta_key VARCHAR(255) NOT NULL,
                meta_value LONGTEXT,
                INDEX idx_plugin_id (plugin_id),
                INDEX idx_meta_key (meta_key),
                FOREIGN KEY (plugin_id) REFERENCES {$p}plugins(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'theme_customizations' => "CREATE TABLE IF NOT EXISTS {$p}theme_customizations (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                theme_slug VARCHAR(100) NOT NULL,
                setting_category VARCHAR(100) NOT NULL COMMENT 'Kategorie aus theme.json',
                setting_key VARCHAR(255) NOT NULL COMMENT 'Einstellungs-Key aus theme.json',
                setting_value LONGTEXT COMMENT 'Wert der Einstellung',
                user_id INT UNSIGNED NULL COMMENT 'Optional: User-spezifische Anpassungen',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_category (setting_category),
                INDEX idx_key (setting_key),
                INDEX idx_user_id (user_id),
                UNIQUE KEY unique_theme_setting (theme_slug, setting_category, setting_key, user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'subscription_plans' => "CREATE TABLE IF NOT EXISTS {$p}subscription_plans (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                slug VARCHAR(100) NOT NULL UNIQUE,
                description TEXT,
                price_monthly DECIMAL(10,2) DEFAULT 0.00,
                price_yearly DECIMAL(10,2) DEFAULT 0.00,
                limit_experts INT DEFAULT -1,
                limit_companies INT DEFAULT -1,
                limit_events INT DEFAULT -1,
                limit_speakers INT DEFAULT -1,
                limit_storage_mb INT DEFAULT 1000,
                plugin_experts BOOLEAN DEFAULT 1,
                plugin_companies BOOLEAN DEFAULT 1,
                plugin_events BOOLEAN DEFAULT 1,
                plugin_speakers BOOLEAN DEFAULT 1,
                feature_analytics BOOLEAN DEFAULT 0,
                feature_advanced_search BOOLEAN DEFAULT 0,
                feature_api_access BOOLEAN DEFAULT 0,
                feature_custom_branding BOOLEAN DEFAULT 0,
                feature_priority_support BOOLEAN DEFAULT 0,
                feature_export_data BOOLEAN DEFAULT 0,
                feature_integrations BOOLEAN DEFAULT 0,
                feature_custom_domains BOOLEAN DEFAULT 0,
                is_active BOOLEAN DEFAULT 1,
                is_featured TINYINT(1) NOT NULL DEFAULT 0,
                sort_order INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                trial_days SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                INDEX idx_active (is_active),
                INDEX idx_sort (sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'user_subscriptions' => "CREATE TABLE IF NOT EXISTS {$p}user_subscriptions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                plan_id INT NOT NULL,
                status ENUM('active','cancelled','expired','trial','suspended') DEFAULT 'active',
                billing_cycle ENUM('monthly','yearly','lifetime') DEFAULT 'monthly',
                start_date DATETIME NOT NULL,
                end_date DATETIME,
                next_billing_date DATETIME,
                cancelled_at DATETIME,
                provider VARCHAR(20) DEFAULT NULL,
                provider_subscription_id VARCHAR(255) DEFAULT NULL,
                current_period_end DATETIME DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                access_since DATETIME NULL,
                paused_at DATETIME NULL,
                INDEX idx_user_id (user_id),
                INDEX idx_plan_id (plan_id),
                INDEX idx_status (status),
                INDEX idx_dates (start_date, end_date),
                INDEX idx_provider_sub (provider, provider_subscription_id),
                INDEX idx_plan_since (plan_id, status, access_since)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'user_groups' => "CREATE TABLE IF NOT EXISTS {$p}user_groups (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                slug VARCHAR(100) NOT NULL UNIQUE,
                description TEXT,
                role_id INT UNSIGNED NULL COMMENT 'Verknüpfte RBAC-Rolle',
                plan_id INT,
                is_active BOOLEAN DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                plan_since DATETIME NULL,
                INDEX idx_active (is_active)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'user_group_members' => "CREATE TABLE IF NOT EXISTS {$p}user_group_members (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                group_id INT NOT NULL,
                joined_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY unique_user_group (user_id, group_id),
                INDEX idx_group_id (group_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'subscription_usage' => "CREATE TABLE IF NOT EXISTS {$p}subscription_usage (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                resource_type VARCHAR(50) NOT NULL,
                current_count INT DEFAULT 0,
                last_updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY unique_user_resource (user_id, resource_type),
                INDEX idx_resource (resource_type)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'post_categories' => "CREATE TABLE IF NOT EXISTS {$p}post_categories (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                slug VARCHAR(100) NOT NULL UNIQUE,
                slug_en VARCHAR(100) DEFAULT NULL,
                description TEXT,
                parent_id INT UNSIGNED DEFAULT NULL,
                sort_order INT DEFAULT 0,
                replacement_category_id INT UNSIGNED DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                access_rule_id INT UNSIGNED NULL,
                INDEX idx_slug_en (slug_en),
                INDEX idx_parent (parent_id),
                INDEX idx_post_categories_access_rule (access_rule_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'posts' => "CREATE TABLE IF NOT EXISTS {$p}posts (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL,
                title_en VARCHAR(255) DEFAULT NULL,
                slug VARCHAR(255) NOT NULL UNIQUE,
                slug_en VARCHAR(255) DEFAULT NULL,
                content LONGTEXT,
                content_en LONGTEXT DEFAULT NULL,
                excerpt TEXT,
                excerpt_en TEXT DEFAULT NULL,
                featured_image VARCHAR(500),
                status VARCHAR(20) NOT NULL DEFAULT 'draft',
                author_id INT UNSIGNED NOT NULL,
                author_display_name VARCHAR(150) DEFAULT NULL,
                author_display_url VARCHAR(500) DEFAULT NULL,
                post_template VARCHAR(80) DEFAULT NULL,
                post_meta_json TEXT DEFAULT NULL,
                category_id INT UNSIGNED DEFAULT NULL,
                tags TEXT COMMENT 'Kommagetrennte Tags',
                views INT UNSIGNED DEFAULT 0,
                allow_comments TINYINT(1) NOT NULL DEFAULT 1,
                meta_title VARCHAR(255),
                meta_description TEXT,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                published_at DATETIME DEFAULT NULL,
                content_updated_at DATETIME DEFAULT NULL,
                planned_at DATETIME DEFAULT NULL,
                expires_at DATETIME DEFAULT NULL,
                review_due_at DATETIME DEFAULT NULL,
                expiry_notified_at DATETIME DEFAULT NULL,
                review_notified_at DATETIME DEFAULT NULL,
                previous_status VARCHAR(20) DEFAULT NULL,
                trash_slug VARCHAR(255) DEFAULT NULL,
                trash_slug_en VARCHAR(255) DEFAULT NULL,
                trashed_at DATETIME DEFAULT NULL,
                trashed_by INT UNSIGNED DEFAULT NULL,
                custom_fields_json LONGTEXT DEFAULT NULL,
                access_rule_id INT UNSIGNED NULL,
                access_after_days SMALLINT UNSIGNED NULL,
                access_for_days SMALLINT UNSIGNED NULL,
                INDEX idx_slug_en (slug_en),
                INDEX idx_author (author_id),
                INDEX idx_category (category_id),
                INDEX idx_published (published_at),
                INDEX idx_status_published (status, published_at),
                INDEX idx_trashed_at (trashed_at),
                INDEX idx_planned_at (planned_at),
                INDEX idx_expires (status, expires_at),
                INDEX idx_review_due (review_due_at),
                INDEX idx_posts_status_views (status, views),
                INDEX idx_posts_created (created_at),
                INDEX idx_posts_author_status_published (author_id, status, published_at),
                INDEX idx_posts_access_rule (access_rule_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'post_revisions' => "CREATE TABLE IF NOT EXISTS {$p}post_revisions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                post_id BIGINT UNSIGNED NOT NULL,
                title VARCHAR(255) NOT NULL,
                title_en VARCHAR(255) DEFAULT NULL,
                slug VARCHAR(255) DEFAULT NULL,
                slug_en VARCHAR(255) DEFAULT NULL,
                content LONGTEXT,
                content_en LONGTEXT,
                excerpt TEXT,
                excerpt_en TEXT,
                status VARCHAR(20) DEFAULT NULL,
                category_id INT UNSIGNED DEFAULT NULL,
                category_name VARCHAR(150) DEFAULT NULL,
                tags TEXT DEFAULT NULL,
                author_id INT UNSIGNED DEFAULT NULL,
                author_display_name VARCHAR(150) DEFAULT NULL,
                author_display_url VARCHAR(500) DEFAULT NULL,
                published_at DATETIME DEFAULT NULL,
                    content_updated_at DATETIME DEFAULT NULL,
                revision_type VARCHAR(20) NOT NULL DEFAULT 'legacy',
                created_by INT UNSIGNED DEFAULT NULL,
                featured_image VARCHAR(500) DEFAULT NULL,
                meta_title VARCHAR(255) DEFAULT NULL,
                meta_description TEXT DEFAULT NULL,
                fingerprint CHAR(40) DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                custom_fields_json LONGTEXT DEFAULT NULL,
                source VARCHAR(20) DEFAULT NULL,
                INDEX idx_post_id (post_id),
                INDEX idx_author_id (author_id),
                INDEX idx_created_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'orders' => "CREATE TABLE IF NOT EXISTS {$p}orders (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                order_number VARCHAR(64) NOT NULL UNIQUE,
                user_id INT UNSIGNED NULL,
                plan_id INT UNSIGNED NULL,
                customer_name VARCHAR(200) DEFAULT NULL,
                customer_email VARCHAR(200) DEFAULT NULL,
                amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                tax_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                total_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                currency VARCHAR(3) NOT NULL DEFAULT 'EUR',
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                payment_method VARCHAR(50) DEFAULT NULL,
                billing_cycle VARCHAR(20) NOT NULL DEFAULT 'monthly',
                payment_ref VARCHAR(200) DEFAULT NULL,
                notes TEXT DEFAULT NULL,
                contact_data LONGTEXT DEFAULT NULL,
                forename VARCHAR(100) DEFAULT NULL,
                lastname VARCHAR(100) DEFAULT NULL,
                company VARCHAR(100) DEFAULT NULL,
                email VARCHAR(150) DEFAULT NULL,
                phone VARCHAR(50) DEFAULT NULL,
                street VARCHAR(255) DEFAULT NULL,
                zip VARCHAR(20) DEFAULT NULL,
                city VARCHAR(100) DEFAULT NULL,
                country VARCHAR(100) DEFAULT NULL,
                provider VARCHAR(20) DEFAULT NULL,
                provider_checkout_id VARCHAR(255) DEFAULT NULL,
                paid_at DATETIME DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_user_id (user_id),
                INDEX idx_plan_id (plan_id),
                INDEX idx_status (status),
                INDEX idx_created_at (created_at),
                INDEX idx_provider_checkout (provider, provider_checkout_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'blocked_ips' => "CREATE TABLE IF NOT EXISTS {$p}blocked_ips (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                ip_address VARCHAR(45) NOT NULL UNIQUE,
                reason VARCHAR(255),
                expires_at DATETIME,
                permanent TINYINT(1) DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_expires (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'failed_logins' => "CREATE TABLE IF NOT EXISTS {$p}failed_logins (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(60),
                ip_address VARCHAR(45),
                attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                user_agent VARCHAR(255),
                INDEX idx_username (username),
                INDEX idx_ip (ip_address),
                INDEX idx_time (attempted_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'media' => "CREATE TABLE IF NOT EXISTS {$p}media (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                filename VARCHAR(255) NOT NULL,
                filepath VARCHAR(500) NOT NULL,
                filetype VARCHAR(50),
                filesize INT UNSIGNED,
                title VARCHAR(255),
                alt_text VARCHAR(255),
                caption TEXT,
                uploaded_by INT UNSIGNED,
                uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_type (filetype),
                INDEX idx_uploader (uploaded_by),
                INDEX idx_media_filepath (filepath(191))
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'page_views' => "CREATE TABLE IF NOT EXISTS {$p}page_views (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                page_id INT UNSIGNED NULL,
                page_slug VARCHAR(200),
                page_title VARCHAR(255),
                user_id INT UNSIGNED NULL,
                session_id VARCHAR(128),
                ip_address VARCHAR(45),
                user_agent VARCHAR(500),
                referrer VARCHAR(500),
                visited_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_page_id (page_id),
                INDEX idx_page_slug (page_slug),
                INDEX idx_user_id (user_id),
                INDEX idx_session_id (session_id),
                INDEX idx_visited_at (visited_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'core_web_vitals' => "CREATE TABLE IF NOT EXISTS {$p}core_web_vitals (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                page_path VARCHAR(500) NOT NULL,
                page_title VARCHAR(255) DEFAULT '',
                user_id INT UNSIGNED NULL,
                session_id VARCHAR(128) DEFAULT NULL,
                ip_address VARCHAR(45) DEFAULT '',
                user_agent VARCHAR(500) DEFAULT '',
                device_type VARCHAR(20) DEFAULT 'unknown',
                effective_connection VARCHAR(32) DEFAULT '',
                navigation_type VARCHAR(32) DEFAULT '',
                viewport_width SMALLINT UNSIGNED NULL,
                viewport_height SMALLINT UNSIGNED NULL,
                ttfb_ms INT UNSIGNED NULL,
                lcp_ms INT UNSIGNED NULL,
                inp_ms INT UNSIGNED NULL,
                cls DECIMAL(6,3) NULL,
                recorded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_page_path (page_path(191)),
                INDEX idx_user_id (user_id),
                INDEX idx_session_id (session_id),
                INDEX idx_recorded_at (recorded_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'comments' => "CREATE TABLE IF NOT EXISTS {$p}comments (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                user_id INT UNSIGNED NULL,
                author VARCHAR(100) NOT NULL DEFAULT '',
                author_email VARCHAR(150) NOT NULL DEFAULT '',
                author_ip VARCHAR(45) DEFAULT '',
                content TEXT NOT NULL,
                status ENUM('pending','approved','spam','trash') NOT NULL DEFAULT 'pending',
                post_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                modified_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                edited_at TIMESTAMP NULL DEFAULT NULL,
                edited_by INT UNSIGNED NULL DEFAULT NULL,
                INDEX idx_post_id (post_id),
                INDEX idx_status (status),
                INDEX idx_post_date (post_date),
                INDEX idx_user_id (user_id),
                INDEX idx_comments_post_status_date (post_id, status, post_date)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Kommentare'",

            'messages' => "CREATE TABLE IF NOT EXISTS {$p}messages (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                sender_id INT UNSIGNED NOT NULL,
                recipient_id INT UNSIGNED NOT NULL,
                subject VARCHAR(255) NOT NULL DEFAULT '',
                body TEXT NOT NULL,
                is_read TINYINT(1) NOT NULL DEFAULT 0,
                read_at TIMESTAMP NULL,
                parent_id BIGINT UNSIGNED NULL COMMENT 'Antwort auf andere Nachricht (Thread)',
                deleted_by_sender TINYINT(1) NOT NULL DEFAULT 0,
                deleted_by_recipient TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_sender (sender_id),
                INDEX idx_recipient (recipient_id),
                INDEX idx_parent (parent_id),
                INDEX idx_is_read (is_read),
                INDEX idx_created_at (created_at),
                FOREIGN KEY (sender_id) REFERENCES {$p}users(id) ON DELETE CASCADE,
                FOREIGN KEY (recipient_id) REFERENCES {$p}users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Benutzer-Nachrichten (Member-Dashboard)'",

            'audit_log' => "CREATE TABLE IF NOT EXISTS {$p}audit_log (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NULL,
                category VARCHAR(50) NOT NULL COMMENT 'auth|theme|plugin|user|setting|media|system|security',
                action VARCHAR(100) NOT NULL,
                entity_type VARCHAR(100),
                entity_id BIGINT UNSIGNED NULL,
                description TEXT,
                ip_address VARCHAR(45),
                user_agent VARCHAR(500),
                metadata LONGTEXT COMMENT 'JSON-Daten',
                severity ENUM('info','warning','error','critical') NOT NULL DEFAULT 'info',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user_id (user_id),
                INDEX idx_category (category),
                INDEX idx_action (action),
                INDEX idx_severity (severity),
                INDEX idx_created_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'ai_quota_usage' => "CREATE TABLE IF NOT EXISTS {$p}ai_quota_usage (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                scope_name VARCHAR(40) NOT NULL,
                period_key VARCHAR(10) NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                provider_id VARCHAR(80) NOT NULL DEFAULT '',
                request_count INT UNSIGNED NOT NULL DEFAULT 0,
                character_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uk_ai_quota_scope_period (scope_name, period_key, user_id, provider_id),
                INDEX idx_ai_quota_updated (updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'mail_log' => "CREATE TABLE IF NOT EXISTS {$p}mail_log (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                recipient VARCHAR(255) NOT NULL,
                subject VARCHAR(255) NOT NULL,
                status ENUM('sent','failed') NOT NULL DEFAULT 'sent',
                transport VARCHAR(50) NOT NULL DEFAULT 'smtp',
                provider VARCHAR(50) NOT NULL DEFAULT 'default',
                message_id VARCHAR(255) DEFAULT NULL,
                error_message TEXT DEFAULT NULL,
                meta LONGTEXT COMMENT 'JSON-Daten',
                source VARCHAR(100) NOT NULL DEFAULT 'system',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_status (status),
                INDEX idx_recipient (recipient),
                INDEX idx_created_at (created_at),
                INDEX idx_source (source)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'mail_queue' => "CREATE TABLE IF NOT EXISTS {$p}mail_queue (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                recipient VARCHAR(255) NOT NULL,
                subject VARCHAR(255) NOT NULL,
                body LONGTEXT,
                headers LONGTEXT COMMENT 'JSON-Daten',
                content_type VARCHAR(20) NOT NULL DEFAULT 'html',
                source VARCHAR(100) NOT NULL DEFAULT 'system',
                status ENUM('pending','processing','sent','failed') NOT NULL DEFAULT 'pending',
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                max_attempts INT UNSIGNED NOT NULL DEFAULT 5,
                available_at DATETIME DEFAULT NULL,
                sent_at DATETIME DEFAULT NULL,
                locked_at DATETIME DEFAULT NULL,
                last_attempt_at DATETIME DEFAULT NULL,
                attachment_path VARCHAR(500) DEFAULT NULL,
                attachment_name VARCHAR(255) DEFAULT NULL,
                attachment_mime VARCHAR(150) DEFAULT NULL,
                error_category VARCHAR(50) DEFAULT NULL,
                last_error TEXT DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_status_available (status, available_at),
                INDEX idx_available_at (available_at),
                INDEX idx_locked_at (locked_at),
                INDEX idx_error_category (error_category),
                INDEX idx_created_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'custom_fonts' => "CREATE TABLE IF NOT EXISTS {$p}custom_fonts (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                slug VARCHAR(100) NOT NULL,
                format VARCHAR(20) NOT NULL DEFAULT 'woff2',
                file_path VARCHAR(500) NOT NULL,
                css_path VARCHAR(500) DEFAULT NULL,
                source VARCHAR(50) NOT NULL DEFAULT 'upload' COMMENT 'upload|google-fonts-local',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY idx_slug (slug),
                INDEX idx_source (source)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c}",

            'site_tables' => "CREATE TABLE IF NOT EXISTS {$p}site_tables (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                table_name VARCHAR(255) NOT NULL,
                table_slug VARCHAR(191) DEFAULT NULL,
                description TEXT DEFAULT NULL,
                columns_json LONGTEXT DEFAULT NULL,
                rows_json LONGTEXT DEFAULT NULL,
                settings_json LONGTEXT DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                trashed_at DATETIME DEFAULT NULL,
                trashed_by INT UNSIGNED DEFAULT NULL,
                UNIQUE KEY uniq_table_slug (table_slug),
                INDEX idx_table_name (table_name),
                INDEX idx_updated_at (updated_at),
                INDEX idx_trashed_at (trashed_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Site-Tabellen und Hub-Inhalte'",

            'favorites' => "CREATE TABLE IF NOT EXISTS {$p}favorites (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                post_id BIGINT UNSIGNED NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY unique_user_post (user_id, post_id),
                INDEX idx_post_id (post_id),
                FOREIGN KEY (user_id) REFERENCES {$p}users(id) ON DELETE CASCADE,
                FOREIGN KEY (post_id) REFERENCES {$p}posts(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Benutzer-Merkliste'",

            'notifications' => "CREATE TABLE IF NOT EXISTS {$p}notifications (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                type VARCHAR(50) NOT NULL DEFAULT 'system' COMMENT 'system|message|comment|event',
                title VARCHAR(255) DEFAULT NULL,
                message TEXT,
                url VARCHAR(500) DEFAULT NULL COMMENT 'Ziel-Link (optional)',
                group_key VARCHAR(120) DEFAULT NULL COMMENT 'Bündelung gleichartiger Hinweise, z. B. community:topic:12',
                event_count INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Anzahl gebündelter Ereignisse',
                is_read TINYINT(1) NOT NULL DEFAULT 0,
                read_at TIMESTAMP NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_is_read (is_read),
                INDEX idx_type (type),
                INDEX idx_user_created (user_id, created_at),
                INDEX idx_user_group (user_id, group_key, is_read),
                INDEX idx_created_at (created_at),
                FOREIGN KEY (user_id) REFERENCES {$p}users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Member-Benachrichtigungen'",

            'security_log' => "CREATE TABLE IF NOT EXISTS {$p}security_log (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                action VARCHAR(50) NOT NULL DEFAULT 'blocked' COMMENT 'blocked|allowed|rate_limited|challenge|simulated',
                ip_address VARCHAR(45) DEFAULT NULL,
                request_uri VARCHAR(1000) DEFAULT NULL,
                user_agent VARCHAR(500) DEFAULT NULL,
                rule_matched VARCHAR(255) DEFAULT NULL,
                user_id INT UNSIGNED DEFAULT NULL,
                extra TEXT DEFAULT NULL COMMENT 'JSON-Zusatzdaten',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_action (action),
                INDEX idx_ip_address (ip_address),
                INDEX idx_created_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Firewall-Sicherheitsprotokoll'",

            'post_tags' => "CREATE TABLE IF NOT EXISTS {$p}post_tags (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                slug VARCHAR(100) NOT NULL UNIQUE,
                slug_en VARCHAR(100) DEFAULT NULL,
                description TEXT,
                post_count INT UNSIGNED NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_slug_en (slug_en)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Blog-Schlagwörter'",

            'post_tag_rel' => "CREATE TABLE IF NOT EXISTS {$p}post_tag_rel (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                post_id BIGINT UNSIGNED NOT NULL,
                tag_id INT UNSIGNED NOT NULL,
                sort_at DATETIME DEFAULT NULL,
                UNIQUE KEY unique_post_tag (post_id, tag_id),
                INDEX idx_tag_id (tag_id),
                INDEX idx_post_tag_rel_tag_sort (tag_id, sort_at, post_id),
                FOREIGN KEY (post_id) REFERENCES {$p}posts(id) ON DELETE CASCADE,
                FOREIGN KEY (tag_id) REFERENCES {$p}post_tags(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Post-Tag-Zuordnung'",

            'post_category_rel' => "CREATE TABLE IF NOT EXISTS {$p}post_category_rel (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                post_id BIGINT UNSIGNED NOT NULL,
                category_id INT UNSIGNED NOT NULL,
                UNIQUE KEY unique_post_category (post_id, category_id),
                INDEX idx_category_id (category_id),
                FOREIGN KEY (post_id) REFERENCES {$p}posts(id) ON DELETE CASCADE,
                FOREIGN KEY (category_id) REFERENCES {$p}post_categories(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Post-Kategorie-Zuordnung'",

            // v25: eigene Admin-Sidebar-Layouts (AdminMenu\LayoutRepository), eine Zeile je Bereich:
            // site_key '' = global, sonst Site-Schlüssel aus Einstellungen › MultiSites.
            'admin_menu_layouts' => "CREATE TABLE IF NOT EXISTS {$p}admin_menu_layouts (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                site_key VARCHAR(64) NOT NULL DEFAULT '',
                layout_json MEDIUMTEXT NULL,
                version INT UNSIGNED NOT NULL DEFAULT 1,
                updated_by INT UNSIGNED NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY uniq_admin_menu_layouts_site (site_key)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Eigene Admin-Sidebar-Layouts'",

            // v25: lange Admin-Aufgaben in Schritten (BatchJobService, admin-batch-runner.js), je Typ und
            // Scope höchstens ein aktiver Job; Cursor und Zähler in state_json, Sperre per lock_token.
            'batch_jobs' => "CREATE TABLE IF NOT EXISTS {$p}batch_jobs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                job_type VARCHAR(60) NOT NULL,
                scope_key VARCHAR(120) NOT NULL DEFAULT '',
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                total INT UNSIGNED NOT NULL DEFAULT 0,
                processed INT UNSIGNED NOT NULL DEFAULT 0,
                failed INT UNSIGNED NOT NULL DEFAULT 0,
                state_json LONGTEXT NULL,
                errors_json MEDIUMTEXT NULL,
                message VARCHAR(255) NOT NULL DEFAULT '',
                lock_token CHAR(32) NULL,
                locked_until DATETIME NULL,
                created_by INT UNSIGNED NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                finished_at DATETIME NULL,
                INDEX idx_batch_jobs_lookup (job_type, scope_key, status),
                INDEX idx_batch_jobs_updated (updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Lange Admin-Aufgaben (BatchJobService)'",

            // v25: Formulare (FormService). Definitionen mit Feldern und Einstellungen als JSON; das
            // Kontaktformular (`kontakt`) ist die erste eingebaute Definition. legacy_id = ID im Plugin cms-contact.
            'form_forms' => "CREATE TABLE IF NOT EXISTS {$p}form_forms (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                form_key VARCHAR(64) NOT NULL,
                title VARCHAR(255) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'active',
                is_builtin TINYINT(1) NOT NULL DEFAULT 0,
                fields_json LONGTEXT NULL,
                settings_json LONGTEXT NULL,
                legacy_id INT UNSIGNED NULL,
                previous_status VARCHAR(20) NULL,
                trashed_at DATETIME NULL,
                trashed_by INT UNSIGNED NULL,
                created_by INT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_form_forms_key (form_key),
                UNIQUE KEY uniq_form_forms_legacy (legacy_id),
                INDEX idx_form_forms_status (status),
                INDEX idx_form_forms_trashed (trashed_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Formulardefinitionen (FormService)'",

            // v25: Formulareingänge. Feldwerte als Momentaufnahme in data_json; keine IP-Adresse, kein User-Agent.
            'form_submissions' => "CREATE TABLE IF NOT EXISTS {$p}form_submissions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                form_id INT UNSIGNED NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'new',
                previous_status VARCHAR(20) NULL,
                trashed_at DATETIME NULL,
                trashed_by INT UNSIGNED NULL,
                user_id INT UNSIGNED NULL,
                sender_name VARCHAR(255) NOT NULL DEFAULT '',
                sender_email VARCHAR(254) NOT NULL DEFAULT '',
                subject VARCHAR(500) NOT NULL DEFAULT '',
                data_json LONGTEXT NULL,
                meta_json MEDIUMTEXT NULL,
                locale VARCHAR(10) NOT NULL DEFAULT 'de',
                source_url VARCHAR(500) NOT NULL DEFAULT '',
                consent_at DATETIME NULL,
                read_at DATETIME NULL,
                done_at DATETIME NULL,
                legacy_id INT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_form_submissions_legacy (legacy_id),
                INDEX idx_form_submissions_form (form_id, status, created_at),
                INDEX idx_form_submissions_status (status, created_at),
                INDEX idx_form_submissions_retention (form_id, created_at),
                INDEX idx_form_submissions_email (sender_email(191)),
                INDEX idx_form_submissions_user (user_id),
                INDEX idx_form_submissions_trashed (trashed_at),
                INDEX idx_form_submissions_created (created_at),
                {$fk('fk_form_submissions_form')}FOREIGN KEY (form_id) REFERENCES {$p}form_forms(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Formulareingänge (FormSubmissionService)'",

            // v25: hochgeladene Dateien eines Eingangs; die Dateien liegen im privaten Speicher (forms/uploads).
            'form_submission_files' => "CREATE TABLE IF NOT EXISTS {$p}form_submission_files (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                submission_id BIGINT UNSIGNED NOT NULL,
                field_name VARCHAR(64) NOT NULL DEFAULT '',
                original_name VARCHAR(255) NOT NULL DEFAULT '',
                stored_name VARCHAR(190) NOT NULL,
                mime_type VARCHAR(127) NOT NULL DEFAULT '',
                size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_form_submission_files_submission (submission_id),
                {$fk('fk_form_submission_files_submission')}FOREIGN KEY (submission_id) REFERENCES {$p}form_submissions(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Datei-Uploads der Formulareingänge'",

            // v25: Downloads (DownloadService). Kategorien und Schlagwörter in einer Tabelle (term_type).
            'downloads_terms' => "CREATE TABLE IF NOT EXISTS {$p}downloads_terms (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                term_type VARCHAR(20) NOT NULL DEFAULT 'category',
                name VARCHAR(190) NOT NULL,
                slug VARCHAR(190) NOT NULL,
                description TEXT NULL,
                icon VARCHAR(64) NOT NULL DEFAULT '',
                status VARCHAR(20) NOT NULL DEFAULT 'active',
                sort_order INT NOT NULL DEFAULT 0,
                legacy_id INT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                image_media VARCHAR(500) NOT NULL DEFAULT '',
                UNIQUE KEY uniq_downloads_terms_slug (term_type, slug),
                INDEX idx_downloads_terms_sort (term_type, sort_order),
                INDEX idx_downloads_terms_legacy (term_type, legacy_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Download-Kategorien und -Schlagwörter'",

            // v25: Download-Einträge. Dateien hängen an den Versionen; download_count zählt ohne Personendaten.
            'downloads_items' => "CREATE TABLE IF NOT EXISTS {$p}downloads_items (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL,
                slug VARCHAR(190) NOT NULL,
                summary TEXT NULL,
                description MEDIUMTEXT NULL,
                category_id INT UNSIGNED NULL,
                cover_media VARCHAR(500) NOT NULL DEFAULT '',
                file_type VARCHAR(20) NOT NULL DEFAULT '',
                author_name VARCHAR(190) NOT NULL DEFAULT '',
                license VARCHAR(190) NOT NULL DEFAULT '',
                requirements VARCHAR(500) NOT NULL DEFAULT '',
                external_links TEXT NULL,
                is_signed TINYINT(1) NOT NULL DEFAULT 0,
                signature_info VARCHAR(255) NOT NULL DEFAULT '',
                access_level VARCHAR(20) NOT NULL DEFAULT 'public',
                access_roles TEXT NULL,
                access_plans TEXT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'draft',
                previous_status VARCHAR(20) NULL,
                trashed_at DATETIME NULL,
                trashed_by INT UNSIGNED NULL,
                is_featured TINYINT(1) NOT NULL DEFAULT 0,
                sort_order INT NOT NULL DEFAULT 0,
                seo_title VARCHAR(255) NOT NULL DEFAULT '',
                seo_description VARCHAR(500) NOT NULL DEFAULT '',
                seo_noindex TINYINT(1) NOT NULL DEFAULT 0,
                download_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
                download_count_base BIGINT UNSIGNED NOT NULL DEFAULT 0,
                legacy_id INT UNSIGNED NULL,
                created_by INT UNSIGNED NULL,
                updated_by INT UNSIGNED NULL,
                published_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                custom_fields_json LONGTEXT DEFAULT NULL,
                cover_texts_json TEXT DEFAULT NULL,
                cover_source_url VARCHAR(500) NOT NULL DEFAULT '',
                UNIQUE KEY uniq_downloads_items_slug (slug),
                UNIQUE KEY uniq_downloads_items_legacy (legacy_id),
                INDEX idx_downloads_items_status (status, updated_at),
                INDEX idx_downloads_items_category (category_id),
                INDEX idx_downloads_items_access (access_level),
                INDEX idx_downloads_items_type (file_type),
                INDEX idx_downloads_items_trashed (trashed_at),
                {$fk('fk_downloads_items_category')}FOREIGN KEY (category_id) REFERENCES {$p}downloads_terms(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Downloads (DownloadService)'",

            // v25: Versionen eines Downloads. current_flag ist 1 oder NULL; der eindeutige Index lässt je Download
            // genau eine aktuelle Version zu. Datei im privaten Speicher (file_area + file_path) oder externer Link.
            'downloads_versions' => "CREATE TABLE IF NOT EXISTS {$p}downloads_versions (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                download_id INT UNSIGNED NOT NULL,
                version VARCHAR(50) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'archived',
                current_flag TINYINT(1) NULL,
                file_area VARCHAR(40) NOT NULL DEFAULT '',
                file_path VARCHAR(500) NOT NULL DEFAULT '',
                file_name VARCHAR(255) NOT NULL DEFAULT '',
                file_ext VARCHAR(20) NOT NULL DEFAULT '',
                mime_type VARCHAR(127) NOT NULL DEFAULT '',
                file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
                sha256 CHAR(64) NOT NULL DEFAULT '',
                external_url VARCHAR(500) NOT NULL DEFAULT '',
                release_date DATE NULL,
                changelog TEXT NULL,
                download_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
                legacy_id INT UNSIGNED NULL,
                legacy_path VARCHAR(500) NULL,
                created_by INT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_downloads_versions_number (download_id, version),
                UNIQUE KEY uniq_downloads_versions_current (download_id, current_flag),
                INDEX idx_downloads_versions_legacy (legacy_id),
                INDEX idx_downloads_versions_legacy_path (legacy_path(191)),
                {$fk('fk_downloads_versions_item')}FOREIGN KEY (download_id) REFERENCES {$p}downloads_items(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Download-Versionen'",

            'downloads_item_terms' => "CREATE TABLE IF NOT EXISTS {$p}downloads_item_terms (
                download_id INT UNSIGNED NOT NULL,
                term_id INT UNSIGNED NOT NULL,
                PRIMARY KEY (download_id, term_id),
                INDEX idx_downloads_item_terms_term (term_id),
                {$fk('fk_downloads_item_terms_item')}FOREIGN KEY (download_id) REFERENCES {$p}downloads_items(id) ON DELETE CASCADE,
                {$fk('fk_downloads_item_terms_term')}FOREIGN KEY (term_id) REFERENCES {$p}downloads_terms(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Schlagwörter je Download'",

            // v25: Werte der frei definierbaren Eigenschaftsfelder (Definition in den Download-Einstellungen).
            'downloads_property_values' => "CREATE TABLE IF NOT EXISTS {$p}downloads_property_values (
                download_id INT UNSIGNED NOT NULL,
                field_key VARCHAR(40) NOT NULL,
                value TEXT NULL,
                PRIMARY KEY (download_id, field_key),
                {$fk('fk_downloads_property_values_item')}FOREIGN KEY (download_id) REFERENCES {$p}downloads_items(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Eigenschaftswerte der Downloads'",

            // v25: „Verwendet in“-Index (Beiträge/Seiten mit Download-Block).
            'downloads_usage' => "CREATE TABLE IF NOT EXISTS {$p}downloads_usage (
                download_id INT UNSIGNED NOT NULL,
                content_type VARCHAR(20) NOT NULL,
                content_id INT UNSIGNED NOT NULL,
                PRIMARY KEY (download_id, content_type, content_id),
                INDEX idx_downloads_usage_content (content_type, content_id),
                {$fk('fk_downloads_usage_item')}FOREIGN KEY (download_id) REFERENCES {$p}downloads_items(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Verwendungen der Downloads in Inhalten'",

            // v25: Rohzeilen der Download-Zählung ohne Personendaten (kein IP, kein User-Agent). dedupe_hash ist ein
            // HMAC und wird nach 24 Stunden geleert; aggregierte Zeilen löscht die Aufbewahrungsregel downloads.events.
            'downloads_events' => "CREATE TABLE IF NOT EXISTS {$p}downloads_events (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                download_id INT UNSIGNED NOT NULL,
                version_id INT UNSIGNED NOT NULL DEFAULT 0,
                source_type VARCHAR(20) NOT NULL DEFAULT '',
                source_id INT UNSIGNED NOT NULL DEFAULT 0,
                dedupe_hash CHAR(64) NULL,
                aggregated TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                INDEX idx_downloads_events_dedupe (dedupe_hash, created_at),
                INDEX idx_downloads_events_aggregate (aggregated, created_at),
                INDEX idx_downloads_events_item (download_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Download-Abrufe (Rohzeilen, ohne Personendaten)'",

            'downloads_stats_daily' => "CREATE TABLE IF NOT EXISTS {$p}downloads_stats_daily (
                stat_date DATE NOT NULL,
                download_id INT UNSIGNED NOT NULL,
                version_id INT UNSIGNED NOT NULL DEFAULT 0,
                source_type VARCHAR(20) NOT NULL DEFAULT '',
                source_id INT UNSIGNED NOT NULL DEFAULT 0,
                hits INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (stat_date, download_id, version_id, source_type, source_id),
                INDEX idx_downloads_stats_daily_item (download_id, stat_date)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Download-Abrufe je Tag'",

            // v25: Grenzwert je Besucher; key_hash ist ein HMAC über die IP-Adresse (keine Klartext-IP).
            'downloads_rate_limits' => "CREATE TABLE IF NOT EXISTS {$p}downloads_rate_limits (
                key_hash CHAR(64) NOT NULL PRIMARY KEY,
                request_count INT UNSIGNED NOT NULL DEFAULT 0,
                window_started_at INT UNSIGNED NOT NULL DEFAULT 0,
                INDEX idx_downloads_rate_limits_window (window_started_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Abruf-Grenzwerte der Downloads'",

            // v25: Feed-Aggregator (ehemals Plugin cms-feed): Bereiche, Quellen, Artikel, Digests, Mitglieder-Abos
            // und Abruf-Queue. legacy_id = ID in den Plugin-Tabellen (idempotente Übernahme).
            'feeds_categories' => "CREATE TABLE IF NOT EXISTS {$p}feeds_categories (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(150) NOT NULL,
                name_en VARCHAR(150) NOT NULL DEFAULT '',
                slug VARCHAR(150) NOT NULL,
                description TEXT NULL,
                description_en TEXT NULL,
                icon VARCHAR(32) NOT NULL DEFAULT '',
                is_public TINYINT(1) NOT NULL DEFAULT 1,
                sort_order INT NOT NULL DEFAULT 0,
                layout VARCHAR(30) NOT NULL DEFAULT 'grid',
                items_per_page INT UNSIGNED NOT NULL DEFAULT 20,
                legacy_id INT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_feeds_categories_slug (slug),
                UNIQUE KEY uniq_feeds_categories_legacy (legacy_id),
                INDEX idx_feeds_categories_public (is_public, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Feed-Aggregator: Bereiche'",

            'feeds_sources' => "CREATE TABLE IF NOT EXISTS {$p}feeds_sources (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                category_id INT UNSIGNED NOT NULL,
                name VARCHAR(255) NOT NULL,
                feed_url VARCHAR(2048) NOT NULL,
                site_url VARCHAR(2048) NOT NULL DEFAULT '',
                description TEXT NULL,
                icon_url VARCHAR(2048) NOT NULL DEFAULT '',
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                fetch_interval INT UNSIGNED NOT NULL DEFAULT 60,
                max_items INT UNSIGNED NOT NULL DEFAULT 50,
                last_fetched_at DATETIME NULL,
                last_error VARCHAR(500) NULL,
                last_error_at DATETIME NULL,
                error_count INT UNSIGNED NOT NULL DEFAULT 0,
                item_count INT UNSIGNED NOT NULL DEFAULT 0,
                legacy_id INT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_feeds_sources_legacy (legacy_id),
                INDEX idx_feeds_sources_category (category_id),
                INDEX idx_feeds_sources_due (is_active, last_fetched_at),
                INDEX idx_feeds_sources_url (feed_url(191)),
                {$fk('fk_feeds_sources_category')}FOREIGN KEY (category_id) REFERENCES {$p}feeds_categories(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Feed-Aggregator: Quellen (RSS/Atom)'",

            'feeds_items' => "CREATE TABLE IF NOT EXISTS {$p}feeds_items (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                source_id INT UNSIGNED NOT NULL,
                category_id INT UNSIGNED NOT NULL,
                guid VARCHAR(500) NOT NULL,
                title VARCHAR(500) NOT NULL,
                link VARCHAR(2048) NOT NULL DEFAULT '',
                description TEXT NULL,
                content LONGTEXT NULL,
                author VARCHAR(190) NOT NULL DEFAULT '',
                image_url VARCHAR(2048) NOT NULL DEFAULT '',
                pub_date DATETIME NOT NULL,
                is_featured TINYINT(1) NOT NULL DEFAULT 0,
                is_hidden TINYINT(1) NOT NULL DEFAULT 0,
                legacy_id INT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_feeds_items_guid (source_id, guid(191)),
                INDEX idx_feeds_items_category (category_id, is_hidden, pub_date),
                INDEX idx_feeds_items_pub_date (pub_date),
                INDEX idx_feeds_items_featured (is_featured),
                INDEX idx_feeds_items_legacy (legacy_id),
                {$fk('fk_feeds_items_source')}FOREIGN KEY (source_id) REFERENCES {$p}feeds_sources(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Feed-Aggregator: Artikel'",

            'feeds_digests' => "CREATE TABLE IF NOT EXISTS {$p}feeds_digests (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(150) NOT NULL,
                email VARCHAR(255) NOT NULL,
                category_ids TEXT NOT NULL,
                frequency TINYINT UNSIGNED NOT NULL DEFAULT 1,
                language VARCHAR(5) NOT NULL DEFAULT 'de',
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                last_sent_at DATETIME NULL,
                legacy_id INT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_feeds_digests_legacy (legacy_id),
                INDEX idx_feeds_digests_active (is_active),
                INDEX idx_feeds_digests_email (email(191))
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Feed-Aggregator: E-Mail-Digests'",

            // Ein Abo je Mitglied; die E-Mail-Adresse kommt beim Versand aus dem Benutzerkonto.
            'feeds_subscriptions' => "CREATE TABLE IF NOT EXISTS {$p}feeds_subscriptions (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                source_ids LONGTEXT NULL,
                frequency VARCHAR(20) NOT NULL DEFAULT 'daily',
                daily_mode VARCHAR(20) NOT NULL DEFAULT '09',
                weekly_day TINYINT UNSIGNED NOT NULL DEFAULT 1,
                weekly_time VARCHAR(5) NOT NULL DEFAULT '09',
                language VARCHAR(5) NOT NULL DEFAULT 'de',
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                last_sent_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_feeds_subscriptions_user (user_id),
                INDEX idx_feeds_subscriptions_active (is_active)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Feed-Aggregator: Mitglieder-Abos'",

            'feeds_fetch_queue' => "CREATE TABLE IF NOT EXISTS {$p}feeds_fetch_queue (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                source_id INT UNSIGNED NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                trigger_type VARCHAR(20) NOT NULL DEFAULT 'cron',
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                items_new INT UNSIGNED NOT NULL DEFAULT 0,
                error VARCHAR(500) NULL,
                claim_token CHAR(32) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                started_at DATETIME NULL,
                processed_at DATETIME NULL,
                INDEX idx_feeds_fetch_queue_status (status, id),
                INDEX idx_feeds_fetch_queue_source (source_id, status),
                INDEX idx_feeds_fetch_queue_claim (claim_token),
                {$fk('fk_feeds_fetch_queue_source')}FOREIGN KEY (source_id) REFERENCES {$p}feeds_sources(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Feed-Aggregator: Abruf-Queue und Protokoll'",

            // v25: Übersetzungsstatus (TranslationStatusService) – Fingerabdruck der deutschen Quelle und der Übersetzung
            // beim letzten Abgleich. Weicht die Quelle ab, gilt die Übersetzung als veraltet.
            'translation_sync' => "CREATE TABLE IF NOT EXISTS {$p}translation_sync (
                content_type VARCHAR(20) NOT NULL,
                content_id INT UNSIGNED NOT NULL,
                locale VARCHAR(10) NOT NULL,
                source_hash CHAR(40) NOT NULL,
                target_hash CHAR(40) NOT NULL,
                method VARCHAR(20) NOT NULL DEFAULT 'edit',
                synced_by INT UNSIGNED NULL,
                synced_at DATETIME NOT NULL,
                PRIMARY KEY (content_type, content_id, locale),
                INDEX idx_translation_sync_synced (synced_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Übersetzungsstatus: Abgleich Quelle/Übersetzung'",

            // v25: Knowledgebase (ehemals Plugin cms-knowledgebase) – gleiche Tabellennamen wie im Plugin, damit
            // vorhandene Daten an Ort und Stelle bleiben. Acht Inhaltsbereiche als Editor.js-JSON; Papierkorb über
            // trashed_at. Fehlende Spalten älterer Plugin-Stände ergänzt Knowledgebase\Database\Installer.
            'kb_entries' => "CREATE TABLE IF NOT EXISTS {$p}kb_entries (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL,
                keyword VARCHAR(190) NOT NULL,
                slug VARCHAR(190) NOT NULL,
                excerpt TEXT DEFAULT NULL,
                content LONGTEXT DEFAULT NULL,
                content_details LONGTEXT DEFAULT NULL,
                content_benefits LONGTEXT DEFAULT NULL,
                content_practice LONGTEXT DEFAULT NULL,
                content_notes LONGTEXT DEFAULT NULL,
                content_license LONGTEXT DEFAULT NULL,
                content_conclusion LONGTEXT DEFAULT NULL,
                content_links LONGTEXT DEFAULT NULL,
                tooltip_text TEXT DEFAULT NULL,
                synonyms TEXT DEFAULT NULL,
                category VARCHAR(120) DEFAULT NULL,
                priority INT NOT NULL DEFAULT 100,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                is_case_sensitive TINYINT(1) NOT NULL DEFAULT 0,
                is_whole_word TINYINT(1) NOT NULL DEFAULT 1,
                max_links_per_page INT NOT NULL DEFAULT 1,
                trashed_at DATETIME NULL DEFAULT NULL,
                trashed_by INT UNSIGNED NULL DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                expires_at DATETIME DEFAULT NULL,
                review_due_at DATETIME DEFAULT NULL,
                expiry_notified_at DATETIME DEFAULT NULL,
                review_notified_at DATETIME DEFAULT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                custom_fields_json LONGTEXT DEFAULT NULL,
                UNIQUE KEY uniq_slug (slug),
                KEY idx_keyword (keyword),
                KEY idx_active_priority (is_active, priority),
                KEY idx_category (category),
                KEY idx_kb_trashed (trashed_at),
                KEY idx_kb_expires (is_active, expires_at),
                KEY idx_kb_review_due (review_due_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Knowledgebase: Einträge'",

            'kb_categories' => "CREATE TABLE IF NOT EXISTS {$p}kb_categories (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(120) NOT NULL,
                slug VARCHAR(140) NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_kb_category_name (name),
                UNIQUE KEY uniq_kb_category_slug (slug),
                KEY idx_kb_category_sort (sort_order, name)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Knowledgebase: Kategorien'",

            'kb_settings' => "CREATE TABLE IF NOT EXISTS {$p}kb_settings (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                setting_key VARCHAR(100) NOT NULL,
                setting_value LONGTEXT DEFAULT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_setting_key (setting_key)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Knowledgebase: Einstellungen'",

            // Newsletter (ehemals Plugin cms-newsletter): gleiche Tabellennamen wie das Plugin, ergänzt um Sprache,
            // Konto, Einwilligung, Abmeldezeitpunkt, Kampagnen-Inhalt und Versandzähler. Ältere Plugin-Tabellen hebt
            // `Newsletter\NewsletterInstaller` an.
            'newsletter_subscribers' => "CREATE TABLE IF NOT EXISTS {$p}newsletter_subscribers (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(190) NOT NULL,
                first_name VARCHAR(120) DEFAULT '',
                last_name VARCHAR(120) DEFAULT '',
                status VARCHAR(30) NOT NULL DEFAULT 'pending',
                source VARCHAR(50) NOT NULL DEFAULT 'admin',
                segment_slug VARCHAR(120) DEFAULT '',
                locale VARCHAR(5) NOT NULL DEFAULT 'de',
                user_id INT UNSIGNED DEFAULT NULL,
                optin_token VARCHAR(120) DEFAULT '',
                optin_sent_at DATETIME NULL,
                consent_at DATETIME NULL,
                consent_text VARCHAR(500) DEFAULT NULL,
                confirmed_at DATETIME NULL,
                unsubscribed_at DATETIME NULL,
                last_sent_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_email (email),
                KEY idx_status (status),
                KEY idx_segment (segment_slug),
                KEY idx_token (optin_token),
                KEY idx_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Newsletter: Abonnenten'",

            'newsletter_templates' => "CREATE TABLE IF NOT EXISTS {$p}newsletter_templates (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(180) NOT NULL,
                subject VARCHAR(255) NOT NULL,
                content_html LONGTEXT NULL,
                content_text LONGTEXT NULL,
                status VARCHAR(30) NOT NULL DEFAULT 'draft',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Newsletter: Vorlagen'",

            'newsletter_campaigns' => "CREATE TABLE IF NOT EXISTS {$p}newsletter_campaigns (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                template_id INT UNSIGNED DEFAULT NULL,
                name VARCHAR(180) NOT NULL,
                subject VARCHAR(255) NOT NULL,
                preview_text VARCHAR(255) DEFAULT '',
                content_html LONGTEXT NULL,
                content_text LONGTEXT NULL,
                digest_json TEXT NULL,
                segment_slug VARCHAR(120) DEFAULT '',
                locale VARCHAR(5) NOT NULL DEFAULT '',
                status VARCHAR(30) NOT NULL DEFAULT 'draft',
                is_public TINYINT(1) NOT NULL DEFAULT 0,
                layout VARCHAR(40) NOT NULL DEFAULT '',
                accent VARCHAR(7) NOT NULL DEFAULT '',
                scheduled_at DATETIME NULL,
                started_at DATETIME NULL,
                sent_at DATETIME NULL,
                recipient_count INT UNSIGNED NOT NULL DEFAULT 0,
                sent_count INT UNSIGNED NOT NULL DEFAULT 0,
                failed_count INT UNSIGNED NOT NULL DEFAULT 0,
                created_by INT UNSIGNED DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_status (status),
                KEY idx_template (template_id),
                KEY idx_scheduled (status, scheduled_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Newsletter: Kampagnen'",

            'newsletter_sends' => "CREATE TABLE IF NOT EXISTS {$p}newsletter_sends (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                campaign_id INT UNSIGNED NOT NULL,
                subscriber_id INT UNSIGNED NOT NULL,
                status VARCHAR(30) NOT NULL DEFAULT 'queued',
                sent_at DATETIME NULL,
                opened_at DATETIME NULL,
                clicked_at DATETIME NULL,
                last_error TEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_campaign_subscriber (campaign_id, subscriber_id),
                KEY idx_campaign (campaign_id, status),
                KEY idx_subscriber (subscriber_id),
                KEY idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Newsletter: Versand je Empfänger'",

            'newsletter_settings' => "CREATE TABLE IF NOT EXISTS {$p}newsletter_settings (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                setting_key VARCHAR(120) NOT NULL,
                setting_value LONGTEXT NULL,
                UNIQUE KEY uniq_setting_key (setting_key)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Newsletter: Einstellungen'",

            // v25: Suchbegriff-Statistik (SearchTermStatsService) – Rohdaten ohne IP und Benutzer, täglich zu
            // Tageswerten verdichtet; die Frist regelt die Aufbewahrungsregel `search_terms`.
            'search_queries' => "CREATE TABLE IF NOT EXISTS {$p}search_queries (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                term VARCHAR(190) NOT NULL,
                locale VARCHAR(10) NOT NULL DEFAULT 'de',
                result_count INT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                INDEX idx_search_queries_created (created_at),
                INDEX idx_search_queries_locale (locale, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Suchanfragen (Rohdaten, anonym)'",

            'search_term_daily' => "CREATE TABLE IF NOT EXISTS {$p}search_term_daily (
                day DATE NOT NULL,
                locale VARCHAR(10) NOT NULL DEFAULT 'de',
                term VARCHAR(190) NOT NULL,
                searches INT UNSIGNED NOT NULL DEFAULT 0,
                zero_hits INT UNSIGNED NOT NULL DEFAULT 0,
                result_sum BIGINT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (day, locale, term),
                INDEX idx_search_term_daily_term (term)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Suchbegriffe je Tag'",

            // v25: Papierkorb für Mediendateien (MediaTrashProvider): Dateien liegen bis zum Löschen im privaten
            // Speicher, payload_json hält Dateiliste, Metadaten und Medien-Zeilen für die Wiederherstellung.
            'trash_media' => "CREATE TABLE IF NOT EXISTS {$p}trash_media (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                original_path VARCHAR(500) NOT NULL,
                storage_name VARCHAR(190) NOT NULL,
                title VARCHAR(255) NOT NULL DEFAULT '',
                filetype VARCHAR(100) NOT NULL DEFAULT '',
                filesize BIGINT UNSIGNED NOT NULL DEFAULT 0,
                payload_json LONGTEXT NULL,
                trashed_at DATETIME NOT NULL,
                trashed_by INT UNSIGNED NULL,
                INDEX idx_trash_media_trashed (trashed_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Papierkorb der Mediendateien'",

            // v26: Passwort-Historie (PasswordPolicyService) – frühere bcrypt-Hashes, nie Klartext.
            'password_history' => "CREATE TABLE IF NOT EXISTS {$p}password_history (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                password_hash VARCHAR(255) NOT NULL,
                created_at DATETIME NOT NULL,
                INDEX idx_password_history_user (user_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Frühere Passwort-Hashes für die Wiederverwendungssperre'",

            // v26: SSO-Bindungen (Entra ID). Zuordnung nur über unveränderliche IDs (tenant_id + subject = oid),
            // nie über Benutzername oder E-Mail (GHSA-6hhv-gc4g-f4r7). Keine Tokens.
            'user_identities' => "CREATE TABLE IF NOT EXISTS {$p}user_identities (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                provider VARCHAR(20) NOT NULL,
                tenant_id CHAR(36) NOT NULL,
                subject VARCHAR(64) NOT NULL,
                email_at_link VARCHAR(150) NULL,
                provisioned TINYINT(1) NOT NULL DEFAULT 0,
                linked_at DATETIME NOT NULL,
                last_login_at DATETIME NULL,
                UNIQUE KEY uq_user_identities_subject (provider, tenant_id, subject),
                UNIQUE KEY uq_user_identities_user_provider (user_id, provider),
                INDEX idx_user_identities_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='SSO-Bindungen (Entra ID)'",

            // v26: Verwendungsnachweis für Medien (MediaUsageIndex, Bereich 2b). media_path ist der Originalpfad relativ zu
            // uploads/; Derivate (Größen, WebP, AVIF) werden beim Indizieren auf das Original zurückgeführt.
            'media_usage' => "CREATE TABLE IF NOT EXISTS {$p}media_usage (
                media_path VARCHAR(500) NOT NULL,
                content_type VARCHAR(30) NOT NULL,
                content_id BIGINT UNSIGNED NOT NULL,
                context VARCHAR(30) NOT NULL DEFAULT 'content',
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (media_path(191), content_type, content_id, context),
                KEY idx_media_usage_content (content_type, content_id),
                KEY idx_media_usage_updated (updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Verwendungsnachweis für Medien'",

            // v26: Freigabe-Verlauf je Inhalt (ContentWorkflow, Bereich 3a): Einreichen, Freigeben, Zurückgeben, Kommentare.
            'content_workflow_events' => "CREATE TABLE IF NOT EXISTS {$p}content_workflow_events (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                content_type VARCHAR(40) NOT NULL,
                content_id INT UNSIGNED NOT NULL,
                locale VARCHAR(10) NOT NULL DEFAULT '',
                action VARCHAR(30) NOT NULL,
                from_status VARCHAR(20) DEFAULT NULL,
                to_status VARCHAR(20) DEFAULT NULL,
                user_id INT UNSIGNED DEFAULT NULL,
                comment TEXT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_content_workflow_content (content_type, content_id, created_at),
                KEY idx_content_workflow_action (action, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Freigabe-Verlauf (Vier-Augen-Prinzip)'",

            // v26: Vorschau-Links für Entwürfe (ContentWorkflow). Gespeichert wird nur der SHA-256-Hash des Tokens.
            'content_preview_links' => "CREATE TABLE IF NOT EXISTS {$p}content_preview_links (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                content_type VARCHAR(40) NOT NULL,
                content_id INT UNSIGNED NOT NULL,
                token_hash CHAR(64) NOT NULL,
                expires_at DATETIME NOT NULL,
                created_by INT UNSIGNED DEFAULT NULL,
                created_at DATETIME NOT NULL,
                draft TINYINT(1) NOT NULL DEFAULT 0,
                locale VARCHAR(10) NOT NULL DEFAULT '',
                UNIQUE KEY uq_content_preview_token (token_hash),
                KEY idx_content_preview_content (content_type, content_id),
                KEY idx_content_preview_expires (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Vorschau-Links für Entwürfe'",

            // v26: Wiederverwendbare Editor.js-Blöcke (ReusableBlockService, Bereich 3b). Inhalt je Sprache als Editor.js-JSON.
            'reusable_blocks' => "CREATE TABLE IF NOT EXISTS {$p}reusable_blocks (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(150) NOT NULL,
                content LONGTEXT NOT NULL,
                content_en LONGTEXT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'active',
                created_by INT UNSIGNED NULL,
                updated_by INT UNSIGNED NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                KEY idx_reusable_blocks_status (status, title)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Wiederverwendbare Editor.js-Blöcke'",

            // v26: Wo ist ein Block eingebunden? (Cache-Invalidierung, „Verwendet in“, Löschwarnung)
            'reusable_block_usage' => "CREATE TABLE IF NOT EXISTS {$p}reusable_block_usage (
                block_id INT UNSIGNED NOT NULL,
                content_type VARCHAR(30) NOT NULL,
                content_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (block_id, content_type, content_id),
                KEY idx_reusable_block_usage_content (content_type, content_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Verwendung wiederverwendbarer Blöcke'",

            // v26: Einfacher Verlauf je Block (die letzten 20 Fassungen).
            'reusable_block_revisions' => "CREATE TABLE IF NOT EXISTS {$p}reusable_block_revisions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                block_id INT UNSIGNED NOT NULL,
                title VARCHAR(150) NOT NULL DEFAULT '',
                content LONGTEXT NOT NULL,
                content_en LONGTEXT NULL,
                created_by INT UNSIGNED NULL,
                created_at DATETIME NOT NULL,
                KEY idx_reusable_block_revisions_block (block_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Verlauf wiederverwendbarer Blöcke'",

            // v26: Offsite-Status je Backup (OffsiteBackupService, S3-kompatibel).
            'backup_offsite_uploads' => "CREATE TABLE IF NOT EXISTS {$p}backup_offsite_uploads (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                backup_name VARCHAR(128) NOT NULL,
                target VARCHAR(20) NOT NULL DEFAULT 's3',
                object_prefix VARCHAR(255) NOT NULL,
                status VARCHAR(12) NOT NULL,
                bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
                files INT UNSIGNED NOT NULL DEFAULT 0,
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                last_error VARCHAR(500) NULL,
                uploaded_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY uq_backup_offsite_backup_target (backup_name, target),
                INDEX idx_backup_offsite_status (status, updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Offsite-Uploads der Backups'",

            // v26: Ausgehende Webhooks (WebhookService). Geheimnis verschlüsselt (CryptoService, Kontext settings).
            'webhook_endpoints' => "CREATE TABLE IF NOT EXISTS {$p}webhook_endpoints (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                url VARCHAR(500) NOT NULL,
                events_json LONGTEXT NOT NULL,
                secret_encrypted TEXT NOT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                consecutive_failures INT UNSIGNED NOT NULL DEFAULT 0,
                disabled_reason VARCHAR(255) NULL,
                created_by INT UNSIGNED NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Empfänger ausgehender Webhooks'",

            // v26: Zustellungen ausgehender Webhooks (Warteschlange mit Wiederholungen).
            'webhook_deliveries' => "CREATE TABLE IF NOT EXISTS {$p}webhook_deliveries (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                endpoint_id INT UNSIGNED NOT NULL,
                delivery_uuid CHAR(36) NOT NULL,
                event VARCHAR(60) NOT NULL,
                payload_json LONGTEXT NOT NULL,
                status VARCHAR(12) NOT NULL DEFAULT 'pending',
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                next_attempt_at DATETIME NULL,
                response_status SMALLINT NULL,
                last_error VARCHAR(500) NULL,
                created_at DATETIME NOT NULL,
                delivered_at DATETIME NULL,
                UNIQUE KEY uq_webhook_deliveries_uuid (delivery_uuid),
                INDEX idx_webhook_deliveries_due (status, next_attempt_at),
                INDEX idx_webhook_deliveries_endpoint (endpoint_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Zustellungen ausgehender Webhooks'",

            // v26: Eingehende Ereignisse der Zahlungsanbieter (PaymentService). Jedes Ereignis genau einmal.
            'payment_events' => "CREATE TABLE IF NOT EXISTS {$p}payment_events (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                provider VARCHAR(20) NOT NULL,
                provider_event_id VARCHAR(255) NOT NULL,
                type VARCHAR(80) NOT NULL,
                order_id BIGINT UNSIGNED NULL,
                status VARCHAR(12) NOT NULL DEFAULT 'received',
                payload_hash CHAR(64) NOT NULL,
                error VARCHAR(500) NULL,
                received_at DATETIME NOT NULL,
                processed_at DATETIME NULL,
                UNIQUE KEY uq_payment_events_event (provider, provider_event_id),
                INDEX idx_payment_events_order (order_id),
                INDEX idx_payment_events_received (received_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Ereignisse der Zahlungsanbieter'",
            // v26: Rechnungs-Nummernkreise (InvoiceService, lückenlos, nie rückwärts).
            'invoice_sequences' => "CREATE TABLE IF NOT EXISTS {$p}invoice_sequences (
                sequence_key VARCHAR(30) NOT NULL PRIMARY KEY,
                next_number INT UNSIGNED NOT NULL,
                updated_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Rechnungs-Nummernkreise (lückenlos, nie rückwärts)'",

            // v26: Rechnungen und Storno-Rechnungen (unveränderlich, 8 Jahre; kein FK auf users); v36: E-Rechnung.
            'invoices' => "CREATE TABLE IF NOT EXISTS {$p}invoices (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                invoice_number VARCHAR(40) NOT NULL,
                sequence_key VARCHAR(30) NOT NULL,
                sequence_number INT UNSIGNED NOT NULL,
                type VARCHAR(12) NOT NULL DEFAULT 'invoice',
                order_id BIGINT UNSIGNED NULL,
                user_id INT UNSIGNED NULL,
                cancels_invoice_id BIGINT UNSIGNED NULL,
                issued_at DATETIME NOT NULL,
                service_period_start DATE NULL,
                service_period_end DATE NULL,
                currency CHAR(3) NOT NULL,
                net_total DECIMAL(12,2) NOT NULL,
                tax_total DECIMAL(12,2) NOT NULL,
                gross_total DECIMAL(12,2) NOT NULL,
                tax_mode VARCHAR(20) NOT NULL DEFAULT 'standard',
                snapshot_json LONGTEXT NOT NULL,
                pdf_path VARCHAR(255) NOT NULL,
                pdf_sha256 CHAR(64) NOT NULL,
                created_by INT UNSIGNED NULL,
                restricted_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                einvoice_format VARCHAR(20) NULL,
                einvoice_version VARCHAR(20) NULL,
                xml_path VARCHAR(255) NULL,
                xml_sha256 CHAR(64) NULL,
                UNIQUE KEY uq_invoices_number (invoice_number),
                UNIQUE KEY uq_invoices_sequence (sequence_key, sequence_number),
                UNIQUE KEY uq_invoices_cancels (cancels_invoice_id),
                KEY idx_invoices_user (user_id, issued_at),
                KEY idx_invoices_order (order_id),
                KEY idx_invoices_einvoice (einvoice_format, issued_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Rechnungen und Storno-Rechnungen (unveränderlich, 8 Jahre)'",

            // ── v27 (Release 4.2.0): Community-Modul (DOC_PLAN/v4/4.2-DATA-MODEL.md; HANDOFF-PR2-PR5.md archiviert: `git show 7070b4eaf^:DOC_PLAN/v4.2/HANDOFF-PR2-PR5.md`) ──────────────
            // Konventionen: InnoDB, feste Kollation, DATETIME in UTC (Dienste setzen die Zeit; CURRENT_TIMESTAMP ist nur das
            // Sicherheitsnetz), keine Fremdschlüssel (Konsistenz über die Dienste), Strukturwerte als LONGTEXT *_json, keine
            // NOT-NULL-Spalte ohne Default (Strict Mode; Textspalten ohne Default sind NULL-fähig, weil MySQL < 8.0.13 keinen
            // Default für TEXT kennt). Keine `legacy_*`-Spalten und keine Plugin-Weiterleitungen (E6: keine Datenübernahme).

            // v27: Kategorien = oberste Gliederung der Community-Startseite.
            'community_categories' => "CREATE TABLE IF NOT EXISTS {$p}community_categories (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(150) NOT NULL DEFAULT '',
                title_en VARCHAR(150) NULL,
                slug VARCHAR(160) NOT NULL DEFAULT '',
                slug_en VARCHAR(160) NULL,
                description TEXT NULL,
                description_en TEXT NULL,
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                is_visible TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_community_categories_slug (slug),
                KEY idx_community_categories_sort (is_visible, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Kategorien'",

            // v27: Foren (Baum über parent_id/path, Zähler denormalisiert, version = Cache-Schlüssel).
            'community_forums' => "CREATE TABLE IF NOT EXISTS {$p}community_forums (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                category_id INT UNSIGNED NOT NULL DEFAULT 0,
                parent_id INT UNSIGNED NULL,
                depth TINYINT UNSIGNED NOT NULL DEFAULT 0,
                path VARCHAR(255) NOT NULL DEFAULT '',
                title VARCHAR(150) NOT NULL DEFAULT '',
                title_en VARCHAR(150) NULL,
                slug VARCHAR(160) NOT NULL DEFAULT '',
                slug_en VARCHAR(160) NULL,
                description TEXT NULL,
                description_en TEXT NULL,
                icon VARCHAR(50) NULL,
                color VARCHAR(9) NULL,
                type VARCHAR(20) NOT NULL DEFAULT 'discussion',
                link_url VARCHAR(500) NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'open',
                require_approval TINYINT(1) NOT NULL DEFAULT 0,
                slow_mode_seconds INT UNSIGNED NOT NULL DEFAULT 0,
                auto_close_days INT UNSIGNED NOT NULL DEFAULT 0,
                inherit_permissions TINYINT(1) NOT NULL DEFAULT 1,
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                topic_count INT UNSIGNED NOT NULL DEFAULT 0,
                post_count INT UNSIGNED NOT NULL DEFAULT 0,
                last_post_id BIGINT UNSIGNED NULL,
                last_post_at DATETIME NULL,
                last_topic_id INT UNSIGNED NULL,
                last_poster_id INT UNSIGNED NULL,
                version INT UNSIGNED NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_community_forums_slug (slug),
                UNIQUE KEY uq_community_forums_slug_en (slug_en),
                KEY idx_community_forums_tree (category_id, parent_id, sort_order),
                KEY idx_community_forums_parent (parent_id, sort_order),
                KEY idx_community_forums_path (path(191))
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Foren und Unterforen'",

            // v27: Rechte je Forum und Subjekt (guest | role | group | trust); permissions_json s. PERMISSIONS-MODERATION §3.
            'community_forum_permissions' => "CREATE TABLE IF NOT EXISTS {$p}community_forum_permissions (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                forum_id INT UNSIGNED NOT NULL DEFAULT 0,
                subject_type VARCHAR(10) NOT NULL DEFAULT 'role',
                subject_key VARCHAR(64) NOT NULL DEFAULT '',
                permissions_json LONGTEXT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_community_forum_permissions_subject (forum_id, subject_type, subject_key),
                KEY idx_community_forum_permissions_lookup (subject_type, subject_key)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Rechte-Matrix je Forum'",

            // v27: Moderatoren je Forum (Mitglied oder Gruppe), optional mit Unterforen.
            'community_forum_moderators' => "CREATE TABLE IF NOT EXISTS {$p}community_forum_moderators (
                forum_id INT UNSIGNED NOT NULL DEFAULT 0,
                subject_type VARCHAR(10) NOT NULL DEFAULT 'user',
                subject_id INT UNSIGNED NOT NULL DEFAULT 0,
                include_children TINYINT(1) NOT NULL DEFAULT 1,
                PRIMARY KEY (forum_id, subject_type, subject_id),
                KEY idx_community_forum_moderators_subject (subject_type, subject_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Forum-Moderatoren'",

            // v27: Themen. user_id NULL = gelöschtes Mitglied (anonymisiert); Auflösung der Adresse über die ID.
            'community_topics' => "CREATE TABLE IF NOT EXISTS {$p}community_topics (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                forum_id INT UNSIGNED NOT NULL DEFAULT 0,
                user_id INT UNSIGNED NULL,
                title VARCHAR(200) NOT NULL DEFAULT '',
                slug VARCHAR(210) NOT NULL DEFAULT '',
                status VARCHAR(20) NOT NULL DEFAULT 'published',
                moved_to_topic_id INT UNSIGNED NULL,
                moved_expires_at DATETIME NULL,
                is_pinned TINYINT(1) NOT NULL DEFAULT 0,
                pinned_until DATETIME NULL,
                is_announcement TINYINT(1) NOT NULL DEFAULT 0,
                is_locked TINYINT(1) NOT NULL DEFAULT 0,
                locked_until DATETIME NULL,
                slow_mode_seconds INT UNSIGNED NOT NULL DEFAULT 0,
                prefix VARCHAR(30) NULL,
                first_post_id BIGINT UNSIGNED NULL,
                solution_post_id BIGINT UNSIGNED NULL,
                solved_at DATETIME NULL,
                solved_by INT UNSIGNED NULL,
                has_poll TINYINT(1) NOT NULL DEFAULT 0,
                has_attachments TINYINT(1) NOT NULL DEFAULT 0,
                reply_count INT UNSIGNED NOT NULL DEFAULT 0,
                view_count INT UNSIGNED NOT NULL DEFAULT 0,
                reaction_count INT UNSIGNED NOT NULL DEFAULT 0,
                last_post_id BIGINT UNSIGNED NULL,
                last_post_at DATETIME NULL,
                last_poster_id INT UNSIGNED NULL,
                version INT UNSIGNED NOT NULL DEFAULT 1,
                trashed_at DATETIME NULL,
                trashed_by INT UNSIGNED NULL,
                previous_status VARCHAR(20) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_community_topics_forum_list (forum_id, status, is_pinned, last_post_at),
                KEY idx_community_topics_unanswered (forum_id, status, reply_count, created_at),
                KEY idx_community_topics_announce (is_announcement, status, last_post_at),
                KEY idx_community_topics_activity (status, last_post_at),
                KEY idx_community_topics_user (user_id, status, created_at),
                KEY idx_community_topics_moved (status, moved_expires_at),
                KEY idx_community_topics_locked (is_locked, locked_until),
                KEY idx_community_topics_pinned (is_pinned, pinned_until),
                KEY idx_community_topics_trashed (trashed_at),
                KEY idx_community_topics_unanswered_all (status, reply_count, created_at),
                KEY idx_community_topics_solved (solved_at, forum_id, status, is_pinned, last_post_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Themen'",

            // v27: Beiträge. body = Markdown-Quelle, body_html = gereinigter Cache (rendered_version); ip_hash = HMAC der gekürzten IP.
            'community_posts' => "CREATE TABLE IF NOT EXISTS {$p}community_posts (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                topic_id INT UNSIGNED NOT NULL DEFAULT 0,
                forum_id INT UNSIGNED NOT NULL DEFAULT 0,
                user_id INT UNSIGNED NULL,
                is_first_post TINYINT(1) NOT NULL DEFAULT 0,
                status VARCHAR(20) NOT NULL DEFAULT 'published',
                status_reason VARCHAR(255) NULL,
                format VARCHAR(10) NOT NULL DEFAULT 'markdown',
                body MEDIUMTEXT NULL,
                body_html MEDIUMTEXT NULL,
                rendered_version SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                quote_of_post_id BIGINT UNSIGNED NULL,
                edit_count INT UNSIGNED NOT NULL DEFAULT 0,
                edited_at DATETIME NULL,
                edited_by INT UNSIGNED NULL,
                edit_reason VARCHAR(255) NULL,
                reaction_count INT UNSIGNED NOT NULL DEFAULT 0,
                ip_hash CHAR(64) NULL,
                deleted_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_community_posts_topic (topic_id, status, id),
                KEY idx_community_posts_user (user_id, status, created_at),
                KEY idx_community_posts_queue (status, created_at),
                KEY idx_community_posts_forum_time (forum_id, status, created_at),
                KEY idx_community_posts_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Beiträge'",

            // v27: Bearbeitungsverlauf (title nur beim ersten Beitrag).
            'community_post_revisions' => "CREATE TABLE IF NOT EXISTS {$p}community_post_revisions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                title VARCHAR(200) NULL,
                body MEDIUMTEXT NULL,
                format VARCHAR(10) NOT NULL DEFAULT 'markdown',
                edited_by INT UNSIGNED NULL,
                edit_reason VARCHAR(255) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_community_post_revisions_post (post_id, created_at),
                KEY idx_community_post_revisions_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Bearbeitungsverlauf'",

            // v27: Anhänge (Datei im privaten Speicher, Bereich community). post_id NULL bis zum Absenden (verwaist: 24 h).
            'community_attachments' => "CREATE TABLE IF NOT EXISTS {$p}community_attachments (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                post_id BIGINT UNSIGNED NULL,
                user_id INT UNSIGNED NULL,
                storage_path VARCHAR(255) NOT NULL DEFAULT '',
                original_name VARCHAR(255) NOT NULL DEFAULT '',
                mime_type VARCHAR(100) NOT NULL DEFAULT '',
                extension VARCHAR(10) NOT NULL DEFAULT '',
                file_size INT UNSIGNED NOT NULL DEFAULT 0,
                sha256 CHAR(64) NOT NULL DEFAULT '',
                width SMALLINT UNSIGNED NULL,
                height SMALLINT UNSIGNED NULL,
                has_preview TINYINT(1) NOT NULL DEFAULT 0,
                download_count INT UNSIGNED NOT NULL DEFAULT 0,
                upload_token CHAR(32) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_community_attachments_post (post_id, created_at),
                KEY idx_community_attachments_user (user_id, created_at),
                KEY idx_community_attachments_token (upload_token)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Anhänge'",

            // v27: Server-Entwürfe (ein Entwurf je Ziel; target_type forum = neues Thema, topic = Antwort).
            'community_drafts' => "CREATE TABLE IF NOT EXISTS {$p}community_drafts (
                user_id INT UNSIGNED NOT NULL DEFAULT 0,
                target_type VARCHAR(10) NOT NULL DEFAULT 'topic',
                target_id INT UNSIGNED NOT NULL DEFAULT 0,
                title VARCHAR(200) NULL,
                body MEDIUMTEXT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, target_type, target_id),
                KEY idx_community_drafts_updated (updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Server-Entwürfe'",

            // v27: Reaktionen (eine je Mitglied und Beitrag).
            'community_reactions' => "CREATE TABLE IF NOT EXISTS {$p}community_reactions (
                post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                user_id INT UNSIGNED NOT NULL DEFAULT 0,
                reaction VARCHAR(20) NOT NULL DEFAULT 'like',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (post_id, user_id),
                KEY idx_community_reactions_user (user_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Reaktionen'",

            // v27: Abonnements (Thema oder Forum), notified_at = keine zweite Mail bis zum nächsten Besuch.
            'community_subscriptions' => "CREATE TABLE IF NOT EXISTS {$p}community_subscriptions (
                user_id INT UNSIGNED NOT NULL DEFAULT 0,
                target_type VARCHAR(10) NOT NULL DEFAULT 'topic',
                target_id INT UNSIGNED NOT NULL DEFAULT 0,
                mode VARCHAR(10) NOT NULL DEFAULT 'instant',
                notified_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, target_type, target_id),
                KEY idx_community_subscriptions_target (target_type, target_id, mode),
                KEY idx_community_subscriptions_mode (mode, user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Abonnements'",

            // v27: Lesestatus je Mitglied und Thema (Löschfrist über updated_at).
            'community_read_states' => "CREATE TABLE IF NOT EXISTS {$p}community_read_states (
                user_id INT UNSIGNED NOT NULL DEFAULT 0,
                topic_id INT UNSIGNED NOT NULL DEFAULT 0,
                last_read_post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, topic_id),
                KEY idx_community_read_states_topic (topic_id),
                KEY idx_community_read_states_cleanup (updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Lesestatus je Thema'",

            // v27: „Alles bis hier gelesen“ je Forum (forum_id 0 = global).
            'community_forum_read_marks' => "CREATE TABLE IF NOT EXISTS {$p}community_forum_read_marks (
                user_id INT UNSIGNED NOT NULL DEFAULT 0,
                forum_id INT UNSIGNED NOT NULL DEFAULT 0,
                marked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, forum_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Lesemarken je Forum'",

            // v27: Umfragen (ohne Oberfläche bis P2).
            'community_polls' => "CREATE TABLE IF NOT EXISTS {$p}community_polls (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                topic_id INT UNSIGNED NOT NULL DEFAULT 0,
                question VARCHAR(255) NOT NULL DEFAULT '',
                max_choices TINYINT UNSIGNED NOT NULL DEFAULT 1,
                results_visibility VARCHAR(10) NOT NULL DEFAULT 'after_vote',
                allow_change TINYINT(1) NOT NULL DEFAULT 1,
                is_public_voters TINYINT(1) NOT NULL DEFAULT 0,
                ends_at DATETIME NULL,
                voter_count INT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_community_polls_topic (topic_id),
                KEY idx_community_polls_ends (ends_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Umfragen'",

            'community_poll_options' => "CREATE TABLE IF NOT EXISTS {$p}community_poll_options (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                poll_id INT UNSIGNED NOT NULL DEFAULT 0,
                label VARCHAR(200) NOT NULL DEFAULT '',
                vote_count INT UNSIGNED NOT NULL DEFAULT 0,
                sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
                KEY idx_community_poll_options_poll (poll_id, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Antwortoptionen'",

            'community_poll_votes' => "CREATE TABLE IF NOT EXISTS {$p}community_poll_votes (
                poll_id INT UNSIGNED NOT NULL DEFAULT 0,
                option_id INT UNSIGNED NOT NULL DEFAULT 0,
                user_id INT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (poll_id, user_id, option_id),
                KEY idx_community_poll_votes_option (option_id),
                KEY idx_community_poll_votes_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Stimmen'",

            // v27: Ignorieren-Liste (P2).
            'community_ignores' => "CREATE TABLE IF NOT EXISTS {$p}community_ignores (
                user_id INT UNSIGNED NOT NULL DEFAULT 0,
                ignored_user_id INT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, ignored_user_id),
                KEY idx_community_ignores_ignored (ignored_user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: ignorierte Mitglieder'",

            // v27: Zähler, Vertrauensstufe, Rang und Signatur je Mitglied.
            'community_user_stats' => "CREATE TABLE IF NOT EXISTS {$p}community_user_stats (
                user_id INT UNSIGNED NOT NULL DEFAULT 0 PRIMARY KEY,
                topic_count INT UNSIGNED NOT NULL DEFAULT 0,
                post_count INT UNSIGNED NOT NULL DEFAULT 0,
                reactions_received INT UNSIGNED NOT NULL DEFAULT 0,
                reactions_given INT UNSIGNED NOT NULL DEFAULT 0,
                solutions_count INT UNSIGNED NOT NULL DEFAULT 0,
                reputation INT NOT NULL DEFAULT 0,
                trust_level TINYINT UNSIGNED NOT NULL DEFAULT 0,
                trust_level_locked TINYINT(1) NOT NULL DEFAULT 0,
                topics_read INT UNSIGNED NOT NULL DEFAULT 0,
                days_visited INT UNSIGNED NOT NULL DEFAULT 0,
                rank_id INT UNSIGNED NULL,
                custom_title VARCHAR(100) NULL,
                signature TEXT NULL,
                signature_html TEXT NULL,
                settings_json LONGTEXT NULL,
                last_post_at DATETIME NULL,
                last_seen_at DATETIME NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_community_user_stats_posts (post_count),
                KEY idx_community_user_stats_reputation (reputation),
                KEY idx_community_user_stats_trust (trust_level, trust_level_locked)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Zähler und Vertrauensstufe je Mitglied'",

            // v27: Ränge (min_posts NULL = nur manuell).
            'community_ranks' => "CREATE TABLE IF NOT EXISTS {$p}community_ranks (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(80) NOT NULL DEFAULT '',
                title_en VARCHAR(80) NULL,
                min_posts INT UNSIGNED NULL,
                color VARCHAR(9) NULL,
                icon VARCHAR(50) NULL,
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                KEY idx_community_ranks_min_posts (min_posts),
                KEY idx_community_ranks_sort (sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Ränge'",

            // v27: Abzeichen (rule_json NULL = manuell; Oberfläche ab P3).
            'community_badges' => "CREATE TABLE IF NOT EXISTS {$p}community_badges (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                slug VARCHAR(60) NOT NULL DEFAULT '',
                title VARCHAR(80) NOT NULL DEFAULT '',
                title_en VARCHAR(80) NULL,
                description VARCHAR(255) NULL,
                description_en VARCHAR(255) NULL,
                icon VARCHAR(50) NULL,
                tier VARCHAR(10) NOT NULL DEFAULT 'bronze',
                rule_json LONGTEXT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                UNIQUE KEY uq_community_badges_slug (slug)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Abzeichen'",

            'community_user_badges' => "CREATE TABLE IF NOT EXISTS {$p}community_user_badges (
                user_id INT UNSIGNED NOT NULL DEFAULT 0,
                badge_id INT UNSIGNED NOT NULL DEFAULT 0,
                granted_by INT UNSIGNED NULL,
                reason VARCHAR(255) NULL,
                granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, badge_id),
                KEY idx_community_user_badges_badge (badge_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: vergebene Abzeichen'",

            // v27: Meldungen (target_type post | topic | user); forum_id für die Rechte der Forum-Moderatoren.
            'community_reports' => "CREATE TABLE IF NOT EXISTS {$p}community_reports (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                target_type VARCHAR(10) NOT NULL DEFAULT 'post',
                target_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                forum_id INT UNSIGNED NULL,
                reporter_id INT UNSIGNED NULL,
                reason VARCHAR(20) NOT NULL DEFAULT 'other',
                message TEXT NULL,
                status VARCHAR(12) NOT NULL DEFAULT 'open',
                resolution_note TEXT NULL,
                notify_reporter TINYINT(1) NOT NULL DEFAULT 1,
                handled_by INT UNSIGNED NULL,
                handled_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_community_reports_open (status, created_at),
                KEY idx_community_reports_handled (status, handled_at),
                KEY idx_community_reports_target (target_type, target_id, status),
                KEY idx_community_reports_forum (forum_id, status, created_at),
                KEY idx_community_reports_reporter (reporter_id, target_type, target_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Meldungen'",

            // v27: Verwarnungen mit Punkten und Ablauf (Oberfläche ab P2).
            'community_warnings' => "CREATE TABLE IF NOT EXISTS {$p}community_warnings (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL DEFAULT 0,
                issued_by INT UNSIGNED NULL,
                post_id BIGINT UNSIGNED NULL,
                reason VARCHAR(255) NOT NULL DEFAULT '',
                points TINYINT UNSIGNED NOT NULL DEFAULT 1,
                expires_at DATETIME NULL,
                revoked_at DATETIME NULL,
                revoked_by INT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_community_warnings_user (user_id, expires_at),
                KEY idx_community_warnings_expires (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Verwarnungen'",

            // v27: Community-Sperren (scope write = nur lesen, full = kein Zugriff); Ablauf wirkt ohne Cron.
            'community_bans' => "CREATE TABLE IF NOT EXISTS {$p}community_bans (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL DEFAULT 0,
                scope VARCHAR(10) NOT NULL DEFAULT 'write',
                reason VARCHAR(255) NOT NULL DEFAULT '',
                internal_note TEXT NULL,
                issued_by INT UNSIGNED NULL,
                starts_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                ends_at DATETIME NULL,
                lifted_at DATETIME NULL,
                lifted_by INT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_community_bans_user (user_id, lifted_at, ends_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Sperren'",

            // v27: Moderationsprotokoll (ohne IP-Adressen; Löschfrist 365 Tage).
            'community_moderation_log' => "CREATE TABLE IF NOT EXISTS {$p}community_moderation_log (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                actor_id INT UNSIGNED NULL,
                action VARCHAR(40) NOT NULL DEFAULT '',
                target_type VARCHAR(10) NOT NULL DEFAULT '',
                target_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                forum_id INT UNSIGNED NULL,
                reason VARCHAR(255) NULL,
                details_json LONGTEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_community_moderation_log_time (created_at),
                KEY idx_community_moderation_log_target (target_type, target_id, created_at),
                KEY idx_community_moderation_log_actor (actor_id, created_at),
                KEY idx_community_moderation_log_forum (forum_id, created_at),
                KEY idx_community_moderation_log_action (action, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Moderationsprotokoll'",

            // v27: Tagesverdichtung der Statistik (forum_id 0 = gesamt); ohne personenbezogene Rohdaten.
            'community_stats_daily' => "CREATE TABLE IF NOT EXISTS {$p}community_stats_daily (
                day DATE NOT NULL DEFAULT '1970-01-01',
                forum_id INT UNSIGNED NOT NULL DEFAULT 0,
                topics INT UNSIGNED NOT NULL DEFAULT 0,
                posts INT UNSIGNED NOT NULL DEFAULT 0,
                active_members INT UNSIGNED NOT NULL DEFAULT 0,
                new_members INT UNSIGNED NOT NULL DEFAULT 0,
                solved INT UNSIGNED NOT NULL DEFAULT 0,
                median_first_reply_minutes INT UNSIGNED NULL,
                PRIMARY KEY (day, forum_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Statistik je Tag'",

            // v27: Weiterleitungen nach Zusammenführen/Umbenennen (source_type topic | forum). Ohne Plugin-Adressen (E6).
            'community_redirects' => "CREATE TABLE IF NOT EXISTS {$p}community_redirects (
                source_type VARCHAR(10) NOT NULL DEFAULT 'topic',
                source_key VARCHAR(160) NOT NULL DEFAULT '',
                target_type VARCHAR(10) NOT NULL DEFAULT 'topic',
                target_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (source_type, source_key),
                KEY idx_community_redirects_target (target_type, target_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: Weiterleitungen'",

            // v27 (PR #2b): offene Zustellaufträge der Benachrichtigungen; erledigte Aufträge werden gelöscht. Lease mit Token
            // (lease_token, locked_until), Cursor je Phase (phase, cursor_user_id). Index auf kind für die Stufen der Zustellung.
            'community_notify_queue' => "CREATE TABLE IF NOT EXISTS {$p}community_notify_queue (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                kind VARCHAR(12) NOT NULL DEFAULT '' COMMENT 'reply|new_topic|reaction|solution|moderation|report',
                topic_id INT UNSIGNED NOT NULL DEFAULT 0,
                post_id BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'bei report die Meldungs-ID',
                actor_id INT UNSIGNED NOT NULL DEFAULT 0,
                detail VARCHAR(20) NULL COMMENT 'Reaktion, approved|rejected|hidden|moved bzw. Meldestatus',
                phase TINYINT UNSIGNED NOT NULL DEFAULT 0,
                cursor_user_id INT UNSIGNED NOT NULL DEFAULT 0,
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                steps INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'steigt bei jedem Schreibzugriff (rowCount verlässlich)',
                lease_token CHAR(32) NULL,
                locked_until DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_community_notify_queue_kind (kind)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Community: offene Zustellaufträge (Benachrichtigungen)'",

            // ── v28 (Release 4.3.0): Alarme (DOC_PLAN/v4/4.3-DATA-MODEL.md) ──────────────────────────────────────────────
            // Eine Zeile je Schlüssel (`cron.failed:daily`), Zeiten in UTC. context_json ist redigiert, acknowledged_by eine
            // Konto-ID ohne Fremdschlüssel (UserDataEraser setzt sie beim Löschen des Kontos auf NULL). Keine Historie: einzelne
            // Vorkommen stehen im Audit-Log (alerts.raised) und im Log-Kanal alerts.
            'alert_state' => "CREATE TABLE IF NOT EXISTS {$p}alert_state (
                alert_key VARCHAR(120) NOT NULL,
                source VARCHAR(40) NOT NULL DEFAULT 'system',
                severity VARCHAR(10) NOT NULL DEFAULT 'warning',
                title VARCHAR(150) NOT NULL DEFAULT '',
                message TEXT NULL,
                context_json LONGTEXT NULL,
                first_raised_at DATETIME NOT NULL,
                last_raised_at DATETIME NOT NULL,
                last_sent_at DATETIME NULL,
                last_channels VARCHAR(60) NULL,
                occurrences INT UNSIGNED NOT NULL DEFAULT 1,
                suppressed_count INT UNSIGNED NOT NULL DEFAULT 0,
                acknowledged_at DATETIME NULL,
                acknowledged_by INT UNSIGNED NULL,
                resolved_at DATETIME NULL,
                PRIMARY KEY (alert_key),
                INDEX idx_open (resolved_at, severity, last_raised_at),
                INDEX idx_source (source, last_raised_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Alarme: Zustand je Schlüssel'",

            // ── v29 (Release 4.3.6): bisher nur zur Laufzeit angelegte Tabellen (RACE-06, REFS-25) ─────────────────────────────
            // Gleiche Spalten und Indizes wie bis 4.3.5 in AntispamModule bzw. MonitoringTrendService (beide nutzen jetzt diese
            // Definition), damit bestehende Tabellen unverändert passen.
            'spam_blacklist' => "CREATE TABLE IF NOT EXISTS {$p}spam_blacklist (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                type VARCHAR(20) NOT NULL DEFAULT 'word',
                value VARCHAR(255) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_type (type),
                UNIQUE KEY uniq_type_value (type, value)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Antispam: Sperrliste (Wort, E-Mail, IP)'",

            'monitoring_trends' => "CREATE TABLE IF NOT EXISTS {$p}monitoring_trends (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                captured_hour DATETIME NOT NULL,
                captured_at DATETIME NOT NULL,
                response_time_ms INT UNSIGNED DEFAULT NULL,
                response_status_code SMALLINT UNSIGNED DEFAULT NULL,
                response_has_error TINYINT(1) NOT NULL DEFAULT 0,
                disk_used_percent DECIMAL(5,2) DEFAULT NULL,
                disk_free_bytes BIGINT UNSIGNED DEFAULT NULL,
                disk_total_bytes BIGINT UNSIGNED DEFAULT NULL,
                cron_last_run_at DATETIME DEFAULT NULL,
                cron_lag_minutes INT UNSIGNED DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_captured_hour (captured_hour),
                INDEX idx_captured_at (captured_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Monitoring: stündliche Trend-Snapshots'",

            // ── v30 (Release 4.4.0, V44-01): Definitionen der eigenen Felder ─────
            'custom_field_groups' => "CREATE TABLE IF NOT EXISTS {$p}custom_field_groups (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(150) NOT NULL,
                slug VARCHAR(100) NOT NULL,
                target_types_json TEXT DEFAULT NULL,
                settings_json TEXT DEFAULT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_slug (slug)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Eigene Felder: Feldgruppen'",

            'custom_fields' => "CREATE TABLE IF NOT EXISTS {$p}custom_fields (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                group_id INT UNSIGNED NOT NULL,
                name VARCHAR(150) NOT NULL,
                field_key VARCHAR(60) NOT NULL,
                type VARCHAR(30) NOT NULL,
                help_text VARCHAR(255) DEFAULT NULL,
                rules_json TEXT DEFAULT NULL,
                options_json TEXT DEFAULT NULL,
                settings_json TEXT DEFAULT NULL,
                parent_id INT UNSIGNED DEFAULT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                is_public TINYINT(1) NOT NULL DEFAULT 1,
                is_searchable TINYINT(1) NOT NULL DEFAULT 0,
                is_exportable TINYINT(1) NOT NULL DEFAULT 1,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_field_key (field_key),
                INDEX idx_group_sort (group_id, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Eigene Felder: Felddefinitionen'",

            // ── v30 (Release 4.4.0, V44-01): eigene Inhaltstypen, eine Eintragstabelle für alle Typen (D44-02) ─────
            'content_types' => "CREATE TABLE IF NOT EXISTS {$p}content_types (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                slug VARCHAR(40) NOT NULL,
                label VARCHAR(150) NOT NULL,
                settings_json TEXT DEFAULT NULL,
                route_prefix VARCHAR(100) NOT NULL,
                field_schema_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_slug (slug),
                UNIQUE KEY uniq_route_prefix (route_prefix)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Eigene Inhaltstypen: Definitionen'",

            'content_entries' => "CREATE TABLE IF NOT EXISTS {$p}content_entries (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                content_type_id INT UNSIGNED NOT NULL,
                title VARCHAR(255) NOT NULL DEFAULT '',
                title_en VARCHAR(255) DEFAULT NULL,
                slug VARCHAR(190) NOT NULL,
                slug_en VARCHAR(190) DEFAULT NULL,
                content LONGTEXT DEFAULT NULL,
                content_en LONGTEXT DEFAULT NULL,
                excerpt TEXT DEFAULT NULL,
                excerpt_en TEXT DEFAULT NULL,
                featured_image VARCHAR(500) DEFAULT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'draft',
                author_id INT UNSIGNED DEFAULT NULL,
                custom_fields_json LONGTEXT DEFAULT NULL,
                published_at DATETIME DEFAULT NULL,
                previous_status VARCHAR(20) DEFAULT NULL,
                trash_slug VARCHAR(190) DEFAULT NULL,
                trash_slug_en VARCHAR(190) DEFAULT NULL,
                trashed_at DATETIME DEFAULT NULL,
                trashed_by INT UNSIGNED DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                access_rule_id INT UNSIGNED NULL,
                access_after_days SMALLINT UNSIGNED NULL,
                access_for_days SMALLINT UNSIGNED NULL,
                UNIQUE KEY uniq_type_slug (content_type_id, slug),
                UNIQUE KEY uniq_type_slug_en (content_type_id, slug_en),
                KEY idx_type_status_published (content_type_id, status, published_at),
                KEY idx_type_updated (content_type_id, updated_at),
                KEY idx_status_trashed (status, trashed_at),
                KEY idx_author (author_id),
                KEY idx_content_entries_access_rule (access_rule_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Eigene Inhaltstypen: Einträge aller Typen'",

            'content_entry_revisions' => "CREATE TABLE IF NOT EXISTS {$p}content_entry_revisions (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                entry_id INT UNSIGNED NOT NULL,
                revision_type VARCHAR(20) NOT NULL DEFAULT 'manual',
                fingerprint CHAR(40) DEFAULT NULL,
                title VARCHAR(255) NOT NULL DEFAULT '',
                title_en VARCHAR(255) DEFAULT NULL,
                slug VARCHAR(190) DEFAULT NULL,
                slug_en VARCHAR(190) DEFAULT NULL,
                content LONGTEXT DEFAULT NULL,
                content_en LONGTEXT DEFAULT NULL,
                excerpt TEXT DEFAULT NULL,
                excerpt_en TEXT DEFAULT NULL,
                featured_image VARCHAR(500) DEFAULT NULL,
                status VARCHAR(20) DEFAULT NULL,
                custom_fields_json LONGTEXT DEFAULT NULL,
                created_by INT UNSIGNED DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                source VARCHAR(20) DEFAULT NULL,
                KEY idx_entry (entry_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Eigene Inhaltstypen: Revisionen der Einträge'",

            // ── v30 (Release 4.4.0, V44-02): Sprachfassungen. `site_id` ist für mehrere Websites vorgesehen (D44-20), `scope_id`
            // trennt die Adressen der Einträge je Inhaltstyp. Deutsch und Englisch sind Spiegel der Inhaltsspalten (D44-05).
            'content_translations' => "CREATE TABLE IF NOT EXISTS {$p}content_translations (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                site_id INT UNSIGNED NOT NULL DEFAULT 1,
                entity_type VARCHAR(30) NOT NULL,
                entity_id INT UNSIGNED NOT NULL,
                scope_id INT UNSIGNED NOT NULL DEFAULT 0,
                locale VARCHAR(10) NOT NULL,
                slug VARCHAR(200) DEFAULT NULL,
                title VARCHAR(255) NOT NULL DEFAULT '',
                content_json LONGTEXT DEFAULT NULL,
                excerpt TEXT DEFAULT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'draft',
                meta_json TEXT DEFAULT NULL,
                source_locale VARCHAR(10) DEFAULT NULL,
                source_version CHAR(40) DEFAULT NULL,
                method VARCHAR(20) NOT NULL DEFAULT 'edit',
                updated_by INT UNSIGNED DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                published_at DATETIME DEFAULT NULL,
                UNIQUE KEY uniq_entity_locale (site_id, entity_type, entity_id, locale),
                UNIQUE KEY uniq_locale_slug (site_id, entity_type, scope_id, locale, slug),
                KEY idx_locale_status (locale, status, entity_type)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Sprachfassungen der Inhalte'",

            'content_translation_revisions' => "CREATE TABLE IF NOT EXISTS {$p}content_translation_revisions (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                entity_type VARCHAR(30) NOT NULL,
                entity_id INT UNSIGNED NOT NULL,
                locale VARCHAR(10) NOT NULL,
                snapshot_json LONGTEXT NOT NULL,
                created_by INT UNSIGNED DEFAULT NULL,
                created_at DATETIME NOT NULL,
                source VARCHAR(20) DEFAULT NULL,
                KEY idx_entity_locale (entity_type, entity_id, locale, id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Sprachfassungen: frühere Versionen'",

            // ── v30 (Release 4.4.0, V44-15): Links der Inhalte. Ein Ziel wird einmal geprüft, auch wenn es oft verlinkt ist.
            'link_targets' => "CREATE TABLE IF NOT EXISTS {$p}link_targets (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                url_hash CHAR(40) NOT NULL,
                kind VARCHAR(10) NOT NULL,
                url TEXT NOT NULL,
                host VARCHAR(255) NOT NULL DEFAULT '',
                status VARCHAR(20) NOT NULL DEFAULT 'new',
                http_status SMALLINT UNSIGNED DEFAULT NULL,
                reason VARCHAR(190) DEFAULT NULL,
                final_url TEXT DEFAULT NULL,
                fail_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                first_failed_at DATETIME DEFAULT NULL,
                checked_at DATETIME DEFAULT NULL,
                next_check_at DATETIME DEFAULT NULL,
                ignored_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                UNIQUE KEY uniq_url_hash (url_hash),
                KEY idx_kind_due (kind, next_check_at),
                KEY idx_status (status, ignored_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Broken Link Checker: Linkziele und Prüfstand'",

            'link_usages' => "CREATE TABLE IF NOT EXISTS {$p}link_usages (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                target_id INT UNSIGNED NOT NULL,
                source_type VARCHAR(30) NOT NULL,
                source_id INT UNSIGNED NOT NULL,
                locale VARCHAR(10) NOT NULL DEFAULT '',
                source_title VARCHAR(255) NOT NULL DEFAULT '',
                source_status VARCHAR(20) NOT NULL DEFAULT '',
                edit_url VARCHAR(255) NOT NULL DEFAULT '',
                link_text VARCHAR(190) NOT NULL DEFAULT '',
                occurrences SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                seen_at DATETIME NOT NULL,
                UNIQUE KEY uniq_usage (target_id, source_type, source_id, locale),
                KEY idx_source (source_type, source_id),
                KEY idx_seen (seen_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Broken Link Checker: Fundstellen der Links'",

            // ── v30 (Release 4.4.0, V50-07): Wer bearbeitet gerade, wer hat zuletzt gespeichert. Unix-Zeiten, weil nur Abstände zählen
            // (kein Sprung bei der Zeitumstellung); user_id 0 = frei.
            'content_edit_locks' => "CREATE TABLE IF NOT EXISTS {$p}content_edit_locks (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                content_type VARCHAR(30) NOT NULL,
                content_id BIGINT UNSIGNED NOT NULL,
                user_id INT UNSIGNED NOT NULL DEFAULT 0,
                locked_at INT UNSIGNED NOT NULL DEFAULT 0,
                heartbeat_at INT UNSIGNED NOT NULL DEFAULT 0,
                saved_by INT UNSIGNED NOT NULL DEFAULT 0,
                saved_at INT UNSIGNED NOT NULL DEFAULT 0,
                saved_version VARCHAR(60) NOT NULL DEFAULT '',
                saved_session CHAR(32) NOT NULL DEFAULT '',
                UNIQUE KEY uniq_content (content_type, content_id),
                KEY idx_heartbeat (heartbeat_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Bearbeitungssperren für Beiträge und Seiten'",

            // ── v30 (Release 4.4.0, V44-04): Integrationen der verwalteten API. Das Geheimnis steht nur als Hash hier, Zeiten als
            // Unix-Zeit (0 = nie).
            'api_clients' => "CREATE TABLE IF NOT EXISTS {$p}api_clients (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                client_id CHAR(20) NOT NULL,
                name VARCHAR(100) NOT NULL,
                description VARCHAR(500) NOT NULL DEFAULT '',
                kind VARCHAR(10) NOT NULL DEFAULT 'client',
                secret_hash VARCHAR(255) NOT NULL,
                secret_version INT UNSIGNED NOT NULL DEFAULT 1,
                scopes_json TEXT NOT NULL,
                types_json TEXT NOT NULL,
                locales_json TEXT NOT NULL,
                allowed_ips_json TEXT NOT NULL,
                rate_limit SMALLINT UNSIGNED NOT NULL DEFAULT 60,
                window_start INT UNSIGNED NOT NULL DEFAULT 0,
                window_count INT UNSIGNED NOT NULL DEFAULT 0,
                status VARCHAR(10) NOT NULL DEFAULT 'active',
                expires_at INT UNSIGNED NOT NULL DEFAULT 0,
                last_used_at INT UNSIGNED NOT NULL DEFAULT 0,
                last_failed_at INT UNSIGNED NOT NULL DEFAULT 0,
                last_failure VARCHAR(30) NOT NULL DEFAULT '',
                created_by INT UNSIGNED NOT NULL DEFAULT 0,
                created_at INT UNSIGNED NOT NULL DEFAULT 0,
                updated_at INT UNSIGNED NOT NULL DEFAULT 0,
                rotated_at INT UNSIGNED NOT NULL DEFAULT 0,
                revoked_at INT UNSIGNED NOT NULL DEFAULT 0,
                UNIQUE KEY uniq_client_id (client_id),
                KEY idx_created_by (created_by)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Integrationen der verwalteten API'",

            'api_client_usage' => "CREATE TABLE IF NOT EXISTS {$p}api_client_usage (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                api_client_id INT UNSIGNED NOT NULL,
                day DATE NOT NULL,
                request_count INT UNSIGNED NOT NULL DEFAULT 0,
                rejected_count INT UNSIGNED NOT NULL DEFAULT 0,
                UNIQUE KEY uniq_client_day (api_client_id, day),
                KEY idx_day (day)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Anfragen je Integration und Tag, ohne IP-Adressen'",

            // ── v31 (Release 4.5.0): Arbeitsfassungen (Services\Content\Drafts). `locale` leer = Deutsch, Englisch und gemeinsame
            // Angaben, sonst eine Fassung aus content_translations; `format` unterscheidet spätere Editoren. Zeiten in Ortszeit.
            'content_drafts' => "CREATE TABLE IF NOT EXISTS {$p}content_drafts (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                site_id INT UNSIGNED NOT NULL DEFAULT 1,
                entity_type VARCHAR(40) NOT NULL,
                entity_id INT UNSIGNED NOT NULL,
                locale VARCHAR(10) NOT NULL DEFAULT '',
                format SMALLINT NOT NULL DEFAULT 1,
                title VARCHAR(255) NOT NULL DEFAULT '',
                fields_json LONGTEXT NOT NULL,
                base_json LONGTEXT NOT NULL,
                base_version VARCHAR(190) NOT NULL DEFAULT '',
                version VARCHAR(190) NOT NULL DEFAULT '',
                status VARCHAR(20) NOT NULL DEFAULT 'draft',
                source VARCHAR(20) NOT NULL DEFAULT 'human',
                editors_json TEXT NOT NULL,
                created_by INT UNSIGNED DEFAULT NULL,
                updated_by INT UNSIGNED DEFAULT NULL,
                submitted_by INT UNSIGNED DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                submitted_at DATETIME DEFAULT NULL,
                UNIQUE KEY uq_content_draft (site_id, entity_type, entity_id, locale),
                KEY idx_content_draft_status (status, submitted_at),
                KEY idx_content_draft_updated (updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Arbeitsfassungen neben der veröffentlichten Fassung'",

            // ── v32 (Release 4.5.1): Notizen und Aufgaben, Freigabestufen, Release-Pakete. `content_type` ist der Typ aus ContentWorkflow (bei
            // eigenen Einträgen der Schlüssel des Inhaltstyps), `locale` leer = Deutsch, Englisch und gemeinsame Angaben; nur Notizen nennen
            // die Sprache immer. Zeiten in Ortszeit. Konten ohne Fremdschlüssel: Services\UserDataEraser leert sie.
            'content_notes' => "CREATE TABLE IF NOT EXISTS {$p}content_notes (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                site_id INT UNSIGNED NOT NULL DEFAULT 1,
                content_type VARCHAR(40) NOT NULL,
                content_id INT UNSIGNED NOT NULL,
                locale VARCHAR(10) NOT NULL DEFAULT '',
                parent_id INT UNSIGNED DEFAULT NULL,
                block_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                block_type VARCHAR(40) DEFAULT NULL,
                block_hash CHAR(32) DEFAULT NULL,
                excerpt VARCHAR(300) NOT NULL DEFAULT '',
                body TEXT NOT NULL,
                author_id INT UNSIGNED DEFAULT NULL,
                assignee_id INT UNSIGNED DEFAULT NULL,
                due_on DATE DEFAULT NULL,
                notify TINYINT(1) NOT NULL DEFAULT 0,
                notified_at DATETIME DEFAULT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'open',
                resolved_by INT UNSIGNED DEFAULT NULL,
                resolved_at DATETIME DEFAULT NULL,
                reminded_at DATETIME DEFAULT NULL,
                edited_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                KEY idx_content_note_content (content_type, content_id, locale),
                KEY idx_content_note_parent (parent_id),
                KEY idx_content_note_assignee (assignee_id, status, due_on),
                KEY idx_content_note_author (author_id),
                KEY idx_content_note_due (status, due_on)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Interne Notizen und Aufgaben an Inhalten'",

            'content_note_mentions' => "CREATE TABLE IF NOT EXISTS {$p}content_note_mentions (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                note_id INT UNSIGNED NOT NULL,
                user_id INT UNSIGNED NOT NULL,
                UNIQUE KEY uq_content_note_mention (note_id, user_id),
                KEY idx_content_note_mention_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='In Notizen erwähnte Konten'",

            'content_approval_stages' => "CREATE TABLE IF NOT EXISTS {$p}content_approval_stages (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                site_id INT UNSIGNED NOT NULL DEFAULT 1,
                content_type VARCHAR(40) NOT NULL,
                position SMALLINT UNSIGNED NOT NULL,
                name VARCHAR(80) NOT NULL,
                roles_json TEXT NOT NULL,
                min_approvals SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY uq_content_approval_stage (site_id, content_type, position)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Freigabestufen je Inhaltstyp'",

            // `open_key` (Services\Content\CollaborationData::openKey()) steht nur, solange der Durchlauf bzw. das Paket offen ist, und sichert
            // über den eindeutigen Schlüssel „höchstens ein offenes“. `stages_json` hält die Stufen, mit denen der Durchlauf begonnen hat.
            'content_approval_runs' => "CREATE TABLE IF NOT EXISTS {$p}content_approval_runs (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                site_id INT UNSIGNED NOT NULL DEFAULT 1,
                content_type VARCHAR(40) NOT NULL,
                content_id INT UNSIGNED NOT NULL,
                locale VARCHAR(10) NOT NULL DEFAULT '',
                version CHAR(32) NOT NULL DEFAULT '',
                stages_json TEXT NOT NULL,
                editors_json TEXT NOT NULL,
                current_position SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                stage_since DATETIME NOT NULL,
                reminded_at DATETIME DEFAULT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                is_emergency TINYINT(1) NOT NULL DEFAULT 0,
                author_id INT UNSIGNED DEFAULT NULL,
                submitted_by INT UNSIGNED DEFAULT NULL,
                submitted_at DATETIME NOT NULL,
                finished_at DATETIME DEFAULT NULL,
                open_key CHAR(64) DEFAULT NULL,
                UNIQUE KEY uq_content_approval_run_open (open_key),
                KEY idx_content_approval_run_content (content_type, content_id, locale),
                KEY idx_content_approval_run_stage (status, stage_since),
                KEY idx_content_approval_run_submitter (submitted_by, submitted_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Durchläufe der mehrstufigen Freigabe'",

            // `approval_key` ist die Nummer des Kontos und nur bei `approved` gesetzt: je Durchlauf höchstens eine Freigabe je Person.
            'content_approvals' => "CREATE TABLE IF NOT EXISTS {$p}content_approvals (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                run_id INT UNSIGNED NOT NULL,
                position SMALLINT UNSIGNED NOT NULL,
                stage_name VARCHAR(80) NOT NULL DEFAULT '',
                user_id INT UNSIGNED DEFAULT NULL,
                approval_key INT UNSIGNED DEFAULT NULL,
                decision VARCHAR(20) NOT NULL,
                comment TEXT DEFAULT NULL,
                created_at DATETIME NOT NULL,
                UNIQUE KEY uq_content_approval (run_id, approval_key),
                KEY idx_content_approval_user (user_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Entscheidungen je Durchlauf und Stufe'",

            // `result_json` enthält Nummern von Inhalten und Codes, weder Texte noch Konten.
            'content_releases' => "CREATE TABLE IF NOT EXISTS {$p}content_releases (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                site_id INT UNSIGNED NOT NULL DEFAULT 1,
                title VARCHAR(160) NOT NULL,
                description TEXT DEFAULT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'draft',
                scheduled_at DATETIME DEFAULT NULL,
                scheduled_by INT UNSIGNED DEFAULT NULL,
                published_at DATETIME DEFAULT NULL,
                published_by INT UNSIGNED DEFAULT NULL,
                reverted_at DATETIME DEFAULT NULL,
                reverted_by INT UNSIGNED DEFAULT NULL,
                attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                announce_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                last_error VARCHAR(500) NOT NULL DEFAULT '',
                result_json TEXT DEFAULT NULL,
                created_by INT UNSIGNED DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                KEY idx_content_release_due (status, scheduled_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Release-Pakete'",

            // `before_json`: Stand vor der Veröffentlichung für die Rücknahme, ohne Autor und andere Konten; die Aufbewahrungsregel
            // `content.release_undo` leert das Feld nach 30 Tagen.
            'content_release_items' => "CREATE TABLE IF NOT EXISTS {$p}content_release_items (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                release_id INT UNSIGNED NOT NULL,
                content_type VARCHAR(40) NOT NULL,
                content_id INT UNSIGNED NOT NULL,
                locale VARCHAR(10) NOT NULL DEFAULT '',
                action VARCHAR(20) NOT NULL DEFAULT 'publish',
                sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                planned_version VARCHAR(190) NOT NULL DEFAULT '',
                before_json LONGTEXT DEFAULT NULL,
                after_version VARCHAR(190) NOT NULL DEFAULT '',
                announced_at DATETIME DEFAULT NULL,
                open_key CHAR(64) DEFAULT NULL,
                UNIQUE KEY uq_content_release_item_open (open_key),
                UNIQUE KEY uq_content_release_item (release_id, content_type, content_id, locale),
                KEY idx_content_release_item_content (content_type, content_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Inhalte eines Release-Pakets'",

            // ── v33 (Release 4.5.2): öffentliche Upload-Seite (Services\PublicUpload). `token_hash` ist der SHA-256 des Einladungslinks; der
            // Link selbst steht nirgends. `limits_json` enthält eigene Grenzen der Einladung, leer = Grenzen der Einstellungen.
            'upload_invitations' => "CREATE TABLE IF NOT EXISTS {$p}upload_invitations (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                site_id INT UNSIGNED NOT NULL DEFAULT 1,
                label VARCHAR(120) NOT NULL DEFAULT '',
                token_hash CHAR(64) NOT NULL,
                email VARCHAR(190) DEFAULT NULL,
                max_submissions INT UNSIGNED NOT NULL DEFAULT 1,
                used_submissions INT UNSIGNED NOT NULL DEFAULT 0,
                limits_json TEXT DEFAULT NULL,
                expires_at DATETIME NOT NULL,
                revoked_at DATETIME DEFAULT NULL,
                created_by INT UNSIGNED DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY uq_upload_invitation_token (token_hash),
                KEY idx_upload_invitation_expires (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Einladungen der Upload-Seite'",

            // `reference` ist die Vorgangsnummer und zugleich der Ordner unter private/public-uploads (klein geschrieben).
            'upload_submissions' => "CREATE TABLE IF NOT EXISTS {$p}upload_submissions (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                site_id INT UNSIGNED NOT NULL DEFAULT 1,
                reference CHAR(12) NOT NULL,
                access_mode VARCHAR(20) NOT NULL,
                invitation_id INT UNSIGNED DEFAULT NULL,
                user_id INT UNSIGNED DEFAULT NULL,
                sender_name VARCHAR(190) DEFAULT NULL,
                sender_email VARCHAR(190) DEFAULT NULL,
                message TEXT DEFAULT NULL,
                consent_text_hash CHAR(64) DEFAULT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'new',
                handled_by INT UNSIGNED DEFAULT NULL,
                handled_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY uq_upload_submission_reference (reference),
                KEY idx_upload_submission_status (status, created_at),
                KEY idx_upload_submission_invitation (invitation_id),
                KEY idx_upload_submission_user (user_id),
                KEY idx_upload_submission_email (sender_email)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Einsendungen der Upload-Seite'",

            // `stored_name` ist zufällig und ohne Endung; der ursprüngliche Name steht nur hier.
            'upload_files' => "CREATE TABLE IF NOT EXISTS {$p}upload_files (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                submission_id INT UNSIGNED NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                stored_name VARCHAR(64) NOT NULL,
                extension VARCHAR(20) NOT NULL DEFAULT '',
                mime VARCHAR(127) NOT NULL DEFAULT '',
                size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
                sha256 CHAR(64) NOT NULL DEFAULT '',
                scan_result VARCHAR(20) NOT NULL DEFAULT 'unchecked',
                target_type VARCHAR(20) DEFAULT NULL,
                target_ref VARCHAR(500) DEFAULT NULL,
                KEY idx_upload_file_submission (submission_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Dateien einer Einsendung'",

            // ── v34 (Release 4.5.3): Bilder der Downloads und Verbindungen zu GitHub (Services\Downloads). Die Fremdschlüssel haben keinen
            // Namen, damit zwei Installationen mit eigenem Präfix in eine Datenbank passen. `path` steht wie `cover_media` als `/uploads/…`.
            'downloads_images' => "CREATE TABLE IF NOT EXISTS {$p}downloads_images (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                download_id INT UNSIGNED NOT NULL,
                path VARCHAR(500) NOT NULL,
                width INT UNSIGNED NOT NULL DEFAULT 0,
                height INT UNSIGNED NOT NULL DEFAULT 0,
                is_decorative TINYINT(1) NOT NULL DEFAULT 0,
                texts_json TEXT DEFAULT NULL,
                source_url VARCHAR(500) NOT NULL DEFAULT '',
                sort_order INT NOT NULL DEFAULT 0,
                created_by INT UNSIGNED DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_downloads_image_item (download_id, sort_order),
                FOREIGN KEY (download_id) REFERENCES {$p}downloads_items(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Screenshots der Downloads'",

            // `commit_sha` und `tree_sha` nennen den zuletzt vollständig verarbeiteten Stand; ein leeres `tree_sha` heißt: neu einlesen.
            // Ohne `publish_confirmed_by` entstehen neue Einträge nur als Entwurf.
            'downloads_sources' => "CREATE TABLE IF NOT EXISTS {$p}downloads_sources (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                site_id INT UNSIGNED NOT NULL DEFAULT 1,
                category_id INT UNSIGNED DEFAULT NULL,
                provider VARCHAR(20) NOT NULL DEFAULT 'github',
                repo_id BIGINT UNSIGNED NOT NULL,
                owner VARCHAR(100) NOT NULL,
                repo VARCHAR(100) NOT NULL,
                ref_name VARCHAR(255) NOT NULL DEFAULT '',
                follow_default TINYINT(1) NOT NULL DEFAULT 1,
                sub_path VARCHAR(1000) NOT NULL DEFAULT '',
                target_hash CHAR(64) NOT NULL,
                kind VARCHAR(20) NOT NULL DEFAULT 'collection',
                settings_json TEXT DEFAULT NULL,
                sync_interval VARCHAR(20) NOT NULL DEFAULT 'off',
                status VARCHAR(20) NOT NULL DEFAULT 'active',
                status_reason VARCHAR(60) NOT NULL DEFAULT '',
                commit_sha CHAR(40) NOT NULL DEFAULT '',
                tree_sha CHAR(40) NOT NULL DEFAULT '',
                commit_date DATETIME DEFAULT NULL,
                repo_json TEXT DEFAULT NULL,
                next_run_at DATETIME DEFAULT NULL,
                last_run_at DATETIME DEFAULT NULL,
                last_success_at DATETIME DEFAULT NULL,
                error_count INT UNSIGNED NOT NULL DEFAULT 0,
                created_by INT UNSIGNED DEFAULT NULL,
                publish_confirmed_by INT UNSIGNED DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_downloads_source_target (site_id, category_id, target_hash),
                KEY idx_downloads_source_due (status, next_run_at),
                KEY idx_downloads_source_category (category_id),
                FOREIGN KEY (category_id) REFERENCES {$p}downloads_terms(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Verbindungen der Downloads zu GitHub'",

            // Ein Ziel (Ordner, Datei oder Projekt) und sein Download. `target_hash` unterscheidet Groß- und Kleinschreibung, `path` nicht.
            // `written_json` enthält je abgeglichenem Feld den SHA-256 des zuletzt geschriebenen Werts.
            'downloads_source_items' => "CREATE TABLE IF NOT EXISTS {$p}downloads_source_items (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                source_id INT UNSIGNED DEFAULT NULL,
                download_id INT UNSIGNED DEFAULT NULL,
                version_id INT UNSIGNED DEFAULT NULL,
                repo_id BIGINT UNSIGNED NOT NULL,
                repo_name VARCHAR(201) NOT NULL DEFAULT '',
                kind VARCHAR(20) NOT NULL DEFAULT 'folder',
                path VARCHAR(1000) NOT NULL DEFAULT '',
                target_hash CHAR(64) NOT NULL,
                object_sha CHAR(40) NOT NULL DEFAULT '',
                readme_sha CHAR(40) NOT NULL DEFAULT '',
                state VARCHAR(20) NOT NULL DEFAULT 'seen',
                previous_status VARCHAR(20) DEFAULT NULL,
                written_json TEXT DEFAULT NULL,
                missing_since DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_downloads_source_item (source_id, target_hash),
                UNIQUE KEY uq_downloads_source_item_download (download_id),
                KEY idx_downloads_source_item_target (target_hash),
                KEY idx_downloads_source_item_version (version_id),
                FOREIGN KEY (source_id) REFERENCES {$p}downloads_sources(id) ON DELETE SET NULL,
                FOREIGN KEY (download_id) REFERENCES {$p}downloads_items(id) ON DELETE SET NULL,
                FOREIGN KEY (version_id) REFERENCES {$p}downloads_versions(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Ziele einer Verbindung und ihre Downloads'",

            // `linked` ohne `version_id` heißt: Die Version wurde von Hand gelöscht und kommt nicht wieder.
            'downloads_source_releases' => "CREATE TABLE IF NOT EXISTS {$p}downloads_source_releases (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                item_id INT UNSIGNED NOT NULL,
                release_id BIGINT UNSIGNED NOT NULL,
                tag VARCHAR(255) NOT NULL DEFAULT '',
                version_id INT UNSIGNED DEFAULT NULL,
                state VARCHAR(20) NOT NULL DEFAULT 'linked',
                written_json TEXT DEFAULT NULL,
                published_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_downloads_source_release (item_id, release_id),
                KEY idx_downloads_source_release_version (version_id),
                FOREIGN KEY (item_id) REFERENCES {$p}downloads_source_items(id) ON DELETE CASCADE,
                FOREIGN KEY (version_id) REFERENCES {$p}downloads_versions(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Releases und ihre Versionen'",

            'downloads_source_runs' => "CREATE TABLE IF NOT EXISTS {$p}downloads_source_runs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                source_id INT UNSIGNED NOT NULL,
                mode VARCHAR(20) NOT NULL DEFAULT 'manual',
                user_id INT UNSIGNED DEFAULT NULL,
                result VARCHAR(40) NOT NULL DEFAULT '',
                commit_sha CHAR(40) NOT NULL DEFAULT '',
                requests INT UNSIGNED NOT NULL DEFAULT 0,
                counts_json TEXT DEFAULT NULL,
                details_json MEDIUMTEXT DEFAULT NULL,
                started_at DATETIME NOT NULL,
                finished_at DATETIME DEFAULT NULL,
                KEY idx_downloads_source_run_source (source_id, started_at),
                FOREIGN KEY (source_id) REFERENCES {$p}downloads_sources(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Berichte der Abgleiche mit GitHub'",

            // ── v35 (Release 4.5.4): Listenansichten, Prüfer für Barrierefreiheit, Protokoll der fremden Ansicht. `state_json` enthält nur
            // Filter, Sortierung und Spalten; `user_id` ist leer, wenn das Konto einer geteilten Ansicht gelöscht wurde.
            'admin_list_views' => "CREATE TABLE IF NOT EXISTS {$p}admin_list_views (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                site_id INT UNSIGNED NOT NULL DEFAULT 1,
                user_id INT UNSIGNED DEFAULT NULL,
                list_key VARCHAR(80) NOT NULL,
                name VARCHAR(80) NOT NULL,
                is_shared TINYINT(1) NOT NULL DEFAULT 0,
                state_json TEXT NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY uq_admin_list_view (site_id, user_id, list_key, name),
                KEY idx_admin_list_view_shared (site_id, list_key, is_shared),
                KEY idx_admin_list_view_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Gespeicherte Ansichten der Listen'",

            // `content_hash` ist der SHA-1 des geprüften Inhalts, `seen_at` der letzte Lauf, der die Quelle gesehen hat.
            'accessibility_checks' => "CREATE TABLE IF NOT EXISTS {$p}accessibility_checks (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                source_type VARCHAR(40) NOT NULL,
                source_id INT UNSIGNED NOT NULL,
                locale VARCHAR(10) NOT NULL DEFAULT '',
                source_title VARCHAR(255) NOT NULL DEFAULT '',
                source_status VARCHAR(20) NOT NULL DEFAULT '',
                content_hash CHAR(40) NOT NULL DEFAULT '',
                rules_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                error_count INT UNSIGNED NOT NULL DEFAULT 0,
                hint_count INT UNSIGNED NOT NULL DEFAULT 0,
                unchecked_blocks INT UNSIGNED NOT NULL DEFAULT 0,
                checked_at DATETIME NOT NULL,
                seen_at DATETIME NOT NULL,
                UNIQUE KEY uq_accessibility_check (source_type, source_id, locale),
                KEY idx_accessibility_check_due (checked_at),
                KEY idx_accessibility_check_seen (seen_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Barrierefreiheit: geprüfte Inhalte'",

            'accessibility_findings' => "CREATE TABLE IF NOT EXISTS {$p}accessibility_findings (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                check_id INT UNSIGNED NOT NULL,
                rule_key VARCHAR(40) NOT NULL,
                severity VARCHAR(10) NOT NULL DEFAULT 'hint',
                fingerprint CHAR(40) NOT NULL,
                field VARCHAR(40) NOT NULL DEFAULT '',
                block_index INT UNSIGNED DEFAULT NULL,
                excerpt VARCHAR(190) NOT NULL DEFAULT '',
                first_seen_at DATETIME NOT NULL,
                ignored_at DATETIME DEFAULT NULL,
                ignored_by INT UNSIGNED DEFAULT NULL,
                ignore_reason VARCHAR(40) NOT NULL DEFAULT '',
                UNIQUE KEY uq_accessibility_finding (check_id, fingerprint),
                KEY idx_accessibility_finding_rule (rule_key),
                FOREIGN KEY (check_id) REFERENCES {$p}accessibility_checks(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Barrierefreiheit: Funde'",

            // `admin_name` bleibt lesbar, wenn das Konto später anders heißt; beim Löschen steht dort „Gelöschtes Konto“.
            'view_as_sessions' => "CREATE TABLE IF NOT EXISTS {$p}view_as_sessions (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                admin_id INT UNSIGNED DEFAULT NULL,
                admin_name VARCHAR(100) NOT NULL DEFAULT '',
                target_id INT UNSIGNED DEFAULT NULL,
                reason VARCHAR(500) NOT NULL DEFAULT '',
                started_at DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                ended_at DATETIME DEFAULT NULL,
                end_reason VARCHAR(40) NOT NULL DEFAULT '',
                KEY idx_view_as_session_admin (admin_id, started_at),
                KEY idx_view_as_session_target (target_id, started_at),
                KEY idx_view_as_session_started (started_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Als Benutzer ansehen: Ansichten'",

            // `path` ohne Abfragewerte, bei gesperrten Wegen nur der erste Teil.
            'view_as_requests' => "CREATE TABLE IF NOT EXISTS {$p}view_as_requests (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                view_id INT UNSIGNED NOT NULL,
                requested_at DATETIME NOT NULL,
                method VARCHAR(10) NOT NULL DEFAULT 'GET',
                path VARCHAR(500) NOT NULL DEFAULT '',
                result VARCHAR(10) NOT NULL DEFAULT 'allowed',
                KEY idx_view_as_request_view (view_id, requested_at),
                FOREIGN KEY (view_id) REFERENCES {$p}view_as_sessions(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Als Benutzer ansehen: Aufrufe'",

            // v37 (4.6.1): Ohne Regel für Rolle und Inhaltstyp gelten die Rechte der Rolle für alle Inhalte des Typs.
            'role_content_rules' => "CREATE TABLE IF NOT EXISTS {$p}role_content_rules (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                site_id INT UNSIGNED NOT NULL DEFAULT 1,
                role VARCHAR(50) NOT NULL,
                content_type VARCHAR(40) NOT NULL,
                name VARCHAR(80) NOT NULL,
                category_mode VARCHAR(10) NOT NULL DEFAULT 'all',
                include_children TINYINT(1) NOT NULL DEFAULT 1,
                include_uncategorized TINYINT(1) NOT NULL DEFAULT 0,
                own_only TINYINT(1) NOT NULL DEFAULT 0,
                actions VARCHAR(120) NOT NULL,
                locales_json TEXT NULL,
                fields_json TEXT NULL,
                version INT UNSIGNED NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY uq_role_content_rule (site_id, role, content_type, name)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Bereiche der Rollen: Regeln'",

            'role_content_rule_categories' => "CREATE TABLE IF NOT EXISTS {$p}role_content_rule_categories (
                rule_id INT UNSIGNED NOT NULL,
                category_id INT UNSIGNED NOT NULL,
                PRIMARY KEY (rule_id, category_id),
                KEY idx_rule_category (category_id)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Bereiche der Rollen: Kategorien einer Regel'",

            'access_rules' => "CREATE TABLE IF NOT EXISTS {$p}access_rules (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                site_id INT UNSIGNED NOT NULL DEFAULT 1,
                name VARCHAR(120) NOT NULL,
                notice_de TEXT NULL,
                notice_en TEXT NULL,
                button_url VARCHAR(500) NULL,
                settings_json TEXT NULL,
                version INT UNSIGNED NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY uq_access_rules_name (site_id, name)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Zugriff auf Inhalte: Regeln'",

            'access_rule_conditions' => "CREATE TABLE IF NOT EXISTS {$p}access_rule_conditions (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                rule_id INT UNSIGNED NOT NULL,
                kind VARCHAR(20) NOT NULL,
                value VARCHAR(100) NOT NULL DEFAULT '',
                UNIQUE KEY uq_access_condition (rule_id, kind, value),
                KEY idx_access_condition_value (kind, value)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Zugriff auf Inhalte: Bedingungen einer Regel'",

            // v38 (4.6.2): `person_key` ist ein HMAC des Postfachs. Er überlebt die Löschung des Kontos bis zur Frist und wird dann geleert.
            'trial_uses' => "CREATE TABLE IF NOT EXISTS {$p}trial_uses (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                person_key CHAR(64) NULL,
                user_id INT UNSIGNED NULL,
                plan_id INT UNSIGNED NOT NULL,
                subscription_id INT NULL,
                order_id BIGINT UNSIGNED NULL,
                with_payment TINYINT(1) NOT NULL DEFAULT 0,
                started_at DATETIME NOT NULL,
                ends_at DATETIME NOT NULL,
                reminded_at DATETIME NULL,
                converted_at DATETIME NULL,
                closed_at DATETIME NULL,
                UNIQUE KEY uq_trial_uses_person (person_key),
                UNIQUE KEY uq_trial_uses_user (user_id),
                KEY idx_trial_uses_open (closed_at, ends_at)
            ) ENGINE=InnoDB DEFAULT CHARSET={$c} COMMENT='Genutzte Testphasen'",
        ];
    }

    /**
     * Gibt den Pfad zur Flag-Datei zurück.
     */
    public function getFlagFile(): string
    {
        return ABSPATH . 'cache/db_schema_' . self::SCHEMA_VERSION . '.flag';
    }

    /**
     * Löscht die Schema-Flag-Datei und alle Laufzeit-Flags (db_runtime_*.flag),
     * damit createTables() und die Laufzeit-Schemaprüfungen der Services bei einer
     * Reparatur erneut durchlaufen.
     */
    public function clearFlag(): void
    {
        $flagFiles = array_merge([$this->getFlagFile()], glob(ABSPATH . 'cache/db_runtime_*.flag') ?: []);
        foreach (array_unique($flagFiles) as $flagFile) {
            if (!file_exists($flagFile)) {
                continue;
            }

            if (!@unlink($flagFile) && file_exists($flagFile)) {
                error_log('SchemaManager::clearFlag() konnte Flag-Datei nicht löschen: ' . $flagFile);
            }
        }
    }

    /**
     * Flag-Datei für die Laufzeit-Schemaprüfung (ensureRuntimeSchema()).
     *
     * Der Dateiname enthält einen Hash dieser Datei: Ein Update mit geänderten
     * Laufzeit-Spalten erzeugt einen neuen Namen und löst die Prüfung genau einmal aus.
     */
    public function getRuntimeFlagFile(): string
    {
        static $revision = null;
        if ($revision === null) {
            $hash = @hash_file('crc32b', __FILE__);
            $revision = is_string($hash) && $hash !== '' ? $hash : 'unknown';
        }

        return ABSPATH . 'cache/db_runtime_schema_' . self::SCHEMA_VERSION . '_' . $revision . '.flag';
    }

    /**
     * Führt ensureRuntimeSchema() nur aus, wenn die Laufzeit-Flag-Datei fehlt.
     * Vorher liefen bei jedem Request 11 CREATE TABLE, 2 ALTER TABLE … MODIFY
     * und rund 27 information_schema-Abfragen.
     */
    private function ensureRuntimeSchemaOnce(): void
    {
        $runtimeFlag = $this->getRuntimeFlagFile();
        if (file_exists($runtimeFlag)) {
            return;
        }

        $this->ensureRuntimeSchema();
        $this->markRuntimeSchemaDone();
    }

    private function markRuntimeSchemaDone(): void
    {
        $runtimeFlag = $this->getRuntimeFlagFile();
        $cacheDir = dirname($runtimeFlag);
        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) {
            return;
        }

        foreach (glob($cacheDir . '/db_runtime_schema_*.flag') ?: [] as $staleFlag) {
            if ($staleFlag !== $runtimeFlag) {
                @unlink($staleFlag);
            }
        }

        if (@file_put_contents($runtimeFlag, date('Y-m-d H:i:s'), LOCK_EX) === false) {
            error_log('SchemaManager: Laufzeit-Flag-Datei konnte nicht geschrieben werden: ' . $runtimeFlag);
        }
    }

    /**
     * Erstellt alle CMS-Tabellen (idempotent via CREATE TABLE IF NOT EXISTS).
     * Wird beim ersten Request und nach repairTables() ausgeführt.
     */
    public function createTables(): void
    {
        $flagFile = $this->getFlagFile();
        if (file_exists($flagFile) && file_exists($this->getRuntimeFlagFile())) {
            return;   // nichts ausstehend: ohne Sperre
        }
        // 4.4.6: Letzter Versuch gescheitert (z. B. Recht CREATE fehlt). Nach einer Minute erneut, nicht bei jedem Request.
        $retryFlag = $this->getRetryFlagFile();
        clearstatcache(true, $retryFlag);
        if ((int) @filemtime($retryFlag) > time() - 60) {
            return;
        }
        // Audit 4.3 F7-2 (4.3.3): Tabellenanlage, Migration und Laufzeitprüfung nur unter der Sperre schema; belegt
        // (Datenbank-Update, Wiederherstellung, anderer Request) überspringt dieser Request. Unter der Sperre neu prüfen.
        MigrationManager::runUnderSchemaLock(function () use ($flagFile): void {
            clearstatcache(true, $flagFile);
            clearstatcache(true, $this->getRuntimeFlagFile());
            if (file_exists($flagFile)) {
                $this->ensureRuntimeSchemaOnce();
                return;
            }
            $this->createTablesLocked($flagFile);
        }, 'bootstrap:' . PHP_SAPI);
    }

    /** Zeitmarke eines gescheiterten Versuchs; der Name fällt unter clearFlag(). */
    private function getRetryFlagFile(): string
    {
        return ABSPATH . 'cache/db_runtime_retry_' . self::SCHEMA_VERSION . '.flag';
    }

    /** Tabellen anlegen, Migrationen, Laufzeitprüfung, Standard-Admin, Flag-Datei (unter der Sperre schema). */
    private function createTablesLocked(string $flagFile): void
    {
        $p = $this->prefix;
        $c = $this->charset;
        $queries = array_values(self::getSchemaQueries($p, $c));

        $pdo = $this->db->getPdo();
        $failed = false;
        foreach ($queries as $query) {
            try {
                $pdo->exec($query);
            } catch (PDOException $e) {
                // Ohne das Recht CREATE scheitert die Anweisung auch, wenn es die Tabelle schon gibt; dann fehlt nichts.
                $failed = $failed || !$this->tableOfQueryExists($pdo, $query);
                error_log('SchemaManager::createTables() failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
            }
        }

        // Migrations ausführen (fehlende Spalten ergänzen)
        (new MigrationManager($this->db))->run();
        $this->ensureContentColumns();
        $this->ensureRuntimeSchema();
        if (!$failed) {
            $this->markRuntimeSchemaDone();
        }

        // Standard-Admin anlegen falls noch kein Admin existiert
        $this->createDefaultAdmin();

        // Flag-Datei schreiben
        $cacheDir = ABSPATH . 'cache/';
        if (!is_dir($cacheDir)) {
            if (!mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) {
                error_log('SchemaManager: Cache-Verzeichnis konnte nicht erstellt werden: ' . $cacheDir);
            }
        }
        if ($failed) {
            // 4.4.6: Mit den Flags gälte ein unvollständiges Schema dauerhaft als fertig (Konten-Tabelle fehlt, Seite antwortet 200).
            @file_put_contents($this->getRetryFlagFile(), date('Y-m-d H:i:s'));

            return;
        }
        @unlink($this->getRetryFlagFile());
        if (file_put_contents($flagFile, date('Y-m-d H:i:s')) === false) {
            error_log('SchemaManager: Flag-Datei konnte nicht geschrieben werden: ' . $flagFile);
        }
    }

    private function tableOfQueryExists(\PDO $pdo, string $query): bool
    {
        if (preg_match('/^\s*CREATE TABLE IF NOT EXISTS\s+`?([a-z0-9_]+)`?/i', $query, $match) !== 1) {
            return false;
        }
        try {
            $pdo->query("SELECT 1 FROM `{$match[1]}` LIMIT 0")->closeCursor();

            return true;
        } catch (PDOException) {
            return false;
        }
    }

    /**
     * Legt den Standard-Admin-Account an, wenn kein Admin-User vorhanden ist.
     */
    private function createDefaultAdmin(): void
    {
        try {
            $stmt = $this->db->prepare(
                "SELECT COUNT(*) AS cnt FROM {$this->prefix}users WHERE role = 'admin'"
            );
            if (!$stmt) {
                return;
            }
            $stmt->execute();
            $result = $stmt->fetch();

            if ($result && (int) $result->cnt === 0) {
                // Generate a cryptographically secure random password
                $randomPassword = bin2hex(random_bytes(16)); // 32 chars hex

                // Audit 4.3 Rest (4.3.4): Nur der Prozess, dessen INSERT gelingt, schreibt die Zugangsdatei. Die UNIQUE-Schlüssel
                // auf username/email schließen einen zweiten Prozess aus, auch ohne Sperre schema und über Knoten hinweg.
                // Database::insert() wirft bei einer Schlüsselverletzung nicht, sondern liefert false.
                $insertId = $this->db->insert('users', [
                    'username'     => 'admin',
                    'email'        => defined('ADMIN_EMAIL') ? ADMIN_EMAIL : 'admin@localhost',
                    'password'     => password_hash($randomPassword, PASSWORD_BCRYPT),
                    'display_name' => 'Administrator',
                    'role'         => 'admin',
                    'status'       => 'active',
                ]);
                if (!is_int($insertId) || $insertId <= 0) {
                    error_log('[365CMS] Default admin not created (account exists or insert failed).');
                    return;
                }

                // Einmal-Datei für den ersten Login: atomar und von Anfang an nur für den Eigentümer lesbar (0600 vor dem Schreiben).
                $credentialWritten = $this->writeAdminCredentialFile(
                    dirname(__DIR__) . '/logs/admin-credentials.txt',
                    "Default Admin Password: {$randomPassword}\nGenerated: " . date('Y-m-d H:i:s') . "\nDELETE THIS FILE AFTER FIRST LOGIN!\n"
                );
                if ($credentialWritten) {
                    error_log('[365CMS] Default admin created. Temp credential written to logs/admin-credentials.txt.');
                } else {
                    error_log('[365CMS] Default admin created, but temp credential file could not be written.');
                }
            }
        } catch (\Exception $e) {
            error_log('SchemaManager::createDefaultAdmin() Error: ' . $this->sanitizeDiagnosticText($e->getMessage()));
        }
    }

    /**
     * Schreibt die Zugangsdatei des Standard-Admins atomar: Temp-Datei im Zielordner, Rechte 0600 vor dem Schreiben, dann rename().
     */
    private function writeAdminCredentialFile(string $credFile, string $content): bool
    {
        $dir = dirname($credFile);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        $tmp = @tempnam($dir, '.admin-credentials-');
        if ($tmp === false || dirname($tmp) !== $dir) {
            // tempnam() weicht bei nicht beschreibbarem Ordner in das System-Temp aus: dort nichts ablegen.
            if (is_string($tmp)) {
                @unlink($tmp);
            }
            return false;
        }
        @chmod($tmp, 0600);
        if (@file_put_contents($tmp, $content) === false || !@rename($tmp, $credFile)) {
            @unlink($tmp);
            return false;
        }
        @chmod($credFile, 0600);

        return true;
    }

    /**
     * Ergänzt fehlende Content-/SEO-Spalten in Altinstallationen.
     */
    private function ensureContentColumns(): void
    {
        $this->ensureColumnExists(
            $this->prefix . 'pages',
            'featured_image',
            "ALTER TABLE {$this->prefix}pages ADD COLUMN featured_image VARCHAR(500) DEFAULT NULL AFTER hide_title"
        );
        $this->ensureColumnExists(
            $this->prefix . 'pages',
            'meta_title',
            "ALTER TABLE {$this->prefix}pages ADD COLUMN meta_title VARCHAR(255) DEFAULT NULL AFTER featured_image"
        );
        $this->ensureColumnExists(
            $this->prefix . 'pages',
            'meta_description',
            "ALTER TABLE {$this->prefix}pages ADD COLUMN meta_description TEXT DEFAULT NULL AFTER meta_title"
        );
        $this->ensureColumnExists(
            $this->prefix . 'posts',
            'featured_image',
            "ALTER TABLE {$this->prefix}posts ADD COLUMN featured_image VARCHAR(500) DEFAULT NULL AFTER excerpt"
        );
        $this->ensureColumnExists(
            $this->prefix . 'posts',
            'meta_title',
            "ALTER TABLE {$this->prefix}posts ADD COLUMN meta_title VARCHAR(255) DEFAULT NULL AFTER allow_comments"
        );
        $this->ensureColumnExists(
            $this->prefix . 'posts',
            'meta_description',
            "ALTER TABLE {$this->prefix}posts ADD COLUMN meta_description TEXT DEFAULT NULL AFTER meta_title"
        );
        $this->ensureColumnExists(
            $this->prefix . 'posts',
            'author_display_name',
            "ALTER TABLE {$this->prefix}posts ADD COLUMN author_display_name VARCHAR(150) DEFAULT NULL AFTER author_id"
        );
        $this->ensureColumnExists(
            $this->prefix . 'posts',
            'author_display_url',
            "ALTER TABLE {$this->prefix}posts ADD COLUMN author_display_url VARCHAR(500) DEFAULT NULL AFTER author_display_name"
        );
        $this->ensureColumnExists(
            $this->prefix . 'posts',
            'content_updated_at',
            "ALTER TABLE {$this->prefix}posts ADD COLUMN content_updated_at DATETIME DEFAULT NULL AFTER published_at"
        );
        $this->ensureColumnExists(
            $this->prefix . 'pages',
            'content_updated_at',
            "ALTER TABLE {$this->prefix}pages ADD COLUMN content_updated_at DATETIME DEFAULT NULL AFTER published_at"
        );
        foreach (['pages', 'page_revisions'] as $table) {
            $this->ensureColumnExists(
                $this->prefix . $table,
                'page_template',
                "ALTER TABLE {$this->prefix}{$table} ADD COLUMN page_template VARCHAR(80) DEFAULT NULL"
            );
            $this->ensureColumnExists(
                $this->prefix . $table,
                'page_meta_json',
                "ALTER TABLE {$this->prefix}{$table} ADD COLUMN page_meta_json TEXT DEFAULT NULL"
            );
        }
    }

    private function ensureRuntimeSchema(): void
    {
        $passwordResetSql = self::getSchemaQueries($this->prefix, $this->charset)['password_resets'] ?? '';
        if ($passwordResetSql !== '') {
            try {
                $this->db->getPdo()->exec($passwordResetSql);
            } catch (\Throwable $e) {
                error_log('SchemaManager::ensureRuntimeSchema() password_resets failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
            }
        }

        $siteTablesSql = self::getSchemaQueries($this->prefix, $this->charset)['site_tables'] ?? '';
        if ($siteTablesSql !== '') {
            try {
                $this->db->getPdo()->exec($siteTablesSql);
            } catch (\Throwable $e) {
                error_log('SchemaManager::ensureRuntimeSchema() site_tables failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
            }
        }

        $aiQuotaSql = self::getSchemaQueries($this->prefix, $this->charset)['ai_quota_usage'] ?? '';
        if ($aiQuotaSql !== '') {
            try {
                $this->db->getPdo()->exec($aiQuotaSql);
            } catch (\Throwable $e) {
                error_log('SchemaManager::ensureRuntimeSchema() ai_quota_usage failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
            }
        }

        $this->ensureColumnExists(
            $this->prefix . 'site_tables',
            'table_slug',
            "ALTER TABLE {$this->prefix}site_tables ADD COLUMN table_slug VARCHAR(191) DEFAULT NULL AFTER table_name"
        );

        $this->ensureColumnExists(
            $this->prefix . 'post_categories',
            'slug_en',
            "ALTER TABLE {$this->prefix}post_categories ADD COLUMN slug_en VARCHAR(100) DEFAULT NULL AFTER slug"
        );

        $this->ensureColumnExists(
            $this->prefix . 'post_tags',
            'slug_en',
            "ALTER TABLE {$this->prefix}post_tags ADD COLUMN slug_en VARCHAR(100) DEFAULT NULL AFTER slug"
        );

        // Beschreibungen werden seit dem Gesamtaudit 2026-10-14 im Admin gespeichert.
        $this->ensureColumnExists(
            $this->prefix . 'post_categories',
            'description',
            "ALTER TABLE {$this->prefix}post_categories ADD COLUMN description TEXT AFTER slug_en"
        );

        $this->ensureColumnExists(
            $this->prefix . 'post_tags',
            'description',
            "ALTER TABLE {$this->prefix}post_tags ADD COLUMN description TEXT AFTER slug_en"
        );

        // Nachträgliche Bearbeitung durch die Moderation („Bearbeitet vom Administrator“).
        $this->ensureColumnExists(
            $this->prefix . 'comments',
            'edited_at',
            "ALTER TABLE {$this->prefix}comments ADD COLUMN edited_at TIMESTAMP NULL DEFAULT NULL AFTER modified_at"
        );

        $this->ensureColumnExists(
            $this->prefix . 'comments',
            'edited_by',
            "ALTER TABLE {$this->prefix}comments ADD COLUMN edited_by INT UNSIGNED NULL DEFAULT NULL AFTER edited_at"
        );

        $ordersSql = self::getSchemaQueries($this->prefix, $this->charset)['orders'] ?? '';
        if ($ordersSql !== '') {
            try {
                $this->db->getPdo()->exec($ordersSql);
            } catch (\Throwable $e) {
                error_log('SchemaManager::ensureRuntimeSchema() orders failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
            }
        }

        $this->ensureOrdersRuntimeSchema();
        $this->ensureAuditLogRuntimeSchema();
        $this->ensureUserMetaUniqueKey();
        $this->ensureSiteTableSlugs();
        $this->ensurePostLocaleColumns();
        $this->ensureTrashColumns();
        $this->ensurePostStatusColumn();
        $this->ensureTagsTextColumns();
        $this->ensureReferencedColumns();
        $this->ensureFeatureSchema();
        $this->repairViewCounterUpdatedAt();
        $this->dropRedundantIndexes();
    }

    private const VIEW_COUNTER_REPAIR_OPTION = 'posts_updated_at_view_repair';

    /**
     * Bis 3.5.4 stempelte der Aufrufzähler (`views = views + 1`) über ON UPDATE CURRENT_TIMESTAMP
     * bei jedem Besuch `posts.updated_at` neu. Einmalig wird das Datum aufgerufener Beiträge auf die
     * letzte nachweisbare Autorenänderung zurückgesetzt (jüngste Revision, Veröffentlichung, Erstellung);
     * der Wert wird nur verringert, nie erhöht.
     */
    private function repairViewCounterUpdatedAt(): void
    {
        $posts = $this->prefix . 'posts';
        $revisions = $this->prefix . 'post_revisions';
        $settings = $this->prefix . 'settings';

        try {
            $done = $this->db->get_var("SELECT option_value FROM {$settings} WHERE option_name = ? LIMIT 1", [self::VIEW_COUNTER_REPAIR_OPTION]);
            if ((string) $done === '1' || !$this->db->columnExists($posts, 'views')) {
                return;
            }

            $hasRevisions = $this->db->columnExists($revisions, 'post_id') && $this->db->columnExists($revisions, 'created_at');
            $join = $hasRevisions
                ? "LEFT JOIN (SELECT post_id, MAX(created_at) AS last_revision_at FROM {$revisions} GROUP BY post_id) r ON r.post_id = p.id"
                : '';
            $revisionExpr = $hasRevisions ? 'r.last_revision_at' : 'NULL';
            $estimate = "GREATEST(COALESCE(p.created_at, p.updated_at), COALESCE(p.published_at, p.created_at, p.updated_at), COALESCE({$revisionExpr}, p.created_at, p.updated_at))";

            $this->db->getPdo()->exec(
                "UPDATE {$posts} p {$join}
                 SET p.updated_at = {$estimate}
                 WHERE p.views > 0 AND p.updated_at > {$estimate}"
            );

            $this->db->execute(
                "INSERT INTO {$settings} (option_name, option_value, autoload) VALUES (?, '1', 0)
                 ON DUPLICATE KEY UPDATE option_value = '1'",
                [self::VIEW_COUNTER_REPAIR_OPTION]
            );
        } catch (\Throwable $e) {
            error_log('SchemaManager::repairViewCounterUpdatedAt() failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
        }
    }

    /**
     * Folgeaudit OFFEN-16: Hub-Sites werden über `site_tables.table_slug` (indiziert) gefunden.
     * Ältere Datensätze führten den Slug teils nur in `settings_json.hub_slug`; er wird hier
     * nach `table_slug` übernommen, und der Index wird bei per ALTER ergänzter Spalte nachgezogen.
     */
    private function ensureSiteTableSlugs(): void
    {
        $table = $this->prefix . 'site_tables';
        if (preg_match('/^[a-zA-Z0-9_]+$/', $table) !== 1) {
            return;
        }

        try {
            $rows = $this->db->getPdo()->query(
                "SELECT id, table_slug, " . \CMS\Services\SiteTable\SiteTableSql::setting('hub_slug') . " AS hub_slug
                 FROM {$table}
                 WHERE " . \CMS\Services\SiteTable\SiteTableSql::IS_HUB
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('SchemaManager::ensureSiteTableSlugs() read failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
            return;
        }

        foreach ($rows as $row) {
            $hubSlug = trim((string) ($row['hub_slug'] ?? ''));
            if ($hubSlug === '' || $hubSlug === 'null' || $hubSlug === (string) ($row['table_slug'] ?? '')) {
                continue;
            }

            try {
                $this->db->execute("UPDATE {$table} SET table_slug = ? WHERE id = ?", [$hubSlug, (int) $row['id']]);
            } catch (\Throwable $e) {
                error_log(sprintf(
                    'SchemaManager::ensureSiteTableSlugs() Hub-Site %d: Slug "%s" konnte nicht übernommen werden: %s',
                    (int) $row['id'],
                    $this->sanitizeDiagnosticText($hubSlug, 191),
                    $this->sanitizeDiagnosticText($e->getMessage())
                ));
            }
        }

        $indexes = $this->loadIndexes($table);
        foreach ($indexes as $index) {
            if (($index['columns'][0] ?? '') === 'table_slug') {
                return;
            }
        }

        try {
            $this->db->getPdo()->exec("ALTER TABLE {$table} ADD UNIQUE KEY uniq_table_slug (table_slug)");
        } catch (\Throwable) {
            // Doppelte Slugs (Altbestand) verhindern den UNIQUE-Key – dann wenigstens ein normaler Index.
            try {
                $this->db->getPdo()->exec("ALTER TABLE {$table} ADD INDEX idx_table_slug (table_slug)");
            } catch (\Throwable $e) {
                error_log('SchemaManager::ensureSiteTableSlugs() index failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
            }
        }
    }

    /**
     * Folgeaudit OFFEN-14: Sprachverfügbarkeit von Beiträgen als gespeicherte generierte Spalten
     * mit Index statt `CHAR_LENGTH(TRIM(content))` je Zeile und Abfrage. Die Spalten werden bei
     * jedem Schreibzugriff von der Datenbank selbst berechnet; kein Schreibpfad muss sie pflegen.
     * Die Option `posts_locale_columns` schaltet die Nutzung frei (ContentLocalizationService).
     */
    private function ensurePostLocaleColumns(): void
    {
        $table = $this->prefix . 'posts';
        if (preg_match('/^[a-zA-Z0-9_]+$/', $table) !== 1) {
            return;
        }

        $ready = false;
        try {
            $definitions = [];
            foreach (['de', 'en'] as $locale) {
                if (!$this->db->columnExists($table, 'has_locale_' . $locale)) {
                    $definitions[] = 'ADD COLUMN has_locale_' . $locale . ' TINYINT(1) AS ('
                        . Services\ContentLocalizationService::postLocaleAvailabilityExpression($locale)
                        . ') STORED';
                }
            }

            if ($definitions !== []) {
                $this->db->getPdo()->exec("ALTER TABLE {$table} " . implode(', ', $definitions));
            }

            $ready = $this->db->columnExists($table, 'has_locale_de') && $this->db->columnExists($table, 'has_locale_en');
        } catch (\Throwable $e) {
            error_log('SchemaManager::ensurePostLocaleColumns() failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
        }

        if ($ready) {
            $existing = $this->loadIndexes($table);
            foreach (['de', 'en'] as $locale) {
                $name = 'idx_status_locale_' . $locale;
                if (isset($existing[$name])) {
                    continue;
                }
                try {
                    $this->db->getPdo()->exec("ALTER TABLE {$table} ADD INDEX {$name} (status, has_locale_{$locale}, published_at)");
                } catch (\Throwable $e) {
                    error_log('SchemaManager::ensurePostLocaleColumns() index failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
                }
            }
            // v29 (4.3.6, PERF-21): Autorenarchiv je Sprache (Services\Schema\SchemaV29::LOCALE_INDEXES). Im Web-Request nur bis
            // REQUEST_ROW_LIMIT Beiträge; größere holt das Datenbank-Update nach (die Integritätsprüfung meldet sie bis dahin).
            foreach (\CMS\Services\Schema\SchemaV29::LOCALE_INDEXES['posts'] as $name => $columns) {
                if (($existing[$name]['columns'] ?? null) === $columns || !\CMS\Services\Schema\SchemaV29::fitsInRequest($this->db, 'posts')) {
                    continue;
                }
                $replace = isset($existing[$name]) ? "DROP INDEX {$name}, " : '';
                try {
                    $this->db->getPdo()->exec("ALTER TABLE {$table} {$replace}ADD INDEX {$name} (" . implode(', ', $columns) . ')');
                } catch (\Throwable $e) {
                    error_log('SchemaManager::ensurePostLocaleColumns() index failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
                }
            }
        }

        try {
            $this->db->execute(
                "INSERT INTO {$this->prefix}settings (option_name, option_value, autoload) VALUES (?, ?, 1)
                 ON DUPLICATE KEY UPDATE option_value = ?, autoload = 1",
                [Services\ContentLocalizationService::POST_LOCALE_COLUMNS_OPTION, $ready ? '1' : '0', $ready ? '1' : '0']
            );
        } catch (\Throwable $e) {
            error_log('SchemaManager::ensurePostLocaleColumns() option failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
        }
    }

    /**
     * Folgeaudit OFFEN-18: Indizes, die nur Präfix eines anderen Index oder Dublette eines
     * UNIQUE-Index sind, kosten Schreibzeit und Speicher, ohne Abfragen zu beschleunigen.
     * Neuinstallationen legen sie nicht mehr an; bestehende werden nur gelöscht, wenn ein
     * anderer vollständiger Index dieselben führenden Spalten abdeckt (auch für Fremdschlüssel).
     */
    private const REDUNDANT_INDEXES = [
        'users' => ['idx_username', 'idx_email'],
        'user_meta' => ['idx_user_id'],
        'roles' => ['idx_name'],
        'pages' => ['idx_slug'],
        'cache' => ['idx_key'],
        'login_attempts' => ['idx_ip'],
        'plugins' => ['idx_slug'],
        'theme_customizations' => ['idx_theme_slug'],
        'subscription_plans' => ['idx_slug'],
        'user_groups' => ['idx_slug'],
        'user_group_members' => ['idx_user_id'],
        'subscription_usage' => ['idx_user_id'],
        'post_categories' => ['idx_slug'],
        'posts' => ['idx_slug', 'idx_status'],
        'orders' => ['idx_order_number'],
        'blocked_ips' => ['idx_ip'],
        'page_views' => ['idx_date'],
        'mail_queue' => ['idx_status'],
        'favorites' => ['idx_user_id'],
        'notifications' => ['idx_user_id'],
        'post_tags' => ['idx_slug'],
        'post_tag_rel' => ['idx_post_id'],
        'post_category_rel' => ['idx_post_id'],
        'security_log' => ['idx_ip'],
    ];

    private function dropRedundantIndexes(): void
    {
        foreach (self::REDUNDANT_INDEXES as $tableName => $indexNames) {
            $table = $this->prefix . $tableName;
            if (preg_match('/^[a-zA-Z0-9_]+$/', $table) !== 1) {
                continue;
            }

            $indexes = $this->loadIndexes($table);
            foreach ($indexNames as $name) {
                if (!isset($indexes[$name]) || !$this->isIndexCoveredByAnother($name, $indexes)) {
                    continue;
                }

                try {
                    $this->db->getPdo()->exec("ALTER TABLE {$table} DROP INDEX `{$name}`");
                    unset($indexes[$name]);
                } catch (\Throwable $e) {
                    error_log(sprintf(
                        'SchemaManager::dropRedundantIndexes(%s.%s) failed: %s',
                        $table,
                        $name,
                        $this->sanitizeDiagnosticText($e->getMessage())
                    ));
                }
            }
        }
    }

    /**
     * @param array<string, array{columns: list<string>, unique: bool, partial: bool, btree: bool}> $indexes
     */
    private function isIndexCoveredByAnother(string $name, array $indexes): bool
    {
        $candidate = $indexes[$name];
        if ($candidate['partial'] || !$candidate['btree'] || $candidate['unique'] || $candidate['columns'] === []) {
            return false;
        }

        $count = count($candidate['columns']);
        foreach ($indexes as $otherName => $other) {
            if ($otherName === $name || $other['partial'] || !$other['btree']) {
                continue;
            }

            if (count($other['columns']) >= $count && array_slice($other['columns'], 0, $count) === $candidate['columns']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, array{columns: list<string>, unique: bool, partial: bool, btree: bool}>
     */
    private function loadIndexes(string $table): array
    {
        $indexes = [];

        try {
            $stmt = $this->db->getPdo()->query("SHOW INDEX FROM {$table}");
            $rows = $stmt instanceof \PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (\Throwable) {
            return [];
        }

        usort($rows, static fn (array $a, array $b): int => [(string) $a['Key_name'], (int) $a['Seq_in_index']] <=> [(string) $b['Key_name'], (int) $b['Seq_in_index']]);
        foreach ($rows as $row) {
            $key = (string) ($row['Key_name'] ?? '');
            if ($key === '') {
                continue;
            }

            $indexes[$key] ??= ['columns' => [], 'unique' => (int) ($row['Non_unique'] ?? 1) === 0, 'partial' => false, 'btree' => true];
            $indexes[$key]['columns'][] = strtolower((string) ($row['Column_name'] ?? ''));
            if (($row['Sub_part'] ?? null) !== null) {
                $indexes[$key]['partial'] = true;
            }
            if (strtoupper((string) ($row['Index_type'] ?? 'BTREE')) !== 'BTREE') {
                $indexes[$key]['btree'] = false;
            }
        }

        return $indexes;
    }

    /**
     * Neuinstallationen erhielten den UNIQUE-Key uq_user_meta nur über die v6-Migration,
     * die der Installer überspringt. Ohne ihn legt jedes `ON DUPLICATE KEY UPDATE`
     * (MFA-Secret, Backup-Codes, Profilfelder) eine weitere Zeile an, und Lesezugriffe
     * mit `LIMIT 1` liefern einen beliebigen – oft veralteten – Wert.
     */
    private function ensureUserMetaUniqueKey(): void
    {
        $table = $this->prefix . 'user_meta';

        try {
            $stmt = $this->db->getPdo()->query("SHOW INDEX FROM {$table} WHERE Key_name = 'uq_user_meta'");
            $exists = $stmt instanceof \PDOStatement && $stmt->fetch(\PDO::FETCH_ASSOC) !== false;
            if ($stmt instanceof \PDOStatement) {
                $stmt->closeCursor();
            }
            if ($exists) {
                return;
            }

            // Dubletten entfernen; der jüngste Eintrag (höchste ID) bleibt erhalten.
            $this->db->getPdo()->exec(
                "DELETE older FROM {$table} older
                 INNER JOIN {$table} newer
                    ON newer.user_id = older.user_id
                   AND newer.meta_key = older.meta_key
                   AND newer.id > older.id"
            );
            $this->db->getPdo()->exec("ALTER TABLE {$table} ADD UNIQUE KEY uq_user_meta (user_id, meta_key)");
        } catch (\Throwable $e) {
            error_log('SchemaManager::ensureUserMetaUniqueKey() failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
        }
    }

    private function ensureAuditLogRuntimeSchema(): void
    {
        $table = $this->prefix . 'audit_log';

        try {
            $this->db->query("ALTER TABLE {$table} MODIFY COLUMN severity ENUM('info','warning','error','critical') NOT NULL DEFAULT 'info'");
        } catch (\Throwable $e) {
            error_log('SchemaManager::ensureAuditLogRuntimeSchema() severity failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
        }
    }

    private function ensureOrdersRuntimeSchema(): void
    {
        $table = $this->prefix . 'orders';

        $this->ensureColumnExists(
            $table,
            'plan_id',
            "ALTER TABLE {$table} ADD COLUMN plan_id INT UNSIGNED DEFAULT NULL AFTER user_id"
        );
        $this->ensureColumnExists(
            $table,
            'customer_name',
            "ALTER TABLE {$table} ADD COLUMN customer_name VARCHAR(200) DEFAULT NULL AFTER plan_id"
        );
        $this->ensureColumnExists(
            $table,
            'customer_email',
            "ALTER TABLE {$table} ADD COLUMN customer_email VARCHAR(200) DEFAULT NULL AFTER customer_name"
        );
        $this->ensureColumnExists(
            $table,
            'amount',
            "ALTER TABLE {$table} ADD COLUMN amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER customer_email"
        );
        $this->ensureColumnExists(
            $table,
            'tax_amount',
            "ALTER TABLE {$table} ADD COLUMN tax_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER amount"
        );
        $this->ensureColumnExists(
            $table,
            'total_amount',
            "ALTER TABLE {$table} ADD COLUMN total_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER tax_amount"
        );
        $this->ensureColumnExists(
            $table,
            'currency',
            "ALTER TABLE {$table} ADD COLUMN currency VARCHAR(3) NOT NULL DEFAULT 'EUR' AFTER total_amount"
        );
        $this->ensureColumnExists(
            $table,
            'payment_method',
            "ALTER TABLE {$table} ADD COLUMN payment_method VARCHAR(50) DEFAULT NULL AFTER status"
        );
        $this->ensureColumnExists(
            $table,
            'billing_cycle',
            "ALTER TABLE {$table} ADD COLUMN billing_cycle VARCHAR(20) NOT NULL DEFAULT 'monthly' AFTER payment_method"
        );
        $this->ensureColumnExists(
            $table,
            'payment_ref',
            "ALTER TABLE {$table} ADD COLUMN payment_ref VARCHAR(200) DEFAULT NULL AFTER billing_cycle"
        );
        $this->ensureColumnExists(
            $table,
            'notes',
            "ALTER TABLE {$table} ADD COLUMN notes TEXT DEFAULT NULL AFTER payment_ref"
        );
        $this->ensureColumnExists(
            $table,
            'contact_data',
            "ALTER TABLE {$table} ADD COLUMN contact_data LONGTEXT DEFAULT NULL AFTER notes"
        );
        $this->ensureColumnExists(
            $table,
            'forename',
            "ALTER TABLE {$table} ADD COLUMN forename VARCHAR(100) DEFAULT NULL AFTER contact_data"
        );
        $this->ensureColumnExists(
            $table,
            'lastname',
            "ALTER TABLE {$table} ADD COLUMN lastname VARCHAR(100) DEFAULT NULL AFTER forename"
        );
        $this->ensureColumnExists(
            $table,
            'company',
            "ALTER TABLE {$table} ADD COLUMN company VARCHAR(100) DEFAULT NULL AFTER lastname"
        );
        $this->ensureColumnExists(
            $table,
            'email',
            "ALTER TABLE {$table} ADD COLUMN email VARCHAR(150) DEFAULT NULL AFTER company"
        );
        $this->ensureColumnExists(
            $table,
            'phone',
            "ALTER TABLE {$table} ADD COLUMN phone VARCHAR(50) DEFAULT NULL AFTER email"
        );
        $this->ensureColumnExists(
            $table,
            'street',
            "ALTER TABLE {$table} ADD COLUMN street VARCHAR(255) DEFAULT NULL AFTER phone"
        );
        $this->ensureColumnExists(
            $table,
            'zip',
            "ALTER TABLE {$table} ADD COLUMN zip VARCHAR(20) DEFAULT NULL AFTER street"
        );
        $this->ensureColumnExists(
            $table,
            'city',
            "ALTER TABLE {$table} ADD COLUMN city VARCHAR(100) DEFAULT NULL AFTER zip"
        );
        $this->ensureColumnExists(
            $table,
            'country',
            "ALTER TABLE {$table} ADD COLUMN country VARCHAR(100) DEFAULT NULL AFTER city"
        );

        try {
            $this->db->query("ALTER TABLE {$table} MODIFY COLUMN status VARCHAR(20) NOT NULL DEFAULT 'pending'");
        } catch (\Throwable $e) {
            error_log('SchemaManager::ensureOrdersRuntimeSchema() status failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
        }
    }

    private function sanitizeDiagnosticText(string $value, int $maxLength = 500): string
    {
        $value = preg_replace('/([?&](?:token|csrf_token|nonce|key|secret|password|pass)=)[^&\s]+/i', '$1***', $value) ?? $value;
        $value = preg_replace('/\b(Bearer\s+)[A-Za-z0-9._~+\/-]+=*/i', '$1***', $value) ?? $value;
        $value = preg_replace('/(password|passwd|secret|token|credential|api[_-]?key)(\s*[=:]\s*)\S+/i', '$1$2***', $value) ?? $value;
        $value = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '');

        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength, 'UTF-8') : substr($value, 0, $maxLength);
    }

    /**
     * Führt ein ALTER TABLE nur aus, wenn die Spalte fehlt.
     */
    /**
     * v25: Tabellen der Core-Funktionen (FEATURE_TABLES) und das „Geplante Datum“ des Redaktionskalenders –
     * auch für Installationen, die v25 vor dieser Änderung erreicht haben.
     */
    private function ensureFeatureSchema(): void
    {
        $queries = self::getSchemaQueries($this->prefix, $this->charset);
        foreach (array_merge(self::FEATURE_TABLES, self::FEATURE_TABLES_V26, self::FEATURE_TABLES_V27, self::FEATURE_TABLES_V28, self::FEATURE_TABLES_V29, self::FEATURE_TABLES_V30, self::FEATURE_TABLES_V31, self::FEATURE_TABLES_V32, self::FEATURE_TABLES_V33, self::FEATURE_TABLES_V34, self::FEATURE_TABLES_V35, self::FEATURE_TABLES_V37, self::FEATURE_TABLES_V38) as $table) {
            if (!isset($queries[$table])) {
                continue;
            }
            try {
                $this->db->getPdo()->exec($queries[$table]);
            } catch (\Throwable $e) {
                error_log(sprintf('SchemaManager::ensureFeatureSchema(%s) failed: %s', $table, $this->sanitizeDiagnosticText($e->getMessage())));
            }
        }

        // v26: Passwort-Alter (PasswordPolicyService) und User-Verification-Flag der Passkeys (MFA-Zwang).
        $this->ensureColumnExists(
            $this->prefix . 'users',
            'password_changed_at',
            "ALTER TABLE {$this->prefix}users ADD COLUMN password_changed_at DATETIME NULL DEFAULT NULL"
        );
        $this->ensureColumnExists(
            $this->prefix . 'passkey_credentials',
            'user_verified',
            "ALTER TABLE {$this->prefix}passkey_credentials ADD COLUMN user_verified TINYINT(1) NULL DEFAULT NULL"
        );

        // v26: posts.publish/pages.publish werden ab 4.1.0 geprüft – Rollen, die heute veröffentlichen, behalten das Recht.
        try {
            if (function_exists('cms_ensure_role_permissions_table')) {
                cms_ensure_role_permissions_table($this->db);
            } else {
                \CMS\Services\Community\Support\CommunityCapabilities::ensurePermissionsTable($this->db);
            }
            \CMS\Services\Content\ContentWorkflow::migrateCapabilities($this->db);
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::ensureFeatureSchema(capabilities) failed: %s', $this->sanitizeDiagnosticText($e->getMessage())));
        }

        // v27: Bündelung von Benachrichtigungen (Community: „3 neue Antworten in …“): Gruppenschlüssel und Zähler an der
        // Core-Tabelle notifications. Definition wie im CREATE (mit Kommentar) und wie im MigrationManager
        // (REQUIRED_COLUMN_DEFINITIONS); der Index kommt mit den übrigen aus REQUIRED_INDEXES am Ende dieser Methode.
        $notificationColumns = [];
        foreach (self::REQUIRED_COLUMN_DEFINITIONS['notifications'] as $column => $definition) {
            $notificationColumns[$column] = "ALTER TABLE {$this->prefix}notifications ADD COLUMN {$column} {$definition}";
            $this->ensureColumnExists($this->prefix . 'notifications', $column, $notificationColumns[$column]);
        }
        $this->alignColumnDefinitions($this->prefix . 'notifications', $notificationColumns);

        // v27, nach PR #1 ergänzt (vor dem Release 4.2.0 ohne neue Marke, HANDOFF §2 Nr. 5, 6 und 9): Neuinstallation und Update
        // von v26 erhalten Spalte und Indizes über die CREATE-Definition, Entwicklungsinstallationen aus PR #1 hier (die Indizes an
        // community_topics über REQUIRED_INDEXES am Ende dieser Methode).
        $this->ensureColumnExists(
            $this->prefix . 'community_badges',
            'description_en',
            "ALTER TABLE {$this->prefix}community_badges ADD COLUMN description_en VARCHAR(255) NULL AFTER description"
        );

        // 4.2.0: Löschmodus „Beiträge löschen“ der DSGVO-Löschung (CommunityPrivacy::erase()); Neuinstallation über das CREATE.
        $this->ensureColumnExists(
            $this->prefix . 'community_posts',
            'deleted_at',
            "ALTER TABLE {$this->prefix}community_posts ADD COLUMN deleted_at DATETIME NULL AFTER ip_hash"
        );

        // v27 (capabilities_v27): Rechte `community.*` und die Standardrolle „moderator“, einmalig (Marker in settings).
        try {
            \CMS\Services\Community\Support\CommunityCapabilities::migrate($this->db);
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::ensureFeatureSchema(capabilities_v27) failed: %s', $this->sanitizeDiagnosticText($e->getMessage())));
        }

        // v28 (capabilities_v28): Recht `manage_alerts` und Übernahme von `security_alerts.last_sent`, einmalig (Marker in settings).
        try {
            \CMS\Services\Alerts\AlertSchema::migrate($this->db);
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::ensureFeatureSchema(capabilities_v28) failed: %s', $this->sanitizeDiagnosticText($e->getMessage())));
        }

        // v29 (4.3.6): Sortierspalte der Schlagwort-Zuordnungen (Tag-Archiv und Tag-Feed, PERF-18). Angehängt wie im CREATE;
        // auf MySQL 8 und MariaDB ab 10.3 ohne Tabellenumbau. Befüllt wird sie über SchemaV29 (Marke schema_v29_tag_sort_at).
        $this->ensureColumnExists(
            $this->prefix . 'post_tag_rel',
            'sort_at',
            "ALTER TABLE {$this->prefix}post_tag_rel ADD COLUMN sort_at DATETIME DEFAULT NULL"
        );

        // v30 (4.4.0, V44-01): Werte der eigenen Felder am Inhalt und in seinen Revisionen.
        foreach (self::CUSTOM_FIELD_VALUE_TABLES as $valueTable) {
            $this->ensureColumnExists(
                $this->prefix . $valueTable,
                'custom_fields_json',
                "ALTER TABLE {$this->prefix}{$valueTable} ADD COLUMN custom_fields_json LONGTEXT DEFAULT NULL"
            );
        }

        // v30 (4.4.0, V44-09): nur für Installationen mit einem Zwischenstand von 4.4.0; sonst kommen die Spalten aus dem CREATE.
        foreach (['settings_json' => 'TEXT DEFAULT NULL AFTER options_json', 'parent_id' => 'INT UNSIGNED DEFAULT NULL AFTER settings_json'] as $column => $definition) {
            $this->ensureColumnExists($this->prefix . 'custom_fields', $column, "ALTER TABLE {$this->prefix}custom_fields ADD COLUMN {$column} {$definition}");
        }

        // v31 (4.5.0): Quelle einer Version, Sprache und Arbeitsfassung am Vorschau-Link; große Tabellen erst im Datenbank-Update.
        try {
            foreach (\CMS\Services\Schema\SchemaV31::migrate($this->db, false) as $column => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log(sprintf('SchemaManager::ensureFeatureSchema(%s) failed: %s', $column, $this->sanitizeDiagnosticText(substr($outcome, 8))));
                }
            }
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::ensureFeatureSchema(schema_v31) failed: %s', $this->sanitizeDiagnosticText($e->getMessage())));
        }

        // v32 (4.5.1): Die Tabellen stehen oben in der Liste; hier nur Spalten, die einer vorhandenen Tabelle fehlen.
        try {
            foreach (\CMS\Services\Schema\SchemaV32::migrate($this->db, false) as $column => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log(sprintf('SchemaManager::ensureFeatureSchema(%s) failed: %s', $column, $this->sanitizeDiagnosticText(substr($outcome, 8))));
                }
            }
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::ensureFeatureSchema(schema_v32) failed: %s', $this->sanitizeDiagnosticText($e->getMessage())));
        }
        // v33 (4.5.2): ebenso nur Spalten, die einer vorhandenen Tabelle fehlen.
        try {
            foreach (\CMS\Services\Schema\SchemaV33::migrate($this->db, false) as $column => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log(sprintf('SchemaManager::ensureFeatureSchema(%s) failed: %s', $column, $this->sanitizeDiagnosticText(substr($outcome, 8))));
                }
            }
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::ensureFeatureSchema(schema_v33) failed: %s', $this->sanitizeDiagnosticText($e->getMessage())));
        }
        // v34 (4.5.3): Bildtexte und Bildquelle am Download, Bild einer Kategorie; dazu wie v33.
        try {
            foreach (\CMS\Services\Schema\SchemaV34::migrate($this->db, false) as $column => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log(sprintf('SchemaManager::ensureFeatureSchema(%s) failed: %s', $column, $this->sanitizeDiagnosticText(substr($outcome, 8))));
                }
            }
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::ensureFeatureSchema(schema_v34) failed: %s', $this->sanitizeDiagnosticText($e->getMessage())));
        }
        // v35 (4.5.4): wie v33, dazu Reste gelöschter Konten und Inhalte nach dem Einspielen einer älteren Sicherung.
        try {
            foreach (\CMS\Services\Schema\SchemaV35::migrate($this->db, false) as $column => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log(sprintf('SchemaManager::ensureFeatureSchema(%s) failed: %s', $column, $this->sanitizeDiagnosticText(substr($outcome, 8))));
                }
            }
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::ensureFeatureSchema(schema_v35) failed: %s', $this->sanitizeDiagnosticText($e->getMessage())));
        }
        // v36 (4.6.0): Format, Regelstand und XML-Datei der E-Rechnung an invoices, dazu der Index der Rechnungsliste.
        try {
            foreach (\CMS\Services\Schema\SchemaV36::migrate($this->db, false) as $element => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log(sprintf('SchemaManager::ensureFeatureSchema(%s) failed: %s', $element, $this->sanitizeDiagnosticText(substr($outcome, 8))));
                }
            }
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::ensureFeatureSchema(schema_v36) failed: %s', $this->sanitizeDiagnosticText($e->getMessage())));
        }
        // v37 (4.6.1): access_rule_id an den Inhalten, Reste nach dem Einspielen einer älteren Sicherung, Merker der Regeln.
        try {
            foreach (\CMS\Services\Schema\SchemaV37::migrate($this->db, false) as $element => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log(sprintf('SchemaManager::ensureFeatureSchema(%s) failed: %s', $element, $this->sanitizeDiagnosticText(substr($outcome, 8))));
                }
            }
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::ensureFeatureSchema(schema_v37) failed: %s', $this->sanitizeDiagnosticText($e->getMessage())));
        }
        // v38 (4.6.2): Zeitangabe an den Inhalten, Beginn und Pause der Abos, Testtage; Testphasen ohne Konto nach einer älteren Sicherung.
        try {
            foreach (\CMS\Services\Schema\SchemaV38::migrate($this->db, false) as $element => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log(sprintf('SchemaManager::ensureFeatureSchema(%s) failed: %s', $element, $this->sanitizeDiagnosticText(substr($outcome, 8))));
                }
            }
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::ensureFeatureSchema(schema_v38) failed: %s', $this->sanitizeDiagnosticText($e->getMessage())));
        }
        // Eine aus dem früheren Plugin übernommene Tabelle bekommt content_text erst durch NewsletterInstaller, samt dieser Spalte.
        if ($this->db->columnExists($this->prefix . 'newsletter_campaigns', 'content_text')) {
            $this->ensureColumnExists(
                $this->prefix . 'newsletter_campaigns',
                'digest_json',
                "ALTER TABLE {$this->prefix}newsletter_campaigns ADD COLUMN digest_json TEXT NULL AFTER content_text"
            );
        }
        // Layout und Akzentfarbe der Kampagne; ältere Ausgaben stellt NewsletterInstaller auf „Klar“.
        if ($this->db->columnExists($this->prefix . 'newsletter_campaigns', 'is_public')) {
            foreach (['layout' => 'VARCHAR(40) NOT NULL DEFAULT \'\' AFTER is_public', 'accent' => 'VARCHAR(7) NOT NULL DEFAULT \'\' AFTER layout'] as $column => $definition) {
                $this->ensureColumnExists($this->prefix . 'newsletter_campaigns', $column, "ALTER TABLE {$this->prefix}newsletter_campaigns ADD COLUMN {$column} {$definition}");
            }
        }

        // v26: Zahlungsanbieter (PaymentService, Bereich 5a).
        $paymentColumns = [
            'orders' => ['provider' => 'VARCHAR(20) DEFAULT NULL', 'provider_checkout_id' => 'VARCHAR(255) DEFAULT NULL', 'paid_at' => 'DATETIME DEFAULT NULL'],
            'user_subscriptions' => ['provider' => 'VARCHAR(20) DEFAULT NULL', 'provider_subscription_id' => 'VARCHAR(255) DEFAULT NULL', 'current_period_end' => 'DATETIME DEFAULT NULL'],
        ];
        $paymentIndexes = ['orders' => ['idx_provider_checkout', '(provider, provider_checkout_id)'], 'user_subscriptions' => ['idx_provider_sub', '(provider, provider_subscription_id)']];
        foreach ($paymentColumns as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $this->ensureColumnExists($this->prefix . $table, $column, "ALTER TABLE {$this->prefix}{$table} ADD COLUMN {$column} {$definition}");
            }
            [$indexName, $indexColumns] = $paymentIndexes[$table];
            if (!isset($this->loadIndexes($this->prefix . $table)[$indexName])) {
                try {
                    $this->db->getPdo()->exec("ALTER TABLE {$this->prefix}{$table} ADD INDEX {$indexName} {$indexColumns}");
                } catch (\Throwable $e) {
                    error_log(sprintf('SchemaManager::ensureFeatureSchema(%s.%s) failed: %s', $table, $indexName, $this->sanitizeDiagnosticText($e->getMessage())));
                }
            }
        }

        // v25: Wer hat eine Seitenrevision ausgelöst? (Übersicht „Letzte Änderungen“)
        $this->ensureColumnExists(
            $this->prefix . 'page_revisions',
            'created_by',
            "ALTER TABLE {$this->prefix}page_revisions ADD COLUMN created_by INT UNSIGNED DEFAULT NULL AFTER page_meta_json"
        );

        // v26: Ablauf- und Prüfdaten (ContentExpiryService, Bereich 3c).
        foreach (['posts' => 'status', 'pages' => 'status', 'kb_entries' => 'is_active'] as $table => $liveColumn) {
            foreach (['expires_at', 'review_due_at', 'expiry_notified_at', 'review_notified_at'] as $column) {
                $this->ensureColumnExists(
                    $this->prefix . $table,
                    $column,
                    "ALTER TABLE {$this->prefix}{$table} ADD COLUMN {$column} DATETIME DEFAULT NULL"
                );
            }
            $indexes = $this->loadIndexes($this->prefix . $table);
            $indexNames = $table === 'kb_entries' ? ['idx_kb_expires', 'idx_kb_review_due'] : ['idx_expires', 'idx_review_due'];
            foreach ([$indexNames[0] => "({$liveColumn}, expires_at)", $indexNames[1] => '(review_due_at)'] as $name => $columns) {
                if (!isset($indexes[$name])) {
                    try {
                        $this->db->getPdo()->exec("ALTER TABLE {$this->prefix}{$table} ADD INDEX {$name} {$columns}");
                    } catch (\Throwable $e) {
                        error_log(sprintf('SchemaManager::ensureFeatureSchema(%s.%s) failed: %s', $table, $name, $this->sanitizeDiagnosticText($e->getMessage())));
                    }
                }
            }
        }

        foreach (['posts', 'pages'] as $table) {
            $this->ensureColumnExists(
                $this->prefix . $table,
                'planned_at',
                "ALTER TABLE {$this->prefix}{$table} ADD COLUMN planned_at DATETIME DEFAULT NULL"
            );
            if (!isset($this->loadIndexes($this->prefix . $table)['idx_planned_at'])) {
                try {
                    $this->db->getPdo()->exec("ALTER TABLE {$this->prefix}{$table} ADD INDEX idx_planned_at (planned_at)");
                } catch (\Throwable $e) {
                    error_log(sprintf('SchemaManager::ensureFeatureSchema(%s.planned_at) failed: %s', $table, $this->sanitizeDiagnosticText($e->getMessage())));
                }
            }
        }

        // Indizes aus REQUIRED_INDEXES für jede Tabelle dort (fehlende Tabelle: nichts zu tun), nach allen Spaltennachträgen
        // dieser Methode, damit auch ein Index auf einer eben nachgetragenen Spalte entsteht. Ein neuer Eintrag in REQUIRED_INDEXES
        // braucht hier keinen eigenen Aufruf (HANDOFF §2 Nr. 5).
        foreach (array_keys(self::REQUIRED_INDEXES) as $tableName) {
            $this->ensureRequiredIndexes($tableName);
        }

        // v29 (4.3.6): einmalige Datenübernahmen (published_at, Legacy-Schlagwörter, sort_at, Besucherschlüssel). Hier wie bei der
        // automatischen Migration nur für kleine Tabellen (Neuinstallation setzt so alle Marken); große holt das Datenbank-Update nach.
        try {
            foreach (\CMS\Services\Schema\SchemaV29::migrate($this->db, false) as $marker => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log(sprintf('SchemaManager::ensureFeatureSchema(%s) failed: %s', $marker, $this->sanitizeDiagnosticText(substr($outcome, 8))));
                }
            }
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::ensureFeatureSchema(schema_v29) failed: %s', $this->sanitizeDiagnosticText($e->getMessage())));
        }

        // v30 (4.4.0, V44-05): Veröffentlichungszeiten als DATETIME, nach den Übernahmen von v29 (sie schreiben noch Zeitpunkte).
        try {
            foreach (\CMS\Services\Schema\SchemaV30::migrate($this->db, false) as $column => $outcome) {
                if (str_starts_with($outcome, 'failed')) {
                    error_log(sprintf('SchemaManager::ensureFeatureSchema(%s) failed: %s', $column, $this->sanitizeDiagnosticText(substr($outcome, 8))));
                }
            }
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::ensureFeatureSchema(schema_v30) failed: %s', $this->sanitizeDiagnosticText($e->getMessage())));
        }
    }

    /**
     * v25: Papierkorb (TrashProvider) – vorheriger Status, Original-Slugs, Zeitpunkt und Benutzer. Hub-Sites (site_tables)
     * haben keinen Status, dort markiert trashed_at den Papierkorb. Ergänzt Spalten und Index auch bei
     * Installationen, die v25 vor dieser Änderung erreicht haben.
     */
    private function ensureTrashColumns(): void
    {
        foreach (['posts', 'pages', 'site_tables'] as $table) {
            if ($table !== 'site_tables') {
                $this->ensureColumnExists(
                    $this->prefix . $table,
                    'previous_status',
                    "ALTER TABLE {$this->prefix}{$table} ADD COLUMN previous_status VARCHAR(20) DEFAULT NULL"
                );
                // Slug-Freigabe im Papierkorb: Original-Slugs, Länge wie slug/slug_en der Tabelle.
                $slugLength = $table === 'pages' ? 200 : 255;
                foreach (['trash_slug', 'trash_slug_en'] as $column) {
                    $this->ensureColumnExists(
                        $this->prefix . $table,
                        $column,
                        "ALTER TABLE {$this->prefix}{$table} ADD COLUMN {$column} VARCHAR({$slugLength}) DEFAULT NULL"
                    );
                }
            }
            $this->ensureColumnExists(
                $this->prefix . $table,
                'trashed_at',
                "ALTER TABLE {$this->prefix}{$table} ADD COLUMN trashed_at DATETIME DEFAULT NULL"
            );
            $this->ensureColumnExists(
                $this->prefix . $table,
                'trashed_by',
                "ALTER TABLE {$this->prefix}{$table} ADD COLUMN trashed_by INT UNSIGNED DEFAULT NULL"
            );
            if (!isset($this->loadIndexes($this->prefix . $table)['idx_trashed_at'])) {
                try {
                    $this->db->getPdo()->exec("ALTER TABLE {$this->prefix}{$table} ADD INDEX idx_trashed_at (trashed_at)");
                } catch (\Throwable $e) {
                    error_log(sprintf('SchemaManager::ensureTrashColumns(%s) failed: %s', $table, $this->sanitizeDiagnosticText($e->getMessage())));
                }
            }
        }
    }

    /**
     * Spalten, die der Code abfragt, die aber kein Schemaweg anlegte: Beginn einer Sitzung (Ø-Sitzungsdauer in
     * Dashboard und Analytics) und das Kennzeichen „hervorgehoben“ der Abo-Pakete.
     */
    private function ensureReferencedColumns(): void
    {
        $this->ensureColumnExists(
            $this->prefix . 'sessions',
            'created_at',
            "ALTER TABLE {$this->prefix}sessions ADD COLUMN created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP"
        );
        $this->ensureColumnExists(
            $this->prefix . 'subscription_plans',
            'is_featured',
            "ALTER TABLE {$this->prefix}subscription_plans ADD COLUMN is_featured TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active"
        );
    }

    /**
     * Beitragsstatus „private“: Die Spalte war ein ENUM ohne diesen Wert, der Editor bietet ihn aber an.
     * Stellt Bestandsinstallationen auf VARCHAR(20) um (wie bei den Seiten) und setzt Beiträge, deren Status
     * ohne Strict-Mode leer gespeichert wurde, auf Entwurf zurück.
     */
    private function ensurePostStatusColumn(): void
    {
        $table = $this->prefix . 'posts';

        try {
            $stmt = $this->db->getPdo()->query("SHOW COLUMNS FROM {$table} LIKE 'status'");
            $column = $stmt instanceof \PDOStatement ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
            if (!is_array($column) || !self::postStatusColumnNeedsWidening((string) ($column['Type'] ?? ''))) {
                return;
            }

            $this->db->getPdo()->exec("ALTER TABLE {$table} MODIFY COLUMN status VARCHAR(20) NOT NULL DEFAULT 'draft'");
            $this->db->getPdo()->exec("UPDATE {$table} SET status = 'draft' WHERE status = ''");
        } catch (\Throwable $e) {
            error_log('SchemaManager::ensurePostStatusColumn() failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
        }
    }

    /**
     * FUN-410-44: Schlagwörter in Beiträgen und Revisionen als TEXT (bisher VARCHAR(500)): Beim Wiederherstellen
     * einer Revision entstand sonst ein abgeschnittenes Schlagwort, und die übrigen gingen verloren.
     */
    private function ensureTagsTextColumns(): void
    {
        foreach (['posts' => "COMMENT 'Kommagetrennte Tags'", 'post_revisions' => 'DEFAULT NULL'] as $table => $suffix) {
            try {
                $stmt = $this->db->getPdo()->query("SHOW COLUMNS FROM {$this->prefix}{$table} LIKE 'tags'");
                $column = $stmt instanceof \PDOStatement ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
                if (is_array($column) && str_starts_with(strtolower((string) ($column['Type'] ?? '')), 'varchar')) {
                    $this->db->getPdo()->exec("ALTER TABLE {$this->prefix}{$table} MODIFY COLUMN tags TEXT {$suffix}");
                }
            } catch (\Throwable $e) {
                error_log('SchemaManager::ensureTagsTextColumns() failed: ' . $this->sanitizeDiagnosticText($e->getMessage()));
            }
        }
    }

    /**
     * true, wenn der Spaltentyp ein ENUM ist, das den Beitragsstatus „private“ nicht kennt.
     */
    public static function postStatusColumnNeedsWidening(string $columnType): bool
    {
        $columnType = strtolower(trim($columnType));

        return str_starts_with($columnType, 'enum(') && !str_contains($columnType, "'private'");
    }

    /**
     * Gleicht vorhandene Spalten an ihre Definition an, wenn Kommentar oder Kollation abweichen (`MODIFY COLUMN` mit der
     * Definition aus dem `ADD COLUMN`; die Position bleibt). Anlass: Entwicklungsinstallationen, die v27 mit dem Stand von
     * PR #1 erreicht haben, tragen `notifications.group_key`/`event_count` ohne Kommentar, `group_key` mit der Kollation der
     * Tabelle (aus 4.0.0 die Standardkollation des Servers). Typ, NULL und Default sind dort gleich. Ein zweiter Lauf findet
     * keine Abweichung und ändert nichts.
     *
     * @param array<string, string> $alterSqls Spalte => "ALTER TABLE <tabelle> ADD COLUMN <spalte> <definition>"
     */
    private function alignColumnDefinitions(string $table, array $alterSqls): void
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $table) || $alterSqls === []) {
            return;
        }

        try {
            $stmt = $this->db->getPdo()->query("SHOW FULL COLUMNS FROM {$table}");
            $rows = $stmt instanceof \PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::alignColumnDefinitions(%s) failed: %s', $table, $this->sanitizeDiagnosticText($e->getMessage())));
            return;
        }

        foreach ($rows as $row) {
            $column = (string) ($row['Field'] ?? '');
            $alterSql = $alterSqls[$column] ?? '';
            $expectedPrefix = 'ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ';
            if ($alterSql === '' || !str_starts_with($alterSql, $expectedPrefix)) {
                continue;
            }

            $definition = substr($alterSql, strlen($expectedPrefix));
            $expected = self::columnDefinitionAttributes($definition);
            if ((string) ($row['Comment'] ?? '') === $expected['comment'] && ($expected['collation'] === null || (string) ($row['Collation'] ?? '') === $expected['collation'])) {
                continue;
            }

            try {
                $this->db->getPdo()->exec('ALTER TABLE ' . $table . ' MODIFY COLUMN ' . $column . ' ' . $definition);
            } catch (\Throwable $e) {
                error_log(sprintf('SchemaManager::alignColumnDefinitions(%s.%s) failed: %s', $table, $column, $this->sanitizeDiagnosticText($e->getMessage())));
            }
        }
    }

    /**
     * Kommentar und Kollation einer Spaltendefinition (`… COLLATE <kollation> … COMMENT '<text>'`). Ohne `COLLATE` ist die
     * Kollation `null`: Es gilt die der Tabelle, verglichen wird dann nur der Kommentar (alignColumnDefinitions(),
     * DatabaseUpdateRunner::missingSchemaElements()).
     *
     * @return array{comment: string, collation: string|null}
     */
    public static function columnDefinitionAttributes(string $definition): array
    {
        return [
            'comment' => preg_match("/ COMMENT '([^']*)'$/", $definition, $match) === 1 ? $match[1] : '',
            'collation' => preg_match('/ COLLATE (\w+)/', $definition, $match) === 1 ? $match[1] : null,
        ];
    }

    /**
     * Legt die Indizes einer Tabelle aus REQUIRED_INDEXES an. Ein gleichnamiger Index mit anderen Spalten (Entwicklungsstand)
     * wird in derselben Anweisung ersetzt (`DROP INDEX …, ADD INDEX …`). Fehlt die Tabelle, geschieht nichts. Fehler werden
     * protokolliert; die Laufzeit-Flag wird trotzdem geschrieben, das Datenbank-Update meldet den Index dann als fehlend
     * (`index:<tabelle>.<name>`) und holt ihn nach.
     */
    private function ensureRequiredIndexes(string $tableName): void
    {
        $table = $this->prefix . $tableName;
        if (preg_match('/^[a-zA-Z0-9_]+$/', $table) !== 1) {
            return;
        }

        $existing = $this->loadIndexes($table);
        if ($existing === []) {
            return;
        }

        foreach (self::REQUIRED_INDEXES[$tableName] ?? [] as $name => $columns) {
            if (($existing[$name]['columns'] ?? null) === $columns) {
                continue;
            }
            // v29: Indizes auf großen Tabellen nicht im Web-Request aufbauen (SchemaV29::DEFERRED_INDEXES); das Datenbank-Update holt
            // sie nach, bis dahin meldet die Integritätsprüfung sie als fehlend.
            if (!\CMS\Services\Schema\SchemaV29::mayBuildIndexInRequest($this->db, $tableName, $name)) {
                continue;
            }

            $replace = isset($existing[$name]) ? "DROP INDEX {$name}, " : '';
            try {
                $this->db->getPdo()->exec("ALTER TABLE {$table} {$replace}ADD INDEX {$name} (" . self::indexColumnsSql($tableName, $name, $columns) . ')');
            } catch (\Throwable $e) {
                // 1072: Die Spalte fehlt noch (große Tabelle, aufgeschoben). Die Integritätsprüfung meldet sie, der Index folgt ihr.
                if ($e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1072) {
                    continue;
                }
                error_log(sprintf('SchemaManager::ensureFeatureSchema(%s.%s) failed: %s', $tableName, $name, $this->sanitizeDiagnosticText($e->getMessage())));
            }
        }
    }

    private function ensureColumnExists(string $table, string $column, string $alterSql): void
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $table) || !preg_match('/^[a-zA-Z0-9_]+$/', $column)) {
            return;
        }

        $expectedPrefix = 'ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ';
        if (!str_starts_with($alterSql, $expectedPrefix)) {
            return;
        }

        try {
            if (!$this->db->columnExists($table, $column)) {
                $this->db->query($alterSql);
            }
        } catch (\Throwable $e) {
            error_log(sprintf('SchemaManager::ensureColumnExists(%s.%s) failed: %s', $table, $column, $this->sanitizeDiagnosticText($e->getMessage())));
        }
    }
}
}
