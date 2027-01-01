<?php
declare(strict_types=1);

/**
 * Upload-Seite, eine Einladung (4.5.2): Link nach dem Anlegen, erneut senden, widerrufen, Einsendungen.
 *
 * @var array<string, mixed> $data UploadPageModule::invitationData()
 * @var string $csrfToken
 */

use CMS\Services\PublicUpload\UploadInbox;
use CMS\Services\PublicUpload\UploadInvitationService;
use CMS\Services\PublicUpload\UploadText;

if (!defined('ABSPATH')) {
    exit;
}

$upE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$upT = static fn (string $key, array $replace = []): string => $upE(UploadPageModule::text($key, $replace));
$upDate = static fn (mixed $value): string => ($time = strtotime((string) $value)) !== false ? date('d.m.Y H:i', $time) : '–';
$upInvitation = $data['invitation'];
$upId = (int) $upInvitation['id'];
$upState = (string) $upInvitation['state'];
$upSelf = UploadPageModule::url('invitations', ['id' => $upId]);
require __DIR__ . '/page-header.php';
?>
        <p><a href="<?= $upE(UploadPageModule::url('invitations')) ?>"><?= $upT('back') ?></a></p>
        <?php if (!$data['usable']): ?><div class="alert alert-warning" role="status" data-upload-unusable><?= $upT('invitations_off') ?></div><?php endif; ?>
        <?php if ($data['link'] !== ''): ?>
            <div class="card mb-4" data-upload-link>
                <div class="card-body">
                    <label class="form-label" for="inviteLink"><?= $upT('link') ?></label>
                    <input type="text" class="form-control" id="inviteLink" value="<?= $upE($data['link']) ?>" readonly autocomplete="off" aria-describedby="inviteLinkHint">
                    <div class="form-hint" id="inviteLinkHint"><?= $upT('link_hint') ?></div>
                </div>
            </div>
        <?php endif; ?>

        <div class="card mb-4">
            <div class="card-header"><h2 class="card-title text-break"><?= $upE($upInvitation['label']) ?></h2></div>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-sm-4"><?= $upT('col_state') ?></dt><dd class="col-sm-8" data-invitation-state="<?= $upE($upState) ?>"><?= $upT('state_' . $upState) ?></dd>
                    <dt class="col-sm-4"><?= $upT('invite_email') ?></dt><dd class="col-sm-8 text-break"><?= (string) $upInvitation['email'] !== '' ? $upE($upInvitation['email']) : '–' ?></dd>
                    <dt class="col-sm-4"><?= $upT('col_expires') ?></dt><dd class="col-sm-8"><?= $upE($upDate($upInvitation['expires_at'])) ?></dd>
                    <dt class="col-sm-4"><?= $upT('col_used') ?></dt><dd class="col-sm-8"><?= (int) $upInvitation['used_submissions'] ?> / <?= (int) $upInvitation['max_submissions'] ?></dd>
                    <?php foreach ($upInvitation['limits'] as $upKey => $upValue): ?>
                        <dt class="col-sm-4"><?= $upT('set_' . $upKey) ?></dt><dd class="col-sm-8"><?= (int) $upValue ?><?= str_ends_with($upKey, '_mb') ? ' ' . $upT('unit_mb') : '' ?></dd>
                    <?php endforeach; ?>
                </dl>
            </div>
            <?php if ($upState !== 'revoked'): ?>
                <div class="card-footer">
                    <?php if ($upState !== 'used'): ?>
                        <form method="post" action="<?= $upE($upSelf) ?>" class="mb-3" data-upload-resend>
                            <input type="hidden" name="csrf_token" value="<?= $upE($csrfToken) ?>">
                            <input type="hidden" name="action" value="resend_invitation">
                            <input type="hidden" name="invitation_id" value="<?= $upId ?>">
                            <div class="row g-3 align-items-end">
                                <div class="col-sm-4">
                                    <label class="form-label" for="resendDays"><?= $upT('resend_days') ?></label>
                                    <input type="number" class="form-control" id="resendDays" name="days" min="1" max="<?= UploadInvitationService::MAX_DAYS ?>" placeholder="<?= $upT($upState === 'expired' ? 'resend_days_default' : 'resend_days_keep') ?>">
                                </div>
                                <div class="col-sm-4">
                                    <label class="form-label" for="resendLocale"><?= $upT('invite_locale') ?></label>
                                    <select class="form-select" id="resendLocale" name="mail_locale"><option value="de"><?= $upT('lang_de') ?></option><option value="en"><?= $upT('lang_en') ?></option></select>
                                </div>
                                <div class="col-sm-4"><button type="submit" class="btn btn-primary"><?= $upT((string) $upInvitation['email'] !== '' ? 'resend' : 'renew') ?></button></div>
                            </div>
                            <div class="form-hint"><?= $upT('resend_hint') ?></div>
                        </form>
                    <?php endif; ?>
                    <form method="post" action="<?= $upE($upSelf) ?>" data-confirm-title="<?= $upT('revoke') ?>" data-confirm-message="<?= $upT('revoke_question') ?>" data-confirm-text="<?= $upT('revoke') ?>" data-upload-revoke>
                        <input type="hidden" name="csrf_token" value="<?= $upE($csrfToken) ?>">
                        <input type="hidden" name="action" value="revoke_invitation">
                        <input type="hidden" name="invitation_id" value="<?= $upId ?>">
                        <button type="submit" class="btn btn-outline-danger"><?= $upT('revoke') ?></button>
                    </form>
                </div>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="card-title"><?= $upT('submissions') ?></h2></div>
            <?php if ($data['submissions'] === []): ?>
                <div class="card-body"><p class="text-secondary mb-0"><?= $upT('submissions_empty') ?></p></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table">
                        <thead><tr><th scope="col"><?= $upT('col_reference') ?></th><?php if ($data['may_open']): ?><th scope="col"><?= $upT('col_sender') ?></th><?php endif; ?><th scope="col"><?= $upT('col_files') ?></th><th scope="col"><?= $upT('col_state') ?></th><th scope="col"><?= $upT('col_received') ?></th></tr></thead>
                        <tbody>
                            <?php foreach ($data['submissions'] as $upRow): ?>
                                <tr data-submission="<?= (int) $upRow['id'] ?>">
                                    <td><?php if ($data['may_open']): ?><a href="<?= $upE(UploadInbox::ROUTE . '?id=' . (int) $upRow['id']) ?>"><?= $upE($upRow['reference']) ?></a><?php else: ?><?= $upE($upRow['reference']) ?><?php endif; ?></td>
                                    <?php if ($data['may_open']): ?><td class="text-break"><?= $upE((string) $upRow['sender_name'] !== '' ? $upRow['sender_name'] : ((string) $upRow['sender_email'] !== '' ? $upRow['sender_email'] : '–')) ?></td><?php endif; ?>
                                    <td><?= (int) $upRow['file_count'] ?> (<?= $upE(UploadText::bytes((int) $upRow['total_bytes'])) ?>)</td>
                                    <td><?= $upE(UploadText::t('public_upload.inbox.status.' . $upRow['status'])) ?></td>
                                    <td class="text-nowrap"><?= $upE($upDate($upRow['created_at'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($data['may_open'] && $data['submission_count'] > count($data['submissions'])): ?>
                    <div class="card-footer"><a href="<?= $upE(UploadInbox::ROUTE . '?invitation=' . $upId) ?>"><?= $upT('submissions_all', ['{count}' => (string) $data['submission_count']]) ?></a></div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
