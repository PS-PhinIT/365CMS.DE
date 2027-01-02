<?php
declare(strict_types=1);

/**
 * Ergebnis der Prüfung aus dem Editor, wenn dort kein JavaScript läuft (4.5.4). Öffnet sich in einem eigenen Fenster, damit der
 * ungespeicherte Text im Editor stehen bleibt.
 *
 * @var array<string, mixed> $data `success`, `message`, nach einer Prüfung `result`
 * @var string $checkUrl
 * @var string $checkToken
 */

use CMS\Services\Access\AccessText;
use CMS\Services\Accessibility\AccessibilityRules;

if (!defined('ABSPATH')) {
    exit;
}

$asE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$asT = static fn (string $name, string|int ...$args): string => $asE(AccessibilityModule::text($name, ...$args));
?>
<div class="page-header d-print-none admin-redesign-header">
    <div class="container-xl">
        <h1 class="page-title mb-1"><?= $asT('result_title') ?></h1>
        <p class="text-secondary mb-0"><?= $asT('result_close') ?></p>
    </div>
</div>
<div class="page-body">
    <div class="container-xl">
        <p class="alert alert-<?= $data['success'] ? 'info' : 'danger' ?>" role="<?= $data['success'] ? 'status' : 'alert' ?>" data-accessibility-status><?= $asE($data['message']) ?></p>
        <?php if (isset($data['result'])): ?>
            <?php if (($data['result']['access'] ?? []) !== []): ?>
                <h2 class="h3"><?= $asE(AccessText::get('block.findings')) ?></h2>
                <ul data-accessibility-access><?php foreach ($data['result']['access'] as $asNote): ?><li><?= $asE($asNote) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
            <?php if ($data['result']['findings'] !== []): ?>
                <ul class="list-group mb-4">
                    <?php foreach ($data['result']['findings'] as $asFinding): ?>
                        <li class="list-group-item" data-accessibility-finding="<?= (int) $asFinding['id'] ?>">
                            <div><span class="badge <?= $asE($asFinding['severity_class']) ?> me-1"><?= $asE($asFinding['severity_label']) ?></span><strong><?= $asE($asFinding['label']) ?></strong><?php if ($asFinding['place'] !== ''): ?> <span class="text-secondary">· <?= $asE($asFinding['place']) ?></span><?php endif; ?></div>
                            <?php if ($asFinding['excerpt'] !== ''): ?><div class="text-break">„<?= $asE($asFinding['excerpt']) ?>“</div><?php endif; ?>
                            <div class="small text-secondary"><?= $asE($asFinding['help']) ?></div>
                            <?php if ($asFinding['id'] !== null): ?>
                                <form method="post" action="<?= $asE($checkUrl) ?>" class="d-flex flex-wrap align-items-center gap-2 mt-2">
                                    <input type="hidden" name="accessibility_token" value="<?= $asE($checkToken) ?>">
                                    <input type="hidden" name="accessibility_action" value="<?= $asFinding['ignored'] ? 'restore' : 'ignore' ?>">
                                    <input type="hidden" name="finding_id" value="<?= (int) $asFinding['id'] ?>">
                                    <?php if ($asFinding['ignored']): ?>
                                        <span class="small"><?= $asT('ignored_as', $asFinding['reason_label']) ?></span>
                                    <?php else: ?>
                                        <select class="form-select form-select-sm w-auto" name="reason" aria-label="<?= $asT('reason_for', $asFinding['label']) ?>">
                                            <?php foreach (AccessibilityRules::ignoreReasons($asFinding['rule']) as $asReason => $asLabel): ?><option value="<?= $asE($asReason) ?>"><?= $asE($asLabel) ?></option><?php endforeach; ?>
                                        </select>
                                    <?php endif; ?>
                                    <button type="submit" class="btn btn-sm"><?= $asT($asFinding['ignored'] ? 'restore' : 'hide') ?></button>
                                </form>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <p class="text-secondary small"><?= $asE(AccessibilityRules::notice()) ?></p>
        <?php endif; ?>
    </div>
</div>
