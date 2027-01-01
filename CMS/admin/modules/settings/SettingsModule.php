<?php
declare(strict_types=1);

/**
 * Allgemeine Einstellungen-Modul
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\AuditLogger;
use CMS\CacheManager;
use CMS\Database;
use CMS\Services\Content\Approval\ApprovalRunService;
use CMS\Services\Content\Approval\ApprovalSettings;
use CMS\Services\Content\Approval\ApprovalStages;
use CMS\Services\Content\Approval\PublishGate;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftRepository;
use CMS\Services\Content\Drafts\DraftFields;
use CMS\Services\EditorJs\EditorDefaults;
use CMS\Services\MailService;
use CMS\Services\MarketplaceEndpoints;
use CMS\Services\UserService;

class SettingsModule
{
    private Database $db;
    private string $prefix;
    /** @var array<string,bool> */
    private array $tableExistsCache = [];
    /** @var array<string,bool> */
    private array $columnExistsCache = [];

    private const MAX_AUDIT_STRING_LENGTH = 240;
    /** Anzahl aufbewahrter Kopien config/app.backup-*.php (enthalten Zugangsdaten). */
    private const CONFIG_BACKUP_KEEP = 5;

    /** @var array<int,array{table:string,column:string}> */
    private const URL_MIGRATION_TARGETS = [
        ['table' => 'settings', 'column' => 'option_value'],
        ['table' => 'user_meta', 'column' => 'meta_value'],
        ['table' => 'pages', 'column' => 'content'],
        ['table' => 'pages', 'column' => 'content_en'],
        ['table' => 'pages', 'column' => 'featured_image'],
        ['table' => 'pages', 'column' => 'meta_description'],
        ['table' => 'posts', 'column' => 'content'],
        ['table' => 'posts', 'column' => 'content_en'],
        ['table' => 'posts', 'column' => 'excerpt'],
        ['table' => 'posts', 'column' => 'excerpt_en'],
        ['table' => 'posts', 'column' => 'featured_image'],
        ['table' => 'posts', 'column' => 'meta_description'],
        ['table' => 'pages', 'column' => 'custom_fields_json'],
        ['table' => 'posts', 'column' => 'custom_fields_json'],
        ['table' => 'content_entries', 'column' => 'content'],
        ['table' => 'content_entries', 'column' => 'content_en'],
        ['table' => 'content_entries', 'column' => 'excerpt'],
        ['table' => 'content_entries', 'column' => 'excerpt_en'],
        ['table' => 'content_entries', 'column' => 'featured_image'],
        ['table' => 'content_entries', 'column' => 'custom_fields_json'],
        ['table' => 'downloads_items', 'column' => 'custom_fields_json'],
        ['table' => 'kb_entries', 'column' => 'custom_fields_json'],
        ['table' => 'downloads_items', 'column' => 'summary'],
        ['table' => 'downloads_items', 'column' => 'description'],
        ['table' => 'downloads_items', 'column' => 'cover_media'],
        ['table' => 'downloads_images', 'column' => 'path'],
        ['table' => 'downloads_terms', 'column' => 'image_media'],
        ['table' => 'downloads_items', 'column' => 'external_links'],
        ['table' => 'kb_entries', 'column' => 'excerpt'],
        ['table' => 'kb_entries', 'column' => 'content'],
        ['table' => 'kb_entries', 'column' => 'content_details'],
        ['table' => 'kb_entries', 'column' => 'content_benefits'],
        ['table' => 'kb_entries', 'column' => 'content_practice'],
        ['table' => 'kb_entries', 'column' => 'content_notes'],
        ['table' => 'kb_entries', 'column' => 'content_license'],
        ['table' => 'kb_entries', 'column' => 'content_conclusion'],
        ['table' => 'kb_entries', 'column' => 'content_links'],
        ['table' => 'content_translations', 'column' => 'content_json'],
        ['table' => 'content_translations', 'column' => 'excerpt'],
        ['table' => 'content_translations', 'column' => 'meta_json'],
        ['table' => 'reusable_blocks', 'column' => 'content'],
        ['table' => 'landing_sections', 'column' => 'data'],
        ['table' => 'plugins', 'column' => 'settings'],
        ['table' => 'plugin_meta', 'column' => 'meta_value'],
        ['table' => 'theme_customizations', 'column' => 'setting_value'],
        ['table' => 'site_tables', 'column' => 'description'],
        ['table' => 'site_tables', 'column' => 'columns_json'],
        ['table' => 'site_tables', 'column' => 'rows_json'],
        ['table' => 'site_tables', 'column' => 'settings_json'],
        ['table' => 'redirect_rules', 'column' => 'target_url'],
        ['table' => 'redirect_rules', 'column' => 'source_path'],
        ['table' => 'messages', 'column' => 'body'],
        ['table' => 'comments', 'column' => 'content'],
        ['table' => 'activity_log', 'column' => 'description'],
        ['table' => 'activity_log', 'column' => 'metadata'],
        ['table' => 'audit_log', 'column' => 'description'],
        ['table' => 'audit_log', 'column' => 'metadata'],
        ['table' => 'mail_log', 'column' => 'error_message'],
        ['table' => 'mail_log', 'column' => 'meta'],
        ['table' => 'mail_queue', 'column' => 'body'],
        ['table' => 'mail_queue', 'column' => 'headers'],
        ['table' => 'mail_queue', 'column' => 'attachment_path'],
        ['table' => 'mail_queue', 'column' => 'last_error'],
    ];

    private const SETTINGS_KEYS = [
        'site_name', 'site_description', 'site_url', 'site_logo', 'site_favicon', 'admin_email',
        'language', 'timezone', 'date_format', 'time_format',
        'posts_per_page', 'comments_enabled',
        'maintenance_mode', 'maintenance_message',
        'robots_txt', 'marketplace_enabled',
        // Audit 4.2.0 (AP-13.3, INFO-2): Kontaktangaben, gelesen von Kontaktseite, Formular-Mailer und Community.
        'contact_email', 'contact_email_display', 'contact_phone', 'contact_address', 'contact_hours',
        'plugin_registry_url', 'theme_marketplace_url', 'core_update_url',
        'theme_registry_url', 'plugin_marketplace_base_url',
        'marketplace_public_url', 'marketplace_submit_url',
        'setting_editor_type', EditorDefaults::SETTING, 'setting_page_default_status',
        'setting_post_default_status', 'setting_page_editor_width',
        'setting_post_editor_width', 'setting_post_permalink_structure',
        'setting_post_permalink_custom', 'setting_content_review_second_person', PublishGate::SETTING_DRAFT_REQUIRED, ApprovalSettings::SETTING_OVERDUE_DAYS,
        'setting_content_expiry_action', 'setting_content_review_interval', 'setting_content_expiry_response',
        'routing.category_base_de', 'routing.category_base_en',
        'routing.tag_base_de', 'routing.tag_base_en',
    ];

    private const CONTENT_SETTINGS_KEYS = [
        'setting_editor_type',
        EditorDefaults::SETTING,
        'setting_page_default_status',
        'setting_post_default_status',
        'setting_page_editor_width',
        'setting_post_editor_width',
        'setting_post_permalink_structure',
        'setting_post_permalink_custom',
        'setting_content_review_second_person',
        PublishGate::SETTING_DRAFT_REQUIRED,
        ApprovalSettings::SETTING_OVERDUE_DAYS,
        'setting_content_expiry_action',
        'setting_content_review_interval',
        'setting_content_expiry_response',
        'routing.category_base_de',
        'routing.category_base_en',
        'routing.tag_base_de',
        'routing.tag_base_en',
    ];

    private const ARCHIVE_BASE_DEFAULTS = [
        'category' => [
            'de' => 'kategorie',
            'en' => 'category',
        ],
        'tag' => [
            'de' => 'tag',
            'en' => 'tag',
        ],
    ];

    private const LANGUAGES = [
        'de' => 'Deutsch',
        'en' => 'English',
        'fr' => 'Français',
        'es' => 'Español',
        'it' => 'Italiano',
        'nl' => 'Nederlands',
        'pl' => 'Polski',
        'pt' => 'Português',
    ];

    public function __construct()
    {
        $this->db     = Database::instance();
        $this->prefix = $this->db->getPrefix();
    }

    /**
     * Alle Einstellungen laden
     */
    public function getData(): array
    {
        $settings = $this->loadSettings();
        $config = $this->parseExistingConfig();
        $postPermalinkStructure = class_exists('\CMS\Services\PermalinkService')
            ? \CMS\Services\PermalinkService::normalizePostStructure((string)($settings['setting_post_permalink_structure'] ?? ''))
            : '/blog/%postname%';
        $postPermalinkPreset = class_exists('\CMS\Services\PermalinkService')
            ? \CMS\Services\PermalinkService::inferPostStructurePreset($postPermalinkStructure)
            : 'blog';
        $postPermalinkCustom = trim((string)($settings['setting_post_permalink_custom'] ?? ''));
        if ($postPermalinkPreset !== 'custom' && $postPermalinkCustom === '') {
            $postPermalinkCustom = $postPermalinkStructure;
        }

        $categoryBaseDe = $this->getArchiveBaseSetting($settings, 'category', 'de');
        $categoryBaseEn = $this->getArchiveBaseSetting($settings, 'category', 'en');
        $tagBaseDe = $this->getArchiveBaseSetting($settings, 'tag', 'de');
        $tagBaseEn = $this->getArchiveBaseSetting($settings, 'tag', 'en');

        $editorType = (string)($settings['setting_editor_type'] ?? 'editorjs');
        if (!in_array($editorType, ['editorjs', 'suneditor'], true)) {
            $editorType = 'editorjs';
        }

        $pageDefaultStatus = (string)($settings['setting_page_default_status'] ?? 'draft');
        if (!in_array($pageDefaultStatus, ['draft', 'published', 'private'], true)) {
            $pageDefaultStatus = 'draft';
        }

        $postDefaultStatus = (string)($settings['setting_post_default_status'] ?? 'draft');
        if (!in_array($postDefaultStatus, ['draft', 'published'], true)) {
            $postDefaultStatus = 'draft';
        }

        $marketplaceEndpoints = MarketplaceEndpoints::resolve($settings);

        return [
            'settings'  => [
                'site_name'            => $settings['site_name'] ?? (defined('SITE_NAME') ? SITE_NAME : ''),
                'site_description'     => $settings['site_description'] ?? '',
                'site_url'             => $settings['site_url'] ?? (defined('SITE_URL') ? SITE_URL : ''),
                'runtime_site_url'     => $config['site_url'] ?? (defined('SITE_URL') ? SITE_URL : ''),
                'site_logo'            => $settings['site_logo'] ?? '',
                'site_favicon'         => $settings['site_favicon'] ?? '',
                'admin_email'          => $settings['admin_email'] ?? '',
                'language'             => $settings['language'] ?? 'de',
                'timezone'             => $settings['timezone'] ?? 'Europe/Berlin',
                'date_format'          => $settings['date_format'] ?? 'long',
                'time_format'          => $settings['time_format'] ?? 'H:i',
                'posts_per_page'       => $settings['posts_per_page'] ?? '10',
                'comments_enabled'     => ($settings['comments_enabled'] ?? '1') === '1',
                'maintenance_mode'     => ($settings['maintenance_mode'] ?? '0') === '1',
                'maintenance_message'  => $settings['maintenance_message'] ?? 'Die Website wird gerade gewartet.',
                'robots_txt'           => $settings['robots_txt'] ?? '',
                'marketplace_enabled'  => ($settings['marketplace_enabled'] ?? '1') === '1',
                'contact_email'        => $settings['contact_email'] ?? '',
                'contact_email_display' => $settings['contact_email_display'] ?? '',
                'contact_phone'        => $settings['contact_phone'] ?? '',
                'contact_address'      => $settings['contact_address'] ?? '',
                'contact_hours'        => $settings['contact_hours'] ?? '',
                'marketplace_public_url' => $marketplaceEndpoints['marketplace_public_url'],
                'plugin_registry_url'  => $marketplaceEndpoints['plugin_registry_url'],
                'theme_registry_url'   => $marketplaceEndpoints['theme_registry_url'],
                'plugin_marketplace_base_url' => $marketplaceEndpoints['plugin_marketplace_base_url'],
                'theme_marketplace_url'=> $marketplaceEndpoints['theme_marketplace_url'],
                'marketplace_submit_url' => $marketplaceEndpoints['marketplace_submit_url'],
                'core_update_url'      => $marketplaceEndpoints['core_update_url'],
                'editor_type'          => $editorType,
                'page_default_status'  => $pageDefaultStatus,
                'post_default_status'  => $postDefaultStatus,
                'content_review_second_person' => ($settings['setting_content_review_second_person'] ?? '0') === '1',
                'content_draft_required' => ($settings[PublishGate::SETTING_DRAFT_REQUIRED] ?? '0') === '1',
                'content_approval_overdue_days' => self::overdueDays($settings[ApprovalSettings::SETTING_OVERDUE_DAYS] ?? null),
                'content_expiry_action' => \CMS\Services\Content\ContentExpiryService::normalizeAction((string) ($settings['setting_content_expiry_action'] ?? 'draft')),
                'content_review_interval' => \CMS\Services\Content\ContentExpiryService::normalizeInterval($settings['setting_content_review_interval'] ?? 12),
                'content_expiry_response' => ($settings['setting_content_expiry_response'] ?? '404') === '410' ? '410' : '404',
                'page_editor_width'    => (string)max(320, min(1600, (int)($settings['setting_page_editor_width'] ?? 1050))),
                'post_editor_width'    => (string)max(320, min(1600, (int)($settings['setting_post_editor_width'] ?? 750))),
                'post_permalink_structure' => $postPermalinkStructure,
                'post_permalink_preset'    => $postPermalinkPreset,
                'post_permalink_custom'    => $postPermalinkCustom,
                'post_permalink_example'   => class_exists('\CMS\Services\PermalinkService')
                    ? \CMS\Services\PermalinkService::buildExamplePath($postPermalinkStructure)
                    : '/blog/beispielbeitrag',
                'category_base_de'     => $categoryBaseDe,
                'category_base_en'     => $categoryBaseEn,
                'tag_base_de'          => $tagBaseDe,
                'tag_base_en'          => $tagBaseEn,
            ],
            'mail'      => $this->getMailData($settings),
            'timezones' => \DateTimeZone::listIdentifiers(),
            'languages' => self::LANGUAGES,
        ];
    }

    private static function overdueDays(mixed $value): int
    {
        $days = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => ApprovalSettings::MAX_OVERDUE_DAYS]]);

        return $days === false ? ApprovalSettings::DEFAULT_OVERDUE_DAYS : $days;
    }

    /**
     * Freigabestufen für den Reiter „Beiträge & Sites“ (4.5.1); ohne die Tabellen leer.
     *
     * @param array{type?: string, stages?: list<array<string, mixed>>} $rejected abgelehnte Eingaben
     * @return array{types: array<string, array{label: string, stages: list<array<string, mixed>>, warnings: list<string>, open: bool}>, roles: array<string, string>}
     */
    public function approvalStages(array $rejected = []): array
    {
        $types = [];
        foreach (ApprovalRunService::available() ? array_keys(ContentWorkflow::tables()) : [] as $type) {
            $shown = ($rejected['type'] ?? '') === $type;
            $types[$type] = [
                'label' => ContentWorkflow::typeLabel($type),
                'stages' => $shown ? $rejected['stages'] ?? [] : ApprovalStages::of($type),
                'warnings' => ApprovalStages::warnings($type),
                'open' => $shown,
            ];
        }

        return ['types' => $types, 'roles' => $types !== [] ? UserService::getInstance()->getAvailableRoles() : []];
    }

    /**
     * Freigabestufen eines Typs speichern. Stufen ohne Namen, Rollen und mit einer Freigabe gelten als leer; ohne Stufe ist die Freigabe aus.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed> bei Ablehnung mit `approval` für das Formular
     */
    public function saveApprovalStages(array $post): array
    {
        $type = is_string($post['approval_type'] ?? null) ? $post['approval_type'] : '';
        $stages = [];
        foreach (array_slice(is_array($post['stages'] ?? null) ? $post['stages'] : [], 0, ApprovalStages::MAX_STAGES, true) as $stage) {
            $stage = is_array($stage) ? $stage : [];
            $entry = [
                'name' => is_string($stage['name'] ?? null) ? trim($stage['name']) : '',
                'roles' => array_values(array_filter(is_array($stage['roles'] ?? null) ? $stage['roles'] : [], is_string(...))),
                'min_approvals' => is_scalar($stage['min_approvals'] ?? null) ? (int) $stage['min_approvals'] : 1,
            ];
            if ($entry['name'] !== '' || $entry['roles'] !== []) {
                $stages[] = $entry;
            }
        }
        try {
            $result = ApprovalStages::save($type, $stages, (int) (\CMS\Auth::getCurrentUser()->id ?? 0));
        } catch (\Throwable $e) {
            \CMS\Logger::instance()->withChannel('admin.settings')->error('Freigabestufen konnten nicht gespeichert werden.', ['type' => $type, 'exception' => $e->getMessage()]);
            $result = ['success' => false, 'error' => ApprovalStages::text('failed')];
        }
        if (!$result['success']) {
            return $result + ['approval' => ['type' => $type, 'stages' => $stages]];
        }
        $warnings = ApprovalStages::warnings($type);

        return ['success' => true, 'message' => trim(($result['message'] ?? ApprovalStages::text('stages_unchanged')) . ' ' . implode(' ', $warnings))] + ($warnings !== [] ? ['type' => 'warning'] : []);
    }

    /**
     * Einstellungen speichern
     */
    public function saveSettings(array $post): array
    {
        // Logo und Favicon im Verwendungsindex der Medien (läuft am Ende der Anfrage, 4.4.6).
        \CMS\Services\Media\Usage\SiteReferenceExtractor::refreshLater(\CMS\Services\Media\Usage\SiteReferenceExtractor::SETTINGS);
        try {
            $existingConfig = $this->parseExistingConfig();
            if ($existingConfig === false) {
                return ['success' => false, 'error' => 'Die zentrale Konfigurationsdatei konnte nicht gelesen werden.'];
            }

            $isContentSettingsSave = ($post['tab'] ?? '') === 'content'
                || array_key_exists('post_permalink_preset', $post);
            $permalinkPreset = (string)($post['post_permalink_preset'] ?? 'blog');
            $permalinkCustom = trim((string)($post['post_permalink_custom'] ?? ''));
            $permalinkStructure = match ($permalinkPreset) {
                'dated' => class_exists('\CMS\Services\PermalinkService') ? \CMS\Services\PermalinkService::PRESET_DATED : '/%year%/%monthnum%/%day%/%postname%',
                'slug' => class_exists('\CMS\Services\PermalinkService') ? \CMS\Services\PermalinkService::PRESET_SLUG : '/%postname%',
                'year' => class_exists('\CMS\Services\PermalinkService') ? \CMS\Services\PermalinkService::PRESET_YEAR : '/%year%/%postname%',
                'custom' => $permalinkCustom,
                default => class_exists('\CMS\Services\PermalinkService') ? \CMS\Services\PermalinkService::PRESET_BLOG : '/blog/%postname%',
            };

            // 4.4.4: unbekannte Platzhalter ablehnen; `%category%` wurde sonst still zum festen Wort „category“.
            $unknownTokens = $permalinkPreset === 'custom' ? \CMS\Services\PermalinkService::unknownPlaceholders($permalinkCustom) : [];
            if ($unknownTokens !== []) {
                return $this->buildValidationFailure(
                    'Die Beitrags-URL-Struktur enthält unbekannte Platzhalter: ' . implode(', ', $unknownTokens) . '. Nichts wurde gespeichert.',
                    ['post_permalink_custom'],
                    ['Erlaubte Platzhalter sind %year%, %monthnum%, %day% und %postname%.']
                );
            }

            if (class_exists('\CMS\Services\PermalinkService')) {
                $permalinkStructure = \CMS\Services\PermalinkService::normalizePostStructure($permalinkStructure);
            }

            if ($permalinkPreset === 'custom' && $permalinkCustom === '') {
                return $this->buildValidationFailure(
                    'Bitte eine benutzerdefinierte Beitrags-URL-Struktur angeben.',
                    ['post_permalink_custom'],
                    [
                        'Nutze z. B. /wissen/%postname% oder /%year%/%postname%.',
                        'Erlaubte Platzhalter sind %year%, %monthnum%, %day% und %postname%.',
                    ]
                );
            }

            $categoryBaseDe = $this->normalizeRouteBase(
                (string)($post['category_base_de'] ?? ''),
                self::ARCHIVE_BASE_DEFAULTS['category']['de']
            );
            $categoryBaseEn = $this->normalizeRouteBase(
                (string)($post['category_base_en'] ?? ''),
                self::ARCHIVE_BASE_DEFAULTS['category']['en']
            );
            $tagBaseDe = $this->normalizeRouteBase(
                (string)($post['tag_base_de'] ?? ''),
                self::ARCHIVE_BASE_DEFAULTS['tag']['de']
            );
            $tagBaseEn = $this->normalizeRouteBase(
                (string)($post['tag_base_en'] ?? ''),
                self::ARCHIVE_BASE_DEFAULTS['tag']['en']
            );

            if ($categoryBaseDe === $tagBaseDe) {
                return $this->buildValidationFailure(
                    'Die deutschen Slugs für Kategorie- und Tag-Archive müssen unterschiedlich sein.',
                    ['category_base_de', 'tag_base_de'],
                    [sprintf('Aktuell würden beide Archive unter /%s/... laufen.', $categoryBaseDe)]
                );
            }

            if ($categoryBaseEn === $tagBaseEn) {
                return $this->buildValidationFailure(
                    'Die englischen Slugs für Kategorie- und Tag-Archive müssen unterschiedlich sein.',
                    ['category_base_en', 'tag_base_en'],
                    [sprintf('Aktuell würden beide Archive unter /en/%s/... laufen.', $categoryBaseEn)]
                );
            }

            $editorType = (string)($post['editor_type'] ?? 'editorjs');
            if (!in_array($editorType, ['editorjs', 'suneditor'], true)) {
                $editorType = 'editorjs';
            }

            // 4.5.0: Voreinstellungen für den Block-Editor, auch bei ausgeblendetem Bereich mitgesendet.
            $editorDefaults = EditorDefaults::fromPost($isContentSettingsSave ? $post : []);
            if ($editorDefaults['errors'] !== []) {
                return $this->buildValidationFailure(
                    __('admin.settings.editor_defaults.error'),
                    array_keys($editorDefaults['errors']),
                    array_map(
                        static fn (string $field, string $error): string => __('admin.settings.editor_defaults.' . substr($field, 7)) . ': ' . $error,
                        array_keys($editorDefaults['errors']),
                        $editorDefaults['errors']
                    )
                );
            }

            $pageDefaultStatus = (string)($post['page_default_status'] ?? 'draft');
            if (!in_array($pageDefaultStatus, ['draft', 'published', 'private'], true)) {
                $pageDefaultStatus = 'draft';
            }

            $postDefaultStatus = (string)($post['post_default_status'] ?? 'draft');
            if (!in_array($postDefaultStatus, ['draft', 'published'], true)) {
                $postDefaultStatus = 'draft';
            }

            $siteLogo = $this->normalizeMediaReference((string)($post['site_logo'] ?? ''));

            $siteFavicon = $this->normalizeMediaReference((string)($post['site_favicon'] ?? ''));

            $settings = $this->loadSettings();
            // 4.4.4: Unbrauchbare Eingaben löschen keinen gültigen Wert mehr; die Meldung nennt die Felder.
            $rejected = new \CMS\Http\RejectedInput();
            $adminEmail = self::contactEmail($post['admin_email'] ?? '');
            $contactEmail = self::contactEmail($post['contact_email'] ?? '');
            $contactEmailDisplay = self::contactEmail($post['contact_email_display'] ?? '');
            if (!$isContentSettingsSave) {
                $siteLogo = $rejected->keep('Logo', $post['site_logo'] ?? '', $siteLogo, (string) ($settings['site_logo'] ?? ''));
                $siteFavicon = $rejected->keep('Favicon', $post['site_favicon'] ?? '', $siteFavicon, (string) ($settings['site_favicon'] ?? ''));
                $adminEmail = $rejected->keep('Admin-E-Mail', $post['admin_email'] ?? '', $adminEmail, (string) ($settings['admin_email'] ?? ''));
                $contactEmail = $rejected->keep('Kontakt-E-Mail', $post['contact_email'] ?? '', $contactEmail, (string) ($settings['contact_email'] ?? ''));
                $contactEmailDisplay = $rejected->keep('Angezeigte Kontakt-E-Mail', $post['contact_email_display'] ?? '', $contactEmailDisplay, (string) ($settings['contact_email_display'] ?? ''));
            }
            $storedSiteUrl = '';
            foreach ([
                (string)($settings['site_url'] ?? ''),
                (string)($existingConfig['site_url'] ?? ''),
                defined('SITE_URL') ? (string)SITE_URL : '',
            ] as $siteUrlCandidate) {
                $siteUrlCandidate = rtrim(filter_var(\CMS\Http\Client::asciiUrl($siteUrlCandidate), FILTER_SANITIZE_URL), '/');
                if ($siteUrlCandidate !== '' && filter_var($siteUrlCandidate, FILTER_VALIDATE_URL) !== false) {
                    $storedSiteUrl = $siteUrlCandidate;
                    break;
                }
            }
            $submittedSiteUrl = array_key_exists('site_url', $post)
                ? rtrim(filter_var(\CMS\Http\Client::asciiUrl((string)$post['site_url']), FILTER_SANITIZE_URL), '/')
                : $storedSiteUrl;
            $newSiteUrl = $isContentSettingsSave ? $storedSiteUrl : $submittedSiteUrl;
            if (!$isContentSettingsSave && ($newSiteUrl === '' || filter_var($newSiteUrl, FILTER_VALIDATE_URL) === false)) {
                return ['success' => false, 'error' => 'Bitte eine gültige Website-URL angeben.'];
            }

            $marketplaceEndpoints = MarketplaceEndpoints::resolve(
                MarketplaceEndpoints::resetDerivedPairs(array_intersect_key($post, MarketplaceEndpoints::DEFAULTS), $settings)
            );

            $values = [
                'site_name'            => trim(\CMS\PlainText::stripTags($post['site_name'] ?? '')),
                'site_title'           => trim(\CMS\PlainText::stripTags($post['site_name'] ?? '')),
                'site_description'     => trim(\CMS\PlainText::stripTags($post['site_description'] ?? '')),
                'site_url'             => $newSiteUrl,
                'site_logo'            => $siteLogo,
                'site_favicon'         => $siteFavicon,
                'admin_email'          => $adminEmail,
                'language'             => array_key_exists($post['language'] ?? 'de', self::LANGUAGES) ? ($post['language'] ?? 'de') : 'de',
                'timezone'             => is_string($post['timezone'] ?? null) && \CMS\Services\SiteTimeZone::isValid($post['timezone']) ? $post['timezone'] : (string) ($settings['timezone'] ?? 'Europe/Berlin'),
                'date_format'          => in_array($post['date_format'] ?? 'long', ['long', 'd.m.Y', 'Y-m-d', 'm/d/Y', 'd/m/Y'], true) ? ($post['date_format'] ?? 'long') : 'long',
                'time_format'          => in_array($post['time_format'] ?? 'H:i', ['H:i', 'H:i:s', 'g:i A'], true) ? ($post['time_format'] ?? 'H:i') : 'H:i',
                'posts_per_page'       => (string)$rejected->number('Beiträge pro Seite', $post['posts_per_page'] ?? null, 1, 100, (int)($settings['posts_per_page'] ?? 10)),
                'comments_enabled'     => !empty($post['comments_enabled']) ? '1' : '0',
                'maintenance_mode'     => !empty($post['maintenance_mode']) ? '1' : '0',
                'maintenance_message'  => trim(strip_tags($post['maintenance_message'] ?? '', '<p><strong><em><br>')),
                'robots_txt'           => \CMS\PlainText::stripTags($post['robots_txt'] ?? ''),
                'marketplace_enabled'  => !empty($post['marketplace_enabled']) ? '1' : '0',
                'contact_email'        => $contactEmail,
                'contact_email_display' => $contactEmailDisplay,
                'contact_phone'        => self::contactText($post['contact_phone'] ?? '', 60, false),
                'contact_address'      => self::contactText($post['contact_address'] ?? '', 500, true),
                'contact_hours'        => self::contactText($post['contact_hours'] ?? '', 500, true),
                'marketplace_public_url' => $marketplaceEndpoints['marketplace_public_url'],
                'plugin_registry_url'  => $marketplaceEndpoints['plugin_registry_url'],
                'theme_registry_url'   => $marketplaceEndpoints['theme_registry_url'],
                'plugin_marketplace_base_url' => $marketplaceEndpoints['plugin_marketplace_base_url'],
                'theme_marketplace_url' => $marketplaceEndpoints['theme_marketplace_url'],
                'marketplace_submit_url' => $marketplaceEndpoints['marketplace_submit_url'],
                'core_update_url'      => $marketplaceEndpoints['core_update_url'],
                'setting_editor_type' => $editorType,
                EditorDefaults::SETTING => EditorDefaults::encode($editorDefaults['values']),
                'setting_page_default_status' => $pageDefaultStatus,
                'setting_post_default_status' => $postDefaultStatus,
                // Nur das Inhalts-Formular trägt den Schalter; andere Formulare behalten den gespeicherten Wert.
                'setting_content_review_second_person' => $isContentSettingsSave
                    ? (!empty($post['content_review_second_person']) ? '1' : '0')
                    : (($settings['setting_content_review_second_person'] ?? '0') === '1' ? '1' : '0'),
                PublishGate::SETTING_DRAFT_REQUIRED => $isContentSettingsSave
                    ? (!empty($post['content_draft_required']) ? '1' : '0')
                    : (($settings[PublishGate::SETTING_DRAFT_REQUIRED] ?? '0') === '1' ? '1' : '0'),
                ApprovalSettings::SETTING_OVERDUE_DAYS => (string) self::overdueDays($isContentSettingsSave ? ($post['content_approval_overdue_days'] ?? $settings[ApprovalSettings::SETTING_OVERDUE_DAYS] ?? null) : ($settings[ApprovalSettings::SETTING_OVERDUE_DAYS] ?? null)),
                'setting_content_expiry_action' => \CMS\Services\Content\ContentExpiryService::normalizeAction((string) ($isContentSettingsSave ? ($post['content_expiry_action'] ?? 'draft') : ($settings['setting_content_expiry_action'] ?? 'draft'))),
                'setting_content_expiry_response' => ($isContentSettingsSave ? (string) ($post['content_expiry_response'] ?? '404') : (string) ($settings['setting_content_expiry_response'] ?? '404')) === '410' ? '410' : '404',
                'setting_content_review_interval' => (string) \CMS\Services\Content\ContentExpiryService::normalizeInterval($isContentSettingsSave ? ($post['content_review_interval'] ?? 12) : ($settings['setting_content_review_interval'] ?? 12)),
                'setting_page_editor_width' => (string)$rejected->number('Editorbreite für Seiten', $post['page_editor_width'] ?? null, 320, 1600, (int)($settings['setting_page_editor_width'] ?? 1050)),
                'setting_post_editor_width' => (string)$rejected->number('Editorbreite für Beiträge', $post['post_editor_width'] ?? null, 320, 1600, (int)($settings['setting_post_editor_width'] ?? 750)),
                'setting_post_permalink_structure' => $permalinkStructure,
                'setting_post_permalink_custom' => $permalinkPreset === 'custom' ? $permalinkCustom : '',
                'routing.category_base_de' => $categoryBaseDe,
                'routing.category_base_en' => $categoryBaseEn,
                'routing.tag_base_de' => $tagBaseDe,
                'routing.tag_base_en' => $tagBaseEn,
            ];

            $oldSiteUrl = rtrim((string)($existingConfig['site_url'] ?? ''), '/');
            $manualMigrationSource = rtrim((string) filter_var(\CMS\Http\Client::asciiUrl((string) ($post['migrate_from_site_url'] ?? '')), FILTER_SANITIZE_URL), '/');
            if ($manualMigrationSource !== '' && filter_var($manualMigrationSource, FILTER_VALIDATE_URL) === false) {
                return ['success' => false, 'error' => 'Die optionale alte Basis-URL für die Migration ist ungültig.'];
            }

            $migrationSourceUrl = $manualMigrationSource !== '' ? $manualMigrationSource : $oldSiteUrl;
            $shouldMigrateUrls = !$isContentSettingsSave
                && !empty($post['migrate_site_url_references'])
                && $migrationSourceUrl !== ''
                && $migrationSourceUrl !== $newSiteUrl;

            $configResult = $isContentSettingsSave
                ? true
                : $this->updateConfigFile($existingConfig, [
                    'site_name' => $values['site_name'],
                    'site_url' => $newSiteUrl,
                    'admin_email' => $values['admin_email'],
                    'debug_mode' => $existingConfig['debug_mode'] ?? (defined('CMS_DEBUG') && CMS_DEBUG ? 'true' : 'false'),
                ]);

            if ($configResult !== true) {
                return ['success' => false, 'error' => is_string($configResult) ? $configResult : 'Konfigurationsdatei konnte nicht aktualisiert werden.'];
            }

            $settingsToSave = $isContentSettingsSave
                ? array_intersect_key($values, array_fill_keys(self::CONTENT_SETTINGS_KEYS, true))
                // Das Formular „Allgemein“ trägt die Inhalts-Felder nicht; ihre Werte bleiben (4.5.0, vorher Rückfall auf die Vorgaben).
                : array_diff_key($values, array_fill_keys(self::CONTENT_SETTINGS_KEYS, true));
            $existingSettingNames = $this->loadExistingSettingNames(array_keys($settingsToSave));
            $robotsFileIsGenerated = !$isContentSettingsSave && \CMS\Services\SEO\AiCrawlerService::isGeneratedRobotsFile();

            foreach ($settingsToSave as $key => $value) {
                if (isset($existingSettingNames[$key])) {
                    $this->db->execute(
                        "UPDATE {$this->prefix}settings SET option_value = ? WHERE option_name = ?",
                        [$value, $key]
                    );
                } else {
                    $this->db->execute(
                        "INSERT INTO {$this->prefix}settings (option_name, option_value) VALUES (?, ?)",
                        [$key, $value]
                    );
                }
            }

            // Blockabstand und Forum-Links stehen in ausgelieferten Seiten.
            if (isset($settingsToSave[EditorDefaults::SETTING]) && $settingsToSave[EditorDefaults::SETTING] !== (string) ($settings[EditorDefaults::SETTING] ?? '')) {
                CacheManager::instance()->clear();
            }

            MarketplaceEndpoints::flush();
            $publicSeoFilesHint = $isContentSettingsSave ? '' : $this->refreshPublicSeoFiles(
                $storedSiteUrl !== $newSiteUrl,
                trim((string)($settings['robots_txt'] ?? '')) !== trim((string)$values['robots_txt']),
                $robotsFileIsGenerated,
                $newSiteUrl
            );

            $migrationSummary = null;
            if ($shouldMigrateUrls) {
                $migrationSummary = $this->migrateSiteUrls($migrationSourceUrl, $newSiteUrl);
            }

            $message = $isContentSettingsSave
                ? 'Einstellungen für Beiträge & Sites gespeichert.'
                    . ($permalinkPreset === 'custom' && trim($permalinkStructure, '/') !== trim($permalinkCustom, '/') ? ' Beitrags-URL-Struktur: ' . $permalinkStructure . '.' : '')
                : 'Einstellungen gespeichert. Runtime-URL aktualisiert auf ' . $newSiteUrl . '.';
            if (is_array($migrationSummary)) {
                $migrationSourceLabel = $migrationSourceUrl !== '' ? $migrationSourceUrl : $oldSiteUrl;
                $message .= sprintf(
                    ' Absolute URL-Verweise von %s migriert: %d Feld(er) aktualisiert, %d Datensatz/Durchlauf(e) betroffen.',
                    $migrationSourceLabel !== '' ? $migrationSourceLabel : 'der alten Basis-URL',
                    (int)($migrationSummary['columns_updated'] ?? 0),
                    (int)($migrationSummary['rows_affected'] ?? 0)
                );
            }

            $message .= $publicSeoFilesHint;

            AuditLogger::instance()->log(
                AuditLogger::CAT_SETTING,
                'settings.general.save',
                'Allgemeine Einstellungen gespeichert',
                'setting',
                null,
                [
                    'site_url' => $newSiteUrl,
                    'language' => $values['language'],
                    'timezone' => $values['timezone'],
                    'marketplace_enabled' => $values['marketplace_enabled'],
                    'url_migration' => $this->summarizeMigrationSummary($migrationSummary),
                ],
                'warning'
            );

            // FUN-410-02: Vier-Augen-Prinzip mit weniger als zwei Personen, die veröffentlichen dürfen, sperrt jede
            // neue Veröffentlichung (niemand darf eigene Inhalte freigeben).
            if ($isContentSettingsSave && $values['setting_content_review_second_person'] === '1' && $this->countPublishers() < 2) {
                $message .= ' Hinweis: Für „Veröffentlichung braucht eine zweite Person“ gibt es weniger als zwei aktive Konten mit Freigaberecht – neue Inhalte können dann nicht veröffentlicht werden.';
            }

            return $rejected->result($message);
        } catch (\Throwable $e) {
            AuditLogger::instance()->log(
                AuditLogger::CAT_SETTING,
                'settings.general.save_failed',
                'Speichern der allgemeinen Einstellungen fehlgeschlagen',
                'setting',
                null,
                ['exception' => $this->sanitizeExceptionMessage($e)],
                'error'
            );

            return ['success' => false, 'error' => 'Allgemeine Einstellungen konnten nicht gespeichert werden. Bitte Logs prüfen.'];
        }
    }

    /** Kontakt-E-Mail: gültige Adresse oder leer (leer = Rückfall der Leser auf die nächste Stufe). */
    public static function contactEmail(mixed $value): string
    {
        $email = trim(is_string($value) ? $value : '');

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '';
    }

    /** Kontakt-Text ohne HTML und Steuerzeichen, auf $max Zeichen begrenzt; Zeilenumbrüche nur, wenn mehrzeilig. */
    public static function contactText(mixed $value, int $max, bool $multiline): string
    {
        $text = \CMS\PlainText::stripTags(is_string($value) ? $value : '');
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // Leerraum zuerst zu Leerzeichen (einzeilig auch Zeilenumbrüche), danach übrige Steuerzeichen entfernen.
        $text = (string) preg_replace($multiline ? '/[^\S\n]+/u' : '/\s+/u', ' ', $text);
        $text = (string) preg_replace($multiline ? '/[^\P{C}\n]/u' : '/\p{C}/u', '', $text);

        return mb_substr(trim($text), 0, $max);
    }

    /** Voreinstellungen für den Block-Editor auf die Werkseinstellung; Inhalte und Editorwahl bleiben (4.5.0). */
    public function resetEditorDefaults(): array
    {
        $this->db->execute("DELETE FROM {$this->prefix}settings WHERE option_name = ?", [EditorDefaults::SETTING]);
        CacheManager::instance()->clear();
        AuditLogger::instance()->log(AuditLogger::CAT_SETTING, 'settings.editor_defaults.reset', 'Voreinstellungen für den Block-Editor zurückgesetzt', 'setting');

        return ['success' => true, 'message' => __('admin.settings.editor_defaults.reset_done')];
    }

    /**
     * @param list<string> $invalidFields
     * @param list<string> $details
     * @return array{success:false,error:string,invalid_fields:list<string>,details:list<string>}
     */
    private function buildValidationFailure(string $message, array $invalidFields = [], array $details = []): array
    {
        return [
            'success' => false,
            'error' => $message,
            'invalid_fields' => array_values(array_filter(array_map(
                static fn ($field): string => trim((string) $field),
                $invalidFields
            ), static fn (string $field): bool => $field !== '')),
            'details' => array_values(array_filter(array_map(
                static fn ($detail): string => trim((string) $detail),
                $details
            ), static fn (string $detail): bool => $detail !== '')),
        ];
    }

    public function runSiteUrlMigration(array $post): array
    {
        try {
            $existingConfig = $this->parseExistingConfig();
            if ($existingConfig === false) {
                return ['success' => false, 'error' => 'Die zentrale Konfigurationsdatei konnte nicht gelesen werden.'];
            }

            $settings = $this->loadSettings();
            $defaultTargetUrl = rtrim((string) ($settings['site_url'] ?? $existingConfig['site_url'] ?? (defined('SITE_URL') ? SITE_URL : '')), '/');
            $targetSiteUrl = rtrim((string) filter_var(\CMS\Http\Client::asciiUrl((string) ($post['site_url'] ?? $defaultTargetUrl)), FILTER_SANITIZE_URL), '/');

            if ($targetSiteUrl === '' || filter_var($targetSiteUrl, FILTER_VALIDATE_URL) === false) {
                return ['success' => false, 'error' => 'Bitte eine gültige Ziel-Website-URL angeben.'];
            }

            $manualMigrationSource = rtrim((string) filter_var(\CMS\Http\Client::asciiUrl((string) ($post['migrate_from_site_url'] ?? '')), FILTER_SANITIZE_URL), '/');
            if ($manualMigrationSource !== '' && filter_var($manualMigrationSource, FILTER_VALIDATE_URL) === false) {
                return ['success' => false, 'error' => 'Die optionale alte Basis-URL für die Migration ist ungültig.'];
            }

            $fallbackSourceUrl = rtrim((string) ($existingConfig['site_url'] ?? ''), '/');
            $migrationSourceUrl = $manualMigrationSource !== ''
                ? $manualMigrationSource
                : ($fallbackSourceUrl !== $targetSiteUrl ? $fallbackSourceUrl : '');

            if ($migrationSourceUrl === '') {
                return ['success' => false, 'error' => 'Bitte eine alte Basis-URL für die Nachmigration eintragen.'];
            }

            if ($migrationSourceUrl === $targetSiteUrl) {
                return ['success' => false, 'error' => 'Alte Basis-URL und Ziel-Website-URL dürfen nicht identisch sein.'];
            }

            $migrationSummary = $this->migrateSiteUrls($migrationSourceUrl, $targetSiteUrl);

            AuditLogger::instance()->log(
                AuditLogger::CAT_SETTING,
                'settings.site_url.migration',
                'URL-Nachmigration ausgeführt',
                'setting',
                null,
                [
                    'source_url' => $migrationSourceUrl,
                    'target_url' => $targetSiteUrl,
                    'summary' => $this->summarizeMigrationSummary($migrationSummary),
                ],
                'warning'
            );

            return [
                'success' => true,
                'message' => sprintf(
                    'URL-Nachmigration ausgeführt: Verweise von %s auf %s geprüft. %d Feld(er) aktualisiert, %d Datensatz/Durchlauf(e) betroffen.',
                    $migrationSourceUrl,
                    $targetSiteUrl,
                    (int) ($migrationSummary['columns_updated'] ?? 0),
                    (int) ($migrationSummary['rows_affected'] ?? 0)
                ),
            ];
        } catch (\Throwable $e) {
            AuditLogger::instance()->log(
                AuditLogger::CAT_SETTING,
                'settings.site_url.migration_failed',
                'URL-Nachmigration fehlgeschlagen',
                'setting',
                null,
                ['exception' => $this->sanitizeExceptionMessage($e)],
                'error'
            );

            return ['success' => false, 'error' => 'URL-Nachmigration fehlgeschlagen. Bitte Logs prüfen.'];
        }
    }

    /** @return array{columns_updated:int,rows_affected:int} */
    private function migrateSiteUrls(string $oldUrl, string $newUrl): array
    {
        $summary = ['columns_updated' => 0, 'rows_affected' => 0];
        $quotedOldUrl = $this->encodeUrlForJsonStorage($oldUrl);
        $quotedNewUrl = $this->encodeUrlForJsonStorage($newUrl);

        foreach ([...self::URL_MIGRATION_TARGETS, ['table' => 'reusable_blocks', 'column' => DraftFields::english('content')]] as $target) {
            $table = $target['table'];
            $column = $target['column'];

            if (!$this->tableExists($table) || !$this->columnExists($table, $column)) {
                continue;
            }

            $quotedTable = $this->quoteIdentifier($this->prefix . $table);
            $quotedColumn = $this->quoteIdentifier($column);

            $sql = "UPDATE {$quotedTable}
                    SET {$quotedColumn} = REPLACE(REPLACE({$quotedColumn}, ?, ?), ?, ?)
                    WHERE {$quotedColumn} LIKE ? OR {$quotedColumn} LIKE ?";
            $this->db->execute($sql, [
                $quotedOldUrl,
                $quotedNewUrl,
                $oldUrl,
                $newUrl,
                '%' . $quotedOldUrl . '%',
                '%' . $oldUrl . '%',
            ]);

            $affected = $this->extractAffectedRows();
            if ($affected > 0) {
                $summary['columns_updated']++;
                $summary['rows_affected'] += $affected;
            }
        }
        $drafts = $this->migrateDraftUrls([$quotedOldUrl => $quotedNewUrl, $oldUrl => $newUrl]);

        return $drafts === 0 ? $summary : ['columns_updated' => $summary['columns_updated'] + 1, 'rows_affected' => $summary['rows_affected'] + $drafts];
    }

    /**
     * Arbeitsfassungen (4.5.0): Fassung und Ausgangsstand zusammen, sonst meldete das Veröffentlichen einen Konflikt oder brächte die alte
     * Adresse zurück.
     *
     * @param array<string, string> $replace
     * @return int geänderte Fassungen
     */
    private function migrateDraftUrls(array $replace): int
    {
        if (!ContentDraftRepository::available($this->db)) {
            return 0;
        }
        $repository = new ContentDraftRepository($this->db);
        $rewrite = static function (string $value) use ($replace): array {
            $count = 0;

            return ['value' => str_replace(array_keys($replace), array_values($replace), $value, $count), 'count' => $count, 'leftover' => false];
        };
        $changed = 0;
        foreach ($this->db->get_col("SELECT id FROM {$this->prefix}content_drafts") ?: [] as $id) {
            // Speichert gerade jemand in dieselbe Fassung, gilt ein zweiter Versuch dem neuen Stand.
            $result = $repository->rewriteTexts((int) $id, $rewrite);
            $result = $result['leftover'] ? $repository->rewriteTexts((int) $id, $rewrite) : $result;
            $changed += $result['count'] > 0 ? 1 : 0;
        }

        return $changed;
    }

    private function extractAffectedRows(): int
    {
        try {
            $pdo = $this->db->getPdo();
            return (int) $pdo->query('SELECT ROW_COUNT()')->fetchColumn();
        } catch (\Throwable) {
            return 0;
        }
    }

    private function encodeUrlForJsonStorage(string $url): string
    {
        return str_replace('/', '\\/', $url);
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    private function columnExists(string $table, string $column): bool
    {
        $cacheKey = $table . '.' . $column;
        if (array_key_exists($cacheKey, $this->columnExistsCache)) {
            return $this->columnExistsCache[$cacheKey];
        }

        try {
            if (preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1 || preg_match('/^[A-Za-z0-9_]+$/', $column) !== 1) {
                $this->columnExistsCache[$cacheKey] = false;

                return false;
            }

            $exists = $this->db->get_var("SHOW COLUMNS FROM {$this->prefix}{$table} LIKE '{$column}'") !== null;
            $this->columnExistsCache[$cacheKey] = $exists;

            return $exists;
        } catch (\Throwable) {
            $this->columnExistsCache[$cacheKey] = false;

            return false;
        }
    }

    /** @return array<string,string>|false */
    private function parseExistingConfig(): array|bool
    {
        $configPath = ABSPATH . 'config/app.php';
        if (!is_file($configPath)) {
            return false;
        }

        $content = file_get_contents($configPath);
        if ($content === false) {
            return false;
        }

        $clean = static fn(string $value): string => str_contains($value, 'YOUR_') ? '' : trim($value);
        // Werte stehen PHP-escaped in der Datei (\' bzw. \\) – vor der Weiterverarbeitung zurückwandeln,
        // sonst werden sie beim Neuschreiben doppelt escaped.
        $unescape = static fn(string $value): string => (string) preg_replace('/\\\\([\\\\\'])/', '$1', $value);
        $config = [];

        if (preg_match("/define\('DB_HOST',\s*'((?:[^'\\\\]|\\\\.)+)'\);/", $content, $m)) {
            $config['db_host'] = $unescape($m[1]);
        }
        if (preg_match("/define\('DB_NAME',\s*'((?:[^'\\\\]|\\\\.)+)'\);/", $content, $m)) {
            $config['db_name'] = $clean($unescape($m[1]));
        }
        if (preg_match("/define\('DB_USER',\s*'((?:[^'\\\\]|\\\\.)+)'\);/", $content, $m)) {
            $config['db_user'] = $clean($unescape($m[1]));
        }
        if (preg_match("/define\('DB_PASS',\s*'((?:[^'\\\\]|\\\\.)+)'\);/", $content, $m)) {
            $config['db_pass'] = str_contains($unescape($m[1]), 'YOUR_') ? '' : $unescape($m[1]);
        }
        if (preg_match("/define\('DB_PREFIX',\s*'((?:[^'\\\\]|\\\\.)+)'\);/", $content, $m)) {
            $config['db_prefix'] = $unescape($m[1]) !== '' ? $unescape($m[1]) : 'cms_';
        }
        if (preg_match("/define\('SITE_NAME',\s*'((?:[^'\\\\]|\\\\.)*)'\);/", $content, $m)) {
            $config['site_name'] = $clean($unescape($m[1]));
        }
        if (preg_match("/define\('ADMIN_EMAIL',\s*'((?:[^'\\\\]|\\\\.)*)'\);/", $content, $m)) {
            $config['admin_email'] = $clean($unescape($m[1]));
        }
        if (preg_match("/define\('SITE_URL',\s*'((?:[^'\\\\]|\\\\.)*)'\);/", $content, $m)) {
            $config['site_url'] = $clean($unescape($m[1]));
        }
        if (preg_match("/define\('CMS_DEBUG',\s*(true|false)\);/", $content, $m)) {
            $config['debug_mode'] = $m[1];
        }
        if (preg_match("/define\('AUTH_KEY',\s*'((?:[^'\\\\]|\\\\.)*)'\);/", $content, $m)) {
            $config['auth_key'] = str_contains($unescape($m[1]), 'REPLACE_VIA_INSTALLER') ? '' : $unescape($m[1]);
        }
        if (preg_match("/define\('SECURE_AUTH_KEY',\s*'((?:[^'\\\\]|\\\\.)*)'\);/", $content, $m)) {
            $config['secure_auth_key'] = str_contains($unescape($m[1]), 'REPLACE_VIA_INSTALLER') ? '' : $unescape($m[1]);
        }
        if (preg_match("/define\('NONCE_KEY',\s*'((?:[^'\\\\]|\\\\.)*)'\);/", $content, $m)) {
            $config['nonce_key'] = str_contains($unescape($m[1]), 'REPLACE_VIA_INSTALLER') ? '' : $unescape($m[1]);
        }

        return (!empty($config['db_user']) && !empty($config['db_name'])) ? $config : false;
    }

    /** @param array<string,string> $existing
     *  @param array<string,string> $updates
     */
    private function updateConfigFile(array $existing, array $updates): bool|string
    {
        $data = [
            'created_at' => date('Y-m-d H:i:s'),
            'debug_mode' => $updates['debug_mode'] ?? $existing['debug_mode'] ?? 'false',
            'db_host' => $existing['db_host'] ?? '',
            'db_name' => $existing['db_name'] ?? '',
            'db_user' => $existing['db_user'] ?? '',
            'db_pass' => $existing['db_pass'] ?? '',
            'db_prefix' => $existing['db_prefix'] ?? 'cms_',
            'auth_key' => $existing['auth_key'] ?? '',
            'secure_auth_key' => $existing['secure_auth_key'] ?? '',
            'nonce_key' => $existing['nonce_key'] ?? '',
            'site_name' => $updates['site_name'] ?? ($existing['site_name'] ?? ''),
            'site_url' => $updates['site_url'] ?? ($existing['site_url'] ?? ''),
            'admin_email' => $updates['admin_email'] ?? ($existing['admin_email'] ?? ''),
        ];

        $configDir = ABSPATH . 'config';
        $configPath = $configDir . '/app.php';
        $htaccessPath = $configDir . '/.htaccess';

        if (!is_dir($configDir) && !mkdir($configDir, 0755, true) && !is_dir($configDir)) {
            return 'Fehler: config/-Verzeichnis konnte nicht erstellt werden.';
        }

        $htaccessContent = "# Auto-generated by CMS Installer (C-02)\n"
            . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order Deny,Allow\n    Deny from all\n</IfModule>\n";
        $currentHtaccess = is_file($htaccessPath) ? @file_get_contents($htaccessPath) : false;
        if ($currentHtaccess !== $htaccessContent && !$this->writeFileAtomically($htaccessPath, $htaccessContent)) {
            return 'Fehler: config/.htaccess konnte nicht geschrieben werden.';
        }

        $escape = static fn(string $value): string => str_replace(['\\', "'"], ['\\\\', "\\'"], $value);

        if (is_file($configPath)) {
            // Bevorzugt nur die verwalteten Werte in der bestehenden Datei ersetzen, damit manuell
            // gesetzte Konstanten (LDAP_*, JWT_*, SMTP_*, HTTPS/HSTS, Zeitzone …) erhalten bleiben.
            $existingContent = (string) @file_get_contents($configPath);
            $patched = $this->patchConfigContent($existingContent, $data, $escape);
            if ($patched !== null && $patched === $existingContent) {
                // Werte unverändert: weder schreiben noch eine weitere Kopie der Zugangsdaten anlegen.
                return true;
            }

            $this->backupConfigFile($configPath);

            if ($patched !== null) {
                $validationResult = $this->validateGeneratedPhpFile($patched, 'config/app.php');
                if ($validationResult === true) {
                    return $this->writeFileAtomically($configPath, $patched)
                        ? true
                        : 'Fehler: config/app.php konnte nicht geschrieben werden.';
                }
            }
        }

        // Schlüssel für gespeicherte Geheimnisse sowie Backup- und Privatspeicher-Pfad müssen erhalten
        // bleiben, sonst wären verschlüsselte Einstellungen, TOTP-Secrets, Backups und private Dateien
        // (geschützte Downloads, Formular-Uploads) nicht mehr lesbar.
        $preservedConstants = '';
        foreach (['CMS_ENCRYPTION_KEY', 'CMS_ENCRYPTION_KEYS_PREVIOUS', 'CMS_BACKUP_PATH', 'CMS_PRIVATE_PATH'] as $constant) {
            $value = defined($constant) ? constant($constant) : '';
            $value = is_array($value) ? implode(',', array_map('strval', $value)) : (is_scalar($value) ? (string) $value : '');
            $preservedConstants .= "defined('{$constant}') || define('{$constant}', '" . $escape($value) . "');\n";
        }

        // Von Hand gesetzter Unterordner: nicht auf „/“ zurücksetzen.
        $siteUrlPath = defined('SITE_URL_PATH') && (string) SITE_URL_PATH !== '' ? (string) SITE_URL_PATH : '/';

        $content = <<<PHP
<?php
/**
 * CMS Application Configuration
 *
 * Automatisch erstellt am {$data['created_at']}
 * C-01: Security-Keys via random_bytes() generiert – NICHT in VCS einchecken!
 * C-02: Konfiguration in config/ isoliert (via .htaccess geschützt)
 *
 * @package 365CMS
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);
}

define('CMS_DEBUG', {$data['debug_mode']});

define('DB_HOST',    '{$escape($data['db_host'])}');
define('DB_NAME',    '{$escape($data['db_name'])}');
define('DB_USER',    '{$escape($data['db_user'])}');
define('DB_PASS',    '{$escape($data['db_pass'])}');
define('DB_CHARSET', 'utf8mb4');
define('DB_PREFIX',  '{$escape($data['db_prefix'])}');

define('AUTH_KEY',        '{$escape($data['auth_key'])}');
define('SECURE_AUTH_KEY', '{$escape($data['secure_auth_key'])}');
define('NONCE_KEY',       '{$escape($data['nonce_key'])}');

define('SITE_NAME',    '{$escape($data['site_name'])}');
define('SITE_URL',     '{$escape(rtrim($data['site_url'], '/'))}');
define('ADMIN_EMAIL',  '{$escape($data['admin_email'])}');

require_once ABSPATH . 'core/Version.php';
define('CMS_VERSION',  \CMS\Version::CURRENT);

define('CORE_PATH',   ABSPATH . 'core/');
define('THEME_PATH',  ABSPATH . 'themes/');
define('PLUGIN_PATH', ABSPATH . 'plugins/');
define('UPLOAD_PATH', ABSPATH . 'uploads/');
define('ASSETS_PATH', ABSPATH . 'assets/');


\$cmsLogDir = ABSPATH . 'logs' . DIRECTORY_SEPARATOR;
if (!is_dir(\$cmsLogDir)) {
    @mkdir(\$cmsLogDir, 0755, true);
}

defined('LOG_PATH') || define('LOG_PATH', \$cmsLogDir);
defined('CMS_ERROR_LOG') || define('CMS_ERROR_LOG', rtrim(LOG_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'error.log');

define('SITE_URL_PATH', '{$escape($siteUrlPath)}');
define('ASSETS_URL',    SITE_URL . '/assets');
define('UPLOAD_URL',    SITE_URL . '/uploads');

define('DEFAULT_THEME',      'cms-default');
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOGIN_TIMEOUT',      300);
defined('CMS_HTTPS_REDIRECT_STRATEGY') || define('CMS_HTTPS_REDIRECT_STRATEGY', 'upstream');
defined('CMS_HSTS_MODE') || define('CMS_HSTS_MODE', 'https-only');
defined('CMS_HSTS_MAX_AGE') || define('CMS_HSTS_MAX_AGE', 31536000);

if (CMS_DEBUG) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
    ini_set('log_errors', '1');
    ini_set('error_log', CMS_ERROR_LOG);
} else {
    error_reporting(E_ALL);
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    ini_set('error_log', CMS_ERROR_LOG);
}

date_default_timezone_set('Europe/Berlin');

defined('LDAP_HOST')         || define('LDAP_HOST',         '');
defined('LDAP_PORT')         || define('LDAP_PORT',         389);
defined('LDAP_BASE_DN')      || define('LDAP_BASE_DN',      '');
defined('LDAP_USERNAME')     || define('LDAP_USERNAME',      '');
defined('LDAP_PASSWORD')     || define('LDAP_PASSWORD',      '');
defined('LDAP_USE_SSL')      || define('LDAP_USE_SSL',      false);
defined('LDAP_USE_TLS')      || define('LDAP_USE_TLS',      true);
defined('LDAP_FILTER')       || define('LDAP_FILTER',       '');
defined('LDAP_DEFAULT_ROLE') || define('LDAP_DEFAULT_ROLE', 'member');

defined('JWT_SECRET')        || define('JWT_SECRET',  '');
defined('JWT_TTL')           || define('JWT_TTL',     3600);
defined('JWT_ISSUER')        || define('JWT_ISSUER',  SITE_URL);

defined('SMTP_HOST')       || define('SMTP_HOST',       '');
defined('SMTP_PORT')       || define('SMTP_PORT',       587);
defined('SMTP_USER')       || define('SMTP_USER',       '');
defined('SMTP_PASS')       || define('SMTP_PASS',       '');
defined('SMTP_ENCRYPTION') || define('SMTP_ENCRYPTION', 'tls');
defined('SMTP_FROM_EMAIL') || define('SMTP_FROM_EMAIL', ADMIN_EMAIL);
defined('SMTP_FROM_NAME')  || define('SMTP_FROM_NAME',  SITE_NAME);

{$preservedConstants}
PHP;

        // Audit 4.3.6 UPD-03: Konstanten der bisherigen Datei, die die Ersatzvorlage nicht kennt (z. B.
        // CMS_UPDATE_TRUST_ANCHORS, CMS_UPDATE_SIGNATURE_MODE, CMS_LOCK_PATH), im Block „Eigene Konstanten“ übernehmen.
        if (is_file($configPath)) {
            $oldContent = (string) @file_get_contents($configPath);
            $merged = \CMS\ConfigCustomConstants::merge($oldContent, $content);
            if ($merged['error'] !== '') {
                return $merged['error'];
            }
            // Gegenprobe: Jede Konstante der bisherigen Datei muss in der neuen definiert sein, sonst nicht schreiben.
            $lost = \CMS\ConfigCustomConstants::missing($oldContent, $merged['content']);
            if ($lost !== []) {
                return \CMS\ConfigCustomConstants::lostMessage($lost);
            }
            $content = $merged['content'];
        }

        $validationResult = $this->validateGeneratedPhpFile($content, 'config/app.php');
        if ($validationResult !== true) {
            return $validationResult;
        }

        return $this->writeFileAtomically($configPath, $content)
            ? true
            : 'Fehler: config/app.php konnte nicht geschrieben werden.';
    }

    /**
     * Ersetzt SITE_NAME, SITE_URL, ADMIN_EMAIL und CMS_DEBUG direkt in einer bestehenden config/app.php.
     * Liefert null, wenn eine der Konstanten nicht genau einmal gefunden wird (dann Vorlage verwenden).
     *
     * @param array<string,string> $data
     */
    private function patchConfigContent(string $content, array $data, callable $escape): ?string
    {
        if ($content === '' || !str_starts_with(ltrim($content), '<?php')) {
            return null;
        }

        $stringConstants = [
            'SITE_NAME' => (string) $data['site_name'],
            'SITE_URL' => rtrim((string) $data['site_url'], '/'),
            'ADMIN_EMAIL' => (string) $data['admin_email'],
        ];

        foreach ($stringConstants as $constant => $value) {
            $pattern = "/define\\('" . $constant . "',(\\s*)'(?:[^'\\\\]|\\\\.)*'\\);/";
            $replacement = $escape($value);
            $count = 0;
            $content = (string) preg_replace_callback(
                $pattern,
                static fn(array $m): string => "define('" . $constant . "'," . $m[1] . "'" . $replacement . "');",
                $content,
                -1,
                $count
            );
            if ($count !== 1) {
                return null;
            }
        }

        $debug = ($data['debug_mode'] ?? 'false') === 'true' ? 'true' : 'false';
        $count = 0;
        $content = (string) preg_replace('/define\(\'CMS_DEBUG\',(\s*)(?:true|false)\);/', "define('CMS_DEBUG',\${1}" . $debug . ');', $content, -1, $count);

        return $count === 1 ? $content : null;
    }

    public function repairImportedSlugs(): array
    {
        try {
            $this->ensureImportItemsTable();

            if (class_exists('CMS_Importer_DB')) {
                \CMS_Importer_DB::create_tables();
            }

            if (!$this->tableExists('import_items')) {
                $importLogCount = $this->tableExists('import_log')
                    ? (int)($this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}import_log") ?? 0)
                    : 0;

                if ($importLogCount > 0) {
                    return [
                        'success' => false,
                        'error' => 'Es wurden Import-Logs gefunden, aber keine Einzel-Mappings in `import_items`. Bitte die betroffenen XML-Dateien einmal mit der aktuellen Importer-Version erneut importieren, damit die Original-Slugs für die Nachkorrektur gespeichert werden.',
                    ];
                }

                return ['success' => false, 'error' => 'Keine Import-Mappings gefunden. Bitte zuerst Inhalte mit dem WordPress-Importer importieren.'];
            }

            $mappingCount = (int)($this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}import_items") ?? 0);
            if ($mappingCount === 0) {
                $backfill = $this->backfillImportMappingsFromSources();
                $mappingCount = (int)($this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}import_items") ?? 0);

                if ($mappingCount > 0) {
                    // weiter unten normal mit den neu aufgebauten Mappings fortfahren
                } else {
                $importLogCount = $this->tableExists('import_log')
                    ? (int)($this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}import_log") ?? 0)
                    : 0;

                if ($importLogCount > 0) {
                    return [
                        'success' => false,
                        'error' => sprintf(
                            'Import-Logs sind vorhanden, aber `import_items` enthält noch keine nutzbaren Einträge. Ein automatischer Backfill hat %d Datei(en) geprüft und %d Mapping(s) aufgebaut, %d Treffer blieben uneindeutig oder fehlten. Bitte die betroffenen XML-Dateien mit der aktuellen Importer-Version erneut importieren, falls noch Inhalte ohne Mapping übrig sind.',
                            (int)($backfill['files_scanned'] ?? 0),
                            (int)($backfill['mappings_created'] ?? 0),
                            (int)($backfill['unmatched_items'] ?? 0)
                        ),
                    ];
                }

                return ['success' => false, 'error' => 'Keine Import-Mappings gefunden. Bitte zuerst Inhalte mit dem WordPress-Importer importieren.'];
                }
            }

            $rows = $this->db->get_results(
                "SELECT ii.id, ii.target_type, ii.target_id, ii.source_slug, ii.source_url,
                        p.slug AS post_slug, p.published_at AS post_published_at, p.created_at AS post_created_at,
                        pg.slug AS page_slug
                 FROM {$this->prefix}import_items ii
                 LEFT JOIN {$this->prefix}posts p ON ii.target_type = 'post' AND p.id = ii.target_id
                 LEFT JOIN {$this->prefix}pages pg ON ii.target_type = 'page' AND pg.id = ii.target_id
                 WHERE ii.target_type IN ('post', 'page')
                 ORDER BY ii.id DESC"
            ) ?: [];

            if ($rows === []) {
                return ['success' => false, 'error' => 'Keine importierten Beiträge oder Seiten gefunden.'];
            }

            $permalinkService = class_exists('\CMS\Services\PermalinkService')
                ? \CMS\Services\PermalinkService::getInstance()
                : null;
            $seenTargets = [];
            $updatedPosts = 0;
            $updatedPages = 0;
            $checked = 0;
            $skipped = 0;

            foreach ($rows as $row) {
                $targetType = trim((string)($row->target_type ?? ''));
                $targetId = (int)($row->target_id ?? 0);
                if ($targetId <= 0 || !in_array($targetType, ['post', 'page'], true)) {
                    $skipped++;
                    continue;
                }

                $targetKey = $targetType . ':' . $targetId;
                if (isset($seenTargets[$targetKey])) {
                    continue;
                }
                $seenTargets[$targetKey] = true;
                $checked++;

                $desiredSlug = class_exists('\CMS\Services\PermalinkService')
                    ? \CMS\Services\PermalinkService::resolveImportedSourceSlug(
                        (string)($row->source_slug ?? ''),
                        (string)($row->source_url ?? '')
                    )
                    : trim((string)($row->source_slug ?? ''));

                if ($desiredSlug === '') {
                    $skipped++;
                    continue;
                }

                if ($targetType === 'post') {
                    $currentSlug = trim((string)($row->post_slug ?? ''));
                    if ($currentSlug === '') {
                        $skipped++;
                        continue;
                    }

                    $newSlug = $this->ensureUniqueSlug('posts', $desiredSlug, $targetId);
                    $newUrl = $permalinkService !== null
                        ? $permalinkService->buildPostUrlFromValues($newSlug, (string)($row->post_published_at ?? ''), (string)($row->post_created_at ?? ''))
                        : rtrim((string)SITE_URL, '/') . '/blog/' . ltrim($newSlug, '/');

                    if ($newSlug !== $currentSlug) {
                        $oldPath = $permalinkService !== null
                            ? $permalinkService->buildPostPathFromValues($currentSlug, (string)($row->post_published_at ?? ''), (string)($row->post_created_at ?? ''))
                            : '/blog/' . ltrim($currentSlug, '/');
                        $newPath = $permalinkService !== null
                            ? $permalinkService->buildPostPathFromValues($newSlug, (string)($row->post_published_at ?? ''), (string)($row->post_created_at ?? ''))
                            : '/blog/' . ltrim($newSlug, '/');

                        $this->db->execute(
                            "UPDATE {$this->prefix}posts SET slug = ?, updated_at = NOW() WHERE id = ?",
                            [$newSlug, $targetId]
                        );

                        if (class_exists('\CMS\Services\RedirectService')) {
                            \CMS\Services\RedirectService::getInstance()->createAutomaticRedirect(
                                $oldPath,
                                $newPath,
                                'Manuelle Import-Slug-Korrektur (Beiträge)'
                            );

                            if ($permalinkService !== null) {
                                $legacyOldPath = $permalinkService->getLegacyPostPath($currentSlug);
                                if ($legacyOldPath !== $oldPath) {
                                    \CMS\Services\RedirectService::getInstance()->createAutomaticRedirect(
                                        $legacyOldPath,
                                        $newPath,
                                        'Legacy-Weiterleitung nach Import-Slug-Korrektur'
                                    );
                                }
                            }

                            foreach (\CMS\Services\ContentLocalizationService::getInstance()->getContentLocales() as $locale) {
                                if ($locale === 'de') {
                                    continue;
                                }

                                $localizedOldPath = $permalinkService !== null
                                    ? $permalinkService->buildPostPathFromValues($currentSlug, (string)($row->post_published_at ?? ''), (string)($row->post_created_at ?? ''), $locale)
                                    : '/blog/' . ltrim($currentSlug, '/') . '/' . $locale;
                                $localizedNewPath = $permalinkService !== null
                                    ? $permalinkService->buildPostPathFromValues($newSlug, (string)($row->post_published_at ?? ''), (string)($row->post_created_at ?? ''), $locale)
                                    : '/blog/' . ltrim($newSlug, '/') . '/' . $locale;

                                \CMS\Services\RedirectService::getInstance()->createAutomaticRedirect(
                                    $localizedOldPath,
                                    $localizedNewPath,
                                    'Lokalisierte Import-Slug-Korrektur (Beiträge)'
                                );

                                if ($permalinkService !== null) {
                                    $localizedLegacyOldPath = $permalinkService->getLegacyPostPath($currentSlug, $locale);
                                    if ($localizedLegacyOldPath !== $localizedOldPath) {
                                        \CMS\Services\RedirectService::getInstance()->createAutomaticRedirect(
                                            $localizedLegacyOldPath,
                                            $localizedNewPath,
                                            'Legacy-Weiterleitung bei lokalisierter Import-Slug-Korrektur'
                                        );
                                    }
                                }
                            }
                        }

                        $updatedPosts++;
                    } else {
                        $skipped++;
                    }

                    $this->db->execute(
                        "UPDATE {$this->prefix}import_items SET target_slug = ?, target_url = ? WHERE target_type = 'post' AND target_id = ?",
                        [$newSlug, $newUrl, $targetId]
                    );

                    continue;
                }

                $currentSlug = trim((string)($row->page_slug ?? ''));
                if ($currentSlug === '') {
                    $skipped++;
                    continue;
                }

                $newSlug = $this->ensureUniqueSlug('pages', $desiredSlug, $targetId);
                $newUrl = rtrim((string)SITE_URL, '/') . '/' . ltrim($newSlug, '/');

                if ($newSlug !== $currentSlug) {
                    $this->db->execute(
                        "UPDATE {$this->prefix}pages SET slug = ?, updated_at = NOW() WHERE id = ?",
                        [$newSlug, $targetId]
                    );

                    if (class_exists('\CMS\Services\RedirectService')) {
                        \CMS\Services\RedirectService::getInstance()->createAutomaticRedirect(
                            '/' . ltrim($currentSlug, '/'),
                            '/' . ltrim($newSlug, '/'),
                            'Manuelle Import-Slug-Korrektur (Seiten)'
                        );

                        foreach (\CMS\Services\ContentLocalizationService::getInstance()->getContentLocales() as $locale) {
                            if ($locale === 'de') {
                                continue;
                            }

                            \CMS\Services\RedirectService::getInstance()->createAutomaticRedirect(
                                '/' . ltrim($currentSlug, '/') . '/' . $locale,
                                '/' . ltrim($newSlug, '/') . '/' . $locale,
                                'Lokalisierte Import-Slug-Korrektur (Seiten)'
                            );
                        }
                    }

                    $updatedPages++;
                } else {
                    $skipped++;
                }

                $this->db->execute(
                    "UPDATE {$this->prefix}import_items SET target_slug = ?, target_url = ? WHERE target_type = 'page' AND target_id = ?",
                    [$newSlug, $newUrl, $targetId]
                );
            }

            if ($updatedPosts + $updatedPages > 0) {
                // Ändert veröffentlichte Adressen ohne Freigabe; das dürfen nur Admins, und es steht im Protokoll (4.5.0).
                AuditLogger::instance()->log(AuditLogger::CAT_CONTENT, 'settings.import_slug_repair', 'Slugs importierter Inhalte korrigiert', 'setting', null, ['posts' => $updatedPosts, 'pages' => $updatedPages], 'warning');
            }

            return [
                'success' => true,
                'message' => sprintf(
                    'Slug-Nachkorrektur abgeschlossen: %d Beitrag/Beiträge und %d Seite(n) aktualisiert, %d geprüft, %d ohne Änderung.',
                    $updatedPosts,
                    $updatedPages,
                    $checked,
                    $skipped
                ),
            ];
        } catch (\Throwable $e) {
            AuditLogger::instance()->log(
                AuditLogger::CAT_SETTING,
                'settings.import_slug_repair.failed',
                'Slug-Nachkorrektur fehlgeschlagen',
                'setting',
                null,
                ['exception' => $this->sanitizeExceptionMessage($e)],
                'error'
            );

            return ['success' => false, 'error' => 'Slug-Nachkorrektur fehlgeschlagen. Bitte Logs prüfen.'];
        }
    }

    private function ensureImportItemsTable(): void
    {
        $this->db->query(
            "CREATE TABLE IF NOT EXISTS {$this->prefix}import_items (
                id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                log_id           INT UNSIGNED DEFAULT NULL,
                source_type      VARCHAR(50) NOT NULL,
                source_wp_id     BIGINT UNSIGNED DEFAULT NULL,
                source_reference VARCHAR(191) DEFAULT NULL,
                source_slug      VARCHAR(255) DEFAULT NULL,
                source_url       VARCHAR(500) DEFAULT NULL,
                target_type      VARCHAR(50) NOT NULL,
                target_id        BIGINT UNSIGNED DEFAULT NULL,
                target_slug      VARCHAR(255) DEFAULT NULL,
                target_url       VARCHAR(500) DEFAULT NULL,
                created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_log (log_id),
                INDEX idx_source_wp (source_type, source_wp_id),
                INDEX idx_source_ref (source_type, source_reference),
                INDEX idx_target (target_type, target_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    /**
     * @return array{files_scanned:int,mappings_created:int,unmatched_items:int}
     */
    private function backfillImportMappingsFromSources(): array
    {
        $result = [
            'files_scanned' => 0,
            'mappings_created' => 0,
            'unmatched_items' => 0,
        ];

        $parser = $this->resolveImporterXmlParser();
        if ($parser === null || !$this->tableExists('import_log')) {
            return $result;
        }

        $logs = $this->db->get_results(
            "SELECT id, filename FROM {$this->prefix}import_log ORDER BY id DESC"
        ) ?: [];

        if ($logs === []) {
            return $result;
        }

        $sourceFiles = $this->getImporterSourceFiles();
        if ($sourceFiles === []) {
            return $result;
        }

        $processed = [];
        foreach ($logs as $log) {
            $filename = trim((string)($log->filename ?? ''));
            if ($filename === '' || isset($processed[$filename]) || !isset($sourceFiles[$filename])) {
                continue;
            }

            $processed[$filename] = true;
            $parsed = $parser->parse($sourceFiles[$filename]);
            if (!empty($parsed['errors'])) {
                continue;
            }

            $result['files_scanned']++;
            foreach (($parsed['posts'] ?? []) as $item) {
                if ($this->backfillImportedContentMapping($item, 'post', 'post', (int)($log->id ?? 0))) {
                    $result['mappings_created']++;
                } else {
                    $result['unmatched_items']++;
                }
            }

            foreach (($parsed['pages'] ?? []) as $item) {
                if ($this->backfillImportedContentMapping($item, 'page', 'page', (int)($log->id ?? 0))) {
                    $result['mappings_created']++;
                } else {
                    $result['unmatched_items']++;
                }
            }
        }

        return $result;
    }

    private function resolveImporterXmlParser(): ?object
    {
        if (class_exists('CMS_Importer_XML_Parser')) {
            return new \CMS_Importer_XML_Parser();
        }

        $pluginDir = $this->resolveImporterPluginDir();
        if ($pluginDir === '' || !is_file($pluginDir . 'includes/class-xml-parser.php')) {
            return null;
        }

        require_once $pluginDir . 'includes/class-xml-parser.php';
        return class_exists('CMS_Importer_XML_Parser') ? new \CMS_Importer_XML_Parser() : null;
    }

    private function resolveImporterPluginDir(): string
    {
        $candidates = [];

        if (defined('CMS_IMPORTER_PLUGIN_DIR')) {
            $candidates[] = (string) CMS_IMPORTER_PLUGIN_DIR;
        }

        // Release-Prüfung 4.1.0 (FUN-410-60): Plugins liegen unter CMS/plugins/ (ABSPATH), nicht neben CMS/.
        $candidates[] = (defined('PLUGIN_PATH') ? rtrim((string) PLUGIN_PATH, '/\\') . '/' : ABSPATH . 'plugins/') . 'cms-importer/';
        $candidates[] = dirname(ABSPATH) . '/plugins/cms-importer/';
        $candidates[] = dirname(dirname(ABSPATH)) . '/365CMS.DE-PLUGINS/cms-importer/';

        foreach ($candidates as $candidate) {
            $normalized = rtrim(str_replace('\\', '/', $candidate), '/') . '/';
            if (is_dir($normalized)) {
                return $normalized;
            }
        }

        return '';
    }

    /**
     * @return array<string,string>
     */
    private function getImporterSourceFiles(): array
    {
        $files = [];

        $pluginDir = $this->resolveImporterPluginDir();
        if ($pluginDir !== '' && is_dir($pluginDir . 'wp_import_files/')) {
            foreach (glob($pluginDir . 'wp_import_files/*.xml') ?: [] as $path) {
                $files[basename($path)] = str_replace('\\', '/', $path);
            }
        }

        if (defined('UPLOAD_PATH')) {
            $importDir = rtrim(str_replace('\\', '/', (string) UPLOAD_PATH), '/') . '/import/';
            if (is_dir($importDir)) {
                foreach (glob($importDir . '*.xml') ?: [] as $path) {
                    $files[basename($path)] = str_replace('\\', '/', $path);
                }
            }
        }

        return $files;
    }

    private function backfillImportedContentMapping(array $item, string $sourceType, string $targetType, int $logId): bool
    {
        $sourceWpId = (int)($item['wp_id'] ?? 0);
        if ($sourceWpId <= 0) {
            return false;
        }

        $existing = (int)($this->db->get_var(
            "SELECT id FROM {$this->prefix}import_items WHERE source_type = ? AND source_wp_id = ? AND target_type = ? LIMIT 1",
            [$sourceType, $sourceWpId, $targetType]
        ) ?? 0);
        if ($existing > 0) {
            return true;
        }

        $desiredSlug = class_exists('\\CMS\\Services\\PermalinkService')
            ? \CMS\Services\PermalinkService::resolveImportedSourceSlug((string)($item['slug'] ?? ''), (string)($item['link'] ?? ''))
            : trim((string)($item['slug'] ?? ''));

        $match = $this->findExistingContentMatch($targetType, $desiredSlug, (string)($item['title'] ?? ''), (string)($item['date'] ?? ''));
        if ($match === null) {
            return false;
        }

        $targetUrl = $targetType === 'post'
            ? (class_exists('\\CMS\\Services\\PermalinkService')
                ? \CMS\Services\PermalinkService::getInstance()->buildPostUrlFromValues((string)$match['slug'], (string)($match['published_at'] ?? ''), (string)($match['created_at'] ?? ''))
                : rtrim((string)SITE_URL, '/') . '/blog/' . ltrim((string)$match['slug'], '/'))
            : rtrim((string)SITE_URL, '/') . '/' . ltrim((string)$match['slug'], '/');

        $this->db->insert('import_items', [
            'log_id' => $logId > 0 ? $logId : null,
            'source_type' => $sourceType,
            'source_wp_id' => $sourceWpId,
            'source_reference' => null,
            'source_slug' => (string)($item['slug'] ?? ''),
            'source_url' => (string)($item['link'] ?? ''),
            'target_type' => $targetType,
            'target_id' => (int)$match['id'],
            'target_slug' => (string)$match['slug'],
            'target_url' => $targetUrl,
        ]);

        return true;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function findExistingContentMatch(string $targetType, string $desiredSlug, string $title, string $sourceDate): ?array
    {
        $table = $targetType === 'post' ? 'posts' : 'pages';

        if ($desiredSlug !== '') {
            $row = $this->db->get_row(
                "SELECT id, slug, created_at, published_at FROM {$this->prefix}{$table} WHERE slug = ? LIMIT 1",
                [$desiredSlug]
            );
            if ($row !== null) {
                return (array)$row;
            }
        }

        $title = trim($title);
        if ($title === '') {
            return null;
        }

        $rows = $this->db->get_results(
            "SELECT id, slug, created_at, published_at FROM {$this->prefix}{$table} WHERE title = ? ORDER BY id ASC LIMIT 10",
            [$title]
        ) ?: [];

        if (count($rows) === 1) {
            return (array)$rows[0];
        }

        if ($sourceDate !== '') {
            $sameDay = [];
            $sourceDay = substr($sourceDate, 0, 10);
            foreach ($rows as $row) {
                $candidateDate = $targetType === 'post'
                    ? (string)($row->published_at ?? $row->created_at ?? '')
                    : (string)($row->created_at ?? '');
                if ($candidateDate !== '' && substr($candidateDate, 0, 10) === $sourceDay) {
                    $sameDay[] = (array)$row;
                }
            }

            if (count($sameDay) === 1) {
                return $sameDay[0];
            }
        }

        return null;
    }

    public function sendTestEmail(array $post): array
    {
        $recipient = trim((string)($post['test_email_recipient'] ?? ''));
        $result = MailService::getInstance()->sendBackendTestEmail($recipient, 'admin-settings');

        AuditLogger::instance()->log(
            AuditLogger::CAT_SETTING,
            'setting.mail.test',
            !empty($result['success']) ? 'Test-E-Mail aus den Admin-Einstellungen versendet' : 'Test-E-Mail aus den Admin-Einstellungen fehlgeschlagen',
            'setting',
            null,
            [
                'recipient' => $this->maskEmailAddress($recipient),
                'result' => !empty($result['success']) ? 'success' : 'error',
                'transport' => $result['transport'] ?? null,
            ],
            !empty($result['success']) ? 'info' : 'warning'
        );

        return $result;
    }

    private function loadSettings(): array
    {
        $settings = [];
        try {
            $rows = $this->db->get_results(
                "SELECT option_name, option_value FROM {$this->prefix}settings WHERE option_name IN ('" . implode("','", self::SETTINGS_KEYS) . "')"
            ) ?: [];
            foreach ($rows as $row) {
                $settings[$row->option_name] = $row->option_value;
            }
        } catch (\Throwable $e) {
            // Defaults werden in getData() gesetzt
        }
        return $settings;
    }

    /**
     * Gespeicherte Sitemaps enthalten absolute URLs und werden nach einem Domainwechsel verworfen (die nächste
     * Anfrage auf /sitemap.xml erzeugt sie mit der neuen URL). Eine statische robots.txt im Webroot hat Vorrang
     * vor der Einstellung: Vom CMS geschriebene, unveränderte Dateien werden neu geschrieben, manuell
     * angepasste bleiben erhalten – der Admin erhält dann einen Hinweis.
     */
    private function refreshPublicSeoFiles(bool $siteUrlChanged, bool $robotsChanged, bool $robotsFileIsGenerated, string $siteUrl): string
    {
        if ($siteUrlChanged) {
            try {
                \CMS\Services\SEOService::getInstance()->invalidateSavedSitemaps();
            } catch (\Throwable) {
            }
        }

        if ((!$siteUrlChanged && !$robotsChanged) || !is_file(ABSPATH . 'robots.txt')) {
            return '';
        }

        if ($robotsFileIsGenerated) {
            try {
                if (\CMS\Services\SEOService::getInstance()->saveRobotsTxt($siteUrl)) {
                    return ' Die statische robots.txt im Webroot wurde aktualisiert.';
                }
            } catch (\Throwable) {
            }
        }

        return ' Hinweis: Im Webroot liegt eine manuell angepasste oder nicht beschreibbare robots.txt, die Vorrang vor dieser Einstellung hat – unter SEO → Sitemap & robots.txt neu schreiben oder die Datei löschen.';
    }

    /**
     * @param array<int,string> $keys
     * @return array<string,true>
     */
    private function loadExistingSettingNames(array $keys): array
    {
        $keys = array_values(array_filter(array_map('strval', $keys), static fn(string $key): bool => $key !== ''));
        if ($keys === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $rows = $this->db->get_results(
            "SELECT option_name FROM {$this->prefix}settings WHERE option_name IN ({$placeholders})",
            $keys
        ) ?: [];

        $existing = [];
        foreach ($rows as $row) {
            $optionName = (string)($row->option_name ?? '');
            if ($optionName !== '') {
                $existing[$optionName] = true;
            }
        }

        return $existing;
    }

    private function getArchiveBaseSetting(array $settings, string $type, string $locale): string
    {
        $default = self::ARCHIVE_BASE_DEFAULTS[$type][$locale] ?? '';
        $value = (string)($settings['routing.' . $type . '_base_' . $locale] ?? '');

        return $this->normalizeRouteBase($value, $default);
    }

    private function normalizeRouteBase(string $value, string $fallback): string
    {
        $normalized = trim($this->lowercaseUtf8($value));
        $normalized = str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $normalized);
        $normalized = preg_replace('/[^a-z0-9]+/u', '-', $normalized) ?? '';
        $normalized = trim($normalized, '-');

        return $normalized !== '' ? $normalized : $fallback;
    }

    private function normalizeMediaReference(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (str_starts_with($value, '/')) {
            return '/' . ltrim($value, '/');
        }

        $sanitized = trim((string)filter_var(\CMS\Http\Client::asciiUrl($value), FILTER_SANITIZE_URL));
        if ($sanitized === '' || filter_var($sanitized, FILTER_VALIDATE_URL) === false) {
            return '';
        }

        $scheme = strtolower((string)parse_url($sanitized, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true) ? $sanitized : '';
    }

    /**
     * Sichert config/app.php vor dem Überschreiben. Die Kopie enthält Zugangsdaten und ist zu keinem
     * Zeitpunkt für andere lokale Konten lesbar (createConfigBackupCopy()); aufbewahrt werden
     * CONFIG_BACKUP_KEEP Kopien.
     */
    private function backupConfigFile(string $configPath): void
    {
        $content = @file_get_contents($configPath);
        if (!is_string($content) || $content === '') {
            return;
        }

        $configDir = dirname($configPath);
        $createdBackup = $this->createConfigBackupCopy($configDir, $content);

        // Älteste zuerst (der Name enthält den Zeitstempel); die soeben angelegte Kopie wird nie entfernt.
        $backups = array_values(array_filter(
            glob($configDir . '/app.backup-*.php') ?: [],
            static fn(string $file): bool => $file !== $createdBackup
        ));
        sort($backups, SORT_STRING);
        $excess = count($backups) - (self::CONFIG_BACKUP_KEEP - ($createdBackup !== null ? 1 : 0));
        foreach ($backups as $index => $backupFile) {
            if ($index < $excess) {
                @unlink($backupFile);
            } elseif ((((int) @fileperms($backupFile)) & 0o007) !== 0) {
                // Ältere Kopien wurden mit Standardrechten (meist 0644, für alle lesbar) angelegt.
                @chmod($backupFile, 0640);
            }
        }
    }

    /**
     * Legt eine Kopie wie writeFileAtomically() über tempnam() an: Die temporäre Datei hat 0600, die fertige
     * Kopie 0640 wie app.php. Per fopen() angelegt, hätte sie bis zum chmod() die umask-Rechte (meist 0644).
     * Gibt den Pfad der Kopie zurück, bei Fehlern null.
     */
    private function createConfigBackupCopy(string $configDir, string $content): ?string
    {
        $realDir = realpath($configDir);
        $tempPath = $realDir !== false ? @tempnam($realDir, 'cmscfg_') : false;
        if ($tempPath === false) {
            return null;
        }

        // tempnam() weicht bei nicht beschreibbarem Verzeichnis auf das System-Temp-Verzeichnis aus.
        if (dirname($tempPath) !== $realDir || file_put_contents($tempPath, $content) !== strlen($content)) {
            @unlink($tempPath);
            return null;
        }
        @chmod($tempPath, 0640);

        // .php-Endung: bei fehlendem .htaccess-Schutz (z. B. nginx) wird die Datei ausgeführt statt
        // als Klartext mit DB-Zugangsdaten ausgeliefert. Mikrosekunden halten die Namen eindeutig und
        // chronologisch sortierbar (auch mehrere Kopien je Sekunde).
        for ($attempt = 0; $attempt < 5; $attempt++) {
            [$fraction, $seconds] = explode(' ', microtime());
            $backupPath = $configDir . '/app.backup-' . date('Y-m-d_H-i-s', (int) $seconds)
                . '_' . substr($fraction, 2, 6) . '.php';
            // Namen exklusiv als leere Datei reservieren, dann atomar durch die fertige Kopie ersetzen.
            $handle = @fopen($backupPath, 'xb');
            if ($handle === false) {
                continue;
            }
            fclose($handle);

            if (@rename($tempPath, $backupPath)) {
                return $backupPath;
            }

            @unlink($backupPath);
            break;
        }

        @unlink($tempPath);
        return null;
    }

    private function writeFileAtomically(string $path, string $content): bool
    {
        $directory = dirname($path);
        $tempPath = tempnam($directory, 'cmscfg_');
        if ($tempPath === false) {
            return false;
        }

        if (file_put_contents($tempPath, $content, LOCK_EX) === false) {
            @unlink($tempPath);
            return false;
        }

        if (@rename($tempPath, $path)) {
            @chmod($path, 0640);
            return true;
        }

        $backupPath = null;
        if (is_file($path)) {
            $backupPath = $path . '.swap.' . str_replace('.', '', uniqid('', true));
            if (!@rename($path, $backupPath)) {
                @unlink($tempPath);
                return false;
            }
        }

        if (!@rename($tempPath, $path)) {
            if ($backupPath !== null && is_file($backupPath)) {
                @rename($backupPath, $path);
            }

            @unlink($tempPath);
            return false;
        }

        if ($backupPath !== null && is_file($backupPath)) {
            @unlink($backupPath);
        }

        @chmod($path, 0640);

        return true;
    }

    private function validateGeneratedPhpFile(string $content, string $label): bool|string
    {
        if (!str_starts_with($content, "<?php")) {
            return sprintf('Fehler: Die generierte Datei %s ist kein gültiges PHP-Dokument.', $label);
        }

        $requiredFragments = [
            "define('DB_HOST'",
            "define('DB_NAME'",
            "define('SITE_URL'",
            "defined('LOG_PATH') || define('LOG_PATH'",
            "defined('CMS_ERROR_LOG') || define('CMS_ERROR_LOG'",
        ];

        foreach ($requiredFragments as $fragment) {
            if (!str_contains($content, $fragment)) {
                return sprintf('Fehler: Die generierte Datei %s ist unvollständig und wurde nicht geschrieben.', $label);
            }
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'cmscfg_validate_');
        if ($tempPath === false) {
            return 'Fehler: Die generierte Konfiguration konnte nicht validiert werden.';
        }

        try {
            if (file_put_contents($tempPath, $content, LOCK_EX) === false) {
                return 'Fehler: Die generierte Konfiguration konnte nicht validiert werden.';
            }

            if (@php_strip_whitespace($tempPath) === false) {
                return sprintf('Fehler: Die generierte Datei %s enthält ungültiges PHP und wurde nicht geschrieben.', $label);
            }
        } finally {
            @unlink($tempPath);
        }

        return true;
    }

    private function tableExists(string $table): bool
    {
        if (array_key_exists($table, $this->tableExistsCache)) {
            return $this->tableExistsCache[$table];
        }

        try {
            // 4.3.6 (INJECT-02): exakter Vergleich statt `SHOW TABLES LIKE` (`_` wäre dort ein Platzhalter).
            $exists = $this->db->tableExists($this->prefix . $table);
            $this->tableExistsCache[$table] = $exists;

            return $exists;
        } catch (\Throwable) {
            $this->tableExistsCache[$table] = false;

            return false;
        }
    }

    private function ensureUniqueSlug(string $table, string $baseSlug, int $ignoreId): string
    {
        $slug = trim($baseSlug, '/');
        $try = $slug;
        $suffix = 2;

        while ($try !== '') {
            $count = (int)($this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}{$table} WHERE slug = ? AND id != ?",
                [$try, $ignoreId]
            ) ?? 0);

            if ($count === 0) {
                return $try;
            }

            $try = $slug . '-' . $suffix;
            $suffix++;
        }

        return $slug;
    }

    /**
     * @param array<string, string> $settings
     * @return array<string, bool|int|string>
     */
    private function getMailData(array $settings): array
    {
        $transport = MailService::getInstance()->getTransportInfo();
        $fallbackRecipient = trim((string)($settings['admin_email'] ?? ''));
        if ($fallbackRecipient === '' && defined('ADMIN_EMAIL')) {
            $fallbackRecipient = (string) ADMIN_EMAIL;
        }

        return $transport + [
            'test_recipient' => $fallbackRecipient,
        ];
    }

    /** Aktive Konten, die Beiträge veröffentlichen dürfen (Admins oder Rolle mit `posts.publish`). */
    private function countPublishers(): int
    {
        try {
            return (int) $this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}users u
                 WHERE u.status = 'active' AND (u.role = 'admin' OR u.role IN (
                     SELECT rp.role FROM {$this->prefix}role_permissions rp WHERE rp.capability = 'posts.publish' AND rp.granted = 1))"
            );
        } catch (\Throwable) {
            return 2;
        }
    }

    private function summarizeMigrationSummary(?array $summary): ?array
    {
        if (!is_array($summary)) {
            return null;
        }

        return [
            'columns_updated' => max(0, (int)($summary['columns_updated'] ?? 0)),
            'rows_affected' => max(0, (int)($summary['rows_affected'] ?? 0)),
        ];
    }

    private function sanitizeExceptionMessage(\Throwable $throwable): string
    {
        return $this->sanitizeAuditString($throwable->getMessage());
    }

    private function sanitizeAuditString(string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if ($value === '') {
            return 'n/a';
        }

        return $this->substringUtf8($value, 0, self::MAX_AUDIT_STRING_LENGTH);
    }

    private function maskEmailAddress(string $email): string
    {
        $email = trim($email);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }

        [$local, $domain] = explode('@', $email, 2);
        $localLength = $this->lengthUtf8($local);
        if ($localLength <= 2) {
            $maskedLocal = $this->substringUtf8($local, 0, 1) . '*';
        } else {
            $maskedLocal = $this->substringUtf8($local, 0, 1)
                . str_repeat('*', max(1, $localLength - 2))
                . $this->substringUtf8($local, -1, 1);
        }

        return $maskedLocal . '@' . strtolower($domain);
    }

    private function lowercaseUtf8(string $value): string
    {
        if (function_exists('mb_strtolower')) {
            return mb_strtolower($value, 'UTF-8');
        }

        return strtolower(strtr($value, [
            'Ä' => 'ä',
            'Ö' => 'ö',
            'Ü' => 'ü',
            'ẞ' => 'ß',
        ]));
    }

    private function substringUtf8(string $value, int $start, int $length): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($value, $start, $length, 'UTF-8');
        }

        return substr($value, $start, $length);
    }

    private function lengthUtf8(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }

        return strlen($value);
    }
}
