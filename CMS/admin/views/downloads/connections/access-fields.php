<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – GitHub: Rollen und Pakete zu „Bestimmte Rollen“ und „Mitglieder“ (4.5.3).
 *
 * @var array{access_roles: list<string>, access_plans: list<int>} $dsAccess
 * @var array<string, mixed> $dlData
 * @var callable $dlE
 * @var callable $dlT
 */
?>
<div class="col-12">
    <details<?= $dsAccess['access_roles'] !== [] || $dsAccess['access_plans'] !== [] ? ' open' : '' ?>>
        <summary><?= $dlT('downloads.connections.access_more') ?></summary>
        <div class="row g-3 pt-2">
            <fieldset class="col-md-6">
                <legend class="form-label"><?= $dlT('downloads.admin.access_roles') ?></legend>
                <?php foreach ((array) ($dlData['roles'] ?? []) as $dsRole => $dsRoleName): ?>
                    <label class="form-check"><input class="form-check-input" type="checkbox" name="access_roles[]" value="<?= $dlE($dsRole) ?>"<?= in_array((string) $dsRole, $dsAccess['access_roles'], true) ? ' checked' : '' ?>><span class="form-check-label"><?= $dlE($dsRoleName) ?></span></label>
                <?php endforeach; ?>
                <div class="form-hint"><?= $dlT('downloads.admin.access_roles_hint') ?></div>
            </fieldset>
            <fieldset class="col-md-6">
                <legend class="form-label"><?= $dlT('downloads.admin.access_plans') ?></legend>
                <?php if ((array) ($dlData['plans'] ?? []) === []): ?><p class="text-secondary small"><?= $dlT('downloads.admin.access_no_plans') ?></p><?php endif; ?>
                <?php foreach ((array) ($dlData['plans'] ?? []) as $dsPlan => $dsPlanName): ?>
                    <label class="form-check"><input class="form-check-input" type="checkbox" name="access_plans[]" value="<?= (int) $dsPlan ?>"<?= in_array((int) $dsPlan, array_map('intval', $dsAccess['access_plans']), true) ? ' checked' : '' ?>><span class="form-check-label"><?= $dlE($dsPlanName) ?></span></label>
                <?php endforeach; ?>
                <div class="form-hint"><?= $dlT('downloads.admin.access_plans_hint') ?></div>
            </fieldset>
        </div>
    </details>
</div>
