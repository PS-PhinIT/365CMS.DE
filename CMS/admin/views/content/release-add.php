<?php
declare(strict_types=1);

/**
 * Inhalte aus einem Editor oder einer Liste in ein Release-Paket aufnehmen (4.5.1).
 *
 * @var array<string, mixed> $data add (Inhalte wie in der Adresse), contents, drafts (Nummer => Name offener Pakete)
 */

use CMS\Services\Content\Releases\ReleaseService;

if (!defined('ABSPATH')) {
    exit;
}

$rlE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$rlT = static fn (string $name, string|int ...$args): string => $rlE(ReleaseService::text($name, ...$args));
$rlUsable = array_filter($data['contents'], static fn (array $content): bool => $content['error'] === '');
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <div class="page-pretitle"><a href="<?= $rlE(ReleaseService::ROUTE) ?>"><?= $rlT('title') ?></a></div>
        <h1 class="page-title mb-1"><?= $rlT('add_title') ?></h1>
    </div>
</div>

<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>

        <div class="card mb-4">
            <div class="card-header"><h2 class="card-title"><?= $rlT('add_contents', count($data['contents'])) ?></h2></div>
            <?php if ($data['contents'] === []): ?>
                <div class="card-body"><p class="text-secondary mb-0"><?= $rlT('nothing_selected') ?></p></div>
            <?php else: ?>
                <ul class="list-group list-group-flush">
                    <?php foreach ($data['contents'] as $rlContent): ?>
                        <li class="list-group-item"><?= $rlE($rlContent['title']) ?> <span class="text-secondary small"><?= $rlE($rlContent['label']) ?></span>
                            <?php if ($rlContent['error'] !== ''): ?><div class="text-danger small"><?= $rlE($rlContent['error']) ?></div><?php endif; ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <?php if ($rlUsable !== []): ?>
            <form method="post" action="<?= $rlE(ReleaseService::ROUTE) ?>" class="card" data-release-add-form>
                <div class="card-body">
                    <input type="hidden" name="csrf_token" value="<?= $rlE($csrfToken) ?>">
                    <input type="hidden" name="action" value="add">
                    <input type="hidden" name="add" value="<?= $rlE($data['add']) ?>">
                    <fieldset class="mb-3">
                        <legend class="form-label"><?= $rlT('add_action') ?></legend>
                        <label class="form-check"><input class="form-check-input" type="radio" name="content_action" value="publish" checked><span class="form-check-label"><?= $rlT('action_publish') ?></span><span class="form-check-description"><?= $rlT('action_publish_hint') ?></span></label>
                        <label class="form-check"><input class="form-check-input" type="radio" name="content_action" value="unpublish"><span class="form-check-label"><?= $rlT('action_unpublish') ?></span><span class="form-check-description"><?= $rlT('action_unpublish_hint') ?></span></label>
                    </fieldset>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="releaseId"><?= $rlT('add_release') ?></label>
                            <select class="form-select" id="releaseId" name="release_id">
                                <?php foreach ($data['drafts'] as $rlId => $rlName): ?><option value="<?= (int) $rlId ?>"><?= $rlE($rlName) ?></option><?php endforeach; ?>
                                <option value="0"><?= $rlT('add_new') ?></option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="releaseNewTitle"><?= $rlT('add_new_title') ?></label>
                            <input type="text" class="form-control" id="releaseNewTitle" name="title" maxlength="<?= ReleaseService::TITLE_MAX ?>" aria-describedby="releaseNewTitleHint">
                            <div class="form-hint" id="releaseNewTitleHint"><?= $rlT('add_new_hint') ?></div>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary mt-3"><?= $rlT('add') ?></button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>
