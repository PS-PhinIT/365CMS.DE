<?php
declare(strict_types=1);

use CMS\Member\MemberI18n;

if (!defined('ABSPATH')) {
    exit;
}

require __DIR__ . '/includes/bootstrap.php';

if (class_exists('\CMS\Services\CoreModuleService')
    && !\CMS\Services\CoreModuleService::getInstance()->isModuleEnabled('subscription_member_area')) {
    // 4.4.4: Hinweis aus den Abo-Einstellungen; er wurde gespeichert, aber nirgends angezeigt.
    if (!\CMS\Services\CoreModuleService::getInstance()->isModuleEnabled('subscriptions')) {
        $notice = trim((string) (\CMS\Database::instance()->get_var(
            'SELECT option_value FROM ' . \CMS\Database::instance()->getPrefix() . "settings WHERE option_name = 'subscription_disabled_notice'"
        ) ?? ''));
        if ($notice !== '') {
            $controller->flash('info', $notice);
        }
    }
    $controller->redirect($controller->getHomePath());
}

// Release-Prüfung 4.1.0 (FUN-410-21): Kündigung durch das Mitglied zum Ende der bezahlten Periode.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string) ($_POST['action'] ?? '') === 'cancel_subscription') {
    if (!$controller->verifyCsrf('subscription_cancel')) {
        $controller->flash('danger', $t('member.subscription.cancel_csrf'));
    } elseif (empty($_POST['confirm_cancel'])) {
        $controller->flash('warning', $t('member.subscription.cancel_confirm'));
    } else {
        $cancel = \CMS\Services\Payments\PaymentService::getInstance()->cancelMemberSubscription($controller->getUserId());
        $controller->flash(!empty($cancel['success']) ? 'success' : 'danger', (string) ($cancel['message'] ?? $cancel['error'] ?? ''));
    }
    $controller->redirect('/member/subscription');
}

$trials = \CMS\Services\Access\TrialService::getInstance();

// 4.6.2: Testphase ohne Zahlungsmittel. Keine Bestellung, keine Rechnung.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string) ($_POST['action'] ?? '') === 'start_trial') {
    if (!$controller->verifyCsrf('subscription_trial')) {
        $controller->flash('danger', $t('member.subscription.cancel_csrf'));
    } else {
        $planId = $_POST['plan_id'] ?? '';
        $started = $trials->start($controller->getUserId(), is_string($planId) && ctype_digit($planId) ? (int) $planId : 0);
        $started['success']
            ? $controller->flash('success', $t('member.subscription.trial_started', ['date' => MemberI18n::formatDate($started['ends_at'], false)]))
            : $controller->flash('warning', $t('member.subscription.trial_error_' . $started['error']));
    }
    $controller->redirect('/member/subscription');
}

$pageTitle = $t('member.nav.subscription');
$pageKey = 'subscription';
$pageAssets = [];
$memberService = \CMS\Services\MemberService::getInstance();
$subscription = $memberService->getUserSubscription($controller->getUserId());
$renewalNotice = $memberService->getSubscriptionRenewalNotice($controller->getUserId());
$packages = $memberService->getAvailablePackages();
$orders = $controller->getOrders();
// Ohne Testtage keine Abfrage.
$trialChecks = $trials->check($controller->getUserId(), $packages);
$isTrial = ($subscription->status ?? '') === 'trial';
// Ein pausiertes Abo gibt keinen Zugang; daneben kann ein Paket über eine Gruppe oder das kostenlose gelten.
$paused = \CMS\SubscriptionManager::instance()->pausedSubscription($controller->getUserId());
// Ein Paket über eine Gruppe kann der Testphase vorgehen; sie läuft dann daneben und bleibt sichtbar.
$trial = $isTrial ? $subscription : (in_array(\CMS\Services\Access\TrialService::RUNNING, $trialChecks, true) ? $trials->current($controller->getUserId()) : null);
$renewalSeverity = (string) ($renewalNotice['severity'] ?? 'info');
$renewalAlertClass = match ($renewalSeverity) {
    'danger' => 'alert-danger',
    'warning' => 'alert-warning',
    default => 'alert-info',
};
$isEnglish = MemberI18n::locale() === 'en';
$caseLinks = \CMS\Services\Forms\FormCases::links(MemberI18n::locale());
$money = static fn (float $amount): string => '€ ' . number_format($amount, 2, $isEnglish ? '.' : ',', $isEnglish ? ',' : '.');

include __DIR__ . '/partials/header.php';
?>
<div class="row g-4">
    <div class="col-12 col-xl-4 vstack gap-4">
        <section class="card" aria-labelledby="member-subscription-active-title">
            <div class="card-header"><h2 class="card-title" id="member-subscription-active-title"><?= $e($t('member.subscription.active')) ?></h2></div>
            <div class="card-body">
                <?php if ($subscription !== null && !$isTrial): ?>
                    <p class="display-6 mb-2"><?= $e($subscription->package_name ?? $subscription->name ?? '') ?></p>
                    <?php if (!empty($subscription->status)): ?>
                        <div class="badge bg-primary-lt mb-3"><?= $e(in_array($subscription->status, ['active', 'trial', 'cancelled', 'expired', 'suspended'], true) ? $t('member.subscription.state_' . $subscription->status) : $subscription->status) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($renewalNotice['due_label'])): ?>
                        <p class="text-secondary mb-3">
                            <?= $e($t(!empty($renewalNotice['is_auto_renewal']) ? 'member.subscription.next_renewal' : 'member.subscription.runs_until', ['date' => (string) $renewalNotice['due_label']])) ?>
                        </p>
                    <?php elseif (!empty($subscription->end_date)): ?>
                        <p class="text-secondary mb-3"><?= $e($t('member.subscription.runs_until', ['date' => MemberI18n::formatDate((string) $subscription->end_date, false)])) ?></p>
                    <?php endif; ?>
                    <?php if (!empty($subscription->cancelled_at) && !empty($subscription->end_date)): ?>
                        <p class="text-warning mb-3"><?= $e($t('member.subscription.cancelled_until', ['date' => MemberI18n::formatDate((string) $subscription->end_date, false)])) ?></p>
                    <?php elseif (!empty($subscription->end_date)): ?>
                        <form method="post" action="/member/subscription" class="mb-3">
                            <input type="hidden" name="action" value="cancel_subscription">
                            <input type="hidden" name="csrf_token" value="<?= $e($controller->csrfToken('subscription_cancel')) ?>">
                            <label class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="confirm_cancel" value="1" required>
                                <span class="form-check-label small"><?= $e($t('member.subscription.cancel_confirm')) ?></span>
                            </label>
                            <button type="submit" class="btn btn-sm btn-outline-danger"><?= $e($t('member.subscription.cancel')) ?></button>
                        </form>
                    <?php endif; ?>
                    <?php if (!empty($renewalNotice['has_notice'])): ?>
                        <div class="alert <?= $e($renewalAlertClass) ?> mb-0" role="<?= $renewalSeverity === 'danger' ? 'alert' : 'status' ?>">
                            <?php if (!empty($renewalNotice['title'])): ?>
                                <div class="fw-semibold mb-1"><?= $e($renewalNotice['title']) ?></div>
                            <?php endif; ?>
                            <div><?= $e($renewalNotice['message'] ?? '') ?></div>
                        </div>
                    <?php endif; ?>
                <?php elseif ($trial === null && $paused === null): ?>
                    <p class="text-secondary mb-0"><?= $e($t('member.subscription.none')) ?></p>
                <?php endif; ?>
                <?php if ($paused !== null): ?>
                    <div<?= $subscription === null ? '' : ' class="border-top pt-3 mt-3"' ?> data-member-paused>
                        <p class="<?= $subscription === null ? 'display-6' : 'fw-medium' ?> mb-2"><?= $e($paused->name ?? '') ?></p>
                        <p class="mb-3"><span class="badge bg-secondary-lt"><?= $e(!empty($paused->paused_at) ? $t('member.subscription.paused_since', ['date' => MemberI18n::formatDate((string) $paused->paused_at, false)]) : $t('member.subscription.state_suspended')) ?></span></p>
                        <p class="text-secondary<?= !empty($paused->end_date) ? ' mb-3' : ' mb-0' ?>"><?= $e($t('member.subscription.paused_note')) ?></p>
                        <?php if (!empty($paused->cancelled_at)): ?>
                            <p class="text-warning mb-0"><?= $e($t('member.subscription.paused_cancelled')) ?></p>
                        <?php elseif (!empty($paused->end_date) && !empty($paused->paused_at)): ?>
                            <form method="post" action="/member/subscription">
                                <input type="hidden" name="action" value="cancel_subscription">
                                <input type="hidden" name="csrf_token" value="<?= $e($controller->csrfToken('subscription_cancel')) ?>">
                                <label class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" name="confirm_cancel" value="1" required>
                                    <span class="form-check-label small"><?= $e($t('member.subscription.paused_cancel_confirm')) ?></span>
                                </label>
                                <button type="submit" class="btn btn-sm btn-outline-danger"><?= $e($t('member.subscription.cancel')) ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php if ($trial !== null): $trialEnd = MemberI18n::formatDate((string) $trial->end_date, false); ?>
                    <div<?= $isTrial ? '' : ' class="border-top pt-3 mt-3"' ?> data-member-trial>
                        <p class="<?= $isTrial ? 'display-6' : 'fw-medium' ?> mb-2"><?= $e($trial->package_name ?? $trial->plan_name ?? $trial->name ?? '') ?></p>
                        <p class="mb-3"><span class="badge bg-primary-lt"><?= $e(!empty($trial->end_date) ? $t('member.subscription.trial_until', ['date' => $trialEnd]) : $t('member.subscription.state_trial')) ?></span></p>
                        <?php if (!empty($trial->cancelled_at)): ?>
                            <p class="text-warning mb-3"><?= $e($t('member.subscription.cancelled_until', ['date' => $trialEnd])) ?></p>
                        <?php elseif (!empty($trial->end_date)): ?>
                            <p class="text-secondary mb-3"><?= $e($t('member.subscription.trial_note')) ?></p>
                            <form method="post" action="/member/subscription">
                                <input type="hidden" name="action" value="cancel_subscription">
                                <input type="hidden" name="csrf_token" value="<?= $e($controller->csrfToken('subscription_cancel')) ?>">
                                <label class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" name="confirm_cancel" value="1" required>
                                    <span class="form-check-label small"><?= $e($t('member.subscription.trial_cancel_confirm')) ?></span>
                                </label>
                                <button type="submit" class="btn btn-sm btn-outline-danger"><?= $e($t('member.subscription.trial_cancel')) ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
        <section class="card" aria-labelledby="member-subscription-packages-title">
            <div class="card-header"><h2 class="card-title" id="member-subscription-packages-title"><?= $e($t('member.subscription.packages')) ?></h2></div>
            <?php if ($packages === []): ?>
                <div class="card-body text-secondary"><?= $e($t('member.subscription.packages_empty')) ?></div>
            <?php else: ?>
                <ul class="list-group list-group-flush">
                    <?php foreach ($packages as $package): ?>
                        <li class="list-group-item">
                            <div class="d-flex justify-content-between align-items-start gap-3">
                                <div>
                                    <div class="fw-medium"><?= $e($package->name ?? '') ?></div>
                                    <div class="text-secondary small"><?= $e($package->description ?? '') ?></div>
                                </div>
                                <?php if (isset($package->price_monthly)): ?>
                                    <div class="text-end">
                                        <div class="fw-medium"><?= $e($money((float) $package->price_monthly)) ?></div>
                                        <div class="text-secondary small"><?= $e($t('member.subscription.monthly')) ?></div>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php $trialCheck = $trialChecks[(int) $package->id] ?? null; ?>
                            <?php if ($trialCheck === ''): ?>
                                <form method="post" action="/member/subscription" class="mt-2">
                                    <input type="hidden" name="action" value="start_trial">
                                    <input type="hidden" name="plan_id" value="<?= (int) $package->id ?>">
                                    <input type="hidden" name="csrf_token" value="<?= $e($controller->csrfToken('subscription_trial')) ?>">
                                    <button type="submit" class="btn btn-sm btn-primary" aria-describedby="member-trial-<?= (int) $package->id ?>"><?= $e($t('member.subscription.trial_start')) ?><span class="visually-hidden">: <?= $e($package->name ?? '') ?></span></button>
                                    <div class="text-secondary small mt-1" id="member-trial-<?= (int) $package->id ?>"><?= $e($t('member.subscription.trial_ends', ['date' => MemberI18n::formatDate($trials->endOf($trials->days($package)), false)])) ?></div>
                                </form>
                            <?php elseif ($trialCheck === \CMS\Services\Access\TrialService::UNVERIFIED): ?>
                                <p class="text-secondary small mt-2 mb-0"><?= $e($t('member.subscription.trial_error_unverified')) ?></p>
                            <?php elseif ($trial !== null && (int) $trial->plan_id === (int) $package->id): ?>
                                <a class="btn btn-sm btn-outline-primary mt-2" href="/order?plan=<?= (int) $package->id ?>"><?= $e($t('member.subscription.trial_order')) ?></a>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>

    <div class="col-12 col-xl-8">
        <section class="card" aria-labelledby="member-subscription-orders-title">
            <div class="card-header">
                <h2 class="card-title" id="member-subscription-orders-title"><?= $e($t('member.subscription.orders')) ?></h2>
                <div class="card-actions"><a href="/member/subscription/invoices" class="btn btn-sm btn-outline-primary"><?= $e($t('member.subscription.invoices_link')) ?></a></div>
            </div>
            <div class="table-responsive">
                <table class="table card-table table-vcenter">
                    <caption class="visually-hidden"><?= $e($t('member.subscription.orders')) ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?= $e($t('member.subscription.col_order')) ?></th>
                            <th scope="col"><?= $e($t('member.subscription.col_package')) ?></th>
                            <th scope="col"><?= $e($t('member.subscription.col_status')) ?></th>
                            <th scope="col"><?= $e($t('member.subscription.col_amount')) ?></th>
                            <th scope="col"><?= $e($t('member.subscription.col_date')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($orders === []): ?>
                            <tr><td colspan="5" class="text-secondary"><?= $e($t('member.subscription.orders_empty')) ?></td></tr>
                        <?php else: ?>
                            <?php foreach ($orders as $order): ?>
                                <?php
                                $status = strtolower(trim((string)($order->normalized_status ?? $order->status ?? 'pending')));
                                $knownStatus = in_array($status, ['paid', 'pending', 'cancelled', 'refunded', 'failed'], true);
                                $statusLabel = $knownStatus ? $t('member.subscription.status_' . $status) : ($status !== '' ? $status : $t('member.common.unknown'));
                                $statusClass = match ($status) {
                                    'paid' => 'green',
                                    'pending' => 'yellow',
                                    'cancelled', 'failed' => 'red',
                                    'refunded' => 'azure',
                                    default => 'secondary',
                                };
                                ?>
                                <tr>
                                    <td>
                                        <div class="fw-medium"><?= $e($order->order_number ?? ('#' . (int)($order->id ?? 0))) ?></div>
                                        <div class="text-secondary small"><?= $e($order->resolved_customer_email ?? $order->customer_email ?? $order->email ?? '') ?></div>
                                        <?php foreach ($caseLinks as $caseLink): ?>
                                            <a class="small d-block" href="<?= $e($caseLink['url'] . '?ref=' . rawurlencode((string) ($order->order_number ?? ''))) ?>"><?= $e($caseLink['label']) ?></a>
                                        <?php endforeach; ?>
                                    </td>
                                    <td><?= $e(($order->plan_name ?? '') !== '' ? $order->plan_name : $t('member.common.unknown')) ?></td>
                                    <td><span class="badge bg-<?= $e($statusClass) ?>-lt"><?= $e($statusLabel) ?></span></td>
                                    <td><?= isset($order->display_amount) ? $e($money((float) $order->display_amount)) : '–' ?></td>
                                    <td><?= $e(MemberI18n::formatDate($order->created_at ?? '', false)) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</div>
<?php include __DIR__ . '/partials/footer.php';
