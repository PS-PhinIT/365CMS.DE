<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – GitHub: Vorschau der gewählten Einträge vor dem Anlegen (4.5.3).
 *
 * @var array<string, mixed> $dlData
 * @var array<string, mixed> $dsSource
 * @var int $dsId
 * @var callable $dlE
 * @var callable $dlT
 * @var callable $dsUrl
 * @var callable $dsForm
 * @var callable $dsKind
 */

use CMS\Services\Downloads\DownloadSettings;
use CMS\Services\Downloads\Github\EntryPlanner;
use CMS\Services\Downloads\Github\SourceSettings;

$dsPreview = $dlData['preview'];
$dsPage = (int) $dlData['page'];
$dsPagesCount = (int) $dlData['pages'];
$dsProject = $dsSource['kind'] === SourceSettings::PROJECT;
$dsSettings = $dsSource['settings'];
$dsAccess = ['access_roles' => $dsSettings['access_roles'], 'access_plans' => $dsSettings['access_plans']];
foreach ($dsPreview['rows'] as $dsRow) {
    if ($dsRow['access_roles'] !== [] || $dsRow['access_plans'] !== []) {
        $dsAccess = ['access_roles' => $dsRow['access_roles'], 'access_plans' => $dsRow['access_plans']];
        break;
    }
}
$dsRestricted = $dsPreview['access_level'] !== 'public' || array_filter($dsPreview['rows'], static fn (array $row): bool => !in_array($row['access_level'], ['', 'public'], true)) !== [];
?>
<?php if ($dlData['job'] !== null): ?>
    <div class="alert alert-info" role="note"><?= $dlT('downloads.connections.job_open') ?> <a href="<?= $dsUrl(['source' => $dsId, 'step' => 'create', 'job' => (int) $dlData['job']['id']]) ?>"><?= $dlT('downloads.connections.job_show') ?></a></div>
<?php endif; ?>
<?php if ($dsPreview['total'] === 0): ?>
    <div class="alert alert-info" role="note"><?= $dlT('downloads.source.error.nothing_selected') ?> <a href="<?= $dsUrl(['source' => $dsId, 'step' => $dsProject ? null : 'select']) ?>"><?= $dlT('downloads.connections.step_select') ?></a></div>
<?php return; endif; ?>
<?= $dsForm('source_preview', ' class="card"', ['current' => $dsPage]) ?>
    <?php // Die Eingabetaste nimmt den ersten Knopf des Formulars. Das soll keiner sein, der etwas entfernt. ?>
    <button type="submit" class="visually-hidden" name="refresh" value="1" tabindex="-1" aria-hidden="true"><?= $dlT('downloads.connections.refresh') ?></button>
    <div class="card-header"><h2 class="card-title"><?= $dlT('downloads.connections.step_preview') ?></h2><span class="badge bg-secondary-lt ms-2"><?= $dlT('downloads.connections.entries', $dsPreview['total']) ?></span></div>
    <div class="card-body border-bottom">
        <p><?= $dsPreview['license'] !== '' ? $dlT('downloads.connections.license', $dsPreview['license']) : '<strong>' . $dlT('downloads.connections.license_none') . '</strong>' . ($dsProject ? '' : ' ' . $dlT('downloads.connections.license_none_hint')) ?></p>
        <p class="text-secondary mb-0"><?= $dlT('downloads.connections.license_note') ?></p>
        <div class="alert alert-<?= $dsRestricted ? 'warning' : 'info' ?> mt-3 mb-0" role="note"><?= $dlT('downloads.connections.access_note') ?></div>
    </div>
    <?php if ($dsProject): ?>
        <fieldset class="card-body border-bottom">
            <legend class="h3"><?= $dlT('downloads.connections.target') ?></legend>
            <?php foreach (['repository', 'release'] as $dsOption): ?>
                <label class="form-check"><input class="form-check-input" type="radio" name="target" value="<?= $dsOption ?>"<?= $dsSettings['target'] === $dsOption ? ' checked' : '' ?>><span class="form-check-label"><?= $dlT('downloads.connections.target_' . $dsOption) ?></span></label>
            <?php endforeach; ?>
            <?php if ($dsPreview['release'] !== null): ?>
                <p class="mt-2 mb-1"><?= $dlT('downloads.connections.release_found', $dsPreview['release']['tag']) ?></p>
                <?php if ($dsPreview['release']['assets'] !== []): ?><ul class="mb-2"><?php foreach ($dsPreview['release']['assets'] as $dsAsset): ?><li class="text-break"><?= $dlE($dsAsset) ?></li><?php endforeach; ?></ul><?php endif; ?>
            <?php endif; ?>
            <div class="row g-3 mt-0">
                <?php require __DIR__ . '/project-fields.php'; ?>
                <div class="col-12"><button type="submit" class="btn" name="refresh" value="1"><?= $dlT('downloads.connections.refresh') ?></button></div>
            </div>
        </fieldset>
    <?php endif; ?>
    <?php if ($dsPreview['problem'] !== ''): ?>
        <div class="card-body border-bottom"><div class="alert alert-danger mb-0" role="alert"><?= $dlT('downloads.source.error.' . $dsPreview['problem']) ?></div></div>
    <?php endif; ?>
    <ol class="list-group list-group-flush cms-dl-rows">
        <?php foreach ($dsPreview['rows'] as $dsIndex => $dsRow): ?>
            <?php $dsName = 'rows[' . $dsIndex . ']'; $dsFieldId = 'dsRow' . $dsIndex; ?>
            <li class="list-group-item">
                <fieldset>
                    <legend class="h4 text-break"><?= $dsKind($dsRow['kind']) ?><?= $dlE($dsRow['path'] !== '' ? $dsRow['path'] : $dsSource['name']) ?></legend>
                    <input type="hidden" name="<?= $dsName ?>[path]" value="<?= $dlE($dsRow['path']) ?>">
                    <?php if ($dsRow['problem'] !== '' && $dsPreview['problem'] === ''): ?><p class="text-danger"><?= $dlT('downloads.source.error.' . (['too_long' => 'link_too_long', 'domain' => 'link_domain', 'missing' => 'target_missing'][$dsRow['problem']] ?? 'internal')) ?></p><?php endif; ?>
                    <div class="row g-2">
                        <div class="col-md-5"><label class="form-label" for="<?= $dsFieldId ?>Title"><?= $dlT('downloads.admin.field_title') ?></label><input type="text" class="form-control" id="<?= $dsFieldId ?>Title" name="<?= $dsName ?>[title]" maxlength="255" value="<?= $dlE($dsRow['title']) ?>"></div>
                        <div class="col-md-4"><label class="form-label" for="<?= $dsFieldId ?>Slug"><?= $dlT('downloads.admin.field_slug') ?></label><input type="text" class="form-control" id="<?= $dsFieldId ?>Slug" name="<?= $dsName ?>[slug]" maxlength="190" placeholder="<?= $dlT('downloads.connections.slug_auto') ?>" value="<?= $dlE($dsRow['slug']) ?>"></div>
                        <div class="col-md-3"><label class="form-label" for="<?= $dsFieldId ?>Access"><?= $dlT('downloads.admin.col_access') ?></label><select class="form-select" id="<?= $dsFieldId ?>Access" name="<?= $dsName ?>[access_level]">
                            <option value=""<?= $dsRow['access_level'] === '' ? ' selected' : '' ?>><?= $dlT('downloads.connections.access_default_is', (string) __('downloads.access.' . $dsPreview['access_level'])) ?></option>
                            <?php foreach (DownloadSettings::ACCESS_LEVELS as $dsLevel): ?><option value="<?= $dlE($dsLevel) ?>"<?= $dsRow['access_level'] === $dsLevel ? ' selected' : '' ?>><?= $dlT('downloads.access.' . $dsLevel) ?></option><?php endforeach; ?>
                        </select></div>
                        <div class="col-12 small text-secondary text-break"><?= $dlT('downloads.connections.version_is', $dsRow['version'] !== '' ? $dsRow['version'] : '–') ?><?php if ($dsRow['url'] !== ''): ?> · <a href="<?= $dlE($dsRow['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $dlE($dsRow['url']) ?></a><?php endif; ?></div>
                        <?php if ($dsRow['existing'] !== null): ?>
                            <div class="col-12">
                                <p class="mb-1"><?= $dlT('downloads.connections.exists') ?> <a href="<?= $dlE(DownloadsModule::url(['action' => 'edit', 'id' => $dsRow['existing']['download_id']])) ?>"><?= $dlE($dsRow['existing']['title'] !== '' ? $dsRow['existing']['title'] : '#' . $dsRow['existing']['download_id']) ?></a></p>
                                <?php if ($dsRow['existing']['taken']): ?><p class="small text-secondary mb-1"><?= $dlT('downloads.connections.exists_taken') ?></p><?php endif; ?>
                                <?php foreach (($dsRow['existing']['taken'] ? [] : [EntryPlanner::CONNECT => 'downloads.connections.action_connect']) + [EntryPlanner::SKIP => 'downloads.connections.action_skip'] + ($dsRow['existing']['force'] ? [EntryPlanner::FORCE => 'downloads.connections.action_force'] : []) as $dsAction => $dsLabel): ?>
                                    <label class="form-check form-check-inline"><input class="form-check-input" type="radio" name="<?= $dsName ?>[action]" value="<?= $dsAction ?>"<?= $dsRow['action'] === $dsAction ? ' checked' : '' ?>><span class="form-check-label"><?= $dlT($dsLabel) ?></span></label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!$dsProject): ?><div class="col-12"><button type="submit" class="btn btn-sm" name="drop" value="<?= $dlE($dsRow['path']) ?>"><?= $dlT('downloads.connections.drop') ?><span class="visually-hidden">: <?= $dlE($dsRow['path']) ?></span></button></div><?php endif; ?>
                    </div>
                </fieldset>
            </li>
        <?php endforeach; ?>
    </ol>
    <?php if ($dsPagesCount > 1): ?>
        <div class="card-body border-top d-flex align-items-center gap-2">
            <?php if ($dsPage > 1): ?><button type="submit" class="btn btn-sm" name="page" value="<?= $dsPage - 1 ?>"><?= $dlT('downloads.connections.page_previous') ?></button><?php endif; ?>
            <span class="text-secondary small"><?= $dlT('downloads.connections.page_of', $dsPage, $dsPagesCount) ?></span>
            <?php if ($dsPage < $dsPagesCount): ?><button type="submit" class="btn btn-sm" name="page" value="<?= $dsPage + 1 ?>"><?= $dlT('downloads.connections.page_next') ?></button><?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="card-body border-top"><div class="row g-3"><?php require __DIR__ . '/access-fields.php'; ?></div></div>
    <div class="card-footer">
        <fieldset class="mb-3">
            <legend class="form-label"><?= $dlT('downloads.connections.create_as') ?></legend>
            <?php foreach (['draft', 'published'] as $dsOption): ?>
                <label class="form-check form-check-inline"><input class="form-check-input" type="radio" name="status" value="<?= $dsOption ?>"<?= $dsPreview['status'] === $dsOption ? ' checked' : '' ?>><span class="form-check-label"><?= $dlT('downloads.status.' . $dsOption) ?></span></label>
            <?php endforeach; ?>
        </fieldset>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn" href="<?= $dsUrl(['source' => $dsId, 'step' => $dsProject ? null : 'select']) ?>"><?= $dlT('downloads.connections.back') ?></a>
            <button type="submit" class="btn btn-primary ms-auto" name="create" value="1"<?= $dsPreview['problem'] !== '' ? ' disabled' : '' ?>><?= $dlT('downloads.connections.create') ?></button>
        </div>
    </div>
</form>
