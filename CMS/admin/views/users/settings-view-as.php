<?php
declare(strict_types=1);

/**
 * Schalter „Als Benutzer ansehen“ in den Benutzereinstellungen (4.5.4), ab Werk aus.
 *
 * @var array<string, mixed> $data `view_as` aus UserSettingsModule::getData()
 * @var string $csrfToken
 */

use CMS\Services\ViewAs\ViewAsPage;

if (!defined('ABSPATH')) {
    exit;
}

$vaData = is_array($data['view_as'] ?? null) ? $data['view_as'] : ['enabled' => false, 'ready' => false, 'retention_days' => 180];
$vaE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$vaT = static fn (string $key, array $replace = []): string => $vaE(ViewAsPage::text('setting.' . $key, $replace));
$vaRetention = ViewAsPage::text($vaData['retention_days'] > 0 ? 'setting.retention_days' : 'setting.retention_none', ['{days}' => (string) $vaData['retention_days']]);
?>
<div class="card mt-4" id="view-as">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="card-title mb-0"><?= $vaT('title') ?></h2>
        <span class="badge bg-<?= $vaData['enabled'] ? 'success' : 'secondary' ?>-lt" data-view-as-state="<?= $vaData['enabled'] ? 'on' : 'off' ?>"><?= $vaT($vaData['enabled'] ? 'on' : 'off') ?></span>
    </div>
    <form method="post" class="card-body" data-view-as-setting>
        <input type="hidden" name="csrf_token" value="<?= $vaE($csrfToken) ?>">
        <input type="hidden" name="action" value="save_view_as">
        <p><?= $vaT('text') ?></p>
        <?php if (!$vaData['ready']): ?>
            <div class="alert alert-warning" role="note"><?= $vaT('not_ready') ?></div>
        <?php endif; ?>
        <div class="alert alert-info" role="note" id="viewAsPrivacy">
            <div>
                <h3 class="alert-title"><?= $vaT('privacy_title') ?></h3>
                <p class="mb-2"><?= $vaT('privacy_text') ?></p>
                <details class="mb-2">
                    <summary><?= $vaT('privacy_sample_title') ?></summary>
                    <blockquote class="my-2" data-view-as-sample><?= $vaT('privacy_sample', ['{retention}' => $vaRetention]) ?></blockquote>
                    <p class="mb-0"><?= $vaT('privacy_legal') ?></p>
                </details>
                <a class="alert-link d-inline-block py-1 me-3" href="/admin/legal-sites"><?= $vaT('privacy_link') ?></a>
                <a class="alert-link d-inline-block py-1" href="/admin/security-audit#log-retention"><?= $vaT('retention_link') ?></a>
            </div>
        </div>
        <label class="form-check form-switch">
            <input type="checkbox" class="form-check-input" name="view_as_enabled" value="1" aria-describedby="viewAsPrivacy"<?= $vaData['enabled'] ? ' checked' : '' ?><?= !$vaData['ready'] && !$vaData['enabled'] ? ' disabled' : '' ?>>
            <span class="form-check-label"><?= $vaT('label') ?></span>
        </label>
        <div class="d-flex flex-wrap align-items-center gap-3 mt-3">
            <button type="submit" class="btn btn-primary"><?= $vaT('save') ?></button>
            <a href="/admin/view-as-log"><?= $vaE(ViewAsPage::text('start.log')) ?></a>
        </div>
    </form>
</div>
