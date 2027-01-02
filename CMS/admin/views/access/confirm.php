<?php
/**
 * Rückfrage, bevor Inhalte für mehr Personen lesbar werden (4.6.1), siehe CMS\Services\Access\AccessImpact::question().
 *
 * @var array{action: string, cancel: string, title: string, submit: string, notes: list<string>, fields: list<array{string, string}>} $data
 * @var string $csrfToken
 */

declare(strict_types=1);

use CMS\Services\Access\AccessText;

if (!defined('ABSPATH')) {
    exit;
}

$acE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<div class="page-header d-print-none">
    <div class="container-xl"><h1 class="page-title"><?= $acE($data['title']) ?></h1></div>
</div>
<div class="page-body">
    <div class="container-xl">
        <form method="post" action="<?= $acE($data['action']) ?>" class="card" id="accessConfirm">
            <input type="hidden" name="csrf_token" value="<?= $acE($csrfToken) ?>">
            <?php foreach ($data['fields'] as [$acName, $acValue]): ?>
                <input type="hidden" name="<?= $acE($acName) ?>" value="<?= $acE($acValue) ?>">
            <?php endforeach; ?>
            <div class="card-body">
                <?php foreach ($data['notes'] as $acIndex => $acNote): ?>
                    <p class="<?= $acIndex === 0 ? 'fw-medium' : '' ?>"><?= $acE($acNote) ?></p>
                <?php endforeach; ?>
                <p class="text-secondary mb-0"><?= $acE(AccessText::get('confirm.pending')) ?></p>
            </div>
            <div class="card-footer d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary"><?= $acE($data['submit']) ?></button>
                <a class="btn btn-outline-secondary" href="<?= $acE($data['cancel']) ?>"><?= $acE(AccessText::get('ui.cancel')) ?></a>
            </div>
        </form>
    </div>
</div>
