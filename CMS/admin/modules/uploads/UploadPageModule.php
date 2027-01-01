<?php
declare(strict_types=1);

/**
 * Upload-Seite in der Verwaltung (4.5.2): Einstellungen und Einladungen.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Auth;
use CMS\Http\ListPagination;
use CMS\Services\ContentEditPermission;
use CMS\Services\Forms\FormSpamGuard;
use CMS\Services\PublicUpload\PublicUploadSettings;
use CMS\Services\PublicUpload\UploadInbox;
use CMS\Services\PublicUpload\UploadInvitationMailer;
use CMS\Services\PublicUpload\UploadInvitationService;
use CMS\Services\PublicUpload\UploadNotifier;
use CMS\Services\PublicUpload\UploadPage;
use CMS\Services\PublicUpload\UploadRepository;
use CMS\Services\PublicUpload\UploadText;
use CMS\Services\PublicUpload\UploadTypePolicy;
use CMS\Services\UserService;
use CMS\WP_Error;

final class UploadPageModule
{
    private const PER_PAGE = 25;
    private const SUBMISSIONS = 100;
    /** Link einer gerade angelegten Einladung: einmal angezeigt, dann vergessen */
    private const LINK_KEY = 'upload_invitation_link';
    private const SWITCHES = ['enabled', 'access_login', 'access_password', 'access_invitation', 'access_open', 'consent_required'];

    private readonly PublicUploadSettings $settings;
    private readonly UploadInvitationService $invitations;

    public function __construct()
    {
        $this->settings = PublicUploadSettings::getInstance();
        $this->invitations = UploadInvitationService::getInstance();
    }

    /** @param array<string, string> $replace */
    public static function text(string $key, array $replace = []): string
    {
        return UploadText::t('public_upload.admin.' . $key, null, $replace);
    }

    public static function can(string $capability): bool
    {
        return Auth::instance()->hasCapability($capability);
    }

    /** @param array<string, int|string> $query */
    public static function url(string $tab, array $query = []): string
    {
        return UploadPage::ADMIN_ROUTE . '?' . http_build_query(['tab' => $tab] + $query);
    }

    // ── Ansichten ──────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function requestContext(): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            return ['data' => []];
        }
        $tab = self::string($_GET, 'tab');
        $mayInvite = self::can(UploadPage::INVITE_CAPABILITY);
        $tabs = array_values(array_filter(['settings', 'invitations'], static fn (string $name): bool => $name === 'settings' ? self::can(UploadPage::SETTINGS_CAPABILITY) : $mayInvite));
        $tab = in_array($tab, $tabs, true) ? $tab : (string) ($tabs[0] ?? '');
        $data = ['tab' => $tab, 'tabs' => $tabs, 'ready' => UploadRepository::getInstance()->ready(), 'page_enabled' => UploadPage::isEnabled()];
        if ($tab !== 'invitations') {
            return ['data' => $data + $this->settingsData()];
        }
        $views = dirname(__DIR__, 2) . '/views/uploads/';
        if (!$data['ready'] || !isset($_GET['id'])) {
            return ['section' => 'invitations', 'view_file' => $views . 'page-invitations.php', 'data' => $data + ($data['ready'] ? $this->invitationsData() : [])];
        }
        $invitation = $this->invitations->find(self::number($_GET, 'id'));
        if ($invitation === null) {
            $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => self::text('invitation_missing')];
            header('Location: ' . self::url('invitations'), true, 303);
            exit;
        }

        return ['section' => 'invitation', 'view_file' => $views . 'page-invitation.php', 'page_title' => (string) $invitation['label'], 'data' => $data + $this->invitationData($invitation)];
    }

    /** @return array<string, mixed> */
    private function settingsData(): array
    {
        $roles = UserService::getInstance()->getAvailableRoles();

        return [
            'settings' => $this->settings->all(),
            'has_password' => $this->settings->hasPassword(),
            'conflict' => UploadPage::conflict(),
            'captcha' => FormSpamGuard::captchaAvailable(),
            'roles' => array_map(strval(...), is_array($roles) ? $roles : []),
            'accounts' => array_map(static fn (array $account): string => $account['name'], UploadNotifier::getInstance()->candidates()),
            'url' => rtrim((string) SITE_URL, '/') . UploadPage::path('de'),
            'url_en' => rtrim((string) SITE_URL, '/') . UploadPage::path('en'),
        ];
    }

    /** @return array<string, mixed> */
    private function invitationsData(): array
    {
        $pagination = ListPagination::resolve($this->invitations->count(), max(1, self::number($_GET, 'page')), self::PER_PAGE);

        return [
            'pagination' => $pagination,
            'invitations' => $this->invitations->list(self::PER_PAGE, ($pagination['page'] - 1) * self::PER_PAGE),
            'usable' => $this->usable(),
            'defaults' => $this->settings->all(),
            'link' => null,
        ];
    }

    /** @param array<string, mixed> $invitation @return array<string, mixed> */
    private function invitationData(array $invitation): array
    {
        $link = $_SESSION[self::LINK_KEY] ?? null;
        unset($_SESSION[self::LINK_KEY]);
        $filter = ['invitation_id' => (int) $invitation['id']];

        return [
            'invitation' => $invitation,
            'link' => is_array($link) && ($link['id'] ?? 0) === (int) $invitation['id'] ? (string) $link['url'] : '',
            'usable' => $this->usable(),
            'submissions' => UploadRepository::getInstance()->list($filter, self::SUBMISSIONS),
            'submission_count' => UploadRepository::getInstance()->count($filter),
            'may_open' => self::can(UploadInbox::CAPABILITY),
        ];
    }

    /** Nimmt die Seite Einladungen gerade an? */
    private function usable(): bool
    {
        return UploadPage::isEnabled() && in_array('invitation', $this->settings->accessModes(), true);
    }

    // ── Aktionen ───────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function handlePost(array $post): array
    {
        $action = self::string($post, 'action');
        $capability = $action === 'save_settings' ? UploadPage::SETTINGS_CAPABILITY : UploadPage::INVITE_CAPABILITY;
        if (!self::can($capability)) {
            return ['success' => false, 'error' => self::text('denied')];
        }
        if (!UploadRepository::getInstance()->ready()) {
            return ['success' => false, 'error' => self::text('not_ready')];
        }
        $id = self::number($post, 'invitation_id');

        return match ($action) {
            'save_settings' => $this->save($post),
            'create_invitation' => $this->create($post),
            'resend_invitation' => $this->resend($id, $post),
            'revoke_invitation' => $this->revoke($id),
            default => ['success' => false, 'error' => self::text('unknown_action')],
        };
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function save(array $post): array
    {
        $input = is_array($post['settings'] ?? null) ? $post['settings'] : [];
        $values = array_intersect_key($input, PublicUploadSettings::DEFAULTS);
        foreach (self::SWITCHES as $key) {
            $values[$key] = empty($input[$key]) ? '0' : '1';
        }
        foreach (['groups', 'login_roles', 'notify_users'] as $key) {
            $values[$key] = self::strings($post[$key] ?? null);
        }
        $values['disabled_extensions'] = array_values(array_diff(array_merge(...array_values(UploadTypePolicy::UPLOAD_GROUPS)), self::strings($post['extensions'] ?? null)));
        $values['password'] = self::string($post, 'new_password');
        $values['remove_password'] = !empty($post['remove_password']);
        $values['confirm_open'] = !empty($post['confirm_open']);
        // Die Prüfung der Adresse baut einen zweiten Router auf; gebraucht wird sie nur beim Einschalten.
        $conflict = $values['enabled'] === '1' && !$this->settings->bool('enabled') ? UploadPage::conflictText(UploadPage::conflict()) : '';
        $result = $this->settings->save($values, $conflict);
        $back = ['__redirect' => self::url('settings')];
        if (!$result['success']) {
            $errors = array_values(array_unique($result['errors']));

            return ['success' => false, 'error' => count($errors) === 1 ? $errors[0] : self::text('save_failed'), 'details' => count($errors) === 1 ? [] : $errors] + $back;
        }

        return ['success' => true, 'message' => $result['message']] + $back;
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function create(array $post): array
    {
        $result = $this->invitations->create($post, ContentEditPermission::currentUserId());
        if ($result instanceof WP_Error) {
            return ['success' => false, 'error' => $result->get_error_message(), '__redirect' => self::url('invitations')];
        }
        UploadInbox::audit('public_uploads.invitation_created', 'Einladung zur Upload-Seite angelegt', $result['id']);

        return $this->deliver($result['id'], $result['token'], $post, 'created');
    }

    /** @param array<string, mixed> $post @return array<string, mixed> */
    private function resend(int $id, array $post): array
    {
        $days = self::number($post, 'days');
        $token = $this->invitations->renew($id, $days > 0 ? $days : null);
        if ($token === null) {
            return ['success' => false, 'error' => self::text('invitation_missing'), '__redirect' => self::url('invitations')];
        }
        UploadInbox::audit('public_uploads.invitation_renewed', 'Einladung zur Upload-Seite mit neuem Link versehen', $id);

        return $this->deliver($id, $token, $post, 'renewed');
    }

    /**
     * Mail senden, wenn eine Adresse eingetragen ist, und den Link einmal anzeigen.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function deliver(int $id, #[\SensitiveParameter] string $token, array $post, string $done): array
    {
        $locale = self::string($post, 'mail_locale') === 'en' ? 'en' : 'de';
        $invitation = (array) $this->invitations->find($id);
        $_SESSION[self::LINK_KEY] = ['id' => $id, 'url' => UploadInvitationService::url($token, $locale)];
        $back = ['__redirect' => self::url('invitations', ['id' => $id])];
        $email = (string) ($invitation['email'] ?? '');
        if ($email === '') {
            return ['success' => true, 'message' => self::text($done)] + $back;
        }
        if (!(new UploadInvitationMailer())->send($invitation, $token, $locale)) {
            return ['success' => true, 'type' => 'warning', 'message' => self::text('mail_failed', ['{email}' => $email])] + $back;
        }

        return ['success' => true, 'message' => self::text($done . '_sent', ['{email}' => $email])] + $back;
    }

    /** @return array<string, mixed> */
    private function revoke(int $id): array
    {
        $done = $this->invitations->revoke($id);
        if ($done) {
            UploadInbox::audit('public_uploads.invitation_revoked', 'Einladung zur Upload-Seite widerrufen', $id);
        }

        return ($done ? ['success' => true, 'message' => self::text('revoked')] : ['success' => false, 'error' => self::text('invitation_missing')])
            + ['__redirect' => $this->invitations->find($id) !== null ? self::url('invitations', ['id' => $id]) : self::url('invitations')];
    }

    // ── Eingaben ───────────────────────────────────────────────────────────

    /** @param array<string, mixed> $values */
    private static function string(array $values, string $key): string
    {
        return is_scalar($values[$key] ?? null) ? trim((string) $values[$key]) : '';
    }

    /** @param array<string, mixed> $values */
    private static function number(array $values, string $key): int
    {
        return is_numeric($values[$key] ?? null) ? max(0, (int) $values[$key]) : 0;
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        return array_values(array_map(strval(...), array_filter(is_array($value) ? $value : [], is_scalar(...))));
    }
}
