<?php
/**
 * Vorgabe einer Kategorie oder eines Inhaltstyps (4.6.1).
 *
 * @var array{kind: string, key: string, count: int, options: array<array-key, string>, selected: string, loaded: string, error: string} $data
 * @var array<string, mixed>|null $alert
 * @var string $csrfToken
 * @var string $pageTitle
 */

declare(strict_types=1);

use CMS\Services\Access\AccessChange;
use CMS\Services\Access\AccessEditor;
use CMS\Services\Access\AccessText;

if (!defined('ABSPATH')) {
    exit;
}

$arE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$arT = static fn (string $key, array $values = []): string => $arE(AccessText::get($key, $values));
?>
<div class="page-header d-print-none">
    <div class="container-xl"><h1 class="page-title"><?= $arE($pageTitle) ?></h1></div>
</div>
<div class="page-body">
    <div class="container-xl">
        <?php if (!empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <form method="post" action="<?= AccessChange::ROUTE ?>" class="card" id="accessDefault">
            <input type="hidden" name="csrf_token" value="<?= $arE($csrfToken) ?>">
            <input type="hidden" name="action" value="save_default">
            <input type="hidden" name="kind" value="<?= $arE($data['kind']) ?>">
            <input type="hidden" name="key" value="<?= $arE($data['key']) ?>">
            <input type="hidden" name="<?= AccessEditor::FIELD_LOADED ?>" value="<?= $arE($data['loaded']) ?>">
            <div class="card-body">
                <p><?= $arT($data['count'] === 1 ? 'ui.default_count_one' : 'ui.default_count', ['count' => $data['count']]) ?></p>
                <label class="form-label" for="accessDefaultRule"><?= $arT('ui.rule') ?></label>
                <select class="form-select" id="accessDefaultRule" name="<?= AccessEditor::FIELD ?>" aria-describedby="accessDefaultHint">
                    <?php foreach ($data['options'] as $arValue => $arLabel): ?>
                        <option value="<?= $arE($arValue) ?>"<?= (string) $arValue === $data['selected'] ? ' selected' : '' ?>><?= $arE($arLabel) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-hint" id="accessDefaultHint"><?= $arT($data['kind'] === 'category' ? 'ui.default_category_hint' : 'ui.default_type_hint') ?></div>
            </div>
            <div class="card-footer d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary"><?= $arT('ui.save_default') ?></button>
                <a class="btn btn-outline-secondary" href="<?= AccessChange::ROUTE ?>"><?= $arT('ui.cancel') ?></a>
            </div>
        </form>
    </div>
</div>
