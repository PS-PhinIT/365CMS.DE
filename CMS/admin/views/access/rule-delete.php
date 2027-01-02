<?php
/**
 * Zugriffsregel löschen, bei Verwendung mit Ersatzregel (4.6.1).
 *
 * @var array{id: int, name: string, version: int, usage: string, blocks: int, replacements: array<array-key, string>, error: string} $data
 * @var string $csrfToken
 * @var string $pageTitle
 */

declare(strict_types=1);

use CMS\Services\Access\AccessChange;
use CMS\Services\Access\AccessText;

if (!defined('ABSPATH')) {
    exit;
}

$arE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$arT = static fn (string $key, array $values = []): string => $arE(AccessText::get($key, $values));
$arUsed = $data['usage'] !== '';
$arBlocked = $data['blocks'] > 0 || ($arUsed && $data['replacements'] === []);
?>
<div class="page-header d-print-none">
    <div class="container-xl"><h1 class="page-title"><?= $arE($pageTitle) ?></h1></div>
</div>
<div class="page-body">
    <div class="container-xl">
        <?php if ($data['error'] !== ''): ?><div class="alert alert-danger" role="alert"><?= $arE($data['error']) ?></div><?php endif; ?>
        <form method="post" action="<?= AccessChange::ROUTE ?>" class="card" id="accessRuleDelete">
            <input type="hidden" name="csrf_token" value="<?= $arE($csrfToken) ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="rule" value="<?= (int) $data['id'] ?>">
            <input type="hidden" name="version" value="<?= (int) $data['version'] ?>">
            <div class="card-body">
                <p><?= $arUsed ? $arT('ui.used', ['usage' => $data['usage']]) : $arT('ui.unused') ?></p>
                <?php if ($data['blocks'] > 0): ?>
                    <p class="mb-0"><?= $arT('error.used_in_blocks', ['count' => $data['blocks']]) ?></p>
                <?php elseif ($arBlocked): ?>
                    <p class="mb-0"><?= $arT('ui.no_replacement') ?></p>
                <?php elseif ($data['replacements'] !== []): ?>
                    <label class="form-label<?= $arUsed ? ' required' : '' ?>" for="accessReplacement"><?= $arT('ui.replacement') ?></label>
                    <select class="form-select" id="accessReplacement" name="replacement" aria-describedby="accessReplacementHint"<?= $arUsed ? ' required' : '' ?>>
                        <option value=""><?= $arT($arUsed ? 'ui.choose' : 'ui.replacement_none') ?></option>
                        <?php foreach ($data['replacements'] as $arId => $arLabel): ?>
                            <option value="<?= (int) $arId ?>"><?= $arE($arLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-hint" id="accessReplacementHint"><?= $arT('ui.replacement_hint') ?></div>
                <?php endif; ?>
            </div>
            <div class="card-footer d-flex flex-wrap gap-2">
                <?php if (!$arBlocked): ?><button type="submit" class="btn btn-danger"><?= $arT('ui.delete') ?></button><?php endif; ?>
                <a class="btn btn-outline-secondary" href="<?= AccessChange::ROUTE ?>"><?= $arT($arBlocked ? 'ui.back' : 'ui.cancel') ?></a>
            </div>
        </form>
    </div>
</div>
