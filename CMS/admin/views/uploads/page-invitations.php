<?php
declare(strict_types=1);

/**
 * Upload-Seite, Einladungen: anlegen und Liste (4.5.2).
 *
 * @var array<string, mixed> $data UploadPageModule::invitationsData()
 * @var string $csrfToken
 */

use CMS\Services\PublicUpload\PublicUploadSettings;
use CMS\Services\PublicUpload\UploadInvitationService;

if (!defined('ABSPATH')) {
    exit;
}

$upE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$upT = static fn (string $key, array $replace = []): string => $upE(UploadPageModule::text($key, $replace));
$upDate = static fn (mixed $value): string => ($time = strtotime((string) $value)) !== false ? date('d.m.Y H:i', $time) : '–';
$upBadges = ['active' => 'bg-green-lt', 'used' => 'bg-blue-lt', 'expired' => 'bg-secondary-lt', 'revoked' => 'bg-red-lt'];
require __DIR__ . '/page-header.php';
?>
        <?php if ($data['ready']): ?>
            <?php if (!$data['usable']): ?><div class="alert alert-warning" role="status" data-upload-unusable><?= $upT('invitations_off') ?></div><?php endif; ?>
            <form method="post" action="<?= $upE(UploadPageModule::url('invitations')) ?>" class="card mb-4" data-upload-invite>
                <div class="card-header"><h2 class="card-title"><?= $upT('create_title') ?></h2></div>
                <div class="card-body">
                    <input type="hidden" name="csrf_token" value="<?= $upE($csrfToken) ?>">
                    <input type="hidden" name="action" value="create_invitation">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label required" for="inviteLabel"><?= $upT('invite_label') ?></label>
                            <input type="text" class="form-control" id="inviteLabel" name="label" maxlength="120" required aria-describedby="inviteLabelHint">
                            <div class="form-hint" id="inviteLabelHint"><?= $upT('invite_label_hint') ?></div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="inviteEmail"><?= $upT('invite_email') ?></label>
                            <input type="email" class="form-control" id="inviteEmail" name="email" maxlength="190" aria-describedby="inviteEmailHint">
                            <div class="form-hint" id="inviteEmailHint"><?= $upT('invite_email_hint') ?></div>
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label" for="inviteDays"><?= $upT('invite_days') ?></label>
                            <input type="number" class="form-control" id="inviteDays" name="days" min="1" max="<?= UploadInvitationService::MAX_DAYS ?>" value="<?= UploadInvitationService::DEFAULT_DAYS ?>">
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label" for="inviteCount"><?= $upT('invite_count') ?></label>
                            <input type="number" class="form-control" id="inviteCount" name="max_submissions" min="1" max="<?= UploadInvitationService::MAX_SUBMISSIONS ?>" value="1">
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label" for="inviteLocale"><?= $upT('invite_locale') ?></label>
                            <select class="form-select" id="inviteLocale" name="mail_locale"><option value="de"><?= $upT('lang_de') ?></option><option value="en"><?= $upT('lang_en') ?></option></select>
                        </div>
                    </div>
                    <details class="mt-3">
                        <summary><?= $upT('invite_limits') ?></summary>
                        <p class="text-secondary mt-2"><?= $upT('invite_limits_hint') ?></p>
                        <div class="row g-3">
                            <?php foreach (['max_file_mb', 'max_files', 'max_submission_mb', 'max_per_hour'] as $upKey): ?>
                                <div class="col-sm-6 col-lg-3">
                                    <label class="form-label" for="invite_<?= $upKey ?>"><?= $upT('set_' . $upKey) ?><?= str_ends_with($upKey, '_mb') ? ' (' . $upT('unit_mb') . ')' : '' ?></label>
                                    <input type="number" class="form-control" id="invite_<?= $upKey ?>" name="<?= $upKey ?>" min="<?= PublicUploadSettings::LIMITS[$upKey][0] ?>" max="<?= PublicUploadSettings::LIMITS[$upKey][1] ?>" placeholder="<?= (int) $data['defaults'][$upKey] ?>">
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </details>
                    <button type="submit" class="btn btn-primary mt-3"><?= $upT('create') ?></button>
                </div>
            </form>

            <div class="card">
                <div class="card-header"><h2 class="card-title"><?= $upT('tab_invitations') ?></h2></div>
                <?php if ($data['invitations'] === []): ?>
                    <div class="card-body"><p class="text-secondary mb-0" data-upload-no-invitations><?= $upT('invitations_empty') ?></p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead><tr><th scope="col"><?= $upT('invite_label') ?></th><th scope="col"><?= $upT('col_state') ?></th><th scope="col"><?= $upT('col_used') ?></th><th scope="col"><?= $upT('col_expires') ?></th><th scope="col"><?= $upT('col_creator') ?></th></tr></thead>
                            <tbody>
                                <?php foreach ($data['invitations'] as $upRow): ?>
                                    <tr data-invitation="<?= (int) $upRow['id'] ?>">
                                        <td><a href="<?= $upE(UploadPageModule::url('invitations', ['id' => (int) $upRow['id']])) ?>"><?= $upE($upRow['label']) ?></a><?php if ((string) $upRow['email'] !== ''): ?><div class="small text-secondary text-break"><?= $upE($upRow['email']) ?></div><?php endif; ?></td>
                                        <td><span class="badge <?= $upBadges[$upRow['state']] ?>"><?= $upT('state_' . $upRow['state']) ?></span></td>
                                        <td><?= (int) $upRow['used_submissions'] ?> / <?= (int) $upRow['max_submissions'] ?></td>
                                        <td class="text-nowrap"><?= $upE($upDate($upRow['expires_at'])) ?></td>
                                        <td><?= $upE((string) $upRow['created_by_name'] !== '' ? $upRow['created_by_name'] : '–') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php
                    $listPagination = $data['pagination'];
                    $listPaginationUrl = \CMS\Services\PublicUpload\UploadPage::ADMIN_ROUTE;
                    $listPaginationQuery = ['tab' => 'invitations'];
                    $listPaginationSizes = [];
                    $listPaginationLabel = UploadPageModule::text('tab_invitations');
                    require __DIR__ . '/../partials/list-pagination.php';
                    ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
