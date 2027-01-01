<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Newsletter – Kampagne: Layout der Mail (abweichend von den Einstellungen) und Größe der fertigen Mail. Eingebunden von index.php
 * unter der Kampagne.
 *
 * @var array<string, mixed> $nlData
 * @var callable $nlE
 * @var callable $nlT
 * @var string $nlCsrf
 */

$nlLayoutCampaign = (array) ($nlData['campaign'] ?? []);
$nlLook = NewsletterModule::campaignLayoutData($nlLayoutCampaign);
?>
<div class="card mt-4" id="nlCampaignLayout">
    <div class="card-header"><h2 class="card-title"><?= $nlT('newsletter.admin.campaign_layout_title') ?></h2></div>
    <div class="card-body">
        <?php if ($nlLook['editable']): ?>
            <form method="post" action="<?= $nlE(NewsletterModule::url(['section' => 'campaign', 'id' => (int) $nlLayoutCampaign['id']])) ?>">
                <?= $nlCsrf ?><input type="hidden" name="id" value="<?= (int) $nlLayoutCampaign['id'] ?>"><input type="hidden" name="action" value="save_campaign_layout">
                <label class="form-label" for="nlCampaignLayoutSelect"><?= $nlT('newsletter.admin.campaign_layout') ?></label>
                <div class="d-flex flex-wrap gap-2">
                    <select class="form-select w-auto" id="nlCampaignLayoutSelect" name="layout">
                        <option value=""><?= $nlT('newsletter.admin.campaign_layout_default', (string) $nlLook['layouts'][$nlLook['default']]['label']) ?></option>
                        <?php foreach ($nlLook['layouts'] as $nlKey => $nlLayout): ?><option value="<?= $nlE($nlKey) ?>"<?= $nlKey === $nlLook['own'] ? ' selected' : '' ?>><?= $nlE($nlLayout['label']) ?></option><?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn"><?= $nlT('newsletter.admin.campaign_layout_save') ?></button>
                </div>
            </form>
        <?php else: ?>
            <p class="mb-0"><?= $nlT('newsletter.admin.campaign_layout_locked', (string) $nlLook['layouts'][$nlLook['key']]['label']) ?></p>
        <?php endif; ?>
        <?php if ($nlLook['large']): ?>
            <div class="alert alert-warning mt-3 mb-0" role="alert"><?= $nlT('newsletter.admin.campaign_size_large', (string) $nlLook['size']) ?></div>
        <?php else: ?>
            <p class="form-hint mt-3 mb-0"><?= $nlT('newsletter.admin.campaign_size', (string) $nlLook['size']) ?></p>
        <?php endif; ?>
    </div>
</div>
