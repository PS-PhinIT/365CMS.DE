<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – GitHub: Anlegen in Etappen (4.5.3). „Weiter“ geht ohne JavaScript; mit JavaScript läuft es über admin-batch-runner.js von selbst.
 *
 * @var array<string, mixed> $dlData
 * @var int $dsId
 * @var callable $dlE
 * @var callable $dlT
 * @var callable $dsUrl
 * @var callable $dsForm
 * @var callable $dsDownload
 */

$dsJob = $dlData['job'];
$dsActive = in_array($dsJob['status'], ['pending', 'running'], true);
$dsText = static fn (string $key): string => (string) __('downloads.connections.runner_' . $key);
$dsRunner = [
    'endpoint' => '/admin/downloads?source_job=1',
    'token' => \CMS\Security::instance()->generateToken(DownloadSourcesModule::JOB_TOKEN),
    'job' => $dsJob,
    'source' => $dsId,
    'labels' => ['progress' => $dsText('progress'), 'pause' => $dsText('pause'), 'resume' => $dsText('resume'), 'cancel' => $dsText('cancel'), 'errors' => $dsText('errors'), 'pending' => $dsText('running'), 'running' => $dsText('running'),
        'busy' => $dsText('busy'), 'paused' => $dsText('paused'), 'done' => $dsText('done'), 'failed' => $dsText('failed'), 'cancelled' => $dsText('cancelled'), 'networkError' => $dsText('network'),
        'cancelTitle' => $dsText('cancel_title'), 'cancelMessage' => $dsText('cancel_message')],
];
?>
<div class="card mb-4">
    <div class="card-header"><h2 class="card-title"><?= $dlT('downloads.connections.step_create') ?></h2></div>
    <div class="card-body">
        <div data-dl-job-text>
            <p class="mb-2"><?= $dlT('downloads.connections.job_progress', $dsJob['processed'], $dsJob['total']) ?><?= $dsJob['failed'] > 0 ? ' ' . $dlT('downloads.connections.job_failed', $dsJob['failed']) : '' ?></p>
            <progress class="w-100 mb-3" max="<?= max(1, $dsJob['total']) ?>" value="<?= $dsJob['processed'] ?>"><?= $dsJob['percent'] ?> %</progress>
            <?php if ($dsActive): ?>
                <p class="text-secondary"><?= $dlT('downloads.connections.job_hint') ?></p>
                <div class="d-flex flex-wrap gap-2">
                    <?= $dsForm('source_step', '', ['job' => $dsJob['id']]) ?><button type="submit" class="btn btn-primary"><?= $dlT('downloads.connections.job_continue') ?></button></form>
                    <?= $dsForm('source_cancel', '', ['job' => $dsJob['id']]) ?><button type="submit" class="btn btn-outline-danger"><?= $dlT('downloads.connections.job_cancel') ?></button></form>
                </div>
            <?php elseif ($dsJob['status'] !== 'done'): ?>
                <p><?= $dlT('downloads.connections.runner_' . ($dsJob['status'] === 'cancelled' ? 'cancelled' : 'failed')) ?></p>
            <?php endif; ?>
        </div>
        <?php if ($dsActive): ?><div data-dl-job="<?= $dlE(json_encode($dsRunner, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>" hidden></div><?php endif; ?>
        <?php if ($dsJob['errors'] !== []): ?>
            <h3 class="mt-3"><?= $dlT('downloads.connections.job_errors') ?></h3>
            <ul><?php foreach ($dsJob['errors'] as $dsError): ?><li class="text-break"><?= $dlE($dsError) ?></li><?php endforeach; ?></ul>
        <?php endif; ?>
    </div>
    <?php foreach (['created' => 'downloads.connections.job_created', 'connected' => 'downloads.connections.job_connected'] as $dsList => $dsTitle): ?>
        <?php if ($dlData[$dsList] !== []): ?>
            <div class="card-body border-top">
                <h3><?= $dlT($dsTitle) ?></h3>
                <ul class="mb-0"><?php foreach (array_keys($dlData[$dsList]) as $dsDownloadId): ?><li><?= $dsDownload($dsDownloadId, $dlData[$dsList]) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($dlData['skipped'] > 0): ?><div class="card-body border-top"><?= $dlT('downloads.connections.job_skipped', $dlData['skipped']) ?></div><?php endif; ?>
    <div class="card-footer"><a class="btn<?= $dsActive ? '' : ' btn-primary' ?>" href="<?= $dsUrl(['source' => $dsId]) ?>"><?= $dlT('downloads.connections.to_connection') ?></a></div>
</div>
