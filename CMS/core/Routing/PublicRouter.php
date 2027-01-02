<?php
/**
 * Public Router Module
 *
 * @package CMSv2\Core
 */

declare(strict_types=1);

namespace CMS\Routing;

use CMS\AuditLogger;
use CMS\Auth;
use CMS\Database;
use CMS\Logger;
use CMS\Router;
use CMS\Security;
use CMS\Services;
use CMS\Services\Cookies\CookiePage;
use CMS\Services\Cookies\CookiePageController;
use CMS\Services\PublicUpload\UploadPage;
use CMS\Services\PublicUpload\UploadPageController;
use CMS\ThemeManager;

if (!defined('ABSPATH')) {
    exit;
}

final class PublicRouter
{
    public function __construct(private readonly Router $router)
    {
    }

    public function registerRoutes(): void
    {
        $this->router->addRoute('GET', '/media-proxy.php', [$this, 'redirectLegacyMediaProxy']);
        $this->router->addRoute('POST', '/media-proxy.php', [$this, 'handleLegacyMediaProxyUpload']);
        $this->router->addRoute('GET', '/media-file', [$this, 'handleMediaDelivery']);

        $this->router->addRoute('GET', '/cms-login', [$this, 'renderLogin']);
        $this->router->addRoute('POST', '/cms-login', [$this, 'handleLogin']);
        $this->router->addRoute('GET', '/cms-register', [$this, 'renderRegister']);
        $this->router->addRoute('POST', '/cms-register', [$this, 'handleRegister']);
        $this->router->addRoute('GET', '/cms-password-forgot', [$this, 'renderForgotPassword']);
        $this->router->addRoute('POST', '/cms-password-forgot', [$this, 'handleForgotPassword']);
        // Bestätigungslinks: GET prüft nur und zeigt die Schaltfläche, erst der POST löst ein (Mailfilter rufen Links vorab ab).
        $this->router->addRoute('GET', Services\EmailVerificationService::PATH, [$this, 'renderVerifyEmail']);
        $this->router->addRoute('POST', Services\EmailVerificationService::PATH, [$this, 'handleVerifyEmail']);
        $this->router->addRoute('GET', Services\EmailChangeService::PATH, [$this, 'renderConfirmEmailChange']);
        $this->router->addRoute('POST', Services\EmailChangeService::PATH, [$this, 'handleConfirmEmailChange']);

        $this->router->addRoute('GET', '/login', [$this, 'redirectLegacyLogin']);
        $this->router->addRoute('POST', '/login', [$this, 'handleLogin']);
        $this->router->addRoute('GET', '/register', [$this, 'redirectLegacyRegister']);
        $this->router->addRoute('POST', '/register', [$this, 'handleRegister']);
        $this->router->addRoute('GET', '/forgot-password', [$this, 'redirectLegacyForgotPassword']);
        $this->router->addRoute('POST', '/forgot-password', [$this, 'handleForgotPassword']);
        $this->router->addRoute('GET', '/logout', [$this, 'handleLogout']);
        $this->router->addRoute('POST', '/logout', [$this, 'handleLogout']);

        $this->router->addRoute('GET', '/mfa-challenge', [$this, 'renderMfaChallenge']);
        $this->router->addRoute('POST', '/mfa-challenge', [$this, 'handleMfaChallenge']);
        $this->router->addRoute('GET', '/mfa-setup', [$this, 'renderMfaSetup']);
        $this->router->addRoute('POST', '/mfa-setup', [$this, 'handleMfaSetup']);
        $this->router->addRoute('POST', '/mfa-disable', [$this, 'handleMfaDisable']);

        $this->router->addRoute('GET', '/order', [$this, 'renderOrder']);
        $this->router->addRoute('POST', '/order', [$this, 'handleOrder']);
        $this->router->addRoute('POST', '/comments/post', [$this, 'handleCommentPost']);
        $this->router->addYieldingRoute('GET', '/cookies', [$this, 'renderCookiePreferencesPage'], static fn (): bool => CookiePage::isTaken('/cookies'));
        $this->router->addRoute('GET', '/cookie-einstellungen', [$this, 'renderOldCookieAddress']);
        $this->router->addYieldingRoute('GET', '/cookie-settings', [$this, 'redirectToCookiePage'], static fn (): bool => CookiePage::isTaken('/cookie-settings'));
        $this->router->addYieldingRoute('GET', UploadPage::PATH, [$this, 'renderUploadPage'], static fn (): bool => !UploadPage::isEnabled());
        $this->router->addYieldingRoute('POST', UploadPage::PATH, [$this, 'handleUploadPage'], static fn (): bool => !UploadPage::isEnabled());
        $this->router->addRoute('GET', '/health', [$this, 'renderHealth']);
        // „Als Benutzer ansehen“ (4.5.4): Die Ansicht beendet schon der Bootstrap; hier bleibt nur der Weg zurück.
        $this->router->addRoute('POST', '/view-as/end', fn () => $this->router->redirect(Auth::isAdmin() ? '/admin/users' : '/', 303));
    }

    /**
     * Minimaler Health-Endpunkt für Monitoring (Website-Zustand → Systemprüfung).
     * Nur aktiv, wenn `monitor_health_endpoint_enabled` = 1; gibt keine Systemdetails preis.
     */
    public function renderHealth(): void
    {
        $enabled = Services\OptionStore::getInstance()->get('monitor_health_endpoint_enabled', '0') === '1';
        $dbOk = false;
        try {
            // Echte DB-Probe – der Options-Cache allein sagt nichts über die Verbindung aus.
            $dbOk = (string) Database::instance()->get_var('SELECT 1') === '1';
        } catch (\Throwable) {
        }

        if (!$enabled && $dbOk) {
            $this->router->render404();
            return;
        }

        if (!headers_sent()) {
            http_response_code($dbOk ? 200 : 503);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, private');
            header('X-Robots-Tag: noindex');
        }

        echo json_encode(['status' => $dbOk ? 'ok' : 'error', 'database' => $dbOk ? 'ok' : 'error']);
        exit;
    }

    public function redirectLegacyMediaProxy(): void
    {
        Logger::instance()->warning('Legacy media-proxy route used; redirecting to member media.', [
            'method' => 'GET',
            'path' => '/media-proxy.php',
            'remote_addr' => Security::getClientIp(),
        ]);

        $this->router->redirect($this->getLocalizedPublicPath('/member/media'), 302);
    }

    public function handleLegacyMediaProxyUpload(): void
    {
        Logger::instance()->warning('Legacy media-proxy upload route used; delegating to FileUploadService.', [
            'method' => 'POST',
            'path' => '/media-proxy.php',
            'remote_addr' => Security::getClientIp(),
        ]);

        $result = Services\FileUploadService::getInstance()->handleUploadRequest();
        http_response_code((int)($result['status'] ?? 200));
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($result['data'] ?? ['error' => 'Unbekannter Fehler'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public function handleMediaDelivery(): void
    {
        Services\MediaDeliveryService::getInstance()->handleRequest();
    }

    public function renderLogin(): void
    {
        $safeRedirectParts = $this->resolveAllowedRedirectParts($_GET['redirect'] ?? null);
        $safeRedirectTarget = $this->buildAllowedRedirectTarget($safeRedirectParts);

        if (Auth::instance()->isLoggedIn()) {
            // Audit 4.3.6 REFS-19: wie nach der Anmeldung (Admins ins Dashboard, Mitglieder direkt auf die Startseite).
            $this->redirectToSafeTarget($this->resolveAllowedRedirectParts($this->resolveSuccessfulLoginRedirect($safeRedirectTarget)));
            return;
        }

        $passkeyPayload = [
            'available' => false,
            'options_json' => '{}',
        ];

        try {
            $authManager = \CMS\Auth\AuthManager::instance();
            if ($authManager->isPasskeyAvailable()) {
                $options = $authManager->getPasskeyLoginOptions();
                $_SESSION['login_passkey_challenge'] = (string)($options['challenge'] ?? '');
                $_SESSION['login_passkey_challenge_at'] = time();
                $passkeyPayload = [
                    'available' => true,
                    'options_json' => json_encode(
                        $options['options'] ?? new \stdClass(),
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                    ) ?: '{}',
                ];
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('public-router')->warning('Passkey login payload could not be prepared.', [
                'exception' => $e,
            ]);
        }

        Services\CmsAuthPageService::getInstance()->render('login', [
            'login_redirect' => $safeRedirectTarget,
            'passkey_payload' => $passkeyPayload,
        ]);
    }

    public function handleLogin(): void
    {
        $security = Security::instance();
        $redirectTarget = $this->normalizeAllowedRedirectTarget($_POST['redirect'] ?? $_GET['redirect'] ?? null);
        $loginInputForRedirect = $this->requestString($_POST['username'] ?? $_POST['email'] ?? '', 254);
        $defaultPendingRedirect = $this->resolvePendingLoginRedirect($redirectTarget, $loginInputForRedirect);
        $loginPagePath = $this->buildLoginPagePath($redirectTarget);

        if (!$security->verifyToken($this->requestString($_POST['csrf_token'] ?? '', 128), 'login')) {
            $_SESSION['error'] = 'Sicherheitsüberprüfung fehlgeschlagen.';
            $this->router->redirect($this->appendLoginErrorCode($loginPagePath, 'security'));
            return;
        }

        $action = $this->requestString($_POST['action'] ?? 'password_login', 40);

        if ($action === 'passkey_login') {
            $challenge = (string)($_SESSION['login_passkey_challenge'] ?? '');
            $challengeAt = (int)($_SESSION['login_passkey_challenge_at'] ?? 0);
            unset($_SESSION['login_passkey_challenge'], $_SESSION['login_passkey_challenge_at']);

            // SEC-410-18: Challenge höchstens 5 Minuten gültig (einmalig war sie schon).
            if ($challenge === '' || $challengeAt < time() - 300) {
                $_SESSION['error'] = 'Die Passkey-Challenge ist abgelaufen. Bitte erneut versuchen.';
                $this->router->redirect($this->appendLoginErrorCode($loginPagePath, 'passkey'));
                return;
            }

            $clientDataJson = $this->base64UrlDecode($this->requestString($_POST['client_data_json'] ?? '', 8192));
            $authenticatorData = $this->base64UrlDecode($this->requestString($_POST['authenticator_data'] ?? '', 8192));
            $signature = $this->base64UrlDecode($this->requestString($_POST['signature'] ?? '', 8192));
            $credentialId = $this->requestString($_POST['credential_id'] ?? '', 2048);

            if ($clientDataJson === '' || $authenticatorData === '' || $signature === '' || $credentialId === '') {
                $_SESSION['error'] = 'Die Passkey-Antwort war unvollständig. Bitte erneut versuchen.';
                $this->router->redirect($this->appendLoginErrorCode($loginPagePath, 'passkey'));
                return;
            }

            $result = \CMS\Auth\AuthManager::instance()->authenticateViaPasskey(
                $clientDataJson,
                $authenticatorData,
                $signature,
                $credentialId,
                $challenge
            );

            if ($result === true) {
                unset($_SESSION['auth_redirect_after_login']);
                $this->redirectToSafeTarget($this->resolveAllowedRedirectParts($this->resolveSuccessfulLoginRedirect($redirectTarget)));
                return;
            }

            if ($result === 'MFA_REQUIRED') {
                $_SESSION['auth_redirect_after_login'] = $defaultPendingRedirect;
                $this->router->redirect($this->getLocalizedPublicPath('/mfa-challenge'));
                return;
            }

            $_SESSION['error'] = (string)$result;
            $this->setAuthFormOldValues('login', [
                'username' => $this->requestString($_POST['username'] ?? '', 254),
                'email' => $this->requestString($_POST['email'] ?? '', 254),
            ]);
            $this->router->redirect($this->appendLoginErrorCode($loginPagePath, 'passkey'));
            return;
        }

        if ($action === 'ldap_login') {
            // 4.3.0 (W4.5): Anmeldung mit Firmenkonto. Fehlschläge führen zurück auf die LDAP-Variante des Formulars.
            $loginInput = $this->requestString($_POST['username'] ?? '', 254);
            $password = Auth::passwordInput($_POST['password'] ?? '');
            $result = Auth::instance()->loginViaLdap($loginInput, $password, !empty($_POST['remember']));

            if ($result === true) {
                unset($_SESSION['auth_redirect_after_login']);
                $this->redirectToSafeTarget($this->resolveAllowedRedirectParts($this->resolveSuccessfulLoginRedirect($redirectTarget)));
            } elseif ($result === 'MFA_REQUIRED') {
                $_SESSION['auth_redirect_after_login'] = $defaultPendingRedirect;
                $this->router->redirect($this->getLocalizedPublicPath('/mfa-challenge'));
            } else {
                $_SESSION['error'] = (string) $result;
                $this->setAuthFormOldValues('login', ['username' => $loginInput]);
                $ldapPath = $loginPagePath . (str_contains($loginPagePath, '?') ? '&' : '?') . 'method=ldap';
                $this->router->redirect($this->appendLoginErrorCode($ldapPath, 'invalid'));
            }
            return;
        }

        $loginInput = $this->requestString($_POST['username'] ?? $_POST['email'] ?? '', 254);
        $password = Auth::passwordInput($_POST['password'] ?? '');
        $result = Auth::instance()->login($loginInput, $password, !empty($_POST['remember']));

        if ($result === true) {
            unset($_SESSION['auth_redirect_after_login']);
            $this->redirectToSafeTarget($this->resolveAllowedRedirectParts($this->resolveSuccessfulLoginRedirect($redirectTarget)));
        } elseif ($result === 'MFA_REQUIRED') {
            $_SESSION['auth_redirect_after_login'] = $defaultPendingRedirect;
            $this->router->redirect($this->getLocalizedPublicPath('/mfa-challenge'));
        } else {
            $_SESSION['error'] = $result;
            $this->setAuthFormOldValues('login', [
                'username' => (string)$loginInput,
                'remember' => !empty($_POST['remember']) ? '1' : '0',
            ]);
            $this->router->redirect($this->appendLoginErrorCode($loginPagePath, 'invalid'));
        }
    }

    private function renderMfaHeadAssets(): string
    {
        $css = function_exists('cms_asset_url') ? \cms_asset_url('css/cms-mfa.css') : '/assets/css/cms-mfa.css';
        $html = '<link rel="stylesheet" href="' . htmlspecialchars($css, ENT_QUOTES, 'UTF-8') . '">';

        if (class_exists(\CMS\ThemeManager::class)) {
            ob_start();
            try {
                \CMS\ThemeManager::instance()->renderSiteFavicon();
            } catch (\Throwable) {
            }
            $html .= (string) ob_get_clean();
        }

        return $html;
    }

    public function renderMfaChallenge(): void
    {
        Services\FixedTextTranslator::bufferFor($this->router->getRequestLocale());
        if (empty($_SESSION['mfa_pending_user_id'])) {
            $this->router->redirect($this->getPublicAuthPath('login'));
            return;
        }

        $security = Security::instance();
        $csrfToken = $security->generateToken('mfa_challenge');
        $mfaChallengePath = $this->getLocalizedPublicPath('/mfa-challenge');
        $loginPath = $this->getPublicAuthPath('login');
        $documentLang = htmlspecialchars($this->getCurrentDocumentLang(), ENT_QUOTES, 'UTF-8');
        $error = $_SESSION['error'] ?? null;
        unset($_SESSION['error']);

        // Audit 4.3.6 AUTH-01: Konten mit Passkey (User Verification) bestätigen hier per Passkey, nicht nur per TOTP-Code.
        $authManager = \CMS\Auth\AuthManager::instance();
        $methods = ['totp' => true, 'passkey' => false, 'backup' => false];
        $passkeyOptionsJson = '';
        try {
            $methods = $authManager->pendingSecondFactorMethods();
            if ($methods['passkey']) {
                $options = $authManager->getPendingPasskeyOptions();
                if ($options !== null) {
                    $passkeyOptionsJson = (string) (json_encode(
                        $options['options'],
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                    ) ?: '');
                }
            }
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('public-router')->warning('MFA challenge methods could not be prepared.', [
                'exception' => $e,
            ]);
        }
        $showCode = !empty($methods['totp']) || !empty($methods['backup']) || $passkeyOptionsJson === '';
        $codeOnlyBackup = empty($methods['totp']) && !empty($methods['backup']);

        $lead = $passkeyOptionsJson !== ''
            ? (!empty($methods['totp'])
                ? 'Bestätige die Anmeldung mit deinem Passkey oder mit dem 6-stelligen Code aus deiner Authenticator-App.'
                : 'Bestätige die Anmeldung mit deinem Passkey (PIN, Fingerabdruck oder Gesichtserkennung).')
            : 'Gib den 6-stelligen Code aus deiner Authenticator-App ein.';

        echo '<!DOCTYPE html><html lang="' . $documentLang . '"><head>'
            . '<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Zwei-Faktor-Authentifizierung – ' . htmlspecialchars(SITE_NAME) . '</title>'
            . $this->renderMfaHeadAssets()
            . '</head><body class="cms-mfa-body">'
            . '<div class="cms-mfa-card">'
            . '<h2 class="cms-mfa-title">🔐 Zwei-Faktor-Authentifizierung</h2>'
            . '<p class="cms-mfa-lead">' . htmlspecialchars($lead, ENT_QUOTES, 'UTF-8') . '</p>';

        if ($error) {
            echo '<div class="cms-mfa-alert cms-mfa-alert--error" role="alert">❌ '
                . htmlspecialchars((string)$error) . '</div>';
        }

        if ($passkeyOptionsJson !== '') {
            echo '<form id="cms-mfa-passkey-form" method="POST" action="' . htmlspecialchars($mfaChallengePath, ENT_QUOTES, 'UTF-8') . '"'
                . ' data-options="' . htmlspecialchars($passkeyOptionsJson, ENT_QUOTES, 'UTF-8') . '">'
                . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrfToken) . '">'
                . '<input type="hidden" name="mfa_method" value="passkey">'
                . '<input type="hidden" name="client_data_json" value="">'
                . '<input type="hidden" name="authenticator_data" value="">'
                . '<input type="hidden" name="signature" value="">'
                . '<input type="hidden" name="credential_id" value="">'
                . '<div class="cms-mfa-field">'
                . '<button type="button" id="cms-mfa-passkey-button" class="cms-mfa-submit" aria-describedby="cms-mfa-passkey-message">🔑 Mit Passkey bestätigen</button>'
                . '<div id="cms-mfa-passkey-message" class="cms-mfa-hint" role="alert"></div>'
                . '</div>'
                . '</form>'
                . '<script ' . $security->nonceAttr() . '>' . self::MFA_PASSKEY_SCRIPT . '</script>';
        } elseif (!empty($methods['passkey'])) {
            echo '<div class="cms-mfa-alert cms-mfa-alert--info" role="status">'
                . 'Die Anmeldung mit Passkey ist auf dieser Website gerade nicht verfügbar. Nutze einen Backup-Code oder wende dich an die Verwaltung der Website.'
                . '</div>';
        }

        if ($showCode) {
            $label = $codeOnlyBackup ? 'Backup-Code' : 'Authenticator-Code';
            echo '<form method="POST" action="' . htmlspecialchars($mfaChallengePath, ENT_QUOTES, 'UTF-8') . '" autocomplete="off">'
                . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrfToken) . '">'
                . '<div class="cms-mfa-field">'
                . '<label class="cms-mfa-label" for="cms-mfa-code">' . $label . '</label>'
                . ($codeOnlyBackup
                    ? '<input type="text" id="cms-mfa-code" name="totp_code" maxlength="12" required autocomplete="one-time-code" class="cms-mfa-input">'
                    : '<input type="text" id="cms-mfa-code" name="totp_code" inputmode="numeric" pattern="\d{6}" maxlength="6" required'
                        . ($passkeyOptionsJson === '' ? ' autofocus' : '') . ' autocomplete="one-time-code" class="cms-mfa-input" placeholder="000000">')
                . '</div>'
                . '<button type="submit" class="cms-mfa-submit">✅ Bestätigen</button>'
                . '</form>';
        }

        // Eigenes Feld (4.4.6): Das Feld für die App nimmt nur sechs Ziffern an, ein Backup-Code hat acht Zeichen.
        if ($showCode && !$codeOnlyBackup && !empty($methods['backup'])) {
            echo '<details class="cms-mfa-backup"><summary>Kein Zugriff auf die App?</summary>'
                . '<form method="POST" action="' . htmlspecialchars($mfaChallengePath, ENT_QUOTES, 'UTF-8') . '" autocomplete="off">'
                . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrfToken) . '">'
                . '<p class="cms-mfa-hint">Gib einen deiner Backup-Codes ein. Jeder Code gilt nur einmal.</p>'
                . '<div class="cms-mfa-field">'
                . '<label class="cms-mfa-label" for="cms-mfa-backup-code">Backup-Code</label>'
                . '<input type="text" id="cms-mfa-backup-code" name="totp_code" maxlength="12" required autocomplete="off" autocapitalize="characters" spellcheck="false" class="cms-mfa-input">'
                . '</div>'
                . '<button type="submit" class="cms-mfa-submit">Mit Backup-Code anmelden</button>'
                . '</form></details>';
        }

        echo '<p class="cms-mfa-back"><a href="' . htmlspecialchars($loginPath, ENT_QUOTES, 'UTF-8') . '">← Zurück zum Login</a></p>'
            . '</div></body></html>';
    }

    /**
     * Audit 4.3.6 AUTH-01: Passkey-Abfrage auf `/mfa-challenge` (navigator.credentials.get mit den Optionen aus `data-options`).
     * Wie auf der Loginseite: Inline-Skript mit Nonce, nur `value`/`textContent`-Zuweisungen (Trusted Types).
     */
    private const MFA_PASSKEY_SCRIPT = <<<'JS'
(function () {
    var form = document.getElementById('cms-mfa-passkey-form');
    var button = document.getElementById('cms-mfa-passkey-button');
    var message = document.getElementById('cms-mfa-passkey-message');
    if (!form || !button) {
        return;
    }
    if (!window.PublicKeyCredential || !navigator.credentials) {
        if (message) {
            message.textContent = 'Dieser Browser unterstützt keine Passkeys.';
        }
        button.disabled = true;
        return;
    }
    var toBase64Url = function (buffer) {
        var bytes = new Uint8Array(buffer);
        var binary = '';
        bytes.forEach(function (byte) { binary += String.fromCharCode(byte); });
        return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
    };
    var fromBase64Url = function (value) {
        var normalized = value.replace(/-/g, '+').replace(/_/g, '/');
        var binary = atob(normalized + '==='.slice((normalized.length + 3) % 4));
        var bytes = new Uint8Array(binary.length);
        for (var i = 0; i < binary.length; i += 1) {
            bytes[i] = binary.charCodeAt(i);
        }
        return bytes.buffer;
    };
    var busy = false;
    button.addEventListener('click', function () {
        if (busy) {
            return;
        }
        busy = true;
        button.disabled = true;
        if (message) {
            message.textContent = '';
        }
        var parsed = JSON.parse(form.getAttribute('data-options') || '{}');
        var publicKey = Object.assign({}, parsed.publicKey && typeof parsed.publicKey === 'object' ? parsed.publicKey : parsed);
        if (typeof publicKey.challenge === 'string') {
            publicKey.challenge = fromBase64Url(publicKey.challenge);
        }
        if (Array.isArray(publicKey.allowCredentials)) {
            publicKey.allowCredentials = publicKey.allowCredentials.map(function (credential) {
                var clone = Object.assign({}, credential);
                if (typeof clone.id === 'string') {
                    clone.id = fromBase64Url(clone.id);
                }
                return clone;
            });
        }
        navigator.credentials.get({ publicKey: publicKey }).then(function (credential) {
            if (!credential || !credential.response) {
                throw new Error('no credential');
            }
            form.querySelector('[name="client_data_json"]').value = toBase64Url(credential.response.clientDataJSON);
            form.querySelector('[name="authenticator_data"]').value = toBase64Url(credential.response.authenticatorData);
            form.querySelector('[name="signature"]').value = toBase64Url(credential.response.signature);
            form.querySelector('[name="credential_id"]').value = credential.id || '';
            form.submit();
        }).catch(function () {
            busy = false;
            button.disabled = false;
            if (message) {
                message.textContent = 'Die Bestätigung mit dem Passkey ist fehlgeschlagen. Bitte erneut versuchen.';
            }
            button.focus();
        });
    });
}());
JS;

    public function handleMfaChallenge(): void
    {
        $security = Security::instance();

        if (!$security->verifyToken($_POST['csrf_token'] ?? '', 'mfa_challenge')) {
            $_SESSION['error'] = 'Sicherheitsüberprüfung fehlgeschlagen.';
            $this->router->redirect($this->getLocalizedPublicPath('/mfa-challenge'));
            return;
        }

        $pendingUserId = (int)($_SESSION['mfa_pending_user_id'] ?? 0);
        if ($pendingUserId === 0) {
            $this->router->redirect($this->getPublicAuthPath('login'));
            return;
        }

        $authManager = \CMS\Auth\AuthManager::instance();
        if ($this->requestString($_POST['mfa_method'] ?? '', 20) === 'passkey') {
            // Audit 4.3.6 AUTH-01: Passkey als zweiter Schritt.
            $mfaResult = $authManager->verifyMfaPasskey(
                $this->base64UrlDecode($this->requestString($_POST['client_data_json'] ?? '', 8192)),
                $this->base64UrlDecode($this->requestString($_POST['authenticator_data'] ?? '', 8192)),
                $this->base64UrlDecode($this->requestString($_POST['signature'] ?? '', 8192)),
                $this->requestString($_POST['credential_id'] ?? '', 2048)
            );
        } else {
            $code = $this->requestString($_POST['totp_code'] ?? '', 12);
            $mfaResult = $authManager->verifyMfa($code);
        }
        if ($mfaResult !== true) {
            $_SESSION['error'] = is_string($mfaResult) && $mfaResult !== ''
                ? $mfaResult
                : 'Ungültiger oder abgelaufener Code. Bitte erneut versuchen.';
            $this->router->redirect($this->getLocalizedPublicPath('/mfa-challenge'));
            return;
        }

        AuditLogger::instance()->log(
            AuditLogger::CAT_SECURITY,
            'login_mfa_success',
            'Login mit MFA erfolgreich.',
            'user',
            $pendingUserId,
            ['ip' => $security->getClientIp()],
            'info'
        );

        $this->redirectToSafeTarget($this->resolveAllowedRedirectParts($this->consumePostLoginRedirect()));
    }

    /** So lange nach dem Anzeigen bleibt der QR-Code von `/mfa-setup` über weitere Aufrufe derselben Sitzung gleich. */
    private const int MFA_SETUP_REUSE_SECONDS = 600;

    private static function forgetMfaSetup(): void
    {
        unset($_SESSION['mfa_setup_secret'], $_SESSION['mfa_setup_user'], $_SESSION['mfa_setup_at']);
    }

    public function renderMfaSetup(): void
    {
        if (!Auth::instance()->isLoggedIn()) {
            $this->router->redirect($this->getPublicAuthPath('login'));
            return;
        }

        $userId = (int)$_SESSION['user_id'];
        if (Auth::instance()->isMfaEnabled($userId)) {
            $this->setMemberAlert('info', '2FA ist bereits aktiv.');
            $this->router->redirect($this->getLocalizedPublicPath('/member/security'));
            return;
        }

        $auth = Auth::instance();
        $security = Security::instance();
        Services\FixedTextTranslator::bufferFor($this->router->getRequestLocale());
        // Ein vertipptes Passwort oder ein falscher Code verwirft den schon gescannten QR-Code nicht (4.4.6).
        $startedAt = (int) ($_SESSION['mfa_setup_at'] ?? 0);
        $hadSetup = $startedAt > 0 && (int) ($_SESSION['mfa_setup_user'] ?? 0) === $userId;
        try {
            $setup = $hadSetup && time() - $startedAt <= self::MFA_SETUP_REUSE_SECONDS
                ? $auth->setupMfaSecret($userId, (string) ($_SESSION['mfa_setup_secret'] ?? ''))
                : $auth->setupMfaSecret($userId);
        } catch (Services\WeakEncryptionKeyException) {
            // Audit 4.3.6 (PRIV-06): ohne sicheren Schlüssel kein neues TOTP-Geheimnis; Meldung statt Fehlerseite.
            self::forgetMfaSetup();
            $this->renderMfaSetupUnavailable();
            return;
        }
        // Bestätigt wird nur das hier angezeigte Secret (nicht ein in einer anderen Sitzung erzeugtes).
        $newSecret = !hash_equals((string) ($_SESSION['mfa_setup_secret'] ?? ''), (string) $setup['secret']);
        if ($newSecret || !$hadSetup) {
            $_SESSION['mfa_setup_secret'] = (string) $setup['secret'];
            $_SESSION['mfa_setup_user'] = $userId;
            $_SESSION['mfa_setup_at'] = time();
        }
        $csrfToken = $security->generateToken('mfa_setup');
        $mfaSetupPath = $this->getLocalizedPublicPath('/mfa-setup');
        $documentLang = htmlspecialchars($this->getCurrentDocumentLang(), ENT_QUOTES, 'UTF-8');
        $error = $_SESSION['error'] ?? null;
        $success = $_SESSION['success'] ?? null;
        unset($_SESSION['error'], $_SESSION['success']);

        echo '<!DOCTYPE html><html lang="' . $documentLang . '"><head>'
            . '<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>2FA einrichten – ' . htmlspecialchars(SITE_NAME) . '</title>'
            . $this->renderMfaHeadAssets()
            . '</head><body class="cms-mfa-body">'
            . '<div class="cms-mfa-card cms-mfa-card--wide">'
            . '<h2 class="cms-mfa-title">🔐 Zwei-Faktor-Authentifizierung einrichten</h2>'
            . '<p class="cms-mfa-lead">Scanne den QR-Code mit deiner Authenticator-App (z. B. Google Authenticator, Authy) und gib anschließend den 6-stelligen Code ein.</p>';

        // 4.1.0: Hinweis bei MFA-Zwang – Alternative Passkey (mit PIN/Biometrie) über die Sicherheitsseite.
        $currentUser = $auth->currentUser();
        $ssoFresh = \CMS\Auth\SSO\EntraSsoService::isFreshSsoSession($userId);
        if ($currentUser !== null && Services\Security\MfaEnforcementService::getInstance()->isRequiredFor($currentUser)) {
            echo '<div class="cms-mfa-alert cms-mfa-alert--info" role="status">'
                . 'Für deine Rolle ist ein zweiter Faktor verpflichtend. Alternativ kannst du auf der '
                . '<a href="' . htmlspecialchars($this->getLocalizedPublicPath('/member/security'), ENT_QUOTES, 'UTF-8') . '">Sicherheitsseite</a> einen Passkey mit PIN oder Biometrie einrichten.'
                . '</div>';
            if ((int) ($_SESSION[\CMS\Auth\SSO\EntraSsoService::SESSION_SSO_USER] ?? 0) === $userId) {
                // 4.1.0 (1c): SSO-Anmeldung ohne MFA-Nachweis im Token.
                echo '<div class="cms-mfa-alert cms-mfa-alert--info" role="status">'
                    . 'Deine Microsoft-Anmeldung hat keinen zweiten Faktor nachgewiesen. Bitte MFA in Entra ID '
                    . '(Conditional Access) aktivieren lassen oder hier lokal einrichten.'
                    . '</div>';
            }
        }

        if ($error) {
            echo '<div class="cms-mfa-alert cms-mfa-alert--error" role="alert">❌ '
                . htmlspecialchars((string)$error) . '</div>';
            if ($hadSetup && $newSecret) {
                echo '<div class="cms-mfa-alert cms-mfa-alert--info" role="status">Der QR-Code ist neu. Entferne den alten Eintrag in deiner App und scanne noch einmal.</div>';
            }
        }

        if ($success) {
            echo '<div class="cms-mfa-alert cms-mfa-alert--success" role="status">✅ '
                . htmlspecialchars((string)$success) . '</div>';
        }

        $qrDataUri = (string) ($setup['qr_data_uri'] ?? '');
        if (str_starts_with($qrDataUri, 'data:image/')) {
            echo '<div class="cms-mfa-qr">'
                . '<img src="' . htmlspecialchars($qrDataUri, ENT_QUOTES, 'UTF-8') . '" alt="QR-Code für Authenticator" width="200" height="200">'
                . '</div>';
        }

        echo '<div class="cms-mfa-secret">'
            . htmlspecialchars((string)$setup['secret'])
            . '</div>'
            . '<p class="cms-mfa-hint">Falls du den QR-Code nicht scannen kannst, gib den obigen Schlüssel manuell in deiner App ein.</p>'
            . '<form method="POST" action="' . htmlspecialchars($mfaSetupPath, ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrfToken) . '">'
            . '<div class="cms-mfa-field">'
            . '<label class="cms-mfa-label" for="cms-mfa-setup-password">Aktuelles Passwort</label>'
            . '<input type="password" id="cms-mfa-setup-password" name="current_password"' . ($ssoFresh ? '' : ' required') . ' autocomplete="current-password" class="cms-mfa-input">'
            . (\CMS\Auth\AuthManager::instance()->directoryBinding($userId) !== null ? '<p class="cms-mfa-hint">Gib das Passwort deines Firmenkontos ein.</p>' : '')
            . ($ssoFresh ? '<p class="cms-mfa-hint">Du hast dich eben mit Microsoft angemeldet – das Passwort kannst du leer lassen.</p>' : '')
            . '</div>'
            . '<div class="cms-mfa-field">'
            . '<label class="cms-mfa-label" for="cms-mfa-setup-code">Bestätigungscode aus der App</label>'
            . '<input type="text" id="cms-mfa-setup-code" name="totp_code" inputmode="numeric" pattern="\d{6}" maxlength="6" required autocomplete="one-time-code" '
            . 'class="cms-mfa-input" placeholder="000000">'
            . '</div>'
            . '<button type="submit" class="cms-mfa-submit">✅ 2FA aktivieren</button>'
            . '</form>'
            . '<p class="cms-mfa-back"><a href="' . htmlspecialchars($this->getLocalizedPublicPath('/member/security'), ENT_QUOTES, 'UTF-8') . '">← Zurück zur Sicherheitsseite</a></p>'
            . '</div></body></html>';
    }

    public function handleMfaSetup(): void
    {
        if (!Auth::instance()->isLoggedIn()) {
            $this->router->redirect($this->getPublicAuthPath('login'));
            return;
        }

        $security = Security::instance();
        if (!$security->verifyToken($_POST['csrf_token'] ?? '', 'mfa_setup')) {
            $_SESSION['error'] = 'Sicherheitsüberprüfung fehlgeschlagen.';
            $this->router->redirect($this->getLocalizedPublicPath('/mfa-setup'));
            return;
        }

        $userId = (int)$_SESSION['user_id'];
        $code = $this->requestString($_POST['totp_code'] ?? '', 12);

        // Eine übernommene Sitzung darf keinen eigenen Authenticator hinterlegen. 4.1.0 (1c): Bei SSO-Konten ohne
        // bekanntes Passwort gilt die frische Microsoft-Anmeldung (≤ 10 min) dieser Sitzung als Re-Auth.
        $currentPassword = (string)($_POST['current_password'] ?? '');
        $reauth = $currentPassword === '' && \CMS\Auth\SSO\EntraSsoService::isFreshSsoSession($userId)
            ? true
            : Auth::instance()->verifyCurrentPassword($userId, $currentPassword);
        if ($reauth !== true) {
            $_SESSION['error'] = (string)$reauth;
            $this->router->redirect($this->getLocalizedPublicPath('/mfa-setup'));
            return;
        }

        $sessionSecret = (string)($_SESSION['mfa_setup_secret'] ?? '');
        try {
            $confirmed = $sessionSecret !== '' && Auth::instance()->confirmMfaSetup($userId, $code, $sessionSecret);
        } catch (Services\WeakEncryptionKeyException) {
            self::forgetMfaSetup();
            $_SESSION['error'] = Services\WeakEncryptionKeyException::MFA_USER_MESSAGE;
            $this->router->redirect($this->getLocalizedPublicPath('/mfa-setup'));
            return;
        }
        if (!$confirmed) {
            $_SESSION['error'] = 'Ungültiger Code. Gib den aktuellen Code aus deiner App ein.';
            $this->router->redirect($this->getLocalizedPublicPath('/mfa-setup'));
            return;
        }

        self::forgetMfaSetup();
        $codes = \CMS\Auth\MFA\BackupCodesManager::instance()->generate($userId);
        $this->setMemberAlert('success', '2FA wurde erfolgreich aktiviert.', ['backup_codes' => $codes]);
        $this->router->redirect($this->getLocalizedPublicPath('/member/security'));
    }

    /** Audit 4.3.6 (PRIV-06): /mfa-setup ohne sicheren Schlüssel – Hinweis statt QR-Code und Formular. */
    private function renderMfaSetupUnavailable(): void
    {
        $documentLang = htmlspecialchars($this->getCurrentDocumentLang(), ENT_QUOTES, 'UTF-8');
        unset($_SESSION['error'], $_SESSION['success']);
        echo '<!DOCTYPE html><html lang="' . $documentLang . '"><head>'
            . '<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>2FA einrichten – ' . htmlspecialchars(SITE_NAME) . '</title>'
            . $this->renderMfaHeadAssets()
            . '</head><body class="cms-mfa-body">'
            . '<div class="cms-mfa-card cms-mfa-card--wide">'
            . '<h2 class="cms-mfa-title">🔐 Zwei-Faktor-Authentifizierung einrichten</h2>'
            . '<div class="cms-mfa-alert cms-mfa-alert--error" role="alert">❌ '
            . htmlspecialchars(Services\WeakEncryptionKeyException::MFA_USER_MESSAGE) . '</div>'
            . '<p class="cms-mfa-back"><a href="' . htmlspecialchars($this->getLocalizedPublicPath('/member/security'), ENT_QUOTES, 'UTF-8') . '">← Zurück zur Sicherheitsseite</a></p>'
            . '</div></body></html>';
    }

    /**
     * Meldung für die Sicherheitsseite des Mitgliederbereichs (MemberController::flash()).
     *
     * @param array<string, mixed> $payload
     */
    private function setMemberAlert(string $type, string $message, array $payload = []): void
    {
        $_SESSION['member_alert'] = [
            'type' => $type,
            'message' => $message,
            'payload' => $payload,
        ];
    }

    public function handleMfaDisable(): void
    {
        if (!Auth::instance()->isLoggedIn()) {
            $this->router->redirect($this->getPublicAuthPath('login'));
            return;
        }

        $security = Security::instance();
        if (!$security->verifyToken($_POST['csrf_token'] ?? '', 'mfa_disable')) {
            $this->setMemberAlert('danger', 'Sicherheitsüberprüfung fehlgeschlagen.');
            $this->router->redirect($this->getLocalizedPublicPath('/member/security'));
            return;
        }

        $reauth = Auth::instance()->verifyCurrentPassword((int)$_SESSION['user_id'], (string)($_POST['current_password'] ?? ''));
        if ($reauth !== true) {
            $this->setMemberAlert('danger', (string)$reauth);
            $this->router->redirect($this->getLocalizedPublicPath('/member/security'));
            return;
        }

        $currentUser = Auth::instance()->currentUser();
        if ($currentUser !== null && !Services\Security\MfaEnforcementService::getInstance()->canRemoveFactor($currentUser, 'totp')) {
            // 4.1.0: Bei MFA-Zwang bleibt mindestens ein Faktor (zuerst Passkey mit PIN/Biometrie hinzufügen).
            $this->setMemberAlert('danger', 'Für deine Rolle ist 2FA verpflichtend. Richte zuerst einen Passkey ein, bevor du die App-Bestätigung abschaltest.');
            $this->router->redirect($this->getLocalizedPublicPath('/member/security'));
            return;
        }

        Auth::instance()->disableMfa((int)$_SESSION['user_id']);
        self::forgetMfaSetup();
        $this->setMemberAlert('warning', '2FA wurde deaktiviert.');
        $this->router->redirect($this->getLocalizedPublicPath('/member/security'));
    }

    public function renderRegister(): void
    {
        if (Auth::instance()->isLoggedIn()) {
            $this->router->redirect($this->memberEntryTarget('/member'));
            return;
        }

        Services\CmsAuthPageService::getInstance()->render('register');
    }

    public function renderForgotPassword(): void
    {
        if (Auth::instance()->isLoggedIn()) {
            $this->router->redirect($this->memberEntryTarget('/member'));
            return;
        }

        Services\CmsAuthPageService::getInstance()->render('forgot-password');
    }

    public function handleForgotPassword(): void
    {
        if (Auth::instance()->isLoggedIn()) {
            $this->router->redirect($this->memberEntryTarget('/member'), 303);
            return;
        }

        $security = Security::instance();
        if (!$security->verifyToken($this->requestString($_POST['csrf_token'] ?? '', 128), 'forgot_password')) {
            $_SESSION['error'] = 'Sicherheitsüberprüfung fehlgeschlagen.';
            $this->router->redirect($this->getPublicAuthPath('forgot-password'), 303);
            return;
        }

        $action = $this->requestString($_POST['forgot_password_action'] ?? 'request_reset', 40);
        $authPageService = Services\CmsAuthPageService::getInstance();

        if ($action === 'reset_password') {
            $token = $this->requestString($_POST['reset_token'] ?? '', 200);
            $result = $authPageService->resetPassword(
                $token,
                Auth::passwordInput($_POST['new_password'] ?? ''),
                Auth::passwordInput($_POST['new_password2'] ?? '')
            );

            if ($result['success'] ?? false) {
                $_SESSION['success'] = (string)($result['message'] ?? 'Dein Passwort wurde erfolgreich geändert.');
                $this->router->redirect($this->getPublicAuthPath('forgot-password') . '?step=done', 303);
                return;
            }

            $_SESSION['error'] = (string)($result['message'] ?? 'Das Passwort konnte nicht geändert werden.');
            $this->router->redirect($this->getPublicAuthPath('forgot-password') . '?step=reset&token=' . urlencode($token), 303);
            return;
        }

        $email = $this->requestString($_POST['email'] ?? '', 254);
        $result = $authPageService->requestPasswordReset($email, $this->router->getRequestLocale());
        if ($result['success'] ?? false) {
            $_SESSION['success'] = (string)($result['message'] ?? 'Falls das Konto existiert, wurde ein Reset-Link versendet.');
        } else {
            $_SESSION['error'] = (string)($result['message'] ?? 'Die Anfrage konnte nicht verarbeitet werden.');
            $this->setAuthFormOldValues('forgot-password', ['email' => $email]);
        }

        $this->router->redirect($this->getPublicAuthPath('forgot-password'), 303);
    }

    public function handleRegister(): void
    {
        $security = Security::instance();
        $authPageService = Services\CmsAuthPageService::getInstance();

        if (!$security->verifyToken($this->requestString($_POST['csrf_token'] ?? '', 128), 'register')) {
            $_SESSION['error'] = 'Sicherheitsüberprüfung fehlgeschlagen.';
            $this->router->redirect($this->getPublicAuthPath('register'));
            return;
        }

        if (!$authPageService->isRegistrationEnabled()) {
            $_SESSION['error'] = (string) ($authPageService->getSettings()['register_disabled_message'] ?? 'Die Registrierung ist aktuell deaktiviert.');
            $this->router->redirect($this->getPublicAuthPath('register'));
            return;
        }

        $settings = $authPageService->getSettings();

        // Massenregistrierung bremsen: max. 5 Versuche je IP in 15 Minuten.
        $clientIp = Security::getClientIp();
        if (!Security::checkDbRateLimit($clientIp, 'register', 5, 900)) {
            $_SESSION['error'] = 'Zu viele Registrierungsversuche. Bitte versuche es später erneut.';
            $this->router->redirect($this->getPublicAuthPath('register'));
            return;
        }
        Security::recordDbRateLimitAttempt($clientIp, 'register');

        // Captcha (Einstellung `register_captcha`, Core-Dienst; die Aufgabe gilt nur für den Kontext `register`). Ein Fehlschlag zählt als Versuch.
        if (($settings['register_captcha'] ?? '0') === '1'
            && !Services\Security\CaptchaService::instance()->verify($_POST, 'register')->ok
        ) {
            $_SESSION['error'] = Services\Security\Captcha\CaptchaText::t('captcha.error.failed', 'Die Sicherheitsprüfung wurde nicht bestanden. Bitte löse die neue Aufgabe und sende noch einmal ab.');
            $this->setAuthFormOldValues('register', [
                'email' => $this->requestString($_POST['email'] ?? '', 254),
                'username' => $this->requestString($_POST['username'] ?? '', 80),
                'terms' => !empty($_POST['terms']) ? '1' : '0',
            ]);
            $this->router->redirect($this->getPublicAuthPath('register'));
            return;
        }

        $registerPassword = Auth::passwordInput($_POST['password'] ?? '');
        $registerPassword2 = Auth::passwordInput($_POST['password2'] ?? '');

        if (array_key_exists('password2', $_POST) && $registerPassword !== $registerPassword2) {
            $_SESSION['error'] = 'Die Passwörter stimmen nicht überein.';
            $this->setAuthFormOldValues('register', [
                'email' => $this->requestString($_POST['email'] ?? '', 254),
                'username' => $this->requestString($_POST['username'] ?? '', 80),
                'terms' => !empty($_POST['terms']) ? '1' : '0',
            ]);
            $this->router->redirect($this->getPublicAuthPath('register'));
            return;
        }

        if (($settings['register_require_terms'] ?? '1') === '1' && empty($_POST['terms'])) {
            $_SESSION['error'] = 'Bitte akzeptiere die Nutzungsbedingungen und die Datenschutzerklärung.';
            $this->setAuthFormOldValues('register', [
                'email' => $this->requestString($_POST['email'] ?? '', 254),
                'username' => $this->requestString($_POST['username'] ?? '', 80),
                'terms' => !empty($_POST['terms']) ? '1' : '0',
            ]);
            $this->router->redirect($this->getPublicAuthPath('register'));
            return;
        }

        // Nur die Felder des Formulars übergeben: Ein mitgeschickter `display_name` landete sonst als frei
        // wählbarer Text im Konto; der Anzeigename entspricht zunächst dem streng gefilterten Benutzernamen.
        $result = Auth::instance()->register([
            'username' => $this->requestString($_POST['username'] ?? '', 80),
            'email' => $this->requestString($_POST['email'] ?? '', 254),
            'password' => $registerPassword,
        ]);

        if ($result === true) {
            $_SESSION['success'] = Auth::instance()->isEmailVerificationRequired()
                ? 'Registrierung erfolgreich! Bitte bestätigen Sie Ihre E-Mail-Adresse über den Link, den wir Ihnen gerade gesendet haben – erst danach ist die Anmeldung möglich.'
                : 'Registrierung erfolgreich! Sie können sich nun anmelden.';
            $this->router->redirect($this->getPublicAuthPath('login'));
        } else {
            $_SESSION['error'] = $result;
            $this->setAuthFormOldValues('register', [
                'email' => $this->requestString($_POST['email'] ?? '', 254),
                'username' => $this->requestString($_POST['username'] ?? '', 80),
                'terms' => !empty($_POST['terms']) ? '1' : '0',
            ]);
            $this->router->redirect($this->getPublicAuthPath('register'));
        }
    }

    /**
     * Bestätigungslink aus der Registrierungs-Mail (`GET /cms-verify-email?uid=…&token=…`): prüft den Link nur
     * lesend und zeigt die Seite mit der Schaltfläche. Eingelöst wird erst per POST (handleVerifyEmail()).
     */
    public function renderVerifyEmail(): void
    {
        [$userId, $token] = $this->emailConfirmationInput($_GET);
        $result = Services\EmailVerificationService::getInstance()->peek($userId, $token);
        if ($result['pending']) {
            $this->renderEmailConfirmationPage('verify', Services\EmailVerificationService::PATH, $userId, $token);
            return;
        }

        $_SESSION[$result['success'] ? 'success' : 'error'] = $result['message'];
        $this->router->redirect($this->getPublicAuthPath('login'), 303);
    }

    /**
     * Schaltfläche der Bestätigungsseite (`POST /cms-verify-email`, `uid` und `token` als Formularfelder).
     */
    public function handleVerifyEmail(): void
    {
        [$userId, $token] = $this->emailConfirmationInput($_POST);
        $result = Services\EmailVerificationService::getInstance()->verify($userId, $token);

        $_SESSION[$result['success'] ? 'success' : 'error'] = $result['message'];
        $this->router->redirect($this->getPublicAuthPath('login'), 303);
    }

    /**
     * Bestätigungslink für eine geänderte E-Mail-Adresse (`GET /cms-confirm-email-change?uid=…&token=…`): prüft nur
     * lesend und zeigt die Seite mit der Schaltfläche. Eingelöst wird erst per POST (handleConfirmEmailChange()).
     */
    public function renderConfirmEmailChange(): void
    {
        [$userId, $token] = $this->emailConfirmationInput($_GET);
        $result = Services\EmailChangeService::getInstance()->peek($userId, $token);
        if ($result['pending']) {
            $this->renderEmailConfirmationPage('change', Services\EmailChangeService::PATH, $userId, $token);
            return;
        }

        $this->finishEmailChangeConfirmation($result);
    }

    /**
     * Schaltfläche der Bestätigungsseite (`POST /cms-confirm-email-change`, `uid` und `token` als Formularfelder).
     */
    public function handleConfirmEmailChange(): void
    {
        [$userId, $token] = $this->emailConfirmationInput($_POST);
        $this->finishEmailChangeConfirmation(Services\EmailChangeService::getInstance()->confirm($userId, $token));
    }

    /** @param array{success:bool,message:string} $result */
    private function finishEmailChangeConfirmation(array $result): void
    {
        if (Auth::instance()->isLoggedIn()) {
            $this->setMemberAlert($result['success'] ? 'success' : 'danger', $result['message']);
            $this->router->redirect($this->getLocalizedPublicPath('/member/profile'), 303);
            return;
        }

        $_SESSION[$result['success'] ? 'success' : 'error'] = $result['message'];
        $this->router->redirect($this->getPublicAuthPath('login'), 303);
    }

    /**
     * `uid` und `token` eines Bestätigungslinks; der Token steht in der Adresse bzw. im Formular, deshalb
     * gibt die Antwort keinen Referrer weiter.
     *
     * @param array<array-key, mixed> $source `$_GET` (Link) oder `$_POST` (Schaltfläche)
     * @return array{0:int,1:string}
     */
    private function emailConfirmationInput(array $source): array
    {
        if (!headers_sent()) {
            header('Referrer-Policy: no-referrer', true);
        }
        $uid = $this->requestString($source['uid'] ?? '', 20);

        return [ctype_digit($uid) ? (int) $uid : 0, $this->requestString($source['token'] ?? '', 128)];
    }

    /**
     * Zwischenseite mit der Schaltfläche „E-Mail-Adresse bestätigen“ im Layout der Anmeldeseiten. Das Formular
     * sendet `uid` und `token` als Felder an dieselbe Adresse ohne Query – der Token steht damit nicht in der
     * Adresse des POST.
     */
    private function renderEmailConfirmationPage(string $kind, string $path, int $userId, string $token): void
    {
        $locale = Services\Feed\FeedI18n::requestLocale();
        // FeedI18n kennt nur die Kataloge feeds.* und newsletter.*; weicht die Sprache der Anfrage von der
        // Systemsprache ab, kommt der Schlüssel zurück – dann gilt wie auf den übrigen Anmeldeseiten __().
        $text = static function (string $key) use ($locale): string {
            $fullKey = 'auth.confirm_email.' . $key;
            $translated = Services\Feed\FeedI18n::text($fullKey, $locale);

            return $translated !== $fullKey ? $translated : (string) __($fullKey);
        };

        Services\CmsAuthPageService::getInstance()->render('confirm-email', [
            'confirm_email' => [
                'action' => Services\Feed\FeedI18n::path($path, $locale),
                'uid' => (string) $userId,
                'token' => $token,
                'title' => $text('title'),
                'text' => $text($kind === 'change' ? 'text_change' : 'text_verify'),
                'hint' => $text('hint'),
                'button' => $text('button'),
            ],
        ]);
    }

    public function redirectLegacyLogin(): void
    {
        if ($this->shouldRenderLegacyThemeAuthPage()) {
            $safeRedirectParts = $this->resolveAllowedRedirectParts($_GET['redirect'] ?? null);
            $safeRedirectTarget = $this->buildAllowedRedirectTarget($safeRedirectParts);

            // Showcase (LS-15): dieselben Daten wie die Core-Loginseite; die Vorlage gibt sie über
            // CmsAuthPageService::renderShowcase() oder eigenes Markup aus.
            ThemeManager::instance()->render('login', [
                'login_redirect' => $safeRedirectTarget,
                'showcase' => Services\CmsAuthPageService::getInstance()->getShowcase('login'),
            ]);
            return;
        }

        $this->redirectLegacyAuthPath('login');
    }

    public function redirectLegacyRegister(): void
    {
        if ($this->shouldRenderLegacyThemeAuthPage()) {
            ThemeManager::instance()->render('register', [
                'showcase' => Services\CmsAuthPageService::getInstance()->getShowcase('register'),
            ]);
            return;
        }

        $this->redirectLegacyAuthPath('register');
    }

    public function redirectLegacyForgotPassword(): void
    {
        if ($this->shouldRenderLegacyThemeAuthPage()) {
            ThemeManager::instance()->render('forgot-password');
            return;
        }

        $this->redirectLegacyAuthPath('forgot-password');
    }

    public function handleLogout(): void
    {
        if (Auth::instance()->isLoggedIn()) {
            $token = $this->requestString($_POST['csrf_token'] ?? $_GET['csrf_token'] ?? '', 128);
            if (!Security::instance()->verifyToken($token, 'logout')) {
                $this->router->redirect('/');
                return;
            }
        }

        Auth::instance()->logout();
        $this->router->redirect('/');
    }

    public function renderOrder(): void
    {
        if (!$this->isPublicOrderingEnabled()) {
            $this->router->render404();
            return;
        }

        $GLOBALS['cms_form_guard_csrf'] = Security::instance()->generateToken('form_guard');

        $file = ABSPATH . 'member/order_public.php';
        if (file_exists($file)) {
            require_once $file;
            return;
        }

        // Der Checkout liegt in CMS/orders.php – /order dorthin weiterleiten statt 404.
        $this->redirectToCheckout(302);
    }

    public function handleOrder(): void
    {
        if (!$this->isPublicOrderingEnabled()) {
            $this->router->render404();
            return;
        }

        $file = ABSPATH . 'member/order_public.php';
        if (file_exists($file)) {
            require_once $file;
            return;
        }

        // 307 erhält Methode und POST-Daten.
        $this->redirectToCheckout(307);
    }

    private function redirectToCheckout(int $status): void
    {
        $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
        $target = rtrim((string) SITE_URL, '/') . '/orders.php' . ($query !== '' ? '?' . $query : '');

        if (!headers_sent()) {
            header('Location: ' . $target, true, $status);
        }
        exit;
    }

    private function isPublicOrderingEnabled(): bool
    {
        if (!class_exists(Services\CoreModuleService::class)) {
            return true;
        }

        try {
            $modules = Services\CoreModuleService::getInstance();

            return $modules->isModuleEnabled('subscriptions')
                && $modules->isModuleEnabled('subscription_public_pricing')
                && $modules->isModuleEnabled('subscription_ordering');
        } catch (\Throwable) {
            return false;
        }
    }

    public function handleCommentPost(): void
    {
        $postId = (int)($_POST['post_id'] ?? 0);
        $redirectTarget = $this->resolveCommentRedirect($postId);
        $commentFormValues = [
            'author' => $this->requestString($_POST['author'] ?? '', 120),
            'email' => $this->requestString($_POST['email'] ?? '', 254),
            'comment' => $this->requestMultilineString($_POST['comment'] ?? '', 5000),
            'comment_anonymous' => !empty($_POST['comment_anonymous']),
        ];

        $currentUser = Auth::getCurrentUser();
        if ($postId <= 0 || !$this->verifyCommentToken($this->requestString($_POST['csrf_token'] ?? '', 128), $postId, isset($currentUser->id) && (int) $currentUser->id > 0)) {
            $this->flashCommentFormState($postId, 'error', 'Sicherheitsüberprüfung fehlgeschlagen.', $commentFormValues);
            $this->router->redirect($redirectTarget);
            return;
        }

        $isAnonymousComment = isset($currentUser->id) && !empty($_POST['comment_anonymous']);
        $result = Services\CommentService::getInstance()->createPendingComment(
            $postId,
            $this->requestString($_POST['author'] ?? '', 120),
            $this->requestString($_POST['email'] ?? '', 254),
            $this->requestMultilineString($_POST['comment'] ?? '', 5000),
            Security::getClientIp(),
            isset($currentUser->id) ? (int)$currentUser->id : null,
            $isAnonymousComment
        );

        if ($result === false) {
            $this->flashCommentFormState($postId, 'error', \CMS\Services\TranslationService::forRequest('theme.comments.save_failed'), $commentFormValues);
        } else {
            $this->flashCommentFormState($postId, 'success', \CMS\Services\TranslationService::forRequest('theme.comments.saved'));
        }

        $this->router->redirect($redirectTarget);
    }

    /**
     * Release-Prüfung 4.1.0 (PERF, cache:2): Angemeldete Nutzer brauchen weiterhin das sitzungsgebundene
     * Einmal-Token. Für anonyme Besucher gilt zusätzlich das zustandslose, signierte Token aus blog-single.php
     * (HMAC über Beitrags-ID und Ausgabezeit, höchstens 24 Stunden alt, an genau diesen Beitrag gebunden).
     * Honeypot, Mindestzeit, Flood-Limit und AntiSpam prüft CommentService unverändert.
     */
    private function verifyCommentToken(string $token, int $postId, bool $isLoggedIn): bool
    {
        if ($postId <= 0 || $token === '') {
            return false;
        }

        if ($isLoggedIn) {
            return Security::instance()->verifyToken($token, 'comment_' . $postId);
        }

        if (Services\Forms\FormSpamGuard::verifyTimestamp($token, 'comment-post|' . $postId) !== null) {
            return true;
        }

        // Ältere, noch offene Formulare mit Sitzungs-Token (vor dem Update gerendert) bleiben gültig.
        return Security::instance()->verifyToken($token, 'comment_' . $postId);
    }

    /** Seite „Cookies und Dienste“ (4.5.2): auch ohne das Modul „Recht“ erreichbar. */
    public function renderCookiePreferencesPage(): void
    {
        CookiePageController::render();
    }

    /** `/cookie-einstellungen`: leitet auf `/cookies` um; ist die Adresse belegt, zeigt sie die Seite selbst. */
    public function renderOldCookieAddress(): void
    {
        if ($this->router->isYieldingRoute(CookiePage::PATH) && !CookiePage::isTaken(CookiePage::PATH)) {
            $this->redirectToCookiePage();

            return;
        }
        $this->renderCookiePreferencesPage();
    }

    /** Dauerhafte Weiterleitung auf die gültige Adresse in der Sprache der Anfrage. */
    public function redirectToCookiePage(): void
    {
        $query = trim((string) ($_SERVER['QUERY_STRING'] ?? ''));
        $this->router->redirect(CookiePage::path($this->router->getRequestLocale()) . ($query !== '' ? '?' . $query : ''), 301);
    }

    /** Öffentliche Upload-Seite (4.5.2); ausgeschaltet kommt die Anfrage hier nicht an. */
    public function renderUploadPage(): void
    {
        UploadPageController::getInstance()->show();
    }

    public function handleUploadPage(): void
    {
        UploadPageController::getInstance()->handle();
    }

    private function base64UrlDecode(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $value = strtr($value, '-_', '+/');
        $padding = strlen($value) % 4;
        if ($padding > 0) {
            $value .= str_repeat('=', 4 - $padding);
        }

        return (string)(base64_decode($value, true) ?: '');
    }

    private function getLocalizedPublicPath(string $path): string
    {
        return Services\ContentLocalizationService::getInstance()->buildLocalizedPath(
            $path,
            $this->router->getRequestLocale()
        );
    }

    private function getCurrentDocumentLang(): string
    {
        $locale = strtolower(str_replace('_', '-', trim($this->router->getRequestLocale())));
        if ($locale === '') {
            return 'de';
        }

        return preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/i', $locale) === 1
            ? $locale
            : 'de';
    }

    private function buildLoginPagePath(?string $redirectTarget = null): string
    {
        $path = $this->getPublicAuthPath('login');
        $safeRedirect = $this->normalizeAllowedRedirectTarget($redirectTarget);

        if ($safeRedirect === '/member') {
            return $path;
        }

        return $path . '?redirect=' . urlencode($safeRedirect);
    }

    private function appendLoginErrorCode(string $path, string $code): string
    {
        $code = match ($code) {
            'security', 'invalid', 'passkey', 'session_required' => $code,
            default => 'invalid',
        };

        $separator = str_contains($path, '?') ? '&' : '?';
        return $path . $separator . 'login_error=' . rawurlencode($code);
    }

    private function getPublicAuthPath(string $page): string
    {
        return Services\CmsAuthPageService::getInstance()->getPublicPath($page, $this->router->getRequestLocale());
    }

    private function redirectLegacyAuthPath(string $page): void
    {
        $target = $this->getPublicAuthPath($page);
        $queryString = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY) ?? '');
        if ($queryString !== '') {
            parse_str($queryString, $queryParams);
            if (is_array($queryParams) && $queryParams !== []) {
                $target .= '?' . http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);
            }
        }

        $this->router->redirect($target, 302);
    }

    private function shouldRenderLegacyThemeAuthPage(): bool
    {
        $settings = Services\CmsAuthPageService::getInstance()->getSettings();

        return (($settings['auth_slug_mode'] ?? 'cms') === 'legacy');
    }

    private function setAuthFormOldValues(string $page, array $values): void
    {
        if (!isset($_SESSION['auth_form_old']) || !is_array($_SESSION['auth_form_old'])) {
            $_SESSION['auth_form_old'] = [];
        }

        $_SESSION['auth_form_old'][$page] = $values;
    }


    private function resolveSuccessfulLoginRedirect(string $redirectTarget): string
    {
        if ($redirectTarget !== '/member') {
            return $this->normalizeAllowedRedirectTarget($redirectTarget);
        }

        // Audit 4.3.6 REFS-19: direkt auf die Startseite des Mitgliederbereichs (ein Sprung statt /member → /member/dashboard).
        return Auth::instance()->isAdmin() ? '/admin' : $this->memberEntryTarget('/member');
    }

    private function resolvePendingLoginRedirect(string $redirectTarget, string $loginInput): string
    {
        if ($redirectTarget !== '/member') {
            return $this->normalizeAllowedRedirectTarget($redirectTarget);
        }

        $user = $this->findUserForLoginInput($loginInput);
        if ($user !== null && (string)($user->role ?? '') === 'admin') {
            return '/admin';
        }

        return $this->memberEntryTarget('/member');
    }

    /**
     * Audit 4.3.6 REFS-19: `/member` leitet nur weiter (MemberRouter::renderMember). Als Ziel einer Weiterleitung steht
     * deshalb gleich die Startseite des Mitgliederbereichs (`/member/dashboard` oder `/member/profile`) in der Sprache der
     * Anfrage (4.4.6, `/en/member/dashboard`); andere Ziele bleiben.
     */
    private function memberEntryTarget(string $target): string
    {
        return $target === '/member' ? $this->getLocalizedPublicPath(MemberRouter::memberHomePath()) : $target;
    }

    private function findUserForLoginInput(string $loginInput): ?object
    {
        $loginInput = trim($loginInput);
        if ($loginInput === '') {
            return null;
        }

        try {
            $db = Database::instance();
            $stmt = $db->prepare("SELECT id, role FROM {$db->getPrefix()}users WHERE username = ? OR email = ? LIMIT 1");
            $stmt->execute([$loginInput, $loginInput]);
            $user = $stmt->fetch();

            return is_object($user) ? $user : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function consumePostLoginRedirect(): string
    {
        $redirect = $this->normalizeAllowedRedirectTarget($_SESSION['auth_redirect_after_login'] ?? null);
        unset($_SESSION['auth_redirect_after_login']);
        return $redirect;
    }

    private function resolveCommentRedirect(int $postId): string
    {
        $refererTarget = $this->normalizeAllowedRedirectTarget($_SERVER['HTTP_REFERER'] ?? null);
        if (
            $refererTarget !== ''
            && !in_array($refererTarget, ['/member', '/admin', '/dashboard'], true)
        ) {
            return preg_replace('/#.*$/', '', $refererTarget) . '#comments';
        }

        if ($postId > 0) {
            $db = Database::instance();
            $post = $db->get_row(
                // Nur Beiträge, die die Person in Listen sieht (4.4.6, 4.6.1): Das Ziel steht schon vor der Token-Prüfung fest und verriete sonst Slugs von Entwürfen.
                "SELECT slug, slug_en, published_at, created_at FROM {$db->getPrefix()}posts WHERE id = ? AND " . Services\Access\ContentAccess::listSql('', 'post') . ' LIMIT 1',
                [$postId]
            );
            $slug = trim((string)($post->slug ?? ''));
            if ($slug !== '') {
                [$locale, $slug] = $this->commentLocale($postId, $post, $slug);
                $path = class_exists('CMS\\Services\\PermalinkService')
                    ? \CMS\Services\PermalinkService::getInstance()->buildPostPathFromValues(
                        $slug,
                        (string)($post->published_at ?? ''),
                        (string)($post->created_at ?? ''),
                        $locale
                    )
                    : '/blog/' . rawurlencode($slug);
                return $path . '#comments';
            }
        }

        return '/blog';
    }

    /**
     * Sprache des Kommentarformulars (Feld `lang`) mit dem Slug dieser Fassung; ohne eigene Fassung die deutsche Adresse (4.4.6).
     *
     * @return array{0: string, 1: string}
     */
    private function commentLocale(int $postId, object $post, string $slug): array
    {
        $locale = $this->requestString($_POST['lang'] ?? '', 10);
        $localization = Services\ContentLocalizationService::getInstance();
        if ($locale === '' || $locale === 'de' || !in_array($locale, $localization->getContentLocales(), true)) {
            return ['de', $slug];
        }
        $db = Database::instance();
        // Eine Fassung gibt es auch ohne eigenen Slug, dann gilt der deutsche.
        if ($db->get_var("SELECT 1 FROM {$db->getPrefix()}posts p WHERE p.id = ? AND " . $localization->buildPostAvailabilitySql('p', $locale) . ' LIMIT 1', [$postId]) === null) {
            return ['de', $slug];
        }
        $localized = $locale === 'en'
            ? trim((string) ($post->slug_en ?? ''))
            : (Services\Content\Translation\TranslationRepository::getInstance()->publishedSlugs('post', $postId)[$locale] ?? '');

        return [$locale, $localized !== '' ? $localized : $slug];
    }

    private function flashCommentFormState(int $postId, string $type, string $message, array $values = []): void
    {
        if ($postId <= 0) {
            return;
        }

        if (!isset($_SESSION['comment_form_state']) || !is_array($_SESSION['comment_form_state'])) {
            $_SESSION['comment_form_state'] = [];
        }

        $_SESSION['comment_form_state'][$postId] = [
            'type' => in_array($type, ['success', 'error', 'info'], true) ? $type : 'error',
            'message' => trim($message),
            'values' => $this->sanitizeCommentFormValues($values),
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @return array{author:string,email:string,comment:string,comment_anonymous:bool}
     */
    private function sanitizeCommentFormValues(array $values): array
    {
        return [
            'author' => trim((string) ($values['author'] ?? '')),
            'email' => trim((string) ($values['email'] ?? '')),
            'comment' => trim((string) ($values['comment'] ?? '')),
            'comment_anonymous' => !empty($values['comment_anonymous']),
        ];
    }

    private function redirectToSafeTarget(array $targetParts): void
    {
        $this->router->redirect($this->memberEntryTarget($this->buildAllowedRedirectTarget($targetParts)));
    }

    private function resolveAllowedRedirectParts(mixed $candidate): array
    {
        if (!is_scalar($candidate)) {
            return ['route' => 'member', 'suffix' => '', 'query' => ''];
        }

        $rawValue = trim((string) $candidate);
        if ($rawValue === '') {
            return ['route' => 'member', 'suffix' => '', 'query' => ''];
        }

        $relativeValue = $this->toSameOriginRelativePath($rawValue);
        if ($relativeValue === '') {
            return ['route' => 'member', 'suffix' => '', 'query' => ''];
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $relativeValue) === 1 || str_starts_with($relativeValue, '//')) {
            return ['route' => 'member', 'suffix' => '', 'query' => ''];
        }

        $path = (string) parse_url($relativeValue, PHP_URL_PATH);
        $query = (string) parse_url($relativeValue, PHP_URL_QUERY);
        if ($path === '') {
            return ['route' => 'member', 'suffix' => '', 'query' => ''];
        }

        foreach (['admin' => '/admin', 'member' => '/member', 'dashboard' => '/dashboard'] as $route => $allowedPrefix) {
            if ($path === $allowedPrefix) {
                return [
                    'route' => $route,
                    'suffix' => '',
                    'query' => $this->sanitizeAllowedQueryString($query),
                ];
            }

            if (!str_starts_with($path, $allowedPrefix . '/')) {
                continue;
            }

            $suffix = substr($path, strlen($allowedPrefix));
            $safeSuffix = $this->sanitizeAllowedPathSuffix($suffix);

            return [
                'route' => $route,
                'suffix' => $safeSuffix ?? '',
                'query' => $this->sanitizeAllowedQueryString($query),
            ];
        }

        $safePublicPath = $this->sanitizeAllowedPublicRedirectPath($path);
        if ($safePublicPath !== null) {
            return [
                'route' => 'public',
                'path' => $safePublicPath,
                'query' => $this->sanitizeAllowedQueryString($query),
            ];
        }

        return ['route' => 'member', 'suffix' => '', 'query' => ''];
    }

    private function buildAllowedRedirectTarget(array $targetParts): string
    {
        $route = (string) ($targetParts['route'] ?? 'member');

        if ($route === 'public') {
            $safePublicPath = $this->sanitizeAllowedPublicRedirectPath((string) ($targetParts['path'] ?? ''));
            if ($safePublicPath === null) {
                return '/member';
            }

            $safeQuery = $this->sanitizeAllowedQueryString((string) ($targetParts['query'] ?? ''));

            return $safeQuery !== '' ? $safePublicPath . '?' . $safeQuery : $safePublicPath;
        }

        $suffix = (string) ($targetParts['suffix'] ?? '');
        $query = (string) ($targetParts['query'] ?? '');

        $basePath = match ($route) {
            'admin' => '/admin',
            'dashboard' => '/dashboard',
            default => '/member',
        };

        $safeSuffix = $this->sanitizeAllowedPathSuffix($suffix);
        if ($safeSuffix === null) {
            $safeSuffix = '';
        }

        $target = $basePath . $safeSuffix;
        $safeQuery = $this->sanitizeAllowedQueryString($query);

        return $safeQuery !== '' ? $target . '?' . $safeQuery : $target;
    }

    private function normalizeAllowedRedirectTarget(mixed $candidate): string
    {
        return $this->buildAllowedRedirectTarget($this->resolveAllowedRedirectParts($candidate));
    }

    /**
     * Gleiche Prüfung wie der Login-`redirect` (nur lokale Ziele) – für die SSO-Routen (`SsoRouter`).
     */
    public function safeRedirectTarget(mixed $candidate): string
    {
        return $this->normalizeAllowedRedirectTarget($candidate);
    }

    /**
     * Ziel nach erfolgreicher Anmeldung (Admins landen statt im Mitgliederbereich im Dashboard).
     */
    public function successfulLoginTarget(string $redirectTarget): string
    {
        return $this->resolveSuccessfulLoginRedirect($redirectTarget);
    }

    private function toSameOriginRelativePath(string $candidate): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $candidate) !== 1) {
            return str_starts_with($candidate, '/') ? $candidate : '/' . ltrim($candidate, '/');
        }

        $siteParts = parse_url((string) SITE_URL);
        $targetParts = parse_url($candidate);
        if (!is_array($siteParts) || !is_array($targetParts)) {
            return '';
        }

        $siteScheme = strtolower((string) ($siteParts['scheme'] ?? ''));
        $siteHost = strtolower((string) ($siteParts['host'] ?? ''));
        $targetScheme = strtolower((string) ($targetParts['scheme'] ?? ''));
        $targetHost = strtolower((string) ($targetParts['host'] ?? ''));

        if ($siteScheme !== $targetScheme || $siteHost !== $targetHost) {
            return '';
        }

        $path = (string) ($targetParts['path'] ?? '/');
        $query = isset($targetParts['query']) && $targetParts['query'] !== '' ? '?' . (string) $targetParts['query'] : '';

        return $path . $query;
    }

    private function sanitizeAllowedPathSuffix(string $suffix): ?string
    {
        if ($suffix === '') {
            return '';
        }

        if (preg_match('#^/(?:[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*)$#', $suffix) !== 1) {
            return null;
        }

        return $suffix;
    }

    private function sanitizeAllowedPublicRedirectPath(string $path): ?string
    {
        $path = trim($path);
        if ($path === '') {
            return null;
        }

        if (!str_starts_with($path, '/')) {
            $path = '/' . ltrim($path, '/');
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $path) === 1 || str_starts_with($path, '//')) {
            return null;
        }

        if (str_contains($path, '/../') || str_contains($path, '/./') || str_ends_with($path, '/..') || str_ends_with($path, '/.')) {
            return null;
        }

        if (preg_match('#^/(?:[A-Za-z0-9\-._~%!$&()*+,;=:@]+(?:/[A-Za-z0-9\-._~%!$&()*+,;=:@]+)*)?/?$#', $path) !== 1) {
            return null;
        }

        $basePath = $path;
        try {
            $requestContext = Services\ContentLocalizationService::getInstance()->resolveRequestContext($path);
            $basePath = (string) ($requestContext['base_uri'] ?? $path);
        } catch (\Throwable) {
            $basePath = $path;
        }

        foreach (['/api'] as $disallowedPrefix) {
            if ($basePath === $disallowedPrefix || str_starts_with($basePath, $disallowedPrefix . '/')) {
                return null;
            }
        }

        if (in_array($basePath, [
            '/login',
            '/register',
            '/forgot-password',
            '/cms-login',
            '/cms-register',
            '/cms-password-forgot',
            '/cms-verify-email',
            '/cms-confirm-email-change',
            '/logout',
            '/mfa-challenge',
            '/mfa-setup',
            '/mfa-disable',
        ], true)) {
            return null;
        }

        return $path;
    }

    private function sanitizeAllowedQueryString(string $query): string
    {
        if ($query === '') {
            return '';
        }

        parse_str($query, $params);
        if (!is_array($params) || $params === []) {
            return '';
        }

        $allowed = [];
        foreach ($params as $key => $value) {
            $key = (string) $key;
            if (preg_match('/^[a-zA-Z0-9_-]{1,40}$/', $key) !== 1) {
                continue;
            }

            if (is_array($value)) {
                continue;
            }

            $stringValue = trim((string) $value);
            if ($stringValue === '' || preg_match('/^[a-zA-Z0-9_\-.,:@]{1,120}$/', $stringValue) !== 1) {
                continue;
            }

            $allowed[$key] = $stringValue;
        }

        return $allowed === [] ? '' : http_build_query($allowed, '', '&', PHP_QUERY_RFC3986);
    }

    private function requestString(mixed $value, int $maxLength, bool $stripTags = true): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $value = trim((string) $value);
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', '', $value) ?? '';
        if ($stripTags) {
            $value = \CMS\PlainText::stripTags($value);
        }

        return function_exists('mb_substr') ? mb_substr($value, 0, max(1, $maxLength), 'UTF-8') : substr($value, 0, max(1, $maxLength));
    }

    /**
     * Wie requestString(), aber für mehrzeilige Felder (textarea): Zeilenumbrüche bleiben als "\n" erhalten, alle übrigen
     * Steuerzeichen entfallen. Ein Umbruch zählt für die Längengrenze als ein Zeichen, wie bei `maxlength` im Browser.
     */
    private function requestMultilineString(mixed $value, int $maxLength): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $value = str_replace(["\r\n", "\r"], "\n", trim((string) $value));
        $value = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', '', $value) ?? '';
        $value = \CMS\PlainText::stripTags($value);

        return function_exists('mb_substr') ? mb_substr($value, 0, max(1, $maxLength), 'UTF-8') : substr($value, 0, max(1, $maxLength));
    }
}
