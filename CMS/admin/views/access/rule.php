<?php
/**
 * Formular einer Zugriffsregel (4.6.1).
 *
 * @var array<string, mixed> $data
 * @var string $csrfToken
 * @var array<string, mixed>|null $alert
 * @var string $pageTitle
 */

declare(strict_types=1);

use CMS\Services\Access\AccessChange;
use CMS\Services\Access\AccessRule;
use CMS\Services\Access\AccessRuleRepository;
use CMS\Services\Access\AccessText;

if (!defined('ABSPATH')) {
    exit;
}

$arE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$arT = static fn (string $key, array $values = []): string => $arE(AccessText::get($key, $values));
$arValues = $data['values'];
$arUrl = static fn (array $query): string => $arE(AccessChange::ROUTE . '?' . http_build_query($query));
?>
<div class="page-header d-print-none">
    <div class="container-xl">
        <h1 class="page-title"><?= $arE($pageTitle) ?></h1>
        <?php if ($data['sentence'] !== ''): ?>
            <p class="mb-0"><?= $arE($data['sentence']) ?></p>
            <p class="text-secondary small mb-0"><?= $data['usage'] === '' ? $arT('ui.unused') : $arT('ui.used', ['usage' => $data['usage']]) ?></p>
        <?php endif; ?>
    </div>
</div>
<div class="page-body">
    <div class="container-xl">
        <?php if ($data['error'] === '' && !empty($alert)): ?>
            <?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>
        <?php endif; ?>
        <?php if ($data['error'] !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= $arE($data['error']) ?><?php if ($data['conflict']): ?> <a class="alert-link" href="<?= $arUrl(['rule' => $data['id']]) ?>"><?= $arT('ui.load_current') ?></a><?php endif; ?></div>
        <?php endif; ?>
        <form method="post" action="<?= AccessChange::ROUTE ?>" class="card cms-rule-form" id="accessRuleForm">
            <input type="hidden" name="csrf_token" value="<?= $arE($csrfToken) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="rule" value="<?= (int) $data['id'] ?>">
            <input type="hidden" name="version" value="<?= (int) $data['version'] ?>">
            <div class="card-body">
                <?php if ($data['templates'] !== []): ?>
                    <div class="mb-4" role="group" aria-labelledby="accessTemplates">
                        <div class="form-label" id="accessTemplates"><?= $arT('ui.templates') ?></div>
                        <div class="btn-list">
                            <?php foreach ($data['templates'] as $arTemplate): ?>
                                <a class="btn btn-sm btn-outline-secondary" href="<?= $arUrl(['new' => $arTemplate]) ?>"><?= $arT('ui.template.' . $arTemplate) ?></a>
                            <?php endforeach; ?>
                        </div>
                        <div class="form-hint"><?= $arT('ui.templates_hint') ?></div>
                    </div>
                <?php endif; ?>
                <div class="mb-4">
                    <label class="form-label required" for="accessName"><?= $arT('ui.name') ?></label>
                    <input type="text" class="form-control" id="accessName" name="name" maxlength="<?= AccessRuleRepository::NAME_MAX ?>" required value="<?= $arE($arValues['name']) ?>" aria-describedby="accessNameHint">
                    <div class="form-hint" id="accessNameHint"><?= $arT('ui.name_hint') ?></div>
                </div>
                <fieldset class="mb-4" aria-describedby="accessConditionsHint">
                    <legend class="form-label"><?= $arT('ui.conditions') ?></legend>
                    <p class="form-hint mt-0" id="accessConditionsHint"><?= $arT('ui.conditions_hint') ?></p>
                    <?php if ($data['gone'] !== []): ?>
                        <div class="alert alert-warning"><?= $arT('ui.gone', ['names' => implode(', ', $data['gone'])]) ?></div>
                    <?php endif; ?>
                    <label class="form-check">
                        <input type="checkbox" class="form-check-input" name="logged_in" value="1"<?= $data['selected'][AccessRule::LOGGED_IN] !== [] ? ' checked' : '' ?>>
                        <span class="form-check-label"><?= $arT('ui.logged_in') ?></span>
                        <span class="form-check-description"><?= $arT('ui.logged_in_hint') ?></span>
                    </label>
                    <?php foreach ([AccessRule::ROLE => 'roles', AccessRule::GROUP => 'groups', AccessRule::PLAN => 'plans'] as $arKind => $arField): ?>
                        <fieldset class="mt-3">
                            <legend class="form-label"><?= $arT('ui.' . $arField) ?></legend>
                            <?php if ($data['choices'][$arKind] === []): ?>
                                <p class="text-secondary mb-0"><?= $arT('ui.' . $arField . '_empty') ?></p>
                            <?php else: ?>
                                <div class="cms-rule-form__grid">
                                    <?php foreach ($data['choices'][$arKind] as $arValue => $arLabel): ?>
                                        <label class="form-check">
                                            <input type="checkbox" class="form-check-input" name="<?= $arField ?>[]" value="<?= $arE($arValue) ?>"<?= in_array((string) $arValue, $data['selected'][$arKind], true) ? ' checked' : '' ?>>
                                            <span class="form-check-label"><?= $arE($arLabel) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </fieldset>
                    <?php endforeach; ?>
                </fieldset>
                <div class="row g-3 mb-4">
                    <?php foreach (['notice_de', 'notice_en'] as $arField): ?>
                        <div class="col-md-6">
                            <label class="form-label" for="access_<?= $arField ?>"><?= $arT('ui.' . $arField) ?></label>
                            <textarea class="form-control" id="access_<?= $arField ?>" name="<?= $arField ?>" rows="3" maxlength="<?= AccessRuleRepository::NOTICE_MAX ?>" aria-describedby="accessNoticeHint"><?= $arE($arValues[$arField]) ?></textarea>
                        </div>
                    <?php endforeach; ?>
                    <div class="form-hint" id="accessNoticeHint"><?= $arT('ui.notice_hint') ?></div>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="accessButton"><?= $arT('ui.button_url') ?></label>
                    <input type="text" class="form-control" id="accessButton" name="button_url" maxlength="500" value="<?= $arE($arValues['button_url']) ?>" aria-describedby="accessButtonHint">
                    <div class="form-hint" id="accessButtonHint"><?= $arT('ui.button_url_hint') ?></div>
                </div>
                <label class="form-check mb-0">
                    <input type="checkbox" class="form-check-input" name="index_teaser" value="1"<?= $arValues['index_teaser'] ? ' checked' : '' ?>>
                    <span class="form-check-label"><?= $arT('ui.index_teaser') ?></span>
                    <span class="form-check-description"><?= $arT('ui.index_teaser_hint') ?></span>
                </label>
            </div>
            <div class="card-footer d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary"><?= $arT('ui.save') ?></button>
                <a class="btn btn-outline-secondary" href="<?= AccessChange::ROUTE ?>"><?= $arT('ui.cancel') ?></a>
            </div>
        </form>
    </div>
</div>
