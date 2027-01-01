<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Newsletter – Einstellungen, Reiter „Aussehen“: Layout mit verkleinerter Anmeldeseite und Beispielmail, Akzentfarbe.
 * Auswahl über Radiofelder, ohne JavaScript bedienbar. Die Vorschauen sind echte Seiten in `iframe`, ohne Skripte.
 *
 * @var array<string, mixed> $nlData
 * @var callable $nlE
 * @var callable $nlT
 * @var callable $nlV
 */

$nlA = (array) ($nlData['appearance'] ?? []);
$nlColor = static fn (string $hex): string => '<svg class="admin-newsletter-swatch" width="18" height="18" viewBox="0 0 18 18" aria-hidden="true"><rect x=".5" y=".5" width="17" height="17" rx="3" fill="' . $nlE($hex) . '" stroke="currentColor" stroke-opacity=".3"/></svg>';
?>
<div class="row g-4">
    <div class="col-12"><div class="card">
        <div class="card-header"><h2 class="card-title" id="nlLayoutTitle"><?= $nlT('newsletter.admin.set_group_layout') ?></h2></div>
        <div class="card-body">
            <p class="text-secondary" id="nlLayoutHint"><?= $nlT('newsletter.admin.set_layout_hint') ?></p>
            <?php if (!empty($nlA['overrides'])): ?>
                <div class="alert alert-info"><?= $nlT('newsletter.admin.set_layout_override', implode(', ', array_map(static fn (string $v): string => 'newsletter/' . $v . '.php', (array) $nlA['overrides']))) ?></div>
            <?php endif; ?>
            <div class="admin-newsletter-layouts" role="radiogroup" aria-labelledby="nlLayoutTitle" aria-describedby="nlLayoutHint">
                <?php foreach ((array) ($nlA['layouts'] ?? []) as $nlKey => $nlLayout): ?>
                    <div class="admin-newsletter-layout">
                        <input class="form-check-input" type="radio" name="layout" id="nlLayout_<?= $nlE($nlKey) ?>" value="<?= $nlE($nlKey) ?>"<?= $nlKey === ($nlA['current'] ?? '') ? ' checked' : '' ?><?= $nlLayout['description'] !== '' ? ' aria-describedby="nlLayoutText_' . $nlE($nlKey) . '"' : '' ?>>
                        <label for="nlLayout_<?= $nlE($nlKey) ?>">
                            <span class="admin-newsletter-layout__previews" aria-hidden="true">
                                <span class="admin-newsletter-layout__frame"><iframe src="/newsletter?layout=<?= $nlE($nlKey) ?>&amp;frame=1" sandbox="" loading="lazy" tabindex="-1" title=""></iframe></span>
                                <span class="admin-newsletter-layout__frame admin-newsletter-layout__frame--mail"><iframe src="<?= $nlE(NewsletterModule::url(['sample' => $nlKey])) ?>" sandbox="" loading="lazy" tabindex="-1" title=""></iframe></span>
                            </span>
                            <span class="admin-newsletter-layout__name"><?= $nlE($nlLayout['label']) ?></span>
                        </label>
                        <?php if ($nlLayout['description'] !== ''): ?><p class="text-secondary" id="nlLayoutText_<?= $nlE($nlKey) ?>"><?= $nlE($nlLayout['description']) ?></p><?php endif; ?>
                        <p class="admin-newsletter-layout__links">
                            <a href="/newsletter?layout=<?= $nlE($nlKey) ?>" target="_blank" rel="noopener"><?= $nlT('newsletter.admin.set_layout_page') ?><span class="visually-hidden">: <?= $nlE($nlLayout['label']) ?> <?= $nlT('newsletter.admin.set_layout_new_tab') ?></span></a>
                            <a href="<?= $nlE(NewsletterModule::url(['sample' => $nlKey])) ?>" target="_blank" rel="noopener"><?= $nlT('newsletter.admin.set_layout_mail') ?><span class="visually-hidden">: <?= $nlE($nlLayout['label']) ?> <?= $nlT('newsletter.admin.set_layout_new_tab') ?></span></a>
                        </p>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div></div>
    <div class="col-12"><div class="card">
        <div class="card-header"><h2 class="card-title"><?= $nlT('newsletter.admin.set_group_accent') ?></h2></div>
        <div class="card-body row g-3">
            <div class="col-md-5 col-xl-4">
                <label class="form-label" for="nlSet_accent_color"><?= $nlT('newsletter.admin.set_accent') ?></label>
                <input type="text" class="form-control" id="nlSet_accent_color" name="accent_color" value="<?= $nlE($nlV('accent_color')) ?>" maxlength="7" pattern="#?([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})" spellcheck="false" autocomplete="off" aria-describedby="nlAccentHint">
                <div class="form-hint" id="nlAccentHint"><?= $nlT('newsletter.admin.set_accent_hint') ?></div>
            </div>
            <div class="col-md-7 col-xl-8">
                <p class="mb-1"><strong><?= $nlT('newsletter.admin.set_accent_now') ?></strong> <?= $nlColor((string) $nlA['accent']) ?> <?= $nlT(!empty($nlA['own']) ? 'newsletter.admin.set_accent_own' : 'newsletter.admin.set_accent_theme', (string) $nlA['accent']) ?></p>
                <?php if ($nlA['link'] !== $nlA['accent'] || $nlA['fill'] !== $nlA['accent']): ?>
                    <p class="text-secondary mb-0"><?= $nlColor((string) $nlA['link']) ?> <?= $nlColor((string) $nlA['fill']) ?> <?= $nlT('newsletter.admin.set_accent_adjusted', (string) $nlA['link'], (string) $nlA['fill']) ?></p>
                <?php else: ?>
                    <p class="text-secondary mb-0"><?= $nlT('newsletter.admin.set_accent_ok') ?></p>
                <?php endif; ?>
            </div>
        </div>
    </div></div>
</div>
