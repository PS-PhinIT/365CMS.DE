<?php
declare(strict_types=1);

/**
 * Formular „Als Benutzer ansehen“ am Benutzerkonto (4.5.4). Ohne JavaScript bedienbar; geprüft wird in ViewAsService::start().
 *
 * @var string $viewAsRefusal Grund aus ViewAsService::refusal(), '' = das Konto lässt sich ansehen
 * @var string $csrfToken
 * @var object $user
 * @var int $userId
 * @var string $usersAdminPath
 */

use CMS\Auth\AuthManager;
use CMS\Auth\SSO\EntraSsoService;
use CMS\Services\ViewAs\ViewAsPage;
use CMS\Services\ViewAs\ViewAsService;

if (!defined('ABSPATH')) {
    exit;
}

$vaE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$vaT = static fn (string $key, array $replace = []): string => $vaE(ViewAsPage::text('start.' . $key, $replace));
$vaName = trim((string) ($user->display_name ?? '')) ?: (string) ($user->username ?? '');
// Nach einer Ablehnung bleibt der Grund stehen, auch ohne JavaScript; das Passwort nie.
$vaReason = '';
foreach (is_array($rejectedInput ?? null) ? $rejectedInput : [] as $vaField) {
    if (($vaField[0] ?? '') === 'view_as_reason') {
        $vaReason = (string) ($vaField[1] ?? '');
    }
}
?>
<div class="card mt-3" id="view-as">
    <div class="card-header"><h2 class="card-title"><?= $vaT('title') ?></h2></div>
    <?php if ($viewAsRefusal !== ''): ?>
        <div class="card-body"><p class="text-secondary mb-0" data-view-as-refusal="<?= $vaE($viewAsRefusal) ?>"><?= $vaE(ViewAsPage::text('error.' . $viewAsRefusal)) ?></p></div>
    <?php else: ?>
        <form method="post" action="<?= $vaE($usersAdminPath) ?>?action=edit&amp;id=<?= $userId ?>" class="card-body" data-view-as-start>
            <input type="hidden" name="csrf_token" value="<?= $vaE($csrfToken) ?>">
            <input type="hidden" name="action" value="view_as">
            <input type="hidden" name="id" value="<?= $userId ?>">
            <p><?= $vaT('text', ['{name}' => $vaName]) ?></p>
            <div class="row g-3">
                <div class="col-lg-7">
                    <label class="form-label required" for="viewAsReason"><?= $vaT('reason') ?></label>
                    <textarea class="form-control" id="viewAsReason" name="view_as_reason" rows="3" required minlength="<?= ViewAsService::REASON_MIN ?>" maxlength="<?= ViewAsService::REASON_MAX ?>" aria-describedby="viewAsReasonHint"><?= $vaE($vaReason) ?></textarea>
                    <div class="form-hint" id="viewAsReasonHint"><?= $vaT('reason_hint') ?></div>
                </div>
                <div class="col-lg-5">
                    <?php if (ViewAsService::hasFreshLogin()): ?>
                        <p class="mb-0" data-view-as-fresh><?= $vaT('fresh') ?></p>
                    <?php else: ?>
                        <label class="form-label required" for="viewAsPassword"><?= $vaT('password') ?></label>
                        <input type="password" class="form-control" id="viewAsPassword" name="view_as_password" required autocomplete="current-password" aria-describedby="viewAsPasswordHint">
                        <?php $vaHints = array_filter([AuthManager::instance()->isLdapEnabled() ? $vaT('password_hint') : '', EntraSsoService::getInstance()->isAvailable() ? $vaT('sso') : '']); ?>
                        <div class="form-hint" id="viewAsPasswordHint"><?= implode(' ', $vaHints) ?></div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-3 mt-3">
                <button type="submit" class="btn btn-primary"><?= $vaT('submit') ?></button>
                <a href="/admin/view-as-log"><?= $vaT('log') ?></a>
            </div>
        </form>
    <?php endif; ?>
</div>
