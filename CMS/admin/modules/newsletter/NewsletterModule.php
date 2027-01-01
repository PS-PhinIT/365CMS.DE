<?php
declare(strict_types=1);

/**
 * Newsletter – Admin-Modul (Übersicht, Abonnenten, Kampagnen, Vorlagen, Einstellungen).
 *
 * @package CMS\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\CacheManager;
use CMS\Http\BulkAction;
use CMS\Logger;
use CMS\Services\CsvExchange;
use CMS\Services\Newsletter\NewsletterDigest;
use CMS\Services\Newsletter\NewsletterColors;
use CMS\Services\Newsletter\NewsletterDispatcher;
use CMS\Services\Newsletter\NewsletterFrontendController;
use CMS\Services\Newsletter\NewsletterLayouts;
use CMS\Services\Newsletter\NewsletterMailer;
use CMS\Services\Newsletter\NewsletterPrivacy;
use CMS\Services\Newsletter\NewsletterRepository;
use CMS\Services\Newsletter\NewsletterSettings;

require_once __DIR__ . '/NewsletterDigestForm.php';

final class NewsletterModule
{
    public const SECTIONS = ['dashboard', 'subscribers', 'subscriber', 'campaigns', 'campaign', 'digest', 'templates', 'template', 'settings'];
    public const SETTINGS_TABS = ['general', 'content', 'appearance', 'delivery'];
    public const PER_PAGE = 50;
    /** Empfänger der Vorschau. */
    private const PREVIEW_SUBSCRIBER = ['email' => 'max@example.org', 'first_name' => 'Max', 'last_name' => 'Muster', 'locale' => 'de', 'optin_token' => '000000000000000000000000000000000000000000000000'];
    /** Höchstzahl der Datenzeilen eines Empfänger-Imports (ohne Kopfzeile). */
    public const IMPORT_MAX_ROWS = 20000;
    private const IMPORT_BLOCK = 500;
    /** Spalten des Exports (Kopfzeile, Reihenfolge der Zellen in exportSubscribers()). */
    public const EXPORT_COLUMNS = ['email', 'first_name', 'last_name', 'status', 'segment', 'language', 'source', 'subscribed_at', 'consent_at', 'confirmed_at', 'unsubscribed_at', 'user_id'];
    /** Import mit Kopfzeile (CSV-01): Feld => erlaubte Spaltennamen (klein, Leer-/Bindestriche als _). */
    public const IMPORT_HEADER_ALIASES = [
        'email' => ['email', 'e_mail', 'mail', 'e_mail_adresse', 'email_address'],
        'first_name' => ['first_name', 'firstname', 'vorname'],
        'last_name' => ['last_name', 'lastname', 'nachname'],
        'status' => ['status'],
        'segment' => ['segment', 'segment_slug', 'thema', 'topic'],
        'language' => ['language', 'locale', 'lang', 'sprache'],
    ];
    /** Import ohne Kopfzeile: E-Mail;Vorname;Nachname;Thema. */
    public const IMPORT_POSITIONAL_COLUMNS = [0 => 'email', 1 => 'first_name', 2 => 'last_name', 3 => 'segment'];

    /** Felder je Einstellungs-Tab (gespeichert werden nur diese). */
    private const TAB_KEYS = [
        'general' => ['sender_name', 'sender_email', 'reply_to_email', 'require_double_opt_in', 'confirm_expiry_days', 'default_segment', 'segments', 'show_segment_choice', 'show_name_fields', 'member_widget_enabled'],
        'content' => ['archive_title', 'archive_title_en', 'archive_description', 'archive_description_en', 'subscribe_intro', 'subscribe_intro_en',
            'consent_text', 'consent_text_en', 'footer_note', 'footer_note_en', 'public_archive', 'show_nav_link', 'nav_label', 'nav_label_en'],
        'appearance' => ['layout', 'accent_color'],
        'delivery' => ['batch_size', 'mail_footer', 'mail_footer_en'],
    ];

    private NewsletterRepository $repo;

    public function __construct()
    {
        $this->repo = NewsletterRepository::instance();
    }

    /** @param array<string, scalar|null> $params */
    public static function url(array $params = []): string
    {
        $params = array_filter($params, static fn (mixed $v): bool => $v !== null && $v !== '' && $v !== 0);

        return '/admin/newsletter' . ($params !== [] ? '?' . http_build_query($params) : '');
    }

    // ── Daten ───────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function getDashboardData(): array
    {
        return [
            'view' => 'dashboard',
            'stats' => $this->repo->stats(),
            'campaigns' => array_slice($this->repo->campaigns(), 0, 6),
            'recent' => $this->repo->listSubscribers([], 0, 6),
            'segments' => $this->repo->adminSegments(),
            'segment_counts' => $this->repo->segmentCounts(),
            'sender_ok' => NewsletterSettings::senderEmail() !== '',
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function getSubscribersData(array $query): array
    {
        $filters = [
            'search' => is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 120) : '',
            'status' => in_array($query['status'] ?? '', NewsletterRepository::SUBSCRIBER_STATUSES, true) ? (string) $query['status'] : '',
            'segment' => is_string($query['segment'] ?? null) ? NewsletterSettings::slug($query['segment']) : '',
        ];
        $total = $this->repo->countSubscribers($filters);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, (int) ($query['page'] ?? 1)));

        return [
            'view' => 'subscribers',
            'filters' => $filters,
            'subscribers' => $total > 0 ? $this->repo->listSubscribers($filters, ($page - 1) * self::PER_PAGE, self::PER_PAGE) : [],
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'segments' => NewsletterSettings::segments(),
            'exports' => NewsletterPrivacy::listExports(),
        ];
    }

    /** @return array<string, mixed>|null */
    public function getSubscriberData(int $id): ?array
    {
        $subscriber = $id > 0 ? $this->repo->subscriber($id) : null;
        if ($id > 0 && $subscriber === null) {
            return null;
        }

        return [
            'view' => 'subscriber',
            'is_new' => $subscriber === null,
            'subscriber' => $subscriber ?? ['status' => 'active', 'segment_slug' => NewsletterSettings::defaultSegment(), 'locale' => 'de'],
            'segments' => NewsletterSettings::segments(),
            'history' => $subscriber !== null ? (NewsletterPrivacy::collect(0, (string) $subscriber['email'])[0]['issues'] ?? []) : [],
            'account' => $subscriber !== null ? $this->linkedAccount((int) ($subscriber['user_id'] ?? 0)) : null,
            'consent_log' => $subscriber !== null ? $this->consentLog((int) $subscriber['id']) : [],
        ];
    }

    /**
     * Einwilligungsverlauf aus dem Audit-Log (NewsletterConsentLog), neueste zuerst.
     *
     * @return list<array{created_at: string, action: string, source: string, consent_text: string}>
     */
    private function consentLog(int $subscriberId): array
    {
        try {
            $db = \CMS\Database::instance();
            $rows = $db->get_results(
                "SELECT created_at, action, metadata FROM {$db->getPrefix()}audit_log
                 WHERE category = 'newsletter' AND entity_type = 'newsletter_subscriber' AND entity_id = ?
                 ORDER BY created_at DESC, id DESC LIMIT 50",
                [$subscriberId]
            ) ?: [];
        } catch (\Throwable) {
            return [];
        }
        $entries = [];
        foreach ($rows as $row) {
            $meta = json_decode((string) ($row->metadata ?? ''), true);
            $meta = is_array($meta) ? $meta : [];
            $entries[] = [
                'created_at' => (string) ($row->created_at ?? ''),
                'action' => substr((string) ($row->action ?? ''), strlen('newsletter.')),
                'source' => is_string($meta['source'] ?? null) ? $meta['source'] : '',
                'consent_text' => is_string($meta['consent_text'] ?? null) ? $meta['consent_text'] : '',
            ];
        }

        return $entries;
    }

    /**
     * Verknüpftes Benutzerkonto eines Abonnenten (Anzeige in der Detailansicht).
     *
     * @return array{id: int, name: string, exists: bool}|null
     */
    private function linkedAccount(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        try {
            $db = \CMS\Database::instance();
            $row = $db->get_row("SELECT id, username, display_name FROM {$db->getPrefix()}users WHERE id = ? LIMIT 1", [$userId]);
        } catch (\Throwable) {
            $row = null;
        }
        $name = $row !== null ? trim((string) ($row->display_name ?? '')) ?: trim((string) ($row->username ?? '')) : '';

        return ['id' => $userId, 'name' => $name, 'exists' => $row !== null];
    }

    /** @return array<string, mixed> */
    public function getCampaignsData(string $status): array
    {
        return ['view' => 'campaigns', 'status' => $status, 'campaigns' => $this->repo->campaigns($status), 'bulk' => self::campaignBulk(), 'digest_templates' => NewsletterDigestForm::available()];
    }

    /** @return array<string, mixed>|null */
    public function getCampaignData(int $id): ?array
    {
        $campaign = $id > 0 ? $this->repo->campaign($id) : null;
        if ($id > 0 && $campaign === null) {
            return null;
        }

        return [
            'view' => 'campaign',
            'is_new' => $campaign === null,
            'digest' => $campaign !== null ? NewsletterDigest::of($campaign) : null,
            'digest_templates' => $campaign === null ? NewsletterDigestForm::available() : [],
            'campaign' => $campaign ?? ['status' => 'draft', 'segment_slug' => '', 'locale' => ''],
            'templates' => $this->repo->templates(),
            'segments' => $this->repo->adminSegments((string) ($campaign['segment_slug'] ?? '')),
            'segment_counts' => $this->repo->segmentCounts(),
            'counts' => $campaign !== null ? $this->repo->sendCounts($id) : [],
            'failed' => $campaign !== null ? $this->repo->failedSends($id) : [],
            'recipients' => $campaign !== null ? $this->repo->countRecipients((string) $campaign['segment_slug'], (string) $campaign['locale']) : $this->repo->countRecipients('', ''),
            'sender_ok' => NewsletterSettings::senderEmail() !== '',
        ];
    }

    /** @return array<string, mixed> */
    public function getTemplatesData(): array
    {
        return ['view' => 'templates', 'templates' => $this->repo->templates(), 'bulk' => self::templateBulk()];
    }

    /** @return array<string, mixed>|null */
    public function getTemplateData(int $id): ?array
    {
        $template = $id > 0 ? $this->repo->template($id) : null;
        if ($id > 0 && $template === null) {
            return null;
        }

        return ['view' => 'template', 'is_new' => $template === null, 'template' => $template ?? ['status' => 'active']];
    }

    /** @return array<string, mixed> */
    public function getSettingsData(string $tab): array
    {
        $tab = in_array($tab, self::SETTINGS_TABS, true) ? $tab : 'general';

        return [
            'view' => 'settings',
            'tab' => $tab,
            'settings' => NewsletterSettings::all(),
            'dns' => $tab === 'delivery' ? $this->dnsDiagnostics() : [],
            'sender' => NewsletterSettings::senderEmail(),
            'segments' => NewsletterSettings::segments(),
            'default_segment' => NewsletterSettings::defaultSegment(),
            'appearance' => $tab === 'appearance' ? $this->appearanceData() : [],
        ];
    }

    /**
     * Reiter „Aussehen“: Layouts, gewähltes Layout, geltende Akzentfarbe mit ihren Abstufungen, eigene Vorlagen des Themes.
     *
     * @return array<string, mixed>
     */
    private function appearanceData(): array
    {
        $accent = NewsletterColors::accent();
        $colors = NewsletterColors::mail($accent);

        return [
            'layouts' => NewsletterLayouts::all(),
            'current' => NewsletterLayouts::current(),
            'accent' => $accent,
            'own' => NewsletterColors::hex(NewsletterSettings::get('accent_color')) !== '',
            'link' => $colors['link'],
            'fill' => $colors['fill'],
            'overrides' => NewsletterFrontendController::themeTemplates(),
        ];
    }

    /**
     * Aussehen einer Kampagne für die Karte auf ihrer Seite: Layouts, eigene Wahl, Größe der fertigen Mail.
     *
     * @param array<string, mixed> $campaign
     * @return array<string, mixed>
     */
    public static function campaignLayoutData(array $campaign): array
    {
        $html = NewsletterMailer::renderCampaign($campaign, self::PREVIEW_SUBSCRIBER)['html'];

        return [
            'layouts' => NewsletterLayouts::all(),
            'own' => NewsletterLayouts::valid($campaign['layout'] ?? ''),
            'key' => NewsletterLayouts::design($campaign)['key'],
            'default' => NewsletterLayouts::current(),
            'editable' => in_array($campaign['status'] ?? '', ['draft', 'scheduled'], true),
            'size' => (int) ceil(strlen($html) / 1024),
            'large' => strlen($html) > \CMS\Services\Newsletter\NewsletterMailLayout::GMAIL_LIMIT,
        ];
    }

    // ── Aktionen ────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function handlePost(array $post, int $userId, string $userEmail): array
    {
        $action = is_string($post['action'] ?? null) ? $post['action'] : '';
        $id = (int) ($post['id'] ?? 0);
        try {
            $result = match ($action) {
                'save_subscriber' => $this->saveSubscriber($post, $id),
                'delete_subscriber' => $this->simple($this->repo->deleteSubscriber($id), 'newsletter.admin.subscriber_deleted', 'newsletter.error.subscriber_not_found', ['section' => 'subscribers']),
                'bulk_subscribers' => $this->bulk($post),
                'resend_confirmation' => $this->resendConfirmation($id),
                'import_subscribers' => $this->importSubscribers($post),
                'delete_export' => $this->simple(NewsletterPrivacy::deleteExport((string) ($post['file'] ?? '')), 'newsletter.admin.export_deleted', 'newsletter.error.not_found', ['section' => 'subscribers']),
                'save_campaign' => $this->saveCampaign($post, $id, $userId),
                'preview_digest' => NewsletterDigestForm::preview($post),
                'create_digest' => NewsletterDigestForm::create($post, $userId),
                'refresh_digest' => NewsletterDigestForm::refresh($id),
                'save_campaign_layout' => $this->saveCampaignLayout($post, $id),
                'duplicate_campaign' => $this->duplicateCampaign($id, $userId),
                'test_campaign' => $this->testCampaign($post, $id, $userEmail),
                'send_campaign' => $this->sendCampaign($id),
                'schedule_campaign' => $this->scheduleCampaign($post, $id),
                'cancel_campaign' => $this->simple(NewsletterDispatcher::cancel($id), 'newsletter.admin.campaign_cancelled', 'newsletter.error.campaign_not_sendable', ['section' => 'campaign', 'id' => $id]),
                'retry_failed' => $this->retryFailed($id),
                'delete_campaign' => $this->simple($this->repo->deleteCampaign($id), 'newsletter.admin.campaign_deleted', 'newsletter.error.campaign_not_deletable', ['section' => 'campaigns']),
                'bulk_campaigns' => $this->bulkCampaigns($post, $userId, $userEmail),
                'bulk_templates' => $this->bulkTemplates($post, $userId, $userEmail),
                'save_template' => $this->saveTemplate($post, $id),
                'delete_template' => $this->simple($this->repo->deleteTemplate($id), 'newsletter.admin.template_deleted', 'newsletter.error.template_not_found', ['section' => 'templates']),
                'save_settings' => $this->saveSettings($post),
                default => ['success' => false, 'error' => (string) __('newsletter.admin.error_unknown_action')],
            };
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('newsletter')->error('Newsletter-Aktion fehlgeschlagen.', ['action' => $action, 'exception' => $e->getMessage()]);
            $result = ['success' => false, 'error' => (string) __('newsletter.admin.error_action_failed')];
        }

        return $result;
    }

    /** 4.5.1: Mehrfachauswahl der Kampagnen. Senden, Planen und Kopieren bleiben einzeln. */
    public static function campaignBulk(): BulkAction
    {
        return new BulkAction('nlCampaignsBulk', [
            'cancel' => self::bulkTexts('cancel_campaign', 'campaigns_cancel'),
            'delete' => self::bulkTexts('action_delete', 'campaigns_delete'),
        ]);
    }

    /** 4.5.1: Mehrfachauswahl der Vorlagen. */
    public static function templateBulk(): BulkAction
    {
        return new BulkAction('nlTemplatesBulk', ['delete' => self::bulkTexts('action_delete', 'templates_delete')]);
    }

    /** @return array<string, mixed> */
    private static function bulkTexts(string $label, string $key): array
    {
        $text = static fn (string $name): string => (string) __('newsletter.admin.' . $name);

        return [
            'label' => $text($label), 'danger' => true,
            'done' => [$text($key . '.done_one'), $text($key . '.done_many')],
            'question' => [$text($key . '.question_one'), $text($key . '.question_many')],
            'warning' => $text($key . '.warning'),
        ];
    }

    /** @param array<string, mixed> $post */
    private function bulkCampaigns(array $post, int $userId, string $userEmail): array
    {
        $single = ['cancel' => 'cancel_campaign', 'delete' => 'delete_campaign'];

        return self::campaignBulk()->handle($post, fn (string $id, string $action): array => $this->handlePost(['action' => $single[$action], 'id' => $id], $userId, $userEmail), [
            'name' => fn (string $id): string => (string) ($this->repo->campaign((int) $id)['name'] ?? ''),
            'back' => self::url(['section' => 'campaigns']),
            'preview' => fn (array $ids, string $action): array => [
                'columns' => [(string) __('newsletter.admin.col_campaign'), (string) __('newsletter.admin.col_status')],
                'rows' => array_map(function (string $id) use ($action): array {
                    $campaign = $this->repo->campaign((int) $id);
                    $status = (string) ($campaign['status'] ?? '');
                    $possible = $action === 'cancel' ? in_array($status, ['scheduled', 'sending'], true) : $status !== 'sending';

                    return [
                        'id' => $id,
                        'cells' => [(string) ($campaign['name'] ?? '') ?: '#' . $id, $status !== '' ? (string) __('newsletter.status.' . $status) : ''],
                        'skip' => match (true) {
                            $campaign === null => (string) __('newsletter.error.not_found'),
                            !$possible => (string) __($action === 'cancel' ? 'newsletter.error.campaign_not_sendable' : 'newsletter.error.campaign_not_deletable'),
                            default => '',
                        },
                    ];
                }, $ids),
            ],
        ]);
    }

    /** @param array<string, mixed> $post */
    private function bulkTemplates(array $post, int $userId, string $userEmail): array
    {
        return self::templateBulk()->handle($post, fn (string $id, string $action): array => $this->handlePost(['action' => 'delete_template', 'id' => $id], $userId, $userEmail), [
            'name' => fn (string $id): string => (string) ($this->repo->template((int) $id)['name'] ?? ''),
            'back' => self::url(['section' => 'templates']),
        ]);
    }

    /** CSV-Export der Abonnenten (aktuelle Filter). */
    public function streamCsv(array $query): void
    {
        $filters = $this->getSubscribersData($query)['filters'];
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="newsletter-abonnenten-' . date('Y-m-d') . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'wb');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, self::EXPORT_COLUMNS, ';', '"', '');
        // Seitenweise lesen: listSubscribers() liefert höchstens 5.000 Zeilen je Aufruf.
        $offset = 0;
        do {
            $rows = $this->repo->listSubscribers($filters, $offset, 5000);
            foreach ($rows as $row) {
                fputcsv($out, self::exportCells($row), ';', '"', '');
            }
            $offset += 5000;
            flush();
        } while (count($rows) === 5000);
        fclose($out);
        exit;
    }

    /**
     * Mail-Vorschau einer Kampagne als eigenständige Seite. Eigene, enge CSP: Inline-Stile und Bilder wie im
     * Postfach, keine Skripte, Einbettung nur in die Admin-Seite derselben Website.
     */
    public function streamPreview(int $id): never
    {
        $campaign = $this->repo->campaign($id);
        self::previewHeaders();
        if ($campaign === null) {
            http_response_code(404);
            exit;
        }
        $locale = (string) ($campaign['locale'] ?: 'de');
        echo NewsletterMailer::renderCampaign($campaign, ['email' => 'max@example.org', 'first_name' => 'Max', 'last_name' => 'Muster', 'locale' => $locale, 'optin_token' => str_repeat('0', 48)])['html'];
        exit;
    }

    /** Beispielmail in einem Layout (Reiter „Aussehen“), mit denselben Kopfzeilen wie die Vorschau einer Kampagne. */
    public function streamSample(string $layout): never
    {
        self::previewHeaders();
        echo NewsletterMailer::renderSample(NewsletterLayouts::valid($layout) ?: NewsletterLayouts::current());
        exit;
    }

    private static function previewHeaders(): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/html; charset=UTF-8');
        header_remove('Content-Security-Policy-Report-Only');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' https: data:; frame-ancestors 'self'; base-uri 'none'; form-action 'none'", true);
        header('X-Frame-Options: SAMEORIGIN', true);
        header('Cache-Control: no-store');
    }

    public function streamExport(string $name): bool
    {
        $path = NewsletterPrivacy::exportPath($name);
        if ($path === null || !is_file($path)) {
            return false;
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: no-store');
        readfile($path);
        exit;
    }

    // ── intern ──────────────────────────────────────────────────────────────

    /** @param array<string, scalar|null> $redirect */
    private function simple(bool $ok, string $successKey, string $errorKey, array $redirect): array
    {
        return ($ok ? ['success' => true, 'message' => (string) __($successKey)] : ['success' => false, 'error' => (string) __($errorKey)])
            + ['__redirect' => self::url($redirect)];
    }

    /** @param array<string, mixed> $post */
    private function saveSubscriber(array $post, int $id): array
    {
        $result = $this->repo->saveSubscriber($post + ['source' => 'admin'], $id);
        if (empty($result['success'])) {
            return $result + ['__redirect' => self::url(['section' => 'subscriber', 'id' => $id])];
        }
        $sent = false;
        if (!empty($post['send_confirmation']) && ($row = $this->repo->subscriber((int) $result['id'])) !== null && $row['status'] === 'pending') {
            $sent = NewsletterMailer::sendConfirmation($row, true);
        }

        return [
            'success' => true,
            'message' => (string) __($id > 0 ? 'newsletter.admin.subscriber_updated' : ($sent ? 'newsletter.admin.subscriber_created_confirm' : 'newsletter.admin.subscriber_created')),
            '__redirect' => self::url(['section' => 'subscriber', 'id' => (int) $result['id']]),
        ];
    }

    /** @param array<string, mixed> $post */
    private function bulk(array $post): array
    {
        $action = in_array($post['bulk_action'] ?? '', ['activate', 'unsubscribe', 'delete'], true) ? (string) $post['bulk_action'] : '';
        $ids = is_array($post['ids'] ?? null) ? $post['ids'] : [];
        if ($action === '' || $ids === []) {
            return ['success' => false, 'error' => (string) __('newsletter.admin.bulk_nothing'), '__redirect' => self::url(['section' => 'subscribers'])];
        }

        $count = $this->repo->bulkSubscribers($action, $ids);
        \CMS\AuditLogger::instance()->log(\CMS\AuditLogger::CAT_CONTENT, 'newsletter.subscribers.bulk', 'Sammelaktion für Newsletter-Abonnenten', 'newsletter_subscriber', null, [
            'action' => $action,
            'count' => $count,
            'ids' => array_slice(array_values(array_filter(array_map('intval', $ids))), 0, 200),
        ], $action === 'delete' ? 'warning' : 'info');

        return [
            'success' => true,
            'message' => sprintf((string) __('newsletter.admin.bulk_done'), $count),
            '__redirect' => self::url(['section' => 'subscribers']),
        ];
    }

    private function resendConfirmation(int $id): array
    {
        $row = $this->repo->subscriber($id);
        $ok = $row !== null && $row['status'] === 'pending' && NewsletterMailer::sendConfirmation($row, true);

        return $this->simple($ok, 'newsletter.admin.confirmation_sent', 'newsletter.error.confirmation_failed', ['section' => 'subscriber', 'id' => $id]);
    }

    /**
     * Import aus CSV-Text oder -Datei: Spalten email;first_name;last_name;segment (Kopfzeile optional).
     *
     * Audit 4.3.6 CSV-01: Mit Kopfzeile werden die Spalten über ihre Namen zugeordnet (IMPORT_HEADER_ALIASES, wie der Export sie
     * schreibt: email, first_name, last_name, status, segment, language …). Ein Export lässt sich so verlustfrei wieder einlesen;
     * früher las der Import die vierte Spalte immer als Thema, beim Export ist das der Status. Abgemeldete und unzustellbare
     * Adressen behalten ihren Status (keine Mail, keine Reaktivierung); „pending“ aus der Datei bleibt unbestätigt. Ohne Kopfzeile
     * gilt die bisherige Reihenfolge.
     *
     * @param array<string, mixed> $post
     */
    private function importSubscribers(array $post): array
    {
        $redirect = ['__redirect' => self::url(['section' => 'subscribers'])];
        $raw = is_string($post['csv'] ?? null) ? $post['csv'] : '';
        $file = $_FILES['csv_file'] ?? null;
        if (is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string) $file['tmp_name'])) {
            if ((int) $file['size'] > 5 * 1024 * 1024) {
                return ['success' => false, 'error' => (string) __('newsletter.error.import_too_large')] + $redirect;
            }
            $raw = (string) file_get_contents((string) $file['tmp_name']);
        }
        // Audit 4.2 AP-20.2-b (4.3.4): Zeichensatz wie bei den übrigen CSV-Importen (UTF-8/UTF-16 mit BOM, sonst Windows-1252).
        // Ohne Umwandlung lieferte NewsletterRepository::text() für Windows-1252-Namen still einen leeren Wert.
        try {
            $raw = CsvExchange::toUtf8($raw);
        } catch (\InvalidArgumentException) {
            return ['success' => false, 'error' => (string) __('newsletter.error.import_unreadable')] + $redirect;
        }
        CsvExchange::stripSeparatorLine($raw);
        $raw = trim($raw);
        if ($raw === '') {
            return ['success' => false, 'error' => (string) __('newsletter.error.import_empty')] + $redirect;
        }
        if (empty($post['consent_confirmed'])) {
            return ['success' => false, 'error' => (string) __('newsletter.error.import_consent')] + $redirect;
        }
        // Nur CR/LF trennen Zeilen: \R ohne /u trennte auch am Byte 0x85 (NEL), das in UTF-8 in Å, ą, х u. a. vorkommt.
        $lines = array_values(array_filter(
            preg_split('/\r\n|\r|\n/', $raw) ?: [],
            static fn (string $line): bool => trim($line) !== ''
        ));
        $firstLine = $lines[0] ?? '';
        $columns = self::importColumns(str_getcsv($firstLine, substr_count($firstLine, ';') >= substr_count($firstLine, ',') ? ';' : ',', '"', ''));
        if ($columns !== null) {
            array_shift($lines);
        }
        $columns ??= self::IMPORT_POSITIONAL_COLUMNS;
        $dataRows = count($lines);
        if ($dataRows > self::IMPORT_MAX_ROWS) {
            // Abweisen statt still abschneiden (bisher fielen Zeilen über der Grenze ohne Hinweis weg).
            return ['success' => false, 'error' => sprintf((string) __('newsletter.error.import_too_many_rows'), self::IMPORT_MAX_ROWS)] + $redirect;
        }
        $mode = ($post['import_status'] ?? '') === 'pending' ? 'pending' : 'active';
        $segmentDefault = NewsletterSettings::resolveSegment((string) ($post['segment'] ?? '')) ?: NewsletterSettings::defaultSegment();
        $created = $skipped = $invalid = 0;
        // 4.4.6: je 500 Zeilen eine Bestandsabfrage und eine Transaktion statt je Zeile; 20.000 Zeilen liefen sonst in die Zeitgrenze.
        $pdo = \CMS\Database::instance()->getPdo();
        foreach (array_chunk($lines, self::IMPORT_BLOCK) as $block) {
            if (function_exists('set_time_limit')) {
                @set_time_limit(120);
            }
            $rows = [];
            foreach ($block as $line) {
                $delimiter = substr_count($line, ';') >= substr_count($line, ',') ? ';' : ',';
                $cells = array_map('trim', str_getcsv($line, $delimiter, '"', ''));
                $cols = [];
                foreach ($columns as $index => $field) {
                    $cols[$field] = (string) ($cells[$index] ?? '');
                }
                $email = NewsletterRepository::normalizeEmail($cols['email'] ?? '');
                if ($email === '') {
                    $invalid++;
                    continue;
                }
                $rows[] = ['email' => $email] + $cols;
            }
            $known = $this->repo->existingEmails(array_column($rows, 'email'));
            $pending = [];
            $pdo->beginTransaction();
            try {
                foreach ($rows as $cols) {
                    // Auch doppelte Zeilen derselben Datei.
                    if (isset($known[$cols['email']])) {
                        $skipped++;
                        continue;
                    }
                    // Nur definierte Themen übernehmen (wie bei der öffentlichen Anmeldung), sonst das gewählte Standardthema.
                    $segment = NewsletterSettings::resolveSegment($cols['segment'] ?? '');
                    $status = self::importStatus(strtolower($cols['status'] ?? ''), $mode);
                    $result = $this->repo->saveSubscriber([
                        'email' => $cols['email'],
                        'first_name' => $cols['first_name'] ?? '',
                        'last_name' => $cols['last_name'] ?? '',
                        'segment_slug' => $segment !== '' ? $segment : $segmentDefault,
                        'locale' => strtolower($cols['language'] ?? '') === 'en' ? 'en' : 'de',
                        'status' => $status,
                        'source' => 'import',
                        'consent_text' => (string) __('newsletter.admin.import_consent_note'),
                    ]);
                    if (!empty($result['success'])) {
                        $created++;
                        $known[$cols['email']] = true;
                        if ($status === 'pending') {
                            $pending[] = (int) $result['id'];
                        }
                    }
                }
                if ($pdo->inTransaction()) {
                    $pdo->commit();
                }
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            // Erst nach dem Speichern: keine Bestätigungsmail zu einer zurückgenommenen Zeile.
            foreach ($pending as $id) {
                if (($row = $this->repo->subscriber($id)) !== null) {
                    NewsletterMailer::sendConfirmation($row, true);
                }
            }
        }

        return ['success' => true, 'message' => sprintf((string) __('newsletter.admin.import_done'), $created, $skipped, $invalid)] + $redirect;
    }

    /**
     * Zellen einer Exportzeile in der Reihenfolge von EXPORT_COLUMNS, gegen Formel-Injection in Tabellenprogrammen geschützt
     * (zentral, auch mit führenden Leerzeichen und Vollbreiten-Zeichen; der Import entfernt den vorangestellten Tab beim Trimmen).
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    public static function exportCells(array $row): array
    {
        $cells = [$row['email'], $row['first_name'], $row['last_name'], $row['status'], $row['segment_slug'], $row['locale'] ?? 'de', $row['source'], $row['created_at'], $row['consent_at'] ?? '', $row['confirmed_at'] ?? '', $row['unsubscribed_at'] ?? '', (int) ($row['user_id'] ?? 0) > 0 ? (string) (int) $row['user_id'] : ''];

        return array_map(static fn (mixed $v): string => CsvExchange::sanitizeCell($v), $cells);
    }

    /**
     * Spalten einer Kopfzeile (Index => Feld) oder `null`, wenn die erste Zeile keine Kopfzeile ist (keine Zelle mit einer bekannten
     * Bezeichnung der E-Mail-Spalte). Unbekannte Spalten werden ignoriert, die Reihenfolge ist beliebig.
     *
     * @param array<int, string|null> $cells
     * @return array<int, string>|null
     */
    public static function importColumns(array $cells): ?array
    {
        $normalize = static fn (string $label): string => trim((string) preg_replace('/[\s\-]+/u', '_', mb_strtolower(trim($label, " \t\n\r\0\x0B\"'\u{FEFF}"))), '_');
        $columns = [];
        foreach ($cells as $index => $label) {
            $label = $normalize((string) $label);
            foreach (self::IMPORT_HEADER_ALIASES as $field => $aliases) {
                if (in_array($label, $aliases, true) && !in_array($field, $columns, true)) {
                    $columns[$index] = $field;
                    break;
                }
            }
        }

        // Kopfzeile nur mit einer E-Mail-Spalte (sonst ist die erste Zeile eine Datenzeile).
        return in_array('email', $columns, true) ? $columns : null;
    }

    /**
     * Status eines importierten Eintrags: „unsubscribed“ und „bounced“ aus der Datei bleiben (keine Reaktivierung, keine Mail),
     * „pending“ bleibt unbestätigt; sonst gilt die Auswahl im Formular.
     */
    public static function importStatus(string $fromFile, string $mode): string
    {
        return in_array($fromFile, ['unsubscribed', 'bounced', 'pending'], true) ? $fromFile : $mode;
    }

    /** @param array<string, mixed> $post */
    private function saveCampaign(array $post, int $id, int $userId): array
    {
        $result = $this->repo->saveCampaign($post, $id, $userId);
        $savedId = (int) ($result['id'] ?? $id);
        $warning = !empty($result['success']) ? NewsletterDigestForm::afterSave($savedId, $post) : '';
        if ($warning !== '') {
            return ['success' => true, 'type' => 'warning', 'message' => $warning, 'id' => $savedId, '__redirect' => self::url(['section' => 'campaign', 'id' => $savedId])];
        }

        return (!empty($result['success']) ? ['success' => true, 'message' => (string) __('newsletter.admin.campaign_saved')] : $result)
            + ['id' => $savedId, '__redirect' => self::url(['section' => 'campaign', 'id' => $savedId])];
    }

    /** Layout der Mail einer Kampagne; leer = wie in den Einstellungen. @param array<string, mixed> $post */
    private function saveCampaignLayout(array $post, int $id): array
    {
        return $this->simple(
            $this->repo->setCampaignLayout($id, is_string($post['layout'] ?? null) ? $post['layout'] : ''),
            'newsletter.admin.campaign_layout_saved',
            'newsletter.error.campaign_not_sendable',
            ['section' => 'campaign', 'id' => $id]
        );
    }

    private function duplicateCampaign(int $id, int $userId): array
    {
        $campaign = $this->repo->campaign($id);
        if ($campaign === null) {
            return ['success' => false, 'error' => (string) __('newsletter.error.campaign_not_found'), '__redirect' => self::url(['section' => 'campaigns'])];
        }
        $campaign['name'] = sprintf((string) __('newsletter.admin.copy_of'), (string) $campaign['name']);
        $result = $this->repo->saveCampaign(NewsletterDigest::sources($campaign) + $campaign, 0, $userId);
        if (empty($result['success'])) {
            return ['success' => false, 'error' => (string) ($result['error'] ?? __('newsletter.admin.error_action_failed')), '__redirect' => self::url(['section' => 'campaign', 'id' => $id])];
        }

        NewsletterDigestForm::copy($campaign, (int) ($result['id'] ?? 0));

        return ['success' => true, 'message' => (string) __('newsletter.admin.campaign_duplicated'), '__redirect' => self::url(['section' => 'campaign', 'id' => (int) ($result['id'] ?? 0)])];
    }

    /** @param array<string, mixed> $post */
    private function testCampaign(array $post, int $id, string $userEmail): array
    {
        $campaign = $this->repo->campaign($id);
        $to = trim((string) ($post['test_email'] ?? '')) ?: $userEmail;
        if ($campaign === null) {
            return ['success' => false, 'error' => (string) __('newsletter.error.campaign_not_found'), '__redirect' => self::url(['section' => 'campaigns'])];
        }
        $result = NewsletterMailer::sendTest($campaign, $to, (string) ($campaign['locale'] ?: 'de'));

        return ($result['success']
            ? ['success' => true, 'message' => sprintf((string) __('newsletter.admin.test_sent'), $to)]
            : ['success' => false, 'error' => sprintf((string) __('newsletter.error.test_failed'), (string) ($result['error'] ?? ''))])
            + ['__redirect' => self::url(['section' => 'campaign', 'id' => $id])];
    }

    private function sendCampaign(int $id): array
    {
        $result = NewsletterDispatcher::start($id);
        if (!empty($result['success'])) {
            NewsletterDispatcher::run();

            return ['success' => true, 'message' => sprintf((string) __('newsletter.admin.campaign_started'), (int) $result['recipients']), '__redirect' => self::url(['section' => 'campaign', 'id' => $id])];
        }

        return ['success' => false, 'error' => (string) ($result['error'] ?? ''), '__redirect' => self::url(['section' => 'campaign', 'id' => $id])];
    }

    /** @param array<string, mixed> $post */
    private function scheduleCampaign(array $post, int $id): array
    {
        $result = NewsletterDispatcher::schedule($id, (string) ($post['scheduled_at'] ?? ''));

        return ($result['success'] ? ['success' => true, 'message' => (string) __('newsletter.admin.campaign_scheduled')] : $result)
            + ['__redirect' => self::url(['section' => 'campaign', 'id' => $id])];
    }

    private function retryFailed(int $id): array
    {
        $count = NewsletterDispatcher::retryFailed($id);
        if ($count > 0) {
            NewsletterDispatcher::run();
        }

        return ($count > 0
            ? ['success' => true, 'message' => sprintf((string) __('newsletter.admin.retry_done'), $count)]
            : ['success' => false, 'error' => (string) __('newsletter.admin.retry_none')])
            + ['__redirect' => self::url(['section' => 'campaign', 'id' => $id])];
    }

    /** @param array<string, mixed> $post */
    private function saveTemplate(array $post, int $id): array
    {
        $result = $this->repo->saveTemplate($post, $id);
        $savedId = (int) ($result['id'] ?? $id);

        return (!empty($result['success']) ? ['success' => true, 'message' => (string) __('newsletter.admin.template_saved')] : $result)
            + ['__redirect' => self::url(['section' => 'template', 'id' => $savedId])];
    }

    /** @param array<string, mixed> $post */
    private function saveSettings(array $post): array
    {
        $tab = in_array($post['settings_tab'] ?? '', self::SETTINGS_TABS, true) ? (string) $post['settings_tab'] : 'general';
        $redirect = ['__redirect' => self::url(['section' => 'settings', 'tab' => $tab !== 'general' ? $tab : null])];
        // Ungültige Adressen würde save() kommentarlos leeren – dann lieber nichts speichern und es sagen.
        $invalid = NewsletterSettings::invalidEmailKeys($post, self::TAB_KEYS[$tab]);
        if ($invalid !== []) {
            $labels = array_map(static fn (string $key): string => (string) __($key === 'reply_to_email' ? 'newsletter.admin.set_reply_to' : 'newsletter.admin.set_sender_email'), $invalid);

            return ['success' => false, 'error' => implode(', ', $labels) . ': ' . __('newsletter.error.email_invalid')] + $redirect;
        }
        $accent = is_string($post['accent_color'] ?? null) ? trim($post['accent_color']) : '';
        if ($tab === 'appearance' && $accent !== '' && NewsletterColors::hex($accent) === '') {
            return ['success' => false, 'error' => (string) __('newsletter.admin.set_accent_invalid')] + $redirect;
        }
        $rejected = new \CMS\Http\RejectedInput();
        $post = $rejected->numbers($post, ['confirm_expiry_days' => NewsletterSettings::int('confirm_expiry_days'), 'batch_size' => NewsletterSettings::int('batch_size')], [
            'confirm_expiry_days' => (string) __('newsletter.admin.set_expiry'),
            'batch_size' => (string) __('newsletter.admin.set_batch_size'),
        ]);
        NewsletterSettings::save($post, self::TAB_KEYS[$tab]);
        $result = $rejected->result((string) __('newsletter.admin.settings_saved'));
        if ($tab === 'general') {
            CacheManager::instance()->delete('newsletter_dns_' . md5(NewsletterSettings::senderEmail()));
            $this->repo->mergeNamedSegments();
            $default = NewsletterSettings::defaultSegment();
            $notes = [];
            if (is_string($post['default_segment'] ?? null) && NewsletterSettings::resolveSegment($post['default_segment']) === '') {
                $notes[] = sprintf((string) __('newsletter.admin.default_segment_replaced'), NewsletterSettings::segments()[$default]['de'] ?? $default);
            }
            $double = NewsletterSettings::duplicateSegmentNames();
            if ($double !== []) {
                $notes[] = sprintf((string) __('newsletter.admin.segments_same_name'), implode(', ', $double));
            }
            if ($notes !== []) {
                $result = ['type' => 'warning', 'message' => $result['message'] . ' ' . implode(' ', $notes)] + $result;
            }
        }

        return $result + $redirect;
    }

    /**
     * SPF, DMARC und BIMI der Absenderdomain (10 Minuten zwischengespeichert). DKIM braucht den Selektor des
     * Mailanbieters und wird nur als Hinweis geführt.
     *
     * @return array<string, array{ok: bool|null, host: string}>
     */
    private function dnsDiagnostics(): array
    {
        $sender = NewsletterSettings::senderEmail();
        $domain = strtolower((string) substr(strrchr($sender, '@') ?: '', 1));
        if ($domain === '' || !function_exists('dns_get_record')) {
            return [];
        }
        $cache = CacheManager::instance();
        $key = 'newsletter_dns_' . md5($sender);
        $cached = $cache->get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $lookup = static function (string $host, string $needle): bool {
            foreach (@dns_get_record($host, DNS_TXT) ?: [] as $record) {
                if (str_contains(strtolower((string) ($record['txt'] ?? '')), $needle)) {
                    return true;
                }
            }

            return false;
        };
        $result = [
            'spf' => ['ok' => $lookup($domain, 'v=spf1'), 'host' => $domain],
            'dmarc' => ['ok' => $lookup('_dmarc.' . $domain, 'v=dmarc1'), 'host' => '_dmarc.' . $domain],
            'bimi' => ['ok' => $lookup('default._bimi.' . $domain, 'v=bimi1'), 'host' => 'default._bimi.' . $domain],
            'dkim' => ['ok' => null, 'host' => '<selector>._domainkey.' . $domain],
        ];
        $cache->set($key, $result, 600);

        return $result;
    }
}
