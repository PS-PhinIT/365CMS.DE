<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – GitHub: Bericht eines Abgleichs (4.5.3), nach Art gruppiert.
 *
 * @var array<string, mixed> $dlData
 * @var array<string, mixed> $dsSource
 * @var int $dsId
 * @var callable $dlE
 * @var callable $dlT
 * @var callable $dlDate
 * @var callable $dsUrl
 * @var callable $dsDownload
 * @var callable $dsFields
 * @var callable $dsPath
 */

$dsRun = $dlData['run'];
$dsGroups = $dlData['groups'];
/** Was eine Antwort braucht, steht oben. */
$dsOrder = ['error', 'open', 'new', 'exists', 'missing', 'archived', 'back', 'release_waiting', 'created', 'updated', 'restored', 'moved', 'kept', 'release_new', 'release_withdrawn', 'release_skipped', 'releases_short', 'lfs', 'trashed', 'repository', 'branch', 'seen'];
$dsLinks = ['open' => 'open', 'new' => 'new', 'exists' => 'new', 'missing' => 'missing', 'archived' => 'archived', 'back' => 'archived', 'seen' => 'seen'];
?>
<div class="card">
    <div class="card-header"><h2 class="card-title"><?= $dlT('downloads.connections.run_title', $dlDate($dsRun['started_at'])) ?></h2></div>
    <div class="card-body">
        <p class="mb-1"><strong><?= $dlT('downloads.connections.result_' . (in_array($dsRun['result'], ['success', 'partial', 'question', ''], true) ? ($dsRun['result'] !== '' ? $dsRun['result'] : 'running') : 'failed')) ?></strong></p>
        <p class="text-secondary mb-0"><?= $dlT($dsRun['mode'] === 'cron' ? 'downloads.connections.mode_cron' : 'downloads.connections.mode_manual') ?> · <?= $dlT('downloads.connections.requests', $dsRun['requests']) ?><?php if ($dsRun['commit_sha'] !== ''): ?> · <?= $dlT('downloads.connections.commit') ?> <code><?= $dlE(substr($dsRun['commit_sha'], 0, 7)) ?></code><?php endif; ?></p>
        <?php if (($dsRun['counts']['waiting'] ?? 0) > 0): ?><p class="mt-2 mb-0"><?= $dlT('downloads.connections.waiting', (int) $dsRun['counts']['waiting']) ?></p><?php endif; ?>
        <?php if ($dsGroups === [] && $dsRun['result'] === 'success'): ?><p class="mt-2 mb-0"><?= $dlT('downloads.connections.run_nothing') ?></p><?php endif; ?>
    </div>
    <?php foreach ($dsOrder as $dsType): ?>
        <?php if (!isset($dsGroups[$dsType])) { continue; } ?>
        <?php $dsTotal = (int) ($dsRun['counts'][$dsType === 'error' ? 'errors' : $dsType] ?? count($dsGroups[$dsType])); ?>
        <section class="card-body border-top" aria-labelledby="dsGroup_<?= $dsType ?>">
            <h3 id="dsGroup_<?= $dsType ?>"><?= $dlT('downloads.connections.type_' . $dsType) ?> <span class="badge bg-secondary-lt"><?= $dsTotal ?></span></h3>
            <ul class="mb-2">
                <?php foreach ($dsGroups[$dsType] as $dsDetail): ?>
                    <li class="text-break">
                        <?php if (in_array($dsType, ['repository', 'branch'], true)): ?>
                            <?= $dlE($dsDetail['from'] ?? '') ?> → <?= $dlE($dsDetail['text'] ?? '') ?>
                        <?php else: ?>
                            <?= isset($dsDetail['from']) ? $dlE($dsDetail['from']) . ' → ' : '' ?><?= $dsPath($dsDetail) ?>
                            <?php if (!empty($dsDetail['download'])): ?> – <?= $dsDownload((int) $dsDetail['download'], $dlData['downloads']) ?><?php endif; ?>
                            <?php if (!empty($dsDetail['fields'])): ?><div class="small text-secondary"><?= $dsFields($dsDetail['fields']) ?></div><?php endif; ?>
                            <?php if (!empty($dsDetail['tag'])): ?><div class="small text-secondary"><?= $dlE($dsDetail['tag']) ?><?= isset($dsDetail['matches']) ? ' · ' . $dlT('downloads.connections.matches', (int) $dsDetail['matches']) : '' ?></div><?php endif; ?>
                            <?php if ($dsType === 'error' && !empty($dsDetail['text'])): ?><div class="small"><?= $dlE($dsDetail['text']) ?></div><?php endif; ?>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($dsTotal > count($dsGroups[$dsType])): ?><p class="small text-secondary"><?= $dlT('downloads.connections.more_details', $dsTotal - count($dsGroups[$dsType])) ?></p><?php endif; ?>
            <?php if (isset($dsLinks[$dsType])): ?><a href="<?= $dsUrl(['source' => $dsId, 'state' => $dsLinks[$dsType]]) ?>#dsItems"><?= $dlT('downloads.connections.to_list_' . $dsLinks[$dsType]) ?></a><?php endif; ?>
        </section>
    <?php endforeach; ?>
</div>
