<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – GitHub: Link und Namensmuster eines Projekts (4.5.3), in Vorschau und Einstellungen.
 *
 * @var array<string, mixed> $dsSettings
 * @var callable $dlE
 * @var callable $dlT
 */
?>
<div class="col-md-6">
    <label class="form-label" for="ds_project_link"><?= $dlT('downloads.connections.project_link') ?></label>
    <select class="form-select" id="ds_project_link" name="project_link">
        <?php foreach (['page', 'zip', 'asset'] as $dsOption): ?><option value="<?= $dsOption ?>"<?= $dsSettings['project_link'] === $dsOption ? ' selected' : '' ?>><?= $dlT('downloads.connections.project_' . $dsOption) ?></option><?php endforeach; ?>
    </select>
</div>
<div class="col-md-6">
    <label class="form-label" for="ds_pattern"><?= $dlT('downloads.connections.pattern') ?></label>
    <input type="text" class="form-control" id="ds_pattern" name="pattern" maxlength="120" value="<?= $dlE($dsSettings['pattern']) ?>" aria-describedby="ds_pattern_hint">
    <div class="form-hint" id="ds_pattern_hint"><?= $dlT('downloads.connections.pattern_hint') ?></div>
</div>
<div class="col-12"><label class="form-check"><input class="form-check-input" type="checkbox" name="prereleases" value="1"<?= $dsSettings['prereleases'] ? ' checked' : '' ?>><span class="form-check-label"><?= $dlT('downloads.connections.prereleases') ?></span></label></div>
