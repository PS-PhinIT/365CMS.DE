<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Einstellungen › Login & Sperren – Erweiterungs-Tab (/admin/settings?tab=security)
 *
 * Fehlversuche bis zur Sperre (3–20) und Sperrzeit (60–3600 s) für alle Login-Wege (Admin, Mitglieder,
 * Passwort-Zurücksetzung). Leere Felder = Konstante aus config/app.php. Wirksamer Wert und Quelle werden
 * angezeigt; Speichern mit CSRF, `manage_settings` und Audit-Log (`LoginThrottleSettings::save()`).
 */

use CMS\Auth;
use CMS\PluginGuard;
use CMS\Security;
use CMS\Services\LoginThrottleSettings;
use CMS\Services\Security\KnownDeviceService;
use CMS\Services\Security\LeakedPasswordService;
use CMS\Services\Security\MfaEnforcementService;
use CMS\Services\Security\PasswordPolicyService;
use CMS\Services\SettingsService;
use CMS\Services\UserService;

const CMS_ADMIN_SECURITY_SETTINGS_CAPABILITY = 'manage_settings';
const CMS_ADMIN_SECURITY_SETTINGS_CSRF_ACTION = 'admin_security_settings';
const CMS_ADMIN_PASSWORD_POLICY_CSRF_ACTION = 'admin_password_policy';
const CMS_ADMIN_MFA_POLICY_CSRF_ACTION = 'admin_mfa_policy';
const CMS_ADMIN_FAULT_PROTECTION_CSRF_ACTION = 'admin_fault_protection';
const CMS_ADMIN_LOGIN_NOTIFY_CSRF_ACTION = 'admin_login_notify';

if (!Auth::instance()->isAdmin() || !Auth::instance()->hasCapability(CMS_ADMIN_SECURITY_SETTINGS_CAPABILITY)) {
    header('Location: /');
    exit;
}

$securityAlert = $_SESSION['admin_alert'] ?? null;
unset($_SESSION['admin_alert']);

// 4.1.0: Passwort-Richtlinie (eigenes Formular, eigenes CSRF-Token, Audit-Log).
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string) ($_POST['form'] ?? '') === 'password_policy') {
    if (!\CMS\Services\Security\AdminFormGuard::verify(CMS_ADMIN_PASSWORD_POLICY_CSRF_ACTION)) {
        $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => __('security_settings.error.csrf')];
    } else {
        try {
            // Geleerte Felder lockerten die Richtlinie sonst still auf den Standard (4.4.6). Gespeicherter Stand ohne Filter.
            $policyRejected = new \CMS\Http\RejectedInput();
            $policyBefore = PasswordPolicyService::normalize(SettingsService::getInstance()->getGroup(PasswordPolicyService::SETTINGS_GROUP));
            $saved = PasswordPolicyService::save($policyRejected->numbers($_POST, $policyBefore, [
                'min_length' => (string) __('password_policy.min_length'),
                'history' => (string) __('password_policy.history'),
                'max_age_days' => (string) __('password_policy.max_age'),
            ]));
            \CMS\AuditLogger::instance()->log(
                \CMS\AuditLogger::CAT_SECURITY,
                'password_policy_saved',
                'Passwort-Richtlinie gespeichert',
                'settings',
                null,
                $saved
            );
            $_SESSION['admin_alert'] = $policyRejected->result((string) __('password_policy.saved'));
        } catch (\Throwable) {
            $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => __('security_settings.error.save')];
        }
    }

    header('Location: /admin/settings?tab=security#password-policy', true, 303);
    exit;
}

// 4.1.0: MFA-Zwang je Rolle (eigenes Formular, eigenes CSRF-Token, Selbstaussperr-Schutz, Audit-Log).
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string) ($_POST['form'] ?? '') === 'mfa_policy') {
    if (!\CMS\Services\Security\AdminFormGuard::verify(CMS_ADMIN_MFA_POLICY_CSRF_ACTION)) {
        $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => __('security_settings.error.csrf')];
    } else {
        $mfaAdmin = Auth::instance()->currentUser();
        $mfaRequested = is_array($_POST['enforced_roles'] ?? null) ? $_POST['enforced_roles'] : [];
        $mfaKnownRoles = array_map('strval', array_keys(UserService::getInstance()->getAvailableRoles()));
        $mfaService = MfaEnforcementService::getInstance();
        $mfaOwnRole = (string) ($mfaAdmin->role ?? '');
        $mfaOwnFactor = $mfaService->hasRecognisedFactor((int) ($mfaAdmin->id ?? 0));

        if (MfaEnforcementService::wouldLockOut(array_intersect(MfaEnforcementService::normalizeRoles($mfaRequested), $mfaKnownRoles), $mfaOwnRole, $mfaOwnFactor)) {
            $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => __('mfa_policy.error.self_lockout')];
        } else {
            try {
                $before = $mfaService->enforcedRoles();
                $saved = MfaEnforcementService::save($mfaRequested, $mfaKnownRoles);
                \CMS\AuditLogger::instance()->log(
                    \CMS\AuditLogger::CAT_SECURITY,
                    'mfa_policy_saved',
                    'MFA-Zwang für Rollen gespeichert',
                    'settings',
                    null,
                    ['before' => $before, 'after' => $saved]
                );
                $_SESSION['admin_alert'] = ['type' => 'success', 'message' => __('mfa_policy.saved')];
            } catch (\Throwable) {
                $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => __('security_settings.error.save')];
            }
        }
    }

    header('Location: /admin/settings?tab=security#mfa-policy', true, 303);
    exit;
}

// 4.4.3 (V50-55): Mail bei einer Anmeldung von einem neuen Gerät.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string) ($_POST['form'] ?? '') === 'login_notify') {
    $notifyMode = (string) ($_POST['mode'] ?? '');
    if (!\CMS\Services\Security\AdminFormGuard::verify(CMS_ADMIN_LOGIN_NOTIFY_CSRF_ACTION)) {
        $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => __('security_settings.error.csrf')];
    } elseif (!in_array($notifyMode, KnownDeviceService::MODES, true) || !SettingsService::getInstance()->setMany(KnownDeviceService::SETTINGS_GROUP, ['mode' => $notifyMode])) {
        $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => __('security_settings.error.save')];
    } else {
        \CMS\AuditLogger::instance()->log(\CMS\AuditLogger::CAT_SECURITY, 'login_notify_saved', 'Mail bei neuer Anmeldung gespeichert', 'settings', null, ['mode' => $notifyMode]);
        $_SESSION['admin_alert'] = ['type' => 'success', 'message' => __('login_notify.saved')];
    }

    header('Location: /admin/settings?tab=security#login-notify', true, 303);
    exit;
}

// 4.4.3 (V50-56): Fehlerschutz für Plugins und Mail mit dem Notzugang.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string) ($_POST['form'] ?? '') === 'fault_protection') {
    if (!\CMS\Services\Security\AdminFormGuard::verify(CMS_ADMIN_FAULT_PROTECTION_CSRF_ACTION)) {
        $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => __('security_settings.error.csrf')];
    } else {
        $faultValues = ['auto_pause' => !empty($_POST['auto_pause']) ? '1' : '0', 'emergency_mail' => !empty($_POST['emergency_mail']) ? '1' : '0'];
        if (SettingsService::getInstance()->setMany(PluginGuard::SETTINGS_GROUP, $faultValues)) {
            \CMS\AuditLogger::instance()->log(\CMS\AuditLogger::CAT_SECURITY, 'fault_protection_saved', 'Fehlerschutz gespeichert', 'settings', null, $faultValues);
            $_SESSION['admin_alert'] = ['type' => 'success', 'message' => __('fault_protection.saved')];
        } else {
            $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => __('security_settings.error.save')];
        }
    }

    header('Location: /admin/settings?tab=security#fault-protection', true, 303);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $parse = static function (mixed $raw): int|false|null {
        $raw = is_scalar($raw) ? trim((string) $raw) : '';
        if ($raw === '') {
            return null;
        }
        $value = filter_var($raw, FILTER_VALIDATE_INT);

        return $value === false ? false : (int) $value;
    };

    if (!\CMS\Services\Security\AdminFormGuard::verify(CMS_ADMIN_SECURITY_SETTINGS_CSRF_ACTION)) {
        $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => __('security_settings.error.csrf')];
    } else {
        $useConstants = !empty($_POST['use_constants']);
        $attempts = $useConstants ? null : $parse($_POST['max_login_attempts'] ?? '');
        $timeout = $useConstants ? null : $parse($_POST['login_timeout'] ?? '');

        if ($attempts === false || ($attempts !== null && !LoginThrottleSettings::attemptsInRange($attempts))) {
            $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => sprintf(__('security_settings.error.attempts'), LoginThrottleSettings::MIN_ATTEMPTS, LoginThrottleSettings::MAX_ATTEMPTS)];
        } elseif ($timeout === false || ($timeout !== null && !LoginThrottleSettings::timeoutInRange($timeout))) {
            $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => sprintf(__('security_settings.error.timeout'), LoginThrottleSettings::MIN_TIMEOUT, LoginThrottleSettings::MAX_TIMEOUT)];
        } elseif (!LoginThrottleSettings::save($attempts, $timeout, (int) (Auth::instance()->currentUser()->id ?? 0))) {
            $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => __('security_settings.error.save')];
        } else {
            $_SESSION['admin_alert'] = ['type' => 'success', 'message' => __('security_settings.saved')];
        }
    }

    header('Location: /admin/settings?tab=security', true, 303);
    exit;
}

$securityThresholds = LoginThrottleSettings::describe();
$securityCsrfToken = Security::instance()->generateToken(CMS_ADMIN_SECURITY_SETTINGS_CSRF_ACTION);
$passwordPolicy = PasswordPolicyService::getInstance()->definition();
$passwordPolicyCsrfToken = Security::instance()->generateToken(CMS_ADMIN_PASSWORD_POLICY_CSRF_ACTION);
$mfaPolicyRoles = UserService::getInstance()->getAvailableRoles();
$mfaPolicyEnforced = MfaEnforcementService::getInstance()->enforcedRoles();
$mfaPolicyOwnFactor = MfaEnforcementService::getInstance()->hasRecognisedFactor((int) (Auth::instance()->currentUser()->id ?? 0));
$mfaPolicyCsrfToken = Security::instance()->generateToken(CMS_ADMIN_MFA_POLICY_CSRF_ACTION);
$faultProtection = [
    'auto_pause' => PluginGuard::autoPause(),
    'emergency_mail' => SettingsService::getInstance()->getBool(PluginGuard::SETTINGS_GROUP, 'emergency_mail', true),
    'recipient' => \CMS\Services\Security\EmergencyAccessService::recipient(),
];
$faultProtectionCsrfToken = Security::instance()->generateToken(CMS_ADMIN_FAULT_PROTECTION_CSRF_ACTION);
$passwordPolicyLeaked = LeakedPasswordService::enabled();
$loginNotifyMode = KnownDeviceService::mode();
$loginNotifyCsrfToken = Security::instance()->generateToken(CMS_ADMIN_LOGIN_NOTIFY_CSRF_ACTION);
$pageTitle = __('security_settings.title');
$activePage = 'settings-security';
$settingsTabsActive = 'security';

require __DIR__ . '/../partials/header.php';
require __DIR__ . '/../partials/sidebar.php';
require __DIR__ . '/../views/settings/security.php';
require __DIR__ . '/../partials/footer.php';
