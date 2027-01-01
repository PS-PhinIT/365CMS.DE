<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – GitHub: eine Verbindung mit Rückfrage, offenen Änderungen, Einträgen, Einstellungen und Verlauf (4.5.3).
 *
 * @var array<string, mixed> $dlData
 * @var array<string, mixed> $dsSource
 * @var int $dsId
 * @var string $csrfToken
 * @var callable $dlE
 * @var callable $dlT
 * @var callable $dlDate
 * @var callable $dsUrl
 * @var callable $dsForm
 * @var callable $dsKind
 * @var callable $dsPath
 * @var callable $dsDownload
 * @var callable $dsFields
 * @var callable $dsPages
 */

use CMS\Services\Downloads\Github\GithubAddress;
use CMS\Services\Downloads\Github\GithubException;
use CMS\Services\Downloads\Github\SourceSettings;

$dsProject = $dsSource['kind'] === SourceSettings::PROJECT;
$dsSettings = $dsSource['settings'];
$dsInfo = $dsSource['info'];
$dsLicense = (string) ($dsInfo['license'] ?? '');
$dsState = (string) $dlData['state'];
$dsCounts = $dlData['state_counts'];
$dsPaused = $dsSource['status'] === 'paused';
$dsReason = (string) $dsSource['status_reason'];
?>
<?php if ($dlData['job'] !== null): ?>
    <div class="alert alert-info" role="note"><?= $dlT('downloads.connections.job_open') ?> <a href="<?= $dsUrl(['source' => $dsId, 'step' => 'create', 'job' => $dlData['job']['id']]) ?>"><?= $dlT('downloads.connections.job_show') ?></a></div>
<?php endif; ?>
<div class="card mb-4">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <h2 class="mb-0 text-break"><a href="<?= $dlE($dsProject ? GithubAddress::repositoryUrl($dsSource['name']) : GithubAddress::folderUrl($dsSource['name'], $dsSource['branch'], $dsSource['sub_path'])) ?>" target="_blank" rel="noopener noreferrer"><?= $dlE($dsSource['name'] . ($dsSource['sub_path'] !== '' ? '/' . $dsSource['sub_path'] : '')) ?></a></h2>
            <span class="badge <?= ['active' => 'bg-green-lt', 'question' => 'bg-yellow-lt', 'error' => 'bg-red-lt'][$dsSource['status']] ?? 'bg-secondary-lt' ?>"><?= $dlT('downloads.connections.status_' . $dsSource['status']) ?></span>
        </div>
        <dl class="row mb-3">
            <dt class="col-sm-3"><?= $dlT('downloads.connections.kind') ?></dt><dd class="col-sm-9"><?= $dlT('downloads.connections.kind_' . $dsSource['kind']) ?></dd>
            <dt class="col-sm-3"><?= $dlT('downloads.admin.col_category') ?></dt><dd class="col-sm-9"><?= $dlE($dlData['categories'][$dsSource['category_id']] ?? (string) __('downloads.connections.category_gone')) ?></dd>
            <dt class="col-sm-3"><?= $dlT('downloads.connections.branch') ?></dt><dd class="col-sm-9 text-break"><?= $dlE($dsSource['branch']) ?><?= $dsSource['follow_default'] ? ' <span class="text-secondary">(' . $dlT('downloads.connections.branch_default') . ')</span>' : '' ?></dd>
            <dt class="col-sm-3"><?= $dlT('downloads.field.license') ?></dt><dd class="col-sm-9"><?= $dsLicense !== '' ? $dlE($dsLicense) : '<strong>' . $dlT('downloads.connections.license_none') . '</strong>' ?></dd>
            <dt class="col-sm-3"><?= $dlT('downloads.connections.last_checked') ?></dt><dd class="col-sm-9"><?= $dlE($dlDate($dsSource['last_success_at'])) ?></dd>
            <dt class="col-sm-3"><?= $dlT('downloads.connections.interval') ?></dt><dd class="col-sm-9"><?= $dlT('downloads.connections.interval_' . $dsSource['sync_interval']) ?><?= $dsSource['next_run_at'] !== '' ? ' · ' . $dlT('downloads.connections.next_run', $dlDate($dsSource['next_run_at'])) : '' ?></dd>
        </dl>
        <?php if (!empty($dsInfo['archived'])): ?><p class="text-secondary"><?= $dlT('downloads.connections.archived_repository') ?></p><?php endif; ?>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($dsPaused): ?>
                <?= $dsForm('source_resume') ?><button type="submit" class="btn btn-primary"><?= $dlT('downloads.connections.resume') ?></button></form>
            <?php else: ?>
                <?= $dsForm('source_sync') ?><button type="submit" class="btn btn-primary"><i class="ti ti-refresh me-1" aria-hidden="true"></i><?= $dlT('downloads.connections.sync_now') ?></button></form>
                <?php if (!$dsProject): ?><a class="btn" href="<?= $dsUrl(['source' => $dsId, 'step' => 'select']) ?>"><?= $dlT('downloads.connections.step_select') ?></a><?php endif; ?>
                <?php if ($dlData['selected'] > 0): ?><a class="btn" href="<?= $dsUrl(['source' => $dsId, 'step' => 'preview']) ?>"><?= $dlT('downloads.connections.to_preview_count', $dlData['selected']) ?></a><?php endif; ?>
                <?php if ($dsProject && !$dlData['has_entry']): ?><a class="btn" href="<?= $dsUrl(['source' => $dsId, 'step' => 'link']) ?>"><?= $dlT('downloads.connections.action_connect') ?></a><?php endif; ?>
                <?= $dsForm('source_pause') ?><button type="submit" class="btn"><?= $dlT('downloads.connections.pause') ?></button></form>
            <?php endif; ?>
        </div>
        <?php if ($dsSource['status'] === 'error' && $dsReason !== ''): ?>
            <div class="alert alert-danger mt-3 mb-0" role="note"><?= $dlE((string) __('downloads.github.error.' . $dsReason) !== 'downloads.github.error.' . $dsReason ? (new GithubException($dsReason))->getMessage() : (string) __('downloads.source.error.' . $dsReason)) ?></div>
        <?php elseif ($dsPaused && $dsReason === 'category'): ?>
            <div class="alert alert-warning mt-3 mb-0" role="note"><?= $dlT('downloads.connections.paused_category') ?></div>
        <?php endif; ?>
        <?php if (!$dsProject && $dsSettings['new_entries'] === SourceSettings::NEW_PUBLISH && !$dlData['may_publish']): ?>
            <div class="alert alert-warning mt-3 mb-0" role="note"><?= $dlT('downloads.connections.publisher_gone') ?></div>
        <?php endif; ?>
    </div>
</div>

<?php if ($dsSource['status'] === 'question'): ?>
    <section class="card mb-4 border-warning" aria-labelledby="dsQuestion">
        <div class="card-body">
            <h2 id="dsQuestion"><?= $dlT('downloads.connections.question') ?></h2>
            <?php if ($dsReason === 'missing'): ?>
                <p><?= $dlE(strtr((string) __('downloads.source.question.missing'), ['{count}' => (string) $dsCounts['missing']])) ?></p>
                <div class="d-flex flex-wrap gap-2">
                    <?= $dsForm('source_answer', '', ['answer' => 'archive']) ?><button type="submit" class="btn btn-warning"><?= $dlT('downloads.connections.archive_now') ?></button></form>
                    <?= $dsForm('source_answer', '', ['answer' => 'detach']) ?><button type="submit" class="btn"><?= $dlT('downloads.connections.keep_entries') ?></button></form>
                </div>
                <p class="form-hint mt-2 mb-0"><?= $dlT('downloads.connections.question_missing_hint') ?></p>
            <?php else: ?>
                <?php $dsAnswer = $dsReason === 'branch_missing' ? 'branch' : 'sub_path'; ?>
                <p><?= $dlT('downloads.connections.question_' . $dsAnswer) ?></p>
                <?= $dsForm('source_answer', '', ['answer' => $dsAnswer]) ?>
                    <label class="form-label" for="dsAnswer"><?= $dlT('downloads.connections.' . ($dsAnswer === 'branch' ? 'branch' : 'sub_path')) ?></label>
                    <div class="input-group"><input type="text" class="form-control" id="dsAnswer" name="<?= $dsAnswer ?>" maxlength="500" value="<?= $dlE($dsAnswer === 'branch' ? '' : $dsSource['sub_path']) ?>" aria-describedby="dsAnswerHint"><button type="submit" class="btn btn-primary"><?= $dlT('downloads.admin.save') ?></button></div>
                    <div class="form-hint" id="dsAnswerHint"><?= $dlT('downloads.connections.' . ($dsAnswer === 'branch' ? 'branch_hint' : 'sub_path_hint')) ?></div>
                </form>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($dlData['open'] !== []): ?>
    <section class="card mb-4" aria-labelledby="dsOpen">
        <?= $dsForm('source_sync', '', ['accepting' => 1]) ?>
            <div class="card-body">
                <h2 id="dsOpen"><?= $dlT('downloads.connections.open_title') ?></h2>
                <p class="text-secondary"><?= $dlT('downloads.connections.open_hint') ?></p>
                <?php foreach ($dlData['open'] as $dsItem): ?>
                    <label class="form-check"><input class="form-check-input" type="checkbox" name="accept[<?= $dsItem['id'] ?>]" value="<?= $dlE($dsItem['written']['open']['token']) ?>"<?= $dsPaused ? ' disabled' : '' ?>><span class="form-check-label text-break"><?= $dlE($dlData['downloads'][$dsItem['download_id']]['title'] ?? $dsItem['path']) ?> <span class="text-secondary small">– <?= $dsFields((array) ($dsItem['written']['open']['fields'] ?? [])) ?></span></span></label>
                <?php endforeach; ?>
            </div>
            <div class="card-footer"><button type="submit" class="btn btn-primary"<?= $dsPaused ? ' disabled' : '' ?>><?= $dlT('downloads.connections.accept') ?></button></div>
        </form>
    </section>
<?php endif; ?>

<section class="card mb-4" aria-labelledby="dsItems">
    <div class="card-header"><h2 class="card-title" id="dsItems" tabindex="-1"><?= $dlT('downloads.connections.items') ?></h2></div>
    <nav class="card-body border-bottom py-2 d-flex flex-wrap gap-2" aria-label="<?= $dlT('downloads.connections.filter_state') ?>">
        <?php foreach (['' => 'all'] + array_combine(DownloadSourcesModule::STATES, DownloadSourcesModule::STATES) as $dsKey => $dsLabel): ?>
            <?php if ($dsKey !== '' && $dsCounts[$dsKey] === 0 && $dsState !== $dsKey) { continue; } ?>
            <a class="btn btn-sm<?= $dsState === (string) $dsKey ? ' btn-primary' : '' ?>"<?= $dsState === (string) $dsKey ? ' aria-current="true"' : '' ?> href="<?= $dsUrl(['source' => $dsId, 'state' => $dsKey]) ?>#dsItems"><?= $dlT('downloads.connections.state_' . $dsLabel) ?><?= $dsKey !== '' ? ' (' . $dsCounts[$dsKey] . ')' : '' ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($dlData['items'] === []): ?>
        <div class="card-body text-secondary"><?= $dlT('downloads.connections.items_empty') ?></div>
    <?php else: ?>
        <?php $bulkBar = $dlData['bulk']; $bulkUrl = '/admin/downloads'; $bulkAction = 'source_items'; $bulkAll = 'd-md-none'; require __DIR__ . '/../../partials/bulk-bar.php'; ?>
        <div class="table-responsive">
            <table class="table table-vcenter table-mobile-md card-table">
                <thead><tr>
                    <th scope="col" class="w-1"><?= $bulkBar->headCheckbox() ?></th>
                    <th scope="col"><?= $dlT('downloads.connections.col_target') ?></th>
                    <th scope="col"><?= $dlT('downloads.connections.col_download') ?></th>
                    <th scope="col"><?= $dlT('downloads.admin.col_status') ?></th>
                    <th scope="col" class="w-1"><span class="visually-hidden"><?= $dlT('downloads.admin.col_actions') ?></span></th>
                </tr></thead>
                <tbody>
                <?php foreach ($dlData['items'] as $dsItem): ?>
                    <?php $dsGroup = DownloadSourcesModule::group($dsItem); ?>
                    <tr>
                        <td><?= $bulkBar->checkbox((string) $dsItem['id'], $dsItem['path'] !== '' ? $dsItem['path'] : $dsSource['name']) ?></td>
                        <td class="text-break" data-label="<?= $dlT('downloads.connections.col_target') ?>"><?= $dsKind($dsItem['kind']) ?><?= $dsPath($dsItem) ?></td>
                        <td class="text-break" data-label="<?= $dlT('downloads.connections.col_download') ?>"><?= $dsDownload($dsItem['download_id'], $dlData['downloads']) ?></td>
                        <td data-label="<?= $dlT('downloads.admin.col_status') ?>">
                            <?= $dlT('downloads.connections.state_' . $dsGroup) ?>
                            <?php if ($dsGroup === 'missing' || ($dsGroup === 'archived' && $dsItem['missing_since'] !== '')): ?><div class="small text-secondary"><?= $dlT('downloads.connections.missing_since', $dlDate($dsItem['missing_since'])) ?></div><?php endif; ?>
                            <?php if ($dsGroup === 'missing' && !empty($dsItem['written']['keep'])): ?><div class="small text-secondary"><?= $dlT('downloads.connections.kept_on_wish') ?></div><?php endif; ?>
                            <?php if (isset($dsItem['written']['back'])): ?><div class="small"><?= $dlT('downloads.connections.back_on_github') ?></div><?php endif; ?>
                        </td>
                        <td class="text-nowrap"><?php if ($dsItem['download_id'] === null && !$dsPaused): ?><a class="btn btn-sm" href="<?= $dsUrl(['source' => $dsId, 'step' => 'link', 'item' => $dsItem['id']]) ?>"><?= $dlT('downloads.connections.link_short') ?><span class="visually-hidden">: <?= $dsPath($dsItem) ?></span></a><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($dlData['pages'] > 1): ?><div class="card-footer"><?= $dsPages($dlData['page'], $dlData['pages'], ['source' => $dsId, 'state' => $dsState]) ?></div><?php endif; ?>
    <?php endif; ?>
</section>

<section class="card mb-4" aria-labelledby="dsSettings">
    <?= $dsForm('source_settings') ?>
        <div class="card-header"><h2 class="card-title" id="dsSettings"><?= $dlT('downloads.admin.tab_settings') ?></h2></div>
        <div class="card-body">
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label" for="dsCategory"><?= $dlT('downloads.admin.col_category') ?></label>
                    <select class="form-select" id="dsCategory" name="category_id">
                        <?php if (!isset($dlData['categories'][$dsSource['category_id']])): ?><option value="0" selected><?= $dlT('downloads.connections.choose') ?></option><?php endif; ?>
                        <?php foreach ($dlData['categories'] as $dsCategoryId => $dsName): ?><option value="<?= (int) $dsCategoryId ?>"<?= $dsSource['category_id'] === (int) $dsCategoryId ? ' selected' : '' ?>><?= $dlE($dsName) ?></option><?php endforeach; ?>
                    </select>
                    <div class="form-hint"><?= $dlT('downloads.connections.category_hint') ?></div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="dsBranch"><?= $dlT('downloads.connections.branch') ?></label>
                    <input type="text" class="form-control" id="dsBranch" name="branch" maxlength="500" placeholder="<?= $dlE((string) ($dsInfo['default_branch'] ?? '')) ?>" value="<?= $dlE($dsSource['follow_default'] ? '' : $dsSource['branch']) ?>" aria-describedby="dsBranchHint">
                    <div class="form-hint" id="dsBranchHint"><?= $dlT('downloads.connections.branch_hint') ?></div>
                </div>
                <?php if (!$dsProject): ?>
                    <div class="col-md-6">
                        <label class="form-label" for="dsSubPath"><?= $dlT('downloads.connections.sub_path') ?></label>
                        <input type="text" class="form-control" id="dsSubPath" name="sub_path" maxlength="500" value="<?= $dlE($dsSource['sub_path']) ?>" aria-describedby="dsSubPathHint">
                        <div class="form-hint" id="dsSubPathHint"><?= $dlT('downloads.connections.sub_path_hint') ?></div>
                    </div>
                <?php else: ?>
                    <?php if (!$dlData['has_entry']): ?>
                        <div class="col-md-6"><label class="form-label" for="dsTarget"><?= $dlT('downloads.connections.target') ?></label><select class="form-select" id="dsTarget" name="target"><?php foreach (['repository', 'release'] as $dsOption): ?><option value="<?= $dsOption ?>"<?= $dsSettings['target'] === $dsOption ? ' selected' : '' ?>><?= $dlT('downloads.connections.target_' . $dsOption) ?></option><?php endforeach; ?></select></div>
                    <?php endif; ?>
                    <?php require __DIR__ . '/project-fields.php'; ?>
                <?php endif; ?>
            </div>
            <?php $dsValues = $dsSettings + ['sync_interval' => $dsSource['sync_interval']]; $dsKindNow = $dsSource['kind']; require __DIR__ . '/settings-fields.php'; ?>
        </div>
        <div class="card-footer text-end"><button type="submit" class="btn btn-primary"><?= $dlT('downloads.admin.save') ?></button></div>
    </form>
</section>

<section class="card mb-4" aria-labelledby="dsRuns">
    <div class="card-header"><h2 class="card-title" id="dsRuns"><?= $dlT('downloads.connections.runs') ?></h2></div>
    <?php if ($dlData['runs'] === []): ?>
        <div class="card-body text-secondary"><?= $dlT('downloads.connections.runs_empty') ?></div>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($dlData['runs'] as $dsRun): ?>
                <li class="list-group-item"><a href="<?= $dsUrl(['source' => $dsId, 'run' => $dsRun['id']]) ?>"><?= $dlE($dlDate($dsRun['started_at'])) ?></a> <span class="text-secondary">· <?= $dlT($dsRun['mode'] === 'cron' ? 'downloads.connections.mode_cron' : 'downloads.connections.mode_manual') ?> · <?= $dlT('downloads.connections.result_' . (in_array($dsRun['result'], ['success', 'partial', 'question'], true) ? $dsRun['result'] : ($dsRun['result'] === '' ? 'running' : 'failed'))) ?></span></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<section class="card" aria-labelledby="dsDelete">
    <?= $dsForm('source_delete') ?>
        <div class="card-body">
            <h2 id="dsDelete"><?= $dlT('downloads.connections.delete') ?></h2>
            <p class="text-secondary"><?= $dlT('downloads.connections.delete_hint') ?></p>
            <label class="form-check mb-3"><input class="form-check-input" type="checkbox" name="confirmed" value="1" required><span class="form-check-label"><?= $dlT('downloads.connections.delete_confirm') ?></span></label>
            <button type="submit" class="btn btn-outline-danger"><?= $dlT('downloads.connections.delete') ?></button>
        </div>
    </form>
</section>
