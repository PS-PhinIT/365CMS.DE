<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – GitHub: ein Ziel „Mit vorhandenem Eintrag verbinden“ (4.5.3).
 *
 * @var array<string, mixed> $dlData
 * @var array<string, mixed> $dsSource
 * @var int $dsId
 * @var callable $dlE
 * @var callable $dlT
 * @var callable $dsForm
 * @var callable $dsKind
 * @var callable $dsPath
 */

$dsTarget = $dlData['target'];
$dsFound = $dlData['found'];
?>
<div class="card">
    <div class="card-header"><h2 class="card-title"><?= $dlT('downloads.connections.action_connect') ?></h2></div>
    <div class="card-body">
        <p class="text-break"><?= $dlT('downloads.connections.target_on_github') ?> <?= $dsKind($dsTarget['kind']) ?><strong><?= $dsPath($dsTarget) ?></strong></p>
        <p class="text-secondary"><?= $dlT('downloads.connections.link_hint') ?></p>
        <form method="get" action="/admin/downloads" class="mb-3">
            <input type="hidden" name="tab" value="connections"><input type="hidden" name="source" value="<?= $dsId ?>"><input type="hidden" name="step" value="link"><input type="hidden" name="item" value="<?= (int) $dsTarget['item'] ?>">
            <label class="form-label" for="dsLinkSearch"><?= $dlT('downloads.connections.link_search') ?></label>
            <div class="input-group"><input type="search" class="form-control" id="dsLinkSearch" name="q" maxlength="100" required value="<?= $dlE($dlData['q']) ?>"><button type="submit" class="btn"><?= $dlT('downloads.connections.search_submit') ?></button></div>
        </form>
        <?php if ($dlData['q'] !== '' && $dsFound === []): ?>
            <p class="mb-0" role="status"><?= $dlT('downloads.connections.link_none') ?></p>
        <?php elseif ($dsFound !== []): ?>
            <?= $dsForm('source_link', '', ['item' => $dsTarget['item'], 'q' => $dlData['q']]) ?>
                <fieldset class="mb-3">
                    <legend class="form-label"><?= $dlT('downloads.connections.link_found') ?></legend>
                    <?php foreach ($dsFound as $dsItem): ?>
                        <label class="form-check"><input class="form-check-input" type="radio" name="download" value="<?= $dsItem['id'] ?>" required<?= count($dsFound) === 1 ? ' checked' : '' ?>><span class="form-check-label"><?= $dlE($dsItem['title']) ?> <span class="text-secondary small">(<?= $dlT('downloads.status.' . $dsItem['status']) ?>)</span></span></label>
                    <?php endforeach; ?>
                </fieldset>
                <button type="submit" class="btn btn-primary"><?= $dlT('downloads.connections.action_connect') ?></button>
            </form>
        <?php endif; ?>
    </div>
</div>
