<?php
declare(strict_types=1);

/**
 * Admin Partial: Befehlspalette (4.5.0, V50-11), gefüllt und bedient von admin-shell/command-palette.js.
 *
 * Steht außerhalb von .page, damit der Dialog auch bei geöffneter mobiler Navigation (inert) bedienbar bleibt.
 *
 * @package CMSv2\Admin
 */

if (!defined('ABSPATH')) {
    exit;
}

$paletteT = static fn (string $key): string => htmlspecialchars((string) __('command_palette.' . $key), ENT_QUOTES, 'UTF-8');
?>
<dialog class="cms-command" id="cms-command" aria-labelledby="cms-command-title" data-cms-command-palette
        data-user="<?= (int) (\CMS\Auth::getCurrentUser()->id ?? 0) ?>"
        data-label-recent="<?= $paletteT('group.recent') ?>"
        data-label-actions="<?= $paletteT('group.actions') ?>"
        data-label-pages="<?= $paletteT('group.pages') ?>"
        data-label-content="<?= $paletteT('group.content') ?>"
        data-label-one="<?= $paletteT('result_one') ?>"
        data-label-many="<?= $paletteT('result_many') ?>"
        data-label-empty="<?= $paletteT('empty') ?>"
        data-label-error="<?= $paletteT('error_content') ?>">
    <h2 class="visually-hidden" id="cms-command-title"><?= $paletteT('title') ?></h2>
    <div class="cms-command__head">
        <i class="ti ti-search cms-command__icon" aria-hidden="true"></i>
        <input type="text" class="cms-command__input" id="cms-command-input" role="combobox" maxlength="<?= \CMS\Services\AdminMenu\CommandSearchService::MAX_LENGTH ?>"
               aria-label="<?= $paletteT('placeholder') ?>" placeholder="<?= $paletteT('placeholder') ?>"
               aria-autocomplete="list" aria-expanded="false" aria-controls="cms-command-list" aria-describedby="cms-command-keys"
               autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="go">
        <button type="button" class="cms-command__close" data-cms-command-close aria-label="<?= $paletteT('close') ?>">
            <i class="ti ti-x" aria-hidden="true"></i>
        </button>
    </div>
    <div class="cms-command__list" id="cms-command-list" role="listbox" aria-label="<?= $paletteT('results_label') ?>" hidden></div>
    <div class="cms-command__foot">
        <p class="cms-command__status" role="status" data-cms-command-status></p>
        <p class="cms-command__keys" id="cms-command-keys"><?= $paletteT('keys') ?></p>
    </div>
</dialog>
