<?php
/**
 * Öffentliche Upload-Seite (4.5.2): `/upload` und `/en/upload`. Zeigt Zugang, Formular und Dank, nimmt Dateien über UploadIntake an.
 *
 * Die Ausgabe läuft über die Vorlage `page` des Themes; den Inhalt liefern `views/upload/access.php`, `form.php` und `done.php`, ein Theme ersetzt
 * sie mit gleichnamigen Dateien unter `upload/`. Jede Antwort ist privat, ohne Verweisadresse und für Suchmaschinen gesperrt.
 *
 * @package CMSv2\Core\Services\PublicUpload
 */

declare(strict_types=1);

namespace CMS\Services\PublicUpload;

use CMS\CacheManager;
use CMS\Hooks;
use CMS\Logger;
use CMS\Router;
use CMS\Routing\ContentVisibility;
use CMS\Security;
use CMS\Services\Forms\FormSpamGuard;
use CMS\Services\Security\CaptchaService;
use CMS\Services\SEOService;
use CMS\ThemeManager;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

final class UploadPageController
{
    /** Zusatz zum Einladungslink: Die Zwischenseite war schon da. */
    public const HOP_PARAMETER = 'hop';
    public const DONE_PARAMETER = 'done';
    /** Nur die Sicherheitsprüfung: `upload-page.js` holt nach einem Fehler eine neue, ohne die Seite neu zu laden. */
    public const CHECK_PARAMETER = 'check';
    public const PASSWORD_ACTION = 'unlock';
    private const PASSWORD_CSRF = 'public_upload_password';
    private const VIEWS = ['access', 'form', 'done'];

    private static ?self $instance = null;

    private string $locale = 'de';
    private bool $assets = false;

    public static function getInstance(): self
    {
        return self::$instance ??= new self(PublicUploadSettings::getInstance(), UploadAccess::getInstance(), UploadIntake::getInstance());
    }

    public function __construct(private readonly PublicUploadSettings $settings, private readonly UploadAccess $access, private readonly UploadIntake $intake)
    {
    }

    public function show(): void
    {
        $this->prepare();
        $token = InvitationLink::token() ?: $this->string($_GET, UploadInvitationService::PARAM);
        if ($token !== '') {
            $this->enter($token);

            return;
        }
        if (isset($_GET[self::CHECK_PARAMETER])) {
            $this->check();

            return;
        }
        if (isset($_GET[self::DONE_PARAMETER])) {
            $reference = $this->finished($this->string($_GET, self::DONE_PARAMETER));
            if ($reference === '') {
                $this->redirect();
            }
            $this->done($reference);

            return;
        }
        $notice = $this->session('notice');
        if ($notice !== '') {
            unset($_SESSION[UploadAccess::SESSION_KEY]['notice']);
        }
        $grant = $this->access->grant();
        if ($grant === null && $notice === '' && $this->access->invitationLapsed()) {
            $notice = 'invitation';
        }
        $error = $notice === 'invitation' ? UploadText::t('public_upload.error.invitation', $this->locale) : '';
        $grant === null ? $this->gate($error) : $this->form($grant, $error !== '' ? ['error' => $error] : []);
    }

    public function handle(): void
    {
        $this->prepare();
        $action = $this->string($_POST, 'action');
        if ($action === self::PASSWORD_ACTION) {
            $this->unlock();
        } elseif ($action !== '' || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
            $this->json();
        } else {
            $this->simple();
        }
    }

    // ── Zugang ─────────────────────────────────────────────────────────────

    /** Einladungslink einlösen und die Adresse ohne ihn zeigen. */
    private function enter(#[\SensitiveParameter] string $token): void
    {
        // Das Sitzungs-Cookie ist SameSite=Strict und fehlt beim Klick aus dem Mailprogramm. Eine neue Sitzung verdrängte hier eine Anmeldung;
        // die Zwischenseite ruft die Adresse deshalb noch einmal von der Website selbst aus auf.
        if (!isset($_COOKIE[session_name()]) && !isset($_GET[self::HOP_PARAMETER])) {
            $this->hop($token);

            return;
        }
        if ($this->access->acceptInvitation($token, $this->locale) instanceof WP_Error) {
            $_SESSION[UploadAccess::SESSION_KEY]['notice'] = 'invitation';
        } else {
            unset($_SESSION[UploadAccess::SESSION_KEY]['notice']);
        }
        $this->redirect();
    }

    private function hop(#[\SensitiveParameter] string $token): void
    {
        $href = self::e(self::base() . $this->path() . '?' . UploadInvitationService::PARAM . '=' . rawurlencode($token) . '&' . self::HOP_PARAMETER . '=1');
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="' . $this->locale . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer"><meta http-equiv="refresh" content="0;url=' . $href . '">'
            . '<title>' . self::e($this->heading()) . '</title><link rel="stylesheet" href="' . self::e(\cms_asset_url('css/upload-page.css')) . '"></head>'
            . '<body class="cms-upload-hop"><main><h1>' . self::e($this->heading()) . '</h1><p><a href="' . $href . '">' . self::e($this->t('continue')) . '</a></p></main></body></html>';
    }

    private function unlock(): void
    {
        $error = '';
        if (!Security::instance()->verifyToken($_POST['csrf_token'] ?? null, self::PASSWORD_CSRF)) {
            $error = UploadText::t('public_upload.error.csrf', $this->locale);
        } else {
            $result = $this->access->unlock($this->string($_POST, 'upload_password'), $this->locale);
            if (!$result instanceof WP_Error) {
                $this->redirect();
            }
            $error = $result->get_error_message();
        }
        http_response_code(403);
        $this->gate($error, 'password');
    }

    private function gate(string $error = '', string $field = ''): void
    {
        $options = $this->access->options();
        $this->render('access', [
            'error' => $error,
            'field' => $field,
            'intro' => $this->settings->text('intro', $this->locale),
            'login_url' => $options['login'] ? self::base() . ContentVisibility::loginRedirectPath(Router::instance()->getRequestLocale()) : '',
            'denied_role' => $options['denied_role'],
            'password' => $options['password'],
            'password_action' => self::PASSWORD_ACTION,
            'invitation' => in_array('invitation', $options['modes'], true),
            'csrf_token' => $options['password'] ? Security::instance()->generateToken(self::PASSWORD_CSRF) : '',
        ]);
    }

    // ── Hochladen ──────────────────────────────────────────────────────────

    private function json(): void
    {
        $answer = UploadIntake::postTooLarge()
            ? ['success' => false, 'status' => 413, 'code' => 'chunk', 'error' => UploadText::t('public_upload.error.chunk', $this->locale)]
            : $this->intake->handle($_POST, $_FILES, $this->locale);
        if (!empty($answer['success']) && is_string($answer['reference'] ?? null)) {
            $_SESSION[UploadAccess::SESSION_KEY]['done'] = $answer['reference'];
        }
        http_response_code((int) $answer['status']);
        header('Content-Type: application/json; charset=utf-8');
        unset($answer['status']);
        echo json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function simple(): void
    {
        $answer = $this->intake->submit($_POST, $_FILES, $this->locale);
        if ($answer['success']) {
            $_SESSION[UploadAccess::SESSION_KEY]['done'] = $answer['reference'];
            $this->redirect('?' . self::DONE_PARAMETER . '=1');
        }
        http_response_code((int) $answer['status']);
        $grant = $this->access->grant();
        $grant === null ? $this->gate((string) $answer['error']) : $this->form($grant, $answer, $_POST);
    }

    /** Kleines Dokument mit neuer Sicherheitsprüfung und neuem Zeitstempel. */
    private function check(): void
    {
        $grant = $this->access->grant();
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="' . $this->locale . '"><head><title>' . self::e($this->heading()) . '</title></head><body>';
        if ($grant !== null) {
            echo '<input type="hidden" name="' . FormSpamGuard::TIME_FIELD . '" value="' . self::e(FormSpamGuard::timestampToken(UploadIntake::FORM_KEY)) . '"><div data-upload-captcha>' . UploadIntake::captchaHtml($grant) . '</div>';
        }
        echo '</body></html>';
    }

    /**
     * @param array<string, mixed> $answer Fehler mit `error` und, wenn bekannt, `field`
     * @param array<string, mixed> $post schon eingetragene Angaben
     */
    private function form(UploadGrant $grant, array $answer = [], array $post = []): void
    {
        $started = $this->string($post, FormSpamGuard::TIME_FIELD);
        $this->assets = true;
        $allowed = $this->settings->allowedExtensions();
        $types = [];
        foreach ((array) $this->settings->get('groups') as $group) {
            $types[(string) $group] = array_values(array_intersect($allowed, UploadTypePolicy::UPLOAD_GROUPS[$group] ?? []));
        }
        $types['extra'] = array_values(array_diff($allowed, ...array_values($types)));
        $fields = [];
        foreach (['name' => 190, 'email' => 190, 'message' => 5000] as $field => $length) {
            $state = (string) $this->settings->get('field_' . $field);
            if ($state !== 'off') {
                $fields[$field] = ['required' => $state === 'required', 'value' => UploadText::clean($this->string($post, $field), $length, $field === 'message'), 'length' => $length];
            }
        }
        $limits = $grant->limits;
        $simple = UploadIntake::simpleLimits($grant);
        $captcha = UploadIntake::captchaHtml($grant);
        if ($captcha !== '') {
            $this->captchaAssets();
        }
        $this->render('form', [
            'error' => (string) ($answer['error'] ?? ''),
            'field' => (string) ($answer['field'] ?? ''),
            // Den Browser lässt kein Server eine Dateiauswahl vorbelegen.
            'choose_again' => $post !== [] && $answer !== [],
            'intro' => $this->settings->text('intro', $this->locale),
            'privacy' => $this->settings->text('privacy', $this->locale),
            'types' => array_filter($types),
            'extensions' => $allowed,
            'limits' => $limits,
            'limits_text' => $this->limitsText('limits', $limits),
            'simple_text' => $simple->fileBytes < $limits->fileBytes || $simple->files < $limits->files || $simple->submissionBytes < $limits->submissionBytes ? $this->limitsText('limits_simple', $simple) : '',
            'fields' => $fields,
            'consent' => $this->intake->consentText($this->locale),
            'consented' => $this->string($post, 'consent') === '1',
            'captcha' => $captcha,
            'csrf_token' => UploadIntake::csrfToken(),
            // Eine noch gültige Marke bleibt, sonst müsste nach einer Korrektur jemand noch einmal warten.
            'time_token' => FormSpamGuard::verifyTimestamp($started, UploadIntake::FORM_KEY) !== null ? $started : UploadIntake::timeToken(),
            'time_field' => FormSpamGuard::TIME_FIELD,
            'honeypot' => FormSpamGuard::HONEYPOT_FIELD,
            'script_texts' => $this->scriptTexts(),
        ]);
    }

    /** Vorgangsnummer für den Dank: die gewünschte, wenn sie aus dieser Sitzung stammt (zwei Fenster zugleich), sonst die letzte. */
    private function finished(string $wanted): string
    {
        $drafts = $_SESSION[UploadAccess::SESSION_KEY]['drafts'] ?? [];

        return $wanted !== '' && in_array($wanted, array_column(is_array($drafts) ? $drafts : [], 'done'), true) ? $wanted : $this->session('done');
    }

    private function done(string $reference): void
    {
        $own = $this->settings->text('thanks', $this->locale);
        $this->render('done', [
            'reference' => $reference,
            'thanks' => $own !== '' ? $own : $this->t('thanks'),
            'again' => $this->access->grant() !== null,
        ]);
    }

    private function limitsText(string $key, UploadLimits $limits): string
    {
        return $this->t($key, ['{files}' => (string) $limits->files, '{file}' => UploadText::bytes($limits->fileBytes, $this->locale), '{total}' => UploadText::bytes($limits->submissionBytes, $this->locale)]);
    }

    /** @return array<string, string> Texte für `upload-page.js` */
    private function scriptTexts(): array
    {
        $texts = [];
        foreach (['waiting', 'uploading', 'finishing', 'uploaded', 'rejected', 'interrupted', 'choose_again', 'remove', 'cancelled', 'retrying', 'resume', 'failed', 'check_list', 'unknown_type', 'duplicate', 'progress', 'sent'] as $name) {
            $texts[$name] = $this->t('js.' . $name);
        }
        foreach (['no_files', 'too_many_files', 'file_too_large', 'submission_too_large', 'empty'] as $name) {
            $texts[$name] = UploadText::t('public_upload.error.' . $name, $this->locale);
        }

        return $texts;
    }

    // ── Ausgabe ────────────────────────────────────────────────────────────

    private function prepare(): void
    {
        $this->locale = UploadPage::textLocale();
        CacheManager::instance()->sendResponseHeaders('private');
        if (!headers_sent()) {
            header('Referrer-Policy: no-referrer', true);
            header('X-Robots-Tag: noindex, nofollow', true);
        }
    }

    /** @param array<string, mixed> $data */
    private function render(string $view, array $data): void
    {
        $action = self::base() . $this->path();
        $data += ['action' => $action, 'locale' => $this->locale];
        $content = '';
        $file = self::viewPath($view);
        $level = ob_get_level();
        ob_start();
        try {
            (static function (string $__file, array $upload, \Closure $t, \Closure $e): void {
                include $__file;
            })($file, $data, $this->t(...), self::e(...));
            $content = (string) ob_get_clean();
        } catch (\Throwable $exception) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            Logger::instance()->withChannel('public.uploads')->error('Die Upload-Seite konnte nicht ausgegeben werden.', ['view' => $view, 'exception' => $exception::class, 'location' => basename($exception->getFile()) . ':' . $exception->getLine()]);
            $content = '<p role="alert">' . self::e(UploadText::t('public_upload.error.write', $this->locale)) . '</p>';
        }

        $title = $view === 'done' ? $this->t('thanks_heading') : $this->heading();
        $site = defined('SITE_NAME') ? (string) SITE_NAME : '';
        $seo = SEOService::getInstance();
        $seo->setRequestMeta([
            'title' => $title . ($site !== '' ? ' ' . (trim($seo->getTitleSeparator()) ?: '|') . ' ' . $site : ''),
            'og_title' => $title,
            'twitter_title' => $title,
            'description' => '',
            'canonical_url' => rtrim((string) SITE_URL, '/') . $this->path(),
            'robots_index' => false,
            'robots_follow' => false,
        ]);
        Hooks::addAction('head', static function (): void {
            echo '<link rel="stylesheet" href="' . self::e(\cms_asset_url('css/upload-page.css')) . '">' . "\n";
        }, 40);
        if ($this->assets) {
            Hooks::addAction('body_end', static function (): void {
                echo '<script src="' . self::e(\cms_asset_url('js/upload-page.js')) . '" defer></script>' . "\n";
            }, 20);
        }
        ThemeManager::instance()->render('page', [
            'title' => $title,
            'page' => ['id' => 0, 'title' => $title, 'slug' => trim($this->path(), '/'), 'content' => $content, 'meta_description' => '', 'content_updated_at' => ''],
            'contentLocale' => Router::instance()->getRequestLocale(),
        ]);
    }

    private function captchaAssets(): void
    {
        $paths = CaptchaService::assetPaths();
        Hooks::addAction('head', static function () use ($paths): void {
            echo '<link rel="stylesheet" href="' . self::e(\cms_asset_url($paths['css'])) . '">' . "\n";
        }, 41);
        Hooks::addAction('body_end', static function () use ($paths): void {
            echo '<script type="module" src="' . self::e(\cms_asset_url($paths['js'])) . '"></script>' . "\n";
        }, 21);
    }

    private static function viewPath(string $view): string
    {
        if (!in_array($view, self::VIEWS, true)) {
            throw new \InvalidArgumentException('Unbekannte Ansicht der Upload-Seite.');
        }
        try {
            $theme = rtrim(ThemeManager::instance()->getThemePath(), '/\\');
        } catch (\Throwable) {
            $theme = '';
        }
        $own = $theme . '/upload/' . $view . '.php';

        return $theme !== '' && is_file($own) ? $own : rtrim((string) ABSPATH, '/\\') . '/views/upload/' . $view . '.php';
    }

    private function heading(): string
    {
        return $this->settings->text('heading', $this->locale) ?: $this->t('heading');
    }

    private function path(): string
    {
        return UploadPage::path(Router::instance()->getRequestLocale());
    }

    /** Unterordner der Installation (`/cms`) oder ''. Router und Anmeldung liefern Pfade ohne ihn. */
    private static function base(): string
    {
        return defined('SITE_URL_PATH') ? rtrim((string) SITE_URL_PATH, '/') : '';
    }

    /** Zur Seite selbst, auf der aufgerufenen Domain. */
    private function redirect(string $query = ''): never
    {
        Router::instance()->redirect(self::base() . $this->path() . $query, 303);
        exit;
    }

    /** @param array<string, string> $replace */
    private function t(string $key, array $replace = []): string
    {
        return UploadText::t('public_upload.page.' . $key, $this->locale, $replace);
    }

    private function session(string $key): string
    {
        $value = $_SESSION[UploadAccess::SESSION_KEY][$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /** @param array<string, mixed> $values */
    private function string(array $values, string $key): string
    {
        return is_scalar($values[$key] ?? null) ? (string) $values[$key] : '';
    }

    /** Eckige Klammern als Zeichencode: Ein eingegebener Shortcode bleibt so überall Text. */
    private static function e(string $value): string
    {
        return strtr(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), ['[' => '&#91;', ']' => '&#93;']);
    }
}
