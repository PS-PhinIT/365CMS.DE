<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @var array{attempts:array{value:int,source:string,constant:?int,setting:?int},timeout:array{value:int,source:string,constant:?int,setting:?int}} $securityThresholds
 * @var string $securityCsrfToken
 * @var array<string,string>|null $securityAlert
 * @var array{min_length:int,require_uppercase:bool,require_lowercase:bool,require_digit:bool,require_special:bool,max_age_days:int,history:int} $passwordPolicy
 * @var string $passwordPolicyCsrfToken
 * @var array<string,string> $mfaPolicyRoles
 * @var list<string> $mfaPolicyEnforced
 * @var bool $mfaPolicyOwnFactor
 * @var string $mfaPolicyCsrfToken
 * @var bool $passwordPolicyLeaked
 * @var string $loginNotifyMode
 * @var string $loginNotifyCsrfToken
 * @var array{auto_pause:bool,emergency_mail:bool,recipient:string} $faultProtection
 * @var string $faultProtectionCsrfToken
 */

use CMS\Services\LoginThrottleSettings;
use CMS\Services\Security\PasswordPolicyService;

$secEsc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$secT = static fn (string $key, string|int ...$args): string => htmlspecialchars($args !== [] ? vsprintf((string) __($key), $args) : (string) __($key), ENT_QUOTES, 'UTF-8');
$secAlert = is_array($securityAlert ?? null) ? $securityAlert : null;
$secSource = static fn (string $source): string => match ($source) {
    LoginThrottleSettings::SOURCE_SETTING => (string) __('security_settings.source.setting'),
    LoginThrottleSettings::SOURCE_CONSTANT => (string) __('security_settings.source.constant'),
    default => (string) __('security_settings.source.default'),
};
$secAttempts = $securityThresholds['attempts'];
$secTimeout = $securityThresholds['timeout'];
?>
<div class="page-wrapper">
    <div class="page-header d-print-none">
        <div class="container-xl">
            <h1 class="page-title"><?= $secT('security_settings.title') ?></h1>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            <?php require __DIR__ . '/partials-tabs.php'; ?>
            <?php if ($secAlert !== null): ?>
                <div class="alert alert-<?= $secEsc($secAlert['type'] ?? 'info') ?> mt-3" role="status"><?= $secEsc($secAlert['message'] ?? '') ?></div>
            <?php endif; ?>

            <div class="row row-cards mt-1">
                <div class="col-md-6">
                    <div class="card card-sm">
                        <div class="card-body">
                            <div class="text-secondary small"><?= $secT('security_settings.effective_attempts') ?></div>
                            <div class="h2 mb-1"><?= (int) $secAttempts['value'] ?></div>
                            <span class="badge bg-blue-lt"><?= $secEsc($secSource($secAttempts['source'])) ?></span>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="card card-sm">
                        <div class="card-body">
                            <div class="text-secondary small"><?= $secT('security_settings.effective_timeout') ?></div>
                            <div class="h2 mb-1"><?= $secT('security_settings.seconds_minutes', (int) $secTimeout['value'], (string) round($secTimeout['value'] / 60, 1)) ?></div>
                            <span class="badge bg-blue-lt"><?= $secEsc($secSource($secTimeout['source'])) ?></span>
                        </div>
                    </div>
                </div>
            </div>

            <form method="post" action="/admin/settings?tab=security" class="card mt-3">
                <input type="hidden" name="csrf_token" value="<?= $secEsc($securityCsrfToken) ?>">
                <div class="card-header">
                    <h2 class="card-title"><?= $secT('security_settings.heading') ?></h2>
                </div>
                <div class="card-body">
                    <p class="text-secondary"><?= $secT('security_settings.intro') ?></p>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="sec-attempts"><?= $secT('security_settings.attempts') ?></label>
                            <input class="form-control" type="number" id="sec-attempts" name="max_login_attempts"
                                   min="<?= LoginThrottleSettings::MIN_ATTEMPTS ?>" max="<?= LoginThrottleSettings::MAX_ATTEMPTS ?>"
                                   value="<?= $secAttempts['setting'] !== null ? (int) $secAttempts['setting'] : '' ?>"
                                   placeholder="<?= $secAttempts['constant'] !== null ? (int) $secAttempts['constant'] : LoginThrottleSettings::DEFAULT_ATTEMPTS ?>">
                            <div class="form-hint"><?= $secT('security_settings.attempts_hint', LoginThrottleSettings::MIN_ATTEMPTS, LoginThrottleSettings::MAX_ATTEMPTS, $secAttempts['constant'] !== null ? (string) $secAttempts['constant'] : '–') ?></div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="sec-timeout"><?= $secT('security_settings.timeout') ?></label>
                            <div class="input-group">
                                <input class="form-control" type="number" id="sec-timeout" name="login_timeout"
                                       min="<?= LoginThrottleSettings::MIN_TIMEOUT ?>" max="<?= LoginThrottleSettings::MAX_TIMEOUT ?>" step="1"
                                       value="<?= $secTimeout['setting'] !== null ? (int) $secTimeout['setting'] : '' ?>"
                                       placeholder="<?= $secTimeout['constant'] !== null ? (int) $secTimeout['constant'] : LoginThrottleSettings::DEFAULT_TIMEOUT ?>">
                                <span class="input-group-text"><?= $secT('security_settings.seconds') ?></span>
                            </div>
                            <div class="form-hint"><?= $secT('security_settings.timeout_hint', LoginThrottleSettings::MIN_TIMEOUT, LoginThrottleSettings::MAX_TIMEOUT, $secTimeout['constant'] !== null ? (string) $secTimeout['constant'] : '–') ?></div>
                        </div>
                    </div>
                    <p class="form-hint mt-3 mb-0"><?= $secT('security_settings.scope_hint') ?></p>
                </div>
                <div class="card-footer d-flex justify-content-between">
                    <?php if ($secAttempts['setting'] !== null || $secTimeout['setting'] !== null): ?>
                        <button class="btn btn-link" type="submit" name="use_constants" value="1"><?= $secT('security_settings.use_constants') ?></button>
                    <?php else: ?>
                        <span></span>
                    <?php endif; ?>
                    <button class="btn btn-primary" type="submit"><?= $secEsc((string) __('Save Changes')) ?></button>
                </div>
            </form>

            <form method="post" action="/admin/settings?tab=security" class="card mt-3" id="password-policy">
                <input type="hidden" name="csrf_token" value="<?= $secEsc($passwordPolicyCsrfToken) ?>">
                <input type="hidden" name="form" value="password_policy">
                <div class="card-header">
                    <h2 class="card-title"><?= $secT('password_policy.heading') ?></h2>
                </div>
                <div class="card-body">
                    <p class="text-secondary"><?= $secT('password_policy.intro') ?></p>
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label" for="pp-min-length"><?= $secT('password_policy.min_length') ?></label>
                            <input class="form-control" type="number" id="pp-min-length" name="min_length" required
                                   min="<?= PasswordPolicyService::MIN_LENGTH_FLOOR ?>" max="<?= PasswordPolicyService::MIN_LENGTH_CEILING ?>"
                                   value="<?= (int) $passwordPolicy['min_length'] ?>">
                            <div class="form-hint"><?= $secT('password_policy.min_length_hint', PasswordPolicyService::MIN_LENGTH_FLOOR, PasswordPolicyService::MIN_LENGTH_CEILING) ?></div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="pp-history"><?= $secT('password_policy.history') ?></label>
                            <input class="form-control" type="number" id="pp-history" name="history" required
                                   min="0" max="<?= PasswordPolicyService::HISTORY_CEILING ?>" value="<?= (int) $passwordPolicy['history'] ?>">
                            <div class="form-hint"><?= $secT('password_policy.history_hint', PasswordPolicyService::HISTORY_CEILING) ?></div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="pp-max-age"><?= $secT('password_policy.max_age') ?></label>
                            <div class="input-group">
                                <input class="form-control" type="number" id="pp-max-age" name="max_age_days" required
                                       min="0" max="<?= PasswordPolicyService::MAX_AGE_CEILING ?>" value="<?= (int) $passwordPolicy['max_age_days'] ?>">
                                <span class="input-group-text"><?= $secT('password_policy.days') ?></span>
                            </div>
                            <div class="form-hint"><?= $secT('password_policy.max_age_hint', PasswordPolicyService::MAX_AGE_CEILING) ?></div>
                        </div>
                    </div>
                    <fieldset class="mt-3">
                        <legend class="form-label"><?= $secT('password_policy.classes') ?></legend>
                        <?php foreach (PasswordPolicyService::CLASSES as $ppKey => $ppClass): ?>
                            <label class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="require_<?= $secEsc($ppKey) ?>" value="1"<?= !empty($passwordPolicy['require_' . $ppKey]) ? ' checked' : '' ?>>
                                <span class="form-check-label"><?= $secEsc($ppClass['label']) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                    <label class="form-check mt-3">
                        <input class="form-check-input" type="checkbox" name="check_leaked" value="1"<?= $passwordPolicyLeaked ? ' checked' : '' ?>>
                        <span class="form-check-label"><?= $secT('password_policy.check_leaked') ?></span>
                        <span class="form-check-description"><?= $secT('password_policy.check_leaked_hint') ?></span>
                    </label>
                    <p class="form-hint mt-3 mb-0"><?= $secT('password_policy.scope_hint') ?></p>
                </div>
                <div class="card-footer text-end">
                    <button class="btn btn-primary" type="submit"><?= $secEsc((string) __('Save Changes')) ?></button>
                </div>
            </form>

            <form method="post" action="/admin/settings?tab=security" class="card mt-3" id="mfa-policy">
                <input type="hidden" name="csrf_token" value="<?= $secEsc($mfaPolicyCsrfToken) ?>">
                <input type="hidden" name="form" value="mfa_policy">
                <div class="card-header">
                    <h2 class="card-title"><?= $secT('mfa_policy.heading') ?></h2>
                </div>
                <div class="card-body">
                    <p class="text-secondary"><?= $secT('mfa_policy.intro') ?></p>
                    <?php if (!$mfaPolicyOwnFactor): ?>
                        <div class="alert alert-warning" role="status"><?= $secT('mfa_policy.own_factor_missing') ?></div>
                    <?php endif; ?>
                    <fieldset>
                        <legend class="form-label"><?= $secT('mfa_policy.roles') ?></legend>
                        <?php foreach ($mfaPolicyRoles as $mfaRoleKey => $mfaRoleLabel): ?>
                            <label class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="enforced_roles[]" value="<?= $secEsc($mfaRoleKey) ?>"<?= in_array((string) $mfaRoleKey, $mfaPolicyEnforced, true) ? ' checked' : '' ?>>
                                <span class="form-check-label"><?= $secEsc($mfaRoleLabel) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                    <p class="form-hint mt-3 mb-0"><?= $secT('mfa_policy.factors_hint') ?></p>
                </div>
                <div class="card-footer text-end">
                    <button class="btn btn-primary" type="submit"><?= $secEsc((string) __('Save Changes')) ?></button>
                </div>
            </form>

            <form method="post" action="/admin/settings?tab=security" class="card mt-3" id="login-notify">
                <input type="hidden" name="csrf_token" value="<?= $secEsc($loginNotifyCsrfToken) ?>">
                <input type="hidden" name="form" value="login_notify">
                <div class="card-header">
                    <h2 class="card-title"><?= $secT('login_notify.heading') ?></h2>
                </div>
                <div class="card-body">
                    <p class="text-secondary"><?= $secT('login_notify.intro') ?></p>
                    <fieldset>
                        <legend class="form-label"><?= $secT('login_notify.legend') ?></legend>
                        <?php foreach (\CMS\Services\Security\KnownDeviceService::MODES as $notifyMode): ?>
                            <label class="form-check">
                                <input class="form-check-input" type="radio" name="mode" value="<?= $notifyMode ?>"<?= $loginNotifyMode === $notifyMode ? ' checked' : '' ?>>
                                <span class="form-check-label"><?= $secT('login_notify.mode.' . $notifyMode) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                    <p class="form-hint mb-0"><?= $secT('login_notify.hint') ?></p>
                </div>
                <div class="card-footer text-end">
                    <button class="btn btn-primary" type="submit"><?= $secEsc((string) __('Save Changes')) ?></button>
                </div>
            </form>

            <form method="post" action="/admin/settings?tab=security" class="card mt-3" id="fault-protection">
                <input type="hidden" name="csrf_token" value="<?= $secEsc($faultProtectionCsrfToken) ?>">
                <input type="hidden" name="form" value="fault_protection">
                <div class="card-header">
                    <h2 class="card-title"><?= $secT('fault_protection.heading') ?></h2>
                </div>
                <div class="card-body">
                    <p class="text-secondary"><?= $secT('fault_protection.intro') ?></p>
                    <?php foreach (['auto_pause', 'emergency_mail'] as $faultKey): ?>
                        <label class="form-check">
                            <input class="form-check-input" type="checkbox" name="<?= $faultKey ?>" value="1"<?= $faultProtection[$faultKey] ? ' checked' : '' ?>>
                            <span class="form-check-label"><?= $secT('fault_protection.' . $faultKey) ?></span>
                        </label>
                    <?php endforeach; ?>
                    <?php if ($faultProtection['recipient'] !== ''): ?>
                        <p class="form-hint"><?= $secT('fault_protection.recipient', $faultProtection['recipient']) ?></p>
                    <?php else: ?>
                        <div class="alert alert-warning" role="status"><?= $secT('fault_protection.recipient_missing') ?></div>
                    <?php endif; ?>
                    <p class="form-hint mb-0"><?= $secT('fault_protection.path_hint') ?></p>
                </div>
                <div class="card-footer text-end">
                    <button class="btn btn-primary" type="submit"><?= $secEsc((string) __('Save Changes')) ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
