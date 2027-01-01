<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Downloads – GitHub: Felder für neue Einträge, Zugriff und automatischen Abgleich (4.5.3), beim Verbinden und in den Einstellungen.
 *
 * @var array<string, mixed> $dsValues bisherige Werte
 * @var string $dsKindNow `collection`, `project` oder '' (noch offen)
 * @var array<string, mixed> $dlData
 * @var callable $dlE
 * @var callable $dlT
 */

use CMS\Services\Downloads\DownloadSettings;
use CMS\Services\Downloads\Github\SourceSettings;

$dsNormal = SourceSettings::normalize($dsValues);
$dsInterval = in_array($dsValues['sync_interval'] ?? '', SourceSettings::INTERVALS, true) ? (string) $dsValues['sync_interval'] : 'off';
$dsSelect = static function (string $name, array $options, string $current, string $label, string $hint = '') use ($dlE, $dlT): string {
    $html = '<label class="form-label" for="ds_' . $name . '">' . $dlT($label) . '</label><select class="form-select" id="ds_' . $name . '" name="' . $name . '"' . ($hint !== '' ? ' aria-describedby="ds_' . $name . '_hint"' : '') . '>';
    foreach ($options as $value => $text) {
        $html .= '<option value="' . $dlE($value) . '"' . ((string) $value === $current ? ' selected' : '') . '>' . $dlT($text) . '</option>';
    }

    return $html . '</select>' . ($hint !== '' ? '<div class="form-hint" id="ds_' . $name . '_hint">' . $dlT($hint) . '</div>' : '');
};
?>
<div class="row g-3">
    <?php if ($dsKindNow !== SourceSettings::PROJECT): ?>
        <div class="col-md-6"><?= $dsSelect('new_entries', ['report' => 'downloads.connections.new_report', 'draft' => 'downloads.connections.new_draft', 'publish' => 'downloads.connections.new_publish'], $dsNormal['new_entries'], 'downloads.connections.new_entries', 'downloads.connections.new_entries_hint') ?></div>
    <?php endif; ?>
    <div class="col-md-6"><?= $dsSelect('updates', ['apply' => 'downloads.connections.updates_apply', 'report' => 'downloads.connections.updates_report'], $dsNormal['updates'], 'downloads.connections.updates', 'downloads.connections.updates_hint') ?></div>
    <?php if ($dsKindNow !== SourceSettings::PROJECT): ?>
        <div class="col-md-6">
            <label class="form-label" for="ds_extensions"><?= $dlT('downloads.connections.extensions') ?></label>
            <input type="text" class="form-control" id="ds_extensions" name="extensions" maxlength="500" placeholder="ps1, zip" value="<?= $dlE(implode(', ', $dsNormal['extensions'])) ?>" aria-describedby="ds_extensions_hint">
            <div class="form-hint" id="ds_extensions_hint"><?= $dlT('downloads.connections.extensions_hint') ?></div>
        </div>
        <div class="col-md-6"><?= $dsSelect('file_link', ['view' => 'downloads.connections.file_view', 'raw' => 'downloads.connections.file_raw'], $dsNormal['file_link'], 'downloads.connections.file_link') ?></div>
    <?php endif; ?>
    <div class="col-md-6"><?= $dsSelect('access_level', ['' => 'downloads.connections.access_default'] + array_combine(DownloadSettings::ACCESS_LEVELS, array_map(static fn (string $level): string => 'downloads.access.' . $level, DownloadSettings::ACCESS_LEVELS)), $dsNormal['access_level'], 'downloads.connections.access', 'downloads.connections.access_hint') ?></div>
    <div class="col-md-6"><?= $dsSelect('sync_interval', ['off' => 'downloads.connections.interval_off', 'daily' => 'downloads.connections.interval_daily', 'weekly' => 'downloads.connections.interval_weekly'], $dsInterval, 'downloads.connections.interval', 'downloads.connections.interval_hint') ?></div>
    <?php $dsAccess = $dsNormal; require __DIR__ . '/access-fields.php'; ?>
    <div class="col-12">
        <div class="alert alert-warning mb-0" role="note">
            <p><strong><?= $dlT('downloads.connections.warning') ?></strong></p>
            <p class="mb-2"><?= $dlT('downloads.connections.warning_when') ?></p>
            <label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="confirmed" value="1"<?= !empty($dsValues['confirmed']) ? ' checked' : '' ?>><span class="form-check-label"><?= $dlT('downloads.connections.warning_confirm') ?></span></label>
        </div>
    </div>
</div>
