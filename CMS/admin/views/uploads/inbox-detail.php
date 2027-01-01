<?php
declare(strict_types=1);

/**
 * Eingegangene Dateien, eine Einsendung (4.5.2).
 *
 * @var array<string, mixed> $data UploadInboxModule::detailData()
 * @var string $csrfToken
 */

use CMS\Services\PublicUpload\UploadInbox;
use CMS\Services\PublicUpload\UploadRepository;
use CMS\Services\PublicUpload\UploadText;

if (!defined('ABSPATH')) {
    exit;
}

$udE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$udT = static fn (string $key, array $replace = []): string => $udE(UploadInboxModule::text($key, $replace));
$udDate = static fn (mixed $value): string => ($time = strtotime((string) $value)) !== false ? date('d.m.Y H:i', $time) : '–';
$udItem = $data['submission'];
$udId = (int) $udItem['id'];
$udBadges = ['new' => 'bg-blue-lt', 'accepted' => 'bg-green-lt', 'rejected' => 'bg-secondary-lt'];
$udScanBadges = ['clean' => 'bg-green-lt', 'infected' => 'bg-red-lt', 'pending' => 'bg-blue-lt', 'error' => 'bg-orange-lt'];
$udMedia = UploadInboxModule::canTake(UploadInbox::MEDIA);
$udDownload = UploadInboxModule::canTake(UploadInbox::DOWNLOAD);
$udTake = $data['adoptable'] && ($udMedia || $udDownload);
$udForm = $udE($data['form']);
$udFacts = array_filter([
    'received' => $udDate($udItem['created_at']),
    'access' => UploadInboxModule::text('access.' . $udItem['access_mode']) . ((string) $udItem['invitation_label'] !== '' ? ': ' . $udItem['invitation_label'] : ''),
    'name' => (string) $udItem['sender_name'],
    'email' => (string) $udItem['sender_email'],
    'account' => (string) $udItem['user_name'],
    'handled' => (string) $udItem['handled_at'] === '' ? '' : ((string) $udItem['handled_by_name'] === '' ? $udDate($udItem['handled_at'])
        : UploadInboxModule::text('handled_by', ['{date}' => $udDate($udItem['handled_at']), '{name}' => (string) $udItem['handled_by_name']])),
], static fn (string $value): bool => $value !== '');
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="page-pretitle"><a href="<?= $udE(UploadInbox::ROUTE) ?>"><?= $udT('back') ?></a></div>
        <h1 class="page-title"><?= $udT('detail_title', ['{reference}' => (string) $udItem['reference']]) ?></h1>
        <div class="mt-1"><span class="badge <?= $udBadges[$udItem['status']] ?? 'bg-secondary-lt' ?>" data-upload-status="<?= $udE($udItem['status']) ?>"><?= $udT('status.' . $udItem['status']) ?></span></div>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>

        <div class="row g-4">
            <div class="col-lg-4">
                <div class="card mb-4">
                    <div class="card-body">
                        <dl class="mb-0" data-upload-facts>
                            <?php foreach ($udFacts as $udKey => $udValue): ?>
                                <dt><?= $udT($udKey) ?></dt><dd class="text-break"><?= $udE($udValue) ?></dd>
                            <?php endforeach; ?>
                            <dt><?= $udT('message') ?></dt>
                            <dd class="text-break mb-0" data-upload-message><?= (string) $udItem['message'] !== '' ? nl2br($udE($udItem['message'])) : '<span class="text-secondary">' . $udT('message_none') . '</span>' ?></dd>
                        </dl>
                    </div>
                </div>
                <form method="post" action="<?= $udE(UploadInbox::ROUTE) ?>" class="card" data-upload-close>
                    <div class="card-header"><h2 class="card-title"><?= $udT('actions_title') ?></h2></div>
                    <div class="card-body d-flex flex-wrap gap-2">
                        <input type="hidden" name="csrf_token" value="<?= $udE($csrfToken) ?>">
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="from" value="detail">
                        <input type="hidden" name="ids[]" value="<?= $udId ?>">
                        <?php if ($udItem['status'] === UploadRepository::NEW): ?><button type="submit" class="btn btn-outline-danger" name="bulk_action" value="reject"><?= $udT('reject') ?> …</button><?php endif; ?>
                        <button type="submit" class="btn btn-outline-danger" name="bulk_action" value="delete"><?= $udT('delete') ?> …</button>
                    </div>
                </form>
            </div>

            <div class="col-lg-8">
                <?php if ($data['open']): ?>
                    <div class="alert alert-info" role="note" data-upload-scanner="<?= $data['scanner'] ? 'on' : 'off' ?>">
                        <p class="mb-0"><?= $udT($data['scanner'] ? 'scanner' : 'no_scanner') ?></p>
                        <?php if ($data['scanner']): ?>
                            <form method="post" action="<?= $udE(UploadInbox::ROUTE) ?>" class="mt-2" data-upload-rescan>
                                <input type="hidden" name="csrf_token" value="<?= $udE($csrfToken) ?>">
                                <input type="hidden" name="action" value="scan">
                                <input type="hidden" name="submission_id" value="<?= $udId ?>">
                                <button type="submit" class="btn btn-sm"><?= $udT('rescan') ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <div class="card">
                    <div class="card-header"><h2 class="card-title"><?= $udT('files_title') ?></h2></div>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($data['files'] as $udFile): ?>
                            <?php $udName = (string) $udFile['original_name']; $udTarget = (string) $udFile['target_type']; $udRef = (string) $udFile['target_ref']; ?>
                            <li class="list-group-item" data-upload-file="<?= (int) $udFile['id'] ?>">
                                <div class="row g-3 align-items-start">
                                    <?php if ($udTake): ?>
                                        <div class="col-auto"><input class="form-check-input m-0" type="checkbox" name="ids[]" value="<?= (int) $udFile['id'] ?>" form="<?= $udForm ?>" autocomplete="off" aria-label="<?= $udT('select_file', ['{name}' => $udName]) ?>"<?= $udFile['may_adopt'] ? ' checked' : ' disabled' ?>></div>
                                    <?php endif; ?>
                                    <div class="col">
                                        <div class="row g-3">
                                            <?php if ($udFile['preview']): ?>
                                                <div class="col-sm-4"><img class="img-fluid rounded border" src="<?= $udE(UploadInbox::ROUTE . '?preview=' . $udFile['id']) ?>" alt="<?= $udT('preview_alt', ['{name}' => $udName]) ?>" loading="lazy" decoding="async"></div>
                                            <?php endif; ?>
                                            <div class="<?= $udFile['preview'] ? 'col-sm-8' : 'col-12' ?>">
                                                <div class="fw-semibold text-break"><?= $udE($udName) ?></div>
                                                <div class="small text-secondary text-break"><?= $udE(strtoupper((string) $udFile['extension']) . ', ' . UploadText::bytes((int) $udFile['size_bytes']) . ', ' . $udFile['mime']) ?></div>
                                                <?php if ($udTarget !== '' && $udRef !== ''): ?>
                                                    <p class="mt-2 mb-0 text-break" data-upload-target="<?= $udE($udTarget) ?>"><?= $udT($udTarget === UploadInbox::MEDIA ? 'in_media' : 'in_download', ['{target}' => $udRef]) ?></p>
                                                    <?php if ($data['is_admin']): ?>
                                                        <?php $udDir = str_contains($udRef, '/') ? dirname($udRef) : ''; ?>
                                                        <a href="<?= $udE($udTarget === UploadInbox::MEDIA ? '/admin/media?' . http_build_query(['path' => $udDir, 'highlight' => $udRef]) : '/admin/downloads?' . http_build_query(['action' => 'edit', 'id' => $udRef])) ?>"><?= $udT($udTarget === UploadInbox::MEDIA ? 'open_media' : 'open_download') ?></a>
                                                    <?php endif; ?>
                                                <?php elseif (!$udFile['open']): ?>
                                                    <p class="mt-2 mb-0 text-secondary"><?= $udT('file_deleted') ?></p>
                                                <?php else: ?>
                                                    <div class="mt-2 d-flex flex-wrap align-items-center gap-2">
                                                        <span class="badge <?= $udScanBadges[$udFile['scan_result']] ?? 'bg-secondary-lt' ?>" data-upload-scan="<?= $udE($udFile['scan_result']) ?>"><?= $udT('scan.' . $udFile['scan_result']) ?></span>
                                                        <a class="btn btn-sm" href="<?= $udE(UploadInbox::ROUTE . '?file=' . $udFile['id']) ?>" aria-label="<?= $udT('download') ?>: <?= $udE($udName) ?>"><?= $udT('download') ?></a>
                                                    </div>
                                                    <details class="mt-2 small"><summary><?= $udT('checksum') ?></summary><code class="text-break"><?= $udE($udFile['sha256']) ?></code></details>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($udTake): ?>
                        <form method="post" action="<?= $udE(UploadInbox::ROUTE) ?>" id="<?= $udForm ?>" class="card-body border-top" data-upload-take>
                            <h3 class="h4"><?= $udT('take_title') ?></h3>
                            <input type="hidden" name="csrf_token" value="<?= $udE($csrfToken) ?>">
                            <input type="hidden" name="action" value="files">
                            <input type="hidden" name="submission_id" value="<?= $udId ?>">
                            <?php if ($udMedia): ?>
                                <label class="form-label" for="uploadFolder"><?= $udT('folder') ?></label>
                                <select class="form-select" id="uploadFolder" name="folder" aria-describedby="uploadFolderHint">
                                    <?php foreach ($data['folders'] as $udPath => $udLabel): ?><option value="<?= $udE($udPath) ?>"><?= $udE($udLabel) ?></option><?php endforeach; ?>
                                </select>
                                <p class="form-hint mt-1" id="uploadFolderHint"><?= $udT('folder_hint') ?></p>
                            <?php endif; ?>
                            <?php if ($udDownload): ?><p class="form-hint"><?= $udT('download_hint') ?></p><?php endif; ?>
                            <div class="d-flex flex-wrap gap-2">
                                <?php if ($udMedia): ?><button type="submit" class="btn btn-primary" name="bulk_action" value="media"><?= $udT('take_media') ?></button><?php endif; ?>
                                <?php if ($udDownload): ?><button type="submit" class="btn" name="bulk_action" value="download"><?= $udT('take_download') ?></button><?php endif; ?>
                            </div>
                        </form>
                    <?php elseif ($data['open'] && !$udMedia && !$udDownload): ?>
                        <div class="card-body border-top text-secondary" data-upload-no-right><?= $udT('no_right') ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
