<?php
/**
 * Formular einer Bereichsregel (4.6.1), eingebunden von `role-areas.php`.
 *
 * Auswahllisten stehen im HTML und klappen per CSS zu, solange „Alle …“ gewählt ist. Ohne diese CSS-Regel sind sie sichtbar und bedienbar.
 *
 * @var array<string, mixed> $raForm
 * @var string $csrfToken
 * @var string $raRole
 * @var callable(mixed): string $raE
 * @var callable(string, array<string, string>=): string $raText
 * @var callable(array<string, mixed>=): string $raUrl
 */

declare(strict_types=1);

use CMS\Services\Content\Access\ContentRights;
use CMS\Services\Content\Access\ContentRule;
use CMS\Services\Content\Access\RightsText;

if (!defined('ABSPATH')) {
    exit;
}

$rfValues = $raForm['values'];
$rfChecked = static fn (bool $checked): string => $checked ? ' checked' : '';
$rfChoice = static function (string $name, string $value, string $label, bool $checked, string $type = 'radio') use ($raE, $rfChecked): string {
    return '<label class="form-check"><input type="' . $type . '" class="form-check-input" name="' . $raE($name) . '" value="' . $raE($value) . '"' . $rfChecked($checked) . '><span class="form-check-label">' . $raE($label) . '</span></label>';
};
$rfTree = static function (array $nodes) use (&$rfTree, $rfChoice, $rfValues): void {
    echo '<ul>';
    foreach ($nodes as $node) {
        echo '<li>' . $rfChoice('category_ids[]', (string) $node['id'], $node['name'], in_array($node['id'], $rfValues['category_ids'], true), 'checkbox');
        if ($node['children'] !== []) {
            $rfTree($node['children']);
        }
        echo '</li>';
    }
    echo '</ul>';
};
$rfSelected = $rfValues['category_mode'] === ContentRule::MODE_SELECTED;
?>
<?php if ($raForm['error'] !== ''): ?>
    <div class="alert alert-danger" role="alert"><?= $raE($raForm['error']) ?><?php if ($raForm['conflict']): ?> <a class="alert-link" href="<?= $raUrl($raForm['id'] > 0 ? ['rule' => $raForm['id']] : []) ?>"><?= $raText('load_current') ?></a><?php endif; ?></div>
<?php endif; ?>
<form method="post" action="/admin/roles?tab=areas" class="card cms-rule-form" id="areaRuleForm">
    <input type="hidden" name="csrf_token" value="<?= $raE($csrfToken) ?>">
    <input type="hidden" name="action" value="save_area_rule">
    <input type="hidden" name="role" value="<?= $raE($raRole) ?>">
    <input type="hidden" name="content_type" value="<?= $raE($raForm['type']) ?>">
    <input type="hidden" name="rule" value="<?= (int) $raForm['id'] ?>">
    <input type="hidden" name="version" value="<?= (int) $raForm['version'] ?>">
    <div class="card-header">
        <div>
            <h2 class="card-title"><?= $raForm['id'] > 0 ? $raText('edit_rule') : $raText('new_rule_for', ['items' => $raForm['type_label']]) ?></h2>
            <div class="text-secondary small"><?= $raText('role') ?>: <?= $raE($areaData['roles'][$raRole] ?? $raRole) ?> · <?= $raE($raForm['type_label']) ?></div>
        </div>
    </div>
    <div class="card-body">
        <?php if ($raForm['templates'] !== []): ?>
            <div class="mb-4" role="group" aria-labelledby="ruleTemplates">
                <div class="form-label" id="ruleTemplates"><?= $raText('templates') ?></div>
                <div class="btn-list">
                    <?php foreach ($raForm['templates'] as $rfTemplate): ?>
                        <a class="btn btn-sm btn-outline-secondary" href="<?= $raUrl(['new' => $raForm['type'], 'template' => $rfTemplate]) ?>"><?= $raE(RightsText::get('area.template.' . $rfTemplate)) ?></a>
                    <?php endforeach; ?>
                </div>
                <div class="form-hint"><?= $raText('templates_hint') ?></div>
            </div>
        <?php endif; ?>

        <div class="mb-4">
            <label class="form-label required" for="ruleName"><?= $raText('name') ?></label>
            <input type="text" class="form-control" id="ruleName" name="name" maxlength="120" required value="<?= $raE($rfValues['name']) ?>" aria-describedby="ruleNameHint">
            <div class="form-hint" id="ruleNameHint"><?= $raText('name_hint') ?></div>
        </div>

        <?php if ($raForm['has_categories']): ?>
            <fieldset class="mb-4" aria-describedby="ruleCategoriesHint">
                <legend class="form-label"><?= $raText('categories') ?></legend>
                <p class="form-hint mt-0" id="ruleCategoriesHint"><?= $raText('categories_hint') ?></p>
                <?= $rfChoice('category_mode', ContentRule::MODE_ALL, RightsText::get('ui.categories_all'), !$rfSelected) ?>
                <?= $rfChoice('category_mode', ContentRule::MODE_SELECTED, RightsText::get('ui.categories_selected'), $rfSelected) ?>
                <div class="cms-rule-form__choices">
                    <?php if ($raForm['categories'] === []): ?>
                        <p class="text-secondary"><?= $raText('categories_empty') ?></p>
                    <?php else: ?>
                        <div class="cms-rule-tree"><?php $rfTree($raForm['categories']); ?></div>
                    <?php endif; ?>
                    <?= $rfChoice('include_children', '1', RightsText::get('ui.include_children'), (bool) $rfValues['include_children'], 'checkbox') ?>
                    <?= $rfChoice('include_uncategorized', '1', RightsText::get('ui.include_uncategorized'), (bool) $rfValues['include_uncategorized'], 'checkbox') ?>
                </div>
            </fieldset>
        <?php endif; ?>

        <fieldset class="mb-4">
            <legend class="form-label"><?= $raText('scope') ?></legend>
            <?= $rfChoice('scope', 'all', RightsText::get('ui.scope_all'), !$rfValues['own_only']) ?>
            <?= $rfChoice('scope', 'own', RightsText::get('ui.scope_own'), (bool) $rfValues['own_only']) ?>
        </fieldset>

        <fieldset class="mb-4" aria-describedby="ruleActionsHint">
            <legend class="form-label"><?= $raText('actions') ?></legend>
            <div class="cms-rule-form__grid">
                <?php foreach (ContentRights::ACTIONS as $rfAction): ?>
                    <?= $rfChoice('actions[]', $rfAction, RightsText::action($rfAction), in_array($rfAction, $rfValues['actions'], true), 'checkbox') ?>
                <?php endforeach; ?>
            </div>
            <div class="form-hint" id="ruleActionsHint"><?= $raText('actions_hint') ?></div>
        </fieldset>

        <?php foreach (['locales' => 'locale_mode', 'fields' => 'field_mode'] as $rfKey => $rfMode): ?>
            <fieldset class="<?= $rfKey === 'locales' ? 'mb-4' : '' ?>" aria-describedby="rule-<?= $rfKey ?>-hint">
                <legend class="form-label"><?= $raText($rfKey) ?></legend>
                <?= $rfChoice($rfMode, 'all', RightsText::get('ui.' . $rfKey . '_all'), $rfValues[$rfKey] === null) ?>
                <?= $rfChoice($rfMode, 'selected', RightsText::get('ui.' . $rfKey . '_selected'), $rfValues[$rfKey] !== null) ?>
                <div class="cms-rule-form__choices cms-rule-form__grid">
                    <?php foreach ($raForm[$rfKey] as $rfValue => $rfLabel): ?>
                        <?= $rfChoice($rfKey . '[]', (string) $rfValue, $rfLabel, in_array((string) $rfValue, $rfValues[$rfKey] ?? [], true), 'checkbox') ?>
                    <?php endforeach; ?>
                </div>
                <div class="form-hint" id="rule-<?= $rfKey ?>-hint"><?= $raText($rfKey . '_hint') ?></div>
            </fieldset>
        <?php endforeach; ?>
    </div>
    <div class="card-footer d-flex flex-wrap gap-2">
        <button type="submit" class="btn btn-primary"><?= $raText('save') ?></button>
        <a class="btn btn-outline-secondary" href="<?= $raUrl() ?>"><?= $raText('cancel') ?></a>
    </div>
</form>
