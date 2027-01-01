<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – Herkunft aus GitHub im Editor (4.5.3): Verbindung, zuletzt geprüft, „Von dir geändert“ und „Wieder von GitHub übernehmen“,
 * Vergleich nach einer gleichzeitigen Änderung. Die Formulare stehen vor denen der Abschnitte; deren Knöpfe verweisen mit `form` darauf.
 *
 * @var array<string, mixed> $dlData
 * @var array<string, mixed> $dlItem
 * @var int $dlId
 * @var string $dlSection
 * @var bool $dlIsTrash
 * @var string $csrfToken
 * @var callable $dlE
 * @var callable $dlT
 * @var callable $dlDate
 * @var callable $dlFormStart
 */

$dlConnection = is_array($dlData['connection'] ?? null) ? $dlData['connection'] : null;
$dlEntry = $dlConnection['entry'] ?? null;
$dlOrigin = $dlEntry['source'] ?? null;
$dlFollowing = $dlOrigin !== null && $dlEntry['item']['state'] !== 'detached';
$dlOpenedItem = is_array($dlItem['opened_hashes'] ?? null) ? $dlItem['opened_hashes'] : ($dlConnection['opened']['item'] ?? []);
$dlConflicts = is_array($dlItem['sync_conflicts'] ?? null) ? $dlItem['sync_conflicts'] : [];
$dlVersionDraft = is_array($dlData['version_draft'] ?? null) ? $dlData['version_draft'] : null;
$dlFieldLabels = ['summary' => 'downloads.admin.field_summary', 'license' => 'downloads.field.license', 'tags' => 'downloads.admin.field_tags', 'status' => 'downloads.admin.col_status', 'version' => 'downloads.admin.col_version', 'release_date' => 'downloads.admin.col_release',
    'changelog' => 'downloads.field.changelog', 'external_url' => 'downloads.admin.field_external', 'current' => 'downloads.single.current'];

/** Verstecktes Feld je Prüfsumme vom Öffnen */
$dlOpened = static function (array $hashes) use ($dlE): string {
    $html = '';
    foreach ($hashes as $field => $hash) {
        $html .= is_string($hash) ? '<input type="hidden" name="opened_hashes[' . $dlE($field) . ']" value="' . $dlE($hash) . '">' : '';
    }

    return $html;
};
/** Hinweis unter einem Feld, das nicht mehr GitHub folgt */
$dlOwn = static function (string $field, int $versionId = 0) use ($dlE, $dlT, $dlEntry, $dlFollowing, $dlFieldLabels, $dlIsTrash): string {
    $own = $versionId > 0 && $field !== 'current' ? ($dlEntry['versions'][$versionId][$field] ?? false) : ($field === 'current' ? ($dlEntry['current'] ?? false) : ($dlEntry['own'][$field] ?? false));
    if (!$dlFollowing || !$own) {
        return '';
    }

    return '<div class="small mt-1"><span class="badge bg-blue-lt">' . $dlT('downloads.connections.own') . '</span>'
        . ($dlIsTrash ? '' : ' <button type="submit" class="btn btn-link btn-sm p-0 align-baseline" form="dlFollow_' . $dlE($field) . ($versionId > 0 ? '_' . $versionId : '') . '">' . $dlT('downloads.connections.follow') . '<span class="visually-hidden">: ' . $dlT($dlFieldLabels[$field]) . '</span></button>') . '</div>';
};
/** Beide Fassungen nach einer gleichzeitigen Änderung, je Feld eine Entscheidung */
$dlCompare = static function (array $conflicts, string $prefix) use ($dlE, $dlT, $dlFieldLabels): string {
    if ($conflicts === []) {
        return '';
    }
    $text = static function (string $field, mixed $value) use ($dlE, $dlT): string {
        $value = is_array($value) ? implode(', ', $value) : (string) $value;
        if ($field === 'status' && $value !== '') {
            return $dlT('downloads.status.' . $value);
        }

        return $value !== '' ? nl2br($dlE($value)) : '<span class="text-secondary">' . $dlT('downloads.connections.value_empty') . '</span>';
    };
    $html = '<div class="alert alert-warning" role="group" aria-labelledby="' . $prefix . 'Conflict"><h3 id="' . $prefix . 'Conflict">' . $dlT('downloads.connections.conflict') . '</h3><p>' . $dlT('downloads.connections.conflict_hint') . '</p>';
    foreach ($conflicts as $field => $conflict) {
        if (!isset($dlFieldLabels[$field]) || !is_array($conflict)) {
            continue;
        }
        $html .= '<fieldset class="mb-3"><legend class="form-label">' . $dlT($dlFieldLabels[$field]) . '</legend><input type="hidden" name="resolve_hash[' . $field . ']" value="' . $dlE($conflict['current_hash'] ?? '') . '">';
        foreach (['mine' => 'yours', 'github' => 'current'] as $choice => $key) {
            $html .= '<label class="form-check"><input class="form-check-input" type="radio" name="resolve[' . $field . ']" value="' . $choice . '" required><span class="form-check-label"><strong>' . $dlT('downloads.connections.conflict_' . $choice) . '</strong><br><span class="text-break">' . $text($field, $conflict[$key] ?? '') . '</span></span></label>';
        }
        $html .= '</fieldset>';
    }

    return $html . '</div>';
};

if ($dlEntry === null || !in_array($dlSection, ['general', 'versions', 'images'], true)) {
    return;
}
$dlLink = $dlEntry['item'];
$dlHidden = '<input type="hidden" name="section" value="' . $dlE($dlSection) . '">';
if ($dlFollowing && !$dlIsTrash) {
    foreach (array_keys(array_filter($dlEntry['own'])) as $dlField) {
        echo $dlFormStart('source_follow', ' id="dlFollow_' . $dlE($dlField) . '"') . $dlHidden . '<input type="hidden" name="field" value="' . $dlE($dlField) . '"></form>';
    }
    foreach ($dlEntry['versions'] as $dlVersionId => $dlOwnFields) {
        foreach (array_keys(array_filter($dlOwnFields)) as $dlField) {
            echo $dlFormStart('source_follow', ' id="dlFollow_' . $dlE($dlField) . '_' . (int) $dlVersionId . '"') . $dlHidden . '<input type="hidden" name="field" value="' . $dlE($dlField) . '"><input type="hidden" name="version_id" value="' . (int) $dlVersionId . '"></form>';
        }
    }
    if ($dlEntry['current']) {
        echo $dlFormStart('source_follow', ' id="dlFollow_current"') . $dlHidden . '<input type="hidden" name="field" value="current"></form>';
    }
}
?>
<div class="card mb-4">
    <div class="card-body d-flex flex-wrap align-items-center gap-3">
        <div>
            <i class="ti ti-brand-github me-1" aria-hidden="true"></i><strong><?= $dlT('downloads.connections.from_github') ?></strong>
            <?php if ($dlOrigin !== null): ?><a class="text-break" href="<?= $dlE(DownloadSourcesModule::url(['source' => $dlOrigin['id']])) ?>"><?= $dlE($dlOrigin['name'] . ($dlLink['path'] !== '' ? '/' . $dlLink['path'] : '')) ?></a><?php else: ?><span class="text-break"><?= $dlE($dlLink['repo_name'] . ($dlLink['path'] !== '' ? '/' . $dlLink['path'] : '')) ?></span><?php endif; ?>
            <div class="small text-secondary">
                <?php if ($dlOrigin === null): ?>
                    <?= $dlT('downloads.connections.origin_gone') ?>
                <?php else: ?>
                    <?= $dlT('downloads.connections.state_' . DownloadSourcesModule::group($dlLink)) ?> · <?= $dlT('downloads.connections.last_checked') ?>: <?= $dlE($dlDate($dlOrigin['last_success_at'])) ?><?= ($dlLink['written']['stand'] ?? '') !== '' ? ' · ' . $dlT('downloads.connections.stand_is', (string) $dlLink['written']['stand']) : '' ?>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($dlOrigin !== null && !$dlIsTrash): ?>
            <?= $dlFormStart($dlFollowing ? 'source_detach' : 'source_attach', ' class="ms-auto"') ?><?= $dlHidden ?><button type="submit" class="btn btn-sm"><?= $dlT($dlFollowing ? 'downloads.connections.bulk_detach' : 'downloads.connections.bulk_attach') ?></button></form>
        <?php endif; ?>
    </div>
</div>
<?php if ($dlSection === 'images' && $dlOrigin !== null && !$dlIsTrash && !empty($dlData['may_upload']) && !empty($dlData['images_available'])): ?>
    <section class="card mb-4" id="dlGithubImages" aria-labelledby="dlGithubImagesTitle">
        <div class="card-header"><h2 class="card-title" id="dlGithubImagesTitle" tabindex="-1"><?= $dlT('downloads.connections.images') ?></h2></div>
        <?php if ($dlConnection['suggest_error'] !== ''): ?>
            <div class="card-body"><div class="alert alert-danger mb-0" role="alert"><?= $dlE($dlConnection['suggest_error']) ?></div></div>
        <?php elseif ($dlConnection['suggestions'] === null): ?>
            <div class="card-body">
                <p class="text-secondary"><?= $dlT('downloads.connections.images_intro') ?></p>
                <a class="btn" href="<?= $dlE(DownloadsModule::url(['action' => 'edit', 'id' => $dlId, 'section' => 'images', 'suggest' => 1])) ?>#dlGithubImagesTitle"><?= $dlT('downloads.connections.images_show') ?></a>
            </div>
        <?php elseif ($dlConnection['suggestions'] === []): ?>
            <div class="card-body text-secondary"><?= $dlT('downloads.connections.images_not_found') ?></div>
        <?php else: ?>
            <?= $dlFormStart('source_images') ?>
                <div class="card-body">
                    <div class="alert alert-warning" role="note"><?php if (($dlOrigin['info']['license'] ?? '') === ''): ?><strong><?= $dlT('downloads.connections.license_none') ?></strong> <?php endif; ?><?= $dlT('downloads.connections.license_note') ?></div>
                    <ul class="cms-dl-suggestions list-unstyled mb-0">
                        <?php foreach ($dlConnection['suggestions'] as $dlIndex => $dlImage): ?>
                            <li>
                                <fieldset>
                                    <legend class="small text-break mb-1"><?= $dlE($dlImage['path']) ?></legend>
                                    <div class="cms-dl-preview"><img src="<?= $dlE('/admin/downloads?' . http_build_query(['action' => 'source-image', 'id' => $dlId, 'path' => $dlImage['path']])) ?>" alt="<?= $dlT('downloads.connections.images_alt', $dlImage['name']) ?>" loading="lazy"></div>
                                    <div class="small text-secondary"><?= $dlE(\CMS\Services\Downloads\DownloadSecurity::formatBytes($dlImage['size'])) ?></div>
                                    <label class="form-check"><input class="form-check-input" type="checkbox" name="shots[]" value="<?= $dlE($dlImage['path']) ?>"><span class="form-check-label"><?= $dlT('downloads.connections.images_shot') ?></span></label>
                                    <label class="form-check"><input class="form-check-input" type="radio" name="cover" value="<?= $dlE($dlImage['path']) ?>"><span class="form-check-label"><?= $dlT('downloads.images.cover') ?></span></label>
                                </fieldset>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <label class="form-check mt-3"><input class="form-check-input" type="radio" name="cover" value="" checked><span class="form-check-label"><?= $dlT('downloads.connections.images_keep_cover') ?></span></label>
                </div>
                <div class="card-footer text-end"><button type="submit" class="btn btn-primary"><?= $dlT('downloads.connections.images_adopt') ?></button></div>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>
