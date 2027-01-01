<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Newsletter – Vorlagen.
 *
 * @var array<string, mixed> $nlData
 * @var callable $nlE
 * @var callable $nlT
 * @var callable $nlDate
 * @var array<string, string> $nlStatusBadge
 */
?>
<div class="card">
    <div class="card-header"><h2 class="card-title"><?= $nlT('newsletter.admin.tab_templates') ?></h2>
        <div class="card-actions"><a class="btn btn-primary" href="<?= $nlE(NewsletterModule::url(['section' => 'template'])) ?>"><i class="ti ti-plus me-1" aria-hidden="true"></i><?= $nlT('newsletter.admin.new_template') ?></a></div></div>
    <?php if (empty($nlData['templates'])): ?>
        <div class="card-body text-secondary"><?= $nlT('newsletter.admin.templates_empty') ?></div>
    <?php else: ?>
        <?php
        $bulkBar = $nlData['bulk'];
        $bulkUrl = '/admin/newsletter';
        $bulkAction = 'bulk_templates';
        require __DIR__ . '/../partials/bulk-bar.php';
        ?>
        <div class="table-responsive"><table class="table table-vcenter card-table">
            <thead><tr><th class="w-1"><?= $bulkBar->headCheckbox() ?></th><th><?= $nlT('newsletter.admin.field_name') ?></th><th><?= $nlT('newsletter.admin.field_subject') ?></th><th><?= $nlT('newsletter.admin.col_status') ?></th><th><?= $nlT('newsletter.admin.col_date') ?></th></tr></thead>
            <tbody>
            <?php foreach ((array) $nlData['templates'] as $nlRow): ?>
                <tr>
                    <td><?= $bulkBar->checkbox((string) (int) $nlRow['id'], (string) $nlRow['name']) ?></td>
                    <td><a href="<?= $nlE(NewsletterModule::url(['section' => 'template', 'id' => (int) $nlRow['id']])) ?>"><?= $nlE($nlRow['name']) ?></a></td>
                    <td class="text-secondary"><?= $nlE($nlRow['subject']) ?></td>
                    <td><span class="badge <?= $nlRow['status'] === 'active' ? 'bg-green-lt' : 'bg-secondary-lt' ?>"><?= $nlT('newsletter.template_status.' . $nlRow['status']) ?></span></td>
                    <td class="text-secondary text-nowrap"><?= $nlE($nlDate($nlRow['updated_at'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>
