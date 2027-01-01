<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Newsletter – Auswahl „Kampagne aus Beiträgen“ (Kampagnenliste, neue Kampagne). Zeigt nur Vorlagen, für die es Daten gibt.
 *
 * @var array<string, mixed> $nlData
 * @var callable $nlE
 * @var callable $nlT
 */
?>
<details class="card mb-3 admin-newsletter-picker"<?= !empty($nlData['is_new']) || empty($nlData['campaigns']) ? ' open' : '' ?>>
    <summary class="card-header"><h2 class="card-title"><?= $nlT('newsletter.digest.title') ?></h2><i class="ti ti-chevron-down ms-auto" aria-hidden="true"></i></summary>
    <div class="card-body">
        <p class="text-secondary"><?= $nlT('newsletter.digest.picker_intro') ?></p>
        <ul class="list-unstyled row g-2 mb-0">
            <?php foreach ((array) ($nlData['digest_templates'] ?? []) as $nlTemplate): ?>
                <li class="col-sm-6 col-xl-4"><a class="card card-sm card-link h-100" href="<?= $nlE(NewsletterModule::url(['section' => 'digest', 'template' => $nlTemplate])) ?>">
                    <span class="card-body d-flex gap-2"><i class="ti ti-<?= $nlE(NewsletterDigestForm::ICONS[$nlTemplate] ?? 'file') ?> mt-1" aria-hidden="true"></i><span><span class="d-block fw-medium"><?= $nlT('newsletter.digest.template_' . $nlTemplate) ?></span><span class="d-block small text-secondary"><?= $nlT('newsletter.digest.about_' . $nlTemplate) ?></span></span></span>
                </a></li>
            <?php endforeach; ?>
        </ul>
    </div>
</details>
