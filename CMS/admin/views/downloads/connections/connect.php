<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – GitHub: Kategorie mit einer Adresse verbinden (4.5.3).
 *
 * @var array<string, mixed> $dlData
 * @var callable $dlE
 * @var callable $dlT
 * @var callable $dsForm
 * @var callable $dsUrl
 */

$dsValues = (array) ($dlData['form'] ?? []);
$dsCategories = (array) ($dlData['categories'] ?? []);
$dsChosen = (string) ($dsValues['kind'] ?? 'collection');
$dsRejected = !empty($dlData['rejected']);
?>
<?php if ($dsCategories === []): ?>
    <div class="alert alert-info" role="note"><?= $dlT('downloads.connections.no_category') ?> <a href="/admin/downloads?tab=categories"><?= $dlT('downloads.admin.tab_categories') ?></a></div>
<?php else: ?>
<?= $dsForm('source_connect', ' class="card"') ?>
    <div class="card-header"><h2 class="card-title"><?= $dlT('downloads.connections.connect') ?></h2></div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-8">
                <label class="form-label required" for="dsAddress"><?= $dlT('downloads.connections.address') ?></label>
                <input type="text" inputmode="url" class="form-control" id="dsAddress" name="address" maxlength="2000" required spellcheck="false" autocapitalize="none" placeholder="https://github.com/besitzer/repository" value="<?= $dlE($dsValues['address'] ?? '') ?>" aria-describedby="dsAddressHint">
                <div class="form-hint" id="dsAddressHint"><?= $dlT('downloads.connections.address_hint') ?></div>
            </div>
            <div class="col-md-4">
                <label class="form-label required" for="dsCategory"><?= $dlT('downloads.admin.col_category') ?></label>
                <select class="form-select" id="dsCategory" name="category_id" required>
                    <option value=""><?= $dlT('downloads.connections.choose') ?></option>
                    <?php foreach ($dsCategories as $dsCategoryId => $dsName): ?>
                        <option value="<?= (int) $dsCategoryId ?>"<?= (int) ($dsValues['category_id'] ?? 0) === (int) $dsCategoryId ? ' selected' : '' ?>><?= $dlE($dsName) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <fieldset class="col-12">
                <legend class="form-label"><?= $dlT('downloads.connections.kind') ?></legend>
                <?php foreach (['collection', 'project'] as $dsOption): ?>
                    <label class="form-check"><input class="form-check-input" type="radio" name="kind" value="<?= $dsOption ?>"<?= $dsChosen === $dsOption ? ' checked' : '' ?>><span class="form-check-label"><?= $dlT('downloads.connections.kind_' . $dsOption) ?> <span class="text-secondary small">– <?= $dlT('downloads.connections.kind_' . $dsOption . '_hint') ?></span></span></label>
                <?php endforeach; ?>
            </fieldset>
        </div>
        <details class="mt-4"<?= $dsRejected ? ' open' : '' ?>>
            <summary><h3 class="d-inline h4"><?= $dlT('downloads.connections.more_settings') ?></h3></summary>
            <p class="text-secondary mt-2"><?= $dlT('downloads.connections.more_settings_hint') ?></p>
            <?php $dsKindNow = ''; require __DIR__ . '/settings-fields.php'; ?>
        </details>
        <div class="alert alert-info mt-4 mb-0" role="note"><?= $dlT('downloads.connections.license_note') ?></div>
    </div>
    <div class="card-footer d-flex gap-2">
        <a class="btn" href="<?= $dsUrl() ?>"><?= $dlT('downloads.admin.cancel') ?></a>
        <button type="submit" class="btn btn-primary ms-auto"><?= $dlT('downloads.connections.connect_submit') ?></button>
    </div>
</form>
<?php endif; ?>
