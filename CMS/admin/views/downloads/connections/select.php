<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – GitHub: Ordner und Dateien auswählen (4.5.3). Alles steht in einem Formular: Auch das Öffnen eines Ordners sendet die Haken mit,
 * deshalb sind Ordner, Pfad und Seiten Knöpfe. Ohne JavaScript geht so nichts verloren.
 *
 * @var array<string, mixed> $dlData
 * @var array<string, mixed> $dsSource
 * @var callable $dlE
 * @var callable $dlT
 * @var callable $dlNumber
 * @var callable $dsForm
 * @var callable $dsKind
 */

use CMS\Services\Downloads\DownloadSecurity;
use CMS\Services\Downloads\Github\EntryPlanner;

$dsBrowse = $dlData['browse'];
$dsFilter = $dlData['filter'];
$dsPage = (int) $dlData['page'];
$dsPagesCount = (int) $dlData['pages'];
$dsFolderName = end($dsBrowse['breadcrumbs'])['name'];
$dsShown = array_filter($dsBrowse['entries'], static fn (array $entry): bool => $entry['selectable']);
$dsShownSelected = count(array_filter($dsShown, static fn (array $entry): bool => $entry['selected']));
$dsCountText = (string) __('downloads.connections.selected_count');
?>
<?= $dsForm('source_select', ' class="card" data-dl-select data-max="' . EntryPlanner::MAX_SELECTION . '"', ['folder' => $dsBrowse['folder']], '#dlFolder') ?>
    <div class="card-body border-bottom">
        <div class="row g-2 align-items-end">
            <div class="col-md-5">
                <label class="form-label" for="dsSearch"><?= $dlT('downloads.connections.search') ?></label>
                <input type="search" class="form-control" id="dsSearch" name="q" maxlength="100" value="<?= $dlE($dsFilter['q']) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="dsExt"><?= $dlT('downloads.connections.filter_extension') ?></label>
                <select class="form-select" id="dsExt" name="ext">
                    <option value=""><?= $dlT('downloads.connections.filter_all') ?></option>
                    <?php foreach (array_unique([...$dsBrowse['extensions'], ...($dsFilter['ext'] !== '' ? [$dsFilter['ext']] : [])]) as $dsExt): ?>
                        <option value="<?= $dlE($dsExt) ?>"<?= $dsFilter['ext'] === $dsExt ? ' selected' : '' ?>><?= $dlE($dsExt) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-auto d-flex gap-2">
                <button type="submit" class="btn" name="filter" value="1"><?= $dlT('downloads.connections.filter_apply') ?></button>
                <?php if ($dsFilter['q'] !== '' || $dsFilter['ext'] !== ''): ?><button type="submit" class="btn btn-link" name="go" value="<?= $dlE($dsBrowse['folder']) ?>"><?= $dlT('downloads.connections.filter_reset') ?></button><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="card-body border-bottom">
        <h2 class="card-title mb-2" id="dlFolder" tabindex="-1"><?= $dlT('downloads.connections.folder', $dsFolderName) ?></h2>
        <ol class="list-inline mb-2 cms-dl-crumbs" aria-label="<?= $dlT('downloads.connections.path') ?>">
            <?php foreach ($dsBrowse['breadcrumbs'] as $dsIndex => $dsCrumb): ?>
                <li class="list-inline-item"><?php if ($dsIndex === count($dsBrowse['breadcrumbs']) - 1): ?><span aria-current="location"><?= $dlE($dsCrumb['name']) ?></span><?php else: ?><button type="submit" class="btn btn-link p-0" name="go" value="<?= $dlE($dsCrumb['path']) ?>"><?= $dlE($dsCrumb['name']) ?></button> <span aria-hidden="true">/</span><?php endif; ?></li>
            <?php endforeach; ?>
        </ol>
        <p class="text-secondary small mb-2"><?= $dlT('downloads.connections.stand', $dsSource['branch'], $dsBrowse['stand']) ?> · <?= $dsBrowse['license'] !== '' ? $dlT('downloads.connections.license', $dsBrowse['license']) : '<strong>' . $dlT('downloads.connections.license_none') . '</strong>' ?> · <?= $dlT('downloads.connections.found', $dlNumber($dsBrowse['total'])) ?></p>
        <p class="mb-0" role="status" data-dl-select-count data-text="<?= $dlE($dsCountText) ?>" data-base="<?= (int) $dsBrowse['selected'] - $dsShownSelected ?>"><?= $dlE(sprintf($dsCountText, (int) $dsBrowse['selected'], EntryPlanner::MAX_SELECTION)) ?></p>
    </div>
    <?php if ($dsBrowse['entries'] === []): ?>
        <div class="card-body text-secondary"><?= $dlT($dsFilter['q'] !== '' || $dsFilter['ext'] !== '' ? 'downloads.connections.nothing_found' : 'downloads.connections.folder_empty') ?></div>
    <?php else: ?>
        <div class="card-body border-bottom py-2" data-dl-js hidden><label class="form-check mb-0"><input class="form-check-input" type="checkbox" data-dl-select-all><span class="form-check-label"><?= $dlT('downloads.connections.select_page') ?></span></label></div>
        <ul class="list-group list-group-flush">
            <?php foreach ($dsBrowse['entries'] as $dsIndex => $dsEntry): ?>
                <li class="list-group-item d-flex align-items-start gap-3">
                    <?php if ($dsEntry['selectable']): ?>
                        <input type="hidden" name="shown[]" value="<?= $dlE($dsEntry['path']) ?>">
                        <input class="form-check-input flex-shrink-0 mt-1" type="checkbox" name="paths[]" value="<?= $dlE($dsEntry['path']) ?>" autocomplete="off" aria-labelledby="dsName<?= $dsIndex ?>"<?= $dsEntry['selected'] ? ' checked' : '' ?> data-dl-select-item>
                    <?php else: ?>
                        <input class="form-check-input flex-shrink-0 mt-1" type="checkbox" disabled aria-labelledby="dsName<?= $dsIndex ?>" aria-describedby="dsReason<?= $dsIndex ?>">
                    <?php endif; ?>
                    <div class="flex-fill text-break">
                        <?= $dsKind($dsEntry['kind']) ?><?php if ($dsEntry['kind'] === 'folder'): ?><button type="submit" class="btn btn-link p-0 text-start text-break" name="go" value="<?= $dlE($dsEntry['path']) ?>" id="dsName<?= $dsIndex ?>"><?= $dlE($dsFilter['q'] !== '' ? $dsEntry['path'] : $dsEntry['name']) ?></button><?php else: ?><span id="dsName<?= $dsIndex ?>"><?= $dlE($dsFilter['q'] !== '' ? $dsEntry['path'] : $dsEntry['name']) ?></span><?php if ($dsEntry['kind'] === 'file'): ?> <span class="text-secondary small"><?= $dlE(DownloadSecurity::formatBytes($dsEntry['size'])) ?></span><?php endif; ?><?php endif; ?>
                        <?php if ($dsEntry['reason'] !== ''): ?><div class="small text-secondary" id="dsReason<?= $dsIndex ?>"><?= $dlT('downloads.connections.reason_' . $dsEntry['reason']) ?></div><?php endif; ?>
                        <?php if ($dsEntry['download_id'] > 0): ?><div class="small"><a href="<?= $dlE(DownloadsModule::url(['action' => 'edit', 'id' => $dsEntry['download_id']])) ?>"><?= $dlT('downloads.connections.has_entry') ?></a></div><?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($dsPagesCount > 1): ?>
        <div class="card-body border-top d-flex align-items-center gap-2">
            <?php if ($dsPage > 1): ?><button type="submit" class="btn btn-sm" name="page" value="<?= $dsPage - 1 ?>"><?= $dlT('downloads.connections.page_previous') ?></button><?php endif; ?>
            <span class="text-secondary small"><?= $dlT('downloads.connections.page_of', $dsPage, $dsPagesCount) ?></span>
            <?php if ($dsPage < $dsPagesCount): ?><button type="submit" class="btn btn-sm" name="page" value="<?= $dsPage + 1 ?>"><?= $dlT('downloads.connections.page_next') ?></button><?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="card-footer d-flex flex-wrap gap-2">
        <button type="submit" class="btn" name="clear" value="1"><?= $dlT('downloads.connections.selection_clear') ?></button>
        <button type="submit" class="btn btn-primary ms-auto" name="next" value="1"><?= $dlT('downloads.connections.to_preview') ?></button>
    </div>
</form>
