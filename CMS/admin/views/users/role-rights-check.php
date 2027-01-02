<?php
/**
 * Rollenverwaltung, „Rechte prüfen“ (4.6.1): alle Aktionen und Feldgruppen an einem Inhalt mit Grund. Die Seite liest nur.
 *
 * @var RoleAreasModule $areas
 */

declare(strict_types=1);

use CMS\Services\Content\Access\ContentRuleRepository;
use CMS\Services\Content\Access\RightsDecision;
use CMS\Services\Content\Access\RightsText;
use CMS\Services\AdminMenu\DelegatedAdminAccess;

if (!defined('ABSPATH')) {
    exit;
}

$rcData = $areas->check($_GET);
$rcE = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$rcText = static fn (string $key, array $values = []): string => $rcE(RightsText::get('ui.' . $key, $values));
$rcOptions = static function (array $options, string $current) use ($rcE): string {
    return implode('', array_map(static fn (string|int $value, string $label): string => '<option value="' . $rcE($value) . '"' . ((string) $value === $current ? ' selected' : '') . '>' . $rcE($label) . '</option>', array_keys($options), $options));
};
$rcSource = static function (RightsDecision $decision) use ($rcE, $rcText): string {
    $rule = $decision->ruleId !== null ? ContentRuleRepository::getInstance()->find($decision->ruleId) : null;
    if ($rule !== null) {
        return '<a href="' . $rcE(cms_admin_roles_areas_url(['role' => $rule->role, 'rule' => $rule->id])) . '">' . $rcText('check_rule', ['rule' => $rule->name]) . '</a>';
    }
    $capability = match ($decision->reason) {
        RightsDecision::CAPABILITY => (string) ($decision->params['capability'] ?? ''),
        RightsDecision::EDITOR_CLOSED => DelegatedAdminAccess::EDITORS_CAPABILITY,
        default => '',
    };

    return $capability !== '' ? '<a href="/admin/roles#' . $rcE('recht-' . str_replace('.', '-', $capability)) . '">' . $rcText('check_matrix') . '</a>' : '';
};
/** @param array<string, array{label: string, decision: RightsDecision}> $rows */
$rcTable = static function (string $id, string $title, array $rows) use ($rcE, $rcText, $rcSource): void {
    ?>
    <div class="card mb-4">
        <div class="card-header"><h3 class="card-title" id="<?= $rcE($id) ?>Title"><?= $rcE($title) ?></h3></div>
        <div class="table-responsive" tabindex="0" role="region" aria-labelledby="<?= $rcE($id) ?>Title">
            <table class="table table-vcenter card-table" id="<?= $rcE($id) ?>">
                <thead><tr><th scope="col"><?= $rcText('check_what') ?></th><th scope="col"><?= $rcText('check_answer') ?></th><th scope="col"><?= $rcText('check_reason') ?></th><th scope="col"><?= $rcText('check_source') ?></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $key => ['label' => $label, 'decision' => $decision]):
                    $state = $decision->allowed ? 'yes' : ($decision->reason === RightsDecision::LATER ? 'later' : 'no'); ?>
                    <tr data-check="<?= $rcE($key) ?>" data-state="<?= $state ?>" data-reason="<?= $rcE($decision->reason) ?>">
                        <th scope="row"><?= $rcE($label) ?></th>
                        <td><span class="badge <?= ['yes' => 'bg-green-lt', 'later' => 'bg-yellow-lt', 'no' => 'bg-red-lt'][$state] ?>"><?= $rcText('check_' . $state) ?></span></td>
                        <td><?= $rcE($decision->text()) ?></td>
                        <td><?= $rcSource($decision) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
};
require __DIR__ . '/role-page-head.php';
?>
        <p class="text-secondary"><?= $rcText('check_intro') ?></p>
        <form method="get" action="/admin/roles" class="card mb-4" id="rightsCheckForm">
            <input type="hidden" name="tab" value="check">
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6 col-lg-4">
                        <label class="form-label" for="checkRole"><?= $rcText('role') ?></label>
                        <select class="form-select" id="checkRole" name="role"><?= $rcOptions($rcData['roles'], $rcData['role']) ?></select>
                        <label class="form-check mt-2 mb-0"><input type="checkbox" class="form-check-input" name="own" value="1"<?= $rcData['own'] ? ' checked' : '' ?>><span class="form-check-label"><?= $rcText('check_own') ?></span></label>
                    </div>
                    <div class="col-md-6 col-lg-4">
                        <label class="form-label" for="checkAccount"><?= $rcText('check_account') ?></label>
                        <input type="text" class="form-control" id="checkAccount" name="account" maxlength="100" autocomplete="off" value="<?= $rcE($rcData['account']) ?>" aria-describedby="checkAccountHint">
                        <div class="form-hint" id="checkAccountHint"><?= $rcText('check_account_hint') ?></div>
                    </div>
                    <div class="col-md-6 col-lg-4">
                        <label class="form-label" for="checkLocale"><?= $rcText('check_locale') ?></label>
                        <select class="form-select" id="checkLocale" name="locale"><?= $rcOptions($rcData['locales'], $rcData['locale']) ?></select>
                    </div>
                    <div class="col-md-6 col-lg-4">
                        <label class="form-label" for="checkType"><?= $rcText('type') ?></label>
                        <select class="form-select" id="checkType" name="type"><?= $rcOptions($rcData['types'], $rcData['type']) ?></select>
                    </div>
                    <div class="col-md-12 col-lg-8">
                        <label class="form-label" for="checkContent"><?= $rcText('check_content') ?></label>
                        <input type="text" class="form-control" id="checkContent" name="content" maxlength="200" autocomplete="off" value="<?= $rcE($rcData['content']) ?>" aria-describedby="checkContentHint">
                        <div class="form-hint" id="checkContentHint"><?= $rcText('check_content_hint') ?></div>
                    </div>
                </div>
            </div>
            <div class="card-footer"><button type="submit" class="btn btn-primary"><?= $rcText('check_run') ?></button></div>
        </form>

        <?php if ($rcData['error'] !== ''): ?>
            <div class="alert alert-warning" role="alert"><?= $rcE($rcData['error']) ?></div>
        <?php elseif ($rcData['choices'] !== []): ?>
            <div class="card">
                <div class="card-body">
                    <h2 class="h4" id="checkChoices"><?= $rcText('check_choose') ?></h2>
                    <ul class="mb-0" aria-labelledby="checkChoices">
                        <?php foreach ($rcData['choices'] as $rcId => $rcTitle): ?>
                            <li><a href="<?= $rcE('/admin/roles?' . http_build_query(['tab' => 'check', 'content' => $rcId] + array_intersect_key($rcData, ['role' => 1, 'account' => 1, 'type' => 1, 'locale' => 1]) + ($rcData['own'] ? ['own' => 1] : []))) ?>"><?= $rcE($rcTitle) ?></a> <span class="text-secondary">#<?= (int) $rcId ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        <?php elseif ($rcData['result'] !== null): ?>
            <h2 class="h3" id="checkResult"><?= $rcE($rcData['result']['title']) ?></h2>
            <?php if ($rcData['result']['admin']): ?><div class="alert alert-info" role="status"><?= $rcE(RightsText::get('error.admin')) ?></div><?php endif; ?>
            <?php
            $rcActions = [];
            foreach ($rcData['result']['actions'] as $rcAction => $rcDecision) {
                $rcActions[$rcAction] = ['label' => RightsText::action($rcAction), 'decision' => $rcDecision];
            }
            $rcTable('checkActions', RightsText::get('ui.check_actions'), $rcActions);
            $rcTable('checkFields', RightsText::get('ui.check_fields'), $rcData['result']['fields']);
            ?>
        <?php endif; ?>
    </div>
</div>
